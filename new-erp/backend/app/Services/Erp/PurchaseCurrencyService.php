<?php

namespace App\Services\Erp;

use App\Models\Erp\FinanceCurrency;
use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseReceipt;
use Illuminate\Validation\ValidationException;

/** 草稿按业务日取价。审核冻结后，到货、成本更正及核销只读单据快照。 */
final class PurchaseCurrencyService
{
    private const FIELDS = [
        'base_currency', 'exchange_rate_id', 'business_exchange_rate', 'exchange_rate_date', 'exchange_rate_source',
    ];

    public function __construct(private readonly FinanceExchangeRateService $rates) {}

    public function options(string $date): array
    {
        // 只读下拉不要争用业务入账时对本位币的排他锁。
        $enabled = FinanceCurrency::query()->where('status', 'enabled')->orderByDesc('is_base')->orderBy('currency_code')
            ->get(['currency_code', 'currency_name', 'is_base']);
        $bases = $enabled->where('is_base', true);
        abort_unless($bases->count() === 1, 422, '系统必须且只能维护一个启用的本位币。');
        $base = $bases->first()->currency_code;
        $currencies = $enabled->map(function ($currency) use ($base, $date) {
            try {
                $snapshot = $this->rates->snapshot($currency->currency_code, $base, $date, FinanceExchangeRateService::TYPE_BUSINESS);
            } catch (ValidationException $exception) {
                // 缺汇率的启用币种仍应可见，保存时由正式业务接口拦截。
                if (!isset($exception->errors()['exchange_rate'])) throw $exception;
                $snapshot = null;
            }
            return [
                ...$currency->only(['currency_code', 'currency_name', 'is_base']),
                'business_exchange_rate' => $snapshot['rate'] ?? null,
                'exchange_rate_date' => $snapshot['rate_date'] ?? null,
            ];
        });

        return ['base_currency' => $base, 'currencies' => $currencies];
    }

    public function snapshot(string $currency, string $date): array
    {
        $rate = $this->rates->businessSnapshot($currency, $date);
        abort_if(bccomp($rate['rate'], '0', 10) <= 0, 422, '请先在汇率管理维护有效的业务汇率。');

        return [
            'base_currency' => $rate['target_currency'],
            'exchange_rate_id' => $rate['exchange_rate_id'],
            'business_exchange_rate' => $rate['rate'],
            'exchange_rate_date' => $rate['rate_date'],
            'exchange_rate_source' => $rate['exchange_rate_id'] ? $rate['rate_source'] : 'base_currency',
        ];
    }

    public function receiptFields(?PurchaseOrder $order, ?string $currency, string $date): array
    {
        if ($order) $currency = $order->currency ?: $order->base_currency;
        $currency = $this->rates->assertEnabledCurrency($currency ?: $this->rates->baseCurrency()->currency_code)->currency_code;
        // 旧订单的列缺省值也可能是 1，外币必须同时有汇率记录 ID 和生效日才能继承。
        $fields = $order && $this->hasSnapshot($order, $currency)
            ? $order->only(self::FIELDS)
            : $this->snapshot($currency, $order?->order_date ?: $date);

        return ['currency_snapshot' => $currency, ...$fields];
    }

    /** 换货补发继承已折算的库存成本，无新成交或汇率日期，不能再次套用原订单的外币快照。 */
    public static function replacementFields(?string $baseCurrency): array
    {
        $baseCurrency = $baseCurrency ?: 'CNY';
        return [
            'currency_snapshot' => $baseCurrency, 'base_currency' => $baseCurrency,
            'exchange_rate_id' => null, 'business_exchange_rate' => '1.0000000000',
            'exchange_rate_date' => null, 'exchange_rate_source' => 'base_currency',
        ];
    }

    public function frozen(PurchaseReceipt $receipt): array
    {
        abort_unless($this->hasSnapshot($receipt, (string) $receipt->currency_snapshot), 422, '到货单缺少有效的冻结汇率，请核对来源单据。');
        return $receipt->only(self::FIELDS);
    }

    public function toBase(PurchaseReceipt $receipt, string $amount): string
    {
        $snapshot = $this->frozen($receipt);
        return $this->rates->convert($amount, $snapshot['business_exchange_rate'], 4);
    }

    private function hasSnapshot(PurchaseOrder|PurchaseReceipt $document, string $currency): bool
    {
        if (!$document->base_currency || !$document->business_exchange_rate) return false;
        if (!$document->exchange_rate_date) {
            return $document instanceof PurchaseReceipt && $document->settlement_mode === 'replacement_no_charge'
                && $currency === $document->base_currency && $document->exchange_rate_source === 'base_currency'
                && $document->exchange_rate_id === null && bccomp((string) $document->business_exchange_rate, '1', 10) === 0;
        }
        if (($currency ?: $document->base_currency) === $document->base_currency) {
            return bccomp((string) $document->business_exchange_rate, '1', 10) === 0;
        }

        return $document->exchange_rate_id && bccomp((string) $document->business_exchange_rate, '0', 10) > 0;
    }
}
