<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\CrmOpportunityFile;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Crm\CrmAssignmentAccessService;
use App\Services\Erp\Crm\CrmBusinessLineOptions;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use App\Services\Erp\Crm\CrmOpportunityApplicationService;
use App\Services\Erp\Crm\CrmNineStepCatalog;
use App\Services\Erp\Crm\CrmProgressApplicationService;
use App\Services\Erp\Crm\CrmCustomerPoolService;
use App\Services\Erp\Crm\CrmListViewQueryService;
use App\Services\Erp\Crm\CrmOpportunityOrderService;
use App\Services\Erp\Crm\CrmSalesStaffService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CrmOpportunityController extends Controller
{
    private const EXPECTED_AMOUNT_RULE = 'nullable|numeric|decimal:0,2|min:0|max:9999999999999999.99';

    public function __construct(private readonly CrmOpportunityApplicationService $opportunities) {}

    public function metadata(Request $request, CrmCustomerAccessService $access, CrmSalesStaffService $staff)
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        $canView = $access->can($actor, 'crm.opportunity.view');
        abort_unless($canView || $access->can($actor, 'crm.opportunity.create'), 403, '没有商机查看或创建权限。');
        $query = CrmOpportunity::query();
        if ($canView) $this->opportunities->applyVisible($query, $actor);
        else $query->whereRaw('1 = 0');
        $department = $staff->departmentOf((int) $actor->legacy_id);
        $metadata = CrmNineStepCatalog::metadataForDepartment('opportunity', $department);
        $abilities = [];
        foreach (['view', 'create', 'edit', 'stage', 'lose', 'follow', 'file', 'order'] as $action) $abilities[$action] = $access->can($actor, 'crm.opportunity.'.$action);
        return response()->json(['data' => [
            ...$metadata, 'stages' => array_column($metadata['nine_step_stages'], 'label', 'value'), 'statuses' => CrmOpportunityApplicationService::STATUSES,
            'file_categories' => CrmOpportunityApplicationService::FILE_CATEGORIES, 'file_statuses' => CrmOpportunityApplicationService::FILE_STATUSES,
            'currency_filters' => array_values(array_unique(array_merge($metadata['currencies'], (clone $query)->distinct()->pluck('currency')->filter()->all()))),
            'business_lines' => CrmBusinessLineOptions::forVisibleRecords(opportunities: $query),
            'current_user' => ['id' => (int) $actor->legacy_id, 'name' => ($actor->nickname ?? null) ?: $actor->username,
                'department_legacy_id' => $department, 'department_name' => $access->departmentName($department),
                'is_sales' => app(CrmAssignmentAccessService::class)->activeSales((int) $actor->legacy_id)], 'abilities' => $abilities,
        ]]);
    }

    public function owners(Request $request)
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        return response()->json($this->opportunities->owners($request->validate(['keyword' => 'nullable|string|max:100'] + $this->pageRules() + $this->idsRules()), $actor));
    }

    public function index(Request $request)
    {
        $actor = $this->user($request, 'view');
        $data = $request->validate([
            'keyword' => 'nullable|string|max:160', 'tab' => 'nullable|in:all,mine,delegated,collaborating,won,lost',
            'status' => ['nullable', Rule::in(array_keys(CrmOpportunityApplicationService::STATUSES))],
            'stage' => ['nullable', Rule::in(CrmNineStepCatalog::stageValues('opportunity'))],
            'department_legacy_id' => 'nullable|integer|min:1',
            'customer_id' => 'nullable|integer|min:1', 'source_lead_id' => 'nullable|integer|min:1', 'business_line' => 'nullable|string|max:120',
            'expected_close_from' => 'nullable|date_format:Y-m-d',
            'expected_close_to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('expected_close_from'), 'after_or_equal:expected_close_from')],
            'collaboratable' => 'nullable|boolean', 'customer_pool' => 'nullable|string|max:80',
        ] + $this->pageRules() + $this->idsRules() + CrmListViewQueryService::rules('opportunities'));
        $query = CrmOpportunity::query()->with('customer');
        $this->opportunities->applyVisible($query, $actor);
        if (! empty($data['department_legacy_id'])) {
            $query->whereIn('department_legacy_id', app(\App\Services\Erp\Crm\CrmAssignmentAccessService::class)->expandDepartments([(int) $data['department_legacy_id']]));
        }
        if (!empty($data['collaboratable'])) {
            $this->opportunities->applyManageable($query, $actor);
            if (!app(CrmCustomerAccessService::class)->can($actor, 'sales.customer.collaborate')) {
                $query->where('owner_legacy_id', $actor->legacy_id)->whereHas('customer', fn ($customer) => $customer->where('owner_legacy_id', $actor->legacy_id));
            }
        }
        if (!empty($data['ids'])) $query->whereIn('id', $data['ids']);
        foreach (['customer_id', 'source_lead_id', 'business_line', 'status'] as $field) if (filled($data[$field] ?? null)) $query->where($field, $data[$field]);
        if (!empty($data['customer_pool'])) {
            // 历史空池承接来源线索，和雷达、日报采用相同有效池，计数点开才能落到同一批商机。
            $effectivePool = DB::raw("COALESCE(NULLIF(erp_crm_opportunities.customer_pool, ''), (SELECT crm_source_lead.customer_pool FROM erp_crm_leads AS crm_source_lead WHERE crm_source_lead.id = erp_crm_opportunities.source_lead_id LIMIT 1))");
            $query->whereIn($effectivePool, app(CrmCustomerPoolService::class)->queryNames($data['customer_pool']));
        }
        if (!empty($data['stage'])) {
            $query->whereIn('stage', CrmNineStepCatalog::queryValues('opportunity', $data['stage'], $data['department_legacy_id'] ?? null));
        }
        if (!empty($data['expected_close_from'])) $query->whereDate('expected_close_date', '>=', $data['expected_close_from']);
        if (!empty($data['expected_close_to'])) $query->whereDate('expected_close_date', '<=', $data['expected_close_to']);
        if (!empty($data['keyword'])) {
            $keyword = '%'.trim($data['keyword']).'%';
            $query->where(fn ($q) => $q->where('opportunity_no', 'like', $keyword)->orWhere('name', 'like', $keyword)->orWhere('customer_name', 'like', $keyword));
        }
        $collaborating = clone $query;
        $this->opportunities->applyCollaborating($collaborating, $actor);
        $delegated = clone $query;
        $this->opportunities->applyDelegated($delegated, $actor);
        $tabs = ['all' => (clone $query)->count(), 'mine' => (clone $query)->where('owner_legacy_id', $actor->legacy_id)->where('status', 'open')->count(),
            'delegated' => $delegated->where('status', 'open')->count(), 'collaborating' => $collaborating->where('status', 'open')->count(),
            'won' => (clone $query)->where('status', 'won')->count(), 'lost' => (clone $query)->where('status', 'lost')->count()];
        $tab = $data['tab'] ?? 'all';
        if ($tab === 'mine') $query->where('owner_legacy_id', $actor->legacy_id)->where('status', 'open');
        elseif ($tab === 'delegated') { $this->opportunities->applyDelegated($query, $actor); $query->where('status', 'open'); }
        elseif ($tab === 'collaborating') { $this->opportunities->applyCollaborating($query, $actor); $query->where('status', 'open'); }
        elseif (in_array($tab, ['won', 'lost'], true)) $query->where('status', $tab);
        $open = (clone $query)->where('status', 'open');
        $stageCounts = (clone $open)->selectRaw('stage, department_legacy_id, COUNT(*) AS total')->groupBy('stage', 'department_legacy_id')->get()
            ->groupBy(fn ($row) => CrmNineStepCatalog::normalizeStage('opportunity', $row->stage, $row->department_legacy_id))->map(fn ($rows) => (int) $rows->sum('total'));
        // 预计金额按币种汇总；未填金额独立计数，不伪装成零或成交事实。
        $amounts = (clone $open)->whereNotNull('expected_amount')->selectRaw('currency, SUM(expected_amount) AS amount')->groupBy('currency')->pluck('amount', 'currency');
        $summary = ['open_count' => (clone $open)->count(), 'unknown_amount_count' => (clone $open)->whereNull('expected_amount')->count(),
            'expected_amounts' => $amounts, 'stage_counts' => array_replace(array_fill_keys(array_column(CrmNineStepCatalog::stages('opportunity'), 'value'), 0), $stageCounts->map(fn ($value) => (int) $value)->all())];
        $query->orderByDesc('id');
        CrmListViewQueryService::apply($query, $data);
        $page = $query->paginate((int) ($data['per_page'] ?? 10), total: $tabs[$tab]);
        $page->setCollection($this->opportunities->presentMany($page->getCollection(), $actor));
        return response()->json($page->toArray() + ['tabs' => $tabs] + $summary);
    }

    public function show(Request $request, int $id)
    {
        $actor = $this->user($request, 'view');
        return response()->json(['data' => $this->opportunities->present($this->opportunities->visible($id, $actor), $actor)]);
    }

    public function suggestName(Request $request)
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        $access = app(CrmCustomerAccessService::class);
        abort_unless($access->can($actor, 'crm.opportunity.create') || $access->can($actor, 'crm.opportunity.edit'),
            403, '没有创建或编辑商机的权限。');
        $data = $request->validate([
            'customer_id' => 'nullable|integer|min:1', 'source_lead_id' => 'nullable|integer|min:1',
            'opportunity_id' => 'nullable|integer|min:1', 'business_line' => 'nullable|string|max:120',
            'trade_type' => 'nullable|string|max:80', 'demand_summary' => 'nullable|string|max:5000',
        ]);
        return response()->json(['data' => $this->opportunities->suggestName($data, $actor)]);
    }

    public function store(Request $request)
    {
        $actor = $this->user($request, 'create');
        return response()->json(['message' => '商机已保存', 'data' => $this->opportunities->present($this->opportunities->save(null, $this->opportunityData($request, false), $actor), $actor)], 201);
    }

    public function update(Request $request, int $id)
    {
        $actor = $this->user($request, 'edit');
        return response()->json(['message' => '商机已保存', 'data' => $this->opportunities->present($this->opportunities->save($id, $this->opportunityData($request, true), $actor), $actor)]);
    }

    public function stage(Request $request, int $id)
    {
        $actor = $this->user($request, 'stage');
        // 仅推进商机允许同时编辑金额、关联文件；不扩展跟进、线索与客户共用的进度字段。
        $data = $request->validate([
            'direction' => 'nullable|in:forward,backward', 'reason' => 'nullable|string|max:2000',
            'expected_amount' => self::EXPECTED_AMOUNT_RULE, 'file_id' => 'nullable|integer|min:1',
        ] + CrmProgressApplicationService::rules());
        return response()->json(['message' => '商机阶段已调整', 'data' => $this->opportunities->present($this->opportunities->stage($id, $data, $actor), $actor)]);
    }

    public function progress(Request $request, int $id)
    {
        $actor=$this->user($request,'stage');
        $row=app(CrmProgressApplicationService::class)->update('opportunity',$id,$request->validate(CrmProgressApplicationService::rules()),$actor);
        return response()->json(['message'=>'商机进度已更新','data'=>$this->opportunities->present($row,$actor)]);
    }

    public function lose(Request $request, int $id)
    {
        $actor = $this->user($request, 'lose');
        $data = $request->validate(['version' => 'required|integer|min:1', 'lost_reason' => 'required|string|max:160',
            'lost_destination' => 'nullable|string|max:255', 'lost_note' => 'required|string|max:5000']);
        return response()->json(['message' => '商机已标记丢单', 'data' => $this->opportunities->present($this->opportunities->lose($id, $data, $actor), $actor)]);
    }

    public function files(Request $request, int $id)
    {
        $actor = $this->user($request, 'view');
        $opportunity = $this->opportunities->visible($id, $actor);
        $data = $request->validate(['keyword' => 'nullable|string|max:160', 'category' => ['nullable', Rule::in(array_keys(CrmOpportunityApplicationService::FILE_CATEGORIES))],
            'status' => ['nullable', Rule::in(array_keys(CrmOpportunityApplicationService::FILE_STATUSES))]] + $this->pageRules() + $this->idsRules());
        $query = CrmOpportunityFile::query()->available()->with('attachment')->where('opportunity_id', $id);
        if (!empty($data['keyword'])) $query->whereHas('attachment', fn ($q) => $q->where('name', 'like', '%'.trim($data['keyword']).'%'));
        if (!empty($data['ids'])) $query->whereIn('id', $data['ids']);
        foreach (['category', 'status'] as $field) if (!empty($data[$field])) $query->where($field, $data[$field]);
        $page = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 10));
        $refs = $this->opportunities->drawingRequestRefs($opportunity, $page->getCollection()->pluck('attachment_id')->all());
        return response()->json($page->through(fn ($file) => $this->opportunities->presentFile($file, $refs)));
    }

    public function storeFile(Request $request, int $id)
    {
        $actor = $this->user($request, 'file');
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'attachment_id' => 'required_without:attachment_ids|prohibits:attachment_ids|integer|min:1',
            'attachment_ids' => 'required_without:attachment_id|array|min:1|max:10',
            'attachment_ids.*' => 'required|integer|min:1|distinct',
        ] + $this->fileRules(), ['attachment_id.prohibits' => '请仅使用单份或批量附件中的一种方式。']);
        ['opportunity' => $opportunity, 'files' => $files] = $this->opportunities->saveFiles($id, $data, $actor);
        $refs = $this->opportunities->drawingRequestRefs($opportunity, array_column($files, 'attachment_id'));
        $items = array_map(fn ($file) => $this->opportunities->presentFile($file, $refs), $files);
        return response()->json([
            'message' => count($items) > 1 ? '已保存 '.count($items).' 份需求资料' : '文件版本已保存',
            'data' => $items[0], 'items' => $items, 'opportunity_version' => $opportunity->version,
        ], 201);
    }

    public function confirmFile(Request $request, int $id, int $fileId)
    {
        $actor = $this->user($request, 'file');
        $data = $request->validate(['version' => 'required|integer|min:1', 'reason' => 'required|string|max:5000']);
        $file = $this->opportunities->confirmFile($id, $fileId, $data, $actor);
        return response()->json(['message' => '文件版本已确认', 'data' => $this->opportunities->presentFile($file), 'opportunity_version' => $this->opportunities->visible($id, $actor)->version]);
    }

    public function removeFile(Request $request, int $id, int $fileId)
    {
        $actor = $this->user($request, 'file');
        $opportunity = $this->opportunities->removeFile($id, $fileId, $request->validate(['version' => 'required|integer|min:1']), $actor);
        return response()->json(['message' => '业务附件已删除', 'opportunity_version' => $opportunity->version]);
    }

    public function logs(Request $request, int $id)
    {
        $actor = $this->user($request, 'view');
        $this->opportunities->visible($id, $actor);
        $data = $request->validate($this->pageRules());
        return response()->json(DB::table('erp_crm_opportunity_stage_logs')->where('opportunity_id', $id)->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 10),
            ['id', 'action', 'summary', 'from_stage', 'to_stage', 'from_status', 'to_status', 'file_id', 'reason', 'operator_name', 'created_at']));
    }

    public function orderContext(Request $request, int $id, CrmOpportunityOrderService $orders)
    {
        $actor = $this->user($request, 'order');
        return response()->json(['data' => $orders->context($id, $actor)]);
    }

    public function orders(Request $request, int $id, CrmOpportunityOrderService $orders)
    {
        $actor = $this->user($request, 'view');
        return response()->json($orders->orders($id, $request->validate($this->pageRules()), $actor));
    }

    private function opportunityData(Request $request, bool $editing): array
    {
        // 老版转商机会复制整段需求，超长副本应在 160 字的入参校验前丢弃。
        $name = $request->input('name');
        if (is_string($name) && mb_strlen($name) > 32 && $name === $request->input('demand_summary')) {
            $request->merge(['name' => null]);
        }
        $rules = [
            'version' => ($editing ? 'required' : 'nullable').'|integer|min:1', 'reason' => ($editing ? 'required' : 'nullable').'|string|max:5000',
            'request_key' => ($editing ? 'nullable' : 'required').'|string|max:64', 'customer_id' => ($editing ? 'nullable' : 'required').'|integer|min:1',
            'source_lead_id' => 'nullable|integer|min:1', 'source_lead_version' => ($editing ? 'nullable' : 'nullable|required_with:source_lead_id').'|integer|min:1',
            'name' => 'nullable|string|max:160', 'regenerate_name' => 'nullable|boolean', 'name_previewed' => 'nullable|boolean',
            'contact_id' => 'nullable|integer|min:1', 'owner_legacy_id' => 'nullable|integer|min:1', 'business_line' => 'nullable|string|max:120',
            'expected_amount' => self::EXPECTED_AMOUNT_RULE, 'currency' => 'nullable|string|max:3',
            'expected_close_date' => 'nullable|date_format:Y-m-d', 'demand_summary' => 'nullable|string|max:5000',
            'customer_pool' => 'nullable|string|max:80', 'trade_type' => 'nullable|string|max:80',
            'next_contact_at' => 'nullable|date', 'next_plan' => 'nullable|string|max:5000', 'files' => 'nullable|array|max:30',
        ];
        foreach ($this->fileRules() as $field => $rule) $rules['files.*.'.$field] = $rule;
        return $request->validate($rules);
    }

    private function fileRules(): array
    {
        return ['attachment_id' => 'required|integer|min:1', 'category' => ['required', Rule::in(array_keys(CrmOpportunityApplicationService::FILE_CATEGORIES))],
            'status' => 'nullable|in:current,pending', 'note' => 'nullable|string|max:1000'];
    }

    private function pageRules(): array { return ['page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']; }
    private function idsRules(): array { return ['ids' => 'nullable|array|max:100', 'ids.*' => 'required|integer|min:1|distinct']; }

    private function user(Request $request, string $action): object
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        $this->opportunities->permission($actor, 'crm.opportunity.'.$action);
        return $actor;
    }
}
