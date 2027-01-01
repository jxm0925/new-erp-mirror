<?php

namespace App\Services\Erp;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\OperationNote;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentPickTask;
use App\Services\Erp\Manufacturing\OrderBrief;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 全工序备注权威服务（2026-12-02 最终版 N1/N2 + 全工序扩展）：
 * - 覆盖制造工序、仓库拣配和实际发货路线上的作业；
 * - 销售备注（note_source = sales）：绑定（订单行 × 工序），生产确认时选填，订单详情可修改未完工工序（必填原因，留存原内容供车间删除线对比）；
 * - 主管备注（note_source = supervisor）：生产工序挂工单工序、拣配/发货挂发货单工序（含建包前按工序阶段预填），同样已完工锁定不可改；
 * - 批量预加载，供小程序 F1/F2/F4/F5/F6 与电脑端零 N+1 读取。
 */
final class OperationNoteService
{
    private array $orderContexts = [];
    private array $routingMatches = [];
    private array $shipmentNotes = [];
    private array $shipmentLines = [];
    private array $shipmentOperationStages = [];

    public const SOURCE_SALES = 'sales';
    public const SOURCE_SUPERVISOR = 'supervisor';

    public const SCOPE_ORDER_LINE_OP = 'order_line_op';
    public const SCOPE_MFG_OP = 'mfg_operation';
    public const SCOPE_PACKING_OP = 'packing_operation';
    public const SCOPE_PICK_TASK = 'pick_task';
    public const SCOPE_SHIPMENT_STAGE = 'shipment_stage';

    private const PICK_LABEL = '拣配';

    /** 阶段 ID 是新备注的身份。兼容键来自能力模型，只用于读取或维护旧入口。 */
    private static function stageKeys(array|ShipmentPackingOperation $node): array
    {
        $stage = (int) data_get($node, 'production_stage_id');
        $operation = (int) data_get($node, 'operation_id');
        $keys = ShipmentOperationCapabilities::legacyStageKeys($node);
        if ($stage) array_unshift($keys, 'stage_'.$stage);
        elseif ($operation && ! $keys) $keys[] = 'op_'.$operation;
        return $keys;
    }

    private function stageLabels(SalesShipment $shipment): array
    {
        $this->preloadShipments(collect([$shipment]));
        $id = (int) $shipment->id;
        $labels = [];
        foreach ($this->shipmentOperationStages[$id] as $op) {
            foreach (self::stageKeys($op) as $key) {
                $labels[$key] ??= str_starts_with($key, 'stage_') && $op->stage_name_snapshot
                    ? $op->stage_name_snapshot : ($op->operation_name_snapshot ?: $op->stage_name_snapshot);
            }
        }
        foreach ($this->shipmentLines[$id] as $line) {
            foreach (app(ShipmentPackingPolicy::class)->shipmentNodes($line->packing_routing_snapshot) as $node) {
                foreach (self::stageKeys($node) as $key) {
                    $labels[$key] ??= str_starts_with($key, 'stage_') && ! empty($node['stage_name'])
                        ? $node['stage_name'] : ($node['operation_name'] ?? $node['stage_name'] ?? '发货作业');
                }
            }
        }
        return ['pick' => self::PICK_LABEL] + array_replace(ShipmentOperationCapabilities::legacyStageLabels(), array_filter($labels));
    }

    public static function keyForOperation(?int $operationId, string $operationName): string
    {
        return $operationId && $operationId > 0 ? 'op:'.$operationId : 'name:'.trim($operationName);
    }

    /** 列出订单某个实物商品行可维护备注的全部工序（拣配 + 路线制造工序 + 路线发货工序）及当前车间进度。 */
    public function lineOperations(SalesOrder $order, SalesOrderLine $line): array
    {
        if (! SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type) || in_array($line->line_status, ['removed', 'cancelled'], true)) {
            return [];
        }

        $context = $this->orderContext($order);
        $routingKey = implode(':', [$line->item_id, $line->product_id, $line->sku_id]);
        if (! array_key_exists($routingKey, $this->routingMatches)) $this->routingMatches[$routingKey] = $line->item_id ? app(ProductionMasterDataService::class)->defaultRoutingMatches(
            (int) $line->item_id,
            $line->product_id ? (int) $line->product_id : null,
            $line->sku_id ? (int) $line->sku_id : null,
            false
        )->first() : null;
        $routing = $this->routingMatches[$routingKey];
        if ($routing) {
            $routing->loadMissing(['operations.operation']);
        }

        $items = [[
            'operation_key' => 'pick',
            'operation_id' => null,
            'operation_name' => self::PICK_LABEL,
            'execution_context' => 'pick',
            'shipment_operation_type' => 'pick',
        ]];

        $seenKeys = ['pick' => true];
        if ($routing) {
            foreach ($routing->operations->sortBy('sequence') as $node) {
                $opId = $node->operation_id ? (int) $node->operation_id : null;
                $opName = $node->operation?->operation_name ?: '工序';
                $key = self::keyForOperation($opId, $opName);
                if (isset($seenKeys[$key])) continue;
                $seenKeys[$key] = true;
                $items[] = [
                    'operation_key' => $key,
                    'operation_id' => $opId,
                    'operation_name' => $opName,
                    'execution_context' => $node->execution_context ?: 'production',
                    'shipment_operation_type' => $node->execution_context === 'shipment' ? $node->shipment_operation_type : null,
                    'capabilities' => $node->execution_context === 'shipment' ? ShipmentOperationCapabilities::fromRoutingNode($node) : null,
                ];
            }
        }

