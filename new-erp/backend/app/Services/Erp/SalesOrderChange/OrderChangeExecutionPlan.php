<?php

namespace App\Services\Erp\SalesOrderChange;

use Illuminate\Support\Carbon;

/** 持锁后按当前事实计算；只携带执行决定，各域仍在调用方事务内同步落地。 */
final readonly class OrderChangeExecutionPlan
{
    public function __construct(
        public array $candidate,
        public array $impact,
        public array $beforeSnapshot,
        public array $resetLineIds,
        public array $productionSelection,
        public array $quantityReductions,
        public bool $hasOperationalImpact,
        public bool $hasLineOperationalImpact,
        public array $changedHeaders,
        public bool $requiresProductionConfirmation,
        public Carbon $appliedAt,
    ) {}
}
