<?php

namespace App\Services\Erp;

use App\Events\InventoryAlertChanged;
use App\Models\Erp\InventoryAlert;
use App\Models\Erp\InventoryAlertHistory;
use App\Models\Erp\InventoryAlertPolicy;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\Item;
use App\Models\Erp\PurchaseRequest;
use App\Models\Erp\PurchaseRequestItem;
use App\Services\Erp\Notification\ErpNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** The sole inventory warning authority. It consumes the existing availability service, never a parallel quantity formula. */
class InventoryAlertApplicationService
{
    public function __construct(
        private readonly InventoryAvailabilityService $availability,
        private readonly ErpNotificationService $notifications,
    ) {}

    public function policyConfiguration(int $itemId): array
    {
        // 正式规则仍供余额页等单条入口读取。编辑器按作用域叠加未发布草稿，
        // 已在草稿删除的仓库也必须保留原 ID，重开后发布才能停用对应的正式行。
        $rows = InventoryAlertPolicy::query()->with('warehouse')->where('item_id', $itemId)
            ->where('status', '!=', 'removed')->orderByDesc('warehouse_id')->get()
            ->filter(fn ($row) => $row->warehouse_id || in_array($row->scope_key, ['company', 'draft:company'], true));
        [$drafts, $saved] = $rows->partition(fn ($row) => str_starts_with($row->scope_key, 'draft:'));
        $editing = $saved->keyBy('scope_key')->toBase()->replace(
            $drafts->keyBy(fn ($row) => substr($row->scope_key, strlen('draft:')))->all()
        )->reject(fn ($row) => $row->status === 'draft_removed')->map(fn ($row) => [
            ...$row->only(['warehouse_id', 'warehouse', 'min_stock', 'safety_stock', 'max_stock', 'suggested_replenishment_qty']),
            'enabled' => str_starts_with($row->scope_key, 'draft:')
                ? $row->status === 'draft'
                : $row->status === 'active' && $row->is_enabled,
        ]);

        return [
            'policies' => $saved->whereIn('status', ['active', 'disabled'])->values(),
            'editor' => [
                'has_draft' => $drafts->isNotEmpty() || $saved->contains('status', 'draft'),
                'warehouse_ids' => $rows->pluck('warehouse_id')->filter()->unique()->values(),
                'company' => $editing->get('company'),
                'overrides' => $editing->whereNotNull('warehouse_id')->values(),
            ],
        ];
    }

    public function savePolicyBatch(int $itemId, array $data, ?int $operatorId): array
    {
        return DB::transaction(function () use ($itemId, $data, $operatorId) {
            $this->lockStockItem($itemId);
            // 首层只校验结构。Laravel 的 validated() 会剔除未在本层列出的嵌套阈值和开关，
            // 所以保留原始行逐条校验，落库只写 storePolicy 明确列出的字段。
            Validator::make($data, [
                'company' => 'present|array', 'company.warehouse_id' => 'prohibited',
                'overrides' => 'present|array', 'overrides.*' => 'required|array',
                'overrides.*.warehouse_id' => 'required|integer|min:1|distinct|exists:erp_warehouses,id',
                'removed_warehouse_ids' => 'sometimes|array',
                'removed_warehouse_ids.*' => 'required|integer|min:1|distinct|exists:erp_warehouses,id',
                'activate' => 'required|boolean',
            ])->validate();
            $activate = (bool) $data['activate'];
            $removed = array_map('intval', $data['removed_warehouse_ids'] ?? []);
            if (array_intersect($removed, array_map('intval', array_column($data['overrides'], 'warehouse_id')))) {
                throw ValidationException::withMessages(['removed_warehouse_ids' => '同一仓库不能同时保存和删除覆盖规则。']);
            }
            foreach ($data['overrides'] as $index => $row) {
                if (!array_key_exists('enabled', $row)) {
                    $existing = InventoryAlertPolicy::query()->where('item_id', $itemId)
                        ->where('scope_key', 'warehouse:'.(int) $row['warehouse_id'])->lockForUpdate()->first();
                    $data['overrides'][$index]['enabled'] = $existing?->is_enabled ?? true;
                }
            }
            foreach (['company' => [$data['company']], 'overrides' => $data['overrides']] as $scope => $rows) {
                foreach ($rows as $index => $row) {
                    $required = $activate && ($row['enabled'] ?? true) ? 'required' : 'nullable';
                    $prefix = $scope === 'company' ? 'company' : 'overrides.'.$index;
                    $validator = Validator::make($row, [
                        'enabled' => 'sometimes|boolean',
                        'min_stock' => $required.'|numeric|min:0', 'safety_stock' => $required.'|numeric|min:0',
                        'max_stock' => 'nullable|numeric|min:0', 'suggested_replenishment_qty' => $required.'|numeric|min:0',
                    ]);
                    try {
                        $validator->validate();
                        $this->validateThresholds($row);
                    } catch (ValidationException $error) {
                        $messages = [];
                        foreach ($error->errors() as $field => $errors) $messages[$prefix.'.'.$field] = $errors;
                        throw ValidationException::withMessages($messages);
                    }
                }
            }
            $company = $this->storePolicy($itemId, null, $data['company'], $operatorId, $activate);
            $overrides = [];
            foreach ($data['overrides'] as $row) {
                $overrides[] = $this->storePolicy($itemId, (int) $row['warehouse_id'], $row, $operatorId, $activate);
            }
            $retired = [];
            foreach ($removed as $warehouseId) {
                if ($activate) {
                    $retired[] = $this->retirePolicy($itemId, $warehouseId, $operatorId, 'removed');
                } else {
                    $this->storePolicy($itemId, $warehouseId, [], $operatorId, false, true);
                }
            }
            // 只有发布才重算，且必须等全部作用域切换完毕，防止中间状态生成错误的告警历史和广播。
            if ($activate) {
                foreach (array_filter([$company, ...$overrides, ...$retired]) as $policy) {
                    $this->refreshPolicyAlerts($policy);
                }
            }
            return ['company' => $company, 'overrides' => $overrides];
        }, 5);
    }

