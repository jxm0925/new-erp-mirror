<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'erp_production_stages';

    public function up(): void
    {
        // 仅初始化新列。重入时不能用历史编码重置用户后来维护的归属或展示开关。
        if (!Schema::hasColumn(self::TABLE, 'execution_context')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('execution_context', 20)->default('production');
            });
            $shipmentOnly = DB::table('erp_production_routing_operations')
                ->select('production_stage_id')->whereNotNull('production_stage_id')
                ->groupBy('production_stage_id')
                ->havingRaw("COUNT(*) = SUM(CASE WHEN execution_context = 'shipment' THEN 1 ELSE 0 END)");
            DB::table(self::TABLE)->where('code', 'SHIPPING')->orWhereIn('id', $shipmentOnly)
                ->update(['execution_context' => 'shipment']);
        }
        if (!Schema::hasColumn(self::TABLE, 'show_on_assembly_display')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->boolean('show_on_assembly_display')->default(false);
            });
            DB::table(self::TABLE)->where('code', 'ASSEMBLY')->where('execution_context', 'production')
                ->update(['show_on_assembly_display' => true]);
        }
    }

    public function down(): void
    {
        foreach (['show_on_assembly_display', 'execution_context'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
