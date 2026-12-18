<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

/** 只展示 Registry 已授权并脱敏的结果。首屏快照和实时页共用同一套列与单元格处理。 */
final class AiPagedTableService
{
    public const SOURCES = ['builtin', 'erp_view', 'http_readonly'];

    private const DOCUMENTS = ['orders' => '采购订单', 'requests' => '采购需求', 'plans' => '采购计划', 'receipts' => '采购到货单'];
    public const PAGE_SIZE = 10;
    public const PAGE_SIZES = [self::PAGE_SIZE, 20, 50];
    private const MAX_TABLES = 3;
    private const CELL_LIMIT = 240;

    // 成本表格只投影五个已核算金额。工单材料对照、冲回明细等留在工具结果中，避免与合计并列重复计算。
    private const COST_COLUMNS = [
        'order_no' => '订单号', 'customer_name' => '客户名称', 'order_date' => '下单日期', 'items_summary' => '商品',
        'group_name' => '分组', 'order_count' => '订单数', 'provisional_count' => '暂估单数', 'currency' => '币种',
        'net_revenue' => '销售净收入', 'goods_and_material_cost' => '商品及材料净成本', 'packing_material_cost' => '包装材料',
        'actual_freight_cost' => '实际承运费', 'piece_commission_cost' => '计件提成', 'aftersales_loss_cost' => '售后损耗',
        'total_actual_cost' => '实际总成本', 'gross_profit' => '综合毛利', 'gross_margin_percent' => '毛利率（%）',
        'settlement_status' => '结算状态', 'warnings' => '提示',
    ];

    private const BOM_MATERIAL_COLUMNS = [
        'line_no' => '行号', 'item_code' => '物料编码', 'component_item_name' => '物料名称', 'model' => '型号',
        'spec' => '规格', 'qty' => '用量', 'unit_name' => '单位',
    ];

    // 只取本页确实返回的字段，尤其不能为无金额或 BOM 阅读权限的账号补齐这些列。
    private const COLUMNS = [
        'erp.sales.orders' => [
            'sales_order_no', 'customer_name', 'order_date', 'required_delivery_date', 'order_status', 'shipment_status',
            'fulfillment_status', 'line_count', 'lines', 'total_amount', 'final_receivable_amount', 'currency',
        ],
        'erp.purchase.documents' => [
            'request_no', 'plan_no', 'receipt_no', 'purchase_order_no', 'source_type', 'source_no', 'management_scope',
            'supplier_name', 'requester', 'request_date', 'plan_date', 'order_date', 'receipt_date', 'required_date',
            'expected_arrival_date', 'priority', 'request_status', 'plan_status', 'purchase_status', 'audit_status',
            'order_status', 'receipt_status', 'confirm_status', 'stock_post_status', 'fulfillment_status', 'total_qty',
            'total_receipt_qty', 'total_qualified_qty', 'total_unqualified_qty', 'lines', 'remark',
        ],
        'erp.crm.customers_and_followups' => [
            'type', 'customer_code', 'customer_name', 'opportunity_no', 'name', 'stage', 'status', 'owner_name',
            'current_blocker', 'last_contact_at', 'next_contact_at', 'subject_type', 'subject_id', 'contacted_at',
            'operator_name', 'content', 'result', 'next_plan', 'expected_amount', 'currency',
        ],
        'erp.crm.daily_reports' => ['date', 'author', 'confirmed', 'targets', 'review', 'customers', 'department_help', 'help'],
        'erp.mfg.order_progress' => [
            'scope', 'order_no', 'work_orders', 'tree_truncated', 'work_order_no', 'name', 'status', 'planned', 'planned_finish_date',
            'progress', 'current', 'unit_count', 'units', 'child_reminders',
        ],
        'erp.mfg.rework_and_labor' => [
            'type', 'operation_name', 'reason', 'reason_tags', 'failed_count', 'work_order_no', 'name', 'standard_minutes',
            'actual_minutes', 'recorded_minutes', 'allocated_cutting_minutes', 'running_minutes', 'missing_standard_operations',
        ],
        'erp.master.products_skus_boms' => ['sku_code', 'product_name', 'sku_name', 'model', 'spec_text', 'sale_price', 'bom'],
        'erp.dingtalk.attendance' => ['work_date', 'name', 'departments', 'first_check_in', 'last_check_out', 'span_hours', 'punches', 'leave', 'overtime'],
    ];

