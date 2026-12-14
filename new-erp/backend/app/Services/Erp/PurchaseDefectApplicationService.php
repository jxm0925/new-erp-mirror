<?php

namespace App\Services\Erp;

use App\Services\Erp\Inventory\PurchaseInventoryPosting;
use App\Models\Erp\PurchaseDefectHandling;
use App\Models\Erp\PurchaseDefectHandlingLog;
use App\Models\Erp\PurchaseLog;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseDefectApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly PurchaseReturnApplicationService $returns,
        private readonly PurchaseReceiptSettlementService $settlements,
        private readonly PurchaseSettlementSourceApplicationService $settlementSources,
        private readonly PurchaseExchangeApplicationService $exchanges,
        private readonly PurchaseFinancialFactService $finance,
    ) {
    }

    public function create(array $data, ?int $operatorId, ?string $operatorName): PurchaseDefectHandling
    {
        return DB::transaction(function () use ($data, $operatorId, $operatorName): PurchaseDefectHandling {
            abort_unless($operatorId > 0, 401, '未登录或登录已过期。');
            $command = $this->beginCommand($data, $operatorId);
            if ($command instanceof PurchaseDefectHandling) return $command;
            unset($data['client_command_id']);

            $receipt = PurchaseReceipt::query()
                ->where('id', PurchaseReceiptItem::query()->select('receipt_id')->whereKey($data['receipt_item_id']))
                ->lockForUpdate()->firstOrFail();
            $line = $this->lockLine($receipt, (int) $data['receipt_item_id']);
            $quantity = (float) $data['handling_qty'];
            $this->assertAvailable($line, $quantity);
            if ($line->is_stock_item_snapshot && in_array($data['handling_method'], ['concession', 'repair'], true)
                && $receipt->stock_post_status === 'posted'
                && PurchaseReceiptPostingEligibilityService::requiresQualityClosedBeforePosting($line->item)) {
                throw ValidationException::withMessages(['handling_method' => '序列号或实物管理物料的到货单已过账，让步接收或返修请走库存质量处理。']);
            }

            [$status, $step, $docType, $prefix] = $this->initialState($data['handling_method']);
            $amountFacts = $this->finance->proportionalFacts($line, $quantity);
            $handling = PurchaseDefectHandling::create([
                'handling_no' => $this->numbers->next('purchase_defect_handling', 'PDH'),
                'receipt_id' => $receipt->id,
                'receipt_item_id' => $line->id,
                'item_id' => $line->item_id,
                'supplier_id' => $receipt->supplier_id,
                'handling_method' => $data['handling_method'],
                'handling_qty' => $quantity,
                'amount_excl_tax' => $amountFacts['return_amount_excl_tax'],
                'tax_amount' => $amountFacts['return_tax_amount'],
                'amount_incl_tax' => $amountFacts['return_amount_incl_tax'],
                'settlement_effect_type' => in_array($data['handling_method'], ['return_supplier', 'scrap'], true)
                    ? 'REFUSE_PAY'
                    : 'PENDING',
                'finance_fact_status' => $amountFacts['finance_fact_status'],
                'handling_status' => $status,
                'current_step' => $step,
                'business_doc_type' => $docType,
                'business_doc_no' => $prefix ? $this->numbers->next('purchase_defect_'.$data['handling_method'], $prefix) : null,
                'defect_reason' => $data['defect_reason'],
                'defect_description' => $data['defect_description'] ?? null,
                'responsible_party' => $data['responsible_party'],
                'remark' => $data['remark'] ?? null,
                'created_by' => $operatorName ?: '系统',
                'updated_by' => $operatorName ?: '系统',
            ]);

            $this->log($handling, 'create', null, $step, $operatorName, '创建不合格品处理单，等待后续业务动作。', $data);

            if ($handling->handling_method === 'return_supplier') {
                $purchaseReturn = $this->returns->createRejectedFromDefect($line, $handling, $quantity, $operatorId, $operatorName);
                $returnStep = $purchaseReturn->return_status === 'pending_outbound' ? 'return_pending_outbound' : 'return_pending_approval';
                $handling->update([
                    'business_doc_type' => 'purchase_return',
                    'business_doc_no' => $purchaseReturn->return_no,
                    'current_step' => $returnStep,
                ]);
                $this->log($handling, 'create_return', $step, $returnStep, $operatorName,
                    $purchaseReturn->return_status === 'pending_outbound' ? '采购退货单已通过，等待退回供应商。' : '已生成采购退货单，等待审核。', ['purchase_return_id' => $purchaseReturn->id]);
            }

            if ($handling->handling_method === 'exchange') {
                $exchange = $this->exchanges->createFromDefect($handling, $operatorName);
                $handling = $handling->fresh();
                $this->log($handling, 'create_exchange_order', $step, 'exchange_pending_original_return', $operatorName,
                    '已生成正式采购换货单，等待登记原货退回。', ['purchase_exchange_order_id' => $exchange->id]);
            }

            $result = $this->load($handling);
            if (isset($purchaseReturn)) {
                $result->setAttribute('purchase_return_status', $purchaseReturn->return_status);
                $result->setAttribute('approval_task', $purchaseReturn->getAttribute('approval_task'));
            }
            // 建单、关联退换货、两类日志与命令结果必须同时提交，重放不再写任何业务记录。
            PurchaseLog::create([
                'target_type' => 'purchase_receipt', 'target_id' => $receipt->id, 'action' => 'defect_handling',
                'content' => "不合格品处理 {$handling->handling_no}", 'operator' => $operatorName ?: '系统任务',
            ]);
            DB::table('erp_warehouse_commands')->where('id', $command)->update([
                'aggregate_id' => $handling->id, 'status' => 'SUCCEEDED', 'updated_at' => now(),
                'response' => json_encode($result->only(['handling_no', 'purchase_return_status', 'approval_task']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            return $result;
        }, 5);
    }

    /** 先占唯一键再锁到货单。并发重试等待首事务提交；若首事务回滚，重试可重新占键。 */
    private function beginCommand(array $data, int $operatorId): int|PurchaseDefectHandling
    {
        $action = 'purchase.defect.create';
        $key = $action.':'.$operatorId.':'.hash('sha256', $data['client_command_id']);
        unset($data['client_command_id']);
        $data['receipt_item_id'] = (int) $data['receipt_item_id'];
        $data['handling_qty'] = number_format((float) $data['handling_qty'], 4, '.', '');
        ksort($data);
        $payload = json_encode(array_filter($data, fn ($value) => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $payload);
        try {
            return DB::table('erp_warehouse_commands')->insertGetId([
                'client_command_id' => $key, 'action' => $action, 'actor_legacy_id' => $operatorId, 'aggregate_id' => 0,
                'request_hash' => $hash, 'request_payload' => $payload, 'status' => 'PROCESSING', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $error) {
            $row = DB::table('erp_warehouse_commands')->where('client_command_id', $key)->sharedLock()->first();
            if (!$row) throw $error;
            abort_unless($row->action === $action && (int) $row->actor_legacy_id === $operatorId && hash_equals($row->request_hash, $hash),
                409, '本次请求已用于其他处置参数，请核对原处理单或按原参数重试。');
            abort_unless($row->status === 'SUCCEEDED', 409, '本次处置正在处理，请稍后按原参数重试。');
            $result = json_decode($row->response, true, 512, JSON_THROW_ON_ERROR);
            $handling = PurchaseDefectHandling::query()->where('handling_no', $result['handling_no'])
                ->where('receipt_item_id', $data['receipt_item_id'])->sharedLock()->find($row->aggregate_id);
            abort_unless($handling, 409, '原处理单已无法读取，请核对原单，未重复创建。');
            $handling = $this->load($handling);
            if ($handling->business_doc_type === 'purchase_return') {
                $handling->setAttribute('purchase_return_status', $result['purchase_return_status']);
                $handling->setAttribute('approval_task', $result['approval_task']);
            }
            return $handling;
        }
    }

    public function action(int $id, string $action, array $payload, ?string $operatorName, ?int $operatorId = null): PurchaseDefectHandling
    {
        return DB::transaction(function () use ($id, $action, $payload, $operatorName, $operatorId): PurchaseDefectHandling {
            // 先锁同一到货单再读处置占用，防止两次转合格各自按旧快照重算整单结算。
            $receipt = PurchaseReceipt::query()
                ->where('id', PurchaseDefectHandling::query()->select('receipt_id')->whereKey($id))
                ->lockForUpdate()->firstOrFail();
            $handling = PurchaseDefectHandling::query()->where('receipt_id', $receipt->id)->lockForUpdate()->findOrFail($id);
            $line = $this->lockLine($receipt, (int) $handling->receipt_item_id);
            $handling->setRelation('receiptItem', $line);
            $this->assertAvailable($line, (float) $handling->handling_qty, $id);
            $from = (string) $handling->current_step;

            match ($action) {
                'approve_concession' => $this->approveConcession($handling, $payload, $operatorName),
                'start_repair' => $this->startRepair($handling, $operatorName),
                'complete_repair' => $this->completeRepair($handling, $payload, $operatorName),
                'approve_scrap' => $this->approveScrap($handling, $operatorName),
                'confirm_scrap' => $this->confirmScrap($handling, $payload, $operatorName),
                default => throw ValidationException::withMessages(['action' => '未知或当前阶段未开放的处理动作。']),
            };

            $handling->refresh();
            $this->log(
                $handling,
                $action,
                $from,
                $handling->current_step,
                $operatorName,
                $payload['result_description'] ?? $this->actionContent($action),
                $payload,
            );
            $this->settlements->refresh($handling->receipt_id);
            $this->settlementSources->syncReceipt($handling->receipt_id, $operatorId, $operatorName);
            // 混合到货即使表头已过账，非库存行也只更新结算，绝不进入库存补入库。
            if ($line->is_stock_item_snapshot && $receipt->stock_post_status === 'posted'
                && in_array($handling->current_step, ['concession_completed', 'repair_completed'], true)) {
                app(PurchaseInventoryPosting::class)->postPurchaseReceiptQualityRelease((int) $handling->receipt_item_id, $operatorId, $handling);
            }

            return $this->load($handling);
        }, 5);
    }

    private function approveConcession(PurchaseDefectHandling $handling, array $payload, ?string $operatorName): void
    {
        $this->assertStep($handling, 'concession', 'concession_pending_approval');
        $this->acceptIntoQualified($handling->receiptItem, (string) $handling->handling_qty);
        $this->complete($handling, 'concession_completed', $payload['result_description'] ?? '让步接收审批通过，处理数量已转为合格数量。', $operatorName);
        $handling->approved_at = now();
        $handling->save();
    }

    private function startRepair(PurchaseDefectHandling $handling, ?string $operatorName): void
    {
        $this->assertStep($handling, 'repair', 'repair_pending_start');
        $handling->update(['current_step' => 'repair_in_progress', 'started_at' => now(), 'updated_by' => $operatorName]);
    }

    private function completeRepair(PurchaseDefectHandling $handling, array $payload, ?string $operatorName): void
    {
        $this->assertStep($handling, 'repair', 'repair_in_progress');
        $result = trim((string) ($payload['result_description'] ?? ''));
        if ($result === '') throw ValidationException::withMessages(['result_description' => '返修完成必须填写返修结果和复检结论。']);
        $this->acceptIntoQualified($handling->receiptItem, (string) $handling->handling_qty);
        $this->complete($handling, 'repair_completed', $result, $operatorName);
    }

    private function approveScrap(PurchaseDefectHandling $handling, ?string $operatorName): void
    {
        $this->assertStep($handling, 'scrap', 'scrap_pending_approval');
        $handling->update(['current_step' => 'scrap_pending_confirmation', 'approved_at' => now(), 'updated_by' => $operatorName]);
    }

    private function confirmScrap(PurchaseDefectHandling $handling, array $payload, ?string $operatorName): void
    {
        $this->assertStep($handling, 'scrap', 'scrap_pending_confirmation');
        $result = trim((string) ($payload['result_description'] ?? ''));
        if ($result === '') throw ValidationException::withMessages(['result_description' => '报废执行完成必须填写实物处置结果。']);
        $this->complete($handling, 'scrap_completed', $result, $operatorName);
    }

    private function acceptIntoQualified(PurchaseReceiptItem $line, string $baseQuantity): void
    {
        $qualifiedBase = bcadd((string) $line->qualified_base_qty, $baseQuantity, 8);
        $unqualifiedBase = bcsub((string) $line->unqualified_base_qty, $baseQuantity, 8);
        if (bccomp($unqualifiedBase, '0', 8) < 0) $unqualifiedBase = '0';
        // 采购数量仅存四位，分次转合格时按初验不合格占比重算余额，避免 1 箱 3 件分三次只转出 0.9999 箱。
        if ($line->original_unqualified_qty !== null && (float) $line->original_unqualified_base_qty > 0) {
            $unqualified = bcadd(bcdiv(bcmul((string) $line->original_unqualified_qty, $unqualifiedBase, 16),
                (string) $line->original_unqualified_base_qty, 8), '0.00005', 4);
            $qualified = bcsub((string) $line->receipt_qty, $unqualified, 4);
        } else {
            // 早期未冻结初验的行按实际到货换算，不能把采购件数直接充作基本数量。
            $actualBase = (float) ($line->actual_base_qty ?? $line->original_received_base_qty ?? $line->standard_base_qty);
            $purchaseQuantity = $actualBase > 0
                ? (float) $baseQuantity * (float) $line->receipt_qty / $actualBase
                : (float) $baseQuantity / ((float) $line->conversion_factor_snapshot ?: 1);
            $qualified = (float) $line->qualified_qty + $purchaseQuantity;
            $unqualified = max(0, (float) $line->unqualified_qty - $purchaseQuantity);
        }
        $line->update([
            'qualified_qty' => $qualified,
            'unqualified_qty' => $unqualified,
            'qualified_base_qty' => $qualifiedBase,
            'unqualified_base_qty' => $unqualifiedBase,
        ]);
        $line->receipt->update([
            'total_qualified_qty' => $line->receipt->items()->sum('qualified_qty'),
            'total_unqualified_qty' => $line->receipt->items()->sum('unqualified_qty'),
        ]);
    }

    private function complete(PurchaseDefectHandling $handling, string $step, string $result, ?string $operatorName): void
    {
        $handling->update([
            'handling_status' => 'completed',
            'current_step' => $step,
            'result_description' => $result,
            'handled_at' => now(),
            'completed_at' => now(),
            'updated_by' => $operatorName,
        ]);
    }

    private function lockLine(PurchaseReceipt $receipt, int $id): PurchaseReceiptItem
    {
        $line = $receipt->items()->with('item')->lockForUpdate()->findOrFail($id);
        $line->setRelation('receipt', $receipt);
        $line->setRelation('defectHandlings', $line->defectHandlings()->orderBy('id')->lockForUpdate()->get());
        return $line;
    }

    private function assertAvailable(PurchaseReceiptItem $line, float $quantity, ?int $executingId = null): void
    {
        $facts = self::quantityFacts($line, $executingId);
        if (!$facts['can_handle']) {
            throw ValidationException::withMessages(['receipt_item_id' => '到货尚未确认、状态不适用或该明细已无待处理的不合格数量，请刷新核对。']);
        }
        $remaining = $facts['remaining_qty'];
        if ($quantity > $remaining) {
            throw ValidationException::withMessages(['handling_qty' => "处理数量不能超过剩余不合格/待处理数量 {$remaining}。"]);
        }
    }

    /** 列表、创建与执行使用同一基本单位口径。执行已有单据时只免扣自身预占。 */
    public static function quantityFacts(PurchaseReceiptItem $line, ?int $executingId = null): array
    {
        $receiptQty = (string) ($line->actual_base_qty ?? $line->original_received_base_qty ?? $line->standard_base_qty);
        $qualified = (string) $line->qualified_base_qty;
        $unqualified = (string) $line->unqualified_base_qty;
        $pending = bcsub($receiptQty, bcadd($qualified, $unqualified, 8), 8);
        if (bccomp($pending, '0', 8) < 0) $pending = '0';
        $handled = $reserved = '0';
        foreach ($line->defectHandlings as $row) {
            if ($row->handling_status === 'cancelled' || $row->handling_method === 'pending') continue;
            $handled = bcadd($handled, (string) $row->handling_qty, 8);
            // 让步/返修完成已从当前不合格量中转出；退货、报废、换货仍在不合格量中，完成后也占量。
            if ((int) $row->id === $executingId || ($row->handling_status === 'completed'
                && in_array($row->handling_method, ['concession', 'repair'], true))) continue;
            $reserved = bcadd($reserved, (string) $row->handling_qty, 8);
        }
        $stock = $line->is_stock_item_snapshot;
        $available = $stock ? bcadd($unqualified, $pending, 8) : $unqualified;
        $remaining = max(0, (float) bcsub($available, $reserved, 8));
        $receipt = $line->receipt;
        $statusAllowed = in_array($receipt->stock_post_status, ['pending', 'posted'], true)
            || ($stock === false && $receipt->stock_post_status === 'not_required');

        return [
            'receipt_qty' => (float) $receiptQty,
            'qualified_qty' => (float) $qualified,
            'unqualified_qty' => (float) $unqualified,
            'pending_qty' => (float) $pending,
            'handled_qty' => (float) $handled,
            'remaining_qty' => $remaining,
            'is_stock_item_snapshot' => $stock,
            'can_handle' => $receipt->confirm_status === 'confirmed' && $statusAllowed && $remaining > 0,
        ];
    }

    private function initialState(string $method): array
    {
        return match ($method) {
            'return_supplier' => ['processing', 'return_creating_order', 'purchase_return', null],
            'exchange' => ['processing', 'exchange_pending_original_return', 'exchange_order', 'PEX'],
            'concession' => ['processing', 'concession_pending_approval', 'concession_acceptance', 'PAC'],
            'repair' => ['processing', 'repair_pending_start', 'repair_order', 'PRR'],
            'scrap' => ['processing', 'scrap_pending_approval', 'scrap_order', 'PSC'],
            default => ['pending', 'pending_decision', 'pending_decision', null],
        };
    }

    private function assertStep(PurchaseDefectHandling $handling, string $method, string $step): void
    {
        if ($handling->handling_status !== 'processing' || $handling->handling_method !== $method || $handling->current_step !== $step) {
            throw ValidationException::withMessages(['action' => '当前处理方式或状态不允许执行该操作，请刷新后重试。']);
        }
    }

    private function actionContent(string $action): string
    {
        return [
            'approve_concession' => '让步接收审批通过。',
            'start_repair' => '返修开始执行。',
            'approve_scrap' => '报废审批通过。',
            'confirm_exchange_return' => '原不合格品已退回，已生成替换品到货单。',
        ][$action] ?? '处理状态已更新。';
    }

    private function log(PurchaseDefectHandling $handling, string $action, ?string $from, ?string $to, ?string $operatorName, ?string $content, array $payload = []): void
    {
        PurchaseDefectHandlingLog::create([
            'handling_id' => $handling->id,
            'action' => $action,
            'from_step' => $from,
            'to_step' => $to,
            'operator_name' => $operatorName,
            'content' => $content,
            'payload' => $payload ?: null,
        ]);
    }

    private function load(PurchaseDefectHandling $handling): PurchaseDefectHandling
    {
        return $handling->fresh(['receipt', 'receiptItem.item', 'item', 'supplier', 'replacementReceipt.items', 'logs']);
    }
}
