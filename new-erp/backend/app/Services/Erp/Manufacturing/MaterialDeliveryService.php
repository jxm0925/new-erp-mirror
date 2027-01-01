<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\Item;
use App\Models\Erp\MfgMaterialDelivery;
use App\Models\Erp\MfgMaterialIssue;
use App\Models\Erp\MfgMaterialReturn;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\OrderTemporaryBomService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * 仓库配料配送：库管按工序配料（按先入先用给出拣货库位/批次/编号，不扣库存）→ 发出（扣库存、记已领、编号登记到设备）
 * → 车间核对实物签收；签收前这批料不能开工。车间拒收后库管重新送达或整单收回入库。
 * 按单选料和按需求配送均可领用数量管理的板管材；逐张实物仍按开料来源跟踪。车间自领扣掉仓库正在配的量。
 * 配好即在生产内部占住拣货来源（库存行数量和编号），其他收料、配料不再分到；发出严格按原拣货单过账，来源失效须“重新拣货”。
 */
final class MaterialDeliveryService
{
    use ProductionActor;

    private const EPS = 0.00001;
    public const STATUS_LABELS = ['prepared' => '待发出', 'dispatched' => '待签收', 'signed' => '已签收', 'rejected' => '拒收待处理',
        'recalled' => '已收回', 'cancelled' => '已取消'];
    private const OPEN_WO = ['released', 'in_progress', 'paused'];
    private const STORED_WARNING = '本次补料含已入库设备，请复核暂估入库成本。已过账的入库成本保持不变。';
    public const NOT_DELIVERED = ['workstation_stock', 'no_per_order_delivery'];

    public function __construct(
        private readonly MaterialIssueService $issues,
        private readonly MaterialReturnService $returns,
        private readonly WorkOrderService $workOrders,
        private readonly DocumentNumberService $numbers,
        private readonly OrderTemporaryBomService $temporaryBoms,
    ) {}

    /** 本道仓库正在配、还没发出的数量（按物料行）。 */
    public static function preparedQty(int $operationId, ?array $unitIds = null): array { return self::sumLines($operationId, ['prepared'], false, $unitIds); }

