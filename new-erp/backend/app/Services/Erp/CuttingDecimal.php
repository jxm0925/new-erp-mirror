<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;

/** Decimal quantities and authoritative total amounts; never unit-price back multiplication. */
final class CuttingDecimal
{
    public static function value(mixed $value, int $scale = 8, bool $zero = false): string
    {
        if (! is_string($value) && ! is_int($value)) self::fail('数量和金额请使用十进制字符串，不能使用浮点数。');
        if (! preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/', (string) $value)) self::fail('数量或金额精度不合法。');
        if (bccomp((string) $value, '0', $scale) < ($zero ? 0 : 1)) self::fail('数量或金额必须'.($zero ? '非负' : '大于零').'。');
        return bcadd((string) $value, '0', $scale);
    }

    /** 库存四位 × 换算因子八位。JSON 快照保留完整乘积，能按原八位表达时沿用原格式。 */
    public static function measureProduct(string $quantity, string $factor): string
    {
        $measure = bcmul($quantity, $factor, 12);
        $short = bcadd($measure, '0', 8);
        return bccomp($measure, $short, 12) === 0 ? $short : $measure;
    }

    public static function share(string $remainingAmount, string $remainingQty, string $qty, int $scale = 8): string
    {
        if (bccomp($qty, '0', $scale) <= 0 || bccomp($qty, $remainingQty, $scale) > 0) self::fail('分配数量超过剩余数量。');
        // The final share takes the entire remainder, including the rounding tail.
        return bccomp($qty, $remainingQty, $scale) === 0
            ? $remainingAmount : bcdiv(bcmul($remainingAmount, $qty, $scale + 4), $remainingQty, 4);
    }

    private static function fail(string $message): never
    {
        throw new WorkOrderDomainException('decimal_invalid', $message, 422);
    }
}
