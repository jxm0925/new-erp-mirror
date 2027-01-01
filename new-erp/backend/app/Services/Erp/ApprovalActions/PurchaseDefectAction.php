<?php

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessAction;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\ApprovalTaskNode;
use App\Services\Erp\Contracts\ApprovalBusinessActionHandler;
use App\Services\Erp\PurchaseDefectApplicationService;
use Illuminate\Validation\ValidationException;

class PurchaseDefectAction implements ApprovalBusinessActionHandler
{
    public function execute(ApprovalBusinessAction $action, ApprovalTask $task, ?ApprovalTaskNode $node, array $config, string $operator, ?string $decision = null, ?string $comment = null): array
    {
        $service = app(PurchaseDefectApplicationService::class);
        return match ($action->action_code) {
            'purchase_defect.approve' => $service->approveFromApproval((int) $task->business_id, $operator, $task, $comment),
            'purchase_defect.reject' => $service->rejectFromApproval((int) $task->business_id, $operator, $task, $comment),
            default => throw ValidationException::withMessages(['completion_action' => '未知的不合格品处置审批动作。']),
        };
    }
}
