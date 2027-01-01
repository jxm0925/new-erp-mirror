<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\BusinessLine;
use App\Models\Erp\CrmAttachment;
use App\Models\Erp\CrmDrawingRequest;
use App\Models\Erp\CrmLead;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\CrmOpportunityFile;
use App\Models\Erp\CrmOpportunityOrder;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesCustomerContact;
use App\Services\Erp\SalesOrderVisibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** 商机独立保存需求与归属；客户可见不等于可修改该客户的全部商机。 */
final class CrmOpportunityApplicationService
{
    private ?OpportunityOrderEligibilityService $orderEligibilityService = null;
    private const CONTACT_COLUMNS = ['id', 'contact_name', 'mobile', 'phone', 'email', 'wechat', 'position', 'status'];
    public const STAGES = CrmNineStepCatalog::OPPORTUNITY;
    public const STATUSES = ['open' => '进行中', 'won' => '已成交', 'lost' => '已丢单'];
    public const FILE_CATEGORIES = ['requirement' => '需求', 'solution' => '方案', 'quotation' => '报价', 'contract' => '合同'];
    public const FILE_STATUSES = ['current' => '当前版', 'pending' => '待客户确认', 'history' => '历史版'];
    public const EDITABLE = ['name', 'contact_id', 'business_line', 'owner_legacy_id', 'expected_amount', 'currency', 'expected_close_date', 'demand_summary', 'next_contact_at', 'next_plan', 'customer_pool', 'trade_type'];

    public function __construct(
        private readonly CrmCustomerAccessService $customers,
        private readonly CrmAssignmentAccessService $assignments,
        private readonly CrmSalesStaffService $staff,
        private readonly CrmLeadApplicationService $leads,
    ) {}

    public function permission(object $actor, string $code): void
    {
        $this->orderEligibility()->permission($actor, $code);
    }

    public function applyManageable(Builder $query, object $actor): void
    {
        $this->orderEligibility()->applyManageable($query, $actor);
    }

    public function applyVisible(Builder $query, object $actor): void
    {
        $this->orderEligibility()->applyVisible($query, $actor);
    }

    public function applyCollaborating(Builder $query, object $actor): void
    {
        $this->orderEligibility()->applyCollaborating($query, $actor);
    }

    public function applyDelegated(Builder $query, object $actor): void
    {
        $this->orderEligibility()->applyDelegated($query, $actor);
    }

    public function delegated(CrmOpportunity $opportunity, object $actor, bool $lock = false): bool
    {
        return $this->orderEligibility()->delegated($opportunity, $actor, $lock);
    }

    public function visible(int $id, object $actor, bool $lock = false): CrmOpportunity
    {
        return $this->orderEligibility()->visible($id, $actor, $lock);
    }

    public function canManage(CrmOpportunity $opportunity, object $actor): bool
    {
        return $this->orderEligibility()->canManage($opportunity, $actor);
    }

    public function hasOrderDelegation(CrmOpportunity $opportunity, object $actor, bool $lockCollaboration = false): bool
    {
        return $this->orderEligibility()->hasOrderDelegation($opportunity, $actor, $lockCollaboration);
    }

    /** 来源商机只授权使用本商机的客户，不能变成全客户选择权限。 */
    public function orderCustomerContext(int $opportunityId, int $customerId, object $actor, bool $lock = false): SalesCustomer
    {
        return $this->orderEligibility()->orderCustomerContext($opportunityId, $customerId, $actor, $lock);
    }

    public function preloadCollaborations(iterable $opportunities, object $actor): void
    {
        $this->orderEligibility()->preloadCollaborations($opportunities, $actor);
    }

    public function abilities(CrmOpportunity $opportunity, object $actor, bool $lockCollaboration = false): array
    {
        $abilities = $this->orderEligibility()->abilities($opportunity, $actor, $lockCollaboration);
        // 协作授权可以只允许推进阶段，不能据此改金额或引用附件。
        $abilities['stage_amount'] = $abilities['stage'] && $abilities['edit'] && $this->customers->can($actor, 'sales_order.amount.view');
        $abilities['stage_file'] = $abilities['stage'] && $abilities['view'] && $abilities['file'];
        return $abilities;
    }

    public function applyConvertible(Builder $query, object $actor): void
    {
        $query->where('erp_crm_leads.status', 'active')->whereNotNull('erp_crm_leads.customer_id')
            ->whereNotExists(fn ($q) => $q->from('erp_crm_opportunities as converted')->whereColumn('converted.source_lead_id', 'erp_crm_leads.id'));
        if (!$this->customers->can($actor, 'crm.opportunity.create') || !$this->customers->can($actor, 'crm.lead.view')) { $query->whereRaw('1 = 0'); return; }
        $query->where(fn ($allowed) => $allowed->where(fn ($managed) => $this->applyManagementRange($managed, $actor, 'erp_crm_leads', 'crm.opportunity.create'))
            ->orWhere(fn ($delegated) => $this->leads->applyDelegated($delegated, $actor)));
    }

    public function canConvert(CrmLead $lead, object $actor, ?bool $hasOpportunity = null): bool
    {
        return $this->customers->can($actor, 'crm.opportunity.create') && $this->customers->can($actor, 'crm.lead.view')
            && $lead->status === 'active'
            && $lead->customer_id && ($this->managesOwner((int) $lead->owner_legacy_id, (int) $lead->department_legacy_id, $actor, 'crm.opportunity.create') || $this->leads->delegated($lead, $actor))
            && !($hasOpportunity ?? CrmOpportunity::query()->where('source_lead_id', $lead->id)->exists());
    }

    public function owners(array $filters, object $actor)
    {
        abort_unless($this->customers->can($actor, 'crm.opportunity.create') || $this->customers->can($actor, 'crm.opportunity.edit'), 403, '没有维护商机负责人的权限。');
        $ids = null;
        if (!$this->all($actor, 'crm.opportunity.create') && !$this->all($actor, 'crm.opportunity.edit')) {
            $departmentUsers = array_unique(array_merge($this->departmentUsers($actor, 'crm.opportunity.create'), $this->departmentUsers($actor, 'crm.opportunity.edit')));
            $managed = $departmentUsers ? $this->managedDepartments($actor) : [];
            $ids = array_unique(array_merge([(int) $actor->legacy_id], $departmentUsers,
                $managed ? DB::table('erp_business_staff')->where('staff_type', 'sales')->whereIn('department_legacy_id', $managed)->pluck('user_legacy_id')->all() : []));
        }
        if (!empty($filters['ids'])) $ids = $ids === null ? $filters['ids'] : array_values(array_intersect($ids, $filters['ids']));
        return $this->staff->options(trim((string) ($filters['keyword'] ?? '')), (int) ($filters['per_page'] ?? 10), $ids);
    }

