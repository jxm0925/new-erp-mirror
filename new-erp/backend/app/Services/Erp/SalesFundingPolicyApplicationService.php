<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\SalesFundingPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SalesFundingPolicyApplicationService
{
    public function create(array $payload, ?int $operatorId): SalesFundingPolicy
    {
        return DB::transaction(function () use ($payload, $operatorId): SalesFundingPolicy {
            $default = $this->lockDefault();
            $payload = $this->normalize($payload);
            $this->applyDefault($payload, null, $default, $operatorId);
            return SalesFundingPolicy::create([
                ...$payload,
                'policy_code' => strtoupper(trim((string) $payload['policy_code'])),
                'created_by' => $operatorId,
                'updated_by' => $operatorId,
            ])->fresh();
        }, 5);
    }

    public function update(int $id, array $payload, ?int $operatorId): SalesFundingPolicy
    {
        return DB::transaction(function () use ($id, $payload, $operatorId): SalesFundingPolicy {
            $default = $this->lockDefault();
            $policy = SalesFundingPolicy::query()->lockForUpdate()->findOrFail($id);
            $expected = (int) ($payload['expected_version'] ?? 0);
            unset($payload['expected_version'], $payload['policy_code']);
            if ($expected !== (int) $policy->business_version) {
                throw ValidationException::withMessages(['expected_version' => '付款策略已被其他人修改，请刷新后重试。']);
            }
            $payload['status'] ??= $policy->status;
            if (($payload['policy_type'] ?? null) === 'full_prepay') {
                $payload['shipment_requires_full_payment'] ??= true;
            }
            $payload = $this->normalize([...$policy->only($policy->getFillable()), ...$payload]);
            unset($payload['policy_code'], $payload['created_by'], $payload['business_version']);
            $this->applyDefault($payload, $policy, $default, $operatorId);
            $policy->update([
                ...$payload,
                'updated_by' => $operatorId,
                'business_version' => $policy->business_version + 1,
            ]);
            return $policy->fresh();
        }, 5);
    }

    public function setStatus(int $id, string $status, int $expectedVersion, ?int $operatorId): SalesFundingPolicy
    {
        return $this->update($id, ['status' => $status, 'expected_version' => $expectedVersion], $operatorId);
    }

    private function lockDefault(): ?SalesFundingPolicy
    {
        // 所有写入口先锁同一默认行，再锁目标行，避免两个管理员并发改默认时互相覆盖。
        return SalesFundingPolicy::query()->where('is_default', true)->where('status', 'enabled')
            ->orderBy('id')->lockForUpdate()->first();
    }

    private function applyDefault(array &$payload, ?SalesFundingPolicy $policy, ?SalesFundingPolicy $default, ?int $operatorId): void
    {
        $payload['status'] ??= 'enabled';
        $enabled = $payload['status'] === 'enabled';
        $payload['is_default'] = (bool) ($payload['is_default'] ?? false) || (!$default && $enabled);
        if ($default && $default->is($policy) && (!$enabled || !$payload['is_default'])) {
            throw ValidationException::withMessages([
                'is_default' => $enabled ? '请先将其他启用中的付款条件设为默认。' : '请先将其他启用中的付款条件设为默认后再停用。',
            ]);
        }
        if (!$payload['is_default']) return;
        if (!$enabled) throw ValidationException::withMessages(['is_default' => '仅启用中的付款条件可以设为默认。']);

        // 旧默认也发生了业务变更，旧表单不能在下次保存时悄悄抢回默认。
        SalesFundingPolicy::query()->where('is_default', true)
            ->when($policy, fn ($query) => $query->whereKeyNot($policy->id))
            ->update(['is_default' => false, 'updated_by' => $operatorId, 'business_version' => DB::raw('business_version + 1')]);
    }

    private function normalize(array $payload): array
    {
        $type = (string) ($payload['policy_type'] ?? '');
        if (! in_array($type, ['full_prepay', 'deposit_production', 'installment_contract', 'custom_threshold'], true)) {
            throw ValidationException::withMessages(['policy_type' => '付款策略类型无效。']);
        }
        $payload['shipment_requires_full_payment'] = (bool) ($payload['shipment_requires_full_payment'] ?? true);
        if ($type === 'full_prepay') {
            if (!$payload['shipment_requires_full_payment']) {
                throw ValidationException::withMessages(['shipment_requires_full_payment' => '全额预付必须在发货前收齐全款。']);
            }
            $payload['production_threshold_type'] = 'ratio';
            $payload['production_threshold_value'] = '1';
        } else {
            $thresholdType = (string) ($payload['production_threshold_type'] ?? '');
            try {
                $threshold = Money::normalize((string) ($payload['production_threshold_value'] ?? ''), 6);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['production_threshold_value' => '生产资金门槛必须是有效数字。']);
            }
            if ($thresholdType === 'ratio') {
                if (bccomp($threshold, '0', 6) < 0 || bccomp($threshold, '1', 6) > 0) {
                    throw ValidationException::withMessages(['production_threshold_value' => '比例门槛必须在 0 到 1 之间。']);
                }
            } elseif ($thresholdType === 'amount') {
                if (bccomp($threshold, '0', 6) < 0) {
                    throw ValidationException::withMessages(['production_threshold_value' => '金额门槛不能小于 0。']);
                }
            } else {
                throw ValidationException::withMessages(['production_threshold_type' => '生产门槛只能按金额或比例配置。']);
            }
            $payload['production_threshold_value'] = $threshold;
        }
        return $payload;
    }
}
