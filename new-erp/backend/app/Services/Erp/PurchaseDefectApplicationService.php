<?php

namespace App\Services\Erp;

use App\Services\Erp\Inventory\PurchaseInventoryPosting;
use App\Services\Erp\Notification\ErpNotificationService;
use App\Models\Erp\ApprovalTask;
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
    // 沿用已授权的处置权限。独立审批权限仅在角色实际获授时生效，不为此创建角色或流程。
    public const APPROVAL_PERMISSIONS = ['purchase.quality.approve', 'purchase.quality.handle'];
    private const APPROVAL_CATEGORY = 'purchase_defect_approval';
    private const APPROVAL_OBJECT = 'PURCHASE_DEFECT_HANDLING';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly PurchaseReturnApplicationService $returns,
        private readonly PurchaseReceiptSettlementService $settlements,
        private readonly PurchaseSettlementSourceApplicationService $settlementSources,
        private readonly PurchaseExchangeApplicationService $exchanges,
        private readonly PurchaseFinancialFactService $finance,
        private readonly ErpNotificationService $notifications,
        private readonly ApprovalTriggerEngine $triggers,
    ) {
    }

    public static function approvalSummary(array $permissions, bool $super): ?array
    {
        if (!$super && (!in_array('purchase.quality.view', $permissions, true)
            || !array_intersect(self::APPROVAL_PERMISSIONS, $permissions))) return null;

        $pending = PurchaseDefectHandling::query()->pendingApproval()
            ->whereHas('receipt', fn ($receipt) => $receipt->where('confirm_status', 'confirmed'))
            // 工作台已按审批任务计数，旧入口只统计仍由采购直接审批的处置单。
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('erp_approval_tasks')
                ->where('business_object_code', self::APPROVAL_OBJECT)->where('task_status', 'PENDING')
                ->whereColumn('business_id', 'erp_purchase_defect_handlings.id'))
            ->selectRaw('COUNT(*) AS total, MIN(id) AS first_id')->first();

        return [
            'total' => (int) $pending->total,
            'single_id' => (int) $pending->total === 1 ? (int) $pending->first_id : null,
        ];
    }

    private function notifyApproval(PurchaseDefectHandling $handling, PurchaseReceipt $receipt): void
    {
        // 通知服务的权限数组取并集。收件人必须同时能进处置页、能审批，不能只凭通用审核权限收到采购单据。
        $recipients = array_intersect(
            $this->notifications->resolveRecipientIdsByPermissions(['purchase.quality.view']),
            $this->notifications->resolveRecipientIdsByPermissions(self::APPROVAL_PERMISSIONS)
        );
        $method = $handling->handling_method === 'concession' ? '让步接收' : '报废';
        $this->notifications->notifyUsers($recipients, [
            'event_group_key' => self::APPROVAL_CATEGORY.':'.$handling->id,
            'category' => self::APPROVAL_CATEGORY,
            'title' => "不合格品{$method}待审批",
            'content' => "到货单 {$receipt->receipt_no} 的{$method}申请待审批",
            'business_type' => 'purchase_defect_handling',
            'business_id' => $handling->id,
            'business_no' => $handling->business_doc_no,
            'target_route' => '/purchase/defects?handling_id='.$handling->id,
            'action_label' => '去审批',
        ]);
    }

    public function create(array $data, ?int $operatorId, ?string $operatorName, ?object $operatorUser = null): PurchaseDefectHandling
    {
        return DB::transaction(function () use ($data, $operatorId, $operatorName, $operatorUser): PurchaseDefectHandling {
            abort_unless($operatorId > 0, 401, '未登录或登录已过期。');
            $command = $this->beginCommand($data, $operatorId);
            if ($command instanceof PurchaseDefectHandling) return $command;
            unset($data['client_command_id']);

            // 先按原始请求重放已有命令，避免字典后来停用导致重试失败。新单与日志都保留采购端中文名称。
            $party = app(SystemSettingService::class)->qualityResponsiblePartyLabel($data['responsible_party'] ?? null, true);
            if ($party === null) {
                throw ValidationException::withMessages(['responsible_party' => '请选择已启用的质检责任方。']);
            }
            $data['responsible_party'] = $party;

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
            $task = null;
            if (in_array($step, PurchaseDefectHandling::APPROVAL_STEPS, true)) {
                // created_by 是显示名，不能用它反查账号。命中流程后仅由审核中心通知当前节点。
                $initiator = $operatorUser ?? DB::table('erp_legacy_admin_users')->where('legacy_id', $operatorId)->first();
                if (!$initiator || (int) $initiator->legacy_id !== $operatorId) {
                    throw ValidationException::withMessages(['initiator' => '不合格品处置缺少有效发起人，不能启动审核。']);
                }
                $method = $handling->handling_method === 'concession' ? '让步接收' : '报废';
                $task = $this->triggers->submitIfRegistered(
                    self::APPROVAL_OBJECT, (int) $handling->id, $initiator,
                    "采购不合格品{$method} {$handling->handling_no}", 'submit_approval',
                    ['business_no' => $handling->handling_no, 'source_route' => '/purchase/defects?handling_id='.$handling->id],
                );
                if (!$task) $this->notifyApproval($handling, $receipt);
            }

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
            if ($task) {
                // 处置权限不等于审核详情权限，命令重放和首提仅返回任务摘要。
                $task->setAttribute('current_node_name', $task->nodes->firstWhere('node_status', 'PENDING')?->node_name);
                $result->setAttribute('approval_task', $task->setVisible([
                    'id', 'task_no', 'task_status', 'current_node_name', 'business_object_code', 'business_id',
                ]));
            }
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
            }
            if ($handling->business_doc_type === 'purchase_return' || isset($result['approval_task'])) {
                $handling->setAttribute('approval_task', $result['approval_task'] ?? null);
            }
            return $handling;
        }
    }

    public function action(int $id, string $action, array $payload, ?string $operatorName, ?int $operatorId = null): PurchaseDefectHandling
    {
        return DB::transaction(function () use ($id, $action, $payload, $operatorName, $operatorId): PurchaseDefectHandling {
            $handling = $this->lockHandling($id);
            if (in_array($action, ['approve_concession', 'approve_scrap'], true)) {
                $this->assertDefectApprovalOwner($id);
            }
            $this->applyAction($handling, $action, $payload, $operatorName, $operatorId);
            return $this->load($handling);
        }, 5);
    }

    private function assertDefectApprovalOwner(int $id): void
    {
        if (ApprovalTask::query()->where('business_object_code', self::APPROVAL_OBJECT)
            ->where('business_id', $id)->where('task_status', 'PENDING')->exists()) {
            throw ValidationException::withMessages([
                'approval_task' => '该不合格品处置单已进入审核中心，请在审核工作台处理，不能从不合格品页面绕过流程直接审批。',
            ]);
        }
    }

    public function approveFromApproval(int $id, string $operatorName, ?ApprovalTask $task = null, ?string $comment = null): array
    {
        return $this->decideFromApproval($id, $operatorName, $task, $comment, true);
    }

    public function rejectFromApproval(int $id, string $operatorName, ?ApprovalTask $task = null, ?string $comment = null): array
    {
        return $this->decideFromApproval($id, $operatorName, $task, $comment, false);
    }

    private function decideFromApproval(int $id, string $operatorName, ?ApprovalTask $task, ?string $comment, bool $approved): array
    {
        return DB::transaction(function () use ($id, $operatorName, $task, $comment, $approved): array {
            $handling = $this->lockHandling($id);
            if ($task && ($task->business_object_code !== self::APPROVAL_OBJECT || (int) $task->business_id !== $id || $task->task_status !== 'PENDING')) {
                throw ValidationException::withMessages(['approval_task' => '审核任务与当前不合格品处置单不匹配。']);
            }
            $from = (string) $handling->current_step;
            $method = match ($from) {
                'concession_pending_approval' => 'concession',
                'scrap_pending_approval' => 'scrap',
                default => throw ValidationException::withMessages(['action' => '只有待审批的让步接收或报废处置单可以审核。']),
            };

            // 自动节点或失败重试可能代为执行，结算和库存仍要记录实际决策人。
            $decision = $task?->latestDecisionForResult($approved ? 'approved' : 'rejected');
            $operatorName = $decision?->approver_name ?: $operatorName;
            $comment = trim((string) ($decision?->comment ?? $comment));
            $payload = $task ? ['approval_task_id' => $task->id, 'task_no' => $task->task_no] : [];
            if ($approved) {
                if ($comment !== '') $payload['result_description'] = $comment;
                $this->applyAction($handling, 'approve_'.$method, $payload, $operatorName, $decision?->approver_id);
            } else {
                $this->assertStep($handling, $method, $from);
                // 驳回仅取消本次占用，原始不合格量不变，quantityFacts 会自动释放可处置余量。
                $payload['result_description'] = $comment ?: '审批已驳回';
                $handling->update([
                    'handling_status' => 'cancelled', 'current_step' => $method.'_rejected',
                    'result_description' => $payload['result_description'], 'completed_at' => now(), 'updated_by' => $operatorName,
                ]);
                $this->finishAction($handling, 'reject_'.$method, $from, $payload, $operatorName, $decision?->approver_id);
            }

            return $handling->only(['id', 'handling_no', 'handling_status', 'current_step', 'result_description']);
        }, 5);
    }

    private function lockHandling(int $id): PurchaseDefectHandling
    {
        // 两个入口先锁同一到货单，再锁处置单、明细和占用，避免并发转合格各自按旧快照重算结算。
        $receipt = PurchaseReceipt::query()
            ->where('id', PurchaseDefectHandling::query()->select('receipt_id')->whereKey($id))
            ->lockForUpdate()->firstOrFail();
        $handling = PurchaseDefectHandling::query()->where('receipt_id', $receipt->id)->lockForUpdate()->findOrFail($id);
        return $handling->setRelation('receiptItem', $this->lockLine($receipt, (int) $handling->receipt_item_id));
    }

    private function applyAction(PurchaseDefectHandling $handling, string $action, array $payload, ?string $operatorName, ?int $operatorId): void
    {
        $this->assertAvailable($handling->receiptItem, (float) $handling->handling_qty, (int) $handling->id);
        $from = (string) $handling->current_step;
        match ($action) {
            'approve_concession' => $this->approveConcession($handling, $payload, $operatorName),
            'start_repair' => $this->startRepair($handling, $operatorName),
            'complete_repair' => $this->completeRepair($handling, $payload, $operatorName),
            'approve_scrap' => $this->approveScrap($handling, $operatorName),
            'confirm_scrap' => $this->confirmScrap($handling, $payload, $operatorName),
            default => throw ValidationException::withMessages(['action' => '未知或当前阶段未开放的处理动作。']),
        };
        $this->finishAction($handling, $action, $from, $payload, $operatorName, $operatorId);
    }

    private function finishAction(PurchaseDefectHandling $handling, string $action, string $from, array $payload, ?string $operatorName, ?int $operatorId): void
    {
        $line = $handling->receiptItem;
        $this->log($handling, $action, $from, $handling->current_step, $operatorName,
            $payload['result_description'] ?? $this->actionContent($action), $payload);
        $this->settlements->refresh($handling->receipt_id);
        $this->settlementSources->syncReceipt($handling->receipt_id, $operatorId, $operatorName);
        // 混合到货即使表头已过账，非库存行也只更新结算，绝不进入库存补入库。
        if ($line->is_stock_item_snapshot && $line->receipt->stock_post_status === 'posted'
            && in_array($handling->current_step, ['concession_completed', 'repair_completed'], true)) {
            app(PurchaseInventoryPosting::class)->postPurchaseReceiptQualityRelease((int) $handling->receipt_item_id, $operatorId, $handling);
        }

        // 审批、结算和可能的补入库全部成功才消警。报废转实物确认时审批待办已结束。
        if (in_array($from, PurchaseDefectHandling::APPROVAL_STEPS, true)) {
            $this->notifications->resolveByBusiness('purchase_defect_handling', $handling->id, [self::APPROVAL_CATEGORY]);
        }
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
            'concession' => ['processing', 'concession_pending_approval', 'concession_acceptance', 'PDC'],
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
