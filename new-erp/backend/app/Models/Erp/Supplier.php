<?php

namespace App\Models\Erp;

class Supplier extends MasterModel
{
    protected $table = 'erp_suppliers';

    protected $casts = [
        'is_blacklisted' => 'boolean',
        'purchase_restricted' => 'boolean',
        'quality_frozen_until' => 'datetime',
    ];

    /** Compatibility relation only. Formal capability is stored in itemRelations. */
    public function items() { return $this->hasMany(Item::class, 'default_supplier_id'); }
    public function categoryCapabilities()
    {
        // 与采购寻源、报价使用同一有效范围，历史行仅在显式维护关系时读取。
        return $this->hasMany(SupplierCategoryCapability::class)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('expired_at')->orWhere('expired_at', '>', now()));
    }
    public function itemRelations() { return $this->hasMany(SupplierItemRelation::class); }
    public function quotations() { return $this->hasMany(ItemSupplierPrice::class); }
    public function itemStats() { return $this->hasMany(SupplierItemStat::class); }
}
