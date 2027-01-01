<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmAssignGrant;
use App\Models\Erp\CrmStaffProfile;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\CachesRequestReads;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 分配授权只允许办理指定部门/渠道的动作，不增加客户资料、金额或财务查看权限。 */
#[Scoped]
final class CrmAssignmentAccessService
{
    use CachesRequestReads;

    /** 显式锁读绕开同请求快照，事务重试时也必须重新校验授权。 */
    private function read(string $kind, int $id, bool $lock, callable $load): mixed
    {
        if ($lock) {
            $this->clearCache();
            return $load();
        }
        return $this->rememberRead($kind.':'.$id, $load);
    }

    public function salesDepartment(int $userId, bool $lock = false): ?int
    {
        return $this->read(__FUNCTION__, $userId, $lock, fn () => $this->staff->departmentOf($userId, $lock));
    }

    public const ACTIONS = [
        'self_entry' => '自行录入', 'assign' => '分配线索', 'transfer' => '部门内转交',
        'recycle' => '人工回收', 'claim' => '公海领取', 'verify' => '重复客户核实', 'collab' => '管理协作',
    ];
    public const PERMISSIONS = [
        'self_entry' => 'crm.lead.create', 'assign' => 'crm.lead.assign', 'transfer' => 'crm.lead.transfer',
        'recycle' => 'crm.lead.recycle', 'claim' => 'crm.lead.claim', 'verify' => 'sales.customer.verify', 'collab' => 'sales.customer.collaborate',
    ];
    public const MANAGEMENT_WRITES = ['crm.team.grant', 'crm.lead.assign'];

    public function __construct(private readonly AuthContextService $auth, private readonly CrmSalesStaffService $staff) {}

    public function hasPermission(object $actor, string $permission): bool
    {
        return $this->auth->isSuperAdmin($actor) || in_array($permission, $this->auth->permissionCodes($actor), true);
    }

    public function activeGrant(object $actor, bool $lock = false): ?CrmAssignGrant
    {
        return $this->read(__FUNCTION__, (int) $actor->legacy_id, $lock, fn () =>
            CrmAssignGrant::query()->where('user_legacy_id', $actor->legacy_id)->where('status', 'active')
                ->where('effective_from', '<=', today()->toDateString())
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', today()->toDateString()))
                ->when($lock, fn ($q) => $q->lockForUpdate())->first());
    }

    public function allows(object $actor, string $action, ?int $departmentId, ?string $channel, ?int $assigneeId = null, bool $lock = false): bool
    {
        if (!$this->activeAccount((int) $actor->legacy_id, $lock) || !isset(self::PERMISSIONS[$action])
            || !$this->hasPermission($actor, self::PERMISSIONS[$action])) return false;
        if (!$departmentId || !$this->activeDepartment($departmentId, $lock)) return false;
        if ($action === 'claim') {
            if ($assigneeId !== null && $assigneeId !== (int) $actor->legacy_id) return false;
            $assigneeId = (int) $actor->legacy_id;
        }
        if ($assigneeId !== null && (!$this->activeSales($assigneeId, $lock) || ($action !== 'self_entry' && !$this->accepting($assigneeId, $lock))
            || !$this->departmentContains($departmentId, $this->salesDepartment($assigneeId, $lock), $lock))) return false;
        // 本人自录不依赖运营授权；领取只能承接本人部门及祖先公海，不能借显式授权领取平级线索。
        if ($action === 'self_entry' && $assigneeId === (int) $actor->legacy_id && $this->activeSales($assigneeId)
            && $this->salesDepartment($assigneeId, $lock) === $departmentId) return true;
        if ($this->auth->isSuperAdmin($actor)) return true;
        $grant = $this->activeGrant($actor, $lock);
        // 只有其他动作授权时仍保留本人领取，但不能绕过该账号已配置的渠道限制。
        if ($action === 'claim' && (!$grant || !in_array('claim', $grant->actions, true))) {
            return !$grant || !$grant->channels || in_array($channel, $grant->channels, true);
        }
        return $grant && in_array($action, $grant->actions, true) && $this->grantContainsDepartment($grant, $departmentId, $lock)
            && (!$grant->channels || in_array($channel, $grant->channels, true))
            && ($assigneeId === null || $grant->assignee_mode === 'all' || in_array($assigneeId, $grant->assignee_ids, true));
    }

