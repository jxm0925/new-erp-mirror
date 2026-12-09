<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderUnit;

/** 工单与领料共用的只读需求计算；数量精度和未入库子工单口径保持一致。 */
final class MfgMaterialRequirementService
{
    private const EPS = 0.00001;

    public static function openChildQty(int $parentId, bool $byBom = false): array
    {
        return self::openChildQuantities($parentId)[$byBom ? 'by_bom' : 'by_item'];
    }

    public static function openChildQuantities(int $parentId): array
    {
        $links = MfgWorkOrderLink::query()->where('parent_work_order_id', $parentId)->get();
        if ($links->isEmpty()) return ['by_item' => [], 'by_bom' => []];
        $children = MfgWorkOrder::query()->whereIn('id', $links->pluck('child_work_order_id'))->whereIn('status', ['planned', 'released', 'in_progress', 'paused'])
            ->where('source_type', 'work_order')
            ->whereNull('rework_of_work_order_id')->get(['id', 'bom_id', 'planned_qty', 'stored_qty'])->keyBy('id');
        $scrapped = MfgWorkOrderUnit::query()->whereIn('work_order_id', $children->keys()->all() ?: [0])->where('status', 'scrapped')
            ->selectRaw('work_order_id, COUNT(*) AS n')->groupBy('work_order_id')->pluck('n', 'work_order_id');
        $byItem = []; $byBom = [];
        foreach ($links as $link) {
            $child = $children->get($link->child_work_order_id);
            if (! $child) continue;
            $left = (float) $child->planned_qty - (float) $child->stored_qty - (float) ($scrapped[$child->id] ?? 0);
            $itemId = (int) $link->component_item_id;
            $key = $itemId.'|'.((int) $child->bom_id);
            $byItem[$itemId] = round(($byItem[$itemId] ?? 0) + max(0, $left), 4);
            $byBom[$key] = round(($byBom[$key] ?? 0) + max(0, $left), 4);
        }
        return ['by_item' => $byItem, 'by_bom' => $byBom];
    }

    public function neededFor(MfgWorkOrderMaterial $m, MfgWorkOrder $wo, float $units): float
    {
        $planned = (float) $wo->planned_qty;
        if ($planned <= 0 || $units >= $planned - self::EPS) return (float) $m->required_qty;
        return round((float) $m->required_qty * $units / $planned, 4);
    }
}
