<?php

namespace App\Services\Erp;

use App\Models\Erp\ProductOrderConfig;
use App\Models\Erp\Sku;
use Illuminate\Support\Facades\Validator;

final class ProductOrderConfigService
{
    public const RULES = [
        'electric_mode' => 'sometimes|required|string|in:hidden,optional,required',
        'need_pump_mode' => 'sometimes|required|string|in:hidden,optional,required',
    ];

    /** @return array<int, array{electric_mode: string, need_pump_mode: string, order_config_source: string}> */
    public function resolveForProducts(array $productIds): array
    {
        $ids = array_unique(array_filter(array_map('intval', $productIds), fn ($id) => $id > 0));
        if (!$ids) return [];

        $result = [];
        foreach (ProductOrderConfig::whereIn('product_id', $ids)->get() as $config) {
            $result[$config->product_id] = [
                'electric_mode' => $config->electric_mode,
                'need_pump_mode' => $config->need_pump_mode,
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
                'order_config_source' => $row ? 'sku_legacy' : 'default',
            ];
        }
        return $result;
    }

    public function saveForProduct(int $productId, ?string $electricMode, ?string $needPumpMode): ProductOrderConfig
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
        return ProductOrderConfig::updateOrCreate(['product_id' => $productId], $modes);
    }
}
