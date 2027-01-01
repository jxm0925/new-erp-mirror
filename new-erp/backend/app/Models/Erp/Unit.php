<?php

namespace App\Models\Erp;

class Unit extends MasterModel
{
    protected $table = 'erp_units';
    public const CUTTING_ROLES = ['none', 'length_measure', 'length_piece', 'area_measure', 'area_piece'];
    public const STANDARD_CUTTING_UNITS = [
        'M' => ['length_measure', '1.00000000'], 'M2' => ['area_measure', '1.00000000'],
        'SQM' => ['area_measure', '1.00000000'], 'ROOT' => ['length_piece', null], 'SHEET' => ['area_piece', null],
    ];

    protected $casts = [
        'is_base' => 'boolean', 'allow_decimal' => 'boolean', 'is_legacy' => 'boolean',
        'cutting_measure_role' => 'string', 'cutting_metric_factor' => 'decimal:8',
    ];

    public function cuttingSpec(): array
    {
        $role = $this->cutting_measure_role ?? 'none';
        $factor = $this->cutting_metric_factor;
        // 已迁移的标准单位有明确角色。仅旧投影缺字段才回退，不能把用户明确选择的“无”重新解释为计量单位。
        if ($role === 'none' && $factor === null && !isset($this->attributes['cutting_measure_role'])) {
            [$role, $factor] = self::STANDARD_CUTTING_UNITS[strtoupper((string) $this->unit_code)] ?? ['none', null];
        }
        return [
            'unit_code' => $this->unit_code, 'unit_name' => $this->unit_name,
            'cutting_measure_role' => $role,
            'cutting_metric_factor' => in_array($role, ['length_measure', 'area_measure'], true) ? $factor : null,
        ];
    }

    public function isLengthMeasure(): bool { return $this->cuttingSpec()['cutting_measure_role'] === 'length_measure'; }
    public function isLengthPiece(): bool { return $this->cuttingSpec()['cutting_measure_role'] === 'length_piece'; }
    public function isAreaMeasure(): bool { return $this->cuttingSpec()['cutting_measure_role'] === 'area_measure'; }
    public function isAreaPiece(): bool { return $this->cuttingSpec()['cutting_measure_role'] === 'area_piece'; }
    public function cuttingMetricFactor(): ?string { return $this->cuttingSpec()['cutting_metric_factor']; }

    public function items() { return $this->hasMany(Item::class, 'unit_id'); }
    public function skus() { return $this->hasMany(Sku::class, 'sales_unit_id'); }
    public function products() { return $this->hasMany(Product::class, 'unit_id'); }
    public function purchaseConversions() { return $this->hasMany(ItemPurchaseConversion::class, 'purchase_unit_id'); }
    public function standardUnit() { return $this->belongsTo(self::class, 'standard_unit_id'); }
    public function legacyUnits() { return $this->hasMany(self::class, 'standard_unit_id'); }
}
