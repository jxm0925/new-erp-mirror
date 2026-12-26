<?php

namespace App\Services\Erp\Crm;

use App\Services\Erp\AuthContextService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CrmSettingsAccessService
{
    public const SINGLE_DEPARTMENT = '配置仅支持公司级或绑定单个部门，不支持多部门共用；多部门共用请由管理员配置为公司级。';
    private const READ_ONLY = '仅管理员可维护公司级或其他部门的配置';

    public function __construct(private readonly AuthContextService $auth) {}

    private function currentUser(Request $request): object
    {
        $user = $request->attributes->get('erp_user') ?? $this->auth->currentUser($request);
        abort_unless($user && ! $user->deleted_at, 401, '未登录或登录已过期。');

        return $user;
    }

    public function actor(Request $request, string $module, string $action): object
    {
        $user = $this->currentUser($request);
        $this->permissions($user, $module, $action);

        return $user;
    }

    private function permissions(object $user, string $module, string $action): array
    {
        $admin = $this->auth->isSuperAdmin($user);
        $codes = $admin ? [] : array_flip($this->auth->permissionCodes($user));
        $prefix = "crm.settings.{$module}.";
        // 旧基础档案的“新增/维护”包括编辑。CRM 父菜单只用于导航，不能代替任何按钮。
        $permissions = [];
        foreach (['create' => 'create', 'edit' => 'create', 'delete' => 'delete'] as $key => $legacy) {
            $permissions[$key] = $admin || isset($codes[$prefix.$key]) || isset($codes['master.base_archive.'.$legacy]);
        }
        $permissions['view'] = in_array(true, $permissions, true) || isset($codes[$prefix.'view'])
            || isset($codes['master.base_archive.view']) || isset($codes['master.base_archive']);
        abort_unless($permissions[$action], 403, '无按钮权限：'.$prefix.$action);

        return ['is_company_admin' => $admin, 'permissions' => $permissions];
    }

    private function context(object $user, string $module, string $action): array
    {
        $context = $this->permissions($user, $module, $action);
        $departments = app(CrmStageTemplateService::class)->departments();
        $active = $children = [];
        foreach ($departments as $department) {
            if (! $department['selectable']) continue;
            $id = $department['legacy_id'];
            $active[$id] = $department;
            $children[$department['parent_legacy_id']][] = $id;
        }

        $managed = $visible = [];
        $default = null;
        if ($context['is_company_admin']) {
            $managed = $visible = array_keys($active);
        } else {
            $memberships = DB::table('erp_department_users')->where('user_legacy_id', $user->legacy_id)
                ->whereIn('department_legacy_id', array_keys($active))->orderByDesc('is_principal')->orderBy('id')
                ->pluck('is_principal', 'department_legacy_id')->all();
            $today = now()->toDateString();
            $sales = (int) DB::table('erp_business_staff')->where('user_legacy_id', $user->legacy_id)
                ->where('staff_type', 'sales')->where('status', 'enabled')
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
                ->value('department_legacy_id');
            if (isset($active[$sales])) $memberships[$sales] ??= false;
            $principals = array_filter($memberships);
            $default = isset($principals[$sales]) ? $sales : (array_key_first($principals)
                ?? (isset($memberships[$sales]) ? $sales : array_key_first($memberships)));

            // 继承链单独遍历，绝不能从上级再向下展开到兄弟部门。脏数据成环时每个节点只访问一次。
            $queue = array_keys($memberships);
            for ($i = 0; $i < count($queue); $i++) {
                $id = $queue[$i];
                if (isset($managed[$id])) continue;
                $managed[$id] = true;
                foreach ($children[$id] ?? [] as $child) $queue[] = $child;
            }
            foreach (array_keys($memberships) as $id) {
                while (isset($active[$id]) && ! isset($visible[$id])) {
                    $visible[$id] = true;
                    $id = $active[$id]['parent_legacy_id'];
                }
            }
            $managed = array_keys($managed);
            $visible = array_unique(array_merge($managed, array_keys($visible)));
        }

        return $context + [
            'managed_department_ids' => $managed, 'default_department_id' => $default,
            'manageable_departments' => $this->subset($active, $managed),
            'visible_ids' => $visible,
        ];
    }

    private function subset(array $departments, array $ids): array
    {
        $allowed = array_flip($ids);
        $result = [];
        foreach ($departments as $department) {
            if (! isset($allowed[$department['legacy_id']])) continue;
            if (! isset($allowed[$department['parent_legacy_id']])) $department['parent_legacy_id'] = 0;
            $result[] = $department;
        }

        return $result;
    }

    public function listing(Request $request, string $module, Builder|QueryBuilder $query, callable $present): array
    {
        $context = $this->context($this->currentUser($request), $module, 'view');
        $data = $request->validate([
            'keyword' => 'nullable|string|max:160', 'status' => 'nullable|in:enabled,disabled',
            'scope_level' => 'nullable|in:company,department', 'department_legacy_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'include_stats' => 'nullable|boolean', 'scope' => 'nullable|in:lead,opportunity,customer',
        ]);

        $level = $data['scope_level'] ?? null;
        $department = (int) ($data['department_legacy_id'] ?? 0);
        $admin = $context['is_company_admin'];
        if ($department) {
            // 配置筛选按直接绑定，区别于业务单据选择时的上级继承。
            abort_unless($admin || in_array($department, $context['managed_department_ids'], true), 403, self::READ_ONLY);
            $query->whereJsonContains('department_legacy_ids', $department);
        }
        if ($level === 'company') {
            $query->where(fn ($q) => $q->whereNull('department_legacy_ids')->orWhereJsonLength('department_legacy_ids', 0));
        } elseif ($admin || $department) {
            if ($level === 'department') $query->whereJsonLength('department_legacy_ids', '>', 0);
        } else {
            $query->where(function ($q) use ($context, $level) {
                if ($level === 'department') {
                    // 即使没有部门也保留拒绝条件，防止空 OR 组被构造器忽略。
                    $q->whereRaw('1 = 0');
                    $ids = $context['managed_department_ids'];
                } else {
                    $q->whereNull('department_legacy_ids')->orWhereJsonLength('department_legacy_ids', 0);
                    $ids = $context['visible_ids'];
                }
                foreach ($ids as $id) $q->orWhereJsonContains('department_legacy_ids', $id);
            });
        }

        if ($module === 'pool' && isset($data['scope'])) $query->whereJsonContains('applicable_scopes', $data['scope']);
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword !== '') {
            $fields = match ($module) {
                'pool' => ['pool_name', 'pool_code'], 'channel' => ['name', 'code', 'remark'], default => ['name', 'code'],
            };
            $query->where(function ($q) use ($fields, $keyword) {
                foreach ($fields as $field) $q->orWhere($field, 'like', "%{$keyword}%");
            });
        }
        // 三个状态计数与分页复用同一可见范围，仅状态切换不影响另外两个计数。
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS amount')->groupBy('status')->pluck('amount', 'status');
        $stats = ['total' => $counts->sum(), 'enabled' => (int) $counts->get('enabled', 0), 'disabled' => (int) $counts->get('disabled', 0)];
        if (isset($data['status'])) $query->where('status', $data['status']);
        $page = $query->orderBy('sort_order')->orderBy('id')->paginate($data['per_page'] ?? 10)
            ->through(fn ($row) => $this->row($present($row), $context));
        $departments = app(CrmStageTemplateService::class)->departments();
        if (! $admin) {
            $ids = $context['managed_department_ids'];
            foreach ($page->items() as $row) $ids = array_merge($ids, $row['department_legacy_ids']);
            $departments = $this->subset($departments, $ids);
        }
        unset($context['visible_ids']);

        return $page->toArray() + ['stats' => $stats, 'departments' => $departments, 'scope_context' => $context];
    }

    private function owns(array $ids, array $context): bool
    {
        return $context['is_company_admin'] || (count($ids) === 1 && in_array($ids[0], $context['managed_department_ids'], true));
    }

    public function row(array $row, array $context): array
    {
        $ids = $row['department_legacy_ids'];
        $owns = $this->owns($ids, $context);
        $legacy = count($ids) > 1;
        if ($legacy && ! $context['is_company_admin']) {
            $row['department_legacy_ids'] = array_values(array_intersect($ids, $context['visible_ids']));
        }

        return $row + [
            'scope_level' => $ids ? 'department' : 'company', 'is_legacy_multi_department' => $legacy,
            'can_edit' => $owns && $context['permissions']['edit'],
            'can_delete' => $owns && $context['permissions']['delete'] && ! $legacy && empty($row['is_default']),
        ];
    }

    /** 由应用服务在锁住原记录后调用，先核原归属再检查版本和目标，禁止用新归属覆盖越权事实。 */
    public function writeContext(object $actor, string $module, string $action, ?object $original): array
    {
        $context = $this->context($actor, $module, $action);
        if ($original) {
            $ids = CrmDepartmentScope::ids($original->department_legacy_ids);
            abort_unless($this->owns($ids, $context), 403, self::READ_ONLY);
            abort_if($action === 'delete' && count($ids) > 1, 422, self::SINGLE_DEPARTMENT);
        }

        return $context;
    }

    public function target(array $data, ?object $original, array $context): array
    {
        $current = $original->department_legacy_ids ?? null;
        // 启停只传状态与版本。显式 null 与 [] 均表示改为公司级，不能用 ?? 吞掉。
        $ids = array_key_exists('department_legacy_ids', $data) ? ($data['department_legacy_ids'] ?? []) : CrmDepartmentScope::ids($current);
        abort_unless(is_array($ids) && array_is_list($ids), 422, '请选择有效部门。');
        abort_if(count($ids) > 1, 422, self::SINGLE_DEPARTMENT);
        if ($ids) abort_unless(filter_var($ids[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 422, '请选择有效部门。');
        $ids = CrmDepartmentScope::ids($ids);
        abort_unless($this->owns($ids, $context), 403, self::READ_ONLY);
        CrmDepartmentScope::validateNewBindings($ids, $current);

        return $ids;
    }
}
