<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\DingTalk\PaymentRequestDingTalkSyncService;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SyncDingTalkPaymentRequests extends Command
{
    protected $signature = 'erp:payment-requests:sync-dingtalk {--days=7 : 近多少天（1 至 120）} {--dry-run : 仅预览，不导入}
                            {--stream-event : 仅供 Stream 通过标准输入传入单笔审批标识}';

    protected $description = '补拉钉钉报销及付款申请，按审批进度更新付款台账';

    public function handle(PaymentRequestDingTalkSyncService $payments): int
    {
        if ($this->option('stream-event')) {
            // 单笔详情与事务在独立进程执行，主连接不因网络慢、锁等待而错过心跳。
            // 仅用退出码传递处理结果，绝不输出财务数据或异常原文。
            if ($this->option('dry-run')) return self::INVALID;
            try {
                $event = json_decode(stream_get_contents(STDIN, 4096), true, flags: JSON_THROW_ON_ERROR);
                if (empty($event['id']) || empty($event['code']) || !is_int($event['version'] ?? null)) return self::INVALID;
                $item = $payments->syncSingleInstance($event['id'], $event['code'], 'stream', $event['version']);
                // 终态通知可能早于详情可见。通知仅决定是否请求重投，不能直接将申请标为已付。
                if (!empty($event['terminal']) && $item['target_status'] === 'pending_approval') return self::FAILURE;

                return self::SUCCESS;
            } catch (\Throwable) {
                return self::FAILURE;
            }
        }
        try {
            $result = $payments->sync(['days' => $this->option('days'), 'dry_run' => $this->option('dry-run')]);
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('钉钉审批同步失败，请检查配置和网络后重试。');

            return self::FAILURE;
        }
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
