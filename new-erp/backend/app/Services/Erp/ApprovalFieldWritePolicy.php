<?php

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;

final class ApprovalFieldWritePolicy
{
    // 限定在付款业务表，避免通用审批登记、人员筛选或回写绕过付款单的财务可见性与过账校验。
    private const PAYMENT_PRIVATE_FIELDS = [
        'erp_payment_requests' => ['post_to_ledger', 'ledger_movement_id', 'pay_account_id', 'pay_account_name',
            'paid_by', 'paid_by_name', 'pay_remark', 'base_paid_amount', 'exchange_rate_id', 'business_exchange_rate', 'exchange_rate_date'],
        'erp_payment_request_refunds' => ['post_to_ledger', 'ledger_movement_id', 'refund_account_id', 'refund_account_name',
            'base_refund_amount', 'exchange_rate_id', 'business_exchange_rate', 'exchange_rate_date'],
        'erp_payment_request_logs' => ['content', 'meta_json', 'operator_id', 'operator_name'],
    ];

    public function isSensitive(string $field, ?string $table = null): bool
    {
        return strtolower($field) === 'legacy_payload'
            || in_array(strtolower($field), self::PAYMENT_PRIVATE_FIELDS[strtolower((string) $table)] ?? [], true)
            || preg_match('/password|secret|token|credential|payload_json|bank_account|pay_account_name|duplicate_fingerprint|cookie|private_key|api_key/i', $field) === 1;
    }

    /** @return list<string> */
    public function uniqueColumns(string $table): array
    {
        // 组合唯一索引的成员在 COLUMNS 中可能标成 MUL 或留空，需按索引逐列核对。
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->where('NON_UNIQUE', 0)->whereNotNull('COLUMN_NAME')
            ->pluck('COLUMN_NAME')->map(fn ($name) => strtolower($name))->unique()->values()->all();
    }

    /** @return array{allowed:bool,reason:?string} */
    public function evaluate(object $column, string $primaryKey, array $uniqueColumns = []): array
    {
        // 校验物理列而非前端字段别名。审批通过不代表拥有跳过领域状态机或账务校验的权限。
        $name = strtolower((string) $column->COLUMN_NAME);
        $extra = strtoupper((string) ($column->EXTRA ?? ''));
        $key = strtoupper((string) ($column->COLUMN_KEY ?? ''));
        $reason = match (true) {
            $name === strtolower($primaryKey), $key === 'PRI' => '主键列禁止回写。',
            str_contains($extra, 'AUTO_INCREMENT') => '自增列禁止回写。',
            (bool) preg_match('/\bGENERATED\b/', $extra) => '数据库生成列禁止回写。',
            $key === 'UNI', in_array($name, $uniqueColumns, true) => '唯一键字段禁止回写。',
            in_array($name, ['trade_type', 'is_default', 'is_retired', 'require_leaf_address', 'iso_code'], true),
            str_ends_with($name, '_scopes'), str_ends_with($name, '_json') => '治理字段和结构化配置须由专属业务入口维护。',
            $name === 'currency', str_ends_with($name, '_currency') => '币种字段受账务保护，禁止回写。',
            $name === 'status', str_ends_with($name, '_status'), (bool) preg_match('/(^|_)(step|stage|state|method)$/', $name)
                => '受业务状态机保护，需通过专属业务动作更新。',
            (bool) preg_match('/_(at|by|by_name|by_legacy_id)$/', $name) => '审计、生命周期或操作人字段由系统维护。',
            in_array($name, [
                'version', 'lock_version', 'business_version', 'idempotency_key', 'client_command_id',
            ], true) => '版本或幂等字段由系统维护。',
            $this->isSensitive($name, $column->TABLE_NAME ?? null), str_ends_with($name, '_snapshot'),
            in_array($name, ['form_data', 'structured_diffs', 'approval_requirements', 'approval_reasons', 'setting_value'], true)
                => '敏感凭证、内部数据或冻结快照禁止回写。',
            in_array($name, ['id', 'code', 'sn'], true), (bool) preg_match('/_(id|no|code|number)$/', $name)
                => '关联编号、单号或身份标识禁止回写。',
            (bool) preg_match('/amount|price|cost|balance|qty|quantity|stock|tax|rate|total|paid|discount|fee|money/', $name)
                => '受业务状态机/账务保护，需通过专属业务动作更新。',
            default => null,
        };

        return ['allowed' => $reason === null, 'reason' => $reason];
    }
}
