<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;

final class AiMessage extends Model
{
    protected $table = 'erp_ai_messages';

    protected $fillable = [
        'session_id',
        'parent_id',
        'branch_index',
        'role',
        'agent_code',
        'agent_name_snapshot',
        'content',
        'reasoning_content',
        'attachments_json',
        'tool_trace_json',
        'structured_card_json',
        'model_name',
        'prompt_tokens',
        'completion_tokens',
        'latency_ms',
        'status',
        'error_message',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'parent_id' => 'integer',
        'branch_index' => 'integer',
        'attachments_json' => 'array',
        'tool_trace_json' => 'array',
        'structured_card_json' => 'array',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'latency_ms' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
