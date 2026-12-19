<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\AuthContextService;

/** 原生产模块按工单权限读取，报工人员只保留原详情只读入口。 */
final class WorkOrderReadAccessService
{
    public function __construct(private readonly AuthContextService $auth) {}

    /** 工单、配送/退料回显与提成统计共用销售资金授权，库存数量和成本权限相互独立。 */
    public static function canViewSalesAmounts(bool $super, array $codes): bool
    {
        return $super || in_array('sales_order.amount.view', $codes, true)
            || in_array('production.performance.manage', $codes, true);
    }

    public const SEMI_ORDER_PERMISSIONS = ['production.work_order.create', 'production.work_order.edit', 'production.task.execute'];

    public static function canManageSemi(bool $super, array $codes): bool
    {
        return $super || in_array('production.work_order.create', $codes, true) || in_array('production.work_order.edit', $codes, true);
    }

    public function canView(object $actor, bool $allowExecution = false): bool
    {
        return $this->auth->isSuperAdmin($actor) || (bool) array_intersect(
            $allowExecution ? ['production.work_order.view', 'production.task.view', 'production.task.execute'] : ['production.work_order.view'],
            $this->auth->permissionCodes($actor),
        );
    }

    public function assertView(object $actor, bool $allowExecution = false): void
    {
        if (!$this->canView($actor, $allowExecution)) {
            throw new WorkOrderDomainException('permission_denied', '当前账号没有查看工单的权限。', 403);
        }
    }
}
