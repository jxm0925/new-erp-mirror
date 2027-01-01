<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchaseLog;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchasePlan;
use App\Models\Erp\PurchasePlanItem;
use App\Models\Erp\PurchasePlanSupplierSplit;
use App\Models\Erp\PurchaseRequest;
use App\Services\Erp\ApprovalIntegrations\PurchaseOrderApprovalIntegration;
use App\Services\Erp\ApprovalIntegrations\PurchasePlanApprovalIntegration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseWorkflowApplicationService
{
    public function __construct(
        private readonly PurchaseFinancialFactService $finance,
        private readonly PurchaseOrderApprovalIntegration $approvalIntegration,
        private readonly PurchasePlanApprovalIntegration $planApprovalIntegration,
    )
    {
    }

    public function submitPlan(int $id, ?string $operator, ?object $actor = null): PurchasePlan
    {
        return DB::transaction(function () use ($id, $operator, $actor): PurchasePlan {
            // 状态、明细验证和submit日志与删除互斥提交，避免删除后追加孤立提交日志。
            $plan = PurchasePlan::query()->with('items.splits.supplier')->lockForUpdate()->findOrFail($id);
            abort_if($plan->plan_status !== 'draft', 422, '只有草稿采购计划可以提交');
            abort_if($plan->items->isEmpty(), 422, '采购计划至少需要一行明细');
            app(PurchaseManagementScopeService::class)->assertDocumentScope($plan);
            app(PurchaseRequestSalesAllocationService::class)->assertDocumentSources($plan->items, $actor);
            abort_if($plan->items->contains(fn ($i) => (float) $i->remaining_qty > 0), 422, '采购计划存在未分配数量，不能提交审核');
            abort_if($plan->items->contains(fn ($i) => $i->splits->isEmpty()), 422, '采购计划必须完成供应商拆分');
            abort_if(
                PurchasePlanSupplierSplit::where('plan_id', $id)->where('amount', '<=', 0)->exists(),
                422,
                '采购计划存在未确认成交金额的供应商拆分，请补全成交金额后再提交审核。'
            );
            $conversionService = app(PurchasePlanningConversionService::class);
            foreach ($plan->items as $item) {
                foreach ($item->splits as $split) $conversionService->orderSnapshot($split);
                if (($item->purchase_conversion_snapshot['input_mode'] ?? null) === 'purchase_quantity') {
                    $actualBase = $item->splits->sum(fn ($split) => (float) $split->purchase_conversion_snapshot['planned_base_qty']);
                    abort_if(abs($actualBase - (float) $item->purchase_conversion_snapshot['planned_base_qty']) > 0.00000001, 422, '供应商采购数量尚未分配完整');
                }
            }
            $plan->update(['plan_status' => 'submitted', 'audit_status' => 'pending']);
            $this->log('purchase_plan', $id, 'submit', '提交采购计划', $operator);
            if (!$actor) return $plan->fresh(['items.item', 'items.splits.supplier']);
            $task = $this->planApprovalIntegration->submitted($plan, $actor);
            if (!$task) return $this->confirmPlan($plan, $operator, '采购计划无需审核，直接通过');
            $plan = $plan->fresh(['items.item', 'items.splits.supplier']);
            $plan->setAttribute('approval_task', $task);
            return $plan;
        }, 5);
    }

    public function approvePlan(int $id, ?string $operator, ?int $approvalTaskId = null): PurchasePlan
    {
        return DB::transaction(function () use ($id, $operator, $approvalTaskId): PurchasePlan {
            $plan = PurchasePlan::query()->lockForUpdate()->findOrFail($id);
            if ($plan->plan_status !== 'submitted' || $plan->audit_status !== 'pending') {
                throw ValidationException::withMessages(['plan_status' => '只有已提交且待审核的采购计划可以审核通过。']);
            }
            app(PurchaseManagementScopeService::class)->assertDocumentScope($plan);
            $this->assertPlanApprovalOwner($id, $approvalTaskId);
            return $this->confirmPlan($plan, $operator, '采购计划审核通过');
        }, 5);
    }

    public function rejectPlan(int $id, string $reason, ?string $operator, ?int $approvalTaskId = null): PurchasePlan
    {
        return DB::transaction(function () use ($id, $reason, $operator, $approvalTaskId): PurchasePlan {
            $plan = PurchasePlan::query()->lockForUpdate()->findOrFail($id);
            if ($plan->plan_status !== 'submitted' || $plan->audit_status !== 'pending') {
                throw ValidationException::withMessages(['plan_status' => '只有待审核的采购计划可以驳回。']);
            }
            $this->assertPlanApprovalOwner($id, $approvalTaskId);
            $plan->update([
                'plan_status' => 'draft',
                'audit_status' => 'rejected',
                'approved_by' => null,
                'approved_at' => null,
            ]);
            $this->log('purchase_plan', $plan->id, 'reject', '采购计划已驳回。原因：'.$reason, $operator);

            return $plan->fresh(['items.item', 'items.splits.supplier']);
        }, 5);
    }

    private function confirmPlan(PurchasePlan $plan, ?string $operator, string $content): PurchasePlan
    {
        $plan->update(['plan_status' => 'approved', 'audit_status' => 'approved', 'approved_by' => $operator, 'approved_at' => now()]);
        $this->log('purchase_plan', $plan->id, 'approve', $content, $operator);
        return $plan->fresh(['items.item', 'items.splits.supplier']);
    }

    private function assertPlanApprovalOwner(int $id, ?int $approvalTaskId): void
    {
        // 与提交共用计划锁；只有对应审核任务的完成动作可改变审核中的计划。
        $pending = ApprovalTask::query()->where('business_type', 'PURCHASE_PLAN')->where('business_id', $id)
            ->where('task_status', 'PENDING')->when($approvalTaskId, fn ($query) => $query->where('id', '<>', $approvalTaskId))->exists();
        if ($pending) throw ValidationException::withMessages(['approval_task' => '该采购计划已进入审核中心，请在审核工作台处理。']);
    }

    public function confirmRequest(int $id, ?string $operator, ?object $actor = null): PurchaseRequest
    {
        return $this->requestTransition($id, ['draft'], 'confirmed', 'confirm', '采购需求已确认，可进入采购计划', $operator, $actor);
    }

    public function cancelRequest(int $id, ?string $operator): PurchaseRequest
    {
        return $this->requestTransition($id, ['draft'], 'cancelled', 'cancel', '采购需求已取消', $operator);
    }

    public function closeRequest(int $id, ?string $operator): PurchaseRequest
    {
        return $this->requestTransition($id, ['confirmed', 'partially_planned'], 'closed', 'close', '采购需求已关闭', $operator);
    }

    public function submitOrder(int $id, ?string $operator, object $initiator, string $expectedVersion): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $operator, $initiator, $expectedVersion): PurchaseOrder {
            $order = app(PurchaseOrderDraftApplicationService::class)->lockForVersion($id, $expectedVersion);
            if ($order->purchase_status !== 'draft') {
                throw ValidationException::withMessages(['purchase_status' => '只有草稿采购订单可以提交。']);
            }
            if ($order->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => '采购订单没有明细，不能提交。']);
            }
            if ($order->items->contains(fn ($item) => bccomp((string) $item->amount, '0', 4) <= 0)) {
                throw ValidationException::withMessages(['items' => '采购订单存在未确认成交金额的明细，请补全成交金额后再提交。']);
            }
            // 交期跟踪：提交订单前必须有预计到货日期；订单头未填时取明细中最早的日期。
            if (!$order->expected_arrival_date) {
                $lineDates = $order->items->pluck('expected_arrival_date')->filter();
                if ($lineDates->count() !== $order->items->count()) {
                    throw ValidationException::withMessages(['expected_arrival_date' => '提交订单前请填写预计到货日期，便于跟踪交期和逾期提醒。']);
                }
                $order->update(['expected_arrival_date' => $lineDates->map(fn ($date) => (string) \Illuminate\Support\Carbon::parse($date)->toDateString())->min()]);
            }

            app(PurchaseManagementScopeService::class)->assertDocumentScope($order);

            app(PurchaseRequestSalesAllocationService::class)->assertDocumentSources($order->items, $initiator);
            $this->finance->refreshOrder($order);

            $order = $this->updateOrder($order, ['purchase_status' => 'submitted', 'audit_status' => 'pending'], 'submit', '采购订单已提交', $operator);
            if ($initiator) {
                $task = $this->approvalIntegration->submitted($order, $initiator);
                if (!$task) return $this->confirmOrder($order, $operator, 'confirm', '采购订单无需审核，直接确认，商业金额与单位换算快照已冻结');
                $order->setAttribute('approval_task', $task);
            }
            return $order;
        }, 5);
    }

    public function approveOrder(int $id, ?string $operator): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $operator): PurchaseOrder {
            $order = PurchaseOrder::query()->with('items')->lockForUpdate()->findOrFail($id);
            if ($order->purchase_status !== 'submitted' || $order->audit_status !== 'pending') {
                throw ValidationException::withMessages(['purchase_status' => '只有已提交且待审核的采购订单可以审核。']);
            }
            app(PurchaseManagementScopeService::class)->assertDocumentScope($order);

            return $this->confirmOrder($order, $operator, 'approve', '采购订单审核通过，商业金额与单位换算快照已冻结');
        }, 5);
    }

    public function rejectOrder(int $id, ?string $operator): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $operator): PurchaseOrder {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($id);
            if ($order->purchase_status !== 'submitted' || $order->audit_status !== 'pending') {
                throw ValidationException::withMessages(['purchase_status' => '只有待审核采购订单可以驳回。']);
            }

            return $this->updateOrder($order, ['purchase_status' => 'draft', 'audit_status' => 'rejected'], 'reject', '采购订单已驳回，可修改后重新提交', $operator);
        }, 5);
    }

    public function cancelOrder(int $id, ?string $operator): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $operator): PurchaseOrder {
            $order = PurchaseOrder::query()->with(['receipts', 'items'])->lockForUpdate()->findOrFail($id);
            if ($order->purchase_status === 'submitted') {
                throw ValidationException::withMessages(['purchase_status' => '采购订单正在审核，请先在审核中心驳回后再取消。']);
            }
            if ($order->purchase_status !== 'draft') {
                throw ValidationException::withMessages(['purchase_status' => '只有草稿采购订单可以取消；已审核订单请关闭未履约数量。']);
            }
            if ($order->receipts->contains(fn ($receipt) => $receipt->confirm_status === 'confirmed')) {
                throw ValidationException::withMessages(['receipt_status' => '该订单已发生有效到货，不能取消。']);
            }

            $this->releasePlanAllocation($order);
            return $this->updateOrder($order, ['purchase_status' => 'cancelled', 'receipt_status' => 'cancelled'], 'cancel', '采购订单已取消', $operator);
        }, 5);
    }

    public function closeOrder(int $id, ?string $operator): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $operator): PurchaseOrder {
            $order = PurchaseOrder::query()->with(['items', 'receipts'])->lockForUpdate()->findOrFail($id);
            if (!in_array($order->purchase_status, ['processing', 'partially_received'], true)) {
                throw ValidationException::withMessages(['purchase_status' => '只有执行中或部分到货且仍有未履约数量的采购订单可以关闭。']);
            }
            if ($order->items->every(fn ($item) => (float) $item->remaining_qty <= 0)) {
                throw ValidationException::withMessages(['receipt_status' => '采购订单已经全部到货，不需要关闭未履约数量。']);
            }
            if ($order->receipts->contains(fn ($receipt) =>
                $receipt->confirm_status === 'draft' && $receipt->settlement_mode !== 'replacement_no_charge'
            )) {
                throw ValidationException::withMessages(['receipt_status' => '该订单仍有待确认到货单，请先确认或处理该草稿后再关闭。']);
            }

            return $this->updateOrder($order, ['purchase_status' => 'closed'], 'close', '采购订单剩余未履约数量已关闭', $operator);
        }, 5);
    }

    private function confirmOrder(PurchaseOrder $order, ?string $operator, string $action, string $message): PurchaseOrder
    {
        if ($order->receipt_status !== 'not_received') {
            throw ValidationException::withMessages(['receipt_status' => '该订单已经发生到货，不能重复确认。']);
        }

        $this->finance->refreshOrder($order, true);

        return $this->updateOrder($order, [
            'purchase_status' => 'processing',
            'audit_status' => 'approved',
            'finance_fact_status' => 'frozen',
        ], $action, $message, $operator);
    }

    private function releasePlanAllocation(PurchaseOrder $order): void
    {
        $planIds = [];
        foreach ($order->items as $item) {
            if (!$item->plan_split_id) continue;
            $split = PurchasePlanSupplierSplit::query()->lockForUpdate()->find($item->plan_split_id);
            if (!$split || (int) $split->order_id !== (int) $order->id) continue;

            // Plan split quantities are base-unit quantities. Clamp the
            // release for legacy malformed orders whose planned snapshot was
            // previously multiplied by the package factor twice.
            $releasedBaseQty = min((float) $split->ordered_qty, (float) $item->planned_base_qty);
            $split->update([
                'ordered_qty' => max(0, (float) $split->ordered_qty - $releasedBaseQty),
                'order_id' => null,
                'order_item_id' => null,
                'split_status' => 'not_ordered',
            ]);
            if ($item->plan_item_id) {
                $planItem = PurchasePlanItem::query()->lockForUpdate()->find($item->plan_item_id);
                if ($planItem) {
                    $planItem->update(['ordered_qty' => max(0, (float) $planItem->ordered_qty - $releasedBaseQty)]);
                }
            }
            $planIds[] = (int) $split->plan_id;
        }

        foreach (array_unique($planIds) as $planId) {
            $orderedCount = PurchasePlanSupplierSplit::where('plan_id', $planId)->where('split_status', 'ordered')->count();
            $totalCount = PurchasePlanSupplierSplit::where('plan_id', $planId)->count();
            PurchasePlan::whereKey($planId)->update([
                'order_status' => $orderedCount === 0 ? 'not_ordered' : ($orderedCount < $totalCount ? 'partially_ordered' : 'order_generated'),
            ]);
        }
    }

    private function requestTransition(int $id, array $allowed, string $to, string $action, string $message, ?string $operator, ?object $actor = null): PurchaseRequest
    {
        return DB::transaction(function () use ($id, $allowed, $to, $action, $message, $operator, $actor): PurchaseRequest {
            $request = PurchaseRequest::query()->lockForUpdate()->findOrFail($id);
            if (!in_array($request->request_status, $allowed, true)) {
                throw ValidationException::withMessages(['request_status' => $action === 'close'
                    ? '只有已确认或部分转计划且仍有剩余数量的采购需求可以关闭；已计划完成的需求不能关闭。'
                    : '当前采购需求状态不允许执行该操作，请刷新页面后重试。']);
            }
            if ($action === 'close' && (float) $request->planned_qty >= (float) $request->request_qty) {
                throw ValidationException::withMessages(['request_status' => '采购需求已经全部进入采购计划，不能再关闭。']);
            }

            if ($action === 'confirm') {
                if (empty($request->required_date)) {
                    throw ValidationException::withMessages(['required_date' => '请先填写采购交期后再确认需求。']);
                }
                app(PurchaseManagementScopeService::class)->assertDocumentScope($request);
                app(PurchaseRequestSalesAllocationService::class)->assertCanAdvance($request, $actor);
                app(PurchaseRequestProductionSourceService::class)->assertCanAdvance($request, $actor);
            }

            $updates = ['request_status' => $to, 'status' => $to];
            if ($to === 'confirmed') $updates += ['confirmed_by' => $operator, 'confirmed_at' => now()];
            if ($to === 'closed') $updates += ['closed_at' => now()];
            if ($to === 'cancelled') $updates += ['cancelled_at' => now()];
            $request->update($updates);
            $this->log('purchase_request', $request->id, $action, $message, $operator);

            return $request->fresh(['items.item.unit', 'items.warehouse']);
        }, 5);
    }

    private function updateOrder(PurchaseOrder $order, array $updates, string $action, string $message, ?string $operator): PurchaseOrder
    {
        $order->update($updates);
        $this->log('purchase_order', $order->id, $action, $message, $operator);

        return $order->fresh(['items.item.unit', 'supplier']);
    }

    private function log(string $targetType, int $targetId, string $action, string $content, ?string $operator): void
    {
        PurchaseLog::create([
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $action,
            'operator' => $operator ?: '系统任务',
            'content' => $content,
        ]);
    }
}
