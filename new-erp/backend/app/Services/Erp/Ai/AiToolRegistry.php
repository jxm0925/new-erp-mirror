<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\{AiConnector, AiTool};
use App\Services\Erp\{AuthContextService, SalesCostVisibilityService};
use Illuminate\Support\Facades\{Schema, Validator};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** 模型只得到目录；工具名、参数、权限与分级都必须在服务端再次校验。 */
final class AiToolRegistry
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly SalesCostVisibilityService $costs,
        private readonly AiErpReadTools $reads,
        private readonly AiDynamicToolRunner $dynamic,
        private readonly AiToolOutput $output,
    ) {}

    public function builtins(): array
    {
        $keyword = ['type' => 'string', 'maxLength' => 120, 'description' => '单号、名称或规格关键词'];
        $limit = ['type' => 'integer', 'minimum' => 1, 'maximum' => 15, 'default' => 10];
        $rows = [
            ['erp.sales.orders', '销售订单与发货', '查询当前账号可见的销售订单、行数量与发货摘要；销售金额另行鉴权。', 'L2', ['sales_order.view'],
                ['keyword' => $keyword, 'limit' => $limit]],
            ['erp.crm.customers_and_followups', '客户商机与跟进', '搜索可见客户、九步法商机阶段、预计金额、最大障碍及最近跟进。', 'L2', ['sales.customer', 'sales.customer.view', 'crm.opportunity.view', 'crm.lead.view'],
                ['keyword' => $keyword, 'limit' => $limit]],
            ['erp.crm.daily_reports', '日报作战表', '读取指定日期范围的已保存日报，分析目标、偏差、连续停滞客户与求助；默认近七天。', 'L2', ['crm.lead.view'],
                ['date_from' => ['type' => 'string', 'format' => 'date'], 'date_to' => ['type' => 'string', 'format' => 'date'], 'limit' => $limit]],
            ['erp.mfg.order_progress', '生产订单进度', '查询销售或备货订单主子工单树、按台完成统计、当前工序人员及未开子工单提醒；零价格零成本。', 'L1', [],
                ['keyword' => $keyword, 'scope' => ['type' => 'string', 'enum' => ['sales', 'stock']], 'order_id' => ['type' => 'integer', 'minimum' => 1], 'limit' => $limit]],
            ['erp.mfg.rework_and_labor', '车间返工与工时', '统计近 N 天不合格报工热点，以及当前在制工单标准工时与实际计时；不含计酬金额。', 'L1', ['production.work_order.view', 'production.task.view', 'production.task.execute'],
                ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'default' => 7], 'limit' => $limit]],
            ['erp.master.products_skus_boms', '商品 SKU 与默认 BOM', '搜索启用商品、SKU、规格和对外参考售价；有 BOM 阅读权限时附已审核默认组成物料，不含采购价或成本。', 'L2',
                ['master.sku', 'master.sku.view', 'sales_order.view', 'crm.lead.view', 'crm.opportunity.view', 'bom.manage', 'bom.manage.view', 'bom.expand', 'production.work_order.view', 'production.task.view', 'production.task.execute'],
                ['keyword' => $keyword, 'limit' => $limit]],
        ];
        $result = [];
        foreach ($rows as [$code, $name, $description, $level, $permissions, $properties]) {
            $result[$code] = ['code' => $code, 'name' => $name, 'description' => $description,
                'parameters' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
                'source_type' => 'builtin', 'enabled' => true, 'max_limit' => 15, 'business_version' => 0,
                'security_level' => $level, 'sensitivity_level' => $level, 'required_permissions' => $permissions, 'allow_external_mcp' => false];
        }
        return $result;
    }

    public function builtinOverrides(): array
    {
        $definitions = $this->builtins();
        if (!Schema::hasTable('erp_ai_tools')) return $definitions;

        $rows = AiTool::query()->where('source_type', 'builtin')->whereIn('code', array_keys($definitions))
            ->get(['id', 'code', 'name', 'description', 'allow_external_mcp', 'enabled', 'business_version', 'config_json']);
        foreach ($rows as $tool) {
            if (!isset($definitions[$tool->code])) continue;
            // 覆盖行永远不决定内置权限、分级、处理器或参数类型。
            $max = max(1, min(15, (int) ($tool->config_json['max_limit'] ?? 15)));
            $entry = &$definitions[$tool->code];
            $entry = array_replace($entry, $tool->only(['id', 'name', 'description', 'allow_external_mcp', 'enabled', 'business_version']));
            $entry['max_limit'] = $max;
            $entry['parameters']['properties']['limit']['maximum'] = $max;
            $entry['parameters']['properties']['limit']['default'] = min(10, $max);
            unset($entry);
        }
        return $definitions;
    }

    public function searchSchema(string $source, array $config): array
    {
        $max = max(1, min(15, (int) ($config['max_limit'] ?? 15)));
        $keyword = $source === 'http_readonly' || !empty($config['search_fields']);
        $properties = $keyword ? ['keyword' => ['type' => 'string', 'maxLength' => 120]] : [];
        $properties['limit'] = ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'default' => min(10, $max)];
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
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
        $max = max(1, min(15, (int) ($config['max_limit'] ?? 15)));
        $permissions = $tool->required_permissions_json ?? [];
        if ($source === 'erp_view') $entity ??= AiDynamicToolRunner::builtinEntities()[$config['entity'] ?? ''] ?? null;
        $schema = $remote ? ($tool->parameters_schema_json ?? []) : $this->searchSchema($source, $config);
        if ($remote && empty($schema['properties'])) $schema['properties'] = (object) [];
        return [
            'code' => $tool->code, 'name' => $tool->name, 'description' => $tool->description,
            'business_version' => $tool->business_version, 'source_type' => $source, 'enabled' => $tool->enabled,
            'required_permissions' => $permissions, 'entity_permissions' => $entity['required_permissions'] ?? [],
            'security_level' => $tool->security_level, 'sensitivity_level' => $tool->security_level,
            'allow_external_mcp' => !$remote && $tool->allow_external_mcp, 'parameters' => $schema, 'max_limit' => $max,
        ];
    }

    public function definitions(): array
    {
        return $this->catalog();
    }

    private function catalog(?object $actor = null, array $actual = [], bool $super = false): array
    {
        $builtins = $this->builtinOverrides();
        $result = array_filter($builtins, fn ($tool) => $tool['enabled']);
        if (!Schema::hasTable('erp_ai_tools')) return $result;
        $rows = AiTool::query()->where('enabled', true)->whereIn('source_type', ['erp_view', 'http_readonly', 'mcp_remote'])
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
                || !in_array($tool->source_type, ['erp_view', 'http_readonly', 'mcp_remote'], true)) continue;
            if ($tool->source_type === 'mcp_remote' && !in_array($tool->remote_tool_name, $connectors[$tool->connector_id] ?? [], true)) continue;
            if ($tool->source_type === 'erp_view') {
                $config = $tool->config_json ?? [];
                $entities ??= $this->dynamic->entityCatalog();
                if (!is_string($config['entity'] ?? null) || !isset($entities[$config['entity']])) continue;
                $entity = $entities[$config['entity']];
                if ($actor && !$this->dynamic->visibleFields($config, $actor, $actual, $super, $entity)) continue;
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

    public function available(object $actor, array $permCodes, string $level = 'L2'): array
    {
        if (!$this->auth->isActiveUser($actor) || !empty($actor->deleted_at) || (int) ($actor->legacy_id ?? 0) <= 0) return [];
        // 传入权限只用于缩小范围，不能伪造权限数组扩大授权。
        $actual = array_intersect($permCodes, $this->auth->permissionCodes($actor));
        $super = $this->auth->isSuperAdmin($actor);
        if (!in_array($level, ['L1', 'L2'], true)) return [];
        return array_filter($this->catalog($actor, $actual, $super), fn ($tool) => ($level !== 'L1' || $tool['sensitivity_level'] === 'L1')
            && ($super || !$tool['required_permissions'] || array_intersect($tool['required_permissions'], $actual)));
    }

    public function availableForExternalToken(object $actor, array $permCodes, array $allowedTools, string $maxLevel): array
    {
        return array_filter($this->available($actor, $permCodes, $maxLevel), static fn ($tool) =>
            in_array($tool['code'], $allowedTools, true) && $tool['allow_external_mcp'] === true
            && in_array($tool['security_level'], ['L1', 'L2'], true) && $tool['source_type'] !== 'mcp_remote');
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

    public function execute(
        string $code, array $arguments, object $actor, array $permCodes, string $level = 'L2', ?array $allowedTools = null,
    ): array {
        $started = microtime(true);
        $definition = null;
        $ok = $denied = $invalid = false;
        try {
            // 外部调用在真正执行时重算交集，不能沿用 tools/list 时返回的过期目录。
            $catalog = $allowedTools === null ? $this->available($actor, $permCodes, $level)
                : $this->availableForExternalToken($actor, $permCodes, $allowedTools, $level);
            $definition = $catalog[$code] ?? null;
            abort_unless($definition, 403, '当前账号无权读取此业务工具。');
            if ($definition['source_type'] === 'mcp_remote') {
                abort_if(strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 32768, 422);
                $this->validateRemoteValue($arguments, $definition['parameters']);
                $args = $arguments;
            } else {
                abort_if(array_diff(array_keys($arguments), array_keys($definition['parameters']['properties'])), 422);
                $args = Validator::make($arguments, [
                    'keyword' => 'sometimes|string|max:120', 'limit' => 'sometimes|integer|min:1|max:15',
                    'scope' => 'sometimes|in:sales,stock', 'order_id' => 'sometimes|integer|min:1',
                    'days' => 'sometimes|integer|min:1|max:90', 'date_from' => 'sometimes|date_format:Y-m-d',
                    'date_to' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
                ])->validate();
                $args['limit'] = min($definition['max_limit'], (int) ($args['limit'] ?? 10));
            }
            if ($definition['source_type'] === 'builtin') {
                $data = $this->runBuiltin($code, $args, $actor);
            } else {
                // 目录校验和加载密文之间可能发生编辑或停用，拒绝用新配置执行旧授权。
                $tool = AiTool::query()->where('code', $code)->where('enabled', true)
                    ->where('business_version', $definition['business_version'])->where('source_type', $definition['source_type'])->first();
                abort_unless($tool, 403);
                $data = match ($tool->source_type) {
                    'erp_view' => $this->dynamic->runErpView($tool, $args, $actor, $permCodes),
                    'http_readonly' => $this->dynamic->runHttpReadonly($tool, $args, $actor),
                    'mcp_remote' => $this->dynamic->runMcpRemote($tool, $args),
                    default => abort(403),
                };
            }
            // 原工具存在按多种类型分别取 limit 或按工单展开树的情况，最终摘要仍需遵守管理员配置上限。
            $max = $definition['source_type'] === 'mcp_remote' ? 15 : $args['limit'];
            if (count($data['items'] ?? []) > $max) {
                $data['items'] = array_slice($data['items'], 0, $max);
                $data['truncated'] = true;
            }
            $data = $this->compact($this->output->sanitize($data));
            $summary = '已读取 '.count($data['items'] ?? []).' 项'.$definition['name'].'摘要';
            $ok = true;
        } catch (Throwable $e) {
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : ($e instanceof WorkOrderDomainException ? $e->status : null);
            $denied = in_array($status, [401, 403], true);
            $invalid = $status === 422 || $e instanceof ValidationException;
            $summary = $denied ? '无权读取该业务范围' : ($invalid ? '工具参数或配置无效' : '读取未完成，请缩小条件或稍后重试');
            // SQL、模型输出、凭据及原始异常都不进入对话或审计摘要。
            $data = ['error' => $denied ? 'permission_denied' : ($invalid ? 'invalid_arguments' : 'tool_failed'), 'message' => $summary];
        }
        return ['payload_for_llm' => json_encode($this->costs->redact($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'trace_summary' => ['tool' => $definition ? $code : 'unknown', 'name' => $definition['name'] ?? '未知工具',
                'security_level' => $definition['security_level'] ?? null, 'invalid' => $invalid,
                'summary' => $summary, 'ms' => (int) round((microtime(true) - $started) * 1000), 'ok' => $ok, 'denied' => $denied]];
    }

    private function runBuiltin(string $code, array $args, object $actor): array
    {
        return match ($code) {
            'erp.sales.orders' => $this->reads->salesOrders($args, $actor),
            'erp.crm.customers_and_followups' => $this->reads->customersAndFollowups($args, $actor),
            'erp.crm.daily_reports' => $this->reads->dailyReports($args, $actor),
            'erp.mfg.order_progress' => $this->reads->orderProgress($args, $actor),
            'erp.mfg.rework_and_labor' => $this->reads->reworkAndLabor($args, $actor),
            'erp.master.products_skus_boms' => $this->reads->productsSkusBoms($args, $actor),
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

    private function compact(array $data): array
    {
        $truncated = false;
        $trim = function ($value, int $textLimit = 500, ?int $listLimit = null) use (&$trim, &$truncated) {
            if (is_string($value)) {
                if (mb_strlen($value) <= $textLimit) return $value;
                $truncated = true;
                return mb_substr($value, 0, $textLimit - 1).'…';
            }
            if (!is_array($value)) return $value;
            if ($listLimit !== null && array_is_list($value) && count($value) > $listLimit) {
                $value = array_slice($value, 0, $listLimit);
                $truncated = true;
            }
            return array_map(fn ($child) => $trim($child, $textLimit, $listLimit), $value);
        };
        $data = $trim($data);
        // 先压缩单条长日报/工单树，再裁剪条数；否则一条大记录就会被整条删光，返回空数据误导模型。
        foreach ($data['items'] ?? [] as $index => $item) {
            foreach ([[240, 3], [120, 2], [60, 1]] as [$textLimit, $listLimit]) {
                if (mb_strlen(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) <= 1800) break;
                $item = $trim($item, $textLimit, $listLimit);
            }
            $data['items'][$index] = $item;
        }
        if ($truncated) $data['truncated'] = true;
        // 以整条摘要裁剪，始终保持有效 JSON，不能截断 JSON 字符串冒充完整查询结果。
        while (mb_strlen(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > 6000 && !empty($data['items'])) {
            array_pop($data['items']);
            $data['truncated'] = true;
        }
        return $data;
    }
}
