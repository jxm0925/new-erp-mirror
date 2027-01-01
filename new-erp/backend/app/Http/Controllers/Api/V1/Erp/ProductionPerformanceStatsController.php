<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Manufacturing\PerformanceLedgerService;
use App\Services\Erp\Manufacturing\PerformanceStatsService;
use App\Services\Erp\Manufacturing\WorkOrderReadAccessService;
use Illuminate\Http\Request;

/** 订单提成与工时统计（只读）：订单列表、订单明细（含库存半成品按用量追溯）、备货批次去向。 */
class ProductionPerformanceStatsController extends Controller
{
    private const STAGE_FILTER = ['production_stage_id' => 'nullable|integer|min:0'];

    public function index(Request $request, PerformanceStatsService $stats)
    {
        $amounts = $this->user($request);
        $data = $request->validate(self::STAGE_FILTER + ['keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:30']);
        return response()->json($stats->index($data, $amounts));
    }

    public function show(Request $request, int $id, PerformanceStatsService $stats)
    {
        $amounts = $this->user($request);
        $filters = $request->validate(self::STAGE_FILTER + ['page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $canAdjust = $auth->isSuperAdmin($user) || in_array('production.performance_stats.adjust', $auth->permissionCodes($user), true);
        return response()->json(['data' => $stats->order($id, $amounts, $filters) + ['permissions' => ['adjust_shares' => $canAdjust]]]);
    }

    public function batch(Request $request, PerformanceLedgerService $ledger)
    {
        $this->user($request);
        $data = $request->validate(['work_order_id' => 'nullable|integer|min:1', 'work_order_no' => 'nullable|string|max:60|required_without:work_order_id']);
        return response()->json(['data' => $ledger->batch(isset($data['work_order_id']) ? (int) $data['work_order_id'] : null, $data['work_order_no'] ?? null)]);
    }

    /** 月度结算：上月结转 + 本月新做 − 本月出库结算 = 结转下月。 */
    public function month(Request $request, PerformanceLedgerService $ledger)
    {
        $amounts = $this->user($request);
        $data = $request->validate(self::STAGE_FILTER + ['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'employee_legacy_id' => 'nullable|integer|min:1']);
        return response()->json(['data' => $ledger->month($data['month'], $amounts, isset($data['employee_legacy_id']) ? (int) $data['employee_legacy_id'] : null,
            isset($data['production_stage_id']) ? (int) $data['production_stage_id'] : null)]);
    }

    /** 本月生产明细：按人看本月参与完工几台、每台用了多少工时（按干活时间，不看出库）。 */
    public function production(Request $request, PerformanceLedgerService $ledger)
    {
        $this->user($request);
        $data = $request->validate(self::STAGE_FILTER + ['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'kind' => 'nullable|in:finished,semi,packing', 'employee_legacy_id' => 'nullable|integer|min:1']);
        return response()->json(['data' => $ledger->production($data['month'], $data['kind'] ?? null, isset($data['employee_legacy_id']) ? (int) $data['employee_legacy_id'] : null,
            isset($data['production_stage_id']) ? (int) $data['production_stage_id'] : null)]);
    }

    /** 按工单看工时对应的产品出库情况。 */
    public function workOrders(Request $request, PerformanceLedgerService $ledger)
    {
        $this->user($request);
        $data = $request->validate(self::STAGE_FILTER + ['keyword' => 'nullable|string|max:120', 'only_unsettled' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);
        return response()->json($ledger->workOrders($data));
    }

    /** 能看提成统计：提成统计菜单或维护提成模板；金额另需看金额权限。 */
    private function user(Request $request): bool
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (! $user) throw new WorkOrderDomainException('unauthenticated', '请先登录 ERP。', 401);
        $codes = $auth->permissionCodes($user);
        $super = $auth->isSuperAdmin($user);
        if (! $super && ! array_intersect(['production.performance_stats', 'production.performance.manage'], $codes))
            throw new WorkOrderDomainException('permission_denied', '当前账号没有提成统计权限。', 403);
        return WorkOrderReadAccessService::canViewSalesAmounts($super, $codes);
    }
}
