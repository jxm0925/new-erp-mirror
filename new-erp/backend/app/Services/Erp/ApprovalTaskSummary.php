<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;

final class ApprovalTaskSummary
{
    /** 只取当前页各原单最新任务及所在节点，不向业务列表暴露审批快照或人员明细。 */
    public static function forBusinessIds(string $objectCode, iterable $ids): array
    {
        $rows = [];
        foreach ($ids as $id) {
            if ((int) $id > 0) {
                $rows[(int) $id] = ['approval_task_id' => null, 'approval_task_status' => null, 'approval_task' => null];
            }
        }
        if (!$rows) return [];

        $latest = DB::table('erp_approval_tasks')
            ->where('business_object_code', $objectCode)->whereIn('business_id', array_keys($rows))
            ->groupBy('business_id')->selectRaw('MAX(id) as task_id');
        $tasks = DB::table('erp_approval_tasks as t')
            ->joinSub($latest, 'latest', 'latest.task_id', '=', 't.id')
            ->leftJoin('erp_approval_task_nodes as n', function ($join) {
                $join->on('n.approval_task_id', '=', 't.id')->on('n.node_order', '=', 't.current_node_order');
            })
            ->get(['t.business_id', 't.id', 't.task_no', 't.task_status', 'n.node_name as current_node_name']);
        foreach ($tasks as $task) {
            $rows[(int) $task->business_id] = [
                'approval_task_id' => (int) $task->id,
                'approval_task_status' => $task->task_status,
                'approval_task' => [
                    'id' => (int) $task->id, 'task_no' => $task->task_no,
                    'task_status' => $task->task_status, 'current_node_name' => $task->current_node_name,
                ],
            ];
        }
        return $rows;
    }
}
