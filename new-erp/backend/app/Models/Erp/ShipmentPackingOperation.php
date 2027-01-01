<?php

namespace App\Models\Erp;

class ShipmentPackingOperation extends MasterModel
{
    protected $table = 'erp_shipment_packing_operations';
    protected $fillable = [
        'shipment_id', 'package_id', 'routing_id', 'routing_version_snapshot', 'routing_operation_id', 'operation_id',
        'operation_code_snapshot', 'operation_name_snapshot', 'shipment_operation_type_snapshot', 'capabilities_snapshot',
        'production_stage_id', 'stage_code_snapshot', 'stage_name_snapshot', 'performance_rate_snapshot',
        'pricing_mode_snapshot', 'fixed_unit_price_snapshot',
        'sequence', 'chain_key', 'packing_content_ids', 'packaging_materials_snapshot', 'planned_base_qty', 'completed_base_qty',
        'setup_standard_minutes_snapshot', 'unit_standard_minutes_snapshot', 'quality_mode_snapshot', 'quality_result',
        'inspected_by_legacy_id', 'inspected_at', 'inspection_remark', 'media', 'status', 'owner_legacy_id',
        'claimed_at', 'started_at', 'completed_at', 'business_version', 'is_public_snapshot',
    ];
    protected $casts = ['shipment_operation_type_snapshot' => 'string', 'capabilities_snapshot' => 'array',
        'pricing_mode_snapshot' => 'string', 'fixed_unit_price_snapshot' => 'decimal:4',
        'packing_content_ids' => 'array', 'packaging_materials_snapshot' => 'array', 'is_public_snapshot' => 'boolean',
        'planned_base_qty' => 'decimal:8', 'completed_base_qty' => 'decimal:8', 'performance_rate_snapshot' => 'decimal:8',
        'started_at' => 'datetime', 'completed_at' => 'datetime', 'claimed_at' => 'datetime', 'business_version' => 'integer', 'media' => 'array'];
    public function shipment() { return $this->belongsTo(SalesShipment::class, 'shipment_id'); }
    public function package() { return $this->belongsTo(SalesShipmentPackage::class, 'package_id'); }
    public function participants() { return $this->hasMany(ShipmentPackingParticipant::class, 'operation_id'); }
    public function laborSessions() { return $this->hasMany(ShipmentPackingLaborSession::class, 'operation_id'); }
    public function materials() { return $this->hasMany(ShipmentPackingMaterial::class, 'operation_id'); }
    public function contents() { return ShipmentPackingContent::query()->whereIn('id', $this->packing_content_ids ?? []); }
}
