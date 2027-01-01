<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\SalesOrderLine;
use App\Services\Erp\BomExplosionEngine;
use App\Services\Erp\BomOperationStandardService;
use App\Services\Erp\ProductionPerformanceRateResolver;
use App\Services\Erp\ShipmentOperationCapabilities;

/**
 * 节点身份 = (operation_id, 该工序在同一路线生产/发货节点中按顺序第几次出现)。
 * 根工单使用生产或单次发货的冻结价，子工单按销售事件的“位置路径 + 节点身份”查价。
 * 备货的固定计件价不依赖销售额，不能用子工单自身的销售比例兜底。
 */
final class PerformancePlanRateService
{
    /** 仅在本次报表计算内复用，避免同一行试水、打包、发货逐次查询主档。 */
    private array $legacyShipmentStandards = [];

    /** 现货没有产出工单。按本销售行选版，不能套用其他订单为同一物料建的临时 BOM。 */
    public function shipmentStandards(int $routingId, int $itemId, ?SalesOrderLine $line): array
    {
        $productId = $line?->product_id ?: null;
        $skuId = $line?->sku_id ?: null;
        $snapshot = $line?->bom_snapshot ?? [];
        $pinned = (int) ($snapshot['id'] ?? 0) ?: null;
        // 选配条件只调整车间工序。查发货比例无需重新展开用料或让今天的必选项阻断历史月账。
        $selection = app(BomExplosionEngine::class)->select($productId, $skuId, $itemId, $pinned, standardOnly: ! $pinned);
        $bom = $selection['bom'] ?? null;
        $standards = app(BomOperationStandardService::class);
        $overrides = [];
        if ($bom && (int) $bom->routing_id === $routingId && $pinned) {
            $overrides = $standards->mergeOverrides($snapshot['routing_plan']['operation_standards'] ?? [],
                $snapshot['custom_operation_standards'] ?? []);
        }
        return $standards->resolveForPlan($bom?->id, $routingId, $itemId, $productId, $overrides);
    }

    /** @return array<int, array{operation_id: int, occurrence: int}> wo_operation_id => 身份 */
    public function occurrenceMap(object $wo, string $context = 'production'): array
    {
        $ops = is_array($wo->operations ?? null) ? $wo->operations
            : \Illuminate\Support\Facades\DB::table('erp_mfg_work_order_operations')->where('work_order_id', $wo->id)
                ->where('execution_context', $context)->orderBy('sequence')->orderBy('id')->get(['id', 'operation_id', 'execution_context'])->all();
        $map = [];
        $seen = [];
        foreach ($ops as $op) {
            $op = (object) $op;
            if (($op->execution_context ?? 'production') !== $context) continue;
            $occ = ($seen[(int) $op->operation_id] ?? 0) + 1;
            $seen[(int) $op->operation_id] = $occ;
            $map[(int) $op->id] = ['operation_id' => (int) $op->operation_id, 'occurrence' => $occ];
        }
        return $map;
    }

    /** 查某个 identity（op_id 第 occ 次出现）在快照节点数组里的下标。 */
    public function snapshotIndex(array $snapshotOps, int $operationId, int $occurrence, string $context): ?int
    {
        $occ = 0;
        foreach ($snapshotOps as $i => $op) {
            if (($op['execution_context'] ?? 'production') !== $context) continue;
            if ((int) ($op['operation_id'] ?? 0) !== $operationId) continue;
            if (++$occ === $occurrence) return $i;
        }
        return null;
    }

    /** 兼容旧冻结计划仅有 rate 或 performance_rate 的节点。空单价绝不能被解释为比例或零价。 */
    public static function pricing(array $node = []): array
    {
        $mode = $node['pricing_mode'] ?? 'sales_ratio';
        $price = $mode === 'fixed_piece_rate' ? ($node['fixed_unit_price'] ?? null) : null;
        $rate = $mode === 'sales_ratio' ? ($node['rate'] ?? $node['performance_rate'] ?? null) : null;
        $valid = $mode === 'fixed_piece_rate' ? $price !== null && bccomp((string) $price, '0', 4) > 0 : $rate !== null;
        return ['pricing_mode' => $mode, 'rate' => $rate === null ? null : (string) $rate,
            'fixed_unit_price' => $price === null ? null : (string) $price,
            'source' => $valid ? ($node['performance_source'] ?? $node['source'] ?? 'frozen') : 'missing'];
    }

