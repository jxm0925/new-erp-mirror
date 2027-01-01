<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\Sku;
use App\Services\Erp\Manufacturing\BomOptionDisplay;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** 搜索使用当前主关联，订单使用该行实际匹配的物料，避免 SKU 换绑后串用另一套选配。 */
final class SalesOrderOptionService
{
    public function __construct(
        private readonly ProductOrderConfigService $products,
        private readonly BomExplosionEngine $engine,
    ) {}

    public function forSkus(iterable $skus): array
    {
        return $this->forLines(collect($skus)->keyBy('id')->map(fn ($sku) => [
            'sku_id' => $sku['id'],
            'product_id' => $sku['product_id'],
            'item_id' => $sku['default_item_id'] ?? null,
        ]));
    }

    public function previewMaterialChanges(int $skuId, array $selected, ?SalesOrderLine $line = null): array
    {
        if ($line) {
            $productId = (int) $line->product_id;
            $itemId = (int) $line->item_id;
        } else {
            $sku = Sku::query()->where('status', 'enabled')->where('is_sale_item', true)->whereNotNull('sales_unit_id')
                ->whereHas('product', fn ($query) => $query->where('status', 'enabled'))->findOrFail($skuId);
            $productId = (int) $sku->product_id;
            $relations = $sku->itemRelations()->where('status', 'active')->where('is_primary', true)
                ->whereHas('item', fn ($query) => $query->where('status', 'enabled'))->get(['item_id', 'qty']);
            $itemId = $relations->count() === 1 && (float) $relations->first()->qty > 0 ? (int) $relations->first()->item_id : 0;
        }
        $bom = $productId && $itemId
            ? $this->engine->select($productId, $skuId, $itemId, requireMaterials: true, standardOnly: true)['bom'] : null;
        if (!$bom || !$bom->option_definitions_exists) {
            throw ValidationException::withMessages(['sku_id' => '可用选配已变化，请重新选择规格。']);
        }

        // 与 BOM 试算共用用料换算和动作顺序。销售只需变化摘要，不能透出整套用料、成本或工序提成。
        $base = app(LengthCutRequirementService::class)->resolveBomLines($bom, null);
        $preview = app(BomConditionRuleEvaluator::class)->previewDraft($base->all(), $bom->optionDefinitions->toArray(),
            $bom->conditionRules->toArray(), $selected, $itemId, $bom->routing_id);
        $material = static fn (?array $row) => $row ? Arr::only($row, ['component_item_name', 'component_item_code', 'qty', 'unit_name']) : null;
        return array_map(static fn ($diff) => [
            'type' => $diff['type'], 'before' => $material($diff['before']), 'after' => $material($diff['after']),
        ], $preview['diffs']);
    }

    /** 订单详情和草稿保存响应共用编辑元数据。合同展示只读冻结快照，不能用今日定义替换历史名称。 */
    public function decorateLines(iterable $lines): void
    {
        $profiles = $this->forLines($lines);
        foreach ($lines as $key => $line) {
            foreach ($profiles[$key] + BomOptionDisplay::forLine($line) as $name => $value) {
                $line->setAttribute($name, $value);
            }
            if (filled($line->bom_snapshot['name'] ?? null)) $line->setAttribute('default_bom_name', null);
        }
    }

    public function forLines(iterable $lines): array
    {
        $scopes = collect($lines)->map(fn ($line) => [
            'sku_id' => (int) ($line['sku_id'] ?? 0),
            'product_id' => (int) ($line['product_id'] ?? 0),
            'item_id' => (int) ($line['item_id'] ?? 0),
        ]);
        $modes = $this->products->resolveForProducts($scopes->pluck('product_id')->all());
        $versions = $this->engine->salesVersions($scopes);

        return $scopes->map(function (array $scope, $key) use ($modes, $versions) {
            $mode = $modes[$scope['product_id']] ?? [];
            $bom = $versions->get($key);
            $definitions = $bom?->optionDefinitions->map(fn ($option) => $option->only([
                'option_code', 'option_name', 'option_values', 'default_value', 'is_required', 'sort_order',
            ]))->all() ?? [];
            return [
                'product_electric_mode' => $mode['electric_mode'] ?? 'hidden',
                'product_need_pump_mode' => $mode['need_pump_mode'] ?? 'hidden',
                'default_bom_name' => $bom?->bom_name,
                'bom_option_definitions' => $definitions,
                // 有标准 BOM 但未定义选配时也可使用商品属性。两套定义互斥，商品属性不参与用料预览。
                'custom_options' => $definitions ? [] : ($mode['custom_options'] ?? []),
            ];
        })->all();
    }
}
