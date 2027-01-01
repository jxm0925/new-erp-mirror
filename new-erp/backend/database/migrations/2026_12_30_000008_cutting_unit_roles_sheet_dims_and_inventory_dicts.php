<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL 的 DDL 会独立提交，中断后逐列补缺。回填只在结构就绪后执行。
        $units = Schema::getColumnListing('erp_units');
        Schema::table('erp_units', function (Blueprint $table) use ($units) {
            if (!in_array('cutting_measure_role', $units, true)) {
                $table->string('cutting_measure_role', 24)->default('none')->after('unit_type');
            }
            if (!in_array('cutting_metric_factor', $units, true)) {
                $table->decimal('cutting_metric_factor', 18, 8)->nullable()->after('cutting_measure_role');
            }
        });
        $items = Schema::getColumnListing('erp_items');
        Schema::table('erp_items', function (Blueprint $table) use ($items) {
            $after = 'standard_stock_length_mm';
            foreach ([
                'standard_sheet_length_mm' => [12, 2], 'standard_sheet_width_mm' => [12, 2],
                'standard_thickness_mm' => [10, 3], 'unit_weight_kg' => [12, 4],
            ] as $column => [$digits, $places]) {
                if (!in_array($column, $items, true)) $table->decimal($column, $digits, $places)->nullable()->after($after);
                $after = $column;
            }
        });

        if (DB::connection()->pretending()) return;
        DB::transaction(function () {
            foreach ([
                'M' => ['length_measure', 1], 'M2' => ['area_measure', 1], 'SQM' => ['area_measure', 1],
                'ROOT' => ['length_piece', null], 'SHEET' => ['area_piece', null],
            ] as $code => [$role, $factor]) {
                DB::table('erp_units')->where('unit_code', $code)->where('cutting_measure_role', 'none')
                    ->update(['cutting_measure_role' => $role, 'cutting_metric_factor' => $factor]);
            }
            $this->fillSheets();
            foreach ($this->dictionaries() as $key => [$description, $rows]) {
                $id = ['setting_group' => 'inventory', 'setting_key' => $key];
                if (DB::table('erp_system_settings')->where($id)->lockForUpdate()->first()) continue;
                DB::table('erp_system_settings')->insert($id + [
                    'description' => $description, 'setting_value' => json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    private function fillSheets(): void
    {
        // 迁移冻结原始规格格式，不能把方管的截面或板材厚度当作板面边长。
        $sheet = DB::table('erp_units')->where('unit_code', 'SHEET')->value('id');
        DB::table('erp_items')->where(function ($q) use ($sheet) {
            $q->where('cutting_mode', 'sheet');
            if ($sheet) $q->orWhere('unit_id', $sheet);
        })->select(['id', 'spec', 'standard_sheet_length_mm', 'standard_sheet_width_mm', 'standard_thickness_mm'])
            ->lockForUpdate()->chunkById(200, function ($items) {
                foreach ($items as $row) {
                    if (!preg_match('/^\s*(?:(\d{1,7}(?:\.\d{1,3})?)\s*[*×x]\s*)?(\d{1,10}(?:\.\d{1,2})?)\s*[*×x]\s*(\d{1,10}(?:\.\d{1,2})?)\s*(?:mm|毫米)?\s*$/iuD', (string) $row->spec, $m)) continue;
                    if ($m[2] <= 0 || $m[3] <= 0 || ($m[1] !== '' && $m[1] <= 0)) continue;
                    $values = [];
                    if ($row->standard_sheet_length_mm === null) $values['standard_sheet_length_mm'] = max($m[2], $m[3]);
                    if ($row->standard_sheet_width_mm === null) $values['standard_sheet_width_mm'] = min($m[2], $m[3]);
                    if ($row->standard_thickness_mm === null && $m[1] !== '') $values['standard_thickness_mm'] = $m[1];
                    if ($values) DB::table('erp_items')->where('id', $row->id)->update($values);
                }
            });
    }

    private function dictionaries(): array
    {
        $rows = static function (array $labels, array $locked = []): array {
            $rows = [];
            foreach ($labels as $code => $label) {
                $rows[] = ['code' => $code, 'label' => $label, 'is_system' => in_array($code, $locked, true),
                    'enabled' => true, 'sort_order' => (count($rows) + 1) * 10];
            }
            return $rows;
        };
        $locations = ['general' => '普通库位', 'finished' => '成品库位', 'shipping_staging' => '待发区', 'repair' => '返修区'];
        $types = ['general' => '综合仓', 'raw_material' => '原材料仓', 'finished_goods' => '成品仓',
            'semi_finished' => '半成品仓', 'wip' => '线边仓', 'packaging' => '包材仓', 'defective' => '不良品仓'];
        return [
            'adjustment_reasons' => ['库存调整原因', $rows([
                'stocktaking_difference' => '盘点差异', 'quality_recheck' => '质检复核修正',
                'warehouse_correction' => '仓储录入修正', 'system_correction' => '系统数据修正', 'other' => '其他',
            ], ['stocktaking_difference'])],
            // 采购不合格记录保留中文责任方，在库质检保留英文码。二者在字典中一一对应。
            'quality_responsible_parties' => ['质检责任方', $rows([
                'supplier' => '供应商', 'purchase' => '采购', 'warehouse' => '仓库', 'logistics' => '物流',
                'internal' => '内部使用', 'undetermined' => '待判定',
            ])],
            'quality_issue_categories' => ['质检问题分类', $rows([
                'function_failure' => '功能故障', 'appearance_damage' => '外观损伤',
                'performance_abnormal' => '性能异常', 'missing_parts' => '缺少配件', 'other' => '其他',
            ])],
            'location_purposes' => ['库位用途', array_map(static function ($row) {
                $blocking = in_array($row['code'], ['shipping_staging', 'repair'], true);
                return $row + ['allow_transfer_target' => !$blocking, 'is_blocking' => $blocking];
            }, $rows($locations, array_keys($locations)))],
            'warehouse_types' => ['仓库类型', $rows($types, array_keys($types))],
        ];
    }

    public function down(): void
    {
        throw new RuntimeException('下料单位、物料尺寸与库存字典已用于业务追溯，禁止自动移除。');
    }
};
