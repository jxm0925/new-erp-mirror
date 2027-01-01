<?php

namespace App\Services\Erp;

use App\Models\Erp\ApprovalBusinessEvent;
use App\Models\Erp\ApprovalFlowTemplate;
use App\Models\Erp\ApprovalFlowVersion;
use App\Models\Erp\ApprovalTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalTriggerEngine
{
    public function __construct(
        private readonly ApprovalBusinessObjectRegistry $objects,
        private readonly ApprovalBusinessEventRegistry $events,
        private readonly ApprovalExpressionEngine $expressions,
        private readonly ApprovalTaskApplicationService $tasks,
        private readonly ApprovalBusinessObjectAccessService $access,
        private readonly AuthContextService $auth,
    ) {}

    public function submitIfRegistered(
        string $objectCode, int $businessId, object $initiator, string $subject,
        string $eventCode = 'submit_approval', array $metadata = [],
    ): ?ApprovalTask
    {
        // 尚未安装事件时沿用免审路径。已注册但停用或执行失败时，保留引擎异常以回滚业务提交。
        $registered = ApprovalBusinessEvent::query()
            ->whereHas('businessObject', fn ($query) => $query->where('object_code', $objectCode))
            ->where('event_code', $eventCode)->exists();
        if (!$registered) return null;

        $result = $this->dispatch($objectCode, $businessId, $eventCode, $initiator, [
            'integration_source' => strtolower($objectCode).'_'.$eventCode,
            'subject' => $subject,
            ...$metadata,
        ]);
        if ($result['result'] === 'BYPASS') return null;
        $task = $result['task'] ?? null;
        if (!$task instanceof ApprovalTask) {
            throw ValidationException::withMessages(['approval_flow' => '审核任务未成功创建，单据仍保留原状态。']);
        }
        return $task;
    }

    public function dispatch(string $objectCode, int $businessId, string $eventCode, object $initiator, array $metadata = [], string $mode = 'EVENT_TRIGGER', ?int $flowTemplateId = null): array
    {
        return DB::transaction(function () use ($objectCode, $businessId, $eventCode, $initiator, $metadata, $mode, $flowTemplateId) {
            $this->events->assertEnabled($objectCode, $eventCode, $mode);
            $object = $this->objects->find($objectCode);
            $customForm = $object->object_code === 'CUSTOM_FORM_SUBMISSION';
            // 查看关联任务不代表能代原申请人重提。只接受表单服务校验并创建的本次申请。
            if ($customForm && ($mode !== 'MANUAL_START' || ($metadata['source_mode'] ?? '') !== 'custom_form')) {
                throw ValidationException::withMessages(['business_object' => '请从自定义表单或审批工作台提交申请。']);
            }
            // 仅认可表单服务生成的幂等键，普通业务事件及请求附带的 metadata 不参与任务键生成。
            $formCommandKey = $customForm ? ($metadata['form_command_key'] ?? null) : null;
            // 仅采用服务端业务集成提供的部门，不从请求的 request_metadata 或手动发起参数中取值。
            $fallbackDepartmentId = $mode === 'EVENT_TRIGGER' ? ($metadata['fallback_department_id'] ?? null) : null;
            unset($metadata['form_command_key'], $metadata['fallback_department_id']);
            if ($mode === 'MANUAL_START') {
                $this->access->assertCanAccessRecord($object, $businessId, $initiator,
                    $this->auth->permissionCodes($initiator), $this->auth->isSuperAdmin($initiator));
            } else {
                // Business-event integrations are trusted server-side callers, but
                // still may never manufacture an approval for a missing source row.
                $this->access->assertRecordExists($object, $businessId);
            }
            $context = $this->objects->provider($object)->context($object, $businessId, $initiator);
            $types = $object->fields->pluck('field_type', 'field_code')->all();
            $flows = ApprovalFlowTemplate::query()->where('status', 'enabled')->where('business_object_code', $objectCode)
                ->where('event_code', $eventCode)
                ->when($flowTemplateId, fn ($query) => $query->whereKey($flowTemplateId))
                ->whereIn('trigger_mode', [$mode, 'BOTH'])->orderByDesc('priority')->orderBy('id')
                ->with(['versions' => fn ($q) => $q->where('version_status', 'published')->orderByDesc('version_no')])->get();
            foreach ($flows as $flow) {
                $version = $flow->versions->firstWhere('version_no', $flow->current_version) ?: $flow->versions->first();
                if (!$version instanceof ApprovalFlowVersion) continue;
                $definition = (array) $version->definition_snapshot;
                // 不指定流程时多个表单共用一个对象和事件；不能让另一张表单的高优先级流程截获申请。
                if ($customForm && (($definition['source_mode'] ?? '') !== 'custom_form'
                    || (int) ($definition['form_template_id'] ?? 0) !== (int) ($metadata['form_template_id'] ?? 0))) continue;
                if (!$this->expressions->matches((array) ($definition['start_conditions'] ?? []), $context, $types)) continue;
                $task = $this->tasks->createForBusinessFlow($objectCode, [
                    'flow_template_id' => $flow->id, 'business_id' => $businessId, 'event_code' => $eventCode,
                    'idempotency_key' => $formCommandKey,
                    'fallback_department_id' => $fallbackDepartmentId,
                    'subject' => isset($metadata['subject']) ? trim((string) $metadata['subject']) : null,
                    'business_no' => $metadata['business_no'] ?? null,
                    'source_route' => $metadata['source_route'] ?? null,
                    'risk_level' => $metadata['risk_level'] ?? null,
                    'diff_snapshot' => (array) ($metadata['diff_snapshot'] ?? []),
                    'metadata' => [...$metadata, 'trigger_mode' => $mode],
                ], $initiator);
                if ($task) return [
                    'result' => 'STARTED', 'task' => $task, 'flow_id' => $flow->id, 'flow_version_id' => $version->id,
                    'execution_mode' => $flow->execution_mode,
                    'business_action' => $flow->execution_mode === 'BEFORE_ACTION' ? 'BLOCKED_PENDING_APPROVAL' : 'PROCEED',
                ];
                if ($flow->match_strategy === 'FIRST_MATCH') break;
            }
            return ['result' => 'BYPASS', 'task' => null, 'business_action' => 'PROCEED', 'reason' => $flows->isEmpty() ? 'NO_MATCHING_FLOW' : 'START_CONDITION_FALSE'];
        });
    }
}
