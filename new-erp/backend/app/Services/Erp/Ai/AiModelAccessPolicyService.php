<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiInvocationLog;
use App\Services\Erp\AuthContextService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;

/** 策略只保存授权键和额度。真实可用模型每次从网关获取，不缓存用户角色或厂商凭据。 */
final class AiModelAccessPolicyService
{
    private const SERVICE_CODE = 'ai_model_access_policy';
    private const CATEGORY = 'ai_policy';
    private const PROVIDER = 'AI 模型权限与用量策略';
    private const CHANNELS = ['pc_chat', 'openai_compat'];
    private const GATEWAY = ['enabled' => false, 'channels' => ['openai_compat']];
    private const LIMITS = [
        'daily_calls' => [1, 100000], 'monthly_calls' => [1, 3000000],
        'daily_tokens' => [1000, 1000000000], 'monthly_tokens' => [1000, 10000000000],
    ];
    private const TOKEN = [
        'enabled' => true, 'max_security_level' => 'L2', 'channels' => ['mcp', 'openapi'],
        'rate_limit_per_min' => 30, 'default_expires_days' => 90, 'max_active_tokens' => 3,
    ];
    private const DEFAULT_POLICY = [
        'allow_all_models' => true, 'allowed_models' => [], 'allow_vision_relay' => true,
        'daily_calls' => null, 'monthly_calls' => null, 'daily_tokens' => null, 'monthly_tokens' => null,
        'model_limits' => [], 'self_service_token' => self::TOKEN,
    ];
    private const EMPTY_USAGE = [
        'today' => ['calls' => 0, 'tokens' => 0, 'by_model' => []],
        'month' => ['calls' => 0, 'tokens' => 0, 'by_model' => []],
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiToolAccess $access,
        private readonly AiStorageQuotaService $storage,
        private readonly AiGatewayService $gateway,
    ) {}

    private function config(): Builder
    {
        return DB::table('erp_third_party_services')->where('service_code', self::SERVICE_CODE)->where('category', self::CATEGORY);
    }

