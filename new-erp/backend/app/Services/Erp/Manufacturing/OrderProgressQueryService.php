<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Item;
use App\Models\Erp\MfgLaborSession;
use App\Models\Erp\MfgMaterialDelivery;
use App\Models\Erp\MfgMaterialReturn;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Models\Erp\ProductionOperationWorker;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLine;
use App\Services\Erp\ErpUserProjectionService;
use App\Services\Erp\Sales\SalesOrderProgressQueryService;
use App\Services\Erp\SalesOrderFulfillmentPolicy;
use App\Services\Erp\ShipmentOperationCapabilities;
use App\Services\Erp\ShipmentPackingPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 车间公共订单进度：所有登录员工都能看，不按接单人筛选（工序列表接单后别人就看不到了）。
 * 只读视图，明确投影生产字段，避开销售详情和会同步状态的任务查询。
 */
final class OrderProgressQueryService
{
    private const SALES_ORDER_FIELDS = [
        'id', 'sales_order_no', 'order_status', 'production_confirm_status', 'short_closed_at', 'order_source', 'legacy_order_id',
    ];

    private const WORK_ORDER_FIELDS = [
        'id', 'sales_order_line_id', 'work_order_no', 'product_name', 'sku_name', 'item_name', 'status',
        'source_type', 'started_at', 'rework_of_work_order_id', 'planned_qty', 'unit_name',
        'item_id', 'sku_id', 'sales_fulfillment_id', 'block_reason', 'pause_reason',
    ];

    private const STOCK_WORK_ORDER_FIELDS = [...self::WORK_ORDER_FIELDS, 'stock_reason', 'remark', 'bom_snapshot'];

    /** 按台视为已做完：完工待入库、待仓库确认、已入库。 */
    private const DONE_UNITS = ['completed', 'pending_receipt', 'stored'];

    private ?Collection $stageCatalog = null;

    /** 与 PC 同按 sort / id 排序。保留历史停用阶段和已冻结的作业名称，旧发货快照缺阶段时才取首个启用阶段。 */
    private function stageFields(array|object $source, string $context): array
    {
        $this->stageCatalog ??= DB::table('erp_production_stages')->orderBy('sort')->orderBy('id')
            ->get(['id', 'code', 'name', 'sort', 'status', 'execution_context'])->keyBy('id');
        $id = (int) (data_get($source, 'production_stage_id') ?: data_get($source, 'stage_id'));
        $snapshot = data_get($source, 'stage_name_snapshot') ?: data_get($source, 'stage_name');
        $stage = $this->stageCatalog->get($id);
        if (!$id && !$snapshot && $context === 'shipment') {
            $stage = $this->stageCatalog->first(fn ($row) => $row->execution_context === $context && $row->status === 'enabled');
            $id = (int) $stage?->id;
        }
        return [
            'stage_key' => $id ? 'stage:'.$id : 'unassigned:'.$context.':'.$snapshot,
            'stage_id' => $id ?: null, 'stage_code' => $stage?->code ?: data_get($source, 'stage_code_snapshot'),
            'stage_name' => $snapshot ?: ($stage?->name ?: '未分阶段'), 'stage_label' => $stage?->name ?: ($snapshot ?: '未分阶段'),
            'stage_sort' => (int) ($stage?->sort ?? data_get($source, 'stage_sort') ?? (4294967296 + (int) ($context === 'shipment'))),
            'execution_context' => $context,
        ];
    }

    private function stages(Collection $steps): array
    {
        return $steps->unique('stage_key')->sortBy([['stage_sort', 'asc'], ['stage_id', 'asc']])
            ->map(fn ($step) => array_intersect_key($step, array_flip([
                'stage_key', 'stage_id', 'stage_code', 'stage_name', 'stage_label', 'stage_sort', 'execution_context',
            ])))->values()->all();
    }

    public function paginate(array $filters): array
    {
        return ($filters['scope'] ?? 'sales') === 'stock' ? $this->paginateStock($filters) : $this->paginateSales($filters);
    }

