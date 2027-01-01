<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\Product;
use App\Models\Erp\ProductionPerformanceBinding;
use App\Models\Erp\ProductionPerformanceTemplate;
use Illuminate\Validation\ValidationException;

/**
 * 模板兜底计酬方式：商品分类（本级 → 逐级上级）→ 默认模板 → 无。
 * BOM 节点上的 override/zero 优先于这里（见 BomOperationStandardService）。
 * 模板里没有的工序不算“已配置”，继续往下一层找；工单生成时快照结果，模板后改不追溯。
 */
final class ProductionPerformanceRateResolver
{
    private const MAX_DEPTH = 10;

    /**
     * 模板、节点、位置、导入和定制共用同一套精度与互斥约束。旧客户端只有比例。
     * 先检查原始小数再交给 BCMath，直接 bcadd 会把越界精度无声截断。
     */
    public static function normalizePricing(array $row, string $path, string $label, bool $allowZeroRate = false): array
    {
        if (($row['performance_mode'] ?? 'override') !== 'override') {
            return ['pricing_mode' => null, 'performance_rate' => null, 'fixed_unit_price' => null];
        }
        $pricing = $row['pricing_mode'] ?? 'sales_ratio';
        if (! in_array($pricing, ['sales_ratio', 'fixed_piece_rate'], true)) {
            throw ValidationException::withMessages(["$path.pricing_mode" => $label.'计酬方式不正确。']);
        }
        $fixed = $pricing === 'fixed_piece_rate';
        $field = $fixed ? 'fixed_unit_price' : 'performance_rate';
        $scale = $fixed ? 4 : 6;
        $value = $row[$field] ?? null;
        // JSON 小数可能被 PHP 转为科学计数法，只有未丢精度的数值才可转回十进制。
        if (is_float($value) && is_finite($value) && round($value, $scale) === $value) {
            $value = number_format($value, $scale, '.', '');
        }
        if ((! is_int($value) && ! is_string($value)) || ! is_numeric($value)
            || ! preg_match('/^\d+(?:\.\d{1,'.$scale.'})?$/D', (string) $value)
            || bccomp((string) $value, $fixed ? '99999999.9999' : '1', $scale) > 0
            || (($fixed || ! $allowZeroRate) && bccomp((string) $value, '0', $scale) <= 0)) {
            $message = $fixed ? '固定计件单价须大于 0 且不超过 99999999.9999 元，最多 4 位小数。'
                : ($allowZeroRate ? '比例须在 0% 到 100% 之间' : '指定比例须大于 0% 且不超过 100%').'，小数比例最多 6 位。';
            throw ValidationException::withMessages(["$path.$field" => $label.$message]);
        }
        return ['pricing_mode' => $pricing, 'performance_rate' => $fixed ? null : bcadd((string) $value, '0', 6),
            'fixed_unit_price' => $fixed ? bcadd((string) $value, '0', 4) : null];
    }

    /** BOM 自身工序及半成品位置共用同一优先级，zero 明确阻断模板兜底。 */
    public function resolvePerformanceRate(string $mode, mixed $rate, ?array $fallback, ?string $pricingMode = null, mixed $fixedUnitPrice = null): array
    {
        $empty = ['pricing_mode' => 'sales_ratio', 'rate' => null, 'fixed_unit_price' => null, 'source' => 'missing', 'template' => null];
        if ($mode === 'zero') return ['rate' => '0.000000', 'source' => 'zero'] + $empty;
        if ($mode !== 'override') return ($fallback ?? []) + $empty;
        if ($pricingMode === 'fixed_piece_rate') {
            return ['pricing_mode' => $pricingMode, 'fixed_unit_price' => $fixedUnitPrice === null ? null : bcadd((string) $fixedUnitPrice, '0', 4),
                'source' => $fixedUnitPrice === null ? 'missing' : 'bom'] + $empty;
        }
        return $rate === null ? $empty : ['rate' => bcadd((string) $rate, '0', 6), 'source' => 'bom'] + $empty;
    }

    /** 所有建包入口都取已冻结节点，不能为了补单价而在开工时重查今天的模板。 */
    public static function packingSnapshot(array $node): array
    {
        $mode = $node['pricing_mode'] ?? 'sales_ratio';
        return ['pricing_mode_snapshot' => $mode,
            'performance_rate_snapshot' => $mode === 'sales_ratio' ? ($node['performance_rate'] ?? null) : null,
            'fixed_unit_price_snapshot' => $mode === 'fixed_piece_rate' ? ($node['fixed_unit_price'] ?? null) : null];
    }

    /**
     * 按销售对象分类解析：有商品档案取商品分类，没有商品时取物料分类；分类缺失直接走默认模板。
     * @return array<int, array{pricing_mode: string, rate: ?string, fixed_unit_price: ?string, source: string, template: array}> 以 operation_id 为键
     */
    public function forItem(?int $itemId, ?int $productId): array
    {
        $categoryId = $productId ? Product::query()->whereKey($productId)->value('category_id')
            : ($itemId ? Item::query()->whereKey($itemId)->value('category_id') : null);
        $chain = [];
        $seen = [];
        while ($categoryId && count($chain) < self::MAX_DEPTH && ! isset($seen[$categoryId])) {
            $seen[$categoryId] = true;
            $chain[] = (int) $categoryId;
            $categoryId = ItemCategory::query()->whereKey($categoryId)->value('parent_id');
        }
        $keys = array_merge(array_map(fn ($id) => ProductionPerformanceBinding::categoryKey($id), $chain), [ProductionPerformanceBinding::DEFAULT_KEY]);
        $bindings = ProductionPerformanceBinding::query()->with('template.lines')->whereIn('binding_key', $keys)->get()->keyBy('binding_key');
        $rates = [];
        foreach ($keys as $key) {
            $template = $bindings->get($key)?->template;
            if (! $template || $template->status !== 'enabled') continue;
            $source = $key === ProductionPerformanceBinding::DEFAULT_KEY ? 'default' : 'category';
            foreach ($template->lines as $line) {
                $operationId = (int) $line->operation_id;
                // 越靠前（越具体）的层级优先；已命中的工序不被上级或默认覆盖。
                $rates[$operationId] ??= ['source' => $source, 'template' => $this->meta($template)]
                    + $this->resolvePerformanceRate('override', $line->performance_rate, null, $line->pricing_mode, $line->fixed_unit_price);
            }
        }
        return $rates;
    }

    /** 默认模板（用于“从模板快速填入”等展示）。 */
    public function defaultTemplate(): ?array
    {
        $template = ProductionPerformanceBinding::query()->with('template')->where('binding_key', ProductionPerformanceBinding::DEFAULT_KEY)->first()?->template;
        return $template && $template->status === 'enabled' ? $this->meta($template) : null;
    }

    private function meta(ProductionPerformanceTemplate $template): array
    {
        return ['id' => (int) $template->id, 'template_name' => $template->template_name, 'business_version' => (int) $template->business_version];
    }
}
