<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, ItemCategory, Unit, Warehouse};
use App\Services\Erp\{ItemCategoryApplicationService, MasterDataApplicationService, MaterialPolicyApplicationService};
use Database\Seeders\Support\{RunsSafeSeed, SeedSafety};
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 包装木料独立于仓库清点表，只补主档及策略，不建立库存或库位关联。 */
class ErpPackagingWoodMaterialSeeder extends Seeder
{
    use RunsSafeSeed;

    private const CATEGORY = [
        'category_code' => 'IC000083', 'category_name' => '包装耗材', 'parent_id' => null,
        'category_type' => 'item', 'management_scope' => 'factory', 'status' => 'enabled', 'sort_order' => 360,
    ];

    private const MATERIALS = [
        'ITEM00000590' => ['木方', '80*80*90mm', 'EA'],
        'ITEM00000591' => ['木板', '1220*2440mm', 'SHEET'],
        'ITEM00000592' => ['木条', '16*22*2440mm', 'ROOT'],
    ];

    private const POLICY = [
        'template_code' => 'inventory_material', 'is_stock_managed' => true, 'inventory_management_mode' => 'standard',
        'requires_custodian' => false, 'is_returnable' => false, 'requires_capitalization' => false,
        'serial_tracking_mode' => 'none', 'production_execution_mode' => 'quantity',
        'serial_generation_stage' => 'before_finished_goods_posting', 'serial_generation_routing_operation_id' => null,
        'post_purchase_action' => 'inventory_receipt', 'consumption_confirmation_mode' => 'none',
        'future_route' => 'inventory', 'future_bearer_type' => 'company',
    ];

    private function seed(): void
    {
        $this->reserveNumbers('item_category', 'IC', 6, [self::CATEGORY['category_code']]);
        $this->reserveNumbers('item', 'ITEM', 8, array_keys(self::MATERIALS));

        $warehouseId = Warehouse::where('warehouse_code', 'WH00001')->lockForUpdate()->value('id');
        $units = $this->units();
        $category = $this->category();
        foreach (self::MATERIALS as $code => [$name, $spec, $unitCode]) {
            $item = $this->item($code, $name, $spec, $units[$unitCode], $category->id, $warehouseId);
            $this->ensurePolicy($item);
        }
    }

    private function reserveNumbers(string $type, string $prefix, int $digits, array $codes): void
    {
        // restoreCounterMinimum 遇到自定义规则会跳过。固定编码必须先确认规则匹配，避免下次自动发号撞号。
        $rule = DB::table('erp_document_number_rules')->where('document_type', $type)->lockForUpdate()->first();
        if (!$rule || !$rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== ''
            || $rule->reset_cycle !== 'none' || (int) $rule->sequence_length !== $digits) {
            throw new RuntimeException('包装木料固定编码与编号规则不兼容：'.$type);
        }
        $reserved = DB::table('erp_document_number_reservations')->where('document_type', $type)
            ->whereIn('document_no', $codes)->where('status', 'reserved')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->lockForUpdate()->value('document_no');
        if ($reserved) throw new RuntimeException('包装木料固定编码已被预占：'.$reserved);

        SeedSafety::restoreCounterMinimum([
            'document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none',
            'number_date' => '1970-01-01', 'minimum_sequence' => (int) substr(max($codes), strlen($prefix)),
        ]);
    }

    private function units(): array
    {
        $definitions = ['EA' => ['个', 0], 'SHEET' => ['张', 2], 'ROOT' => ['根', 0]];
        $units = Unit::whereIn('unit_code', array_keys($definitions))->lockForUpdate()->get()->keyBy('unit_code');
        foreach ($definitions as $code => [$name, $places]) {
            if (!$units->has($code)) throw new RuntimeException('缺少单位 '.$code.'，请先运行 ErpStandardUnitSeeder。');
            $this->checkFields($units[$code], [
                'unit_name' => $name, 'unit_type' => 'quantity', 'status' => 'enabled', 'is_legacy' => false,
                'allow_decimal' => $places > 0, 'decimal_places' => $places,
            ], '计量单位 '.$code);
        }
        return $units->pluck('id', 'unit_code')->all();
    }

