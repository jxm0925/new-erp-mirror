<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\ProductionPerformanceCalculator;
use Illuminate\Support\Facades\DB;

/**
 * 订单提成与工时（只读统计）。按“用了多少取多少”把每张订单真正用到的工时、提成归集起来：
 * - 订单工单自己做的：工单的工序工时、提成全部算这张订单；
 * - 用了库存里备货工单做的架子、电箱（或直接发了备货整机）：按库存批次号（= 当初工单号）找到那批工单，
 *   工时按消耗占比分摊；计件按冻结单价乘有效数量，比例按折后金额、费率与归属占比计算，
 *   再按那批工序的参与人份额分到人（负责人按分摊规则固定比例、其余平分，订单可人工调整，见 ProductionShareResolver；并入集中开料的工序仍按工时）；
 * - 现开的半成品工单同理，按半成品自己的路线工序统计；
 * - 期初、外购入库等没有生产记录的库存不计。
 * 生产计提与订单确认按全厂策略或已确认的历史策略执行；工作量独立归集。
 * 返工工时（返工计时、总装退回不良开的返工工单）单独列出，不参与提成分配，也不算进正常工时。
 */
final class PerformanceStatsService
{
    private const SKIP_TYPES = ['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'];
    private const MAX_DEPTH = 6;
    private const SOURCE_LABELS = ['sales_order' => '订单工单', 'stock' => '备货工单', 'work_order' => '半成品工单', 'rework' => '返工工单'];

    private array $woCache = [];
    private array $itemTypes = [];
    private array $shipped = [];
    private array $scrapCounts = [];

    public function __construct(private readonly ProductionPerformanceCalculator $calc, private readonly ProductionShareResolver $shares, private readonly PerformanceStages $stages) {}

