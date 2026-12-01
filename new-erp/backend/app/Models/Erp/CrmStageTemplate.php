<?php

namespace App\Models\Erp;

class CrmStageTemplate extends MasterModel
{
    protected $table = 'erp_crm_stage_templates';

    protected $casts = ['department_legacy_ids' => 'array', 'stages' => 'array', 'is_default' => 'boolean', 'sort_order' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.u';
}
