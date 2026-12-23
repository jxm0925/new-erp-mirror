<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\ShipmentPackingOperation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 来源冻结、建包与订单变更撤销；销售备货和包装命令共享实现，不互调应用入口。 */
final class ShipmentPackagePreparationService
{
    public function __construct(
        private readonly ShipmentPackingPolicy $policy,
        private readonly ShipmentPackingStateService $states,
        private readonly ShipmentOutboundApplicationService $outbound,
    ) {}

    public function freezeRequirements(SalesShipment $shipment): void
    {
        $covered = $shipment->packingContents()->current()->pluck('shipment_line_id')->flip();
        foreach ($shipment->lines()->current()->get() as $line) {
            if (! empty($line->serial_snapshot['deferred_serial_selection']) && empty($line->serial_snapshot['inventory_serial_ids'])) continue;
            if ($covered->has($line->id) || ($line->line_status === 'prepared' && $line->packing_routing_snapshot !== null)) continue;
            if ($line->packing_source_snapshot === null) {
                $context = app(ShipmentSourceResolver::class)->contextForShipmentLine($line);
                $line->packing_routing_snapshot ??= $context['routing_snapshot'] ?? null;
                $line->packing_source_snapshot = $context['source_rows'] ?? [];
            }
            // 只在拣配前重查兜底行。移位后再次冻结时，已执行的路线和历史免打包约定必须保持不变。
            $nodes = $this->policy->shipmentNodes($line->packing_routing_snapshot);
            if (in_array($line->line_status, ['draft', 'pending_outbound'], true) && ! empty($line->packing_routing_snapshot['direct_accessory'])) {
                $orderLine = $line->orderLine;
                $master = app(ProductionMasterDataService::class);
                $matches = $master->defaultRoutingMatches((int) $line->item_id,
                    $orderLine?->product_id ? (int) $orderLine->product_id : null,
                    $orderLine?->sku_id ? (int) $orderLine->sku_id : null, false);
                $route = $matches->count() === 1 ? $master->snapshot($matches->first(), (int) $line->item_id) : null;
                if ($this->policy->shipmentNodes($route)->isNotEmpty()) {
                    $line->packing_routing_snapshot = $route;
                } elseif (! $this->policy->isDirectDispatchableAccessory($line)) {
                    $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
                } elseif (! $nodes->contains('shipment_operation_type', 'packing')) {
                    $line->packing_routing_snapshot = $this->directAccessorySnapshot((int) $line->item_id);
                }
            } elseif (in_array($line->line_status, ['draft', 'pending_outbound', 'prepared'], true)
                && $nodes->isEmpty() && $this->policy->isDirectDispatchableAccessory($line)) {
                $line->packing_routing_snapshot = $this->directAccessorySnapshot((int) $line->item_id);
            }
            if ($line->isDirty()) $line->save();
        }
    }

    public function appendLinePackages(SalesShipment $shipment, array $lineIds, object $actor): array
    {
        $this->assertEditable($shipment);
        $this->freezeRequirements($shipment);
        $lines = $shipment->lines()->current()->whereIn('id', $lineIds)->get()->keyBy('id');
        if ($lines->count() !== count(array_unique($lineIds))) $this->fail('追加的发货明细不存在或已撤销。');
        $covered = ShipmentPackingContent::query()->current()->where('shipment_id', $shipment->id)
            ->whereIn('shipment_line_id', $lines->keys())->pluck('shipment_line_id')->all();
        $lines = $lines->except($covered)->keyBy('id');
        $routes = [];
        foreach ($lines as $line) {
            $routes[$line->id] = $line->packing_routing_snapshot;
        }
        $nextNo = $this->packageNumbers($shipment);
        $ids = [];
        foreach ($lines as $line) {
            // 2026-12-02 重设计收口：需选路线留待现场/发货单补选；凡是包含打包（packing）工序的路线（无论单包装方案还是多包装方案），
            // 移入待发区时统一只先生成打包前作业（如试水 water_test），把打包作业留给打包工位现场勾选多行合包（单方案默认选中，多方案人工点选）；
            // 仅「仅发货（loading）」小件路线无试水也无打包，移入待发区时直接生成 READY 装车包裹与作业。
            if ($this->requiresRouteSelection($line)) continue;
            $shipmentNodes = $this->policy->shipmentNodes($routes[$line->id])->sortBy('sequence')->values();
            $packingNodes = $shipmentNodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
            $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique()->values();
            $deferPacking = $packingNodes->isNotEmpty();
            if ($deferPacking) {
                $prePacking = $this->prePackingNodes($shipmentNodes);
                if ($prePacking->isEmpty()) continue;
            }
            $ids[] = $this->buildPackage($shipment, ['contents' => [['shipment_line_id' => (int) $line->id, 'base_qty' => (string) $line->base_qty,
                'inventory_serial_ids' => $line->serial_snapshot['inventory_serial_ids'] ?? [], 'packaging_scheme_id' => $deferPacking ? null : ($schemes->first() ?: null)]]],
                $nextNo(''), $lines, $routes, $deferPacking)->id;
        }
        if ($ids !== []) {
            $shipment->update(['packing_version' => (int) $shipment->packing_version + 1, 'packing_configured_at' => $shipment->packing_configured_at ?: now(),
                'business_version' => (int) $shipment->business_version + 1]);
            foreach ($lines as $line) $this->states->resetSerialRound($line->fresh());
            $this->log($shipment->id, null, 'append_packages', $actor, ['shipment_line_ids' => $lines->keys()->all(), 'package_ids' => $ids, 'packing_version' => $shipment->packing_version]);
        }
        return $ids;
    }

