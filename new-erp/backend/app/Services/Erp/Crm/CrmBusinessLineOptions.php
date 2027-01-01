<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\BusinessLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CrmBusinessLineOptions
{
    public static function catalog(): array
    {
        return BusinessLine::query()->enabled()->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'department_legacy_ids', 'status'])
            ->map(fn (BusinessLine $line) => [
                'id' => (int) $line->id, 'code' => $line->code, 'name' => $line->name,
                'department_legacy_ids' => CrmDepartmentScope::ids($line->department_legacy_ids), 'status' => $line->status,
            ])->all();
    }

    public static function assertSelectable(array|string|null $values, ?int $departmentLegacyId, array|string|null $current = null): array|string|null
    {
        $names = self::normalize((array) $values);
        // 多选时只放行原有部分，防止夹带新的停用或跨部门选项；商机的单选沿用相同判断。
        $added = array_diff($names, self::normalize((array) $current));
        if ($added) {
            $allowed = BusinessLine::query()->enabledForDepartment($departmentLegacyId)
                ->whereIn('name', $added)->orderBy('id')->sharedLock()->pluck('name')->all();
            abort_if(array_diff($added, $allowed), 422, '请选择当前部门适用且启用的业务线。');
        }

        return is_array($values) ? $names : ($names[0] ?? null);
    }

    public static function enabledForDepartments(?array $departmentIds): Builder
    {
        $query = BusinessLine::query()->enabled();
        if ($departmentIds !== null) CrmDepartmentScope::constrainMany($query, $departmentIds);
        return $query;
    }

    /** 调用者先限定可见范围；这里只读取必要列，不扩大客户、线索或商机权限。 */
    public static function forVisibleRecords(?Builder $customers = null, ?Builder $leads = null, ?Builder $opportunities = null, ?array $departmentIds = null): array
    {
        $history = [];
        foreach ([[$customers, 'business_lines'], [$leads, 'customer_business_lines']] as [$query, $field]) {
            if (!$query) continue;
            $column = $query->qualifyColumn($field);
            // MySQL 8.0.12 的 JSON_TABLE 不安全处理 JSON null；整列去重后解数组也避免截断历史长名称。
            $arrays = (clone $query)->reorder()->select(DB::raw("CAST($column AS BINARY) AS line_values"))
                ->whereNotNull($column)->whereRaw("JSON_LENGTH($column) > 0")->distinct()->toBase()->pluck('line_values');
            foreach ($arrays as $raw) {
                $names = json_decode($raw);
                if (is_array($names)) self::append($history, $names);
            }
        }
        if ($opportunities) {
            $column = $opportunities->qualifyColumn('business_line');
            self::append($history, (clone $opportunities)->reorder()->select(DB::raw("CAST($column AS BINARY) AS line_name"))
                ->whereNotNull($column)->distinct()->toBase()->pluck('line_name')->all());
        }
        return self::withHistory($history, $departmentIds);
    }

    /** 已由可见范围查询批量取得的业务线候选，沿用同一排序和去重规则。 */
    public static function withHistory(array $history, ?array $departmentIds = null): array
    {
        $history = self::normalize($history);
        sort($history, SORT_STRING);
        $options = [];
        self::append($options, self::enabledForDepartments($departmentIds)->orderBy('sort_order')->orderBy('id')->pluck('name')->all());
        self::append($options, $history);
        return array_values($options);
    }

    public static function normalize(array $names): array
    {
        $options = [];
        self::append($options, $names);
        return array_values($options);
    }

    private static function append(array &$options, array $names): void
    {
        foreach ($names as $name) {
            if (!is_string($name)) continue;
            $name = trim($name);
            if ($name !== '') $options[$name] = $name;
        }
    }
}
