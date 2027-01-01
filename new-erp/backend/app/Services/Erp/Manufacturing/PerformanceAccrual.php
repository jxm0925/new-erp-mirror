<?php

namespace App\Services\Erp\Manufacturing;

use App\Services\Erp\ProductionPerformanceCalculator;

/** 订单树和月账共用的归属口径。计件数量、销售额占比、工时占比是三种不同的量。 */
final class PerformanceAccrual
{
    public static function summary(array $policy): array
    {
        $trigger = $policy['settlement_trigger'];
        $timing = match ($trigger) {
            'work_order_completed' => '订单生产按工序或工单完工计提，备货件和发货作业随发运计提。生产工单全部完工、直发商品发完后可确认。',
            'partial_shipped' => '已发货部分按批次计提并可分别确认，未发部分待下次发运。',
            default => '已出库部分计入个人提成，整单商品全部发货后可确认。',
        };
        return ['settlement_trigger' => $trigger, 'settlement_trigger_label' => $policy['settlement_trigger_label'],
            'rule' => $timing.'比例按折后含税商品金额和归属占比计算，计件按有效数量乘冻结单价。全厂默认'
                .$policy['individual_share_label'].'，工序规则优先于阶段规则。'];
    }

    public static function complete(object $wo): bool
    {
        return in_array($wo->status, ['completed', 'closed'], true)
            || (bccomp((string) $wo->stored_qty, '0', 8) > 0 && bccomp((string) $wo->stored_qty, (string) $wo->planned_qty, 8) >= 0);
    }

    public static function operationComplete(object $op): bool
    {
        return in_array((string) $op->status, ['done', 'completed'], true);
    }

    public static function minimum(string $left, string $right): string
    {
        return bccomp($left, $right, 12) <= 0 ? $left : $right;
    }

    /** 未发部分只给仍需交付的商品分配完工量。取消、无需交付和已转服务的数量不再产生新计件。 */
    public static function demand(object $line, string $baseQty): string
    {
        $ordered = (string) $line->order_qty;
        if (bccomp($ordered, '0', 8) <= 0) return '0';
        $required = $ordered;
        foreach (['no_delivery_qty', 'service_fulfilled_qty', 'cancelled_qty'] as $field) {
            $required = bcsub($required, (string) ($line->$field ?? 0), 8);
        }
        return bccomp($required, '0', 8) <= 0 ? '0' : bcdiv(bcmul($baseQty, $required, 16), $ordered, 8);
    }

    /** 计件仅认净合格量。旧工单可能有完工量但还没有入库数，不能用包含报废的计划量补齐差额。 */
    public static function goodOutput(object $wo, string $scrapped): string
    {
        if (self::complete($wo)) {
            foreach (['stored_qty', 'completed_qty'] as $field) {
                if (bccomp((string) $wo->$field, '0', 8) > 0) return (string) $wo->$field;
            }
        }
        $net = bcsub((string) $wo->planned_qty, $scrapped, 8);
        return bccomp($net, (string) $wo->stored_qty, 8) >= 0 ? $net : (string) $wo->stored_qty;
    }

    /** 领用量先扣返料，再按整套需求封顶。按投入份数分给合格产出，不能把报废件耗料转嫁给合格品。 */
    public static function childPieces(string $parentQty, string $input, string $required, string $net, string $denominator): string
    {
        if (bccomp($input, '0', 8) <= 0 || bccomp($denominator, '0', 8) <= 0 || bccomp($required, '0', 8) <= 0) return '0';
        return bcdiv(bcmul(bcmul($required, $net, 16), self::minimum($parentQty, $input), 28),
            bcmul($denominator, $input, 16), 12);
    }

    /** 未定汇率只影响正比例，计件单价以人民币冻结；明确不计的工序也无需等待折算。 */
    public static function pool(ProductionPerformanceCalculator $calc, array $price, ?string $amount, string $fraction, string $pieces): ?string
    {
        if ($price['source'] === 'missing') return null;
        if ($price['pricing_mode'] === 'fixed_piece_rate') return $calc->fixedPiecePool($price['fixed_unit_price'], $pieces);
        if (bccomp($price['rate'], '0', 8) === 0) return '0';
        return $amount === null ? null : bcmul(bcmul($amount, $fraction, 12), $price['rate'], 12);
    }

    public static function display(array $price, bool $visible): array
    {
        return ['pricing_mode' => $price['pricing_mode'], 'pricing_source' => $price['source'],
            'fixed_unit_price' => $visible ? $price['fixed_unit_price'] : null,
            'performance_rate' => $price['rate'] === null ? null : (float) $price['rate']];
    }
}
