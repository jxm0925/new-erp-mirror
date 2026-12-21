<?php

namespace App\Models\Erp;

class BomConditionRule extends MasterModel
{
    protected $table = 'erp_bom_condition_rules';
    protected $casts = [
        'priority' => 'integer',
        'enabled' => 'boolean',
        'conditions_json' => 'array',
        'actions_json' => 'array',
    ];

    public function bom() { return $this->belongsTo(Bom::class); }
}
