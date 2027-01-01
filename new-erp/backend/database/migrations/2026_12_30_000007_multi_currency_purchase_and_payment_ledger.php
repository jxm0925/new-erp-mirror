<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL 可单独提交。按列补缺，允许中断后重跑，已有快照与过账关联不可重置。
        foreach ([
            'erp_purchase_receipts' => ['currency_snapshot', null],
            'erp_payment_requests' => ['currency', 'pay_remark'],
            'erp_payment_request_refunds' => ['refund_amount', 'operator_name'],
        ] as $table => [$currencyAfter, $postingAfter]) {
            $existing = Schema::getColumnListing($table);
            Schema::table($table, function (Blueprint $t) use ($currencyAfter, $postingAfter, $existing) {
                $missing = static fn (string $column) => !in_array($column, $existing, true);
                if ($missing('base_currency')) $t->string('base_currency', 10)->nullable()->after($currencyAfter);
                if ($missing('exchange_rate_id')) $t->unsignedBigInteger('exchange_rate_id')->nullable()->after('base_currency');
                if ($missing('business_exchange_rate')) $t->decimal('business_exchange_rate', 24, 10)->nullable()->after('exchange_rate_id');
                if ($missing('exchange_rate_date')) $t->date('exchange_rate_date')->nullable()->after('business_exchange_rate');

                if ($postingAfter === null) {
                    if ($missing('exchange_rate_source')) $t->string('exchange_rate_source', 30)->nullable()->after('exchange_rate_date');
                    return;
                }
                if ($currencyAfter === 'currency') {
                    if ($missing('base_amount')) $t->decimal('base_amount', 18, 2)->nullable()->after('exchange_rate_date');
                    if ($missing('base_paid_amount')) $t->decimal('base_paid_amount', 18, 2)->nullable()->after('base_amount');
                } elseif ($missing('base_refund_amount')) {
                    $t->decimal('base_refund_amount', 18, 2)->nullable()->after('exchange_rate_date');
                }
                if ($missing('post_to_ledger')) $t->boolean('post_to_ledger')->default(false)->after($postingAfter);
                if ($missing('ledger_movement_id')) $t->unsignedBigInteger('ledger_movement_id')->nullable()->after('post_to_ledger');
            });
        }

        if (DB::connection()->pretending()) return;

        DB::transaction(function () {
            // 仅历史人民币单可等额回填。旧付款没有资金流水依据，绝不能从 paid 状态反推过账。
            DB::update(<<<'SQL'
                UPDATE erp_purchase_orders
                SET base_currency = 'CNY', business_exchange_rate = 1,
                    base_amount_excl_tax = COALESCE(amount_excl_tax, 0),
                    base_amount_incl_tax = COALESCE(amount_incl_tax, 0)
                WHERE COALESCE(currency, '') IN ('CNY', '') AND base_amount_incl_tax = 0
                  AND (amount_incl_tax > 0 OR COALESCE(base_currency, '') = '')
                SQL);
            DB::update(<<<'SQL'
                UPDATE erp_purchase_receipts
                SET base_currency = 'CNY', business_exchange_rate = 1,
                    exchange_rate_date = receipt_date, exchange_rate_source = 'base_currency'
                WHERE COALESCE(currency_snapshot, '') IN ('CNY', '') AND COALESCE(base_currency, '') = ''
                SQL);
            DB::update(<<<'SQL'
                UPDATE erp_purchase_settlement_sources
                SET base_currency = 'CNY', business_exchange_rate = 1,
                    exchange_rate_source = COALESCE(exchange_rate_source, 'base_currency'),
                    base_original_amount = original_amount, base_eligible_amount = eligible_amount,
                    base_frozen_amount = frozen_amount, base_ap_offset_amount = ap_offset_amount,
                    base_allocated_amount = allocated_amount, base_unallocated_amount = unallocated_amount
                WHERE currency = 'CNY' AND (base_original_amount = 0 OR (base_eligible_amount = 0 AND eligible_amount > 0))
                SQL);
            DB::update(<<<'SQL'
                UPDATE erp_payment_requests
                SET base_currency = 'CNY', business_exchange_rate = 1, base_amount = amount, base_paid_amount = paid_amount
                WHERE currency = 'CNY' AND COALESCE(base_currency, '') = ''
                SQL);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('汇率快照与付款、退款流水关联属于财务事实，不能自动移除。');
    }
};
