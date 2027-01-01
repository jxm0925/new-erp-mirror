<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPickLaborSession;
use App\Models\Erp\ShipmentPickParticipant;
use App\Models\Erp\ShipmentPickTask;
use App\Services\Erp\Manufacturing\DispositionLaborService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 发货拣配任务与按人计时服务（2026-12-02 最终版 F4/F5/F6）：
 * - 与试水/打包/装车统一采用“开始即接单并开始计时 → 暂停 → 移入待发区自动结束计时”；
 * - 独立维护负责人/协同人与按人工时，初建任务时冻结当时的拣配计酬策略。
 */
final class ShipmentPickTaskService
{
    public function __construct(private readonly ShipmentCommandService $commands) {}

    /** 为一组发货明细幂等补齐拣配任务（历史或自动挂入的明细首次查询/开始时自动具备任务行）。 */
    public function ensureForLines(Collection $lines): Collection
    {
        if ($lines->isEmpty()) return collect();
        (new \Illuminate\Database\Eloquent\Collection($lines->all()))->loadMissing('shipment');
        $existing = ShipmentPickTask::query()->whereIn('shipment_line_id', $lines->pluck('id')->all())->get()->keyBy('shipment_line_id');
        $policy = null;
        foreach ($lines as $line) {
            if ($existing->has($line->id)) continue;
            // 同批新任务使用同一版本，首次查询补任务和并发创建都不得重价已有任务。
            $policy ??= app(ProductionPerformanceCalculator::class)->policy();
            $mode = match ($policy['picking_commission_mode']) {
                'sales_ratio' => 'rate',
                'fixed_piece_rate' => 'piece_rate',
                default => 'none',
            };
            $status = match ($line->line_status) {
                'cancelled', 'replaced' => 'CANCELLED',
                'prepared', 'outbound_posted', 'shipped' => 'COMPLETED',
                default => 'READY',
            };
            $task = ShipmentPickTask::firstOrCreate(
                ['shipment_line_id' => (int) $line->id],
                [
                    'shipment_id' => (int) $line->shipment_id,
                    'sales_order_id' => $line->shipment?->sales_order_id ? (int) $line->shipment->sales_order_id : null,
                    'sales_order_line_id' => $line->sales_order_line_id ? (int) $line->sales_order_line_id : null,
                    'item_id' => (int) $line->item_id,
                    'warehouse_id' => $line->warehouse_id ? (int) $line->warehouse_id : null,
                    'source_location_id' => $line->location_id ? (int) $line->location_id : null,
                    'planned_base_qty' => (string) $line->base_qty,
                    'picked_base_qty' => $status === 'COMPLETED' ? (string) $line->base_qty : '0.00000000',
                    'status' => $status,
                    'performance_mode' => $mode,
                    'performance_rate_snapshot' => $mode === 'rate' ? $policy['picking_commission_rate'] : null,
                    'piece_rate_snapshot' => $mode === 'piece_rate' ? $policy['picking_fixed_unit_price'] : null,
                ]
            );
            $existing->put($line->id, $task);
        }
        $existing->loadMissing(['participants', 'laborSessions']);
        return $existing;
    }