    private function paginateSales(array $filters): array
    {
        $keyword = trim($filters['keyword'] ?? '');
        $page = SalesOrder::query()->select(self::SALES_ORDER_FIELDS)
            ->where('order_status', 'confirmed')
            ->where(function ($hasWork) {
                $hasWork->whereExists($this->productionOrders()->whereColumn('sales_order_id', 'erp_sales_orders.id')->selectRaw('1'))
                    ->orWhereExists(fn ($f) => $f->selectRaw('1')->from('erp_sales_order_fulfillments as sf')
                        ->whereColumn('sf.sales_order_id', 'erp_sales_orders.id')->where('sf.demand_status', 'confirmed'));
            })
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.addcslashes($keyword, '\\%_').'%';
                $q->where(fn ($q) => $q->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)
                    ->orWhereExists(fn ($l) => $l->selectRaw('1')->from('erp_sales_order_lines as sl')
                        ->whereColumn('sl.sales_order_id', 'erp_sales_orders.id')
                        ->where(fn ($w) => $w->where('sl.product_name', 'like', $like)->orWhere('sl.sku_name', 'like', $like)->orWhere('sl.item_name', 'like', $like))));
            })
            ->orderByDesc('id')->paginate($filters['per_page'] ?? 10, ['*'], 'page', $filters['page'] ?? null);

        $orderIds = $page->getCollection()->modelKeys();
        $roots = $orderIds === [] ? collect() : $this->productionOrders()->whereIn('sales_order_id', $orderIds)->orderBy('id')
            ->get(array_merge(self::WORK_ORDER_FIELDS, ['sales_order_id']))->groupBy('sales_order_id');
        $brief = app(OrderBrief::class);
        $brief->preload($orderIds);
        $allRoots = $roots->flatten(1);
        $lineContext = $this->fullLineContext($orderIds, $allRoots);
        [$overviews, $alertsByRoot] = $this->listProgress($allRoots);
        $page->through(function (SalesOrder $order) use ($roots, $brief, $lineContext, $overviews, $alertsByRoot) {
            $rows = $roots->get($order->id, collect());
            $counts = $rows->countBy('status');
            $finished = (int) (($counts['completed'] ?? 0) + ($counts['closed'] ?? 0));
            $status = match (true) {
                isset($counts['in_progress']) => 'in_progress',
                isset($counts['paused']) => 'paused',
                isset($counts['released']) => 'released',
                isset($counts['planned']) => 'planned',
                $finished > 0 => 'completed',
                $rows->isEmpty() => 'in_progress',
                default => 'cancelled',
            };
            $allLines = $this->orderFullLines($order, $rows, $lineContext, $alertsByRoot);
            $blocks = $this->blockSummary(array_merge(...array_column($allLines, 'block_alerts')));
            $overview = $overviews[$order->id] ?? ['unit_text' => '', 'current_text' => ''];
            $gaps = collect($allLines)->where('unconfirmed_qty', '>', 0.00000001);
            $unconfirmedText = null;
            if ($gaps->isNotEmpty()) {
                $units = $gaps->pluck('unit_name')->unique();
                $qtyText = $this->qty($gaps->sum('unconfirmed_qty'), 8).' '.($units->count() === 1 ? $units->first() : '件');
                $unconfirmedText = ($overview['unit_text'] !== '' ? '另有 ' : '').$qtyText.'待生产确认';
                $overview['unit_text'] .= ($overview['unit_text'] !== '' ? ' · ' : '').'待生产确认 '.$qtyText;
            }
            return [
                'id' => $order->id,
                'order_no' => $order->sales_order_no,
                'order_info' => $brief->forSalesOrder((int) $order->id),
                'products' => collect($allLines)->pluck('name')->unique()->implode('、'),
                'content_items' => array_map(fn ($l) => [
                    'name' => $l['name'],
                    'bom_option_items' => $l['bom_option_items'],
                    'config_summary' => $l['config_summary'],
                    'qty' => $l['qty_text'],
                    'confirmed_qty' => $l['confirmed_qty'],
                    'unconfirmed_qty' => $l['unconfirmed_qty'],
                    'src' => $l['src_label'],
                    'state' => $l['state_label'],
                    'state_cls' => $l['state_cls'],
                    'block_type' => $l['block_type'],
                    'block_title' => $l['block_title'],
                    'block_reason' => $l['block_reason'],
                    'block_alerts' => $l['block_alerts'],
                ], $allLines),
                'block_type' => $blocks['block_type'],
                'has_blocked' => $blocks['has_blocked'],
                'status_label' => $this->statusLabel($status, $blocks, '履约中'),
                'unconfirmed_text' => $unconfirmedText,
                'summary' => $rows->isNotEmpty() ? ('主工单 '.$rows->count().' 张 · 已完成 '.$finished.' 张') : ('共 '.count($allLines).' 项商品'),
            ] + $overview;
        });

        return $page->toArray();
    }

    /** 备货工单没有销售订单，以顶层备货工单为一行；随单补开的子工单挂在其下，不单独成行。 */
    private function paginateStock(array $filters): array
    {
        $keyword = trim($filters['keyword'] ?? '');
        $page = MfgWorkOrder::query()->where('source_type', 'stock')
            ->when($filters['stock_reason'] ?? null, fn ($q, $reason) => $q->where('stock_reason', $reason))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('erp_mfg_work_order_links as l')->whereColumn('l.child_work_order_id', 'erp_mfg_work_orders.id'))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.addcslashes($keyword, '\\%_').'%';
                $q->where(fn ($q) => $q->where('work_order_no', 'like', $like)->orWhere('product_name', 'like', $like)
                    ->orWhere('sku_name', 'like', $like)->orWhere('item_name', 'like', $like));
            })
            ->orderByDesc('id')->paginate($filters['per_page'] ?? 10, [...self::STOCK_WORK_ORDER_FIELDS, 'planned_finish_date', 'created_by_name'], 'page', $filters['page'] ?? null);

        $woIds = $page->getCollection()->modelKeys();
        $stepsByWo = $woIds === [] ? collect() : MfgWorkOrderOperation::query()
            ->whereIn('work_order_id', $woIds)->where('execution_context', 'production')
            ->orderBy('sequence')->orderBy('id')->get(['work_order_id', 'operation_name', 'completed_qty', 'status', 'work_status'])
            ->groupBy('work_order_id');

        [$overviews, $alertsByRoot] = $this->listProgress($page->getCollection(), true);
        $page->through(function (MfgWorkOrder $wo) use ($stepsByWo, $overviews, $alertsByRoot) {
            $planned = (float) $wo->planned_qty;
            $blocks = $this->blockSummary($alertsByRoot[$wo->id] ?? []);
            return [
                'id' => $wo->id,
                'order_no' => $wo->work_order_no,
                'products' => $this->name($wo),
                'planned_text' => $this->qty($planned).' '.($wo->unit_name ?: '台'),
                'due_date' => $wo->planned_finish_date?->format('m-d'),
                ...WorkOrderQueryService::stockReasonFields($wo, reasonAsText: true),
                'created_by_name' => $wo->created_by_name,
                'steps' => ($stepsByWo->get($wo->id) ?? collect())->map(fn ($op) => [
                    'name' => $op->operation_name,
                    'done' => (float) $op->completed_qty,
                    'active' => $op->status === 'in_progress' || $op->work_status === 'in_progress',
                    'total' => $planned,
                ])->values()->all(),
                'status_label' => $this->statusLabel($wo->status, $blocks),
                'summary' => '备货工单',
            ] + $blocks + BomOptionDisplay::fromSnapshot($wo->bom_snapshot) + ($overviews[$wo->id] ?? ['unit_text' => '', 'current_text' => '']);
        });

        return $page->toArray();
    }

    /**
     * 列表行不展开就能看到：按台完成情况，以及整棵工单树（含子工单）当前谁在做哪道。
     * 按整页预取，避免逐订单（备货按主工单）查询设备、子工单、接单人和计时。
     * @return array{array<int, array{unit_text: string, current_text: string}>, array<int, array>}
     */
    private function listProgress(Collection $roots, bool $stock = false): array
    {
        $active = $roots->where('status', '!=', 'cancelled')->keyBy('id');
        if ($active->isEmpty()) return [[], []];
        [$orders, , $groups, $alertsByRoot] = $this->workOrderTree($active, $stock);
        $current = $this->currentOperations($orders->keys());
        $units = MfgWorkOrderUnit::query()->whereIn('work_order_id', $active->keys())->whereNotIn('status', ['scrapped', 'cancelled'])
            ->get(['work_order_id', 'status', 'started_at'])->groupBy(fn ($unit) => $groups[$unit->work_order_id]);
        $result = [];
        foreach ($orders->groupBy(fn ($wo) => $groups[$wo->id], true) as $key => $rows) {
            $result[$key] = $this->overview($rows->intersectByKeys($active), $rows, $units->get($key, collect()), $current);
        }

        return [$result, $alertsByRoot];
    }

    private function overview(Collection $active, Collection $orders, Collection $units, array $current): array
    {
        // 同一订单可能混有台、个等不同单位，不同时不硬套第一个单位。
        $unitNames = $active->map(fn ($wo) => $wo->unit_name ?: '台')->unique();
        $unitName = $unitNames->count() === 1 ? $unitNames->first() : '件';
        if ($units->isEmpty()) {
            $unitText = '计划 '.$this->qty($active->sum(fn ($wo) => (float) $wo->planned_qty)).' '.$unitName.' · 尚未生成设备编号';
        } else {
            $done = $units->whereIn('status', self::DONE_UNITS)->count();
            // 从未开过工的才算未开工；做完一道等下一道的仍算在制。
            $notStarted = $units->where('status', 'waiting')->whereNull('started_at')->count();
            $unitText = '共 '.$units->count().' '.$unitName.' · 已完工 '.$done.' · 在制 '.($units->count() - $done - $notStarted).' · 未开工 '.$notStarted;
        }

        $parts = [];
        foreach ($orders as $id => $wo) {
            if (empty($current[$id])) continue;
            $prefix = $active->has($id) ? ($active->count() > 1 ? $this->name($wo).'：' : '') : $this->name($wo).'(子)：';
            $parts[] = $prefix.implode('；', $current[$id]);
        }

        return ['unit_text' => $unitText, 'current_text' => implode(' ｜ ', $parts)];
    }

    /**
     * 工单当前做到哪道、谁接单、谁在计时。工序列表上级卡片与订单进度共用这一份口径。
     * @return array<int, string[]> 工单 ID => 进行中工序描述
     */
    public function currentOperations(Collection $workOrderIds): array
    {
        $ops = MfgWorkOrderOperation::query()->whereIn('work_order_id', $workOrderIds)->where('execution_context', 'production')
            ->where('status', '!=', 'done')->orderBy('sequence')->orderBy('id')->get(['id', 'work_order_id', 'operation_name']);
        if ($ops->isEmpty()) return [];
        $ids = $ops->modelKeys();
        $here = MfgWorkOrderUnit::query()->whereIn('current_operation_id', $ids)->whereIn('status', TaskService::SELECTABLE)
            ->selectRaw('current_operation_id, COUNT(*) AS qty')->groupBy('current_operation_id')->pluck('qty', 'current_operation_id');
        $owners = MfgTaskParticipant::query()->whereIn('work_order_operation_id', $ids)->where('lane', 'normal')
            ->where('role', 'owner')->where('is_active', true)->pluck('employee_name', 'work_order_operation_id');
        $timing = MfgLaborSession::query()->whereIn('work_order_operation_id', $ids)->where('status', 'active')
            ->get(['work_order_operation_id', 'employee_name'])->groupBy('work_order_operation_id');

        return $ops->filter(fn ($op) => (int) ($here[$op->id] ?? 0) > 0 || $timing->has($op->id))
            ->groupBy('work_order_id')
            ->map(fn ($rows) => $rows->map(function ($op) use ($owners, $timing) {
                $names = $timing->get($op->id, collect())->pluck('employee_name')->filter()->unique()->values();
                $owner = $owners[$op->id] ?? null;
                $state = $names->isNotEmpty() ? $names->implode('、').' 计时中' : ($owner ? $owner.' 已接单' : '待接单');
                return $op->operation_name.' · '.$state;
            })->values()->all())
            ->all();
    }

    public function show(int $id, ?int $executorId = null, string $scope = 'sales', ?object $actor = null): array
    {
        $canOpenWorkOrder = $actor && app(WorkOrderReadAccessService::class)->canView($actor, true);
        if ($scope === 'stock') {
            $roots = MfgWorkOrder::query()->where('source_type', 'stock')->whereKey($id)->get(self::STOCK_WORK_ORDER_FIELDS);
            if ($roots->isEmpty()) throw new WorkOrderDomainException('not_found', '该备货工单不存在。', 404);
            $orderNo = $roots->first()->work_order_no;
            $cancelled = false;
        } else {
            $order = SalesOrder::query()->findOrFail($id, self::SALES_ORDER_FIELDS);
            $roots = $this->productionOrders()->where('sales_order_id', $id)->orderBy('id')->get(self::WORK_ORDER_FIELDS);
            $orderNo = $order->sales_order_no;
            $cancelled = $order->order_status === 'cancelled';
        }

        [$workOrders, $children, , $alertsByRoot] = $roots->isEmpty() ? [collect(), [], [], []] : $this->workOrderTree($roots, $scope === 'stock', $scope === 'stock');
        $operations = $workOrders->isEmpty() ? collect() : $this->operations($workOrders, $executorId, $cancelled);
        $units = $workOrders->isEmpty() ? collect() : $this->units($workOrders);
        $progress = $workOrders->isEmpty() ? [] : $this->operationProgress($workOrders);
        if ($scope === 'stock') {
            $blocks = $this->blockSummary($alertsByRoot[$id] ?? []);
        } else {
            $context = $this->fullLineContext([$id], $roots, $units);
            $allLines = $this->orderFullLines($order, $roots, $context, $alertsByRoot);
            $blocks = $this->blockSummary(array_merge(...array_column($allLines, 'block_alerts')));
        }
        // 备货详情每张子工单单独成卡，节点只带自己的原因，避免在父卡重复展示。
        $alerts = array_column($blocks['block_alerts'], null, 'work_order_id');
        $node = function (int $id, array $path = []) use (&$node, $workOrders, $children, $operations, $units, $progress, $canOpenWorkOrder, $scope, $alerts): array {
            $wo = $workOrders[$id];
            $path[$id] = true;
            $childIds = array_values(array_filter($children[$id] ?? [], fn ($childId) => ! isset($path[$childId])));
            $ownBlocks = $this->blockSummary(isset($alerts[$id]) ? [$alerts[$id]] : []);

            return [
                'id' => $wo->id,
                'work_order_no' => $wo->work_order_no,
                'can_open_work_order' => $canOpenWorkOrder,
                'name' => $this->name($wo),
                'status_label' => $this->statusLabel($wo->status, $ownBlocks),
                'planned_text' => $this->qty((float) $wo->planned_qty).' '.($wo->unit_name ?: '台'),
                'operation_progress' => $progress[$id] ?? '',
                'units' => $units->get($id, []),
                'operations' => $operations->get($id, collect())->all(),
                'children' => array_map(fn ($childId) => $node($childId, $path), $childIds),
            ] + $ownBlocks + ($scope === 'stock' ? [
                'source_type' => $wo->source_type,
                ...WorkOrderQueryService::stockReasonFields($wo, reasonAsText: true),
                ...BomOptionDisplay::fromSnapshot($wo->bom_snapshot),
            ] : []);
        };

        if ($scope === 'stock') {
            $result = [['id' => null, 'name' => $this->name($roots->first()), 'work_orders' => [$node((int) $roots->first()->id)]] + $blocks];
            return ['id' => $id, 'order_no' => $orderNo, 'lines' => $result, 'can_open_work_order' => $canOpenWorkOrder,
                'stages' => $this->stages($operations->flatten(1)), 'shipment_steps' => []]
                + WorkOrderQueryService::stockReasonFields($roots->first(), reasonAsText: true) + $blocks;
        }

        $byLine = $roots->toBase()->groupBy(fn ($wo) => (int) $wo->sales_order_line_id);
        $lines = SalesOrderLine::query()->where('sales_order_id', $id)->whereIn('id', $byLine->keys())
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'product_name', 'sku_name', 'item_name']);
        $result = $lines->map(fn ($line) => [
            'id' => $line->id,
            'name' => $this->name($line),
            'work_orders' => $byLine[$line->id]->map(fn ($wo) => $node((int) $wo->id))->values()->all(),
        ])->all();

        // 历史工单可能只有订单 ID，仍保留其真实工单和生产进度。
        foreach ($byLine->except($lines->modelKeys()) as $lineId => $rows) {
            $result[] = [
                'id' => $lineId ?: null,
                'name' => '未关联商品行',
                'work_orders' => $rows->map(fn ($wo) => $node((int) $wo->id))->values()->all(),
            ];
        }

        $shipmentLines = $context['shipment_lines']->groupBy('shipment_id');
        // 重新生产确认可能先生成空草稿，发货卡片和旧版摘要都只展示已有有效明细的单据。
        $visibleShipments = $context['shipments']->filter(fn ($s) => $shipmentLines->get($s->id, collect())->isNotEmpty());
        $lineInfo = collect($allLines)->keyBy('id');
        $orderInfo = app(OrderBrief::class)->forSalesOrder((int) $order->id);
        $funding = OrderBrief::shipmentFunding($orderInfo);
        $shipments = $visibleShipments->map(fn ($shipment) => $this->shipmentDetail(
            $shipment, $shipmentLines->get($shipment->id, collect()), $lineInfo
        ) + ['order_info' => $funding])->values()->all();

        // 旧客户端仍只读最新一单的待发区摘要，保持原文案和销售单位。
        $shipSummary = $visibleShipments->first();
        $stagedItems = $shipSummary ? $shipmentLines->get($shipSummary->id, collect())
            ->whereIn('line_status', ['prepared', 'outbound_posted', 'shipped'])
            ->map(fn ($r) => ($r->product_name ?: $r->item_name).' '.$this->qty((float) $r->sales_qty).($r->unit_name_snapshot ?: '').($r->line_status === 'shipped' ? '（已发）' : '（待发区）'))
            ->values()->all() : [];

        return [
            'id' => $order->id,
            'order_no' => $orderNo,
            'can_open_work_order' => $canOpenWorkOrder,
            'order_info' => $orderInfo,
            'all_lines' => array_map(fn ($line) => $line + ['can_open_work_order' => $canOpenWorkOrder && ! empty($line['work_order_id'])],
                $allLines),
            'shipments' => $shipments,
            'stages' => $this->stages($operations->flatten(1)->concat(collect($shipments)->pluck('shipment_steps')->flatten(1))),
            'shipment_steps' => collect($shipments)->pluck('shipment_steps')->flatten(1)->all(),
            'shipment_summary' => $shipSummary ? [
                'order_info' => $funding,
                'shipment_id' => (int) $shipSummary->id,
                'shipment_no' => $shipSummary->shipment_no,
                'status' => $shipSummary->shipment_status,
                'staged_text' => $stagedItems !== [] ? implode('；', $stagedItems) : '尚无商品移入待发区',
            ] : null,
            'lines' => $result,
        ] + $blocks;
    }

    /** F3 订单全部商品行全景：自产（工序进度条 + 每台所在工序）、现货（待发区/已发状态）、外购（采购单与预计到货）、服务（不发货）。 */
    private function fullLineContext(array $orderIds, Collection $woRoots, ?Collection $preloadedUnits = null): array
    {
        // 列表用整页设备汇总，逐台编号和逐行工序条只在详情展示。
        $woIds = $preloadedUnits === null ? [] : $woRoots->where('status', '!=', 'cancelled')->pluck('id')->all();
        $purchaseLinks = DB::table('erp_sales_order_purchase_links as lk')
            ->join('erp_purchase_order_items as poi', 'poi.id', '=', 'lk.purchase_order_item_id')
            ->join('erp_purchase_orders as po', 'po.id', '=', 'lk.purchase_order_id')
            ->leftJoin('erp_suppliers as sup', 'sup.id', '=', 'po.supplier_id')
            ->whereIn('lk.sales_order_id', $orderIds)->where('lk.status', 'active')->where('po.purchase_status', '!=', 'cancelled')
            ->orderByDesc('po.id')->get(['lk.sales_order_id', 'poi.item_id', 'po.id', 'po.purchase_order_no', 'sup.supplier_name', 'po.expected_arrival_date'])
            ->groupBy(fn ($r) => $r->sales_order_id.':'.$r->item_id);
        $lines = SalesOrderLine::query()->whereIn('sales_order_id', $orderIds)->where('line_status', '!=', 'removed')
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'sales_order_id', 'item_id', 'sku_id', 'product_name', 'sku_name',
                'item_name', 'order_qty', 'cancelled_qty', 'unit_name_snapshot', 'line_type', 'line_status', 'electric', 'need_pump',
                'configuration_snapshot', 'item_match_snapshot', 'fulfillment_type', 'fulfillment_factor_snapshot']);
        $shipments = DB::table('erp_sales_shipments')->whereIn('sales_order_id', $orderIds)
            ->where('shipment_status', '!=', 'cancelled')->orderByDesc('id')
            ->get(['id', 'shipment_no', 'shipment_status', 'carrier_name_snapshot', 'tracking_no']);
        $shipmentLines = $this->shipmentLines($shipments);
        return [
            'lines' => $lines->groupBy('sales_order_id'),
            'wo_ops' => $woIds === [] ? collect() : MfgWorkOrderOperation::query()->whereIn('work_order_id', $woIds)->where('execution_context', 'production')
                ->orderBy('sequence')->orderBy('id')->get(['work_order_id', 'operation_id', 'operation_name', 'production_stage_id', 'stage_name', 'completed_qty',
                    'status', 'work_status'])->groupBy('work_order_id'),
            'units' => $preloadedUnits ?? collect(),
            'shipments' => $shipments,
            'shipment_lines' => $shipmentLines,
            'ship_lines' => $shipmentLines->groupBy('sales_order_line_id'),
            'purchases' => $purchaseLinks,
        ] + SalesOrderProgressQueryService::fulfillmentContext($lines, $shipmentLines);
    }

    /** 只读冻结路线与现场事实。不能调用会建拣配任务、补路线或刷新工序的发货用例。 */
    private function shipmentLines(Collection $shipments): Collection
    {
        if ($shipments->isEmpty()) return collect();
        $lines = DB::table('erp_sales_shipment_lines as sl')
            ->leftJoin('erp_sales_order_lines as ol', 'ol.id', '=', 'sl.sales_order_line_id')
            ->whereIn('sl.shipment_id', $shipments->pluck('id'))->whereNotIn('sl.line_status', ['cancelled', 'replaced'])
            ->orderBy('sl.id')->get(['sl.id', 'sl.shipment_id', 'sl.sales_order_line_id', 'sl.sales_order_fulfillment_id',
                'sl.line_status', 'sl.dispatched_at', 'sl.sales_qty', 'sl.base_qty', 'sl.packing_routing_snapshot', 'sl.quality_round',
                'ol.product_name', 'ol.sku_name', 'ol.item_name', 'ol.unit_name_snapshot'])->keyBy('id');
        if ($lines->isEmpty()) return collect();

        $contents = DB::table('erp_shipment_packing_contents as c')
            ->join('erp_sales_shipment_packages as p', fn ($j) => $j->on('p.id', '=', 'c.package_id')->on('p.shipment_id', '=', 'c.shipment_id'))
            ->whereIn('c.shipment_line_id', $lines->keys())->where('p.package_status', '!=', 'cancelled')
            ->orderBy('c.id')->get(['c.id', 'c.shipment_id', 'c.package_id', 'c.shipment_line_id', 'c.packaging_scheme_id',
                'c.routing_snapshot', 'c.base_qty', 'p.package_no', 'p.package_status', 'p.carrier_name', 'p.tracking_no'])
            ->filter(fn ($c) => $lines[$c->shipment_line_id]->shipment_id === $c->shipment_id)->keyBy('id');
        $ops = $this->contentOperations($contents, $lines);
        $byLine = $contents->groupBy('shipment_line_id');
        $policy = app(ShipmentPackingPolicy::class);
        $blockedPackages = [];
        foreach ($lines as $line) {
            $route = json_decode($line->packing_routing_snapshot ?? 'null', true);
            $line->segments = [];
            $remaining = (float) $line->base_qty;
            // 数量按内容分摊，不能按作业次数累计。同一发货行拆到多个包裹时，未装入的余量仍按原路线展示。
            foreach ($byLine->get($line->id, []) as $content) {
                $qty = min($remaining, (float) $content->base_qty);
                if ($qty <= 0) continue;
                $remaining = round($remaining - $qty, 8);
                $snapshot = json_decode($content->routing_snapshot ?? 'null', true) ?? $route;
                $segment = $this->shipmentSegment($line, $content, $qty, $snapshot, $ops[$content->id] ?? [], $policy);
                $line->segments[] = $segment;
                if (! in_array($segment['stage'], ['shipped', 'dispatch'], true)) {
                    $blockedPackages[$content->package_id] = true;
                }
            }
            if ($remaining > 0 || ! $line->segments) {
                $line->segments[] = $this->shipmentSegment($line, null, $remaining, $route, [], $policy);
            }
        }

        // 同一包裹必须整包发走。逐台完成数照记，尚有同包货品在作业时不能提前点亮发运。
        if ($blockedPackages) {
            foreach ($lines as $line) {
                foreach ($line->segments as $index => $part) {
                    if ($part['stage'] === 'dispatch' && $part['content'] && isset($blockedPackages[$part['content']->package_id])) {
                        $line->segments[$index]['stage'] = 'waiting_package';
                        $line->segments[$index]['label'] = '待同包作业完成';
                        $line->segments[$index]['current'] = null;
                        $line->segments[$index]['names'] = '';
                    }
                }
            }
        }

        return $lines;
    }

    /** 合包中的不同货品可以走不同路线，按工序点名的内容关联，逐台结果只认本轮。 */
    private function contentOperations(Collection $contents, Collection $lines): array
    {
        if ($contents->isEmpty()) return [];
        $ops = DB::table('erp_shipment_packing_operations')
            ->whereIn('package_id', $contents->pluck('package_id')->unique())->where('status', '!=', 'CANCELLED')
            ->orderBy('sequence')->orderBy('id')->get(['id', 'shipment_id', 'package_id', 'routing_operation_id',
                'shipment_operation_type_snapshot', 'status', 'packing_content_ids', 'owner_legacy_id', 'sequence', 'operation_id',
                'operation_name_snapshot', 'production_stage_id', 'stage_name_snapshot', 'stage_code_snapshot',
                'capabilities_snapshot', 'quality_mode_snapshot']);
        if ($ops->isEmpty()) return [];
        $ids = $ops->pluck('id');
        $sessions = DB::table('erp_shipment_packing_labor_sessions')->whereIn('operation_id', $ids)
            ->whereNull('ended_at')->orderBy('id')->get(['operation_id', 'employee_legacy_id']);
        $people = app(ErpUserProjectionService::class)->many($sessions->pluck('employee_legacy_id')->concat($ops->pluck('owner_legacy_id'))->all());
        $timers = $sessions->groupBy('operation_id')->map(fn ($rows) => $rows->map(fn ($r) =>
            $people[$r->employee_legacy_id]['display_name'] ?? null)->filter()->unique()->implode('、'));
        $results = DB::table('erp_shipment_serial_results')->whereIn('operation_id', $ids)
            ->get(['operation_id', 'shipment_line_id', 'round', 'status'])
            ->filter(fn ($r) => $lines->get($r->shipment_line_id)?->quality_round === $r->round)
            ->mapWithKeys(fn ($r) => [$r->operation_id.':'.$r->shipment_line_id => $r->status]);
        // 混装无 SN 的配件按内容登记完成，不能把同包另一台设备的待检套给已完成的配件。
        $completed = [];
        $logs = DB::table('erp_shipment_packing_logs')->whereIn('operation_id', $ids)
            ->where('action', 'complete_non_serial_contents')->get(['operation_id', 'payload']);
        foreach ($logs as $log) {
            foreach (json_decode($log->payload, true)['content_ids'] ?? [] as $id) $completed[$log->operation_id][$id] = true;
        }
        $byContent = [];
        foreach ($ops as $op) {
            $names = $timers->get($op->id) ?: ($people[$op->owner_legacy_id]['display_name'] ?? '');
            foreach (json_decode($op->packing_content_ids ?? '[]', true) ?: [] as $id) {
                $content = $contents->get($id);
                if (! $content || $op->shipment_id !== $content->shipment_id || $op->package_id !== $content->package_id) continue;
                $round = $results->get($op->id.':'.$content->shipment_line_id);
                $status = match (true) {
                    $round === 'completed', isset($completed[$op->id][$id]) => 'COMPLETED',
                    $round === 'wait_quality' => 'WAIT_QUALITY',
                    $round === 'waiting' && in_array($op->status, ['WAIT_QUALITY', 'COMPLETED'], true) => 'WAITING',
                    default => $op->status,
                };
                $key = $op->routing_operation_id ? 'route:'.$op->routing_operation_id : 'sequence:'.$op->sequence;
                $byContent[$id][$key] = [
                    'id' => $op->id, 'sequence' => $op->sequence, 'operation_id' => $op->operation_id,
                    'operation_name' => $op->operation_name_snapshot ?: $op->stage_name_snapshot,
                    'status' => $status, 'names' => $names, 'production_stage_id' => $op->production_stage_id,
                    'stage_name_snapshot' => $op->stage_name_snapshot, 'stage_code_snapshot' => $op->stage_code_snapshot,
                    'capabilities' => ShipmentOperationCapabilities::normalize(json_decode($op->capabilities_snapshot ?? 'null', true),
                        $op->shipment_operation_type_snapshot, $op->quality_mode_snapshot),
                ];
            }
        }

        return $byContent;
    }

    private function shipmentSegment(object $line, ?object $content, float $qty, ?array $route, array $ops, ShipmentPackingPolicy $policy): array
    {
        $shipped = $line->dispatched_at !== null || $line->line_status === 'shipped';
        $picked = $shipped || in_array($line->line_status, ['prepared', 'outbound_posted', 'repair'], true);
        // 合箱的配件只跟随主件共享的节点。旧快照无共享清单时以实作记录为准，不能叠加它的独立兜底路线。
        $nodes = $policy->shipmentNodes($route);
        if (!empty($route['mixed_accessory']) && (isset($route['shared_operations']) || $ops)) {
            $nodes = collect($route['shared_operations'] ?? []);
        } elseif ($content?->packaging_scheme_id) {
            $nodes = $nodes->filter(fn ($node) => ShipmentPackingPolicy::matchesScheme($node, (int) $content->packaging_scheme_id));
        }
        // 预计节点与实际作业按路线节点一一对应，不能按能力合并连续的同类作业。
        foreach ($nodes as $position => $node) {
            $sequence = (int) ($node['sequence'] ?? $position);
            $key = !empty($node['routing_operation_id']) ? 'route:'.$node['routing_operation_id'] : 'sequence:'.$sequence;
            $ops[$key] ??= ['status' => 'WAITING', 'capabilities' => ShipmentOperationCapabilities::snapshotAttributes($node)['capabilities_snapshot']];
            $ops[$key]['production_stage_id'] ??= $node['production_stage_id'] ?? $node['stage_id'] ?? null;
            $ops[$key]['stage_name_snapshot'] ??= $node['stage_name'] ?? null;
            $ops[$key]['operation_name'] ??= $node['operation_name'] ?? null;
            $ops[$key]['operation_id'] ??= $node['operation_id'] ?? null;
            $ops[$key]['sequence'] ??= $sequence;
        }
        $steps = [];
        $occurrences = [];
        foreach (collect($ops)->sortBy('sequence') as $op) {
            $stage = $this->stageFields($op, 'shipment');
            $name = $op['operation_name'] ?: $stage['stage_name'];
            // 不同包裹可走不同路线，公共工序按实际数量合计，同一路线重复的工序按出现次序分别累计。
            $identity = $stage['stage_key'].':'.$op['operation_id'].':'.$name.':'.implode(',', array_keys(array_filter($op['capabilities'])));
            $occurrences[$identity] = ($occurrences[$identity] ?? 0) + 1;
            $key = $identity.':'.$occurrences[$identity];
            $steps[$key] = $stage + [
                'key' => $key, 'sequence' => $op['sequence'], 'operation_id' => $op['operation_id'],
                'shipment_operation_id' => $op['id'] ?? null,
                'operation_name' => $name, 'capabilities' => $op['capabilities'], 'names' => $op['names'] ?? '',
                'status' => $shipped ? 'COMPLETED' : $op['status'],
            ];
        }
        $pending = collect($steps)->where('status', '!=', 'COMPLETED');
        // 首道包装前可能尚未创建后续作业，末端发运节点不能越过任一未完工的前序。
        $beforeDispatch = $pending->reject(fn ($row) => ShipmentOperationCapabilities::isDispatchStep($row['capabilities']));
        $op = $beforeDispatch->first(fn ($row) => in_array($row['status'], ['IN_PROGRESS', 'WAIT_QUALITY', 'READY'], true))
            ?? $beforeDispatch->first() ?? $pending->first();
        $stage = match (true) {
            $shipped => 'shipped',
            $line->line_status === 'repair' => 'repair',
            ! $picked => 'pick',
            $op && !ShipmentOperationCapabilities::isDispatchStep($op['capabilities']) => 'operation',
            ! $route && ! $ops => 'staged',
            default => 'dispatch',
        };
        $current = in_array($stage, ['operation', 'dispatch'], true) ? $op : null;
        $label = match ($stage) {
            'shipped' => '已发运',
            'repair' => '发货返修中',
            'pick' => $line->line_status === 'draft' ? '待确认' : '待拣配',
            'staged' => '已在待发区',
            default => $current ? $this->stepLabel($current['operation_name'], $current['status']) : '待发运',
        };
        return compact('qty', 'picked', 'shipped', 'steps', 'stage', 'label', 'content', 'current') + [
            'names' => $current['names'] ?? '',
        ];
    }

    private function stepLabel(string $name, string $status): string
    {
        return match ($status) {
            'WAIT_QUALITY' => '待'.$name.'质检',
            'IN_PROGRESS' => $name.'中',
            'COMPLETED' => $name.'完成',
            default => '待'.$name,
        };
    }

    /** 多行以返修、正在作业、待办、已就绪的顺序提示。整单只有全部就绪才标待发运。 */
    private function currentShipmentLabel(Collection $segments): ?string
    {
        return $segments->where('shipped', false)->sortBy(fn ($part) => match (true) {
            $part['stage'] === 'repair' => 0,
            ($part['current']['status'] ?? null) === 'WAIT_QUALITY' => 1,
            ($part['current']['status'] ?? null) === 'IN_PROGRESS' => 2,
            $part['stage'] === 'pick' => 3,
            $part['stage'] === 'operation' => 4,
            $part['stage'] === 'waiting_package' => 5,
            $part['stage'] === 'staged' => 6,
            default => 7,
        })->first()['label'] ?? null;
    }

    private function shipmentDetail(object $shipment, Collection $lines, Collection $lineInfo): array
    {
        $items = [];
        foreach ($lines as $line) {
            $info = $lineInfo->get($line->sales_order_line_id);
            foreach ($line->segments as $part) {
                $content = $part['content'];
                $salesQty = (float) $line->base_qty > 0 ? (float) $line->sales_qty * $part['qty'] / (float) $line->base_qty : (float) $line->sales_qty;
                $items[] = [
                    'key' => $line->id.'-'.($content->id ?? 0),
                    'shipment_line_id' => (int) $line->id,
                    'name' => $info['name'] ?? $this->name($line),
                    'spec' => $info['spec'] ?? $line->sku_name ?? '',
                    'qty_text' => $this->qty($salesQty, 8).' '.($line->unit_name_snapshot ?: '件'),
                    'package_no' => $content->package_no ?? null,
                    'state_label' => $part['label'].($part['names'] !== '' ? ' · '.$part['names'] : ''),
                    'state_cls' => match ($part['stage']) {
                        'shipped', 'dispatch', 'staged' => 'grn', 'repair' => 'red', default => 'amb',
                    },
                ];
            }
        }

        $segments = $lines->flatMap(fn ($line) => $line->segments);
        $total = round($segments->sum('qty'), 8);
        $shipped = round($segments->where('shipped', true)->sum('qty'), 8);
        $groups = [];
        $priority = ['WAIT_QUALITY' => 4, 'IN_PROGRESS' => 3, 'READY' => 2, 'WAITING' => 1];
        foreach ($segments as $part) {
            foreach ($part['steps'] as $key => $step) {
                $groups[$key] ??= $step + ['name' => $step['operation_name'], 'shipment_id' => (int) $shipment->id,
                    'total' => 0, 'done' => 0, 'active' => false, 'shipment_operation_ids' => []];
                if ($step['shipment_operation_id']) $groups[$key]['shipment_operation_ids'][$step['shipment_operation_id']] = true;
                $groups[$key]['total'] += $part['qty'];
                if ($step['status'] === 'COMPLETED') $groups[$key]['done'] += $part['qty'];
                if (($part['current']['key'] ?? null) === $key) {
                    if (!$groups[$key]['active'] || ($priority[$step['status']] ?? 0) > ($priority[$groups[$key]['status']] ?? 0)) {
                        $groups[$key]['status'] = $step['status'];
                    }
                    $groups[$key]['active'] = true;
                }
            }
        }
        $route = collect($groups)->sortBy('sequence')->map(function ($step) {
            $step['total'] = round($step['total'], 8);
            $step['done'] = round($step['done'], 8);
            if ($step['done'] >= $step['total']) $step['status'] = 'COMPLETED';
            elseif (!$step['active']) $step['status'] = 'WAITING';
            $step['status_label'] = $this->stepLabel($step['name'], $step['status']);
            $step['shipment_operation_ids'] = array_keys($step['shipment_operation_ids']);
            unset($step['names'], $step['shipment_operation_id']);
            return $step;
        })->values();
        // 拣配和实际发运仍为兼容进度边界。真实发运工序直接用工序名，不再额外叠一格。
        $pick = ['name' => '拣配', 'total' => $total, 'done' => round($segments->where('picked', true)->sum('qty'), 8),
            'active' => $lines->contains('line_status', 'pending_outbound')];
        $steps = [$pick, ...$route->map(fn ($step) => array_intersect_key($step, array_flip(['name', 'total', 'done', 'active', 'stage_key'])))->all()];
        $withoutDispatch = $segments->reject(fn ($part) => collect($part['steps'])->contains('capabilities.is_dispatch_step', true));
        if ($withoutDispatch->isNotEmpty()) {
            $steps[] = ['name' => '发运', 'total' => round($withoutDispatch->sum('qty'), 8),
                'done' => round($withoutDispatch->where('shipped', true)->sum('qty'), 8), 'active' => $withoutDispatch->contains('stage', 'dispatch')];
        }
        $label = match (true) {
            $total > 0 && $shipped >= $total => '已发运',
            $shipped > 0 => '部分已发',
            default => $this->currentShipmentLabel($segments) ?? match ($shipment->shipment_status) {
                'shipped', 'completed' => '已发运', 'partially_shipped' => '部分已发', 'draft' => '待确认', default => '待拣配',
            },
        };
        // 分批发运或补录单号时更新的是包裹，发货单头可能仍保留最初的物流信息。
        $packages = $segments->pluck('content')->filter()->unique('package_id');
        return [
            'shipment_id' => (int) $shipment->id, 'shipment_no' => $shipment->shipment_no,
            'status' => $shipment->shipment_status, 'status_label' => $label,
            'carrier_name' => $packages->pluck('carrier_name')->filter()->uniqueStrict()->implode('、') ?: $shipment->carrier_name_snapshot,
            'tracking_no' => $packages->pluck('tracking_no')->filter()->uniqueStrict()->implode('、') ?: $shipment->tracking_no,
            'steps' => $steps, 'items' => $items,
            'stages' => $this->stages($route),
            'shipment_steps' => $route->sortBy([['stage_sort', 'asc'], ['stage_id', 'asc'], ['sequence', 'asc']])->values()->all(),
            'status_tone' => $segments->contains('stage', 'repair') ? 'red'
                : ($segments->whereNotIn('stage', ['shipped', 'dispatch', 'staged'])->isEmpty() ? 'gray' : 'amber'),
        ];
    }

    /** 商品与履约分项共用同一口径，只在真实移入待发区的数量上细分发货工序。 */
    private function shipmentState(Collection $lines, float $qty, float $shipped, float $staged): ?string
    {
        if ($qty > 0 && $shipped + 0.00000001 >= $qty) return '已发货';
        if ($lines->contains('line_status', 'repair')) return '发货返修中';
        if ($staged <= 0) return $shipped > 0 ? '部分已发货' : null;

        $current = $this->currentShipmentLabel($lines->flatMap(fn ($line) => $line->segments)
            ->filter(fn ($part) => $part['picked'] && ! $part['shipped']));
        $covered = $shipped + $staged + 0.00000001 >= $qty;
        if (! $current || $current === '已在待发区') {
            if ($covered) return $shipped > 0 ? '剩余已在待发区' : '已在待发区';
            return $shipped > 0 ? '部分已发货' : '部分在待发区';
        }
        if ($shipped > 0) return '部分已发货 · '.$current;

        return $covered ? $current : '部分'.$current;
    }

    private function orderFullLines(SalesOrder $order, Collection $woRoots, array $context, array $alertsByRoot): array
    {
        $orderId = (int) $order->id;
        $wosByLine = $woRoots->where('status', '!=', 'cancelled')->groupBy('sales_order_line_id');
        $canConfirm = $order->order_status === 'confirmed' && ! $order->short_closed_at && ! $order->isLegacyHistory();
        $awaitingConfirmation = in_array($order->production_confirm_status, ['pending', 'blocked'], true);
        return $context['lines']->get($orderId, collect())->map(function (SalesOrderLine $line) use ($context, $wosByLine, $orderId, $canConfirm, $awaitingConfirmation, $alertsByRoot): array {
            $name = $this->name($line);
            $effective = SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty);
            $cancelled = $effective <= 0.00000001 || $line->line_status === 'cancelled';
            $unit = $line->unit_name_snapshot ?: '件';
            $qtyText = $this->qty($effective).' '.$unit;
            if ((float) $line->cancelled_qty > 0) $qtyText .= '（已取消 '.$this->qty((float) $line->cancelled_qty).'）';
            $config = BomOptionDisplay::forLine($line);
            $parts = array_column($config['bom_option_items'], 'text')
                ?: array_filter([$line->electric, $line->need_pump ? '需控原水泵' : null]);
            if ($line->sku_name && $line->sku_name !== $name && $line->sku_name !== $config['config_summary']) {
                array_unshift($parts, $line->sku_name);
            }
            $fulfillments = $context['fulfillments']->get($line->id, collect());
            $confirmedQty = round($fulfillments->sum('confirmed_qty'), 8);
            $base = ['id' => (int) $line->id, 'name' => $name, 'unit_name' => $unit, 'confirmed_qty' => $confirmedQty,
                'spec' => trim(implode(' · ', array_unique($parts))),
                'qty_text' => $qtyText, 'effective_qty' => $effective, 'cancelled_qty' => (float) $line->cancelled_qty] + $config;
            if (! SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type)) {
                return $base + ['unconfirmed_qty' => 0.0, 'src_label' => '服务', 'state_label' => $cancelled ? '已取消' : '不发货', 'state_cls' => 'muted',
                    'work_order_id' => null, 'work_order_no' => null, 'steps' => [], 'units' => [], 'fulfillment_parts' => [],
                    'note' => $cancelled ? '该行需求已取消' : '虚拟服务项目，发货后由售后/实施安排'] + $this->blockSummary([]);
            }
            $lineWos = $wosByLine->get($line->id, collect());
            $firstWo = $lineWos->first();
            $ships = $context['ship_lines']->get($line->id, collect());
            $shippedRows = $ships->filter(fn ($row) => $row->dispatched_at !== null || $row->line_status === 'shipped');
            $stagedRows = $ships->filter(fn ($row) => $row->dispatched_at === null && in_array($row->line_status, ['prepared', 'outbound_posted'], true));
            $lineShipped = (float) $shippedRows->sum('sales_qty');
            $alerts = [];
            if ($alertsByRoot && $canConfirm && ! $cancelled && $lineShipped + 0.00000001 < $effective
                && ! in_array($line->fulfillment_type, ['service', 'no_delivery'], true)) {
                // 换品或重新确认后旧工单仍可追溯，但旧物料、已被替代的履约不能阻断当前行。
                $confirmedIds = $fulfillments->where('demand_status', 'confirmed')->pluck('id');
                foreach ($lineWos as $wo) {
                    if (empty($alertsByRoot[$wo->id])
                        || ($line->item_id && (int) $line->item_id !== (int) $wo->item_id)
                        || ($line->sku_id && $wo->sku_id && (int) $line->sku_id !== (int) $wo->sku_id)
                        || ($wo->sales_fulfillment_id && ! $confirmedIds->contains($wo->sales_fulfillment_id))) continue;
                    array_push($alerts, ...$alertsByRoot[$wo->id]);
                }
            }
            $blocks = $this->blockSummary($alerts);
            // 只认真实履约的销售数量。纯外购待到货及历史工单的展示兜底均不能虚增生产确认数量。
            $purchaseLine = $context['purchase_lines']->has($line->id);
            $unconfirmedQty = $cancelled ? 0.0 : max(0.0, round($effective - $confirmedQty, 8));
            if (! $canConfirm || $unconfirmedQty <= 0.00000001
                || ($fulfillments->isEmpty() && ($purchaseLine || ($firstWo && ! $awaitingConfirmation)))) {
                $unconfirmedQty = 0.0;
            }
            $purchases = $context['purchases']->get($orderId.':'.$line->item_id, collect())->unique('id')->values()
                ->map(fn ($p) => ['id' => (int) $p->id, 'purchase_order_no' => $p->purchase_order_no,
                    'supplier_name' => $p->supplier_name, 'expected_arrival_date' => $p->expected_arrival_date])->all();
            $productionState = $firstWo ? (WorkOrderQueryService::STATUS_LABELS[$firstWo->status] ?? '生产中') : '待排产';
            if ($lineWos->isNotEmpty() && $lineWos->every(fn ($wo) => in_array($wo->status, ['completed', 'closed'], true))) $productionState = '生产已完成';
            if ($blocks['block_type']) $productionState = $blocks['has_blocked'] ? '生产受阻' : '已暂停';
            $types = $fulfillments->groupBy('fulfillment_type');
            if ($types->isEmpty() && $unconfirmedQty === 0.0) $types->put($firstWo ? 'production' : ($purchaseLine ? 'purchase' : 'inventory'), collect());
            $parts = [];
            foreach (['production' => '自产', 'inventory' => '现货', 'purchase' => '外购'] as $type => $label) {
                if (! $types->has($type)) continue;
                $rows = $types->get($type);
                $qty = $rows->isEmpty() ? $effective : round($rows->sum('confirmed_qty'), 8);
                $partShips = $types->count() === 1 ? $ships : $ships->whereIn('sales_order_fulfillment_id', $rows->pluck('id'));
                $shipped = (float) $partShips->filter(fn ($row) => $row->dispatched_at !== null || $row->line_status === 'shipped')->sum('sales_qty');
                $staged = (float) $partShips->filter(fn ($row) => $row->dispatched_at === null && in_array($row->line_status, ['prepared', 'outbound_posted'], true))->sum('sales_qty');
                $pending = (float) $partShips->where('line_status', 'pending_outbound')->sum('sales_qty');
                $shipmentState = $this->shipmentState($partShips, $qty, $shipped, $staged);
                $state = match (true) {
                    $cancelled => '已取消',
                    $shipmentState !== null => $shipmentState,
                    $pending > 0 => $type === 'purchase' ? '已到货待拣配' : '待仓管拣配',
                    $type === 'production' => $productionState,
                    $type === 'purchase' => ! empty($purchases[0]['expected_arrival_date']) ? '待到货 '.substr((string) $purchases[0]['expected_arrival_date'], 5, 5) : '待采购到货',
                    default => '待备现货',
                };
                $parts[] = ['fulfillment_type' => $type, 'src_label' => $label, 'sales_qty' => $qty,
                    'qty_text' => $this->qty($qty, 8).' '.$unit, 'state_label' => $state,
                    'shipped_qty' => $shipped, 'staged_qty' => $staged, 'pending_pick_qty' => $pending,
                    'purchase_orders' => $type === 'purchase' ? $purchases : []];
            }
            $staged = (float) $stagedRows->sum('sales_qty');
            $shipmentState = $this->shipmentState($ships, $effective, $lineShipped, $staged);
            $showProductionBlock = $blocks['block_type'] && $shipmentState === null && ! $ships->contains('line_status', 'pending_outbound');
            $state = match (true) {
                $cancelled => '已取消',
                $shipmentState !== null => $shipmentState,
                $showProductionBlock => $productionState,
                count($parts) === 1 => $parts[0]['state_label'],
                default => '履约中',
            };
            if ($unconfirmedQty > 0.00000001) {
                $parts[] = [
                    'fulfillment_type' => 'unconfirmed', 'src_label' => '待确认', 'sales_qty' => $unconfirmedQty,
                    'qty_text' => $this->qty($unconfirmedQty, 8).' '.$unit, 'state_label' => '待生产确认',
                    'shipped_qty' => 0.0, 'staged_qty' => 0.0, 'pending_pick_qty' => 0.0, 'purchase_orders' => [],
                ];
                // 加量尚未确认时，同时保留原批次的发货工序和本次待确认量。
                $state = match (true) {
                    $showProductionBlock => $productionState,
                    $shipmentState !== null && ($staged > 0 || $ships->contains('line_status', 'repair')) => $shipmentState,
                    $fulfillments->isEmpty() => '待生产确认',
                    $lineShipped > 0 => '部分已发',
                    $staged > 0 => '部分待发',
                    $firstWo && $types->count() === 1 && $types->has('production') && $firstWo->status !== 'planned' => '部分下达',
                    default => '部分确认',
                };
                if ($state !== '待生产确认') $state .= ' · 待确认 '.$this->qty($unconfirmedQty, 8);
            }
            $steps = [];
            foreach ($lineWos->flatMap(fn ($wo) => $context['wo_ops']->get($wo->id, collect()))
                ->groupBy(fn ($op) => ($op->production_stage_id ?: $op->stage_name).':'.($op->operation_id ?: $op->operation_name)) as $sameOps) {
                $steps[] = $this->stageFields($sameOps->first(), 'production') + [
                    'name' => $sameOps->first()->operation_name, 'operation_name' => $sameOps->first()->operation_name, 'done' => (float) $sameOps->sum('completed_qty'),
                    'active' => $sameOps->contains(fn ($op) => $op->status === 'in_progress' || $op->work_status === 'in_progress'),
                    'total' => (float) $lineWos->whereIn('id', $sameOps->pluck('work_order_id'))->sum('planned_qty')];
            }
            $unitRows = [];
            foreach ($lineWos as $wo) foreach ($context['units']->get($wo->id, []) as $u) {
                $unitRows[] = ['serial_no' => $u['serial_no'],
                    'where_text' => trim(($u['operation_name'] ? $u['operation_name'].' · ' : '').($u['worker_names'] ?: $u['status_label']), ' ·')];
            }
            $note = collect($parts)->map(fn ($part) => $part['src_label'].' '.$part['qty_text'].'：'.$part['state_label']
                .($part['purchase_orders'] ? '（采购单 '.implode('、', array_column($part['purchase_orders'], 'purchase_order_no')).'）' : ''))->implode('；');
            return $base + $blocks + ['unconfirmed_qty' => $unconfirmedQty, 'src_label' => implode('+', array_column($parts, 'src_label')), 'state_label' => $state,
                'state_cls' => match (true) {
                    $cancelled => 'muted',
                    $showProductionBlock && $blocks['has_blocked'] => 'red',
                    in_array($state, ['已发货', '待发运', '已在待发区', '剩余已在待发区'], true) => 'grn',
                    default => 'amb',
                },
                'fulfillment_parts' => $parts, 'purchase_orders' => $types->has('purchase') ? $purchases : [],
                'work_order_id' => $firstWo ? (int) $firstWo->id : null, 'work_order_no' => $firstWo?->work_order_no,
                'steps' => $steps, 'units' => $unitRows, 'note' => $note];
        })->values()->all();
    }

    /**
     * 按台进度：每台设备当前在哪道、状态、谁在计时。计时人员按计时记录里勾选的设备编号对应，
     * 不按工序推断，避免协同人只做其中几台时把所有台都显示成他在做。
     */
    private function units(Collection $orders): Collection
    {
        $units = MfgWorkOrderUnit::query()->whereIn('work_order_id', $orders->keys())->where('status', '!=', 'cancelled')
            ->orderBy('unit_no')->orderBy('id')->get(['id', 'work_order_id', 'unit_no', 'serial_no', 'status', 'current_operation_id', 'started_at']);
        if ($units->isEmpty()) return collect();
        $opNames = MfgWorkOrderOperation::query()->whereKey($units->pluck('current_operation_id')->filter()->unique()->values()->all())
            ->pluck('operation_name', 'id');
        $workers = [];
        foreach (MfgLaborSession::query()->whereIn('work_order_id', $orders->keys())->where('status', 'active')->get(['unit_ids', 'employee_name']) as $session) {
            foreach ($session->unit_ids ?: [] as $unitId) $workers[(int) $unitId][] = $session->employee_name;
        }

        return $units->groupBy('work_order_id')->map(fn ($rows) => $rows->map(function ($u) use ($opNames, $workers) {
            $names = array_values(array_unique(array_filter($workers[$u->id] ?? [])));
            $atOperation = in_array($u->status, TaskService::SELECTABLE, true);
            $status = match (true) {
                $names !== [] => '计时中',
                $u->status === 'waiting' && $u->started_at !== null => '等待本道加工',
                default => WorkOrderQueryService::UNIT_LABELS[$u->status] ?? $u->status,
            };

            return [
                'id' => $u->id,
                'serial_no' => $u->serial_no ?: '第 '.$u->unit_no.' 台',
                'operation_name' => $atOperation ? ($opNames[$u->current_operation_id] ?? '') : '',
                'status_label' => $status,
                'worker_names' => implode('、', $names),
            ];
        })->values()->all());
    }

    /** 工序完成情况，如「下料 3/3 → 焊接 2/3」。 */
    private function operationProgress(Collection $orders): array
    {
        return MfgWorkOrderOperation::query()->whereIn('work_order_id', $orders->keys())->where('execution_context', 'production')
            ->orderBy('sequence')->orderBy('id')->get(['work_order_id', 'operation_name', 'completed_qty'])
            ->groupBy('work_order_id')
            ->map(fn ($rows, $orderId) => $rows->map(fn ($op) => $op->operation_name.' '.$this->qty((float) $op->completed_qty)
                .'/'.$this->qty((float) $orders[$orderId]->planned_qty))->implode(' → '))
            ->all();
    }

    private function qty(float $value, int $precision = 4): string
    {
        return rtrim(rtrim(number_format($value, $precision, '.', ''), '0'), '.') ?: '0';
    }

    private function productionOrders()
    {
        // 随单补开的子工单可能仅复制了订单号码，正式归属从工单关系表读取。
        return MfgWorkOrder::query()->where('source_type', 'sales_order');
    }

    /** 同页多棵工单树共用一次递归查询。子单可能没有订单号，始终沿用根单的归属，禁止串到另一销售单。 */
    private function workOrderTree(Collection $roots, bool $stock, bool $withBom = false): array
    {
        $roots = $roots->keyBy('id');
        $ids = $roots->keys()->all();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        // UNION DISTINCT 使历史异常环路收敛。备货工单只收无销售归属的子单。
        $tree = DB::select("WITH RECURSIVE tree AS (
            SELECT id, IF(?, id, sales_order_id) AS group_id FROM erp_mfg_work_orders WHERE id IN ($marks)
            UNION DISTINCT
            SELECT c.id, t.group_id FROM tree t
                JOIN erp_mfg_work_order_links l ON l.parent_work_order_id = t.id
                JOIN erp_mfg_work_orders c ON c.id = l.child_work_order_id
                WHERE c.sales_order_id IS NULL OR (? = 0 AND c.sales_order_id = t.group_id)
            )
            SELECT t.id, t.group_id, l.parent_work_order_id, l.qty FROM tree t
                LEFT JOIN erp_mfg_work_order_links l ON l.child_work_order_id = t.id
            ORDER BY l.id", [(int) $stock, ...$ids, (int) $stock]);
        $groups = collect($tree)->pluck('group_id', 'id')->all();
        $childIds = array_keys(array_diff_key($groups, $roots->all()));
        $orders = $roots->toBase();
        if ($childIds) {
            $orders = $orders->union(MfgWorkOrder::query()->whereKey($childIds)
                ->get($withBom ? self::STOCK_WORK_ORDER_FIELDS : self::WORK_ORDER_FIELDS)->keyBy('id'));
        }
        $children = [];
        $activeChildren = [];
        foreach ($tree as $row) {
            if (! $roots->has($row->id) && $orders->has($row->id)) {
                $children[$row->parent_work_order_id][] = (int) $row->id;
                // 取消、改量后仍保留历史关联；零份额或已转为备货的子单不得再阻断原需求。
                if ((float) $row->qty > 0 && $orders[$row->id]->source_type !== 'stock') {
                    $activeChildren[$row->parent_work_order_id][] = (int) $row->id;
                }
            }
        }

        return [$orders, $children, $groups, $this->alertsByRoot($roots, $orders, $activeChildren, $stock)];
    }

    /** 子单可能没有销售行 ID，必须沿整页预取的有效父子关系归到主单，不能按商品名称合并。 */
    private function alertsByRoot(Collection $roots, Collection $orders, array $children, bool $stock): array
    {
        $blocks = [];
        foreach ($orders as $wo) {
            $block = SalesOrderProgressQueryService::productionBlock($wo);
            if ($block) {
                $blocks[$wo->id] = [
                    'work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no,
                    'name' => $this->name($wo), 'is_sub' => ! $roots->has($wo->id),
                    'type' => $block['type'], 'reason' => $block['reason'],
                    'title' => $block['type'] === 'blocked' ? '资料不全，工单停在计划' : '工单已暂停',
                ];
            }
        }
        if (! $blocks) return [];

        // 已生成设备但全部已处置或作废的销售工单仅供追溯。计划单还没有设备，不能被误排除。
        $historical = $stock ? [] : DB::table('erp_mfg_work_order_units as u')
            ->leftJoin('erp_cancellation_production_dispositions as d', 'd.work_order_unit_id', '=', 'u.id')
            ->whereIn('u.work_order_id', $orders->keys())->groupBy('u.work_order_id')
            ->havingRaw("SUM(u.status NOT IN ('scrapped', 'cancelled') AND d.work_order_unit_id IS NULL) = 0")
            ->pluck('u.work_order_id')->flip()->all();
        $result = [];
        foreach ($roots as $root) {
            $pending = [(int) $root->id];
            $seen = [];
            while ($pending) {
                $id = array_pop($pending);
                if (isset($seen[$id]) || isset($historical[$id])
                    || in_array($orders[$id]->status, ['cancelled', 'closed', 'completed'], true)) continue;
                $seen[$id] = true;
                if (isset($blocks[$id])) $result[$root->id][] = $blocks[$id];
                foreach ($children[$id] ?? [] as $childId) $pending[] = $childId;
            }
        }
        return $result;
    }

    private function blockSummary(array $alerts): array
    {
        // 混合生产时先报受阻，再报暂停，同类优先展示主单。每条原因仍按工单保留原文。
        if (count($alerts) > 1) {
            $alerts = collect($alerts)->sortBy(fn ($alert) => [
                $alert['type'] === 'paused', $alert['is_sub'], $alert['work_order_id'],
            ])->values()->all();
        }
        $primary = $alerts[0] ?? null;
        return [
            'block_type' => $primary['type'] ?? null, 'block_title' => $primary['title'] ?? null,
            'block_reason' => $primary['reason'] ?? null, 'block_alerts' => $alerts,
            'has_blocked' => ($primary['type'] ?? null) === 'blocked',
        ];
    }

    private function statusLabel(string $status, array $blocks, string $fallback = '待处理'): string
    {
        return match (true) {
            $status === 'in_progress' => WorkOrderQueryService::STATUS_LABELS[$status],
            $blocks['has_blocked'] => '生产受阻',
            $blocks['block_type'] === 'paused' => '已暂停',
            default => WorkOrderQueryService::STATUS_LABELS[$status] ?? $fallback,
        };
    }

    private function operations(Collection $orders, ?int $executorId, bool $salesOrderCancelled): Collection
    {
        $ops = MfgWorkOrderOperation::query()->whereIn('work_order_id', $orders->keys())
            ->where('execution_context', 'production')->orderBy('sequence')->orderBy('id')
            ->get(['id', 'work_order_id', 'operation_id', 'operation_name', 'status', 'work_status', 'completed_qty', 'production_stage_id', 'stage_name']);
        $ids = $ops->modelKeys();
        $participants = MfgTaskParticipant::query()->whereIn('work_order_operation_id', $ids)->where('is_active', true)->orderBy('id')
            ->get(['work_order_operation_id', 'lane', 'role', 'employee_legacy_id', 'employee_name'])->groupBy('work_order_operation_id');
        $timing = MfgLaborSession::query()->whereIn('work_order_operation_id', $ids)->where('status', 'active')->orderBy('id')
            ->get(['work_order_operation_id', 'lane', 'employee_legacy_id', 'employee_name'])->groupBy('work_order_operation_id');
        $units = $this->operationUnits($ids);
        $materials = $this->materials($ids);
        $workers = $executorId === null ? collect() : ProductionOperationWorker::query()
            ->whereIn('operation_id', $ops->pluck('operation_id')->filter()->unique())
            ->get(['operation_id', 'employee_legacy_id'])->groupBy('operation_id');
        $repairing = $executorId === null ? collect() : DB::table('erp_shipment_reworks')->where('status', 'in_progress')
            ->whereIn('work_order_id', $orders->where('status', 'completed')->keys())->distinct()->pluck('work_order_id')->flip();

        return $ops->groupBy('work_order_id')->map(function ($rows, $orderId) use ($orders, $participants, $timing, $units, $materials, $workers, $repairing, $executorId, $salesOrderCancelled) {
            $wo = $orders[$orderId];
            $runnable = $executorId !== null
                && (in_array($wo->status, ['released', 'in_progress'], true) || $repairing->has($orderId))
                && ! ($salesOrderCancelled && $wo->source_type === 'sales_order' && ! $wo->started_at);

            return $rows->flatMap(function ($op) use ($wo, $participants, $timing, $units, $materials, $workers, $runnable, $executorId) {
                $rows = [];
                foreach ($wo->rework_of_work_order_id ? ['rework'] : TaskService::LANES as $lane) {
                    $people = $participants->get($op->id, collect())->where('lane', $lane);
                    $sessions = $timing->get($op->id, collect())->where('lane', $lane);
                    $here = $units->get($op->id, collect())->whereIn('status', TaskService::laneStatuses($lane));
                    if ($lane === 'rework' && ! $wo->rework_of_work_order_id && $here->isEmpty() && $sessions->isEmpty()) continue;

                    $done = $op->status === 'done' || $op->work_status === 'done';
                    $current = ! $done && ($here->isNotEmpty() || $sessions->isNotEmpty());
                    $ready = (int) $here->sum('ready') > 0;
                    $owner = $people->firstWhere('role', 'owner');
                    $eligible = $people->whereIn('role', ['owner', 'collaborator'])->contains('employee_legacy_id', $executorId)
                        || (! $owner && (! $workers->has($op->operation_id) || $workers[$op->operation_id]->contains('employee_legacy_id', $executorId)));
                    $status = match (true) {
                        $done => '已完成',
                        $current && $wo->status === 'paused' => '已暂停',
                        $sessions->isNotEmpty() => '加工中',
                        $current && ! $ready => '待处理',
                        $current && $owner !== null => '已接单',
                        $current => '待接单',
                        $lane === 'normal' && ($op->status === 'in_progress' || (float) $op->completed_qty > 0) => '等待前道交接',
                        default => '未到工序',
                    };
                    $rows[] = $this->stageFields($op, 'production') + [
                        'id' => $op->id, 'operation_name' => $op->operation_name,
                        'name' => TaskService::laneTitle($op->operation_name, $lane),
                        'status_label' => $status,
                        'is_current' => $current,
                        'owner_name' => $owner?->employee_name,
                        'timing_names' => $sessions->unique('employee_legacy_id')->pluck('employee_name')->filter()->values()->all(),
                        'can_open' => $runnable && $current && $eligible && $ready,
                        'lane' => $lane,
                        'materials' => $lane === 'normal' ? $materials->get($op->id, []) : [],
                    ];
                }

                return $rows;
            })->values();
        });
    }

    private function operationUnits(array $operationIds): Collection
    {
        return DB::table('erp_mfg_work_order_units as u')->whereIn('u.current_operation_id', $operationIds)
            ->join('erp_mfg_work_order_operations as o', function ($join) {
                $join->on('o.id', '=', 'u.current_operation_id')->on('o.work_order_id', '=', 'u.work_order_id');
            })
            ->whereIn('u.status', TaskService::SELECTABLE)->groupBy('u.current_operation_id', 'u.status')
            // 与报工入口一致，整单或逐台变更待处置、待报废审核的编号不能办理工序。
            ->selectRaw("u.current_operation_id, u.status, SUM(CASE WHEN NOT EXISTS (
                SELECT 1 FROM erp_cancellation_production_dispositions d
                WHERE d.work_order_id = u.work_order_id AND d.resolved_at IS NULL
                    AND (d.work_order_unit_id IS NULL OR d.work_order_unit_id = u.id)
            ) AND NOT EXISTS (
                SELECT 1 FROM erp_mfg_unit_reports r WHERE r.unit_id = u.id AND r.review_status = 'pending'
            ) THEN 1 ELSE 0 END) AS ready")
            ->get()->groupBy('current_operation_id');
    }

    private function materials(array $operationIds): Collection
    {
        $materials = MfgWorkOrderMaterial::query()->whereIn('work_order_operation_id', $operationIds)
            ->where('required_qty', '>', 0)->where('participates_in_kitting', true)
            ->where(fn ($q) => $q->whereNull('supply_mode')->orWhereNotIn('supply_mode', MaterialDeliveryService::NOT_DELIVERED))
            ->where(fn ($q) => $q->whereNull('cutting_mode')->orWhereNotIn('cutting_mode', ['length', 'sheet']))
            ->orderBy('id')->get(['id', 'work_order_operation_id', 'component_item_id', 'component_item_name',
                'component_item_code', 'unit_name', 'required_qty', 'issued_qty']);
        $items = Item::query()->whereKey($materials->pluck('component_item_id')->unique()->all())
            ->get(['id', 'item_type', 'manufacturing_strategy', 'management_scope', 'is_stock_item', 'is_purchase_item', 'is_production_item'])->keyBy('id');
        $materials = $materials->filter(fn ($m) => ($item = $items->get($m->component_item_id)) && WorkOrderService::isChildOrderItem($item));
        if ($materials->isEmpty()) return collect();

        // 领料行汇总已包含实际直交和核准退料。已发出但车间还没签收的配送需另扣除。
        $unsigned = $this->unsignedMaterials($materials->pluck('work_order_operation_id')->unique()->all());

        return $materials->groupBy('work_order_operation_id')->map(fn ($rows) => $rows->map(fn ($m) => [
                'name' => $m->component_item_name ?: $m->component_item_code,
                'received_qty' => max(0, round((float) $m->issued_qty - ($unsigned[$m->id] ?? 0), 4)),
                'required_qty' => (float) $m->required_qty,
                'unit_name' => $m->unit_name,
            ])->values()->all());
    }

    private function unsignedMaterials(array $operationIds): array
    {
        $deliveries = MfgMaterialDelivery::query()->whereIn('work_order_operation_id', $operationIds)->whereNotNull('material_issue_id')
            ->where(fn ($q) => $q->whereIn('status', ['dispatched', 'rejected'])
                ->orWhere(fn ($r) => $r->where('status', 'recalled')
                    ->whereIn('material_return_id', MfgMaterialReturn::query()->where('status', 'pending')->select('id'))))
            ->get(['material_issue_id', 'lines']);
        if ($deliveries->isEmpty()) return [];

        $returns = DB::table('erp_mfg_material_return_lines as l')->join('erp_mfg_material_returns as r', 'r.id', '=', 'l.return_id')
            ->where('r.status', 'approved')->whereIn('l.issue_id', $deliveries->pluck('material_issue_id')->unique())
            ->groupBy('l.issue_id', 'l.material_id')->selectRaw('l.issue_id, l.material_id, SUM(l.qty) AS qty')->get()
            ->groupBy('issue_id')->map(fn ($rows) => $rows->pluck('qty', 'material_id'));
        $unsigned = [];
        foreach ($deliveries as $delivery) {
            $returned = $returns->get($delivery->material_issue_id, collect());
            $lines = collect($delivery->lines)->groupBy('material_id');
            foreach ($lines as $materialId => $rows) {
                $outstanding = max(0, (float) $rows->sum('qty') - (float) ($returned[$materialId] ?? 0));
                $unsigned[$materialId] = ($unsigned[$materialId] ?? 0) + $outstanding;
            }
        }

        return $unsigned;
    }

    private function name(object $row): string
    {
        return $row->product_name ?: ($row->sku_name ?: ($row->item_name ?: '未命名商品'));
    }
}
