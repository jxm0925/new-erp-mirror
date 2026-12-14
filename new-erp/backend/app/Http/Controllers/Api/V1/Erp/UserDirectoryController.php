<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ErpUserDirectoryService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class UserDirectoryController extends Controller
{
    public function users(Request $request, ErpUserDirectoryService $service, AuthContextService $auth)
    {
        $user = $auth->currentUser($request);
        $permissions = $user ? $auth->permissionCodes($user) : [];
        $scope = (string) $request->input('scope', 'system');
        $required = match ($scope) {
            'warehouse' => ['master.warehouse.create', 'master.warehouse.edit'],
            'production' => ['production.work_order.view', 'production.operation.edit'],
            'sales' => ['sales.order', 'sales_return.view', 'aftersales.create', 'sales_order.view', 'sales_order.create', 'sales.order.create', 'sales.order.edit', 'sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit'],
            'sales_share' => ['sales_order.view', 'sales_order.create', 'sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit'],
            default => ['system.admin.view'],
        };
        $admin = $user && $auth->isSuperAdmin($user);
        $grants = array_values(array_intersect($required, $permissions));
        if (! $user || (! $admin && $grants === [])) {
            return response()->json([
                'message' => '无权读取该用户目录。',
                'error_code' => 'permission_denied',
                'errors' => ['permission' => ['无权读取该用户目录。']],
                'details' => ['required_any' => $required],
            ], 403);
        }

        // 仅凭售后新建权查询负责人时，沿用销售人员数据范围，不附带全公司部门树或无分页目录。
        $aftersalesOnly = ! $admin && $scope === 'sales' && $grants === ['aftersales.create'];
        $selected = $request->validate(['ids' => 'nullable|array|max:1000', 'ids.*' => 'required|integer|min:1|distinct']);
        $result = $service->users([
            'scope' => $scope,
            'admin_list' => $scope === 'system',
            'capability' => $scope === 'production' && in_array($request->input('capability'), ['collaborate', 'execute'], true) ? $request->input('capability') : null,
            'status' => $request->input('status', 'normal'),
            'department_name' => $request->input('department_name'),
            'department_id' => $request->integer('department_id'),
            'group_name' => $request->input('group_name'),
            'role_id' => $request->integer('role_id'),
            'data_scope' => $request->input('data_scope'),
            'keyword' => $request->input('keyword'),
            'sales_user_legacy_id' => $request->integer('sales_user_legacy_id'),
            ...array_intersect_key($selected, ['ids' => true]),
            'page' => $aftersalesOnly ? max(1, $request->integer('page', 1)) : $request->input('page'),
            'per_page' => $request->input('per_page'),
        ], $user);

        if ($result instanceof LengthAwarePaginator) {
            return response()->json([
                'data' => $result->items(),
                ...($scope === 'system' ? ['stats' => $service->adminStats()] : []),
                ...(! $aftersalesOnly && in_array($scope, ['warehouse', 'production', 'sales', 'sales_share'], true) && $request->boolean('include_departments') ? [
                    // 选择器明确请求部门树，仅提供真实分类，不额外授予系统账号管理权限。
                    'departments' => DB::table('erp_departments')->whereNull('deleted_at')->orderBy('sort')->orderBy('legacy_id')
                        ->get(['legacy_id as id', 'parent_legacy_id as parent_id', 'name']),
                ] : []),
                'meta' => [
                    'total' => $result->total(),
                    'per_page' => $result->perPage(),
                    'current_page' => $result->currentPage(),
                    'last_page' => $result->lastPage(),
                ],
            ]);
        }

        return response()->json($result);
    }

}
