<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\Attendance\AttendanceSyncAndEvaluateService;
use App\Services\Erp\AuthContextService;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SyncDingTalkAttendance extends Command
{
    protected $signature = 'erp:attendance:sync-dingtalk {--days=7 : 同步最近的自然日数（1 至 31）}';

    protected $description = '同步在职员工钉钉打卡、加班和五类审批，按排班结算补休';

    public function handle(AttendanceSyncAndEvaluateService $service): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
        if (!$days) {
            $this->error('天数必须为 1 至 31 的整数。');

            return self::INVALID;
        }
        // 定时同步同样经过在职状态、按钮和数据范围校验，不制造虚拟超级管理员。
        $actor = AuthContextService::scheduledAdministrator();
        if (!$actor) {
            $this->error('缺少用于定时同步的管理员账号。');

            return self::FAILURE;
        }
        $today = today('Asia/Shanghai');
        try {
            $result = $service->syncRange($today->copy()->subDays($days - 1)->toDateString(),
                $today->toDateString(), null, $actor, ['scheduled' => true]);
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('同步 %d 位员工、%d 条日考勤、%d 张审批。', $result['employee_count'],
            $result['daily_count'], $result['approval_count']));
        foreach ($result['warnings'] as $warning) $this->warn($warning);

        return self::SUCCESS;
    }
}
