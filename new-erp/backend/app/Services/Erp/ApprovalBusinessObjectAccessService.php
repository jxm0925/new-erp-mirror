<?php

namespace App\Services\Erp;

use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalTask;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single runtime access gate for registered approval business objects.
 *
 * Button permissions answer "may the user use this approval entry".  This
 * gate additionally answers "may the user see/use this source record" and is
 * deliberately shared by source browsing, manual launch and public submit.
 */
class ApprovalBusinessObjectAccessService
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly ApprovalTaskApplicationService $tasks,
    ) {}

    public function canBrowse(ApprovalBusinessObject $object, object $user, array $permissionCodes, bool $isSuperAdmin): bool
    {
        if (!$this->hasViewPermission($object, $permissionCodes, $isSuperAdmin)) return false;
        if ($this->isCustomForm($object)) return true;
        $scope = $isSuperAdmin ? 'all' : $this->auth->dataScope($user);
        return $scope === 'all' || $this->scopeResolver($object, $scope) !== null;
    }

    public function assertCanBrowse(ApprovalBusinessObject $object, object $user, array $permissionCodes, bool $isSuperAdmin): void
    {
        $this->authorizedScope($object, $user, $permissionCodes, $isSuperAdmin);
    }

    /** 查看权限与实际查询使用同一次列检查，避免同一请求两次解析出不同范围。 */
    private function authorizedScope(ApprovalBusinessObject $object, object $user, array $permissionCodes, bool $isSuperAdmin): array
    {
        if (!$this->hasViewPermission($object, $permissionCodes, $isSuperAdmin)) {
            throw ValidationException::withMessages(['business_object' => '无权查看该审核来源业务对象。']);
        }
        if ($isSuperAdmin) return ['all', null];
        if ($this->isCustomForm($object)) return ['form', null];
        $scope = $this->auth->dataScope($user);
        if ($scope === 'all') return ['all', null];
        $resolver = $this->scopeResolver($object, $scope);
        if ($resolver === null) {
            throw ValidationException::withMessages(['business_object' => '该通用业务对象没有可靠的数据范围解析器，普通用户默认禁止访问。']);
        }
        return [$scope, $resolver];
    }

    public function applyVisibleScope(Builder $query, ApprovalBusinessObject $object, object $user, array $permissionCodes, bool $isSuperAdmin): Builder
    {
        [$scope, $resolver] = $this->authorizedScope($object, $user, $permissionCodes, $isSuperAdmin);
        if ($scope === 'all') return $query;
        if ($scope === 'form') return $this->applyFormScope($query, $user, $permissionCodes);
        [$field, $valueType] = $resolver;
        if ($valueType === 'user_id') {
            $ids = $scope === 'department' ? $this->auth->departmentUserIds($user) : [(int) $user->legacy_id];
            // 有些原单将 ID 存入字符列，绑定数字会让 MySQL 将 "1abc" 与 1 视作相同。
            return $query->whereIn($field, array_map('strval', $ids));
        }
        if ($valueType === 'username') {
            $names = $scope === 'self' ? [$user->username ?? null] : DB::table('erp_legacy_admin_users')
                ->whereIn('legacy_id', $this->auth->departmentUserIds($user))->pluck('username')->all();
            // 管理员可明确把整数列解释为纯数字账号，不能让 MySQL 将 admin、1abc 匹配到 0、1。
            if ($field === $object->owner_column && $object->owner_column_type === 'username') {
                $field = DB::raw('CAST('.$query->getGrammar()->wrap($field).' AS CHAR)');
            }
            return $query->whereIn($field, array_filter($names, fn ($name) => trim((string) $name) !== ''));
        }
        if ($valueType === 'department_id') {
            $departmentIds = DB::table('erp_department_users')->where('user_legacy_id', $user->legacy_id)->pluck('department_legacy_id')->all();
            return $query->whereIn($field, $departmentIds);
        }
        return $query->whereRaw('1 = 0');
    }

    public function assertCanAccessRecord(ApprovalBusinessObject $object, int $businessId, object $user, array $permissionCodes, bool $isSuperAdmin): void
    {
        $query = DB::table($object->source_table)->where($object->primary_key, $businessId);
        $this->applyVisibleScope($query, $object, $user, $permissionCodes, $isSuperAdmin);
        if (!$query->exists()) {
            throw ValidationException::withMessages(['business_id' => '业务记录不存在，或当前账号无权访问该记录。']);
        }
    }

    public function assertRecordExists(ApprovalBusinessObject $object, int $businessId): void
    {
        if (!DB::table($object->source_table)->where($object->primary_key, $businessId)->exists()) {
            throw ValidationException::withMessages(['business_id' => '在流程配置的业务数据表中找不到该业务记录。']);
        }
    }

    private function hasViewPermission(ApprovalBusinessObject $object, array $permissionCodes, bool $isSuperAdmin): bool
    {
        if ($isSuperAdmin) return true;
        if ($this->isCustomForm($object)) {
            return (bool) array_intersect(['approval.form.submit', 'approval.task.submit', 'approval.task.view'], $permissionCodes);
        }
        $permission = trim((string) $object->view_permission_code);
        return $permission !== '' && in_array($permission, $permissionCodes, true);
    }

    private function isCustomForm(ApprovalBusinessObject $object): bool
    {
        return $object->object_code === 'CUSTOM_FORM_SUBMISSION'
            && $object->source_table === 'erp_approval_form_submissions' && $object->primary_key === 'id';
    }

    private function applyFormScope(Builder $query, object $user, array $permissionCodes): Builder
    {
        $userId = (int) $user->legacy_id;
        // 刚提交时还没有任务，先按提交人授权。通用部门/全局数据范围不能放开其他人的申请正文。
        return $query->where(function (Builder $scope) use ($user, $userId, $permissionCodes) {
            $scope->where('submitted_by', $userId);
            if (!in_array('approval.task.view', $permissionCodes, true)) return;
            $visible = ApprovalTask::query()->where('business_object_code', 'CUSTOM_FORM_SUBMISSION');
            if (!in_array('approval.all', $permissionCodes, true)) {
                $todo = $this->tasks->actionableQuery($user, $permissionCodes, false)->select('id');
                $visible->where(fn ($task) => $task->where('initiator_id', $userId)
                    ->orWhereIn('id', $todo)
                    ->orWhereHas('nodes', fn ($node) => $node->where('decided_by', $userId))
                    ->orWhereHas('nodes.decisions', fn ($decision) => $decision->where('approver_id', $userId))
                    ->orWhereHas('assignees', fn ($assignee) => $assignee->where('user_id', $userId)->where('status', 'TRANSFERRED')));
            }
            $scope->orWhereIn('id', $visible->select('business_id'));
        });
    }

    public static function inferOwnerColumnType(string $dataType): ?string
    {
        return match (strtolower($dataType)) {
            'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint' => 'user_id',
            'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext' => 'username',
            default => null,
        };
    }

    /** @return array{0:string,1:string}|null */
    private function scopeResolver(ApprovalBusinessObject $object, ?string $scope = null): ?array
    {
        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $object->source_table)
            ->get(['COLUMN_NAME', 'DATA_TYPE'])->keyBy('COLUMN_NAME');

        $owner = (string) $object->owner_column;
        $department = (string) $object->department_column;
        $hasDepartment = $department !== '' && $columns->has($department);
        if ($scope === 'department' && $hasDepartment) return [$department, 'department_id'];
        if ($owner !== '' && $columns->has($owner)) {
            $type = $object->owner_column_type ?: self::inferOwnerColumnType($columns->get($owner)->DATA_TYPE);
            if (in_array($type, ['user_id', 'username'], true)) return [$owner, $type];
        }
        // 仅本人必须定位到具体人员，不能因归属列未配置或失效就放宽为同部门可见。
        foreach (['owner_legacy_id', 'sales_user_legacy_id', 'created_by_legacy_id', 'user_legacy_id', 'submitted_by_legacy_id'] as $field) {
            if ($columns->has($field)) return [$field, 'user_id'];
        }
        foreach (['submitted_by', 'created_by'] as $field) {
            if (!$columns->has($field)) continue;
            return [$field, self::inferOwnerColumnType($columns->get($field)->DATA_TYPE) ?? 'username'];
        }
        if ($columns->has('owner_username')) return ['owner_username', 'username'];
        if ($scope !== null && $scope !== 'department') return null;
        if ($hasDepartment) return [$department, 'department_id'];
        foreach (['owner_department_legacy_id', 'department_legacy_id', 'department_id'] as $field) {
            if ($columns->has($field)) return [$field, 'department_id'];
        }
        return null;
    }
}
