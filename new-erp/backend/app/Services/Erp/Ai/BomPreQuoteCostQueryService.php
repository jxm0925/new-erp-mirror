<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Domain\Finance\Money;
use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\{Bom, ProductionRouting};
use App\Services\Erp\{BomExplosionEngine, BomOperationStandardService, BomPositionPerformanceService, ProductionFinancialProjectionService, ProductionMasterDataService, UnitConversionDomainService};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

/** 只读报价测算。用同一份有效版本、库存及采购事实计算原价和各档折扣。 */
final class BomPreQuoteCostQueryService
{
    public function __construct(
        private readonly AiToolAccess $access,
        private readonly BomExplosionEngine $engine,
        private readonly UnitConversionDomainService $units,
        private readonly BomOperationStandardService $standards,
        private readonly BomPositionPerformanceService $positions,
        private readonly ProductionMasterDataService $masterData,
    ) {}

    public function estimate(array $args, object $actor): array
    {
        abort_unless($this->access->canAnalyzeCost($actor), 403, '没有成本分析权限。');
        // JSON 浮点输入按可往返的十进制文本校验，避免 PHP 的短字符串转换先截去有效小数。
        if (is_float($args['quoted_unit_price'] ?? null)) $args['quoted_unit_price'] = json_encode($args['quoted_unit_price']);
        $integer = 'sometimes|required|integer|regex:/^\d+$/D';
        $args = Validator::make($args, [
            'sku_id' => $integer.'|min:1',
            'bom_id' => $integer.'|min:1',
            'keyword' => 'required_without_all:sku_id,bom_id|string|max:100',
            'quantity' => $integer.'|between:1,10000',
            'quoted_unit_price' => ['sometimes', 'required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'],
            'page' => $integer.'|between:1,1000000',
            'limit' => $integer.'|between:1,50',
        ])->validate();

        return DB::transaction(function () use ($args, $actor) {
            $query = $this->candidates($args);
            $total = (clone $query)->count();
            $page = (int) ($args['page'] ?? 1);
            $limit = (int) ($args['limit'] ?? 10);
            if ($total !== 1) {
                return [
                    'status' => $total ? 'ambiguous' : 'not_found', 'is_complete' => false,
                    'notes' => [$total ? '请指定候选 SKU 和 BOM 后再测算。' : '未找到已启用且在有效期内的默认 BOM。'],
                    'total' => $total, 'page' => $page, 'limit' => $limit, 'has_more' => $page * $limit < $total,
                    'candidates' => $query->orderBy('s.id')->orderBy('b.id')->forPage($page, $limit)
                        ->get()->map(fn ($row) => (array) $row)->all(),
                ];
            }

            $candidate = (array) $query->first();
            $selection = $this->engine->select($candidate['product_id'], $candidate['sku_id'], $candidate['output_item_id'],
                (int) $candidate['bom_id'], requireMaterials: true);
            if ($selection['status'] !== 'matched' || !$selection['bom']->is_default) {
                return $candidate + ['status' => 'unavailable', 'is_complete' => false,
                    'notes' => [$selection['block_reason'] ?: '默认 BOM 已变更，请重新查询。']];
            }
            try {
                $result = $this->calculate($selection['bom'], $candidate, $args);
                // 成本分析权限允许核算批次总额，逐工序的计件金额和单价仍按生产金额权限投影。
                if (!app(ProductionFinancialProjectionService::class)->canViewPiecePrices($actor)) {
                    foreach ($result['operations'] as &$op) {
                        if ($op['pricing_mode'] === 'fixed_piece_rate') $op['fixed_unit_price'] = $op['amount'] = null;
                    }
                    unset($op);
                }
                return $candidate + $result;
            } catch (WorkOrderDomainException|ValidationException $e) {
                // 显式子版本失效、循环、虚拟件或下料尺寸错误均阻断整套估算，不能只计成功展开的路径。
                return $candidate + ['status' => 'unavailable', 'is_complete' => false, 'notes' => [$e->getMessage()]];
            }
        });
    }

