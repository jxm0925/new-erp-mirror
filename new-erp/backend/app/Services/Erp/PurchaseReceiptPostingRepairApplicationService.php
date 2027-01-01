<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\PurchaseLog;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItem;
use App\Services\Erp\Inventory\StockMeasureService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseReceiptPostingRepairApplicationService
{
    public function allocationRevision(PurchaseReceiptItem $line, ?Collection $displayedAllocations = null): string
    {
        // The read token describes exactly the relations sent to the user. Re-querying
        // here could pair stale displayed rows with a newer token during a concurrent save.
        $allocations = $displayedAllocations ?? $line->allocations()->with('physicalEntries')->get();
        $snapshot = $allocations->sortBy('id')->values()
            ->map(fn ($allocation) => [$allocation->getAttributes(), $allocation->physicalEntries->sortBy('id')->values()->map(fn ($entry) => $entry->getAttributes())->all()])->all();
        // 未分配行同样要区分来源行和可入库量，避免空数组共用同一个修订值。
        $source = $line->only(['id', 'item_id', 'is_stock_item_snapshot', 'final_stockable_base_qty',
            'qualified_base_qty', 'warehouse_id', 'location_id', 'batch_no', 'serial_text']);
        return hash('sha256', json_encode([$source, $snapshot], JSON_THROW_ON_ERROR));
    }

    public function presentAllocations(PurchaseReceipt $receipt): PurchaseReceipt
    {
        $receipt->loadMissing('items.purchaseUnit.standardUnit');
        foreach ($receipt->items as $line) {
            $line->setAttribute('allocation_revision', $this->allocationRevision($line, $line->allocations));
            if ($line->item?->materialManagementMode() === 'physical') {
                $line->setAttribute('physical_profile', $this->measures->profile($line->item));
            }
        }
        return $receipt;
    }

    public function __construct(
        private readonly PurchaseReceiptAllocationService $allocations,
        private readonly PurchaseReceiptPostingEligibilityService $eligibility,
        private readonly InventorySerialApplicationService $serials,
        private readonly StockMeasureService $measures,
    ) {
    }

    public function repair(int $receiptId, array $lines, ?string $operator): PurchaseReceipt
    {
        return $this->perform($receiptId, $lines, $operator, false);
    }

    /** Mobile pagination saves the explicitly edited lines without overwriting unseen allocations. */
    public function repairSelectedLines(int $receiptId, array $lines, ?string $operator): PurchaseReceipt
    {
        return $this->perform($receiptId, $lines, $operator, true);
    }

    private function perform(int $receiptId, array $lines, ?string $operator, bool $partial): PurchaseReceipt
    {
        return DB::transaction(function () use ($receiptId, $lines, $operator, $partial): PurchaseReceipt {
            $receipt = PurchaseReceipt::query()->lockForUpdate()->findOrFail($receiptId);

            if ($receipt->receipt_status !== 'confirmed' || $receipt->confirm_status !== 'confirmed') {
                throw ValidationException::withMessages(['receipt' => '只有已确认到货单允许在过账前补充入库分配。']);
            }
            if ($receipt->stock_post_status !== 'pending') {
                throw ValidationException::withMessages(['receipt' => '只有待库存过账的到货单允许补充入库分配。']);
            }
            app(PurchaseReceiptManagementScopeService::class)->assertReceipt($receipt);
            // 仓管命令可能已有事务快照。对明细、分配和逐张尺寸都做当前读，
            // 先校验整批原始版本，再替换有变化的行，避免用旧快照覆盖另一位仓管。
            $receipt->load([
                'items' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
                'items.item',
                'items.allocations' => fn ($query) => $query->lockForUpdate(),
                'items.allocations.physicalEntries' => fn ($query) => $query->lockForUpdate(),
            ]);

            $payload = collect($lines)->keyBy(fn (array $line) => (int) ($line['receipt_item_id'] ?? 0));
            if ($payload->isEmpty() || $payload->count() !== count($lines) || $payload->keys()->diff($receipt->items->pluck('id'))->isNotEmpty())
                throw ValidationException::withMessages(['allocations' => '入库分配明细重复或不属于当前收货单。']);
            $changes = [];
            foreach ($receipt->items as $line) {
                $submitted = $payload->get($line->id);
                if ($submitted && !hash_equals($this->allocationRevision($line, $line->allocations), (string) ($submitted['expected_revision'] ?? ''))) {
                    throw new WorkOrderDomainException('allocation_changed',
                        "物料 {$line->item?->item_code} 的入库分配或可入库数量已变化，或缺少原始版本。请刷新后核对。", 409,
                        ['receipt_item_id' => $line->id]);
                }
                if (!$line->is_stock_item_snapshot || (float) ($line->final_stockable_base_qty ?? $line->qualified_base_qty ?? $line->qualified_qty) <= 0) continue;
                if (!$submitted) {
                    if ($partial) continue;
                    throw ValidationException::withMessages(['allocations' => "物料 {$line->item?->item_code} 缺少入库分配。"]);
                }
                $rows = $submitted['allocations'] ?? [];
                // 仓管端同一份尺寸表单会带空宽、厚。管材只留实测长度，板材仍由实物服务校验必填尺寸。
                foreach ($rows as $index => $row) {
                    foreach ($row['physical_entries'] ?? [] as $key => $entry) {
                        $rows[$index]['physical_entries'][$key]['dimensions'] = array_filter(
                            $entry['dimensions'] ?? [], fn ($value) => $value !== null && $value !== ''
                        );
                    }
                }
                if (!$this->sameAllocations($line, $rows)) $changes[] = [$line, $rows];
            }
            foreach ($changes as [$line, $rows]) {
                $this->allocations->replace($line, $rows);
            }

            $this->allocations->ensureForConfirmation($receipt, onlyLineIds: $partial ? $payload->keys()->all() : null);
            $this->serials->registerAcceptedReceipt($receipt);
            if (!$partial) {
                $result = $this->eligibility->evaluate($receipt);
                if (!$result['can_post']) throw ValidationException::withMessages(['allocations' => $result['reason_text']]);
            }

            PurchaseLog::create([
                'target_type' => 'purchase_receipt',
                'target_id' => $receipt->id,
                'action' => 'repair_posting_allocation',
                'content' => '已确认到货单在库存过账前补充仓库/库位分配；未修改采购数量、质量、金额和原始确认记录。',
                'operator' => $operator ?: '系统',
            ]);

            return $receipt->fresh(['supplier', 'order', 'items.item.unit.standardUnit', 'items.allocations.warehouse', 'items.allocations.location', 'items.allocations.physicalEntries']);
        }, 5);
    }

    /** replace 会级联删除原逐张记录。只比较页面能编辑的业务字段，忽略对象字段顺序及数量末尾的零。 */
    private function sameAllocations(PurchaseReceiptItem $line, array $rows): bool
    {
        if ($line->allocations->count() !== count($rows)) return false;
        $rows = array_values($rows);
        foreach ($line->allocations as $index => $allocation) {
            $row = $rows[$index];
            // 原样回传的 DECIMAL 不经过浮点转换；仅兼容数值输入中的科学计数法。
            $quantity = (string) $row['base_qty'];
            if (stripos($quantity, 'e') !== false) $quantity = number_format((float) $quantity, 8, '.', '');
            if ((int) $allocation->warehouse_id !== (int) $row['warehouse_id']
                || (int) $allocation->location_id !== (int) $row['location_id']
                || bccomp($allocation->base_qty, $quantity, 8) !== 0
                || ($allocation->serial_nos ?? []) !== ($row['serial_nos'] ?? [])
                || $allocation->physicalEntries->pluck('dimensions')->all() != array_column($row['physical_entries'] ?? [], 'dimensions')) {
                return false;
            }
        }
        return true;
    }
}
