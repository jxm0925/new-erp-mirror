<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\PaymentRequestWriter;
use Illuminate\Support\Collection;

final class DingTalkPaymentFlow
{
    private const ACTIONS = [
        'START_PROCESS_INSTANCE' => '发起申请', 'EXECUTE_TASK_NORMAL' => '审批处理',
        'EXECUTE_TASK_AGENT' => '代理审批', 'APPEND_TASK_BEFORE' => '前加签',
        'APPEND_TASK_AFTER' => '后加签', 'REDIRECT_TASK' => '转交审批',
        'ADD_REMARK' => '添加评论', 'PROCESS_CC' => '抄送', 'TERMINATE_PROCESS_INSTANCE' => '撤销/终止',
    ];

    public static function parse(array $detail): array
    {
        $records = array_filter((array) ($detail['operationRecords'] ?? []), 'is_array');
        $tasks = array_filter((array) ($detail['tasks'] ?? []), 'is_array');
        $steps = [];
        if (!in_array('START_PROCESS_INSTANCE', array_column($records, 'type'), true) && !empty($detail['originatorUserId'])) {
            $steps[] = self::step([
                'type' => 'START_PROCESS_INSTANCE', 'userId' => $detail['originatorUserId'], 'date' => $detail['createTime'] ?? null,
            ]);
        }
        foreach ($records as $record) {
            // 同一步通常同时出现在两个列表。优先采用带意见的操作记录，每个任务至多匹配一次，避免加签或重复审批被合并。
            $task = [];
            $type = strtoupper($record['type'] ?? '');
            if (str_starts_with($type, 'EXECUTE_TASK') || $type === 'REDIRECT_TASK') {
                foreach ($tasks as $index => $candidate) {
                    if ((string) ($record['userId'] ?? '') !== (string) ($candidate['userId'] ?? '')) continue;
                    if (isset($record['activityId'], $candidate['activityId']) && $record['activityId'] !== $candidate['activityId']) continue;
                    $task = $candidate;
                    unset($tasks[$index]);
                    break;
                }
            }
            if ($type === 'START_PROCESS_INSTANCE') {
                $record['date'] ??= $detail['createTime'] ?? null;
                $record['userId'] ??= $detail['originatorUserId'] ?? '';
            }
            $steps[] = self::step($record, $task);
        }
        foreach ($tasks as $task) {
            // 未执行、已取消或未完成的待办不代表实际审批意见。
            if (strtoupper($task['status'] ?? 'COMPLETED') !== 'COMPLETED' || empty($task['finishTime'])) continue;
            $steps[] = self::step(['type' => 'EXECUTE_TASK_NORMAL'], $task);
        }
        usort($steps, static fn ($a, $b) => strcmp($a['operated_at'] ?? '9999', $b['operated_at'] ?? '9999'));
        foreach ($steps as $index => &$step) $step['step_no'] = $index + 1;

        return $steps;
    }

    private static function step(array $record, array $task = []): array
    {
        $type = strtoupper($record['type'] ?? 'UNKNOWN');
        $result = strtoupper($record['result'] ?? $task['result'] ?? 'NONE');
        $label = match ($result) {
            'AGREE' => '同意', 'REFUSE' => '拒绝', 'REDIRECTED' => '已转交',
            'NONE' => match ($type) {
                'START_PROCESS_INSTANCE' => '已提交', 'PROCESS_CC' => '已抄送',
                'ADD_REMARK' => '已评论', 'REDIRECT_TASK' => '已转交',
                'TERMINATE_PROCESS_INSTANCE' => '已终止',
                'APPEND_TASK_BEFORE', 'APPEND_TASK_AFTER' => '已加签',
                default => '',
            },
            default => $result,
        };
        $cc = [];
        $recipients = $record['ccUserIds'] ?? $record['ccUsers'] ?? $record['ccUserId'] ?? [];
        if (is_string($recipients)) $recipients = explode(',', $recipients);
        foreach ((array) $recipients as $recipient) {
            $id = is_array($recipient) ? ($recipient['userId'] ?? $recipient['userid'] ?? '') : $recipient;
            $id = trim((string) $id);
            if ($id !== '') $cc[$id] = ['operator_dingtalk_userid' => $id];
        }
        $finish = DingTalkDateTime::parse($task['finishTime'] ?? null);

        return [
            'action_type' => $type, 'action_label' => self::ACTIONS[$type] ?? $type,
            'result' => $result, 'result_label' => $label,
            'operator_dingtalk_userid' => (string) ($record['userId'] ?? $task['userId'] ?? ''),
            'operated_at' => DingTalkDateTime::parse($record['date'] ?? null) ?? $finish,
            'remark' => DingTalkPaymentForm::text($record['remark'] ?? $task['remark'] ?? ''),
            'cc_users' => array_values($cc),
        ] + ($task ? [
            'task_create_time' => DingTalkDateTime::parse($task['createTime'] ?? null),
            'task_finish_time' => $finish,
        ] : []);
    }

    public static function participantIds(array $steps): array
    {
        $ids = array_column($steps, 'operator_dingtalk_userid');
        foreach ($steps as $step) {
            foreach ($step['cc_users'] as $cc) $ids[] = $cc['operator_dingtalk_userid'];
        }

        return $ids;
    }

    public static function resolve(array $steps, array $directory, Collection $users): array
    {
        $person = static function (array $entry) use ($directory, $users): array {
            $id = $entry['operator_dingtalk_userid'];
            $erp = $users->get($id);
            $name = $erp ? PaymentRequestWriter::name($erp) : null;

            return $entry + [
                'operator_name' => $directory[$id] ?? $name ?? ($id === '' ? '未知成员' : "未知成员($id)"),
                'operator_erp_user_id' => $erp ? (int) $erp->legacy_id : null, 'operator_erp_name' => $name,
            ];
        };
        foreach ($steps as &$step) {
            $step = $person($step);
            $step['cc_users'] = array_map($person, $step['cc_users']);
        }

        return $steps;
    }
}
