<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\Unit;
use Illuminate\Validation\ValidationException;

/** BOM 几何耗用只表达理论份额；实际整根/整板由实体库存领料，不在这里取整。 */
final class CuttingQuantityCalculator
{
    public function calculate(Item $item, Unit $unit, array $line, ?array $stock = null, string $path = 'items'): array
    {
        $mode = $item->cuttingMode();
        if (! in_array($mode, ['length', 'sheet'], true)) $this->fail($path, '当前物料不是长度或板材下料物料。');
        $basis = $line['cutting_quantity_basis'] ?? $line['cutting_quantity_snapshot']['quantity_basis'] ?? 'dimensions_pieces';
        if (! in_array($basis, ['dimensions_pieces', 'total_length'], true) || ($basis === 'total_length' && $mode !== 'length')) {
            $this->fail($path, '总长度用量只适用于管材。');
        }
        if ($basis === 'dimensions_pieces' && isset($line['total_length_mm'])) $this->fail($path, '按单件尺寸和件数登记时不能同时填写总长度。');
        $totalInput = $line['total_length_mm'] ?? $line['cutting_quantity_snapshot']['total_length_mm'] ?? null;
        $totalLength = $basis === 'total_length' && $totalInput !== null ? $this->dimension($totalInput, "$path.total_length_mm") : null;
        if ($basis === 'total_length' && (isset($line['cut_length_mm']) || isset($line['piece_qty']) || isset($line['cut_width_mm'])
            || isset($line['cut_thickness_mm']) || ! empty($line['allow_cut_rotation']))) {
            $this->fail($path, '按总长度登记时不能同时填写单段尺寸或件数。');
        }
        $length = isset($line['cut_length_mm']) ? $this->dimension($line['cut_length_mm'], "$path.cut_length_mm") : null;
        $pieces = isset($line['piece_qty']) ? $this->pieces($line['piece_qty'], "$path.piece_qty") : null;
        $width = isset($line['cut_width_mm']) ? $this->dimension($line['cut_width_mm'], "$path.cut_width_mm") : null;
        $thickness = isset($line['cut_thickness_mm']) ? $this->dimension($line['cut_thickness_mm'], "$path.cut_thickness_mm") : null;
        if ($mode === 'length' && (isset($line['cut_width_mm']) || isset($line['cut_thickness_mm']) || ! empty($line['allow_cut_rotation']))) {
            $this->fail($path, '只有板材下料可以填写宽度、厚度和旋转要求。');
        }
        $spec = $unit->cuttingSpec();
        $unitKind = self::geometryKind($spec['cutting_measure_role']);
        $factor = in_array($unitKind, ['m', 'm2'], true) ? self::metricFactor($spec) : null;
        if ($unitKind && ($mode === 'length') !== in_array($unitKind, ['m', 'root'], true)) {
            $this->fail("$path.unit_id", '下料方式与库存单位的物理角色不一致，请核对物料。');
        }
        $warnings = [];

        $stockDimensions = (array) ($stock['dimensions'] ?? []);
        $stockSource = $stock['source'] ?? null;
        if ($mode === 'length' && ! isset($stockDimensions['length_mm']) && (float) $item->standard_stock_length_mm > 0) {
            $stockDimensions['length_mm'] = $item->standard_stock_length_mm;
            $stockSource = ['type' => 'item_standard_length', 'item_id' => (int) $item->id];
        }
        if ($mode === 'sheet') {
            $standard = $item->cuttingSpec($unit);
            // 明确指定的原板优先。只在长宽均未指定时整组带入，避免拼出并不存在的板幅。
            if (! isset($stockDimensions['length_mm']) && ! isset($stockDimensions['width_mm'])
                && isset($standard['standard_sheet_length_mm'], $standard['standard_sheet_width_mm'])) {
                $stockDimensions['length_mm'] = $standard['standard_sheet_length_mm'];
                $stockDimensions['width_mm'] = $standard['standard_sheet_width_mm'];
                $stockSource ??= ['type' => 'item_standard_sheet', 'item_id' => (int) $item->id];
            }
            if (! isset($stockDimensions['thickness_mm']) && isset($standard['standard_thickness_mm'])) {
                $stockDimensions['thickness_mm'] = $standard['standard_thickness_mm'];
            }
        }
        $stockLength = isset($stockDimensions['length_mm']) ? $this->dimension($stockDimensions['length_mm'], "$path.stock_dimensions.length_mm") : null;
        $stockWidth = $mode === 'sheet' && isset($stockDimensions['width_mm']) ? $this->dimension($stockDimensions['width_mm'], "$path.stock_dimensions.width_mm") : null;
        if ($mode === 'length' && $length !== null && $stockLength !== null && bccomp($length, $stockLength, 2) > 0) {
            $warnings[] = '单段下料长度超过所选标准原料长度。';
        }
        if ($mode === 'sheet' && $length !== null && $width !== null && $stockLength !== null && $stockWidth !== null) {
            $fits = bccomp($length, $stockLength, 2) <= 0 && bccomp($width, $stockWidth, 2) <= 0;
            $rotated = ! empty($line['allow_cut_rotation']) && bccomp($length, $stockWidth, 2) <= 0 && bccomp($width, $stockLength, 2) <= 0;
            if (! $fits && ! $rotated) $warnings[] = '单件裁切长宽超过所选标准原料尺寸。';
        }
        foreach (['thickness_mm', 'nominal_thickness_mm'] as $field) {
            if (isset($stockDimensions[$field])) $stockDimensions[$field] = $this->dimension($stockDimensions[$field], "$path.stock_dimensions.$field", 3);
        }
        $stockThickness = $stockDimensions['nominal_thickness_mm'] ?? $stockDimensions['thickness_mm'] ?? null;
        if ($thickness !== null && $stockThickness !== null && bccomp($thickness, $stockThickness, 3) !== 0) {
            $warnings[] = '裁切要求厚度与所选原料规格厚度不一致。';
        }

        // 尺寸不全只影响理论换算。按真实库存基本单位接受明确用量，不能拿单件尺寸猜测整根或整板尺寸。
        $complete = $totalLength !== null || ($length !== null && $pieces !== null && ($mode !== 'sheet' || $width !== null));
        $denominator = match ([$mode, $unitKind]) {
            ['length', 'm'] => bcmul('1000', $factor, 8),
            ['sheet', 'm2'] => bcmul('1000000', $factor, 8),
            ['length', 'root'] => $stockLength,
            ['sheet', 'sheet'] => $stockLength !== null && $stockWidth !== null ? bcmul($stockLength, $stockWidth, 12) : null,
            default => null,
        };
        $manual = ! $complete || $denominator === null;
        if ($manual) {
            $theoretical = $this->manualQuantity($line['qty'] ?? null, "$path.qty");
            $warnings[] = ! $complete ? '下料尺寸或件数不全，按填写的库存基本单位用量计算。'
                : '缺少原料标准尺寸或库存单位无法按几何换算，按填写的库存基本单位用量计算。';
        } else {
            $geometry = $totalLength ?? bcmul($length, $pieces, 12);
            if ($mode === 'sheet') $geometry = bcmul($geometry, $width, 12);
            $theoretical = $this->round(bcdiv($geometry, $denominator, 12), 8);
        }
        if (bccomp($theoretical, '0', 8) <= 0) $this->fail($path, '理论下料耗用低于可记录精度，请核对尺寸和件数。');
        $stored = $this->round($theoretical, 4);
        if (bccomp($stored, '0', 4) <= 0 || bccomp($stored, '9999999999.9999', 4) > 0) {
            $this->fail($path, '理论下料耗用超出 BOM 用量四位小数的可记录范围，请调整业务计量单位后再保存。');
        }

        return ($totalLength === null ? [] : ['quantity_basis' => 'total_length', 'total_length_mm' => $totalLength]) + [
            'version' => $totalLength === null ? 1 : 2, 'mode' => $mode, 'unit_kind' => $unitKind ?? 'inventory',
            'cutting_measure_role' => $spec['cutting_measure_role'], 'unit_metric_factor' => $factor,
            'quantity_source' => $manual ? 'manual' : 'geometry', 'warnings' => $warnings,
            'unit' => ['id' => (int) $unit->id, 'code' => $unit->unit_code, 'name' => $unit->unit_name],
            'dimensions' => ['length_mm' => $length, 'width_mm' => $width, 'thickness_mm' => $thickness,
                'piece_qty' => $pieces === null ? null : (int) $pieces, 'allow_rotation' => (bool) ($line['allow_cut_rotation'] ?? false)],
            'stock_dimensions' => $stockDimensions ? array_filter(array_replace($stockDimensions, ['length_mm' => $stockLength,
                'width_mm' => $stockWidth]), fn ($v) => $v !== null) : null,
            'stock_source' => $stockSource,
            'theoretical_qty' => $theoretical,
            // Existing BOM qty is DECIMAL(14,4). The snapshot retains the 8-place
            // result so release calculations do not multiply the storage rounding.
            'stored_qty' => $stored,
        ];
    }

