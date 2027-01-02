<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\DingTalk\DingTalkStreamService;
use Illuminate\Console\Command;
use Throwable;

final class RunDingTalkStream extends Command
{
    protected $signature = 'erp:dingtalk:stream {--once-check : 仅测试调用 /v1.0/gateway/connections/open 握手并打印状态后退出}';

    protected $description = '订阅钉钉 Stream 事件，实时同步付款申请与通讯录入离职';

    public function handle(DingTalkStreamService $stream): int
    {
        try {
            if ($this->option('once-check')) {
                // 只申请握手票据，不建 WSS、写在线心跳或触发补单。
                [$ok, $message] = $stream->check();
                $ok ? $this->info($message) : $this->error($message);

                return $ok ? self::SUCCESS : self::FAILURE;
            }
            $stream->run();

            return self::SUCCESS;
        } catch (Throwable) {
            // HTTP 异常可能含请求体，WebSocket 异常可能含 ticket。禁止透传异常链。
            $this->error('钉钉 Stream 启动失败，请检查应用凭据、网络及 TLS 证书配置。');

            return self::FAILURE;
        }
    }
}
