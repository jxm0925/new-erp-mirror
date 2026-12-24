<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLog;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SalesOrderPlatformPaymentService
{
    public const FLAG = 'erp_platform_payment_verification';

    public function __construct(private readonly SalesFinanceSettlementService $settlements) {}

    public static function orderNumber(SalesOrder $order): ?string
    {
        if ($order->channel_type_snapshot !== 'online_platform' || blank($order->platform)) return null;
        return SalesTradePlatformService::originalOrderNumber($order);
    }

    public static function canConfirm(SalesOrder $order, int $actorId): bool
    {
        return !$order->isLegacyHistory() && self::isRecorder($order, $actorId)
            && in_array($order->order_status, ['draft', 'confirmed'], true)
            && self::orderNumber($order) !== null;
    }

    public static function isRecorder(SalesOrder $order, int $actorId): bool
    {
        return $actorId > 0 && $actorId === (int) $order->created_by_legacy_id;
    }

    public function status(SalesOrder $order, array $settlement): array
    {
        $basis = $this->basisFor($order, $settlement);
        $record = $order->order_flags[self::FLAG] ?? [];
        $recordBasis = $this->normalizeBasis((array) ($record['basis'] ?? []));
        $valid = $basis !== null && $recordBasis === $basis
            && (int) $order->created_by_legacy_id > 0
            && (int) ($record['confirmed_by_legacy_id'] ?? 0) === (int) $order->created_by_legacy_id
            && isset($record['confirmed_by'], $record['confirmed_at']);

        return [
            'platform_payment_eligible' => $basis !== null,
            'platform_payment' => $valid ? [
                'confirmed_by' => $record['confirmed_by'],
                'confirmed_at' => $record['confirmed_at'],
            ] : null,
            'platform_payment_receipt' => ($receipt = self::receiptSnapshot($order)) === null ? null : [
                'confirmed_by' => $receipt['confirmed_by'] ?? null,
                'confirmed_at' => $receipt['confirmed_at'] ?? null,
            ],
            'platform_payment_token' => $basis === null ? null : hash('sha256', json_encode([$basis, $record['revision'] ?? null], JSON_THROW_ON_ERROR)),
        ];
    }

    /** 收款核对事实与当前发货放行分开；旧记录只读兼容，不回填历史数据。 */
    public static function receiptSnapshot(SalesOrder $order): ?array
    {
        return self::receiptFromRecord((array) ($order->order_flags[self::FLAG] ?? []));
    }

    /** 调用方先锁定订单；确认事实和发货状态在同一事务内更新。 */
    public function update(SalesOrder $order, bool $confirmed, ?object $actor, ?string $token = null): void
    {
        $order->assertCurrentBusiness();
        abort_unless(self::isRecorder($order, (int) ($actor->legacy_id ?? 0)), 403, '只有录单人可以确认平台收款。');
        abort_unless(self::canConfirm($order, (int) $actor->legacy_id), 422, '只有已填写原始单号的线上平台订单可以确认平台收款。');
        $settlement = $this->settlements->status($order);
        $status = $this->status($order, $settlement);
        abort_if($token !== null && (!is_string($status['platform_payment_token']) || !hash_equals($status['platform_payment_token'], $token)), 409, '平台订单或收款确认已变化，请刷新后重新核对。');
        if ($confirmed ? $status['platform_payment'] !== null : $status['platform_payment_receipt'] === null) return;

        $operator = (string) ($actor->nickname ?: $actor->username);
        $this->saveRecord($order, $confirmed ? $this->basisFor($order, $settlement) : null,
            (int) $actor->legacy_id, $operator, now()->toISOString(),
            $confirmed ? '录单人已核对平台全款。' : '录单人已撤销平台收款确认。');
    }

    /** 只在提交人编辑时生成，审批人不能补勾，也不能从客户端接收身份或金额快照。 */
    public function verificationForChange(SalesOrder $order, SalesOrder $target, int $actorId, ?string $submittedBy, bool $confirmed, ?string $token): ?array
    {
        if (!self::canConfirm($target, $actorId)) return null;
        $current = $this->settlements->status($order);
        $status = $this->status($order, $current);
        $expected = $this->basisFor($target, $this->settlements->status($target));
        if ($token !== null && !hash_equals((string) $status['platform_payment_token'], $token)) {
            throw ValidationException::withMessages([
                'platform_payment_confirmed' => '平台订单或收款确认已变化，请刷新后重新核对。',
            ]);
        }
        if ($status['platform_payment'] !== null && $expected === $this->basisFor($order, $current)) return null;
        if (!$confirmed) {
            throw ValidationException::withMessages([
                'platform_payment_confirmed' => '订单金额或平台信息已变更，请先核对并勾选“已核对买家在平台付清”',
            ]);
        }

        // 预览只校验，不生成带录单人和时间的核对事实。
        if ($submittedBy === null) return null;
        return [
            'confirmed' => true,
            'confirmed_by_legacy_id' => $actorId,
            'confirmed_by' => $submittedBy,
            'confirmed_at' => now()->toISOString(),
            'expected_basis' => $expected,
            'expected_revision' => $order->order_flags[self::FLAG]['revision'] ?? null,
        ];
    }

    /** 调用方持有正式订单锁。待审期间的退款或主动撤销不能被旧勾选覆盖。 */
    public function applyFromOrderChange(SalesOrder $order, array $verification, array $settlement): bool
    {
        $actorId = (int) ($verification['confirmed_by_legacy_id'] ?? 0);
        if (($verification['confirmed'] ?? false) !== true || !self::canConfirm($order, $actorId)
            || $order->order_status !== 'confirmed' || !isset($verification['confirmed_by'], $verification['confirmed_at'])) {
            return false;
        }
        $basis = $this->basisFor($order, $settlement);
        $expected = $this->normalizeBasis((array) ($verification['expected_basis'] ?? []));
        $revisionChanged = array_key_exists('expected_revision', $verification)
            && $verification['expected_revision'] !== ($order->order_flags[self::FLAG]['revision'] ?? null);
        if ($basis === null || $basis !== $expected || $revisionChanged) {
            // 旧放行不能因金额恰巧回到旧值而复活。期间另行核对的新记录交由资金门禁按最新事实判定。
            if (!$revisionChanged && isset($order->order_flags[self::FLAG]['basis'])) {
                $order->update(['order_flags' => $this->invalidate((array) $order->order_flags)]);
            }
            $this->log($order, 'platform_payment_stale', '系统',
                '订单金额、平台信息或核对记录已变化，未沿用本次改单的勾选，请录单人重新核对。',
                ['actor_legacy_id' => $actorId, 'expected_basis' => $expected, 'actual_basis' => $basis,
                    'revision_changed' => $revisionChanged]);
            return false;
        }

        $this->saveRecord($order, $basis, $actorId, $verification['confirmed_by'], $verification['confirmed_at'],
            '录单人随订单修改已核对平台全款。');
        return true;
    }

    private function saveRecord(SalesOrder $order, ?array $basis, int $actorId, string $operator, string $confirmedAt, string $content): void
    {
        $flags = (array) $order->order_flags;
        $record = ['revision' => (string) Str::uuid()];
        if ($basis !== null) $record += [
            'basis' => $basis,
            'confirmed_by_legacy_id' => $actorId,
            'confirmed_by' => $operator,
            'confirmed_at' => $confirmedAt,
        ];
        if ($basis !== null) $record['receipt_snapshot'] = $record;
        $flags[self::FLAG] = $record;
        $order->update(['order_flags' => $flags]);
        $this->log($order, $basis !== null ? 'platform_payment_confirmed' : 'platform_payment_revoked', $operator, $content,
            $record + ['actor_legacy_id' => $actorId, 'platform_order_no' => self::orderNumber($order)]);
    }

    private function log(SalesOrder $order, string $action, string $operator, string $content, array $payload): void
    {
        SalesOrderLog::create([
            'sales_order_id' => $order->id,
            'order_no_snapshot' => $order->sales_order_no,
            'action' => $action,
            'before_status' => $order->order_status,
            'after_status' => $order->order_status,
            'operator' => $operator,
            'content' => $content,
            'payload' => $payload,
        ]);
    }

    public function invalidate(array $flags): array
    {
        $receipt = self::receiptFromRecord((array) ($flags[self::FLAG] ?? []));
        $flags[self::FLAG] = ['revision' => (string) Str::uuid()];
        // 应收/退款变化仍取消原发货放行，但不能抹掉已经核对过的买家付款事实。
        if ($receipt !== null) $flags[self::FLAG]['receipt_snapshot'] = $receipt;
        return $flags;
    }

    private static function receiptFromRecord(array $record): ?array
    {
        $receipt = $record['receipt_snapshot'] ?? $record;
        return is_array($receipt) && isset($receipt['basis'], $receipt['confirmed_at']) ? $receipt : null;
    }

    public function basisFor(SalesOrder $order, array $settlement): ?array
    {
        $number = self::orderNumber($order);
        if ($number === null || $order->order_status === 'cancelled') return null;

        return $this->normalizeBasis([
            'sales_channel_id' => (int) $order->sales_channel_id,
            'platform' => (string) $order->platform,
            'platform2' => (string) $order->platform2,
            'platform_order_no' => $number,
            'customer_id' => (int) $order->customer_id,
            'currency' => (string) $order->currency,
            'contract_amount' => $settlement['contract_amount'],
            'net_receivable_amount' => $settlement['net_receivable_amount'],
            'refunded_amount' => $settlement['refunded_amount'],
        ]);
    }

    private function normalizeBasis(array $basis): array
    {
        // MySQL JSON 会重排键，历史金额也有四位小数。只统一顺序和结算精度，其他字段严格比较。
        foreach (['contract_amount', 'net_receivable_amount', 'refunded_amount'] as $key) {
            if (isset($basis[$key]) && is_numeric($basis[$key]) && preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $basis[$key])) {
                $basis[$key] = Money::settle((string) $basis[$key]);
            }
        }
        ksort($basis);
        return $basis;
    }
}
