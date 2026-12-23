<?php

namespace App\Models\Erp;

/** 每笔实耗独立作为正逆库存流水的来源，撤销后保留原数量及拣货路径。 */
class MfgCuttingRunInput extends MasterModel
{
    protected $table = 'erp_mfg_cutting_run_inputs';

    protected $casts = [
        'qty' => 'decimal:4', 'picks' => 'array', 'cost_amount' => 'decimal:4', 'revoked_at' => 'datetime',
    ];
}
