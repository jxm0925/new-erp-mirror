<?php

namespace App\Models\Erp;

class SalesOrderLine extends MasterModel
{
    protected $table = 'erp_sales_order_lines';

    protected $casts = [
        'need_pump' => 'boolean',
        'is_customized' => 'boolean',
        'is_special_customized' => 'boolean',
        'configuration_snapshot' => 'array',
        'product_snapshot' => 'array',
        'sku_snapshot' => 'array',
        'item_snapshot' => 'array',
        'bom_snapshot' => 'array',
        'routing_snapshot' => 'array',
        'drawing_snapshot' => 'array',
        'technical_attachment_snapshot' => 'array',
        'inspection_snapshot' => 'array',
        'item_match_snapshot' => 'array',
        'commercial_snapshot' => 'array',
        'fulfillment_factor_snapshot' => 'decimal:8',
        'undetermined_qty' => 'decimal:8',
        'item_base_required_qty' => 'decimal:8',
        'production_replenished_qty' => 'decimal:8',
    ];

    public function isCustomized(): bool
    {
        return (bool) ($this->is_customized || $this->is_special_customized);
    }

    /** 老订单的电气值可能只在行字段中。保留快照中的明确选择（含不控制水泵），只补缺项。 */
    public function bomConfiguration(): array
    {
        $configuration = $this->configuration_snapshot ?? [];
        if (blank($configuration['electric'] ?? null)) $configuration['electric'] = $this->electric;
        if (blank($configuration['need_pump'] ?? null)) $configuration['need_pump'] = $this->need_pump;
        return $configuration;
    }

    public function order() { return $this->belongsTo(SalesOrder::class, 'sales_order_id'); }
    public function product() { return $this->belongsTo(Product::class); }
    public function sku() { return $this->belongsTo(Sku::class); }
    public function item() { return $this->belongsTo(Item::class); }
    public function itemBaseUnit() { return $this->belongsTo(Unit::class, 'item_base_unit_id'); }
    public function fulfillments() { return $this->hasMany(SalesOrderFulfillment::class); }
    public function attachments() { return $this->hasMany(SalesOrderAttachment::class, 'sales_order_line_id'); }
}
