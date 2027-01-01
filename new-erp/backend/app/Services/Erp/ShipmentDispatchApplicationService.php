<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLog;
use App\Models\Erp\ShipmentDispatch;
use App\Models\Erp\ShipmentOutboundApplication;
use App\Models\Erp\ShipmentPackingParticipant;
use App\Models\Erp\ShipmentSerialResult;
use App\Services\Erp\Inventory\SalesInventoryPosting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 唯一发运用例：PC 命令自建事务；包装和工位入口沿用已持有的命令事务与锁。 */
final class ShipmentDispatchApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly SalesOrderFundingGateService $fundingGates,
        private readonly InventoryReservationService $reservations,
        private readonly SalesInventoryPosting $inventory,
        private readonly SalesOrderStateCoordinator $orderStates,
        private readonly ShipmentPackageReadinessChecker $readiness,
        private readonly ShipmentCommandService $commands,
    ) {}

    public function dispatch(SalesShipment $shipment, string $operator, array $payload, object $actor): SalesShipment
    {
        $response = $this->commands->run('dispatch_shipment', (int) $shipment->id, $payload, $actor, function ($locked) use ($payload, $actor, $operator): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $locked->business_version) throw ValidationException::withMessages(['expected_version' => '发货单已变化，请刷新后重试。']);
            $this->postDispatch($locked, $operator, $payload, $actor);
            $this->reservations->refreshSalesOrderExecution((int) $locked->sales_order_id);
            $locked->increment('business_version');
            return ['shipment_id' => (int) $locked->id, 'business_version' => (int) $locked->business_version];
        });
        return SalesShipment::with(['lines', 'packages', 'dispatches'])->findOrFail($response['shipment_id']);
    }

    /** 调用方已在工序命令中锁定订单、发货单和当前已审批的申请。 */
    public function dispatchApproved(SalesShipment $shipment, ShipmentOutboundApplication $application, object $actor): ShipmentDispatch
    {
        if ($application->kind !== 'dispatch' || $application->status !== 'approved' || (int) $application->shipment_id !== (int) $shipment->id
            || (int) $application->applicant_legacy_id !== (int) $actor->legacy_id) {
            throw ValidationException::withMessages(['shipment' => '只有申请人可以确认本单已经审核通过的发货申请。']);
        }
        $dispatch = $this->postDispatch($shipment, $application->applicant_name,
            $application->only(['package_ids', 'delivery_mode', 'carrier_name', 'tracking_no']), $actor, $application);
        $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
        $shipment->increment('business_version');

        return $dispatch;
    }

    /** 调用方已锁定发货单并验证作业参与人；不能另开命令或提前提交库存。 */
    public function dispatchFromPacking(SalesShipment $shipment, array $payload, object $actor): ShipmentDispatch
    {
        $dispatch = $this->postDispatch($shipment, $actor->nickname ?: $actor->username, $payload, $actor);
        $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
        $shipment->increment('business_version');

        return $dispatch;
    }

    /** 在调用方已锁定发货单的命令事务内补录运单。 */
    public function recordTracking(SalesShipment $shipment, ShipmentDispatch $batch, string $tracking, string $operator): void
    {
        $tracking = trim($tracking);
        if ($batch->delivery_mode !== 'dispatch' || $tracking === '') throw ValidationException::withMessages(['tracking_no' => '请选择物流发货批次并填写运单号。']);
        if ($batch->tracking_no === $tracking) return;
        if ($batch->tracking_no !== null && $batch->tracking_no !== '') throw ValidationException::withMessages(['tracking_no' => '该批次已登记运单号，请刷新核对。']);
        $batch->update(['tracking_no' => $tracking]);
        $shipment->packages()->whereIn('id', $batch->package_ids)->update(['tracking_no' => $tracking]);
        // 补录早期批次不能改写后续批次已同步到单头的运单号。
        $latest = (int) $shipment->dispatches()->where('delivery_mode', 'dispatch')->max('id') === (int) $batch->id;
        $shipment->increment('business_version', 1, $latest ? ['tracking_no' => $tracking] : []);
        $this->log($shipment, 'add_tracking', $shipment->shipment_status, $shipment->shipment_status, $operator, "批次 {$batch->dispatch_no} 补录运单号 {$tracking}");
    }

    /** 同一批次只认一个运单号。兼容旧客户端漏传或传空，只有明确清空才撤掉预填值。 */
    private function dispatchTracking(SalesShipment $shipment, Collection $packages, array $payload): ?string
    {
        if ($payload['delivery_mode'] !== 'dispatch') return null;
        $tracking = trim((string) ($payload['tracking_no'] ?? ''));
        if ($tracking !== '') return $tracking;
        $numbers = $packages->pluck('tracking_no')->map(fn ($number) => trim((string) $number))
            ->filter(fn ($number) => $number !== '')->uniqueStrict();
        if ($numbers->count() > 1)
            throw ValidationException::withMessages(['tracking_no' => '所选包裹的运单号不同，请分批发货或填写本批共用的运单号。']);
        if (! empty($payload['clear_tracking_no'])) return null;
        if ($numbers->isNotEmpty()) return $numbers->first();
        // 单头也记录最近发运号，后续批次没有独立包裹预填时不能自动套用已发批次。
        $header = trim((string) $shipment->tracking_no);
        return $header !== '' && ! $shipment->dispatches()->where('tracking_no', $header)->exists() ? $header : null;
    }

    private function postDispatch(SalesShipment $shipment, string $operator, array $payload, object $actor, ?ShipmentOutboundApplication $application = null): ShipmentDispatch
    {
        $this->fundingGates->assertCanShip($shipment->sales_order_id);
        $packageIds = array_values(array_unique(array_map('intval', $payload['package_ids'] ?? [])));
        $mode = $payload['delivery_mode'] ?? '';
        if (! in_array($mode, ['dispatch', 'pickup'], true)) throw ValidationException::withMessages(['delivery_mode' => '请选择发货或客户提货。']);
        // 所有入口在同一命令事务内完成发运作业，后续齐套、库存校验失败会一并回滚。
        $this->completeDispatchOperations($shipment, $packageIds, $actor);
        [$packages, $lines] = $this->readiness->dispatchSelection($shipment, $packageIds);
        if (! $application) $this->withdrawLegacyDispatch($shipment, $packageIds, $actor);
        if (array_intersect($packageIds, $this->openDispatchPackageIds((int) $shipment->id, $application?->id)) !== []) {
            throw ValidationException::withMessages(['package_ids' => '所选包裹已有出库申请，请由车间申请人按审核结果确认发货。']);
        }
        if ($application) $this->assertDispatchSnapshot($application, $lines);
        $lineIds = $lines->pluck('id')->map('intval')->all();
        // 旧单已经扣库的事实只认真实过账，状态本身不是免扣库凭证。
        $legacy = DB::table('erp_inventory_transactions')->where('source_type', 'sales_shipment')->where('source_id', $shipment->id)
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->first();
        if ($shipment->shipment_status === 'outbound_posted' && ! $legacy) throw ValidationException::withMessages(['shipment' => '历史发货单缺少真实销售出库事实，不能跳过库存记账。']);
        if ($legacy) foreach ($lines as $line) {
            $proof = DB::table('erp_inventory_transaction_items')->where('transaction_id', $legacy->id)->where('source_type', 'sales_shipment')
                ->where('source_id', $shipment->id)->where('source_item_id', $line->id)->where('item_id', $line->item_id)
                ->where('warehouse_id', $line->warehouse_id)->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)
                ->where('change_qty', bcsub('0', (string) $line->base_qty, 8))->exists();
            if (! $proof) throw ValidationException::withMessages(['shipment' => '历史销售出库与本次所选明细不符，不能免记库存。']);
        }
        // 这次选中的包裹共用一个快递公司和运单号（海运填柜号），填一次即可
        $carrier = trim((string) ($payload['carrier_name'] ?? '')) ?: null;
        $tracking = $this->dispatchTracking($shipment, $packages, $payload);
        $dispatch = ShipmentDispatch::create(['dispatch_no' => $this->numbers->next('shipment_dispatch', 'SD'), 'shipment_id' => $shipment->id,
            'delivery_mode' => $mode, 'carrier_name' => $carrier, 'tracking_no' => $tracking, 'package_ids' => $packageIds, 'shipment_line_ids' => $lineIds,
            'operator_legacy_id' => (int) $actor->legacy_id, 'operator_name' => $operator, 'dispatched_at' => now()]);
        $transaction = $legacy ?: $this->inventory->postSalesShipmentDispatch($dispatch, $shipment, $lineIds, $actor);
        $dispatch->update(['inventory_transaction_id' => $transaction->id]);
        // 半成品单独销售：发货冻结其当前默认 BOM 的节点提成（步骤 1 解析）与下位置整套提成；整机行留空（走产出工单的计划）。
        $semiService = app(\App\Services\Erp\BomPositionPerformanceService::class);
        $matcher = app(\App\Services\Erp\BomMatcher::class);
        foreach ($lines as $line) {
            $update = ['line_status' => 'shipped', 'dispatched_at' => now()];
            $itemType = \Illuminate\Support\Facades\DB::table('erp_items')->where('id', $line->item_id)->value('item_type');
            if ($itemType === 'semi_finished') {
                $match = $matcher->match(null, null, (int) $line->item_id, null);
                $bom = ($match['status'] ?? null) === 'matched' ? \App\Models\Erp\Bom::query()->find($match['bom_id']) : null;
                // 无默认 BOM 也明确冻结为单独销售缺配置，统计不能回退生产时的旧比例。
                $update['performance_plan'] = $bom ? $semiService->freezeAloneSale($bom)
                    : ['source' => 'alone_sale', 'bom_id' => null, 'bom_no' => null, 'own_nodes' => [], 'positions' => [], 'frozen_at' => now()->toDateTimeString()];
            }
            $line->update($update);
        }
        // 本次填的快递公司、运单号同时记到这次发出的每个包裹上
        $trackingUpdate = $mode === 'dispatch' && ($tracking !== null || ! empty($payload['clear_tracking_no'])) ? ['tracking_no' => $tracking] : [];
        $shipment->packages()->whereIn('id', $packageIds)->update(['package_status' => 'shipped'] + $trackingUpdate + array_filter(['carrier_name' => $carrier]));
        $remaining = $shipment->lines()->whereNotIn('line_status', ['shipped', 'replaced', 'cancelled'])->exists();
        $before = $shipment->shipment_status;
        if ($mode === 'dispatch' && $carrier !== null) {
            $shipment->carrier_name_snapshot = $carrier;
        }
        $shipment->update($trackingUpdate + ['shipment_status' => $remaining ? 'partially_shipped' : 'shipped', 'delivery_mode' => $mode,
            'shipped_at' => now(), 'outbound_posted_at' => $shipment->outbound_posted_at ?: now(), 'outbound_posted_by' => $operator]);
        $this->orderStates->handle(SalesOrderStateCoordinator::SHIPMENT_CHANGED, (int) $shipment->sales_order_id);
        $this->log($shipment, 'dispatch', $before, $shipment->shipment_status, $operator, ($mode === 'pickup' ? '客户已提货' : '物流已发货').'，批次 '.$dispatch->dispatch_no
            .'，'.$packages->count().' 个包裹'.($carrier || $tracking ? '，'.trim(($carrier ?? '').' '.($tracking ?? '')) : '').'；正式出库 '.$transaction->transaction_no);
        return $dispatch;
    }

    private function completeDispatchOperations(SalesShipment $shipment, array $packageIds, object $actor): void
    {
        $actorId = (int) $actor->legacy_id;
        $now = now();
        $operations = $shipment->packingOperations()->whereIn('package_id', $packageIds)
            ->where('status', '!=', 'CANCELLED')->orderBy('id')->lockForUpdate()->get()
            ->filter(fn ($op) => ShipmentOperationCapabilities::isDispatchStep($op))->sortBy('sequence');
        foreach ($operations as $op) {
            // 发运可以自动记工，但不能代替必检节点作出合格判定，也不能覆盖已送检、判退的事实。
            $name = $op->operation_name_snapshot ?: $op->stage_name_snapshot ?: '发运作业';
            if ($op->status === 'WAIT_QUALITY' || $op->quality_result === 'failed'
                || ($op->quality_mode_snapshot === 'required' && $op->quality_result !== 'passed')) {
                $this->fail("请先完成「{$name}」的检验并确认合格。");
            }
            if ($op->status !== 'COMPLETED') app(ShipmentPackingActualMaterialService::class)->assertForCompletion($op);
            app(ShipmentPackingKittingService::class)->confirmLoading($op, $actor);
            $sessions = $op->laborSessions()->orderBy('id')->lockForUpdate()->get();
            // 历史已完成工序如仍有活跃会话，工时最多计到原完成时刻，不能计到补收口时刻。
            $ended = $op->completed_at && $op->completed_at->lt($now) ? $op->completed_at : $now;
            foreach ($sessions->where('status', 'ACTIVE') as $session) {
                $minutes = round(max(0, $session->started_at->diffInSeconds($ended, false)) / 60, 2);
                $session->update(['status' => 'COMPLETED', 'ended_at' => $ended,
                    'actual_labor_minutes' => number_format($minutes, 2, '.', '')]);
            }
            $participants = $op->participants()->orderBy('id')->get();
            $ownerId = (int) ($op->owner_legacy_id ?: $participants->where('role', 'OWNER')->first()?->employee_legacy_id
                ?: $sessions->first()?->employee_legacy_id ?: $participants->where('is_active', true)->first()?->employee_legacy_id ?: $actorId);
            $employeeIds = $sessions->pluck('employee_legacy_id')->push($ownerId)->map('intval')->unique();
            $people = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $employeeIds)->get()->keyBy('legacy_id');
            foreach ($employeeIds as $employeeId) {
                $existing = $participants->firstWhere('employee_legacy_id', $employeeId);
                if ($existing) {
                    if ($employeeId === $ownerId && $existing->role !== 'OWNER') $existing->update(['role' => 'OWNER']);
                    continue;
                }
                $person = $people->get($employeeId);
                ShipmentPackingParticipant::create(['operation_id' => $op->id, 'employee_legacy_id' => $employeeId,
                    'employee_name_snapshot' => ($person?->nickname ?: $person?->username) ?: (string) $employeeId,
                    'role' => $employeeId === $ownerId ? 'OWNER' : 'COLLABORATOR', 'is_active' => true,
                    'selected_by_legacy_id' => $actorId]);
            }
            $op->fill(['owner_legacy_id' => $ownerId, 'claimed_at' => $op->claimed_at ?: $sessions->first()?->started_at ?: $now,
                'started_at' => $op->started_at ?: $sessions->first()?->started_at ?: $now,
                'completed_at' => $op->completed_at ?: $now,
                'completed_base_qty' => $op->planned_base_qty, 'status' => 'COMPLETED']);
            if ($op->isDirty()) {
                $op->business_version = (int) $op->business_version + 1;
                $op->save();
            }
            $contents = $op->contents()->current()->with('shipmentLine')->get();
            $anonymous = $contents->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']));
            // 自动和手工完成发运作业共用同一种无码完成凭据。否则逐台投影只统计 SN，会少报随箱配件。
            if ($anonymous->isNotEmpty() && $anonymous->count() < $contents->count()
                && bccomp(app(ShipmentPackingStateService::class)->completedAnonymousQuantity($op), (string) $anonymous->sum('base_qty'), 8) < 0) {
                app(ShipmentPackagePreparationService::class)->log((int) $shipment->id, (int) $op->id, 'complete_non_serial_contents', $actor,
                    ['content_ids' => $anonymous->modelKeys(), 'base_qty' => (string) $anonymous->sum('base_qty')]);
            }
            foreach ($contents as $content) {
                $line = $content->shipmentLine;
                $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
                if (count($serialIds) !== 1 || bccomp((string) $line->base_qty, '1', 8) !== 0) continue;
                $result = ShipmentSerialResult::firstOrCreate(['operation_id' => $op->id, 'shipment_line_id' => $line->id, 'round' => (int) $line->quality_round],
                    ['shipment_id' => $shipment->id, 'inventory_serial_id' => $serialIds[0], 'status' => 'waiting']);
                if (in_array($result->status, ['wait_quality', 'failed'], true) || $result->quality_result === 'failed') {
                    $this->fail("请先完成「{$name}」的本轮逐台检验并确认合格。");
                }
                if ($result->status !== 'completed') $result->update(['status' => 'completed',
                    'completed_by_legacy_id' => $ownerId, 'completed_at' => $ended]);
            }
        }
    }

    public function openDispatchPackageIds(int $shipmentId, ?int $exceptId = null): array
    {
        return ShipmentOutboundApplication::query()->where('shipment_id', $shipmentId)->where('kind', 'dispatch')->open()
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->get(['package_ids'])
            ->flatMap(fn ($application) => $application->package_ids)->unique()->values()->all();
    }

    public function withdrawLegacyDispatch(SalesShipment $shipment, array $packageIds, object $actor): void
    {
        foreach (ShipmentOutboundApplication::query()->where('shipment_id', $shipment->id)->where('kind', 'dispatch')->open()->get() as $application) {
            if (array_intersect($packageIds, $application->package_ids) !== []) {
                $application->update($this->withdrawal((int) $actor->legacy_id, '发运就绪已确认，直接办理实际发货，不再重复仓库审核。'));
            }
        }
    }

    public function assertDispatchSnapshot(ShipmentOutboundApplication $application, Collection $lines): void
    {
        $current = $lines->map(fn ($line) => $this->dispatchIdentity($line))->all();
        $requested = array_map(function ($line): array {
            $identity = $line['source_identity'];
            ksort($identity);

            return $identity;
        }, $application->lines_snapshot);
        // 库位、数量、序列号或检验轮次变了就重新申请，避免沿用旧审核发出另一批货。
        if ($current !== $requested) $this->fail('发货产品、数量、库存来源或检验轮次已变化，请撤回后重新申请。');
    }

    public function dispatchIdentity($line): array
    {
        $serials = array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? []);
        sort($serials);

        $identity = $this->stockSource($line) + ['id' => (int) $line->id, 'reservation_id' => (int) $line->inventory_reservation_id,
            'base_qty' => (string) $line->base_qty,
            'quality_round' => (int) $line->quality_round, 'serial_ids' => $serials];
        ksort($identity);

        return $identity;
    }

    private function stockSource($row): array
    {
        return ['item_id' => (int) $row->item_id, 'unit_id' => (int) $row->unit_id, 'warehouse_id' => (int) $row->warehouse_id,
            'location_id' => (int) $row->location_id, 'batch_no' => (string) $row->batch_no];
    }

    private function withdrawal(int $actorId, string $reason): array
    {
        return ['status' => 'withdrawn', 'withdrawn_by_legacy_id' => $actorId, 'withdrawn_at' => now(), 'withdrawal_reason' => $reason];
    }

    private function log(SalesShipment $shipment, string $action, ?string $before, ?string $after, string $operator, string $content): void
    {
        SalesShipmentLog::create(['shipment_id' => $shipment->id, 'action' => $action, 'before_status' => $before, 'after_status' => $after, 'operator' => $operator, 'content' => $content]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['outbound' => $message]);
    }
}
