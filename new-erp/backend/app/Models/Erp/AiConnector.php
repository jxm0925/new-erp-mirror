<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiConnector extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_connectors';

    protected $hidden = ['encrypted_secrets'];

    protected $fillable = [
        'code', 'name', 'protocol', 'endpoint_url', 'auth_type', 'auth_header_name', 'encrypted_secrets',
        'secret_mask', 'timeout_sec', 'allow_private_network', 'discovered_tools_json', 'enabled_tools_json',
        'status', 'last_checked_at', 'last_check_ok', 'last_check_message', 'business_version',
        'created_by_legacy_id', 'created_by_name', 'updated_by_legacy_id', 'updated_by_name',
    ];

    protected $casts = [
        'timeout_sec' => 'integer',
        'allow_private_network' => 'boolean',
        'discovered_tools_json' => 'array',
        'enabled_tools_json' => 'array',
        'last_checked_at' => 'datetime',
        'last_check_ok' => 'boolean',
        'business_version' => 'integer',
        'created_by_legacy_id' => 'integer',
        'updated_by_legacy_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];
}
