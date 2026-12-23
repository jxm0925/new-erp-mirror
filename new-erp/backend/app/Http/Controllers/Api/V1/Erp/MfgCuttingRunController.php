<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Manufacturing\CuttingRunItems;
use App\Services\Erp\Manufacturing\CuttingRunService;
use Illuminate\Http\Request;

/** 集中开料：自由开料入正式库存，旧 BOM 批次继续按件分配。 */
class MfgCuttingRunController extends Controller
{
    private function filters(Request $request): array
    {
        $this->user($request, false);
        return $request->validate(['keyword' => 'nullable|string|max:120', 'category_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);
    }

    public function outputItems(Request $request, CuttingRunItems $items)
    {
        return response()->json(['data' => $items->outputItems($this->filters($request))]);
    }

    public function materialCategories(Request $request, CuttingRunItems $items)
    {
        return response()->json(['data' => $items->materialCategories($this->filters($request))]);
    }

    public function materialCandidates(Request $request, CuttingRunItems $items)
    {
        return response()->json(['data' => $items->materialCandidates($this->filters($request))]);
    }

    public function boms(Request $request, CuttingRunService $runs)
    {
        return response()->json(['data' => $runs->boms($this->filters($request))]);
    }

    public function index(Request $request, CuttingRunService $runs)
    {
        $this->user($request, false);
        $data = $request->validate(['status' => 'nullable|in:running,awaiting_confirm,finished,cancelled', 'output_item_id' => 'nullable|integer|min:1', 'only_left' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);
        return response()->json($runs->index($data));
    }

    public function show(Request $request, int $id, CuttingRunService $runs)
    {
        $user = $this->user($request, false);
        return response()->json(['data' => $runs->show($id, $user)]);
    }

    public function store(Request $request, CuttingRunService $runs)
    {
        $user = $this->user($request, true);
        $data = $request->validate(['mode' => 'sometimes|in:bom,free_stock', 'remark' => 'nullable|string|max:500'] +
            ($request->input('mode') === 'free_stock'
                ? ['output_item_id' => 'required|integer|min:1']
                : ['bom_id' => 'required|integer|min:1', 'set_qty' => 'required|integer|min:1|max:10000']));
        return response()->json(['message' => '已开始开料并计时。', 'data' => $runs->start($data, $user)]);
    }

    public function registerInput(Request $request, int $id, CuttingRunService $runs)
    {
        $user = $this->user($request, true);
        $run = $runs->registerInput($id, $request->only(['item_id', 'qty', 'client_command_id', 'remark']), $user);
        return response()->json(['message' => '原料实耗已登记。', 'data' => $run]);
    }

    public function revokeInput(Request $request, int $id, int $inputId, CuttingRunService $runs)
    {
        $run = $runs->revokeInput($id, $inputId, $this->user($request, true));
        return response()->json(['message' => '已撤销，原料已退回原库位。', 'data' => $run]);
    }

    public function action(Request $request, int $id, CuttingRunService $runs)
    {
        $user = $this->user($request, true);
        $action = $request->validate(['action' => 'required|in:start,pause,finish,cancel'])['action'];
        if ($action === 'finish') {
            $commandId = $request->validate(['client_command_id' => 'required|string|max:120'])['client_command_id'];
            $data = $request->only(['expected_version', 'remark', 'lines', 'output_qty', 'warehouse_id', 'location_id']);
            $auth = app(AuthContextService::class);
            $result = app(\App\Services\Erp\WarehouseCommandService::class)->run('cutting_run.finish', $id, $commandId, $data,
                $user, $auth->permissionCodes($user), $auth->isSuperAdmin($user))['result'];
            if (($result['mode'] ?? null) === 'free_stock') {
                return response()->json(['message' => $result['inventory_receipt_transaction_id'] ? '已结束，产出已记入正式库存。' : '已按零产出结束。', 'data' => $result]);
            }
            return response()->json(['message' => $result['status'] === 'awaiting_confirm' ? '实际件数已记录并停止计时，请下料人补齐各来源实际余料登记。'
                : '已结束，切好的件和实际工时可以按工单领用。', 'data' => $result]);
        }
        if ($action === 'cancel') return response()->json(['message' => '已作废。', 'data' => $runs->cancel($id, $user,
            $request->validate(['expected_version' => 'sometimes|integer|min:1', 'remark' => 'nullable|string|max:500']))]);
        return response()->json(['message' => $action === 'start' ? '开始计时。' : '已暂停计时。', 'data' => $runs->timing($id, $action, $user)]);
    }

    private function user(Request $request, bool $write): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (! $user) throw new WorkOrderDomainException('unauthenticated', '请先登录 ERP。', 401);
        $codes = $auth->permissionCodes($user);
        $permissions = $write ? ['production.task.execute', 'production.work_order.edit'] : ['production.work_order.view', 'production.work_order.edit', 'production.task.view', 'production.task.execute'];
        if (! $auth->isSuperAdmin($user) && ! array_intersect($permissions, $codes)) throw new WorkOrderDomainException('permission_denied', '当前账号没有集中开料权限。', 403);
        return $user;
    }
}
