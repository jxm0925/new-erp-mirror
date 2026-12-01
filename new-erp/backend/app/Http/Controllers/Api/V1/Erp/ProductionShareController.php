<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Manufacturing\ProductionShareApplicationService;
use Illuminate\Http\Request;

/** 提成分摊规则与订单份额调整；业务规则和权限校验都在 ProductionShareApplicationService。 */
class ProductionShareController extends Controller
{
    public function rule(Request $request, ProductionShareApplicationService $shares)
    {
        $user = $this->user($request);
        $auth = app(AuthContextService::class);
        if (! $auth->isSuperAdmin($user) && ! array_intersect(['production.performance.view', 'production.performance.edit', 'production.performance.manage',
            'production.performance_stats'], $auth->permissionCodes($user)))
            throw new WorkOrderDomainException('permission_denied', '当前账号没有查看提成分摊规则的权限。', 403);
        return response()->json(['data' => $shares->rule()]);
    }

    public function saveRule(Request $request, ProductionShareApplicationService $shares)
    {
        $data = $request->validate(['owner_share_ratio' => 'required|numeric|min:0|max:1', 'expected_version' => 'nullable|integer|min:0',
            'remark' => 'nullable|string|max:500']);
        return response()->json(['message' => '分摊规则已保存。', 'data' => $shares->saveRule($data, $this->user($request))]);
    }

    public function adjust(Request $request, int $id, ProductionShareApplicationService $shares)
    {
        $data = $request->validate(['source_type' => 'required|string|in:mfg_operation,packing_operation', 'source_id' => 'required|integer|min:1',
            'shares' => 'required|array|min:2|max:100', 'shares.*.employee_legacy_id' => 'required|integer|min:1|distinct',
            'shares.*.share_ratio' => 'required|numeric|min:0|max:1', 'reason' => 'required|string|max:500', 'expected_version' => 'required|integer|min:0']);
        return response()->json(['message' => '比例已调整。', 'data' => $shares->adjust($id, $data, $this->user($request))]);
    }

    public function settle(Request $request, int $id, ProductionShareApplicationService $shares)
    {
        return response()->json(['message' => '提成已确认结算。', 'data' => $shares->settle($id, $this->user($request))]);
    }

    private function user(Request $request): object
    {
        $user = app(AuthContextService::class)->currentUser($request);
        if (! $user) throw new WorkOrderDomainException('unauthenticated', '请先登录 ERP。', 401);
        return $user;
    }
}
