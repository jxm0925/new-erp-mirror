<?php

namespace App\Services\Erp\Manufacturing;

use App\Services\Erp\ProductionPerformanceCalculator;
use Illuminate\Support\Facades\DB;

/**
 * 提成个人份额的唯一取数口径（订单统计与月度台账共用，避免两处各算一套）。
 *
 * 优先级：作业结算快照 > 订单人工调整 > 工序规则 > 阶段规则 > 全厂规则 > 全员平分。
 * - 结算快照锁定后，规则改动、后续参与人变化都不能再改这张订单的提成归属；
 * - 人工调整只在参与人集合与调整时一致时生效，人员变化后回到规则并提示重新调整，
 *   不能把旧比例套到新的人身上；
 * - 中途退出但有实际工时/合格报工的制造人员仍参与，未出工的历史挂名排除。
 * - 集中开料并入的工序仍按实际工时分（调用方传 labor 份额，这里只负责套结算快照），
 *   因为开料人员没有负责人/协同人的身份，用户本轮只确定了负责人与协同人的分法。
 * 本类只读，按请求实例缓存，不写库。
 */
final class ProductionShareResolver
{
    public const SOURCE_MFG = 'mfg_operation';
    public const SOURCE_PACKING = 'packing_operation';
    public const SOURCE_PICKING = 'pick_task';

    private ?array $rules = null;
    /** @var array<int, array{settlement: ?array, adjustments: array<string, object>}> */
    private array $orders = [];
    private array $manufacturingContributors = [];

    public function __construct(private readonly ProductionPerformanceCalculator $calc) {}

    /** 当前启用的全局规则；未设返回 null（全部参与人平分）。 */
    public function rule(): ?array
    {
        return $this->rules()['global'] ?? null;
    }

    /** 一个请求内只读一次，避免月账按每个作业反复查询策略。 */
    public function rules(): array
    {
        if ($this->rules !== null) return $this->rules;
        $rules = [];
        foreach (DB::table('erp_production_share_rules')->where('status', 'enabled')->orderBy('id')->get() as $row) {
            $rule = [
                'id' => (int) $row->id, 'scope_key' => $row->scope_key, 'scope_type' => $row->scope_type,
                'scope_id' => $row->scope_id === null ? null : (int) $row->scope_id,
                'share_mode' => $row->share_mode, 'remainder_mode' => $row->remainder_mode,
                'owner_share_ratio' => $row->owner_share_ratio === null ? null : bcadd((string) $row->owner_share_ratio, '0', 8),
                'business_version' => (int) $row->business_version, 'remark' => $row->remark,
                'updated_by_name' => $row->updated_by_name, 'updated_at' => $row->updated_at,
            ];
            if ($row->scope_key === 'global') {
                $rule += ['settlement_trigger' => $row->settlement_trigger,
                    'accessory_commission_enabled' => (bool) $row->accessory_commission_enabled,
                    'picking_commission_mode' => $row->picking_commission_mode,
                    'picking_commission_rate' => $row->picking_commission_rate,
                    'picking_fixed_unit_price' => $row->picking_fixed_unit_price];
            }
            $rules[$row->scope_key] = $rule;
        }
        return $this->rules = $rules;
    }

    /** 首次确认后固定触发点和配件口径，避免以后改全厂策略造成跨月重计或漏计。 */
    public function policyForOrder(?int $orderId): array
    {
        $settlement = $orderId ? $this->order($orderId)['settlement'] : null;
        return $this->calc->policyForRule($settlement['rule_snapshot'] ?? $this->rule());
    }

    public function confirmedPackingPrice(int $orderId, int $operationId, int $contentId): ?array
    {
        return $this->order($orderId)['settlement']['rule_snapshot']['packing_prices'][$operationId.':'.$contentId] ?? null;
    }

    public function isSettled(int $orderId, array $basis): bool
    {
        $settlement = $this->order($orderId)['settlement'];
        if (! $settlement) return false;
        $snapshot = $settlement['rule_snapshot'];
        // 旧整单保持整单锁定。分批只认新增数量，退货、排序变化及按阶段查看都不能重新打开历史批次。
        if (($snapshot['settlement_trigger'] ?? 'entire_order_shipped') === 'entire_order_shipped'
            || ! isset($snapshot['settlement_basis'])) return true;
        foreach ($basis as $key => $qty) {
            if (bccomp((string) $qty, (string) ($snapshot['settlement_basis'][$key] ?? '0'), 8) > 0) return false;
        }
        return true;
    }

    public static function key(string $type, int $id): string
    {
        return $type.':'.$id;
    }

