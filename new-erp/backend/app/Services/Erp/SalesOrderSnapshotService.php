<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesCustomerAddress;
use App\Models\Erp\SalesCustomerContact;
use App\Models\Erp\SalesChannel;
use App\Models\Erp\SalesFundingPolicy;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use Illuminate\Support\Facades\DB;

class SalesOrderSnapshotService
{
    public function __construct(
        private readonly PaymentMethodApplicationService $paymentMethods,
        private readonly SalesCustomerOrderDetailsService $customerDetails,
    ) {}

    public function lockCustomer(array $payload, ?SalesOrder $current = null, ?object $actor = null): array
    {
        $actor ??= request() ? app(AuthContextService::class)->currentUser(request()) : null;
        if ($current && !array_key_exists('customer_id', $payload)) $payload['customer_id'] = $current->customer_id;
        // CRM 解析器也会读取 contact_phone，须在解析之前统一别名。显式清空不能回退到旧联系人或地址电话。
        $phoneSupplied = array_key_exists('customer_phone', $payload);
        if ($phoneSupplied) {
            $payload['contact_phone'] = $payload['customer_phone'] = trim((string) $payload['customer_phone']) ?: null;
        }
        $addressSupplied = array_key_exists('full_address', $payload) || array_key_exists('address', $payload);
        $enteredAddress = trim((string) (array_key_exists('full_address', $payload) ? $payload['full_address'] : ($payload['address'] ?? '')));
        if ($addressSupplied) {
            // 显式清空只清订单地址；兼容字段同步后不会被客户整理流程当成新地址写回主档。
            $payload['full_address'] = $enteredAddress ?: null;
            $payload['address'] = $enteredAddress ?: null;
        }
        // 已有关联在 guardOrderUpdate 校验后会从载荷移除，编辑草稿时以正式商机关联为准。
        $receiverOnly = !empty($payload['opportunity_id']) || ($current && $current->crmOpportunityOrder()->exists());
        $customer = app(\App\Services\Erp\Crm\CrmOrderCustomerResolver::class)
            ->resolve($payload, $current?->customer_id, $actor, $receiverOnly);
        abort_if($customer->status === 'blacklisted', 422, '该客户已在黑名单，不能创建销售订单');

        if ($current && (int) $current->customer_id === (int) $customer->id && $actor
            && app(CrmCustomerAccessService::class)->relation($customer, $actor) === null) {
            // 旧单协作权不授予实时客档读取权；仍可修改本单联系人与地址文字。
            foreach (['customer_contact_id', 'customer_address_id'] as $field) {
                abort_if(!empty($payload[$field]) && (int) $payload[$field] !== (int) $current->{$field}, 403, '无权读取该客户的其他联系人或地址，请先申请客户协作。');
                if (!array_key_exists($field, $payload)) $payload[$field] = $current->{$field};
            }
            $contactName = trim((string) ($payload['contact_name'] ?? $current->contact_name_snapshot ?? $current->contact_name));
            $contactPhone = $phoneSupplied ? $payload['customer_phone']
                : trim((string) ($payload['contact_phone'] ?? $current->contact_phone_snapshot ?? $current->contact_phone));
            $fullAddress = $addressSupplied ? $enteredAddress : $current->full_address;
            $shipping = array_replace((array) $current->shipping_address_snapshot, [
                'address_id' => $payload['customer_address_id'],
                'receiver_name' => $contactName ?: null, 'receiver_phone' => $contactPhone ?: null,
                'detail_address' => $fullAddress ?: null, 'full_address' => $fullAddress ?: null,
            ]);
            if ($addressSupplied && $enteredAddress !== trim((string) $current->full_address)) {
                $shipping = array_replace($shipping, ['province' => null, 'city' => null, 'district' => null]);
            }
            $name = $current->customer_name_snapshot ?: $current->customer_name;
            return array_replace($payload, [
                'customer_name' => $name, 'customer_name_snapshot' => $name,
                'contact_name' => $contactName ?: null, 'contact_name_snapshot' => $contactName ?: null,
                'contact_phone' => $contactPhone ?: null, 'contact_phone_snapshot' => $contactPhone ?: null,
                'customer_phone' => $contactPhone ?: null, 'full_address' => $fullAddress ?: null,
                'shipping_address_snapshot' => $shipping,
                'customer_snapshot' => array_replace((array) $current->customer_snapshot, [
                    'id' => $current->customer_id, 'name' => $name,
                    'platform_buyer_id' => $payload['platform_buyer_id'] ?? $current->platform_buyer_id,
                    'contact' => ['id' => $payload['customer_contact_id'], 'name' => $contactName ?: null, 'phone' => $contactPhone ?: null],
                    'address' => $shipping,
                ]),
            ]);
        }

        $contextOnly = !$current && $actor && !empty($payload['opportunity_id'])
            && app(CrmCustomerAccessService::class)->relation($customer, $actor) === null;
        $contact = $receiverOnly && empty($payload['customer_contact_id']) ? null : $this->contact($customer, $payload['customer_contact_id'] ?? null);
        $address = $contextOnly || ($receiverOnly && empty($payload['customer_address_id'])) || ($addressSupplied && $enteredAddress === '')
            ? null : $this->address($customer, $payload['customer_address_id'] ?? null);

        $contactName = trim((string) ($payload['contact_name'] ?? ''))
            ?: ($contact?->contact_name ?: ($contextOnly ? null : $customer->contact_name));
        $contactPhone = $phoneSupplied ? $payload['customer_phone'] : (trim((string) ($payload['contact_phone'] ?? ''))
            ?: ($contact?->mobile ?: $contact?->phone ?: ($contextOnly ? null : $customer->contact_phone)));
        $fullAddress = $addressSupplied ? $enteredAddress : ($address?->full_address ?: ($contextOnly ? null : $customer->full_address));

        $payload['customer_contact_id'] = $contact?->id;
        $payload['customer_address_id'] = $address?->id;
        $payload['customer_name'] = $customer->customer_name;
        $payload['customer_name_snapshot'] = $customer->customer_name;
        $payload['contact_name'] = $contactName ?: null;
        $payload['contact_phone'] = $contactPhone ?: null;
        $payload['customer_phone'] = $contactPhone ?: null;
        $payload['contact_name_snapshot'] = $contactName ?: null;
        $payload['contact_phone_snapshot'] = $contactPhone ?: null;
        $payload['full_address'] = $fullAddress ?: null;
        $payload['shipping_address_snapshot'] = [
            'address_id' => $address?->id,
            'receiver_name' => $contactName ?: $address?->receiver_name,
            'receiver_phone' => $phoneSupplied ? $contactPhone : ($contactPhone ?: $address?->receiver_phone),
            'province' => $address?->province,
            'city' => $address?->city,
            'district' => $address?->district,
            'detail_address' => $fullAddress ?: null,
            'full_address' => $fullAddress ?: null,
        ];
        $payload['customer_snapshot'] = [
            'id' => $customer->id,
            'customer_code' => $customer->customer_code,
            'name' => $customer->customer_name,
            'customer_kind' => $customer->customer_kind,
            'source_platform' => $contextOnly ? null : $customer->source_platform,
            // 本单买家ID记在订单快照里；客户主档不再被订单覆盖。
            'platform_buyer_id' => trim((string) ($payload['platform_buyer_id'] ?? '')) ?: ($contextOnly ? null : $customer->platform_buyer_id),
            'contact' => [
                'id' => $contact?->id,
                'name' => $contactName ?: null,
                'phone' => $contactPhone ?: null,
            ],
            'address' => $payload['shipping_address_snapshot'],
        ];

        return $payload;
    }

