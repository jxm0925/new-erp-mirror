<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\PurchaseRequest;
use App\Models\Erp\PurchaseRequestItem;
use Illuminate\Support\Facades\DB;

final class PurchaseRequestApplicationService
{
    public function __construct(private readonly PurchaseDocumentApplicationService $documents) {}

    /** 经办人仍在原持锁阶段读取，认证令牌的更新时间不会提前到业务事务外。 */
    public function update(int $id, array $data, \Closure $operatorName, object $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($data, $id, $operatorName, $actor) {
            // 缺口计算的普通读取必须晚于物料锁，避免等待并发转采购后仍沿用旧 RR 快照。
            Item::whereIn('id', collect($data['items'])->pluck('item_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get();
            $lifecycle = app(PurchaseRequestLifecycleApplicationService::class);
            $record = $lifecycle->query()->lockForUpdate()->findOrFail($id);
            abort_if(isset($data['source_type']) && $data['source_type'] !== $record->source_type, 422, '采购需求来源不能变更，请保留原来源。');
            $lifecycle->prepareEdit($record, $operatorName());
            $items = $data['items'];
            $priorItems = $record->items()->lockForUpdate()->get()->keyBy('id');
            $scopes = app(PurchaseManagementScopeService::class);
            $data['management_scope'] = $scopes->resolveDocumentScope($items, $data, $record,
                requiredScope: $scopes->requiredScopeForSource($record->source_type));
            // 工单来源保持原归属；销售订单可在尚无下游的需求编辑中整单重选。
            abort_if(array_key_exists('source_id', $data) && $record->source_type !== 'sales'
                && (string) ($data['source_id'] ?? '') !== (string) ($record->source_id ?? ''), 422, '采购需求来源单据不能变更，请保留原来源。');
            abort_if($record->source_type === 'sales' && $record->source_id && array_key_exists('source_id', $data)
                && !$data['source_id'], 422, '请选择关联销售订单。');
            unset($data['source_type']);
            unset($data['items']);
            $priorSource = $record->only(['source_id', 'source_no']);
            $record->update($data);
            $existingLinks = app(\App\Services\Erp\PurchaseRequestSalesAllocationService::class)->existing($record);
            app(\App\Services\Erp\PurchaseRequestSalesAllocationService::class)->prepareHeader($record, $actor, $existingLinks);
            if ($record->source_type === 'sales' && $priorSource !== $record->only(['source_id', 'source_no'])) {
                $this->documents->log('purchase_request', $id, 'sales_source_change', json_encode([
                    'before' => $priorSource, 'after' => $record->only(['source_id', 'source_no']),
                ], JSON_UNESCAPED_UNICODE));
            }
            $production = app(\App\Services\Erp\PurchaseRequestProductionSourceService::class)->prepare($record, $items, $actor);
            PurchaseRequestItem::where('request_id', $id)->delete();
            app(\App\Services\Erp\PurchaseRequestCreationApplicationService::class)->saveItems($record, $items, $priorItems, $actor, $existingLinks, $production);
            $this->documents->log('purchase_request', $id, 'update', '编辑采购需求');
            return $lifecycle->present($record->fresh(['items.item.unit.standardUnit', 'items.unit.standardUnit', 'items.warehouse']));
        }, 5);
    }
}
