<?php

declare(strict_types=1);

namespace App\Services\Erp\Crm;

use App\Models\Erp\{AiSession, BusinessLine, SalesOrder};
use App\Services\Erp\Ai\{AiAgentService, AiBusinessContextService, AiEvidenceText};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** 仅供已校验团队范围的画像服务使用。evidence 是模型输入，禁止直接序列化到建议文件或接口。 */
final class CrmStaffProfileEvidenceService
{
    public function __construct(
        private readonly CrmOrderAmountService $orders,
        private readonly AiBusinessContextService $contexts,
    ) {}

    public function collect(int $userId, int $days): array
    {
        $now = now();
        $start = $now->copy()->subDays($days - 1)->startOfDay();
        $times = [$start, $now];
        $dates = [$start->toDateString(), $now->toDateString()];

        // 按订单销售员、商机所有人、实际跟进人分别归属。避免将代开单人、接手人或部门其他人的工作算给本人。
        $orders = SalesOrder::query()->where('sales_user_legacy_id', $userId)->whereBetween('order_date', $dates)
            ->where('order_status', '!=', 'cancelled');
        $this->orders->applyEffective($orders);
        $opportunities = DB::table('erp_crm_opportunities')->where('owner_legacy_id', $userId)
            ->where(fn ($q) => $q->whereBetween('created_at', $times)->orWhereBetween('last_contact_at', $times)
                ->orWhereBetween('stage_entered_at', $times)->orWhereBetween('won_at', $times)->orWhereBetween('lost_at', $times));
        $followups = DB::table('erp_crm_followups')->where('operator_legacy_id', $userId)->whereBetween('contacted_at', $times);
        $customers = DB::table('erp_sales_customers')->where('owner_legacy_id', $userId)
            ->whereIn('status', ['enabled', 'potential'])
            ->where(fn ($q) => $q->whereBetween('created_at', $times)->orWhereBetween('first_contact_at', $times)
                ->orWhereBetween('last_contact_at', $times)->orWhereIn('id', (clone $orders)->select('customer_id'))
                ->orWhereIn('id', (clone $opportunities)->select('customer_id'))
                ->orWhereIn('id', (clone $followups)->select('customer_id')));
        $reports = DB::table('erp_crm_daily_reports')->where('kind', 'sales')->where('scope_id', $userId)
            ->whereBetween('report_date', $dates)->whereNotNull('confirmed_at');
        $messages = $this->questions($userId, $times);
        $calls = DB::table('erp_ai_invocation_logs')->where('user_legacy_id', $userId)
            ->whereIn('channel', ['mcp', 'openapi'])->whereIn('security_level', ['L1', 'L2'])
            ->whereBetween('created_at', $times)->where('status', 'ok')->whereJsonLength('tool_codes_used', '>', 0);

        // 总数统计完整窗口。自由文本只取最近样本，结构化字段在窗口内按频次取前列。
        $counts = [
            'customers' => $customers->count(), 'opportunities' => $opportunities->count(), 'orders' => $orders->count(),
            'followups' => $followups->count(), 'daily_reports' => $reports->count(),
            'ai_sessions' => (clone $messages)->distinct()->count('session_id'), 'mcp_calls' => 0,
        ];
        $facts = [];
        $signals = array_fill_keys(array_keys($counts), []);
        $lines = BusinessLine::enabledNames()->all();
        $this->customers($customers, $signals['customers'], $facts, $lines);
        $this->products((clone $orders)->select('id')->toBase(), $signals['orders'], $facts);

        // 业务线须与已启用字典精确匹配，商机名、需求、跟进与对话只作模型线索，不能直接当作兜底标签。
        $lineCounts = (clone $opportunities)->whereIn('business_line', $lines)->groupBy('business_line')
            ->selectRaw('business_line, COUNT(*) AS frequency')->pluck('frequency', 'business_line');
        foreach ($lineCounts as $line => $count) {
            if (in_array((string) $line, $lines, true)) $this->fact($facts, 'businesses', (string) $line, (int) $count);
        }
        foreach ($opportunities->orderByDesc('updated_at')->orderByDesc('id')->limit(20)
            ->get(['business_line', 'name', 'demand_summary', 'current_blocker', 'customer_name', 'contact_name']) as $row) {
            $this->add($signals['opportunities'], [$row->business_line, $row->name, $row->demand_summary, $row->current_blocker],
                150, [$row->customer_name, $row->contact_name]);
        }
        foreach ($followups->orderByDesc('contacted_at')->orderByDesc('id')->limit(20)
            ->get(['content', 'result', 'next_plan', 'contact_name']) as $row) {
            $this->add($signals['followups'], [$row->content, $row->result, $row->next_plan], 140, [$row->contact_name]);
        }
        foreach ($reports->orderByDesc('report_date')->limit(10)->pluck('body') as $body) {
            $this->add($signals['daily_reports'], $this->reportText($body), 180);
        }
        foreach ($messages->orderByDesc('created_at')->orderByDesc('id')->limit(24)->pluck('content') as $question) {
            $this->add($signals['ai_sessions'], [$question], 120);
        }
        // 只统计包含业务工具的成功调用，个人同步和握手不计入主管可见的调用次数。
        foreach ($calls->select('id', 'tool_codes_used')->lazyById(500) as $row) {
            $hasBusinessTool = false;
            foreach ((array) json_decode($row->tool_codes_used, true) as $code) {
                if (!is_string($code) || !preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/i', $code)
                    || str_starts_with($code, 'erp.personal.') || str_starts_with($code, 'erp.cost.')
                    || AiEvidenceText::unsafe($code)) continue;
                $hasBusinessTool = true;
                $signals['mcp_calls'][$code] = ($signals['mcp_calls'][$code] ?? 0) + 1;
            }
            if ($hasBusinessTool) $counts['mcp_calls']++;
        }
        $evidence = [];
        foreach ($signals as $source => $rows) {
            arsort($rows);
            $evidence[$source] = [];
            foreach (array_slice($rows, 0, 16, true) as $text => $count) {
                $evidence[$source][] = ['text' => (string) $text, 'count' => $count];
            }
        }

        return ['source_counts' => $counts, 'evidence' => $evidence, 'fallback' => $this->fallback($facts, $days)];
    }

