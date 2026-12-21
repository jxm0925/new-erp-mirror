<?php

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductOrderConfig extends MasterModel
{
    protected $table = 'erp_product_order_configs';

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
