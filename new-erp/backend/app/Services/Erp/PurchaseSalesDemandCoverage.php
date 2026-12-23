<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrderFulfillment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** 只投影待转数量。实际到货占用仍由库存过账流程写入，不能提前改销售履约状态。 */
final class PurchaseSalesDemandCoverage
{
    public function withPendingQuantity(Builder $awaiting): Builder
    {
        $rows = $awaiting->select(['id', 'sales_order_id', 'sales_order_line_id', 'item_id'])
            ->selectRaw('GREATEST(0, COALESCE(item_base_qty, fulfillment_qty)) AS qty')->toBase();
        $links = app(PurchaseRequestSalesAllocationService::class)->available()
            ? 'erp_purchase_request_sales_links'
            : "(SELECT NULL id, NULL purchase_request_id, NULL purchase_request_item_id,
                NULL sales_order_id, NULL sales_order_item_id, NULL qty, NULL status WHERE FALSE)";

        // 多张销售单可共用同一采购行，必须先按完整归属分配；可见范围和列表筛选在外层生效。
        // 用同一个查询完成三段合并、逐行冲抵和过滤，分页 count 和取数使用相同口径。
        // 窗口中累计需求减去覆盖量，再限制在本行数量以内，即为按履约 ID 顺序冲抵后的本行余量。
        $sql = <<<SQL
            WITH awaiting AS ({$rows->toSql()}),
            materials AS (
                SELECT DISTINCT item_id FROM awaiting
            ),
            {$this->supplySql()},
            {$this->allocationSql($links)}
            SELECT a.id AS fulfillment_id,
                LEAST(a.qty, GREATEST(0, SUM(a.qty) OVER (
                    PARTITION BY a.sales_order_id, a.item_id ORDER BY a.id
                ) - COALESCE(o.qty, 0))) AS pending_base_qty
            FROM after_line a
            LEFT JOIN order_coverage o ON o.sales_order_id = a.sales_order_id AND o.item_id = a.item_id
            SQL;

        $remaining = DB::query()->fromRaw("($sql) AS balances", $rows->getBindings());

