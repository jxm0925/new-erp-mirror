<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\BomOperationStandard;
use App\Models\Erp\CrmDrawingRequest;
use App\Models\Erp\Item;
use App\Models\Erp\MfgDrawing;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLog;
use App\Models\Erp\MfgWorkOrderTech;
use App\Models\Erp\ProductionRouting;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\SalesOrderLine;
use App\Services\Erp\BomOperationStandardService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\OperationStageDisplay;
use App\Services\Erp\ProductionFinancialProjectionService;
use App\Services\Erp\ProductionPerformanceRateResolver;
use App\Services\Erp\TechnicalDrawingSourceService;
use Illuminate\Support\Facades\DB;

/**
 * 历史定制技术单在计划阶段确认图纸和 BOM 后下发。新订单由生产确认直接建单，不补建技术待办。
 * 定制 BOM 只给这张工单用，不改 BOM 主档；下发后改图只提示车间“图纸已更新”。
 */
final class TechService
{
    use ProductionActor;

    public const STATUS_LABELS = ['pending' => '待技术处理', 'released' => '已下发车间'];

    public function __construct(
        private readonly WorkOrderService $workOrders,
        private readonly InventoryAvailabilityService $availability,
    ) {}

    public function paginate(array $filters, ?object $user = null, bool $canManage = false): array
    {
        $query = MfgWorkOrderTech::query()->with('workOrder')
            ->join('erp_mfg_work_orders as wo', 'wo.id', '=', 'erp_mfg_work_order_techs.work_order_id')
            ->where('wo.status', '!=', 'cancelled')
            ->select('erp_mfg_work_order_techs.*');
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) {
            $like = '%'.$keyword.'%';
            $query->where(fn ($q) => $q->where('wo.work_order_no', 'like', $like)->orWhere('wo.sales_order_no', 'like', $like)->orWhere('wo.customer_name', 'like', $like)
                ->orWhere('wo.product_name', 'like', $like)->orWhere('wo.item_name', 'like', $like)->orWhere('wo.sku_code', 'like', $like));
        }
        $counts = (clone $query)->select('erp_mfg_work_order_techs.status AS s')->selectRaw('COUNT(*) AS c')
            ->groupBy('erp_mfg_work_order_techs.status')->pluck('c', 's');
        if ($status = $filters['status'] ?? null) $query->where('erp_mfg_work_order_techs.status', $status);
        $page = $query->orderByRaw("FIELD(erp_mfg_work_order_techs.status, 'pending', 'released')")->orderBy('wo.priority')
            ->orderBy('wo.id')->orderBy('erp_mfg_work_order_techs.id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))));
        $page->getCollection()->transform(function (MfgWorkOrderTech $tech) {
            $wo = $tech->workOrder;
            return [
                'work_order_id' => $wo->id, 'work_order_no' => $wo->work_order_no, 'status' => $tech->status, 'status_label' => self::STATUS_LABELS[$tech->status] ?? $tech->status,
                'work_order_status' => $wo->status, 'work_order_status_label' => WorkOrderQueryService::STATUS_LABELS[$wo->status] ?? $wo->status,
                'sales_order_no' => $wo->sales_order_no, 'customer_name' => $wo->customer_name, 'product_name' => $wo->product_name ?: $wo->item_name,
                'sku_code' => $wo->sku_code, 'sku_name' => $wo->sku_name, 'planned_qty' => (float) $wo->planned_qty, 'unit_name' => $wo->unit_name,
                'required_date' => $wo->required_date?->toDateString(), 'is_urgent' => (bool) $wo->is_urgent, 'priority' => (int) ($wo->priority ?: 3), 'priority_label' => \App\Services\Erp\SalesOrderPriorityService::label((int) ($wo->priority ?: 3)),
                'custom_description' => $this->customDescription($wo), 'drawing_count' => app(TechnicalDrawingSourceService::class)->workOrderDrawingCount($wo),
                'bom_confirmed' => $this->bomConfirmed($tech, $wo), 'tech_owner_name' => $tech->tech_owner_name,
                'released_at' => $tech->released_at?->toDateTimeString(), 'drawings_updated_at' => $tech->drawings_updated_at?->toDateTimeString(),
                'created_at' => $tech->created_at?->toDateTimeString(),
            ];
        });
        $drawingsTodo = $canManage && $user ? (int) CrmDrawingRequest::query()
            ->where('technician_legacy_id', $user->legacy_id)->whereIn('status', ['pending', 'changes_requested'])->count() : 0;
        return $page->toArray() + ['summary' => ['pending' => (int) ($counts['pending'] ?? 0), 'released' => (int) ($counts['released'] ?? 0),
            'drawings_todo' => $drawingsTodo]];
    }

