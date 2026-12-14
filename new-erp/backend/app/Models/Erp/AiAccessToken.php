<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;

final class AiAccessToken extends Model
{
    protected $table = 'erp_ai_access_tokens';

    protected $hidden = ['token_hash'];

    protected $fillable = [
        'name', 'token_prefix', 'token_hash', 'user_legacy_id', 'user_name_snapshot', 'channels_json',
        'max_security_level', 'allowed_tools_json', 'rate_limit_per_min', 'ip_whitelist_json', 'expires_at',
        'last_used_at', 'last_used_ip', 'revoked_at', 'revoked_by_legacy_id', 'revoked_by_name',
        'business_version', 'created_by_legacy_id', 'created_by_name', 'updated_by_legacy_id', 'updated_by_name',
    ];

    protected $casts = [
        'user_legacy_id' => 'integer',
        'channels_json' => 'array',
        'allowed_tools_json' => 'array',
        'rate_limit_per_min' => 'integer',
        'ip_whitelist_json' => 'array',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'revoked_by_legacy_id' => 'integer',
        'business_version' => 'integer',
        'created_by_legacy_id' => 'integer',
        'updated_by_legacy_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
