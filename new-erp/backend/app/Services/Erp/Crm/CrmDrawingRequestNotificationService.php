<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\{CrmDrawingRequest, SalesCustomer, TechnicalDrawingRevision};
use App\Services\Erp\Notification\ErpNotificationService;

/** 客户需求与修改意见只发给本单承接技术，随业务事务提交后私发。 */
final class CrmDrawingRequestNotificationService
{
    public function __construct(private readonly ErpNotificationService $notifications) {}

    public function notifySaved(CrmDrawingRequest $request, ?int $oldTechnicianId, string $actorName): void
    {
        $reassigned = $oldTechnicianId && $oldTechnicianId !== (int) $request->technician_legacy_id;
        if ($reassigned) $this->resolve($request);

        $customer = trim((string) SalesCustomer::query()->whereKey($request->customer_id)->value('customer_name'));
        $parts = [];
        if ($customer !== '') $parts[] = '客户：'.$customer;
        $parts[] = '提交人：'.$actorName;
        $parts[] = '具体要求：'.$this->excerpt($request->requirement, 160);
        $this->notify($request, !$oldTechnicianId || $reassigned ? '新图纸需求 · ' : '图纸需求更新 · ',
            implode('｜', $parts), 'warning', '去处理');
    }

    public function notifyReturned(CrmDrawingRequest $request, TechnicalDrawingRevision $revision, string $actorName, string $reason): void
    {
        $content = $revision->drawing->drawing_no.' V'.$revision->version_no.'｜提出人：'.$actorName.'｜修改意见：'.$this->excerpt($reason, 500);
        $this->notify($request, '图纸修改提醒 · ', $content, 'danger', '去修改');
    }

    public function resolve(CrmDrawingRequest $request): void
    {
        $this->notifications->resolveByBusiness('crm_drawing_request', (int) $request->id, ['drawing_request']);
    }

    private function notify(CrmDrawingRequest $request, string $prefix, string $content, string $level, string $actionLabel): void
    {
        $this->notifications->notifyUsers([(int) $request->technician_legacy_id], [
            'business_type' => 'crm_drawing_request',
            'business_id' => (int) $request->id,
            'category' => 'drawing_request',
            'event_group_key' => 'drawing_request:crm_drawing_request:'.$request->id,
            'business_no' => mb_substr((string) $request->request_no, 0, 120),
            'target_route' => '/production/tech?mode=drawings&request_id='.$request->id,
            'title' => mb_substr($prefix.$request->title, 0, 200),
            'content' => $content,
            'level' => $level,
            'action_label' => $actionLabel,
        ]);
    }

    private function excerpt(string $text, int $limit): string
    {
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text;
    }
}