    private function lockStockItem(int $itemId): void
    {
        $item = Item::query()->lockForUpdate()->findOrFail($itemId);
        if (!(bool) $item->is_stock_item) {
            throw ValidationException::withMessages(['item_id' => '只有库存管理 Item 可以启用库存预警。']);
        }
    }

    public function savePolicy(int $itemId, array $data, ?int $operatorId, bool $activate = false): InventoryAlertPolicy
    {
        return DB::transaction(function () use ($itemId, $data, $operatorId, $activate) {
            $this->lockStockItem($itemId);
            $warehouseId = isset($data['warehouse_id']) && $data['warehouse_id'] !== '' ? (int) $data['warehouse_id'] : null;
            $this->validateThresholds($data);
            $policy = $this->storePolicy($itemId, $warehouseId, $data, $operatorId, $activate);
            if ($activate) $this->refreshPolicyAlerts($policy);
            return $policy->fresh(['item.unit', 'warehouse']);
        }, 5);
    }

    private function storePolicy(int $itemId, ?int $warehouseId, array $data, ?int $operatorId, bool $activate, bool $pendingRemoval = false): InventoryAlertPolicy
    {
        // (item_id, scope_key) 唯一。草稿另占 draft: 前缀行，永远不启用，
        // 状态仅表达发布时的启停/删除意图，不改正式规则 ID 和历史预警引用。
        $key = $warehouseId ? 'warehouse:'.$warehouseId : 'company';
        $policy = InventoryAlertPolicy::query()->lockForUpdate()->firstOrNew([
            'item_id' => $itemId, 'scope_key' => $activate ? $key : 'draft:'.$key,
        ]);
        $enabled = (bool) ($data['enabled'] ?? true);
        $draftStatus = $pendingRemoval ? 'draft_removed' : ($enabled ? 'draft' : 'draft_disabled');
        $policy->fill([
            'warehouse_id' => $warehouseId,
            'status' => $activate ? ($enabled ? 'active' : 'disabled') : $draftStatus,
            'is_enabled' => $activate && $enabled,
            'min_stock' => $data['min_stock'] ?? null,
            'safety_stock' => $data['safety_stock'] ?? null,
            'max_stock' => $data['max_stock'] ?? null,
            'suggested_replenishment_qty' => $data['suggested_replenishment_qty'] ?? null,
            'created_by_legacy_id' => $policy->exists ? $policy->created_by_legacy_id : $operatorId,
            'enabled_by_legacy_id' => $activate ? $operatorId : null,
            'effective_at' => $activate && $enabled ? now() : $policy->effective_at,
        ])->save();
        if ($activate) $this->clearDraft($itemId, $key);
        return $policy;
    }

    private function clearDraft(int $itemId, string $key): void
    {
        InventoryAlertPolicy::query()->where('item_id', $itemId)->where('scope_key', 'draft:'.$key)->delete();
    }

