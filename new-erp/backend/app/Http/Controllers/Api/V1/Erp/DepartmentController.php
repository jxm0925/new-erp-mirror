<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\BusinessStaffService;
use App\Services\Erp\Crm\CrmNineStepCatalog;
use App\Services\Erp\RbacBootstrapService;
use App\Services\Erp\SystemAdministrationApplicationService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DepartmentController extends Controller
{
    public function index(Request $request, RbacBootstrapService $rbac)
    {
        $this->authorizePermission($request, 'system.department.view');
        $rbac->bootstrap();

        $memberCounts = DB::table('erp_department_users')
            ->select('department_legacy_id', DB::raw('COUNT(*) as member_count'))
            ->groupBy('department_legacy_id');

        $query = DB::table('erp_departments as d')
            ->whereNull('d.deleted_at')
            ->leftJoinSub($memberCounts, 'mc', 'mc.department_legacy_id', '=', 'd.legacy_id')
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where('d.name', 'like', "%{$keyword}%");
            })
            ->orderBy('d.parent_legacy_id')
            ->orderBy('d.sort')
            ->orderBy('d.legacy_id')
            ->select('d.*', DB::raw('COALESCE(mc.member_count, 0) as member_count'));

        // Department hierarchy is an explicit tree selector used by the
        // department workbench. Regular list consumers receive pagination.
        if ($request->boolean('tree')) {
            return response()->json($query->get()->map($this->withTradeType(...)));
        }

        return $this->paginated($query->paginate($this->perPage($request))->through($this->withTradeType(...)));
    }

    public function show(Request $request, int $legacyId, RbacBootstrapService $rbac)
    {
        $this->authorizePermission($request, 'system.department.view');
        $rbac->bootstrap();
        $department = DB::table('erp_departments')->where('legacy_id', $legacyId)->whereNull('deleted_at')->first();
        abort_unless($department, 404, '部门不存在或已删除。');

        return response()->json($this->withTradeType($department));
    }

    private function withTradeType(object $department): object
    {
        $department->effective_trade_type = CrmNineStepCatalog::tradeType($department->legacy_id);

        return $department;
    }

    public function members(Request $request, int $legacyId, RbacBootstrapService $rbac)
    {
        $this->authorizePermission($request, 'system.department.view');
        $rbac->bootstrap();

        abort_unless(DB::table('erp_departments')->where('legacy_id', $legacyId)->whereNull('deleted_at')->exists(), 404, '部门不存在或已删除。');

        $base = DB::table('erp_department_users as du')
            ->join('erp_legacy_admin_users as u', 'du.user_legacy_id', '=', 'u.legacy_id')
            ->whereNull('u.deleted_at')
            ->where('du.department_legacy_id', $legacyId);

        $principals = (clone $base)
            ->where('du.is_principal', true)
            ->orderByDesc('du.is_principal')
            ->orderBy('u.legacy_id')
            ->get([
                'u.legacy_id as id',
                'u.username',
                'u.nickname',
                'u.mobile',
                'u.status',
                'u.auth_group_names',
                'du.is_principal',
                'du.is_owner',
            ]);

        $query = $base
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('u.nickname', 'like', "%{$keyword}%")
                        ->orWhere('u.username', 'like', "%{$keyword}%")
                        ->orWhere('u.mobile', 'like', "%{$keyword}%");
                });
            })
            ->when($request->filled('status'), fn ($q) => $q->whereIn('u.status', $request->input('status') === 'normal' ? ['normal', 'active'] : ['hidden', 'disabled']))
            ->when($request->input('role') === 'principal', fn ($q) => $q->where('du.is_principal', true))
            ->when($request->input('role') === 'normal', fn ($q) => $q->where('du.is_principal', false))
            ->when($request->input('role') === 'sales', fn ($q) => app(BusinessStaffService::class)->applyActive($q, 'sales', 'u.legacy_id'))
            ->orderByDesc('du.is_principal')
            ->orderBy('u.legacy_id')
            ->select([
                'u.legacy_id as id',
                'u.username',
                'u.nickname',
                'u.mobile',
                'u.status',
                'du.is_principal',
                'du.is_owner',
            ]);

        $paginator = $query->paginate($this->perPage($request));
        $paginator->through(function (object $member): object {
            $identity = DB::table('erp_legacy_admin_users')->where('legacy_id', $member->id)->first();
            $member->data_scope = app(AuthContextService::class)->dataScope($identity);
            return $member;
        });

        return response()->json([
            'data' => $paginator->items(),
            'principals' => $principals,
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(Request $request, SystemAdministrationApplicationService $service)
    {
        return response()->json($service->saveDepartment(null, $request->all(), ...$this->context($request, 'system.department.save')), 201);
    }

    public function update(Request $request, int $legacyId, SystemAdministrationApplicationService $service)
    {
        return response()->json($service->saveDepartment($legacyId, $request->all(), ...$this->context($request, 'system.department.save')));
    }

    public function destroy(Request $request, int $legacyId, SystemAdministrationApplicationService $service)
    {
        return response()->json($service->deleteDepartment($legacyId, $request->all(), ...$this->context($request, 'system.department.delete')));
    }

    public function savePrincipals(Request $request, int $legacyId, SystemAdministrationApplicationService $service)
    {
        return response()->json($service->saveDepartmentPrincipals($legacyId, $request->all(), ...$this->context($request, 'system.department.set_principal')));
    }

    private function context(Request $request, string $permission): array
    {
        $this->authorizePermission($request, $permission);
        $auth = app(AuthContextService::class);
        $user = $request->attributes->get('erp_user') ?: $auth->currentUser($request);
        return [$user, $auth->permissionCodes($user), $auth->isSuperAdmin($user)];
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->input('per_page', 10)));
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        $auth = app(AuthContextService::class);
        $user = $request->attributes->get('erp_user') ?: $auth->currentUser($request);
        abort_unless($user, 401, '请先登录 ERP。');
        abort_unless($auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true), 403, '当前用户没有部门管理权限。');
    }

    private function paginated(LengthAwarePaginator $paginator)
    {
        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