    private function customers(Builder $query, array &$signals, array &$facts, array $lines): void
    {
        $regions = null;
        foreach ($query->select('id', 'province', 'city', 'industry', 'full_address', 'business_lines')->lazyById(500) as $row) {
            $places = array_unique(array_filter([trim((string) $row->province), trim((string) $row->city)]));
            if (!$places && $row->full_address) {
                // 地址只在本机匹配省市词典，不把门牌、街道或收件信息送入模型。
                $regions ??= DB::table('erp_regions')->whereIn('level', [1, 2])->orderBy('level')->pluck('name');
                $prefix = preg_replace('/^中国\s*/u', '', trim($row->full_address));
                foreach ($regions as $name) {
                    if ($name !== '' && str_starts_with($prefix, $name)) {
                        $places[] = $name;
                        break;
                    }
                }
            }
            foreach ($places as $place) $this->fact($facts, 'regions', $place);
            $this->fact($facts, 'industries', $row->industry);
            $businesses = array_filter((array) json_decode((string) $row->business_lines, true), fn ($v) => in_array($v, $lines, true));
            $this->add($signals, [...$places, $row->industry, ...$businesses], 90);
        }
    }

    private function products(Builder $orderIds, array &$signals, array &$facts): void
    {
        $lines = DB::table('erp_sales_order_lines')->whereIn('sales_order_id', $orderIds)
            ->where('commercial_role', 'sale')->where('line_status', '!=', 'cancelled')->whereColumn('order_qty', '>', 'cancelled_qty')
            ->select('product_name', 'sku_name')->selectRaw('COUNT(*) AS frequency')->groupBy('product_name', 'sku_name')
            ->orderByDesc('frequency')->orderBy('product_name')->orderBy('sku_name');
        foreach ($lines->cursor() as $line) {
            $this->fact($facts, 'products', $line->product_name, (int) $line->frequency);
            $this->add($signals, [$line->product_name, $line->sku_name], 100, [], (int) $line->frequency);
        }
    }

