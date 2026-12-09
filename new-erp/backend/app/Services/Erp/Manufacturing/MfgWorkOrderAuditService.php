<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLog;

/** 共享生产审计写入；随业务事务生效，基础状态转换无需回调工单用例。 */
final class MfgWorkOrderAuditService
{
    use ProductionActor;

    public function log(MfgWorkOrder $wo, string $action, ?string $before, ?string $after, string $content, ?object $actor, array $payload = [], ?int $unitId = null): void
    {
        MfgWorkOrderLog::create(['work_order_id' => $wo->id, 'unit_id' => $unitId, 'action' => $action, 'before_status' => $before, 'after_status' => $after,
            'content' => mb_substr($content, 0, 1000), 'payload' => $payload ?: null,
            'operator_legacy_id' => $actor ? $this->actorId($actor) : null, 'operator_name' => $actor ? $this->actorName($actor) : '系统']);
    }
}
