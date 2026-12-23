<?php

namespace App\Models\Erp;

/** BOM 批次按件分配，自由开料批次逐笔扣料并将产出入正式库存。 */
class MfgCuttingRun extends MasterModel
{
    protected $table = 'erp_mfg_cutting_runs';

    protected $casts = [
        'output_qty' => 'decimal:4', 'inventory_receipt_transaction_id' => 'integer',
        'business_version' => 'integer', 'set_qty' => 'integer', 'lines' => 'array', 'total_pieces' => 'integer', 'allocated_pieces' => 'integer',
        'labor_minutes' => 'decimal:2', 'allocated_minutes' => 'decimal:4', 'material_cost_amount' => 'decimal:4', 'inventory_issue_transaction_id' => 'integer',
        'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];
}
