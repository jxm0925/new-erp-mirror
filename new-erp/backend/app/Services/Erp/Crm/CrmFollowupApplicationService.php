<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmFollowup;
use App\Models\Erp\CrmLead;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\SalesCustomer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 跟进按实际联系时间形成事实；每个对象只保留最新联系对应的下一次计划。 */
final class CrmFollowupApplicationService
{
    public const EDITABLE = ['contact_id', 'contact_name', 'method', 'contacted_at', 'content', 'result', 'next_contact_at', 'next_plan', 'followup_schedule_mode'];

    public function __construct(
        private readonly CrmLeadApplicationService $leads,
        private readonly CrmCustomerAccessService $access,
        private readonly CrmCustomerLogService $logs,
        private readonly CrmSalesStaffService $staff,
    ) {}

    public function subject(string $type, int $id, object $actor, bool $write = false, bool $lock = false, bool $editing = false): array
    {
        if ($type === 'opportunity') {
            $this->leads->permission($actor, 'crm.opportunity.view');
            $opportunities = app(CrmOpportunityApplicationService::class);
            $opportunity = $opportunities->visible($id, $actor);
            $lead = null;
            if ($lock) {
                // 与线索转换一致，先按不可变的来源定位线索，再由 visible 锁客户、商机并复核可见性。
                if ($opportunity->source_lead_id) {
                    $lead = CrmLead::query()->lockForUpdate()->findOrFail($opportunity->source_lead_id);
                }
                $opportunity = $opportunities->visible($id, $actor, true);
                abort_if((int) $lead?->id !== (int) $opportunity->source_lead_id
                    || ($lead && (int) $lead->customer_id !== (int) $opportunity->customer_id), 409, '商机来源已变化，请刷新后重试。');
            }
            if ($write) abort_unless($opportunities->abilities($opportunity, $actor, $lock)['follow'], 403, '无权为该商机填写跟进。');
            return [SalesCustomer::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($opportunity->customer_id), $lead, $opportunity];
        }
        if ($type === 'lead') {
            $this->leads->permission($actor, 'crm.lead.view');
            $lead = $this->leads->visible($id, $actor, $lock);
            if (!$lead->customer_id && !$write) return [null, $lead, null];
            abort_unless($lead->customer_id, 422, '草稿和待核实线索不能填写正式跟进。');
            $customer = SalesCustomer::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($lead->customer_id);
            $opportunity = $lock ? CrmOpportunity::query()->where('source_lead_id', $id)->lockForUpdate()->first() : null;
            abort_if($opportunity && (int) $opportunity->customer_id !== (int) $customer->id, 409, '线索与商机客户不一致，请刷新后重试。');
            if ($write) {
                // 完整编辑权限还会锁同客户的其他线索。这里只核对本次跟进的原主体资格。
                abort_unless($this->leads->canWriteFollowup($lead, $actor, $this->leads->delegated($lead, $actor, $lock),
                    $this->access->abilities($customer, $actor)['follow'], $editing), 403, '无权为该线索填写或更正跟进。');
            }
            if ($write && ($opportunity || $lead->status === 'converted')) {
                // 允许原作者更正历史记录，不开放已转线索新增。排期会影响商机，必须同时具有商机跟进权。
                $this->leads->permission($actor, 'crm.opportunity.view');
                $opportunities = app(CrmOpportunityApplicationService::class);
                abort_unless($editing && $opportunity && $lead->status === 'converted', 403, '无权修改该线索的历史跟进。');
                $opportunity = $opportunities->visible($opportunity->id, $actor, $lock);
                abort_unless($opportunities->abilities($opportunity, $actor, $lock)['follow'], 403, '无权修改该商机的历史跟进。');
            }
            return [$customer, $lead, $opportunity];
        }
        abort_unless($type === 'customer', 422, '跟进对象无效。');
        $this->leads->permission($actor, 'sales.customer');
        $customer = SalesCustomer::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        abort_unless($this->access->relation($customer, $actor) !== null, 403, '无权查看该客户。');
        if ($write) {
            $this->leads->permission($actor, 'crm.lead.follow');
            $this->access->assert($customer, $actor, 'follow', '无权为该客户填写跟进。');
        }
        return [$customer, null, null];
    }

