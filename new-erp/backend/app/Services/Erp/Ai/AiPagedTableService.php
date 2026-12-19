<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\Crm\{CrmNineStepCatalog, CrmOpportunityApplicationService};

/** 只展示 Registry 已授权并脱敏的结果。首屏快照和实时页共用同一套列与单元格处理。 */
final class AiPagedTableService
{
    public const SOURCES = ['builtin', 'erp_view', 'http_readonly'];

    private const DOCUMENTS = ['orders' => '采购订单', 'requests' => '采购需求', 'plans' => '采购计划', 'receipts' => '采购到货单'];
    public const PAGE_SIZE = 10;
    public const PAGE_SIZES = [self::PAGE_SIZE, 20, 50];
    public const MAX_TABLES = 3;
    private const CELL_LIMIT = 240;
    private const CRM = 'erp.crm.customers_and_followups';
    private const SALES_AMOUNTS = ['expected_amount', 'final_receivable_amount', 'total_amount'];
    private const SALES_AMOUNT_FIELDS = [...self::SALES_AMOUNTS, 'currency'];
    private const YUAN = ['CNY', 'RMB', '人民币', '元'];
    private const COST_TOTALS = ['net_revenue', 'total_actual_cost', 'gross_profit'];
    private const COST_PARTS = ['goods_and_material_cost', 'packing_material_cost', 'actual_freight_cost',
        'piece_commission_cost', 'aftersales_loss_cost'];
    private const ENTITIES = [
        self::CRM => [
            'customer' => ['customers', '客户清单'],
            'opportunity' => ['opportunities', '商机推进'],
            'followup' => ['followups', '跟进记录'],
        ],
        'erp.mfg.rework_and_labor' => [
            'rework' => ['rework', '工序返工'],
            'labor' => ['labor', '工单工时'],
        ],
    ];
    private const CRM_COLUMNS = [
        'customer' => ['customer_code', 'customer_name', 'status', 'owner_name'],
        'opportunity' => ['opportunity_no', 'customer_name', 'name', 'stage', 'status', 'current_blocker',
            'next_contact_at', 'owner_name', 'expected_amount', 'currency'],
        'followup' => ['contacted_at', 'subject_name', 'content', 'result', 'next_plan', 'operator_name'],
    ];
    // 与客户列表及全局搜索的状态字典一致，商机状态独立取业务服务的枚举。
    private const CUSTOMER_STATUS = [
        'enabled' => '启用', 'disabled' => '停用', 'blacklisted' => '黑名单', 'potential' => '潜在',
        'active' => '已启用', 'inactive' => '已停用', 'archived' => '已归档',
    ];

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
        // 未保存 entity 的历史卡片仍按原有交错顺序和列集合翻页。
        self::CRM => [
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
        'subject_id' => '对象编号', 'subject_name' => '跟进对象', 'contacted_at' => '跟进时间', 'operator_name' => '跟进人', 'content' => '内容', 'result' => '结果',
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
        'title' => '标题', 'url' => '链接', 'description' => '描述', 'value' => '内容', 'summary' => '摘要', 'code' => '编码', 'qty' => '数量', 'count' => '数量',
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

    /** 一个查询对应一个稳定编号。只登记脱敏后的非空页，不让续页覆盖已取得的第一页。 */
    public function registerCandidates(array &$candidates, array $call, bool $canViewAmounts): array
    {
        $summaries = [];
        foreach ($this->views($call) as $key => $view) {
            $previous = $candidates[$key] ?? null;
            $ref = $previous['ref'] ?? 'v'.(count($candidates) + 1);
            $rows = count($view['data']['items']);
            $view = $this->preferFirstPage($previous, $view);
            $view['ref'] = $ref;
            $data = $view['data'];
            $page = $this->formatPage($view['code'], $view['name'], $view['args'], $data, (int) ($data['page'] ?? 1),
                self::PAGE_SIZE, $canViewAmounts);
            if (!$page['columns']) continue;
            // 候选随对话轮次积累，内存只需保留可能复用的首屏，不能因后续查询多而淘汰早先的编号。
            $view['data']['items'] = array_slice($data['items'], 0, self::PAGE_SIZE);
            $candidates[$key] = $view;
            $summaries[] = ['ref' => $ref, 'title' => $view['title'], 'rows' => $rows,
                'supports_chart' => $page['chart'] !== null];
        }
        return $summaries;
    }

    private function preferFirstPage(?array $previous, array $view): array
    {
        return $previous && ($previous['data']['page'] ?? 1) === 1 && ($view['data']['page'] ?? 1) !== 1 ? $previous : $view;
    }

    /** 初次探索按类交错，展示时按实体固化查询条件与总数。翻页专用参数不能参与去重。 */
    private function views(array $call): array
    {
        $code = $call['code'] ?? '';
        $data = $call['data'] ?? [];
        if (!is_string($code) || !$code || in_array($code, AiToolRegistry::PERSONAL_TOOLS, true)
            || !is_array($data['items'] ?? null) || !$data['items'] || isset($data['error'])
            || !($call['ok'] ?? true) || !empty($call['denied'])) return [];
        $source = $call['source_type'] ?? $this->tools->builtins()[$code]['source_type']
            ?? $this->tools->definitions()[$code]['source_type'] ?? null;
        if (!in_array($source, self::SOURCES, true)) return [];

        $args = $call['args'] ?? [];
        $data['page'] = (int) ($data['page'] ?? $args['page'] ?? 1);
        unset($args['page'], $args['limit']);
        $views = [];
        foreach (self::ENTITIES[$code] ?? ['' => ['', $call['name']]] as $entity => [$countKey, $title]) {
            $part = $data;
            $query = $args;
            if ($entity !== '') {
                if (isset($args['entity']) && $args['entity'] !== $entity) continue;
                $query['entity'] = $entity;
                $part['items'] = array_values(array_filter($data['items'],
                    static fn ($item) => ($item['type'] ?? $args['entity'] ?? null) === $entity));
                if (!$part['items']) continue;
                $total = isset($args['entity']) ? ($data['total'] ?? null) : ($data['totals'][$countKey] ?? null);
                $part['total'] = (int) ($total ?? count($part['items']));
                $part['has_more'] = $part['total'] > ($data['page'] - 1) * ($data['limit'] ?? 0) + count($part['items']);
                $part['truncated'] = $part['has_more'] || isset($data['pagination_hint']);
                unset($part['totals']);
            } elseif ($code === 'erp.purchase.documents') {
                $title .= ' · '.self::DOCUMENTS[$data['doc_type'] ?? $args['doc_type'] ?? 'orders'];
            } elseif ($this->isBomMaterials($code, $data)) {
                $bomNo = trim($data['bom']['bom_no'] ?? '');
                $title = '默认 BOM 物料明细'.($bomNo === '' ? '' : ' · '.$bomNo);
            }
            ksort($query);
            $key = $code.json_encode($query, JSON_THROW_ON_ERROR);
            $views[$key] = ['title' => $title, 'args' => $query, 'data' => $part, 'source_type' => $source] + $call;
        }
        return $views;
    }

    private function isBomMaterials(string $code, array $data): bool
    {
        return $code === 'erp.master.products_skus_boms' && ($data['mode'] ?? null) === 'bom_materials';
    }

    public function selectCalls(array $toolCalls): array
    {
        $selected = [];
        foreach ($toolCalls as $call) {
            foreach ($this->views($call) as $key => $view) {
                $selected[$key] = $this->preferFirstPage($selected[$key] ?? null, $view);
            }
        }
        return array_slice(array_values($selected), 0, self::MAX_TABLES);
    }

    public function buildCard(array $toolCalls, bool $canViewAmounts = true): ?array
    {
        $tables = [];
        foreach ($this->selectCalls($toolCalls) as $call) {
            $page = $this->formatPage($call['code'], $call['name'], $call['args'], $call['data'], 1, self::PAGE_SIZE, $canViewAmounts);
            if (!$page['columns']) continue;
            $tables[] = [
                'id' => 't'.count($tables), 'tool' => $call['code'], 'title' => $call['title'], 'query_args' => $call['args'],
                'display_mode' => ($call['display_mode'] ?? null) === 'chart' && $page['chart'] !== null ? 'chart' : 'table',
                'default_expanded' => !$tables,
            ] + $page;
        }
        return $tables ? ['type' => 'paged_tables', 'tables' => $tables] : null;
    }

    /** 旧会话首屏不走实时查询。只用快照可见值重算旧版图表，不改历史消息，也不把新格式金额当作数值。 */
    public function refreshLegacyViews(array $card, bool $canViewAmounts): array
    {
        if (is_array($card['secondary_paged_tables'] ?? null)) {
            $card['secondary_paged_tables'] = $this->refreshLegacyViews($card['secondary_paged_tables'], $canViewAmounts);
        }
        if (($card['type'] ?? null) !== 'paged_tables' || !is_array($card['tables'] ?? null)) return $card;
        foreach ($card['tables'] as &$table) {
            if (!isset($table['tool'], $table['columns'], $table['rows']) || isset($table['chart']['axis_label'])) continue;
            $code = $table['tool'];
            $entity = $table['query_args']['entity'] ?? '';
            if (!empty($table['chart'])) {
                $table['chart'] = $this->buildChartSpec($code, $entity, $table['rows'], $table['columns'], $table['rows'], $canViewAmounts);
                if (!$table['chart']) {
                    $table['view_kind'] = 'text';
                    $table['display_mode'] = 'table';
                }
            }
            $this->formatSalesAmounts($code, $entity, $table['columns'], $table['rows']);
        }
        return $card;
    }

    /** 历史快照不能依赖保存当时的金额权限。仅处理响应副本，保留表序号与旧查询协议。 */
    public function withoutAmountViews(array $card): array
    {
        if (is_array($card['secondary_paged_tables'] ?? null)) {
            $card['secondary_paged_tables'] = $this->withoutAmountViews($card['secondary_paged_tables']);
        }
        if (($card['type'] ?? null) !== 'paged_tables' || !is_array($card['tables'] ?? null)) return $card;
        foreach ($card['tables'] as &$table) {
            $code = $table['tool'] ?? '';
            if (in_array($code, [self::CRM, 'erp.sales.orders'], true)) {
                $table['columns'] = array_values(array_filter($table['columns'] ?? [],
                    static fn ($col) => !in_array($col['key'] ?? null, self::SALES_AMOUNT_FIELDS, true)));
                $fields = array_flip(self::SALES_AMOUNT_FIELDS);
                $table['rows'] = array_map(static fn ($row) => array_diff_key($row, $fields), $table['rows'] ?? []);
            }
            if (empty($table['chart']) || in_array($code, ['erp.mfg.rework_and_labor', 'erp.dingtalk.attendance'], true)
                || ($code === self::CRM && ($table['chart']['unit'] ?? null) === '个')) continue;
            $table['chart'] = null;
            $table['display_mode'] = 'table';
            $table['view_kind'] = 'text';
        }
        return $card;
    }

    public function formatPage(
        string $code, string $name, array $args, array $data, int $page, int $perPage, bool $canViewAmounts = true,
    ): array {
        $items = $data['items'] ?? [];
        $total = (int) ($data['total'] ?? count($items));
        $items = array_map(static fn ($row) => is_array($row) && !array_is_list($row) ? $row : ['value' => $row],
            array_slice($items, 0, $perPage));
        $cost = in_array($code, ['erp.cost.order_full_cost', 'erp.cost.margin_summary'], true);
        if ($cost) {
            $items = array_map(static fn (array $row) => $row + ($row['cost_breakdown'] ?? []), $items);
        }
        $entity = $args['entity'] ?? '';
        if ($code === self::CRM) {
            $items = $this->crmItems($items, $entity);
        }
        $available = [];
        foreach ($items as $row) $available += $row;
        // HTTP 列名来自远端，超长键会在每行重复。动态列沿用 ERP 视图 20 列上限，排除特殊对象属性。
        $bomMaterials = $this->isBomMaterials($code, $data);
        $fields = $bomMaterials ? array_keys(self::BOM_MATERIAL_COLUMNS) : (self::COLUMNS[$code] ?? array_keys($available));
        if ($code === self::CRM) $fields = self::CRM_COLUMNS[$entity] ?? $fields;
        if ($cost) $fields = array_keys(self::COST_COLUMNS);
        if (!$canViewAmounts && in_array($code, ['erp.sales.orders', self::CRM], true)) {
            $fields = array_diff($fields, self::SALES_AMOUNT_FIELDS);
        }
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
            if ($key === 'name' && $code === self::CRM) $label = '商机名称';
            if ($code === 'erp.purchase.documents') {
                if ($key === 'lines') $label = '物料明细';
                if ($key === 'order_status') $label = '订单生成状态';
                if ($key === 'purchase_order_no' && ($data['doc_type'] ?? $args['doc_type'] ?? null) === 'receipts') $label = '关联采购单号';
            }
            $columns[] = ['key' => $key, 'label' => mb_substr((string) $label, 0, 100)];
        }
        $visible = [];
        foreach ($items as $item) {
            $row = [];
            foreach ($columns as ['key' => $key]) {
                $row[$key] = $this->cell($key, $item[$key] ?? null);
                if ($row[$key] !== '') $visible[$key] = true;
            }
            $rows[] = $row;
        }
        // 仅以格式化后的空串判空，保留 0 和“否”。每一页单独计算，下一页有值时能恢复该列。
        if ($columns && count($visible) < count($columns)) {
            if (!$visible) $visible[$columns[0]['key']] = true;
            $columns = array_values(array_filter($columns, static fn ($column) => isset($visible[$column['key']])));
            $rows = array_map(static fn ($row) => array_intersect_key($row, $visible), $rows);
        }
        $chart = $this->buildChartSpec($code, $entity, $items, $columns, $rows, $canViewAmounts);
        $this->formatSalesAmounts($code, $entity, $columns, $rows);
        // 工具的 note 仅供模型理解查询口径，卡片只展示员工需要看到的提示。
        $note = implode(' ', array_filter([$data['rule_notice'] ?? '', $data['span_notice'] ?? '',
            $data['leave_warning'] ?? '', $data['overtime_warning'] ?? '', $limited ? '仅展示前 20 个有效字段。' : '']));
        return [
            'columns' => $columns, 'rows' => $rows, 'page' => $page, 'per_page' => $perPage, 'total' => $total,
            'chart' => $chart, 'view_kind' => $chart ? 'data' : 'text',
            'has_more' => $page * $perPage < $total || ($data['has_more'] ?? false),
            'truncated' => $limited || ($data['truncated'] ?? false), 'note' => $note,
        ];
    }

