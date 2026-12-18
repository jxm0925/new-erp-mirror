<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiSession, MfgWorkOrder, SalesCustomer, SalesOrder};
use App\Services\Erp\Crm\{CrmCustomerAccessService, CrmDashboardScopeService, CrmLeadApplicationService,
    CrmOpportunityOrderService, OpportunityOrderEligibilityService};
use App\Services\Erp\Manufacturing\WorkOrderReadAccessService;
use App\Services\Erp\SalesOrderVisibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** 模型提供的 ID 只是候选。关联会话、回看历史和生成建议时都按当前员工的业务范围重新取数。 */
final class AiBusinessContextService
{
    private const LABELS = [
        'opportunity' => 'opportunity_no', 'customer' => 'customer_name', 'lead' => 'lead_no',
        'sales_order' => 'sales_order_no', 'mfg_work_order' => 'work_order_no',
    ];
    private const CUSTOMER_FIELDS = ['id', 'customer_code', 'customer_name', 'contact_name', 'contact_phone'];

    public function __construct(
        private readonly CrmDashboardScopeService $scope,
        private readonly CrmCustomerAccessService $customers,
        private readonly CrmLeadApplicationService $leads,
        private readonly OpportunityOrderEligibilityService $opportunities,
        private readonly SalesOrderVisibilityService $orders,
        private readonly WorkOrderReadAccessService $workOrders,
        private readonly AiToolOutput $output,
    ) {}

    private function visible(string $type, object $actor): ?Builder
    {
        if ($type === 'sales_order') {
            if (!$this->customers->can($actor, 'sales_order.view')) return null;
            // 看板的有效订单条件会排除草稿。业务页带入时应沿用订单详情的共享和代班范围。
            $query = SalesOrder::query();
            $this->orders->apply($query, $actor, true);
            return $query;
        }
        return match ($type) {
            'opportunity' => $this->scope->opportunities($actor),
            'customer' => $this->scope->customers($actor),
            'lead' => $this->scope->leads($actor),
            'mfg_work_order' => $this->workOrders->canView($actor, true) ? MfgWorkOrder::query() : null,
            default => null,
        };
    }

    public function filterSessions(Builder $sessions, object $actor): void
    {
        // 在搜索与分页前过滤，防止通过历史标题、标签或关键词命中数探测已经失权的对象。
        $sessions->where(function (Builder $allowed) use ($actor): void {
            $allowed->whereNull('context_ref_type');
            foreach (array_keys(self::LABELS) as $type) {
                $visible = $this->visible($type, $actor);
                if (!$visible) continue;
                $types = $type === 'opportunity' ? ['opportunity', 'crm_opportunity'] : [$type];
                $allowed->orWhere(fn (Builder $q) => $q->whereIn('context_ref_type', $types)
                    ->whereIn('context_ref_id', $visible->select($visible->qualifyColumn('id'))));
            }
        });
    }

    public function summary(?string $type, ?int $id, object $actor): ?array
    {
        if (!$type && !$id) return null;
        if ($type === 'crm_opportunity') $type = 'opportunity';
        $labelField = self::LABELS[$type] ?? null;
        $query = $type ? $this->visible($type, $actor) : null;
        abort_unless($labelField && $query && $id, 403, '无权查看关联业务资料。');
        $extra = match ($type) {
            'opportunity' => ['name', 'stage', 'status'],
            'sales_order' => ['order_status', 'shipment_status'],
            'lead', 'customer' => ['status'],
            default => [],
        };
        // 只投影必要标识和状态，绝不将整单快照、联系方式或财务字段传给模型。
        $row = $query->whereKey($id)->first([$labelField, ...$extra]);
        abort_unless($row, 404, '关联业务资料不存在或不在当前可见范围。');
        $fields = ['context_label' => mb_substr((string) $row->{$labelField}, 0, 200)] + $row->only($extra);
        foreach ($fields as $key => $value) {
            if (is_string($value)) {
                $fields[$key] = preg_match('/密钥|口令|\bsk-[a-z0-9_-]{12,}/iu', $value) ? '[已隐藏]' : $this->output->sanitize($value);
            }
        }
        return ['context_ref_type' => $type, 'context_ref_id' => $id] + $fields;
    }

    private function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function customer(?int $id, mixed $code, object $actor): ?array
    {
        $code = is_string($code) ? trim($code) : '';
        if (!$id && ($code === '' || mb_strlen($code) > 80)) return null;
        $query = $this->scope->customers($actor);
        if (!$query) return null;
        $rows = ($id ? $query->whereKey($id) : $query->where('customer_code', $code))
            ->limit(2)->get([...self::CUSTOMER_FIELDS, 'owner_legacy_id', 'status']);
        if ($rows->count() !== 1) return null;
        $customer = $rows->first();
        // 数据库排序规则可能忽略大小写。候选编码必须逐字相同，公海只读客户不能通过建议卡绕过选客限制。
        if (($code !== '' && $customer->customer_code !== $code) || !in_array($customer->status, ['enabled', 'potential'], true)
            || !$this->customers->abilities($customer, $actor)['select']) return null;
        return $customer->only(self::CUSTOMER_FIELDS);
    }

