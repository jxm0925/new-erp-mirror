<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Erp\{Bom, Item, ItemCategory, MfgWorkOrder, Product, Sku, Unit, Warehouse};
use App\Services\Erp\{BomApplicationService, DocumentNumberService, MasterDataApplicationService, MaterialPolicyApplicationService, SerialNumberService, SkuAggregateApplicationService, SkuItemDefaultRelationService};
use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Database\Eloquent\{Collection, Model};
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/** 在成品激活后运行。一个源表的两个容量共用来源行，不共用 BOM 位置或规则。 */
final class ErpStandardProductBomSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        $data = $this->manifest();
        // 与历史销售导入相同的 CLI 系统操作者，不借用某位员工的账号。
        $actor = (object) ['legacy_id' => null, 'username' => 'system-seeder', 'nickname' => '系统', 'auth_group_names' => '["Admin group"]'];
        $materials = $this->warehouseMaterials($data);
        foreach ($data['supplemental_materials'] as $key => $row) {
            $materials[$key] = $this->supplement($key, $row);
        }

        $options = array_column($data['option_definitions'], null, 'option_code');
        $created = $skipped = 0;
        foreach ($data['sheets'] as $sheet) {
            $product = $this->requireOne(
                Product::where('product_name', $sheet['product_name'])->lockForUpdate()->get(),
                "缺少标品所属商品「{$sheet['product_name']}」，请先执行 php artisan db:seed 或依次运行 ErpHistoricalSalesSkuSeeder 与 ErpFinishedGoodsSkuActivationSeeder。",
                "存在多个同名商品「{$sheet['product_name']}」，请先清理重名商品档案后再执行标品 BOM 导入。",
            );
            foreach ($sheet['outputs'] as $target) {
                $output = $this->output($product, $sheet, $target, $actor);
                // 锁产出物料后再查整份版本。人工停用、草稿、回收站和已修改的规则都必须保持原样。
                $versions = Bom::withTrashed()->where('output_item_id', $output->id)->lockForUpdate()->get();
                if ($versions->where('bom_type', 'standard')->where('version', 'V1.0')->isNotEmpty()) {
                    $skipped++;
                    continue;
                }
                if ($versions->contains(fn (Bom $bom) => ! $bom->trashed() && $bom->is_default)) {
                    throw new RuntimeException('保留已有其他默认版本，请先核对：'.$output->item_code);
                }
                // 正式提交会自动重算被阻塞工单。初始化不允许顺带下达已有订单。
                if (MfgWorkOrder::where('item_id', $output->id)->where('status', 'planned')->whereIn('source_type', ['sales_order', 'work_order'])
                    ->where('block_reason', '<>', '')->lockForUpdate()->first(['id'])) {
                    throw new RuntimeException('存在待重新下达的工单，请先核对：'.$output->item_code);
                }

                $payload = $this->payload($sheet, $data['tanks'][$target['tank_capacity']], $materials, $options);
                $session = (string) Str::uuid();
                $number = app(DocumentNumberService::class)->reserve('bom', $session, null, self::class);
                // 物料级标准版同时适用于备货与销售。由正式服务占用位置、保存规则、查环、启用、设默认并消费编号。
                app(BomApplicationService::class)->create($payload + [
                    'bom_name' => $output->item_name, 'output_item_id' => $output->id, 'product_id' => null, 'sku_id' => null,
                    'bom_type' => 'standard', 'version' => 'V1.0', 'submit_after_save' => true, 'set_default' => true,
                    'creation_session_id' => $session, 'reservation_token' => $number->reservation_token,
                    'remark' => $data['source']['file_name'].' · '.$sheet['sheet_name'],
                ], $actor, false);
                $created++;
            }
        }
        $this->command?->info("标品 BOM 新建 {$created} 份，保留 {$skipped} 份原版本。");
    }

    /**
     * @template T of Model
     * @param Collection<int, T> $matches
     * @return T
     */
    private function requireOne(Collection $matches, string $missing, string $multiple): Model
    {
        if ($matches->isEmpty()) {
            throw new RuntimeException($missing);
        }
        if ($matches->count() > 1) {
            throw new RuntimeException($multiple);
        }

        return $matches->first();
    }

    private function manifest(): array
    {
        $data = json_decode(file_get_contents(__DIR__.'/data/standard_product_boms_202612.json'), true, 512, JSON_THROW_ON_ERROR);
        if ($data['schema_version'] !== 1 || ! preg_match('/^[a-f0-9]{64}$/D', $data['source']['sha256'])
            || $data['source']['size_bytes'] <= 0 || count($data['supplemental_materials']) !== 6) {
            throw new RuntimeException('标品 BOM 清单来源或补料信息不完整。');
        }
        $seen = [];
        $totals = ['sheets' => count($data['sheets']), 'source_rows' => 0, 'boms' => 0, 'base_lines' => 0];
        foreach ($data['sheets'] as $sheet) {
            $rows = $sheet['rows'];
            $base = array_filter($rows, fn ($row) => empty($row['conditional_only']));
            if (count(array_unique(array_column($rows, 'source_row'))) !== count($rows)
                || count($base) !== $sheet['base_lines'] || count(array_filter($base, fn ($r) => $r['material'] === 'tank')) !== 1) {
                throw new RuntimeException('来源行、基准用料或压力罐数量异常：'.$sheet['sheet_name']);
            }
            foreach ($rows as $row) {
                if (! is_int($row['qty']) || $row['qty'] <= 0) throw new RuntimeException($sheet['sheet_name'].' R'.$row['source_row'].' 用量无效。');
            }
            $totals['source_rows'] += count($rows);
            foreach ($sheet['outputs'] as $target) {
                $key = $sheet['product_name'].' '.$target['specification'];
                if (isset($seen[$key]) || ! isset($data['tanks'][$target['tank_capacity']])) throw new RuntimeException('标品重复或压力罐规格无效：'.$key);
                $seen[$key] = true;
                $totals['boms']++;
                $totals['base_lines'] += count($base);
            }
        }
        if ($totals != $data['totals'] || $totals['sheets'] !== 10 || $totals['boms'] !== 19) {
            throw new RuntimeException('标品 BOM 清单汇总与明细不一致。');
        }
        return $data;
    }

    /** 编码只在原料主档及规格也相符时使用，不能把旧库中恰好占用同一编号的物料带入 BOM。 */
    private function warehouseMaterials(array $data): array
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/data/warehouse_raw_materials.json'), true, 512, JSON_THROW_ON_ERROR);
        $warehouse = array_column($manifest['materials'], null, 'item_code');
        $codes = [];
        foreach ($data['sheets'] as $sheet) {
            foreach ($sheet['rows'] as $row) {
                $key = $row['material'];
                if ($key !== 'tank' && ! isset($data['supplemental_materials'][$key])) $codes[$key] = true;
            }
        }
        foreach ($data['tanks'] as $capacity => $pair) {
            foreach (['1.5厚', '2.0厚'] as $thickness) {
                $code = $pair[$thickness];
                if (($warehouse[$code]['item_name'] ?? null) !== $capacity.'压力罐（'.$thickness.'）') {
                    throw new RuntimeException('压力罐的容量或厚度与仓库清单不符：'.$code);
                }
                $codes[$code] = true;
            }
        }
        $items = Item::with('unit')->whereIn('item_code', array_keys($codes))->orderBy('id')->lockForUpdate()->get()->keyBy('item_code');
        foreach ($codes as $code => $_) {
            $item = $items->get($code);
            $row = $warehouse[$code] ?? null;
            if (! $row || ! $item || $item->item_name !== $row['item_name'] || (string) $item->spec !== (string) ($row['spec'] ?? '')
                || (string) $item->brand !== (string) ($row['brand'] ?? '') || $item->unit?->unit_code !== $row['unit_code']
                || $item->item_type !== 'raw_material' || $item->status !== 'enabled' || $item->cuttingMode() !== 'none') {
                throw new RuntimeException('请先同步并核对仓库物料：'.$code);
            }
        }
        return $items->all();
    }

    private function supplement(string $key, array $row): Item
    {
        $marker = '[standard-boms-202612:material:'.str_replace('_', '-', $key).']';
        $category = $this->requireOne(
            ItemCategory::where('category_code', $row['category_code'])->where('category_type', 'item')
                ->where('management_scope', 'factory')->where('status', 'enabled')->lockForUpdate()->get(),
            "未找到已启用的补充原料分类「{$row['category_code']}」，请先运行 ErpWarehouseWorkbookMaterialSeeder 并核对分类状态。",
            "补充原料分类「{$row['category_code']}」存在多条启用记录，请先核对分类档案。",
        );
        $unit = $this->requireOne(
            Unit::where('unit_code', 'EA')->where('status', 'enabled')->lockForUpdate()->get(),
            '未找到已启用的单位「EA」，请先运行 ErpStandardUnitSeeder 并核对单位状态。',
            '单位编码「EA」存在多条启用记录，请先核对单位档案。',
        );
        $warehouse = $this->requireOne(
            Warehouse::where('warehouse_code', 'WH00001')->where('status', 'enabled')->lockForUpdate()->get(),
            '未找到已启用的原材料仓库「WH00001」，请先运行 ErpApprovedWarehouseSeeder 并核对仓库状态。',
            '原材料仓库「WH00001」存在多条启用记录，请先核对仓库档案。',
        );
        // 成品激活可能先占用 669 起的编号。按来源标记或唯一名称核实身份，仅缺档才正式取号。
        $matches = Item::where('item_name', $row['item_name'])->orWhere('remark', 'like', '%'.$marker.'%')->lockForUpdate()->get();
        if ($matches->isNotEmpty()) {
            if ($matches->count() > 1) {
                throw new RuntimeException("补充原料「{$row['item_name']}」匹配到多个物料档案，请先核对名称和来源标记。");
            }
            $item = $matches->first();
            if ($item->item_name !== $row['item_name'] || (string) $item->spec !== (string) $row['spec']
                || $item->category_id !== $category->id || $item->unit_id !== $unit->id
                || $item->status !== 'enabled' || $item->item_type !== 'raw_material' || ! $item->isPurchaseFulfilledItem()
                || $item->cuttingMode() !== 'none' || $item->serialTrackingMode() !== 'none') {
                throw new RuntimeException('补充原料已有不同配置，保留并停止：'.$row['item_name']);
            }
            $this->checkPolicy($item, false);
            return $item;
        }

        return $this->createItem([
            'item_name' => $row['item_name'], 'spec' => $row['spec'], 'remark' => $marker,
            'unit_id' => $unit->id, 'category_id' => $category->id, 'default_warehouse_id' => $warehouse->id,
        ], false);
    }

    private function createItem(array $fields, bool $assembled): Item
    {
        $policy = ErpFinishedGoodsSkuActivationSeeder::inventoryPolicy($assembled);
        $item = app(MasterDataApplicationService::class)->create('items', Item::class, $fields + [
            'item_code' => app(DocumentNumberService::class)->next('item'), 'item_type' => $assembled ? 'finished_product' : 'raw_material',
            'management_scope' => 'factory', 'status' => 'enabled', 'is_stock_item' => true,
            'is_purchase_item' => ! $assembled, 'is_production_item' => $assembled, 'manufacturing_strategy' => $assembled ? 'make' : 'purchase',
            'material_management_mode' => 'quantity', 'cutting_mode' => 'none', 'is_serial_managed' => $assembled,
            'serial_tracking_mode' => $policy['serial_tracking_mode'], 'production_execution_mode' => $policy['production_execution_mode'],
        ], null);
        app(MaterialPolicyApplicationService::class)->activate($item, $policy, null);
        return $item;
    }

    private function checkPolicy(Item $item, bool $assembled): void
    {
        $active = $this->requireOne(
            $item->materialPolicies()->where('status', 'active')->lockForUpdate()->get(),
            "物料「{$item->item_code}」缺少生效策略，请先核对并启用物料策略。",
            "物料「{$item->item_code}」存在多条生效策略，请先核对并保留唯一生效策略。",
        );
        $policy = ErpFinishedGoodsSkuActivationSeeder::inventoryPolicy($assembled);
        foreach (['is_stock_managed', 'inventory_management_mode', 'future_route', 'serial_tracking_mode', 'production_execution_mode'] as $field) {
            if ($active->$field !== $policy[$field]) throw new RuntimeException('物料生效策略与标品不符：'.$item->item_code.' '.$field);
        }
    }

    private function output(Product $product, array $sheet, array $target, object $actor): Item
    {
        $spec = $target['specification'];
        $family = $sheet['product_name'];
        $name = ErpHistoricalSalesSkuSeeder::skuName(['matched_item_code' => null, 'product_name' => $family, 'specification' => $spec]);
        $category = $this->requireOne(
            ItemCategory::where('category_type', 'item')->where('management_scope', 'factory')
                ->where('category_name', $family)->where('status', 'enabled')->lockForUpdate()->get(),
            "未找到已启用的成品物料分类「{$family}」，请先运行 ErpFinishedGoodsSkuActivationSeeder 并核对分类状态。",
            "存在多个已启用的同名成品物料分类「{$family}」，请先核对分类档案。",
        );
        $unit = $this->requireOne(
            Unit::where('unit_name', '台')->where('status', 'enabled')->lockForUpdate()->get(),
            '未找到已启用的单位「台」，请先运行 ErpFinishedGoodsSkuActivationSeeder 并核对单位状态。',
            '存在多个已启用的同名单位「台」，请先核对单位档案。',
        );
        $extra = ! empty($target['create_finished_goods']);
        $marker = '[standard-boms-202612:'.$target['tank_capacity'].']';
        $skus = Sku::where(fn ($q) => $q->where('product_id', $product->id)->where('spec_text', $spec)->where('is_custom_sku', false))
            ->when($extra, fn ($q) => $q->orWhere('remark', 'like', '%'.$marker.'%'))->lockForUpdate()->get();
        $items = Item::where(fn ($q) => $q->where('category_id', $category->id)->where('spec', $spec))
            ->orWhere('item_name', $name)->when($extra, fn ($q) => $q->orWhere('remark', 'like', '%'.$marker.'%'))->lockForUpdate()->get();
        if ($product->status !== 'enabled' || $product->product_name !== $family || $skus->count() > 1 || $items->count() > 1) {
            throw new RuntimeException('商品停用或成品规格不唯一：'.$name);
        }
        $sku = $skus->first();
        $item = $items->first();
        if (! $extra && (! $sku || ! $item)) throw new RuntimeException('请先执行成品激活 Seeder：'.$name);
        if (! $item) {
            if ($sku && $sku->itemRelations()->lockForUpdate()->first()) throw new RuntimeException('已有物料关系，请核对：'.$name);
            $warehouse = $this->requireOne(
                Warehouse::where('warehouse_code', 'WH00002')->where('status', 'enabled')->lockForUpdate()->get(),
                '未找到已启用的成品仓库「WH00002」，请先运行 ErpApprovedWarehouseSeeder 并核对仓库状态。',
                '成品仓库「WH00002」存在多条启用记录，请先核对仓库档案。',
            );
            // 同一表拆成两个容量，用表序号 9 和三位升数构成 9450/9550，避开历史销售表的三位行号。
            $source = $sheet['sheet_index'] * 1000 + (int) $target['tank_capacity'];
            $item = $this->createItem([
                'item_name' => $name, 'spec' => $spec, 'category_id' => $category->id, 'unit_id' => $unit->id,
                'remark' => $marker, 'default_warehouse_id' => $warehouse->id, 'image_url' => $sku?->image ?: $product->image,
                'serial_number_prefix' => ErpFinishedGoodsSkuActivationSeeder::assembledPrefix($family, $source),
            ], true);
        }
        if ($item->category_id !== $category->id || $item->spec !== $spec || $item->unit_id !== $unit->id
            || $item->item_type !== 'finished_product' || $item->status !== 'enabled' || ! $item->is_production_item
            || ! $item->is_stock_item || $item->manufacturing_strategy !== 'make' || $item->serialTrackingMode() !== 'required'
            || $item->production_execution_mode !== 'unit' || ! preg_match(SerialNumberService::PREFIX_PATTERN, (string) $item->serial_number_prefix)) {
            throw new RuntimeException('成品物料、单位或追溯配置不符：'.$name);
        }
        $this->checkPolicy($item, true);
        if (! $sku) {
            $sku = app(SkuAggregateApplicationService::class)->save(null, [
                'product_id' => $product->id, 'sku_name' => $name, 'spec_text' => $spec, 'remark' => $marker,
                'sales_unit_id' => $unit->id, 'sales_unit_snapshot' => $unit->unit_name, 'sale_price' => null,
                'order_line_type' => 'physical', 'is_sale_item' => true, 'status' => 'enabled',
                'is_need_production' => true, 'is_need_bom' => true, 'allow_customized' => true,
                'default_item_id' => $item->id, 'default_item_reason' => '首次设置', 'default_item_remark' => '销售规格对应一个库存单位',
            ], $actor);
        } elseif ($extra && $sku->status === 'enabled' && ! $sku->itemRelations()->lockForUpdate()->first()) {
            // 只补从未绑定过的关系，不能恢复人工解绑、替换现有默认或修改销售属性。
            app(SkuItemDefaultRelationService::class)->setPrimary($sku->id, $item->id, '首次设置', '销售规格对应一个库存单位', null, '系统');
        }
        $binding = $this->requireOne(
            $sku->itemRelations()->where('status', 'active')->where('is_primary', true)->lockForUpdate()->get(),
            "SKU「{$name}」缺少生效的默认物料绑定，请先核对成品激活结果和默认物料关系。",
            "SKU「{$name}」存在多条生效的默认物料绑定，请先核对并保留唯一的默认物料关系。",
        );
        if ($sku->product_id !== $product->id || $sku->spec_text !== $spec || $sku->line_type !== 'physical' || $sku->is_custom_sku
            || $sku->status !== 'enabled' || ! $sku->is_need_bom || ! $sku->is_need_production || $binding->item_id !== $item->id
            || $binding->unit_id !== $unit->id || bccomp((string) $binding->qty, '1', 8) !== 0) {
            throw new RuntimeException('请先核对成品激活及默认物料：'.$name);
        }
        return $item;
    }

    /** 每份 BOM 先分配位置，再把同表源行引用转换为正式 UUID。条件专用行不以零用量占位。 */
    private function payload(array $sheet, array $tanks, array $materials, array $options): array
    {
        $items = $positions = $conditional = $rules = [];
        $materials['tank'] = $materials[$tanks['1.5厚']];
        foreach ($sheet['rows'] as $row) {
            $number = $row['source_row'];
            $line = ['component_item_id' => $materials[$row['material']]->id, 'qty' => $row['qty']];
            if (! empty($row['conditional_only'])) {
                $conditional[$number] = $line;
                continue;
            }
            $positions[$number] = (string) Str::uuid();
            $items[] = $line + [
                'position_uid' => $positions[$number], 'line_no' => (count($items) + 1) * 10,
                'remark' => in_array($row['source_g'] ?? null, ['带电源适配器', '需要手动裁剪'], true) ? $row['source_g'] : null,
            ];
        }
        foreach ($sheet['rules'] as $index => $rule) {
            $actions = [];
            foreach ($rule['actions'] as $source) {
                $action = ['type' => $source['type']];
                if (isset($source['target_row'])) {
                    $action['target_position_uid'] = $positions[$source['target_row']]
                        ?? throw new RuntimeException('规则目标行不存在：'.$sheet['sheet_name'].' R'.$source['target_row']);
                }
                if (isset($source['component_row'])) {
                    $number = $source['component_row'];
                    $action += $conditional[$number] ?? throw new RuntimeException('条件用料行不存在或已使用：'.$sheet['sheet_name'].' R'.$number);
                    unset($conditional[$number]);
                } elseif (isset($source['tank_thickness'])) {
                    $action['component_item_id'] = $materials[$tanks[$source['tank_thickness']]]->id;
                } elseif ($source['type'] === 'set_qty') {
                    if ($source['qty'] <= 0) throw new RuntimeException('改量必须为正数，移除请使用 remove_item。');
                    $action['qty'] = $source['qty'];
                }
                $actions[] = $action;
            }
            $rules[] = ['rule_name' => $rule['rule_name'], 'priority' => ($index + 1) * 10,
                'conditions_json' => $rule['conditions_json'], 'actions_json' => $actions];
        }
        if ($conditional) throw new RuntimeException('有未使用的条件用料：'.$sheet['sheet_name']);
        return [
            'items' => $items,
            'option_definitions' => array_map(fn ($code) => $options[$code], $sheet['option_codes']),
            'condition_rules' => $rules,
        ];
    }
}
