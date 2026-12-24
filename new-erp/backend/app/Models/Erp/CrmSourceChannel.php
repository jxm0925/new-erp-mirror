<?php

namespace App\Models\Erp;

class CrmSourceChannel extends MasterModel
{
    protected $table = 'erp_crm_source_channels';

    protected $casts = [
        'department_legacy_ids' => 'array',
        'requires_platform_identity' => 'boolean',
        'sort_order' => 'integer',
    ];
}