    private const LABELS = [
        'type' => '类型', 'id' => '编号', 'name' => '名称', 'date' => '日期', 'status' => '状态', 'lines' => '明细',
        'created_at' => '创建时间', 'updated_at' => '更新时间', 'remark' => '备注', 'priority' => '优先级',
        'source_no' => '来源单号', 'source_type' => '来源类型', 'management_scope' => '管理范围', 'supplier_name' => '供应商',
        'request_no' => '需求单号', 'plan_no' => '计划单号', 'purchase_order_no' => '采购订单号', 'receipt_no' => '到货单号',
        'requester' => '申请人', 'request_date' => '申请日期', 'plan_date' => '计划日期', 'order_date' => '下单日期',
        'receipt_date' => '到货日期', 'required_date' => '需求日期', 'expected_arrival_date' => '预计到货日期',
        'request_status' => '需求状态', 'plan_status' => '计划状态', 'purchase_status' => '采购状态', 'audit_status' => '审核状态',
        'receipt_status' => '到货状态', 'confirm_status' => '确认状态', 'stock_post_status' => '过账状态',
        'total_qty' => '总数量', 'total_receipt_qty' => '到货数量', 'total_qualified_qty' => '合格数量', 'total_unqualified_qty' => '不合格数量',
        'sales_order_no' => '销售订单号', 'customer_name' => '客户名称', 'required_delivery_date' => '要求交期',
        'order_status' => '订单状态', 'shipment_status' => '发货状态', 'fulfillment_status' => '履约状态', 'line_count' => '明细行数',
        'total_amount' => '订单金额', 'final_receivable_amount' => '应收金额', 'currency' => '币种', 'expected_amount' => '预计金额',
        'customer_code' => '客户编码', 'opportunity_no' => '商机编号', 'stage' => '阶段', 'owner_name' => '负责人',
        'current_blocker' => '当前障碍', 'last_contact_at' => '上次联系', 'next_contact_at' => '下次联系', 'subject_type' => '跟进对象',
        'subject_id' => '对象编号', 'contacted_at' => '跟进时间', 'operator_name' => '跟进人', 'content' => '内容', 'result' => '结果',
        'next_plan' => '下一步计划', 'author' => '填报人', 'confirmed' => '已确认', 'targets' => '目标', 'review' => '复盘',
        'customers' => '客户进展', 'department_help' => '部门协调', 'help' => '求助事项',
        'scope' => '来源', 'order_no' => '订单号', 'work_orders' => '工单进度', 'tree_truncated' => '还有工单', 'work_order_no' => '工单号',
        'planned' => '计划数量', 'planned_finish_date' => '计划完工日期', 'progress' => '工序进度', 'current' => '当前工序与人员',
        'unit_count' => '台数', 'units' => '逐台进度', 'child_reminders' => '缺件提醒', 'order_type' => '订单类型',
        'planned_qty' => '计划数量', 'completed_qty' => '完成数量', 'due_date' => '交期', 'operation_name' => '工序',
        'reason' => '原因', 'reason_tags' => '原因标签', 'failed_count' => '不合格次数', 'standard_minutes' => '标准工时（分）',
        'actual_minutes' => '实际工时（分）', 'recorded_minutes' => '已记录（分）', 'allocated_cutting_minutes' => '下料分摊（分）',
        'running_minutes' => '计时中（分）', 'missing_standard_operations' => '缺标准工序数',
        'sku_code' => 'SKU 编码', 'sku_name' => 'SKU 名称', 'product_name' => '商品名称', 'model' => '型号', 'spec_text' => '规格',
        'spec_summary' => '规格', 'sale_price' => '参考售价', 'bom' => '默认 BOM 与材料', 'item_name' => '物料名称', 'item_code' => '物料编码',
        'work_date' => '工作日', 'departments' => '部门', 'first_check_in' => '最早签到', 'last_check_out' => '最晚签退',
        'span_hours' => '原始跨度（小时）', 'punches' => '打卡记录', 'leave' => '请假', 'overtime' => '加班',
        'title' => '标题', 'url' => '链接', 'description' => '描述', 'value' => '内容', 'summary' => '摘要', 'code' => '编码', 'qty' => '数量',
    ];

