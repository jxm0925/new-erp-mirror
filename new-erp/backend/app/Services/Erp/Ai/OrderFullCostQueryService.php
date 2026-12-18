<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Domain\Finance\Money;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\Manufacturing\PerformanceLedgerService;
use App\Services\Erp\Manufacturing\PerformanceStatsService;
use App\Services\Erp\SalesFinanceSettlementService;
use App\Services\Erp\SalesOrderFulfillmentPolicy;
use App\Services\Erp\SalesOrderVisibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** 订单日期决定查询范围，成本与退货取这些订单截至查询时的完整事实。 */
final class OrderFullCostQueryService
{
    use OrderCostFacts;

    private const COSTS = ['goods_and_material_cost', 'packing_material_cost', 'actual_freight_cost',
        'piece_commission_cost', 'aftersales_loss_cost'];

    public function __construct(
        private readonly AiToolAccess $access,
        private readonly SalesOrderVisibilityService $visibility,
        private readonly SalesFinanceSettlementService $settlement,
    ) {}

    public function orderBreakdown(array $args, object $actor): array
    {
        [$query, $range, $page, $limit] = $this->query($args, $actor, false);

        return DB::transaction(function () use ($query, $range, $page, $limit) {
            $total = (clone $query)->count();
            $orders = $query->orderByDesc('order_date')->orderByDesc('id')->forPage($page, $limit)->get();
            $items = [];
            if ($orders->isNotEmpty()) {
                $ids = $orders->modelKeys();
                $facts = $this->facts($ids);
                $commissions = app(PerformanceLedgerService::class)->orderCommissions($ids);
                $labor = app(PerformanceStatsService::class);
                foreach ($orders as $order) {
                    $items[] = $this->breakdown($order, $facts, $commissions[$order->id] ?? [], $labor)[0];
                }
            }
            return $range + $this->page($items, $total, $page, $limit) + [
                'note' => '按订单日期筛选，排除历史导入单。净收入含客户运费，五项成本不重复计入在制材料。计件按出库月账，工时按订单实际计时归集，返工单列。',
            ];
        });
    }

    public function marginSummary(array $args, object $actor): array
    {
        [$query, $range, $page, $limit] = $this->query($args, $actor, true);
        $dimension = $args['group_by'] ?? 'product';

        return DB::transaction(function () use ($query, $range, $page, $limit, $dimension) {
            $groups = $ranking = [];
            $totals = $this->emptyGroup('all', '全部订单');
            // 从同一事务快照取销售、退货、制造和提成。账本只加载一次，避免对每张订单重复重建全厂出库链。
            $ids = (clone $query)->select('id')->pluck('id')->all();
            $commissions = app(PerformanceLedgerService::class)->orderCommissions($ids);
            $query->chunkByIdDesc(200, function ($orders) use (&$groups, &$ranking, &$totals, $commissions, $dimension) {
                $facts = $this->facts($orders->modelKeys());
                foreach ($orders as $order) {
                    [$row, $lineAmounts] = $this->breakdown($order, $facts, $commissions[$order->id] ?? []);
                    $this->accumulate($totals, $row);
                    if ($dimension === 'product') {
                        $parts = $this->productParts($row, $lineAmounts);
                    } else {
                        [$key, $name] = match ($dimension) {
                            'month' => [$order->order_date->format('Y-m'), $order->order_date->format('Y-m')],
                            'customer' => [$order->customer_id ? (string) $order->customer_id : 'name:'.$row['customer_name'], $row['customer_name']],
                            'order' => [(string) $order->id, $row['order_no']],
                        };
                        $parts = [$key => $row + ['group_name' => $name]];
                    }
                    foreach ($parts as $key => $part) {
                        $groups[$key] ??= $this->emptyGroup((string) $key, $part['group_name']);
                        $this->accumulate($groups[$key], $part);
                    }
                    if ($row['gross_profit'] !== null) {
                        $ranking[] = array_intersect_key($row, array_flip(['order_id', 'order_no', 'customer_name',
                            'net_revenue', 'total_actual_cost', 'gross_profit', 'gross_margin_percent', 'settlement_status']));
                    }
                }
            });
            $totals = $this->profit($totals);
            $alerts = [];
            foreach ($ranking as $row) {
                $loss = bccomp($row['gross_profit'], '0', 4) < 0;
                $below = $row['gross_margin_percent'] !== null && $totals['gross_margin_percent'] !== null
                    && bccomp($row['gross_margin_percent'], $totals['gross_margin_percent'], 4) < 0;
                if ($loss || $below) $alerts[] = $row + ['reason' => $loss ? '亏损' : '低于期间综合毛利率'];
            }
            // 零收入亏损单没有毛利率，仍按亏损额参加排名。其余预警按毛利率排，避免小额订单总是排在前面。
            usort($alerts, static function ($a, $b): int {
                $loss = bccomp($a['gross_profit'], '0', 4) < 0 || bccomp($b['gross_profit'], '0', 4) < 0;
                $field = $loss ? 'gross_profit' : 'gross_margin_percent';
                return bccomp($a[$field], $b[$field], 4) ?: $a['order_id'] <=> $b['order_id'];
            });
            $offset = ($page - 1) * $limit;
            $items = array_map($this->profit(...), array_values(array_slice($groups, $offset, $limit, true)));
            return $range + $this->page($items, count($groups), $page, $limit) + [
                'group_by' => $dimension, 'totals' => $totals,
                'low_margin_orders' => array_slice($alerts, $offset, $limit), 'low_margin_total' => count($alerts),
                'low_margin_has_more' => $page * $limit < count($alerts),
                'note' => '按订单日期汇总已确认及已完成的非历史订单，含暂估。亏损单按亏损额降序优先列出，其余低于期间综合毛利率的订单按毛利率升序排列。'
                    .($dimension === 'product' ? '混单按商品行归集，无法归属的整单费用、运费和尾差单列未分摊。单品毛利未扣这部分，跨组订单数不可相加。' : ''),
            ];
        });
    }

