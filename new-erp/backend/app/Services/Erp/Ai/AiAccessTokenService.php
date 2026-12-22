<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiAccessToken, AiInvocationLog};
use App\Services\Erp\AuthContextService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder as TokenQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, DB, Validator};
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/** 外部接入密钥与 ERP 登录令牌分开签发、分开鉴权，绝不回退到浏览器身份。 */
final class AiAccessTokenService
{
    private const EMPLOYEE_FIELDS = ['legacy_id', 'nickname', 'username', 'auth_group_names', 'status', 'deleted_at'];
    private const SELF_SERVICE_DISABLED = '当前角色暂未开放自助申请业务接入密钥，请联系管理员开通。';

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiToolAccess $access,
        private readonly AiToolRegistry $tools,
        private readonly AiToolAudit $audit,
        private readonly AiModelAccessPolicyService $modelPolicy,
    ) {}

    private function activeTokens(TokenQuery $query, Carbon $now): TokenQuery
    {
        return $query->whereNull('revoked_at')->where(
            fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now)
        );
    }

    public function activeCount(int $uid): int
    {
        return $this->activeTokens(AiAccessToken::query()->where('user_legacy_id', $uid), now())->count();
    }

    public function listTokens(array $filters, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        // 带个人记忆的密钥不向其他账号展示名称、前缀或接入信息，包括本人主动勾选记忆的业务密钥。
        $visible = AiAccessToken::query()->where(fn ($q) => $q->where('user_legacy_id', $actor->legacy_id)
            ->orWhereJsonDoesntContain('allowed_tools_json', AiToolRegistry::PERSONAL_MEMORY));
        $now = now();
        $logs = AiInvocationLog::query()->whereIn('channel', ['mcp', 'openapi'])->where('created_at', '>=', $now->copy()->subDays(7));
        return $this->tokenPage(clone $visible, $filters, $now) + ['kpi' => [
            'active_count' => $this->activeTokens($visible, $now)->count(),
            'calls_7d' => $logs->count(), 'denied_7d' => $logs->where('status', 'denied')->count(),
        ]];
    }

    public function listMyTokens(array $filters, object $actor): array
    {
        $user = $this->workspaceEmployee($actor);
        $policy = $this->modelPolicy->selfServicePolicy($user);
        $selection = Validator::make($filters, [
            'max_security_level' => 'sometimes|required|string|in:L1,L2',
            'channels' => 'sometimes|required|array|list|min:1|max:2',
            'channels.*' => 'required|string|distinct:strict|in:mcp,openapi',
        ])->validate();
        $level = $selection['max_security_level'] ?? ($policy['enabled'] ? $policy['max_security_level'] : 'L1');
        $channels = $selection['channels'] ?? ($policy['enabled'] ? $policy['channels'] : ['mcp']);
        $this->assertSelfServiceScope($policy, $level, $channels);
        $available = ['business' => [], 'personal' => []];
        foreach ($this->tools->externalCandidatesForUser($user, $this->auth->permissionCodes($user), $level, $channels) as $tool) {
            if ($tool['is_personal']) $available['personal'][] = $tool;
            elseif ($policy['enabled']) $available['business'][] = $tool;
        }
        $page = $this->tokenPage(AiAccessToken::query()->where('user_legacy_id', $user->legacy_id), $filters, now());
        foreach ($page['items'] as &$item) {
            $item['is_self_issued'] = $item['created_by_legacy_id'] === $item['user_legacy_id'];
            $item['can_rotate'] = $item['status'] === 'active';
            $item['can_revoke'] = $item['status'] !== 'revoked';
            $item['has_personal_tools'] = (bool) array_intersect(AiToolRegistry::PERSONAL_TOOLS, $item['allowed_tools']);
        }
        unset($item);
        return $page + ['self_service_policy' => $policy, 'available_tools' => $available,
            'active_count' => $this->activeCount((int) $user->legacy_id)];
    }

    private function tokenPage(TokenQuery $query, array $filters, Carbon $now): array
    {
        $filters = $this->pageFilters($filters, ['status' => 'nullable|in:active,expired,revoked']);
        if (($filters['keyword'] ?? '') !== '') {
            $like = '%'.addcslashes($filters['keyword'], '\\%_').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('token_prefix', 'like', $like)
                ->orWhere('user_name_snapshot', 'like', $like));
        }
        match ($filters['status'] ?? null) {
            'active' => $this->activeTokens($query, $now),
            'expired' => $query->whereNull('revoked_at')->where('expires_at', '<=', $now),
            'revoked' => $query->whereNotNull('revoked_at'),
            default => null,
        };
        $page = $query->orderByDesc('id')->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
        // 同一员工的多个密钥只按密级计算实时目录。失效密钥、离职或停用员工的实际可用工具数为 0。
        $users = $this->employees()->whereIn('legacy_id', $page->pluck('user_legacy_id')->unique())
            ->get(self::EMPLOYEE_FIELDS)->keyBy('legacy_id');
        $personalIds = $page->getCollection()->filter(fn ($token) =>
            array_intersect(AiToolRegistry::PERSONAL_TOOLS, $token->allowed_tools_json ?? []))->modelKeys();
        $rotations = $this->rotationOwners($personalIds);
        $catalogs = $items = [];
        foreach ($page->items() as $token) {
            $item = $this->describe($token, $now);
            $item['effective_tool_count'] = 0;
            $user = $users->get($token->user_legacy_id);
            if ($user && $item['status'] === 'active' && ($allowed = $this->authorizedTools($token, $rotations))) {
                $level = $token->max_security_level;
                $catalog = $catalogs[$user->legacy_id][$level] ??= array_column(
                    $this->tools->externalCandidatesForUser($user, $this->auth->permissionCodes($user), $level), 'code'
                );
                $item['effective_tool_count'] = count(array_intersect($catalog, $allowed));
            }
            $items[] = $item;
        }
        return [
            'items' => $items,
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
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

    private function validHost(string $host): bool
    {
        if (!preg_match('/\A(\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?\z/i', $host, $parts)) return false;
        if (isset($parts[2]) && ((int) $parts[2] < 1 || (int) $parts[2] > 65535)) return false;
        $name = $parts[1];
        if ($name[0] === '[') return (bool) filter_var(substr($name, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return true;

        // 避免把非法 IPv4、缩写或十六进制 IP 当成域名，再被客户端解释为另一台主机。
        return !preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)\.?\z/i', $name)
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
    }

    public function publicOrigin(?Request $request = null): string
    {
        $fallback = rtrim((string) config('app.url'), '/');
        if (!preg_match('~\A(https?)://([^/]+)(?:/[^?#\s]*)?\z~i', $fallback, $app) || !$this->validHost($app[2])) {
            $fallback = 'http://localhost';
            $app = [];
        }
        if (!$request) return $fallback;

        // 反代须覆盖外部同名转发头。只取首段，拒绝控制字符，避免在带 PAT 的配置里拼入路径或用户信息。
        $host = trim(explode(',', (string) $request->header('X-Forwarded-Host'), 2)[0], ' ');
        try {
            if (!$this->validHost($host)) {
                // getHttpHost 会规范化端口及空白，原始 Host 也必须合法。
                $raw = $request->headers->all('host');
                if ($raw && (count($raw) !== 1 || !$this->validHost($raw[0]))) return $fallback;
                $host = $request->getHttpHost();
                if (!$this->validHost($host)) return $fallback;
            }
            $secure = $request->isSecure();
        } catch (RequestExceptionInterface) {
            return $fallback;
        }
        $host = strtolower($host);
        $proto = trim(explode(',', (string) $request->header('X-Forwarded-Proto'), 2)[0], ' ');
        $local = in_array(parse_url('http://'.$host, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
        $https = $secure || (!$local && (strcasecmp($proto, 'https') === 0
            || ($app && strtolower($app[1]) === 'https' && strtolower($app[2]) === $host)));
        return ($https ? 'https://' : 'http://').$host;
    }

    private function personalScope(mixed $tools, mixed $channels, mixed $level): bool
    {
        if ($channels !== ['mcp'] || $level !== 'L1' || !is_array($tools) || !$tools
            || count($tools) > count(AiToolRegistry::PERSONAL_TOOLS) || !array_is_list($tools)) return false;
        foreach ($tools as $code) {
            if (!in_array($code, AiToolRegistry::PERSONAL_TOOLS, true)) return false;
        }
        return count(array_unique($tools)) === count($tools);
    }

    private function workspaceEmployee(object $actor, bool $lock = false): object
    {
        $uid = (int) ($actor->legacy_id ?? 0);
        abort_unless($uid > 0 && empty($actor->deleted_at) && $this->auth->isActiveUser($actor), 403, '仅在职员工可管理本人接入密钥。');
        $query = $this->employees()->where('legacy_id', $uid);
        if ($lock) $query->lockForUpdate();
        $user = $query->first(self::EMPLOYEE_FIELDS);
        abort_unless($user && ($this->auth->isSuperAdmin($user) || in_array('ai.workspace.use', $this->auth->permissionCodes($user), true)),
            403, '没有 AI 工作台使用权限。');
        return $user;
    }

    private function assertSelfServiceScope(array $policy, string $level, array $channels): void
    {
        if (!$policy['enabled']) {
            abort_unless($level === 'L1' && $channels === ['mcp'], 403, self::SELF_SERVICE_DISABLED);
            return;
        }
        abort_if($level === 'L2' && $policy['max_security_level'] !== 'L2', 422, '所选密级超过当前角色的自助签发上限。');
        abort_if(array_diff($channels, $policy['channels']), 422, '所选通道超出当前角色的自助签发范围。');
    }

    public function issueMyToken(array $input, object $actor, ?Request $request = null): array
    {
        return DB::transaction(function () use ($input, $actor, $request): array {
            // 先排他锁定员工再读取策略和有效把数，避免首次签发或并发请求同时占用最后一个名额。
            $user = $this->workspaceEmployee($actor, true);
            $uid = (int) $user->legacy_id;
            $policy = $this->modelPolicy->selfServicePolicy($user);
            $enabled = $policy['enabled'];
            $rate = $enabled ? $policy['rate_limit_per_min'] : 30;
            $data = $this->validateInput($input + [
                'user_legacy_id' => $uid, 'name' => '我的接入密钥',
                'channels' => $enabled ? $policy['channels'] : ['mcp'],
                'max_security_level' => $enabled ? $policy['max_security_level'] : 'L1',
                'rate_limit_per_min' => $rate,
            ], selfService: true);
            abort_unless((int) $data['user_legacy_id'] === $uid, 403, '仅可为本人签发密钥。');
            $level = $data['max_security_level'];
            $channels = $data['channels'];
            $selected = $data['allowed_tools'] ?? [];
            $roleDefault = !isset($data['allowed_tools']) || ($data['mode'] ?? null) === 'role_default';
            if (!$enabled) {
                abort_unless(!$roleDefault && $this->personalScope($selected, $channels, $level), 403, self::SELF_SERVICE_DISABLED);
            } else {
                abort_if($this->activeCount($uid) >= $policy['max_active_tokens'], 422, '有效密钥数已达上限，请先吊销不再使用的密钥。');
            }
            $this->assertSelfServiceScope($policy, $level, $channels);
            abort_if((int) $data['rate_limit_per_min'] > $rate, 422, "自助密钥每分钟最多调用 {$rate} 次。");

            $candidates = $this->tools->externalCandidatesForUser($user, $this->auth->permissionCodes($user), $level, $channels);
            abort_if(array_diff($selected, array_column($candidates, 'code')), 422, '所选工具超出员工权限、密钥等级或外部开放范围。');
            // 角色默认仅在签发时展开为固定清单。以后增加的新工具不自动授权，个人资料始终需要显式勾选。
            if ($roleDefault) {
                $business = array_column(array_filter($candidates, fn ($tool) => !$tool['is_personal']), 'code');
                $data['allowed_tools'] = array_values(array_unique(array_merge($business, $selected)));
            }
            abort_if(!$data['allowed_tools'], 422, '当前角色没有可对外开放的工具，请联系管理员开通。');

            if ($enabled && $policy['default_expires_days'] !== null) {
                $latest = now()->addDays($policy['default_expires_days']);
                $data['expires_at'] ??= $latest->toDateTimeString();
                abort_if(Carbon::parse($data['expires_at'])->gt($latest), 422, '有效期超过当前角色的自助签发上限。');
            }
            return $this->createToken($data, $user, $user, $request);
        }, 3);
    }

    public function issueToken(array $input, object $actor, ?Request $request = null): array
    {
        // 普通员工只可为本人生成个人库、个人记忆或二者组合的 MCP 密钥。工作台权限、工具开关和角色范围
        // 仍由 attributes 通过实时目录复核，不能借此授予其他工具或管理权限。
        $manager = $this->access->canManageTokens($actor);
        if (!$manager) {
            abort_unless((int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at) && $this->auth->isActiveUser($actor)
                && $this->personalScope($input['allowed_tools'] ?? null, $input['channels'] ?? null, $input['max_security_level'] ?? 'L1'),
                403, '仅可为本人签发个人知识库或个人记忆专用的 L1 MCP 密钥。');
        }
        $data = $this->validateInput($input);
        if (!$manager) {
            $data['rate_limit_per_min'] ??= 30;
            abort_if((int) $data['rate_limit_per_min'] > 30, 422, '个人专用密钥每分钟最多调用 30 次。');
            $data['max_security_level'] ??= 'L1';
            return $this->issueMyToken($data, $actor, $request);
        }
        return DB::transaction(function () use ($data, $actor, $request) {
            $user = $this->employee((int) $data['user_legacy_id'], true);
            abort_unless($user, 422, '请选择在职且已启用的员工。');
            return $this->createToken($data, $actor, $user, $request);
        }, 3);
    }

    private function createToken(array $data, object $actor, object $user, ?Request $request): array
    {
        $plain = 'jterp_pat_'.bin2hex(random_bytes(20));
        $token = AiAccessToken::create($this->attributes($data, $actor, $user) + [
            'token_prefix' => substr($plain, 0, 16), 'token_hash' => hash('sha256', $plain),
            'user_legacy_id' => $user->legacy_id, 'user_name_snapshot' => $this->name($user),
            'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $this->name($actor),
            'business_version' => 1,
        ]);
        $this->audit->change('issue', $token, $actor);
        return $this->credentialPayload($token, $plain, $request, $actor);
    }

    public function rotateToken(int $id, int $businessVersion, object $actor, ?Request $request = null): array
    {
        $manager = $this->access->canManageTokens($actor);
        abort_unless($manager || ((int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at)
            && $this->auth->isActiveUser($actor)), 403, '无权重新生成该密钥。');
        return $this->rotate($id, $businessVersion, $actor, $request, $manager ? 'manager' : 'personal');
    }

    public function rotateMyToken(int $id, int $businessVersion, object $actor, ?Request $request = null): array
    {
        return $this->rotate($id, $businessVersion, $this->workspaceEmployee($actor), $request, 'owner');
    }

    private function rotate(int $id, int $businessVersion, object $actor, ?Request $request, string $scope): array
    {
        return DB::transaction(function () use ($id, $businessVersion, $actor, $scope, $request): array {
            $token = $this->lockToken($id, $businessVersion, $actor, $scope);
            abort_if($token->expires_at && $token->expires_at->lte(now()), 422, '接入密钥已过期，请先延长有效期或重新签发。');
            // 个人工具的轮换只能由本人发起，管理员不能代为重置。
            abort_if(array_intersect(AiToolRegistry::PERSONAL_TOOLS, $token->allowed_tools_json ?? [])
                && (int) $token->user_legacy_id !== (int) $actor->legacy_id,
                403, '个人知识库或个人记忆密钥仅允许本人重新生成，不可代为重置。');
            $user = $this->employee((int) $token->user_legacy_id, true);
            abort_unless($user, 422, '绑定员工已离职或停用，请吊销该密钥。');

            $plain = 'jterp_pat_'.bin2hex(random_bytes(20));
            $token->update([
                'token_prefix' => substr($plain, 0, 16), 'token_hash' => hash('sha256', $plain),
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $this->name($actor),
                'business_version' => $businessVersion + 1,
            ]);
            $this->audit->change('rotate', $token, $actor);
            return $this->credentialPayload($token, $plain, $request, $actor);
        }, 3);
    }

    private function credentialPayload(AiAccessToken $token, string $plain, ?Request $request, object $actor): array
    {
        // 代签或代轮换的业务密钥由本人再轮换领取。各客户端模板共用占位符，响应中明文只出现一次。
        if ($token->user_legacy_id !== (int) $actor->legacy_id) {
            return $this->describe($token, now()) + ['owner_rotation_required' => true];
        }
        $base = $this->publicOrigin($request).'/api/v1/erp/ai';
        $headers = ['Authorization' => 'Bearer <你的密钥>'];
        $server = ['url' => $base.'/mcp', 'headers' => $headers];
        $http = ['mcpServers' => ['jiantan-erp' => ['type' => 'streamableHttp'] + $server]];
        $endpoints = ['mcp_url' => $base.'/mcp', 'openapi_url' => $base.'/openapi.json', 'headers' => $headers];
        return $this->describe($token, now()) + [
            'plain_token' => $plain,
            'mcp_config' => [
                'workbuddy' => $http,
                'chatgpt' => $endpoints,
                'qwen' => $http + $endpoints,
                'doubao' => $endpoints,
                'cursor' => ['mcpServers' => ['jiantan-erp' => $server]],
                'gemini' => ['mcpServers' => ['jiantan-erp' => ['httpUrl' => $base.'/mcp', 'headers' => $headers]]],
                'openapi' => $endpoints,
            ],
            'mcp_url' => $base.'/mcp',
            'openapi_url' => $base.'/openapi.json',
        ];
    }

    public function updateToken(int $id, array $input, object $actor): array
    {
        $this->access->assertManageTokens($actor);
        $data = $this->validateInput($input, true);
        return DB::transaction(function () use ($id, $data, $actor): array {
            $token = $this->lockToken($id, (int) $data['business_version'], $actor, 'manager');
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
        $manager = $this->access->canManageTokens($actor);
        abort_unless($manager || ((int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at)
            && $this->auth->isActiveUser($actor)), 403, '无权吊销该密钥。');
        return $this->revoke($id, $businessVersion, $actor, $manager ? 'manager' : 'personal');
    }

    public function revokeMyToken(int $id, int $businessVersion, object $actor): array
    {
        return $this->revoke($id, $businessVersion, $this->workspaceEmployee($actor), 'owner');
    }

    private function revoke(int $id, int $businessVersion, object $actor, string $scope): array
    {
        return DB::transaction(function () use ($id, $businessVersion, $actor, $scope): array {
            $token = $this->lockToken($id, $businessVersion, $actor, $scope);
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
        $allowed = $this->authorizedTools($token);
        if (!$allowed) $deny(403, 'scope_denied', '此接入密钥无可用的授权范围。');
        $token->allowed_tools_json = $allowed;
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

    /** 存量代签、代轮换密钥可能仍带个人工具。鉴权和列表均只取本人签发且最后由本人轮换的个人范围。 */
    private function authorizedTools(AiAccessToken $token, ?array $rotations = null): array
    {
        $allowed = $token->allowed_tools_json;
        if (!is_array($allowed) || !array_is_list($allowed) || !is_array($token->channels_json)
            || !array_is_list($token->channels_json) || !array_intersect(['mcp', 'openapi'], $token->channels_json)) return [];
        if (!array_intersect(AiToolRegistry::PERSONAL_TOOLS, $allowed)) return $allowed;
        if ($token->created_by_legacy_id !== $token->user_legacy_id || !$this->lastRotationByOwner($token, $rotations)) {
            return array_values(array_diff($allowed, AiToolRegistry::PERSONAL_TOOLS));
        }
        if ($token->channels_json !== ['mcp']) {
            return array_values(array_diff($allowed, [AiToolRegistry::PERSONAL_MEMORY]));
        }
        return $allowed;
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
        $user = $query->first(self::EMPLOYEE_FIELDS);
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

    private function lockToken(int $id, int $version, object $actor, string $scope): AiAccessToken
    {
        $query = AiAccessToken::query()->lockForUpdate();
        // 本人入口只认绑定员工，不按创建人过滤。即使是管理员，也不能借本人入口跨账号读取版本或状态。
        if ($scope === 'owner') {
            $token = $query->where('user_legacy_id', $actor->legacy_id)->findOrFail($id);
        } elseif ($scope === 'manager') {
            $token = $query->findOrFail($id);
            abort_if($token->user_legacy_id !== (int) $actor->legacy_id && in_array(AiToolRegistry::PERSONAL_MEMORY, $token->allowed_tools_json ?? [], true),
                403, '个人记忆密钥仅允许本人操作。');
        } else {
            $token = $query->where('user_legacy_id', $actor->legacy_id)->where('created_by_legacy_id', $actor->legacy_id)->find($id);
            abort_unless($token && $this->personalScope($token->allowed_tools_json, $token->channels_json, $token->max_security_level),
                403, '仅可操作本人签发的个人专用密钥。');
        }
        abort_if($token->revoked_at, 409, '接入密钥已吊销。');
        abort_if((int) $token->business_version !== $version, 409, '接入密钥配置已变化，请刷新后重试。');
        return $token;
    }

    private function validateInput(array $input, bool $updating = false, bool $selfService = false): array
    {
        $required = $updating ? 'sometimes|required' : 'required';
        $rules = [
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
        ];
        if ($selfService) {
            $rules['mode'] = 'sometimes|required|string|in:role_default,custom';
            $rules['allowed_tools'] = 'sometimes|array|list|max:500';
        }
        $data = Validator::make($input, $rules)->validate();
        abort_if(isset($data['name']) && AiToolOutput::containsCredentialValue($data['name']), 422, '请勿在名称中填写接入凭据。');
        return $data;
    }

    private function rotationOwners(array $ids): array
    {
        // 改名也会覆盖 updated_by，只有最近一次轮换的审计能确认明文归属。
        if (!$ids) return [];
        $latest = DB::table('erp_operation_logs')->where('module', 'ai')->where('action', 'rotate')
            ->where('target_type', (new AiAccessToken)->getTable())->whereIn('target_id', $ids)
            ->groupBy('target_id')->selectRaw('MAX(id)');
        return DB::table('erp_operation_logs')->whereIn('id', $latest)->pluck('operator_id', 'target_id')->all();
    }

    private function lastRotationByOwner(AiAccessToken $token, ?array $rotations = null): bool
    {
        $rotations ??= $this->rotationOwners([$token->id]);
        return !array_key_exists($token->id, $rotations) || (int) $rotations[$token->id] === $token->user_legacy_id;
    }

    private function attributes(array $data, object $actor, object $user, ?AiAccessToken $current = null): array
    {
        $level = $data['max_security_level'] ?? $current?->max_security_level ?? 'L1';
        $allowed = $data['allowed_tools'] ?? $current?->allowed_tools_json ?? [];
        $channels = $data['channels'] ?? $current?->channels_json;
        // 个人工具只能由本人明确授予。兼容历史上代签人曾持有明文的接入密钥，不允许追加个人资料。
        if (array_intersect(AiToolRegistry::PERSONAL_TOOLS, $allowed)) {
            abort_unless((int) $actor->legacy_id === (int) $user->legacy_id
                && (!$current || $current->created_by_legacy_id === (int) $user->legacy_id),
                403, '个人知识库与个人记忆仅允许使用本人签发的密钥。');
            abort_if(in_array(AiToolRegistry::PERSONAL_MEMORY, $allowed, true) && $channels !== ['mcp'],
                403, '个人记忆仅允许本人在只选 MCP 通道时使用。');
            abort_if($current && !$this->lastRotationByOwner($current), 403, '请先由本人重新生成密钥，再添加个人工具权限。');
        }
        $effective = $this->tools->availableForExternalToken($user, $this->auth->permissionCodes($user), $allowed, $level);
        abort_if(!$allowed || array_diff($allowed, array_keys($effective)), 422, '所选工具超出员工权限、密钥等级或外部开放范围。');
        $expires = $current?->expires_at;
        if (array_key_exists('expires_at', $data)) {
            $expires = $data['expires_at'] === null ? null : Carbon::parse($data['expires_at'])->setTimezone(config('app.timezone'));
            abort_if($expires && $expires->getTimestamp() > 2147483647, 422, '过期时间不能超过 MySQL TIMESTAMP 上限（2038-01-19 03:14:07 UTC）。');
        }
        return [
            'name' => trim($data['name'] ?? $current->name),
            'channels_json' => $channels,
            'max_security_level' => $level, 'allowed_tools_json' => $allowed,
            'rate_limit_per_min' => (int) ($data['rate_limit_per_min'] ?? $current?->rate_limit_per_min ?? 30),
            'ip_whitelist_json' => array_key_exists('ip_whitelist', $data) ? $data['ip_whitelist'] : $current?->ip_whitelist_json,
            'expires_at' => $expires, 'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $this->name($actor),
        ];
    }

    private function describe(AiAccessToken $token, Carbon $now): array
    {
        $result = $token->toArray();
        if (AiToolOutput::containsCredentialValue($result['name'])) $result['name'] = '[已隐藏]';
        foreach (['channels', 'allowed_tools', 'ip_whitelist'] as $field) {
            $result[$field] = $result[$field.'_json'] ?? [];
            unset($result[$field.'_json']);
        }
        $result['status'] = $token->revoked_at ? 'revoked' : ($token->expires_at?->lte($now) ? 'expired' : 'active');
        return $result;
    }
}
