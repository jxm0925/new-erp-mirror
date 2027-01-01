<?php

namespace App\Services\Erp;

use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalNodeAssignee;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\ApprovalTaskNode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalAssigneeResolver
{
    public function resolve(array $rule, ApprovalTask $task, array $context, ?ApprovalBusinessObject $object = null): Collection
    {
        $type = (string) ($rule['type'] ?? ''); $value = $rule['value'] ?? null;
        $ids = match ($type) {
            'user', 'specified_users' => array_map('intval', (array) $value),
            'role' => $this->usersByRole((string) $value),
            'department' => $this->usersByDepartment((int) $value),
            'department_principal', 'department_manager' => $this->ruleDepartmentManagers($value, (int) $task->department_id),
            'initiator_department_manager', 'initiator_manager' => $this->departmentManagers((int) $task->department_id),
            'business_record_owner', 'field_user', 'field_user_manager',
            'business_record_department_manager', 'field_department_manager' => $this->recordAssignees($rule, $task, $context, $object),
            'position' => $this->usersByPosition((string) $value),
            default => [],
        };
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) throw ValidationException::withMessages(['approver_rule' => '当前节点审批人规则没有解析出任何启用账号。']);
        $acceptActive = in_array($type, [
            'department_principal', 'department_manager', 'business_record_owner', 'field_user', 'field_user_manager',
            'business_record_department_manager',
        ], true);
        $resolved = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)
            ->whereNull('deleted_at')->whereIn('status', $acceptActive ? ['normal', 'active'] : ['normal'])
            ->get(['legacy_id', 'nickname', 'username'])->map(fn ($user) => [
                'user_id' => (int) $user->legacy_id, 'user_name' => $user->nickname ?: $user->username,
                'source_type' => $type, 'source_value' => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE),
            ]);
        if ($resolved->isEmpty()) {
            throw ValidationException::withMessages(['approver_rule' => '当前节点处理人均不存在或已停用，流程不能启动。']);
        }
        return $resolved;
    }

    /** 发布校验与任务派单共用同一套默认来源。显式字段仍须在流程校验中通过引用权限检查。 */
    public function configuredRuleField(string $type, ApprovalBusinessObject $object): ?string
    {
        return match ($type) {
            'business_record_owner', 'field_user' => $object->owner_column ?: null,
            'business_record_department_manager' => $object->department_column ?: ($object->owner_column ?: null),
            default => null,
        };
    }

    private function recordAssignees(array $rule, ApprovalTask $task, array $context, ?ApprovalBusinessObject $object): array
    {
        $type = $rule['type'];
        $code = $task->business_object_code ?: $task->business_type;
        if (!$object && $code) {
            $object = ApprovalBusinessObject::query()->where('object_code', $code)->where('enabled', true)->first();
        }
        $field = trim((string) ($rule['field'] ?? ''));
        if ($field === '' && is_string($rule['value'] ?? null)) $field = trim($rule['value']);
        $useOwnerDepartment = false;
        if ($field === '' && $object) {
            $field = $this->configuredRuleField($type, $object);
            $useOwnerDepartment = $type === 'business_record_department_manager' && !$object->department_column;
        }
        if (!$field) return [];
        $value = data_get($context, $field);
        if ($type === 'field_department_manager' || ($type === 'business_record_department_manager' && !$useOwnerDepartment)) {
            return is_scalar($value) && ctype_digit((string) $value) ? $this->departmentManagers((int) $value) : [];
        }

        // 归属人可能是纯数字用户名，类型只作用于该列，不能将其他显式人员字段的数字 ID 当成账号名。
        $byName = $field === $object?->owner_column && $object->owner_column_type === 'username';
        $ids = $this->recordUserIds($value, $byName);
        return $useOwnerDepartment || $type === 'field_user_manager' ? $this->managersForUsers($ids) : $ids;
    }

    private function recordUserIds(mixed $value, bool $byName): array
    {
        $ids = $names = [];
        foreach ((array) $value as $item) {
            if (!is_string($item) && !is_int($item)) continue;
            $item = trim((string) $item);
            if ($item === '') continue;
            if (!$byName && ctype_digit($item)) $ids[] = (int) $item;
            else $names[] = $item;
        }
        if (!$names) return $ids;

        // 只按唯一登录名批量映射，绝不按昵称猜测，也不能将类似 123abc 的账号转成 123。
        $matched = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')->whereIn('status', ['normal', 'active'])
            ->whereIn('username', $names)->pluck('legacy_id')->all();
        return array_merge($ids, $matched);
    }

    public function validateDepartmentRule(array $rule): void
    {
        // 校验草稿和发布时尚无发起人，动态部门只能等实例化后按冻结的部门验证。
        if (($rule['value'] ?? null) === 'task_department') return;
        $this->resolve($rule, new ApprovalTask(), []);
    }

    private function activeDepartments(): Builder
    {
        return DB::table('erp_departments as d')->whereNull('d.deleted_at')->where('d.status', 'normal')
            ->select('d.legacy_id', 'd.name');
    }

    public function activeDepartment(int $departmentId): ?object
    {
        return $departmentId > 0 ? $this->activeDepartments()->where('d.legacy_id', $departmentId)->first() : null;
    }

    public function firstActiveDepartmentForUser(int $userId): ?object
    {
        if ($userId < 1) return null;

        // 多部门账号沿用账号档案的关联顺序，跳过已停用和已删除的部门。
        return $this->activeDepartments()->join('erp_department_users as du', 'd.legacy_id', '=', 'du.department_legacy_id')
            ->where('du.user_legacy_id', $userId)->where('d.legacy_id', '>', 0)->orderBy('du.id')->first();
    }

    private function ruleDepartmentManagers(mixed $value, int $taskDepartment): array
    {
        if ($value === 'task_department') {
            $department = $taskDepartment;
            if ($department < 1) {
                throw ValidationException::withMessages(['approver_rule' => '当前发起人账号未归属任何启用部门，无法按「发起人所属部门负责人」解析审核人，请先为该账号配置部门或在流程配置中改用指定部门/指定人员。']);
            }
        } elseif ((is_int($value) || is_string($value)) && ctype_digit((string) $value)) {
            $department = (int) $value;
        } else {
            throw ValidationException::withMessages(['approver_rule' => '请指定负责人所属部门或选择发起人所属部门。']);
        }
        if (!$this->activeDepartment($department)) {
            throw ValidationException::withMessages(['approver_rule' => '负责人所属部门不存在或已停用。']);
        }
        return $this->departmentManagers($department);
    }

    public function snapshot(
        ApprovalTask $task, ApprovalTaskNode $node, array $rule, array $context,
        ?ApprovalBusinessObject $object = null, ?object $sourceRow = null,
    ): Collection {
        // 归属列不一定对外展示。仅在派单时从本次读取的原单补入，避免扩大条件上下文和业务快照的可见范围。
        if ($object && $sourceRow) {
            foreach ([$object->owner_column, $object->department_column] as $column) {
                if ($column && property_exists($sourceRow, $column)) $context[$column] = $sourceRow->{$column};
            }
        }
        $rows = $this->resolve($rule, $task, $context, $object);
        foreach ($rows as $row) ApprovalNodeAssignee::query()->updateOrCreate([
            'approval_task_node_id' => $node->id, 'user_id' => $row['user_id'],
        ], [
            'approval_task_id' => $task->id, 'user_name' => $row['user_name'],
            'source_type' => $row['source_type'], 'source_value' => $row['source_value'],
            'status' => 'PENDING', 'assigned_at' => now(),
        ]);
        return ApprovalNodeAssignee::query()->where('approval_task_node_id', $node->id)->get();
    }

    public function canAct(ApprovalTaskNode $node, int $userId, bool $super, bool $lock = false): bool
    {
        // 超级管理员可处理所有节点，分配快照只约束普通审核人。
        if ($super) return true;
        if ($lock) {
            return $node->assignees()->where('user_id', $userId)->where('status', 'PENDING')
                ->lockForUpdate()->first() !== null;
        }
        return $node->relationLoaded('assignees')
            ? $node->assignees->contains(fn ($row) => (int) $row->user_id === $userId && $row->status === 'PENDING')
            : $node->assignees()->where('user_id', $userId)->where('status', 'PENDING')->exists();
    }

    private function usersByRole(string $role): array
    {
        return DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('r.code', $role)->where('r.enabled', true)->pluck('ur.user_legacy_id')->map(fn ($id) => (int) $id)->all();
    }
    private function usersByDepartment(int $department): array
    {
        return DB::table('erp_department_users')->where('department_legacy_id', $department)->pluck('user_legacy_id')->map(fn ($id) => (int) $id)->all();
    }
    private function departmentManagers(int $department): array
    {
        if (!$department) return [];
        return DB::table('erp_department_users')->where('department_legacy_id', $department)
            ->where(fn ($q) => $q->where('is_principal', true)->orWhere('is_owner', true))->pluck('user_legacy_id')->map(fn ($id) => (int) $id)->all();
    }
    private function managersForUsers(array $users): array
    {
        $departments = DB::table('erp_department_users')->whereIn('user_legacy_id', $users)->pluck('department_legacy_id')->all();
        return collect($departments)->flatMap(fn ($department) => $this->departmentManagers((int) $department))->unique()->values()->all();
    }
    private function usersByPosition(string $position): array
    {
        if ($position === '') return [];
        return DB::table('erp_legacy_admin_users')->where('status', 'normal')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(legacy_payload, '$.position')) = ?", [$position])
            ->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
    }
}
