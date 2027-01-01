<?php

namespace App\Services\Erp\Sales;

/**
 * 订单“生产与发货进度”页的合并时间线。
 *
 * 只把 SalesOrderProgressQueryService 已经查出的工序节点、记录和子工单整理成一条“最新在上”的事件流，
 * 不再访问数据库、不改任何业务事实，因此页面展示口径变化不会影响工单、发货、库存的真实数据。
 * 为什么不直接在 Vue 里拼：次数口径、退回去向、排序都属于业务口径，放在前端会让各页面各算各的。
 */
final class OrderProgressTimeline
{
    private const STAGE_FIELDS = ['stage_key' => true, 'stage_id' => true, 'stage_label' => true, 'stage_sort' => true, 'stage_context' => true];
    private const SUB_STAGE = ['stage_key' => 'sub', 'stage_id' => null, 'stage_label' => '子工单', 'stage_sort' => -20, 'stage_context' => 'sub'];
    private const OPEN = ['pending', 'in_progress', 'rework'];

    public static function stageFields(array $row): array
    {
        return array_intersect_key($row, self::STAGE_FIELDS);
    }

    public static function stages(array $rows): array
    {
        return collect($rows)->unique('stage_key')->sortBy([['stage_sort', 'asc'], ['stage_id', 'asc']])
            ->map(fn ($row) => self::stageFields($row))->values()->all();
    }

    /**
     * @param array $detail 含 production_nodes/shipment_nodes/production_records/shipment_records
     * @param array<int, array> $groups SalesOrderProgressQueryService::subGroups 的结果
     */
    public function attach(array $detail, array $groups): array
    {
        $nodes = [];
        foreach ($groups as $group) {
            // 主单入库后仍保留子单记录，但它们不再是这台设备的待办。
            if ($group['active'] ?? true) $nodes[] = ['stage' => 'sub', 'key' => 'sub:'.$group['work_order_id'], 'node' => $this->groupNode($group)];
        }
        foreach ($detail['production_nodes'] as $node) {
            if (empty($node['is_reference'])) $nodes[] = ['stage' => 'production', 'key' => $node['key'], 'node' => $node];
        }
        foreach ($detail['shipment_nodes'] as $node) $nodes[] = ['stage' => 'shipment', 'key' => $node['key'], 'node' => $node];
        $position = [];
        $reworkByNode = [];
        foreach ($nodes as $index => $entry) {
            $position[$entry['key']] = $index;
            $reworkByNode[$entry['key']] = (int) ($entry['node']['rework_count'] ?? 0);
        }

        $events = [];
        $index = 0;
        foreach (['production' => $detail['production_records'], 'shipment' => $detail['shipment_records']] as $stage => $records) {
            foreach ($records as $record) {
                $event = $this->event($record, $stage, $reworkByNode[$record['node_key']] ?? 0);
                if ($event) $events[] = $event + ['_pos' => $position[$record['node_key']] ?? 0, '_idx' => $index++];
            }
        }
        foreach ($groups as $group) {
            $inner = $this->strip($this->sort($this->groupEvents($group)));
            $times = array_values(array_filter(array_column($inner, 'time')));
            $events[] = self::SUB_STAGE + [
                'kind' => 'sub_group', 'key' => 'sub:'.$group['work_order_id'], 'stage' => 'sub', 'node_key' => 'sub:'.$group['work_order_id'],
                'work_order_id' => $group['work_order_id'], 'work_order_no' => $group['work_order_no'], 'name' => $group['name'], 'depth' => $group['depth'],
                'status' => $group['status'], 'summary' => $group['summary'], 'progress_label' => $group['progress_label'],
                'destination_label' => $group['destination_label'], 'fail_count' => count(array_filter($inner, fn ($e) => $e['status'] === 'failed')),
                'time' => $times ? max($times) : null, 'time_from' => $times ? min($times) : null, 'events' => $inner,
                '_pos' => $position['sub:'.$group['work_order_id']] ?? 0, '_idx' => $index++,
            ];
        }
        $events = $this->sort($events);

        return [
            'stages' => self::stages(array_merge($detail['production_nodes'], $detail['shipment_nodes'], $detail['production_blocks'] ?? [], $events)),
            'has_reports' => collect($detail['production_records'])->contains('record_type', 'report'),
            'timeline' => $this->strip($events),
            'progress' => $this->progress($nodes, $detail, $events),
        ];
    }

