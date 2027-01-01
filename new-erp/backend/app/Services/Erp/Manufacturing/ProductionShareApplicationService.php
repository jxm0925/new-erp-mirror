<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ProductionPerformanceCalculator;
use App\Services\Erp\ProductionPerformanceRateResolver;
use Illuminate\Support\Facades\DB;

/** 全厂策略和分摊覆盖按范围独立校验版本，调整及确认均锁销售订单后重新计算。 */
final class ProductionShareApplicationService
{
    private const RULE_PERMISSIONS = ['production.performance.edit', 'production.performance.manage'];
    private const ADJUST_PERMISSION = 'production.performance_stats.adjust';
    private const MASTER_TABLES = ['stage' => 'erp_production_stages', 'operation' => 'erp_production_operations'];

    public function __construct(private readonly ProductionPerformanceCalculator $calc, private readonly AuthContextService $auth) {}

    public function rule(?object $actor = null): array
    {
        $rules = app(ProductionShareResolver::class)->rules();
        $rule = $rules['global'] ?? null;
        $amounts = $actor && $this->canViewAmounts($actor);
        if ($rule && ! $amounts) $rule['picking_fixed_unit_price'] = null;
        $options = $names = [];
        foreach (self::MASTER_TABLES as $scope => $table) {
            $name = $scope === 'stage' ? 'name' : 'operation_name';
            $rows = DB::table($table)->orderBy('sort')->orderBy('id')->get(['id', $name.' as name', 'status']);
            $names[$scope] = $rows->pluck('name', 'id')->all();
            $options[$scope.'_options'] = $rows->where('status', 'enabled')
                ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name])->values()->all();
        }
        $overrides = [];
        foreach ($rules as $override) {
            $scope = $override['scope_type'];
            if (! isset(self::MASTER_TABLES[$scope])) continue;
            $overrides[] = $override + ['scope_name' => $names[$scope][$override['scope_id']] ?? null];
        }
        return ['rule' => $rule, 'amount_visible' => $amounts, 'overrides' => $overrides,
            'remainder_modes' => [['value' => 'equal', 'label' => '其余参与人平分']]] + $options;
    }

    public function saveRule(array $data, object $actor): array
    {
        $this->assertAny($actor, self::RULE_PERMISSIONS, '当前账号没有维护提成分摊规则的权限。');
        DB::transaction(function () use ($data, $actor) {
            $row = DB::table('erp_production_share_rules')->where('scope_key', 'global')->lockForUpdate()->first();
            $this->checkVersion($row, $data);
            // 旧客户端仅提交负责人占比，未传入的结算、配件和拣配策略必须保留。
            $values = $this->shareValues($data, $row) + $this->policyValues($data, $row, $actor);
            $this->persistRule('global', null, $row, $values, $actor);
        }, 5);
        app(ProductionShareResolver::class)->forgetRule();
        return $this->rule($actor);
    }

    public function saveOverride(?int $id, array $data, object $actor): array
    {
        $this->assertAny($actor, self::RULE_PERMISSIONS, '当前账号没有维护提成分摊规则的权限。');
        DB::transaction(function () use ($id, $data, $actor) {
            $row = $id !== null ? $this->lockOverride($id) : null;
            $scope = $data['scope_type'] ?? $row?->scope_type;
            $scopeId = (int) ($data['scope_id'] ?? $row?->scope_id);
            if (! isset(self::MASTER_TABLES[$scope]) || $scopeId <= 0
                || ($row && $row->scope_key !== ProductionShareResolver::key($scope, $scopeId))) {
                $this->fail('share_scope_invalid', '请选择有效阶段或工序，已保存的覆盖范围不能更换。');
            }
            $master = DB::table(self::MASTER_TABLES[$scope])->where('id', $scopeId)->lockForUpdate()->first(['status']);
            if (! $master || $master->status !== 'enabled') $this->fail('share_scope_disabled', '该阶段或工序不存在或已停用。');
            if ($id === null) {
                $row = DB::table('erp_production_share_rules')->where('scope_key', ProductionShareResolver::key($scope, $scopeId))
                    ->lockForUpdate()->first();
                if ($row && $row->status === 'enabled') {
                    throw new WorkOrderDomainException('share_scope_duplicate', '该范围已有覆盖规则，请刷新后编辑。', 409);
                }
            }
            $this->checkVersion($id ? $row : null, $data);
            $this->persistRule($scope, $scopeId, $row, $this->shareValues($data, $id ? $row : null), $actor);
        }, 5);
        app(ProductionShareResolver::class)->forgetRule();
        return $this->rule($actor);
    }

    public function deleteOverride(int $id, array $data, object $actor): array
    {
        $this->assertAny($actor, self::RULE_PERMISSIONS, '当前账号没有维护提成分摊规则的权限。');
        DB::transaction(function () use ($id, $data, $actor) {
            $row = $this->lockOverride($id);
            $this->checkVersion($row, $data);
            // 停用保留版本链，重建同范围后旧弹窗也不能用旧版本覆盖新规则。
            $this->persistRule($row->scope_type, (int) $row->scope_id, $row, ['status' => 'disabled'], $actor);
        }, 5);
        app(ProductionShareResolver::class)->forgetRule();
        return $this->rule($actor);
    }

    private function lockOverride(int $id): object
    {
        $row = DB::table('erp_production_share_rules')->where('id', $id)->where('status', 'enabled')
            ->whereIn('scope_type', array_keys(self::MASTER_TABLES))->lockForUpdate()->first();
        if (! $row) throw new WorkOrderDomainException('share_scope_missing', '覆盖规则不存在或已删除，请刷新。', 404);
        return $row;
    }

    private function checkVersion(?object $row, array $data): void
    {
        if ((int) ($row->business_version ?? 0) !== (int) ($data['expected_version'] ?? 0)) {
            throw new WorkOrderDomainException('share_rule_changed', '分摊规则已被其他人修改，请刷新后重新设置。', 409);
        }
    }

    private function shareValues(array $data, ?object $row): array
    {
        $mode = $data['share_mode'] ?? (isset($data['owner_share_ratio']) ? 'owner_ratio_remainder_equal' : ($row->share_mode ?? 'owner_ratio_remainder_equal'));
        if (! isset(ProductionPerformanceCalculator::SHARE_MODES[$mode])) $this->fail('share_mode_invalid', '请选择分摊方式。');
        $ratio = $mode === 'owner_ratio_remainder_equal'
            ? $this->calc->ratio(array_key_exists('owner_share_ratio', $data) ? $data['owner_share_ratio'] : $row?->owner_share_ratio)
            : null;
        $remark = array_key_exists('remark', $data) ? trim((string) $data['remark']) : $row?->remark;
        return ['share_mode' => $mode, 'owner_share_ratio' => $ratio, 'remainder_mode' => 'equal',
            'remark' => $remark === '' ? null : $remark];
    }

    private function policyValues(array $data, ?object $row, object $actor): array
    {
        $trigger = $data['settlement_trigger'] ?? $row->settlement_trigger ?? 'entire_order_shipped';
        if (! isset(ProductionPerformanceCalculator::TRIGGERS[$trigger])) $this->fail('settlement_trigger_invalid', '请选择结算触发时机。');
        $mode = $data['picking_commission_mode'] ?? $row->picking_commission_mode ?? 'none';
        $price = $data['picking_fixed_unit_price'] ?? null;
        $rate = $data['picking_commission_rate'] ?? null;
        if (! $this->canViewAmounts($actor)) {
            if ($price !== null || (($mode === 'fixed_piece_rate') !== ($row?->picking_commission_mode === 'fixed_piece_rate'))) {
                throw new WorkOrderDomainException('permission_denied', '当前账号没有维护拣配计件单价的权限。', 403);
            }
            // 脱敏字段会以 null 原样提交。允许修改其他策略，不能让空值覆盖已有计件单价。
            $price = $row?->picking_fixed_unit_price;
        } elseif (! array_key_exists('picking_fixed_unit_price', $data)) {
            $price = $row?->picking_fixed_unit_price;
        }
        if (! array_key_exists('picking_commission_rate', $data)) $rate = $row?->picking_commission_rate;
        $pricing = $mode === 'none' ? null : ProductionPerformanceRateResolver::normalizePricing([
            'pricing_mode' => $mode, 'performance_rate' => $rate, 'fixed_unit_price' => $price,
        ], 'picking', '拣配', true);
        return ['settlement_trigger' => $trigger,
            'accessory_commission_enabled' => (bool) ($data['accessory_commission_enabled'] ?? $row->accessory_commission_enabled ?? false),
            'picking_commission_mode' => $mode, 'picking_commission_rate' => $pricing['performance_rate'] ?? null,
            'picking_fixed_unit_price' => $pricing['fixed_unit_price'] ?? null];
    }

    private function persistRule(string $scope, ?int $scopeId, ?object $row, array $values, object $actor): void
    {
        $now = now();
        $values += ['scope_type' => $scope, 'scope_id' => $scopeId,
            'scope_key' => $scopeId ? ProductionShareResolver::key($scope, $scopeId) : 'global',
            'status' => 'enabled', 'business_version' => (int) ($row->business_version ?? 0) + 1,
            'updated_by_legacy_id' => $this->actorId($actor), 'updated_by_name' => $this->actorName($actor), 'updated_at' => $now];
        if ($row) {
            $id = (int) $row->id;
            DB::table('erp_production_share_rules')->where('id', $id)->update($values);
        } else {
            $id = (int) DB::table('erp_production_share_rules')->insertGetId($values + [
                'created_by_legacy_id' => $this->actorId($actor), 'created_by_name' => $this->actorName($actor), 'created_at' => $now]);
        }
        $deleted = $values['status'] === 'disabled';
        $this->log($deleted ? 'share_rule_delete' : 'share_rule_save', 'erp_production_share_rules', $id,
            $row ? (array) $row : null, $values + (array) $row, $deleted ? '删除提成分摊覆盖规则' : '维护提成分摊规则', $actor);
    }

    private function canViewAmounts(object $actor): bool
    {
        return WorkOrderReadAccessService::canViewSalesAmounts($this->auth->isSuperAdmin($actor), $this->auth->permissionCodes($actor));
    }

    /**
     * 调整一张订单里某道作业的个人份额。$data: source_type, source_id, shares[{employee_legacy_id, share_ratio}], reason, expected_version。
     * 负责人份额必须等于规则值，其余人合计 = 1 − 负责人份额；没有负责人（全员平分）时所有人合计 100%。
     */
    public function adjust(int $orderId, array $data, object $actor): array
    {
        $this->assertAny($actor, [self::ADJUST_PERMISSION], '当前账号没有调整订单提成分摊的权限。');
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') $this->fail('share_reason_required', '请填写调整原因。');
        $type = (string) ($data['source_type'] ?? '');
        $sourceId = (int) ($data['source_id'] ?? 0);
        if (! in_array($type, [ProductionShareResolver::SOURCE_MFG, ProductionShareResolver::SOURCE_PACKING, ProductionShareResolver::SOURCE_PICKING], true) || $sourceId <= 0)
            $this->fail('share_source_invalid', '要调整的作业不存在。');
        return DB::transaction(function () use ($orderId, $data, $actor, $reason, $type, $sourceId) {
            $row = $this->lockedOperationRow($orderId, $type, $sourceId);
            if (! $row['share_adjustable']) $this->fail('share_not_adjustable', '这道作业已结算或没有可调整的份额。');
            $key = ProductionShareResolver::key($type, $sourceId);
            $current = DB::table('erp_production_share_adjustments')->where('current_key', $orderId.':'.$key)->lockForUpdate()->first();
            if (($current ? (int) $current->version_no : 0) !== (int) ($data['expected_version'] ?? 0))
                throw new WorkOrderDomainException('share_adjustment_changed', '这道作业的比例已被其他人调整，请刷新后重新调整。', 409);
            $people = collect($row['employees'])->filter(fn ($p) => ($p['share_eligible'] ?? true))->keyBy('employee_legacy_id');
            $shares = [];
            foreach ((array) ($data['shares'] ?? []) as $share) {
                $id = (int) ($share['employee_legacy_id'] ?? 0);
                if (! $people->has($id) || isset($shares[$id])) $this->fail('share_people_changed', '调整的人员与这道作业的参与人不一致，请刷新后重新调整。');
                $shares[$id] = $this->calc->ratio($share['share_ratio'] ?? null);
            }
            if (count($shares) !== $people->count()) $this->fail('share_people_changed', '每位参与人都要填写比例。');
            if (bccomp(array_reduce($shares, fn ($sum, $ratio) => bcadd($sum, $ratio, 8), '0'), '1', 8) !== 0)
                $this->fail('share_total_invalid', '所有人的比例合计必须等于 100%。');
            $ownerId = $row['owner_legacy_id'];
            $ownerShare = $row['owner_share_ratio'] === null ? null : $this->calc->ratio($row['owner_share_ratio']);
            if ($ownerId && $ownerShare !== null && bccomp($shares[$ownerId], $ownerShare, 8) !== 0)
                $this->fail('share_owner_fixed', '负责人的比例按分摊规则固定，只能调整其他人的比例。');
            $system = [];
            foreach ($people as $person) $system[(int) $person['employee_legacy_id']] = $this->calc->ratio($person['system_share_ratio']);
            $now = now();
            if ($current) DB::table('erp_production_share_adjustments')->where('id', $current->id)->update(['is_current' => false, 'current_key' => null, 'updated_at' => $now]);
            $version = ($current ? (int) $current->version_no : 0) + 1;
            $id = DB::table('erp_production_share_adjustments')->insertGetId(['sales_order_id' => $orderId, 'source_type' => $type, 'source_id' => $sourceId,
                'version_no' => $version, 'is_current' => true, 'current_key' => $orderId.':'.$key, 'owner_legacy_id' => $ownerId, 'owner_share_ratio' => $ownerShare,
                'shares' => json_encode(ProductionShareResolver::encodeShares($shares), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'system_shares' => json_encode(ProductionShareResolver::encodeShares($system), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'reason' => mb_substr($reason, 0, 500), 'adjusted_by_legacy_id' => $this->actorId($actor), 'adjusted_by_name' => $this->actorName($actor),
                'created_at' => $now, 'updated_at' => $now]);
            $this->log('share_adjust', 'erp_production_share_adjustments', (int) $id,
                $current ? ['version_no' => (int) $current->version_no, 'shares' => json_decode((string) $current->shares, true)] : ['system_shares' => ProductionShareResolver::encodeShares($system)],
                ['sales_order_id' => $orderId, 'source' => $key, 'version_no' => $version, 'shares' => ProductionShareResolver::encodeShares($shares)], $reason, $actor);
            app(ProductionShareResolver::class)->forget($orderId);
            return ['version_no' => $version];
        }, 5);
    }

    /** 一单一条结算记录。只追加新作业、增加已确认数量，不能覆盖先前批次的分摊。 */
    public function settle(int $orderId, object $actor): array
    {
        $this->assertAny($actor, [self::ADJUST_PERMISSION], '当前账号没有确认提成结算的权限。');
        return DB::transaction(function () use ($orderId, $actor) {
            $packingPrices = [];
            $stats = $this->lockedStats($orderId, $packingPrices);
            $resolver = app(ProductionShareResolver::class);
            $previous = $resolver->order($orderId)['settlement'];
            $snapshot = $previous['shares_snapshot'] ?? [];
            foreach ($snapshot as &$entry) $entry['shares'] = ProductionShareResolver::encodeShares($entry['shares']);
            unset($entry);

            $added = [];
            foreach ($stats['operation_rows'] as $row) {
                $source = $row['share_source'] ?? null;
                // 集中开料已拆为本道工时与开料批次两部分，不能将合计份额再次套给本道。
                if (! $source || ! $row['settlement_eligible'] || ! in_array($row['share_mode'], ['rule', 'adjusted'], true)) continue;
                $key = ProductionShareResolver::key($source['type'], (int) $source['id']);
                if (isset($snapshot[$key])) continue;
                // 从锁内统计的实际命中结果取八位份额，不能拿已四舍五入到两位的展示工时重新分摊。
                $shares = $system = [];
                foreach ($row['employees'] as $person) {
                    if (! $person['share_eligible']) continue;
                    $employee = (int) $person['employee_legacy_id'];
                    $shares[$employee] = $this->calc->ratio($person['share_ratio']);
                    $system[$employee] = $this->calc->ratio($person['system_share_ratio']);
                }
                $snapshot[$key] = ['source_type' => $source['type'], 'source_id' => (int) $source['id'],
                    'operation_name' => $row['operation_name'], 'mode' => $row['share_mode'],
                    'rule_snapshot' => $row['rule_snapshot'], 'owner_legacy_id' => $row['owner_legacy_id'],
                    'owner_share_ratio' => $row['owner_share_ratio'] === null ? null : $this->calc->ratio($row['owner_share_ratio']),
                    'shares' => ProductionShareResolver::encodeShares($shares), 'system_shares' => ProductionShareResolver::encodeShares($system)];
                $added[] = $key;
            }
            $rule = $resolver->rule();
            $policy = $previous['rule_snapshot'] ?? [
                'owner_share_ratio' => $rule['owner_share_ratio'] ?? null, 'remainder_mode' => 'equal',
                'share_mode' => $rule['share_mode'] ?? 'equal', 'rule_version' => $rule['business_version'] ?? null,
                'settlement_trigger' => $stats['settlement_trigger'],
                'accessory_commission_enabled' => (bool) ($rule['accessory_commission_enabled'] ?? false),
                'picking_commission_mode' => $rule['picking_commission_mode'] ?? 'none',
                'picking_commission_rate' => $rule['picking_commission_rate'] ?? null,
                'picking_fixed_unit_price' => $rule['picking_fixed_unit_price'] ?? null,
                'settlement_basis' => [],
            ];
            $policy['packing_prices'] = ($policy['packing_prices'] ?? []) + $packingPrices;
            $delta = [];
            foreach ($stats['settlement_basis'] as $key => $qty) {
                $prior = $policy['settlement_basis'][$key] ?? '0';
                if (bccomp((string) $qty, $prior, 8) <= 0) continue;
                $delta[$key] = bcsub((string) $qty, $prior, 8);
                $policy['settlement_basis'][$key] = (string) $qty;
            }
            $now = now();
            $version = ($previous['business_version'] ?? 0) + 1;
            $values = ['rule_snapshot' => json_encode($policy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'shares_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'settled_by_legacy_id' => $this->actorId($actor), 'settled_by_name' => $this->actorName($actor), 'settled_at' => $now,
                'business_version' => $version, 'updated_at' => $now];
            if ($previous) {
                $id = $previous['id'];
                DB::table('erp_production_share_settlements')->where('id', $id)->update($values);
            } else {
                $id = DB::table('erp_production_share_settlements')->insertGetId($values + [
                    'sales_order_id' => $orderId, 'status' => 'settled', 'created_at' => $now]);
            }
            $this->log('share_settle', 'erp_production_share_settlements', (int) $id,
                $previous ? ['business_version' => $previous['business_version'], 'settled_at' => $previous['settled_at']] : null,
                ['sales_order_id' => $orderId, 'sources' => $added, 'business_version' => $version,
                    'settlement_trigger' => $policy['settlement_trigger'], 'quantities' => $delta], '确认订单提成结算', $actor);
            $resolver->forget($orderId);
            return ['settled' => true, 'settled_at' => $now->toDateTimeString(), 'settled_by_name' => $this->actorName($actor),
                'business_version' => $version];
        }, 5);
    }

    private function lockedStats(int $orderId, ?array &$packingPrices = null): array
    {
        $order = DB::table('erp_sales_orders')->where('id', $orderId)->lockForUpdate()->first(['id']);
        if (! $order) throw new WorkOrderDomainException('order_not_found', '订单不存在。', 404);
        DB::table('erp_production_share_settlements')->where('sales_order_id', $orderId)->lockForUpdate()->first(['id']);
        // 每次重新解析，不复用外层缓存。串行的第二个请求必须看到首个请求已经确认的数量。
        $resolver = app(ProductionShareResolver::class);
        $resolver->forgetRule();
        $resolver->forget($orderId);
        $stats = app(PerformanceStatsService::class)->order($orderId, false, [], $packingPrices);
        if ($stats['share_settlement']['settled']) $this->fail('share_settled', '当前批次已确认结算，不能重复确认或调整。');
        if ($stats['status'] !== 'settleable') $this->fail('share_not_settleable', '尚未达到结算条件或仍有未配置提成，暂不能调整或结算。');
        return $stats;
    }

    private function lockedOperationRow(int $orderId, string $type, int $sourceId): array
    {
        foreach ($this->lockedStats($orderId)['operation_rows'] as $row) {
            $source = $row['share_source'] ?? null;
            if ($row['settlement_eligible'] && $source && $source['type'] === $type && (int) $source['id'] === $sourceId) return $row;
        }
        $this->fail('share_source_invalid', '这道作业不属于本订单当前可结算的提成，请刷新后重试。');
    }

    private function assertAny(object $actor, array $codes, string $message): void
    {
        if ($this->auth->isSuperAdmin($actor) || array_intersect($codes, $this->auth->permissionCodes($actor))) return;
        throw new WorkOrderDomainException('permission_denied', $message, 403);
    }

    private function log(string $action, string $table, int $id, ?array $old, array $new, string $reason, object $actor): void
    {
        DB::table('erp_operation_logs')->insert(['module' => 'production_performance', 'action' => $action, 'target_type' => $table, 'target_id' => $id,
            'old_snapshot' => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'new_snapshot' => json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => mb_substr($reason, 0, 200), 'operator_id' => $this->actorId($actor), 'operator_name' => $this->actorName($actor), 'created_at' => now()]);
    }

    private function actorId(object $actor): int
    {
        return (int) ($actor->legacy_id ?? $actor->id);
    }

    private function actorName(object $actor): ?string
    {
        return $actor->nickname ?? $actor->username ?? null;
    }

    private function fail(string $code, string $message): never
    {
        throw new WorkOrderDomainException($code, $message);
    }
}
