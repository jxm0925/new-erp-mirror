<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\CancellationProductionDisposition;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\MfgMaterialIssue;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Models\Erp\ProductionRoutingOperation;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\Inventory\ProductionInventoryPosting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ActualMaterialReportService
{
    use ProductionActor;

    public function __construct(
        private readonly MaterialIssueService $materials,
        private readonly ProductionInventoryPosting $inventory,
        private readonly MfgLockContextService $locks,
        private readonly DocumentNumberService $numbers,
        private readonly MfgWorkOrderAuditService $audit,
        private readonly AuthContextService $auth,
    ) {}

    public function configForOperation(MfgWorkOrder $wo, MfgWorkOrderOperation $op): array
    {
        $off = ['enabled' => false, 'required_before_complete' => false, 'category_ids' => [], 'categories' => []];
        if ($op->execution_context !== 'production' || (int) $op->work_order_id !== (int) $wo->id) return $off;
        $nodes = collect($wo->routing_snapshot['operations'] ?? []);
        $node = $op->routing_operation_id ? $nodes->firstWhere('routing_operation_id', $op->routing_operation_id)
            : $nodes->where('operation_id', $op->operation_id)->firstWhere('sequence', $op->sequence);
        $parameters = (array) ($node['parameters'] ?? []);

        // 仅旧快照缺键才允许读原路线。明确关闭也是冻结的决定，不能随之后的配置变化。
        if (!array_key_exists('actual_material_report', $parameters) && $wo->routing_id
            && in_array($wo->status, ['released', 'in_progress', 'paused', 'planned'], true)) {
            $query = ProductionRoutingOperation::query()->where('routing_id', $wo->routing_id)
                ->where('execution_context', 'production')->where('operation_id', $op->operation_id)
                ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock());
            $source = $op->routing_operation_id ? (clone $query)->find($op->routing_operation_id) : null;
            if (!$source) {
                $matches = $query->whereHas('routing', fn ($q) => $q->where('status', 'active'))->get();
                // 同一工序可出现多次，禁止把另一个位置的必录要求套过来。
                $source = $matches->count() === 1 ? $matches->first() : $matches->firstWhere('sequence', $op->sequence);
            }
            $parameters = $source?->parameters ?? [];
        }
        $config = $parameters['actual_material_report'] ?? [];
        if (($config['enabled'] ?? false) !== true) return $off;
        $tree = ItemCategory::query()->where('status', 'enabled')->where('management_scope', 'factory')->where('category_type', 'item')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())
            ->orderBy('sort_order')->orderBy('id')->get(ItemCategory::TREE_COLUMNS);
        $categories = $this->descendants($tree->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->category_name,
            'is_default_packing_material_category' => $row->is_default_packing_material_category,
            'parent_id' => (int) $row->parent_id]), $config['category_ids'] ?? []);
        return ['enabled' => true, 'required_before_complete' => ($config['required_before_complete'] ?? false) === true,
            'category_ids' => array_column($categories, 'id'), 'categories' => $categories];
    }

    private function descendants(Collection $categories, array $ids): array
    {
        $byId = $categories->keyBy('id');
        $children = $categories->groupBy('parent_id');
        $selected = [];
        for ($depth = 0; $ids && $depth <= 20; ++$depth) {
            $next = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                if (isset($selected[$id]) || !$byId->has($id)) continue;
                $selected[$id] = $byId[$id];
                foreach ($children[$id] ?? [] as $child) $next[] = $child['id'];
            }
            $ids = $next;
        }
        return array_values($selected);
    }

    private function open(MfgWorkOrder $wo, MfgWorkOrderOperation $op): bool
    {
        return in_array($wo->status, ['released', 'in_progress'], true)
            && $op->execution_context === 'production' && $op->status !== 'done';
    }

    private function assertOpen(MfgWorkOrder $wo, MfgWorkOrderOperation $op): void
    {
        if (!$this->open($wo, $op)) $this->fail('status_invalid', '仅已下达或生产中的工单、尚未完工的生产工序可办理现场实耗。');
    }

    private function canHandle(MfgWorkOrderOperation $op, object $actor): bool
    {
        return MfgTaskStateService::canHandleOperation((int) $op->id, $actor)
            && MfgTaskParticipant::query()->where('work_order_operation_id', $op->id)->where('is_active', true)
                ->where('role', 'owner')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['id']) !== null;
    }

    private function checkRecord(MfgWorkOrder $wo, MfgWorkOrderOperation $op, object $actor): array
    {
        $this->assertOpen($wo, $op);
        if (!$this->canHandle($op, $actor)) {
            $this->fail('not_participant', '请先接单，只有本道工序接单人、协同人或工单管理员可以登记实耗。', 403);
        }
        $config = $this->configForOperation($wo, $op);
        if (!$config['enabled']) $this->fail('report_disabled', '本道工序未开启现场实耗登记。');
        return $config;
    }

    /** 按生产用料的工厂管理范围筛选。采购的原料可以用于生产，is_production_item 表示能否作为生产产出。 */
    private function eligible(array $ids): Builder
    {
        return Item::query()->whereIn('erp_items.category_id', $ids)->where('erp_items.status', 'enabled')
            ->where('erp_items.management_scope', 'factory')->where('erp_items.is_stock_item', true)
            ->whereHas('unit', fn ($q) => $q->where('status', 'enabled'))
            ->whereNotIn('erp_items.item_type', ['office_consumable', 'service'])
            ->where(fn ($q) => $q->whereNull('erp_items.manufacturing_strategy')->orWhere('erp_items.manufacturing_strategy', '!=', 'phantom'));
    }

    private function quantityRestriction(Item $item): ?string
    {
        if ($item->serialTrackingMode() !== 'none') return '该物料按序列号管理，请通过领料选择具体编号，不能只按数量登记。';
        if ($item->materialManagementMode() !== 'quantity') return '该物料按实物管理，请选择具体实物办理领用，不能只按数量登记。';
        return null;
    }

    private function selection(array $ids): Builder
    {
        return $this->eligible($ids)->with(['category:id,category_name', 'unit:id,unit_name'])
            ->leftJoinSub($this->materials->freeStockTotals($ids), 'free', 'free.item_id', '=', 'erp_items.id')
            ->select('erp_items.*')->selectRaw('COALESCE(free.available_qty, 0) AS available_qty')
            ->orderByRaw('COALESCE(free.available_qty, 0) > 0 DESC')->orderBy('erp_items.item_code')->orderBy('erp_items.id');
    }

    private function option(Item $item): array
    {
        return $item->only(['id', 'item_code', 'item_name', 'spec', 'model', 'material_grade', 'category_id']) + [
            'category_name' => $item->category?->category_name, 'unit_name' => $item->unit?->unit_name,
            'available_qty' => (float) $item->available_qty, 'unavailable_reason' => $this->quantityRestriction($item),
        ];
    }

    public function candidates(int $opId, array $filters, object $actor): array
    {
        $op = MfgWorkOrderOperation::query()->findOrFail($opId);
        $config = $this->checkRecord($op->workOrder, $op, $actor);
        $ids = $config['category_ids'];
        if (!empty($filters['category_id'])) {
            $ids = array_column($this->descendants(collect($config['categories']), [(int) $filters['category_id']]), 'id');
        }
        $query = $this->selection($ids);
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                foreach (['item_code', 'item_name', 'spec', 'model', 'material_grade'] as $field) $q->orWhere('erp_items.'.$field, 'like', '%'.$keyword.'%');
            });
        }
        $page = $query->paginate(max(1, min(50, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        return ['list' => $page->getCollection()->map(fn ($item) => $this->option($item))->all(), 'total' => $page->total(),
            'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }

    private function issues(MfgWorkOrder $wo, ?MfgWorkOrderOperation $op = null): Builder
    {
        return MfgMaterialIssue::query()->where('work_order_id', $wo->id)
            ->when($op, fn ($q) => $q->where('work_order_operation_id', $op->id))
            ->where('issue_lines->[0]->mode', 'actual_report');
    }

    public function assertForCompletion(MfgWorkOrder $wo, MfgWorkOrderOperation $op): bool
    {
        $config = $this->configForOperation($wo, $op);
        if ($config['required_before_complete'] && !$this->issues($wo, $op)->where('issue_lines->[0]->status', 'active')
            ->whereNotNull('inventory_transaction_id')->lockForUpdate()->first(['id'])) {
            $this->fail('actual_material_required', '本道工序要求完工前至少登记 1 项实耗材料，请先登记实耗后再报完工。');
        }
        return $config['enabled'];
    }

    public function record(int $opId, array $data, object $actor): MfgMaterialIssue
    {
        $data = validator($data, [
            'item_id' => 'required|integer|min:1', 'qty' => 'required|numeric|decimal:0,4|min:0.0001|max:1000000',
            'remark' => 'nullable|string|max:500', 'client_command_id' => 'required|string|max:120',
        ])->validate();
        return DB::transaction(function () use ($opId, $data, $actor) {
            [$wo, $op, $order] = $this->locks->lockTask($opId);
            $config = $this->checkRecord($wo, $op, $actor);
            $command = trim($data['client_command_id']);
            $qty = number_format((float) $data['qty'], 4, '.', '');
            $remark = trim((string) ($data['remark'] ?? ''));
            $actorId = (int) $this->actorId($actor);

            // 工序锁将同一任务的请求串行化。必须当前读，撤销后的重试也不能生成第二次出库。
            $prior = $this->issues($wo, $op)->where('issue_lines->[0]->client_command_id', $command)->lockForUpdate()->first();
            if ($prior) {
                $line = $prior->issue_lines[0];
                if ((int) $prior->operator_legacy_id !== $actorId || (int) $line['component_item_id'] !== (int) $data['item_id']
                    || bccomp((string) $line['qty'], $qty, 4) !== 0 || (string) $prior->remark !== $remark) {
                    $this->fail('command_conflict', '同一登记请求的内容已变化，请刷新后重新登记。', 409);
                }
                if ($line['status'] !== 'active') $this->fail('already_revoked', '该笔登记已撤销，请重新登记。');
                return $prior;
            }
            if ($order?->order_status === 'cancelled' && !$wo->started_at) $this->fail('order_cancelled', '销售订单已取消，不能登记实耗。');
            // 工序级共同耗材按登记时仍可生产的台号归集，已入库台不得再次分摊。
            $unitIds = $this->unitIds($wo);
            if (!$unitIds) $this->fail('no_unit', '本工单没有可登记实耗的生产编号。');
            $item = $this->eligible($config['category_ids'])->lockForUpdate()->find($data['item_id']);
            if (!$item) $this->fail('material_invalid', '物料不在本道允许的分类内，或已停用、为虚拟件、不可用于生产。');
            if ($reason = $this->quantityRestriction($item)) $this->fail('quantity_unsupported', $reason);
            $unit = $item->unit()->where('status', 'enabled')->sharedLock()->value('unit_name');
            if (!$unit) $this->fail('unit_invalid', '物料计量单位未启用，请联系仓库核对。');
            [$picks, $short] = $this->materials->freeStockPicks($item, (float) $qty);
            if ($short > 0) {
                $available = round((float) $qty - $short, 4);
                $requested = (float) $qty;
                throw new WorkOrderDomainException('stock_short',
                    "「{$item->item_name}」当前可用库存仅 {$available} {$unit}，不足本次登记的 {$requested} {$unit}，请先联系仓库办理入库后再登记。",
                    422, ['available_qty' => $available, 'short_qty' => $short, 'unit_name' => $unit]);
            }
            // material_id 留空，不能把现场用量计入某一条 BOM 的已领数或允许再次走普通退料。
            $line = [
                'mode' => 'actual_report', 'status' => 'active', 'client_command_id' => $command, 'material_id' => null,
                'unit_ids' => $unitIds, 'component_item_id' => (int) $item->id, 'component_item_code' => $item->item_code,
                'component_item_name' => $item->item_name, 'spec' => $item->spec, 'model' => $item->model,
                'material_grade' => $item->material_grade, 'unit_name' => $unit, 'qty' => $qty, 'picks' => $picks,
            ];
            $issue = MfgMaterialIssue::create([
                'issue_no' => $this->numbers->next('material_issue', 'MI'), 'work_order_id' => $wo->id,
                'work_order_operation_id' => $op->id, 'unit_qty' => count($unitIds), 'issue_lines' => [$line],
                'operator_legacy_id' => $actorId, 'operator_name' => $this->actorName($actor), 'remark' => $remark === '' ? null : $remark,
            ]);
            $allocations = array_map(fn ($pick) => $pick + ['item_id' => (int) $item->id, 'serial_ids' => []], $picks);
            $this->inventory->postProductionMaterialIssue($issue, $wo, $allocations, $actorId);
            app(DispositionMaterialService::class)->refreshWorkOrder($wo);
            $this->log($wo, $op, $issue, $actor, false);
            return $issue;
        }, 5);
    }

    private function unitIds(MfgWorkOrder $wo): array
    {
        $lock = DB::transactionLevel() > 0;
        $blocked = CancellationProductionDisposition::query()->where('work_order_id', $wo->id)->whereNull('resolved_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('work_order_unit_id');
        if ($blocked->containsStrict(null)) return [];
        return MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->whereNotIn('id', $blocked)
            ->whereNotIn('status', ['stored', 'pending_receipt', 'completed', 'scrapped', 'cancelled'])->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function revokeAuthority(MfgWorkOrderOperation $op, object $actor): bool
    {
        return $this->auth->isSuperAdmin($actor) || in_array('production.work_order.edit', $this->auth->permissionCodes($actor), true)
            || MfgTaskParticipant::query()->where('work_order_operation_id', $op->id)->where('is_active', true)
                ->where('employee_legacy_id', $this->actorId($actor))->where('role', 'owner')
                ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['id']) !== null;
    }

    /** 已冻结到订单变更处置的份额不能被整笔冲回，否则成本会在处置和仓库重复出现。 */
    private function frozenIssues(MfgWorkOrder $wo): array
    {
        return CancellationProductionDisposition::query()->where('work_order_id', $wo->id)->whereNotNull('material_allocation_snapshot')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['material_allocation_snapshot'])
            ->flatMap(fn ($d) => collect($d->material_allocation_snapshot['sources'] ?? [])->where('kind', 'issue')->pluck('issue_id'))
            ->map(fn ($id) => (int) $id)->all();
    }

    public function revoke(int $opId, int $issueId, object $actor): MfgMaterialIssue
    {
        return DB::transaction(function () use ($opId, $issueId, $actor) {
            [$wo, $op] = $this->locks->lockTask($opId);
            $this->assertOpen($wo, $op);
            if ((float) $wo->stored_qty > 0) $this->fail('already_stored', '工单已有入库，不能撤销现场实耗。');
            $issue = $this->issues($wo, $op)->lockForUpdate()->find($issueId);
            if (!$issue) $this->fail('issue_invalid', '该记录不属于本道工序的现场实耗。');
            $actorId = (int) $this->actorId($actor);
            if (!$actorId || ((int) $issue->operator_legacy_id !== $actorId && !$this->revokeAuthority($op, $actor))) {
                $this->fail('permission_denied', '仅原登记人、本道工序主责或工单管理员可以撤销实耗。', 403);
            }
            $line = $issue->issue_lines[0];
            if ($line['status'] !== 'active') $this->fail('already_revoked', '该笔实耗已撤销，不能重复撤销。');
            if (in_array($issueId, $this->frozenIssues($wo), true)) $this->fail('issue_frozen', '该笔实耗已参与订单变更处置，不能重复冲回。');
            $reversal = $this->inventory->reverseActualMaterialIssue($issue, $wo, $actorId);
            $line['status'] = 'revoked';
            $line['revoked_at'] = now()->toDateTimeString();
            $line['revoked_by'] = $actorId;
            $line['reversal_transaction_id'] = $reversal->id;
            $line['original_cost_amount'] = $issue->cost_amount;
            $issue->update(['issue_lines' => [$line], 'cost_amount' => '0.0000']);
            $this->log($wo, $op, $issue, $actor, true);
            return $issue;
        }, 5);
    }

    private function log(MfgWorkOrder $wo, MfgWorkOrderOperation $op, MfgMaterialIssue $issue, object $actor, bool $revoked): void
    {
        $line = $issue->issue_lines[0];
        $label = $revoked ? '撤销现场实耗' : '登记现场实耗';
        $this->audit->log($wo, $revoked ? 'actual_material_revoked' : 'actual_material_reported', $wo->status, $wo->status,
            $op->operation_name.$label.'：'.$line['component_item_name'].' '.(float) $line['qty'].' '.$line['unit_name'].'（'.$issue->issue_no.'）',
            $actor, ['operation_id' => $op->id, 'issue_id' => $issue->id, 'inventory_transaction_id' => $issue->inventory_transaction_id,
                'reversal_transaction_id' => $line['reversal_transaction_id'] ?? null, 'client_command_id' => $line['client_command_id']]);
    }

    public function records(MfgWorkOrder $wo, ?MfgWorkOrderOperation $op = null, ?object $actor = null): array
    {
        $issues = $this->issues($wo, $op)->where('issue_lines->[0]->status', 'active')->orderByDesc('id')->get();
        if ($issues->isEmpty()) return [];
        $editable = $actor && $op && $this->open($wo, $op) && (float) $wo->stored_qty === 0.0
            && ($this->auth->isSuperAdmin($actor) || array_intersect(['production.task.execute', 'production.work_order.edit'], $this->auth->permissionCodes($actor)));
        $manage = $editable && $this->revokeAuthority($op, $actor);
        $frozen = $editable ? $this->frozenIssues($wo) : [];
        $names = $wo->operations->pluck('operation_name', 'id');
        $rows = [];
        foreach ($issues as $issue) {
            $line = $issue->issue_lines[0];
            $rows[] = [
                'id' => $issue->id, 'operation_name' => $names[$issue->work_order_operation_id] ?? null,
                'item_id' => $line['component_item_id'], 'item_code' => $line['component_item_code'], 'item_name' => $line['component_item_name'],
                'spec' => $line['spec'], 'model' => $line['model'], 'material_grade' => $line['material_grade'],
                'qty' => (float) $line['qty'], 'unit_name' => $line['unit_name'], 'operator_name' => $issue->operator_name,
                'created_at' => $issue->created_at?->toDateTimeString(), 'remark' => $issue->remark,
                'can_revoke' => $editable && !in_array((int) $issue->id, $frozen, true)
                    && ($manage || (int) $issue->operator_legacy_id === $this->actorId($actor)),
            ];
        }
        return $rows;
    }

    /** 普通一键自领不能再次按 BOM 扣除现场申报用料。原配送签收和退料仍按真实单据办理。 */
    public function referenceIds(array $config, Collection $materials): array
    {
        if (!$config['enabled'] || $materials->isEmpty()) return [];
        $ids = $this->eligible($config['category_ids'])->whereIn('id', $materials->pluck('component_item_id')->unique())
            ->get()->reject(fn ($item) => $this->quantityRestriction($item))->keyBy('id');
        return $materials->filter(fn ($m) => MaterialIssueService::isCutting($m) || $ids->has($m->component_item_id))->pluck('id')->all();
    }

    public function taskReport(MfgWorkOrder $wo, MfgWorkOrderOperation $op, object $actor, Collection $materials): array
    {
        $config = $this->configForOperation($wo, $op);
        $canRecord = $config['enabled'] && $this->open($wo, $op) && $this->canHandle($op, $actor) && $this->unitIds($wo);
        $suggestions = [];
        if ($canRecord && $materials->isNotEmpty()) {
            $suggestions = $this->selection($config['category_ids'])->whereIn('erp_items.id', $materials->pluck('component_item_id')->unique())
                ->limit(10)->get()->map(fn ($item) => $this->option($item))->all();
        }
        return $config + ['can_record' => $canRecord, 'bom_suggestions' => $suggestions, 'records' => $this->records($wo, $op, $actor)];
    }
}
