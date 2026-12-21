<?php

namespace App\Services\Erp;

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
            return [
                'product_electric_mode' => $mode['electric_mode'] ?? 'hidden',
                'product_need_pump_mode' => $mode['need_pump_mode'] ?? 'hidden',
                'default_bom_name' => $bom?->bom_name,
                'bom_option_definitions' => $bom?->optionDefinitions->map(fn ($option) => $option->only([
                    'option_code', 'option_name', 'option_values', 'default_value', 'is_required', 'sort_order',
                ]))->all() ?? [],
            ];
        })->all();
    }
}
