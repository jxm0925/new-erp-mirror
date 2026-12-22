<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiAgent, AiAgentVersion};
use App\Services\Erp\AuthContextService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class AiAgentService
{
    public const COST_ADVISOR = 'cost_advisor';

    public function __construct(private readonly AuthContextService $auth, private readonly AiToolRegistry $tools) {}

    public function assertWorkspace(object $actor, array $permCodes): void
    {
        abort_unless((int) ($actor->legacy_id ?? 0) > 0 && $this->auth->isActiveUser($actor) && empty($actor->deleted_at), 401, '请先登录 ERP。');
        abort_unless($this->auth->isSuperAdmin($actor)
            || (in_array('ai.workspace.use', $permCodes, true) && in_array('ai.workspace.use', $this->auth->permissionCodes($actor), true)), 403, '没有 AI 对话工作台权限。');
    }

    public function canManage(object $actor): bool
    {
        return $this->auth->isSuperAdmin($actor) || in_array('ai.studio.manage', $this->auth->permissionCodes($actor), true);
    }

    public function ensureBuiltinAgents(): void
    {
        $generalTools = array_filter($this->tools->builtins(),
            static fn (array $tool): bool => in_array($tool['security_level'], ['L1', 'L2'], true));
        $builtins = [
            // 公司知识库随员工授权和密级变化，初始版本只保存内置工具。
            ['general', '简谈 AI · 通用助手', 'general', 'L2', array_keys($generalTools),
                '像自然的中文聊天助手一样交流。用户问 ERP 业务时主动调用可用只读工具，说明查询范围和时间；无数据、无权限或工具失败时如实说明。',
                '串联销售、客户、采购与生产记录，帮你快速查单据、看进展、理清今天的业务重点。',
                ['列出本周待交付的销售订单，标明交期与当前进度', '帮我查看近期商机的跟进记录和待确认事项', '查看双滤高配智能款的现有 SKU 与默认 BOM']],
            ['water_config', '水质配置单助手', 'sales', 'L2', ['erp.master.products_skus_boms'],
                '根据水质参数、化验单图片和可用公司知识库匹配真实商品与 SKU，输出建议配置单。先追问缺失或看不清的产水量、用途、原水指标和 380V/220V 电源条件。仅使用查询到的型号与规格，不编造去除能力、认证或配件，不触碰采购价、成本和毛利。按用户要求生成销售订单预填建议卡，由销售确认后填表，绝不保存或提交。',
                '读懂水质资料，结合真实商品与 BOM 整理配置建议，逐项列明还需客户确认的参数。',
                ['整理一份选型前需向客户确认的水质、产水量和电源参数清单', '查询双滤高配智能款的现有配置，列出关键部件', '对比现有净水设备 SKU，说明用途与配置差异']],
            ['crm_reply', '客户回复与话术', 'crm', 'L2', ['erp.crm.customers_and_followups', 'erp.master.products_skus_boms'],
                '结合聊天截图、可见客户、商机与可用公司知识库，区分客户原话和我方回复，梳理客户异议和风险，给出两到三套可直接复制的微信回复。不替公司承诺未核实的价格、交期或技术指标。按用户要求生成 CRM 跟进预填建议卡，由销售确认后填表，绝不保存或提交。',
                '结合客户跟进和产品配置拆解顾虑，起草可直接发给客户的微信回复与跟进话术。',
                ['客户说双滤高配智能款报价偏高，帮我起草一段解释配置价值的微信回复', '客户催问交期，帮我写一段不擅自承诺日期的回复', '整理近期商机的客户顾虑，并建议下一次跟进怎么问']],
            ['daily_report', '日报分析官', 'crm', 'L2', ['erp.crm.daily_reports', 'erp.crm.customers_and_followups'],
                '分析个人或团队日报目标与偏差、连续停滞客户、未响应求助。标明日期与覆盖范围，基于真实记录给出下一步行动，不把没有记录当作没有工作，不编造绩效结论。',
                '从日报和跟进记录梳理目标进展、停滞商机与待协助事项，形成有依据的行动清单。',
                ['汇总本周可见日报中的目标、实际进展和待办事项', '查看最近七天的客户跟进，哪些商机需要优先推进？', '整理本周日报里提出的求助，标明已有的处理记录']],
            ['mfg_insight', '生产情况分析官', 'manufacturing', 'L1', ['erp.mfg.order_progress', 'erp.mfg.rework_and_labor'],
                '分析工单交期风险、子件未开子工单卡点、返工热点和工时偏差。需要详情时继续查询主子工单树和缺件提醒。只使用生产数量、工序、人员、时间，不输出价格、计酬金额、成本或毛利。',
                '聚焦工单进度、子件卡点、返工与实际工时，帮车间及时发现交期风险和待协调事项。',
                ['查看本周待完工工单，按交期列出当前工序与风险', '哪些工单有缺件提醒或子件尚未开工？', '汇总本周焊接、打磨和总装的返工及实际工时']],
            [self::COST_ADVISOR, '成本核算参谋', 'finance', 'L3', AiToolRegistry::COST_TOOLS,
                '围绕水处理设备的订单毛利、BOM 报价和制造成本提供只读分析。先核对订单号或规格，再引用工具核算结果，逐项指出成本来源与未结清原因。',
                '按订单拆解五项实际成本，按默认 BOM 估算报价，追踪采购涨跌和低毛利订单。',
                ['拆解最近发货的净水设备订单，分别列出材料、包装、承运费、提成和售后损耗',
                    '双滤高配智能款做 3 台，按默认 BOM 测算成本，标出缺价物料和采购涨跌超过 10% 的物料',
                    '查看近 30 天各产品的毛利和亏损订单，区分已结清与含在制的订单',
                    '双滤高配智能款每台拟报价 8000 元，比较原价、95 折、9 折和 85 折的预计毛利']],
        ];
        foreach ($builtins as [$code, $name, $category, $level, $toolCodes, $prompt, $description, $quickPrompts]) {
            if (AiAgent::withTrashed()->where('code', $code)->exists()) continue;
            DB::transaction(function () use ($code, $name, $category, $level, $toolCodes, $prompt, $description, $quickPrompts): void {
                // 唯一 code + 事务防并发初始化；已软删除的内置项也视为管理员决定，绝不复活或覆盖。
                $agent = AiAgent::withTrashed()->firstOrCreate(['code' => $code], [
                    'name' => $name, 'description' => $description, 'category' => $category, 'scope_type' => 'system',
                    'security_level' => $level, 'status' => 'published', 'allow_external_mcp' => false,
                ]);
                if (!$agent->wasRecentlyCreated) return;
                $version = AiAgentVersion::create(['agent_id' => $agent->id, 'version_no' => 1, 'temperature' => 0.3,
                    'system_prompt' => $prompt, 'tool_codes' => $toolCodes, 'quick_prompts' => $quickPrompts, 'published_at' => now(), 'change_summary' => '内置智能体初始版本']);
                $agent->update(['published_version_id' => $version->id]);
            }, 3);
        }
    }

    private function includeGeneralTools(AiAgent $agent, array $catalog): void
    {
        $version = $agent->publishedVersion;
        if (!$version) return;
        $codes = $version->tool_codes ?? [];
        // 直接使用当前员工、当前密级的可用目录。只在内存补齐，不能将某位员工的授权固化到发布版本。
        if ($agent->scope_type === 'system' && in_array($agent->code, ['general', 'water_config', 'crm_reply'], true)) {
            if ($agent->code === 'general') {
                if ($agent->security_level === 'L2') $codes[] = 'erp.purchase.documents';
                $codes[] = AiToolRegistry::PERSONAL_KNOWLEDGE;
            }
            foreach ($catalog as $code => $tool) {
                if ($tool['source_type'] === 'dify_kb') $codes[] = $code;
            }
        }
        // 20 项限制针对人工提交的版本，不能截断运行时接入的知识库。
        $version->tool_codes = array_values(array_unique(array_intersect($codes, array_keys($catalog))));
    }

    private function visibleQuery(object $actor, array $permCodes): Builder
    {
        // 先限定密级，再判断工作室管理权。保留代码即使被旧数据错误标成低密级也不能作为普通智能体运行。
        $cost = in_array('ai.cost.analyze', $permCodes, true)
            && in_array('ai.cost.analyze', $this->auth->permissionCodes($actor), true);
        $query = AiAgent::query()->where(function (Builder $levels) use ($cost): void {
            $levels->whereIn('security_level', ['L1', 'L2'])->where('code', '!=', self::COST_ADVISOR);
            if ($cost) {
                $levels->orWhere(fn (Builder $q) => $q->where('security_level', 'L3')->where('scope_type', 'system')
                    ->where('code', self::COST_ADVISOR)->where('allow_external_mcp', false));
            }
        });
        if ($this->canManage($actor)) return $query;
        $roles = DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_legacy_id', $actor->legacy_id)->where('r.enabled', true)->pluck('r.code')->all();
        return $query->where(function ($q) use ($actor, $roles): void {
            $q->where(fn ($personal) => $personal->where('scope_type', 'personal')->where('owner_legacy_id', $actor->legacy_id))
                ->orWhere(function ($system) use ($roles): void {
                    $system->where('scope_type', 'system')->where(function ($visible) use ($roles): void {
                        $visible->whereNull('visibility_roles')->orWhereJsonLength('visibility_roles', 0);
                        foreach ($roles as $role) $visible->orWhereJsonContains('visibility_roles', $role);
                    });
                });
        });
    }

    public function listing(object $actor, array $permCodes, array $filters = []): array
    {
        $this->assertWorkspace($actor, $permCodes);
        $query = $this->visibleQuery($actor, $permCodes)->with('publishedVersion');
        if (!empty($filters['workspace_only'])) {
            // 管理员在工作室能管理他人的个人项，工作台需要在分页前排除这些项。
            $query->where(fn (Builder $q) => $q->where('scope_type', 'system')
                ->orWhere(fn (Builder $personal) => $personal->where('scope_type', 'personal')->where('owner_legacy_id', $actor->legacy_id)))
                ->whereHas('publishedVersion', fn (Builder $version) => $version->whereColumn('agent_id', 'erp_ai_agents.id'));
        }
        if (empty($filters['include_disabled'])) $query->where('status', 'published');
        elseif (!$this->canManage($actor)) $query->where(fn ($q) => $q->where('status', 'published')->orWhere('owner_legacy_id', $actor->legacy_id));
        if (!empty($filters['keyword'])) $query->where('name', 'like', '%'.addcslashes($filters['keyword'], '\\%_').'%');
        $catalogs = [];
        return $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 10)->through(function (AiAgent $agent) use ($actor, $permCodes, &$catalogs): array {
            return $this->formatForWorkspace($agent, $actor, $permCodes, $catalogs);
        })->toArray();
    }

    private function formatForWorkspace(AiAgent $agent, object $actor, array $permCodes, array &$catalogs = []): array
    {
        $level = $agent->security_level;
        $catalogs[$level] ??= $this->tools->availableForAgent($actor, $permCodes, $level);
        $this->includeGeneralTools($agent, $catalogs[$level]);
        $mine = $agent->scope_type === 'personal' && (int) $agent->owner_legacy_id === (int) $actor->legacy_id;
        return $agent->toArray() + ['is_mine' => $mine, 'can_manage' => $level !== 'L3' && ($this->canManage($actor) || $mine)];
    }

    private function visiblePublishedAgent(string $code, object $actor, array $permCodes): ?AiAgent
    {
        $agent = $this->visibleQuery($actor, $permCodes)->where('code', $code)->where('status', 'published')->with('publishedVersion')->first();
        return $agent && $agent->publishedVersion && (int) $agent->publishedVersion->agent_id === (int) $agent->id ? $agent : null;
    }

    public function findForWorkspace(string $code, object $actor, array $permCodes): ?array
    {
        $this->assertWorkspace($actor, $permCodes);
        $agent = $this->visiblePublishedAgent($code, $actor, $permCodes);
        return $agent ? $this->formatForWorkspace($agent, $actor, $permCodes) : null;
    }

    public function resolve(string $code, object $actor, array $permCodes): array
    {
        $this->assertWorkspace($actor, $permCodes);
        if ($code === 'agent_builder') {
            $catalog = array_values(array_map(fn ($t) => array_intersect_key($t, array_flip(['code', 'name', 'description'])), $this->tools->availableForAgent($actor, $permCodes)));
            return ['id' => null, 'code' => 'agent_builder', 'name' => '对话创建智能体', 'security_level' => 'L2', 'tool_codes' => [], 'temperature' => 0.3,
                'system_prompt' => '你帮助员工用自然语言设计个人智能体，逐步明确目的、输入、输出和边界。你只能建议当前真实可用工具，不能承诺未实现能力；不能创建 L3 成本能力或外部 MCP。'
                    .'在设计足够明确后，在回复末尾输出一个 ```agent_draft JSON 代码块。JSON 字段：name、description、category、security_level(L1/L2)、scope_type(personal)、system_prompt、tool_codes(业务 code 数组)、quick_prompts(字符串数组)。'
                    .'缺少的业务能力单独列为 missing_capabilities，发布需用户点击确认，聊天本身不会自动发布。当前真实工具目录：'
                    .json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
        $agent = $this->visiblePublishedAgent($code, $actor, $permCodes);
        abort_unless($agent, 404, '智能体不存在、已停用或不在可见范围。');
        $this->includeGeneralTools($agent, $this->tools->availableForAgent($actor, $permCodes, $agent->security_level));
        return ['id' => $agent->id, 'code' => $agent->code, 'name' => $agent->name, 'security_level' => $agent->security_level]
            + $agent->publishedVersion->only(['system_prompt', 'tool_codes', 'quick_prompts', 'temperature', 'service_code', 'model_name']);
    }

    private function validateDraft(array $draft, object $actor, array $permCodes, bool $filterTools): array
    {
        $this->assertWorkspace($actor, $permCodes);
        $data = Validator::make($draft, [
            'agent_id' => 'sometimes|integer|min:1', 'business_version' => 'sometimes|integer|min:1',
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:500', 'category' => 'sometimes|string|max:32',
            'scope_type' => 'sometimes|in:personal,system', 'security_level' => 'sometimes|in:L1,L2',
            'visibility_roles' => 'nullable|array|max:50', 'visibility_roles.*' => 'string|max:80|distinct',
            'system_prompt' => 'required|string|max:12000', 'tool_codes' => 'present|array|max:20', 'tool_codes.*' => 'required|string|max:80|distinct',
            'quick_prompts' => 'nullable|array|max:8', 'quick_prompts.*' => 'string|max:200',
            'output_hints' => 'nullable|array|max:8', 'output_hints.*' => 'string|max:300',
            'change_summary' => 'nullable|string|max:500', 'temperature' => 'sometimes|numeric|min:0|max:2',
            'service_code' => 'nullable|string|max:64', 'model_name' => 'nullable|string|max:120',
            'missing_capabilities' => 'nullable|array|max:20', 'missing_capabilities.*' => 'string|max:200',
        ])->validate();
        $data += ['scope_type' => 'personal', 'security_level' => 'L2', 'category' => 'general', 'temperature' => 0.3];
        $data['name'] = trim($data['name']);
        $data['system_prompt'] = trim($data['system_prompt']);
        abort_if($data['name'] === '' || $data['system_prompt'] === '', 422, '智能体名称和指引不能为空。');
        abort_if($data['scope_type'] === 'system' && !$this->canManage($actor), 403, '只有智能体管理员可以发布系统智能体。');
        $available = $this->tools->availableForAgent($actor, $permCodes, $data['security_level']);
        $missing = array_values(array_diff($data['tool_codes'], array_keys($available)));
        abort_if(!$filterTools && $missing, 422, '草稿含不存在、无权限或分级不符的工具，请重新选择。');
        $data['tool_codes'] = array_values(array_intersect($data['tool_codes'], array_keys($available)));
        $data['missing_capabilities'] = array_slice(array_values(array_unique(array_merge($data['missing_capabilities'] ?? [], $missing))), 0, 20);
        if ($data['scope_type'] === 'personal') $data['visibility_roles'] = null;
        elseif (!empty($data['visibility_roles'])) {
            $valid = DB::table('erp_rbac_roles')->where('enabled', true)->whereIn('code', $data['visibility_roles'])->pluck('code')->all();
            abort_if(array_diff($data['visibility_roles'], $valid), 422, '可见角色包含不存在或已停用的角色。');
        }
        return $data;
    }

    public function draftCard(string $content, object $actor, array $permCodes): ?array
    {
        if (!preg_match_all('/```agent_draft\s*\r?\n([\s\S]*?)\r?\n```/u', $content, $matches)) return null;
        $draftJson = $matches[1][array_key_last($matches[1])];
        try {
            abort_if(strlen($draftJson) > 32768, 422);
            $draft = json_decode($draftJson, true, 32, JSON_THROW_ON_ERROR);
            abort_unless(is_array($draft) && !array_is_list($draft), 422);
            // 模型不能指定更新目标；对话创建卡始终是新草稿，人工编辑走显式管理入口。
            unset($draft['agent_id'], $draft['business_version']);
            return ['type' => 'agent_draft', 'valid' => true, 'draft' => $this->validateDraft($draft, $actor, $permCodes, true)];
        } catch (Throwable) {
            return ['type' => 'agent_draft', 'valid' => false, 'message' => '草稿格式或权限不符合要求，请让助手重新生成 L1/L2 智能体草稿。'];
        }
    }

    public function publishFromDraft(array $draft, object $actor, array $permCodes): array
    {
        $data = $this->validateDraft($draft, $actor, $permCodes, false);
        return DB::transaction(function () use ($data, $actor): array {
            $name = (string) ($actor->nickname ?: $actor->username);
            if (!empty($data['agent_id'])) {
                $agent = AiAgent::query()->lockForUpdate()->findOrFail($data['agent_id']);
                $this->assertOwner($agent, $actor);
                abort_unless(isset($data['business_version']) && (int) $data['business_version'] === (int) $agent->business_version, 409, '智能体已更新，请刷新后重试。');
                abort_if($agent->scope_type !== $data['scope_type'], 422, '已发布智能体不能变更归属范围，请创建新的智能体。');
            } else {
                $agent = new AiAgent(['code' => 'custom_'.Str::lower((string) Str::ulid()), 'scope_type' => $data['scope_type'],
                    'owner_legacy_id' => $data['scope_type'] === 'personal' ? (int) $actor->legacy_id : null,
                    'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $name, 'business_version' => 0]);
            }
            $agent->fill(array_intersect_key($data, array_flip(['name', 'description', 'category', 'security_level', 'visibility_roles'])));
            // 内容版本和启停独立。以锁内状态为准，停用中的智能体只能由显式启用操作恢复。
            $status = $agent->exists && $agent->status === 'disabled' ? 'disabled' : 'published';
            $agent->fill(['status' => $status, 'allow_external_mcp' => false, 'updated_by_legacy_id' => $actor->legacy_id,
                'updated_by_name' => $name, 'business_version' => (int) $agent->business_version + 1]);
            $agent->save();
            // 父记录行锁串行化版本分配，版本历史只追加；停用、修改和删除同样取得此锁。
            $number = (int) AiAgentVersion::where('agent_id', $agent->id)->max('version_no') + 1;
            $version = AiAgentVersion::create(array_intersect_key($data, array_flip(['system_prompt', 'tool_codes', 'quick_prompts', 'output_hints', 'temperature', 'service_code', 'model_name', 'change_summary']))
                + ['agent_id' => $agent->id, 'version_no' => $number, 'published_by_legacy_id' => $actor->legacy_id, 'published_by_name' => $name, 'published_at' => now()]);
            $agent->update(['published_version_id' => $version->id]);
            return $agent->load('publishedVersion')->toArray();
        }, 3);
    }

    private function assertOwner(AiAgent $agent, object $actor): void
    {
        abort_unless($this->canManage($actor) || ($agent->scope_type === 'personal' && (int) $agent->owner_legacy_id === (int) $actor->legacy_id), 403, '只能管理本人创建的个人智能体。');
        abort_unless(in_array($agent->security_level, ['L1', 'L2'], true) && $agent->code !== self::COST_ADVISOR, 403, '此智能体不允许通过普通接口管理。');
    }

    public function update(int $id, array $input, object $actor, array $permCodes): array
    {
        $this->assertWorkspace($actor, $permCodes);
        $data = Validator::make($input, ['business_version' => 'required|integer|min:1', 'status' => 'sometimes|in:published,disabled'])->validate();
        if (array_key_exists('status', $input)) {
            abort_if(array_diff(array_keys($input), ['business_version', 'status']), 422, '启停与内容修改请分开提交。');
            return DB::transaction(function () use ($id, $data, $actor): array {
                $agent = AiAgent::query()->lockForUpdate()->findOrFail($id);
                $this->assertOwner($agent, $actor);
                abort_unless((int) $agent->business_version === (int) $data['business_version'], 409, '智能体已更新，请刷新。');
                abort_unless($agent->published_version_id, 422, '请先发布有效版本。');
                $agent->update(['status' => $data['status'], 'business_version' => $agent->business_version + 1,
                    'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $actor->nickname ?: $actor->username]);
                return $agent->toArray();
            }, 3);
        }
        $agent = AiAgent::query()->with('publishedVersion')->findOrFail($id);
        $this->assertOwner($agent, $actor);
        $draft = array_replace($agent->only(['name', 'description', 'category', 'scope_type', 'security_level', 'visibility_roles']),
            $agent->publishedVersion?->only(['system_prompt', 'tool_codes', 'quick_prompts', 'output_hints', 'temperature', 'service_code', 'model_name']) ?? [], $input);
        $draft['agent_id'] = $id;
        return $this->publishFromDraft($draft, $actor, $permCodes);
    }

    public function delete(int $id, int $version, object $actor, array $permCodes): void
    {
        $this->assertWorkspace($actor, $permCodes);
        DB::transaction(function () use ($id, $version, $actor): void {
            $agent = AiAgent::query()->lockForUpdate()->findOrFail($id);
            $this->assertOwner($agent, $actor);
            abort_unless((int) $agent->business_version === $version, 409, '智能体已更新，请刷新。');
            $agent->update(['status' => 'disabled', 'business_version' => $agent->business_version + 1,
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $actor->nickname ?: $actor->username]);
            $agent->delete();
        }, 3);
    }
}
