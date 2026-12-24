<?php

namespace App\Models\Erp;

final class ErpScreenNotification extends MasterModel
{
    protected $table = 'erp_screen_notifications';

    protected $casts = [
        'extra_payload' => 'array',
        'notified_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
