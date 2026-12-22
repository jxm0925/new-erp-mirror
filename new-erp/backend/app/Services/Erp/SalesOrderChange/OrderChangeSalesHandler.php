<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Services\Erp\SalesCostVisibilityService;
use App\Services\Erp\SalesOrderChangeApplicationService;
use App\Services\Erp\SalesOrderConfirmedDrawingService;
use App\Services\Erp\SalesOrderFulfillmentPolicy;
use App\Services\Erp\SalesOrderInventoryLockService;
use App\Services\Erp\SalesOrderLineService;

final class OrderChangeSalesHandler
{
    public function __construct(private readonly SalesOrderLineService $lines) {}

    public function updateHeader(SalesOrder $order, OrderChangeExecutionPlan $plan): void
    {
        // Approval can happen after internal costs change. Restore current
        // locked facts instead of replaying cost values from an old candidate.
        $order->update(app(SalesCostVisibilityService::class)->preserveStoredCosts($plan->candidate['header'], $order->attributesToArray()));
    }

    public function syncCarrier(SalesOrder $order, OrderChangeExecutionPlan $plan): void
    {
        if (array_intersect($plan->changedHeaders, ['carrier_id', 'default_carrier_id'])) {
            $order->update(['default_carrier_name_snapshot' => DB::table('erp_sales_order_deliveries')
                ->where('legacy_id', $order->default_carrier_id ?: $order->carrier_id)->value('name')]);
        }
    }

    public function saveLines(SalesOrder $order, OrderChangeExecutionPlan $plan, string $operator, ?object $actor): void
    {
        $drawings = $plan->candidate['confirmed_drawing_selections'] ?? null;
        if ($plan->hasLineOperationalImpact) {
            $this->lines->sync($order, $plan->candidate['lines'], $plan->candidate['deleted_line_ids'], $plan->candidate['draft_token'] ?? null, $operator,
                $order->lines->pluck('id')->map(fn ($id) => (int) $id)->diff($plan->resetLineIds)->values()->all(), $plan->candidate['protected_line_splits'] ?? [],
                $actor, $drawings);
        } else {
            // 商业或资料变更不重建生产行，只有这条路径需要单独保存本次核准的文件选择。
            $this->saveCommercialLinesLocked($order, $plan->candidate['lines']);
            app(SalesOrderConfirmedDrawingService::class)->sync($order, $plan->candidate['lines'], $actor, $drawings);
        }
        $this->saveLineInfoFields($order, $plan->candidate['lines'], (array) ($plan->impact['diffs'] ?? []));
    }

    public function updateExecutionState(SalesOrder $order, OrderChangeExecutionPlan $plan): void
    {
        if ($plan->hasLineOperationalImpact) {
            $order->update(['change_status' => 'applied',
                'production_confirm_status' => $plan->requiresProductionConfirmation ? 'pending' : $order->production_confirm_status,
                'inventory_lock_status' => app(SalesOrderInventoryLockService::class)->lockStatus($order->fresh(['lines', 'fulfillments']))]);
        }
        $order->update(['business_version' => (int) $order->business_version + 1,
            'shipment_status' => SalesOrderFulfillmentPolicy::shipmentStatus($order->fresh('lines')->lines->map(fn ($line) => $line->getAttributes())->all())]);
    }

    private function saveCommercialLinesLocked(SalesOrder $order, array $rows): void
    {
        $existing = $order->lines->keyBy('id');
        $commercial = app(SalesOrderChangeApplicationService::class);
        foreach ($rows as $row) {
            $line = $existing->get((int) ($row['id'] ?? 0));
            if (! $line) throw ValidationException::withMessages(['lines' => '订单行身份已变化，请按实际库存与生产影响重新提交。']);
            if (isset($row['commercial_role']) && $row['commercial_role'] !== $line->commercial_role) {
                throw ValidationException::withMessages(['lines' => '正式订单行的商业角色不能随普通金额编辑变更。']);
            }
            // Only approved commercial facts are written. The original Item, unit,
            // supply strategy and technical snapshots survive later master changes.
            $changes = $commercial->normalizeLine($line, Arr::only($row, ['order_qty', 'unit_price', 'discount_rate', 'tax_rate', 'price_tax_mode']));
            if (array_key_exists('remark', $row)) $changes['remark'] = $row['remark'];
            $line->update($changes);
        }
    }

    private function saveLineInfoFields(SalesOrder $order, array $rows, array $diffs): void
    {
        $changed = collect($diffs)->filter(fn ($diff) => ($diff['scope'] ?? null) === 'line' && !empty($diff['line_id'])
            && in_array($diff['semantic_key'] ?? null, ['valid_days', 'remark'], true))->groupBy('line_id');
        if ($changed->isEmpty()) return;
        $rowsById = collect($rows)->keyBy(fn ($row) => (int) ($row['id'] ?? 0));
        foreach ($changed as $lineId => $lineDiffs) {
            $line = \App\Models\Erp\SalesOrderLine::query()->where('sales_order_id', $order->id)->find((int) $lineId);
            $row = $rowsById->get((int) $lineId);
            if (!$line || !$row) continue;
            $updates = [];
            if ($lineDiffs->contains('semantic_key', 'remark')) $updates['remark'] = $row['remark'] ?? null;
            if ($lineDiffs->contains('semantic_key', 'valid_days')) {
                $config = (array) $line->configuration_snapshot;
                $value = trim((string) data_get($row, 'configuration_snapshot.valid_days', ''));
                $config['valid_days'] = $value === '' ? null : $value;
                $updates['configuration_snapshot'] = $config;
            }
            if ($updates) $line->update($updates);
        }
    }
}
