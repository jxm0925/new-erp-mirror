<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Facades\DB;

/** 逐台包装轮次与工序状态；复用调用方的事务，不反向调用包装或出库用例。 */
final class ShipmentPackingStateService
{
    public function __construct(private readonly ShipmentPackingPolicy $policy) {}

    public function resetSerialRound(SalesShipmentLine $line): void
    {
        if (in_array($line->line_status, ['cancelled', 'replaced'], true)) return;
        if ($this->policy->legacyPosted($line->shipment)) return;
        $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
        if (count($serialIds) !== 1 || bccomp((string) $line->base_qty, '1', 8) !== 0) return;
        $contents = ShipmentPackingContent::query()->where('shipment_line_id', $line->id)->get();
        foreach ($contents as $content) {
            foreach (ShipmentPackingOperation::query()->where('package_id', $content->package_id)->where('status', '!=', 'CANCELLED')->whereJsonContains('packing_content_ids', (int) $content->id)->get() as $op) {
                ShipmentSerialResult::firstOrCreate(['operation_id' => $op->id, 'shipment_line_id' => $line->id, 'round' => (int) $line->quality_round],
                    ['shipment_id' => $line->shipment_id, 'inventory_serial_id' => $serialIds[0], 'status' => 'waiting']);
            }
            $this->refreshSerialOperations((int) $content->package_id);
        }
    }

    public function serialLines(ShipmentPackingOperation $op)
    {
        if ($this->policy->legacyPosted($op->shipment)) return collect();
        return SalesShipmentLine::query()->current()->whereIn('id', $op->contents()->pluck('shipment_line_id'))->get()
            ->filter(fn ($line) => count($line->serial_snapshot['inventory_serial_ids'] ?? []) === 1 && bccomp((string) $line->base_qty, '1', 8) === 0);
    }

    public function precedingCompleted(ShipmentPackingOperation $op, SalesShipmentLine $line): bool
    {
        foreach (ShipmentPackingOperation::query()->where('package_id', $op->package_id)->where('chain_key', $op->chain_key)->where('sequence', '<', $op->sequence)->get() as $previous) {
            if (! ShipmentSerialResult::query()->where('operation_id', $previous->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->where('status', 'completed')->exists()) return false;
        }
        return true;
    }

    public function refreshSerialOperations(int $packageId, ?array $operationIds = null): void
    {
        $operations = ShipmentPackingOperation::query()->where('package_id', $packageId)->where('status', '!=', 'CANCELLED')
            ->when($operationIds !== null, fn ($query) => $query->whereIn('id', $operationIds))->orderBy('sequence')->lockForUpdate()->get();
        foreach ($operations as $op) {
            $lines = $this->serialLines($op);
            if ($lines->isEmpty()) continue;
            $active = $lines->whereNotIn('line_status', ['repair', 'replaced', 'cancelled']);
            $rows = $active->map(fn ($line) => ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->first());
            $completed = $rows->filter(fn ($row) => $row?->status === 'completed')->count();
            $anonymous = $op->contents()->current()->get()->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']));
            $anonymousCompletedQty = $this->completedAnonymousQuantity($op);
            $anonymousComplete = bccomp($anonymousCompletedQty, (string) $anonymous->sum('base_qty'), 8) === 0;
            $ready = $active->contains(fn ($line) => $line->line_status === 'prepared' && $this->precedingCompleted($op, $line)
                && ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->where('status', 'waiting')->exists());
            $waitingQuality = $rows->contains(fn ($row) => $row?->status === 'wait_quality');
            $status = $active->isNotEmpty() && $completed === $active->count() && $anonymousComplete ? 'COMPLETED'
                : ($ready ? ($op->started_at ? 'IN_PROGRESS' : 'READY') : ($waitingQuality ? 'WAIT_QUALITY' : 'WAITING'));
            if ($completed === $active->count() && ! $anonymousComplete) $status = $op->started_at ? 'IN_PROGRESS' : 'READY';
            // 已撤销商品过去完成的逐台成果仍属历史事实，不能抹掉累计完成数。
            $cancelledCompleted = SalesShipmentLine::query()->where('line_status', 'cancelled')->whereIn('id', $op->contents()->pluck('shipment_line_id'))->get()
                ->filter(fn ($line) => ShipmentSerialResult::query()->where('operation_id', $op->id)->where('shipment_line_id', $line->id)
                    ->where('round', $line->quality_round)->where('status', 'completed')->exists())->count();
            $recordedCompleted = bcadd((string) ($completed + $cancelledCompleted), $this->completedAnonymousQuantity($op, false), 8);
            $qualityResult = $status === 'COMPLETED' && ($op->quality_mode_snapshot !== 'none' || $op->shipment_operation_type_snapshot === 'water_test') ? 'passed' : null;
            if ($op->status !== $status || $op->quality_result !== $qualityResult || bccomp((string) $op->completed_base_qty, (string) $recordedCompleted, 8) !== 0) {
                $op->update(['status' => $status, 'completed_base_qty' => $recordedCompleted, 'completed_at' => $status === 'COMPLETED' ? ($op->completed_at ?: now()) : null,
                    'quality_result' => $qualityResult,
                    'business_version' => (int) $op->business_version + 1]);
            }
        }
        $ready = ! ShipmentPackingOperation::query()->where('package_id', $packageId)->where('shipment_operation_type_snapshot', '!=', 'loading')->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->exists();
        SalesShipmentPackage::query()->whereKey($packageId)->whereNotIn('package_status', ['shipped', 'cancelled'])->update(['package_status' => $ready ? 'packed' : 'packing']);
    }

    public function completedAnonymousQuantity(ShipmentPackingOperation $op, bool $current = true, ?ShipmentPackingReadContext $facts = null): string
    {
        $payloads = $facts ? $facts->logs->get($op->id, collect())->where('action', 'complete_non_serial_contents')->pluck('payload')
            : DB::table('erp_shipment_packing_logs')->where('operation_id', $op->id)->where('action', 'complete_non_serial_contents')->pluck('payload');
        $ids = $payloads->flatMap(fn ($payload) => json_decode($payload, true)['content_ids'] ?? [])->unique()->all();
        $contents = $facts ? $facts->operationContents($op, $current)->whereIn('id', $ids)
            : $op->contents()->when($current, fn ($q) => $q->current())->whereIn('id', $ids)->get();
        return (string) $contents
            ->filter(fn ($content) => empty($content->serial_snapshot['inventory_serial_ids']))->sum('base_qty');
    }
}
