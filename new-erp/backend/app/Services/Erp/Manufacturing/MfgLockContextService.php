<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\SalesOrder;

/** 生产锁上下文；使用调用方事务，任务始终按销售订单 → 工单 → 工序加锁。 */
final class MfgLockContextService
{
    use ProductionActor;

    /** 独立工单命令保留原有锁范围和版本校验，不追加或提前获取其他锁。 */
    public function lockWorkOrder(int $id, int $expectedVersion): MfgWorkOrder
    {
        $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($id);
        if ((int) $wo->business_version !== $expectedVersion) $this->fail('version_conflict', '工单已被其他人修改，请刷新后再操作。', 409);
        return $wo;
    }

    public function lockTask(int $opId): array
    {
        $woId = MfgWorkOrderOperation::query()->whereKey($opId)->value('work_order_id');
        if (! $woId) $this->fail('not_found', '生产任务不存在。', 404);
        $orderId = MfgWorkOrder::query()->whereKey($woId)->value('sales_order_id');
        // 随单半成品直交会同时改主工单，先锁主单所属订单，沿用销售变更的订单优先锁序。
        if (! $orderId) {
            $parentId = MfgWorkOrderLink::query()->where('child_work_order_id', $woId)->value('parent_work_order_id');
            if ($parentId) $orderId = MfgWorkOrder::query()->whereKey($parentId)->value('sales_order_id');
        }
        $order = $orderId ? SalesOrder::query()->whereKey($orderId)->lockForUpdate()->firstOrFail() : null;
        $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($woId);
        $op = MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->lockForUpdate()->findOrFail($opId);
        if ($op->execution_context !== 'production') $this->fail('not_production', '这道不是车间工序，不能在这里报工。');
        return [$wo, $op, $order];
    }
}