    public function recalculateForItemWarehouse(int $itemId, int $warehouseId, string $reason = 'inventory_change'): ?InventoryAlert
    {
        $policy = $this->activePolicyFor($itemId, $warehouseId);
        if (!$policy) return null;
        return $this->recalculateForPolicy($policy, $reason, $warehouseId);
    }

    /** Explicit maintenance entry for persisted alerts created before a rule correction. */
    public function recalculateActivePolicies(?int $itemId = null, ?int $warehouseId = null): int
    {
        $processed = 0;
        InventoryAlertPolicy::query()
            ->where('status', 'active')->where('is_enabled', true)
            ->when($itemId, fn ($query) => $query->where('item_id', $itemId))
            ->orderBy('id')
            ->chunkById(100, function ($policies) use (&$processed, $warehouseId) {
                foreach ($policies as $policy) {
                    DB::transaction(function () use ($policy, $warehouseId, &$processed) {
                        $locked = InventoryAlertPolicy::query()->lockForUpdate()->findOrFail($policy->id);
                        $this->recalculateForPolicy($locked, 'manual_recalculate', $warehouseId);
                        $processed++;
                    }, 5);
                }
            });

        return $processed;
    }

    /** Disable only the selected company/warehouse scope; history stays auditable. */
    public function disablePolicy(int $itemId, ?int $warehouseId, ?int $operatorId): ?InventoryAlertPolicy
    {
        return DB::transaction(function () use ($itemId, $warehouseId, $operatorId) {
            Item::query()->lockForUpdate()->findOrFail($itemId);
            $policy = $this->retirePolicy($itemId, $warehouseId, $operatorId, 'disabled');
            if ($policy) $this->refreshPolicyAlerts($policy);
            return $policy?->fresh(['item.unit', 'warehouse']);
        }, 5);
    }

    private function retirePolicy(int $itemId, ?int $warehouseId, ?int $operatorId, string $status): ?InventoryAlertPolicy
    {
        $key = $warehouseId ? 'warehouse:'.$warehouseId : 'company';
        $policy = InventoryAlertPolicy::query()->where('item_id', $itemId)->where('scope_key', $key)
            ->where('status', '!=', 'removed')->lockForUpdate()->first();
        $this->clearDraft($itemId, $key);
        $policy?->update(['status' => $status, 'is_enabled' => false, 'enabled_by_legacy_id' => $operatorId]);
        return $policy;
    }

    private function refreshPolicyAlerts(InventoryAlertPolicy $policy): void
    {
        if (in_array($policy->status, ['disabled', 'removed'], true)) {
            foreach (InventoryAlert::query()->where('policy_id', $policy->id)->lockForUpdate()->get() as $alert) {
                $fallback = $this->activePolicyFor((int) $policy->item_id, (int) $alert->warehouse_id);
                if ($fallback) $this->recalculateForPolicy($fallback, 'policy_scope_fallback', (int) $alert->warehouse_id);
                else $this->resolveAlert($alert, 'policy_scope_disabled');
            }
        } elseif ($policy->status === 'active') {
            $this->recalculateForPolicy($policy, 'policy_enabled');
        }
    }

    public function recalculateForPolicy(InventoryAlertPolicy $policy, string $reason, ?int $forceWarehouseId = null): ?InventoryAlert
    {
        if ($policy->status !== 'active' || !$policy->is_enabled) return null;
        if ($forceWarehouseId && $policy->warehouse_id && $forceWarehouseId !== (int) $policy->warehouse_id) return null;
        $warehouseIds = $forceWarehouseId ? [$forceWarehouseId] : ($policy->warehouse_id ? [$policy->warehouse_id] : $this->warehousesForItem((int) $policy->item_id));
        $latest = null;
        foreach ($warehouseIds as $warehouseId) {
            // 公司规则重算仍须尊重既有仓库覆盖，不能把未随本批提交的覆盖规则冲掉。
            $effective = $policy->warehouse_id ? $policy : ($this->activePolicyFor((int) $policy->item_id, (int) $warehouseId) ?? $policy);
            $latest = $this->recalculate($effective, (int) $warehouseId, $reason);
        }
        return $latest;
    }