    private const DETAILS = [
        'item_name' => '', 'sku_name' => '', 'product_name' => '', 'item_code' => '', 'spec_model' => '',
        'order_qty' => '订购', 'purchase_qty' => '采购', 'plan_qty' => '计划', 'receipt_qty' => '到货', 'request_qty' => '需求',
        'converted_qty' => '已转', 'shipped_qty' => '已发', 'cancelled_qty' => '已取消', 'received_qty' => '已收',
        'remaining_qty' => '剩余', 'ordered_qty' => '已下单', 'allocated_qty' => '已分配', 'qualified_qty' => '合格', 'unqualified_qty' => '不合格',
        'purchase_unit_name_snapshot' => '单位', 'unit_name_snapshot' => '单位', 'line_status' => '行状态',
        'expected_date' => '预计日期', 'inventory_posting_status' => '过账', 'bom_no' => '', 'version' => '版本',
        'materials' => '材料', 'component_item_name' => '', 'spec' => '', 'model' => '', 'qty' => '×',
        'check_type' => '', 'time' => '', 'time_label' => '', 'location_label' => '位置', 'outside_address' => '外勤地址',
        'start' => '开始', 'end' => '结束', 'hours' => '小时', 'days' => '天', 'serial_no' => '', 'worker_names' => '人员',
        'status_label' => '', 'operation' => '工序', 'reminders' => '提醒', 'today_close_target' => '今日成交',
        'today_ship_target' => '今日发货', 'month_close_target' => '本月成交', 'month_ship_target' => '本月发货',
        'today_goal' => '今日目标', 'facts' => '实际', 'deviation' => '偏差', 'adjust' => '调整', 'final' => '批注',
        'best_action' => '有效行动', 'worst_action' => '待改进行动', 'support_result' => '支持结果', 'reason_category' => '原因分类',
        'nine_step' => '九步法', 'today_action' => '今日行动', 'today_result' => '今日结果', 'max_blocker' => '最大障碍',
        'tmr_must_action' => '明日行动', 'help_request' => '求助', 'help_status' => '进展', 'manager_note' => '主管意见', 'help_due' => '期限',
    ];

    private const STATUS = [
        'draft' => '草稿', 'submitted' => '已提交', 'pending' => '待处理', 'approved' => '已审核', 'rejected' => '已驳回',
        'confirmed' => '已确认', 'processing' => '处理中', 'cancelled' => '已取消', 'completed' => '已完成', 'closed' => '已关闭',
        'partially_planned' => '部分已计划', 'planned' => '已计划', 'not_ordered' => '未生成订单', 'partially_ordered' => '部分生成订单',
        'order_generated' => '已生成订单', 'ordered' => '已下单', 'not_received' => '未到货', 'partially_received' => '部分到货',
        'received' => '已到货', 'posted' => '已过账', 'reversed' => '已冲销', 'not_required' => '无需处理',
        'shipped' => '已发货', 'partially_shipped' => '部分发货', 'not_shipped' => '未发货', 'enabled' => '启用', 'disabled' => '停用',
        'in_progress' => '进行中', 'released' => '已下达', 'active' => '有效', 'partial' => '部分完成',
        'unallocated' => '未分配', 'partial_allocated' => '部分分配', 'allocated' => '已分配',
        'open' => '未完成', 'fulfilled' => '已履约', 'pending_quality' => '待质检', 'pending_inventory_posting' => '待库存过账',
        'quality_resolved_no_stock' => '质检已处理，无需入库',
    ];

    public function __construct(private readonly AiToolRegistry $tools) {}