    public function listing(array $filters, object $actor)
    {
        $page = $this->listingQuery($filters, $actor)->paginate((int) ($filters['per_page'] ?? 10));
        return $page->setCollection($this->presentMany($page->getCollection(), $actor));
    }

    public function latestForCustomer(int $customerId, object $actor): array
    {
        $query = $this->listingQuery(['subject_type' => 'customer', 'subject_id' => $customerId], $actor);
        return [
            'data' => $this->presentMany((clone $query)->limit(3)->get(), $actor)->all(),
            'total' => $query->count(), 'per_page' => 3, 'current_page' => 1,
        ];
    }

    /** 仅按真实归属合并，不能沿共同客户带出其他需求，也不把商机跟进再挂到 lead_id。 */
    private function timeline(?int $leadId, ?int $opportunityId): Builder
    {
        return CrmFollowup::query()->where(function ($q) use ($leadId, $opportunityId) {
            if ($leadId) $q->where(fn ($lead) => $lead->where('subject_type', 'lead')->where('subject_id', $leadId));
            if ($opportunityId) $q->orWhere(fn ($opp) => $opp->where('subject_type', 'opportunity')->where('subject_id', $opportunityId));
        });
    }

    private function listingQuery(array $filters, object $actor): Builder
    {
        [$customer, $lead, $opportunity] = $this->subject($filters['subject_type'], (int) $filters['subject_id'], $actor);
        if ($opportunity) {
            $query = $this->timeline($opportunity->source_lead_id, $opportunity->id)->where('customer_id', $customer->id);
        } elseif ($lead) {
            $linkedId = null;
            if ($lead->customer_id && $this->access->can($actor, 'crm.opportunity.view')) {
                $linked = CrmOpportunity::query()->where('source_lead_id', $lead->id)->where('customer_id', $lead->customer_id);
                app(CrmOpportunityApplicationService::class)->applyVisible($linked, $actor);
                $linkedId = $linked->value('id');
            }
            $query = $this->timeline($lead->id, $linkedId)->where('customer_id', $lead->customer_id);
        } else {
            $visibleLeads = CrmLead::query()->select('id');
            $this->leads->applyVisible($visibleLeads, $actor);
            $canSeeLeads = $this->access->can($actor, 'crm.lead.view');
            $visibleOpportunities = CrmOpportunity::query()->select('id');
            app(CrmOpportunityApplicationService::class)->applyVisible($visibleOpportunities, $actor);
            $canSeeOpportunities = $this->access->can($actor, 'crm.opportunity.view');
            $query = CrmFollowup::query()->where('customer_id', $customer->id)->where(function ($q) use ($visibleLeads, $canSeeLeads, $visibleOpportunities, $canSeeOpportunities) {
                // 商机跟进没有 lead_id，不能把它当作客户直接跟进绕过指定商机协作范围。
                $q->where('subject_type', 'customer');
                if ($canSeeLeads) $q->orWhere(fn ($l) => $l->where('subject_type', 'lead')->whereIn('subject_id', $visibleLeads));
                if ($canSeeOpportunities) $q->orWhere(fn ($o) => $o->where('subject_type', 'opportunity')->whereIn('subject_id', $visibleOpportunities));
            });
        }
        return $query->with('attachments')->orderByDesc('contacted_at')->orderByDesc('id');
    }