    /** 只保留正常生产中实际出工或合格报工的人；退出认领不能抹去贡献，零工时挂名不算。 */
    public function manufacturingContributors(array $operationIds): array
    {
        $missing = array_values(array_diff(array_map('intval', $operationIds), array_keys($this->manufacturingContributors)));
        if ($missing) {
            foreach ($missing as $id) $this->manufacturingContributors[$id] = [];
            $labor = DB::table('erp_mfg_labor_sessions')->whereIn('work_order_operation_id', $missing)
                ->where('lane', 'normal')->where('is_rework', false)->where('status', '!=', 'active')->whereNotNull('ended_at')->where('labor_minutes', '>', 0)
                ->whereColumn('ended_at', '>', 'started_at')->where('employee_legacy_id', '>', 0)
                ->groupBy('work_order_operation_id', 'employee_legacy_id')->selectRaw('work_order_operation_id, employee_legacy_id, MAX(employee_name) AS name, SUM(labor_minutes) AS minutes')->get();
            foreach ($labor as $row) $this->manufacturingContributors[$row->work_order_operation_id][(int) $row->employee_legacy_id] = [
                'name' => $row->name, 'minutes' => (float) $row->minutes, 'passed_qty' => 0];
            $reports = DB::table('erp_mfg_unit_reports')->whereIn('work_order_operation_id', $missing)->where('result', 'passed')->where('is_rework', false)
                ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', 'approved'))->where('reporter_legacy_id', '>', 0)
                ->groupBy('work_order_operation_id', 'reporter_legacy_id')->selectRaw('work_order_operation_id, reporter_legacy_id, MAX(reporter_name) AS name, COUNT(DISTINCT unit_id) AS qty')->get();
            foreach ($reports as $row) {
                $this->manufacturingContributors[$row->work_order_operation_id][(int) $row->reporter_legacy_id] ??= ['name' => $row->name, 'minutes' => 0.0];
                $this->manufacturingContributors[$row->work_order_operation_id][(int) $row->reporter_legacy_id]['passed_qty'] = (int) $row->qty;
            }
        }
        return array_intersect_key($this->manufacturingContributors, array_flip($operationIds));
    }