    public function index(array $filters, bool $amounts): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $page = DB::table('erp_sales_orders as o')
            ->where(function ($w) {
                $w->whereExists(fn ($s) => $s->selectRaw('1')->from('erp_mfg_work_orders as wo')->whereColumn('wo.sales_order_id', 'o.id'))
                    ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('erp_cancellation_production_dispositions as d')->whereColumn('d.sales_order_id', 'o.id'))
                    ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('erp_sales_shipments as sh')->whereColumn('sh.sales_order_id', 'o.id')
                        ->where('sh.shipment_status', '!=', 'cancelled'));
            })
            ->when($keyword !== '', fn ($q) => $q->where(fn ($w) => $w->where('o.sales_order_no', 'like', "%{$keyword}%")
                ->orWhere('o.customer_name', 'like', "%{$keyword}%")))
            ->orderByDesc('o.id')
            ->paginate(min(30, max(1, (int) ($filters['per_page'] ?? 10))), ['o.id'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $rows = [];
        $this->shares->preloadOrders(array_column($page->items(), 'id'));
        foreach ($page->items() as $row) {
            $d = $this->order((int) $row->id, $amounts, array_intersect_key($filters, ['production_stage_id' => true]));
            $rows[] = ['id' => $d['order']['id'], 'sales_order_no' => $d['order']['sales_order_no'], 'customer_name' => $d['order']['customer_name'],
                'order_date' => $d['order']['order_date'], 'status' => $d['status'], 'status_label' => $d['status_label'],
                'settlement_trigger' => $d['settlement_trigger'], 'settlement_trigger_label' => $d['settlement_trigger_label'],
                'goods_amount' => $d['totals']['goods_amount'], 'performance_amount' => $d['totals']['performance_amount'],
                'labor_minutes' => $d['totals']['labor_minutes'], 'rework_minutes' => $d['totals']['rework_minutes'], 'employee_count' => count($d['employees']), 'issue_count' => count($d['issues'])];
        }
        return PerformanceAccrual::summary($this->shares->policyForOrder(null))
            + ['stages' => $this->stages->options(), 'data' => $rows, 'total' => $page->total(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    public function order(int $id, bool $amounts, array $laborFilters = [], ?array &$packingSnapshot = null): array
    {
        $order = DB::table('erp_sales_orders')->where('id', $id)->first();
        if (! $order) throw new WorkOrderDomainException('order_not_found', '订单不存在。', 404);
        $stageId = isset($laborFilters['production_stage_id']) ? (int) $laborFilters['production_stage_id'] : null;
        $issues = [];
        $foreign = strtoupper((string) ($order->currency ?: 'CNY')) !== strtoupper((string) ($order->base_currency ?: 'CNY'));
        $rate = ! $foreign ? '1' : (bccomp((string) ($order->business_exchange_rate ?? 0), '0', 10) > 0 ? (string) $order->business_exchange_rate : null);
        $policy = $this->shares->policyForOrder($id);
        $trigger = $policy['settlement_trigger'];
        $basis = [];
        $fixedPools = [];
        $creditedPieces = [];
        $lines = DB::table('erp_sales_order_lines')->where('sales_order_id', $id)->where('line_status', '!=', 'removed')->orderBy('sort_order')->orderBy('id')->get();
        $shippedByLine = $this->shippedLines($id)->groupBy('sales_order_line_id')
            ->map(fn ($rows) => ['sales_qty' => $rows->reduce(fn ($sum, $r) => bcadd($sum, (string) $r->sales_qty, 8), '0')])->all();
        $readiness = $this->calc->shipmentReadiness($lines->map(fn ($l) => (array) $l)->all(), $shippedByLine);
        $goods = array_column($readiness['lines'], null, 'sales_order_line_id');
        $complete = $goods !== [];
        $hasShipment = false;
        foreach ($this->shippedLines($id) as $row) {
            if (! isset($goods[$row->sales_order_line_id]) || bccomp($row->base_qty, '0', 8) <= 0) continue;
            $hasShipment = true;
            // 完工策略下，后续发运只有新增的包装、拣配等作业才能重开，不能靠同一产出再确认一次。
            if ($trigger !== 'work_order_completed') $basis['shipment_line:'.$row->id] = $row->base_qty;
        }
        $employees = [];
        $out = [];
        $goodsAmount = '0';
        $blocks = [];
        if (array_filter($goods, fn ($g) => $g['quantity_conflict'])) $blocks[] = '已出库数量超过有效订单数量，请核对。';
        foreach ($lines as $line) {
            if (in_array($line->line_type, self::SKIP_TYPES, true) || $line->line_status === 'cancelled') continue;
            $qty = bccomp((string) ($line->item_base_required_qty ?? 0), '0', 8) > 0 ? (string) $line->item_base_required_qty : (string) $line->order_qty;
            if (bccomp($qty, '0', 8) <= 0) continue;
            $amount = $rate === null || $line->amount_incl_tax === null ? null : bcmul((string) $line->amount_incl_tax, $rate, 12);
            if ($amount !== null) $goodsAmount = bcadd($goodsAmount, $amount, 12);
            $ctx = ['amount' => $amount, 'amount_visible' => $amounts, 'qty' => $qty, 'issues' => &$issues,
                'employees' => &$employees, 'blocks' => &$blocks, 'order_id' => $id, 'stage_id' => $stageId,
                'basis' => &$basis, 'complete' => &$complete, 'policy' => $policy,
                'fixed_pools' => &$fixedPools, 'credited_pieces' => &$creditedPieces, 'packing_snapshot' => &$packingSnapshot];
            $sources = [];
            $covered = '0';
            $shippedQty = '0';
            $demand = $trigger === 'work_order_completed' ? PerformanceAccrual::demand($line, $qty) : $qty;
            foreach ($this->lineSources($line, $demand, $trigger === 'work_order_completed') as $src) {
                if ($src['kind'] === 'shipped') $shippedQty = bcadd($shippedQty, $src['qty'], 8);
                $covered = bcadd($covered, $src['qty'], 8);
                $fraction = bcdiv($src['qty'], $qty, 12);
                if (! $src['wo']) {
                    $sources[] = ['kind' => $src['kind'], 'kind_label' => $src['label'], 'work_order_id' => null, 'batch_no' => $src['batch_no'],
                        'used_qty' => $this->num($src['qty']), 'note' => '此库存无生产记录，发货作业的工时和提成另列。', 'operations' => [], 'children' => []];
                    continue;
                }
                // 根计划：半成品单独销售用发货行上冻结的计划；其余用产出工单冻结的计划。
                $ctx['root_plan'] = $src['shipment_plan'] ?? null
                    ? (is_array($src['shipment_plan']) ? $src['shipment_plan'] : json_decode((string) $src['shipment_plan'], true))
                    : (is_string($src['wo']->performance_plan ?? null) ? json_decode($src['wo']->performance_plan, true) : null);
                $ctx['source_shipped'] = $src['kind'] === 'shipped';
                $ctx['source_month'] = $src['month'] ?? '';
                $sources[] = ['kind' => $src['kind'], 'kind_label' => $src['label']] + $this->node($src['wo'], $src['qty'], $fraction, $ctx, 0, [], '', $src['unit_ids'] ?? null, $src['qty']);
            }
            if ($trigger === 'work_order_completed' && isset($goods[$line->id])) {
                // 有效需求中未被生产覆盖的部分（含纯外购）必须已有真实出库，不能用另一行的完工替代。
                if (bccomp($covered, $demand, 8) < 0) $complete = false;
            }
            $packing = $this->packing($line, $ctx);
            $returned = (float) DB::table('erp_sales_return_receipt_items as ri')->join('erp_sales_return_items as i', 'i.id', '=', 'ri.sales_return_item_id')
                ->join('erp_sales_returns as sr', 'sr.id', '=', 'i.sales_return_id')->where('i.sales_order_line_id', $line->id)->where('sr.return_status', '!=', 'cancelled')
                ->whereNotIn('ri.id', DB::table('erp_sales_return_dispositions')->whereColumn('target_receipt_item_id', '!=', 'source_receipt_item_id')->whereNotNull('target_receipt_item_id')->select('target_receipt_item_id'))
                ->sum(DB::raw('ri.received_base_qty - ri.rejected_base_qty'));
            if ($returned > 0.0001) $issues[] = "{$line->item_name}：客户退货 ".$this->num((string) $returned).'（只记录，不扣工时和提成；售后按责任手动处理）。';
            if (bccomp($covered, $demand, 8) < 0) $issues[] = "{$line->item_name}：还有 ".$this->num(bcsub($demand, $covered, 8)).' 没有生产或发货来源（还没开工单或还没发货），这部分暂不统计。';
            $out[] = ['sales_order_line_id' => (int) $line->id, 'line_no' => $line->line_no, 'product_name' => $line->product_name, 'sku_name' => $line->sku_name,
                'item_name' => $line->item_name, 'qty' => $this->num($qty), 'amount' => $amounts && $amount !== null ? $this->calc->round($amount) : null,
                'shipped_qty' => $this->num($shippedQty),
                'pending_qty' => $this->num(bccomp($qty, $shippedQty, 8) > 0 ? bcsub($qty, $shippedQty, 8) : '0'), 'returned_qty' => round($returned, 4),
                'sources' => $sources, 'packing' => $packing];
        }
        $employeeRows = array_values($employees);
        usort($employeeRows, fn ($a, $b) => $b['labor_minutes'] <=> $a['labor_minutes']);
        $perfTotal = '0';
        $laborTotal = 0.0;
        $reworkTotal = 0.0;
        foreach ($employeeRows as &$e) {
            $perfTotal = bcadd($perfTotal, $e['performance_amount'], 12);
            $laborTotal += $e['labor_minutes'];
            $reworkTotal += $e['rework_minutes'];
            $e['labor_minutes'] = round($e['labor_minutes'], 2);
            $e['rework_minutes'] = round($e['rework_minutes'], 1);
            $e['performance_amount'] = $amounts ? $this->calc->round($e['performance_amount']) : null;
        }
        unset($e);
        if ($trigger === 'work_order_completed') {
            // 按销售行已分配完的数量可能遮住同一行的另一张工单，因此还要核对所有未取消的关联工单。
            $related = DB::table('erp_mfg_work_orders')->where('sales_order_id', $id)->whereNull('rework_of_work_order_id')
                ->whereIn('sales_order_line_id', array_keys($goods))->where('status', '!=', 'cancelled')->get();
            // 尚未领料的半成品没有消耗事件，也必须等待关联工单完工。按层读取并用已见集合避免循环。
            $seen = [];
            while ($complete && $related->isNotEmpty()) {
                $complete = $related->every(fn ($wo) => PerformanceAccrual::complete($wo));
                if (! $complete) break;
                $parentIds = $related->pluck('id')->all();
                $seen = array_merge($seen, $parentIds);
                $related = DB::table('erp_mfg_work_orders')->whereIn('id', DB::table('erp_mfg_work_order_links')
                    ->whereIn('parent_work_order_id', $parentIds)->select('child_work_order_id'))
                    ->whereNull('rework_of_work_order_id')->whereNotIn('id', $seen)->where('status', '!=', 'cancelled')->get();
            }
        }
        [$ready, $readyLabel, $waitingLabel] = match ($trigger) {
            'partial_shipped' => [$hasShipment, '已发批次可结算', '尚未发货'],
            'work_order_completed' => [$complete, '完工可结算', '待生产完工或直发出库'],
            default => [$readiness['entire_order_shipped'], '已全部发货，可结算', '未全部发货'],
        };
        $settleable = $ready && ! $blocks && $order->order_status !== 'cancelled';
        ksort($basis);
        $settled = $this->shares->order($id)['settlement'];
        $confirmed = $this->shares->isSettled($id, $basis);
        $operationRows = [];
        $seenOperations = [];
        foreach ($out as &$line) {
            // 只投影已取回的树，不增加查询；保留 sources/packing 给原有消费方。
            $line['detail_rows'] = $this->detailRows($line);
            foreach ($line['detail_rows'] as $row) {
                if ($row['kind'] !== 'op') continue;
                $source = $row['share_source'] ?? null;
                $key = $source ? $source['type'].':'.$source['id'] : 'row:'.count($operationRows);
                if (isset($seenOperations[$key])) {
                    $i = $seenOperations[$key];
                    if (! $operationRows[$i]['settlement_eligible'] && $row['settlement_eligible']) $operationRows[$i] = $row;
                    continue;
                }
                $seenOperations[$key] = count($operationRows);
                $operationRows[] = $row;
            }
        }
        unset($line);
        return PerformanceAccrual::summary($policy) + [
            'stages' => $this->stages->options(), 'production_stage_id' => $stageId,
            'order' => ['id' => (int) $order->id, 'sales_order_no' => $order->sales_order_no, 'customer_name' => $order->customer_name,
                'order_date' => $order->order_date, 'currency' => $order->currency, 'exchange_rate' => $amounts && $foreign ? $rate : null],
            'status' => $settleable ? 'settleable' : 'estimate',
            'status_label' => $confirmed ? '已确认结算' : ($settleable ? $readyLabel : ($ready ? '暂不可结算' : $waitingLabel)),
            'readiness' => ['goods_lines_total' => $readiness['goods_lines_total'], 'fully_shipped_lines' => $readiness['fully_shipped_lines']],
            'settlement_basis' => $basis,
            'lines' => $out, 'employees' => $employeeRows,
            'operation_rows' => $operationRows,
            'adjustable_operations' => array_values(array_filter($operationRows, fn ($row) => $row['share_adjustable'] && $row['share_source'])),
            'totals' => ['goods_amount' => $amounts && $rate !== null ? $this->calc->round($goodsAmount) : null,
                'performance_amount' => $amounts ? $this->calc->round($perfTotal) : null, 'labor_minutes' => round($laborTotal, 2),
                'rework_minutes' => round($reworkTotal, 1)],
            'issues' => array_values(array_unique($issues)), 'amount_visible' => $amounts,
            'block_reasons' => array_values(array_unique($blocks)),
            'change_labor' => app(OrderChangeLaborService::class)->order($id, $laborFilters),
            'share_rule' => ['owner_share_ratio' => $policy['owner_share_ratio'], 'share_mode' => $policy['share_mode'], 'remainder_mode' => 'equal'],
            'share_settlement' => ['settled' => $confirmed, 'previous_settled' => (bool) $settled,
                'settled_at' => $settled['settled_at'] ?? null, 'settled_by_name' => $settled['settled_by_name'] ?? null],
        ];
    }

    /** 保留原展示顺序、层级和返工说明，PC 不再重复遍历生产来源树。 */
    private function detailRows(array $line): array
    {
        $rows = [];
        $walk = function (array $node, int $level) use (&$walk, &$rows): void {
            $sourceLabel = ($node['source_label'] ?? null) ?: '库存';
            $label = ! $level && ! empty($node['kind_label']) ? $node['kind_label'].' · '.$sourceLabel : $sourceLabel;
            $header = array_replace($node, ['kind' => 'wo', 'level' => $level, 'source_label' => $label]);
            unset($header['operations'], $header['children'], $header['notes'], $header['rework_orders']);
            $rows[] = $header;
            if (! empty($node['note'])) $rows[] = ['kind' => 'note', 'level' => $level, 'text' => $node['note']];
            foreach ($node['operations'] ?? [] as $operation) $rows[] = $this->flatOperation($operation, $level);
            foreach ($node['notes'] ?? [] as $text) $rows[] = ['kind' => 'note', 'level' => $level, 'text' => $text];
            foreach ($node['rework_orders'] ?? [] as $rework) {
                $rows[] = ['kind' => 'wo', 'level' => $level + 1, 'work_order_id' => $rework['work_order_id'],
                    'work_order_no' => $rework['work_order_no'], 'source_label' => '返工工单', 'item_name' => $rework['item_name']];
                $rows[] = ['kind' => 'note', 'level' => $level + 1, 'rework' => $rework];
            }
            foreach ($node['children'] ?? [] as $child) $walk($child, $level + 1);
        };
        foreach ($line['sources'] ?? [] as $source) $walk($source, 0);
        if (! empty($line['packing'])) {
            $rows[] = ['kind' => 'wo', 'level' => 0, 'source_label' => '发货执行', 'work_order_no' => '', 'batch_no' => '发货作业', 'item_name' => ''];
            foreach ($line['packing'] as $operation) $rows[] = $this->flatOperation($operation, 0);
        }
        return $rows;
    }

    private function flatOperation(array $operation, int $level): array
    {
        return array_replace($operation, ['kind' => 'op', 'level' => $level, 'adjustment_policy' => $this->adjustmentPolicy($operation)]);
    }

    /** 仅把权威分成结果转为编辑基点，不重新推导规则或改动已结算/人工调整份额。 */
    private function adjustmentPolicy(array $operation): array
    {
        $fixedOwner = ! empty($operation['owner_legacy_id']) && ($operation['owner_share_ratio'] ?? null) !== null;
        $ownerBps = $fixedOwner ? (int) round($operation['owner_share_ratio'] * 10000) : 0;
        $rows = [];
        $lastEditable = null;
        $systemTotal = 0;
        foreach ($operation['employees'] ?? [] as $employee) {
            if (($employee['share_eligible'] ?? true) === false) continue;
            $owner = ! empty($operation['owner_legacy_id']) && (int) $employee['employee_legacy_id'] === (int) $operation['owner_legacy_id'];
            $locked = $fixedOwner && $owner;
            $systemBps = $locked ? $ownerBps : (int) round(($employee['system_share_ratio'] ?? 0) * 10000);
            if (! $locked) $lastEditable = count($rows);
            $systemTotal += $systemBps;
            $rows[] = ['employee_legacy_id' => $employee['employee_legacy_id'], 'employee_name' => $employee['employee_name'],
                'is_owner' => $owner, 'locked' => $locked, 'system_basis_points' => $systemBps,
                'basis_points' => $locked ? $ownerBps : (int) round(($employee['share_ratio'] ?? 0) * 10000),
                'labor_minutes' => $employee['labor_minutes'] ?? 0];
        }
        // 沿用 PC 已确认口径：默认份额尾差由最后一名可编辑人员承接，负责人锁定份额不动。
        if ($lastEditable !== null) $rows[$lastEditable]['system_basis_points'] += 10000 - $systemTotal;
        if (empty($operation['share_adjustment'])) {
            foreach ($rows as &$row) $row['basis_points'] = $row['system_basis_points'];
            unset($row);
        }
        return ['has_fixed_owner' => $fixedOwner, 'owner_basis_points' => $ownerBps, 'total_basis_points' => 10000, 'rows' => $rows];
    }

    /** 这一行商品由哪些工单产出：已发货的按发货批次号找工单；还没发货的按订单工单预估。 */
    private function lineSources(object $line, string $qty, bool $completion): array
    {
        $sources = [];
        $shippedByBatch = [];
        $identified = [];
        // 同一批次的多次发货可能冻结不同方案，来源必须保留到发货行。
        foreach ($this->shippedLines((int) $line->sales_order_id)->where('sales_order_line_id', $line->id) as $shipment) {
            $q = (string) $shipment->base_qty;
            $wo = $shipment->batch_no ? $this->woByBatch((string) $shipment->batch_no, (int) $shipment->item_id) : null;
            $unitIds = null;
            if ($wo) {
                $shippedByBatch[$wo->id] = bcadd($shippedByBatch[$wo->id] ?? '0', $q, 8);
                $unitIds = $this->shipmentUnitIds($wo, $shipment, (int) $line->sales_order_id, $identified);
            }
            $sources[] = ['kind' => 'shipped', 'label' => $wo && $wo->source_type !== 'sales_order' ? '已发货（用库存现货）' : '已发货',
                'wo' => $wo, 'qty' => $q, 'batch_no' => $shipment->batch_no, 'shipment_plan' => $shipment->performance_plan ?? null,
                'month' => substr((string) $shipment->shipped_on, 0, 7),
                'unit_ids' => $unitIds];
        }
        $left = bcsub($qty, array_reduce($sources, fn ($s, $r) => bcadd($s, $r['qty'], 8), '0'), 8);
        $orderWos = DB::table('erp_mfg_work_orders')->where('sales_order_line_id', $line->id)->where('source_type', 'sales_order')
            ->where('status', '!=', 'cancelled')->orderBy('id')->get();
        foreach ($orderWos as $wo) {
            if (bccomp($left, '0', 8) <= 0) break;
            $this->woCache[$wo->id] = $wo;
            $output = $completion ? PerformanceAccrual::goodOutput($wo, $this->scrapped($wo)) : $this->output($wo);
            $remain = bcsub($output, $shippedByBatch[$wo->id] ?? '0', 8);
            if (bccomp($remain, '0', 8) <= 0) continue;
            if (bccomp($remain, $left, 8) > 0) $remain = $left;
            $left = bcsub($left, $remain, 8);
            $sources[] = ['kind' => 'pending', 'label' => $completion ? '未发货（按完工进度计提）' : '未发货（按订单工单预估）',
                'wo' => $wo, 'qty' => $remain, 'batch_no' => $wo->work_order_no,
                'unit_ids' => array_values(array_diff(CancellationProductionService::salesDemandUnitIds((int) $wo->id), $identified[$wo->id] ?? []))];
        }
        return $sources;
    }

    /** 一张工单的工序工时/提成，以及它用到的半成品来源（递归）。$positionPath 是这张工单在根 BOM 里的位置路径，空串表示根工单本身。 */
    private function node(object $wo, string $used, string $fraction, array &$ctx, int $depth, array $path, ?string $positionPath, ?array $unitIds, string $pieces, bool $fromStock = false): array
    {
        $isRoot = $depth === 0;
        $scrapped = $this->scrapped($wo);
        $output = $this->output($wo);
        // 工时按“合格 + 报废”平摊，报废那部分单独列出，不摊给订单。
        $base = in_array($wo->status, ['completed', 'closed'], true) ? bcadd($output, $scrapped, 8) : (bccomp($output, $scrapped, 8) > 0 ? $output : $scrapped);
        // 领用备货件还不是销售出库。该件及其下级只能随实际发货计提，待发部分也不占合格产出额度。
        $fromStock = $fromStock || $wo->source_type === 'stock';
        $onCompletion = ! $fromStock && $ctx['policy']['settlement_trigger'] === 'work_order_completed';
        $finished = PerformanceAccrual::complete($wo);
        if ($onCompletion && ! $finished) $ctx['complete'] = false;
        // 一张工单被拆成多个出库批次或多个位置使用时，共享同一份合格产出上限。
        $credited = $ctx['credited_pieces'][$wo->id] ?? '0';
        $pieces = PerformanceAccrual::minimum($pieces, bcsub(PerformanceAccrual::goodOutput($wo, $scrapped), $credited, 12));
        if ($ctx['source_shipped'] || $onCompletion) $ctx['credited_pieces'][$wo->id] = bcadd($credited, $pieces, 12);
        $laborRatio = bccomp($base, '0', 8) > 0 ? min(1.0, (float) bcdiv($used, $base, 10)) : 0.0;
        $legacy = OrderChangeLaborService::legacyUnitIds((int) $wo->id);
        // 旧工单台账不完整时按实物数量分配，不能把同一份工时完整记到已发、待发两个切片。
        if ($unitIds !== null && count($legacy) < (float) $output && count($unitIds) === count($legacy)) $unitIds = null;
        $scopeFraction = $unitIds === null ? 1 : min(1.0, (float) $used / max(1, count($unitIds)));
        $operations = [];
        $ops = DB::table('erp_mfg_work_order_operations')->where('work_order_id', $wo->id)->where('execution_context', 'production')->orderBy('sequence')->get();
        $sessionsOf = fn (bool $rework) => DB::table('erp_mfg_labor_sessions')->where('work_order_id', $wo->id)->where('status', '!=', 'active')
            ->where('is_rework', $rework)->get()->map(function ($session) use ($unitIds, $scopeFraction, $legacy) {
                $session->m = (float) $session->labor_minutes;
                $session->scoped_m = $unitIds === null ? null : $session->m * $this->scopeRatio($session, $unitIds, $legacy) * $scopeFraction;
                return $session;
            })->groupBy('work_order_operation_id');
        $sessions = $sessionsOf(false);
        $reworkSessions = $sessionsOf(true);
        $participants = DB::table('erp_mfg_task_participants')->where('work_order_id', $wo->id)->where('lane', 'normal')->where('is_active', true)->get()->groupBy('work_order_operation_id');
        $contributors = $this->shares->manufacturingContributors($ops->pluck('id')->all());
        $runAllocs = DB::table('erp_mfg_cutting_run_allocations as a')->join('erp_mfg_cutting_runs as r', 'r.id', '=', 'a.cutting_run_id')
            ->where('a.work_order_id', $wo->id)->where('r.status', 'finished')
            ->select(['a.*', 'r.run_no'])->selectRaw('a.pieces AS n, a.labor_minutes AS m')->get()->groupBy('work_order_operation_id');
        $notes = [];
        $usePlan = ! $isRoot || ($ctx['root_plan']['source'] ?? null) === 'alone_sale';
        $rates = app(PerformancePlanRateService::class);
        $occMap = $usePlan ? $rates->occurrenceMap($wo) : [];
        foreach ($ops as $op) {
            $price = $usePlan
                ? $rates->productionPlanRate($wo, $op, $ctx['root_plan'], $positionPath, $occMap[$op->id]['occurrence'] ?? null)
                : PerformancePlanRateService::pricing((array) $op);
            $people = [];
            $ownerId = null;
            $activeIds = [];
            foreach ($participants->get($op->id, collect()) as $p) {
                $pid = (int) $p->employee_legacy_id;
                $people[$pid] = ['name' => $p->employee_name, 'minutes' => 0.0];
                $activeIds[] = $pid;
                if ($p->role === 'owner') $ownerId = $pid;
            }
            $source = ['type' => ProductionShareResolver::SOURCE_MFG, 'id' => (int) $op->id, 'owner_id' => $ownerId, 'active_ids' => array_values(array_unique($activeIds)), 'labor' => false];
            foreach ($sessions->get($op->id, collect()) as $s) {
                $people[(int) $s->employee_legacy_id] ??= ['name' => $s->employee_name, 'minutes' => 0.0];
                $people[(int) $s->employee_legacy_id]['minutes'] += (float) $s->m;
                if ($unitIds !== null) $people[(int) $s->employee_legacy_id]['attributed_minutes'] = ($people[(int) $s->employee_legacy_id]['attributed_minutes'] ?? 0) + $s->scoped_m;
            }
            foreach ($contributors[$op->id] ?? [] as $id => $person) {
                $people[$id] ??= ['name' => $person['name'], 'minutes' => 0.0];
                $source['active_ids'][] = $id;
            }
            // 集中开料：这道下料用了开料记录的件，带过来的工时按开料的人各自实际计时占比分到人，提成和本道计时的人一起按工时分。
            foreach ($runAllocs->get($op->id, collect()) as $a) {
                $runPeople = DB::table('erp_mfg_cutting_run_sessions')->where('cutting_run_id', $a->cutting_run_id)->whereNotNull('ended_at')
                    ->groupBy('employee_legacy_id', 'employee_name')->selectRaw('employee_legacy_id, employee_name, SUM(labor_minutes) AS m')->get();
                $runTotal = (float) $runPeople->sum('m');
                // 集中开料人员没有负责人/协同人身份，这道工序整体仍按实际工时分（见 ProductionShareResolver 说明）。
                $source['labor'] = true;
                foreach ($runPeople as $rp) {
                    $people[(int) $rp->employee_legacy_id] ??= ['name' => $rp->employee_name, 'minutes' => 0.0];
                    $people[(int) $rp->employee_legacy_id]['minutes'] += $runTotal > 0 ? (float) $a->m * (float) $rp->m / $runTotal : 0;
                    if ($unitIds !== null) $people[(int) $rp->employee_legacy_id]['attributed_minutes'] = ($people[(int) $rp->employee_legacy_id]['attributed_minutes'] ?? 0)
                        + ($runTotal > 0 ? (float) $a->m * (float) $rp->m / $runTotal : 0) * $this->scopeRatio($a, $unitIds, $legacy) * $scopeFraction;
                }
                $notes[] = "{$op->operation_name}用了集中开料 {$a->run_no} 的 ".(int) $a->n.' 件，按件数带过来 '.round((float) $a->m, 1).' 分钟开料工时。';
            }
            $rework = [];
            foreach ($reworkSessions->get($op->id, collect()) as $s) {
                $rework[(int) $s->employee_legacy_id] ??= ['name' => $s->employee_name, 'minutes' => 0.0];
                $rework[(int) $s->employee_legacy_id]['minutes'] += (float) $s->m;
                if ($unitIds !== null) $rework[(int) $s->employee_legacy_id]['attributed_minutes'] = ($rework[(int) $s->employee_legacy_id]['attributed_minutes'] ?? 0) + $s->scoped_m;
            }
            // 旧备货工序可能只有完工状态和参与人。完工是作业依据，真正计提仍须随产品出库。
            $operationDone = PerformanceAccrual::operationComplete($op);
            $source['eligible'] = $onCompletion ? ($finished || $operationDone) : $ctx['source_shipped'];
            $source['worked'] = (float) $op->completed_qty > 0 || ! empty($contributors[$op->id]) || $runAllocs->has($op->id)
                || ($onCompletion && $source['eligible']) || ($fromStock && $operationDone);
            $source['pieces'] = $pieces;
            $source['month'] = $onCompletion ? 'completion' : $ctx['source_month'];
            $source['location'] = $wo->item_name.($isRoot ? '' : ' · 根 BOM 位置 '.$positionPath);
            $source['operation_id'] = $op->operation_id;
            $stage = $this->stages->fields($op);
            $row = $this->operationRow($op->operation_name, $op->status, $price, $people, $fraction, $laborRatio, $ctx, $rework, $source, $stage);
            if ($row) $operations[] = $row;
        }
        // 总装退回不良件开的返工工单：工时记在这张工单名下，全部算返工，不算提成。
        $reworkOrders = [];
        $reworkWos = DB::table('erp_mfg_work_order_links as l')->join('erp_mfg_work_orders as c', 'c.id', '=', 'l.child_work_order_id')
            ->where('l.parent_work_order_id', $wo->id)->whereNotNull('c.rework_of_work_order_id')->where('c.status', '!=', 'cancelled')
            ->orderBy('c.id')->get(['c.id', 'c.work_order_no', 'c.item_name', 'c.planned_qty', 'c.unit_name', 'c.status']);
        foreach ($reworkWos as $rw) {
            $people = DB::table('erp_mfg_labor_sessions')->where('work_order_id', $rw->id)->where('status', '!=', 'active')
                ->when($ctx['stage_id'] !== null, fn ($q) => $q->whereIn('work_order_operation_id',
                    DB::table('erp_mfg_work_order_operations')->where('work_order_id', $rw->id)
                        ->whereRaw('COALESCE(production_stage_id, 0) = ?', [$ctx['stage_id']])))
                ->groupBy('employee_legacy_id', 'employee_name')->selectRaw('employee_legacy_id, employee_name, SUM(labor_minutes) AS m')->get();
            if ($ctx['stage_id'] !== null && $people->isEmpty()) continue;
            $rows = [];
            foreach ($people as $p) {
                $minutes = (float) $p->m * $laborRatio;
                $rows[] = ['employee_legacy_id' => (int) $p->employee_legacy_id, 'employee_name' => $p->employee_name, 'rework_minutes' => round($minutes, 1)];
                $this->addRework($ctx, (int) $p->employee_legacy_id, $p->employee_name, $minutes);
            }
            $reworkOrders[] = ['work_order_id' => (int) $rw->id, 'work_order_no' => $rw->work_order_no, 'item_name' => $rw->item_name,
                'qty' => (float) $rw->planned_qty, 'unit_name' => $rw->unit_name, 'status' => $rw->status,
                'rework_minutes' => round((float) $people->sum('m') * $laborRatio, 1), 'employees' => $rows];
        }
        $children = [];
        if ((float) $scrapped > 0) $notes[] = "这批报废 {$scrapped} 件，报废那部分工时单独列出（见“工时去向”），不摊到订单。";
        if ($depth < self::MAX_DEPTH) {
            foreach ($this->consumed($wo) as $pos) {
                // 位置提成池：外购/期初批占分母但不计酬；超领/报废不放大池子。
                $total = array_reduce($pos['batches'], fn ($s, $b) => bcadd($s, $b['qty'], 8), '0');
                if (bccomp($total, '0', 8) <= 0) continue;
                // 提成池按完整位置需求封顶，分批发货不能放大池子；工时继续沿原有用量分摊。
                $denom = bccomp($total, (string) $pos['required'], 8) >= 0 ? $total : (string) $pos['required'];
                if (bccomp($denom, '0', 8) <= 0) continue;
                $fullPath = $positionPath === null || $pos['position_path'] === '' ? null
                    : ($positionPath === '' ? $pos['position_path'] : $positionPath.'/'.$pos['position_path']);
                foreach ($pos['batches'] as $b) {
                    if (bccomp($b['qty'], '0', 8) <= 0) continue;
                    $share = bcdiv($b['qty'], $denom, 12);
                    $reqUsed = bccomp($output, '0', 8) > 0 ? bcmul((string) $b['material_required'], bcdiv($used, $output, 12), 8) : '0';
                    $laborDenom = bccomp($b['material_total'], $reqUsed, 8) >= 0 ? $b['material_total'] : $reqUsed;
                    $childUsed = bcmul($used, bcdiv($b['qty'], $laborDenom, 12), 8);
                    $child = $b['batch_no'] ? $this->woByBatch((string) $b['batch_no'], (int) $pos['item_id']) : null;
                    if (! $child || $child->id === $wo->id || in_array($child->id, $path, true)) {
                        if ($this->isMadeItem((int) $pos['item_id'])) $notes[] = $pos['item_name'].' '.$this->num($childUsed).' 来自期初/外购库存（批次 '.($b['batch_no'] ?: '无').'），没有生产记录，不计。';
                        continue;
                    }
                    if ($pos['position_path'] === '') $ctx['issues'][] = "半成品 {$pos['item_name']} 的用料行缺位置标识，整套提成无法定位。";
                    $childPieces = PerformanceAccrual::childPieces($pieces, $base, (string) $pos['required'], $b['qty'], $denom);
                    $children[] = $this->node($child, $childUsed, bcmul($fraction, $share, 12), $ctx, $depth + 1, [...$path, $wo->id], $fullPath,
                        $this->childUnitIds($wo, $child, $unitIds), $childPieces, $fromStock);
                }
            }
        }
        return ['work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no, 'source_type' => $wo->source_type,
            'source_label' => self::SOURCE_LABELS[$wo->source_type] ?? $wo->source_type, 'sales_order_no' => $wo->sales_order_no,
            'item_name' => $wo->item_name, 'unit_name' => $wo->unit_name, 'status' => $wo->status,
            'output_qty' => $this->num($output), 'used_qty' => $this->num($used), 'labor_ratio' => round($laborRatio, 6), 'scrapped_qty' => (float) $scrapped,
            'coverage' => round((float) $fraction, 6), 'operations' => $operations, 'children' => $children, 'rework_orders' => $reworkOrders, 'notes' => $notes,
            'change_labor_origins' => app(OrderChangeLaborService::class)->origins((int) $wo->id),
            'sourcing_unit_ids' => $unitIds, 'labor_allocation_method' => $unitIds === null ? 'source_quantity' : 'recorded_units_and_shared_labor',
            'labor_trace_keys' => DB::table('erp_mfg_labor_sessions')->where('work_order_id', $wo->id)->orderBy('id')->pluck('id')->map(fn ($id) => 'mfg:'.$id)->all()];
    }

    private function addRework(array &$ctx, int $id, string $name, float $minutes): void
    {
        $ctx['employees'][$id] ??= ['employee_legacy_id' => $id, 'employee_name' => $name, 'labor_minutes' => 0.0, 'rework_minutes' => 0.0, 'performance_amount' => '0', 'operations' => 0];
        $ctx['employees'][$id]['rework_minutes'] += $minutes;
    }

    /** 发货包装作业：按这行商品在包裹里的数量占比取工时和提成。 */
    private function packing(object $line, array &$ctx): array
    {
        $contents = DB::table('erp_shipment_packing_contents as c')->join('erp_sales_shipments as s', 's.id', '=', 'c.shipment_id')
            ->join('erp_sales_shipment_lines as sl', 'sl.id', '=', 'c.shipment_line_id')->whereNotIn('sl.line_status', ['cancelled', 'replaced'])
            ->where('c.sales_order_line_id', $line->id)->where('s.shipment_status', '!=', 'cancelled')
            ->get(['c.id', 'c.shipment_id', 'c.sales_order_line_id', 'c.base_qty', 'c.routing_snapshot', 'c.source_snapshot',
                's.shipment_no', 's.shipment_status', 'sl.dispatched_at', 'sl.batch_no', 'sl.item_id', 'sl.performance_plan',
                DB::raw('COALESCE(sl.dispatched_at, s.shipped_at, s.updated_at) AS shipped_on')]);
        if ($contents->isEmpty()) return $this->picking($line, $ctx);
        $rows = [];
        $rates = app(PerformancePlanRateService::class);
        $ops = DB::table('erp_shipment_packing_operations')->whereIn('shipment_id', $contents->pluck('shipment_id')->unique())->where('status', '!=', 'CANCELLED')->orderBy('sequence')->get();
        foreach ($ops as $op) {
            $ids = array_map('intval', json_decode((string) $op->packing_content_ids, true) ?: []);
            $mine = $contents->whereIn('id', $ids);
            if ($mine->isEmpty()) continue;
            $allQty = (float) DB::table('erp_shipment_packing_contents')->whereIn('id', $ids ?: [0])->sum('base_qty');
            $people = [];
            $ownerId = null;
            $activeIds = [];
            foreach (DB::table('erp_shipment_packing_participants')->where('operation_id', $op->id)->where('is_active', true)->get() as $p) {
                $pid = (int) $p->employee_legacy_id;
                $people[$pid] = ['name' => $p->employee_name_snapshot, 'minutes' => 0.0];
                $activeIds[] = $pid;
                if (strtoupper((string) $p->role) === 'OWNER') $ownerId = $pid;
            }
            $source = ['type' => ProductionShareResolver::SOURCE_PACKING, 'id' => (int) $op->id, 'owner_id' => $ownerId, 'active_ids' => array_values(array_unique($activeIds)), 'labor' => false];
            foreach (DB::table('erp_shipment_packing_labor_sessions')->where('operation_id', $op->id)->whereNotNull('ended_at')
                ->groupBy('employee_legacy_id')->selectRaw('employee_legacy_id, SUM(actual_labor_minutes) AS m')->get() as $s) {
                $people[(int) $s->employee_legacy_id] ??= ['name' => '员工#'.$s->employee_legacy_id, 'minutes' => 0.0];
                $people[(int) $s->employee_legacy_id]['minutes'] += (float) $s->m;
            }
            $source['worked'] = $op->status === 'COMPLETED' || (float) $op->completed_base_qty > 0 || array_sum(array_column($people, 'minutes')) > 0;
            // 同一作业中不同来源的费率、实发进度可能不同，分组后按各自行数量计提，工时仍按数量占比分摊。
            foreach ($mine->groupBy(function ($c) use ($op, $rates, $ctx) {
                $c->price = $this->shares->confirmedPackingPrice($ctx['order_id'], $op->id, $c->id)
                    ?? $rates->packingContentRate($c, $op, fn ($b, $i) => $this->woByBatch($b, $i), $ctx['policy']['accessory_commission_enabled']);
                $c->shipped = $c->dispatched_at || in_array($c->shipment_status, ['shipped', 'completed'], true);
                // 旧现货和配件可能只有模板兜底。只在锁内确认时收集逐内容的计酬依据，不带入接口 DTO。
                if (is_array($ctx['packing_snapshot']) && $c->shipped && $op->status === 'COMPLETED') {
                    $ctx['packing_snapshot'][$op->id.':'.$c->id] = $c->price;
                }
                $c->month = substr((string) $c->shipped_on, 0, 7);
                return json_encode([$c->price, $c->shipped, $c->month], JSON_THROW_ON_ERROR);
            }) as $group) {
                $first = $group->first();
                $source['eligible'] = $first->shipped && $op->status === 'COMPLETED';
                $source['month'] = $first->month;
                $source['operation_id'] = $op->operation_id;
                $source['location'] = '发货包裹';
                $source['pieces'] = $groupQty = $group->reduce(fn ($sum, $c) => bcadd($sum, $c->base_qty, 8), '0');
                $stage = $this->stages->fields($op, 'shipment');
                $row = $this->operationRow($op->operation_name_snapshot, strtolower((string) $op->status), $first->price, $people,
                    bcdiv($groupQty, $ctx['qty'], 12), $allQty > 0 ? min(1.0, (float) $groupQty / $allQty) : 0.0, $ctx, [], $source, $stage);
                if ($row) $rows[] = ['shipment_no' => $first->shipment_no, 'packed_qty' => $this->num($groupQty)] + $row;
            }
        }
        return array_merge($this->picking($line, $ctx), $rows);
    }

    /** 拣配只认任务创建时的策略和实拣数量，历史 none 只统计工时。 */
    private function picking(object $line, array &$ctx): array
    {
        $stage = $this->stages->fields(null, 'shipment');
        $tasks = DB::table('erp_shipment_pick_tasks as t')
            ->join('erp_sales_shipments as s', 's.id', '=', 't.shipment_id')
            ->join('erp_sales_shipment_lines as sl', 'sl.id', '=', 't.shipment_line_id')
            ->join('erp_sales_orders as o', 'o.id', '=', 's.sales_order_id')->where('o.order_status', '!=', 'cancelled')
            ->where('t.sales_order_line_id', $line->id)
            ->where('t.status', '!=', 'CANCELLED')
            ->where('s.shipment_status', '!=', 'cancelled')
            ->whereNotIn('sl.line_status', ['cancelled', 'replaced'])
            ->orderBy('t.id')
            ->get(['t.*', 's.shipment_no', 's.shipment_status', 'sl.line_status', 'sl.dispatched_at']);
        if ($tasks->isEmpty()) return [];

        $rows = [];
        foreach ($tasks as $task) {
            $people = [];
            $ownerId = null;
            $activeIds = [];
            foreach (DB::table('erp_shipment_pick_participants')->where('pick_task_id', $task->id)->where('is_active', true)->get() as $p) {
                $pid = (int) $p->employee_legacy_id;
                $people[$pid] = ['name' => $p->employee_name_snapshot, 'minutes' => 0.0];
                $activeIds[] = $pid;
                if (strtoupper((string) $p->role) === 'OWNER') $ownerId = $pid;
            }
            foreach (DB::table('erp_shipment_pick_labor_sessions')->where('pick_task_id', $task->id)->whereNotNull('ended_at')
                ->groupBy('employee_legacy_id')->selectRaw('employee_legacy_id, SUM(actual_labor_minutes) AS m')->get() as $s) {
                $people[(int) $s->employee_legacy_id] ??= ['name' => '员工#'.$s->employee_legacy_id, 'minutes' => 0.0];
                $people[(int) $s->employee_legacy_id]['minutes'] += (float) $s->m;
            }
            if ($people === [] && $task->performance_mode === 'none') continue;
            $price = PerformancePlanRateService::pickingPrice($task);
            $source = [
                'type' => ProductionShareResolver::SOURCE_PICKING,
                'id' => (int) $task->id,
                'owner_id' => $ownerId,
                'active_ids' => array_values(array_unique($activeIds)),
                'labor' => false,
                'worked' => $task->picked_base_qty > 0 || array_sum(array_column($people, 'minutes')) > 0,
                'eligible' => $task->status === 'COMPLETED' && $task->picked_base_qty > 0 && ($task->dispatched_at
                    || ($task->line_status === 'shipped' && in_array($task->shipment_status, ['shipped', 'completed'], true))),
            ];
            $qty = (string) ($task->picked_base_qty > 0 ? $task->picked_base_qty : $task->planned_base_qty);
            $source['pieces'] = $qty;
            $source['location'] = $task->shipment_no;
            $row = $this->operationRow('拣配', strtolower((string) $task->status), $price, $people,
                bcdiv($qty, $ctx['qty'], 12), 1.0, $ctx, [], $source, $stage);
            if (! $row) continue;
            if ($task->performance_mode === 'none') $row['share_adjustable'] = false;
            $rows[] = ['shipment_no' => $task->shipment_no, 'packed_qty' => $this->num($qty)] + $row;
        }
        return $rows;
    }

    /** 先检查整单结算依据，再过滤展示阶段。筛选不能让其他阶段的缺失项消失，或改变已确认的批次。 */
    private function operationRow(string $name, ?string $status, array $price, array $people, string $fraction, float $laborRatio,
        array &$ctx, array $rework, array $source, array $stage): ?array
    {
        $eligible = $source['eligible'];
        $pool = PerformanceAccrual::pool($this->calc, $price, $ctx['amount'], $fraction, $source['pieces']);
        if ($eligible && $price['source'] !== 'none') {
            $key = ProductionShareResolver::key($source['type'], $source['id']);
            $ctx['basis'][$key] = bcadd($ctx['basis'][$key] ?? '0', $source['pieces'], 8);
            if ($pool === null) {
                $ctx['blocks'][] = $ctx['issues'][] = $price['source'] === 'missing'
                    ? "未配置提成：{$name}（{$source['location']}）" : "{$name}：缺少销售金额或业务汇率，暂不能计算比例提成。";
            }
        }
        if (! PerformanceStages::matches($stage, $ctx['stage_id'])) return null;
        $labor = null;
        if ($source['labor'] ?? false) {
            $labor = [];
            foreach ($this->calc->laborShares(array_map(fn ($id, $p) => ['employee_legacy_id' => $id, 'actual_labor_minutes' => $p['minutes']], array_keys($people), $people)) as $s)
                $labor[(int) $s['employee_legacy_id']] = $s['share_ratio'];
        }
        // 制造工序的候选含实际出工/报工的历史参与人，与月度台账使用同一份事实。
        $activeIds = $source['active_ids'] ?? [];
        $eligibleIds = ! ($source['labor'] ?? false) && (($source['type'] ?? null) === ProductionShareResolver::SOURCE_MFG || $activeIds !== [])
            ? array_values(array_unique($activeIds)) : array_keys($people);
        $resolved = $this->shares->resolve($ctx['order_id'], $source['type'], $source['id'], $eligibleIds, $source['owner_id'], $labor, [
            'operation_id' => $source['operation_id'] ?? null, 'production_stage_id' => $stage['production_stage_id'],
            'labor_minutes_by_employee' => array_map(fn ($p) => $p['minutes'], $people),
        ]);
        $shares = $resolved['shares'];
        if ($resolved['issue']) $ctx['issues'][] = "{$name}：{$resolved['issue']}";
        // 确认后若人员退出，仍须显式列出其已冻结份额，不能从订单合计中遗漏。
        foreach ($shares as $id => $share) $people[$id] ??= ['name' => '员工#'.$id, 'minutes' => 0.0];
        if (! $source['worked'] && $pool !== null) $pool = '0';
        $allocated = [];
        if ($eligible && $pool !== null) {
            if ($price['pricing_mode'] === 'fixed_piece_rate') {
                // 与月账同一工序、同一订单月合池。逐片取累计差，避免两笔半分钱各自进位成两分钱。
                $bucket = $key.':'.($source['month'] ?? '');
                $before = $ctx['fixed_pools'][$bucket] ?? '0';
                $after = $ctx['fixed_pools'][$bucket] = bcadd($before, $pool, 12);
                $prior = $this->calc->splitCommission($before, $shares);
                foreach ($this->calc->splitCommission($after, $shares) as $id => $value) {
                    $allocated[$id] = bcsub($value, $prior[$id], 2);
                }
                $pool = bcsub($this->calc->round($after), $this->calc->round($before), 2);
            } else {
                $allocated = $this->calc->splitCommission($pool, $shares);
            }
        }
        $showAmounts = $ctx['amount_visible'] && $pool !== null;
        $employees = [];
        $totalMinutes = 0.0;
        $attributedTotal = 0.0;
        foreach ($people as $id => $p) {
            $eligible = in_array($id, $eligibleIds, true);
            $share = $shares[$id] ?? '0';
            $amount = $allocated[$id] ?? '0.00';
            $minutes = $p['attributed_minutes'] ?? ($p['minutes'] * $laborRatio);
            $attributedTotal += $minutes;
            $totalMinutes += $p['minutes'];
            $employees[] = ['employee_legacy_id' => $id, 'employee_name' => $p['name'], 'share_ratio' => (float) $share,
                'system_share_ratio' => (float) ($resolved['system_shares'][$id] ?? 0),
                'role' => ! $eligible ? 'removed' : ($id === $resolved['owner_legacy_id'] ? 'owner' : 'collaborator'),
                'share_eligible' => $eligible,
                'share_mode' => $resolved['mode'], 'labor_minutes_total' => round($p['minutes'], 2),
                'labor_minutes' => round($minutes, 2), 'performance_amount' => $showAmounts ? $this->calc->round($amount) : null];
            $ctx['employees'][$id] ??= ['employee_legacy_id' => $id, 'employee_name' => $p['name'], 'labor_minutes' => 0.0, 'rework_minutes' => 0.0, 'performance_amount' => '0', 'operations' => 0];
            $ctx['employees'][$id]['labor_minutes'] += $minutes;
            $ctx['employees'][$id]['performance_amount'] = bcadd($ctx['employees'][$id]['performance_amount'], $amount, 12);
            $ctx['employees'][$id]['operations']++;
        }
        $reworkRows = [];
        $reworkTotal = 0.0;
        $attributedRework = 0.0;
        foreach ($rework as $id => $p) {
            $reworkTotal += $p['minutes'];
            $minutes = $p['attributed_minutes'] ?? ($p['minutes'] * $laborRatio);
            $attributedRework += $minutes;
            $reworkRows[] = ['employee_legacy_id' => $id, 'employee_name' => $p['name'], 'rework_minutes_total' => round($p['minutes'], 1),
                'rework_minutes' => round($minutes, 1)];
            $this->addRework($ctx, $id, $p['name'], $minutes);
        }
        return $stage + PerformanceAccrual::display($price, $ctx['amount_visible']) + [
            'operation_name' => $name, 'status' => $status, 'operation_id' => $source['operation_id'] ?? null,
            'basis_amount' => $showAmounts && $ctx['amount'] !== null && $price['rate'] !== null ? $this->calc->round(bcmul($ctx['amount'], $fraction, 12)) : null,
            'effective_qty' => $this->num($source['pieces']), 'performance_pool_amount' => $showAmounts ? $this->calc->round($pool) : null,
            'settlement_eligible' => $source['eligible'] && $price['source'] !== 'none', 'estimated_pool' => $source['worked'] && ! $source['eligible'],
            'rule_scope' => $resolved['rule_scope'], 'rule_share_mode' => $resolved['rule_share_mode'], 'rule_snapshot' => $resolved['rule_snapshot'],
            'labor_minutes_total' => round($totalMinutes, 2), 'labor_minutes' => round($attributedTotal, 2),
            'share_mode' => $resolved['mode'], 'employees' => $employees,
            'share_source' => $source && ($source['type'] ?? null) ? ['type' => $source['type'], 'id' => (int) $source['id']] : null,
            'share_adjustable' => $source['eligible'] && $resolved['adjustable'], 'owner_legacy_id' => $resolved['owner_legacy_id'],
            'owner_share_ratio' => $resolved['owner_share_ratio'] === null ? null : (float) $resolved['owner_share_ratio'],
            'share_adjustment' => $resolved['adjustment'],
            'rework_minutes_total' => round($reworkTotal, 1), 'rework_minutes' => round($attributedRework, 1), 'rework_employees' => $reworkRows];
    }

    /** 退料先按 material_id 回冲；提成按位置合池，工时仍保留每条物理用料行的原分母。 */
    private function consumed(object $wo): array
    {
        $materials = DB::table('erp_mfg_work_order_materials')->where('work_order_id', $wo->id)->get()->keyBy('id');
        $issued = DB::table('erp_inventory_transaction_items as ti')->join('erp_mfg_material_issues as i', 'i.id', '=', 'ti.source_id')
            ->where('ti.source_type', 'mfg_material_issue')->where('i.work_order_id', $wo->id)
            ->groupBy('ti.source_item_id', 'ti.item_id', 'ti.item_name', 'ti.batch_no')
            ->selectRaw('ti.source_item_id, ti.item_id, ti.item_name, ti.batch_no, SUM(-ti.change_qty) AS qty')->get();
        if ($issued->isEmpty()) return [];
        $returned = DB::table('erp_mfg_material_return_lines as l')->join('erp_mfg_material_returns as r', 'r.id', '=', 'l.return_id')
            ->where('r.status', 'approved')->where('l.work_order_id', $wo->id)
            ->groupBy('l.material_id', 'l.component_item_id', 'l.batch_no')->selectRaw('l.material_id, l.component_item_id, l.batch_no, SUM(l.qty) AS qty')->get()
            ->keyBy(fn ($r) => (int) ($r->material_id ?? 0).'|'.$r->component_item_id.'|'.$r->batch_no);
        $out = [];
        $required = [];
        $materialTotals = [];
        foreach ($materials as $material) {
            $posKey = $material->position_path ?: '#'.$material->id;
            $required[$posKey] = bcadd($required[$posKey] ?? '0', (string) $material->required_qty, 8);
        }
        foreach ($issued as $r) {
            if (! $this->isMadeItem((int) $r->item_id) && ! ($r->batch_no && $this->woByBatch((string) $r->batch_no, (int) $r->item_id))) continue;
            $key = (int) $r->source_item_id.'|'.$r->item_id.'|'.$r->batch_no;
            $net = bcsub((string) $r->qty, (string) ($returned[$key]->qty ?? '0'), 8);
            $mat = $materials->get((int) $r->source_item_id);
            $positionPath = (string) ($mat?->position_path ?? '');
            $posKey = $positionPath !== '' ? $positionPath : '#'.$r->source_item_id;
            $materialTotals[(int) $r->source_item_id] = bcadd($materialTotals[(int) $r->source_item_id] ?? '0', bccomp($net, '0', 8) > 0 ? $net : '0', 8);
            $out[$posKey] ??= ['item_id' => (int) $r->item_id, 'item_name' => $r->item_name,
                'position_path' => $positionPath, 'required' => $required[$posKey] ?? 0, 'batches' => []];
            $out[$posKey]['batches'][] = ['batch_no' => $r->batch_no, 'qty' => bccomp($net, '0', 8) > 0 ? $net : '0',
                'material_id' => (int) $r->source_item_id, 'material_required' => (float) ($mat?->required_qty ?? 0)];
        }
        foreach ($out as &$position) {
            foreach ($position['batches'] as &$batch) $batch['material_total'] = $materialTotals[$batch['material_id']] ?? '0';
            unset($batch);
        }
        unset($position);
        return $out;
    }

    private function shippedLines(int $orderId)
    {
        return $this->shipped[$orderId] ??= DB::table('erp_sales_shipment_lines as l')->join('erp_sales_shipments as s', 's.id', '=', 'l.shipment_id')
            ->where('s.sales_order_id', $orderId)->where('s.shipment_status', '!=', 'cancelled')
            ->whereNotIn('l.line_status', ['cancelled', 'replaced'])
            ->where(fn ($w) => $w->whereNotNull('l.dispatched_at')->orWhereIn('s.shipment_status', ['shipped', 'completed']))
            ->orderBy('l.id')->get(['l.id', 'l.sales_order_line_id', 'l.item_id', 'l.batch_no', 'l.sales_qty', 'l.base_qty', 'l.performance_plan', 'l.serial_snapshot', 'l.inventory_reservation_id',
                DB::raw('COALESCE(l.dispatched_at, s.shipped_at, s.updated_at) AS shipped_on')]);
    }

    private function scopeRatio(object $source, array $unitIds, array $legacy): float
    {
        $cohort = OrderChangeLaborService::recordedUnitIds($source) ?? $legacy;
        return $cohort ? count(array_intersect($cohort, $unitIds)) / count($cohort) : 0;
    }

    private function shipmentUnitIds(object $wo, object $shipment, int $orderId, array &$identified): ?array
    {
        $serials = json_decode((string) $shipment->serial_snapshot, true) ?: [];
        $ids = DB::table('erp_mfg_work_order_units')->where('work_order_id', $wo->id)->whereIn('inventory_serial_id', $serials['inventory_serial_ids'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! $ids && $shipment->inventory_reservation_id) {
            $reservation = DB::table('erp_inventory_reservations')->where('id', $shipment->inventory_reservation_id)->first();
            $snapshot = $reservation ? json_decode((string) $reservation->reservation_snapshot, true) : [];
            if (! empty($snapshot['serial_nos'])) $ids = DB::table('erp_mfg_work_order_units')->where('work_order_id', $wo->id)
                ->whereIn('serial_no', $snapshot['serial_nos'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        if ($ids) {
            // 只扣除有 SN 证据的编号。无 SN 的来源走原数量分配，不把整个候选范围当作已发。
            $identified[$wo->id] = array_merge($identified[$wo->id] ?? [], $ids);
            return $ids;
        }
        if ((int) $wo->sales_order_id === $orderId) return CancellationProductionService::salesDemandUnitIds((int) $wo->id);
        $stock = DB::table('erp_cancellation_production_dispositions')->where('work_order_id', $wo->id)->where('status', 'stock')->whereNotNull('work_order_unit_id')->pluck('work_order_unit_id')->map(fn ($id) => (int) $id)->all();
        return $stock ?: null;
    }

    private function childUnitIds(object $parent, object $child, ?array $parentUnitIds): ?array
    {
        if ($parentUnitIds !== null) {
            $serials = \App\Models\Erp\MfgUnitComponent::installed()->where('work_order_id', $parent->id)->whereIn('unit_id', $parentUnitIds)
                ->where('component_item_id', $child->item_id)->where('batch_no', $child->work_order_no)->pluck('component_serial_no')->filter()->all();
            $ids = DB::table('erp_mfg_work_order_units')->where('work_order_id', $child->id)->whereIn('serial_no', $serials)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($ids) return $ids;
        }
        if (DB::table('erp_cancellation_production_dispositions')->where('work_order_id', $child->id)->exists()) {
            $originalParent = DB::table('erp_mfg_work_order_links')->where('child_work_order_id', $child->id)->value('parent_work_order_id');
            return (int) $originalParent === (int) $parent->id ? CancellationProductionService::salesDemandUnitIds((int) $child->id)
                : DB::table('erp_cancellation_production_dispositions')->where('work_order_id', $child->id)->where('status', 'stock')->whereNotNull('work_order_unit_id')->pluck('work_order_unit_id')->map(fn ($id) => (int) $id)->all();
        }
        return null;
    }

    private function woByBatch(string $batchNo, int $itemId): ?object
    {
        $key = $itemId.'|'.$batchNo;
        if (! array_key_exists($key, $this->woCache)) {
            $this->woCache[$key] = DB::table('erp_mfg_work_orders')->where('work_order_no', $batchNo)->where('item_id', $itemId)->first();
        }
        return $this->woCache[$key];
    }

    private function isMadeItem(int $itemId): bool
    {
        $this->itemTypes[$itemId] ??= (string) DB::table('erp_items')->where('id', $itemId)->value('item_type');
        return in_array($this->itemTypes[$itemId], ['semi_finished', 'finished_product'], true);
    }

    private function scrapped(object $wo): string
    {
        return $this->scrapCounts[$wo->id] ??= (string) DB::table('erp_mfg_unit_reports')->where('work_order_id', $wo->id)
            ->where('result', 'scrap')->where('review_status', 'approved')->distinct()->count('unit_id');
    }

    /** 工单产出：已完工按实际入库数，未完工按计划数。 */
    private function output(object $wo): string
    {
        $stored = (string) ($wo->stored_qty ?? '0');
        if (in_array($wo->status, ['completed', 'closed'], true) && bccomp($stored, '0', 8) > 0) return $stored;
        return bccomp((string) $wo->planned_qty, $stored, 8) >= 0 ? (string) $wo->planned_qty : $stored;
    }

    private function num(string $value): float
    {
        return round((float) $value, 4);
    }
}
