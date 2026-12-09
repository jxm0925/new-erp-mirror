<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderChange;
use App\Models\Erp\SalesOrderChangeCandidate;
use App\Models\Erp\SalesOrderLog;
use App\Models\Erp\SalesOrderVersion;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use App\Services\Erp\DocumentNumberService;

final class OrderChangeAuditHandler
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    public function createChange(SalesOrder $order, OrderChangeExecutionPlan $plan, string $operator, ?SalesOrderChangeCandidate $candidateModel, ?string $changeReason): SalesOrderChange
    {
        $after = $order->fresh(['lines', 'fulfillments'])->toArray();
        $versionNo = $candidateModel?->candidate_version ?: $this->nextCandidateVersion($order, $this->version($order));
        $structuredDiffs = $candidateModel
            ? (array) $candidateModel->structured_diffs
            : $this->auditDiffs((array) ($plan->impact['diffs'] ?? []), $order, [
                'base_version' => $this->version($order), 'candidate_version' => $versionNo,
            ], $operator, true, $plan->appliedAt);
        $impactSummary = Arr::except($plan->impact, ['diffs']);
        $change = SalesOrderChange::create([
            'change_no' => $this->numbers->next('sales_order_change', 'SOC'),
            'sales_order_id' => $order->id,
            'candidate_id' => $candidateModel?->id,
            'version_no' => $versionNo,
            'reason' => $candidateModel?->change_reason ?: ($changeReason ?: '普通订单编辑'),
            'before_snapshot' => $plan->beforeSnapshot,
            'after_snapshot' => $after,
            'structured_diffs' => $structuredDiffs,
            'impact_summary' => $impactSummary,
            'approval_requirements' => (array) ($plan->impact['required_approval_types'] ?? []),
            'approval_reasons' => (array) ($plan->impact['approval_reasons'] ?? []),
            'immediate_effect' => $candidateModel === null,
            'operator' => $operator,
            'applied_at' => $plan->appliedAt,
        ]);
        return $change;
    }

    public function complete(SalesOrder $order, OrderChangeExecutionPlan $plan, SalesOrderChange $change, string $operator, ?SalesOrderChangeCandidate $candidateModel): void
    {
        $versionNo = $change->version_no;
        $structuredDiffs = (array) $change->structured_diffs;
        $impactSummary = (array) $change->impact_summary;
        $after = $order->fresh(['lines', 'fulfillments'])->toArray();
        $change->update(['after_snapshot' => $after]);
        SalesOrderVersion::create([
            'sales_order_id' => $order->id,
            'candidate_id' => $candidateModel?->id,
            'version_no' => $versionNo,
            'change_type' => $candidateModel ? 'candidate_approved' : 'confirmed_order_edit',
            'before_snapshot' => $plan->beforeSnapshot,
            'after_snapshot' => $after,
            'structured_diffs' => $structuredDiffs,
            'impact_summary' => $impactSummary,
            'approval_reasons' => (array) ($plan->impact['approval_reasons'] ?? []),
            'immediate_effect' => $candidateModel === null,
            'operator' => $operator,
            'remark' => $candidateModel ? '候选版本 '.$candidateModel->candidate_no.' 已生效' : '无须审核的正式订单编辑',
        ]);
        $this->log($order, 'confirmed_order_change_applied', 'confirmed', 'confirmed', $operator, [
            'change_no' => $change->change_no,
            'candidate_no' => $candidateModel?->candidate_no,
            'structured_diff_count' => count($structuredDiffs),
            'operational_effects' => $plan->hasOperationalImpact,
        ], '正式订单变更已生效。');
        \App\Events\AssemblyDisplayChanged::afterCommit('order-change:'.$change->id, 'order.changed',
            \App\Models\Erp\MfgWorkOrder::query()->where('sales_order_id', $order->id)->pluck('id')->all(), (int) $order->id, (int) $change->id);
    }

    public function auditDiffs(array $diffs, SalesOrder $order, array $impact, string $operator, bool $immediate, Carbon $at): array
    {
        return array_map(fn (array $diff): array => $diff + [
            'sales_order_id' => $order->id,
            'base_version' => (int) ($impact['base_version'] ?? $this->version($order)),
            'target_version' => (int) ($impact['candidate_version'] ?? 0),
            'edited_by' => $operator,
            'edited_at' => $at->toDateTimeString(),
            'immediate_effect' => $immediate,
        ], $diffs);
    }

    public function version(SalesOrder $order): int { return (int) SalesOrderVersion::where('sales_order_id', $order->id)->max('version_no'); }

    public function nextCandidateVersion(SalesOrder $order, int $baseVersion): int
    {
        $lastCandidate = (int) SalesOrderChangeCandidate::query()
            ->where('sales_order_id', $order->id)
            ->max('candidate_version');
        return max($baseVersion, $lastCandidate) + 1;
    }

    public function log(SalesOrder $order, string $action, string $before, string $after, string $operator, array $payload, string $content): void { SalesOrderLog::create(['sales_order_id'=>$order->id,'action'=>$action,'before_status'=>$before,'after_status'=>$after,'payload'=>$payload,'operator'=>$operator,'content'=>$content]); }
}