    /**
     * @param list<int> $ids 有效协同人及有实际贡献的历史参与人
     * @param array<int,string>|null $laborShares 仅集中开料传入，含独立归集至开料批次的工时份额，不能再次归一化。
     * @param array{production_stage_id?:?int, operation_id?:?int, labor_minutes_by_employee?:array} $context
     */
    public function resolve(?int $orderId, string $type, int $sourceId, array $ids, ?int $ownerId, ?array $laborShares = null, array $context = []): array
    {
        $contributors = [];
        if ($type === self::SOURCE_MFG && $laborShares === null) {
            $contributors = $this->manufacturingContributors([$sourceId])[$sourceId] ?? [];
            $ids = array_merge($ids, array_keys($contributors));
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        sort($ids);
        $key = self::key($type, $sourceId);
        $order = $orderId ? $this->order($orderId) : [];
        $settlement = $order['settlement'] ?? null;
        $frozen = $settlement['shares_snapshot'][$key] ?? null;
        $legacy = $settlement && ! isset($settlement['rule_snapshot']['settlement_basis']);
        if ($frozen || $legacy) {
            // 旧版只有全局比例，决不能把后来新增的工序或阶段规则套入历史结算。
            $rule = $frozen['rule_snapshot'] ?? $settlement['rule_snapshot'];
            $rule += ['scope_type' => isset($rule['owner_share_ratio']) ? 'global' : 'none',
                'share_mode' => isset($rule['owner_share_ratio']) ? 'owner_ratio_remainder_equal' : 'equal'];
        } else {
            $rules = $this->rules();
            $rule = $rules['operation:'.(int) ($context['operation_id'] ?? 0)]
                ?? $rules['stage:'.(int) ($context['production_stage_id'] ?? 0)]
                ?? $rules['global'] ?? ['scope_type' => 'none', 'share_mode' => 'equal'];
        }

        if ($laborShares !== null && ! $frozen) $rule = ['scope_type' => 'none', 'share_mode' => 'labor_minutes'];
        $mode = $rule['share_mode'];
        $ownerRatio = $mode === 'owner_ratio_remainder_equal' ? ($rule['owner_share_ratio'] ?? null) : null;
        $hasOwner = $ownerId && in_array($ownerId, $ids, true);
        $ownerShare = $hasOwner && count($ids) > 1 && $ownerRatio !== null ? $this->calc->ratio($ownerRatio) : null;
        if ($frozen) {
            $system = isset($frozen['system_shares']) ? $this->decodeShares($frozen['system_shares']) : $frozen['shares'];
        } elseif ($laborShares !== null) {
            $system = $laborShares;
        } elseif ($mode === 'labor_minutes') {
            $minutes = $context['labor_minutes_by_employee'] ?? [];
            $participants = array_map(fn ($id) => ['employee_legacy_id' => $id,
                'actual_labor_minutes' => $minutes[$id] ?? $contributors[$id]['minutes'] ?? 0], $ids);
            $system = array_column($this->calc->laborShares($participants), 'share_ratio', 'employee_legacy_id');
        } else {
            $system = $this->calc->ruleShares($ids, $ownerId, $ownerRatio);
        }
        // 操作行只带分摊依据，避免透出全厂拣配计件单价等金额配置。
        $base = ['system_shares' => $system, 'owner_legacy_id' => $hasOwner ? $ownerId : null, 'owner_share_ratio' => $ownerShare,
            'rule_scope' => $rule['scope_type'], 'rule_share_mode' => $mode,
            'rule_snapshot' => array_intersect_key($rule, array_flip(['id', 'scope_key', 'scope_type', 'scope_id', 'business_version', 'share_mode', 'owner_share_ratio'])),
            'adjustable' => false, 'adjustment' => null, 'issue' => null];
        if ($frozen) {
            if (! $this->sameIds(array_keys($frozen['shares']), $ids)) $base['issue'] = '结算后参与人员有变化，提成仍按结算时的人员和份额计算，请核对。';
            $base['owner_legacy_id'] = $frozen['owner_legacy_id'] ?? null;
            $base['owner_share_ratio'] = $frozen['owner_share_ratio'] ?? null;
            return ['shares' => $frozen['shares'], 'mode' => 'settled'] + $base;
        }
        if ($laborShares !== null) return ['shares' => $system, 'mode' => 'labor'] + $base;
        if ($legacy) return ['shares' => $system, 'mode' => 'rule'] + $base;

        $base['adjustable'] = $ownerShare !== null
            ? count($ids) >= 3 && bccomp($ownerShare, '1', 8) < 0
            : count($ids) > 1;
        $adjustment = $order['adjustments'][$key] ?? null;
        if ($adjustment) {
            $shares = $this->decodeShares($adjustment->shares);
            $base['adjustment'] = ['version_no' => (int) $adjustment->version_no, 'reason' => $adjustment->reason,
                'adjusted_by_name' => $adjustment->adjusted_by_name, 'adjusted_at' => (string) $adjustment->created_at];
            if ($this->sameIds(array_keys($shares), $ids)) return ['shares' => $shares, 'mode' => 'adjusted'] + $base;
            $base['issue'] = '调整后参与人员有变化，已按分摊规则重新计算，请重新调整。';
        }
        return ['shares' => $system, 'mode' => 'rule'] + $base;
    }

    /** 订单的结算快照与当前有效调整，写入服务在同一事务里调用 forget() 后重新读取。 */
    public function order(int $orderId): array
    {
        if (! isset($this->orders[$orderId])) $this->preloadOrders([$orderId]);
        return $this->orders[$orderId];
    }

    /** 月账逐行读订单策略，按批次预取避免每张订单再查两次快照。 */
    public function preloadOrders(array $ids): void
    {
        $missing = array_diff(array_unique(array_map('intval', $ids)), array_keys($this->orders));
        foreach (array_chunk($missing, 500) as $batch) {
            $orders = array_fill_keys($batch, ['settlement' => null, 'adjustments' => []]);
            foreach (DB::table('erp_production_share_settlements')->whereIn('sales_order_id', $batch)->get() as $row) {
                $raw = json_decode((string) $row->shares_snapshot, true, 512, JSON_THROW_ON_ERROR) ?: [];
                $orders[$row->sales_order_id]['settlement'] = [
                    'id' => (int) $row->id, 'business_version' => (int) $row->business_version,
                    'settled_at' => (string) $row->settled_at, 'settled_by_name' => $row->settled_by_name,
                    'rule_snapshot' => json_decode($row->rule_snapshot ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [],
                    'shares_snapshot' => array_map(fn ($entry) => array_replace($entry, [
                        'shares' => $this->decodeShares($entry['shares'] ?? []),
                    ]), $raw),
                ];
            }
            $adjustments = DB::table('erp_production_share_adjustments')->whereIn('sales_order_id', $batch)->where('is_current', true)->get();
            foreach ($adjustments as $row) {
                $orders[$row->sales_order_id]['adjustments'][self::key($row->source_type, (int) $row->source_id)] = $row;
            }
            $this->orders += $orders;
        }
    }

    public function forget(int $orderId): void
    {
        unset($this->orders[$orderId]);
        $this->manufacturingContributors = [];
    }

    public function forgetRule(): void
    {
        $this->rules = null;
    }

    /** JSON 里统一存 [{employee_legacy_id, share_ratio}]，读出为 employee_id => 8 位小数。 */
    public function decodeShares(mixed $value): array
    {
        $rows = is_string($value) ? (json_decode($value, true) ?: []) : (array) $value;
        $shares = [];
        foreach ($rows as $key => $row) {
            if (is_array($row)) $shares[(int) $row['employee_legacy_id']] = bcadd((string) $row['share_ratio'], '0', 8);
            else $shares[(int) $key] = bcadd((string) $row, '0', 8);
        }
        ksort($shares, SORT_NUMERIC);
        return $shares;
    }

    public static function encodeShares(array $shares): array
    {
        ksort($shares, SORT_NUMERIC);
        return array_map(fn ($id, $ratio) => ['employee_legacy_id' => (int) $id, 'share_ratio' => (string) $ratio], array_keys($shares), $shares);
    }

    private function sameIds(array $a, array $b): bool
    {
        $a = array_map('intval', $a); $b = array_map('intval', $b);
        sort($a); sort($b);
        return $a === $b;
    }
}
