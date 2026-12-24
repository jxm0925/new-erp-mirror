<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, ItemCategory, Unit, Warehouse};
use App\Services\Erp\{ItemCategoryApplicationService, ItemIntegratedFormApplicationService, MaterialPolicyApplicationService};
use Database\Seeders\Support\{RunsSafeSeed, SeedSafety};
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 焊接材料仓库的基础档案，不建立商品、SKU、库位绑定或期初库存。 */
class ErpWeldingMaterialSeeder extends Seeder
{
    use RunsSafeSeed;

    private const GROUPS = [
        'IC000113' => [
            'name' => '不锈钢板材', 'sort' => 390, 'unit' => 'SHEET', 'cutting' => 'sheet', 'strategy' => 'purchase',
            'items' => [
                'ITEM00000593' => ['201不锈钢砂板', '0.48*1219*3048mm', '201不锈钢'],
                'ITEM00000594' => ['201不锈钢砂板', '0.78*1219*3048mm', '201不锈钢'],
                'ITEM00000595' => ['201不锈钢砂板', '0.88*1500*3000mm', '201不锈钢'],
                'ITEM00000596' => ['201不锈钢砂板', '0.98*1219*3048mm', '201不锈钢'],
                'ITEM00000597' => ['201不锈钢砂板', '1.28*1000*2000mm', '201不锈钢'],
                'ITEM00000598' => ['304不锈钢砂板', '0.78*1219*3048mm', '304不锈钢'],
                'ITEM00000599' => ['304不锈钢砂板', '0.98*1219*3048mm', '304不锈钢'],
                'ITEM00000600' => ['304不锈钢砂板', '1.28*1000*2000mm', '304不锈钢'],
                'ITEM00000601' => ['304不锈钢砂板', '1.28*1219*3048mm', '304不锈钢'],
                'ITEM00000602' => ['304不锈钢砂板', '1.28*1500*3000mm', '304不锈钢'],
                'ITEM00000603' => ['304不锈钢砂板', '1.68*1000*2000mm', '304不锈钢'],
                'ITEM00000604' => ['304不锈钢砂板', '1.68*1500*3000mm', '304不锈钢'],
                'ITEM00000605' => ['304不锈钢砂板', '1.78*1000*2000mm', '304不锈钢'],
                'ITEM00000606' => ['304不锈钢砂板', '1.95*1000*2000mm', '304不锈钢'],
            ],
        ],
        'IC000114' => [
            'name' => '不锈钢管材', 'sort' => 400, 'unit' => 'ROOT', 'cutting' => 'length', 'strategy' => 'purchase',
            'items' => [
                'ITEM00000607' => ['201不锈钢方管', '19*19*0.7*6000mm'],
                'ITEM00000608' => ['201不锈钢方管', '19*19*1.1*6000mm'],
                'ITEM00000609' => ['201不锈钢方管', '25*25*0.7*6000mm'],
                'ITEM00000610' => ['201不锈钢方管', '30*30*0.7*6000mm'],
                'ITEM00000611' => ['201不锈钢方管', '30*30*1.1*6000mm'],
                'ITEM00000612' => ['201不锈钢矩形管', '30*60*0.7*6000mm'],
                'ITEM00000613' => ['201不锈钢矩形管', '30*60*1.1*6000mm'],
                'ITEM00000614' => ['201不锈钢方管', '38*38*1.1*6000mm'],
                'ITEM00000615' => ['201不锈钢矩形管', '40*60*1.1*6000mm'],
                'ITEM00000616' => ['201不锈钢矩形管', '45*95*1.1*6000mm'],
            ],
        ],
        'IC000115' => [
            'name' => '设备架子', 'sort' => 410, 'unit' => 'EA', 'cutting' => 'none', 'strategy' => 'make',
            'items' => [
                'ITEM00000617' => ['50L供滤宝架子', '50L供滤宝'],
                'ITEM00000618' => ['100L供滤宝架子', '100L供滤宝'],
                'ITEM00000619' => ['150L供滤宝架子', '150L供滤宝'],
                'ITEM00000620' => ['50L软水供滤宝架子', '50L软水供滤宝'],
                'ITEM00000621' => ['100L软水供滤宝架子', '100L软水供滤宝'],
                'ITEM00000622' => ['150L软水供滤宝架子', '150L软水供滤宝'],
                'ITEM00000623' => ['50L超滤供滤宝架子', '50L超滤供滤宝'],
                'ITEM00000624' => ['100L超滤供滤宝架子', '100L超滤供滤宝'],
                'ITEM00000625' => ['150L超滤供滤宝架子', '150L超滤供滤宝'],
                'ITEM00000626' => ['1.1T-5T老款两瓶架子', '1.1T-5T老款两瓶'],
                'ITEM00000627' => ['1.1T-5T老款三瓶架子', '1.1T-5T老款三瓶'],
                'ITEM00000628' => ['1.1T-5T两瓶架子', '1.1T-5T两瓶'],
                'ITEM00000629' => ['1.1T-5T三瓶架子', '1.1T-5T三瓶'],
                'ITEM00000630' => ['1.1T-5T两瓶带精密架子', '1.1T-5T两瓶带精密'],
                'ITEM00000631' => ['1.1T-5T三瓶带精密架子', '1.1T-5T三瓶带精密'],
                'ITEM00000632' => ['0.5T-0.8T单瓶软水宝架子', '0.5T-0.8T单瓶软水宝'],
                'ITEM00000633' => ['0.5T-0.8T两瓶软水宝架子', '0.5T-0.8T两瓶软水宝'],
                'ITEM00000634' => ['0.5T-0.8T三瓶软水宝架子', '0.5T-0.8T三瓶软水宝'],
                'ITEM00000635' => ['1T-1.5T单瓶软水宝架子', '1T-1.5T单瓶软水宝'],
                'ITEM00000636' => ['1T-1.5T两瓶软水宝架子', '1T-1.5T两瓶软水宝'],
                'ITEM00000637' => ['1T-1.5T三瓶软水宝架子', '1T-1.5T三瓶软水宝'],
                'ITEM00000638' => ['0.25T-0.5T反渗透架子', '0.25T-0.5T反渗透'],
                'ITEM00000639' => ['1T反渗透架子', '1T反渗透'],
                'ITEM00000640' => ['0.5T简版反渗透架子', '0.5T简版反渗透'],
                'ITEM00000641' => ['1T简版反渗透架子', '1T简版反渗透'],
                'ITEM00000642' => ['260L-300L一体机带直饮架子', '260L-300L一体机带直饮'],
                'ITEM00000643' => ['260L-300L软水一体机架子', '260L-300L软水一体机'],
                'ITEM00000644' => ['260L-300L砂碳一体机正反洗架子', '260L-300L砂碳一体机正反洗'],
                'ITEM00000645' => ['260L-300L砂碳一体机高配架子', '260L-300L砂碳一体机高配'],
                'ITEM00000646' => ['260L-300L砂碳一体机中配架子', '260L-300L砂碳一体机中配'],
                'ITEM00000647' => ['260L-300L砂碳一体机低配架子', '260L-300L砂碳一体机低配'],
                'ITEM00000648' => ['450L-550L一体机带直饮架子', '450L-550L一体机带直饮'],
                'ITEM00000649' => ['450L-550L软水一体机架子', '450L-550L软水一体机'],
                'ITEM00000650' => ['450L-550L砂碳一体机正反洗架子', '450L-550L砂碳一体机正反洗'],
                'ITEM00000651' => ['450L-550L砂碳一体机高配架子', '450L-550L砂碳一体机高配'],
                'ITEM00000652' => ['450L-550L砂碳一体机中配架子', '450L-550L砂碳一体机中配'],
                'ITEM00000653' => ['450L-550L砂碳一体机低配架子', '450L-550L砂碳一体机低配'],
                'ITEM00000654' => ['260L-300L双滤一体机正反洗架子', '260L-300L双滤一体机正反洗'],
                'ITEM00000655' => ['260L-300L双滤一体机高配架子', '260L-300L双滤一体机高配'],
                'ITEM00000656' => ['260L-300L双滤一体机中配架子', '260L-300L双滤一体机中配'],
                'ITEM00000657' => ['450L-550L双滤一体机正反洗架子', '450L-550L双滤一体机正反洗'],
                'ITEM00000658' => ['450L-550L双滤一体机高配架子', '450L-550L双滤一体机高配'],
                'ITEM00000659' => ['450L-550L双滤一体机中配架子', '450L-550L双滤一体机中配'],
            ],
        ],
    ];