    public static function pickingPrice(object $task): array
    {
        return match ($task->performance_mode) {
            'piece_rate' => self::pricing(['pricing_mode' => 'fixed_piece_rate', 'fixed_unit_price' => $task->piece_rate_snapshot]),
            'rate' => self::pricing(['rate' => $task->performance_rate_snapshot]),
            default => self::pricing(['rate' => '0', 'source' => 'none']),
        };
    }

    /** 子工单节点按根工单计划的路径和出现次数匹配。 */
    public function positionRate(?array $rootPlan, string $positionPath, int $operationId, int $occurrence): array
    {
        $nodes = $rootPlan['positions'][$positionPath]['nodes'] ?? [];
        foreach ($nodes as $n) {
            if ((int) ($n['operation_id'] ?? 0) === $operationId && (int) ($n['occurrence'] ?? 0) === $occurrence) {
                return self::pricing($n);
            }
        }
        return self::pricing();
    }

    /** 单独销售根节点按该次发货冻结的身份取值，未匹配也不能回退生产时的比例。 */
    public function ownPlanRate(?array $plan, int $operationId, int $occurrence, string $context = 'production'): array
    {
        foreach ($plan['own_nodes'] ?? [] as $node) {
            if (($node['execution_context'] ?? 'production') === $context
                && (int) ($node['operation_id'] ?? 0) === $operationId && (int) ($node['occurrence'] ?? 0) === $occurrence) {
                return self::pricing($node);
            }
        }
        return self::pricing();
    }

    /** 单独销售传入空路径，领用传入整机位置。旧计划缺位置时不能误匹配为单独销售。 */
    public function productionPlanRate(object $wo, object $op, ?array $plan, ?string $path, ?int $occurrence): array
    {
        $price = match (true) {
            ! $occurrence || $path === null => self::pricing(),
            $path === '' => $this->ownPlanRate($plan, (int) $op->operation_id, $occurrence),
            default => $this->positionRate($plan, $path, (int) $op->operation_id, $occurrence),
        };
        // 位置或单售明确指定的价格、明确不计及已冻结的计件价优先。缺配置或仅继承通用比例时，
        // 保留备货时已确定的计件单价，不按整机销售额重算，也不回查今天的模板。
        $inheritedRatio = $price['pricing_mode'] === 'sales_ratio' && in_array($price['source'], ['category', 'default'], true)
            && bccomp($price['rate'], '0', 8) > 0;
        if ($wo->source_type === 'stock' && $op->pricing_mode === 'fixed_piece_rate' && ($price['source'] === 'missing' || $inheritedRatio)) {
            $frozen = self::pricing((array) $op);
            if ($frozen['source'] !== 'missing') return $frozen;
        }
        return $price;
    }

