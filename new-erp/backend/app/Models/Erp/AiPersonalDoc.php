<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class AiPersonalDoc extends Model
{
    use SoftDeletes;

    protected $table = 'erp_ai_personal_docs';

    protected $fillable = [
        'user_legacy_id', 'title', 'category', 'tags_json', 'source_type', 'source_file_name',
        'content_text', 'char_count', 'media_json', 'image_count', 'video_count', 'media_bytes',
        'status', 'business_version',
    ];

    protected $casts = [
        'user_legacy_id' => 'integer',
        'tags_json' => 'array',
        'char_count' => 'integer',
        'media_json' => 'array',
        'image_count' => 'integer',
        'video_count' => 'integer',
        'media_bytes' => 'integer',
        'business_version' => 'integer',
    ];
}
