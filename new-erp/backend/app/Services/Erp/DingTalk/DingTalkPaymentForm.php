<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Domain\Finance\Money;
use App\Services\Erp\SystemSettingService;

/** 只解析表单值和附件白名单字段，绝不把原始控件、扩展值或下载链接直接写入付款单。 */
final class DingTalkPaymentForm
{
    private const PLACEHOLDERS = ['', '1', '11', '0', '00', '无', '-', '—'];

    public static function parse(array $components): array
    {
        $items = $totals = [];
        $top = self::fields($components);
        $files = $top['files'];
        $currencies = $top['currencies'];
        foreach ($components as $field) {
            if (($field['componentType'] ?? '') !== 'TableField' || ($field['bizAlias'] ?? '') === 'systemParam') continue;
            $ext = self::decode($field['extValue'] ?? null);
            foreach ((array) ($ext['statValue'] ?? []) as $stat) {
                $label = self::text($stat['label'] ?? '');
                if (self::amountLabel($label)) {
                    $totals[] = self::amount($label, $stat['num'] ?? null, $currencies);
                }
            }
            $rows = self::decode($field['value'] ?? []);
            if (!is_array($rows)) continue;
            foreach ($rows as $row) {
                $columns = self::decode($row['rowValue'] ?? $row);
                if (!is_array($columns)) continue;
                $line = self::fields($columns);
                $currencies = array_merge($currencies, $line['currencies']);
                $values = $line['values'];
                if (!$values && !$line['files']) continue;
                $files = array_merge($files, $line['files']);
                $items[] = [
                    'amount' => self::uniqueAmount($line['amounts']),
                    'category' => $values['报销类别'] ?? $values['费用类别'] ?? $values['支出类别'] ?? '',
                    'detail' => $values['费用明细'] ?? $values['费用说明'] ?? $values['报销事由'] ?? $values['事由'] ?? $values['备注'] ?? '',
                    'payee_name' => $values['收款人'] ?? $values['支付对象'] ?? $values['收款方'] ?? '',
                    'bank_name' => $values['开户行'] ?? $values['开户银行'] ?? '',
                    'bank_account' => $values['收款账号'] ?? $values['银行账户'] ?? $values['银行账号'] ?? '',
                    'attachments' => array_values($line['files']), 'form_fields' => $line['snapshot'],
                ];
            }
        }

        // 明细表按统计列取总额。任意一行可能只占本次报销的一部分，缺少可靠的整单金额时仍跳过。
        $form = $top['values'];

        return [
            'values' => $form, 'amount' => self::uniqueAmount($top['amounts'] ?: (count($totals) === 1 ? $totals : [])),
            'currencies' => array_values(array_unique($currencies)),
            'payment_method' => $form['付款方式'] ?? $form['付款账号'] ?? $form['企业账户'] ?? '',
            'payee' => self::payee($form, $items), 'expense_items' => $items,
            'attachments' => array_values($files), 'form_fields' => $top['snapshot'],
        ];
    }

    private static function fields(array $fields): array
    {
        $values = $snapshot = $files = $amounts = $currencies = [];
        foreach ($fields as $field) {
            if (!is_array($field)) continue;
            $alias = self::text($field['bizAlias'] ?? '');
            $name = self::text($field['label'] ?? $field['name'] ?? '');
            // 报销子表没有 componentType，实际发送 DDAttachment_xxx 等控件 key 和 label。
            $type = self::text($field['componentType'] ?? '');
            if ($type === '' && preg_match('/^([A-Za-z]+)_/', self::text($field['key'] ?? ''), $m)) $type = $m[1];
            if ($alias === 'systemParam' || $name === 'systemParam' || in_array($type, ['TableField', 'systemParam'], true)) continue;
            $value = $field['value'] ?? null;
            if (in_array($type, ['DDPhotoField', 'DDAttachment'], true) || in_array($name, ['附件', '图片'], true)) {
                $files = array_merge($files, self::attachments($value, $type === 'DDPhotoField' || $name === '图片'));
                continue;
            }
            $text = self::text($value);
            if ($name === '' || $text === '') continue;
            $values[$name] = $text;
            $snapshot[] = ['name' => $name, 'value' => $text, 'component_type' => $type, 'biz_alias' => $alias];
            // 钉钉模板的币种字段名可带付款、报销等前缀。所有明细和表头的标识一并核对，不能用后一个覆盖前一个。
            if (preg_match('/(?:币种|货币类型|货币代码|currency)[:：]?$/iu', preg_replace('/\s+/u', '', $name))) {
                $currency = strtoupper($text);
                $currencies[] = in_array($currency, ['人民币', '元', 'RMB'], true) ? 'CNY' : $currency;
            }
            if (self::amountLabel($name)) $amounts[] = self::amount($name, $value, $currencies);
        }

        return compact('values', 'snapshot', 'files', 'amounts', 'currencies');
    }

