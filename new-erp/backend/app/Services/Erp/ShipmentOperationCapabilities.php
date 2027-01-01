<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\ShipmentPackingOperation;

final class ShipmentOperationCapabilities
{
    private const TYPES = [
        'supports_inspect_complete' => 'water_test',
        'requires_packaging' => 'packing',
        'is_dispatch_step' => 'loading',
    ];

    private const LABELS = [
        'supports_inspect_complete' => '检验',
        'requires_packaging' => '包装',
        'is_dispatch_step' => '发运/装车',
    ];

    public static function normalize(?array $capabilities, ?string $legacyType = null, ?string $qualityMode = 'none'): array
    {
        // 显式空对象也是自定义作业。只有整组缺失才读旧字段，否则历史类型会重新点亮已关闭的能力。
        $result = [];
        foreach (self::TYPES as $key => $type) {
            $result[$key] = $capabilities === null
                ? ($legacyType === $type || ($key === 'supports_inspect_complete' && $qualityMode === 'required'))
                : in_array($capabilities[$key] ?? false, [true, 1, '1'], true);
        }
        return $result;
    }

    public static function fromRoutingNode(array|object $node): array
    {
        $capabilities = data_get($node, 'parameters.capabilities');
        return self::normalize($capabilities === null ? null : (array) $capabilities,
            data_get($node, 'shipment_operation_type'), data_get($node, 'quality_mode'));
    }

    public static function fromPackingOperation(ShipmentPackingOperation $op): array
    {
        return self::normalize($op->capabilities_snapshot, $op->shipment_operation_type_snapshot, $op->quality_mode_snapshot);
    }

    /** 分页、权限与计数必须在 SQL 中使用和 normalize 相同的缺省逻辑。 */
    public static function whereCapability($query, string $key, bool $enabled = true, string $prefix = '', bool $routing = false)
    {
        $type = self::TYPES[$key] ?? throw new \InvalidArgumentException('未知发货能力。');
        $table = $prefix === '' ? '' : rtrim($prefix, '.').'.';
        $wrap = fn ($column) => $query->getConnection()->getQueryGrammar()->wrap($table.$column);
        $group = $routing ? "JSON_EXTRACT(".$wrap('parameters').", '$.capabilities')" : $wrap('capabilities_snapshot');
        $legacy = $wrap($routing ? 'shipment_operation_type' : 'shipment_operation_type_snapshot').' = ?';
        if ($key === 'supports_inspect_complete') {
            $legacy .= ' OR '.$wrap($routing ? 'quality_mode' : 'quality_mode_snapshot')." = 'required'";
        }
        // 空对象表示主动关闭。按 JSON 原值区分布尔 true 和字符串 "true"，并使缺键可被反向筛选。
        return $query->whereRaw("COALESCE(CASE WHEN $group IS NULL OR JSON_TYPE($group) = 'NULL'
            THEN ($legacy) ELSE CAST(JSON_EXTRACT($group, '$.$key') AS CHAR) IN ('true', '1', '\"1\"') END, 0) = ?",
            [$type, (int) $enabled]);
    }

    /** 仅用于既有阶段备注键，组合工序可以同时承接多个旧阶段的备注。 */
    public static function legacyStageKeys(array|object $source): array
    {
        return array_values(array_intersect_key(self::TYPES, array_filter(self::resolve($source))));
    }

    public static function legacyStageLabels(): array
    {
        return array_combine(self::TYPES, self::LABELS);
    }

    public static function legacyStageKey(string $station): string
    {
        return match ($station) {
            'pack' => self::TYPES['requires_packaging'],
            'dispatch' => self::TYPES['is_dispatch_step'],
            default => $station,
        };
    }

    public static function snapshotAttributes(array $node): array
    {
        // 早期已冻结的包裹路线可能完全没有类型键，当时建作业按打包执行。显式 null 或新能力配置不能套用此兜底。
        $configured = isset($node['parameters']['capabilities']);
        if (! $configured && ! array_key_exists('shipment_operation_type', $node)) {
            $node['shipment_operation_type'] = 'packing';
        }
        $capabilities = self::fromRoutingNode($node);
        return [
            'shipment_operation_type_snapshot' => $configured
                ? self::deriveLegacyType($capabilities, $node['shipment_operation_type'] ?? null) : $node['shipment_operation_type'],
            'capabilities_snapshot' => $capabilities,
        ];
    }

    public static function deriveLegacyType(array $capabilities, ?string $preferred = null): ?string
    {
        $active = array_filter(self::normalize($capabilities));
        if (count($active) !== 1) return 'custom';
        // preferred 仅为兼容调用方保留。单项与旧类型一一对应，冲突时不能用偏好覆盖明确的能力。
        return self::TYPES[array_key_first($active)];
    }

    private static function resolve(array|object $source): array
    {
        if ($source instanceof ShipmentPackingOperation) return self::fromPackingOperation($source);
        if (is_array($source) && ! array_key_exists('parameters', $source) && array_intersect_key($source, self::TYPES)) {
            return self::normalize($source);
        }
        return self::fromRoutingNode($source);
    }

    public static function supportsInspectComplete(array|object $source): bool
    {
        return self::resolve($source)['supports_inspect_complete'];
    }

    public static function requiresPackaging(array|object $source): bool
    {
        return self::resolve($source)['requires_packaging'];
    }

    public static function isDispatchStep(array|object $source): bool
    {
        return self::resolve($source)['is_dispatch_step'];
    }

    public static function summaryLabels(array $capabilities): array
    {
        return array_values(array_intersect_key(self::LABELS, array_filter(self::normalize($capabilities)))) ?: ['自定义发货作业'];
    }
}