    public function activePolicyFor(int $itemId, int $warehouseId): ?InventoryAlertPolicy
    {
        return InventoryAlertPolicy::query()->where('item_id', $itemId)->where('status', 'active')->where('is_enabled', true)
            ->whereIn('scope_key', ['warehouse:'.$warehouseId, 'company'])
            ->orderByRaw("CASE WHEN scope_key = ? THEN 0 ELSE 1 END", ['warehouse:'.$warehouseId])
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->first();
    }

    public function unreadForUser(?int $userId, int $perPage = 10)
    {
        return InventoryAlert::query()->with(['item:id,item_code,item_name,unit_id', 'warehouse:id,warehouse_name'])
            ->where('is_read', false)
            ->orderByDesc('last_changed_at')->paginate(min(max($perPage, 1), 100));
    }

    /**
     * The single alert-state semantic used by recalculation, detail read models
     * and realtime consumers.  Safety stock is inclusive by decision: an
     * available quantity equal to safety stock is still a warning, not normal.
     */
    public function evaluateState(float $available, ?float $minStock, ?float $safetyStock, ?float $maxStock): array
    {
        if ($available <= 0.0000001) {
            return ['status' => 'out_of_stock', 'severity' => 'critical', 'basis' => 'available_lte_zero'];
        }
        if ($maxStock !== null && $available > (float) $maxStock) {
            return ['status' => 'over_stock', 'severity' => 'info', 'basis' => 'available_gt_max'];
        }
        if ($minStock !== null && $available <= (float) $minStock) {
            return ['status' => 'low_stock', 'severity' => 'critical', 'basis' => 'available_lte_min'];
        }
        if ($safetyStock !== null && $available <= (float) $safetyStock) {
            return ['status' => 'low_stock', 'severity' => 'warning', 'basis' => 'available_lte_safety'];
        }

        return ['status' => 'normal', 'severity' => 'normal', 'basis' => 'available_gt_safety'];
    }

    /** Provides the same evaluated result to every read surface without writing during GET. */
    public function presentationFor(InventoryAlert $alert): array
    {
        // 无可回退规则时停用即解除，不能用历史阈值重新推断为仍在告警。
        if (!$alert->is_active && !$alert->policy?->is_enabled) {
            return ['status' => 'normal', 'severity' => 'normal', 'basis' => 'policy_scope_disabled'];
        }
        return $this->evaluateState(
            (float) $alert->available_qty,
            $alert->min_stock_snapshot === null ? null : (float) $alert->min_stock_snapshot,
            $alert->safety_stock_snapshot === null ? null : (float) $alert->safety_stock_snapshot,
            $alert->max_stock_snapshot === null ? null : (float) $alert->max_stock_snapshot,
        );
    }

    /** Reinterprets a persisted history fact with the threshold snapshot that governed it. */
    public function presentationForHistory(InventoryAlertHistory $history, InventoryAlert $alert): array
    {
        if ($history->change_reason === 'policy_scope_disabled' && $history->new_status === 'normal') {
            return ['status' => 'normal', 'severity' => 'normal', 'basis' => 'policy_scope_disabled'];
        }
        $thresholds = $history->threshold_snapshot ?: [
            'min_stock' => $alert->min_stock_snapshot,
            'safety_stock' => $alert->safety_stock_snapshot,
            'max_stock' => $alert->max_stock_snapshot,
        ];
        $facts = $history->quantity_snapshot ?: [];

        return $this->evaluateState(
            (float) ($facts['available'] ?? $alert->available_qty),
            $thresholds['min_stock'] === null ? null : (float) $thresholds['min_stock'],
            $thresholds['safety_stock'] === null ? null : (float) $thresholds['safety_stock'],
            $thresholds['max_stock'] === null ? null : (float) $thresholds['max_stock'],
        );
    }

    public function markRead(int $alertId): InventoryAlert
    {
        return DB::transaction(function () use ($alertId) {
            $alert = InventoryAlert::query()->lockForUpdate()->findOrFail($alertId);
            if (!$alert->is_read) $alert->update(['is_read' => true, 'read_at' => now()]);
            return $alert->fresh();
        }, 5);
    }