    private function readConfig(?object $row): array
    {
        $data = json_decode($row->config_json ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        return $data + [
            'default_policy' => self::DEFAULT_POLICY, 'role_policies' => [], 'user_overrides' => [],
            'gateway_api' => self::GATEWAY,
        ];
    }

    private function roles(bool $lock = false): array
    {
        return DB::table('erp_rbac_roles')->where('enabled', true)->orderBy('id')
            ->when($lock, fn ($q) => $q->sharedLock())->get(['code', 'name'])
            ->map(fn ($row) => (array) $row)->all();
    }

    private function catalog(): array
    {
        return $this->gateway->runtimeStatus()['models'];
    }

    private function modelKey(array $model): string
    {
        return $model['service_code'].'::'.$model['model_name'];
    }

    private function catalogKeys(array $models): array
    {
        return array_map(fn ($model) => is_string($model) ? $model : $this->modelKey($model), $models);
    }

    private function validateKey(mixed $key): void
    {
        // 型号可能带点、斜杠或版本冒号，不能用 Laravel 点路径拆成多层字段。
        abort_unless(is_string($key) && !AiToolOutput::containsCredentialValue($key)
            && preg_match('/\A[a-zA-Z0-9_.-]{1,60}::([^\p{C}]{1,120})\z/u', $key, $match)
            && trim($match[1]) === $match[1] && !str_contains($match[1], '::'), 422, '模型键须为 service_code::model_name。');
    }

    private function keys(mixed $keys): array
    {
        abort_unless(is_array($keys) && array_is_list($keys), 422, '请选择有效的模型列表。');
        foreach ($keys as $key) $this->validateKey($key);
        return array_values(array_unique($keys));
    }

    private function limits(array $input): array
    {
        $limits = [];
        foreach (self::LIMITS as $field => [$min, $max]) {
            $value = $input[$field] ?? null;
            abort_if($value !== null && (!is_int($value) || $value < $min || $value > $max),
                422, "{$field} 须为 {$min} 至 {$max} 的整数或 null（不限）。");
            $limits[$field] = $value;
        }
        return $limits;
    }

    private function modelLimits(mixed $map): array
    {
        abort_unless(is_array($map), 422, '请按模型配置用量上限。');
        $limits = [];
        foreach ($map as $key => $item) {
            $this->validateKey($key);
            abort_unless(is_array($item) && !array_diff_key($item, self::LIMITS), 422, '单模型用量配置无效。');
            $limits[$key] = $this->limits($item);
        }
        return $limits;
    }

    private function tokenPolicy(mixed $input): array
    {
        abort_unless(is_array($input) && !array_diff_key($input, self::TOKEN), 422, '自助接入密钥策略无效。');
        $token = $input + self::TOKEN;
        abort_unless(is_bool($token['enabled']) && in_array($token['max_security_level'], ['L1', 'L2'], true),
            422, '请设置自助签发开关和有效的最高密级 L1 或 L2。');
        $channels = $token['channels'];
        abort_unless(is_array($channels) && array_is_list($channels) && $channels, 422, '请设置允许的接入通道。');
        foreach ($channels as $channel) {
            abort_unless(in_array($channel, self::TOKEN['channels'], true), 422, '接入通道仅支持 mcp 或 openapi。');
        }
        $token['channels'] = array_values(array_unique($channels));
        foreach (['rate_limit_per_min' => 120, 'max_active_tokens' => 20, 'default_expires_days' => 365] as $key => $max) {
            if ($key === 'default_expires_days' && $token[$key] === null) continue;
            abort_unless(is_int($token[$key]) && $token[$key] >= 1 && $token[$key] <= $max,
                422, "{$key} 须为 1 至 {$max} 的整数。");
        }
        return $token;
    }

    private function validatePolicy(mixed $input): array
    {
        abort_unless(is_array($input) && !array_diff_key($input, self::DEFAULT_POLICY), 422, '模型策略字段无效。');
        $policy = $input + self::DEFAULT_POLICY;
        abort_unless(is_bool($policy['allow_all_models']) && is_bool($policy['allow_vision_relay']), 422, '模型权限开关须为布尔值。');
        $policy['allowed_models'] = $this->keys($policy['allowed_models']);
        $policy['model_limits'] = $this->modelLimits($policy['model_limits']);
        $policy['self_service_token'] = $this->tokenPolicy($policy['self_service_token']);
        return $this->limits($policy) + $policy;
    }

    private function validateOverride(array $input, string $name): array
    {
        $defaults = [
            'mode' => 'inherit_plus', 'extra_models' => [], 'blocked_models' => [], 'allow_vision_relay' => null,
            'clear_total_limits' => false, 'model_limits' => [], 'self_service_token' => null, 'note' => '',
        ];
        abort_if(array_diff_key($input, $defaults, self::LIMITS, array_flip(['business_version', 'reset', 'updated_by_name', 'updated_at'])),
            422, '个人模型策略字段无效。');
        $data = $input + $defaults;
        abort_unless(in_array($data['mode'], ['inherit_plus', 'replace'], true), 422, '请选择有效的个人授权方式。');
        abort_unless(is_bool($data['clear_total_limits']) && ($data['allow_vision_relay'] === null || is_bool($data['allow_vision_relay'])),
            422, '额度与识图接力开关无效。');
        abort_unless(is_string($data['note'] ?? '') && mb_strlen($data['note'] ?? '') <= 500, 422, '特批说明不超过 500 字。');
        abort_if(AiToolOutput::containsCredentialValue($data['note'] ?? ''), 422, '请勿在特批说明中填写接入凭据。');
        return $this->limits($data) + [
            'mode' => $data['mode'], 'extra_models' => $this->keys($data['extra_models']),
            'blocked_models' => $this->keys($data['blocked_models']), 'allow_vision_relay' => $data['allow_vision_relay'],
            'clear_total_limits' => $data['clear_total_limits'], 'model_limits' => $this->modelLimits($data['model_limits']),
            'self_service_token' => $data['self_service_token'] === null ? null : $this->tokenPolicy($data['self_service_token']),
            'note' => trim($data['note'] ?? ''), 'updated_by_name' => $name, 'updated_at' => now()->toIso8601String(),
        ];
    }

    public function getPolicyForAdmin(object $actor): array
    {
        abort_unless($this->access->canManageModelPolicy($actor), 403, '没有模型策略管理权限。');
        $row = $this->config()->first(['config_json', 'business_version']);
        $data = $this->readConfig($row);
        $roles = $this->roles();
        return [
            'catalog_models' => $this->catalog(), 'roles' => $roles,
            'default_policy' => $data['default_policy'],
            'role_policies' => array_intersect_key($data['role_policies'], array_column($roles, 'name', 'code')),
            'gateway_api' => $data['gateway_api'], 'business_version' => (int) ($row->business_version ?? 0),
            'permissions' => ['model_policy_manage' => true, 'model_usage_scope' => 'all'],
        ];
    }

    public function savePolicy(array $input, object $actor): array
    {
        abort_unless($this->access->canManageModelPolicy($actor), 403, '没有模型策略管理权限。');
        $data = Validator::make($input, [
            'business_version' => 'required|integer|min:0', 'default_policy' => 'present|array', 'role_policies' => 'present|array',
        ])->validate();
        // 本期只能保存关闭的预留结构，不能通过策略提交新的出口、地址或凭据。
        if (array_key_exists('gateway_api', $input)) {
            $gateway = $input['gateway_api'];
            abort_unless(is_array($gateway) && ($gateway['enabled'] ?? null) === false
                && ($gateway['channels'] ?? null) === self::GATEWAY['channels'] && !array_diff_key($gateway, self::GATEWAY),
                422, '当前版本尚未开放外部模型代理。');
        }
        $policies = [
            'default_policy' => $this->validatePolicy($data['default_policy']),
            'role_policies' => array_map($this->validatePolicy(...), $data['role_policies']),
            'gateway_api' => self::GATEWAY,
        ];
        $this->write($actor, (int) $data['business_version'], null, $policies);
        return $this->getPolicyForAdmin($actor);
    }

    public function saveUserOverride(int $userLegacyId, array $input, object $actor): array
    {
        $scope = $this->access->modelUsageScope($actor);
        abort_unless($scope, 403, '没有员工模型用量管理权限。');
        $data = Validator::make($input, [
            'business_version' => 'sometimes|integer|min:0', 'reset' => 'sometimes|boolean',
        ])->validate();
        $override = !empty($data['reset']) ? null : $this->validateOverride($input, $this->name($actor));
        $version = $this->write($actor, isset($data['business_version']) ? (int) $data['business_version'] : null,
            $userLegacyId, $override);
        return ['user_legacy_id' => $userLegacyId, 'business_version' => $version,
            'has_override' => $override !== null, 'override' => $this->policyPayload($override)];
    }

    private function name(object $user): string
    {
        return mb_substr(($user->nickname ?? '') ?: ($user->username ?? ''), 0, 100);
    }

    private function assertManagedEmployee(object $actor, int $uid): void
    {
        $this->storage->lockOwner($uid, 403);
        $scope = $this->access->modelUsageScope($actor);
        if ($scope === 'all') return;
        abort_unless($scope === 'department' && in_array($uid, $this->storage->managedUserIds($actor) ?? [], true),
            403, '该员工不在可管理的部门范围内。');
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $uid)
            ->first(['legacy_id', 'username', 'auth_group_names']);
        abort_if(!$user || $this->auth->isSuperAdmin($user), 403, '部门负责人不能修改超级管理员的模型权限。');
    }