    /** 仅合并可见列，保留原金额键供历史权限过滤。按十进制字符串分组，避免大额精度损失或舍弃应收的第三、四位小数。 */
    private function formatSalesAmounts(string $code, string $entity, array &$columns, array &$rows): void
    {
        if ($code !== 'erp.sales.orders' && !($code === self::CRM && $entity === 'opportunity')) return;
        $keys = array_column($columns, 'key');
        $amounts = array_intersect(self::SALES_AMOUNTS, $keys);
        if (!$amounts || !in_array('currency', $keys, true)) return;
        foreach ($rows as &$row) {
            $currency = $row['currency'] ?? '';
            $unit = in_array($currency, self::YUAN, true) ? '元' : $currency;
            foreach ($amounts as $key) {
                if (!preg_match('/^(-?\d+)(?:\.(\d+))?$/D', (string) ($row[$key] ?? ''), $parts)) continue;
                $integer = preg_replace('/\B(?=(\d{3})+$)/', ',', $parts[1]);
                $fraction = str_pad(rtrim($parts[2] ?? '', '0'), 2, '0');
                $row[$key] = $integer.'.'.$fraction.($unit === '' ? '' : ' '.$unit);
            }
            unset($row['currency']);
        }
        $columns = array_values(array_filter($columns, static fn ($col) => $col['key'] !== 'currency'));
    }

