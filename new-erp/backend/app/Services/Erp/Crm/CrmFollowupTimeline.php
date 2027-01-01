<?php

declare(strict_types=1);

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmFollowup;
use Illuminate\Support\Collection;

/** 按原始主体批量取首末联系。调用方只能传入已获准展示的商机与来源线索配对。 */
final class CrmFollowupTimeline
{
    /** @param array<int, int|null> $sources 商机 ID => 来源线索 ID */
    public static function latest(array $subjects, array $sources = []): Collection
    {
        $subjects['opportunity'] = array_merge($subjects['opportunity'] ?? [], array_keys($sources));
        $subjects['lead'] = array_merge($subjects['lead'] ?? [], array_values(array_filter($sources)));
        if (!array_filter($subjects)) return collect();

        // 窗口只处理本页 ID 和时间，先选出每个主体唯一的末条，再读取大文本。两种主体的数字 ID 可相同。
        $ranked = CrmFollowup::query()->where(function ($query) use ($subjects) {
            foreach ($subjects as $type => $ids) {
                if ($ids) $query->orWhere(fn ($q) => $q->where('subject_type', $type)->whereIn('subject_id', array_unique($ids)));
            }
        })->select('id')
            ->selectRaw('MIN(contacted_at) OVER (PARTITION BY subject_type, subject_id) AS first_at')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY subject_type, subject_id ORDER BY contacted_at DESC, id DESC) AS row_no');
        $latest = CrmFollowup::query()->joinSub($ranked, 'ranked', 'ranked.id', '=', 'erp_crm_followups.id')
            ->where('ranked.row_no', 1)->get(['erp_crm_followups.id', 'subject_type', 'subject_id', 'contacted_at',
                'contact_name', 'content', 'method', 'next_contact_at', 'next_plan', 'followup_schedule_mode', 'ranked.first_at'])
            ->keyBy(fn ($row) => $row->subject_type.':'.$row->subject_id);

        // source_lead_id 唯一。两段各自的末条中较新者就是合并末条，保留原记录 ID 与主体供追溯。
        foreach ($sources as $opportunityId => $leadId) {
            if (!$leadId) continue;
            $lead = $latest->get('lead:'.$leadId);
            $opportunity = $latest->get('opportunity:'.$opportunityId);
            $last = $opportunity ?? $lead;
            if (!$last) continue;
            if ($lead && $opportunity) {
                if ([$lead->getRawOriginal('contacted_at'), $lead->id] > [$opportunity->getRawOriginal('contacted_at'), $opportunity->id]) {
                    $last = $lead;
                }
                $last->first_at = min($lead->first_at, $opportunity->first_at);
            }
            $latest->put('lead:'.$leadId, $last);
            $latest->put('opportunity:'.$opportunityId, $last);
        }
        return $latest;
    }

    public static function facts(CrmFollowup $latest): array
    {
        return [
            'first_contact_at' => $latest->first_at,
            'last_contact_at' => $latest->getRawOriginal('contacted_at'),
            'latest_followup_summary' => mb_substr((string) $latest->content, 0, 2000),
        ];
    }
}
