<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ProductionPerformanceCalculator;
use Illuminate\Support\Facades\DB;

/**
 * 提成个人份额的写操作：维护全局分摊规则、订单全部发货后调整协同人比例、确认结算锁定。
 *
 * 2026-12-01 用户规则：负责人占固定比例，其余参与人平分；比例由管理人员设定，工人不能自己定；
 * 订单完成（全部发货）时可单独调整其余人的比例，负责人比例保持规则值。
 *
 * 并发与一致性：调整、结算都先锁销售订单行，再在锁内重新计算订单提成，保证“可结算”判断、
 * 参与人集合与写入的份额来自同一时刻；调整带版本号，防止两个人同时调整互相覆盖；
 * 结算后同订单不能再调整，月度台账与订单统计统一读结算快照（见 ProductionShareResolver）。
 */
final class ProductionShareApplicationService
{
    private const RULE_PERMISSIONS = ['production.performance.edit', 'production.performance.manage'];
    private const ADJUST_PERMISSION = 'production.performance_stats.adjust';

    public function __construct(private readonly ProductionPerformanceCalculator $calc, private readonly AuthContextService $auth) {}

    public function rule(): array
    {
        $rule = app(ProductionShareResolver::class)->rule();
        return ['rule' => $rule, 'remainder_modes' => [['value' => 'equal', 'label' => '其余参与人平分']]];
    }