    /** Creates only a draft purchase request; source_alert is persisted to prevent repeat-click duplicates. */
    public function createPurchaseRequestFromAlert(int $alertId, ?int $operatorId): PurchaseRequest
    {
        return DB::transaction(function () use ($alertId, $operatorId) {
            $alert = InventoryAlert::query()->with('item')->lockForUpdate()->findOrFail($alertId);
            if (!$alert->is_active) throw ValidationException::withMessages(['alert' => '该预警已解除，不能再生成采购需求。']);
            $item = Item::query()->lockForUpdate()->findOrFail($alert->item_id);
            $scope = app(PurchaseManagementScopeService::class)->resolveDocumentScope([['item_id' => $item->id]]);
            app(WarehouseManagementScopeService::class)->assertWarehouseItem($item, (int) $alert->warehouse_id, 'warehouse_id', $scope);
            if ($alert->purchase_request_id) {
                $linked = PurchaseRequest::query()->with(['items.item', 'items.unit', 'items.warehouse'])->lockForUpdate()->find($alert->purchase_request_id);
                if ($linked) { app(PurchaseManagementScopeService::class)->assertDocumentScope($linked); return $linked; }
                // 已软删除的需求保留历史；仍在生效的预警允许再次生成新需求，不恢复旧单。
            }
            $exists = PurchaseRequest::query()->where('source_type', 'inventory_alert')->where('source_id', (string) $alert->id)
                ->whereNotIn('request_status', ['cancelled', 'closed'])->lockForUpdate()->first();
            if ($exists) { app(PurchaseManagementScopeService::class)->assertDocumentScope($exists); $alert->update(['purchase_request_id' => $exists->id]); return $exists; }
            $qty = max(0.000001, (float) ($alert->suggested_replenishment_qty_snapshot ?: 0));
            $request = PurchaseRequest::query()->create([
                'management_scope' => $scope,
                'request_no' => app(DocumentNumberService::class)->next('purchase_request', 'PRQ'), 'request_date' => now()->toDateString(),
                'source_type' => 'inventory_alert', 'source_id' => (string) $alert->id, 'source_no' => 'ALERT-'.$alert->id,
                'request_status' => 'draft', 'status' => 'draft', 'data_source' => 'manual', 'item_id' => $item->id,
                'request_qty' => $qty, 'planned_qty' => 0, 'required_date' => now()->toDateString(),
                'requester' => $operatorId ? '用户#'.$operatorId : null, 'remark' => '由库存预警 #'.$alert->id.' 生成，目标仓库：'.$alert->warehouse_id,
            ]);
            PurchaseRequestItem::query()->create([
                'request_id' => $request->id, 'item_id' => $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name,
                'unit_id' => $item->unit_id, 'request_qty' => $qty, 'converted_qty' => 0, 'remaining_qty' => $qty,
                'expected_date' => now()->toDateString(), 'warehouse_id' => $alert->warehouse_id, 'priority' => $alert->severity === 'critical' ? 'urgent' : 'high',
                'line_status' => 'open', 'data_source' => 'manual', 'remark' => '库存预警来源 #'.$alert->id,
                ...app(MaterialPolicySnapshotService::class)->fromItem($item),
            ]);
            $alert->update(['purchase_request_id' => $request->id]);
            return $request->fresh(['items.item', 'items.unit', 'items.warehouse']);
        }, 5);
    }

    private function recalculate(InventoryAlertPolicy $policy, int $warehouseId, string $reason): InventoryAlert
    {
        $balances = InventoryBalance::query()->where('item_id', $policy->item_id)->where('warehouse_id', $warehouseId)->get();
        $onHand = (float) $balances->sum('quantity_on_hand');
        $locked = (float) $balances->sum('quantity_locked');
        $defective = (float) $balances->sum('quantity_defective');
        $pending = (float) $balances->sum('quantity_pending');
        // Reuse the existing per-balance availability boundary. This protects against stale quantity_available values.
        $available = (float) $balances->sum(fn (InventoryBalance $balance) => $this->availability->availableForOutbound($balance));
        $state = $this->stateFor($available, $policy);
        $alert = InventoryAlert::query()->lockForUpdate()->firstOrNew(['item_id' => $policy->item_id, 'warehouse_id' => $warehouseId]);
        $oldStatus = $alert->exists ? $alert->alert_status : null;
        $oldSeverity = $alert->exists ? $alert->severity : null;
        $changed = !$alert->exists || $oldStatus !== $state['status'] || $oldSeverity !== $state['severity'];
        $wasActive = (bool) ($alert->is_active ?? false);

        $alert->fill([
            'policy_id' => $policy->id, 'alert_status' => $state['status'], 'severity' => $state['severity'],
            'is_active' => $state['status'] !== 'normal', 'quantity_on_hand' => $onHand, 'quantity_locked' => $locked,
            'quantity_reserved' => $locked, 'quantity_defective' => $defective, 'available_qty' => $available,
            'min_stock_snapshot' => $policy->min_stock, 'safety_stock_snapshot' => $policy->safety_stock,
            'max_stock_snapshot' => $policy->max_stock, 'suggested_replenishment_qty_snapshot' => $policy->suggested_replenishment_qty,
            'first_triggered_at' => $state['status'] !== 'normal' ? ($alert->first_triggered_at ?: now()) : $alert->first_triggered_at,
            'last_changed_at' => $changed ? now() : $alert->last_changed_at,
            'resolved_at' => $state['status'] === 'normal' && $wasActive ? now() : ($state['status'] !== 'normal' ? null : $alert->resolved_at),
            'is_read' => $changed ? false : $alert->is_read, 'read_at' => $changed ? null : $alert->read_at,
        ])->save();

        if ($changed) {
            InventoryAlertHistory::query()->create([
                'alert_id' => $alert->id, 'old_status' => $oldStatus, 'new_status' => $state['status'],
                'old_severity' => $oldSeverity, 'new_severity' => $state['severity'], 'change_reason' => $reason,
                'quantity_snapshot' => compact('onHand', 'locked', 'defective', 'pending', 'available'),
                'threshold_snapshot' => $this->thresholdSnapshot($policy), 'occurred_at' => now(),
            ]);
            $this->notifications->broadcastAfterCommit(new InventoryAlertChanged($alert->fresh(['item', 'warehouse'])));
        }
        return $alert;
    }

