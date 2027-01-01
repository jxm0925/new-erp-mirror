<?php

namespace App\Services\Erp;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Scoped]
class AuthContextService
{
    use CachesRequestReads;

    public const SUPER_ADMIN_ROLE = 'admin';
    public const DEFAULT_ADMIN_USERNAME = 'admin';

    public function currentLegacyId(Request $request): ?int
    {
        $bearer = $request->bearerToken();
        if ($bearer) {
            $hash = hash('sha256', $bearer);
            $row = DB::table('erp_auth_tokens')
                ->where('token_hash', $hash)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();
            if ($row) {
                // 来源候选、联想查询、规则读取和销售选配试算只读。仍拒绝停用账号，令牌维护留给其他请求。
                $readOnly = $request->routeIs('erp.finance.sources.resolve', 'erp.global-search', 'erp.sales.bom-options.preview',
                    'erp.shipments.order-sources', 'erp.aftersales.order-sources', 'erp.aftersales.claim-suppliers',
                    'erp.aftersales.rules', 'erp.sales.rules', 'erp.crm.rules');
                $active = DB::table('erp_legacy_admin_users')
                    ->where('legacy_id', $row->user_legacy_id)
                    ->whereIn(DB::raw('LOWER(status)'), ['normal', 'active'])
                    ->exists();
                if (! $active) {
                    if (!$readOnly) DB::table('erp_auth_tokens')->where('id', $row->id)->delete();
                    return null;
                }
                if (!$readOnly) DB::table('erp_auth_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
                return (int) $row->user_legacy_id;
            }
        }

        $header = $request->header('X-Erp-User-Id');
        if ($header && ctype_digit((string) $header) && $this->isTrustedInternalHeader($request, (string) $header)) {
            return (int) $header;
        }

        $user = $request->user();
        if ($user) {
            foreach (['source_user_id', 'legacy_admin_id', 'id'] as $field) {
                $value = $user->{$field} ?? null;
                if ($value && is_numeric($value)) return (int) $value;
            }
        }

        return null;
    }

    private function isTrustedInternalHeader(Request $request, string $legacyId): bool
    {
        $secret = (string) config('app.erp_internal_auth_secret', env('ERP_INTERNAL_AUTH_SECRET', ''));
        if ($secret === '') return false;

        $timestamp = (string) $request->header('X-Erp-Internal-Timestamp', '');
        $signature = (string) $request->header('X-Erp-Internal-Signature', '');
        if ($timestamp === '' || $signature === '' || abs(time() - (int) $timestamp) > 300) return false;

        $expected = hash_hmac('sha256', $legacyId.'|'.$timestamp, $secret);
        return hash_equals($expected, $signature);
    }

    public function currentUser(Request $request): ?object
    {
        $legacyId = $this->currentLegacyId($request);
        if (! $legacyId) return null;
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $legacyId)->first();
        return $user && $this->isActiveUser($user) ? $user : null;
    }

    public function isActiveUser(object $user): bool
    {
        return in_array(strtolower(trim((string) ($user->status ?? ''))), ['normal', 'active'], true);
    }