    /** 模型正文和分页卡片共用业务字典，兼容已转中文的结果和旧的原始编码。 */
    public static function withCrmLabels(array $items, string $entity = ''): array
    {
        $stages = [];
        foreach ($items as &$item) {
            $type = $item['type'] ?? $entity;
            if ($type === 'opportunity' && ($stage = trim((string) ($item['stage'] ?? ''))) !== '' && !preg_match('/\p{Han}/u', $stage)) {
                $item['stage'] = $stages[$stage] ??= CrmNineStepCatalog::label('opportunity', $stage);
            }
            if (filled($item['status'] ?? null)) {
                $statuses = $type === 'customer' ? self::CUSTOMER_STATUS : CrmOpportunityApplicationService::STATUSES;
                $status = (string) $item['status'];
                $item['status'] = $statuses[$status] ?? (preg_match('/\p{Han}/u', $status) ? $status : '未定义状态');
            }
        }
        return $items;
    }

    private function crmItems(array $items, string $entity): array
    {
        $items = self::withCrmLabels($items, $entity);
        foreach ($items as &$item) {
            if (($item['type'] ?? $entity) === 'followup') {
                $names = array_filter([trim($item['customer_name'] ?? ''), trim($item['opportunity_name'] ?? '')]);
                $label = $item['subject_label'] ?? $this->cell('subject_type', $item['subject_type'] ?? '');
                $item['subject_name'] = $names ? implode(' / ', array_unique($names))
                    : ($label ?: '跟进对象').(isset($item['subject_id']) ? ' #'.$item['subject_id'] : '');
            }
        }
        return $items;
    }

