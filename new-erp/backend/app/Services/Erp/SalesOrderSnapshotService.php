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
use Illuminate\Validation\ValidationException;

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
        $structured = array_key_exists('shipping_region_id', $payload) || array_key_exists('shipping_detail_address', $payload);
        $existingRegionId = $current?->shipping_address_snapshot['region_id'] ?? null;
        $shipping = null;
        if ($structured) {
            // 先按地区字典生成权威地址，确保新客户查重与最终订单使用同一份地址。
            $shipping = $this->customerDetails->shippingAddress(
                $payload['shipping_region_id'] ?? null, (string) ($payload['shipping_detail_address'] ?? ''), $enteredAddress, $existingRegionId
            );
            $enteredAddress = (string) $shipping['full_address'];
        }
        if ($structured || $addressSupplied) {
            $payload['address'] = $payload['full_address'] = $enteredAddress === '' ? null : $enteredAddress;
        }
        // 已有关联在 guardOrderUpdate 校验后会从载荷移除，编辑草稿时以正式商机关联为准。
        $receiverOnly = !empty($payload['opportunity_id']) || ($current && $current->crmOpportunityOrder()->exists());
        $canSyncAddress = false;
        $customer = app(\App\Services\Erp\Crm\CrmOrderCustomerResolver::class)
            ->resolve($payload, $current?->customer_id, $actor, $receiverOnly, $canSyncAddress);
        unset($payload['shipping_region_id'], $payload['shipping_detail_address']);
        abort_if($customer->status === 'blacklisted', 422, '该客户已在黑名单，不能创建销售订单');

        $sameCustomer = $current && (int) $current->customer_id === (int) $customer->id;
        $contextOnly = $actor && ($sameCustomer || !empty($payload['opportunity_id']))
            && app(CrmCustomerAccessService::class)->relation($customer, $actor) === null;
        $address = null;
        $addressId = null;
        if ($sameCustomer && $contextOnly) {
            // 协作旧单只允许引用原快照，绝不读取当前客户地址簿，即使提交了原地址 ID。
            foreach (['customer_contact_id', 'customer_address_id'] as $field) {
                abort_if(!empty($payload[$field]) && (int) $payload[$field] !== (int) $current->{$field}, 403, '无权读取该客户的其他联系人或地址，请先申请客户协作。');
                if (!array_key_exists($field, $payload)) $payload[$field] = $current->{$field};
            }
            $contactName = trim((string) ($payload['contact_name'] ?? $current->contact_name_snapshot ?? $current->contact_name));
            $contactPhone = $phoneSupplied ? $payload['customer_phone']
                : trim((string) ($payload['contact_phone'] ?? $current->contact_phone_snapshot ?? $current->contact_phone));
            $name = $current->customer_name_snapshot ?: $current->customer_name;
            $customerSnapshot = (array) $current->customer_snapshot;
            $buyer = $payload['platform_buyer_id'] ?? $current->platform_buyer_id;
        } else {
            $contact = $receiverOnly && empty($payload['customer_contact_id']) ? null : $this->contact($customer, $payload['customer_contact_id'] ?? null);
            // 明确填写了新地址或清空时不能再回落到客户的默认地址。
            $useDefault = !$structured && !$addressSupplied && !$receiverOnly && !$sameCustomer;
            if (!$contextOnly && (!empty($payload['customer_address_id']) || $useDefault)) {
                $address = $this->address($customer, $payload['customer_address_id'] ?? null);
            }
            $selected = !empty($payload['customer_address_id']) ? $address : null;
            $contactName = trim((string) ($payload['contact_name'] ?? ''))
                ?: ($selected?->receiver_name ?: $contact?->contact_name ?: ($contextOnly ? null : $customer->contact_name));
            $contactPhone = $phoneSupplied ? $payload['customer_phone'] : (trim((string) ($payload['contact_phone'] ?? ''))
                ?: ($selected?->receiver_phone ?: $contact?->mobile ?: $contact?->phone ?: ($contextOnly ? null : $customer->contact_phone)));
            $payload['customer_contact_id'] = $contact?->id;
            $name = $customer->customer_name;
            $customerSnapshot = [
                'customer_code' => $customer->customer_code,
                'customer_kind' => $customer->customer_kind,
                'source_platform' => $contextOnly ? null : $customer->source_platform,
            ];
            $buyer = trim((string) ($payload['platform_buyer_id'] ?? '')) ?: ($contextOnly ? null : $customer->platform_buyer_id);
        }

        $receiver = $contactName ?: $address?->receiver_name;
        $phone = $phoneSupplied ? $contactPhone : ($contactPhone ?: $address?->receiver_phone);
        $useAddressRecord = $address && !$structured && (!$addressSupplied || $enteredAddress === trim((string) $address->full_address));
        if ($useAddressRecord) {
            // 仅指定地址簿 ID 时直接取该客户的启用记录，保留街道门牌与完整地址的区别。
            if ($address->region_id) {
                $this->customerDetails->shippingAddress((int) $address->region_id, (string) $address->detail_address, existingRegionId: $existingRegionId);
            }
            $shipping = $address->only(['region_id', 'country', 'province', 'city', 'district', 'detail_address', 'full_address']);
            // 历史纯文本记录的 detail_address 常是完整地址，补选地区后不能重复拼接。
            if (!$address->region_id) {
                $shipping['full_address'] = $address->full_address ?: $address->detail_address;
                $shipping['detail_address'] = null;
            }
            $addressId = $address->id;
        } elseif ($sameCustomer && !$address && (!$addressSupplied || $enteredAddress === trim((string) $current->full_address))) {
            $previous = (array) $current->shipping_address_snapshot;
            if (!$structured) {
                $shipping = $previous;
                if (!array_key_exists('region_id', $previous)) $shipping['detail_address'] = null;
                $addressId = array_key_exists('customer_address_id', $payload) ? $payload['customer_address_id'] : $current->customer_address_id;
            } elseif ($contextOnly && (int) ($previous['region_id'] ?? 0) === (int) $shipping['region_id']
                && ($previous['detail_address'] ?? null) === $shipping['detail_address']
                && ($previous['receiver_name'] ?? null) === $receiver && ($previous['receiver_phone'] ?? null) === $phone) {
                $addressId = $payload['customer_address_id'];
            }
        }
        // 只换收件人也会形成不同的地址，不能继续挂在原收件人的记录上。
        $receiverSupplied = $phoneSupplied || isset($payload['contact_phone']) || filled($payload['contact_name'] ?? null);
        if ($structured || ($useAddressRecord && !empty($payload['customer_address_id']) && $address->region_id && $receiverSupplied)) {
            $regionId = (int) $shipping['region_id'];
            $detail = (string) $shipping['detail_address'];
            if ($regionId && $detail !== '') {
                $receiver = $receiver ?: $name;
                if ($address && $this->customerDetails->matchesAddress($address, $regionId, $detail, $receiver, $phone)) {
                    $addressId = $address->id;
                } elseif ($canSyncAddress) {
                    $addressId = $this->customerDetails->syncAddress($customer, $regionId, $detail, $receiver, $phone, $actor, $existingRegionId)->id;
                } elseif ($address) {
                    $addressId = null;
                }
            } elseif ($address && !$regionId && !$address->region_id && $enteredAddress === trim((string) $address->full_address)) {
                $addressId = $address->id;
            }
        }
        if (!$structured) {
            $fallback = $sameCustomer ? $current->full_address : ($contextOnly ? null : $customer->full_address);
            $shipping = ($shipping ?? []) + $this->customerDetails->shippingAddress(null, '', $addressSupplied ? $enteredAddress : $fallback);
        }
        $shipping['address_id'] = $payload['customer_address_id'] = $addressId;
        $shipping['receiver_name'] = $receiver ?: null;
        $shipping['receiver_phone'] = $phone ?: null;
        $payload['address'] = $payload['full_address'] = $shipping['full_address'];
        $payload['customer_name'] = $payload['customer_name_snapshot'] = $name;
        $payload['contact_name'] = $payload['contact_name_snapshot'] = $contactName ?: null;
        $payload['customer_phone'] = $payload['contact_phone'] = $payload['contact_phone_snapshot'] = $contactPhone ?: null;
        $payload['shipping_address_snapshot'] = $shipping;
        $payload['customer_snapshot'] = array_replace($customerSnapshot, [
            'id' => $customer->id, 'name' => $name, 'platform_buyer_id' => $buyer,
            'contact' => ['id' => $payload['customer_contact_id'], 'name' => $contactName ?: null, 'phone' => $contactPhone ?: null],
            'address' => $shipping,
        ]);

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
        // 仅缺少原条款时回退到全局默认，避免保存旧草稿时因默认切换而意外授信。
        $policyId = $payload['funding_policy_id'] ?? $current?->funding_policy_id;
        $policy = SalesFundingPolicy::query()->where('status', 'enabled')
            ->when($policyId, fn ($query) => $query->whereKey($policyId))
            ->orderByDesc('is_default')->orderBy('id')->sharedLock()->first();
        if (!$policy) throw ValidationException::withMessages(['funding_policy_id' => '请先选择启用中的付款条件。']);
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
            $policy = SalesFundingPolicy::query()->where('status', 'enabled')->sharedLock()->find($order->funding_policy_id);
            if (!$policy) throw ValidationException::withMessages(['funding_policy_id' => '付款条件已停用，请重新选择后确认。']);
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
            $address = SalesCustomerAddress::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'enabled')
                ->lockForUpdate()
                ->find($id);
            if (!$address) throw ValidationException::withMessages(['customer_address_id' => '所选收货地址不可用，请重新选择该客户的启用地址。']);
            return $address;
        }

        return $customer->addresses()->where('status', 'enabled')->orderByDesc('is_default')->first();
    }
}
