<?php

namespace App\Services\Erp;

use App\Models\Erp\ProductionRoutingOperation;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\ShipmentPackingOperation;
use Illuminate\Support\Collection;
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

    public static function awaitingSerial(SalesShipmentLine $line): bool
    {
        return ! empty($line->serial_snapshot['deferred_serial_selection']) && empty($line->serial_snapshot['inventory_serial_ids']);
    }

    public function freezeRequirements(SalesShipment $shipment): void
    {
        $covered = $shipment->packingContents()->current()->pluck('shipment_line_id')->flip();
        $directNodes = null;
        foreach ($shipment->lines()->current()->get() as $line) {
            if (self::awaitingSerial($line)) continue;
            $route = $line->packing_routing_snapshot;
            // 找不到可借用的启用工序时保留待合箱配件；后续补齐路线后允许重查，已有真实路线、历史免包装约定不动。
            $unresolved = ! empty($route['direct_accessory']) && empty($route['operations']);
            if ($covered->has($line->id) || ($line->line_status === 'prepared' && $route !== null && ! $unresolved)) continue;
            if ($line->packing_source_snapshot === null) {
                $context = app(ShipmentSourceResolver::class)->contextForShipmentLine($line);
                $line->packing_routing_snapshot ??= $context['routing_snapshot'] ?? null;
                $line->packing_source_snapshot = $context['source_rows'] ?? [];
            }
            // 拣配前可用正式匹配的路线替换兜底，拣配后仅补仍未找到工序的空路线。
            $nodes = $this->policy->shipmentNodes($line->packing_routing_snapshot);
            if ((in_array($line->line_status, ['draft', 'pending_outbound'], true) || ($unresolved && $line->line_status === 'prepared'))
                && ! empty($line->packing_routing_snapshot['direct_accessory'])) {
                $orderLine = $line->orderLine;
                $master = app(ProductionMasterDataService::class);
                $matches = $master->defaultRoutingMatches((int) $line->item_id,
                    $orderLine?->product_id ? (int) $orderLine->product_id : null,
                    $orderLine?->sku_id ? (int) $orderLine->sku_id : null, false);
                $route = $matches->count() === 1 ? $master->shipmentSnapshot($matches->first(), $line) : null;
                if ($this->policy->shipmentNodes($route)->isNotEmpty()) {
                    $line->packing_routing_snapshot = $route;
                } elseif (! $this->policy->isDirectDispatchableAccessory($line)) {
                    $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
                } elseif (! $nodes->contains(fn ($node) => ShipmentPackingPolicy::isPackagingNode($node))) {
                    $line->packing_routing_snapshot = $this->directAccessorySnapshot($line, $directNodes ??= $this->directAccessoryNodes());
                }
            } elseif (in_array($line->line_status, ['draft', 'pending_outbound', 'prepared'], true)
                && $nodes->isEmpty() && $this->policy->isDirectDispatchableAccessory($line)) {
                $line->packing_routing_snapshot = $this->directAccessorySnapshot($line, $directNodes ??= $this->directAccessoryNodes());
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
            // 有包装时保留现场选方案、合箱入口。没有包装则一次建立整条作业链，空路线不能生成空包冒充已就绪。
            if ($this->requiresRouteSelection($line)) continue;
            $shipmentNodes = $this->policy->shipmentNodes($routes[$line->id])->sortBy('sequence')->values();
            if ($shipmentNodes->isEmpty()) continue;
            $deferPacking = $shipmentNodes->contains(fn ($node) => ShipmentPackingPolicy::isPackagingNode($node));
            if ($deferPacking && $this->prePackingNodes($shipmentNodes)->isEmpty()) continue;
            $ids[] = $this->buildPackage($shipment, ['contents' => [['shipment_line_id' => (int) $line->id, 'base_qty' => (string) $line->base_qty,
                'inventory_serial_ids' => $line->serial_snapshot['inventory_serial_ids'] ?? [], 'packaging_scheme_id' => null]]],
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
        if ($shipment->packingOperations()->whereNotNull('started_at')->exists()) $this->fail('该发货单已发生发货作业，请先核对用料及工时，不能直接取消或删除。');
    }

    /** 耗材属于实际包裹；共享包裹只撤部分商品也不能静默丢弃已扣库成本。 */
    public function assertMaterialsCanCancel(SalesShipment $shipment, ?array $lineIds = null): void
    {
        $packageIds = $lineIds === null ? null : $shipment->packingContents()->whereIn('shipment_line_id', $lineIds)->pluck('package_id')->unique()->all();
        $operations = $shipment->packingOperations()->when($packageIds !== null, fn ($query) => $query->whereIn('package_id', $packageIds));
        if ($operations->whereHas('materials', fn ($materials) => $materials->whereNotNull('posted_at')->where('base_qty', '>', 0)
            ->where(fn ($q) => $q->whereNull('usage_snapshot')
                ->orWhereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(usage_snapshot, '$.status')), 'active') != 'revoked'")))->exists())
            $this->fail('待取消的包裹已有正式出库耗用的材料，请先核对并处理已耗材料后再取消。');
    }

    public function buildPackage(SalesShipment $shipment, array $package, string $packageNo, $lines, array $routes,
        bool $deferPacking = false, array $prePacks = [], ?SalesShipmentPackage $existing = null): SalesShipmentPackage
    {
        $parcel = $existing ?? new SalesShipmentPackage();
        $parcel->fill(['shipment_id' => $shipment->id, 'package_no' => $packageNo,
            'carrier_name' => $package['carrier_name'] ?? $parcel->carrier_name ?? $shipment->carrier_name_snapshot,
            'tracking_no' => $package['tracking_no'] ?? $parcel->tracking_no ?? $shipment->tracking_no,
            'weight' => $package['weight'] ?? $parcel->weight, 'volume' => $package['volume'] ?? $parcel->volume,
            'freight_amount' => $package['freight_amount'] ?? $parcel->freight_amount ?? 0,
            'remark' => $package['remark'] ?? $parcel->remark, 'package_status' => 'packing'])->save();
        $groups = [];
        foreach ($package['contents'] as $row) {
            $line = $lines->get((int) $row['shipment_line_id']);
            $route = $routes[$line->id];
            $schemeId = (int) ($row['packaging_scheme_id'] ?? 0);
            $allNodes = $this->policy->shipmentNodes($route)->sortBy('sequence')->values();
            if ($allNodes->isEmpty() && empty($route['direct_accessory']) && $this->policy->isDirectDispatchableAccessory($line)) {
                $route = $this->directAccessorySnapshot($line, $this->directAccessoryNodes());
                $allNodes = collect($route['operations']);
            }
            $nodes = $deferPacking
                ? $this->prePackingNodes($allNodes)
                : $allNodes->filter(fn ($node) => ShipmentPackingPolicy::matchesScheme($node, $schemeId))->values();
            $schemeName = $nodes->first(fn ($node) => ShipmentPackingPolicy::isPackagingNode($node))['packaging_scheme_name'] ?? null;
            $prePack = $prePacks[$line->id] ?? null;
            if ($prePack) {
                // 保留已完成前序的人员、工时和逐台记录。按节点顺序排除已迁入作业，不能重复创建。
                $content = $prePack->packingContents->firstWhere('shipment_line_id', $line->id);
                $content->update(['package_id' => $parcel->id, 'packaging_scheme_id' => $schemeId ?: null,
                    'packaging_scheme_name_snapshot' => $schemeName]);
                $nodes = $nodes->whereNotIn('sequence', $prePack->packingOperations->pluck('sequence'))->values();
            } else {
                unset($route['mixed_accessory'], $route['shared_operations'], $route['shared_pricing']);
                $content = ShipmentPackingContent::create(['shipment_id' => $shipment->id, 'package_id' => $parcel->id,
                    'shipment_line_id' => $line->id, 'sales_order_line_id' => $line->sales_order_line_id, 'item_id' => $line->item_id,
                    'packaging_scheme_id' => $schemeId ?: null, 'packaging_scheme_name_snapshot' => $schemeName,
                    'base_qty' => CuttingDecimal::value($row['base_qty'], 8, true),
                    'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $row['inventory_serial_ids'] ?? [])],
                    'source_snapshot' => $line->packing_source_snapshot, 'routing_snapshot' => $route]);
            }
            // 同一路线版本也可能冻结了不同档案；已完成的前序须保持独立链，防止同型号多台合箱时冲突。
            $key = hash('sha256', json_encode($this->canonicalSnapshot([
                'routing_id' => (int) ($route['routing_id'] ?? 0), 'routing_version' => (int) ($route['version'] ?? 0),
                'packaging_scheme_id' => $schemeId, 'item_id' => (int) $line->item_id, 'operations' => $nodes->all(),
                'serial_managed' => ! empty($content->serial_snapshot['inventory_serial_ids']), 'pre_package_id' => $prePack?->id,
            ]), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
            if ($prePack) {
                foreach ($prePack->packingOperations as $op) {
                    $op->update(['package_id' => $parcel->id, 'chain_key' => $key, 'business_version' => (int) $op->business_version + 1]);
                }
                if ($prePack->id !== $parcel->id) $prePack->update(['package_status' => 'cancelled']);
            }
            $groups[$key] ??= ['route' => $route, 'nodes' => $nodes, 'ids' => [], 'qty' => '0', 'accessories' => []];
            $groups[$key]['ids'][] = (int) $content->id;
            $groups[$key]['qty'] = bcadd($groups[$key]['qty'], (string) $content->base_qty, 8);
            // 仅无专属路线的配件可随箱借用作业。带 SN 时仍按自己的内容主键单独记录当前轮次。
            if (! empty($route['direct_accessory']) && ! $schemeId) {
                $groups[$key]['accessories'][] = $content;
            }
        }
        foreach ($this->shareAccessoryOperations($groups) as $chain => $group) {
            if ($group['nodes']->isEmpty()) $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
            $first = $group['nodes']->search(fn ($node) => ! ShipmentOperationCapabilities::isDispatchStep($node));
            foreach ($group['nodes'] as $index => $node) {
                $node = $this->resolveOperationNode($node);
                $ids = $group['ids'];
                $qty = $group['qty'];
                if ($this->shareable($node)) {
                    foreach ($group['shared'] ?? [] as $accessory) {
                        $ids[] = (int) $accessory->id;
                        $qty = bcadd($qty, (string) $accessory->base_qty, 8);
                    }
                }
                ShipmentPackingOperation::create(['shipment_id' => $shipment->id, 'package_id' => $parcel->id,
                    'routing_id' => $group['route']['routing_id'] ?? null, 'routing_version_snapshot' => $group['route']['version'] ?? null,
                    'routing_operation_id' => $node['routing_operation_id'] ?? null, 'operation_id' => $node['operation_id'],
                    'operation_code_snapshot' => $node['operation_no'] ?? null, 'operation_name_snapshot' => $node['operation_name'],
                    ...ShipmentOperationCapabilities::snapshotAttributes($node),
                    'is_public_snapshot' => (bool) ($node['is_public'] ?? false),
                    'production_stage_id' => $node['production_stage_id'] ?? null,
                    'stage_code_snapshot' => $node['stage_code'] ?? $node['production_stage_code'] ?? null,
                    'stage_name_snapshot' => $node['stage_name'] ?? $node['production_stage_name'] ?? null,
                    ...ProductionPerformanceRateResolver::packingSnapshot($node),
                    'sequence' => (int) $node['sequence'], 'chain_key' => $chain,
                    'packing_content_ids' => $ids, 'planned_base_qty' => $qty,
                    'packaging_materials_snapshot' => ShipmentPackingPolicy::isPackagingNode($node) ? ($node['packaging_materials'] ?? []) : [],
                    'setup_standard_minutes_snapshot' => $node['setup_standard_minutes'] ?? null,
                    'unit_standard_minutes_snapshot' => $node['unit_standard_minutes'] ?? null,
                    'quality_mode_snapshot' => $node['quality_mode'] ?? 'none',
                    'status' => $index === ($first === false ? 0 : $first) ? 'READY' : 'WAITING']);
            }
        }
        if (app(ShipmentPackageReadinessChecker::class)->preDispatchOperationsComplete($parcel)) {
            $parcel->update(['package_status' => 'packed']);
        }
        return $parcel;
    }

    private function shareable(array $node): bool
    {
        return ShipmentOperationCapabilities::requiresPackaging($node) || ShipmentOperationCapabilities::isDispatchStep($node);
    }

    /** 共享范围以此次实际选中的主件节点为准。保留配件原路线，拆出重配时不沿用上一次合箱的方案。 */
    public function mixedAccessoryRoute(array $route, Collection $mainNodes, ?int $productId = null): array
    {
        $route['mixed_accessory'] = true;
        $shared = $mainNodes->filter(fn ($node) => $this->shareable($node))->values()->all();
        // 有专属发运路线的配件只借包装。shared_operations 会让工位跳过自身发运，故这类只补计酬快照。
        $field = ! empty($route['direct_accessory']) ? 'shared_operations' : 'shared_pricing';
        $route[$field] = $this->accessoryPricing($shared, (int) ($route['output_item_id'] ?? 0), $productId);
        return $route;
    }

    /** 每个配件只归入一条主件链，随该链的每道包装及发运作业推进，避免重复计入数量。 */
    private function shareAccessoryOperations(array $groups): array
    {
        // 有包装的优先。主件仅能发运时，只可共享给同样免包装的配件，不得跳过配件自己的包装要求。
        $mainGroups = collect($groups)->reject(fn ($group) => ! empty($group['route']['direct_accessory']))
            ->sortByDesc(fn ($group) => $group['nodes']->contains(ShipmentPackingPolicy::isPackagingNode(...)));
        foreach ($mainGroups as $key => $group) {
            $nodes = $group['nodes'];
            if (! $nodes->contains($this->shareable(...))) continue;
            $hasPackaging = $nodes->contains(ShipmentPackingPolicy::isPackagingNode(...));
            foreach ($groups as $other => $accessories) {
                if (! $accessories['accessories']) continue;
                if (! $hasPackaging && $accessories['nodes']->contains(ShipmentPackingPolicy::isPackagingNode(...))) continue;
                foreach ($accessories['accessories'] as $content) {
                    $content->update(['routing_snapshot' => $this->mixedAccessoryRoute($content->routing_snapshot, $nodes,
                        $content->shipmentLine?->orderLine?->product_id)]);
                    $groups[$key]['shared'][] = $content;
                }
                unset($groups[$other]);
            }
            break;
        }
        return $groups;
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

    public function prePackingNodes(Collection $sortedShipmentNodes): Collection
    {
        $before = [];
        foreach ($sortedShipmentNodes as $node) {
            if (ShipmentPackingPolicy::isPackagingNode($node)) break;
            if (ShipmentOperationCapabilities::isDispatchStep($node)) continue;
            $before[] = $node;
        }
        return collect($before)->values();
    }

    private function directAccessorySnapshot(SalesShipmentLine $line, array $nodes): array
    {
        return ['routing_id' => null, 'version' => null, 'output_item_id' => (int) $line->item_id,
            'direct_accessory' => true, 'operations' => $this->accessoryPricing($nodes, (int) $line->item_id, $line->orderLine?->product_id)];
    }

    /**
     * 借用作业不能继承主件的计酬标准。冻结配件本身适用的模板，核算时再由全局开关决定是否计提，
     * 避免关着开关建包、打开开关结算时误用后改的主档。
     */
    private function accessoryPricing(array $nodes, int $itemId, ?int $productId): array
    {
        if (! $nodes) return [];
        $resolver = app(ProductionPerformanceRateResolver::class);
        $prices = $resolver->forItem($itemId, $productId);
        foreach ($nodes as &$node) {
            $resolved = $resolver->resolvePerformanceRate('inherit', null, $prices[$node['operation_id'] ?? 0] ?? null);
            $node = array_replace($node, ['pricing_mode' => $resolved['pricing_mode'], 'fixed_unit_price' => $resolved['fixed_unit_price'],
                'performance_rate' => $resolved['rate'], 'performance_source' => $resolved['source'],
                'performance_template' => $resolved['template'], 'packaging_materials' => []]);
        }
        unset($node);
        return $nodes;
    }

    public function directAccessoryNodes(): array
    {
        // 工序主档本身没有能力列。只从启用路线取同一方案下的完整包装、发运节点，
        // 不混用不同产品的多套方案。纯发运兜底必须有整条合法路线，不能从其他路线只截取末道。
        $candidates = $this->directCandidates();
        $routes = $candidates->groupBy('routing_id');
        foreach ($candidates as $candidate) {
            if (! ShipmentPackingPolicy::isPackagingNode($candidate)) continue;
            $chain = $routes[$candidate->routing_id]->filter(fn ($node) =>
                ShipmentOperationCapabilities::isDispatchStep($node)
                || (ShipmentOperationCapabilities::requiresPackaging($node)
                    && (int) $node->packaging_scheme_id === (int) $candidate->packaging_scheme_id));
            if (! $chain->every(fn ($node) => $this->enabledNode($node))) continue;
            return $chain->sortBy('sequence')->map(fn ($node) => $this->directNode($node))->values()->all();
        }
        foreach ($routes as $chain) {
            if ($chain->every(fn ($node) => ShipmentOperationCapabilities::isDispatchStep($node) && $this->enabledNode($node))) {
                return $chain->sortBy('sequence')->map(fn ($node) => $this->directNode($node))->values()->all();
            }
        }
        // 只读工位仍可展示这项待合箱配件。独立建包必须在写入作业前明确拦截空路线。
        return [];
    }

    public function directPackingNode(): array
    {
        return collect($this->directAccessoryNodes())->first(fn ($node) => ShipmentPackingPolicy::isPackagingNode($node))
            ?? $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
    }

    public function directLoadingNode(): array
    {
        $node = $this->directCandidates()->first(fn ($node) => $this->enabledNode($node) && ShipmentOperationCapabilities::isDispatchStep($node));
        return $node ? $this->directNode($node) : $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
    }

    /** 历史兜底快照可能没有真实工序身份。仅在新建时按原能力补身份，不回写或替换历史执行记录。 */
    public function resolveOperationNode(array $node): array
    {
        if ((int) ($node['operation_id'] ?? null) > 0) return $node;
        if (! empty($node['routing_operation_id'])) $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
        $capabilities = ShipmentOperationCapabilities::snapshotAttributes($node)['capabilities_snapshot'];
        $source = $this->directCandidates()->first(fn ($row) => $this->enabledNode($row)
            && ShipmentOperationCapabilities::fromRoutingNode($row) === $capabilities);
        if (! $source) $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
        return array_replace($this->directNode($source), ['sequence' => $node['sequence']]);
    }

    private function directCandidates(): Collection
    {
        return ProductionRoutingOperation::query()->where('execution_context', 'shipment')
            ->whereHas('routing', fn ($query) => $query->where('status', 'active'))
            ->with(['operation', 'stage'])->orderBy('routing_id')->orderBy('sequence')->get()
            ->sortBy([['operation.is_public', 'desc'], ['operation.sort', 'asc'], ['id', 'asc']])->values();
    }

    private function enabledNode(ProductionRoutingOperation $node): bool
    {
        return $node->operation?->status === 'enabled'
            && (! $node->production_stage_id || ($node->stage?->status === 'enabled' && $node->stage->execution_context === 'shipment'));
    }

    private function directNode(ProductionRoutingOperation $node): array
    {
        $capabilities = ShipmentOperationCapabilities::fromRoutingNode($node);
        $operation = $node->operation;
        // 只借工序身份、作业能力与现场实耗要求，不继承其他商品的提成、包装方案或定额。
        return ['routing_operation_id' => null, 'source_routing_operation_id' => (int) $node->id,
            'operation_id' => (int) $operation->id, 'operation_no' => $operation->operation_no, 'operation_name' => $operation->operation_name,
            'execution_context' => 'shipment', 'shipment_operation_type' => ShipmentOperationCapabilities::deriveLegacyType($capabilities),
            'parameters' => ['capabilities' => $capabilities] + array_intersect_key($node->parameters ?? [], ['actual_material_report' => true]),
            'production_stage_id' => $node->production_stage_id, 'stage_code' => $node->stage?->code, 'stage_name' => $node->stage?->name,
            'packaging_scheme_id' => null, 'packaging_scheme_name' => ShipmentOperationCapabilities::isDispatchStep($node) ? null : '默认包装',
            'is_public' => (bool) $operation->is_public, 'sequence' => (int) $node->sequence,
            'quality_mode' => $node->quality_mode ?: 'none', 'packaging_materials' => []];
    }

    public function canonicalSnapshot(array $snapshot): array
    {
        if (! array_is_list($snapshot)) ksort($snapshot, SORT_STRING);
        foreach ($snapshot as &$value) if (is_array($value)) $value = $this->canonicalSnapshot($value);
        return $snapshot;
    }

    public static function isEditable(SalesShipment $shipment): bool
    {
        return in_array($shipment->shipment_status, ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'], true);
    }

    public function assertEditable(SalesShipment $shipment): void
    {
        if (! self::isEditable($shipment)) $this->fail('已发货或取消的单据不能修改发货作业。');
    }

    public function log(int $shipmentId, ?int $operationId, string $action, object $actor, array $payload): void
    {
        DB::table('erp_shipment_packing_logs')->insert(['shipment_id' => $shipmentId, 'operation_id' => $operationId,
            'action' => $action, 'operator_legacy_id' => (int) $actor->legacy_id,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['packing' => $message]); }
}