    private function questions(int $userId, array $times): Builder
    {
        // 关联业务按销售本人当前可见范围重查，不能借管理员权限读取其已失权的会话。
        $excluded = [AiAgentService::COST_ADVISOR, 'agent_builder'];
        $sessions = AiSession::query()->where('user_legacy_id', $userId)->whereIn('security_level', ['L1', 'L2'])
            ->whereNotIn('agent_code', $excluded)
            ->whereDoesntHave('messages', fn ($q) => $q->where('agent_code', AiAgentService::COST_ADVISOR));
        $owner = DB::table('erp_legacy_admin_users')->where('legacy_id', $userId)->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])->first(['legacy_id', 'username', 'auth_group_names']);
        abort_unless($owner, 403, '销售账号不可用。');
        if ((clone $sessions)->whereNotNull('context_ref_type')->exists()) {
            $this->contexts->filterSessions($sessions, $owner);
        } else {
            $sessions->whereNull('context_ref_type');
        }

        return DB::table('erp_ai_messages')->whereIn('session_id', $sessions->select('id'))->where('role', 'user')
            ->where('status', 'completed')->whereBetween('created_at', $times)
            ->where(fn ($q) => $q->whereNull('agent_code')->orWhereNotIn('agent_code', $excluded))
            ->where(fn ($q) => $q->whereNull('attachments_json')->orWhereJsonLength('attachments_json', 0));
    }

    private function reportText(string $json): array
    {
        // 日报正文还含客户姓名、目标金额、财务快照、主管批注，只投影个人复盘与业务动作。
        $body = json_decode($json, true);
        $parts = [$body['review'] ?? null, $body['review_detail']['best_action'] ?? null];
        foreach (['pool_others' => ['today_action', 'today_result', 'max_blocker'], 'plan' => ['task', 'action', 'result']] as $key => $fields) {
            foreach (array_slice((array) ($body[$key] ?? []), 0, 5) as $row) {
                foreach ($fields as $field) $parts[] = $row[$field] ?? null;
            }
        }
        return $parts;
    }

    private function add(array &$signals, array $parts, int $limit, array $names = [], int $count = 1): void
    {
        $clean = [];
        foreach ($parts as $part) {
            if (!is_string($part) || trim($part) === '') continue;
            // 名称按完整字段替换后再截断，以免截到一半的联系人无法命中。
            $value = AiEvidenceText::excerpt($part, $names ? mb_strlen($part) : $limit);
            if ($value !== '') $clean[] = str_replace(array_filter($names), '[已隐藏]', $value);
        }
        $text = mb_substr(implode(' ', array_unique($clean)), 0, $limit);
        if ($text !== '') $signals[$text] = ($signals[$text] ?? 0) + $count;
    }

    private function fact(array &$facts, string $group, ?string $value, int $count = 1): void
    {
        $tag = trim((string) $value);
        if ($tag === '' || mb_strlen($tag) > 30 || in_array($tag, ['未知', '其他', '未填写', '市辖区'], true)) return;
        $key = $group.':'.$tag;
        $facts[$key] = ($facts[$key] ?? 0) + $count;
    }

    private function fallback(array $facts, int $days): array
    {
        $labels = ['regions' => '客户地区', 'industries' => '客户行业', 'products' => '销售订单商品', 'businesses' => '商机业务线'];
        arsort($facts);
        $result = [];
        foreach ($facts as $key => $count) {
            [$group, $tag] = explode(':', $key, 2);
            if (AiEvidenceText::unsafe($tag)) continue;
            $result[] = ['group' => $group, 'tag' => $tag, 'confidence' => $count >= 3 ? 'medium' : 'low',
                'reason' => "近{$days}天有{$count}条{$labels[$group]}记录匹配该标签。"];
            if (count($result) >= 15) break;
        }
        return $result;
    }
}
