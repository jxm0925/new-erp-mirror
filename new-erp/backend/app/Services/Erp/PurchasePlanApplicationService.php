<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchasePlan;
use App\Models\Erp\PurchasePlanItem;
use App\Models\Erp\PurchasePlanSupplierSplit;
use App\Models\Erp\Supplier;
use Illuminate\Support\Facades\DB;

final class PurchasePlanApplicationService
{
    public function __construct(
        private readonly PurchaseDocumentApplicationService $documents,
        private readonly PurchasePlanSourceAllocationService $allocations,
    ) {}

    public function create(array $payload, DocumentNumberService $numbers, ?int $operatorId, ?string $operator, object $actor): PurchasePlan
    {
        return DB::transaction(function () use ($payload, $numbers, $operatorId, $operator, $actor) {
            $plan = PurchasePlan::create([
                'created_by' => $operator,
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload),
                'plan_no' => !empty($payload['reservation_token']) ? $this->documents->reservedDocumentNo($payload, 'purchase_plan', $operatorId) : ($payload['plan_no'] ?? $this->documents->nextNo('PPL')),
                'plan_date' => $payload['plan_date'] ?? now()->toDateString(),
                'plan_status' => 'draft',
                'audit_status' => 'pending',
                'remark' => $payload['remark'] ?? null,
                'data_source' => $payload['data_source'] ?? 'manual',
            ]);
            $this->saveItems($plan, $payload['items'], actor: $actor);
            if (!empty($payload['reservation_token'])) {
                $numbers->consume($payload['reservation_token'], 'purchase_plan', $plan->plan_no, $operatorId, 'purchase_plan', $plan->id);
            }
            $this->documents->log('purchase_plan', $plan->id, 'create', '新增采购计划');
            return $plan->fresh(['items.item.unit', 'items.splits.supplier']);
        }, 5);
    }

    public function update(int $id, array $payload, object $actor): PurchasePlan
    {
        return DB::transaction(function () use ($id, $payload, $actor) {
            // 与提交/删除共用计划行锁，等待后重新读取，不能凭事务外的草稿快照改明细。
            $plan = PurchasePlan::query()->lockForUpdate()->findOrFail($id);
            abort_if($plan->plan_status !== 'draft', 422, '只有草稿采购计划可以编辑');
            $plan->update([
                'management_scope' => app(PurchaseManagementScopeService::class)->resolveDocumentScope($payload['items'], $payload, $plan),
                'plan_date' => $payload['plan_date'] ?? $plan->plan_date,
                'remark' => $payload['remark'] ?? null,
            ]);
            $priorItems = $plan->items()->with(['splits' => fn ($query) => $query->lockForUpdate()])->lockForUpdate()->get()->keyBy('id');
            $this->saveItems($plan, $payload['items'], $priorItems, $actor);
            $this->documents->log('purchase_plan', $plan->id, 'update', '编辑采购计划及供应商拆分');
            return $plan->fresh(['items.item.unit', 'items.splits.supplier']);
        }, 5);
    }

    private function saveItems(PurchasePlan $plan, array $items, $priorItems = null, ?object $actor = null): void
    {
        $requests = $this->allocations->lockRequests($priorItems ?? [], $items);
        // 在替换明细之前核对保留的来源，生产缺口计算需要看到完整的原计划。
        foreach (collect($items)->pluck('request_id')->filter()->unique() as $requestId) {
            $sourceRequest = $requests->get((int) $requestId);
            abort_unless($sourceRequest, 422, '来源采购需求已删除，不能用于采购计划');
            app(PurchaseRequestSalesAllocationService::class)->assertCanAdvance($sourceRequest, $actor);
            app(PurchaseRequestProductionSourceService::class)->assertCanAdvance($sourceRequest, $actor);
            abort_if(app(PurchaseManagementScopeService::class)->assertDocumentScope($sourceRequest) !== $plan->management_scope,
                422, '采购计划管理范围必须与来源采购需求一致');
        }
        if ($priorItems !== null) {
            PurchasePlanSupplierSplit::where('plan_id', $plan->id)->delete();
            PurchasePlanItem::where('plan_id', $plan->id)->delete();
        }
        $saved = [];
        foreach ($items as $line) {
            $item = app(PurchaseManagementScopeService::class)->assertItemScope((int) $line['item_id'], $plan->management_scope)->load('unit.standardUnit');
            $line['management_scope'] = $plan->management_scope;
            if (!empty($line['warehouse_id'])) app(\App\Services\Erp\WarehouseManagementScopeService::class)
                ->assertWarehouseItem($item, (int) $line['warehouse_id'], 'warehouse_id', $plan->management_scope);
            $prior = $priorItems?->get($line['id'] ?? 0);
            abort_if(!empty($line['id']) && !$prior, 422, '采购计划明细不属于当前计划');
            abort_if($prior?->request_item_id && (int) $prior->request_item_id !== (int) ($line['request_item_id'] ?? 0), 422, '需求生成的计划须保留原需求来源');
            $source = null;
            if (!empty($line['request_item_id'])) {
                $source = $requests->get((int) ($line['request_id'] ?? 0))?->items->firstWhere('id', $line['request_item_id']);
                abort_if(!$source || (int) $source->item_id !== (int) $item->id, 422, '采购需求来源与物料不一致');
            }
            $planning = app(\App\Services\Erp\PurchasePlanningConversionService::class);
            $prepared = $planning->preparePlanLine($line, $prior?->purchase_conversion_snapshot ?? $source?->purchase_conversion_snapshot,
                $source ? $this->allocations->availableBase($source, $prior) : null, $prior?->splits);
            $snapshot = $prepared['snapshot'];
            $requiredQty = (float) $snapshot['required_base_qty'];
            $splits = $prepared['splits'];
            $allocatedQty = $prepared['allocated'];
            $planItem = PurchasePlanItem::create([
                'plan_id' => $plan->id,
                'request_id' => $line['request_id'] ?? null,
                'request_item_id' => $line['request_item_id'] ?? null,
                'item_id' => $line['item_id'],
                'spec_model' => $line['spec_model'] ?? $source?->spec_model ?? $item->spec ?? $item->model ?? null,
                'unit_id' => $snapshot['base_unit_id'],
                'purchase_conversion_snapshot' => $snapshot,
                'plan_qty' => $requiredQty,
                'unit_price' => $snapshot['base_unit_price'],
                'required_qty' => $requiredQty,
                'allocated_qty' => $allocatedQty,
                'remaining_qty' => max(0, $requiredQty - $allocatedQty),
                'warehouse_id' => $line['warehouse_id'] ?? null,
                'expected_date' => $line['expected_date'] ?? null,
                'expected_arrival_date' => $line['expected_date'] ?? null,
                'status' => $allocatedQty <= 0 ? 'unallocated' : ($allocatedQty < $requiredQty ? 'partial_allocated' : 'allocated'),
                'remark' => $line['remark'] ?? null,
                'data_source' => 'manual',
                ...$this->documents->materialPolicySnapshotForPlanLine($item, $line),
            ]);
            $saved[] = $planItem;
            foreach ($splits as $split) {
                $supplier = Supplier::find($split['supplier_id']);
                $this->documents->assertSupplierValid((int) $split['supplier_id']);
                $this->documents->assertRecommendationOverride($split, (int) $split['supplier_id']);
                abort_if(!$supplier || $this->documents->isBadSupplierName($supplier), 422, '供应商无效或名称异常，不能保存供应商拆分');
                $qty = (float) $split['purchase_qty'];
                $splitSnapshot = $split['purchase_conversion_snapshot'];
                $price = $splitSnapshot['base_unit_price'];
                PurchasePlanSupplierSplit::create([
                    'plan_id' => $plan->id,
                    'plan_item_id' => $planItem->id,
                    'request_id' => $planItem->request_id,
                    'request_item_id' => $planItem->request_item_id,
                    'item_id' => $line['item_id'],
                    'supplier_id' => $split['supplier_id'],
                    'purchase_qty' => $qty,
                    'purchase_conversion_snapshot' => $splitSnapshot,
                    'unit_price' => $price,
                    'tax_rate' => $split['tax_rate'] ?? 0,
                    'delivery_days' => $split['delivery_days'] ?? 0,
                    'moq_qty' => $split['moq_qty'] ?? 0,
                    'expected_date' => $split['expected_date'] ?? ($line['expected_date'] ?? null),
                    'amount' => $splitSnapshot['amount'],
                    'status' => 'draft',
                    'split_status' => 'not_ordered',
                    'recommended_supplier_id_snapshot' => $split['recommended_supplier_id_snapshot'] ?? null,
                    'recommended_price_snapshot' => $split['recommended_price_snapshot'] ?? null,
                    'recommendation_basis_snapshot' => $split['recommendation_basis_snapshot'] ?? null,
                    'recommendation_time' => $split['recommendation_time'] ?? null,
                    'actual_supplier_id' => $split['supplier_id'],
                    'supplier_override_reason' => $split['supplier_override_reason'] ?? null,
                    'supplier_override_remark' => $split['supplier_override_remark'] ?? null,
                    'supplier_override_by' => !empty($split['supplier_override_reason'])
                        ? app(AuthContextService::class)->currentUser(request())?->legacy_id
                        : null,
                    'supplier_override_at' => !empty($split['supplier_override_reason']) ? now() : null,
                    'remark' => $split['remark'] ?? null,
                    'data_source' => 'manual',
                ]);
            }
        }
        $this->allocations->reconcile($requests, $priorItems ?? [], $saved);
        $this->refreshPlanTotal($plan->id);
    }

    public function refreshPlanTotal(int $planId): void
    {
        $totals = PurchasePlanItem::where('plan_id', $planId)
            ->selectRaw('COALESCE(SUM(required_qty),0) qty')->first();
        $amount = PurchasePlanSupplierSplit::where('plan_id', $planId)->sum('amount');
        PurchasePlan::whereKey($planId)->update(['total_qty' => $totals->qty, 'total_amount' => $amount]);
    }
}
