<?php

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Builder;

/** 工序收料记录：收料时从库存扣减。 */
class MfgMaterialIssue extends MasterModel
{
    protected $table = 'erp_mfg_material_issues';
    protected $casts = ['unit_qty' => 'decimal:4', 'issue_lines' => 'array', 'cost_amount' => 'decimal:4'];

    /** 老领料行没有状态键，仍计入领料事实。撤销记录仅留作追溯和命令防重。 */
    public function scopeEffective(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('issue_lines->[0]->status')->orWhere('issue_lines->[0]->status', '!=', 'revoked'));
    }
}
