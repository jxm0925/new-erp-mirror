<?php

namespace App\Services\Erp;

use App\Models\Erp\ProductOrderConfig;
use App\Models\Erp\Sku;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ProductOrderConfigService
{
    // 任意选值可能使快照被识别为库存、采购、包裹记录或字段差异，连带屏蔽其他选配。
    private const REDACTION_RECORD_KEYS = [
        'settlement_mode', 'kind', 'quantity_on_hand', 'average_unit_cost', 'business_type', 'document_type',
        'source_type', 'target_type', 'object_code', 'source_business_type', 'purchase_order_id', 'purchase_order_item_id',
        'purchase_receipt_id', 'source_contract_amount', 'package_no', 'package_sequence', 'shipment_id', 'tracking_no',
        'package_type', 'semantic_key', 'field', 'field_key', 'field_name', 'field_path', 'path',
        'before', 'after', 'value', 'key', 'label',
    ];

    public const RULES = [
        'electric_mode' => 'sometimes|required|string|in:hidden,optional,required',
        'need_pump_mode' => 'sometimes|required|string|in:hidden,optional,required',
        'custom_options' => 'sometimes|array|list|max:20',
    ];

    /** @return array<int, array{electric_mode: string, need_pump_mode: string, custom_options: array, order_config_source: string}> */
    public function resolveForProducts(array $productIds): array
    {
        $ids = array_unique(array_filter(array_map('intval', $productIds), fn ($id) => $id > 0));
        if (!$ids) return [];

        $result = [];
        foreach (ProductOrderConfig::whereIn('product_id', $ids)->get() as $config) {
            $result[$config->product_id] = [
                'electric_mode' => $config->electric_mode,
                'need_pump_mode' => $config->need_pump_mode,
                'custom_options' => $config->custom_options_json ?? [],
                'order_config_source' => 'product',
            ];
        }

        // 显式“不启用”也必须覆盖旧 SKU。只有尚未保存商品配置的档案才分字段取最严格模式，
        // 不能按单个 SKU 取整组值，否则会漏掉其他规格要求的电压或水泵控制。
        $missing = array_diff($ids, array_keys($result));
        if (!$missing) return $result;

        $legacy = Sku::query()->whereIn('product_id', $missing)->where('status', 'enabled')
            ->select('product_id')
            ->selectRaw("MAX(CASE electric_mode WHEN 'required' THEN 2 WHEN 'optional' THEN 1 ELSE 0 END) AS electric_rank")
            ->selectRaw("MAX(CASE need_pump_mode WHEN 'required' THEN 2 WHEN 'optional' THEN 1 ELSE 0 END) AS pump_rank")
            ->groupBy('product_id')->toBase()->get()->keyBy('product_id');
        $modes = ['hidden', 'optional', 'required'];
        foreach ($missing as $id) {
            $row = $legacy->get($id);
            $result[$id] = [
                'electric_mode' => $modes[$row->electric_rank ?? 0],
                'need_pump_mode' => $modes[$row->pump_rank ?? 0],
                'custom_options' => [],
                'order_config_source' => $row ? 'sku_legacy' : 'default',
            ];
        }
        return $result;
    }

    public function saveForProduct(int $productId, ?string $electricMode, ?string $needPumpMode, ?array $customOptions = null): ProductOrderConfig
    {
        // 旧客户端只改商品基础信息时保留两个有效值；新商品无启用 SKU，自然回落为 hidden。
        if ($electricMode === null || $needPumpMode === null) {
            $current = $this->resolveForProducts([$productId])[$productId];
            $electricMode ??= $current['electric_mode'];
            $needPumpMode ??= $current['need_pump_mode'];
        }

        $modes = Validator::make([
            'electric_mode' => $electricMode,
            'need_pump_mode' => $needPumpMode,
        ], self::RULES)->validate();
        // 未传表示旧客户端只编辑了其他字段，只有显式空数组才清空选配。
        if ($customOptions !== null) $modes['custom_options_json'] = $this->normalizeOptions($customOptions);
        return ProductOrderConfig::updateOrCreate(['product_id' => $productId], $modes);
    }

    private function normalizeOptions(array $options): array
    {
        Validator::make(['custom_options' => $options], [
            'custom_options' => self::RULES['custom_options'],
            'custom_options.*' => 'array:option_code,option_name,option_values,default_value,is_required,allow_custom,sort_order',
            'custom_options.*.option_code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/D',
                'distinct:strict', 'not_in:electric,need_pump,constructor,prototype'],
            'custom_options.*.option_name' => ['required', 'string', 'max:40', 'not_regex:/[\x00-\x1f\x7f]/'],
            'custom_options.*.option_values' => 'present|array|list|max:100',
            'custom_options.*.option_values.*' => ['required', 'string', 'max:100', 'not_regex:/[\x00-\x1f\x7f]/'],
            'custom_options.*.default_value' => ['nullable', 'string', 'max:100', 'not_regex:/[\x00-\x1f\x7f]/'],
            'custom_options.*.is_required' => 'sometimes|boolean:strict',
            'custom_options.*.allow_custom' => 'sometimes|boolean:strict',
            'custom_options.*.sort_order' => 'sometimes|integer:strict|between:0,4294967295',
        ], [
            'custom_options.*.option_code.regex' => '选配编码须以小写字母开头，仅限小写字母、数字与下划线，最多 40 位。',
            'custom_options.*.option_code.distinct' => '选配编码不能重复。',
            'custom_options.*.option_code.not_in' => '该编码为系统保留字，请更换选配编码。',
            'custom_options.*.option_name.required' => '请填写选配名称。',
            'custom_options.*.option_values.max' => '每个选配属性最多设置 100 个选项值。',
            'custom_options.*.option_values.*.required' => '选项值不能为空。',
        ], [
            'custom_options' => '通用下单选配属性',
            'custom_options.*.option_code' => '选配编码',
            'custom_options.*.option_name' => '选配名称',
            'custom_options.*.option_values' => '选项列表',
            'custom_options.*.option_values.*' => '选项值',
            'custom_options.*.default_value' => '默认值',
            'custom_options.*.is_required' => '是否必填',
            'custom_options.*.allow_custom' => '允许自定义输入',
            'custom_options.*.sort_order' => '排序',
        ])->validate();

        // 编码会成为销售快照中的对象键。复用现有两层成本脱敏策略，避免配置能保存而建单或读取时选值被静默剔除。
        $inventory = app(InventoryAmountVisibilityService::class);
        $sales = app(SalesCostVisibilityService::class);
        $redact = static fn (array $row) => $inventory->redact(
            $sales->redact($row), inventory: true, procurement: true, package: true, sales: true
        );
        $visible = $redact(array_fill_keys(array_column($options, 'option_code'), true));
        $names = [];
        foreach ($options as $index => $row) {
            if (!isset($visible[$row['option_code']]) || in_array($row['option_code'], self::REDACTION_RECORD_KEYS, true)) {
                throw ValidationException::withMessages(["custom_options.$index.option_code" => '该编码与受保护的成本字段冲突，请改用其他选配编码。']);
            }
            $name = trim($row['option_name']);
            $label = ['label' => $name, 'value' => '1'];
            $attributes = ['name' => $name, 'option_name' => $name];
            if ($redact($label) !== $label || $redact($attributes) !== $attributes) {
                throw ValidationException::withMessages(["custom_options.$index.option_name" => '该名称与受保护的成本字段冲突，请改用其他选配名称。']);
            }
            if (isset($names[$name])) {
                throw ValidationException::withMessages(["custom_options.$index.option_name" => '选配名称不能重复。']);
            }
            $names[$name] = true;
            $values = array_values(array_unique(array_map('trim', $row['option_values'])));
            $custom = $row['allow_custom'] ?? false;
            $default = trim((string) ($row['default_value'] ?? ''));
            if (!$custom && !$values) {
                throw ValidationException::withMessages(["custom_options.$index.option_values" => '请填写至少一个选项值，或允许自定义输入。']);
            }
            if (!$custom && $default !== '' && !in_array($default, $values, true)) {
                throw ValidationException::withMessages(["custom_options.$index.default_value" => '默认值必须属于该属性的选项值。']);
            }
            $options[$index] = [
                'option_code' => $row['option_code'], 'option_name' => $name, 'option_values' => $values,
                'default_value' => $default === '' ? null : $default,
                'is_required' => $row['is_required'] ?? false, 'allow_custom' => $custom,
                'sort_order' => $row['sort_order'] ?? $index,
            ];
        }
        usort($options, static fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);
        return $options;
    }
}
