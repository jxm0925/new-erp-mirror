<?php

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalTask;

interface RegisteredFieldUpdateHandler
{
    public function target(ApprovalBusinessObject $object): ?array;

    public function businessId(ApprovalBusinessObject $object, ApprovalTask $task): mixed;

    public function update(mixed $businessId, array $payload, string $operator, ApprovalTask $task): void;
}
