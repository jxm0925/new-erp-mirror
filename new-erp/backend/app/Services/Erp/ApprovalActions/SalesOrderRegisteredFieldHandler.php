<?php

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalTask;
use App\Services\Erp\SalesOrderEditImpactService;
use Illuminate\Support\Facades\DB;

final class SalesOrderRegisteredFieldHandler implements RegisteredFieldUpdateHandler
{
    public function target(ApprovalBusinessObject $object): ?array
    {
        if ($object->object_code !== 'SALES_ORDER_CHANGE' || $object->source_table !== 'erp_sales_order_change_candidates') return null;
        return [
            'value' => 'sales_order', 'label' => '关联销售订单', 'table' => 'erp_sales_orders', 'primary_key' => 'id',
            'fields' => collect(SalesOrderEditImpactService::APPROVAL_WRITABLE_FIELDS)->map(fn ($field, $code) => $field + [
                'value' => $code, 'source_path' => $code, 'options' => [],
            ])->values()->all(),
        ];
    }

    public function businessId(ApprovalBusinessObject $object, ApprovalTask $task): mixed
    {
        return DB::table($object->source_table)->where($object->primary_key, $task->business_id)->value('sales_order_id');
    }

    public function update(mixed $businessId, array $payload, string $operator, ApprovalTask $task): void
    {
        app(SalesOrderEditImpactService::class)->updateApprovalFields((int) $businessId, $payload, $operator, $task->id);
    }
}