    /** 同秒时先比较业务环节，再以档案排序和工序位置区分，不能用阶段名称或编码推断。 */
    private function sort(array $events): array
    {
        $priority = ['sub' => 0, 'stock' => 1, 'production' => 2, 'shipment' => 3];
        usort($events, function (array $a, array $b) use ($priority): int {
            return strcmp((string) ($b['time'] ?? ''), (string) ($a['time'] ?? ''))
                ?: ($priority[$b['stage_context']] ?? 0) <=> ($priority[$a['stage_context']] ?? 0)
                ?: $b['stage_sort'] <=> $a['stage_sort']
                ?: ($b['_pos'] ?? 0) <=> ($a['_pos'] ?? 0)
                ?: ($b['_idx'] ?? 0) <=> ($a['_idx'] ?? 0);
        });
        return $events;
    }

    private function event(array $r, string $stage, int $nodeReworkCount): ?array
    {
        $key = (string) $r['key'];
        $open = in_array($r['status'], self::OPEN, true);
        $time = $this->ts($r['completed_at'] ?? null) ?: $this->ts($r['occurred_at'] ?? null);
        $type = $r['record_type'] ?? 'event';
        // 尚未接单/开始的“当前任务”不是已发生的事，交给“当前进度”条，不进时间线。
        if ($type === 'current' && $open) {
            $time = $this->ts($r['started_at'] ?? null) ?: $this->ts($r['claimed_at'] ?? null);
            if (! $time) return null;
        }
        $time ??= $this->ts($r['started_at'] ?? null) ?: $this->ts($r['claimed_at'] ?? null);

        $result = (string) ($r['status_label'] ?? '');
        $round = null;
        $isRework = (bool) ($r['is_rework'] ?? false);
        $reworkRound = $r['rework_round'] ?? null;
        if ($type === 'serial_result' && !empty($r['attempt'])) {
            $round = '第 '.$r['attempt'].' 次';
        } elseif ($type === 'report' && ($r['report_result'] ?? null) === 'passed' && ($r['pass_mode'] ?? null) !== 'prepared') {
            if ($isRework) {
                $result = '返修合格';
                $round = $reworkRound ? '返修第 '.$reworkRound.' 次' : '返修';
            } elseif ($nodeReworkCount > 0) $round = '首次';
        }
        // 退回工序名和审核备注都可以包含任意标点，直接使用各自的来源字段。
        $returnTo = $r['return_to_operation_name'] ?? $r['return_to'] ?? null;
        $description = array_key_exists('timeline_description', $r) ? $r['timeline_description'] : ($r['description'] ?? null);

        return self::stageFields($r) + [
            'kind' => 'event', 'key' => $key, 'stage' => $stage, 'node_key' => $r['node_key'], 'label' => $r['label'],
            'record_type' => $type, 'is_rework' => $isRework, 'rework_round' => $reworkRound,
            'return_to_operation_name' => $r['return_to_operation_name'] ?? null, 'capabilities' => $r['capabilities'] ?? null,
            'status' => $r['status'] === 'rework' ? 'in_progress' : $r['status'], 'result_label' => $result, 'round_label' => $round,
            'person' => $r['person'] ?? null, 'operator_name' => $r['operator_name'] ?? null, 'collaborators' => $r['collaborators'] ?? [],
            'claimed_at' => $this->ts($r['claimed_at'] ?? null), 'started_at' => $this->ts($r['started_at'] ?? null),
            'completed_at' => $this->ts($r['completed_at'] ?? null), 'time' => $time,
            'reason' => $r['reason'] ?? null, 'return_to' => $returnTo, 'description' => $description,
            'scope_label' => $r['scope_label'] ?? null, 'package_no' => $r['package_no'] ?? null,
            'unit_labels' => $r['unit_labels'] ?? [], 'quantity' => $r['quantity'] ?? null, 'media' => $r['media'] ?? [],
            'cutting_runs' => $r['cutting_runs'] ?? [], 'is_cancelled' => (bool) ($r['is_cancelled'] ?? false),
        ];
    }

    /** 子工单只展示它自己的工序记录；“上级工序领用”等交接事实本来就在其记录里。 */
    private function groupEvents(array $group): array
    {
        $reworkByNode = array_column($group['nodes'], 'rework_count', 'key');
        $positions = array_flip(array_column($group['nodes'], 'key'));
        $events = [];
        foreach ($group['records'] as $index => $record) {
            $event = $this->event($record, 'sub', (int) ($reworkByNode[$record['node_key']] ?? 0));
            if ($event) $events[] = $event + ['_pos' => $positions[$record['node_key']] ?? 0, '_idx' => $index];
        }
        return $events;
    }

    private function strip(array $events): array
    {
        return array_map(fn ($e) => array_diff_key($e, ['_pos' => 1, '_idx' => 1]), $events);
    }

    private function groupNode(array $group): array
    {
        return ['label' => $group['name'], 'status' => $group['status'], 'progress_label' => $group['progress_label'], 'rework_count' => 0,
            'status_label' => $group['summary']];
    }