    private function stateFor(float $available, InventoryAlertPolicy $policy): array
    {
        return $this->evaluateState(
            $available,
            $policy->min_stock === null ? null : (float) $policy->min_stock,
            $policy->safety_stock === null ? null : (float) $policy->safety_stock,
            $policy->max_stock === null ? null : (float) $policy->max_stock,
        );
    }

    private function resolveAlert(InventoryAlert $alert, string $reason): void
    {
        if (!$alert->is_active && $alert->alert_status === 'normal') return;
        $oldStatus = $alert->alert_status;
        $oldSeverity = $alert->severity;
        $alert->update(['alert_status' => 'normal', 'severity' => 'normal', 'is_active' => false, 'last_changed_at' => now(), 'resolved_at' => now(), 'is_read' => false, 'read_at' => null]);
        InventoryAlertHistory::query()->create(['alert_id' => $alert->id, 'old_status' => $oldStatus, 'new_status' => 'normal', 'old_severity' => $oldSeverity, 'new_severity' => 'normal', 'change_reason' => $reason, 'quantity_snapshot' => ['available' => (float) $alert->available_qty], 'threshold_snapshot' => ['min_stock' => $alert->min_stock_snapshot, 'safety_stock' => $alert->safety_stock_snapshot, 'max_stock' => $alert->max_stock_snapshot], 'occurred_at' => now()]);
        $this->notifications->broadcastAfterCommit(new InventoryAlertChanged($alert->fresh(['item', 'warehouse'])));
    }

    private function thresholdSnapshot(InventoryAlertPolicy $policy): array
    {
        return ['min_stock' => $policy->min_stock, 'safety_stock' => $policy->safety_stock, 'max_stock' => $policy->max_stock];
    }

    private function warehousesForItem(int $itemId): array
    {
        // A zero-balance warehouse can have no remaining balance row. Keep its persisted
        // alert scope in the evaluation set so re-enabling a rule cannot leave stale state.
        return InventoryBalance::query()->where('item_id', $itemId)->distinct()->pluck('warehouse_id')
            ->merge(InventoryAlert::query()->where('item_id', $itemId)->distinct()->pluck('warehouse_id'))
            ->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    private function validateThresholds(array $data): void
    {
        foreach (['min_stock', 'safety_stock', 'max_stock', 'suggested_replenishment_qty'] as $field) {
            if (isset($data[$field]) && (float) $data[$field] < 0) throw ValidationException::withMessages([$field => '库存阈值不能小于 0。']);
        }
        $min = isset($data['min_stock']) ? (float) $data['min_stock'] : null;
        $safe = isset($data['safety_stock']) ? (float) $data['safety_stock'] : null;
        $max = isset($data['max_stock']) ? (float) $data['max_stock'] : null;
        if ($min !== null && $safe !== null && $min > $safe) throw ValidationException::withMessages(['safety_stock' => '安全库存必须大于或等于最低库存。']);
        if ($safe !== null && $max !== null && $safe > $max) throw ValidationException::withMessages(['max_stock' => '最高库存必须大于或等于安全库存。']);
    }
}
