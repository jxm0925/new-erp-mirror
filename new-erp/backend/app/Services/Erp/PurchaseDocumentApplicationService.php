<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\PurchasePlanItem;
use App\Models\Erp\PurchaseRequestItem;
use App\Models\Erp\Supplier;
use Illuminate\Support\Facades\DB;

final class PurchaseDocumentApplicationService
{
    public function materialPolicySnapshotForPlanLine(Item $item, array $line): array
    {
        $requestItem = !empty($line['request_item_id'])
            ? PurchaseRequestItem::query()->find($line['request_item_id'])
            : null;

        return $requestItem
            ? $this->materialPolicySnapshot(
                $item,
                $requestItem->material_policy_snapshot,
                $requestItem->material_policy_id_snapshot,
                $requestItem->material_policy_version_snapshot,
            )
            : app(\App\Services\Erp\MaterialPolicySnapshotService::class)->fromItem($item);
    }

    public function materialPolicySnapshotForOrderLine(Item $item, array $line): array
    {
        $planItem = !empty($line['plan_item_id'])
            ? PurchasePlanItem::query()->find($line['plan_item_id'])
            : null;

        return $planItem
            ? $this->materialPolicySnapshot(
                $item,
                $planItem->material_policy_snapshot,
                $planItem->material_policy_id_snapshot,
                $planItem->material_policy_version_snapshot,
            )
            : app(\App\Services\Erp\MaterialPolicySnapshotService::class)->fromItem($item);
    }

    public function materialPolicySnapshot(
        Item $item,
        ?array $snapshot,
        ?int $policyId,
        ?int $versionNo,
    ): array {
        if (is_array($snapshot) && $snapshot !== []) {
            return [
                'material_policy_id_snapshot' => $policyId,
                'material_policy_version_snapshot' => $versionNo,
                'material_policy_snapshot' => $snapshot,
            ];
        }

        return app(\App\Services\Erp\MaterialPolicySnapshotService::class)->fromItem($item);
    }

    public function isBadSupplierName(Supplier $supplier): bool
    {
        $name = trim((string) $supplier->supplier_name);
        return $name === '' || preg_match('/^\?+$/', $name) || str_contains($name, '????');
    }

    public function assertSupplierValid(int $supplierId): void
    {
        $supplier = Supplier::find($supplierId);
        abort_if(!$supplier || $this->isBadSupplierName($supplier), 422, '供应商为空或名称异常，请先修复供应商资料');
        abort_unless(
            app(SupplierCapabilityService::class)->supplierEligibleQuery()->whereKey($supplierId)->exists(),
            422,
            '该供应商已停用、未通过审批、受限、黑名单或处于质量冻结状态，不能用于采购。'
        );
    }

    public function assertRecommendationOverride(array $line, int $actualSupplierId): void
    {
        $recommendedSupplierId = (int) ($line['recommended_supplier_id_snapshot'] ?? 0);
        if (!$recommendedSupplierId || $recommendedSupplierId === $actualSupplierId) return;

        $reason = trim((string) ($line['supplier_override_reason'] ?? ''));
        abort_if($reason === '', 422, '选择非系统推荐供应商时必须填写调整原因。');
        if ($reason === 'other') {
            abort_if(trim((string) ($line['supplier_override_remark'] ?? '')) === '', 422, '调整原因选择“其他”时必须填写说明。');
        }
    }

    public function reservedDocumentNo(array $payload, string $documentType, ?int $operatorId): string
    {
        return app(DocumentNumberService::class)->reservedNumber((string) $payload['reservation_token'], $documentType, $operatorId, $payload['creation_session_id'] ?? null);
    }

    public function nextNo(string $prefix): string
    {
        $type = match ($prefix) {
            'PRQ' => 'purchase_request',
            'PPL' => 'purchase_plan',
            'POD' => 'purchase_order',
            'PRC' => 'purchase_receipt',
            'PDH' => 'purchase_defect_handling',
            'PRT' => 'purchase_return',
            default => strtolower($prefix),
        };

        return app(DocumentNumberService::class)->next($type, $prefix);
    }

    public function log(string $targetType, int $targetId, string $action, string $content): void
    {
        $operator = app(AuthContextService::class)->currentUser(request());
        DB::table('erp_purchase_logs')->insert([
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $action,
            'content' => $content,
            'operator' => $operator?->nickname ?: $operator?->username ?: '系统任务',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
