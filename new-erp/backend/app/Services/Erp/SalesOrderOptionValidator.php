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
     * BOM 和旧电气项的草稿仍允许缺选；通用属性在首次保存时即须完整，之后才能安全沿用冻结值。
     * 仅返回待合并的配置列，不改订单模型，避免预检意外回写或覆盖已冻结的生产快照。
     */
    public function prepare(iterable $lines, bool $requireComplete = true, ?callable $precheck = null, array $productDrafts = []): array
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
            $switch = $productDrafts[$index] ?? null;
            if ($switch) {
                if (!$definitions) {
                    $check('BOM_OPTIONS', 'configuration_snapshot.bom_options', false, '选配', '当前没有 BOM 选配，请刷新后重试');
                    continue;
                }
                // 切换时只按本次显式提交的选项和 BOM 默认值解析，不能让旧商品电气值隐式选中同名条件。
                unset($configuration['bom_option_source'], $configuration['bom_option_labels'], $configuration['electric'], $configuration['need_pump']);
            }
            $frozenProduct = ($configuration['bom_option_source'] ?? null) === 'product';
            // 行同步中的未改值快照可以继续改价和备注。提交确认用锁定的订单行复核，禁止自动切换用料语义。
            if ($definitions && (($line instanceof SalesOrderLine && $frozenProduct) || ($switch === false && !$frozenProduct))) {
                $check('BOM_OPTIONS', 'configuration_snapshot.bom_options', false, '选配', '已启用 BOM 选配，请先选择“改用当前 BOM 选配”');
                continue;
            }
            if ($definitions && !$frozenProduct) {
                // 与实际展开共用默认值和旧电气列的语义映射。展示名只能来自命中的版本，不信任客户提交的中文名。
                try {
                    $selected = $this->evaluator->resolveOptions($definitions, $configuration, checkRequired: false);
                } catch (ValidationException $error) {
                    $check('BOM_OPTIONS', 'configuration_snapshot.'.array_key_first($error->errors()), false, '选配', $error->getMessage());
                    continue;
                }
                if ($requireComplete || $switch) {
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
                if (!$frozenProduct) {
                    // 商品选配只记录合同约定，不映射电气列，也不进入 BOM 条件规则。
                    $configuration = $this->productOptions($profile['custom_options'], $configuration, $check);
                }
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

    private function productOptions(array $definitions, array $configuration, callable $check): array
    {
        $input = $configuration['bom_options'] ?? [];
        if (!is_array($input) || array_diff(array_keys($input), array_column($definitions, 'option_code'))) {
            $check('CUSTOM_OPTIONS', 'configuration_snapshot.bom_options', false, '选配', '商品选配已变化，请按当前属性重新选择');
            return $configuration;
        }
        if (!$definitions) {
            unset($configuration['bom_options'], $configuration['bom_option_labels']);
            return $configuration;
        }

        $selected = [];
        foreach ($definitions as $definition) {
            $code = $definition['option_code'];
            $name = $definition['option_name'];
            $field = 'configuration_snapshot.bom_options.'.$code;
            $value = $input[$code] ?? $definition['default_value'];
            if ($value === null) {
                $check('CUSTOM_'.$code, $field, !$definition['is_required'], $name, "必须填写{$name}");
                continue;
            }
            $value = is_string($value) ? trim($value) : '';
            $valid = $value !== '' && mb_strlen($value) <= 100 && !preg_match('/[\x00-\x1f\x7f]/', $value)
                && ($definition['allow_custom'] || in_array($value, $definition['option_values'], true));
            $check('CUSTOM_'.$code, $field, $valid, $name, "{$name}的选值无效，请重新填写");
            if ($valid) $selected[$code] = $value;
        }
        $configuration['bom_options'] = $selected;
        $configuration['bom_option_labels'] = array_column($definitions, 'option_name', 'option_code');
        $configuration['bom_option_source'] = 'product';
        return $configuration;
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
