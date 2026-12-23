<?php

namespace App\Services\Erp;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\Unit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryAvailabilityService
{
    private const CUSTOM_SUGGESTION = '定制商品不自动占用公共库存，须按单定制采购或生产（如确有本单专用现货可手工调整并写明原因）';

    /**
     * Paged pickers need a compact, read-only availability projection for a
     * small set of Item ids. It intentionally uses the same warehouse,
     * location, batch and safe-available rules as outbound allocation.
     *
     * @return array<int, float>
     */
    public function availableBaseQuantities(array $itemIds): array
    {
        $ids = collect($itemIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) return [];

        return $this->outboundBalanceQuery($ids->all())
            ->get()
            ->groupBy('item_id')
            ->map(fn (Collection $balances) => round($balances->sum(
                fn (InventoryBalance $balance) => $this->availableForOutbound($balance)
            ), 8))
            ->all();
    }

    /** 账面现存包含全部库存行；可用仍按正式出库边界计算，按物料和基本单位分池。 */
    public function inventoryBaseQuantities(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if (!$ids) return [];
        $pools = [];
        foreach (InventoryBalance::query()->whereIn('item_id', $ids)->selectRaw('item_id, unit_id, SUM(quantity_on_hand) AS qty')
            ->groupBy('item_id', 'unit_id')->get() as $row) {
            $pools[$row->item_id.':'.$row->unit_id] = ['on_hand_qty' => round((float) $row->qty, 8), 'available_qty' => 0.0];
        }
        $balances = $this->outboundBalanceQuery($ids)->with('item')->get();
        $lotIds = $balances->pluck('material_lot_id')->filter()->unique()->all();
        $lots = $lotIds ? DB::table('erp_material_lots')->whereIn('id', $lotIds)->get()->keyBy('id')->all() : [];
        foreach ($balances as $balance) {
            $key = $balance->item_id.':'.$balance->unit_id;
            $pools[$key] ??= ['on_hand_qty' => 0.0, 'available_qty' => 0.0];
            $pools[$key]['available_qty'] = round($pools[$key]['available_qty'] + $this->availableForOutbound($balance, 0, $lots), 8);
        }
        return $pools;
    }

    /** 可出库的库存行（仓库、库位、批次都有效且未过期）；可用量再按 availableForOutbound 计算。 */
    public function outboundBalanceQuery(?array $itemIds = null)
    {
        return InventoryBalance::query()
            ->select('erp_inventory_balances.*')
            ->join('erp_warehouses', 'erp_warehouses.id', '=', 'erp_inventory_balances.warehouse_id')
            ->join('erp_locations', 'erp_locations.id', '=', 'erp_inventory_balances.location_id')
            ->join('erp_inventory_batches', function ($join): void {
                $join->on('erp_inventory_batches.item_id', '=', 'erp_inventory_balances.item_id')
                    ->on('erp_inventory_batches.batch_no', '=', 'erp_inventory_balances.batch_no');
            })
            ->when($itemIds !== null, fn ($query) => $query->whereIn('erp_inventory_balances.item_id', $itemIds))
            ->whereIn('erp_warehouses.status', ['enabled', 'active'])
            ->whereIn('erp_locations.status', ['enabled', 'active'])
            ->whereIn('erp_inventory_batches.status', ['enabled', 'active'])
            ->where(function ($query): void {
                $query->whereNull('erp_inventory_batches.expire_date')
                    ->orWhere('erp_inventory_batches.expire_date', '>=', now()->toDateString());
            });
    }

    /**
     * Shared outbound boundary for order/work reservations, supplier returns,
     * exchanges and quality handling.
     */
    public function availableForOutbound(InventoryBalance $balance, float $ownReserved = 0, ?array $lots = null): float
    {
        // 最终办理只加回调用方已锁定的本次占用，其他占用、不良与待定量仍扣除。
        $ownReserved = max(0, min((float) $balance->quantity_locked, $ownReserved));
        // Plates and remnants are selected by physical identity, not Item totals.
        // Configured/staged lots also require their specific supply adapter; an
        // Item-only sales/picking query must not widen their eligibility.
        if ($balance->item?->materialManagementMode() === 'physical') return 0.0;
        if ($balance->material_lot_id) {
            $lotQuery = \Illuminate\Support\Facades\DB::table('erp_material_lots')->where('id', $balance->material_lot_id);
            if ($ownReserved > 0 && \Illuminate\Support\Facades\DB::transactionLevel() > 0) $lotQuery->lockForUpdate();
            $lot = $lots === null ? $lotQuery->first() : ($lots[$balance->material_lot_id] ?? null);
            if (! $lot) return 0.0;
            $ordinaryProduct = $lot->material_form === 'PRODUCT'
                && $balance->item?->item_type === 'finished_product'
                && $balance->item?->materialManagementMode() === 'quantity';
            if ((int) $lot->item_id !== (int) $balance->item_id || $lot->configuration_id || $lot->stage_id
                || (! $ordinaryProduct && ! in_array($lot->material_form, ['FULL_STOCK', 'STANDARD_LENGTH'], true))) return 0.0;
        }
        $calculated = $this->calculate(
            (float) $balance->quantity_on_hand,
            (float) $balance->quantity_locked - $ownReserved,
            (float) $balance->quantity_defective,
            (float) $balance->quantity_pending,
        );

        return max(0, min((float) $balance->quantity_available + $ownReserved, $calculated));
    }

