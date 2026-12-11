<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\AuthContextService;
use App\Services\Erp\SalesCostVisibilityService;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** 模型只得到目录；工具名、参数、权限与分级都必须在服务端再次校验。 */
final class AiToolRegistry
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly SalesCostVisibilityService $costs,
        private readonly AiErpReadTools $reads,
    ) {}

    public function definitions(): array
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
                'sensitivity_level' => $level, 'required_permissions' => $permissions, 'allow_external_mcp' => false];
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
        return array_filter($this->definitions(), fn ($tool) => ($level !== 'L1' || $tool['sensitivity_level'] === 'L1')
            && ($super || !$tool['required_permissions'] || array_intersect($tool['required_permissions'], $actual)));
    }

    public function forModel(array $catalog): array
    {
        return array_values(array_map(fn ($tool) => ['type' => 'function', 'function' => [
            // OpenAI 兼容函数名不接受点号；业务 code 保持原样，仅在传输层做固定映射。
            'name' => str_replace('.', '_', $tool['code']), 'description' => $tool['name'].'：'.$tool['description'], 'parameters' => $tool['parameters'],
        ]], $catalog));
    }

    public function codeForFunction(string $name): ?string
    {
        foreach ($this->definitions() as $code => $tool) if (str_replace('.', '_', $code) === $name) return $code;
        return null;
    }

    public function execute(string $code, array $arguments, object $actor, array $permCodes, string $level = 'L2'): array
    {
        $started = microtime(true);
        $definition = $this->definitions()[$code] ?? null;
        $ok = false;
        $denied = false;
        try {
            abort_unless(isset($this->available($actor, $permCodes, $level)[$code]), 403, '当前账号无权读取此业务工具。');
            abort_if(array_diff(array_keys($arguments), array_keys($definition['parameters']['properties'])), 422, '工具参数不受支持。');
            $args = Validator::make($arguments, [
                'keyword' => 'sometimes|string|max:120', 'limit' => 'sometimes|integer|min:1|max:15',
                'scope' => 'sometimes|in:sales,stock', 'order_id' => 'sometimes|integer|min:1',
                'days' => 'sometimes|integer|min:1|max:90', 'date_from' => 'sometimes|date_format:Y-m-d',
                'date_to' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
            ])->validate();
            $data = match ($code) {
                'erp.sales.orders' => $this->reads->salesOrders($args, $actor),
                'erp.crm.customers_and_followups' => $this->reads->customersAndFollowups($args, $actor),
                'erp.crm.daily_reports' => $this->reads->dailyReports($args, $actor),
                'erp.mfg.order_progress' => $this->reads->orderProgress($args, $actor),
                'erp.mfg.rework_and_labor' => $this->reads->reworkAndLabor($args, $actor),
                'erp.master.products_skus_boms' => $this->reads->productsSkusBoms($args, $actor),
            };
            $data = $this->compact($this->costs->redact($data));
            $count = count($data['items'] ?? []);
            $summary = '已读取 '.$count.' 项'.$definition['name'].'摘要';
            $ok = true;
        } catch (Throwable $e) {
            $denied = $e instanceof HttpExceptionInterface && $e->getStatusCode() === 403;
            $summary = $denied ? '无权读取该业务范围' : '读取未完成，请缩小条件或稍后重试';
            // SQL、模型输出、凭据及原始异常都不进入对话或审计摘要。
            $data = ['error' => $denied ? 'permission_denied' : 'tool_failed', 'message' => $summary];
        }
        return ['payload_for_llm' => json_encode($this->costs->redact($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'trace_summary' => ['tool' => $definition ? $code : 'unknown', 'name' => $definition['name'] ?? '未知工具',
                'summary' => $summary, 'ms' => (int) round((microtime(true) - $started) * 1000), 'ok' => $ok, 'denied' => $denied]];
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
