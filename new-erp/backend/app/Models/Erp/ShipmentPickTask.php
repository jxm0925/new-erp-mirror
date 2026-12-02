<?php

namespace App\Models\Erp;

class ShipmentPickTask extends MasterModel
{
    protected $table = 'erp_shipment_pick_tasks';

    protected $casts = [
        'planned_base_qty' => 'decimal:8',
        'picked_base_qty' => 'decimal:8',
        'scanned_snapshot' => 'array',
        'formula_params_snapshot' => 'array',
        'claimed_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'business_version' => 'integer',
    ];

    public function shipment()
    {
        return $this->belongsTo(SalesShipment::class, 'shipment_id');
    }

    public function shipmentLine()
    {
        return $this->belongsTo(SalesShipmentLine::class, 'shipment_line_id');
    }

    public function participants()
    {
        return $this->hasMany(ShipmentPickParticipant::class, 'pick_task_id');
    }

    public function laborSessions()
    {
        return $this->hasMany(ShipmentPickLaborSession::class, 'pick_task_id');
    }
}
