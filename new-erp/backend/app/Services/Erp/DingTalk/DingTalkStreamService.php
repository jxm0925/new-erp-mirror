<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use GuzzleHttp\Psr7\{HttpFactory, Message, Uri};
use Illuminate\Support\Facades\{Cache, Http, Log};
use Ratchet\RFC6455\Handshake\ClientNegotiator;
use Ratchet\RFC6455\Messaging\{CloseFrameChecker, Frame, FrameInterface, MessageBuffer, MessageInterface};
use React\EventLoop\{Loop, TimerInterface};
use React\Socket\{ConnectionInterface, Connector};
use Symfony\Component\Process\Process;
use Throwable;

final class DingTalkStreamService
{
    private const OPEN = 'https://api.dingtalk.com/v1.0/gateway/connections/open';
    private const BACKOFF = [2, 5, 10, 30];
    private const STATUS_KEY = 'erp:dingtalk:stream:status';
    private const PAYMENT_COMMAND = 'erp:payment-requests:sync-dingtalk';
    private const ORG_COMMAND = 'erp:dingtalk:sync-org-event';

    private ?ConnectionInterface $socket = null;
    private ?MessageBuffer $frames = null;
    private ?TimerInterface $retry = null;
    private ?TimerInterface $upgradeTimeout = null;
    private ?int $version = null;
    private ?int $statusVersion = null;
    private int $attempt = 0;
    private int $generation = 0;
    private int $lastFrame = 0;
    private array $status = [];
    private int $workers = 0;
    private bool $pulling = false;
    private bool $pullAgain = false;

    public function __construct(private readonly DingTalkConfigService $config) {}

    public function check(): array
    {
        $credentials = $this->config->runtimeCredentials();
        if (!$credentials) return [false, '钉钉企业应用未启用或未配置凭据。'];

        [$endpoint, $message] = $this->open($credentials);

        return [$endpoint !== null, $message];
    }

