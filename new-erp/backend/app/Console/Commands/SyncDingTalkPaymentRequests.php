<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\DingTalk\PaymentRequestDingTalkSyncService;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SyncDingTalkPaymentRequests extends Command
{
    protected $signature = 'erp:payment-requests:sync-dingtalk {--days=7 : 近多少天（1 至 120）} {--dry-run : 仅预览，不导入}';

    protected $description = '将钉钉已完成且通过的报销及付款审批同步到已付款台账';

    public function handle(PaymentRequestDingTalkSyncService $payments): int
    {
        try {
            $result = $payments->sync(['days' => $this->option('days'), 'dry_run' => $this->option('dry-run')]);
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
