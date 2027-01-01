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
use App\Services\Erp\Manufacturing\BomOptionDisplay;
use App\Services\Erp\Manufacturing\WorkshopReferenceService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Packing is factual shipment execution; no sale price or earned amount is calculated here. */
class ShipmentPackingApplicationService
{
    public const MISSING_SHIPMENT_ROUTE = ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE;

    public function __construct(private readonly ShipmentCommandService $commands, private readonly ShipmentOutboundApplicationService $outbound) {}

    public function freezeRequirements(SalesShipment $shipment): void
    {
        app(ShipmentPackagePreparationService::class)->freezeRequirements($shipment);
    }

    public function requirements(SalesShipment $shipment): array
    {
        return $shipment->lines()->current()->with('orderLine')->get()->map(function (SalesShipmentLine $line): array {
            // 拣配时可能换批、换 SN，当前默认路线不能作为可保存的包装方案。
            $awaitingSerial = ShipmentPackagePreparationService::awaitingSerial($line);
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
            $selectedRoute = $line->shipment->packingContents()->current()->where('shipment_line_id', $line->id)->orderBy('id')->first()?->routing_snapshot;
            $nodes = $this->shipmentNodes($awaitingSerial ? null : ($selectedRoute ?? $route));
            $requiresRoute = ! $awaitingSerial && $this->requiresRouteSelection($line);
            $schemes = $nodes->filter(ShipmentPackingPolicy::isPackagingNode(...))->groupBy('packaging_scheme_id')->map(fn ($group, $id) => [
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
                'awaiting_serial_selection' => $awaitingSerial,
                'packing_required' => $nodes->isNotEmpty() || $requiresRoute, 'requires_route_selection' => $requiresRoute,
                'schemes' => $schemes, 'packing_route' => $awaitingSerial ? null : $this->routeIdentity($route),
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
                'schemes' => $this->shipmentNodes($snapshot)->filter(ShipmentPackingPolicy::isPackagingNode(...))->groupBy('packaging_scheme_id')->map(fn ($nodes, $id) => [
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
     * 已开工（有人接单、计时、用料、检验结果）或已发出的包裹原样保留，只重建其余包裹。
     */
    public function configure(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('configure', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            $this->assertEditable($shipment);
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->packing_version) $this->fail('包装方案已变化，请刷新后重试。');
            if ($shipment->packingContents()->whereHas('shipmentLine', fn ($line) => $line->where('line_status', 'cancelled'))->exists()) {
                $this->fail('该发货单已有撤销商品的包裹记录，请保留原包裹和作业记录，新增商品另行安排发货。');
            }
            $pending = $shipment->lines()->current()->get()->first(fn ($line) => ShipmentPackagePreparationService::awaitingSerial($line));
            if ($pending) $this->fail('请先将「'.($pending->orderLine?->product_name ?: $pending->orderLine?->item_name ?: '待拣配设备').'」移至待发区并选定序列号，再设置发货作业及包裹。');
            $lockedIds = $this->lockedPackageIds($shipment);
            $packages = (array) ($payload['packages'] ?? []);
            // 仅续接本次明确提交的已完成前置作业的预包。它们仍属于不可删除的锁包，未提交的按原样保留。
            $prePacks = $this->completedWaterPackages($shipment)->only(collect($packages)->pluck('contents')->collapse()->pluck('shipment_line_id')->all());
            $keptIds = array_values(array_diff($lockedIds, $prePacks->pluck('id')->all()));
            $this->freezeRequirements($shipment);
            $this->assertProductionReady($shipment, null, true);
            $lines = $shipment->lines()->current()->get()->keyBy('id');
            $coverage = []; $seenSerials = [];
            foreach (ShipmentPackingContent::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $keptIds)->current()->get() as $kept) {
                $coverage[$kept->shipment_line_id] = bcadd($coverage[$kept->shipment_line_id] ?? '0', (string) $kept->base_qty, 8);
                $seenSerials = array_merge($seenSerials, array_map('intval', $kept->serial_snapshot['inventory_serial_ids'] ?? []));
            }
            // 只有还没装进保留包裹的明细才需要（也才允许）重新配包裹
            $openLines = $lines->filter(fn ($line) => bccomp($coverage[$line->id] ?? '0', (string) $line->base_qty, 8) < 0);
            if ($openLines->isEmpty()) $this->fail('这张发货单的明细都已在开工或已发出的包裹里，不需要再设置。');
            $selections = array_values(array_filter((array) ($payload['packing_route_selections'] ?? []), fn ($row) => $openLines->has((int) ($row['shipment_line_id'] ?? 0))));
            if ($prePacks->only(array_column($selections, 'shipment_line_id'))->isNotEmpty()) $this->fail('已完成前置作业的产品须沿用原工艺路线，仅可选择包装方案。');
            // Candidate versions are locked and checked before replacing any packing contents or operations.
            $routes = $this->selectedRoutes($openLines, $selections, $actor, $shipment);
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
                    if ($prePacks->has($line->id) && bccomp($quantity, (string) $line->base_qty, 8) !== 0) $this->fail('已完成前置作业的产品必须完整装入同一个包裹。');
                    $coverage[$line->id] = bcadd($coverage[$line->id] ?? '0', $quantity, 8);
                    $nodes = $this->shipmentNodes($routes[$line->id]);
                    $schemeId = (int) ($row['packaging_scheme_id'] ?? 0);
                    $packingNodes = $nodes->filter(ShipmentPackingPolicy::isPackagingNode(...));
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
            $replacedPackages = $shipment->packages()->whereNotIn('id', $lockedIds)->where('package_status', '!=', 'cancelled')->get(['id', 'package_no', 'freight_amount', 'remark'])->keyBy('package_no');
            $dropIds = $replacedPackages->pluck('id')->all();
            $dropOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $dropIds)->pluck('id')->all();
            // 只重排没有执行记录的后续作业，保留前置作业的逐台结果、工时和实耗。
            $dropAccessories = [];
            foreach ($prePacks as $lineId => $parcel) {
                [$completed, $idle] = $parcel->packingOperations->partition(fn ($op) => $op->status === 'COMPLETED');
                $parcel->setRelation('packingOperations', $completed);
                array_push($dropOps, ...$idle->modelKeys());
                array_push($dropAccessories, ...$parcel->packingContents->where('shipment_line_id', '!=', $lineId)->modelKeys());
            }
            ShipmentSerialResult::query()->where('shipment_id', $shipment->id)->whereIn('operation_id', $dropOps)->delete();
            ShipmentPackingOperation::query()->whereIn('id', $dropOps)->delete();
            if ($dropAccessories) $shipment->packingContents()->whereIn('id', $dropAccessories)->delete();
            ShipmentPackingContent::query()->where('shipment_id', $shipment->id)->whereIn('package_id', $dropIds)->delete();
            SalesShipmentPackage::query()->whereIn('id', $dropIds)->delete();
            $nextNo = $this->packageNumbers($shipment);
            foreach (array_values($packages) as $package) {
                $packageNo = trim((string) ($package['package_no'] ?? ''));
                // 包裹配置不回显原运费和备注，按编号重建时保留调用方未提交的字段。
                if ($previous = $replacedPackages->get($packageNo)) $package += $previous->only(['freight_amount', 'remark']);
                $resuming = $prePacks->only(array_column($package['contents'], 'shipment_line_id'));
                $existing = $resuming->firstWhere('package_no', $packageNo) ?? $resuming->first();
                $number = $existing && ($packageNo === '' || $packageNo === $existing->package_no) ? $existing->package_no : $nextNo($packageNo);
                app(ShipmentPackagePreparationService::class)->buildPackage($shipment, $package, $number, $lines, $routes,
                    prePacks: $resuming->all(), existing: $existing);
            }
            $shipment->update(['packing_version' => (int) $shipment->packing_version + 1, 'packing_configured_at' => now(), 'business_version' => (int) $shipment->business_version + 1]);
            foreach ($lines as $line) $this->resetSerialRound($line);
            $this->log($shipment->id, null, 'configure', $actor, ['package_count' => count($packages), 'kept_package_ids' => $keptIds,
                'continued_water_package_ids' => $prePacks->pluck('id')->all(), 'packing_version' => $shipment->packing_version,
                'packing_route_selections' => array_values(array_filter(array_map(fn ($route) => $route['packing_route_selection'] ?? null, $routes)))]);
            return ['shipment_id' => $shipment->id, 'packing_version' => $shipment->packing_version];
        });
    }

    /**
     * 车间完工直接交接过来、追加到发货单上的设备：一台一个包裹，按冻结路线生成发货作业。
     * 不动已有包裹；调用方已在事务内锁定发货单。
     * @param list<int> $lineIds
     * @return list<int> 新包裹 id
     */
    public function appendLinePackages(SalesShipment $shipment, array $lineIds, object $actor): array
    {
        return app(ShipmentPackagePreparationService::class)->appendLinePackages($shipment, $lineIds, $actor);
    }

    public function keptPackageIds(SalesShipment $shipment): array { return $this->lockedPackageIds($shipment); }

    /** 保留旧方法名。仅允许续接已完整完成首道包装前工序的单一产品，任何已经开工的后续节点都不可拆。 */
    public function completedWaterPackages(SalesShipment $shipment): Collection
    {
        $packages = $shipment->packages()->whereIn('package_status', ['packing', 'packed'])
            ->whereNotIn('id', $this->outbound->openDispatchPackageIds((int) $shipment->id))
            ->whereHas('packingOperations', fn ($q) => $q->where('status', 'COMPLETED'))
            ->whereDoesntHave('packingOperations.laborSessions', fn ($q) => $q->where('status', 'ACTIVE'))
            ->whereDoesntHave('packingOperations', fn ($ops) => $ops->where('status', '!=', 'COMPLETED')
                ->where(fn ($q) => $q->whereNotIn('status', ['WAITING', 'READY'])->orWhereNotNull('owner_legacy_id')->orWhereHas('materials')
                    ->orWhereNotNull('claimed_at')->orWhereNotNull('started_at')->orWhereNotNull('completed_at')
                    ->orWhere('completed_base_qty', '>', 0)->orWhereHas('participants')->orWhereHas('laborSessions')
                    ->orWhereIn('id', ShipmentSerialResult::query()->where('shipment_id', $shipment->id)->where('status', '!=', 'waiting')->select('operation_id'))
                    ->orWhereIn('id', DB::table('erp_shipment_outbound_applications')->where('shipment_id', $shipment->id)->select('operation_id'))
                    ->orWhereIn('id', DB::table('erp_operation_notes')->where('scope_type', OperationNoteService::SCOPE_PACKING_OP)->select('scope_id'))))
            ->with(['packingContents.shipmentLine', 'packingOperations'])->get()->toBase();
        if ($packages->isEmpty()) return collect();
        $results = ShipmentSerialResult::query()->whereIn('operation_id', $packages->flatMap(fn ($parcel) => $parcel->packingOperations->modelKeys()))
            ->where('status', 'completed')->get()->groupBy('operation_id');
        return $packages->filter(function ($parcel) use ($results) {
            // 可拆出的仅限随箱无码兜底件，不拆多台设备或其他产品自己的路线。
            $devices = $parcel->packingContents->reject(fn ($row) => ! empty($row->routing_snapshot['direct_accessory'])
                && empty($row->serial_snapshot['inventory_serial_ids']) && $row->shipmentLine?->line_status === 'prepared');
            if ($devices->count() !== 1) return false;
            $content = $devices->first();
            $line = $content->shipmentLine;
            $serials = $content->serial_snapshot['inventory_serial_ids'] ?? [];
            if ($line?->line_status !== 'prepared' || count($serials) > 1
                || $serials !== ($line->serial_snapshot['inventory_serial_ids'] ?? [])
                || bccomp((string) $content->base_qty, (string) $line->base_qty, 8) !== 0) return false;
            $nodes = $this->shipmentNodes($content->routing_snapshot)->values();
            $before = $this->prePackingNodes($nodes);
            $completed = $parcel->packingOperations->where('status', 'COMPLETED')->sortBy('sequence')->values();
            if (! $nodes->contains(ShipmentPackingPolicy::isPackagingNode(...)) || $before->count() !== $completed->count()) return false;
            return $before->values()->every(function ($node, $index) use ($completed, $content, $results, $line, $serials) {
                $op = $completed[$index];
                if (ShipmentPackingPolicy::isPackagingNode($op) || ShipmentOperationCapabilities::isDispatchStep($op)
                    || $op->packing_content_ids !== [(int) $content->id]
                    || (int) $op->routing_operation_id !== (int) ($node['routing_operation_id'] ?? 0)
                    || (int) $op->operation_id !== (int) $node['operation_id'] || (int) $op->sequence !== (int) $node['sequence']) return false;
                $quality = ShipmentOperationCapabilities::supportsInspectComplete($op) || $op->quality_mode_snapshot !== 'none';
                if ($quality && $op->quality_result !== 'passed') return false;
                return ! $serials || $results->get($op->id, collect())->contains(fn ($result) => (int) $result->shipment_line_id === (int) $line->id
                    && (int) $result->inventory_serial_id === (int) $serials[0] && (int) $result->round === (int) $line->quality_round
                    && (! $quality || $result->quality_result === 'passed'));
            });
        })->keyBy(fn ($parcel) => (int) $parcel->packingContents->firstWhere('id',
            $parcel->packingOperations->firstWhere('status', 'COMPLETED')->packing_content_ids[0])->shipment_line_id);
    }

    /** 旧待发配件可能已有空包裹；在正式装车命令内补齐节点，保留包裹、内容与既有作业。 */
    public function ensureDirectLoadingOperations(SalesShipment $shipment, array $packageIds): void
    {
        $this->freezeRequirements($shipment);
        foreach ($shipment->packingContents()->current()->whereIn('package_id', $packageIds)->with('shipmentLine')->orderBy('id')->get() as $content) {
            $line = $content->shipmentLine;
            if ($this->requiresRouteSelection($line)) $this->fail(self::MISSING_SHIPMENT_ROUTE);
            if (! $this->isDirectDispatchableAccessory($line)) continue;
            $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
            if (! empty($route['shared_operations'])) continue;
            $nodes = $this->shipmentNodes($route)->values();
            if ($nodes->isEmpty()) { $route = $line->packing_routing_snapshot; $nodes = $this->shipmentNodes($route)->values(); }
            if ($nodes->contains(fn ($node) => ! ShipmentOperationCapabilities::isDispatchStep($node))) continue;
            foreach ($nodes as $index => $node) {
                if ($shipment->packingOperations()->where('package_id', $content->package_id)->where('status', '!=', 'CANCELLED')
                    ->where(fn ($query) => ShipmentOperationCapabilities::whereCapability($query, 'is_dispatch_step'))
                    // 旧免打包兜底件合箱后已由主件装车，不能因主件节点有 ID 再补一条装车作业。
                    ->when(empty($route['direct_accessory']) || empty($route['mixed_accessory']) || ! empty($node['routing_operation_id']),
                        fn ($q) => $q->where('routing_operation_id', $node['routing_operation_id'] ?? null)
                            ->when(empty($node['routing_operation_id']), fn ($same) => $same->where('sequence', $node['sequence'])))
                    ->whereJsonContains('packing_content_ids', (int) $content->id)->exists()) continue;
                $node = app(ShipmentPackagePreparationService::class)->resolveOperationNode($node);
                ShipmentPackingOperation::create(['shipment_id' => $shipment->id, 'package_id' => $content->package_id,
                    'routing_id' => $route['routing_id'] ?? null, 'routing_version_snapshot' => $route['version'] ?? null,
                    'routing_operation_id' => $node['routing_operation_id'] ?? null, 'operation_id' => $node['operation_id'],
                    'operation_code_snapshot' => $node['operation_no'] ?? null, 'operation_name_snapshot' => $node['operation_name'],
                    ...ShipmentOperationCapabilities::snapshotAttributes($node),
                    'is_public_snapshot' => (bool) ($node['is_public'] ?? true),
                    'production_stage_id' => $node['production_stage_id'] ?? null,
                    'stage_code_snapshot' => $node['stage_code'] ?? $node['production_stage_code'] ?? null,
                    'stage_name_snapshot' => $node['stage_name'] ?? $node['production_stage_name'] ?? null,
                    ...ProductionPerformanceRateResolver::packingSnapshot($node), 'sequence' => (int) $node['sequence'],
                    'chain_key' => 'direct-loading-'.$content->id.'-'.$index, 'packing_content_ids' => [(int) $content->id],
                    'planned_base_qty' => $content->base_qty, 'packaging_materials_snapshot' => [],
                    'quality_mode_snapshot' => $node['quality_mode'] ?? 'none', 'status' => 'READY']);
            }
        }
    }

    /** 已开工（有人接单、计时、用料、有检验结果）或已发出的包裹：重设包裹时原样保留 */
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
        return app(ShipmentPackagePreparationService::class)->packageNumbers($shipment);
    }

    /** 工序未指定人员时开放；指定后仅配置的员工可接。 */
    public static function forConfiguredWorker($query, int $employeeId)
    {
        return ShipmentPackingPolicy::forConfiguredWorker($query, $employeeId);
    }

    public function action(int $operationId, string $action, array $payload, object $actor): array
    {
        if ($action === 'request_dispatch') {
            $this->fail('request_dispatch 已废弃：请更新页面，完成齐套核对，货物交付后直接确认发货。');
        }
        $shipmentId = (int) ShipmentPackingOperation::query()->whereKey($operationId)->value('shipment_id');
        return $this->commands->run($action, $shipmentId, $payload + ['operation_id' => $operationId], $actor, function (SalesShipment $shipment) use ($operationId, $action, $payload, $actor): array {
            $op = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($operationId);
            if ($action === 'add_tracking') {
                if (! $this->outbound->terminalOperation($op, (int) $actor->legacy_id, true)) $this->fail('请由本单作业参与人补录运单号。');
                $batch = $shipment->dispatches()->whereJsonContains('package_ids', (int) $op->package_id)->lockForUpdate()->findOrFail($payload['dispatch_id']);
                app(ShipmentDispatchApplicationService::class)->recordTracking($shipment, $batch, $payload['tracking_no'], $actor->nickname ?: $actor->username);
                return ['shipment_id' => (int) $shipment->id, 'operation_id' => (int) $op->id];
            }
            $this->assertEditable($shipment);
            $preparation = in_array($action, ['claim', 'materials', 'request_products', 'confirm_kitting', 'withdraw_outbound'], true);
            if (! in_array($shipment->shipment_status, $preparation ? ['pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'] : ['prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('设备移至待发区后才能开始发货作业。');
            if ((int) $op->business_version !== (int) ($payload['expected_version'] ?? 0)) $this->fail('发货作业已变化，请刷新后重试。');
            $actorId = (int) $actor->legacy_id;
            $outboundActions = ['confirm_dispatch', 'dispatch_now', 'withdraw_outbound', 'confirm_kitting', 'request_products', 'materials'];
            if ($op->status === 'CANCELLED' || ($op->status === 'COMPLETED' && ! in_array($action, $outboundActions, true))) {
                $this->fail('已完成或取消的发货作业不能再次操作。');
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
                    // 发货工序统一“开始即接单”，未接单且有资格的人员点开始直接认领并计时。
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
                    if (! ShipmentPackingPolicy::isPackagingNode($op) || $op->status !== 'IN_PROGRESS') {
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
                // 已提交的申请仍可处理，但旧客户端不能在实耗模式下再发起第二条扣库路径。
                if (app(ShipmentPackingActualMaterialService::class)->configForOperation($op)['enabled']) {
                    $this->fail('本道工序已启用现场实耗，请直接登记实际用量。');
                }
                $payload['application_id'] = (int) $this->outbound->requestMaterials($shipment, $op, array_values($payload['materials'] ?? []), $actor)->id;
            } elseif ($action === 'confirm_dispatch') {
                $this->assertOwner($op, $actorId);
                $this->outbound->confirmDispatch($shipment, $op, (int) ($payload['application_id'] ?? 0), $actor);
            } elseif ($action === 'withdraw_outbound') {
                $this->assertOwner($op, $actorId);
                $this->outbound->withdraw($op, (int) ($payload['application_id'] ?? 0), $actor);
            } elseif ($action === 'complete') {
                $payload = $this->completeOperation($op, $payload, $actor);
            } elseif ($action === 'inspect') {
                $operationName = $op->operation_name_snapshot ?: $op->stage_name_snapshot ?: '检验';
                $payload['operation_name'] = $operationName;
                if (($payload['result'] ?? '') === 'failed' && trim((string) ($payload['reason'] ?? '')) === '') {
                    $this->fail("请填写{$operationName}不合格原因。");
                }
                if (! empty($payload['complete_before_inspect'])) {
                    $this->assertOwner($op, $actorId);
                    if (! ShipmentOperationCapabilities::supportsInspectComplete($op)) $this->fail("「{$operationName}」未启用检验并完工。");
                    $auth = app(AuthContextService::class);
                    if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true)) $this->fail('没有发货质检权限。');
                    $lines = $this->serialLines($op);
                    $waitingIds = $lines->isEmpty() ? [] : $this->selectedSerialLines($op, $payload)->filter(fn ($line) =>
                        ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                            ->where('round', $line->quality_round)->where('status', 'waiting')->exists())
                        ->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])->all();
                    if ($waitingIds !== [] || ($lines->isEmpty() && $op->status === 'IN_PROGRESS')) {
                        if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.execute', $auth->permissionCodes($actor), true)) $this->fail('没有发货作业权限。');
                        $quantity = $lines->isEmpty() ? (string) $op->contents()->current()->sum('base_qty') : (string) count($waitingIds);
                        // 组合工序最后一台合格时同步登记随箱无码件，逐台不合格不能顺带完成配件。
                        if ($lines->isNotEmpty() && ShipmentPackingPolicy::isPackagingNode($op) && ($payload['result'] ?? '') === 'passed'
                            && $lines->every(fn ($line) => in_array($line->serial_snapshot['inventory_serial_ids'][0], $waitingIds)
                                || ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                                    ->where('round', $line->quality_round)->where('status', 'completed')->exists())) {
                            $quantity = (string) $op->contents()->current()->sum('base_qty');
                        }
                        $this->completeOperation($op, ['inventory_serial_ids' => $waitingIds, 'completed_base_qty' => $quantity], $actor);
                    }
                }
                $media = app(ProductionMediaService::class)->normalize($payload['media'] ?? [], $actor, 'inspect');
                $payload['media'] = $media;
                $op->media = array_merge($op->media ?? [], $media);
                if ($this->serialLines($op)->isNotEmpty()) {
                    $this->inspectSerials($op, $payload, $actor, $media);
                } else {
                    if ($op->status !== 'WAIT_QUALITY') $this->fail("「{$operationName}」当前不处于待质检状态。");
                    $auth = app(AuthContextService::class);
                    if (! $auth->isSuperAdmin($actor) && ! in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true)) $this->fail('没有发货质检权限。');
                    if (! in_array($payload['result'] ?? '', ['passed', 'failed'], true)) $this->fail('请选择合格或不合格。');
                    $passed = $payload['result'] === 'passed';
                    $op->fill(['quality_result' => $payload['result'], 'inspected_by_legacy_id' => $actorId,
                        'inspected_at' => now(), 'inspection_remark' => $payload['reason'] ?? null,
                        'status' => $passed ? 'COMPLETED' : 'READY', 'completed_at' => $passed ? now() : null]);
                }
            } else $this->fail('未知发货作业动作。');
            $op->business_version = (int) $op->business_version + 1;
            $op->save();
            if (! in_array($action, $outboundActions, true)) {
                $serial = $this->serialLines($op)->isNotEmpty();
                if ($serial) {
                    $this->refreshSerialOperations((int) $op->package_id);
                    $op->refresh();
                }
                if (in_array($action, ['complete', 'inspect'], true) && $op->status === 'COMPLETED') {
                    // 合箱时包装之间还可能有只覆盖主件的无码作业。先推进非发运节点，最后才轮到发运。
                    $remaining = ShipmentPackingOperation::query()->where('package_id', $op->package_id)->where('chain_key', $op->chain_key)
                        ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->orderBy('sequence')->lockForUpdate()->get();
                    $next = $remaining->first(fn ($step) => ! ShipmentOperationCapabilities::isDispatchStep($step)) ?? $remaining->first();
                    if ($next?->status === 'WAITING' && $this->serialLines($next)->isEmpty()) {
                        $next->update(['status' => 'READY', 'business_version' => (int) $next->business_version + 1]);
                    }
                    if (! $serial) $this->refreshSerialOperations((int) $op->package_id);
                }
            }
            $this->log($shipment->id, $op->id, $action, $actor, collect($payload)->except(['client_command_id'])->all());
            return ['shipment_id' => (int) $shipment->id, 'operation_id' => (int) $op->id, 'status' => $op->status,
                'business_version' => (int) $op->business_version, 'application_id' => $payload['application_id'] ?? null,
                'dispatch_no' => $payload['dispatch_no'] ?? null];
        });
    }

    public function assertReady(SalesShipment $shipment, ?array $packageIds = null): void
    {
        app(ShipmentPackageReadinessChecker::class)->assertReady($shipment, $packageIds);
    }

    /** 只读批量判定与 assertReady 保持同一业务条件；正式命令仍必须在锁内调用 assertReady。 */
    public function packageReadiness(\Illuminate\Support\Collection $shipments, ?array $sourceContexts = null): array
    {
        return app(ShipmentPackageReadinessChecker::class)->packageReadiness($shipments, $sourceContexts);
    }

    public function dispatchablePackages(SalesShipment $shipment, ?array $readiness = null, ?ShipmentPackingReadContext $facts = null): array
    {
        return app(ShipmentPackageReadinessChecker::class)->dispatchablePackages($shipment, $readiness, $facts);
    }

    public function assertCanCancel(SalesShipment $shipment): void
    {
        app(ShipmentPackagePreparationService::class)->assertCanCancel($shipment);
    }

    /** 调用方已在同一订单变更事务内撤销明细；冻结成员仍供历史工时、耗料分摊，不能改成剩余商品。 */
    public function cancelOrderLines(SalesShipment $shipment, array $lineIds, object $actor): void
    {
        app(ShipmentPackagePreparationService::class)->cancelOrderLines($shipment, $lineIds, $actor);
    }

    public function projection(ShipmentPackingOperation $op, int $actorId, array $filters = []): array
    {
        return $this->operationProjection($op, $actorId, new ShipmentPackingReadContext(new \Illuminate\Database\Eloquent\Collection([$op]), $actorId), $filters);
    }

    /** 列表共用当前页事实，响应字段与详情保持兼容，明细分页仍由详情入口处理。 */
    public function listProjection(ShipmentPackingOperation $op, int $actorId, ShipmentPackingReadContext $facts): array
    {
        return $this->operationProjection($op, $actorId, $facts, [], true);
    }

    private function contentImages(Collection $contents, ShipmentPackingReadContext $facts, WorkshopReferenceService $references): array
    {
        // 同页作业共用读取上下文。遇到缺图快照时批量补查主档，只输出本作业可见的包裹内容。
        $needsMaster = fn ($line) => $line && ! $line->relationLoaded('product') && ! $references->productImageFromSnapshot($line);
        if ($contents->pluck('shipmentLine.orderLine')->contains($needsMaster)) {
            $lines = $facts->contents->pluck('shipmentLine.orderLine')->filter($needsMaster)->unique('id');
            (new ModelCollection($lines))->loadMissing(['product:id,image', 'sku:id,image']);
        }

        return $contents->mapWithKeys(fn ($row) => [
            $row->id => $references->productImageForOrderLine($row->shipmentLine?->orderLine, (int) $row->item_id, $row->shipmentLine?->item),
        ])->all();
    }

    private function operationProjection(ShipmentPackingOperation $op, int $actorId, ShipmentPackingReadContext $facts, array $filters = [], bool $list = false): array
    {
        $labor = $op->laborSessions();
        $totals = $facts->laborTotals->get($op->id, collect());
        $participants = $op->participants->map(fn ($row) => ['employee_legacy_id' => (int) $row->employee_legacy_id,
            'name' => $row->employee_name_snapshot, 'role' => $row->role, 'is_active' => (bool) $row->is_active,
            'actual_labor_minutes' => bcadd((string) ($totals[$row->employee_legacy_id]->closed_minutes ?? 0), '0', 2),
            'has_labor' => (int) ($totals[$row->employee_legacy_id]->session_count ?? 0) > 0,
            'is_timing' => (int) ($totals[$row->employee_legacy_id]->active_count ?? 0) > 0,
            'started_at' => ($started = $totals[$row->employee_legacy_id]->active_started_at ?? null) ? \Illuminate\Support\Carbon::parse($started)->toIso8601String() : null])->values()->all();
        $sessions = $list ? $facts->laborPage($op)
            : (clone $labor)->orderByDesc('id')->paginate(10, ['*'], 'labor_page', max(1, (int) ($filters['labor_page'] ?? 1)));
        $names = $list ? $facts->employeeNames : DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $sessions->getCollection()->pluck('employee_legacy_id'))
            ->get(['legacy_id', 'nickname', 'username'])->keyBy('legacy_id');
        $sessions->setCollection($sessions->getCollection()->map(fn ($row) => [
            'id' => (int) $row->id, 'employee_legacy_id' => (int) $row->employee_legacy_id,
            'employee_name' => ($names[$row->employee_legacy_id]->nickname ?? '') ?: ($names[$row->employee_legacy_id]->username ?? null),
            'status' => $row->status, 'started_at' => $row->started_at?->toISOString(), 'ended_at' => $row->ended_at?->toISOString(),
            'end_reason' => $row->ended_at ? $row->status : null, 'actual_labor_minutes' => $row->actual_labor_minutes]));
        $me = collect($participants)->firstWhere('employee_legacy_id', $actorId);
        $active = ! in_array($op->status, ['COMPLETED', 'CANCELLED'], true);
        $kittingService = app(ShipmentPackingKittingService::class);
        $ownerCanApply = (int) $op->owner_legacy_id === $actorId && $kittingService->canReceive($op, $facts);
        $pendingMaterials = $facts->applications->where('operation_id', $op->id)->where('kind', 'materials')
            ->contains(fn ($row) => $facts->openApplicationIds->has($row->id));
        $actualReport = app(ShipmentPackingActualMaterialService::class)->operationReport($op, $actorId, $facts, $list);
        $kitting = $kittingService->projection($op, $actorId, $facts);
        $canComplete = $ownerCanApply && $op->status === 'IN_PROGRESS' && ! $pendingMaterials && (! $kitting || $kitting['confirmed'])
            && (! $actualReport['required_before_complete'] || $op->materials->contains(fn ($row) =>
                $row->posted_at !== null && ($row->usage_snapshot['status'] ?? null) !== 'revoked'));
        $myOpen = $facts->activeSessions->get($op->id);
        $sharePlan = null;
        $contents = $facts->operationContents($op, $op->status !== 'CANCELLED');
        $historical = $op->status === 'CANCELLED' || ($op->status === 'COMPLETED' && $contents->isEmpty());
        if ($historical && $contents->isEmpty()) $contents = $facts->operationContents($op, false);
        $references = app(WorkshopReferenceService::class);
        $images = $this->contentImages($contents, $facts, $references);
        $singleProduct = $contents->unique(fn ($row) => $row->sales_order_line_id.':'.$row->item_id)->count() === 1;
        $currentQuantity = $contents->reduce(fn ($quantity, $content) => bcadd($quantity, (string) $content->base_qty, 8), '0');
        $materialQuantity = $kittingService->materialReferenceQuantity($contents);
        $serialResults = $historical ? [] : $this->operationSerialResults($op, $actorId, $facts);
        // 页面与继续执行只算当前商品，原始计划及成员保留给历史事实分摊。
        $completedQuantity = $historical ? (string) $op->completed_base_qty : ($serialResults !== []
            ? bcadd((string) collect($serialResults)->where('status', 'completed')->count(), $this->completedAnonymousQuantity($op, true, $facts), 8)
            : (bccomp((string) $op->completed_base_qty, $currentQuantity, 8) > 0 ? $currentQuantity : (string) $op->completed_base_qty));
        return ['id' => (int) $op->id, 'shipment_id' => (int) $op->shipment_id, 'package_id' => (int) $op->package_id, 'share_plan' => $sharePlan,
            'production_operation_id' => $op->operation_id ? (int) $op->operation_id : null,
            'package_no' => $op->package?->package_no, 'operation_name' => $op->operation_name_snapshot,
            'is_public_snapshot' => (bool) $op->is_public_snapshot,
            'stage_id' => $op->production_stage_id ? (int) $op->production_stage_id : null, 'stage_code' => $op->stage_code_snapshot,
            'stage_name' => $op->stage_name_snapshot, 'sequence' => (int) $op->sequence, 'status' => $op->status,
            'quality_result' => $op->quality_result, 'media' => $op->media ?? [],
            'shipment_operation_type' => $op->shipment_operation_type_snapshot,
            'capabilities' => ShipmentOperationCapabilities::fromPackingOperation($op),
            'serial_results' => $serialResults, 'kitting' => $kitting,
            'owner_legacy_id' => $op->owner_legacy_id ? (int) $op->owner_legacy_id : null,
            'planned_base_qty' => $currentQuantity, 'completed_base_qty' => $completedQuantity,
            'business_version' => (int) $op->business_version, 'participants' => $participants,
            'shipment_no' => $op->shipment?->shipment_no, 'shipment_version' => (int) ($op->shipment?->business_version ?? 0),
            'order_info' => $this->orderInfo($op, $facts),
            'operation_notes' => $op->shipment ? app(OperationNoteService::class)->forShipmentStation(
                $op->shipment,
                (string) $op->shipment_operation_type_snapshot,
                $contents->pluck('sales_order_line_id')->filter()->map('intval')->unique()->values()->all(),
                $op
            ) : ['sales_note' => null, 'supervisor_note' => null],
            'workshop_reference' => $references->forShipmentOperation($op, $facts),
            // 多行合包时每行各用自己的产品图，不用其中一行代替整包。
            'product_image' => $singleProduct ? $images[$contents->first()->id] : null,
            // 和生产任务页一样：我这道累计用了多久、是否在计时（开始时间给小程序走秒）
            'my' => ['is_participant' => (bool) $me, 'role' => $me['role'] ?? null, 'timing' => (bool) $myOpen,
                'started_at' => $myOpen?->started_at?->toIso8601String(),
                'closed_minutes' => (float) bcadd((string) ($totals[$actorId]->closed_minutes ?? 0), '0', 2)],
            'labor' => ['schema_ready' => true, 'closed_minutes' => bcadd($totals->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->closed_minutes, 8), '0'), '0', 2),
                'active_count' => (int) $totals->sum('active_count'),
                'my_active_session_id' => $myOpen?->id,
                'shared' => false, 'sessions' => $sessions->toArray()],
            'contents' => $contents->map(fn ($row) => [
                'id' => $row->id, 'product_name' => $row->shipmentLine?->orderLine?->product_name,
                'product_image' => $images[$row->id],
                'sales_order_line_id' => (int) $row->sales_order_line_id,
                ...BomOptionDisplay::forLine($row->shipmentLine?->orderLine),
                'item_name' => $row->shipmentLine?->orderLine?->item_name, 'base_qty' => $row->base_qty,
                'packaging_scheme_name' => $row->packaging_scheme_name_snapshot,
                'inventory_serial_ids' => $row->serial_snapshot['inventory_serial_ids'] ?? [],
                'serial_nos' => $facts->serials->only($row->serial_snapshot['inventory_serial_ids'] ?? [])->sortBy('id')->pluck('serial_no')->all()])->all(),
            'material_requirements' => collect(ShipmentPackingPolicy::isPackagingNode($op) ? $op->packaging_materials_snapshot : [])->map(fn ($row) => [
                'item_id' => (int) $row['component_item_id'], 'item_name' => $facts->items->get($row['component_item_id'])?->item_name,
                'required_base_qty' => bcmul((string) $row['base_qty_per_output_unit'], $materialQuantity, 8)]
                + ($facts->items->get($row['component_item_id'])?->cuttingSpec() ?? []))->all(),
            'actual_material_report' => $actualReport,
            'materials' => $op->materials->reject(fn ($row) => ($row->usage_snapshot['status'] ?? null) === 'revoked')
                ->values()->map(fn ($row) => ['id' => $row->id, 'item_name' => $row->item?->item_name,
                'unit_name' => $row->usage_snapshot['unit_name'] ?? $facts->unitNames->get($row->unit_id)
                    ?? app(UnitConversionDomainService::class)->canonicalUnit($row->item?->unit)?->unit_name,
                'inventory_balance_id' => $row->inventory_balance_id, 'base_qty' => $row->base_qty, 'usage_snapshot' => $row->usage_snapshot, 'posted_at' => $row->posted_at]
                + ShipmentPackingActualMaterialService::materialSpec($row->item, $row->usage_snapshot))->all(),
            'allowed_actions' => [
                'claim' => $active && ! $op->owner_legacy_id && $kittingService->canPrepare($op, $facts)
                    && $facts->configuredIds->has($op->id),
                'collaborators' => $active && (int) $op->owner_legacy_id === $actorId,
                'start' => $active && (! $kitting || $kitting['confirmed'] || (ShipmentPackingPolicy::isPackagingNode($op) && $op->status === 'IN_PROGRESS')) && (
                    ($me && $me['is_active'] && ! $me['is_timing'] && ($op->status === 'IN_PROGRESS' || ((int) $op->owner_legacy_id === $actorId && $op->status === 'READY')))
                    || (! $op->owner_legacy_id && $op->status === 'READY' && $kittingService->canPrepare($op, $facts)
                        && $facts->configuredIds->has($op->id))
                ),
                'pause' => $active && $me && $me['is_timing'],
                'materials' => ShipmentPackingPolicy::isPackagingNode($op) && ! $actualReport['enabled'] && ! empty($op->packaging_materials_snapshot) && $ownerCanApply && ! $pendingMaterials,
                'complete' => $canComplete,
                'inspect_complete' => $active && $facts->quality && $facts->canExecutePacking && ShipmentOperationCapabilities::supportsInspectComplete($op)
                    && $canComplete,
                'inspect' => $active && $facts->quality && ($serialResults === []
                    ? $op->status === 'WAIT_QUALITY'
                    : collect($serialResults)->contains(fn ($row) => $row['allowed_actions']['inspect'])),
            ]];
    }

    public function resetSerialRound(SalesShipmentLine $line): void
    {
        app(ShipmentPackingStateService::class)->resetSerialRound($line);
    }

    private function serialLines(ShipmentPackingOperation $op)
    {
        return app(ShipmentPackingStateService::class)->serialLines($op);
    }

    private function legacyPosted(SalesShipment $shipment): bool
    {
        return app(ShipmentPackingPolicy::class)->legacyPosted($shipment);
    }

    private function precedingCompleted(ShipmentPackingOperation $op, SalesShipmentLine $line): bool
    {
        return app(ShipmentPackingStateService::class)->precedingCompleted($op, $line);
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
        if ($op->status !== 'IN_PROGRESS') $this->fail('只有进行中的发货作业可以完成。');
        $this->outbound->assertNoPendingMaterials($op);
        app(ShipmentPackingKittingService::class)->assertConfirmed($op);
        $media = app(ProductionMediaService::class)->normalize($payload['media'] ?? [], $actor, 'complete');
        $payload['media'] = $media;
        $op->media = array_merge($op->media ?? [], $media);
        if ($this->serialLines($op)->isNotEmpty()) {
            if (ShipmentPackingPolicy::isPackagingNode($op) && empty($payload['inventory_serial_ids'])) {
                $payload['inventory_serial_ids'] = $this->serialLines($op)->filter(fn ($line) => $line->line_status === 'prepared'
                    && ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                        ->where('round', $line->quality_round)->where('status', 'waiting')->exists())
                    ->map(fn ($line) => (int) $line->serial_snapshot['inventory_serial_ids'][0])->values()->all();
            }
            $this->completeSerials($op, $payload, $actor, $media);
        } else {
            $currentQuantity = (string) $op->contents()->current()->sum('base_qty');
            if (bccomp(CuttingDecimal::value($payload['completed_base_qty'] ?? '', 8, true), $currentQuantity, 8) !== 0) $this->fail('完成数量必须等于本工序仍有效的包裹产品数量；不足的产品不能随包裹发货。');
            $this->assertCompletionMaterials($op);
            // A responsible person cannot stop another person's timer. Each collaborator
            // pauses their own work before the owner confirms this package's good quantity.
            if ($op->laborSessions()->where('status', 'ACTIVE')->where('employee_legacy_id', '!=', $actorId)->exists()) $this->fail('协同人须先暂停本人的计时，再由接单人完成工序。');
            foreach ($op->laborSessions()->where('status', 'ACTIVE')->lockForUpdate()->get() as $session) $this->closeSession($session, 'COMPLETED');
            if (! $op->laborSessions()->where('employee_legacy_id', $actorId)->exists()) $this->fail('接单人必须记录实际作业工时。');
            $qualityRequired = $op->quality_mode_snapshot !== 'none' || ShipmentOperationCapabilities::supportsInspectComplete($op);
            $op->fill(['status' => $qualityRequired ? 'WAIT_QUALITY' : 'COMPLETED',
                'completed_base_qty' => $currentQuantity, 'completed_at' => $qualityRequired ? null : now()]);
        }
        return $payload;
    }

    private function assertCompletionMaterials(ShipmentPackingOperation $op): void
    {
        if (app(ShipmentPackingActualMaterialService::class)->assertForCompletion($op)
            || ! ShipmentPackingPolicy::isPackagingNode($op) || empty($op->packaging_materials_snapshot)) return;
        $posted = $op->materials()->whereNotNull('posted_at')->lockForUpdate()->get()
            ->reject(fn ($row) => ($row->usage_snapshot['status'] ?? null) === 'revoked')->keyBy('item_id');
        foreach ($op->packaging_materials_snapshot as $required) {
            if (! $posted->has($required['component_item_id'])) $this->fail('本工序配置的包装材料尚未登记正式库存耗用。');
        }
    }

    private function completeSerials(ShipmentPackingOperation $op, array $payload, object $actor, array $media): void
    {
        $anonymous = $op->contents()->current()->get()->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']));
        $anonymousQty = (string) $anonymous->sum('base_qty');
        // 仅本作业覆盖的混装内容可计入完成量。设备专属前置作业不关联随箱配件。
        $mixed = $anonymous->isNotEmpty();
        $lines = empty($payload['inventory_serial_ids']) && $mixed
            ? collect() : $this->selectedSerialLines($op, $payload);
        $qty = CuttingDecimal::value($payload['completed_base_qty'] ?? '', 8, true);
        $wholePackage = ! $this->serialLines($op)->contains(fn ($line) => ! $lines->contains('id', $line->id)
            && ! ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)
                ->whereIn('status', ['completed', 'wait_quality'])->exists());
        $withAnonymous = $mixed && bccomp($anonymousQty, '0', 8) > 0
            && (bccomp($qty, bcadd((string) $lines->count(), $anonymousQty, 8), 8) === 0
                || ($wholePackage && bccomp($qty, (string) $op->contents()->current()->sum('base_qty'), 8) === 0));
        if (! $withAnonymous && bccomp($qty, (string) $lines->count(), 8) !== 0) $this->fail('本次完成数量必须等于所选设备数量，混装整包可包含本工序的无码配件数量。');
        $this->assertCompletionMaterials($op);
        if ($op->laborSessions()->where('status', 'ACTIVE')->where('employee_legacy_id', '!=', $actor->legacy_id)->exists()) $this->fail('协同人须先暂停本人的计时，再由接单人确认成果。');
        if (! $op->laborSessions()->where('employee_legacy_id', $actor->legacy_id)->exists()) $this->fail('接单人必须记录实际作业工时。');
        foreach ($lines as $line) {
            if (! $this->precedingCompleted($op, $line)) $this->fail('所选设备的前道发货作业尚未合格。');
            $result = ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->lockForUpdate()->firstOrFail();
            if ($result->status !== 'waiting') $this->fail('所选设备已经登记过本轮成果，不能重复完成。');
            $quality = ShipmentOperationCapabilities::supportsInspectComplete($op) || $op->quality_mode_snapshot !== 'none';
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
            if ($payload['result'] === 'failed') app(ShipmentSerialApplicationService::class)->failSerial($line, $payload, $actor, $result, $media,
                $op->shipment_operation_type_snapshot, $op->operation_name_snapshot ?: $op->stage_name_snapshot ?: '检验');
            else $result->media = array_merge($result->media ?? [], $media);
            $result->update(['status' => $payload['result'] === 'passed' ? 'completed' : 'failed', 'quality_result' => $payload['result'],
                'inspected_by_legacy_id' => (int) $actor->legacy_id, 'inspected_at' => now(), 'reason' => $payload['reason'] ?? null]);
        }
        $op->fill(['status' => 'IN_PROGRESS']);
    }

    private function refreshSerialOperations(int $packageId, ?array $operationIds = null): void
    {
        app(ShipmentPackingStateService::class)->refreshSerialOperations($packageId, $operationIds);
    }

    private function completedAnonymousQuantity(ShipmentPackingOperation $op, bool $current = true, ?ShipmentPackingReadContext $facts = null): string
    {
        return app(ShipmentPackingStateService::class)->completedAnonymousQuantity($op, $current, $facts);
    }

    private function operationSerialResults(ShipmentPackingOperation $op, int $actorId, ShipmentPackingReadContext $facts): array
    {
        if ($facts->legacyShipmentIds->has($op->shipment_id)) return [];
        // serialLines 按有效发货明细判定，不因历史包裹取消而丢失原作业的设备事实。
        $lines = $facts->operationContents($op, false)->pluck('shipmentLine')->filter()->unique('id')->sortBy('id')
            ->filter(fn ($line) => $line->line_status !== null && ! in_array($line->line_status, ['cancelled', 'replaced'], true)
                && count($line->serial_snapshot['inventory_serial_ids'] ?? []) === 1 && bccomp((string) $line->base_qty, '1', 8) === 0);
        $state = app(ShipmentPackingStateService::class);
        $quality = $facts->quality;
        $canReturn = $facts->canReturn;
        return $lines->flatMap(function ($line) use ($op, $actorId, $quality, $canReturn, $facts, $state) {
            $row = $facts->result((int) $op->id, (int) $line->id, (int) $line->quality_round);
            $repair = $line->line_status === 'repair' ? $this->repairState($line, $facts) : null;
            $ready = $line->line_status === 'prepared' && $state->precedingCompleted($op, $line, $facts);
            return $facts->serials->only($line->serial_snapshot['inventory_serial_ids'] ?? [])->sortBy('id')->map(function ($serial) use ($line, $row, $op, $actorId, $quality, $repair, $canReturn, $ready, $facts) {
                return ['shipment_line_id' => (int) $line->id, 'inventory_serial_id' => (int) $serial->id, 'serial_no' => $serial->serial_no,
                    'line_status' => $line->line_status, 'repair' => $repair,
                    // 返修合格：有发货过账权限的人在这里点「返修合格返回」，设备回待发区重新作业
                    'can_repair_return' => $repair && $repair['state'] === 'wait_return' && $canReturn,
                    'round' => (int) $line->quality_round, 'status' => $row?->status === 'waiting' && $ready ? 'ready' : ($row?->status ?? 'waiting'),
                    'quality_result' => $row?->quality_result, 'media' => $row?->media ?? [],
                    'requires_return_operation' => $facts->units->contains('inventory_serial_id', $serial->id),
                    'allowed_actions' => ['repair_return' => $repair && $repair['state'] === 'wait_return' && $canReturn,
                        'complete' => $ready && $row?->status === 'waiting' && (int) $op->owner_legacy_id === $actorId && $op->status === 'IN_PROGRESS',
                        'inspect' => $ready && $row?->status === 'wait_quality' && $quality]] + app(ShipmentSerialApplicationService::class)->stockLocationProjection($serial);
            });
        })->values()->all();
    }

    /** 检验不合格转返修的那台：返修中（在哪道）／返修合格等返回。 */
    private function repairState(SalesShipmentLine $line, ShipmentPackingReadContext $facts): ?array
    {
        $r = $facts->reworks->get($line->id);
        if (! $r) return ['state' => 'repairing', 'label' => '已转返修', 'rework_no' => null, 'reason' => null, 'work_order_id' => null, 'work_order_no' => null];
        $unit = $r->unit_id ? $facts->repairUnits->get($r->unit_id) : null;
        $at = $unit && $unit->status === 'rework' && $unit->current_operation_id
            ? $facts->repairOperationNames->get($unit->current_operation_id) : null;
        $state = $r->returned_at ? 'returned' : (ShipmentSerialApplicationService::canReturnRepair($r) ? 'wait_return' : 'repairing');
        return ['state' => $state, 'rework_no' => $r->rework_no, 'reason' => $r->reason,
            'work_order_id' => $r->work_order_id ? (int) $r->work_order_id : null,
            'work_order_no' => $r->work_order_id ? $facts->workOrders->get($r->work_order_id)?->work_order_no : null,
            'label' => match ($state) { 'repairing' => '返修中'.($at ? '，在「'.$at.'」' : ''),
                'wait_return' => $r->unit_id === null && $r->status === 'in_progress' ? '外部返修中，修好后可办理返修合格返回' : '返修已合格，点「返修合格返回」后按发货路线重新作业', default => '已返回' }];
    }

    /** 发货作业顶部的订单信息：有工单的设备沿用工单的比对快照（销售改过的标出来），再补上发货单自己的承运、备注。 */
    private function orderInfo(ShipmentPackingOperation $op, ShipmentPackingReadContext $facts): ?array
    {
        $shipment = $op->shipment;
        if (! $shipment) return null;
        $contents = $facts->operationContents($op);
        $serialIds = $contents->flatMap(fn ($c) => $c->serial_snapshot['inventory_serial_ids'] ?? [])->all();
        $woId = $serialIds ? $facts->units->whereIn('inventory_serial_id', $serialIds)->first()?->work_order_id : null;
        $wo = $woId ? $facts->workOrders->get($woId) : null;
        $brief = app(\App\Services\Erp\Manufacturing\OrderBrief::class);
        // 合包不能沿用第一台设备的选配。仅当工单和包裹指向同一销售行时，才使用该设备的变更基准。
        $lineIds = $contents->pluck('sales_order_line_id')->filter()->map('intval')->unique()->values()->all();
        $lineId = count($lineIds) === 1 ? $lineIds[0] : null;
        $info = null;
        if ($wo && (! $shipment->sales_order_id || ($lineId && $brief->resolve($wo) === [(int) $shipment->sales_order_id, $lineId]))) {
            $info = $brief->forWorkOrder($wo);
        }
        if (! $info && $shipment->sales_order_id) {
            $info = $brief->forSalesOrder((int) $shipment->sales_order_id, $lineId, $lineIds);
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
        return app(ShipmentPackagePreparationService::class)->originRoute($line);
    }

    private function candidateQuery(SalesShipmentLine $line)
    {
        $schemes = $this->shipmentNodes($this->originRoute($line))->filter(ShipmentPackingPolicy::isPackagingNode(...))
            ->pluck('packaging_scheme_id')->filter()->map('intval')->unique()->all();
        return ProductionRouting::query()->applicableToItem((int) $line->item_id)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', $line->orderLine?->product_id))
            ->where(fn ($q) => $q->whereNull('sku_id')->orWhere('sku_id', $line->orderLine?->sku_id))
            ->whereHas('operations', fn ($q) => $q->where('execution_context', 'shipment'))
            ->when($schemes !== [], fn ($routes) => $routes->whereDoesntHave('operations', fn ($q) => $q->where('execution_context', 'shipment')
                ->where(fn ($kind) => ShipmentOperationCapabilities::whereCapability($kind, 'requires_packaging', routing: true))
                ->where(fn ($kind) => ShipmentOperationCapabilities::whereCapability($kind, 'is_dispatch_step', false, routing: true))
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
            $route = app(ProductionMasterDataService::class)->shipmentSnapshot($candidate, $line);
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
        return $routes;
    }

    public function isDirectDispatchableAccessory(SalesShipmentLine $line, ?array $workOrderLineIds = null): bool
    {
        return app(ShipmentPackingPolicy::class)->isDirectDispatchableAccessory($line, $workOrderLineIds);
    }

    public function requiresRouteSelection(SalesShipmentLine $line): bool
    {
        return app(ShipmentPackagePreparationService::class)->requiresRouteSelection($line);
    }

    public function directLoadingNode(): array
    {
        return app(ShipmentPackagePreparationService::class)->directLoadingNode();
    }

    public function directAccessoryNodes(): array
    {
        return app(ShipmentPackagePreparationService::class)->directAccessoryNodes();
    }

    /** 提取发货段中位于首个打包节点之前的前置工序；用于多包装方案交接时延迟打包作业生成。 */
    private function prePackingNodes(\Illuminate\Support\Collection $sortedShipmentNodes): \Illuminate\Support\Collection
    {
        return app(ShipmentPackagePreparationService::class)->prePackingNodes($sortedShipmentNodes);
    }

    private function routeIdentity(?array $route): ?array
    {
        return $route ? ['id' => (int) ($route['routing_id'] ?? 0), 'routing_no' => $route['routing_no'] ?? null,
            'routing_name' => $route['routing_name'] ?? null, 'version' => (int) ($route['version'] ?? 0)] : null;
    }

    private function packingMaterials(?array $route): array
    {
        return $this->shipmentNodes($route)->filter(ShipmentPackingPolicy::isPackagingNode(...))->flatMap(fn ($node) => collect($node['packaging_materials'] ?? [])->map(function ($row) use ($node) {
            $item = Item::find((int) ($row['component_item_id'] ?? 0));
            return ['component_item_id' => (int) ($row['component_item_id'] ?? 0), 'item_code' => $item?->item_code,
                'item_name' => $item?->item_name, 'base_qty_per_output_unit' => $row['base_qty_per_output_unit'] ?? null,
                'operation_name' => $node['operation_name'] ?? null];
        }))->values()->all();
    }

    private function shipmentNodes(?array $route): \Illuminate\Support\Collection
    {
        return app(ShipmentPackingPolicy::class)->shipmentNodes($route);
    }

    private function canonicalSnapshot(array $snapshot): array
    {
        return app(ShipmentPackagePreparationService::class)->canonicalSnapshot($snapshot);
    }

    private function assertProductionReady(SalesShipment $shipment, ?array $lineIds = null, bool $selectingRoute = false): void
    {
        app(ShipmentPackageReadinessChecker::class)->assertProductionReady($shipment, $lineIds, $selectingRoute);
    }

    private function assertEditable(SalesShipment $shipment): void
    {
        app(ShipmentPackagePreparationService::class)->assertEditable($shipment);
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

    private function log(int $shipmentId, ?int $operationId, string $action, object $actor, array $payload): void
    {
        app(ShipmentPackagePreparationService::class)->log($shipmentId, $operationId, $action, $actor, $payload);
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['packing' => $message]); }
}