    /** 只消费当前页可见单元格，不从模型读取标签、数值、汇总或图表配置。 */
    private function buildChartSpec(string $code, string $entity, array $items, array $columns, array $rows, bool $canViewAmounts): ?array
    {
        if (!$rows) return null;
        // 销售/商机原币金额不能跨币种比较，也不能把外币标成元。
        $yuan = $canViewAmounts && !array_filter($items, static fn ($item) =>
            array_key_exists('currency', $item) && !in_array($item['currency'], self::YUAN, true));
        switch ($code) {
            case 'erp.cost.order_full_cost':
            case 'erp.cost.margin_summary':
                if (!$yuan) return null;
                $summary = $code === 'erp.cost.margin_summary';
                if (!$summary && count($items) === 1) return $this->orderCostChart($items[0]);
                return $this->bars($items, [$summary ? 'group_name' : 'order_no'],
                    array_intersect_key(self::COST_COLUMNS, array_flip(self::COST_TOTALS)), '元',
                    $summary ? '各分组收入、成本与毛利对比（元）' : '各订单收入与成本毛利对比（元）',
                    '金额（元）', 'grouped_bar', compareMetrics: $summary && count($items) === 1);
            case 'erp.mfg.rework_and_labor':
                if (!$entity) {
                    $types = array_unique(array_column($items, 'type'));
                    if (count($types) === 1) $entity = reset($types);
                }
                if ($entity === 'rework') {
                    // 原查询按工序、原因和标签分组。本页同一工序可能出现多次。
                    $counts = [];
                    foreach ($rows as $row) {
                        $name = $row['operation_name'] ?? '';
                        $count = $row['failed_count'] ?? '';
                        if ($name === '' || !ctype_digit($count)) return null;
                        $counts[$name] = ($counts[$name] ?? 0) + (int) $count;
                    }
                    return $this->countChart($counts, '不合格次数', '次', '各工序不合格次数对比（次）');
                }
                return $entity === 'labor' ? $this->bars($items, ['work_order_no', 'name'],
                    ['standard_minutes' => '标准工时', 'actual_minutes' => '实际工时'], '分钟',
                    '工单标准工时与实际工时对比（分钟）', '时长（分钟）', 'grouped_bar', skipIncomplete: true) : null;
            case 'erp.sales.orders':
                if (!$yuan || count($items) < 3) return null;
                $key = isset($rows[0]['final_receivable_amount']) ? 'final_receivable_amount' : 'total_amount';
                return $this->salesAmountChart($items, $key);
            case self::CRM:
                if ($entity !== 'opportunity' || count($items) < 3) return null;
                $amounts = $yuan ? $this->salesAmountChart($items, 'expected_amount') : null;
                if ($amounts) return $amounts;
                $stages = array_column($rows, 'stage');
                if (count($stages) !== count($rows) || array_filter($stages, static fn ($stage) =>
                    !preg_match('/\p{Han}/u', $stage) || str_contains($stage, '[已隐藏]'))) return null;
                return $this->countChart(array_count_values($stages), '商机数', '个', '各阶段商机数量分布（个）');
            case 'erp.dingtalk.attendance':
                if (count($items) < 3) return null;
                foreach ($items as &$row) {
                    if (!empty($row['name']) && !empty($row['work_date'])) $row['name'] .= ' · '.$row['work_date'];
                }
                unset($row);
                return $this->bars($items, ['name'], ['span_hours' => '原始跨度'], '小时',
                    '员工出勤原始跨度对比（小时）', '原始跨度（小时）', 'horizontal_bar', skipIncomplete: true);
            default:
                // 其他内置列表即使带数量、价格也只提供表格。外部字段的金额语义无法可靠判定，缺金额权时关闭自动绘图。
                if (!$canViewAmounts || count($rows) < 2 || isset($this->tools->builtins()[$code])) return null;
                return $this->automaticChart($items, $columns, $rows);
        }
    }

