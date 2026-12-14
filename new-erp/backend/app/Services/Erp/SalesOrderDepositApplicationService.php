<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLog;
use Illuminate\Support\Facades\DB;

final class SalesOrderDepositApplicationService
{
    /** 预览和独立修改共用纯快照转换。null 恢复默认，零元是明确约定。 */
    public static function withAmount(array $snapshot, ?string $amount): array
    {
        if ($amount === null) unset($snapshot['agreed_deposit_amount']);
        else $snapshot['agreed_deposit_amount'] = $amount;
        return $snapshot;
    }

    /** 权限和经办人回调保留原调用位置，避免改变数据范围校验及认证令牌的加锁顺序。 */
    public function update(int $id, ?string $amount, string $reason, \Closure $operatorName, \Closure $authorize): void
    {
        DB::transaction(function () use ($id, $amount, $reason, $operatorName, $authorize) {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($id);
            $authorize($order);
            abort_unless(in_array($order->order_status, ['draft', 'confirmed'], true), 422, '只有草稿或已确认的订单可以修改约定定金');
            abort_if($order->order_status === 'confirmed' && app(SalesOrderEditImpactService::class)->productionReleased($order), 422, '生产确认后修改约定定金须在订单编辑页提交审核。');
            $snapshot = (array) $order->funding_policy_snapshot;
            abort_unless(SalesOrderFundingGateService::supportsAgreedDeposit($snapshot['policy_type'] ?? null), 422, '当前付款条件不支持填写约定定金');

            $gate = app(SalesOrderFundingGateService::class);
            $before = $gate->status($order);
            $updates = ['funding_policy_snapshot' => self::withAmount($snapshot, $amount)];
            // 确认后付款规则快照与资金策略快照保持一致；草稿只记录付款条件名称。
            $terms = (array) $order->payment_terms_snapshot;
            if (array_key_exists('policy_type', $terms)) {
                $updates['payment_terms_snapshot'] = self::withAmount($terms, $amount);
            }
            $order->update($updates);
            $after = app(SalesOrderStateCoordinator::class)->handle(SalesOrderStateCoordinator::ORDER_TERMS_CHANGED, $order);

            // 日志正文不写金额，金额只放在按字段名脱敏的 payload 中，避免无金额权限的人从日志看到。
            $content = ($amount === null ? '约定定金恢复为付款条件默认值' : '修改约定定金')
                .($reason !== '' ? '；原因：'.$reason : '');
            SalesOrderLog::create([
                'sales_order_id' => $order->id,
                'order_no_snapshot' => $order->sales_order_no,
                'action' => 'agreed_deposit_update',
                'before_status' => $order->order_status,
                'after_status' => $order->order_status,
                'payload' => [
                    'before_required_amount' => $before['production_required_amount'],
                    'after_required_amount' => $after['production_required_amount'],
                    'agreed_deposit_amount' => $amount,
                    'reason' => $reason ?: null,
                ],
                'operator' => $operatorName(),
                'content' => $content,
            ]);
        });
    }
}