    public function suggestName(array $data, object $actor): array
    {
        if (empty($data['opportunity_id']) && empty($data['source_lead_id']) && trim((string) ($data['demand_summary'] ?? '')) === '') {
            abort(422, '请先填写采购需求，再提炼商机名称。');
        }
        $opportunity = null;
        if (!empty($data['opportunity_id'])) {
            $this->permission($actor, 'crm.opportunity.view');
            $opportunity = $this->visible((int) $data['opportunity_id'], $actor);
        }
        return $this->nameSuggestion($data, $actor, $opportunity, true);
    }

    /** 预览显式选择的对象必须可见。转化、代班或编辑并不自动授予整个客户或来源线索的读权。 */
    private function nameSuggestion(array $data, object $actor, ?CrmOpportunity $opportunity, bool $preview = false, ?string $customerKind = null): array
    {
        $context = array_intersect_key($data, array_flip(['demand_summary', 'business_line', 'trade_type']));
        // 代班编辑可能没有客户详情读权，保存时只带入已核实的类型，不能为提炼绕过可见范围。
        if ($customerKind) $context['customer_kind'] = $customerKind;
        if ($opportunity) {
            $this->permission($actor, 'crm.opportunity.view');
            $context += $opportunity->only(['demand_summary', 'business_line', 'trade_type', 'customer_name', 'contact_name']);
            $context['opportunity_id'] = $opportunity->id;
        }
        $leadId = (int) ($data['source_lead_id'] ?? $opportunity?->source_lead_id);
        $lead = null;
        if ($leadId) {
            if ($this->customers->can($actor, 'crm.lead.view')) {
                $query = CrmLead::query();
                $this->leads->applyVisible($query, $actor);
                $lead = $query->find($leadId, ['id', 'customer_id']);
            }
            abort_if($preview && !empty($data['source_lead_id']) && !$lead, 404, '来源线索不可用。');
            abort_if($opportunity && $leadId !== (int) $opportunity->source_lead_id, 422, '来源线索与商机不匹配。');
            if ($lead) $context['source_lead_id'] = $leadId;
        }
        $customerId = (int) ($data['customer_id'] ?? $opportunity?->customer_id ?? $lead?->customer_id);
        if ($customerId) {
            $visible = false;
            if ($this->customers->can($actor, 'sales.customer')) {
                $query = SalesCustomer::query()->whereKey($customerId);
                $this->customers->applyVisible($query, $actor);
                $visible = $query->exists();
            }
            abort_if($preview && !empty($data['customer_id']) && !$visible, 404, '客户不可用。');
            abort_if(($opportunity && $customerId !== (int) $opportunity->customer_id)
                || ($lead && $customerId !== (int) $lead->customer_id), 422, '客户与来源不匹配。');
            if ($visible) $context['customer_id'] = $customerId;
        }
        // 即使将来由另一个业务事务调用，也只能在持锁时使用本地规则。
        return app(CrmOpportunityNamingService::class)->suggestForPayload($context, DB::transactionLevel() === 0, $actor);
    }

    private function resolveName(array $data, object $actor, ?CrmOpportunity $current, SalesCustomer $customer): array
    {
        if (!$current && empty($data['source_lead_id']) && trim((string) ($data['demand_summary'] ?? '')) === '') {
            abort(422, '请填写采购需求，以便自动提炼商机名称。');
        }
        $regenerate = !empty($data['regenerate_name']);
        $changed = array_key_exists('demand_summary', $data)
            && trim((string) $data['demand_summary']) !== trim((string) $current?->demand_summary);
        $name = trim((string) ($data['name'] ?? ''));
        unset($data['name']);
        // 未改需求的普通编辑连历史名称也不重写。显式预览成功后直接使用该次结果，避免二次扣费。
        if ($current && !$changed && !$regenerate && empty($data['name_previewed'])) return $data;
        $previewed = !$regenerate && (!$current || !empty($data['name_previewed']) || $name !== $current->name)
            && app(CrmOpportunityNamingService::class)->isValidName($name, $customer->customer_kind, [
                $customer->contact_name, $current?->contact_name,
                $customer->customer_kind === 'enterprise' ? null : $customer->customer_name,
            ]);
        $data['name'] = $previewed ? $name : $this->nameSuggestion($data, $actor, $current, customerKind: $customer->customer_kind)['name'];
        if (trim($data['name']) === '') $data['name'] = '通用 咨询';
        return $data;
    }

    private function assertEditable(CrmOpportunity $opportunity, array $data, object $actor, bool $lock): void
    {
        $this->version($opportunity, $data);
        abort_unless($this->abilities($opportunity, $actor, $lock)['edit'], 403, '当前商机状态或归属不允许修改。');
        abort_if(trim((string) ($data['reason'] ?? '')) === '', 422, '修改商机必须填写原因。');
        abort_if(isset($data['customer_id']) && (int) $data['customer_id'] !== (int) $opportunity->customer_id, 422, '商机不能更换客户。');
        abort_if(array_key_exists('source_lead_id', $data) && (int) $data['source_lead_id'] !== (int) $opportunity->source_lead_id, 422, '商机不能更换来源线索。');
    }

