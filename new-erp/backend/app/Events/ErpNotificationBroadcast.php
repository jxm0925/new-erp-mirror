<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final class ErpNotificationBroadcast implements ShouldBroadcastNow
{
    public function __construct(
        private readonly array $userIds,
        private readonly array $payload,
        private readonly string $action = 'pushed',
    ) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel('erp-user.'.$id), $this->userIds);
    }

    public function broadcastAs(): string
    {
        return 'erp.notification.'.$this->action;
    }

    public function broadcastWith(): array
    {
        // 同一事件由所有收件人共享，不带员工名单、个人行 ID 和已读状态。
        return $this->payload;
    }
}
