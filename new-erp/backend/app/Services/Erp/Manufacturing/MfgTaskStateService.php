<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgLaborSession;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\ProductionOperationWorker;
use App\Services\Erp\AuthContextService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** 任务参与人、自动认领、计时关闭和状态同步；沿用调用方事务与已持有的生产锁。 */
final class MfgTaskStateService
{
    use ProductionActor;

    public const SELECTABLE = ['waiting', 'in_progress', 'rework'];
    public const AUTO_STOP_HOURS = 4;

    public function __construct(private readonly MfgWorkOrderAuditService $audit) {}

    public static function closeSession(MfgLaborSession $session, string $status, ?CarbonInterface $endedAt = null): void
    {
        $ended = $endedAt ?? now();
        if ($ended->gt($deadline = self::sessionDeadline($session))) $ended = $deadline;
        // 返工单独计时：在「返工」任务里计的就是返工工时（不算提成）。
        $session->update(['status' => $status, 'ended_at' => $ended, 'is_rework' => ($session->lane ?: 'normal') === 'rework',
            'labor_minutes' => round(max(0, $session->started_at->diffInSeconds($ended, false)) / 60, 2)]);
    }

    public static function sessionDeadline(MfgLaborSession $session): CarbonInterface
    {
        $start = $session->continuation_of_id ? MfgLaborSession::findOrFail($session->continuation_of_id)->started_at : $session->started_at;
        return $start->copy()->addHours(self::AUTO_STOP_HOURS);
    }

    public function canDo(MfgWorkOrderOperation $op, int $employeeId): bool
    {
        if (! $op->operation_id) return true;
        $workers = ProductionOperationWorker::query()->where('operation_id', $op->operation_id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->pluck('employee_legacy_id')->map(fn ($v) => (int) $v);
        return $workers->isEmpty() || $workers->contains($employeeId);
    }

    /** 管理人员/超管代领料、代备料不改变接单人归属；员工自领料认领不计时，失败时参与人和审计随库存回滚。 */
    public function claimForMaterial(MfgWorkOrder $wo, MfgWorkOrderOperation $op, object $actor): void
    {
        $me = (int) $this->actorId($actor);
        DB::table('erp_legacy_admin_users')->where('legacy_id', $me)->lockForUpdate()->first();
        $auth = app(AuthContextService::class);
        $codes = $auth->permissionCodes($actor);
        $manager = $auth->isSuperAdmin($actor) || in_array('production.work_order.edit', $codes, true);
        if ($manager) return;
        $executor = in_array('production.task.execute', $codes, true);
        $owner = $this->owner($op);
        if (! $owner && $executor && $this->canDo($op, $me)) {
            $this->setParticipant($op, $me, $this->actorName($actor), 'owner', $actor);
            $this->audit->log($wo, 'task_claimed', null, null, $this->actorName($actor).' 自领料认领'.$op->operation_name, $actor, ['lane' => 'normal']);
        } elseif (! $this->participant($op, $me)) {
            $this->fail('not_participant', '只有本工序接单人、协同人或符合工序资格的未接单员工可以自领料。');
        }
    }

    public function owner(MfgWorkOrderOperation $op, string $lane = 'normal'): ?MfgTaskParticipant
    {
        return MfgTaskParticipant::query()->where('work_order_operation_id', $op->id)->where('lane', $lane)->where('role', 'owner')->where('is_active', true)->lockForUpdate()->first();
    }

    public function participant(MfgWorkOrderOperation $op, int $employeeId, string $lane = 'normal'): ?MfgTaskParticipant
    {
        return MfgTaskParticipant::query()->where('work_order_operation_id', $op->id)->where('lane', $lane)->where('employee_legacy_id', $employeeId)->where('is_active', true)->lockForUpdate()->first();
    }

    /** 写入口与任务按钮共用：有通用权限仍须属于本道，工单管理员可代办。 */
    public static function canHandleOperation(int $operationId, object $actor, ?string $lane = null): bool
    {
        $auth = app(AuthContextService::class);
        $codes = $auth->permissionCodes($actor);
        if ($auth->isSuperAdmin($actor) || in_array('production.work_order.edit', $codes, true)) return true;
        return in_array('production.task.execute', $codes, true) && MfgTaskParticipant::query()->where('work_order_operation_id', $operationId)
            ->where('employee_legacy_id', (int) ($actor->legacy_id ?? $actor->id ?? 0))->where('is_active', true)
            ->when($lane !== null, fn ($q) => $q->where('lane', $lane))->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['id']) !== null;
    }