        // 已下达的工序按冻结事实保留，默认路线后续改名或停用不能抹掉历史备注入口。
        $frozenNodes = collect($line->routing_snapshot['operations'] ?? []);
        foreach ($context['ship_lines']->get($line->id, collect()) as $shipLine) {
            $frozenNodes = $frozenNodes->concat($shipLine->packing_routing_snapshot['operations'] ?? []);
        }
        foreach ($context['wos']->get($line->id, collect()) as $wo) {
            $frozenNodes = $frozenNodes->concat($wo->routing_snapshot['operations'] ?? []);
            foreach ($context['wo_ops']->get($wo->id, collect()) as $op) {
                $frozenNodes->push(['operation_id' => $op->operation_id, 'operation_name' => $op->operation_name,
                    'execution_context' => $op->execution_context ?: 'production', 'shipment_operation_type' => null]);
            }
        }
        // 发货现场可能已换用另一条路线，实际作业及其快照比当前主档优先。
        $actual = $context['pack_ops']->get($line->id, collect())->map(fn ($op) => [
            'operation_id' => $op->operation_id, 'operation_name' => $op->operation_name_snapshot ?: $op->stage_name_snapshot,
            'execution_context' => 'shipment', 'shipment_operation_type' => $op->shipment_operation_type_snapshot,
            'parameters' => ['capabilities' => ShipmentOperationCapabilities::fromPackingOperation($op)],
        ]);
        $byKey = array_column($items, null, 'operation_key');
        foreach ($frozenNodes->concat($actual) as $node) {
            $opId = ! empty($node['operation_id']) ? (int) $node['operation_id'] : null;
            $name = (string) ($node['operation_name'] ?? '工序');
            $key = self::keyForOperation($opId, $name);
            $shipping = ($node['execution_context'] ?? 'production') === 'shipment';
            if (isset($byKey[$key]) && ! $shipping) continue;
            $byKey[$key] = ['operation_key' => $key, 'operation_id' => $opId, 'operation_name' => $name,
                'execution_context' => $node['execution_context'] ?? 'production', 'shipment_operation_type' => $node['shipment_operation_type'] ?? null,
                'capabilities' => $shipping ? ShipmentOperationCapabilities::snapshotAttributes($node)['capabilities_snapshot'] : null];
        }
        // 未配置路线的现货保留原阶段备注位，建包后也可读回此前录入的备注。
        $dispatch = ShipmentOperationCapabilities::legacyStageKey('dispatch');
        $dispatchKey = 'stage:'.$dispatch;
        if ((! $routing && ! collect($byKey)->contains('execution_context', 'shipment'))
            || $context['notes']->get($line->id, collect())->contains('operation_key', $dispatchKey)) {
            $byKey[$dispatchKey] = ['operation_key' => $dispatchKey, 'operation_id' => null,
                'operation_name' => ShipmentOperationCapabilities::legacyStageLabels()[$dispatch],
                'execution_context' => 'shipment', 'shipment_operation_type' => $dispatch,
                'capabilities' => ShipmentOperationCapabilities::normalize(null, $dispatch)];
        }
        $items = array_values($byKey);
        $progressMap = $this->lineOperationProgress($order, $line, $items);
        $notes = $context['notes']->get($line->id, collect())->keyBy('operation_key');

