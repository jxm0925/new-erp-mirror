<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, ItemCategory, Product, Sku, Unit};
use App\Services\Erp\{CategoryTreeEngine, DocumentNumberService, MasterDataApplicationService, SkuAggregateApplicationService, SkuItemDefaultRelationService};
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 手动导入已核对的历史成交规格；只补档案、空图片及首次默认物料，不恢复历史业务。 */
class ErpHistoricalSalesSkuSeeder extends Seeder
{
    private const BATCH = 'historical-sales-20261201';
    private const DATA = __DIR__.'/data/erp_historical_sales_skus_20261201.json';
    private const PHOTOS = __DIR__.'/data/erp_historical_sales_sku_photos_20261201.json';

    /** SELECT-only 预检；不分配编号、不调用上传、不创建或更新任何记录。 */
    public function preflight(): array
    {
        SeedSafety::assertSchema();
        return $this->plan(false)['report'];
    }

    public function run(): void
    {
        SeedSafety::assertSchema();
        $report = DB::transaction(function (): array {
            $plan = $this->plan(true);
            if ($plan['report']['dependencies'] || $plan['report']['conflicts']) {
                throw new RuntimeException('历史成交 SKU 尚有待补齐或冲突的依赖，请先运行 preflight() 核对；本批未写入。');
            }
            foreach ($plan['legacy_image_updates'] as [$record, $url]) {
                $record->update(['image' => $url]);
            }
            foreach ($plan['counters'] as $counter) SeedSafety::restoreCounterMinimum($counter);
            $categories = $plan['categories'];
            foreach ($categories as $name => $category) {
                $categories[$name] = $category ?? app(MasterDataApplicationService::class)->create('categories', ItemCategory::class, [
                    'category_code' => app(DocumentNumberService::class)->next('item_category'),
                    'category_name' => $name, 'category_type' => 'product', 'status' => 'enabled',
                ], null);
            }
            $products = [];
            foreach ($plan['products'] as $key => $entry) {
                $product = $entry['existing'];
                $categoryId = $entry['category'] === null ? null : $categories[$entry['category']]->id;
                if (! $product) {
                    $product = app(MasterDataApplicationService::class)->create('products', Product::class, [
                        'product_code' => app(DocumentNumberService::class)->next('product'),
                        'product_name' => $entry['name'], 'product_type' => 'standard',
                        'unit_id' => count($entry['units']) === 1 ? array_key_first($entry['units']) : null,
                        'category_id' => $categoryId, 'brand' => $entry['brand'], 'status' => 'enabled', 'remark' => $entry['marker'],
                    ], null);
                } else {
                    $change = [];
                    if ($categoryId !== null && (int) $product->category_id !== (int) $categoryId
                        && $product->product_name === $entry['name']) $change['category_id'] = $categoryId;
                    if ($entry['brand'] !== null && blank($product->brand)
                        && $product->product_name === $entry['name']) $change['brand'] = $entry['brand'];
                    if ($change) $product = app(MasterDataApplicationService::class)->update('products', $product, $change, null);
                }
                if ($entry['image'] && blank($product->image)) {
                    $product->update(['image' => $entry['image']]);
                }
                $products[$key] = $product;
            }
            // CLI 的系统操作者仅用于正式 SKU 应用服务；不创建账号、角色或登录令牌。
            $operator = (object) ['legacy_id' => null, 'username' => 'system-seeder', 'nickname' => '系统', 'auth_group_names' => '["Admin group"]'];
            foreach ($plan['rows'] as $entry) {
                $row = $entry['source'];
                $sku = $entry['existing'];
                if (! $sku) {
                    $sku = app(SkuAggregateApplicationService::class)->save(null, [
                        'product_id' => $products[$entry['product_key']]->id, 'sku_code' => null,
                        'sku_name' => $entry['sku_name'], 'spec_text' => $row['specification'],
                        'sales_unit_id' => $entry['unit']->id, 'sales_unit_snapshot' => $entry['unit']->unit_name,
                        'sale_price' => null, 'order_line_type' => 'physical', 'fulfillment_type' => 'physical',
                        'is_sale_item' => true, 'is_need_production' => false, 'is_need_bom' => false,
                        'status' => 'draft', 'image' => $entry['sku_image'], 'remark' => $entry['marker'],
                    ], $operator);
                } elseif (! $entry['identity_changed']) {
                    $changes = [];
                    // 原位调整归属，保留 SKU 的主键、编号、价格和物料关联。
                    if ($entry['regroup']) $changes['product_id'] = $products[$entry['product_key']]->id;
                    if ($entry['rename_seeded_spec']) {
                        $changes['spec_text'] = $row['specification'];
                    }
                    if ($sku->sku_name !== $entry['sku_name']) $changes['sku_name'] = $entry['sku_name'];
                    if ($sku->remark !== $entry['remark']) $changes['remark'] = $entry['remark'];
                    if ($entry['sku_image'] && blank($sku->image)) $changes['image'] = $entry['sku_image'];
                    if ($changes) $sku->update($changes);
                }
                if ($entry['relation_action'] === 'create') {
                    app(SkuItemDefaultRelationService::class)->setPrimary((int) $sku->id, (int) $entry['item']->id,
                        '首次设置', '历史成交规格与已核对物料对应', null, '系统');
                }
            }
            $master = app(MasterDataApplicationService::class);
            foreach ($plan['retired_products'] as $oldProduct) {
                $master->setStatus($oldProduct, 'disabled');
                $master->deleteUnused('products', $oldProduct);
            }
            return $plan['report'];
        }, 5);
        $this->command?->info(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function plan(bool $lock): array
    {
        $warehouse = $this->readJson(__DIR__.'/data/warehouse_raw_materials.json');
        $rows = $this->sourceRows($warehouse);
        [$photos, $previousFiles] = $this->photos($rows);
        $materialRows = array_column($warehouse['materials'], null, 'item_code');
        $query = static fn (string $model) => $model::query()->when($lock, fn ($q) => $q->lockForUpdate());
        $counters = $this->counters($lock);
        $categories = [];
        foreach (array_unique(array_column($rows, 'product_category_name')) as $name) {
            $matches = $query(ItemCategory::class)->where('category_type', 'product')->whereNull('parent_id')->where('category_name', $name)->get();
            if ($matches->count() > 1 || ($matches->isNotEmpty() && $matches->first()->status !== 'enabled')) {
                throw new RuntimeException('请核对同名或已停用的商品分类：'.$name);
            }
            $categories[$name] = $matches->first();
        }
        // 旧版水泵商品曾归在同名销售分类；归并时仍需能识别原种子档案。
        $previousCategories = $query(ItemCategory::class)->where('category_type', 'product')->whereNull('parent_id')
            ->whereIn('category_name', array_unique(array_column($rows, 'previous_product_category_name')))->pluck('category_name', 'id');
        $products = $query(Product::class)->orderBy('id')->get();
        $productsById = $products->keyBy('id');
        $skus = $query(Sku::class)->orderBy('id')->get();
        $seededSkus = [];
        foreach ($skus as $sku) {
            if (preg_match('/\['.self::BATCH.':sku:([a-f0-9]{64})\]/', (string) $sku->remark, $match)) {
                if (isset($seededSkus[$match[1]])) throw new RuntimeException('历史成交 SKU 来源标记重复，须先人工核对。');
                $seededSkus[$match[1]] = $sku;
            }
        }
        $units = $query(Unit::class)->orderBy('id')->get()->keyBy('id');
        $items = $query(Item::class)->whereIn('item_code', array_values(array_filter(array_column($rows, 'matched_item_code'))))->get()->keyBy('item_code');
        $itemCategories = $query(ItemCategory::class)->where('category_type', 'item')->get()->keyBy('category_code');
        $itemTree = new CategoryTreeEngine($itemCategories);
        $relations = DB::table('erp_sku_item_relations')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('sku_id');
        $legacyImageUpdates = [];
        foreach ([$products, $skus] as $records) {
            foreach ($records as $record) {
                $path = (string) parse_url((string) $record->image, PHP_URL_PATH);
                $file = basename($path);
                // 仅转换本批曾发布的内容哈希文件。保留自选照片，即便记录在旧版清单中。
                if (isset($previousFiles[$file]) && str_ends_with($path, '/seed-assets/'.self::BATCH.'/'.$file)) {
                    $legacyImageUpdates[] = [$record, $previousFiles[$file]];
                }
            }
        }
        $plan = ['products' => [], 'rows' => [], 'counters' => $counters, 'categories' => $categories, 'legacy_image_updates' => $legacyImageUpdates, 'retired_products' => []];
        $movingSkus = $oldProducts = [];
        $report = ['batch' => self::BATCH, 'mode' => $lock ? 'apply_plan' : 'read_only', 'source_rows' => count($rows),
            'sales_categories_create' => count(array_filter($categories, fn ($category) => $category === null)), 'products_reclassify' => 0,
            'new_sku_status' => 'draft', 'products_create' => 0, 'products_reuse' => 0, 'skus_create' => 0, 'skus_reuse' => 0,
            'skus_rename' => 0, 'sku_names_update' => 0, 'sku_markers_update' => 0, 'conflicts' => [],
            'relations_create' => 0, 'relations_unchanged' => 0, 'relations_preserved' => 0, 'unmatched_skus' => 0,
            'relations_pending_material' => 0, 'product_images_fill' => 0, 'sku_images_fill' => 0,
            'legacy_image_urls_to_replace' => count($legacyImageUpdates), 'asset_paths' => [], 'dependencies' => [], 'warnings' => [], 'rows' => []];
        foreach ($rows as $row) {
            $sourceRow = $row['source_row'];
            // 给已入过库的物料名称补品牌时，继续认之前的来源标记，以便保留原商品和 SKU 编号。
            $previousName = $row['previous_sales_name'] ?? null;
            // 商品以物料分类归集；SKU 保留原来的物料标记，同口径的弯头和三通各有自己的 SKU。
            $groupCode = $row['material_product_category_code'] ?? null;
            $markerName = $previousName ?? $row['matched_item_name'] ?? $row['product_name'];
            $key = hash('sha256', $groupCode === null ? $row['product_name'] : 'material-category:'.$groupCode);
            // 没有单列规格的物料以名称充当规格，补品牌后仍需能找到原 SKU。
            $markerSpec = $previousName !== null && blank($row['matched_item_spec']) ? $previousName : $row['specification'];
            $hash = hash('sha256', $markerName."\0".$markerSpec);
            $marker = '['.self::BATCH.':sku:'.$hash.']';
            $item = $row['matched_item_code'] ? $items->get($row['matched_item_code']) : null;
            $brand = $row['product_brand'] ?? null;
            if ($brand !== null && $brand !== ($materialRows[$row['matched_item_code']]['brand'] ?? null)) {
                throw new RuntimeException('销售商品品牌与物料清单不一致：'.$row['matched_item_code']);
            }
            if ($row['matched_item_code'] && (! $item || $item->item_name !== $row['matched_item_name'] || $item->spec !== $row['matched_item_spec']
                || ($brand !== null && $item->brand !== $brand))) {
                $material = $materialRows[$row['matched_item_code']] ?? [];
                $previous = $material['previous_identity'] ?? null;
                $awaitingApprovedCorrection = $item && is_array($previous)
                    && $item->item_name === ($previous['item_name'] ?? null) && $item->spec === ($previous['spec'] ?? null)
                    && ($brand === null || $item->brand === $brand || (array_key_exists('brand', $previous) && $item->brand === $previous['brand']))
                    && $row['matched_item_name'] === ($material['item_name'] ?? null) && $row['matched_item_spec'] === ($material['spec'] ?? null);
                $report['dependencies'][] = ['source_row' => $sourceRow,
                    'type' => ! $item || $awaitingApprovedCorrection ? 'material_seeder_required' : 'item_identity_conflict', 'item_code' => $row['matched_item_code']];
                $item = null;
            }
            if ($item && $groupCode !== null) {
                $root = $itemCategories->get($groupCode);
                if (! $root || $root->parent_id !== null || $root->category_name !== $row['product_name']
                    || ((int) $item->category_id !== (int) $root->id && ! $itemTree->containsDescendant((int) $root->id, (int) $item->category_id))) {
                    $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'material_category_changed', 'item_code' => $item->item_code];
                }
            }
            $unit = $item ? $units->get($item->unit_id) : null;
            if (! $unit) {
                $matches = $units->filter(fn ($u) => $row['unit_name'] && $u->unit_name === $row['unit_name'] && $u->status === 'enabled' && ! $u->is_legacy);
                if ($matches->count() > 1) throw new RuntimeException('历史成交销售单位存在歧义（第 '.$sourceRow.' 行）。');
                $unit = $matches->first() ?: $units->firstWhere('unit_code', 'EA');
            }
            if (! $unit || $unit->status !== 'enabled' || $unit->is_legacy) {
                $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'enabled_standard_sales_unit_required'];
                $unit = null;
            }
            if (! isset($plan['products'][$key])) {
                $productMarker = '['.self::BATCH.':product:'.$key.']';
                $tagged = $products->filter(fn ($p) => str_contains((string) $p->remark, $productMarker));
                if ($tagged->count() > 1) throw new RuntimeException('历史成交商品来源标记重复，须先人工核对。');
                $candidates = $products->filter(fn ($p) => $p->product_name === $row['product_name'] && $p->product_type === 'standard');
                $product = $tagged->first() ?: ($candidates->count() === 1 ? $candidates->first() : null);
                $category = $categories[$row['product_category_name']];
                if ($product && $product->product_name === $row['product_name'] && (! $category || (int) $product->category_id !== (int) $category->id)) {
                    $report['products_reclassify']++;
                }
                $plan['products'][$key] = ['existing' => $product, 'name' => $row['product_name'], 'marker' => $productMarker,
                    'category' => $row['product_category_name'] ?? null, 'brand' => $brand, 'units' => [], 'image' => null];
                $report[$product ? 'products_reuse' : 'products_create']++;
                if (! $product && $candidates->count() > 1) {
                    if ($groupCode !== null) $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'ambiguous_material_product'];
                    else $report['warnings'][] = '第 '.$sourceRow.' 行同名商品存在多份档案，将独立建立本批商品，保留原档案。';
                }
            }
            $productEntry = &$plan['products'][$key];
            if ($productEntry['brand'] !== $brand) $productEntry['brand'] = null;
            if ($unit) $productEntry['units'][$unit->id] = true;
            $product = $productEntry['existing'];
            $candidates = $skus->filter(fn ($s) => $product && (int) $s->product_id === (int) $product->id
                && (string) $s->spec_text === $row['specification'] && $s->line_type === 'physical'
                && ($groupCode === null || $s->sku_name === $row['matched_item_name']));
            $prior = [];
            foreach ($row['prior_spec_hashes'] ?? [] as $oldHash) {
                if (isset($seededSkus[$oldHash])) $prior[] = $seededSkus[$oldHash];
            }
            $sku = $seededSkus[$hash] ?? ($prior[0] ?? null) ?? ($candidates->count() === 1 ? $candidates->first() : null);
            // 旧来源标记优先；目标规格已被另一档案占用时不能合并引用或再建一条。
            if ($prior && collect($prior)->merge($candidates)->push($sku)->unique('id')->count() > 1) {
                $report['conflicts'][] = ['source_row' => $sourceRow, 'type' => 'sku_rename_identity_conflict'];
            }
            $oldHash = $sku ? hash('sha256', $markerName."\0".$sku->spec_text) : null;
            $sameParent = $sku && $product && (int) $sku->product_id === (int) $product->id;
            $oldProduct = $sku && $groupCode !== null && ! $sameParent ? $productsById->get($sku->product_id) : null;
            $oldProductMarker = '['.self::BATCH.':product:'.hash('sha256', $markerName).']';
            $regroup = $oldProduct && ($seededSkus[$hash] ?? null) === $sku
                && $oldProduct->product_type === 'standard' && str_contains((string) $oldProduct->remark, $oldProductMarker)
                && in_array($oldProduct->product_name, [$markerName, $row['matched_item_name']], true)
                && in_array($sku->sku_name, [$markerName, $row['matched_item_name']], true)
                && $candidates->isEmpty();
            $rename = $sku && ($sameParent || $regroup) && $sku->line_type === 'physical'
                && (string) $sku->spec_text !== $row['specification']
                && (in_array($oldHash, $row['prior_spec_hashes'] ?? [], true) || ($markerSpec !== $row['specification'] && $oldHash === $hash))
                && ($seededSkus[$oldHash] ?? null) === $sku;
            $skuName = $sku?->sku_name ?? $this->skuName($row);
            if ($rename && $skuName === $this->skuName(array_replace($row, ['specification' => $sku->spec_text]))) $skuName = $this->skuName($row);
            $identityChanged = $sku && ((! $sameParent && ! $regroup)
                || ((string) $sku->spec_text !== $row['specification'] && ! $rename) || $sku->line_type !== 'physical');
            if ($sku && ! $identityChanged && $previousName !== null && $skuName === $previousName
                && ($regroup || $sameParent) && ($seededSkus[$hash] ?? null) === $sku) {
                $skuName = $this->skuName($row);
            }
            $remark = $sku?->remark;
            if ($sku && ! $identityChanged) {
                // 只替换本行已核实的旧标记，保留人工备注；再次运行直接命中新规格。
                foreach ($row['prior_spec_hashes'] ?? [] as $priorHash) {
                    if (($seededSkus[$priorHash] ?? null) === $sku) {
                        $remark = str_replace('['.self::BATCH.':sku:'.$priorHash.']', $marker, (string) $remark);
                    }
                }
                if ($rename) $report['skus_rename']++;
                if ($sku->sku_name !== $skuName) $report['sku_names_update']++;
                if ($sku->remark !== $remark) $report['sku_markers_update']++;
            }
            if ($groupCode !== null && $identityChanged && ! $sameParent) {
                $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'material_sku_parent_conflict', 'sku_code' => $sku->sku_code];
            } elseif ($regroup && ! $identityChanged) {
                $movingSkus[$sku->id] = $sourceRow;
                // 仅空置的本批原始商品可清理，手工资料和其他 SKU 仍归原档案。
                if ($oldProduct->status === 'enabled' && $oldProduct->remark === $oldProductMarker && blank($oldProduct->model) && blank($oldProduct->description)
                    && blank($oldProduct->origin) && blank($oldProduct->search_aliases) && blank($oldProduct->search_keywords)
                    && (blank($oldProduct->brand) || $oldProduct->brand === $brand)
                    && (blank($oldProduct->image) || $oldProduct->image === $item?->image_url)
                    && (! $oldProduct->category_id || (int) $oldProduct->category_id === (int) ($categories[$row['product_category_name']]->id ?? 0)
                        || (isset($row['previous_product_category_name']) && $previousCategories->get($oldProduct->category_id) === $row['previous_product_category_name']))
                    && (! $oldProduct->unit_id || (int) $oldProduct->unit_id === (int) $unit?->id)) {
                    $oldProducts[$oldProduct->id] = $oldProduct;
                }
            }
            $report[$sku ? 'skus_reuse' : 'skus_create']++;
            if ($identityChanged) $report['warnings'][] = '第 '.$sourceRow.' 行已导入 SKU 的商品、规格或行类型已人工修改，整行配置与照片保持。';
            if (! $sku && $candidates->count() > 1) {
                if ($groupCode !== null) $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'ambiguous_material_sku'];
                else $report['warnings'][] = '第 '.$sourceRow.' 行同商品同规格有多份 SKU，将独立建立本批 SKU，保留原档案。';
            }

            $existingRelations = $sku ? $relations->get($sku->id, collect()) : collect();
            $action = 'unmatched';
            if ($item) {
                $primary = $existingRelations->where('status', 'active')->where('is_primary', 1);
                $matching = $primary->count() === 1 && (int) $primary->first()->item_id === (int) $item->id
                    && (int) $primary->first()->unit_id === (int) $item->unit_id && bccomp((string) $primary->first()->qty, '1', 8) === 0;
                $eligible = $item->status === 'enabled' && $item->managementScope() === 'factory' && $item->item_type !== 'office_consumable';
                $action = $matching ? 'unchanged' : ($existingRelations->isEmpty() && ! $identityChanged && $eligible
                    && $unit && (! $sku || (int) $sku->sales_unit_id === (int) $unit->id) ? 'create' : 'preserved');
                $report['relations_'.$action]++;
                if ($action === 'preserved') $report['warnings'][] = '第 '.$sourceRow.' 行保留已有关系、销售单位或物料启停配置，未自动设置默认物料。';
            } elseif ($row['matched_item_code']) {
                $action = 'pending_material';
                $report['relations_pending_material']++;
            } else {
                $report['unmatched_skus']++;
            }
            $photo = $row['import_legacy_photo'] ? ($photos[$sourceRow] ?? []) : [];
            $skuImage = $item ? $this->existingItemImage($item, $sourceRow, $report['warnings']) : ($photo['sku'] ?? null);
            $productImage = $photo['product'] ?? null;
            foreach ($photo as $image) $report['asset_paths'][$image] = $image;
            if ($productImage && ! $productEntry['image'] && (! $product || blank($product->image))) {
                $productEntry['image'] = $productImage;
                $report['product_images_fill']++;
            }
            if ($skuImage && ! $identityChanged && (! $sku || blank($sku->image))) $report['sku_images_fill']++;
            $plan['rows'][] = ['source' => $row, 'product_key' => $key, 'marker' => $marker, 'remark' => $remark, 'existing' => $sku, 'sku_name' => $skuName,
                'identity_changed' => $identityChanged, 'regroup' => $regroup, 'rename_seeded_spec' => $rename, 'unit' => $unit, 'item' => $item, 'relation_action' => $action, 'sku_image' => $skuImage];
            $report['rows'][] = ['source_row' => $sourceRow, 'product_action' => $product ? 'reuse' : 'create',
                'sku_action' => $sku ? 'reuse' : 'create', 'existing_sku_id' => $sku?->id, 'existing_sku_code' => $sku?->sku_code,
                'old_specification' => $sku?->spec_text, 'specification' => $row['specification'],
                'old_sku_name' => $sku?->sku_name, 'remark_update' => $sku && $sku->remark !== $remark,
                'sku_name' => $skuName, 'product_name' => $productEntry['name'], 'regroup' => $regroup, 'product_category_name' => $productEntry['category'],
                'rename_seeded_spec' => $rename, 'matched_item_code' => $row['matched_item_code'],
                'relation_action' => $action, 'identity_changed' => (bool) $identityChanged];
            unset($productEntry);
        }
        foreach ($this->referencedIds(array_keys($movingSkus), [
            'erp_sales_order_lines' => ['sku_id'], 'erp_boms' => ['sku_id', 'source_sku_id'],
            'erp_mfg_work_orders' => ['sku_id'], 'erp_production_routings' => ['sku_id'],
            'erp_customization_records' => ['base_sku_id', 'custom_sku_id'], 'erp_skus' => ['base_sku_id'],
            'erp_aftersales_action_items' => ['reship_sku_id'],
        ], $lock) as $id) {
            $report['dependencies'][] = ['source_row' => $movingSkus[$id], 'type' => 'sku_regroup_has_business_references', 'sku_id' => $id];
        }
        foreach ($skus as $existing) {
            if (! isset($movingSkus[$existing->id])) unset($oldProducts[$existing->product_id]);
        }
        foreach ($plan['products'] as $entry) {
            if ($entry['existing']) unset($oldProducts[$entry['existing']->id]);
        }
        foreach ($this->referencedIds(array_keys($oldProducts), [
            'erp_sales_order_lines' => ['product_id'], 'erp_boms' => ['product_id', 'source_product_id'],
            'erp_mfg_work_orders' => ['product_id'], 'erp_production_routings' => ['product_id'], 'erp_customization_records' => ['product_id'],
        ], $lock) as $id) unset($oldProducts[$id]);
        $plan['retired_products'] = $oldProducts;
        $report['skus_regroup'] = count($movingSkus);
        $report['unused_seed_products_remove'] = count($oldProducts);
        $report['asset_paths'] = array_values($report['asset_paths']);
        $plan['report'] = $report;
        return $plan;
    }

    private function referencedIds(array $ids, array $tables, bool $lock): array
    {
        $found = [];
        if (! $ids) return [];
        foreach ($tables as $table => $columns) {
            foreach ($columns as $column) {
                $used = DB::table($table)->whereIntegerInRaw($column, $ids)->when($lock, fn ($q) => $q->lockForUpdate())->pluck($column);
                foreach ($used as $id) $found[$id] = (int) $id;
            }
        }
        return $found;
    }

    private function sourceRows(array $warehouse): array
    {
        $data = $this->readJson(self::DATA);
        if (! preg_match('/^[a-f0-9]{64}$/D', $data['metadata']['source_sha256'] ?? '')) throw new RuntimeException('历史成交清单缺少固定来源工作簿 SHA256。');
        $rows = $data['rows'] ?? null;
        if (! is_array($rows) || ! $rows || count($rows) !== ($data['metadata']['rows'] ?? null)) throw new RuntimeException('历史成交 SKU 清单条数与核对结果不符。');
        $finished = $data['metadata']['confirmed_finished_products'] ?? [];
        $materials = array_column($warehouse['materials'], null, 'item_code');
        $categories = array_column($warehouse['categories'], null, 'category_code');
        $sourceRows = $identities = $legacySkus = $materialCodes = $salesCategories = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['source_row'] ?? null) || $row['source_row'] < 8 || $row['source_row'] > 903
                || isset($sourceRows[$row['source_row']])) throw new RuntimeException('历史成交 SKU 来源行号缺失或重复。');
            $sourceRows[$row['source_row']] = true;
            if (empty($row['legacy_product_ids']) || empty($row['legacy_sku_ids'])) throw new RuntimeException('历史成交 SKU 缺少核对过的旧商品或规格编号。');
            foreach ($row['legacy_sku_ids'] as $id) {
                if (! is_int($id) || $id < 1 || isset($legacySkus[$id])) throw new RuntimeException('有效旧规格编号缺失或重复：'.$id);
                $legacySkus[$id] = true;
            }
            foreach (['product_name' => 160, 'specification' => 255, 'product_category_name' => 120] as $field => $maximum) {
                if (! is_string($row[$field] ?? null) || trim($row[$field]) === '' || mb_strlen($row[$field]) > $maximum) {
                    throw new RuntimeException('历史成交 SKU 字段缺失或超长：'.$field.'（第 '.$row['source_row'].' 行）。');
                }
            }
            $name = $row['product_name'];
            if (isset($salesCategories[$name]) && $salesCategories[$name] !== $row['product_category_name']) {
                throw new RuntimeException('同一商品的销售分类不一致：'.$name);
            }
            $salesCategories[$name] = $row['product_category_name'];
            foreach (['unit_name', 'matched_item_code', 'matched_item_name', 'matched_item_spec'] as $field) {
                if (! array_key_exists($field, $row) || ($row[$field] !== null && ! is_string($row[$field]))) {
                    throw new RuntimeException('历史成交 SKU 缺少明确字段：'.$field.'。');
                }
            }
            if (! is_bool($row['import_legacy_photo'] ?? null)) throw new RuntimeException('历史成交 SKU 必须明确是否导入旧照片。');
            if (! $row['matched_item_code'] && ($row['matched_item_name'] !== null || $row['matched_item_spec'] !== null)) {
                throw new RuntimeException('未匹配历史成交 SKU 不得携带物料身份。');
            }
            if ($code = $row['matched_item_code']) {
                $material = $materials[$code] ?? null;
                $category = $categories[$material['category_code'] ?? ''] ?? null;
                $visited = [];
                while ($category && $category['parent_code'] !== null) {
                    if (isset($visited[$category['category_code']])) throw new RuntimeException('物料分类存在循环：'.$code);
                    $visited[$category['category_code']] = true;
                    $category = $categories[$category['parent_code']] ?? null;
                }
                if (! $category || ($row['material_product_category_code'] ?? null) !== $category['category_code']
                    || $row['product_name'] !== $category['category_name'] || isset($materialCodes[$code])
                    || $row['matched_item_name'] !== $material['item_name'] || $row['matched_item_spec'] !== ($material['spec'] ?? null)
                    || $row['specification'] !== (filled($row['matched_item_spec']) ? $row['matched_item_spec'] : $row['matched_item_name'])) {
                    throw new RuntimeException('销售商品应使用物料一级分类，每个关联 SKU 应对应唯一的物料档案：'.$code);
                }
                $materialCodes[$code] = true;
            } elseif (! in_array($row['product_name'], $finished, true) || count($row['legacy_product_ids']) !== 1) {
                throw new RuntimeException('未关联物料的销售规格必须属于已确认的成品：'.$row['product_name']);
            }
            $identity = $row['product_name']."\0".$this->skuName($row)."\0".$row['specification'];
            if (isset($identities[$identity])) throw new RuntimeException('历史成交商品与规格重复，不能按行号重复建档。');
            $identities[$identity] = true;
        }
        usort($rows, fn ($a, $b) => $a['source_row'] <=> $b['source_row']);
        return $rows;
    }

    public static function skuName(array $row): string
    {
        if ($row['matched_item_code']) return $row['matched_item_name'];
        $name = mb_stripos($row['specification'], $row['product_name']) !== false
            ? $row['specification'] : $row['product_name'].' '.$row['specification'];
        // 完整规格仍保存在 spec_text；名称字段只保留可供选择器直接辨认的前缀。
        return mb_strlen($name) <= 160 ? $name : mb_substr($name, 0, 159).'…';
    }

    private function photos(array $rows): array
    {
        $data = $this->readJson(self::PHOTOS);
        if (! is_array($data['rows'] ?? null)) throw new RuntimeException('历史成交照片映射缺少 rows。');
        $source = $this->readJson(self::DATA);
        if (($data['metadata']['source_sha256'] ?? null) !== $source['metadata']['source_sha256']) {
            throw new RuntimeException('历史成交照片与 SKU 清单的来源工作簿 SHA256 不一致，不可按行号绑定图片。');
        }
        $allowed = array_column($rows, 'import_legacy_photo', 'source_row');
        $sourceRows = array_column($rows, null, 'source_row');
        $result = [];
        foreach ($data['rows'] as $row) {
            $sourceRow = $row['source_row'] ?? null;
            if (! is_int($sourceRow) || ! array_key_exists($sourceRow, $allowed)) throw new RuntimeException('历史成交照片映射的来源行无效。');
            if (! $allowed[$sourceRow]) continue;
            if (($row['visually_reviewed'] ?? false) !== true) throw new RuntimeException('历史成交照片尚未经目视核对（第 '.$sourceRow.' 行）。');
            if (($row['product_name'] ?? null) !== $sourceRows[$sourceRow]['product_name']
                || ($row['specification'] ?? null) !== $sourceRows[$sourceRow]['specification']) {
                throw new RuntimeException('历史成交照片的商品或规格与来源行不符（第 '.$sourceRow.' 行）。');
            }
            $entries = [];
            // 行级核实的商品图也只落到此 SKU；只有显式通用图才能共享给整个商品。
            if (! empty($row['image'])) $entries[] = ['scope' => $row['image_scope'] ?? null, 'target' => 'sku', 'image' => $row['image'], 'sha256' => $row['sha256'] ?? null];
            if (! empty($row['product_image'])) $entries[] = ['scope' => 'product', 'target' => 'product', 'image' => $row['product_image'], 'sha256' => $row['product_sha256'] ?? null];
            foreach ($entries as $entry) {
                $scope = $entry['scope'];
                $image = $entry['image'];
                if (! in_array($scope, ['sku', 'product'], true) || ! preg_match('/^[a-f0-9]{64}$/D', $entry['sha256'] ?? '')) {
                    throw new RuntimeException('历史成交照片的适用范围或核对指纹无效（第 '.$sourceRow.' 行）。');
                }
                $url = $this->legacyPhotoUrl($image);
                $target = $entry['target'];
                if (isset($result[$sourceRow][$target]) && $result[$sourceRow][$target] !== $url) throw new RuntimeException('同一历史成交规格存在多张不同的同用途照片，请先明确封面。');
                $result[$sourceRow][$target] = $url;
            }
        }
        $previousFiles = $data['previous_local_files'] ?? [];
        foreach ($previousFiles as $file => $url) {
            if (! preg_match('/^[a-f0-9]{20}\.(?:jpe?g|png|gif|webp)$/D', $file)) throw new RuntimeException('旧版历史图片文件名无效。');
            $this->legacyPhotoUrl($url);
        }
        return [$result, $previousFiles];
    }

    private function legacyPhotoUrl(string $url): string
    {
        if (strlen($url) > 191 || str_contains($url, '..') || ! preg_match('~^https://(?:media\.sdjiantan\.com|jiantan-erp\.oss-cn-qingdao\.aliyuncs\.com)/uploads/[A-Za-z0-9_./%-]+$~D', $url)) {
            throw new RuntimeException('历史照片需要使用已核对的旧 ERP 原图 URL。');
        }
        return $url;
    }

    private function existingItemImage(Item $item, int $sourceRow, array &$warnings): ?string
    {
        $image = trim((string) $item->image_url);
        if ($image === '') return null;
        if (! preg_match('~^https?://~i', $image) || mb_strlen($image) > 191) {
            $warnings[] = '第 '.$sourceRow.' 行物料图片不符合 SKU 图片 URL/长度要求，保留原物料图片，本行不复制。';
            return null;
        }
        return $image;
    }

    private function counters(bool $lock): array
    {
        $result = [];
        foreach (['item_category' => ['erp_item_categories', 'category_code', 'IC', 6], 'product' => ['erp_products', 'product_code', 'PROD', 6], 'sku' => ['erp_skus', 'sku_code', 'SKU', 8]] as $type => [$table, $field, $prefix, $length]) {
            $rule = DB::table('erp_document_number_rules')->where('document_type', $type)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (! $rule || ! $rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== ''
                || (int) $rule->sequence_length !== $length || $rule->reset_cycle !== 'none') {
                throw new RuntimeException('历史成交 SKU 导入要求已启用的正式 '.$type.' 编号规则；保留现有自定义配置，请先人工核对。');
            }
            $minimum = 0;
            foreach (DB::table($table)->pluck($field) as $code) {
                if (preg_match('/^'.$prefix.'(\d{'.$length.',})$/D', $code, $parts)) $minimum = max($minimum, (int) $parts[1]);
            }
            $result[] = ['document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none',
                'number_date' => '1970-01-01', 'minimum_sequence' => $minimum];
        }
        return $result;
    }

    private function readJson(string $path): array
    {
        if (! is_file($path)) throw new RuntimeException('历史成交导入包缺少文件：'.basename($path));
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) throw new RuntimeException('历史成交导入文件格式无效：'.basename($path));
        return $data;
    }
}
