<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\ProductionRoutingOperation;

final class OperationStageDisplay
{
    /** 当前路线读阶段关系。工单只按路线节点 ID 补本单冻结值，防止同名或重复工序串用主档的最新能力。 */
    public static function describe(array|object $node, ?array $snapshot = null): array
    {
        $stage = $node instanceof ProductionRoutingOperation ? $node->stage : null;
        $stageId = data_get($node, 'production_stage_id') ?: ($snapshot['production_stage_id'] ?? null);
        $context = data_get($node, 'execution_context') ?: ($snapshot['execution_context'] ?? 'production');
        return [
            'production_stage_id' => $stageId ? (int) $stageId : null,
            'stage_code' => $stage?->code ?? data_get($node, 'stage_code') ?? $snapshot['stage_code'] ?? null,
            'stage_name' => $stage?->name ?? data_get($node, 'stage_name') ?? $snapshot['stage_name'] ?? null,
            'execution_context' => $context,
            'capabilities' => $context === 'shipment' ? ShipmentOperationCapabilities::fromRoutingNode($snapshot ?? $node) : null,
        ];
    }
}
