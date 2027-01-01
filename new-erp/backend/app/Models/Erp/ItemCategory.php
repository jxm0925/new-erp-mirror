<?php

namespace App\Models\Erp;

class ItemCategory extends MasterModel
{
    public const TREE_COLUMNS = ['id', 'parent_id', 'category_name', 'is_default_packing_material_category'];

    protected $table = 'erp_item_categories';
    protected $fillable = [
        'category_code', 'category_name', 'parent_id', 'category_type', 'management_scope',
        'is_default_packing_material_category', 'sort_order', 'status', 'remark',
    ];
    protected $casts = ['is_default_packing_material_category' => 'boolean'];

    public function managementScope(): string { return $this->management_scope ?: 'factory'; }
    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }
    public function children() { return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id'); }
    public function items() { return $this->hasMany(Item::class, 'category_id'); }
    public function supplierCapabilities() { return $this->hasMany(SupplierCategoryCapability::class, 'item_category_id'); }
}
