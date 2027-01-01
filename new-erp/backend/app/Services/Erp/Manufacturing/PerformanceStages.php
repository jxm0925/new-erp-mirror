<?php

namespace App\Services\Erp\Manufacturing;

use Illuminate\Support\Facades\DB;

/** 统计维度只读取阶段，不参与原工时、提成池或分摊的计算。 */
final class PerformanceStages
{
    private ?array $catalog = null;

    private function catalog(): array
    {
        // 历史工时可能引用已停用阶段，不能只取启用项。
        return $this->catalog ??= DB::table('erp_production_stages')->orderBy('sort')->orderBy('id')
            ->get(['id', 'code', 'name', 'execution_context'])->keyBy('id')->all();
    }

    public function options(): array
    {
        $rows = [];
        foreach ($this->catalog() as $stage) {
            $rows[] = ['id' => (int) $stage->id, 'production_stage_id' => (int) $stage->id,
                'stage_code' => $stage->code, 'stage_name' => $stage->name, 'execution_context' => $stage->execution_context];
        }
        // 缺省参数表示全部。0 专指无阶段来源，不能把拣配并入任一发货阶段。
        $rows[] = ['id' => 0, 'production_stage_id' => 0, 'stage_code' => null, 'stage_name' => '未归类/其他', 'execution_context' => null];
        return $rows;
    }

    public function fields(?object $op, string $context = 'production'): array
    {
        $id = (int) ($op->production_stage_id ?? 0);
        $stage = $this->catalog()[$id] ?? null;
        return [
            'production_stage_id' => $id ?: null,
            'stage_code' => ($op->stage_code_snapshot ?? null) ?: ($stage->code ?? null),
            'stage_name' => ($op->stage_name_snapshot ?? null) ?: (($op->stage_name ?? null) ?: ($stage->name ?? '未归类/其他')),
            'execution_context' => $op->execution_context ?? $context,
        ];
    }

    public static function matches(array $fields, ?int $stageId): bool
    {
        return $stageId === null || (int) $fields['production_stage_id'] === $stageId;
    }

    /** 兼容一张工单一行，跨阶段的工单保留逐道明细，不把同一台产出重复计入汇总。 */
    public static function row(array $details): array
    {
        $single = count(array_unique(array_column($details, 'production_stage_id'))) === 1;
        return ['operation_details' => array_values($details),
            'production_stage_id' => $single ? $details[0]['production_stage_id'] : null,
            'stage_code' => $single ? $details[0]['stage_code'] : null,
            'stage_name' => implode('、', array_unique(array_column($details, 'stage_name'))),
            'execution_context' => $details[0]['execution_context'] ?? null];
    }
}
