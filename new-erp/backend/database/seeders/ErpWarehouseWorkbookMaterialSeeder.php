<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, ItemCategory, Location, Unit, Warehouse};
use App\Services\Erp\{ItemCategoryApplicationService, MasterDataApplicationService, MaterialPolicyApplicationService};
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Validator};
use RuntimeException;

/** 最终确认的物料、分类和摆放清单；不删除旧档案、不重编已有档案、不写库存数量或成本。 */
class ErpWarehouseWorkbookMaterialSeeder extends Seeder
{
    private array $manifest;
    private array $rows;
    private array $categoryRows;
    private array $plannedRetirements = [];
    private array $mergedItems = [];

    /** 只准备正式仓库和库位。物料图片已在发布清单时上传至 OSS。 */
    public function prepareAssets(): array
    {
        $summary = $this->preflight(true);
        DB::transaction(function (): void {
            $this->reserveCounters(['warehouse', 'location']);
            $warehouse = $this->warehouse(true);
            foreach ($this->manifest['locations'] as $row) $this->location($row, $warehouse, true);
        });
        return $summary;
    }

    public function run(): void
    {
        $summary = $this->preflight();
        $this->plannedRetirements = [];
        DB::transaction(function (): void {
            $this->reserveCounters(['warehouse', 'location', 'item_category', 'item']);
            $warehouse = $this->warehouse(true);
            $unit = $this->unit(true);
            $categories = $this->categories(true);
            $locations = [];
            foreach ($this->manifest['locations'] as $row) $locations[$row['location_code']] = $this->location($row, $warehouse, true);
            foreach ($this->rows as $row) {
                $item = $this->item($row, $warehouse, $categories[$row['category_code']], $unit, true);
                $retired = $this->retiringPlacements($row, $item, $warehouse, true);
                foreach ($row['location_codes'] as $code) {
                    SeedSafety::insertMissing('erp_item_storage_locations', ['item_id' => $item->id, 'location_id' => $locations[$code]->id], []);
                }
                // 默认摆放关联不是库存事实；先补新版目标，再仅移除已锁定且在旧清单中明确列出的组合。
                foreach ($retired as $placement) DB::table('erp_item_storage_locations')->where('item_id', $placement['item_id'])->where('location_id', $placement['location_id'])->delete();
            }
            $this->mergeOpenedPumps($warehouse, true);
        });
        $this->command?->info('已补齐 '.$summary['materials'].' 种原材料、'.$summary['placements'].' 项摆放关联；未写库存数量和成本。');
        $this->command?->info('已移除 '.count($this->plannedRetirements).' 项旧默认摆放关联；原库位、库存及历史单据保持原位。');
        foreach ($this->plannedRetirements as $placement) {
            if ($placement['has_nonzero_balance']) $this->command?->warn('原库位存在非零余额，仅更新默认摆放：'.$placement['item_code'].' '.$placement['location_code']);
        }
    }