    public function orderRelations(AiSession $session, array $payload, object $actor): array
    {
        $type = $session->context_ref_type;
        $boundOpportunity = in_array($type, ['opportunity', 'crm_opportunity'], true);
        $boundCustomer = $type === 'customer';
        $opportunityId = $boundOpportunity ? $session->context_ref_id : $this->positiveId($payload['opportunity_id'] ?? null);
        $customerId = $boundCustomer ? $session->context_ref_id : $this->positiveId($payload['customer_id'] ?? null);
        $code = !$boundCustomer && !$boundOpportunity && is_string($payload['customer_code'] ?? null) ? trim($payload['customer_code']) : '';
        $empty = ['opportunity' => null, 'customer' => null];
        if ($opportunityId) {
            // 正式开单上下文还限制代班可用的联系人。不能用模型的客户 ID 覆盖商机客户或扩大授权。
            try {
                $context = app(CrmOpportunityOrderService::class)->context($opportunityId, $actor);
                if (!$customerId || $boundOpportunity || $customerId === (int) $context['customer_id']) {
                    $customer = $context['customer'];
                    if ($code !== '' && $code !== $customer['customer_code']) return $empty;
                    return [
                        'opportunity' => $context['opportunity'] + ['customer_id' => $customer['id'], 'customer_name' => $customer['customer_name']],
                        'customer' => ['id' => $customer['id'], 'customer_code' => $customer['customer_code'],
                            'customer_name' => $customer['customer_name'], 'contact_name' => $context['contact_name'], 'contact_phone' => $context['contact_phone']],
                    ];
                }
            } catch (ModelNotFoundException|HttpExceptionInterface $e) {
                if ($e instanceof HttpExceptionInterface && !in_array($e->getStatusCode(), [403, 404, 422], true)) throw $e;
                // 只有查看权限时仍可核对商机快照，但不能借此获取客户主档的联系方式或代开权限。
                $opportunity = $this->scope->opportunities($actor)?->whereKey($opportunityId)
                    ->first(['id', 'opportunity_no', 'name', 'customer_id', 'customer_name', 'owner_legacy_id', 'department_legacy_id', 'status']);
                if ($opportunity && $this->opportunities->abilities($opportunity, $actor)['view']
                    && (!$customerId || $boundOpportunity || $customerId === (int) $opportunity->customer_id)) {
                    $customer = $this->customer((int) $opportunity->customer_id, $code, $actor);
                    if ($code !== '' && !$customer) return $empty;
                    return ['opportunity' => $opportunity->only(['id', 'opportunity_no', 'name', 'customer_id', 'customer_name']),
                        'customer' => $customer];
                }
            }
            if ($boundOpportunity) return $empty;
        }
        return ['opportunity' => null, 'customer' => $this->customer($customerId, $code, $actor)];
    }

    public static function canUseFollowup(array $permCodes): bool
    {
        return (in_array('crm.opportunity.follow', $permCodes, true) && in_array('crm.opportunity.view', $permCodes, true))
            || (in_array('crm.lead.follow', $permCodes, true)
                && array_intersect(['crm.lead.view', 'sales.customer', 'sales.customer.view'], $permCodes));
    }

    public function followupTarget(AiSession $session, array $payload, object $actor, array $permCodes): array
    {
        $type = $session->context_ref_type === 'crm_opportunity' ? 'opportunity' : $session->context_ref_type;
        $types = ['customer', 'lead', 'opportunity'];
        $id = $session->context_ref_id;
        if (!in_array($type, $types, true)) {
            $type = $payload['subject_type'] ?? null;
            $id = $this->positiveId($payload['subject_id'] ?? null);
        }
        $auth = $this->customers->context($actor);
        $super = $auth['super'];
        $codes = array_intersect($permCodes, $auth['codes']);
        $unresolved = ['subject' => null, 'target_resolved' => false, 'can_apply' => $super || self::canUseFollowup($codes)];
        if (!$id || !in_array($type, $types, true)) return $unresolved;
        $columns = match ($type) {
            'opportunity' => ['customer_id', 'name', 'department_legacy_id'],
            'lead' => ['customer_id', 'lead_no', 'pending_user_legacy_id'],
            'customer' => [],
        };
        $target = $this->visible($type, $actor)?->whereKey($id)
            ->first(['id', 'customer_name', 'contact_name', 'status', 'owner_legacy_id', ...$columns]);
        if (!$target) return $unresolved;
        $abilities = match ($type) {
            'customer' => $this->customers->abilities($target, $actor),
            'opportunity' => $this->opportunities->abilities($target, $actor),
            'lead' => ['view' => true, 'follow' => $this->leads->canFollow($target, $actor)],
        };
        if (!$abilities['view']) return $unresolved;
        // 跟进对象可见不代表能跟进。与正式入口一样，线索必须已绑定客户，停用和黑名单客户均不可办理。
        $customerId = $type === 'customer' ? $id : $target->customer_id;
        $status = $type === 'customer' ? $target->status
            : ($customerId ? SalesCustomer::query()->whereKey($customerId)->value('status') : null);
        $permission = $type === 'opportunity' ? 'crm.opportunity.follow' : 'crm.lead.follow';
        return [
            'subject' => ['subject_type' => $type, 'subject_id' => $id, 'customer_id' => $customerId,
                'customer_name' => $target->customer_name, 'opportunity_name' => $target->name ?? null,
                'lead_no' => $target->lead_no ?? null, 'contact_name' => $target->contact_name],
            'target_resolved' => true,
            'can_apply' => ($super || in_array($permission, $codes, true)) && $abilities['follow']
                && $status !== null && !in_array($status, ['disabled', 'blacklisted'], true),
        ];
    }
}
