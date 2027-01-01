<?php

namespace Database\Seeders;

use App\Models\Erp\{DocumentNumberRule, InventoryPostingLog, InventoryTransaction, Item, Location, Unit, Warehouse};
use App\Services\Erp\Inventory\InventoryPostingKernel;
use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/** 独立执行一次期初入库。默认主档初始化不触发库存过账。 */
class ErpWarehouseOpeningInventorySeeder extends Seeder
{
    use RunsSafeSeed;

    private const SOURCE = [
        'source_type' => 'opening_inventory',
        'source_id' => 20270101,
        'transaction_type' => 'opening_inbound',
    ];
    private const SOURCE_NO = 'OPENING-20270101';
    private const BATCH = 'INIT-20270101';
    private const WAREHOUSE = 'WH00001';
    private const TOTALS = ['lines' => 315, 'unique_items' => 313, 'total_qty' => 34582];
    private const REMARK = '仓库物料期初盘点入库（313种物料 / 315条库位明细 / 34582件）';

    protected function seed(): void
    {
        $lines = $this->readLines();

        // 先锁定正式编号规则，使两个同时启动的进程串行检查同一来源，避免同时查空后重复取号。
        $rule = DocumentNumberRule::where('document_type', 'inventory_transaction')->lockForUpdate()->first();
        if (!$rule?->enabled) {
            throw new RuntimeException('库存流水编号规则 inventory_transaction 缺失或未启用，请先初始化并启用编号规则。');
        }

        $warehouse = Warehouse::where('warehouse_code', self::WAREHOUSE)->sharedLock()->first();
        if (!$warehouse || $warehouse->status !== 'enabled' || $warehouse->management_scope !== 'factory') {
            throw new RuntimeException('请先运行 ErpWarehouseWorkbookMaterialSeeder，确认仓库 WH00001 已启用且属于工厂范围。');
        }
        $rows = $this->postingRows($lines, $warehouse);
        $posted = InventoryTransaction::where(self::SOURCE)->lockForUpdate()->first();
        if ($posted) {
            $this->verifyPosted($posted, $rows);
            $this->command?->info('本批期初库存已过账，核对一致，跳过重复入库。'.$this->summary($posted));
            return;
        }

        $this->guardEmptyLedger($warehouse->id, array_column($rows, 'item_code', 'item_id'));

        $kernel = app(InventoryPostingKernel::class);
        $now = now();
        $attributes = self::SOURCE + [
            'source_no' => self::SOURCE_NO,
            'posting_status' => 'posted',
            'posted_by' => null,
            'posted_at' => $now,
        ];
        $transaction = $kernel->begin($attributes + [
            'warehouse_id' => $warehouse->id,
            'location_id' => null,
            'transaction_date' => $now->toDateString(),
            'created_by' => null,
            'remark' => self::REMARK,
        ]);
        foreach ($rows as $row) {
            $kernel->apply($transaction, $row);
        }
        InventoryPostingLog::create($attributes + [
            'transaction_id' => $transaction->id,
            'message' => self::REMARK,
        ]);
        DB::afterCommit(fn () => $this->command?->info('期初库存过账完成。'.$this->summary($transaction)));
    }

    private function summary(InventoryTransaction $transaction): string
    {
        return "流水号 {$transaction->transaction_no}，批次号 ".self::BATCH.'，'.self::REMARK;
    }

