<?php

namespace App\Services\Erp\Crm;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class CrmDepartmentScope
{
    /** 业务线沿用 Query Builder 的 JSON 字符串，其余档案采用模型数组。 */
    public static function ids(array|string|null $value): array
    {
        if (is_string($value)) $value = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        $ids = array_values(array_unique(array_map('intval', $value ?? [])));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** 列表、候选和写入共用同一条件。没有所属部门的记录只能新选通用项。 */
    public static function constrain(Builder|QueryBuilder $query, ?int $departmentLegacyId): void
    {
        self::constrainMany($query, $departmentLegacyId === null ? [] : [$departmentLegacyId]);
    }

    public static function constrainMany(Builder|QueryBuilder $query, array $departmentLegacyIds): void
    {
        $templates = app(CrmStageTemplateService::class);
        $path = [];
        foreach (self::ids($departmentLegacyIds) as $departmentId) {
            foreach ($templates->departmentPath($departmentId) as $id) $path[$id] = $id;
        }
        $query->where(function ($scope) use ($path) {
            $scope->whereNull('department_legacy_ids')->orWhereJsonLength('department_legacy_ids', 0);
            foreach ($path as $id) {
                $scope->orWhereJsonContains('department_legacy_ids', $id);
            }
        });
    }

    /** 工作台只取本人归属，看板还可合入已按各模块权限筛过的记录部门。 */
    public static function activeForUser(int $userId, array $recordDepartmentIds = []): array
    {
        $memberships = DB::table('erp_department_users')->where('user_legacy_id', $userId)->select('department_legacy_id');
        $today = today()->toDateString();
        $sales = DB::table('erp_business_staff')->where('user_legacy_id', $userId)
            ->where('staff_type', 'sales')->where('status', 'enabled')
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->select('department_legacy_id');

        return DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')
            ->where(fn ($q) => $q->whereIn('legacy_id', $memberships)->orWhereIn('legacy_id', $sales)
                ->orWhereIn('legacy_id', $recordDepartmentIds))
            ->orderBy('legacy_id')->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function validateNewBindings(array $ids, array|string|null $current): void
    {
        // 只校验增量，避免历史部门停用后连备注也无法修改。共享锁保证保存期间新增部门仍然有效。
        $added = array_diff($ids, self::ids($current));
        if (! $added) return;
        $active = DB::table('erp_departments')->whereIn('legacy_id', $added)->whereNull('deleted_at')
            ->where('status', 'normal')->orderBy('legacy_id')->sharedLock()->pluck('legacy_id');
        abort_unless($active->count() === count($added), 422, '新绑定部门不存在、已删除或已停用。');
    }
}
