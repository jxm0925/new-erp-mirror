<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\RbacBootstrapService;
use App\Services\Erp\SystemAdministrationApplicationService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RbacController extends Controller
{
    public function permissions(Request $request, RbacBootstrapService $rbac)
    {
        $this->authorizePermission($request, $request->boolean('tree')
            ? ['system.menu.view', 'system.role.view', 'system.role.create', 'system.role.save_permissions'] : 'system.menu.view');
        $rbac->bootstrap();

        if ($request->boolean('hierarchy')) {
            return $this->permissionHierarchy($request);
        }

        $query = DB::table('erp_rbac_permissions')
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('name', 'like', "%{$keyword}%")
                        ->orWhere('code', 'like', "%{$keyword}%")
                        ->orWhere('path', 'like', "%{$keyword}%")
                        ->orWhere('group_name', 'like', "%{$keyword}%")
                        ->orWhere('remark', 'like', "%{$keyword}%")
                        ->orWhere('component', 'like', "%{$keyword}%");
                });
            })
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->orderBy('sort')
            ->orderBy('id');

        // A complete tree is an explicit selector for role/menu maintenance.
        // All normal list requests remain paginated by default.
        if ($request->boolean('tree')) {
            return response()->json($query->get());
        }

        return $this->paginated($query->paginate($this->perPage($request)));
    }

    public function permission(Request $request, int $id)
    {
        $this->authorizePermission($request, 'system.menu.view');
        $row = DB::table('erp_rbac_permissions')->find($id);
        abort_unless($row, 404);

        return response()->json($row);
    }

    public function savePermission(Request $request)
    {
        $this->authorizePermission($request, 'system.menu.save');
        $data = $request->validate([
            'id' => 'nullable|integer',
            'parent_id' => 'nullable|integer',
            'code' => 'required|string|max:120',
            'name' => 'required|string|max:120',
            'type' => 'required|in:menu,button,api',
            'path' => 'nullable|string|max:200',
            'component' => 'nullable|string|max:200',
            'icon' => 'nullable|string|max:80',
            'sort' => 'nullable|integer|min:0|max:4294967295',
            'enabled' => 'nullable|boolean',
            'remark' => 'nullable|string',
            'group_name' => 'nullable|string|max:120',
        ]);
        if (isset($data['path'])) {
            $this->validateMenuPath($data['path']);
        }
        $id = $data['id'] ?? null;
        // 旧客户端新建菜单时只提供 remark。保留原备注，编辑若未传分组则保留管理员单独维护的值。
        if (!$id && $data['type'] === 'menu' && !array_key_exists('group_name', $data)
            && isset($data['remark']) && mb_strlen($data['remark']) <= 120) {
            $data['group_name'] = $data['remark'];
        }
        unset($data['id']);
        $data['updated_at'] = now();
        $id = DB::transaction(function () use ($id, $data): int {
            $existing = null;
            if ($id) {
                abort_unless(Schema::hasColumn('erp_rbac_permissions', 'is_system'), 503, '权限编辑保护结构尚未部署，请先更新数据库结构。');
                $existing = DB::table('erp_rbac_permissions')->where('id', $id)->lockForUpdate()->first();
                abort_unless($existing, 404);
                if (($existing->is_system ?? false) && $existing->code !== $data['code']) {
                    throw ValidationException::withMessages(['code' => '系统权限节点的编码不能修改，否则会破坏已发布的按钮权限合同。']);
                }
            }
            $data['enabled'] = (bool) ($data['enabled'] ?? $existing?->enabled ?? true);
            $data['sort'] = (int) ($data['sort'] ?? $existing?->sort ?? 0);
            $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $existing?->parent_id;
            $this->assertPermissionParent($id, $parentId);
            if ($existing) {
                DB::table('erp_rbac_permissions')->where('id', $id)->update($data);
                return (int) $id;
            }
            if (Schema::hasColumn('erp_rbac_permissions', 'is_system')) $data['is_system'] = false;
            $data['created_at'] = now();
            return (int) DB::table('erp_rbac_permissions')->insertGetId($data);
        }, 5);
        return response()->json(DB::table('erp_rbac_permissions')->find($id));
    }

    private function validateMenuPath(string $path): void
    {
        // 浏览器会将反斜杠当成斜杠，并忽略部分控制字符。先排除这些歧义，再判断站内与外链。
        if (!str_contains($path, '\\') && !preg_match('/[\p{Cc}\s]/u', $path)) {
            if (str_starts_with($path, '/') && !str_starts_with($path, '//')) return;
            if (preg_match('~^https?://~i', $path) && filter_var($path, FILTER_VALIDATE_URL)) {
                $parsed = parse_url($path) ?: [];
                if (!isset($parsed['user']) && !isset($parsed['pass'])) return;
            }
        }
        throw ValidationException::withMessages(['path' => '请输入以单个 / 开头的站内路径，或有效的 http://、https:// 外链。']);
    }

    public function sortPermissions(Request $request)
    {
        $this->authorizePermission($request, 'system.menu.save');
        $items = $request->validate([
            'items' => 'required|array|list',
            'items.*' => 'required|array:id,sort,group_name',
            'items.*.id' => 'required|integer|min:1|distinct',
            'items.*.sort' => 'required|integer|min:0|max:4294967295',
            'items.*.group_name' => 'nullable|string|max:120',
        ])['items'];

        // 分组与排序整批原子更新。只写这两个字段，避免旧表单覆盖同时编辑的地址、备注或启停状态。
        DB::transaction(function () use ($items): void {
            $rows = DB::table('erp_rbac_permissions')->where('type', 'menu')
                ->whereIn('id', array_column($items, 'id'))->orderBy('id')->lockForUpdate()->get(['id']);
            abort_unless($rows->count() === count($items), 409, '菜单已变化，请刷新后重新分组。');
            foreach ($items as $item) {
                $values = ['sort' => $item['sort'], 'updated_at' => now()];
                if (array_key_exists('group_name', $item)) $values['group_name'] = $item['group_name'];
                DB::table('erp_rbac_permissions')->where('id', $item['id'])->update($values);
            }
        }, 5);

        return response()->json(['updated' => count($items)]);
    }

    private function assertPermissionParent(?int $id, ?int $parentId): void
    {
        // 和当前节点一起锁住整条祖先链，避免两个并发移动分别通过检查后互为上级。
        $visited = [];
        while ($parentId !== null) {
            if ($parentId === $id) {
                throw ValidationException::withMessages(['parent_id' => '上级不能选择自身或下级节点，否则会形成循环。']);
            }
            if (isset($visited[$parentId])) {
                throw ValidationException::withMessages(['parent_id' => '所选上级的层级已存在循环，请先修正菜单结构。']);
            }
            $visited[$parentId] = true;
            $parent = DB::table('erp_rbac_permissions')->where('id', $parentId)->lockForUpdate()->first(['parent_id']);
            if (!$parent) {
                throw ValidationException::withMessages(['parent_id' => '上级节点不存在，请刷新后重新选择。']);
            }
            $parentId = $parent->parent_id === null ? null : (int) $parent->parent_id;
        }
    }

    public function deletePermission(Request $request, int $id, RbacBootstrapService $rbac)
    {
        $user = $this->authorizePermission($request, 'system.menu.delete');
        // 代码先部署而结构未升级时必须拒绝删除，不能把缺失的系统标记当成自定义。
        abort_unless(Schema::hasColumn('erp_rbac_permissions', 'is_system'), 503, '权限删除保护结构尚未部署，请先更新数据库结构。');
        $rbac->bootstrap();
        DB::transaction(function () use ($id, $user): void {
            $permission = DB::table('erp_rbac_permissions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($permission, 404);
            abort_if((bool) ($permission->is_system ?? false), 422, '系统内置权限节点不能删除，只能按业务需要停用。');
            abort_if((bool) $permission->enabled, 422, '权限节点必须先停用，确认不再使用后才能删除。');
            abort_if(DB::table('erp_rbac_permissions')->where('parent_id', $id)->exists(), 422, '该权限节点仍有子节点，请先处理子节点。');
            abort_if(DB::table('erp_rbac_role_permissions')->where('permission_id', $id)->exists(), 422, '该权限节点仍分配给角色，不能删除。');
            $this->auditDeletion('rbac_permission', $permission, $user);
            DB::table('erp_rbac_permissions')->where('id', $id)->delete();
        }, 5);
        return response()->json(['message' => '停用且未被引用的自定义权限节点已删除。']);
    }

    public function roles(Request $request, RbacBootstrapService $rbac)
    {
        $this->authorizePermission($request, 'system.role.view');
        $rbac->bootstrap();

        $request->validate(['status' => 'nullable|in:enabled,disabled']);
        // 顶部是系统全部角色，筛选条件仅影响明细和分页总数。
        $stats = DB::table('erp_rbac_roles')->selectRaw(
            'COUNT(*) AS total, COUNT(CASE WHEN enabled = 1 THEN 1 END) AS enabled, COUNT(CASE WHEN enabled = 0 THEN 1 END) AS disabled'
        )->first();

        $memberCounts = DB::table('erp_rbac_user_roles')
            ->select('role_id', DB::raw('COUNT(*) as member_count'))
            ->groupBy('role_id');

        $query = DB::table('erp_rbac_roles as r')
            ->leftJoinSub($memberCounts, 'members', 'members.role_id', '=', 'r.id')
            ->when($request->filled('status'), fn ($q) => $q->where('r.enabled', $request->input('status') === 'enabled'))
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('r.name', 'like', "%{$keyword}%")
                        ->orWhere('r.code', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('r.id')
            ->select('r.*', DB::raw('COALESCE(members.member_count, 0) as member_count'));

        $paginator = $query->paginate($this->perPage($request));
        $this->attachRolePermissions($paginator->getCollection());

        return $this->paginated($paginator, ['stats' => $stats]);
    }

    public function saveRole(Request $request, SystemAdministrationApplicationService $service)
    {
        $user = $this->authorizePermission($request, $request->filled('id') ? 'system.role.save_permissions' : 'system.role.create');
        $auth = app(AuthContextService::class);
        return response()->json($service->saveRole($request->all(), $user, $auth->permissionCodes($user), $auth->isSuperAdmin($user)));
    }

    public function deleteRole(Request $request, int $id, SystemAdministrationApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'system.role.delete');
        $auth = app(AuthContextService::class);
        return response()->json($service->deleteRole($id, $request->all(), $user, $auth->permissionCodes($user), $auth->isSuperAdmin($user)));
    }

    public function roleUsers(Request $request)
    {
        $this->authorizePermission($request, 'system.role.view');
        $roleId = (int) $request->input('role_id');
        abort_if(!$roleId, 422, '请选择角色');
        abort_unless(DB::table('erp_rbac_roles')->where('id', $roleId)->exists(), 404, '角色不存在或已删除。');

        $query = DB::table('erp_rbac_user_roles as ur')
            ->join('erp_legacy_admin_users as u', 'ur.user_legacy_id', '=', 'u.legacy_id')
            ->leftJoin('erp_rbac_user_role_sources as source', function ($join): void {
                $join->on('source.user_legacy_id', '=', 'ur.user_legacy_id')
                    ->on('source.role_id', '=', 'ur.role_id');
            })
            ->where('ur.role_id', $roleId)
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('u.nickname', 'like', "%{$keyword}%")
                        ->orWhere('u.username', 'like', "%{$keyword}%")
                        ->orWhere('u.mobile', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('u.legacy_id')
            ->groupBy('u.legacy_id', 'u.nickname', 'u.username', 'u.status')
            ->select(['u.legacy_id as id', 'u.legacy_id as user_id', 'u.nickname', 'u.username', 'u.status'])
            ->selectRaw("GROUP_CONCAT(DISTINCT source.assignment_source ORDER BY source.assignment_source SEPARATOR ',') as source_list")
            ->selectRaw("MAX(CASE WHEN source.assignment_source = 'manual' THEN 1 ELSE 0 END) as is_manual");

        $paginator = $query->paginate($this->perPage($request));
        $paginator->through(function (object $row): object {
            $row->sources = $row->source_list ? explode(',', $row->source_list) : [];
            $row->is_manual = (bool) $row->is_manual || $row->sources === [];
            unset($row->source_list);
            return $row;
        });
        return $this->paginated($paginator);
    }

    public function saveRoleUsers(Request $request, SystemAdministrationApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'system.role.save_permissions');
        $auth = app(AuthContextService::class);
        return response()->json($service->saveRoleMembers($request->all(), $user, $auth->permissionCodes($user), $auth->isSuperAdmin($user)));
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->input('per_page', 10)));
    }

    private function authorizePermission(Request $request, string|array $permission): object
    {
        $auth = app(AuthContextService::class);
        $user = $request->attributes->get('erp_user') ?: $auth->currentUser($request);
        abort_unless($user, 401, '请先登录 ERP。');
        abort_unless($auth->isSuperAdmin($user) || array_intersect((array) $permission, $auth->permissionCodes($user)), 403, '当前用户没有系统管理权限。');
        return $user;
    }

    private function paginated(LengthAwarePaginator $paginator, array $extra = [])
    {
        return response()->json([
            ...$extra,
            'data' => $paginator->items(),
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function attachRolePermissions($roles): void
    {
        $roleIds = $roles->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!$roleIds) return;

        $permissionMap = DB::table('erp_rbac_role_permissions')
            ->whereIn('role_id', $roleIds)
            ->orderBy('permission_id')
            ->get(['role_id', 'permission_id'])
            ->groupBy('role_id');

        $roles->each(function ($role) use ($permissionMap) {
            $role->permission_ids = $permissionMap->get($role->id, collect())
                ->pluck('permission_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        });
    }

    private function permissionHierarchy(Request $request)
    {
        $permissions = DB::table('erp_rbac_permissions')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $byParent = $permissions->groupBy(fn ($item) => (int) ($item->parent_id ?? 0));
        $build = function (int $parentId) use (&$build, $byParent): array {
            return $byParent->get($parentId, collect())->map(function ($item) use (&$build) {
                $node = (array) $item;
                $node['children'] = $build((int) $item->id);
                return $node;
            })->all();
        };

        $roots = $build(0);
        $keyword = mb_strtolower(trim((string) $request->input('keyword', '')));
        $type = $request->input('type', 'all');
        if ($keyword !== '' || $type !== 'all') {
            $filter = function (array $node) use (&$filter, $keyword, $type): ?array {
                $node['children'] = array_values(array_filter(array_map($filter, $node['children'] ?? [])));
                $haystack = mb_strtolower(implode(' ', [
                    $node['name'] ?? '',
                    $node['code'] ?? '',
                    $node['path'] ?? '',
                    $node['group_name'] ?? '',
                    $node['remark'] ?? '',
                ]));
                $matches = $type === 'all' || $type === $node['type'] || ($type === 'disabled' && !$node['enabled']);
                return ($matches && str_contains($haystack, $keyword)) || $node['children'] ? $node : null;
            };
            $roots = array_values(array_filter(array_map($filter, $roots)));
        }

        $perPage = $this->perPage($request);
        $page = max(1, (int) $request->input('page', 1));
        $total = count($roots);
        $pageRoots = array_slice($roots, ($page - 1) * $perPage, $perPage);

        return response()->json([
            'data' => $pageRoots,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'stats' => [
                'all' => $permissions->count(),
                'menu' => $permissions->where('type', 'menu')->count(),
                'button' => $permissions->where('type', 'button')->count(),
                'api' => $permissions->where('type', 'api')->count(),
                'disabled' => $permissions->where('enabled', false)->count(),
            ],
        ]);
    }

    private function auditDeletion(string $type, object $record, object $user): void
    {
        if (! Schema::hasTable('erp_operation_logs')) return;
        DB::table('erp_operation_logs')->insert([
            'module' => 'rbac',
            'action' => 'delete',
            'target_type' => $type,
            'target_id' => $record->id,
            'old_snapshot' => json_encode((array) $record, JSON_UNESCAPED_UNICODE),
            'new_snapshot' => null,
            'reason' => '删除停用且未被引用的自定义配置',
            'operator_id' => $user->legacy_id ?? null,
            'operator_name' => $user->nickname ?? $user->username ?? null,
            'created_at' => now(),
        ]);
    }
}