    private function readLines(): array
    {
        $path = __DIR__.'/data/warehouse_opening_inventory_20270101.json';
        if (!is_readable($path) || ($contents = file_get_contents($path)) === false) {
            throw new RuntimeException('无法读取仓库期初库存清单。');
        }
        try {
            $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('仓库期初库存清单 JSON 格式错误。', 0, $e);
        }
        $header = [
            'schema_version' => 1, 'opening_batch_no' => self::BATCH, 'warehouse_code' => self::WAREHOUSE,
            'source_type' => self::SOURCE['source_type'], 'source_id' => self::SOURCE['source_id'], 'source_no' => self::SOURCE_NO,
        ];
        foreach ($header as $key => $value) {
            if (($manifest[$key] ?? null) !== $value) {
                throw new RuntimeException("期初库存清单标识不符，检查 {$key}。");
            }
        }
        $lines = $manifest['lines'] ?? null;
        $source = $manifest['source'] ?? [];
        if (!is_array($lines) || !array_is_list($lines) || count($lines) !== self::TOTALS['lines']
            || ($source['sha256'] ?? null) !== 'e81e3f391b59e5038f4558ae89ac24a98f3a283aac03286c03346fc4c003a5ec'
            || ($source['size_bytes'] ?? null) !== 137899842 || ($source['quantity_column'] ?? null) !== 'E'
            || ($source['visible_sheet_count'] ?? null) !== 34 || ($source['named_rows'] ?? null) !== 327 || ($source['positive_rows'] ?? null) !== 320
            || !is_array($source['sheets'] ?? null) || count($source['sheets']) !== 34
            || !is_array($source['zero_rows'] ?? null) || count($source['zero_rows']) !== 7
            || !is_array($source['zeroed_pressure_tanks'] ?? null) || count($source['zeroed_pressure_tanks']) !== 8) {
            throw new RuntimeException('期初清单的来源、排除记录或明细行数与核准的清点表不符。');
        }
        $excluded = [];
        foreach (array_merge($source['zero_rows'], $source['zeroed_pressure_tanks']) as $zero) {
            if (($zero['qty'] ?? null) !== 0 || !is_string($zero['item_code'] ?? null) || isset($excluded[$zero['item_code']])) {
                throw new RuntimeException('期初库存零库存及压力罐清单存在重复物料或数量异常。');
            }
            $excluded[$zero['item_code']] = true;
        }
        $sheets = array_column($source['sheets'], 'name');
        $previous = '';
        $seen = [];
        $rawQty = 0;
        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (!is_string($line['item_code'] ?? null) || !preg_match('/^ITEM\d{8}$/D', $line['item_code'])
                || !is_string($line['location_code'] ?? null) || !preg_match('/^LOC\d{6}$/D', $line['location_code'])
                || !is_string($line['item_name'] ?? null) || trim($line['item_name']) === ''
                || !array_key_exists('spec', $line) || ($line['spec'] !== null && !is_string($line['spec']))
                || !is_string($line['location_name'] ?? null) || trim($line['location_name']) === ''
                || ($line['unit_code'] ?? null) !== 'EA' || !is_int($line['qty'] ?? null) || $line['qty'] <= 0
                || isset($excluded[$line['item_code']]) || !is_array($line['source_rows'] ?? null)) {
                throw new RuntimeException("期初清单第 {$number} 行物料、库位或数量无效，仅允许以 EA 计量的正整数。");
            }
            // 顺序决定来源行号。严格递增同时排除重复组合，复跑时可逐行复核原流水。
            $key = $line['item_code'].'/'.$line['location_code'];
            if (strcmp($previous, $key) >= 0) {
                throw new RuntimeException("期初清单的物料库位组合重复或顺序不符：{$key}。");
            }
            $previous = $key;
            $qty = 0;
            foreach ($line['source_rows'] as $row) {
                if (!is_string($row['source_sheet'] ?? null) || !in_array($row['source_sheet'], $sheets, true)
                    || !is_int($row['source_row'] ?? null) || $row['source_row'] < 1
                    || !is_int($row['quantity'] ?? null) || $row['quantity'] <= 0
                    || !is_int($row['counted_qty'] ?? null) || $row['counted_qty'] < 0 || $row['counted_qty'] > $row['quantity']) {
                    throw new RuntimeException("期初清单来源行或计入数量无效：{$key}。");
                }
                $ref = $row['source_sheet'].' R'.$row['source_row'];
                if (isset($seen[$ref])) {
                    throw new RuntimeException("期初清单重复引用清点表行：{$ref}。");
                }
                $seen[$ref] = true;
                $rawQty += $row['quantity'];
                $qty += $row['counted_qty'];
            }
            if ($qty !== $line['qty']) {
                throw new RuntimeException("期初清单来源合计与入库数量不符：{$key}。");
            }
        }
        $totals = [
            'lines' => count($lines),
            'unique_items' => count(array_unique(array_column($lines, 'item_code'))),
            'total_qty' => array_sum(array_column($lines, 'qty')),
        ];
        if (count($seen) !== $source['positive_rows'] || $totals !== self::TOTALS
            || ($source['raw_total_qty'] ?? null) !== $rawQty
            || ($source['excluded_duplicate_qty'] ?? null) !== $rawQty - $totals['total_qty']
            || ($manifest['totals']['lines'] ?? null) !== $totals['lines']
            || ($manifest['totals']['unique_items'] ?? null) !== $totals['unique_items']
            || ($manifest['totals']['total_qty'] ?? null) !== $totals['total_qty']) {
            throw new RuntimeException('期初库存汇总不符，应为 320 条正数来源、313 种物料、315 条库位明细、34582 件。');
        }
        return $lines;
    }

    /** 一次查齐并锁定主档，整张单通过后才允许取号。 */
    private function postingRows(array $lines, Warehouse $warehouse): array
    {
        $unit = Unit::where('unit_code', 'EA')->sharedLock()->first();
        if (!$unit || $unit->status !== 'enabled' || $unit->unit_type !== 'quantity') {
            throw new RuntimeException('请先运行 ErpWarehouseWorkbookMaterialSeeder，确认数量单位 EA 已启用。');
        }
        $items = Item::whereIn('item_code', array_unique(array_column($lines, 'item_code')))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('item_code');
        $locations = Location::where('warehouse_id', $warehouse->id)
            ->whereIn('location_code', array_unique(array_column($lines, 'location_code')))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('location_code');

        $rows = [];
        foreach ($lines as $index => $line) {
            $location = $locations->get($line['location_code']);
            if (!$location || $location->status !== 'enabled' || $location->location_name !== $line['location_name']) {
                throw new RuntimeException("请先运行 ErpWarehouseWorkbookMaterialSeeder，核对 WH00001 下库位 {$line['location_code']} 的归属、名称及启用状态。");
            }
            $item = $items->get($line['item_code']);
            if (!$item || $item->item_name !== $line['item_name'] || (string) $item->spec !== (string) ($line['spec'] ?? null)
                || $item->status !== 'enabled' || !$item->is_stock_item || $item->management_scope !== 'factory'
                || $item->material_management_mode !== 'quantity' || (int) $item->unit_id !== (int) $unit->id) {
                throw new RuntimeException("请先运行 ErpWarehouseWorkbookMaterialSeeder，核对物料 {$line['item_code']} {$line['item_name']} 的名称、规格、启用状态、工厂范围、库存属性、数量管理及 EA 单位。");
            }
            $rows[] = [
                'item_id' => $item->id,
                'item_code' => $item->item_code,
                'item_name' => $item->item_name,
                'warehouse_id' => $warehouse->id,
                'location_id' => $location->id,
                'unit_id' => $unit->id,
                'batch_no' => self::BATCH,
                'change_qty' => (string) $line['qty'],
                'unit_cost' => '0',
                'cost_amount' => '0',
                'cost_source_type' => self::SOURCE['source_type'],
                'source_type' => self::SOURCE['source_type'],
                'source_id' => self::SOURCE['source_id'],
                'source_item_id' => $index + 1,
                'remark' => '期初盘点入库',
            ];
        }
        return $rows;
    }

    private function guardEmptyLedger(int $warehouseId, array $itemCodes): void
    {
        // 即使旧余额已用尽也不能再次开账。按物料查整个仓库，不能只检查本次目标库位。
        foreach ([
            'erp_inventory_balances' => '库存余额',
            'erp_inventory_location_balances' => '库位余额',
            'erp_inventory_transaction_items' => '库存流水',
            'erp_inventory_batches' => '同号批次 '.self::BATCH,
        ] as $table => $label) {
            $query = DB::table($table)->whereIn('item_id', array_keys($itemCodes));
            // 内核按物料和批号复用批次，唯一键不含仓库，其他仓的同号批次也不能复用。
            if ($table === 'erp_inventory_batches') {
                $query->where('batch_no', self::BATCH);
            } else {
                $query->where('warehouse_id', $warehouseId);
            }
            if ($existing = $query->lockForUpdate()->first(['item_id', 'warehouse_id'])) {
                throw new RuntimeException("物料 {$itemCodes[$existing->item_id]} 在仓库 ID {$existing->warehouse_id} 已有{$label}记录，禁止叠加期初库存。");
            }
        }
        if (InventoryPostingLog::where(self::SOURCE)->lockForUpdate()->first()) {
            throw new RuntimeException('本批期初库存已有过账日志但缺少流水头，请核对原账，禁止重复过账。');
        }
    }

    private function verifyPosted(InventoryTransaction $posted, array $rows): void
    {
        if ($posted->posting_status !== 'posted' || $posted->source_no !== self::SOURCE_NO
            || !$posted->transaction_no || (int) $posted->warehouse_id !== (int) $rows[0]['warehouse_id']
            || $posted->location_id !== null || $posted->reversed_at !== null) {
            throw new RuntimeException('已有期初流水的状态、单号或仓库不符，请核对原账，禁止重复过账。');
        }

        // 后续发货、调拨会改变余额。复跑仅比对当时的过账事实，不能用当前结存推断是否需要补入。
        $movements = $posted->items()->orderBy('source_item_id')->lockForUpdate()->get();
        if ($movements->count() !== count($rows)) {
            throw new RuntimeException('已有期初流水明细行数不符，禁止重复过账。');
        }
        $total = '0';
        foreach ($movements as $index => $movement) {
            $row = $rows[$index];
            foreach (['source_item_id', 'source_type', 'source_id', 'item_id', 'item_code', 'item_name', 'warehouse_id', 'location_id', 'unit_id', 'batch_no', 'cost_source_type'] as $field) {
                if ((string) $movement->$field !== (string) $row[$field]) {
                    throw new RuntimeException("期初流水 {$posted->transaction_no} 第 {$row['source_item_id']} 行 {$field} 与清单不符，禁止重复过账。");
                }
            }
            if ($movement->transaction_no !== $posted->transaction_no || bccomp($movement->change_qty, $row['change_qty'], 4) !== 0
                || bccomp($movement->unit_cost, '0', 8) !== 0 || bccomp($movement->cost_amount, '0', 4) !== 0) {
                throw new RuntimeException("期初流水第 {$row['source_item_id']} 行单号、数量或成本不符，禁止重复过账。");
            }
            $total = bcadd($total, $movement->change_qty, 4);
        }
        if (bccomp($total, (string) self::TOTALS['total_qty'], 4) !== 0) {
            throw new RuntimeException('已有期初流水总变动数量不符，禁止重复过账。');
        }
        $logs = InventoryPostingLog::where(self::SOURCE)->lockForUpdate()->get();
        if ($logs->count() !== 1 || (int) $logs[0]->transaction_id !== (int) $posted->id
            || $logs[0]->posting_status !== 'posted' || $logs[0]->source_no !== self::SOURCE_NO) {
            throw new RuntimeException('已有期初流水与过账日志不一致，请先核对原账。');
        }
    }
}
