<?php

namespace App\Services\Erp\Inventory;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryTransaction;
use App\Models\Erp\Item;
use App\Services\Erp\MaterialPhysicalService;
use App\Models\Erp\PurchaseLog;
use App\Services\Erp\PurchaseReceiptCostAdjustmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 实物管理物料（板材等逐张管理）的过账守卫：数量变化必须绑定已落库的正式实物动作。
 * 各业务的实物校验集中在这里，过账内核只调用 assertChange / assertAuthoritativeTotal。
 */
class PhysicalPostingGuard
{
    /** 纯金额过账必须逐行匹配同事务正式更正日志，不能用零数量绕过实物动作守卫。 */
    public function assertCostAdjustment(InventoryTransaction $transaction, array $line, Item $item, InventoryBalance $balance): array
    {
        $log = PurchaseLog::query()->lockForUpdate()->find($transaction->source_id);
        $receiptItem = $log ? DB::table('erp_purchase_receipt_items')->where('id', (int) data_get($log->evidence, 'receipt_item_id'))
            ->where('receipt_id', $log->target_id)->where('item_id', $item->id)->lockForUpdate()->first() : null;
        $plan = collect(data_get($log?->evidence, 'inventory_adjustments', []));
        $rows = $plan->where('balance_id', $balance->id);
        $row = $rows->count() === 1 ? $rows->first() : null;
        $valid = $balance->exists && $transaction->transaction_type === PurchaseReceiptCostAdjustmentService::TYPE
            && $transaction->source_type === PurchaseReceiptCostAdjustmentService::SOURCE && $transaction->posting_status === 'posted'
            && ($line['cost_source_type'] ?? null) === PurchaseReceiptCostAdjustmentService::SOURCE
            && ($line['source_type'] ?? null) === PurchaseReceiptCostAdjustmentService::SOURCE
            && (int) ($line['source_id'] ?? 0) === (int) $transaction->source_id
            && bccomp((string) $line['change_qty'], '0', 8) === 0 && $log && $log->action === PurchaseReceiptCostAdjustmentService::ACTION
            && $log->target_type === 'purchase_receipt' && $receiptItem && $row
            && (int) ($line['source_item_id'] ?? 0) === (int) $receiptItem->id
            && (int) $row['item_id'] === (int) $item->id
            && (int) $row['warehouse_id'] === (int) $line['warehouse_id'] && (int) $row['location_id'] === (int) $line['location_id']
            && (string) $row['batch_no'] === (string) $line['batch_no'] && (int) $row['unit_id'] === (int) $line['unit_id']
            && (int) $row['material_lot_id'] === (int) ($line['material_lot_id'] ?? 0)
            && bccomp((string) $row['quantity'], (string) $balance->quantity_on_hand, 8) === 0
            && bccomp((string) $row['old_value'], (string) $balance->inventory_value, 4) === 0
            && bccomp((string) $row['cost_amount'], (string) $line['cost_amount'], 4) === 0
            && bccomp(bcadd((string) $row['old_value'], (string) $row['cost_amount'], 4), (string) $row['new_value'], 4) === 0
            && bccomp((string) $row['new_value'], '0', 4) >= 0
            && bccomp($plan->reduce(fn ($sum, $entry) => bcadd($sum, (string) $entry['old_value'], 4), '0'),
                (string) data_get($log->evidence, 'old_inventory_cost_amount', '-1'), 4) === 0
            && bccomp($plan->reduce(fn ($sum, $entry) => bcadd($sum, (string) $entry['new_value'], 4), '0'),
                (string) data_get($log->evidence, 'new_inventory_cost_amount', '-1'), 4) === 0
            && ! DB::table('erp_inventory_transaction_items')->where('transaction_id', $transaction->id)
                ->where('item_id', $item->id)->where('warehouse_id', $balance->warehouse_id)
                ->where('location_id', $balance->location_id)->where('batch_no', $balance->batch_no)->exists();
        if (! $valid) throw ValidationException::withMessages(['cost_amount' => '库存补差与正式财务更正记录或当前库存金额不一致。']);
        foreach (['quantity_locked', 'quantity_defective', 'quantity_pending'] as $bucket) {
            if (bccomp((string) $balance->{$bucket}, '0', 8) !== 0) throw ValidationException::withMessages(['cost_amount' => '库存已被占用或冻结，不能更正在库成本。']);
        }
        if ($item->materialManagementMode() !== 'physical') {
            if ($row['physicals'] !== []) throw ValidationException::withMessages(['cost_amount' => '普通库存补差不能携带实物身份。']);
            return $row;
        }
        $holding = DB::table('erp_material_holdings')->where('id', $row['holding_id'])->lockForUpdate()->first();
        if (! $holding || (int) $holding->inventory_balance_id !== (int) $balance->id
            || $holding->position_type !== 'WAREHOUSE' || $holding->status !== 'ACTIVE' || $holding->quantity !== null || $holding->total_cost !== null
            || (int) $holding->business_version !== (int) $row['holding_version']) {
            throw ValidationException::withMessages(['cost_amount' => '实物持有位置已变化，请刷新后重新核对。']);
        }
        $quantity = '0';
        $oldCost = '0';
        $newCost = '0';
        $ids = [];
        foreach ($row['physicals'] as $target) {
            $physical = DB::table('erp_material_physicals')->where('id', $target['id'])->lockForUpdate()->first();
            $source = $physical ? DB::table('erp_inventory_transaction_items as source')
                ->join('erp_inventory_transactions as tx', 'tx.id', '=', 'source.transaction_id')
                ->where('source.id', $physical->source_transaction_item_id)->where('source.source_type', 'purchase_receipt')
                ->where('source.source_id', $log->target_id)->where('source.source_item_id', $receiptItem->id)
                ->where('source.item_id', $item->id)->where('tx.posting_status', 'posted')
                ->whereIn('tx.transaction_type', ['purchase_receipt_posting', 'purchase_receipt_quality_release'])->exists() : false;
            if (! $physical || ! $source || in_array($physical->id, $ids)
                || ! in_array($physical->source_transaction_item_id, $row['source_transaction_item_ids'])
                || (int) $physical->source_transaction_item_id !== (int) $target['source_transaction_item_id']
                || (int) $physical->item_id !== (int) $item->id || (int) $physical->material_lot_id !== (int) $balance->material_lot_id
                || (int) $physical->current_holding_id !== (int) $holding->id || (int) $physical->business_version !== (int) $target['business_version']
                || $physical->status !== 'AVAILABLE' || $physical->first_cut_at || $physical->parent_physical_id || $physical->material_form !== 'FULL_STOCK'
                || bccomp((string) $physical->total_cost, (string) $target['old_cost'], 4) !== 0
                || bccomp((string) $target['new_cost'], '0', 4) < 0
                || bccomp(app(MaterialPhysicalService::class)->inventoryQuantity($item, $physical), (string) $target['quantity'], 8) !== 0) {
                throw ValidationException::withMessages(['cost_amount' => '实物身份、版本或成本与财务更正记录不一致。']);
            }
            $ids[] = $physical->id;
            $quantity = bcadd($quantity, (string) $target['quantity'], 8);
            $oldCost = bcadd($oldCost, (string) $target['old_cost'], 4);
            $newCost = bcadd($newCost, (string) $target['new_cost'], 4);
        }
        if ($ids === [] || bccomp($quantity, (string) $row['quantity'], 8) !== 0 || bccomp($oldCost, (string) $row['old_value'], 4) !== 0
            || bccomp($newCost, (string) $row['new_value'], 4) !== 0
            || DB::table('erp_material_physicals')->where('current_holding_id', $holding->id)->whereNotIn('id', $ids)->exists()) {
            throw ValidationException::withMessages(['cost_amount' => '实物补差数量及金额必须与整笔库存余额守恒。']);
        }
        return $row;
    }

