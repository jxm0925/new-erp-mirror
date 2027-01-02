<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\DingTalk\DingTalkStreamService;
use Illuminate\Console\Command;
use Throwable;

final class RunDingTalkStream extends Command
{
    protected $signature = 'erp:dingtalk:stream {--once-check : 检查 HTTP 握手、TLS 建连和 PHP 事件处理函数后退出，不建立 WSS 会话}';

    protected $description = '订阅钉钉 Stream 事件，实时同步付款申请与通讯录入离职';

    public function handle(DingTalkStreamService $stream): int
    {
        try {
            if ($this->option('once-check')) {
                // TLS 探测完成即关闭，不升级到 WSS、不写在线心跳或触发补单。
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
