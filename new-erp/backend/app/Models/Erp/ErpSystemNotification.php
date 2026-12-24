<?php

namespace App\Models\Erp;

final class ErpSystemNotification extends MasterModel
{
    protected $table = 'erp_system_notifications';

    protected $casts = [
        'extra_payload' => 'array',
        'notified_at' => 'datetime',
        'read_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