    private static function payee(array $form, array $items): array
    {
        $name = $form['支付对象'] ?? $form['收款人'] ?? $form['收款单位'] ?? $form['收款方'] ?? $form['供应商'] ?? '';
        $bank = $form['开户行'] ?? $form['开户银行'] ?? '';
        $account = $form['银行账户'] ?? $form['收款账号'] ?? $form['银行账号'] ?? '';
        if (in_array($name, self::PLACEHOLDERS, true)) {
            $distinct = static fn (string $key) => array_unique(array_diff(array_column($items, $key), self::PLACEHOLDERS));
            $names = $distinct('payee_name');
            if ($names) $name = implode('、', $names);
            // 多人或多账号只在明细按行展示，防止拼成一条并不存在的收款资料。占位原文仍保留在原始字段中。
            $banks = $distinct('bank_name');
            $accounts = $distinct('bank_account');
            if (count($names) <= 1 && count($accounts) <= 1 && count($banks) <= 1) {
                if (in_array($bank, self::PLACEHOLDERS, true) && $banks) $bank = reset($banks);
                if (in_array($account, self::PLACEHOLDERS, true) && $accounts) $account = reset($accounts);
            }
        }

        return [
            'payee_name' => $name, 'bank_name' => $bank, 'bank_account' => $account,
            'bank_remark' => $form['收款账号及开户行'] ?? '', 'pay_date' => $form['支付日期'] ?? $form['预计付款日期'] ?? '',
            'remark' => $form['备注'] ?? '', 'tax_amount' => $form['税额（元）'] ?? $form['税额(元)'] ?? $form['税额'] ?? '',
            'project' => $form['项目'] ?? '', 'customer' => $form['客户'] ?? '', 'supplier' => $form['供应商'] ?? '',
            'product' => $form['商品'] ?? '', 'record_time' => $form['入账时间'] ?? '',
        ];
    }

    public static function entity(array $form, string $method, string $default, ?array $finance = null): string
    {
        $finance ??= app(SystemSettingService::class)->group('finance')['values'];
        $entities = array_filter($finance['payment_entities'], fn ($item) => $item['enabled']);
        $rules = $finance['payment_entity_match_rules'];
        // 原单明确填写的主体优先，仅精确别名归一。不能把明确的抬头替换为付款方式推测值。
        foreach (['付款主体', '付款公司', '企业主体'] as $field) {
            if (in_array($form[$field] ?? '', self::PLACEHOLDERS, true)) continue;
            foreach ($entities as $item) {
                if (in_array($form[$field], $item['aliases'], true)) return $item['name'];
            }
            return $form[$field];
        }
        foreach ($entities as $item) {
            if (self::containsAny($method, [$item['name'], ...$item['dingtalk_keywords']])) return $item['name'];
        }
        foreach ($rules['supplemental_matches'] as $match) {
            if (self::containsAny($method, $match['keywords'])) return $match['entity'];
        }
        if (!self::containsAny($method, $rules['exclude_keywords']) && self::containsAny($method, $rules['company_keywords'])) {
            return $method;
        }
        return $rules['fallback_entity'] !== '' ? $rules['fallback_entity'] : $default;
    }

    private static function containsAny(string $source, array $words): bool
    {
        foreach ($words as $word) {
            if ($word !== '' && mb_stripos($source, $word) !== false) return true;
        }
        return false;
    }

    public static function itemTitle(array $items): string
    {
        $titles = [];
        foreach ($items as $item) {
            $parts = array_unique(array_filter([$item['category'], $item['detail']], 'strlen'));
            if ($parts) $titles[] = implode('：', $parts);
            if (count($titles) === 2) break;
        }
        if (!$titles) return '';
        $suffix = count($items) > 1 ? '等'.count($items).'笔' : '';

        return mb_substr(implode('；', $titles), 0, 255 - mb_strlen($suffix)).$suffix;
    }

