<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Domain\Finance\Money;
use App\Services\Erp\PaymentRequestWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class PaymentRequestDingTalkSyncService
{
    private const SUMMARY_FIELDS = [
        'id', 'request_no', 'dingtalk_instance_id', 'dingtalk_process_code', 'dingtalk_business_id',
        'dingtalk_template_name', 'title', 'applicant_id', 'applicant_name', 'department_name',
        'amount', 'payment_entity', 'expense_category', 'invoice_type', 'paid_at',
    ];

    public function __construct(
        private readonly DingTalkConfigService $config,
        private readonly DingTalkClient $client,
        private readonly DingTalkBindingService $bindings,
        private readonly PaymentRequestWriter $writer,
    ) {}

    public function sync(array $options, ?object $operator = null): array
    {
        // 未选中任何单据时不可把空数组、拼错字段等情况解释成全量导入。
        $rules = [
            'days' => 'sometimes|integer|between:1,120', 'dry_run' => 'sometimes|boolean',
            'instance_ids' => 'sometimes|array|list|min:1',
            'instance_ids.*' => 'required|string|max:128|distinct:strict',
            'page' => 'sometimes|integer|between:1,2147483647', 'per_page' => 'sometimes|integer|between:1,100',
        ];
        abort_if(array_diff(array_keys($options), ['days', 'dry_run', 'instance_ids', 'page', 'per_page']), 422,
            '请使用 instance_ids 指定所选钉钉审批实例。');
        $data = Validator::make($options, $rules)->validate();
        $dryRun = (bool) ($data['dry_run'] ?? true);
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['per_page'] ?? 10);
        $config = $this->config->paymentSyncConfig();
        $summary = [
            'ready' => $config['ready'], 'message' => $config['message'], 'dry_run' => $dryRun,
            'page' => $page, 'per_page' => $size, 'total' => 0, 'items' => [],
            'pending' => 0, 'imported' => 0, 'synced' => 0, 'skipped' => 0,
        ];
        if (!$config['ready']) return $summary;

        $settings = $config['payment_sync'];
        $client = $this->client->forVersion($config['business_version']);
        $end = CarbonImmutable::now(DingTalkClient::TIMEZONE);
        $start = $end->subDays((int) ($data['days'] ?? 7));
        $selected = isset($data['instance_ids']) ? array_fill_keys($data['instance_ids'], true) : null;
        $instances = [];
        // 每次重查时间窗以覆盖延迟审批，已入库实例只取 ERP 摘要，绝不重写财务后续修改。
        // 选择导入也只能取模板查询结果的交集，不能凭客户端提交的任意 ID 读取其他审批。
        foreach ($settings['process_codes'] as $code) {
            foreach ($client->listProcessInstanceIds($code, $start->getTimestampMs(), $end->getTimestampMs()) as $id) {
                if ($selected === null || isset($selected[$id])) $instances[$id] = $code;
            }
        }
        abort_if($selected !== null && array_diff_key($selected, $instances), 409, '所选审批已不在当前同步范围，请重新预览。');
        $existing = DB::table('erp_payment_requests')->whereIn('dingtalk_instance_id', array_map('strval', array_keys($instances)))
            ->get(self::SUMMARY_FIELDS)->keyBy('dingtalk_instance_id');
        $candidates = [];
        foreach ($instances as $id => $code) {
            if ($existing->has($id)) continue;
            $detail = $client->getProcessInstance((string) $id);
            if (($detail['status'] ?? '') !== 'COMPLETED' || ($detail['result'] ?? '') !== 'agree') continue;
            $candidates[$id] = $this->candidate($detail, (string) $id, $code, $settings);
        }

        // 所有外部读取都在事务外完成。写入时锁同一应用版本并重读绑定，避免拉取过程中切换企业或员工。
        $items = DB::transaction(function () use ($config, $settings, $dryRun, $operator, $candidates, $existing): array {
            $service = DB::table('erp_third_party_services')->where('service_code', DingTalkConfigService::CODE_DINGTALK)
                ->where('category', DingTalkConfigService::CATEGORY_OA)->where('enabled', true);
            if (!$dryRun) $service->lockForUpdate();
            abort_if((int) $service->value('business_version') !== $config['business_version'], 409, '钉钉配置已变更，请重新同步。');

            // 与并发同步共用配置行锁，分配 ERP 单号前重查，避免重复实例跳号。
            if (!$dryRun && $candidates) {
                $arrived = DB::table('erp_payment_requests')
                    ->whereIn('dingtalk_instance_id', array_map('strval', array_keys($candidates)))
                    ->sharedLock()->get(self::SUMMARY_FIELDS)->keyBy('dingtalk_instance_id');
                $existing = $existing->union($arrived);
                $candidates = array_diff_key($candidates, $arrived->all());
            }
            $account = null;
            if ($settings['default_pay_account_id'] !== null) {
                $accounts = DB::table('erp_finance_accounts')->where('id', $settings['default_pay_account_id'])
                    ->where('status', 'enabled')->where('currency', 'CNY');
                if (!$dryRun) $accounts->sharedLock();
                $account = $accounts->first(['id', 'account_name']);
                abort_unless($account, 422, '默认出款账户已不可用，请在钉钉报销同步配置中重新选择。');
            }
            $staff = $this->bindings->staffQuery()->whereIn('b.dingtalk_userid', array_column($candidates, 'user_id'));
            if (!$dryRun) $staff->sharedLock();
            $users = $staff->get(['b.dingtalk_userid', 'u.legacy_id', 'u.nickname', 'u.username'])->keyBy('dingtalk_userid');
            $items = [];
            foreach ($candidates as $candidate) {
                $row = $candidate['fields'];
                $user = $users->get($candidate['user_id']);
                $reason = $candidate['reason'];
                if (!$user || $candidate['user_id'] === '') {
                    $reason = '发起人未绑定有效 ERP 员工';
                } else {
                    $row['applicant_id'] = (int) $user->legacy_id;
                    $row['applicant_name'] = PaymentRequestWriter::name($user);
                }
                $state = $reason ? 'skipped' : 'pending';
                if (!$reason && !$dryRun) {
                    $row['pay_account_id'] = $account?->id;
                    $row['pay_account_name'] = $account?->account_name;
                    try {
                        $row['id'] = $this->writer->insert($row, $operator);
                        $state = 'imported';
                    } catch (UniqueConstraintViolationException $e) {
                        // 手工与调度可能同时完成预读。只接受同一实例已入库，不吞掉单号等其他冲突。
                        $winner = DB::table('erp_payment_requests')->where('dingtalk_instance_id', $row['dingtalk_instance_id'])
                            ->lockForUpdate()->first(self::SUMMARY_FIELDS);
                        if (!$winner) throw $e;
                        $row = (array) $winner;
                        $state = 'synced';
                    }
                }
                $items[] = array_intersect_key($row, array_flip(self::SUMMARY_FIELDS)) + ['sync_status' => $state, 'reason' => $reason];
            }
            foreach ($existing as $row) $items[] = (array) $row + ['sync_status' => 'synced', 'reason' => null];

            return $items;
        }, 3);

        foreach ($items as $item) $summary[$item['sync_status']]++;
        $summary['total'] = count($items);
        $summary['items'] = array_slice($items, ($page - 1) * $size, $size);
        $summary['last_synced_at'] = DB::table('erp_payment_requests')->where('source_type', 'dingtalk')->max('created_at');
        $summary['message'] = ($dryRun ? "待导入 {$summary['pending']} 笔" : "已导入 {$summary['imported']} 笔")
            ."，已同步 {$summary['synced']} 笔，跳过 {$summary['skipped']} 笔。";

        return $summary;
    }

    private function candidate(array $detail, string $id, string $code, array $settings): array
    {
        // 只提取审批摘要，原始表单可能含银行卡、附件签名链接及无关个人信息。
        $form = [];
        $amounts = $totals = [];
        foreach ((array) ($detail['formComponentValues'] ?? []) as $field) {
            // 多笔报销的标准明细表会将总额放在统计列，不能把其中一行金额当成整张单据。
            if (($field['componentType'] ?? '') === 'TableField' && is_string($field['extValue'] ?? null)) {
                $table = json_decode($field['extValue'], true);
                foreach ((array) ($table['statValue'] ?? []) as $stat) {
                    if (is_string($stat['label'] ?? null) && $this->amountLabel($stat['label'])) {
                        $totals[] = $this->yuan($stat['num'] ?? null);
                    }
                }
                continue;
            }
            if (!is_string($field['name'] ?? null) || !is_scalar($field['value'] ?? null)) continue;
            $name = trim($field['name']);
            $value = trim((string) $field['value']);
            if ($value === '') continue;
            $form[$name] = $value;
            if ($this->amountLabel($name)) $amounts[] = $this->yuan($field['value']);
        }
        if (!$amounts && count($totals) === 1) $amounts = $totals;
        $amount = count(array_unique($amounts)) === 1 ? $amounts[0] : null;
        $currency = $form['币种'] ?? $form['货币类型'] ?? 'CNY';
        $reason = match (true) {
            !in_array($currency, ['人民币', '元', 'CNY', 'RMB'], true) => '仅支持人民币审批',
            $amount === null => '缺少可唯一确定的有效报销或付款金额',
            default => null,
        };
        $title = is_string($detail['title'] ?? null) ? trim($detail['title']) : '';
        $template = $detail['processName'] ?? $detail['templateName'] ?? null;
        if (!is_string($template)) $template = preg_match('/提交的(.+)$/u', $title, $match) ? $match[1] : null;
        $businessId = is_scalar($detail['businessId'] ?? null) ? (string) $detail['businessId'] : null;
        $entity = mb_substr($form['付款主体'] ?? $form['付款公司'] ?? $settings['default_payment_entity'], 0, 160);
        $invoice = match ($form['发票类型'] ?? $form['发票种类'] ?? '') {
            '专票', '增值税专用发票' => '专票',
            '无需开票', '不开票' => '无需开票',
            default => '普票',
        };
        $paidAt = $this->paidAt($detail['finishTime'] ?? null);
        if (!$paidAt) $reason ??= '审批完成时间缺失或无效';

        return [
            'user_id' => is_scalar($detail['originatorUserId'] ?? null) ? (string) $detail['originatorUserId'] : '',
            'reason' => $reason,
            'fields' => [
                'source_type' => 'dingtalk', 'channel' => 'dingtalk', 'platform_name' => '钉钉报销',
                'dingtalk_instance_id' => $id, 'dingtalk_process_code' => $code,
                'dingtalk_business_id' => $businessId === null ? null : mb_substr($businessId, 0, 128),
                'dingtalk_template_name' => $template === null ? null : mb_substr($template, 0, 120),
                'title' => mb_substr($form['报销事由'] ?? $form['付款事由'] ?? $form['事由'] ?? ($title ?: '钉钉报销'), 0, 255),
                'expense_category' => mb_substr($form['费用类别'] ?? $form['费用类型'] ?? $settings['default_expense_category'], 0, 80),
                'department_name' => is_string($detail['originatorDeptName'] ?? null) ? mb_substr($detail['originatorDeptName'], 0, 120) : null,
                'payment_entity' => $entity, 'invoice_entity' => mb_substr($form['发票抬头'] ?? $entity, 0, 160),
                'invoice_type' => $invoice, 'invoice_status' => $invoice === '无需开票' ? '无需开票' : '待收票',
                'amount' => $amount, 'paid_amount' => $amount, 'currency' => 'CNY', 'status' => 'paid',
                'paid_at' => $paidAt, 'paid_by_name' => '钉钉', 'need_receipt' => false,
                'related_type' => 'dingtalk', 'related_label' => '钉钉单号：'.mb_substr($businessId ?: $id, 0, 128),
                'payload_json' => ['title' => mb_substr($title, 0, 255), 'status' => 'COMPLETED', 'result' => 'agree',
                    'finish_time' => $paidAt, 'paid_at_source' => 'finishTime'],
            ],
        ];
    }

    private function amountLabel(string $name): bool
    {
        $label = preg_replace('/\s+|[（(]元[）)]$/u', '', trim($name));

        return in_array($label, ['报销金额', '报销总额', '报销总金额', '总报销金额', '报销金额合计', '付款金额', '付款总额',
            '付款总金额', '总付款金额', '支付金额', '实付金额', '申请金额', '合计金额', '总金额', '金额'], true);
    }

    /** 不从标题、账号或其他数字字段猜金额，拒绝负数、精度溢出及不规范的千位分隔。 */
    private function yuan(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
        if (is_float($value) && (!is_finite($value) || abs($value) >= 1e13)) return null;
        $value = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR) : trim((string) $value);
        if (!preg_match('/^[￥¥]?\s*((?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.[0-9]{1,2})?)\s*元?$/uD', $value, $m)) return null;
        $amount = Money::settle(str_replace(',', '', $m[1]));

        return $amount !== '0.00' && strlen($amount) <= 19 ? $amount : null;
    }

    private function paidAt(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) return null;
        $value = (string) $value;
        if (preg_match('/^[0-9]{13}$/D', $value)) {
            $time = CarbonImmutable::createFromTimestampMs($value);
        } else {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value)) return null;
            $parts = date_parse($value);
            if ($parts['warning_count'] || $parts['error_count']) return null;
            $time = CarbonImmutable::parse($value, DingTalkClient::TIMEZONE);
        }

        return $time->timestamp > 0 && $time->timestamp <= 2147483647 ? $time->setTimezone(config('app.timezone'))->toDateTimeString() : null;
    }
}