    /** 调用方已撤销对应明细；同事务内保留共享作业的冻结成员、工时与耗料。 */
    public function cancelOrderLines(SalesShipment $shipment, array $lineIds, object $actor): void
    {
        $this->assertMaterialsCanCancel($shipment, $lineIds);
        $contents = $shipment->packingContents()->whereIn('shipment_line_id', $lineIds)->lockForUpdate()->get();
        $contentIds = $contents->pluck('id')->map('intval')->all();
        $operations = $shipment->packingOperations()->orderBy('id')->lockForUpdate()->get()
            ->filter(fn ($op) => array_intersect($op->packing_content_ids ?? [], $contentIds) !== []);
        if (ShipmentPackingLaborSession::query()->whereIn('operation_id', $operations->pluck('id'))->where('status', 'ACTIVE')->exists()) {
            $this->fail('涉及变更商品的作业仍在计时，请参与人员先暂停本人工时。');
        }
        $this->outbound->withdrawForShipmentChange($shipment, $actor, '发货商品已变更，需重新核对出库申请。',
            $contents->pluck('package_id')->map('intval')->unique()->all(), $operations->pluck('id')->map('intval')->all());
        foreach ($operations as $op) {
            $remaining = $op->contents()->current()->get();
            $before = $op->status;
            if ($remaining->isEmpty() && $op->status !== 'COMPLETED') $op->status = 'CANCELLED';
            $op->business_version = (int) $op->business_version + 1;
            $op->save();
            $this->log((int) $shipment->id, (int) $op->id, 'order_change_cancel_lines', $actor, [
                'shipment_line_ids' => $lineIds, 'packing_content_ids' => $op->packing_content_ids,
                'remaining_content_ids' => $remaining->pluck('id')->all(), 'before_status' => $before, 'after_status' => $op->status,
                'planned_base_qty' => $op->planned_base_qty, 'completed_base_qty' => $op->completed_base_qty]);
        }
        foreach ($contents->pluck('package_id')->unique() as $packageId) {
            if (! $shipment->packingContents()->current()->where('package_id', $packageId)->exists()) {
                $shipment->packages()->whereKey($packageId)->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
            } else {
                $this->states->refreshSerialOperations((int) $packageId, $operations->where('package_id', $packageId)->pluck('id')->map('intval')->all());
            }
        }
    }

    public function assertCanCancel(SalesShipment $shipment): void
    {
        $this->assertMaterialsCanCancel($shipment);
        if (\App\Models\Erp\ShipmentOutboundApplication::query()->where('shipment_id', $shipment->id)->open()->exists())
            $this->fail('该发货单仍有待处理的出库申请，请先撤回申请再删除。');
        if ($shipment->packingOperations()->whereNotNull('started_at')->exists()) $this->fail('该发货单已发生包装作业，请先核对包装用料及工时，不能直接取消或删除。');
    }

    /** 耗材属于实际包裹；共享包裹只撤部分商品也不能静默丢弃已扣库成本。 */
    public function assertMaterialsCanCancel(SalesShipment $shipment, ?array $lineIds = null): void
    {
        $packageIds = $lineIds === null ? null : $shipment->packingContents()->whereIn('shipment_line_id', $lineIds)->pluck('package_id')->unique()->all();
        $operations = $shipment->packingOperations()->when($packageIds !== null, fn ($query) => $query->whereIn('package_id', $packageIds));
        if ($operations->whereHas('materials', fn ($materials) => $materials->whereNotNull('posted_at')->where('base_qty', '>', 0))->exists())
            $this->fail('待取消的包裹已有正式出库耗用的包装材料，请先核对并处理已耗包装材料后再取消。');
    }