    /** 同步日志和预览共用这一小组字段，禁止把整个原单或收款对象透传过去。 */
    public static function summary(array $row): array
    {
        $ding = $row['payload_json']['dingtalk'] ?? [];

        return [
            'payee_name' => self::summaryText($ding['payee']['payee_name'] ?? $row['payee_name'] ?? ''),
            'payment_method' => self::summaryText($ding['payment_method'] ?? $row['payment_method'] ?? ''),
            'approval_steps_count' => isset($ding['approval_flow']) ? count($ding['approval_flow']) : (int) ($row['approval_steps_count'] ?? 0),
        ];
    }

    /** 账号可能被写进自由文本、付款方式或收款人。只有授权详情的原单字段保留完整数字。 */
    public static function summaryText(string $text): string
    {
        return preg_replace('/\d(?:[\s\p{Z}－-]*\d){7,}/u', '****', self::clean($text));
    }

    private static function clean(string $value): string
    {
        // 也拦截自由文本中粘贴的转义 URL、编码 URL 或带签名的相对下载地址。
        $value = str_replace('\/', '/', $value);
        return trim(preg_replace('~(?:https?:)?//\S+|https?%3A%2F%2F\S+|(?<!\S)\S*[?&](?:[\w-]*(?:token|signature)|sign)=\S+~iu', '', $value));
    }

    private static function decode(mixed $value): mixed
    {
        if (!is_string($value)) return $value;
        $value = trim($value);
        if ($value === '' || !in_array($value[0], ['[', '{'], true)) return $value;

        return json_decode($value, true, 64, JSON_BIGINT_AS_STRING) ?? $value;
    }

    public static function text(mixed $value): string
    {
        $value = self::decode($value);
        if (is_bool($value)) return $value ? '是' : '否';
        if (is_scalar($value)) return self::clean((string) $value);
        if (!is_array($value)) return '';
        if (!array_is_list($value)) {
            return self::text($value['label'] ?? $value['name'] ?? $value['text'] ?? $value['value'] ?? '');
        }
        $parts = array_map(self::text(...), $value);

        return implode(' / ', array_unique(array_filter($parts, 'strlen')));
    }

    private static function attachments(mixed $value, bool $photo): array
    {
        $files = [];
        $value = self::decode($value);
        if (!$value) return [];
        foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $file) {
            if (is_string($file) && trim($file) !== '') $file = ['fileName' => $file];
            if (!is_array($file) || !$file) continue;
            $name = self::text($file['fileName'] ?? $file['name'] ?? '');
            $id = self::text($file['fileId'] ?? '');
            $space = self::text($file['spaceId'] ?? '');
            $size = $file['fileSize'] ?? $file['size'] ?? null;
            // 纯图片 URL 没有可长期引用的文件名，保留份数即可，不从带签名路径猜文件名。
            $metadata = [
                'file_name' => $name ?: ($photo ? '图片' : '附件'),
                'file_type' => self::text($file['fileType'] ?? $file['type'] ?? ''),
                'file_size' => is_numeric($size) && $size >= 0 ? (int) $size : null,
                'file_id' => $id ?: null, 'space_id' => $space ?: null,
            ];
            if ($id !== '') $files['file:'.$space.':'.$id] = $metadata;
            else $files[] = $metadata;
        }

        return $files;
    }

    private static function amountLabel(string $name): bool
    {
        $label = preg_replace('/\s+|[（(]元[）)]$/u', '', trim($name));

        return in_array($label, ['报销金额', '报销总额', '报销总金额', '总报销金额', '报销金额合计', '付款金额', '付款总额',
            '付款总金额', '总付款金额', '支付金额', '实付金额', '申请金额', '合计金额', '总金额', '金额'], true);
    }

    private static function uniqueAmount(array $amounts): ?string
    {
        return count(array_unique($amounts)) === 1 ? $amounts[0] : null;
    }

    /** 不从标题、账号或其他数字字段猜金额，拒绝负数、精度溢出及不规范的千位分隔。 */
    private static function amount(string $label, mixed $value, array &$currencies): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
        if (is_float($value) && (!is_finite($value) || abs($value) >= 1e13)) return null;
        $value = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR) : trim((string) $value);
        if (preg_match('/[（(]\s*元\s*[）)]$/u', $label) || preg_match('/^[￥¥]|元$/u', $value)) {
            $currencies[] = 'CNY';
        }
        if (!preg_match('/^[￥¥]?\s*((?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.[0-9]{1,2})?)\s*元?$/uD', $value, $m)) return null;
        $amount = Money::settle(str_replace(',', '', $m[1]));

        return $amount !== '0.00' && strlen($amount) <= 19 ? $amount : null;
    }
}
