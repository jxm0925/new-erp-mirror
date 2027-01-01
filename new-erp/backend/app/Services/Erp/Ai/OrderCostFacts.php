<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\SalesReturnSettlementService;
use Illuminate\Support\Facades\DB;

/** 只由 OrderFullCostQueryService 在权限和订单范围过滤后调用。多条明细独立归集，避免连表乘积。 */
trait OrderCostFacts
{
    private function facts(array $ids): array
    {
        $lines = DB::table('erp_sales_order_lines')->whereIn('sales_order_id', $ids)
            ->whereNotIn('line_status', ['removed', 'cancelled'])->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'sales_order_id', 'product_id', 'product_name', 'sku_id', 'sku_name', 'item_id', 'item_name',
                'order_qty', 'shipped_qty', 'unit_name_snapshot', 'line_type', 'amount_incl_tax', 'amount'])
            ->groupBy('sales_order_id');

        // 与 SalesReturnSettlementService::orderCreditAmount 一致，避免在只读事务中触发该写入链路的锁读。
        $returns = DB::table('erp_sales_returns as r')->whereIn('r.sales_order_id', $ids)
            ->whereNotIn('r.return_status', ['draft', 'cancelled']);
        $refunds = (clone $returns)->join('erp_sales_return_terms as t', 't.sales_return_id', '=', 'r.id')
            ->where('t.return_type', SalesReturnSettlementService::TYPE_REFUND);
        $credits = (clone $refunds)->groupBy('r.sales_order_id')
            ->selectRaw('r.sales_order_id, SUM(t.credit_amount) AS amount')->pluck('amount', 'sales_order_id');
        $lineCredits = $refunds->join('erp_sales_return_items as i', 'i.sales_return_id', '=', 'r.id')
            ->join('erp_sales_return_item_credits as c', 'c.sales_return_item_id', '=', 'i.id')
            ->groupBy('i.sales_order_line_id')->selectRaw('i.sales_order_line_id, SUM(c.credit_amount) AS amount')
            ->pluck('amount', 'sales_order_line_id');
        $openReturns = $returns->whereIn('r.return_status', ['pending_receipt', 'partial_received', 'received'])
            ->pluck('r.id', 'r.sales_order_id');

        // 与 SalesOrderActualCostService 相同，认正式过账退货流水。退货分配表内尚预留的金额不能冲成本。
        $reversals = DB::table('erp_sales_returns as r')->whereIn('r.sales_order_id', $ids)
            ->join('erp_sales_return_receipts as rr', 'rr.sales_return_id', '=', 'r.id')
            ->join('erp_inventory_transaction_items as i', 'i.source_id', '=', 'rr.id')->where('i.source_type', 'sales_return_receipt')
            ->join('erp_inventory_transactions as t', 't.id', '=', 'i.transaction_id')
            ->where('t.transaction_type', 'sales_return_inbound')->where('t.posting_status', 'posted')
            ->leftJoin('erp_sales_return_receipt_items as ri', 'ri.id', '=', 'i.source_item_id')
            ->leftJoin('erp_sales_return_items as l', 'l.id', '=', 'ri.sales_return_item_id')
            ->groupBy('r.sales_order_id', 'l.sales_order_line_id')
            ->selectRaw('r.sales_order_id, l.sales_order_line_id, SUM(i.cost_amount) AS amount')->get()->groupBy('sales_order_id');

        $shipments = DB::table('erp_sales_shipments as s')->whereIn('s.sales_order_id', $ids)
            ->whereIn('s.shipment_status', ['outbound_posted', 'partially_shipped', 'shipped', 'completed'])
            ->select(['s.id', 's.sales_order_id', 's.actual_cost_amount', 's.actual_freight_amount', 's.delivery_mode'])
            ->selectSub(DB::table('erp_sales_shipment_packages as p')->whereColumn('p.shipment_id', 's.id')
                ->where('p.package_status', 'shipped')->selectRaw('SUM(p.freight_amount)'), 'package_freight')
            ->get();
        $outbound = DB::table('erp_sales_shipment_lines')->whereIn('shipment_id', $shipments->pluck('id'))
            ->groupBy('shipment_id', 'sales_order_line_id')
            ->selectRaw('shipment_id, sales_order_line_id, SUM(cost_amount_snapshot) AS amount')->get()->groupBy('shipment_id');
        $shipments = $shipments->groupBy('sales_order_id');

        // 包材随实际过账发生，早于发货。不能因整单尚未发货就漏掉这部分实耗。
        $packing = DB::table('erp_shipment_packing_materials as m')
            ->join('erp_shipment_packing_operations as op', 'op.id', '=', 'm.operation_id')
            ->join('erp_sales_shipments as s', 's.id', '=', 'op.shipment_id')
            ->join('erp_inventory_transactions as t', 't.id', '=', 'm.inventory_transaction_id')
            ->whereIn('s.sales_order_id', $ids)->where('t.posting_status', 'posted')
            ->where('t.transaction_type', 'shipment_packing_material_outbound')
            ->whereNull('t.reversed_at')
            ->get(['s.sales_order_id', 'op.packing_content_ids', 'm.cost_amount_snapshot'])->groupBy('sales_order_id');
        $contents = DB::table('erp_shipment_packing_contents as c')
            ->join('erp_sales_shipments as s', 's.id', '=', 'c.shipment_id')
            ->whereIn('s.sales_order_id', $ids)->pluck('c.sales_order_line_id', 'c.id');

        $cases = DB::table('erp_aftersales_cases as c')->whereIn('c.sales_order_id', $ids);
        $openCases = (clone $cases)->whereNotIn('c.status', ['closed', 'cancelled'])->pluck('c.id', 'c.sales_order_id');
        $actions = $cases->join('erp_aftersales_actions as a', 'a.case_id', '=', 'c.id')
            ->where('a.status', '!=', 'cancelled')->groupBy('c.sales_order_id')
            ->selectRaw("c.sales_order_id,
                SUM(CASE WHEN a.action_type = 'compensation' AND a.status = 'completed' THEN a.compensation_amount ELSE 0 END) AS compensation,
                SUM(CASE WHEN a.freight_payer = 'company' THEN a.freight_amount ELSE 0 END) AS freight,
                MAX(CASE WHEN a.freight_payer = 'company' AND a.freight_amount IS NULL THEN 1 ELSE 0 END) AS freight_missing")
            ->get()->keyBy('sales_order_id');
        // 换机与单纯补发都产生独立出库。序列行可能共用同一流水，直接取逐行拆好的正数成本。
        $reships = DB::table('erp_aftersales_reships as r')->whereIn('r.sales_order_id', $ids)
            ->join('erp_aftersales_reship_items as i', 'i.reship_id', '=', 'r.id')
            ->join('erp_inventory_transactions as t', 't.id', '=', 'r.inventory_transaction_id')
            ->where('r.status', 'shipped')->where('t.posting_status', 'posted')
            ->where('t.transaction_type', 'aftersales_reship_outbound')->groupBy('r.sales_order_id', 'i.sales_order_line_id')
            ->selectRaw('r.sales_order_id, i.sales_order_line_id, SUM(i.cost_amount) AS amount,
                COUNT(*) - COUNT(i.cost_amount) AS missing')->get()->groupBy('sales_order_id');
        $settledShares = DB::table('erp_production_share_settlements')->whereIn('sales_order_id', $ids)
            ->where('status', 'settled')->pluck('id', 'sales_order_id');
        $production = $this->productionFacts($ids);
        $purchase = $this->pendingPurchases($ids, $production);

        return compact('lines', 'credits', 'lineCredits', 'openReturns', 'reversals', 'shipments', 'outbound', 'packing', 'contents',
            'openCases', 'actions', 'reships', 'settledShares', 'production', 'purchase');
    }

    private function productionFacts(array $ids): array
    {
        $fields = ['w.id', 'w.sales_order_id', 'w.work_order_no', 'w.status', 'w.cost_status'];
        $query = DB::table('erp_mfg_work_orders as w')->where('w.status', '!=', 'cancelled');
        $orders = (clone $query)->where('w.source_type', 'sales_order')->whereIn('w.sales_order_id', $ids)->get($fields)->keyBy('id');
        $roots = $orders->pluck('sales_order_id', 'id')->all();
        $owners = $roots;
        $parents = array_keys($roots);
        $shared = [];
        // 半成品/返工子单只挂 parent_work_order_id。逐层沿正式关联追溯，已访问的子单不重复收取。
        while ($parents) {
            $children = (clone $query)->join('erp_mfg_work_order_links as l', 'l.child_work_order_id', '=', 'w.id')
                ->whereIn('l.parent_work_order_id', $parents)->where('l.qty', '>', 0)
                ->where('w.source_type', 'work_order')->whereNull('w.sales_order_id')
                ->select([...$fields, 'l.parent_work_order_id'])
                // 多父单的判断不能局限在当前页，否则跨页查看会把共享的整批投入重复算给各单。
                ->selectSub(DB::table('erp_mfg_work_order_links as other')
                    ->join('erp_mfg_work_orders as p', 'p.id', '=', 'other.parent_work_order_id')
                    ->whereColumn('other.child_work_order_id', 'w.id')
                    ->whereColumn('other.parent_work_order_id', '!=', 'l.parent_work_order_id')
                    ->where('other.qty', '>', 0)->where('p.status', '!=', 'cancelled')->selectRaw('1')->limit(1), 'shared')
                ->get();
            $parents = [];
            foreach ($children as $child) {
                if ($child->shared) {
                    $shared[$child->parent_work_order_id] = true;
                    continue;
                }
                if (isset($owners[$child->id])) continue;
                $owners[$child->id] = $owners[$child->parent_work_order_id];
                $orders->put($child->id, $child);
                $parents[] = $child->id;
            }
        }

        $woIds = array_keys($owners);
        $byWorkOrder = fn (string $table) => DB::table('erp_mfg_'.$table)->whereIn('work_order_id', $woIds);
        $sum = fn ($q, string $field = 'cost_amount') => $q->groupBy('work_order_id')
            ->selectRaw("work_order_id, SUM($field) AS amount")->pluck('amount', 'work_order_id');
        // ReceiptService::postConfirmed 的材料池。已分摊的半成品入库成本会随父单领料进入父单净耗，不能再加一次。
        $issues = $sum($byWorkOrder('material_issues'));
        $returns = $sum($byWorkOrder('material_returns')->where('status', 'approved'));
        $batches = $sum($byWorkOrder('cutting_batches')->where('status', 'settled'), 'net_cost_amount');
        $allocations = $sum($byWorkOrder('cutting_allocations'));
        $runs = $sum($byWorkOrder('cutting_run_allocations'));
        $unsettled = $byWorkOrder('cutting_batches')->whereIn('status', ['issued', 'awaiting_confirm'])->pluck('id', 'work_order_id');
        $receipts = $sum($byWorkOrder('receipts')->where('status', 'confirmed')->whereNotNull('inventory_transaction_id'));
        $losses = $sum(DB::table('erp_cancellation_production_dispositions')->whereIn('work_order_id', $woIds), 'loss_material_cost');
        $reports = $byWorkOrder('unit_reports')->groupBy('work_order_id')->selectRaw("work_order_id,
            SUM(CASE WHEN result = 'failed' THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN result = 'scrap' AND review_status = 'approved' THEN 1 ELSE 0 END) AS scrap")
            ->get()->keyBy('work_order_id');

        $data = [];
        foreach ($orders as $id => $wo) {
            $cut = bcadd(bcadd($batches[$id] ?? '0', $allocations[$id] ?? '0', 4), $runs[$id] ?? '0', 4);
            $actual = bcadd(bcsub($issues[$id] ?? '0', $returns[$id] ?? '0', 4), $cut, 4);
            $unreceived = bcsub(bcsub($actual, $receipts[$id] ?? '0', 4), $losses[$id] ?? '0', 4);
            $data[$owners[$id]][$id] = [
                'work_order_id' => $id, 'work_order_no' => $wo->work_order_no, 'is_child' => !isset($roots[$id]),
                'shared_child_unallocated' => isset($shared[$id]),
                'status' => $wo->status, 'cost_status' => $wo->cost_status,
                'issue_cost' => $issues[$id] ?? '0.0000', 'approved_return_cost' => $returns[$id] ?? '0.0000',
                'cutting_net_cost' => $cut, 'net_material_cost' => $actual,
                'received_cost' => $receipts[$id] ?? '0.0000', 'disposition_loss' => $losses[$id] ?? '0.0000',
                'unreceived_material_balance' => $unreceived,
                'open_cutting' => isset($unsettled[$id]), 'rework_count' => (int) ($reports[$id]->failed ?? 0),
                'scrap_count' => (int) ($reports[$id]->scrap ?? 0),
            ];
        }
        return $data;
    }

    /** 仅检查关联采购是否仍在途或金额待定，不把采购合同额再算入已出库成本。 */
    private function pendingPurchases(array $ids, array $production): array
    {
        $links = DB::table('erp_sales_order_purchase_links')->whereIn('sales_order_id', $ids)->where('status', 'active')
            ->selectRaw('sales_order_id, NULL AS work_order_id, purchase_order_item_id');
        $requests = DB::table('erp_purchase_request_items as i')->join('erp_purchase_requests as r', 'r.id', '=', 'i.request_id')
            ->whereNull('r.deleted_at')->where('r.request_status', '!=', 'cancelled');
        $sources = (clone $requests)->where('r.source_type', 'sales')->whereIn('r.source_id', $ids)
            ->selectRaw('r.source_id AS sales_order_id, NULL AS work_order_id, i.id AS request_item_id, i.item_id');
        $sources->unionAll((clone $requests)->join('erp_purchase_request_sales_links as l', 'l.purchase_request_item_id', '=', 'i.id')
            ->whereIn('l.sales_order_id', $ids)->where('l.status', 'active')->selectRaw('l.sales_order_id, NULL, i.id, i.item_id'));
        $owners = [];
        foreach ($production as $id => $jobs) {
            foreach (array_keys($jobs) as $wo) $owners[$wo] = $id;
        }
        $sources->unionAll($requests->join('erp_mfg_purchase_demand_links as d', 'd.purchase_request_item_id', '=', 'i.id')
            ->whereIn('d.work_order_id', array_keys($owners))->selectRaw('NULL, d.work_order_id, i.id, i.item_id'));
        $links->unionAll(DB::table('erp_purchase_order_items as i')->leftJoin('erp_purchase_plan_items as p', 'p.id', '=', 'i.plan_item_id')
            ->joinSub($sources, 's', 's.request_item_id', '=', DB::raw('COALESCE(i.request_item_id,p.request_item_id)'))
            ->whereColumn('s.item_id', 'i.item_id')->select('s.sales_order_id', 's.work_order_id', 'i.id'));
        $pending = DB::query()->fromSub($links, 'l')
            ->join('erp_purchase_order_items as i', 'i.id', '=', 'l.purchase_order_item_id')
            ->join('erp_purchase_orders as p', 'p.id', '=', 'i.order_id')
            ->whereNotIn('p.purchase_status', ['cancelled', 'voided'])
            ->where(fn ($q) => $q->whereNotIn('p.purchase_status', ['closed', 'received'])
                ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('erp_purchase_receipt_items as ri')
                    ->join('erp_purchase_receipts as h', 'h.id', '=', 'ri.receipt_id')
                    ->whereColumn('ri.order_item_id', 'i.id')->where('h.receipt_status', '!=', 'cancelled')
                    ->where(fn ($w) => $w->whereIn('ri.settlement_status', ['pending_inspection', 'quality_hold'])
                        ->orWhere('ri.finance_fact_status', '!=', 'frozen'))))
            ->distinct()->get(['l.sales_order_id', 'l.work_order_id']);
        $result = [];
        foreach ($pending as $row) $result[$row->sales_order_id ?? $owners[$row->work_order_id]] = true;
        return $result;
    }
}
