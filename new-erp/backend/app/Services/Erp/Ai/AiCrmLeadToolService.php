<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{CrmAttachment, CrmLead, SalesCustomer};
use App\Services\Erp\{AuthContextService, CustomerRegionService, TradePlatformApplicationService};
use App\Services\Erp\Crm\{
    CrmAssignmentAccessService, CrmAttachmentApplicationService, CrmBusinessLineOptions,
    CrmCurrencyService, CrmCustomerAccessService, CrmCustomerDedupeService, CrmCustomerPoolService,
    CrmLeadApplicationService, CrmNineStepCatalog, CrmPlatformIdentityService,
    CrmSalesStaffService, CrmSourceChannelService, CrmTeamApplicationService
};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\{Arr, Carbon, Str};
use Illuminate\Support\Facades\{Cache, DB, Validator};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** 工作台只读预填与外部确认共用同一份业务校验。正式写入只能经过原线索事务。 */
final class AiCrmLeadToolService
{
    private const CACHE_PREFIX = 'erp:ai:crm_confirm:';
    private const TTL = 300;
    private const KINDS = ['individual' => '个人', 'enterprise' => '企业'];
    private const REGION_LEVELS = ['province' => 1, 'city' => 2, 'district' => 3];

    public const LEAD_EXTRACTION_GUIDANCE = <<<'TEXT'
新增线索须全字段深度提取。出卡或调用 prepare 前回看同一客户的历轮对话、截图和本轮补充，逐项核对，对话里说过的有效信息一个都不许漏填，不能只写在正文或沟通内容里。
地区填到已知最细层级。省、市、区县、街道门牌分别填 province、city、district、detail_address。只有“四川”也必须填 province="四川省"，不能因缺市区而省略。只说“东北”不猜省份。系统自动匹配省级或更细的 region_id 并生成 full_address，勿猜编号或拼写完整地址。
提到预算或意向金额必须填数字 expected_amount，按元填写，不带单位或引号。同时从 purchasing_power 可选项匹配年采购力完整档名。预算一万或10000元填 10000 和“P1 0-5万”，10万对应“P2 5-20万”，30万对应“P3 20-50万”，60万对应“P4 50万以上”。
必须从客户群体、使用场景、原水特征、意向产品和核心诉求中提炼 2～5 个简短、不重复的客户标签，填入 customer_tags 数组，不能留空。例如农村自打井客户要反渗透设备和压力罐，填 ["农村自打井","反渗透设备","压力罐"]。只用本客户的事实，不照抄示例。
主动填齐能直接判断的 contact_name、contact_role、mobile、wechat、email、industry、customer_business_lines（只选本部门 business_lines 中匹配的名称，数组）、lead_type（如普通咨询、询价咨询）。demand_summary 简要概括需求，content 完整记录实际沟通详情，next_plan 给出下一步行动建议。确实没有依据的手机号、微信号、平台买家 ID 等才省略，不编造、不为选填项追问。
TEXT;

    private const LABELS = [
        'customer_kind' => '客户类型', 'customer_name' => '客户姓名 / 企业名称', 'customer_id' => '关联客户编号',
        'department_legacy_id' => '所属部门编号', 'department_name' => '所属部门', 'source_channel' => '来源渠道',
        'platform_legacy_id' => '接待店铺编号', 'platform_name' => '接待店铺', 'platform_buyer_id' => '平台买家ID',
        'contact_id' => '对接人编号', 'contact_name' => '对接人', 'contact_role' => '对接人身份',
        'mobile' => '手机', 'wechat' => '微信号', 'contact_value2' => '联系方式2', 'email' => '邮箱',
        'credit_code' => '统一社会信用代码', 'customer_business_lines' => '业务线', 'region_id' => '地区编号',
        'province' => '省', 'city' => '市', 'district' => '区县', 'detail_address' => '详细地址', 'full_address' => '完整地址',
        'customer_grade' => '客户等级', 'industry' => '行业', 'purchasing_power' => '年采购力',
        'customer_tags' => '客户标签', 'custom_tags' => '我的标签', 'customer_pool' => '客户池',
        'expected_amount' => '预计成交额', 'currency' => '币种', 'lead_type' => '线索类型', 'trade_type' => '贸易类型',
        'is_new_inquiry' => '是否新咨询', 'demand_summary' => '需求描述', 'content' => '沟通内容',
        'next_contact_at' => '下次联系时间', 'next_plan' => '下次计划', 'attachment_ids' => '沟通附件编号',
        'lead_id' => '线索编号', 'version' => '线索版本', 'mode' => '保存方式',
        'duplicate_confirmed' => '已核对疑似重复', 'duplicate_reason' => '重复仍需录入的原因',
        'new_demand_confirmed' => '已确认新增需求', 'review_note' => '核实说明',
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly CrmLeadApplicationService $leads,
        private readonly CrmAssignmentAccessService $access,
        private readonly CrmCustomerAccessService $customers,
        private readonly CrmSalesStaffService $staff,
        private readonly CrmTeamApplicationService $team,
        private readonly CrmSourceChannelService $channels,
        private readonly CrmCustomerPoolService $pools,
        private readonly CrmPlatformIdentityService $identities,
        private readonly CrmCustomerDedupeService $dedupe,
        private readonly CustomerRegionService $regions,
        private readonly AiToolOutput $output,
    ) {}

