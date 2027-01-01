<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\{AiConnector, AiTool};
use App\Services\Erp\Attendance\AttendanceAiWorkbenchService;
use App\Services\Erp\DingTalk\DingTalkAttendanceService;
use App\Services\Erp\{AuthContextService, SalesCostVisibilityService};
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\{Schema, Validator};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** 模型只得到目录；工具名、参数、权限与分级都必须在服务端再次校验。 */
final class AiToolRegistry
{
    public const PERSONAL_KNOWLEDGE = 'erp.personal.knowledge';
    public const PERSONAL_MEMORY = 'erp.personal.memory_profile';
    public const PERSONAL_TOOLS = [self::PERSONAL_KNOWLEDGE, self::PERSONAL_MEMORY];
    public const ATTENDANCE = 'erp.dingtalk.attendance';
    public const ATTENDANCE_RULES = 'erp.attendance.rules';
    public const ATTENDANCE_QUERY_TOOLS = [
        self::ATTENDANCE, self::ATTENDANCE_RULES, 'erp.attendance.daily', 'erp.attendance.monthly',
        'erp.attendance.schedules', 'erp.attendance.comp_leave', 'erp.attendance.approvals',
    ];
    public const ATTENDANCE_CARD_TOOLS = [
        'erp.attendance.draft_schedule', 'erp.attendance.draft_rule', 'erp.attendance.draft_action', 'erp.attendance.suggest_memory',
    ];
    public const ATTENDANCE_TOOLS = [
        ...self::ATTENDANCE_QUERY_TOOLS, 'erp.attendance.compute_schedule', ...self::ATTENDANCE_CARD_TOOLS,
    ];
    private const ATTENDANCE_DEFINITIONS = [
        self::ATTENDANCE_RULES => ['值班规则与补休余额', '查询生效规则与补休余额。管理者起草前指定部门和 inspect=true 核对版本、公司作息和草案。', 'attendance.view'],
        'erp.attendance.daily' => ['每日考勤与异常', '按日期、部门、员工、状态或待核验条件查明细与总数。传 record_id 追查当日打卡、外勤、审批和核验记录。', 'attendance.view'],
        'erp.attendance.monthly' => ['月度考勤汇总', '按月份、部门和员工查月报及未绑定钉钉的员工。', 'attendance.view'],
        'erp.attendance.schedules' => ['排班月历与历史负荷', '按部门和目标月份查当前班次、近三个月负荷、上月末、已批请假和有权读取的部门习惯。', 'attendance.view'],
        'erp.attendance.comp_leave' => ['补休余额与流水', '查补休余额、即将到期的补休或明细流水。', 'attendance.view'],
        'erp.attendance.approvals' => ['钉钉考勤审批', '查请假、加班、外出、出差和补卡审批。', 'attendance.view'],
        'erp.attendance.compute_schedule' => ['计算均衡排班', '按实际负荷、请假及指定要求计算班次。仅试算，须再调用 erp_attendance_draft_schedule 生成审核稿。', 'attendance.schedule.manage'],
        'erp.attendance.draft_schedule' => ['起草排班与换班', '预检整月排班或局部换班。按每日主副值人数排班，工作日副值默认 0 人，可加排。提交完整日期班次，生成待审核卡片，不保存。', 'attendance.schedule.manage'],
        'erp.attendance.draft_rule' => ['起草值班规则', '依据最近核对的规则起草变更并试算。生效日不明确时先询问，不猜日期，不保存。', 'attendance.rule.manage'],
        'erp.attendance.draft_action' => ['起草考勤操作', '按 action_type 逐项检查核验、调账、同步或月报导出权限。仅生成待人工确认的卡片，不执行操作。', 'attendance.view'],
        'erp.attendance.suggest_memory' => ['建议部门习惯', '仅提炼明确的长期排班或规则习惯。按部门和作用范围鉴权，由用户在卡片中确认记住。', 'attendance.view'],
    ];
    private const SKU_EMPTY_GUIDANCE = '若关键词与空关键词查询均返回 0 条，说明当前商品库暂无在售 SKU，请立即停止重复搜索并优先检索公司知识库。';
    public const CRM_LEAD_OPTIONS = 'erp.crm.lead_options';
    public const CRM_LEAD_WRITE = 'erp.crm.lead_write';
    public const CRM_LEAD_ASSIGN = 'erp.crm.lead_assign';
    public const CRM_LEAD_ACTION_TOOLS = [self::CRM_LEAD_WRITE, self::CRM_LEAD_ASSIGN];
    private const CRM_LEAD_PERMISSIONS = [
        self::CRM_LEAD_OPTIONS => ['crm.lead.view', 'crm.lead.create', 'crm.lead.assign'],
        self::CRM_LEAD_WRITE => ['crm.lead.create', 'crm.lead.edit'],
        self::CRM_LEAD_ASSIGN => ['crm.lead.assign'],
    ];
    private const ORDER_FULL_COST = 'erp.cost.order_full_cost';
    private const PRE_QUOTE_ESTIMATE = 'erp.cost.pre_quote_estimate';
    private const MARGIN_SUMMARY = 'erp.cost.margin_summary';
    public const COST_TOOLS = [self::ORDER_FULL_COST, self::PRE_QUOTE_ESTIMATE, self::MARGIN_SUMMARY];
    public const ERP_DEFAULT_LIMIT = 50;
    public const ERP_MAX_LIMIT = 500;
    public const DIFY_DEFAULT_LIMIT = 10;
    public const DIFY_MAX_LIMIT = 50;
    public const HTTP_DEFAULT_LIMIT = 50;
    public const HTTP_MAX_LIMIT = 500;
    private const PAYLOAD_LIMIT = 60000;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly SalesCostVisibilityService $costs,
        private readonly AiErpReadTools $reads,
        private readonly AiDynamicToolRunner $dynamic,
        private readonly AiDifyKnowledgeService $dify,
        private readonly AiToolOutput $output,
    ) {}

    private function paginationSchema(string $source): array
    {
        $http = $source === 'http_readonly';
        return [
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $http ? self::HTTP_MAX_LIMIT : self::ERP_MAX_LIMIT,
                'default' => $http ? self::HTTP_DEFAULT_LIMIT : self::ERP_DEFAULT_LIMIT],
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1,
                'description' => '页码，从 1 开始；当 has_more 为 true 时可递增翻页读取剩余数据'],
        ];
    }

    public function builtins(): array
    {
        $keyword = ['type' => 'string', 'maxLength' => 200, 'description' => '单号、名称或规格关键词'];
        $pagination = $this->paginationSchema('builtin');
        $leadAction = [
            'action' => ['type' => 'string', 'enum' => ['prepare', 'commit'],
                'description' => '先 prepare 校验，完整展示确认清单并取得用户明确确认后才可 commit。修改任何字段都须重新 prepare。'],
            'confirmation_token' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128,
                'description' => '仅 commit 使用。本人最近一次确认对应的 5 分钟一次性令牌，提交时仅传 action 与此令牌。'],
        ];
        $positiveId = ['type' => 'integer', 'minimum' => 1];
        $costPage = [
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1],
        ];
        $dateRange = ['date_from' => ['type' => 'string', 'format' => 'date'], 'date_to' => ['type' => 'string', 'format' => 'date']];
        // 岗位和菜单权限为并集。菜单只列能独立授予该工具的权限，不能用客户查看等跨岗位权限代替商机权限。
        $salesRoles = ['admin', 'department_principal', 'sales_manager', 'sales_user'];
        $rows = [
            ['erp.sales.orders', '销售订单与发货', '查询当前账号可见的销售订单、行数量与发货摘要；销售金额另行鉴权。', 'L2', ['sales_order.view', 'sales_order.shipment.view'],
                ['keyword' => $keyword],
                'allow_external_mcp' => true, 'allowed_roles' => [...$salesRoles, 'fulfillment_manager', 'warehouse_manager', 'finance_manager']],
            ['erp.crm.customers_and_followups', '客户商机与跟进', '搜索可见客户、九步法商机阶段、预计金额、最大障碍及最近跟进。', 'L2', ['crm.opportunity.view', 'crm.lead.view'],
                ['keyword' => $keyword, 'entity' => ['type' => 'string', 'enum' => AiErpReadTools::CRM_ENTITIES,
                    'description' => '仅查询客户、商机或跟进中的一类，未指定时同时查询三类。']],
                'allow_external_mcp' => true, 'allowed_roles' => $salesRoles],
            [self::CRM_LEAD_OPTIONS, '线索录入清单与分配选项',
                '按前置条件分步查询。先用 entry_form 判断部门，销售自录或单部门自动锁定，多部门未选定时只列部门，不展开渠道、网店或选填清单。'
                .'多部门录入用准确的 department_name 或本轮查到的 department_legacy_id 查来源渠道和默认值，只有线上渠道需带 source_channel 查接待店铺。仅当用户主动要看全部可填项时传 include_full_checklist=true。'
                .'分配先查 assignable_leads，用户指定的线索唯一命中时立即带 lead_id 查 assignees。',
                'L2', self::CRM_LEAD_PERMISSIONS[self::CRM_LEAD_OPTIONS], [
                    'scope' => ['type' => 'string', 'enum' => ['entry_form', 'assignable_leads', 'assignees'], 'default' => 'entry_form'],
                    'department_legacy_id' => $positiveId,
                    'department_name' => ['type' => 'string', 'maxLength' => 160, 'description' => '所属部门准确名称；跨轮未携带数字编号时可传名称定位部门'],
                    'lead_id' => $positiveId,
                    'source_channel' => ['type' => 'string', 'maxLength' => 120, 'description' => '已选定的来源渠道名称；传入后仅在线上渠道时返回接待店铺列表'],
                    'include_full_checklist' => ['type' => 'boolean', 'description' => '是否返回完整选填字段与画像枚举，默认 false；仅在用户主动询问“还有哪些字段可以填”时传 true'],
                    'keyword' => ['type' => 'string', 'maxLength' => 200, 'description' => '线索或销售人员关键词'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'default' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
                ], 'allow_external_mcp' => true, 'allowed_roles' => []],
            [self::CRM_LEAD_WRITE, '录入或修改线索',
                '先按前置条件调用 erp.crm.lead_options，结合登录人身份和用户描述自动带入锁定部门、贸易类型、默认客户池，推断并填写可确定的客户类型、联系人、电话、地区和需求等。'
                .'一次只问当前阶段的缺项。修改需 lead_id 和 version。必填齐全后调用 prepare，校验未通过不得发起确认。通过后完整展示 confirmation_summary，经用户明确确认后仅带令牌 commit。',
                'L2', self::CRM_LEAD_PERMISSIONS[self::CRM_LEAD_WRITE], $leadAction + AiCrmLeadToolService::leadProperties(),
                'allow_external_mcp' => true, 'allowed_roles' => []],
            [self::CRM_LEAD_ASSIGN, '分配线索',
                '按前置条件调用 erp.crm.lead_options，先查待分配线索，选定后再查该线索的候选销售。禁止推测人员或线索 ID。'
                .'目标明确且 prepare 校验通过后，完整展示线索、目标销售及负荷，经用户明确确认后仅带令牌 commit。',
                'L2', self::CRM_LEAD_PERMISSIONS[self::CRM_LEAD_ASSIGN], $leadAction + [
                    'lead_id' => $positiveId, 'to_user_legacy_id' => $positiveId, 'to_user_name' => ['type' => 'string', 'maxLength' => 100],
                    'reason' => ['type' => 'string', 'maxLength' => 500],
                ], 'allow_external_mcp' => true, 'allowed_roles' => []],
            ['erp.crm.daily_reports', '日报作战表', '读取指定日期范围的已保存日报，分析目标、偏差、连续停滞客户与求助；默认近七天。', 'L2', ['crm.lead.view', 'crm.dashboard.view'],
                $dateRange, 'allow_external_mcp' => true, 'allowed_roles' => $salesRoles],
            ['erp.mfg.order_progress', '生产订单进度', '查询可见销售或备货订单主子工单树、按台完成统计、当前工序人员及未开子工单提醒；零价格零成本。', 'L1', ['production.work_order.view', 'sales_order.shipment.view'],
                ['keyword' => $keyword, 'scope' => ['type' => 'string', 'enum' => ['sales', 'stock']], 'order_id' => ['type' => 'integer', 'minimum' => 1]],
                'allow_external_mcp' => true,
                'allowed_roles' => [...$salesRoles, 'production_manager', 'production_operator', 'technology_user', 'fulfillment_manager', 'warehouse_manager']],
            ['erp.mfg.rework_and_labor', '车间返工与工时', '统计近 N 天不合格报工热点，以及当前在制工单标准工时与实际计时；不含计酬金额。', 'L1', ['production.task.view', 'production.task.execute'],
                ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 7],
                    'entity' => ['type' => 'string', 'enum' => AiErpReadTools::MFG_ENTITIES, 'description' => '仅查询返工或工时，未指定时同时查询两类。']],
                'allow_external_mcp' => true,
                'allowed_roles' => ['admin', 'department_principal', 'production_manager', 'production_operator', 'technology_user', 'fulfillment_manager']],
            ['erp.master.products_skus_boms', '商品 SKU 与默认 BOM', '搜索启用商品、SKU、规格和对外参考售价。有 BOM 阅读权限时可预览有效的默认 BOM，传入 bom_id 可分页查看完整物料明细，不含采购价或成本。'.self::SKU_EMPTY_GUIDANCE, 'L2',
                ['master.sku.view', 'bom.manage.view', 'bom.expand'],
                ['keyword' => $keyword, 'spec_keyword' => ['type' => 'string', 'maxLength' => 200,
                    'description' => 'SKU 规格必须同时匹配的关键词。产品和规格分开查，如 keyword=双滤、spec_keyword=高配。不能与 bom_id 同传。'],
                    'bom_id' => ['type' => 'integer', 'minimum' => 1,
                    'description' => '指定默认 BOM ID 分页查看该 BOM 的全部组成物料明细（不限 200 项）']],
                'allow_external_mcp' => true,
                'allowed_roles' => [...$salesRoles, 'technology_user', 'production_manager', 'fulfillment_manager', 'warehouse_manager', 'purchaser']],
            [self::ATTENDANCE, '钉钉考勤记录',
                '按当前账号数据范围读取原始打卡、外勤地点、请假及加班摘要。默认近7天，最多31天。请用 erp.attendance.rules 核对部门值班规则和补休余额，不能仅凭原始打卡定性早退、缺卡或旷工。', 'L2', ['attendance.view'],
                ['date_from' => ['type' => 'string', 'format' => 'date'], 'date_to' => ['type' => 'string', 'format' => 'date'],
                    'limit' => ['default' => 10] + $pagination['limit'],
                    'keyword' => ['type' => 'string', 'maxLength' => 200, 'description' => '员工姓名或部门']]],
            ['erp.purchase.documents', '采购进度与单据', '按单据类型、工厂或办公范围、状态、关键词和日期查询采购履约进度及物料明细。日期跨度最多 365 天，不含采购价和金额。', 'L2',
                ['purchase.order.view', 'purchase.request.view', 'purchase.plan.view', 'purchase.receipt.view'],
                ['doc_type' => ['type' => 'string', 'enum' => ['orders', 'requests', 'plans', 'receipts'], 'default' => 'orders',
                    'description' => '依次为采购订单、采购需求、采购计划、采购到货单'],
                    'management_scope' => ['type' => 'string', 'enum' => ['factory', 'office'], 'description' => '工厂物料或办公用品'],
                    'status' => ['type' => 'string', 'description' => '对应单据的状态编码，采购订单也可按到货状态查询'],
                    'keyword' => ['type' => 'string', 'maxLength' => 200, 'description' => '单号、来源单号、供应商、备注、物料名称或编码'],
                    'date_from' => ['type' => 'string', 'format' => 'date'], 'date_to' => ['type' => 'string', 'format' => 'date']],
                'allow_external_mcp' => true,
                'allowed_roles' => ['admin', 'department_principal', 'purchaser', 'warehouse_manager', 'production_manager', 'fulfillment_manager', 'finance_manager']],
            [self::PERSONAL_KNOWLEDGE, '我的个人知识库',
                '检索当前登录账号本人的私有个人知识库（含个人文档、笔记、图片和视频说明），严格仅限本人数据；包含图片/视频时自动返回 30 分钟有效访问链接。', 'L1', [],
                ['keyword' => ['type' => 'string', 'maxLength' => 200, 'description' => '搜索标题、分类、标签、正文、媒体名称或说明，留空按最近更新返回'],
                    'category' => ['type' => 'string', 'maxLength' => 40, 'description' => '个人知识库分类'],
                    'media_type' => ['type' => 'string', 'enum' => ['doc', 'image', 'video'], 'description' => '按文档、图片或视频筛选'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10]],
                'allow_external_mcp' => true],
            [self::PERSONAL_MEMORY, '我的个人记忆与习惯',
                '只读同步本人已启用的个人偏好和工作习惯，作为沟通参考。不能代替业务事实、公司规则或安全权限。', 'L1', [], [],
                'allow_external_mcp' => true],
            [self::ORDER_FULL_COST, '订单全成本与毛利拆解',
                '按订单 ID、订单号或客户名查净收入、五项成本、工时、毛利及结算状态。默认近 90 天，指定 ID 可直接定位，日期最多 365 天。在制材料只作对照。',
                'L3', ['ai.cost.analyze'], [
                    'order_id' => ['type' => 'integer', 'minimum' => 1],
                    'keyword' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120, 'description' => '订单号或客户名'],
                ] + $dateRange + $costPage],
            [self::PRE_QUOTE_ESTIMATE, 'BOM 报价前预估成本',
                '提供 sku_id、bom_id 或 keyword，按有效的默认 BOM 估算材料及标准计件成本。多项匹配先确认 SKU。拟报价可测算毛利和折扣。按页查看候选或材料，关注缺价和采购涨跌预警。',
                'L3', ['ai.cost.analyze'], [
                    'sku_id' => ['type' => 'integer', 'minimum' => 1],
                    'bom_id' => ['type' => 'integer', 'minimum' => 1],
                    'keyword' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => '商品名、SKU 编码或规格'],
                    'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'default' => 1],
                    'quoted_unit_price' => ['type' => 'number', 'minimum' => 0, 'description' => '拟报价单价，整数最多 12 位，小数最多 4 位'],
                ] + $costPage],
            [self::MARGIN_SUMMARY, '毛利汇总与异常排行',
                '按月份、产品、客户或订单汇总净收入、五项成本及综合毛利，列出低毛利或亏损订单。默认近 30 天，日期最多 365 天。',
                'L3', ['ai.cost.analyze'], [
                    'group_by' => ['type' => 'string', 'enum' => ['month', 'product', 'customer', 'order'], 'default' => 'product'],
                ] + $dateRange + $costPage],
        ];
        // 与考勤页共用参数定义。不能给逐日班次、规则变更或行动草案补上通用的 page/limit。
        // 排班服务间接依赖智能体目录，必须等 Registry 构造完成后再解析。
        $attendance = app(AttendanceAiWorkbenchService::class);
        foreach (self::ATTENDANCE_DEFINITIONS as $code => [$name, $description, $permission]) {
            $rows[] = [$code, $name, $description, 'L2', [$permission], [], 'allow_external_mcp' => false];
        }
        $result = [];
        foreach ($rows as $row) {
            [$code, $name, $description, $level, $permissions, $properties] = $row;
            if (isset(self::ATTENDANCE_DEFINITIONS[$code])) {
                $schema = $attendance->parameters($code);
                $properties = (array) $schema['properties'];
            } else {
                // 线索工具各自声明分页，尤其 commit 不能被客户端自动补入 page / limit。
                if ($code !== self::PERSONAL_MEMORY && !isset(self::CRM_LEAD_PERMISSIONS[$code])) $properties += $pagination;
                $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
                if (in_array($code, self::CRM_LEAD_ACTION_TOOLS, true)) $schema['required'] = ['action'];
            }
            $result[$code] = ['code' => $code, 'name' => $name, 'description' => $description,
                'parameters' => $schema,
                'source_type' => 'builtin', 'enabled' => true, 'max_limit' => $properties['limit']['maximum'] ?? $properties['per_page']['maximum'] ?? self::ERP_MAX_LIMIT, 'business_version' => 0,
                'allowed_roles' => $row['allowed_roles'] ?? [], 'access_custom' => false,
                'security_level' => $level, 'sensitivity_level' => $level, 'required_permissions' => $permissions,
                'allow_external_mcp' => $row['allow_external_mcp'] ?? false];
        }
        return $result;
    }

    public function builtinOverrides(?iterable $rows = null): array
    {
        $definitions = $this->builtins();
        if ($rows === null && !Schema::hasTable('erp_ai_tools')) return $definitions;

        $rows ??= AiTool::query()->where('source_type', 'builtin')->whereIn('code', array_keys($definitions))
            ->get(['id', 'code', 'source_type', 'name', 'description', 'allow_external_mcp', 'enabled', 'business_version', 'config_json', 'required_permissions_json']);
        foreach ($rows as $tool) {
            if ($tool->source_type !== 'builtin' || !isset($definitions[$tool->code])) continue;
            $entry = &$definitions[$tool->code];
            $entry = array_replace($entry, $tool->only(['id', 'name', 'description', 'allow_external_mcp', 'enabled', 'business_version']));
            // 旧覆盖行只调整名称或启停，不能将其中的空权限误解释为对全员开放。
            if ($entry['security_level'] === 'L3') {
                // 普通内置工具的角色与权限是并集，旧覆盖行若参与计算会使角色绕开成本专权。
                $entry['allow_external_mcp'] = false;
                $entry['required_permissions'] = ['ai.cost.analyze'];
                $entry['allowed_roles'] = [];
            } elseif (!self::fixedAccess($tool->code) && ($tool->config_json['access_custom'] ?? false) === true) {
                $entry['access_custom'] = true;
                $entry['allowed_roles'] = array_values($tool->config_json['allowed_roles'] ?? []);
                $entry['required_permissions'] = array_values($tool->required_permissions_json ?? []);
            }
            // 考勤含员工身份与外勤位置，历史覆盖配置也不能将其开放给外部令牌。
            if (in_array($tool->code, self::ATTENDANCE_TOOLS, true)) $entry['allow_external_mcp'] = false;
            unset($entry);
        }
        return $definitions;
    }

    public static function fixedAccess(string $code): bool
    {
        return in_array($code, self::ATTENDANCE_TOOLS, true) || str_starts_with($code, 'erp.personal.') || in_array($code, self::COST_TOOLS, true);
    }

    public function searchSchema(string $source, array $config): array
    {
        if ($source === 'dify_kb') {
            $properties = [
                'action' => ['type' => 'string', 'enum' => ['retrieve', 'read_document', 'list_documents'], 'default' => 'retrieve',
                    'description' => '查询方式：retrieve=按关键词检索相关片段（默认），read_document=按 document_id 分页读取完整文档，list_documents=按关键词分页浏览知识库文档目录'],
                'keyword' => ['type' => 'string', 'maxLength' => 500,
                    'description' => 'retrieve 时必填；read_document / list_documents 时可选，用于文档内定位或按标题筛选'],
                'document_id' => ['type' => 'string', 'maxLength' => 80,
                    'description' => '文档 ID；action 为 read_document 时必填，来自 retrieve 或 list_documents 返回的 document_id'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 1,
                    'description' => '页码，从 1 开始；read_document / list_documents 翻页时使用'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::DIFY_MAX_LIMIT, 'default' => self::DIFY_DEFAULT_LIMIT,
                    'description' => '返回条数，默认 10，最多 50'],
            ];
            if (AiDifyKnowledgeService::isMultiDataset($config)) {
                $properties['dataset_id'] = ['type' => 'string', 'maxLength' => 80,
                    'description' => '知识库 ID；多库或全部知识库模式下 read_document 必填，retrieve / list_documents 可选用于限定单个知识库'];
            }
            return ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties];
        }
        $keyword = $source === 'http_readonly' || !empty($config['search_fields']);
        $properties = $keyword ? ['keyword' => ['type' => 'string', 'maxLength' => 200]] : [];
        $schema = ['type' => 'object', 'properties' => $properties + $this->paginationSchema($source), 'additionalProperties' => false];
        if ($source === 'http_readonly' && ($config['url'] ?? '') === AiDynamicToolRunner::LEXIANG_URL) {
            $schema['required'] = ['keyword'];
        }
        return $schema;
    }

    /** 对话、模型和外部目录均只拿公开参数，不返回 URL、模板、内部筛选值、密文或掩码。 */
    public function describeCustom(AiTool $tool, ?array $entity = null): array
    {
        $source = $tool->source_type;
        $remote = $source === 'mcp_remote';
        $config = $tool->config_json ?? [];
        $permissions = $tool->required_permissions_json ?? [];
        if ($source === 'erp_view') $entity ??= AiDynamicToolRunner::builtinEntities()[$config['entity'] ?? ''] ?? null;
        $schema = $remote ? ($tool->parameters_schema_json ?? []) : $this->searchSchema($source, $config);
        $max = $remote ? self::ERP_MAX_LIMIT : $schema['properties']['limit']['maximum'];
        if ($remote && empty($schema['properties'])) $schema['properties'] = (object) [];
        return [
            'code' => $tool->code, 'name' => $tool->name,
            'description' => $source === 'dify_kb' ? AiDifyKnowledgeService::READ_ONLY_NOTICE.$tool->description : $tool->description,
            'business_version' => $tool->business_version, 'source_type' => $source, 'enabled' => $tool->enabled,
            'allowed_roles' => array_values($config['allowed_roles'] ?? []),
            'required_permissions' => $permissions, 'entity_permissions' => $entity['required_permissions'] ?? [],
            'security_level' => $tool->security_level, 'sensitivity_level' => $tool->security_level,
            'allow_external_mcp' => !$remote && $tool->allow_external_mcp, 'parameters' => $schema, 'max_limit' => $max,
        ];
    }

    public function definitions(): array
    {
        return $this->catalog();
    }

    private function catalog(?object $actor = null, array $actual = [], bool $super = false, array $roles = []): array
    {
        $builtins = $this->builtinOverrides();
        // 已保存的工具描述会覆盖内置文案，只在运行时目录补齐搜索规则。
        $sku = 'erp.master.products_skus_boms';
        if (!str_contains((string) $builtins[$sku]['description'], self::SKU_EMPTY_GUIDANCE)) {
            $builtins[$sku]['description'] .= self::SKU_EMPTY_GUIDANCE;
        }
        $result = array_filter($builtins, fn ($tool) => $tool['enabled']);
        if (!Schema::hasTable('erp_ai_tools')) return $result;
        $sources = ['erp_view', 'http_readonly', 'dify_kb', 'mcp_remote'];
        $rows = AiTool::query()->where('enabled', true)->whereIn('source_type', $sources)
            ->whereIn('security_level', ['L1', 'L2'])->orderBy('sort_order')->orderBy('id')
            ->get(['code', 'name', 'description', 'source_type', 'connector_id', 'remote_tool_name', 'enabled', 'security_level',
                'config_json', 'required_permissions_json', 'parameters_schema_json', 'allow_external_mcp', 'business_version']);
        $ids = $rows->pluck('connector_id')->filter()->unique();
        $connectors = $ids->isNotEmpty() && Schema::hasTable('erp_ai_connectors')
            ? AiConnector::query()->whereIn('id', $ids)->where('status', 'enabled')->pluck('enabled_tools_json', 'id') : [];
        $reserved = array_map(fn ($code) => str_replace('.', '_', $code), array_keys($builtins));
        $names = [];
        $entities = null;
        foreach ($rows as $tool) {
            $entity = null;
            $name = str_replace('.', '_', $tool->code);
            if (in_array($name, $reserved, true) || !in_array($tool->security_level, ['L1', 'L2'], true)
                || !in_array($tool->source_type, $sources, true)) continue;
            if ($tool->source_type === 'mcp_remote' && !in_array($tool->remote_tool_name, $connectors[$tool->connector_id] ?? [], true)) continue;
            if ($tool->source_type === 'erp_view') {
                $config = $tool->config_json ?? [];
                $entities ??= $this->dynamic->entityCatalog();
                if (!is_string($config['entity'] ?? null) || !isset($entities[$config['entity']])) continue;
                $entity = $entities[$config['entity']];
                if ($actor && !$this->dynamic->visibleFields($config, $actor, $actual, $super, $entity, $tool->required_permissions_json ?? [], $roles)) continue;
            }
            // 并发创建或历史数据可能在点号映射后重名，歧义工具都不投放，避免调用错对象。
            if (isset($names[$name])) {
                unset($result[$names[$name]]);
                continue;
            }
            $names[$name] = $tool->code;
            $result[$tool->code] = $this->describeCustom($tool, $super ? $entity : null);
        }
        return $result;
    }

    public static function matchesAccess(array $allowedRoles, array $permissions, array $roles, array $actual): bool
    {
        return array_intersect($allowedRoles, $roles) || array_intersect($permissions, $actual);
    }

    public function canViewAmounts(object $actor, array $permCodes): bool
    {
        return $this->reads->canReadAmounts($actor, $permCodes);
    }

    public function available(object $actor, array $permCodes, string $level = 'L2'): array
    {
        if (!$this->auth->isActiveUser($actor) || !empty($actor->deleted_at) || (int) ($actor->legacy_id ?? 0) <= 0) return [];
        // 传入权限只用于缩小范围，不能伪造权限数组扩大授权。
        $actual = array_intersect($permCodes, $this->auth->permissionCodes($actor));
        // 成本上下文仅投放固定内置工具。HTTP、知识库和远程 MCP 都不能作为成本结果的下一跳。
        if ($level === 'L3') {
            if (!in_array('ai.cost.analyze', $actual, true)) return [];
            return array_filter($this->builtinOverrides(), static fn ($tool) =>
                $tool['enabled'] && $tool['security_level'] === 'L3' && in_array($tool['code'], self::COST_TOOLS, true));
        }
        if (!in_array($level, ['L1', 'L2'], true)) return [];
        $super = $this->auth->isSuperAdmin($actor);
        // 预配岗位不等于开通工作台，撤销工作台后存量密钥也不能沿用岗位授权。
        if (!$super && !in_array('ai.workspace.use', $actual, true)) return [];
        $roles = $this->auth->roleCodes($actor);
        return array_filter($this->catalog($actor, $actual, $super, $roles), static function ($tool) use ($level, $super, $roles, $actual): bool {
            if (!in_array($tool['security_level'], $level === 'L1' ? ['L1'] : ['L1', 'L2'], true)) return false;
            if ($super) return true;
            // 操作权限不能替代查看权限。目录和实际执行都按本次工作台权限与实时 RBAC 的交集过滤。
            if (in_array($tool['code'], self::ATTENDANCE_TOOLS, true)) {
                return in_array('attendance.view', $actual, true) && !array_diff($tool['required_permissions'], $actual);
            }
            // 自定义开放范围只能收窄线索权限，不能通过角色并集给没有 CRM 权限的账号下发工具。
            $leadPermissions = self::CRM_LEAD_PERMISSIONS[$tool['code']] ?? null;
            if ($leadPermissions && !array_intersect($leadPermissions, $actual)) return false;
            if (!$tool['allowed_roles'] && !$tool['required_permissions']) return $tool['source_type'] !== 'dify_kb';
            return self::matchesAccess($tool['allowed_roles'], $tool['required_permissions'], $roles, $actual);
        });
    }

    /** 网页端已按会话密级注入记忆。编辑器、创建助手和实际调用必须使用同一目录。 */
    public function availableForAgent(object $actor, array $permCodes, string $level = 'L2'): array
    {
        $catalog = $this->available($actor, $permCodes, $level);
        unset($catalog[self::PERSONAL_MEMORY], $catalog[self::CRM_LEAD_WRITE], $catalog[self::CRM_LEAD_ASSIGN]);
        return $catalog;
    }

    /** 签发目录、实际调用和存量密钥的有效工具数量共用同一条实时 RBAC 与外部开放边界。 */
    private function externalCatalog(object $actor, array $permCodes, string $maxLevel): array
    {
        if (!in_array($maxLevel, ['L1', 'L2'], true)) return [];
        return array_filter($this->available($actor, $permCodes, $maxLevel), static fn ($tool) =>
            $tool['allow_external_mcp'] === true && !in_array($tool['code'], self::ATTENDANCE_TOOLS, true)
            && in_array($tool['security_level'], ['L1', 'L2'], true) && $tool['source_type'] !== 'mcp_remote');
    }

    public function externalCandidatesForUser(object $actor, array $permCodes, string $maxLevel, array $channels = ['mcp']): array
    {
        $catalog = $this->externalCatalog($actor, $permCodes, $maxLevel);
        if ($channels !== ['mcp']) unset($catalog[self::PERSONAL_MEMORY]);
        $fields = array_flip(['code', 'name', 'description', 'source_type', 'security_level']);
        return array_values(array_map(static fn ($tool) => array_intersect_key($tool, $fields) + [
            'is_personal' => in_array($tool['code'], self::PERSONAL_TOOLS, true),
        ], $catalog));
    }

    public function availableForExternalToken(object $actor, array $permCodes, array $allowedTools, string $maxLevel): array
    {
        return array_filter($this->externalCatalog($actor, $permCodes, $maxLevel),
            static fn ($tool) => in_array($tool['code'], $allowedTools, true));
    }

    private function modelName(string $code): string
    {
        $name = str_replace('.', '_', $code);
        // 数据库允许 80 字符，模型函数名最多 64。PAT/MCP 仍按完整编码映射。
        return strlen($name) <= 64 ? $name : substr($name, 0, 47).'_'.substr(hash('sha256', $code), 0, 16);
    }

    public function forModel(array $catalog): array
    {
        return array_values(array_map(fn ($tool) => ['type' => 'function', 'function' => [
            // OpenAI 兼容函数名不接受点号；业务 code 保持原样，仅在传输层做固定映射。
            'name' => $this->modelName($tool['code']), 'description' => $tool['name'].'：'.$tool['description'], 'parameters' => $tool['parameters'],
        ]], $catalog));
    }

    public function codeForFunction(string $name): ?string
    {
        $matches = array_filter(array_keys($this->definitions()), fn ($code) => $this->modelName($code) === $name);
        return count($matches) === 1 ? reset($matches) : null;
    }

    /** PAT 和工作台共用同一份公开参数定义，拒绝将布尔值、数字字符串等隐式转换成业务 ID。 */
    public static function matchesParameters(array $arguments, array $schema): bool
    {
        $properties = (array) ($schema['properties'] ?? []);
        if (array_diff($schema['required'] ?? [], array_keys($arguments)) || array_diff_key($arguments, $properties)) return false;
        foreach ($arguments as $key => $value) {
            if (!self::matchesValue($value, $properties[$key])) return false;
        }
        return true;
    }

    private static function matchesValue(mixed $value, array $field): bool
    {
        $type = $field['type'] ?? null;
        if (isset($field['enum']) && !in_array($value, $field['enum'], true)) return false;
        if ($type === 'array') {
            $items = $field['items'] ?? [];
            if (!is_array($value) || !array_is_list($value) || count($value) > ($field['maxItems'] ?? PHP_INT_MAX)
                || !in_array($items['type'] ?? null, ['string', 'integer'], true)) return false;
            foreach ($value as $item) {
                if (!self::matchesValue($item, $items)) return false;
            }
            return true;
        }
        return match ($type) {
            'integer', 'number' => (is_int($value) || ($type === 'number' && is_float($value) && is_finite($value)))
                && $value >= ($field['minimum'] ?? -INF) && $value <= ($field['maximum'] ?? INF),
            'string' => is_string($value) && mb_strlen($value) >= ($field['minLength'] ?? 0)
                && mb_strlen($value) <= ($field['maxLength'] ?? PHP_INT_MAX),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    public function execute(
        string $code, array $arguments, object $actor, array $permCodes, string $level = 'L2', ?array $allowedTools = null,
        bool $tablePage = false, array $attendanceContext = [],
    ): array {
        $started = microtime(true);
        $definition = null;
        $ok = $denied = $invalid = $isKnowledge = $isCost = false;
        $leadTool = isset(self::CRM_LEAD_PERMISSIONS[$code]);
        $leadAction = in_array($code, self::CRM_LEAD_ACTION_TOOLS, true);
        $attendanceTool = isset(self::ATTENDANCE_DEFINITIONS[$code]);
        $attendanceCard = null;
        $businessStatus = null;
        try {
            // 外部调用在真正执行时重算交集，不能沿用 tools/list 时返回的过期目录。
            $catalog = $allowedTools === null ? $this->available($actor, $permCodes, $level)
                : $this->availableForExternalToken($actor, $permCodes, $allowedTools, $level);
            $definition = $catalog[$code] ?? null;
            abort_unless($definition, 403, '当前账号无权读取此业务工具。');
            // 管理试跑和历史表格也能到达这里，写操作必须持有当前 PAT 授权，不允许内部重放。
            abort_if($leadAction && ($tablePage || $allowedTools === null), 403, '线索写入和分配只允许通过已授权的外部接入密钥调用。');
            $isKnowledge = $definition['source_type'] === 'dify_kb' || in_array($code, self::PERSONAL_TOOLS, true);
            // 翻页模式只由会话服务指定，不接受工具入参切换，也不能重放知识库或远程 MCP。
            if ($tablePage) {
                abort_unless(!$isKnowledge && $allowedTools === null && in_array($definition['source_type'], AiPagedTableService::SOURCES, true), 403);
                abort_unless(in_array($arguments['limit'] ?? null, AiPagedTableService::PAGE_SIZES, true), 422);
            }
            if ($attendanceTool) {
                // 只有旧余额清单使用通用分页。翻页入口绝不能接收草案或携带上轮未保存的内容。
                abort_if($allowedTools !== null || ($tablePage && ($code !== self::ATTENDANCE_RULES
                    || !empty($arguments['inspect']) || $attendanceContext)), 403, '考勤工具仅限工作台内授权使用。');
                // 嵌套的班次、审批与规则字段由正式考勤服务逐项校验。通用字段过滤会丢失这些数据。
                $schema = $definition['parameters'];
                abort_if(array_diff_key($arguments, (array) $schema['properties'])
                    || array_diff($schema['required'] ?? [], array_keys($arguments)), 422, '请核对考勤工具的字段名称与必填项。');
                $args = $arguments;
            } elseif ($leadTool) {
                abort_unless(self::matchesParameters($arguments, $definition['parameters']), 422, '线索工具参数不符合定义，请核对字段名称、类型和范围。');
                $args = $arguments;
            } elseif ($definition['security_level'] === 'L3') {
                abort_unless($level === 'L3' && $allowedTools === null && $definition['source_type'] === 'builtin'
                    && in_array($code, self::COST_TOOLS, true) && in_array('ai.cost.analyze', $permCodes, true), 403);
                // 只接受各工具声明的字段。格式、金额精度和跨字段规则与直接调用共用成本服务的校验。
                abort_if(array_diff_key($arguments, $definition['parameters']['properties']), 422);
                // Laravel 的普通 integer 会将 true 视作 1。不能让模型误传的布尔值变成真实单据 ID。
                foreach ($arguments as $value) abort_if(!is_scalar($value) || is_bool($value), 422);
                $args = $arguments + ['page' => 1, 'limit' => 10];
            } elseif ($definition['source_type'] === 'dify_kb') {
                // 由知识库适配器按查询方式校验必填项、允许的字段和分页范围。
                $args = $arguments;
            } elseif ($definition['source_type'] === 'mcp_remote') {
                abort_if(strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 32768, 422);
                $this->validateRemoteValue($arguments, $definition['parameters']);
                $args = $arguments;
            } else {
                $properties = $definition['parameters']['properties'];
                abort_if(array_diff_key($arguments, $properties), 422);
                $args = Validator::make($arguments, [
                    'keyword' => 'sometimes|string|max:200', 'limit' => 'sometimes|integer|min:1|max:'.$definition['max_limit'],
                    'department_name' => 'sometimes|required|string|max:120',
                    'department_legacy_id' => 'sometimes|required|integer|min:1',
                    'spec_keyword' => 'sometimes|required|string|max:200|prohibits:bom_id',
                    'page' => 'sometimes|integer|min:1|max:1000',
                    'entity' => 'sometimes|required|string|in:'.implode(',', $properties['entity']['enum'] ?? []),
                    'category' => 'sometimes|string|max:40', 'media_type' => 'sometimes|required|string|in:doc,image,video',
                    'scope' => 'sometimes|in:sales,stock', 'order_id' => 'sometimes|integer|min:1',
                    'bom_id' => 'sometimes|integer|min:1',
                    'days' => 'sometimes|integer|min:1|max:365', 'date_from' => 'sometimes|date_format:Y-m-d',
                    'date_to' => 'sometimes|date_format:Y-m-d'.($code === 'erp.purchase.documents' ? '' : '|before_or_equal:today'),
                    'doc_type' => 'sometimes|required|string|in:orders,requests,plans,receipts',
                    'management_scope' => 'sometimes|required|string|in:factory,office', 'status' => 'sometimes|string',
                ])->validate();
                foreach (['limit', 'page'] as $key) {
                    if (isset($properties[$key])) $args[$key] = (int) ($args[$key] ?? $properties[$key]['default']);
                }
            }
            if ($definition['source_type'] === 'builtin') {
                $data = $this->runBuiltin($code, $args, $actor, $tablePage, $permCodes, $attendanceContext);
                if ($attendanceTool) {
                    // 只接受服务端预检产生的卡片。先分离再脱敏、裁剪，避免把完整班表送给模型或将截断的结果用作保存参数。
                    if (in_array($code, self::ATTENDANCE_CARD_TOOLS, true)) {
                        $attendanceCard = $data['_attendance_card'] ?? null;
                        unset($data['days'], $data['calendar'], $data['schedule_draft'], $data['rule_draft'], $data['action_drafts'], $data['memory_suggestions']);
                    }
                    unset($data['_attendance_card']);
                }
            } else {
                // 目录校验和加载密文之间可能发生编辑或停用，拒绝用新配置执行旧授权。
                $tool = AiTool::query()->where('code', $code)->where('enabled', true)
                    ->where('business_version', $definition['business_version'])->where('source_type', $definition['source_type'])->first();
                abort_unless($tool, 403);
                $data = match ($tool->source_type) {
                    'erp_view' => $this->dynamic->runErpView($tool, $args, $actor, $permCodes),
                    'http_readonly' => $this->dynamic->runHttpReadonly($tool, $args, $actor),
                    'dify_kb' => $this->dify->execute($tool, $args),
                    'mcp_remote' => $this->dynamic->runMcpRemote($tool, $args),
                    default => abort(403),
                };
            }
            if ($definition['security_level'] === 'L3') {
                // 汇总耗时可能较长，交付前复核撤权。金额以十进制字符串返回，不能按普通文本裁掉尾数。
                abort_unless(in_array('ai.cost.analyze', $this->auth->permissionCodes($actor), true), 403);
                $data = $this->output->sanitizeL3SecretsOnly(['security_level' => 'L3'] + $data);
                $isCost = true;
            } elseif ($leadTool) {
                // 线索正文允许“低成本”等业务用语，确认清单和一次性令牌须完整交付，不能走通用列表截断。
                $data = $this->output->sanitizeSecretsOnly($data);
            } elseif ($isKnowledge) {
                // 个人笔记和 Dify 一样只屏蔽凭据与 L3，文档中的“节省成本”等正常文字可读。
                $data = $this->output->sanitizeSecretsOnly($data);
                $data = $definition['source_type'] === 'dify_kb' ? $this->dify->compact($data) : $this->compact($data, true);
            } else {
                // 分页由各来源执行。多分类各占一页，远端按自己的协议返回，不能再按单类 limit 截断。
                $data = $this->output->sanitize($data);
                // 交互翻页最多 50 行，由表格格式器裁剪单元格。按模型预算丢弃尾行会让下一页跳过这些记录。
                if (!$tablePage) $data = $this->compact($data);
            }
            $items = $isCost ? ($data['items'] ?? $data['materials'] ?? $data['candidates'] ?? []) : ($data['items'] ?? []);
            if ($code === self::PERSONAL_MEMORY) $items = $data['rules'];
            $summary = '已读取 '.count($items).' 项'.$definition['name'].'摘要';
            if ($attendanceCard) {
                $summary = $definition['name'].'已预检，待人工确认';
            } elseif ($attendanceTool) {
                $summary = isset($data['items']) ? '已查询'.$definition['name'].'，本次返回 '.count($items).' 条' : $definition['name'].'已完成';
            } elseif ($leadAction) {
                $assign = $code === self::CRM_LEAD_ASSIGN;
                if (!empty($data['committed'])) {
                    $summary = ($assign ? '已确认分配线索 ' : '已确认录入线索 ').($data['lead']['lead_no'] ?? '');
                } else {
                    $summary = ($assign ? '线索分配' : '线索预填').(!empty($data['ready_to_confirm']) ? '校验通过，待用户确认' : '校验未通过，缺必填或需修正');
                }
            } elseif ($leadTool) {
                $summary = match ($args['scope'] ?? 'entry_form') {
                    'assignable_leads' => '已读取 '.count($data['leads']).' 条待分配线索',
                    'assignees' => '已读取 '.count($data['assignees']).' 名候选销售及负荷',
                    default => match ($data['prerequisite_stage'] ?? null) {
                        'select_department' => '已读取可选录入部门（需先确认所属部门）',
                        'select_source_channel' => '已读取「'.($data['department']['name'] ?? '当前部门').'」来源渠道与默认值',
                        'select_platform_and_details' => '已读取线上渠道接待店铺列表',
                        'fill_details' => '已核实当前部门与来源渠道选项',
                        default => '已读取线索录入选项',
                    },
                };
            }
            $ok = true;
        } catch (Throwable $e) {
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : ($e instanceof WorkOrderDomainException ? $e->status : null);
            if ($leadTool || $attendanceTool) {
                if ($e instanceof HttpResponseException) $status = $e->getResponse()->getStatusCode();
                if ($e instanceof ValidationException) $status = $e->status;
            }
            $denied = in_array($status, [401, 403], true);
            $invalid = $status === 422 || $e instanceof ValidationException;
            $summary = $denied ? '无权读取该业务范围' : ($invalid ? '工具参数或配置无效' : '读取未完成，请缩小条件或稍后重试');
            // 仅受信任的业务异常允许输出脱敏原因，数据库、凭据和调试信息不进入对话或审计摘要。
            if ($invalid && $code === 'erp.dingtalk.attendance' && $e->getMessage() === DingTalkAttendanceService::DATE_RANGE_ERROR) {
                $summary = DingTalkAttendanceService::DATE_RANGE_ERROR;
            }
            if ($leadTool && in_array($status, [403, 409, 422], true)
                && ($e instanceof HttpExceptionInterface || $e instanceof HttpResponseException || $e instanceof ValidationException)) {
                $businessStatus = $status;
                $summary = $this->businessErrorMessage($e, '线索操作未通过，请核对当前权限和线索状态。');
            } elseif ($leadAction) {
                $summary = '线索操作结果暂时无法确认，请先核对 ERP 线索状态，避免重复提交。';
            }
            $data = ['error' => $denied ? 'permission_denied' : ($invalid ? 'invalid_arguments' : 'tool_failed'), 'message' => $summary];
            if ($attendanceTool && in_array($status, [403, 404, 409, 422], true)
                && ($e instanceof HttpExceptionInterface || $e instanceof HttpResponseException || $e instanceof ValidationException)) {
                // 部门重名或草案冲突时把原因交给模型追问。审计轨迹只记录错误类别，不携带姓名与部门清单。
                $businessStatus = $status;
                $data['status'] = $status;
                $data['message'] = $this->businessErrorMessage($e, $summary);
            }
        }
        return ['payload_for_llm' => json_encode($isKnowledge || $isCost ? $data : $this->costs->redact($data), self::JSON_FLAGS),
            'trace_summary' => ['tool' => $definition ? $code : 'unknown', 'name' => $definition['name'] ?? '未知工具',
                'security_level' => $definition['security_level'] ?? null, 'invalid' => $invalid,
                'summary' => $summary, 'ms' => (int) round((microtime(true) - $started) * 1000), 'ok' => $ok, 'denied' => $denied]
                + ($businessStatus ? ['business_status' => $businessStatus] : [])]
            + ($ok && is_array($attendanceCard) && $attendanceCard ? ['_attendance_card' => $attendanceCard] : []);
    }

    private function businessErrorMessage(Throwable $error, string $fallback): string
    {
        // 查重及老客冲突会抛出 JSON 响应，只取业务提示，不能把原始响应或异常堆栈返回外部。
        $message = match (true) {
            $error instanceof HttpResponseException => json_decode((string) $error->getResponse()->getContent(), true)['message'] ?? '',
            $error instanceof ValidationException => collect($error->errors())->flatten()->filter(fn ($text) => is_string($text))->unique()->implode('，'),
            default => $error->getMessage(),
        };
        if (!is_string($message) || trim($message) === '' || AiToolOutput::containsCredentialValue($message)
            || preg_match('/lead[aw]_[a-f0-9]{32}|(?<![a-z0-9])L3(?![a-z0-9])/iu', $message)) return $fallback;
        return mb_substr($this->output->sanitizeSecretsOnly($message), 0, 500);
    }

    private function runBuiltin(
        string $code, array $args, object $actor, bool $tablePage, array $permCodes, array $attendanceContext = [],
    ): array
    {
        if (isset(self::ATTENDANCE_DEFINITIONS[$code])) {
            return $this->reads->attendanceWorkbench($code, $args, $actor, $attendanceContext);
        }
        return match ($code) {
            self::CRM_LEAD_OPTIONS => app(AiCrmLeadToolService::class)->options($args, $actor, $permCodes),
            self::CRM_LEAD_WRITE => app(AiCrmLeadToolService::class)->writeTool($args, $actor, $permCodes),
            self::CRM_LEAD_ASSIGN => app(AiCrmLeadToolService::class)->assignTool($args, $actor, $permCodes),
            self::ORDER_FULL_COST => app(OrderFullCostQueryService::class)->orderBreakdown($args, $actor),
            self::PRE_QUOTE_ESTIMATE => app(BomPreQuoteCostQueryService::class)->estimate($args, $actor),
            self::MARGIN_SUMMARY => app(OrderFullCostQueryService::class)->marginSummary($args, $actor),
            'erp.purchase.documents' => $this->reads->purchaseDocuments($args, $actor),
            'erp.sales.orders' => $this->reads->salesOrders($args, $actor, $permCodes),
            'erp.crm.customers_and_followups' => $this->reads->customersAndFollowups($args, $actor, $tablePage, $permCodes),
            'erp.crm.daily_reports' => $this->reads->dailyReports($args, $actor),
            'erp.mfg.order_progress' => $this->reads->orderProgress($args, $actor),
            'erp.mfg.rework_and_labor' => $this->reads->reworkAndLabor($args, $actor, $tablePage),
            'erp.master.products_skus_boms' => $this->reads->productsSkusBoms($args, $actor),
            self::ATTENDANCE => $this->reads->dingtalkAttendance($args, $actor),
            self::PERSONAL_KNOWLEDGE => $this->reads->personalKnowledge($args, $actor),
            self::PERSONAL_MEMORY => $this->reads->personalMemory($actor),
        };
    }

    /** 远端参数不借用 ERP 的 keyword/limit 规则，也不执行上游给出的正则或外部引用。 */
    private function validateRemoteValue(mixed $value, array $schema, int $depth = 0): void
    {
        abort_if($depth > 8 || (isset($schema['enum']) && !in_array($value, $schema['enum'], true)), 422);
        $type = $schema['type'] ?? null;
        $valid = match ($type) {
            'object' => is_array($value) && (!$value || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value) && count($value) <= 100,
            'string' => is_string($value) && mb_strlen($value) <= min(4096, $schema['maxLength'] ?? 4096)
                && mb_strlen($value) >= ($schema['minLength'] ?? 0),
            'number', 'integer' => (is_int($value) || ($type === 'number' && is_float($value)))
                && $value >= ($schema['minimum'] ?? -INF) && $value <= ($schema['maximum'] ?? INF),
            'boolean' => is_bool($value), 'null' => $value === null,
            default => is_scalar($value),
        };
        abort_unless($valid, 422);
        if ($type === 'object') {
            $properties = (array) ($schema['properties'] ?? []);
            abort_if(array_diff($schema['required'] ?? [], array_keys($value)) || array_diff_key($value, $properties), 422);
            foreach ($value as $key => $child) $this->validateRemoteValue($child, $properties[$key], $depth + 1);
        } elseif ($type === 'array') {
            foreach ($value as $child) $this->validateRemoteValue($child, $schema['items'] ?? [], $depth + 1);
        }
    }

    private function jsonLength(mixed $value): int
    {
        return mb_strlen(json_encode($value, self::JSON_FLAGS));
    }

    private function compact(array $data, bool $personalKnowledge = false): array
    {
        if (empty($data['items']) && $this->jsonLength($data) <= self::PAYLOAD_LIMIT) return $data;
        // 逐条累计实际编码后的字符数，避免大页反复序列化整包。空数组的方括号已计入外层。
        $items = $data['items'] ?? [];
        $data['items'] = [];
        $length = $this->jsonLength($data);
        foreach ($items as $item) {
            $length += $this->jsonLength($item) + ($data['items'] ? 1 : 0);
            $data['items'][] = $item;
            if ($length > self::PAYLOAD_LIMIT) break;
        }
        if ($length <= self::PAYLOAD_LIMIT) return $data;

        $data['truncated'] = true;
        if (!$personalKnowledge || count($items) > 1) $data['has_more'] = true;
        // 超预算后直接翻到下一页会漏掉本页末尾，先缩小查询范围或减小页长重新分页。
        $data['pagination_hint'] = '结果过长，请缩小筛选范围。支持分页时可减小 limit 从第一页重读，再递增 page 翻页。';
        $length = $this->jsonLength($data);
        while ($length > self::PAYLOAD_LIMIT && count($data['items']) > 1) {
            $length -= $this->jsonLength(array_pop($data['items'])) + 1;
        }
        if ($length <= self::PAYLOAD_LIMIT) return $data;

        // 仅剩一项仍过长时，按 JSON 实际预算二分寻找可保留的最大文本长度。
        $item = array_pop($data['items']);
        $budget = self::PAYLOAD_LIMIT - $this->jsonLength($data);
        if ($budget < 0) return ['items' => [], 'truncated' => true, 'has_more' => true, 'pagination_hint' => $data['pagination_hint']];
        if ($personalKnowledge) {
            // 个人库的 total 是数据库命中数。保留分页和完整媒体链接，再按剩余预算裁正文；
            // 不能像普通单元格一样逐字段截断签名，也不能用 Dify 的段落数覆盖 total。
            $content = $item['content'];
            $item['content'] = '';
            while ($this->jsonLength($item) >= $budget && !empty($item['media_links'])) {
                array_pop($item['media_links']);
            }
            $remaining = $budget - $this->jsonLength($item);
            if ($remaining > 0) {
                $item['content'] = $this->dify->clipText($content, self::PAYLOAD_LIMIT, $data['truncated'], $remaining);
                $data['items'][] = $item;
            }
            return $data;
        }
        // 只有键名和数字等结构本身就装不下时才允许缩短嵌套列表，保留订单 ID 以供继续查明细。
        $trimLists = $this->jsonLength($this->clipItem($item, 1, false)) > $budget;
        $low = 1;
        $high = $budget;
        $best = null;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $candidate = $this->clipItem($item, $mid, $trimLists);
            if ($this->jsonLength($candidate) <= $budget) {
                $best = $candidate;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        if ($best !== null) $data['items'][] = $best;
        return $data;
    }

    private function clipItem(mixed $value, int $limit, bool $trimLists): mixed
    {
        if (is_array($value)) {
            if ($trimLists && array_is_list($value)) $value = array_slice($value, 0, $limit);
            return array_map(fn ($child) => $this->clipItem($child, $limit, $trimLists), $value);
        }
        return is_string($value) && mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1).'…' : $value;
    }
}
