<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CATEGORIES = 'erp_item_categories';
    private const OPERATIONS = 'erp_shipment_packing_operations';

    public function up(): void
    {
        // 历史主档只在首次加列时识别，重入不能重新开启用户已经取消的默认分类。
        if (! Schema::hasColumn(self::CATEGORIES, 'is_default_packing_material_category')) {
            Schema::table(self::CATEGORIES, function (Blueprint $table) {
                $table->boolean('is_default_packing_material_category')->default(false);
            });
            $category = DB::table(self::CATEGORIES)->where('category_code', 'IC000083');
            if (! $category->exists()) {
                $category = DB::table(self::CATEGORIES)->where('management_scope', 'factory')
                    ->where('category_type', 'item')->where('category_name', '包装耗材');
            }
            $category->update(['is_default_packing_material_category' => true]);
        }

        $type = collect(Schema::getColumns(self::OPERATIONS))->firstWhere('name', 'shipment_operation_type_snapshot');
        if (! $type['nullable'] || $type['default'] !== null || $type['type'] !== 'varchar(20)') {
            Schema::table(self::OPERATIONS, function (Blueprint $table) {
                $table->string('shipment_operation_type_snapshot', 20)->nullable()->change();
            });
        }
        if (! Schema::hasColumn(self::OPERATIONS, 'capabilities_snapshot')) {
            Schema::table(self::OPERATIONS, function (Blueprint $table) {
                $table->json('capabilities_snapshot')->nullable()->after('shipment_operation_type_snapshot');
            });
        }

        // 只补空快照，既不依赖可变路线，也不覆盖组合能力。JSON 中写入布尔值而非数字或字符串。
        DB::table(self::OPERATIONS)->whereNull('capabilities_snapshot')->update([
            'capabilities_snapshot' => DB::raw(<<<'SQL'
                JSON_OBJECT(
                    'supports_inspect_complete', CAST(IF(BINARY shipment_operation_type_snapshot = 'water_test'
                        OR BINARY quality_mode_snapshot = 'required', 'true', 'false') AS JSON),
                    'requires_packaging', CAST(IF(BINARY shipment_operation_type_snapshot = 'packing', 'true', 'false') AS JSON),
                    'is_dispatch_step', CAST(IF(BINARY shipment_operation_type_snapshot = 'loading', 'true', 'false') AS JSON)
                )
                SQL),
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('移除能力快照会丢失组合工序和历史配置，禁止自动回退。');
    }
};
