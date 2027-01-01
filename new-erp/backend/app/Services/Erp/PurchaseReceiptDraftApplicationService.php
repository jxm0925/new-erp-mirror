<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseOrderItem;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItem;
use Illuminate\Support\Facades\DB;

final class PurchaseReceiptDraftApplicationService
{
    public function __construct(private readonly PurchaseDocumentApplicationService $documents) {}

    public function save(array $payload, ?PurchaseReceipt $receipt): PurchaseReceipt
    {
        return DB::transaction(function () use ($payload, $receipt) {
            $receiptService = app(PurchaseReceiptApplicationService::class);
            $scopes = app(PurchaseManagementScopeService::class);
            $priorLines = collect();
            if ($receipt) {
                $lockedOrderId = $receipt->order_id;
                if ($lockedOrderId) PurchaseOrder::query()->lockForUpdate()->findOrFail($lockedOrderId);
                $receipt = PurchaseReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
                abort_if((int) $receipt->order_id !== (int) $lockedOrderId, 422, '到货来源已变化，请刷新后重新保存');
                abort_if($receipt->confirm_status !== 'draft', 422, '只有草稿到货单可以编辑');
                $priorLines = $receipt->items()->lockForUpdate()->get()->keyBy('id');
                if (array_key_exists('management_scope', $payload)) {
                    $submittedScope = $scopes->assertScope($payload['management_scope']);
                    abort_if($receipt->management_scope !== null && $submittedScope !== $receipt->management_scope,
                        422, '到货单管理范围不能改变');
                }
                if ($receipt->order_id) {
                    abort_if(array_key_exists('order_id', $payload) && (int) $payload['order_id'] !== (int) $receipt->order_id,
                        422, '到货单必须保留原采购订单来源');
                    $payload['order_id'] = $receipt->order_id;
                }
            }
            if ($receipt) $payload = $receiptService->protectReplacementDraft($receipt, $payload);
            $receiptService->assertDraftAllocation($payload, $receipt);
            $sourceOrder = !empty($payload['order_id']) ? PurchaseOrder::query()->lockForUpdate()->findOrFail($payload['order_id']) : null;
            $scope = $scopes->resolveDocumentScope($payload['items'], $payload, $receipt, $sourceOrder);
            $date = $payload['receipt_date'] ?? $receipt?->receipt_date?->toDateString() ?? now()->toDateString();
            $replacement = $receipt?->settlement_mode === 'replacement_no_charge';
            $currencyFields = $replacement ? PurchaseCurrencyService::replacementFields($receipt->base_currency) : null;
            $lockedCurrency = $replacement ? $currencyFields['currency_snapshot'] : ($sourceOrder?->currency ?: $sourceOrder?->base_currency);
            abort_if($lockedCurrency && isset($payload['currency']) && strtoupper($payload['currency']) !== $lockedCurrency,
                422, '到货币种必须与来源单据一致。');
            $currencyFields ??= app(PurchaseCurrencyService::class)->receiptFields(
                $sourceOrder, $payload['currency'] ?? $receipt?->currency_snapshot, $date
            );
            $created = !$receipt;
            if (!$receipt) {
                $receipt = PurchaseReceipt::create([
                    'management_scope' => $scope,
                    'receipt_no' => !empty($payload['reservation_token']) ? $this->documents->reservedDocumentNo($payload, 'purchase_receipt', $payload['_operator_id'] ?? null) : ($payload['receipt_no'] ?? $this->documents->nextNo('PRC')),
                    'order_id' => $payload['order_id'] ?? null,
                    'supplier_id' => $payload['supplier_id'],
                    'receipt_date' => $date,
                    ...$currencyFields,
                    'tax_mode_snapshot' => $sourceOrder?->tax_mode ?: 'tax_included',
                    'receipt_status' => 'draft',
                    'confirm_status' => 'draft',
                    'stock_post_status' => 'pending',
                    'remark' => $payload['remark'] ?? null,
                    'data_source' => 'manual',
                ]);
                $action = 'create';
            } else {
                $receipt->update([
                    'management_scope' => $scope,
                    'order_id' => $receipt->settlement_mode === 'replacement_no_charge' ? $receipt->order_id : ($payload['order_id'] ?? null),
                    'supplier_id' => $receipt->settlement_mode === 'replacement_no_charge' ? $receipt->supplier_id : $payload['supplier_id'],
                    'receipt_date' => $date,
                    ...$currencyFields,
                    'tax_mode_snapshot' => $sourceOrder?->tax_mode ?: $receipt->tax_mode_snapshot ?: 'tax_included',
                    'remark' => $payload['remark'] ?? null,
                ]);
                PurchaseReceiptItem::where('receipt_id', $receipt->id)->delete();
                $action = 'update';
            }
            if ($created && !empty($payload['reservation_token'])) {
                app(DocumentNumberService::class)->consume(
                    $payload['reservation_token'],
                    'purchase_receipt',
                    $receipt->receipt_no,
                    $payload['_operator_id'] ?? null,
                    'purchase_receipt',
                    $receipt->id
                );
            }
            foreach ($payload['items'] as $line) {
                $item = $scopes->assertItemScope((int) $line['item_id'], $scope);
                $line['management_scope'] = $scope;
                $priorLine = $priorLines->get($line['id'] ?? 0);
                abort_if(!empty($line['id']) && (!$priorLine || (int) $priorLine->item_id !== (int) $item->id), 422, '到货明细不属于当前单据或物料已改变');
                $orderItem = !empty($line['order_item_id'])
                    ? PurchaseOrderItem::query()->lockForUpdate()->find($line['order_item_id'])
                    : null;
                $policySource = $priorLine ?: $orderItem;
                $materialPolicy = $policySource
                    ? $this->documents->materialPolicySnapshot(
                        $item,
                        $policySource->material_policy_snapshot,
                        $policySource->material_policy_id_snapshot,
                        $policySource->material_policy_version_snapshot,
                    )
                    : app(\App\Services\Erp\MaterialPolicySnapshotService::class)->fromItem($item);
                $stockManaged = $priorLine ? (bool) $priorLine->is_stock_item_snapshot
                    : (bool) data_get($materialPolicy, 'material_policy_snapshot.is_stock_managed');
                abort_if($stockManaged !== (bool) $item->is_stock_item, 422, '冻结库存政策与当前物料不一致，请核对物料档案和来源单据');
                $line['is_stock_item_snapshot'] = $stockManaged;
                // 未指定入库仓库时沿用采购单行的目标仓库。
                if ($stockManaged && empty($line['warehouse_id']) && $orderItem?->target_warehouse_id) $line['warehouse_id'] = (int) $orderItem->target_warehouse_id;
                if ($stockManaged && !empty($line['warehouse_id'])) app(\App\Services\Erp\WarehouseManagementScopeService::class)
                    ->assertWarehouseItem($item, (int) $line['warehouse_id'], 'warehouse_id', $scope);
                $qty = (float) $line['receipt_qty'];
                // 修改到货单时未传单价：沿用原到货行单价，新行取采购单行单价，不能清零。
                $price = $line['unit_price'] ?? $priorLine?->unit_price ?? $orderItem?->unit_price ?? '0';
                $finance = app(\App\Services\Erp\PurchaseFinancialFactService::class);
                if ($orderItem && $receipt->settlement_mode !== 'replacement_no_charge') {
                    $amountFacts = $finance->orderReceiptFacts($receipt, $orderItem, $line['receipt_qty']);
                } elseif ($receipt->settlement_mode === 'replacement_no_charge') {
                    $amountFacts = ['unit_price' => $priorLine->unit_price, 'receipt_cost' => $priorLine->receipt_cost,
                        'amount_excl_tax' => $priorLine->receipt_cost, 'tax_amount_snapshot' => '0.0000', 'amount_incl_tax' => $priorLine->receipt_cost];
                } else {
                    $keepAmount = $priorLine && !isset($line['unit_price']) && (float) $priorLine->receipt_qty === $qty;
                    $commercial = $finance->commercialLine($line['receipt_qty'], $line['receipt_cost'] ?? ($keepAmount ? $priorLine->receipt_cost : null),
                        $line['unit_price'] ?? (isset($line['receipt_cost']) ? '0' : $price));
                    $amountFacts = ['unit_price' => $commercial['unit_price'], 'receipt_cost' => $commercial['amount'],
                        ...$finance->amountFacts($commercial['amount'], $line['tax_rate'] ?? 13, 'tax_included', 2)];
                }
                $batchNo = $stockManaged ? trim((string) ($line['batch_no'] ?? '')) : null;
                if ($stockManaged && $batchNo === '') {
                    $batchNo = app(DocumentNumberService::class)->next('inventory_batch', 'BAT');
                }
                $conversion = app(\App\Services\Erp\PurchaseConversionApplicationService::class)->receiptLineSnapshot(
                    $line,
                    $receipt->settlement_mode === 'replacement_no_charge',
                );
                $receiptItem = PurchaseReceiptItem::create([
                    'receipt_id' => $receipt->id,
                    'currency_snapshot' => $receipt->currency_snapshot,
                    'order_item_id' => $line['order_item_id'] ?? null,
                    'item_id' => $line['item_id'],
                    'management_scope_snapshot' => $scope,
                    'is_stock_item_snapshot' => $stockManaged,
                    'warehouse_id' => $stockManaged ? ($line['warehouse_id'] ?? null) : null,
                    'location_id' => $stockManaged ? ($line['location_id'] ?? null) : null,
                    'receipt_qty' => $qty,
                    'qualified_qty' => $line['qualified_qty'] ?? $qty,
                    'unqualified_qty' => $line['unqualified_qty'] ?? 0,
                    'unit_price' => $amountFacts['unit_price'],
                    'tax_rate' => $orderItem && $receipt->settlement_mode !== 'replacement_no_charge'
                        ? $orderItem->tax_rate : ($line['tax_rate'] ?? 13),
                    ...$amountFacts,
                    ...$conversion,
                    'batch_no' => $batchNo,
                    // 管材按根入库：这一行每根的实际长度（不填按物料标准长度），过账时记到材料批次上。
                    'stock_length_mm' => $stockManaged && $item->cuttingMode() === 'length' && isset($line['stock_length_mm']) && $line['stock_length_mm'] !== ''
                        ? round((float) $line['stock_length_mm'], 2) : null,
                    'expected_arrival_date' => $line['expected_arrival_date'] ?? null,
                    // 只做了逐台结构化录入时同步出编号文本，确认/过账按同一份编号校验。
                    'serial_text' => $stockManaged ? (trim((string) ($line['serial_text'] ?? '')) !== '' ? $line['serial_text']
                        : (collect($line['serial_entries'] ?? [])->pluck('serial_no')->map(fn ($no) => trim((string) $no))->filter()->implode("\n") ?: null)) : null,
                    'serial_entries' => $stockManaged ? ($line['serial_entries'] ?? null) : null,
                    'serial_number_source' => $stockManaged ? ($line['serial_number_source'] ?? null) : null,
                    'inventory_posting_status' => $stockManaged ? 'pending' : 'not_required',
                    'remark' => $line['remark'] ?? null,
                    'data_source' => $line['data_source'] ?? 'manual',
                    ...$materialPolicy,
                ]);
                app(PurchaseReceiptAllocationService::class)->replace(
                    $receiptItem,
                    $stockManaged ? ($line['allocations'] ?? []) : [],
                );
            }
            // 编辑已有到货单时按单据 ID 直接上传，只有新建才需要认领本人的临时附件。
            if ($created) {
                app(PurchaseAttachmentApplicationService::class)->bindDraft(
                    'receipt', $receipt->id, $payload['attachment_draft_token'] ?? null, $payload['_operator_id'] ?? null,
                );
            }
            $this->refreshReceiptTotal($receipt->id, $sourceOrder && !$replacement);
            $this->documents->log('purchase_receipt', $receipt->id, $action, $action === 'create' ? '新增到货单' : '编辑到货单');
            return $receipt->fresh(['items.item.unit.standardUnit', 'items.purchaseUnit.standardUnit', 'items.baseUnit.standardUnit',
                'items.orderItem', 'items.receipt:id,settlement_mode', 'items.warehouse', 'items.location', 'items.allocations.warehouse', 'items.allocations.location', 'items.allocations.physicalEntries', 'order', 'supplier', 'attachments']);

        });
    }

    private function refreshReceiptTotal(int $receiptId, bool $fromOrder): void
    {
        $totals = PurchaseReceiptItem::where('receipt_id', $receiptId)
            ->selectRaw('COALESCE(SUM(receipt_qty),0) qty, COALESCE(SUM(qualified_qty),0) q, COALESCE(SUM(unqualified_qty),0) uq, COALESCE(SUM(COALESCE(amount_incl_tax, receipt_cost)),0) amount, COALESCE(SUM(tax_amount_snapshot),0) tax_amount')
            ->selectRaw('COALESCE(SUM(freight_allocated_amount),0) freight')->first();
        PurchaseReceipt::whereKey($receiptId)->update([
            'total_receipt_qty' => $totals->qty,
            'total_qualified_qty' => $totals->q,
            'total_unqualified_qty' => $totals->uq,
            'total_amount' => $totals->amount,
            'tax_amount' => $totals->tax_amount,
            ...($fromOrder ? ['freight_amount_snapshot' => $totals->freight] : []),
        ]);
        app(\App\Services\Erp\PurchaseReceiptSettlementService::class)->refresh($receiptId);
    }
}