    public function buildPackage(SalesShipment $shipment, array $package, string $packageNo, $lines, array $routes, bool $deferPacking = false): SalesShipmentPackage
    {
                $parcel = SalesShipmentPackage::create(['shipment_id' => $shipment->id,
                    'package_no' => $packageNo,
                    'carrier_name' => $package['carrier_name'] ?? $shipment->carrier_name_snapshot,
                    'tracking_no' => $package['tracking_no'] ?? $shipment->tracking_no,
                    'weight' => $package['weight'] ?? null, 'volume' => $package['volume'] ?? null,
                    'freight_amount' => $package['freight_amount'] ?? 0, 'remark' => $package['remark'] ?? null, 'package_status' => 'packing']);
                $groups = [];
                foreach ($package['contents'] as $row) {
                    $line = $lines->get((int) $row['shipment_line_id']);
                    $route = $routes[$line->id];
                    $schemeId = (int) ($row['packaging_scheme_id'] ?? 0);
                    $allNodes = $this->policy->shipmentNodes($route)->sortBy('sequence')->values();
                    if ($allNodes->isEmpty() && $this->policy->isDirectDispatchableAccessory($line)) $allNodes = collect($this->directAccessoryNodes());
                    $nodes = $deferPacking
                        ? $this->prePackingNodes($allNodes)
                        : $allNodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') !== 'packing'
                            || (int) ($node['packaging_scheme_id'] ?? 0) === $schemeId)->values();
                    $content = ShipmentPackingContent::create(['shipment_id' => $shipment->id, 'package_id' => $parcel->id,
                        'shipment_line_id' => $line->id, 'sales_order_line_id' => $line->sales_order_line_id, 'item_id' => $line->item_id,
                        'packaging_scheme_id' => $schemeId ?: null,
                        'packaging_scheme_name_snapshot' => $nodes->first(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing')['packaging_scheme_name'] ?? null,
                        'base_qty' => CuttingDecimal::value($row['base_qty'], 8, true),
                        'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $row['inventory_serial_ids'] ?? [])],
                        'source_snapshot' => $line->packing_source_snapshot, 'routing_snapshot' => $route]);
                    if ($nodes->isEmpty()) continue;
                    // 同一路线版本的不同来源也可能冻结了不同档案及节点规则，只合并完整冻结事实相同的包装链。
                    $key = hash('sha256', json_encode($this->canonicalSnapshot([
                        'routing_id' => (int) ($route['routing_id'] ?? 0), 'routing_version' => (int) ($route['version'] ?? 0),
                        'packaging_scheme_id' => $schemeId, 'item_id' => (int) $line->item_id, 'operations' => $nodes->all(),
                        'serial_managed' => ! empty($content->serial_snapshot['inventory_serial_ids']),
                    ]), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
                    $groups[$key] ??= ['route' => $route, 'nodes' => $nodes, 'ids' => [], 'qty' => '0'];
                    $groups[$key]['ids'][] = $content->id;
                    $groups[$key]['qty'] = bcadd($groups[$key]['qty'] ?? '0', (string) $content->base_qty, 8);
                }
                foreach ($groups as $chain => $group) {
                    foreach ($group['nodes'] as $index => $node) {
                        ShipmentPackingOperation::create(['shipment_id' => $shipment->id, 'package_id' => $parcel->id,
                            'routing_id' => $group['route']['routing_id'] ?? null, 'routing_version_snapshot' => $group['route']['version'] ?? null,
                            'routing_operation_id' => $node['routing_operation_id'], 'operation_id' => $node['operation_id'],
                            'operation_code_snapshot' => $node['operation_no'] ?? null, 'operation_name_snapshot' => $node['operation_name'],
                            'shipment_operation_type_snapshot' => $node['shipment_operation_type'] ?? 'packing',
                            'is_public_snapshot' => (bool) ($node['is_public'] ?? false),
                            'production_stage_id' => $node['production_stage_id'] ?? null,
                            'stage_code_snapshot' => $node['stage_code'] ?? $node['production_stage_code'] ?? null,
                            'stage_name_snapshot' => $node['stage_name'] ?? $node['production_stage_name'] ?? null,
                            'performance_rate_snapshot' => $node['performance_rate'] ?? null,
                            'sequence' => (int) $node['sequence'], 'chain_key' => $chain,
                            'packing_content_ids' => $group['ids'], 'planned_base_qty' => $group['qty'],
                            'packaging_materials_snapshot' => $node['packaging_materials'] ?? [],
                            'setup_standard_minutes_snapshot' => $node['setup_standard_minutes'] ?? null,
                            'unit_standard_minutes_snapshot' => $node['unit_standard_minutes'] ?? null,
                            'quality_mode_snapshot' => $node['quality_mode'] ?? 'none',
                            'status' => $index === 0 ? 'READY' : 'WAITING']);
                    }
                }
                if (! $parcel->packingOperations()->exists()) $parcel->update(['package_status' => 'packed']);
                return $parcel;
    }

    public function packageNumbers(SalesShipment $shipment): \Closure
    {
        $used = $shipment->packages()->pluck('package_no')->all();
        $n = 0;
        return function (string $wanted) use (&$used, &$n, $shipment): string {
            if ($wanted !== '') {
                if (in_array($wanted, $used, true)) $this->fail('包裹编号 '.$wanted.' 已经存在。');
            } else {
                do { $n++; $wanted = $shipment->shipment_no.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT); } while (in_array($wanted, $used, true));
            }
            $used[] = $wanted;
            return $wanted;
        };
    }

    public function requiresRouteSelection(SalesShipmentLine $line): bool
    {
        if ($this->policy->isDirectDispatchableAccessory($line)) return false;
        $route = $line->shipment->packingContents()->current()->where('shipment_line_id', $line->id)->orderBy('id')->first()?->routing_snapshot
            ?? $this->originRoute($line);
        return $this->policy->shipmentNodes($route)->isEmpty();
    }

    public function originRoute(SalesShipmentLine $line): ?array
    {
        return $line->packing_source_snapshot !== null ? $line->packing_routing_snapshot
            : (app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null);
    }

    public function prePackingNodes(\Illuminate\Support\Collection $sortedShipmentNodes): \Illuminate\Support\Collection
    {
        $before = [];
        foreach ($sortedShipmentNodes as $node) {
            if (($node['shipment_operation_type'] ?? 'packing') === 'packing') break;
            $before[] = $node;
        }
        return collect($before)->values();
    }

    private function directAccessorySnapshot(int $itemId): array
    {
        return ['routing_id' => null, 'version' => null, 'output_item_id' => $itemId,
            'direct_accessory' => true, 'operations' => $this->directAccessoryNodes()];
    }

    public function directAccessoryNodes(): array
    {
        return [$this->directPackingNode(), $this->directLoadingNode()];
    }

    public function directPackingNode(): array
    {
        $enabled = \App\Models\Erp\ProductionOperation::query()->where('status', 'enabled')
            ->orderByDesc('is_public')->orderBy('sort')->orderBy('id');
        $operation = (clone $enabled)->whereExists(fn ($node) => $node->selectRaw('1')->from('erp_production_routing_operations as node')
            ->whereColumn('node.operation_id', 'erp_production_operations.id')->where('node.execution_context', 'shipment')
            ->where('node.shipment_operation_type', 'packing'))->first()
            ?? $enabled->whereIn('operation_name', ['打包', '包装', '装箱'])->first();
        return ['routing_operation_id' => null, 'operation_id' => $operation ? (int) $operation->id : 0,
            'operation_no' => $operation?->operation_no, 'operation_name' => $operation?->operation_name ?: '打包',
            'execution_context' => 'shipment', 'shipment_operation_type' => 'packing',
            'packaging_scheme_id' => null, 'packaging_scheme_name' => '默认包装', 'is_public' => true,
            'performance_rate' => '0', 'sequence' => 10, 'quality_mode' => 'none', 'packaging_materials' => []];
    }

    public function directLoadingNode(): array
    {
        $operation = \App\Models\Erp\ProductionOperation::query()->where('status', 'enabled')
            ->where(fn ($q) => $q->whereExists(fn ($node) => $node->selectRaw('1')->from('erp_production_routing_operations as node')
                ->whereColumn('node.operation_id', 'erp_production_operations.id')->where('node.execution_context', 'shipment')->where('node.shipment_operation_type', 'loading'))
                ->orWhereIn('operation_name', ['装车发运', '装车', '发货']))
            ->orderByDesc('is_public')->orderBy('sort')->orderBy('id')->first();
        return ['routing_operation_id' => null,
            // 281 表基线此列 NOT NULL 且无工序外键；0 明确表示系统节点，不冒用其他工序身份。
            'operation_id' => $operation ? (int) $operation->id : 0,
            'operation_no' => $operation?->operation_no, 'operation_name' => $operation?->operation_name ?: '装车发运',
            'execution_context' => 'shipment', 'shipment_operation_type' => 'loading', 'is_public' => true,
            'performance_rate' => '0', 'sequence' => 20, 'quality_mode' => 'none', 'packaging_materials' => []];
    }

    public function canonicalSnapshot(array $snapshot): array
    {
        if (! array_is_list($snapshot)) ksort($snapshot, SORT_STRING);
        foreach ($snapshot as &$value) if (is_array($value)) $value = $this->canonicalSnapshot($value);
        return $snapshot;
    }

    public function assertEditable(SalesShipment $shipment): void
    {
        if (! in_array($shipment->shipment_status, ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('已发货或取消的单据不能修改包装作业。');
    }

    public function log(int $shipmentId, ?int $operationId, string $action, object $actor, array $payload): void
    {
        DB::table('erp_shipment_packing_logs')->insert(['shipment_id' => $shipmentId, 'operation_id' => $operationId,
            'action' => $action, 'operator_legacy_id' => (int) $actor->legacy_id,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['packing' => $message]); }
}
