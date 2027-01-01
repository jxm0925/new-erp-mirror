<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\ProductionPerformanceCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 工时/提成按“产品出库”结算的台账（只读，按事实实时推算，不改历史）。
 * - 每张工单的工时挂在它做出来的产品上；产品出库（直接发货，或被领用进别的产品、那个产品出库）时按出库件数比例结算：
 *   已结算工时 = 工单工时 × 已出库件数 ÷ 产出件数；没出库的部分一直挂着，叫“未结算”。
 * - 报废单独列：工时按“合格 + 报废”件数平摊，报废那部分在报废审批当月记为“报废工时”，不摊给合格品、不进订单。
 * - 月度滚动：上月结转（月初未结）+ 本月新做 − 本月出库结算 − 本月报废 = 结转下月。没结算的不会重复累加，只是往后结转，等出库那个月再结。
 * - 提成按订单策略从作业计提事件归集。工单完工计提绝不能伪造出库或把工时提前结转。
 * - 发货执行作业：随发货单发货结算。
 * - 集中开料记录：一批只开一个 BOM，按实际计时；工单下料「已备料」按件数领走，这批的工时按 领走件数 ÷ 总件数 跟着那张工单的产品出库结算，
 *   没领完的件留在这批里（结余）一直往后结转。提成：那张工单下料工序的提成池按工时占比分给这批开料的人（和在工单上计时的人一起按工时分）。
 * - 客户退货：只记录（哪个月、哪张订单、退了几件、对应哪些工单），不扣工时和提成——退货一般伴随售后，
 *   要按责任人扣，先手动处理。退回的货以后再发出去也不重复结算（每张工单最多按产出件数结算一次）。
 * - 返工工时（返工计时、返工工单）单独记：按干活的月份列出，不进结转 / 结算，也不分提成。
 */
final class PerformanceLedgerService
{
    private const SOURCE_LABELS = ['sales_order' => '订单工单', 'stock' => '备货工单', 'work_order' => '半成品工单', 'packing' => '发货执行'];

    private bool $loaded = false;
    private array $wos = [];
    private array $woByKey = [];
    private array $consumers = [];
    private array $direct = [];
    private array $completionSources = [];
    private array $completionMemo = [];
    private array $labor = [];
    private array $ops = [];
    private array $shares = [];
    private array $lines = [];
    private array $stock = [];
    private array $packing = [];
    private array $memo = [];
    private array $issues = [];
    private array $operationDates = [];
    private array $occMaps = [];
    private array $lineShipped = [];
    private array $lineReturns = [];
    private array $returnsByWo = [];
    private array $scraps = [];
    private array $scrapMemo = [];
    private array $runs = [];
    private array $runAlloc = [];
    private array $runShare = [];
    private array $runOps = [];
    private array $runMinutes = [];
    /** 返工工时：员工 => [[日期, 分钟, 工单ID, 工序名]] */
    private array $rework = [];

    /** 份额取数口径：key => opId => [type, id, ids, owner, labor]；未登记的（集中开料）沿用 $shares。 */
    private array $shareInfo = [];

    public function __construct(private readonly ProductionPerformanceCalculator $calc, private readonly ProductionShareResolver $resolver, private readonly PerformanceStages $stages) {}

