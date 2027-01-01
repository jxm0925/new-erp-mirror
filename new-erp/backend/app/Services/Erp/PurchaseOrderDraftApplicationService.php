<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseOrderItem;
use App\Models\Erp\PurchasePlan;
use Illuminate\Support\Facades\DB;

final class PurchaseOrderDraftApplicationService
{
    public function __construct(private readonly PurchaseDocumentApplicationService $documents) {}

    public static function version(PurchaseOrder $order): string
    {
        // 同一秒内也可能只改明细单价。只取读到的数据库原值，排除列表附加的可到货量、审批信息和访问器。
        $header = $order->getRawOriginal();
        ksort($header);
        $lines = [];
        foreach ($order->items as $item) {
            $line = $item->getRawOriginal();
            ksort($line);
            $lines[$item->id] = $line;
        }
        ksort($lines);
        return hash('sha256', json_encode([$header, $lines], JSON_THROW_ON_ERROR));
    }

    /** 编辑与提交都在调用方事务内按单头、行号顺序加锁，比较后才允许改写或冻结。 */
    public function lockForVersion(int $id, string $expectedVersion, ?array $submittedItems = null): PurchaseOrder
    {
        $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($id);
        $order->setRelation('items', $order->items()->orderBy('id')->lockForUpdate()->get());
        if (hash_equals(self::version($order), $expectedVersion)) return $order;

        $difference = "最新订单共 {$order->items->count()} 行，合计 {$order->currency} {$order->total_amount}";
        if ($order->purchase_status !== 'draft') {
            $difference = '最新订单已不在草稿状态';
        } elseif ($submittedItems !== null) {
            $submitted = collect($submittedItems)->keyBy('id');
            foreach ($order->items as $item) {
                $line = $submitted->get($item->id);
                if (!$line) {
                    $difference .= "，当前页面缺少明细 #{$item->id}";
                    break;
                }
                if (isset($line['unit_price']) && bccomp((string) $line['unit_price'], (string) $item->purchase_unit_price, 8) !== 0) {
                    $difference .= "，明细 #{$item->id} 最新单价为 {$item->purchase_unit_price}";
                    break;
                }
            }
        }
        abort(409, "采购订单已变更，{$difference}。请核对最新单据后再操作。");
    }

    public function create(array $payload, DocumentNumberService $numbers, ?int $operatorId): PurchaseOrder
    {
        return DB::transaction(function () use ($payload, $numbers, $operatorId) {
            $order = PurchaseOrder::create([
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload),
                'purchase_order_no' => !empty($payload['reservation_token']) ? $this->documents->reservedDocumentNo($payload, 'purchase_order', $operatorId) : ($payload['purchase_order_no'] ?? $this->documents->nextNo('POD')),
                'supplier_id' => $payload['supplier_id'],
                'order_date' => $payload['order_date'] ?? now()->toDateString(),
                'expected_arrival_date' => $payload['expected_arrival_date'] ?? null,
                'currency' => strtoupper($payload['currency'] ?? app(FinanceExchangeRateService::class)->baseCurrency()->currency_code),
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
            $savedIds = $this->saveItems($order, $payload['items']);
            app(PurchaseAttachmentApplicationService::class)->bindDraft('order', $order->id, $payload['attachment_draft_token'] ?? null, $operatorId);
            if (!empty($payload['reservation_token'])) {
                $numbers->consume($payload['reservation_token'], 'purchase_order', $order->purchase_order_no, $operatorId, 'purchase_order', $order->id);
            }
            $this->documents->log('purchase_order', $order->id, 'create', '手工新增采购订单');
            return $order->fresh(['items.item.unit', 'supplier'])->setAttribute('saved_item_ids', $savedIds);
        });
    }

    public function update(int $id, array $payload, int $operatorId): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $payload, $operatorId) {
            $order = $this->lockForVersion($id, $payload['expected_version'], $payload['items']);
            abort_if($order->purchase_status !== 'draft', 422, '只有草稿采购订单可以编辑');
            $priorItems = $order->items->keyBy('id');
            app(\App\Services\Erp\PurchasePlanningConversionService::class)->assertOrderEdit($order, $payload, $priorItems);
            $order->update([
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload, $order,
                    $order->plan_id ? PurchasePlan::query()->lockForUpdate()->findOrFail($order->plan_id) : null),
                'supplier_id' => $payload['supplier_id'],
                'order_date' => $payload['order_date'] ?? $order->order_date,
                'expected_arrival_date' => $payload['expected_arrival_date'] ?? null,
                'currency' => strtoupper($payload['currency'] ?? $order->currency),
                'tax_mode' => $payload['tax_mode'] ?? 'tax_included',
                'settlement_method' => $payload['settlement_method'] ?? null,
                'delivery_method' => $payload['delivery_method'] ?? null,
                'freight_amount' => $payload['freight_amount'] ?? 0,
                'discount_amount' => $payload['discount_amount'] ?? 0,
                'remark' => $payload['remark'] ?? null,
            ]);
            $retainedIds = array_filter(array_column($payload['items'], 'id'));
            PurchaseOrderItem::where('order_id', $order->id)->whereNotIn('id', $retainedIds)->delete();
            $savedIds = $this->saveItems($order, $payload['items'], $priorItems);
            app(PurchaseAttachmentApplicationService::class)->bindDraft('order', $order->id, $payload['attachment_draft_token'] ?? null, $operatorId);
            $this->documents->log('purchase_order', $order->id, 'update', '编辑采购订单');
            return $order->fresh(['items.item.unit', 'supplier'])->setAttribute('saved_item_ids', $savedIds);
        });
    }

    private function saveItems(PurchaseOrder $order, array $items, $priorItems = null): array
    {
        $finance = app(\App\Services\Erp\PurchaseFinancialFactService::class);
        $savedIds = [];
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
            $saved = PurchaseOrderItem::updateOrCreate(['id' => $prior?->id], [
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
            $savedIds[] = $saved->id;
        }
        $finance->refreshOrder($order);
        return $savedIds;
    }
}
