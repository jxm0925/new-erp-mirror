<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;

final class AiAgentVersion extends Model
{
    protected $table = 'erp_ai_agent_versions';

    protected $fillable = [
        'agent_id',
        'version_no',
        'service_code',
        'model_name',
        'temperature',
        'system_prompt',
        'tool_codes',
        'quick_prompts',
        'output_hints',
        'change_summary',
        'published_by_legacy_id',
        'published_by_name',
        'published_at',
    ];

    protected $casts = [
        'agent_id' => 'integer',
        'version_no' => 'integer',
        'temperature' => 'decimal:2',
        'tool_codes' => 'array',
        'quick_prompts' => 'array',
        'output_hints' => 'array',
        'published_by_legacy_id' => 'integer',
        'published_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
