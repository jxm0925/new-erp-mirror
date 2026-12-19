<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use Illuminate\Validation\ValidationException;

/** Validate structured BOM cutting dimensions, never free-text specs. */
final class CuttingOutputEligibilityService
{
    public function validateBomLine(Item $item, array $line): void
    {
        // 板件允许只填基本单位用量；已填写尺寸的数值校验和换算统一交给 CuttingQuantityCalculator。
        if ($item->cuttingMode() !== 'sheet' && (isset($line['cut_width_mm']) || isset($line['cut_thickness_mm']) || ! empty($line['allow_cut_rotation']))) {
            throw ValidationException::withMessages(['items' => '只有板材下料可以填写板件宽度、厚度和旋转要求。']);
        }
    }
}
