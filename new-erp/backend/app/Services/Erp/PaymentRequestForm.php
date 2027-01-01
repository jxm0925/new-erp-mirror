<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 只保存各渠道允许提交的字段，申请人、个人收款资料、付款事实和钉钉来源均不可由表单指定。 */
final class PaymentRequestForm
{
    public const CHANNELS = [
        'link' => '代付链接', 'token' => '电商口令', 'qrcode' => '扫码付款', 'reimburse' => '员工垫付',
        'phone' => '话费充值', 'platform' => '平台充值', 'bank' => '银行转账', 'petty' => '备用金',
    ];
    public const INVOICE_TYPES = ['专票', '普票', '无需开票'];
    public const INVOICE_STATES = ['待申请', '已申请待开', '待收票', '已收票', '无需开票'];
    public const AMOUNT = 'numeric|gt:0|regex:/^\d{1,16}(\.\d{1,2})?$/D';
    public const DATE = 'date_format:Y-m-d H:i:s,Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d H:i|after:1970-01-01 08:00:00|before:2038-01-19 11:14:08';
    private const LINK = 'url:http,https|max:4096';
    private const TOKEN = 'string|max:4000';

    public function create(array $input, object $user): array
    {
        // 在创建事务中复查最新可选项，停用主体不能由旧页面继续提交。已入账的主体和发票抬头仍读原单。
        $values = app(SystemSettingService::class)->group('finance', true)['values'];
        $entities = array_column(array_filter($values['payment_entities'], fn ($row) => $row['enabled']), 'name');
        $data = Validator::make($input, [
            'channel' => ['required', 'string', Rule::in(array_keys(self::CHANNELS))],
            'platform_name' => 'required_if:channel,platform|nullable|string|max:60',
            'title' => 'required|string|max:255',
            'expense_category' => ['required', 'string', 'max:80', Rule::in($values['payment_expense_categories'])],
            'payment_entity' => ['required', 'string', 'max:160', Rule::in($entities)],
            'invoice_type' => ['sometimes', 'required', Rule::in(self::INVOICE_TYPES)],
            'invoice_entity' => 'nullable|string|max:160',
            'amount' => 'required_unless:channel,reimburse,phone|nullable|'.self::AMOUNT,
            'currency' => ['sometimes', 'required', 'string', 'max:10', Rule::exists('erp_finance_currencies', 'currency_code')->where('status', 'enabled')],
            'is_urgent' => 'sometimes|boolean', 'need_receipt' => 'sometimes|boolean',
            'urgent_deadline' => 'required_if:is_urgent,true|nullable|'.self::DATE,
            'urgent_reason' => 'nullable|string|max:255',
            'related_id' => 'nullable|integer|min:1|required_with:related_type',
            'related_type' => 'nullable|string|max:30|required_with:related_id',
            'related_label' => 'nullable|string|max:255', 'payload_json' => 'sometimes|array',
            'voucher_ids' => 'sometimes|array', 'pay_qrcode_ids' => 'required_if:channel,qrcode|array',
        ], [
            'urgent_deadline.required_if' => '加急时请填写链接失效或最晚付款时间。',
            'urgent_deadline.date_format' => '最晚付款时间格式不正确。',
            'pay_qrcode_ids.required_if' => '请上传商家收款码原图。',
            'amount.regex' => '付款金额最多保留两位小数。',
            'currency.exists' => '币种不存在或已停用，请重新选择。',
            'payment_entity.in' => '付款主体已变更，请重新选择。',
            'expense_category.in' => '费用大类已变更，请重新选择。',
        ], [
            'channel' => '付款渠道', 'platform_name' => '平台名称', 'title' => '付款事项说明', 'expense_category' => '费用类别',
            'payment_entity' => '付款主体', 'invoice_type' => '开票需求', 'invoice_entity' => '发票抬头归属',
            'amount' => '付款金额', 'currency' => '币种', 'urgent_reason' => '加急原因', 'urgent_deadline' => '最晚付款时间',
            'voucher_ids' => '业务凭证', 'pay_qrcode_ids' => '商家收款码', 'related_label' => '关联业务',
        ])->validate();
        $channel = $data['channel'];
        if (!empty($data['pay_qrcode_ids']) && !in_array($channel, ['qrcode', 'platform'], true)) {
            throw ValidationException::withMessages(['pay_qrcode_ids' => '仅扫码付款和平台充值可绑定商家收款码。']);
        }
        $urgent = (bool) ($data['is_urgent'] ?? false);
        if ($urgent && empty($data['urgent_deadline'])) {
            throw ValidationException::withMessages(['urgent_deadline' => '请填写加急截止时间。']);
        }

        $payload = $this->payload($channel, $input['payload_json'] ?? $input['payload'] ?? []);
        $amount = isset($data['amount']) ? Money::settle((string) $data['amount']) : null;
        if (in_array($channel, ['phone', 'reimburse'], true)) {
            $key = $channel === 'phone' ? 'phones' : 'items';
            $total = '0.00';
            foreach ($payload[$key] as $i => $line) {
                $value = Money::settle((string) $line['amount']);
                $payload[$key][$i]['amount'] = $value;
                $total = bcadd($total, $value, 2);
            }
            if (($amount !== null && $amount !== $total) || strlen($total) > 19) {
                throw ValidationException::withMessages(['amount' => '明细合计超出范围或与付款金额不符。']);
            }
            $amount = $total;
        }

        $type = $data['invoice_type'] ?? '普票';
        return Arr::only($data, ['title', 'expense_category', 'payment_entity', 'channel', 'related_type', 'related_id', 'related_label']) + [
            'source_type' => 'erp', 'status' => 'pending_pay', 'amount' => $amount,
            'currency' => strtoupper($data['currency'] ?? app(FinanceExchangeRateService::class)->baseCurrency()->currency_code),
            'platform_name' => $data['platform_name'] ?? self::CHANNELS[$channel],
            'invoice_type' => $type, 'invoice_entity' => $data['invoice_entity'] ?? $data['payment_entity'],
            'invoice_status' => $type === '无需开票' ? $type : '待申请',
            'is_urgent' => $urgent, 'urgent_deadline' => $urgent ? self::time($data['urgent_deadline']) : null,
            'urgent_reason' => $urgent ? ($data['urgent_reason'] ?? null) : null,
            'need_receipt' => (bool) ($data['need_receipt'] ?? true), 'payload_json' => $payload,
            'applicant_id' => (int) $user->legacy_id, 'applicant_name' => PaymentRequestWriter::name($user),
            'department_name' => DB::table('erp_department_users as du')->join('erp_departments as d', 'du.department_legacy_id', 'd.legacy_id')
                ->where('du.user_legacy_id', $user->legacy_id)->orderByDesc('du.is_principal')->orderBy('du.id')->value('d.name'),
        ];
    }

