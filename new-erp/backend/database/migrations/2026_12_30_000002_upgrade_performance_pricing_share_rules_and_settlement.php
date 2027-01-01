<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL 逐条提交。中断重入只补缺列，绝不回写已有工序、计酬快照或人工配置。
        foreach (['erp_production_performance_template_lines', 'erp_bom_operation_standards',
            'erp_bom_position_performance', 'erp_mfg_work_order_operations', 'erp_shipment_packing_operations'] as $name) {
            $columns = collect(Schema::getColumns($name))->keyBy('name');
            $suffix = $name === 'erp_shipment_packing_operations' ? '_snapshot' : '';
            Schema::table($name, function (Blueprint $table) use ($columns, $suffix, $name) {
                if ($name === 'erp_production_performance_template_lines' && ! $columns['performance_rate']['nullable']) {
                    $table->decimal('performance_rate', 10, 6)->nullable()->change();
                }
                if (! isset($columns['pricing_mode'.$suffix])) {
                    $mode = $table->string('pricing_mode'.$suffix, 24);
                    // BOM 继承和明确不计均不设自定义价格。
                    str_starts_with($name, 'erp_bom_') ? $mode->nullable() : $mode->default('sales_ratio');
                }
                if (! isset($columns['fixed_unit_price'.$suffix])) {
                    $table->decimal('fixed_unit_price'.$suffix, 18, 4)->nullable();
                }
            });
        }
        $name = 'erp_production_share_rules';
        $columns = collect(Schema::getColumns($name))->keyBy('name');
        Schema::table($name, function (Blueprint $table) use ($columns) {
            if (! $columns['owner_share_ratio']['nullable']) $table->decimal('owner_share_ratio', 9, 8)->nullable()->change();
            if (! isset($columns['share_mode'])) $table->string('share_mode', 32)->default('owner_ratio_remainder_equal');
            if (! isset($columns['settlement_trigger'])) $table->string('settlement_trigger', 32)->default('entire_order_shipped');
            if (! isset($columns['accessory_commission_enabled'])) $table->boolean('accessory_commission_enabled')->default(false);
            if (! isset($columns['picking_commission_mode'])) $table->string('picking_commission_mode', 24)->default('none');
            if (! isset($columns['picking_commission_rate'])) $table->decimal('picking_commission_rate', 10, 6)->nullable();
            if (! isset($columns['picking_fixed_unit_price'])) $table->decimal('picking_fixed_unit_price', 18, 4)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('自动回退会丢失计件价格和结算策略，并使无比例的历史计件行失效。');
    }
};
