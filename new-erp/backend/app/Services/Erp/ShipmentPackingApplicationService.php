<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\ProductionRouting;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\ShipmentPackingMaterial;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentPackingParticipant;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Packing is factual shipment execution; no sale price or earned amount is calculated here. */
class ShipmentPackingApplicationService
{
    public const MISSING_SHIPMENT_ROUTE = '该产品尚未配置发货工艺路线，请先配置工艺路线后再安排打包或发运。';

    public function __construct(private readonly ShipmentCommandService $commands, private readonly ShipmentOutboundApplicationService $outbound) {}

    public function freezeRequirements(SalesShipment $shipment): void
    {
        foreach ($shipment->lines()->current()->get() as $line) {
            if (! empty($line->serial_snapshot['deferred_serial_selection']) && empty($line->serial_snapshot['inventory_serial_ids'])) continue;
            if ($line->packing_source_snapshot === null) {
                $context = app(ShipmentSourceResolver::class)->contextForShipmentLine($line);
                $line->fill(['packing_routing_snapshot' => $context['routing_snapshot'] ?? null,
                    'packing_source_snapshot' => $context['source_rows'] ?? []]);
            }
            if (in_array($line->line_status, ['draft', 'pending_outbound', 'prepared'], true)
                && $this->shipmentNodes($line->packing_routing_snapshot)->isEmpty() && $this->isDirectDispatchableAccessory($line)) {
                // 冻结系统直发节点，使来源追溯、候选人员、实际装车及零提成都引用同一事实。
                $line->packing_routing_snapshot = ['routing_id' => null, 'version' => null, 'output_item_id' => (int) $line->item_id,
                    'direct_accessory' => true, 'operations' => [$this->directLoadingNode()]];
            }
            if ($line->isDirty()) $line->save();
        }
    }