    public function lock(array $payload, ?SalesOrder $current = null, ?object $actor = null): array
    {
        // 约定定金不是订单表字段，只随付款资金策略快照保存，先从表头载荷中取出。
        $agreedDeposit = SalesOrderFundingGateService::normalizeAgreedDeposit($payload['agreed_deposit_amount'] ?? null);
        unset($payload['agreed_deposit_amount']);
        $payload = $this->lockCustomer($payload, $current, $actor);

        $channel = !empty($payload['sales_channel_id'])
            ? SalesChannel::query()->where('status', 'enabled')->findOrFail($payload['sales_channel_id'])
            : ($current?->salesChannel ?? SalesChannel::query()->where('status', 'enabled')->where('is_default', true)->orderBy('sort')->firstOrFail());
        $policy = !empty($payload['funding_policy_id'])
            ? SalesFundingPolicy::query()->where('status', 'enabled')->findOrFail($payload['funding_policy_id'])
            : SalesFundingPolicy::query()
                ->where('status', 'enabled')
                ->where('policy_type', 'full_prepay')
                ->orderByRaw('CASE WHEN policy_code = ? THEN 0 ELSE 1 END', ['FULL_PREPAY'])
                ->orderBy('id')
                ->firstOrFail();
        $paymentMethodValue = $payload['payment_method_id'] ?? $payload['pay_type'] ?? null;
        abort_if(blank($paymentMethodValue), 422, '请选择正式付款方式');
        $paymentMethod = $this->paymentMethods->resolveForSales($paymentMethodValue);
        $channelFields = $this->channelFields($channel, $payload['external_order_no'] ?? $current?->external_order_no);
        $channelFields['transaction_mode'] = $payload['transaction_mode'] ?? $current?->transaction_mode ?? $channelFields['transaction_mode'];
        $paymentFields = app(SalesTradePlatformService::class)->orderPaymentFields($payload, $current);
        $payload = array_replace($payload, $channelFields, $paymentFields);
        $payload['channel_ordered_at'] = $payload['channel_ordered_at'] ?? $payload['order_time'] ?? now();
        $payload['funding_policy_id'] = $policy->id;
        $payload['funding_policy_snapshot'] = self::buildFundingTermsSnapshot($policy);
        if ($agreedDeposit !== null && SalesOrderFundingGateService::supportsAgreedDeposit($policy->policy_type)) {
            $payload['funding_policy_snapshot']['agreed_deposit_amount'] = $agreedDeposit;
        }
        $payload['payment_method_id'] = $paymentMethod->id;
        $payload['payment_method_snapshot'] = $this->paymentMethods->snapshot($paymentMethod);
        // pay_type is retained as the compact display/search field, but its
        // value is now the stable code from the same formal master used by finance.
        $payload['pay_type'] = $paymentMethod->method_code;
        $payload['payment_terms_snapshot'] = is_array($payload['payment_terms_snapshot'] ?? null)
            ? $payload['payment_terms_snapshot']
            : ['policy_code' => $policy->policy_code, 'policy_name' => $policy->policy_name];

        $carrierId = $payload['default_carrier_id'] ?? $payload['carrier_id'] ?? null;
        $carrier = $carrierId
            ? DB::table('erp_sales_order_deliveries')->where('legacy_id', $carrierId)->where('enabled', true)->first()
            : null;
        $payload['carrier_id'] = $carrierId;
        $payload['default_carrier_id'] = $carrierId;
        $payload['default_carrier_name_snapshot'] = $carrier?->name
            ?: data_get($payload, 'shipping_snapshot.default_carrier_name');
        $payload['shipping_snapshot'] = array_merge(
            is_array($payload['shipping_snapshot'] ?? null) ? $payload['shipping_snapshot'] : [],
            [
                'default_carrier_id' => $carrierId,
                'default_carrier_name' => $payload['default_carrier_name_snapshot'],
            ]
        );

        return $payload;
    }