    /** 实物总成本只允许正式包装/调拨身份与开料批次；返回 [实物权威总成本, 开料实物总成本]。 */
    public function assertAuthoritativeTotal(InventoryTransaction $transaction, array $line, Item $item): array
    {
        $packingPhysicalTotal = ($line['cost_source_type'] ?? null) === 'shipment_packing_physical_total';
        $cuttingPhysicalTotal = ($line['cost_source_type'] ?? null) === 'mfg_cutting_physical_total';
        $transferPhysicalTotal = ($line['cost_source_type'] ?? null) === 'physical_transfer_total';
        if ($transferPhysicalTotal && ($transaction->source_type !== 'material_physical_transfer'
            || ! in_array($transaction->transaction_type, ['physical_material_transfer', 'physical_material_transfer_outbound', 'physical_material_transfer_inbound'], true)
            || ! in_array($line['physical_operation'] ?? null, ['transfer_out', 'transfer_in'], true)
            || $item->materialManagementMode() !== 'physical'))
            throw ValidationException::withMessages(['cost_amount' => '实物调拨总成本必须来自已绑定身份的正式调拨单。']);
        if ($packingPhysicalTotal && ($transaction->source_type !== 'shipment_packing_material'
            || $transaction->transaction_type !== 'shipment_packing_material_outbound'
            || ($line['source_type'] ?? null) !== 'shipment_packing_operation'
            || $item->materialManagementMode() !== 'physical')) throw ValidationException::withMessages(['cost_amount' => '包装实物总成本仅能来自正式包装用料及实物身份。']);
        if ($cuttingPhysicalTotal && ($transaction->source_type !== 'mfg_cutting_batch'
            || $transaction->transaction_type !== 'mfg_cutting_issue_outbound'
            || ($line['physical_operation'] ?? null) !== 'mfg_cutting_issue'
            || $item->materialManagementMode() !== 'physical')) throw ValidationException::withMessages(['cost_amount' => '开料实物总成本必须来自正式开料批次及逐张来源。']);
        $identityPhysicalTotal = $item->materialManagementMode() === 'physical'
            && in_array($line['physical_operation'] ?? null, ['adjustment_decrease', 'purchase_return', 'disposal'], true);
        return [$packingPhysicalTotal || $transferPhysicalTotal || $identityPhysicalTotal, $cuttingPhysicalTotal];
    }

