<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\SalesOrderLine;

/** 只读下单或生产时冻结的名称和选值，避免 BOM 后续改名影响车间展示及销售变更比对。 */
final class BomOptionDisplay
{
    public static function forLine(?object $line): array
    {
        return self::fromSnapshot($line->configuration_snapshot ?? null, $line->electric ?? null, $line->need_pump ?? null);
    }

    public static function forWorkOrder(?array $info, mixed $bomSnapshot): array
    {
        return $info === null ? self::fromSnapshot($bomSnapshot) : [
            'bom_option_items' => $info['bom_option_items'],
            'bom_options_text' => $info['bom_options_text'],
            'config_summary' => $info['config_summary'],
        ];
    }

    /** @return array{bom_option_items: list<array{code:string,label:string,value:string,text:string}>, bom_options_text:?string, config_summary:?string} */
    public static function fromSnapshot(mixed $snapshot, ?string $electric = null, ?bool $needPump = null): array
    {
        if (is_string($snapshot)) $snapshot = json_decode($snapshot, true);
        $options = $snapshot['bom_options'] ?? $snapshot['resolved_bom_options'] ?? [];
        $labels = $snapshot['bom_option_labels'] ?? [];
        $values = [];
        foreach (is_array($options) ? $options : [] as $key => $value) {
            $code = trim((string) $key);
            if ($code === '' || ! is_scalar($value)) continue;
            if (is_bool($value)) $value = $code === 'need_pump' ? self::pumpLabel($value) : (int) $value;
            $value = trim((string) $value);
            if ($value !== '') $values[$code] = $value;
        }

        $electric = trim((string) $electric);
        $pump = self::pumpLabel($needPump);
        if (! $values) {
            // 老订单保留原有电气标签，不把兼容列伪装成销售新选的 BOM 条件。
            return ['bom_option_items' => [], 'bom_options_text' => null,
                'config_summary' => implode(' · ', array_filter([$electric, $pump])) ?: null];
        }

        // 兼容列与选配可能同时存在。按编码只补缺项，电气项在前，其余沿用快照顺序。
        if ($electric === '' && is_scalar($snapshot['electric'] ?? null)) $electric = trim((string) $snapshot['electric']);
        if ($pump === null && is_bool($snapshot['need_pump'] ?? null)) $pump = self::pumpLabel($snapshot['need_pump']);
        $values = ['electric' => $values['electric'] ?? $electric, 'need_pump' => $values['need_pump'] ?? $pump] + $values;
        $items = [];
        foreach ($values as $code => $value) {
            if ($value === null || $value === '') continue;
            $code = (string) $code;
            $label = is_string($labels[$code] ?? null) ? trim($labels[$code]) : '';
            $label = $label !== '' ? $label : match ($code) {
                'electric' => '工作电压', 'need_pump' => '是否控原水泵', default => $code,
            };
            $text = in_array($code, ['electric', 'need_pump'], true) ? $value : $label.'：'.$value;
            $items[] = compact('code', 'label', 'value', 'text');
        }
        $text = implode(' · ', array_column($items, 'text'));
        return ['bom_option_items' => $items, 'bom_options_text' => $text, 'config_summary' => $text];
    }

    public static function pumpLabel(?bool $needPump): ?string
    {
        return $needPump === null ? null : ($needPump ? '需控原水泵' : '无需控制原水泵');
    }

    /** 技术资料及工单特殊要求在没有动态选配时沿用原来的用语。 */
    public static function requirementParts(?SalesOrderLine $line, array $items): array
    {
        return $items ? array_column($items, 'text') : array_filter([
            $line?->electric ? '电压：'.$line->electric : null, $line?->need_pump ? '配水泵' : null,
        ]);
    }
}
