<?php

namespace App\Services\Erp\Inventory;

use App\Domain\Finance\Money;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryBatch;
use App\Models\Erp\InventoryLocationBalance;
use App\Models\Erp\InventoryPostingLog;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\InventorySerialEvent;
use App\Models\Erp\InventoryTransaction;
use App\Models\Erp\InventoryTransactionItem;
use App\Models\Erp\Item;
use App\Models\Erp\Location;
use App\Models\Erp\MfgCuttingRun;
use App\Models\Erp\MfgCuttingRunInput;
use App\Models\Erp\MfgMaterialIssue;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\Warehouse;
use App\Services\Erp\CuttingDecimal;
use App\Services\Erp\CuttingQuantityCalculator;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\MaterialPhysicalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 生产库存过账：完工入库、领料、退料、不良处置、开料与余料。业务只组装过账行，数量/成本/余额一律经 InventoryPostingKernel。 */
class ProductionInventoryPosting
{
    public const ACTUAL_MATERIAL_REVERSAL = 'production_actual_material_reversal_inbound';
    public const CUTTING_RUN_ISSUE = 'mfg_cutting_run_issue_outbound';
    public const CUTTING_RUN_INPUT_REVERSAL = 'mfg_cutting_run_issue_reversal_inbound';
    public const CUTTING_RUN_RECEIPT = 'mfg_cutting_run_receipt_inbound';

    public function __construct(
        private readonly InventoryAvailabilityService $availability,
        private readonly MaterialPhysicalService $physicalMaterials,
        private readonly InventoryPostingKernel $kernel,
    )
    {
    }

