<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseOrderItem;
use App\Models\Erp\PurchasePlan;
use Illuminate\Support\Facades\DB;

final class PurchaseOrderDraftApplicationService
{
    public function __construct(private readonly PurchaseDocumentApplicationService $documents) {}

    public function create(array $payload, DocumentNumberService $numbers, ?int $operatorId): PurchaseOrder
    {
        return DB::transaction(function () use ($payload, $numbers, $operatorId) {
            $order = PurchaseOrder::create([
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload),
                'purchase_order_no' => !empty($payload['reservation_token']) ? $this->documents->reservedDocumentNo($payload, 'purchase_order', $operatorId) : ($payload['purchase_order_no'] ?? $this->documents->nextNo('POD')),
                'supplier_id' => $payload['supplier_id'],
                'order_date' => $payload['order_date'] ?? now()->toDateString(),
                'expected_arrival_date' => $payload['expected_arrival_date'] ?? null,
                'currency' => $payload['currency'] ?? 'CNY',
                'tax_mode' => $payload['tax_mode'] ?? 'tax_included',
                'settlement_method' => $payload['settlement_method'] ?? null,
                'delivery_method' => $payload['delivery_method'] ?? null,
                'freight_amount' => $payload['freight_amount'] ?? 0,
                'discount_amount' => $payload['discount_amount'] ?? 0,
                'purchase_status' => 'draft',
                'audit_status' => 'pending',
                'receipt_status' => 'not_received',
                'remark' => $payload['remark'] ?? null,
                'data_source' => $payload['data_source'] ?? 'manual',
            ]);
            $this->saveItems($order, $payload['items']);
            app(PurchaseAttachmentApplicationService::class)->bindDraft('order', $order->id, $payload['attachment_draft_token'] ?? null);
            if (!empty($payload['reservation_token'])) {
                $numbers->consume($payload['reservation_token'], 'purchase_order', $order->purchase_order_no, $operatorId, 'purchase_order', $order->id);
            }
            $this->documents->log('purchase_order', $order->id, 'create', '手工新增采购订单');
            return $order->fresh(['items.item.unit', 'supplier']);
        });
    }

    public function update(PurchaseOrder $order, array $payload): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $payload) {
            $order = PurchaseOrder::lockForUpdate()->findOrFail($order->id);
            abort_if($order->purchase_status !== 'draft', 422, '只有草稿采购订单可以编辑');
            $priorItems = $order->items()->lockForUpdate()->get()->keyBy('id');
            app(\App\Services\Erp\PurchasePlanningConversionService::class)->assertOrderEdit($order, $payload, $priorItems);
            $order->update([
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload, $order,
                    $order->plan_id ? PurchasePlan::query()->lockForUpdate()->findOrFail($order->plan_id) : null),
                'supplier_id' => $payload['supplier_id'],
                'order_date' => $payload['order_date'] ?? $order->order_date,
                'expected_arrival_date' => $payload['expected_arrival_date'] ?? null,
                'currency' => $payload['currency'] ?? 'CNY',
                'tax_mode' => $payload['tax_mode'] ?? 'tax_included',
                'settlement_method' => $payload['settlement_method'] ?? null,
                'delivery_method' => $payload['delivery_method'] ?? null,
                'freight_amount' => $payload['freight_amount'] ?? 0,
                'discount_amount' => $payload['discount_amount'] ?? 0,
                'remark' => $payload['remark'] ?? null,
            ]);
            $retainedIds = array_filter(array_column($payload['items'], 'id'));
            PurchaseOrderItem::where('order_id', $order->id)->whereNotIn('id', $retainedIds)->delete();
            $this->saveItems($order, $payload['items'], $priorItems);
            app(PurchaseAttachmentApplicationService::class)->bindDraft('order', $order->id, $payload['attachment_draft_token'] ?? null);
            $this->documents->log('purchase_order', $order->id, 'update', '编辑采购订单');
            return $order->fresh(['items.item.unit', 'supplier']);
        });
    }

    private function saveItems(PurchaseOrder $order, array $items, $priorItems = null): void
    {
        $finance = app(\App\Services\Erp\PurchaseFinancialFactService::class);
        foreach ($items as $line) {
            $this->documents->assertRecommendationOverride($line, (int) $order->supplier_id);
            $item = app(PurchaseManagementScopeService::class)->assertItemScope((int) $line['item_id'], $order->management_scope)->load('activeMaterialPolicy');
            $line['management_scope'] = $order->management_scope;
            if (!empty($line['target_warehouse_id'])) app(\App\Services\Erp\WarehouseManagementScopeService::class)
                ->assertWarehouseItem($item, (int) $line['target_warehouse_id'], 'target_warehouse_id', $order->management_scope);
            $qty = (float) $line['order_qty'];
            $prior = $priorItems?->get($line['id'] ?? 0);
            $sameSource = $prior && (int) $prior->item_id === (int) $line['item_id']
                && (int) ($line['purchase_unit_id'] ?? $prior->purchase_unit_id) === (int) $prior->purchase_unit_id;
            $keepAmount = $sameSource && !isset($line['unit_price']) && $qty === (float) $prior->order_qty;
            $commercial = $finance->commercialLine($line['order_qty'], $line['amount'] ?? ($keepAmount ? $prior->amount : null),
                $line['unit_price'] ?? ($sameSource && !isset($line['amount']) ? $prior->unit_price : '0'));
            $price = $commercial['unit_price'];
            $line['unit_price'] = $price;
            $line['amount'] = $commercial['amount'];
            $taxRate = (float) ($line['tax_rate'] ?? 0);
            $conversion = app(\App\Services\Erp\PurchaseConversionApplicationService::class)->orderLineSnapshot($line, $priorItems?->get($line['id'] ?? 0));
            $finance->assertUnitPrice($conversion['base_unit_price']);
            PurchaseOrderItem::updateOrCreate(['id' => $priorItems?->get($line['id'] ?? 0)?->id], [
                'order_id' => $order->id,
                'plan_id' => $order->plan_id,
                'item_id' => $line['item_id'],
                'spec_model' => $line['spec_model'] ?? $priorItems?->get($line['id'] ?? 0)?->spec_model ?? $item->spec ?? $item->model ?? null,
                'order_qty' => $qty,
                'remaining_qty' => $qty,
                'unit_price' => $price,
                ...$conversion,
                'tax_rate' => $taxRate,
                'amount' => $commercial['amount'],
                'expected_arrival_date' => $line['expected_arrival_date'] ?? null,
                'target_warehouse_id' => $line['target_warehouse_id'] ?? null,
                'recommended_supplier_id_snapshot' => $line['recommended_supplier_id_snapshot'] ?? null,
                'recommended_price_snapshot' => $line['recommended_price_snapshot'] ?? null,
                'recommendation_basis_snapshot' => $line['recommendation_basis_snapshot'] ?? null,
                'recommendation_time' => $line['recommendation_time'] ?? null,
                'actual_supplier_id' => $order->supplier_id,
                'supplier_override_reason' => $line['supplier_override_reason'] ?? null,
                'supplier_override_remark' => $line['supplier_override_remark'] ?? null,
                'supplier_override_by' => !empty($line['supplier_override_reason'])
                    ? app(AuthContextService::class)->currentUser(request())?->legacy_id
                    : null,
                'supplier_override_at' => !empty($line['supplier_override_reason']) ? now() : null,
                'remark' => $line['remark'] ?? null,
                'data_source' => 'manual',
                ...($priorItems?->get($line['id'] ?? 0)?->item_id === $item->id
                    ? $priorItems->get($line['id'])->only(['material_policy_id_snapshot', 'material_policy_version_snapshot', 'material_policy_snapshot'])
                    : $this->documents->materialPolicySnapshotForOrderLine($item, $line)),
            ]);
        }
        $finance->refreshOrder($order);
    }
}