    private function category(): ItemCategory
    {
        $identity = Arr::only(self::CATEGORY, ['category_name', 'parent_id', 'category_type', 'management_scope']);
        $matches = ItemCategory::where('category_code', self::CATEGORY['category_code'])
            ->orWhere(fn ($q) => $q->where($identity))->lockForUpdate()->get();
        if ($matches->count() > 1) throw new RuntimeException('包装耗材的分类名称与编码指向不同档案。');
        // 空库迁移时还没有分类，首次建档补默认标记。已有分类沿用人工选择。
        $category = $matches->first() ?? app(ItemCategoryApplicationService::class)->create(
            self::CATEGORY + ['is_default_packing_material_category' => true]
        );
        $this->checkFields($category, self::CATEGORY, '包装耗材分类');
        if ($category->children()->where('category_type', 'item')->lockForUpdate()->exists()) {
            throw new RuntimeException('包装耗材不是末级物料分类。');
        }
        return $category;
    }

    private function item(string $code, string $name, string $spec, int $unitId, int $categoryId, ?int $warehouseId): Item
    {
        $identity = ['item_name' => $name, 'spec' => $spec];
        $matches = Item::where('item_code', $code)->orWhere(fn ($q) => $q->where($identity))->lockForUpdate()->get();
        if ($matches->count() > 1) throw new RuntimeException('物料编码或名称规格匹配到多个档案：'.$code.' '.$name);

        $attributes = $identity + [
            'category_id' => $categoryId, 'unit_id' => $unitId, 'item_type' => 'raw_material',
            'management_scope' => 'factory', 'status' => 'enabled', 'is_stock_item' => true,
            'is_purchase_item' => true, 'is_production_item' => false, 'manufacturing_strategy' => 'purchase',
            'material_management_mode' => 'quantity', 'cutting_mode' => 'none',
        ];
        if ($item = $matches->first()) {
            // 同名同规格的兼容档案保留原编码与人工仓库配置。固定号被其他物料占用时，名称或规格校验会失败。
            $this->checkFields($item, $attributes, '物料 '.$item->item_code.'（'.$name.' '.$spec.'）');
            return $item;
        }
        return app(MasterDataApplicationService::class)->create('items', Item::class, $attributes + [
            'item_code' => $code, 'default_warehouse_id' => $warehouseId,
            'production_execution_mode' => self::POLICY['production_execution_mode'],
        ], null);
    }

    private function ensurePolicy(Item $item): void
    {
        $policies = $item->materialPolicies()->whereIn('status', ['active', 'draft'])->lockForUpdate()->get();
        $active = $policies->where('status', 'active');
        if ($active->count() > 1) throw new RuntimeException('物料存在多个生效策略：'.$item->item_code);
        if ($active->isNotEmpty()) {
            $this->checkFields($active->first(), self::POLICY, '物料策略 '.$item->item_code);
            return;
        }

        // activate 会原位发布草稿并同步物料的追溯、生产属性。不能用补缺操作覆盖人工草稿或变更追溯配置。
        if ($policies->isNotEmpty()) throw new RuntimeException('物料已有未发布策略草稿，请先核对：'.$item->item_code);
        $operational = Arr::only(self::POLICY, [
            'serial_tracking_mode', 'production_execution_mode', 'serial_generation_stage', 'serial_generation_routing_operation_id',
        ]);
        $this->checkFields($item, $operational + ['is_serial_managed' => false], '物料 '.$item->item_code);
        app(MaterialPolicyApplicationService::class)->activate($item, self::POLICY, null);
    }

    private function checkFields(object $record, array $expected, string $label): void
    {
        foreach ($expected as $field => $value) {
            if ($record->{$field} !== $value) {
                throw new RuntimeException($label.' 的 '.$field.' 与包装木料定义不兼容，已停止补缺。');
            }
        }
    }
}