    public static function time(string $date): string
    {
        return \Carbon\CarbonImmutable::parse($date)->format('Y-m-d H:i:s');
    }

    public function replacement(string $channel, array $input, array $old): array
    {
        $data = Validator::make($input, [
            'payload_json' => 'sometimes|array', 'payload' => 'sometimes|array',
            'pay_qrcode_ids' => 'sometimes|array|min:1',
        ])->validate();
        $new = $data['payload_json'] ?? $data['payload'] ?? $input;
        // 口令提取出的旧短链也会失效，不能与新口令混用。其余渠道只换原图，保留账号和业务明细。
        if ($channel === 'link' || $channel === 'token') {
            $payload = $this->payload($channel, $new);
            $field = $channel === 'link' ? 'url' : 'token';
            if ($payload[$field] === ($old[$field] ?? null)) {
                throw ValidationException::withMessages([$field => '请更换失效的链接或口令。']);
            }
            $secondary = $field === 'token' ? 'url' : 'token';
            if (($payload[$secondary] ?? null) === ($old[$secondary] ?? null)) {
                unset($payload[$secondary]);
            }
            return $payload;
        }
        if (empty($data['pay_qrcode_ids'])) {
            throw ValidationException::withMessages(['pay_qrcode_ids' => '请上传新的商家收款码。']);
        }
        return $old;
    }

    private function payload(string $channel, mixed $payload): array
    {
        if (!is_array($payload)) {
            throw ValidationException::withMessages(['payload_json' => '请填写渠道付款信息。']);
        }
        $rules = match ($channel) {
            'link' => ['url' => 'required|'.self::LINK, 'token' => 'nullable|'.self::TOKEN],
            'token' => ['token' => 'required|'.self::TOKEN, 'url' => 'nullable|'.self::LINK],
            'qrcode' => ['payee_hint' => 'nullable|string|max:255', 'qr_type' => 'nullable|string|max:80'],
            'platform' => ['account_name' => 'required|string|max:160', 'pay_way' => 'nullable|string|max:80'],
            'bank' => ['payee_name' => 'required|string|max:160', 'bank_name' => 'required|string|max:160',
                'bank_account' => 'required|string|max:120', 'cnaps' => 'nullable|string|max:60'],
            'petty' => ['payee_name' => 'required|string|max:160'],
            'reimburse' => [
                'items' => 'required|array|list|min:1|max:200', 'items.*' => 'required|array:desc,related,amount',
                'items.*.desc' => 'required|string|max:255', 'items.*.related' => 'nullable|string|max:255',
                'items.*.amount' => 'required|'.self::AMOUNT,
            ],
            'phone' => [
                'phones' => 'required|array|list|min:1|max:200', 'phones.*' => 'required|array:phone_number,amount',
                'phones.*.phone_number' => 'required|string|max:40|distinct:ignore_case',
                'phones.*.amount' => 'required|'.self::AMOUNT,
            ],
        };
        $result = Validator::make($payload, $rules, [
            'url.url' => '请填写有效的 HTTP 或 HTTPS 代付链接。',
            'token.required' => '请填写电商口令。', 'account_name.required' => '请填写充值账号。',
            'phones.*.phone_number.distinct' => '单次充值不能重复选择同一号码。',
        ], [
            'url' => '代付链接', 'token' => '电商口令', 'payee_hint' => '收款方说明', 'account_name' => '充值账号',
            'payee_name' => '收款人', 'bank_name' => '开户银行', 'bank_account' => '银行账号', 'cnaps' => '联行号',
            'items' => '垫付明细', 'items.*.desc' => '垫付事项', 'items.*.amount' => '垫付金额',
            'phones' => '充值号码', 'phones.*.phone_number' => '号码或宽带账号', 'phones.*.amount' => '充值金额',
        ])->validate();
        if ($channel === 'phone') {
            // 从启用号码簿取归属和用途快照，停用或删除不追溯改动已提交单据。
            $book = DB::table('erp_payment_phone_book')->where('status', 'enabled')
                ->whereIn('phone_number', array_column($result['phones'], 'phone_number'))
                ->orderBy('id')->sharedLock()->get(['phone_number', 'owner_name', 'usage_label', 'carrier'])->keyBy('phone_number');
            foreach ($result['phones'] as $i => $phone) {
                $entry = $book->get($phone['phone_number']);
                if (!$entry) {
                    throw ValidationException::withMessages(["phones.$i.phone_number" => '号码已停用或不在号码簿中，请重新选择。']);
                }
                $result['phones'][$i] += (array) $entry;
            }
        }

        return $result;
    }
}
