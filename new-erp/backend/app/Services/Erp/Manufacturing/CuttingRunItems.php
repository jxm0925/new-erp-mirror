<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use Illuminate\Database\Eloquent\Builder;

/** 自由开料的原料、产出共用数量管理口径，无需 BOM 或可采购、可生产标志。 */
final class CuttingRunItems
{
    use ProductionActor;

    private function categories(): Builder
    {
        return ItemCategory::query()->where('management_scope', 'factory')->where('category_type', 'item')->where('status', 'enabled');
    }

    public function materialCategories(array $filters): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $query = $this->categories()->select(ItemCategory::TREE_COLUMNS)
            ->when($keyword !== '', fn ($q) => $q->where('category_name', 'like', "%{$keyword}%"))
            ->orderBy('sort_order')->orderBy('id');
        return $this->page($query, $filters, fn ($row) => $row->toArray());
    }

    private function categoryIds(?int $root): array
    {
        $parents = $this->categories()->pluck('parent_id', 'id');
        if (!$root) return $parents->keys()->all();
        if (!$parents->has($root)) return [];
        $children = $parents->mapToGroups(fn ($parent, $id) => [(int) $parent => $id]);
        $queue = [$root];
        $seen = [];
        while ($queue) {
            $id = array_pop($queue);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            foreach ($children[$id] ?? [] as $child) $queue[] = $child;
        }
        return array_keys($seen);
    }

    private function eligible(bool $output): Builder
    {
        return Item::query()->where('erp_items.status', 'enabled')->where('erp_items.management_scope', 'factory')
            ->where('erp_items.is_stock_item', true)->whereNotIn('erp_items.item_type', ['office_consumable', 'service'])
            ->where(fn ($q) => $q->whereNull('erp_items.manufacturing_strategy')->orWhere('erp_items.manufacturing_strategy', '!=', 'phantom'))
            ->whereRaw("COALESCE(erp_items.material_management_mode, 'quantity') = 'quantity'")
            ->whereRaw("COALESCE(erp_items.serial_tracking_mode, IF(erp_items.is_serial_managed, 'required', 'none')) = 'none'")
            ->whereHas('unit', fn ($q) => $q->where('status', 'enabled')->when($output, fn ($q) => $q->whereRaw('CHAR_LENGTH(unit_name) <= 30')));
    }

    /** 与候选使用相同条件，并在挑选 FIFO 余额前锁住物料和当前基本单位。 */
    public function lockItem(int $id, bool $output): Item
    {
        $item = $this->eligible($output)->lockForUpdate()->find($id);
        if (!$item || !$this->categories()->sharedLock()->find($item->category_id)) {
            $this->fail('cutting_item_invalid', '请选择启用的工厂库存物料，仅支持按数量管理且不跟踪序列号的非虚拟件。');
        }
        $unit = $item->unit()->where('status', 'enabled')->sharedLock()->first();
        if (!$unit || !$unit->unit_name || ($output && mb_strlen($unit->unit_name) > 30)) {
            $this->fail('unit_invalid', '请核对物料的基本计量单位。');
        }
        return $item->setRelation('unit', $unit);
    }

    public function outputItems(array $filters): array
    {
        return $this->items($filters, true);
    }

    public function materialCandidates(array $filters): array
    {
        return $this->items($filters, false);
    }

    private function items(array $filters, bool $output): array
    {
        $ids = $this->categoryIds(isset($filters['category_id']) ? (int) $filters['category_id'] : null);
        $query = $this->eligible($output)->whereIn('erp_items.category_id', $ids)
            ->with(['unit.standardUnit', 'category:id,category_name'])->select('erp_items.*');
        if (!$output) {
            $query->leftJoinSub(app(MaterialIssueService::class)->freeStockTotals($ids), 'free', 'free.item_id', '=', 'erp_items.id')
                ->selectRaw('COALESCE(free.available_qty, 0) AS available_qty')
                ->orderByRaw('COALESCE(free.available_qty, 0) > 0 DESC');
        }
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                foreach (['item_code', 'item_name', 'spec', 'model', 'material_grade'] as $field) {
                    $q->orWhere('erp_items.'.$field, 'like', "%{$keyword}%");
                }
            });
        }
        return $this->page($query->orderBy('erp_items.item_code')->orderBy('erp_items.id'), $filters,
            fn (Item $item) => $item->only(['id', 'item_code', 'item_name', 'spec', 'model', 'material_grade', 'category_id', 'standard_stock_length_mm'])
                + ['category_name' => $item->category?->category_name, 'cutting_mode' => $item->cuttingMode()] + $item->cuttingSpec()
                + ($output ? [] : ['available_qty' => (float) $item->available_qty]));
    }

    private function page(Builder $query, array $filters, callable $map): array
    {
        $page = $query->paginate(max(1, min(50, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        return ['list' => $page->getCollection()->map($map)->all(), 'total' => $page->total(), 'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }
}