    private function salesAmountChart(array $items, string $key): ?array
    {
        $opportunity = $key === 'expected_amount';
        $metric = self::LABELS[$key];
        foreach ($items as &$item) {
            $customer = trim((string) ($item['customer_name'] ?? ''));
            $name = trim((string) ($item[$opportunity ? 'name' : 'sales_order_no'] ?? ''));
            $owner = $opportunity ? trim((string) ($item['owner_name'] ?? '')) : '';
            // 分段截断，不能让长客户名挤掉商机名、负责人或订单尾号。
            $item['category'] = $customer === '' || $name === '' ? '' :
                $this->shortLabel($customer, 12).' · '.$this->shortLabel($name, $opportunity ? 15 : 22)
                .($owner === '' || $owner === '[已隐藏]' ? '' : '（'.$this->shortLabel($owner, 6).'）');
        }
        unset($item);
        $subject = $opportunity ? '商机' : ($key === 'total_amount' ? '销售' : '销售订单');
        return $this->bars($items, ['category'], [$key => $metric], '元', $subject.$metric.'对比（元）',
            $metric.'（元）', 'horizontal_bar', skipIncomplete: true);
    }

    private function orderCostChart(array $row): ?array
    {
        $parts = [];
        foreach (self::COST_PARTS as $key) $parts[] = ['part' => self::COST_COLUMNS[$key], 'amount' => $row[$key] ?? null];
        $order = trim((string) ($row['order_no'] ?? ''));
        $title = '订单'.($order !== '' ? ' '.$order.' ' : '').'实际成本构成（元）';
        $chart = $this->bars($parts, ['part'], ['amount' => '成本构成'], '元', $title, '金额（元）',
            'horizontal_bar', minimumNonzero: 1);
        if (!$chart) return null;
        foreach ([...self::COST_TOTALS, 'gross_margin_percent'] as $key) {
            $value = $row[$key] ?? null;
            if (!$this->validNumber($value)) continue;
            $rate = $key === 'gross_margin_percent';
            $chart['highlights'][] = ['label' => $rate ? '毛利率' : self::COST_COLUMNS[$key], 'value' => $value.($rate ? '%' : '元')];
        }
        return $chart;
    }