    public function assert(object $actor, string $action, ?int $departmentId, ?string $channel, ?int $assigneeId = null): void
    {
        $lock = DB::transactionLevel() > 0;
        if ($lock) $this->lockPeople(array_filter([(int) $actor->legacy_id, $assigneeId]));
        abort_unless($this->allows($actor, $action, $departmentId, $channel, $assigneeId, $lock), 403,
            '该操作超出 CRM 授权范围，或人员、部门、承接状态及有效期已变化，请刷新后确认。');
    }

    /** 与授权/能力维护共用顺序，防止检查后账号停用、销售失效或暂停承接仍被分配。 */
    public function lockPeople(array $userIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        sort($ids);
        DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)->orderBy('legacy_id')->lockForUpdate()->get(['legacy_id']);
        DB::table('erp_business_staff')->whereIn('user_legacy_id', $ids)->where('staff_type', 'sales')->orderBy('user_legacy_id')->lockForUpdate()->get(['id']);
        CrmStaffProfile::query()->whereIn('user_legacy_id', $ids)->orderBy('user_legacy_id')->lockForUpdate()->get(['id']);
    }

    /** 作为调用方 OR 分支的范围谓词；无授权必须恒假，不能留下空条件扩大查询。 */
    public function applyVisible(Builder|QueryBuilder $query, object $actor, string $table = 'erp_crm_leads'): void
    {
        if ($this->auth->isSuperAdmin($actor)) { $query->whereRaw('1 = 1'); return; }
        $grant = $this->activeGrant($actor);
        $actions = $grant ? array_filter($grant->actions, fn ($a) => in_array($a, ['assign', 'transfer', 'recycle', 'verify'], true)
            && $this->hasPermission($actor, self::PERMISSIONS[$a])) : [];
        if (!$actions || !$this->activeAccount((int) $actor->legacy_id)) { $query->whereRaw('1 = 0'); return; }
        $query->whereIn("$table.department_legacy_id", $this->expandDepartments($grant->department_ids));
        if ($grant->channels) $query->whereIn("$table.source_channel", $grant->channels);
    }

    public function activeAccount(int $userId, bool $lock = false): bool
    {
        return $this->read(__FUNCTION__, $userId, $lock, fn () =>
            DB::table('erp_legacy_admin_users')->where('legacy_id', $userId)->whereNull('deleted_at')
                ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])->when($lock, fn ($q) => $q->lockForUpdate())->first(['legacy_id']) !== null);
    }

    /** 不触发旧业务员档案自动回填，CRM 的读取与授权校验没有隐藏写入。 */
    public function activeSales(int $userId, bool $lock = false): bool
    {
        return $this->read(__FUNCTION__, $userId, $lock, fn () =>
            $this->activeAccount($userId, $lock) && DB::table('erp_business_staff')->where('user_legacy_id', $userId)
                ->where('staff_type', 'sales')->where('status', 'enabled')
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', today()->toDateString()))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', today()->toDateString()))
                ->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']) !== null);
    }

    public function accepting(int $userId, bool $lock = false): bool
    {
        return $this->read(__FUNCTION__, $userId, $lock, function () use ($userId, $lock) {
            $value = CrmStaffProfile::query()->where('user_legacy_id', $userId)->when($lock, fn ($q) => $q->lockForUpdate())->value('accepting');
            return $value === null || (bool) $value;
        });
    }

    public function activeDepartment(int $id, bool $lock = false): bool
    {
        if (!$lock && !DB::transactionLevel() && request()->isMethodSafe() && request()->route()) return $this->departments()->contains('legacy_id', $id);
        return DB::table('erp_departments')->where('legacy_id', $id)->whereNull('deleted_at')->where('status', 'normal')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first(['legacy_id']) !== null;
    }

    public function departmentContains(int $parentId, ?int $id, bool $lock = false): bool
    {
        if ($lock) return in_array($parentId, $this->ancestorDepartments($id, true), true);
        return $id !== null && in_array($id, $this->expandDepartments([$parentId]), true);
    }

    public function grantContainsDepartment(CrmAssignGrant $grant, int $id, bool $lock = false): bool
    {
        if ($lock) return (bool) array_intersect(array_map('intval', $grant->department_ids), $this->ancestorDepartments($id, true));
        return in_array($id, $this->expandDepartments($grant->department_ids), true);
    }

    /** 公海沿有效组织链向下共享；断开的层级和异常循环不能扩大范围。 */
    public function ancestorDepartments(?int $id, bool $lock = false): array
    {
        if ($lock) $this->clearCache();
        if (!$id) return [];
        $rows = $lock ? null : $this->departments()->keyBy('legacy_id');
        $result = [];
        while ($id && !in_array($id, $result, true)) {
            // 锁内按实际路径当前读，不把页面目录缓存用于最终组织校验，也不锁无关部门。
            $row = $lock ? DB::table('erp_departments')->where('legacy_id', $id)->whereNull('deleted_at')->where('status', 'normal')
                ->sharedLock()->first(['legacy_id', 'parent_legacy_id']) : ($rows[$id] ?? null);
            if (!$row) break;
            $result[] = $id;
            $id = $row->parent_legacy_id ? (int) $row->parent_legacy_id : null;
        }
        return $result;
    }

    public function visiblePoolDepartments(object $actor, ?int $dept, string $scope): array
    {
        $ids = $this->ancestorDepartments($dept);
        if ($scope === 'department') {
            $departments = $this->rememberRead(__FUNCTION__.':'.$actor->legacy_id, fn () => DB::table('erp_department_users')
                ->where('user_legacy_id', $actor->legacy_id)->pluck('department_legacy_id')->all());
            if ($dept) $departments[] = $dept;
            $ids = array_merge($ids, $this->expandDepartments($departments));
        }
        return array_values(array_unique($ids));
    }

    public function expandDepartments(array $ids, bool $lock = false): array
    {
        if ($lock) {
            $this->clearCache();
            $result = DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')->whereIn('legacy_id', $ids)
                ->orderBy('legacy_id')->sharedLock()->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
            $pending = $result;
            while ($pending) {
                $children = DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')->whereIn('parent_legacy_id', $pending)
                    ->orderBy('legacy_id')->sharedLock()->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
                $pending = array_values(array_diff($children, $result));
                $result = array_merge($result, $pending);
            }
            return $result;
        }
        $rows = $this->departments();
        $result = array_values(array_intersect(array_map('intval', $ids), $rows->pluck('legacy_id')->map(fn ($id) => (int) $id)->all()));
        do {
            $before = count($result);
            foreach ($rows as $row) if (in_array((int) $row->parent_legacy_id, $result, true)) $result[] = (int) $row->legacy_id;
            $result = array_values(array_unique($result));
        } while (count($result) !== $before);
        return $result;
    }

    private function departments(): Collection
    {
        return $this->rememberRead(__FUNCTION__, fn () => DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')
            ->get(['legacy_id', 'parent_legacy_id']));
    }

    /** 团队资料沿正式组织范围；财务客户 view_all 不参与团队管理范围。 */
    public function managedDepartments(object $actor, ?array $permissions = null): array
    {
        if ($permissions === null) {
            $all = $this->auth->dataScope($actor) === 'all';
        } else {
            // 主管写操作只取实际授予该操作的角色范围，不能借另一个全公司只读角色跨部门写入。
            $scopes = [];
            foreach ($permissions as $permission) {
                if ($this->hasPermission($actor, $permission)) $scopes[] = $this->auth->permissionDataScope($actor, $permission);
            }
            $all = in_array('all', $scopes, true);
            if (!$all && !in_array('department', $scopes, true)) return [];
        }
        if ($all) {
            return $this->departments()->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
        }
        $ids = $this->rememberRead(__FUNCTION__.':'.$actor->legacy_id, fn () => DB::table('erp_department_users')->where('user_legacy_id', $actor->legacy_id)
            ->where('is_principal', true)->pluck('department_legacy_id')->all());
        return $this->expandDepartments($ids);
    }
}
