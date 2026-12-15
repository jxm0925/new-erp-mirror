<?php

declare(strict_types=1);

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Model;

final class DingTalkUserBinding extends Model
{
    protected $table = 'erp_dingtalk_user_bindings';

    protected $fillable = [
        'user_legacy_id', 'dingtalk_userid', 'dingtalk_unionid', 'dingtalk_name',
        'dingtalk_mobile', 'dingtalk_dept_names', 'bind_source',
        'bound_by_legacy_id', 'bound_by_name', 'bound_at',
    ];

    protected $casts = [
        'user_legacy_id' => 'integer',
        'dingtalk_dept_names' => 'array',
        'bound_by_legacy_id' => 'integer',
        'bound_at' => 'datetime',
    ];
}
