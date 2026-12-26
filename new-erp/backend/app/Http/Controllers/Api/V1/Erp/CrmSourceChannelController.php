<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmSourceChannel;
use App\Services\Erp\Crm\CrmSourceChannelService;
use App\Services\Erp\Crm\CrmSettingsAccessService;
use Illuminate\Http\Request;

final class CrmSourceChannelController extends Controller
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public function index(Request $request, CrmSourceChannelService $service)
    {
        return response()->json($this->access->listing($request, 'channel', CrmSourceChannel::query(), $service->present(...)));
    }

    public function store(Request $request, CrmSourceChannelService $service)
    {
        $actor = $this->access->actor($request, 'channel', 'create');

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->access->actor($request, 'channel', 'edit');

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function status(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->access->actor($request, 'channel', 'edit');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    public function destroy(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->access->actor($request, 'channel', 'delete');
        $data = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $data['expected_version'], $actor);

        return response()->json(['message' => '来源渠道已删除']);
    }

    private function payload(Request $request, bool $editing): array
    {
        return $request->validate([
            'code' => 'required|string|max:64', 'name' => 'required|string|max:80',
            'department_legacy_ids' => 'nullable|array|max:1|list', 'department_legacy_ids.*' => 'required|integer|min:1|distinct',
            'requires_platform_identity' => 'sometimes|boolean', 'sort_order' => 'sometimes|integer|min:0|max:9999',
            'status' => 'sometimes|in:enabled,disabled', 'remark' => 'nullable|string|max:500',
            'expected_version' => $editing ? 'required|string|size:64' : 'nullable|string|size:64',
        ], ['department_legacy_ids.max' => CrmSettingsAccessService::SINGLE_DEPARTMENT]);
    }
}
