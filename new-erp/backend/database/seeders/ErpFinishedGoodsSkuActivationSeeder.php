<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, ItemCategory, Product, Sku, SkuItemRelation, Unit, Warehouse};
use App\Services\Erp\{DocumentNumberService, ItemCategoryApplicationService, MasterDataApplicationService, MaterialPolicyApplicationService, SerialNumberService, SkuItemDefaultRelationService};
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 在销售目录导入后独立运行。一个成品规格对应一个物料，绑定完成后才正式启用 SKU。 */
class ErpFinishedGoodsSkuActivationSeeder extends Seeder
{
    private const BATCH = 'historical-sales-20261201';

    private const PURCHASED = [
        '304方腿供水器', '304方腿供水器大', '304卧式供水器', '304卧式供水器大', '304圆座供水器',
        '316母婴供水器', '碳素钢供水器', '碳素钢卧式供水器', '泵罐一体供水器',
    ];

    private const ASSEMBLED = [
        '单滤双滤增压一体机' => 'SLZY', '砂炭过滤增压一体机' => 'STZY', '软化增压一体机' => 'RHZY',
        '反渗透直饮净水设备' => 'FST', '软水宝' => 'RSB', '304方形水箱' => 'FXSX',
        '前置过滤罐' => 'QZGL', '智能控制供水器' => 'ZKGS',
    ];

    public function preflight(): array
    {
        return DB::transaction(fn () => $this->sync(false));
    }