    /** 开始拣配（开始即接单并开启本人计时；已有负责人时允许有效参与人恢复计时或加入协同）。 */
    public function start(int $pickTaskId, array $payload, object $actor): array
    {
        $taskRow = ShipmentPickTask::query()->findOrFail($pickTaskId);
        return $this->commands->run('pick_task_start', (int) $taskRow->shipment_id, $payload + ['pick_task_id' => $pickTaskId], $actor, function (SalesShipment $shipment) use ($pickTaskId, $payload, $actor): array {
            if (! in_array($shipment->shipment_status, ['draft', 'pending_outbound', 'prepared', 'partially_shipped'], true)) $this->fail('发货单已完结或已取消，不能开始拣配。');
            $task = ShipmentPickTask::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($pickTaskId);
            $line = SalesShipmentLine::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($task->shipment_line_id);
            if ($line->line_status !== 'pending_outbound' || in_array($task->status, ['COMPLETED', 'CANCELLED'], true)) {
                $this->fail('该明细已完成拣配或已取消，无需重复开始。');
            }

            $actorId = (int) $actor->legacy_id;
            DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->lockForUpdate()->first();
            $this->assertNoActiveTimer($actorId);

            $now = now();
            if (! $task->owner_legacy_id) {
                $task->fill([
                    'owner_legacy_id' => $actorId,
                    'claimed_at' => $now,
                    'started_at' => $task->started_at ?: $now,
                    'status' => 'IN_PROGRESS',
                    'business_version' => (int) $task->business_version + 1,
                ])->save();
                $this->recordParticipant($task, $actor, 'OWNER', $actorId);
            } else {
                // 允许其他有拣配权限的同事点“加入并计时”自动成为协同人
                $isParticipant = $task->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists();
                if (! $isParticipant) {
                    $this->recordParticipant($task, $actor, 'COLLABORATOR', $actorId);
                }
                if ($task->status === 'READY') {
                    $task->fill(['status' => 'IN_PROGRESS', 'started_at' => $task->started_at ?: $now, 'business_version' => (int) $task->business_version + 1])->save();
                }
            }

            if (! empty($payload['companion_employee_ids'])) {
                if ((int) $task->owner_legacy_id !== $actorId) $this->fail('只有拣配负责人可以选择协同人员。');
                $companions = app(ShipmentWorkstationService::class)->resolveCompanions(
                    (array) $payload['companion_employee_ids'],
                    $actorId,
                    [],
                    ShipmentWorkstationService::executionPermissions('pick'),
                    ['warehouse', 'production_worker']
                );
                foreach ($companions as $companion) {
                    $this->recordParticipant($task, $companion, 'COLLABORATOR', $actorId);
                }
            }

            ShipmentPickLaborSession::create([
                'pick_task_id' => $task->id,
                'employee_legacy_id' => $actorId,
                'status' => 'ACTIVE',
                'started_at' => $now,
            ]);

            return $this->projection($task->fresh(['participants', 'laborSessions']), $actorId);
        });
    }

    /** 暂停本人正在计时的拣配作业。 */
    public function pause(int $pickTaskId, array $payload, object $actor): array
    {
        $taskRow = ShipmentPickTask::query()->findOrFail($pickTaskId);
        return $this->commands->run('pick_task_pause', (int) $taskRow->shipment_id, $payload + ['pick_task_id' => $pickTaskId], $actor, function (SalesShipment $shipment) use ($pickTaskId, $actor): array {
            $task = ShipmentPickTask::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($pickTaskId);
            $actorId = (int) $actor->legacy_id;
            $session = $task->laborSessions()->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->lockForUpdate()->first();
            if (! $session) $this->fail('本人没有正在计时的拣配作业。');
            $this->closeSession($session, 'PAUSED');
            $task->increment('business_version');
            return $this->projection($task->fresh(['participants', 'laborSessions']), $actorId);
        });
    }