    /** 同一查询的模型续页只占一个位置。按最后调用时间排序，但优先复用已有首屏，避免拿第二页冒充第一页。 */
    public function selectCalls(array $toolCalls): array
    {
        $selected = [];
        foreach ($toolCalls as $call) {
            $code = $call['code'] ?? '';
            // 个人知识库虽是内置工具，正文和短时签名仍只用于本轮回答，不能落入分页表格快照。
            if ($code === AiToolRegistry::PERSONAL_KNOWLEDGE) continue;
            $data = $call['data'] ?? [];
            if (!is_string($code) || !$code || !is_array($data['items'] ?? null) || !$data['items']
                || isset($data['error']) || !($call['ok'] ?? true) || !empty($call['denied'])) continue;
            $source = $call['source_type'] ?? null;
            if ($source === null) {
                if (isset(self::COLUMNS[$code])) $source = 'builtin';
                else {
                    $catalog ??= $this->tools->definitions();
                    $source = $catalog[$code]['source_type'] ?? null;
                }
            }
            if (!in_array($source, self::SOURCES, true)) continue;
            $args = $call['args'] ?? [];
            unset($args['page'], $args['limit']);
            ksort($args);
            $key = $code.json_encode($args, JSON_THROW_ON_ERROR);
            $previous = $selected[$key] ?? null;
            unset($selected[$key]);
            if ($previous && (int) ($previous['data']['page'] ?? $previous['args']['page'] ?? 1) === 1
                && (int) ($data['page'] ?? $call['args']['page'] ?? 1) !== 1) $call = $previous;
            $selected[$key] = $call;
        }
        return array_slice(array_values($selected), -self::MAX_TABLES);
    }

    private function isBomMaterials(string $code, array $data): bool
    {
        return $code === 'erp.master.products_skus_boms' && ($data['mode'] ?? null) === 'bom_materials';
    }

    public function buildCard(array $toolCalls): ?array
    {
        $tables = [];
        foreach ($this->selectCalls($toolCalls) as $call) {
            $code = $call['code'];
            $title = $call['name'];
            $args = $call['args'] ?? [];
            unset($args['page'], $args['limit']);
            if ($code === 'erp.purchase.documents') {
                $doc = $call['data']['doc_type'] ?? $args['doc_type'] ?? 'orders';
                $title .= ' · '.self::DOCUMENTS[$doc];
            } elseif ($this->isBomMaterials($code, $call['data'])) {
                $bomNo = trim($call['data']['bom']['bom_no'] ?? '');
                $title = '默认 BOM 物料明细'.($bomNo === '' ? '' : ' · '.$bomNo);
            }
            $tables[] = ['id' => 't'.count($tables), 'tool' => $code, 'title' => $title, 'query_args' => $args]
                + $this->formatPage($code, $call['name'], $args, $call['data'], 1, self::PAGE_SIZE);
        }
        return $tables ? ['type' => 'paged_tables', 'tables' => $tables] : null;
    }

    public function formatPage(string $code, string $name, array $args, array $data, int $page, int $perPage): array
    {
        $items = $data['items'] ?? [];
        $total = (int) ($data['total'] ?? count($items));
        $items = array_map(static fn ($row) => is_array($row) && !array_is_list($row) ? $row : ['value' => $row],
            array_slice($items, 0, $perPage));
        $cost = in_array($code, ['erp.cost.order_full_cost', 'erp.cost.margin_summary'], true);
        if ($cost) {
            $items = array_map(static fn (array $row) => $row + ($row['cost_breakdown'] ?? []), $items);
        }
        $available = [];
        foreach ($items as $row) $available += $row;
        // HTTP 列名来自远端，超长键会在每行重复。动态列沿用 ERP 视图 20 列上限，排除特殊对象属性。
        $bomMaterials = $this->isBomMaterials($code, $data);
        $fields = $bomMaterials ? array_keys(self::BOM_MATERIAL_COLUMNS) : (self::COLUMNS[$code] ?? array_keys($available));
        if ($cost) $fields = array_keys(self::COST_COLUMNS);
        $columns = $rows = [];
        $limited = false;
        foreach ($fields as $key) {
            if (!array_key_exists($key, $available)) continue;
            if (count($columns) === 20 || !is_string($key) || $key === '' || mb_strlen($key) > 128
                || in_array($key, ['__proto__', 'constructor', 'prototype', '__ob__'], true)) {
                $limited = true;
                if (count($columns) === 20) break;
                continue;
            }
            $label = $bomMaterials ? self::BOM_MATERIAL_COLUMNS[$key]
                : ($data['field_labels'][$key] ?? self::LABELS[$key] ?? (preg_match('/\p{Han}/u', (string) $key) ? $key : '字段（'.$key.'）'));
            if ($key === 'name' && $code === 'erp.dingtalk.attendance') $label = '员工姓名';
            if ($cost) $label = self::COST_COLUMNS[$key];
            if ($key === 'name' && $code === 'erp.crm.customers_and_followups') $label = '商机名称';
            if ($code === 'erp.purchase.documents') {
                if ($key === 'lines') $label = '物料明细';
                if ($key === 'order_status') $label = '订单生成状态';
                if ($key === 'purchase_order_no' && ($data['doc_type'] ?? $args['doc_type'] ?? null) === 'receipts') $label = '关联采购单号';
            }
            $columns[] = ['key' => $key, 'label' => mb_substr((string) $label, 0, 100)];
        }
        foreach ($items as $item) {
            $row = [];
            foreach ($columns as ['key' => $key]) $row[$key] = $this->cell((string) $key, $item[$key] ?? null);
            $rows[] = $row;
        }
        // 工具的 note 仅供模型理解查询口径，卡片只展示员工需要看到的提示。
        $note = implode(' ', array_filter([$data['rule_notice'] ?? '', $data['span_notice'] ?? '',
            $data['leave_warning'] ?? '', $data['overtime_warning'] ?? '', $limited ? '仅展示前 20 个有效字段。' : '']));
        return [
            'columns' => $columns, 'rows' => $rows, 'page' => $page, 'per_page' => $perPage, 'total' => $total,
            'has_more' => $page * $perPage < $total || ($data['has_more'] ?? false),
            'truncated' => $limited || ($data['truncated'] ?? false), 'note' => $note,
        ];
    }

