<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\BusinessLineApplicationService;
use App\Services\Erp\Crm\CrmSettingsAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BusinessLineController extends Controller
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public function index(Request $request)
    {
        return response()->json($this->access->listing($request, 'business_line', DB::table('erp_business_lines'), BusinessLineApplicationService::present(...)));
    }

    public function store(Request $request, BusinessLineApplicationService $service)
    {
        $actor = $this->access->actor($request, 'business_line', 'create');

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, BusinessLineApplicationService $service)
    {
        $actor = $this->access->actor($request, 'business_line', 'edit');

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function status(Request $request, int $id, BusinessLineApplicationService $service)
    {
        $actor = $this->access->actor($request, 'business_line', 'edit');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    public function destroy(Request $request, int $id, BusinessLineApplicationService $service)
    {
        $actor = $this->access->actor($request, 'business_line', 'delete');
        $data = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $data['expected_version'], $actor);

        return response()->json(['message' => '业务线已删除']);
    }

    private function payload(Request $request, bool $editing): array
    {
        return $request->validate([
            'code' => 'nullable|string|max:64', 'name' => 'required|string|max:80',
            'department_legacy_ids' => 'nullable|array|max:1|list', 'department_legacy_ids.*' => 'required|integer|min:1|distinct',
            'sort_order' => 'sometimes|integer|min:0|max:2147483647', 'sort' => 'sometimes|integer|min:0|max:2147483647',
            'status' => 'sometimes|in:enabled,disabled', 'remark' => 'nullable|string|max:500',
            'expected_version' => $editing ? 'required|string|size:64' : 'prohibited',
            'client_request_id' => $editing ? 'prohibited' : 'nullable|uuid',
        ], ['department_legacy_ids.max' => CrmSettingsAccessService::SINGLE_DEPARTMENT]);
    }
}
