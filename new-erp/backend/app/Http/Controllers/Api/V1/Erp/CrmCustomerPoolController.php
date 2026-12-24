<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmCustomerPool;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\BusinessStaffService;
use App\Services\Erp\Crm\CrmCustomerPoolService;
use App\Services\Erp\Crm\CrmDepartmentScope;
use App\Services\Erp\Crm\CrmNineStepCatalog;
use App\Services\Erp\Crm\CrmSalesStaffService;
use App\Services\Erp\Crm\CrmStageTemplateService;
use App\Services\Erp\MasterDataAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CrmCustomerPoolController extends Controller
{
    public function catalog(Request $request)
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        // 对齐销售本人新建客户时的自动归属。目录查询只读取有效档案，不触发业务员历史补录。
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $actor->legacy_id)->whereNull('deleted_at');
        app(BusinessStaffService::class)->applyActive($user, 'sales');
        $department = $user->exists() ? app(CrmSalesStaffService::class)->departmentOf($actor->legacy_id) : null;

        return response()->json(['data' => CrmNineStepCatalog::metadata('all') + ['customer_owner_department_legacy_id' => $department]]);
    }

    public function index(Request $request, CrmCustomerPoolService $service)
    {
        abort_unless(app(AuthContextService::class)->currentUser($request), 401, '未登录');
        $data = $request->validate([
            'scope' => 'nullable|in:lead,opportunity,customer', 'keyword' => 'nullable|string|max:160',
            'status' => 'nullable|in:enabled,disabled', 'department_legacy_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100', 'include_stats' => 'nullable|boolean',
        ]);
        $q = CrmCustomerPool::query();
        $stats = ['total' => (clone $q)->count(), 'enabled' => (clone $q)->where('status', 'enabled')->count(), 'disabled' => (clone $q)->where('status', 'disabled')->count()];
        if (isset($data['department_legacy_id'])) CrmDepartmentScope::constrain($q, $data['department_legacy_id']);
        if (! empty($data['scope'])) {
            $q->whereJsonContains('applicable_scopes', $data['scope']);
        }
        if (! empty($data['status'])) {
            $q->where('status', $data['status']);
        }
        if (($data['keyword'] ?? '') !== '') {
            $q->where(fn ($q) => $q->where('pool_name', 'like', '%'.$data['keyword'].'%')->orWhere('pool_code', 'like', '%'.$data['keyword'].'%'));
        }
        $p = $q->orderBy('sort_order')->orderBy('id')->paginate($data['per_page'] ?? 10)->through(fn ($p) => $service->present($p));

        return response()->json($p->toArray() + ['stats' => $stats, 'departments' => app(CrmStageTemplateService::class)->departments()]);
    }

    public function store(Request $request, CrmCustomerPoolService $service)
    {
        return response()->json(['data' => $service->save(null, $this->payload($request, false), $this->actor($request))], 201);
    }

    public function update(Request $request, int $id, CrmCustomerPoolService $service)
    {
        return response()->json(['data' => $service->save($id, $this->payload($request, true), $this->actor($request))]);
    }

    public function status(Request $request, int $id, CrmCustomerPoolService $service)
    {
        $a = $this->actor($request);
        $d = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $d['status'], $d['expected_version'], $a)]);
    }

    public function destroy(Request $request, int $id, CrmCustomerPoolService $service)
    {
        $a = $this->actor($request);
        $d = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $d['expected_version'], $a);

        return response()->json(['message' => '客户池已删除']);
    }

    private function actor(Request $r): object
    {
        return app(MasterDataAccessService::class)->authorize($r, 'business-lines', 'create');
    }

    private function payload(Request $r, bool $edit): array
    {
        return $r->validate([
            'pool_code' => 'required|string|max:64', 'pool_name' => 'required|string|max:80', 'group_code' => 'required|in:lead,opportunity,customer',
            'applicable_scopes' => 'required|array|min:1|max:3', 'applicable_scopes.*' => 'required|in:lead,opportunity,customer|distinct',
            'department_legacy_ids' => 'nullable|array|max:1000', 'department_legacy_ids.*' => 'required|integer|min:1|distinct',
            'legacy_aliases' => 'nullable|array|max:50', 'legacy_aliases.*' => 'required|string|max:80|distinct',
            'sort_order' => 'nullable|integer|min:0', 'status' => 'nullable|in:enabled,disabled',
            'expected_version' => ($edit ? 'required' : 'nullable').'|string|size:64',
        ]);
    }
}