    /** 一次读取一道工序的待发按台占用，防止大批量配料为每台每种物料反复查询全部待发单。 */
    public static function preparedByUnit(int $operationId): array
    {
        $out = [];
        foreach (MfgMaterialDelivery::where('work_order_operation_id', $operationId)->where('status', 'prepared')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['work_order_id', 'lines']) as $delivery) {
            foreach ($delivery->lines as $line) {
                $materialId = (int) $line['material_id'];
                $parts = $line['unit_allocations'] ?? [];
                if (! $parts) {
                    $ids = $line['unit_ids'] ?? OrderChangeLaborService::legacyUnitIds((int) $delivery->work_order_id);
                    $parts = array_map(fn ($id) => ['unit_id' => $id, 'qty' => (float) $line['qty'] / count($ids)], $ids);
                }
                foreach ($parts as $part) {
                    $id = (int) $part['unit_id'];
                    $out[$materialId][$id] = round(($out[$materialId][$id] ?? 0) + (float) $part['qty'], 4);
                }
            }
        }
        return $out;
    }

    /** 收回但尚待确认的物料也不在车间，不能在冲减已领前被误当作已签收可加工。 */
    public static function unsignedQty(int $operationId, ?array $unitIds = null): array { return self::sumLines($operationId, ['dispatched', 'rejected'], true, $unitIds); }

    /**
     * 待发出配料单占住的拣货来源：库存行 ID => 数量，编号 ID => true。只算还在生产中的工单；$exceptId 为排除的配料单。
     * @return array{balances: array<int, float>, serials: array<int, bool>}
     */
    public static function holds(?int $exceptId = null): array
    {
        $out = ['balances' => [], 'serials' => []];
        // 等过物料锁后必须当前读；命令事务先前的查询快照不能漏掉刚提交的待配料占用。
        $rows = MfgMaterialDelivery::query()->where('status', 'prepared')->when($exceptId, fn ($q, $v) => $q->where('id', '!=', $v))
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', self::OPEN_WO))->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['id', 'lines']);
        foreach ($rows as $d) foreach ((array) $d->lines as $l) foreach ((array) ($l['picks'] ?? []) as $p) {
            $out['balances'][(int) $p['balance_id']] = round(($out['balances'][(int) $p['balance_id']] ?? 0) + (float) $p['qty'], 4);
            foreach ((array) ($p['serial_ids'] ?? []) as $sid) $out['serials'][(int) $sid] = true;
        }
        return $out;
    }

    private static function sumLines(int $operationId, array $statuses, bool $includePendingRecalls = false, ?array $unitIds = null): array
    {
        $out = [];
        // 事务内等过工单/用料锁后必须读最新配送状态，避免旧快照漏掉并发配料而重复收料。
        foreach (MfgMaterialDelivery::query()->where('work_order_operation_id', $operationId)
            ->where(fn ($q) => $q->whereIn('status', $statuses)->when($includePendingRecalls,
                fn ($w) => $w->orWhere(fn ($r) => $r->where('status', 'recalled')->whereIn('material_return_id', MfgMaterialReturn::query()->where('status', 'pending')->select('id')))))
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get() as $d) {
            $scope = $unitIds ?? CancellationProductionService::productionUnitIds((int) $d->work_order_id);
            foreach ((array) $d->lines as $l) $out[(int) $l['material_id']] = round(($out[(int) $l['material_id']] ?? 0) + self::remainingForUnits($d, $l, $scope), 4);
        }
        return $out;
    }

    private static function remainingForUnits(MfgMaterialDelivery $d, array $line, array $unitIds): float
    {
        $cohort = array_map('intval', $line['unit_ids'] ?? OrderChangeLaborService::legacyUnitIds((int) $d->work_order_id));
        $ratio = DispositionMaterialService::unitRatio($line, $unitIds, $cohort);
        $qty = (float) $line['qty'] * $ratio;
        if ($d->material_issue_id) {
            foreach (DB::table('erp_mfg_material_return_lines as l')->join('erp_mfg_material_returns as r', 'r.id', '=', 'l.return_id')
                ->where('l.issue_id', $d->material_issue_id)->where('l.material_id', $line['material_id'])->where('r.status', 'approved')->get(['l.unit_id', 'l.qty']) as $returned) {
                $qty -= (float) $returned->qty * ($returned->unit_id !== null ? (in_array((int) $returned->unit_id, $unitIds, true) ? 1 : 0) : $ratio);
            }
        }
        return max(0, round($qty, 4));
    }

    public static function hasOpenForUnit(int $workOrderId, int $unitId): bool
    {
        foreach (MfgMaterialDelivery::where('work_order_id', $workOrderId)->where(fn ($q) => $q->whereIn('status', ['dispatched', 'rejected'])
            ->orWhere(fn ($r) => $r->where('status', 'recalled')->whereIn('material_return_id', MfgMaterialReturn::where('status', 'pending')->select('id'))))->get() as $delivery) {
            foreach ($delivery->lines as $line) if (self::remainingForUnits($delivery, $line, [$unitId]) > self::EPS) return true;
        }
        return false;
    }

    public function excludeUnitsFromPrepared(int $workOrderId, array $unitIds, ?object $actor = null): void
    {
        foreach (MfgMaterialDelivery::where('work_order_id', $workOrderId)->where('status', 'prepared')->lockForUpdate()->get() as $delivery) {
            $lines = []; $changed = false;
            foreach ($delivery->lines as $line) {
                $cohort = array_map('intval', $line['unit_ids'] ?? MfgWorkOrderUnit::where('work_order_id', $workOrderId)->where('unit_no', '<=', MfgWorkOrder::whereKey($workOrderId)->value('planned_qty'))->orderBy('unit_no')->pluck('id')->all());
                $remaining = array_values(array_diff($cohort, $unitIds));
                if (count($remaining) === count($cohort)) { $lines[] = $line; continue; }
                $changed = true;
                if (!$remaining) continue;
                $ratio = DispositionMaterialService::unitRatio($line, $remaining, $cohort);
                $allSerials = collect($line['picks'])->flatMap(fn ($p) => $p['serial_ids'] ?? [])->map(fn ($id) => (int) $id)->values()->all();
                $keepSerials = [];
                $slots = [];
                foreach ($line['unit_allocations'] ?? array_map(fn ($id) => ['unit_id' => $id, 'qty' => (float) $line['qty'] / count($cohort)], $cohort) as $allocation)
                    for ($i = 0; $i < (int) floor($allocation['qty']); $i++) $slots[] = (int) $allocation['unit_id'];
                foreach ($allSerials as $index => $serialId) {
                    if (isset($slots[$index]) && in_array($slots[$index], $remaining, true)) $keepSerials[] = $serialId;
                }
                foreach ($line['picks'] as &$pick) {
                    $original = array_map('intval', $pick['serial_ids'] ?? []);
                    $pick['serial_ids'] = array_values(array_intersect($original, $keepSerials));
                    $pick['qty'] = round(((float) $pick['qty'] - count($original)) * $ratio + count($pick['serial_ids']), 4);
                }
                unset($pick);
                $line['picks'] = array_values(array_filter($line['picks'], fn ($p) => $p['qty'] > self::EPS));
                $line['qty'] = round(array_sum(array_column($line['picks'], 'qty')), 4);
                $line['unit_ids'] = $remaining;
                if (isset($line['unit_allocations'])) $line['unit_allocations'] = array_values(array_filter($line['unit_allocations'], fn ($allocation) => in_array((int) $allocation['unit_id'], $remaining, true)));
                if ($line['qty'] > self::EPS) $lines[] = $line;
            }
            if (!$changed) continue;
            $delivery->update(['lines' => $lines, 'unit_qty' => count(collect($lines)->flatMap(fn ($line) => $line['unit_ids'])->unique()),
                'status' => $lines ? 'prepared' : 'cancelled', 'close_remark' => '仅移除订单变更选中的设备，其他设备配料保留']);
            if ($actor) $this->logFor($delivery, 'material_delivery_resized', '移除订单变更选中的设备，保留其他设备配料，请按最新来源核对发出', $actor);
        }
    }

    /** 本道要仓库配送的料。 */
    public function deliverable(MfgWorkOrderOperation $op, bool $lock = false): Collection
    {
        $materials = $this->issues->receivable($op, $lock);
        // 半成品由车间自领，不能因它尚未做好而挡住仓库配送其余物料。
        $semis = Item::query()->whereIn('id', $materials->pluck('component_item_id')->unique())->where('item_type', 'semi_finished')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id')->map(fn ($id) => (int) $id)->all();
        return $materials->reject(fn ($m) => in_array($m->supply_mode, self::NOT_DELIVERED, true)
            || in_array((int) $m->component_item_id, $semis, true))->values();
    }

    public function orderTargets(array $filters): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $query = MfgWorkOrder::query()->from('erp_mfg_work_orders as w')
            ->leftJoin('erp_boms as b', 'b.id', '=', 'w.bom_id')
            // 子工单不一定直接挂销售订单。只用有效父子关系补充搜索与展示，已转备货的历史关联不能再归到原订单。
            ->leftJoin('erp_mfg_work_order_links as l', fn ($join) => $join->on('l.child_work_order_id', '=', 'w.id')
                ->where('w.source_type', 'work_order')->where('l.qty', '>', 0))
            ->leftJoin('erp_mfg_work_orders as p', 'p.id', '=', 'l.parent_work_order_id')
            ->select(['w.id', 'w.work_order_no', 'w.source_type', 'w.sales_order_id', 'w.item_id', 'w.item_name',
                'p.id as parent_work_order_id', 'p.work_order_no as parent_work_order_no',
                'w.product_name', 'w.sku_name', 'w.planned_qty', 'w.unit_name', 'w.bom_id', 'w.bom_no', 'b.bom_type'])
            ->selectRaw("COALESCE(NULLIF(w.sales_order_no, ''), p.sales_order_no) as sales_order_no,
                COALESCE(NULLIF(w.customer_name, ''), p.customer_name) as customer_name")
            ->selectSub(DB::table('erp_mfg_drawings as d')->selectRaw('COUNT(*)')
                ->whereColumn('d.work_order_id', 'w.id')->where('d.status', 'active'), 'drawing_count')
            ->whereIn('w.status', self::OPEN_WO)
            ->when($keyword !== '', fn ($q) => $q->where(fn ($w) => $w->where('w.work_order_no', 'like', "%{$keyword}%")
                ->orWhere('p.work_order_no', 'like', "%{$keyword}%")->orWhere('p.sales_order_no', 'like', "%{$keyword}%")
                ->orWhere('w.sales_order_no', 'like', "%{$keyword}%")->orWhere('w.customer_name', 'like', "%{$keyword}%")
                ->orWhere('p.customer_name', 'like', "%{$keyword}%")
                ->orWhere('w.product_name', 'like', "%{$keyword}%")->orWhere('w.item_name', 'like', "%{$keyword}%")
                ->orWhere('w.sku_name', 'like', "%{$keyword}%")))
            ->with(['operations' => fn ($q) => $q->where('execution_context', 'production')
                ->select(['id', 'work_order_id', 'sequence', 'operation_id', 'operation_name', 'status'])])
            ->orderByDesc('sales_order_no')->orderByRaw('COALESCE(p.id, w.id) DESC')->orderByRaw('p.id IS NOT NULL')->orderBy('w.id');
        return $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)))
            ->through(fn (MfgWorkOrder $wo) => [
                'work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no, 'sales_order_id' => $wo->sales_order_id,
                'source_type' => $wo->source_type,
                'source_label' => match ($wo->source_type) { 'sales_order' => '订单主单', 'work_order' => '半成品子单', 'stock' => '备货工单', default => $wo->source_type },
                'parent_work_order_id' => $wo->parent_work_order_id, 'parent_work_order_no' => $wo->parent_work_order_no,
                'drawing_count' => (int) $wo->drawing_count,
                'sales_order_no' => $wo->sales_order_no, 'customer_name' => $wo->customer_name, 'item_id' => (int) $wo->item_id,
                'item_name' => $wo->item_name, 'product_name' => $wo->product_name, 'sku_name' => $wo->sku_name,
                'planned_qty' => (float) $wo->planned_qty, 'unit_name' => $wo->unit_name, 'bom_id' => $wo->bom_id,
                'bom_no' => $wo->bom_no, 'bom_type' => $wo->bom_type, 'has_bom' => $wo->bom_id !== null,
                'operations' => $wo->operations->map(fn ($op) => $op->only(['id', 'sequence', 'operation_id', 'operation_name', 'status']))->values()->all(),
            ])->toArray();
    }

    /** 选择和提交必须同一口径。是否可作生产产出不能用于过滤采购原料，实物则必须另走带实物身份的开料出库。 */
    private function adHocItems(?int $excludeItemId): Builder
    {
        return Item::query()->with('unit:id,unit_name')->where('status', 'enabled')->where('management_scope', 'factory')
            ->where('is_stock_item', true)->whereNotIn('item_type', ['service', 'office_consumable'])
            ->where('manufacturing_strategy', '!=', 'phantom')->where('material_management_mode', 'quantity')
            ->whereHas('unit', fn ($q) => $q->where('status', 'enabled'))
            ->when($excludeItemId, fn ($q) => $q->whereKeyNot($excludeItemId));
    }

    public function itemOptions(array $filters): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $page = $this->adHocItems(isset($filters['exclude_item_id']) ? (int) $filters['exclude_item_id'] : null)
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($keyword !== '', fn ($q) => $q->where(fn ($w) => $w->where('item_code', 'like', "%{$keyword}%")
                ->orWhere('item_name', 'like', "%{$keyword}%")->orWhere('model', 'like', "%{$keyword}%")->orWhere('spec', 'like', "%{$keyword}%")))
            ->orderBy('item_code')->orderBy('id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $available = $this->issues->itemAvailability($page->getCollection());
        return $page->through(fn (Item $item) => [
            'id' => (int) $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name,
            'model' => $item->model, 'spec' => $item->spec, 'unit_id' => (int) $item->unit_id, 'unit_name' => $item->unit->unit_name,
            'cutting_mode' => $item->cuttingMode(), 'serial_tracking_mode' => $item->serialTrackingMode(),
            'available_qty' => $available[$item->id] ?? 0.0,
        ])->toArray();
    }

    /** 待配料：已下达未结束工单的车间工序，还有专单配送的料没领、也没在配。车间已有设备在等的排前面。 */
    public function pending(array $filters): array
    {
        $rows = $this->pendingRows($filters);
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 10)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        return ['data' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'current_page' => $page, 'per_page' => $perPage];
    }

    /** Workbench discovery reuses the exact pending-material calculation used by the PC list. */
    public function pendingRows(array $filters = []): array
    {
        $opIds = DB::table('erp_mfg_work_order_materials as m')->join('erp_mfg_work_orders as w', 'w.id', '=', 'm.work_order_id')
            ->join('erp_mfg_work_order_operations as o', 'o.id', '=', 'm.work_order_operation_id')
            ->whereIn('w.status', self::OPEN_WO)->where('o.execution_context', 'production')->where('m.participates_in_kitting', true)
            ->whereColumn('m.required_qty', '>', 'm.issued_qty')
            ->where(fn ($q) => $q->whereNull('m.supply_mode')->orWhereNotIn('m.supply_mode', self::NOT_DELIVERED))
            // 半成品由车间自领，按实物管理的板材／管材走开料；其余数量料可以配送。
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('erp_items as i')->whereColumn('i.id', 'm.component_item_id')
                ->where(fn ($i) => $i->where('i.material_management_mode', 'physical')->orWhere('i.item_type', 'semi_finished')))
            ->distinct()->pluck('m.work_order_operation_id');
        $ops = MfgWorkOrderOperation::query()->whereIn('id', $opIds->all() ?: [0])->get();
        $wos = MfgWorkOrder::query()->whereIn('id', $ops->pluck('work_order_id')->unique()->all() ?: [0])->get()->keyBy('id');
        $rows = [];
        foreach ($ops as $op) {
            $wo = $wos->get($op->work_order_id);
            if (! $wo) continue;
            $prepared = self::preparedQty((int) $op->id);
            $lines = [];
            $covered = (float) $wo->planned_qty;
            $expected = $this->issues->expectedUnits($op, $wo);
            $eligible = null;
            $preparedUnits = null;
            foreach ($this->deliverable($op) as $m) {
                if (MaterialIssueService::isCutting($m) || ! empty($wo->bom_snapshot['delivery_extra_qty'][$m->id])) {
                    $eligible ??= MfgWorkOrderUnit::whereIn('id', CancellationProductionService::productionUnitIds((int) $wo->id))
                        ->whereNotIn('status', ['stored', 'pending_receipt', 'completed'])->orderBy('unit_no')->pluck('id')->all();
                    $preparedUnits ??= self::preparedByUnit((int) $op->id);
                    $left = round(array_sum($this->issues->remainingByUnit($m, $wo, $eligible, $preparedUnits[$m->id] ?? [])), 4);
                } else {
                    $left = round($this->issues->neededFor($m, $wo, $expected) - (float) $m->issued_qty - (float) ($prepared[$m->id] ?? 0), 4);
                }
                if ($left <= self::EPS) continue;
                $covered = min($covered, $this->issues->coveredUnits($m, $wo, (float) ($prepared[$m->id] ?? 0)));
                $lines[] = ['material_id' => (int) $m->id, 'component_item_name' => $m->component_item_name, 'unit_name' => $m->unit_name, 'qty' => $left];
            }
            if (! $lines) continue;
            $waiting = MfgWorkOrderUnit::query()->where('current_operation_id', $op->id)->whereIn('status', TaskService::SELECTABLE)->count();
            $rows[] = ['work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no, 'item_name' => $wo->product_name ?: $wo->item_name,
                'status_label' => WorkOrderQueryService::STATUS_LABELS[$wo->status] ?? $wo->status, 'is_urgent' => (bool) $wo->is_urgent, 'priority' => (int) ($wo->priority ?: 3), 'priority_label' => \App\Services\Erp\SalesOrderPriorityService::label((int) ($wo->priority ?: 3)),
                'planned_start_date' => $wo->planned_start_date?->toDateString(), 'planned_qty' => (float) $wo->planned_qty,
                'operation_id' => (int) $op->id, 'operation_name' => $op->operation_name, 'sequence' => (int) $op->sequence,
                'covered_units' => $covered, 'waiting_units' => $waiting, 'prepared' => (bool) $prepared, 'lines' => $lines,
                'summary' => collect($lines)->map(fn ($l) => $l['component_item_name'].' '.$this->num($l['qty']).($l['unit_name'] ?: ''))->implode('、')];
        }
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') $rows = array_values(array_filter($rows, fn ($r) => str_contains($r['work_order_no'], $keyword) || str_contains((string) $r['item_name'], $keyword)
            || str_contains($r['operation_name'], $keyword) || str_contains($r['summary'], $keyword)));
        usort($rows, fn ($a, $b) => [$b['waiting_units'] > 0 ? 1 : 0, $a['priority'], $a['work_order_id'], $a['sequence']]
            <=> [$a['waiting_units'] > 0 ? 1 : 0, $b['priority'], $b['work_order_id'], $b['sequence']]);
        return $rows;
    }

    public static function selectionRules(string $identity = 'material_id'): array
    {
        return ['selections' => 'sometimes|array|max:1000', "selections.*.{$identity}" => 'required|integer|min:1|distinct',
            'selections.*.picks' => 'required|array|min:1|max:1000', 'selections.*.picks.*.balance_id' => 'required|integer|min:1',
            'selections.*.picks.*.qty' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'selections.*.picks.*.serial_ids' => 'sometimes|array|max:1000', 'selections.*.picks.*.serial_ids.*' => 'required|integer|min:1'];
    }

    public static function adHocRules(): array
    {
        return [
            'lines' => 'required|array|min:1|max:100', 'lines.*.item_id' => 'required|integer|min:1|distinct',
            'lines.*.qty' => 'required|numeric|min:0.0001|max:100000000|decimal:0,4',
            'unit_ids' => 'nullable|array|min:1|max:1000', 'unit_ids.*' => 'required|integer|min:1|distinct',
        ] + self::selectionRules('item_id');
    }

    public function adHocPreview(int $workOrderId, int $operationId, array $lines, array $selections = [], ?array $unitIds = null): array
    {
        [$wo, $op] = $this->context($workOrderId, $operationId, false);
        [$preview] = $this->adHocPlan($wo, $op, $lines, $selections, $unitIds, false);
        return $preview;
    }

    public function adHocPrepare(int $workOrderId, int $operationId, array $lines, object $actor, ?string $remark = null,
        bool $dispatch = false, ?string $expectedSourceRevision = null, array $selections = [], ?array $unitIds = null): array
    {
        return DB::transaction(function () use ($workOrderId, $operationId, $lines, $actor, $remark, $dispatch, $expectedSourceRevision, $selections, $unitIds) {
            [$wo, $op] = $this->context($workOrderId, $operationId, true);
            [$plan, $materials] = $this->adHocPlan($wo, $op, $lines, $selections, $unitIds, true);
            if ($plan['short']) $this->fail('stock_short', '可用库存不足：'.implode('、', $plan['short']).'。');
            if ($expectedSourceRevision !== null && ! hash_equals($plan['source_revision'], $expectedSourceRevision)) {
                $this->fail('delivery_source_changed', '工单、用料或拣货来源已经变化，请重新预览。', 409);
            }
            $picked = [];
            $extra = $wo->bom_snapshot['delivery_extra_qty'] ?? [];
            $prepared = self::preparedByUnit((int) $op->id);
            foreach ($plan['lines'] as &$line) {
                $material = $materials->get($line['item_id']);
                $picked[] = $this->applyAdHocDemand($wo, $material, $line, $extra, $prepared[$material->id] ?? []);
            }
            unset($line);
            // 取消配料只释放拣货占用。用料仍属于这些设备，重配、退料再领都不能扩散至其他台号。
            if ($extra) $wo->bom_snapshot = array_replace((array) $wo->bom_snapshot, ['delivery_extra_qty' => $extra]);
            $bom = $this->temporaryBoms->syncFromMaterialDelivery($wo, $op, $picked, $plan['target_units'], $actor);
            $delivery = $this->savePrepared($wo, $op, $plan['lines'], $remark, $actor);
            $this->workOrders->log($wo, 'material_delivery_prepared', $wo->status, $wo->status,
                "按订单选料配料并同步临时 BOM {$bom['bom_no']}，{$op->operation_name}（{$delivery->delivery_no}）：".$this->summary($plan['lines']),
                $actor, ['delivery_id' => $delivery->id, 'temporary_bom' => $bom, 'unit_ids' => $plan['unit_ids'], 'warnings' => $plan['warnings']]);
            if ($dispatch) $delivery = $this->postPrepared($delivery, $wo, $op, $actor);
            return $this->row($delivery) + ['target_units' => $plan['target_units'], 'unit_ids' => $plan['unit_ids'], 'temporary_bom' => $bom];
        }, 5);
    }

    /** 预览只构造内存用料行；提交在工单、用料、物料及可用余额锁内重新计算，校验成功前不写入。 */
    private function adHocPlan(MfgWorkOrder $wo, MfgWorkOrderOperation $op, array $lines, array $selections, ?array $unitIds, bool $lock): array
    {
        Validator::make(['lines' => $lines, 'selections' => $selections, 'unit_ids' => $unitIds], self::adHocRules())->validate();
        $requests = collect($lines)->keyBy(fn ($line) => (int) $line['item_id'])->sortKeys();
        $manual = collect($selections)->keyBy(fn ($selection) => (int) $selection['item_id']);
        if ($manual->keys()->diff($requests->keys())->isNotEmpty()) $this->fail('material_invalid', '指定拣货来源的物料必须在本次配料清单中。');
        $materials = MfgWorkOrderMaterial::where('work_order_id', $wo->id)->where('work_order_operation_id', $op->id)
            ->whereIn('component_item_id', $requests->keys())->orderByDesc('participates_in_kitting')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->unique('component_item_id')->keyBy('component_item_id');
        $items = $this->adHocItems((int) $wo->item_id)->whereIn('id', $requests->keys())->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        if ($items->count() !== $requests->count()) $this->fail('material_invalid', '请选择可领用的工厂库存物料，不能领用本工单产出物料自身。');
        [$scope, $warnings] = $this->adHocScope($wo, $unitIds, $lock);
        $prepared = self::preparedQty((int) $op->id);
        $rows = []; $short = [];
        $allocated = ['balances' => [], 'serials' => []];
        foreach ($requests as $id => $request) {
            $item = $items->get($id);
            $qty = round((float) $request['qty'], 4);
            $unitQty = round($qty / count($scope), 4);
            if ($unitQty <= 0) $this->fail('quantity_invalid', $item->item_name.' 单台用量不足 0.0001，请减少本次设备数。');
            if (! $materials->has($id)) {
                $materials->put($id, new MfgWorkOrderMaterial([
                    'work_order_id' => $wo->id, 'work_order_operation_id' => $op->id, 'component_item_id' => $id,
                    'component_item_code' => $item->item_code, 'component_item_name' => $item->item_name, 'unit_name' => $item->unit->unit_name,
                    'unit_qty' => $unitQty, 'qty_ratio' => 1, 'issued_qty' => 0, 'required_qty' => 0,
                    'participates_in_kitting' => true, 'cutting_mode' => $item->cuttingMode(),
                ]));
            }
            $m = $materials->get($id);
            $available = $this->issues->deliveryAvailability($m, $wo);
            if ($lock && $qty > array_sum($available) + self::EPS) {
                $this->fail('stock_short', $item->item_name.' 可用库存不足，请核对待发占用和本次配料数量。');
            }
            [$picks, $left] = $this->pick($m, $wo, $qty, $manual->get($id), $lock, $allocated);
            self::holdPlan($allocated, $picks);
            if ($left > self::EPS) $short[] = $item->item_name.' 要 '.$this->num($qty).'，可用 '.$this->num($qty - $left).$m->unit_name;
            $allocations = $this->splitAllocation($qty, $scope, $picks);
            $rows[] = $this->lineOf($m, $qty, $picks, $available) + [
                'ad_hoc' => true, 'warnings' => $warnings, 'item_id' => $id, 'unit_ids' => array_column($allocations, 'unit_id'), 'unit_allocations' => $allocations,
                'short_qty' => round($left, 4), 'available_qty' => round(array_sum($available), 4),
                'required_qty' => (float) $m->required_qty, 'issued_qty' => (float) $m->issued_qty, 'prepared_qty' => (float) ($prepared[$m->id] ?? 0),
                'serial_tracking_mode' => $item->serialTrackingMode(), 'cutting_mode' => $item->cuttingMode(), 'spec' => $item->spec,
            ];
        }
        app(UnitComponentService::class)->adHocSerialTargets($wo, $rows, $lock);
        // 新增行尚无工单用料 ID。版本同时覆盖物料身份、工单版本和设备范围，不能把其他物料/工序的预览拿来提交。
        $demands = array_map(fn ($row) => [$row['item_id'], $row['required_qty'], $row['issued_qty'], $row['prepared_qty']], $rows);
        $revision = hash('sha256', json_encode([$wo->id, $wo->business_version, $wo->bom_id, $op->id, $demands, $scope, $warnings,
            self::sourceRevision($rows)], JSON_THROW_ON_ERROR));
        return [[
            'work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no, 'sales_order_no' => $wo->sales_order_no,
            'operation_id' => (int) $op->id, 'operation_name' => $op->operation_name, 'planned_qty' => (float) $wo->planned_qty,
            'target_units' => count($scope), 'unit_ids' => $scope, 'warnings' => $warnings, 'lines' => $rows, 'short' => $short,
            'source_revision' => $revision, 'temporary_bom' => $this->temporaryBoms->preview($wo),
        ], $materials];
    }

    private function adHocScope(MfgWorkOrder $wo, ?array $requested, bool $lock): array
    {
        $units = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereNotIn('status', ['cancelled', 'scrapped'])
            ->orderBy('unit_no')->when($lock, fn ($q) => $q->lockForUpdate())->get(['id', 'serial_no', 'status']);
        $eligible = $units->pluck('id')->map(fn ($id) => (int) $id)->all();
        $scope = $requested === null ? $eligible : array_values(array_intersect($eligible, array_map('intval', $requested)));
        if (! $scope || ($requested !== null && count($requested) !== count($scope))) {
            $this->fail('unit_invalid', '请选择本工单未取消、未报废的设备。');
        }
        CancellationProductionService::assertProductionAllowed((int) $wo->id, $scope);
        return [$scope, $units->whereIn('id', $scope)->contains('status', 'stored') ? [self::STORED_WARNING] : []];
    }

    /** 追溯编号必须整件归台。其余数量按万分位分摊尾差，所有分配合计严格等于本次领用量。 */
    private function splitAllocation(float $qty, array $scope, array $picks): array
    {
        $serials = array_sum(array_map(fn ($pick) => count($pick['serial_ids'] ?? []), $picks));
        $loose = (int) round($qty * 10000) - $serials * 10000;
        $count = count($scope);
        $allocations = [];
        foreach ($scope as $index => $id) {
            $whole = intdiv($serials, $count) + (int) ($index < $serials % $count);
            $share = intdiv($loose, $count) + (int) ($index < $loose % $count);
            if ($whole || $share) $allocations[] = ['unit_id' => $id, 'qty' => $whole + $share / 10000];
        }
        return $allocations;
    }

    /** 先消耗该台原有未领定额，只把超额部分增补到该台；用料行总需求始终覆盖已领、待发及本次数量。 */
    private function applyAdHocDemand(MfgWorkOrder $wo, MfgWorkOrderMaterial $m, array &$line, array &$extra, array $prepared): array
    {
        $new = ! $m->exists;
        $data = ['item_id' => $line['item_id'], 'qty' => $line['qty'], 'is_new' => $new,
            'previous_required_qty' => (float) $m->required_qty, 'previous_unit_qty' => $new ? 0.0 : (float) $m->unit_qty];
        $increase = [];
        $remaining = $new ? [] : $this->issues->remainingByUnit($m, $wo, $line['unit_ids'], $prepared);
        foreach ($line['unit_allocations'] as $part) {
            $id = $part['unit_id'];
            $delta = round($part['qty'] - ($remaining[$id] ?? 0), 4);
            if ($delta > self::EPS) $increase[$id] = $delta;
        }
        $m->required_qty = round(max((float) $m->required_qty + array_sum($increase), (float) $m->issued_qty + $line['prepared_qty'] + $line['qty']), 4);
        $m->save();
        foreach ($increase as $id => $qty) $extra[$m->id][$id] = round(($extra[$m->id][$id] ?? 0) + $qty, 4);
        $line['material_id'] = (int) $m->id;
        $line['required_qty'] = (float) $m->required_qty;
        return $data + ['material_id' => (int) $m->id];
    }

    /** 配料预览：这次配到第几台、每种料从哪个库位拿多少（不扣库存）。 */
    public function preview(int $workOrderId, int $operationId, ?int $units, array $selections = [], ?array $unitIds = null): array
    {
        [$wo, $op] = $this->context($workOrderId, $operationId, false);
        [$lines, $short, $done, $target, $scope] = $this->buildPlan($wo, $op, $units, false, $selections, $unitIds);
        return ['work_order_no' => $wo->work_order_no, 'operation_name' => $op->operation_name, 'planned_qty' => (float) $wo->planned_qty,
            'covered_units' => $done, 'target_units' => $target, 'unit_ids' => $scope, 'lines' => $lines, 'short' => $short, 'source_revision' => self::sourceRevision($lines)];
    }

    /** 仓库只申请本次配料实际缺少的外购件；全厂分配后的本单剩余缺口负责扣掉采购在途。 */
    public function shortagePurchasePreview(int $workOrderId, int $operationId, ?int $units, array $selections = [], bool $lock = false, ?array $unitIds = null): array
    {
        [$wo, $op] = $this->context($workOrderId, $operationId, $lock);
        if ($lock) CancellationProductionService::assertProductionAllowed((int) $wo->id);
        [$lines] = $this->buildPlan($wo, $op, $units, $lock, $selections, $unitIds);
        $short = collect($lines)->where('short_qty', '>', self::EPS)->groupBy('component_item_id');
        $shortages = app(ShortageService::class);
        $rows = $shortages->compute($short->keys()->map(fn ($id) => (int) $id)->all());
        $units = $shortages->purchaseUnits(array_keys($rows));
        $out = [];
        foreach ($short as $itemId => $materials) {
            $row = $rows[$itemId] ?? null;
            $demand = collect($row['work_orders'] ?? [])->firstWhere('id', $workOrderId);
            // shortcut: 在途只归属工单，跨页面同工序去重需补工序级采购归属；不能把其他工序的在途全部抵到本道。
            $qty = round(min($materials->sum('short_qty'), (float) ($demand['shortage_qty'] ?? 0)), 4);
            if ($qty <= self::EPS) continue;
            $unit = collect($units[$itemId] ?? [])->firstWhere('is_base', true);
            if (! $unit) $this->fail('unit_invalid', $row['item_name'].' 未维护有效的库存单位，请先补齐物料档案。');
            $out[] = ['item_id' => (int) $itemId, 'qty' => $qty, 'purchase_unit_id' => (int) $unit['unit_id'],
                'name' => $row['item_name'], 'unit' => $unit['unit_name'], 'transit' => (float) ($demand['transit_qty'] ?? 0)];
        }
        return ['lines' => $out];
    }

    public function candidates(int $workOrderId, int $operationId, array $filters): array
    {
        [$wo, $op] = $this->context($workOrderId, $operationId, false);
        // 按订单选择的新料在预览阶段还没有工单用料 ID，按物料查询时也须走提交所用的资格限制。
        if (! isset($filters['material_id']) && isset($filters['item_id'])) {
            $item = $this->adHocItems((int) $wo->item_id)->find($filters['item_id']);
            if (! $item) $this->fail('material_invalid', '请选择可领用的工厂物料。');
            $material = new MfgWorkOrderMaterial(['component_item_id' => $item->id, 'component_item_name' => $item->item_name,
                'component_item_code' => $item->item_code, 'unit_name' => $item->unit->unit_name]);
            return $this->issues->deliveryCandidates($material, $wo, $filters);
        }
        $material = $this->deliverable($op)->firstWhere('id', (int) $filters['material_id']);
        if (! $material) $this->fail('material_invalid', '所选物料不在本道配料范围内，请刷新后重选。');
        return $this->issues->deliveryCandidates($material, $wo, $filters);
    }

    /** 版本只含拣货身份与分配事实，排除库位名称、可用量等随查询时点变化的展示字段。 */
    public static function sourceRevision(array $lines): string
    {
        $sources = array_map(function ($line) {
            $picks = array_map(function ($pick) {
                $serials = array_map('intval', (array) ($pick['serial_ids'] ?? []));
                sort($serials, SORT_NUMERIC);
                return ['balance_id' => (int) $pick['balance_id'], 'warehouse_id' => $pick['warehouse_id'] ?? null,
                    'location_id' => $pick['location_id'] ?? null, 'batch_no' => $pick['batch_no'] ?? null,
                    'qty' => number_format((float) $pick['qty'], 4, '.', ''), 'serial_ids' => $serials];
            }, (array) ($line['picks'] ?? []));
            usort($picks, fn ($a, $b) => [$a['balance_id'], $a['qty'], $a['serial_ids']] <=> [$b['balance_id'], $b['qty'], $b['serial_ids']]);
            // MySQL JSON 可能重排对象字段，预览与落库后按同一键序和精度计算。
            $allocations = array_map(fn ($a) => ['unit_id' => (int) ($a['unit_id'] ?? 0),
                'qty' => number_format((float) ($a['qty'] ?? 0), 4, '.', '')], (array) ($line['unit_allocations'] ?? []));
            $source = ['material_id' => (int) $line['material_id'], 'qty' => number_format((float) $line['qty'], 4, '.', ''),
                'unit_ids' => $line['unit_ids'] ?? null, 'unit_allocations' => $allocations, 'picks' => $picks];
            // 按单配料按拣货顺序把编号落到指定设备，换序也需要重新核对。历史配送的版本算法保持不变。
            if (! empty($line['ad_hoc'])) $source['serial_order'] = collect($line['picks'])->flatMap(fn ($p) => $p['serial_ids'] ?? [])->values()->all();
            return $source;
        }, $lines);
        usort($sources, fn ($a, $b) => $a['material_id'] <=> $b['material_id']);
        return hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR));
    }

    /** 仅生成或直接发出共用一个事务。直发的扣库、编号绑定等任一步失败时，待发单和配料日志一起回滚。 */
    public function prepare(int $workOrderId, int $operationId, ?int $units, ?string $remark, object $actor, ?string $expectedSourceRevision = null, array $selections = [], ?array $unitIds = null, bool $dispatch = false): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($workOrderId, $operationId, $units, $remark, $actor, $expectedSourceRevision, $selections, $unitIds, $dispatch) {
            [$wo, $op] = $this->context($workOrderId, $operationId, true);
            CancellationProductionService::assertProductionAllowed((int) $wo->id);
            [$lines, $short, $done, $target, $scope] = $this->buildPlan($wo, $op, $units, true, $selections, $unitIds);
            if ($dispatch || $expectedSourceRevision !== null) $this->assertSourceRevision($lines, $expectedSourceRevision);
            if ($short) $this->fail('stock_short', '库存不够，这次配不了：'.implode('、', $short).'。可以少配几台，或找采购。');
            if (! $lines) $this->fail('nothing_to_deliver', $op->operation_name.'这些设备的料已经收齐或正在配送。');
            $delivery = $this->savePrepared($wo, $op, $lines, $remark, $actor);
            $this->workOrders->log($wo, 'material_delivery_prepared', $wo->status, $wo->status,
                "{$op->operation_name}仓库配料（{$delivery->delivery_no}，第 ".$this->num($done + 1).'–'.$this->num($target).' 台）：'.$this->summary($lines), $actor, ['delivery_id' => $delivery->id]);
            return $dispatch ? $this->postPrepared($delivery, $wo, $op, $actor) : $delivery;
        }, 5);
    }

    private function savePrepared(MfgWorkOrder $wo, MfgWorkOrderOperation $op, array $lines, ?string $remark, object $actor): MfgMaterialDelivery
    {
        return MfgMaterialDelivery::create([
            'delivery_no' => $this->numbers->next('material_delivery', 'MDL'), 'work_order_id' => $wo->id, 'work_order_operation_id' => $op->id,
            'status' => 'prepared', 'unit_qty' => count($this->issues->allocationUnitIds($lines)), 'lines' => $lines,
            'remark' => $remark ? mb_substr($remark, 0, 500) : null,
            'prepared_by_legacy_id' => $this->actorId($actor), 'prepared_by_name' => $this->actorName($actor), 'prepared_at' => now(),
        ]);
    }

    private function assertSourceRevision(array $lines, ?string $expected): void
    {
        if ($expected === null || ! hash_equals(self::sourceRevision($lines), $expected)) {
            $this->fail('delivery_source_changed', '缺少拣货版本或来源已变化，请刷新后核对库位、批次、数量和序列号再操作。', 409);
        }
    }

    /** 重拣和发出均只认锁定单据上的原分配。旧数据缺台号时无法推断原去向，禁止按整单均摊。 */
    private function lockedAllocation(MfgMaterialDelivery $delivery, MfgWorkOrder $wo, MfgWorkOrderOperation $op): array
    {
        $lines = (array) $delivery->lines;
        $materials = MfgWorkOrderMaterial::query()->where('work_order_id', $wo->id)->where('work_order_operation_id', $op->id)
            ->whereIn('id', array_column($lines, 'material_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $scope = $this->issues->allocationUnitIds($lines);
        // 只有库管走按订单选料生成的整单才允许向已完工设备补料；普通配料沿用原状态限制。
        $adHoc = collect($lines)->every(fn ($line) => ($line['ad_hoc'] ?? false) === true);
        $eligible = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereIn('id', $scope)
            ->whereNotIn('status', $adHoc ? ['scrapped', 'cancelled'] : ['stored', 'pending_receipt', 'completed', 'scrapped', 'cancelled'])
            ->orderBy('id')->lockForUpdate()->get(['id', 'status']);
        if ($eligible->count() !== count($scope) || (float) $delivery->unit_qty !== (float) count($scope)
            || $materials->count() !== count($lines)) {
            $this->fail('delivery_stale', '配料单的用料或设备范围已变化，请刷新后核对，必要时取消后重新配料。', 409);
        }
        CancellationProductionService::assertProductionAllowed((int) $wo->id, $scope);
        foreach ($lines as $line) {
            $m = $materials->get((int) $line['material_id']);
            if ((int) ($line['component_item_id'] ?? 0) !== (int) $m->component_item_id
                || (float) $line['qty'] > (float) $m->required_qty - (float) $m->issued_qty + self::EPS) {
                $this->fail('delivery_stale', $m->component_item_name.' 物料或待领数量已变化，请取消后重配。', 409);
            }
        }
        $this->issues->lockItems($materials->pluck('component_item_id'));
        return [$materials, $scope, $adHoc && $eligible->contains('status', 'stored') ? [self::STORED_WARNING] : []];
    }

    /**
     * 重新拣货：原拣货来源失效（库位停用、被出库、编号被占）时，按先入先用重新分配同样的数量，单号不变。
     */
    public function repick(int $id, object $actor): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $actor) {
            $delivery = $this->locked($id, ['prepared']);
            [$wo, $op] = $this->context((int) $delivery->work_order_id, (int) $delivery->work_order_operation_id, true);
            [$materials] = $this->lockedAllocation($delivery, $wo, $op);
            $lines = [];
            $short = [];
            $changes = [];
            $allocated = ['balances' => [], 'serials' => []];
            foreach ((array) $delivery->lines as $line) {
                $m = $materials->get((int) $line['material_id']);
                $qty = round((float) $line['qty'], 4);
                $available = $this->issues->deliveryAvailability($m, $wo, $allocated, (int) $delivery->id);
                [$picks, $left] = $this->issues->allocate($m, $qty, $wo, (int) $delivery->id, $allocated);
                if ($left > self::EPS) { $short[] = $m->component_item_name.' 要 '.$this->num($qty).'，可用 '.$this->num($qty - $left); continue; }
                $new = $line;
                $new['picks'] = $this->lineOf($m, $qty, $picks, $available)['picks'];
                self::holdPlan($allocated, $picks);
                $place = fn ($l) => collect($l['picks'] ?? [])->map(fn ($p) => ($p['location_code'] ?? '').($p['batch_no'] ? '/'.$p['batch_no'] : '').' '.$this->num((float) $p['qty']))->implode('，');
                if ($place($line) !== $place($new)) $changes[] = $m->component_item_name.'：'.($place($line) ?: '无').' → '.$place($new);
                $lines[] = $new;
            }
            if ($short) $this->fail('stock_short', '库存不够，重新拣货失败：'.implode('、', $short).'。可以取消这张配料单少配几台。');
            app(UnitComponentService::class)->adHocSerialTargets($wo, $lines, true);
            $delivery->update(['lines' => $lines]);
            $this->logFor($delivery, 'material_delivery_repicked', "配料单 {$delivery->delivery_no} 重新拣货".($changes ? '：'.implode('；', $changes) : '（来源未变）'), $actor);
            return $delivery->fresh();
        }, 5);
    }

    /** 发出：严格按拣货单的库位、批次、编号扣库存、记已领、编号登记到设备；来源失效时拒绝发出，提示重新拣货。 */
    public function dispatch(int $id, object $actor, ?string $expectedSourceRevision = null): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $actor, $expectedSourceRevision) {
            $delivery = $this->locked($id, ['prepared']);
            $this->assertSourceRevision((array) $delivery->lines, $expectedSourceRevision);
            [$wo, $op] = $this->context((int) $delivery->work_order_id, (int) $delivery->work_order_operation_id, true);
            return $this->postPrepared($delivery, $wo, $op, $actor);
        }, 5);
    }

    /** 仅接收本事务新建或已锁定并核对来源版本的待发单，发出时不再自动换批。 */
    private function postPrepared(MfgMaterialDelivery $delivery, MfgWorkOrder $wo, MfgWorkOrderOperation $op, object $actor): MfgMaterialDelivery
    {
        [$materials, $scope, $warnings] = $this->lockedAllocation($delivery, $wo, $op);
        $plan = [];
        $problems = [];
        $planned = ['balances' => [], 'serials' => []];
        foreach ((array) $delivery->lines as $line) {
            $m = $materials->get((int) $line['material_id']);
            $qty = round((float) $line['qty'], 4);
            $picks = array_map(fn ($p) => ['balance_id' => (int) $p['balance_id'], 'qty' => round((float) $p['qty'], 4),
                'serial_ids' => array_map('intval', (array) ($p['serial_ids'] ?? []))], (array) ($line['picks'] ?? []));
            if (abs(array_sum(array_column($picks, 'qty')) - $qty) > self::EPS) $this->fail('delivery_source_invalid', ($line['component_item_name'] ?? '物料').' 拣货明细与配料数量不一致，请点“重新拣货”。');
            $problems = array_merge($problems, $this->issues->verifyPicks($m, $wo, $picks, (int) $delivery->id, true, $planned));
            self::holdPlan($planned, $picks);
            $plan[] = ['material' => $m, 'qty' => $qty, 'picks' => $picks, 'ad_hoc' => $line['ad_hoc'] ?? false, 'unit_ids' => $line['unit_ids'],
                'unit_allocations' => $line['unit_allocations']];
        }
        if ($problems) $this->fail('delivery_source_invalid', '拣货来源已变化，不能照单发出：'.implode('；', $problems).'。请点“重新拣货”按新库位拣货后再发出。');
        $issue = $this->issues->post($wo, $op, $plan, (float) $delivery->unit_qty, '仓库配送 '.$delivery->delivery_no, $actor, [], $scope);
        if ($warnings) $delivery->lines = array_map(fn ($line) => array_replace($line, ['warnings' => $warnings]), $delivery->lines);
        $delivery->update(['status' => 'dispatched', 'material_issue_id' => $issue->id,
            'dispatched_by_legacy_id' => $this->actorId($actor), 'dispatched_by_name' => $this->actorName($actor), 'dispatched_at' => now()]);
        $this->workOrders->log($wo, 'material_delivery_dispatched', $wo->status, $wo->status,
            "配料单 {$delivery->delivery_no} 已发出（领料单 {$issue->issue_no}，按拣货单扣库存），等{$op->operation_name}签收：".$this->summary((array) $delivery->lines), $actor,
            ['delivery_id' => $delivery->id, 'issue_id' => $issue->id, 'warnings' => $warnings]);
        return $delivery->fresh();
    }

    /** 车间签收：核对实物无误。 */
    public function sign(int $id, object $actor): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $actor) {
            $delivery = $this->lockForReceipt($id, $actor);
            $delivery->update(['status' => 'signed', 'signed_by_legacy_id' => $this->actorId($actor), 'signed_by_name' => $this->actorName($actor), 'signed_at' => now()]);
            $this->logFor($delivery, 'material_delivery_signed', "配料单 {$delivery->delivery_no} 已签收", $actor);
            $this->refreshCompletion($delivery, $actor);
            return $delivery->fresh();
        }, 5);
    }

    /** 车间拒收：数量或物料不对，写明原因等库管处理。 */
    public function reject(int $id, string $reason, object $actor): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $reason, $actor) {
            $delivery = $this->lockForReceipt($id, $actor);
            $delivery->update(['status' => 'rejected', 'reject_reason' => mb_substr(trim($reason), 0, 500), 'rejected_by_name' => $this->actorName($actor), 'rejected_at' => now()]);
            $this->logFor($delivery, 'material_delivery_rejected', "配料单 {$delivery->delivery_no} 被拒收：{$delivery->reject_reason}", $actor);
            return $delivery->fresh();
        }, 5);
    }

    /** 库管补齐/换对实物后重新送达，等车间再签收。 */
    public function redeliver(int $id, ?string $remark, object $actor): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $remark, $actor) {
            $delivery = $this->locked($id, ['rejected']);
            $delivery->update(['status' => 'dispatched', 'close_remark' => $remark ? mb_substr($remark, 0, 500) : null,
                'dispatched_by_legacy_id' => $this->actorId($actor), 'dispatched_by_name' => $this->actorName($actor), 'dispatched_at' => now()]);
            $this->logFor($delivery, 'material_delivery_redelivered', "配料单 {$delivery->delivery_no} 重新送达".($remark ? "：{$remark}" : ''), $actor);
            return $delivery->fresh();
        }, 5);
    }

    /** 整单收回默认待仓库接收；显式核对库位/SN且有确认权限才同动作入库。 */
    public function recall(int $id, string $reason, object $actor, array $confirmation = []): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $reason, $actor, $confirmation) {
            $delivery = $this->locked($id, ['dispatched', 'rejected']);
            // 历史已结束工单仍可能遗留未签收配送，能否冲回由原领料、加工事实和成本校验决定。
            [$wo, $op] = $this->context((int) $delivery->work_order_id, (int) $delivery->work_order_operation_id, true, true);
            $issue = MfgMaterialIssue::query()->lockForUpdate()->findOrFail($delivery->material_issue_id);
            $return = $this->returns->recallIssue($wo, $op, $issue, '配料单 '.$delivery->delivery_no.' 收回：'.trim($reason), $actor, $confirmation);
            $delivery->update(['status' => 'recalled', 'material_return_id' => $return->id, 'close_remark' => mb_substr(trim($reason), 0, 500),
                'closed_by_name' => $this->actorName($actor), 'closed_at' => now()]);
            $this->workOrders->log($wo, 'material_delivery_recalled', $wo->status, $wo->status,
                "配料单 {$delivery->delivery_no} 已收回".($return->status === 'approved' ? '并确认入库' : '，待仓库确认入库')."（退料单 {$return->return_no}）：".trim($reason),
                $actor, ['delivery_id' => $delivery->id, 'return_id' => $return->id]);
            app(CancellationProductionService::class)->finishUnusedAfterReturn($wo, $actor);
            $this->workOrders->refreshCompletion($wo, $actor);
            return $delivery->fresh();
        }, 5);
    }

    /** 还没发出的配料单可以取消，不动库存。 */
    public function cancel(int $id, ?string $remark, object $actor): MfgMaterialDelivery
    {
        return DB::transaction(function () use ($id, $remark, $actor) {
            $delivery = $this->locked($id, ['prepared']);
            $delivery->update(['status' => 'cancelled', 'close_remark' => $remark ? mb_substr($remark, 0, 500) : null, 'closed_by_name' => $this->actorName($actor), 'closed_at' => now()]);
            $this->logFor($delivery, 'material_delivery_cancelled', "取消配料单 {$delivery->delivery_no}".($remark ? "：{$remark}" : ''), $actor);
            return $delivery->fresh();
        }, 5);
    }

    public function paginate(array $filters): array
    {
        $query = MfgMaterialDelivery::query()->with(['workOrder:id,work_order_no,item_name,product_name,is_urgent', 'operation:id,operation_name'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['work_order_id'] ?? null, fn ($q, $v) => $q->where('work_order_id', $v))
            ->when(trim((string) ($filters['keyword'] ?? '')), fn ($q, $kw) => $q->where(fn ($w) => $w->where('delivery_no', 'like', "%{$kw}%")
                ->orWhereHas('workOrder', fn ($o) => $o->where('work_order_no', 'like', "%{$kw}%")->orWhere('item_name', 'like', "%{$kw}%"))))
            ->orderByDesc('id');
        $page = $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))));
        $page->getCollection()->transform(fn (MfgMaterialDelivery $d) => $this->row($d));
        $counts = MfgMaterialDelivery::query()->whereIn('status', ['prepared', 'dispatched', 'rejected'])->selectRaw('status, COUNT(*) AS c')->groupBy('status')->pluck('c', 'status');
        return $page->toArray() + ['summary' => ['prepared' => (int) ($counts['prepared'] ?? 0), 'dispatched' => (int) ($counts['dispatched'] ?? 0), 'rejected' => (int) ($counts['rejected'] ?? 0)]];
    }

    public function forWorkOrder(int $workOrderId): array
    {
        return MfgMaterialDelivery::query()->with('operation:id,operation_name')->where('work_order_id', $workOrderId)->where('status', '!=', 'cancelled')
            ->orderByDesc('id')->limit(50)->get()->map(fn ($d) => $this->row($d))->values()->all();
    }

    /** 工人任务页：待办优先，已签收历史按最新单号倒序追溯，不参与未签收数量计算。 */
    public function forOperation(int $operationId): array
    {
        return MfgMaterialDelivery::query()->with(['operation:id,operation_name', 'workOrder:id,work_order_no,item_name,product_name,is_urgent'])
            ->where('work_order_operation_id', $operationId)->whereIn('status', ['dispatched', 'rejected', 'signed'])
            ->orderByRaw("FIELD(status, 'dispatched', 'rejected', 'signed')")
            ->orderByRaw("CASE WHEN status = 'signed' THEN id END DESC")->orderBy('id')
            ->get()->map(fn ($d) => $this->row($d))->values()->all();
    }

    public function row(MfgMaterialDelivery $d): array
    {
        $issueNo = $d->material_issue_id ? MfgMaterialIssue::query()->whereKey($d->material_issue_id)->value('issue_no') : null;
        $materialReturn = $d->material_return_id ? MfgMaterialReturn::query()->find($d->material_return_id, ['id', 'return_no', 'status', 'business_version']) : null;
        return [
            'id' => $d->id, 'delivery_no' => $d->delivery_no, 'status' => $d->status, 'status_label' => self::STATUS_LABELS[$d->status] ?? $d->status,
            'work_order_id' => (int) $d->work_order_id, 'work_order_no' => $d->workOrder?->work_order_no,
            'item_name' => $d->workOrder ? ($d->workOrder->product_name ?: $d->workOrder->item_name) : null, 'is_urgent' => (bool) $d->workOrder?->is_urgent,
            'operation_id' => (int) $d->work_order_operation_id, 'operation_name' => $d->operation?->operation_name,
            'unit_qty' => (float) $d->unit_qty, 'lines' => array_values(array_map(fn ($line) => $line + ['remaining_qty' => self::remainingForUnits($d, $line,
                array_map('intval', $line['unit_ids'] ?? MfgWorkOrderUnit::where('work_order_id', $d->work_order_id)->pluck('id')->all()))], (array) $d->lines)),
            'summary' => $this->summary((array) $d->lines), 'remark' => $d->remark,
            'prepared_by_name' => $d->prepared_by_name, 'prepared_at' => $d->prepared_at?->toDateTimeString(),
            'dispatched_by_name' => $d->dispatched_by_name, 'dispatched_at' => $d->dispatched_at?->toDateTimeString(),
            'signed_by_name' => $d->signed_by_name, 'signed_at' => $d->signed_at?->toDateTimeString(),
            'reject_reason' => $d->reject_reason, 'rejected_by_name' => $d->rejected_by_name, 'rejected_at' => $d->rejected_at?->toDateTimeString(),
            'close_remark' => $d->close_remark, 'closed_by_name' => $d->closed_by_name, 'closed_at' => $d->closed_at?->toDateTimeString(),
            'issue_no' => $issueNo, 'return_no' => $materialReturn?->return_no,
            'material_return_id' => $materialReturn?->id, 'return_status' => $materialReturn?->status,
            'return_business_version' => $materialReturn ? (int) $materialReturn->business_version : null,
            'source_revision' => self::sourceRevision((array) $d->lines),
            'warnings' => collect($d->lines)->pluck('warnings')->flatten()->filter()->unique()->values()->all(),
            'source_problems' => $d->status === 'prepared' ? $this->sourceProblems($d) : [],
        ];
    }

    /** @return array{0: array, 1: string[], 2: float, 3: float} 配料明细、缺货提示、已收够设备数、配到第几台 */
    private function buildPlan(MfgWorkOrder $wo, MfgWorkOrderOperation $op, ?int $units, bool $lock, array $selections = [], ?array $unitIds = null): array
    {
        $selections = collect(Validator::make(['selections' => $selections], self::selectionRules())->validate()['selections'])->keyBy('material_id');
        $materials = $this->deliverable($op, $lock);
        if ($materials->isEmpty()) $this->fail('no_material', $op->operation_name.'没有要仓库配送的料（半成品由车间自领，逐张实物按开料领用，工位库存不逐单配送）。');
        if ($selections->keys()->diff($materials->pluck('id'))->isNotEmpty()) $this->fail('material_invalid', '所选物料不在本道配料范围内，请刷新后重选。');
        // 在本道之前就报废的设备不会再到本道，不再为它们配料。
        $planned = $this->issues->expectedUnits($op, $wo, $lock);
        $eligible = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereIn('id', CancellationProductionService::productionUnitIds((int) $wo->id))
            ->whereNotIn('status', ['stored', 'pending_receipt', 'completed'])->orderBy('unit_no')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($unitIds === null) {
            abort_if($units !== null && $units < count($eligible), 422, '请先选择本次配料的具体生产编号。');
            $unitIds = $eligible;
        }
        abort_if(array_diff($unitIds, $eligible), 422, '所选编号已不在本次可配料范围，请刷新。');
        $prepared = self::preparedQty((int) $op->id);
        $done = $materials->map(fn ($m) => $this->issues->coveredUnits($m, $wo, (float) ($prepared[$m->id] ?? 0)))->min();
        $target = $units ? min($planned, $done + max(1, $units)) : $planned;
        $lines = [];
        $short = [];
        $allocated = ['balances' => [], 'serials' => []];
        $stockBalances = [];
        $preparedUnits = self::preparedByUnit((int) $op->id);
        // 先保留人工已核对的来源，其余同料行再从剩余库存自动分配，避免 FIFO 抢走自选批次。
        foreach ($materials->sortBy(fn ($m) => $selections->has($m->id) ? 0 : 1) as $m) {
            $unitAllocations = [];
            foreach ($this->issues->remainingByUnit($m, $wo, $unitIds, $preparedUnits[$m->id] ?? []) as $unitId => $need) {
                $unitAllocations[] = ['unit_id' => (int) $unitId, 'qty' => $need];
            }
            $qty = round(array_sum(array_column($unitAllocations, 'qty')), 4);
            if ($qty <= self::EPS) {
                if ($selections->has($m->id)) $this->fail('material_stale', $m->component_item_name.' 本次已不需要配料，请刷新后重选。', 409);
                continue;
            }
            $available = $this->issues->deliveryAvailability($m, $wo, $allocated);
            $stockBalances[$m->component_item_id] ??= $this->issues->deliveryAvailability($m, $wo);
            [$picks, $left] = $this->pick($m, $wo, $qty, $selections->get($m->id), $lock, $allocated);
            if ($left > self::EPS) $short[] = $m->component_item_name.' 要 '.$this->num($qty).'，仓库可用 '.$this->num($qty - $left).($m->unit_name ?: '');
            $item = Item::query()->findOrFail($m->component_item_id);
            $lines[] = $this->lineOf($m, $qty, $picks, $stockBalances[$m->component_item_id]) + ['short_qty' => round($left, 4),
                'unit_ids' => array_column($unitAllocations, 'unit_id'), 'unit_allocations' => $unitAllocations,
                'required_qty' => (float) $m->required_qty, 'issued_qty' => (float) $m->issued_qty, 'prepared_qty' => (float) ($prepared[$m->id] ?? 0),
                'available_qty' => round(array_sum($available), 4), 'stock_available_qty' => round(array_sum($stockBalances[$m->component_item_id]), 4),
                'serial_tracking_mode' => $item->serialTrackingMode(), 'spec' => $item->spec];
            self::holdPlan($allocated, $picks);
        }
        // 首种料可能只缺第 2 台。预览带回的编号仍按原选台顺序，否则直发重算时其他行会被换序，误报来源变化。
        $allocatedIds = collect($lines)->flatMap(fn ($line) => $line['unit_ids'])->all();
        $scope = array_values(array_intersect(array_map('intval', $unitIds), $allocatedIds));
        return [collect($lines)->sortBy('material_id')->values()->all(), $short, (float) $done, (float) min($planned, $done + count($scope)), $scope];
    }

    private function pick(MfgWorkOrderMaterial $m, MfgWorkOrder $wo, float $qty, ?array $selection, bool $lock, array $allocated = []): array
    {
        if ($selection === null) return $this->issues->allocate($m, $qty, $wo, null, $allocated);
        $picks = array_map(fn ($p) => ['balance_id' => (int) $p['balance_id'], 'qty' => (float) $p['qty'],
            'serial_ids' => array_map('intval', $p['serial_ids'] ?? [])], $selection['picks']);
        if (abs(array_sum(array_column($picks, 'qty')) - $qty) > self::EPS)
            $this->fail('delivery_quantity_mismatch', $m->component_item_name.' 本次需要 '.$this->num($qty).($m->unit_name ?: '').'，所选各批数量合计必须一致。');
        $problems = $this->issues->verifyPicks($m, $wo, $picks, null, $lock, $allocated);
        if ($problems) $this->fail('delivery_source_invalid', implode('；', $problems).'，请刷新后重选。', 409);
        return [$picks, 0.0];
    }

    /** 待发出配料单的拣货来源现在是否仍能照单出库（列表提示“来源已失效”）。 */
    private function sourceProblems(MfgMaterialDelivery $d): array
    {
        $wo = $d->workOrder ?: MfgWorkOrder::query()->find($d->work_order_id);
        if (! $wo || ! in_array($wo->status, self::OPEN_WO, true)) return [];
        $materials = MfgWorkOrderMaterial::query()->whereIn('id', collect($d->lines)->pluck('material_id')->all() ?: [0])->get()->keyBy('id');
        $out = [];
        $planned = ['balances' => [], 'serials' => []];
        foreach ((array) $d->lines as $line) {
            $m = $materials->get((int) $line['material_id']);
            $picks = (array) ($line['picks'] ?? []);
            if ($m) $out = array_merge($out, $this->issues->verifyPicks($m, $wo, $picks, (int) $d->id, false, $planned));
            self::holdPlan($planned, $picks);
        }
        return $out;
    }

    /** 明细行：带上拣货库位、批次、编号，方便库管照单拣货。 */
    private function lineOf(MfgWorkOrderMaterial $m, float $qty, array $picks, array $available = []): array
    {
        $balances = InventoryBalance::query()->with(['warehouse:id,warehouse_name', 'location:id,location_code,location_name'])
            ->whereIn('id', collect($picks)->pluck('balance_id')->all() ?: [0])->get()->keyBy('id');
        $serialNos = InventorySerial::query()->whereIn('id', collect($picks)->flatMap(fn ($p) => $p['serial_ids'] ?? [])->all() ?: [0])->pluck('serial_no', 'id');
        return ['material_id' => (int) $m->id, 'component_item_id' => (int) $m->component_item_id, 'component_item_name' => $m->component_item_name,
            'component_item_code' => $m->component_item_code, 'unit_name' => $m->unit_name, 'qty' => round($qty, 4),
            'picks' => array_map(function ($p) use ($balances, $serialNos, $available) {
                $b = $balances->get($p['balance_id']);
                return ['balance_id' => (int) $p['balance_id'], 'qty' => (float) $p['qty'], 'serial_ids' => array_map('intval', $p['serial_ids'] ?? []),
                    'serial_nos' => array_values(array_filter(array_map(fn ($sid) => $serialNos[$sid] ?? null, $p['serial_ids'] ?? []))),
                    'warehouse_id' => $b?->warehouse_id, 'location_id' => $b?->location_id,
                    'warehouse_name' => $b?->warehouse?->warehouse_name, 'location_code' => $b?->location?->location_code,
                    'location_name' => $b?->location?->location_name, 'batch_no' => $b?->batch_no,
                    'quantity_available' => (float) ($available[$p['balance_id']] ?? 0)];
            }, $picks)];
    }

    public static function holdPlan(array &$planned, array $picks): void
    {
        foreach ($picks as $pick) {
            $id = (int) $pick['balance_id'];
            $planned['balances'][$id] = round(($planned['balances'][$id] ?? 0) + (float) $pick['qty'], 4);
            foreach ($pick['serial_ids'] ?? [] as $sid) $planned['serials'][(int) $sid] = true;
        }
    }

    private function context(int $workOrderId, int $operationId, bool $lock, bool $allowEnded = false): array
    {
        $wo = MfgWorkOrder::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($workOrderId);
        if (! in_array($wo->status, self::OPEN_WO, true) && ! ($allowEnded && in_array($wo->status, ['completed', 'closed', 'cancelled'], true)))
            $this->fail('status_invalid', '工单不在生产中，不能配送。');
        $op = MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->when($lock, fn ($q) => $q->lockForUpdate())->find($operationId);
        if (! $op || $op->execution_context !== 'production') $this->fail('operation_invalid', '这道不是本工单的车间工序。');
        return [$wo, $op];
    }

    private function locked(int $id, array $statuses): MfgMaterialDelivery
    {
        $delivery = MfgMaterialDelivery::query()->lockForUpdate()->findOrFail($id);
        if (! in_array($delivery->status, $statuses, true))
            $this->fail('status_invalid', '配料单 '.$delivery->delivery_no.' 现在是“'.(self::STATUS_LABELS[$delivery->status] ?? $delivery->status).'”，不能这样操作，请刷新。');
        return $delivery;
    }

    private function lockForReceipt(int $id, object $actor): MfgMaterialDelivery
    {
        $identity = MfgMaterialDelivery::query()->findOrFail($id);
        // 与工单调整、派工共用工单/工序锁，先校验归属再改变配送状态。
        [$wo, $op] = app(MfgLockContextService::class)->lockTask((int) $identity->work_order_operation_id);
        if ((int) $wo->id !== (int) $identity->work_order_id) $this->fail('operation_invalid', '配料单与工序所属工单不一致，请核对。');
        if (! MfgTaskStateService::canHandleOperation((int) $op->id, $actor))
            $this->fail('not_participant', '只有本工序的活跃接单人、协同人或具有工单编辑权限的管理人员可以签收或拒收配料单。', 403);
        return $this->locked($id, ['dispatched']);
    }

    /** 已发出的配料单签收/收回后，可能不再挡住完工。 */
    private function refreshCompletion(MfgMaterialDelivery $delivery, object $actor): void
    {
        $wo = MfgWorkOrder::query()->lockForUpdate()->find($delivery->work_order_id);
        if ($wo) $this->workOrders->refreshCompletion($wo, $actor);
    }

    private function logFor(MfgMaterialDelivery $delivery, string $action, string $text, object $actor): void
    {
        $wo = MfgWorkOrder::query()->findOrFail($delivery->work_order_id);
        $this->workOrders->log($wo, $action, $wo->status, $wo->status, $text, $actor, ['delivery_id' => $delivery->id]);
    }

    private function summary(array $lines): string
    {
        return collect($lines)->map(fn ($l) => ($l['component_item_name'] ?? '').' '.$this->num((float) $l['qty']).($l['unit_name'] ?? ''))->implode('、');
    }

    private function num(float $v): string { return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.'); }
}
