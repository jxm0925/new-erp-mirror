<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\ErpSsoException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\LegacySsoService;
use App\Services\Erp\RbacBootstrapService;
use App\Services\Erp\RbacUserRoleOwnershipService;
use App\Services\Erp\SystemAdministrationApplicationService;
use App\Services\Erp\SystemSettingService;
use App\Services\ErpAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login(Request $request, ErpAuthService $auth, RbacBootstrapService $rbac)
    {
        $data = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);
        $admin = $auth->authenticate($data['username'], $data['password']);
        abort_if(!$admin, 422, '账号或密码错误');

        $rbac->bootstrap();
        // 沿用 ensureUserRole 的账号行锁直到签发完成，避免在离职已清除令牌后插入新会话。
        return DB::transaction(function () use ($admin) {
            $this->ensureUserRole((int) $admin['id']);

            return $this->issueSession((int) $admin['id'], app(AuthContextService::class));
        }, 3);
    }

    public function sso(Request $request, LegacySsoService $sso, RbacBootstrapService $rbac, AuthContextService $authContext)
    {
        $data = $request->validate([
            'ticket' => 'required|string|max:16384',
        ]);

        $rbac->bootstrap();
        try {
            return DB::transaction(function () use ($sso, $data, $request, $authContext) {
                $legacyId = $sso->consume($data['ticket'], $request->ip());
                return $this->issueSession($legacyId, $authContext);
            }, 5);
        } catch (ErpSsoException $exception) {
            abort($exception->httpStatus(), $exception->getMessage());
        }
    }

    public function me(Request $request, AuthContextService $auth, RbacBootstrapService $rbac)
    {
        $rbac->bootstrap();
        $user = $auth->currentUser($request);
        abort_if(!$user, 401, '未登录或登录已过期');
        unset($user->password_hash, $user->legacy_payload);

        return response()->json([
            'user' => $user,
            'data_scope' => $auth->dataScope($user),
            'permissions' => $auth->permissionCodes($user),
            'menus' => $auth->menuTree($user),
            'is_super_admin' => $auth->isSuperAdmin($user),
            'is_department_principal' => $auth->isDepartmentPrincipal($user),
            'realtime' => $this->realtimeConfig(),
        ]);
    }

    public function changePassword(Request $request, SystemAdministrationApplicationService $accounts)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|max:128|confirmed|different:current_password',
        ], [
            'current_password.required' => '请输入当前密码。',
            'password.required' => '请输入新密码。',
            'password.min' => '新密码至少需要 8 个字符。',
            'password.max' => '新密码不能超过 128 个字符。',
            'password.confirmed' => '两次输入的新密码不一致。',
            'password.different' => '新密码不能与当前密码相同。',
        ]);
        $actor = $request->user();
        $key = 'erp:change-password:'.$actor->legacy_id;
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, '操作过于频繁，请稍后再试。');
        RateLimiter::hit($key, 60);
        $accounts->changeOwnPassword($actor, $data['current_password'], $data['password']);

        return response()->json(['message' => '密码已修改，请重新登录。']);
    }

    public function logout(Request $request)
    {
        if ($token = $request->bearerToken()) {
            DB::table('erp_auth_tokens')->where('token_hash', hash('sha256', $token))->delete();
        }
        return response()->json(['message' => '已退出登录']);
    }

    private function ensureUserRole(int $legacyId): void
    {
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $legacyId)->lockForUpdate()->first();
        if (!$user) return;
        // Managed local assignments are authoritative. Login must not add a
        // default production role after an administrator removed it explicitly.
        if ($user->local_managed ?? false) return;

        $groups = json_decode($user->auth_group_names ?: '[]', true) ?: [];
        $legacyPayload = json_decode($user->legacy_payload ?: '{}', true) ?: [];
        $isPrincipal = DB::table('erp_department_users')->where('user_legacy_id', $legacyId)->where('is_principal', true)->exists();
        $roleCode = app(SystemSettingService::class)->ssoRole(
            $user->username, $groups, (bool) ($legacyPayload['is_super_admin'] ?? false),
            $isPrincipal, (bool) ($user->is_sales ?? false)
        );

        // 登录映射只替换来源授权，不能在改组后继续累加旧角色，也不能撤销人工或部门授权。
        app(RbacUserRoleOwnershipService::class)->syncSsoRole($legacyId, $roleCode);
    }

    private function realtimeConfig(): array
    {
        $key = trim((string) config('reverb.apps.apps.0.key', ''));
        if ($key === '') {
            $key = trim((string) config('broadcasting.connections.reverb.key', ''));
        }
        $path = trim((string) config('reverb.servers.reverb.path', ''));

        return [
            'key' => $key,
            'path' => $path === '' ? '' : '/'.trim($path, '/'),
        ];
    }

    private function issueSession(int $legacyId, AuthContextService $authContext)
    {
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $legacyId)->first();
        abort_if(!$user, 409, '新 ERP 未找到当前登录身份。');
        abort_unless($authContext->isActiveUser($user), 403, '该账号已停用，不能登录。');
        unset($user->password_hash, $user->legacy_payload);

        // 顺手清理该账号已过期的令牌，避免令牌表无限增长。
        DB::table('erp_auth_tokens')->where('user_legacy_id', $legacyId)->whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
        $plainToken = Str::random(64);
        DB::table('erp_operation_logs')->insert([
            'module' => 'auth', 'action' => 'login', 'target_type' => 'admin_user', 'target_id' => $legacyId,
            'reason' => mb_substr('登录 IP '.(request()->ip() ?: '未知'), 0, 200),
            'operator_id' => $legacyId, 'operator_name' => $user->nickname ?: $user->username, 'created_at' => now(),
        ]);
        DB::table('erp_auth_tokens')->insert([
            'user_legacy_id' => $legacyId,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'token' => $plainToken,
            'user' => $user,
            'data_scope' => $authContext->dataScope($user),
            'permissions' => $authContext->permissionCodes($user),
            'menus' => $authContext->menuTree($user),
            'is_super_admin' => $authContext->isSuperAdmin($user),
            'is_department_principal' => $authContext->isDepartmentPrincipal($user),
            'realtime' => $this->realtimeConfig(),
        ]);
    }
}