    private function query(array $args, object $actor, bool $summary): array
    {
        abort_unless($this->access->canAnalyzeCost($actor), 403, '没有成本分析权限。');
        $rules = [
            'date_from' => 'sometimes|required|date_format:Y-m-d', 'date_to' => 'sometimes|required|date_format:Y-m-d',
            'page' => 'sometimes|required|integer|between:1,1000000', 'limit' => 'sometimes|required|integer|between:1,50',
        ] + ($summary ? ['group_by' => 'sometimes|required|string|in:month,product,customer,order'] : [
            'order_id' => 'sometimes|required|integer|min:1', 'keyword' => 'sometimes|required|string|max:120',
        ]);
        foreach (['order_id', 'page', 'limit'] as $field) {
            if (is_bool($args[$field] ?? null)) throw ValidationException::withMessages([$field => '请输入整数。']);
        }
        Validator::make($args, $rules)->validate();
        if (array_diff_key($args, $rules)) throw ValidationException::withMessages(['args' => '不支持的订单成本查询参数。']);

        $query = SalesOrder::query()->where(fn ($q) => $q->where('order_source', '!=', 'legacy')
            ->orWhereNull('order_source')->orWhereNull('legacy_order_id')->orWhere('legacy_order_id', '<=', 0))
            ->select(['id', 'sales_order_no', 'customer_id', 'customer_name', 'customer_name_snapshot', 'order_date', 'order_status',
                'shipment_status', 'freight_amount', 'currency', 'base_currency', 'business_exchange_rate', 'funding_policy_snapshot',
                'short_closed_at', 'total_amount', 'final_receivable_amount', 'actual_sales_cost_amount']);
        $this->visibility->apply($query, $actor, true);
        if ($summary) $query->whereIn('order_status', ['confirmed', 'closed']);
        if (isset($args['order_id'])) $query->whereKey((int) $args['order_id']);
        if (isset($args['keyword'])) {
            $keyword = '%'.addcslashes(trim($args['keyword']), '\\%_').'%';
            $query->where(fn ($q) => $q->where('sales_order_no', 'like', $keyword)
                ->orWhere('customer_name', 'like', $keyword)->orWhere('customer_name_snapshot', 'like', $keyword));
        }

        $range = [];
        if (!isset($args['order_id']) || isset($args['date_from']) || isset($args['date_to'])) {
            $to = CarbonImmutable::parse($args['date_to'] ?? 'today');
            $from = isset($args['date_from']) ? CarbonImmutable::parse($args['date_from']) : $to->subDays($summary ? 29 : 89);
            if ($from->gt($to) || $to->gt($from->addDays(364))) {
                throw ValidationException::withMessages(['date_from' => '开始日期不得晚于结束日期，含首尾最多查询365天。']);
            }
            $range = ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()];
            $query->whereBetween('order_date', array_values($range));
        }
        return [$query, $range + ['currency' => 'CNY'], (int) ($args['page'] ?? 1), (int) ($args['limit'] ?? 10)];
    }

    private function page(array $items, int $total, int $page, int $limit): array
    {
        $more = $page * $limit < $total;
        return compact('items', 'total', 'page', 'limit') + ['has_more' => $more, 'truncated' => $more];
    }

    private function breakdown(SalesOrder $order, array $facts, array $commissions, ?PerformanceStatsService $labor = null): array
    {
        $id = (int) $order->id;
        $warnings = [];
        if ($order->order_status !== 'closed') $warnings[] = '订单尚未结清';
        if (!in_array($order->order_status, ['closed', 'confirmed'], true)) $warnings[] = '订单未生效或已取消，不计入毛利汇总';
        if (!in_array($order->shipment_status, ['shipped', 'not_required'], true)) $warnings[] = '尚未全部发货，收入按合同净应收列示，成本仅含已发生部分';
        if (isset($facts['purchase'][$id])) $warnings[] = '存在未结算采购或待验收采购';
        if (isset($facts['openCases'][$id])) $warnings[] = '存在未关闭售后单';
        if (isset($facts['openReturns'][$id])) $warnings[] = '存在未办结退货';

        $contract = $this->settlement->receivableAmount($order);
        $credit = Money::settle($facts['credits'][$id] ?? '0');
        $net = $order->order_status === 'cancelled' ? '0.00' : Money::settle(Money::maxZero(Money::sub($contract, $credit)));
        $currency = strtoupper((string) ($order->currency ?: 'CNY'));
        $rate = $currency === 'CNY' ? '1' : (string) ($order->business_exchange_rate ?? '0');
        $convertible = strtoupper((string) ($order->base_currency ?: 'CNY')) === 'CNY' && bccomp($rate, '0', 10) > 0;
        if (!$convertible) $warnings[] = '订单缺少人民币折算依据，销售净收入及毛利不可核算';
        $revenue = [
            'currency' => $currency, 'contract_receivable' => $contract, 'return_credit' => $credit,
            'customer_freight' => $order->freight_amount, 'includes_customer_freight' => true,
            'net_receivable' => $net, 'exchange_rate' => $convertible ? $rate : null,
            'net_revenue' => $convertible ? Money::settle(bcmul($net, $rate, 12)) : null, 'net_revenue_currency' => 'CNY',
        ];

        $lines = $facts['lines'][$id] ?? [];
        $byLine = $names = [];
        foreach ($lines as $l) {
            $name = $l->product_name ?: ($l->item_name ?: $l->sku_name);
            $title = $l->sku_name && $name !== $l->sku_name ? $name.' '.$l->sku_name : $name;
            $names[] = $title.' × '.rtrim(rtrim(bcadd($l->order_qty, '0', 8), '0'), '.').$l->unit_name_snapshot;
            if ($l->line_type === SalesOrderFulfillmentPolicy::DEDUCTION) continue;
            $amount = (string) ($l->amount_incl_tax ?? $l->amount ?? 0);
            if ($order->short_closed_at && SalesOrderFulfillmentPolicy::isPhysical($l->line_type)) {
                $amount = bccomp($l->order_qty, '0', 8) > 0 ? bcdiv(bcmul($amount, $l->shipped_qty, 12), $l->order_qty, 8) : '0';
            }
            $lineNet = bcsub($amount, $facts['lineCredits'][$l->id] ?? '0', 8);
            $byLine[$l->id] = [
                'key' => $l->product_id ? 'product:'.$l->product_id : ($l->item_id ? 'item:'.$l->item_id : 'name:'.$name),
                'name' => (string) $name, 'income' => $convertible ? Money::settle(bcmul($lineNet, $rate, 12)) : null,
                'goods' => '0', 'packing' => '0', 'freight' => '0', 'commission' => $commissions[$l->id] ?? '0', 'reship' => '0',
            ];
        }

        $outbound = $reversed = $freight = '0.0000';
        foreach ($facts['shipments'][$id] ?? [] as $shipment) {
            $raw = '0';
            $shipmentLines = $facts['outbound'][$shipment->id] ?? [];
            foreach ($shipmentLines as $l) {
                $raw = bcadd($raw, $l->amount, 4);
                $lineId = $l->sales_order_line_id;
                if (isset($byLine[$lineId])) $byLine[$lineId]['goods'] = bcadd($byLine[$lineId]['goods'], $l->amount, 4);
            }
            $outbound = bcadd($outbound, bccomp($raw, '0', 4) === 0 ? $shipment->actual_cost_amount : $raw, 4);
            // 单头与已发包裹表达同一笔承运费，禁止两边相加。
            $fee = bccomp($shipment->actual_freight_amount, '0', 4) > 0 ? $shipment->actual_freight_amount : ($shipment->package_freight ?? '0');
            if (bccomp($fee, '0', 4) === 0 && $shipment->delivery_mode !== 'pickup') $warnings[] = '存在承运费为零的发货单，请核实是否已登记';
            $freight = bcadd($freight, $fee, 4);
            $this->assignProductCost($byLine, collect($shipmentLines)->pluck('sales_order_line_id')->all(), 'freight', $fee);
        }
        $packing = '0.0000';
        foreach ($facts['packing'][$id] ?? [] as $material) {
            if ($material->cost_amount_snapshot === null) {
                $warnings[] = '包装材料已出库但缺少成本快照';
                continue;
            }
            $packing = bcadd($packing, $material->cost_amount_snapshot, 4);
            $contents = json_decode((string) $material->packing_content_ids, true);
            if (is_array($contents)) {
                $lineIds = array_map(fn ($key) => $facts['contents'][(int) $key] ?? null, $contents);
                $this->assignProductCost($byLine, $lineIds, 'packing', $material->cost_amount_snapshot);
            }
        }
        foreach ($facts['reversals'][$id] ?? [] as $l) {
            $reversed = bcadd($reversed, $l->amount, 4);
            $lineId = $l->sales_order_line_id;
            if (isset($byLine[$lineId])) $byLine[$lineId]['goods'] = bcsub($byLine[$lineId]['goods'], $l->amount, 4);
        }
        $goods = Money::normalize($order->actual_sales_cost_amount);
        if (Money::compare($goods, Money::settle(Money::maxZero(Money::sub($outbound, $reversed)))) !== 0) {
            $warnings[] = '订单出库净成本与明细重算不一致，采用订单权威净成本';
        }
        if ($order->shipment_status === 'shipped' && bccomp($outbound, '0', 4) === 0) $warnings[] = '已发货但出库成本为零，待核实';

        $actions = $facts['actions'][$id] ?? null;
        if ($actions?->freight_missing) $warnings[] = '存在公司承担运费但未填金额的售后处理';
        $reship = '0.0000';
        foreach ($facts['reships'][$id] ?? [] as $l) {
            if ($l->missing) $warnings[] = '售后补发已出库但缺少成本快照';
            $reship = bcadd($reship, $l->amount ?? '0', 4);
            $lineId = $l->sales_order_line_id;
            if (isset($byLine[$lineId])) $byLine[$lineId]['reship'] = bcadd($byLine[$lineId]['reship'], $l->amount ?? '0', 4);
        }
        $aftersales = ['compensation' => $actions->compensation ?? '0.0000',
            'company_freight' => $actions->freight ?? '0.0000', 'reship_cost' => $reship];
        $costs = [
            'goods_and_material_cost' => $goods,
            'packing_material_cost' => $packing,
            'actual_freight_cost' => $freight,
            'piece_commission_cost' => $this->sum($commissions),
            'aftersales_loss_cost' => $this->sum($aftersales),
        ];

        $jobs = $facts['production'][$id] ?? [];
        $materials = $wip = $unreceived = '0.0000';
        $rework = $scrap = 0;
        foreach ($jobs as $job) {
            if (!$job['is_child']) $materials = bcadd($materials, $job['net_material_cost'], 4);
            $balance = $job['unreceived_material_balance'];
            if (bccomp($balance, '0', 4) < 0) $warnings[] = '存在工单入库大于材料净耗，请复核成本调整';
            $unreceived = bcadd($unreceived, Money::maxZero($balance), 4);
            if (!in_array($job['status'], ['completed', 'closed'], true)) {
                $warnings[] = '存在未完工工单';
                // 在制工单的累计净耗与未入库余额是两种对照。已入库子件可能已随领料进入父单，只并入子单未入库部分。
                $wip = bcadd($wip, $job['is_child'] ? Money::maxZero($balance) : $job['net_material_cost'], 4);
            }
            if ($job['open_cutting']) $warnings[] = '存在未结算开料批次';
            if ($job['shared_child_unallocated']) $warnings[] = '存在共享子工单，材料投入份额未明确，未归入本单在制对照';
            if ($job['cost_status'] === 'open') $warnings[] = '制造成本尚未结清';
            $rework += $job['rework_count'];
            $scrap += $job['scrap_count'];
        }
        if (bccomp($unreceived, '0', 4) > 0) $warnings[] = '含未入库材料净耗，仅对照展示，不重复计入总成本';
        if ($jobs && !$commissions) $warnings[] = '尚无可计提的出库提成，请核实发货进度、计件定额与参与人';
        if ($commissions && !isset($facts['settledShares'][$id])) $warnings[] = '计件提成份额尚未确认结算';
        $status = $warnings ? 'provisional' : 'settled';
        if ($rework || $scrap) $warnings[] = "存在返工记录 {$rework} 次，已审核报废 {$scrap} 次";

        $row = $this->profit([
            'order_id' => $id, 'order_no' => $order->sales_order_no,
            'customer_name' => $order->customer_name_snapshot ?: $order->customer_name,
            'order_date' => $order->order_date?->toDateString(), 'status' => $order->order_status,
            'items_summary' => implode('、', $names), 'currency' => 'CNY',
            'revenue' => $revenue, 'net_revenue' => $revenue['net_revenue'], 'cost_breakdown' => $costs,
            'settlement_status' => $status, 'settlement_label' => $status === 'settled' ? '已结清' : '暂估/含在制',
            'warnings' => array_values(array_unique($warnings)),
        ]);
        if ($labor) {
            // 工时采用订单工时统计的实记时段（含备货、开料、包装、拣配）。不取该页面的未发货预估提成。
            $time = $labor->order($id, false)['totals'];
            $minutes = Money::normalize((string) $time['labor_minutes'], 1);
            $row += [
                'goods_and_material_details' => ['actual_sales_cost_amount' => $goods, 'outbound_cost' => $outbound, 'return_reversal' => $reversed,
                    'work_order_material_net' => $materials, 'work_in_progress_material_net' => $wip,
                    'unreceived_material_balance' => $unreceived,
                    'note' => '工单净耗为领料减已审核退料加开料净耗。在制取未完工主单累计净耗和未完工子单未入库部分，未入库余额另扣已确认入库和处置损失。三项仅供对照。',
                    'work_orders' => array_values($jobs)],
                'aftersales_details' => $aftersales, 'actual_labor_minutes' => $minutes,
                'actual_labor_hours' => Money::normalize(bcdiv($minutes, '60', 8)),
                'rework_labor_minutes' => Money::normalize((string) $time['rework_minutes'], 1),
            ];
        }
        return [$row, $byLine];
    }

    private function sum(array $values): string
    {
        return array_reduce($values, fn ($sum, $amount) => bcadd($sum, $amount, 4), '0.0000');
    }

    /** 发货单或包装作业全部明细都指向同一商品时才能归到该商品，否则由未分摊组保留。 */
    private function assignProductCost(array &$lines, array $ids, string $field, string $amount): void
    {
        $first = reset($ids);
        if (!$first || !isset($lines[$first])) return;
        foreach ($ids as $id) {
            if (($lines[$id]['key'] ?? null) !== $lines[$first]['key']) return;
        }
        $lines[$first][$field] = bcadd($lines[$first][$field], $amount, 4);
    }

    private function profit(array $row): array
    {
        $cost = $this->sum($row['cost_breakdown']);
        $income = $row['net_revenue'];
        $profit = $income === null ? null : bcsub($income, $cost, 4);
        $margin = $income === null || bccomp($income, '0', 4) === 0 ? null
            : Money::normalize(bcdiv(bcmul($profit, '100', 4), $income, 8));
        return $row + ['total_actual_cost' => $cost, 'gross_profit' => $profit, 'gross_margin_percent' => $margin];
    }

    private function emptyGroup(string $key, ?string $name): array
    {
        return ['group_key' => $key, 'group_name' => $name, 'order_count' => 0, 'provisional_count' => 0,
            'missing_exchange_rate_count' => 0, 'net_revenue' => '0.0000', 'cost_breakdown' => array_fill_keys(self::COSTS, '0.0000')];
    }

    private function accumulate(array &$group, array $part): void
    {
        $group['order_count']++;
        if ($part['settlement_status'] === 'provisional') $group['provisional_count']++;
        if ($part['net_revenue'] === null) {
            $group['net_revenue'] = null;
            $group['missing_exchange_rate_count']++;
        } elseif ($group['net_revenue'] !== null) {
            $group['net_revenue'] = bcadd($group['net_revenue'], $part['net_revenue'], 4);
        }
        foreach (self::COSTS as $key) {
            $group['cost_breakdown'][$key] = bcadd($group['cost_breakdown'][$key], $part['cost_breakdown'][$key], 4);
        }
    }

    /** 单品单取整单，混单的共同费用不按自定比例分摊。保留单头与商品行差额，保证五项逐项守恒。 */
    private function productParts(array $row, array $lines): array
    {
        $parts = [];
        $remaining = $row;
        foreach ($lines as $line) {
            $key = $line['key'];
            $parts[$key] ??= [
                'group_name' => $line['name'], 'settlement_status' => $row['settlement_status'],
                'net_revenue' => '0.0000', 'cost_breakdown' => array_fill_keys(self::COSTS, '0.0000'),
            ];
            if ($line['income'] !== null) {
                $parts[$key]['net_revenue'] = bcadd($parts[$key]['net_revenue'], $line['income'], 4);
                $remaining['net_revenue'] = bcsub($remaining['net_revenue'], $line['income'], 4);
            } else {
                $parts[$key]['net_revenue'] = null;
            }
            foreach (['goods_and_material_cost' => 'goods', 'packing_material_cost' => 'packing', 'actual_freight_cost' => 'freight',
                'piece_commission_cost' => 'commission', 'aftersales_loss_cost' => 'reship'] as $cost => $field) {
                $parts[$key]['cost_breakdown'][$cost] = bcadd($parts[$key]['cost_breakdown'][$cost], $line[$field], 4);
                $remaining['cost_breakdown'][$cost] = bcsub($remaining['cost_breakdown'][$cost], $line[$field], 4);
            }
        }
        if (count($parts) === 1) {
            $key = array_key_first($parts);
            return [$key => $row + ['group_name' => $parts[$key]['group_name']]];
        }
        if (!$parts || $remaining['net_revenue'] === null || bccomp($remaining['net_revenue'], '0', 4) !== 0
            || array_filter($remaining['cost_breakdown'], fn ($v) => bccomp($v, '0', 4) !== 0)) {
            $parts['unallocated'] = $remaining + ['group_name' => '订单级未分摊及尾差'];
        }
        return $parts;
    }
}
