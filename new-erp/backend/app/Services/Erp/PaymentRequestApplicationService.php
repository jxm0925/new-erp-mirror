<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PaymentRequestApplicationService
{
    private const STATES = [
        'pay' => ['pending_pay'], 'return_fix' => ['pending_pay'], 'resubmit_fix' => ['need_fix'],
        'reject' => ['pending_pay', 'need_fix'], 'withdraw' => ['pending_pay', 'need_fix'],
        'invoice' => ['pending_pay', 'need_fix', 'paid', 'partial_refund', 'full_refund'],
        'refund' => ['paid', 'partial_refund'],
    ];

    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestForm $form,
        private readonly PaymentRequestWriter $writer,
        private readonly PaymentRequestAttachmentService $files,
    ) {}

    public function create(array $input, object $actor): int
    {
        return DB::transaction(function () use ($input, $actor) {
            $fields = $this->form->create($input, $actor);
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

            return $id;
        }, 3);
    }

    public function change(int $id, string $action, array $input, object $actor): void
    {
        DB::transaction(function () use ($id, $action, $input, $actor) {
            // 所有动作先锁同一父单再检查版本。退款、换码和票据更新也要互斥，避免旧工作台支付已换码的单据。
            $row = $this->access->visible($actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 403, '申请不存在或无权操作。');
            if (in_array($action, ['withdraw', 'resubmit_fix'], true)) {
                abort_unless((int) $row->applicant_id === (int) $actor->legacy_id, 403, '仅申请人本人可操作。');
            }
            $version = Validator::make($input, ['lock_version' => 'required|integer|min:1'],
                ['lock_version.required' => '请提供单据版本号。'])->validate()['lock_version'];
            abort_if((int) $version !== (int) $row->lock_version, 409, '付款申请已更新，请刷新后重试。');
            abort_unless(in_array($row->status, self::STATES[$action], true), 409, '当前付款状态不允许此操作。');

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
            'receipt_ids' => 'sometimes|array',
        ], [], ['paid_amount' => '实付金额', 'paid_at' => '付款时间', 'pay_remark' => '付款备注', 'receipt_ids' => '付款回执'])->validate();
        [$accountId, $accountName] = $this->account($input, 'pay', $row->currency);
        $amount = Money::settle((string) ($data['paid_amount'] ?? $row->amount));
        $ids = $this->files->bind($row->id, (int) $actor->legacy_id, 'receipt', $data['receipt_ids'] ?? []);
        $changes = [
            'status' => 'paid', 'paid_amount' => $amount, 'pay_account_id' => $accountId, 'pay_account_name' => $accountName,
            'paid_by' => $actor->legacy_id, 'paid_by_name' => PaymentRequestWriter::name($actor),
            'paid_at' => isset($data['paid_at']) ? PaymentRequestForm::time($data['paid_at']) : now()->toDateTimeString(),
            'pay_remark' => $data['pay_remark'] ?? null,
        ];
        // 财务可能已提前收票或明确无需开票，付款动作不能覆盖这些事实。
        if (in_array($row->invoice_status, ['待申请', '已申请待开'], true)) {
            $changes['invoice_status'] = '待收票';
        }
        return [$changes, "确认付款，申请 {$row->amount}，实付 {$amount}，出款账户 {$accountName}",
            $changes + ['requested_amount' => $row->amount, 'receipt_ids' => $ids, 'previous_invoice_status' => $row->invoice_status]];
    }

    private function refund(object $row, array $input, object $actor): array
    {
        $data = Validator::make($input, [
            'refund_amount' => 'required|'.PaymentRequestForm::AMOUNT, 'refund_reason' => 'required|string|max:500',
            'refunded_at' => 'nullable|'.PaymentRequestForm::DATE, 'refund_proof_ids' => 'sometimes|array',
        ], [], ['refund_amount' => '退款金额', 'refund_reason' => '退款原因', 'refunded_at' => '退款时间', 'refund_proof_ids' => '退款凭证'])->validate();
        $amount = Money::settle((string) $data['refund_amount']);
        $total = bcadd($row->refunded_amount, $amount, 2);
        $cmp = bccomp($total, $row->paid_amount, 2);
        if ($cmp > 0) {
            throw ValidationException::withMessages(['refund_amount' => '累计退款不能超过实付金额。']);
        }

        [$accountId, $accountName] = $this->account($input, 'refund', $row->currency);
        $proof = $this->files->bind($row->id, (int) $actor->legacy_id, 'refund_proof', $data['refund_proof_ids'] ?? []);
        $refundId = DB::table('erp_payment_request_refunds')->insertGetId([
            'payment_request_id' => $row->id, 'refund_amount' => $amount, 'refund_reason' => $data['refund_reason'],
            'refund_account_id' => $accountId, 'refund_account_name' => $accountName,
            'refunded_at' => isset($data['refunded_at']) ? PaymentRequestForm::time($data['refunded_at']) : now(),
            'operator_id' => $actor->legacy_id, 'operator_name' => PaymentRequestWriter::name($actor),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return [['status' => $cmp === 0 ? 'full_refund' : 'partial_refund', 'refunded_amount' => $total],
            "登记退款 {$amount}，累计退回 {$total}，退入 {$accountName}",
            ['refund_id' => $refundId, 'refund_amount' => $amount, 'refunded_amount' => $total, 'refund_proof_ids' => $proof]];
    }

    /** 记录实际发生的收支，账户仅作快照。不可调用资金流水过账服务，也不可读取余额。 */
    private function account(array $input, string $prefix, string $currency): array
    {
        $id = $prefix.'_account_id';
        $name = $prefix.'_account_name';
        $data = Validator::make($input, [$id => 'nullable|integer|min:1', $name => "required_without:$id|nullable|string|max:160"],
            [$name.'.required_without' => '请选择或填写资金账户。'])->validate();
        if (!isset($data[$id])) {
            return [null, $data[$name]];
        }
        $account = DB::table('erp_finance_accounts')->where('id', $data[$id])->where('status', 'enabled')
            ->where('currency', $currency)->sharedLock()->first(['id', 'account_name']);
        if (!$account) {
            throw ValidationException::withMessages([$id => '账户已停用、不存在或币种不符。']);
        }

        return [$account->id, $account->account_name];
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
