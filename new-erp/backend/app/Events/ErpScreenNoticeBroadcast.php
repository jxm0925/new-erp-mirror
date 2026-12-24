<?php

namespace App\Events;

use App\Models\Erp\ErpScreenNotification;
use App\Services\Erp\Notification\ScreenNoticePayload;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final class ErpScreenNoticeBroadcast implements ShouldBroadcastNow
{
    private readonly string $screenKey;
    private readonly array $payload;

    public function __construct(ErpScreenNotification $notice, private readonly string $action = 'pushed')
    {
        $this->screenKey = $notice->screen_key;
        $this->payload = ScreenNoticePayload::forDisplay($notice);
    }

    public function broadcastOn(): Channel
    {
        return new Channel('erp-screen.'.$this->screenKey);
    }

    public function broadcastAs(): string
    {
        return 'erp.screen.notice.'.$this->action;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
