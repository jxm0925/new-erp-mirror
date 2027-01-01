<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\MfgCuttingBatch;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\CuttingDecimal;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\CuttingQuantityCalculator;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\Inventory\ProductionInventoryPosting;
use App\Services\Erp\MaterialPhysicalService;
use App\Services\Erp\UnitConversionDomainService;
use Illuminate\Support\Facades\DB;

/** 随单开料的切割尺寸用于建议分配。库存过账始终按实际选择的真实来源和数量办理。 */
final class CuttingService
{
    use ProductionActor;

    public function __construct(
        private readonly ProductionInventoryPosting $inventory,
        private readonly MaterialPhysicalService $physicals,
        private readonly InventoryAvailabilityService $availability,
        private readonly CuttingQuantityCalculator $quantities,
        private readonly UnitConversionDomainService $units,
        private readonly WorkOrderService $workOrders,
        private readonly DocumentNumberService $numbers,
    ) {}

    public function context(int $workOrderId, array $filters, bool $amounts, object $actor): array
    {
        $wo = MfgWorkOrder::query()->with(['materials', 'operations'])->findOrFail($workOrderId);
        if (($filters['scope'] ?? null) === 'units') {
            $operationId = (int) $filters['operation_id'];
            if (!$wo->operations->contains(fn ($op) => (int) $op->id === $operationId && $op->execution_context === 'production'))
                $this->fail('operation_invalid', '请选择本工单实际存在的车间工序。');
            if (!empty($filters['batch_id'])) {
                $batch = MfgCuttingBatch::where('work_order_id', $wo->id)->where('work_order_operation_id', $operationId)->findOrFail($filters['batch_id']);
                $unitIds = array_map('intval', data_get($batch->input_lines, '0.unit_ids', []));
            } else $unitIds = $this->remainingUnits($wo, $operationId)['ids'];
            $query = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereIn('id', $unitIds);
            if ($keyword = trim((string) ($filters['keyword'] ?? ''))) $query->where('serial_no', 'like', '%'.$keyword.'%');
            return $query->orderBy('unit_no')->paginate($filters['per_page'] ?? 10,
                ['id', 'unit_no', 'serial_no', 'status'], 'page', $filters['page'] ?? 1)->toArray();
        }
        $requirements = [];
        $remaining = [];
        foreach ($wo->operations->where('execution_context', 'production') as $op) {
            $remaining[$op->id] = $this->remainingUnits($wo, (int) $op->id)['qty'];
            $requirements = array_merge($requirements, $this->requirements($wo, (int) $op->id));
        }
        // 只筛批次列表，不能改变上方按全部开料事实计算的可开料套数。旧批次的待确认余料也需要补登记。
        $batches = MfgCuttingBatch::query()->where('work_order_id', $wo->id)
            ->when(! empty($filters['operation_id']), fn ($q) => $q->where('work_order_operation_id', (int) $filters['operation_id']))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->whereIn('status', $status === 'pending' ? ['issued', 'awaiting_confirm'] : [$status]))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 10, ['*'], 'page', $filters['page'] ?? 1);
        $batches->getCollection()->transform(fn ($batch) => $this->batch($batch, $amounts, $actor));
        return ['work_order_id' => (int) $wo->id, 'business_version' => (int) $wo->business_version,
            'workshop_reference' => app(WorkshopReferenceService::class)->forWorkOrder($wo),
            'operations' => $wo->operations->where('execution_context', 'production')->map(fn ($op) => ['id' => (int) $op->id, 'operation_name' => $op->operation_name])->values()->all(),
            'requirements' => $requirements, 'remaining_unit_qty_by_operation' => $remaining, 'batches' => $batches->toArray(),
            'can_issue' => in_array($wo->status, ['released', 'in_progress'], true) && count($requirements) > 0];
    }

    public function sources(int $workOrderId, array $filters, bool $amounts): array
    {
        $wo = MfgWorkOrder::query()->with('materials')->findOrFail($workOrderId);
        $materials = $wo->materials->filter(fn ($m) => in_array($m->cutting_mode, ['sheet', 'length'], true) && (float) $m->required_qty > 0);
        if (! empty($filters['operation_id'])) {
            $operationId = (int) $filters['operation_id'];
            if (! $wo->operations()->whereKey($operationId)->where('execution_context', 'production')->exists())
                $this->fail('operation_invalid', '请选择本工单实际存在的车间工序。');
            $materials = $materials->where('work_order_operation_id', $operationId);
        }
        $itemIds = $materials->pluck('component_item_id')->unique()->sort()->values();
        if (! empty($filters['item_id'])) {
            if (! $itemIds->contains((int) $filters['item_id'])) $this->fail('item_invalid', '所选物料不在当前开料需求中。');
            $itemIds = collect([(int) $filters['item_id']]);
        }
        $items = []; $stocks = []; $union = null;
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        foreach ($itemIds as $itemId) {
            $item = $items[$itemId] = $this->sourceItem($wo, (int) $itemId);
            $snapshot = data_get(collect(data_get($wo->bom_snapshot, 'items', []))->firstWhere('component_item_id', (int) $itemId), 'cutting_quantity_snapshot', []);
            $stocks[$itemId] = array_replace(['thickness_mm' => data_get($snapshot, 'dimensions.thickness_mm')], $snapshot['stock_dimensions'] ?? []);
            $query = $this->sourceQuery($item);
            if ($keyword !== '') {
                $query->where(function ($q) use ($keyword, $item) {
                    $q->where('erp_inventory_balances.batch_no', 'like', '%'.$keyword.'%')
                        ->orWhere('erp_locations.location_name', 'like', '%'.$keyword.'%')
                        ->orWhere('erp_warehouses.warehouse_name', 'like', '%'.$keyword.'%');
                    if ($item->materialManagementMode() === 'physical') $q->orWhere('cut_physical.physical_no', 'like', '%'.$keyword.'%');
                    if (str_contains($item->item_code.' '.$item->item_name.' '.$item->spec.' '.$item->model.' '.$item->material_grade, $keyword)) $q->orWhereRaw('1=1');
                });
            }
            if (! empty($filters['category_id']) && (int) $item->category_id !== (int) $filters['category_id']) $query->whereRaw('1=0');
            // 实物和数量库存保留各自来源规则，合并后统一分页，避免把所有库存拉到小程序。
            if ($item->materialManagementMode() !== 'physical') $query->selectRaw('NULL AS cutting_physical_id, NULL AS cutting_physical_no, NULL AS cutting_dimensions, NULL AS cutting_shape, NULL AS cutting_physical_cost, NULL AS cutting_physical_version');
            $union = $union ? $union->unionAll($query->toBase()) : $query->toBase();
        }
        $query = $union ? InventoryBalance::query()->fromSub($union, 'cut_sources')->select('cut_sources.*')
            ->orderBy('item_id')->orderBy('id')->orderBy('cutting_physical_id') : InventoryBalance::query()->whereRaw('1=0');
        $page = $query
            ->paginate($filters['per_page'] ?? 10, ['*'], 'page', $filters['page'] ?? 1);
        $page->getCollection()->transform(fn ($balance) => $this->publicData($this->source($balance, $items[$balance->item_id], $stocks[$balance->item_id]), $amounts));
        return $page->toArray() + ['categories' => ItemCategory::query()->where(fn ($q) => $q->whereNull('management_scope')->orWhere('management_scope', 'factory'))
            ->orderBy('sort_order')->orderBy('id')->get(ItemCategory::TREE_COLUMNS)->toArray()];
    }

    public function preview(int $workOrderId, array $data, bool $amounts): array
    {
        $wo = MfgWorkOrder::query()->with(['materials', 'operations'])->findOrFail($workOrderId);
        return $this->publicData($this->plan($wo, $data), $amounts);
    }

    public function recommend(int $workOrderId, array $data, bool $amounts): array
    {
        $wo = MfgWorkOrder::query()->with(['materials', 'operations'])->findOrFail($workOrderId);
        $operationId = (int) $data['operation_id'];
        $units = (int) $data['unit_qty'];
        if (! $wo->operations->contains(fn ($op) => (int) $op->id === $operationId && $op->execution_context === 'production'))
            $this->fail('operation_invalid', '请选择本工单实际存在的车间工序。');
        $unitIds = $this->selectedUnits($wo, $operationId, $data);
        $requirements = $this->requirements($wo, $operationId, $unitIds);
        if (! $requirements) $this->fail('no_cutting_material', '这道工序没有冻结的板材或管材开料需求。');
        $pending = [];
        foreach ($requirements as $part) $pending[$part['part_key']] = $this->requiredOutput($part, $units);
        $sources = []; $assignments = []; $originalKeys = []; $balanceAvailable = [];
        foreach (collect($requirements)->groupBy('item_id') as $itemId => $parts) {
            $item = $this->sourceItem($wo, (int) $itemId);
            $snapshot = data_get(collect(data_get($wo->bom_snapshot, 'items', []))->firstWhere('component_item_id', (int) $itemId), 'cutting_quantity_snapshot', []);
            $stock = array_replace(['thickness_mm' => data_get($snapshot, 'dimensions.thickness_mm')], $snapshot['stock_dimensions'] ?? []);
            $fallback = null;
            // shortcut: 余料优先的顺序选料不保证全局最省料，需要最优套裁时升级排料算法。
            $query = $this->sourceQuery($item)->orderByRaw("CASE WHEN cut_lot.material_form = 'REMNANT' THEN 0 ELSE 1 END")
                ->orderBy('erp_inventory_balances.id')->when($item->materialManagementMode() === 'physical', fn ($q) => $q->orderBy('cut_physical.id'));
            foreach ($query->lazy(100) as $balance) {
                $source = $this->source($balance, $item, $stock);
                $balanceId = (int) $source['inventory_balance_id'];
                $available = $balanceAvailable[$balanceId] ?? $source['inventory_available_qty'];
                $index = 0;
                while (bccomp($available, '0', 8) > 0) {
                    if (! $parts->contains(fn ($part) => bccomp($pending[$part['part_key']], '0', 8) > 0)) break 2;
                    $whole = $source['physical_material_id'] || in_array($source['unit_kind'], ['root', 'sheet'], true);
                    if ($whole && bccomp($available, $source['inventory_qty'], 8) < 0) break;
                    $qty = $whole ? '1.0000' : $available;
                    $key = in_array($source['unit_kind'], ['root', 'sheet'], true) && ! $source['physical_material_id'] ? $source['source_key'].':'.(++$index) : $source['source_key'];
                    $selection = ['source_key' => $key, 'item_id' => (int) $itemId, 'inventory_balance_id' => $source['inventory_balance_id'],
                        'physical_material_id' => $source['physical_material_id'], 'source_version' => $source['source_version'], 'qty' => $qty];
                    $candidate = array_replace($source, ['source_key' => $key, 'qty' => $qty, 'input_measure' => CuttingDecimal::measureProduct($qty, $source['measure_qty'])]);
                    $rows = $this->suggest($parts->values()->all(), [$candidate], $units, $pending);
                    if (! $rows) {
                        // 所有来源都装不下单件时，保留一个可实际出库的候选，继续优先寻找满足尺寸的来源。
                        if (! $whole) {
                            $need = '0';
                            foreach ($parts as $part) $need = bcadd($need, bcmul($pending[$part['part_key']], $this->outputFactor($part, $source), 12), 12);
                            $selection['qty'] = $this->minimum($available, $this->requiredStock($need, $source));
                        }
                        $fallback ??= [$selection, $source['source_key']];
                        break;
                    }
                    // 整根／整张实际领出后登记余料；按米／面积的数量来源只领所需量。
                    if (! $whole && in_array($source['unit_kind'], ['m', 'm2'], true)) {
                        $used = '0';
                        foreach ($rows as $row) $used = bcadd($used, bcmul($row['qty'], $this->outputFactor($parts->firstWhere('part_key', $row['part_key']), $source), 12), 12);
                        $qty = $this->requiredStock($used, $source);
                    }
                    $this->assertSourceQuantity($source, $qty);
                    if (count($sources) >= 1000) $this->fail('source_limit', '本次需要的原料来源超过 1000 条，请减少套数分批开料。');
                    $selection['qty'] = $qty;
                    $sources[] = $selection;
                    $originalKeys[$key] = $source['source_key'];
                    foreach ($rows as $row) $pending[$row['part_key']] = bcsub($pending[$row['part_key']], $row['qty'], 8);
                    $assignments = array_merge($assignments, $rows);
                    $available = bcsub($available, $this->inventoryQuantity($source, $qty), 8);
                    $balanceAvailable[$balanceId] = $available;
                    if ($source['physical_material_id'] || ! in_array($source['unit_kind'], ['root', 'sheet'], true)) break;
                }
            }
            $missing = $parts->filter(fn ($part) => bccomp($pending[$part['part_key']], '0', 8) > 0);
            if ($missing->isNotEmpty()) {
                $selected = collect($sources)->last(fn ($row) => $row['item_id'] === (int) $itemId);
                if (! $selected && $fallback) {
                    [$selected, $original] = $fallback;
                    if (count($sources) >= 1000) $this->fail('source_limit', '本次需要的原料来源超过 1000 条，请减少套数分批开料。');
                    $sources[] = $selected;
                    $originalKeys[$selected['source_key']] = $original;
                }
                if (! $selected) $this->fail('stock_short', $item->item_name.' 没有可实际领用的库存来源。');
                foreach ($missing as $part) $this->appendOutput($assignments, $selected['source_key'], $part['part_key'], $pending[$part['part_key']]);
            }
        }
        // 推荐只读；确认领料时仍按来源版本和累计库存余额重新校验。
        $plan = $this->plan($wo, $data + ['sources' => $sources, 'assignments' => $assignments]);
        foreach ($plan['sources'] as &$source) $source['original_source_key'] = $originalKeys[$source['source_key']];
        unset($source);
        return $this->publicData($plan, $amounts);
    }

    public function issue(int $workOrderId, array $data, object $actor, bool $amounts): array
    {
        return DB::transaction(function () use ($workOrderId, $data, $actor, $amounts) {
            [$wo, $order] = $this->lockWorkOrder($workOrderId);
            $hash = $this->hash($data);
            $old = MfgCuttingBatch::query()->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($old) {
                if ((int) $old->work_order_id !== (int) $wo->id || ! hash_equals($old->request_hash, $hash)) $this->fail('idempotency_conflict', '这个领料请求编号已被其他内容使用，请刷新后重新确认。', 409);
                return $this->batch($old, $amounts, $actor);
            }
            if (! in_array($wo->status, ['released', 'in_progress'], true)) $this->fail('status_invalid', '只有已下达或生产中的工单可以领入开料。');
            if ((int) $wo->business_version !== (int) $data['expected_version']) $this->fail('version_conflict', '工单已经变更，请刷新后重新选料。', 409);
            if ($order?->order_status === 'cancelled') $this->fail('order_cancelled', '销售订单已取消，不能按原订单领入开料。');
            $plan = $this->plan($wo, $data, true);
            $this->assertActor((int) $plan['operation_id'], $actor);
            $batch = MfgCuttingBatch::create([
                'batch_no' => $this->numbers->next('mfg_cutting_batch', 'MCB'), 'work_order_id' => $wo->id,
                'work_order_operation_id' => $plan['operation_id'], 'status' => 'issued', 'business_version' => 1,
                'unit_qty' => $plan['unit_qty'], 'completed_unit_qty' => 0, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                // 领入后工单可随配料增补临时 BOM。结算只认本批冻结的物料和尺寸，不把后来新增的用料计入旧批次。
                'bom_snapshot' => array_replace($wo->bom_snapshot ?? [], ['cutting_requirements' => $plan['requirements']]),
                'input_lines' => $plan['sources'], 'planned_outputs' => $plan['assignments'],
                'input_cost_amount' => $plan['input_cost_amount'], 'issued_by_legacy_id' => $this->actorId($actor),
                'issued_by_name' => $this->actorName($actor), 'issued_at' => now(), 'remark' => $data['remark'] ?? null,
            ]);
            $posted = $this->inventory->postManufacturingCuttingIssue($batch, $wo, $this->actorId($actor));
            $inputs = $batch->input_lines;
            foreach ($inputs as &$input) {
                $input = array_replace($input, $posted['lines'][$input['source_key']]);
                if ($input['physical_material_id']) {
                    $physical = DB::table('erp_material_physicals')->where('id', $input['physical_material_id'])->lockForUpdate()->first();
                    $holding = DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first();
                    $target = $this->physicals->nonWarehouseHolding((int) $physical->material_lot_id, 'MFG_CUTTING', (int) $batch->id, $input['cost_amount'], 'ACTIVE');
                    $this->physicals->movePhysical($physical, $holding, $target, 'MFG_CUTTING_ISSUE', 'CUTTING', (int) $posted['transaction']->id, $this->actorId($actor) ?? 0);
                    $input['cutting_holding_id'] = $target;
                }
            }
            unset($input);
            $batch->update(['input_lines' => $inputs]);
            $wo->update(['business_version' => (int) $wo->business_version + 1]);
            $this->workOrders->log($wo, 'cutting_issued', $wo->status, $wo->status, '开料批次 '.$batch->batch_no.' 已领入真实原料，待登记产出和确认余料', $actor, ['cutting_batch_id' => $batch->id]);
            return $this->batch($batch->fresh(), $amounts, $actor);
        }, 5);
    }

    public function settle(int $batchId, array $data, object $actor, bool $amounts): array
    {
        return DB::transaction(function () use ($batchId, $data, $actor, $amounts) {
            $workOrderId = MfgCuttingBatch::query()->whereKey($batchId)->value('work_order_id');
            if (! $workOrderId) $this->fail('not_found', '随单开料批次不存在。', 404);
            [$wo] = $this->lockWorkOrder((int) $workOrderId);
            $batch = MfgCuttingBatch::query()->lockForUpdate()->findOrFail($batchId);
            $this->assertActor((int) $batch->work_order_operation_id, $actor);
            $hash = $this->hash($data);
            $key = $data['idempotency_key'] ?? (isset($data['client_command_id']) ? hash('sha256', $data['client_command_id']) : null);
            if (! $key) $this->fail('command_required', '请提供本次登记的稳定请求编号。');
            if ($batch->status === 'settled') {
                if ($batch->settlement_key !== $key || ! hash_equals((string) $batch->settlement_hash, $hash)) $this->fail('already_settled', '这批已经结算，不能改写原料和产出事实。', 409);
                return $this->batch($batch, $amounts, $actor);
            }
            // 工单可在开料登记前完工。此处只补结算已领批次，完工后仍禁止新增领料，关账后也不得改动。
            if (! in_array($wo->status, ['released', 'in_progress', 'paused', 'completed'], true) || ! in_array($batch->status, ['issued', 'awaiting_confirm'], true))
                $this->fail('status_invalid', '当前工单或开料批次不能登记余料。');
            if ((int) $batch->business_version !== (int) ($data['expected_version'] ?? 0)) $this->fail('version_conflict', '开料批次已变化，请重新打开后确认。', 409);
            if (! ($data['confirmed'] ?? false)) $this->fail('remnant_confirmation_required', '请人工核实每个来源的真实余料，无余料明确填零。');
            $registered = $batch->status === 'awaiting_confirm';
            $actualUnits = (int) ($data['unit_qty'] ?? ($registered ? $batch->completed_unit_qty : 0));
            $unitIds = data_get($batch->input_lines, '0.unit_ids');
            $completedIds = null;
            if ($unitIds !== null) {
                $completedIds = $data['completed_unit_ids'] ?? ($registered ? data_get($batch->input_lines, '0.completed_unit_ids')
                    : ($actualUnits === (int) $batch->unit_qty ? $unitIds : null));
                if (! isset($data['completed_unit_ids']) && $actualUnits === 0) $completedIds = [];
                if ($completedIds === null) $this->fail('completed_unit_selection_required', '本批只完成部分套数，请明确选择已经完成的设备编号。');
                $completedIds = array_map('intval', $completedIds);
                if (count(array_unique($completedIds)) !== count($completedIds) || array_diff($completedIds, array_map('intval', $unitIds)))
                    $this->fail('completed_unit_invalid', '实际完成编号必须从本批原领入名单中选择，且不能重复。');
                sort($completedIds);
                if (array_key_exists('unit_qty', $data) && isset($data['completed_unit_ids']) && $actualUnits !== count($completedIds))
                    $this->fail('completed_unit_qty_mismatch', '实际合格套数与所选完成设备编号数量不一致。');
                $actualUnits = count($completedIds);
                $frozenIds = array_map('intval', data_get($batch->input_lines, '0.completed_unit_ids', []));
                sort($frozenIds);
                if ($registered && $completedIds !== $frozenIds) $this->fail('outputs_frozen', '本批已登记的实际完成编号不能改动。', 409);
            } elseif (isset($data['completed_unit_ids'])) {
                if ($data['completed_unit_ids'] !== []) $this->fail('legacy_batch_scope', '本批原记录没有设备编号，继续按原共同套数结算，不能补猜历史归属。');
                $completedIds = [];
                if (! array_key_exists('unit_qty', $data) || $actualUnits === 0) $actualUnits = 0;
            }
            if ($actualUnits < 0 || $actualUnits > (int) $batch->unit_qty) $this->fail('qty_invalid', '实际合格套数不能小于零或超过本批计划套数。');
            $rows = $data['assignments'] ?? ($registered ? $batch->actual_outputs : ($actualUnits === 0 ? [] : ($actualUnits === (int) $batch->unit_qty ? $batch->planned_outputs : null)));
            if ($rows === null) $this->fail('output_required', '实际套数改变后，请登记实际板件或管件分配。');
            $requirements = $batch->bom_snapshot['cutting_requirements'] ?? $this->requirements($wo, (int) $batch->work_order_operation_id);
            // 同批有些台号可能已由仓库配送部分用料。仅结算本批承担、且实际完成的台号。
            if ($completedIds !== null) {
                $completed = array_flip($completedIds);
                foreach ($requirements as &$part) {
                    if (isset($part['demand_by_unit'])) $part['demand_by_unit'] = array_intersect_key($part['demand_by_unit'], $completed);
                }
                unset($part);
            }
            [$outputs, $summaries] = $this->outputs($requirements, $batch->input_lines, $rows, $actualUnits, true);
            if ($registered) {
                $before = $batch->actual_outputs;
                $sort = fn ($a, $b) => [$a['source_key'], $a['part_key']] <=> [$b['source_key'], $b['part_key']];
                usort($before, $sort); usort($outputs, $sort);
                if ($actualUnits !== (int) $batch->completed_unit_qty || $before !== $outputs)
                    $this->fail('outputs_frozen', '批次 '.$batch->batch_no.' 的实际产出已经登记，重提只能更正余料，不能改动已供车间加工的件数或分配。', 409);
            } else {
                $frozen = collect($requirements)->keyBy('material_id');
                foreach ($wo->materials->where('work_order_operation_id', $batch->work_order_operation_id) as $material) {
                    if (! $frozen->has($material->id)) continue;
                    // 实际产出只满足一次数量；旧批次重核余料不能重复增加 issued_qty。
                    $required = (string) ($frozen[$material->id]['required_qty'] ?? $material->required_qty);
                    $demand = $frozen[$material->id]['demand_by_unit'] ?? null;
                    $increase = $demand === null ? bcdiv(bcmul($required, (string) $actualUnits, 12), (string) $wo->planned_qty, 4)
                        : number_format(array_sum($demand), 4, '.', '');
                    $newQty = bcadd((string) $material->issued_qty, $increase, 4);
                    $material->update(['issued_qty' => $newQty]);
                }
            }
            $inputs = $batch->input_lines;
            foreach ($inputs as &$input) {
                $input = array_replace($input, $summaries[$input['source_key']]);
                if ($completedIds !== null) $input['completed_unit_ids'] = $completedIds;
            }
            unset($input);
            $batch->update(['actual_outputs' => $outputs, 'completed_unit_qty' => $actualUnits, 'input_lines' => $inputs, 'status' => 'awaiting_confirm',
                'remnant_cost_amount' => '0.0000', 'net_cost_amount' => '0.0000', 'pool_measure' => '0.00000000',
                'business_version' => (int) $batch->business_version + 1, 'settlement_key' => $key, 'settlement_hash' => $hash,
                'remark' => $data['remark'] ?? $batch->remark]);
            app(CuttingRemnantReceiptService::class)->submitForBatch($batch, $data['remnants'] ?? [], $actor);
            $wo->update(['business_version' => (int) $wo->business_version + 1]);
            if (! $registered) $this->workOrders->log($wo, 'cutting_outputs_registered', $wo->status, $wo->status,
                '开料批次 '.$batch->batch_no.' 已登记 '.$actualUnits.' 套合格产出及实际余料并结算', $actor, ['cutting_batch_id' => $batch->id]);
            return $this->batch($batch->fresh(), $amounts, $actor);
        }, 5);
    }

    public function batch(MfgCuttingBatch $batch, bool $amounts, object $actor): array
    {
        $row = $batch->only(['id', 'batch_no', 'work_order_id', 'work_order_operation_id', 'status', 'business_version', 'unit_qty', 'completed_unit_qty',
            'input_lines', 'planned_outputs', 'actual_outputs', 'remnants', 'input_cost_amount', 'remnant_cost_amount', 'net_cost_amount',
            'issued_by_name', 'settled_by_name', 'issued_at', 'settled_at', 'remark']);
        $row += app(CuttingRemnantReceiptService::class)->batchConfirmation($batch, $amounts, $actor);
        $row['unit_ids'] = array_map('intval', data_get($batch->input_lines, '0.unit_ids', []));
        $row['completed_unit_ids'] = array_map('intval', data_get($batch->input_lines, '0.completed_unit_ids', []));
        $row['units'] = MfgWorkOrderUnit::where('work_order_id', $batch->work_order_id)->whereIn('id', $row['unit_ids'])
            ->orderBy('unit_no')->get(['id', 'unit_no', 'serial_no'])->toArray();
        $row['status_label'] = ['issued' => '切割中，待登记', 'awaiting_confirm' => '待下料人登记结算', 'settled' => '已结算'][$batch->status] ?? $batch->status;
        if ($batch->status !== 'settled') foreach (['remnant_cost_amount', 'net_cost_amount'] as $field) $row[$field] = null;
        $row['summaries'] = array_map(fn ($input) => array_intersect_key($input, array_flip(['source_key', 'input_measure', 'output_measure', 'suggested_remnant', 'measure_unit', 'warnings'])), $batch->input_lines);
        $row['warnings'] = collect($row['summaries'])->merge($batch->remnants ?? [])->flatMap(fn ($line) => $line['warnings'] ?? [])->unique()->values()->all();
        return $this->publicData($row, $amounts);
    }

    private function plan(MfgWorkOrder $wo, array $data, bool $lock = false): array
    {
        $op = MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->where('execution_context', 'production')->whereKey($data['operation_id'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $op) $this->fail('operation_invalid', '请选择本工单实际存在的车间工序。');
        $unitIds = $this->selectedUnits($wo, (int) $op->id, $data, $lock);
        $unitQty = count($unitIds);
        $requirements = $this->requirements($wo, (int) $op->id, $unitIds);
        if (! $requirements) $this->fail('no_cutting_material', '这道工序没有冻结的板材或管材开料需求。');
        $allowed = array_unique(array_column($requirements, 'item_id'));
        $seen = []; $physicalIds = []; $sources = []; $balanceRemaining = []; $costRemaining = [];
        $requested = $data['sources'];
        usort($requested, fn ($a, $b) => [(int) $a['item_id'], (int) $a['inventory_balance_id'], (int) ($a['physical_material_id'] ?? 0), $a['source_key']]
            <=> [(int) $b['item_id'], (int) $b['inventory_balance_id'], (int) ($b['physical_material_id'] ?? 0), $b['source_key']]);
        if ($lock) Item::query()->whereIn('id', array_column($requested, 'item_id'))->orderBy('id')->lockForUpdate()->get(['id']);
        foreach ($requested as $row) {
            $key = (string) $row['source_key'];
            if (isset($seen[$key]) || ! in_array((int) $row['item_id'], $allowed, true)) $this->fail('source_invalid', '来源编号重复或不是本道工序冻结的原料。');
            $seen[$key] = true;
            $item = $this->sourceItem($wo, (int) $row['item_id'], $lock);
            $query = $this->sourceQuery($item)->where('erp_inventory_balances.id', $row['inventory_balance_id']);
            if ($item->materialManagementMode() === 'physical') $query->where('cut_physical.id', (int) ($row['physical_material_id'] ?? 0));
            elseif ($row['physical_material_id'] ?? null) $this->fail('source_invalid', '管材不能引用板材实物身份。');
            $balance = $query->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (! $balance) $this->fail('source_unavailable', '所选来源已被占用或不在可用仓库中，请重新选料。');
            $snapshot = data_get(collect(data_get($wo->bom_snapshot, 'items', []))->firstWhere('component_item_id', (int) $item->id), 'cutting_quantity_snapshot', []);
            $stock = array_replace(['thickness_mm' => data_get($snapshot, 'dimensions.thickness_mm')], $snapshot['stock_dimensions'] ?? []);
            $source = $this->source($balance, $item, $stock);
            if (! hash_equals($source['source_version'], (string) $row['source_version'])) $this->fail('source_changed', '来源库存、实物尺寸或版本已变化，请重新选料。', 409);
            $qty = CuttingDecimal::value($row['qty']);
            $this->assertSourceQuantity($source, $qty);
            $inventoryQty = $this->inventoryQuantity($source, $qty);
            if ($source['physical_material_id']) {
                if (in_array($source['physical_material_id'], $physicalIds, true)) $this->fail('source_duplicate', '同一张板不能重复选择。');
                $physicalIds[] = $source['physical_material_id'];
                if ($lock) $this->physicals->assertPhysicalNotInOpenDocument($source['physical_material_id']);
            }
            $id = $source['inventory_balance_id'];
            $balanceRemaining[$id] ??= $source['inventory_available_qty'];
            $costRemaining[$id] ??= ['qty' => (string) $balance->quantity_on_hand, 'cost' => (string) $balance->inventory_value];
            if (bccomp($inventoryQty, $balanceRemaining[$id], 8) > 0) $this->fail('stock_short', '同一库存来源的累计领入数量超过可用量。');
            $cost = $source['physical_material_id'] ? $source['cost_amount'] : CuttingDecimal::share($costRemaining[$id]['cost'], $costRemaining[$id]['qty'], $inventoryQty);
            if (bccomp($cost, $costRemaining[$id]['cost'], 4) > 0) $this->fail('source_cost_invalid', '所选实物成本超过来源余额，请先核对库存成本。');
            $costRemaining[$id] = ['qty' => bcsub($costRemaining[$id]['qty'], $inventoryQty, 8), 'cost' => bcsub($costRemaining[$id]['cost'], $cost, 4)];
            $balanceRemaining[$id] = bcsub($balanceRemaining[$id], $inventoryQty, 8);
            $sources[] = array_replace($source, ['source_key' => $key, 'qty' => $qty, 'inventory_qty' => $inventoryQty, 'cost_amount' => $cost, 'unit_ids' => $unitIds,
                'input_measure' => CuttingDecimal::measureProduct($qty, $source['measure_qty'])]);
        }
        if (! $sources) $this->fail('source_required', '请选择实际领入的板材或管材来源。');
        $assignments = $data['assignments'] ?? $this->suggest($requirements, $sources, $unitQty);
        [$outputs, $summaries] = $this->outputs($requirements, $sources, $assignments, $unitQty);
        foreach ($sources as &$source) $source = array_replace($source, $summaries[$source['source_key']]);
        unset($source);
        $total = '0.0000';
        foreach ($sources as $source) $total = bcadd($total, $source['cost_amount'], 4);
        return ['work_order_id' => (int) $wo->id, 'business_version' => (int) $wo->business_version, 'operation_id' => (int) $op->id,
            'unit_qty' => $unitQty, 'unit_ids' => $unitIds, 'requirements' => $requirements, 'sources' => $sources, 'assignments' => $outputs,
            'summaries' => array_values($summaries), 'input_cost_amount' => $total,
            'warnings' => collect($summaries)->flatMap(fn ($line) => $line['warnings'])->unique()->values()->all()];
    }

    public function assertSourceQuantity(array $source, string $qty): void
    {
        if (in_array($source['unit_kind'], ['m', 'm2'], true) && bccomp($qty, bcadd($qty, '0', 4), 8) !== 0)
            $this->fail('stock_precision_invalid', '领用的库存数量最多保留四位小数。');
        if ((! empty($source['physical_material_id']) || in_array($source['unit_kind'], ['sheet', 'root'], true)) && bccomp($qty, '1', 8) !== 0)
            $this->fail('whole_source_required', '整板、整根和实物余料须逐件登记，每条来源数量必须为一。');
    }

    /** 四位库存数的实际米数或平方米数允许带十二位小数，按批次 JSON 冻结后供过账反算。 */
    private function metricMeasure(string $quantity, array $spec): string
    {
        return CuttingDecimal::measureProduct($quantity, CuttingQuantityCalculator::metricFactor($spec));
    }

    /** 只有领用单位按件且库存按物理量计量时，才从单件实际面积或长度折回库存基本单位。 */
    public function inventoryQuantity(array $source, string $qty): string
    {
        return in_array($source['unit_kind'], ['sheet', 'root'], true) && in_array($source['inventory_unit_kind'] ?? null, ['m2', 'm'], true)
            ? CuttingQuantityCalculator::inventoryFromMeasure(bcmul((string) $source['measure_qty'], $qty, 12), $source) : $qty;
    }

    /** 用未截断的基准耗用向上取至库存最小粒度，反乘时保留四位数量与八位因子的全部乘积。 */
    private function requiredStock(string $measure, array $source): string
    {
        $factor = CuttingQuantityCalculator::metricFactor($source);
        $qty = bcdiv($measure, $factor, 4);
        return bccomp(bcmul($qty, $factor, 12), $measure, 12) < 0 ? bcadd($qty, '0.0001', 4) : $qty;
    }

    private function requirements(MfgWorkOrder $wo, int $operationId, ?array $unitIds = null): array
    {
        $lines = collect(data_get($wo->bom_snapshot, 'items', []))->keyBy('id');
        $remainingQty = $this->remainingUnits($wo, $operationId)['qty'];
        $issues = app(MaterialIssueService::class);
        $prepared = $unitIds ? MaterialDeliveryService::preparedByUnit($operationId) : [];
        // 规格只用于区分同名原料。按用量录入的 BOM 直接采用工单定额，不从主档补造零件尺寸。
        $items = Item::query()->whereIn('id', $wo->materials->where('work_order_operation_id', $operationId)->pluck('component_item_id')->unique())
            ->get(['id', 'spec', 'model'])->keyBy('id');
        $out = [];
        foreach ($wo->materials->where('work_order_operation_id', $operationId) as $material) {
            // 下料人自选真实原料或余料；数量来源与实物来源共用冻结的加工要求。
            if (! in_array($material->cutting_mode, ['sheet', 'length'], true) || (float) $material->required_qty <= 0) continue;
            // 同一道焊接可以直接领管、再按批次切板。按所选台号排除已经直领或配齐的行，避免再次扣同一份料。
            $demand = null;
            if ($unitIds && ((float) $material->issued_qty > 0 || isset($prepared[$material->id])
                    || isset($wo->bom_snapshot['delivery_extra_qty'][$material->id]))) {
                $demand = $issues->remainingByUnit($material, $wo, $unitIds, $prepared[$material->id] ?? []);
                if (! $demand) continue;
            }
            $line = $lines->get($material->bom_item_id) ?? [];
            $snapshot = $line['cutting_quantity_snapshot'] ?? [];
            if (isset($snapshot['mode']) && $snapshot['mode'] !== $material->cutting_mode) $this->fail('material_policy_changed', '工单用料与冻结的下料方式不一致。');
            $dimension = $snapshot['dimensions'] ?? [];
            $total = ($snapshot['quantity_basis'] ?? null) === 'total_length' && (float) ($snapshot['total_length_mm'] ?? 0) > 0;
            $byQty = ! $total && ((float) ($dimension['length_mm'] ?? 0) <= 0 || empty($dimension['piece_qty'])
                || ($material->cutting_mode === 'sheet' && (float) ($dimension['width_mm'] ?? 0) <= 0));
            $warnings = $snapshot['warnings'] ?? [];
            $ratio = (string) $material->qty_ratio;
            if ($byQty) {
                $measure = bcdiv((string) $material->required_qty, (string) max(1, (int) $wo->planned_qty), 8);
                $ratio = '1';
                $warnings[] = $material->component_item_name.' 缺少完整下料尺寸或件数，按工单单台用量估算。';
            } elseif ($total) {
                $measure = bcdiv((string) $snapshot['total_length_mm'], '1000', 8);
            } else {
                $measure = $material->cutting_mode === 'sheet'
                    ? bcdiv(bcmul((string) $dimension['length_mm'], (string) $dimension['width_mm'], 4), '1000000', 10)
                    : bcdiv((string) $dimension['length_mm'], '1000', 8);
                if (bccomp($ratio, bcadd($ratio, '0', 0), 6) !== 0) $this->fail('cutting_ratio_invalid', '整件开料需求不能分配为不足一件的比例。');
            }
            $count = $total || $byQty ? 1 : (int) $dimension['piece_qty'];
            if ($count < 1 || $count > 1000) $this->fail('cutting_snapshot_invalid', '冻结板件／管件数不在支持范围内。');
            for ($index = 1; $index <= $count; $index++) {
                $out[] = ['material_id' => (int) $material->id, 'operation_id' => $operationId, 'item_id' => (int) $material->component_item_id,
                    'item_code' => $material->component_item_code, 'item_name' => $material->component_item_name,
                    'unit_name' => $snapshot['unit']['name'] ?? $material->unit_name, 'unit_code' => $snapshot['unit']['code'] ?? null,
                    'cutting_measure_role' => $snapshot['cutting_measure_role'] ?? null, 'cutting_metric_factor' => $snapshot['unit_metric_factor'] ?? null,
                    'stock_dimensions' => $snapshot['stock_dimensions'] ?? null,
                    'specification' => $items->get($material->component_item_id)?->spec ?: $items->get($material->component_item_id)?->model,
                    'mode' => $material->cutting_mode, 'unit_kind' => $snapshot['unit_kind'] ?? null,
                    'quantity_basis' => $byQty ? 'quantity' : ($total ? 'total_length' : 'dimensions_pieces'),
                    'warnings' => $warnings, 'required_qty' => $material->required_qty, 'demand_by_unit' => $demand,
                    'part_key' => 'm'.$material->id.'p'.$index, 'piece_index' => $index,
                    'part_name' => ($line['remark'] ?? null) ?: (($material->cutting_mode === 'sheet' ? '板件 ' : '管件 ').($line['line_no'] ?? $material->id).'-'.$index),
                    'length_mm' => $dimension['length_mm'] ?? null, 'width_mm' => $dimension['width_mm'] ?? null,
                    'thickness_mm' => $dimension['thickness_mm'] ?? null, 'allow_rotation' => (bool) ($dimension['allow_rotation'] ?? false),
                    'per_piece_measure' => $total || $byQty ? '1.00000000' : $measure,
                    'per_unit_measure' => CuttingDecimal::measureProduct($ratio, $measure), 'per_unit_piece_qty' => $total || $byQty ? null : (int) $ratio,
                    'remaining_unit_qty' => $remainingQty];
            }
        }
        return $out;
    }

    private function requiredOutput(array $part, int $units): string
    {
        if (isset($part['demand_by_unit'])) {
            if ($part['quantity_basis'] === 'quantity') return number_format(array_sum($part['demand_by_unit']), 8, '.', '');
            $units = count($part['demand_by_unit']);
        }
        return $part['quantity_basis'] === 'dimensions_pieces'
            ? (string) ($part['per_unit_piece_qty'] * $units) : bcmul($part['per_unit_measure'], (string) $units, 8);
    }

    /** 无尺寸用量的单位是实际库存单位。按根／张填 1 应占所选来源的整根／整张，不能直接当成 1 米或 1 平方米。 */
    private function outputFactor(array $part, array $source): string
    {
        if ($part['quantity_basis'] === 'quantity') {
            return in_array($source['inventory_unit_kind'] ?? null, ['root', 'sheet'], true)
                ? (string) $source['measure_qty'] : CuttingQuantityCalculator::metricFactor($source);
        }
        return $part['per_piece_measure'];
    }

    /** 优先按几何建议，剩余的理论产出仍关联已选同料来源，绝不因此扩大领料量。 */
    private function appendOutput(array &$rows, string $sourceKey, string $partKey, string $qty): void
    {
        foreach ($rows as &$row) {
            if ($row['source_key'] !== $sourceKey || $row['part_key'] !== $partKey) continue;
            $row['qty'] = bcadd($row['qty'], $qty, 8);
            return;
        }
        unset($row);
        $rows[] = ['source_key' => $sourceKey, 'part_key' => $partKey, 'qty' => $qty];
    }

    private function suggest(array $requirements, array $sources, int $units, ?array $pending = null): array
    {
        $rows = [];
        $used = array_fill_keys(array_column($sources, 'source_key'), '0.00000000');
        $placed = [];
        // 同料混合用量和几何需求时，先给明确库存数量留出来源，避免尺寸建议挤占该份额。
        usort($requirements, fn ($a, $b) => ($b['quantity_basis'] === 'quantity') <=> ($a['quantity_basis'] === 'quantity'));
        foreach ($requirements as $part) {
            $left = $pending[$part['part_key']] ?? $this->requiredOutput($part, $units);
            $fallback = null;
            foreach ($sources as $source) {
                if ((int) $source['item_id'] !== (int) $part['item_id'] || bccomp($left, '0', 8) <= 0) continue;
                if ($fallback === null || bccomp($used[$source['source_key']], $used[$fallback['source_key']], 12) < 0) $fallback = $source;
                $room = bcsub($source['input_measure'], $used[$source['source_key']], 12);
                $factor = $this->outputFactor($part, $source);
                if (bccomp($room, '0', 12) <= 0 || bccomp($factor, '0', 12) <= 0) continue;
                $take = $this->minimum($left, bcdiv($room, $factor, $part['quantity_basis'] === 'dimensions_pieces' ? 0 : 8));
                if ($part['mode'] === 'sheet' && $part['quantity_basis'] === 'dimensions_pieces') {
                    if ($this->thicknessMismatch($part, $source)) continue;
                    if ($source['shape'] === 'RECTANGLE') {
                        $low = 0; $high = min((int) $take, 10000);
                        while ($low < $high) {
                            $middle = (int) ceil(($low + $high) / 2);
                            $candidate = array_merge($placed[$source['source_key']] ?? [], array_fill(0, $middle, $part));
                            if ($this->fitsRectangleLayout($source, $candidate)) $low = $middle; else $high = $middle - 1;
                        }
                        $take = (string) $low;
                    }
                }
                if (bccomp($take, '0', 8) <= 0) continue;
                if ($part['mode'] === 'sheet' && $part['quantity_basis'] === 'dimensions_pieces') $placed[$source['source_key']] = array_merge($placed[$source['source_key']] ?? [], array_fill(0, (int) $take, $part));
                $rows[] = ['source_key' => $source['source_key'], 'part_key' => $part['part_key'], 'qty' => $take];
                $used[$source['source_key']] = bcadd($used[$source['source_key']], bcmul($take, $factor, 12), 12);
                $left = bcsub($left, $take, 8);
            }
            if ($pending === null && bccomp($left, '0', 8) > 0) {
                if ($fallback === null) $this->fail('source_required', '请为 '.$part['part_name'].' 选择可用的同物料库存来源。');
                $key = $fallback['source_key'];
                $this->appendOutput($rows, $key, $part['part_key'], $left);
                $used[$key] = bcadd($used[$key], bcmul($left, $this->outputFactor($part, $fallback), 12), 12);
            }
        }
        return $rows;
    }

    private function thicknessMismatch(array $part, array $source): bool
    {
        $thickness = $source['dimensions']['nominal_thickness_mm'] ?? $source['dimensions']['thickness_mm'] ?? null;
        return $part['mode'] === 'sheet' && $thickness !== null && $part['thickness_mm'] !== null
            && bccomp((string) $part['thickness_mm'], (string) $thickness, 3) !== 0;
    }

    private function outputs(array $requirements, array $sources, array $rows, int $units, bool $allowUnused = false): array
    {
        $parts = collect($requirements)->keyBy('part_key');
        $inputs = collect($sources)->keyBy('source_key');
        $totals = []; $used = []; $seen = []; $outputs = []; $rectangles = []; $warnings = []; $manual = [];
        foreach ($rows as $row) {
            $part = $parts->get($row['part_key']); $input = $inputs->get($row['source_key']);
            $key = $row['source_key'].'|'.$row['part_key'];
            if (! $part || ! $input || isset($seen[$key]) || (int) $part['item_id'] !== (int) $input['item_id']) $this->fail('output_invalid', '板件／管件分配与真实原料不匹配或重复。');
            $seen[$key] = true;
            $qty = CuttingDecimal::value($row['qty'], 8, true);
            if ($part['quantity_basis'] === 'dimensions_pieces' && bccomp($qty, bcadd($qty, '0', 0), 8) !== 0) $this->fail('whole_piece_required', '实际板件和管件数必须是非负整数。');
            $warnings[$input['source_key']] = array_merge($warnings[$input['source_key']] ?? [], $part['warnings'] ?? []);
            if ($this->thicknessMismatch($part, $input)) $warnings[$input['source_key']][] = $part['part_name'].' 的厚度要求与所选板材不一致。';
            $factor = $this->outputFactor($part, $input);
            $measure = CuttingDecimal::measureProduct($qty, $factor);
            if ($part['quantity_basis'] === 'quantity') {
                // 直接填写库存数量时没有理论面积或长度可供放宽，实际件数／可用量仍须足够。
                $manual[$input['source_key']] = bcadd($manual[$input['source_key']] ?? '0', $qty, 8);
                if (bccomp($manual[$input['source_key']], (string) ($input['inventory_qty'] ?? $input['qty']), 8) > 0)
                    $this->fail('stock_short', $part['item_name'].' 按库存单位填写的用量超过本次实际领入量。');
            }
            $used[$input['source_key']] = bcadd($used[$input['source_key']] ?? '0', $measure, 12);
            $totals[$part['part_key']] = bcadd($totals[$part['part_key']] ?? '0', $qty, 8);
            $outputs[] = ['source_key' => $input['source_key'], 'part_key' => $part['part_key'], 'qty' => $qty,
                'material_id' => $part['material_id'], 'piece_index' => $part['piece_index'], 'part_name' => $part['part_name'],
                'per_piece_measure' => $factor, 'measure_qty' => $measure,
                'dimensions' => array_intersect_key($part, array_flip(['length_mm', 'width_mm', 'thickness_mm']))];
            if (bccomp($qty, '0', 8) > 0 && $part['quantity_basis'] === 'dimensions_pieces') {
                if ((int) $qty > 10000) $this->fail('qty_invalid', '单个板件分配数量过大，请分批开料。');
                for ($piece = 0; $piece < (int) $qty; $piece++) $rectangles[$input['source_key']][] = $part;
            }
        }
        foreach ($requirements as $part) {
            $needed = $this->requiredOutput($part, $units);
            if (bccomp($totals[$part['part_key']] ?? '0', $needed, 8) !== 0) $this->fail('output_incomplete', $part['part_name'].' 的分配合计必须等于本批实际套数所需数量。');
        }
        $summaries = [];
        $over = [];
        foreach ($sources as $input) {
            if (bccomp($used[$input['source_key']] ?? '0', $input['input_measure'], 12) > 0) $over[$input['item_id']] = true;
        }
        foreach ($sources as $input) {
            $measure = $used[$input['source_key']] ?? '0.00000000';
            $messages = array_merge($input['source_warnings'] ?? $input['warnings'] ?? [], $warnings[$input['source_key']] ?? []);
            if (! $allowUnused && bccomp($measure, '0', 12) <= 0) {
                if (empty($over[$input['item_id']])) $this->fail('source_unused', '每条领入来源须有实际产出，未使用来源请移除。');
                $messages[] = '来源 '.$input['source_key'].' 未单独分配产出，请按实际领用核对余料。';
            }
            if (bccomp($measure, $input['input_measure'], 12) > 0) $messages[] = '来源 '.$input['source_key'].' 的理论用量超过领入量，建议余料按零计。';
            if ($input['shape'] === 'RECTANGLE' && ! $this->fitsRectangleLayout($input, $rectangles[$input['source_key']] ?? []))
                $messages[] = '来源 '.$input['source_key'].' 按逐行排布无法容纳所选板件，请核对实际排布。';
            if ($input['mode'] === 'length') {
                foreach ($rectangles[$input['source_key']] ?? [] as $part) {
                    if (bccomp(bcdiv((string) $part['length_mm'], '1000', 8), $input['input_measure'], 8) > 0)
                        $messages[] = $part['part_name'].' 的单段长度超过来源 '.$input['source_key'].' 的长度。';
                }
            }
            $remaining = bcsub($input['input_measure'], $measure, 12);
            $suggested = CuttingRemnantReceiptService::suggestedMeasure($remaining, $input);
            $step = CuttingRemnantReceiptService::remnantStep($input);
            if ($step !== null && bccomp($remaining, $suggested, 12) > 0) {
                $difference = rtrim(rtrim(bcsub($remaining, $suggested, 12), '0'), '.');
                $messages[] = '来源 '.$input['source_key'].' 的建议余料已按库存及实物精度向下取整，尾差 '.$difference.' '.($input['mode'] === 'length' ? '米' : '平方米').'，请核对实际余料。';
            }
            $summaries[$input['source_key']] = ['source_key' => $input['source_key'], 'input_measure' => $input['input_measure'],
                'warnings' => array_values(array_unique($messages)), 'remnant_step' => $step,
                'output_measure' => $measure, 'suggested_remnant' => $suggested, 'measure_unit' => $input['measure_unit']];
        }
        return [$outputs, $summaries];
    }

    /** 保守的逐行矩形排布可证明不重叠；面积余板严格只按面积估算，不伪造坐标。 */
    private function fitsRectangleLayout(array $source, array $parts): bool
    {
        if ($source['mode'] !== 'sheet') return true;
        $stockL = (string) $source['dimensions']['length_mm']; $stockW = (string) $source['dimensions']['width_mm'];
        $x = '0'; $y = '0'; $rowHeight = '0';
        usort($parts, fn ($a, $b) => bccomp((string) $b['width_mm'], (string) $a['width_mm'], 2));
        foreach ($parts as $part) {
            $length = (string) $part['length_mm']; $width = (string) $part['width_mm'];
            if ((bccomp($length, $stockL, 2) > 0 || bccomp($width, $stockW, 2) > 0) && $part['allow_rotation']) [$length, $width] = [$width, $length];
            if (bccomp($length, $stockL, 2) > 0 || bccomp($width, $stockW, 2) > 0) return false;
            if (bccomp(bcadd($x, $length, 2), $stockL, 2) > 0) { $x = '0'; $y = bcadd($y, $rowHeight, 2); $rowHeight = '0'; }
            if (bccomp(bcadd($y, $width, 2), $stockW, 2) > 0) return false;
            $x = bcadd($x, $length, 2);
            if (bccomp($width, $rowHeight, 2) > 0) $rowHeight = $width;
        }
        return true;
    }

    private function sourceItem(MfgWorkOrder $wo, int $itemId, bool $lock = false): Item
    {
        if (! $wo->materials->contains(fn ($row) => (int) $row->component_item_id === $itemId && in_array($row->cutting_mode, ['sheet', 'length'], true))) $this->fail('item_invalid', '所选物料不在本工单冻结的开料需求中。');
        $item = Item::query()->with('unit.standardUnit')->where('status', 'enabled')->when($lock, fn ($q) => $q->lockForUpdate())->find($itemId);
        if (! $item || ($item->management_scope && $item->management_scope !== 'factory')) $this->fail('item_invalid', '开料必须选择启用的工厂物料。');
        if ($wo->materials->where('component_item_id', $itemId)->contains(fn ($material) => $material->cutting_mode !== $item->cuttingMode()))
            $this->fail('material_policy_changed', '原料当前下料模式与工单冻结需求不一致，请先核实资料。');
        if ($item->materialManagementMode() !== 'physical' && $item->serialTrackingMode() !== 'none') $this->fail('serial_source_required', '按序列号管理的原料暂不能从普通开料来源领入，请先核实实物身份。');
        $unit = $this->units->canonicalUnit($item->unit);
        $spec = $unit?->cuttingSpec();
        foreach (collect(data_get($wo->bom_snapshot, 'items', []))->where('component_item_id', $itemId) as $line) {
            $snapshot = $line['cutting_quantity_snapshot'] ?? null;
            $unitId = data_get($snapshot, 'unit.id') ?? $line['unit_id'] ?? null;
            if ((isset($snapshot['mode']) && $snapshot['mode'] !== $item->cuttingMode()) || ! $unit || ($unitId && (int) $unitId !== (int) $unit->id)
                || (isset($snapshot['cutting_measure_role']) && $snapshot['cutting_measure_role'] !== $spec['cutting_measure_role'])
                || (isset($snapshot['unit_metric_factor']) && bccomp((string) $snapshot['unit_metric_factor'], CuttingQuantityCalculator::metricFactor($spec), 8) !== 0))
                $this->fail('material_policy_changed', '原料当前下料模式或库存单位与工单冻结资料不一致，请先核实，不能重新解释原来的数量。');
        }
        return $item;
    }

    /** 可领入开料的真实来源（集中开料也用）。 */
    public function sourceQuery(Item $item)
    {
        $query = $this->availability->outboundBalanceQuery([(int) $item->id])
            ->leftJoin('erp_material_lots as cut_lot', 'cut_lot.id', '=', 'erp_inventory_balances.material_lot_id')
            ->where(fn ($q) => $q->whereNull('erp_warehouses.management_scope')->orWhere('erp_warehouses.management_scope', 'factory'))
            ->where('erp_locations.location_purpose', 'general')
            ->where('erp_inventory_balances.unit_id', $this->units->canonicalUnit($item->unit)?->id)
            ->where('erp_inventory_balances.quantity_available', '>', 0)
            ->whereRaw('(erp_inventory_balances.quantity_on_hand - erp_inventory_balances.quantity_locked - erp_inventory_balances.quantity_defective - erp_inventory_balances.quantity_pending) > 0')
            ->where(function ($q) { $q->whereNull('erp_inventory_balances.material_lot_id')->orWhere(fn ($lot) => $lot->whereColumn('cut_lot.item_id', 'erp_inventory_balances.item_id')->whereNull('cut_lot.configuration_id')->whereNull('cut_lot.stage_id')->whereIn('cut_lot.material_form', ['FULL_STOCK', 'STANDARD_LENGTH', 'REMNANT'])); })
            ->addSelect(['erp_warehouses.warehouse_name as cutting_warehouse_name', 'erp_locations.location_name as cutting_location_name',
                'cut_lot.material_form as cutting_material_form', 'cut_lot.cut_length_mm as cutting_lot_length_mm',
                'cut_lot.source_type as cutting_lot_source_type', 'cut_lot.source_id as cutting_lot_source_id']);
        if ($item->materialManagementMode() === 'physical') {
            $query->join('erp_material_holdings as cut_holding', 'cut_holding.inventory_balance_id', '=', 'erp_inventory_balances.id')
                ->join('erp_material_physicals as cut_physical', 'cut_physical.current_holding_id', '=', 'cut_holding.id')
                ->where('cut_holding.position_type', 'WAREHOUSE')->where('cut_holding.status', 'ACTIVE')->where('cut_physical.status', 'AVAILABLE')
                ->whereColumn('cut_physical.item_id', 'erp_inventory_balances.item_id')
                ->whereColumn('cut_physical.material_lot_id', 'cut_holding.material_lot_id')
                ->whereColumn('cut_physical.material_lot_id', 'erp_inventory_balances.material_lot_id')
                ->addSelect(['cut_physical.id as cutting_physical_id', 'cut_physical.physical_no as cutting_physical_no',
                    'cut_physical.dimensions as cutting_dimensions', 'cut_physical.shape as cutting_shape',
                    'cut_physical.total_cost as cutting_physical_cost', 'cut_physical.business_version as cutting_physical_version']);
        }
        return $query;
    }

    public function source(InventoryBalance $balance, Item $item, array $stockDimensions = [], ?array $heldBalances = null): array
    {
        $unit = $this->units->canonicalUnit($item->unit);
        if (! $unit) $this->fail('unit_missing', '原料必须维护真实的库存基本单位。');
        $kind = $this->quantities->unitKind($unit);
        $spec = $item->cuttingSpec();
        $metric = in_array($kind, ['m', 'm2'], true) ? CuttingQuantityCalculator::metricFactor($spec) : null;
        $mode = $item->cuttingMode();
        $warnings = [];
        $whole = ! empty($balance->cutting_physical_id) || $balance->cutting_material_form !== 'REMNANT';
        $issueKind = $whole ? ($mode === 'sheet' ? 'sheet' : 'root') : $kind;
        $pieceUnit = null;
        $receiptMeasure = ! $balance->cutting_physical_id && $whole && $metric !== null
            ? $this->receiptStockMeasure($balance, $item, $issueKind, $warnings, $pieceUnit) : null;
        $dimensions = $balance->cutting_dimensions ? (array) json_decode($balance->cutting_dimensions, true, 512, JSON_THROW_ON_ERROR) : [];
        $shape = strtoupper((string) ($balance->cutting_shape ?: ($mode === 'length' ? 'LENGTH' : '')));
        $physicalQty = $balance->cutting_physical_id ? $this->physicals->cuttingInventoryQuantity($item,
            (object) ['id' => $balance->cutting_physical_id, 'shape' => $shape, 'dimensions' => $dimensions], $balance) : null;
        // 原采购来源无法还原每张／根换算时，直接按库存单位领用，不把当前原板规格套回历史入库。
        $inventoryOnly = (bool) $warnings;
        if ($mode === 'sheet' && $item->materialManagementMode() !== 'physical') {
            if ($balance->cutting_material_form === 'REMNANT') {
                $origin = $balance->cutting_lot_source_type === 'mfg_cutting_batch' ? MfgCuttingBatch::query()->find($balance->cutting_lot_source_id) : null;
                $remnant = collect($origin?->remnants ?? [])->firstWhere('material_lot_id', (int) $balance->material_lot_id);
                $dimensions = $remnant['dimensions'] ?? [];
                $shape = $remnant['shape'] ?? 'AREA_ONLY';
            } else {
                $dimensions = $inventoryOnly ? [] : $stockDimensions;
                // 旧 BOM 没有原板尺寸时允许回读档案，绝不对余板或有身份的实物套用整板尺寸。
                if (! $inventoryOnly && ! isset($dimensions['length_mm']) && ! isset($dimensions['width_mm'])
                    && isset($spec['standard_sheet_length_mm'], $spec['standard_sheet_width_mm'])) {
                    $dimensions['length_mm'] = $spec['standard_sheet_length_mm'];
                    $dimensions['width_mm'] = $spec['standard_sheet_width_mm'];
                }
                if (! $inventoryOnly && isset($spec['standard_thickness_mm'])) $dimensions['thickness_mm'] ??= $spec['standard_thickness_mm'];
                $shape = (float) ($dimensions['length_mm'] ?? 0) > 0 && (float) ($dimensions['width_mm'] ?? 0) > 0 ? 'RECTANGLE' : 'AREA_ONLY';
                if ($receiptMeasure !== null && ($shape !== 'RECTANGLE' || bccomp($receiptMeasure, $this->rectangleArea($dimensions), 12) !== 0)) {
                    $dimensions = array_intersect_key($dimensions, array_flip(['thickness_mm', 'nominal_thickness_mm'])) + ['area_m2' => $receiptMeasure];
                    $shape = 'AREA_ONLY';
                }
                if ($shape === 'AREA_ONLY' && ! $inventoryOnly) {
                    $dimensions['area_m2'] = $receiptMeasure ?? $this->purchaseStockMeasure($item, 'sheet', $pieceUnit);
                }
            }
        }
        if ($mode === 'sheet') {
            if (! in_array($kind, ['sheet', 'm2'], true)) $this->fail('unit_invalid', '板材库存基本单位必须为定尺板片或面积计量。');
            if (! isset($dimensions['thickness_mm'])) $warnings[] = $item->item_name.' 来源缺少厚度，未核对厚度要求。';
            if ($shape === 'RECTANGLE' && (float) ($dimensions['length_mm'] ?? 0) > 0 && (float) ($dimensions['width_mm'] ?? 0) > 0) {
                $measure = $this->rectangleArea($dimensions);
            } else {
                $shape = 'AREA_ONLY';
                $measure = (string) ($dimensions['area_m2'] ?? '0');
            }
        } else {
            if (! in_array($kind, ['root', 'm'], true)) $this->fail('unit_invalid', '管材库存单位必须为定长件数或长度计量。');
            $length = $dimensions['length_mm'] ?? ($balance->cutting_physical_id || $inventoryOnly ? null : $balance->cutting_lot_length_mm);
            if ($receiptMeasure !== null) $length = bcmul($receiptMeasure, '1000', 9);
            if ((float) $length <= 0 && $whole && ! $balance->cutting_physical_id && ! $inventoryOnly)
                $length = $stockDimensions['length_mm'] ?? $item->standard_stock_length_mm;
            if ((float) $length <= 0 && $whole && ! $balance->cutting_physical_id && ! $inventoryOnly) {
                $standardMeasure = $this->purchaseStockMeasure($item, 'root', $pieceUnit);
                if ($standardMeasure !== null) $length = bcmul($standardMeasure, '1000', 9);
            }
            $dimensions = (float) $length > 0 ? ['length_mm' => bcadd((string) $length, '0', $metric === null ? 2 : 9)] : [];
            $measure = CuttingDecimal::measureProduct((string) ($length ?? '0'), '0.001');
        }
        if (bccomp($measure, '0', 12) <= 0) {
            $warnings[] = $item->item_name.($balance->cutting_material_form === 'REMNANT' ? ' 余料' : ' 原料').'缺少尺寸，按库存数量折算，件数单位暂按每件 1 估算。';
            $measure = $metric !== null ? $this->metricMeasure($physicalQty ?? '1', $spec) : '1.00000000';
            if (! $balance->cutting_physical_id && $metric !== null) {
                $whole = false;
                $issueKind = $kind;
            }
        }
        // 主档的标准根长/板幅是选料参考。若不能整除库存最小粒度（如 6 米折英尺），
        // 数量库存仍按实际库存单位领用；不得舍入出一个虚构的整根数量，实物身份也不能拆领。
        if ($whole && $physicalQty === null && $metric !== null && CuttingQuantityCalculator::exactInventoryQuantity($measure, $metric) === null) {
            $warnings[] = $item->item_name.' 的整件尺寸无法无损换算为四位库存数量，按实际库存单位领用。';
            $whole = false;
            $issueKind = $kind;
            $dimensions = array_intersect_key($dimensions, array_flip(['thickness_mm', 'nominal_thickness_mm']));
            if ($mode === 'sheet') $shape = 'AREA_ONLY';
        }
        if (! $whole && $metric !== null) $measure = $metric;
        $available = bcsub(bcsub(bcsub((string) $balance->quantity_on_hand, (string) $balance->quantity_locked, 8), (string) $balance->quantity_defective, 8), (string) $balance->quantity_pending, 8);
        $available = $this->minimum($available, (string) $balance->quantity_available);
        $held = ($heldBalances ?? MaterialDeliveryService::holds()['balances'])[(int) $balance->id] ?? 0;
        $available = bcsub($available, sprintf('%.4F', $held), 8);
        if (bccomp($available, '0', 8) < 0) $available = '0.00000000';
        // 按库存单位部分领用时展示当前可用长度或面积，不把一个库存单位的因子展示为整批尺寸。
        if (! $whole && $metric !== null) {
            $availableMeasure = CuttingDecimal::measureProduct($available, $metric);
            if ($mode === 'sheet') {
                $dimensions = array_intersect_key($dimensions, array_flip(['thickness_mm', 'nominal_thickness_mm'])) + ['area_m2' => $availableMeasure];
                $shape = 'AREA_ONLY';
            } else $dimensions = ['length_mm' => bcmul($availableMeasure, '1000', 9)];
        }
        $inventoryQty = $physicalQty ?? ($whole && $metric !== null ? CuttingQuantityCalculator::inventoryFromMeasure($measure, $spec) : '1.00000000');
        if (bccomp($inventoryQty, bcadd($inventoryQty, '0', 4), 8) !== 0)
            $this->fail('stock_precision_invalid', '整张或整根的面积／长度无法按库存四位小数无损保存，请核对来源尺寸。');
        $issueAvailable = $balance->cutting_physical_id ? (bccomp($available, $inventoryQty, 8) >= 0 ? '1.00000000' : '0.00000000')
            : ($whole ? bcdiv($available, $inventoryQty, 0) : $available);
        $version = $this->hash([(int) $balance->id, (string) $balance->quantity_on_hand, (string) $balance->quantity_locked,
            (string) $balance->quantity_defective, (string) $balance->quantity_pending, (string) $balance->inventory_value,
            (string) $balance->last_transaction_at, $balance->material_lot_id, $balance->cutting_physical_id, $balance->cutting_physical_version,
            $dimensions, $held, (int) $unit->id, $inventoryQty, $kind, $metric]);
        return ['source_key' => $balance->cutting_physical_id ? 'physical:'.$balance->cutting_physical_id : 'balance:'.$balance->id,
            'item_id' => (int) $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'specification' => $item->spec ?: $item->model,
            'material_grade' => $item->material_grade,
            'category_id' => $item->category_id, 'inventory_balance_id' => (int) $balance->id, 'physical_material_id' => $balance->cutting_physical_id ? (int) $balance->cutting_physical_id : null,
            'physical_no' => $balance->cutting_physical_no, 'source_version' => $version,
            'warehouse_id' => (int) $balance->warehouse_id, 'warehouse_name' => $balance->cutting_warehouse_name,
            'location_id' => (int) $balance->location_id, 'location_name' => $balance->cutting_location_name,
            'batch_no' => $balance->batch_no, 'material_lot_id' => $balance->material_lot_id ? (int) $balance->material_lot_id : null,
            'mode' => $mode, 'unit_kind' => $issueKind, 'unit_id' => (int) $unit->id,
            'unit_name' => $issueKind === $kind ? $unit->unit_name : ($pieceUnit['unit_name'] ?? '件'),
            'unit_code' => $issueKind === $kind ? $unit->unit_code : ($pieceUnit['unit_code'] ?? null),
            'inventory_unit_name' => $unit->unit_name, 'inventory_unit_code' => $unit->unit_code, 'unit_metric_factor' => $metric,
            'available_qty' => $issueAvailable, 'inventory_available_qty' => $available, 'inventory_unit_kind' => $kind, 'inventory_qty' => $inventoryQty, 'measure_qty' => $measure,
            'measure_unit' => $mode === 'sheet' ? 'm2' : 'm', 'dimensions' => $dimensions, 'shape' => $shape,
            'warnings' => $warnings, 'source_warnings' => $warnings,
            'material_form' => $balance->cutting_material_form ?: 'FULL_STOCK',
            'cost_amount' => $balance->cutting_physical_id ? (string) $balance->cutting_physical_cost : null] + $spec;
    }

    private function rectangleArea(array $dimensions): string
    {
        return bcdiv(bcmul((string) $dimensions['length_mm'], (string) $dimensions['width_mm'], 4), '1000000', 10);
    }

    /** 采购批次优先用到货时冻结的实际换算；缺少按件换算时回到库存单位。 */
    private function receiptStockMeasure(InventoryBalance $balance, Item $item, string $kind, array &$warnings, ?array &$pieceUnit): ?string
    {
        $batch = DB::table('erp_inventory_batches')->where('item_id', $item->id)->where('batch_no', $balance->batch_no)->first(['source_type']);
        $facts = DB::table('erp_inventory_transaction_items as fact')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'fact.transaction_id')
            ->where('fact.item_id', $item->id)->where('fact.batch_no', $balance->batch_no)->where('fact.unit_id', $balance->unit_id)
            ->where('fact.source_type', 'purchase_receipt')->where('fact.change_qty', '>', 0)->where('tx.posting_status', 'posted')
            ->whereIn('tx.transaction_type', ['purchase_receipt_posting', 'purchase_receipt_quality_release'])
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['fact.source_id', 'fact.source_item_id']);
        if ($facts->isEmpty()) {
            if ($batch?->source_type === 'purchase_receipt' || $balance->cutting_lot_source_type === 'purchase_receipt_item')
                $warnings[] = '采购批次缺少到货换算记录，按实际库存单位领用。';
            return null;
        }
        $ids = $facts->pluck('source_item_id')->filter()->unique()->sort()->values();
        if ($ids->isEmpty() || $facts->contains(fn ($fact) => ! $fact->source_item_id)) {
            $warnings[] = '采购批次无法按到货明细折算件数，按实际库存单位领用。';
            return null;
        }
        $lines = \App\Models\Erp\PurchaseReceiptItem::query()->with(['purchaseUnit.standardUnit', 'baseUnit.standardUnit'])
            ->whereIn('id', $ids)->where('item_id', $item->id)->where('batch_no', $balance->batch_no)->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        if ($lines->count() !== $ids->count()) $this->fail('source_conversion_missing', '采购库存来源与到货明细不一致，请先核对原入库事实。');
        $measure = null;
        foreach ($lines as $line) {
            $purchase = $this->units->canonicalUnit($line->purchaseUnit);
            if ((int) $this->units->canonicalUnit($line->baseUnit)?->id !== (int) $balance->unit_id
                || $facts->contains(fn ($fact) => (int) $fact->source_item_id === (int) $line->id && (int) $fact->source_id !== (int) $line->receipt_id))
                $this->fail('source_conversion_missing', '采购来源与实际到货明细或库存单位不一致，请先核对原入库事实。');
            if (! $purchase || CuttingQuantityCalculator::geometryKind($purchase->cuttingSpec()['cutting_measure_role']) !== $kind) {
                $warnings[] = '采购来源没有逐件换算，按实际库存单位领用。';
                return null;
            }
            $factor = bccomp((string) ($line->actual_base_qty ?? '0'), '0', 8) > 0 && bccomp((string) $line->receipt_qty, '0', 4) > 0
                ? bcdiv((string) $line->actual_base_qty, (string) $line->receipt_qty, 8) : (string) $line->conversion_factor_snapshot;
            if (bccomp($factor, '0', 8) <= 0 || (bccomp((string) ($line->actual_base_qty ?? '0'), '0', 8) > 0
                && bccomp(bcmul($factor, (string) $line->receipt_qty, 12), (string) $line->actual_base_qty, 12) !== 0))
                $this->fail('source_conversion_invalid', '原到货实际面积／长度不能无损换算为每件数量，请先核对采购记录。');
            if (bccomp($factor, bcadd($factor, '0', 4), 8) !== 0)
                $this->fail('stock_precision_invalid', '原到货每件数量超出库存四位小数精度，不能舍入领用。');
            if ($measure !== null && bccomp($measure, $factor, 8) !== 0)
                $this->fail('source_conversion_conflict', '同一库存批次混有不同到货换算，不能合并成统一件数，请先核对来源。');
            $pieceUnit = $measure === null || ($pieceUnit['unit_code'] ?? null) === $purchase->unit_code ? $purchase->cuttingSpec() : null;
            $measure = $factor;
        }
        return $measure !== null ? $this->metricMeasure($measure, $item->cuttingSpec()) : null;
    }

    private function purchaseStockMeasure(Item $item, string $kind, ?array &$pieceUnit): ?string
    {
        $base = $this->units->canonicalUnit($item->unit);
        if (! $base || $this->quantities->unitKind($base) !== ($kind === 'sheet' ? 'm2' : 'm')) return null;
        foreach ($this->units->activePurchaseConversions((int) $item->id)->with(['purchaseUnit.standardUnit', 'baseUnit.standardUnit'])
            ->orderByDesc('is_default')->orderBy('id')->get() as $conversion) {
            $unit = $this->units->canonicalUnit($conversion->purchaseUnit);
            if (! $unit || $unit->status !== 'enabled' || (int) $this->units->canonicalUnit($conversion->baseUnit)?->id !== (int) $base?->id) continue;
            if (CuttingQuantityCalculator::geometryKind($unit->cuttingSpec()['cutting_measure_role']) !== $kind) continue;
            $measure = CuttingDecimal::value((string) $conversion->factor);
            if (bccomp($measure, bcadd($measure, '0', 4), 8) !== 0)
                $this->fail('stock_precision_invalid', '按件采购换算超出库存四位小数精度，不能舍入领用。');
            $pieceUnit = $unit->cuttingSpec();
            return $this->metricMeasure($measure, $base->cuttingSpec());
        }
        return null;
    }

    private function selectedUnits(MfgWorkOrder $wo, int $operationId, array $data, bool $lock = false): array
    {
        $submitted = array_map('intval', (array) ($data['unit_ids'] ?? []));
        $ids = array_values(array_unique($submitted));
        sort($ids);
        if (!$ids || count($ids) !== count($submitted) || count($ids) !== (int) $data['unit_qty'])
            $this->fail('unit_selection_required', '请选择本次实际开料的设备编号，套数必须与所选编号一致。');
        CancellationProductionService::assertProductionAllowed((int) $wo->id, $ids);
        $remaining = $this->remainingUnits($wo, $operationId, $lock);
        if (count($ids) > $remaining['qty'] || array_diff($ids, $remaining['ids']))
            $this->fail('unit_selection_changed', '所选编号已安排开料、已取消或不在本道当前需求中，请刷新后重新选择。', 409);
        return $ids;
    }

    private function remainingUnits(MfgWorkOrder $wo, int $operationId, bool $lock = false): array
    {
        $units = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereIn('id', CancellationProductionService::productionUnitIds((int) $wo->id))
            ->whereNotIn('status', ['completed', 'pending_receipt', 'stored'])
            ->whereNotIn('id', DB::table('erp_mfg_unit_reports')->where('work_order_operation_id', $operationId)->where('result', 'passed')->select('unit_id'))
            ->orderBy('unit_no')->when($lock, fn ($q) => $q->lockForUpdate())->get(['id']);
        $batches = MfgCuttingBatch::query()->where('work_order_id', $wo->id)->where('work_order_operation_id', $operationId)
            ->where('status', '!=', 'cancelled')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $active = CancellationProductionService::productionUnitIds((int) $wo->id);
        $materials = $wo->materials->where('work_order_operation_id', $operationId)->filter(fn ($material) => MaterialIssueService::isCutting($material) && (float) $material->required_qty > 0);
        $issues = app(MaterialIssueService::class);
        $coverages = $materials->mapWithKeys(fn ($m) => [$m->id => $issues->cuttingCoverage($m, $wo)]);
        $covered = $materials->isEmpty() ? 0 : $materials->map(fn ($m) => $issues->coveredUnits($m, $wo))->min();
        $assigned = []; $arranged = 0.0;
        foreach ($batches as $batch) {
            $registered = in_array($batch->status, ['settled', 'awaiting_confirm'], true);
            $cohort = $registered ? data_get($batch->input_lines, '0.completed_unit_ids', data_get($batch->input_lines, '0.unit_ids'))
                : data_get($batch->input_lines, '0.unit_ids');
            $count = (int) ($registered ? $batch->completed_unit_qty : $batch->unit_qty);
            if ($cohort === null) {
                $legacy = OrderChangeLaborService::legacyUnitIds((int) $wo->id);
                $arranged += $legacy ? $count * count(array_intersect($legacy, $active)) / count($legacy) : 0;
                continue;
            }
            $cohort = array_map('intval', $cohort);
            if (! $cohort || $count <= 0) continue;
            $valid = array_intersect($cohort, $active);
            $arranged += $count * count($valid) / count($cohort);
            $assigned = array_merge($assigned, $valid);
        }
        foreach ($units as $unit) {
            if ($materials->isNotEmpty() && $materials->every(fn ($m) => ($coverages[$m->id]['units'][$unit->id] ?? 0) + 0.00001 >= 1))
                $assigned[] = (int) $unit->id;
        }
        $ids = $units->pluck('id')->map(fn ($id) => (int) $id)->diff($assigned)->values()->all();
        // 无台号历史只抵有效总份额；新记录按实际台号排除，不用实耗与 BOM 损耗定额比较。
        $qty = max(0, min(count($ids), (int) floor(count($active) - max($arranged, $covered) + 0.00001)));
        return ['ids' => $qty > 0 ? $ids : [], 'qty' => $qty];
    }

    private function lockWorkOrder(int $id): array
    {
        $origin = MfgWorkOrder::query()->findOrFail($id);
        $seen = [];
        while (! $origin->sales_order_id && $origin->source_type === 'work_order') {
            if (isset($seen[$origin->id])) $this->fail('parent_cycle', '半成品工单来源存在循环，请核实关联。');
            $seen[$origin->id] = true;
            $parentId = MfgWorkOrderLink::query()->where('child_work_order_id', $origin->id)->value('parent_work_order_id');
            if (! $parentId) break;
            $origin = MfgWorkOrder::query()->findOrFail($parentId);
        }
        $orderId = $origin->sales_order_id;
        $order = $orderId ? SalesOrder::query()->whereKey($orderId)->lockForUpdate()->firstOrFail() : null;
        $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($id);
        $wo->setRelation('materials', MfgWorkOrderMaterial::query()->where('work_order_id', $wo->id)->orderBy('id')->lockForUpdate()->get());
        $wo->setRelation('operations', MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->orderBy('sequence')->orderBy('id')->lockForUpdate()->get());
        return [$wo, $order];
    }

    private function assertActor(int $operationId, object $actor): void
    {
        $auth = app(AuthContextService::class);
        if ($auth->isSuperAdmin($actor) || in_array('production.work_order.edit', $auth->permissionCodes($actor), true)) return;
        if (! MfgTaskParticipant::query()->where('work_order_operation_id', $operationId)->where('employee_legacy_id', $this->actorId($actor))
            ->where('is_active', true)->lockForUpdate()->first(['id'])) $this->fail('permission_denied', '只能办理本人当前参与工序的开料。', 403);
    }

    public function publicData(array $data, bool $amounts): array
    {
        foreach ($data as $key => &$value) {
            if (! $amounts && ! in_array($key, ['cost_status', 'cost_status_label', 'cost_source'], true) && (str_contains((string) $key, 'cost') || in_array($key, ['request_hash', 'settlement_hash'], true))) $value = null;
            elseif (is_array($value)) $value = $this->publicData($value, $amounts);
        }
        return $data;
    }

    private function hash(array $data): string
    {
        $sort = function (array $rows) use (&$sort): array {
            if (! array_is_list($rows)) ksort($rows);
            foreach ($rows as &$row) if (is_array($row)) $row = $sort($row);
            return $rows;
        };
        return hash('sha256', json_encode($sort($data), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    private function minimum(string $a, string $b): string { return bccomp($a, $b, 8) < 0 ? $a : $b; }
}