    private function cell(string $key, mixed $value): string
    {
        if (is_bool($value)) return $value ? '是' : '否';
        if (is_array($value)) {
            $list = array_is_list($value);
            $summary = '';
            if ($key === 'bom' && isset($value['material_count'])) {
                $summary = '共 '.(int) $value['material_count'].' 项材料';
                unset($value['material_count'], $value['materials_truncated']);
            }
            foreach ($value as $field => $child) {
                if ($child === null || $child === '' || $child === []) continue;
                if (!$list && in_array($field, ['id', 'work_order_id', 'parent_id', 'time_result', 'location_result', 'duration_unit', 'duration_percent'], true)) continue;
                if ($key === 'work_orders' && $field === 'units') continue;
                $label = $list ? '' : (self::DETAILS[$field] ?? self::LABELS[$field] ?? $field);
                $part = ($label === '' ? '' : $label.' ').$this->cell($list ? $key : (string) $field, $child);
                // 明细行之间优先整条截断，避免只保留一半日期或数量。
                if ($list && $summary !== '' && mb_strlen($summary) + mb_strlen($part) + 1 > self::CELL_LIMIT) {
                    $summary .= '…';
                    break;
                }
                $summary .= ($summary === '' ? '' : ($list ? '；' : '，')).$part;
                if (mb_strlen($summary) > self::CELL_LIMIT) break;
            }
            $value = $summary;
        }
        $text = trim((string) $value);
        $map = match ($key) {
            'type', 'subject_type' => ['customer' => '客户', 'opportunity' => '商机', 'followup' => '跟进', 'lead' => '线索', 'rework' => '返工', 'labor' => '工时'],
            'scope', 'source_type', 'order_type' => ['sales' => '销售', 'sales_order' => '销售订单', 'stock' => '备货', 'manual' => '手工', 'purchase_request' => '采购需求', 'purchase_plan' => '采购计划'],
            'check_type' => ['OnDuty' => '签到', 'OffDuty' => '签退'],
            'management_scope' => ['factory' => '工厂物料', 'office' => '办公用品'],
            'priority' => ['urgent' => '紧急', 'high' => '高', 'normal' => '中', 'low' => '低'],
            'audit_status' => ['pending' => '待审核'] + self::STATUS,
            'settlement_status' => ['settled' => '已结清', 'provisional' => '暂估/含在制'] + self::STATUS,
            'receipt_status' => ['partial' => '部分到货'] + self::STATUS,
            'stock_post_status', 'inventory_posting_status' => ['pending' => '待过账', 'not_required' => '无需过账'] + self::STATUS,
            default => $key === 'status' || str_ends_with($key, '_status') ? self::STATUS : [],
        };
        if (isset($map[$text])) return $map[$text];
        if (($key === 'qty' || str_ends_with($key, '_qty')) && preg_match('/^\d+\.\d+$/D', $text)) $text = rtrim(rtrim($text, '0'), '.');
        return mb_strlen($text) > self::CELL_LIMIT ? mb_substr($text, 0, self::CELL_LIMIT - 1).'…' : $text;
    }
}
