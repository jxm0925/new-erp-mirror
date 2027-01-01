<?php

declare(strict_types=1);

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessAction;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\ApprovalTaskNode;
use App\Services\Erp\Contracts\ApprovalBusinessActionHandler;
use App\Services\Erp\PaymentRequestApplicationService;
use Illuminate\Validation\ValidationException;

final class PaymentRequestAction implements ApprovalBusinessActionHandler
{
    public function __construct(private readonly PaymentRequestApplicationService $payments) {}

    public function execute(ApprovalBusinessAction $action, ApprovalTask $task, ?ApprovalTaskNode $node, array $config, string $operator, ?string $decision = null, ?string $comment = null): array
    {
        return match ($action->action_code) {
            'payment_request.approve' => $this->payments->approveFromApproval((int) $task->business_id, $operator, $task, $comment),
            'payment_request.reject' => $this->payments->rejectFromApproval((int) $task->business_id, $operator, $task, $comment),
            default => throw ValidationException::withMessages(['completion_action' => '不支持的付款申请审批动作。']),
        };
    }
}
