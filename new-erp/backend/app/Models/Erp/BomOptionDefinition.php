<?php

namespace App\Models\Erp;

class BomOptionDefinition extends MasterModel
{
    protected $table = 'erp_bom_option_definitions';
    protected $casts = [
        'option_values' => 'array',
        'is_required' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function bom() { return $this->belongsTo(Bom::class); }
}
