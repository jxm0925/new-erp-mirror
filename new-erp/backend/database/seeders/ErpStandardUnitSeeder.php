<?php

namespace Database\Seeders;

use App\Models\Erp\Unit;
use Illuminate\Database\Seeder;
use Database\Seeders\Support\RunsSafeSeed;
use Database\Seeders\Support\SeedSafety;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ErpStandardUnitSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        if (!Schema::hasTable('erp_units')) {
            return;
        }

        $units = [
            'PCS' => ['件', '件', 'quantity', false, 0, true, 10],
            'KG' => ['千克', 'kg', 'weight', true, 3, true, 20],
            'M' => ['米', 'm', 'length', true, 3, true, 30],
            'BAG' => ['包', '包', 'quantity', false, 0, false, 40],
            'ROLL' => ['卷', '卷', 'quantity', false, 0, false, 50],
            'JIN' => ['斤', '斤', 'weight', true, 3, false, 60],
            'EA' => ['个', '个', 'quantity', false, 0, false, 70],
            'ROOT' => ['根', '根', 'quantity', false, 0, false, 80],
            // 打包选择余板回库时，按裁切面积折算耗用张数。
            'SHEET' => ['张', '张', 'quantity', true, 2, false, 90],
            'M2' => ['平方米', 'm²', 'area', true, 6, true, 100],
            'SQM' => ['平米', '㎡', 'area', true, 6, false, 110],
        ];

        foreach ($units as $code => [$name, $symbol, $type, $allowDecimal, $decimalPlaces, $isBase, $sort]) {
            [$role, $factor] = Unit::STANDARD_CUTTING_UNITS[$code] ?? ['none', null];
            $this->upsert('erp_units', ['unit_code' => $code], [
                'cutting_measure_role' => $role,
                'cutting_metric_factor' => $factor,
                'unit_name' => $name,
                'symbol' => $symbol,
                'unit_type' => $type,
                'allow_decimal' => $allowDecimal,
                'decimal_places' => $decimalPlaces,
                'is_base' => $isBase,
                'is_legacy' => false,
                'standard_unit_id' => null,
                'sort_order' => $sort,
                'status' => 'enabled',
            ]);
        }
    }

    private function upsert(string $table, array $key, array $values): void
    {
        SeedSafety::insertMissing($table, $key, $values);
    }
}

