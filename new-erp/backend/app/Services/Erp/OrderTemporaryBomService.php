<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\{Bom, BomItem, BomItemOperation, BomLog, Item, MfgWorkOrder, MfgWorkOrderMaterial, MfgWorkOrderOperation};
use App\Services\Erp\Manufacturing\CancellationProductionService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 工单持有独立清单。调用方和配料、下达、开子工单共用事务，并先锁工单；标准版只提供来源身份。
 * 用料行按工单物料 ID 回绑，不能按物料 ID 去重，避免合并同料的不同尺寸、位置或工序。
 */
final class OrderTemporaryBomService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly UnitConversionDomainService $units,
        private readonly CuttingQuantityCalculator $cutting,
    ) {}

    public function preview(MfgWorkOrder $wo): array
    {
        $bom = $wo->bom_id ? Bom::find($wo->bom_id) : null;
        return $this->summary($this->owned($wo, $bom) ? $bom : null);
    }

    public function createFromWorkOrderAdjustment(MfgWorkOrder $wo, array $snapshot, object $actor): array
    {
        if (! SalesProductionBomService::hasConfirmedAdjustments($snapshot)) {
            throw new WorkOrderDomainException('bom_adjustment_missing', '缺少生产确认的物料调整记录。');
        }
        return $this->sync($wo, $snapshot, $actor);
    }

    /** @param array $pickedItems 每项包含 item_id、material_id、qty、is_new 和本次增补前的 previous_unit_qty。 */
    public function syncFromMaterialDelivery(MfgWorkOrder $wo, MfgWorkOrderOperation $op, array $pickedItems, int $unitCount, object $actor): array
    {
        if (! $pickedItems || (int) $op->work_order_id !== (int) $wo->id || $op->execution_context !== 'production') {
            throw new WorkOrderDomainException('operation_invalid', '请确认本工单的配料工序与物料。');
        }
        $count = max(1, $unitCount);
        foreach ($pickedItems as $key => $pick) {
            $increment = round((float) $pick['qty'] / $count, 4);
            if ($increment <= 0) throw new WorkOrderDomainException('material_invalid', '配料单台用量低于四位小数精度。');
            $pickedItems[$key]['increment'] = $increment;
        }
        return $this->sync($wo, (array) $wo->bom_snapshot, $actor, $op, $pickedItems, $count);
    }

    /** 调用方在主工单锁内先保存用料，本次只同步超出缺口的部分，不能把原有缺口再计一次。 */
    public function syncFromSemiWorkOrder(
        MfgWorkOrder $wo, MfgWorkOrderOperation $op, MfgWorkOrderMaterial $material,
        float $addedTotalQty, float $executionQty, object $actor, bool $isNewMaterial, string $childWorkOrderNo,
    ): array {
        if ((int) $op->work_order_id !== (int) $wo->id || $op->execution_context !== 'production' || ! $op->operation_id) {
            throw new WorkOrderDomainException('operation_invalid', '请选择主工单中有工序档案的车间工序。');
        }
        if ((int) $material->work_order_id !== (int) $wo->id || (int) $material->work_order_operation_id !== (int) $op->id
            || ! $material->exists || $addedTotalQty <= 0 || ($isNewMaterial && $material->bom_item_id)) {
            throw new WorkOrderDomainException('material_invalid', '请核对主工单半成品用料行及增补数量。');
        }
        $increment = round($addedTotalQty / max(1, $executionQty), 4);
        $pick = [
            'material_id' => (int) $material->id, 'item_id' => (int) $material->component_item_id,
            'qty' => $addedTotalQty, 'increment' => $increment, 'is_new' => $isNewMaterial,
            // 首次从标准版分出时，先恢复原单台量并按工序比例拆行，再给目标行加本次增量。
            'previous_unit_qty' => $isNewMaterial ? 0 : max(0, round((float) $material->unit_qty - $increment, 6)),
        ];
        $qty = rtrim(rtrim(number_format($addedTotalQty, 4, '.', ''), '0'), '.');
        $reason = "开半成品子工单 {$childWorkOrderNo}，增补 {$qty}{$material->unit_name} {$material->component_item_name}";
        $snapshot = (array) $wo->bom_snapshot;
        if ($executionQty > 0 && $executionQty < (float) $wo->planned_qty && $wo->units()->exists()) {
            // 部分台号已取消、报废或待处置时，新增需求只属于仍可生产的台号。
            // 沿用配料按台分摊的快照，尾差按台号顺序分完，避免领料时再按原计划台数折减。
            $ids = $wo->units()->whereIn('id', CancellationProductionService::productionUnitIds((int) $wo->id))
                ->lockForUpdate()->pluck('id')->all();
            $count = count($ids);
            if ((float) $count !== $executionQty) {
                throw new WorkOrderDomainException('unit_scope_changed', '可生产的设备编号已变化，请刷新后重新开单。', 409);
            }
            $extra = $snapshot['delivery_extra_qty'][$material->id] ?? [];
            $total = (int) round($addedTotalQty * 10000);
            $share = intdiv($total, $count);
            $remainder = $total % $count;
            foreach ($ids as $index => $id) {
                $part = $share + (int) ($index < $remainder);
                if ($part > 0) $extra[$id] = round(($extra[$id] ?? 0) + $part / 10000, 4);
            }
            $snapshot['delivery_extra_qty'][$material->id] = $extra;
        }
        $summary = $this->sync($wo, $snapshot, $actor, $op, [$pick], semiReason: $reason);
        // 回绑在锁内重读的用料实例上完成，不能让后续逻辑继续使用原标准版明细 ID。
        $wo->unsetRelation('materials');
        $material->refresh();
        return $summary;
    }

    private function owned(MfgWorkOrder $wo, ?Bom $bom): bool
    {
        if ($bom?->bom_type !== 'temporary' || (int) $bom->output_item_id !== (int) $wo->item_id) return false;
        // 报废补单、返工等可能继承原工单快照；继承者首次配料要分出自己的版本。
        $ownerId = data_get($wo->bom_snapshot, 'temporary_bom.work_order_id');
        return $ownerId ? (int) $ownerId === (int) $wo->id
            : ! MfgWorkOrder::where('bom_id', $bom->id)->whereKeyNot($wo->id)->exists();
    }

    private function sync(MfgWorkOrder $wo, array $snapshot, object $actor, ?MfgWorkOrderOperation $op = null,
        array $picked = [], int $count = 1, ?string $semiReason = null): array
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('临时 BOM 必须在生产确认、配料或开子工单事务内同步。');
        $operator = (int) ($actor->legacy_id ?? $actor->id ?? 0) ?: null;
        $orderNo = $wo->sales_order_no ?: $wo->work_order_no;
        $context = $wo->sales_order_no ? "订单 {$orderNo}，工单 {$wo->work_order_no}" : "工单 {$wo->work_order_no}";
        $reason = $semiReason ?? ($op ? "{$op->operation_name}按订单选料" : '生产确认调整用料，'.data_get($snapshot, 'sales_confirmation.adjustment_reason'));
        $source = $wo->bom_id ? Bom::withTrashed()->lockForUpdate()->find($wo->bom_id) : null;
        $create = ! $source || $source->trashed() || ! $this->owned($wo, $source);
        if ($create) {
            $bom = Bom::create([
                'bom_no' => $this->numbers->next('bom', 'TBOM'),
                'bom_name' => mb_substr("临时BOM·{$orderNo}·".($wo->product_name ?: $wo->item_name), 0, 160),
                'bom_type' => 'temporary', 'status' => 'active', 'audit_status' => 'approved', 'is_default' => false,
                'version' => 'V1.0', 'output_item_id' => $wo->item_id, 'routing_id' => $wo->routing_id ?: $source?->routing_id,
                'product_id' => $wo->product_id, 'sku_id' => $wo->sku_id,
                'source_product_id' => $source?->product_id ?: $wo->product_id, 'source_sku_id' => $source?->sku_id ?: $wo->sku_id,
                'source_standard_bom_id' => $source?->bom_type === 'temporary' ? $source->source_standard_bom_id : $source?->id,
                'custom_description' => "{$context}，{$reason}", 'created_by' => $operator, 'updated_by' => $operator,
            ]);
        } else {
            $bom = $source;
            if (! $op) return $this->summary($bom, true);
            $bom->update(['updated_by' => $operator, 'status' => 'active', 'audit_status' => 'approved', 'is_default' => false]);
        }

        [$lines, $uidMap, $details] = $this->syncLines($wo, $bom, $snapshot['items'] ?? [], $create, $op, $picked);
        if ($create && $source) {
            app(BomOperationStandardService::class)->copy($source, $bom);
            app(BomPositionPerformanceService::class)->copy($source, $bom, $uidMap);
        }
        $summary = $this->summary($bom, $create);
        $snapshot = array_replace($snapshot, $bom->only(['id', 'bom_no', 'bom_name', 'bom_type', 'version', 'is_default', 'source_standard_bom_id']), [
            'temporary_bom' => $summary + ['work_order_id' => (int) $wo->id], 'items' => $lines,
        ]);
        unset($snapshot['standalone_custom']);
        if (isset($snapshot['sales_confirmation'])) {
            $snapshot['sales_confirmation']['temporary_bom_id'] = $bom->id;
            $snapshot['sales_confirmation']['temporary_bom_no'] = $bom->bom_no;
            $snapshot['sales_confirmation']['removed_items'] ??= [];
            $snapshot['sales_confirmation']['replacements'] ??= [];
        }
        $wo->update([
            'bom_id' => $bom->id, 'bom_no' => $bom->bom_no, 'bom_version' => $bom->version, 'bom_snapshot' => $snapshot,
            'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $operator,
        ]);
        if ($semiReason !== null) {
            $action = 'semi_work_order';
            $message = mb_substr("主工单 {$wo->work_order_no}，{$semiReason}", 0, 255);
        } else {
            $action = $op ? 'order_delivery' : 'sales_adjustment';
            $message = "{$context}，{$reason}".($op ? "，{$count} 台，".count($details).' 项，'.implode('、', $details) : '');
            if (mb_strlen($message) > 255) $message = mb_substr($message, 0, 244).($op ? '…详见工单配料记录' : '…详见生产确认记录');
        }
        BomLog::create(['bom_id' => $bom->id, 'action' => $action,
            'message' => $message, 'created_by' => $operator]);
        return $summary;
    }

    private function syncLines(MfgWorkOrder $wo, Bom $bom, array $positions, bool $create, ?MfgWorkOrderOperation $op, array $picked): array
    {
        $materials = $wo->materials()->lockForUpdate()->get()->keyBy('id');
        $operations = $wo->operations()->get()->keyBy('id');
        $items = Item::with('unit.standardUnit')->whereKey($materials->pluck('component_item_id')->unique()->all())->get()->keyBy('id');
        $changes = [];
        $details = [];
        foreach ($picked as $pick) {
            $m = $materials->get($pick['material_id']);
            if (! $m || (int) $m->work_order_operation_id !== (int) $op->id || (int) $m->component_item_id !== (int) $pick['item_id']
                || isset($changes[$m->id])) {
                throw new WorkOrderDomainException('material_invalid', '工单用料重复或与工序不符。');
            }
            $changes[$m->id] = $pick;
            $details[] = $m->component_item_name.'×'.$pick['qty'].$m->unit_name;
        }
        // 销售新增和选配规则行都还没有明细 ID。同料可以分多个位置，不能在空 ID 下按物料取首行。
        $old = collect($positions)->groupBy(fn ($row) => isset($row['id'])
            ? 'id:'.$row['id'] : 'path:'.($row['position_path'] ?? $row['position_uid'] ?? ''));
        $existing = $bom->items()->lockForUpdate()->get()->keyBy('id');
        $lineNo = (int) $existing->max('line_no');
        $used = array_fill_keys($existing->pluck('position_uid')->all(), true);
        $lines = [];
        $uidMap = [];
        foreach ($materials as $material) {
            $change = $changes[$material->id] ?? null;
            $item = $items->get($material->component_item_id);
            $operation = $operations->get($material->work_order_operation_id);
            $line = $material->bom_item_id ? $existing->get($material->bom_item_id) : null;
            $key = $material->bom_item_id ? 'id:'.$material->bom_item_id : 'path:'.$material->position_path;
            $base = ! empty($change['is_new']) ? [] : ($old->get($key, collect())->first(fn ($row) =>
                (int) $row['component_item_id'] === (int) $material->component_item_id
                && (! $material->position_path || ($row['position_path'] ?? $row['position_uid'] ?? null) === $material->position_path)
            ) ?? []);
            if (! $op && ! $material->bom_item_id && (! $material->position_path || ! $base)) {
                throw new WorkOrderDomainException('temporary_bom_changed', '无法核对本单新增物料的位置，请重新确认生产用料。', 409);
            }
            if (! $create && ! $line && empty($change['is_new'])) {
                throw new WorkOrderDomainException('temporary_bom_changed', '临时 BOM 明细已变化，请核对工单用料。', 409);
            }
            if (! $line) {
                $uid = $base['position_uid'] ?? null;
                if (! Str::isUuid($uid) || isset($used[$uid])) $uid = (string) Str::uuid();
                $used[$uid] = true;
                if (! empty($base['position_uid'])) $uidMap[$base['position_uid']] ??= $uid;
                $lineNo += 10;
                $line = $this->newLine($bom, $material, $item, $base, $uid, $lineNo, $change);
            }
            if ($change && $change['increment'] > 0) {
                $cut = $line->cutting_quantity_snapshot;
                $theoretical = bcadd((string) ($cut['theoretical_qty'] ?? $line->qty), number_format($change['increment'], 4, '.', ''), 8);
                $qty = $this->cutting->round($theoretical, 4);
                if (bccomp($qty, '9999999999.9999', 4) > 0) throw new WorkOrderDomainException('quantity_invalid', '单台累计用量超出 BOM 可记录范围。');
                if (in_array($material->cutting_mode, ['sheet', 'length'], true)) {
                    $cut ??= $this->cutting->calculate($item, $this->units->canonicalUnit($item->unit), ['qty' => $qty]);
                    // 追加的是实际配料折算用量，保留原裁切尺寸，但不再从旧尺寸反算覆盖增量。
                    $cut['quantity_source'] = 'manual';
                    $cut['theoretical_qty'] = $theoretical;
                    $cut['stored_qty'] = $qty;
                }
                $line->fill(['qty' => $qty, 'cutting_quantity_snapshot' => $cut]);
            }
            $isNew = ! $line->exists;
            if ($isNew || $change) {
                $line->save();
                $operationId = $operation?->operation_id ?: ($base['operation_id'] ?? null);
                if ($operationId) BomItemOperation::updateOrCreate(['bom_item_id' => $line->id], ['operation_id' => $operationId]);
            }
            $path = $material->position_path ?: ($base['position_path'] ?? $line->position_uid);
            if ($isNew) $material->update(['bom_item_id' => $line->id, 'position_path' => $path]);
            $row = array_replace($base, $line->toArray(), [
                'position_path' => $path, 'operation_id' => $operation?->operation_id ?: ($base['operation_id'] ?? null),
                'target_routing_operation_id' => $operation?->routing_operation_id ?: ($base['target_routing_operation_id'] ?? null),
            ]);
            if ($create && isset($base['id'])) $row['source_bom_item_id'] = $base['source_bom_item_id'] ?? $base['id'];
            $lines[] = Arr::except($row, ['created_at', 'updated_at', 'deleted_at']);
        }
        return [$lines, $uidMap, $details];
    }

    private function newLine(Bom $bom, MfgWorkOrderMaterial $m, ?Item $item, array $base, string $uid, int $lineNo, ?array $change): BomItem
    {
        $unit = $this->units->canonicalUnit($item?->unit);
        if (! $unit && empty($base['unit_id'])) throw new WorkOrderDomainException('unit_missing', $m->component_item_name.' 缺少库存基本单位。');
        // 路线可把同一位置分给多道工序。拆开保存后每行已绑定具体工序，不能二次应用原比例。
        $ratio = (float) ($m->qty_ratio ?? 1);
        $cut = $base['cutting_quantity_snapshot'] ?? null;
        $qty = ! empty($change['is_new']) ? 0 : (float) ($cut['theoretical_qty'] ?? $change['previous_unit_qty'] ?? $m->unit_qty) * $ratio;
        if ($cut && $ratio !== 1.0) {
            $cut['quantity_source'] = 'manual';
            $cut['theoretical_qty'] = number_format($qty, 8, '.', '');
            $cut['stored_qty'] = number_format($qty, 4, '.', '');
        }
        return $bom->items()->make(Arr::only($base, ['cut_length_mm', 'cut_width_mm', 'cut_thickness_mm', 'piece_qty',
            'allow_cut_rotation', 'replaceable', 'child_bom_id']) + [
            'line_no' => $lineNo, 'position_uid' => $uid, 'component_item_id' => $m->component_item_id,
            'component_item_code' => $m->component_item_code ?: $item?->item_code,
            'component_item_name' => $m->component_item_name ?: $item?->item_name,
            'qty' => round($qty, 4), 'unit_id' => $base['sales_unit_id'] ?? $base['unit_id'] ?? $unit->id, 'loss_rate' => $m->loss_rate,
            'fixed_qty' => round((float) $m->fixed_qty * $ratio, 4), 'cutting_quantity_snapshot' => $cut, 'remark' => $m->remark,
        ]);
    }

    private function summary(?Bom $bom, bool $created = false): array
    {
        return ['id' => $bom?->id, 'bom_no' => $bom?->bom_no, 'bom_name' => $bom?->bom_name,
            'action' => ! $bom || $created ? 'created' : 'updated'];
    }
}
