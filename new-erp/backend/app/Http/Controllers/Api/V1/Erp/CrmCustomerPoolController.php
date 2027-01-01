<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmCustomerPool;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\BusinessStaffService;
use App\Services\Erp\Crm\CrmCustomerPoolService;
use App\Services\Erp\Crm\CrmNineStepCatalog;
use App\Services\Erp\Crm\CrmSalesStaffService;
use App\Services\Erp\Crm\CrmSettingsAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CrmCustomerPoolController extends Controller
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public function catalog(Request $request)
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        // 对齐销售本人新建客户时的自动归属。目录查询只读取有效档案，不触发业务员历史补录。
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $actor->legacy_id)->whereNull('deleted_at');
        app(BusinessStaffService::class)->applyActive($user, 'sales');
        $department = $user->exists() ? app(CrmSalesStaffService::class)->departmentOf($actor->legacy_id) : null;

        return response()->json(['data' => CrmNineStepCatalog::metadataForDepartment('all', $department) + ['customer_owner_department_legacy_id' => $department]]);
    }

    public function index(Request $request, CrmCustomerPoolService $service)
    {
        return response()->json($this->access->listing($request, 'pool', CrmCustomerPool::query(), $service->present(...)));
    }

    public function store(Request $request, CrmCustomerPoolService $service)
    {
        $actor = $this->access->actor($request, 'pool', 'create');

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, CrmCustomerPoolService $service)
    {
        $actor = $this->access->actor($request, 'pool', 'edit');

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function status(Request $request, int $id, CrmCustomerPoolService $service)
    {
        $actor = $this->access->actor($request, 'pool', 'edit');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    public function destroy(Request $request, int $id, CrmCustomerPoolService $service)
    {
        $actor = $this->access->actor($request, 'pool', 'delete');
        $data = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $data['expected_version'], $actor);

        return response()->json(['message' => '客户池已删除']);
    }

    private function payload(Request $r, bool $edit): array
    {
        return $r->validate([
            'pool_code' => 'required|string|max:64', 'pool_name' => 'required|string|max:80', 'group_code' => 'required|in:lead,opportunity,customer',
            'applicable_scopes' => 'required|array|min:1|max:3', 'applicable_scopes.*' => 'required|in:lead,opportunity,customer|distinct',
            'default_scopes' => 'nullable|array|list|max:3', 'default_scopes.*' => 'required|string|in:lead,opportunity,customer|distinct',
            'department_legacy_ids' => 'nullable|array|max:1|list', 'department_legacy_ids.*' => 'required|integer|min:1|distinct',
            'legacy_aliases' => 'nullable|array|max:50', 'legacy_aliases.*' => 'required|string|max:80|distinct',
            'sort_order' => 'nullable|integer|min:0', 'status' => 'nullable|in:enabled,disabled',
            'expected_version' => ($edit ? 'required' : 'nullable').'|string|size:64',
        ], ['department_legacy_ids.max' => CrmSettingsAccessService::SINGLE_DEPARTMENT]);
    }
}