    private function candidates(array $args): Builder
    {
        $defaults = $this->engine->eligibleQuery()->where('is_default', true)
            ->select(['id', 'bom_no', 'bom_name', 'version', 'product_id', 'sku_id', 'output_item_id']);
        $byBom = isset($args['bom_id']) && !isset($args['sku_id']);
        $query = DB::query()->fromSub($defaults, 'b')
            ->join('erp_items as i', 'i.id', '=', 'b.output_item_id')->where('i.status', 'enabled')
            ->leftJoin('erp_sku_item_relations as r', function ($join) use ($byBom) {
                $join->on('r.item_id', '=', 'i.id')->where('r.status', 'active')->where('r.is_primary', true);
                // 仅指定 BOM 时，纯物料 BOM 不应因为多个 SKU 共用产出而被重复展开。
                if ($byBom) $join->on('r.sku_id', '=', 'b.sku_id');
            })
            ->leftJoin('erp_skus as s', 's.id', '=', 'r.sku_id')->leftJoin('erp_products as p', 'p.id', '=', 's.product_id')
            ->where(fn ($q) => $q->where(fn ($bound) => $bound->whereColumn('b.sku_id', 's.id')->whereColumn('b.product_id', 'p.id'))
                ->orWhere(fn ($generic) => $generic->whereNull('b.sku_id')->whereNull('b.product_id')))
            ->where(function ($q) use ($byBom) {
                $q->where(fn ($active) => $active->where('s.status', 'enabled')->where('p.status', 'enabled'));
                if ($byBom) $q->orWhereNull('b.sku_id');
            });
        if (isset($args['bom_id'])) $query->where('b.id', $args['bom_id']);
        if (isset($args['sku_id'])) $query->where('s.id', $args['sku_id']);
        elseif (!$byBom) {
            $like = '%'.addcslashes(trim($args['keyword']), '\\%_').'%';
            $query->where(function ($q) use ($like) {
                foreach (['p.product_name', 'p.model', 's.sku_code', 's.sku_name', 's.spec_text', 'b.bom_name', 'b.bom_no'] as $field) {
                    $q->orWhere($field, 'like', $like);
                }
            });
        }
        return $query->select(['b.id as bom_id', 'b.bom_no', 'b.bom_name', 'b.version', 'b.output_item_id',
            'p.id as product_id', 'p.product_name', 's.id as sku_id', 's.sku_name', 's.sku_code', 's.spec_text']);
    }

    private function calculate(Bom $bom, array $candidate, array $args): array
    {
        $quantity = (int) ($args['quantity'] ?? 1);
        $quote = isset($args['quoted_unit_price']) ? Money::normalize((string) $args['quoted_unit_price']) : null;
        $expanded = $this->engine->expand($bom, $quantity);
        $materials = $this->materials($expanded['aggregate_lines'], $quantity);
        [$operations, $unconfigured] = $this->operations($bom, $candidate);
        $notes = [
            '按本批数量展开 BOM，含标准损耗和每批固定用量。单台成本为本批成本均摊。',
            '库存按在库数量加权，剔除不良和待处理数量，均价为零或负数的库存不参与分子和分母。采购取最新已过账入库或已审核订单的基本单位单价，同日优先入库。',
            '拟报价为人民币含税商品单价，不含另收运费和包装费。比例提成按折后商品金额重算，固定计件按整机或半成品件数乘单价，不随折扣变化。',
        ];
        $missingLabor = $unconfigured || collect($operations)->contains(fn ($row) => $this->missingLaborPrice($row));
        $needsQuote = $quote === null && collect($operations)->contains(fn ($row) =>
            $row['pricing_mode'] === 'sales_ratio' && bccomp($row['rate'] ?? '0', '0', 6) > 0);
        if ($missingLabor) $notes[] = '缺少工序、有效计件单价或提成比例的部分暂按 0 计，成本及各档毛利均为暂估。未用标准工时推算工资。';
        if ($needsQuote) $notes[] = '尚无拟报价，比例提成待测算，当前只列已知成本。';
        if ($materials['missing_price_items']) $notes[] = '存在缺价物料，已知小计不含缺价项，无法给出完整成本。';
        $complete = !$materials['missing_price_items'] && !$missingLabor && !$needsQuote;
        if ($materials['missing_price_items'] && $quote !== null) $notes[] = '毛利上限只扣已知成本，不能作为完整预计毛利。';

        $scenario = fn (string $factor) => $this->scenario(
            $quote, $quantity, $factor, $materials['known_material_cost'], $operations,
            (bool) $materials['missing_price_items'] || $needsQuote,
        );
        $base = $scenario('1.00');
        $discounts = [];
        if ($quote !== null) {
            foreach (['0.95', '0.90', '0.85'] as $factor) {
                $row = $scenario($factor);
                unset($row['operations']);
                $discounts[] = $row;
            }
        }
        // 直接核算保留全部底层物料。工具分页只切展示明细，缺价、预警和总额始终覆盖全部物料。
        $total = count($materials['materials']);
        $page = (int) ($args['page'] ?? 1);
        $limit = (int) ($args['limit'] ?? (isset($args['page']) ? 10 : $total));
        $materials['materials'] = array_slice($materials['materials'], ($page - 1) * $limit, $limit);
        return [
            'status' => 'matched', 'quantity' => $quantity, 'quoted_unit_price' => $quote, 'is_complete' => $complete,
            'positions_without_operations' => $unconfigured,
            'total' => $total, 'page' => $page, 'limit' => $limit, 'has_more' => $page * $limit < $total,
            'discount_sensitivity' => $discounts, 'notes' => $notes,
        ] + $base + $materials;
    }