    /** 只读预检；不会占号、上传图片、修改分类或写入业务记录。 */
    public function preflight(bool $assetsOnly = false): array
    {
        SeedSafety::assertSchema();
        $contents = file_get_contents(__DIR__.'/data/warehouse_raw_materials.json');
        if ($contents === false) throw new RuntimeException('无法读取最终仓库物料清单。');
        $this->manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        Validator::make($this->manifest, [
            'schema_version' => 'required|integer|in:3',
            'source.file_name' => 'required|string', 'source.sha256' => 'required|regex:/^[a-f0-9]{64}$/D',
            'source.size_bytes' => 'required|integer|min:1',
            'source.sheets' => 'required|array|min:1',
            'source.sheets.*.name' => 'required|string|distinct',
            'source.sheets.*.is_importable' => 'required|boolean',
            'source.sheets.*.named_rows' => 'required|integer|min:0',
            'warehouse.code' => 'required|regex:/^WH\d{5}$/D', 'warehouse.name' => 'required|string|max:120',
            'warehouse.warehouse_type' => 'required|in:general,raw_material', 'warehouse.management_scope' => 'required|in:factory', 'warehouse.status' => 'required|in:enabled',
            'locations' => 'required|array|min:1',
            'locations.*.location_code' => 'required|distinct|regex:/^LOC\d{6}$/D',
            'locations.*.location_name' => 'required|string|max:120|distinct',
            'locations.*.warehouse_code' => 'required|string', 'locations.*.location_purpose' => 'required|in:general',
            'locations.*.status' => 'required|in:enabled', 'locations.*.allow_mixed' => 'required|boolean',
            'categories' => 'required|array|min:1',
            'categories.*.category_code' => 'required|distinct|regex:/^IC\d{6}$/D',
            'categories.*.category_name' => 'required|string|max:120', 'categories.*.parent_code' => 'nullable|string',
            'categories.*.category_type' => 'required|in:item', 'categories.*.management_scope' => 'required|in:factory',
            'categories.*.status' => 'required|in:enabled,disabled', 'categories.*.sort_order' => 'required|integer|min:0',
            'materials' => 'required|array|min:1',
            'materials.*.item_code' => 'required|distinct|regex:/^ITEM\d{8}$/D',
            'materials.*.item_name' => 'required|string|max:160', 'materials.*.spec' => 'nullable|string|max:255',
            'materials.*.brand' => 'nullable|string|max:100', 'materials.*.unit_code' => 'required|in:EA',
            'materials.*.category_code' => 'required|string',
            'materials.*.location_codes' => 'required|array|min:1', 'materials.*.location_codes.*' => 'required|string',
            'materials.*.source_rows' => 'required|array|min:1',
            'materials.*.source_rows.*.source_sheet' => 'required|string',
            'materials.*.source_rows.*.source_row' => 'required|integer|min:1',
            'materials.*.source_rows.*.merged_from_item_code' => 'sometimes|distinct|regex:/^ITEM\d{8}$/D',
            'materials.*.photos' => 'present|array|max:1',
            'materials.*.photos.*.url' => 'required|string|max:1024|url:https',
            'materials.*.photos.*.sha256' => 'required|regex:/^[a-f0-9]{64}$/D',
            'materials.*.photos.*.size_bytes' => 'required|integer|min:1|max:5242880',
            'materials.*.previous_identity' => 'sometimes|array:item_name,spec,brand',
            'materials.*.previous_identity.item_name' => 'required_with:materials.*.previous_identity|string|max:160',
            'materials.*.previous_identity.spec' => 'nullable|string|max:255',
            'materials.*.previous_identity.brand' => 'nullable|string|max:100',
            'materials.*.previous_source_name' => 'sometimes|required|string|max:160',
            'totals.materials' => 'required|integer|min:1', 'totals.placements' => 'required|integer|min:1',
            'totals.locations' => 'required|integer|min:1', 'totals.source_rows' => 'required|integer|min:1',
            'retired_placements' => 'present|array',
            'retired_placements.*.item_code' => 'required|string',
            'retired_placements.*.location_code' => 'required|regex:/^LOC\d{6}$/D',
            'retired_placements.*.location_name' => 'required|string',
            'retired_placements.*.replacement_location_code' => 'required|string',
        ])->validate();
        $this->plannedRetirements = [];
        $this->rows = $this->manifest['materials'];
        usort($this->rows, fn ($left, $right) => strcmp($left['item_code'], $right['item_code']));
        $definitions = array_column($this->manifest['categories'], null, 'category_code');
        $this->categoryRows = [];
        while ($definitions) {
            $before = count($definitions);
            foreach ($definitions as $code => $row) {
                $parent = $row['parent_code'] ?? null;
                if ($parent !== null && !isset($this->categoryRows[$parent])) continue;
                if ($parent !== null && $row['status'] === 'enabled' && $this->categoryRows[$parent]['status'] !== 'enabled') throw new RuntimeException('启用类目的父级未启用：'.$code);
                $this->categoryRows[$code] = $row;
                unset($definitions[$code]);
            }
            if ($before === count($definitions)) throw new RuntimeException('分类清单缺少父级或存在循环。');
        }
        $locationCodes = array_column($this->manifest['locations'], 'location_code');
        foreach ($this->manifest['locations'] as $row) {
            if ($row['warehouse_code'] !== $this->manifest['warehouse']['code']) throw new RuntimeException('库位的正式仓库编号不符：'.$row['location_code']);
        }
        $placements = 0;
        $photos = [];
        $names = [];
        foreach ($this->rows as $row) {
            $category = $this->categoryRows[$row['category_code']] ?? null;
            if (!$category || $category['status'] !== 'enabled' || in_array($row['category_code'], array_column($this->categoryRows, 'parent_code'), true)) throw new RuntimeException('物料未指向启用的末级分类：'.$row['item_code']);
            if (count($row['location_codes']) !== count(array_unique($row['location_codes'])) || array_diff($row['location_codes'], $locationCodes)) throw new RuntimeException('物料库位编号重复或未列入正式清单：'.$row['item_code']);
            $identity = json_encode([$row['item_name'], $row['spec'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (isset($names[$identity])) throw new RuntimeException('最终清单仍有同名同规格物料：'.$row['item_name']);
            $names[$identity] = true;
            $placements += count($row['location_codes']);
            foreach ($row['photos'] as $photo) {
                if (!preg_match('~^https://media\.sdjiantan\.com/erp/master/item-images/warehouse-workbook/'.$photo['sha256'].'\.(?:jpe?g|png|gif|webp)$~D', $photo['url'])) {
                    throw new RuntimeException('物料图片地址与已发布的原图指纹不符：'.$row['item_code']);
                }
                if (isset($photos[$photo['sha256']]) && $photos[$photo['sha256']] !== $photo['size_bytes']) throw new RuntimeException('相同图片哈希的文件大小不一致。');
                $photos[$photo['sha256']] = $photo['size_bytes'];
            }
        }
        if (count($this->rows) !== $this->manifest['totals']['materials'] || $placements !== $this->manifest['totals']['placements']
            || count($locationCodes) !== $this->manifest['totals']['locations']
            || array_sum(array_map(fn ($row) => count($row['source_rows']), $this->rows)) !== $this->manifest['totals']['source_rows']) throw new RuntimeException('物料、库位、来源行或摆放关联数与清单汇总不符。');
        $materialRows = array_column($this->rows, null, 'item_code');
        $this->mergedItems = [];
        $sheets = array_column($this->manifest['source']['sheets'], null, 'name');
        $seen = [];
        foreach ($this->rows as $row) {
            foreach ($row['source_rows'] as $source) {
                // 同一物料可有多个来源行，但一个来源行只能入表一次，不能把成品或重复模板当成原料。
                $sheet = $source['source_sheet'];
                $number = $source['source_row'];
                if (empty($sheets[$sheet]['is_importable']) || isset($seen[$sheet][$number])) {
                    throw new RuntimeException('来源行重复或工作表禁止导入：'.$sheet.' R'.$number);
                }
                $seen[$sheet][$number] = true;
                $oldCode = $source['merged_from_item_code'] ?? null;
                if ($oldCode === null) continue;
                if (isset($materialRows[$oldCode]) || $source['source_sheet'] !== '过道拆封水泵'
                    || $source['location_code'] !== 'LOC000026' || !in_array('LOC000026', $row['location_codes'], true)
                    || $row['brand'] !== '新界' || $source['source_name'].' 220V' !== '新界'.$row['spec']) {
                    throw new RuntimeException('拆封水泵的型号、过道或合并编号不一致：'.$oldCode);
                }
                $this->mergedItems[$oldCode] = ['name' => $source['source_name'], 'target' => $row['item_code']];
            }
        }
        foreach ($sheets as $sheet => $definition) {
            if ($definition['is_importable'] && count($seen[$sheet] ?? []) !== $definition['named_rows']) {
                throw new RuntimeException('可导入工作表来源行数与清单不符：'.$sheet);
            }
        }
        $retiredKeys = [];
        foreach ($this->manifest['retired_placements'] as $placement) {
            $row = $materialRows[$placement['item_code']] ?? null;
            $key = $placement['item_code'].':'.$placement['location_code'];
            if (!$row || isset($retiredKeys[$key]) || in_array($placement['location_code'], $row['location_codes'], true)
                || !in_array($placement['replacement_location_code'], $row['location_codes'], true)) throw new RuntimeException('旧摆放关联的收敛清单无效：'.$key);
            $retiredKeys[$key] = true;
        }
        $warehouse = $this->warehouse(false);
        foreach ($this->manifest['locations'] as $row) $this->location($row, $warehouse, false);
        $this->reserveCounters($assetsOnly ? ['warehouse', 'location'] : ['warehouse', 'location', 'item_category', 'item'], false);
        $merges = [];
        if (!$assetsOnly) {
            $unit = $this->unit(false);
            $categories = $this->categories(false);
            foreach ($this->rows as $row) {
                $category = $categories[$row['category_code']];
                if ($category && $category->children()->where('category_type', 'item')->exists()) throw new RuntimeException('物料分类存在子类目，不能直接挂物料：'.$row['category_code']);
                $item = $this->item($row, $warehouse, $category, $unit, false);
                if ($item) $this->retiringPlacements($row, $item, $warehouse, false);
            }
            $merges = $this->mergeOpenedPumps($warehouse, false);
        }
        return ['materials' => count($this->rows), 'placements' => $placements, 'locations' => count($locationCodes), 'categories' => count($this->categoryRows), 'unique_photos' => count($photos),
            'source_rows' => $this->manifest['totals']['source_rows'],
            'planned_item_merges' => $merges,
            'planned_retired_placement_count' => count($this->plannedRetirements),
            'retired_placements_with_nonzero_balance_count' => count(array_filter($this->plannedRetirements, fn ($placement) => $placement['has_nonzero_balance'])),
            'planned_retired_placements' => array_values($this->plannedRetirements)];
    }

    private function warehouse(bool $write): ?Warehouse
    {
        $row = $this->manifest['warehouse'];
        $query = Warehouse::query()->where('warehouse_code', $row['code'])->orWhere('warehouse_name', $row['name']);
        $matches = $write ? $query->lockForUpdate()->get() : $query->get();
        if ($matches->count() > 1) throw new RuntimeException('原材料仓名称或编码存在歧义。');
        $expected = ['warehouse_code' => $row['code'], 'warehouse_name' => $row['name'], 'warehouse_type' => $row['warehouse_type'], 'management_scope' => 'factory', 'status' => 'enabled'];
        if ($record = $matches->first()) {
            $this->assertFields($record, $expected, '仓库 '.$row['code']);
            return $record;
        }
        return $write ? app(MasterDataApplicationService::class)->create('warehouses', Warehouse::class, $expected, null) : null;
    }

    private function location(array $row, ?Warehouse $warehouse, bool $write): ?Location
    {
        $query = Location::query()->where('location_code', $row['location_code']);
        if ($warehouse) $query->orWhere(fn ($q) => $q->where('warehouse_id', $warehouse->id)->where('location_name', $row['location_name']));
        $matches = $write ? $query->lockForUpdate()->get() : $query->get();
        if ($matches->count() > 1) throw new RuntimeException('库位名称或编码存在歧义：'.$row['location_code']);
        $expected = ['location_code' => $row['location_code'], 'location_name' => $row['location_name'], 'warehouse_id' => $warehouse?->id,
            'location_purpose' => 'general', 'status' => 'enabled', 'allow_mixed' => (int) $row['allow_mixed']];
        if ($record = $matches->first()) {
            $this->assertFields($record, $expected, '库位 '.$row['location_code']);
            return $record;
        }
        return $write ? app(MasterDataApplicationService::class)->create('locations', Location::class, $expected, null) : null;
    }

    private function unit(bool $write): ?Unit
    {
        $query = Unit::query()->where('unit_code', 'EA');
        $record = $write ? $query->lockForUpdate()->first() : $query->first();
        if ($record) {
            $this->assertFields($record, ['unit_name' => '个', 'unit_type' => 'quantity', 'status' => 'enabled', 'is_legacy' => 0, 'allow_decimal' => 0, 'decimal_places' => 0], '单位 EA');
            return $record;
        }
        return $write ? app(MasterDataApplicationService::class)->create('units', Unit::class, [
            'unit_code' => 'EA', 'unit_name' => '个', 'symbol' => '个', 'unit_type' => 'quantity', 'allow_decimal' => false,
            'decimal_places' => 0, 'is_base' => false, 'is_legacy' => false, 'sort_order' => 70, 'status' => 'enabled',
        ], null) : null;
    }

    private function categories(bool $write): array
    {
        $records = [];
        foreach ($this->categoryRows as $code => $row) {
            $query = ItemCategory::query()->where('category_code', $code);
            $record = $write ? $query->lockForUpdate()->first() : $query->first();
            $parent = $row['parent_code'] ?? null;
            $expected = ['category_code' => $code, 'category_name' => $row['category_name'], 'category_type' => 'item',
                'management_scope' => 'factory', 'parent_id' => $parent === null ? null : $records[$parent]?->id, 'sort_order' => $row['sort_order']];
            if ($record) {
                $this->assertFields($record, $expected, '分类 '.$code);
                if (!in_array($record->status, ['enabled', 'disabled'], true)) throw new RuntimeException('分类状态异常：'.$code);
            } else {
                if (ItemCategory::query()->where('category_name', $row['category_name'])->where('category_type', 'item')->where('management_scope', 'factory')->where('parent_id', $expected['parent_id'])->exists()) throw new RuntimeException('同名分类使用其他编号：'.$row['category_name']);
                if ($write) $record = app(ItemCategoryApplicationService::class)->create($expected + ['status' => $row['status']]);
            }
            if ($write && $row['status'] === 'enabled' && $record->status !== 'enabled') $record = app(ItemCategoryApplicationService::class)->enable($record);
            $records[$code] = $record;
        }
        // 先停用末级，再停用父级，沿用分类服务对子类目的保护。
        foreach (array_reverse($this->categoryRows, true) as $code => $row) {
            $record = $records[$code];
            if ($row['status'] !== 'disabled' || !$record || $record->status !== 'enabled') continue;
            $disabledCodes = array_keys(array_filter($this->categoryRows, fn ($definition) => $definition['status'] === 'disabled'));
            if ($record->children()->where('category_type', 'item')->where('status', 'enabled')->whereNotIn('category_code', $disabledCodes)->exists()) {
                throw new RuntimeException('待停用分类仍有清单之外的启用子类目：'.$code);
            }
            // 旧树只在未被实际业务使用时停用；工艺适用表没有分类外键，也必须显式核对。
            foreach (['erp_items' => 'category_id', 'erp_products' => 'category_id',
                'erp_supplier_category_capabilities' => 'item_category_id', 'erp_production_routing_applicabilities' => 'item_category_id',
                'erp_production_performance_bindings' => 'category_id'] as $table => $field) {
                if (DB::table($table)->where($field, $record->id)->exists()) throw new RuntimeException('待停用分类仍有业务引用，保留启用状态：'.$code.' '.$table);
            }
            if ($write) $records[$code] = app(ItemCategoryApplicationService::class)->disable($record);
        }
        return $records;
    }

    private function item(array $row, ?Warehouse $warehouse, ?ItemCategory $category, ?Unit $unit, bool $write): ?Item
    {
        $correction = $row['previous_identity'] ?? null;
        // 三种铜弹簧止回阀在旧表与旧档案的名称不同，只接受清单逐项列出的旧名。
        $oldNames = $correction ? array_filter([$correction['item_name'], $row['previous_source_name'] ?? null]) : [];
        $query = Item::query()->where('item_code', $row['item_code'])->orWhere(function ($q) use ($row): void {
            $q->where('item_name', $row['item_name']);
            if (isset($row['previous_identity'])) return;
            if (($row['spec'] ?? '') === '') $q->where(fn ($spec) => $spec->whereNull('spec')->orWhere('spec', ''));
            else $q->where('spec', $row['spec']);
        });
        if ($oldNames) {
            // 旧身份若已绑定其他编号，先报冲突，不能按新名另建重复档案。
            $query->orWhere(function ($q) use ($oldNames, $correction): void {
                $q->whereIn('item_name', $oldNames);
                if (($correction['spec'] ?? '') === '') $q->where(fn ($spec) => $spec->whereNull('spec')->orWhere('spec', ''));
                else $q->where('spec', $correction['spec']);
            });
        }
        $matches = $write ? $query->lockForUpdate()->get() : $query->get();
        if ($matches->count() > 1) throw new RuntimeException('物料编码和名称指向不同档案，请先完成旧档案整理：'.$row['item_code']);
        $url = $row['photos'][0]['url'] ?? null;
        $expected = ['item_code' => $row['item_code'], 'item_name' => $row['item_name'], 'spec' => $row['spec'] ?? null,
            'item_type' => 'raw_material', 'management_scope' => 'factory', 'status' => 'enabled', 'unit_id' => $unit?->id,
            'category_id' => $category?->id, 'brand' => $row['brand'] ?? null, 'default_warehouse_id' => $warehouse?->id,
            'image_url' => $url, 'is_stock_item' => 1];
        if ($record = $matches->first()) {
            $needsCorrection = $record->item_name !== $expected['item_name'] || (string) $record->spec !== (string) $expected['spec']
                || (string) $record->brand !== (string) $expected['brand'];
            if ($needsCorrection && in_array($record->item_name, $oldNames, true) && (string) $record->spec === (string) ($correction['spec'] ?? '')) {
                $before = array_replace($expected, $correction);
                $before['item_name'] = $record->item_name;
                if ($record->brand === $expected['brand']) $before['brand'] = $expected['brand'];
                $this->assertFields($record, $before, '物料 '.$row['item_code']);
                // 只传清单明示且确实变化的身份字段，不把空字符串重写成 null，也不改人工维护的其他属性。
                $changes = array_diff_assoc($expected, $before);
                if ($write) $record = app(MasterDataApplicationService::class)->update('items', $record, $changes, null);
            } else {
                $this->assertFields($record, $expected, '物料 '.$row['item_code']);
            }
        } elseif ($write) {
            $record = app(MasterDataApplicationService::class)->create('items', Item::class, $expected + [
                'is_purchase_item' => true, 'is_production_item' => false, 'manufacturing_strategy' => 'purchase',
                'material_management_mode' => 'quantity', 'cutting_mode' => 'none',
            ], null);
        }
        if ($record) {
            $policy = $record->materialPolicies()->where('status', 'active')->get();
            if ($policy->count() > 1) throw new RuntimeException('物料存在多个生效策略：'.$row['item_code']);
            if ($policy->isNotEmpty()) $this->assertFields($policy->first(), $this->policyParameters(), '物料策略 '.$row['item_code']);
            elseif ($record->materialPolicies()->exists()) throw new RuntimeException('物料没有可用的生效策略：'.$row['item_code']);
            elseif ($write) app(MaterialPolicyApplicationService::class)->activate($record, $this->policyParameters(), null);
        }
        return $record;
    }

    /** 正式编号已绑定货架和过道，再撤销旧过道绑定并停用独立档案。 */
    private function mergeOpenedPumps(?Warehouse $warehouse, bool $write): array
    {
        $planned = [];
        foreach ($this->mergedItems as $oldCode => $merge) {
            $old = Item::where('item_code', $oldCode)->when($write, fn ($q) => $q->lockForUpdate())->first();
            if (!$old) continue;
            $this->assertFields($old, ['item_name' => $merge['name'], 'spec' => null, 'item_type' => 'raw_material',
                'management_scope' => 'factory', 'default_warehouse_id' => $warehouse?->id], '拆封水泵 '.$oldCode);
            $aisle = Location::where('warehouse_id', $warehouse?->id)->where('location_code', 'LOC000026')->value('id');
            $bindings = DB::table('erp_item_storage_locations')->where('item_id', $old->id)
                ->when($write, fn ($q) => $q->lockForUpdate())->pluck('location_id');
            if ($old->status === 'disabled' && $bindings->isEmpty()) continue;
            if (!in_array($old->brand, [null, '', '新界'], true) || !$aisle || $bindings->diff([$aisle])->isNotEmpty()) {
                throw new RuntimeException('旧拆封水泵的品牌或摆放位置有变化，请先核对：'.$oldCode);
            }
            foreach (['erp_inventory_balances', 'erp_inventory_location_balances', 'erp_inventory_stocktake_lines',
                'erp_inventory_reservations', 'erp_inventory_serials', 'erp_sku_item_relations',
                'erp_purchase_request_items', 'erp_purchase_plan_items', 'erp_purchase_order_items', 'erp_purchase_receipt_items',
                'erp_supplier_item_relations', 'erp_bom_items'] as $table) {
                $column = $table === 'erp_bom_items' ? 'component_item_id' : 'item_id';
                if (DB::table($table)->where($column, $old->id)->when($write, fn ($q) => $q->lockForUpdate())->exists()) {
                    throw new RuntimeException('旧编号已有库存或业务引用，请核对后再合并：'.$oldCode.' '.$table);
                }
            }
            $planned[$oldCode] = $merge['target'];
            if (!$write) continue;
            DB::table('erp_item_storage_locations')->where('item_id', $old->id)->where('location_id', $aisle)->delete();
            if ($old->status !== 'disabled') app(MasterDataApplicationService::class)->setStatus($old, 'disabled');
        }
        return $planned;
    }

    private function retiringPlacements(array $row, Item $item, ?Warehouse $warehouse, bool $lock): array
    {
        $retired = [];
        if (!$warehouse) return $retired;
        foreach ($this->manifest['retired_placements'] as $placement) {
            if ($placement['item_code'] !== $row['item_code']) continue;
            $query = Location::query()->where('location_code', $placement['location_code'])->where('location_name', $placement['location_name'])->where('warehouse_id', $warehouse->id);
            $location = $lock ? $query->lockForUpdate()->first() : $query->first();
            if (!$location) continue;
            $key = ['item_id' => $item->id, 'location_id' => $location->id];
            $binding = DB::table('erp_item_storage_locations')->where($key);
            if (!($lock ? $binding->lockForUpdate()->first() : $binding->first())) continue;
            $nonzeroTables = [];
            foreach (['erp_inventory_balances', 'erp_inventory_location_balances'] as $table) {
                $columns = ['quantity_on_hand', 'quantity_available', 'quantity_locked', 'quantity_defective', 'quantity_pending'];
                if ($table === 'erp_inventory_balances') $columns[] = 'inventory_value';
                if (DB::table($table)->where($key)->where('warehouse_id', $warehouse->id)->where(function ($query) use ($columns): void {
                    foreach ($columns as $column) $query->orWhere($column, '<>', 0);
                })->exists()) $nonzeroTables[] = $table;
            }
            $planned = array_merge($placement, $key, ['has_nonzero_balance' => $nonzeroTables !== [], 'nonzero_balance_tables' => $nonzeroTables]);
            $retired[] = $planned;
            $this->plannedRetirements[$row['item_code'].':'.$placement['location_code']] = $planned;
        }
        return $retired;
    }

    private function policyParameters(): array
    {
        return ['template_code' => 'inventory_material', 'is_stock_managed' => true, 'inventory_management_mode' => 'standard',
            'requires_custodian' => false, 'is_returnable' => false, 'requires_capitalization' => false,
            'serial_tracking_mode' => 'none', 'production_execution_mode' => 'quantity',
            'serial_generation_stage' => 'before_finished_goods_posting', 'serial_generation_routing_operation_id' => null,
            'post_purchase_action' => 'inventory_receipt', 'consumption_confirmation_mode' => 'none',
            'future_route' => 'inventory', 'future_bearer_type' => 'company'];
    }

    private function assertFields(object $record, array $expected, string $label): void
    {
        foreach ($expected as $field => $value) {
            $actual = $record->{$field};
            if (is_bool($actual)) $actual = (int) $actual;
            if (is_bool($value)) $value = (int) $value;
            if ((string) $actual !== (string) $value) throw new RuntimeException($label.' 的 '.$field.' 与最终清单不符；保留现有记录并停止。');
        }
    }

    private function reserveCounters(array $types, bool $write = true): void
    {
        $definitions = ['warehouse' => ['erp_warehouses', 'warehouse_code', 'WH', 5, [$this->manifest['warehouse']['code']]],
            'location' => ['erp_locations', 'location_code', 'LOC', 6, array_column($this->manifest['locations'], 'location_code')],
            'item_category' => ['erp_item_categories', 'category_code', 'IC', 6, array_column($this->manifest['categories'], 'category_code')],
            'item' => ['erp_items', 'item_code', 'ITEM', 8, array_column($this->rows, 'item_code')]];
        foreach ($types as $type) {
            [$table, $field, $prefix, $digits, $codes] = $definitions[$type];
            $query = DB::table('erp_document_number_rules')->where('document_type', $type);
            $rule = $write ? $query->lockForUpdate()->first() : $query->first();
            if (!$rule || !$rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== '' || $rule->reset_cycle !== 'none' || (int) $rule->sequence_length !== $digits) throw new RuntimeException('正式编号规则与固定清单不兼容：'.$type);
            $reserved = DB::table('erp_document_number_reservations')->where('document_type', $type)
                ->whereIn('document_no', $codes)->where('status', 'reserved')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->when($write, fn ($q) => $q->lockForUpdate())->value('document_no');
            if ($reserved) throw new RuntimeException('仓库物料清单中的固定编码已被预占：'.$reserved);
            if (!$write) continue;
            $minimum = 0;
            foreach (array_merge($codes, DB::table($table)->pluck($field)->all()) as $code) {
                if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/D', $code, $match)) $minimum = max($minimum, (int) $match[1]);
            }
            SeedSafety::restoreCounterMinimum(['document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none', 'number_date' => '1970-01-01', 'minimum_sequence' => $minimum]);
        }
    }
}