    private function countChart(array $counts, string $label, string $unit, string $title): ?array
    {
        $rows = [];
        foreach ($counts as $name => $count) $rows[] = ['name' => (string) $name, 'count' => $count];
        return $this->bars($rows, ['name'], ['count' => $label], $unit, $title, $label.'（'.$unit.'）', 'horizontal_bar');
    }

    private function automaticChart(array $items, array $columns, array $rows): ?array
    {
        $currencies = array_column($items, 'currency');
        if ($currencies && (count($currencies) !== count($items) || !is_string($currencies[0]) || trim($currencies[0]) === ''
            || array_filter($currencies, static fn ($value) => $value !== $currencies[0]))) return null;
        $labels = $metrics = [];
        foreach ($columns as ['key' => $key, 'label' => $label]) {
            if ($label === '' || str_contains($label, '[已隐藏]')) continue;
            $field = preg_replace('/([a-z])([A-Z])/', '$1_$2', $key);
            if (preg_match('/(?:^|[^a-z])(id|uuid|year|phone|tel|mobile|code|no|number|zip|postcode|currency)(?:$|[^a-z])|编号|编码|电话|手机|年份|单号|邮编|币种/iu', $field.' '.$label)) continue;
            // 数组摘要和布尔值格式化后也可能看起来像数字或名称，不参与自动推断。
            $raw = array_column($items, $key);
            if (count($raw) !== count($rows) || array_filter($raw, static fn ($v) => !is_scalar($v) || is_bool($v))) continue;
            $values = array_column($rows, $key);
            if (in_array('', $values, true) || in_array('[已隐藏]', $values, true)) continue;
            if (count(array_filter($values, $this->validNumber(...))) === count($rows)) {
                $metrics[$key] = $label;
            } elseif (count(array_unique($values)) === count($rows)
                && !array_filter($values, static fn ($text) => !preg_match('/\p{L}/u', $text))) {
                $labels[] = $key;
            }
        }
        if (!$labels || !$metrics || count($metrics) > 3) return null;
        $axis = implode('、', $metrics);
        return $this->bars($items, $labels, $metrics, '', $axis.'对比', $axis, count($metrics) > 1 ? 'grouped_bar' : 'bar');
    }