    private function materials(array $leaves, int $quantity): array
    {
        // 展开引擎已按下料尺寸和工单口径算出四位需求量。报价按物料再合并，避免多尺寸重复计价、重复预警。
        $lines = [];
        foreach ($leaves as $leaf) {
            $id = (int) $leaf['component_item_id'];
            $lines[$id] ??= [
                'item_id' => $id, 'item_code' => $leaf['component_item_code'], 'item_name' => $leaf['component_item_name'],
                'unit_name' => $leaf['unit_name'], 'required_qty' => '0.0000',
            ];
            $lines[$id]['required_qty'] = bcadd($lines[$id]['required_qty'], number_format($leaf['demand_qty'], 4, '.', ''), 4);
        }
        if (!$lines) throw new WorkOrderDomainException('bom_empty', 'BOM 没有有效的底层用料。');
        ksort($lines);
        $stock = $this->inventoryPrices(array_keys($lines));
        $purchase = $this->purchasePrices(array_keys($lines));
        $sum = '0.0000';
        $alerts = $missing = [];
        foreach ($lines as $id => &$line) {
            $average = $stock[$id] ?? null;
            $latest = $purchase[$id]['price'] ?? null;
            $price = $average ?? $latest;
            $cost = $price === null ? null : Money::normalize(bcmul($line['required_qty'], $price, 12));
            if ($cost === null) $missing[] = $line;
            else $sum = Money::add($sum, $cost);
            $line += [
                'standard_qty_per_unit' => Money::normalize(bcdiv($line['required_qty'], (string) $quantity, 9), 8),
                'inventory_avg' => $average, 'latest_purchase' => $latest,
                'purchase_source' => $purchase[$id]['source'] ?? null, 'purchase_date' => $purchase[$id]['date'] ?? null,
                'unit_price' => $price, 'price_source' => $average !== null ? 'inventory_avg' : ($latest !== null ? 'latest_purchase' : 'missing'),
                'line_cost' => $cost,
            ];
            if ($latest === null || $average === null) continue;
            $delta = bcsub($latest, $average, 8);
            // 在原精度上比较，恰好 10% 不报警，不能先把百分比舍入到两位再判断。
            if (bccomp(ltrim($delta, '-'), bcmul($average, '0.1', 9), 9) > 0) {
                $alerts[] = [
                    'item_id' => $id, 'item_code' => $line['item_code'], 'item_name' => $line['item_name'],
                    'inventory_avg' => $average, 'latest_purchase' => $latest,
                    'change_percent' => $this->percent($delta, $average),
                    'direction' => bccomp($delta, '0', 8) > 0 ? 'up' : 'down',
                ];
            }
        }
        unset($line);
        return [
            'materials' => array_values($lines), 'known_material_cost' => $sum,
            'material_cost' => $missing ? null : $sum, 'price_alerts' => $alerts, 'missing_price_items' => $missing,
        ];
    }

    private function inventoryPrices(array $ids): array
    {
        $weight = '(v.quantity_on_hand - v.quantity_defective - v.quantity_pending)';
        $rows = DB::table('erp_inventory_balances as v')->whereIn('v.item_id', $ids)
            ->join('erp_items as i', 'i.id', '=', 'v.item_id')
            ->leftJoin('erp_units as u', 'u.id', '=', 'i.unit_id')
            ->whereRaw('COALESCE(v.unit_id, i.unit_id) IN (i.unit_id, IF(u.is_legacy, u.standard_unit_id, NULL))')
            ->where('v.average_unit_cost', '>', 0)->whereRaw("$weight > 0")
            ->groupBy('v.item_id')->selectRaw("v.item_id, SUM($weight) AS qty, SUM($weight * v.average_unit_cost) AS value_sum")->get();
        $prices = [];
        foreach ($rows as $row) {
            $prices[$row->item_id] = Money::normalize(bcdiv((string) $row->value_sum, (string) $row->qty, 9), 8);
        }
        return $prices;
    }

