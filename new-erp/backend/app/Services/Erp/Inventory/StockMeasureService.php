<?php

namespace App\Services\Erp\Inventory;

use App\Models\Erp\Item;
use App\Services\Erp\CuttingQuantityCalculator;
use App\Services\Erp\MaterialPhysicalService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 管材／板材的实际长度、面积：库存数量按根／张记账，这里补算对应的米数、平方米，
 * 并负责修正入库时录错的尺寸（板材逐张实物、管材余料批次）。
 */
class StockMeasureService
{
    /** 物料的计量画像：mode=length|sheet，kind=root|m|sheet|m2；不是下料物料返回 null。 */
    public function profiles(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) return [];
        return Item::query()->with('unit.standardUnit')->whereIn('id', $ids)->get()->mapWithKeys(fn (Item $item) => [(int) $item->id => $this->profile($item)])
            ->filter()->all();
    }

    public function profile(Item $item): ?array
    {
        $mode = $item->cuttingMode();
        if (! in_array($mode, ['length', 'sheet'], true)) return null;
        $spec = $item->cuttingSpec();
        $kind = CuttingQuantityCalculator::geometryKind($spec['cutting_measure_role']);
        $standard = (float) $item->standard_stock_length_mm > 0 ? (float) $item->standard_stock_length_mm : null;
        $profile = $spec + ['mode' => $mode, 'kind' => $kind, 'standard_length_mm' => $standard, 'physical' => $item->materialManagementMode() === 'physical'];
        // 档案面积用于数量管理与收货建议。实物及余料的库存面积仍以真实记录为准。
        if ($mode === 'sheet') {
            $profile['area_per_sheet_m2'] = isset($spec['standard_sheet_length_mm'], $spec['standard_sheet_width_mm'])
                ? (float) $spec['standard_sheet_length_mm'] * (float) $spec['standard_sheet_width_mm'] / 1000000 : null;
        }
        return $profile;
    }

    /** 定长件优先批次实测长度，长度计量单位按档案折合米。 */
    public function metersPerUnit(?array $profile, ?object $lot): ?float
    {
        if (! $profile || $profile['mode'] !== 'length') return null;
        if ($profile['kind'] === 'm') return (float) CuttingQuantityCalculator::metricFactor($profile);
        if ($profile['kind'] !== 'root') return null;
        $mm = $lot && (float) $lot->cut_length_mm > 0 ? (float) $lot->cut_length_mm : $profile['standard_length_mm'];
        return $mm ? $mm / 1000 : null;
    }

    public function lots(iterable $lotIds): Collection
    {
        $ids = collect($lotIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        return $ids->isEmpty() ? collect() : DB::table('erp_material_lots')->whereIn('id', $ids)->get(['id', 'cut_length_mm', 'material_form'])->keyBy('id');
    }

    /**
     * 给一组库存余额补上米数／面积。
     * 返回 balance_id => [mode, per_unit_m, length_m, available_length_m, area_m2, available_area_m2, material_form, lot_id, lot_length_mm]
     */
    public function balanceMeasures(Collection $balances): array
    {
        $profiles = $this->profiles($balances->pluck('item_id'));
        $balances = $balances->filter(fn ($b) => isset($profiles[(int) $b->item_id]));
        if ($balances->isEmpty()) return [];
        $lots = $this->lots($balances->pluck('material_lot_id'));
        $pieceIds = $balances->filter(function ($balance) use ($profiles) {
            $profile = $profiles[(int) $balance->item_id];
            return $profile['mode'] === 'sheet' || ($profile['physical'] && $profile['kind'] === 'root');
        })->pluck('id')->map(fn ($id) => (int) $id)->all();
        $measures = [];
        if ($pieceIds) {
            DB::table('erp_material_physicals as p')->join('erp_material_holdings as h', 'h.id', '=', 'p.current_holding_id')
                ->whereIn('h.inventory_balance_id', $pieceIds)->where('h.position_type', 'WAREHOUSE')->where('h.status', 'ACTIVE')->where('p.status', 'AVAILABLE')
                ->get(['h.inventory_balance_id', 'p.item_id', 'p.shape', 'p.dimensions'])
                ->each(function ($row) use (&$measures, $profiles) {
                    $id = (int) $row->inventory_balance_id;
                    $dimensions = json_decode((string) $row->dimensions, true) ?: [];
                    $measure = ($profiles[(int) $row->item_id]['mode'] ?? null) === 'length'
                        ? (float) ($dimensions['length_mm'] ?? 0) / 1000 : $this->area($row->shape, $dimensions);
                    $measures[$id] ??= ['count' => 0, 'total' => 0.0, 'per' => $measure];
                    $measures[$id]['count']++;
                    if ($measures[$id]['per'] !== $measure || $measure <= 0) $measures[$id]['per'] = null;
                    $measures[$id]['total'] = $measure > 0 && $measures[$id]['total'] !== null ? $measures[$id]['total'] + $measure : null;
                });
        }
        $out = [];
        foreach ($balances as $b) {
            $profile = $profiles[(int) $b->item_id];
            $lot = $b->material_lot_id ? $lots->get((int) $b->material_lot_id) : null;
            $row = ['mode' => $profile['mode'], 'kind' => $profile['kind'], 'material_form' => $lot?->material_form,
                'lot_id' => $lot ? (int) $lot->id : null, 'lot_length_mm' => $lot && (float) $lot->cut_length_mm > 0 ? (float) $lot->cut_length_mm : null];
            $onHand = (float) $b->quantity_on_hand;
            $available = (float) $b->quantity_available;
            $pieces = $measures[(int) $b->id] ?? null;
            if ($profile['mode'] === 'length' && $profile['physical'] && $profile['kind'] === 'root') {
                // 同批次实物长度可以不同，不能用档案标准长度覆盖实测结果。
                $row += ['per_unit_m' => $pieces['per'] ?? null,
                    'length_m' => $onHand == 0 ? 0 : ($pieces && $pieces['count'] == $onHand ? $pieces['total'] : null),
                    'available_length_m' => $available == 0 ? 0 : ($pieces && $pieces['count'] == $available ? $pieces['total'] : null)];
            } elseif ($profile['mode'] === 'length') {
                $per = $this->metersPerUnit($profile, $lot);
                $row += ['per_unit_m' => $per,
                    'length_m' => $per === null ? null : round($onHand * $per, 8),
                    'available_length_m' => $per === null ? null : round($available * $per, 8)];
            } else {
                if ($profile['kind'] === 'm2') {
                    $factor = (float) CuttingQuantityCalculator::metricFactor($profile);
                    $area = round($onHand * $factor, 8);
                    $availableArea = round($available * $factor, 8);
                } elseif ($pieces || $profile['physical']) {
                    // 逐张实物大小可能不同，部分锁定且无法定位到具体板时不能按张数比例推算。
                    $area = $pieces && $pieces['count'] == $onHand ? $pieces['total'] : null;
                    $availableArea = $pieces && $pieces['count'] == $available ? $pieces['total'] : null;
                } else {
                    $perSheet = $lot?->material_form === 'REMNANT' || $profile['kind'] !== 'sheet' ? null : $profile['area_per_sheet_m2'];
                    $area = $perSheet === null ? null : $onHand * $perSheet;
                    $availableArea = $perSheet === null ? null : $available * $perSheet;
                }
                $row += ['area_m2' => $onHand == 0 ? 0 : $area, 'available_area_m2' => $available == 0 ? 0 : $availableArea];
            }
            $out[(int) $b->id] = $row;
        }
        return $out;
    }

    /** 实物面积（平方米）。 */
    public function area(?string $shape, $dimensions): float
    {
        $d = is_array($dimensions) ? $dimensions : (json_decode((string) $dimensions, true) ?: []);
        if (strtoupper((string) $shape) === 'AREA_ONLY') return (float) ($d['area_m2'] ?? 0);
        return (float) ($d['length_mm'] ?? 0) * (float) ($d['width_mm'] ?? 0) / 1000000;
    }

    /** 某物料在仓库里的实物（板材逐张）。 */
    public function physicals(int $itemId, array $filters = []): array
    {
        $item = Item::query()->with('unit')->findOrFail($itemId);
        $query = DB::table('erp_material_physicals as p')
            ->join('erp_material_holdings as h', 'h.id', '=', 'p.current_holding_id')
            ->join('erp_inventory_balances as b', 'b.id', '=', 'h.inventory_balance_id')
            ->join('erp_warehouses as w', 'w.id', '=', 'b.warehouse_id')
            ->join('erp_locations as l', 'l.id', '=', 'b.location_id')
            ->leftJoin('erp_material_lots as lot', 'lot.id', '=', 'p.material_lot_id')
            ->where('p.item_id', $itemId)->where('h.position_type', 'WAREHOUSE')->where('p.status', 'AVAILABLE')
            ->when(trim((string) ($filters['keyword'] ?? '')) !== '', fn ($q) => $q->where('p.physical_no', 'like', '%'.trim((string) $filters['keyword']).'%'))
            ->when($filters['physical_id'] ?? null, fn ($q, $id) => $q->where('p.id', (int) $id))
            ->when($filters['batch_no'] ?? null, fn ($q, $batch) => $q->where('b.batch_no', $batch))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('b.warehouse_id', $id))
            ->when($filters['location_id'] ?? null, fn ($q, $id) => $q->where('b.location_id', $id))
            ->orderBy('b.batch_no')->orderBy('p.id');
        $columns = ['p.id', 'p.physical_no', 'p.shape', 'p.dimensions', 'p.status', 'p.first_cut_at', 'p.business_version', 'p.total_cost',
            'lot.material_form', 'b.batch_no', 'b.warehouse_id', 'w.warehouse_name', 'b.location_id', 'l.location_code', 'l.location_name'];
        $present = function ($row) use ($item) {
            $d = json_decode((string) $row->dimensions, true) ?: [];
            return ['id' => (int) $row->id, 'physical_no' => $row->physical_no, 'shape' => $row->shape, 'dimensions' => $d, 'status' => $row->status,
                'area_m2' => round($this->area($row->shape, $d), 8), 'material_form' => $row->material_form, 'batch_no' => $row->batch_no,
                'length_m' => $item->cuttingMode() === 'length' ? bcdiv((string) ($d['length_mm'] ?? '0'), '1000', 8) : null,
                'inventory_qty' => app(MaterialPhysicalService::class)->inventoryQuantity($item, $row),
                'warehouse_id' => (int) $row->warehouse_id, 'warehouse_name' => $row->warehouse_name,
                'location_id' => (int) $row->location_id, 'location_code' => $row->location_code, 'location_name' => $row->location_name,
                'business_version' => (int) $row->business_version, 'total_cost' => (string) $row->total_cost,
                'editable' => $row->first_cut_at === null];
        };
        if (! empty($filters['pagination'])) {
            $page = $query->paginate($filters['per_page'] ?? 10, $columns, 'page', $filters['page'] ?? 1);
            $page->setCollection($page->getCollection()->map($present));
            return $page->toArray();
        }
        return $query->limit(500)->get($columns)->map($present)->all();
    }

    /** 修改一张板（实物）的长宽厚：只能改还在仓库、没切过、没被未完成单据占用的。 */
    public function updatePhysicalDimensions(int $id, array $data, object $actor): array
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            $physical = DB::table('erp_material_physicals')->where('id', $id)->lockForUpdate()->first();
            if (! $physical) $this->fail('physical', '实物不存在。');
            if (isset($data['expected_version']) && (int) $data['expected_version'] !== (int) $physical->business_version) $this->fail('expected_version', '这张板刚被别人改过，请刷新后再改。');
            $item = Item::query()->with('unit')->findOrFail((int) $physical->item_id);
            if ($item->cuttingMode() !== 'sheet') $this->fail('physical', '只有板材实物可以修改长宽厚。');
            if ($physical->status !== 'AVAILABLE' || $physical->first_cut_at !== null) $this->fail('physical', '这张板已经领去开料或切过了，不能再改尺寸。');
            $holding = DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first();
            if (! $holding || $holding->position_type !== 'WAREHOUSE' || ! $holding->inventory_balance_id) $this->fail('physical', '这张板不在仓库里，不能改尺寸。');
            app(MaterialPhysicalService::class)->assertPhysicalNotInOpenDocument($id);
            $balance = DB::table('erp_inventory_balances')->where('id', $holding->inventory_balance_id)->first();
            $this->assertNotCounting($balance);
            $old = json_decode((string) $physical->dimensions, true) ?: [];
            $new = $old;
            unset($new['area_m2']);
            foreach (['length_mm', 'width_mm', 'thickness_mm'] as $key) $new[$key] = $this->mm($data[$key] ?? null, $key);
            if (isset($old['nominal_thickness_mm']) && ! isset($data['nominal_thickness_mm'])) $new['nominal_thickness_mm'] = $old['nominal_thickness_mm'];
            if (isset($data['nominal_thickness_mm']) && $data['nominal_thickness_mm'] !== '') $new['nominal_thickness_mm'] = $this->mm($data['nominal_thickness_mm'], 'nominal_thickness_mm');
            $physicals = app(MaterialPhysicalService::class);
            if (bccomp($physicals->inventoryQuantity($item, $physical), $physicals->inventoryQuantity($item, ['shape' => 'RECTANGLE', 'dimensions' => $new]), 8) !== 0) {
                $this->fail('dimensions', '修改尺寸会改变库存基本数量，请通过正式库存调整同时核对数量与实物，不能只改实物尺寸。');
            }
            DB::table('erp_material_physicals')->where('id', $id)->update([
                'dimensions' => json_encode($new, JSON_THROW_ON_ERROR), 'shape' => 'RECTANGLE',
                'business_version' => (int) $physical->business_version + 1, 'updated_at' => now(),
            ]);
            $this->log('material_physical_dimensions', 'erp_material_physicals', $id,
                ['physical_no' => $physical->physical_no, 'shape' => $physical->shape, 'dimensions' => $old],
                ['physical_no' => $physical->physical_no, 'shape' => 'RECTANGLE', 'dimensions' => $new], $data['reason'] ?? null, $actor);
            return ['id' => $id, 'physical_no' => $physical->physical_no, 'dimensions' => $new, 'area_m2' => round($this->area('RECTANGLE', $new), 8),
                'business_version' => (int) $physical->business_version + 1];
        });
    }

    /** 修改一批管材余料（或带实际长度的批次）的每根长度。 */
    public function updateLotLength(int $lotId, array $data, object $actor): array
    {
        return DB::transaction(function () use ($lotId, $data, $actor) {
            $lot = DB::table('erp_material_lots')->where('id', $lotId)->lockForUpdate()->first();
            if (! $lot) $this->fail('lot', '材料批次不存在。');
            $item = Item::query()->with('unit')->findOrFail((int) $lot->item_id);
            $profile = $this->profile($item);
            if (! $profile || $profile['mode'] !== 'length' || $profile['kind'] !== 'root') $this->fail('lot', '只有按根记账的管材批次可以修改每根长度。');
            if ((float) $lot->cut_length_mm <= 0) $this->fail('lot', '这批整根管按物料档案的「标准原料长度」计算，请到物料档案里改。');
            $balances = DB::table('erp_inventory_balances')->where('material_lot_id', $lotId)->lockForUpdate()->get();
            if ($balances->sum(fn ($b) => (float) $b->quantity_on_hand) <= 0) $this->fail('lot', '这批管已经没有库存了，不用再改长度。');
            foreach ($balances as $balance) {
                if ((float) $balance->quantity_locked > 0 || (float) $balance->quantity_pending > 0) $this->fail('lot', '这批管有被锁定或待处理的数量，处理完再改长度。');
                $this->assertNotCounting($balance);
            }
            $length = $this->mm($data['length_mm'] ?? null, 'length_mm');
            $old = (string) $lot->cut_length_mm;
            DB::table('erp_material_lots')->where('id', $lotId)->update(['cut_length_mm' => $length, 'updated_at' => now()]);
            $this->log('material_lot_length', 'erp_material_lots', $lotId, ['lot_no' => $lot->lot_no, 'cut_length_mm' => $old],
                ['lot_no' => $lot->lot_no, 'cut_length_mm' => $length], $data['reason'] ?? null, $actor);
            return ['lot_id' => $lotId, 'lot_no' => $lot->lot_no, 'cut_length_mm' => (float) $length];
        });
    }

    private function assertNotCounting(?object $balance): void
    {
        if (! $balance) return;
        $stocktake = DB::table('erp_inventory_stocktakes')->where('stocktake_status', 'counting')->where('warehouse_id', $balance->warehouse_id)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $balance->location_id))->value('stocktake_no');
        if ($stocktake) $this->fail('stock', "该仓库/库位正在盘点（{$stocktake}），盘点完成或取消后再改尺寸。");
    }

    private function mm($value, string $field): string
    {
        $value = trim((string) $value);
        $scale = str_ends_with($field, 'thickness_mm') ? 3 : 2;
        if (! preg_match('/^\d{1,8}(?:\.\d{1,'.$scale.'})?$/D', $value) || bccomp($value, '0', $scale) <= 0) $this->fail($field, "尺寸必须大于 0（单位毫米），最多 {$scale} 位小数。");
        return bcadd($value, '0', $scale);
    }

    private function log(string $action, string $table, int $id, array $old, array $new, ?string $reason, object $actor): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'inventory', 'action' => $action, 'target_type' => $table, 'target_id' => $id,
            'old_snapshot' => json_encode($old, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'new_snapshot' => json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => mb_substr(trim((string) $reason) ?: '修正入库尺寸', 0, 200), 'operator_id' => $actor->legacy_id ?? $actor->id ?? null,
            'operator_name' => $actor->nickname ?? $actor->username ?? null, 'created_at' => now(),
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