    private const POLICY = [
        'template_code' => 'inventory_material', 'is_stock_managed' => true, 'inventory_management_mode' => 'standard',
        'requires_custodian' => false, 'is_returnable' => false, 'requires_capitalization' => false,
        'serial_tracking_mode' => 'none', 'serial_generation_stage' => 'before_finished_goods_posting',
        'serial_generation_routing_operation_id' => null, 'post_purchase_action' => 'inventory_receipt',
        'consumption_confirmation_mode' => 'none', 'future_route' => 'inventory', 'future_bearer_type' => 'company',
    ];

    private function seed(): void
    {
        $rows = array_merge(...array_column(self::GROUPS, 'items'));
        $this->reserveNumbers('item_category', 'IC', 6, array_keys(self::GROUPS));
        $this->reserveNumbers('item', 'ITEM', 8, array_keys($rows));

        $warehouse = Warehouse::where('warehouse_code', 'WH00003')->lockForUpdate()->first();
        if (!$warehouse) throw new RuntimeException('缺少焊接材料仓库 WH00003，请先运行 ErpApprovedWarehouseSeeder。');
        $this->checkFields($warehouse, [
            'warehouse_code' => 'WH00003', 'warehouse_name' => '焊接材料仓库',
            'management_scope' => 'factory', 'status' => 'enabled',
        ], '仓库 WH00003');
        $units = $this->units();
        $categories = [];
        foreach (self::GROUPS as $code => $group) {
            $categories[$code] = $this->category($code, $group['name'], $group['sort']);
        }

        $existing = $this->existingItems($rows);
        foreach (self::GROUPS as $categoryCode => $group) {
            $make = $group['strategy'] === 'make';
            $length = $group['cutting'] === 'length';
            // 架子沿用自制半成品的逐件生产方式。库存均按数量管理，不启用实物编码或序列号。
            $policy = self::POLICY + ['production_execution_mode' => $make ? 'unit' : 'quantity'];
            $common = [
                'category_id' => $categories[$categoryCode]->id, 'unit_id' => $units[$group['unit']],
                'default_warehouse_id' => $warehouse->id,
                'item_type' => $make ? 'semi_finished' : 'raw_material', 'management_scope' => 'factory', 'status' => 'enabled',
                'is_stock_item' => true, 'is_purchase_item' => !$make, 'is_production_item' => $make,
                'manufacturing_strategy' => $group['strategy'], 'material_management_mode' => 'quantity',
                'cutting_mode' => $group['cutting'], 'is_length_cut_material' => $length,
                // 与 Item 的 decimal:2 读回值严格一致，非管材保持 NULL。
                'standard_stock_length_mm' => $length ? '6000.00' : null,
            ];
            foreach ($group['items'] as $code => $row) {
                $attributes = $common + [
                    'item_code' => $code, 'item_name' => $row[0], 'spec' => $row[1], 'material_grade' => $row[2] ?? '201不锈钢',
                ];
                $this->ensureItem($existing[$code] ?? null, $attributes, $policy);
            }
        }
    }