    public function detail(int $workOrderId, bool $canViewPerformance = false, bool $canEditPerformance = false): array
    {
        // 同一读取快照中取得工单、节点和技术记录，避免换版提交恰好夹在两次查询之间。
        [$wo, $tech] = DB::transaction(fn () => [
            MfgWorkOrder::query()->with(['operations', 'materials'])->findOrFail($workOrderId),
            MfgWorkOrderTech::query()->where('work_order_id', $workOrderId)->first(),
        ]);
        if (! $tech) $this->fail('not_custom', $wo->customizedLine
            ? '该定制工单由订单生产确认直接建单，请在工单详情查看定制要求和图纸。' : '这张工单不是定制工单。', 404);
        $base = $this->baseItems($tech, $wo);
        $lines = $this->currentLines($tech, $wo, $base);
        $ops = $wo->operations->where('execution_context', 'production')->values();
        $opNames = $ops->pluck('operation_name', 'routing_operation_id');
        // 未指定节点时可能按供料规则分给多道工序。只补展示名称，不把默认分配写回单一节点。
        $namesById = $ops->pluck('operation_name', 'id');
        $materialOps = $wo->materials->groupBy(fn ($m) => ($m->bom_item_id ?: 'n').'-'.$m->component_item_id)
            ->map(fn ($group) => $group->pluck('work_order_operation_id')->unique()->map(fn ($id) => $namesById->get($id))->filter()->implode('、'));
        $itemIds = array_merge(array_column($base, 'component_item_id'), array_column($lines, 'component_item_id'));
        $items = Item::query()->with('unit')->whereIn('id', array_unique([...$itemIds, (int) $wo->item_id]))->get()->keyBy('id');
        $itemSelf = $items->get((int) $wo->item_id);
        $available = $this->availability->availableBaseQuantities(array_values(array_unique($itemIds)));
        if (in_array((int) $wo->item_id, array_map('intval', $itemIds), true))
            $available[(int) $wo->item_id] = app(MaterialIssueService::class)->selfComponentAvailable($wo);
        $baseById = collect($base)->keyBy('id');
        $rows = [];
        $usedBase = [];
        foreach ($lines as $line) {
            $b = $line['base_line_id'] ? $baseById->get($line['base_line_id']) : null;
            if ($b) $usedBase[] = $b['id'];
            $changed = $b && ((int) $b['component_item_id'] !== (int) $line['component_item_id'] || abs($b['qty'] - $line['qty']) > 0.00001
                || abs($b['loss_rate'] - $line['loss_rate']) > 0.00001 || abs($b['fixed_qty'] - $line['fixed_qty']) > 0.00001
                || (int) ($b['target_routing_operation_id'] ?? 0) !== (int) ($line['target_routing_operation_id'] ?? 0));
            $rows[] = $this->lineRow($line, $items, $available, $opNames, $b, $b ? ($changed ? 'changed' : 'same') : 'added', (float) $wo->planned_qty);
        }
        foreach ($base as $b) {
            if (! in_array($b['id'], $usedBase, true)) $rows[] = $this->lineRow(array_merge($b, ['qty' => 0, 'base_line_id' => $b['id']]), $items, $available, $opNames, $b, 'removed', (float) $wo->planned_qty);
        }
        $requiredByItem = collect($rows)->where('change', '!=', 'removed')->groupBy('component_item_id')
            ->map(fn ($itemRows) => round($itemRows->sum('required_qty'), 4));
        foreach ($rows as $position => &$row) {
            // 分配名称按原 BOM 位置和物料回查。渲染身份另含工序与原始行序，未指定节点或同工序重复加料也不会重键。
            $materialKey = ($row['base_line_id'] ?? 'n').'-'.$row['component_item_id'];
            $row['key'] = $materialKey.'-'.($row['target_routing_operation_id'] ?? 0).'-'.$position;
            if ($row['change'] === 'removed') continue;
            // 每行保留本工序需求。只有共享库存的缺料判断需要按物料合计。
            $row['item_required_qty'] = $requiredByItem[$row['component_item_id']];
            if (! $row['target_routing_operation_id'] && ($tech->status === 'released' || $row['change'] === 'same')) {
                $row['operation_name'] = $materialOps->get($materialKey) ?: null;
            }
        }
        unset($row);
        $drawings = MfgDrawing::query()->where('work_order_id', $wo->id)->whereIn('status', ['active', 'replaced'])->orderByDesc('id')->get();
        $line = $wo->sales_order_line_id ? SalesOrderLine::query()->find($wo->sales_order_line_id) : null;
        $attachments = SalesOrderAttachment::query()->where('status', 'active')->whereNull('deleted_at')
            ->where('sales_order_id', $wo->sales_order_id ?: 0)
            ->where(fn ($q) => $q->when($line && $line->line_status !== 'removed' && (int) $line->sales_order_id === (int) $wo->sales_order_id,
                fn ($w) => $w->where('attachment_scope', 'line')->where('sales_order_line_id', $line->id))
                ->orWhere(fn ($w) => $w->where('attachment_scope', 'order')->whereNull('sales_order_line_id')
                    ->whereIn('attachment_type', ['design_drawing', 'customer_drawing', 'technical_agreement', 'configuration_note'])))
            ->orderBy('id')->get(['id', 'original_name', 'sales_order_id', 'sales_order_line_id', 'attachment_type', 'mime_type', 'uploaded_by', 'uploaded_at']);
        $activeDrawings = $drawings->where('status', 'active')->values();
        $drawingCount = app(TechnicalDrawingSourceService::class)->workOrderDrawingCount($wo);
        $shortages = collect($rows)->where('change', '!=', 'removed')->unique('component_item_id')
            ->filter(fn ($r) => $r['available_qty'] < $r['item_required_qty'] - 0.00001)
            ->map(fn ($r) => $r['component_item_name'].' 可用 '.$this->num($r['available_qty']).($r['unit_name'] ?: ''))->values()->all();
        $hasShipment = $wo->operations->contains('execution_context', 'shipment');
        $routingOptions = $tech->status === 'pending' && $wo->status === 'planned'
            ? ProductionRouting::query()->where('status', 'active')
                ->whereHas('operations', fn ($q) => $q->where('execution_context', 'production'))->with(['operations.operation', 'operations.stage:id,name'])
                ->get(['id', 'routing_no', 'routing_name', 'version'])->map(fn ($r) => [
                    'id' => (int) $r->id, 'routing_no' => $r->routing_no, 'routing_name' => $r->routing_name, 'version' => (int) $r->version,
                    'path' => $r->operations->map(fn ($op) => implode(' · ', array_filter([$op->stage?->name, $op->operation?->operation_name])))->filter()->implode(' › '),
                    'has_shipment_operation' => $r->operations->contains('execution_context', 'shipment'),
                ])->sortBy([['has_shipment_operation', 'desc'], ['routing_no', 'asc']])->values()->all() : [];
        // 底版物料绑定异常也会提到“路线”。技术已纠正分配后，不能让旧阻断文案永久禁用下发。
        $routingReady = (int) $wo->routing_id > 0 && $ops->isNotEmpty()
            && ($tech->status === 'released' || collect($routingOptions)->contains(fn ($r) =>
                $r['id'] === (int) $wo->routing_id && $r['version'] === (int) $wo->routing_version));
        $config = $line ? BomOptionDisplay::forLine($line) : BomOptionDisplay::fromSnapshot($wo->bom_snapshot);
        $configuration = BomOptionDisplay::requirementParts($line, $config['bom_option_items']);
        if ($line?->remark) $configuration[] = $line->remark;
        return [
            'work_order' => [
                'id' => $wo->id, 'work_order_no' => $wo->work_order_no, 'business_version' => $wo->business_version, 'status' => $wo->status, 'status_label' => WorkOrderQueryService::STATUS_LABELS[$wo->status] ?? $wo->status,
                'item_name' => $wo->item_name, 'item_code' => $wo->item_code, 'product_name' => $wo->product_name ?: $wo->item_name, 'sku_code' => $wo->sku_code, 'sku_name' => $wo->sku_name,
                'planned_qty' => (float) $wo->planned_qty, 'unit_name' => $wo->unit_name, 'required_date' => $wo->required_date?->toDateString(), 'is_urgent' => (bool) $wo->is_urgent, 'priority' => (int) ($wo->priority ?: 3), 'priority_label' => \App\Services\Erp\SalesOrderPriorityService::label((int) ($wo->priority ?: 3)),
                'customer_name' => $wo->customer_name, 'sales_order_id' => $wo->sales_order_id, 'sales_order_no' => $wo->sales_order_no, 'sales_order_line_no' => $wo->sales_order_line_no,
                'owner_name' => $wo->owner_name, 'block_reason' => $wo->block_reason, 'started' => (bool) $wo->started_at, 'source_type' => $wo->source_type,
            ],
            'tech' => [
                'tech_version' => $this->techVersion($wo, $tech),
                'status' => $tech->status, 'status_label' => self::STATUS_LABELS[$tech->status] ?? $tech->status, 'bom_confirmed' => $this->bomConfirmed($tech, $wo),
                'tech_owner_name' => $tech->tech_owner_name, 'released_by_name' => $tech->released_by_name, 'released_at' => $tech->released_at?->toDateTimeString(),
                'drawings_updated_at' => $tech->drawings_updated_at?->toDateTimeString(), 'remark' => $tech->remark,
            ],
            'custom_description' => $this->customDescription($wo, $line),
            ...$config,
            'configuration' => array_values(array_unique($configuration)),
            'reference_attachments' => $attachments->map(fn ($a) => ['id' => $a->id, 'name' => $a->original_name, 'url' => WorkshopReferenceService::salesAttachmentUrl($a), 'type' => $a->attachment_type,
                'mime_type' => $a->mime_type, 'uploaded_by' => $a->uploaded_by, 'uploaded_at' => $a->uploaded_at?->toDateTimeString()])->filter(fn ($a) => $a['url'])->values()->all(),
            'drawings' => $activeDrawings->map(fn ($d) => $this->drawingRow($d))->filter()->values()->all(),
            'drawing_history' => $drawings->where('status', 'replaced')->map(fn ($d) => $this->drawingRow($d))->filter()->values()->all(),
            'base_bom' => $wo->bom_id ? ['id' => $wo->bom_id, 'bom_no' => $wo->bom_no, 'version' => $wo->bom_version,
                'bom_name' => data_get($wo->bom_snapshot, 'bom_name')] : null,
            'standalone_custom_allowed' => $wo->bom_id === null,
            'item_self' => $itemSelf ? ['id' => (int) $itemSelf->id, 'item_code' => $itemSelf->item_code, 'item_name' => $itemSelf->item_name,
                'spec' => $itemSelf->spec, 'unit_name' => $itemSelf->unit?->unit_name, 'cutting_mode' => $itemSelf->cuttingMode()] : null,
            'bom_lines' => $rows,
            'bom_changes' => ['changed' => collect($rows)->where('change', 'changed')->count(), 'added' => collect($rows)->where('change', 'added')->count(),
                'removed' => collect($rows)->where('change', 'removed')->count(), 'same' => collect($rows)->where('change', 'same')->count()],
            'operation_standards' => $this->operationStandards($wo, $tech, $canViewPerformance, $canEditPerformance),
            'operations' => $ops->map(fn ($op) => ['routing_operation_id' => $op->routing_operation_id, 'operation_name' => $op->operation_name,
                'stage_name' => $op->stage_name, 'production_stage_id' => $op->production_stage_id, 'sequence' => $op->sequence])->values()->all(),
            'routing' => $wo->routing_id ? ['id' => $wo->routing_id, 'routing_no' => $wo->routing_no, 'routing_name' => $wo->routing_name, 'version' => $wo->routing_version,
                'path' => $wo->operations->pluck('operation_name')->implode(' › ')] : null,
            'routing_options' => $routingOptions,
            'checks' => [
                ['ok' => $drawingCount > 0, 'text' => $drawingCount > 0 ? '设计图已准备（'.$drawingCount.' 份）' : '还没上传设计图'],
                ['ok' => $this->bomConfirmed($tech, $wo), 'text' => $this->bomConfirmed($tech, $wo) ? '定制 BOM 已确认' : '定制 BOM 还没确认'],
                ['ok' => $routingReady, 'text' => $routingReady ? '工艺路线已选，含车间生产工序' : '请先选定有效的制造工艺路线（须含车间生产工序）'],
                ...($wo->source_type === 'sales_order' ? [['ok' => $hasShipment, 'text' => $hasShipment ? '已包含发货工序，可衔接订单发货' : WorkOrderService::CUSTOM_SALES_ROUTING_REQUIRED]] : []),
                ...array_map(fn ($s) => ['ok' => null, 'text' => $s.'，缺料只提醒'], array_slice($shortages, 0, 5)),
            ],
            'logs' => MfgWorkOrderLog::query()->where('work_order_id', $wo->id)->whereIn('action', ['created', 'tech_routing', 'tech_bom', 'tech_standards', 'tech_drawing', 'tech_released', 'released', 'adjusted'])
                ->orderByDesc('id')->limit(20)->get()->map(fn ($l) => ['content' => $l->content, 'operator_name' => $l->operator_name, 'created_at' => $l->created_at?->toDateTimeString()])->values()->all(),
        ];
    }