    /** 共用在职用户子查询，调用方继续叠加业务岗位、部门与工序范围。 */
    public static function superAdminUsers(): Builder
    {
        return DB::table('erp_legacy_admin_users as admin_user')
            ->whereNull('admin_user.deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(admin_user.status))'), ['normal', 'active'])
            ->where(function (Builder $users) {
                $users->whereRaw('BINARY admin_user.username = ?', [self::DEFAULT_ADMIN_USERNAME])
                    ->orWhereJsonContains('admin_user.auth_group_names', config('sso.legacy_admin_group'))
                    ->orWhereExists(fn (Builder $roles) => $roles->selectRaw('1')->from('erp_rbac_user_roles as ur')
                        ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                        ->whereColumn('ur.user_legacy_id', 'admin_user.legacy_id')
                        ->where('r.code', self::SUPER_ADMIN_ROLE)->where('r.enabled', true));
            });
    }

    public static function superAdminIdsQuery(): Builder
    {
        return self::superAdminUsers()->select('admin_user.legacy_id');
    }

    // 只保护默认账号本身，不能禁止管理其他获授 admin 角色的成员。
    public static function isDefaultAdministratorId(int $id): bool
    {
        return DB::table('erp_legacy_admin_users')->where('legacy_id', $id)
            ->whereRaw('BINARY username = ?', [self::DEFAULT_ADMIN_USERNAME])->exists();
    }

    public static function scheduledAdministrator(): ?object
    {
        return self::superAdminUsers()->orderByRaw('BINARY admin_user.username = ? DESC', [self::DEFAULT_ADMIN_USERNAME])
            ->orderBy('legacy_id')->first();
    }

    public function isSuperAdminUserId(int $userId): bool
    {
        return $userId > 0 && $this->rememberRead(__FUNCTION__.':'.$userId,
            fn () => self::superAdminUsers()->where('admin_user.legacy_id', $userId)->exists());
    }

    public function isSuperAdmin(object $user): bool
    {
        // 历史资料导入使用无账号 ID 的受信系统操作者，不能将它加入在线人员目录。
        if (!isset($user->legacy_id)) {
            $groups = json_decode(($user->auth_group_names ?? null) ?: '[]', true);
            return ($user->username ?? null) === self::DEFAULT_ADMIN_USERNAME
                || (is_array($groups) && in_array(config('sso.legacy_admin_group'), $groups, true));
        }

        return $this->isSuperAdminUserId((int) $user->legacy_id);
    }

    public function isDepartmentPrincipal(object $user): bool
    {
        return $this->rememberRead(__FUNCTION__.':'.$user->legacy_id, fn () => DB::table('erp_department_users')
            ->where('user_legacy_id', $user->legacy_id)
            ->where('is_principal', true)
            ->exists());
    }

    public function dataScope(object $user): string
    {
        if ($this->isSuperAdmin($user)) return 'all';
        return $this->rememberRead(__FUNCTION__.':'.$user->legacy_id, fn () => $this->roleScope($user));
    }

    private function roleScope(object $user): string
    {
        $roleScope = DB::table('erp_rbac_user_roles as ur')
            ->join('erp_rbac_roles as r', 'ur.role_id', '=', 'r.id')
            ->where('ur.user_legacy_id', $user->legacy_id)
            ->where('r.enabled', true)
            ->orderByRaw("FIELD(r.data_scope, 'all', 'department', 'self')")
            ->value('r.data_scope');
        if ($roleScope) return $roleScope;
        if ($this->isDepartmentPrincipal($user)) return 'department';
        return 'self';
    }

    public function departmentUserIds(object $user): array
    {
        return $this->rememberRead(__FUNCTION__.':'.$user->legacy_id, fn () => $this->loadDepartmentUserIds($user));
    }

    private function loadDepartmentUserIds(object $user): array
    {
        $departmentIds = DB::table('erp_department_users')
            ->where('user_legacy_id', $user->legacy_id)
            ->pluck('department_legacy_id')
            ->all();
        if (!$departmentIds) return [(int) $user->legacy_id];

        return DB::table('erp_department_users')
            ->whereIn('department_legacy_id', $departmentIds)
            ->pluck('user_legacy_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function roleCodes(object $user): array
    {
        $roles = DB::table('erp_rbac_user_roles as ur')
            ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_legacy_id', $user->legacy_id)
            ->where('r.enabled', true)
            ->pluck('r.code')->all();

        // 旧管理员组和部门负责人标记也表达实际身份，不要求另行补挂 RBAC 角色。
        if ($this->isSuperAdmin($user)) $roles[] = self::SUPER_ADMIN_ROLE;
        if ($this->isDepartmentPrincipal($user)) $roles[] = 'department_principal';

        return array_values(array_unique($roles));
    }

    /** 只比较实际授予该操作的角色，避免把另一角色的全公司范围借给本次操作。 */
    public function permissionDataScope(object $user, string $permission): string
    {
        if ($this->isSuperAdmin($user)) return 'all';

        return $this->rememberRead(__FUNCTION__.':'.$user->legacy_id.':'.$permission, function () use ($user, $permission): string {
            return DB::table('erp_rbac_user_roles as ur')
                ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                ->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'r.id')
                ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('ur.user_legacy_id', $user->legacy_id)->where('r.enabled', true)
                ->where('p.code', $permission)->where('p.enabled', true)
                ->whereIn('r.data_scope', ['all', 'department'])
                ->orderByRaw("CASE WHEN r.data_scope = 'all' THEN 0 ELSE 1 END")
                ->value('r.data_scope') ?? 'self';
        });
    }

    public function permissionCodes(object $user): array
    {
        if ($this->isSuperAdmin($user)) {
            return $this->rememberRead('adminPermissions:'.$user->legacy_id,
                fn () => DB::table('erp_rbac_permissions')->where('enabled', true)->pluck('code')->all());
        }

        return $this->rememberRead(__FUNCTION__.':'.$user->legacy_id, fn () => DB::table('erp_rbac_user_roles as ur')
            ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->join('erp_rbac_role_permissions as rp', 'ur.role_id', '=', 'rp.role_id')
            ->join('erp_rbac_permissions as p', 'rp.permission_id', '=', 'p.id')
            ->where('ur.user_legacy_id', $user->legacy_id)
            ->where('r.enabled', true)
            ->where('p.enabled', true)
            ->pluck('p.code')
            ->unique()
            ->values()
            ->all());
    }

    /**
     * 左侧导航：完全来自菜单管理（名称、图标、排序、停用、层级都以库里为准），停用的菜单连同下级一起不下发。
     * granted：菜单本身或其下任一权限已授予。前端按页面路由的访问权限决定显示（与路由守卫同一规则，菜单能看到就一定能打开），
     * 路由没有声明权限的页面才看 granted，所以这里不按授权裁剪。
     *
     * @return array<int, array<string, mixed>>
     */
    public function menuTree(object $user): array
    {
        $rows = DB::table('erp_rbac_permissions')->where('enabled', true)
            ->orderBy('sort')->orderBy('id')
            ->get();
        $granted = array_flip($this->permissionCodes($user));
        $super = $this->isSuperAdmin($user);
        $children = [];
        foreach ($rows as $row) $children[(int) $row->parent_id][] = $row;

        $build = function (int $parentId) use (&$build, $children, $granted, $super): array {
            $nodes = [];
            foreach ($children[$parentId] ?? [] as $row) {
                $sub = $build((int) $row->id);
                if ($row->type !== 'menu') continue;
                $subMenus = array_values(array_filter($sub, fn ($node) => $node['is_menu']));
                $visible = $super || isset($granted[$row->code]) || array_filter($sub, fn ($node) => $node['granted']);
                // 外链没有站内路由权限守卫，未授权时连地址也不下发。若仍有站内子节点，保留容器。
                $path = $row->path ?: null;
                if (!$visible && $path && preg_match('~^https?://~i', $path)) $path = null;
                // 旧结构没有独立分组列。升级后 null 表示使用默认分组，不能把新填写的备注下发给导航。
                $groupName = trim((string) (property_exists($row, 'group_name') ? $row->group_name : $row->remark));
                $nodes[] = [
                    'is_menu' => true,
                    'granted' => (bool) $visible,
                    'code' => $row->code,
                    'name' => $row->name,
                    'path' => $path,
                    'icon' => $row->icon ?: null,
                    'group_name' => $groupName !== '' ? $groupName : null,
                    'children' => $subMenus,
                ];
            }
            // 按钮只用来判断上级菜单是否可见。
            foreach ($children[$parentId] ?? [] as $row) {
                if ($row->type === 'menu') continue;
                $sub = $build((int) $row->id);
                $nodes[] = ['is_menu' => false, 'granted' => isset($granted[$row->code]) || (bool) array_filter($sub, fn ($node) => $node['granted'])];
            }

            return $nodes;
        };

        $prune = function (array $nodes) use (&$prune): array {
            $out = [];
            foreach ($nodes as $node) {
                if (! $node['is_menu']) continue;
                $kids = $prune($node['children']);
                if (! $node['path'] && ! $kids) continue;
                $out[] = ['code' => $node['code'], 'name' => $node['name'], 'path' => $node['path'], 'icon' => $node['icon'], 'group_name' => $node['group_name'], 'granted' => $node['granted'], 'children' => $kids];
            }

            return $out;
        };

        return $prune($build(0));
    }
}
