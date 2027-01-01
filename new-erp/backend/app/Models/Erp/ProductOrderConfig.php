<?php

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductOrderConfig extends MasterModel
{
    protected $table = 'erp_product_order_configs';

    protected $casts = ['custom_options_json' => 'array'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
