<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\DingTalk\DingTalkOrgSyncService;
use Illuminate\Console\Command;
use Throwable;

final class SyncDingTalkOrgEvent extends Command
{
    protected $signature = 'erp:dingtalk:sync-org-event {--stream-event : 仅供 Stream 通过标准输入传入通讯录事件}';

    protected $description = '处理钉钉 Stream 通讯录入职和离职事件';

    public function handle(DingTalkOrgSyncService $sync): int
    {
        if (!$this->option('stream-event')) return self::FAILURE;

        try {
            // 为最多 50 个 128 字符的标识预留 JSON 转义空间。标识只走 STDIN，命令行和输出均不携带人员数据。
            $event = json_decode(stream_get_contents(STDIN, 98304), true, flags: JSON_THROW_ON_ERROR);
            if (!in_array($event['event_type'] ?? null, ['user_add_org', 'user_leave_org'], true)
                || !is_array($event['user_ids'] ?? null) || !array_is_list($event['user_ids']) || !$event['user_ids']
                || !is_int($event['version'] ?? null) || $event['version'] < 0) {
                return self::FAILURE;
            }
            $sync->handleStreamEvent($event['event_type'], $event['user_ids'], $event['version']);

            return self::SUCCESS;
        } catch (Throwable) {
            // 网络、鉴权和事务异常都交由主进程请求重投，不透传上游响应或异常原文。
            return self::FAILURE;
        }
    }
}