    public function saveRule(array $data, object $actor): array
    {
        $this->assertAny($actor, self::RULE_PERMISSIONS, '当前账号没有维护提成分摊规则的权限。');
        $ratio = $this->calc->ratio($data['owner_share_ratio'] ?? null);
        DB::transaction(function () use ($data, $actor, $ratio) {
            $row = DB::table('erp_production_share_rules')->where('scope_key', 'global')->lockForUpdate()->first();
            $expected = (int) ($data['expected_version'] ?? 0);
            if (($row ? (int) $row->business_version : 0) !== $expected)
                throw new WorkOrderDomainException('share_rule_changed', '分摊规则已被其他人修改，请刷新后重新设置。', 409);
            $now = now();
            $values = ['owner_share_ratio' => $ratio, 'remainder_mode' => 'equal', 'status' => 'enabled',
                'remark' => trim((string) ($data['remark'] ?? '')) ?: null,
                'updated_by_legacy_id' => $this->actorId($actor), 'updated_by_name' => $this->actorName($actor), 'updated_at' => $now];
            if ($row) {
                DB::table('erp_production_share_rules')->where('id', $row->id)->update($values + ['business_version' => (int) $row->business_version + 1]);
                $id = (int) $row->id;
            } else {
                $id = (int) DB::table('erp_production_share_rules')->insertGetId($values + ['scope_key' => 'global', 'scope_type' => 'global',
                    'business_version' => 1, 'created_by_legacy_id' => $this->actorId($actor), 'created_by_name' => $this->actorName($actor), 'created_at' => $now]);
            }
            $this->log('share_rule_save', 'erp_production_share_rules', $id,
                $row ? ['owner_share_ratio' => (string) $row->owner_share_ratio, 'business_version' => (int) $row->business_version] : null,
                ['owner_share_ratio' => $ratio, 'remainder_mode' => 'equal'], '维护提成分摊规则', $actor);
        }, 5);
        app(ProductionShareResolver::class)->forgetRule();
        return $this->rule();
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
            if (! $row['share_adjustable']) $this->fail('share_not_adjustable', '这道作业只有一个人或按实际工时分摊，不能调整比例。');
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
            $ownerShare = $row['owner_share_ratio'] === null ? null : bcadd(number_format((float) $row['owner_share_ratio'], 8, '.', ''), '0', 8);
            if ($ownerId && $ownerShare !== null && bccomp($shares[$ownerId], $ownerShare, 8) !== 0)
                $this->fail('share_owner_fixed', '负责人的比例按分摊规则固定，只能调整其他人的比例。');
            $system = [];
            foreach ($row['employees'] as $person) $system[(int) $person['employee_legacy_id']] = number_format((float) $person['system_share_ratio'], 8, '.', '');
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

    /** 确认结算：冻结这张订单每道按规则/调整分摊的作业份额；按工时分摊的集中开料不进快照，继续按工时。 */
    public function settle(int $orderId, object $actor): array
    {
        $this->assertAny($actor, [self::ADJUST_PERMISSION], '当前账号没有确认提成结算的权限。');
        return DB::transaction(function () use ($orderId, $actor) {
            $stats = $this->lockedStats($orderId);
            $resolver = app(ProductionShareResolver::class);
            $snapshot = [];
            foreach ($this->operationRows($stats) as $row) {
                $source = $row['share_source'] ?? null;
                if (! $source || ! in_array($row['share_mode'], ['rule', 'adjusted'], true)) continue;
                $key = ProductionShareResolver::key($source['type'], (int) $source['id']);
                if (isset($snapshot[$key])) continue;
                // 按原始字符串重新取份额，避免统计输出里的浮点数丢精度；只对当前有效参与提成分摊的人固化快照。
                $eligible = array_values(array_filter($row['employees'], fn ($p) => ($p['share_eligible'] ?? true)));
                $resolved = $resolver->resolve($orderId, $source['type'], (int) $source['id'],
                    array_map(fn ($p) => (int) $p['employee_legacy_id'], $eligible), $row['owner_legacy_id']);
                $snapshot[$key] = ['source_type' => $source['type'], 'source_id' => (int) $source['id'], 'operation_name' => $row['operation_name'],
                    'mode' => $resolved['mode'], 'owner_legacy_id' => $resolved['owner_legacy_id'], 'owner_share_ratio' => $resolved['owner_share_ratio'],
                    'shares' => ProductionShareResolver::encodeShares($resolved['shares'])];
            }
            $rule = $resolver->rule();
            $now = now();
            $id = DB::table('erp_production_share_settlements')->insertGetId(['sales_order_id' => $orderId, 'status' => 'settled',
                'rule_snapshot' => json_encode(['owner_share_ratio' => $rule['owner_share_ratio'] ?? null, 'remainder_mode' => 'equal',
                    'rule_version' => $rule['business_version'] ?? null], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'shares_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'settled_by_legacy_id' => $this->actorId($actor), 'settled_by_name' => $this->actorName($actor), 'settled_at' => $now,
                'business_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->log('share_settle', 'erp_production_share_settlements', (int) $id, null,
                ['sales_order_id' => $orderId, 'sources' => array_keys($snapshot)], '确认订单提成结算', $actor);
            $resolver->forget($orderId);
            return ['settled' => true, 'settled_at' => $now->toDateTimeString(), 'settled_by_name' => $this->actorName($actor)];
        }, 5);
    }

    /** 锁订单后重新计算，只有全部发货、无阻塞且未结算的订单才能调整或结算。 */
    private function lockedStats(int $orderId): array
    {
        $order = DB::table('erp_sales_orders')->where('id', $orderId)->lockForUpdate()->first(['id']);
        if (! $order) throw new WorkOrderDomainException('order_not_found', '订单不存在。', 404);
        if (DB::table('erp_production_share_settlements')->where('sales_order_id', $orderId)->lockForUpdate()->exists())
            $this->fail('share_settled', '这张订单的提成已确认结算，不能再调整。');
        // 每次重新解析，不复用外层缓存：调整/结算必须基于锁内最新的参与人和调整记录。
        app(ProductionShareResolver::class)->forgetRule();
        app(ProductionShareResolver::class)->forget($orderId);
        $stats = app(PerformanceStatsService::class)->order($orderId, false);
        if ($stats['status'] !== 'settleable') $this->fail('share_not_settleable', '订单还没有全部发货或仍有未配置提成，暂不能调整或结算。');
        return $stats;
    }

    private function lockedOperationRow(int $orderId, string $type, int $sourceId): array
    {
        foreach ($this->operationRows($this->lockedStats($orderId)) as $row) {
            $source = $row['share_source'] ?? null;
            if ($source && $source['type'] === $type && (int) $source['id'] === $sourceId) return $row;
        }
        $this->fail('share_source_invalid', '这道作业不属于本订单的提成统计，请刷新后重试。');
    }

    /** 展平订单统计里的全部作业行：各订单行来源工单（含下级半成品工单）的工序，以及发货包装作业。 */
    private function operationRows(array $stats): array
    {
        $rows = [];
        $walk = function (array $node) use (&$walk, &$rows): void {
            foreach ($node['operations'] ?? [] as $op) $rows[] = $op;
            foreach ($node['children'] ?? [] as $child) $walk($child);
        };
        foreach ($stats['lines'] as $line) {
            foreach ($line['sources'] as $source) $walk($source);
            foreach ($line['packing'] ?? [] as $packing) $rows[] = $packing;
        }
        return $rows;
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