    public function setParticipant(MfgWorkOrderOperation $op, int $employeeId, string $name, string $role, object $actor, ?float $share = null, string $lane = 'normal'): void
    {
        $existing = MfgTaskParticipant::query()->where('work_order_operation_id', $op->id)->where('employee_legacy_id', $employeeId)->where('lane', $lane)->lockForUpdate()->first();
        MfgTaskParticipant::query()->lockForUpdate()->updateOrCreate(['work_order_operation_id' => $op->id, 'employee_legacy_id' => $employeeId, 'lane' => $lane], [
            'work_order_id' => $op->work_order_id, 'employee_name' => $name, 'role' => $role, 'is_active' => true, 'share_percent' => $share,
            'assigned_by_legacy_id' => $this->actorId($actor), 'assigned_by_name' => $this->actorName($actor), 'joined_at' => $existing?->joined_at ?: now(),
        ]);
    }

    public function activeUser(int $id): ?object
    {
        return DB::table('erp_legacy_admin_users')->where('legacy_id', $id)->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])->lockForUpdate()->first();
    }

    /** 调用方持有工单事务，返工沿用原工序仍在职的接单人。 */
    public function defaultReworkOwners(MfgWorkOrder $reworkWo, MfgWorkOrder $source, object $actor): void
    {
        $sourceOps = MfgWorkOrderOperation::query()->where('work_order_id', $source->id)->get();
        foreach (MfgWorkOrderOperation::query()->where('work_order_id', $reworkWo->id)->where('execution_context', 'production')->get() as $op) {
            $from = $sourceOps->first(fn ($o) => (int) $o->sequence === (int) $op->sequence && $o->operation_name === $op->operation_name)
                ?? $sourceOps->firstWhere('operation_name', $op->operation_name);
            $normal = $from ? $this->owner($from, 'normal') : null;
            if (! $normal || ! $this->activeUser((int) $normal->employee_legacy_id)) continue;
            $this->setParticipant($op, (int) $normal->employee_legacy_id, $normal->employee_name, 'owner', $actor, null, 'rework');
        }
    }

    /** 仅同步指定工单；null 沿用全部未结束工单的历史口径，空数组不执行更新。 */
    public static function syncWorkStatus(?array $woIds = null): void
    {
        if ($woIds !== null && ! $woIds) return;
        $here = "SELECT current_operation_id AS oid FROM erp_mfg_work_order_units WHERE status IN ('waiting', 'in_progress', 'rework') AND current_operation_id IS NOT NULL"
            .($woIds !== null ? ' AND work_order_id IN ('.implode(',', array_map('intval', $woIds)).')' : '').' GROUP BY current_operation_id';
        $sql = "UPDATE erp_mfg_work_order_operations op JOIN erp_mfg_work_orders wo ON wo.id = op.work_order_id LEFT JOIN ({$here}) u ON u.oid = op.id
            SET op.work_status = CASE WHEN op.status = 'done' THEN 'done'
                WHEN u.oid IS NOT NULL THEN IF(op.status = 'in_progress', 'in_progress', 'ready')
                WHEN op.status = 'in_progress' OR op.completed_qty > 0 THEN 'in_progress' ELSE 'pending' END
            WHERE op.execution_context = 'production'"
            .($woIds !== null ? ' AND op.work_order_id IN ('.implode(',', array_map('intval', $woIds)).')' : " AND wo.status IN ('planned', 'released', 'in_progress', 'paused', 'completed')");
        DB::update($sql);
    }
}
