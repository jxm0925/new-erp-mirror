<?php

namespace App\Services\Erp;

use App\Models\Erp\InventorySerial;
use App\Models\Erp\ProductionOperationWorker;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 打包与发货工位服务（2026-12-01 重设计第 3 批）：
 * - 四工位查询（待拣配 / 待试水 / 待打包 / 待发运）；
 * - 仓管扫码拣配一步移待发区（pickAndStage）；
 * - 打包工位现场选设备/包装方案/合包并开始即接单计时（startPacking）；
 * - 独立发运台确认发运：解绑末道装车作业，确认发运时自动完成「发货」工序并记录负责人与同伴参与人（供提成分摊）。
 */
final class ShipmentWorkstationService
{
    public function __construct(
        private readonly ShipmentPackingApplicationService $packing,
        private readonly SalesShipmentApplicationService $shipments,
        private readonly ShipmentCommandService $commands,
    ) {}

    /** 四工位统一分页列表（默认每页 10 条）。 */
    public function workstations(string $station, array $filters, object $actor): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 10)));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $me = (int) $actor->legacy_id;

        return match ($station) {
            'pick' => $this->pickStation($keyword, $page, $perPage),
            'water_test' => $this->waterTestStation($keyword, $page, $perPage, $me),
            'pack' => $this->packStation($keyword, $page, $perPage),
            'dispatch' => $this->dispatchStation($keyword, $page, $perPage, $me),
            default => $this->fail('不支持的工位类型。'),
        };
    }

    /** 仓管扫码拣配并一步移至待发区：可选先锁 SN 加入发货单，再同一事务移至待发区并生成前置作业。 */
    public function pickAndStage(array $payload, object $actor): array
    {
        $operator = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '操作人'));
        $commandId = trim((string) ($payload['client_command_id'] ?? ''));
        if ($commandId === '') $this->fail('缺少幂等请求编号。');
        $stagingLocationId = (int) ($payload['staging_location_id'] ?? 0);
        if ($stagingLocationId <= 0) $this->fail('请选择待发库位。');

        return DB::transaction(function () use ($payload, $actor, $operator, $commandId, $stagingLocationId): array {
            $lineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            $shipmentId = (int) ($payload['shipment_id'] ?? 0);

            if (! empty($payload['lines'])) {
                $orderId = (int) ($payload['sales_order_id'] ?? 0);
                if ($orderId <= 0 && $shipmentId > 0) {
                    $orderId = (int) SalesShipment::query()->whereKey($shipmentId)->value('sales_order_id');
                }
                if ($orderId <= 0) $this->fail('缺少销售订单编号。');
                $beforeIds = SalesShipmentLine::query()->whereHas('shipment', fn ($q) => $q->where('sales_order_id', $orderId))->pluck('id')->all();
                $shipment = $this->shipments->create($orderId, [
                    'client_command_id' => $commandId.'-add',
                    'lines' => $payload['lines'],
                    'remark' => $payload['remark'] ?? '小程序扫码拣配移待发区',
                ], $operator, $actor);
                $shipmentId = (int) $shipment->id;
                $addedIds = $shipment->lines()->whereNotIn('id', $beforeIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $lineIds = array_values(array_unique(array_merge($lineIds, $addedIds)));
            }

            if ($shipmentId <= 0) $this->fail('缺少发货单编号。');
            $shipment = SalesShipment::query()->lockForUpdate()->findOrFail($shipmentId);
            if ($lineIds === []) {
                $lineIds = $shipment->lines()->where('line_status', 'pending_outbound')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
            if ($lineIds === []) $this->fail('没有待移至待发区的明细。');

            $shipment = $this->shipments->postOutbound($shipment, $operator, [
                'client_command_id' => $commandId.'-stage',
                'expected_version' => (int) $shipment->business_version,
                'staging_location_id' => $stagingLocationId,
                'line_ids' => $lineIds,
            ], $actor);

            $locked = SalesShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $packageIds = $this->packing->appendLinePackages($locked, $lineIds, $actor);

            return [
                'shipment_id' => (int) $shipment->id,
                'shipment_no' => $shipment->shipment_no,
                'staged_line_ids' => $lineIds,
                'package_ids' => $packageIds,
                'business_version' => (int) $locked->fresh()->business_version,
            ];
        }, 5);
    }

    /**
     * 打包工位现场开始打包：勾选同一发货单待发区里前置作业已完成的设备/配件 + 包装方案（唯一时自动），
     * 自动建包或合包（迁移原单台试水包裹，保留已完成试水作业事实），生成打包（及后续发货）作业并开始即接单计时。
     */
    public function startPacking(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_start_packing', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->business_version) {
                $this->fail('发货单已变化，请刷新后重试。');
            }
            $lineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            if ($lineIds === []) $this->fail('请至少选择一项待打包的产品或设备。');

            $this->packing->freezeRequirements($shipment);
            $lines = $shipment->lines()->current()->whereIn('id', $lineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($lines->count() !== count($lineIds)) $this->fail('所选发货明细不存在或已撤销。');

            $schemeId = isset($payload['packaging_scheme_id']) && $payload['packaging_scheme_id'] !== '' ? (int) $payload['packaging_scheme_id'] : null;
            $resolvedNodesByLine = [];
            $oldPackageIds = [];

            foreach ($lines as $line) {
                if ($line->line_status !== 'prepared') $this->fail('只有已移至待发区的产品才能开始打包。');
                $route = $line->packing_routing_snapshot;
                $shipmentNodes = $this->shipmentNodes($route);
                $packingNodes = $shipmentNodes->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')->values();
                if ($packingNodes->isEmpty()) $this->fail('所选产品所在路线不需要打包，可直接进入待发运。');

                // 检查该行前置试水作业是否已完成、以及是否已有未取消的打包作业。
                $existingContents = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->where('shipment_line_id', $line->id)
                    ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))
                    ->get();
                foreach ($existingContents as $content) {
                    $ops = ShipmentPackingOperation::query()->where('package_id', $content->package_id)
                        ->where('status', '!=', 'CANCELLED')
                        ->whereJsonContains('packing_content_ids', (int) $content->id)->get();
                    foreach ($ops as $op) {
                        if ($op->shipment_operation_type_snapshot === 'packing') {
                            $this->fail('所选设备已经生成了打包作业，请直接进入对应打包任务操作。');
                        }
                        if ($op->shipment_operation_type_snapshot === 'water_test' && $op->status !== 'COMPLETED') {
                            $this->fail('所选设备尚未完成试水检验，试水合格后才能开始打包。');
                        }
                    }
                    $oldPackageIds[] = (int) $content->package_id;
                }

                // 校验路线是否含试水节点但尚未试水（无任何已完成的试水作业）。
                $hasWaterTestNode = $shipmentNodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? '') === 'water_test');
                if ($hasWaterTestNode) {
                    $passedWaterTest = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                        ->where('shipment_operation_type_snapshot', 'water_test')->where('status', 'COMPLETED')
                        ->whereIn('id', function ($sub) use ($shipment, $line) {
                            $sub->select('op.id')->from('erp_shipment_packing_operations as op')
                                ->join('erp_shipment_packing_contents as c', 'c.package_id', '=', 'op.package_id')
                                ->where('c.shipment_id', $shipment->id)->where('c.shipment_line_id', $line->id)
                                ->whereRaw('JSON_CONTAINS(op.packing_content_ids, CAST(c.id AS JSON))');
                        })->exists();
                    if (! $passedWaterTest) $this->fail('所选设备须先完成试水合格，再开始打包。');
                }

                $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique()->values();
                $lineSchemeId = $schemeId;
                if ($lineSchemeId === null) {
                    if ($schemes->count() > 1) $this->fail('该产品有多个包装方案，请现场选择实际使用的包装方案。');
                    $lineSchemeId = $schemes->first() ? (int) $schemes->first() : null;
                } elseif ($schemes->isNotEmpty() && ! $schemes->contains($lineSchemeId)) {
                    $this->fail('所选包装方案不在该产品冻结路线允许的包装方案内。');
                }

                $nodesFromPacking = $this->nodesFromPacking($shipmentNodes, $lineSchemeId);
                if ($nodesFromPacking->isEmpty()) $this->fail('未找到匹配的打包工序节点，请核对包装方案。');
                $resolvedNodesByLine[$line->id] = ['route' => $route, 'scheme_id' => $lineSchemeId, 'nodes' => $nodesFromPacking];
            }

            // 校验当前操作人没有其他正在计时的任务。
            $actorId = (int) $actor->legacy_id;
            DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->lockForUpdate()->first();
            \App\Services\Erp\Manufacturing\DispositionLaborService::assertNotTiming($actorId);
            if (ShipmentPackingLaborSession::query()->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->lockForUpdate()->first()) {
                $this->fail('本人已有正在计时的包装作业，请先暂停原作业。');
            }
            if (\App\Models\Erp\MfgLaborSession::query()->where('employee_legacy_id', $actorId)->where('status', 'active')->exists()) {
                $this->fail('本人有正在计时的生产工序，请先在生产任务里暂停。');
            }
            if ($no = \App\Services\Erp\Manufacturing\CuttingRunService::activeFor($actorId)) {
                $this->fail("本人在集中开料 {$no} 还在计时，请先暂停。");
            }

            // 合包迁移：将原仅用于前置试水的单台包裹标记为 cancelled（保留其已完成试水作业与工时提成事实）。
            $oldPackageIds = array_values(array_unique($oldPackageIds));
            if ($oldPackageIds !== []) {
                // 确认旧包裹里不包含未被本次选中的其他有效明细，避免拆坏既有合包。
                $unselected = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->whereIn('package_id', $oldPackageIds)->whereNotIn('shipment_line_id', $lineIds)->current()->exists();
                if ($unselected) $this->fail('所选设备与其他未选设备在同一旧包裹中，请一并勾选或先在发货单拆包。');
                $shipment->packages()->whereIn('id', $oldPackageIds)->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
            }

            // 新建包裹与明细，生成打包及后续发货工序。
            $packageNo = $this->packing->allocatePackageNo($shipment);
            $parcel = SalesShipmentPackage::create([
                'shipment_id' => $shipment->id,
                'package_no' => $packageNo,
                'carrier_name' => $shipment->carrier_name_snapshot,
                'tracking_no' => $shipment->tracking_no,
                'freight_amount' => 0,
                'remark' => trim((string) ($payload['remark'] ?? '')) ?: null,
                'package_status' => 'packing',
            ]);

            $groups = [];
            foreach ($lines as $line) {
                $info = $resolvedNodesByLine[$line->id];
                $packNode = $info['nodes']->first(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing');
                $content = ShipmentPackingContent::create([
                    'shipment_id' => $shipment->id,
                    'package_id' => $parcel->id,
                    'shipment_line_id' => $line->id,
                    'sales_order_line_id' => $line->sales_order_line_id,
                    'item_id' => $line->item_id,
                    'packaging_scheme_id' => $info['scheme_id'],
                    'packaging_scheme_name_snapshot' => $packNode['packaging_scheme_name'] ?? null,
                    'base_qty' => CuttingDecimal::value((string) $line->base_qty, 8, true),
                    'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? [])],
                    'source_snapshot' => $line->packing_source_snapshot,
                    'routing_snapshot' => $info['route'],
                ]);
                $chainKey = hash('sha256', json_encode([
                    'routing_id' => (int) ($info['route']['routing_id'] ?? 0),
                    'scheme_id' => (int) ($info['scheme_id'] ?? 0),
                    'ops' => $info['nodes']->pluck('routing_operation_id')->all(),
                ], JSON_THROW_ON_ERROR));
                $groups[$chainKey] ??= ['route' => $info['route'], 'nodes' => $info['nodes'], 'ids' => [], 'qty' => '0'];
                $groups[$chainKey]['ids'][] = (int) $content->id;
                $groups[$chainKey]['qty'] = bcadd($groups[$chainKey]['qty'], (string) $content->base_qty, 8);
            }

            $packingOperation = null;
            $companions = $this->resolveCompanions((array) ($payload['companion_employee_ids'] ?? []), $actorId);
            foreach ($groups as $chainKey => $group) {
                foreach ($group['nodes'] as $index => $node) {
                    $isFirstPacking = $index === 0 && ($node['shipment_operation_type'] ?? 'packing') === 'packing';
                    $op = ShipmentPackingOperation::create([
                        'shipment_id' => $shipment->id,
                        'package_id' => $parcel->id,
                        'routing_id' => $group['route']['routing_id'],
                        'routing_version_snapshot' => $group['route']['version'],
                        'routing_operation_id' => $node['routing_operation_id'],
                        'operation_id' => $node['operation_id'],
                        'operation_code_snapshot' => $node['operation_no'] ?? null,
                        'operation_name_snapshot' => $node['operation_name'],
                        'shipment_operation_type_snapshot' => $node['shipment_operation_type'] ?? 'packing',
                        'is_public_snapshot' => (bool) ($node['is_public'] ?? false),
                        'production_stage_id' => $node['production_stage_id'] ?? null,
                        'stage_code_snapshot' => $node['stage_code'] ?? $node['production_stage_code'] ?? null,
                        'stage_name_snapshot' => $node['stage_name'] ?? $node['production_stage_name'] ?? null,
                        'performance_rate_snapshot' => $node['performance_rate'] ?? null,
                        'sequence' => (int) $node['sequence'],
                        'chain_key' => $chainKey,
                        'packing_content_ids' => $group['ids'],
                        'planned_base_qty' => $group['qty'],
                        'packaging_materials_snapshot' => $node['packaging_materials'] ?? [],
                        'setup_standard_minutes_snapshot' => $node['setup_standard_minutes'] ?? null,
                        'unit_standard_minutes_snapshot' => $node['unit_standard_minutes'] ?? null,
                        'quality_mode_snapshot' => $node['quality_mode'] ?? 'none',
                        'status' => $isFirstPacking ? 'IN_PROGRESS' : 'WAITING',
                        'owner_legacy_id' => $isFirstPacking ? $actorId : null,
                        'claimed_at' => $isFirstPacking ? now() : null,
                        'started_at' => $isFirstPacking ? now() : null,
                    ]);
                    if ($isFirstPacking) {
                        if (! ShipmentPackingApplicationService::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists()) {
                            $this->fail('你不在该打包工序配置的可操作人员中，不能开始打包。');
                        }
                        $this->packing->recordParticipant($op, $actor, 'OWNER', $actorId);
                        foreach ($companions as $companion) {
                            $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                        }
                        if ($packingOperation === null) {
                            ShipmentPackingLaborSession::create([
                                'operation_id' => $op->id,
                                'employee_legacy_id' => $actorId,
                                'status' => 'ACTIVE',
                                'started_at' => now(),
                            ]);
                            $packingOperation = $op;
                        }
                    }
                }
            }

            $shipment->update([
                'packing_version' => (int) $shipment->packing_version + 1,
                'packing_configured_at' => $shipment->packing_configured_at ?: now(),
                'business_version' => (int) $shipment->business_version + 1,
            ]);

            return [
                'shipment_id' => (int) $shipment->id,
                'package_id' => (int) $parcel->id,
                'package_no' => $parcel->package_no,
                'operation_id' => $packingOperation ? (int) $packingOperation->id : null,
                'business_version' => (int) $shipment->business_version,
            ];
        });
    }

    /**
     * 独立发运台确认发运：
     * - 支持发运已打包完成的包裹，及免打包待发区小件明细（自动建包）；
     * - 校验操作人属于路线「发货」工序可操作人员（小件配仓管+装车工均可通过）；
     * - 自动完成包裹对应的「发货/装车」工序并记录负责人与同伴参与人（供提成分摊）；
     * - 调用权威 SalesShipmentApplicationService::dispatchFromPacking 完成收款校验与正式销售出库扣库。
     */
    public function dispatchFromWorkstation(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_dispatch', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->business_version) {
                $this->fail('发货单已变化，请刷新后重试。');
            }
            $packageIds = array_values(array_unique(array_map('intval', (array) ($payload['package_ids'] ?? []))));
            $directLineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            if ($packageIds === [] && $directLineIds === []) {
                $this->fail('请至少选择一个待发运的包裹或免打包明细。');
            }

            $actorId = (int) $actor->legacy_id;
            $companions = $this->resolveCompanions((array) ($payload['companion_employee_ids'] ?? []), $actorId);

            // 免打包小件/配件直接发运：若尚未入包，在同事务自动建包并挂入 loading 作业（如有）。
            if ($directLineIds !== []) {
                $this->packing->freezeRequirements($shipment);
                $directLines = $shipment->lines()->current()->whereIn('id', $directLineIds)->orderBy('id')->lockForUpdate()->get();
                if ($directLines->count() !== count($directLineIds)) $this->fail('所选免打包明细不存在或已撤销。');
                $alreadyPacked = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->whereIn('shipment_line_id', $directLineIds)
                    ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))->exists();
                if ($alreadyPacked) $this->fail('所选明细已在包裹中，请直接勾选对应包裹发运。');

                $parcel = SalesShipmentPackage::create([
                    'shipment_id' => $shipment->id,
                    'package_no' => $this->packing->allocatePackageNo($shipment),
                    'carrier_name' => trim((string) ($payload['carrier_name'] ?? '')) ?: $shipment->carrier_name_snapshot,
                    'tracking_no' => trim((string) ($payload['tracking_no'] ?? '')) ?: $shipment->tracking_no,
                    'freight_amount' => 0,
                    'package_status' => 'packed',
                ]);
                foreach ($directLines as $line) {
                    if ($line->line_status !== 'prepared') $this->fail('免打包明细须先移至待发区再发运。');
                    $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
                    $hasPreDispatch = $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
                    if ($hasPreDispatch) $this->fail('该明细包含试水或打包工序，请先完成前置工序再发运。');
                    $content = ShipmentPackingContent::create([
                        'shipment_id' => $shipment->id,
                        'package_id' => $parcel->id,
                        'shipment_line_id' => $line->id,
                        'sales_order_line_id' => $line->sales_order_line_id,
                        'item_id' => $line->item_id,
                        'base_qty' => CuttingDecimal::value((string) $line->base_qty, 8, true),
                        'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? [])],
                        'source_snapshot' => $line->packing_source_snapshot,
                        'routing_snapshot' => $line->packing_routing_snapshot,
                    ]);
                    $loadingNode = $nodes->first(fn ($n) => ($n['shipment_operation_type'] ?? '') === 'loading');
                    if ($loadingNode) {
                        ShipmentPackingOperation::create([
                            'shipment_id' => $shipment->id,
                            'package_id' => $parcel->id,
                            'routing_id' => $line->packing_routing_snapshot['routing_id'] ?? null,
                            'routing_version_snapshot' => $line->packing_routing_snapshot['version'] ?? null,
                            'routing_operation_id' => $loadingNode['routing_operation_id'],
                            'operation_id' => $loadingNode['operation_id'],
                            'operation_code_snapshot' => $loadingNode['operation_no'] ?? null,
                            'operation_name_snapshot' => $loadingNode['operation_name'],
                            'shipment_operation_type_snapshot' => 'loading',
                            'is_public_snapshot' => (bool) ($loadingNode['is_public'] ?? false),
                            'production_stage_id' => $loadingNode['production_stage_id'] ?? null,
                            'stage_code_snapshot' => $loadingNode['stage_code'] ?? $loadingNode['production_stage_code'] ?? null,
                            'stage_name_snapshot' => $loadingNode['stage_name'] ?? $loadingNode['production_stage_name'] ?? null,
                            'performance_rate_snapshot' => $loadingNode['performance_rate'] ?? null,
                            'sequence' => (int) $loadingNode['sequence'],
                            'chain_key' => 'direct-loading-'.$content->id,
                            'packing_content_ids' => [(int) $content->id],
                            'planned_base_qty' => (string) $content->base_qty,
                            'packaging_materials_snapshot' => [],
                            'quality_mode_snapshot' => 'none',
                            'status' => 'READY',
                        ]);
                    }
                }
                $packageIds[] = (int) $parcel->id;
            }

            // 校验并自动完成所选包裹上的 loading（发货/装车）工序，记录负责人和同伴供提成分摊。
            $loadingOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                ->whereIn('package_id', $packageIds)
                ->where('shipment_operation_type_snapshot', 'loading')
                ->where('status', '!=', 'CANCELLED')
                ->lockForUpdate()->get();

            $now = now();
            foreach ($loadingOps as $op) {
                if (! $this->canOperateLoading($op, $actor)) {
                    $this->fail('你不在「'.$op->operation_name_snapshot.'」工序配置的可操作人员中，不能确认发运该包裹。');
                }
                if ($op->status !== 'COMPLETED') {
                    $op->fill([
                        'owner_legacy_id' => $actorId,
                        'claimed_at' => $op->claimed_at ?: $now,
                        'started_at' => $op->started_at ?: $now,
                        'completed_at' => $now,
                        'completed_base_qty' => $op->planned_base_qty,
                        'status' => 'COMPLETED',
                        'business_version' => (int) $op->business_version + 1,
                    ])->save();
                    $this->packing->recordParticipant($op, $actor, 'OWNER', $actorId);
                    foreach ($companions as $companion) {
                        $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                    }
                }
            }

            // 同步已满足前置条件的包裹状态为 packed。
            $shipment->packages()->whereIn('id', $packageIds)->where('package_status', 'packing')->update(['package_status' => 'packed']);

            $dispatch = $this->shipments->dispatchFromPacking($shipment, [
                'package_ids' => $packageIds,
                'delivery_mode' => $payload['delivery_mode'],
                'carrier_name' => $payload['carrier_name'] ?? null,
                'tracking_no' => $payload['tracking_no'] ?? null,
            ], $actor);

            return [
                'shipment_id' => (int) $shipment->id,
                'dispatch_id' => (int) $dispatch->id,
                'dispatch_no' => $dispatch->dispatch_no,
                'package_ids' => $packageIds,
                'business_version' => (int) $shipment->fresh()->business_version,
            ];
        });
    }

    private function pickStation(string $keyword, int $page, int $perPage): array
    {
        $query = SalesShipmentLine::query()->current()
            ->where('line_status', 'pending_outbound')
            ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped']))
            ->with(['shipment.order', 'orderLine', 'item'])
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->whereHas('shipment', fn ($s) => $s->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)))
                    ->orWhereHas('orderLine', fn ($l) => $l->where('item_name', 'like', $like)->orWhere('product_name', 'like', $like)));
            })
            ->orderBy('shipment_id')->orderBy('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $serialIds = $paginator->getCollection()->flatMap(fn ($l) => $l->serial_snapshot['inventory_serial_ids'] ?? [])->unique()->values()->all();
        $serialNos = InventorySerial::query()->whereIn('id', $serialIds ?: [0])->pluck('serial_no', 'id');

        $paginator->setCollection($paginator->getCollection()->map(fn ($line) => [
            'shipment_line_id' => (int) $line->id,
            'shipment_id' => (int) $line->shipment_id,
            'shipment_no' => $line->shipment?->shipment_no,
            'shipment_version' => (int) ($line->shipment?->business_version ?? 0),
            'sales_order_id' => (int) ($line->shipment?->sales_order_id ?? 0),
            'sales_order_no' => $line->shipment?->order?->sales_order_no,
            'customer_name' => $line->shipment?->order?->customer_name,
            'item_id' => (int) $line->item_id,
            'item_name' => $line->orderLine?->product_name ?: ($line->orderLine?->item_name ?: $line->item?->item_name),
            'base_qty' => (string) $line->base_qty,
            'warehouse_id' => (int) $line->warehouse_id,
            'location_id' => (int) $line->location_id,
            'batch_no' => $line->batch_no,
            'serial_nos' => collect($line->serial_snapshot['inventory_serial_ids'] ?? [])->map(fn ($id) => $serialNos[$id] ?? null)->filter()->values()->all(),
        ]));
        return $paginator->toArray();
    }

    private function waterTestStation(string $keyword, int $page, int $perPage, int $actorId): array
    {
        $query = ShipmentPackingOperation::query()
            ->where('shipment_operation_type_snapshot', 'water_test')
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['prepared', 'partially_shipped', 'outbound_posted']))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->whereHas('shipment', fn ($s) => $s->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)))
                    ->orWhereHas('package.packingContents.shipmentLine', fn ($l) => $l->whereIn('id', function ($sub) use ($like) {
                        $sub->select('sl.id')->from('erp_sales_shipment_lines as sl')
                            ->join('erp_inventory_serials as sn', fn ($j) => $j->whereRaw('JSON_CONTAINS(sl.serial_snapshot, CAST(sn.id AS JSON), \'$.inventory_serial_ids\')'))
                            ->where('sn.serial_no', 'like', $like);
                    })));
            })
            ->orderBy('shipment_id')->orderBy('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(fn ($op) => $this->packing->projection($op, $actorId)));
        return $paginator->toArray();
    }

    private function packStation(string $keyword, int $page, int $perPage): array
    {
        $query = SalesShipment::query()
            ->whereIn('shipment_status', ['prepared', 'partially_shipped'])
            ->whereHas('lines', fn ($q) => $q->current()->where('line_status', 'prepared'))
            ->with(['order', 'lines' => fn ($q) => $q->current()->where('line_status', 'prepared')->with('orderLine')])
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)));
            })
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(function (SalesShipment $shipment): array {
            $readyLines = [];
            foreach ($shipment->lines as $line) {
                $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
                $packingNodes = $nodes->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')->values();
                if ($packingNodes->isEmpty()) continue;
                $hasOpenPacking = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                    ->where('shipment_operation_type_snapshot', 'packing')->where('status', '!=', 'CANCELLED')
                    ->whereIn('id', function ($sub) use ($shipment, $line) {
                        $sub->select('op.id')->from('erp_shipment_packing_operations as op')
                            ->join('erp_shipment_packing_contents as c', 'c.package_id', '=', 'op.package_id')
                            ->where('c.shipment_id', $shipment->id)->where('c.shipment_line_id', $line->id)
                            ->whereRaw('JSON_CONTAINS(op.packing_content_ids, CAST(c.id AS JSON))');
                    })->exists();
                if ($hasOpenPacking) continue;
                $schemes = $packingNodes->map(fn ($n) => [
                    'id' => (int) ($n['packaging_scheme_id'] ?? 0),
                    'name' => $n['packaging_scheme_name'] ?? ($n['operation_name'] ?? '默认包装'),
                ])->unique('id')->values()->all();
                $readyLines[] = [
                    'shipment_line_id' => (int) $line->id,
                    'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
                    'base_qty' => (string) $line->base_qty,
                    'serial_ids' => $line->serial_snapshot['inventory_serial_ids'] ?? [],
                    'schemes' => $schemes,
                    'default_scheme_id' => count($schemes) === 1 ? $schemes[0]['id'] : null,
                ];
            }
            return [
                'shipment_id' => (int) $shipment->id,
                'shipment_no' => $shipment->shipment_no,
                'business_version' => (int) $shipment->business_version,
                'sales_order_no' => $shipment->order?->sales_order_no,
                'customer_name' => $shipment->order?->customer_name,
                'ready_lines' => $readyLines,
            ];
        }));
        return $paginator->toArray();
    }

    private function dispatchStation(string $keyword, int $page, int $perPage, int $actorId): array
    {
        $query = SalesShipment::query()
            ->whereIn('shipment_status', ['prepared', 'partially_shipped', 'outbound_posted'])
            ->with(['order', 'lines' => fn ($q) => $q->current()->where('line_status', 'prepared')->with('orderLine')])
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)));
            })
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(function (SalesShipment $shipment): array {
            $packages = collect($this->packing->dispatchablePackages($shipment))
                ->filter(fn ($p) => $p['package_status'] !== 'shipped' && $p['ready'])->values()->all();
            $packedLineIds = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))
                ->pluck('shipment_line_id')->map(fn ($id) => (int) $id)->unique()->all();
            $directLines = $shipment->lines->filter(function ($line) use ($packedLineIds) {
                if (in_array((int) $line->id, $packedLineIds, true)) return false;
                $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
                return ! $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
            })->map(fn ($line) => [
                'shipment_line_id' => (int) $line->id,
                'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
                'base_qty' => (string) $line->base_qty,
            ])->values()->all();

            return [
                'shipment_id' => (int) $shipment->id,
                'shipment_no' => $shipment->shipment_no,
                'business_version' => (int) $shipment->business_version,
                'sales_order_no' => $shipment->order?->sales_order_no,
                'customer_name' => $shipment->order?->customer_name,
                'ready_packages' => $packages,
                'direct_lines' => $directLines,
            ];
        }));
        return $paginator->toArray();
    }

    private function canOperateLoading(ShipmentPackingOperation $op, object $actor): bool
    {
        if (app(AuthContextService::class)->isSuperAdmin($actor)) return true;
        if (! $op->operation_id) return true;
        $workers = ProductionOperationWorker::query()->where('operation_id', $op->operation_id)->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all();
        return $workers === [] || in_array((int) $actor->legacy_id, $workers, true);
    }

    private function resolveCompanions(array $ids, int $actorId): Collection
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0 && $id !== $actorId)));
        if ($clean === []) return collect();
        $users = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $clean)->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])->get();
        if ($users->count() !== count($clean)) $this->fail('所选协同同伴必须是在职的启用账号。');
        return $users;
    }

    private function shipmentNodes(?array $route): Collection
    {
        return collect($route['operations'] ?? [])
            ->filter(fn ($n) => ($n['execution_context'] ?? 'production') === 'shipment')
            ->sortBy('sequence')->values();
    }

    private function nodesFromPacking(Collection $sortedShipmentNodes, ?int $schemeId): Collection
    {
        $started = false;
        $out = [];
        foreach ($sortedShipmentNodes as $node) {
            $type = $node['shipment_operation_type'] ?? 'packing';
            if ($type === 'packing') {
                $started = true;
                if ($schemeId !== null && (int) ($node['packaging_scheme_id'] ?? 0) !== $schemeId) continue;
                $out[] = $node;
            } elseif ($started) {
                $out[] = $node;
            }
        }
        return collect($out)->values();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['shipment' => $message]);
    }
}