    /** 仅将本地生成的状态文案用于命令、缓存和日志，禁止透传响应正文或含 ticket 的地址。 */
    private function open(#[\SensitiveParameter] array $credentials): array
    {
        try {
            $response = Http::asJson()->acceptJson()->withoutRedirecting()
                ->withOptions(['verify' => config('filesystems.disks.oss.ca_cert') ?: true, 'proxy' => ''])
                ->timeout($credentials['timeout'])->post(self::OPEN, [
                    'clientId' => $credentials['client_id'], 'clientSecret' => $credentials['client_secret'],
                    'subscriptions' => [['type' => 'EVENT', 'topic' => '*']],
                    'ua' => 'jiantan-erp-stream/1.0', 'localIp' => '127.0.0.1',
                ]);
            if (!$response->successful()) return [null, '钉钉网关拒绝握手，HTTP '.$response->status().'。'];
            $endpoint = new Uri((string) $response->json('endpoint'));
            $ticket = $response->json('ticket');
            if ($endpoint->getScheme() !== 'wss' || !$endpoint->getHost() || $endpoint->getUserInfo() !== ''
                || !is_string($ticket) || trim($ticket) === '') {
                return [null, '钉钉网关未返回有效的 WSS 地址和票据。'];
            }

            $this->config->markConnectionVerified($credentials['connection_version'], '钉钉 Stream 网关握手成功。');

            return [$endpoint->withQuery('ticket='.urlencode($ticket)), '钉钉 Stream 握手成功，HTTP '.$response->status().'，已收到 WSS 地址和票据。'];
        } catch (Throwable) {
            return [null, '钉钉网关握手异常，请检查网络及 CA 证书。'];
        }
    }

    public function run(): void
    {
        $this->status = [
            'connected' => false, 'pid' => getmypid(), 'started_at' => now()->toDateTimeString(),
            'last_heartbeat_at' => null, 'last_event_at' => null, 'last_event_summary' => null,
            'last_error' => null, 'events_processed' => 0,
        ];
        Loop::addPeriodicTimer(15, $this->tick(...));
        $this->tick();
        Loop::run();
    }

    private function tick(): void
    {
        try {
            $credentials = $this->config->runtimeCredentials();
            if (!$credentials) {
                $this->close();
                $this->attempt = 0;
                $this->status['last_error'] = '钉钉应用未启用或未配置凭据，等待启用。';
            } else {
                // 作息、模板和财务配置独立变更，不应导致正常连接反复断线、补拉。
                if ($this->statusVersion !== $credentials['connection_version']) {
                    $this->close();
                    // 即使换钥发生在断线退避期间，也不能用新企业版本发布旧企业的事件摘要。
                    $this->statusVersion = $credentials['connection_version'];
                    $this->status['last_event_at'] = $this->status['last_event_summary'] = null;
                    $this->status['events_processed'] = 0;
                    $this->status['last_error'] = null;
                    $this->attempt = 0;
                }
                if (!$this->retry && $this->version === null) {
                    $this->connect($credentials);
                } elseif ($this->frames) {
                    if (time() - $this->lastFrame >= 45) {
                        $this->reconnect('钉钉 Stream 心跳超时。');
                    } else {
                        $this->frames->sendFrame(new Frame('', true, Frame::OP_PING));
                    }
                }
            }
            $this->heartbeat();
        } catch (Throwable) {
            $this->reconnect('钉钉 Stream 配置读取或连接异常。');
        }
    }

    private function connect(#[\SensitiveParameter] array $credentials): void
    {
        [$endpoint, $message] = $this->open($credentials);
        if (!$endpoint) {
            $this->reconnect($message);
            return;
        }
        $this->version = $credentials['connection_version'];
        $generation = ++$this->generation;
        $timeout = $credentials['timeout'];
        $tls = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $endpoint->getHost()];
        if ($ca = config('filesystems.disks.oss.ca_cert')) $tls['cafile'] = $ca;
        $connector = new Connector(['tls' => $tls, 'timeout' => $timeout]);
        $connector->connect('tls://'.$endpoint->getHost().':'.($endpoint->getPort() ?? 443))->then(
            function (ConnectionInterface $socket) use ($generation, $endpoint, $timeout): void {
                if ($generation !== $this->generation) {
                    $socket->close();
                    return;
                }
                try {
                    $this->upgrade($socket, $endpoint, $timeout);
                } catch (Throwable) {
                    $this->reconnect('钉钉 Stream 升级请求失败。');
                }
            },
            function () use ($generation): void {
                if ($generation === $this->generation) $this->reconnect('钉钉 Stream TLS 连接失败。');
            }
        );
    }

    private function upgrade(ConnectionInterface $socket, #[\SensitiveParameter] Uri $endpoint, int $timeout): void
    {
        $this->socket = $socket;
        $negotiator = new ClientNegotiator(new HttpFactory());
        $request = $negotiator->generateRequest($endpoint);
        $handshake = '';
        $this->upgradeTimeout = Loop::addTimer($timeout, function () use ($socket): void {
            if ($this->socket === $socket) $this->reconnect('钉钉 Stream 升级超时。');
        });
        $socket->on('error', function () use ($socket): void {
            if ($this->socket === $socket) $this->reconnect('钉钉 Stream 网络异常。');
        });
        $socket->on('close', function () use ($socket): void {
            if ($this->socket === $socket) $this->reconnect('钉钉 Stream 连接已关闭。');
        });
        $socket->on('data', function (string $chunk) use ($socket, &$handshake, $request, $negotiator): void {
            if ($this->socket !== $socket) return;
            try {
                if (!$this->frames) {
                    // TLS 分片与 WebSocket 帧边界无关。收到完整 101 后仍须处理同一包里的首帧。
                    $handshake .= $chunk;
                    $end = strpos($handshake, "\r\n\r\n");
                    if (($end === false ? strlen($handshake) : $end) > 16384) {
                        $this->reconnect('钉钉 Stream 响应头过长。');
                        return;
                    }
                    if ($end === false) return;
                    $response = Message::parseResponse(substr($handshake, 0, $end + 4));
                    if (!$negotiator->validateResponse($request, $response)) {
                        $this->reconnect('钉钉 Stream 升级校验失败。');
                        return;
                    }
                    $chunk = substr($handshake, $end + 4);
                    $handshake = '';
                    $this->connected($socket);
                }
                if ($chunk !== '') $this->frames->onData($chunk);
            } catch (Throwable) {
                $this->reconnect('钉钉 Stream 数据帧处理失败。');
            }
        });
        $socket->write(Message::toString($request));
    }

    private function connected(ConnectionInterface $socket): void
    {
        Loop::cancelTimer($this->upgradeTimeout);
        $this->upgradeTimeout = null;
        // 客户端接收未掩码帧；Ratchet 在 expectMask=false 时给所有发出的数据帧和控制帧加掩码。
        $this->frames = new MessageBuffer(
            new CloseFrameChecker(),
            function (MessageInterface $message) use ($socket): void {
                if ($this->socket !== $socket) return;
                $this->lastFrame = time();
                $this->receive(json_decode($message->getPayload(), true, flags: JSON_THROW_ON_ERROR));
            },
            function (FrameInterface $frame) use ($socket): void {
                if ($this->socket !== $socket) return;
                $this->lastFrame = time();
                if ($frame->getOpcode() === Frame::OP_PING) {
                    $this->frames->sendFrame(new Frame($frame->getPayload(), true, Frame::OP_PONG));
                } elseif ($frame->getOpcode() === Frame::OP_CLOSE) {
                    $this->reconnect(null, $frame->getPayload());
                }
            },
            expectMask: false, maxMessagePayloadSize: 4194304, maxFramePayloadSize: 4194304,
            sender: static fn (string $bytes) => $socket->write($bytes),
        );
        $this->lastFrame = time();
        $this->attempt = 0;
        $this->status['connected'] = true;
        $this->status['last_error'] = null;
        $this->heartbeat();
        $this->catchUp();
    }

    private function receive(array $message): void
    {
        $headers = $message['headers'] ?? [];
        $mid = (string) ($headers['messageId'] ?? '');
        $data = $message['data'] ?? '';
        if (($message['type'] ?? '') === 'SYSTEM') {
            if (($headers['topic'] ?? '') === 'ping') {
                $this->ack($mid, $data);
                $this->heartbeat();
            } elseif (($headers['topic'] ?? '') === 'disconnect') {
                $this->reconnect();
            }
            return;
        }
        if (($message['type'] ?? '') !== 'EVENT') return;

        $this->status['last_event_at'] = now()->toDateTimeString();
        $eventType = $headers['eventType'] ?? '';
        if (in_array($eventType, ['user_add_org', 'user_leave_org'], true)) {
            $this->receiveOrgEvent($mid, $eventType, $data);
            return;
        }
        if ($eventType !== 'bpms_instance_change') {
            $this->status['last_event_summary'] = '其他企业事件';
            $this->finishEvent($mid, true);
            return;
        }

        $event = is_string($data) ? json_decode($data, true) : $data;
        $id = trim((string) ($event['processInstanceId'] ?? ''));
        $code = trim((string) ($event['processCode'] ?? ''));
        // 事件仅作通知。状态、金额、收款信息全部来自按实例 ID 重读的钉钉详情。
        $type = strtolower((string) ($event['type'] ?? ''));
        $this->status['last_event_summary'] = match ($type) {
            'start' => '审批已发起',
            'finish' => match (strtolower((string) ($event['result'] ?? ''))) {
                'agree' => '审批已通过',
                'refuse', 'refused' => '审批已驳回',
                default => '审批已结束',
            },
            'terminate' => '审批已撤销',
            default => '审批进度变更',
        };
        if ($id === '' || $code === '' || strlen($id) > 128 || strlen($code) > 128) {
            $this->finishEvent($mid, false);
            return;
        }
        try {
            $selected = $this->config->acceptsPaymentEvent($code, $this->version);
        } catch (Throwable) {
            $this->finishEvent($mid, false);
            return;
        }
        if (!$selected) {
            $this->finishEvent($mid, true);
            return;
        }
        $this->dispatchEvent($mid, self::PAYMENT_COMMAND, [
            'id' => $id, 'code' => $code, 'version' => $this->version,
            'terminal' => in_array($type, ['finish', 'terminate', 'cancel', 'delete'], true),
        ]);
    }

    private function receiveOrgEvent(string $mid, string $eventType, mixed $data): void
    {
        $this->status['last_event_summary'] = $eventType === 'user_add_org' ? '通讯录入职同步' : '通讯录离职同步';
        try {
            $event = is_string($data) ? json_decode($data, true, flags: JSON_THROW_ON_ERROR) : $data;
            $ids = DingTalkOrgSyncService::normalizeUserIds($event['UserId'] ?? $event['userId'] ?? $event['userIds'] ?? []);
            $enabled = $this->config->acceptsOrgEvent($eventType, $this->version);
        } catch (Throwable) {
            $this->finishEvent($mid, false);
            return;
        }
        if (!$enabled) {
            $this->status['last_event_summary'] = '通讯录变更（自动同步未开启）';
            $this->finishEvent($mid, true);
            return;
        }
        $this->dispatchEvent($mid, self::ORG_COMMAND, [
            'event_type' => $eventType, 'user_ids' => $ids, 'version' => $this->version,
        ]);
    }

    private function dispatchEvent(string $mid, string $command, array $event): void
    {
        // 付款和通讯录共用并发额度。事务提交前不回 SUCCESS，旧连接的处理结果不能确认新连接上的消息。
        if ($this->workers >= 4) {
            $this->finishEvent($mid, false);
            return;
        }
        $generation = $this->generation;
        $this->workers++;
        $this->dispatch($command, $event, function (bool $ok) use ($mid, $generation): void {
            $this->workers--;
            if ($generation !== $this->generation) return;
            try {
                $this->finishEvent($mid, $ok);
            } catch (Throwable) {
                $this->reconnect('钉钉 Stream 事件确认失败。');
            }
        });
    }

    private function finishEvent(string $mid, bool $ok): void
    {
        $this->ack($mid, $ok ? '{"status":"SUCCESS","message":"ok"}' : '{"status":"LATER","message":"retry"}');
        if ($ok) $this->status['events_processed']++;
        else $this->failure('钉钉事件暂未处理完成，已请求重投。');
        $this->heartbeat();
    }

    private function ack(string $mid, mixed $data): void
    {
        $this->frames?->sendMessage(json_encode([
            'code' => 200, 'headers' => ['contentType' => 'application/json', 'messageId' => $mid],
            'message' => 'OK', 'data' => $data,
        ], JSON_THROW_ON_ERROR));
    }

    private function catchUp(): void
    {
        try {
            if (!$this->status['connected'] || !$this->config->paymentSyncConfig()['payment_sync']['enabled']) return;
            if ($this->pulling) {
                $this->pullAgain = true;
                return;
            }
            $this->pulling = true;
            $generation = $this->generation;
            $this->dispatch(self::PAYMENT_COMMAND, null, function (bool $ok) use ($generation): void {
                $this->pulling = false;
                if (!$ok && $generation === $this->generation) $this->failure('钉钉重连补拉失败，请核对同步配置或手动补拉。');
                if ($this->pullAgain) {
                    $this->pullAgain = false;
                    $this->catchUp();
                }
            });
        } catch (Throwable) {
            $this->failure('钉钉补拉配置读取失败。');
        }
    }

    /** 使用项目已有的 Symfony Process，避免同步 HTTP 请求阻塞 React 心跳。子进程只读标准输入中的标识。 */
    private function dispatch(string $command, ?array $event, callable $done): void
    {
        try {
            $process = new Process([
                PHP_BINARY, base_path('artisan'), $command,
                $event ? '--stream-event' : '--days=1', '--no-interaction',
            ], base_path(), null, $event ? json_encode($event, JSON_THROW_ON_ERROR) : null, $event ? 120 : 600);
            $process->disableOutput()->start();
        } catch (Throwable) {
            $done(false);
            return;
        }

        Loop::addPeriodicTimer(0.1, static function (TimerInterface $timer) use ($process, $done): void {
            try {
                $process->checkTimeout();
                if ($process->isRunning()) return;
                $ok = $process->isSuccessful();
            } catch (Throwable) {
                $ok = false;
            }
            Loop::cancelTimer($timer);
            $done($ok);
        });
    }

    private function reconnect(?string $error = null, ?string $closePayload = null): void
    {
        if ($this->retry) return;
        $this->close($closePayload);
        if ($error !== null) $this->failure($error);
        $this->heartbeat();
        $delay = self::BACKOFF[min($this->attempt++, count(self::BACKOFF) - 1)];
        $this->retry = Loop::addTimer($delay, function (): void {
            $this->retry = null;
            $this->tick();
        });
    }

    private function close(?string $payload = null): void
    {
        // 先作废旧回调再关闭底层连接，避免 close/error 双触发或旧任务 ACK 写入新企业连接。
        $this->generation++;
        if ($this->retry) Loop::cancelTimer($this->retry);
        if ($this->upgradeTimeout) Loop::cancelTimer($this->upgradeTimeout);
        $this->retry = $this->upgradeTimeout = null;
        $socket = $this->socket;
        $frames = $this->frames;
        $this->socket = $this->frames = $this->version = null;
        $this->status['connected'] = false;
        if (!$socket) return;
        if ($frames && $socket->isWritable()) {
            $frames->sendFrame(new Frame($payload ?? pack('n', Frame::CLOSE_NORMAL), true, Frame::OP_CLOSE));
            $socket->end();
        } else {
            $socket->close();
        }
    }

    private function heartbeat(): void
    {
        $this->status['last_heartbeat_at'] = now()->toDateTimeString();
        try {
            Cache::put(self::STATUS_KEY, $this->status + ['connection_version' => $this->statusVersion], 45);
        } catch (Throwable) {
            // 心跳缓存不可用时让旧状态自然过期，不能为此中断已建立的消息通道。
            $this->failure('钉钉 Stream 心跳缓存更新失败。');
        }
    }

    private function failure(string $message): void
    {
        $this->status['last_error'] = $message;
        Log::warning($message);
    }
}
