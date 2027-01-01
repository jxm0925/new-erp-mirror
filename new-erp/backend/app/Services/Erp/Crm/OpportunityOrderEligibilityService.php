<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\SalesCustomer;
use App\Services\Erp\CachesRequestReads;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** 商机可见范围与开单资格的唯一判定入口，不依赖销售订单服务或商机写入流程。 */
final class OpportunityOrderEligibilityService
{
    use CachesRequestReads;

    private array $managementDepartments = [];

    public function __construct(
        private readonly CrmCustomerAccessService $customers,
        private readonly CrmAssignmentAccessService $assignments,
    ) {}

    public function permission(object $actor, string $code): void
    {
        abort_unless($this->customers->can($actor, $code), 403, '没有该操作权限。');
    }

    public function applyManageable(Builder $query, object $actor): void
    {
        $this->applyManagementRange($query, $actor, 'erp_crm_opportunities');
    }

    public function applyVisible(Builder $query, object $actor): void
    {
        if ($this->all($actor)) return;
        $query->where(function ($visible) use ($actor) {
            $visible->where(fn ($managed) => $this->applyManageable($managed, $actor));
            $owners = app(CrmSalesDelegationService::class)->activeOwnerIds($actor);
            if ($owners) $visible->orWhereIn('erp_crm_opportunities.owner_legacy_id', $owners);
            $visible->orWhereExists(fn ($collaboration) => $this->collaborationQuery($collaboration, $actor));
        });
    }

    public function applyCollaborating(Builder $query, object $actor): void
    {
        $query->whereExists(fn ($collaboration) => $this->collaborationQuery($collaboration, $actor));
    }

    public function applyDelegated(Builder $query, object $actor): void
    {
        // 独立的“代班”页签在无人代班时必须返回空集。
        $query->whereIn('erp_crm_opportunities.owner_legacy_id', app(CrmSalesDelegationService::class)->activeOwnerIds($actor));
    }

    public function delegated(CrmOpportunity $opportunity, object $actor, bool $lock = false): bool
    {
        return app(CrmSalesDelegationService::class)->delegatesFor($actor, (int) $opportunity->owner_legacy_id, $lock);
    }