    public function channelFields(SalesChannel $channel, ?string $externalOrderNo): array
    {
        $number = trim((string) $externalOrderNo);

        return [
            'sales_channel_id' => $channel->id,
            'sales_channel_code_snapshot' => $channel->channel_code,
            'sales_channel_name_snapshot' => $channel->channel_name,
            'channel_type_snapshot' => $channel->channel_type,
            'transaction_mode' => $channel->transaction_mode,
            'external_order_no' => $number === '' ? null : $number,
        ];
    }

    /** Freeze the currently selected master records again at formal confirmation. */
    public function freezeFinancialTermsForConfirmation(SalesOrder $order): SalesOrder
    {
        $updates = [];
        if ($order->payment_method_id) {
            $method = $this->paymentMethods->resolveForSales((int) $order->payment_method_id);
            $updates['payment_method_snapshot'] = $this->paymentMethods->snapshot($method);
            $updates['pay_type'] = $method->method_code;
        }
        if ($order->funding_policy_id) {
            $policy = SalesFundingPolicy::query()->where('status', 'enabled')->findOrFail($order->funding_policy_id);
            $updates['funding_policy_snapshot'] = self::buildFundingTermsSnapshot($policy, (string) ($order->final_receivable_amount ?: $order->total_amount));
            // 正式确认重新冻结付款条件时，保留销售已与客户约定的定金，不被默认比例覆盖。
            $agreedDeposit = data_get($order->funding_policy_snapshot, 'agreed_deposit_amount');
            if ($agreedDeposit !== null && $agreedDeposit !== '' && SalesOrderFundingGateService::supportsAgreedDeposit($policy->policy_type)) {
                $updates['funding_policy_snapshot']['agreed_deposit_amount'] = Money::normalize((string) $agreedDeposit);
            }
            $updates['payment_terms_snapshot'] = $updates['funding_policy_snapshot'];
        }
        if ($updates !== []) $order->update($updates);
        // 无负责销售的客户在首个有效订单确认时自动归属该订单销售（用户确认的“谁先用归谁”）。
        if ($order->customer_id) {
            app(\App\Services\Erp\Crm\CrmCustomerApplicationService::class)
                ->claimIfUnowned((int) $order->customer_id, $order->sales_user_legacy_id ? (int) $order->sales_user_legacy_id : null, '有效订单确认');
        }
        return $order->fresh();
    }