    /**
     * 包装作业节点的比例：先按发货行批次找产出工单，用其 routing_snapshot 发货域节点身份匹配；
     * 半成品单独销售用行上冻结的 alone_sale own_nodes；现货只为旧版未解析节点补算。
     */
    public function packingContentRate(object $content, object $packingOp, ?callable $woByBatch = null, ?bool $accessoryEnabled = null): array
    {
        $operationId = (int) ($packingOp->operation_id ?? 0);
        $packingSnapshot = is_array($content->routing_snapshot ?? null) ? $content->routing_snapshot
            : json_decode((string) ($content->routing_snapshot ?? ''), true);
        $caps = $packingOp->capabilities_snapshot ?? null;
        $caps = ShipmentOperationCapabilities::normalize(is_string($caps) ? json_decode($caps, true) : $caps,
            $packingOp->shipment_operation_type_snapshot ?? null, $packingOp->quality_mode_snapshot ?? null);
        $legacyDispatch = ShipmentOperationCapabilities::isDispatchStep($caps) && ($operationId <= 0
            || (empty($packingOp->routing_operation_id) && isset($packingOp->performance_rate_snapshot)
                && bccomp((string) $packingOp->performance_rate_snapshot, '0', 8) === 0));
        if (! empty($packingSnapshot['direct_accessory']) || ! empty($packingSnapshot['mixed_accessory']) || $legacyDispatch) {
            $accessoryEnabled ??= (bool) (app(ProductionShareResolver::class)->rule()['accessory_commission_enabled'] ?? false);
            if (! $accessoryEnabled) return self::pricing(['rate' => '0', 'source' => 'direct_accessory']);
            return $this->accessoryPrice($content, $packingOp, $packingSnapshot ?? []);
        }
        $occurrence = $this->packingOccurrence($packingOp, $packingSnapshot['operations'] ?? []);
        if ($operationId <= 0 || $occurrence === null) return self::pricing();
        $linePlan = isset($content->performance_plan) && $content->performance_plan
            ? (is_array($content->performance_plan) ? $content->performance_plan : json_decode((string) $content->performance_plan, true))
            : null;
        $aloneSale = ($linePlan['source'] ?? null) === 'alone_sale';
        if ($aloneSale) {
            $price = $this->ownPlanRate($linePlan, $operationId, $occurrence, 'shipment');
            if ($price['source'] !== 'missing') return $price;
        }
        $wo = null;
        if ($woByBatch && ! empty($content->batch_no)) $wo = $woByBatch((string) $content->batch_no, (int) ($content->item_id ?? 0));
        $snapshot = is_array($wo->routing_snapshot ?? null) ? $wo->routing_snapshot : (is_string($wo->routing_snapshot ?? null) ? json_decode($wo->routing_snapshot, true) : null);
        // 备货路线可能只有车间节点。单售时另选的发货工艺已按内容行冻结，不能套用合箱主件价格。
        $ops = $aloneSale ? [] : (($wo ? $snapshot : $packingSnapshot)['operations'] ?? []);
        $index = $this->snapshotIndex($ops, $operationId, $occurrence, 'shipment');
        if ($index === null && ($wo->source_type ?? null) === 'stock'
            && (int) ($packingSnapshot['output_item_id'] ?? 0) === (int) $wo->item_id) {
            $nodes = $packingSnapshot['operations'] ?? [];
            $i = $this->snapshotIndex($nodes, $operationId, $occurrence, 'shipment');
            if ($i !== null && isset($nodes[$i]['pricing_mode'])) return self::pricing($nodes[$i]);
        }
        $op = $index !== null ? $ops[$index] : null;
        if ($op && ! $wo && ($op['performance_rate'] ?? null) === null && ! isset($op['pricing_mode'])) {
            if (($op['performance_source'] ?? null) === 'zero' || ($op['performance_mode'] ?? null) === 'zero') {
                return self::pricing(['rate' => '0', 'source' => 'zero']);
            }
            // 只有旧现货快照未解析过比例。新快照明确的 missing、工单及显式覆盖都不能随主档变化。
            // 单一内容的作业可直接使用建包时已冻结的计件价，合箱绝不能套用主商品的单价。
            if (($packingOp->pricing_mode_snapshot ?? null) === 'fixed_piece_rate'
                && count((array) (is_string($packingOp->packing_content_ids ?? null)
                    ? json_decode($packingOp->packing_content_ids, true) : ($packingOp->packing_content_ids ?? []))) === 1) {
                return self::pricing(['pricing_mode' => 'fixed_piece_rate', 'fixed_unit_price' => $packingOp->fixed_unit_price_snapshot]);
            }
            if (! isset($op['performance_source']) && ($op['performance_mode'] ?? 'inherit') === 'inherit'
                && ! array_key_exists('standards_bom_id', $packingSnapshot)) {
                return $this->legacyShipmentRate($content, $packingSnapshot, $op);
            }
        }
        return self::pricing($op ?? []);
    }

