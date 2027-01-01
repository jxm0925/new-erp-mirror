<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Erp\Crm\CrmFollowupTimeline;
use App\Services\Erp\Crm\CrmOpportunityNamingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RefreshCrmOpportunityNames extends Command
{
    protected $signature = 'erp:crm-refresh-opportunity-names
        {--dry-run : 只统计变更并输出脱敏样本}
        {--ai : 若已配置可用AI模型则优先调用AI提炼}
        {--force : 忽略已有规范名称，重新提炼选中范围内的全部商机}
        {--batch-size=25 : 每次 AI 请求的商机数量（1 至 30）}
        {--backfill-contact-facts : 同步回填商机与来源线索打通后的首联/末联时间与最近跟进摘要}
        {--limit=0} {--chunk=200}';

    protected $description = '按订单、需求和沟通记录分批整理历史商机名称，可同步回填联系事实';

    private const FACTS = ['first_contact_at', 'last_contact_at', 'latest_followup_summary'];

    public function handle(CrmOpportunityNamingService $naming): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);
        $batchSize = filter_var($this->option('batch-size'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 0 || $chunk === false || $chunk < 1
            || $batchSize === false || $batchSize < 1 || $batchSize > 30) {
            fwrite(STDERR, "limit 必须为非负整数，chunk 必须为正整数，batch-size 必须为 1 至 30 的整数。\n");
            return self::INVALID;
        }
        $stats = [
            'dry_run' => (bool) $this->option('dry-run'), 'ai' => (bool) $this->option('ai'),
            'force' => (bool) $this->option('force'),
            'backfill_contact_facts' => (bool) $this->option('backfill-contact-facts'),
            'total' => 0, 'name_updates' => 0, 'unchanged' => 0, 'contact_facts_backfilled' => 0,
            'lead_contact_facts_backfilled' => 0, 'sources' => ['ai' => 0, 'rule' => 0, 'kept' => 0],
            'ai_cache_hits' => 0,
        ];
        $samples = ['equipment' => [], 'specification' => [], 'consultation' => []];
        $other = [];
        $query = DB::table('erp_crm_opportunities')->select(['id', 'version', 'name', 'customer_id', 'customer_name',
            'contact_name', 'source_lead_id', 'demand_summary', 'business_line', 'trade_type', ...self::FACTS]);
        $expected = $stats['ai'] ? min($limit ?: PHP_INT_MAX, $query->count()) : 0;
        if ($limit) $query->limit($limit);
        $query->chunkById($chunk, function (Collection $rows) use ($naming, $batchSize, $expected, &$stats, &$samples, &$other) {
            // 先预取证据并完成整个分块的推理，写事务只提交本次差异，绝不等待模型。
            $suggestions = $naming->suggestMany($rows, $stats['ai'], $stats['force'], $batchSize);
            $changes = $leadChanges = [];
            $latest = $leads = collect();
            if ($stats['backfill_contact_facts']) {
                $sources = $rows->pluck('source_lead_id', 'id')->all();
                $leads = DB::table('erp_crm_leads')->whereIn('id', array_filter($sources))
                    ->get(['id', 'version', 'customer_id', ...self::FACTS])->keyBy('id');
                $latest = CrmFollowupTimeline::latest([], $sources);
            }
            foreach ($rows as $row) {
                $id = (int) $row->id;
                $suggestion = $suggestions[$id];
                $name = $suggestion['name'];
                $stats['total']++;
                $stats['sources'][$suggestion['source']]++;
                if ($suggestion['cached']) $stats['ai_cache_hits']++;
                if ($name !== $row->name) {
                    $changes[$id]['name'] = $name;
                    $stats['name_updates']++;
                } else {
                    $stats['unchanged']++;
                }
                // 尽可能展示不同场景和规格，避免样本都被同一个通用咨询标题占满。
                $group = match (true) {
                    str_ends_with($name, ' 咨询') || str_ends_with($name, '设备咨询') || str_ends_with($name, ' 定制咨询') => 'consultation',
                    (bool) preg_match('/\d(?:[TL吨升]|m³|立方)/u', $name) => 'specification',
                    default => 'equipment',
                };
                if ($name !== $row->name && count($samples[$group]) < 15 && !isset($samples[$group][$name])) {
                    $samples[$group][$name] = $this->sample($row, $name, $naming);
                } elseif (count($other) < 15) {
                    $other[] = $this->sample($row, $name, $naming);
                }
                $contact = $latest->get('opportunity:'.$id);
                if (!$contact) continue; // 缺少记录时保留导入的历史事实，不能以空值覆盖。
                $facts = CrmFollowupTimeline::facts($contact);
                if ($this->differs($row, $facts)) {
                    $changes[$id] = ($changes[$id] ?? []) + $facts;
                    $stats['contact_facts_backfilled']++;
                }
                if (!$row->source_lead_id) continue;
                $lead = $leads->get($row->source_lead_id);
                if (!$lead || (int) $lead->customer_id !== (int) $row->customer_id) {
                    throw new RuntimeException("商机 #{$id} 与来源线索客户不一致，请先核对关联。");
                }
                if ($this->differs($lead, $facts)) {
                    $leadChanges[$lead->id] = $facts;
                    $stats['lead_contact_facts_backfilled']++;
                }
            }
            if (!$stats['dry_run'] && ($changes || $leadChanges)) {
                // 只更新名称与三项联系事实。保持线索在商机之前的锁序，版本不符就回滚本块，允许安全重跑。
                DB::transaction(function () use ($rows, $leads, $changes, $leadChanges) {
                    $this->updateBatch('erp_crm_leads', $leads, $leadChanges);
                    $this->updateBatch('erp_crm_opportunities', $rows->keyBy('id'), $changes);
                }, 3);
            }
            if ($stats['ai']) {
                // 预演和无变更分块也报告进度，标准输出只保留最终 JSON。
                fprintf(STDERR, "[refresh-names] processed=%d/%d updated=%d ai=%d kept=%d rule=%d cache_hits=%d\n",
                    $stats['total'], $expected, $stats['name_updates'], $stats['sources']['ai'],
                    $stats['sources']['kept'], $stats['sources']['rule'], $stats['ai_cache_hits']);
            }
        });
        $examples = [];
        do {
            $count = count($examples);
            foreach ($samples as &$group) {
                if ($group) $examples[] = array_shift($group);
            }
            unset($group);
        } while (count($examples) > $count && count($examples) < 15);
        $stats['samples'] = array_slice(array_merge($examples, $other), 0, 15);
        $this->line(json_encode($stats, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }

    private function sample(object $row, string $name, CrmOpportunityNamingService $naming): array
    {
        // kept 的 after 也可能来自历史原文，展示前按同一套隐私规则处理。
        $identities = array_filter([$row->customer_name, $row->contact_name]);
        $before = preg_replace('/线索客户#\d+/u', '线索客户#***', (string) $row->name);
        $before = $naming->redact($before, $identities);
        return [
            'id' => $row->id, 'before' => $before === '' ? '[已隐藏]' : mb_strimwidth($before, 0, 80, '…'),
            'after' => $naming->redact($name, $identities),
        ];
    }

    private function differs(object $record, array $facts): bool
    {
        foreach ($facts as $column => $value) {
            if ($record->$column !== $value) return true;
        }
        return false;
    }

    /** 不用 upsert，避免历史目标被删除时意外插入。每批使用绑定参数和原版本条件，固定列白名单。 */
    private function updateBatch(string $table, Collection $originals, array $changes): void
    {
        if (!$changes) return;
        ksort($changes);
        foreach (array_chunk($changes, 200, true) as $batch) {
            $sets = $where = $bindings = [];
            foreach (['name', ...self::FACTS] as $field) {
                $cases = [];
                foreach ($batch as $id => $patch) {
                    if (!array_key_exists($field, $patch)) continue;
                    $cases[] = 'WHEN ? THEN ?';
                    array_push($bindings, $id, $patch[$field]);
                }
                if ($cases) $sets[] = "$field = CASE id ".implode(' ', $cases)." ELSE $field END";
            }
            foreach (array_keys($batch) as $id) {
                $where[] = '(id = ? AND version = ?)';
                array_push($bindings, $id, $originals->get($id)->version);
            }
            // 看板使用 updated_at 判断历史阶段在观察日是否已知。资料整理只推进并发版本，保留原业务时间。
            $updated = DB::update("UPDATE $table SET ".implode(', ', $sets)
                .', version = version + 1 WHERE '.implode(' OR ', $where), $bindings);
            if ($updated !== count($batch)) {
                throw new RuntimeException("{$table} 分块内存在并发变更，本块已中止，请重新预演。");
            }
        }
    }
}