    public function unitKind(Unit $unit, string $path = 'items'): string
    {
        $kind = self::geometryKind($unit->cuttingSpec()['cutting_measure_role']);
        if ($kind === null) $this->fail("$path.unit_id", '请先维护库存基本单位的下料物理角色。');
        return $kind;
    }

    /** 保留旧快照和客户端的几何分类，实际数量换算另用单位因子。 */
    public static function geometryKind(string $role): ?string
    {
        return match ($role) {
            'length_measure' => 'm', 'area_measure' => 'm2',
            'length_piece' => 'root', 'area_piece' => 'sheet',
            default => null,
        };
    }

    /** 既有 m/m2 快照没有因子，沿用当时 1:1 的定义。新计量单位缺因子时不能猜。 */
    public static function metricFactor(array $spec): string
    {
        $factor = $spec['unit_metric_factor'] ?? $spec['cutting_metric_factor'] ?? null;
        if ($factor === null && ! isset($spec['cutting_measure_role'])) return '1.00000000';
        if (! preg_match('/^\d{1,10}(?:\.\d{1,8})?$/D', (string) $factor) || bccomp((string) $factor, '0', 8) <= 0) {
            throw ValidationException::withMessages(['unit_id' => '下料计量单位缺少有效的折合基准因子，请核对计量单位。']);
        }
        return bcadd((string) $factor, '0', 8);
    }

