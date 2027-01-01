<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Manufacturing\ProductionShareApplicationService;
use App\Services\Erp\ProductionPerformanceCalculator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
        return response()->json(['data' => $shares->rule($user)]);
    }

    public function saveRule(Request $request, ProductionShareApplicationService $shares)
    {
        $data = $request->validate($this->ruleFields() + [
            'settlement_trigger' => ['sometimes', 'string', Rule::in(array_keys(ProductionPerformanceCalculator::TRIGGERS))],
            'accessory_commission_enabled' => 'sometimes|boolean',
            'picking_commission_mode' => 'sometimes|string|in:none,sales_ratio,fixed_piece_rate',
            'picking_commission_rate' => 'nullable|numeric|min:0|max:1',
            'picking_fixed_unit_price' => 'nullable|numeric|gt:0|max:99999999.9999',
        ]);
        return response()->json(['message' => '分摊规则已保存。', 'data' => $shares->saveRule($data, $this->user($request))]);
    }

    public function saveOverride(Request $request, ProductionShareApplicationService $shares, ?int $id = null)
    {
        $required = $id ? 'sometimes' : 'required';
        $data = $request->validate([
            'scope_type' => $required.'|string|in:stage,operation',
            'scope_id' => $required.'|integer|min:1',
            'expected_version' => $id ? 'required|integer|min:1' : 'nullable|integer|in:0',
        ] + $this->ruleFields());
        return response()->json(['message' => '覆盖规则已保存。', 'data' => $shares->saveOverride($id, $data, $this->user($request))]);
    }

    public function deleteOverride(Request $request, int $id, ProductionShareApplicationService $shares)
    {
        $data = $request->validate(['expected_version' => 'required|integer|min:1']);
        return response()->json(['message' => '覆盖规则已删除。', 'data' => $shares->deleteOverride($id, $data, $this->user($request))]);
    }

    private function ruleFields(): array
    {
        return ['share_mode' => ['sometimes', 'string', Rule::in(array_keys(ProductionPerformanceCalculator::SHARE_MODES))],
            'owner_share_ratio' => 'nullable|numeric|min:0|max:1', 'expected_version' => 'nullable|integer|min:0',
            'remark' => 'nullable|string|max:500'];
    }

    public function adjust(Request $request, int $id, ProductionShareApplicationService $shares)
    {
        $data = $request->validate(['source_type' => 'required|string|in:mfg_operation,packing_operation,pick_task', 'source_id' => 'required|integer|min:1',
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
