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

    /** 子单配料或再开下级工单后会切到专属临时 BOM，仍应抵扣原版本的需求。无原版本时归入无 BOM 组。 */
    public static function childSourceBomId(MfgWorkOrder $wo): ?int
    {
        $snapshot = $wo->bom_snapshot;
        $id = ($snapshot['bom_type'] ?? null) === 'temporary' ? ($snapshot['source_standard_bom_id'] ?? null) : $wo->bom_id;
        return $id ? (int) $id : null;
    }

    /** 开单时只锁目标物料的子单，按物料及子版本一起汇总，避免两次读取间的入库变化。 */
    public static function openChildQuantities(int $parentId, ?int $lockItemId = null): array
    {
        $links = MfgWorkOrderLink::query()->where('parent_work_order_id', $parentId)
            ->when($lockItemId, fn ($q) => $q->where('component_item_id', $lockItemId)->lockForUpdate())->get();
        if ($links->isEmpty()) return ['by_item' => [], 'by_bom' => []];
        $children = MfgWorkOrder::query()->whereIn('id', $links->pluck('child_work_order_id'))->whereIn('status', ['planned', 'released', 'in_progress', 'paused'])
            ->where('source_type', 'work_order')->whereNull('rework_of_work_order_id')
            ->when($lockItemId, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'bom_id', 'bom_snapshot', 'planned_qty', 'stored_qty'])->keyBy('id');
        $scrapped = MfgWorkOrderUnit::query()->whereIn('work_order_id', $children->keys()->all() ?: [0])->where('status', 'scrapped')
            ->selectRaw('work_order_id, COUNT(*) AS n')->groupBy('work_order_id')->pluck('n', 'work_order_id');
        $byItem = []; $byBom = [];
        foreach ($links as $link) {
            $child = $children->get($link->child_work_order_id);
            if (! $child) continue;
            $left = (float) $child->planned_qty - (float) $child->stored_qty - (float) ($scrapped[$child->id] ?? 0);
            $itemId = (int) $link->component_item_id;
            $key = $itemId.'|'.((int) self::childSourceBomId($child));
            $byItem[$itemId] = round(($byItem[$itemId] ?? 0) + max(0, $left), 4);
            $byBom[$key] = round(($byBom[$key] ?? 0) + max(0, $left), 4);
        }
        return ['by_item' => $byItem, 'by_bom' => $byBom];
    }

    /** 整批有效台号可直接汇总逐台增补；退料、开料等局部数量仍按原有比例计算。 */
    public function neededForProduction(MfgWorkOrderMaterial $m, MfgWorkOrder $wo, float $units, ?array $activeUnitIds = null): float
    {
        if ($units < (float) $wo->planned_qty && ! empty($wo->bom_snapshot['delivery_extra_qty'][$m->id])) {
            $ids = $activeUnitIds ?? CancellationProductionService::productionUnitIds((int) $wo->id);
            if (abs(count($ids) - $units) < self::EPS) {
                return app(MaterialIssueService::class)->neededForUnits($m, $wo, $ids);
            }
        }
        return $this->neededFor($m, $wo, $units);
    }

    public function neededFor(MfgWorkOrderMaterial $m, MfgWorkOrder $wo, float $units): float
    {
        $planned = (float) $wo->planned_qty;
        if ($planned <= 0 || $units >= $planned - self::EPS) return (float) $m->required_qty;
        return round((float) $m->required_qty * $units / $planned, 4);
    }
}
