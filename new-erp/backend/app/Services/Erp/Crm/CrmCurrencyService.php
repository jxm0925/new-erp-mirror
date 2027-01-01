<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\FinanceCurrency;
use App\Services\Erp\CachesRequestReads;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Scoped]
final class CrmCurrencyService
{
    use CachesRequestReads;

    public static function options(): array
    {
        return app(self::class)->rememberRead(__FUNCTION__, fn () => self::load(false));
    }

    public static function baseCurrency(): string
    {
        return self::options()['base_currency'];
    }

    private static function load(bool $lock): array
    {
        // CRM 不结汇。币种和本位币取自同一批财务档案，写入时共享锁防止校验后被停用。
        $rows = FinanceCurrency::query()->where('status', 'enabled')
            ->when($lock, fn ($query) => $query->sharedLock())
            ->orderByDesc('is_base')->orderBy('sort')->orderBy('currency_code')
            ->get(['currency_code', 'is_base']);
        $base = $rows->where('is_base', true);
        if ($base->count() !== 1) {
            throw ValidationException::withMessages(['base_currency' => '系统必须且只能维护一个启用的本位币。']);
        }

        return ['base_currency' => $base->first()->currency_code, 'currencies' => $rows->pluck('currency_code')->all()];
    }

    public static function forWrite(?string $currency, ?string $current = null): string
    {
        // 仅原单保留原值可沿用停用或未登记币种，转商机等新单必须重新校验。
        $currency = trim((string) $currency);
        if (filled($current) && ($currency === '' || $currency === $current)) return $current;

        $options = self::load(DB::transactionLevel() > 0);
        $code = $currency === '' ? $options['base_currency'] : strtoupper($currency);
        if (!in_array($code, $options['currencies'], true)) {
            throw ValidationException::withMessages(['currency' => '请选择财务档案中已启用的币种。']);
        }

        return $code;
    }
}