    private function purchasePrices(array $ids): array
    {
        $receipts = DB::table('erp_purchase_receipt_items as l')->join('erp_purchase_receipts as r', 'r.id', '=', 'l.receipt_id')
            ->leftJoin('erp_purchase_orders as o', 'o.id', '=', 'r.order_id')
            ->whereIn('l.item_id', $ids)->where('r.confirm_status', 'confirmed')->where('r.receipt_status', 'confirmed')
            ->where('r.settlement_mode', 'normal')->where('r.stock_post_status', 'posted')
            ->where('l.inventory_posting_status', 'posted')->where('l.final_stockable_base_qty', '>', 0)
            ->where('l.unit_price', '>', 0)->where('l.conversion_factor_snapshot', '>', 0)
            ->selectRaw("l.id, l.item_id, l.base_unit_id, COALESCE(r.receipt_date, DATE(r.created_at)) AS price_date,
                1 AS is_receipt, l.unit_price AS price, l.conversion_factor_snapshot AS factor,
                COALESCE(l.currency_snapshot, r.currency_snapshot, o.currency, 'CNY') AS currency, o.base_currency, o.business_exchange_rate");
        $orders = DB::table('erp_purchase_order_items as l')->join('erp_purchase_orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.item_id', $ids)->where('o.audit_status', 'approved')
            ->whereIn('o.purchase_status', ['processing', 'partially_received', 'received'])
            ->whereIn('l.line_status', ['open', 'partial', 'received'])
            ->selectRaw("l.id, l.item_id, l.base_unit_id, COALESCE(o.order_date, DATE(o.created_at)) AS price_date,
                0 AS is_receipt, CASE WHEN l.base_unit_price > 0 THEN l.base_unit_price
                    WHEN l.purchase_unit_price > 0 THEN l.purchase_unit_price ELSE l.unit_price END AS price,
                IF(l.base_unit_price > 0, 1, l.conversion_factor_snapshot) AS factor,
                COALESCE(l.currency_snapshot, o.currency) AS currency, o.base_currency, o.business_exchange_rate");

        // 两种来源按业务日期共同排序。采购包装价必须还原到基本单位，外币无本位币汇率的行不能与人民币均价比较。
        $ranked = DB::query()->fromSub($receipts->unionAll($orders), 'p')
            ->join('erp_items as i', 'i.id', '=', 'p.item_id')->leftJoin('erp_units as u', 'u.id', '=', 'i.unit_id')
            ->whereRaw('COALESCE(p.base_unit_id, i.unit_id) IN (i.unit_id, IF(u.is_legacy, u.standard_unit_id, NULL))')
            ->where('p.price_date', '<=', now()->toDateString())->where('p.price', '>', 0)->where('p.factor', '>', 0)
            ->where(fn ($q) => $q->where('p.currency', 'CNY')->orWhere(fn ($fx) =>
                $fx->where('p.base_currency', 'CNY')->where('p.business_exchange_rate', '>', 0)))
            ->selectRaw('p.*, ROW_NUMBER() OVER (PARTITION BY p.item_id ORDER BY p.price_date DESC, p.is_receipt DESC, p.id DESC) AS price_rank');
        $prices = [];
        foreach (DB::query()->fromSub($ranked, 'ranked')->where('price_rank', 1)->get() as $row) {
            $price = $this->units->calculateBaseUnitPrice((string) $row->price, (string) $row->factor);
            if (strtoupper($row->currency) !== 'CNY') {
                $price = Money::normalize(bcmul($price, (string) $row->business_exchange_rate, 18), 8);
            }
            if (bccomp($price, '0', 8) > 0) {
                $prices[$row->item_id] = ['price' => $price, 'source' => $row->is_receipt ? 'purchase_receipt' : 'purchase_order',
                    'date' => $row->price_date];
            }
        }
        return $prices;
    }

    private function operations(Bom $bom, array $candidate): array
    {
        // 按工单选路规则优先 BOM 有效路线，再找唯一生效的默认路线。只读测算不加主档写锁。
        $itemId = (int) $bom->output_item_id;
        $productId = $candidate['product_id'];
        $routing = $bom->routing_id ? ProductionRouting::query()->where('status', 'active')->applicableToItem($itemId)
            ->with('operations.operation')->find($bom->routing_id) : null;
        if (!$routing) {
            $matches = $this->masterData->defaultRoutingMatches($itemId, $productId, $candidate['sku_id'], lock: false);
            if ($matches->count() === 1) $routing = $matches->first();
        }
        $rows = [];
        if ($routing) {
            $standards = $this->standards->resolveForPlan((int) $bom->id, (int) $routing->id, $itemId, $productId);
            foreach ($routing->operations as $op) {
                $standard = $standards[$op->id];
                $rows[] = ['operation_id' => $op->operation_id, 'operation_name' => $op->operation?->operation_name,
                    'routing_operation_id' => $op->id, 'execution_context' => $op->execution_context,
                    'pricing_mode' => $standard['pricing_mode'], 'fixed_unit_price' => $standard['fixed_unit_price'],
                    'rate' => $standard['performance_rate'], 'source' => $standard['performance_source']];
            }
        }
        $unconfigured = $rows ? [] : [['item_id' => $itemId, 'item_name' => $bom->outputItem?->item_name, 'position_path' => '']];
        // freezePlan 只冻结计价规则，未保留位置用量。直接读同源位置树，避免按物料合并不同位置或重复乘父级用量。
        $this->appendPositionOperations($this->positions->tree($bom, true)['positions'], $rows, $unconfigured);
        return [$rows, $unconfigured];
    }

    private function appendPositionOperations(array $positions, array &$rows, array &$unconfigured): void
    {
        foreach ($positions as $position) {
            $path = $position['position_path'];
            if (!$position['nodes']) {
                $unconfigured[] = ['item_id' => $position['item_id'], 'item_name' => $position['item_name'], 'position_path' => $path];
            }
            foreach ($position['nodes'] as $node) {
                $rows[] = $node['resolved'] + [
                    'operation_id' => $node['operation_id'], 'operation_name' => $node['operation_name'], 'occurrence' => $node['occurrence'],
                    'position_path' => $path, 'item_name' => $position['item_name'], 'execution_context' => 'production',
                    'qty_per_root' => number_format($position['qty_per_root'], 6, '.', ''),
                ];
            }
            $this->appendPositionOperations($position['children'], $rows, $unconfigured);
        }
    }

    private function missingLaborPrice(array $op): bool
    {
        return $op['pricing_mode'] === 'fixed_piece_rate'
            ? $op['fixed_unit_price'] === null || bccomp((string) $op['fixed_unit_price'], '0', 4) <= 0
            : $op['rate'] === null;
    }

    private function scenario(?string $quote, int $quantity, string $factor, string $material, array $operations, bool $unpriced): array
    {
        $price = $quote === null ? null : bcmul($quote, $factor, 6);
        $revenue = $price === null ? null : Money::normalize(bcmul($price, (string) $quantity, 6));
        $labor = '0.0000';
        foreach ($operations as &$op) {
            if ($this->missingLaborPrice($op)) {
                $op['amount'] = null;
            } elseif ($op['pricing_mode'] === 'fixed_piece_rate') {
                // 位置比例已针对整机销售额，只有固定计件才乘该位置每台整机的需求件数。
                $op['piece_qty'] = bcmul($op['qty_per_root'] ?? '1', (string) $quantity, 6);
                $op['amount'] = Money::settle(bcmul((string) $op['fixed_unit_price'], $op['piece_qty'], 12));
            } else {
                $rate = $op['rate'];
                $op['amount'] = $revenue === null && bccomp($rate, '0', 6) > 0
                    ? null : Money::settle(bcmul($revenue ?? '0', $rate, 12));
            }
            if ($op['amount'] !== null) $labor = Money::add($labor, $op['amount']);
        }
        unset($op);
        $known = Money::add($material, $labor);
        $knownUnit = Money::normalize(bcdiv($known, (string) $quantity, 5));
        $profit = $revenue === null ? null : Money::sub($revenue, $known);
        $margin = $profit === null ? null : $this->percent($profit, $revenue);
        return [
            'discount' => $factor, 'unit_price' => $price, 'revenue' => $revenue,
            'operations' => $operations, 'standard_labor_cost' => $labor, 'known_cost_subtotal' => $known,
            'known_unit_cost_subtotal' => $knownUnit, 'estimated_total_cost' => $unpriced ? null : $known,
            'estimated_unit_cost' => $unpriced ? null : $knownUnit,
            'gross_profit' => $unpriced ? null : $profit, 'gross_margin_percent' => $unpriced ? null : $margin,
            'gross_profit_upper_bound' => $unpriced ? $profit : null, 'gross_margin_upper_bound_percent' => $unpriced ? $margin : null,
        ];
    }

    private function percent(string $part, string $base): ?string
    {
        return bccomp($base, '0', 8) === 0 ? null : Money::normalize(bcdiv(bcmul($part, '100', 8), $base, 5));
    }
}