    public function visible(int $id, object $actor, bool $lock = false): CrmOpportunity
    {
        $query = CrmOpportunity::query();
        $this->applyVisible($query, $actor);
        if ($lock) {
            // 客户归属终身固定，统一先锁客户再锁商机，和订单、跟进汇总保持同一顺序。
            $customerId = (clone $query)->whereKey($id)->firstOrFail(['customer_id'])->customer_id;
            SalesCustomer::query()->lockForUpdate()->findOrFail($customerId);
        }
        return $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public function canManage(CrmOpportunity $opportunity, object $actor): bool
    {
        return $this->managesOwner((int) $opportunity->owner_legacy_id, (int) $opportunity->department_legacy_id, $actor);
    }

    public function preloadCollaborations(iterable $opportunities, object $actor): void
    {
        $ids = collect($opportunities)->pluck('customer_id')->filter()->unique()->all();
        if (!$ids) return;
        $rows = $this->customers->collaborations($ids, (int) $actor->legacy_id);
        foreach ($ids as $id) {
            $this->rememberRead("collaboration:{$actor->legacy_id}:$id", fn () => $rows->get($id));
        }
    }

    private function sharedActions(CrmOpportunity $opportunity, object $actor, bool $lockCollaboration): array
    {
        $load = fn () => $this->customers->collaboration((int) $opportunity->customer_id, (int) $actor->legacy_id, $lockCollaboration);
        $collaboration = $lockCollaboration ? $load()
            : $this->rememberRead("collaboration:{$actor->legacy_id}:{$opportunity->customer_id}", $load);
        $scope = $collaboration ? (json_decode($collaboration->scope, true) ?: []) : [];
        if (($scope['type'] ?? null) === 'owner_opportunity_delegation'
            && (int) $opportunity->owner_legacy_id !== (int) $collaboration->created_by_legacy_id) return [];
        $actions = $collaboration ? (json_decode($collaboration->actions, true) ?: []) : [];
        $shared = !empty($actions['view']) && in_array((int) $opportunity->id, array_map('intval', $scope['opportunity_ids'] ?? []), true);
        if (!$shared) return [];
        if ((!empty($actions['stage']) || !empty($actions['order'])) && (!$collaboration->effective_to
            || !$this->customers->can($actor, 'crm.opportunity.view') || !$this->assignments->activeSales((int) $actor->legacy_id, $lockCollaboration))) {
            unset($actions['stage'], $actions['order']);
        }
        return $actions;
    }

    public function hasOrderDelegation(CrmOpportunity $opportunity, object $actor, bool $lockCollaboration = false): bool
    {
        return $this->delegated($opportunity, $actor, $lockCollaboration)
            || ((int) $actor->legacy_id !== (int) $opportunity->owner_legacy_id && !empty($this->sharedActions($opportunity, $actor, $lockCollaboration)['order']));
    }

    public function orderCustomerContext(int $opportunityId, int $customerId, object $actor, bool $lock = false): SalesCustomer
    {
        $this->permission($actor, 'crm.opportunity.view');
        $opportunity = $this->visible($opportunityId, $actor, $lock);
        abort_unless($this->abilities($opportunity, $actor, $lock)['order'], 403, '当前商机不能新建订单。');
        abort_unless((int) $opportunity->customer_id === $customerId, 422, '来源商机与订单客户不一致。');
        return SalesCustomer::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($customerId);
    }

    public function abilities(CrmOpportunity $opportunity, object $actor, bool $lockCollaboration = false): array
    {
        $delegated = $this->delegated($opportunity, $actor, $lockCollaboration);
        $actions = $this->sharedActions($opportunity, $actor, $lockCollaboration);
        $manages = fn ($action) => $this->managesOwner((int) $opportunity->owner_legacy_id, (int) $opportunity->department_legacy_id, $actor, 'crm.opportunity.'.$action);
        $open = $opportunity->status === 'open';
        $can = fn ($action) => $this->customers->can($actor, 'crm.opportunity.'.$action);
        $abilities = [
            'view' => $can('view') && ($manages('view') || $delegated || !empty($actions['view'])),
            'edit' => $can('edit') && ($manages('edit') || $delegated) && $open,
            'stage' => $can('stage') && ($manages('stage') || $delegated || !empty($actions['stage'])) && $open,
            'lose' => $can('lose') && ($manages('lose') || $delegated) && $open && !$opportunity->won_at,
            'follow' => $can('follow') && ($manages('follow') || $delegated || !empty($actions['follow'])) && $opportunity->status !== 'lost',
            'file' => $can('file') && ($manages('file') || $delegated) && $opportunity->status !== 'lost',
            'order' => $can('order') && ($manages('order') || $delegated || !empty($actions['order'])) && $opportunity->status !== 'lost'
                && ($this->customers->can($actor, 'sales_order.create') || $this->customers->can($actor, 'sales.order.create')),
        ];
        return $abilities;
    }

    public function all(object $actor, string $permission = 'crm.opportunity.view'): bool { return $this->customers->dataScope($actor, $permission) === 'all'; }

    public function departmentUsers(object $actor, string $permission = 'crm.opportunity.view'): array { return $this->customers->dataScope($actor, $permission) === 'department' ? $this->customers->context($actor)['department_users'] : []; }

    public function managedDepartments(object $actor): array
    {
        return $this->managementDepartments[$actor->legacy_id] ??= $this->assignments->expandDepartments(DB::table('erp_department_users')
            ->where('user_legacy_id', $actor->legacy_id)->where('is_principal', true)->pluck('department_legacy_id')->all());
    }

    public function managesOwner(int $owner, ?int $department, object $actor, string $permission = 'crm.opportunity.view'): bool
    {
        return $owner === (int) $actor->legacy_id || $this->all($actor, $permission) || in_array($owner, $this->departmentUsers($actor, $permission), true)
            || ($this->customers->dataScope($actor, $permission) === 'department' && $department && in_array($department, $this->managedDepartments($actor), true));
    }

    public function applyManagementRange(Builder $query, object $actor, string $table, string $permission = 'crm.opportunity.view'): void
    {
        if ($this->all($actor, $permission)) return;
        $users = $this->departmentUsers($actor, $permission);
        $departments = $this->customers->dataScope($actor, $permission) === 'department' ? $this->managedDepartments($actor) : [];
        $query->where(function ($q) use ($actor, $table, $users, $departments) {
            $q->where($table.'.owner_legacy_id', $actor->legacy_id);
            if ($users) $q->orWhereIn($table.'.owner_legacy_id', $users);
            if ($departments) $q->orWhereIn($table.'.department_legacy_id', $departments);
        });
    }

    private function collaborationQuery($query, object $actor)
    {
        return $query->from('erp_crm_customer_collaborators as c')->whereColumn('c.customer_id', 'erp_crm_opportunities.customer_id')
            ->where('c.user_legacy_id', $actor->legacy_id)->where('c.status', 'active')->where('c.actions->view', true)
            ->where(fn ($type) => $type->whereNull('c.scope->type')->orWhere('c.scope->type', '!=', 'owner_opportunity_delegation')
                ->orWhere(fn ($own) => $own->whereColumn('c.created_by_legacy_id', 'erp_crm_opportunities.owner_legacy_id')
                    ->whereExists(fn ($customer) => $customer->from('erp_sales_customers as grant_customer')->whereColumn('grant_customer.id', 'c.customer_id')
                        ->whereColumn('grant_customer.owner_legacy_id', 'c.created_by_legacy_id'))))
            ->where('c.effective_from', '<=', now()->toDateString())->where(fn ($q) => $q->whereNull('c.effective_to')->orWhere('c.effective_to', '>=', now()->toDateString()))
            ->whereRaw("JSON_CONTAINS(c.scope, CAST(erp_crm_opportunities.id AS JSON), '$.opportunity_ids')");
    }
}
