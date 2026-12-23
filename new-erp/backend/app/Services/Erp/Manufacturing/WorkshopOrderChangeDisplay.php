<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\SalesOrderChange;

/** 销售审计记录只投影为车间执行信息。原标签、影响说明和完整快照均不下发。 */
final class WorkshopOrderChangeDisplay
{
    public const EXCLUDED = [
        'unit_price', 'discount_rate', 'tax_rate', 'price_tax_mode', 'freight_amount', 'carrier_fee',
        'payment_method_id', 'funding_policy_id', 'funding_policy_snapshot', 'payment_terms_snapshot',
        'agreed_deposit_amount', 'pay_type', 'transaction_mode', 'currency', 'platform', 'platform2',
        'platform_buyer_id', 'sales_channel_id', 'channel_type_snapshot', 'origin_order_no', 'external_order_no',
        'sales_user_legacy_id', 'is_share', 'share_user', 'order_source', 'valid_days', 'customer_kind',
        'trade_type', 'order_time', 'business_exchange_rate',
    ];

    private const LABELS = [
        'order_qty' => '订单行数量', 'sku_id' => '规格', 'product_id' => '商品',
        'line_added' => '新增订单行', 'line_removed' => '删除订单行', 'fulfillment_method' => '备货方式',
        'electric' => '电压', 'need_pump' => '原水泵控制', 'is_customized' => '普通定制',
        'is_special_customized' => '特殊定制', 'special_custom_description' => '特殊定制说明',
        'configuration_snapshot' => '生产配置', 'confirmed_drawing_revision_ids' => '客户确认图纸',
        'required_delivery_date' => '要求交期', 'is_delay' => '是否延期', 'delay_date' => '延期发货日期',
        'is_urgent' => '是否加急', 'order_remark' => '订单备注', 'line_remark' => '本行备注',
        'customer_remark' => '客户备注', 'logistics_requirement' => '物流要求', 'is_self_pickup' => '是否自提',
        'carrier_id' => '指定物流', 'pcs' => '件数', 'gw' => '毛重（kg）', 'vol' => '体积（m³）',
        'si_date' => '截单时间', 'cy_date' => '截关时间', 'cargo_ready_date' => '货好时间',
        'customer_name' => '客户名称', 'contact_name' => '收货联系人', 'contact_phone' => '联系电话',
        'address' => '收货地址', 'customer_id' => '客户档案', 'customer_contact_id' => '收货联系人',
        'customer_address_id' => '收货地址', 'country_id' => '收货国家', 'province_id' => '收货省份',
        'city_id' => '收货城市', 'area_id' => '收货区县',
    ];

    /** 先在同一变更、同一行内消除镜像字段。不同变更单上的同一字段须保留完整时间顺序。 */
    public static function items(SalesOrderChange $change, array $lines, array $carriers): array
    {
        $diffs = (array) $change->structured_diffs;
        $fields = [];
        foreach ($diffs as $diff) {
            if (is_string($diff['semantic_key'] ?? null)) {
                $fields[(int) ($diff['line_id'] ?? 0)][$diff['semantic_key']] = true;
            }
        }
        $items = $seen = [];
        foreach ($diffs as $index => $diff) {
            $key = $diff['semantic_key'] ?? null;
            $scope = $diff['scope'] ?? null;
            if (! is_string($key) || in_array($key, self::EXCLUDED, true) || ! in_array($scope, ['header', 'line'], true)) continue;
            $lineId = $scope === 'line' ? (int) ($diff['line_id'] ?? 0) : 0;
            $present = $fields[$lineId] ?? [];
            if (match ($key) {
                'customer_id' => isset($present['customer_name']),
                'customer_contact_id' => isset($present['contact_name']) || isset($present['contact_phone']),
                'customer_address_id' => isset($present['full_address']) || isset($present['address']),
                default => false,
            }) continue;

            $field = match ($key) {
                'remark' => $scope === 'line' ? 'line_remark' : 'order_remark',
                'full_address' => 'address',
                'default_carrier_id' => 'carrier_id',
                default => $key,
            };
            if (! isset(self::LABELS[$field])) continue;
            $line = $lines[$lineId] ?? null;
            $before = $diff['before'] ?? null;
            $after = $diff['after'] ?? null;
            if ($field === 'configuration_snapshot') {
                $labels = self::snapshot($line->configuration_snapshot ?? null)['bom_option_labels'] ?? [];
                [$before, $after] = self::configurationDiff($before, $after, $present, (array) $labels);
            } else {
                $before = self::value($field, $before, $carriers);
                $after = self::value($field, $after, $carriers);
            }
            $before = self::safeText($before);
            $after = self::safeText($after);
            if ($before === $after && ! in_array($field, ['sku_id', 'product_id', 'confirmed_drawing_revision_ids'], true)) continue;
            if ($before === '' && $after === '') continue;
            if (in_array($field, ['carrier_id', 'address', 'order_remark'], true)) {
                $identity = [$lineId, $field, $field === 'carrier_id' ? null : $before, $after];
                if (in_array($identity, $seen, true)) continue;
                $seen[] = $identity;
            }
            // 新增行还没有正式 ID，删除行可能已经不在当前订单里。历史标签只读行号。
            $lineNo = null;
            if ($scope === 'line') {
                preg_match('/^第\s*(\d+)\s*行/u', (string) ($diff['label'] ?? ''), $matches);
                $lineNo = (int) ($matches[1] ?? $diff['line_no'] ?? $line->line_no ?? 0);
            }
            $items[] = [
                'key' => 'change-'.$change->id.'-'.$index, 'field' => $field, 'label' => self::LABELS[$field],
                'before' => $before !== '' ? $before : '（空）', 'after' => $after !== '' ? $after : '（空）',
                'change_id' => (int) $change->id, 'applied_at' => $change->applied_at?->toDateTimeString(),
                'operator' => $change->operator, 'line_id' => $scope === 'line' ? $lineId : null, 'line_no' => $lineNo,
            ];
        }
        return $items;
    }

