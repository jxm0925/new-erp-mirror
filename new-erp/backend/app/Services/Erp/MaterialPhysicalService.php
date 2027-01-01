<?php

namespace App\Services\Erp;

use App\Models\Erp\InventoryAdjustmentItem;
use App\Models\Erp\InventoryAdjustmentItemPhysical;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryTransactionItem;
use App\Models\Erp\Item;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptAllocationPhysical;
use App\Models\Erp\PurchaseReceiptItem;
use App\Models\Erp\PurchaseReceiptItemAllocation;
use App\Models\Erp\PurchaseReturnItem;
use App\Models\Erp\PurchaseReturnItemPhysical;
use App\Services\Erp\Inventory\StockMeasureService;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns the identity side of physical-managed inventory.
 *
 * InventoryPostingKernel remains the only quantity/value ledger writer. This service
 * keeps each material identity independent from its inventory unit (sheet/area),
 * inside the caller's transaction.
 */
final class MaterialPhysicalService
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    public function replaceReceiptAllocationEntries(
        PurchaseReceiptItemAllocation $allocation,
        Item $item,
        array $entries,
    ): void {
        $allocation->physicalEntries()->delete();
        if ($item->materialManagementMode() !== 'physical') {
            if ($entries !== []) {
                throw ValidationException::withMessages(['physical_entries' => "物料 {$item->item_code} 不是实物管理物料，不能填写钢板实物尺寸。"]);
            }
            return;
        }
        $this->assertPhysicalItem($item);
        foreach (array_values($entries) as $index => $entry) {
            $dimensions = $this->dimensions($entry['dimensions'] ?? $entry);
            $this->inventoryQuantity($item, ['dimensions' => $dimensions]);
            PurchaseReceiptAllocationPhysical::create([
                'allocation_id' => $allocation->id,
                'sequence_no' => $index + 1,
                'dimensions' => $dimensions,
            ]);
        }
    }

    public function assertReceiptReady(PurchaseReceipt $receipt): void
    {
        $receipt->loadMissing(['items.item.unit.standardUnit', 'items.purchaseUnit.standardUnit', 'items.allocations.physicalEntries']);
        foreach ($receipt->items as $line) {
            $item = $line->item;
            if (!$item || $item->materialManagementMode() !== 'physical') {
                foreach ($line->allocations as $allocation) {
                    if ($allocation->physicalEntries->isNotEmpty()) {
                        throw ValidationException::withMessages(['physical_entries' => "物料 {$item?->item_code} 不是实物管理物料，不能登记实物身份。"]);
                    }
                }
                continue;
            }
            $this->assertPhysicalItem($item);
            $allocated = '0';
            foreach ($line->allocations as $allocation) {
                $quantity = '0';
                foreach ($allocation->physicalEntries as $entry) {
                    $quantity = bcadd($quantity, $this->inventoryQuantity($item, ['dimensions' => $this->dimensions($entry->dimensions)]), 8);
                }
                if (bccomp($quantity, (string) $allocation->base_qty, 8) !== 0) {
                    throw ValidationException::withMessages([
                        'physical_entries' => "物料 {$item->item_code} 在库位 #{$allocation->location_id} 的逐件实物实际库存数量 {$quantity} 与分配数量 {$allocation->base_qty} 不一致。",
                    ]);
                }
                $allocated = bcadd($allocated, $quantity, 8);
            }
            // 按重量等采购时，确认服务已用冻结的采购换算、实收差异与质检结果计算可入库量。
            // 这里只比对库存基本数量，不能把采购数量当成实物件数，也不能重读最新换算覆盖旧单。
            if (bccomp($allocated, $this->qualifiedBaseQuantity($line), 8) !== 0) {
                throw ValidationException::withMessages(['physical_entries' => "物料 {$item->item_code} 实物合计必须与到货换算后的可入库数量一致。"]);
            }
            $purchaseUnit = app(UnitConversionDomainService::class)->canonicalUnit($line->purchaseUnit);
            $purchaseRole = $purchaseUnit?->cuttingSpec()['cutting_measure_role'] ?? null;
            if (in_array($purchaseRole, ['area_piece', 'length_piece'], true)) {
                if (($item->cuttingMode() === 'sheet') !== ($purchaseRole === 'area_piece')) {
                    throw ValidationException::withMessages(['physical_entries' => "物料 {$item->item_code} 采购件数单位与下料方式不一致。"]);
                }
                $count = $line->allocations->sum(fn ($allocation) => $allocation->physicalEntries->count());
                $unchangedQuality = bccomp($this->qualifiedBaseQuantity($line), (string) $line->qualified_base_qty, 8) === 0;
                if (! $this->isWhole((string) $line->receipt_qty) || ! $this->isWhole((string) $line->qualified_qty)
                    || $count > (float) $line->receipt_qty || ($unchangedQuality && $count !== (int) $line->qualified_qty)) {
                    throw ValidationException::withMessages(['physical_entries' => "物料 {$item->item_code} 按{$purchaseUnit->unit_name}采购，逐件实物数量必须与实际合格件数一致。"]);
                }
            }
        }
    }

    public function createPurchaseReceiptPhysicals(
        PurchaseReceiptItem $line,
        PurchaseReceiptItemAllocation $allocation,
        InventoryTransactionItem $transactionItem,
    ): array {
        $entries = PurchaseReceiptAllocationPhysical::query()
            ->where('allocation_id', $allocation->id)
            ->orderBy('sequence_no')
            ->lockForUpdate()
            ->get();
        $line->loadMissing('item');
        $quantities = $entries->map(fn ($entry) => $this->inventoryQuantity($line->item, ['dimensions' => $this->dimensions($entry->dimensions)]));
        $totalQuantity = $quantities->reduce(fn ($total, $quantity) => bcadd($total, $quantity, 8), '0');
        if (bccomp($totalQuantity, (string) $allocation->base_qty, 8) !== 0
            || $entries->contains(fn ($entry) => $entry->physical_material_id !== null)) {
            throw ValidationException::withMessages(['physical_entries' => '采购入库实物明细数量不一致或已经生成过实物，不能继续过账。']);
        }

        $balance = InventoryBalance::query()->where([
            'item_id' => $line->item_id,
            'warehouse_id' => $allocation->warehouse_id,
            'location_id' => $allocation->location_id,
            'batch_no' => $line->batch_no,
        ])->lockForUpdate()->firstOrFail();
        $holding = $this->warehouseHolding($balance, 'FULL_STOCK');
        $remainingCost = (string) $transactionItem->cost_amount;
        $remainingQuantity = $totalQuantity;
        $ids = [];
        foreach ($entries as $index => $entry) {
            $quantity = $quantities[$index];
            $cost = CuttingDecimal::share($remainingCost, $remainingQuantity, $quantity);
            $id = $this->createPhysical(
                (int) $line->item_id,
                (int) $transactionItem->id,
                (int) $holding->material_lot_id,
                (int) $holding->id,
                $entry->dimensions,
                $cost,
            );
            $entry->update([
                'physical_material_id' => $id,
                'inventory_transaction_item_id' => $transactionItem->id,
            ]);
            $ids[] = $id;
            $remainingCost = bcsub($remainingCost, $cost, 4);
            $remainingQuantity = bcsub($remainingQuantity, $quantity, 8);
        }
        if (bccomp($remainingCost, '0', 4) !== 0) {
            throw new \LogicException('Purchase physical cost allocation did not conserve the transaction amount.');
        }
        return $ids;
    }

    public function replaceAdjustmentEntries(
        InventoryAdjustmentItem $line,
        Item $item,
        InventoryBalance $balance,
        array $entries,
    ): void {
        $line->physicalEntries()->delete();
        if ($item->materialManagementMode() !== 'physical') {
            if ($entries !== []) {
                throw ValidationException::withMessages(['physical_entries' => "物料 {$item->item_code} 不是实物管理物料，不能填写实物调整明细。"]);
            }
            return;
        }
        $this->assertPhysicalItem($item);
        $quantity = (string) abs((float) $line->change_qty);
        $actualQuantity = '0';
        $direction = (float) $line->change_qty > 0 ? 'increase' : 'decrease';
        $ids = [];
        foreach (array_values($entries) as $index => $entry) {
            if ($direction === 'increase') {
                if (!empty($entry['physical_material_id'])) {
                    throw ValidationException::withMessages(['physical_entries' => '盘盈新增实物不能引用已有实物身份。']);
                }
                $dimensions = $this->dimensions($entry['dimensions'] ?? null);
                $cost = $this->money($entry['total_cost'] ?? null);
                $physicalId = null;
                $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($item, ['dimensions' => $dimensions]), 8);
            } else {
                $physicalId = (int) ($entry['physical_material_id'] ?? 0);
                if (!$physicalId || in_array($physicalId, $ids, true)) {
                    throw ValidationException::withMessages(['physical_entries' => '盘亏必须逐张选择互不重复的现有实物。']);
                }
                $physical = $this->assertWarehousePhysical($physicalId, $item->id, $balance->id);
                $this->assertPhysicalNotInOpenDocument($physicalId, $line->adjustment_id);
                $dimensions = null;
                $cost = (string) $physical->total_cost;
                $ids[] = $physicalId;
                $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($item, $physical), 8);
            }
            InventoryAdjustmentItemPhysical::create([
                'adjustment_item_id' => $line->id,
                'direction' => $direction,
                'sequence_no' => $index + 1,
                'physical_material_id' => $physicalId,
                'dimensions' => $dimensions,
                'total_cost' => $cost,
            ]);
        }
        if (bccomp($actualQuantity, $quantity, 8) !== 0) {
            throw ValidationException::withMessages(['physical_entries' => '调整数量必须等于逐张实物对应的实际库存数量合计。']);
        }
    }

    public function assertAdjustmentReady(InventoryAdjustmentItem $line, InventoryBalance $balance): void
    {
        $line->loadMissing(['item', 'physicalEntries']);
        if ($line->item?->materialManagementMode() !== 'physical') {
            if ($line->physicalEntries->isNotEmpty()) {
                throw ValidationException::withMessages(['physical_entries' => '普通数量物料不能携带实物调整明细。']);
            }
            return;
        }
        $expectedDirection = (float) $line->change_qty > 0 ? 'increase' : 'decrease';
        if ($line->physicalEntries->contains(fn ($entry) => $entry->direction !== $expectedDirection)) {
            throw ValidationException::withMessages(['physical_entries' => '实物调整明细与调整方向不一致。']);
        }
        $actualQuantity = '0';
        foreach ($line->physicalEntries as $entry) {
            if ($expectedDirection === 'increase') {
                if ($entry->physical_material_id || $entry->inventory_transaction_item_id) {
                    throw ValidationException::withMessages(['physical_entries' => '盘盈实物已经过账或身份状态异常。']);
                }
                $this->dimensions($entry->dimensions);
                $this->money((string) $entry->total_cost);
                $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($line->item, ['dimensions' => $entry->dimensions]), 8);
            } else {
                $physical = $this->assertWarehousePhysical((int) $entry->physical_material_id, (int) $line->item_id, (int) $balance->id);
                $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($line->item, $physical), 8);
                $this->assertPhysicalNotInOpenDocument((int) $entry->physical_material_id, (int) $line->adjustment_id);
            }
        }
        if (bccomp($actualQuantity, (string) abs((float) $line->change_qty), 8) !== 0) {
            throw ValidationException::withMessages(['physical_entries' => '调整数量与逐张实物的实际库存数量合计不一致。']);
        }
    }

    public function createAdjustmentIncrease(
        InventoryAdjustmentItemPhysical $entry,
        InventoryAdjustmentItem $line,
        InventoryBalance $balance,
        InventoryTransactionItem $transactionItem,
    ): int {
        $entry = InventoryAdjustmentItemPhysical::query()->lockForUpdate()->findOrFail($entry->id);
        if ($entry->direction !== 'increase' || $entry->physical_material_id || $entry->inventory_transaction_item_id) {
            throw ValidationException::withMessages(['physical_entries' => '盘盈实物明细已经处理或方向错误。']);
        }
        $holding = $this->warehouseHolding($balance, 'FULL_STOCK');
        $id = $this->createPhysical(
            (int) $line->item_id,
            (int) $transactionItem->id,
            (int) $holding->material_lot_id,
            (int) $holding->id,
            $entry->dimensions,
            (string) $entry->total_cost,
        );
        $entry->update(['physical_material_id' => $id, 'inventory_transaction_item_id' => $transactionItem->id]);
        return $id;
    }

    public function completeAdjustmentDecrease(
        InventoryAdjustmentItemPhysical $entry,
        InventoryAdjustmentItem $line,
        InventoryTransactionItem $transactionItem,
        int $operatorId = 0,
    ): void {
        $entry = InventoryAdjustmentItemPhysical::query()->lockForUpdate()->findOrFail($entry->id);
        $physical = DB::table('erp_material_physicals')->where('id', $entry->physical_material_id)->lockForUpdate()->first();
        $source = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first() : null;
        if (!$physical || !$source || $entry->direction !== 'decrease' || $entry->inventory_transaction_item_id
            || $physical->status !== 'AVAILABLE' || $source->position_type !== 'WAREHOUSE') {
            throw ValidationException::withMessages(['physical_entries' => '盘亏实物已发生其他流转，不能继续过账。']);
        }
        $targetId = $this->nonWarehouseHolding((int) $source->material_lot_id, 'ADJUSTMENT', (int) $line->adjustment_id, (string) $physical->total_cost, 'ADJUSTED_OUT');
        $this->movePhysical($physical, $source, $targetId, 'ADJUST_OUT', 'ADJUSTED_OUT', (int) $transactionItem->transaction_id, $operatorId);
        $entry->update(['inventory_transaction_item_id' => $transactionItem->id]);
    }

    /** 实物按原到货行与当前持有位置共同筛选；不能把同物料、同批次的其他来源算进来。 */
    private function purchaseReturnCandidates(PurchaseReceiptItem $source, InventoryBalance $balance, ?int $exceptReturnId = null): Builder
    {
        return DB::table('erp_material_physicals as physical')
            ->join('erp_material_holdings as holding', 'holding.id', '=', 'physical.current_holding_id')
            ->join('erp_inventory_transaction_items as origin', 'origin.id', '=', 'physical.source_transaction_item_id')
            ->where('origin.source_type', 'purchase_receipt')
            ->where('origin.source_id', $source->receipt_id)
            ->where('origin.source_item_id', $source->id)
            ->where('origin.item_id', $source->item_id)
            ->where('origin.warehouse_id', $balance->warehouse_id)
            ->where('origin.location_id', $balance->location_id)
            ->where('origin.batch_no', $balance->batch_no)
            ->where('origin.change_qty', '>', 0)
            ->where('physical.item_id', $source->item_id)
            ->where('physical.status', 'AVAILABLE')
            ->where('holding.inventory_balance_id', $balance->id)
            ->where('holding.position_type', 'WAREHOUSE')
            ->where('holding.status', 'ACTIVE')
            ->whereNull('holding.quantity')
            ->whereNull('holding.total_cost')
            ->whereNotExists($this->openAdjustmentLinks()->whereColumn('link.physical_material_id', 'physical.id'))
            ->whereNotExists($this->openPurchaseReturnLinks($exceptReturnId)->whereColumn('link.physical_material_id', 'physical.id'));
    }

    public function purchaseReturnAvailableQuantity(PurchaseReceiptItem $source, InventoryBalance $balance, ?int $exceptReturnId = null): float
    {
        // 通用出库量对实物管理物料一律返回零。按张、根直接计数，按面积、长度汇总实际尺寸，沿用入库精度。
        $query = $this->purchaseReturnCandidates($source, $balance, $exceptReturnId);
        $profile = app(StockMeasureService::class)->profile($source->item);
        $quantity = in_array($profile['kind'] ?? null, ['sheet', 'root'], true)
            ? $query->count()
            : $query->select(['physical.shape', 'physical.dimensions'])->cursor()
                ->reduce(fn ($total, $physical) => bcadd($total, $this->inventoryQuantity($source->item, $physical), 8), '0');

        // 同一余额可能由多条到货明细形成。实物池排除了其他单据选走的身份，余额上限也要扣除尚未出库的退货量。
        $reserved = PurchaseReturnItem::query()
            ->where('item_id', $balance->item_id)
            ->where('warehouse_id', $balance->warehouse_id)
            ->where('location_id', $balance->location_id)
            ->where('batch_no', $balance->batch_no)
            ->when($exceptReturnId, fn ($query) => $query->where('return_id', '<>', $exceptReturnId))
            ->whereHas('purchaseReturn', fn ($query) => $query->whereIn('return_status', ['draft', 'submitted', 'pending_outbound']))
            ->sum('requested_base_qty');

        return max(0, min((float) $quantity, round($this->purchaseReturnBalanceLimit($balance) - (float) $reserved, 8)));
    }

    public function purchaseReturnBalanceLimit(InventoryBalance $balance): float
    {
        $available = app(InventoryAvailabilityService::class)->calculate(
            (float) $balance->quantity_on_hand, (float) $balance->quantity_locked,
            (float) $balance->quantity_defective, (float) $balance->quantity_pending
        );

        return max(0, min((float) $balance->quantity_available, round($available, 4)));
    }

    public function purchaseReturnPhysicalPage(
        PurchaseReceiptItem $source,
        InventoryBalance $balance,
        string $keyword,
        int $perPage,
    ): LengthAwarePaginator {
        $item = $source->item;
        $this->assertPhysicalItem($item);
        return $this->purchaseReturnCandidates($source, $balance)
            ->when($keyword !== '', fn (Builder $query) => $query->where('physical.physical_no', 'like', "%{$keyword}%"))
            ->orderBy('physical.id')
            ->paginate($perPage, ['physical.id', 'physical.physical_no', 'physical.shape', 'physical.dimensions'])
            ->through(function ($physical) use ($item): array {
                $dimensions = json_decode($physical->dimensions, true, 512, JSON_THROW_ON_ERROR);
                return [
                    'id' => $physical->id,
                    'physical_no' => $physical->physical_no,
                    'dimensions' => $dimensions,
                    'inventory_qty' => $this->inventoryQuantity($item, $physical),
                    'area_m2' => $item->cuttingMode() === 'sheet' ? $this->areaQuantity($physical) : null,
                    'length_m' => $item->cuttingMode() === 'length' ? bcdiv($dimensions['length_mm'], '1000', 8) : null,
                ];
            });
    }

    public function replacePurchaseReturnLinks(PurchaseReturnItem $line, array $physicalIds): void
    {
        $line->physicalLinks()->delete();
        $line->loadMissing(['item', 'sourceReceiptItem']);
        $item = $line->item;
        if (!$item || $item->materialManagementMode() !== 'physical') {
            if ($physicalIds !== []) {
                throw ValidationException::withMessages(['physical_material_ids' => '普通数量物料不能携带钢板实物身份。']);
            }
            return;
        }
        $this->assertPhysicalItem($item);
        $ids = array_values(array_unique(array_map('intval', $physicalIds)));
        if (!$ids) {
            throw ValidationException::withMessages(['physical_material_ids' => '请选择本次退货的板材或管材实物。']);
        }
        if (count($ids) !== count($physicalIds)) {
            throw ValidationException::withMessages(['physical_material_ids' => '采购退货选择的实物存在重复。']);
        }
        $balance = InventoryBalance::query()->where([
            'item_id' => $line->item_id,
            'warehouse_id' => $line->warehouse_id,
            'location_id' => $line->location_id,
            'batch_no' => $line->batch_no,
        ])->lockForUpdate()->firstOrFail();
        // 按实物 ID 顺序锁定候选及仓库持有关系。锁前的页面数量仅用于展示，不能替代锁内的来源与实测量核对。
        $selected = $this->purchaseReturnCandidates($line->sourceReceiptItem, $balance)
            ->whereIn('physical.id', $ids)->orderBy('physical.id')->lockForUpdate()
            ->get(['physical.id', 'physical.shape', 'physical.dimensions']);
        if ($selected->count() !== count($ids)) {
            throw ValidationException::withMessages(['physical_material_ids' => '所选实物已被占用、发生流转或不属于原到货明细的仓库、库位及批次，请重新选择。']);
        }
        // 等待实物锁后，用当前读复查占用，避免沿用事务开始时的旧快照。
        if ($this->openAdjustmentLinks()->whereIn('link.physical_material_id', $ids)->lockForUpdate()->exists()
            || $this->openPurchaseReturnLinks()->whereIn('link.physical_material_id', $ids)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['physical_material_ids' => '所选实物已被其他调整单或采购退货单占用。']);
        }
        $actualQuantity = '0';
        foreach ($selected as $physical) {
            $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($item, $physical), 8);
            PurchaseReturnItemPhysical::create([
                'purchase_return_item_id' => $line->id,
                'physical_material_id' => $physical->id,
            ]);
        }
        if (bccomp($actualQuantity, (string) $line->requested_base_qty, 8) !== 0) {
            throw ValidationException::withMessages(['physical_material_ids' => '采购退货数量必须等于所选实物的实际库存数量合计。']);
        }
    }

    public function assertPurchaseReturnReady(PurchaseReturnItem $line, string|float|int|null $expectedQuantity = null): void
    {
        $line->loadMissing(['item', 'physicalLinks', 'sourceReceiptItem']);
        if ($line->item?->materialManagementMode() !== 'physical') {
            if ($line->physicalLinks->isNotEmpty()) {
                throw ValidationException::withMessages(['physical_material_ids' => '普通数量物料不能携带实物退货明细。']);
            }
            return;
        }
        $expectedQuantity ??= $line->approved_base_qty;
        $balance = InventoryBalance::query()->where([
            'item_id' => $line->item_id,
            'warehouse_id' => $line->warehouse_id,
            'location_id' => $line->location_id,
            'batch_no' => $line->batch_no,
        ])->lockForUpdate()->firstOrFail();
        $actualQuantity = '0';
        foreach ($line->physicalLinks as $link) {
            $physical = $this->assertWarehousePhysical((int) $link->physical_material_id, (int) $line->item_id, (int) $balance->id);
            $actualQuantity = bcadd($actualQuantity, $this->inventoryQuantity($line->item, $physical), 8);
        }
        if (bccomp($actualQuantity, (string) $expectedQuantity, 8) !== 0) {
            throw ValidationException::withMessages(['physical_material_ids' => '采购退货审核数量与所选实物的实际库存数量合计不一致。']);
        }
    }

    public function completePurchaseReturn(
        PurchaseReturnItemPhysical $link,
        PurchaseReturnItem $line,
        InventoryTransactionItem $transactionItem,
        int $operatorId = 0,
    ): void {
        $link = PurchaseReturnItemPhysical::query()->lockForUpdate()->findOrFail($link->id);
        $physical = DB::table('erp_material_physicals')->where('id', $link->physical_material_id)->lockForUpdate()->first();
        $source = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first() : null;
        if (!$physical || !$source || $link->inventory_transaction_item_id || $physical->status !== 'AVAILABLE'
            || $source->position_type !== 'WAREHOUSE') {
            throw ValidationException::withMessages(['physical_material_ids' => '采购退货实物已发生其他流转，不能继续出库。']);
        }
        $targetId = $this->nonWarehouseHolding((int) $source->material_lot_id, 'SUPPLIER_RETURN', (int) $line->return_id, (string) $physical->total_cost, 'RETURNED');
        $this->movePhysical($physical, $source, $targetId, 'PURCHASE_RETURN', 'RETURNED', (int) $transactionItem->transaction_id, $operatorId);
        $link->update(['inventory_transaction_item_id' => $transactionItem->id]);
    }

    public function assertWarehousePhysical(int $physicalId, ?int $itemId = null, ?int $balanceId = null): object
    {
        $physical = DB::table('erp_material_physicals')->where('id', $physicalId)->lockForUpdate()->first();
        $holding = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first() : null;
        if (!$physical || !$holding || $physical->status !== 'AVAILABLE' || $holding->status !== 'ACTIVE'
            || $holding->position_type !== 'WAREHOUSE' || !$holding->inventory_balance_id
            || ($itemId && (int) $physical->item_id !== $itemId)
            || ($balanceId && (int) $holding->inventory_balance_id !== $balanceId)) {
            throw ValidationException::withMessages(['physical_material_id' => '所选实物不在指定仓库余额中、不可用或已经发生其他流转。']);
        }
        $this->holdingAttributes((array) $holding);
        return $physical;
    }

    public function warehouseHolding(InventoryBalance $balance, string $form = 'FULL_STOCK', ?int $materialLotId = null): object
    {
        $balance = InventoryBalance::query()->lockForUpdate()->findOrFail($balance->id);
        $lotId = $materialLotId ?: (int) ($balance->material_lot_id ?? 0);
        if (!$lotId) {
            $lotId = DB::table('erp_material_lots')->insertGetId([
                'lot_no' => $this->numbers->next('material_lot', 'ML'),
                'item_id' => $balance->item_id,
                'material_form' => $form,
                'source_type' => 'inventory_balance',
                'source_id' => $balance->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        if ($balance->material_lot_id && (int) $balance->material_lot_id !== $lotId) {
            throw ValidationException::withMessages(['material_lot_id' => '目标库存余额已经属于另一材料批次，不能混放实物。']);
        }
        if (!$balance->material_lot_id) {
            $balance->update(['material_lot_id' => $lotId]);
            DB::table('erp_inventory_batches')->where('item_id', $balance->item_id)->where('batch_no', $balance->batch_no)
                ->update(['material_lot_id' => $lotId]);
        }
        $holding = DB::table('erp_material_holdings')->where('inventory_balance_id', $balance->id)->lockForUpdate()->first();
        if (!$holding) {
            $id = DB::table('erp_material_holdings')->insertGetId($this->holdingAttributes([
                'material_lot_id' => $lotId,
                'position_type' => 'WAREHOUSE',
                'position_id' => $balance->warehouse_id,
                'inventory_balance_id' => $balance->id,
                'quantity' => null,
                'total_cost' => null,
                'status' => 'ACTIVE',
                'business_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
            $holding = DB::table('erp_material_holdings')->where('id', $id)->first();
        }
        if ((int) $holding->material_lot_id !== $lotId || $holding->position_type !== 'WAREHOUSE' || $holding->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['holding' => '仓库实物持有位置与库存余额不一致。']);
        }
        $this->holdingAttributes((array) $holding);
        return $holding;
    }

    public function nonWarehouseHolding(int $lotId, string $positionType, int $positionId, string $cost, string $status): int
    {
        $this->holdingAttributes(['position_type' => $positionType, 'inventory_balance_id' => null,
            'quantity' => '1', 'total_cost' => $cost]);
        return DB::table('erp_material_holdings')->insertGetId($this->holdingAttributes([
            'material_lot_id' => $lotId,
            'position_type' => $positionType,
            'position_id' => $positionId,
            'inventory_balance_id' => null,
            'quantity' => '1',
            'total_cost' => $cost,
            'status' => $status,
            'business_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    public function movePhysical(
        object $physical,
        object $sourceHolding,
        int $targetHoldingId,
        string $action,
        string $physicalStatus,
        ?int $inventoryTransactionId,
        int $operatorId = 0,
    ): void {
        DB::table('erp_material_movements')->insert([
            'movement_no' => $this->numbers->next('material_movement', 'MM'),
            'source_holding_id' => $sourceHolding->id,
            'target_holding_id' => $targetHoldingId,
            'action' => $action,
            'quantity' => '1',
            'total_cost' => (string) $physical->total_cost,
            'inventory_transaction_id' => $inventoryTransactionId,
            'operator_legacy_id' => $operatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('erp_material_physicals')->where('id', $physical->id)->update([
            'current_holding_id' => $targetHoldingId,
            'status' => $physicalStatus,
            'business_version' => (int) $physical->business_version + 1,
            'updated_at' => now(),
        ]);
    }

    /** 面积余板只保存人工确认的面积，不能把缺失外形伪造成可排版的矩形。 */
    public function createManufacturingRemnant(
        \App\Models\Erp\MfgCuttingBatch $batch,
        array $input,
        array $remnant,
        InventoryBalance $balance,
        InventoryTransactionItem $transactionItem,
        int $operatorId,
    ): int {
        $source = DB::table('erp_material_physicals')->where('id', $input['physical_material_id'])->lockForUpdate()->first();
        $sourceHolding = $source ? DB::table('erp_material_holdings')->where('id', $source->current_holding_id)->lockForUpdate()->first() : null;
        if (! $source || ! $sourceHolding || $source->status !== 'CUTTING' || $sourceHolding->position_type !== 'MFG_CUTTING'
            || (int) $sourceHolding->position_id !== (int) $batch->id || (int) $source->item_id !== (int) $balance->item_id) {
            throw ValidationException::withMessages(['remnants' => '原板不在当前开料批次，不能生成余料身份。']);
        }
        $uncut = ! empty($remnant['uncut_return']) && bccomp((string) $remnant['consumed_measure'], '0', 12) === 0
            && bccomp((string) $remnant['measure_qty'], (string) $input['input_measure'], 12) === 0;
        $holding = $this->warehouseHolding($balance, $uncut ? $source->material_form : 'REMNANT', (int) $balance->material_lot_id);
        if ($uncut) {
            if ($sourceHolding->status !== 'ACTIVE' || bccomp((string) $sourceHolding->total_cost, (string) $input['cost_amount'], 4) !== 0
                || bccomp((string) $source->total_cost, (string) $remnant['cost_amount'], 4) !== 0)
                throw ValidationException::withMessages(['remnants' => '原料全退的持有状态或成本已变化，请刷新核对。']);
            $this->movePhysical($source, $sourceHolding, (int) $holding->id, 'MFG_UNCUT_RETURN', 'AVAILABLE', (int) $transactionItem->transaction_id, $operatorId);
            DB::table('erp_material_holdings')->where('id', $sourceHolding->id)->update(MaterialHoldingInvariant::debit($sourceHolding, '1', (string) $input['cost_amount'])
                + ['status' => 'CLOSED', 'business_version' => (int) $sourceHolding->business_version + 1, 'updated_at' => now()]);
            return (int) $source->id;
        }
        $length = $input['mode'] === 'length';
        $dimensions = $length ? ['length_mm' => bcmul((string) $remnant['measure_qty'], '1000', 2)]
            : ['area_m2' => CuttingDecimal::value($remnant['measure_qty'], 12), 'thickness_mm' => $input['dimensions']['thickness_mm'] ?? null];
        if (isset($input['dimensions']['nominal_thickness_mm'])) $dimensions['nominal_thickness_mm'] = $input['dimensions']['nominal_thickness_mm'];
        $id = DB::table('erp_material_physicals')->insertGetId([
            'physical_no' => $this->numbers->next('material_physical', $length ? 'TUBE' : 'PLATE'), 'item_id' => $source->item_id,
            'source_transaction_item_id' => $transactionItem->id, 'material_lot_id' => $balance->material_lot_id,
            'current_holding_id' => $holding->id, 'root_physical_id' => $source->root_physical_id ?: $source->id, 'parent_physical_id' => $source->id,
            'material_form' => 'REMNANT', 'shape' => $length ? 'LENGTH' : 'AREA_ONLY', 'dimensions' => json_encode($dimensions, JSON_THROW_ON_ERROR),
            'total_cost' => $remnant['cost_amount'], 'status' => 'AVAILABLE', 'business_version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('erp_material_movements')->insert([
            'movement_no' => $this->numbers->next('material_movement', 'MM'), 'source_holding_id' => $sourceHolding->id,
            'target_holding_id' => $holding->id, 'action' => 'MFG_REMNANT_RETURN', 'quantity' => '1', 'total_cost' => $remnant['cost_amount'],
            'inventory_transaction_id' => $transactionItem->transaction_id, 'operator_legacy_id' => $operatorId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $id;
    }

    /** 原板成本拆为真实余板与半成品净耗，旧身份只作历史，不能再次领入。 */
    public function completeManufacturingCut(\App\Models\Erp\MfgCuttingBatch $batch, array $input, string $netCost, int $operatorId, bool $scrapRemnant = false): int
    {
        $physical = DB::table('erp_material_physicals')->where('id', $input['physical_material_id'])->lockForUpdate()->first();
        $holding = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first() : null;
        if (! $physical || ! $holding || $physical->status !== 'CUTTING' || $holding->position_type !== 'MFG_CUTTING'
            || (int) $holding->position_id !== (int) $batch->id || $holding->status !== 'ACTIVE'
            || bccomp((string) $holding->total_cost, (string) $input['cost_amount'], 4) !== 0) {
            throw ValidationException::withMessages(['cutting' => '原板开料持有状态或金额已变化，不能结算。']);
        }
        $targetId = $this->nonWarehouseHolding((int) $physical->material_lot_id, 'MFG_OUTPUT', (int) $batch->id, $netCost, 'CONSUMED');
        $movementId = DB::table('erp_material_movements')->insertGetId([
            'movement_no' => $this->numbers->next('material_movement', 'MM'), 'source_holding_id' => $holding->id, 'target_holding_id' => $targetId,
            'action' => $scrapRemnant ? 'MFG_REMNANT_SCRAP' : 'MFG_CUT_SETTLED', 'quantity' => '1', 'total_cost' => $netCost,
            'inventory_transaction_id' => $batch->inventory_return_transaction_id, 'operator_legacy_id' => $operatorId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('erp_material_holdings')->where('id', $holding->id)->update(MaterialHoldingInvariant::debit($holding, '1', (string) $input['cost_amount'])
            + ['status' => 'CLOSED', 'business_version' => (int) $holding->business_version + 1, 'updated_at' => now()]);
        DB::table('erp_material_physicals')->where('id', $physical->id)->update([
            'current_holding_id' => $targetId, 'status' => 'CONSUMED', 'first_cut_at' => $physical->first_cut_at ?: now(),
            'business_version' => (int) $physical->business_version + 1, 'updated_at' => now(),
        ]);
        return $movementId;
    }

    private function openAdjustmentLinks(?int $ignoreAdjustmentId = null): Builder
    {
        return DB::table('erp_inventory_adjustment_item_physicals as link')
            ->join('erp_inventory_adjustment_items as line', 'line.id', '=', 'link.adjustment_item_id')
            ->join('erp_inventory_adjustments as doc', 'doc.id', '=', 'line.adjustment_id')
            ->whereIn('doc.adjustment_status', ['draft', 'submitted'])
            ->when($ignoreAdjustmentId, fn ($query) => $query->where('doc.id', '<>', $ignoreAdjustmentId));
    }

    private function openPurchaseReturnLinks(?int $ignoreReturnId = null): Builder
    {
        return DB::table('erp_purchase_return_item_physicals as link')
            ->join('erp_purchase_return_items as line', 'line.id', '=', 'link.purchase_return_item_id')
            ->join('erp_purchase_returns as doc', 'doc.id', '=', 'line.return_id')
            ->whereIn('doc.return_status', ['draft', 'submitted', 'pending_outbound'])
            ->when($ignoreReturnId, fn ($query) => $query->where('doc.id', '<>', $ignoreReturnId));
    }

    public function assertPhysicalNotInOpenDocument(int $physicalId, ?int $ignoreAdjustmentId = null, ?int $ignoreReturnId = null): void
    {
        $adjustment = $this->openAdjustmentLinks($ignoreAdjustmentId)->where('link.physical_material_id', $physicalId)->exists();
        $purchaseReturn = $this->openPurchaseReturnLinks($ignoreReturnId)->where('link.physical_material_id', $physicalId)->exists();
        if ($adjustment || $purchaseReturn) {
            throw ValidationException::withMessages(['physical_material_id' => '该实物已被另一张未完成的调整单或采购退货单占用。']);
        }
    }

    private function holdingAttributes(array $attributes): array
    {
        try {
            return MaterialHoldingInvariant::attributes($attributes);
        } catch (\App\Exceptions\Erp\WorkOrderDomainException $exception) {
            throw ValidationException::withMessages(['holding' => $exception->getMessage()]);
        }
    }

    private function createPhysical(
        int $itemId,
        int $sourceTransactionItemId,
        int $lotId,
        int $holdingId,
        array $dimensions,
        string $cost,
    ): int {
        $id = DB::table('erp_material_physicals')->insertGetId([
            'physical_no' => $this->numbers->next('material_physical', isset($dimensions['width_mm']) ? 'PLATE' : 'TUBE'),
            'item_id' => $itemId,
            'source_transaction_item_id' => $sourceTransactionItemId,
            'material_lot_id' => $lotId,
            'current_holding_id' => $holdingId,
            'material_form' => 'FULL_STOCK',
            'shape' => isset($dimensions['width_mm']) ? 'RECTANGLE' : 'LENGTH',
            'dimensions' => json_encode($this->dimensions($dimensions), JSON_THROW_ON_ERROR),
            'total_cost' => $cost,
            'status' => 'AVAILABLE',
            'business_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('erp_material_physicals')->where('id', $id)->update(['root_physical_id' => $id]);
        return $id;
    }

    private function dimensions(mixed $value): array
    {
        if (!is_array($value) || !isset($value['length_mm'])
            || array_diff(array_keys($value), ['length_mm', 'width_mm', 'thickness_mm', 'nominal_thickness_mm']) !== []) {
            throw ValidationException::withMessages(['dimensions' => '管材必须填写实际长度，板材必须填写实际长、宽、厚。']);
        }
        $result = [];
        foreach ($value as $key => $number) {
            if ($key === 'nominal_thickness_mm' && $number === null) continue;
            $scale = str_ends_with($key, 'thickness_mm') ? 3 : 2;
            if ((!is_string($number) && !is_int($number)) || !preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D', (string) $number)
                || bccomp((string) $number, '0', $scale) <= 0) {
                throw ValidationException::withMessages(['dimensions' => '尺寸必须大于 0，长宽最多两位小数，厚度最多三位小数。']);
            }
            $result[$key] = bcadd((string) $number, '0', $scale);
        }
        return $result;
    }

    private function money(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^\d{1,14}(?:\.\d{1,4})?$/', (string) $value)) {
            throw ValidationException::withMessages(['total_cost' => '实物总成本必须使用非负且最多四位小数的十进制值。']);
        }
        return bcadd((string) $value, '0', 4);
    }

    private function assertPhysicalItem(Item $item): void
    {
        if (! in_array($item->cuttingMode(), ['sheet', 'length'], true)) {
            throw ValidationException::withMessages(['item_id' => "实物管理物料 {$item->item_code} 必须配置为板材或管材下料模式。"]);
        }
    }

    /**
     * 仅开料允许历史实物缺少几何资料。单件独占余额时按该余额折算，多件共用余额时每件暂按 1；
     * 使用在库数而非可用数，以免有冻结、配料占用时将一件实物拆零扣出。调用方仍须校验可用量和身份。
     */
    public function cuttingInventoryQuantity(Item $item, object $physical, InventoryBalance $balance): string
    {
        $dimensions = $physical->dimensions ?? [];
        if (is_string($dimensions)) $dimensions = json_decode($dimensions, true, 512, JSON_THROW_ON_ERROR);
        if ($item->cuttingMode() === 'sheet') {
            if ((float) ($dimensions['area_m2'] ?? 0) > 0)
                return $this->inventoryQuantity($item, ['shape' => 'AREA_ONLY', 'dimensions' => $dimensions]);
            if ((float) ($dimensions['length_mm'] ?? 0) > 0 && (float) ($dimensions['width_mm'] ?? 0) > 0) {
                // 厚度不参与面积计算，缺厚度时仍按实际长宽记账。
                if (! empty($dimensions['thickness_mm'])) return $this->inventoryQuantity($item, $physical);
                return $this->sheetInventoryQuantity(['shape' => 'RECTANGLE',
                    'dimensions' => array_intersect_key($dimensions, array_flip(['length_mm', 'width_mm']))], $item->cuttingSpec(), true);
            }
        } elseif ((float) ($dimensions['length_mm'] ?? 0) > 0) {
            return $this->inventoryQuantity($item, $physical);
        }
        $this->assertPhysicalItem($item);
        $kind = app(StockMeasureService::class)->profile($item)['kind'] ?? null;
        if ($kind === ($item->cuttingMode() === 'sheet' ? 'sheet' : 'root')) return '1.00000000';
        if ($kind !== ($item->cuttingMode() === 'sheet' ? 'm2' : 'm'))
            throw ValidationException::withMessages(['unit_id' => '开料实物的下料方式与库存单位不符。']);
        $shared = DB::table('erp_material_physicals as p')->join('erp_material_holdings as h', 'h.id', '=', 'p.current_holding_id')
            ->where('h.inventory_balance_id', $balance->id)->where('h.position_type', 'WAREHOUSE')->where('h.status', 'ACTIVE')
            ->where('p.id', '!=', $physical->id)->exists();
        return $shared ? '1.00000000' : bcadd((string) $balance->quantity_on_hand, '0', 8);
    }

    /** 逐件身份与库存基本单位分开。实物以实际长宽或面积换算，不得用标准尺寸替代实测值。 */
    public function inventoryQuantity(Item $item, object|array $physical): string
    {
        $this->assertPhysicalItem($item);
        $spec = $item->cuttingSpec();
        $row = $physical instanceof \Illuminate\Database\Eloquent\Model ? $physical->toArray() : (array) $physical;
        if ($item->cuttingMode() === 'length') {
            if (isset($row['shape']) && strtoupper((string) $row['shape']) !== 'LENGTH') throw ValidationException::withMessages(['dimensions' => '管材实物外形必须与长度下料类型一致。']);
            $dimensions = $row['dimensions'] ?? [];
            if (is_string($dimensions)) $dimensions = json_decode($dimensions, true, 512, JSON_THROW_ON_ERROR);
            $dimensions = $this->dimensions($dimensions);
            if (isset($dimensions['width_mm'])) throw ValidationException::withMessages(['dimensions' => '管材逐根实物只登记实际长度，不能按矩形板材建档。']);
            if ($spec['cutting_measure_role'] === 'length_piece') return '1.00000000';
            if ($spec['cutting_measure_role'] !== 'length_measure') throw ValidationException::withMessages(['unit_id' => '管材库存单位必须为定长件数或长度计量。']);
            return CuttingQuantityCalculator::inventoryFromMeasure(bcdiv($dimensions['length_mm'], '1000', 8), $spec);
        }
        return $this->sheetInventoryQuantity($physical, $spec);
    }

    private function sheetInventoryQuantity(object|array $physical, array $spec, bool $legacy = false): string
    {
        if (! in_array($spec['cutting_measure_role'], ['area_piece', 'area_measure'], true))
            throw ValidationException::withMessages(['unit_id' => '板材库存单位必须为定尺板片或面积计量。']);
        $measured = $spec['cutting_measure_role'] === 'area_measure';
        $area = $this->areaQuantity($physical, $measured ? $spec : null, $legacy);
        return $measured ? $area : '1.00000000';
    }

    /** 未指定库存单位时返回真实平方米面积。两位小数的长宽相乘后，平方米最多需要十位小数。 */
    public function areaQuantity(object|array $physical, ?array $spec = null, bool $legacy = false): string
    {
        $row = $physical instanceof \Illuminate\Database\Eloquent\Model ? $physical->toArray() : (array) $physical;
        $dimensions = $row['dimensions'] ?? [];
        if (is_string($dimensions)) $dimensions = json_decode($dimensions, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($dimensions)) throw ValidationException::withMessages(['dimensions' => '板材缺少真实尺寸或余料面积。']);
        $shape = strtoupper((string) ($row['shape'] ?? (isset($dimensions['area_m2']) ? 'AREA_ONLY' : 'RECTANGLE')));
        if ($shape === 'AREA_ONLY') {
            $area = (string) ($dimensions['area_m2'] ?? '');
            if (! preg_match('/^\d{1,10}(?:\.\d{1,12})?$/D', $area)) {
                throw ValidationException::withMessages(['dimensions' => '余板必须保留真实平方米面积。']);
            }
            if (bccomp($area, '0', 12) <= 0) throw ValidationException::withMessages(['dimensions' => '板材实际面积必须大于零。']);
            if ($spec !== null) return CuttingQuantityCalculator::inventoryFromMeasure($area, $spec);
        } elseif ($shape === 'RECTANGLE') {
            $dimensions = $this->dimensions($dimensions);
            if (! isset($dimensions['width_mm']) || (! $legacy && ! isset($dimensions['thickness_mm']))) throw ValidationException::withMessages(['dimensions' => '板材必须填写实际长、宽、厚。']);
            $squareMm = bcmul($dimensions['length_mm'], $dimensions['width_mm'], 4);
            if ($spec !== null) return CuttingQuantityCalculator::inventoryFromMeasure($squareMm, $spec, 1000000);
            $area = bcdiv($squareMm, '1000000', 10);
        } else {
            throw ValidationException::withMessages(['dimensions' => '板材外形不能确定真实面积。']);
        }
        return bccomp($area, bcadd($area, '0', 8), 12) === 0 ? bcadd($area, '0', 8) : $area;
    }

    private function isWhole(string $value): bool
    {
        return bccomp($value, bcadd($value, '0', 0), 8) === 0 && bccomp($value, '0', 8) >= 0;
    }

    private function qualifiedBaseQuantity(PurchaseReceiptItem $line): string
    {
        if ($line->final_stockable_base_qty !== null) return (string) $line->final_stockable_base_qty;
        if ($line->qualified_base_qty !== null) return (string) $line->qualified_base_qty;
        return (string) $line->qualified_qty;
    }
}
