<?php

namespace App\Services\Erp\Crm;

use Illuminate\Support\Facades\DB;

final class CrmBusinessLineReferences
{
    /** 调用方已锁定业务线。引用按名称保存，停用、丢单与历史记录同样要保护。 */
    public function exists(object $line): bool
    {
        if ($this->referencesName($line->name)) return true;

        // 改名不会重写历史单据。按本行 ID 找曾用名，不能把字典自身的审计记录当作业务引用。
        $previous = DB::table('erp_operation_logs')->where('module', 'business_line')
            ->where('target_type', 'erp_business_lines')->where('target_id', $line->id)->where('action', 'update')
            ->selectRaw("DISTINCT JSON_UNQUOTE(JSON_EXTRACT(old_snapshot, '$.name')) AS previous_name")->pluck('previous_name');
        foreach ($previous as $name) {
            if ($name !== null && $name !== $line->name && $this->referencesName($name)) return true;
        }

        return false;
    }

    private function referencesName(string $name): bool
    {
        if (DB::table('erp_crm_opportunities')->whereRaw('CAST(business_line AS BINARY) = ?', [$name])->exists()
            || DB::table('erp_crm_leads')->whereJsonContains('customer_business_lines', $name)->exists()
            || DB::table('erp_sales_customers')->whereJsonContains('business_lines', $name)->exists()
            || DB::table('erp_crm_saved_views')->whereJsonContains('configuration->filters->business_line', $name)->exists()
            || DB::table('erp_crm_staff_profiles')->whereJsonContains('tags->businesses', $name)->exists()) {
            return true;
        }

        // 日报各版正文与分析的字段布局不同，精确匹配完整字符串，避免名称里的 % 和 _ 变成通配符。
        $pattern = strtr($name, ['|' => '||', '%' => '|%', '_' => '|_']);
        if (DB::table('erp_crm_daily_reports')
            ->whereRaw("JSON_SEARCH(body, 'one', ?, '|') IS NOT NULL OR JSON_SEARCH(analysis, 'one', ?, '|') IS NOT NULL", [$pattern, $pattern])
            ->exists()) {
            return true;
        }

        // 商机可能内嵌转入时的线索。只取业务线字段，避免备注、客户名或字典自身的维护日志误拦删除。
        foreach ([
            'erp_crm_opportunities' => ['source_snapshot'],
            'erp_crm_lead_logs' => ['before_snapshot', 'after_snapshot'],
            'erp_crm_customer_logs' => ['before_snapshot', 'after_snapshot'],
            'erp_crm_opportunity_stage_logs' => ['before_snapshot', 'after_snapshot'],
            'erp_sales_orders' => ['crm_snapshot', 'customer_snapshot'],
        ] as $table => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->orWhereRaw("JSON_CONTAINS(JSON_EXTRACT($column, '$**.business_line', '$**.business_lines', '$**.customer_business_lines'), JSON_QUOTE(?))", [$name]);
            }
            if ($query->exists()) return true;
        }

        // 保存的视图及销售画像可以被修改或删除，旧值仍在审计快照中。
        return DB::table('erp_operation_logs')->whereIn('target_type', ['crm_saved_view', 'crm_staff_profile'])
            ->where(function ($query) use ($name) {
                foreach (['old_snapshot', 'new_snapshot'] as $column) {
                    $query->orWhereJsonContains($column.'->configuration->filters->business_line', $name)
                        ->orWhereJsonContains($column.'->tags->businesses', $name);
                }
            })->exists();
    }
}
