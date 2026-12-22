<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiAccessToken, AiInvocationLog};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AiToolAudit
{
    public function roleBindings(object $role, object $actor, array $added, array $removed, array $switches): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'ai', 'action' => 'role_tool_bindings', 'target_type' => 'erp_rbac_roles', 'target_id' => $role->id,
            'new_snapshot' => json_encode(['role_code' => $role->code, 'added' => $added, 'removed' => $removed,
                'external_mcp' => (object) $switches], JSON_THROW_ON_ERROR),
            'operator_id' => $actor->legacy_id,
            'operator_name' => mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100),
        ]);
    }

    /** 与配置变更同事务；只取状态与范围标识，不快照密文、哈希、模板或联调结果。 */
    public function change(string $action, Model $model, object $actor): void
    {
        $fields = array_flip(['code', 'source_type', 'user_legacy_id', 'business_version', 'security_level',
            'max_security_level', 'allow_external_mcp', 'enabled', 'status', 'revoked_at', 'deleted_at', 'last_check_ok']);
        DB::table('erp_operation_logs')->insert([
            'module' => 'ai', 'action' => $action, 'target_type' => $model->getTable(), 'target_id' => $model->getKey(),
            'new_snapshot' => json_encode(array_intersect_key($model->getAttributes(), $fields), JSON_THROW_ON_ERROR),
            'operator_id' => $actor->legacy_id,
            'operator_name' => mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100),
        ]);
    }

    /** 只写服务端标识与错误分类。未能识别的 PAT 不记录原始头、请求参数或猜测的用户身份。 */
    public function record(
        string $channel, string $status, ?object $actor, ?AiAccessToken $token, ?string $ip, int $latencyMs,
        ?string $code = null, ?string $errorCode = null, ?string $level = null,
    ): void {
        $level ??= $token?->max_security_level;
        AiInvocationLog::create([
            'trace_id' => (string) Str::uuid(), 'channel' => $channel,
            'user_legacy_id' => $actor->legacy_id ?? $token?->user_legacy_id ?? 0,
            'user_name' => mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? $token?->user_name_snapshot ?? ''), 0, 100),
            // 管理员能查看调用审计。记忆令牌用内部编号追溯，不能通过审计旁路读到明文前缀。
            'agent_code' => in_array(AiToolRegistry::PERSONAL_MEMORY, (array) $token?->allowed_tools_json, true) ? null : $token?->token_prefix,
            'service_code' => $token ? 'pat:'.$token->id : null,
            'security_level' => in_array($level, ['L2', 'L3'], true) ? $level : 'L1',
            'tool_codes_used' => $code === null ? [] : [$code],
            'latency_ms' => max(0, $latencyMs), 'status' => $status, 'error_code' => $errorCode,
            'ip_address' => $ip,
        ]);
    }
}