    private function progress(array $nodes, array $detail, array $events): ?array
    {
        $open = array_values(array_filter($nodes, fn ($e) => in_array($e['node']['status'], self::OPEN, true)));
        $blocks = collect($detail['production_blocks'] ?? []);
        if ($blocks->isNotEmpty()) {
            // 未下达可能连一个工序节点都没有，须在空节点、全部完成及待发准备的兜底之前判断。
            $production = collect($detail['production_nodes']);
            $pending = $production->whereIn('status', self::OPEN);
            // 数量视图可能合并多张主单，已完成的节点只属于先前批次，后续停在计划的主单没有自己的节点。
            if ($production->isEmpty() || $pending->isNotEmpty() || $blocks->contains('is_sub_work_order', false)) {
                // 首台正在作业时节点完成量仍为零，需同时看当前接单/计时记录。
                $started = $pending->whereIn('status', ['in_progress', 'rework'])->isNotEmpty()
                    || $pending->isNotEmpty() && collect($detail['production_records'])->contains(fn ($r) => ($r['record_type'] ?? null) === 'current'
                        && in_array($r['status'], ['in_progress', 'rework'], true) && empty($r['is_cancelled']));
                $primary = $started ? null : $blocks->firstWhere('type', 'blocked');
                $primary ??= $blocks->firstWhere('type', 'paused');
                if ($primary) {
                    return [
                        'state' => $primary['type'],
                        'title' => $primary['type'] === 'blocked' ? '生产受阻（停在计划）' : '生产已暂停',
                        'detail' => $primary['reason'],
                        'upcoming' => array_values(array_unique(array_map(fn ($e) => $e['node']['label'], $open))),
                        'stage' => 'production', 'node_key' => 'production:'.$primary['type'],
                    ];
                }
            }
        }
        $summary = $detail['quantity_summary'] ?? [];
        $needsDelivery = !empty($summary['requires_delivery']) && (float) ($summary['pending_fulfillment_qty'] ?? 0) > 0.00001;
        $waitingForShipment = ($open[0]['key'] ?? null) === 'shipment:prepare' && $open[0]['node']['status'] === 'pending'
            && empty($detail['subject']['shipment_no']) && empty($open[0]['node']['is_direct_handoff']);
        // 发货作废只结束旧单。即使旧节点都已关闭，仍有待发数量就不能显示全部完成。
        if ($needsDelivery && (!$open || $waitingForShipment)) {
            return ['state' => 'doing', 'title' => '待安排发货', 'detail' => '尚有待发数量，待创建发货单',
                'upcoming' => [], 'stage' => 'shipment', 'node_key' => 'shipment:prepare'];
        }
        if (! $nodes) return null;
        if (! $open) {
            $all = array_values(array_filter($nodes, fn ($e) => $e['node']['status'] !== 'cancelled'));
            if (! $all) return ['state' => 'cancelled', 'title' => '已取消', 'detail' => null, 'upcoming' => []];
            $last = collect($events)->first(fn ($event) => empty($event['is_cancelled']))['time'] ?? null;
            $lastNode = end($all)['node'];
            $result = ($lastNode['key'] ?? null) === 'shipment:dispatch' ? '' : ($lastNode['status_label'] ?? '');
            return ['state' => 'completed', 'title' => '已全部完成', 'detail' => trim(($last ? substr($last, 5, 11).' ' : '').$result) ?: null, 'upcoming' => []];
        }
        $current = $open[0];
        $node = $current['node'];
        $currentRecord = null;
        foreach (['production_records', 'shipment_records'] as $field) {
            foreach ($detail[$field] as $record) if ($record['node_key'] === $current['key'] && ($record['record_type'] ?? null) === 'current' && in_array($record['status'], self::OPEN, true)) { $currentRecord = $record; break 2; }
        }
        $label = $node['label'];
        $statusLabel = $currentRecord['status_label'] ?? ($node['status'] === 'in_progress' ? '进行中' : ($node['status_label'] ?? '待开始'));
        $upcoming = array_values(array_unique(array_map(fn ($e) => $e['node']['label'], array_slice($open, 1))));
        // 只剩发运结果时，直接显示“待完成”或“部分完成”，避免把“完成”误读为当前作业。
        $title = $current['key'] === 'shipment:dispatch' ? $node['status_label'] : $label.' · '.$statusLabel;
        return ['state' => 'doing', 'title' => $title, 'detail' => null, 'upcoming' => $upcoming, 'stage' => $current['stage'], 'node_key' => $current['key']];
    }

    private function ts(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if ($value instanceof \DateTimeInterface) return $value->format('Y-m-d H:i:s');
        return substr(str_replace('T', ' ', (string) $value), 0, 19);
    }
}