        return SalesOrderFulfillment::query()
            ->joinSub($remaining, 'pending', 'pending.fulfillment_id', '=', 'erp_sales_order_fulfillments.id')
            ->select(['erp_sales_order_fulfillments.*', 'pending.pending_base_qty']);
    }

    private function supplySql(): string
    {
        // 需求和计划均以基本单位占用来源。计划的 remaining_qty 仅表示未分供应商，
        // 分完供应商但尚未下单的部分仍在途。订单 received_qty 在确认到货时就会增加，
        // 故保留 received 状态的订单，只按正式过账的入库基本量核减。
        return <<<SQL
            posted AS (
                SELECT r.order_id, i.order_item_id, i.item_id,
                    SUM(COALESCE(i.final_stockable_base_qty, i.qualified_base_qty, 0)) AS qty
                FROM erp_purchase_receipt_items i
                JOIN materials m ON m.item_id = i.item_id
                JOIN erp_purchase_receipts r ON r.id = i.receipt_id
                WHERE r.receipt_status = 'confirmed' AND r.confirm_status = 'confirmed'
                    AND r.stock_post_status = 'posted' AND i.inventory_posting_status = 'posted'
                    AND i.is_stock_item_snapshot = 1 AND i.order_item_id IS NOT NULL
                GROUP BY r.order_id, i.order_item_id, i.item_id
            ),
            stages AS (
                SELECT i.item_id, i.request_id, i.id AS request_item_id,
                    NULL AS order_id, NULL AS order_item_id, 1 AS factor,
                    i.remaining_qty * {$this->sourceFactorSql()} AS qty
                FROM erp_purchase_request_items i
                JOIN materials m ON m.item_id = i.item_id
                JOIN erp_purchase_requests r ON r.id = i.request_id
                WHERE r.deleted_at IS NULL AND r.request_status NOT IN ('cancelled','closed','rejected')
                    AND (r.status IS NULL OR r.status NOT IN ('cancelled','closed','rejected'))
                    AND i.line_status NOT IN ('cancelled','closed','rejected') AND i.remaining_qty > 0

                UNION ALL
                SELECT i.item_id, i.request_id, i.request_item_id, NULL, NULL, 1,
                    GREATEST(0, COALESCE(NULLIF(i.required_qty, 0), i.plan_qty) - i.ordered_qty)
                        * {$this->sourceFactorSql()}
                FROM erp_purchase_plan_items i
                JOIN materials m ON m.item_id = i.item_id
                JOIN erp_purchase_plans p ON p.id = i.plan_id
                WHERE p.plan_status NOT IN ('cancelled','closed','rejected') AND p.audit_status <> 'rejected'
                    AND i.line_status NOT IN ('cancelled','closed','rejected')
                    AND i.status NOT IN ('cancelled','closed','rejected')
                    AND (i.request_id IS NOT NULL OR i.request_item_id IS NOT NULL)

                UNION ALL
                SELECT i.item_id, COALESCE(i.request_id, pi.request_id), COALESCE(i.request_item_id, pi.request_item_id),
                    i.order_id, i.id, {$this->orderFactorSql()},
                    GREATEST(0, COALESCE(NULLIF(i.planned_base_qty, 0),
                        COALESCE(NULLIF(i.purchase_qty, 0), i.order_qty) * {$this->orderFactorSql()}) - COALESCE(b.qty, 0))
                FROM erp_purchase_order_items i
                JOIN materials m ON m.item_id = i.item_id
                JOIN erp_purchase_orders o ON o.id = i.order_id
                LEFT JOIN erp_purchase_plan_items pi ON pi.id = i.plan_item_id AND pi.item_id = i.item_id
                    AND (i.plan_id IS NULL OR pi.plan_id = i.plan_id)
                LEFT JOIN posted b ON b.order_item_id = i.id AND b.order_id = i.order_id AND b.item_id = i.item_id
                WHERE o.purchase_status NOT IN ('cancelled','closed','rejected','voided') AND o.audit_status <> 'rejected'
                    AND i.line_status NOT IN ('cancelled','closed','rejected')
            )
            SQL;
    }

    /** 只有旧行按采购单位存量时才换算，不能把新行的 required_base_qty 再乘一次包装系数。 */
    private function sourceFactorSql(): string
    {
        return <<<SQL
            CASE WHEN i.unit_id IS NULL OR i.unit_id = COALESCE(
                i.purchase_conversion_snapshot->>'$.base_unit_id',
                (SELECT COALESCE(u.standard_unit_id, u.id) FROM erp_items t JOIN erp_units u ON u.id = t.unit_id WHERE t.id = i.item_id)
            ) THEN 1 ELSE COALESCE(
                {$this->snapshotFactorSql()},
                (SELECT c.factor FROM erp_item_purchase_conversions c
                 WHERE c.item_id = i.item_id AND c.purchase_unit_id = i.unit_id AND c.status = 'active' AND c.factor > 0
                    AND (c.effective_from IS NULL OR c.effective_from <= NOW())
                    AND (c.effective_to IS NULL OR c.effective_to > NOW())
                 ORDER BY c.id DESC LIMIT 1), 1
            ) END
            SQL;
    }

    private function orderFactorSql(): string
    {
        return "COALESCE({$this->snapshotFactorSql()}, NULLIF(i.planned_base_qty, 0) / NULLIF(i.purchase_qty, 0),
            NULLIF(i.conversion_factor_snapshot, 0), 1)";
    }

    private function snapshotFactorSql(): string
    {
        return <<<'SQL'
            COALESCE(NULLIF(CAST(i.purchase_conversion_snapshot->>'$.conversion_factor_snapshot' AS DECIMAL(28,8)), 0),
                NULLIF(CAST(i.purchase_conversion_snapshot->>'$.planned_base_qty' AS DECIMAL(28,8)), 0)
                    / NULLIF(CAST(i.purchase_conversion_snapshot->>'$.purchase_qty' AS DECIMAL(28,8)), 0))
            SQL;
    }

    private function allocationSql(string $links): string
    {
        // 申请关余量不撤销已经生成的下游。三段沿同一申请行合并，只有申请头的历史单据
        // 仅在同物料唯一时推断明细；订单同时带计划和申请引用时也只会进入一次。
        // 每笔关联受来源余量和自身额度双重限制，逐行分配优先，直连次之，最后才归申请头。
        // 部分过账后，已满足的销售行不再占用剩余在途数量。关联原额度仍须从整单分配中排除，
        // 避免同一笔采购经直连和申请头重复冲抵。直连可分多次登记，先合并同一销售单的额度。
        return <<<SQL
            sources AS (
                SELECT s.item_id, s.order_id, s.order_item_id, s.factor, ROUND(s.qty, 8) AS qty,
                    i.id AS source_line_id, r.id AS source_id,
                    CASE WHEN r.source_type = 'sales' AND r.source_id REGEXP '^[0-9]+$'
                        THEN CAST(r.source_id AS UNSIGNED) END AS sales_order_id
                FROM stages s
                LEFT JOIN erp_purchase_request_items i ON i.item_id = s.item_id
                    AND (s.request_id IS NULL OR i.request_id = s.request_id)
                    AND i.id = COALESCE(s.request_item_id, (
                        SELECT IF(COUNT(*) = 1, MIN(ri.id), NULL) FROM erp_purchase_request_items ri
                        WHERE ri.request_id = s.request_id AND ri.item_id = s.item_id
                    ))
                LEFT JOIN erp_purchase_requests r ON r.id = COALESCE(i.request_id, s.request_id)
                    AND (s.request_item_id IS NULL OR i.id IS NOT NULL)
                WHERE s.qty >= 0.00000001
            ),
            by_source AS (
                SELECT source_line_id, source_id, item_id, SUM(qty) AS qty
                FROM sources WHERE source_line_id IS NOT NULL
                GROUP BY source_line_id, source_id, item_id
            ),
            line_links AS (
                SELECT s.source_line_id, s.item_id, l.sales_order_id, l.sales_order_item_id, l.id,
                    s.qty AS available, l.qty AS quota, LEAST(l.qty, COALESCE(a.qty, 0)) AS needed
                FROM by_source s
                JOIN {$links} l ON l.purchase_request_item_id = s.source_line_id
                    AND l.purchase_request_id = s.source_id AND l.status = 'active' AND l.qty > 0
                LEFT JOIN (
                    SELECT sales_order_id, sales_order_line_id, item_id, SUM(qty) AS qty
                    FROM awaiting GROUP BY sales_order_id, sales_order_line_id, item_id
                ) a ON a.sales_order_id = l.sales_order_id AND a.sales_order_line_id = l.sales_order_item_id
                    AND a.item_id = s.item_id
            ),
            line_coverage AS (
                SELECT sales_order_id, sales_order_item_id, item_id, SUM(covered) AS qty FROM (
                    SELECT l.*, LEAST(needed, GREATEST(0, available + needed -
                        SUM(needed) OVER (PARTITION BY source_line_id ORDER BY id))) AS covered
                    FROM line_links l
                ) shares GROUP BY sales_order_id, sales_order_item_id, item_id
            ),
            after_line AS (
                SELECT a.id, a.sales_order_id, a.item_id,
                    LEAST(a.qty, GREATEST(0, SUM(a.qty) OVER (
                        PARTITION BY a.sales_order_id, a.item_id, a.sales_order_line_id ORDER BY a.id
                    ) - COALESCE(l.qty, 0))) AS qty
                FROM awaiting a
                LEFT JOIN line_coverage l ON l.sales_order_id = a.sales_order_id
                    AND l.item_id = a.item_id AND l.sales_order_item_id = a.sales_order_line_id
            ),
            unassigned AS (
                SELECT s.item_id, s.order_id, s.order_item_id, s.sales_order_id, s.factor,
                    CASE WHEN l.quota IS NULL THEN s.qty ELSE LEAST(s.qty, GREATEST(0,
                        SUM(s.qty) OVER (PARTITION BY s.source_line_id ORDER BY s.order_item_id ROWS UNBOUNDED PRECEDING)
                        - l.quota)) END AS qty
                FROM sources s
                LEFT JOIN (SELECT source_line_id, SUM(quota) AS quota FROM line_links GROUP BY source_line_id) l
                    ON l.source_line_id = s.source_line_id
            ),
            direct_quotas AS (
                SELECT s.item_id, s.order_item_id, l.sales_order_id, MIN(l.id) AS id, s.qty AS available,
                    ROUND(SUM(l.purchase_qty * s.factor), 8) AS quota
                FROM unassigned s
                JOIN erp_sales_order_purchase_links l ON l.purchase_order_item_id = s.order_item_id
                    AND l.purchase_order_id = s.order_id AND l.status = 'active' AND l.purchase_qty > 0
                WHERE s.qty > 0
                GROUP BY s.item_id, s.order_item_id, l.sales_order_id, s.qty
            ),
            direct_links AS (
                SELECT l.*, LEAST(l.quota, COALESCE(a.qty, 0)) AS needed
                FROM direct_quotas l
                LEFT JOIN (
                    SELECT sales_order_id, item_id, SUM(qty) AS qty
                    FROM after_line GROUP BY sales_order_id, item_id
                ) a ON a.sales_order_id = l.sales_order_id AND a.item_id = l.item_id
            ),
            order_coverage AS (
                SELECT sales_order_id, item_id, SUM(covered) AS qty FROM (
                    SELECT sales_order_id, item_id, LEAST(needed, GREATEST(0, available + needed -
                        SUM(needed) OVER (PARTITION BY order_item_id ORDER BY id))) AS covered
                    FROM direct_links
                    UNION ALL
                    SELECT s.sales_order_id, s.item_id, GREATEST(0, s.qty - COALESCE(l.quota, 0))
                    FROM unassigned s
                    LEFT JOIN (SELECT order_item_id, SUM(quota) AS quota FROM direct_links GROUP BY order_item_id) l
                        ON l.order_item_id = s.order_item_id
                    WHERE s.sales_order_id IS NOT NULL
                ) shares GROUP BY sales_order_id, item_id
            )
            SQL;
    }
}