    /** Exact decimal projection for planning; eligibility remains governed by the shared outbound boundary. */
    public function availableForOutboundDecimal(InventoryBalance $balance): string
    {
        if ($this->availableForOutbound($balance) <= 0) return '0.00000000';
        $calculated = bcsub(bcsub(bcsub((string) $balance->quantity_on_hand, (string) $balance->quantity_locked, 8),
            (string) $balance->quantity_defective, 8), (string) $balance->quantity_pending, 8);
        $available = bccomp($calculated, (string) $balance->quantity_available, 8) < 0 ? $calculated : (string) $balance->quantity_available;
        return bccomp($available, '0', 8) > 0 ? bcadd($available, '0', 8) : '0.00000000';
    }

    public function calculate(float $onHand, float $locked, float $defective, float $pending): float
    {
        return max(0, $onHand - $locked - $defective - $pending);
    }

    /** 本次到货不足一个销售单位时，只用无归属余量或旧库存补足这一余数，不借入受保护份额。 */
    public function purchaseReceiptQuantityLimits(SalesOrderLine $line, float $salesQty, array $arrivalLimits, array $protectedArrivalLimits): array
    {
        // 定制只能用本单显式到货。即使同一库存余额中已有旧货，也不能借来凑一个销售单位。
        if ($line->isCustomized()) return $arrivalLimits;

        $analysis = $this->analyzeSalesOrderLine($line, $salesQty, true, [], $arrivalLimits);
        $arrivalQty = (float) $analysis['available_base_qty'];
        if ($arrivalQty <= 0.00000001) return [];
        $factor = (float) $analysis['fulfillment_factor'];
        $precision = (int) (Unit::find($line->unit_id)?->decimal_places ?? 0);
        $salesUnits = $this->floorToPrecision($arrivalQty / $factor, $precision);
        if ($arrivalQty - round($salesUnits * $factor, 8) > 0.00000001) $salesUnits += 1 / (10 ** max(0, $precision));
        $remaining = round(max(0, min($salesQty, $salesUnits) * $factor - $arrivalQty), 8);
        if ($remaining <= 0.00000001) return $arrivalLimits;

        $expanded = $arrivalLimits;
        foreach ($this->eligibleBalances((int) $line->item_id, true) as $balance) {
            if ((int) $balance->unit_id !== (int) $line->item_base_unit_id) continue;
            $availableForCompletion = max(0, $this->safeAvailable($balance) - (float) ($protectedArrivalLimits[$balance->id] ?? 0));
            $take = min($remaining, $availableForCompletion);
            if ($take <= 0.00000001) continue;
            $expanded[$balance->id] = round((float) ($expanded[$balance->id] ?? 0) + $take, 8);
            $remaining = round($remaining - $take, 8);
            if ($remaining <= 0.00000001) return $expanded;
        }
        // 其他可用库存不够凑成下一最小销售单位时，不提前耗用它，仍只分配本次到货能表示的数量。
        return $arrivalLimits;
    }

    public function analyzeSalesOrderLine(SalesOrderLine $line, float $salesQty, bool $lock = false, array $plannedByBalance = [], ?array $baseQuantityLimits = null): array
    {
        $manualStockOnly = $baseQuantityLimits === null && $line->isCustomized();
        if (!$line->item_id) {
            return $this->emptyAnalysis($line, $salesQty, $manualStockOnly ? self::CUSTOM_SUGGESTION : '当前订单行没有默认库存物料');
        }

        $factor = (float) ($line->fulfillment_factor_snapshot ?: 0);
        if ($factor <= 0) {
            throw ValidationException::withMessages([
                'lines' => "第 {$line->line_no} 行缺少有效单位换算比例。",
            ]);
        }

        $balances = $this->eligibleBalances((int) $line->item_id, $lock, $baseQuantityLimits === null ? null : array_keys($baseQuantityLimits));
        if ($baseQuantityLimits !== null) $balances = $balances->where('unit_id', $line->item_base_unit_id)->values();
        $availableBaseQty = round($balances->sum(fn (InventoryBalance $balance) => max(0,
            min($this->safeAvailable($balance), (float) ($baseQuantityLimits[$balance->id] ?? INF)) - (float) ($plannedByBalance[$balance->id] ?? 0))), 8);
        $precision = (int) (Unit::find($line->unit_id)?->decimal_places ?? 0);
        $availableSalesQty = $this->floorToPrecision($availableBaseQty / $factor, $precision);
        // 只限制自动建议，保留真实可用量和库位，供生产确认时核实专用现货、填写调整原因。
        $split = SalesOrderFulfillmentPolicy::split($salesQty, $manualStockOnly ? 0.0 : $availableSalesQty, SalesOrderFulfillmentPolicy::isPurchaseLine($line));
        $shortage = $split['suggested_production_qty'] + $split['suggested_purchase_qty'];

        if ($manualStockOnly) {
            $reason = self::CUSTOM_SUGGESTION;
        } elseif ($availableBaseQty <= 0.00000001) {
            $reason = $split['suggested_purchase_qty'] > 0 ? '当前无可用库存，外购物料等待采购到货' : '当前无可用成品库存';
        } elseif ($shortage <= 0.00000001) {
            $reason = '当前可用成品库存能够满足本次确认数量';
        } else {
            $reason = $split['suggested_purchase_qty'] > 0
                ? '当前可用库存仅能部分满足，剩余数量等待外购到货'
                : '当前可用成品库存仅能部分满足，剩余数量进入生产';
        }

        return [
            'calculated_at' => now()->toDateTimeString(),
            'available_base_qty' => $availableBaseQty,
            'available_sales_qty' => $availableSalesQty,
            ...$split,
            'suggestion_reason' => $reason,
            'fulfillment_factor' => $factor,
            'balances' => $balances,
            'planned_by_balance' => $plannedByBalance,
            'base_quantity_limits' => $baseQuantityLimits,
        ];
    }

