<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final class ErpTopicBroadcast implements ShouldBroadcastNow
{
    public const PERMISSIONS = [
        'production-work-orders' => 'production.work_order.view',
        'production-board' => 'production.work_order.view',
    ];

    public function __construct(
        private readonly string $topic,
        private readonly string $type,
        private readonly array $data,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('erp-topic.'.$this->topic);
    }

    public function broadcastAs(): string
    {
        return 'erp.topic.event';
    }

    public function broadcastWith(): array
    {
        return ['type' => $this->type, 'data' => $this->data];
    }
}
