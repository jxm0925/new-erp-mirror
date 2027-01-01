<?php

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * New-ERP-only administrator directory. It never opens another database
 * connection; accounts, departments and roles are maintained locally.
 */
class ErpUserDirectoryService
{
    private function directoryQuery(array $filters, ?object $actor): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')->orderByDesc('sort')->orderBy('legacy_id');
        if ($filters['admin_list'] ?? false) {
            $query->reorder()->orderByRaw("CASE WHEN status IN ('normal', 'active') THEN 0 ELSE 1 END")
                ->orderByDesc('created_at')->orderByDesc('legacy_id');
        }

        $warehouseScope = ($filters['scope'] ?? null) === 'warehouse';
        $salesScope = ($filters['scope'] ?? null) === 'sales';
        $shareScope = ($filters['scope'] ?? null) === 'sales_share';
        if ($warehouseScope || $salesScope || $shareScope) {
            $query->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active']);
        } elseif (($filters['status'] ?? 'normal') !== 'all') {
            $status = $filters['status'] ?? 'normal';
            $query->whereIn('status', $status === 'normal' ? ['normal', 'active'] : ['hidden', 'disabled']);
        }
        if (!empty($filters['department_id'])) {
            $query->whereExists(function ($members) use ($filters): void {
                $members->selectRaw('1')->from('erp_department_users as du')
                    ->whereColumn('du.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                    ->where('du.department_legacy_id', (int) $filters['department_id']);
            });
        }
        if ($salesScope || $shareScope) {
            // 业务员候选以业务员档案为准（启用、生效期内），与角色、部门名无关。
            $staff = app(BusinessStaffService::class);
            $staff->ensureBackfilled();
            $staff->applyActive($query, 'sales');
            // 订单共享可跨销售人员，不沿用订单业务员指派的数据范围。
            if ($salesScope && $actor) app(SalesOrderVisibilityService::class)->applySalesUserScope($query, $actor);
            if ($shareScope) $query->whereNotIn('legacy_id', array_filter([
                (int) ($actor->legacy_id ?? $actor->id ?? 0), (int) ($filters['sales_user_legacy_id'] ?? 0),
            ]));
        }
        if ($warehouseScope) {
            // 仓库负责人候选：业务员档案中有效的仓管员。
            $staff = app(BusinessStaffService::class);
            $staff->ensureBackfilled();
            $staff->applyActive($query, 'warehouse');
        }
        if (($filters['scope'] ?? null) === 'production') {
            // 候选 = 业务员档案（工单负责人取生产负责人，工序工人/协同人取生产工人）∩ 对应操作权限。
            $staff = app(BusinessStaffService::class);
            $staff->ensureBackfilled();
            $staff->applyActive($query, in_array($filters['capability'] ?? null, ['execute', 'collaborate'], true) ? 'production_worker' : 'production_manager');
            // 工单负责人仍按查看能力筛选；工序工人入口只要求生产报工能力。
            $permission = ($filters['capability'] ?? null) === 'execute' ? 'production.task.execute' : 'production.work_order.view';
            $query->whereExists(function ($productionUser) use ($permission): void {
                $productionUser->selectRaw('1')
                    ->from('erp_rbac_user_roles as ur')
                    ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                    ->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'r.id')
                    ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                    ->whereColumn('ur.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                    ->where('r.enabled', true)
                    ->where('p.enabled', true)
                    ->where('p.code', $permission);
            });
            if (($filters['capability'] ?? null) === 'collaborate') {
                $query->whereExists(function ($collaborator): void {
                    $collaborator->selectRaw('1')
                        ->from('erp_rbac_user_roles as ur')
                        ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                        ->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'r.id')
                        ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                        ->whereColumn('ur.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                        ->where('r.enabled', true)->where('p.enabled', true)
                        ->where('p.code', 'production.task.collaborate');
                });
            }
        }
        if (!empty($filters['department_name'])) $query->where('department_names', 'like', '%' . $filters['department_name'] . '%');
        if (!empty($filters['role_id'])) {
            $query->whereExists(function ($role) use ($filters): void {
                $role->selectRaw('1')->from('erp_rbac_user_roles as ur')
                    ->whereColumn('ur.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                    ->where('ur.role_id', (int) $filters['role_id']);
            });
        }
        if (!empty($filters['group_name'])) {
            $groupName = trim((string) $filters['group_name']);
            $query->whereExists(function ($role) use ($groupName): void {
                $role->selectRaw('1')
                    ->from('erp_rbac_user_roles as ur')
                    ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                    ->whereColumn('ur.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                    ->where('r.enabled', true)
                    ->where(function ($match) use ($groupName): void {
                        $match->where('r.name', $groupName)->orWhere('r.code', $groupName);
                    });
            });
        }
        if (!empty($filters['data_scope'])) {
            $dataScope = (string) $filters['data_scope'];
            $query->whereExists(function ($role) use ($dataScope): void {
                $role->selectRaw('1')
                    ->from('erp_rbac_user_roles as ur')
                    ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                    ->whereColumn('ur.user_legacy_id', 'erp_legacy_admin_users.legacy_id')
                    ->where('r.enabled', true)
                    ->where('r.data_scope', $dataScope);
            });
        }
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if (($filters['scope'] ?? null) === 'production' && $keyword !== '') {
            // 工单与派工共用搜索口径。姓名可带半角或全角空格，账号中的下划线按字面搜索。
            $name = str_replace([' ', '　'], '', $keyword);
            $like = static fn (string $value) => '%'.addcslashes($value, '\\%_').'%';
            $query->where(fn ($q) => $q->whereRaw("REPLACE(REPLACE(nickname, ' ', ''), '　', '') LIKE ?", [$like($name)])
                ->orWhere('username', 'like', $like($keyword))
                ->orWhere('mobile', 'like', $like($keyword)));
            $query->reorder()->orderByRaw('CASE WHEN nickname = ? OR username = ? OR mobile = ? THEN 0 ELSE 1 END', [$keyword, $keyword, $keyword])
                ->orderByDesc('sort')->orderBy('legacy_id');
        } elseif (!empty($filters['keyword'])) {
            $query->where(function ($q) use ($keyword) {
                $q->where('nickname', 'like', "%{$keyword}%")
                    ->orWhere('username', 'like', "%{$keyword}%")
                    ->orWhere('mobile', 'like', "%{$keyword}%");
            });
        }

        if (isset($filters['ids'])) $query->whereIn('legacy_id', $filters['ids']);
        return $query;
    }

    /** 在目录的在职、业务档案和报工授权范围内，再由工序限定可指派人员。 */
    public function productionWorkers(?string $keyword): \Illuminate\Database\Query\Builder
    {
        return $this->directoryQuery(['scope' => 'production', 'capability' => 'execute', 'keyword' => $keyword], null);
    }

    public function approvalHandlers(string $nodePermission, string $keyword = ''): \Illuminate\Database\Query\Builder
    {
        // 与 AuthContextService 相同，允许跨角色凑齐查看、处理与节点权限。先过滤再分页，
        // 避免把无权接单的员工列为候选，也不返回手机号、邮箱及角色明细。
        $required = array_unique(['approval.task.view', 'approval.task.decide', $nodePermission]);
        $keyword = trim($keyword);
        return $this->directoryQuery([], null)
            ->select(['legacy_id as id', 'nickname', 'username', 'department_names'])
            ->when($keyword !== '', fn ($users) => $users->where(fn ($match) => $match
                ->where('nickname', 'like', "%{$keyword}%")->orWhere('username', 'like', "%{$keyword}%")))
            ->where(function ($eligible) use ($required) {
                $eligible->whereIn('legacy_id', AuthContextService::superAdminIdsQuery())
                    ->orWhereIn('legacy_id', function ($grants) use ($required) {
                        $grants->select('ur.user_legacy_id')->from('erp_rbac_user_roles as ur')
                            ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                            ->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'r.id')
                            ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                            ->where('r.enabled', true)->where('p.enabled', true)->whereIn('p.code', $required)
                            ->groupBy('ur.user_legacy_id')->havingRaw('COUNT(DISTINCT p.code) = ?', [count($required)]);
                    });
            });
    }

    public function adminStats(): array
    {
        // 概览始终统计全部未删除账号，筛选结果总量由分页返回。多部门成员只计一次。
        $assigned = DB::table('erp_department_users as du')
            ->join('erp_departments as d', 'd.legacy_id', '=', 'du.department_legacy_id')
            ->whereNull('d.deleted_at')
            ->distinct()->select('du.user_legacy_id');
        $stats = $this->directoryQuery(['status' => 'all'], null)->reorder()
            ->leftJoinSub($assigned, 'assigned', 'assigned.user_legacy_id', '=', 'erp_legacy_admin_users.legacy_id')
            ->selectRaw('COUNT(*) AS total, COUNT(assigned.user_legacy_id) AS assigned_department')
            ->selectRaw("COUNT(CASE WHEN status IN ('normal', 'active') THEN 1 END) AS enabled")
            ->first();

        return [
            'total' => (int) $stats->total,
            'enabled' => (int) $stats->enabled,
            'disabled' => (int) $stats->total - (int) $stats->enabled,
            'assigned_department' => (int) $stats->assigned_department,
        ];
    }

    public function users(array $filters = [], ?object $actor = null)
    {
        $query = $this->directoryQuery($filters, $actor);
        $warehouseScope = ($filters['scope'] ?? null) === 'warehouse';
        $salesScope = ($filters['scope'] ?? null) === 'sales';
        $shareScope = ($filters['scope'] ?? null) === 'sales_share';
        $productionScope = ($filters['scope'] ?? 'system') === 'production';
        $columns = $productionScope
            ? ['legacy_id as user_id', DB::raw("COALESCE(NULLIF(TRIM(nickname), ''), username) as display_name"), 'department_names as department_name', 'status']
            : ['legacy_id as id', 'username', 'nickname', 'status', 'department_names', 'mobile', 'email', 'is_sales', 'sort', 'business_version', 'created_at', 'updated_at'];
        if ($warehouseScope || $salesScope || $shareScope) $columns = ['legacy_id as id', 'username', 'nickname', 'status', 'department_names'];
        if (($filters['scope'] ?? 'system') === 'system' || $warehouseScope || $shareScope || !empty($filters['per_page']) || !empty($filters['page'])) {
            $paginator = $query->paginate(isset($filters['ids']) ? max(1, count($filters['ids'])) : max(1, min(100, (int) ($filters['per_page'] ?? 10))), $columns);
            if ($productionScope) {
                $this->formatProductionDepartments($paginator->getCollection());
            } elseif (($filters['scope'] ?? 'system') === 'system') {
                $paginator->setCollection($this->attachRbacRoles($paginator->getCollection()));
            }

            return $paginator;
        }

        $users = $query->get($columns);
        if ($productionScope) {
            $this->formatProductionDepartments($users);
        }

        return ! $productionScope && ($filters['scope'] ?? 'system') === 'system'
            ? $this->attachRbacRoles($users)
            : $users;
    }

    private function formatProductionDepartments(Collection $users): void
    {
        // 生产目录只展示部门名。兼容历史纯文本，其他目录仍保留原始多部门结构。
        foreach ($users as $user) {
            $names = json_decode((string) $user->department_name);
            if (is_array($names)) {
                $names = array_map('trim', array_filter($names, 'is_string'));
                $user->department_name = implode('、', array_filter($names, 'strlen'));
            }
        }
    }

    private function attachRbacRoles(Collection $users): Collection
    {
        $userIds = $users->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        if ($userIds === []) {
            return $users;
        }

        $rolesByUser = DB::table('erp_rbac_user_roles as ur')
            ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->whereIn('ur.user_legacy_id', $userIds)
            ->orderBy('r.id')
            ->get(['ur.user_legacy_id', 'r.id', 'r.code', 'r.name', 'r.enabled', 'r.data_scope'])
            ->groupBy('user_legacy_id');
        $identities = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $userIds)
            ->get(['legacy_id', 'username', 'auth_group_names'])->keyBy('legacy_id');
        // 最近登录取自登录审计日志（AuthController 每次签发会话时记录）。
        $lastLogins = DB::table('erp_operation_logs')->where('module', 'auth')->where('action', 'login')
            ->whereIn('target_id', $userIds)->groupBy('target_id')->selectRaw('target_id, MAX(created_at) AS last_login_at')
            ->pluck('last_login_at', 'target_id');

        return $users->map(function ($user) use ($rolesByUser, $identities, $lastLogins) {
            $lastLogin = $lastLogins->get($user->id);
            $user->last_login_at = $lastLogin ? \Illuminate\Support\Carbon::parse($lastLogin)->toIso8601String() : null;
            $roles = $rolesByUser->get($user->id, collect());
            $user->rbac_roles = $roles->map(static fn ($role): array => [
                'id' => (int) $role->id,
                'code' => (string) $role->code,
                'name' => (string) $role->name,
                'enabled' => (bool) $role->enabled,
                'data_scope' => (string) $role->data_scope,
            ])->values()->all();
            $identity = $identities->get($user->id);
            $auth = app(AuthContextService::class);
            $user->is_department_principal = $auth->isDepartmentPrincipal($identity);
            $user->is_super_admin = $auth->isSuperAdmin($identity);
            $user->data_scope = $auth->dataScope($identity);

            return $user;
        });
    }
}
