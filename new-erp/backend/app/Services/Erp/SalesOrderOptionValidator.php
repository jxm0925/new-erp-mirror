<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrderLine;
use Illuminate\Validation\ValidationException;

final class SalesOrderOptionValidator
{
    public function __construct(
        private readonly SalesOrderOptionService $options,
        private readonly BomConditionRuleEvaluator $evaluator,
    ) {}

    /**
     * 草稿允许缺选，任何阶段都不允许越界选值。预检收集逐项结果，写入时遇到同一错误直接中止事务。
     * 仅返回待合并的配置列，不改订单模型，避免预检意外回写或覆盖已冻结的生产快照。
     */
    public function prepare(iterable $lines, bool $requireComplete = true, ?callable $precheck = null): array
    {
        $profiles = $this->options->forLines($lines);
        $updates = [];
        foreach ($lines as $index => $line) {
            $number = $line['line_no'];
            $profile = $profiles[$index];
            $configuration = $line instanceof SalesOrderLine ? $line->bomConfiguration() : $line['configuration_snapshot'];
            $check = static function (string $code, string $field, bool $passed, string $label, string $problem) use ($number, $index, $precheck): void {
                if ($precheck) {
                    $precheck("LINE_{$number}_{$code}", $passed, "第 {$number} 行{$label}配置符合要求", "第 {$number} 行{$problem}", "lines.{$number}.{$field}");
                } elseif (!$passed) {
                    throw ValidationException::withMessages(["lines.{$index}.{$field}" => "第 {$number} 行{$problem}"]);
                }
            };

            $definitions = $profile['bom_option_definitions'];
            if ($definitions) {
                // 与实际展开共用默认值和旧电气列的语义映射。展示名只能来自命中的版本，不信任客户提交的中文名。
                try {
                    $selected = $this->evaluator->resolveOptions($definitions, $configuration, checkRequired: false);
                } catch (ValidationException $error) {
                    $check('BOM_OPTIONS', 'configuration_snapshot.'.array_key_first($error->errors()), false, '选配', $error->getMessage());
                    continue;
                }
                if ($requireComplete) {
                    foreach ($definitions as $definition) {
                        $code = $definition['option_code'];
                        $name = $definition['option_name'];
                        $check('BOM_'.$code, 'configuration_snapshot.bom_options.'.$code,
                            !$definition['is_required'] || isset($selected[$code]), $name, "必须选择{$name}");
                    }
                }
                $configuration['bom_options'] = $selected;
                $configuration['bom_option_labels'] = array_column($definitions, 'option_name', 'option_code');
                $configuration['electric'] = $selected['electric'] ?? null;
                $configuration['need_pump'] = $this->pumpValue($selected['need_pump'] ?? null);
                if (mb_strlen((string) $configuration['electric']) > 80) {
                    $check('ELECTRIC_LENGTH', 'electric', false, '工作电压', '工作电压不能超过 80 个字符');
                }
            } else {
                unset($configuration['bom_options'], $configuration['bom_option_labels']);
                if ($requireComplete) {
                    $check('ELECTRIC', 'electric', $profile['product_electric_mode'] !== 'required' || filled($configuration['electric'] ?? null),
                        '电压', '必须填写电压');
                    $check('PUMP', 'need_pump', $profile['product_need_pump_mode'] !== 'required' || isset($configuration['need_pump']),
                        '原水泵控制', '必须选择原水泵控制');
                }
            }

            $updates[$index] = [
                'configuration_snapshot' => $configuration,
                'electric' => $configuration['electric'] ?? null,
                'need_pump' => $configuration['need_pump'] ?? null,
                'sku_snapshot' => array_replace((array) $line['sku_snapshot'], [
                    'electric_mode' => $profile['product_electric_mode'],
                    'need_pump_mode' => $profile['product_need_pump_mode'],
                ]),
            ];
        }

        return $updates;
    }

    private function pumpValue(?string $value): ?bool
    {
        if ($value === null) return null;
        foreach (BomConditionRuleEvaluator::PUMP_VALUES as $index => $aliases) {
            if (in_array(strtolower($value), $aliases, true)) return $index === 0;
        }
        return null;
    }
}