    /** 与 CrmLeadController::leadData 对齐。是否必填依提交方式、渠道与当前记录在预校验时判定。 */
    public static function leadProperties(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $properties = array_fill_keys(['lead_id', 'version', 'customer_id', 'contact_id', 'department_legacy_id', 'platform_legacy_id', 'region_id'], $id);
        $properties += [
            'mode' => ['type' => 'string', 'enum' => ['submit', 'draft']],
            'customer_kind' => ['type' => 'string', 'enum' => array_keys(self::KINDS)],
            'currency' => ['type' => 'string', 'maxLength' => 10],
            'expected_amount' => ['type' => 'number', 'minimum' => 0, 'maximum' => 9999999999999999],
            'attachment_ids' => ['type' => 'array', 'maxItems' => 30, 'items' => $id],
        ];
        foreach (['customer_business_lines', 'customer_tags', 'custom_tags'] as $key) {
            $properties[$key] = ['type' => 'array', 'maxItems' => $key === 'customer_business_lines' ? 20 : 30,
                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80]];
        }
        foreach (['is_new_inquiry', 'duplicate_confirmed', 'new_demand_confirmed'] as $key) {
            $properties[$key] = ['type' => 'boolean'];
        }
        foreach ([
            40 => ['customer_grade', 'purchasing_power', 'credit_code', 'next_contact_at'],
            80 => ['industry', 'contact_name', 'contact_role', 'mobile', 'contact_value2', 'wechat',
                'province', 'city', 'district', 'trade_type', 'lead_type', 'customer_pool'],
            120 => ['source_channel'],
            160 => ['customer_name', 'email', 'platform_buyer_id', 'department_name', 'platform_name'],
            500 => ['detail_address', 'full_address', 'duplicate_reason', 'review_note'],
            5000 => ['demand_summary', 'next_plan'],
            100000 => ['content'],
        ] as $max => $keys) {
            $properties += array_fill_keys($keys, ['type' => 'string', 'maxLength' => $max]);
        }
        foreach (self::LABELS as $key => $label) $properties[$key]['description'] = $label;
        return $properties;
    }

    private function permissions(object $actor, array $codes): array
    {
        abort_unless($this->access->activeAccount((int) ($actor->legacy_id ?? 0)), 403, '账号已失效。');
        if ($this->auth->isSuperAdmin($actor)) return ['crm.lead.create', 'crm.lead.view', 'crm.lead.edit', 'crm.lead.assign'];
        return array_intersect($codes, $this->auth->permissionCodes($actor));
    }

    private function requireAssignment(object $actor, array $codes): void
    {
        abort_unless(in_array('crm.lead.assign', $codes, true) && ($this->auth->isSuperAdmin($actor)
            || in_array('assign', $this->access->activeGrant($actor)?->actions ?? [], true)),
            403, 'missing_permission：没有线索分配权限或有效的分配授权。');
    }

    public function options(array $args, object $actor, array $permCodes): array
    {
        $codes = $this->permissions($actor, $permCodes);
        $scope = $args['scope'] ?? 'entry_form';
        if ($scope === 'entry_form') {
            abort_unless(array_intersect(['crm.lead.create', 'crm.lead.view'], $codes), 403, '缺少查看或新增线索的权限。');
            $sourceChannel = isset($args['source_channel']) ? trim((string) $args['source_channel']) : null;
            if ($sourceChannel === '') $sourceChannel = null;
            $deptName = isset($args['department_name']) ? trim((string) $args['department_name']) : null;
            if ($deptName === '') $deptName = null;
            $includeFullChecklist = ($args['include_full_checklist'] ?? false) === true;
            $entry = $this->entryContext($actor, $codes);
            $ids = array_column($entry['departments'], 'id');
            $self = $entry['entry_method'] === 'self';
            $myDept = $entry['current_user']['department_legacy_id'];
            if (isset($args['department_legacy_id']) || $deptName !== null) {
                $resolveErrors = [];
                $department = $this->resolveOption($entry['departments'], $args['department_legacy_id'] ?? null, $deptName, '所属部门', $resolveErrors);
                $dept = $department['id'] ?? null;
                // 销售的可选范围只有本人部门，显式传错编号或名称时不能回退到自动锁定。
                abort_if($self && ($dept === null || $dept !== $myDept), 422, '销售自录只允许使用本人所属部门。');
                if ($resolveErrors) abort(422, $resolveErrors[0]);
            } elseif ($self) {
                $dept = in_array($myDept, $ids, true) ? $myDept : null;
            } else {
                $dept = count($ids) === 1 ? $ids[0] : null;
            }
            abort_if($sourceChannel !== null && $dept === null, 422, '请先选定所属部门，再查询该部门的来源渠道与后续选项。');
            return $this->project($this->formOptions($actor, $entry, $dept, null, $sourceChannel, $includeFullChecklist));
        }

        $this->requireAssignment($actor, $codes);
        $page = max(1, (int) ($args['page'] ?? 1));
        $limit = min(50, max(1, (int) ($args['limit'] ?? 10)));
        $keyword = trim($args['keyword'] ?? '');
        if ($scope === 'assignable_leads') {
            $query = CrmLead::query()->whereIn('status', ['pending_assignment', 'public_pool']);
            $this->leads->applyVisible($query, $actor);
            // 先收窄到授权部门和渠道再分页，不能暴露仅可见、无权分配的数量。
            $this->access->applyVisible($query, $actor);
            $query->whereIn('department_legacy_id', DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')->select('legacy_id'));
            if (isset($args['department_legacy_id'])) $query->where('department_legacy_id', $args['department_legacy_id']);
            if ($keyword !== '') {
                $search = '%'.$keyword.'%';
                $query->where(fn ($q) => $q->where('lead_no', 'like', $search)->orWhere('customer_name', 'like', $search)
                    ->orWhere('contact_name', 'like', $search)->orWhere('demand_summary', 'like', $search));
            }
            $rows = $query->orderByDesc('id')->simplePaginate($limit, ['*'], 'page', $page);
            $items = [];
            foreach ($rows as $lead) {
                if ($this->leads->abilities($lead, $actor, readOnly: true)['assign']) $items[] = $this->leadSummary($lead);
            }
            return ['scope' => $scope, 'leads' => $items, 'page' => $page, 'limit' => $limit, 'has_more' => $rows->hasMorePages()];
        }
        abort_unless($scope === 'assignees', 422, '未知的线索选项范围。');
        abort_unless($this->positiveInt($args['lead_id'] ?? null), 422, '请提供有效的线索 ID。');
        $lead = $this->assignable($args['lead_id'], $actor);
        $rows = $this->staffPage($lead, $actor, ['keyword' => $keyword, 'page' => $page, 'per_page' => $limit], $args['department_legacy_id'] ?? null);
        return $this->project(['scope' => $scope, 'lead' => $this->leadSummary($lead), 'assignees' => $rows->items(),
            'page' => $page, 'limit' => $limit, 'total' => $rows->total(), 'has_more' => $rows->hasMorePages()]);
    }

    private function entryContext(object $actor, array $codes): array
    {
        $id = (int) $actor->legacy_id;
        $dept = $this->staff->departmentOf($id);
        // 和 metadata 使用同一个不回填旧档案的有效销售判断。销售自录只能选本人部门。
        $sales = $this->access->activeSales($id);
        $grant = $this->access->activeGrant($actor);
        $ids = $sales ? array_filter([$dept]) : $this->access->expandDepartments(array_unique(array_filter([
            $dept, ...($grant?->department_ids ?? []), ...$this->access->managedDepartments($actor),
        ])));
        if (!$sales && !$this->auth->isSuperAdmin($actor)) {
            $ids = in_array('crm.lead.assign', $codes, true) && in_array('assign', $grant?->actions ?? [], true)
                ? array_intersect($ids, $this->access->expandDepartments($grant->department_ids)) : [];
        }
        return [
            'current_user' => ['id' => $id, 'name' => ($actor->nickname ?? null) ?: $actor->username,
                'department_legacy_id' => $dept, 'department_name' => $this->customers->departmentName($dept), 'is_sales' => $sales],
            'entry_method' => $sales ? 'self' : 'operations', 'can_create' => in_array('crm.lead.create', $codes, true),
            'departments' => DB::table('erp_departments')->whereIn('legacy_id', $ids)->whereNull('deleted_at')->where('status', 'normal')
                ->orderBy('sort')->orderBy('legacy_id')->get(['legacy_id as id', 'parent_legacy_id as parent_id', 'name'])
                ->map(fn ($d) => ['id' => (int) $d->id, 'parent_id' => (int) $d->parent_id, 'name' => $d->name,
                    'trade_type' => CrmNineStepCatalog::tradeType((int) $d->id)])->all(),
        ];
    }

    private function dictionaries(?int $dept, object $actor, bool $operations): array
    {
        // null 在原字典 API 代表所有部门，运营尚未选定部门时不能下发跨部门选项。
        $channels = $dept ? $this->channels->options($dept) : [];
        if ($operations && !$this->auth->isSuperAdmin($actor) && ($allowed = $this->access->activeGrant($actor)?->channels)) {
            $channels = array_filter($channels, fn ($row) => in_array($row['name'], $allowed, true));
        }
        $profile = CrmNineStepCatalog::metadata('lead')['customer_profile_options'];
        return [
            'source_channels' => array_values(array_map(fn ($row) => ['name' => $row['name'],
                'requires_platform_identity' => (bool) $row['requires_platform_identity']], $channels)),
            'customer_pools' => $dept ? array_column($this->pools->options('lead', $dept), 'name') : [],
            'default_customer_pool' => $dept ? $this->pools->defaultFor('lead', $dept) : null,
            'business_lines' => $dept ? CrmBusinessLineOptions::forVisibleRecords(departmentIds: [$dept]) : [],
            ...$profile,
        ];
    }

    private function platformOptions(): array
    {
        return DB::table('erp_sales_order_trade_platforms')->where('parent_legacy_id', 0)->where('enabled', true)
            ->orderBy('sort')->orderBy('legacy_id')->get(['legacy_id', 'name', 'legacy_payload'])
            ->filter(fn ($row) => TradePlatformApplicationService::paymentMode($row->legacy_payload) === 'online')
            ->map(function ($row) {
                $config = TradePlatformApplicationService::buyerIdentity($row->legacy_payload);
                return ['id' => (int) $row->legacy_id, 'name' => $row->name, 'buyer_platform_group' => $config['buyer_platform_group'],
                    'buyer_identity_configured' => $config['buyer_identity_scope'] === 'shop'
                        || ($config['buyer_identity_scope'] === 'platform' && (bool) $config['buyer_platform_group'])];
            })->values()->all();
    }

    private function formOptions(
        object $actor, array $entry, ?int $dept, ?array $options = null, ?string $sourceChannel = null,
        bool $includeFullChecklist = false, bool $includePlatforms = false,
    ): array {
        $data = ['scope' => 'entry_form'] + Arr::only($entry, ['current_user', 'entry_method', 'can_create']);
        if ($includeFullChecklist) $data['field_checklist'] = $this->fieldChecklist();
        if ($dept === null) {
            // 未定部门时即使主动索取完整清单，也只给字段名称，不能查询或下发跨部门字典。
            return $data + [
                'prerequisite_stage' => 'select_department', 'department_auto_locked' => false,
                'departments' => $entry['departments'],
                'next_prerequisite' => ['field' => 'department_legacy_id', 'label' => '所属部门',
                    'reason' => '来源渠道、客户池和业务线均按所属部门联动，请先选定所属部门。'],
                'instruction' => empty($entry['departments'])
                    ? '当前账号没有可录入的启用部门，请核对销售档案或分配授权。'
                    : '当前账号可跨多个部门录入。若用户尚未说明所属部门，只列 departments 请用户确认，不提前展示来源渠道、接待店铺、客户池、业务线、客户画像或选填字段。'
                        .'若已明确部门，用准确的 department_name 或本轮查到的 department_legacy_id 重查本工具，严禁跨轮猜编号。',
            ];
        }

        $options ??= $this->dictionaries($dept, $actor, $entry['entry_method'] === 'operations');
        $deptAutoLocked = $entry['entry_method'] === 'self' || count($entry['departments']) === 1;
        // 编辑正式线索时可能沿用原部门，不能因此扩大新建时的可选部门范围。
        $selectedDept = Arr::first($entry['departments'], fn ($row) => $row['id'] === $dept)
            ?? ['id' => $dept, 'name' => $this->customers->departmentName($dept), 'trade_type' => CrmNineStepCatalog::tradeType($dept)];
        $channels = $options['source_channels'];
        $channelAutoLocked = count($channels) === 1;
        abort_if($sourceChannel !== null && !in_array($sourceChannel, array_column($channels, 'name'), true),
            422, '请选择当前部门启用且有权使用的来源渠道。');
        $resolvedChannel = $sourceChannel ?? ($channelAutoLocked ? $channels[0]['name'] : null);
        $isOnline = $resolvedChannel !== null && $this->channels->isOnlineChannel($resolvedChannel);
        $needPlatforms = $isOnline || $includePlatforms || $includeFullChecklist;
        $stage = match (true) {
            $resolvedChannel === null => 'select_source_channel',
            $isOnline => 'select_platform_and_details',
            default => 'fill_details',
        };

        $autoDefaults = array_filter([
            'department_legacy_id' => $dept, 'department_name' => $selectedDept['name'] ?? null,
            'trade_type' => $selectedDept['trade_type'] ?? null, 'customer_pool' => $options['default_customer_pool'] ?? null,
            'source_channel' => $channelAutoLocked ? $resolvedChannel : null,
            'currency' => CrmCurrencyService::baseCurrency(), 'is_new_inquiry' => true,
        ], 'filled');
        $requiredFields = [
            'customer_kind' => '客户类型（个人/企业，可优先根据名称自动判断）',
            'customer_name' => '客户姓名 / 企业名称',
        ];
        if (!$channelAutoLocked) $requiredFields['source_channel'] = '来源渠道（从当前部门 source_channels 中选择）';
        if ($isOnline) $requiredFields['platform_legacy_id'] = '接待店铺（线上渠道必选，可用 platforms 中的完整店铺名 platform_name 代替编号，平台买家ID选填）';

        $data += [
            'prerequisite_stage' => $stage, 'department_auto_locked' => $deptAutoLocked,
            'department' => $selectedDept, 'departments' => $deptAutoLocked ? [$selectedDept] : $entry['departments'],
            'auto_defaults' => $autoDefaults, 'required_fields' => $requiredFields,
            'source_channels' => $channels, 'selected_source_channel' => $resolvedChannel, 'requires_platform_identity' => $isOnline,
            'customer_pools' => $options['customer_pools'], 'default_customer_pool' => $options['default_customer_pool'],
            'business_lines' => $options['business_lines'], 'customer_kinds' => self::KINDS, 'purchasing_power' => $options['purchasing_power'],
            'instruction' => match ($stage) {
                'select_source_channel' => ($deptAutoLocked ? '已自动锁定本人所属或唯一可录入部门，勿反问部门。' : '所属部门已确定。')
                    .'贸易类型和默认客户池已按部门带入。先从用户描述提取或合理推断客户类型和客户名。'
                    .'若已提到渠道或拼多多、淘宝、京东、抖音、1688、网店等，能唯一匹配 source_channels 中的渠道名时，本轮立即带 source_channel 重查。多部门时同时传准确的 department_name 或本轮查到的 department_legacy_id。'
                    .'只简短追问所缺的来源渠道、客户名等必填项，不主动列选填清单或提前展开网店。没有可选渠道时提示核对配置或授权。必填齐全即出预填卡或调用 prepare。',
                'select_platform_and_details' => '线上渠道必选接待店铺，平台买家ID选填。按用户给出的店铺关键词自动匹配唯一店铺，有歧义时只列匹配项，未提店铺时只列对应接待店铺供选择。'
                    .'不罗列无关选填项。必填齐全立即出预填卡或调用 prepare。',
                'fill_details' => '部门和非线上来源渠道已确定，无需接待店铺。根据用户描述自动填好可推断字段，只追问缺失的必填项，不主动列选填清单。'
                    .'必填齐全立即出预填卡或调用 prepare，简短说明自动带入项。',
            }.'销售自录（department_auto_locked=true）出卡时省略 department_legacy_id，系统自动锁定本人部门。'
                .'跨轮出卡严禁凭记忆猜写整数 department_legacy_id 或 platform_legacy_id。本轮未从本工具取得准确编号时，先重查本工具或省略对应编号。多部门可填准确的 department_name，线上渠道可填完整店铺名 platform_name。'
                ."\n".self::LEAD_EXTRACTION_GUIDANCE,
        ];
        if ($needPlatforms) $data['platforms'] = $options['platforms'] ?? $this->platformOptions();
        if ($includeFullChecklist) $data += $this->profileOptions($actor, $options);
        return $data;
    }

    private function profileOptions(object $actor, array $options): array
    {
        $profile = ['currencies' => CrmCurrencyService::options()['currencies'], 'customer_grades' => $options['customer_grade'], 'industries' => $options['industry']];
        $query = CrmLead::query();
        $this->leads->applyVisible($query, $actor);
        foreach (['lead_type' => ['普通咨询'], 'trade_type' => ['内贸销售', '内贸业务', '外贸']] as $field => $defaults) {
            $values = (clone $query)->whereNotNull($field)->distinct()->limit(100)->pluck($field)->all();
            $profile[$field.'s'] = array_values(array_unique([...$defaults, ...$values]));
        }
        foreach (['customer_tags', 'custom_tags'] as $field) {
            $tags = (clone $query)->whereNotNull($field);
            if ($field === 'custom_tags') $tags->where('created_by_legacy_id', $actor->legacy_id);
            $profile[$field] = $tags->select($field)->orderByDesc('id')->limit(500)->get()->pluck($field)
                ->flatten()->filter()->unique()->take(30)->values()->all();
        }
        return $profile;
    }

    private function fieldChecklist(): array
    {
        $optional = Arr::except(self::LABELS, ['lead_id', 'mode', 'version', 'customer_kind', 'customer_name', 'department_legacy_id',
            'department_name', 'source_channel', 'platform_legacy_id', 'platform_name', 'duplicate_confirmed', 'duplicate_reason', 'new_demand_confirmed', 'review_note']);
        return [
            'required_fields' => ['customer_kind' => '客户类型（个人/企业）', 'customer_name' => '客户姓名 / 企业名称',
                'department_legacy_id' => '所属部门（销售自录锁定本人部门，运营代录必选）',
                'source_channel' => '来源渠道（正式录入须从当前部门选项中选择）', 'platform_legacy_id' => '接待店铺（线上渠道必选）'],
            'optional_fields' => array_replace($optional, [
                'customer_business_lines' => '业务线（可多选）', 'customer_pool' => '客户池（未填使用部门默认池）',
                'platform_buyer_id' => '平台买家ID（店铺已配置识别方式时可填）', 'expected_amount' => '预计成交额（非负，最多两位小数）',
                'next_contact_at' => '下次联系时间（年-月-日 时:分:秒）',
            ]),
        ];
    }

    private function positiveInt(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    private function containsCredential(string $value): bool
    {
        return $this->output->containsSecret($value) || AiToolOutput::containsCredentialValue($value)
            || preg_match('/lead[wa]_[a-f0-9]{32}|(?<![a-z0-9])L3(?![a-z0-9])/iu', $value) === 1;
    }

    /** 旧记录、字典、查重命中和人员标签也可能带有粘贴的裸密钥，不能只检查本次输入。 */
    private function project(array $data): array
    {
        // 先按 L3 标记移除整个对象，不能先将标记本身替换为“已隐藏”而留下同级内容。
        $data = $this->output->sanitizeSecretsOnly($data);
        array_walk_recursive($data, function (&$value) {
            if (is_string($value) && $this->containsCredential($value)) $value = '[已隐藏]';
        });
        return $data;
    }

    private function cleanText(string $value, string $label, array &$errors): string
    {
        $value = Str::trim($value);
        if ($value === '[已隐藏]' || $this->containsCredential($value) || $this->output->sanitizeSecretsOnly($value) !== $value
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u', $value)) {
            $errors[] = $label.'含敏感信息或无法安全展示的内容，请去除后重填。';
            return '';
        }
        return $value;
    }

    private function cleanFields(array $input, array &$errors, bool $stored = false): array
    {
        $properties = self::leadProperties();
        $values = [];
        foreach ($input as $key => $value) {
            if (!isset($properties[$key])) {
                $errors[] = '含未声明的线索字段，请按录入清单填写。';
                continue;
            }
            if ($value === null) continue;
            $label = self::LABELS[$key];
            // Eloquent decimal:2 返回十进制字符串。仅已有记录保留原精度，外部请求仍只接受 JSON 数字。
            if ($stored && $key === 'expected_amount' && is_string($value) && preg_match('/^\d{1,16}\.\d{2}$/D', $value)) continue;
            if (!AiToolRegistry::matchesParameters([$key => $value], ['properties' => $properties])) {
                $errors[] = $label.'格式、长度或取值范围不正确。';
                continue;
            }
            if (is_array($value)) {
                if ($key !== 'attachment_ids') {
                    $value = array_map(function ($item) use ($label, &$errors) {
                        return $this->cleanText($item, $label, $errors);
                    }, $value);
                }
                if (in_array('', $value, true) || count(array_unique($value)) !== count($value)) $errors[] = $label.'不能留空或重复。';
            }
            if (is_string($value)) {
                $value = $this->cleanText($value, $label, $errors);
                if ($value === '') $value = null;
            }
            $values[$key] = $value;
        }
        if (isset($values['email']) && Validator::make($values, ['email' => 'email'])->fails()) $errors[] = '邮箱格式不正确。';
        if (isset($values['expected_amount']) && !preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', json_encode($values['expected_amount'], JSON_THROW_ON_ERROR))) {
            $errors[] = '预计成交额必须是非负数，最多保留两位小数。';
        }
        if (isset($values['next_contact_at'])) {
            $date = $values['next_contact_at'];
            // 不允许相对日期和 PHP 自动溢出到次月的无效日期。带时区的时间统一转换成 ERP 时间。
            $parts = date_parse($date);
            if ($parts['error_count'] || $parts['warning_count'] || !preg_match('/^[1-9]\d{3}-\d{1,2}-\d{1,2}[T ]\d{1,2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?$/D', $date)) {
                $errors[] = '下次联系时间无效，请使用年-月-日 时:分:秒。';
            } else {
                $time = Carbon::parse($date)->setTimezone(config('app.timezone'));
                if ($time->timestamp < 1 || $time->timestamp > 2147483647) $errors[] = '下次联系时间超出线索可保存的时间范围。';
                $values['next_contact_at'] = $time->toDateTimeString();
            }
        }
        return $values;
    }

    /** 名称和 ID 同传时必须指向同一选项，不以错误名称静默覆盖 ID。 */
    private function resolveOption(array $rows, ?int $id, ?string $name, string $label, array &$errors): ?array
    {
        if (!$id && $name === null) return null;
        $matches = array_filter($rows, fn ($row) => (!$id || $row['id'] === $id) && ($name === null || $row['name'] === $name));
        if (count($matches) === 1) return reset($matches);
        $errors[] = $label.'不在可选范围、重名或与编号不符，请从当前选项中选择准确编号。';
        return null;
    }

    /** 精确命中（含重名）就停止扩展，避免把另一条带后缀的记录误当成同一地区。 */
    private function regionCandidates(int $level, string $inputName): array
    {
        $query = DB::table('erp_regions')->where('level', $level)->where('is_retired', 0);
        $matches = (clone $query)->where('name', $inputName)->pluck('name', 'id')->all();
        if ($matches || $level === 3) return $matches;

        $names = $level === 1 ? [$inputName.'省', $inputName.'市'] : [$inputName.'市'];
        $matches = (clone $query)->whereIn('name', $names)->pluck('name', 'id')->all();
        // 只放行明确的省级简称，单字或随意截取的前缀即使碰巧唯一也不能选中。
        if ($matches || $level !== 1 || !in_array($inputName, ['广西', '内蒙古', '内蒙', '宁夏', '新疆', '西藏', '香港', '澳门'], true)) {
            return $matches;
        }
        $escaped = addcslashes($inputName, '\\%_');
        return $query->where('name', 'like', $escaped.'%')->pluck('name', 'id')->all();
    }

    /** 整条路径按同一规则核对，显式编号不能被简称反向改写。 */
    private function matchesRegion(array $provided, array $address): bool
    {
        foreach (array_diff_assoc($provided, $address) as $name => $inputName) {
            if ($name === 'district' || !isset($address[$name])) return false;
            $matches = $this->regionCandidates(self::REGION_LEVELS[$name], $inputName);
            if (count($matches) !== 1 || reset($matches) !== $address[$name]) return false;
        }
        return true;
    }

    private function normalizeRegion(array &$fields, array $changes, ?CrmLead $lead, array &$errors): void
    {
        $names = array_keys(self::REGION_LEVELS);
        $provided = array_filter(Arr::only($changes, $names), 'filled');
        $id = $fields['region_id'] ?? null;
        $mismatch = '省市区与所选地区不符，请核实地区编号。';
        if ($provided && !isset($changes['region_id'])) {
            // 按行政层级取最细项，不能依赖模型输出 JSON 的字段顺序，也不能在区县重名时退回省级。
            $target = array_key_last(array_intersect_key(self::REGION_LEVELS, $provided));
            $candidates = $this->regionCandidates(self::REGION_LEVELS[$target], $provided[$target]);
            $parents = Arr::except($provided, [$target]);
            // 未收录的区县不能掩盖“山东省 + 成都市”这类冲突。此时只校验省市，不用市级编号替代区县。
            $checkParentsOnly = !$candidates && isset($parents['province'], $parents['city']);
            if ($checkParentsOnly) {
                $candidates = $this->regionCandidates(self::REGION_LEVELS['city'], $parents['city']);
                unset($parents['city']);
            }
            $matches = [];
            $hasSelectable = false;
            foreach (array_keys($candidates) as $candidate) {
                try {
                    $row = $this->regions->address((int) $candidate, '');
                } catch (ValidationException) {
                    continue;
                }
                $hasSelectable = true;
                if ($this->matchesRegion($parents, $row)) $matches[] = $row;
                if (count($matches) > 1) break;
            }
            if (!$checkParentsOnly && count($matches) === 1) {
                $id = $fields['region_id'] = (int) $matches[0]['region_id'];
                $provided = Arr::only($matches[0], array_keys($provided));
            } elseif ($hasSelectable && !$matches) {
                // 有真实候选但与已给的上级地区全部冲突，不能降级为未经校验的自由文本。
                $errors[] = $mismatch;
            } elseif (!$id) {
                foreach ($names as $name) $fields[$name] = $changes[$name] ?? null;
            }
        }
        if ($id) {
            try {
                $address = $this->regions->address((int) $id, (string) ($fields['detail_address'] ?? ''),
                    $lead?->region_id ? (int) $lead->region_id : null);
                if (!$this->matchesRegion($provided, $address)) $errors[] = $mismatch;
                if (isset($changes['full_address']) && $changes['full_address'] !== $address['full_address']) {
                    $errors[] = '完整地址与所选地区不一致，请把街道门牌填入详细地址。';
                }
                $fields = array_replace($fields, Arr::only($address, [...$names, 'full_address']));
            } catch (ValidationException $e) {
                $errors[] = Arr::flatten($e->errors())[0];
            }
        } elseif (!filled($fields['full_address'] ?? null) || ($lead && ($provided || array_key_exists('detail_address', $changes)))) {
            $fields['full_address'] = trim(implode('', array_map(fn ($k) => $fields[$k] ?? '', [...$names, 'detail_address']))) ?: null;
        }
        if (mb_strlen((string) ($fields['full_address'] ?? '')) > 500) $errors[] = '完整地址不能超过500字。';
    }

    private function checkEdit(CrmLead $lead, array $abilities, array $fields, object $actor, array &$errors): void
    {
        $changed = fn ($key) => (string) ($fields[$key] ?? '') !== (string) $lead->$key;
        $department = $fields['department_legacy_id'] ?? null;
        $channel = $fields['source_channel'] ?? null;
        $delegated = $this->leads->delegated($lead, $actor);
        if ($delegated && $changed('contact_id') && !$this->access->allows($actor, 'assign', $lead->department_legacy_id, $lead->source_channel)) {
            $errors[] = '代班只能使用该线索已关联的联系人。';
        }
        if ($lead->status === 'draft') return;
        if ($fields['mode'] !== 'submit') $errors[] = '正式线索不能存回草稿。';
        if ($changed('customer_id')) $errors[] = '正式线索不能替换或解除关联客户。';
        $departmentChanged = $changed('department_legacy_id');
        $channelChanged = $changed('source_channel') || $changed('platform_legacy_id') || $changed('platform_buyer_id');
        if (!$abilities['edit_identity'] && ($changed('customer_kind') || $changed('customer_name') || $changed('credit_code')
            || $departmentChanged || $channelChanged)) {
            $errors[] = '该客户已被其他业务共用，不能通过线索修改客户身份、部门、渠道或店铺。';
        }
        if ($departmentChanged && !$abilities['edit_department']) $errors[] = '没有修改线索所属部门的权限。';
        if ($channelChanged && !$abilities['edit_channel']) $errors[] = '没有修改线索来源渠道或平台身份的权限。';
        if (($departmentChanged || $channelChanged) && $lead->status === 'pending_acceptance'
            && !$this->access->allows($actor, 'assign', $department, $channel, (int) $lead->pending_user_legacy_id)) {
            $errors[] = '请先退回待分配后再调整部门或渠道。';
        }
        $handles = $delegated || ($lead->status === 'active' && (int) $lead->owner_legacy_id === (int) $actor->legacy_id);
        if (($departmentChanged || ($channelChanged && !$handles)) && !$this->access->allows($actor, 'assign', $department, $channel)) {
            $errors[] = '部门或渠道超出分配授权范围。';
        }
    }

    private function checkedFiles(array $ids, ?int $leadId, object $actor, array &$errors): array
    {
        if (!$ids) return [];
        $files = CrmAttachment::query()->whereIn('id', $ids)->get()->keyBy('id');
        $rows = [];
        foreach ($ids as $id) {
            $file = $files->get($id);
            if (!$file || !$file->storage_path || ($file->subject_type
                ? (!$leadId || $file->subject_type !== 'lead' || (int) $file->subject_id !== $leadId || $file->category !== 'communication')
                : (int) $file->uploaded_by_legacy_id !== (int) $actor->legacy_id)) {
                $errors[] = '附件不存在、已清理或不属于本人或本线索的沟通附件。';
                return [];
            }
            $rows[] = app(CrmAttachmentApplicationService::class)->present($file);
        }
        return $rows;
    }

    public function validateLeadPayload(array $input, object $actor, array $permCodes, bool $forWebPrefill = false): array
    {
        $codes = $this->permissions($actor, $permCodes);
        if ($forWebPrefill) unset($input['lead_id'], $input['version']);
        $id = $this->positiveInt($input['lead_id'] ?? null);
        abort_if(isset($input['lead_id']) && !$id, 422, '修改线索必须提供有效的线索 ID。');
        $permission = $id ? 'crm.lead.edit' : 'crm.lead.create';
        abort_unless(in_array($permission, $codes, true), 403, 'missing_permission：缺少 '.$permission.' 权限。');

        $missing = $errors = $abilities = $original = [];
        $lead = null;
        if ($id) {
            try {
                $lead = $this->leads->visible($id, $actor);
            } catch (ModelNotFoundException) {
                abort(403, '线索不存在或无权查看。');
            }
            $abilities = $this->leads->abilities($lead, $actor, readOnly: true);
            abort_unless($abilities['edit'], 403, '当前线索状态或权限不允许编辑。');
            if (!isset($input['version'])) $missing[] = '线索版本';
            elseif ($input['version'] !== $lead->version) $errors[] = '线索版本已变化，请刷新后重新核对。';
            // 修改仅覆盖明确提供的字段，确认时仍显示整份合并后的内容。个人标签不得回显给其他编辑人。
            $original = $lead->only(CrmLeadApplicationService::EDITABLE);
            $original['next_contact_at'] = $lead->next_contact_at?->toDateTimeString();
            if (!$abilities['edit_custom_tags']) {
                unset($original['custom_tags']);
                if (isset($input['custom_tags'])) $errors[] = '只有线索创建人可以修改我的标签。';
            }
        }
        $formal = $lead && $lead->status !== 'draft';
        $entry = $this->entryContext($actor, $codes);
        $method = $lead?->entry_method ?? $entry['entry_method'];
        $self = $method === 'self';
        if ($forWebPrefill) {
            // 工作台不能用草稿、预置查重决定或老客选择绕过原弹窗的人工处理。
            unset($input['duplicate_confirmed'], $input['duplicate_reason'], $input['new_demand_confirmed'], $input['review_note']);
            $input['mode'] = 'submit';
        }
        $changes = $this->cleanFields(Arr::except($input, ['lead_id']), $errors);
        if ($lead) $this->cleanFields(array_diff_key($original, $changes), $errors, stored: true);
        $fields = array_replace($original, Arr::except($changes, ['department_name', 'platform_name']));
        $fields['mode'] ??= 'submit';
        $submit = $fields['mode'] === 'submit';
        $currencyOptions = CrmCurrencyService::options();
        $fields['currency'] ??= $currencyOptions['base_currency'];
        $fields['is_new_inquiry'] ??= true;
        if (!isset($fields['customer_kind'])) $missing[] = '客户类型（个人/企业）';
        if (!filled($fields['customer_name'] ?? null)) $missing[] = '客户姓名 / 企业名称';
        if (isset($fields['customer_kind']) && !isset(self::KINDS[$fields['customer_kind']])) $errors[] = '请选择个人或企业。';
        if ($fields['currency'] !== $lead?->currency) {
            $fields['currency'] = strtoupper(trim((string) $fields['currency']));
            if (!in_array($fields['currency'], $currencyOptions['currencies'], true)) $errors[] = '请选择有效币种。';
        }
        if (!$id && isset($fields['version'])) $errors[] = '新增线索请勿提供历史版本。';

        $departments = $entry['departments'];
        // 正式线索的编辑权独立于新建权限，原部门由可见线索取得，不能借编辑扩大新建的范围。
        if ($formal && $lead->department_legacy_id && $this->access->activeDepartment((int) $lead->department_legacy_id)
            && !in_array((int) $lead->department_legacy_id, array_column($departments, 'id'), true)) {
            $departments[] = ['id' => (int) $lead->department_legacy_id, 'name' => $this->customers->departmentName($lead->department_legacy_id),
                'trade_type' => CrmNineStepCatalog::tradeType($lead->department_legacy_id)];
        }
        $deptId = $changes['department_legacy_id'] ?? (isset($changes['department_name']) ? null : ($original['department_legacy_id'] ?? null));
        if (!$formal && $self) {
            $myDept = $entry['current_user']['department_legacy_id'];
            if ($deptId && (int) $deptId !== $myDept) $errors[] = '销售自录只允许使用本人所属部门。';
            $deptId = $myDept;
        } elseif (!$deptId && !isset($changes['department_name']) && count($departments) === 1) {
            $deptId = $departments[0]['id'];
        }
        $department = $this->resolveOption($departments, $deptId, $changes['department_name'] ?? null, '所属部门', $errors);
        $deptId = $fields['department_legacy_id'] = $department['id'] ?? null;
        if (!$deptId) $missing[] = '所属部门';
        if (!$departments) $errors[] = '当前账号没有可录入的启用部门，请核对销售档案或分配授权。';
        $channel = $fields['source_channel'] ?? null;
        $options = $this->dictionaries($deptId, $actor, !$formal && !$self);
        if ($submit && !filled($channel)) $missing[] = '来源渠道';
        if ($channel !== null && !in_array($channel, array_column($options['source_channels'], 'name'), true)) {
            $errors[] = '请选择当前部门启用且有权使用的来源渠道。';
        }
        if (!$formal && $deptId && !$this->access->allows($actor, $self ? 'self_entry' : 'assign', $deptId, $channel, $self ? (int) $actor->legacy_id : null)) {
            $errors[] = '当前账号无权在该部门或渠道录入，请核对销售档案、部门及渠道授权。';
        }
        if ($deptId && (!$lead || (!$formal && $self && $submit) || $deptId !== (int) $lead->department_legacy_id || !filled($fields['trade_type'] ?? null))) {
            // 原保存事务对新归属强制推断贸易类型，不能让确认清单与实际保存值不同。
            if (isset($changes['trade_type']) && $changes['trade_type'] !== $department['trade_type']) {
                $errors[] = '该部门的贸易类型应为'.$department['trade_type'].'。';
            }
            $fields['trade_type'] = $department['trade_type'];
        }
        if (!isset($changes['customer_pool']) && $lead) $fields['customer_pool'] = $this->pools->normalize($lead->customer_pool);
        $fields['customer_pool'] ??= $options['default_customer_pool'];
        if (isset($fields['customer_pool']) && !in_array($fields['customer_pool'], $options['customer_pools'], true)) {
            $errors[] = '请选择当前部门启用且适用于线索的客户池。';
        }
        if (array_diff($fields['customer_business_lines'] ?? [], $options['business_lines'])) $errors[] = '业务线中包含当前部门不可用的选项。';
        if (filled($fields['purchasing_power'] ?? null) && !in_array($fields['purchasing_power'], $options['purchasing_power'], true)) {
            $errors[] = '请从年采购力选项中选择。';
        }

        // 与表单切换至线下渠道时的清空行为一致，不能把原买家 ID 悄悄绑定到另一家店铺。
        $offlineChange = $lead && array_key_exists('source_channel', $changes) && $channel !== $lead->source_channel
            && !$this->channels->isOnlineChannel($channel);
        $shopId = $changes['platform_legacy_id'] ?? (isset($changes['platform_name']) || $offlineChange ? null : ($original['platform_legacy_id'] ?? null));
        // 展示按阶段收敛，校验仍使用全量启用店铺，包含编辑时沿用的原店铺。
        $options['platforms'] = $this->platformOptions();
        $shop = $this->resolveOption($options['platforms'], $shopId, $changes['platform_name'] ?? null, '接待店铺', $errors);
        $fields['platform_legacy_id'] = $shop['id'] ?? null;
        if ($lead && $fields['platform_legacy_id'] !== $lead->platform_legacy_id && !array_key_exists('platform_buyer_id', $changes)) {
            $fields['platform_buyer_id'] = null;
        }
        $buyer = $fields['platform_buyer_id'] ?? null;
        if (!$shop && ($shopId || filled($buyer) || ($submit && $this->channels->isOnlineChannel($channel)))) {
            $missing[] = '接待店铺（线上渠道必选）';
        }
        if ($lead) $this->checkEdit($lead, $abilities, $fields, $actor, $errors);
        $this->normalizeRegion($fields, $changes, $lead, $errors);
        $files = $this->checkedFiles($fields['attachment_ids'] ?? [], $id, $actor, $errors);
        $customerId = $fields['customer_id'] ?? null;
        $customer = $customerId ? SalesCustomer::query()->find($customerId) : null;
        $rights = $customer ? $this->customers->abilities($customer, $actor) : [];
        if ($customerId && (empty($rights['link_lead']) || in_array($customer->status, ['disabled', 'blacklisted'], true))) {
            $errors[] = '关联客户不可见、已停用、已列入黑名单或不允许关联线索。';
            $customer = null;
        }
        if ($customer && !$formal && ($customer->customer_kind !== ($fields['customer_kind'] ?? null)
            || $customer->customer_name !== ($fields['customer_name'] ?? null))) {
            $errors[] = '所选客户与填写的类型或名称不一致，请核对关联客户。';
        }
        if ($customer && !$formal && filled($customer->credit_code) && filled($fields['credit_code'] ?? null)
            && $this->dedupe->normalizeCode($customer->credit_code) !== $this->dedupe->normalizeCode($fields['credit_code'])) {
            $errors[] = '统一社会信用代码与关联客户不符，请申请身份核实。';
        }
        if (isset($fields['contact_id']) && (!$customer || !DB::table('erp_sales_customer_contacts')
            ->where('id', $fields['contact_id'])->where('customer_id', $customerId)->where('status', 'enabled')->exists())) {
            $errors[] = '对接人不属于所选客户或已停用。';
        }
        if ($submit && (!$customerId || ($formal && $abilities['edit_identity'])) && !filled($fields['contact_name'] ?? null)
            && mb_strlen((string) ($fields['customer_name'] ?? '')) > 80) $errors[] = '请填写不超过80字的实际对接人姓名。';
        if ($submit && !$formal && !$customerId && !array_intersect(['crm.lead.create', 'sales.customer.create'], $codes)) {
            $errors[] = '当前账号无权随线索创建客户。';
        }
        if ($shop && filled($buyer)) {
            $key = $this->identities->resolve($shop['id'], $buyer)['key'];
            $owner = $this->identities->owner($key);
            if (!$key) $errors[] = '该店铺未配置买家ID识别方式，请核实店铺或移除买家ID。';
            elseif ($owner && (int) $owner->customer_id !== $customerId) $errors[] = '买家ID已绑定其他客户，请关联正确客户或申请身份核实。';
            elseif (!$owner && !$formal && $customer && empty($rights['bind_identity'])) $errors[] = '无权为该客户登记新的平台身份。';
        }

        $duplicates = [];
        $requiresChoice = false;
        if ($submit) {
            // 正式修改排除自身。新建关联客户仍需保留全量命中，才能识别强身份与其他候选指向不同客户。
            // 不将待纠正的日期等无关字段写入模型转换器，否则格式错误会中断整份校验清单。
            $dedupeInput = $this->leads->input((new CrmLead)->setRawAttributes($fields));
            $matches = $this->dedupe->match($dedupeInput, $formal ? $customerId : null);
            $others = array_filter($matches, fn ($m) => $m['customer_id'] !== $customerId);
            $strong = array_filter($matches, fn ($m) => $m['strong']);
            if ($strong && ($others || !$customerId)) {
                $errors[] = '统一社会信用代码或买家ID已属于已有客户或指向不同客户，请核对关联客户或申请身份核实。';
            } elseif ($others && !$forWebPrefill && (empty($fields['duplicate_confirmed']) || !filled($fields['duplicate_reason'] ?? null))) {
                $errors[] = '发现疑似客户，请关联正确客户，或明确核对后填写 duplicate_confirmed=true 和非空 duplicate_reason。';
            }
            if ($others) $duplicates = $this->dedupe->present($matches, $actor);
            if ($customer && !$formal && !$forWebPrefill && empty($fields['new_demand_confirmed']) && in_array('crm.lead.view', $codes, true)) {
                $existing = CrmLead::query()->where('customer_id', $customerId)->where('id', '!=', $id ?? 0);
                $this->leads->applyVisible($existing, $actor);
                if ($existing->exists()) {
                    $requiresChoice = true;
                    $errors[] = '该客户已有可见线索，请选择继续跟进或明确确认新增需求（new_demand_confirmed=true）。';
                }
            }
        }

        $display = ['customer_kind' => self::KINDS[$fields['customer_kind'] ?? ''] ?? null,
            'customer_name' => $customer?->customer_name, 'department_name' => $department['name'] ?? null,
            'platform_name' => $shop['name'] ?? null, 'region_name' => implode(' ', array_filter(Arr::only($fields, ['province', 'city', 'district'])))];
        $summary = $this->entrySummary($fields, $display, $lead, $method, $files);
        if ($forWebPrefill && $files) $fields['attachments'] = $files;
        if ($this->project($summary) !== $summary) $errors[] = '确认清单含敏感信息，请在原线索页面核实。';
        $ready = !$errors && !$missing;
        $availableOptions = [];
        if (!$ready) {
            // 无效渠道已计入错误，不能在整理补充选项时再次抛错覆盖其他缺项及查重结果。
            $validChannel = $channel !== null && in_array($channel, array_column($options['source_channels'], 'name'), true) ? $channel : null;
            $needPlatformsOnError = ($validChannel !== null && $this->channels->isOnlineChannel($validChannel))
                || isset($changes['platform_legacy_id']) || isset($changes['platform_name']) || filled($buyer);
            $availableOptions = $this->formOptions($actor, $entry, $deptId, $options, $validChannel, false, $needPlatformsOnError);
        }
        return $this->project([
            'ready_to_confirm' => $ready, 'lead_id' => $id, 'version' => $fields['version'] ?? null, 'mode' => $fields['mode'],
            'entry_method' => $method, 'fields' => $fields, 'display' => $display, 'confirmation_summary' => $summary,
            'missing_fields' => $missing, 'validation_errors' => array_values(array_unique($errors)), 'duplicates' => $duplicates,
            'requires_lead_choice' => $requiresChoice, 'available_options' => $availableOptions,
        ]);
    }

    private function entrySummary(array $fields, array $display, ?CrmLead $lead, string $method, array $files): array
    {
        $summary = [
            '录入信息' => ['操作' => $lead ? '修改线索' : '新增线索', '保存方式' => $fields['mode'] === 'draft' ? '保存草稿' : '正式提交',
                '录入方式' => $method === 'self' ? '销售自录' : '运营代录', '所属部门' => $display['department_name'],
                '来源渠道' => $fields['source_channel'] ?? null],
            '客户信息' => ['客户类型' => $display['customer_kind'],
                (($fields['customer_kind'] ?? null) === 'enterprise' ? '企业名称' : '客户姓名') => $fields['customer_name'] ?? null],
        ];
        if ($display['platform_name'] !== null || $this->channels->isOnlineChannel($fields['source_channel'] ?? null)) {
            $summary['录入信息']['接待店铺'] = $display['platform_name'];
        }
        if ($display['customer_name'] !== null) $summary['客户信息']['关联客户'] = $display['customer_name'];
        if ($lead) $summary['录入信息'] += ['线索编号' => $lead->lead_no, '版本' => $fields['version'] ?? null];
        foreach ([
            '录入信息' => ['department_legacy_id', 'platform_legacy_id', 'platform_buyer_id', 'customer_pool', 'lead_type', 'trade_type', 'is_new_inquiry'],
            '客户信息' => ['customer_id', 'credit_code', 'contact_id', 'contact_name', 'contact_role', 'mobile', 'wechat', 'contact_value2', 'email'],
            '地区与地址' => ['region_id', 'province', 'city', 'district', 'detail_address', 'full_address'],
            '客户画像' => ['customer_business_lines', 'customer_grade', 'industry', 'purchasing_power', 'customer_tags', 'custom_tags'],
            '需求与跟进' => ['expected_amount', 'currency', 'demand_summary', 'content', 'next_contact_at', 'next_plan', 'attachment_ids'],
            '查重处理' => ['duplicate_confirmed', 'duplicate_reason', 'new_demand_confirmed', 'review_note'],
        ] as $group => $keys) {
            foreach ($keys as $key) {
                if (!isset($fields[$key])) continue;
                $value = $fields[$key];
                if (is_bool($value)) $value = $value ? '是' : '否';
                if (is_array($value)) $value = implode('、', $value);
                $summary[$group][self::LABELS[$key]] = $value;
            }
        }
        if (isset($fields['attachment_ids'])) {
            $summary['需求与跟进']['沟通附件'] = $files ? implode('、', array_column($files, 'name')) : '清空附件';
        }
        return $summary;
    }

    private function assignable(int $id, object $actor): CrmLead
    {
        try {
            $lead = $this->leads->visible($id, $actor);
        } catch (ModelNotFoundException) {
            abort(403, '线索不存在或不在本人可见范围内。');
        }
        abort_unless(in_array($lead->status, ['pending_assignment', 'public_pool'], true)
            && $this->leads->abilities($lead, $actor, readOnly: true)['assign'], 403, '线索已被处理或超出当前分配范围，请重新查询。');
        $this->access->assert($actor, 'assign', $lead->department_legacy_id, $lead->source_channel);
        return $lead;
    }

    private function leadSummary(CrmLead $lead): array
    {
        $summary = $lead->only(['id', 'lead_no', 'version', 'status', 'customer_name', 'contact_name', 'department_legacy_id', 'source_channel']);
        // 摘要中的自由文本也可能带联系方式，不能把原表单的手机和邮箱经需求描述带出。
        $text = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)|[\w.+-]+@[\w.-]+\.\w+|(?:微信|电话|手机|QQ)\s*[:：]?\s*[\w+-]+/iu',
            '***', (string) $lead->demand_summary);
        return $this->project($summary + ['status_label' => CrmLeadApplicationService::STATUSES[$lead->status] ?? $lead->status,
            'department_name' => $this->customers->departmentName($lead->department_legacy_id),
            'demand_summary' => Str::limit($text, 200), 'created_at' => $lead->created_at?->toDateTimeString()]);
    }

    private function staffPage(CrmLead $lead, object $actor, array $filters, ?int $dept = null)
    {
        return $this->team->staffOptions($actor, 'assign', (int) ($dept ?? $lead->department_legacy_id), $lead->source_channel, $filters)
            ->through(function (array $row) use ($lead, $actor) {
                $allowed = ($row['selectable'] ?? true) && $row['accepting'] && $row['is_effective']
                    && $row['id'] !== (int) $lead->owner_legacy_id
                    && $this->access->allows($actor, 'assign', $row['department_legacy_id'], $lead->source_channel, $row['id']);
                return Arr::only($row, ['id', 'name', 'department_name', 'tags', 'open_opportunities', 'pending_leads', 'accepting', 'is_effective'])
                    + ['group_name' => $row['group_name'] ?? $row['department_name'], 'selectable' => $allowed];
            });
    }

    public function validateAssignPayload(array $input, object $actor, array $permCodes): array
    {
        $this->requireAssignment($actor, $this->permissions($actor, $permCodes));
        $errors = $missing = $candidates = $summary = [];
        $lead = $person = $info = null;
        if (array_diff_key($input, array_flip(['lead_id', 'to_user_legacy_id', 'to_user_name', 'reason']))) {
            $errors[] = '分配参数中含未声明字段。';
        }
        $id = $this->positiveInt($input['lead_id'] ?? null);
        $target = $this->positiveInt($input['to_user_legacy_id'] ?? null);
        if (!$id) $missing[] = '有效线索 ID';
        if (isset($input['to_user_legacy_id']) && !$target) $errors[] = '目标销售编号必须是正整数。';
        $texts = [];
        foreach (['reason' => ['分配说明', 500], 'to_user_name' => ['目标销售姓名', 100]] as $field => [$label, $max]) {
            $value = $input[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $max) {
                $errors[] = $label.'必须为不超过'.$max.'字的文本。';
                $value = '';
            }
            $texts[$field] = $this->cleanText($value, $label, $errors);
        }
        $name = $texts['to_user_name'];
        $reason = $texts['reason'];
        if (!$target && $name === '') $missing[] = '目标销售';
        if ($id) {
            try {
                $lead = $this->assignable($id, $actor);
            } catch (HttpExceptionInterface $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($lead) {
            $info = $this->leadSummary($lead);
            if ($target || $name !== '') {
                // ID 走原候选查询的 ids 条件。仅给姓名则必须逐页精确匹配，不能默认选择第一个同名销售。
                $filters = $target ? ['ids' => [$target]] : ['keyword' => $name];
                $page = 1;
                do {
                    $people = $this->staffPage($lead, $actor, $filters + ['page' => $page++, 'per_page' => 50]);
                    foreach ($people as $row) {
                        if (!$row['selectable'] || ($target && $target !== $row['id']) || ($name !== '' && $name !== $row['name'])) continue;
                        if ($person) {
                            $person = null;
                            $errors[] = '存在同名销售，请选择明确的销售编号。';
                            break 2;
                        }
                        $person = $row;
                    }
                } while ($people->hasMorePages());
                if (!$person && !$errors) $errors[] = '目标销售不可接收、不在可选范围或姓名与编号不符，请重新选择。';
            }
            if ($person) {
                $summary = [
                    '分配线索' => ['线索编号' => $info['lead_no'], '版本' => $info['version'], '客户名称' => $info['customer_name'],
                        '当前状态' => $info['status_label'], '所属部门' => $info['department_name'], '来源渠道' => $info['source_channel'],
                        '需求描述' => $info['demand_summary']],
                    '销售与负荷' => ['目标销售' => $person['name'], '销售编号' => $person['id'], '销售部门' => $person['department_name'],
                        '所属小组' => $person['group_name'], '能力标签' => implode('、', Arr::flatten($person['tags'])),
                        '在跟商机' => $person['open_opportunities'] ?? '无查看权限', '待接收线索' => $person['pending_leads'],
                        '承接状态' => '可接收', '分配说明' => $reason],
                ];
                if ($this->project($summary) !== $summary) $errors[] = '确认清单含敏感信息，请在原线索页面核实。';
            }
            if ($errors || $missing) {
                $candidates = array_values(array_filter($this->staffPage($lead, $actor, ['page' => 1, 'per_page' => 10])->items(),
                    fn ($row) => $row['selectable']));
            }
        }
        return $this->project([
            'ready_to_confirm' => !$errors && !$missing, 'lead' => $info, 'assignee' => $person, 'reason' => $reason,
            'missing_fields' => $missing, 'validation_errors' => $errors, 'candidate_assignees' => $candidates, 'confirmation_summary' => $summary,
        ]);
    }

    public function writeTool(array $args, object $actor, array $permCodes): array
    {
        return $this->confirmation('lead_write', $args, $actor, $permCodes);
    }

    public function assignTool(array $args, object $actor, array $permCodes): array
    {
        return $this->confirmation('lead_assign', $args, $actor, $permCodes);
    }

    private function confirmation(string $kind, array $args, object $actor, array $codes): array
    {
        $assign = $kind === 'lead_assign';
        $prefix = $assign ? 'leada_' : 'leadw_';
        $action = $args['action'] ?? null;
        abort_unless(in_array($action, ['prepare', 'commit'], true), 422, '必须选择 prepare 或 commit。');
        if ($action === 'commit') {
            abort_if(array_diff_key($args, array_flip(['action', 'confirmation_token'])), 422,
                '修改任何字段必须重新调用 prepare 校验并再次向用户确认。');
            $cached = $this->consume($args['confirmation_token'] ?? null, $prefix, $kind, (int) $actor->legacy_id);
            return $this->commit($cached, $actor, $codes);
        }

        abort_if(array_key_exists('confirmation_token', $args), 422, '重新校验时请勿携带旧确认令牌。');
        unset($args['action']);
        $result = $assign ? $this->validateAssignPayload($args, $actor, $codes) : $this->validateLeadPayload($args, $actor, $codes);
        if (!$result['ready_to_confirm']) {
            return $result + ['confirmation_token' => null, 'instruction' => $assign
                ? '分配校验未通过，禁止确认或分配。只提示当前缺项或错误，先确定线索，再核实目标销售，修正后重新调用 prepare。'
                : '录入校验未通过，禁止确认或入库。按 available_options 的当前阶段只追问缺项或提示修正错误，不罗列选填字段。修正后重新调用 prepare。'];
        }

        $snapshot = $assign
            ? ['lead_id' => $result['lead']['id'], 'version' => $result['lead']['version'],
                'to_user_legacy_id' => $result['assignee']['id'], 'reason' => $result['reason']]
            : ['lead_id' => $result['lead_id'], 'payload' => $result['fields'], 'input' => $args,
                'duplicates' => $result['duplicates']];
        $token = $prefix.bin2hex(random_bytes(16));
        $stored = Cache::put(self::CACHE_PREFIX.$token, $snapshot + [
            'actor_id' => (int) $actor->legacy_id, 'kind' => $kind, 'created_at' => now()->timestamp,
            'summary' => $result['confirmation_summary'],
        ], self::TTL);
        abort_unless($stored, 422, '无法保存本次确认，请重新调用 prepare。');
        return $result + ['confirmation_token' => $token, 'expires_in_seconds' => self::TTL,
            'instruction' => ($assign
                ? '分配校验已通过。请将 confirmation_summary 中的线索信息、目标销售与负荷情况完整展示给用户核对。'
                : '全部字段校验已通过。请将 confirmation_summary 完整展示给用户核对。')
                .'待用户明确回复确认后，仅携带 confirmation_token 调用 action="commit" 完成'.($assign ? '分配' : '入库').'。若修改任何信息，必须重新调用 action="prepare" 校验并再次确认。'];
    }

    private function consume(mixed $token, string $prefix, string $kind, int $actorId): array
    {
        $message = '确认令牌无效、已过期或已使用，请重新调用 prepare 校验并请用户确认。';
        abort_unless(is_string($token) && preg_match('/^'.$prefix.'[0-9a-f]{32}$/D', $token), 422, $message);
        $key = self::CACHE_PREFIX.$token;
        // Laravel pull 是先取后删。只锁同一令牌的消费窗口，不把耗时的业务事务放在锁内。
        // 在锁内先核对主体，其他员工即使误用也不能消耗本人尚未确认的令牌。
        $cached = Cache::lock($key.':consume', 10)->get(function () use ($key, $kind, $actorId, $message) {
            $record = Cache::get($key);
            abort_unless(is_array($record) && $record['kind'] === $kind && $record['created_at'] + self::TTL > now()->timestamp, 422, $message);
            abort_unless($record['actor_id'] === $actorId, 403, $message);
            $taken = Cache::pull($key);
            abort_unless($taken === $record && !Cache::has($key), 422, $message);
            return $taken;
        });
        abort_unless(is_array($cached), 422, $message);
        return $cached;
    }

    private function commit(array $cached, object $actor, array $codes): array
    {
        $assign = $cached['kind'] === 'lead_assign';
        $id = $cached['lead_id'];
        // 用户确认的五分钟内，部门字典、客户身份、承接范围或线索版本都可能变化。
        // 重新检查原始选择，只允许执行原确认快照，失败也不归还令牌。
        try {
            $current = $assign
                ? $this->validateAssignPayload(Arr::only($cached, ['lead_id', 'to_user_legacy_id', 'reason']), $actor, $codes)
                : $this->validateLeadPayload($cached['input'], $actor, $codes);
            if (!$current['ready_to_confirm']) {
                abort(409, implode('、', [...$current['missing_fields'], ...$current['validation_errors']]).' 请重新调用 prepare 并确认。');
            }
            abort_if($current['confirmation_summary'] !== $cached['summary']
                || (!$assign && ($current['fields'] !== $cached['payload'] || $current['duplicates'] !== $cached['duplicates'])),
                409, '线索、客户、选项或销售承接情况已变化，请重新调用 prepare 校验并再次确认。');
            $lead = $assign
                ? $this->leads->act($id, 'assign', Arr::only($cached, ['version', 'to_user_legacy_id', 'reason']), $actor)
                : $this->leads->save($id, $cached['payload'], $actor);
        } catch (ModelNotFoundException) {
            abort(409, '相关记录已变更或不再可见，请重新调用 prepare。');
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
            $body = json_decode((string) $response->getContent(), true);
            abort($response->getStatusCode() === 409 ? 409 : 422,
                $this->output->sanitizeSecretsOnly($body['message'] ?? '客户或线索信息已变更。').' 请重新调用 prepare。');
        } catch (ValidationException $e) {
            abort(422, $this->output->sanitizeSecretsOnly(implode('、', Arr::flatten($e->errors()))).' 请重新调用 prepare。');
        }
        return $this->project(['committed' => true,
            'message' => $assign ? '线索已分配，等待目标销售接收。' : ($lead->status === 'draft' ? '线索草稿已保存。' : '线索已保存。'),
            'lead' => $lead->only(['id', 'lead_no', 'status', 'customer_name', 'version', $assign ? 'pending_user_name' : 'owner_name'])
                + ['status_label' => CrmLeadApplicationService::STATUSES[$lead->status] ?? $lead->status,
                    'department_name' => $this->customers->departmentName($lead->department_legacy_id)]]);
    }
}
