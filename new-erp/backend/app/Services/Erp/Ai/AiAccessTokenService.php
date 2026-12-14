<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiAccessToken, AiInvocationLog};
use App\Services\Erp\AuthContextService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, DB, Validator};
use Symfony\Component\HttpFoundation\IpUtils;

/** 外部接入密钥与 ERP 登录令牌分开签发、分开鉴权，绝不回退到浏览器身份。 */
final class AiAccessTokenService
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiToolAccess $access,
        private readonly AiToolRegistry $tools,
        private readonly AiToolAudit $audit,
    ) {}

    public function listTokens(array $filters, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        $filters = $this->pageFilters($filters, ['status' => 'nullable|in:active,expired,revoked']);
        $now = now();
        $active = fn ($q) => $q->whereNull('revoked_at')->where(
            fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now)
        );
        $query = AiAccessToken::query();
        if (($filters['keyword'] ?? '') !== '') {
            $like = '%'.addcslashes($filters['keyword'], '\\%_').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('token_prefix', 'like', $like)
                ->orWhere('user_name_snapshot', 'like', $like));
        }
        match ($filters['status'] ?? null) {
            'active' => $active($query),
            'expired' => $query->whereNull('revoked_at')->where('expires_at', '<=', $now),
            'revoked' => $query->whereNotNull('revoked_at'),
            default => null,
        };
        $page = $query->orderByDesc('id')->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
        $logs = AiInvocationLog::query()->whereIn('channel', ['mcp', 'openapi'])->where('created_at', '>=', $now->copy()->subDays(7));

        return [
            'items' => array_map(fn ($token) => $this->describe($token, $now), $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'kpi' => [
                'active_count' => $active(AiAccessToken::query())->count(),
                'calls_7d' => $logs->count(), 'denied_7d' => $logs->where('status', 'denied')->count(),
            ],
        ];
    }

    public function searchEmployees(array $filters, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        $filters = $this->pageFilters($filters);
        $query = $this->employees();
        if (($filters['keyword'] ?? '') !== '') {
            $like = '%'.addcslashes($filters['keyword'], '\\%_').'%';
            $query->where(fn ($q) => $q->where('nickname', 'like', $like)->orWhere('username', 'like', $like));
        }
        $page = $query->orderBy('legacy_id')->paginate($filters['per_page'], ['legacy_id', 'nickname', 'username', 'status'], 'page', $filters['page']);
        return [
            'items' => array_map(fn ($user) => [
                'legacy_id' => (int) $user->legacy_id, 'name' => $this->name($user),
                'username' => $user->username, 'status' => $user->status,
            ], $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ];
    }

    public function issueToken(array $input, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        $data = $this->validateInput($input);
        $plain = 'jterp_pat_'.bin2hex(random_bytes(20));
        $token = DB::transaction(function () use ($data, $actor, $plain) {
            $user = $this->employee((int) $data['user_legacy_id'], true);
            abort_unless($user, 422, '请选择在职且已启用的员工。');
            $token = AiAccessToken::create($this->attributes($data, $actor, $user) + [
                'token_prefix' => substr($plain, 0, 16), 'token_hash' => hash('sha256', $plain),
                'user_legacy_id' => $user->legacy_id, 'user_name_snapshot' => $this->name($user),
                'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $this->name($actor),
                'business_version' => 1,
            ]);
            $this->audit->change('issue', $token, $actor);
            return $token;
        }, 3);

        // 不信任来路 Host 拼接含 Authorization 的客户端配置，防止把 PAT 发往被替换的服务器。
        $base = rtrim((string) config('app.url'), '/').'/api/v1/erp/ai';
        $headers = ['Authorization' => 'Bearer '.$plain];
        $server = ['url' => $base.'/mcp', 'headers' => $headers];
        return $this->describe($token, now()) + [
            'plain_token' => $plain,
            'mcp_config' => [
                'workbuddy' => ['mcpServers' => ['jiantan-erp' => ['type' => 'streamableHttp'] + $server]],
                'cursor' => ['mcpServers' => ['jiantan-erp' => $server]],
                'gemini' => ['mcpServers' => ['jiantan-erp' => ['httpUrl' => $base.'/mcp', 'headers' => $headers]]],
            ],
            'openapi_url' => $base.'/openapi.json',
        ];
    }

    public function updateToken(int $id, array $input, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        $data = $this->validateInput($input, true);
        return DB::transaction(function () use ($id, $data, $actor): array {
            $token = $this->lockToken($id, (int) $data['business_version']);
            // 明文一旦交给原持有人，改绑另一位员工会把其权限交给原持有人，必须重新签发。
            abort_if(isset($data['user_legacy_id']) && (int) $data['user_legacy_id'] !== (int) $token->user_legacy_id,
                422, '更换绑定员工请吊销原密钥后重新签发。');
            $user = $this->employee((int) $token->user_legacy_id, true);
            abort_unless($user, 422, '绑定员工已离职或停用，请吊销该密钥。');
            $token->update($this->attributes($data, $actor, $user, $token) + ['business_version' => $token->business_version + 1]);
            $this->audit->change('update', $token, $actor);
            return $this->describe($token, now());
        }, 3);
    }

    public function revokeToken(int $id, int $businessVersion, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        return DB::transaction(function () use ($id, $businessVersion, $actor): array {
            $token = $this->lockToken($id, $businessVersion);
            $name = $this->name($actor);
            $token->update([
                'revoked_at' => now(), 'revoked_by_legacy_id' => $actor->legacy_id, 'revoked_by_name' => $name,
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name, 'business_version' => $businessVersion + 1,
            ]);
            $this->audit->change('revoke', $token, $actor);
            return $this->describe($token, now());
        }, 3);
    }

    /** @return array{AiAccessToken, object, array} */
    public function authenticateRequest(Request $request, string $channel): array
    {
        $started = microtime(true);
        $ip = $request->ip();
        $headers = $request->headers->all('authorization');
        $token = null;
        if (count($headers) === 1 && preg_match('/\A(?i:Bearer) +(jterp_pat_[0-9a-f]{40})\z/', $headers[0], $matches)) {
            $token = AiAccessToken::query()->where('token_hash', hash('sha256', $matches[1]))->first();
        }
        $deny = function (int $status, string $reason, string $message) use ($started, $channel, $ip, $token): never {
            // 无效密钥绝不记录原文、原始前缀或请求体，已知密钥仅使用数据库中的身份快照。
            $this->audit->record($channel, 'denied', null, $token, $ip, (int) round((microtime(true) - $started) * 1000), null, $reason);
            abort($status, $message);
        };
        if (!$token) $deny(401, 'invalid_token', '请提供有效的 Bearer 接入密钥。');
        if ($token->revoked_at) $deny(401, 'revoked_token', '接入密钥已吊销。');
        if ($token->expires_at && $token->expires_at->lte(now())) $deny(401, 'expired_token', '接入密钥已过期。');
        if (!in_array($channel, ['mcp', 'openapi'], true) || !is_array($token->channels_json)
            || !array_is_list($token->channels_json) || !in_array($channel, $token->channels_json, true)) {
            $deny(403, 'channel_denied', '此接入密钥未开放当前通道。');
        }
        if (!in_array($token->max_security_level, ['L1', 'L2'], true) || !is_array($token->allowed_tools_json)
            || !array_is_list($token->allowed_tools_json)) {
            $deny(403, 'scope_denied', '此接入密钥的授权范围无效。');
        }
        if (!$this->ipAllowed($ip, $token->ip_whitelist_json)) $deny(403, 'ip_denied', '来源 IP 不在接入白名单。');
        if (!$this->withinRateLimit($token)) $deny(429, 'rate_limited', '已超过接入密钥每分钟频次限制。');
        $user = $this->employee((int) $token->user_legacy_id);
        if (!$user) $deny(403, 'employee_inactive', '绑定员工已离职或停用。');
        $permissions = $this->auth->permissionCodes($user);

        // 限流锁等待期间可能被吊销、过期或缩权，旧的权限快照不能用于本次调用。
        $now = now();
        $current = AiAccessToken::query()->whereKey($token->id)->whereNull('revoked_at')->where('business_version', $token->business_version);
        if (($token->expires_at && $token->expires_at->lte($now)) || !$current->exists()) {
            $deny(401, 'token_changed', '接入密钥已失效或配置已变化。');
        }
        // 条件更新避免并发首访反复写同一行。使用记录不改变配置版本，不能覆盖并发的吊销或权限调整。
        $threshold = $now->copy()->subMinute();
        if (!$token->last_used_at || $token->last_used_at->lt($threshold)) {
            $current->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', $threshold))
                ->toBase()->update(['last_used_at' => $now, 'last_used_ip' => $ip]);
        }
        return [$token, $user, $permissions];
    }

    private function withinRateLimit(AiAccessToken $token): bool
    {
        // 两个通道共享固定分钟窗口。文件缓存的 increment 并非原子操作，统一在短锁内更新。
        // 每把密钥复用一个键，避免在数据库缓存中每分钟生成无人再读取的过期行。
        $key = 'erp:ai:pat:'.$token->id;
        try {
            return Cache::lock($key.':lock', 5)->block(2, function () use ($key, $token): bool {
                $minute = intdiv(time(), 60);
                $window = Cache::get($key);
                $used = ($window['minute'] ?? null) === $minute ? (int) $window['used'] : 0;
                return $used < $token->rate_limit_per_min && Cache::put($key, ['minute' => $minute, 'used' => $used + 1], 90);
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function ipAllowed(?string $ip, mixed $list): bool
    {
        if ($list === null || $list === []) return true;
        if (!is_array($list) || !array_is_list($list) || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
        foreach ($list as $entry) {
            if (is_string($entry) && $this->validIpRule($entry) && IpUtils::checkIp($ip, $entry)) return true;
        }
        return false;
    }

    private function validIpRule(string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP)) return true;
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, '');
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && preg_match('/\A(?:[0-9]|[12][0-9]|3[0-2])\z/', $prefix) === 1;
    }

    private function employees(): Builder
    {
        return DB::table('erp_legacy_admin_users')->where('legacy_id', '>', 0)
            ->whereNull('deleted_at')->whereIn('status', ['normal', 'active']);
    }

    private function employee(int $id, bool $lock = false): ?object
    {
        $query = $this->employees()->where('legacy_id', $id);
        if ($lock) $query->sharedLock();
        $user = $query->first(['legacy_id', 'nickname', 'username', 'auth_group_names', 'status', 'deleted_at']);
        return $user && $this->auth->isActiveUser($user) ? $user : null;
    }

    private function name(object $user): string
    {
        return mb_substr((string) (($user->nickname ?? '') ?: ($user->username ?? '')), 0, 100);
    }

    private function pageFilters(array $input, array $extra = []): array
    {
        return Validator::make($input, $extra + [
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
            'keyword' => 'nullable|string|max:160',
        ])->validate() + ['page' => 1, 'per_page' => 10];
    }

    private function lockToken(int $id, int $version): AiAccessToken
    {
        $token = AiAccessToken::query()->lockForUpdate()->findOrFail($id);
        abort_if($token->revoked_at, 409, '接入密钥已吊销。');
        abort_if((int) $token->business_version !== $version, 409, '接入密钥配置已变化，请刷新后重试。');
        return $token;
    }

    private function validateInput(array $input, bool $updating = false): array
    {
        $required = $updating ? 'sometimes|required' : 'required';
        return Validator::make($input, [
            'business_version' => $updating ? 'required|integer|min:1|regex:/^[0-9]+$/D' : 'prohibited',
            'name' => $required.'|string|max:100',
            'user_legacy_id' => $required.'|integer|min:1|regex:/^[0-9]+$/D',
            'channels' => $required.'|array|list|min:1|max:2', 'channels.*' => 'required|string|distinct:strict|in:mcp,openapi',
            'max_security_level' => 'sometimes|required|string|in:L1,L2',
            'allowed_tools' => $required.'|array|list|min:1|max:500', 'allowed_tools.*' => 'required|string|distinct:strict|max:80',
            'rate_limit_per_min' => 'sometimes|required|integer|min:1|max:4294967295|regex:/^[0-9]+$/D',
            'ip_whitelist' => 'nullable|array|list|max:100',
            'ip_whitelist.*' => ['bail', 'required', 'string', 'max:64', 'distinct:strict', function ($attribute, $value, $fail) {
                if (!$this->validIpRule($value)) $fail('IP 白名单只支持单个 IP 或 IPv4 CIDR。');
            }],
            'expires_at' => 'nullable|string|max:64|date|after:now',
        ])->validate();
    }

    private function attributes(array $data, object $actor, object $user, ?AiAccessToken $current = null): array
    {
        $level = $data['max_security_level'] ?? $current?->max_security_level ?? 'L1';
        $allowed = $data['allowed_tools'] ?? $current?->allowed_tools_json ?? [];
        $effective = $this->tools->availableForExternalToken($user, $this->auth->permissionCodes($user), $allowed, $level);
        abort_if(!$allowed || array_diff($allowed, array_keys($effective)), 422, '所选工具超出员工权限、密钥等级或外部开放范围。');
        $expires = $current?->expires_at;
        if (array_key_exists('expires_at', $data)) {
            $expires = $data['expires_at'] === null ? null : Carbon::parse($data['expires_at'])->setTimezone(config('app.timezone'));
            abort_if($expires && $expires->getTimestamp() > 2147483647, 422, '过期时间不能超过 MySQL TIMESTAMP 上限（2038-01-19 03:14:07 UTC）。');
        }
        return [
            'name' => trim($data['name'] ?? $current->name),
            'channels_json' => $data['channels'] ?? $current->channels_json,
            'max_security_level' => $level, 'allowed_tools_json' => $allowed,
            'rate_limit_per_min' => (int) ($data['rate_limit_per_min'] ?? $current?->rate_limit_per_min ?? 30),
            'ip_whitelist_json' => array_key_exists('ip_whitelist', $data) ? $data['ip_whitelist'] : $current?->ip_whitelist_json,
            'expires_at' => $expires, 'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $this->name($actor),
        ];
    }

    private function describe(AiAccessToken $token, Carbon $now): array
    {
        $result = $token->toArray();
        foreach (['channels', 'allowed_tools', 'ip_whitelist'] as $field) {
            $result[$field] = $result[$field.'_json'] ?? [];
            unset($result[$field.'_json']);
        }
        $result['status'] = $token->revoked_at ? 'revoked' : ($token->expires_at?->lte($now) ? 'expired' : 'active');
        return $result;
    }
}