    /** 草稿仅记录条款；确认与改单传入应收后冻结金额和时间，定金仍由各入口保留。 */
    public static function buildFundingTermsSnapshot(SalesFundingPolicy $policy, ?string $receivableAmount = null): array
    {
        $snapshot = [
            'id' => $policy->id,
            'policy_code' => $policy->policy_code,
            'policy_name' => $policy->policy_name,
            'policy_type' => $policy->policy_type,
            'production_threshold_type' => $policy->production_threshold_type,
            'production_threshold_value' => (string) $policy->production_threshold_value,
            'shipment_requires_full_payment' => (bool) $policy->shipment_requires_full_payment,
        ];
        if ($receivableAmount !== null) $snapshot += ['receivable_amount' => $receivableAmount, 'frozen_at' => now()->toISOString()];
        return $snapshot;
    }

    private function contact(SalesCustomer $customer, ?int $id): ?SalesCustomerContact
    {
        if ($id) {
            return SalesCustomerContact::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'enabled')
                ->lockForUpdate()
                ->findOrFail($id);
        }

        return $customer->contacts()->where('status', 'enabled')->orderByDesc('is_default')->first();
    }

    private function address(SalesCustomer $customer, ?int $id): ?SalesCustomerAddress
    {
        if ($id) {
            return SalesCustomerAddress::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'enabled')
                ->lockForUpdate()
                ->findOrFail($id);
        }

        return $customer->addresses()->where('status', 'enabled')->orderByDesc('is_default')->first();
    }
}