    public function save(?int $id, array $data, object $actor): CrmOpportunity
    {
        $this->permission($actor, $id ? 'crm.opportunity.edit' : 'crm.opportunity.create');
        if (!$id && empty($data['source_lead_id'])) {
            abort_unless($this->customers->can($actor, 'sales.customer'), 403, '直接新建商机需要客户查看权限。');
        }
        // 先只读预检，防止未授权的 ID 进入提炼上下文。外部调用只做一次，锁内再复核版本和权限。
        $lead = null;
        $current = $id ? $this->visible($id, $actor) : null;
        if ($current) {
            $this->assertEditable($current, $data, $actor, false);
        } else {
            $existing = CrmOpportunity::query()->where('request_key', $data['request_key'])->first();
            if ($existing) return $this->creationReplay($existing, $data, $actor);
            if (!empty($data['source_lead_id'])) {
                $this->leads->permission($actor, 'crm.lead.view');
                $lead = $this->leads->visible((int) $data['source_lead_id'], $actor);
                $converted = CrmOpportunity::query()->where('source_lead_id', $lead->id)->value('id');
                if ($converted) return $this->visible((int) $converted, $actor);
                $this->leads->version($lead, ['version' => $data['source_lead_version'] ?? 0]);
                abort_unless($this->canConvert($lead, $actor, false), 403, '无权将该线索转为商机。');
                abort_unless((int) $lead->customer_id === (int) $data['customer_id'], 422, '来源线索不属于当前客户。');
            }
        }
        $customer = SalesCustomer::query()->findOrFail($current?->customer_id ?? $data['customer_id']);
        if (!$current && empty($data['source_lead_id'])) {
            abort_unless($this->customers->directOpportunityRelation($customer, $actor, $this->customers->relation($customer, $actor)),
                403, '无权为该客户新建商机。');
        }
        abort_if(in_array($customer->status, ['disabled', 'blacklisted'], true), 422, '该客户已停用或列入黑名单。');
        // 无效币种先于外部命名调用拦截。事务内按锁定后的来源和商机原值再次核验。
        if (blank($data['currency'] ?? null)) unset($data['currency']);
        $this->opportunityCurrency($data['currency'] ?? $lead?->currency, $current?->currency);
        $data = $this->resolveName($data, $actor, $current, $customer);
        try {
            return DB::transaction(function () use ($id, $data, $actor) {
                $lead = null;
                if (!$id) {
                    // 同一表单重试与同一来源线索各有唯一约束，不重复形成需求事实。
                    $existing = CrmOpportunity::query()->where('request_key', $data['request_key'])->first();
                    if ($existing) return $this->creationReplay($existing, $data, $actor);
                    if (!empty($data['source_lead_id'])) {
                        $this->leads->permission($actor, 'crm.lead.view');
                        $lead = $this->leads->visible((int) $data['source_lead_id'], $actor, true);
                        $converted = CrmOpportunity::query()->where('source_lead_id', $lead->id)->first();
                        if ($converted) return $this->visible((int) $converted->id, $actor);
                        $this->leads->version($lead, ['version' => $data['source_lead_version'] ?? 0]);
                        abort_unless($this->canConvert($lead, $actor), 403, '线索须已接收或领用，且由负责人或其管理人员转商机。');
                        abort_unless((int) $lead->customer_id === (int) $data['customer_id'], 422, '来源线索不属于当前客户。');
                    }
                }
                $opportunity = $id ? $this->visible($id, $actor, true) : new CrmOpportunity;
                if ($id) $this->assertEditable($opportunity, $data, $actor, true);
                $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($id ? $opportunity->customer_id : $data['customer_id']);
                abort_if(in_array($customer->status, ['disabled', 'blacklisted'], true), 422, '该客户已停用或列入黑名单。');
                $customerRelation = $this->customers->relation($customer, $actor);
                if (!$id && !$lead) {
                    $customerRelation = $this->customers->directOpportunityRelation($customer, $actor, $customerRelation);
                    abort_unless($customerRelation, 403, '无权为该客户新建商机。');
                }
                $delegatedOwner = $id && $this->delegated($opportunity, $actor, true) ? (int) $opportunity->owner_legacy_id : null;
                if (!$id && !$lead && $customer->owner_legacy_id) {
                    $delegates = app(CrmSalesDelegationService::class)->delegatesFor($actor, (int) $customer->owner_legacy_id, true);
                    abort_if($customerRelation === 'delegate' && !$delegates, 403, '销售代班已到期或结束，请刷新后重试。');
                    if ($delegates) $delegatedOwner = (int) $customer->owner_legacy_id;
                }
                $before = $id ? $this->snapshot($opportunity) : null;
                if (!$id) {
                    $defaults = $lead ? ['contact_id' => $lead->contact_id,
                        'expected_amount' => $lead->expected_amount, 'currency' => $lead->currency, 'demand_summary' => $lead->demand_summary,
                        'first_contact_at' => $lead->first_contact_at, 'last_contact_at' => $lead->last_contact_at,
                        'latest_followup_summary' => $lead->latest_followup_summary,
                        'next_contact_at' => $lead->next_contact_at, 'next_plan' => $lead->next_plan] : [];
                    $opportunity->fill($defaults);
                    $opportunity->fill(['opportunity_no' => 'OP'.now()->format('Ymd').strtoupper(Str::random(10)), 'request_key' => $data['request_key'],
                        'customer_id' => $customer->id, 'customer_name' => $customer->customer_name, 'source_lead_id' => $lead?->id,
                        'source_lead_no' => $lead?->lead_no, 'source_snapshot' => $lead?->attributesToArray(), 'trade_type' => $lead?->trade_type, 'status' => 'open',
                        'stage_entered_at' => now(), 'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $this->actorName($actor), 'version' => 1]);
                }
                $opportunity->fill(array_intersect_key($data, array_flip(self::EDITABLE)));
                $delegatedConversion = $lead && $this->leads->delegated($lead, $actor, true);
                if ($delegatedConversion) {
                    $delegatedOwner = (int) $lead->owner_legacy_id;
                    abort_unless((int) $opportunity->contact_id === (int) $lead->contact_id, 422, '代班只能使用该线索已关联的联系人。');
                }
                if ($delegatedOwner) {
                    abort_unless(!array_key_exists('owner_legacy_id', $data) || (int) $data['owner_legacy_id'] === $delegatedOwner, 422, '代班商机须保留原负责销售，不能更换负责人。');
                    if ($id && $customerRelation === null && $opportunity->contact_id) {
                        abort_unless((int) $opportunity->contact_id === (int) $opportunity->getOriginal('contact_id'), 422, '只能使用该商机已关联的联系人。');
                    }
                }
                $this->setOwner($opportunity, $delegatedOwner ?? (int) ($data['owner_legacy_id'] ?? $opportunity->owner_legacy_id ?? $lead?->owner_legacy_id ?? $actor->legacy_id), $actor, $delegatedOwner);
                $department = $opportunity->department_legacy_id;
                $pools = app(CrmCustomerPoolService::class);
                if (! $id) {
                    if (!array_key_exists('customer_pool', $data)) {
                        $opportunity->customer_pool = $pools->defaultFor('opportunity', $department);
                    }
                    // 转商机可能换负责人。仅在调用方未指定业务线，且原单一业务线仍适用时自动带入。
                    if ($lead && !array_key_exists('business_line', $data)) {
                        $lines = CrmBusinessLineOptions::normalize($lead->customer_business_lines ?? []);
                        if (count($lines) === 1) {
                            $opportunity->business_line = BusinessLine::query()->enabledForDepartment($department)->where('name', $lines[0])->value('name');
                        }
                    }
                    // 归属确定后才选阶段，来源线索及B端负责人不能被C端默认值覆盖。
                    $stage = app(CrmStageTemplateService::class)->initialStage('opportunity', $opportunity->department_legacy_id);
                    $opportunity->stage = $stage['key'];
                    $opportunity->win_probability = $stage['probability'];
                }
                $opportunity->customer_pool = $pools->assertSelectable($opportunity->customer_pool, 'opportunity', $opportunity->getOriginal('customer_pool'), $department);
                $opportunity->business_line = CrmBusinessLineOptions::assertSelectable($opportunity->business_line, $department, $opportunity->getOriginal('business_line'));
                if (!$opportunity->trade_type || ($id && $opportunity->isDirty('department_legacy_id') && !array_key_exists('trade_type', $data))) $opportunity->trade_type = CrmNineStepCatalog::tradeType($opportunity->department_legacy_id);
                $this->validateContactAndPlan($opportunity);
                if ($id) $opportunity->version++;
                $opportunity->save();
                if (!empty($data['files'])) {
                    abort_unless($this->customers->can($actor, 'crm.opportunity.file'), 403, '没有维护商机文件的权限。');
                    $this->addFiles($opportunity, $data['files'], $actor);
                }
                $this->log($opportunity, $id ? 'edit' : 'create', $id ? '修改商机资料' : ($lead ? '线索转商机' : '新建商机'), $before, $this->snapshot($opportunity), $data['reason'] ?? null, $actor);
                if ($lead) {
                    \App\Models\Erp\CrmDrawingRequest::query()->where('lead_id', $lead->id)->whereNull('opportunity_id')->where('status', '!=', 'deleted')
                        ->update(['opportunity_id' => $opportunity->id, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
                    // 后续待办由商机接续，原线索的计划和沟通历史仍完整保留。
                    $leadBefore = $this->leads->snapshot($lead);
                    $lead->confirmed_at ??= now();
                    $lead->status = 'converted';
                    $lead->version++;
                    $lead->save();
                    $this->leads->log($lead, 'convert', '转为商机 '.$opportunity->opportunity_no, $leadBefore,
                        $this->leads->snapshot($lead) + ['opportunity_id' => $opportunity->id, 'opportunity_no' => $opportunity->opportunity_no], '保留原线索来源与跟进记录', $actor);
                }
                app(CrmFollowupApplicationService::class)->refreshContactFacts((int) $customer->id, null, false);
                return $opportunity->fresh();
            }, 3);
        } catch (QueryException $error) {
            if ($id || ($error->errorInfo[1] ?? null) !== 1062) throw $error;
            $existing = CrmOpportunity::query()->where('request_key', $data['request_key'])->first();
            if ($existing) return $this->creationReplay($existing, $data, $actor);
            $converted = !empty($data['source_lead_id']) ? CrmOpportunity::query()->where('source_lead_id', $data['source_lead_id'])->first() : null;
            if ($converted) return $this->visible((int) $converted->id, $actor);
            throw $error;
        }
    }

    public function stage(int $id, array $data, object $actor): CrmOpportunity
    {
        if (!isset($data['stage']) && !isset($data['nine_step_stage']) && isset($data['direction'])) {
            $current = $this->visible($id, $actor);
            $keys = array_column(array_values(array_filter(app(CrmStageTemplateService::class)->resolveForDepartment($current->department_legacy_id)['stages'], fn ($stage) => $stage['scope'] === 'opportunity')), 'key');
            $index = array_search(CrmNineStepCatalog::normalizeStage('opportunity', $current->stage, $current->department_legacy_id), $keys, true);
            $next = $index === false ? ($data['direction'] === 'forward' ? 0 : count($keys) - 1) : $index + ($data['direction'] === 'forward' ? 1 : -1);
            abort_unless(isset($keys[$next]), 422, '已到当前阶段范围边界。');
            $data['stage'] = $keys[$next];
        }
        return app(CrmProgressApplicationService::class)->update('opportunity', $id, $data, $actor);
    }

    /** 按商机、文件版本、原件的顺序与移除操作互斥。选择器只提交商机文件版本 ID，不能回退到同号的私有草稿附件。 */
    public function stageFileLabelLocked(CrmOpportunity $opportunity, int $fileId): string
    {
        $file = $opportunity->files()->lockForUpdate()->find($fileId);
        abort_unless($file, 422, '关联附件不存在或不属于当前商机。');
        $attachment = $file->attachment()->where('subject_type', 'opportunity_file')->where('subject_id', $file->id)
            ->where('is_active', true)->whereNull('removed_at')->lockForUpdate()->first();
        abort_unless($attachment, 422, '关联附件已移除或归属无效，请重新选择。');
        abort_unless(Storage::disk($attachment->storage_disk)->fileExists($attachment->storage_path), 422, '关联附件原件不存在，请重新选择。');

        return $attachment->name.' · '.(self::FILE_CATEGORIES[$file->category] ?? $file->category).' V'.$file->version_no;
    }

    public function lose(int $id, array $data, object $actor): CrmOpportunity
    {
        $this->permission($actor, 'crm.opportunity.lose');
        return DB::transaction(function () use ($id, $data, $actor) {
            $opportunity = $this->visible($id, $actor, true);
            $this->version($opportunity, $data);
            abort_unless($this->abilities($opportunity, $actor, true)['lose'], 403, '当前商机不允许丢单。');
            // 订单链统一 order → link → opportunity；这里只做非锁定读取，避免反向锁订单。
            abort_if(DB::table('erp_crm_opportunity_orders')->where('opportunity_id', $id)->whereNotNull('first_effective_at')->exists(), 422, '已有生效关联订单，不能丢单，成交历史必须保留。');
            foreach (['lost_reason', 'lost_note'] as $field) abort_if(trim((string) ($data[$field] ?? '')) === '', 422, '请补齐丢单原因与说明。');
            $before = $this->snapshot($opportunity);
            $opportunity->fill(array_intersect_key($data, array_flip(['lost_reason', 'lost_destination', 'lost_note'])));
            $opportunity->status = 'lost';
            $opportunity->lost_at = now();
            $opportunity->version++;
            $opportunity->save();
            $this->log($opportunity, 'lose', '商机丢单', $before, $this->snapshot($opportunity), $data['lost_note'], $actor);
            app(CrmFollowupApplicationService::class)->refreshContactFacts((int) $opportunity->customer_id, null, false);
            return $opportunity->fresh();
        }, 3);
    }

    /** 仅正式订单生效链持有商机行锁后调用；取消、退货不抹去首次成交事实。 */
    public function markWon(CrmOpportunity $opportunity, ?object $actor, int $orderId): void
    {
        $link = DB::table('erp_crm_opportunity_orders')->where('opportunity_id', $opportunity->id)->where('order_id', $orderId)->whereNotNull('first_effective_at')->first();
        abort_unless($link && (int) $link->customer_id === (int) $opportunity->customer_id, 422, '成交必须来自同一客户已生效的关联订单。');
        abort_if($opportunity->status === 'lost', 422, '已丢单商机不能形成成交。');
        if ($opportunity->status === 'won') return;
        $before = $this->snapshot($opportunity);
        $stage = app(CrmStageTemplateService::class)->wonStage($opportunity->department_legacy_id);
        $opportunity->stage = $stage['key'];
        $opportunity->win_probability = preg_match('/^100%([｜|].*)?$/u', (string) $stage['probability']) ? $stage['probability'] : '100%｜已成交';
        $opportunity->status = 'won';
        $opportunity->won_at = $link->first_effective_at;
        $opportunity->version++;
        $opportunity->save();
        $this->log($opportunity, 'won', '关联订单 #'.$orderId.' 生效，商机成交', $before, $this->snapshot($opportunity), null, $actor);
        app(CrmFollowupApplicationService::class)->refreshContactFacts((int) $opportunity->customer_id, null, false);
    }

    public function saveFile(int $id, array $data, object $actor): CrmOpportunityFile
    {
        return $this->saveFiles($id, $data, $actor)['files'][0];
    }

    /** @return array{opportunity: CrmOpportunity, files: list<CrmOpportunityFile>} */
    public function saveFiles(int $id, array $data, object $actor): array
    {
        $this->permission($actor, 'crm.opportunity.file');
        abort_if(isset($data['attachment_ids'], $data['attachment_id']), 422, '请仅使用单份或批量附件中的一种方式。');
        $ids = $data['attachment_ids'] ?? (isset($data['attachment_id']) ? [$data['attachment_id']] : []);
        abort_unless(is_array($ids) && count($ids) >= 1 && count($ids) <= 10, 422, '每次请选择 1 至 10 份附件。');
        $rows = array_map(fn ($attachmentId) => ['attachment_id' => $attachmentId] + $data, $ids);
        return DB::transaction(function () use ($id, $data, $actor, $rows) {
            $opportunity = $this->visible($id, $actor, true);
            $this->version($opportunity, $data);
            abort_unless($this->abilities($opportunity, $actor, true)['file'], 403, '无权维护该商机文件。');
            $files = $this->addFiles($opportunity, $rows, $actor);
            $opportunity->version++;
            $opportunity->save();
            return compact('opportunity', 'files');
        }, 3);
    }

    public function confirmFile(int $id, int $fileId, array $data, object $actor): CrmOpportunityFile
    {
        $this->permission($actor, 'crm.opportunity.file');
        return DB::transaction(function () use ($id, $fileId, $data, $actor) {
            $opportunity = $this->visible($id, $actor, true);
            $this->version($opportunity, $data);
            abort_unless($this->abilities($opportunity, $actor, true)['file'], 403, '无权维护该商机文件。');
            $file = CrmOpportunityFile::query()->available()->where('opportunity_id', $id)->lockForUpdate()->findOrFail($fileId);
            abort_if($file->category === 'requirement', 422, '客户来图与需求资料无需客户确认。');
            abort_if(trim((string) ($data['reason'] ?? '')) === '', 422, '请填写客户确认说明。');
            abort_unless($file->status === 'pending', 422, '只能确认待客户确认的版本。');
            $before = $file->attributesToArray();
            $this->retireCurrentFile($file);
            $file->fill(['status' => 'current', 'confirmed_at' => now(), 'confirmed_by_legacy_id' => $actor->legacy_id, 'confirmed_by_name' => $this->actorName($actor)])->save();
            app(\App\Services\Erp\TechnicalDrawingSourceService::class)->activateFile('opportunity', $id, $file->id);
            app(\App\Services\Erp\TechnicalDrawingApplicationService::class)->confirmLinked('opportunity', $id, $file->id, $actor, $data['reason']);
            $opportunity->version++;
            $opportunity->save();
            $this->log($opportunity, 'file_confirm', '客户确认'.self::FILE_CATEGORIES[$file->category].' V'.$file->version_no, $before, $file->attributesToArray(), $data['reason'], $actor, $file->id);
            return $file->fresh('attachment');
        }, 3);
    }

    public function presentFile(CrmOpportunityFile $file, ?array $drawingRequestRefs = null): array
    {
        $drawingRequestRefs ??= $this->drawingRequestRefs($file->opportunity, [(int) $file->attachment_id]);
        return $file->attributesToArray() + ['category_label' => self::FILE_CATEGORIES[$file->category] ?? $file->category,
            'status_label' => $file->category === 'requirement' && $file->attachment?->is_active ? '有效资料' : (self::FILE_STATUSES[$file->status] ?? $file->status),
            'drawing_request_refs' => $drawingRequestRefs[$file->attachment_id] ?? ['pending_removal' => [], 'retained_history' => []],
            'technical_drawing' => app(\App\Services\Erp\TechnicalDrawingSourceService::class)->forFile('opportunity', $file->id),
            'attachment' => $file->attachment ? app(CrmAttachmentApplicationService::class)->present($file->attachment) : null];
    }

    public function drawingRequestRefs(CrmOpportunity $opportunity, array $attachmentIds): array
    {
        if (!$attachmentIds) return [];
        $refs = [];
        $requests = $this->drawingReferenceQuery($opportunity, $attachmentIds)
            ->select(['id', 'request_no', 'title', 'status', 'reference_attachment_ids'])->withExists('revisions')->orderBy('id')->get();
        foreach ($requests as $request) {
            $group = $request->status === 'pending' && !$request->revisions_exists ? 'pending_removal' : 'retained_history';
            foreach (array_intersect($request->reference_attachment_ids ?? [], $attachmentIds) as $attachmentId) {
                $refs[$attachmentId] ??= ['pending_removal' => [], 'retained_history' => []];
                $refs[$attachmentId][$group][] = $request->only(['id', 'request_no', 'title']);
            }
        }
        return $refs;
    }

    private function drawingReferenceQuery(CrmOpportunity $opportunity, array $attachmentIds): Builder
    {
        return CrmDrawingRequest::query()->where('status', '!=', 'deleted')
            ->where(function ($query) use ($opportunity) {
                $query->where('opportunity_id', $opportunity->id);
                // 转商机已迁入的需求与尚保留线索归属的历史需求都属于当前业务，不能串到其他商机。
                if ($opportunity->source_lead_id) $query->orWhere(fn ($lead) => $lead->whereNull('opportunity_id')->where('lead_id', $opportunity->source_lead_id));
            })->where(function ($query) use ($attachmentIds) {
                foreach ($attachmentIds as $attachmentId) $query->orWhereJsonContains('reference_attachment_ids', (int) $attachmentId);
            });
    }

    public function removeFile(int $id, int $fileId, array $data, object $actor): CrmOpportunity
    {
        $this->permission($actor, 'crm.opportunity.file');
        return DB::transaction(function () use ($id, $fileId, $data, $actor) {
            $opportunity = $this->visible($id, $actor, true);
            abort_unless($this->abilities($opportunity, $actor, true)['file'], 403, '无权维护该商机文件。');
            $file = CrmOpportunityFile::query()->where('opportunity_id', $id)->lockForUpdate()->findOrFail($fileId);
            $attachment = CrmAttachment::query()->lockForUpdate()->findOrFail($file->attachment_id);
            abort_unless($attachment->subject_type === 'opportunity_file' && (int) $attachment->subject_id === (int) $file->id, 422, '附件归属无效。');
            // 商机锁串行化确认与移除；重复请求不再增加版本或日志，也不撤销交图和订单的独立引用。
            if (!$attachment->is_active) return $opportunity;
            $this->version($opportunity, $data);
            $before = $file->attributesToArray() + $attachment->only(['is_active', 'removed_at', 'removed_by_legacy_id']);
            $requests = $this->drawingReferenceQuery($opportunity, [(int) $attachment->id])->orderBy('id')->lockForUpdate()->get();
            foreach ($requests as $request) {
                // 交图同样持需求锁；锁内用当前读检查交图事实，避免并发交图后误删历史依据。
                if ($request->status !== 'pending' || $request->revisions()->lockForUpdate()->exists()) continue;
                $requestBefore = $request->only(['id', 'request_no', 'title', 'reference_attachment_ids', 'version']);
                $request->update(['reference_attachment_ids' => array_values(array_filter($request->reference_attachment_ids ?? [], fn ($attachmentId) => (int) $attachmentId !== (int) $attachment->id)),
                    'version' => $request->version + 1, 'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $this->actorName($actor)]);
                $this->log($opportunity, 'drawing_reference_remove', '因商机业务附件删除，同步移除图纸需求 '.$request->request_no.' 的参考资料',
                    $requestBefore, ['request_id' => $request->id, 'attachment_id' => $attachment->id] + $request->only(['request_no', 'title', 'reference_attachment_ids', 'version']), null, $actor, $file->id);
            }
            $attachment->update(['is_active' => false, 'removed_at' => now(), 'removed_by_legacy_id' => $actor->legacy_id]);
            $opportunity->version++;
            $opportunity->save();
            $this->log($opportunity, 'file_remove', '删除'.(self::FILE_CATEGORIES[$file->category] ?? $file->category).' V'.$file->version_no,
                $before, $file->attributesToArray() + $attachment->only(['is_active', 'removed_at', 'removed_by_legacy_id']), null, $actor, $file->id);
            return $opportunity;
        }, 3);
    }

    public function present(CrmOpportunity $opportunity, object $actor): array
    {
        return $this->presentRow($opportunity, $actor, null);
    }

    /** 只处理已分页、已按商机可见范围过滤且预载 customer 的对象。 */
    public function presentMany(Collection $opportunities, object $actor): Collection
    {
        if ($opportunities->isEmpty()) return collect();
        $this->preloadCollaborations($opportunities, $actor);
        $abilities = $opportunities->mapWithKeys(fn ($opportunity) => [$opportunity->id => $this->abilities($opportunity, $actor)]);
        $visible = $opportunities->filter(fn ($opportunity) => $abilities[$opportunity->id]['view']);
        $ids = $visible->pluck('id')->all();
        $page = ['abilities' => $abilities];
        if ($ids) {
            $page['followups'] = CrmFollowupTimeline::latest([], $visible->pluck('source_lead_id', 'id')->all());
            $page['files'] = CrmOpportunityFile::query()->available()->whereIn('opportunity_id', $ids)
                ->selectRaw('opportunity_id, COUNT(*) AS qty')->groupBy('opportunity_id')->pluck('qty', 'opportunity_id');
            $page['orders'] = $this->visibleOrderCounts($ids, $actor);
            $page['customers'] = $this->customers->abilitiesForMany($visible->pluck('customer'), $actor);
            $page['contacts'] = $this->delegatedContacts($visible, $actor, $page['customers']);
        }
        return $opportunities->map(fn ($opportunity) => $this->presentRow($opportunity, $actor, $page));
    }

    private function visibleOrderCounts(array $ids, object $actor): array
    {
        if (!$this->customers->can($actor, 'sales_order.view')) return [];
        // 关联表对 order_id 唯一。仍从销售订单自身的含共享范围过滤，商机可见不授予订单读权。
        return CrmOpportunityOrder::query()->whereIn('opportunity_id', $ids)
            ->whereHas('order', fn ($orders) => app(SalesOrderVisibilityService::class)->apply($orders, $actor, true))
            ->selectRaw('opportunity_id, COUNT(*) AS qty')->groupBy('opportunity_id')->pluck('qty', 'opportunity_id')->all();
    }

    private function delegatedContacts(Collection $opportunities, object $actor, array $customers): Collection
    {
        $full = $restricted = [];
        foreach ($opportunities as $opportunity) {
            if (!$opportunity->customer || !$this->delegated($opportunity, $actor)) continue;
            if ($customers[$opportunity->customer_id]['view']) $full[] = $opportunity->customer_id;
            elseif ($opportunity->contact_id) $restricted[] = $opportunity->contact_id;
        }
        if (!$full && !$restricted) return collect();
        return SalesCustomerContact::query()->where('status', 'enabled')
            ->where(fn ($q) => $q->whereIn('customer_id', array_unique($full))->orWhereIn('id', array_unique($restricted)))
            ->orderByDesc('is_default')->orderBy('id')->get(['customer_id', ...self::CONTACT_COLUMNS])->groupBy('customer_id');
    }

    private function presentRow(CrmOpportunity $opportunity, object $actor, ?array $page): array
    {
        $abilities = $page['abilities'][$opportunity->id] ?? $this->abilities($opportunity, $actor);
        if (!$abilities['view']) {
            // 保存与幂等重放不能另授查看权；无当前权限时只确认已办结果。
            return $opportunity->only(['id', 'opportunity_no', 'owner_legacy_id', 'owner_name']) + ['abilities' => $abilities];
        }
        $row = $opportunity->attributesToArray();
        $followups = $page['followups'] ?? CrmFollowupTimeline::latest([], [$opportunity->id => $opportunity->source_lead_id]);
        $latest = $followups->get('opportunity:'.$opportunity->id);
        if ($latest) $row['latest_followup_summary'] = mb_substr((string) $latest->content, 0, 2000);
        $row['latest_followup_content'] = $latest?->content;
        $row['latest_followup_at'] = $latest?->contacted_at?->toDateTimeString() ?? $opportunity->last_contact_at?->toDateTimeString();
        unset($row['source_snapshot'], $row['request_key']);
        $customer = $opportunity->customer;
        $row['delegated'] = $this->delegated($opportunity, $actor);
        $row['delegated_owner'] = $row['delegated'] ? ['id' => (int) $opportunity->owner_legacy_id, 'name' => $opportunity->owner_name,
            'department_legacy_id' => $opportunity->department_legacy_id, 'department_name' => $this->customers->departmentName($opportunity->department_legacy_id)] : null;
        $customerVisible = $customer && ($page === null
            ? $this->customers->relation($customer, $actor) !== null
            : $page['customers'][$customer->id]['view']);
        $row['customer'] = $customerVisible
            ? $customer->only(['id', 'customer_code', 'customer_name', 'owner_name', 'crm_version']) : ($customer ? $this->customers->masked($customer) : null);
        if ($row['delegated'] && $customer) {
            $row['customer'] = $customer->only(['id', 'customer_code', 'customer_name', 'customer_kind', 'status', 'owner_legacy_id', 'owner_name']);
            if ($page === null) {
                $contacts = $customer->contacts()->where('status', 'enabled');
                if (!$customerVisible) $contacts->whereKey($opportunity->contact_id ?: 0);
                $row['contacts'] = $contacts->orderByDesc('is_default')->orderBy('id')->get(self::CONTACT_COLUMNS)->toArray();
            } else {
                // 同一客户的不同商机可能指定不同联系人，代班只读本商机指定的联系人。
                $contacts = $page['contacts']->get($customer->id, collect());
                if (!$customerVisible) $contacts = $contacts->where('id', $opportunity->contact_id ?: 0);
                $row['contacts'] = $contacts->map(fn ($contact) => $contact->only(self::CONTACT_COLUMNS))->values()->all();
            }
        }
        $row['source_lead'] = $opportunity->source_lead_id ? ['id' => $opportunity->source_lead_id, 'lead_no' => $opportunity->source_lead_no] : null;
        $row['stage'] = CrmNineStepCatalog::normalizeStage('opportunity', $opportunity->stage, $opportunity->department_legacy_id);
        $row['stage_label'] = CrmNineStepCatalog::label('opportunity', $opportunity->stage, $opportunity->department_legacy_id);
        $row['customer_pool'] = app(CrmCustomerPoolService::class)->normalize($opportunity->customer_pool);
        $row['status_label'] = self::STATUSES[$opportunity->status] ?? $opportunity->status;
        $row['department_name'] = $this->customers->departmentName($opportunity->department_legacy_id);
        $row['stage_age_days'] = $opportunity->stage_entered_at ? (int) $opportunity->stage_entered_at->diffInDays($opportunity->lost_at ?? $opportunity->won_at ?? now()) : 0;
        $row['stage_days'] = $row['stage_age_days'];
        $row['files_count'] = $page === null ? $opportunity->files()->available()->count() : (int) $page['files']->get($opportunity->id, 0);
        $orders = $page['orders'] ?? $this->visibleOrderCounts([$opportunity->id], $actor);
        $row['orders_count'] = (int) ($orders[$opportunity->id] ?? 0);
        $row['abilities'] = $abilities + ['progress' => $abilities['stage']];
        return $row;
    }

    public function version(CrmOpportunity $opportunity, array $data): void
    {
        if ((int) ($data['version'] ?? 0) !== (int) $opportunity->version) throw ValidationException::withMessages(['version' => '商机已被其他人处理，请刷新后重试。']);
    }

    public function log(CrmOpportunity $opportunity, string $action, string $summary, ?array $before, ?array $after, ?string $reason, ?object $actor, ?int $fileId = null): void
    {
        DB::table('erp_crm_opportunity_stage_logs')->insert([
            'opportunity_id' => $opportunity->id, 'action' => $action, 'summary' => $summary, 'file_id' => $fileId,
            'from_stage' => $before['stage'] ?? null, 'to_stage' => $after['stage'] ?? null,
            'from_status' => isset(self::STATUSES[$before['status'] ?? '']) ? $before['status'] : null,
            'to_status' => isset(self::STATUSES[$after['status'] ?? '']) ? $after['status'] : null,
            'before_snapshot' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after_snapshot' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE), 'reason' => $reason,
            'operator_legacy_id' => $actor?->legacy_id, 'operator_name' => $actor ? $this->actorName($actor) : null, 'created_at' => now(),
        ]);
    }

    /** 商机保存和单独上传共用校验。按主键顺序先锁完整批次，校验全部通过后再按用户选择顺序编号。 */
    private function addFiles(CrmOpportunity $opportunity, array $rows, object $actor): array
    {
        foreach (array_count_values(array_column($rows, 'category')) as $category => $count) {
            abort_if($category !== 'requirement' && $count > 1, 422, '报价与合同每次仅支持上传 1 份新版本附件。');
        }
        $ids = array_map('intval', array_column($rows, 'attachment_id'));
        abort_if(count(array_unique($ids)) !== count($rows) || min($ids) < 1, 422, '请选择有效且不重复的附件。');
        $attachments = CrmAttachment::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($attachments->count() === count($ids), 422, '附件不存在，请重新上传。');
        foreach ($attachments as $attachment) {
            abort_unless(!$attachment->subject_type && !$attachment->subject_id && (int) $attachment->uploaded_by_legacy_id === (int) $actor->legacy_id,
                403, '只能引用本人上传且尚未绑定的私有附件。');
            abort_unless($attachment->is_active && !$attachment->removed_at && filled($attachment->storage_path), 422, '附件已失效，请重新上传。');
        }
        $files = [];
        foreach ($rows as $row) {
            $files[] = $this->addFile($opportunity, $row, $actor, $attachments[(int) $row['attachment_id']]);
        }
        return $files;
    }

    private function addFile(CrmOpportunity $opportunity, array $data, object $actor, CrmAttachment $attachment): CrmOpportunityFile
    {
        abort_if(($data['category'] ?? '') === 'solution', 422, '方案图请先提交绘图需求，由承接技术人员交图。');
        abort_unless(isset(self::FILE_CATEGORIES[$data['category'] ?? '']) && in_array($data['status'] ?? 'pending', ['current', 'pending'], true), 422, '请选择有效的文件类型与状态。');
        $version = (int) $opportunity->files()->where('category', $data['category'])->orderByDesc('version_no')->lockForUpdate()->value('version_no') + 1;
        $file = CrmOpportunityFile::create(['opportunity_id' => $opportunity->id, 'attachment_id' => $attachment->id,
            'category' => $data['category'], 'version_no' => $version, 'status' => $data['category'] === 'requirement' ? 'current' : ($data['status'] ?? 'pending'), 'note' => $data['note'] ?? null,
            'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $this->actorName($actor)]);
        if ($file->status === 'current') $this->retireCurrentFile($file);
        $attachment->update(['subject_type' => 'opportunity_file', 'subject_id' => $file->id, 'category' => $file->category]);
        $this->log($opportunity, 'file_create', '上传'.self::FILE_CATEGORIES[$file->category].' V'.$version, null, $file->attributesToArray(), $data['note'] ?? null, $actor, $file->id);
        return $file->fresh('attachment');
    }

    private function retireCurrentFile(CrmOpportunityFile $file): void
    {
        if ($file->category === 'requirement') return;
        CrmOpportunityFile::query()->where('opportunity_id', $file->opportunity_id)->where('category', $file->category)
            ->where('status', 'current')->where('id', '!=', $file->id)->update(['status' => 'history']);
    }

    private function snapshot(CrmOpportunity $opportunity): array
    {
        return array_diff_key($opportunity->attributesToArray(), array_flip(['source_snapshot', 'request_key']));
    }

    private function creationReplay(CrmOpportunity $existing, array $data, object $actor): CrmOpportunity
    {
        abort_unless((int) $existing->created_by_legacy_id === (int) $actor->legacy_id && (int) $existing->customer_id === (int) $data['customer_id']
            && (int) $existing->source_lead_id === (int) ($data['source_lead_id'] ?? 0), 422, '提交标识已被其他需求使用，请重新打开新建窗口。');
        return $existing;
    }

    private function setOwner(CrmOpportunity $opportunity, int $id, object $actor, ?int $delegatedOwner = null): void
    {
        // 未变更的历史归属不随人员调岗重写；换负责人时才重新记录正式销售部门。
        if ($opportunity->exists && (int) $opportunity->getOriginal('owner_legacy_id') === $id) return;
        abort_unless($this->staff->isActiveSales($id), 422, '负责人须为在职且销售档案有效的销售。');
        $department = $this->staff->departmentOf($id, true);
        $delegated = $id === $delegatedOwner && app(CrmSalesDelegationService::class)->delegatesFor($actor, $id, true);
        abort_unless($department && ($this->managesOwner($id, $department, $actor, $opportunity->exists ? 'crm.opportunity.edit' : 'crm.opportunity.create') || $delegated), 403, '负责人不在本人或管理范围内。');
        $opportunity->owner_legacy_id = $id;
        $opportunity->owner_name = $this->staff->name($id);
        $opportunity->department_legacy_id = $department;
    }

    private function opportunityCurrency(?string $currency, ?string $current): string
    {
        $code = CrmCurrencyService::forWrite($currency, $current);
        // 现有商机列仅能保存三位，不能截断较长的财务档案编码。
        abort_if(mb_strlen($code) > 3, 422, '商机币种编码不能超过三位。');

        return $code;
    }

    private function validateContactAndPlan(CrmOpportunity $opportunity): void
    {
        abort_if(trim((string) $opportunity->name) === '', 422, '请填写商机名称。');
        $opportunity->currency = $this->opportunityCurrency($opportunity->currency, $opportunity->getRawOriginal('currency'));
        if ($opportunity->contact_id) {
            $contact = DB::table('erp_sales_customer_contacts')->where('id', $opportunity->contact_id)->where('customer_id', $opportunity->customer_id)->where('status', 'enabled')->first();
            abort_unless($contact, 422, '联系人不属于当前客户或已停用。');
            $opportunity->contact_name = $contact->contact_name;
        } else $opportunity->contact_name = null;
    }

    private function all(object $actor, string $permission = 'crm.opportunity.view'): bool
    {
        return $this->orderEligibility()->all($actor, $permission);
    }
    private function departmentUsers(object $actor, string $permission = 'crm.opportunity.view'): array
    {
        return $this->orderEligibility()->departmentUsers($actor, $permission);
    }
    private function managedDepartments(object $actor): array
    {
        return $this->orderEligibility()->managedDepartments($actor);
    }

    private function managesOwner(int $owner, ?int $department, object $actor, string $permission = 'crm.opportunity.view'): bool
    {
        return $this->orderEligibility()->managesOwner($owner, $department, $actor, $permission);
    }

    private function applyManagementRange(Builder $query, object $actor, string $table, string $permission = 'crm.opportunity.view'): void
    {
        $this->orderEligibility()->applyManagementRange($query, $actor, $table, $permission);
    }

    private function actorName(object $actor): string { return (string) (($actor->nickname ?? null) ?: ($actor->username ?? '')); }
    private function orderEligibility(): OpportunityOrderEligibilityService
    {
        return $this->orderEligibilityService ??= new OpportunityOrderEligibilityService($this->customers, $this->assignments);
    }

}