    /** 从 BOM 或开料批次快照读取一个库存单位折合的米数或平方米数，不回读当前物料。 */
    public static function snapshotMeasure(array $snapshot): ?string
    {
        $kind = isset($snapshot['cutting_measure_role']) ? self::geometryKind($snapshot['cutting_measure_role']) : ($snapshot['unit_kind'] ?? null);
        $stock = $snapshot['stock_dimensions'] ?? [];
        $length = (string) ($stock['length_mm'] ?? '0');
        $width = (string) ($stock['width_mm'] ?? '0');
        return match ($kind) {
            'm', 'm2' => self::metricFactor($snapshot),
            'root' => (float) $length > 0 ? bcdiv($length, '1000', 8) : null,
            'sheet' => (float) $length > 0 && (float) $width > 0 ? bcdiv(bcmul($length, $width, 4), '1000000', 8) : null,
            default => null,
        };
    }

    /** 数量库存可改按库存单位领用，实物和已确认余料则必须能精确反算。 */
    public static function exactInventoryQuantity(string $measure, string $measurePerUnit): ?string
    {
        $qty = bcdiv($measure, $measurePerUnit, 4);
        if (bccomp($qty, '0', 4) <= 0 || bccomp($qty, '9999999999.9999', 4) > 0
            || bccomp(bcmul($qty, $measurePerUnit, 12), $measure, 12) !== 0) return null;
        return bcadd($qty, '0', 8);
    }

    /** 米、平方米或原始平方毫米换回库存单位，禁止先把实际面积舍入到八位。 */
    public static function inventoryFromMeasure(string $measure, array $spec, int $unitsPerMetric = 1): string
    {
        $factor = bcmul(self::metricFactor($spec), (string) $unitsPerMetric, 8);
        return self::exactInventoryQuantity($measure, $factor)
            ?? throw ValidationException::withMessages(['dimensions' => '实际尺寸无法无损换算为四位小数的库存基本数量，请核对尺寸和单位。']);
    }

    /** 余料来自冻结的投入。同一实物未切全退时复用原数量，不再从主档重新计算。 */
    public static function remnantInventoryQuantity(array $input, array $remnant): string
    {
        $measure = (string) $remnant['measure_qty'];
        if (! empty($remnant['uncut_return']) && bccomp($measure, (string) $input['input_measure'], 12) === 0
            && bccomp((string) $remnant['consumed_measure'], '0', 12) === 0) {
            return (string) ($input['inventory_qty'] ?? $input['qty']);
        }
        return in_array($input['inventory_unit_kind'] ?? $input['unit_kind'], ['m', 'm2'], true)
            ? self::inventoryFromMeasure($measure, $input) : '1.00000000';
    }

    private function manualQuantity(mixed $value, string $path): string
    {
        $text = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
        if (! preg_match('/^\d{1,10}(?:\.\d{1,4}0*)?$/D', $text) || bccomp($text, '0', 4) <= 0) {
            $this->fail($path, '无法按尺寸换算时，请填写大于 0 且最多四位小数的库存基本单位用量。');
        }
        return bcadd($text, '0', 8);
    }

    public function round(string $value, int $scale): string
    {
        return bcadd($value, '0.'.str_repeat('0', $scale).'5', $scale);
    }

    private function dimension(mixed $value, string $path, int $scale = 2): string
    {
        $text = is_float($value) && is_finite($value) ? rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') : (is_scalar($value) ? trim((string) $value) : '');
        if (! preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D', $text) || bccomp($text, '0', $scale) <= 0) {
            $this->fail($path, "下料和标准原料尺寸必须大于 0，且最多保留 {$scale} 位小数。");
        }
        return bcadd($text, '0', $scale);
    }

    private function pieces(mixed $value, string $path): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if (! preg_match('/^[1-9]\d{0,8}$/D', $text)) $this->fail($path, '下料件数必须为正整数。');
        return $text;
    }

    private function fail(string $path, string $message): never
    {
        throw ValidationException::withMessages([$path => $message]);
    }
}
