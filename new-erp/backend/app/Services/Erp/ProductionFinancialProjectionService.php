<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Services\Erp\Manufacturing\WorkOrderReadAccessService;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use JsonSerializable;

/** Worker execution DTOs never disclose commercial amounts or performance rates. */
final class ProductionFinancialProjectionService
{
    private const PIECE_PRICE_FIELDS = ['fixed_unit_price', 'base_fixed_unit_price', 'total_fixed_unit_price',
        'fixed_unit_price_snapshot', 'picking_fixed_unit_price', 'piece_rate_snapshot'];

    public function canViewPiecePrices(object $user): bool
    {
        $auth = app(AuthContextService::class);
        return WorkOrderReadAccessService::canViewSalesAmounts($auth->isSuperAdmin($user), $auth->permissionCodes($user));
    }

    /** 比例编辑权不包含金额。被脱敏的 null 只能复用同一节点原有的单价，不允许借机改写或删除。 */
    public function preservePiecePrice(array $row, ?array $old): array
    {
        $fixed = ($row['pricing_mode'] ?? null) === 'fixed_piece_rate';
        $wasFixed = ($old['pricing_mode'] ?? null) === 'fixed_piece_rate';
        if (! $fixed && ! $wasFixed) return $row;
        if (! $wasFixed || ! $fixed || isset($row['fixed_unit_price'])
            || (isset($old['performance_mode']) && ($row['performance_mode'] ?? null) !== 'override')) {
            throw new WorkOrderDomainException('permission_denied', '没有金额权限，不能新增、删除或修改固定计件单价。', 403);
        }
        $row['fixed_unit_price'] = $old['fixed_unit_price'];
        return $row;
    }

    /**
     * 模板、BOM、发货明细和跨模块引用的冻结快照都可能携带单价。
     * 只处理包含计件字段的响应，保留空对象、数组形态与原业务键，避免回显 null 被误作零元。
     */
    public function filterPiecePrices(JsonResponse $response, object $user): void
    {
        $json = $response->getContent();
        if (! str_contains($json, 'fixed_unit_price') && ! str_contains($json, 'piece_rate_snapshot')) return;
        if ($this->canViewPiecePrices($user)) return;
        $response->setData($this->withoutPiecePrices($response->getData()));
    }

    private function withoutPiecePrices(mixed $payload, bool $optionMap = false): mixed
    {
        if (is_string($payload) && (str_contains($payload, 'fixed_unit_price') || str_contains($payload, 'piece_rate_snapshot'))) {
            $nested = json_decode($payload);
            if (is_array($nested) || $nested instanceof \stdClass) {
                return json_encode($this->withoutPiecePrices($nested), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
        if (! is_array($payload) && ! $payload instanceof \stdClass) return $payload;
        foreach ($payload as $key => &$value) {
            // 选配编码允许和字段同名，仅保护当前一层的选项名，嵌套对象仍逐层脱敏。
            if (! $optionMap && in_array($key, self::PIECE_PRICE_FIELDS, true)) $value = null;
            elseif (is_array($value) || is_object($value) || is_string($value)) {
                $value = $this->withoutPiecePrices($value, in_array($key, ['resolved_options', 'selected_options'], true));
            }
        }
        unset($value);
        return $payload;
    }

    public function redact(mixed $payload, bool $inventoryAmounts = false, bool $commercialAmounts = false): mixed
    {
        if ($payload instanceof DateTimeInterface) return $payload->format('Y-m-d H:i:s');
        if ($payload instanceof Arrayable) $payload = $payload->toArray();
        elseif ($payload instanceof JsonSerializable) $payload = $payload->jsonSerialize();
        $object = $payload instanceof \stdClass;
        if ($object) $payload = get_object_vars($payload);
        if (! is_array($payload)) return $payload;

        $result = [];
        foreach ($payload as $key => $value) {
            if (in_array($key, self::PIECE_PRICE_FIELDS, true)) {
                $result[$key] = null;
                continue;
            }
            if (is_string($key) && $this->sensitive($key)
                && ! ($inventoryAmounts && app(InventoryAmountVisibilityService::class)->isCostField($key))
                && ! ($commercialAmounts && in_array($key, ['unit_price', 'unit_price_snapshot', 'amount', 'amount_snapshot',
                    'amount_excl_tax', 'amount_incl_tax', 'tax_amount', 'tax_amount_snapshot', 'freight_amount', 'total_amount',
                    'payable_amount', 'settlement_amount', 'line_amount', 'discount_amount', 'discount_rate', 'tax_rate',
                    'receivable_amount', 'final_receivable_amount', 'difference_amount'], true))) continue;
            // Frozen snapshots and command replay responses may contain JSON strings;
            // filtering only the outer DTO would leave their monetary facts readable.
            $decoded = is_string($value) ? json_decode($value) : null;
            $result[$key] = is_array($decoded) || $decoded instanceof \stdClass
                ? json_encode($this->redact($decoded, $inventoryAmounts, $commercialAmounts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $this->redact($value, $inventoryAmounts, $commercialAmounts);
        }
        return $object ? (object) $result : $result;
    }

    /** Compatibility name for explicitly projected worker arrays; permissions do not bypass this boundary. */
    public function sanitize(array $payload, array $permissions = []): array
    {
        return $this->redact($payload);
    }

    private function sensitive(string $key): bool
    {
        $normalized = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key));
        if (in_array($normalized, ['cost_method', 'cost_status', 'cost_status_label', 'cost_source', 'cost_source_type', 'cost_source_id',
            'cost_source_complete', 'cost_collection_complete', 'material_cost_collection_complete', 'cost_allocation_method'], true)) return false;
        return (bool) preg_match('/(^|_)(price|amount|cost|profit|margin|receivable|payable|freight|fee|commission|wage|salary)(_|$)/', $normalized)
            || (bool) preg_match('/(^|_)performance(_|$)/', $normalized)
            || in_array($normalized, ['basis_policy', 'basis_mode', 'basis_snapshot', 'tax_rate', 'discount_rate', 'piece_rate_snapshot'], true)
            || (bool) preg_match('/金额|价格|单价|成本|计提|绩效|工资|运费/', $key);
    }
}
