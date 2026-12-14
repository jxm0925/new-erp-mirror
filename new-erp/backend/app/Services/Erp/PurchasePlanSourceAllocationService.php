<?php

namespace App\Services\Erp;

use App\Models\Erp\{PurchasePlanItem, PurchaseRequest, PurchaseRequestItem};
use Illuminate\Support\Collection;

/** 调用方持有计划锁并处于同一事务内。需求转计划、编辑和删除统一按库存基本单位记账。 */
final class PurchasePlanSourceAllocationService
{
    public function lockRequests(iterable $before, array $items = []): Collection
    {
        // 删掉的行不会再出现在请求体中。先合并新旧来源，按固定顺序锁表头和全部明细，
        // 防止另一张计划同时归还同一需求时用旧快照覆盖其已转总量。
        $prior = collect($before);
        $ids = $prior->pluck('request_id')->merge(collect($items)->pluck('request_id'));
        $legacy = $prior->whereNull('request_id')->pluck('request_item_id')->filter();
        if ($legacy->isNotEmpty()) {
            $ids = $ids->merge(PurchaseRequestItem::whereIn('id', $legacy)->pluck('request_id'));
        }
        $ids = $ids->filter()->unique()->values();
        if ($ids->isEmpty()) return collect();

        return PurchaseRequest::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
            ->with(['items' => fn ($query) => $query->orderBy('id')->lockForUpdate()])
            ->get()->keyBy('id');
    }

    public function availableBase(PurchaseRequestItem $source, ?PurchasePlanItem $prior): float
    {
        // 缩量后再次加量最多占用本行原份额和未转部分，不能动用已转给其他计划的份额。
        $own = (int) $prior?->request_item_id === (int) $source->id ? $this->sourceQty($prior) : '0';
        $other = bcsub((string) $source->converted_qty, $own, 4);
        return (float) bcsub((string) $source->request_qty, bccomp($other, '0', 4) > 0 ? $other : '0', 4);
    }

    public function reconcile(iterable $requests, iterable $before, iterable $after): void
    {
        // 计划编辑会整体重建明细，不能按计划行 ID 或物料 ID 配对。供应商拆分和整包装
        // 多采量也不属于需求占用，只比较同一需求行被本计划占用的基本量差额。
        $delta = [];
        foreach ([$before, $after] as $index => $items) {
            foreach ($items as $item) {
                $id = (int) $item->request_item_id;
                if (!$id) continue;
                $qty = $this->sourceQty($item);
                $delta[$id] = $index === 0 ? bcsub($delta[$id] ?? '0', $qty, 4) : bcadd($delta[$id] ?? '0', $qty, 4);
            }
        }
        foreach ($requests as $request) {
            $planned = $total = '0';
            $changed = false;
            foreach ($request->items as $item) {
                $qty = (string) $item->request_qty;
                $converted = (string) $item->converted_qty;
                $change = $delta[$item->id] ?? '0';
                $direction = bccomp($change, '0', 4);
                if ($direction !== 0) {
                    abort_if($direction > 0 && !in_array($request->request_status, ['confirmed', 'partially_planned'], true),
                        422, '来源采购需求当前状态不允许追加转计划数量');
                    $converted = bcadd($converted, $change, 4);
                    abort_if(bccomp($converted, '0', 4) < 0 || bccomp($converted, $qty, 4) > 0,
                        422, '采购计划占用与来源需求数量不一致，请核对来源明细');
                    $remaining = bcsub($qty, $converted, 4);
                    $item->update([
                        'converted_qty' => $converted,
                        'remaining_qty' => $remaining,
                        'line_status' => bccomp($remaining, '0', 4) === 0 ? 'planned'
                            : (bccomp($converted, '0', 4) > 0 ? 'partially_planned' : 'open'),
                    ]);
                    $changed = true;
                }
                $planned = bcadd($planned, $converted, 4);
                $total = bcadd($total, $qty, 4);
            }
            if (!$changed) continue;
            // 释放数量不能撤销人工关闭或取消决定。
            $status = in_array($request->request_status, ['draft', 'closed', 'cancelled'], true)
                ? $request->request_status
                : (bccomp($planned, '0', 4) <= 0 ? 'confirmed' : (bccomp($planned, $total, 4) < 0 ? 'partially_planned' : 'planned'));
            $request->update(['planned_qty' => $planned, 'request_status' => $status, 'status' => $status]);
        }
    }

    private function sourceQty(PurchasePlanItem $item): string
    {
        // 旧计划可能只写了 plan_qty。新建模型的属性仍可能是浮点数，统一转成列精度再做差。
        return sprintf('%.4F', (float) $item->required_qty > 0 ? $item->required_qty : $item->plan_qty);
    }
}
