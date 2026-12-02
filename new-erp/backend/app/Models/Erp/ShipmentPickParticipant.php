<?php

namespace App\Models\Erp;

class ShipmentPickParticipant extends MasterModel
{
    protected $table = 'erp_shipment_pick_participants';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
