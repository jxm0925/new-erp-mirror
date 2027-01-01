<?php

namespace App\Models\Erp;

class SalesFundingPolicy extends MasterModel
{
    protected $table = 'erp_sales_funding_policies';
    protected $fillable = [
        'policy_code', 'policy_name', 'policy_type', 'production_threshold_type', 'production_threshold_value',
        'shipment_requires_full_payment', 'status', 'is_default', 'remark', 'created_by', 'updated_by', 'business_version',
    ];
    protected $casts = [
        'production_threshold_value' => 'decimal:6',
        'shipment_requires_full_payment' => 'boolean',
        'is_default' => 'boolean',
        'business_version' => 'integer',
    ];
}