    private static function value(string $field, mixed $value, array $carriers = []): string
    {
        if ($field === 'confirmed_drawing_revision_ids') {
            $ids = is_string($value) && str_starts_with(trim($value), '[') ? self::snapshot($value) : $value;
            if (is_array($ids)) {
                return implode('、', array_map(fn ($id) => '图纸版本 #'.$id, array_filter($ids, 'is_numeric')));
            }
        }
        // 审计服务把表头布尔 false 存成空字符串，不能显示成「（空）」。
        if (in_array($field, ['is_urgent', 'is_delay', 'is_self_pickup'], true) && ($value === '' || $value === null)) return '否';
        if (! is_scalar($value)) return '';
        $text = is_bool($value) ? (string) (int) $value : trim((string) $value);
        if ($text === '') return '';
        return match ($field) {
            'line_added', 'line_removed' => self::addedLine($text),
            'is_delay', 'is_urgent', 'is_self_pickup', 'is_customized', 'is_special_customized', 'need_pump' =>
                match (strtolower($text)) {
                    '1', 'true', 'yes', '是', '需要', '需控原水泵', '需要控制水泵' => '是',
                    '0', 'false', 'no', '否', '无需控制原水泵', '不需要', '不需要控制水泵' => '否',
                    default => $text,
                },
            'fulfillment_method' => match ($text) {
                'auto' => '自动分配', 'inventory' => '库存现货', 'production' => '工厂自产', 'purchase' => '外购',
                default => $text,
            },
            'carrier_id' => is_numeric($text) ? ((int) $text > 0 ? ($carriers[(int) $text] ?? '物流公司 #'.$text) : '') : $text,
            'order_qty' => self::number($text),
            default => $text,
        };
    }

    /** 新增行摘要同时含 SKU 和报价。只取约定的生产段，不能直接转发审计文本。 */
    private static function addedLine(string $text): string
    {
        $out = [];
        $drawings = false;
        foreach (preg_split('/[；;]/u', $text) as $index => $part) {
            $part = trim($part);
            if ($part === '' || self::sensitive($part)) continue;
            if (str_starts_with($part, '客户确认图纸')) $drawings = true;
            if ($index === 0 || preg_match('/^(数量|电压|原水泵控制|普通定制|特殊定制|客户确认图纸)/u', $part)
                || ($drawings && preg_match('/\bV\d+/u', $part))) {
                $out[] = $part;
            }
        }
        return implode('；', $out);
    }

    /** 备注、选配名称等可能含销售手填的报价片段。历史快照与已生效记录走同一出口。 */
    public static function safeText(string $text): string
    {
        $text = trim($text);
        if ($text === '' || ! self::sensitive($text)) return $text;
        $parts = preg_split('/[；;\r\n]+| · /u', $text);
        return implode('；', array_filter($parts, fn ($part) => ! self::sensitive($part)));
    }