    /** 负责人维护拣配协同人员（正在计时的协同人不能直接移除）。 */
    public function collaborators(int $pickTaskId, array $payload, object $actor): array
    {
        $taskRow = ShipmentPickTask::query()->findOrFail($pickTaskId);
        return $this->commands->run('pick_task_collaborators', (int) $taskRow->shipment_id, $payload + ['pick_task_id' => $pickTaskId], $actor, function (SalesShipment $shipment) use ($pickTaskId, $payload, $actor): array {
            $task = ShipmentPickTask::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($pickTaskId);
            if (in_array($task->status, ['COMPLETED', 'CANCELLED'], true)) $this->fail('已完成的拣配任务不能再调整协同人。');
            $actorId = (int) $actor->legacy_id;
            if ($task->owner_legacy_id && (int) $task->owner_legacy_id !== $actorId) {
                $this->fail('只有拣配负责人可以修改协同人员。');
            }
            $companions = app(ShipmentWorkstationService::class)->resolveCompanions(
                (array) ($payload['employee_legacy_ids'] ?? []),
                $actorId,
                [],
                ShipmentWorkstationService::executionPermissions('pick'),
                ['warehouse', 'production_worker']
            );
            $keepIds = $companions->pluck('legacy_id')->map('intval')->all();
            $removed = $task->participants()->where('role', 'COLLABORATOR')->where('is_active', true)
                ->whereNotIn('employee_legacy_id', $keepIds)->pluck('employee_legacy_id')->map('intval')->all();
            if ($removed !== [] && $task->laborSessions()->whereIn('employee_legacy_id', $removed)->where('status', 'ACTIVE')->exists()) {
                $this->fail('仍在计时的协同人员须先暂停自己的拣配计时。');
            }
            if ($removed !== []) {
                $task->participants()->where('role', 'COLLABORATOR')->whereIn('employee_legacy_id', $removed)->update(['is_active' => false]);
            }
            if (! $task->owner_legacy_id) {
                $task->update(['owner_legacy_id' => $actorId, 'claimed_at' => now()]);
                $this->recordParticipant($task, $actor, 'OWNER', $actorId);
            }
            foreach ($companions as $companion) {
                $this->recordParticipant($task, $companion, 'COLLABORATOR', $actorId);
            }
            $task->increment('business_version');
            return $this->projection($task->fresh(['participants', 'laborSessions']), $actorId);
        });
    }

    /** 拣配移入待发区完成时调用：自动关停活跃计时、固化参与人与拣配完成事实。 */
    public function completeForStagedLines(SalesShipment $shipment, array $lineIds, int $stagingLocationId, array $companionIds, object $actor): void
    {
        if ($lineIds === []) return;
        $lines = SalesShipmentLine::query()->where('shipment_id', $shipment->id)->whereIn('id', $lineIds)->get();
        $this->ensureForLines($lines);
        $tasks = ShipmentPickTask::query()->where('shipment_id', $shipment->id)->whereIn('shipment_line_id', $lineIds)
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->orderBy('id')->lockForUpdate()->get();
        $actorId = (int) $actor->legacy_id;
        $companions = $companionIds === [] ? collect() : app(ShipmentWorkstationService::class)->resolveCompanions(
            $companionIds,
            $actorId,
            [],
            ShipmentWorkstationService::executionPermissions('pick'),
            ['warehouse', 'production_worker']
        );
        $now = now();
        foreach ($tasks as $task) {
            foreach ($task->laborSessions()->where('status', 'ACTIVE')->lockForUpdate()->get() as $session) {
                $this->closeSession($session, 'COMPLETED', $now);
            }
            if (! $task->owner_legacy_id) {
                $task->owner_legacy_id = $actorId;
                $task->claimed_at = $task->claimed_at ?: $now;
                $this->recordParticipant($task, $actor, 'OWNER', $actorId);
            } elseif (! $task->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists()) {
                $this->recordParticipant($task, $actor, 'COLLABORATOR', $actorId);
            }
            foreach ($companions as $companion) {
                $this->recordParticipant($task, $companion, 'COLLABORATOR', $actorId);
            }
            $task->fill([
                'staging_location_id' => $stagingLocationId,
                'picked_base_qty' => $task->planned_base_qty,
                'started_at' => $task->started_at ?: $now,
                'completed_at' => $now,
                'status' => 'COMPLETED',
                'business_version' => (int) $task->business_version + 1,
            ])->save();
        }
    }

    public function assertCanCancel(array $lineIds): void
    {
        $ids = ShipmentPickTask::query()->whereIn('shipment_line_id', $lineIds)->orderBy('id')->lockForUpdate()->pluck('id');
        if (ShipmentPickLaborSession::query()->whereIn('pick_task_id', $ids)->where('status', 'ACTIVE')->lockForUpdate()->exists())
            $this->fail('仍有正在计时的拣配作业，请先暂停后再取消发货单。');
    }

