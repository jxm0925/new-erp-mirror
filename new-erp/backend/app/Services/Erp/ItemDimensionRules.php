<?php

namespace App\Services\Erp;

use App\Models\Erp\{Item, Unit};
use Illuminate\Support\Facades\Validator;

final class ItemDimensionRules
{
    private const LENGTH = 'standard_sheet_length_mm';
    private const WIDTH = 'standard_sheet_width_mm';

    public static function labels(string $prefix = ''): array
    {
        return [
            $prefix.'standard_sheet_length_mm' => '标准板长 (mm)',
            $prefix.'standard_sheet_width_mm' => '标准板宽 (mm)',
            $prefix.'standard_thickness_mm' => '标准厚度 (mm)',
            $prefix.'unit_weight_kg' => '参考单重 (kg)',
        ];
    }

    // 请求先限定可传的字段。尺寸须等范围和基本单位确定后再校验，避免已隐藏的旧值阻止切换。
    public static function inputFields(string $prefix = ''): array
    {
        return array_fill_keys(array_keys(self::labels($prefix)), 'sometimes');
    }

    public static function rules(string $prefix = ''): array
    {
        // required_with 检查有值时的另一边；present_with 另拦截局部更新只清空一边的情况。
        $side = fn (string $other) => "bail|present_with:{$prefix}{$other}|required_with:{$prefix}{$other}|nullable|numeric|decimal:0,2|min:0.01|max:9999999999.99";
        return [
            $prefix.self::LENGTH => $side(self::WIDTH),
            $prefix.self::WIDTH => $side(self::LENGTH),
            $prefix.'standard_thickness_mm' => 'nullable|numeric|decimal:0,3|min:0.001|max:9999999.999',
            $prefix.'unit_weight_kg' => 'nullable|numeric|decimal:0,4|min:0.0001|max:99999999.9999',
        ];
    }

    public static function prepare(array $data, ?Item $existing = null, ?Unit $unit = null): array
    {
        if ($data['management_scope'] === 'office') {
            return array_replace($data, array_fill_keys(array_keys(self::labels()), null));
        }

        $mode = $data['cutting_mode'] ?? $existing?->cuttingMode() ?? 'none';
        if ($mode !== 'sheet') {
            // 导入预检直接传入解析到的单位。实际保存时共享锁读，避免首条引用与单位角色修改并发。
            $unitId = $data['unit_id'] ?? $existing?->unit_id;
            if (!$unit && $unitId) $unit = Unit::whereKey($unitId)->sharedLock()->first();
            $unit = app(UnitConversionDomainService::class)->canonicalUnit($unit);
            if (!$unit?->isAreaPiece() && !$unit?->isAreaMeasure()) {
                $data[self::LENGTH] = $data[self::WIDTH] = null;
            }
        }
        if ($existing && !array_key_exists(self::LENGTH, $data) && !array_key_exists(self::WIDTH, $data)) {
            $data[self::LENGTH] = $existing->standard_sheet_length_mm;
            $data[self::WIDTH] = $existing->standard_sheet_width_mm;
        }
        $message = '标准板长和标准板宽须同时填写或同时留空。';
        Validator::make($data, self::rules(), [
            'present_with' => $message, 'required_with' => $message,
        ], self::labels())->validate();
        return $data;
    }
}
