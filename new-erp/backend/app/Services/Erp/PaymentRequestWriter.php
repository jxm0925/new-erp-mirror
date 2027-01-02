<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Services\Erp\DingTalk\DingTalkPaymentForm;
use App\Services\Erp\DingTalk\DingTalkPaymentFlow;
use Illuminate\Support\Facades\DB;

final class PaymentRequestWriter
{
    public const DINGTALK_STATES = [
        'pending_approval' => '审批中', 'paid' => '已付款', 'rejected' => '已驳回', 'withdrawn' => '已撤回',
    ];

    public function __construct(private readonly DocumentNumberService $numbers) {}

    /** ERP 和钉钉在调用方事务中共用序号与日志。钉钉并发重入由实例唯一键作最终裁决。 */
    public function insert(array $fields, ?object $operator = null, string $trigger = 'manual'): int
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('付款申请必须在事务内写入。');
        }
        $ding = $fields['source_type'] === 'dingtalk';
        $fields['request_no'] = $this->numbers->next('payment_request', 'FK');
        $fields['duplicate_fingerprint'] = $this->fingerprint($fields);
        $dingMeta = $ding ? DingTalkPaymentForm::summary($fields) + [
            'trigger' => $trigger,
            'dingtalk_business_id' => $fields['dingtalk_business_id'] ?? null,
            'dingtalk_template_name' => $fields['dingtalk_template_name'] ?? null,
        ] : [];
        $fields['payload_json'] = self::json($fields['payload_json']);
        $fields['created_at'] = $fields['updated_at'] = now();
        $id = DB::table('erp_payment_requests')->insertGetId($fields);
        $this->log($id, $ding ? 'dingtalk_sync' : 'create', null, $fields['status'], $operator,
            ($ding ? '同步钉钉申请，'.self::DINGTALK_STATES[$fields['status']] : '提交付款申请').'，金额 '.$fields['amount'].' '.$fields['currency'],
            ['source_type' => $fields['source_type'], 'channel' => $fields['channel'], 'amount' => $fields['amount'],
                'dingtalk_instance_id' => $fields['dingtalk_instance_id'] ?? null, 'lock_version' => 1] + $dingMeta);

        return $id;
    }

    /** 同步服务已锁定原单。主状态、日志与后续实付过账必须同事务成败。 */
    public function advanceDingTalk(object $current, array $row, ?object $operator, string $trigger): void
    {
        if (DB::transactionLevel() < 1 || $current->source_type !== 'dingtalk' || $current->status !== 'pending_approval') {
            throw new \LogicException('只可在事务内推进钉钉待审批申请。');
        }
        $query = DB::table('erp_payment_requests')->where('id', $current->id)
            ->where('status', 'pending_approval')->where('lock_version', $current->lock_version);
        if ($row['status'] === 'pending_approval') {
            // 进度通知可能重复。只替换审批流，保留最初的金额、表单和其他快照，也不变更单据版本。
            $steps = $row['payload_json']['dingtalk']['approval_flow'];
            $previous = json_decode($current->approval_flow ?? '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];
            if ($steps && !DingTalkPaymentFlow::regresses($previous, $steps)) {
                $query->update(['payload_json->dingtalk->approval_flow' => $steps]);
            }
            return;
        }

        // 申请金额保留原始快照，钉钉最终通过的金额写入实付。发票归属、退款等独立财务事实不可覆盖。
        $changes = array_intersect_key($row, array_flip([
            'status', 'paid_amount', 'paid_at', 'paid_by_name', 'pay_account_id', 'pay_account_name',
            'rejected_at', 'rejected_by_name', 'reject_reason', 'withdrawn_at',
        ]));
        $changes['payload_json'] = self::json($row['payload_json']);
        $changes['lock_version'] = $current->lock_version + 1;
        $changes['updated_at'] = now();
        abort_unless($query->update($changes) === 1, 409, '钉钉申请状态已变化，请重新同步。');
        $this->log($current->id, 'dingtalk_sync', $current->status, $row['status'], $operator,
            '钉钉审批进度更新为'.self::DINGTALK_STATES[$row['status']], [
                'trigger' => $trigger, 'lock_version' => $changes['lock_version'], 'paid_amount' => $row['paid_amount'],
                'dingtalk_instance_id' => $row['dingtalk_instance_id'],
                'approval_steps_count' => count($row['payload_json']['dingtalk']['approval_flow']),
            ]);
    }

    public function log(int $id, string $action, ?string $from, string $to, ?object $user, string $content, array $meta): void
    {
        DB::table('erp_payment_request_logs')->insert([
            'payment_request_id' => $id, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'operator_id' => $user?->legacy_id, 'operator_name' => $user ? self::name($user)
                : (($meta['trigger'] ?? '') === 'stream' ? '钉钉实时同步' : '钉钉自动补拉'),
            'content' => $content, 'meta_json' => self::json($meta), 'created_at' => now(),
        ]);
    }

    public static function name(object $user): string
    {
        return mb_substr((string) ($user->nickname ?: $user->username), 0, 80);
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fingerprint(array $fields): string
    {
        $payload = $fields['payload_json'];
        $platform = mb_strtolower(trim($fields['platform_name']));
        $keys = match ($fields['channel']) {
            'platform' => [$platform, mb_strtolower(trim($payload['account_name']))],
            'bank' => [preg_replace('/[\s-]+/u', '', $payload['bank_account'])],
            'phone' => array_column($payload['phones'], 'phone_number'),
            default => [$platform, Money::settle((string) $fields['amount'])],
        };
        if ($fields['channel'] === 'phone') {
            sort($keys, SORT_STRING);
        }

        return hash('sha256', self::json([$fields['channel'], $keys]));
    }
}
