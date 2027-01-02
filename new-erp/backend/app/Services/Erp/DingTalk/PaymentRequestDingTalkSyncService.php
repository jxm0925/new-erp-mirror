<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\PaymentRequestLedgerService;
use App\Services\Erp\PaymentRequestWriter;
use App\Services\Erp\SystemSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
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
        'amount', 'currency', 'payment_entity', 'expense_category', 'invoice_type', 'paid_at', 'status', 'display_time',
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

    /**
     * 事件只提示实例有变化，不可信任通知中的结果、金额或模板。指标之外的返回字段不能直接写进 Stream 日志。
     * 网络/配置冲突抛给 Stream 重试，未订阅模板或无法入账的业务资料返回 skipped。
     */
    public function syncSingleInstance(
        string $instanceId, ?string $expectedProcessCode = null, string $trigger = 'stream', ?int $connectionVersion = null,
    ): array {
        $skip = ['sync_status' => 'skipped', 'target_status' => null];
        if (trim($instanceId) === '' || mb_strlen($instanceId) > 128) return $skip;
        try {
            $config = $this->config->paymentSyncConfig();
            $codes = $config['payment_sync']['process_codes'];
            if (!$config['ready'] || ($connectionVersion !== null && $connectionVersion !== $config['connection_version'])
                || ($expectedProcessCode !== null && !in_array($expectedProcessCode, $codes, true))) {
                return $skip;
            }
            $current = $this->storedRequests([$instanceId])->first();
            if ($current && (!in_array($current->dingtalk_process_code, $codes, true)
                || ($expectedProcessCode !== null && $expectedProcessCode !== $current->dingtalk_process_code))) {
                return $skip;
            }
            // 终态只读返回。即使后来已退款或人工改票，重放事件也不再请求原单、不再过账。
            if ($current && $current->status !== 'pending_approval') {
                return $this->previewFields((array) $current) + ['sync_status' => 'synced', 'reason' => null];
            }

            $config['finance'] = app(SystemSettingService::class)->group('finance');
            $client = $this->client->forPaymentVersions($config['connection_version'], $config['payment_version']);
            $detail = $client->getProcessInstance($instanceId);
            $code = $detail['processCode'] ?? '';
            if ($code === '') {
                // 部分详情缺模板编码。回查勾选模板在发起时段的 ID 清单，不能只凭事件里的编码写入财务单。
                $created = DingTalkDateTime::parse($detail['createTime'] ?? null);
                if (!$created) return $skip;
                $time = CarbonImmutable::parse($created, config('app.timezone'));
                foreach ($expectedProcessCode === null ? $codes : [$expectedProcessCode] as $template) {
                    $ids = $client->listProcessInstanceIds($template, $time->subMinute()->getTimestampMs(),
                        min($time->addMinute()->getTimestampMs(), now()->getTimestampMs()), allStatuses: true);
                    if (in_array($instanceId, $ids, true)) {
                        $code = $template;
                        break;
                    }
                }
                // 刚提交时清单索引可能尚未可见。明确属于其他模板的事件已在前面拦截。
                abort_if($code === '' && $expectedProcessCode !== null, 502, '钉钉审批实例暂未出现在模板清单。');
            }
            if (!in_array($code, $codes, true) || ($expectedProcessCode !== null && $code !== $expectedProcessCode)) return $skip;
            // 推送与详情索引可能短暂不同步。缺结论或实付时间必须等钉钉补齐，不能用本地时间代填。
            if (strtoupper($detail['status'] ?? '') === 'COMPLETED') {
                $result = strtolower(trim((string) ($detail['result'] ?? '')));
                abort_if($result === '' || ($result === 'agree' && !DingTalkDateTime::parse($detail['finishTime'] ?? null)),
                    502, '钉钉审批结论或完成时间暂未返回。');
            }
            $candidate = $this->candidate($detail, $instanceId, $code, $config['payment_sync'], $config['finance']['values']);
            if (!$candidate) return $skip;

            return $this->applyCandidates([$instanceId => $candidate], $config, false, null,
                $this->directoryNames($client), $trigger === 'stream' ? 'stream' : 'schedule')[0];
        } catch (QueryException) {
            abort(500, '钉钉同步数据库操作失败，请稍后重试。');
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
        $client = $this->client->forPaymentVersions($config['connection_version'], $config['payment_version']);
        $end = CarbonImmutable::now(DingTalkClient::TIMEZONE);
        $start = $end->subDays((int) ($data['days'] ?? 7));
        $selected = isset($data['instance_ids']) ? array_fill_keys($data['instance_ids'], true) : null;
        $instances = [];
        foreach ($settings['process_codes'] as $code) {
            foreach ($client->listProcessInstanceIds($code, $start->getTimestampMs(), $end->getTimestampMs(), allStatuses: true) as $id) {
                if ($selected === null || isset($selected[$id])) $instances[$id] = $code;
            }
        }

        // 钉钉清单按发起时间过滤，断线期间完结的旧单可能已在窗口外。自动补拉和预览限制额外复查量，
        // 手选则只核对清单中缺失的 ID，避免预览后新增待审单把已勾选的原单挤出前 200 条。
        $missing = $selected === null ? [] : array_diff_key($selected, $instances);
        if ($selected === null || $missing) {
            $pending = DB::table('erp_payment_requests')->where('source_type', 'dingtalk')
                ->where('status', 'pending_approval')->whereIn('dingtalk_process_code', $settings['process_codes'])
                ->whereNotNull('dingtalk_instance_id')->where('dingtalk_instance_id', '<>', '');
            if ($selected === null) {
                $pending->orderByDesc('id')->limit(200);
            } else {
                $pending->whereIn('dingtalk_instance_id', array_map('strval', array_keys($missing)));
            }
            foreach ($pending->pluck('dingtalk_process_code', 'dingtalk_instance_id') as $id => $code) {
                // 模板列的排序规则不区分大小写，取详情前仍要严格匹配当前勾选的模板和实例。
                if (!in_array($code, $settings['process_codes'], true)) continue;
                if ($selected === null || isset($selected[$id])) $instances[$id] ??= $code;
            }
        }
        abort_if($selected !== null && array_diff_key($selected, $instances), 409, '所选审批已不在当前同步范围，请重新预览。');
        $terminal = $this->storedRequests(array_keys($instances))->where('status', '!=', 'pending_approval');
        $candidates = $this->readCandidates($client, array_diff_key($instances, $terminal->all()), $config, $dryRun);
        $directory = !$dryRun && $candidates ? $this->directoryNames($client) : [];
        $items = $this->applyCandidates($candidates, $config, $dryRun, $operator, $directory, $operator ? 'manual' : 'schedule');
        foreach ($terminal as $row) {
            $items[] = $this->previewFields((array) $row) + ['sync_status' => 'synced', 'reason' => null];
        }

        foreach ($items as $item) $summary[$item['sync_status']]++;
        // 钉钉按发起时间列出 ID，完成顺序可能不同。混排新单、已同步单后再分页，相同时间用实例 ID 稳定排序。
        usort($items, static fn ($a, $b) => strcmp($b['display_time'] ?? '', $a['display_time'] ?? '')
            ?: strcmp($b['dingtalk_instance_id'], $a['dingtalk_instance_id']));
        $summary['total'] = count($items);
        $summary['items'] = array_slice($items, ($page - 1) * $size, $size);
        $summary['last_synced_at'] = DB::table('erp_payment_request_logs')->where('action', 'dingtalk_sync')->max('created_at');
        $summary['message'] = ($dryRun ? "待同步 {$summary['pending']} 笔" : "新增或推进 {$summary['imported']} 笔")
            ."，已同步 {$summary['synced']} 笔，跳过 {$summary['skipped']} 笔。";

        return $summary;
    }

    /**
     * 外部调用在事务外完成。所有入口先按连接与付款版本锁同一配置行，再锁原申请，最后才允许锁账户。
     * 即便手动补拉和推送同时拿到同一份审批，也只有首个事务能新增或从待审批推进到已付。
     */
    private function applyCandidates(
        array $candidates, array $config, bool $dryRun, ?object $operator, array $directory, string $trigger,
    ): array {
        return DB::transaction(function () use ($candidates, $config, $dryRun, $operator, $directory, $trigger) {
            $this->config->assertPaymentSyncCurrent($config, !$dryRun);
            $current = app(SystemSettingService::class)->group('finance', !$dryRun);
            abort_if($current['versions'] !== $config['finance']['versions'], 409, '付款配置已变更，请重新同步。');
            if (!$candidates) return [];

            $existing = $this->storedRequests(array_keys($candidates), !$dryRun);
            $currencies = DB::table('erp_finance_currencies')->where('status', 'enabled')
                ->get(['currency_code', 'currency_name', 'is_base']);
            $accountId = $config['payment_sync']['default_pay_account_id'];
            // 账户只在实付时校验。账户失效不能阻止同步驳回、撤回或审批进度。
            $account = $accountId === null ? null : DB::table('erp_finance_accounts')->where('id', $accountId)
                ->where('status', 'enabled')->whereIn('currency', $currencies->pluck('currency_code'))
                ->first(['id', 'account_name', 'currency']);
            $users = $this->boundUsers($candidates, !$dryRun);
            $items = [];
            foreach ($candidates as $id => $candidate) {
                $stored = $existing->get($id);
                if ($stored && $stored->status !== 'pending_approval') {
                    $items[] = $this->previewFields((array) $stored) + ['sync_status' => 'synced', 'reason' => null];
                    continue;
                }
                $status = $candidate['fields']['status'];
                $paid = $status === 'paid';
                [$row, $reason] = $this->prepare($candidate, $users, $directory, $paid ? $account : null, $currencies);
                if ($stored) {
                    $row['id'] = $stored->id;
                    $row['request_no'] = $stored->request_no;
                    // 原申请已有发起人和币种快照。离职或撤回时钉钉可能不再给完整表单，仍应能结束待办。
                    if (!$paid) {
                        $reason = null;
                        foreach (['amount', 'currency', 'applicant_id', 'applicant_name'] as $field) $row[$field] = $stored->$field;
                    } elseif ($stored->currency !== $row['currency'] || (int) $stored->applicant_id !== ($row['applicant_id'] ?? null)) {
                        $reason ??= '审批币种或申请人已变化，请核对原单';
                    }
                    if ($stored->dingtalk_process_code !== $row['dingtalk_process_code']) $reason = '审批模板与原单不一致';
                    if ($stored->post_to_ledger || $stored->ledger_movement_id !== null || $stored->paid_amount !== null
                        || $stored->paid_at !== null) {
                        $reason = '待审批单已存在付款记录，请核对台账';
                    }
                }
                if ($paid && $accountId !== null && !$account) $reason ??= '默认出款账户已不可用，请在同步配置中重新选择';
                if (!$reason && $paid && $stored) {
                    // 即使单据标志异常丢失，也不能覆盖原始流水或将曾过账的单据改成仅登记。
                    $posted = DB::table('erp_finance_account_movements')->where('source_type', 'payment_request')
                        ->where('source_id', $stored->id);
                    if (!$dryRun) $posted->sharedLock();
                    if ($posted->first(['id'])) $reason = '已有付款流水，请核对台账';
                }
                $state = match (true) {
                    $reason !== null => 'skipped',
                    $stored && $status === 'pending_approval' => 'synced',
                    $dryRun => 'pending',
                    default => 'imported',
                };
                if ($reason === null) {
                    try {
                        if (!$dryRun) {
                            $row['id'] = $this->persist($row, $stored, $operator, $trigger);
                        } elseif ($paid) {
                            $this->ledger->snapshot($row['currency'], $row['amount'], $row['paid_at']);
                        }
                    } catch (ValidationException $e) {
                        // 仅隔离本笔结算业务错误。编号规则、系统配置或数据库异常仍使整批回退。
                        if (!$paid || array_diff(array_keys($e->errors()), ['currency', 'exchange_rate', 'pay_account_id', 'amount'])) {
                            throw $e;
                        }
                        $state = 'skipped';
                        $reason = $e->validator->errors()->first();
                    }
                }
                if ($state === 'pending' && $stored) $reason = '待推进为'.PaymentRequestWriter::DINGTALK_STATES[$status];
                $items[] = $this->previewFields($row) + ['sync_status' => $state, 'reason' => $reason];
            }

            return $items;
        }, 3);
    }

    private function persist(array $row, ?object $stored, ?object $operator, string $trigger): int
    {
        // 使用外层事务中的保存点。一笔缺汇率时，其单号、日志和状态一并回退，不拖累同批其他有效申请。
        return DB::transaction(function () use ($row, $stored, $operator, $trigger) {
            if ($stored) {
                $this->writer->advanceDingTalk($stored, $row, $operator, $trigger);
            } else {
                $row['id'] = $this->writer->insert($row, $operator, $trigger);
            }
            if ($row['status'] === 'paid') $this->settleImported($row, $operator, $stored?->amount);

            return $row['id'];
        });
    }

    private function storedRequests(array $ids, bool $lock = false): Collection
    {
        $query = DB::table('erp_payment_requests')->where('source_type', 'dingtalk')
            ->whereIn('dingtalk_instance_id', array_map('strval', $ids))->orderBy('dingtalk_instance_id');
        if ($lock) $query->lockForUpdate();

        return $query->get([
            ...array_diff(self::SUMMARY_FIELDS, ['display_time']), 'source_type', 'lock_version',
            'paid_amount', 'post_to_ledger', 'ledger_movement_id', 'created_at',
            'payload_json->dingtalk->create_time as create_time', 'payload_json->dingtalk->finish_time as finish_time',
            'payload_json->dingtalk->payee->payee_name as payee_name',
            'payload_json->dingtalk->payment_method as payment_method',
            ...($lock ? ['payload_json->dingtalk->approval_flow as approval_flow'] : []),
            DB::raw("JSON_LENGTH(payload_json, '$.dingtalk.approval_flow') as approval_steps_count"),
        ])->keyBy('dingtalk_instance_id');
    }

    private function previewFields(array $row): array
    {
        $public = array_intersect_key($row, array_flip(self::SUMMARY_FIELDS)) + DingTalkPaymentForm::summary($row);
        $public['target_status'] = $row['status'];
        $public['display_time'] = $row['display_time'] ?? $row['paid_at']
            ?? $row['payload_json']['dingtalk']['finish_time'] ?? $row['payload_json']['dingtalk']['create_time']
            ?? DingTalkDateTime::parse($row['finish_time'] ?? null) ?? DingTalkDateTime::parse($row['create_time'] ?? null)
            ?? $row['created_at'] ?? null;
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
            $version = $config['connection_version'].':'.$config['payment_version'].':'.implode('-', $config['finance']['versions']);
            foreach ($instances as $id => $code) {
                $keys[$id] = 'erp:dingtalk:payment-preview:lifecycle:'.$version.':'.hash('sha256', $code."\0".$id);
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
            $candidate = $this->candidate($detail, (string) $id, $code, $config['payment_sync'], $config['finance']['values']);
            if (!$candidate) continue;
            if ($dryRun) $candidate['fields'] = $this->previewFields($candidate['fields']);
            $candidates[$id] = $candidate;
            // 审批中随时可能结束，下一次预览必须能立即看见待推进状态。
            if ($dryRun && $candidate['fields']['status'] !== 'pending_approval') {
                $pending[$keys[$id]] = Crypt::encryptString(PaymentRequestWriter::json($candidate));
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

    private function settleImported(array $row, ?object $operator, ?string $requestedAmount): void
    {
        $config = app(SystemSettingService::class)->paymentRequestLedgerPosting();
        $post = !empty($config['enabled']) && !empty($config['allow_dingtalk_auto_post']) && !empty($row['pay_account_id']);
        $fields = $this->ledger->settlement($row['id'], false, $row['currency'], $row['paid_amount'], $row['paid_at'],
            $row['pay_account_id'], $row['pay_account_name'], $post, $operator?->legacy_id);
        // 审批有可能调减实付金额。保留原始申请额及其本位币值，流水和实付金额只按最终通过数登记。
        $fields['base_amount'] = $requestedAmount !== null && $requestedAmount !== $row['paid_amount']
            ? $this->ledger->snapshot($row['currency'], $requestedAmount, $row['paid_at'])['base_amount']
            : $fields['base_paid_amount'];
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

    private function candidate(array $detail, string $id, string $code, array $settings, array $finance): ?array
    {
        if (isset($detail['processInstanceId']) && $detail['processInstanceId'] !== $id) return null;
        if (isset($detail['processCode']) && $detail['processCode'] !== '' && $detail['processCode'] !== $code) return null;
        $sourceStatus = strtoupper(trim((string) ($detail['status'] ?? '')));
        $result = strtolower(trim((string) ($detail['result'] ?? '')));
        $status = match ($sourceStatus) {
            'NEW', 'RUNNING' => 'pending_approval',
            'COMPLETED' => match ($result) {
                'agree' => 'paid',
                'refuse', 'refused' => 'rejected',
                default => null,
            },
            'TERMINATED', 'CANCELED', 'CANCELLED', 'DELETED' => 'withdrawn',
            default => null,
        };
        if (!$status) return null;
        $paid = $status === 'paid';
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
        $finish = DingTalkDateTime::parse($detail['finishTime'] ?? null);
        if ($paid && !$finish) $reason ??= '审批完成时间缺失或无效';
        $parsed['create_time'] = DingTalkDateTime::parse($detail['createTime'] ?? null);
        $parsed['finish_time'] = $finish;
        $parsed['approval_flow'] = DingTalkPaymentFlow::parse($detail);
        $decision = [];
        if ($status === 'rejected') {
            $reasonText = '钉钉审批驳回';
            foreach (array_reverse($parsed['approval_flow']) as $step) {
                if (in_array($step['result'], ['REFUSE', 'REFUSED'], true) && $step['remark'] !== '') {
                    $reasonText = $step['remark'];
                    break;
                }
            }
            $decision = ['rejected_at' => $finish ?? now(), 'rejected_by_name' => '钉钉审批', 'reject_reason' => mb_substr($reasonText, 0, 500)];
        } elseif ($status === 'withdrawn') {
            $decision = ['withdrawn_at' => $finish ?? now()];
        }
        $payee = $parsed['payee'];
        $label = '钉钉单号：'.($businessId ?: $id);
        if ($payee['payee_name'] !== '') $label .= ' · '.DingTalkPaymentForm::summaryText($payee['payee_name']);

        return [
            'user_id' => is_scalar($detail['originatorUserId'] ?? null) ? (string) $detail['originatorUserId'] : '',
            'reason' => $reason, 'currencies' => $currencies,
            'fields' => $decision + [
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
                'amount' => $amount, 'paid_amount' => $paid ? $amount : null, 'status' => $status,
                'paid_at' => $paid ? $finish : null, 'paid_by_name' => $paid ? '钉钉' : null, 'need_receipt' => false,
                'pay_account_id' => null, 'pay_account_name' => $paid && $method !== '' && $settings['default_pay_account_id'] === null
                    ? mb_substr(DingTalkPaymentForm::summaryText($method), 0, 160) : null,
                'pay_remark' => mb_substr(DingTalkPaymentForm::summaryText($payee['remark']), 0, 500) ?: null,
                'related_type' => 'dingtalk', 'related_label' => mb_substr($label, 0, 255),
                'payload_json' => ['title' => mb_substr($title, 0, 255), 'status' => $sourceStatus, 'result' => $result,
                    'finish_time' => $finish, 'paid_at_source' => $paid ? 'finishTime' : null, 'dingtalk' => $parsed],
            ],
        ];
    }
}