    public function selectRouting(int $workOrderId, int $routingId, object $actor, string $version): void
    {
        DB::transaction(function () use ($workOrderId, $routingId, $actor, $version) {
            [$wo, $tech] = $this->lockVersion($workOrderId, $version);
            if ($tech->status !== 'pending' || $wo->status !== 'planned') $this->fail('released', '只有待技术处理且处于计划状态的定制工单可以选择路线。');
            $routing = ProductionRouting::query()->where('status', 'active')->lockForUpdate()->find($routingId);
            if (! $routing) $this->fail('routing_invalid', '所选工艺路线不存在或未生效，请刷新后重选。');
            $routing->load(['operations' => fn ($q) => $q->lockForUpdate()]);
            $productionIds = $routing->operations->where('execution_context', 'production')->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (! $productionIds) $this->fail('routing_invalid', '定制工艺路线至少须包含一道车间生产工序。');
            if ($wo->source_type === 'sales_order' && ! $routing->operations->contains('execution_context', 'shipment'))
                $this->fail('shipment_routing_required', WorkOrderService::CUSTOM_SALES_ROUTING_REQUIRED);
            $changed = (int) $wo->routing_id !== $routingId || (int) $wo->routing_version !== (int) $routing->version;
            $this->workOrders->applyTechRouting($wo, $routingId, $actor);
            $changes = $this->ownerFields($tech, $actor);
            if ($changed) {
                $changes['bom_confirmed'] = false;
                $custom = $tech->custom_bom;
                if (is_array($custom)) {
                    // 保留物料及仍有效的分配；移除旧节点引用后必须由技术重新签认。
                    if (isset($custom['lines'])) $custom['lines'] = array_map(function ($line) use ($productionIds) {
                        if (! in_array((int) ($line['target_routing_operation_id'] ?? 0), $productionIds, true)) $line['target_routing_operation_id'] = null;
                        return $line;
                    }, $custom['lines']);
                    if (isset($custom['operation_standards'])) $custom['operation_standards'] = array_intersect_key(
                        $custom['operation_standards'], array_fill_keys($routing->operations->pluck('id')->all(), true));
                    $changes['custom_bom'] = $custom;
                }
            }
            if ($changes) $tech->update($changes);
            $this->workOrders->log($wo, 'tech_routing', 'planned', 'planned', '选择定制工艺路线 '.$routing->routing_name.' V'.$routing->version
                .($changed ? '，请重新确认定制 BOM 的工序分配' : ''), $actor);
        }, 5);
    }