    public function run(): void
    {
        $result = DB::transaction(fn () => $this->sync(true), 5);
        $this->command?->info(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function sync(bool $write): array
    {
        SeedSafety::assertSchema();
        $source = json_decode(file_get_contents(__DIR__.'/data/erp_historical_sales_skus_20261201.json'), true, 512, JSON_THROW_ON_ERROR);
        $families = array_merge(self::PURCHASED, array_keys(self::ASSEMBLED));
        $confirmed = $source['metadata']['confirmed_finished_products'] ?? [];
        if (array_diff($families, $confirmed) || array_diff($confirmed, $families) || ! $source['rows']
            || count($source['rows']) !== $source['metadata']['rows']) {
            throw new RuntimeException('销售清单或成品范围发生变化，请先核对采购、组装口径。');
        }
        $this->numberRules($write);
        $query = static fn (string $model) => $model::query()->when($write, fn ($q) => $q->lockForUpdate());
        $master = app(MasterDataApplicationService::class);
        $numbers = app(DocumentNumberService::class);
        $report = ['mode' => $write ? 'apply' : 'read_only', 'categories_create' => 0, 'stock_unit_create' => 0,
            'purchased' => 0, 'assembled' => 0, 'finished_items_create' => 0, 'finished_items_reuse' => 0,
            'finished_items_sync' => 0, 'sku_naming_pending' => 0, 'naming_rows' => [], 'dependencies' => [], 'conflicts' => [],
            'finished_allow_customized' => 0, 'finished_allow_special_customized' => 0, 'sku_customization_sync' => 0,
            'policies_create' => 0, 'relations_create' => 0, 'relations_reuse' => 0, 'sku_enable' => 0, 'sku_already_enabled' => 0];

        $units = $query(Unit::class)->get()->keyBy('id');
        $matchingUnits = $units->filter(fn ($u) => $u->unit_name === '台' || $u->unit_code === 'TAI');
        $stockUnit = $matchingUnits->first();
        if ($matchingUnits->count() > 1 || ($stockUnit && ($stockUnit->unit_name !== '台' || $stockUnit->unit_type !== 'quantity'
            || $stockUnit->status !== 'enabled' || $stockUnit->is_legacy || $stockUnit->allow_decimal))) {
            throw new RuntimeException('成品库存单位“台”存在冲突。');
        }
        if (! $stockUnit) {
            $report['stock_unit_create']++;
            if ($write) $stockUnit = $master->create('units', Unit::class, ['unit_code' => 'TAI', 'unit_name' => '台', 'symbol' => '台',
                'unit_type' => 'quantity', 'allow_decimal' => false, 'decimal_places' => 0, 'status' => 'enabled', 'sort_order' => 120], null);
        }
        $warehouse = $query(Warehouse::class)->where('warehouse_code', 'WH00002')->first();
        if (! $warehouse || $warehouse->warehouse_name !== '成品仓库' || $warehouse->managementScope() !== 'factory' || $warehouse->status !== 'enabled') {
            throw new RuntimeException('请先核对正式成品仓库 WH00002。');
        }
        $categories = [];
        foreach ($families as $family) {
            $matches = $query(ItemCategory::class)->where('category_type', 'item')->where('management_scope', 'factory')->where('category_name', $family)->get();
            $category = $matches->first();
            if ($matches->count() > 1 || ($category && ($category->status !== 'enabled' || $category->children()->exists()))) {
                throw new RuntimeException('成品物料分类有重名、停用或非末级情况：'.$family);
            }
            if (! $category) {
                $report['categories_create']++;
                if ($write) $category = app(ItemCategoryApplicationService::class)->create(['category_code' => $numbers->next('item_category'),
                    'category_name' => $family, 'management_scope' => 'factory', 'status' => 'enabled']);
            }
            $categories[$family] = $category;
        }

        $parentNames = array_unique(array_filter(array_merge(array_column($source['rows'], 'product_name'), array_column($source['rows'], 'matched_item_name'))));
        $products = $query(Product::class)->whereIn('product_name', $parentNames)->get()->keyBy('id');
        $skus = $query(Sku::class)->whereIntegerInRaw('product_id', $products->modelKeys())->where('is_custom_sku', false)->get();
        $skuIndex = $seededSkus = [];
        foreach ($skus as $sku) {
            $product = $products->get($sku->product_id);
            if ($product) $skuIndex[$product->product_name][$sku->spec_text][] = $sku;
            if (preg_match('/\['.self::BATCH.':sku:([a-f0-9]{64})\]/', (string) $sku->remark, $match)) {
                if (isset($seededSkus[$match[1]])) throw new RuntimeException('历史成交 SKU 来源标记重复，请先核对。');
                $seededSkus[$match[1]] = $sku;
            }
        }
        $primary = $query(SkuItemRelation::class)->whereIntegerInRaw('sku_id', $skus->modelKeys())
            ->where('status', 'active')->where('is_primary', true)->get()->groupBy('sku_id');
        $itemCodes = array_values(array_filter(array_column($source['rows'], 'matched_item_code')));
        $items = $query(Item::class)->whereIn('item_code', $itemCodes)->orWhereIn('item_name', $skus->pluck('sku_name'))
            ->orWhereIntegerInRaw('id', $primary->flatten(1)->pluck('item_id')->all())
            ->orWhereIntegerInRaw('category_id', collect($categories)->filter()->pluck('id')->all())->get();
        $byCode = $items->keyBy('item_code');
        $byId = $items->keyBy('id');
        $byCategorySpec = $byNameSpec = [];
        foreach ($items as $item) {
            $byCategorySpec[$item->category_id][$item->spec][] = $item;
            $byNameSpec[$item->item_name][$item->spec][] = $item;
        }
        $usedPrefixes = $query(Item::class)->whereNotNull('serial_number_prefix')->where('serial_tracking_mode', '<>', 'none')
            ->pluck('item_code', 'serial_number_prefix')->all();
        $seen = [];
        foreach ($source['rows'] as $row) {
            $family = $row['product_name'];
            $spec = $row['specification'];
            $code = $row['matched_item_code'];
            $item = null;
            if ($code !== null) {
                $item = $byCode->get($code);
                if (! $item || $item->item_name !== $row['matched_item_name'] || $item->spec !== $row['matched_item_spec']
                    || $item->status !== 'enabled' || $item->managementScope() !== 'factory' || $units->get($item->unit_id)?->status !== 'enabled') {
                    throw new RuntimeException('请先导入并核对仓库物料：'.$code);
                }
            } elseif (! array_key_exists($family, $categories)) {
                throw new RuntimeException('未确认供给方式的成品：'.$family);
            }
            // 兼容已经导入、尚未按物料大类重新归并的旧商品；始终核对具体 SKU 和规格。
            $parentNames = $item ? array_unique([$family, $item->item_name]) : [$family];
            $matches = [];
            foreach ($parentNames as $name) {
                foreach ($skuIndex[$name][$spec] ?? [] as $candidate) {
                    if (! $item || $candidate->sku_name === $item->item_name) $matches[$candidate->id] = $candidate;
                }
            }
            // 老库可能已同步仓库改名、尚未重跑历史销售导入。只认可原始来源标记和同一有效默认关系，
            // 不按同名或同规格猜测，也不在成品激活时改写销售档案。
            $priorMaterialSku = null;
            if ($item && isset($row['previous_sales_name'])) {
                $oldName = $row['previous_sales_name'];
                $oldSpec = filled($row['matched_item_spec']) ? $row['matched_item_spec'] : $oldName;
                $candidate = $seededSkus[hash('sha256', $oldName."\0".$oldSpec)] ?? null;
                if ($candidate && $candidate->sku_name === $oldName && $candidate->spec_text === $oldSpec
                    && $products[$candidate->product_id]->product_name === $family
                    && (int) $primary->get($candidate->id)?->first()?->item_id === (int) $item->id) {
                    $priorMaterialSku = $matches[$candidate->id] = $candidate;
                }
            }
            if ($code === null) {
                foreach ($row['prior_spec_hashes'] ?? [] as $hash) {
                    $candidate = $seededSkus[$hash] ?? null;
                    if ($candidate && $products[$candidate->product_id]->product_name === $family) $matches[$candidate->id] = $candidate;
                }
            }
            if (count($matches) !== 1) throw new RuntimeException('销售 SKU 缺失或有歧义，请先核对历史成交销售 Seeder：'.$family.' '.$spec.' '.$code);
            $sku = reset($matches);
            $skuName = $sku->sku_name;
            $namingPending = $sku !== $priorMaterialSku && (string) $sku->spec_text !== $spec;
            if ($namingPending) {
                $oldHash = hash('sha256', $family."\0".$sku->spec_text);
                if ($code !== null || ! in_array($oldHash, $row['prior_spec_hashes'] ?? [], true) || ($seededSkus[$oldHash] ?? null) !== $sku) {
                    throw new RuntimeException('销售 SKU 规格已人工修改，请先核对：'.$sku->sku_code);
                }
                // 只读预检展示先清洗销售目录后的计划；写入仍要求先运行历史销售 Seeder。
                if ($write) throw new RuntimeException('请先运行历史成交销售 Seeder 原位更新规格，再激活成品：'.$sku->sku_code);
                $report['sku_naming_pending']++;
                if ($skuName === ErpHistoricalSalesSkuSeeder::skuName(array_replace($row, ['specification' => $sku->spec_text]))) {
                    $skuName = ErpHistoricalSalesSkuSeeder::skuName($row);
                }
            }
            $product = $products[$sku->product_id];
            $salesUnit = $units->get($sku->sales_unit_id);
            if (isset($seen[$sku->id]) || $product->status !== 'enabled' || $sku->line_type !== 'physical'
                || blank($sku->sku_code) || blank($sku->sku_name) || ! $salesUnit || $salesUnit->status !== 'enabled') {
                throw new RuntimeException('销售档案重复或不满足启用条件：'.$sku->sku_code);
            }
            $seen[$sku->id] = true;
            $bindings = $primary->get($sku->id, collect());
            if ($bindings->count() > 1) throw new RuntimeException('SKU 存在多个有效默认物料：'.$sku->sku_code);
            $relation = $bindings->first();
            if ($code === null) {
                if (! in_array($salesUnit->unit_name, ['个', '件', '台'], true)) throw new RuntimeException('成品销售单位与一台成品的换算需核对：'.$sku->sku_code);
                $assembled = isset(self::ASSEMBLED[$family]);
                $report[$assembled ? 'assembled' : 'purchased']++;
                $category = $categories[$family];
                $candidates = $category ? ($byCategorySpec[$category->id][$spec] ?? []) : [];
                if (count($candidates) > 1) throw new RuntimeException('同一物料分类和规格有多个成品档案：'.$family.' '.$spec);
                // 已绑定物料是稳定身份；清洗规格后不能只按新文本查找，否则会漏掉原物料。
                $item = $relation ? $byId->get($relation->item_id) : ($candidates[0] ?? null);
                if ($relation && (! $item || ! $category || (int) $item->category_id !== (int) $category->id
                    || ($candidates && (int) $candidates[0]->id !== (int) $item->id))) {
                    throw new RuntimeException('现有默认物料与成品分类或目标规格冲突：'.$sku->sku_code);
                }
                if (! $item && ! empty($byNameSpec[$skuName][$spec])) throw new RuntimeException('同名同规格的物料已存在于其他分类：'.$skuName);
                $policy = self::inventoryPolicy($assembled);
                $itemMarker = '['.self::BATCH.':item:'.$row['source_row'].']';
                $nameChanges = [];
                if ($item) {
                    $report['finished_items_reuse']++;
                    if ($item->item_type !== 'finished_product' || $item->status !== 'enabled' || $item->managementScope() !== 'factory' || ! $stockUnit || (int) $item->unit_id !== (int) $stockUnit->id
                        || $item->manufacturing_strategy !== ($assembled ? 'make' : 'purchase') || ! $item->is_stock_item
                        || $item->is_purchase_item !== ! $assembled || $item->is_production_item !== $assembled
                        || $item->serialTrackingMode() !== $policy['serial_tracking_mode'] || $item->production_execution_mode !== $policy['production_execution_mode']
                        || ($assembled && ! preg_match(SerialNumberService::PREFIX_PATTERN, (string) $item->serial_number_prefix))) {
                        throw new RuntimeException('已有成品物料的单位或采购、生产、追溯口径有差异：'.$item->item_code);
                    }
                    if ($item->spec !== $spec || $item->item_name !== $skuName) {
                        $nameChanges = $this->seededItemNameChanges($item, $sku, $relation, $row, $skuName, $itemMarker);
                        $report['finished_items_sync']++;
                        if ($write) $item->update($nameChanges);
                    }
                    $image = $sku->image ?: $product->image;
                    if ($write && blank($item->image_url) && filled($image)) $item->update(['image_url' => $image]);
                } else {
                    $report['finished_items_create']++;
                    // 同一商品的组装规格共用字母开头，来源表行号逐位映射为 A～J，确保型号前缀稳定且不重复。
                    $prefix = $assembled ? self::assembledPrefix($family, $row['source_row']) : null;
                    if ($prefix !== null && isset($usedPrefixes[$prefix])) throw new RuntimeException('成品序列号前缀已占用：'.$prefix);
                    if ($prefix !== null) $usedPrefixes[$prefix] = $sku->sku_code;
                    if ($write) $item = $master->create('items', Item::class, [
                        'item_code' => $numbers->next('item'), 'item_name' => $skuName, 'spec' => $spec, 'item_type' => 'finished_product',
                        'remark' => $itemMarker,
                        'management_scope' => 'factory', 'category_id' => $category->id, 'unit_id' => $stockUnit->id, 'status' => 'enabled',
                        'default_warehouse_id' => $warehouse->id, 'image_url' => $sku->image ?: $product->image,
                        'is_stock_item' => true, 'is_purchase_item' => ! $assembled, 'is_production_item' => $assembled,
                        'manufacturing_strategy' => $assembled ? 'make' : 'purchase', 'material_management_mode' => 'quantity', 'cutting_mode' => 'none',
                        'is_serial_managed' => $assembled, 'serial_tracking_mode' => $policy['serial_tracking_mode'],
                        'serial_number_prefix' => $prefix, 'production_execution_mode' => $policy['production_execution_mode'],
                    ], null);
                }
                if ($namingPending || $nameChanges) {
                    $report['naming_rows'][] = ['source_row' => $row['source_row'], 'sku_id' => $sku->id, 'sku_code' => $sku->sku_code,
                        'sku_naming_pending' => $namingPending, 'item_id' => $item?->id, 'item_code' => $item?->item_code,
                        'item_action' => $nameChanges ? 'sync' : ($item ? 'reuse' : 'create'), 'item_name' => $skuName, 'spec' => $spec];
                }
                if ($this->ensurePolicy($item, $policy, $write)) $report['policies_create']++;
                $allowSpecial = in_array($spec, ['定制款', '特殊定制款'], true);
                $report['finished_allow_customized']++;
                if ($allowSpecial) $report['finished_allow_special_customized']++;
                $customization = ['allow_customized' => true, 'allow_special_customized' => $allowSpecial, 'is_customizable' => true];
                if (! $allowSpecial) {
                    $customization += ['special_custom_drawing_required' => false, 'special_custom_agreement_required' => false, 'special_custom_description_required' => false];
                }
                $sku->fill($customization);
                if ($sku->isDirty(array_keys($customization))) $report['sku_customization_sync']++;
                $sku->is_need_production = $assembled;
                if ($assembled) $sku->is_need_bom = true;
                if ($write && $sku->isDirty()) $sku->save();
            }
            if ($relation) {
                if (! $item || (int) $relation->item_id !== (int) $item->id || (int) $relation->unit_id !== (int) $item->unit_id
                    || bccomp((string) $relation->qty, '1', 8) !== 0) throw new RuntimeException('SKU 现有默认物料或换算数量有差异：'.$sku->sku_code);
                $report['relations_reuse']++;
            } else {
                if ($code !== null && (int) $sku->sales_unit_id !== (int) $item->unit_id) throw new RuntimeException('请先核对销售单位与物料单位的换算：'.$sku->sku_code);
                $report['relations_create']++;
                if ($write) app(SkuItemDefaultRelationService::class)->setPrimary($sku->id, $item->id, '首次设置', '销售规格对应一个库存单位', null, '系统');
            }
            if ($sku->status === 'enabled') {
                $report['sku_already_enabled']++;
            } else {
                $report['sku_enable']++;
                if ($write) $master->setStatus($sku, 'enabled');
            }
        }
        return $report;
    }

    private function seededItemNameChanges(Item $item, Sku $sku, ?SkuItemRelation $relation, array $row, string $skuName, string $marker): array
    {
        $hashes = array_merge([hash('sha256', $row['product_name']."\0".$row['specification'])], $row['prior_spec_hashes'] ?? []);
        $itemHash = hash('sha256', $row['product_name']."\0".$item->spec);
        $seededSku = preg_match('/\['.self::BATCH.':sku:([a-f0-9]{64})\]/', (string) $sku->remark, $match)
            && in_array($match[1], $hashes, true);
        // 旧版物料没有来源标记，须同时核对本批 SKU、首次系统默认关系和未被改写的完整名称/规格。
        $seededItem = str_contains((string) $item->remark, $marker) || ($relation && $relation->relation_type === 'primary'
            && $relation->operator_name === '系统' && $relation->change_reason === '首次设置' && $relation->remark === '销售规格对应一个库存单位');
        if (! $relation || ! $seededSku || ! $seededItem || ! in_array($itemHash, $hashes, true)
            || $item->item_name !== ErpHistoricalSalesSkuSeeder::skuName(array_replace($row, ['specification' => $item->spec]))
            || $skuName !== ErpHistoricalSalesSkuSeeder::skuName($row)) {
            throw new RuntimeException('成品物料名称或规格不是本批原始值，保留人工配置，请核对：'.$item->item_code);
        }
        return ['item_name' => $skuName, 'spec' => $row['specification'],
            'remark' => str_contains((string) $item->remark, $marker) ? $item->remark : ((string) $item->remark === '' ? $marker : $item->remark."\n".$marker)];
    }

    private function ensurePolicy(?Item $item, array $policy, bool $write): bool
    {
        $policies = $item ? $item->materialPolicies()->when($write, fn ($q) => $q->lockForUpdate())->get() : collect();
        if ($policies->isEmpty()) {
            if ($write) app(MaterialPolicyApplicationService::class)->activate($item, $policy, null);
            return true;
        }
        $active = $policies->where('status', 'active');
        if ($active->count() !== 1) throw new RuntimeException('已有成品物料没有唯一生效策略：'.$item->item_code);
        foreach (['is_stock_managed', 'inventory_management_mode', 'future_route', 'post_purchase_action', 'serial_tracking_mode', 'production_execution_mode'] as $field) {
            if ($active->first()->{$field} !== $policy[$field]) throw new RuntimeException('成品物料的生效策略与本批口径不同：'.$item->item_code.' '.$field);
        }
        return false;
    }

    public static function assembledPrefix(string $family, int $source): string
    {
        return self::ASSEMBLED[$family].strtr((string) $source, '0123456789', 'ABCDEFGHIJ');
    }

    public static function inventoryPolicy(bool $assembled): array
    {
        return ['template_code' => 'inventory_material', 'is_stock_managed' => true, 'inventory_management_mode' => 'standard',
            'requires_custodian' => false, 'is_returnable' => false, 'requires_capitalization' => false,
            'serial_tracking_mode' => $assembled ? 'required' : 'none', 'production_execution_mode' => $assembled ? 'unit' : 'quantity',
            'serial_generation_stage' => 'before_finished_goods_posting', 'serial_generation_routing_operation_id' => null,
            'post_purchase_action' => 'inventory_receipt', 'consumption_confirmation_mode' => 'none',
            'future_route' => 'inventory', 'future_bearer_type' => 'company'];
    }

    private function numberRules(bool $write): void
    {
        foreach (['item_category' => ['erp_item_categories', 'category_code', 'IC', 6], 'item' => ['erp_items', 'item_code', 'ITEM', 8]] as $type => [$table, $column, $prefix, $length]) {
            $rule = DB::table('erp_document_number_rules')->where('document_type', $type)->when($write, fn ($q) => $q->lockForUpdate())->first();
            if (! $rule || ! $rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== '' || $rule->reset_cycle !== 'none' || (int) $rule->sequence_length !== $length) {
                throw new RuntimeException('请先核对正式编号规则：'.$type);
            }
            if ($write) {
                $max = 0;
                foreach (DB::table($table)->pluck($column) as $code) {
                    if (preg_match('/^'.$prefix.'(\d+)$/D', $code, $parts)) $max = max($max, (int) $parts[1]);
                }
                SeedSafety::restoreCounterMinimum(['document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none',
                    'number_date' => '1970-01-01', 'minimum_sequence' => $max]);
            }
        }
    }
}
