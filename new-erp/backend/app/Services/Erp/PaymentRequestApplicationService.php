<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\ApprovalTask;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PaymentRequestApplicationService
{
    private const STATES = [
        'pay' => ['pending_pay'], 'return_fix' => ['pending_pay'], 'resubmit_fix' => ['need_fix'],
        'reject' => ['pending_pay', 'need_fix'], 'withdraw' => ['pending_approval', 'pending_pay', 'need_fix'],
        'invoice' => ['pending_pay', 'need_fix', 'paid', 'partial_refund', 'full_refund'],
        'refund' => ['paid', 'partial_refund'],
    ];

    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestForm $form,
        private readonly PaymentRequestWriter $writer,
        private readonly PaymentRequestLedgerService $ledger,
        private readonly PaymentRequestAttachmentService $files,
        private readonly ApprovalTriggerEngine $approvals,
        private readonly ApprovalTaskApplicationService $tasks,
    ) {}

    public function create(array $input, object $actor): int
    {
        return DB::transaction(function () use ($input, $actor) {
            $fields = $this->form->create($input, $actor);
            $fields += $this->ledger->snapshot($fields['currency'], $fields['amount'], today()->toDateString());
            // 仅 ERP 建单参与本地审批。钉钉申请只跟踪外部审批进度，不创建 ERP 审批任务。
            $fields['status'] = 'pending_approval';
            $id = $this->writer->insert($fields, $actor);
            $userId = (int) $actor->legacy_id;
            foreach (['voucher', 'pay_qrcode'] as $type) {
                $this->files->bind($id, $userId, $type, $input[$type.'_ids'] ?? []);
            }
            if ($fields['channel'] === 'reimburse') {
                $payload = $fields['payload_json'];
                $payload['payee'] = $this->files->snapshotPayee($id, $userId);
                DB::table('erp_payment_requests')->where('id', $id)->update(['payload_json' => PaymentRequestWriter::json($payload)]);
            }

            $fields['request_no'] = DB::table('erp_payment_requests')->where('id', $id)->value('request_no');
            $subject = mb_substr('付款申请 '.$fields['request_no'].' · '.$fields['title'], 0, 240);
            $task = $this->approvals->submitIfRegistered('PAYMENT_REQUEST', $id, $actor, $subject, 'submit_approval', [
                'business_no' => $fields['request_no'], 'source_route' => '/finance/payment-requests?request_id='.$id,
            ]);
            $createLog = DB::table('erp_payment_request_logs')->where('payment_request_id', $id)->where('action', 'create')
                ->whereNull('from_status')->where('to_status', 'pending_approval');
            if ($task === null) {
                // 未匹配流程时，主单和唯一建单日志均恢复原初始状态，不产生额外版本或虚假的审批轨迹。
                DB::table('erp_payment_requests')->where('id', $id)->update(['status' => 'pending_pay']);
                $createLog->update(['to_status' => 'pending_pay']);
            } elseif ($task->task_status === 'PENDING') {
                $this->writer->log($id, 'submit_approval', 'pending_approval', 'pending_approval', $actor,
                    '提交付款申请审批，任务号 '.$task->task_no, ['approval_task_id' => $task->id, 'task_no' => $task->task_no]);
            } else {
                // 同步流转已在回调中记录最终状态。只补齐建单时的任务关联，避免在完成后追加待审日志。
                $createLog->update([
                    'meta_json->approval_task_id' => $task->id,
                    'meta_json->task_no' => $task->task_no,
                    'meta_json->auto_completed' => true,
                ]);
            }

            return $id;
        }, 3);
    }

    public function approveFromApproval(int $id, string $operatorName, ?ApprovalTask $task = null, ?string $comment = null): array
    {
        return $this->completeApproval($id, true, $operatorName, $task, $comment);
    }

    public function rejectFromApproval(int $id, string $operatorName, ?ApprovalTask $task = null, ?string $comment = null): array
    {
        return $this->completeApproval($id, false, $operatorName, $task, $comment);
    }

    private function completeApproval(int $id, bool $approved, string $operatorName, ?ApprovalTask $task, ?string $comment): array
    {
        return DB::transaction(function () use ($id, $approved, $operatorName, $task, $comment) {
            $row = DB::table('erp_payment_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->source_type === 'erp' && $row->status === 'pending_approval',
                409, '付款申请已变更，无法继续审批。');
            abort_if($task && ($task->business_object_code !== 'PAYMENT_REQUEST'
                || (int) $task->business_id !== $id || $task->task_status !== 'PENDING'),
                422, '审批任务与付款申请不匹配。');

            // 末尾抄送节点或动作重试可能由系统执行，业务日志保留本轮实际决策人和原意见。
            $decision = $task?->latestDecisionForResult($approved ? 'approved' : 'rejected');
            $operatorName = mb_substr($decision?->approver_name ?: $operatorName, 0, 80);
            $operator = (object) ['legacy_id' => $decision?->approver_id, 'nickname' => $operatorName, 'username' => $operatorName];
            $reason = trim((string) ($decision?->comment ?? $comment));
            $changes = [
                'status' => $approved ? 'pending_pay' : 'rejected',
                'lock_version' => $row->lock_version + 1, 'updated_at' => now(),
            ];
            if (!$approved) {
                $reason = $reason ?: '审批已驳回';
                // 审批意见最多 2000 字，原单原因列限 500 字；完整意见同时保存在付款日志和审批决策。
                $changes += [
                    'reject_reason' => mb_substr($reason, 0, 500), 'rejected_by' => $operator->legacy_id,
                    'rejected_by_name' => $operatorName, 'rejected_at' => now(),
                ];
            }
            DB::table('erp_payment_requests')->where('id', $id)->update($changes);
            $this->writer->log($id, $approved ? 'approval_approve' : 'approval_reject', $row->status, $changes['status'],
                $operator, ($approved ? '付款申请审批通过' : '付款申请审批驳回').($reason !== '' ? '，'.$reason : ''),
                ['approval_task_id' => $task?->id, 'task_no' => $task?->task_no, 'lock_version' => $changes['lock_version']]);

            return ['id' => $id, 'request_no' => $row->request_no, 'status' => $changes['status'], 'lock_version' => $changes['lock_version']];
        });
    }

    public function change(int $id, string $action, array $input, object $actor): void
    {
        DB::transaction(function () use ($id, $action, $input, $actor) {
            // 所有动作先锁同一父单再检查版本。退款、换码和票据更新也要互斥，避免旧工作台支付已换码的单据。
            $row = $this->access->visible($actor, false)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 403, '申请不存在或无权操作。');
            if (in_array($action, ['withdraw', 'resubmit_fix'], true)) {
                abort_unless((int) $row->applicant_id === (int) $actor->legacy_id, 403, '仅申请人本人可操作。');
            }
            $version = Validator::make($input, ['lock_version' => 'required|integer|min:1'],
                ['lock_version.required' => '请提供单据版本号。'])->validate()['lock_version'];
            abort_if((int) $version !== (int) $row->lock_version, 409, '付款申请已更新，请刷新后重试。');
            abort_unless(in_array($row->status, self::STATES[$action], true), 409, '当前付款状态不允许此操作。');
            if ($action === 'withdraw' && $row->status === 'pending_approval') {
                abort_if($row->source_type === 'dingtalk', 409, '钉钉发起的申请请在钉钉中撤销，ERP 会自动实时同步');
                // 审批回调先锁任务后锁原单，撤回已锁原单，必须由任务服务以 NOWAIT 取消，冲突时整笔回滚。
                $this->tasks->cancelPendingForSourceChange('PAYMENT_REQUEST', $id, '申请人撤回付款申请', [
                    'operator_id' => $actor->legacy_id, 'operator_name' => PaymentRequestWriter::name($actor),
                ]);
            }

            [$changes, $content, $meta] = match ($action) {
                'pay' => $this->pay($row, $input, $actor),
                'return_fix' => $this->returnFix($row, $input),
                'resubmit_fix' => $this->resubmit($row, $input, $actor),
                'reject' => $this->reject($input, $actor),
                'withdraw' => [['status' => 'withdrawn', 'withdrawn_at' => now()], '申请人撤回付款申请', []],
                'invoice' => $this->invoice($row, $input, $actor),
                'refund' => $this->refund($row, $input, $actor),
            };
            $changes['lock_version'] = $row->lock_version + 1;
            $changes['updated_at'] = now();
            DB::table('erp_payment_requests')->where('id', $id)->update($changes);
            $this->writer->log($id, $action, $row->status, $changes['status'] ?? $row->status, $actor, $content,
                $meta + ['lock_version' => $changes['lock_version']]);
        }, 3);
    }

    private function returnFix(object $row, array $input): array
    {
        abort_unless(in_array($row->channel, ['link', 'token', 'qrcode', 'platform'], true), 422, '此渠道没有可替换的商家码或链接。');
        $reason = $this->reason($input, 'return_reason', '请填写退回更新原因。');
        return [['status' => 'need_fix', 'return_reason' => $reason], '退回更新码或链接，'.$reason, ['return_reason' => $reason]];
    }

    private function reject(array $input, object $actor): array
    {
        $reason = $this->reason($input, 'reject_reason', '请填写驳回原因。');
        return [[
            'status' => 'rejected', 'reject_reason' => $reason, 'rejected_by' => $actor->legacy_id,
            'rejected_by_name' => PaymentRequestWriter::name($actor), 'rejected_at' => now(),
        ], '驳回申请，'.$reason, ['reject_reason' => $reason]];
    }

    private function reason(array $input, string $field, string $message): string
    {
        return Validator::make($input, [$field => 'required|string|max:500'], [$field.'.required' => $message])->validate()[$field];
    }

    private function resubmit(object $row, array $input, object $actor): array
    {
        $old = json_decode($row->payload_json, true, 512, JSON_THROW_ON_ERROR);
        $payload = $this->form->replacement($row->channel, $input, $old);
        $meta = [];
        if (in_array($row->channel, ['qrcode', 'platform'], true)) {
            $meta['pay_qrcode_ids'] = $this->files->bind($row->id, (int) $actor->legacy_id, 'pay_qrcode', $input['pay_qrcode_ids'], true);
        }
        // 日志不重复暴露可直接付款的短链和口令。业务指纹不依赖这些临时凭据。
        return [['status' => 'pending_pay', 'return_reason' => null, 'payload_json' => PaymentRequestWriter::json($payload)],
            '申请人更新付款信息并重新提交', $meta + ['channel' => $row->channel]];
    }

    private function pay(object $row, array $input, object $actor): array
    {
        $data = Validator::make($input, [
            'paid_amount' => 'sometimes|required|'.PaymentRequestForm::AMOUNT,
            'paid_at' => 'nullable|'.PaymentRequestForm::DATE, 'pay_remark' => 'nullable|string|max:500',
            'receipt_ids' => 'sometimes|array', 'post_to_ledger' => 'nullable|boolean',
        ], [], ['paid_amount' => '实付金额', 'paid_at' => '付款时间', 'pay_remark' => '付款备注', 'receipt_ids' => '付款回执'])->validate();
        [$accountId, $accountName] = $this->account($input, 'pay');
        $postingConfig = app(SystemSettingService::class)->paymentRequestLedgerPosting();
        // 只有未指定时才能按默认策略仅登记，明确要求扣账的请求必须整笔成功或拒绝。
        if (!empty($data['post_to_ledger'])) {
            if (!$postingConfig['enabled']) {
                throw ValidationException::withMessages(['post_to_ledger' => '付款申请过账已关闭，请取消勾选过账或联系管理员。']);
            }
            if ($accountId === null) {
                throw ValidationException::withMessages(['pay_account_id' => '付款过账须选择系统资金账户，手填账户仅可登记。']);
            }
        }
        $post = !empty($postingConfig['enabled']) && $accountId !== null
            && ($data['post_to_ledger'] ?? $postingConfig['default_checked'] ?? false);
        $paidAt = isset($data['paid_at']) ? PaymentRequestForm::time($data['paid_at']) : now()->toDateTimeString();
        $amount = Money::settle((string) ($data['paid_amount'] ?? $row->amount));
        $ids = $this->files->bind($row->id, (int) $actor->legacy_id, 'receipt', $data['receipt_ids'] ?? []);
        $changes = $this->ledger->settlement($row->id, false, $row->currency, $amount, $paidAt,
            $accountId, $accountName, $post, $actor->legacy_id) + [
            'status' => 'paid', 'paid_amount' => $amount,
            'paid_by' => $actor->legacy_id, 'paid_by_name' => PaymentRequestWriter::name($actor),
            'paid_at' => $paidAt,
            'pay_remark' => $data['pay_remark'] ?? null,
        ];
        // 财务可能已提前收票或明确无需开票，付款动作不能覆盖这些事实。
        if (in_array($row->invoice_status, ['待申请', '已申请待开'], true)) {
            $changes['invoice_status'] = '待收票';
        }
        return [$changes, "确认付款，申请 {$row->currency} {$row->amount}，实付 {$amount}，出款账户 {$changes['pay_account_name']}",
            $changes + ['requested_amount' => $row->amount, 'receipt_ids' => $ids, 'previous_invoice_status' => $row->invoice_status]];
    }

    private function refund(object $row, array $input, object $actor): array
    {
        $data = Validator::make($input, [
            'refund_amount' => 'required|'.PaymentRequestForm::AMOUNT, 'refund_reason' => 'required|string|max:500',
            'refunded_at' => 'nullable|'.PaymentRequestForm::DATE, 'refund_proof_ids' => 'sometimes|array',
            'post_to_ledger' => 'nullable|boolean',
        ], [], ['refund_amount' => '退款金额', 'refund_reason' => '退款原因', 'refunded_at' => '退款时间', 'refund_proof_ids' => '退款凭证'])->validate();
        $amount = Money::settle((string) $data['refund_amount']);
        $total = bcadd($row->refunded_amount, $amount, 2);
        $cmp = bccomp($total, $row->paid_amount, 2);
        if ($cmp > 0) {
            throw ValidationException::withMessages(['refund_amount' => '累计退款不能超过实付金额。']);
        }

        [$accountId, $accountName] = $this->account($input, 'refund');
        // 原单未扣账绝不能凭退款增加余额。已过账的原单在关闭新付款开关后仍可按原路径退款。
        if (!empty($data['post_to_ledger'])) {
            if (!$row->post_to_ledger) {
                throw ValidationException::withMessages(['post_to_ledger' => '原付款申请未过账，退款仅可登记，不能过账。']);
            }
            if ($accountId === null) {
                throw ValidationException::withMessages(['refund_account_id' => '退款过账须选择系统资金账户，手填账户仅可登记。']);
            }
        }
        $post = (bool) $row->post_to_ledger && $accountId !== null && ($data['post_to_ledger'] ?? true);
        $refundedAt = isset($data['refunded_at']) ? PaymentRequestForm::time($data['refunded_at']) : now()->toDateTimeString();
        $proof = $this->files->bind($row->id, (int) $actor->legacy_id, 'refund_proof', $data['refund_proof_ids'] ?? []);
        // 退款账户名不能为空，正式账户在取得退款 ID 后锁定并补齐名称，任一失败整笔回滚。
        $refundId = DB::table('erp_payment_request_refunds')->insertGetId([
            'payment_request_id' => $row->id, 'refund_amount' => $amount, 'refund_reason' => $data['refund_reason'],
            'refund_account_id' => $accountId, 'refund_account_name' => $accountName ?? '',
            'refunded_at' => $refundedAt,
            'operator_id' => $actor->legacy_id, 'operator_name' => PaymentRequestWriter::name($actor),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $settlement = $this->ledger->settlement($refundId, true, $row->currency, $amount, $refundedAt,
            $accountId, $accountName, $post, $actor->legacy_id);
        DB::table('erp_payment_request_refunds')->where('id', $refundId)->update($settlement);
        return [['status' => $cmp === 0 ? 'full_refund' : 'partial_refund', 'refunded_amount' => $total],
            "登记退款 {$row->currency} {$amount}，累计退回 {$total}，退入 {$settlement['refund_account_name']}",
            $settlement + ['refund_id' => $refundId, 'refund_amount' => $amount, 'refunded_amount' => $total, 'refund_proof_ids' => $proof]];
    }

    private function account(array $input, string $prefix): array
    {
        $id = $prefix.'_account_id';
        $name = $prefix.'_account_name';
        $data = Validator::make($input, [$id => 'nullable|integer|min:1', $name => "required_without:$id|nullable|string|max:160"],
            [$name.'.required_without' => '请选择或填写资金账户。'])->validate();
        return isset($data[$id]) ? [(int) $data[$id], null] : [null, $data[$name]];
    }

    private function invoice(object $row, array $input, object $actor): array
    {
        $data = Validator::make($input, [
            'invoice_entity' => 'sometimes|required|string|max:160',
            'invoice_type' => ['sometimes', 'required', Rule::in(PaymentRequestForm::INVOICE_TYPES)],
            'invoice_status' => ['sometimes', 'required', Rule::in(PaymentRequestForm::INVOICE_STATES)],
            'invoice_no' => 'nullable|string|max:120', 'invoice_remark' => 'nullable|string|max:255',
            'invoice_ids' => 'sometimes|array',
        ], [], ['invoice_entity' => '发票抬头归属', 'invoice_type' => '票种', 'invoice_status' => '发票状态',
            'invoice_no' => '发票号', 'invoice_remark' => '发票备注', 'invoice_ids' => '发票附件'])->validate();
        $type = $data['invoice_type'] ?? $row->invoice_type;
        $status = $data['invoice_status'] ?? ($type === '无需开票' ? '无需开票'
            : ($row->invoice_type === '无需开票' ? '待申请' : $row->invoice_status));
        if (($type === '无需开票') !== ($status === '无需开票')) {
            throw ValidationException::withMessages(['invoice_status' => '票种和开票状态不一致。']);
        }

        $ids = $this->files->bind($row->id, (int) $actor->legacy_id, 'invoice', $data['invoice_ids'] ?? []);
        $data['invoice_status'] = $status;
        $before = $after = [];
        foreach (Arr::except($data, ['invoice_ids']) as $key => $value) {
            if ($value !== $row->$key) {
                $before[$key] = $row->$key;
                $after[$key] = $value;
            }
        }
        abort_unless($after || $ids, 422, '发票信息没有变化。');
        return [$after + ['invoice_updated_by' => $actor->legacy_id, 'invoice_updated_at' => now()],
            '更新发票信息'.(isset($after['invoice_entity']) ? '，抬头由'.$row->invoice_entity.'改为'.$after['invoice_entity'] : ''),
            ['before' => $before, 'after' => $after, 'added_invoice_ids' => $ids]];
    }
}