    private function validNumber(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value);
    }

    private function shortLabel(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) return $text;
        $tail = intdiv($limit, 2);
        return mb_substr($text, 0, $limit - $tail - 1).'…'.mb_substr($text, -$tail);
    }

    /** 只统计最终画出的非零类目，避免某一行的多个金额凑够门槛。单分组毛利比较的是组内指标，单单成本拆解允许仅一项非零。 */
    private function bars(
        array $rows, array $labelKeys, array $metrics, string $unit, string $title, string $axisLabel,
        string $type = 'bar', bool $skipIncomplete = false, bool $compareMetrics = false, int $minimumNonzero = 2,
    ): ?array {
        $categories = $values = [];
        $nonzero = 0;
        foreach ($rows as $row) {
            if (count($categories) === 12) break;
            foreach ($metrics as $key => $name) {
                if (!$this->validNumber($row[$key] ?? null)) {
                    if (!$skipIncomplete) return null;
                    continue 2;
                }
            }
            $label = '';
            foreach ($labelKeys as $key) {
                $text = trim((string) ($row[$key] ?? ''));
                if ($text === '' || str_contains($text, '[已隐藏]')) continue;
                $label = $this->shortLabel($text, 40);
                if (!in_array($label, $categories, true)) break;
            }
            if ($label === '' || in_array($label, $categories, true)) return null;
            $categories[] = $label;
            $points = 0;
            foreach ($metrics as $key => $name) {
                $number = (float) $row[$key];
                if ($number != 0) $points++;
                $values[$key][] = $number;
            }
            $nonzero += $compareMetrics ? $points : min(1, $points);
        }
        if ($nonzero < $minimumNonzero) return null;
        $series = [];
        foreach ($metrics as $key => $name) $series[] = ['name' => $name, 'data' => $values[$key]];
        $chart = ['chart_type' => $type, 'title' => $title, 'axis_label' => $axisLabel,
            'unit' => $unit, 'categories' => $categories, 'series' => $series];
        if (count($categories) < count($rows)) $chart['subtitle'] = '本页前 '.count($categories).' 项有效数据';
        return $chart;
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
