<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmStageTemplate;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Crm\CrmStageTemplateService;
use App\Services\Erp\MasterDataAccessService;
use Illuminate\Http\Request;

final class CrmStageTemplateController extends Controller
{
    public function index(Request $request, CrmStageTemplateService $service)
    {
        abort_unless(app(AuthContextService::class)->currentUser($request), 401, '未登录');
        $data = $request->validate(['keyword' => 'nullable|string|max:160', 'status' => 'nullable|in:enabled,disabled', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = CrmStageTemplate::query();
        $stats = ['total' => (clone $query)->count(), 'enabled' => (clone $query)->where('status', 'enabled')->count(), 'disabled' => (clone $query)->where('status', 'disabled')->count()];
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['keyword'])) {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$data['keyword'].'%')->orWhere('code', 'like', '%'.$data['keyword'].'%'));
        }
        $page = $query->orderBy('sort_order')->orderBy('id')->paginate($data['per_page'] ?? 10)->through(fn ($row) => $service->present($row));

        return response()->json($page->toArray() + ['stats' => $stats, 'departments' => $service->departments()]);
    }

    public function store(Request $request, CrmStageTemplateService $service)
    {
        $actor = $this->actor($request);

        return response()->json(['data' => $service->save(null, $this->payload($request, false), $actor)], 201);
    }

    public function update(Request $request, int $id, CrmStageTemplateService $service)
    {
        $actor = $this->actor($request);

        return response()->json(['data' => $service->save($id, $this->payload($request, true), $actor)]);
    }

    public function toggle(Request $request, int $id, CrmStageTemplateService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|string|size:64']);

        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $actor)]);
    }

    private function actor(Request $request): object
    {
        return app(MasterDataAccessService::class)->authorize($request, 'business-lines', 'create');
    }

    private function payload(Request $request, bool $edit): array
    {
        return $request->validate([
            'code' => 'required|string|max:40', 'name' => 'required|string|max:100', 'department_legacy_ids' => 'nullable|array|max:1000',
            'department_legacy_ids.*' => 'required|integer|min:1|distinct', 'is_default' => 'required|boolean', 'status' => 'required|in:enabled,disabled',
            'sort_order' => 'nullable|integer|min:0', 'remark' => 'nullable|string|max:500', 'stages' => 'required|array|min:1|max:100',
            'stages.*.key' => 'required|string|max:80', 'stages.*.label' => 'required|string|max:80', 'stages.*.scope' => 'required|in:lead,opportunity,customer',
            'stages.*.probability' => 'nullable|string|max:80', 'stages.*.milestone' => 'required|in:recorded,contacted,confirmed,proposal,negotiation,won',
            'stages.*.sort_order' => 'required|integer|min:0', 'expected_version' => ($edit ? 'required' : 'nullable').'|string|size:64',
        ]);
    }
}
