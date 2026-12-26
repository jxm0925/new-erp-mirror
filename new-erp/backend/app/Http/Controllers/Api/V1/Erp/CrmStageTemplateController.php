<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmStageTemplate;
use App\Services\Erp\Crm\CrmSettingsAccessService;
use App\Services\Erp\Crm\CrmStageTemplateService;
use Illuminate\Http\Request;

final class CrmStageTemplateController extends Controller
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public function index(Request $request, CrmStageTemplateService $service)
    {
        return response()->json($this->access->listing($request, 'stage', CrmStageTemplate::query(), $service->present(...)));
    }

    public function store(Request $request, CrmStageTemplateService $service)
    {
        $actor = $this->access->actor($request, 'stage', 'create');

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, CrmStageTemplateService $service)
    {
        $actor = $this->access->actor($request, 'stage', 'edit');

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function toggle(Request $request, int $id, CrmStageTemplateService $service)
    {
        $actor = $this->access->actor($request, 'stage', 'edit');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    public function destroy(Request $request, int $id, CrmStageTemplateService $service)
    {
        $actor = $this->access->actor($request, 'stage', 'delete');
        $data = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $data['expected_version'], $actor);

        return response()->json(['message' => '销售推进模板已删除']);
    }

    private function payload(Request $request, bool $edit): array
    {
        return $request->validate([
            'code' => 'required|string|max:40', 'name' => 'required|string|max:100', 'department_legacy_ids' => 'nullable|array|max:1|list',
            'department_legacy_ids.*' => 'required|integer|min:1|distinct', 'is_default' => 'sometimes|boolean', 'status' => 'required|in:enabled,disabled',
            'sort_order' => 'nullable|integer|min:0', 'remark' => 'nullable|string|max:500', 'stages' => 'required|array|min:1|max:100',
            'stages.*.key' => 'required|string|max:80', 'stages.*.label' => 'required|string|max:80', 'stages.*.scope' => 'required|in:lead,opportunity,customer',
            'stages.*.probability' => 'nullable|string|max:80', 'stages.*.milestone' => 'required|in:recorded,contacted,confirmed,proposal,negotiation,won',
            'stages.*.sort_order' => 'required|integer|min:0', 'expected_version' => ($edit ? 'required' : 'nullable').'|string|size:64',
        ], ['department_legacy_ids.max' => CrmSettingsAccessService::SINGLE_DEPARTMENT]);
    }
}
