<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiTool extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_tools';

    protected $hidden = ['encrypted_secrets'];

    protected $fillable = [
        'code', 'name', 'description', 'source_type', 'connector_id', 'remote_tool_name',
        'security_level', 'required_permissions_json', 'parameters_schema_json', 'config_json',
        'encrypted_secrets', 'secret_masks_json', 'allow_external_mcp', 'enabled', 'sort_order',
        'business_version', 'created_by_legacy_id', 'created_by_name', 'updated_by_legacy_id', 'updated_by_name',
    ];

    protected $casts = [
        'connector_id' => 'integer',
        'required_permissions_json' => 'array',
        'parameters_schema_json' => 'array',
        'config_json' => 'array',
        'secret_masks_json' => 'array',
        'allow_external_mcp' => 'boolean',
        'enabled' => 'boolean',
        'sort_order' => 'integer',
        'business_version' => 'integer',
        'created_by_legacy_id' => 'integer',
        'updated_by_legacy_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];
}
