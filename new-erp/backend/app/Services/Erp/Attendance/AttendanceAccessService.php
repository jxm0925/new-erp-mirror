<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\AuthContextService;
use App\Services\Erp\DingTalk\DingTalkBindingService;
use App\Services\Erp\Notification\ErpNotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class AttendanceAccessService
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly DingTalkBindingService $bindings,
        private readonly ErpNotificationService $recipients,
    ) {}

    public function actor(object $actor): array
    {
        $name = trim((string) ($actor->nickname ?? '')) ?: ($actor->username ?? '未命名员工');

        return ['id' => (int) $actor->legacy_id, 'name' => mb_substr($name, 0, 80)];
    }

    public function department(int $id, bool $lock = false): object
    {
        $department = $this->departments()->where('legacy_id', $id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_unless($department, 404, '部门不存在或已停用。');

        return $department;
    }

    private function departments(): Builder
    {
        return DB::table('erp_departments')->whereNull('deleted_at')->whereIn('status', ['normal', 'active'])
            ->select(['legacy_id', 'name', 'parent_legacy_id'])->orderBy('sort')->orderBy('legacy_id');
    }

    public function dataScope(object $actor, string $permission = 'attendance.view'): string
    {
        return $this->auth->permissionDataScope($actor, $permission);
    }

    /** 多角色时查看与操作范围同时生效。部门按组织关系取交集，个人另加员工编号限制。 */
    private function scopeConstraints(object $actor, string $permission): array
    {
        $scopes = [$this->dataScope($actor)];
        if ($permission === 'attendance.annual_leave.manage') {
            $scopes[] = $this->dataScope($actor, 'attendance.annual_leave.view');
        }
        if ($permission !== 'attendance.view') $scopes[] = $this->dataScope($actor, $permission);

        return array_unique($scopes);
    }

    public function rowScope(object $actor, string $permission): string
    {
        $scopes = $this->scopeConstraints($actor, $permission);
        if (in_array('self', $scopes, true)) return 'self';

        return in_array('department', $scopes, true) ? 'department' : 'all';
    }

    public function canManageCompanyCalendar(object $actor): bool
    {
        return ($this->permissions($actor)['attendance.rule.manage'] ?? false)
            && $this->rowScope($actor, 'attendance.rule.manage') === 'all';
    }

    /** 系统配置管理员可维护作息，但若要更改具体日期，仍须单独检查全公司考勤规则权限。 */
    public function canManageCalendarSettings(object $actor): bool
    {
        return $this->auth->isSuperAdmin($actor)
            || in_array('system.third_party_service.manage', $this->auth->permissionCodes($actor), true)
            || $this->canManageCompanyCalendar($actor);
    }

    public function visibleDepartments(object $actor, string $permission = 'attendance.view'): array
    {
        if (!($this->permissions($actor)[$permission] ?? false)) return [];
        $all = $this->departments()->get();
        $visible = $all;
        foreach ($this->scopeConstraints($actor, $permission) as $scope) {
            if ($scope === 'all') continue;
            $membership = DB::table('erp_department_users')->where('user_legacy_id', $actor->legacy_id);
            // 负责人在其他部门的普通挂名不能扩大管辖范围。个人视图仍保留全部本人归属。
            if ($scope === 'department' && $this->auth->isDepartmentPrincipal($actor)) {
                $membership->where('is_principal', true);
            }
            $ids = $membership->whereIn('department_legacy_id', $all->pluck('legacy_id'))->pluck('department_legacy_id')->flip()->all();
            if ($scope === 'department') {
                do {
                    $count = count($ids);
                    foreach ($all as $row) {
                        if (isset($ids[$row->parent_legacy_id])) $ids[$row->legacy_id] = true;
                    }
                } while (count($ids) !== $count);
            }
            $visible = $visible->whereIn('legacy_id', array_keys($ids));
        }

        return $visible->values()->all();
    }

    public function permissions(object $actor): array
    {
        $codes = $this->auth->permissionCodes($actor);
        $view = empty($actor->deleted_at) && $this->auth->isActiveUser($actor)
            && in_array('attendance.view', $codes, true);
        $flags = ['attendance.view' => $view];
        $flags['attendance.annual_leave.view'] = $view && in_array('attendance.annual_leave.view', $codes, true);
        $flags['attendance.annual_leave.manage'] = $flags['attendance.annual_leave.view']
            && in_array('attendance.annual_leave.manage', $codes, true);
        foreach (['attendance.sync', 'attendance.export', 'attendance.rule.manage', 'attendance.schedule.manage', 'attendance.verify'] as $code) {
            $flags[$code] = $view && in_array($code, $codes, true);
        }

        return $flags;
    }

    public function authorize(object $actor, string $permission, ?int $dept = null): void
    {
        abort_unless($this->permissions($actor)[$permission] ?? false, 403, '没有相应的考勤权限。');
        if ($dept !== null) {
            abort_unless(in_array($dept, array_map('intval', array_column($this->visibleDepartments($actor, $permission), 'legacy_id')), true),
                403, '无权访问该部门考勤。');
        }
    }

    public function scope(Builder $query, object $actor, ?int $dept = null, string $permission = 'attendance.view'): Builder
    {
        $this->authorize($actor, $permission, $dept);
        $scopes = $this->scopeConstraints($actor, $permission);
        // 个人与部门授权并存时两个条件缺一不可，不能在汇总或导出时带出调岗前的跨部门记录。
        if (in_array('self', $scopes, true)) $query->where('user_legacy_id', $actor->legacy_id);
        if ($dept === null && in_array('department', $scopes, true)) {
            $query->whereIn('department_legacy_id', array_column($this->visibleDepartments($actor, $permission), 'legacy_id'));
        }
        if ($dept !== null) $query->where('department_legacy_id', $dept);

        return $query;
    }

    public function staff(object $actor, ?int $dept = null, string $permission = 'attendance.view'): Builder
    {
        return $this->scope($this->directory(), $actor, $dept, $permission);
    }

    public function overviewStaff(object $actor, ?int $dept): Builder
    {
        return $this->staff($actor, $dept);
    }

    public function annualStaff(object $actor, ?int $dept = null, string $permission = 'attendance.annual_leave.view'): Builder
    {
        return $this->scope($this->directory(true), $actor, $dept, $permission);
    }

    /** 仅供受权的排班选人、后台结算使用。每天只保留一份员工实绩，按档案部门顺序确定唯一归属，并复核有效关联。 */
    public function directory(bool $includeHrProfiles = false): Builder
    {
        $membership = DB::table('erp_department_users as du')
            ->join('erp_departments as d', 'du.department_legacy_id', '=', 'd.legacy_id')
            ->join('erp_legacy_admin_users as employee', 'du.user_legacy_id', '=', 'employee.legacy_id')
            ->whereNull('d.deleted_at')->whereIn('d.status', ['normal', 'active'])
            ->select(['du.user_legacy_id', 'd.legacy_id as department_legacy_id', 'd.name as department_name'])
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY du.user_legacy_id ORDER BY
                CASE WHEN du.department_legacy_id = JSON_UNQUOTE(JSON_EXTRACT(employee.department_ids, '$[0]')) THEN 0 ELSE 1 END,
                du.is_principal DESC, du.id) AS position_no");
        // 已绑定员工即使没有工作台权限也需结算。未绑定账号只在开通考勤查看后进入提醒与花名册。
        $viewers = $this->recipients->resolveRecipientIdsByPermissions(['attendance.view']);
        $people = $this->bindings->staffQuery()
            ->where(function (Builder $query) use ($viewers, $includeHrProfiles) {
                $query->whereNotNull('b.dingtalk_userid')->orWhereIn('u.legacy_id', $viewers);
                // 建账不能改变日常打卡名单。已有独立人事档案的员工只在年假入口补入。
                if ($includeHrProfiles) {
                    $query->orWhereExists(fn ($q) => $q->from('erp_employee_hr_profiles as hr')
                        ->whereColumn('hr.user_legacy_id', 'u.legacy_id'));
                }
            })
            ->leftJoinSub($membership, 'm', fn ($join) => $join->on('m.user_legacy_id', '=', 'u.legacy_id')->where('m.position_no', 1))
            ->select(['u.legacy_id as user_legacy_id', 'u.username', 'm.department_legacy_id', 'm.department_name', 'b.dingtalk_userid'])
            ->selectRaw("LEFT(COALESCE(NULLIF(TRIM(u.nickname), ''), b.dingtalk_name, u.username, '未命名员工'), 80) AS user_name");

        return DB::query()->fromSub($people, 'staff');
    }

    public function staffCandidates(array $input, object $actor): array
    {
        $this->authorize($actor, 'attendance.schedule.manage');
        $departments = $this->visibleDepartments($actor, 'attendance.schedule.manage');
        abort_unless($departments, 403, '没有可排班的部门。');
        $data = Validator::make($input, [
            'department_legacy_id' => 'nullable|integer|min:1', 'keyword' => 'nullable|string|max:100',
            'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
        ])->validate();
        // 跨部门支援只开放选人目录，个人范围不能借此读取同事名单。
        $self = $this->rowScope($actor, 'attendance.schedule.manage') === 'self';
        $query = $self ? $this->staff($actor, null, 'attendance.schedule.manage') : $this->directory();
        if (!empty($data['department_legacy_id'])) $query->where('department_legacy_id', $data['department_legacy_id']);
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword !== '') {
            $query->where(fn ($q) => $q->where('user_name', 'like', "%$keyword%")->orWhere('username', 'like', "%$keyword%"));
        }
        $page = $query->orderBy('user_legacy_id')->paginate($data['per_page'] ?? 10,
            ['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name'], 'page', $data['page'] ?? 1);

        return ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'departments' => $self ? $departments : $this->departments()->get()];
    }

    public function log(object $actor, string $action, int $id, array $data): void
    {
        $operator = $this->actor($actor);
        DB::table('erp_operation_logs')->insert([
            'module' => 'attendance', 'action' => $action, 'target_type' => 'attendance.'.$action, 'target_id' => $id ?: null,
            'new_snapshot' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'operator_id' => $operator['id'], 'operator_name' => $operator['name'], 'created_at' => now(),
        ]);
    }
}
