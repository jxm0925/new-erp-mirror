<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentRework;
use Illuminate\Support\Facades\DB;

/** 包装共用只读规则；来源解析和列表读取不能反向解析包装写服务。 */
final class ShipmentPackingPolicy
{
    public const MISSING_SHIPMENT_ROUTE = '该产品尚未配置发货工艺路线，请先配置工艺路线后再安排打包或发运。';

    public const REPAIR_RETURN_PERMISSIONS = ['sales_order.shipment.post', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'];

    public function isDirectDispatchableAccessory(SalesShipmentLine $line, ?array $workOrderLineIds = null): bool
    {
        $item = $line->item;
        if (! $item || ! $item->is_stock_item || $item->item_type === 'service'
            || $item->item_type === 'semi_finished'
            || $item->is_production_item || $item->manufacturing_strategy === 'make') return false;
        $sources = collect($line->packing_source_snapshot ?? []);
        if ($sources->pluck('source_origin')->intersect(['mfg_production', 'legacy_production_stock', 'production'])->isNotEmpty()
            || $sources->contains(fn ($source) => ! empty($source['output_record_id']) || ! empty($source['work_order_id'])
                || ! empty($source['source_evidence']['work_order_id']))) return false;
        if ($item->item_type === 'finished_product') {
            // 当前主档外购枚举为 purchase；来源须明确排除生产，不能拿缺路线掩盖未知来源。
            if (! in_array($item->manufacturing_strategy, ['purchase', 'buy'], true) || $sources->isEmpty()
                || $sources->contains(fn ($source) => ! in_array($source['source_origin'] ?? '',
                    ['direct_purchase_shipment', 'direct_inventory_shipment', 'legacy_stock'], true))) return false;
            // 强制 SN 的额外放行只认完整采购来源；其他 SN 成品仍须明确配置发货工艺。
            if ($item->serialTrackingMode() === 'required'
                && ! $sources->every(fn ($source) => ($source['source_origin'] ?? '') === 'direct_purchase_shipment'
                    && app(ShipmentDirectSourcePolicy::class)->hasDirectEvidence($source))) return false;
            if ($line->sales_order_fulfillment_id && DB::table('erp_mfg_work_orders')
                ->where('sales_fulfillment_id', $line->sales_order_fulfillment_id)->exists()) return false;
            // 直发只保留 SN 事实，不生成虚构的质检结果。
        } elseif ($item->serialTrackingMode() === 'required') return false;
        return $workOrderLineIds !== null ? ! array_key_exists((int) $line->sales_order_line_id, $workOrderLineIds)
            : ! DB::table('erp_mfg_work_orders')->where('sales_order_line_id', $line->sales_order_line_id)->exists();
    }

    public static function forConfiguredWorker($query, int $employeeId)
    {
        return $query->where(fn ($eligible) => $eligible
            ->whereNotExists(fn ($workers) => $workers->selectRaw('1')->from('erp_production_operation_workers as configured_worker')
                ->whereColumn('configured_worker.operation_id', 'erp_shipment_packing_operations.operation_id'))
            ->orWhereExists(fn ($worker) => $worker->selectRaw('1')->from('erp_production_operation_workers as matching_worker')
                ->whereColumn('matching_worker.operation_id', 'erp_shipment_packing_operations.operation_id')
                ->where('matching_worker.employee_legacy_id', $employeeId)));
    }

    public function legacyPosted(SalesShipment $shipment): bool
    {
        return DB::table('erp_inventory_transactions')->where('source_type', 'sales_shipment')->where('source_id', $shipment->id)
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->exists();
    }

    public function shipmentNodes(?array $route): \Illuminate\Support\Collection
    {
        return collect($route['operations'] ?? [])->filter(fn ($node) => ($node['execution_context'] ?? 'production') === 'shipment')
            ->map(function ($node) {
                // 旧冻结路线缺少类型键时，读和建包使用完全相同的兼容值。显式 null 不回退。
                if (! array_key_exists('shipment_operation_type', $node)) {
                    $node['shipment_operation_type'] = ShipmentOperationCapabilities::snapshotAttributes($node)['shipment_operation_type_snapshot'];
                }
                return $node;
            })->sortBy('sequence');
    }

    public static function isPackagingNode(array|object $node): bool
    {
        return ShipmentOperationCapabilities::requiresPackaging($node) && ! ShipmentOperationCapabilities::isDispatchStep($node);
    }

    /** 方案之间互斥，同一方案的各道包装共同执行。其余节点不参与包装方案筛选。 */
    public static function matchesScheme(array $node, ?int $schemeId): bool
    {
        return ! self::isPackagingNode($node) || (int) ($node['packaging_scheme_id'] ?? 0) === (int) $schemeId;
    }

    public static function canReturnRepair(?ShipmentRework $repair): bool
    {
        return $repair && ! $repair->returned_at && ($repair->status === 'completed'
            || ($repair->unit_id === null && $repair->status === 'in_progress'));
    }

    public static function canReturnAs(?object $actor): bool
    {
        $auth = app(AuthContextService::class);
        return $actor && ($auth->isSuperAdmin($actor) || array_intersect(self::REPAIR_RETURN_PERMISSIONS, $auth->permissionCodes($actor)) !== []);
    }
}