    /** 订单变更自动关闭计时；已发生劳动保留，不能随着待办消失。 */
    public function cancelForLines(array $lineIds, ?\Carbon\CarbonInterface $at = null): void
    {
        $at ??= now();
        $tasks = ShipmentPickTask::query()->whereIn('shipment_line_id', $lineIds)
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->orderBy('id')->lockForUpdate()->get();
        foreach ($tasks as $task) {
            foreach ($task->laborSessions()->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->get() as $session)
                $this->closeSession($session, 'PAUSED', $at);
            $task->update(['status' => 'CANCELLED', 'business_version' => (int) $task->business_version + 1]);
        }
    }

    public function projection(ShipmentPickTask $task, int $actorId): array
    {
        $task->loadMissing(['participants', 'laborSessions']);
        $sessions = $task->laborSessions;
        $closedByEmp = $sessions->whereNotNull('ended_at')->groupBy('employee_legacy_id')
            ->map(fn ($rows) => round((float) $rows->sum('actual_labor_minutes'), 2));
        $activeByEmp = $sessions->where('status', 'ACTIVE')->keyBy('employee_legacy_id');

        $participants = $task->participants->where('is_active', true)->values()->map(function ($p) use ($closedByEmp, $activeByEmp): array {
            $eid = (int) $p->employee_legacy_id;
            $activeSession = $activeByEmp->get($eid);
            return [
                'employee_legacy_id' => $eid,
                'name' => $p->employee_name_snapshot,
                'role' => $p->role,
                'is_active' => (bool) $p->is_active,
                'actual_labor_minutes' => number_format((float) ($closedByEmp[$eid] ?? 0), 2, '.', ''),
                'is_timing' => $activeSession !== null,
                'started_at' => $activeSession?->started_at?->toIso8601String(),
            ];
        })->all();

        $myActive = $activeByEmp->get($actorId);
        $me = collect($participants)->firstWhere('employee_legacy_id', $actorId);
        $totalClosed = round((float) $sessions->whereNotNull('ended_at')->sum('actual_labor_minutes'), 2);

        return [
            'pick_task_id' => (int) $task->id,
            'status' => $task->status,
            'owner_legacy_id' => $task->owner_legacy_id ? (int) $task->owner_legacy_id : null,
            'business_version' => (int) $task->business_version,
            'participants' => $participants,
            'my' => [
                'is_participant' => $me !== null,
                'role' => $me['role'] ?? null,
                'timing' => $myActive !== null,
                'started_at' => $myActive?->started_at?->toIso8601String(),
                'closed_minutes' => (float) ($closedByEmp[$actorId] ?? 0),
            ],
            'labor' => [
                'closed_minutes' => number_format($totalClosed, 2, '.', ''),
                'active_count' => $activeByEmp->count(),
                'my_active_session_id' => $myActive ? (int) $myActive->id : null,
            ],
        ];
    }

    public function assertNoActiveTimer(int $actorId): void
    {
        DispositionLaborService::assertNotTiming($actorId);
    }

    public function closeSession(ShipmentPickLaborSession $session, string $status, $endedAt = null): void
    {
        $end = $endedAt ?: now();
        $seconds = max(0, $session->started_at->diffInSeconds($end, false));
        $minutes = round($seconds / 60, 2);
        $session->fill([
            'status' => $status,
            'ended_at' => $end,
            'actual_labor_minutes' => number_format($minutes, 2, '.', ''),
        ])->save();
    }

    private function recordParticipant(ShipmentPickTask $task, object $user, string $role, int $actorId): void
    {
        $empId = (int) $user->legacy_id;
        if ((int) $task->owner_legacy_id === $empId) $role = 'OWNER';
        $name = (string) (($user->nickname ?? null) ?: ($user->username ?? ('员工#'.$empId)));
        ShipmentPickParticipant::updateOrCreate(
            ['pick_task_id' => $task->id, 'employee_legacy_id' => $empId],
            ['employee_name_snapshot' => $name, 'role' => $role, 'is_active' => true, 'selected_by_legacy_id' => $actorId]
        );
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['pick_task' => $message]);
    }
}
