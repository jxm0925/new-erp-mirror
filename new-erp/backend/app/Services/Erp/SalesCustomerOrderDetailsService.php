<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesCustomerAddress;
use App\Models\Erp\SalesCustomerContact;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use App\Services\Erp\Crm\CrmCustomerDedupeService;
use App\Services\Erp\Crm\CrmCustomerLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 建单和改单共用的客户档案读写规则。 */
class SalesCustomerOrderDetailsService
{
    public function addressOptions(SalesCustomer $customer, object $actor): array
    {
        $access = app(CrmCustomerAccessService::class);
        if ($access->relation($customer, $actor) === null) return ['can_sync_address' => false];

        return [
            'can_sync_address' => (bool) $access->abilities($customer, $actor)['edit'],
            'customer_addresses' => $customer->addresses()->where('status', 'enabled')
                ->orderByDesc('is_default')->orderBy('id')->get([
                    'id', 'receiver_name', 'receiver_phone', 'country', 'region_id', 'province', 'city',
                    'district', 'detail_address', 'full_address', 'is_default',
                ])->toArray(),
        ];
    }

    /** 未补录地区时保留旧单原文供参考，不能将整段原文当作已拆出的街道门牌。 */
    public function shippingAddress(
        ?int $regionId, string $detail, ?string $legacyFullAddress = null, ?int $existingRegionId = null,
    ): array {
        $detail = trim($detail);
        if (!$regionId) {
            return [
                'region_id' => null, 'country' => null, 'province' => null, 'city' => null, 'district' => null,
                'detail_address' => $detail === '' ? null : $detail,
                'full_address' => $detail === '' ? (trim((string) $legacyFullAddress) ?: null) : $detail,
            ];
        }
        try {
            $fields = app(CustomerRegionService::class)->address($regionId, $detail, $existingRegionId);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['shipping_region_id' => $exception->getMessage()]);
        }
        return $fields + ['detail_address' => $detail === '' ? null : $detail];
    }

    public function matchesAddress(SalesCustomerAddress $row, int $regionId, string $detail, string $receiver, ?string $phone): bool
    {
        return (int) $row->region_id === $regionId
            && trim((string) $row->detail_address) === trim($detail)
            && trim((string) $row->receiver_name) === trim($receiver)
            && ($row->receiver_phone ?: null) === (trim((string) $phone) ?: null);
    }

    public function syncAddress(
        SalesCustomer $customer, int $regionId, string $detailAddress, string $receiverName,
        ?string $receiverPhone, ?object $actor = null, ?int $existingRegionId = null,
    ): SalesCustomerAddress {
        return DB::transaction(function () use ($customer, $regionId, $detailAddress, $receiverName, $receiverPhone, $actor, $existingRegionId) {
            // 先锁主档再查地址，即使两单同时给无地址的客户建首条地址，也只能产生一条默认记录。
            $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($customer->id);
            $detail = trim($detailAddress);
            $fields = app(CustomerRegionService::class)->address($regionId, $detail, $existingRegionId);
            $receiver = $this->receiverName($customer, $receiverName);
            $phone = trim((string) $receiverPhone) ?: null;
            $addresses = $customer->addresses()->where('status', 'enabled')
                ->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->get();
            $existing = $addresses->first(fn (SalesCustomerAddress $row) =>
                $this->matchesAddress($row, $regionId, $detail, $receiver, $phone));
            if ($existing) return $existing;

            $default = $addresses->firstWhere('is_default', true);
            $makeDefault = !$default?->region_id;
            $before = $customer->only(['crm_version', 'region_id', 'full_address']) + ['default_address_id' => $default?->id];
            $changes = ['crm_version' => $customer->crm_version + 1];
            if ($makeDefault) {
                $customer->addresses()->where('is_default', true)->update(['is_default' => false]);
                $changes += [
                    'region_id' => $regionId, 'province' => $fields['province'], 'city' => $fields['city'],
                    'district' => $fields['district'], 'full_address' => $fields['full_address'],
                    'dedupe_address_key' => CrmCustomerDedupeService::dedupeKey($fields['full_address']),
                ];
            }
            $address = $customer->addresses()->create($fields + [
                'detail_address' => $detail, 'receiver_name' => $receiver, 'receiver_phone' => $phone,
                'is_default' => $makeDefault, 'status' => 'enabled',
            ]);
            $customer->update($changes);
            $after = $customer->only(['crm_version', 'region_id', 'full_address']) + [
                'default_address_id' => $makeDefault ? $address->id : $default->id,
                'address' => $address->only(['id', 'region_id', 'full_address', 'receiver_name', 'receiver_phone', 'is_default']),
            ];
            app(CrmCustomerLogService::class)->write($customer->id, 'edit', '随销售订单同步收货地址', $before, $after, null, $actor);
            return $address;
        });
    }

    public function contact(SalesCustomer $customer, string $name, ?string $phone): ?SalesCustomerContact
    {
        if ($name === '' && $phone === null) return null;
        $name = $this->receiverName($customer, $name);
        $this->lockCustomer($customer);
        $contact = $customer->contacts()->where('status', 'enabled')->where('contact_name', $name)
            ->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->get()
            ->first(fn (SalesCustomerContact $row) => $row->contact_name === $name
                && ($row->mobile ?: $row->phone ?: null) === $phone);
        if ($contact) return $contact;

        $customer->contacts()->where('is_default', true)->update(['is_default' => false]);
        $contact = $customer->contacts()->create([
            'contact_name' => $name, 'mobile' => $phone, 'is_default' => true, 'status' => 'enabled',
        ]);
        $customer->update(['contact_name' => $name, 'contact_phone' => $phone]);
        return $contact;
    }

    public function address(
        SalesCustomer $customer, string $fullAddress, string $receiverName, ?string $receiverPhone, ?string $addressKey,
    ): ?SalesCustomerAddress {
        if ($fullAddress === '') return null;
        $receiverName = $this->receiverName($customer, $receiverName);
        $this->lockCustomer($customer);
        $address = $customer->addresses()->where('status', 'enabled')->where('full_address', $fullAddress)
            ->where('receiver_name', $receiverName)->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->get()
            ->first(fn (SalesCustomerAddress $row) => $row->full_address === $fullAddress
                && $row->receiver_name === $receiverName && ($row->receiver_phone ?: null) === $receiverPhone);
        if ($address) return $address;

        $customer->addresses()->where('is_default', true)->update(['is_default' => false]);
        // 订单上的自由文本不能替换原地址的地区关联。
        $address = $customer->addresses()->create([
            'receiver_name' => $receiverName, 'receiver_phone' => $receiverPhone,
            'detail_address' => $fullAddress, 'full_address' => $fullAddress,
            'is_default' => true, 'status' => 'enabled',
        ]);
        $customer->update([
            'full_address' => $fullAddress, 'dedupe_address_key' => $addressKey,
            'province' => null, 'city' => null, 'district' => null,
        ]);
        return $address;
    }

    private function receiverName(SalesCustomer $customer, string $name): string
    {
        // 客户名称上限 160 字，联系人和收货人只有 80 字，不能静默截断导致后续去重失败。
        $receiver = trim($name) ?: $customer->customer_name;
        if (mb_strlen($receiver) > 80) {
            throw ValidationException::withMessages(['contact_name' => '客户名称超过80字，请单独填写收货联系人。']);
        }
        return $receiver;
    }

    private function lockCustomer(SalesCustomer $customer): void
    {
        SalesCustomer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail(['id']);
    }
}