    public function requirements(SalesShipment $shipment): array
    {
        return $shipment->lines()->current()->with('orderLine')->get()->map(function (SalesShipmentLine $line): array {
            // Frozen route/source choices remain historical facts, but readiness
            // must be checked against current formal production completion.
            $context = app(ShipmentSourceResolver::class)->contextForShipmentLine($line);
            if ($this->legacyPosted($line->shipment)) { $context['production_ready'] = true; $context['blockers'] = []; }
            $route = $line->packing_routing_snapshot;
            // Older drafts have no frozen packing context. Read the formal source resolver only;
            // a current route is never substituted for an already frozen historic route.
            if ($line->packing_source_snapshot === null) {
                $route = $context['routing_snapshot'] ?? null;
            }
            $selectedRoute = $line->shipment->packingContents()->where('shipment_line_id', $line->id)->orderBy('id')->first()?->routing_snapshot;
            $nodes = $this->shipmentNodes($selectedRoute ?? $route);
            $schemes = $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing')->groupBy('packaging_scheme_id')->map(fn ($group, $id) => [
                'id' => (int) $id,
                'name' => $group->first()['packaging_scheme_name'] ?? $group->first()['packaging_scheme_name_snapshot'] ?? '',
                'operations' => $group->map(fn ($node) => ['name' => $node['operation_name'], 'sequence' => $node['sequence']])->values()->all(),
            ])->values()->all();
            return ['shipment_line_id' => (int) $line->id, 'sales_order_line_id' => (int) $line->sales_order_line_id,
                'item_id' => (int) $line->item_id, 'item_name' => $line->orderLine?->item_name,
                'product_name' => $line->orderLine?->product_name, 'base_qty' => $line->base_qty,
                'serial_tracking_mode' => \App\Models\Erp\Item::find($line->item_id)?->serialTrackingMode() ?? 'none',
                'batch_no' => $line->batch_no, 'serial_ids' => $line->serial_snapshot['inventory_serial_ids'] ?? [],
                'serials' => DB::table('erp_inventory_serials')->whereIn('id', $line->serial_snapshot['inventory_serial_ids'] ?? [])->get(['id', 'serial_no'])->map(fn ($row) => (array) $row)->all(),
                'packing_required' => $nodes->isNotEmpty() || $this->requiresRouteSelection($line), 'requires_route_selection' => $this->requiresRouteSelection($line),
                'schemes' => $schemes, 'packing_route' => $this->routeIdentity($route),
                'production_ready' => $context['production_ready'], 'production_blockers' => $context['blockers'],
                'continuations' => $context['continuations'] ?? []];
        })->all();
    }

    public function routingCandidates(SalesShipment $shipment, int $lineId, array $filters): array
    {
        $line = $shipment->lines()->current()->with('orderLine')->findOrFail($lineId);
        $query = $this->candidateQuery($line)->when(trim((string) ($filters['keyword'] ?? '')) !== '',
            fn ($q) => $q->where(fn ($w) => $w->where('routing_no', 'like', '%'.trim($filters['keyword']).'%')
                ->orWhere('routing_name', 'like', '%'.trim($filters['keyword']).'%')));
        $page = $query->orderByDesc('version')->orderByDesc('id')->paginate(10, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $before = $this->packingMaterials($this->originRoute($line));
        $page->setCollection($page->getCollection()->map(function ($route) use ($before, $line) {
            $snapshot = app(ProductionMasterDataService::class)->snapshot($route, (int) $line->item_id);
            return ['id' => (int) $route->id, 'routing_no' => $route->routing_no, 'routing_name' => $route->routing_name,
                'version' => (int) $route->version, 'business_version' => (int) $route->business_version,
                'schemes' => $this->shipmentNodes($snapshot)->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing')->groupBy('packaging_scheme_id')->map(fn ($nodes, $id) => [
                    'id' => (int) $id, 'name' => $nodes->first()['packaging_scheme_name'] ?? '',
                    'operations' => $nodes->map(fn ($node) => ['name' => $node['operation_name'], 'sequence' => $node['sequence']])->values()->all()])->values()->all(),
                'before_materials' => $before, 'packaging_materials' => $this->packingMaterials($snapshot)];
        }));
        return $page->toArray();
    }

    public function savedRouteSelections(SalesShipment $shipment): array
    {
        return $shipment->packingContents()->current()->get(['shipment_line_id', 'routing_snapshot'])->map(fn ($content) =>
            $content->routing_snapshot['packing_route_selection'] ?? null)->filter()->unique('shipment_line_id')->values()->all();
    }

    /**
     * 设置发货作业及包裹。一个订单一张发货单，后来追加的明细要能接着配包裹：
     * 已开工（有人接单、计时、用料、试水结果）或已发出的包裹原样保留，只重建其余包裹。
     */
    public function configure(int $shipmentId, array $payload, object $actor): array
    {
        return $this->command('configure', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            $this->assertEditable($shipment);
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->packing_version) $this->fail('包装方案已变化，请刷新后重试。');
            if ($shipment->packingContents()->whereHas('shipmentLine', fn ($line) => $line->where('line_status', 'cancelled'))->exists()) {
                $this->fail('该发货单已有撤销商品的包裹记录，请保留原包裹和作业记录，新增商品另行安排发货。');
            }
            $lockedIds = $this->lockedPackageIds($shipment);
            $this->freezeRequirements($shipment);
            $this->assertProductionReady($shipment, null, true);
            $lines = $shipment->lines()->current()->get()->keyBy('id');
            $coverage = []; $seenSerials = [];
            foreach (ShipmentPackingContent::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $lockedIds)->current()->get() as $kept) {
                $coverage[$kept->shipment_line_id] = bcadd($coverage[$kept->shipment_line_id] ?? '0', (string) $kept->base_qty, 8);
                $seenSerials = array_merge($seenSerials, array_map('intval', $kept->serial_snapshot['inventory_serial_ids'] ?? []));
            }
            // 只有还没装进保留包裹的明细才需要（也才允许）重新配包裹
            $openLines = $lines->filter(fn ($line) => bccomp($coverage[$line->id] ?? '0', (string) $line->base_qty, 8) < 0);
            if ($openLines->isEmpty()) $this->fail('这张发货单的明细都已在开工或已发出的包裹里，不需要再设置。');
            $selections = array_values(array_filter((array) ($payload['packing_route_selections'] ?? []), fn ($row) => $openLines->has((int) ($row['shipment_line_id'] ?? 0))));
            // Candidate versions are locked and checked before replacing any packing contents or operations.
            $routes = $this->selectedRoutes($openLines, $selections, $actor, $shipment);
            $packages = (array) ($payload['packages'] ?? []);
            if ($packages === []) $this->fail('请添加包裹及其产品明细。');
            $lines = $openLines;

            // Validate the complete plan before replacing any selection. Partial requests must
            // not silently drop products, duplicate serials or mix another shipment's source.
            foreach ($packages as $packageIndex => $package) {
                if (empty($package['contents'])) $this->fail('每个包裹至少需要一项产品。');
                foreach ($package['contents'] as $row) {
                    $line = $lines->get((int) ($row['shipment_line_id'] ?? 0));
                    if (! $line) $this->fail('包裹产品必须属于当前发货单，已开工或已发出包裹里的产品不能再装。');
                    $quantity = CuttingDecimal::value($row['base_qty'] ?? '', 8, true);
                    $coverage[$line->id] = bcadd($coverage[$line->id] ?? '0', $quantity, 8);
                    $nodes = $this->shipmentNodes($routes[$line->id]);
                    $schemeId = (int) ($row['packaging_scheme_id'] ?? 0);
                    $packingNodes = $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
                    if ($packingNodes->isNotEmpty() && ! $packingNodes->contains(fn ($node) => (int) ($node['packaging_scheme_id'] ?? 0) === $schemeId)) {
                        $this->fail('所选包装方案不属于该产品冻结的工艺流程。');
                    }
                    if ($packingNodes->isEmpty() && $schemeId) $this->fail('当前产品未配置该包装方案。');
                    $serials = array_map('intval', (array) ($row['inventory_serial_ids'] ?? []));
                    $allowed = array_map('intval', (array) ($line->serial_snapshot['inventory_serial_ids'] ?? []));
                    if (count($serials) !== count(array_unique($serials)) || array_diff($serials, $allowed)
                        || array_intersect($seenSerials, $serials)) $this->fail('包裹序列号重复或不属于本次发货来源。');
                    $serialMode = \App\Models\Erp\Item::find($line->item_id)?->serialTrackingMode() ?? 'none';
                    if ($serialMode === 'required' && bccomp($quantity, (string) count($serials), 8) !== 0) $this->fail('包裹数量必须与所选序列号数量一致。');
                    if (bccomp($quantity, (string) count($serials), 8) < 0) $this->fail('包裹序列号数量不能超过该产品数量。');
                    if ($allowed === [] && $serials !== []) $this->fail('非序列号产品不能填写序列号。');
                    $seenSerials = array_merge($seenSerials, $serials);
                }
            }
            foreach ($lines as $line) {
                if (bccomp($coverage[$line->id] ?? '0', (string) $line->base_qty, 8) !== 0) $this->fail('所有包裹中该产品的数量合计必须等于本次发货数量。');
                if (array_diff((array) ($line->serial_snapshot['inventory_serial_ids'] ?? []), $seenSerials)) $this->fail('本次发货的每个序列号都必须分配到包裹。');
            }
            $replacedPackages = $shipment->packages()->whereNotIn('id', $lockedIds)->get(['id', 'package_no', 'freight_amount', 'remark'])->keyBy('package_no');
            $dropIds = $replacedPackages->pluck('id')->all();
            $dropOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $dropIds)->pluck('id')->all();
            ShipmentSerialResult::query()->where('shipment_id', $shipment->id)->whereIn('operation_id', $dropOps)->delete();
            ShipmentPackingOperation::query()->whereIn('id', $dropOps)->delete();
            ShipmentPackingContent::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $dropIds)->delete();
            SalesShipmentPackage::query()->whereIn('id', $dropIds)->delete();
            $nextNo = $this->packageNumbers($shipment);
            foreach (array_values($packages) as $package) {
                $packageNo = trim((string) ($package['package_no'] ?? ''));
                // 包裹配置不回显原运费和备注，按编号重建时保留调用方未提交的字段。
                if ($previous = $replacedPackages->get($packageNo)) $package += $previous->only(['freight_amount', 'remark']);
                $this->buildPackage($shipment, $package, $nextNo($packageNo), $lines, $routes);
            }
            $shipment->update(['packing_version' => (int) $shipment->packing_version + 1, 'packing_configured_at' => now(), 'business_version' => (int) $shipment->business_version + 1]);
            foreach ($shipment->lines()->current()->get() as $line) $this->resetSerialRound($line);
            $this->log($shipment->id, null, 'configure', $actor, ['package_count' => count($packages), 'kept_package_ids' => $lockedIds, 'packing_version' => $shipment->packing_version,
                'packing_route_selections' => array_values(array_filter(array_map(fn ($route) => $route['packing_route_selection'] ?? null, $routes)))]);
            return ['shipment_id' => $shipment->id, 'packing_version' => $shipment->packing_version];
        });
    }

    /**
     * 车间完工直接交接过来、追加到发货单上的设备：一台一个包裹，按冻结路线生成试水／打包作业。
     * 不动已有包裹；调用方已在事务内锁定发货单。
     * @param list<int> $lineIds
     * @return list<int> 新包裹 id
     */
    public function appendLinePackages(SalesShipment $shipment, array $lineIds, object $actor): array
    {
        $this->assertEditable($shipment);
        $this->freezeRequirements($shipment);
        $lines = $shipment->lines()->current()->whereIn('id', $lineIds)->get()->keyBy('id');
        if ($lines->count() !== count(array_unique($lineIds))) $this->fail('追加的发货明细不存在或已撤销。');
        $covered = ShipmentPackingContent::query()->current()->where('shipment_id', $shipment->id)
            ->whereIn('shipment_line_id', $lines->keys())->pluck('shipment_line_id')->all();
        $lines = $lines->except($covered);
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
            $shipmentNodes = $this->shipmentNodes($routes[$line->id])->sortBy('sequence')->values();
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
            foreach ($lines as $line) $this->resetSerialRound($line->fresh());
            $this->log($shipment->id, null, 'append_packages', $actor, ['shipment_line_ids' => $lines->keys()->all(), 'package_ids' => $ids, 'packing_version' => $shipment->packing_version]);
        }
        return $ids;
    }

    public function keptPackageIds(SalesShipment $shipment): array { return $this->lockedPackageIds($shipment); }

    /** 旧待发配件可能已有空包裹；在正式装车命令内补齐节点，保留包裹、内容与既有作业。 */
    public function ensureDirectLoadingOperations(SalesShipment $shipment, array $packageIds): void
    {
        $this->freezeRequirements($shipment);
        foreach ($shipment->packingContents()->current()->whereIn('package_id', $packageIds)->with('shipmentLine')->orderBy('id')->get() as $content) {
            $line = $content->shipmentLine;
            if ($this->requiresRouteSelection($line)) $this->fail(self::MISSING_SHIPMENT_ROUTE);
            if (! $this->isDirectDispatchableAccessory($line)) continue;
            $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
            $nodes = $this->shipmentNodes($route)->sortBy('sequence')->values();
            if ($nodes->isEmpty()) { $route = $line->packing_routing_snapshot; $nodes = $this->shipmentNodes($route)->values(); }
            if ($nodes->contains(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') !== 'loading')) continue;
            foreach ($nodes as $index => $node) {
                if ($shipment->packingOperations()->where('package_id', $content->package_id)->where('status', '!=', 'CANCELLED')
                    ->where('shipment_operation_type_snapshot', 'loading')->where('routing_operation_id', $node['routing_operation_id'] ?? null)
                    ->whereJsonContains('packing_content_ids', (int) $content->id)->exists()) continue;
                ShipmentPackingOperation::create(['shipment_id' => $shipment->id, 'package_id' => $content->package_id,
                    'routing_id' => $route['routing_id'] ?? null, 'routing_version_snapshot' => $route['version'] ?? null,
                    'routing_operation_id' => $node['routing_operation_id'] ?? null, 'operation_id' => $node['operation_id'] ?? 0,
                    'operation_code_snapshot' => $node['operation_no'] ?? null, 'operation_name_snapshot' => $node['operation_name'],
                    'shipment_operation_type_snapshot' => 'loading', 'is_public_snapshot' => (bool) ($node['is_public'] ?? true),
                    'performance_rate_snapshot' => $node['performance_rate'] ?? null, 'sequence' => (int) $node['sequence'],
                    'chain_key' => 'direct-loading-'.$content->id.'-'.$index, 'packing_content_ids' => [(int) $content->id],
                    'planned_base_qty' => $content->base_qty, 'packaging_materials_snapshot' => [],
                    'quality_mode_snapshot' => $node['quality_mode'] ?? 'none', 'status' => 'READY']);
            }
        }
    }

    /** 已开工（有人接单、计时、用料、有试水结果）或已发出的包裹：重设包裹时原样保留 */
    private function lockedPackageIds(SalesShipment $shipment): array
    {
        $ops = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id);
        $opIds = (clone $ops)->pluck('id');
        $started = (clone $ops)->where(fn ($q) => $q->whereNotNull('claimed_at')->orWhereIn('status', ['IN_PROGRESS', 'WAIT_QUALITY', 'COMPLETED'])
            ->orWhereIn('id', ShipmentPackingLaborSession::query()->whereIn('operation_id', $opIds)->select('operation_id'))
            ->orWhereIn('id', ShipmentPackingMaterial::query()->whereIn('operation_id', $opIds)->select('operation_id'))
            ->orWhereIn('id', ShipmentSerialResult::query()->whereIn('operation_id', $opIds)->where('status', '!=', 'waiting')->select('operation_id')))
            ->pluck('package_id');
        return $shipment->packages()->where(fn ($q) => $q->where('package_status', 'shipped')->orWhereIn('id', $started)
            ->orWhereIn('id', $this->outbound->openDispatchPackageIds((int) $shipment->id)))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** 供工位服务生成不重复的包裹号。 */
    public function allocatePackageNo(SalesShipment $shipment): string
    {
        return ($this->packageNumbers($shipment))('');
    }

    /** 供工位服务记录负责人/协同人（沿用同一幂等逻辑）。 */
    public function recordParticipant(ShipmentPackingOperation $op, object $user, string $role, int $actorId): void
    {
        $this->participant($op, $user, $role, $actorId);
    }

    /** 包裹编号：发货单号-01、-02……接着已有的编号往下排，手填的不能和已有的重复 */
    private function packageNumbers(SalesShipment $shipment): \Closure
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

    private function buildPackage(SalesShipment $shipment, array $package, string $packageNo, $lines, array $routes, bool $deferPacking = false): SalesShipmentPackage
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
                    $allNodes = $this->shipmentNodes($route)->sortBy('sequence')->values();
                    if ($allNodes->isEmpty() && $this->isDirectDispatchableAccessory($line)) $allNodes = collect([$this->directLoadingNode()]);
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

    /** 工序未指定人员时开放；指定后仅配置的员工可接。 */
    public static function forConfiguredWorker($query, int $employeeId)
    {
        return $query->where(fn ($eligible) => $eligible
            ->whereNotExists(fn ($workers) => $workers->selectRaw('1')->from('erp_production_operation_workers as configured_worker')
                ->whereColumn('configured_worker.operation_id', 'erp_shipment_packing_operations.operation_id'))
            ->orWhereExists(fn ($worker) => $worker->selectRaw('1')->from('erp_production_operation_workers as matching_worker')
                ->whereColumn('matching_worker.operation_id', 'erp_shipment_packing_operations.operation_id')
                ->where('matching_worker.employee_legacy_id', $employeeId)));
    }

    public function action(int $operationId, string $action, array $payload, object $actor): array
    {
        $shipmentId = (int) ShipmentPackingOperation::query()->whereKey($operationId)->value('shipment_id');
        return $this->command($action, $shipmentId, $payload + ['operation_id' => $operationId], $actor, function (SalesShipment $shipment) use ($operationId, $action, $payload, $actor): array {
            $op = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($operationId);
            if ($action === 'add_tracking') {
                if (! $this->outbound->terminalOperation($op, (int) $actor->legacy_id, true)) $this->fail('请由本单作业参与人补录运单号。');
                $batch = $shipment->dispatches()->whereJsonContains('package_ids', (int) $op->package_id)->lockForUpdate()->findOrFail($payload['dispatch_id']);
                app(SalesShipmentApplicationService::class)->recordTracking($shipment, $batch, $payload['tracking_no'], $actor->nickname ?: $actor->username);
                return ['shipment_id' => (int) $shipment->id, 'operation_id' => (int) $op->id];
            }
            $this->assertEditable($shipment);
            $preparation = in_array($action, ['claim', 'materials', 'request_products', 'confirm_kitting', 'withdraw_outbound'], true);
            if (! in_array($shipment->shipment_status, $preparation ? ['pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'] : ['prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('设备移至待发区后才能开始发货作业。');
            if ((int) $op->business_version !== (int) ($payload['expected_version'] ?? 0)) $this->fail('包装工序已变化，请刷新后重试。');
            $actorId = (int) $actor->legacy_id;
            $outboundActions = ['request_dispatch', 'confirm_dispatch', 'dispatch_now', 'withdraw_outbound', 'confirm_kitting', 'request_products', 'materials'];
            if ($op->status === 'CANCELLED' || ($op->status === 'COMPLETED' && ! in_array($action, $outboundActions, true))) {
                $this->fail('已完成或取消的包装工序不能再次操作。');
            }
            if ($action === 'claim') {
                if (! self::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists())
                    $this->fail('你不在该工序配置的作业人员中，不能接单。');
                if (! app(ShipmentPackingKittingService::class)->canPrepare($op) || $op->owner_legacy_id) $this->fail('该工序尚未就绪或已被他人接单。');
                $op->fill(['owner_legacy_id' => $actorId, 'claimed_at' => now()]);
                $this->participant($op, $actor, 'OWNER', $actorId);
            } elseif ($action === 'collaborators') {
                $this->assertOwner($op, $actorId);
                $ids = array_values(array_unique(array_map('intval', (array) ($payload['employee_legacy_ids'] ?? []))));
                $ids = array_values(array_diff($ids, [$actorId]));
                $users = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)->whereIn(DB::raw('LOWER(status)'), ['normal', 'active'])->get();
                if ($users->count() !== count($ids)) $this->fail('协同人必须选择现有启用账号。');
                $auth = app(AuthContextService::class);
                foreach ($users as $user) {
                    if (! $auth->isSuperAdmin($user) && ! in_array('sales_order.shipment.packing.execute', $auth->permissionCodes($user), true)) $this->fail('所选协同人没有包装执行权限。');
                }
                $workers = \App\Models\Erp\ProductionOperationWorker::query()->where('operation_id', $op->operation_id)->lockForUpdate()->pluck('employee_legacy_id')->map(fn ($id) => (int) $id);
                if ($op->operation_id && $workers->isNotEmpty() && array_diff($ids, $workers->all())) $this->fail('协同人必须选择本工序指定的人员；未指定人员的工序才可选全部作业人员。');
                // 已在协同的人保留；新增协同人须是有效的生产工人档案。
                $current = $op->participants()->where('role', 'COLLABORATOR')->where('is_active', true)->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all();
                foreach ($users as $user) {
                    if (! in_array((int) $user->legacy_id, $current, true) && ! app(BusinessStaffService::class)->isActive((int) $user->legacy_id, 'production_worker'))
                        $this->fail(($user->nickname ?: $user->username).' 不是有效的生产工人，请先在“系统管理 / 业务员档案”登记并启用。');
                }
                $removed = $op->participants()->where('role', 'COLLABORATOR')->whereNotIn('employee_legacy_id', $ids)->pluck('employee_legacy_id');
                if ($op->laborSessions()->whereIn('employee_legacy_id', $removed)->where('status', 'ACTIVE')->exists()) $this->fail('仍在计时的协同人须先暂停自己的作业。');
                $op->participants()->where('role', 'COLLABORATOR')->whereNotIn('employee_legacy_id', $ids)->update(['is_active' => false]);
                foreach ($users as $user) $this->participant($op, $user, 'COLLABORATOR', $actorId);
            } elseif (in_array($action, ['start', 'pause'], true)) {
                if ($action === 'start') {
                    // 2026-12-01 重设计：试水、打包统一“开始即接单”，未接单且有资格的人员点开始直接认领并计时。
                    if (! $op->owner_legacy_id && $op->status === 'READY') {
                        if (! self::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists())
                            $this->fail('你不在该工序配置的作业人员中，不能开始作业。');
                        if (! app(ShipmentPackingKittingService::class)->canPrepare($op))
                            $this->fail('该工序尚未就绪，暂不能开始作业。');
                        $op->fill(['owner_legacy_id' => $actorId, 'claimed_at' => now()]);
                        $this->participant($op, $actor, 'OWNER', $actorId);
                    }
                    if (! $op->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists()) $this->fail('只有接单人选择的参与人员可以记录本人工时。');
                    // 现场建包已开表，领料和准备也计入打包工时；暂停后继续仍属同次作业，完工时再强制齐套。
                    if ($op->shipment_operation_type_snapshot !== 'packing' || $op->status !== 'IN_PROGRESS') {
                        app(ShipmentPackingKittingService::class)->assertConfirmed($op);
                    }
                    // The same employee row also serializes ordinary production starts, so
                    // simultaneous commands in separate tasks cannot both open a timer.
                    DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->lockForUpdate()->first();
                    \App\Services\Erp\Manufacturing\DispositionLaborService::assertNotTiming($actorId);
                    if ($op->status === 'READY') {
                        $this->assertOwner($op, $actorId);
                        $this->assertProductionReady($shipment, $op->contents()->current()->pluck('shipment_line_id')->all());
                        $op->fill(['status' => 'IN_PROGRESS', 'started_at' => $op->started_at ?: now()]);
                    }
                    if ($op->status !== 'IN_PROGRESS') $this->fail('工序尚未开工，协同人不能先开始作业。');
                    ShipmentPackingLaborSession::create(['operation_id' => $op->id, 'employee_legacy_id' => $actorId, 'status' => 'ACTIVE', 'started_at' => now()]);
                } else {
                    if (! $op->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists()) $this->fail('只有接单人选择的参与人员可以记录本人工时。');
                    $session = $op->laborSessions()->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->lockForUpdate()->first();
                    if (! $session) $this->fail('本人没有正在计时的作业。');
                    $this->closeSession($session, 'PAUSED');
                }
            } elseif ($action === 'confirm_kitting') {
                $this->assertOwner($op, $actorId);
                app(ShipmentPackingKittingService::class)->confirm($op, $payload, $actor);
            } elseif ($action === 'request_products') {
                $this->assertOwner($op, $actorId);
                $payload['application_id'] = (int) $this->outbound->requestProducts($shipment, $op, $payload['products'] ?? [], $actor)->id;
            } elseif ($action === 'dispatch_now') {
                $payload['dispatch_no'] = $this->outbound->dispatchNow($shipment, $op, $payload, $actor);
            } elseif ($action === 'materials') {
                $this->assertOwner($op, $actorId);
                $payload['application_id'] = (int) $this->outbound->requestMaterials($shipment, $op, array_values($payload['materials'] ?? []), $actor)->id;
            } elseif ($action === 'request_dispatch') {
                $this->assertOwner($op, $actorId);
                $payload['application_id'] = (int) $this->outbound->requestDispatch($shipment, $op, $payload, $actor)->id;
            } elseif ($action === 'confirm_dispatch') {
                $this->assertOwner($op, $actorId);
                $this->outbound->confirmDispatch($shipment, $op, (int) ($payload['application_id'] ?? 0), $actor);
            } elseif ($action === 'withdraw_outbound') {
                $this->assertOwner($op, $actorId);
                $this->outbound->withdraw($op, (int) ($payload['application_id'] ?? 0), $actor);
            } elseif ($action === 'complete') {
                $payload = $this->completeOperation($op, $payload, $actor);
            } elseif ($action === 'inspect') {
                if (! empty($payload['complete_before_inspect'])) {
                    $this->assertOwner($op, $actorId);
                    if ($op->shipment_operation_type_snapshot !== 'water_test') $this->fail('仅试水工序支持检验并完工。');
                    if (($payload['result'] ?? '') === 'failed' && trim((string) ($payload['reason'] ?? '')) === '') $this->fail('请填写试水不合格原因。');
                    $auth = app(AuthContextService::class);
                    if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true)) $this->fail('没有发货质检权限。');
                    $lines = $this->serialLines($op);
                    $waitingIds = $lines->isEmpty() ? [] : $this->selectedSerialLines($op, $payload)->filter(fn ($line) =>
                        ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                            ->where('round', $line->quality_round)->where('status', 'waiting')->exists())
                        ->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])->all();
                    if ($waitingIds !== [] || ($lines->isEmpty() && $op->status === 'IN_PROGRESS')) {
                        if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.execute', $auth->permissionCodes($actor), true)) $this->fail('没有发货作业权限。');
                        $this->completeOperation($op, ['inventory_serial_ids' => $waitingIds,
                            'completed_base_qty' => $lines->isEmpty() ? (string) $op->contents()->current()->sum('base_qty') : count($waitingIds)], $actor);
                    }
                }
                $media = app(ProductionMediaService::class)->normalize($payload['media'] ?? [], $actor, 'inspect');
                $payload['media'] = $media;
                $op->media = array_merge($op->media ?? [], $media);
                if ($this->serialLines($op)->isNotEmpty()) {
                    $this->inspectSerials($op, $payload, $actor, $media);
                } else {
                if ($op->status !== 'WAIT_QUALITY') $this->fail('该包装工序当前不处于待质检状态。');
                $auth = app(AuthContextService::class);
                if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true)) $this->fail('没有包装质检权限。');
                if (! in_array($payload['result'] ?? '', ['passed', 'failed'], true)) $this->fail('请选择合格或不合格。');
                $passed = $payload['result'] === 'passed';
                $op->fill(['quality_result' => $payload['result'], 'inspected_by_legacy_id' => $actorId,
                    'inspected_at' => now(), 'inspection_remark' => $payload['reason'] ?? null,
                    'status' => $passed ? 'COMPLETED' : 'READY', 'completed_at' => $passed ? now() : null]);
                }
            } else $this->fail('未知包装工序动作。');
            $op->business_version = (int) $op->business_version + 1;
            $op->save();
            if (! in_array($action, $outboundActions, true) && $this->serialLines($op)->isNotEmpty()) { $this->refreshSerialOperations((int) $op->package_id); $op->refresh(); }
            if ($this->serialLines($op)->isEmpty() && in_array($action, ['complete', 'inspect'], true) && $op->status === 'COMPLETED') {
                $next = ShipmentPackingOperation::query()->where('package_id', $op->package_id)->where('chain_key', $op->chain_key)->where('sequence', '>', $op->sequence)->orderBy('sequence')->lockForUpdate()->first();
                if ($next && $next->status === 'WAITING') $next->update(['status' => 'READY', 'business_version' => (int) $next->business_version + 1]);
                if (! ShipmentPackingOperation::query()->where('package_id', $op->package_id)->where('shipment_operation_type_snapshot', '!=', 'loading')->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->exists()) $op->package()->update(['package_status' => 'packed']);
            }
            $this->log($shipment->id, $op->id, $action, $actor, collect($payload)->except(['client_command_id'])->all());
            return ['shipment_id' => (int) $shipment->id, 'operation_id' => (int) $op->id, 'status' => $op->status,
                'business_version' => (int) $op->business_version, 'application_id' => $payload['application_id'] ?? null,
                'dispatch_no' => $payload['dispatch_no'] ?? null];
        });
    }

    public function assertReady(SalesShipment $shipment, ?array $packageIds = null): void
    {
        $contents = $shipment->packingContents()->current()->when($packageIds !== null, fn ($q) => $q->whereIn('package_id', $packageIds))->get();
        $this->assertProductionReady($shipment, $contents->pluck('shipment_line_id')->all());
        foreach ($contents as $content) {
            $line = $shipment->lines()->findOrFail($content->shipment_line_id);
            if ($line->line_status !== 'prepared' && ! ($line->line_status === 'outbound_posted' && $this->legacyPosted($shipment))) $this->fail('所选设备尚未在待发区就绪。');
            $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
            if ($route === null && $line->packing_source_snapshot === null) $route = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null;
            if (! $this->isDirectDispatchableAccessory($line) && $this->shipmentNodes($route)->isEmpty()) $this->fail(self::MISSING_SHIPMENT_ROUTE);
            // 2026-12-01 重设计：三类路线（车间试水→打包→发货、大件打包→发货、小件仅发货）均合法；
            // 发运解绑末道 loading 作业（确认发运时自动完成并记参与人），此处只校验发运前的前置作业（试水、打包）已全部完成。
            $preDispatchNodes = $this->shipmentNodes($route)->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') !== 'loading');
            if ($preDispatchNodes->isEmpty()) continue;
            $operations = ShipmentPackingOperation::query()->where('package_id', $content->package_id)
                ->where('status', '!=', 'CANCELLED')
                ->where('shipment_operation_type_snapshot', '!=', 'loading')
                ->whereJsonContains('packing_content_ids', (int) $content->id)->get();
            if ($operations->isEmpty()) $this->fail('包裹缺少对应产品的前置发货作业（试水/打包）。');
            foreach ($preDispatchNodes as $node) {
                if (($node['shipment_operation_type'] ?? 'packing') === 'packing' && $content->packaging_scheme_id
                    && (int) ($node['packaging_scheme_id'] ?? 0) !== (int) $content->packaging_scheme_id) continue;
                if (! $operations->contains('routing_operation_id', $node['routing_operation_id'] ?? null))
                    $this->fail('包裹尚未生成完整的前置发货作业，请先完成现场打包。');
            }
            foreach ($operations as $operation) {
                $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
                if (count($serialIds) === 1 && ShipmentSerialResult::query()->where('operation_id', $operation->id)->where('shipment_line_id', $line->id)->exists()) {
                    if (! ShipmentSerialResult::query()->where('operation_id', $operation->id)->where('shipment_line_id', $line->id)
                        ->where('round', $line->quality_round)->where('status', 'completed')->exists()) $this->fail('所选设备的本轮前置发货作业尚未全部合格完成。');
                }
                if ($operation->status !== 'COMPLETED') $this->fail('所选包裹的前置发货作业尚未完成，混装配件也须一并完成。');
            }
        }
        if ($contents->isEmpty()) $this->fail('请先配置真实包裹及产品明细。');
    }

    public function dispatchablePackages(SalesShipment $shipment): array
    {
        // 每次发出记一条：这次的包裹共用一个快递公司和运单号；以发出时填的为准，没填才看包裹原来的
        $dispatchOf = [];
        foreach ($shipment->dispatches()->orderBy('id')->get() as $dispatch) {
            foreach ((array) $dispatch->package_ids as $packageId) $dispatchOf[(int) $packageId] = $dispatch;
        }
        $serialNos = \App\Models\Erp\InventorySerial::query()->whereIn('id', ShipmentPackingContent::query()->where('shipment_id', $shipment->id)->get()
            ->flatMap(fn ($c) => $c->serial_snapshot['inventory_serial_ids'] ?? [])->unique()->values()->all())->pluck('serial_no', 'id');
        $requested = $this->outbound->openDispatchPackageIds((int) $shipment->id);
        return $shipment->packages()->where('package_status', '!=', 'cancelled')->orderBy('id')->get()->map(function ($package) use ($shipment, $dispatchOf, $serialNos, $requested): array {
            $blockers = [];
            $dispatchPending = in_array((int) $package->id, $requested, true);
            if ($package->package_status === 'shipped') $blockers[] = '该包裹已经发出。';
            else try {
                $this->assertReady($shipment, [(int) $package->id]);
                app(ShipmentPackingKittingService::class)->assertDispatchReady($shipment, [(int) $package->id]);
            }
            catch (ValidationException $exception) { $blockers = array_values(array_unique(collect($exception->errors())->flatten()->all())); }
            $contents = $package->packingContents()->current()->with('shipmentLine.orderLine')->get()->map(function ($c) use ($serialNos): string {
                $order = $c->shipmentLine?->orderLine;
                $name = $order?->item_name ?: ($order?->product_name ?: '');
                $serials = collect($c->serial_snapshot['inventory_serial_ids'] ?? [])->map(fn ($id) => $serialNos[$id] ?? null)->filter()->implode('、');
                return trim($name.' × '.rtrim(rtrim((string) $c->base_qty, '0'), '.').($serials !== '' ? '（'.$serials.'）' : ''));
            })->implode('；');
            $dispatch = $dispatchOf[(int) $package->id] ?? null;
            return ['id' => (int) $package->id, 'package_no' => $package->package_no, 'package_status' => $package->package_status,
                'ready' => $blockers === [], 'blockers' => $blockers, 'dispatch_pending' => $dispatchPending, 'contents_text' => $contents,
                'dispatch_no' => $dispatch?->dispatch_no, 'dispatched_at' => $dispatch?->dispatched_at?->toDateTimeString(),
                'carrier_name' => $dispatch ? $dispatch->carrier_name : $package->carrier_name, 'tracking_no' => $dispatch ? $dispatch->tracking_no : $package->tracking_no];
        })->all();
    }

    public function assertCanCancel(SalesShipment $shipment): void
    {
        if ($shipment->packingOperations()->whereNotNull('started_at')->exists()) $this->fail('该发货单已发生包装作业，请先核对包装用料及工时，不能直接取消或删除。');
    }

    /** 调用方已在同一订单变更事务内撤销明细；冻结成员仍供历史工时、耗料分摊，不能改成剩余商品。 */
    public function cancelOrderLines(SalesShipment $shipment, array $lineIds, object $actor): void
    {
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
                $this->refreshSerialOperations((int) $packageId, $operations->where('package_id', $packageId)->pluck('id')->map('intval')->all());
            }
        }
    }

    public function projection(ShipmentPackingOperation $op, int $actorId, array $filters = []): array
    {
        $op->loadMissing(['package', 'participants', 'materials.item']);
        $labor = $op->laborSessions();
        $totals = (clone $labor)->selectRaw("employee_legacy_id, COUNT(*) as session_count,
            SUM(CASE WHEN ended_at IS NOT NULL THEN actual_labor_minutes ELSE 0 END) as closed_minutes,
            SUM(CASE WHEN status='ACTIVE' THEN 1 ELSE 0 END) as active_count,
            MAX(CASE WHEN status='ACTIVE' THEN started_at ELSE NULL END) as active_started_at")
            ->groupBy('employee_legacy_id')->get()->keyBy('employee_legacy_id');
        $participants = $op->participants->map(fn ($row) => ['employee_legacy_id' => (int) $row->employee_legacy_id,
            'name' => $row->employee_name_snapshot, 'role' => $row->role, 'is_active' => (bool) $row->is_active,
            'actual_labor_minutes' => bcadd((string) ($totals[$row->employee_legacy_id]->closed_minutes ?? 0), '0', 2),
            'has_labor' => (int) ($totals[$row->employee_legacy_id]->session_count ?? 0) > 0,
            'is_timing' => (int) ($totals[$row->employee_legacy_id]->active_count ?? 0) > 0,
            'started_at' => ($started = $totals[$row->employee_legacy_id]->active_started_at ?? null) ? \Illuminate\Support\Carbon::parse($started)->toIso8601String() : null])->values()->all();
        $sessions = (clone $labor)->orderByDesc('id')->paginate(10, ['*'], 'labor_page', max(1, (int) ($filters['labor_page'] ?? 1)));
        $names = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $sessions->getCollection()->pluck('employee_legacy_id'))
            ->get(['legacy_id', 'nickname', 'username'])->keyBy('legacy_id');
        $sessions->setCollection($sessions->getCollection()->map(fn ($row) => [
            'id' => (int) $row->id, 'employee_legacy_id' => (int) $row->employee_legacy_id,
            'employee_name' => ($names[$row->employee_legacy_id]->nickname ?? '') ?: ($names[$row->employee_legacy_id]->username ?? null),
            'status' => $row->status, 'started_at' => $row->started_at?->toISOString(), 'ended_at' => $row->ended_at?->toISOString(),
            'end_reason' => $row->ended_at ? $row->status : null, 'actual_labor_minutes' => $row->actual_labor_minutes]));
        $me = collect($participants)->firstWhere('employee_legacy_id', $actorId);
        $active = ! in_array($op->status, ['COMPLETED', 'CANCELLED'], true);
        $ownerCanApply = (int) $op->owner_legacy_id === $actorId && app(ShipmentPackingKittingService::class)->canReceive($op);
        $pendingMaterials = $ownerCanApply && ! empty($op->packaging_materials_snapshot) && $this->outbound->hasPendingMaterials($op);
        $kitting = app(ShipmentPackingKittingService::class)->projection($op, $actorId);
        $myOpen = (clone $labor)->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->orderByDesc('id')->first();
        $sharePlan = null;
        $contents = $op->contents()->when($op->status !== 'CANCELLED', fn ($query) => $query->current())->with('shipmentLine.orderLine')->get();
        $historical = $op->status === 'CANCELLED' || ($op->status === 'COMPLETED' && $contents->isEmpty());
        if ($historical && $contents->isEmpty()) $contents = $op->contents()->with('shipmentLine.orderLine')->get();
        $currentQuantity = $contents->reduce(fn ($quantity, $content) => bcadd($quantity, (string) $content->base_qty, 8), '0');
        $serialResults = $historical ? [] : $this->operationSerialResults($op, $actorId);
        // 页面与继续执行只算当前商品，原始计划及成员保留给历史事实分摊。
        $completedQuantity = $historical ? (string) $op->completed_base_qty : ($serialResults !== []
            ? bcadd((string) collect($serialResults)->where('status', 'completed')->count(), $this->completedAnonymousQuantity($op), 8)
            : (bccomp((string) $op->completed_base_qty, $currentQuantity, 8) > 0 ? $currentQuantity : (string) $op->completed_base_qty));
        return ['id' => (int) $op->id, 'shipment_id' => (int) $op->shipment_id, 'package_id' => (int) $op->package_id, 'share_plan' => $sharePlan,
            'production_operation_id' => $op->operation_id ? (int) $op->operation_id : null,
            'package_no' => $op->package?->package_no, 'operation_name' => $op->operation_name_snapshot,
            'is_public_snapshot' => (bool) $op->is_public_snapshot,
            'stage_name' => $op->stage_name_snapshot, 'sequence' => (int) $op->sequence, 'status' => $op->status,
            'quality_result' => $op->quality_result, 'media' => $op->media ?? [],
            'shipment_operation_type' => $op->shipment_operation_type_snapshot,
            'serial_results' => $serialResults, 'kitting' => $kitting,
            'owner_legacy_id' => $op->owner_legacy_id ? (int) $op->owner_legacy_id : null,
            'planned_base_qty' => $currentQuantity, 'completed_base_qty' => $completedQuantity,
            'business_version' => (int) $op->business_version, 'participants' => $participants,
            'shipment_no' => $op->shipment?->shipment_no, 'shipment_version' => (int) ($op->shipment?->business_version ?? 0),
            'order_info' => $this->orderInfo($op),
            'operation_notes' => $op->shipment ? app(OperationNoteService::class)->forShipmentStation(
                $op->shipment,
                (string) $op->shipment_operation_type_snapshot,
                $contents->pluck('sales_order_line_id')->filter()->map('intval')->unique()->values()->all(),
                $op
            ) : ['sales_note' => null, 'supervisor_note' => null],
            'workshop_reference' => app(\App\Services\Erp\Manufacturing\WorkshopReferenceService::class)->forShipmentOperation($op),
            // 和生产任务页一样：我这道累计用了多久、是否在计时（开始时间给小程序走秒）
            'my' => ['is_participant' => (bool) $me, 'role' => $me['role'] ?? null, 'timing' => (bool) $myOpen,
                'started_at' => $myOpen?->started_at?->toIso8601String(),
                'closed_minutes' => (float) bcadd((string) (clone $labor)->where('employee_legacy_id', $actorId)->whereNotNull('ended_at')->sum('actual_labor_minutes'), '0', 2)],
            'labor' => ['schema_ready' => true, 'closed_minutes' => bcadd((string) (clone $labor)->whereNotNull('ended_at')->sum('actual_labor_minutes'), '0', 2),
                'active_count' => (clone $labor)->where('status', 'ACTIVE')->count(),
                'my_active_session_id' => (clone $labor)->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->value('id'),
                'shared' => false, 'sessions' => $sessions->toArray()],
            'contents' => $contents->map(fn ($row) => [
                'id' => $row->id, 'product_name' => $row->shipmentLine?->orderLine?->product_name,
                'item_name' => $row->shipmentLine?->orderLine?->item_name, 'base_qty' => $row->base_qty,
                'packaging_scheme_name' => $row->packaging_scheme_name_snapshot,
                'inventory_serial_ids' => $row->serial_snapshot['inventory_serial_ids'] ?? [],
                'serial_nos' => DB::table('erp_inventory_serials')->whereIn('id', $row->serial_snapshot['inventory_serial_ids'] ?? [])->pluck('serial_no')->all()])->all(),
            'material_requirements' => collect($op->packaging_materials_snapshot ?? [])->map(fn ($row) => [
                'item_id' => (int) $row['component_item_id'], 'item_name' => DB::table('erp_items')->where('id', $row['component_item_id'])->value('item_name'),
                'required_base_qty' => bcmul((string) $row['base_qty_per_output_unit'], $currentQuantity, 8)])->all(),
            'materials' => $op->materials->map(fn ($row) => ['id' => $row->id, 'item_name' => $row->item?->item_name,
                'inventory_balance_id' => $row->inventory_balance_id, 'base_qty' => $row->base_qty, 'usage_snapshot' => $row->usage_snapshot, 'posted_at' => $row->posted_at])->all(),
            'allowed_actions' => [
                'claim' => $active && ! $op->owner_legacy_id && app(ShipmentPackingKittingService::class)->canPrepare($op)
                    && self::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists(),
                'collaborators' => $active && (int) $op->owner_legacy_id === $actorId,
                'start' => $active && (! $kitting || $kitting['confirmed'] || ($op->shipment_operation_type_snapshot === 'packing' && $op->status === 'IN_PROGRESS')) && (
                    ($me && $me['is_active'] && ! $me['is_timing'] && ($op->status === 'IN_PROGRESS' || ((int) $op->owner_legacy_id === $actorId && $op->status === 'READY')))
                    || (! $op->owner_legacy_id && $op->status === 'READY' && app(ShipmentPackingKittingService::class)->canPrepare($op)
                        && self::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists())
                ),
                'pause' => $active && $me && $me['is_timing'],
                'materials' => $ownerCanApply && ! $pendingMaterials && ! empty($op->packaging_materials_snapshot),
                'complete' => $ownerCanApply && $op->status === 'IN_PROGRESS' && ! $pendingMaterials && (! $kitting || $kitting['confirmed']),
                'inspect' => $active && ($op->status === 'WAIT_QUALITY' || collect($serialResults)->contains(fn ($row) => $row['allowed_actions']['inspect'])),
            ]];
    }

    public function resetSerialRound(SalesShipmentLine $line): void
    {
        if (in_array($line->line_status, ['cancelled', 'replaced'], true)) return;
        if ($this->legacyPosted($line->shipment)) return;
        $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
        if (count($serialIds) !== 1 || bccomp((string) $line->base_qty, '1', 8) !== 0) return;
        $contents = ShipmentPackingContent::query()->where('shipment_line_id', $line->id)->get();
        foreach ($contents as $content) {
            foreach (ShipmentPackingOperation::query()->where('package_id', $content->package_id)->where('status', '!=', 'CANCELLED')->whereJsonContains('packing_content_ids', (int) $content->id)->get() as $op) {
                ShipmentSerialResult::firstOrCreate(['operation_id' => $op->id, 'shipment_line_id' => $line->id, 'round' => (int) $line->quality_round],
                    ['shipment_id' => $line->shipment_id, 'inventory_serial_id' => $serialIds[0], 'status' => 'waiting']);
            }
            $this->refreshSerialOperations((int) $content->package_id);
        }
    }

    private function serialLines(ShipmentPackingOperation $op)
    {
        if ($this->legacyPosted($op->shipment)) return collect();
        return SalesShipmentLine::query()->current()->whereIn('id', $op->contents()->pluck('shipment_line_id'))->get()
            ->filter(fn ($line) => count($line->serial_snapshot['inventory_serial_ids'] ?? []) === 1 && bccomp((string) $line->base_qty, '1', 8) === 0);
    }

    private function legacyPosted(SalesShipment $shipment): bool
    {
        return DB::table('erp_inventory_transactions')->where('source_type', 'sales_shipment')->where('source_id', $shipment->id)
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->exists();
    }

    private function precedingCompleted(ShipmentPackingOperation $op, SalesShipmentLine $line): bool
    {
        foreach (ShipmentPackingOperation::query()->where('package_id', $op->package_id)->where('chain_key', $op->chain_key)->where('sequence', '<', $op->sequence)->get() as $previous) {
            if (! ShipmentSerialResult::query()->where('operation_id', $previous->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->where('status', 'completed')->exists()) return false;
        }
        return true;
    }

    private function selectedSerialLines(ShipmentPackingOperation $op, array $payload)
    {
        $ids = array_values(array_unique(array_map('intval', $payload['inventory_serial_ids'] ?? [])));
        $lines = $this->serialLines($op)->filter(fn ($line) => in_array((int) ($line->serial_snapshot['inventory_serial_ids'][0] ?? 0), $ids, true));
        if ($ids === [] || $lines->count() !== count($ids) || $lines->contains(fn ($line) => $line->line_status !== 'prepared')) $this->fail('请选择本作业中仍在待发区的对应设备。');
        return $lines;
    }

    private function completeOperation(ShipmentPackingOperation $op, array $payload, object $actor): array
    {
        $actorId = (int) $actor->legacy_id;
        $this->assertOwner($op, $actorId);
        if ($op->status !== 'IN_PROGRESS') $this->fail('只有加工中的包装工序可以完成。');
        $this->outbound->assertNoPendingMaterials($op);
        app(ShipmentPackingKittingService::class)->assertConfirmed($op);
        $media = app(ProductionMediaService::class)->normalize($payload['media'] ?? [], $actor, 'complete');
        $payload['media'] = $media;
        $op->media = array_merge($op->media ?? [], $media);
        if ($this->serialLines($op)->isNotEmpty()) {
            if ($op->shipment_operation_type_snapshot === 'packing' && empty($payload['inventory_serial_ids'])) {
                $payload['inventory_serial_ids'] = $this->serialLines($op)->filter(fn ($line) => $line->line_status === 'prepared'
                    && ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                        ->where('round', $line->quality_round)->where('status', 'waiting')->exists())
                    ->map(fn ($line) => (int) $line->serial_snapshot['inventory_serial_ids'][0])->values()->all();
            }
            $this->completeSerials($op, $payload, $actor, $media);
        } else {
        $currentQuantity = (string) $op->contents()->current()->sum('base_qty');
        if (bccomp(CuttingDecimal::value($payload['completed_base_qty'] ?? '', 8, true), $currentQuantity, 8) !== 0) $this->fail('完成数量必须等于本工序仍有效的包裹产品数量；不足的产品不能随包裹发货。');
        foreach ($op->packaging_materials_snapshot ?? [] as $required) {
            if (! $op->materials()->where('item_id', $required['component_item_id'])->whereNotNull('posted_at')->exists()) $this->fail('本工序配置的包装材料尚未登记正式库存耗用。');
        }
        // A responsible person cannot stop another person's timer. Each collaborator
        // pauses their own work before the owner confirms this package's good quantity.
        if ($op->laborSessions()->where('status', 'ACTIVE')->where('employee_legacy_id', '!=', $actorId)->exists()) $this->fail('协同人须先暂停本人的计时，再由接单人完成工序。');
        foreach ($op->laborSessions()->where('status', 'ACTIVE')->lockForUpdate()->get() as $session) $this->closeSession($session, 'COMPLETED');
        if (! $op->laborSessions()->where('employee_legacy_id', $actorId)->exists()) $this->fail('接单人必须记录实际作业工时。');
        $qualityRequired = $op->quality_mode_snapshot !== 'none' || $op->shipment_operation_type_snapshot === 'water_test';
        $op->fill(['status' => $qualityRequired ? 'WAIT_QUALITY' : 'COMPLETED',
            'completed_base_qty' => $currentQuantity, 'completed_at' => $qualityRequired ? null : now()]);
        }
        return $payload;
    }

    private function completeSerials(ShipmentPackingOperation $op, array $payload, object $actor, array $media): void
    {
        $anonymous = $op->contents()->current()->get()->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']));
        $anonymousQty = (string) $anonymous->sum('base_qty');
        $lines = empty($payload['inventory_serial_ids']) && $op->shipment_operation_type_snapshot === 'packing' && $anonymous->isNotEmpty()
            ? collect() : $this->selectedSerialLines($op, $payload);
        $qty = CuttingDecimal::value($payload['completed_base_qty'] ?? '', 8, true);
        $wholePackage = ! $this->serialLines($op)->contains(fn ($line) => ! $lines->contains('id', $line->id)
            && ! ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)
                ->whereIn('status', ['completed', 'wait_quality'])->exists());
        $withAnonymous = bccomp($anonymousQty, '0', 8) > 0 && $op->shipment_operation_type_snapshot === 'packing'
            && (bccomp($qty, bcadd((string) $lines->count(), $anonymousQty, 8), 8) === 0
                || ($wholePackage && bccomp($qty, (string) $op->contents()->current()->sum('base_qty'), 8) === 0));
        if (! $withAnonymous && bccomp($qty, (string) $lines->count(), 8) !== 0) $this->fail('本次完成数量必须等于所选设备数量，混装整包可包含本工序的无码配件数量。');
        foreach ($op->packaging_materials_snapshot ?? [] as $required) {
            if (! $op->materials()->where('item_id', $required['component_item_id'])->whereNotNull('posted_at')->exists()) $this->fail('请先登记本包裹实际使用的包装材料。');
        }
        if ($op->laborSessions()->where('status', 'ACTIVE')->where('employee_legacy_id', '!=', $actor->legacy_id)->exists()) $this->fail('协同人须先暂停本人的计时，再由接单人确认成果。');
        if (! $op->laborSessions()->where('employee_legacy_id', $actor->legacy_id)->exists()) $this->fail('接单人必须记录实际作业工时。');
        foreach ($lines as $line) {
            if (! $this->precedingCompleted($op, $line)) $this->fail('所选设备的前道发货作业尚未合格。');
            $result = ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->lockForUpdate()->firstOrFail();
            if ($result->status !== 'waiting') $this->fail('所选设备已经登记过本轮成果，不能重复完成。');
            $quality = $op->shipment_operation_type_snapshot === 'water_test' || $op->quality_mode_snapshot !== 'none';
            $result->update(['status' => $quality ? 'wait_quality' : 'completed', 'completed_by_legacy_id' => (int) $actor->legacy_id,
                'completed_at' => now(), 'media' => array_merge($result->media ?? [], $media)]);
        }
        if ($withAnonymous) $this->log((int) $op->shipment_id, (int) $op->id, 'complete_non_serial_contents', $actor,
            ['content_ids' => $anonymous->pluck('id')->map('intval')->all(), 'base_qty' => $anonymousQty]);
        foreach ($op->laborSessions()->where('status', 'ACTIVE')->lockForUpdate()->get() as $session) $this->closeSession($session, 'COMPLETED');
        $op->fill(['status' => 'IN_PROGRESS']);
    }

    private function inspectSerials(ShipmentPackingOperation $op, array $payload, object $actor, array $media): void
    {
        $auth = app(AuthContextService::class);
        if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true)) $this->fail('没有发货质检权限。');
        if (! in_array($payload['result'] ?? '', ['passed', 'failed'], true)) $this->fail('请选择合格或不合格。');
        foreach ($this->selectedSerialLines($op, $payload) as $line) {
            $result = ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->lockForUpdate()->firstOrFail();
            if ($result->status !== 'wait_quality') $this->fail('所选设备尚未完成本轮作业或已质检，不能重复判定。');
            if ($payload['result'] === 'failed') app(ShipmentSerialApplicationService::class)->failSerial($line, $payload, $actor, $result, $media);
            else $result->media = array_merge($result->media ?? [], $media);
            $result->update(['status' => $payload['result'] === 'passed' ? 'completed' : 'failed', 'quality_result' => $payload['result'],
                'inspected_by_legacy_id' => (int) $actor->legacy_id, 'inspected_at' => now(), 'reason' => $payload['reason'] ?? null]);
        }
        $op->fill(['status' => 'IN_PROGRESS']);
    }

    private function refreshSerialOperations(int $packageId, ?array $operationIds = null): void
    {
        $operations = ShipmentPackingOperation::query()->where('package_id', $packageId)->where('status', '!=', 'CANCELLED')
            ->when($operationIds !== null, fn ($query) => $query->whereIn('id', $operationIds))->orderBy('sequence')->lockForUpdate()->get();
        foreach ($operations as $op) {
            $lines = $this->serialLines($op);
            if ($lines->isEmpty()) continue;
            $active = $lines->whereNotIn('line_status', ['repair', 'replaced', 'cancelled']);
            $rows = $active->map(fn ($line) => ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->first());
            $completed = $rows->filter(fn ($row) => $row?->status === 'completed')->count();
            $anonymous = $op->contents()->current()->get()->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']));
            $anonymousCompletedQty = $this->completedAnonymousQuantity($op);
            $anonymousComplete = bccomp($anonymousCompletedQty, (string) $anonymous->sum('base_qty'), 8) === 0;
            $ready = $active->contains(fn ($line) => $line->line_status === 'prepared' && $this->precedingCompleted($op, $line)
                && ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->where('status', 'waiting')->exists());
            $waitingQuality = $rows->contains(fn ($row) => $row?->status === 'wait_quality');
            $status = $active->isNotEmpty() && $completed === $active->count() && $anonymousComplete ? 'COMPLETED'
                : ($ready ? ($op->started_at ? 'IN_PROGRESS' : 'READY') : ($waitingQuality ? 'WAIT_QUALITY' : 'WAITING'));
            if ($completed === $active->count() && ! $anonymousComplete) $status = $op->started_at ? 'IN_PROGRESS' : 'READY';
            // 已撤销商品过去完成的逐台成果仍属历史事实，不能抹掉累计完成数。
            $cancelledCompleted = SalesShipmentLine::query()->where('line_status', 'cancelled')->whereIn('id', $op->contents()->pluck('shipment_line_id'))->get()
                ->filter(fn ($line) => ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                    ->where('round', $line->quality_round)->where('status', 'completed')->exists())->count();
            $recordedCompleted = bcadd((string) ($completed + $cancelledCompleted), $this->completedAnonymousQuantity($op, false), 8);
            $qualityResult = $status === 'COMPLETED' && ($op->quality_mode_snapshot !== 'none' || $op->shipment_operation_type_snapshot === 'water_test') ? 'passed' : null;
            if ($op->status !== $status || $op->quality_result !== $qualityResult || bccomp((string) $op->completed_base_qty, (string) $recordedCompleted, 8) !== 0) {
                $op->update(['status' => $status, 'completed_base_qty' => $recordedCompleted, 'completed_at' => $status === 'COMPLETED' ? ($op->completed_at ?: now()) : null,
                    'quality_result' => $qualityResult,
                    'business_version' => (int) $op->business_version + 1]);
            }
        }
        $ready = ! ShipmentPackingOperation::query()->where('package_id', $packageId)->where('shipment_operation_type_snapshot', '!=', 'loading')->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->exists();
        SalesShipmentPackage::query()->whereKey($packageId)->whereNotIn('package_status', ['shipped', 'cancelled'])->update(['package_status' => $ready ? 'packed' : 'packing']);
    }

    private function completedAnonymousQuantity(ShipmentPackingOperation $op, bool $current = true): string
    {
        $ids = DB::table('erp_shipment_packing_logs')->where('operation_id', $op->id)->where('action', 'complete_non_serial_contents')
            ->pluck('payload')->flatMap(fn ($payload) => json_decode($payload, true)['content_ids'] ?? [])->unique()->all();
        return (string) $op->contents()->when($current, fn ($q) => $q->current())->whereIn('id', $ids)->get()
            ->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']))->sum('base_qty');
    }

    private function operationSerialResults(ShipmentPackingOperation $op, int $actorId): array
    {
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->first();
        $auth = app(AuthContextService::class);
        $codes = $user ? $auth->permissionCodes($user) : [];
        $super = $user && $auth->isSuperAdmin($user);
        $quality = $user && ($super || in_array('sales_order.shipment.packing.quality', $codes, true));
        $canReturn = ShipmentSerialApplicationService::canReturnAs($user);
        return $this->serialLines($op)->flatMap(function ($line) use ($op, $actorId, $quality, $canReturn) {
            $row = ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->first();
            $repair = $line->line_status === 'repair' ? $this->repairState($line) : null;
            return \App\Models\Erp\InventorySerial::query()->with(['warehouse', 'location'])->whereIn('id', $line->serial_snapshot['inventory_serial_ids'] ?? [])->get()->map(function ($serial) use ($line, $row, $op, $actorId, $quality, $repair, $canReturn) {
                $ready = $line->line_status === 'prepared' && $this->precedingCompleted($op, $line);
                return ['shipment_line_id' => (int) $line->id, 'inventory_serial_id' => (int) $serial->id, 'serial_no' => $serial->serial_no,
                    'line_status' => $line->line_status, 'repair' => $repair,
                    // 返修合格：有发货过账权限的人在这里点「返修合格返回」，设备回待发区重新试水
                    'can_repair_return' => $repair && $repair['state'] === 'wait_return' && $canReturn,
                    'round' => (int) $line->quality_round, 'status' => $row?->status === 'waiting' && $ready ? 'ready' : ($row?->status ?? 'waiting'),
                    'quality_result' => $row?->quality_result, 'media' => $row?->media ?? [],
                    'requires_return_operation' => \App\Models\Erp\MfgWorkOrderUnit::query()->where('inventory_serial_id', $serial->id)->exists(),
                    'allowed_actions' => ['repair_return' => $repair && $repair['state'] === 'wait_return' && $canReturn,
                        'complete' => $ready && $row?->status === 'waiting' && (int) $op->owner_legacy_id === $actorId && $op->status === 'IN_PROGRESS',
                        'inspect' => $ready && $row?->status === 'wait_quality' && $quality]] + app(ShipmentSerialApplicationService::class)->stockLocationProjection($serial);
            });
        })->values()->all();
    }

    /** 试水不合格转返修的那台：返修中（在哪道）／返修合格等返回。 */
    private function repairState(SalesShipmentLine $line): ?array
    {
        $r = \App\Models\Erp\ShipmentRework::query()->where('shipment_line_id', $line->id)->orderByDesc('id')->first();
        if (! $r) return ['state' => 'repairing', 'label' => '已转返修', 'rework_no' => null, 'reason' => null, 'work_order_id' => null, 'work_order_no' => null];
        $unit = $r->unit_id ? \App\Models\Erp\MfgWorkOrderUnit::query()->find($r->unit_id) : null;
        $at = $unit && $unit->status === 'rework' && $unit->current_operation_id
            ? \App\Models\Erp\MfgWorkOrderOperation::query()->whereKey($unit->current_operation_id)->value('operation_name') : null;
        $state = $r->returned_at ? 'returned' : (ShipmentSerialApplicationService::canReturnRepair($r) ? 'wait_return' : 'repairing');
        return ['state' => $state, 'rework_no' => $r->rework_no, 'reason' => $r->reason,
            'work_order_id' => $r->work_order_id ? (int) $r->work_order_id : null,
            'work_order_no' => $r->work_order_id ? \App\Models\Erp\MfgWorkOrder::query()->whereKey($r->work_order_id)->value('work_order_no') : null,
            'label' => match ($state) { 'repairing' => '返修中'.($at ? '，在「'.$at.'」' : ''),
                'wait_return' => $r->unit_id === null && $r->status === 'in_progress' ? '外部返修中，修好后可办理返修合格返回' : '返修已合格，点「返修合格返回」后重新试水', default => '已返回' }];
    }

    /** 发货作业顶部的订单信息：有工单的设备沿用工单的比对快照（销售改过的标出来），再补上发货单自己的承运、备注。 */
    private function orderInfo(ShipmentPackingOperation $op): ?array
    {
        $shipment = $op->shipment;
        if (! $shipment) return null;
        $contents = $op->contents()->current()->get();
        $serialIds = $contents->flatMap(fn ($c) => $c->serial_snapshot['inventory_serial_ids'] ?? [])->all();
        $woId = $serialIds ? \App\Models\Erp\MfgWorkOrderUnit::query()->whereIn('inventory_serial_id', $serialIds)->value('work_order_id') : null;
        $wo = $woId ? \App\Models\Erp\MfgWorkOrder::query()->find($woId) : null;
        $brief = app(\App\Services\Erp\Manufacturing\OrderBrief::class);
        // 以发货单的订单为准；设备的工单就是给这张订单做的，才用工单的快照比「销售已修改」。备货工单做的设备直接按发货单的订单取。
        $info = $wo ? $brief->forWorkOrder($wo) : null;
        if ($shipment->sales_order_id && (! $info || (int) $info['sales_order_id'] !== (int) $shipment->sales_order_id)) {
            $lineId = $contents->pluck('sales_order_line_id')->filter()->first();
            $info = $brief->forSalesOrder((int) $shipment->sales_order_id, $lineId ? (int) $lineId : null);
        }
        if (! $info) return null;
        // 发货单收货快照用 receiver_name / receiver_phone（取自订单收货地址快照）
        $receiver = (array) ($shipment->receiver_snapshot ?? []);
        return $info + ['shipment_no' => $shipment->shipment_no, 'carrier_name' => $shipment->carrier_name_snapshot,
            'shipment_remark' => trim((string) $shipment->remark) ?: null,
            'receiver_text' => trim(implode(' ', array_filter([$receiver['receiver_name'] ?? $receiver['name'] ?? $receiver['contact_name'] ?? null, $receiver['receiver_phone'] ?? $receiver['phone'] ?? $receiver['contact_phone'] ?? null,
                $receiver['full_address'] ?? $receiver['address'] ?? null], fn ($v) => is_string($v) && trim($v) !== ''))) ?: null,
            'work_order_id' => $wo?->id, 'work_order_no' => $wo?->work_order_no];
    }

    private function originRoute(SalesShipmentLine $line): ?array
    {
        return $line->packing_source_snapshot !== null ? $line->packing_routing_snapshot
            : (app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null);
    }

    private function candidateQuery(SalesShipmentLine $line)
    {
        $schemes = $this->shipmentNodes($this->originRoute($line))->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing')
            ->pluck('packaging_scheme_id')->filter()->map('intval')->unique()->all();
        return ProductionRouting::query()->applicableToItem((int) $line->item_id)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', $line->orderLine?->product_id))
            ->where(fn ($q) => $q->whereNull('sku_id')->orWhere('sku_id', $line->orderLine?->sku_id))
            ->whereHas('operations', fn ($q) => $q->where('execution_context', 'shipment'))
            ->when($schemes !== [], fn ($routes) => $routes->whereDoesntHave('operations', fn ($q) => $q->where('execution_context', 'shipment')
                ->where(fn ($kind) => $kind->where('shipment_operation_type', 'packing')->orWhereNull('shipment_operation_type'))
                ->where(fn ($w) => $w->whereNull('packaging_scheme_id')->orWhereNotIn('packaging_scheme_id', $schemes))))
            ->whereDoesntHave('operations', fn ($q) => $q->where('execution_context', 'shipment')->whereHas('packagingScheme', fn ($w) => $w->where('status', '!=', 'enabled')));
    }

    private function selectedRoutes($lines, array $selections, object $actor, SalesShipment $shipment): array
    {
        $routes = []; foreach ($lines as $line) $routes[$line->id] = $shipment->packingContents()->current()->where('shipment_line_id', $line->id)->orderBy('id')->first()?->routing_snapshot ?? $line->packing_routing_snapshot;
        $selectedLineIds = array_map('intval', array_column($selections, 'shipment_line_id'));
        foreach ($lines as $line) {
            if ($this->requiresRouteSelection($line) && ! in_array((int) $line->id, $selectedLineIds, true)) $this->fail('请明确选择本次适用的发货工艺路线并填写原因。');
        }
        $seen = [];
        foreach ($selections as $selection) {
            $line = $lines->get((int) ($selection['shipment_line_id'] ?? 0));
            if (! $line || isset($seen[$line->id])) $this->fail('所选包装版本必须对应当前发货行且不能重复。');
            $seen[$line->id] = true;
            $reason = trim((string) ($selection['reason'] ?? ''));
            if ($reason === '') $this->fail('选择包装版本时必须填写原因。');
            $candidate = $this->candidateQuery($line)->lockForUpdate()->find((int) ($selection['production_routing_id'] ?? 0));
            if (! $candidate || (int) $candidate->business_version !== (int) ($selection['expected_routing_version'] ?? 0))
                throw new \App\Exceptions\Erp\WorkOrderDomainException('packing_routing_changed', '所选包装版本已变化或失效，请重新选择后提交。', 409);
            $route = app(ProductionMasterDataService::class)->snapshot($candidate, (int) $line->item_id);
            // Only the shipment tail is chosen here. The WO and shipment-line production facts remain frozen.
            $route['operations'] = $this->shipmentNodes($route)->values()->all();
            $route['snapshot_scope'] = 'shipment_tail'; $route['operation_count'] = count($route['operations']);
            $route['production_operation_count'] = 0;
            $route['packing_route_selection'] = ['shipment_line_id' => (int) $line->id,
                'shipment_id' => (int) $shipment->id, 'item_id' => (int) $line->item_id,
                'source_snapshot_hash' => hash('sha256', json_encode($this->canonicalSnapshot($line->packing_source_snapshot ?? []), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
                'production_routing_id' => (int) $candidate->id, 'expected_routing_version' => (int) $candidate->business_version,
                'reason' => $reason, 'before_route' => $this->routeIdentity($line->packing_routing_snapshot),
                'packing_route' => $this->routeIdentity($route), 'before_materials' => $this->packingMaterials($line->packing_routing_snapshot),
                'packaging_materials' => $this->packingMaterials($route), 'selected_by_legacy_id' => (int) $actor->legacy_id,
                'selected_at' => now()->toISOString(), 'packing_version' => (int) $shipment->packing_version + 1];
            $routes[$line->id] = $route;
        }
        // 2026-12-01 重设计：三类发货路线（车间试水→打包→发货、大件打包→发货、小件仅发货）均合法，不再强制自产设备同时含试水和打包。
        return $routes;
    }

    public function isDirectDispatchableAccessory(SalesShipmentLine $line): bool
    {
        $item = $line->item;
        if (! $item || ! $item->is_stock_item || $item->item_type === 'service'
            || in_array($item->item_type, ['finished_product', 'semi_finished'], true)
            || $item->is_production_item || $item->manufacturing_strategy === 'make' || $item->serialTrackingMode() === 'required') return false;
        $origins = collect($line->packing_source_snapshot ?? [])->pluck('source_origin');
        if ($origins->intersect(['mfg_production', 'legacy_production_stock'])->isNotEmpty()) return false;
        return ! DB::table('erp_mfg_work_orders')->where('sales_order_line_id', $line->sales_order_line_id)->exists();
    }

    public function requiresRouteSelection(SalesShipmentLine $line): bool
    {
        if ($this->isDirectDispatchableAccessory($line)) return false;
        $route = $line->shipment->packingContents()->current()->where('shipment_line_id', $line->id)->orderBy('id')->first()?->routing_snapshot
            ?? $this->originRoute($line);
        return $this->shipmentNodes($route)->isEmpty();
    }

    /** 工序主档没有作业类型列，优先取已用于 loading 的公共节点，再取现有默认装车档案。 */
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
            'performance_rate' => '0', 'sequence' => 1, 'quality_mode' => 'none', 'packaging_materials' => []];
    }

    /** 提取发货段中位于首个打包节点之前的前置工序（如试水）；用于多包装方案交接时延迟打包作业生成。 */
    private function prePackingNodes(\Illuminate\Support\Collection $sortedShipmentNodes): \Illuminate\Support\Collection
    {
        $before = [];
        foreach ($sortedShipmentNodes as $node) {
            if (($node['shipment_operation_type'] ?? 'packing') === 'packing') break;
            $before[] = $node;
        }
        return collect($before)->values();
    }

    private function routeIdentity(?array $route): ?array
    {
        return $route ? ['id' => (int) ($route['routing_id'] ?? 0), 'routing_no' => $route['routing_no'] ?? null,
            'routing_name' => $route['routing_name'] ?? null, 'version' => (int) ($route['version'] ?? 0)] : null;
    }

    private function packingMaterials(?array $route): array
    {
        return $this->shipmentNodes($route)->flatMap(fn ($node) => collect($node['packaging_materials'] ?? [])->map(function ($row) use ($node) {
            $item = Item::find((int) ($row['component_item_id'] ?? 0));
            return ['component_item_id' => (int) ($row['component_item_id'] ?? 0), 'item_code' => $item?->item_code,
                'item_name' => $item?->item_name, 'base_qty_per_output_unit' => $row['base_qty_per_output_unit'] ?? null,
                'operation_name' => $node['operation_name'] ?? null];
        }))->values()->all();
    }

    private function shipmentNodes(?array $route): \Illuminate\Support\Collection
    {
        return collect($route['operations'] ?? [])->filter(fn ($node) => ($node['execution_context'] ?? 'production') === 'shipment');
    }

    private function canonicalSnapshot(array $snapshot): array
    {
        if (! array_is_list($snapshot)) ksort($snapshot, SORT_STRING);
        foreach ($snapshot as &$value) if (is_array($value)) $value = $this->canonicalSnapshot($value);
        return $snapshot;
    }

    private function assertProductionReady(SalesShipment $shipment, ?array $lineIds = null, bool $selectingRoute = false): void
    {
        if ($this->legacyPosted($shipment)) return;
        foreach ($shipment->lines()->current()->when($lineIds !== null, fn ($query) => $query->whereKey($lineIds))->get() as $line) {
            $blockers = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['blockers'] ?? [];
            if ($selectingRoute) $blockers = array_values(array_diff($blockers, [self::MISSING_SHIPMENT_ROUTE]));
            if ($blockers !== []) $this->fail(implode('；', $blockers));
        }
    }

    private function assertEditable(SalesShipment $shipment): void
    {
        if (! in_array($shipment->shipment_status, ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('已发货或取消的单据不能修改包装作业。');
    }

    private function assertOwner(ShipmentPackingOperation $op, int $actorId): void
    {
        if ((int) $op->owner_legacy_id !== $actorId) $this->fail('只有该工序接单人可以选择协同人、登记用料或完成工序。');
    }

    private function participant(ShipmentPackingOperation $op, object $user, string $role, int $selectedBy): void
    {
        if ((int) $op->owner_legacy_id === (int) $user->legacy_id) $role = 'OWNER';
        ShipmentPackingParticipant::updateOrCreate(['operation_id' => $op->id, 'employee_legacy_id' => $user->legacy_id],
            ['employee_name_snapshot' => $user->nickname ?: $user->username, 'role' => $role, 'is_active' => true, 'selected_by_legacy_id' => $selectedBy]);
    }

    private function closeSession(ShipmentPackingLaborSession $session, string $status): void
    {
        $ended = now();
        $session->update(['status' => $status, 'ended_at' => $ended, 'actual_labor_minutes' => round(max(0, $session->started_at->diffInSeconds($ended, false)) / 60, 2)]);
    }

    private function command(string $action, int $shipmentId, array $payload, object $actor, \Closure $mutation): array
    {
        return $this->commands->run($action, $shipmentId, $payload, $actor, $mutation);
    }

    private function log(int $shipmentId, ?int $operationId, string $action, object $actor, array $payload): void
    {
        DB::table('erp_shipment_packing_logs')->insert(['shipment_id' => $shipmentId, 'operation_id' => $operationId,
            'action' => $action, 'operator_legacy_id' => (int) $actor->legacy_id,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['packing' => $message]); }
}
