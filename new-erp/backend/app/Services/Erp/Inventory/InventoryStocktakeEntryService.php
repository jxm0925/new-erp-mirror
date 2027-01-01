<?php

namespace App\Services\Erp\Inventory;

use App\Models\Erp\InventoryAdjustmentSerial;
use App\Models\Erp\InventoryAdjustmentItemPhysical;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\InventoryStocktakeEntry;
use App\Models\Erp\InventoryStocktakeLine;
use App\Models\Erp\Item;
use App\Services\Erp\MaterialPhysicalService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 盘点逐件处理：序列号物料逐个编号、实物物料逐张盘点。
 * 开盘拍快照（在账件 + 已被业务占用的只读件），录入时标记在/不在、补录账外新件，
 * 完成时生成最多两条“盘点差异”调整明细（减少行带编号/实物，增加行带新编号/新实物），复用调整单的校验与过账。
 */
class InventoryStocktakeEntryService
{
    public const MAX_ENTRIES = 20000;
    /** 仍在库但已被业务占用的序列号状态：只读显示，按账面计，不参与差异。 */
    public const LOCKED_SERIAL_STATUSES = ['shipment_reserved', 'staged', 'quality_hold', 'repair'];
    public const LOCKED_PHYSICAL_STATUSES = ['RESERVED'];

    public function countMode(Item $item): string
    {
        if ($item->materialManagementMode() === 'physical') return 'physical';
        return in_array($item->serialTrackingMode(), ['required', 'optional'], true) ? 'serial' : 'quantity';
    }