    private static function sensitive(string $text): bool
    {
        return (bool) preg_match('/单价|折扣|税率|含税|运费|付款|定金|币种|买家|提成|报价|汇率|共享|金额|价格|收款条款|支付方式|快递费/u', $text)
            || (bool) preg_match('/\b(?:'.implode('|', self::EXCLUDED).')\b/i', $text);
    }

    private static function snapshot(mixed $value): array
    {
        if (is_string($value)) $value = json_decode($value, true);
        return is_array($value) ? $value : [];
    }

    private static function configurationDiff(mixed $before, mixed $after, array $present, array $labels): array
    {
        $left = self::configuration(self::snapshot($before), $present, $labels);
        $right = self::configuration(self::snapshot($after), $present, $labels);
        $old = $new = [];
        foreach ($left + $right as $key => $_) {
            if (($left[$key] ?? null) === ($right[$key] ?? null)) continue;
            if (isset($left[$key])) $old[] = $left[$key];
            if (isset($right[$key])) $new[] = $right[$key];
        }
        return [implode('；', $old), implode('；', $new)];
    }

    private static function configuration(array $data, array $present, array $labels): array
    {
        $result = [];
        $options = self::snapshot($data['bom_options'] ?? []);
        $labels = (array) ($data['bom_option_labels'] ?? []) + $labels;
        foreach (['electric', 'need_pump', 'is_customized', 'is_special_customized', 'special_custom_description'] as $key) {
            $value = $options[$key] ?? $data[$key] ?? null;
            unset($options[$key]);
            if (isset($present[$key])) continue;
            $text = self::value($key, $value);
            if ($text !== '') $result[$key] = self::LABELS[$key].'：'.$text;
        }
        foreach ($options as $code => $value) {
            if (is_array($value)) {
                $code = $value['code'] ?? $value['option_code'] ?? $code;
                $label = $value['label'] ?? $value['name'] ?? $value['option_name'] ?? null;
                $value = $value['value'] ?? $value['option_value'] ?? null;
            } else {
                $label = null;
            }
            if (! is_scalar($code) || isset($present[$code]) || isset($result[$code])) continue;
            $label ??= $labels[$code] ?? $code;
            if (! is_scalar($label)) continue;
            $label = trim((string) $label);
            if (self::sensitive((string) $code) || self::sensitive($label) || ! is_scalar($value)) continue;
            $text = is_bool($value) ? ($value ? '是' : '否') : trim((string) $value);
            if ($text !== '' && ! self::sensitive($text)) $result['option:'.$code] = $label.'：'.$text;
        }
        $cuts = self::cutRequirements((array) ($data['cut_requirements'] ?? []));
        if ($cuts) $result['cut_requirements'] = '下料要求：'.implode('、', $cuts);
        return $result;
    }

    private static function cutRequirements(array $requirements): array
    {
        $cuts = [];
        foreach ($requirements as $cut) {
            if (is_string($cut) && ! self::sensitive($cut)) $cuts[] = $cut;
            if (! is_array($cut)) continue;
            $parts = [$cut['component_item_name'] ?? $cut['component_item_code'] ?? (isset($cut['component_item_id']) ? '物料 #'.(int) $cut['component_item_id'] : null)];
            $dimensions = array_filter([$cut['cut_length_mm'] ?? null, $cut['cut_width_mm'] ?? null, $cut['cut_thickness_mm'] ?? null], 'is_numeric');
            if ($dimensions) $parts[] = implode('×', array_map(self::number(...), $dimensions)).' mm';
            if (isset($cut['piece_qty'])) $parts[] = '× '.self::number($cut['piece_qty']).' 件';
            if (isset($cut['total_length_mm'])) $parts[] = '总长 '.self::number($cut['total_length_mm']).' mm';
            if (isset($cut['qty'])) $parts[] = '用量 '.self::number($cut['qty']);
            if (isset($cut['allow_cut_rotation'])) $parts[] = $cut['allow_cut_rotation'] ? '可旋转' : '不可旋转';
            $parts[] = $cut['remark'] ?? null;
            $text = implode(' ', array_filter($parts, fn ($part) => is_scalar($part) && $part !== '' && ! self::sensitive((string) $part)));
            if ($text !== '') $cuts[] = $text;
        }
        return $cuts;
    }

    private static function number(mixed $value): string
    {
        return is_numeric($value) ? (rtrim(rtrim(number_format((float) $value, 8, '.', ''), '0'), '.') ?: '0') : '';
    }
}