    /** 本单工时提成：基础值按 BOM 解析（不含覆盖），生效值含本单覆盖；无查看权限时不返回任何比例字段。 */
    private function operationStandards(MfgWorkOrder $wo, MfgWorkOrderTech $tech, bool $canView, bool $canEdit): array
    {
        $block = ['editable' => $tech->status === 'pending' && $wo->status === 'planned',
            'permissions' => ['view' => $canView, 'edit' => $canEdit], 'nodes' => []];
        if (! $wo->routing_id) return $block;
        $service = app(BomOperationStandardService::class);
        $custom = ! $this->baseChanged($tech->custom_bom, $wo) ? ($tech->custom_bom['operation_standards'] ?? []) : [];
        $itemId = (int) $wo->item_id;
        $productId = $wo->product_id ? (int) $wo->product_id : null;
        $bomId = $wo->bom_id ? (int) $wo->bom_id : null;
        $released = $tech->status === 'released';
        $rules = $wo->bom_snapshot['routing_plan']['operation_standards'] ?? [];
        $base = $service->resolveForPlan($bomId, (int) $wo->routing_id, $itemId, $productId, $service->mergeOverrides($rules));
        $frozen = collect((array) data_get($wo->routing_snapshot, 'operations', []))->keyBy('routing_operation_id');
        $resolved = $released ? $frozen->mapWithKeys(fn ($op) => [
            (int) $op['routing_operation_id'] => ['setup_minutes' => $op['setup_standard_minutes'] ?? null,
                'unit_minutes' => $op['unit_standard_minutes'] ?? null, 'performance_rate' => $op['performance_rate'] ?? null,
                'pricing_mode' => $op['pricing_mode'] ?? 'sales_ratio', 'fixed_unit_price' => $op['fixed_unit_price'] ?? null,
                'performance_source' => $op['performance_source'] ?? 'missing', 'performance_template' => $op['performance_template'] ?? null],
        ])->all() : $service->resolveForPlan($bomId, (int) $wo->routing_id, $itemId, $productId, $service->mergeOverrides($rules, $custom));
        // 节点身份和名称取本单实际工序，已下发工单不能随路线主档变动增减明细。
        foreach ($wo->operations as $node) {
            $nodeId = (int) $node->routing_operation_id;
            $b = $base[$nodeId] ?? [];
            $r = $resolved[$nodeId] ?? [];
            $entry = $custom[$nodeId] ?? null;
            $hasEntry = is_array($entry);
            $hasTime = $hasEntry && (array_key_exists('setup_minutes', $entry) || array_key_exists('unit_minutes', $entry));
            $hasRate = $hasEntry && array_key_exists('performance_mode', $entry);
            $row = [
                'routing_operation_id' => $nodeId,
                'operation_name' => $node->operation_name,
                'sequence' => (int) $node->sequence,
                ...OperationStageDisplay::describe($node, $frozen->get($nodeId)),
                'base_setup_minutes' => $b['setup_minutes'] ?? null,
                'base_unit_minutes' => $b['unit_minutes'] ?? null,
                'setup_minutes' => $r['setup_minutes'] ?? null,
                'unit_minutes' => $r['unit_minutes'] ?? null,
                'setup_customized' => $hasEntry && array_key_exists('setup_minutes', $entry),
                'unit_customized' => $hasEntry && array_key_exists('unit_minutes', $entry),
                'time_customized' => $hasTime,
                'customized' => $hasTime || $hasRate,
            ];
            if ($canView) {
                $mode = $hasRate && in_array($entry['performance_mode'], BomOperationStandard::MODES, true) ? $entry['performance_mode'] : 'inherit';
                $row += [
                    'base_performance_rate' => $b['performance_rate'] ?? null,
                    'base_pricing_mode' => $b['pricing_mode'] ?? 'sales_ratio', 'base_fixed_unit_price' => $b['fixed_unit_price'] ?? null,
                    'base_performance_source' => $b['performance_source'] ?? 'missing',
                    'base_performance_template' => $b['performance_template'] ?? null,
                    'performance_mode' => $mode,
                    'performance_rate' => $mode === 'override' && $hasRate ? ($entry['performance_rate'] ?? null) : null,
                    'pricing_mode' => $mode === 'override' ? ($entry['pricing_mode'] ?? 'sales_ratio') : null,
                    'fixed_unit_price' => $mode === 'override' ? ($entry['fixed_unit_price'] ?? null) : null,
                    'performance_customized' => $hasRate,
                    'resolved' => ['pricing_mode' => $r['pricing_mode'] ?? 'sales_ratio', 'fixed_unit_price' => $r['fixed_unit_price'] ?? null,
                        'rate' => $r['performance_rate'] ?? null, 'source' => $r['performance_source'] ?? 'missing', 'template' => $r['performance_template'] ?? null],
                ];
            }
            $block['nodes'][] = $row;
        }
        return $block;
    }

