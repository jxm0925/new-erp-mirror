<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\ItemMaterialPolicy;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class MaterialPolicyApplicationService
{
    private const SNAPSHOT_KEYS = [
        'template_code', 'is_stock_managed', 'inventory_management_mode',
        'requires_custodian', 'is_returnable', 'requires_capitalization',
        'serial_tracking_mode', 'production_execution_mode', 'serial_generation_stage',
        'serial_generation_routing_operation_id', 'post_purchase_action',
        'consumption_confirmation_mode', 'future_route', 'future_bearer_type',
    ];

    private const ROUTE_SETTINGS = [
        'inventory' => [true, 'standard', 'inventory_receipt', 'none'],
        'expense' => [true, 'standard', 'issue_confirmation', 'issue'],
        'asset' => [false, 'none', 'asset_acceptance', 'asset_acceptance'],
        'direct_expense' => [false, 'none', 'expense_confirmation', 'none'],
    ];

    public function saveDraft(Item $item, array $attributes, ?int $operatorLegacyId): ItemMaterialPolicy
    {
        return DB::transaction(function () use ($item, $attributes, $operatorLegacyId) {
            $lockedItem = Item::query()->lockForUpdate()->findOrFail($item->id);
            $this->assertConsistent($attributes, $lockedItem);

            $draft = $this->lockedDraft($lockedItem->id);

            $payload = $this->payload($attributes, $operatorLegacyId);
            if ($draft) {
                unset($payload['created_by_legacy_id']);
                $draft->update($payload);
                return $draft->fresh();
            }

            return ItemMaterialPolicy::create($payload + [
                'item_id' => $lockedItem->id,
                // 唯一键也覆盖历史行。旧系统可能已归档 V0，不能再把 0 当成可反复占用的草稿位。
                'version_no' => $this->nextVersion($lockedItem->id),
                'status' => 'draft',
            ]);
        });
    }

    public function activate(Item $item, array $attributes, ?int $operatorLegacyId): ItemMaterialPolicy
    {
        return DB::transaction(function () use ($item, $attributes, $operatorLegacyId) {
            $lockedItem = Item::query()->lockForUpdate()->findOrFail($item->id);
            $this->assertConsistent($attributes, $lockedItem);

            $current = ItemMaterialPolicy::query()
                ->where('item_id', $lockedItem->id)->where('status', 'active')
                ->lockForUpdate()->latest('effective_at')->first();
            $draft = $this->lockedDraft($lockedItem->id);

            // 仅修改物料基础资料时复用生效策略，避免制造无意义版本。
            if ($current && blank($attributes['change_reason'] ?? null)) {
                $keys = [...self::SNAPSHOT_KEYS, 'remark'];
                $incoming = new ItemMaterialPolicy(array_replace([
                    'template_code' => null,
                    'production_execution_mode' => 'unit',
                    'serial_generation_stage' => 'before_finished_goods_posting',
                    'serial_generation_routing_operation_id' => null,
                    'remark' => null,
                ], Arr::only($attributes, $keys)));
                if ($incoming->only($keys) === $current->only($keys)) {
                    // 保留草稿快照，但不能让已结束的草稿在下次打开时覆盖生效策略。
                    $draft?->update(['status' => 'historical', 'expired_at' => now()]);
                    $this->syncOperationalItemAttributes($lockedItem, $current);
                    return $current;
                }
            }

            abort_if($current && blank($attributes['change_reason'] ?? null), 422, '已存在生效策略，启用新版本必须填写变更原因。');
            $now = now();
            if ($current) $current->update(['status' => 'historical', 'expired_at' => $now]);

            // 在同一物料行锁内原位发布草稿，保留创建人。旧版 V0 草稿发布时才改用新版本号，
            // 历史版本（包括已归档 V0）不改号、不覆盖。直接发布时也使用相同的分配规则。
            $policy = $draft ?? new ItemMaterialPolicy();
            $payload = $this->payload($attributes, $operatorLegacyId);
            if ($draft) unset($payload['created_by_legacy_id']);
            $policy->fill($payload + [
                'item_id' => $lockedItem->id,
                'version_no' => $draft?->version_no ?: $this->nextVersion($lockedItem->id),
                'status' => 'active',
                'enabled_by_legacy_id' => $operatorLegacyId,
                'effective_at' => $now,
                'expired_at' => null,
            ])->save();

            $this->syncOperationalItemAttributes($lockedItem, $policy);
            return $policy->fresh();
        });
    }

    public function current(Item $item): array
    {
        return [
            'active' => $item->activeMaterialPolicy()->first(),
            'draft' => $item->materialPolicies()->where('status', 'draft')->first(),
        ];
    }

    private function payload(array $attributes, ?int $operatorLegacyId): array
    {
        $parameters = Arr::only($attributes, self::SNAPSHOT_KEYS);
        return $parameters + [
            'parameter_snapshot' => $parameters,
            'change_reason' => $attributes['change_reason'] ?? null,
            'remark' => $attributes['remark'] ?? null,
            'created_by_legacy_id' => $operatorLegacyId,
        ];
    }

    private function lockedDraft(int $itemId): ?ItemMaterialPolicy
    {
        return ItemMaterialPolicy::query()->where('item_id', $itemId)->where('status', 'draft')
            ->latest('id')->lockForUpdate()->first();
    }

    private function nextVersion(int $itemId): int
    {
        // 集成保存的外层事务可能已有一致性读快照，等待物料锁后必须读取最新已提交的版本号。
        $latest = ItemMaterialPolicy::query()->where('item_id', $itemId)
            ->orderByDesc('version_no')->lockForUpdate()->value('version_no');
        return (int) $latest + 1;
    }

    private function syncOperationalItemAttributes(Item $item, ItemMaterialPolicy $policy): void
    {
        if ($policy->serial_tracking_mode === 'none') {
            $hasSerialHistory = DB::table('erp_inventory_serials')->where('item_id', $item->id)->exists();
            abort_if($hasSerialHistory, 422, '该物料已存在单件追溯档案，策略不能改为无需逐件编号。');
        }

        $item->update([
            'is_stock_item' => $policy->is_stock_managed,
            'is_serial_managed' => $policy->serial_tracking_mode !== 'none',
            'serial_tracking_mode' => $policy->serial_tracking_mode,
            'production_execution_mode' => $policy->production_execution_mode ?: 'unit',
            'serial_generation_stage' => $policy->serial_generation_stage ?: 'before_finished_goods_posting',
            'serial_generation_routing_operation_id' => $policy->serial_generation_routing_operation_id,
        ]);
    }

    private function assertConsistent(array &$attributes, Item $item): void
    {
        // 新建和升格使用相同默认值，避免省略可选字段时沿用旧草稿的策略，造成快照与生效行不一致。
        $attributes += ['template_code' => null, 'production_execution_mode' => 'unit'];
        $stockManaged = (bool) $attributes['is_stock_managed'];
        $route = (string) $attributes['future_route'];
        $action = (string) $attributes['post_purchase_action'];
        $executionMode = (string) ($attributes['production_execution_mode'] ?? 'unit');

        if ($item->managementScope() === 'office') {
            abort_unless(in_array((string) $attributes['future_bearer_type'], ['company', 'department', 'employee'], true), 422, '办公物资的承担主体只能选择公司、部门或员工。');
            abort_unless(isset(self::ROUTE_SETTINGS[$route]) && in_array($action, ['inventory_receipt', 'issue_confirmation', 'asset_acceptance', 'expense_confirmation'], true), 422, '办公物资不能选择工单成本或销售直记成本。');
        }

        abort_unless(in_array($executionMode, ['unit', 'quantity'], true), 422, '生产执行模式只能选择逐件生产或按数量生产。');
        // 序列号统一在工单下达（自制）或到货（外购）时生成，生成时机字段已停用，只保留默认值。
        $attributes['serial_generation_stage'] = 'before_finished_goods_posting';
        $attributes['serial_generation_routing_operation_id'] = null;

        abort_if($stockManaged && !in_array($route, ['inventory', 'expense'], true), 422, '库存管理物资当前只能选择库存或库存后领用费用意图。');
        abort_if(!$stockManaged && $route === 'inventory', 422, '非库存管理物资不能选择库存处理意图。');
        abort_if($stockManaged && !in_array($action, ['inventory_receipt', 'issue_confirmation'], true), 422, '库存管理物资的采购后处理必须进入库存或领用确认。');
        if (isset(self::ROUTE_SETTINGS[$route])) {
            [$expectedStock, $expectedMode, $expectedAction, $expectedConfirmation] = self::ROUTE_SETTINGS[$route];
            abort_if($stockManaged !== $expectedStock
                || (string) $attributes['inventory_management_mode'] !== $expectedMode
                || $action !== $expectedAction
                || (string) $attributes['consumption_confirmation_mode'] !== $expectedConfirmation,
                422, '库存管理、采购后处理和确认方式必须与所选处理意图一致。');
        }
        abort_if($route === 'direct_expense' && $stockManaged, 422, '直接非库存处理不能启用库存管理。');
        abort_if($route === 'direct_expense' && $action !== 'expense_confirmation', 422, '直接非库存处理的采购后处理必须为费用确认。');
        abort_if($route === 'direct_expense' && (string) $attributes['consumption_confirmation_mode'] !== 'none', 422, '直接非库存处理不应进入库存领用确认。');
        abort_if($route === 'asset' && $stockManaged, 422, '固定资产待验收不能启用库存管理。');
        abort_if($route === 'asset' && $action !== 'asset_acceptance', 422, '固定资产待验收的采购后处理必须为资产验收。');
        abort_if((bool) $attributes['is_returnable'] && !(bool) $attributes['requires_custodian'], 422, '可归还物资必须同时启用责任人管理。');
        abort_if((bool) $attributes['requires_capitalization'] && $route !== 'asset', 422, '需要资产化的物资必须选择资产处理意图。');
    }
}
