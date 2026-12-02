<?php

namespace App\Models\Erp;

class OperationNote extends MasterModel
{
    protected $table = 'erp_operation_notes';

    protected $casts = [
        'is_modified' => 'boolean',
        'revision_count' => 'integer',
        'revision_history' => 'array',
    ];
}