    /** 保存定制 BOM；confirmed=true 表示技术确认可以按这份做。下发后不能再改。 */
    public function saveBom(int $workOrderId, array $rows, bool $confirmed, ?string $remark, object $actor, string $version): void
    {
        DB::transaction(function () use ($workOrderId, $rows, $confirmed, $remark, $actor, $version) {
            [$wo, $tech] = $this->lockVersion($workOrderId, $version);
            if ($tech->status !== 'pending' || $wo->status !== 'planned') $this->fail('released', '已下发车间，定制 BOM 不能再改；要改请找生产主管调整工单。');
            if ($confirmed && (int) $wo->routing_id <= 0) $this->fail('routing_required', '请先选择并保存制造工艺路线，再确认定制 BOM。');
            $standalone = $wo->bom_id === null;
            $base = $standalone ? [] : $this->baseItems($tech, $wo);
            $baseById = collect($base)->keyBy('id');
            // 仅生效明细中的销售替换须原位保留。sales_confirmation.removed_items 是历史留痕，不参与定制用料校验。
            $activeItems = collect((array) data_get($wo->bom_snapshot, 'items', []));
            $rawSnapshotById = $activeItems->keyBy(fn ($l) => (string) ($l['id'] ?? ''));
            $replacedPositions = $activeItems->filter(fn ($line) => ! empty($line['original_component']))->keyBy('id');
            foreach ($replacedPositions as $id => $position) {
                $submitted = collect($rows)->first(fn ($row) => (int) ($row['base_line_id'] ?? 0) === (int) $id);
                if (! $submitted || (int) $submitted['component_item_id'] !== (int) $position['component_item_id']) {
                    $this->fail('sales_bom_locked', '销售已确认的替换物料须保留在原位置；需要改用其他物料时，请先办理订单变更。');
                }
            }
            $baseIds = array_column($base, 'id');
            $routingOps = $wo->operations()->where('execution_context', 'production')->pluck('routing_operation_id')->map(fn ($v) => (int) $v)->all();
            $items = Item::query()->with('unit')->whereIn('id', array_map(fn ($r) => (int) ($r['component_item_id'] ?? 0), $rows) ?: [0])->get()->keyBy('id');
            $lines = [];
            $seenBase = [];
            foreach (array_values($rows) as $i => $row) {
                $n = $i + 1;
                $item = $items->get((int) ($row['component_item_id'] ?? 0));
                if (! $item) $this->fail('item_invalid', "第 {$n} 行物料不存在。");
                if ($item->isPhantom()) $this->fail('phantom_item', "第 {$n} 行（{$item->item_name}）是虚拟件，不能直接加入定制 BOM；请添加实际标准件或已建好的自制半成品。");
                $qty = (float) ($row['qty'] ?? 0);
                $loss = (float) ($row['loss_rate'] ?? 0);
                $fixed = (float) ($row['fixed_qty'] ?? 0);
                if ($qty <= 0) $this->fail('qty_invalid', "第 {$n} 行（{$item->item_name}）用量要大于 0；不要的料直接删掉这行。");
                if ($loss < 0 || $loss >= 100 || $fixed < 0) $this->fail('qty_invalid', "第 {$n} 行损耗率或固定用量不对。");
                $baseLine = ! $standalone && isset($row['base_line_id']) && $row['base_line_id'] !== null ? (int) $row['base_line_id'] : null;
                if ($baseLine !== null && (! in_array($baseLine, $baseIds, true) || in_array($baseLine, $seenBase, true))) $this->fail('base_invalid', "第 {$n} 行对应的标准 BOM 行不对，请刷新后重试。");
                if ($baseLine !== null) $seenBase[] = $baseLine;
                $b = $baseLine !== null ? $baseById->get($baseLine) : null;
                $orig = $baseLine !== null ? $rawSnapshotById->get((string) $baseLine) : null;
                $cuttingMode = $item->cuttingMode();
                if (in_array($cuttingMode, ['sheet', 'length'], true)) {
                    // 定制弹窗不采集几何规格，只能沿用同一基准物料的冻结下料要求。
                    if ($baseLine === null || ! $b || (int) $b['component_item_id'] !== (int) $item->id
                        || ! is_array($orig['cutting_quantity_snapshot'] ?? null) || ($orig['cutting_quantity_snapshot']['mode'] ?? null) !== $cuttingMode) {
                        $this->fail('cutting_snapshot_required', "第 {$n} 行（{$item->item_name}）属于板材／管材下料物料，定制 BOM 弹窗不支持直接新增或替换下料几何规格；请在正式 BOM 中维护下料尺寸与原材规格，并在工单中切换 BOM 版本。");
                    }
                    if (abs($qty - (float) $b['qty']) > 0.00001) {
                        $this->fail('cutting_qty_locked', "第 {$n} 行（{$item->item_name}）为按几何尺寸计算的板材／管材下料行，不能直接修改单台理论用量；如需调整裁切尺寸或件数，请在正式 BOM 中修订后于工单切换 BOM 版本。");
                    }
                }
                $target = (int) ($row['target_routing_operation_id'] ?? 0) ?: null;
                if ($target && ! in_array($target, $routingOps, true)) $this->fail('operation_invalid', "第 {$n} 行用在的工序不在这张工单的路线里。");
                $lines[] = ['base_line_id' => $baseLine, 'component_item_id' => $item->id, 'component_item_code' => $item->item_code, 'component_item_name' => $item->item_name,
                    'qty' => round($qty, 6), 'loss_rate' => round($loss, 4), 'fixed_qty' => round($fixed, 6), 'target_routing_operation_id' => $target,
                    'remark' => mb_substr(trim((string) ($row['remark'] ?? '')), 0, 200) ?: null];
            }
            if (! $lines) $this->fail('lines_required', '定制 BOM 至少要有一行物料。');
            $customBom = ['base_bom_id' => $wo->bom_id, 'base_routing_id' => $wo->routing_id, 'base_routing_version' => $wo->routing_version,
                'standalone_custom' => $standalone, 'base_items' => $base, 'lines' => $lines];
            if (isset($tech->custom_bom['operation_standards'])) $customBom['operation_standards'] = $tech->custom_bom['operation_standards'];
            $tech->update(['custom_bom' => $customBom, 'bom_confirmed' => $confirmed,
                'remark' => $remark !== null ? (mb_substr($remark, 0, 500) ?: null) : $tech->remark] + $this->ownerFields($tech, $actor));
            $byBase = collect($lines)->whereNotNull('base_line_id')->keyBy('base_line_id');
            $changed = collect($base)->filter(fn ($b) => ($l = $byBase->get($b['id'])) && ((int) $l['component_item_id'] !== (int) $b['component_item_id']
                || abs($l['qty'] - $b['qty']) > 0.00001 || abs($l['loss_rate'] - $b['loss_rate']) > 0.00001 || abs($l['fixed_qty'] - $b['fixed_qty']) > 0.00001
                || (int) ($l['target_routing_operation_id'] ?? 0) !== (int) ($b['target_routing_operation_id'] ?? 0)))->count();
            $added = collect($lines)->whereNull('base_line_id')->count();
            $removed = count($base) - $byBase->count();
            $this->workOrders->log($wo, 'tech_bom', null, null, ($confirmed ? '确认' : '保存').'定制 BOM（改 '.$changed.' 行、加 '.$added.' 行、删 '.$removed.' 行）', $actor);
        }, 5);
    }

