<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\PaymentRequestLedgerService;
use App\Services\Erp\PaymentRequestWriter;
use App\Services\Erp\SystemSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Cache, Crypt, DB};
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PaymentRequestDingTalkSyncService
{
    private const SUMMARY_FIELDS = [
        'id', 'request_no', 'dingtalk_instance_id', 'dingtalk_process_code', 'dingtalk_business_id',
        'dingtalk_template_name', 'title', 'applicant_id', 'applicant_name', 'department_name',
        'amount', 'currency', 'payment_entity', 'expense_category', 'invoice_type', 'paid_at',
    ];

    public function __construct(
        private readonly DingTalkConfigService $config,
        private readonly DingTalkClient $client,
        private readonly DingTalkBindingService $bindings,
        private readonly PaymentRequestWriter $writer,
        private readonly PaymentRequestLedgerService $ledger,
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

        try {
            $finance = app(SystemSettingService::class)->group('finance');
            return $this->syncWindow($data, $this->config->paymentSyncConfig() + ['finance' => $finance], $operator);
        } catch (QueryException) {
            // Laravel 的 SQL 异常可能拼入完整 payload（包含收款账号）。事务重试结束后只向日志和响应传递安全错误。
            abort(500, '钉钉同步数据库操作失败，请重新预览并核对台账。');
        }
    }

    private function syncWindow(array $data, array $config, ?object $operator): array
    {
        $dryRun = (bool) ($data['dry_run'] ?? true);
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['per_page'] ?? 10);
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
            ->get($this->storedColumns())->keyBy('dingtalk_instance_id');
        $candidates = $this->readCandidates($client, array_diff_key($instances, $existing->all()), $config, $dryRun);
        $directory = !$dryRun && $candidates ? $this->directoryNames($client) : [];

        // 所有外部读取都在事务外完成。写入时锁同一应用版本并重读绑定，避免拉取过程中切换企业或员工。
        $items = DB::transaction(function () use ($config, $settings, $dryRun, $operator, $candidates, $existing, $directory): array {
            $service = DB::table('erp_third_party_services')->where('service_code', DingTalkConfigService::CODE_DINGTALK)
                ->where('category', DingTalkConfigService::CATEGORY_OA)->where('enabled', true);
            if (!$dryRun) $service->lockForUpdate();
            abort_if((int) $service->value('business_version') !== $config['business_version'], 409, '钉钉配置已变更，请重新同步。');
            // 付款目录与钉钉应用独立维护，拉取期间任一版本变化都不可沿用过期的主体判定。
            $current = app(SystemSettingService::class)->group('finance', !$dryRun);
            abort_if($current['versions'] !== $config['finance']['versions'], 409, '付款配置已变更，请重新同步。');

            // 与并发同步共用配置行锁，分配 ERP 单号前重查，避免重复实例跳号。
            if (!$dryRun && $candidates) {
                $arrived = DB::table('erp_payment_requests')
                    ->whereIn('dingtalk_instance_id', array_map('strval', array_keys($candidates)))
                    ->sharedLock()->get($this->storedColumns())->keyBy('dingtalk_instance_id');
                $existing = $existing->union($arrived);
                $candidates = array_diff_key($candidates, $arrived->all());
            }
            $currencies = DB::table('erp_finance_currencies')->where('status', 'enabled')
                ->get(['currency_code', 'currency_name', 'is_base']);
            $account = null;
            if ($settings['default_pay_account_id'] !== null) {
                // 此处仅预读。新单落库后再锁正式账户并复核币种，避免与 ERP 付款形成反向锁序。
                $account = DB::table('erp_finance_accounts')->where('id', $settings['default_pay_account_id'])
                    ->where('status', 'enabled')->whereIn('currency', $currencies->pluck('currency_code'))
                    ->first(['id', 'account_name', 'currency']);
                abort_unless($account, 422, '默认出款账户已不可用，请在钉钉报销同步配置中重新选择。');
            }
            $users = $this->boundUsers($candidates, !$dryRun);
            $items = [];
            foreach ($candidates as $candidate) {
                [$row, $reason] = $this->prepare($candidate, $users, $directory, $account, $currencies);
                if (!$reason && $dryRun) {
                    try {
                        $this->ledger->snapshot($row['currency'], $row['amount'], $row['paid_at']);
                    } catch (ValidationException $e) {
                        $reason = $e->validator->errors()->first();
                    }
                }
                $state = $reason ? 'skipped' : 'pending';
                if (!$reason && !$dryRun) {
                    try {
                        $row['id'] = $this->writer->insert($row, $operator);
                        $state = 'imported';
                    } catch (UniqueConstraintViolationException $e) {
                        // 手工与调度可能同时完成预读。只接受同一实例已入库，不吞掉单号等其他冲突。
                        $winner = DB::table('erp_payment_requests')->where('dingtalk_instance_id', $row['dingtalk_instance_id'])
                            ->lockForUpdate()->first($this->storedColumns());
                        if (!$winner) throw $e;
                        $row = (array) $winner;
                        $state = 'synced';
                    }
                    // 只给刚插入的实例记账。重复同步、唯一键冲突和历史已付单均不能补扣。
                    if ($state === 'imported') {
                        $this->settleImported($row, $operator);
                    }
                }
                $items[] = $this->previewFields($row) + ['sync_status' => $state, 'reason' => $reason];
            }
            foreach ($existing as $row) $items[] = $this->previewFields((array) $row) + ['sync_status' => 'synced', 'reason' => null];

            return $items;
        }, 3);

        foreach ($items as $item) $summary[$item['sync_status']]++;
        // 钉钉按发起时间列出 ID，完成顺序可能不同。混排新单、已同步单后再分页，相同时间用实例 ID 稳定排序。
        usort($items, static fn ($a, $b) => strcmp($b['paid_at'] ?? '', $a['paid_at'] ?? '')
            ?: strcmp($b['dingtalk_instance_id'], $a['dingtalk_instance_id']));
        $summary['total'] = count($items);
        $summary['items'] = array_slice($items, ($page - 1) * $size, $size);
        $summary['last_synced_at'] = DB::table('erp_payment_requests')->where('source_type', 'dingtalk')->max('created_at');
        $summary['message'] = ($dryRun ? "待导入 {$summary['pending']} 笔" : "已导入 {$summary['imported']} 笔")
            ."，已同步 {$summary['synced']} 笔，跳过 {$summary['skipped']} 笔。";

        return $summary;
    }

    private function storedColumns(): array
    {
        return [
            ...self::SUMMARY_FIELDS,
            'payload_json->dingtalk->payee->payee_name as payee_name',
            'payload_json->dingtalk->payment_method as payment_method',
            DB::raw("JSON_LENGTH(payload_json, '$.dingtalk.approval_flow') as approval_steps_count"),
        ];
    }

    private function previewFields(array $row): array
    {
        $public = array_intersect_key($row, array_flip(self::SUMMARY_FIELDS)) + DingTalkPaymentForm::summary($row);
        foreach (['title', 'applicant_name', 'department_name', 'expense_category', 'payment_entity', 'dingtalk_template_name'] as $field) {
            if (isset($public[$field])) $public[$field] = DingTalkPaymentForm::summaryText($public[$field]);
        }
        $count = $public['approval_steps_count'];
        $public['approval_summary'] = $count ? $count.' 步审批' : '';

        return $public;
    }

    private function readCandidates(DingTalkClient $client, array $instances, array $config, bool $dryRun): array
    {
        if (!$instances) return [];
        // IDs 不含完成时间或审批结论，首次全局排序必须核对详情。翻页仍重查范围、绑定与入库状态，
        // 仅短暂复用同配置版本下的加密预览摘要。实际导入始终重读钉钉原单，绝不拿摘要写账。
        $keys = $pending = $candidates = [];
        if ($dryRun) {
            $version = $config['business_version'].':'.implode('-', $config['finance']['versions']);
            foreach ($instances as $id => $code) {
                $keys[$id] = 'erp:dingtalk:payment-preview:currencies:'.$version.':'.hash('sha256', $code."\0".$id);
            }
        }
        $cached = $keys ? Cache::many(array_values($keys)) : [];
        foreach ($instances as $id => $code) {
            if ($dryRun && isset($cached[$keys[$id]])) {
                try {
                    $item = json_decode(Crypt::decryptString($cached[$keys[$id]]), true, flags: JSON_THROW_ON_ERROR);
                    if ($item) $candidates[$id] = $item;
                    continue;
                } catch (DecryptException|\JsonException) {
                    // 缓存过期或换密钥时重新获取。
                }
            }
            $detail = $client->getProcessInstance((string) $id);
            if (($detail['status'] ?? '') === 'COMPLETED' && strtolower($detail['result'] ?? '') === 'agree') {
                $candidate = $this->candidate($detail, (string) $id, $code, $config['payment_sync'], $config['finance']['values']);
                if ($dryRun) $candidate['fields'] = $this->previewFields($candidate['fields']);
                $candidates[$id] = $candidate;
            }
            if ($dryRun) {
                $pending[$keys[$id]] = Crypt::encryptString(PaymentRequestWriter::json($candidates[$id] ?? []));
                // 大批次中途被限流时，下一次预览无需从第一笔重新拉取。
                if (count($pending) === 10) {
                    Cache::putMany($pending, 120);
                    $pending = [];
                }
            }
        }
        if ($pending) Cache::putMany($pending, 120);

        return $candidates;
    }

    private function directoryNames(DingTalkClient $client): array
    {
        try {
            return array_column($client->fetchDirectoryUsers(false), 'name', 'userid');
        } catch (HttpExceptionInterface $e) {
            // 通讯录仅用于展示。缺权限时仍用绑定员工名或原 userid，不能据此跳过发起人的有效绑定校验。
            if (!in_array($e->getStatusCode(), [403, 502], true)) throw $e;

            return [];
        }
    }

    private function boundUsers(array $candidates, bool $lock): Collection
    {
        $ids = array_column($candidates, 'user_id');
        foreach ($candidates as $candidate) {
            $steps = $candidate['fields']['payload_json']['dingtalk']['approval_flow'] ?? [];
            foreach (DingTalkPaymentFlow::participantIds($steps) as $id) $ids[] = $id;
        }
        $staff = $this->bindings->staffQuery()->whereIn('b.dingtalk_userid', array_unique(array_filter($ids, 'strlen')));
        if ($lock) $staff->sharedLock();

        return $staff->get(['b.dingtalk_userid', 'u.legacy_id', 'u.nickname', 'u.username'])->keyBy('dingtalk_userid');
    }

    private function settleImported(array $row, ?object $operator): void
    {
        $config = app(SystemSettingService::class)->paymentRequestLedgerPosting();
        $post = !empty($config['enabled']) && !empty($config['allow_dingtalk_auto_post']) && !empty($row['pay_account_id']);
        $fields = $this->ledger->settlement($row['id'], false, $row['currency'], $row['amount'], $row['paid_at'],
            $row['pay_account_id'], $row['pay_account_name'], $post, $operator?->legacy_id);
        $fields['base_amount'] = $fields['base_paid_amount'];
        DB::table('erp_payment_requests')->where('id', $row['id'])->update($fields);
    }

    private function prepare(array $candidate, Collection $users, array $directory, ?object $account, Collection $currencies): array
    {
        $row = $candidate['fields'];
        $user = $users->get($candidate['user_id']);
        $reason = $candidate['reason'];
        // 顶层和费用行可能各自填币种。外部小计只有在币种唯一时才可作为本单原币金额。
        $row['currency'] = null;
        foreach ($candidate['currencies'] ?: [''] as $currency) {
            $match = $currency === '' ? $currencies->where('is_base', 1)
                : $currencies->filter(fn ($c) => $c->currency_code === $currency || $c->currency_name === $currency);
            if ($match->count() !== 1) {
                $reason ??= '审批币种未启用或无法唯一识别';
                $row['currency'] = null;
                break;
            }
            if ($row['currency'] && $row['currency'] !== $match->first()->currency_code) {
                $reason ??= '币种与金额单位或明细币种冲突，请核对钉钉原单';
                $row['currency'] = null;
                break;
            }
            $row['currency'] = $match->first()->currency_code;
        }
        if ($account && $account->currency !== $row['currency']) {
            $reason ??= '默认出款账户与审批币种不一致';
        }
        if (!$user || $candidate['user_id'] === '') {
            $reason = '发起人未绑定有效 ERP 员工';
        } else {
            $row['applicant_id'] = (int) $user->legacy_id;
            $row['applicant_name'] = PaymentRequestWriter::name($user);
        }
        if (isset($row['payload_json']['dingtalk'])) {
            $steps = $row['payload_json']['dingtalk']['approval_flow'];
            $row['payload_json']['dingtalk']['approval_flow'] = DingTalkPaymentFlow::resolve($steps, $directory, $users);
            // 仅配置里的正式账户能参与过账，不能从审批文本推断账户。
            if ($account) {
                $row['pay_account_id'] = $account->id;
                $row['pay_account_name'] = mb_substr($account->account_name, 0, 160);
            }
        }

        return [$row, $reason];
    }

    private function candidate(array $detail, string $id, string $code, array $settings, array $finance): array
    {
        $parsed = DingTalkPaymentForm::parse((array) ($detail['formComponentValues'] ?? []));
        $form = $parsed['values'];
        $items = $parsed['expense_items'];
        $amount = $parsed['amount'];
        $currencies = $parsed['currencies'];
        unset($parsed['values'], $parsed['amount'], $parsed['currencies']);
        $reason = $amount === null ? '缺少可唯一确定的有效报销或付款金额' : null;
        $title = DingTalkPaymentForm::text($detail['title'] ?? '');
        preg_match('/^(.+?)提交的(.+)$/u', $title, $match);
        // 未绑定的申请只在预览提示钉钉姓名，不按名字推断员工 ID。入库前由 prepare 覆盖成已绑定的 ERP 员工。
        $originator = DingTalkPaymentForm::text($detail['originatorName'] ?? $match[1] ?? '');
        $template = DingTalkPaymentForm::text($detail['processName'] ?? $detail['templateName'] ?? '');
        if ($template === '') $template = $match[2] ?? '钉钉报销';
        $template = DingTalkPaymentForm::summaryText($template);
        $businessId = mb_substr(DingTalkPaymentForm::text($detail['businessId'] ?? ''), 0, 128) ?: null;
        $method = $parsed['payment_method'];
        $entity = DingTalkPaymentForm::entity($form, $method, $settings['default_payment_entity'], $finance);
        $entity = mb_substr(DingTalkPaymentForm::summaryText($entity), 0, 160);
        $subject = $form['报销事由'] ?? $form['付款事由'] ?? $form['费用事由'] ?? $form['申请事由'] ?? $form['事由']
            ?? (DingTalkPaymentForm::itemTitle($items) ?: $title ?: '钉钉报销');
        $category = $form['费用类别'] ?? $form['费用类型'] ?? $form['支出类别'] ?? $form['报销类别'] ?? $form['付款类别']
            ?? (implode('、', array_unique(array_filter(array_column($items, 'category'), 'strlen'))) ?: $settings['default_expense_category']);
        $invoice = match ($form['发票类型'] ?? $form['发票种类'] ?? '') {
            '专票', '增值税专用发票' => '专票',
            '无需开票', '不开票' => '无需开票',
            default => '普票',
        };
        $paidAt = $this->paidAt($detail['finishTime'] ?? null);
        if (!$paidAt) $reason ??= '审批完成时间缺失或无效';
        $parsed['create_time'] = $this->parseDingTalkDateTime($detail['createTime'] ?? null);
        $parsed['finish_time'] = $paidAt;
        $parsed['approval_flow'] = DingTalkPaymentFlow::parse($detail);
        $payee = $parsed['payee'];
        $label = '钉钉单号：'.($businessId ?: $id);
        if ($payee['payee_name'] !== '') $label .= ' · '.DingTalkPaymentForm::summaryText($payee['payee_name']);

        return [
            'user_id' => is_scalar($detail['originatorUserId'] ?? null) ? (string) $detail['originatorUserId'] : '',
            'reason' => $reason, 'currencies' => $currencies,
            'fields' => [
                'source_type' => 'dingtalk', 'channel' => 'dingtalk', 'platform_name' => mb_substr($template, 0, 60),
                'dingtalk_instance_id' => $id, 'dingtalk_process_code' => $code, 'dingtalk_business_id' => $businessId,
                'dingtalk_template_name' => mb_substr($template, 0, 120),
                'title' => mb_substr(DingTalkPaymentForm::summaryText($subject), 0, 255),
                'applicant_name' => mb_substr(DingTalkPaymentForm::summaryText($originator), 0, 80),
                'expense_category' => mb_substr(DingTalkPaymentForm::summaryText($category), 0, 80),
                'department_name' => is_string($detail['originatorDeptName'] ?? null)
                    ? mb_substr(DingTalkPaymentForm::summaryText($detail['originatorDeptName']), 0, 120) : null,
                'payment_entity' => $entity, 'invoice_entity' => mb_substr(DingTalkPaymentForm::summaryText($form['发票抬头'] ?? $entity), 0, 160),
                'invoice_type' => $invoice, 'invoice_status' => $invoice === '无需开票' ? '无需开票' : '待收票',
                'amount' => $amount, 'paid_amount' => $amount, 'status' => 'paid',
                'paid_at' => $paidAt, 'paid_by_name' => '钉钉', 'need_receipt' => false,
                'pay_account_id' => null, 'pay_account_name' => $method !== '' && $settings['default_pay_account_id'] === null
                    ? mb_substr(DingTalkPaymentForm::summaryText($method), 0, 160) : null,
                'pay_remark' => mb_substr(DingTalkPaymentForm::summaryText($payee['remark']), 0, 500) ?: null,
                'related_type' => 'dingtalk', 'related_label' => mb_substr($label, 0, 255),
                'payload_json' => ['title' => mb_substr($title, 0, 255), 'status' => 'COMPLETED', 'result' => 'agree',
                    'finish_time' => $paidAt, 'paid_at_source' => 'finishTime', 'dingtalk' => $parsed],
            ],
        ];
    }

    private function paidAt(mixed $value): ?string
    {
        return $this->parseDingTalkDateTime($value);
    }

    private function parseDingTalkDateTime(mixed $value): ?string
    {
        return DingTalkDateTime::parse($value);
    }
}