    public function allocateBaseQuantity(array $analysis, float $requiredBaseQty): array
    {
        $remaining = max(0, $requiredBaseQty);
        $allocations = [];
        /** @var Collection<int, InventoryBalance> $balances */
        $balances = $analysis['balances'];

        foreach ($balances as $balance) {
            if ($remaining <= 0.00000001) break;
            $available = max(0, min($this->safeAvailable($balance), (float) ($analysis['base_quantity_limits'][$balance->id] ?? INF))
                - (float) ($analysis['planned_by_balance'][$balance->id] ?? 0));
            $allocated = min($remaining, $available);
            if ($allocated <= 0.00000001) continue;
            $allocations[] = [
                'inventory_balance_id' => $balance->id,
                'warehouse_id' => $balance->warehouse_id,
                'location_id' => $balance->location_id,
                'batch_no' => $balance->batch_no,
                'base_qty' => round($allocated, 8),
                'available_before_qty' => round($available, 8),
            ];
            $remaining = max(0, $remaining - $allocated);
        }

        if ($remaining > 0.00000001) {
            throw ValidationException::withMessages([
                'lines' => '提交时成品可用库存已发生变化，请重新计算备货方案后再提交。',
            ]);
        }

        return $allocations;
    }

    public function eligibleBalances(int $itemId, bool $lock = false, ?array $balanceIds = null): Collection
    {
        $query = InventoryBalance::query()
            ->select('erp_inventory_balances.*')
            ->join('erp_warehouses', 'erp_warehouses.id', '=', 'erp_inventory_balances.warehouse_id')
            ->join('erp_locations', 'erp_locations.id', '=', 'erp_inventory_balances.location_id')
            ->join('erp_inventory_batches', function ($join) {
                $join->on('erp_inventory_batches.item_id', '=', 'erp_inventory_balances.item_id')
                    ->on('erp_inventory_batches.batch_no', '=', 'erp_inventory_balances.batch_no');
            })
            ->where('erp_inventory_balances.item_id', $itemId)
            ->when($balanceIds !== null, fn ($query) => $query->whereIn('erp_inventory_balances.id', $balanceIds))
            ->whereIn('erp_warehouses.status', ['enabled', 'active'])
            ->whereIn('erp_locations.status', ['enabled', 'active'])
            ->whereIn('erp_inventory_batches.status', ['enabled', 'active'])
            ->where(function ($query) {
                $query->whereNull('erp_inventory_batches.expire_date')
                    ->orWhere('erp_inventory_batches.expire_date', '>=', now()->toDateString());
            })
            ->where('erp_inventory_balances.quantity_available', '>', 0)
            ->whereRaw('(erp_inventory_balances.quantity_on_hand - erp_inventory_balances.quantity_locked - erp_inventory_balances.quantity_defective - erp_inventory_balances.quantity_pending) > 0')
            ->orderByRaw('CASE WHEN erp_inventory_batches.expire_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('erp_inventory_batches.expire_date')
            ->orderBy('erp_inventory_batches.created_at')
            ->orderBy('erp_inventory_balances.id');

        if ($lock) $query->lockForUpdate();
        return $query->get();
    }

    private function safeAvailable(InventoryBalance $balance): float
    {
        return $this->availableForOutbound($balance);
    }

    private function floorToPrecision(float $value, int $precision): float
    {
        $power = 10 ** max(0, $precision);
        return floor(($value + 0.0000000001) * $power) / $power;
    }

    private function emptyAnalysis(SalesOrderLine $line, float $salesQty, string $reason): array
    {
        return [
            'calculated_at' => now()->toDateTimeString(),
            'available_base_qty' => 0.0,
            'available_sales_qty' => 0.0,
            ...SalesOrderFulfillmentPolicy::split($salesQty, 0, SalesOrderFulfillmentPolicy::isPurchaseLine($line)),
            'suggestion_reason' => $reason,
            'fulfillment_factor' => (float) ($line->fulfillment_factor_snapshot ?: 0),
            'balances' => collect(),
        ];
    }
}