    /** 全局与个人共用一行。锁后才取最新 JSON，单人保存只替换该 UID，不能用旧页面覆盖其他人的特批。 */
    private function write(object $actor, ?int $expected, ?int $uid, ?array $change): int
    {
        return DB::transaction(function () use ($actor, $expected, $uid, $change) {
            if ($uid !== null) $this->assertManagedEmployee($actor, $uid);
            $now = now();
            $created = DB::table('erp_third_party_services')->insertOrIgnore([
                'service_code' => self::SERVICE_CODE, 'category' => self::CATEGORY, 'provider_name' => self::PROVIDER,
                'enabled' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = $this->config()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
            abort_unless($row, 409, '模型策略配置编码冲突，请联系管理员。');
            $version = $created ? 0 : (int) $row->business_version;
            abort_if($expected !== null && $expected !== $version, 409, '模型策略已更新，请刷新后重试。');
            $config = $this->readConfig($row);
            if ($uid === null) {
                $enabled = array_column($this->roles(true), 'name', 'code');
                abort_if(array_diff_key($change['role_policies'], $enabled), 422, '角色不存在或已停用，请刷新后重试。');
                $old = array_intersect_key($config, $change);
                $config = $change + $config;
            } else {
                $old = $config['user_overrides'][$uid] ?? null;
                if ($change === null) unset($config['user_overrides'][$uid]);
                else $config['user_overrides'][$uid] = $change;
            }
            $name = $this->name($actor);
            $this->config()->where('id', $row->id)->update([
                'enabled' => 1, 'provider_name' => self::PROVIDER, 'business_version' => ++$version,
                'config_json' => $this->encode($config), 'updated_at' => $now,
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name,
            ]);
            DB::table('erp_operation_logs')->insert([
                'module' => 'ai', 'action' => $uid === null ? 'model_policy' : 'model_user_override',
                'target_type' => $uid === null ? 'erp_third_party_services' : 'erp_legacy_admin_users',
                'target_id' => $uid ?? $row->id, 'operator_id' => $actor->legacy_id, 'operator_name' => $name,
                'old_snapshot' => $this->encode($old), 'new_snapshot' => $this->encode($change),
            ]);
            return $version;
        }, 3);
    }

    private function encode(?array $data): string
    {
        return json_encode($this->policyPayload($data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function policyPayload(?array $data): ?array
    {
        // 保持空 map 的对象类型，尤其是清空最后一个个人特批时。
        if (isset($data['default_policy'])) $data['default_policy']['model_limits'] = (object) $data['default_policy']['model_limits'];
        foreach (['role_policies', 'user_overrides'] as $key) {
            if (!isset($data[$key])) continue;
            foreach ($data[$key] as $id => $policy) {
                $data[$key][$id]['model_limits'] = (object) $policy['model_limits'];
            }
            $data[$key] = (object) $data[$key];
        }
        if (isset($data['model_limits'])) $data['model_limits'] = (object) $data['model_limits'];
        return $data;
    }

    /** 一个角色未设上限即不限；未获该模型授权的角色不能冲掉已授权角色的专属上限。 */
    private function widest(array $values): ?int
    {
        return in_array(null, $values, true) ? null : max($values);
    }

    private function mergeLimits(array $policies): array
    {
        $limits = [];
        foreach (self::LIMITS as $field => $_) {
            $limits[$field] = $this->widest(array_map(fn ($p) => $p[$field] ?? null, $policies));
        }
        return $limits;
    }

    private function mergeTokens(array $tokens): array
    {
        return [
            'enabled' => in_array(true, array_column($tokens, 'enabled'), true),
            'max_security_level' => in_array('L2', array_column($tokens, 'max_security_level'), true) ? 'L2' : 'L1',
            'channels' => array_values(array_unique(array_merge(...array_column($tokens, 'channels')))),
            'rate_limit_per_min' => max(array_column($tokens, 'rate_limit_per_min')),
            'default_expires_days' => $this->widest(array_column($tokens, 'default_expires_days')),
            'max_active_tokens' => max(array_column($tokens, 'max_active_tokens')),
        ];
    }

    private function effective(int $uid, bool $super, array $roles, array $catalog, array $config): array
    {
        if ($super) return ['unrestricted' => true, 'allowed_models' => $catalog] + self::DEFAULT_POLICY;

        $policies = array_values(array_intersect_key($config['role_policies'], array_flip($roles))) ?: [$config['default_policy']];
        $override = $config['user_overrides'][$uid] ?? [];
        $replace = ($override['mode'] ?? null) === 'replace';
        $blocked = $override['blocked_models'] ?? [];
        $all = !$replace && in_array(true, array_column($policies, 'allow_all_models'), true);
        $allowed = $all ? $catalog : ($replace ? [] : array_merge(...array_column($policies, 'allowed_models')));
        $allowed = array_merge($allowed, $override['extra_models'] ?? []);
        $allowed = array_values(array_diff(array_intersect($catalog, $allowed), $blocked));

        $limits = $this->mergeLimits($policies);
        foreach ($limits as $key => $value) {
            $limits[$key] = $override[$key] ?? (!empty($override['clear_total_limits']) ? null : $value);
        }
        $modelLimits = [];
        foreach ($catalog as $key) {
            if (isset($override['model_limits'][$key])) {
                // 按型号整项替换，空配置可显式解除该型号的角色上限。
                $merged = $override['model_limits'][$key];
            } else {
                $grants = $explicit = [];
                foreach ($policies as $policy) {
                    if (isset($policy['model_limits'][$key])) $explicit[] = $policy['model_limits'][$key];
                    if ($policy['allow_all_models'] || in_array($key, $policy['allowed_models'], true)) {
                        $grants[] = $policy['model_limits'][$key] ?? [];
                    }
                }
                if (!$explicit) continue;
                // 仅后台识图或通过个人例外新增的型号也可设置专属限额。
                $merged = $this->mergeLimits($grants ?: $explicit);
            }
            if (array_filter($merged)) $modelLimits[$key] = $merged;
        }
        return $limits + [
            'unrestricted' => false, 'allow_all_models' => $all && !$blocked, 'allowed_models' => $allowed,
            'allow_vision_relay' => $override['allow_vision_relay'] ?? in_array(true, array_column($policies, 'allow_vision_relay'), true),
            'model_limits' => $modelLimits,
            'self_service_token' => $override['self_service_token'] ?? $this->mergeTokens(array_column($policies, 'self_service_token')),
        ];
    }

    public function resolveEffectivePolicy(object $user, array $allCatalogModels): array
    {
        $roles = $this->auth->roleCodes($user);
        $config = $this->readConfig($this->config()->first(['config_json']));
        // roleCodes 也可由负责人身份推导出这个编码，策略仍须绑定启用中的角色。
        if (isset($config['role_policies']['department_principal']) && in_array('department_principal', $roles, true)
            && !DB::table('erp_rbac_roles')->where('enabled', true)->where('code', 'department_principal')->exists()) {
            unset($config['role_policies']['department_principal']);
        }
        return $this->effective((int) $user->legacy_id, $this->auth->isSuperAdmin($user), $roles,
            $this->catalogKeys($allCatalogModels), $config);
    }

    public function selfServicePolicy(object $user): array
    {
        return $this->resolveEffectivePolicy($user, [])['self_service_token'];
    }

    public function usageSummaryForUser(int $uid, array $channels = self::CHANNELS): array
    {
        return $this->usage([$uid], $channels)[$uid] ?? self::EMPTY_USAGE;
    }

    /** 日月共用一次扫描，失败和已停止请求也占次数。工具渠道与未发出的拒绝请求不消耗模型额度。 */
    private function usage(array $uids, array $channels = self::CHANNELS): array
    {
        if (!$uids || !$channels) return [];
        $now = now();
        $day = $now->copy()->startOfDay();
        $rows = DB::table('erp_ai_invocation_logs')->whereIntegerInRaw('user_legacy_id', $uids)
            ->whereIn('channel', $channels)->where('status', '!=', 'denied')->where('created_at', '>=', $now->startOfMonth())
            // 日志表默认排序规则不区分大小写，需与模型目录的精确匹配一致。
            ->selectRaw('user_legacy_id, CAST(service_code AS BINARY) AS service_code, CAST(model_name AS BINARY) AS model_name')
            ->selectRaw('COUNT(*) AS month_calls, SUM(total_tokens) AS month_tokens,
                SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS today_calls,
                SUM(CASE WHEN created_at >= ? THEN total_tokens ELSE 0 END) AS today_tokens', [$day, $day])
            ->groupByRaw('user_legacy_id, CAST(service_code AS BINARY), CAST(model_name AS BINARY)')->get();
        $usage = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_legacy_id;
            $usage[$uid] ??= self::EMPTY_USAGE;
            $key = $row->service_code.'::'.$row->model_name;
            foreach (['today', 'month'] as $period) {
                $calls = (int) $row->{$period.'_calls'};
                $tokens = (int) $row->{$period.'_tokens'};
                $usage[$uid][$period]['calls'] += $calls;
                $usage[$uid][$period]['tokens'] += $tokens;
                if ($calls && (string) $row->service_code !== '' && (string) $row->model_name !== '') {
                    $usage[$uid][$period]['by_model'][$key] = compact('calls', 'tokens');
                }
            }
        }
        return $usage;
    }

    /** 工作台、员工用量筛选及出站拦截共用同一口径。只在已知实际 Token 后扣量。 */
    private function quota(array $usage, array $limits, ?string $key = null): array
    {
        $view = ['exhausted' => false, 'near_limit' => false];
        foreach (['today' => 'daily', 'month' => 'monthly'] as $period => $prefix) {
            $used = $key === null ? $usage[$period] : ($usage[$period]['by_model'][$key] ?? []);
            foreach (['calls', 'tokens'] as $unit) {
                $count = $used[$unit] ?? 0;
                $limit = $limits[$prefix.'_'.$unit] ?? null;
                $view[$period][$unit] = $count;
                $view[$period][$unit.'_limit'] = $limit;
                $view[$period][$unit.'_remaining'] = $limit === null ? null : max(0, $limit - $count);
                if ($limit !== null && $count >= $limit) $view['exhausted'] = true;
                if ($limit !== null && $count * 5 >= $limit * 4) $view['near_limit'] = true;
            }
        }
        return $view;
    }

    private function quotaError(array $view, ?string $name, int $requiredCalls): ?string
    {
        $model = $name === null ? '全部模型' : "模型「{$name}」";
        $hint = $name === null ? '请联系管理员调整额度。' : '请切换其他可用模型或联系管理员调整额度。';
        foreach (['today' => '今日', 'month' => '本月'] as $period => $label) {
            foreach (['calls' => '调用次数', 'tokens' => ' Token 用量'] as $unit => $metric) {
                $limit = $view[$period][$unit.'_limit'];
                $used = $view[$period][$unit];
                if ($limit === null) continue;
                $suffix = $unit === 'calls' ? ' 次' : ' Token';
                if ($used >= $limit) return "{$label}{$model}{$metric}已达上限（{$used}/{$limit}{$suffix}），{$hint}";
                if ($unit === 'calls' && $used + $requiredCalls > $limit) {
                    return "{$label}{$model}剩余调用次数不足（已用 {$used}/{$limit} 次，本次需要 {$requiredCalls} 次），{$hint}";
                }
            }
        }
        return null;
    }

    public function assertCanInvokeModel(
        object $user, string $serviceCode, string $modelName, string $channel = 'pc_chat', bool $isVisionRelay = false,
        int $requiredCalls = 1, int $requiredModelCalls = 1,
        int $pendingTokens = 0, int $pendingModelTokens = 0,
    ): array {
        abort_unless(in_array($channel, self::CHANNELS, true), 422, '模型调用渠道无效。');
        $catalog = $this->catalog();
        $policy = $this->resolveEffectivePolicy($user, $catalog);
        $key = $serviceCode.'::'.$modelName;
        $authorized = in_array($key, $policy['allowed_models'], true);
        if (!$authorized && $isVisionRelay && $policy['allow_vision_relay']) {
            foreach ($catalog as $model) {
                if ($this->modelKey($model) === $key && $model['supports_vision']) {
                    $authorized = true;
                    break;
                }
            }
        }
        if (!$authorized) {
            if (!in_array($key, $this->catalogKeys($catalog), true)) {
                // 未知键可能来自未来外部渠道，拒绝时不记录或回显客户端自由输入。
                $this->deny($user, $channel, '', '', 403, '当前账号无权使用该模型，请切换至已授权模型或联系管理员开通。');
            }
            $this->deny($user, $channel, $serviceCode, $modelName, 403,
                "当前账号无权使用模型「{$modelName}」，请在顶部切换至已授权模型或联系管理员开通。");
        }
        if ($policy['unrestricted']) return $policy;
        $limits = $policy['model_limits'][$key] ?? [];
        if (!array_filter(array_intersect_key($policy, self::LIMITS)) && !$limits) return $policy;

        $usage = $this->usageSummaryForUser((int) $user->legacy_id);
        // 主模型多轮工具调用合并记一条日志，下一轮发送前把本轮已知、尚未落账的消耗算在内。
        foreach (['today', 'month'] as $period) {
            $usage[$period]['tokens'] += max(0, $pendingTokens);
            $usage[$period]['by_model'][$key]['tokens'] = ($usage[$period]['by_model'][$key]['tokens'] ?? 0)
                + max(0, $pendingModelTokens);
        }
        $error = $this->quotaError($this->quota($usage, $policy), null, $requiredCalls)
            ?? $this->quotaError($this->quota($usage, $limits, $key), $modelName, $requiredModelCalls);
        if ($error !== null) $this->deny($user, $channel, $serviceCode, $modelName, 429, $error);
        return $policy;
    }

    private function deny(object $user, string $channel, string $code, string $model, int $status, string $message): never
    {
        // 调用方在消息事务之前预检。拒绝日志不含问题、附件、请求头或上游响应。
        $errorCode = $status === 403 ? 'model_denied' : 'quota_exceeded';
        AiInvocationLog::create([
            'trace_id' => (string) Str::uuid(), 'channel' => $channel, 'user_legacy_id' => $user->legacy_id,
            'user_name' => $this->name($user), 'service_code' => mb_substr($code, 0, 64), 'model_name' => mb_substr($model, 0, 120),
            'status' => 'denied', 'error_code' => $errorCode,
        ]);
        abort($status, $message, ['X-AI-Error-Code' => $errorCode]);
    }

    public function userQuotaView(object $user, array $allCatalogModels, ?array $effective = null): array
    {
        $effective ??= $this->resolveEffectivePolicy($user, $allCatalogModels);
        $usage = $this->usageSummaryForUser((int) $user->legacy_id);
        $total = $this->quota($usage, $effective);
        $models = [];
        foreach ($effective['allowed_models'] as $key) {
            [$code, $name] = explode('::', $key, 2);
            $quota = $this->quota($usage, $effective['model_limits'][$key] ?? [], $key);
            $quota['exhausted'] = $total['exhausted'] || $quota['exhausted'];
            $models[] = ['key' => $key, 'service_code' => $code, 'model_name' => $name] + $quota;
        }
        return $total + ['unrestricted' => $effective['unrestricted'], 'models' => $models];
    }

    /** 批量还原 AuthContextService::roleCodes 的启用角色、历史超管组和部门负责人身份，避免逐员工查库。 */
    private function employeeRoles(array $uids, array $roles): array
    {
        $names = array_column($roles, 'name', 'code');
        $assignments = DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('r.enabled', true)->whereIntegerInRaw('ur.user_legacy_id', $uids)
            ->orderBy('r.id')->get(['ur.user_legacy_id', 'r.code']);
        $byUser = [];
        foreach ($assignments as $row) $byUser[$row->user_legacy_id][$row->code] = $names[$row->code] ?? $row->code;
        if (isset($names['department_principal'])) {
            $principals = DB::table('erp_department_users')->where('is_principal', true)
                ->whereIntegerInRaw('user_legacy_id', $uids)->pluck('user_legacy_id');
            foreach ($principals as $uid) $byUser[$uid]['department_principal'] = $names['department_principal'];
        }
        return $byUser;
    }

    public function listUsageUsers(array $filters, object $actor): array
    {
        $scope = $this->access->modelUsageScope($actor);
        abort_unless($scope, 403, '没有员工模型用量管理权限。');
        $filters = Validator::make($filters, [
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|between:1,100',
            'keyword' => 'nullable|string|max:255', 'role' => 'nullable|string|max:80',
            'filter' => 'nullable|in:has_override,near_limit,active_month',
        ])->validate();
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 10);
        $keyword = trim($filters['keyword'] ?? '');
        $role = trim($filters['role'] ?? '');
        $employees = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')->where('legacy_id', '>', 0)
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])
            ->when($scope === 'department', fn ($q) => $q->whereIntegerInRaw('legacy_id', $this->storage->managedUserIds($actor) ?? []))
            ->get(['legacy_id', 'nickname', 'username', 'auth_group_names']);
        $uids = $employees->pluck('legacy_id')->all();
        $usage = $this->usage($uids);
        $roles = $this->roles();
        $assignments = $this->employeeRoles($uids, $roles);
        $catalog = $this->catalog();
        $keys = $this->catalogKeys($catalog);
        $row = $this->config()->first(['business_version', 'config_json']);
        $config = $this->readConfig($row);
        $kpi = ['scope' => $scope, 'total_users' => count($uids), 'active_users' => 0, 'month_calls' => 0,
            'month_tokens' => 0, 'override_users' => 0];
        $items = [];
        foreach ($employees as $user) {
            $uid = (int) $user->legacy_id;
            $summary = $usage[$uid] ?? self::EMPTY_USAGE;
            $month = $summary['month'];
            $override = $config['user_overrides'][$uid] ?? null;
            // 汇总不随分页、姓名、角色或用量筛选变化，也不含范围外的历史账号。
            $kpi['active_users'] += (int) ($month['calls'] > 0);
            $kpi['override_users'] += (int) ($override !== null);
            $kpi['month_calls'] += $month['calls'];
            $kpi['month_tokens'] += $month['tokens'];
            $name = $this->name($user);
            if ($keyword !== '' && mb_stripos($name."\n".$user->username, $keyword) === false) continue;
            $assigned = $assignments[$uid] ?? [];
            if ($user->username === 'admin' || in_array('Admin group', json_decode($user->auth_group_names ?: '[]', true) ?: [], true)) {
                $assigned['admin'] ??= '超级管理员';
            }
            if ($role !== '' && !isset($assigned[$role])) continue;
            $super = isset($assigned['admin']);
            $policy = $this->effective($uid, $super, array_keys($assigned), $keys, $config);
            $near = $this->quota($summary, $policy)['near_limit'];
            foreach ($policy['model_limits'] as $key => $limits) {
                if ($near) break;
                $near = $this->quota($summary, $limits, $key)['near_limit'];
            }
            $include = match ($filters['filter'] ?? '') {
                'has_override' => $override !== null, 'near_limit' => $near, 'active_month' => $month['calls'] > 0,
                default => true,
            };
            if (!$include) continue;
            $top = $month['by_model'];
            uasort($top, fn ($a, $b) => $b['tokens'] <=> $a['tokens'] ?: $b['calls'] <=> $a['calls']);
            $items[] = [
                'user_legacy_id' => $uid, 'user_name' => $name, 'username' => $user->username,
                'roles' => array_map(fn ($code, $name) => compact('code', 'name'), array_keys($assigned), array_values($assigned)),
                'effective_model_count' => count($policy['allowed_models']), 'total_model_count' => count($keys),
                'allow_all_models' => $policy['allow_all_models'], 'has_override' => $override !== null, 'override' => $this->policyPayload($override),
                'today_calls' => $summary['today']['calls'], 'today_tokens' => $summary['today']['tokens'],
                'month_calls' => $month['calls'], 'month_tokens' => $month['tokens'],
                'daily_calls_limit' => $policy['daily_calls'], 'monthly_calls_limit' => $policy['monthly_calls'],
                'daily_tokens_limit' => $policy['daily_tokens'], 'monthly_tokens_limit' => $policy['monthly_tokens'],
                'self_service_enabled' => $policy['self_service_token']['enabled'], 'near_limit' => $near,
                'by_model_month' => (object) array_slice($top, 0, 3, true), 'can_override' => $scope === 'all' || !$super,
            ];
        }
        usort($items, fn ($a, $b) => $b['month_tokens'] <=> $a['month_tokens'] ?: $a['user_legacy_id'] <=> $b['user_legacy_id']);
        return [
            'items' => $page > count($items) ? [] : array_slice($items, ($page - 1) * $perPage, $perPage),
            'total' => count($items), 'page' => $page, 'per_page' => $perPage, 'kpi' => $kpi,
            'business_version' => (int) ($row->business_version ?? 0), 'catalog_models' => $catalog, 'roles' => $roles,
            'permissions' => ['model_policy_manage' => $scope === 'all', 'model_usage_scope' => $scope],
        ];
    }
}