    public function saveStandards(int $workOrderId, array $standards, bool $canEditRate, object $actor, string $version): void
    {
        DB::transaction(function () use ($workOrderId, $standards, $canEditRate, $actor, $version) {
            [$wo, $tech] = $this->lockVersion($workOrderId, $version);
            if ($tech->status !== 'pending' || $wo->status !== 'planned') $this->fail('released', '只有待技术处理的计划工单可以调整工时提成。');
            $prev = is_array($tech->custom_bom) && is_array($tech->custom_bom['operation_standards'] ?? null) ? $tech->custom_bom['operation_standards'] : [];
            $nodeIds = $wo->operations()->lockForUpdate()->pluck('routing_operation_id')->map(fn ($v) => (int) $v)->all();
            $customStandards = [];
            $projection = app(ProductionFinancialProjectionService::class);
            $canEditPiecePrice = $canEditRate && $projection->canViewPiecePrices($actor);
            $seenNodes = [];
            foreach (array_values($standards) as $i => $row) {
                $n = $i + 1;
                $nodeId = (int) ($row['routing_operation_id'] ?? 0);
                if (! in_array($nodeId, $nodeIds, true) || isset($seenNodes[$nodeId])) $this->fail('standards_invalid', "第 {$n} 道工序不属于当前路线，请刷新后重试。");
                $seenNodes[$nodeId] = true;
                $minutes = [];
                foreach (['setup_minutes' => '准备工时', 'unit_minutes' => '单件工时'] as $key => $label) {
                    if (! array_key_exists($key, $row)) continue;
                    $v = $row[$key] ?? null;
                    if ($v === null || $v === '') { $minutes[$key] = null; continue; }
                    if (! is_numeric($v) || (float) $v < 0 || (float) $v > 999999) $this->fail('standards_invalid', "第 {$n} 道工序{$label}必须是 0 或正数。");
                    $minutes[$key] = (float) $v;
                }
                $old = $prev[$nodeId] ?? $prev[(string) $nodeId] ?? null;
                $keepFixed = ! $canEditPiecePrice && ($old['pricing_mode'] ?? null) === 'fixed_piece_rate';
                $performance = (! $canEditRate || $keepFixed) && is_array($old)
                    ? array_intersect_key($old, array_flip(['performance_mode', 'performance_rate', 'pricing_mode', 'fixed_unit_price'])) : [];
                if ($canEditRate && array_key_exists('performance_mode', $row)) {
                    if (! $canEditPiecePrice) $row = $projection->preservePiecePrice($row, $old);
                    $mode = (string) $row['performance_mode'];
                    if (! in_array($mode, BomOperationStandard::MODES, true)) $this->fail('standards_invalid', "第 {$n} 道工序提成方式不正确。");
                    $performance = ['performance_mode' => $mode]
                        + ProductionPerformanceRateResolver::normalizePricing($row, "operation_standards.$i", "第 {$n} 道工序");
                }
                if ($minutes || $performance) $customStandards[$nodeId] = $minutes + $performance;
            }
            // 无提成编辑权限时，恢复工时或省略整行都不能删除本单已有的提成覆盖。
            if (! $canEditPiecePrice) foreach ($prev as $nodeId => $old) {
                if (! in_array((int) $nodeId, $nodeIds, true) || isset($seenNodes[(int) $nodeId]) || ! is_array($old)) continue;
                if ($canEditRate && ($old['pricing_mode'] ?? null) !== 'fixed_piece_rate') continue;
                $performance = array_intersect_key($old, array_flip(['performance_mode', 'performance_rate', 'pricing_mode', 'fixed_unit_price']));
                if ($performance) $customStandards[(int) $nodeId] = $performance;
            }
            // 标准与用料共用一个 JSON 列，只写标准子路径。尚未编辑用料时不能顺手固化当前底版或改变签认。
            DB::update("UPDATE erp_mfg_work_order_techs
                SET custom_bom = JSON_SET(COALESCE(custom_bom, JSON_OBJECT()), '$.operation_standards', CAST(? AS JSON)),
                    updated_at = ? WHERE id = ?", [json_encode($customStandards, JSON_THROW_ON_ERROR), now(), $tech->id]);
            $this->workOrders->log($wo, 'tech_standards', null, null, '保存本单工时提成标准', $actor);
        }, 5);
    }

    /** @param array{original_name:string, storage_path:string, url:string, mime_type:?string, file_size:int, file_hash:?string} $file */
    public function uploadDrawing(int $workOrderId, array $file, ?string $drawingName, ?int $replaceId, object $actor): MfgDrawing
    {
        return DB::transaction(function () use ($workOrderId, $file, $drawingName, $replaceId, $actor) {
            [$wo, $tech] = $this->lock($workOrderId);
            // 只有技术入口认领技术负责人，普通工单上传图纸不能改动归属。
            $tech->update($this->ownerFields($tech, $actor));
            return app(WorkOrderDrawingService::class)->attachToWorkOrder($wo, [$file], $actor, $drawingName, $replaceId)[0];
        }, 5);
    }

    public function deleteDrawing(int $drawingId, object $actor): void
    {
        $woId = MfgDrawing::query()->whereKey($drawingId)->value('work_order_id');
        if (! $woId) $this->fail('not_found', '图纸不存在。', 404);
        DB::transaction(function () use ($woId, $drawingId, $actor) {
            [$wo, $tech] = $this->lock((int) $woId);
            // 定制技术入口原有下发保护同时认可客户确认版本；子单由通用服务独立核对本工单的有效图。
            if ($wo->source_type !== 'work_order' && $tech->status === 'released'
                && app(TechnicalDrawingSourceService::class)->workOrderDrawingCount($wo, $drawingId) < 1) {
                $this->fail('last_drawing', '已下发车间，至少要留一张图纸；要换图请用“替换”。');
            }
            app(WorkOrderDrawingService::class)->deleteForWorkOrder((int) $woId, $drawingId, $actor);
        }, 5);
    }

    /** 下发车间：至少一张图纸 + 定制 BOM 已确认；用定制 BOM 重算用料后下达、生成序列号。 */
    public function release(int $workOrderId, ?string $remark, object $actor, string $version): void
    {
        DB::transaction(function () use ($workOrderId, $remark, $actor, $version) {
            [$wo, $tech] = $this->lockVersion($workOrderId, $version);
            if ($tech->status !== 'pending' || $wo->status !== 'planned') $this->fail('released', '只有待技术处理且处于计划状态的定制工单可以下发车间。');
            if (app(TechnicalDrawingSourceService::class)->workOrderDrawingCount($wo) < 1) $this->fail('drawing_required', '请先上传或沿用客户确认设计图。');
            if ((int) $wo->routing_id <= 0) $this->fail('routing_required', '请先选择并保存制造工艺路线。');
            if ($wo->source_type === 'sales_order'
                && ! collect(data_get($wo->routing_snapshot, 'operations', []))->contains(fn ($op) => ($op['execution_context'] ?? null) === 'shipment'))
                $this->fail('shipment_routing_required', WorkOrderService::CUSTOM_SALES_ROUTING_REQUIRED);
            if (! $this->bomConfirmed($tech, $wo)) $this->fail('bom_unconfirmed', '请先确认定制 BOM。');
            if (empty($tech->custom_bom['lines']) || ! is_array($tech->custom_bom['lines'])) $this->fail('lines_required', '定制 BOM 至少要有一行物料，请先编辑并确认。');
            if ($wo->bom_id !== null && ! is_array($wo->bom_snapshot)) $this->fail('bom_required', '工单的基础 BOM 快照不完整，请核实后重新确认。');
            $snapshot = $wo->bom_id === null ? [
                'id' => null, 'bom_no' => 'CUSTOM-'.$wo->work_order_no, 'bom_name' => $wo->item_name.' 定制方案', 'version' => '定制',
                'custom' => true, 'standalone_custom' => true, 'phantom_expansion_complete' => true, 'items' => [],
            ] : $wo->bom_snapshot;
            if ($tech->custom_bom) {
                $base = collect($tech->custom_bom['base_items'] ?? [])->keyBy('id');
                $raw = collect($snapshot['items'] ?? [])->keyBy(fn ($l) => (string) ($l['id'] ?? ''));
                // 只重建工单快照中的生效明细，沿用原 sales_confirmation，避免仅移除的订单丢失原因和原料快照。
                $snapshot['items'] = array_map(function ($line) use ($base, $raw) {
                    $orig = $line['base_line_id'] ? ($raw->get((string) $line['base_line_id']) ?? []) : [];
                    $b = $line['base_line_id'] ? $base->get($line['base_line_id']) : null;
                    $sameItem = $b && (int) $b['component_item_id'] === (int) $line['component_item_id'];
                    $out = array_merge($sameItem ? $orig : [], [
                        'id' => $line['base_line_id'], 'component_item_id' => $line['component_item_id'], 'component_item_code' => $line['component_item_code'],
                        'component_item_name' => $line['component_item_name'], 'qty' => $line['qty'], 'loss_rate' => $line['loss_rate'], 'fixed_qty' => $line['fixed_qty'],
                        'remark' => $line['remark'], 'target_routing_operation_id' => $line['target_routing_operation_id'], 'custom' => true,
                        // 位置标识只认被替换的基线行；新增定制行没有 BOM 位置，留空由后续按未配置处理。
                        'position_uid' => $b['position_uid'] ?? null, 'position_path' => $b['position_path'] ?? $b['position_uid'] ?? null,
                    ]);
                    if ($sameItem && isset($orig['component_snapshot'])) {
                        $out['component_item_code'] = $orig['component_item_code'];
                        $out['component_item_name'] = $orig['component_item_name'];
                    }
                    if (! empty($orig['original_component'])) {
                        // 技术未调整用料工序时，继续按销售确认位置的原供料规则分配。
                        if (($line['target_routing_operation_id'] ?? null) === ($b['target_routing_operation_id'] ?? null)) {
                            $out['target_routing_operation_id'] = $orig['target_routing_operation_id'] ?? null;
                        }
                    }
                    return $out;
                }, $tech->custom_bom['lines'] ?? []);
            }
            $snapshot['custom'] = true;
            $snapshot['custom_operation_standards'] = $tech->custom_bom['operation_standards'] ?? null;
            // 历史暂存也必须校验，避免下发锁定后既不能开料也不能普通收料。
            $items = Item::query()->whereIn('id', array_column($snapshot['items'] ?? [], 'component_item_id'))->get()->keyBy('id');
            foreach ($snapshot['items'] ?? [] as $i => $line) {
                $item = $items->get((int) $line['component_item_id']);
                if (! $item || $item->isPhantom()) $this->fail('item_invalid', '定制 BOM 含不存在的物料或虚拟件，请重新选择实际标准件或自制半成品。');
                $cuttingMode = $item?->cuttingMode();
                if (in_array($cuttingMode, ['sheet', 'length'], true)
                    && (empty($line['id']) || ! is_array($line['cutting_quantity_snapshot'] ?? null)
                        || ($line['cutting_quantity_snapshot']['mode'] ?? null) !== $cuttingMode)) {
                    $n = $i + 1;
                    $this->fail('cutting_snapshot_missing', "第 {$n} 行（{$item->item_name}）缺少匹配的冻结下料尺寸与原材规格，不能下发车间；请在正式 BOM 中维护下料尺寸与原材规格，并在工单中切换 BOM 版本后重新确认。");
                }
            }
            $tech->update(['status' => 'released', 'released_by_legacy_id' => $this->actorId($actor), 'released_by_name' => $this->actorName($actor),
                'released_at' => now(), 'remark' => $remark !== null && $remark !== '' ? mb_substr($remark, 0, 500) : $tech->remark] + $this->ownerFields($tech, $actor));
            $this->workOrders->releaseCustom($wo, $snapshot, $actor);
            $this->workOrders->log($wo, 'tech_released', 'planned', 'released', '技术下发车间'.($remark ? '：'.$remark : ''), $actor);
        }, 5);
    }

    private function techVersion(MfgWorkOrder $wo, MfgWorkOrderTech $tech): string
    {
        // 时间戳只有秒级精度，必须覆盖原始用料、标准和签认事实。与查看提成的权限、动态库存等展示值无关。
        return hash('sha256', json_encode([
            $wo->id, $wo->business_version, $wo->status, $wo->bom_id, $wo->routing_id, $wo->routing_version,
            $wo->getRawOriginal('bom_snapshot'), $wo->getRawOriginal('routing_snapshot'),
            $tech->id, $tech->status, $tech->base_bom_id, $tech->getRawOriginal('custom_bom'),
            $tech->bom_confirmed, $tech->remark, $tech->getRawOriginal('updated_at'),
        ], JSON_THROW_ON_ERROR));
    }

    private function lockVersion(int $workOrderId, string $version): array
    {
        [$wo, $tech] = $this->lock($workOrderId);
        if (! hash_equals($this->techVersion($wo, $tech), $version))
            $this->fail('tech_version_conflict', '工单或技术方案已更新，本次操作未生效。请核对最新用料、工时和签认状态。', 409);
        return [$wo, $tech];
    }

    private function lock(int $workOrderId): array
    {
        $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
        $tech = MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->lockForUpdate()->first();
        if (! $tech) $this->fail('not_custom', '这张工单不是定制工单。', 404);
        return [$wo, $tech];
    }

    private function ownerFields(MfgWorkOrderTech $tech, object $actor): array
    {
        return $tech->tech_owner_legacy_id ? [] : ['tech_owner_legacy_id' => $this->actorId($actor), 'tech_owner_name' => $this->actorName($actor)];
    }

    /** 定制 BOM 的比对基准：第一次保存时冻结；工单换了 BOM 后以新 BOM 为准、需重新确认。 */
    private function baseItems(MfgWorkOrderTech $tech, MfgWorkOrder $wo): array
    {
        if ($wo->bom_id === null) return [];
        $custom = $tech->custom_bom;
        if (is_array($custom) && (int) ($custom['base_bom_id'] ?? 0) === (int) $wo->bom_id && isset($custom['base_items'])) return $custom['base_items'];
        if ($tech->status === 'released' && ! $this->baseChanged($custom, $wo)) return $custom['base_items'] ?? [];
        // 标准 BOM 行按工序主档指定的用料工序，换算成本工单路线里的车间节点，作为定制 BOM 的默认工序。
        $byOperation = collect((array) data_get($wo->routing_snapshot, 'operations', []))
            ->filter(fn ($op) => ($op['execution_context'] ?? 'production') === 'production')->sortBy('sequence')
            ->groupBy(fn ($op) => (int) ($op['operation_id'] ?? 0))->map(fn ($ops) => (int) $ops->first()['routing_operation_id']);
        return array_values(array_map(fn ($l) => [
            'id' => isset($l['id']) ? (int) $l['id'] : null, 'component_item_id' => (int) ($l['component_item_id'] ?? 0),
            'position_uid' => $l['position_uid'] ?? null, 'position_path' => $l['position_path'] ?? $l['position_uid'] ?? null,
            'child_bom_id' => $l['child_bom_id'] ?? null,
            'component_item_code' => $l['component_item_code'] ?? null, 'component_item_name' => $l['component_item_name'] ?? null,
            'qty' => (float) (data_get($l, 'cutting_quantity_snapshot.theoretical_qty') ?? ($l['qty'] ?? 0)),
            'loss_rate' => (float) ($l['loss_rate'] ?? 0), 'fixed_qty' => (float) ($l['fixed_qty'] ?? 0),
            'target_routing_operation_id' => isset($l['target_routing_operation_id']) ? (int) $l['target_routing_operation_id']
                : (! empty($l['operation_id']) ? ($byOperation[(int) $l['operation_id']] ?? null) : null), 'remark' => $l['remark'] ?? null,
        ], array_filter((array) data_get($wo->bom_snapshot, 'items', []), fn ($l) => is_array($l) && isset($l['id']))));
    }

    private function baseChanged(?array $custom, MfgWorkOrder $wo): bool
    {
        // 老下发单可能没有底版标识，仅在能证明底版已变时拒绝沿用原签认。
        return $custom !== null && array_key_exists('base_bom_id', $custom) && (int) $custom['base_bom_id'] !== (int) $wo->bom_id;
    }

    private function currentLines(MfgWorkOrderTech $tech, MfgWorkOrder $wo, array $base): array
    {
        $custom = $tech->custom_bom;
        if (isset($custom['lines']) && ! $this->baseChanged($custom, $wo)
            && ($tech->status === 'released' || (int) ($custom['base_bom_id'] ?? 0) === (int) $wo->bom_id)) return $custom['lines'];
        return array_map(fn ($b) => array_merge($b, ['base_line_id' => $b['id']]), $base);
    }

    private function bomConfirmed(MfgWorkOrderTech $tech, MfgWorkOrder $wo): bool
    {
        if ($tech->status === 'released') return ! $this->baseChanged($tech->custom_bom, $wo);
        if (! $tech->bom_confirmed || (int) $wo->routing_id <= 0) return false;
        $custom = $tech->custom_bom;
        // 旧待下发确认缺少路线身份时重新签认，保留原定制行供技术核对。
        return is_array($custom) && (int) ($custom['base_bom_id'] ?? 0) === (int) $wo->bom_id
            && isset($custom['base_routing_id'], $custom['base_routing_version'])
            && (int) $custom['base_routing_id'] === (int) $wo->routing_id
            && (int) $custom['base_routing_version'] === (int) $wo->routing_version;
    }

    private function lineRow(array $line, $items, array $available, $opNames, ?array $base, string $change, float $plannedQty): array
    {
        $item = $items->get((int) $line['component_item_id']);
        $target = $line['target_routing_operation_id'] ?? null;
        return [
            'base_line_id' => $line['base_line_id'] ?? null,
            'component_item_id' => (int) $line['component_item_id'], 'component_item_code' => $item?->item_code ?? $line['component_item_code'],
            'component_item_name' => $item?->item_name ?? $line['component_item_name'], 'spec' => $item?->spec, 'unit_name' => $item?->unit?->unit_name,
            'cutting_mode' => $item?->cuttingMode() ?: 'none', 'base_component_item_id' => $base ? (int) $base['component_item_id'] : null,
            'base_qty' => $base ? (float) $base['qty'] : null, 'qty' => (float) $line['qty'], 'loss_rate' => (float) ($line['loss_rate'] ?? 0), 'fixed_qty' => (float) ($line['fixed_qty'] ?? 0),
            'base_item_name' => $base && (int) $base['component_item_id'] !== (int) $line['component_item_id'] ? $base['component_item_name'] : null,
            'target_routing_operation_id' => $target, 'operation_name' => $target ? ($opNames[$target] ?? null) : null,
            'remark' => $line['remark'] ?? null, 'change' => $change,
            'required_qty' => $change === 'removed' ? 0 : WorkOrderPlanBuilder::requiredQuantity($line, $plannedQty),
            'available_qty' => round((float) ($available[(int) $line['component_item_id']] ?? 0), 4),
        ];
    }

    private function drawingRow(MfgDrawing $d): ?array
    {
        $version = app(TechnicalDrawingSourceService::class)->forFile('work_order', $d->id);
        return WorkOrderDrawingService::withVersion(['id' => $d->id, 'drawing_name' => $d->drawing_name, 'version_no' => $d->version_no, 'original_name' => $d->original_name, 'url' => $d->url,
            'mime_type' => $d->mime_type, 'file_size' => $d->file_size, 'status' => $d->status, 'replaced_drawing_id' => $d->replaced_drawing_id,
            'uploaded_by' => $d->uploaded_by, 'uploaded_at' => $d->uploaded_at?->toDateTimeString()], $version);
    }

    public function customDescription(MfgWorkOrder $wo, ?SalesOrderLine $line = null): ?string
    {
        $line ??= $wo->sales_order_line_id ? SalesOrderLine::query()->find($wo->sales_order_line_id, ['id', 'customization_description', 'configuration_snapshot']) : null;
        return ($line?->customization_description ?: data_get($line?->configuration_snapshot, 'special_custom_description')) ?: $wo->special_requirement;
    }

    private function num(float $v): string { return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0'; }
}
