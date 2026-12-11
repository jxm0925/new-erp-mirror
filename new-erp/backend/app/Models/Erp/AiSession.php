<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiSession extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_sessions';

    protected $fillable = [
        'session_no',
        'user_legacy_id',
        'user_name',
        'agent_id',
        'agent_code',
        'agent_name_snapshot',
        'security_level',
        'title',
        'context_ref_type',
        'context_ref_id',
        'context_label',
        'message_count',
        'is_archived',
        'archive_oss_key',
        'archived_at',
        'last_message_at',
    ];

    protected $casts = [
        'user_legacy_id' => 'integer',
        'agent_id' => 'integer',
        'context_ref_id' => 'integer',
        'message_count' => 'integer',
        'is_archived' => 'boolean',
        'archived_at' => 'datetime',
        'last_message_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function messages()
    {
        return $this->hasMany(AiMessage::class, 'session_id');
    }
}