    public function save(?int $id, array $data, object $actor): CrmFollowup
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            // 规则删项先锁配置再核对业务引用，跟进也必须按同一顺序锁读，避免相互等待。
            $actions = CrmNineStepCatalog::actions();
            $existing = $id ? CrmFollowup::query()->findOrFail($id) : null;
            $type = $existing?->subject_type ?? $data['subject_type'];
            $subjectId = $existing?->subject_id ?? (int) $data['subject_id'];
            $this->leads->permission($actor, $id ? 'crm.followup.edit' : ($type === 'opportunity' ? 'crm.opportunity.follow' : 'crm.lead.follow'));
            [$customer, $timelineLead, $timelineOpportunity] = $this->subject($type, (int) $subjectId, $actor, true, true, (bool) $id);
            // 共享的是联系事实；归属、快照、进度授权、业务版本和审计仍必须使用原始对象。
            $lead = $type === 'lead' ? $timelineLead : null;
            $opportunity = $type === 'opportunity' ? $timelineOpportunity : null;
            abort_if(in_array($customer->status, ['disabled', 'blacklisted'], true), 422, '该客户已停用或列入黑名单。');
            $target = $opportunity ?? $lead ?? $customer;
            $historicalLead = $lead?->status === 'converted';
            $changesProgress = array_intersect(array_keys($data), ['customer_pool', 'nine_step_stage', 'stage', 'lifecycle_stage', 'win_probability', 'current_blocker', 'customer_promise']);
            abort_if($historicalLead && ($changesProgress || array_key_exists('expected_pay_date', $data)), 422, '已转商机的历史跟进仅可更正沟通内容和排期。');
            if ($changesProgress || $historicalLead) {
                $targetVersion = $type === 'customer' ? $target->crm_version : $target->version;
                abort_unless(isset($data['business_version']) && (int) $data['business_version'] === (int) $targetVersion,
                    409, '客户推进进度已变化，请刷新跟进弹窗后重试。');
            }
            $followup = $id ? CrmFollowup::query()->lockForUpdate()->findOrFail($id) : new CrmFollowup;
            if ($id) {
                abort_unless($followup->subject_type === $type && (int) $followup->subject_id === (int) $subjectId
                    && (int) $followup->customer_id === (int) $customer->id, 409, '跟进归属已变化，请刷新后重试。');
                abort_unless((int) $followup->operator_legacy_id === (int) $actor->legacy_id, 403, '只能修改本人填写的跟进记录。');
                if ((int) ($data['version'] ?? 0) !== (int) $followup->version) {
                    throw ValidationException::withMessages(['version' => '跟进记录已修改，请刷新后重试。']);
                }
                abort_if(trim((string) ($data['reason'] ?? '')) === '', 422, '修改跟进必须填写原因。');
            }
            $before = $id ? $followup->attributesToArray() + ['attachment_ids' => app(CrmAttachmentApplicationService::class)->ids('followup', $followup->id)] : null;
            if (isset($data['schedule_mode'])) $data['followup_schedule_mode'] = $data['schedule_mode'];
            $nextContactAt = array_key_exists('next_contact_at', $data) ? $data['next_contact_at'] : $followup->next_contact_at;
            $mode = $data['followup_schedule_mode'] ?? ($nextContactAt ? 'scheduled' : 'nurture');
            if ($mode === 'closed') $mode = 'completed';
            abort_unless(in_array($mode, ['scheduled', 'nurture', 'completed'], true), 422, '请选择有效的下次安排。');
            // 不排期时先丢弃旧计划，不能让隐藏字段先进入日期转换而阻断本次沟通。
            if ($mode !== 'scheduled') {
                $data['next_contact_at'] = null;
                $data['next_plan'] = null;
            } else {
                $data['next_contact_at'] = $nextContactAt;
            }
            validator($data, [
                'contacted_at' => 'required|date|before_or_equal:now',
                'next_contact_at' => $mode === 'scheduled' ? 'required|date|after:contacted_at' : 'nullable',
            ])->validate();
            // ISO 入参先转换为业务时区，避免将 UTC 钟面值直接存成本地联系时间。
            foreach (['contacted_at', 'next_contact_at'] as $field) {
                if (isset($data[$field]) && $data[$field] !== '') $data[$field] = Carbon::parse($data[$field])->setTimezone(config('app.timezone'))->toDateTimeString();
            }
            $followup->fill(array_intersect_key($data, array_flip(self::EDITABLE)));
            abort_unless(in_array($followup->method, $actions, true)
                || ($id && $followup->method === ($before['method'] ?? null)), 422, '请选择有效的跟进动作。');
            $followup->followup_schedule_mode = $mode;
            if ($lead && $this->leads->delegated($lead, $actor) && !$this->access->abilities($customer, $actor)['follow'] && $followup->contact_id) {
                abort_unless((int) $followup->contact_id === (int) $lead->contact_id, 422, '代班只能使用该线索已关联的联系人。');
            }
            if ($opportunity && app(CrmOpportunityApplicationService::class)->delegated($opportunity, $actor, true)
                && $this->access->relation($customer, $actor) === null && $followup->contact_id) {
                abort_unless((int) $followup->contact_id === (int) $opportunity->contact_id, 422, '只能使用该商机已关联的联系人。');
            }
            abort_if(!$followup->contacted_at || $followup->contacted_at->isFuture(), 422, '实际联系时间不能晚于当前时间。');
            abort_if($mode === 'scheduled' && !$followup->next_contact_at, 422, '已约下次联系时，请填写联系时间。');
            abort_if($followup->next_contact_at && $followup->next_contact_at->lte($followup->contacted_at), 422, '下次联系时间必须晚于实际联系时间。');
            abort_if($followup->next_contact_at && trim((string) $followup->next_plan) === '', 422, '请填写下次联系计划。');
            if ($followup->contact_id) {
                $contact = DB::table('erp_sales_customer_contacts')->where('id', $followup->contact_id)->where('customer_id', $customer->id)->where('status', 'enabled')->first();
                abort_unless($contact, 422, '请选择当前客户的有效联系人。');
                $followup->contact_name = $contact->contact_name;
            }
            abort_if(trim((string) $followup->contact_name) === '', 422, '请填写对接人。');
            if (!$id) {
                $followup->subject_type = $type;
                $followup->subject_id = $subjectId;
                $followup->customer_id = $customer->id;
                $followup->lead_id = $lead?->id;
                $followup->operator_legacy_id = $actor->legacy_id;
                $followup->operator_name = ($actor->nickname ?? null) ?: ($actor->username ?? null);
                $followup->department_legacy_id = $this->staff->departmentOf((int) $actor->legacy_id);
                $followup->version = 1;
            } else {
                $followup->version++;
            }
            $progress = $historicalLead ? [] : $this->progressPayload($type, $target, $data);
            $stageField = $type === 'opportunity' ? 'stage' : ($type === 'customer' ? 'lifecycle_stage' : 'nine_step_stage');
            $snapshotBefore = $id ? ($followup->combat_snapshot ?? []) : [];
            // 打款日期只记在跟进快照。编辑缺键保留锁定行原值，显式传 null 才清空，不能回退到今天的预计成交日。
            $expectedPayDate = array_key_exists('expected_pay_date', $data)
                ? $data['expected_pay_date']
                : ($id ? ($snapshotBefore['expected_pay_date'] ?? null) : $opportunity?->expected_close_date?->toDateString());
            // 已转线索只更正沟通和排期。不得以今天的归属、阶段或客户池重写当时的历史快照。
            $followup->combat_snapshot = [
                'action_type' => $followup->method, 'followup_version' => (int) $followup->version,
                'followup_schedule_mode' => $mode, 'contacted_at' => $followup->contacted_at->toDateTimeString(),
                'next_contact_at' => $followup->next_contact_at?->toDateTimeString(), 'next_plan' => $followup->next_plan,
            ] + ($historicalLead ? $snapshotBefore : [
                'subject_type' => $type, 'subject_id' => (int) $subjectId,
                'customer_id' => (int) $customer->id, 'customer_name' => $customer->customer_name,
                'number' => $lead?->lead_no ?? $opportunity?->opportunity_no,
                'project' => $lead?->demand_summary ?? $opportunity?->name,
                'pool_before' => $snapshotBefore['pool_before'] ?? $target->customer_pool,
                'pool_after' => $progress['customer_pool'],
                'stage_before' => $snapshotBefore['stage_before'] ?? $target->{$stageField},
                'stage_after' => $progress['nine_step_stage'], 'probability' => $progress['win_probability'],
                'blocker' => $progress['current_blocker'],
                'customer_promise' => $progress['customer_promise'], 'expected_pay_date' => $expectedPayDate,
                'owner_legacy_id' => $target->owner_legacy_id,
                'department_legacy_id' => $type === 'customer' ? $target->owner_department_legacy_id : $target->department_legacy_id,
                'operator_legacy_id' => (int) $actor->legacy_id,
                'target_version' => (int) ($type === 'customer' ? $target->crm_version : $target->version),
            ]);
            $contacts = $type === 'customer'
                ? CrmFollowup::query()->where('subject_type', 'customer')->where('subject_id', $subjectId)
                : $this->timeline($timelineLead?->id, $timelineOpportunity?->id);
            $contacts->where('customer_id', $customer->id);
            $wasLatest = $id && $followup->isDirty('contacted_at') && $this->latestLocked($contacts)?->is($followup);
            $followup->save();
            // 补录或更正旧联系只修复历史事实，不能用旧快照覆盖今天的客户推进。
            $latest = $this->latestLocked($contacts);
            $isLatest = $latest?->is($followup);
            if ($isLatest && !$historicalLead) {
                $currentProgress = array_intersect_key($progress, array_flip(array_keys($data)));
                if (array_intersect(array_keys($data), ['nine_step_stage', 'stage', 'lifecycle_stage'])) $currentProgress['nine_step_stage'] = $progress['nine_step_stage'];
                if ($currentProgress) app(CrmProgressApplicationService::class)->applyLocked($type, $target, $currentProgress, $actor);
            }
            if (array_key_exists('attachment_ids', $data)) app(CrmAttachmentApplicationService::class)->bind($data['attachment_ids'] ?? [], 'followup', $followup->id, $actor);
            $after = $followup->fresh()->attributesToArray() + ['attachment_ids' => app(CrmAttachmentApplicationService::class)->ids('followup', $followup->id)];
            $summary = $id ? '修改跟进记录 #'.$followup->id : '记录跟进 #'.$followup->id;
            if ($opportunity) {
                app(CrmOpportunityApplicationService::class)->log($opportunity, $id ? 'followup_edit' : 'followup_create', $summary, $before, $after, $data['reason'] ?? null, $actor);
            } elseif ($lead) {
                $this->leads->log($lead, $id ? 'followup_edit' : 'followup_create', $summary, $before, $after, $data['reason'] ?? null, $actor);
            } else {
                $this->logs->write($customer->id, $id ? 'followup_edit' : 'followup_create', $summary, $before, $after, $data['reason'] ?? null, $actor);
            }
            // 补录旧沟通或只改措辞，不得用线索旧约定覆盖转商机时另填的排期。原末联移到过去时重新选计划。
            $updateSchedule = $wasLatest || ($isLatest && (!$id || $followup->wasChanged([
                'contacted_at', 'next_contact_at', 'next_plan', 'followup_schedule_mode',
            ])));
            $this->refreshLockedFacts($customer, $timelineLead, $timelineOpportunity, $latest, $updateSchedule);
            return $followup->fresh(['attachments']);
        }, 3);
    }

    private function progressPayload(string $type, object $target, array $data): array
    {
        $stageField = $type === 'opportunity' ? 'stage' : ($type === 'customer' ? 'lifecycle_stage' : 'nine_step_stage');
        $department = $type === 'customer' ? $target->owner_department_legacy_id : $target->department_legacy_id;
        $stage = (string) ($data['nine_step_stage'] ?? $data['stage'] ?? $data['lifecycle_stage'] ?? $target->{$stageField});
        if ($stage !== '') $stage = CrmNineStepCatalog::assertSelectable($type, $stage, $target->{$stageField}, $department);
        $probability = array_key_exists('win_probability', $data) ? $data['win_probability'] : $target->win_probability;
        if (!array_key_exists('win_probability', $data) && $stage !== ''
            && CrmNineStepCatalog::normalizeStage($type, $stage, $department) !== CrmNineStepCatalog::normalizeStage($type, $target->{$stageField}, $department)) {
            $probability = CrmNineStepCatalog::probability($stage, $type === 'customer' ? $target->owner_department_legacy_id : $target->department_legacy_id);
        }
        abort_unless($probability === null || $probability === '' || (preg_match('/^(\d+(?:\.\d+)?)(?:%.*)?$/u', (string) $probability, $probabilityParts)
            && (float) $probabilityParts[1] <= 100), 422, '成交概率应为0到100。');
        return [
            'customer_pool' => app(CrmCustomerPoolService::class)->assertSelectable(array_key_exists('customer_pool', $data) ? $data['customer_pool'] : $target->customer_pool, $type, $target->customer_pool, $department),
            'nine_step_stage' => $stage, 'win_probability' => $probability !== null ? (string) $probability : null,
            'current_blocker' => array_key_exists('current_blocker', $data) ? $data['current_blocker'] : $target->current_blocker,
            'customer_promise' => array_key_exists('customer_promise', $data) ? $data['customer_promise'] : $target->customer_promise,
        ];
    }

    public function present(CrmFollowup $followup, object $actor): array
    {
        return $this->presentMany(collect([$followup]), $actor)->first();
    }

    /** 每页按原始主体去重预检；商机可读来源沟通不代表有权修改线索、读取原始作战快照或下载附件。 */
    private function presentMany(Collection $rows, object $actor): Collection
    {
        if ($rows->isEmpty()) return $rows;
        $ids = fn ($type) => $rows->where('subject_type', $type)->pluck('subject_id')->unique()->all();
        $leads = collect();
        if (($leadIds = $ids('lead')) && $this->access->can($actor, 'crm.lead.view')) {
            $query = CrmLead::query()->whereKey($leadIds);
            $this->leads->applyVisible($query, $actor);
            $leads = $query->get(['id', 'customer_id', 'status', 'owner_legacy_id', 'owner_name', 'pending_user_legacy_id']);
        }
        $permissions = $converted = [];
        $opportunityIds = $ids('opportunity');
        $convertedIds = $leads->where('status', 'converted')->pluck('id')->all();
        if (($opportunityIds || $convertedIds) && $this->access->can($actor, 'crm.opportunity.view')) {
            $query = CrmOpportunity::query()->where(fn ($q) => $q->whereKey($opportunityIds)->orWhereIn('source_lead_id', $convertedIds));
            $service = app(CrmOpportunityApplicationService::class);
            $service->applyVisible($query, $actor);
            $opportunities = $query->get(['id', 'customer_id', 'source_lead_id', 'status', 'owner_legacy_id', 'owner_name', 'department_legacy_id', 'won_at']);
            $service->preloadCollaborations($opportunities, $actor);
            foreach ($opportunities as $opportunity) {
                $follow = $service->abilities($opportunity, $actor)['follow'];
                $permissions['opportunity'][$opportunity->id] = [$follow, $service->delegated($opportunity, $actor) ? $opportunity : null];
                if ($follow && $opportunity->source_lead_id) $converted[$opportunity->source_lead_id] = (int) $opportunity->customer_id;
            }
        }
        $directIds = $ids('customer');
        $customerIds = array_unique(array_merge($directIds, $leads->pluck('customer_id')->filter()->all()));
        $customers = SalesCustomer::query()->whereKey($rows->pluck('customer_id')->unique()->all())
            ->get(['id', 'owner_legacy_id', 'status'])->keyBy('id');
        $abilities = $customerIds ? $this->access->abilitiesForMany($customers->only($customerIds), $actor) : [];
        foreach ($leads as $lead) {
            $delegated = $this->leads->delegated($lead, $actor);
            $follow = ($lead->status !== 'converted' || ($converted[$lead->id] ?? null) === (int) $lead->customer_id)
                && $this->leads->canWriteFollowup($lead, $actor, $delegated, $abilities[$lead->customer_id]['follow'] ?? false, true);
            $permissions['lead'][$lead->id] = [$follow, $delegated ? $lead : null];
        }
        if ($directIds) {
            $follow = $this->access->can($actor, 'crm.lead.follow');
            foreach ($directIds as $id) {
                $permissions['customer'][$id] = [$follow && ($abilities[$id]['follow'] ?? false), null];
            }
        }
        $canEdit = $this->access->can($actor, 'crm.followup.edit');
        $files = app(CrmAttachmentApplicationService::class);
        return $rows->map(function (CrmFollowup $followup) use ($permissions, $customers, $actor, $canEdit, $files) {
            $row = $followup->attributesToArray();
            unset($row['legacy_payload']);
            $row['subject_type_label'] = match ($followup->subject_type) {
                'lead' => '线索阶段', 'opportunity' => '商机阶段', default => '客户维系',
            };
            $rights = $permissions[$followup->subject_type][$followup->subject_id] ?? null;
            [$follow, $delegated] = $rights ?? [false, null];
            if (!$rights) unset($row['combat_snapshot']);
            $row['attachments'] = $rights ? $followup->attachments->map(fn ($file) => $files->present($file))->all() : [];
            $row['delegated'] = (bool) $delegated;
            $row['delegated_owner'] = $delegated ? ['id' => (int) $delegated->owner_legacy_id, 'name' => $delegated->owner_name] : null;
            $customer = $customers->get($followup->customer_id);
            $row['can_edit'] = $canEdit && $follow && (int) $followup->operator_legacy_id === (int) $actor->legacy_id
                && $customer && !in_array($customer->status, ['disabled', 'blacklisted'], true);
            return $row;
        });
    }

    // 等待父对象行锁前可能已建立 RR 快照。首末联均须当前读，使用客户复合索引，避免全局时间索引扫描锁住其他客户。
    private function latestLocked(Builder $contacts): ?CrmFollowup
    {
        return (clone $contacts)->forceIndex('erp_crm_followups_customer_index')->orderByDesc('contacted_at')->orderByDesc('id')->sharedLock()
            ->first(['id', 'contacted_at', 'next_contact_at', 'next_plan', 'followup_schedule_mode', 'content']);
    }

    private function firstContactLocked(Builder $contacts): ?Carbon
    {
        return (clone $contacts)->forceIndex('erp_crm_followups_customer_index')->orderBy('contacted_at')->orderBy('id')
            ->sharedLock()->first(['contacted_at'])?->contacted_at;
    }

    private function schedule(?CrmFollowup $latest): array
    {
        $scheduled = $latest && in_array($latest->followup_schedule_mode, ['scheduled', null], true) && $latest->next_contact_at;
        return ['next_contact_at' => $scheduled ? $latest->next_contact_at : null, 'next_plan' => $scheduled ? $latest->next_plan : null];
    }

    /** 一对来源线索与商机共用联系事实。其他业务动作传 false 时仅汇总客户，保留表单单独调整的需求排期。 */
    public function refreshContactFacts(int $customerId, ?int $leadId = null, bool $recomputeLead = true, ?int $opportunityId = null): void
    {
        if (!$recomputeLead) $leadId = null;
        if ($opportunityId && !$leadId) {
            $leadId = CrmOpportunity::query()->whereKey($opportunityId)->where('customer_id', $customerId)->value('source_lead_id');
        }
        $lead = $leadId ? CrmLead::query()->where('customer_id', $customerId)->lockForUpdate()->findOrFail($leadId) : null;
        $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($customerId);
        $opportunity = null;
        if ($lead || $opportunityId) {
            $query = CrmOpportunity::query()->where('customer_id', $customerId)->lockForUpdate();
            $opportunity = $opportunityId ? $query->findOrFail($opportunityId) : $query->where('source_lead_id', $leadId)->first();
            abort_if($opportunity && (int) $opportunity->source_lead_id !== (int) $leadId, 409, '商机来源已变化，请刷新后重试。');
        }
        $this->refreshLockedFacts($customer, $lead, $opportunity);
    }

    /** 跟进保存复用已持锁的父对象和本次末联，确保进度与摘要基于同一条沟通。 */
    private function refreshLockedFacts(SalesCustomer $customer, ?CrmLead $lead, ?CrmOpportunity $opportunity,
        ?CrmFollowup $latest = null, bool $updateSchedule = true): void
    {
        if ($lead || $opportunity) {
            $contacts = $this->timeline($lead?->id, $opportunity?->id)->where('customer_id', $customer->id);
            $latest ??= $this->latestLocked($contacts);
            if ($latest) {
                $latest->first_at = $this->firstContactLocked($contacts)?->toDateTimeString();
                $facts = CrmFollowupTimeline::facts($latest)
                    + ($updateSchedule ? $this->schedule($latest) : ($opportunity ?? $lead)->only(['next_contact_at', 'next_plan']));
                if ($lead) {
                    if (!$opportunity) $lead->confirmed_at ??= now();
                    $lead->update($facts + ['version' => $lead->version + 1]);
                }
                if ($opportunity) $opportunity->update($facts + ['version' => $opportunity->version + 1]);
            }
        }
        $contacts = CrmFollowup::query()->where('customer_id', $customer->id);
        // 客户排期只表达直接客情维系；各需求的计划由线索/商机保留，不能重新制造客户假待办。
        $direct = $this->latestLocked((clone $contacts)->where('subject_type', 'customer'));
        $customerFacts = ['first_contact_at' => $this->firstContactLocked($contacts), 'last_contact_at' => $this->latestLocked($contacts)?->contacted_at]
            + $this->schedule($direct);
        if ($direct) $customerFacts['latest_followup_summary'] = mb_substr((string) $direct->content, 0, 2000);
        $customer->update($customerFacts);
    }
}
