<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmSourceChannel;
use App\Services\Erp\Crm\CrmDepartmentScope;
use App\Services\Erp\Crm\CrmSourceChannelService;
use App\Services\Erp\Crm\CrmStageTemplateService;
use App\Services\Erp\MasterDataAccessService;
use Illuminate\Http\Request;

final class CrmSourceChannelController extends Controller
{
    public function index(Request $request, CrmSourceChannelService $service)
    {
        app(MasterDataAccessService::class)->authorizeRead($request, 'business-lines');
        $data = $request->validate([
            'keyword' => 'nullable|string|max:160', 'status' => 'nullable|in:enabled,disabled',
            'department_legacy_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $counts = CrmSourceChannel::query()->selectRaw('status, COUNT(*) as amount')->groupBy('status')->pluck('amount', 'status');
        $stats = ['total' => $counts->sum(), 'enabled' => (int) $counts->get('enabled', 0), 'disabled' => (int) $counts->get('disabled', 0)];
        $query = CrmSourceChannel::query();
        if (isset($data['department_legacy_id'])) CrmDepartmentScope::constrain($query, $data['department_legacy_id']);
        if (isset($data['status'])) $query->where('status', $data['status']);
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%")
                ->orWhere('remark', 'like', "%{$keyword}%"));
        }
        $page = $query->orderBy('sort_order')->orderBy('id')->paginate($data['per_page'] ?? 10)
            ->through(fn ($channel) => $service->present($channel));

        return response()->json($page->toArray() + ['stats' => $stats, 'departments' => app(CrmStageTemplateService::class)->departments()]);
    }

    public function store(Request $request, CrmSourceChannelService $service)
    {
        $actor = $this->actor($request);

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->actor($request);

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function status(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    public function destroy(Request $request, int $id, CrmSourceChannelService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['expected_version' => 'required|string|size:64']);
        $service->delete($id, $data['expected_version'], $actor);

        return response()->json(['message' => '来源渠道已删除']);
    }

    private function actor(Request $request): object
    {
        return app(MasterDataAccessService::class)->authorize($request, 'business-lines', 'create');
    }

    private function payload(Request $request, bool $editing): array
    {
        return $request->validate([
            'code' => 'required|string|max:64', 'name' => 'required|string|max:80',
            'department_legacy_ids' => 'nullable|array|max:1000', 'department_legacy_ids.*' => 'required|integer|min:1|distinct',
            'requires_platform_identity' => 'sometimes|boolean', 'sort_order' => 'sometimes|integer|min:0|max:9999',
            'status' => 'sometimes|in:enabled,disabled', 'remark' => 'nullable|string|max:500',
            'expected_version' => $editing ? 'required|string|size:64' : 'nullable|string|size:64',
        ]);
    }
}