    /**
     * 生产成品入库：一张入库记录 = 一条入库流水；按每台暂估材料成本入账（第 3 阶段领料后改实际成本）。
     * 物料需要序列号管理时，同时把每台的序列号登记为可用库存序列号。
     * @return array{transaction: InventoryTransaction, serial_ids: array<string, int>}
     */
    public function postProductionReceipt(\App\Models\Erp\MfgReceipt $receipt, \App\Models\Erp\MfgWorkOrder $workOrder, array $serialNos, ?int $operatorId = null, array $unitCosts = []): array
    {
        return DB::transaction(function () use ($receipt, $workOrder, $serialNos, $operatorId, $unitCosts): array {
            $receipt = \App\Models\Erp\MfgReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            $expected = $receipt->serial_nos ?: [];
            $actual = $serialNos;
            sort($expected, SORT_STRING);
            sort($actual, SORT_STRING);
            if ($unitCosts && (count($unitCosts) !== count($expected) || array_diff($expected, array_keys($unitCosts))
                || bccomp(array_reduce($unitCosts, fn ($sum, $amount) => bcadd($sum, (string) $amount, 4), '0'), (string) $receipt->cost_amount, 4) !== 0
                || collect($unitCosts)->contains(fn ($amount) => bccomp((string) $amount, '0', 4) < 0))) {
                throw ValidationException::withMessages(['receipt' => '逐台材料成本与本批实际入库设备、总成本不一致。']);
            }
            if ((int) $receipt->work_order_id !== (int) $workOrder->id || $receipt->status !== 'confirmed'
                || ! in_array($receipt->confirmation_source, ['manual', 'auto_handoff'], true)
                || ($receipt->confirmation_source === 'manual' && ! $receipt->confirmed_by_legacy_id)
                || $receipt->cost_source !== 'actual_materials_provisional' || $receipt->inventory_transaction_id
                || $expected !== $actual || count(array_unique($actual)) !== count($actual) || count($actual) !== (int) $receipt->qty) {
                throw ValidationException::withMessages(['receipt' => '生产入库必须先完成仓库确认或正式完工交接，且编号、数量、成本必须与单据一致。']);
            }
            if (InventoryTransaction::query()->where('source_type', 'mfg_receipt')->where('source_id', $receipt->id)
                ->where('transaction_type', 'production_receipt_inbound')->exists()) {
                throw ValidationException::withMessages(['receipt' => '这张成品入库已经过账，不能重复入库。']);
            }
            $item = Item::query()->findOrFail($workOrder->item_id);
            if ($item->materialManagementMode() === 'physical') {
                throw ValidationException::withMessages(['item' => '这个产品按实物身份管理，暂不支持从生产直接入库。']);
            }
            $transaction = $this->kernel->begin([
                
                'transaction_type' => 'production_receipt_inbound',
                'source_type' => 'mfg_receipt',
                'source_id' => $receipt->id,
                'source_no' => $receipt->receipt_no,
                'posting_status' => 'posted',
                'warehouse_id' => $receipt->warehouse_id,
                'location_id' => $receipt->location_id,
                'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId,
                'posted_at' => now(),
                'created_by' => $operatorId,
                'remark' => '生产成品入库，工单 '.$workOrder->work_order_no,
            ]);
            $this->kernel->apply($transaction, [
                'item_id' => $item->id,
                'warehouse_id' => $receipt->warehouse_id,
                'location_id' => $receipt->location_id,
                'batch_no' => $workOrder->work_order_no,
                'unit_id' => $item->unit_id,
                'change_qty' => (float) $receipt->qty,
                'unit_cost' => (float) $receipt->unit_cost,
                'cost_amount' => (float) $receipt->cost_amount,
                'cost_source_type' => $receipt->cost_source === 'actual_materials_provisional' ? 'production_actual_materials' : 'production_estimate',
                'source_type' => 'mfg_receipt',
                'source_id' => $receipt->id,
                'remark' => '工单 '.$workOrder->work_order_no.($receipt->cost_source === 'actual_materials_provisional' ? ' 成品入库（实际材料成本，制造待结算）' : ' 成品入库（暂估材料成本）'),
            ]);
            $serialIds = [];
            if ($item->serialTrackingMode() !== 'none' && $serialNos) {
                $balance = InventoryBalance::query()->where('item_id', $item->id)->where('warehouse_id', $receipt->warehouse_id)
                    ->where('location_id', $receipt->location_id)->where('batch_no', $workOrder->work_order_no)->firstOrFail();
                foreach ($serialNos as $serialNo) {
                    if (InventorySerial::query()->where('serial_no', $serialNo)->exists()) {
                        throw ValidationException::withMessages(['serial_no' => "序列号 {$serialNo} 已在库存里登记过，不能重复入库。"]);
                    }
                    $serial = InventorySerial::create([
                        'serial_no' => $serialNo, 'inventory_balance_id' => $balance->id, 'item_id' => $item->id,
                        'warehouse_id' => $receipt->warehouse_id, 'location_id' => $receipt->location_id, 'batch_no' => $workOrder->work_order_no,
                        'origin_type' => 'production', 'number_source' => 'system',
                        'source_document_type' => 'mfg_receipt', 'source_document_id' => $receipt->id, 'source_document_no' => $receipt->receipt_no,
                        'serial_status' => 'available', 'received_at' => now(), 'registered_at' => now(), 'posted_at' => now(),
                    ]);
                    InventorySerialEvent::create([
                        'inventory_serial_id' => $serial->id, 'event_type' => 'production_receipt_in', 'document_type' => 'mfg_receipt',
                        'document_id' => $receipt->id, 'document_no' => $receipt->receipt_no, 'from_status' => null, 'to_status' => 'available',
                        'warehouse_id' => $receipt->warehouse_id, 'location_id' => $receipt->location_id, 'batch_no' => $workOrder->work_order_no,
                        'event_payload' => ['work_order_no' => $workOrder->work_order_no] + (isset($unitCosts[$serialNo]) ? ['actual_material_cost' => $unitCosts[$serialNo]] : []), 'occurred_at' => now(),
                    ]);
                    $serialIds[$serialNo] = $serial->id;
                }
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_receipt',
                'source_id' => $receipt->id,
                'source_no' => $receipt->receipt_no,
                'transaction_type' => 'production_receipt_inbound',
                'transaction_id' => $transaction->id,
                'posting_status' => 'posted',
                'message' => '生产成品入库成功',
                'posted_by' => $operatorId,
                'posted_at' => now(),
            ]);
            return ['transaction' => $transaction, 'serial_ids' => $serialIds];
        }, 5);
    }

    /**
     * 工序收料和现场实耗共用批次成本，实耗没有 BOM 行，不能虚构 material_id。
     * @param array<int, array{balance_id:int, item_id:int, material_id?:int|null, qty:string|float, serial_ids?:array<int>}> $allocations
     */
    public function postProductionMaterialIssue(MfgMaterialIssue $issue, MfgWorkOrder $workOrder, array $allocations, ?int $operatorId = null): InventoryTransaction
    {
        return DB::transaction(function () use ($issue, $workOrder, $allocations, $operatorId): InventoryTransaction {
            if (InventoryTransaction::query()->where('source_type', 'mfg_material_issue')->where('source_id', $issue->id)
                ->where('transaction_type', 'production_material_issue_outbound')->exists()) {
                throw ValidationException::withMessages(['issue' => '这张收料单已经扣过库存，不能重复扣。']);
            }
            if (! $allocations) throw ValidationException::withMessages(['issue' => '收料单没有要扣的库存。']);
            $actual = ($issue->issue_lines[0]['mode'] ?? null) === 'actual_report';
            $action = $actual ? '现场实耗登记' : '工序收料';
            $transaction = $this->kernel->begin([
                'transaction_type' => 'production_material_issue_outbound',
                'source_type' => 'mfg_material_issue', 'source_id' => $issue->id, 'source_no' => $issue->issue_no,
                'posting_status' => 'posted', 'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId,
                'remark' => $action.'，工单 '.$workOrder->work_order_no,
            ]);
            $total = '0';
            foreach ($allocations as $row) {
                $balance = InventoryBalance::query()->whereKey($row['balance_id'])->lockForUpdate()->firstOrFail();
                $item = Item::query()->when($actual, fn ($q) => $q->lockForUpdate())->findOrFail($row['item_id']);
                $quantity = number_format((float) $row['qty'], 8, '.', '');
                if ($actual && ($item->serialTrackingMode() !== 'none' || ! empty($row['serial_ids'])
                    || (int) $balance->unit_id !== (int) $item->unit_id)) {
                    throw ValidationException::withMessages(['stock' => '现场实耗仅支持按物料基本单位、无需序列号的库存。']);
                }
                if ((int) $balance->item_id !== (int) $item->id || $item->materialManagementMode() === 'physical'
                    || bccomp($quantity, '0', 8) <= 0 || $this->availability->availableForOutbound($balance) + 0.00000001 < (float) $quantity) {
                    throw ValidationException::withMessages(['stock' => $item->item_name.' 可用库存不足或不能按数量领用，请刷新后重试。']);
                }
                $serialIds = array_values(array_unique(array_map('intval', $row['serial_ids'] ?? [])));
                $serials = collect();
                if ($serialIds) {
                    $serials = InventorySerial::query()->whereIn('id', $serialIds)->where('inventory_balance_id', $balance->id)
                        ->where('item_id', $item->id)->where('serial_status', 'available')->lockForUpdate()->get();
                    if ($serials->count() !== count($serialIds)) throw ValidationException::withMessages(['stock' => $item->item_name.' 的序列号已被占用，请刷新后重试。']);
                }
                if ($item->serialTrackingMode() === 'required' && bccomp($quantity, (string) count($serialIds), 8) !== 0) {
                    throw ValidationException::withMessages(['stock' => $item->item_name.' 按序列号管理，领用数量必须和序列号个数一致。']);
                }
                // 制造领料始终分配权威余额总金额，最后一次领完时承接全部尾差，避免零数量仍留成本。
                $cost = CuttingDecimal::share((string) $balance->inventory_value, (string) $balance->quantity_on_hand, $quantity);
                $serialCosts = [];
                $fact = $this->kernel->apply($transaction, [
                    'item_id' => $item->id, 'warehouse_id' => $balance->warehouse_id, 'location_id' => $balance->location_id,
                    'batch_no' => $balance->batch_no, 'unit_id' => $balance->unit_id,
                    'change_qty' => bcsub('0', $quantity, 8), 'unit_cost' => (float) $balance->average_unit_cost, 'cost_amount' => bcsub('0', $cost, 4),
                    'cost_source_type' => 'production_issue_average', 'source_type' => 'mfg_material_issue', 'source_id' => $issue->id,
                    'source_item_id' => $row['material_id'] ?? null, 'remark' => '工单 '.$workOrder->work_order_no.' '.$action, 'outbound_serial_ids' => $serialIds,
                ], $serialCosts);
                $total = bcadd($total, bcsub('0', (string) $fact->cost_amount, 4), 4);
                foreach ($serials as $serial) {
                    $serial->update(['serial_status' => 'production_consumed', 'outbound_at' => now()]);
                    InventorySerialEvent::create([
                        'inventory_serial_id' => $serial->id, 'event_type' => 'production_material_issued', 'document_type' => 'mfg_material_issue',
                        'document_id' => $issue->id, 'document_no' => $issue->issue_no, 'from_status' => 'available', 'to_status' => 'production_consumed',
                        'warehouse_id' => $balance->warehouse_id, 'location_id' => $balance->location_id, 'batch_no' => $balance->batch_no,
                        'event_payload' => ['work_order_no' => $workOrder->work_order_no, 'actual_material_cost' => $serialCosts[$serial->id], 'transaction_item_id' => (int) $fact->id], 'occurred_at' => now(),
                    ]);
                }
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_material_issue', 'source_id' => $issue->id, 'source_no' => $issue->issue_no,
                'transaction_type' => 'production_material_issue_outbound', 'transaction_id' => $transaction->id,
                'posting_status' => 'posted', 'message' => $action.'出库成功', 'posted_by' => $operatorId, 'posted_at' => now(),
            ]);
            $issue->update(['inventory_transaction_id' => $transaction->id, 'cost_amount' => $total]);
            return $transaction;
        }, 5);
    }

    /**
     * 调用方在同一事务锁定工单、工序和实耗单，并在冲回后将实耗单置为已撤销。
     * 原出库与冲回都保留已过账事实，按同一来源汇总即相抵。唯一键兜底防止重复冲回。
     */
    public function reverseActualMaterialIssue(MfgMaterialIssue $issue, MfgWorkOrder $workOrder, int $actorId): InventoryTransaction
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('撤销实耗必须在工单事务内执行。');
        $line = $issue->issue_lines[0] ?? [];
        $picks = $line['picks'] ?? [];
        if ((int) $issue->work_order_id !== (int) $workOrder->id || count($issue->issue_lines ?? []) !== 1
            || ($line['mode'] ?? null) !== 'actual_report' || ($line['status'] ?? null) !== 'active' || ! $picks) {
            throw ValidationException::withMessages(['issue' => '仅能撤销本工单有效的现场实耗记录。']);
        }
        return $this->reverseQuantityIssue($issue, $actorId, $line['component_item_id'], $line['qty'], $picks,
            $issue->issue_no, '撤销现场实耗，工单 '.$workOrder->work_order_no);
    }

    /** 调用方持有批次和登记行的锁，冲回后在同一事务标记撤销并重算本批净耗。 */
    public function reverseCuttingRunInputIssue(MfgCuttingRunInput $input, MfgCuttingRun $run, int $actorId): InventoryTransaction
    {
        $this->assertRunningInput($input, $run);
        return $this->reverseQuantityIssue($input, $actorId, $input->item_id, $input->qty, $input->picks,
            $run->run_no, '撤销原料实耗，集中开料 '.$run->run_no);
    }

    /** 工序实耗与自由开料共用整笔冲回校验。始终锁取调价后的正式流水，登记快照只用于证明物料、批次和数量。 */
    private function reverseQuantityIssue(MfgMaterialIssue|MfgCuttingRunInput $issue, int $actorId, int $itemId,
        string $expectedQty, array $picks, string $sourceNo, string $remark): InventoryTransaction
    {
        $cutting = $issue instanceof MfgCuttingRunInput;
        $sourceType = $cutting ? 'mfg_cutting_run_input' : 'mfg_material_issue';
        $issueType = $cutting ? self::CUTTING_RUN_ISSUE : 'production_material_issue_outbound';
        $reversalType = $cutting ? self::CUTTING_RUN_INPUT_REVERSAL : self::ACTUAL_MATERIAL_REVERSAL;
        $original = InventoryTransaction::query()->whereKey($issue->inventory_transaction_id)
            ->where('source_type', $sourceType)->where('source_id', $issue->id)
            ->where('transaction_type', $issueType)->where('posting_status', 'posted')
            ->lockForUpdate()->first();
        if (! $original || $original->reversed_at || InventoryTransaction::query()
            ->where('source_type', $sourceType)->where('source_id', $issue->id)
            ->where('transaction_type', $reversalType)->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages(['issue' => '原实耗出库流水不存在或已经冲回，请刷新后核对。']);
        }

        $item = Item::query()->lockForUpdate()->findOrFail($itemId);
        if ($item->materialManagementMode() === 'physical' || $item->serialTrackingMode() !== 'none') {
            throw ValidationException::withMessages(['issue' => '该物料已按实物或序列号管理，请先联系仓库核对。']);
        }
        $sources = $original->items()->orderBy('id')->lockForUpdate()->get();
        $balances = InventoryBalance::query()->where('item_id', $item->id)->whereIn('id', array_column($picks, 'balance_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $mismatch = '实耗登记与原出库的库存批次、数量或成本不一致，不能冲回。';
        if ($sources->count() !== count($picks) || $balances->count() !== count($picks)) {
            throw ValidationException::withMessages(['issue' => $mismatch]);
        }
        // 同一次 FIFO 分配中，每个余额只取一次。用原库位和批次核对身份，不依赖明细插入顺序。
        $locator = static fn ($row) => $row->warehouse_id.'|'.$row->location_id.'|'.$row->batch_no;
        $byLocation = $sources->keyBy($locator);
        $qty = $cost = '0';
        foreach ($picks as $pick) {
            $balance = $balances->get($pick['balance_id']);
            $source = $byLocation->pull($locator($balance));
            if (! $source || $source->source_type !== $sourceType || (int) $source->source_id !== (int) $issue->id
                || (int) $source->item_id !== (int) $item->id || (int) $source->unit_id !== (int) $balance->unit_id
                || (int) $source->material_lot_id !== (int) $balance->material_lot_id || ! empty($pick['serial_ids'])
                || bccomp((string) $source->change_qty, '0', 8) >= 0 || bccomp((string) $source->cost_amount, '0', 4) > 0
                || bccomp(bcsub('0', (string) $source->change_qty, 8), (string) $pick['qty'], 8) !== 0) {
                throw ValidationException::withMessages(['issue' => $mismatch]);
            }
            $qty = bcsub($qty, (string) $source->change_qty, 8);
            $cost = bcsub($cost, (string) $source->cost_amount, 4);
        }
        if (bccomp($qty, $expectedQty, 8) !== 0 || bccomp($cost, (string) $issue->cost_amount, 4) !== 0) {
            throw ValidationException::withMessages(['issue' => $mismatch]);
        }

        $remark .= '，原出库 '.$original->transaction_no;
        $posting = [
            'transaction_type' => $reversalType,
            'source_type' => $sourceType, 'source_id' => $issue->id, 'source_no' => $sourceNo,
            'posting_status' => 'posted', 'posted_by' => $actorId, 'posted_at' => now(),
        ];
        $transaction = $this->kernel->begin($posting + [
            'transaction_date' => now()->toDateString(), 'created_by' => $actorId, 'remark' => $remark,
        ]);
        // 原批次金额含出库时分摊尾差，不能用当前均价或四舍五入后的单价反推。
        foreach ($sources as $source) {
            $quantity = bcsub('0', (string) $source->change_qty, 8);
            $this->kernel->apply($transaction, [
                'item_id' => $source->item_id, 'warehouse_id' => $source->warehouse_id, 'location_id' => $source->location_id,
                'batch_no' => $source->batch_no, 'unit_id' => $source->unit_id, 'material_lot_id' => $source->material_lot_id,
                'change_qty' => $quantity, 'unit_cost' => $source->unit_cost, 'cost_amount' => bcsub('0', (string) $source->cost_amount, 4),
                'cost_source_type' => 'production_return_original_cost', 'source_type' => $sourceType, 'source_id' => $issue->id,
                'original_return_transaction_items' => [['id' => $source->id, 'quantity' => $quantity]], 'remark' => $remark,
            ]);
        }
        $original->update(['reversed_at' => now(), 'reversed_by' => $actorId, 'reverse_reason' => '撤销现场实耗，冲回流水 '.$transaction->transaction_no]);
        InventoryPostingLog::create($posting + ['transaction_id' => $transaction->id, 'message' => '现场实耗已按原出库批次冲回']);
        return $transaction;
    }

    private function assertRunningInput(MfgCuttingRunInput $input, MfgCuttingRun $run): void
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('开料实耗必须在批次事务内过账。');
        if ($run->mode !== 'free_stock' || $run->status !== 'running' || ! $input->exists
            || (int) $input->cutting_run_id !== (int) $run->id || $input->status !== 'active'
            || $input->reversal_transaction_id || ! $input->picks) {
            throw ValidationException::withMessages(['input' => '只能办理进行中开料批次的有效原料实耗。']);
        }
    }

    /** 防止开料过程中物料被改为实物或序列号管理后，仍用原来的纯数量方式进出库。 */
    private function cuttingQuantityItem(int $id): Item
    {
        $item = Item::query()->lockForUpdate()->find($id);
        if (! $item || $item->management_scope !== 'factory' || $item->status !== 'enabled' || ! $item->is_stock_item
            || $item->isPhantom() || in_array($item->item_type, ['office_consumable', 'service'], true)
            || $item->materialManagementMode() !== 'quantity' || $item->serialTrackingMode() !== 'none') {
            throw ValidationException::withMessages(['item' => '集中开料仅支持工厂启用、按数量管理且无需序列号的库存物料。']);
        }
        return $item;
    }

    /** 每笔登记都是独立出库来源。调用方已经锁定批次、物料并按 FIFO 扣除待发占用，过账时核对实际库存行。 */
    public function postCuttingRunInputIssue(MfgCuttingRunInput $input, MfgCuttingRun $run, int $actorId): InventoryTransaction
    {
        $this->assertRunningInput($input, $run);
        if ($input->inventory_transaction_id || count(array_unique(array_column($input->picks, 'balance_id'))) !== count($input->picks)) {
            throw ValidationException::withMessages(['input' => '这笔实耗已扣库或库存批次重复，请刷新后核对。']);
        }
        $item = $this->cuttingQuantityItem($input->item_id);
        $posting = [
            'transaction_type' => self::CUTTING_RUN_ISSUE,
            'source_type' => 'mfg_cutting_run_input', 'source_id' => $input->id, 'source_no' => $run->run_no,
            'posting_status' => 'posted', 'posted_by' => $actorId, 'posted_at' => now(),
        ];
        $remark = '集中开料 '.$run->run_no.' 登记原料实耗';
        $transaction = $this->kernel->begin($posting + [
            'transaction_date' => now()->toDateString(), 'created_by' => $actorId, 'remark' => $remark,
        ]);
        $qty = $total = '0';
        foreach ($input->picks as $pick) {
            $balance = InventoryBalance::query()->lockForUpdate()->findOrFail($pick['balance_id']);
            $take = number_format((float) $pick['qty'], 4, '.', '');
            if ((int) $balance->item_id !== (int) $item->id || (int) $balance->unit_id !== (int) $item->unit_id
                || ! empty($pick['serial_ids']) || bccomp($take, '0', 4) <= 0
                || bccomp($this->availability->availableForOutboundDecimal($balance), $take, 8) < 0) {
                throw ValidationException::withMessages(['stock' => '可用库存或计量单位有变化，请核对库存并联系仓库先办理入库后再登记。']);
            }
            $cost = CuttingDecimal::share((string) $balance->inventory_value, (string) $balance->quantity_on_hand, $take);
            $fact = $this->kernel->apply($transaction, [
                'item_id' => $item->id, 'warehouse_id' => $balance->warehouse_id, 'location_id' => $balance->location_id,
                'batch_no' => $balance->batch_no, 'material_lot_id' => $balance->material_lot_id, 'unit_id' => $balance->unit_id,
                'change_qty' => bcsub('0', $take, 4), 'unit_cost' => $balance->average_unit_cost, 'cost_amount' => bcsub('0', $cost, 4),
                'cost_source_type' => 'production_issue_average', 'source_type' => 'mfg_cutting_run_input', 'source_id' => $input->id,
                'remark' => $remark,
            ]);
            $qty = bcsub($qty, (string) $fact->change_qty, 4);
            $total = bcsub($total, (string) $fact->cost_amount, 4);
        }
        if (bccomp($qty, (string) $input->qty, 4) !== 0) {
            throw ValidationException::withMessages(['input' => '本笔原料实耗与实际扣库数量不一致。']);
        }
        if (bccomp($total, '0', 4) < 0 || bccomp($total, '99999999999999.9999', 4) > 0) {
            throw ValidationException::withMessages(['input' => '本笔原料成本超出库存金额范围，请核对数量与库存价值。']);
        }
        $input->update(['inventory_transaction_id' => $transaction->id, 'cost_amount' => $total]);
        InventoryPostingLog::create($posting + ['transaction_id' => $transaction->id, 'message' => '集中开料原料实耗出库成功']);
        return $transaction;
    }

    /** 正产出整批一次入库。普通半成品批号独立于板材实物批次，后续工单可按普通库存领用。 */
    public function postCuttingRunOutputReceipt(MfgCuttingRun $run, int $actorId): InventoryTransaction
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('开料产出必须在批次事务内入库。');
        $qty = (string) $run->output_qty;
        $amount = (string) $run->material_cost_amount;
        if ($run->mode !== 'free_stock' || $run->status !== 'running' || $run->inventory_receipt_transaction_id
            || bccomp($qty, '0', 4) <= 0 || bccomp($amount, '0', 4) < 0) {
            throw ValidationException::withMessages(['output_qty' => '仅进行中且有实际产出的自由开料批次可办理一次入库。']);
        }
        $item = $this->cuttingQuantityItem($run->output_item_id);
        // 与工单半成品入库共用普通库位。锁顺序与内核一致，盘点冻结仍由内核在过账时做当前读校验。
        $warehouse = Warehouse::query()->where('management_scope', 'factory')->whereIn('warehouse_type', ['general', 'semi_finished'])
            ->whereIn('status', ['active', 'enabled'])->sharedLock()->find($run->output_warehouse_id);
        if (! $warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => '请选择启用的工厂普通仓或半成品仓。']);
        }
        $location = Location::query()->where('warehouse_id', $warehouse->id)->where('location_purpose', 'general')
            ->whereIn('status', ['active', 'enabled'])->lockForUpdate()->find($run->output_location_id);
        if (! $location) {
            throw ValidationException::withMessages(['location_id' => '请选择该仓库已启用的普通库存库位。']);
        }
        $batch = ['item_id' => $item->id, 'batch_no' => $run->run_no];
        if (InventoryBatch::query()->where($batch)->lockForUpdate()->first(['id'])
            || InventoryBalance::query()->where($batch)->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages(['cutting_run' => '该开料批号已存在库存记录，不能重复或混批入库。']);
        }
        // 单价与内核的普通库存均价保持同一精度，尾差随整笔权威金额入账，禁止用单价反乘。
        $unitCost = Money::normalize(bcdiv($amount, $qty, 9), 8);
        $locator = ['warehouse_id' => $warehouse->id, 'location_id' => $location->id];
        $onHand = InventoryLocationBalance::query()->where($locator)->where('item_id', $item->id)
            ->lockForUpdate()->value('quantity_on_hand') ?? '0';
        if (bccomp($unitCost, '9999999999.99999999', 8) > 0 || bccomp(bcadd($qty, $onHand, 4), '9999999999.9999', 4) > 0) {
            throw ValidationException::withMessages(['output_qty' => '数量或单位成本超出库存精度范围，请核对实际产出数量。']);
        }
        $posting = [
            'transaction_type' => self::CUTTING_RUN_RECEIPT,
            'source_type' => 'mfg_cutting_run', 'source_id' => $run->id, 'source_no' => $run->run_no,
            'posting_status' => 'posted', 'posted_by' => $actorId, 'posted_at' => now(),
        ];
        $remark = '集中开料 '.$run->run_no.' 产出入库';
        $transaction = $this->kernel->begin($posting + $locator + [
            'transaction_date' => now()->toDateString(), 'created_by' => $actorId, 'remark' => $remark,
        ]);
        $this->kernel->apply($transaction, $batch + $locator + [
            'material_lot_id' => null, 'unit_id' => $item->unit_id, 'change_qty' => $qty,
            'unit_cost' => $unitCost, 'cost_amount' => $amount, 'cost_source_type' => 'production_actual_materials',
            'source_type' => 'mfg_cutting_run', 'source_id' => $run->id, 'remark' => $remark,
        ]);
        InventoryPostingLog::create($posting + ['transaction_id' => $transaction->id, 'message' => '集中开料产出入库成功']);
        return $transaction;
    }

    /**
     * 集中开料切完结束：按件数折算的定额用量从仓库扣（按库存平均成本），不属于任何工单；扣出的成本挂在开料记录上，工单领件时按件数带走。
     * @param array<int, array{balance_id:int, item_id:int, line_key:string, qty:float}> $allocations
     * @return array{transaction: InventoryTransaction, costs: array<string, string>}
     */
    public function postCuttingRunMaterialIssue(MfgCuttingRun $run, array $allocations, ?int $operatorId = null): array
    {
        return DB::transaction(function () use ($run, $allocations, $operatorId): array {
            if ($run->mode === 'free_stock') {
                throw ValidationException::withMessages(['cutting_run' => '自由开料已按登记逐笔扣库，不可按 BOM 再次扣料。']);
            }
            if (InventoryTransaction::query()->where('source_type', 'mfg_cutting_run')->where('source_id', $run->id)
                ->where('transaction_type', self::CUTTING_RUN_ISSUE)->exists()) {
                throw ValidationException::withMessages(['cutting_run' => '这批开料已经扣过库存，不能重复扣。']);
            }
            if (! $allocations) throw ValidationException::withMessages(['cutting_run' => '这批开料没有要扣的库存。']);
            $transaction = $this->kernel->begin([
                'transaction_type' => self::CUTTING_RUN_ISSUE,
                'source_type' => 'mfg_cutting_run', 'source_id' => $run->id, 'source_no' => $run->run_no,
                'posting_status' => 'posted', 'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId,
                'remark' => '集中开料 '.$run->run_no.'（'.$run->output_item_name.'）切完扣料',
            ]);
            $costs = [];
            foreach ($allocations as $row) {
                $balance = InventoryBalance::query()->whereKey($row['balance_id'])->lockForUpdate()->firstOrFail();
                $item = Item::query()->findOrFail($row['item_id']);
                $quantity = number_format((float) $row['qty'], 8, '.', '');
                if ((int) $balance->item_id !== (int) $item->id || $item->materialManagementMode() === 'physical' || $item->serialTrackingMode() !== 'none'
                    || bccomp($quantity, '0', 8) <= 0 || $this->availability->availableForOutbound($balance) + 0.00000001 < (float) $quantity) {
                    throw ValidationException::withMessages(['stock' => $item->item_name.' 可用库存不足或不能按数量领用，请刷新后重试。']);
                }
                $cost = CuttingDecimal::share((string) $balance->inventory_value, (string) $balance->quantity_on_hand, $quantity);
                $fact = $this->kernel->apply($transaction, [
                    'item_id' => $item->id, 'warehouse_id' => $balance->warehouse_id, 'location_id' => $balance->location_id,
                    'batch_no' => $balance->batch_no, 'unit_id' => $balance->unit_id,
                    'change_qty' => bcsub('0', $quantity, 8), 'unit_cost' => (float) $balance->average_unit_cost, 'cost_amount' => bcsub('0', $cost, 4),
                    'cost_source_type' => 'production_issue_average', 'source_type' => 'mfg_cutting_run', 'source_id' => $run->id,
                    'remark' => '集中开料 '.$run->run_no.' 切完扣料',
                ]);
                $costs[$row['line_key']] = bcadd($costs[$row['line_key']] ?? '0', bcsub('0', (string) $fact->cost_amount, 4), 4);
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_cutting_run', 'source_id' => $run->id, 'source_no' => $run->run_no,
                'transaction_type' => self::CUTTING_RUN_ISSUE, 'transaction_id' => $transaction->id,
                'posting_status' => 'posted', 'message' => '集中开料扣料出库成功', 'posted_by' => $operatorId, 'posted_at' => now(),
            ]);
            return ['transaction' => $transaction, 'costs' => $costs];
        }, 5);
    }

    /**
     * 生产退料入库：按原收料出库流水的批次和单价冲回（同一条流水分次退时最后一次承接尾差），退回原库位或库管选定的库位。
     * 按编号退的序列号恢复在库可用，挂到退入的库存行。
     * 不良退回（defective）的料入库即冻结：计入不良数量、不算可用，编号置为质量冻结，等库管处置后才能再领用。
     */
    public function postProductionMaterialReturn(\App\Models\Erp\MfgMaterialReturn $return, \App\Models\Erp\MfgWorkOrder $workOrder, ?int $operatorId = null): InventoryTransaction
    {
        return DB::transaction(function () use ($return, $workOrder, $operatorId): InventoryTransaction {
            $hold = $return->return_type === 'defective';
            if (InventoryTransaction::query()->where('source_type', 'mfg_material_return')->where('source_id', $return->id)
                ->where('transaction_type', 'production_material_return_inbound')->exists()) {
                throw ValidationException::withMessages(['return' => '这张退料单已经入过库，不能重复入库。']);
            }
            $lines = \App\Models\Erp\MfgMaterialReturnLine::query()->where('return_id', $return->id)->orderBy('id')->lockForUpdate()->get();
            if ($lines->isEmpty()) throw ValidationException::withMessages(['return' => '退料单没有明细。']);
            $transaction = $this->kernel->begin([
                'transaction_type' => 'production_material_return_inbound',
                'source_type' => 'mfg_material_return', 'source_id' => $return->id, 'source_no' => $return->return_no,
                'posting_status' => 'posted', 'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId,
                'remark' => '生产退料，工单 '.$workOrder->work_order_no,
            ]);
            $total = '0.0000';
            $thisReceipt = [];
            foreach ($lines as $line) {
                $source = InventoryTransactionItem::query()->with('transaction')->whereKey($line->source_transaction_item_id)->lockForUpdate()->first();
                if (! $source || $source->transaction?->transaction_type !== 'production_material_issue_outbound' || $source->source_type !== 'mfg_material_issue'
                    || (int) $source->source_id !== (int) $line->issue_id || (int) $source->item_id !== (int) $line->component_item_id) {
                    throw ValidationException::withMessages(['return' => $line->component_item_name.' 找不到对应的原收料出库流水，不能退料。']);
                }
                $returned = \App\Models\Erp\MfgMaterialReturnLine::query()->where('source_transaction_item_id', $source->id)->where('return_id', '!=', $return->id)
                    ->whereHas('materialReturn', fn ($q) => $q->where('status', 'approved'))->selectRaw('COALESCE(SUM(qty), 0) AS q, COALESCE(SUM(cost_amount), 0) AS c')->first();
                $remainingQty = bcsub(number_format(abs((float) $source->change_qty), 8, '.', ''), (string) $returned->q, 8);
                $remainingCost = bcsub(bcsub('0', (string) $source->cost_amount, 4), (string) $returned->c, 4);
                $remainingQty = bcsub($remainingQty, $thisReceipt[$source->id]['qty'] ?? '0', 8);
                $remainingCost = bcsub($remainingCost, $thisReceipt[$source->id]['cost'] ?? '0', 4);
                $quantity = number_format((float) $line->qty, 8, '.', '');
                if (bccomp($quantity, '0', 8) <= 0 || bccomp($quantity, $remainingQty, 8) > 0) {
                    throw ValidationException::withMessages(['return' => $line->component_item_name.' 退料数量超过原收料未退数量，请刷新后重试。']);
                }
                $cost = CuttingDecimal::share($remainingCost, $remainingQty, $quantity);
                if ($line->inventory_serial_id) {
                    $event = InventorySerialEvent::query()->where('inventory_serial_id', $line->inventory_serial_id)->where('event_type', 'production_material_issued')
                        ->where('document_type', 'mfg_material_issue')->where('document_id', $source->source_id)->where('event_payload->transaction_item_id', $source->id)->lockForUpdate()->first();
                    if (isset($event->event_payload['actual_material_cost'])) {
                        $cost = (string) $event->event_payload['actual_material_cost'];
                        if (bccomp($quantity, '1', 8) !== 0 || bccomp($cost, $remainingCost, 4) > 0 || bccomp($cost, '0', 4) < 0
                            || (bccomp($quantity, $remainingQty, 8) === 0 && bccomp($cost, $remainingCost, 4) !== 0))
                            throw ValidationException::withMessages(['return' => '本台原领用成本与剩余可退金额不一致。']);
                    }
                }
                $warehouseId = (int) ($return->target_location_id ? $return->target_warehouse_id : $source->warehouse_id);
                $locationId = (int) ($return->target_location_id ?: $source->location_id);
                $change = [
                    'item_id' => $source->item_id, 'warehouse_id' => $warehouseId, 'location_id' => $locationId,
                    'batch_no' => $source->batch_no, 'unit_id' => $source->unit_id,
                    'change_qty' => $quantity, 'unit_cost' => (float) bcdiv($cost, $quantity, 4), 'cost_amount' => $cost,
                    'cost_source_type' => 'production_return_original_cost', 'source_type' => 'mfg_material_return', 'source_id' => $return->id,
                    'source_item_id' => $line->id, 'remark' => '工单 '.$workOrder->work_order_no.' 生产退料（原单 '.$source->transaction_no.'）',
                ];
                if ($source->material_lot_id) $change['material_lot_id'] = $source->material_lot_id;
                $this->kernel->apply($transaction, $change);
                $thisReceipt[$source->id] = ['qty' => bcadd($thisReceipt[$source->id]['qty'] ?? '0', $quantity, 8),
                    'cost' => bcadd($thisReceipt[$source->id]['cost'] ?? '0', $cost, 4)];
                $total = bcadd($total, $cost, 4);
                $line->update(['warehouse_id' => $warehouseId, 'location_id' => $locationId, 'unit_cost' => bcdiv($cost, $quantity, 4), 'cost_amount' => $cost]);
                if ($hold) $this->changeDefective((int) $source->item_id, $warehouseId, $locationId, (string) $source->batch_no, (float) $quantity);
                if ($line->inventory_serial_id) {
                    $serial = InventorySerial::query()->whereKey($line->inventory_serial_id)->lockForUpdate()->first();
                    if (! $serial || $serial->serial_status !== 'production_consumed' || (int) $serial->item_id !== (int) $source->item_id) {
                        throw ValidationException::withMessages(['return' => '编号 '.$line->serial_no.' 当前不是生产已领状态，不能退料。']);
                    }
                    $balance = InventoryBalance::query()->where('item_id', $source->item_id)->where('warehouse_id', $warehouseId)
                        ->where('location_id', $locationId)->where('batch_no', $source->batch_no)->firstOrFail();
                    $serial->update(['serial_status' => $hold ? 'quality_hold' : 'available', 'inventory_balance_id' => $balance->id, 'warehouse_id' => $warehouseId,
                        'location_id' => $locationId, 'outbound_at' => null]);
                    InventorySerialEvent::create([
                        'inventory_serial_id' => $serial->id, 'event_type' => 'production_material_returned', 'document_type' => 'mfg_material_return',
                        'document_id' => $return->id, 'document_no' => $return->return_no, 'from_status' => 'production_consumed', 'to_status' => $hold ? 'quality_hold' : 'available',
                        'warehouse_id' => $warehouseId, 'location_id' => $locationId, 'batch_no' => $source->batch_no,
                        'event_payload' => ['work_order_no' => $workOrder->work_order_no, 'unit_serial_no' => $line->unit_serial_no], 'occurred_at' => now(),
                    ]);
                }
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_material_return', 'source_id' => $return->id, 'source_no' => $return->return_no,
                'transaction_type' => 'production_material_return_inbound', 'transaction_id' => $transaction->id,
                'posting_status' => 'posted', 'message' => '生产退料入库成功', 'posted_by' => $operatorId, 'posted_at' => now(),
            ]);
            $return->update(['inventory_transaction_id' => $transaction->id, 'cost_amount' => $total]);
            return $transaction;
        }, 5);
    }

    /**
     * 不良退料处置：$mode=release 只解冻不动数量（判定可用、转退供应商前）；scrap 先解冻再按退料单价出库。调用方须在事务内。
     * 返回报废出库流水（release 为 null）。
     */
    public function postProductionDefectDisposition(\App\Models\Erp\MfgMaterialReturnDisposition $disposition, \App\Models\Erp\MfgMaterialReturnLine $line,
        \App\Models\Erp\MfgWorkOrder $workOrder, string $mode, ?int $operatorId = null): ?InventoryTransaction
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Defect disposition posting requires an application transaction.');
        $qty = (float) $disposition->qty;
        $this->changeDefective((int) $line->component_item_id, (int) $line->warehouse_id, (int) $line->location_id, (string) $line->batch_no, -$qty);
        $serial = $line->inventory_serial_id ? InventorySerial::query()->whereKey($line->inventory_serial_id)->lockForUpdate()->first() : null;
        if ($line->inventory_serial_id && (! $serial || $serial->serial_status !== 'quality_hold'))
            throw ValidationException::withMessages(['disposition' => '编号 '.$line->serial_no.' 已不是质量冻结状态，不能重复处置。']);
        if ($mode === 'release') {
            if ($serial) {
                $serial->update(['serial_status' => 'available']);
                $this->defectSerialEvent($serial, 'production_defect_released', 'available', $disposition, $workOrder, $operatorId);
            }
            return null;
        }
        $transaction = $this->kernel->begin([
            'transaction_type' => 'production_defect_scrap_outbound',
            'source_type' => 'mfg_material_return_disposition', 'source_id' => $disposition->id, 'source_no' => $disposition->document_no,
            'posting_status' => 'posted', 'warehouse_id' => $line->warehouse_id, 'location_id' => $line->location_id, 'transaction_date' => now()->toDateString(),
            'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId, 'remark' => '生产不良退料报废，工单 '.$workOrder->work_order_no,
        ]);
        $quantity = number_format($qty, 8, '.', '');
        $cost = CuttingDecimal::share((string) $line->cost_amount, number_format((float) $line->qty, 8, '.', ''), $quantity);
        $balance = InventoryBalance::query()->where('item_id', $line->component_item_id)->where('warehouse_id', $line->warehouse_id)
            ->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)->lockForUpdate()->firstOrFail();
        $item = $this->kernel->apply($transaction, [
            'item_id' => $line->component_item_id, 'warehouse_id' => $line->warehouse_id, 'location_id' => $line->location_id, 'batch_no' => $line->batch_no,
            'unit_id' => $balance->unit_id, 'change_qty' => '-'.$quantity, 'unit_cost' => (float) $line->unit_cost, 'cost_amount' => bcsub('0', $cost, 4),
            'material_lot_id' => $balance->material_lot_id, 'cost_source_type' => 'production_return_original_cost',
            'source_type' => 'mfg_material_return_disposition', 'source_id' => $disposition->id, 'source_item_id' => $line->id,
            'remark' => '不良退料报废（退料单行 #'.$line->id.'）',
        ]);
        if ($serial) {
            $serial->update(['serial_status' => 'scrapped', 'outbound_at' => now()]);
            $this->defectSerialEvent($serial, 'production_defect_scrapped', 'scrapped', $disposition, $workOrder, $operatorId);
        }
        InventoryPostingLog::create([
            'source_type' => 'mfg_material_return_disposition', 'source_id' => $disposition->id, 'source_no' => $disposition->document_no,
            'transaction_type' => 'production_defect_scrap_outbound', 'transaction_id' => $transaction->id,
            'posting_status' => 'posted', 'message' => '不良退料报废出库成功', 'posted_by' => $operatorId, 'posted_at' => now(),
        ]);
        $disposition->update(['inventory_transaction_id' => $transaction->id, 'cost_amount' => bcsub('0', (string) $item->cost_amount, 4)]);
        return $transaction;
    }

    /** 冻结/解冻不良数量：库存行和库位汇总同步增减，可用数量随之重算。 */
    private function changeDefective(int $itemId, int $warehouseId, int $locationId, string $batchNo, float $change): void
    {
        $this->kernel->changeStatusQuantity(['item_id' => $itemId, 'warehouse_id' => $warehouseId, 'location_id' => $locationId, 'batch_no' => $batchNo],
            'quantity_defective', $change, 'disposition', '库存不良数量不足，可能已被其他处置使用，请刷新后重试。');
    }

    private function defectSerialEvent(InventorySerial $serial, string $type, string $to, \App\Models\Erp\MfgMaterialReturnDisposition $disposition, \App\Models\Erp\MfgWorkOrder $workOrder, ?int $operatorId): void
    {
        InventorySerialEvent::create([
            'inventory_serial_id' => $serial->id, 'event_type' => $type, 'document_type' => 'mfg_material_return_disposition',
            'document_id' => $disposition->id, 'document_no' => $disposition->document_no, 'from_status' => 'quality_hold', 'to_status' => $to,
            'warehouse_id' => $serial->warehouse_id, 'location_id' => $serial->location_id, 'batch_no' => $serial->batch_no, 'operator_id' => $operatorId,
            'event_payload' => ['work_order_no' => $workOrder->work_order_no, 'remark' => $disposition->remark], 'occurred_at' => now(),
        ]);
    }

    /** 开料整根／整张领入：只接受已锁定批次保存的真实来源，不开放普通数量接口扣板。 */
    public function postManufacturingCuttingIssue(\App\Models\Erp\MfgCuttingBatch $batch, ?\App\Models\Erp\MfgWorkOrder $workOrder, ?int $operatorId = null): array
    {
        return DB::transaction(function () use ($batch, $workOrder, $operatorId) {
            $batch = \App\Models\Erp\MfgCuttingBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ((int) $batch->work_order_id !== (int) $workOrder?->id || $batch->status !== 'issued' || $batch->inventory_issue_transaction_id) {
                throw ValidationException::withMessages(['cutting' => '开料批次已领入或不属于当前工单。']);
            }
            $transaction = $this->kernel->begin([
                'transaction_type' => 'mfg_cutting_issue_outbound',
                'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'source_no' => $batch->batch_no,
                'posting_status' => 'posted', 'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId,
                'remark' => ($workOrder ? '工单 '.$workOrder->work_order_no : '集中开料 '.$batch->batch_no).' 开料领入',
            ]);
            $lines = [];
            foreach ($batch->input_lines as $input) {
                $balance = InventoryBalance::query()->lockForUpdate()->findOrFail($input['inventory_balance_id']);
                $item = Item::query()->lockForUpdate()->findOrFail($input['item_id']);
                $qty = CuttingDecimal::value($input['qty']);
                // 旧批次的 qty 已是当时库存单位，缺快照时不能按当前主档重新换算。
                $inventoryQty = CuttingDecimal::value($input['inventory_qty'] ?? $input['qty']);
                if (bccomp($inventoryQty, bcadd($inventoryQty, '0', 4), 8) !== 0)
                    throw ValidationException::withMessages(['sources' => '领入面积或长度无法按库存四位小数无损保存，请核对真实尺寸。']);
                $validBalance = $this->availability->outboundBalanceQuery([(int) $item->id])->where('erp_inventory_balances.id', $balance->id)->exists();
                $available = bcsub(bcsub(bcsub((string) $balance->quantity_on_hand, (string) $balance->quantity_locked, 8), (string) $balance->quantity_defective, 8), (string) $balance->quantity_pending, 8);
                if (bccomp($available, (string) $balance->quantity_available, 8) > 0) $available = (string) $balance->quantity_available;
                $available = bcsub($available, sprintf('%.4F', \App\Services\Erp\Manufacturing\MaterialDeliveryService::holds()['balances'][(int) $balance->id] ?? 0), 8);
                $lot = $balance->material_lot_id ? DB::table('erp_material_lots')->where('id', $balance->material_lot_id)->lockForUpdate()->first() : null;
                if (! $validBalance || (int) $balance->item_id !== (int) $item->id || (int) $balance->unit_id !== (int) $input['unit_id'] || bccomp($available, $inventoryQty, 8) < 0
                    || ($balance->material_lot_id && ! $lot)
                    || ($lot && ((int) $lot->item_id !== (int) $item->id || $lot->configuration_id || $lot->stage_id || ! in_array($lot->material_form, ['FULL_STOCK', 'STANDARD_LENGTH', 'REMNANT'], true)))) {
                    throw ValidationException::withMessages(['sources' => '所选开料来源不可用或数量已变化，请重新选料。']);
                }
                $physical = null;
                if ($item->materialManagementMode() === 'physical') {
                    $physical = $this->physicalMaterials->assertWarehousePhysical((int) ($input['physical_material_id'] ?? 0), (int) $item->id, (int) $balance->id);
                    $this->physicalMaterials->assertPhysicalNotInOpenDocument((int) $physical->id);
                    if (bccomp($qty, '1', 8) !== 0 || bccomp((string) $physical->total_cost, (string) $input['cost_amount'], 4) !== 0
                        || (isset($input['inventory_qty']) && bccomp($inventoryQty, $this->physicalMaterials->cuttingInventoryQuantity($item, $physical, $balance), 8) !== 0)) {
                        throw ValidationException::withMessages(['sources' => '开料实物身份、整张／整根数量或来源成本不一致。']);
                    }
                    $cost = (string) $physical->total_cost;
                } else {
                    if ($input['physical_material_id'] ?? null) throw ValidationException::withMessages(['sources' => '普通管材来源不能冒用板材实物身份。']);
                    if ($item->serialTrackingMode() !== 'none') throw ValidationException::withMessages(['sources' => '按序列号管理的原料须先绑定具体序列号，当前开料入口不能按普通数量耗用。']);
                    $whole = in_array($input['unit_kind'], ['sheet', 'root'], true);
                    $measured = isset($input['inventory_qty']) && in_array($input['inventory_unit_kind'] ?? null, ['m2', 'm'], true);
                    if (($whole && bccomp($qty, '1', 8) !== 0)
                        || ((! $whole || ! $measured) && bccomp($inventoryQty, $qty, 8) !== 0)
                        || ($measured && bccomp($inventoryQty, CuttingQuantityCalculator::inventoryFromMeasure((string) $input['input_measure'], $input), 8) !== 0))
                        throw ValidationException::withMessages(['sources' => '领用量与本批冻结的库存数量或实际面积、长度不一致。']);
                    $cost = CuttingDecimal::share((string) $balance->inventory_value, (string) $balance->quantity_on_hand, $inventoryQty);
                    if (bccomp($cost, (string) $input['cost_amount'], 4) !== 0) throw ValidationException::withMessages(['sources' => '开料来源成本已变化，请重新确认。']);
                }
                $fact = $this->kernel->apply($transaction, [
                    'item_id' => $item->id, 'warehouse_id' => $balance->warehouse_id, 'location_id' => $balance->location_id,
                    'batch_no' => $balance->batch_no, 'unit_id' => $balance->unit_id, 'material_lot_id' => $balance->material_lot_id,
                    'change_qty' => bcsub('0', $inventoryQty, 8), 'cost_amount' => bcsub('0', $cost, 4),
                    'unit_cost' => bcdiv($cost, $inventoryQty, 8), 'cost_source_type' => $physical ? 'mfg_cutting_physical_total' : 'mfg_cutting_average',
                    'physical_operation' => $physical ? 'mfg_cutting_issue' : null, 'physical_material_id' => $physical?->id,
                    'cutting_source_key' => $input['source_key'], 'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id,
                    'remark' => '开料来源 '.$input['source_key'],
                ]);
                $lines[$input['source_key']] = ['transaction_item_id' => (int) $fact->id, 'cost_amount' => bcsub('0', (string) $fact->cost_amount, 4)];
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'source_no' => $batch->batch_no,
                'transaction_type' => $transaction->transaction_type, 'transaction_id' => $transaction->id,
                'posting_status' => 'posted', 'message' => '开料原料领入成功', 'posted_by' => $operatorId, 'posted_at' => now(),
            ]);
            $batch->update(['inventory_issue_transaction_id' => $transaction->id]);
            return ['transaction' => $transaction, 'lines' => $lines];
        }, 5);
    }

    /** 只退回人工确认的真实余料；净耗留在制造成本，禁止把整张／整根成本再记一次。 */
    public function postManufacturingCuttingSettlement(\App\Models\Erp\MfgCuttingBatch $batch, ?\App\Models\Erp\MfgWorkOrder $workOrder, ?int $operatorId = null): array
    {
        return DB::transaction(function () use ($batch, $workOrder, $operatorId) {
            $batch = \App\Models\Erp\MfgCuttingBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ((int) $batch->work_order_id !== (int) $workOrder?->id || $batch->status !== 'awaiting_confirm'
                || ! $batch->inventory_issue_transaction_id || $batch->inventory_return_transaction_id) {
                throw ValidationException::withMessages(['cutting' => '这张开料批次不能再次结算。']);
            }
            $positive = collect($batch->remnants)->filter(fn ($row) => bccomp((string) $row['measure_qty'], '0', 12) > 0);
            if (! $batch->settlement_key || ! $batch->remnants || count($batch->remnants) !== count($batch->input_lines)
                || ! collect($batch->remnants)->every(fn ($line) => ! empty($line['self_recorded']) && ! empty($line['recorded_by_legacy_id']))) {
                throw ValidationException::withMessages(['cutting' => '请下料人逐一核对真实来源和实际余料后登记结算。']);
            }
            if ($positive->isEmpty()) return ['transaction' => null, 'lines' => []];
            $transaction = $this->kernel->begin([
                'transaction_type' => 'mfg_cutting_remnant_inbound',
                'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'source_no' => $batch->batch_no,
                'posting_status' => 'posted', 'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId, 'posted_at' => now(), 'created_by' => $operatorId,
                'remark' => ($workOrder ? '工单 '.$workOrder->work_order_no : '集中开料 '.$batch->batch_no).' 开料余料入库',
            ]);
            $inputs = collect($batch->input_lines)->keyBy('source_key');
            $lines = [];
            foreach ($positive as $index => $remnant) {
                $input = $inputs->get($remnant['source_key']);
                if (! $input) throw ValidationException::withMessages(['remnants' => '余料缺少真实开料来源。']);
                $item = Item::query()->lockForUpdate()->findOrFail($input['item_id']);
                $uncut = ! empty($remnant['uncut_return']) && bccomp((string) $remnant['measure_qty'], (string) $input['input_measure'], 12) === 0
                    && bccomp((string) $remnant['consumed_measure'], '0', 12) === 0;
                // 全退沿原批次和原实物回库，不能把未切整板变成一个新的余料身份。
                $lotId = $uncut ? ($input['material_lot_id'] ?: null) : DB::table('erp_material_lots')->insertGetId([
                    'lot_no' => app(DocumentNumberService::class)->next('material_lot', 'ML'), 'item_id' => $item->id,
                    'material_form' => 'REMNANT', 'cut_length_mm' => $input['mode'] === 'length' ? bcmul($remnant['measure_qty'], '1000', 2) : null,
                    'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'parent_lot_id' => $input['material_lot_id'] ?: null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $inventoryKind = $input['inventory_unit_kind'] ?? $input['unit_kind'];
                $qty = CuttingQuantityCalculator::remnantInventoryQuantity($input, $remnant);
                $batchNo = $uncut ? $input['batch_no'] : $batch->batch_no.'-R'.($index + 1);
                $fact = $this->kernel->apply($transaction, [
                    'item_id' => $item->id, 'warehouse_id' => $remnant['warehouse_id'], 'location_id' => $remnant['location_id'],
                    'batch_no' => $batchNo, 'unit_id' => $input['unit_id'], 'material_lot_id' => $lotId,
                    'change_qty' => $qty, 'cost_amount' => $remnant['cost_amount'], 'unit_cost' => bcdiv($remnant['cost_amount'], $qty, 8),
                    'cost_source_type' => 'mfg_cutting_remnant', 'physical_operation' => $input['physical_material_id'] ? 'mfg_cutting_remnant' : null,
                    'physical_material_id' => $input['physical_material_id'], 'cutting_source_key' => $input['source_key'],
                    'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'remark' => '开料余料来源 '.$input['source_key'],
                ]);
                $balance = InventoryBalance::query()->where('item_id', $item->id)->where('warehouse_id', $remnant['warehouse_id'])
                    ->where('location_id', $remnant['location_id'])->where('batch_no', $batchNo)->lockForUpdate()->firstOrFail();
                $physicalId = null;
                if ($input['physical_material_id']) {
                    $physicalId = $this->physicalMaterials->createManufacturingRemnant($batch, $input, $remnant, $balance, $fact, $operatorId ?? 0);
                }
                $lines[$input['source_key']] = ['transaction_item_id' => (int) $fact->id, 'inventory_balance_id' => (int) $balance->id,
                    'material_lot_id' => $lotId, 'batch_no' => $batchNo, 'physical_material_id' => $physicalId, 'qty' => $qty,
                    'inventory_qty' => $qty, 'inventory_unit_kind' => $inventoryKind, 'uncut_return' => $uncut,
                    'unit_name' => $input['inventory_unit_name'] ?? $input['unit_name'] ?? null,
                    'unit_code' => $input['inventory_unit_code'] ?? $input['unit_code'] ?? null];
            }
            InventoryPostingLog::create([
                'source_type' => 'mfg_cutting_batch', 'source_id' => $batch->id, 'source_no' => $batch->batch_no,
                'transaction_type' => $transaction->transaction_type, 'transaction_id' => $transaction->id,
                'posting_status' => 'posted', 'message' => '开料余料入库成功', 'posted_by' => $operatorId, 'posted_at' => now(),
            ]);
            $batch->update(['inventory_return_transaction_id' => $transaction->id]);
            return ['transaction' => $transaction, 'lines' => $lines];
        }, 5);
    }
}