    /** 开盘：为逐件行写入快照，返回写入件数；超过上限时整笔回滚，提示缩小范围。 */
    public function snapshot(InventoryStocktakeLine $line, InventoryBalance $balance, int $written): int
    {
        $now = now();
        $rows = $this->sourceRows($line, $balance);
        if ($written + $rows->count() > self::MAX_ENTRIES) {
            throw ValidationException::withMessages(['warehouse_id' => '盘点范围内逐件管理的序列号/实物超过 '.self::MAX_ENTRIES.' 件，请按库位分批盘点。']);
        }
        foreach ($rows->chunk(500) as $chunk) {
            InventoryStocktakeEntry::query()->insert($chunk->map(fn ($row) => [
                'stocktake_id' => $line->stocktake_id, 'line_id' => $line->id, 'entry_type' => $line->count_mode,
                'inventory_serial_id' => $row['inventory_serial_id'] ?? null, 'serial_no' => $row['serial_no'] ?? null,
                'material_physical_id' => $row['material_physical_id'] ?? null, 'physical_label' => $row['physical_label'] ?? null,
                'book_present' => true, 'counted_present' => null, 'is_new' => false, 'is_locked' => $row['is_locked'],
                'book_status' => $row['book_status'], 'dimensions' => $row['dimensions'] ?? null, 'total_cost' => $row['total_cost'] ?? null,
                'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
        $numbered = $line->count_mode === 'physical'
            ? $this->physicalQuantity(Item::query()->findOrFail($line->item_id), $rows) : (string) $rows->count();
        if ($line->count_mode === 'physical' && bccomp((string) $line->book_qty, $numbered, 4) !== 0) {
            throw ValidationException::withMessages(['stock' => '逐件实物对应的库存数量与账面不一致，请先核对实物和库存。']);
        }
        $line->update(['unnumbered_book_qty' => max(0, round((float) $line->book_qty - (float) $numbered, 4))]);
        return $rows->count();
    }

    private function sourceRows(InventoryStocktakeLine $line, InventoryBalance $balance): \Illuminate\Support\Collection
    {
        if (! $balance->id) return collect();
        return $this->sourceQuery($line, $balance)->get()->map(fn ($row) => $this->sourceEntry($line, $row));
    }

    private function sourceQuery(InventoryStocktakeLine $line, InventoryBalance $balance): \Illuminate\Database\Query\Builder
    {
        if ($line->count_mode === 'serial') {
            return DB::table('erp_inventory_serials')->where('inventory_balance_id', $balance->id ?? 0)
                ->whereIn('serial_status', array_merge(['available'], self::LOCKED_SERIAL_STATUSES))
                ->orderBy('serial_no')->select(['id', 'serial_no', 'serial_status']);
        }
        return DB::table('erp_material_physicals as physical')
            ->join('erp_material_holdings as holding', 'holding.id', '=', 'physical.current_holding_id')
            ->where('holding.inventory_balance_id', $balance->id ?? 0)->where('holding.position_type', 'WAREHOUSE')->where('holding.status', 'ACTIVE')
            ->whereIn('physical.status', array_merge(['AVAILABLE'], self::LOCKED_PHYSICAL_STATUSES))
            ->orderBy('physical.physical_no')->select(['physical.id', 'physical.physical_no', 'physical.dimensions', 'physical.total_cost', 'physical.status']);
    }

    private function sourceEntry(InventoryStocktakeLine $line, object $row): array
    {
        return $line->count_mode === 'serial' ? [
            'inventory_serial_id' => $row->id, 'serial_no' => $row->serial_no, 'book_status' => $row->serial_status,
            'is_locked' => $row->serial_status !== 'available',
        ] : [
            'material_physical_id' => $row->id, 'physical_label' => mb_substr($row->physical_no.' '.$this->dimensionText(json_decode((string) $row->dimensions, true)), 0, 160),
            'dimensions' => $row->dimensions, 'total_cost' => $row->total_cost, 'book_status' => $row->status,
            'is_locked' => $row->status !== 'AVAILABLE',
        ];
    }

    public function previewStatsFor(\Illuminate\Support\Collection $lines): array
    {
        $serialIds = $lines->where('count_mode', 'serial')->pluck('inventory_balance_id')->filter()->unique();
        $physicalIds = $lines->where('count_mode', 'physical')->pluck('inventory_balance_id')->filter()->unique();
        $serials = $serialIds->isEmpty() ? collect() : DB::table('erp_inventory_serials')->whereIn('inventory_balance_id', $serialIds)
            ->whereIn('serial_status', array_merge(['available'], self::LOCKED_SERIAL_STATUSES))->groupBy('inventory_balance_id')
            ->selectRaw("inventory_balance_id, SUM(serial_status = 'available') AS book, SUM(serial_status <> 'available') AS locked")->get()->keyBy('inventory_balance_id');
        $physicals = $physicalIds->isEmpty() ? collect() : DB::table('erp_material_physicals as physical')
            ->join('erp_material_holdings as holding', 'holding.id', '=', 'physical.current_holding_id')
            ->whereIn('holding.inventory_balance_id', $physicalIds)->where('holding.position_type', 'WAREHOUSE')->where('holding.status', 'ACTIVE')
            ->whereIn('physical.status', array_merge(['AVAILABLE'], self::LOCKED_PHYSICAL_STATUSES))->groupBy('holding.inventory_balance_id')
            ->selectRaw("holding.inventory_balance_id, SUM(physical.status = 'AVAILABLE') AS book, SUM(physical.status <> 'AVAILABLE') AS locked")->get()->keyBy('inventory_balance_id');
        return $lines->mapWithKeys(function ($line) use ($serials, $physicals) {
            $row = ($line->count_mode === 'serial' ? $serials : $physicals)->get($line->inventory_balance_id);
            $book = (int) ($row->book ?? 0); $locked = (int) ($row->locked ?? 0);
            // 实物没有无编号数量；浏览只聚合件数，正式保存快照时再逐件校验库存基本数量。
            $unnumbered = $line->count_mode === 'serial' ? max(0, round((float) $line->book_qty - $book - $locked, 4)) : 0;
            return [$line->source_key => ['stats' => array_merge($this->emptyStats(), ['book' => $book, 'undecided' => $book, 'locked' => $locked]),
                'unnumbered_book_qty' => $unnumbered]];
        })->all();
    }

    public function paginateSource(InventoryStocktakeLine $line, InventoryBalance $balance, array $filters): LengthAwarePaginator
    {
        $query = $this->sourceQuery($line, $balance);
        $status = $line->count_mode === 'serial' ? 'serial_status' : 'physical.status';
        $available = $line->count_mode === 'serial' ? 'available' : 'AVAILABLE';
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') $query->where($line->count_mode === 'serial' ? 'serial_no' : 'physical.physical_no', 'like', '%'.$keyword.'%');
        if (($filters['filter'] ?? null) === 'undecided') $query->where($status, $available);
        if (($filters['filter'] ?? null) === 'locked') $query->where($status, '<>', $available);
        if (in_array($filters['filter'] ?? null, ['new', 'missing'], true)) $query->whereRaw('1 = 0');
        $paginator = $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $paginator->setCollection($paginator->getCollection()->map(function ($row) use ($line) {
            $data = $this->sourceEntry($line, $row);
            if (isset($data['dimensions']) && is_string($data['dimensions'])) $data['dimensions'] = json_decode($data['dimensions'], true);
            // 负 ID 只表示尚未保存的库存来源；保存时服务端按来源身份映射到正式盘点逐件记录。
            return new InventoryStocktakeEntry(['id' => -(int) $row->id, 'entry_type' => $line->count_mode,
                'book_present' => true, 'counted_present' => null, 'is_new' => false] + $data);
        }));
        return $paginator;
    }

    public function paginateStored(InventoryStocktakeLine $line, array $filters): LengthAwarePaginator
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $filter = $filters['filter'] ?? null;
        return $line->entries()
            ->when($keyword !== '', fn ($q) => $q->where(fn ($w) => $w->where('serial_no', 'like', '%'.$keyword.'%')->orWhere('physical_label', 'like', '%'.$keyword.'%')))
            ->when($filter === 'undecided', fn ($q) => $q->where('book_present', true)->where('is_locked', false)->whereNull('counted_present'))
            ->when($filter === 'missing', fn ($q) => $q->where('book_present', true)->where('is_locked', false)->where('counted_present', false))
            ->when($filter === 'new', fn ($q) => $q->where('is_new', true))
            ->when($filter === 'locked', fn ($q) => $q->where('is_locked', true))
            ->orderBy('is_new')->orderBy('is_locked')->orderBy('id')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
    }

    /** 录入逐件结果后按快照重算行实盘数；未全部确认时实盘数为空，完成盘点会提示未盘。 */
    public function saveLine(InventoryStocktakeLine $line, array $input, ?int $operatorId): void
    {
        $now = now();
        $entries = InventoryStocktakeEntry::query()->where('line_id', $line->id);
        if (array_key_exists('mark_all_present', $input) && $input['mark_all_present'] !== null) {
            (clone $entries)->where('is_new', false)->where('is_locked', false)
                ->update(['counted_present' => (bool) $input['mark_all_present'], 'counted_by' => $operatorId, 'counted_at' => $now, 'updated_at' => $now]);
        }
        foreach ($input['entries'] ?? [] as $entry) {
            $present = $entry['counted_present'] ?? null;
            $updated = (clone $entries)->whereKey((int) $entry['id'])->where('is_new', false)->where('is_locked', false)->update([
                'counted_present' => $present === null ? null : (bool) $present, 'counted_by' => $present === null ? null : $operatorId,
                'counted_at' => $present === null ? null : $now, 'updated_at' => $now,
            ]);
            if (! $updated) throw ValidationException::withMessages(['entries' => '逐件明细不属于该盘点行，或已被业务占用不能盘点。']);
        }
        if (! empty($input['delete_entry_ids'])) {
            (clone $entries)->whereIn('id', array_map('intval', $input['delete_entry_ids']))->where('is_new', true)->delete();
        }
        $item = Item::query()->findOrFail($line->item_id);
        foreach ($input['new_entries'] ?? [] as $new) {
            $line->count_mode === 'serial' ? $this->addSerial($line, $item, $new, $operatorId) : $this->addPhysical($line, $item, $new, $operatorId);
        }
        $unnumbered = $line->unnumbered_counted_qty;
        if ($line->count_mode === 'serial' && array_key_exists('unnumbered_counted_qty', $input)) {
            $value = $input['unnumbered_counted_qty'];
            if ($value !== null && $value !== '' && abs((float) $value - round((float) $value)) > 0.00000001) {
                throw ValidationException::withMessages(['unnumbered_counted_qty' => "{$item->item_code} 无编号实盘数必须为整数。"]);
            }
            $unnumbered = $value === null || $value === '' ? null : round((float) $value, 4);
        }
        $this->refreshLine($line, $unnumbered, $operatorId);
    }

    public function refreshLine(InventoryStocktakeLine $line, mixed $unnumbered, ?int $operatorId): void
    {
        $stats = $this->stats([$line->id])[$line->id] ?? $this->emptyStats();
        $unnumberedBook = (float) ($line->unnumbered_book_qty ?? 0);
        $complete = $stats['undecided'] === 0 && ($line->count_mode !== 'serial' || $unnumberedBook <= 0 || $unnumbered !== null);
        $counted = null;
        if ($complete) {
            $counted = $stats['present'] + $stats['new'] + $stats['locked']
                + ($line->count_mode === 'serial' ? (float) ($unnumbered ?? 0) : $unnumberedBook);
            if ($line->count_mode === 'physical') {
                $entries = InventoryStocktakeEntry::query()->where('line_id', $line->id)
                    ->where(fn ($q) => $q->where('counted_present', true)->orWhere('is_new', true)->orWhere('is_locked', true))->get();
                $counted = (float) $this->physicalQuantity(Item::query()->findOrFail($line->item_id), $entries);
            }
            $counted = round($counted, 4);
        }
        $difference = $counted === null ? null : round($counted - (float) $line->book_qty, 4);
        $amount = $difference === null ? null : round($difference * (float) $line->unit_cost, 4);
        if ($difference !== null && $line->count_mode === 'physical') {
            $amount = $line->entries()->changed()->toBase()
                ->selectRaw('COALESCE(SUM(CASE WHEN is_new THEN total_cost ELSE -total_cost END), 0) AS amount')->value('amount');
        }
        $line->update([
            'unnumbered_counted_qty' => $line->count_mode === 'serial' ? $unnumbered : null,
            'counted_qty' => $counted, 'difference_qty' => $difference,
            'difference_amount' => $amount,
            'counted_by' => $counted === null ? null : $operatorId, 'counted_at' => $counted === null ? null : now(),
        ]);
    }

    /** @return array<int, array> 每行逐件统计：在账件、已确认、在、不在、新增、占用、未确认。 */
    public function stats(array $lineIds): array
    {
        if (! $lineIds) return [];
        return DB::table('erp_inventory_stocktake_entries')->whereIn('line_id', $lineIds)->groupBy('line_id')->selectRaw(
            'line_id, SUM(book_present = 1 AND is_locked = 0) AS book, SUM(book_present = 1 AND is_locked = 0 AND counted_present = 1) AS present,
            SUM(book_present = 1 AND is_locked = 0 AND counted_present = 0) AS missing, SUM(book_present = 1 AND is_locked = 0 AND counted_present IS NULL) AS undecided,
            SUM(is_new = 1) AS new, SUM(is_locked = 1) AS locked')->get()
            ->mapWithKeys(fn ($row) => [(int) $row->line_id => array_map('intval', array_diff_key((array) $row, ['line_id' => 1]))])->all();
    }

    public function emptyStats(): array
    {
        return ['book' => 0, 'present' => 0, 'missing' => 0, 'undecided' => 0, 'new' => 0, 'locked' => 0];
    }

    /**
     * 完成盘点：把逐件结果转成调整明细（同一余额最多一减一增）。
     * 无编号部分的差异并入同方向的行；必须编号的物料不允许无编号差异。
     */
    public function adjustmentLines(InventoryStocktakeLine $line, Item $item, float $remaining): array
    {
        $entries = $line->entries()->changed()->orderBy('id')->get();
        $missing = $entries->filter(fn ($e) => $e->book_present && ! $e->is_locked && $e->counted_present === false)->values();
        $new = $entries->filter(fn ($e) => $e->is_new)->values();
        $unnumberedDiff = $line->count_mode === 'serial'
            ? round((float) ($line->unnumbered_counted_qty ?? 0) - (float) ($line->unnumbered_book_qty ?? 0), 4) : 0.0;
        if (abs($unnumberedDiff) >= 0.00005 && $item->serialTrackingMode() === 'required') {
            throw ValidationException::withMessages(['lines' => "{$item->item_code}（批次 {$line->batch_no}）必须逐件编号，请把盘到的件录入编号，无编号数量须与账面一致。"]);
        }
        $decrease = -$this->entryQuantity($item, $line->count_mode, $missing) + min(0, $unnumberedDiff);
        $increase = $this->entryQuantity($item, $line->count_mode, $new) + max(0, $unnumberedDiff);
        if (abs(round($decrease + $increase - $remaining, 4)) >= 0.00005) {
            throw ValidationException::withMessages(['lines' => "{$item->item_code}（批次 {$line->batch_no}）逐件盘点结果与账面不一致（可能开盘后编号档案或实物发生变化），请取消后重新盘点。"]);
        }
        $base = ['item_id' => $line->item_id, 'warehouse_id' => $line->warehouse_id, 'location_id' => $line->location_id,
            'batch_no' => $line->batch_no, 'unit_id' => $line->unit_id];
        $rows = [];
        if ($decrease < 0) {
            $rows[] = $base + ['change_qty' => round($decrease, 4), 'remark' => $this->remark($line, '盘亏', $missing->count(), abs(min(0, $unnumberedDiff)))]
                + ($line->count_mode === 'serial'
                    ? ['serial_entries' => $missing->map(fn ($e) => ['serial_no' => $e->serial_no])->all()]
                    : ['physical_entries' => $missing->map(fn ($e) => ['physical_material_id' => $e->material_physical_id])->all()]);
        }
        if ($increase > 0) {
            $rows[] = $base + ['change_qty' => round($increase, 4), 'remark' => $this->remark($line, '盘盈', $new->count(), max(0, $unnumberedDiff))]
                + ($line->count_mode === 'serial'
                    ? ['serial_entries' => $new->map(fn ($e) => ['serial_no' => $e->serial_no, 'source' => 'manual'])->all()]
                    : ['physical_entries' => $new->map(fn ($e) => ['dimensions' => $e->dimensions, 'total_cost' => (string) $e->total_cost])->all()]);
        }
        return $rows;
    }

    public function entryQuantity(Item $item, string $mode, $entries): float
    {
        return $mode === 'physical' ? (float) $this->physicalQuantity($item, $entries) : $entries->count();
    }

    private function remark(InventoryStocktakeLine $line, string $label, int $pieces, float $unnumbered): string
    {
        $text = $label.($line->count_mode === 'serial' ? "编号 {$pieces} 件" : "实物 {$pieces} 张");
        if ($unnumbered >= 0.00005) $text .= '，无编号 '.rtrim(rtrim(number_format($unnumbered, 4, '.', ''), '0'), '.').' 件';
        return trim(($line->remark ? $line->remark.'；' : '').$text);
    }

    /** 手工处理过的行须逐方向、逐件核对，防止数量相抵时把其他编号或实物认作本次盘点。 */
    public function assertPostedEntries(InventoryStocktakeLine $line, array $expectedRows, $facts): void
    {
        $actual = $line->count_mode === 'serial'
            ? InventoryAdjustmentSerial::query()->whereIn('adjustment_item_id', $facts->pluck('source_item_id'))->get()
            : InventoryAdjustmentItemPhysical::query()->whereIn('inventory_transaction_item_id', $facts->pluck('id'))->get();
        foreach (['increase', 'decrease'] as $direction) {
            $positive = $direction === 'increase';
            $expected = collect($expectedRows)->first(fn ($row) => ($row['change_qty'] > 0) === $positive);
            $quantity = $facts->filter(fn ($fact) => ($fact->change_qty > 0) === $positive)->sum('change_qty');
            $key = static function (array $entry) use ($line, $positive): string {
                if ($line->count_mode === 'serial') return (string) $entry['serial_no'];
                if (! $positive) return (string) $entry['physical_material_id'];
                $dimensions = $entry['dimensions'];
                // 旧盘点记录厚度为两位，新调整记录为三位。只统一比较精度，不改历史实物。
                foreach (['thickness_mm', 'nominal_thickness_mm'] as $field) {
                    if (isset($dimensions[$field]) && preg_match('/^\d{1,10}(?:\.\d{1,3})?$/D', (string) $dimensions[$field])) {
                        $dimensions[$field] = bcadd((string) $dimensions[$field], '0', 3);
                    }
                }
                ksort($dimensions);
                return json_encode($dimensions).':'.bcadd((string) $entry['total_cost'], '0', 4);
            };
            $entries = collect($expected['serial_entries'] ?? $expected['physical_entries'] ?? []);
            $recorded = $actual->where('direction', $direction)->map(fn ($entry) => $entry->toArray());
            if (round($quantity - ($expected['change_qty'] ?? 0), 4) != 0
                || $entries->map($key)->sort()->values()->all() !== $recorded->map($key)->sort()->values()->all()) {
                throw ValidationException::withMessages(['lines' => "批次 {$line->batch_no} 的手工差异调整与逐件盘点结果不一致，请核对盘盈、盘亏的编号或实物后再完成。"]);
            }
        }
    }

    private function addSerial(InventoryStocktakeLine $line, Item $item, array $new, ?int $operatorId): void
    {
        $serialNo = trim((string) ($new['serial_no'] ?? ''));
        if ($serialNo === '') throw ValidationException::withMessages(['new_entries' => '补录编号不能为空。']);
        // 规则与库存调整新增编号一致：全系统唯一，且不能被其他未完成调整单或本盘点单其他行占用。
        if (InventorySerial::query()->where('serial_no', $serialNo)->exists()) {
            throw ValidationException::withMessages(['new_entries' => "编号 {$serialNo} 已存在于序列号档案中，不能重复建档；如果是账上的件，请在列表中勾选“在”。"]);
        }
        if (InventoryAdjustmentSerial::query()->where('serial_no', $serialNo)
            ->whereHas('item.adjustment', fn ($q) => $q->whereIn('adjustment_status', ['draft', 'submitted']))->exists()) {
            throw ValidationException::withMessages(['new_entries' => "编号 {$serialNo} 已被其他未完成调整单占用。"]);
        }
        if (InventoryStocktakeEntry::query()->where('serial_no', $serialNo)->where('is_new', true)
            ->whereIn('stocktake_id', DB::table('erp_inventory_stocktakes')->where('stocktake_status', 'counting')->select('id'))->exists()) {
            throw ValidationException::withMessages(['new_entries' => "编号 {$serialNo} 已在进行中的盘点单中补录过。"]);
        }
        InventoryStocktakeEntry::create([
            'stocktake_id' => $line->stocktake_id, 'line_id' => $line->id, 'entry_type' => 'serial', 'serial_no' => $serialNo,
            'book_present' => false, 'counted_present' => true, 'is_new' => true, 'counted_by' => $operatorId, 'counted_at' => now(),
        ]);
    }

    private function addPhysical(InventoryStocktakeLine $line, Item $item, array $new, ?int $operatorId): void
    {
        if (! app(\App\Services\Erp\InventoryAmountVisibilityService::class)->canView()) {
            throw ValidationException::withMessages(['new_entries' => '补录盘盈实物需要查看库存金额与成本权限，请由有权限的人员核对成本。']);
        }
        $dimensions = $new['dimensions'] ?? null;
        if (! is_array($dimensions) || ! isset($dimensions['length_mm'])
            || ($item->cuttingMode() === 'sheet' && ! isset($dimensions['width_mm'], $dimensions['thickness_mm']))) {
            throw ValidationException::withMessages(['new_entries' => '补录管材须填写实际长度，板材须填写实际长、宽、厚。']);
        }
        $clean = [];
        foreach (['length_mm', 'width_mm', 'thickness_mm', 'nominal_thickness_mm'] as $key) {
            if (! isset($dimensions[$key]) || $dimensions[$key] === '') continue;
            $value = (string) $dimensions[$key];
            $scale = str_ends_with($key, 'thickness_mm') ? 3 : 2;
            if (! preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D', $value) || bccomp($value, '0', $scale) <= 0) {
                throw ValidationException::withMessages(['new_entries' => '实物尺寸必须大于 0，长宽最多两位小数，厚度最多三位小数。']);
            }
            $clean[$key] = bcadd($value, '0', $scale);
        }
        app(MaterialPhysicalService::class)->inventoryQuantity($item, ['dimensions' => $clean]);
        $cost = (string) ($new['total_cost'] ?? '');
        if (! preg_match('/^\d{1,14}(?:\.\d{1,4})?$/', $cost)) {
            throw ValidationException::withMessages(['new_entries' => '实物总成本必须填写，且不能为负数，最多四位小数。']);
        }
        InventoryStocktakeEntry::create([
            'stocktake_id' => $line->stocktake_id, 'line_id' => $line->id, 'entry_type' => 'physical',
            'physical_label' => mb_substr(trim((string) ($new['physical_label'] ?? '')) ?: '补录 '.$this->dimensionText($clean), 0, 160),
            'book_present' => false, 'counted_present' => true, 'is_new' => true, 'dimensions' => $clean,
            'total_cost' => bcadd($cost, '0', 4), 'counted_by' => $operatorId, 'counted_at' => now(),
        ]);
    }

    private function dimensionText(?array $dimensions): string
    {
        if (! $dimensions) return '';
        $parts = array_filter([$dimensions['length_mm'] ?? null, $dimensions['width_mm'] ?? null, $dimensions['thickness_mm'] ?? null], fn ($v) => $v !== null);
        return $parts ? implode('×', array_map(fn ($v) => rtrim(rtrim((string) $v, '0'), '.'), $parts)).'mm' : '';
    }

    private function physicalQuantity(Item $item, iterable $entries): string
    {
        $quantity = '0';
        foreach ($entries as $entry) {
            $dimensions = is_array($entry) ? $entry['dimensions'] : $entry->dimensions;
            $quantity = bcadd($quantity, app(MaterialPhysicalService::class)->inventoryQuantity($item, ['dimensions' => $dimensions]), 8);
        }
        return $quantity;
    }
}
