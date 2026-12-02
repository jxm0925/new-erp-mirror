<?php

namespace App\Services\Erp\Manufacturing;

use App\Services\Erp\ProductionPerformanceCalculator;
use Illuminate\Support\Facades\DB;

/**
 * 提成个人份额的唯一取数口径（订单统计与月度台账共用，避免两处各算一套）。
 *
 * 优先级：订单已确认结算的快照 > 订单当前有效的人工调整 > 分摊规则（负责人固定比例、其余平分）。
 * - 结算快照锁定后，规则改动、后续参与人变化都不能再改这张订单的提成归属；
 * - 人工调整只在参与人集合与调整时一致时生效，人员变化后回到规则并提示重新调整，
 *   不能把旧比例套到新的人身上；
 * - 集中开料并入的工序仍按实际工时分（调用方传 labor 份额，这里只负责套结算快照），
 *   因为开料人员没有负责人/协同人的身份，用户本轮只确定了负责人与协同人的分法。
 * 本类只读，按请求实例缓存，不写库。
 */
final class ProductionShareResolver
{
    public const SOURCE_MFG = 'mfg_operation';
    public const SOURCE_PACKING = 'packing_operation';
    public const SOURCE_PICKING = 'pick_task';

    private bool $ruleLoaded = false;
    private ?array $rule = null;
    /** @var array<int, array{settlement: ?array, adjustments: array<string, object>}> */
    private array $orders = [];

    public function __construct(private readonly ProductionPerformanceCalculator $calc) {}

    /** 当前启用的全局规则；未设返回 null（全部参与人平分）。 */
    public function rule(): ?array
    {
        if (! $this->ruleLoaded) {
            $row = DB::table('erp_production_share_rules')->where('scope_key', 'global')->where('status', 'enabled')->first();
            $this->rule = $row ? ['id' => (int) $row->id, 'owner_share_ratio' => bcadd((string) $row->owner_share_ratio, '0', 8),
                'remainder_mode' => $row->remainder_mode, 'business_version' => (int) $row->business_version,
                'updated_by_name' => $row->updated_by_name, 'updated_at' => $row->updated_at] : null;
            $this->ruleLoaded = true;
        }
        return $this->rule;
    }

    public static function key(string $type, int $id): string
    {
        return $type.':'.$id;
    }

    /**
     * @param list<int> $ids 参与人（有效协同记录 ∪ 有计时的人）
     * @param array<int, string>|null $laborShares 非 null 表示该工序按工时分（集中开料），不套规则和人工调整
     * @return array{shares: array<int, string>, system_shares: array<int, string>, mode: string, owner_legacy_id: ?int,
     *               owner_share_ratio: ?string, adjustable: bool, adjustment: ?array, issue: ?string}
     */
    public function resolve(?int $orderId, string $type, int $sourceId, array $ids, ?int $ownerId, ?array $laborShares = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $order = $orderId ? $this->order($orderId) : ['settlement' => null, 'adjustments' => []];
        $settlement = $order['settlement'];
        $ruleRatio = $settlement ? ($settlement['rule_snapshot']['owner_share_ratio'] ?? null) : ($this->rule()['owner_share_ratio'] ?? null);
        $hasOwner = $ownerId && in_array($ownerId, $ids, true);
        $system = $laborShares ?? $this->calc->ruleShares($ids, $ownerId, $ruleRatio);
        $ownerShare = $laborShares === null && $hasOwner && count($ids) > 1 && $ruleRatio !== null ? $this->calc->ratio($ruleRatio) : null;
        $base = ['system_shares' => $system, 'owner_legacy_id' => $hasOwner ? $ownerId : null, 'owner_share_ratio' => $ownerShare,
            'adjustable' => false, 'adjustment' => null, 'issue' => null];
        $key = self::key($type, $sourceId);
        if ($settlement) {
            // 结算即锁定：快照里有这道作业就一律按快照分，结算后人员再变化也不改归属，只提示核对。
            $frozen = $settlement['shares_snapshot'][$key] ?? null;
            if ($frozen) {
                if (! $this->sameIds(array_keys($frozen['shares']), $ids)) $base['issue'] = '结算后参与人员有变化，提成仍按结算时的人员和份额计算，请核对。';
                return ['shares' => $frozen['shares'], 'mode' => 'settled'] + $base;
            }
            return ['shares' => $system, 'mode' => $laborShares === null ? 'rule' : 'labor'] + $base;
        }
        // 负责人比例按规则锁定时，只有存在 >=2 名协同人且剩余比例 > 0 才有可调空间；无规则/无负责人时 >=2 人即可调。
        $base['adjustable'] = $laborShares === null
            && ($hasOwner && $ownerShare !== null
                ? (count($ids) >= 3 && bccomp($ownerShare, '1', 8) < 0)
                : count($ids) > 1);
        $adjustment = $order['adjustments'][$key] ?? null;
        if ($adjustment && $laborShares === null) {
            $shares = $this->decodeShares($adjustment->shares);
            $base['adjustment'] = ['version_no' => (int) $adjustment->version_no, 'reason' => $adjustment->reason,
                'adjusted_by_name' => $adjustment->adjusted_by_name, 'adjusted_at' => (string) $adjustment->created_at];
            if ($this->sameIds(array_keys($shares), $ids)) return ['shares' => $shares, 'mode' => 'adjusted'] + $base;
            $base['issue'] = '调整后参与人员有变化，已按分摊规则重新计算，请重新调整。';
        }
        return ['shares' => $system, 'mode' => $laborShares === null ? 'rule' : 'labor'] + $base;
    }

    /** 订单的结算快照与当前有效调整；写入服务在同一事务里调用 forget() 后重新读取。 */
    public function order(int $orderId): array
    {
        if (! isset($this->orders[$orderId])) {
            $settlement = DB::table('erp_production_share_settlements')->where('sales_order_id', $orderId)->first();
            $snapshot = null;
            if ($settlement) {
                $raw = json_decode((string) $settlement->shares_snapshot, true) ?: [];
                $snapshot = ['id' => (int) $settlement->id, 'settled_at' => (string) $settlement->settled_at, 'settled_by_name' => $settlement->settled_by_name,
                    'rule_snapshot' => json_decode((string) $settlement->rule_snapshot, true) ?: [],
                    'shares_snapshot' => array_map(fn ($row) => array_replace($row, ['shares' => $this->decodeShares($row['shares'] ?? [])]), $raw)];
            }
            $adjustments = DB::table('erp_production_share_adjustments')->where('sales_order_id', $orderId)->where('is_current', true)->get()
                ->keyBy(fn ($row) => self::key($row->source_type, (int) $row->source_id))->all();
            $this->orders[$orderId] = ['settlement' => $snapshot, 'adjustments' => $adjustments];
        }
        return $this->orders[$orderId];
    }

    public function forget(int $orderId): void
    {
        unset($this->orders[$orderId]);
    }

    public function forgetRule(): void
    {
        $this->ruleLoaded = false;
        $this->rule = null;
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