    public function assertChange(
        InventoryTransaction $transaction,
        array $line,
        Item $item,
        InventoryBalance $balance,
    ): void {
        $quantity = (string) $line['change_qty'];
        $operation = $line['physical_operation'] ?? null;
        $physicals = app(MaterialPhysicalService::class);

        if (in_array($operation, ['mfg_cutting_issue', 'mfg_cutting_remnant'], true)) {
            $batch = \App\Models\Erp\MfgCuttingBatch::query()->lockForUpdate()->find($transaction->source_id);
            $input = $batch ? collect($batch->input_lines)->firstWhere('source_key', $line['cutting_source_key'] ?? null) : null;
            $physical = $input ? DB::table('erp_material_physicals')->where('id', $input['physical_material_id'])->lockForUpdate()->first() : null;
            $valid = $batch && $input && $physical
                && $transaction->source_type === 'mfg_cutting_batch' && ($line['source_type'] ?? null) === 'mfg_cutting_batch'
                && (int) $line['source_id'] === (int) $batch->id && (int) $input['item_id'] === (int) $item->id
                && (int) $physical->item_id === (int) $item->id && (int) ($line['physical_material_id'] ?? 0) === (int) $physical->id;
            if ($valid && $batch->status === 'issued' && $operation === 'mfg_cutting_issue' && ! $batch->inventory_issue_transaction_id
                && $transaction->transaction_type === 'mfg_cutting_issue_outbound'
                && (int) $input['inventory_balance_id'] === (int) $balance->id
                && bccomp($quantity, bcsub('0', (string) ($input['inventory_qty'] ?? $input['qty']), 8), 8) === 0
                && bccomp($physicals->cuttingInventoryQuantity($item, $physical, $balance), (string) ($input['inventory_qty'] ?? $input['qty']), 8) === 0
                && bccomp((string) $line['cost_amount'], bcsub('0', (string) $physical->total_cost, 4), 4) === 0
                && $this->atBalance((int) $physical->id, (int) $item->id, (int) $balance->id)) return;
            $remnant = $batch ? collect($batch->remnants ?? [])->firstWhere('source_key', $line['cutting_source_key'] ?? null) : null;
            if ($valid && $batch->status === 'awaiting_confirm' && $batch->settlement_key && ! empty($remnant['self_recorded']) && ! empty($remnant['recorded_by_legacy_id'])
                && $operation === 'mfg_cutting_remnant' && $batch->inventory_issue_transaction_id && ! $batch->inventory_return_transaction_id
                && $transaction->transaction_type === 'mfg_cutting_remnant_inbound' && $physical->status === 'CUTTING'
                && $remnant && bccomp((string) $remnant['measure_qty'], '0', 8) > 0
                && bccomp($quantity, in_array($input['inventory_unit_kind'] ?? $input['unit_kind'], ['m2', 'm'], true) ? (string) $remnant['measure_qty'] : '1', 8) === 0
                && (int) $remnant['warehouse_id'] === (int) $line['warehouse_id'] && (int) $remnant['location_id'] === (int) $line['location_id']
                && bccomp((string) $remnant['cost_amount'], (string) $line['cost_amount'], 4) === 0) return;
        }

        if ($operation === 'purchase_receipt') {
            $allocation = DB::table('erp_purchase_receipt_item_allocations as allocation')
                ->join('erp_purchase_receipt_items as item_line', 'item_line.id', '=', 'allocation.receipt_item_id')
                ->where('allocation.id', (int) ($line['physical_allocation_id'] ?? 0))
                ->where('item_line.receipt_id', $transaction->source_id)->where('item_line.item_id', $item->id)
                ->where('item_line.id', $line['source_item_id'] ?? 0)->where('item_line.batch_no', $line['batch_no'])
                ->where('allocation.warehouse_id', $line['warehouse_id'])->where('allocation.location_id', $line['location_id'])
                ->select('allocation.*')->lockForUpdate()->first();
            $entries = $allocation ? DB::table('erp_purchase_receipt_allocation_physicals')->where('allocation_id', $allocation->id)->lockForUpdate()->get() : collect();
            $actualQuantity = '0';
            foreach ($entries as $entry) $actualQuantity = bcadd($actualQuantity, $physicals->inventoryQuantity($item, $entry), 8);
            $valid = $transaction->source_type === 'purchase_receipt'
                && $transaction->transaction_type === 'purchase_receipt_posting'
                && bccomp($quantity, '0', 8) > 0
                && $allocation && ! $entries->contains(fn ($entry) => $entry->physical_material_id !== null || $entry->inventory_transaction_item_id !== null)
                && bccomp($quantity, (string) $allocation->base_qty, 8) === 0 && bccomp($quantity, $actualQuantity, 8) === 0
                && (int) ($line['physical_entry_count'] ?? -1) === $entries->count();
            if ($valid) return;
        }

        if (in_array($operation, ['adjustment_increase', 'adjustment_decrease'], true)) {
            $entry = DB::table('erp_inventory_adjustment_item_physicals as entry')
                ->join('erp_inventory_adjustment_items as item_line', 'item_line.id', '=', 'entry.adjustment_item_id')
                ->where('entry.id', (int) ($line['physical_entry_id'] ?? 0))
                ->where('item_line.adjustment_id', $transaction->source_id)
                ->where('item_line.item_id', $item->id)
                ->select('entry.*')
                ->lockForUpdate()
                ->first();
            $expectedDirection = $operation === 'adjustment_increase' ? 'increase' : 'decrease';
            $physical = $entry && $entry->physical_material_id ? DB::table('erp_material_physicals')->where('id', $entry->physical_material_id)->lockForUpdate()->first() : null;
            $entryQuantity = $entry ? $physicals->inventoryQuantity($item, $physical ?: $entry) : '0';
            $expectedQty = $operation === 'adjustment_increase' ? $entryQuantity : bcsub('0', $entryQuantity, 8);
            $valid = $transaction->source_type === 'inventory_adjustment'
                && $transaction->transaction_type === 'manual_adjustment'
                && $entry
                && $entry->direction === $expectedDirection
                && !$entry->inventory_transaction_item_id
                && bccomp($quantity, $expectedQty, 8) === 0;
            if ($valid && $expectedDirection === 'increase' && !$entry->physical_material_id
                && bccomp((string) $line['cost_amount'], (string) $entry->total_cost, 4) === 0) return;
            if ($valid && $expectedDirection === 'decrease'
                && $physical && bccomp((string) $line['cost_amount'], bcsub('0', (string) $physical->total_cost, 4), 4) === 0
                && (int) $entry->physical_material_id === (int) ($line['physical_material_id'] ?? 0)
                && $this->atBalance((int) $entry->physical_material_id, (int) $item->id, (int) $balance->id)) return;
        }

        if ($operation === 'purchase_return') {
            $link = DB::table('erp_purchase_return_item_physicals as link')
                ->join('erp_purchase_return_items as item_line', 'item_line.id', '=', 'link.purchase_return_item_id')
                ->where('link.id', (int) ($line['physical_link_id'] ?? 0))
                ->where('item_line.return_id', $transaction->source_id)
                ->where('item_line.item_id', $item->id)
                ->select('link.*')
                ->lockForUpdate()
                ->first();
            $physical = $link ? DB::table('erp_material_physicals')->where('id', $link->physical_material_id)->lockForUpdate()->first() : null;
            if ($transaction->source_type === 'purchase_return'
                && $transaction->transaction_type === 'purchase_return_outbound'
                && $link && !$link->inventory_transaction_item_id
                && (int) $link->physical_material_id === (int) ($line['physical_material_id'] ?? 0)
                && $physical && bccomp($quantity, bcsub('0', $physicals->inventoryQuantity($item, $physical), 8), 8) === 0
                && bccomp((string) $line['cost_amount'], bcsub('0', (string) $physical->total_cost, 4), 4) === 0
                && $this->atBalance((int) $link->physical_material_id, (int) $item->id, (int) $balance->id)) return;
        }

        if (in_array($operation, ['transfer_out', 'transfer_in'], true)) {
            $transfer = DB::table('erp_material_physical_transfers')
                ->where('id', (int) ($line['physical_transfer_id'] ?? 0))
                ->where('physical_material_id', (int) ($line['physical_material_id'] ?? 0))
                ->lockForUpdate()
                ->first();
            $physical = $transfer ? DB::table('erp_material_physicals')->where('id', $transfer->physical_material_id)->lockForUpdate()->first() : null;
            $snapshot = $transfer ? json_decode($transfer->source_snapshot ?? '{}', true, 512, JSON_THROW_ON_ERROR) : [];
            $transferQuantity = $physical ? $physicals->inventoryQuantity($item, $physical) : '0';
            $validBase = $transfer && $physical
                && isset($snapshot['item_id'], $snapshot['unit_id'], $snapshot['material_lot_id'], $snapshot['warehouse_id'], $snapshot['location_id'], $snapshot['batch_no'])
                && $transaction->source_type === 'material_physical_transfer'
                && (int) $transaction->source_id === (int) $transfer->id
                && ($line['source_type'] ?? null) === 'material_physical_transfer' && (int) ($line['source_id'] ?? 0) === (int) $transfer->id
                && (int) ($line['source_item_id'] ?? 0) === (int) $physical->id
                && (int) $physical->item_id === (int) $item->id
                && (int) ($line['material_lot_id'] ?? 0) === (int) $physical->material_lot_id
                && (int) ($snapshot['item_id'] ?? 0) === (int) $item->id
                && (int) ($snapshot['unit_id'] ?? 0) === (int) ($line['unit_id'] ?? 0)
                && (int) ($snapshot['material_lot_id'] ?? 0) === (int) $physical->material_lot_id
                && bccomp((string) $physical->total_cost, (string) $transfer->total_cost, 4) === 0
                && ($line['cost_source_type'] ?? null) === 'physical_transfer_total';
            if ($validBase && $operation === 'transfer_out'
                && $transfer->status === 'PENDING' && $physical->status === 'AVAILABLE'
                && (int) $physical->business_version === (int) $transfer->expected_version
                && in_array($transaction->transaction_type, ['physical_material_transfer', 'physical_material_transfer_outbound'], true)
                && bccomp($quantity, bcsub('0', $transferQuantity, 8), 8) === 0
                && bccomp((string) $line['cost_amount'], bcsub('0', (string) $transfer->total_cost, 4), 4) === 0
                && (int) $transfer->source_inventory_balance_id === (int) $balance->id
                && $this->atBalance((int) $physical->id, (int) $item->id, (int) $balance->id)) return;
            $holding = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->lockForUpdate()->first() : null;
            $sameWarehouse = $validBase && $transfer->status === 'PENDING' && $physical->status === 'AVAILABLE'
                && $transaction->transaction_type === 'physical_material_transfer'
                && (int) ($snapshot['warehouse_id'] ?? 0) === (int) $transfer->target_warehouse_id;
            $inTransit = $validBase && $transfer->status === 'IN_TRANSIT' && $physical->status === 'IN_TRANSIT'
                && (int) $physical->business_version === (int) $transfer->expected_version + 1
                && $transaction->transaction_type === 'physical_material_transfer_inbound' && ! $transfer->inbound_transaction_id
                && $holding && (int) $holding->id === (int) $transfer->transit_holding_id && $holding->position_type === 'TRANSIT'
                && (int) $holding->position_id === (int) $transfer->id && $holding->status === 'ACTIVE'
                && bccomp((string) $holding->quantity, '1', 8) === 0 && bccomp((string) $holding->total_cost, (string) $transfer->total_cost, 4) === 0;
            $outboundId = $sameWarehouse ? $transaction->id : ($transfer->outbound_transaction_id ?? null);
            $outboundProven = ($sameWarehouse || $inTransit) && DB::table('erp_inventory_transaction_items as transfer_out')
                ->join('erp_inventory_transactions as transfer_tx', 'transfer_tx.id', '=', 'transfer_out.transaction_id')
                ->where('transfer_out.transaction_id', $outboundId)->where('transfer_out.source_type', 'material_physical_transfer')
                ->where('transfer_out.source_id', $transfer->id)->where('transfer_out.source_item_id', $physical->id)
                ->where('transfer_out.item_id', $item->id)->where('transfer_out.material_lot_id', $physical->material_lot_id)
                ->where('transfer_out.unit_id', $snapshot['unit_id'])->where('transfer_out.warehouse_id', $snapshot['warehouse_id'])
                ->where('transfer_out.location_id', $snapshot['location_id'])->where('transfer_out.batch_no', $snapshot['batch_no'])
                ->where('transfer_out.change_qty', bcsub('0', $transferQuantity, 8))->where('transfer_out.cost_amount', bcsub('0', (string) $transfer->total_cost, 4))
                ->where('transfer_tx.source_type', 'material_physical_transfer')->where('transfer_tx.source_id', $transfer->id)->where('transfer_tx.posting_status', 'posted')
                ->where('transfer_tx.transaction_type', $sameWarehouse ? 'physical_material_transfer' : 'physical_material_transfer_outbound')->exists();
            if ($validBase && $operation === 'transfer_in'
                && $outboundProven
                && bccomp($quantity, $transferQuantity, 8) === 0
                && bccomp((string) $line['cost_amount'], (string) $transfer->total_cost, 4) === 0
                && (int) $transfer->target_warehouse_id === (int) $line['warehouse_id']
                && (int) $transfer->target_location_id === (int) $line['location_id']
                && (string) $transfer->target_batch_no === (string) $line['batch_no']) return;
        }

        if ($operation === 'disposal') {
            $disposal = DB::table('erp_material_physical_disposals')
                ->where('id', (int) ($line['physical_disposal_id'] ?? 0))
                ->where('physical_material_id', (int) ($line['physical_material_id'] ?? 0))
                ->where('status', 'PENDING')
                ->lockForUpdate()
                ->first();
            $physical = $disposal ? DB::table('erp_material_physicals')->where('id', $disposal->physical_material_id)->lockForUpdate()->first() : null;
            if ($disposal
                && $transaction->source_type === 'material_physical_disposal'
                && $transaction->transaction_type === 'physical_material_disposal'
                && (int) $transaction->source_id === (int) $disposal->id
                && $physical && bccomp($quantity, bcsub('0', $physicals->inventoryQuantity($item, $physical), 8), 8) === 0
                && bccomp((string) $line['cost_amount'], bcsub('0', (string) $physical->total_cost, 4), 4) === 0
                && $this->atBalance((int) $disposal->physical_material_id, (int) $item->id, (int) $balance->id)) return;
        }

        if ($transaction->source_type === 'shipment_packing_material' && $transaction->transaction_type === 'shipment_packing_material_outbound') {
            $anchor = DB::table('erp_shipment_packing_materials')->where('id', $transaction->source_id)
                ->where('operation_id', (int) ($line['source_id'] ?? 0))->lockForUpdate()->first();
            $material = $anchor && ($line['source_type'] ?? null) === 'shipment_packing_operation'
                && (! $anchor->inventory_transaction_id || (int) $anchor->inventory_transaction_id === (int) $transaction->id)
                ? DB::table('erp_shipment_packing_materials')->where('id', (int) ($line['source_item_id'] ?? 0))
                    ->where('operation_id', $anchor->operation_id)->where('inventory_balance_id', $balance->id)->where('item_id', $item->id)->lockForUpdate()->first()
                : null;
            $ids = $material ? (json_decode($material->serial_snapshot ?: '{}', true)['physical_material_ids'] ?? []) : [];
            $valid = $material && ! $material->inventory_transaction_id && count($ids) > 0 && count($ids) === count(array_unique($ids))
                && bccomp((string) $material->base_qty, (string) count($ids), 8) === 0 && bccomp($quantity, bcsub('0', (string) count($ids), 8), 8) === 0;
            $total = '0';
            $inventoryQuantity = '0';
            foreach ($ids as $id) {
                if (! $this->atBalance((int) $id, (int) $item->id, (int) $balance->id)) { $valid = false; break; }
                $physical = DB::table('erp_material_physicals')->where('id', $id)->first();
                $total = bcadd($total, (string) $physical->total_cost, 4);
                $inventoryQuantity = bcadd($inventoryQuantity, $physicals->inventoryQuantity($item, $physical), 8);
            }
            if ($material && count($ids) > 0 && (bccomp((string) $material->base_qty, $inventoryQuantity, 8) !== 0
                || bccomp($quantity, bcsub('0', $inventoryQuantity, 8), 8) !== 0)) {
                throw ValidationException::withMessages(['physical_material_ids' => '包装用量必须与所选逐件实物的实际面积或长度对应，请核对后再领用，不能把一张或一根当作一个基本库存单位。']);
            }
            if ($valid && bccomp((string) $material->base_qty, $inventoryQuantity, 8) === 0
                && bccomp((string) ($line['cost_amount'] ?? '0'), bcsub('0', $total, 4), 4) === 0) return;
        }
        throw ValidationException::withMessages([
            'physical_material_id' => '实物管理物料禁止通过普通数量接口改变库存；必须逐张绑定已落库的正式实物动作。',
        ]);
    }

    public function atBalance(int $physicalId, int $itemId, int $balanceId): bool
    {
        $physical = DB::table('erp_material_physicals')->where('id', $physicalId)->lockForUpdate()->first();
        $holding = $physical ? DB::table('erp_material_holdings')->where('id', $physical->current_holding_id)->first() : null;
        return $physical && $holding && $physical->status === 'AVAILABLE' && $holding->status === 'ACTIVE'
            && $holding->position_type === 'WAREHOUSE' && (int) $physical->item_id === $itemId
            && (int) $holding->inventory_balance_id === $balanceId;
    }
}
