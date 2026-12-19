<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\Crm\CrmStaffProfileAiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

final class RefreshStaffTagSuggestions extends Command
{
    protected $signature = 'crm:refresh-staff-tag-suggestions {--user= : 销售员工 ID} {--days=90 : 统计天数} {--limit=50 : 本次最多刷新人数}';

    protected $description = '按在职销售的业务事实刷新待确认的能力标签建议';

    public function handle(CrmStaffProfileAiService $service): int
    {
        $user = $this->option('user');
        $days = $this->option('days');
        $limit = $this->option('limit');
        $rules = ['user' => 'nullable|integer|min:1', 'days' => 'required|integer|between:1,365', 'limit' => 'required|integer|min:1'];
        // 显式传了 --user 却漏填 ID 时不能退回全员刷新。
        if (Validator::make(compact('user', 'days', 'limit'), $rules)->fails()
            || ($this->input->hasParameterOption('--user') && !$user)) {
            $this->error('请提供有效的销售员工 ID、1 至 365 天的窗口和正整数人数上限。');
            return self::INVALID;
        }

        $result = $service->refreshScheduled($user === null ? null : (int) $user, (int) $days, (int) $limit);
        if ($user !== null && !array_sum($result)) {
            $this->error('指定员工不是在职有效销售。');
            return self::FAILURE;
        }
        $this->info("成功 {$result['success']} 人，跳过 {$result['skipped']} 人，失败 {$result['failed']} 人，余下 {$result['remaining']} 人。");
        return $result['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