    /** 月度结算：每人的 上月结转 / 本月新做 / 本月出库结算 / 结转下月 工时，和本月结算提成；可展开到工单。 */
    public function month(string $month, bool $amounts, ?int $employeeId = null, ?int $stageId = null): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) throw new WorkOrderDomainException('month_invalid', '月份格式应为 2026-11。', 422);
        $this->load();
        $start = Carbon::parse($month.'-01')->toDateString();
        $end = Carbon::parse($month.'-01')->endOfMonth()->toDateString();
        $people = [];
        $byStage = [];
        foreach ($this->units() as $unit) {
            foreach ($unit['ops'] as $opId => $op) {
                $stage = $op['stage'] ?? $this->stages->fields(null);
                if (! PerformanceStages::matches($stage, $stageId)) continue;
                $fb = $this->fraction($unit, $start, false);
                $fe = $this->fraction($unit, $end, true);
                $sb = $this->scrapFraction($unit, $start, false);
                $se = $this->scrapFraction($unit, $end, true);
                $events = array_filter($this->events($unit), fn ($e) => $e['date'] >= $start && $e['date'] <= $end);
                $allocated = [];
                $prices = [];
                $accruals = array_filter($this->commissionEvents($unit, $op), fn ($e) => $e['date'] >= $start && $e['date'] <= $end);
                foreach ($this->commissionPools($unit, $opId, $op, $accruals, $prices) as $pool) {
                    foreach ($pool['allocated'] as $emp => $amount)
                        $allocated[$emp] = bcadd($allocated[$emp] ?? '0', $amount, 2);
                }
                // 没有计时的协同人也按份额分提成（用户规则不看工时），工时部分为 0。
                $laborRows = $this->labor[$unit['key']][$opId] ?? [];
                foreach (array_keys($allocated) as $emp) $laborRows[$emp] ??= [];
                // 已完工且有产出的发货作业可能没有计时或免提成，仅在实际完工月补列参与人，不生成工时。
                $completed = $unit['completed_on'] ?? null;
                $outputIds = $completed && $completed >= $start && $completed <= $end
                    ? $this->shareInfo[$unit['key']][$opId]['ids'] : [];
                foreach ($outputIds as $emp) $laborRows[$emp] ??= [];
                foreach ($laborRows as $emp => $rows) {
                    if ($employeeId && $emp !== $employeeId) continue;
                    $lb = $this->sumLabor($rows, $start, false);
                    $le = $this->sumLabor($rows, $end, true);
                    $opening = $lb * (1 - $fb - $sb);
                    $closing = $le * (1 - $fe - $se);
                    $new = $le - $lb;
                    $settled = $le * $fe - $lb * $fb;
                    $scrap = $le * $se - $lb * $sb;
                    $commission = $allocated[$emp] ?? '0.00';
                    // 展示精度不能决定是否有报工。只跳过当月无会话、产出、提成和结转的空行。
                    if (max(abs($opening), abs($new), abs($settled), abs($scrap)) < 0.00000001
                        && bccomp($commission, '0', 4) === 0 && ! in_array($emp, $outputIds, true)
                        && ! array_filter($rows, fn ($row) => $row[0] >= $start && $row[0] <= $end)) continue;
                    $people[$emp] ??= ['employee_legacy_id' => $emp, 'employee_name' => $this->name($unit['key'], $opId, $emp),
                        'opening' => 0.0, 'new' => 0.0, 'settled' => 0.0, 'scrap' => 0.0, 'closing' => 0.0, 'commission' => '0', 'rows' => []];
                    $p = &$people[$emp];
                    foreach (['opening' => $opening, 'new' => $new, 'settled' => $settled, 'scrap' => $scrap, 'closing' => $closing] as $k => $v) $p[$k] += $v;
                    $p['commission'] = bcadd($p['commission'], $commission, 12);
                    $dimension = (int) $stage['production_stage_id'];
                    $byStage[$dimension] ??= $stage + ['commission' => '0', 'new' => 0.0, 'settled' => 0.0];
                    $byStage[$dimension]['commission'] = bcadd($byStage[$dimension]['commission'], $commission, 12);
                    $byStage[$dimension]['new'] += $new;
                    $byStage[$dimension]['settled'] += $settled;
                    $rk = $unit['key'];
                    $p['rows'][$rk] ??= $this->unitInfo($unit, $end) + ['operations' => [], 'opening' => 0.0, 'new' => 0.0, 'settled' => 0.0, 'scrap' => 0.0, 'closing' => 0.0,
                        'commission' => '0', 'shipped_in_month' => $this->shippedTo($events)];
                    $r = &$p['rows'][$rk];
                    foreach (['opening' => $opening, 'new' => $new, 'settled' => $settled, 'scrap' => $scrap, 'closing' => $closing] as $k => $v) $r[$k] += $v;
                    $r['commission'] = bcadd($r['commission'], $commission, 12);
                    if (! in_array($op['name'], $r['operations'], true)) $r['operations'][] = $op['name'];
                    $fallback = $unit['kind'] === 'work_order' ? PerformancePlanRateService::pricing((array) $op['operation'])
                        : ($op['pricing'] ?? PerformancePlanRateService::pricing());
                    $display = array_map(fn ($v) => PerformanceAccrual::display($v, $amounts), array_values($prices));
                    $pricing = count($display) > 1 ? ['pricing_mode' => 'mixed', 'performance_rate' => null, 'fixed_unit_price' => null]
                        : ($display[0] ?? PerformanceAccrual::display($fallback, $amounts));
                    $r['operation_details'][] = $stage + $pricing + ['operation_name' => $op['name'], 'pricing_details' => $display,
                        'new' => round($new, 2), 'settled' => round($settled, 2), 'commission' => $amounts ? $this->calc->round($commission) : null];
                    unset($p, $r);
                }
            }
        }
        // 返工工时：按本月干活的时间单列，不进结转、结算和提成。
        foreach ($this->rework as $emp => $list) {
            if ($stageId !== null) $list = array_values(array_filter($list, fn ($row) => PerformanceStages::matches($row[5], $stageId)));
            if ($employeeId && $emp !== $employeeId) continue;
            $m = array_sum(array_map(fn ($r) => $r[0] >= $start && $r[0] <= $end ? $r[1] : 0, $list));
            if ($m <= 0) continue;
            $people[$emp] ??= ['employee_legacy_id' => $emp, 'employee_name' => $list[0][4],
                'opening' => 0.0, 'new' => 0.0, 'settled' => 0.0, 'scrap' => 0.0, 'closing' => 0.0, 'commission' => '0', 'rows' => []];
            $people[$emp]['rework'] = $m;
        }
        $additional = app(OrderChangeLaborService::class)->monthAdditional($start, $end, $employeeId, $stageId);
        foreach (['disposition_labor' => 'disposition', 'cancelled_labor' => 'cancelled'] as $kind => $field) {
            foreach ($additional[$kind]['rows'] as $row) {
                $emp = $row['employee_legacy_id'];
                $people[$emp] ??= ['employee_legacy_id' => $emp, 'employee_name' => $row['employee_name'],
                    'opening' => 0.0, 'new' => 0.0, 'settled' => 0.0, 'scrap' => 0.0, 'closing' => 0.0, 'commission' => '0', 'rows' => []];
                $people[$emp][$field] = ($people[$emp][$field] ?? 0) + $row['labor_minutes'];
            }
        }
        $totals = ['opening' => 0.0, 'new' => 0.0, 'settled' => 0.0, 'scrap' => 0.0, 'closing' => 0.0, 'rework' => 0.0,
            'disposition' => 0.0, 'cancelled' => 0.0, 'actual_new_minutes' => 0.0, 'commission' => '0'];
        $out = [];
        foreach ($people as $p) {
            $p['rework'] ??= 0.0;
            $p['disposition'] ??= 0.0; $p['cancelled'] ??= 0.0;
            $p['actual_new_minutes'] = $p['new'] + $p['rework'] + $p['disposition'] + $p['cancelled'];
            foreach (['opening', 'new', 'settled', 'scrap', 'closing', 'rework', 'disposition', 'cancelled', 'actual_new_minutes'] as $k) $totals[$k] += $p[$k];
            $totals['commission'] = bcadd($totals['commission'], $p['commission'], 12);
            $rows = array_values(array_map(fn ($r) => $this->roundRow($r, $amounts) + PerformanceStages::row($r['operation_details']), $p['rows']));
            usort($rows, fn ($a, $b) => [$b['settled'], $b['closing']] <=> [$a['settled'], $a['closing']]);
            $out[] = ['rows' => $rows] + $this->roundRow($p, $amounts);
        }
        usort($out, fn ($a, $b) => $b['settled'] + $b['closing'] + $b['rework'] <=> $a['settled'] + $a['closing'] + $a['rework']);
        $returns = [];
        foreach ($this->lineReturns as $list) foreach ($list as $r) if ($r['date'] >= $start && $r['date'] <= $end) $returns[] = $r + ['item_name' => $this->lines[$r['line_id']]['item_name'] ?? '',
            'work_orders' => array_map(fn ($id, $q) => ['work_order_id' => $id, 'work_order_no' => $this->wos[$id]->work_order_no ?? '', 'qty' => round($q, 4)],
                array_keys($this->lineShipped[$r['line_id']] ?? []), $this->lineShipped[$r['line_id']] ?? []),
            // 预留：以后按售后责任算出的工时 / 提成调整接在这里，现在为空、不参与结算。
            'labor_adjustment' => null, 'commission_adjustment' => null, 'adjustment_status' => '待定（售后按责任手动处理）'];
        usort($returns, fn ($a, $b) => $a['date'] <=> $b['date']);
        $stageTotals = [];
        foreach ($this->stages->options() as $stage) {
            $group = $byStage[$stage['id']] ?? null;
            if ($group) $stageTotals[] = array_replace($group, ['new' => round($group['new'], 2), 'settled' => round($group['settled'], 2),
                'commission' => $amounts ? $this->calc->round($group['commission']) : null]);
        }
        $summary = PerformanceAccrual::summary($this->resolver->policyForOrder(null));
        $summary['rule'] .= '工时独立结转，月初未结 + 本月新做 − 本月出库结算 − 本月报废 = 结转下月。返工工时单列，不参与提成。';
        return $summary + ['stages' => $this->stages->options(), 'production_stage_id' => $stageId, 'stage_totals' => $stageTotals,
            'month' => $month, 'start' => $start, 'end' => $end, 'employees' => $out, 'returns' => $returns, 'totals' => $this->roundRow($totals, $amounts), 'amount_visible' => $amounts,
            'additional_labor' => $additional,
            'issues' => array_values(array_unique($this->issues))];
    }

    /**
     * 本月生产明细（按人、按干活时间，不看出库）：谁这个月在哪些工单上干了活、这些工单本月完工几台、每台用了多少工时。
     * - 只要在工单上做过工序，就算参与了这张工单本月完工的台数（多人一起做，每人都算这几台，再各自列工时）。
     * - 本人每台工时 = 本人在这张工单上累计工时 ÷ 工单投入台数；工单每台工时 = 工单全部人累计工时 ÷ 投入台数。
     *   工单还没做完时累计工时会继续增加，每台工时以完工后为准。
     * - 成品工单只算它自己的工时；架子、电箱等半成品和集中开料在各自的行里单独列。
     * $kind：finished 只看成品，semi 只看半成品（含集中开料），packing 只看发货执行，空为全部。
     */
    public function production(string $month, ?string $kind = null, ?int $employeeId = null, ?int $stageId = null): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) throw new WorkOrderDomainException('month_invalid', '月份格式应为 2026-11。', 422);
        $this->load();
        $start = Carbon::parse($month.'-01')->toDateString();
        $end = Carbon::parse($month.'-01')->endOfMonth()->toDateString();
        $done = [];
        foreach (DB::table('erp_mfg_work_order_units')->whereNotNull('completed_at')->where('status', '!=', 'scrapped')->whereDate('completed_at', '<=', $end)
            ->groupBy('work_order_id')->selectRaw('work_order_id, COUNT(*) AS n, SUM(DATE(completed_at) >= ?) AS m', [$start])->get() as $r)
            $done['W'.$r->work_order_id] = [(int) $r->m, (int) $r->n];
        $itemIds = array_values(array_unique(array_map(fn ($wo) => (int) $wo->item_id, $this->wos)));
        $itemTypes = DB::table('erp_items')->whereIn('id', $itemIds ?: [0])->pluck('item_type', 'id')->all();

        // 统计对象：工单、发货执行（按包装作业自己的完工时间）、集中开料（含还没结束的批次，已结束的计时段照算）。
        $targets = [];
        foreach ($this->units() as $unit) {
            if ($unit['kind'] === 'cut') continue;
            $key = $unit['key'];
            if ($unit['kind'] === 'packing') {
                $targets[] = ['unit' => $unit, 'key' => $key, 'class' => 'packing', 'class_label' => '发货执行', 'labor' => $this->labor[$key] ?? [], 'ops' => $unit['ops'],
                    'base' => 1.0, 'done' => null, 'info' => $this->unitInfo($unit, $end), 'name' => fn ($emp) => $this->name($key, 0, $emp)];
                continue;
            }
            $semi = $unit['wo']->source_type === 'work_order' || ($itemTypes[(int) $unit['wo']->item_id] ?? null) === 'semi_finished';
            $targets[] = ['unit' => $unit, 'key' => $key, 'class' => $semi ? 'semi' : 'finished', 'class_label' => $semi ? '半成品' : '成品', 'labor' => $this->labor[$key] ?? [], 'ops' => $unit['ops'],
                'base' => (float) $unit['base'], 'done' => $done[$key] ?? [0, 0], 'info' => $this->unitInfo($unit, $end), 'name' => fn ($emp) => $this->name($key, 0, $emp)];
        }
        $packDone = [];
        $packIds = array_map(fn ($t) => (int) substr($t['key'], 1), array_filter($targets, fn ($t) => $t['class'] === 'packing' && str_starts_with($t['key'], 'P')));
        foreach (DB::table('erp_shipment_packing_operations')->whereIn('id', $packIds ?: [0])->where('status', 'COMPLETED')->whereNotNull('completed_at')->get(['id', 'completed_at']) as $op)
            $packDone['P'.$op->id] = substr((string) $op->completed_at, 0, 10);
        $pickIds = array_map(fn ($t) => (int) substr($t['key'], 1), array_filter($targets, fn ($t) => $t['class'] === 'packing' && str_starts_with($t['key'], 'K')));
        foreach (DB::table('erp_shipment_pick_tasks')->whereIn('id', $pickIds ?: [0])->where('status', 'COMPLETED')->whereNotNull('completed_at')->get(['id', 'completed_at']) as $tk)
            $packDone['K'.$tk->id] = substr((string) $tk->completed_at, 0, 10);
        foreach ($targets as &$t) if ($t['class'] === 'packing') {
            $d = $packDone[$t['key']] ?? null;
            $t['done'] = [$d && $d >= $start && $d <= $end ? 1 : 0, $d && $d <= $end ? 1 : 0];
        }
        unset($t);
        $runs = DB::table('erp_mfg_cutting_runs')->where('status', '!=', 'cancelled')->get()->keyBy('id');
        $cutLabor = [];
        $cutNames = [];
        foreach (DB::table('erp_mfg_cutting_run_sessions')->whereIn('cutting_run_id', $runs->keys()->all() ?: [0])->where('status', '!=', 'active')->whereNotNull('ended_at')
            ->groupBy('cutting_run_id', 'employee_legacy_id', 'employee_name', DB::raw('DATE(ended_at)'))
            ->selectRaw('cutting_run_id, employee_legacy_id, employee_name, DATE(ended_at) AS d, SUM(labor_minutes) AS m')->get() as $s) {
            $cutLabor[(int) $s->cutting_run_id][0][(int) $s->employee_legacy_id][] = [$s->d, (float) $s->m];
            $cutNames[(int) $s->cutting_run_id][(int) $s->employee_legacy_id] = $s->employee_name;
        }
        foreach ($cutLabor as $runId => $labor) {
            $r = $runs[$runId];
            $finished = $r->status === 'finished';
            $d = $finished && $r->finished_at ? substr((string) $r->finished_at, 0, 10) : null;
            $pieces = $finished ? (float) $r->total_pieces : 0.0;
            $info = isset($this->runs[$runId]) ? $this->unitInfo($this->runUnit($r), $end)
                : ['work_order_id' => null, 'cutting_run_id' => (int) $r->id, 'work_order_no' => $r->run_no, 'source_label' => '集中开料', 'item_name' => $r->output_item_name.'（开料）',
                    'sales_order_no' => null, 'unit_name' => '件', 'scrapped_qty' => 0];
            $targets[] = ['key' => 'C'.$runId, 'class' => 'semi', 'class_label' => '集中开料', 'cut' => true, 'running' => ! $finished, 'labor' => $labor, 'ops' => [0 => ['name' => '集中开料']],
                'base' => $pieces, 'done' => [$d && $d >= $start && $d <= $end ? $pieces : 0, $d && $d <= $end ? $pieces : 0], 'info' => $info,
                'name' => fn ($emp) => $cutNames[$runId][$emp] ?? ('员工#'.$emp)];
        }

        $people = [];
        foreach ($targets as $t) {
            if ($kind && $kind !== $t['class']) continue;
            [$doneMonth, $doneTotal] = $t['done'];
            $unitTotal = 0.0;
            $mine = [];
            foreach ($t['ops'] as $opId => $op) {
                $stage = $op['stage'] ?? $this->stages->fields(null);
                if (! PerformanceStages::matches($stage, $stageId)) continue;
                foreach ($t['labor'][$opId] ?? [] as $emp => $rows) {
                    $total = $this->sumLabor($rows, $end, true);
                    $unitTotal += $total;
                    if ($employeeId && $emp !== $employeeId) continue;
                    $inMonth = $total - $this->sumLabor($rows, $start, false);
                    $mine[$emp] ??= ['month' => 0.0, 'total' => 0.0, 'ops' => [], 'all_ops' => [], 'name' => ($t['name'])($emp)];
                    $mine[$emp]['month'] += $inMonth;
                    $mine[$emp]['total'] += $total;
                    if ($total > 0) $mine[$emp]['details'][] = $stage + ['operation_name' => $op['name'],
                        'month_minutes' => round($inMonth, 2), 'total_minutes' => round($total, 2)];
                    if ($total > 0.0001 && ! in_array($op['name'], $mine[$emp]['all_ops'], true)) $mine[$emp]['all_ops'][] = $op['name'];
                    if ($inMonth > 0.0001 && ! in_array($op['name'], $mine[$emp]['ops'], true)) $mine[$emp]['ops'][] = $op['name'];
                }
            }
            $base = $t['base'];
            $info = $t['info'];
            foreach ($mine as $emp => $m) {
                if ($m['month'] < 0.05 && ! ($doneMonth > 0 && $m['total'] > 0.05)) continue;
                $people[$emp] ??= ['employee_legacy_id' => $emp, 'employee_name' => $m['name'], 'finished_units' => 0.0, 'semi_units' => 0.0, 'cut_pieces' => 0.0, 'packing_count' => 0,
                    'month_minutes' => 0.0, 'work_order_count' => 0, 'rows' => []];
                $p = &$people[$emp];
                $p['month_minutes'] += $m['month'];
                $p['work_order_count']++;
                if (! empty($t['cut'])) $p['cut_pieces'] += $doneMonth;
                elseif ($t['class'] === 'finished') $p['finished_units'] += $doneMonth;
                elseif ($t['class'] === 'semi') $p['semi_units'] += $doneMonth;
                else $p['packing_count'] += $doneMonth;
                $p['rows'][] = PerformanceStages::row($m['details'] ?? []) + [
                    'key' => $t['key'], 'class' => $t['class'], 'class_label' => $t['class_label'],
                    'work_order_id' => $info['work_order_id'] ?? null, 'cutting_run_id' => $info['cutting_run_id'] ?? null,
                    'work_order_no' => $info['work_order_no'], 'source_label' => $info['source_label'], 'item_name' => $info['item_name'],
                    'sales_order_no' => $info['sales_order_no'], 'unit_name' => $info['unit_name'] ?: ($t['class'] === 'packing' ? '单' : '台'),
                    'operations' => $m['ops'] ?: $m['all_ops'], 'base_qty' => ! empty($t['running']) ? null : round($base, 4),
                    'completed_in_month' => round($doneMonth, 4), 'completed_total' => round($doneTotal, 4),
                    'running' => ! empty($t['running']),
                    'finished' => empty($t['running']) && $base > 0 && $doneTotal + ($info['scrapped_qty'] ?? 0) >= $base - 0.0001,
                    'my_month_minutes' => round($m['month'], 1), 'my_total_minutes' => round($m['total'], 1),
                    'my_minutes_per_unit' => $base > 0 ? round($m['total'] / $base, 1) : null,
                    'wo_total_minutes' => round($unitTotal, 1), 'wo_minutes_per_unit' => $base > 0 ? round($unitTotal / $base, 1) : null,
                ];
                unset($p);
            }
        }
        // 返工：每人每张工单一行（标“返工”），工时单列，不算完工台数、不进本月工时合计。
        foreach ($this->rework as $emp => $list) {
            if ($stageId !== null) $list = array_values(array_filter($list, fn ($row) => PerformanceStages::matches($row[5], $stageId)));
            if ($employeeId && $emp !== $employeeId) continue;
            foreach (collect($list)->groupBy(fn ($r) => $r[2]) as $woId => $rows) {
                $wo = $this->wos[(int) $woId] ?? DB::table('erp_mfg_work_orders')->find($woId);
                if (! $wo) continue;
                $semi = $wo->source_type === 'work_order' || ($itemTypes[(int) $wo->item_id] ?? null) === 'semi_finished';
                if ($kind && $kind !== ($semi ? 'semi' : 'finished')) continue;
                $monthReworkMinutes = $rows->filter(fn ($r) => $r[0] >= $start && $r[0] <= $end)->sum(fn ($r) => $r[1]);
                if ($monthReworkMinutes < 0.05) continue;
                $total = $rows->filter(fn ($r) => $r[0] <= $end)->sum(fn ($r) => $r[1]);
                $people[$emp] ??= ['employee_legacy_id' => $emp, 'employee_name' => $rows->first()[4], 'finished_units' => 0.0, 'semi_units' => 0.0, 'cut_pieces' => 0.0, 'packing_count' => 0,
                    'month_minutes' => 0.0, 'work_order_count' => 0, 'rows' => []];
                $people[$emp]['month_rework_minutes'] = ($people[$emp]['month_rework_minutes'] ?? 0) + $monthReworkMinutes;
                $details = $rows->map(fn ($r) => $r[5] + ['operation_name' => $r[3]])->unique()->values()->all();
                $people[$emp]['rows'][] = PerformanceStages::row($details) + ['key' => 'R'.$woId, 'class' => $semi ? 'semi' : 'finished', 'class_label' => $semi ? '半成品' : '成品', 'is_rework' => true,
                    'work_order_id' => (int) $woId, 'cutting_run_id' => null, 'work_order_no' => $wo->work_order_no,
                    'source_label' => $wo->rework_of_work_order_id ? '返工工单' : (self::SOURCE_LABELS[$wo->source_type] ?? $wo->source_type),
                    'item_name' => $wo->item_name, 'sales_order_no' => $wo->sales_order_no, 'unit_name' => $wo->unit_name ?: '台',
                    'operations' => $rows->pluck(3)->unique()->values()->all(), 'base_qty' => null, 'completed_in_month' => 0, 'completed_total' => 0,
                    'running' => false, 'finished' => false, 'my_month_minutes' => round($monthReworkMinutes, 1), 'my_total_minutes' => round($total, 1),
                    'my_minutes_per_unit' => null, 'wo_total_minutes' => null, 'wo_minutes_per_unit' => null];
            }
        }
        $out = array_values($people);
        foreach ($out as &$p) {
            usort($p['rows'], fn ($a, $b) => [empty($b['is_rework']), $b['completed_in_month'], $b['my_month_minutes']] <=> [empty($a['is_rework']), $a['completed_in_month'], $a['my_month_minutes']]);
            $p['month_rework_minutes'] = round($p['month_rework_minutes'] ?? 0, 1);
            foreach (['finished_units', 'semi_units', 'cut_pieces', 'month_minutes'] as $k) $p[$k] = round($p[$k], $k === 'month_minutes' ? 1 : 4);
        }
        unset($p);
        usort($out, fn ($a, $b) => [$b['finished_units'], $b['month_minutes']] <=> [$a['finished_units'], $a['month_minutes']]);
        return ['stages' => $this->stages->options(), 'production_stage_id' => $stageId,
            'month' => $month, 'start' => $start, 'end' => $end, 'kind' => $kind, 'employees' => $out,
            'additional_labor' => app(OrderChangeLaborService::class)->monthAdditional($start, $end, $employeeId, $stageId),
            'rule' => '按干活时间统计，不看出库。只要在工单上做过工序就算参与了这张工单本月完工的台数（多人一起做每人都算）；本人每台工时 = 本人在这张工单上累计工时 ÷ 工单投入台数，工单每台工时 = 全部人累计工时 ÷ 投入台数，工单没做完时还会增加。成品只算整机工单自己的工时，架子、电箱等半成品和集中开料单独列；集中开料还没结束的批次照算已计时的工时，件数在结束那天计入；发货执行按作业完成的日期计入。返工（返工计时、返工工单）单独标「返工」、单列返工工时，不算完工台数，也不进本月工时。'];
    }

    /** 按工单看工时对应的产品去向：已出库多少、已领用待出库多少、在库多少；已结算 / 未结算工时。 */
    public function workOrders(array $filters): array
    {
        $this->load();
        $today = now()->toDateString();
        $stageId = isset($filters['production_stage_id']) ? (int) $filters['production_stage_id'] : null;
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $rows = [];
        foreach ($this->units() as $unit) {
            if (! in_array($unit['kind'], ['work_order', 'cut'], true)) continue;
            $total = 0.0;
            $details = [];
            foreach ($this->labor[$unit['key']] ?? [] as $id => $emps) {
                $op = $unit['ops'][$id] ?? [];
                $stage = $op['stage'] ?? $this->stages->fields(null);
                if (! PerformanceStages::matches($stage, $stageId)) continue;
                $before = $total;
                foreach ($emps as $r) $total += $this->sumLabor($r, $today, true);
                if ($total > $before) $details[] = $stage + ['operation_name' => $op['name'] ?? '', 'labor_minutes' => round($total - $before, 2)];
            }
            if ($total <= 0) continue;
            $info = $this->unitInfo($unit, $today);
            if ($keyword !== '' && ! str_contains($info['work_order_no'].$info['item_name'].($info['sales_order_no'] ?? ''), $keyword)) continue;
            $f = $this->fraction($unit, $today, true);
            $sf = $this->scrapFraction($unit, $today, true);
            $row = $info + PerformanceStages::row($details) + ['labor_minutes' => round($total, 1), 'settled_minutes' => round($total * $f, 1), 'scrap_minutes' => round($total * $sf, 1),
                'unsettled_minutes' => round(max(0, $total * (1 - $f - $sf)), 1)];
            if (! empty($filters['only_unsettled']) && $row['unsettled_minutes'] < 0.05) continue;
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => $b['unsettled_minutes'] <=> $a['unsettled_minutes'] ?: ($b['work_order_id'] ?? 0) <=> ($a['work_order_id'] ?? 0));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $per = min(50, max(1, (int) ($filters['per_page'] ?? 10)));
        $sum = fn ($k) => round(array_sum(array_column($rows, $k)), 1);
        return ['stages' => $this->stages->options(), 'data' => array_slice($rows, ($page - 1) * $per, $per), 'total' => count($rows), 'current_page' => $page, 'per_page' => $per,
            'summary' => ['labor_minutes' => $sum('labor_minutes'), 'settled_minutes' => $sum('settled_minutes'), 'scrap_minutes' => $sum('scrap_minutes'), 'unsettled_minutes' => $sum('unsettled_minutes')]];
    }

    /** 一批（一张工单）的产出去向，每部分是否已出库、摊到多少工时。 */
    public function batch(?int $id, ?string $no): array
    {
        $this->load();
        $wo = $id ? ($this->wos[$id] ?? null) : collect($this->wos)->first(fn ($w) => $w->work_order_no === trim((string) $no));
        if (! $wo && ! $id && ($run = collect($this->runs)->first(fn ($r) => $r->run_no === trim((string) $no)))) return $this->runBatch($run);
        if (! $wo) throw new WorkOrderDomainException('work_order_not_found', '工单或开料记录不存在。', 404);
        $unit = $this->woUnit($wo);
        $today = now()->toDateString();
        $output = $unit['output'];
        $total = 0.0;
        foreach ($this->labor[$unit['key']] ?? [] as $emps) foreach ($emps as $r) $total += $this->sumLabor($r, $today, true);
        $base = $unit['base'] ?? $output;
        $per = $base > 0 ? $total / $base : 0.0;
        $usage = [];
        foreach ($this->direct[$wo->id] ?? [] as $e) {
            $usage[] = ['type' => 'shipped', 'type_label' => '直接发货', 'status_label' => '已出库', 'shipped' => true, 'target' => $e['shipment_no'],
                'sales_order_no' => $e['order_no'], 'qty' => round($e['qty'], 4), 'shipped_qty' => round($e['qty'], 4), 'pending_qty' => 0, 'date' => $e['date'],
                'labor_minutes' => round($per * $e['qty'], 1)];
        }
        foreach ($this->returnsByWo[$wo->id] ?? [] as $r) {
            $usage[] = ['type' => 'return', 'type_label' => '客户退货', 'status_label' => '仅记录，不扣工时提成（售后按责任手动处理）', 'shipped' => false,
                'target' => $r['no'], 'sales_order_no' => $r['order_no'], 'qty' => round($r['qty'], 4), 'shipped_qty' => 0, 'pending_qty' => 0, 'date' => $r['date'], 'labor_minutes' => null];
        }
        foreach ($this->consumers[$wo->id] ?? [] as $c) {
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            $shipped = $cu['base'] > 0 ? max(0, min($c['n'], $c['n'] * $this->shippedQty($cu, $today) / $cu['base'])) : 0.0;
            $lost = 0.0;
            foreach ($this->scrapList($c['consumer']) as [$d, $n]) $lost += $cu['base'] > 0 ? $c['n'] * $n / $cu['base'] : 0;
            $pending = max(0, $c['n'] - $shipped - $lost);
            $cw = $this->wos[$c['consumer']];
            $usage[] = ['type' => 'consumed', 'type_label' => '装进 '.$cw->item_name, 'status_label' => ($pending < 0.0001 ? '已出库' : ($shipped > 0.0001 ? '部分出库' : '已领用，未出库')).($lost > 0.0001 ? '（其中随整机报废 '.round($lost, 2).'）' : ''),
                'shipped' => $pending < 0.0001, 'target' => $cw->work_order_no, 'target_work_order_id' => (int) $cw->id, 'sales_order_no' => $cw->sales_order_no,
                'qty' => round($c['n'], 4), 'shipped_qty' => round($shipped, 4), 'pending_qty' => round($pending, 4), 'scrapped_qty' => round($lost, 4), 'date' => null, 'position_path' => $c['position_path'],
                'labor_minutes' => round($per * $c['n'], 1)];
        }
        $info = $this->unitInfo($unit, $today);
        if ($info['in_stock_qty'] > 0) $usage[] = ['type' => 'stock', 'type_label' => '仍在库', 'status_label' => '未出库', 'shipped' => false, 'target' => '库存',
            'sales_order_no' => null, 'qty' => $info['in_stock_qty'], 'shipped_qty' => 0, 'pending_qty' => $info['in_stock_qty'], 'date' => null, 'labor_minutes' => round($per * $info['in_stock_qty'], 1)];
        if ($info['scrapped_qty'] > 0) $usage[] = ['type' => 'scrap', 'type_label' => '报废', 'status_label' => '报废（工时单独列出，不摊给合格品）', 'shipped' => false, 'target' => '-',
            'sales_order_no' => null, 'qty' => $info['scrapped_qty'], 'shipped_qty' => 0, 'pending_qty' => 0, 'date' => null, 'labor_minutes' => round($per * $info['scrapped_qty'], 1)];
        if ($info['other_qty'] > 0) $usage[] = ['type' => 'other', 'type_label' => '未完工 / 报废 / 其他', 'status_label' => '未出库', 'shipped' => false, 'target' => '-',
            'sales_order_no' => null, 'qty' => $info['other_qty'], 'shipped_qty' => 0, 'pending_qty' => $info['other_qty'], 'date' => null, 'labor_minutes' => round($per * $info['other_qty'], 1)];
        $f = $this->fraction($unit, $today, true);
        $sf = $this->scrapFraction($unit, $today, true);
        return ['work_order' => $info + ['labor_minutes' => round($total, 1), 'labor_minutes_per_unit' => $base > 0 ? round($per, 1) : null,
            'settled_minutes' => round($total * $f, 1), 'scrap_minutes' => round($total * $sf, 1), 'unsettled_minutes' => round(max(0, $total * (1 - $f - $sf)), 1)], 'usage' => $usage];
    }

    /** 与月账共用出库事件、个人份额和分币尾差。跨月发货必须先按月分人，再按订单合并。 */
    public function orderCommissions(array $orderIds): array
    {
        if (!$orderIds) return [];
        $this->load();
        $wanted = array_fill_keys($orderIds, true);
        $totals = [];
        foreach ($this->units() as $unit) {
            foreach ($unit['ops'] as $opId => $op) {
                $months = [];
                foreach ($this->commissionEvents($unit, $op) as $event) {
                    $id = $this->lines[$event['line_id']]['order_id'] ?? null;
                    if (isset($wanted[$id]) && ! empty($event['date'])) $months[substr($event['date'], 0, 7)][] = $event;
                }
                foreach ($months as $events) {
                    foreach ($this->commissionPools($unit, $opId, $op, $events) as $id => $pool) {
                        // 同一提成池跨多行，只有订单总额有账本依据，不自行拆分员工结算尾差。
                        $line = count($pool['lines']) === 1 ? array_key_first($pool['lines']) : 0;
                        foreach ($pool['allocated'] as $amount) {
                            $totals[$id][$line] = bcadd($totals[$id][$line] ?? '0', $amount, 2);
                        }
                    }
                }
            }
        }
        return $totals;
    }

    // ---------- 内部 ----------

    /** 产出与真实出库分开。完工口径只补订单工单尚未出库的余额，发货后同一份数量改由实发来源承接，仍归原完工月。 */
    private function commissionEvents(array $unit, array $op): array
    {
        if ($unit['kind'] === 'packing') return $unit['events'];
        $events = $this->events($unit, true);
        $out = [];
        foreach ($events as $event) {
            $line = $this->lines[$event['line_id']] ?? null;
            if (! $line) continue;
            $operation = $op['operation'] ?? $event['cut_operation'] ?? null;
            if (! $operation || $operation->execution_context !== 'production') continue;
            if ($line['trigger'] === 'work_order_completed' && empty($event['from_stock'])) {
                $wo = $this->wos[$operation->work_order_id];
                $operationDone = PerformanceAccrual::operationComplete($operation);
                if (! PerformanceAccrual::complete($wo) && ! $operationDone) continue;
                // 旧工序表没有 completed_at，以合格报工、完工入库的时间为准。无历史报工的完工状态取其变更日。
                $date = $wo->completed_at ?: ($this->operationDates[$operation->id] ?? $wo->closed_at
                    ?? ($operationDone ? $operation->updated_at : $wo->updated_at));
                if (! $date) {
                    $this->issues[] = "{$wo->work_order_no}：缺少完工日期，无法归入结算月份。";
                    continue;
                }
                $event['date'] = substr((string) $date, 0, 10);
            }
            $out[] = $event;
        }
        return $out;
    }

    /** 同一批产品可能卖进不同订单、不同整机位置，提成池必须按订单分开。 */
    private function commissionPools(array $unit, int $opId, array $op, array $events, array &$prices = []): array
    {
        $pools = [];
        foreach ($events as $event) {
            $line = $this->lines[$event['line_id']] ?? null;
            if (! $line || ! ($event['eligible'] ?? true)) continue;
            $operation = $op['operation'] ?? $event['cut_operation'] ?? null;
            $price = $event['price'] ?? $this->opRateFor((int) $operation->work_order_id, $operation, $event);
            $prices[implode('|', [$price['pricing_mode'], $price['rate'], $price['fixed_unit_price']])] = $price;
            $pool = PerformanceAccrual::pool($this->calc, $price, $line['amount'], $event['lf'], $event['pieces']);
            if ($pool === null) {
                $this->issues[] = ($price['source'] === 'missing' ? '未配置提成' : '缺少销售金额或业务汇率')
                    ."：{$op['name']}（{$line['order_no']}）";
                continue;
            }
            if (isset($event['cut_share'])) $pool = bcmul($pool, $event['cut_share'], 12);
            if (bccomp($pool, '0', 12) <= 0) continue;
            $id = $line['order_id'];
            $pools[$id]['lines'][$event['line_id']] = true;
            $pools[$id]['amount'] = bcadd($pools[$id]['amount'] ?? '0', $pool, 12);
        }
        foreach ($pools as $id => $pool) {
            $pools[$id]['allocated'] = $this->calc->splitCommission($pool['amount'], $this->sharesFor($unit['key'], $opId, $id));
        }
        return $pools;
    }

    private function units(): array
    {
        $units = [];
        foreach ($this->wos as $wo) if (isset($this->labor['W'.$wo->id]) || isset($this->shareInfo['W'.$wo->id])) $units[] = $this->woUnit($wo);
        foreach ($this->packing as $p) $units[] = $p;
        foreach ($this->runs as $r) if (isset($this->labor['C'.$r->id])) $units[] = $this->runUnit($r);
        return $units;
    }

    private function runUnit(object $r): array
    {
        $n = (float) $r->total_pieces;
        return ['key' => 'C'.$r->id, 'kind' => 'cut', 'run' => $r, 'output' => $n, 'base' => $n, 'ops' => [0 => ['name' => '集中开料', 'rate' => 'event']]];
    }

    /** 集中开料记录的产出去向：被哪些工单领走了多少件、出库没有；没领完的结余。 */
    private function runBatch(object $r): array
    {
        $unit = $this->runUnit($r);
        $today = now()->toDateString();
        $total = 0.0;
        foreach ($this->labor[$unit['key']] ?? [] as $emps) foreach ($emps as $rows) $total += $this->sumLabor($rows, $today, true);
        $per = $unit['base'] > 0 ? $total / $unit['base'] : 0.0;
        $usage = [];
        foreach ($this->runAlloc[(int) $r->id] ?? [] as $c) {
            if (! isset($this->wos[$c['consumer']])) continue;
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            $shipped = $cu['base'] > 0 ? max(0, min($c['n'], $c['n'] * $this->shippedQty($cu, $today) / $cu['base'])) : 0.0;
            $lost = 0.0;
            foreach ($this->scrapList($c['consumer']) as [$d, $q]) $lost += $cu['base'] > 0 ? $c['n'] * $q / $cu['base'] : 0;
            $pending = max(0, $c['n'] - $shipped - $lost);
            $cw = $this->wos[$c['consumer']];
            $usage[] = ['type' => 'consumed', 'type_label' => '领去做 '.$cw->item_name, 'status_label' => ($pending < 0.0001 ? '已出库' : ($shipped > 0.0001 ? '部分出库' : '已领用，未出库')).($lost > 0.0001 ? '（其中随产品报废 '.round($lost, 2).'）' : ''),
                'shipped' => $pending < 0.0001, 'target' => $cw->work_order_no, 'target_work_order_id' => (int) $cw->id, 'sales_order_no' => $cw->sales_order_no,
                'qty' => round($c['n'], 4), 'shipped_qty' => round($shipped, 4), 'pending_qty' => round($pending, 4), 'scrapped_qty' => round($lost, 4), 'date' => $c['date'],
                'labor_minutes' => round($per * $c['n'], 1)];
        }
        $info = $this->unitInfo($unit, $today);
        if ($info['other_qty'] > 0) $usage[] = ['type' => 'left', 'type_label' => '开了还没领（结余）', 'status_label' => '未领用，工时往后结转', 'shipped' => false, 'target' => '-',
            'sales_order_no' => null, 'qty' => $info['other_qty'], 'shipped_qty' => 0, 'pending_qty' => $info['other_qty'], 'date' => null, 'labor_minutes' => round($per * $info['other_qty'], 1)];
        $f = $this->fraction($unit, $today, true);
        $sf = $this->scrapFraction($unit, $today, true);
        return ['work_order' => $info + ['labor_minutes' => round($total, 1), 'labor_minutes_per_unit' => $unit['base'] > 0 ? round($per, 2) : null,
            'settled_minutes' => round($total * $f, 1), 'scrap_minutes' => round($total * $sf, 1), 'unsettled_minutes' => round(max(0, $total * (1 - $f - $sf)), 1)], 'usage' => $usage];
    }

    private function woUnit(object $wo): array
    {
        $stored = (float) $wo->stored_qty;
        $scrapped = array_sum(array_column($this->scraps[$wo->id] ?? [], 1));
        // 投入件数 = 合格 + 报废：完工按实际入库 + 报废，未完工按计划数（计划里已含后来报废的件）。
        $base = in_array($wo->status, ['completed', 'closed'], true) && $stored > 0 ? $stored + $scrapped : max((float) $wo->planned_qty, $stored + $scrapped);
        return ['key' => 'W'.$wo->id, 'kind' => 'work_order', 'wo' => $wo, 'output' => max(0, $base - $scrapped), 'base' => $base, 'ops' => $this->ops['W'.$wo->id] ?? []];
    }

    /** 产品最终出库事件（日期、订单行、占这张工单产出的件数 qty、占订单行的比例 lf）。 */
    private function events(array $unit, bool $commission = false): array
    {
        if ($unit['kind'] === 'packing') return $unit['events'];
        if ($unit['kind'] === 'cut') return $this->runEvents($unit['run'], $commission);
        $id = (int) $unit['wo']->id;
        if ($commission) $memo = &$this->completionMemo;
        else $memo = &$this->memo;
        if (isset($memo[$id])) return $memo[$id];
        $memo[$id] = [];
        $events = $this->direct[$id] ?? [];
        usort($events, fn ($a, $b) => $a['date'] <=> $b['date']);
        if ($commission && isset($this->completionSources[$id])) $events[] = $this->completionSources[$id];
        $events = $this->cap($events, $unit['output']);
        foreach ($this->consumers[$id] ?? [] as $c) {
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            if ($cu['base'] <= 0 || $c['N'] <= 0) continue;
            foreach ($this->events($cu, $commission) as $e) {
                $position = $c['position_path'] === '' || $e['position_path'] === null ? null
                    : ($e['position_path'] === '' ? $c['position_path'] : $e['position_path'].'/'.$c['position_path']);
                // qty 只管原有工时结算；lf 按本位置完整需求/净领用分母分提成，外购批次同样占池。
                $pieces = PerformanceAccrual::childPieces($e['pieces'], number_format($cu['base'], 8, '.', ''), $c['required'], $c['n'], $c['N']);
                $events[] = ['pieces' => $pieces, 'qty' => $c['n'] * $e['qty'] / $cu['base'], 'lf' => bcmul($e['lf'], bcdiv((string) $c['n'], (string) $c['N'], 12), 12),
                    'position_path' => $position] + $e;
            }
        }
        if ($commission) {
            // 母单完工事件会沿领料关系向下传。经过备货件时只保留实发事件，后续各级均归发运月。
            $fromStock = $unit['wo']->source_type === 'stock';
            if ($fromStock) $events = array_filter($events, fn ($event) => $event['type'] === 'ship');
            $remaining = PerformanceAccrual::goodOutput($unit['wo'], (string) array_sum(array_column($this->scraps[$id] ?? [], 1)));
            foreach ($events as &$event) {
                if ($fromStock) $event['from_stock'] = true;
                $event['pieces'] = PerformanceAccrual::minimum($remaining, $event['pieces']);
                $remaining = bcsub($remaining, $event['pieces'], 12);
            }
            unset($event);
        }
        return $memo[$id] = $events;
    }

    /** 集中开料：领用工单的产品出库时，按领走件数 ÷ 那张工单投入件数 结算这批的件数；提成比例随事件带上。 */
    private function runEvents(object $r, bool $commission): array
    {
        $key = 'C'.$r->id;
        if ($commission) $memo = &$this->completionMemo;
        else $memo = &$this->memo;
        if (isset($memo[$key])) return $memo[$key];
        $events = [];
        foreach ($this->runAlloc[(int) $r->id] ?? [] as $c) {
            if (! isset($this->wos[$c['consumer']])) continue;
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            if ($cu['base'] <= 0) continue;
            if (! isset($this->runOps[$c['op']])) continue;
            foreach ($this->events($cu, $commission) as $e) {
                $events[] = ['qty' => $c['n'] * $e['qty'] / $cu['base'], 'cut_operation' => $this->runOps[$c['op']],
                    'cut_share' => $this->runShare[(int) $r->id][$c['consumer']][$c['op']] ?? '0'] + $e;
            }
        }
        return $memo[$key] = $events;
    }

    /** 同一批产品最多按产出件数结算一次：退回后再发出去的，超出部分不再计工时和提成。 */
    private function cap(array $events, float $output): array
    {
        $left = number_format($output, 8, '.', '');
        $out = [];
        foreach ($events as $e) {
            if (bccomp($left, '0', 8) <= 0) break;
            if (bccomp($e['pieces'], $left, 8) > 0) {
                $e['lf'] = bcmul($e['lf'], bcdiv($left, $e['pieces'], 12), 12);
                $e['pieces'] = $left;
                $e['qty'] = (float) $left;
            }
            $left = bcsub($left, $e['pieces'], 8);
            $out[] = $e;
        }
        return $out;
    }

    private function shippedQty(array $unit, string $date): float
    {
        return array_sum(array_map(fn ($e) => $e['date'] <= $date ? $e['qty'] : 0, $this->events($unit)));
    }

    /** 已结算比例：截至某天已出库件数 ÷ 产出（inclusive=false 表示该日之前）。 */
    private function fraction(array $unit, string $date, bool $inclusive): float
    {
        $base = $unit['base'] ?? $unit['output'];
        if ($base <= 0) return 0.0;
        $q = array_sum(array_map(fn ($e) => ($inclusive ? $e['date'] <= $date : $e['date'] < $date) ? $e['qty'] : 0, $this->events($unit)));
        return max(0.0, min(1.0, $q / $base));
    }

    /** 报废比例：截至某天审批通过的报废件数 ÷ 投入件数。 */
    private function scrapFraction(array $unit, string $date, bool $inclusive): float
    {
        if (! in_array($unit['kind'], ['work_order', 'cut'], true) || ($unit['base'] ?? 0) <= 0) return 0.0;
        $q = 0.0;
        foreach ($unit['kind'] === 'cut' ? $this->runScrapList((int) $unit['run']->id) : $this->scrapList((int) $unit['wo']->id) as [$d, $n]) if ($inclusive ? $d <= $date : $d < $date) $q += $n;
        return min(1.0, $q / $unit['base']);
    }

    /** 报废件数（按日期）：本工单报废的，加上装进去的整机/上级件报废时连带的。 */
    private function scrapList(int $id, array $path = []): array
    {
        if (isset($this->scrapMemo[$id])) return $this->scrapMemo[$id];
        $list = $this->scraps[$id] ?? [];
        foreach ($this->consumers[$id] ?? [] as $c) {
            if (in_array($c['consumer'], $path, true)) continue;
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            if ($cu['base'] <= 0) continue;
            foreach ($this->scrapList($c['consumer'], [...$path, $id]) as [$d, $n]) $list[] = [$d, $c['n'] * $n / $cu['base']];
        }
        return $this->scrapMemo[$id] = $list;
    }

    /** 集中开料的件随领用工单的产品报废的件数。 */
    private function runScrapList(int $runId): array
    {
        $list = [];
        foreach ($this->runAlloc[$runId] ?? [] as $c) {
            if (! isset($this->wos[$c['consumer']])) continue;
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            if ($cu['base'] <= 0) continue;
            foreach ($this->scrapList($c['consumer']) as [$d, $n]) $list[] = [$d, $c['n'] * $n / $cu['base']];
        }
        return $list;
    }

    private function sumLabor(array $rows, string $date, bool $inclusive): float
    {
        $sum = 0.0;
        foreach ($rows as [$d, $m]) if ($inclusive ? $d <= $date : $d < $date) $sum += $m;
        return $sum;
    }

    private function unitInfo(array $unit, string $date): array
    {
        if ($unit['kind'] === 'packing') {
            $shipped = $unit['events'] && $unit['events'][0]['date'] <= $date;
            return ['key' => $unit['key'], 'kind' => 'packing', 'work_order_id' => null, 'work_order_no' => $unit['shipment_no'], 'source_label' => '发货执行',
                'item_name' => trim(($unit['package_no'] ?? '').' '.$unit['item_name']), 'sales_order_no' => $unit['order_no'], 'unit_name' => '', 'output_qty' => 1,
                'shipped_qty' => $shipped ? 1 : 0, 'consumed_pending_qty' => 0, 'in_stock_qty' => 0, 'other_qty' => 0, 'pending_qty' => $shipped ? 0 : 1, 'scrapped_qty' => 0,
                'status_label' => $shipped ? '已发货' : '未发货'];
        }
        if ($unit['kind'] === 'cut') {
            $r = $unit['run'];
            $taken = 0.0;
            foreach ($this->runAlloc[(int) $r->id] ?? [] as $c) foreach ($c['dated'] as [$d, $q]) if ($d <= $date) $taken += $q;
            $shipped = max(0, min($unit['output'], $this->shippedQty($unit, $date)));
            $lost = 0.0;
            foreach ($this->runScrapList((int) $r->id) as [$d, $n]) if ($d <= $date) $lost += $n;
            $left = max(0, $unit['output'] - $taken);
            return ['key' => $unit['key'], 'kind' => 'cut', 'work_order_id' => null, 'cutting_run_id' => (int) $r->id, 'work_order_no' => $r->run_no, 'source_label' => '集中开料',
                'item_name' => $r->output_item_name.'（开料）', 'sales_order_no' => null, 'unit_name' => '件', 'output_qty' => round($unit['output'], 4),
                'shipped_qty' => round($shipped, 4), 'consumed_pending_qty' => round(max(0, $taken - $shipped - $lost), 4), 'scrapped_inside_qty' => round($lost, 4),
                'in_stock_qty' => 0, 'other_qty' => round($left, 4), 'left_qty' => round($left, 4), 'pending_qty' => round(max(0, $unit['output'] - $shipped), 4),
                'returned_qty' => 0, 'scrapped_qty' => 0, 'status_label' => $unit['output'] - $shipped < 0.0001 ? '已全部出库' : ($shipped > 0.0001 ? '部分出库' : '未出库')];
        }
        $wo = $unit['wo'];
        $direct = array_sum(array_map(fn ($e) => $e['date'] <= $date && ($e['type'] ?? 'ship') === 'ship' ? $e['qty'] : 0, $this->direct[$wo->id] ?? []));
        $consumed = 0.0; $consumedShipped = 0.0;
        foreach ($this->consumers[$wo->id] ?? [] as $c) {
            $consumed += max(0, $this->sumLabor($c['dated'], $date, true));
            $cu = $this->woUnit($this->wos[$c['consumer']]);
            if ($cu['base'] > 0) $consumedShipped += max(0, min($c['n'], $c['n'] * $this->shippedQty($cu, $date) / $cu['base']));
        }
        $returned = array_sum(array_map(fn ($r) => $r['date'] <= $date ? $r['qty'] : 0, $this->returnsByWo[$wo->id] ?? []));
        $stock = $this->stock[$wo->id] ?? 0.0;
        $shipped = max(0, min($unit['output'], $this->shippedQty($unit, $date)));
        $scrapped = 0.0;
        $scrapInside = 0.0;
        foreach ($this->scraps[$wo->id] ?? [] as [$d, $n]) if ($d <= $date) $scrapped += $n;
        foreach ($this->scrapList((int) $wo->id) as [$d, $n]) if ($d <= $date) $scrapInside += $n;
        $scrapInside -= $scrapped;
        $other = max(0, $unit['output'] - $direct - $consumed - $stock);
        return ['key' => $unit['key'], 'kind' => 'work_order', 'work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no,
            'source_label' => self::SOURCE_LABELS[$wo->source_type] ?? $wo->source_type, 'item_name' => $wo->item_name, 'sales_order_no' => $wo->sales_order_no,
            'unit_name' => $wo->unit_name, 'output_qty' => round($unit['output'], 4), 'shipped_qty' => round($shipped, 4),
            'consumed_pending_qty' => round(max(0, $consumed - $consumedShipped - $scrapInside), 4), 'scrapped_inside_qty' => round(max(0, $scrapInside), 4), 'in_stock_qty' => round($stock, 4), 'other_qty' => round($other, 4),
            'pending_qty' => round(max(0, $unit['output'] - $shipped), 4), 'returned_qty' => round(max(0, $returned), 4), 'scrapped_qty' => round($scrapped, 4),
            'status_label' => $unit['output'] - $shipped < 0.0001 ? '已全部出库' : ($shipped > 0.0001 ? '部分出库' : '未出库')];
    }

    private function shippedTo(array $events): array
    {
        $out = [];
        foreach ($events as $e) {
            $type = $e['type'] ?? 'ship';
            $k = $type.'|'.$e['order_no'].'|'.$e['date'];
            $out[$k] ??= ['type' => $type, 'type_label' => '出库',
                'sales_order_no' => $e['order_no'], 'date' => $e['date'], 'qty' => 0.0];
            $out[$k]['qty'] += $e['qty'];
        }
        return array_values(array_map(fn ($r) => ['qty' => round($r['qty'], 4)] + $r, $out));
    }

    private function roundRow(array $r, bool $amounts): array
    {
        foreach (['opening', 'new', 'settled', 'closing', 'scrap', 'rework', 'disposition', 'cancelled', 'actual_new_minutes'] as $k) $r[$k] = round(max(0, $r[$k] ?? 0), 2);
        $r['commission'] = $amounts ? $this->calc->round($r['commission']) : null;
        return $r;
    }

    private function name(string $key, int $opId, int $emp): string
    {
        return $this->shares[$key.'#names'][$emp] ?? ('员工#'.$emp);
    }

    private function load(): void
    {
        if ($this->loaded) return;
        $this->loaded = true;
        foreach (DB::table('erp_mfg_work_orders')->where('status', '!=', 'cancelled')->orderBy('id')->get() as $wo) {
            $this->wos[(int) $wo->id] = $wo;
            $this->woByKey[$wo->item_id.'|'.$wo->work_order_no] = (int) $wo->id;
        }
        foreach (DB::table('erp_mfg_unit_reports')->where('result', 'scrap')->where('review_status', 'approved')
            ->groupBy('work_order_id', DB::raw('DATE(reviewed_at)'))->selectRaw('work_order_id, DATE(reviewed_at) AS d, COUNT(DISTINCT unit_id) AS n')->get() as $r)
            $this->scraps[(int) $r->work_order_id][] = [(string) $r->d, (float) $r->n];
        // 订单行金额（折人民币）和数量
        $orders = DB::table('erp_sales_orders')->whereIn('id', DB::table('erp_sales_shipments')->select('sales_order_id'))
            ->orWhereIn('id', DB::table('erp_mfg_work_orders')->where('source_type', 'sales_order')->whereNotNull('sales_order_id')->select('sales_order_id'))
            ->get()->keyBy('id');
        $this->resolver->preloadOrders($orders->keys()->all());
        foreach (DB::table('erp_sales_order_lines')->whereIn('sales_order_id', $orders->keys()->all() ?: [0])->where('line_status', '!=', 'removed')->get() as $l) {
            $o = $orders[$l->sales_order_id];
            $foreign = strtoupper((string) ($o->currency ?: 'CNY')) !== strtoupper((string) ($o->base_currency ?: 'CNY'));
            $rate = ! $foreign ? '1' : (bccomp((string) ($o->business_exchange_rate ?? 0), '0', 10) > 0 ? (string) $o->business_exchange_rate : null);
            $q = (float) $l->item_base_required_qty > 0 ? (string) $l->item_base_required_qty : (string) $l->order_qty;
            $policy = $this->resolver->policyForOrder((int) $o->id);
            $this->lines[(int) $l->id] = ['amount' => $rate === null || $l->amount_incl_tax === null ? null : bcmul((string) $l->amount_incl_tax, $rate, 12),
                'trigger' => $policy['settlement_trigger'], 'accessory_enabled' => $policy['accessory_commission_enabled'],
                'demand' => PerformanceAccrual::demand($l, $q),
                'active' => $o->order_status !== 'cancelled' && $l->line_status !== 'cancelled'
                    && ! in_array($l->line_type, ['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'], true),
                'qty' => $q, 'order_no' => $o->sales_order_no, 'order_id' => (int) $o->id, 'item_name' => $l->product_name ?: $l->item_name,
                'shipment_item_name' => $l->item_name ?: $l->sku_name ?: $l->product_name];
        }
        // 出库（发货）事实
        $shipDates = [];
        $shippedByLine = [];
        $shippedByOrderWork = [];
        $ships = DB::table('erp_sales_shipment_lines as l')->join('erp_sales_shipments as s', 's.id', '=', 'l.shipment_id')
            ->whereNotIn('l.line_status', ['cancelled', 'replaced'])
            ->where('s.shipment_status', '!=', 'cancelled')->where(fn ($w) => $w->whereNotNull('l.dispatched_at')->orWhereIn('s.shipment_status', ['shipped', 'completed']))
            ->get(['l.id', 'l.shipment_id', 's.shipment_no', 'l.sales_order_line_id', 'l.item_id', 'l.batch_no', 'l.base_qty', 'l.performance_plan', DB::raw('DATE(COALESCE(l.dispatched_at, s.shipped_at, s.updated_at)) AS d')]);
        foreach ($ships as $s) {
            $shipDates[(int) $s->shipment_id] = min($shipDates[(int) $s->shipment_id] ?? $s->d, $s->d);
            $woId = $this->woByKey[$s->item_id.'|'.$s->batch_no] ?? null;
            $line = $this->lines[(int) $s->sales_order_line_id] ?? null;
            if (! $line || bccomp($line['qty'], '0', 8) <= 0) continue;
            $shippedByLine[$s->sales_order_line_id] = bcadd($shippedByLine[$s->sales_order_line_id] ?? '0', $s->base_qty, 8);
            if (! $woId) continue;
            if ((int) $this->wos[$woId]->sales_order_line_id === (int) $s->sales_order_line_id) {
                $shippedByOrderWork[$woId] = bcadd($shippedByOrderWork[$woId] ?? '0', $s->base_qty, 8);
            }
            $this->direct[$woId][] = ['type' => 'ship', 'date' => $s->d, 'line_id' => (int) $s->sales_order_line_id, 'order_no' => $line['order_no'], 'shipment_no' => $s->shipment_no,
                'qty' => (float) $s->base_qty, 'pieces' => $s->base_qty, 'lf' => bcdiv((string) $s->base_qty, $line['qty'], 12), 'shipment_line_id' => (int) $s->id,
                'root_work_order_id' => $woId, 'position_path' => '',
                'root_plan' => json_decode((string) ($s->performance_plan ?: $this->wos[$woId]->performance_plan), true)];
            $this->lineShipped[(int) $s->sales_order_line_id][$woId] = ($this->lineShipped[(int) $s->sales_order_line_id][$woId] ?? 0) + (float) $s->base_qty;
        }
        $this->loadCompletionSources($shippedByLine, $shippedByOrderWork);
        $this->loadReturns();
        // 领退料先按物理用料行回冲，再按 BOM 位置归池；同一位置可拆给多道工序领料。
        $net = [];
        $dated = [];
        $materials = DB::table('erp_mfg_work_order_materials')->get()->keyBy('id');
        $required = [];
        foreach ($materials as $material) {
            $posKey = $material->position_path ?: '#'.$material->id;
            $required[(int) $material->work_order_id][$posKey] = bcadd($required[(int) $material->work_order_id][$posKey] ?? '0', $material->required_qty, 8);
        }
        foreach (DB::table('erp_inventory_transaction_items as ti')->join('erp_mfg_material_issues as i', 'i.id', '=', 'ti.source_id')->where('ti.source_type', 'mfg_material_issue')
            ->groupBy('i.work_order_id', 'ti.source_item_id', 'ti.item_id', 'ti.batch_no', DB::raw('DATE(ti.created_at)'))
            ->selectRaw('i.work_order_id, ti.source_item_id, ti.item_id, ti.batch_no, DATE(ti.created_at) AS d, SUM(-ti.change_qty) AS q')->get() as $r) {
            $net[$r->work_order_id][$r->source_item_id][$r->item_id][(string) $r->batch_no] = bcadd(
                $net[$r->work_order_id][$r->source_item_id][$r->item_id][(string) $r->batch_no] ?? '0', $r->q, 8);
            $dated[$r->work_order_id][$r->source_item_id][$r->item_id][(string) $r->batch_no][] = [$r->d, (float) $r->q];
        }
        foreach (DB::table('erp_mfg_material_return_lines as l')->join('erp_mfg_material_returns as r', 'r.id', '=', 'l.return_id')->where('r.status', 'approved')
            ->groupBy('l.work_order_id', 'l.material_id', 'l.component_item_id', 'l.batch_no', DB::raw('DATE(COALESCE(r.reviewed_at, r.updated_at))'))
            ->selectRaw('l.work_order_id, l.material_id, l.component_item_id, l.batch_no, DATE(COALESCE(r.reviewed_at, r.updated_at)) AS d, SUM(l.qty) AS q')->get() as $r)
            if (isset($net[$r->work_order_id][$r->material_id][$r->component_item_id][(string) $r->batch_no])) {
                $net[$r->work_order_id][$r->material_id][$r->component_item_id][(string) $r->batch_no] = bcsub(
                    $net[$r->work_order_id][$r->material_id][$r->component_item_id][(string) $r->batch_no], $r->q, 8);
                $dated[$r->work_order_id][$r->material_id][$r->component_item_id][(string) $r->batch_no][] = [$r->d, -(float) $r->q];
            }
        foreach ($net as $consumer => $materialRows) {
            if (! isset($this->wos[$consumer])) continue;
            $positions = [];
            foreach ($materialRows as $materialId => $items) {
                $path = (string) ($materials->get($materialId)?->position_path ?? '');
                $posKey = $path !== '' ? $path : '#'.$materialId;
                $positions[$posKey] ??= ['path' => $path, 'total' => '0', 'rows' => []];
                foreach ($items as $itemId => $batches) foreach ($batches as $batch => $q) {
                    if (bccomp($q, '0', 8) > 0) $positions[$posKey]['total'] = bcadd($positions[$posKey]['total'], $q, 8);
                    $positions[$posKey]['rows'][] = ['material' => $materialId, 'item' => $itemId, 'batch' => $batch, 'qty' => $q];
                }
            }
            // 未领用的拆分用料行也属于该位置完整需求，不能因只领了一道工序而提前分完池子。
            foreach ($positions as $posKey => $position) {
                $demand = $required[(int) $consumer][$posKey] ?? '0';
                $total = bccomp($position['total'], $demand, 8) > 0 ? $position['total'] : $demand;
                foreach ($position['rows'] as $row) {
                    $producer = $this->woByKey[$row['item'].'|'.$row['batch']] ?? null;
                    if ($producer && $producer !== $consumer && $row['qty'] > 0.00000001)
                        $this->consumers[$producer][] = ['consumer' => $consumer, 'n' => $row['qty'], 'N' => $total, 'required' => $demand,
                            'material_id' => $row['material'], 'position_path' => $position['path'],
                            'dated' => $dated[$consumer][$row['material']][$row['item']][$row['batch']] ?? []];
                }
            }
        }
        // 工时、工序、份额（返工计时、返工工单单独记，不进结算和提成）
        $reworkWos = DB::table('erp_mfg_work_orders')->whereNotNull('rework_of_work_order_id')->pluck('id')->all();
        foreach (DB::table('erp_mfg_labor_sessions as s')->join('erp_mfg_work_order_operations as o', 'o.id', '=', 's.work_order_operation_id')
            ->where('s.status', '!=', 'active')->whereNotNull('s.ended_at')->where(fn ($w) => $w->where('s.is_rework', true)->orWhereIn('s.work_order_id', $reworkWos ?: [0]))
            ->groupBy('s.work_order_id', 'o.production_stage_id', 'o.stage_name', 'o.operation_name', 's.employee_legacy_id', 's.employee_name', DB::raw('DATE(s.ended_at)'))
            ->selectRaw('s.work_order_id, o.production_stage_id, o.stage_name, o.operation_name, s.employee_legacy_id, s.employee_name, DATE(s.ended_at) AS d, SUM(s.labor_minutes) AS m')->get() as $s)
            $this->rework[(int) $s->employee_legacy_id][] = [(string) $s->d, (float) $s->m, (int) $s->work_order_id, $s->operation_name.'（返工）', $s->employee_name, $this->stages->fields($s)];
        foreach (DB::table('erp_mfg_labor_sessions')->where('status', '!=', 'active')->whereNotNull('ended_at')->where('is_rework', false)->whereNotIn('work_order_id', $reworkWos ?: [0])
            ->groupBy('work_order_id', 'work_order_operation_id', 'employee_legacy_id', 'employee_name', DB::raw('DATE(ended_at)'))
            ->selectRaw('work_order_id, work_order_operation_id, employee_legacy_id, employee_name, DATE(ended_at) AS d, SUM(labor_minutes) AS m')->get() as $s) {
            $this->labor['W'.$s->work_order_id][(int) $s->work_order_operation_id][(int) $s->employee_legacy_id][] = [$s->d, (float) $s->m];
            $this->shares['W'.$s->work_order_id.'#names'][(int) $s->employee_legacy_id] = $s->employee_name;
        }
        $this->loadRuns();
        $allNormalWoIds = array_values(array_diff(array_keys($this->wos), array_map('intval', $reworkWos)));
        $fixedAll = DB::table('erp_mfg_task_participants')->whereIn('work_order_id', $allNormalWoIds ?: [0])->where('lane', 'normal')->where('is_active', true)->get();
        $fixed = $fixedAll->groupBy('work_order_operation_id');
        $contributions = $this->resolver->manufacturingContributors(DB::table('erp_mfg_work_order_operations')->whereIn('work_order_id', $allNormalWoIds ?: [0])->pluck('id')->all());
        $laborWoIds = array_map(fn ($k) => (int) substr($k, 1), array_filter(array_keys($this->labor), fn ($k) => $k[0] === 'W'));
        $partWoIds = $fixedAll->pluck('work_order_id')->map(fn ($v) => (int) $v)->unique()->all();
        $reportWoIds = DB::table('erp_mfg_work_order_operations')->whereIn('id', array_keys(array_filter($contributions)) ?: [0])->pluck('work_order_id')->all();
        $woIds = array_values(array_unique(array_merge($laborWoIds, $partWoIds, $reportWoIds)));
        foreach (DB::table('erp_mfg_work_order_operations')->whereIn('work_order_id', $woIds ?: [0])->where('execution_context', 'production')->get() as $op)
            $this->ops['W'.$op->work_order_id][(int) $op->id] = ['name' => $op->operation_name, 'rate' => 'event', 'operation' => $op, 'stage' => $this->stages->fields($op)];
        foreach ($woIds as $woId) {
            if (! isset($this->wos[$woId])) continue;
            $key = 'W'.$woId;
            $opsLabor = $this->labor[$key] ?? [];
            foreach ($this->ops[$key] ?? [] as $opId => $op) {
                $emps = $opsLabor[$opId] ?? [];
                $people = $fixed->get($opId, collect());
                foreach ($people as $p) $this->shares[$key.'#names'][(int) $p->employee_legacy_id] ??= $p->employee_name;
                $activeIds = array_values(array_unique($people->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all()));
                $actual = $contributions[$opId] ?? [];
                foreach ($actual as $id => $person) $this->shares[$key.'#names'][$id] ??= $person['name'];
                $runs = $this->runMinutes[$woId][$opId] ?? [];
                // 与订单统计一致，只有派工、没有任何出工或产出的工序不进入分摊。
                if (! $actual && ! $runs && (float) $op['operation']->completed_qty <= 0
                    && ! PerformanceAccrual::operationComplete($op['operation'])
                    && ($this->wos[$woId]->source_type === 'stock' || ! PerformanceAccrual::complete($this->wos[$woId]))) continue;
                // 并入集中开料的工序：本道计时的人与开料人一起按工时分（runShare 另算开料人），不套负责人规则。
                // 换下的人有真实工时或合格报工就保留；未出工的历史挂名不进入分摊池。
                $ids = array_values(array_unique(array_merge($runs ? array_keys($emps) : array_keys($actual), $activeIds)));
                if ($ids === []) continue;
                $labor = $runs ? $this->opShares($emps, $runs) : null;
                if ($labor !== null) $this->shares[$key][$opId] = $labor;
                $owner = $people->firstWhere('role', 'owner');
                $this->shareInfo[$key][$opId] = ['type' => ProductionShareResolver::SOURCE_MFG, 'id' => (int) $opId, 'ids' => $ids,
                    'owner' => $owner ? (int) $owner->employee_legacy_id : null, 'labor' => $labor,
                    'operation_id' => $op['operation']->operation_id, 'production_stage_id' => $op['operation']->production_stage_id];
            }
        }
        // 集中开料在领用工序里的工时占比（这道工序自己计时的人 + 各批开料按领走工时，一起按工时分提成）。
        foreach ($this->runMinutes as $woId => $opsRuns) foreach ($opsRuns as $opId => $runs) {
            $own = 0.0;
            foreach ($this->labor['W'.$woId][$opId] ?? [] as $list) $own += array_sum(array_column($list, 1));
            $all = $own + array_sum($runs);
            foreach ($runs as $runId => $m) $this->runShare[$runId][$woId][$opId] = $all > 0 ? bcdiv(number_format($m, 6, '.', ''), number_format($all, 6, '.', ''), 12) : '0';
        }
        foreach ($this->runs as $r) if (isset($this->labor['C'.$r->id])) $this->shares['C'.$r->id][0] = $this->opShares($this->labor['C'.$r->id][0]);
        $this->loadPacking($shipDates);
        foreach (DB::table('erp_inventory_balances')->where('quantity_on_hand', '>', 0)->groupBy('item_id', 'batch_no')->selectRaw('item_id, batch_no, SUM(quantity_on_hand) AS q')->get() as $b) {
            $woId = $this->woByKey[$b->item_id.'|'.$b->batch_no] ?? null;
            if ($woId) $this->stock[$woId] = (float) $b->q;
        }
    }

    /** 仅为订单工单补未发余额。备货即使被整机领用，也须等销售出库。 */
    private function loadCompletionSources(array $assigned, array $shippedByWork): void
    {
        if (! in_array('work_order_completed', array_column($this->lines, 'trigger'), true)) return;
        $this->operationDates = DB::table('erp_mfg_unit_reports')->where('result', 'passed')->where('is_rework', false)
            ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', 'approved'))
            ->groupBy('work_order_operation_id')->selectRaw('work_order_operation_id, MAX(COALESCE(reviewed_at, created_at)) as completed')
            ->pluck('completed', 'work_order_operation_id')->all();
        foreach ($this->wos as $id => $wo) {
            $lineId = (int) $wo->sales_order_line_id;
            $line = $this->lines[$lineId] ?? null;
            if (! $line || ! $line['active'] || $line['trigger'] !== 'work_order_completed'
                || $wo->source_type !== 'sales_order' || $wo->rework_of_work_order_id || (int) $wo->sales_order_id !== $line['order_id']) continue;
            $left = bcsub($line['demand'], $assigned[$lineId] ?? '0', 8);
            $output = PerformanceAccrual::goodOutput($wo, (string) array_sum(array_column($this->scraps[$id] ?? [], 1)));
            $remaining = bcsub($output, $shippedByWork[$id] ?? '0', 8);
            $qty = PerformanceAccrual::minimum($left, $remaining);
            if (bccomp($qty, '0', 8) <= 0) continue;
            $assigned[$lineId] = bcadd($assigned[$lineId] ?? '0', $qty, 8);
            $this->completionSources[$id] = ['type' => 'completion', 'line_id' => $lineId,
                'order_no' => $line['order_no'], 'qty' => (float) $qty, 'pieces' => $qty, 'lf' => bcdiv($qty, $line['qty'], 12),
                'root_work_order_id' => $id, 'position_path' => '', 'root_plan' => json_decode((string) $wo->performance_plan, true)];
        }
    }

    /** 集中开料记录：已结束的批次、各人计时、被哪些工单领走多少件和多少工时。 */
    private function loadRuns(): void
    {
        foreach (DB::table('erp_mfg_cutting_runs')->where('status', 'finished')->where('total_pieces', '>', 0)->get() as $r) $this->runs[(int) $r->id] = $r;
        if (! $this->runs) return;
        $ids = array_keys($this->runs);
        foreach (DB::table('erp_mfg_cutting_run_sessions')->whereIn('cutting_run_id', $ids)->where('status', '!=', 'active')->whereNotNull('ended_at')
            ->groupBy('cutting_run_id', 'employee_legacy_id', 'employee_name', DB::raw('DATE(ended_at)'))
            ->selectRaw('cutting_run_id, employee_legacy_id, employee_name, DATE(ended_at) AS d, SUM(labor_minutes) AS m')->get() as $s) {
            $this->labor['C'.$s->cutting_run_id][0][(int) $s->employee_legacy_id][] = [$s->d, (float) $s->m];
            $this->shares['C'.$s->cutting_run_id.'#names'][(int) $s->employee_legacy_id] = $s->employee_name;
        }
        $rows = DB::table('erp_mfg_cutting_run_allocations')->whereIn('cutting_run_id', $ids)
            ->groupBy('cutting_run_id', 'work_order_id', 'work_order_operation_id', DB::raw('DATE(created_at)'))
            ->selectRaw('cutting_run_id, work_order_id, work_order_operation_id, DATE(created_at) AS d, SUM(pieces) AS n, SUM(labor_minutes) AS m')->orderBy('d')->get();
        $group = [];
        foreach ($rows as $a) {
            $k = $a->cutting_run_id.'|'.$a->work_order_id.'|'.$a->work_order_operation_id;
            $group[$k] ??= ['run' => (int) $a->cutting_run_id, 'consumer' => (int) $a->work_order_id, 'op' => (int) $a->work_order_operation_id, 'n' => 0.0, 'm' => 0.0, 'date' => $a->d, 'dated' => []];
            $group[$k]['n'] += (float) $a->n;
            $group[$k]['m'] += (float) $a->m;
            $group[$k]['dated'][] = [$a->d, (float) $a->n];
        }
        foreach ($group as $g) {
            $this->runAlloc[$g['run']][] = $g;
            $this->runMinutes[$g['consumer']][$g['op']][$g['run']] = ($this->runMinutes[$g['consumer']][$g['op']][$g['run']] ?? 0) + $g['m'];
        }
        foreach (DB::table('erp_mfg_work_order_operations')->whereIn('id', array_unique(array_column($group, 'op')) ?: [0])->get() as $op)
            $this->runOps[(int) $op->id] = $op;
    }

    /**
     * 客户退货（只记录）：按退货到货日记，到货时就拒收退回客户的不算；待处理的后来退回客户，在处置那天记回。
     * 数量按到货当时的口径还原，后来的处置不改到货那天的记录。
     */
    private function loadReturns(): void
    {
        $disp = DB::table('erp_sales_return_dispositions')->get();
        $targets = $disp->filter(fn ($d) => $d->target_receipt_item_id && $d->target_receipt_item_id !== $d->source_receipt_item_id)->pluck('target_receipt_item_id')->map(fn ($v) => (int) $v)->all();
        $bySource = $disp->groupBy('source_receipt_item_id');
        $rows = DB::table('erp_sales_return_receipt_items as ri')->join('erp_sales_return_receipts as r', 'r.id', '=', 'ri.receipt_id')
            ->join('erp_sales_return_items as i', 'i.id', '=', 'ri.sales_return_item_id')->join('erp_sales_returns as sr', 'sr.id', '=', 'i.sales_return_id')
            ->where('r.receipt_status', '!=', 'cancelled')->where('sr.return_status', '!=', 'cancelled')
            ->get(['ri.id', 'ri.item_id', 'ri.batch_no', 'ri.received_base_qty', 'ri.rejected_base_qty', 'i.sales_order_line_id', 'r.receipt_date', 'r.receipt_no', 'sr.return_no']);
        foreach ($rows as $r) {
            if (in_array((int) $r->id, $targets, true)) continue;
            $mine = $bySource->get($r->id, collect());
            $movedOut = (float) $mine->filter(fn ($d) => $d->disposition === 'restock' && $d->target_receipt_item_id && $d->target_receipt_item_id !== $d->source_receipt_item_id)->sum('base_qty');
            $laterRejected = $mine->where('disposition', 'rejected');
            $qty = (float) $r->received_base_qty + $movedOut - (float) $r->rejected_base_qty + (float) $laterRejected->sum('base_qty');
            $this->addReturn((int) $r->sales_order_line_id, -$qty, (string) $r->receipt_date, (string) $r->return_no, (int) $r->item_id, (string) $r->batch_no);
            foreach ($laterRejected as $d) $this->addReturn((int) $r->sales_order_line_id, (float) $d->base_qty, substr((string) $d->created_at, 0, 10), (string) $r->return_no.'（退回客户）', 0, '');
        }
    }

    /**
     * 退货只记录：摊到这行商品发货用的各批工单（按发货数量比例），用于展示，不影响结算。
     * 预留口子：以后要按售后责任扣工时 / 提成，在这里按 lineReturns / returnsByWo 生成调整事件即可，月度结算会自动在退货当月体现。
     */
    private function addReturn(int $lineId, float $qty, string $date, string $no, int $itemId, string $batch): void
    {
        $line = $this->lines[$lineId] ?? null;
        $shipped = $this->lineShipped[$lineId] ?? [];
        $total = array_sum($shipped);
        if (abs($qty) < 0.00000001 || ! $line) return;
        $this->lineReturns[$lineId][] = ['date' => $date, 'qty' => -$qty, 'no' => $no, 'order_no' => $line['order_no'], 'line_id' => $lineId];
        if ($total <= 0) return;
        foreach ($shipped as $woId => $q) $this->returnsByWo[$woId][] = ['date' => $date, 'qty' => -$qty * $q / $total, 'no' => $no, 'order_no' => $line['order_no']];
    }

    /** 仅按作业冻结的内容 ID 取商品，分批装入路线快照，避免月账同时保留全部历史单据的 JSON。 */
    private function packingContents(Collection $ops): iterable
    {
        foreach ($ops->chunk(200) as $batch) {
            $byContent = DB::table('erp_shipment_packing_contents as c')->join('erp_sales_shipment_lines as sl', 'sl.id', '=', 'c.shipment_line_id')
                ->whereIn('c.shipment_id', $batch->pluck('shipment_id')->unique())->whereNotIn('sl.line_status', ['cancelled', 'replaced'])
                ->get(['c.id', 'c.shipment_id', 'c.sales_order_line_id', 'c.base_qty', 'c.routing_snapshot', 'c.source_snapshot',
                    'sl.dispatched_at', 'sl.batch_no', 'sl.item_id', 'sl.performance_plan'])->keyBy('id');
            foreach ($batch as $op) {
                $ids = array_map('intval', json_decode((string) $op->packing_content_ids, true) ?: []);
                yield [$op, $byContent->only($ids)->where('shipment_id', $op->shipment_id)];
            }
        }
    }

    /** 发货执行作业：一道包装作业是一个结算单元，随发货单发货结算，提成按包裹里各订单行数量占比。 */
    private function loadPacking(array $shipDates): void
    {
        $this->loadPicking();
        $ops = DB::table('erp_shipment_packing_operations as op')->join('erp_sales_shipments as s', 's.id', '=', 'op.shipment_id')->leftJoin('erp_sales_orders as o', 'o.id', '=', 's.sales_order_id')
            ->join('erp_sales_shipment_packages as p', 'p.id', '=', 'op.package_id')
            ->where('op.status', '!=', 'CANCELLED')->where('s.shipment_status', '!=', 'cancelled')
            ->orderBy('op.shipment_id')->orderBy('op.id')
            ->get(['op.id', 'op.shipment_id', 'op.operation_id', 'op.routing_operation_id', 'op.operation_name_snapshot', 'op.shipment_operation_type_snapshot',
                'op.production_stage_id', 'op.stage_code_snapshot', 'op.stage_name_snapshot', 'op.sequence', 'op.capabilities_snapshot',
                'op.quality_mode_snapshot', 'op.pricing_mode_snapshot', 'op.fixed_unit_price_snapshot',
                'op.performance_rate_snapshot', 'op.packing_content_ids', 'op.status', 'op.completed_at', 'op.completed_base_qty',
                'p.package_no', 's.shipment_no', 's.shipment_status', 'o.sales_order_no']);
        if ($ops->isEmpty()) return;
        $sessions = DB::table('erp_shipment_packing_labor_sessions')->whereIn('operation_id', $ops->pluck('id'))->whereNotNull('ended_at')
            ->groupBy('operation_id', 'employee_legacy_id', DB::raw('DATE(ended_at)'))->selectRaw('operation_id, employee_legacy_id, DATE(ended_at) AS d, SUM(actual_labor_minutes) AS m')->get()->groupBy('operation_id');
        $names = DB::table('erp_shipment_packing_participants')->whereIn('operation_id', $ops->pluck('id'))->get()->groupBy('operation_id');
        $rates = app(PerformancePlanRateService::class);
        foreach ($this->packingContents($ops) as [$op, $contents]) {
            $active = $names->get($op->id, collect())->where('is_active', true);
            // 没计时但有有效参与人的包装/发货作业也必须进月度结算，否则订单统计有提成而月度台账漏算。
            if (! $sessions->has($op->id) && $active->isEmpty()) continue;
            $key = 'P'.$op->id;
            $this->labor[$key][0] = [];
            foreach ($sessions->get($op->id, collect()) as $s) $this->labor[$key][0][(int) $s->employee_legacy_id][] = [$s->d, (float) $s->m];
            foreach ($names->get($op->id, collect()) as $p) $this->shares[$key.'#names'][(int) $p->employee_legacy_id] = $p->employee_name_snapshot;
            $owner = $active->first(fn ($p) => strtoupper((string) $p->role) === 'OWNER');
            $activeIds = array_values(array_unique($active->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all()));
            $this->shareInfo[$key][0] = ['type' => ProductionShareResolver::SOURCE_PACKING, 'id' => (int) $op->id,
                'ids' => $activeIds ?: array_keys($this->labor[$key][0]),
                'operation_id' => $op->operation_id, 'production_stage_id' => $op->production_stage_id,
                'owner' => $owner ? (int) $owner->employee_legacy_id : null, 'labor' => null];
            $events = [];
            $date = $shipDates[(int) $op->shipment_id] ?? null;
            $products = $contents->map(fn ($c) => $this->lines[$c->sales_order_line_id]['shipment_item_name'] ?? null)->filter()->unique();
            if ($date) {
                // D4：混批包裹按各内容行自己的产出工单冻结比例分别计提（事件级比例 rf），同一作业的工时/份额只记一次；查不到记未配置，不回退包装作业单一快照。
                foreach ($contents as $c) {
                    if (! $c->dispatched_at && ! in_array($op->shipment_status, ['shipped', 'completed'], true)) continue;
                    $line = $this->lines[(int) $c->sales_order_line_id] ?? null;
                    if (! $line || bccomp($line['qty'], '0', 8) <= 0) continue;
                    $price = $this->resolver->confirmedPackingPrice($line['order_id'], $op->id, $c->id)
                        ?? $rates->packingContentRate($c, $op,
                            fn ($b, $i) => ($this->wos[$this->woByKey[$i.'|'.$b] ?? 0] ?? null)
                                ?: DB::table('erp_mfg_work_orders')->where('work_order_no', $b)->where('item_id', $i)->first(), $line['accessory_enabled']);
                    $events[] = ['date' => $c->dispatched_at ? substr((string) $c->dispatched_at, 0, 10) : $date, 'line_id' => (int) $c->sales_order_line_id, 'order_no' => $line['order_no'], 'shipment_no' => $op->shipment_no,
                        'qty' => 0.0, 'pieces' => $c->base_qty, 'lf' => bcdiv((string) $c->base_qty, $line['qty'], 12),
                        'price' => $price, 'eligible' => $op->status === 'COMPLETED'];
                }
                if ($events) $events[0]['qty'] = 1.0;
            }
            $this->packing[] = ['key' => $key, 'kind' => 'packing', 'output' => 1.0, 'events' => $events, 'shipment_no' => $op->shipment_no, 'order_no' => $op->sales_order_no,
                'package_no' => $op->package_no, 'item_name' => $products->implode('、'),
                'completed_on' => $op->status === 'COMPLETED' && $op->completed_base_qty > 0 ? substr((string) $op->completed_at, 0, 10) : null,
                'ops' => [0 => ['name' => $op->operation_name_snapshot, 'stage' => $this->stages->fields($op, 'shipment'),
                    'pricing' => PerformancePlanRateService::pricing(['pricing_mode' => $op->pricing_mode_snapshot,
                        'rate' => $op->performance_rate_snapshot, 'fixed_unit_price' => $op->fixed_unit_price_snapshot])]]];
        }
    }

    /** 发货拣配工时归集（月度台账与订单统计同源对账；默认 performance_mode=none 提成为 0、工时如实入账）。 */
    private function loadPicking(): void
    {
        $tasks = DB::table('erp_shipment_pick_tasks as t')
            ->join('erp_sales_shipments as s', 's.id', '=', 't.shipment_id')
            ->join('erp_sales_shipment_lines as sl', 'sl.id', '=', 't.shipment_line_id')
            ->leftJoin('erp_sales_orders as o', 'o.id', '=', 't.sales_order_id')
            ->where(fn ($q) => $q->whereNull('o.order_status')->orWhere('o.order_status', '!=', 'cancelled'))
            ->where('t.status', '!=', 'CANCELLED')
            ->where('s.shipment_status', '!=', 'cancelled')
            ->whereNotIn('sl.line_status', ['cancelled', 'replaced'])
            ->get(['t.*', 's.shipment_no', 's.shipment_status', 's.shipped_at', 's.updated_at as shipment_updated_at',
                'o.sales_order_no', 'sl.dispatched_at', 'sl.line_status']);
        if ($tasks->isEmpty()) return;

        $sessions = DB::table('erp_shipment_pick_labor_sessions')->whereIn('pick_task_id', $tasks->pluck('id'))->whereNotNull('ended_at')
            ->groupBy('pick_task_id', 'employee_legacy_id', DB::raw('DATE(ended_at)'))
            ->selectRaw('pick_task_id, employee_legacy_id, DATE(ended_at) AS d, SUM(actual_labor_minutes) AS m')->get()->groupBy('pick_task_id');
        $names = DB::table('erp_shipment_pick_participants')->whereIn('pick_task_id', $tasks->pluck('id'))->get()->groupBy('pick_task_id');

        foreach ($tasks as $task) {
            $active = $names->get($task->id, collect())->where('is_active', true);
            if (! $sessions->has($task->id) && $active->isEmpty()) continue;
            $key = 'K'.$task->id;
            $this->labor[$key][0] = [];
            foreach ($sessions->get($task->id, collect()) as $s) $this->labor[$key][0][(int) $s->employee_legacy_id][] = [$s->d, (float) $s->m];
            foreach ($names->get($task->id, collect()) as $p) $this->shares[$key.'#names'][(int) $p->employee_legacy_id] = $p->employee_name_snapshot;
            $owner = $active->first(fn ($p) => strtoupper((string) $p->role) === 'OWNER');
            $activeIds = array_values(array_unique($active->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all()));
            $this->shareInfo[$key][0] = [
                'type' => ProductionShareResolver::SOURCE_PICKING,
                'id' => (int) $task->id,
                'ids' => $activeIds ?: array_keys($this->labor[$key][0]),
                'owner' => $owner ? (int) $owner->employee_legacy_id : null,
                'labor' => null,
            ];
            $events = [];
            // 只认本行实发；同单其他批次的日期不能提前结算本行拣配劳动。
            $date = $task->dispatched_at ?: (in_array($task->shipment_status, ['shipped', 'completed'], true) && $task->line_status === 'shipped'
                ? ($task->shipped_at ?: $task->shipment_updated_at) : null);
            $date = $date ? substr((string) $date, 0, 10) : null;
            if ($date && $task->sales_order_line_id && isset($this->lines[(int) $task->sales_order_line_id])) {
                $line = $this->lines[(int) $task->sales_order_line_id];
                if (bccomp($line['qty'], '0', 8) > 0) {
                    $qty = (string) ($task->picked_base_qty > 0 ? $task->picked_base_qty : $task->planned_base_qty);
                    $events[] = [
                        'date' => $task->dispatched_at ? substr((string) $task->dispatched_at, 0, 10) : $date,
                        'line_id' => (int) $task->sales_order_line_id,
                        'order_no' => $line['order_no'],
                        'shipment_no' => $task->shipment_no,
                        'qty' => 1.0,
                        'lf' => bcdiv($qty, $line['qty'], 12),
                        'price' => PerformancePlanRateService::pickingPrice($task), 'pieces' => $qty,
                        'eligible' => $task->status === 'COMPLETED' && $task->picked_base_qty > 0,
                    ];
                }
            }
            $this->packing[] = ['key' => $key, 'kind' => 'packing', 'output' => 1.0, 'events' => $events, 'shipment_no' => $task->shipment_no, 'order_no' => $task->sales_order_no,
                'item_name' => $this->lines[$task->sales_order_line_id]['shipment_item_name'] ?? '发货明细 #'.$task->shipment_line_id,
                'completed_on' => $task->status === 'COMPLETED' && $task->picked_base_qty > 0 ? substr((string) $task->completed_at, 0, 10) : null,
                'ops' => [0 => ['name' => '拣配', 'pricing' => PerformancePlanRateService::pickingPrice($task), 'stage' => $this->stages->fields(null, 'shipment')]]];
        }
    }

    /** 按这次实际消费去向取比例，不按生产工单缓存；同一批可进入多个整机、位置或单独销售方案。 */
    private function opRateFor(int $woId, object $op, array $event): array
    {
        $root = (int) $event['root_work_order_id'] === $woId && $event['position_path'] === '';
        $plan = $event['root_plan'];
        if ($root && ($plan['source'] ?? null) !== 'alone_sale') return PerformancePlanRateService::pricing((array) $op);
        $service = app(PerformancePlanRateService::class);
        $wo = $this->wos[$woId];
        $this->occMaps[$woId] ??= $service->occurrenceMap($wo);
        return $service->productionPlanRate($wo, $op, $plan, $event['position_path'], $this->occMaps[$woId][$op->id]['occurrence'] ?? null);
    }

    /** 该作业在这张订单里的个人份额：负责人规则 / 人工调整 / 结算快照统一走 ProductionShareResolver；集中开料仍按工时。 */
    private function sharesFor(string $key, int $opId, int $orderId): array
    {
        $info = $this->shareInfo[$key][$opId] ?? null;
        if (! $info) return $this->shares[$key][$opId] ?? [];
        $minutes = array_map(fn ($rows) => array_sum(array_column($rows, 1)), $this->labor[$key][$opId] ?? []);
        return $this->resolver->resolve($orderId ?: null, $info['type'], $info['id'], $info['ids'], $info['owner'], $info['labor'], [
            'operation_id' => $info['operation_id'] ?? null, 'production_stage_id' => $info['production_stage_id'] ?? null,
            'labor_minutes_by_employee' => $minutes,
        ])['shares'];
    }

    /**
     * 按实际工时占比的份额，只用于集中开料批次及并入集中开料的下料工序（开料人员没有负责人/协同人身份）。
     * 这道工序还用了集中开料（$runs：批次 => 领走工时）时，开料那部分算给开料的人（runShare），这里只返回本道计时的人的份额。
     */
    private function opShares(array $emps, array $runs = []): array
    {
        if ($runs) {
            $own = [];
            foreach ($emps as $id => $list) $own[$id] = array_sum(array_column($list, 1));
            $all = array_sum($own) + array_sum($runs);
            return array_map(fn ($m) => $all > 0 ? bcdiv(number_format($m, 6, '.', ''), number_format($all, 6, '.', ''), 12) : '0', $own);
        }
        $rows = [];
        foreach ($emps as $id => $list) $rows[] = ['employee_legacy_id' => $id, 'actual_labor_minutes' => array_sum(array_column($list, 1))];
        return collect($this->calc->laborShares($rows))->mapWithKeys(fn ($s) => [(int) $s['employee_legacy_id'] => $s['share_ratio']])->all();
    }
}
