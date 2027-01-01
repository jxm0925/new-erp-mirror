<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesCustomer;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use App\Services\Erp\SalesCustomerOrderDetailsService;
use Illuminate\Support\Facades\DB;

final class OrderChangeCrmHandler
{
    public function validateCustomerIdentity(SalesOrder $order, array $header, bool $bind = false, ?object $actor = null): void
    {
        $changed = false;
        foreach (['customer_id', 'platform', 'platform_buyer_id'] as $field) {
            if (array_key_exists($field, $header) && trim((string) $header[$field]) !== trim((string) $order->getAttribute($field))) $changed = true;
        }
        if (!$changed) return;
        $customerId = (int) ($header['customer_id'] ?? $order->customer_id);
        $platform = (int) ($header['platform'] ?? $order->platform);
        $buyerId = trim((string) (array_key_exists('platform_buyer_id', $header) ? $header['platform_buyer_id'] : $order->platform_buyer_id));
        $identities = app(\App\Services\Erp\Crm\CrmPlatformIdentityService::class);
        $resolved = $identities->assertCustomer($customerId, $platform ?: null, $buyerId, $bind);
        // 预览只检查，审批生效时重新加锁检查并登记；回滚订单时身份一并回滚。
        if ($bind && $resolved['key']) {
            $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($customerId);
            abort_if(in_array($customer->status, ['disabled', 'blacklisted'], true), 422, '该客户已停用或在黑名单，不能登记订单平台身份。');
            if ($actor && app(\App\Services\Erp\Crm\CrmCustomerAccessService::class)->abilities($customer, $actor)['bind_identity']) {
                $identities->bind($customer, $platform, $buyerId, 'order', $actor, '订单变更生效时登记');
            }
        }
    }

    public function syncCustomerSnapshot(SalesOrder $order, OrderChangeExecutionPlan $plan): bool
    {
        if (array_intersect($plan->changedHeaders, ['customer_id', 'customer_name', 'customer_contact_id', 'customer_address_id', 'contact_name', 'contact_phone', 'full_address', 'address', 'customer_kind', 'platform_buyer_id'])) {
            $addressText = array_key_exists('full_address', $plan->candidate['header']) ? $order->full_address
                : (array_key_exists('address', $plan->candidate['header']) ? $order->address : $order->full_address);
            $address = (array) $order->shipping_address_snapshot;
            $addressId = $order->customer_address_id;
            $addressChanged = array_intersect($plan->changedHeaders, ['full_address', 'address', 'customer_address_id', 'customer_id']);
            $shipping = $plan->candidate['shipping_address'] ?? null;
            if ($shipping && ($addressChanged || array_intersect($plan->changedHeaders, ['contact_name', 'contact_phone']))) {
                $address = array_replace($address, $shipping);
                if ($shipping['region_id'] && filled($shipping['detail_address'])) {
                    $addressId = $this->syncShippingAddress($order, $plan->candidate);
                } elseif ($addressChanged) {
                    $addressId = null;
                }
            } elseif (!$shipping && $addressChanged) {
                // 历史候选没有结构化地区，文本变更时清除旧地区；仅改联系人时保留原门牌。
                $address = array_replace($address, app(SalesCustomerOrderDetailsService::class)->shippingAddress(null, '', $addressText));
            }
            $address = array_replace($address, [
                'address_id' => $addressId, 'receiver_name' => $order->contact_name,
                'receiver_phone' => $order->contact_phone, 'full_address' => $addressText,
            ]);
            $order->update([
                'customer_address_id' => $addressId,
                'address' => $addressText, 'full_address' => $addressText,
                'customer_name_snapshot' => $order->customer_name,
                'contact_name_snapshot' => $order->contact_name, 'contact_phone_snapshot' => $order->contact_phone, 'customer_phone' => $order->contact_phone,
                'shipping_address_snapshot' => $address,
                'customer_snapshot' => $this->customerSnapshot($order, $address, in_array('customer_id', $plan->changedHeaders, true)),
            ]);
            return true;
        }
        return false;
    }

    private function syncShippingAddress(SalesOrder $order, array $candidate): ?int
    {
        // 审批生效只能使用原提交人的实时客户权限，不能借用审批人的客户编辑权。
        $submitterId = $candidate['submitted_by_legacy_id'] ?? $candidate['share_actor_id'] ?? null;
        $submitter = DB::table('erp_legacy_admin_users')->where('legacy_id', $submitterId)
            ->whereNull('deleted_at')->whereIn('status', ['normal', 'active'])->first();
        if (!$submitter || !$order->customer_id) return null;
        $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($order->customer_id);
        $abilities = app(CrmCustomerAccessService::class)->abilities($customer, $submitter);
        if (!$abilities['view']) return null;

        $details = app(SalesCustomerOrderDetailsService::class);
        $shipping = $candidate['shipping_address'];
        $receiver = $order->contact_name ?: $customer->customer_name;
        $selected = $order->customer_address_id
            ? $customer->addresses()->where('status', 'enabled')->lockForUpdate()->find($order->customer_address_id) : null;
        if ($selected && $details->matchesAddress($selected, $shipping['region_id'], $shipping['detail_address'], $receiver, $order->contact_phone)) {
            return $selected->id;
        }
        if (!$abilities['edit']) return null;
        return $details->syncAddress($customer, $shipping['region_id'], $shipping['detail_address'],
            $receiver, $order->contact_phone, $submitter, $order->shipping_address_snapshot['region_id'] ?? null)->id;
    }

    private function customerSnapshot(SalesOrder $order, array $address, bool $customerChanged): array
    {
        $snapshot = (array) $order->customer_snapshot;
        if ($customerChanged && ($customer = SalesCustomer::query()->find($order->customer_id))) {
            $snapshot = array_replace($snapshot, [
                'customer_code' => $customer->customer_code,
                'source_platform' => $customer->source_platform,
            ]);
        }
        return array_replace($snapshot, [
            'id' => $order->customer_id, 'name' => $order->customer_name,
            'customer_kind' => $order->customer_kind, 'platform_buyer_id' => $order->platform_buyer_id,
            'contact' => ['id' => $order->customer_contact_id, 'name' => $order->contact_name, 'phone' => $order->contact_phone],
            'address' => $address,
        ]);
    }
}