    private function reserveNumbers(string $type, string $prefix, int $digits, array $codes): void
    {
        // 固定号不能绕过人工编号规则或占用页面已预留的号码。计数只升不降，失败随主档一起回滚。
        $rule = DB::table('erp_document_number_rules')->where('document_type', $type)->lockForUpdate()->first();
        if (!$rule || !$rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== ''
            || $rule->reset_cycle !== 'none' || (int) $rule->sequence_length !== $digits) {
            throw new RuntimeException('焊接材料固定编码与编号规则不兼容：'.$type);
        }
        $reserved = DB::table('erp_document_number_reservations')->where('document_type', $type)
            ->whereIn('document_no', $codes)->where('status', 'reserved')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->lockForUpdate()->value('document_no');
        if ($reserved) throw new RuntimeException('焊接材料固定编码已被预占：'.$reserved);

        SeedSafety::restoreCounterMinimum([
            'document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none',
            'number_date' => '1970-01-01', 'minimum_sequence' => (int) substr(max($codes), strlen($prefix)),
        ]);
    }

    private function units(): array
    {
        $definitions = ['SHEET' => ['张', 2], 'ROOT' => ['根', 0], 'EA' => ['个', 0]];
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

    private function category(string $code, string $name, int $sort): ItemCategory
    {
        $identity = [
            'category_name' => $name, 'parent_id' => null, 'category_type' => 'item', 'management_scope' => 'factory',
        ];
        $attributes = $identity + ['category_code' => $code, 'status' => 'enabled', 'sort_order' => $sort];
        $matches = ItemCategory::where('category_code', $code)->orWhere(fn ($q) => $q->where($identity))
            ->lockForUpdate()->get();
        if ($matches->count() > 1) throw new RuntimeException('分类名称与编码指向不同档案：'.$code.' '.$name);
        $category = $matches->first() ?? app(ItemCategoryApplicationService::class)->create($attributes);
        $this->checkFields($category, $attributes, '分类 '.$code);
        if ($category->children()->where('category_type', 'item')->lockForUpdate()->exists()) {
            throw new RuntimeException('焊接材料必须使用末级物料分类：'.$code.' '.$name);
        }
        return $category;
    }

    /** @return array<string, Item> */
    private function existingItems(array $rows): array
    {
        // 名称和规格没有联合唯一索引，按数据库排序规则一次查齐，防止同名同规格的异码档案被重复创建。
        $query = Item::whereIn('item_code', array_keys($rows));
        foreach ($rows as [$name, $spec]) {
            $query->orWhere(fn ($q) => $q->where('item_name', $name)->where('spec', $spec));
        }
        $items = $query->orderBy('id')->lockForUpdate()->get()->keyBy('item_code');
        foreach ($items as $item) {
            if (!isset($rows[$item->item_code])) {
                throw new RuntimeException('同名同规格物料已有其他编码：'.$item->item_code.' '.$item->item_name.' '.$item->spec);
            }
        }
        return $items->all();
    }

    private function ensureItem(?Item $item, array $attributes, array $policy): void
    {
        if (!$item) {
            $item = app(ItemIntegratedFormApplicationService::class)->save(
                null, $attributes + ['cost_method' => 'weighted_average'], $policy, true, null
            );
        }

        $operational = Arr::only($policy, [
            'serial_tracking_mode', 'production_execution_mode', 'serial_generation_stage', 'serial_generation_routing_operation_id',
        ]);
        $this->checkFields($item, $attributes + $operational + ['is_serial_managed' => false], '物料 '.$item->item_code);

        // activate 会发布现有草稿。仅在完全没有策略时补建，重跑不改人工草稿、历史或生效版本。
        $policies = $item->materialPolicies()->lockForUpdate()->get();
        if ($policies->isEmpty()) {
            app(MaterialPolicyApplicationService::class)->activate($item, $policy, null);
            return;
        }
        $active = $policies->where('status', 'active');
        if ($active->count() !== 1) throw new RuntimeException('物料缺少唯一生效策略：'.$item->item_code);
        $this->checkFields($active->first(), $policy + ['expired_at' => null], '物料策略 '.$item->item_code);
    }

    private function checkFields(object $record, array $expected, string $label): void
    {
        foreach ($expected as $field => $value) {
            if ($record->{$field} !== $value) {
                throw new RuntimeException($label.' 的 '.$field.' 与焊接材料定义不符，已停止补缺。');
            }
        }
    }
}
