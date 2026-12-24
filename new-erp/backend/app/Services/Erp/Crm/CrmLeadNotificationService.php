<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmLead;
use App\Services\Erp\Notification\ErpNotificationService;

final class CrmLeadNotificationService
{
    public function __construct(
        private readonly ErpNotificationService $notifications,
        private readonly CrmSalesDelegationService $delegations,
    ) {}

    public function notifyAssigned(CrmLead $lead, string $action, object $actor): void
    {
        // 改派前的销售与代班人可能已不在当前授权范围内，先按业务消警，不能只覆盖新收件人。
        $id = (int) $lead->id;
        $this->resolveLeadAssign($id);
        $ownerId = (int) $lead->pending_user_legacy_id;
        $recipients = [$ownerId, ...$this->delegations->activeDelegateIds($ownerId)];

        $transfer = $action === 'transfer';
        $verb = $transfer ? '转交' : '分配';
        $actorName = $this->preview($lead, ($actor->nickname ?? null) ?: ($actor->username ?? ''));
        $ownerName = $this->preview($lead, $lead->pending_user_name);
        $customer = $this->preview($lead, $lead->customer_name) ?: '未命名客户';
        $channel = $this->preview($lead, $lead->source_channel);
        $reason = $this->preview($lead, $lead->assignment_reason);
        $summary = $this->preview($lead, $lead->demand_summary ?: $lead->content);
        $parts = [$verb.'人：'.$actorName, '承接销售：'.$ownerName];
        if ($channel !== '') $parts[] = '来源渠道：'.$channel;
        if ($reason !== '') $parts[] = $verb.'说明：'.$reason;
        if ($summary !== '') $parts[] = '需求：'.mb_substr($summary, 0, 120);

        $this->notifications->notifyUsers($recipients, [
            'business_type' => 'crm_lead',
            'business_id' => $id,
            'business_no' => mb_substr((string) $lead->lead_no, 0, 120),
            'category' => 'lead_assign',
            'event_group_key' => 'lead_assign:crm_lead:'.$id,
            'level' => 'warning',
            'title' => mb_substr(($transfer ? '线索转交待接收 · ' : '新线索分配 · ').$customer, 0, 200),
            'content' => implode('｜', $parts),
            'target_route' => '/sales/leads?tab=pending_acceptance&lead_id='.$id,
            'action_label' => '去接收',
            'extra_payload' => [
                'action' => $action,
                'pending_user_legacy_id' => $ownerId,
                'pending_user_name' => $lead->pending_user_name,
            ],
        ]);
    }

    public function resolveLeadAssign(int $leadId): void
    {
        $this->notifications->resolveByBusiness('crm_lead', $leadId, ['lead_assign']);
    }

    private function preview(CrmLead $lead, ?string $value): string
    {
        // 说明和需求中也可能粘贴联系方式。先过滤整段再截取，避免截断的号码绕过匹配。
        $phones = [$lead->mobile, $lead->contact_value2];
        $contacts = array_filter(
            [...$phones, $lead->wechat, $lead->email],
            static fn ($contact) => is_string($contact) && trim($contact) !== '',
        );
        $text = preg_replace('/\p{Cf}/u', '', (string) $value) ?? '';
        $text = str_ireplace($contacts, '***', $text);
        // 只按明确的联系方式格式匹配，保留需求中的日期、尺寸和单号。
        $patterns = [
            '/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/iu',
            '/(?<!\d)(?:\+?86[\s-]*)?1[3-9]\d(?:[\s-]*\d){8}(?!\d)/u',
            '/(?<!\d)0\d{2,3}[\s-]\d{7,8}(?!\d)/u',
            '/(?:微\s*信|wechat|weixin|wx|vx|v信|qq|手机|电话|tel)\s*(?:号|账号|ID)?[\s:：=为是（(【\[]*[a-z0-9_+.-]{4,}/iu',
        ];
        foreach ($phones as $phone) {
            $digits = preg_replace('/[\s+-]+/u', '', (string) $phone);
            if ($digits !== $phone && preg_match('/^\d{7,}$/D', $digits ?? '')) {
                $patterns[] = '/(?<!\d)'.$digits.'(?!\d)/u';
            }
        }
        $text = preg_replace($patterns, '***', $text);
        return trim(preg_replace('/\s+/u', ' ', $text ?? '') ?? '');
    }
}
