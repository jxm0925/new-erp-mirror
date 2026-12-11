<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;

final class AiInvocationLog extends Model
{
    protected $table = 'erp_ai_invocation_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'trace_id',
        'channel',
        'user_legacy_id',
        'user_name',
        'session_id',
        'agent_id',
        'agent_code',
        'security_level',
        'tool_codes_used',
        'service_code',
        'model_name',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'latency_ms',
        'status',
        'error_code',
        'error_message',
        'ip_address',
    ];

    protected $casts = [
        'user_legacy_id' => 'integer',
        'session_id' => 'integer',
        'agent_id' => 'integer',
        'tool_codes_used' => 'array',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens' => 'integer',
        'latency_ms' => 'integer',
        'created_at' => 'datetime',
    ];
}