        return array_map(function (array $item) use ($progressMap, $notes): array {
            $prog = $progressMap[$item['operation_key']] ?? ['status' => 'pending', 'progress_text' => '未开始'];
            $note = $notes->get($item['operation_key']);
            return $item + [
                'status' => $prog['status'],
                'progress_text' => $prog['progress_text'],
                'editable' => $prog['status'] !== 'completed',
                'note' => $note ? $this->presentNote($note) : null,
            ];
        }, $items);
    }

    /** 整张订单各实物行的工序备注总览（供 PC 订单生产确认与订单详情弹窗使用）。 */
    public function orderOperationNotes(SalesOrder $order): array
    {
        $order->loadMissing('lines');
        $out = [];
        foreach ($order->lines->sortBy('line_no') as $line) {
            $ops = $this->lineOperations($order, $line);
            if ($ops === []) continue;
            $out[] = [
                'sales_order_line_id' => (int) $line->id,
                'line_no' => (int) $line->line_no,
                'product_name' => $line->product_name ?: $line->item_name,
                'sku_name' => $line->sku_name,
                'order_qty' => (float) $line->order_qty,
                'unit_name' => $line->unit_name_snapshot,
                'operations' => $ops,
            ];
        }
        return $out;
    }

    /** 生产确认提交时保存初始销售工序备注（选填，空白不写库）。 */
    public function saveFromProductionConfirm(SalesOrder $order, array $decisions, ?object $actor, string $operatorName): void
    {
        $this->forgetOrder((int) $order->id);
        $order->loadMissing('lines');
        $linesById = $order->lines->keyBy('id');
        $actorId = $actor && isset($actor->legacy_id) ? (int) $actor->legacy_id : null;
        $hasReleasedDownstream = MfgWorkOrder::query()->where('sales_order_id', $order->id)->where('status', '!=', 'cancelled')->exists()
            || SalesShipment::query()->where('sales_order_id', $order->id)->whereNotIn('shipment_status', ['draft', 'cancelled'])->exists();

        foreach ($decisions as $decision) {
            $lineId = (int) ($decision['sales_order_line_id'] ?? 0);
            $rawNotes = $decision['operation_notes'] ?? null;
            if ($lineId <= 0 || ! is_array($rawNotes) || $rawNotes === []) continue;
            $line = $linesById->get($lineId);
            if (! $line) continue;

            $allowed = collect($this->lineOperations($order, $line))->keyBy('operation_key');
            $keys = array_map(fn ($entry) => trim((string) ($entry['operation_key'] ?? '')), $rawNotes);
            if (count($keys) !== count(array_unique($keys))) throw ValidationException::withMessages(['operation_notes' => '同一商品行的工序备注不能重复提交。']);
            foreach ($rawNotes as $entry) {
                $key = trim((string) ($entry['operation_key'] ?? ''));
                $text = trim((string) ($entry['content'] ?? ''));
                if ($key === '' || ! $allowed->has($key)) throw ValidationException::withMessages(['operation_notes' => '所选工序不属于本订单行，请刷新后重试。']);
                $meta = $allowed->get($key);
                $existing = OperationNote::query()->where('note_source', self::SOURCE_SALES)
                    ->where('scope_type', self::SCOPE_ORDER_LINE_OP)->where('scope_id', $line->id)
                    ->where('operation_key', $key)->lockForUpdate()->first();
                if (! $existing && $text === '') continue;
                if ($existing && trim((string) $existing->content) === $text) continue;
                if ($meta['status'] === 'completed') {
                    throw ValidationException::withMessages(['operation_notes' => "工序「{$meta['operation_name']}」已完工，不能再修改备注。"]);
                }
                $reason = trim((string) ($decision['operation_note_reason'] ?? ''));
                // 首次生产确认录入仍为选填；仅已有下游事实的既存备注变更要求原因。
                if ($hasReleasedDownstream && $existing && $reason === '') throw ValidationException::withMessages(['operation_note_reason' => '已下达订单修改工序备注必须填写修改原因。']);
                $this->upsertNote(
                    $existing,
                    self::SOURCE_SALES,
                    self::SCOPE_ORDER_LINE_OP,
                    (int) $line->id,
                    $key,
                    $meta['operation_id'],
                    $meta['operation_name'],
                    $text,
                    $hasReleasedDownstream && $existing !== null,
                    $reason ?: '订单生产确认录入',
                    $actorId,
                    $operatorName,
                    ['sales_order_id' => (int) $order->id, 'sales_order_line_id' => (int) $line->id]
                );
            }
        }
        $this->forgetOrder((int) $order->id);
    }

    /** 销售在订单详情修改某商品行的工序备注（已完工工序锁死，变更必填原因）。 */
    public function updateOrderLineSalesNotes(SalesOrder $order, int $lineId, array $entries, string $reason, object $actor): array
    {
        $reason = trim($reason);
        return DB::transaction(function () use ($order, $lineId, $entries, $reason, $actor): array {
            $lockedOrder = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $lockedOrder->assertCurrentBusiness();
            $this->forgetOrder((int) $lockedOrder->id);
            $line = SalesOrderLine::query()->where('sales_order_id', $lockedOrder->id)->whereKey($lineId)->lockForUpdate()->firstOrFail();
            $allowed = collect($this->lineOperations($lockedOrder, $line))->keyBy('operation_key');
            $actorId = (int) $actor->legacy_id;
            $actorName = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '销售'));
            $downstreamStarted = $lockedOrder->production_confirm_status !== 'not_required'
                && (MfgWorkOrder::query()->where('sales_order_id', $lockedOrder->id)->where('status', '!=', 'cancelled')->exists()
                    || SalesShipment::query()->where('sales_order_id', $lockedOrder->id)->where('shipment_status', '!=', 'cancelled')->exists());

            foreach ($entries as $entry) {
                $key = trim((string) ($entry['operation_key'] ?? ''));
                if ($key === '' || ! $allowed->has($key)) throw ValidationException::withMessages(['notes' => '所选工序不属于本订单行，请刷新后重试。']);
                $meta = $allowed->get($key);
                $text = trim((string) ($entry['content'] ?? ''));
                $existing = OperationNote::query()->where('note_source', self::SOURCE_SALES)
                    ->where('scope_type', self::SCOPE_ORDER_LINE_OP)->where('scope_id', $line->id)
                    ->where('operation_key', $key)->lockForUpdate()->first();
                $before = $existing ? trim((string) $existing->content) : '';
                if ($before === $text) continue;

                if ($meta['status'] === 'completed') {
                    throw ValidationException::withMessages(['operation_notes' => "工序「{$meta['operation_name']}」已完工，不能再修改备注。"]);
                }
                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => '修改工序备注必须填写修改原因。']);
                }
                $this->upsertNote(
                    $existing,
                    self::SOURCE_SALES,
                    self::SCOPE_ORDER_LINE_OP,
                    (int) $line->id,
                    $key,
                    $meta['operation_id'],
                    $meta['operation_name'],
                    $text,
                    $downstreamStarted,
                    $reason,
                    $actorId,
                    $actorName,
                    ['sales_order_id' => (int) $lockedOrder->id, 'sales_order_line_id' => (int) $line->id]
                );
            }
            $this->forgetOrder((int) $lockedOrder->id);
            return $this->lineOperations($lockedOrder, $line);
        }, 5);
    }

    /** 主管在工单详情补充/修改某道生产工序的主管备注。 */
    public function saveWorkOrderSupervisorNote(int $workOrderId, int $woOperationId, string $content, object $actor): array
    {
        return DB::transaction(function () use ($workOrderId, $woOperationId, $content, $actor): array {
            $wo = MfgWorkOrder::query()->whereKey($workOrderId)->lockForUpdate()->firstOrFail();
            $op = MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->whereKey($woOperationId)->lockForUpdate()->firstOrFail();
            if (in_array($wo->status, ['completed', 'closed', 'cancelled'], true) || $op->status === 'done' || $op->work_status === 'done') {
                throw ValidationException::withMessages(['content' => "工序「{$op->operation_name}」已完工，不能修改主管备注。"]);
            }
            [$orderId, $lineId] = app(OrderBrief::class)->resolve($wo);
            $key = self::keyForOperation($op->operation_id ? (int) $op->operation_id : null, $op->operation_name);
            $existing = OperationNote::query()->where('note_source', self::SOURCE_SUPERVISOR)
                ->where('scope_type', self::SCOPE_MFG_OP)->where('scope_id', $op->id)
                ->where('operation_key', $key)->lockForUpdate()->first();
            $text = trim($content);
            if ($existing && trim((string) $existing->content) === $text) {
                return $this->presentNote($existing);
            }
            $markModified = in_array($wo->status, ['released', 'in_progress', 'paused'], true) && $existing !== null;
            $actorId = (int) $actor->legacy_id;
            $actorName = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '主管'));
            $saved = $this->upsertNote(
                $existing,
                self::SOURCE_SUPERVISOR,
                self::SCOPE_MFG_OP,
                (int) $op->id,
                $key,
                $op->operation_id ? (int) $op->operation_id : null,
                $op->operation_name,
                $text,
                $markModified,
                '工单主管备注维护',
                $actorId,
                $actorName,
                ['sales_order_id' => $orderId, 'sales_order_line_id' => $lineId, 'work_order_id' => (int) $wo->id]
            );
            return $this->presentNote($saved);
        }, 5);
    }

    /** 主管可指定任务或按发货单的实际阶段预填备注。 */
    public function saveShipmentSupervisorNote(SalesShipment $shipment, array $payload, object $actor): array
    {
        return DB::transaction(function () use ($shipment, $payload, $actor): array {
            $locked = SalesShipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->shipment_status, ['shipped', 'completed', 'cancelled'], true)) {
                throw ValidationException::withMessages(['content' => '该发货单已完结或已取消，不能修改主管备注。']);
            }
            $packingOpId = (int) ($payload['packing_operation_id'] ?? 0);
            $pickTaskId = (int) ($payload['pick_task_id'] ?? 0);
            $stageKey = trim((string) ($payload['stage_key'] ?? ''));
            $text = trim((string) ($payload['content'] ?? ''));

            if ($packingOpId > 0) {
                $op = ShipmentPackingOperation::query()->where('shipment_id', $locked->id)->whereKey($packingOpId)->lockForUpdate()->firstOrFail();
                if (in_array($op->status, ['COMPLETED', 'CANCELLED'], true)) {
                    throw ValidationException::withMessages(['content' => "工序「{$op->operation_name_snapshot}」已完工，不能修改主管备注。"]);
                }
                $scopeType = self::SCOPE_PACKING_OP;
                $scopeId = (int) $op->id;
                $opName = $op->operation_name_snapshot ?: $op->stage_name_snapshot ?: '发货作业';
                $opId = $op->operation_id ? (int) $op->operation_id : null;
                $opKey = self::keyForOperation($opId, $opName);
                $markModified = $op->started_at !== null;
            } elseif ($pickTaskId > 0) {
                $task = ShipmentPickTask::query()->where('shipment_id', $locked->id)->whereKey($pickTaskId)->lockForUpdate()->firstOrFail();
                if (in_array($task->status, ['COMPLETED', 'CANCELLED'], true)) {
                    throw ValidationException::withMessages(['content' => '该拣配任务已完成，不能修改主管备注。']);
                }
                $scopeType = self::SCOPE_PICK_TASK;
                $scopeId = (int) $task->id;
                $opKey = 'pick';
                $opId = null;
                $opName = self::PICK_LABEL;
                $markModified = $task->started_at !== null;
            } else {
                // 锁内重读完成状态，不能用本次请求较早读取的工位列表判断是否可写。
                unset($this->shipmentNotes[(int) $locked->id]);
                $labels = $this->stageLabels($locked);
                if (! isset($labels[$stageKey])) {
                    throw ValidationException::withMessages(['stage_key' => '请指定要维护备注的发货工序或阶段。']);
                }
                if (! $this->shipmentStageEditable($locked, $stageKey)) throw ValidationException::withMessages(['content' => '该阶段已有完工任务，不能改动其主管备注；请选尚未完成的具体任务维护。']);
                $scopeType = self::SCOPE_SHIPMENT_STAGE;
                $scopeId = (int) $locked->id;
                $opKey = 'stage:'.$stageKey;
                $opId = null;
                $opName = $labels[$stageKey];
                $markModified = $locked->staged_at !== null;
            }

            $existing = OperationNote::query()->where('note_source', self::SOURCE_SUPERVISOR)
                ->where('scope_type', $scopeType)->where('scope_id', $scopeId)
                ->where('operation_key', $opKey)->lockForUpdate()->first();
            $actorId = (int) $actor->legacy_id;
            $actorName = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '主管'));
            $saved = $this->upsertNote(
                $existing,
                self::SOURCE_SUPERVISOR,
                $scopeType,
                $scopeId,
                $opKey,
                $opId,
                $opName,
                $text,
                $markModified && $existing !== null,
                '发货主管备注维护',
                $actorId,
                $actorName,
                ['sales_order_id' => (int) $locked->sales_order_id, 'shipment_id' => (int) $locked->id]
            );
            unset($this->shipmentNotes[(int) $locked->id], $this->shipmentLines[(int) $locked->id], $this->shipmentOperationStages[(int) $locked->id]);
            return $this->presentNote($saved);
        }, 5);
    }

    /** 发货单的阶段备注与具体任务备注。 */
    public function shipmentStageNotes(SalesShipment $shipment): array
    {
        $this->preloadShipments(collect([$shipment]));
        $rows = $this->shipmentNotes[(int) $shipment->id];
        $salesRows = $rows->where('note_source', self::SOURCE_SALES)->filter(fn ($n) => $n->content !== '' || $n->is_modified);
        $supStageRows = $rows->where('note_source', self::SOURCE_SUPERVISOR)->where('scope_type', self::SCOPE_SHIPMENT_STAGE)->keyBy('operation_key');
        $supOpRows = $rows->where('note_source', self::SOURCE_SUPERVISOR)->whereIn('scope_type', [self::SCOPE_PACKING_OP, self::SCOPE_PICK_TASK]);

        $stages = [];
        foreach ($this->stageLabels($shipment) as $stage => $label) {
            $salesMatched = $salesRows->filter(fn ($n) => $this->matchesShipmentStage($n, $stage, $shipment))->values();
            $stageSup = $supStageRows->get('stage:'.$stage);
            $stages[$stage] = [
                'stage_key' => $stage,
                'label' => $label,
                'editable' => $this->shipmentStageEditable($shipment, $stage),
                'sales_notes' => $salesMatched->map(fn ($n) => $this->presentNote($n))->all(),
                'supervisor_note' => $stageSup && ($stageSup->content !== '' || $stageSup->is_modified) ? $this->presentNote($stageSup) : null,
            ];
        }
        return [
            'stages' => $stages,
            'operation_supervisor_notes' => $supOpRows->filter(fn ($n) => $n->content !== '' || $n->is_modified)
                ->mapWithKeys(fn ($n) => [$n->scope_type.':'.$n->scope_id => $this->presentNote($n)])->all(),
        ];
    }

    /** 批量加载一组工单的销售工序备注与主管工序备注（供 TaskQueryService / WorkOrderQueryService 零 N+1 调用）。 */
    public function batchForWorkOrders(Collection $wos): array
    {
        if ($wos->isEmpty()) return ['sales_by_line' => [], 'supervisor_by_op' => [], 'line_of_wo' => []];
        $brief = app(OrderBrief::class);
        $brief->preloadWorkOrders($wos);
        $lineOfWo = [];
        $lineIds = [];
        foreach ($wos as $wo) {
            [, $lineId] = $brief->resolve($wo);
            if ($lineId) {
                $lineOfWo[(int) $wo->id] = $lineId;
                $lineIds[] = $lineId;
            }
        }
        $salesByLine = $lineIds === [] ? [] : OperationNote::query()
            ->where('note_source', self::SOURCE_SALES)->where('scope_type', self::SCOPE_ORDER_LINE_OP)
            ->whereIn('scope_id', array_values(array_unique($lineIds)))
            ->where(fn ($q) => $q->where('content', '!=', '')->orWhere('is_modified', true))->orderBy('id')->get()
            ->groupBy('scope_id')->map(fn ($rows) => $rows->keyBy('operation_key'))->all();

        $supByOp = OperationNote::query()
            ->where('note_source', self::SOURCE_SUPERVISOR)->where('scope_type', self::SCOPE_MFG_OP)
            ->whereIn('work_order_id', $wos->pluck('id')->map('intval')->all())
            ->where(fn ($q) => $q->where('content', '!=', '')->orWhere('is_modified', true))->get()->keyBy('scope_id');

        return [
            'sales_by_line' => $salesByLine,
            'supervisor_by_op' => $supByOp,
            'line_of_wo' => $lineOfWo,
        ];
    }

    public function matchSalesNoteForMfgOp(array $batch, int $woId, MfgWorkOrderOperation $op): ?array
    {
        $lineId = $batch['line_of_wo'][$woId] ?? null;
        if (! $lineId || empty($batch['sales_by_line'][$lineId])) return null;
        /** @var Collection $byKey */
        $byKey = $batch['sales_by_line'][$lineId];
        $primaryKey = self::keyForOperation($op->operation_id ? (int) $op->operation_id : null, $op->operation_name);
        $hit = $byKey->get($primaryKey)
            ?: $byKey->first(fn ($n) => $n->operation_name_snapshot === $op->operation_name);
        return $hit ? $this->presentNote($hit) : null;
    }

    public function matchSupervisorNoteForMfgOp(array $batch, int $woOpId): ?array
    {
        /** @var Collection|array $map */
        $map = $batch['supervisor_by_op'] ?? [];
        $hit = $map instanceof Collection ? $map->get($woOpId) : ($map[$woOpId] ?? null);
        return $hit ? $this->presentNote($hit) : null;
    }

    public function allSalesNotesForWorkOrder(array $batch, int $woId): array
    {
        $lineId = $batch['line_of_wo'][$woId] ?? null;
        if (! $lineId || empty($batch['sales_by_line'][$lineId])) return [];
        return $batch['sales_by_line'][$lineId]->values()->map(fn ($n) => $this->presentNote($n))->all();
    }

    /** 具体任务优先取自己的备注，未填写时再查所属阶段及历史能力键。 */
    public function forShipmentStation(SalesShipment $shipment, string $station, array $orderLineIds = [], ?ShipmentPackingOperation $op = null,
        ?ShipmentPickTask $pickTask = null, ?array $visibleOperationIds = null): array
    {
        $normStage = ShipmentOperationCapabilities::legacyStageKey($station);
        $keys = $op ? self::stageKeys($op) : [$normStage];
        $this->preloadShipments(collect([$shipment]));
        $rows = $this->shipmentNotes[(int) $shipment->id];
        if ($orderLineIds === []) $orderLineIds = $this->shipmentLines[(int) $shipment->id]->pluck('sales_order_line_id')->unique()->all();
        $operations = $this->shipmentOperationStages[(int) $shipment->id];
        if ($visibleOperationIds !== null) $operations = $operations->only($visibleOperationIds);
        if (! $op && $normStage !== 'pick') {
            // 工位汇总只合并本次可见作业及可见销售行的阶段，避免把其他仓库的阶段带到当前卡片。
            $collectStage = function ($node) use (&$keys, $normStage) {
                $stages = self::stageKeys($node);
                if (in_array($normStage, $stages, true) && str_starts_with($stages[0], 'stage_')) $keys[] = $stages[0];
            };
            foreach ($operations as $operation) $collectStage($operation);
            foreach ($this->shipmentLines[(int) $shipment->id]->whereIn('sales_order_line_id', $orderLineIds) as $line) {
                foreach (app(ShipmentPackingPolicy::class)->shipmentNodes($line->packing_routing_snapshot) as $node) $collectStage($node);
            }
            $keys = array_unique($keys);
        }
        $salesNotes = $rows->where('note_source', self::SOURCE_SALES)->whereIn('scope_id', $orderLineIds)
            ->filter(fn ($n) => ($n->content !== '' || $n->is_modified) && $this->matchesShipmentStage($n, $normStage, $shipment, $op))->values();
        $supervisor = $rows->where('note_source', self::SOURCE_SUPERVISOR);
        $supHit = $op ? $supervisor->where('scope_type', self::SCOPE_PACKING_OP)->firstWhere('scope_id', $op->id)
            : ($pickTask ? $supervisor->where('scope_type', self::SCOPE_PICK_TASK)->firstWhere('scope_id', $pickTask->id) : null);
        // 具体任务显式清空的备注仍覆盖阶段备注，不能又显示之前的阶段内容。
        if ($supHit) {
            $supervisorNotes = collect([$supHit]);
        } else {
            $byKey = $supervisor->where('scope_type', self::SCOPE_SHIPMENT_STAGE)->keyBy('operation_key');
            if ($op?->production_stage_id && $byKey->has('stage:stage_'.$op->production_stage_id)) {
                $keys = ['stage_'.$op->production_stage_id];
            }
            $supervisorNotes = collect($keys)->map(fn ($key) => $byKey->get('stage:'.$key))->filter()->values();
        }
        if (! $op && ! $pickTask) {
            $supervisorNotes = $supervisorNotes->concat($supervisor->filter(fn ($n) =>
                ($n->scope_type === self::SCOPE_PACKING_OP && isset($operations[(int) $n->scope_id])
                    && in_array($normStage, self::stageKeys($operations[(int) $n->scope_id]), true))
                || ($n->scope_type === self::SCOPE_PICK_TASK && $normStage === 'pick')));
        }
        $supervisorNotes = $supervisorNotes->filter(fn ($n) => $n->content !== '' || $n->is_modified)->values();
        $presentSupervisor = $supervisorNotes->first() ? $this->presentNote($supervisorNotes->first()) : null;
        if ($supervisorNotes->count() > 1) {
            $presentSupervisor['content'] = $supervisorNotes->pluck('content')->filter()->unique()->implode('；');
            $presentSupervisor['is_modified'] = $supervisorNotes->contains(fn ($n) => (bool) $n->is_modified);
            $presentSupervisor['previous_content'] = $supervisorNotes->pluck('previous_content')->filter()->unique()->implode('；') ?: null;
        }

        $primarySales = $salesNotes->first();
        if ($salesNotes->count() > 1) {
            $merged = $this->presentNote($primarySales);
            $merged['content'] = $salesNotes->pluck('content')->unique()->implode('；');
            $merged['is_modified'] = $salesNotes->contains(fn ($n) => (bool) $n->is_modified);
            $merged['previous_content'] = $salesNotes->pluck('previous_content')->filter()->unique()->implode('；') ?: null;
        } else {
            $merged = $primarySales ? $this->presentNote($primarySales) : null;
        }

        return [
            'sales_note' => $merged,
            'sales_notes' => $salesNotes->map(fn ($n) => $this->presentNote($n))->all(),
            'supervisor_note' => $presentSupervisor,
            'supervisor_notes' => $supervisorNotes->map(fn ($n) => $this->presentNote($n))->all(),
        ];
    }

    public function presentNote(OperationNote $note): array
    {
        return [
            'id' => (int) $note->id,
            'note_source' => $note->note_source,
            'scope_type' => $note->scope_type, 'scope_id' => (int) $note->scope_id,
            'sales_order_line_id' => $note->sales_order_line_id ? (int) $note->sales_order_line_id : null,
            'operation_key' => $note->operation_key,
            'operation_id' => $note->operation_id ? (int) $note->operation_id : null,
            'operation_name' => $note->operation_name_snapshot,
            'content' => (string) $note->content,
            'previous_content' => $note->previous_content !== null && trim((string) $note->previous_content) !== '' ? (string) $note->previous_content : null,
            'change_reason' => $note->change_reason,
            'is_modified' => (bool) $note->is_modified,
            'revision_count' => (int) $note->revision_count,
            'updated_by_name' => $note->updated_by_name ?: $note->created_by_name,
            'updated_at' => $note->updated_at?->format('m-d H:i'),
        ];
    }

    private function matchesShipmentStage(OperationNote $note, string $normStage, SalesShipment $shipment, ?ShipmentPackingOperation $op = null): bool
    {
        if ($normStage === 'pick') return $note->operation_key === 'pick';
        // 具体作业只看同一工序或明确的阶段备注。同类能力的两道包装不能彼此串备注。
        if ($op) {
            return $note->operation_key === self::keyForOperation($op->operation_id, (string) $op->operation_name_snapshot)
                || ($op->operation_id && (int) $op->operation_id === (int) $note->operation_id)
                || in_array($note->operation_key, array_map(fn ($key) => 'stage:'.$key, self::stageKeys($op)), true);
        }
        if ($note->operation_key === 'stage:'.$normStage) return true;
        if (! $note->operation_id) return false;
        foreach ($this->shipmentOperationStages[(int) $shipment->id] as $operation) {
            if ((int) $operation->operation_id === (int) $note->operation_id && in_array($normStage, self::stageKeys($operation), true)) return true;
        }
        foreach ($this->shipmentLines[(int) $shipment->id] as $line) {
            if ((int) $line->sales_order_line_id !== (int) $note->scope_id) continue;
            foreach (app(ShipmentPackingPolicy::class)->shipmentNodes($line->packing_routing_snapshot) as $node) {
                if ((int) ($node['operation_id'] ?? 0) === (int) $note->operation_id && in_array($normStage, self::stageKeys($node), true)) return true;
            }
        }
        return false;
    }

    public function preloadShipments(Collection $shipments): void
    {
        $ids = $shipments->pluck('id')->map('intval')->reject(fn ($id) => isset($this->shipmentNotes[$id]))->unique()->values()->all();
        if ($ids === []) return;
        $lines = SalesShipmentLine::query()->current()->whereIn('shipment_id', $ids)->get();
        $lineIds = $lines->pluck('sales_order_line_id')->filter()->unique()->all();
        $rows = OperationNote::query()->where(fn ($q) => $q->whereIn('shipment_id', $ids)
            ->orWhere(fn ($sales) => $sales->where('note_source', self::SOURCE_SALES)->where('scope_type', self::SCOPE_ORDER_LINE_OP)->whereIn('scope_id', $lineIds)))
            ->orderBy('id')->get();
        $operations = ShipmentPackingOperation::query()->whereIn('shipment_id', $ids)->where('status', '!=', 'CANCELLED')
            ->orderBy('sequence')->orderBy('id')->get(['id', 'shipment_id', 'operation_id', 'operation_name_snapshot',
                'production_stage_id', 'stage_name_snapshot', 'shipment_operation_type_snapshot', 'quality_mode_snapshot',
                'capabilities_snapshot', 'status'])->groupBy('shipment_id');
        foreach ($ids as $id) {
            $this->shipmentLines[$id] = $lines->where('shipment_id', $id)->values();
            $orderLineIds = $this->shipmentLines[$id]->pluck('sales_order_line_id')->map('intval')->all();
            $this->shipmentOperationStages[$id] = $operations->get($id, collect())->keyBy('id');
            $this->shipmentNotes[$id] = $rows->filter(fn ($n) => (int) $n->shipment_id === $id
                || ($n->note_source === self::SOURCE_SALES && in_array((int) $n->scope_id, $orderLineIds, true)))->values();
        }
    }

    private function forgetOrder(int $id): void
    {
        unset($this->orderContexts[$id]);
        $this->shipmentNotes = [];
        $this->shipmentLines = [];
        $this->shipmentOperationStages = [];
    }

    /** 备注、工单进度和发货进度按整单读取，订单多行展示不再逐行重复查询。 */
    private function orderContext(SalesOrder $order): array
    {
        if (isset($this->orderContexts[(int) $order->id])) return $this->orderContexts[(int) $order->id];
        $order->loadMissing('lines');
        $lineIds = $order->lines->pluck('id')->all();
        $wos = MfgWorkOrder::query()->whereIn('sales_order_line_id', $lineIds)->where('status', '!=', 'cancelled')->get();
        $woOps = MfgWorkOrderOperation::query()->whereIn('work_order_id', $wos->pluck('id'))->get();
        $shipLines = SalesShipmentLine::query()->current()->whereIn('sales_order_line_id', $lineIds)
            ->whereHas('shipment', fn ($s) => $s->where('shipment_status', '!=', 'cancelled'))->get();
        // 合包作业的完成数量属于整个包裹；每个订单行只算自己的 content 数量，不能重复计入其他行。
        $packOps = ShipmentPackingOperation::query()->from('erp_shipment_packing_operations as op')
            ->join('erp_shipment_packing_contents as c', 'c.package_id', '=', 'op.package_id')
            ->whereIn('c.shipment_line_id', $shipLines->pluck('id'))->where('op.status', '!=', 'CANCELLED')
            ->whereRaw('JSON_CONTAINS(op.packing_content_ids, CAST(c.id AS JSON))')
            ->orderBy('op.sequence')->orderBy('op.id')
            ->get(['op.id', 'op.operation_id', 'op.operation_name_snapshot', 'op.shipment_operation_type_snapshot',
                'op.quality_mode_snapshot', 'op.capabilities_snapshot', 'op.stage_name_snapshot', 'op.status', 'op.started_at',
                'c.id as content_id', 'c.sales_order_line_id', 'c.base_qty as line_base_qty']);
        return $this->orderContexts[(int) $order->id] = [
            'wos' => $wos->groupBy('sales_order_line_id'), 'wo_ops' => $woOps->groupBy('work_order_id'),
            'ship_lines' => $shipLines->groupBy('sales_order_line_id'), 'pack_ops' => $packOps->groupBy('sales_order_line_id'),
            'pick_tasks' => ShipmentPickTask::query()->whereIn('shipment_line_id', $shipLines->pluck('id'))->get()->groupBy('sales_order_line_id'),
            'notes' => OperationNote::query()->where('note_source', self::SOURCE_SALES)->where('scope_type', self::SCOPE_ORDER_LINE_OP)
                ->whereIn('scope_id', $lineIds)->get()->groupBy('scope_id'),
        ];
    }

    private function shipmentStageEditable(SalesShipment $shipment, string $stage): bool
    {
        if (in_array($shipment->shipment_status, ['shipped', 'completed', 'cancelled'], true)) return false;
        if ($stage === 'pick') {
            return $shipment->lines()->current()->where('line_status', 'pending_outbound')->exists()
                && ! ShipmentPickTask::query()->where('shipment_id', $shipment->id)->where('status', 'COMPLETED')->exists();
        }
        return ! $this->shipmentOperationStages[(int) $shipment->id]->contains(fn ($op) =>
            $op->status === 'COMPLETED' && in_array($stage, self::stageKeys($op), true));
    }

    private function lineOperationProgress(SalesOrder $order, SalesOrderLine $line, array $items): array
    {
        $context = $this->orderContext($order);
        $wos = $context['wos']->get($line->id, collect());
        $woOps = $wos->flatMap(fn ($wo) => $context['wo_ops']->get($wo->id, collect()));
        $shipLines = $context['ship_lines']->get($line->id, collect());
        $packOps = $context['pack_ops']->get($line->id, collect());
        $factor = (float) ($line->fulfillment_factor_snapshot ?: 1);
        $requiredQty = max(0.0, (float) $line->order_qty - (float) $line->cancelled_qty) * $factor;
        $out = [];
        foreach ($items as $item) {
            $key = $item['operation_key'];
            if ($key === 'pick') {
                $stagedQty = (float) $shipLines->whereIn('line_status', ['prepared', 'outbound_posted', 'shipped'])->sum('base_qty');
                if ($requiredQty > 0 && $stagedQty + 0.0001 >= $requiredQty) {
                    $out[$key] = ['status' => 'completed', 'progress_text' => '已拣配完'];
                } elseif ($stagedQty > 0) {
                    $out[$key] = ['status' => 'in_progress', 'progress_text' => '已拣配 '.rtrim(rtrim(number_format($stagedQty, 2, '.', ''), '0'), '.')];
                } else {
                    $started = $context['pick_tasks']->get($line->id, collect())->contains('status', 'IN_PROGRESS');
                    $out[$key] = ['status' => $started ? 'in_progress' : 'pending', 'progress_text' => $started ? '拣配中' : '未开始'];
                }
                continue;
            }
            if ($item['execution_context'] === 'production') {
                $matched = $woOps->filter(fn ($o) => ($item['operation_id'] && (int) $o->operation_id === (int) $item['operation_id']) || $o->operation_name === $item['operation_name']);
                if ($matched->isEmpty()) {
                    $out[$key] = ['status' => 'pending', 'progress_text' => '未开始'];
                } else {
                    $planned = (float) $wos->sum('planned_qty');
                    $done = (float) $matched->sum('completed_qty');
                    $allDone = $matched->every(fn ($o) => $o->status === 'done' || $o->work_status === 'done');
                    $anyStarted = $done > 0 || $matched->contains(fn ($o) => in_array($o->status, ['in_progress'], true) || in_array($o->work_status, ['working', 'claimed'], true));
                    $qtyTxt = $this->fmtQty($done).'/'.$this->fmtQty($planned);
                    $out[$key] = [
                        'status' => $allDone ? 'completed' : ($anyStarted ? 'in_progress' : 'pending'),
                        'progress_text' => $allDone ? "已完成 {$qtyTxt}" : ($anyStarted ? "进行中 {$qtyTxt}" : '未开始'),
                    ];
                }
                continue;
            }
            if (ShipmentOperationCapabilities::isDispatchStep($item['capabilities']) && $requiredQty > 0
                && (float) $shipLines->where('line_status', 'shipped')->sum('base_qty') + 0.0001 >= $requiredQty) {
                $out[$key] = ['status' => 'completed', 'progress_text' => '已发运'];
                continue;
            }
            $matchedPack = $packOps->filter(fn ($o) => $item['operation_id'] ? (int) $o->operation_id === (int) $item['operation_id']
                : ($key === self::keyForOperation(null, (string) $o->operation_name_snapshot)
                    || in_array($key, array_map(fn ($stage) => 'stage:'.$stage, self::stageKeys($o)), true)));
            if ($matchedPack->isEmpty()) {
                $out[$key] = ['status' => 'pending', 'progress_text' => '未开始'];
            } else {
                $doneQty = (float) $matchedPack->where('status', 'COMPLETED')->unique('content_id')->sum('line_base_qty');
                $allCompleted = $requiredQty > 0 && $doneQty + 0.0001 >= $requiredQty && $matchedPack->every(fn ($o) => $o->status === 'COMPLETED');
                $anyActive = $doneQty > 0 || $matchedPack->contains(fn ($o) => $o->started_at !== null || $o->status === 'IN_PROGRESS');
                $out[$key] = [
                    'status' => $allCompleted ? 'completed' : ($anyActive ? 'in_progress' : 'pending'),
                    'progress_text' => $allCompleted ? '已完成' : ($anyActive ? '进行中' : '未开始'),
                ];
            }
        }
        return $out;
    }

    private function upsertNote(
        ?OperationNote $existing,
        string $source,
        string $scopeType,
        int $scopeId,
        string $opKey,
        ?int $opId,
        string $opName,
        string $content,
        bool $markModified,
        string $reason,
        ?int $actorId,
        string $actorName,
        array $links
    ): OperationNote {
        if ($existing && (string) $existing->content === $content) return $existing;
        $nowStr = now()->toDateTimeString();
        if (! $existing) {
            return OperationNote::create([
                'note_source' => $source,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'operation_key' => $opKey,
                'operation_id' => $opId,
                'operation_name_snapshot' => $opName,
                'sales_order_id' => $links['sales_order_id'] ?? null,
                'sales_order_line_id' => $links['sales_order_line_id'] ?? null,
                'work_order_id' => $links['work_order_id'] ?? null,
                'shipment_id' => $links['shipment_id'] ?? null,
                'content' => $content,
                'previous_content' => null,
                'change_reason' => $reason ?: null,
                'is_modified' => $markModified,
                'revision_count' => 1,
                'revision_history' => [[
                    'before' => null, 'after' => $content, 'reason' => $reason,
                    'by_id' => $actorId, 'by_name' => $actorName, 'at' => $nowStr,
                ]],
                'created_by_legacy_id' => $actorId,
                'created_by_name' => $actorName,
                'updated_by_legacy_id' => $actorId,
                'updated_by_name' => $actorName,
            ]);
        }

        $before = (string) $existing->content;
        $history = is_array($existing->revision_history) ? $existing->revision_history : [];
        $history[] = [
            'before' => $before, 'after' => $content, 'reason' => $reason,
            'by_id' => $actorId, 'by_name' => $actorName, 'at' => $nowStr,
        ];
        $existing->fill([
            'operation_name_snapshot' => $opName,
            'content' => $content,
            'previous_content' => $markModified ? $before : $existing->previous_content,
            'change_reason' => $reason ?: $existing->change_reason,
            'is_modified' => $markModified ? true : (bool) $existing->is_modified,
            'revision_count' => (int) $existing->revision_count + 1,
            'revision_history' => $history,
            'updated_by_legacy_id' => $actorId,
            'updated_by_name' => $actorName,
        ])->save();

        return $existing;
    }

    private function fmtQty(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }
}
