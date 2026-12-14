<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiDataSource extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_data_sources';

    protected $fillable = [
        'code', 'name', 'table_name', 'description', 'allowed_fields_json', 'field_labels_json',
        'amount_fields_json', 'required_permissions_json', 'owner_column', 'soft_delete_column',
        'default_order_column', 'enabled', 'business_version',
        'created_by_legacy_id', 'created_by_name', 'updated_by_legacy_id', 'updated_by_name',
    ];

    protected $casts = [
        'allowed_fields_json' => 'array',
        'field_labels_json' => 'array',
        'amount_fields_json' => 'array',
        'required_permissions_json' => 'array',
        'enabled' => 'boolean',
        'business_version' => 'integer',
        'created_by_legacy_id' => 'integer',
        'updated_by_legacy_id' => 'integer',
    ];
}
