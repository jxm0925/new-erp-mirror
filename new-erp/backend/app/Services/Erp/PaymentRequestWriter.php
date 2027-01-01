<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Services\Erp\DingTalk\DingTalkPaymentForm;
use Illuminate\Support\Facades\DB;

final class PaymentRequestWriter
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    /** ERP 和钉钉在调用方事务中共用序号与日志。钉钉并发重入由实例唯一键作最终裁决。 */
    public function insert(array $fields, ?object $operator = null): int
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('付款申请必须在事务内写入。');
        }
        $ding = $fields['source_type'] === 'dingtalk';
        $fields['request_no'] = $this->numbers->next('payment_request', 'FK');
        $fields['duplicate_fingerprint'] = $this->fingerprint($fields);
        $dingMeta = $ding ? DingTalkPaymentForm::summary($fields) + [
            'dingtalk_business_id' => $fields['dingtalk_business_id'] ?? null,
            'dingtalk_template_name' => $fields['dingtalk_template_name'] ?? null,
        ] : [];
        $fields['payload_json'] = self::json($fields['payload_json']);
        $fields['created_at'] = $fields['updated_at'] = now();
        $id = DB::table('erp_payment_requests')->insertGetId($fields);
        $this->log($id, $ding ? 'dingtalk_sync' : 'create', null, $fields['status'], $operator,
            ($ding ? '同步钉钉已付款单据' : '提交付款申请').'，金额 '.$fields['amount'].' '.$fields['currency'],
            ['source_type' => $fields['source_type'], 'channel' => $fields['channel'], 'amount' => $fields['amount'],
                'dingtalk_instance_id' => $fields['dingtalk_instance_id'] ?? null, 'lock_version' => 1] + $dingMeta);

        return $id;
    }

    public function log(int $id, string $action, ?string $from, string $to, ?object $user, string $content, array $meta): void
    {
        DB::table('erp_payment_request_logs')->insert([
            'payment_request_id' => $id, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'operator_id' => $user?->legacy_id, 'operator_name' => $user ? self::name($user) : '钉钉定时同步',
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
