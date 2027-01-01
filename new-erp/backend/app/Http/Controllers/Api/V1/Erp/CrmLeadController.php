<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\CrmLead;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Crm\CrmAssignmentAccessService;
use App\Services\Erp\Crm\CrmAttachmentApplicationService;
use App\Services\Erp\Crm\CrmBusinessLineOptions;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use App\Services\Erp\Crm\CrmContactPlanQueryService;
use App\Services\Erp\Crm\CrmDuplicateReviewApplicationService;
use App\Services\Erp\Crm\CrmFollowupApplicationService;
use App\Services\Erp\Crm\CrmLeadApplicationService;
use App\Services\Erp\Crm\CrmNineStepCatalog;
use App\Services\Erp\Crm\CrmProgressApplicationService;
use App\Services\Erp\Crm\CrmCustomerPoolService;
use App\Services\Erp\Crm\CrmSalesDelegationService;
use App\Services\Erp\Crm\CrmListViewQueryService;
use App\Services\Erp\Crm\CrmTeamApplicationService;
use App\Services\Erp\TradePlatformApplicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CrmLeadController extends Controller
{
    public function __construct(private readonly CrmLeadApplicationService $leads) {}

    public function metadata(Request $request, CrmAssignmentAccessService $assignments, CrmCustomerAccessService $access)
    {
        $actor = $this->user($request, 'crm.lead.view');
        $dept = $assignments->salesDepartment((int) $actor->legacy_id);
        $grant = $assignments->activeGrant($actor);
        $entryDepartmentIds = $assignments->expandDepartments(array_unique(array_filter(array_merge([$dept], $grant?->department_ids ?? [], $assignments->managedDepartments($actor)))));
        $poolDepartmentIds = $assignments->visiblePoolDepartments($actor, $dept, $access->dataScope($actor, 'crm.lead.view'));
        $ids = array_unique(array_merge($entryDepartmentIds, $poolDepartmentIds));
        $query = CrmLead::query();
        $this->leads->applyVisible($query, $actor);
        $metadata = CrmNineStepCatalog::metadataForDepartment('lead', $dept);
        // 历史字典只扫描一次授权范围。筛选兼容历史币种，新增表单只使用启用币种。
        $fields = DB::query()->selectRaw("'source_channel' AS field_name")
            ->unionAll(DB::query()->selectRaw("'lead_type'"))->unionAll(DB::query()->selectRaw("'trade_type'"))
            ->unionAll(DB::query()->selectRaw("'currency'"));
        $values = (clone $query)->toBase()->crossJoinSub($fields, 'fields')
            ->selectRaw("fields.field_name, CASE fields.field_name
                WHEN 'source_channel' THEN source_channel WHEN 'lead_type' THEN lead_type WHEN 'currency' THEN currency ELSE trade_type END AS field_value")
            ->groupBy('fields.field_name', 'field_value')->havingRaw('field_value IS NOT NULL')
            ->orderByRaw('MIN(erp_crm_leads.id)')->get()->groupBy('field_name');
        $channels = array_values(array_unique(array_merge($metadata['source_channels'], $grant?->channels ?? [], $values->get('source_channel', collect())->pluck('field_value')->all())));
        $dictionaries = [];
        foreach (['lead_type', 'trade_type'] as $field) $dictionaries[$field] = $values->get($field, collect())->take(100)->pluck('field_value')->all();
        // 空数组也占原先的 500 行样本名额，不能先跳过空数组再取样。
        foreach (['customer_tags', 'custom_tags'] as $field) {
            $tags = (clone $query)->when($field === 'custom_tags', fn ($q) => $q->where('created_by_legacy_id', $actor->legacy_id))
                ->whereNotNull($field)->limit(500)->toBase()->pluck($field);
            $dictionaries[$field] = $tags->map(fn ($raw) => json_decode($raw, true))->flatten()->unique()->values()->all();
        }
        $dictionaries['business_lines'] = CrmBusinessLineOptions::forVisibleRecords(leads: $query);
        $abilities = [];
        foreach (['create', 'edit', 'assign', 'transfer', 'recycle', 'claim', 'follow', 'pool', 'invalidate'] as $action) $abilities[$action] = $access->can($actor, 'crm.lead.'.$action);
        $super = app(AuthContextService::class)->isSuperAdmin($actor);
        foreach (['assign', 'transfer', 'recycle'] as $action) {
            $abilities[$action] = $abilities[$action] && ($super || ($grant && in_array($action, $grant->actions, true)));
        }
        $abilities['review'] = $access->can($actor, 'sales.customer.verify') && ($super || ($grant && in_array('verify', $grant->actions, true)));
        $isSales = $assignments->activeSales((int) $actor->legacy_id);
        $abilities['claim'] = $abilities['claim'] && ($super || ($isSales && $assignments->accepting((int) $actor->legacy_id))
            || ($grant && in_array('claim', $grant->actions, true)));
        return response()->json(['data' => [
            'can_self_delegate' => app(CrmSalesDelegationService::class)->canSelfDelegate($actor),
            ...$metadata, 'statuses' => CrmLeadApplicationService::STATUSES,
            'source_channels' => $channels, 'trade_types' => array_values(array_unique(array_merge($metadata['trade_types'], $dictionaries['trade_type']))),
            'currency_filters' => array_values(array_unique(array_merge($metadata['currencies'], $values->get('currency', collect())->pluck('field_value')->filter()->all()))),
            'lead_types' => array_values(array_unique(array_merge(['普通咨询'], $dictionaries['lead_type']))),
            'customer_tags' => $dictionaries['customer_tags'], 'custom_tags' => $dictionaries['custom_tags'],
            'dictionaries' => ['business_lines' => $dictionaries['business_lines']],
            'platforms' => DB::table('erp_sales_order_trade_platforms')->where('parent_legacy_id', 0)->where('enabled', true)->orderBy('sort')->orderBy('legacy_id')
                ->get(['legacy_id', 'name', 'legacy_payload'])
                ->filter(fn ($row) => TradePlatformApplicationService::paymentMode($row->legacy_payload) === 'online')
                ->map(fn ($row) => ['id' => (int) $row->legacy_id, 'name' => $row->name, 'payment_mode' => 'online'] + TradePlatformApplicationService::buyerIdentity($row->legacy_payload))->values(),
            'entry_methods' => ['self' => '销售自录', 'operations' => '运营代录'],
            'entry_department_ids' => $entryDepartmentIds,
            'departments' => DB::table('erp_departments')->whereIn('legacy_id', $ids)->whereNull('deleted_at')->where('status', 'normal')
                ->orderBy('sort')->orderBy('legacy_id')->get(['legacy_id as id', 'legacy_id', 'parent_legacy_id as parent_id', 'name', 'trade_type'])
                ->map(fn ($d) => (array) $d + ['effective_trade_type' => CrmNineStepCatalog::tradeType((int) $d->id)]),
            'current_user' => ['id' => (int) $actor->legacy_id, 'name' => ($actor->nickname ?? null) ?: $actor->username,
                'department_legacy_id' => $dept, 'department_name' => $access->departmentName($dept), 'is_sales' => $isSales],
            'abilities' => $abilities, 'automatic_recycle_enabled' => false,
        ]]);
    }

    public function index(Request $request)
    {
        $actor = $this->user($request, 'crm.lead.view');
        $data = $request->validate([
            'keyword' => 'nullable|string|max:160', 'tab' => 'nullable|in:all,mine,delegated,collaborating,pending_assignment,pending_acceptance,pending_review,public_pool,draft',
            'status' => ['nullable', Rule::in(array_keys(CrmLeadApplicationService::STATUSES))],
            'source_channel' => 'nullable|string|max:120', 'department_legacy_id' => 'nullable|integer|min:1', 'customer_id' => 'nullable|integer|min:1',
            'exclude_id' => 'nullable|integer|min:1',
            'recycle_reason' => 'nullable|string|max:500',
            'base_confirmed' => 'nullable|boolean', 'unconverted' => 'nullable|boolean', 'convertible' => 'nullable|boolean',
            'customer_pool' => 'nullable|string|max:80', 'entry_method' => 'nullable|in:self,operations',
            'customer_tag' => 'nullable|string|max:80', 'custom_tag' => 'nullable|string|max:80',
            'due' => 'nullable|in:today,overdue,pending', 'per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1',
        ] + CrmListViewQueryService::rules('leads'));
        $query = CrmLead::query()->with(['customer', 'attachments']);
        $this->leads->applyVisible($query, $actor);
        if (!empty($data['customer_pool'])) $query->whereIn('customer_pool', app(CrmCustomerPoolService::class)->queryNames($data['customer_pool']));
        $handlingOwners = array_merge([(int) $actor->legacy_id], app(CrmSalesDelegationService::class)->activeOwnerIds($actor));
        if (!empty($data['exclude_id'])) $query->where('id', '!=', $data['exclude_id']);
        if (!empty($data['base_confirmed'])) $query->whereNotNull('confirmed_at');
        if (!empty($data['unconverted'])) $query->whereNotExists(fn ($o) => $o->from('erp_crm_opportunities')->whereColumn('source_lead_id', 'erp_crm_leads.id'));
        if (!empty($data['convertible'])) app(\App\Services\Erp\Crm\CrmOpportunityApplicationService::class)->applyConvertible($query, $actor);
        foreach (['status', 'source_channel', 'department_legacy_id', 'customer_id', 'entry_method'] as $field) if (!empty($data[$field])) $query->where($field, $data[$field]);
        if (isset($data['customer_tag']) && $data['customer_tag'] !== '') $query->whereJsonContains('customer_tags', $data['customer_tag']);
        if (isset($data['custom_tag']) && $data['custom_tag'] !== '') $query->where('created_by_legacy_id', $actor->legacy_id)->whereJsonContains('custom_tags', $data['custom_tag']);
        if (!empty($data['recycle_reason'])) $query->where('recycle_reason', 'like', '%'.trim($data['recycle_reason']).'%');
        if (filled($data['keyword'] ?? null)) {
            $keyword = '%'.trim($data['keyword']).'%';
            $query->where(fn ($q) => $q->where('lead_no', 'like', $keyword)->orWhere('customer_name', 'like', $keyword)
                ->orWhere('mobile', 'like', $keyword)->orWhere('contact_value2', 'like', $keyword)
                ->orWhere('demand_summary', 'like', $keyword)->orWhere('content', 'like', $keyword));
        }
        if (!empty($data['due'])) {
            $query->where('status', 'active')->whereIn('owner_legacy_id', $handlingOwners);
            CrmContactPlanQueryService::applyDue($query, 'next_contact_at', $data['due']);
        }
        // 数量与列表共用已授权、已筛选的范围，只排除当前页签与分页，不能统计不可见线索。
        $statistics = $this->leads->listingStatistics($query, $actor, $handlingOwners);
        $tab = $data['tab'] ?? 'all';
        if ($tab === 'mine') $query->where('owner_legacy_id', $actor->legacy_id);
        elseif ($tab === 'delegated') $this->leads->applyDelegated($query, $actor);
        elseif ($tab === 'collaborating') $this->leads->applyCollaborating($query, $actor);
        elseif ($tab === 'pending_acceptance') $query->where('status', $tab)->whereIn('pending_user_legacy_id', $handlingOwners);
        elseif (in_array($tab, ['pending_assignment', 'pending_review', 'public_pool', 'draft'], true)) $query->where('status', $tab);
        $query->orderByDesc('id');
        CrmListViewQueryService::apply($query, $data);
        $page = $query->paginate((int) ($data['per_page'] ?? 10), total: $statistics['tabs'][$tab] ?? $statistics['tabs']['all']);
        $page->setCollection(collect($this->leads->presentMany($page->getCollection(), $actor)));
        return response()->json($page->toArray() + $statistics);
    }

    public function show(Request $request, int $id)
    {
        $actor = $this->user($request, 'crm.lead.view');
        $lead = $this->leads->visible($id, $actor);
        $data = $this->leads->present($lead, $actor);
        $data['review'] = app(CrmDuplicateReviewApplicationService::class)->forLead($lead, $actor);
        return response()->json(['data' => $data]);
    }

    public function store(Request $request)
    {
        $actor = $this->user($request, 'crm.lead.create');
        $lead = $this->leads->save(null, $this->leadData($request, false), $actor);
        return response()->json(['message' => $lead->status === 'draft' ? '草稿已保存' : '线索已保存', 'data' => $this->leads->present($lead, $actor)], 201);
    }

    public function update(Request $request, int $id)
    {
        $actor = $this->user($request, 'crm.lead.edit');
        $lead = $this->leads->save($id, $this->leadData($request, true), $actor);
        return response()->json(['message' => '线索已保存', 'data' => $this->leads->present($lead, $actor)]);
    }

    public function assignees(Request $request, int $id, CrmTeamApplicationService $team, CrmAssignmentAccessService $access)
    {
        $actor = $this->user($request, 'crm.lead.view');
        $lead = $this->leads->visible($id, $actor);
        $data = $request->validate(['action' => 'required|in:assign,transfer', 'department_legacy_id' => 'nullable|integer|min:1',
            'keyword' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1']);
        $access->assert($actor, $data['action'], $lead->department_legacy_id, $lead->source_channel);
        return response()->json($team->staffOptions($actor, $data['action'], (int) ($data['department_legacy_id'] ?? $lead->department_legacy_id), $lead->source_channel, $data));
    }

    public function logs(Request $request, int $id)
    {
        $actor = $this->user($request, 'crm.lead.view');
        $this->leads->visible($id, $actor);
        return response()->json(DB::table('erp_crm_lead_logs')->where('lead_id', $id)->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 10))), ['id', 'action', 'summary', 'reason', 'operator_name', 'created_at']));
    }

    public function assign(Request $request, int $id) { return $this->action($request, $id, 'assign'); }
    public function accept(Request $request, int $id) { return $this->action($request, $id, 'accept'); }
    public function returnLead(Request $request, int $id) { return $this->action($request, $id, 'return'); }
    public function transfer(Request $request, int $id) { return $this->action($request, $id, 'transfer'); }
    public function recycle(Request $request, int $id) { return $this->action($request, $id, 'recycle'); }
    public function claim(Request $request, int $id) { return $this->action($request, $id, 'claim'); }
    public function changePool(Request $request, int $id) { return $this->action($request, $id, 'pool'); }
    public function invalidate(Request $request, int $id) { return $this->action($request, $id, 'invalidate'); }
    public function progress(Request $request, int $id)
    {
        $actor=$this->user($request);
        $lead=app(CrmProgressApplicationService::class)->update('lead',$id,$request->validate(CrmProgressApplicationService::rules()),$actor);
        return response()->json(['message'=>'线索进度已更新','data'=>$this->leads->present($lead,$actor)]);
    }

    public function followups(Request $request, CrmFollowupApplicationService $followups)
    {
        $actor = $this->user($request);
        $data = $request->validate(['subject_type' => 'required|in:customer,lead,opportunity', 'subject_id' => 'required|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1']);
        return response()->json($followups->listing($data, $actor));
    }

    public function storeFollowup(Request $request, CrmFollowupApplicationService $followups)
    {
        $actor = $this->user($request);
        $followup = $followups->save(null, $this->followupData($request, false), $actor);
        return response()->json(['message' => '跟进已保存，下次联系计划已更新', 'data' => $followups->present($followup, $actor)], 201);
    }

    public function updateFollowup(Request $request, int $id, CrmFollowupApplicationService $followups)
    {
        $actor = $this->user($request, 'crm.followup.edit');
        $followup = $followups->save($id, $this->followupData($request, true), $actor);
        return response()->json(['message' => '跟进已修改并保留修改记录', 'data' => $followups->present($followup, $actor)]);
    }

    public function uploadAttachment(Request $request, CrmAttachmentApplicationService $files, CrmCustomerAccessService $access, CrmAssignmentAccessService $assignments)
    {
        $actor = $this->user($request);
        if ($request->input('scene') === 'lead_transfer') {
            // 转交岗只在当前可转交的线索内取得上传能力，最终绑定仍由转交事务校验版本、范围及附件归属。
            $this->leads->permission($actor, 'crm.lead.view');
            $this->leads->permission($actor, 'crm.lead.transfer');
            $context = $request->validate(['lead_id' => 'required|integer|min:1']);
            $lead = $this->leads->visible((int) $context['lead_id'], $actor);
            abort_unless($lead->status === 'active', 403, '当前线索状态不允许转交。');
            $assignments->assert($actor, 'transfer', $lead->department_legacy_id, $lead->source_channel);
        } else {
            abort_unless($access->can($actor, 'crm.lead.create') || $access->can($actor, 'crm.lead.follow') || $access->can($actor, 'crm.lead.edit') || $access->can($actor, 'crm.lead.assign')
                || $access->can($actor, 'crm.opportunity.file') || $access->can($actor, 'crm.opportunity.follow'), 403, '没有上传附件的权限。');
        }
        $data = $request->validate(['file' => 'required|file|max:20480|mimes:jpg,jpeg,png,gif,webp,bmp,pdf,dwg,dxf,step,stp,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip']);
        return response()->json(['message' => '附件已上传', 'data' => $files->present($files->upload($data['file'], $actor))], 201);
    }

    public function downloadAttachment(Request $request, int $id, CrmAttachmentApplicationService $files)
    {
        return $files->download($id, $this->user($request));
    }

    private function action(Request $request, int $id, string $action)
    {
        $actor = $this->user($request, 'crm.lead.'.$action);
        $data = $request->validate(['version' => 'required|integer|min:1', 'reason' => 'nullable|string|max:500', 'note' => 'nullable|string|max:500',
            'target_department_legacy_id' => 'nullable|integer|min:1',
            'to_user_legacy_id' => 'nullable|integer|min:1', 'customer_pool' => 'nullable|string|max:80',
            'transfer_customer' => 'nullable|boolean', 'customer_version' => 'nullable|integer|min:1', 'assignment_attachment_ids' => 'nullable|array|max:30',
            'assignment_attachment_ids.*' => 'required|integer|min:1|distinct']);
        return response()->json(['message' => '操作已完成', 'data' => $this->leads->present($this->leads->act($id, $action, $data, $actor), $actor)]);
    }

    private function leadData(Request $request, bool $editing): array
    {
        $rules = ['mode' => 'required|in:draft,submit,review', 'version' => ($editing ? 'required' : 'nullable').'|integer|min:1',
            'customer_id' => 'nullable|integer|min:1', 'customer_kind' => 'nullable|in:enterprise,individual', 'customer_name' => 'nullable|string|max:160',
            'customer_grade' => 'nullable|string|max:40', 'industry' => 'nullable|string|max:80', 'purchasing_power' => 'nullable|string|max:40',
            'customer_business_lines' => 'nullable|array|max:20', 'customer_business_lines.*' => 'required|string|max:80|distinct',
            'contact_id' => 'nullable|integer|min:1', 'contact_name' => 'nullable|string|max:80', 'contact_role' => 'nullable|string|max:80',
            'mobile' => 'nullable|string|max:80', 'contact_value2' => 'nullable|string|max:80', 'wechat' => 'nullable|string|max:80',
            'email' => 'nullable|email|max:160', 'credit_code' => 'nullable|string|max:40', 'region_id' => 'nullable|integer|min:1',
            'province' => 'nullable|string|max:80', 'city' => 'nullable|string|max:80', 'district' => 'nullable|string|max:80',
            'detail_address' => 'nullable|string|max:500', 'full_address' => 'nullable|string|max:500', 'trade_type' => 'nullable|string|max:80',
            'department_legacy_id' => 'nullable|integer|min:1', 'source_channel' => 'nullable|string|max:120', 'lead_type' => 'nullable|string|max:80',
            'is_new_inquiry' => 'nullable|boolean', 'customer_pool' => 'nullable|string|max:80',
            'expected_amount' => 'nullable|numeric|min:0|max:9999999999999999.99', 'currency' => 'nullable|string|max:10',
            'content' => 'nullable|string|max:100000', 'demand_summary' => 'nullable|string|max:5000',
            'platform_legacy_id' => 'nullable|integer|min:1', 'platform_buyer_id' => 'nullable|string|max:160',
            'next_contact_at' => 'nullable|date', 'next_plan' => 'nullable|string|max:5000',
            'duplicate_confirmed' => 'nullable|boolean', 'duplicate_reason' => 'nullable|string|max:500', 'review_note' => 'nullable|string|max:500',
            'new_demand_confirmed' => 'nullable|boolean',
            'attachment_ids' => 'nullable|array|max:30', 'attachment_ids.*' => 'required|integer|min:1|distinct'];
        foreach (['customer_tags', 'custom_tags'] as $field) { $rules[$field] = 'nullable|array|max:30'; $rules[$field.'.*'] = 'required|string|max:80|distinct'; }
        return $request->validate($rules);
    }

    private function followupData(Request $request, bool $editing): array
    {
        $withoutSchedule = in_array($request->input('schedule_mode') ?? $request->input('followup_schedule_mode'), ['nurture', 'completed', 'closed'], true);
        return $request->validate(['subject_type' => ($editing ? 'nullable' : 'required').'|in:customer,lead,opportunity', 'subject_id' => ($editing ? 'nullable' : 'required').'|integer|min:1',
            'version' => ($editing ? 'required' : 'nullable').'|integer|min:1', 'reason' => ($editing ? 'required' : 'nullable').'|string|max:500',
            'contact_id' => 'nullable|integer|min:1', 'contact_name' => 'required|string|max:100', 'method' => $editing ? 'required|string|max:80' : ['required', Rule::in(CrmNineStepCatalog::actions())],
            'contacted_at' => 'required|date|before_or_equal:now', 'content' => 'required|string|max:100000', 'result' => 'required|string|max:120',
            'next_contact_at' => [Rule::excludeIf($withoutSchedule), 'nullable', 'date', 'after:contacted_at'], 'next_plan' => [Rule::excludeIf($withoutSchedule), 'nullable', 'string', 'max:5000'],
            'followup_schedule_mode' => 'nullable|in:scheduled,nurture,completed,closed', 'schedule_mode' => 'nullable|in:scheduled,nurture,completed,closed',
            ...array_diff_key(CrmProgressApplicationService::rules(), array_flip(['version','reason'])),
            'attachment_ids' => 'nullable|array|max:30', 'attachment_ids.*' => 'required|integer|min:1|distinct']);
    }

    private function user(Request $request, ?string $permission = null): object
    {
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录');
        if ($permission) $this->leads->permission($actor, $permission);
        return $actor;
    }
}
