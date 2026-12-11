<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiAgent extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_agents';

    protected $fillable = [
        'code',
        'name',
        'description',
        'category',
        'scope_type',
        'owner_legacy_id',
        'security_level',
        'visibility_roles',
        'published_version_id',
        'status',
        'allow_external_mcp',
        'sort_order',
        'business_version',
        'created_by_legacy_id',
        'created_by_name',
        'updated_by_legacy_id',
        'updated_by_name',
    ];

    protected $casts = [
        'owner_legacy_id' => 'integer',
        'visibility_roles' => 'array',
        'published_version_id' => 'integer',
        'allow_external_mcp' => 'boolean',
        'sort_order' => 'integer',
        'business_version' => 'integer',
        'created_by_legacy_id' => 'integer',
        'updated_by_legacy_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function publishedVersion()
    {
        return $this->belongsTo(AiAgentVersion::class, 'published_version_id');
    }
}