    private function accessoryPrice(object $content, object $operation, array $route): array
    {
        $id = (int) $operation->operation_id;
        if (! $id) return self::pricing();
        // 合箱使用本配件在共享节点上的冻结值。没有路线节点 ID 的直发作业按工序和顺序匹配。
        foreach (['shared_pricing', 'shared_operations', 'operations'] as $group) {
            foreach ($route[$group] ?? [] as $node) {
                if ((int) ($node['operation_id'] ?? 0) !== $id || ($node['execution_context'] ?? 'shipment') !== 'shipment') continue;
                if ((int) ($node['routing_operation_id'] ?? 0) !== (int) ($operation->routing_operation_id ?? 0)) continue;
                if (empty($node['routing_operation_id']) && (int) ($node['sequence'] ?? 0) !== (int) ($operation->sequence ?? 0)) continue;
                if (isset($node['pricing_mode']) || ($group === 'operations' && empty($route['direct_accessory']) && isset($node['performance_source']))
                    || (isset($node['performance_source']) && $node['performance_source'] !== 'zero')
                    || ($node['performance_mode'] ?? null) === 'override') return self::pricing($node);
            }
        }
        // 旧配件路线的 0 是原系统占位。只在明确开启配件提成且无新快照时解析该配件自己的模板。
        $key = 'accessory:'.$content->sales_order_line_id.':'.$content->item_id;
        if (! isset($this->legacyShipmentStandards[$key])) {
            $line = SalesOrderLine::query()->where('item_id', $content->item_id)->find($content->sales_order_line_id);
            $this->legacyShipmentStandards[$key] = $line
                ? app(ProductionPerformanceRateResolver::class)->forItem($line->item_id, $line->product_id) : [];
        }
        return self::pricing($this->legacyShipmentStandards[$key][$id] ?? []);
    }

    private function legacyShipmentRate(object $content, array $route, array $op): array
    {
        $missing = self::pricing();
        $itemId = (int) ($content->item_id ?? 0);
        $lineId = (int) ($content->sales_order_line_id ?? 0);
        $routingId = (int) ($route['routing_id'] ?? 0);
        if (! $itemId || ! $lineId || ! $routingId || (int) ($route['output_item_id'] ?? $itemId) !== $itemId) return $missing;
        $sources = is_array($content->source_snapshot ?? null) ? $content->source_snapshot
            : json_decode((string) ($content->source_snapshot ?? ''), true);
        foreach ($sources ?? [] as $source) {
            if (! empty($source['work_order_id']) || ! empty($source['source_evidence']['work_order_id'])
                || in_array($source['source_origin'] ?? '', ['mfg_production', 'production', 'unresolved'], true)) return $missing;
        }
        $key = "$lineId:$itemId:$routingId";
        if (! isset($this->legacyShipmentStandards[$key])) {
            $line = SalesOrderLine::query()->where('item_id', $itemId)->find($lineId);
            $this->legacyShipmentStandards[$key] = $line ? $this->shipmentStandards($routingId, $itemId, $line) : [];
        }
        $row = $this->legacyShipmentStandards[$key][(int) $op['routing_operation_id']] ?? null;
        return $row ? self::pricing($row) : $missing;
    }

    /** 先还原包装作业原路线中的出现次数，才能跨路线版本匹配，不能把所有同名工序当成第一次。 */
    public function packingOccurrence(object $packingOp, array $snapshotOps): ?int
    {
        $occurrence = 0;
        foreach ($snapshotOps as $node) {
            if (($node['execution_context'] ?? 'production') !== 'shipment'
                || (int) ($node['operation_id'] ?? 0) !== (int) ($packingOp->operation_id ?? 0)) continue;
            $occurrence++;
            if ((int) ($node['routing_operation_id'] ?? 0) > 0 && (int) $node['routing_operation_id'] === (int) ($packingOp->routing_operation_id ?? 0)) return $occurrence;
        }
        return null;
    }
}
