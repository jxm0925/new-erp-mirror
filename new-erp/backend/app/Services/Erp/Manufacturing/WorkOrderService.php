<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Item;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\MfgWorkOrderLog;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderTech;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\MfgUnitReport;
use App\Models\Erp\MfgLaborSession;
use App\Models\Erp\MfgCuttingBatch;
use App\Models\Erp\MfgMaterialIssue;
use App\Models\Erp\MfgMaterialDelivery;
use App\Models\Erp\MfgMaterialReturn;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\ProductionRouting;
use App\Services\Erp\BomExplosionEngine;
use App\Services\Erp\BomMatcher;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\OrderTemporaryBomService;
use App\Services\Erp\SalesOrderPriorityService;
use App\Services\Erp\SalesProductionBomService;
use App\Services\Erp\SerialNumberService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * 新生产工单：订单生产确认后按“一行一张”自动建单并下达；生产主管只能调整；
 * 也可手动建备货工单。下达时按设备生成序列号（未启用追溯的用设备号）。无 BOM 可下达，路线缺失时停在“计划”。
 */
final class WorkOrderService
{
    public const UNIT_LIMIT = 1000;
    public const CUSTOM_SALES_ROUTING_REQUIRED = '销售订单定制工单的工艺路线须同时包含车间生产工序和发货工序（如试水/打包/装车），否则完工后无法安排发货；请选用含发货工序的路线或先补齐发货工序。';
    private const OPEN = ['planned', 'released', 'paused'];

    public function __construct(
        private readonly WorkOrderPlanBuilder $plans,
        private readonly DocumentNumberService $numbers,
    ) {}

    /** 订单生产确认的同一事务里调用：为本批 production 履约逐条建工单并尝试下达。 */
    public function createForSalesFulfillments(SalesOrder $order, array $fulfillmentIds, object $actor, array $confirmedPlans = []): array
    {
        $order->assertCurrentBusiness();
        $rows = SalesOrderFulfillment::query()->with(['line', 'item'])
            ->where('sales_order_id', $order->id)
            ->whereIn('id', $fulfillmentIds)->where('fulfillment_type', 'production')->where('demand_status', 'confirmed')
            ->orderBy('id')->get();
        $created = [];
        foreach ($rows as $fulfillment) {
            if (MfgWorkOrder::query()->where('sales_fulfillment_id', $fulfillment->id)->exists()) continue;
            $line = $fulfillment->line;
            $item = Item::query()->find($fulfillment->item_id ?: $line?->item_id);
            if (! $line || ! $item) continue;
            $qty = (float) ($fulfillment->item_base_qty ?: $fulfillment->fulfillment_qty);
            $configuration = $line->bomConfiguration();
            $wo = $this->newWorkOrder([
                'source_type' => 'sales_order', 'sales_order_id' => $order->id, 'sales_order_no' => $order->sales_order_no,
                'sales_order_line_id' => $line->id, 'sales_order_line_no' => $line->line_no, 'sales_fulfillment_id' => $fulfillment->id,
                'customer_name' => $order->customer_name_snapshot ?: $order->customer_name,
                'product_id' => $line->product_id, 'product_name' => $line->product_name, 'sku_id' => $line->sku_id,
                'sku_code' => $line->sku?->sku_code, 'sku_name' => $line->sku_name,
                'configuration_snapshot' => $configuration,
                'special_requirement' => $this->specialRequirement($line),
                'is_urgent' => (int) $order->priority <= \App\Services\Erp\SalesOrderPriorityService::URGENT, 'priority' => \App\Services\Erp\SalesOrderPriorityService::normalize($order->priority ?: \App\Services\Erp\SalesOrderPriorityService::fromFlags((bool) $order->is_urgent, (bool) ($order->is_delay || $order->delay))),
                'required_date' => $order->required_delivery_date,
                'planned_start_date' => now()->toDateString(),
                'planned_finish_date' => $order->required_delivery_date ?: now()->addDays(7)->toDateString(),
            ], $item, $qty, $actor);
            $snapshot = data_get($fulfillment->match_snapshot, 'production_bom');
            $plan = $confirmedPlans[$fulfillment->id] ?? null;
            if (is_array($snapshot) && $plan === null) {
                $plan = $this->plans->build($item, $line->product_id, $line->sku_id, $configuration, $qty, null, null, $snapshot);
            }
            $this->applyPlan($wo, $item, null, null, false, false, $plan);
            // 先按确认后的物料冻结路线、图纸和计酬，再为本工单独立存档，不回写标准版本。
            if (SalesProductionBomService::hasConfirmedAdjustments($wo->bom_snapshot)) {
                $temporary = app(OrderTemporaryBomService::class)->createFromWorkOrderAdjustment($wo, $wo->bom_snapshot, $actor);
                // 历史批次保留销售确认时的原始位置与标准来源（可为空）。工单按工序拆行后只回填临时版本身份。
                $match = $fulfillment->match_snapshot;
                $match['production_bom']['sales_confirmation']['temporary_bom_id'] = $temporary['id'];
                $match['production_bom']['sales_confirmation']['temporary_bom_no'] = $temporary['bom_no'];
                $fulfillment->update(['match_snapshot' => $match]);
            }
            $this->log($wo, 'created', null, 'planned', "订单 {$order->sales_order_no} 第 {$line->line_no} 行生产确认后自动生成工单", $actor);
            if (! $wo->block_reason) $this->doRelease($wo, $actor, true);
            else $this->syncAlert($wo, $actor);
            $created[] = $wo->id;
        }
        return $created;
    }

    /** 手工新建备货工单：保存为计划，或保存并下达。 */
    public function createStock(array $data, object $actor, array $drawings = []): MfgWorkOrder
    {
        $data['priority'] = SalesOrderPriorityService::normalize($data['priority'] ?? SalesOrderPriorityService::fromFlags(! empty($data['is_urgent']), false));
        unset($data['is_urgent']);
        return $this->createWithDrawings($drawings, function () use ($data, $actor, $drawings) {
            // 重试上传的 UUID 会变化。命令只比较原文件名与内容，重放成功也要清掉本次重复上传。
            if ($drawings) $data['drawing_files'] = array_map(fn ($file) => [$file['original_name'], $file['file_hash']], $drawings);
            $command = $this->beginStockCommand($data, $actor);
            if ($command instanceof MfgWorkOrder) {
                if ($drawings) app(WorkOrderDrawingService::class)->discardStoredFiles($drawings);
                return $command;
            }

            $item = Item::query()->where('status', 'enabled')->findOrFail($data['item_id']);
            if ($item->isPurchaseFulfilledItem()) $this->fail('purchase_item', '这个物料是外购件，不能建生产工单，请走采购。');
            if ($item->isPhantom()) $this->fail('phantom_item', '这个物料是虚拟件，不单独建工单，用料会在上级工单里直接展开。');
            $this->assertOwnerStaff($data['owner_legacy_id'] ?? null);
            $wo = $this->newWorkOrder([
                'source_type' => 'stock', 'stock_reason' => $data['stock_reason'] ?? 'regular',
                'product_id' => $data['product_id'] ?? null, 'sku_id' => $data['sku_id'] ?? null,
                'product_name' => $data['product_name'] ?? null, 'sku_name' => $data['sku_name'] ?? null,
                'priority' => $data['priority'], 'is_urgent' => $data['priority'] <= SalesOrderPriorityService::URGENT,
                'planned_start_date' => $data['planned_start_date'], 'planned_finish_date' => $data['planned_finish_date'],
                'required_date' => $data['planned_finish_date'],
                'owner_legacy_id' => $data['owner_legacy_id'] ?? null, 'owner_name' => $this->ownerName($data['owner_legacy_id'] ?? null, $data['owner_name'] ?? null),
                'warehouse_id' => $data['warehouse_id'] ?? null, 'remark' => $data['remark'] ?? null,
            ], $item, (float) $data['planned_qty'], $actor);
            $this->applyPlan($wo, $item, $data['bom_id'] ?? null, $data['routing_id'] ?? null);
            if ($drawings) app(WorkOrderDrawingService::class)->attachToWorkOrder($wo, $drawings, $actor);
            $this->log($wo, 'created', null, 'planned', '新建备货工单', $actor);
            if (! empty($data['release'])) {
                if ($wo->block_reason) $this->fail('release_blocked', '不能下达：'.$wo->block_reason);
                $wo = $this->doRelease($wo, $actor);
            } else {
                $wo = $this->syncAlert($wo, $actor);
            }
            // 与取号、建单和设备生成一起提交。只留结果身份，重放时仍按当前权限组装详情。
            DB::table('erp_warehouse_commands')->where('id', $command)->update([
                'aggregate_id' => $wo->id, 'status' => 'SUCCEEDED', 'updated_at' => now(),
                'response' => json_encode(['work_order_id' => $wo->id, 'work_order_no' => $wo->work_order_no], JSON_THROW_ON_ERROR),
            ]);
            return $wo;
        });
    }

    /** 自动重试期间沿用同一批已存文件，只有最终失败才删除，避免重试成功后图纸链接失效。 */
    private function createWithDrawings(array $drawings, \Closure $create): MfgWorkOrder
    {
        try {
            return DB::transaction($create, 5);
        } catch (\Throwable $error) {
            if ($drawings) app(WorkOrderDrawingService::class)->discardStoredFiles($drawings);
            throw $error;
        }
    }

    /** 先占用账本唯一键。并发重试等待首事务提交后读回原单，首事务回滚则由重试接手，绝不先取第二个单号。 */
    private function beginStockCommand(array $data, object $actor): int|MfgWorkOrder
    {
        $actorId = $this->actorId($actor);
        if (! $actorId) $this->fail('unauthenticated', '请先登录 ERP。', 401);
        $action = 'mfg.stock.create';
        $key = $action.':'.$actorId.':'.hash('sha256', $data['client_command_id']);
        unset($data['client_command_id']);
        $data['release'] = ! empty($data['release']);
        $data['planned_qty'] = (float) $data['planned_qty'];
        foreach (['item_id', 'product_id', 'sku_id', 'owner_legacy_id', 'warehouse_id', 'bom_id', 'routing_id'] as $field) {
            if (isset($data[$field])) $data[$field] = (int) $data[$field];
        }
        ksort($data);
        $payload = json_encode(array_filter($data, fn ($value) => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $payload);
        try {
            return DB::table('erp_warehouse_commands')->insertGetId([
                'client_command_id' => $key, 'actor_legacy_id' => $actorId, 'action' => $action, 'aggregate_id' => 0,
                'request_hash' => $hash, 'request_payload' => $payload, 'status' => 'PROCESSING', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $error) {
            $row = DB::table('erp_warehouse_commands')->where('client_command_id', $key)->sharedLock()->first();
            if (! $row) throw $error;
            if ($row->action !== $action || (int) $row->actor_legacy_id !== $actorId || ! hash_equals($row->request_hash, $hash))
                $this->fail('idempotency_hash_conflict', '本次请求已用于其他备货参数，请核对原工单或按原参数重试。', 409);
            if ($row->status !== 'SUCCEEDED') $this->fail('command_processing', '备货工单正在处理，请稍后按原参数重试。', 409);
            $result = json_decode($row->response, true, 512, JSON_THROW_ON_ERROR);
            $wo = MfgWorkOrder::query()->where('source_type', 'stock')->where('work_order_no', $result['work_order_no'])
                ->sharedLock()->find($row->aggregate_id);
            if (! $wo) $this->fail('stock_result_missing', '首次创建的备货工单已无法读取，请核对原单，未重复建单。', 409);
            return $wo;
        }
    }

    private function assertOwnerStaff(mixed $legacyId): void
    {
        if (! $legacyId) return;
        if (! app(\App\Services\Erp\BusinessStaffService::class)->isActive((int) $legacyId, 'production_manager'))
            $this->fail('owner_invalid', '所选负责人不是有效的生产负责人，请先在“系统管理 / 业务员档案”登记并启用。');
    }

    private function ownerName(mixed $legacyId, ?string $name): ?string
    {
        if (trim((string) $name) !== '' || ! $legacyId) return trim((string) $name) !== '' ? trim((string) $name) : null;
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', (int) $legacyId)->first(['nickname', 'username']);
        return $user ? ($user->nickname ?: $user->username) : null;
    }

    public static function isChildOrderItem(Item $item): bool
    {
        return in_array($item->item_type, ['semi_finished', 'finished_product'], true)
            && $item->manufacturing_strategy !== 'purchase' && ! $item->isPurchaseFulfilledItem() && ! $item->isPhantom();
    }

    public function createForParent(
        int $parentId, int $componentItemId, ?float $qty, object $actor, ?int $operationId = null, ?int $materialId = null,
        array $drawings = [], ?int $routingId = null, ?string $remark = null, bool $canBypassClaim = false,
    ): MfgWorkOrder {
        if (! $drawings) $this->fail('drawing_required', '开半成品子工单请先上传对应的加工/焊接图纸，方便车间按图施工。');
        return $this->createWithDrawings($drawings, function () use (
            $parentId, $componentItemId, $qty, $actor, $operationId, $materialId, $drawings, $routingId, $remark, $canBypassClaim
        ) {
            $parent = MfgWorkOrder::query()->lockForUpdate()->findOrFail($parentId);
            CancellationProductionService::assertProductionAllowed((int) $parent->id);
            if (! in_array($parent->status, ['planned', 'released', 'in_progress', 'paused'], true)) $this->fail('status_invalid', '工单已结束，不能再开半成品工单。');
            $item = Item::query()->with('unit')->where('status', 'enabled')->find($componentItemId);
            if (! $item) $this->fail('component_invalid', '这个物料不存在或已停用。');
            if ((int) $item->id === (int) $parent->item_id) $this->fail('bom_cycle', '半成品不能是主工单产出物料自身。');
            if ($item->isPhantom()) $this->fail('phantom_item', $item->item_name.' 是虚拟件，不能单独开工单。');
            if (! self::isChildOrderItem($item)) $this->fail('purchase_item', '请选择自制半成品或自制成品，外购件和原料不能开半成品工单。');

            $parent->setRelation('operations', $parent->operations()->lockForUpdate()->get());
            $parent->setRelation('materials', $parent->materials()->lockForUpdate()->get());
            [$targetOp, $material, $candidates] = $this->semiTarget($parent, $componentItemId, $operationId, $materialId, $actor, $canBypassClaim);
            $executionQty = $parent->units()->exists() ? count(CancellationProductionService::productionUnitIds($parentId)) : (float) $parent->planned_qty;
            $bom = $snapshot = null;
            if ($material) {
                [$gap, $bom, $snapshot] = $this->semiDemand($parent, $item, $material, $candidates);
                if ($qty === null && $gap <= 0.00001) $this->fail('no_gap', $item->item_name.' 当前缺口为 0，请填写增补数量。');
                // 仅用户明确增补才增加主单需求。按缺口自动向上取整的尾差不应倒灌进 BOM。
                $delta = $qty !== null && $qty > $gap + 0.00001 ? round($qty - max(0, $gap), 4) : 0.0;
                $qty ??= ceil(round($gap, 4));
            } else {
                $qty ??= max(1, $executionQty);
                $delta = round($qty, 4);
            }
            $qty = round($qty, 4);
            if (! is_finite($qty) || $qty <= 0) $this->fail('qty_invalid', '半成品工单数量必须大于 0。');

            $finish = $parent->planned_finish_date && $parent->planned_finish_date->gte(now()->startOfDay()) ? $parent->planned_finish_date->toDateString() : now()->toDateString();
            $child = $this->newWorkOrder([
                // 只继承显示单号。缺料归属、订单摘要须沿 link 解析销售行，直接写 sales_order_id 会截断这条链。
                'source_type' => 'work_order', 'sales_order_no' => $parent->sales_order_no, 'customer_name' => $parent->customer_name,
                'is_urgent' => (bool) $parent->is_urgent, 'priority' => (int) $parent->priority, 'planned_start_date' => now()->toDateString(),
                'planned_finish_date' => $finish, 'required_date' => $finish, 'work_order_no' => $this->childNo($parent),
                'remark' => $remark ?? "主工单 {$parent->work_order_no} 自制半成品 {$item->item_name}",
            ], $item, $qty, $actor);
            MfgWorkOrderLink::create(['parent_work_order_id' => $parent->id, 'child_work_order_id' => $child->id, 'component_item_id' => $item->id,
                'qty' => $qty, 'created_by_legacy_id' => $this->actorId($actor), 'created_by_name' => $this->actorName($actor)]);
            app(OrderBrief::class)->captureForWorkOrder($child);

            $plan = $bom ? $this->plans->build($item, null, null, null, $qty, $bom->id, $routingId, $snapshot, allowAnyActiveRouting: true) : null;
            $this->applyPlan($child, $item, $bom?->id, $routingId, confirmedPlan: $plan, allowAnyActiveRouting: true);
            $attached = app(WorkOrderDrawingService::class)->attachToWorkOrder($child, $drawings, $actor);
            $temporary = null;
            if ($delta > 0) {
                $new = ! $material;
                $increment = round($delta / max(1, $executionQty), 4);
                if ($new) {
                    $material = $parent->materials()->create([
                        'work_order_operation_id' => $targetOp->id, 'component_item_id' => $item->id,
                        'component_item_code' => $item->item_code, 'component_item_name' => $item->item_name, 'unit_name' => $item->unit?->unit_name,
                        'unit_qty' => $increment, 'required_qty' => $delta, 'issued_qty' => 0, 'loss_rate' => 0, 'fixed_qty' => 0, 'qty_ratio' => 1,
                        'participates_in_kitting' => true, 'cutting_mode' => $item->cuttingMode(), 'remark' => '开半成品子工单自动补入',
                    ]);
                } else {
                    $material->update(['required_qty' => round((float) $material->required_qty + $delta, 4),
                        'unit_qty' => round((float) $material->unit_qty + $increment, 6)]);
                }
                $temporary = app(OrderTemporaryBomService::class)->syncFromSemiWorkOrder(
                    $parent, $targetOp, $material, $delta, $executionQty, $actor, $new, $child->work_order_no
                );
            }
            $names = collect($attached)->pluck('drawing_name')->all();
            $num = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
            $text = "主工单 {$parent->work_order_no}，半成品子工单 {$child->work_order_no}，{$item->item_name} {$num}{$child->unit_name}，"
                .($temporary ? "临时 BOM {$temporary['bom_no']} 增补 {$delta}{$child->unit_name}" : '按原用料缺口开单，未增补临时 BOM')
                .'，加工/焊接图纸 '.implode('、', $names);
            $payload = ['parent_work_order_id' => $parentId, 'child_work_order_id' => $child->id, 'operation_id' => $targetOp->id,
                'material_id' => $material->id, 'added_total_qty' => $delta, 'temporary_bom' => $temporary, 'drawing_names' => $names];
            $this->log($child, 'created', null, 'planned', $text, $actor, $payload);
            $child = $child->block_reason ? $this->syncAlert($child, $actor) : $this->doRelease($child, $actor, true);
            $this->log($parent, 'semi_ordered', $parent->status, $parent->status, $text
                .($child->block_reason ? '，停在计划：'.$child->block_reason : '，已自动下达'), $actor, $payload);
            return $child;
        });
    }

    /** 工序 ID 为工单工序行 ID。未指定时优先沿用既有用料，新增物料才默认落在最后一道车间工序。 */
    private function semiTarget(MfgWorkOrder $parent, int $itemId, ?int $operationId, ?int $materialId, object $actor, bool $canBypassClaim): array
    {
        $ops = $parent->operations->where('execution_context', 'production')->keyBy('id');
        if ($ops->isEmpty() || ($operationId !== null && ! $ops->has($operationId))) {
            $this->fail('operation_invalid', '请选择主工单的车间工序，尚无车间工序时请先补齐工艺路线。');
        }
        $rows = $parent->materials->where('component_item_id', $itemId)->whereIn('work_order_operation_id', $ops->keys());
        if ($operationId !== null) $rows = $rows->where('work_order_operation_id', $operationId);
        if ($materialId !== null) {
            $rows = $rows->where('id', $materialId);
            if ($rows->isEmpty()) $this->fail('component_invalid', '所选用料行不属于本工单、本工序或这个半成品。');
        }
        $target = $operationId !== null ? $ops->get($operationId) : $ops->last();
        // 锁内重读正常线接单人。旧端不传工序、同料分多工序时，增补也只能写在本人接下的行上。
        if (! $canBypassClaim) {
            $owned = MfgTaskParticipant::query()->where('work_order_id', $parent->id)
                ->whereIn('work_order_operation_id', $rows->isEmpty() ? [$target->id] : $rows->pluck('work_order_operation_id'))
                ->where('lane', 'normal')->where('role', 'owner')->where('is_active', true)
                ->where('employee_legacy_id', $this->actorId($actor))->lockForUpdate()->pluck('work_order_operation_id');
            if ($owned->isEmpty()) $this->fail('claim_required', '请先接下本工单使用该半成品的工序，再开半成品工单。');
            $rows = $rows->whereIn('work_order_operation_id', $owned);
        }
        $row = $rows->first();
        return [$row ? $ops->get($row->work_order_operation_id) : $target, $row, $rows];
    }

    private function semiPosition(MfgWorkOrder $parent, MfgWorkOrderMaterial $row): array
    {
        $itemId = (int) $row->component_item_id;
        // 无 BOM 的历史手工用料没有冻结位置；已有位置或明确版本时仍须严格回查，不能跨版本补料。
        if (! $parent->bom_id && ! $row->bom_item_id && ! $row->position_path && empty($parent->bom_snapshot['items'])) {
            return ['component_item_id' => $itemId];
        }
        return app(BomExplosionEngine::class)->materialPosition((array) $parent->bom_snapshot, $itemId,
            $row->bom_item_id ? (int) $row->bom_item_id : null, $row->position_path);
    }

    /** 沿用销售确认时冻结的位置和子版本，同时按物料总缺口、同版本缺口扣除库存与未完结子单。 */
    private function semiDemand(MfgWorkOrder $parent, Item $item, MfgWorkOrderMaterial $material, Collection $candidates): array
    {
        $engine = app(BomExplosionEngine::class);
        $itemId = (int) $item->id;
        $all = $parent->materials->where('component_item_id', $itemId)->keyBy('id');
        $positions = $all->map(fn ($row) => $this->semiPosition($parent, $row));
        $selections = $positions->map(function ($position) use ($engine, $item) {
            $selection = $engine->resolveChild($position, $item, lock: true);
            // 未指定子版本时，历史空清单与无 BOM 同样放行。显式指定的无效版本仍需纠正。
            if ($selection['status'] === 'empty_materials' && empty($position['child_bom_id'])) $selection['status'] = 'leaf';
            return $selection;
        });
        if ($selections->only($candidates->pluck('id')->all())->map(fn ($s) => $s['status'].'|'.$s['bom']?->id)->unique()->count() > 1)
            $this->fail('bom_position_ambiguous', '这个半成品有多个子 BOM 版本，请从具体用料行开半成品工单。');
        $selection = $selections->get($material->id);
        if (! in_array($selection['status'], ['matched', 'leaf'], true)) $this->fail('bom_unavailable', $selection['block_reason']);
        $bom = $selection['bom'];
        $sameVersion = $selections->filter(fn ($s) => in_array($s['status'], ['matched', 'leaf'], true) && $s['bom']?->id === $bom?->id);
        $kit = $this->semiRequirements($parent)->where('component_item_id', $itemId);
        $open = MfgMaterialRequirementService::openChildQuantities((int) $parent->id, $itemId);
        $held = MaterialReturnService::heldDefectiveQty((int) $parent->id)[$itemId] ?? 0;
        $globalGap = $kit->sum('shortage_qty') - ($open['by_item'][$itemId] ?? 0) - $held;
        $versionGap = $kit->whereIn('id', $sameVersion->keys())->sum('shortage_qty') - ($open['by_bom'][$itemId.'|'.(int) $bom?->id] ?? 0);
        $gap = round(max(0, min($globalGap, $versionGap)), 4);
        $snapshot = $positions->get($material->id)['child_bom_snapshot'] ?? null;
        if ($bom && (! is_array($snapshot) || (int) ($snapshot['id'] ?? 0) !== (int) $bom->id))
            $snapshot = $this->plans->freezeBom($engine->snapshot($bom), $itemId, true);
        return [$gap, $bom, $snapshot];
    }

    /** 半成品工单编号跟着总装工单走：WO26100012-01、-02……一眼看出是给谁做的。 */
    private function childNo(MfgWorkOrder $parent): string
    {
        $seq = MfgWorkOrderLink::query()->where('parent_work_order_id', $parent->id)->count();
        do {
            $no = $parent->work_order_no.'-'.str_pad((string) ++$seq, 2, '0', STR_PAD_LEFT);
        } while (MfgWorkOrder::query()->where('work_order_no', $no)->exists());
        return $no;
    }

    /**
     * 领子件那道工序的 BOM 子件（自制半成品）：需要、已收、仓库可用、已开半成品工单还没入库的、退回冻结／返工中的、缺口。
     * 缺口只算报废生效的；冻结待处置、返工中的不算，防止重复补单。
     */
    public function semiRows(MfgWorkOrder $parent, int $operationId): array
    {
        $parent->loadMissing(['operations', 'materials']);
        $mats = $parent->materials->where('work_order_operation_id', $operationId)->filter(fn ($m) => (float) $m->required_qty > 0);
        if ($mats->isEmpty()) return [];
        $items = Item::query()->with('unit')->whereIn('id', $mats->pluck('component_item_id')->unique())->get()->keyBy('id');
        $made = $mats->filter(fn ($m) => ($i = $items->get($m->component_item_id)) && $i->status === 'enabled'
            && (int) $i->id !== (int) $parent->item_id && self::isChildOrderItem($i));
        if ($made->isEmpty()) return [];
        $kit = $this->semiRequirements($parent);
        $open = MfgMaterialRequirementService::openChildQuantities((int) $parent->id);
        $held = MaterialReturnService::heldDefectiveQty((int) $parent->id);
        $running = in_array($parent->status, ['planned', 'released', 'in_progress', 'paused'], true);
        $byId = $parent->materials->keyBy('id');
        $madeIds = $made->keyBy('id');
        $short = $kit->groupBy('component_item_id')->map(fn ($rows) => $rows->sum('shortage_qty'));
        $remaining = $open['by_bom'];
        $budgets = $defaults = $rows = [];
        // 齐套表已按工序顺序抵扣库存。在制量只能抵扣同版本一次，冻结量和所有建议数量仍受整单总缺口约束。
        foreach ($kit as $k) {
            $itemId = (int) $k['component_item_id'];
            $item = $items->get($itemId);
            if (! $item || ! self::isChildOrderItem($item)) continue;
            $material = $byId->get($k['id']);
            $blocked = null;
            try {
                $line = $this->semiPosition($parent, $material);
            } catch (WorkOrderDomainException $e) {
                // 历史快照失配不能阻断整页作业，也不能随意选中第一条同料位置。
                $line = [];
                $blocked = $e->getMessage();
            }
            $bomId = (int) ($line['child_bom_id'] ?? 0);
            if (! $bomId && $line && ! empty($open['by_item'][$itemId])) {
                $bomId = $defaults[$itemId] ??= (int) app(BomExplosionEngine::class)->resolveChild($line, $item)['bom']?->id;
            }
            $key = $itemId.'|'.$bomId;
            $pending = (float) ($remaining[$key] ?? 0);
            $remaining[$key] = max(0, $pending - $k['shortage_qty']);
            $budgets[$itemId] ??= max(0, $short[$itemId] - ($open['by_item'][$itemId] ?? 0) - ($held[$itemId] ?? 0));
            $gap = round(min($budgets[$itemId], max(0, $k['shortage_qty'] - $pending)), 4);
            $budgets[$itemId] = max(0, $budgets[$itemId] - $gap);
            if (! $madeIds->has($material->id)) continue;
            $ms = WorkOrderQueryService::materialSpecInfo($item, $line);
            $rows[] = ['material_id' => (int) $material->id, 'position_path' => $material->position_path ?: ($line['position_path'] ?? null),
                'bom_item_id' => $material->bom_item_id, 'child_bom_id' => $bomId ?: null,
                'child_bom_no' => $line['child_bom_snapshot']['bom_no'] ?? $line['child_bom_no'] ?? null, 'order_block_reason' => $blocked,
                'component_item_id' => $itemId, 'component_item_name' => $item->item_name, 'component_item_code' => $item->item_code,
                'component_item_spec' => $ms['component_item_spec'], 'material_grade' => $ms['material_grade'], 'specification' => $ms['specification'],
                'unit_name' => $material->unit_name ?: $item->unit?->unit_name,
                'required_qty' => (float) $k['required_qty'], 'issued_qty' => (float) $material->issued_qty, 'available_qty' => (float) $k['available_qty'],
                'open_qty' => (float) ($open['by_bom'][$key] ?? 0), 'held_qty' => (float) ($held[$itemId] ?? 0), 'gap_qty' => $gap,
                'max_order_qty' => $running && $gap > 0.00001 ? (int) ceil(round($gap, 4)) : 0];
        }
        return $rows;
    }

    public function semiGap(MfgWorkOrder $parent, int $componentItemId): float
    {
        $short = $this->semiRequirements($parent)->where('component_item_id', $componentItemId)->sum('shortage_qty');
        $open = MfgMaterialRequirementService::openChildQty((int) $parent->id)[$componentItemId] ?? 0;
        // 退回来还冻结着（等处置、返工中）的不良件不算缺口；报废生效后才出缺口。
        $held = MaterialReturnService::heldDefectiveQty((int) $parent->id)[$componentItemId] ?? 0;
        return round(max(0, (float) $short - (float) $open - (float) $held), 4);
    }

    /** 车间建议量和开单校验共用同一次齐套分配。同料跨工序时，库存只能按工序顺序抵扣一次。 */
    private function semiRequirements(MfgWorkOrder $parent): Collection
    {
        $operations = $parent->operations->map(fn ($op) => ['key' => 'o'.$op->id, 'operation_name' => $op->operation_name,
            'sequence' => (int) $op->sequence, 'execution_context' => $op->execution_context ?: 'production'])->all();
        $ids = $parent->units()->exists() ? CancellationProductionService::productionUnitIds((int) $parent->id) : null;
        $executionQty = $ids === null ? (float) $parent->planned_qty : count($ids);
        $requirements = app(MfgMaterialRequirementService::class);
        $materials = $parent->materials->map(fn ($m) => ['id' => (int) $m->id, 'operation_key' => 'o'.$m->work_order_operation_id,
            'component_item_id' => (int) $m->component_item_id, 'required_qty' => $requirements->neededForProduction($m, $parent, $executionQty, $ids),
            'issued_qty' => (float) $m->issued_qty, 'participates_in_kitting' => true])->all();
        return collect($this->plans->kitting($materials, $operations, $parent))->flatMap(fn ($op) => $op['materials']);
    }

    /**
     * 总装退回的不良半成品开返工工单：跟着原半成品工单的 BOM / 工艺路线，从选定的工序开始往后做，不领料（用退回来的那件）；
     * 每件都是返工（单独计时、不算提成），最后一道合格就解冻回库存，报废就报废出库。关联总装工单（缺口计算排除返工工单，冻结量单独算）。
     * @return array{0: MfgWorkOrder, 1: array<string, int>} [返工工单, 设备 ID => 退料行 ID]
     */
    public function createRework(MfgWorkOrder $parent, \App\Models\Erp\MfgMaterialReturn $return, array $plan, \Illuminate\Support\Collection $lines, object $actor): array
    {
        $source = MfgWorkOrder::query()->findOrFail((int) $plan['source_work_order_id']);
        $item = Item::query()->with('unit')->findOrFail($source->item_id);
        $qty = (float) round($lines->sum(fn ($l) => (float) $l->qty));
        $finish = $parent->planned_finish_date && $parent->planned_finish_date->gte(now()->startOfDay()) ? $parent->planned_finish_date->toDateString() : now()->toDateString();
        $serials = $lines->pluck('serial_no')->filter()->implode('、');
        $child = $this->newWorkOrder([
            'source_type' => 'work_order', 'rework_of_work_order_id' => $source->id, 'sales_order_no' => $parent->sales_order_no, 'customer_name' => $parent->customer_name,
            'is_urgent' => (bool) $parent->is_urgent, 'priority' => (int) $parent->priority, 'planned_start_date' => now()->toDateString(), 'planned_finish_date' => $finish,
            'required_date' => $finish, 'warehouse_id' => $source->warehouse_id, 'owner_legacy_id' => $parent->owner_legacy_id, 'owner_name' => $parent->owner_name,
            'remark' => mb_substr("返工：总装工单 {$parent->work_order_no} 退回不良 {$item->item_name}".($serials ? "（{$serials}）" : '')."，退料单 {$return->return_no}，原半成品工单 {$source->work_order_no}，从{$plan['start_operation_name']}开始返工；原因：{$return->reason}", 0, 1000),
            'work_order_no' => $this->childNo($parent),
        ], $item, $qty, $actor);
        MfgWorkOrderLink::create(['parent_work_order_id' => $parent->id, 'child_work_order_id' => $child->id, 'component_item_id' => $item->id,
            'qty' => $qty, 'created_by_legacy_id' => $this->actorId($actor), 'created_by_name' => $this->actorName($actor)]);
        $child->update(['bom_id' => $source->bom_id, 'bom_snapshot' => $source->bom_snapshot]);
        try {
            $this->applyPlan($child->fresh(), $item, $source->bom_id, $source->routing_id, true);
        } catch (WorkOrderDomainException $e) {
            if (SalesProductionBomService::hasConfirmedAdjustments($source->bom_snapshot)) throw $e;
            $this->applyPlan($child->fresh(), $item, null, null, true);
        }
        $child = $child->fresh();
        // 返工从选定的工序开始：之前的工序不做；用退回来的那件，不领料。
        MfgWorkOrderMaterial::query()->where('work_order_id', $child->id)->delete();
        MfgWorkOrderOperation::query()->where('work_order_id', $child->id)->where('sequence', '<', (int) $plan['start_sequence'])->delete();
        $first = $this->firstProductionOperationId($child);
        if (! $first) $this->fail('rework_route_invalid', $item->item_name.' 的工艺路线里找不到「'.$plan['start_operation_name'].'」及之后的车间工序，不能返工。');
        $numbers = app(SerialNumberService::class);
        $map = [];
        $n = 0;
        foreach ($lines as $line) {
            for ($i = 0; $i < (int) round((float) $line->qty); $i++) {
                $unit = MfgWorkOrderUnit::create(['work_order_id' => $child->id, 'unit_no' => ++$n, 'serial_no' => $numbers->unitNo($child, $n),
                    'status' => 'rework', 'rework_count' => 1, 'current_operation_id' => $first, 'warehouse_id' => $child->warehouse_id]);
                $map[(string) $unit->id] = (int) $line->id;
            }
        }
        $child->update(['status' => 'released', 'released_at' => now(), 'released_by_legacy_id' => $this->actorId($actor), 'block_reason' => null,
            'business_version' => (int) $child->business_version + 1]);
        $num = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.').($item->unit?->unit_name ?: '');
        $this->log($child, 'created', null, 'released', "总装工单 {$parent->work_order_no} 退回不良 {$item->item_name} {$num}".($serials ? "（{$serials}）" : '')
            ."，从{$plan['start_operation_name']}开始返工，不领料；返工合格解冻回库存，报废就报废出库", $actor, ['parent_work_order_id' => $parent->id, 'return_id' => $return->id]);
        $this->log($parent, 'rework_ordered', $parent->status, $parent->status, "不良退料 {$return->return_no}：{$item->item_name} {$num} 开返工工单 {$child->work_order_no}（从{$plan['start_operation_name']}开始），返工期间不算缺口", $actor, ['child_work_order_id' => $child->id]);
        app(MfgTaskStateService::class)->defaultReworkOwners($child, $source, $actor);
        MfgTaskStateService::syncWorkStatus([(int) $child->id]);
        return [$child->fresh(), $map];
    }

    public function release(int $id, int $expectedVersion, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $expectedVersion, $actor) {
            $wo = $this->locked($id, $expectedVersion);
            if ($wo->status !== 'planned') $this->fail('status_invalid', '只有“计划”状态的工单可以下达。');
            // 缺失的资料可补齐；已有 BOM 内容始终沿用本工单快照，下达时另验当前资格。
            $this->applyPlan($wo, Item::query()->findOrFail($wo->item_id), $wo->bom_id, $wo->routing_id, true);
            if ($wo->block_reason) $this->fail('release_blocked', '不能下达：'.$wo->block_reason);
            return $this->doRelease($wo, $actor);
        }, 5);
    }

    /** 主资料操作成功后再重试；自动下达失败不能反过来使 BOM / 路线保存报错。 */
    public function retryBlockedForMasterDataAfterCommit(?int $bomId, ?int $routingId, object $actor): void
    {
        try {
            if ($bomId && ! app(BomMatcher::class)->eligibleQuery()->whereKey($bomId)->exists()) return;
            if ($routingId && ! ProductionRouting::query()->whereKey($routingId)->where('status', 'active')->exists()) return;
            if (! $bomId && ! $routingId) return;
            DB::afterCommit(function () use ($bomId, $routingId, $actor) {
                try {
                    $this->retryBlockedForMasterData($bomId, $routingId, $actor);
                } catch (\Throwable $error) {
                    report($error);
                }
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }

    /** @return list<int> 本次实际自动下达的工单；不自动启动手工备货或订单处置中的工单。 */
    public function retryBlockedForMasterData(?int $bomId, ?int $routingId, object $actor, bool $strict = false): array
    {
        $bom = $bomId ? app(BomMatcher::class)->eligibleQuery()->find($bomId) : null;
        $routing = $routingId ? ProductionRouting::query()->where('status', 'active')->find($routingId) : null;
        if (! $bom && ! $routing) return [];
        $phantomItemId = $bom && $bom->outputItem?->isPhantom() ? (int) $bom->output_item_id : null;
        $released = [];
        $matchingItems = [];
        MfgWorkOrder::query()->where('status', 'planned')->whereNotNull('block_reason')->where('block_reason', '!=', '')
            ->whereIn('source_type', ['sales_order', 'work_order'])
            ->when(! $routing, fn ($q) => $q->where(function ($items) use ($bom, $phantomItemId) {
                $items->where('item_id', $bom->output_item_id);
                if ($phantomItemId) $items->orWhere(fn ($parent) => $parent
                    ->whereJsonContains('bom_snapshot->items', ['component_item_id' => $phantomItemId])
                    ->where(fn ($failed) => $failed->where('bom_snapshot->phantom_expansion_complete', false)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('bom_snapshot->phantom_expansion_complete')->where('block_reason', 'like', '%虚拟件%'))));
            }))
            ->chunkById(100, function ($rows) use ($bom, $routing, $bomId, $routingId, $phantomItemId, $actor, $strict, &$released, &$matchingItems) {
                foreach ($rows as $row) {
                    try {
                        $itemId = (int) $row->item_id;
                        if (! array_key_exists($itemId, $matchingItems)) {
                            $matchingItems[$itemId] = ($bom && (int) $bom->output_item_id === $itemId)
                                || ($routing && ProductionRouting::query()->whereKey($routing->id)->where('status', 'active')->applicableToItem($itemId)->exists());
                        }
                        $customRouting = $routing && (int) $row->routing_id === (int) $routing->id && data_get($row->bom_snapshot, 'custom');
                        if (! $matchingItems[$itemId] && ! $customRouting && ! ($phantomItemId && $this->retryDependsOnPhantomBom($row, $phantomItemId, (int) $bomId))) continue;
                        $didRelease = DB::transaction(function () use ($row, $bomId, $routingId, $actor) {
                            // 先按销售改单的顺序锁订单，再按 ID 锁祖先和本单；锁后重查真实需求，不使用扫描时的状态下达。
                            [$orders, $scope] = $this->lockRetryDemandScope((int) $row->id);
                            $wo = $scope->get($row->id);
                            if (! $wo || $wo->status !== 'planned' || ! filled($wo->block_reason) || $wo->started_at
                                || ! in_array($wo->source_type, ['sales_order', 'work_order'], true)
                                || ! $this->hasRetryDemand($wo, $orders, $scope)) return false;
                            $triggerBom = $bomId ? app(BomMatcher::class)->eligibleQuery()->whereKey($bomId)->lockForUpdate()->first(['id', 'output_item_id']) : null;
                            $matches = $triggerBom && ((int) $triggerBom->output_item_id === (int) $wo->item_id
                                || (Item::query()->whereKey($triggerBom->output_item_id)->where('manufacturing_strategy', 'phantom')->lockForUpdate()->first(['id'])
                                    && $this->retryDependsOnPhantomBom($wo, (int) $triggerBom->output_item_id, (int) $triggerBom->id)));
                            if (! $matches && ! ($routingId && ProductionRouting::query()->whereKey($routingId)->where('status', 'active')
                                ->when(! (data_get($wo->bom_snapshot, 'custom') && (int) $wo->routing_id === (int) $routingId),
                                    fn ($q) => $q->applicableToItem((int) $wo->item_id))->lockForUpdate()->first(['id']))) return false;
                            try {
                                // 保存点覆盖重规划、设备号和下达：业务错误只回滚这一张的部分结果，阻塞原因在外层锁内保存。
                                return DB::transaction(function () use ($wo, $actor) {
                                    $this->retryBlockedPlan($wo, $actor);
                                    return $wo->status === 'released';
                                });
                            } catch (WorkOrderDomainException|ValidationException|HttpExceptionInterface $error) {
                                if ($error instanceof HttpExceptionInterface && $error->getStatusCode() >= 500) throw $error;
                                $wo->refresh();
                                $reason = $error instanceof ValidationException ? implode('；', $error->validator->errors()->all()) : $error->getMessage();
                                $reason = mb_substr('自动下达受阻：'.$reason, 0, 500);
                                if ($wo->block_reason !== $reason) $wo->update(['block_reason' => $reason,
                                    'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $this->actorId($actor)]);
                                $this->syncAlert($wo, $actor);
                                return false;
                            }
                        }, 5);
                        if ($didRelease) $released[] = (int) $row->id;
                    } catch (\Throwable $error) {
                        // 原子保存/生效把技术异常交还外层事务回滚；正常业务缺料仍由上方保存点保留计划和原因。
                        if ($strict) throw $error;
                        report($error);
                    }
                }
            });
        return $released;
    }

    /** 只刷新失败快照中直接引用的虚拟件；原行指定的子 BOM 必须仍是本次生效的版本。 */
    private function retryDependsOnPhantomBom(MfgWorkOrder $wo, int $phantomItemId, int $bomId): bool
    {
        if (! $this->bomExpansionIncomplete($wo)) return false;
        foreach ((array) data_get($wo->bom_snapshot, 'items', []) as $line) {
            if (is_array($line) && (int) ($line['component_item_id'] ?? 0) === $phantomItemId
                && (empty($line['child_bom_id']) || (int) $line['child_bom_id'] === $bomId)) return true;
        }
        return false;
    }

    /** 只用预读确定锁范围；关系在需求检查时当前读，新增到范围外的父级本轮跳过，防止逆序补锁。 */
    private function lockRetryDemandScope(int $id): array
    {
        $ids = $pending = [$id];
        while ($pending) {
            $parents = MfgWorkOrderLink::query()->whereIn('child_work_order_id', $pending)->where('qty', '>', 0)->pluck('parent_work_order_id')->all();
            $pending = array_values(array_diff($parents, $ids));
            $ids = array_values(array_unique([...$ids, ...$pending]));
        }
        $orderIds = MfgWorkOrder::query()->whereIn('id', $ids)->where('source_type', 'sales_order')->pluck('sales_order_id')->filter()->unique()->all();
        $orders = SalesOrder::query()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $scope = MfgWorkOrder::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        return [$orders, $scope];
    }

    private function hasRetryDemand(MfgWorkOrder $wo, Collection $orders, Collection $scope, array $path = []): bool
    {
        if (in_array((int) $wo->id, $path, true) || ! in_array($wo->status, ['planned', 'released', 'in_progress', 'paused'], true)
            || CancellationProductionService::pending((int) $wo->id)) return false;
        $units = MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->lockForUpdate()->get(['id', 'status']);
        if ($units->isNotEmpty()) {
            $disposed = \App\Models\Erp\CancellationProductionDisposition::query()->where('work_order_id', $wo->id)
                ->whereNotNull('work_order_unit_id')->lockForUpdate()->pluck('work_order_unit_id');
            if ($units->whereNotIn('status', ['scrapped', 'cancelled'])->whereNotIn('id', $disposed)->isEmpty()) return false;
        }
        if ($wo->source_type === 'stock') return true;
        if ($wo->source_type === 'sales_order') {
            $order = $orders->get($wo->sales_order_id);
            if (! $order || $order->isLegacyHistory() || $order->order_status !== 'confirmed' || $order->short_closed_at || $order->cancelled_at) return false;
            $fulfillment = SalesOrderFulfillment::query()->whereKey($wo->sales_fulfillment_id)->where('sales_order_id', $order->id)
                ->where('sales_order_line_id', $wo->sales_order_line_id)->where('fulfillment_type', 'production')->where('demand_status', 'confirmed')->lockForUpdate()->first();
            if (! $fulfillment || (float) ($fulfillment->item_base_qty ?: $fulfillment->fulfillment_qty) <= 0) return false;
            $line = \App\Models\Erp\SalesOrderLine::query()->whereKey($wo->sales_order_line_id)->where('sales_order_id', $order->id)
                ->where('line_status', '!=', 'removed')->lockForUpdate()->first();
            return $line && (int) ($fulfillment->item_id ?: $line->item_id) === (int) $wo->item_id;
        }
        if ($wo->source_type !== 'work_order') return false;
        foreach (CancellationProductionService::activeParentLinks((int) $wo->id, true)->where('component_item_id', $wo->item_id) as $link) {
            $parent = $scope->get($link->parent_work_order_id);
            if ($parent && $this->hasRetryDemand($parent, $orders, $scope, [...$path, (int) $wo->id])
                && MfgWorkOrderMaterial::query()->where('work_order_id', $parent->id)->where('component_item_id', $wo->item_id)
                    ->where('required_qty', '>', 0)->lockForUpdate()->first(['id'])) return true;
        }
        return false;
    }

    private function retryBlockedPlan(MfgWorkOrder $wo, object $actor): void
    {
        $standalone = self::isStandaloneCustomSnapshot($wo);
        $custom = $standalone || data_get($wo->bom_snapshot, 'custom')
            || MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->exists();
        // 子单、备货单已经明确选中的通用路线在重试时保留，不能偷偷改成后来启用的专属路线。
        $allowAnyActiveRouting = ($custom || in_array($wo->source_type, ['stock', 'work_order'], true)) && (int) $wo->routing_id > 0;
        $item = Item::query()->with('unit')->where('status', 'enabled')->lockForUpdate()->find($wo->item_id);
        $customPurchase = $wo->source_type === 'sales_order' && $item?->isPurchaseFulfilledItem()
            && $wo->customizedLine()->where('sales_order_id', $wo->sales_order_id)->exists();
        if (! $item || ($item->isPurchaseFulfilledItem() && ! $custom && ! $customPurchase) || $item->isPhantom()
            || ($wo->source_type === 'work_order' && ! self::isChildOrderItem($item)))
            $this->fail('item_unavailable', '产出物料已停用或不再是自制物料，请核实工单。');
        if (MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
            || MfgCuttingBatch::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
            || \App\Models\Erp\MfgCuttingAllocation::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
            || \App\Models\Erp\MfgCuttingRunAllocation::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
            || MfgMaterialIssue::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id']))
            $this->fail('production_facts_exist', '工单已有设备、领料或开料事实，请人工核实原生产资料。');
        $bomId = $wo->bom_id && $this->plans->isBomEligible((int) $wo->bom_id, (int) $item->id) ? (int) $wo->bom_id : null;
        if ($wo->bom_id && ! $bomId) $this->fail('bom_unavailable', '工单指定的 BOM 已失效，请重新指定有效版本。');
        $routingId = $wo->routing_id && ProductionRouting::query()->whereKey($wo->routing_id)->where('status', 'active')
            ->whereHas('operations', fn ($q) => $q->where('execution_context', 'production')->orWhereNull('execution_context'))
            ->when(! $allowAnyActiveRouting, fn ($q) => $q->applicableToItem((int) $item->id))->lockForUpdate()->first(['id']) ? (int) $wo->routing_id : null;
        if ($allowAnyActiveRouting && ! $routingId)
            $this->fail('custom_routing_unavailable', '原工艺路线已失效或缺少车间工序，请人工核实，不能自动改用其他路线。');
        $snapshot = $wo->bom_snapshot;
        $salesBom = $wo->sales_fulfillment_id ? data_get(SalesOrderFulfillment::query()->whereKey($wo->sales_fulfillment_id)->lockForUpdate()->first()?->match_snapshot, 'production_bom') : null;
        // 仅移除时生效明细没有替换标记。对照销售批次和工单两份快照，防止重试重新带入被移除的物料。
        $salesAdjusted = SalesProductionBomService::hasConfirmedAdjustments($salesBom);
        $workOrderAdjusted = SalesProductionBomService::hasConfirmedAdjustments($snapshot);
        $protected = data_get($snapshot, 'custom') || $workOrderAdjusted || $salesAdjusted;
        if ($protected && ((! $bomId && ! $standalone) || ! $this->validBomSnapshot($wo, $snapshot)))
            $this->fail('custom_bom_unavailable', '原定制或销售调整的 BOM 已失效，请人工修订确认，不能自动套用标准 BOM。');
        if ($salesAdjusted && ! data_get($snapshot, 'custom') && ! $workOrderAdjusted)
            $this->fail('sales_bom_locked', '工单缺少销售确认的 BOM 调整快照，请人工核实本单用料。');
        $expansionIncomplete = $this->bomExpansionIncomplete($wo);
        if (($bomId || $standalone) && $snapshot !== null) {
            if (! $this->validBomSnapshot($wo, $snapshot)) $this->fail('bom_snapshot_missing', '工单的 BOM 快照不完整，请人工核实原用料依据。');
            if ($expansionIncomplete) {
                $snapshot = $this->plans->freezeBom($snapshot, (int) $item->id, true);
                if (($snapshot['phantom_expansion_complete'] ?? null) === false)
                    $this->fail('bom_expansion_incomplete', implode('；', $snapshot['phantom_expansion_block_reasons'] ?? ['虚拟件用料尚未完整展开']));
            }
            $wo->bom_snapshot = $snapshot;
        } else $snapshot = null;
        $routingSnapshot = $routingId && is_array($wo->routing_snapshot) && (int) ($wo->routing_snapshot['routing_id'] ?? 0) === $routingId
            && collect($wo->routing_snapshot['operations'] ?? [])->contains(fn ($op) => ($op['execution_context'] ?? null) === 'production') ? $wo->routing_snapshot : null;
        $plan = $this->plans->build($item, $wo->product_id, $wo->sku_id, $wo->configuration_snapshot, (float) $wo->planned_qty,
            $bomId, $routingId, $snapshot, $routingSnapshot, $allowAnyActiveRouting, standardOnly: $wo->source_type === 'sales_order');
        // 旧 BOM 可能绑了纯发货路线；它不能锁死生产重试，仍按既有唯一默认规则寻找真正的生产路线。
        if (! $custom && ! $routingId && ! collect($plan['operations'])->contains(fn ($op) => ($op['execution_context'] ?? null) === 'production')) {
            $matches = app(\App\Services\Erp\ProductionMasterDataService::class)->defaultRoutingMatches((int) $item->id, $wo->product_id, $wo->sku_id);
            if ($matches->count() === 1) $plan = $this->plans->build($item, $wo->product_id, $wo->sku_id, $wo->configuration_snapshot,
                (float) $wo->planned_qty, $bomId, (int) $matches->first()->id, $plan['bom'], standardOnly: $wo->source_type === 'sales_order');
        }
        $performancePlan = $wo->performance_plan;
        $this->applyPlan($wo, $item, $bomId, $routingId, true, false, $plan, $allowAnyActiveRouting);
        if (! $expansionIncomplete && $bomId && $performancePlan !== null && (int) $wo->bom_id === $bomId && $routingSnapshot
            && (int) ($routingSnapshot['standards_bom_id'] ?? 0) === $bomId) $wo->performance_plan = $performancePlan;
        $wo->business_version = (int) $wo->business_version + 1;
        $wo->updated_by_legacy_id = $this->actorId($actor);
        $wo->save();
        if ($wo->block_reason) {
            $this->syncAlert($wo, $actor);
            return;
        }
        $this->doRelease($wo, $actor, true, 'BOM/工艺路线补齐生效，系统自动下达工单');
        // 已在 lockRetryDemandScope 按订单优先顺序加锁。重试成功后同步原履约的阻断状态。
        if ($wo->sales_order_id) app(\App\Services\Erp\InventoryReservationService::class)->refreshSalesOrderExecution((int) $wo->sales_order_id);
        \App\Events\AssemblyDisplayChanged::afterCommit('work-order-release:'.$wo->id.':'.$wo->business_version,
            'work_order.released', [(int) $wo->id], $wo->sales_order_id ? (int) $wo->sales_order_id : null);
    }

    /** 生产主管能调整的：负责人、计划日期、加急、备注；未开工前可换 BOM/路线版本；备货工单下达前可改数量。 */
    public function adjust(int $id, array $data, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            $wo = $this->locked($id, (int) $data['expected_version']);
            CancellationProductionService::assertProductionAllowed((int) $wo->id);
            $before = $wo->status;
            if (in_array($wo->status, ['completed', 'closed', 'cancelled'], true)) $this->fail('status_invalid', '工单已结束，不能再调整。');
            $changes = [];
            // 只传负责人账号时按账号回填姓名；清空账号且未传姓名时一并清空。
            // 换负责人时新负责人须是有效的生产负责人档案；未变更的历史负责人保留。
            if (array_key_exists('owner_legacy_id', $data) && (int) ($data['owner_legacy_id'] ?? 0) !== (int) $wo->owner_legacy_id) {
                $this->assertOwnerStaff($data['owner_legacy_id']);
            }
            if (array_key_exists('owner_legacy_id', $data) && trim((string) ($data['owner_name'] ?? '')) === '') {
                $data['owner_name'] = $this->ownerName($data['owner_legacy_id'], null);
            }
            // 优先级：备货工单在这里调；订单工单跟着订单走，由销售负责人在订单上调。旧版只传“加急”的按加急/普通换算。
            if (! array_key_exists('priority', $data) && array_key_exists('is_urgent', $data) && (bool) $data['is_urgent'] !== (bool) $wo->is_urgent)
                $data['priority'] = $data['is_urgent'] ? \App\Services\Erp\SalesOrderPriorityService::URGENT : \App\Services\Erp\SalesOrderPriorityService::NORMAL;
            unset($data['is_urgent']);
            if (array_key_exists('priority', $data) && $data['priority'] !== null && (int) $data['priority'] !== (int) $wo->priority) {
                if ($wo->sales_order_id || ($wo->source_type === 'work_order' && $wo->sales_order_no))
                    $this->fail('priority_locked', '订单工单（含它的半成品工单）的优先级跟着订单走，请销售负责人在订单上调整。');
                $new = \App\Services\Erp\SalesOrderPriorityService::normalize($data['priority']);
                $changes['priority'] = [\App\Services\Erp\SalesOrderPriorityService::label((int) $wo->priority), \App\Services\Erp\SalesOrderPriorityService::label($new)];
                $wo->priority = $new;
                $wo->is_urgent = $new <= \App\Services\Erp\SalesOrderPriorityService::URGENT;
            }
            foreach (['owner_legacy_id', 'owner_name', 'planned_start_date', 'planned_finish_date', 'remark', 'warehouse_id'] as $field) {
                if (! array_key_exists($field, $data)) continue;
                $old = $field === 'is_urgent' ? (bool) $wo->is_urgent : ($wo->{$field} instanceof \DateTimeInterface ? $wo->{$field}->format('Y-m-d') : $wo->{$field});
                $new = $field === 'is_urgent' ? (bool) $data[$field] : $data[$field];
                if ((string) $old !== (string) $new) { $changes[$field] = [$old, $new]; $wo->{$field} = $new; }
            }
            if ($wo->planned_start_date && $wo->planned_finish_date && $wo->planned_finish_date->lt($wo->planned_start_date)) $this->fail('date_invalid', '计划完工不能早于计划开工。');
            // 明确保存同一 BOM 只重做已失败的展开；成功冻结的快照仍沿用原依据。
            $refreshBom = $wo->status === 'planned' && ! $wo->started_at && ! empty($data['bom_id'])
                && (int) $data['bom_id'] === (int) $wo->bom_id && $this->bomExpansionIncomplete($wo);
            $replan = $refreshBom;
            if ($refreshBom) $changes['bom_snapshot'] = ['虚拟件展开未完成', '重新规划'];
            foreach (['bom_id', 'routing_id'] as $field) {
                if (! array_key_exists($field, $data) || (int) $data[$field] === (int) $wo->{$field}) continue;
                if ($wo->started_at) $this->fail('started', '工单已开工，不能再换 BOM 或工艺路线。');
                if ($field === 'bom_id' && ! $data[$field] && $wo->bom_id)
                    $this->fail('bom_required', '不能清空已选 BOM，请明确选择需要改用的 BOM。');
                if ($field === 'bom_id' && self::isStandaloneCustomSnapshot($wo))
                    $this->fail('custom_bom_locked', '独立定制工单须保留本单定制用料，不能在调整工单时替换成标准 BOM。');
                $replan = true;
                $changes[$field] = [$wo->{$field}, $data[$field]];
            }
            if (array_key_exists('planned_qty', $data) && abs((float) $data['planned_qty'] - (float) $wo->planned_qty) > 0.00001) {
                if ($wo->source_type !== 'stock' || $wo->status !== 'planned') $this->fail('qty_locked', '订单工单的数量跟着订单走；备货工单下达后也不能改数量。');
                $changes['planned_qty'] = [(float) $wo->planned_qty, (float) $data['planned_qty']];
                $wo->planned_qty = $data['planned_qty'];
                $replan = true;
            }
            if (! $changes) $this->fail('no_change', '没有需要保存的修改。');
            if ($replan) {
                $deliveries = MfgMaterialDelivery::query()->where('work_order_id', $wo->id)
                    ->whereNotIn('status', ['cancelled', 'recalled'])->lockForUpdate()->pluck('delivery_no')->all();
                if ($deliveries) $this->fail('delivery_exists', '工单已有配料单 '.implode('、', $deliveries).'，请先取消或退回现有配料单，释放锁库并办结退料后再调整 BOM、路线或数量。');
                $participants = MfgTaskParticipant::query()->where('work_order_id', $wo->id)->where('is_active', true)
                    ->lockForUpdate()->pluck('employee_name')->unique()->all();
                if ($participants) $this->fail('task_claimed', '工序已有接单或协同人员（'.implode('、', $participants).'），重建会丢失认领关系，暂不能调整 BOM、路线或数量，请先核实人员安排。');
            }
            if ($replan && (MfgCuttingBatch::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
                || \App\Models\Erp\MfgCuttingAllocation::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
                || \App\Models\Erp\MfgCuttingRunAllocation::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
                || MfgMaterialIssue::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])))
                $this->fail('material_already_issued', '工单已有真实领料或开料事实，不能覆盖原 BOM、路线和数量，请先核实已发生的用料。');
            if (isset($changes['bom_id']) || $refreshBom) {
                $salesBom = $wo->sales_fulfillment_id ? data_get(SalesOrderFulfillment::query()->whereKey($wo->sales_fulfillment_id)
                    ->lockForUpdate()->first()?->match_snapshot, 'production_bom') : null;
                if (SalesProductionBomService::hasConfirmedAdjustments($wo->bom_snapshot) || SalesProductionBomService::hasConfirmedAdjustments($salesBom))
                    $this->fail('sales_bom_locked', '销售已确认本工单的 BOM 调整，请通过订单变更重新确认本单用料。');

                // 换版不重置历史技术记录，也不能覆盖已经开工、计时或报工的设备。
                if ($wo->units()->where(fn ($q) => $q->where('status', '!=', 'waiting')->orWhereNotNull('started_at'))->lockForUpdate()->first(['id'])
                    || MfgUnitReport::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id'])
                    || MfgLaborSession::query()->where('work_order_id', $wo->id)->lockForUpdate()->first(['id']))
                    $this->fail('production_facts_exist', '已有设备开工、计时或报工记录，不能更换 BOM。');
            }
            $wo->business_version = (int) $wo->business_version + 1;
            $wo->updated_by_legacy_id = $this->actorId($actor);
            $wo->save();
            if ($replan) {
                $this->applyPlan($wo, Item::query()->findOrFail($wo->item_id),
                    array_key_exists('bom_id', $data) ? ($data['bom_id'] ?: null) : $wo->bom_id,
                    array_key_exists('routing_id', $data) ? ($data['routing_id'] ?: null) : $wo->routing_id, true, $refreshBom);
                if ($wo->status !== 'planned' && $wo->block_reason) $this->fail('release_blocked', '换版本后资料不全：'.$wo->block_reason);
                MfgTaskStateService::syncWorkStatus([(int) $wo->id]);
            }
            $this->log($wo, 'adjusted', $before, $wo->status, '调整工单：'.$this->changeText($changes), $actor, ['changes' => $changes]);
            return $this->syncAlert($wo, $actor);
        }, 5);
    }

    public function pause(int $id, int $expectedVersion, string $reason, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $expectedVersion, $reason, $actor) {
            $wo = $this->locked($id, $expectedVersion);
            if (! in_array($wo->status, ['released', 'in_progress'], true)) $this->fail('status_invalid', '只有已下达或生产中的工单可以暂停。');
            $before = $wo->status;
            foreach (MfgLaborSession::query()->where('work_order_id', $wo->id)->where('status', 'active')->lockForUpdate()->get() as $session) {
                MfgTaskStateService::closeSession($session, 'paused');
            }
            $wo->update(['status' => 'paused', 'pause_reason' => $reason, 'paused_at' => now(), 'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $this->actorId($actor)]);
            $this->log($wo, 'paused', $before, 'paused', '暂停工单：'.$reason, $actor);
            return $this->syncAlert($wo, $actor);
        }, 5);
    }

    public function resume(int $id, int $expectedVersion, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $expectedVersion, $actor) {
            $wo = $this->locked($id, $expectedVersion);
            if ($wo->status !== 'paused') $this->fail('status_invalid', '只有暂停的工单可以恢复。');
            CancellationProductionService::assertProductionAllowed((int) $wo->id);
            $after = $wo->started_at ? 'in_progress' : 'released';
            $wo->update(['status' => $after, 'pause_reason' => null, 'paused_at' => null, 'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $this->actorId($actor)]);
            $this->log($wo, 'resumed', 'paused', $after, '恢复工单', $actor);
            return $this->syncAlert($wo, $actor);
        }, 5);
    }

    public function cancel(int $id, int $expectedVersion, string $reason, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $expectedVersion, $reason, $actor) {
            $wo = $this->locked($id, $expectedVersion);
            CancellationProductionService::assertProductionAllowed((int) $wo->id);
            if ($wo->source_type === 'sales_order' && SalesOrder::query()->whereKey($wo->sales_order_id)->where('order_status', 'confirmed')->exists())
                $this->fail('sales_order_open', '订单工单跟着订单走：订单不要做了请取消订单，数量变了请改订单。');
            return $this->doCancel($wo, $reason, $actor);
        }, 5);
    }

    /** 订单取消或变更复用同一处置链；有实际工时的旧单必须由接单人选择去向。 */
    public function cancelForSalesOrder(SalesOrder $order, string $reason, ?object $actor, ?array $lineIds = null, ?int $changeId = null, ?\Carbon\CarbonInterface $effectiveAt = null, ?array $productionSelections = null, ?array $unnumberedWorkOrderIds = null): array
    {
        return app(CancellationProductionService::class)->begin($order, $reason, $actor, $lineIds, $changeId, $effectiveAt, $productionSelections, $unnumberedWorkOrderIds);
    }

    /** 调用方已锁定独占需求链；父单只按自身实物判断，子单单独保留处置。 */
    public function cancelUnusedForOrderChange(MfgWorkOrder $wo, string $reason, ?object $actor): void
    {
        $this->doCancel($wo, $reason, $actor, false);
    }

    /** 只解除选中编号的销售需求，原工单及其他编号仍按原计划执行。 */
    public function reduceSelectedSalesQuantity(SalesOrder $order, \App\Models\Erp\SalesOrderLine $line, float $newQty, array $selections, ?object $actor, array $quantityAdjustments = []): void
    {
        $protected = \App\Services\Erp\SalesOrderFulfillmentPolicy::protectedLineQuantities($order);
        if ($newQty + 0.00000001 < (float) ($protected[$line->id] ?? 0) + (float) $line->cancelled_qty)
            $this->fail('shipped_quantity_protected', '变更数量不能少于已发及已取消数量，请重新编辑剩余未发部分。');
        $factor = (float) $line->fulfillment_factor_snapshot;
        if ($factor <= 0) $this->fail('unit_conversion_missing', '该行没有有效的冻结单位换算，不能减少生产设备。');
        $rootIds = MfgWorkOrder::where('sales_order_id', $order->id)->where('sales_order_line_id', $line->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $groups = collect($selections)->filter(fn ($s) => (int) $s['line_id'] === (int) $line->id && empty($s['parent_unit_id'])
            && in_array((int) $s['work_order_id'], $rootIds, true) && !empty($s['unit_ids']));
        foreach ($groups as $selection) {
            $wo = MfgWorkOrder::where('sales_order_id', $order->id)->where('sales_order_line_id', $line->id)->whereKey($selection['work_order_id'])->lockForUpdate()->firstOrFail();
            $units = MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereIn('id', $selection['unit_ids'])->orderBy('id')->lockForUpdate()->get();
            $serialIds = $units->pluck('inventory_serial_id')->filter()->map(fn ($id) => (int) $id)->all();
            $releasedRepairIds = \App\Models\Erp\SalesShipmentLine::whereHas('shipment', fn ($q) => $q->where('sales_order_id', $order->id))
                ->where('line_status', 'repair')->get(['serial_snapshot'])->flatMap(fn ($r) => (array) data_get($r->serial_snapshot, 'inventory_serial_ids', []))
                ->map(fn ($id) => (int) $id)->intersect($serialIds)->all();
            if ($serialIds) app(\App\Services\Erp\SalesShipmentApplicationService::class)->cancelForOrderChange($order,
                $actor ? $this->actorName($actor) : '系统', $actor, [(int) $line->id], $serialIds);
            foreach ($units as $unit) if (!in_array((int) $unit->inventory_serial_id, $releasedRepairIds, true)) $this->releaseReservationForUnit($order, $line, $wo, $unit);
            $fulfillment = SalesOrderFulfillment::whereKey($wo->sales_fulfillment_id)->where('demand_status', 'confirmed')->lockForUpdate()->firstOrFail();
            $before = (float) ($fulfillment->item_base_qty ?? $fulfillment->fulfillment_qty);
            $after = round($before - $units->count(), 8);
            if ($after < -0.00000001) $this->fail('unit_quantity_changed', '所选编号数量超过当前生产需求，请重新预览。');
            $history = (array) $fulfillment->match_snapshot;
            $history['quantity_changes'][] = ['before' => $before, 'after' => max(0, $after), 'unit_ids' => $units->pluck('id')->all(), 'at' => now()->toISOString()];
            $fulfillment->update($after <= 0.00000001
                ? ['demand_status' => 'superseded', 'production_requirement_status' => 'superseded', 'match_snapshot' => $history]
                : ['fulfillment_qty' => $after, 'item_base_qty' => $after, 'sales_qty' => round($after / $factor, 8), 'match_snapshot' => $history]);
        }
        foreach ($quantityAdjustments as $adjustment) {
            if ((int) $adjustment['line_id'] !== (int) $line->id) continue;
            $fulfillment = SalesOrderFulfillment::where('sales_order_id', $order->id)->where('sales_order_line_id', $line->id)
                ->whereKey($adjustment['fulfillment_id'])->where('demand_status', 'confirmed')->lockForUpdate()->firstOrFail();
            $take = (float) $adjustment['qty'];
            if ($adjustment['origin'] === 'planned') {
                $planned = MfgWorkOrder::whereKey($adjustment['work_order_id'])->lockForUpdate()->firstOrFail();
                $this->resizeUnnumberedPlan($planned, (float) $planned->planned_qty - $take, $actor);
            } else $this->releaseInventoryQuantity($order, $line, $fulfillment, $take, $actor);
            $before = (float) ($fulfillment->item_base_qty ?? $fulfillment->fulfillment_qty); $after = max(0, round($before - $take, 8));
            $snapshot = (array) $fulfillment->match_snapshot;
            $snapshot['quantity_changes'][] = ['before' => $before, 'after' => $after, 'origin' => $adjustment['origin'], 'at' => now()->toISOString()];
            $fulfillment->update($after <= 0.00000001 ? ['demand_status' => 'superseded', 'production_requirement_status' => 'superseded', 'match_snapshot' => $snapshot]
                : ['fulfillment_qty' => $after, 'item_base_qty' => $after, 'sales_qty' => round($after / $factor, 8), 'match_snapshot' => $snapshot]);
        }
        $productionQty = SalesOrderFulfillment::where('sales_order_line_id', $line->id)->where('fulfillment_type', 'production')->where('demand_status', 'confirmed')->sum('sales_qty');
        $allQty = SalesOrderFulfillment::where('sales_order_line_id', $line->id)->where('demand_status', 'confirmed')->sum('sales_qty');
        $inventoryQty = SalesOrderFulfillment::where('sales_order_line_id', $line->id)->where('fulfillment_type', 'inventory')->where('demand_status', 'confirmed')->sum('sales_qty');
        $line->update(['production_required_qty' => $productionQty, 'inventory_fulfilled_qty' => $inventoryQty, 'undetermined_qty' => max(0,
            \App\Services\Erp\SalesOrderFulfillmentPolicy::effectiveQuantity($newQty, (float) $line->cancelled_qty) - (float) $allQty)]);
    }

    private function resizeUnnumberedPlan(MfgWorkOrder $wo, float $qty, ?object $actor): void
    {
        if ($qty < -0.00000001 || $wo->status !== 'planned' || $wo->units()->exists() || CancellationProductionService::hasMaterialFacts((int) $wo->id)
            || OrderChangeLaborService::hasActualWork([(int) $wo->id])) $this->fail('planned_quantity_changed', '待下达计划已有实际投入或编号，请重新预览并选择具体编号。');
        $old = (float) $wo->planned_qty;
        $salesAdjusted = SalesProductionBomService::hasConfirmedAdjustments($wo->bom_snapshot);
        foreach ($wo->materials()->lockForUpdate()->get() as $material) {
            $required = $old > 0 ? round((float) $material->required_qty * max(0, $qty) / $old, 4) : 0;
            if ($salesAdjusted) {
                $required = $qty > 0 ? round(WorkOrderPlanBuilder::requiredQuantity([
                    'qty' => $material->unit_qty, 'loss_rate' => $material->loss_rate, 'fixed_qty' => $material->fixed_qty,
                ], $qty) * (float) $material->qty_ratio, 4) : 0;
            }
            $material->update(['required_qty' => $required]);
        }
        if ($qty <= 0.00000001) $this->doCancel($wo, '订单减少尚未下达的计划数量', $actor, false);
        else $wo->update(['planned_qty' => $qty, 'business_version' => $wo->business_version + 1]);
        $this->log($wo, 'planned_quantity_reduced', 'planned', $wo->status, '订单减少未下达计划 '.$old.' → '.max(0, $qty), $actor, ['before_qty' => $old, 'after_qty' => max(0, $qty)]);
        foreach (MfgWorkOrderLink::where('parent_work_order_id', $wo->id)->get()->groupBy('component_item_id') as $itemId => $links) {
            $need = ceil((float) $wo->materials()->where('component_item_id', $itemId)->sum('required_qty') - 0.00001);
            $children = MfgWorkOrder::whereIn('id', $links->pluck('child_work_order_id'))->where('status', '!=', 'cancelled')->orderByDesc('id')->lockForUpdate()->get();
            $numbered = $children->sum(fn ($child) => count(CancellationProductionService::salesDemandUnitIds((int) $child->id)));
            $plans = $children->filter(fn ($child) => $child->status === 'planned' && !$child->units()->exists());
            $remove = max(0, (float) $plans->sum('planned_qty') - max(0, $need - $numbered));
            foreach ($plans as $child) {
                $take = min((float) $child->planned_qty, $remove); if ($take <= 0) continue;
                $this->resizeUnnumberedPlan($child, (float) $child->planned_qty - $take, $actor); $remove -= $take;
            }
        }
    }

    private function releaseInventoryQuantity(SalesOrder $order, \App\Models\Erp\SalesOrderLine $line, SalesOrderFulfillment $fulfillment, float $qty, ?object $actor): void
    {
        $rows = \App\Models\Erp\InventoryReservation::where('source_order_id', $order->id)->where('source_order_line_id', $line->id)
            ->where('sales_order_fulfillment_id', $fulfillment->id)->whereIn('reservation_status', ['active', 'partially_released', 'converted_to_shipment'])->orderByDesc('id')->lockForUpdate()->get()
            ->sortBy(fn ($row) => $row->reservation_status === 'converted_to_shipment' ? 1 : 0);
        $left = $qty;
        foreach ($rows as $reservation) {
            if ($left <= 0.00000001) break;
            if ($reservation->reservation_status === 'converted_to_shipment') {
                $shipmentLines = \App\Models\Erp\SalesShipmentLine::where('inventory_reservation_id', $reservation->id)->current()->where('line_status', '!=', 'shipped')
                    ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped']))->orderByDesc('id')->lockForUpdate()->get();
                $cancelIds = []; $cancelQty = 0.0;
                foreach ($shipmentLines as $shipmentLine) {
                    if ($cancelQty + (float) $shipmentLine->base_qty > $left + 0.00000001) continue;
                    $cancelIds[] = (int) $shipmentLine->id; $cancelQty += (float) $shipmentLine->base_qty;
                }
                if (!$cancelIds) $this->fail('inventory_shipment_allocated', '减少数量小于对应的旧待发合并明细，请先拆开或撤回这笔待发安排，不能撤销其他设备。');
                app(\App\Services\Erp\SalesShipmentApplicationService::class)->cancelForOrderChange($order,
                    $actor ? $this->actorName($actor) : '系统', $actor, [(int) $line->id], null, $cancelIds);
                if (\App\Models\Erp\SalesShipmentLine::whereIn('id', $cancelIds)->where('line_status', 'cancelled')->count() !== count($cancelIds))
                    $this->fail('inventory_shipment_changed', '对应待发明细的状态已变化，本次没有完成撤销，请刷新后核对；其他预留保持不变。');
                $releasedRepairQty = $shipmentLines->whereIn('id', $cancelIds)->where('line_status', 'repair')->sum('base_qty');
                if ($left - (float) $releasedRepairQty > 0.00000001) $this->releaseInventoryQuantity($order, $line, $fulfillment, $left - (float) $releasedRepairQty, $actor);
                return;
            }
            $take = min((float) $reservation->reserved_qty, $left);
            if ($take <= 0) continue;
            if ($take + 0.00000001 < (float) $reservation->reserved_qty) {
                $fragment = $reservation->replicate();
                $fragment->fill(['reserved_qty' => $take, 'idempotency_key' => 'order-change-qty:'.$order->id.':'.$order->business_version.':'.$reservation->id]); $fragment->save();
                $reservation->update(['reserved_qty' => round((float) $reservation->reserved_qty - $take, 8)]); $reservation = $fragment;
            }
            app(\App\Services\Erp\InventoryReservationService::class)->releaseForSalesOrder($order, '订单减少库存备货数量', [(int) $line->id], [(int) $reservation->id]);
            $left = round($left - $take, 8);
        }
        // 尚未锁库的库存需求只减少需求数量，不伪造实际库存释放。
    }

    private function releaseReservationForUnit(SalesOrder $order, \App\Models\Erp\SalesOrderLine $line, MfgWorkOrder $wo, MfgWorkOrderUnit $unit): void
    {
        if ($unit->status !== 'stored' && !$unit->inventory_serial_id) return;
        $receiptIds = DB::table('erp_mfg_receipts')->where('work_order_id', $wo->id)->where('status', 'confirmed')->whereJsonContains('serial_nos', $unit->serial_no)->pluck('id')->all();
        $rows = \App\Models\Erp\InventoryReservation::where('source_order_id', $order->id)->where('source_order_line_id', $line->id)
            ->where('sales_order_fulfillment_id', $wo->sales_fulfillment_id)->whereIn('reservation_status', ['active', 'partially_released', 'converted_to_shipment'])->orderBy('id')->lockForUpdate()->get();
        $reservation = $rows->first(fn ($row) => in_array($unit->serial_no, (array) data_get($row->reservation_snapshot, 'serial_nos', []), true)
            || in_array((int) data_get($row->reservation_snapshot, 'mfg_receipt_id'), array_map('intval', $receiptIds), true));
        if (!$reservation) {
            if ($rows->isNotEmpty()) $this->fail('unit_reservation_source_missing', '编号 '.$unit->serial_no.' 的预留没有保存对应入库来源，请先核对该笔库存备货，其他设备预留保持不变。');
            return;
        }
        if ($reservation->reservation_status === 'converted_to_shipment') $this->fail('unit_shipment_mapping_missing', '编号 '.$unit->serial_no.' 在按数量待发记录中未保存逐台分配，请先在发货单撤回这笔安排，再修改此编号。');
        $snapshot = (array) $reservation->reservation_snapshot;
        if ((float) $reservation->reserved_qty > 1.00000001) {
            $fragment = $reservation->replicate();
            $fragment->fill(['reserved_qty' => 1, 'idempotency_key' => 'order-change-unit:'.$order->id.':'.$unit->id.':'.$reservation->id,
                'reservation_snapshot' => array_replace($snapshot, ['serial_nos' => [$unit->serial_no], 'selected_work_order_unit_id' => (int) $unit->id])]);
            $fragment->save();
            $reservation->update(['reserved_qty' => round((float) $reservation->reserved_qty - 1, 8),
                'reservation_snapshot' => array_replace($snapshot, ['serial_nos' => array_values(array_diff((array) ($snapshot['serial_nos'] ?? []), [$unit->serial_no]))])]);
            $reservation = $fragment;
        }
        app(\App\Services\Erp\InventoryReservationService::class)->releaseForSalesOrder($order, '订单减少指定编号 '.$unit->serial_no,
            [(int) $line->id], [(int) $reservation->id]);
        if ($unit->inventory_serial_id) \App\Models\Erp\InventorySerial::whereKey($unit->inventory_serial_id)->where('serial_status', '!=', 'repair')
            ->update(['serial_status' => 'available', 'reserved_at' => null]);
    }

    /** 订单工单的生产需求已作废（订单取消、短交或变更）却还没转备货的，入库前补转；返回是否转了。调用方须已锁工单。 */
    public function convertIfDemandGone(MfgWorkOrder $wo, ?object $actor, ?array $unitIds = null): bool
    {
        if ($wo->source_type !== 'sales_order') return false;
        $ids = $unitIds ?? MfgWorkOrderUnit::where('work_order_id', $wo->id)->whereNotIn('status', ['cancelled', 'scrapped'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        CancellationProductionService::assertProductionAllowed((int) $wo->id, $ids);
        $rows = \App\Models\Erp\CancellationProductionDisposition::where('work_order_id', $wo->id)->whereIn('work_order_unit_id', $ids)->get();
        if ($rows->contains(fn ($row) => $row->status !== 'stock')) $this->fail('cancellation_pending', '本次编号尚未明确继续备货，不能按原订单直接入库。');
        $normal = array_diff($ids, $rows->pluck('work_order_unit_id')->map(fn ($id) => (int) $id)->all());
        if (!$normal && $ids) return false;
        $alive = $wo->sales_fulfillment_id && $wo->sales_order_id
            && SalesOrderFulfillment::whereKey($wo->sales_fulfillment_id)->where('demand_status', 'confirmed')->exists()
            && SalesOrder::whereKey($wo->sales_order_id)->where('order_status', 'confirmed')->whereNull('short_closed_at')->exists();
        if (!$alive) $this->fail('unit_demand_gone', '本次仍属原订单的编号需求已失效，请接单人先为这些编号选择去向；不能把整张工单一起转备货。');
        return false;
    }

    /**
     * 订单工单确认报废后，订单还差的设备自动补一张工单（沿用原工单的 BOM、定制资料和图纸）。
     * 差多少 = 订单这一行要生产的数量 − 各张工单还能交出来的设备（计划数 − 已报废 − 已取消）。调用方须已锁原工单。
     */
    public function createScrapReplacement(MfgWorkOrder $wo, object $actor): ?MfgWorkOrder
    {
        if ($wo->source_type !== 'sales_order' || ! $wo->sales_fulfillment_id || ! $wo->sales_order_id) return null;
        $order = SalesOrder::query()->whereKey($wo->sales_order_id)->where('order_status', 'confirmed')->whereNull('short_closed_at')->lockForUpdate()->first();
        $fulfillment = SalesOrderFulfillment::query()->whereKey($wo->sales_fulfillment_id)->where('demand_status', 'confirmed')
            ->where('fulfillment_type', 'production')->lockForUpdate()->first();
        if (! $order || ! $fulfillment) return null;
        $siblings = MfgWorkOrder::query()->where('sales_fulfillment_id', $fulfillment->id)->where('status', '!=', 'cancelled')->lockForUpdate()->get();
        $available = $siblings->sum(fn ($sibling) => $sibling->units()->exists()
            ? count(CancellationProductionService::salesDemandUnitIds((int) $sibling->id)) : (float) $sibling->planned_qty);
        $required = (float) ($fulfillment->item_base_qty ?: $fulfillment->fulfillment_qty);
        $gap = round($required - $available, 4);
        if ($gap <= 0.00001) return null;
        $item = Item::query()->with('unit')->find($wo->item_id);
        if (! $item) return null;
        $qty = (float) ceil($gap);
        $child = $this->newWorkOrder([
            'source_type' => 'sales_order', 'sales_order_id' => $wo->sales_order_id, 'sales_order_no' => $wo->sales_order_no,
            'sales_order_line_id' => $wo->sales_order_line_id, 'sales_order_line_no' => $wo->sales_order_line_no, 'sales_fulfillment_id' => $fulfillment->id,
            'customer_name' => $wo->customer_name, 'product_id' => $wo->product_id, 'product_name' => $wo->product_name,
            'sku_id' => $wo->sku_id, 'sku_code' => $wo->sku_code, 'sku_name' => $wo->sku_name,
            'configuration_snapshot' => $wo->configuration_snapshot, 'special_requirement' => $wo->special_requirement,
            'is_urgent' => (bool) $wo->is_urgent, 'priority' => (int) $wo->priority, 'required_date' => $wo->required_date, 'warehouse_id' => $wo->warehouse_id,
            'owner_legacy_id' => $wo->owner_legacy_id, 'owner_name' => $wo->owner_name,
            'planned_start_date' => now()->toDateString(),
            'planned_finish_date' => $wo->planned_finish_date && $wo->planned_finish_date->gte(now()->startOfDay()) ? $wo->planned_finish_date->toDateString() : now()->toDateString(),
            'remark' => "补做工单 {$wo->work_order_no} 报废的设备",
        ], $item, $qty, $actor);
        $child->update(['bom_id' => $wo->bom_id, 'bom_snapshot' => $wo->bom_snapshot,
            'routing_id' => $wo->routing_id, 'routing_no' => $wo->routing_no, 'routing_name' => $wo->routing_name,
            'routing_version' => $wo->routing_version, 'routing_snapshot' => $wo->routing_snapshot]);
        // 定制产品：技术资料和图纸跟着原工单走，不用技术重新处理。
        $tech = MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->first();
        if ($tech) $tech->replicate()->fill(['work_order_id' => $child->id])->save();
        $drawingIds = [];
        foreach (\App\Models\Erp\MfgDrawing::query()->where('work_order_id', $wo->id)->where('status', 'active')->orderBy('id')->get() as $drawing) {
            $copy = $drawing->replicate()->fill(['work_order_id' => $child->id, 'replaced_drawing_id' => null]);
            $copy->save();
            $drawingIds[$drawing->id] = $copy->id;
        }
        app(\App\Services\Erp\TechnicalDrawingSourceService::class)->copyWorkOrder($wo, $child, $drawingIds, $actor);
        $child = $child->fresh();
        try {
            DB::transaction(fn () => $this->applyPlan($child, $item, $wo->bom_id, $wo->routing_id, true,
                allowAnyActiveRouting: (bool) $tech || self::isStandaloneCustomSnapshot($wo)));
        } catch (WorkOrderDomainException $e) {
            $child->refresh();
            if ($tech || data_get($wo->bom_snapshot, 'custom') || $item->isPurchaseFulfilledItem()
                || SalesProductionBomService::hasConfirmedAdjustments($wo->bom_snapshot)) $child->update(['block_reason' => $e->getMessage()]);
            else $this->applyPlan($child, $item, null, null);
        }
        $num = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
        $this->log($child, 'created', null, 'planned', "工单 {$wo->work_order_no} 有设备报废，订单 {$wo->sales_order_no} 还差 {$num} 台设备，自动补做", $actor, ['replaces_work_order_id' => $wo->id]);
        $blocked = $child->block_reason;
        if (! $blocked) {
            try {
                $child = $this->doRelease($child, $actor, true);
            } catch (WorkOrderDomainException $e) {
                $blocked = $e->getMessage();
                $child->update(['block_reason' => $blocked]);
            }
        }
        $this->log($wo, 'scrap_replaced', $wo->status, $wo->status, "订单还差 {$num} 台设备，已自动开补做工单 {$child->work_order_no}"
            .($blocked ? '，停在计划等处理：'.$blocked : '，已下达车间'), $actor, ['replacement_work_order_id' => $child->id]);
        return $blocked ? $this->syncAlert($child, $actor) : $child;
    }

    /** 订单有已开工工单时，订单修改要走审核。 */
    public function salesOrderHasStartedWork(int $orderId): bool
    {
        return MfgWorkOrder::query()->where('sales_order_id', $orderId)->whereNotNull('started_at')->where('status', '!=', 'cancelled')->exists();
    }

    /**
     * 每台都已入库或报废，且没有未了结的物料事项，工单就完工：
     * 有待审核的退料、已发出未签收或被拒收的配料单时先不完工；有报废设备且领过料时，要主管确认报废设备已处理（申请拆回或确认无可回收）。
     * 仓库已配好还没发出的配料单在完工时自动取消（没扣库存）。
     */
    public function refreshCompletion(MfgWorkOrder $wo, ?object $actor): void
    {
        if (CancellationProductionService::pending((int) $wo->id)) return;
        if (! in_array($wo->status, ['released', 'in_progress', 'paused'], true)) return;
        $units = MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->lockForUpdate()->pluck('status')->countBy();
        if ($units->isEmpty() || $units->keys()->diff(['stored', 'scrapped', 'cancelled'])->isNotEmpty()) return;
        $before = $wo->status;
        foreach (\App\Models\Erp\MfgMaterialDelivery::query()->where('work_order_id', $wo->id)->where('status', 'prepared')->lockForUpdate()->get() as $delivery) {
            $delivery->update(['status' => 'cancelled', 'closed_by_name' => '系统', 'closed_at' => now(), 'close_remark' => '全部台号已办结，未发出的配料单自动取消']);
            $this->log($wo, 'material_delivery_cancelled', $wo->status, $wo->status, "全部台号已办结，配料单 {$delivery->delivery_no} 未发出，自动取消", $actor, ['delivery_id' => $delivery->id]);
        }
        // 全单已无在制设备，报废等路径遗留的计时也必须在完工事务中结束。
        $sessions = MfgLaborSession::query()->where('work_order_id', $wo->id)->where('status', 'active')->lockForUpdate()->get();
        foreach ($sessions as $session) {
            MfgTaskStateService::closeSession($session, 'completed');
        }
        if ($sessions->isNotEmpty()) $this->log($wo, 'terminal_sessions_closed', $before, $before, '全部台号已办结，关闭遗留计时', $actor, ['session_ids' => $sessions->pluck('id')->all()]);
        if ($this->completionBlockers($wo, $units->all())) return;
        // 报废也是实际生产结果，不能被取消状态从损耗与绩效台账中过滤掉。
        if ((int) ($units['cancelled'] ?? 0) === $units->sum()) {
            $wo->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => '本工单全部编号已分别取消',
                'pause_reason' => null, 'paused_at' => null, 'business_version' => (int) $wo->business_version + 1]);
            $this->log($wo, 'cancelled', $before, 'cancelled', '全部台号已取消，配料、计时及物料事项已办结', $actor);
            $this->syncAlert($wo, $actor);
            return;
        }
        $wo->update(['status' => 'completed', 'completed_at' => now(), 'pause_reason' => null, 'paused_at' => null, 'business_version' => (int) $wo->business_version + 1]);
        $this->log($wo, 'completed', $before, 'completed', '每台都已入库或报废，工单完工（入库 '.(int) ($units['stored'] ?? 0).' 台，报废 '.(int) ($units['scrapped'] ?? 0).' 台）', $actor);
        $this->syncAlert($wo, $actor);
    }

    /**
     * 所有设备都已入库/报废后仍挡住完工的物料事项（空 = 可以完工）。$units 为各状态设备数，不传则现查。
     * @return array<int, array{type:string, text:string}>
     */
    public function completionBlockers(MfgWorkOrder $wo, ?array $units = null): array
    {
        $units ??= MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->pluck('status')->countBy()->all();
        $out = [];
        if ($pending = (int) ($units['pending_receipt'] ?? 0)) $out[] = ['type' => 'receipt_confirmation', 'text' => '待仓库确认 '.$pending.' 台'];
        $lock = DB::transactionLevel() > 0;
        $returns = \App\Models\Erp\MfgMaterialReturn::query()->where('work_order_id', $wo->id)->where('status', 'pending')->when($lock, fn ($q) => $q->lockForUpdate())->pluck('return_no')->all();
        if ($returns) $out[] = ['type' => 'material_return', 'text' => '退料单 '.implode('、', $returns).' 待库管审核'];
        $deliveries = \App\Models\Erp\MfgMaterialDelivery::query()->where('work_order_id', $wo->id)->whereIn('status', ['dispatched', 'rejected'])->when($lock, fn ($q) => $q->lockForUpdate())->pluck('delivery_no')->all();
        if ($deliveries) $out[] = ['type' => 'material_delivery', 'text' => '配料单 '.implode('、', $deliveries).' 已发出未签收或被拒收，请签收或由库管收回'];
        if ($unbound = count(app(UnitComponentService::class)->unbound($wo)))
            $out[] = ['type' => 'unbound_components', 'text' => '还有 '.$unbound.' 个已领序列号部件未绑定或退回'];
        if ($units && ! array_diff(array_keys($units), ['stored', 'scrapped', 'cancelled'])
            && MfgLaborSession::query()->where('work_order_id', $wo->id)->where('status', 'active')->exists())
            $out[] = ['type' => 'labor_session', 'text' => '还有未关闭的计时会话，结案前须停表'];
        if ($this->scrapSettlementPending($wo, $units)) $out[] = ['type' => 'scrap_settlement', 'text' => (int) ($units['scrapped'] ?? 0).' 台报废，报废设备上的料还没处理：可退料“报废设备拆回”，或确认无可回收后结束工单'];
        return $out;
    }

    /** 报废设备待处理：有报废设备、工单领过料、还没确认报废设备已处理。 */
    public function scrapSettlementPending(MfgWorkOrder $wo, array $units): bool
    {
        if ((int) ($units['scrapped'] ?? 0) <= 0) return false;
        $hasInput = MfgMaterialIssue::query()->effective()->where('work_order_id', $wo->id)->exists()
            || MfgCuttingBatch::query()->where('work_order_id', $wo->id)->where(fn ($q) => $q->where('status', 'settled')->orWhere('net_cost_amount', '>', 0))->exists()
            || \App\Models\Erp\MfgCuttingAllocation::query()->where('work_order_id', $wo->id)->exists()
            || \App\Models\Erp\MfgCuttingRunAllocation::query()->where('work_order_id', $wo->id)->exists();
        if (! $hasInput) return false;
        $settled = MfgWorkOrderLog::query()->where('work_order_id', $wo->id)->where('action', 'scrap_settled')->orderByDesc('id')->first();
        if (! $settled) return true;
        // 确认之后又有拆回申请被驳回或撤回：之前的确认作废，留出更正重提的窗口。
        return \App\Models\Erp\MfgMaterialReturn::query()->where('work_order_id', $wo->id)->where('return_type', 'scrapped')
            ->whereIn('status', ['rejected', 'cancelled'])->where('reviewed_at', '>=', $settled->created_at)->exists();
    }

    /** 能否点“确认报废设备已处理”：有待处理的报废设备，且没有待审核的拆回申请（审完才知道料回没回来）。 */
    public function canSettleScrap(MfgWorkOrder $wo, array $units): bool
    {
        return $this->scrapSettlementPending($wo, $units) && ! \App\Models\Erp\MfgMaterialReturn::query()->where('work_order_id', $wo->id)
            ->where('return_type', 'scrapped')->where('status', 'pending')->exists();
    }

    /** 主管确认报废设备已处理（已申请拆回，或确认无可回收），然后按规则完工。 */
    public function settleScrap(int $id, ?string $remark, object $actor): MfgWorkOrder
    {
        return DB::transaction(function () use ($id, $remark, $actor) {
            $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($id);
            if (! in_array($wo->status, ['released', 'in_progress', 'paused'], true)) $this->fail('status_invalid', '工单不在生产中。');
            $units = MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->lockForUpdate()->pluck('status')->countBy()->all();
            if (array_diff(array_keys($units), ['stored', 'scrapped', 'cancelled'])) $this->fail('units_open', '还有设备在生产中，等所有设备入库或报废后再处理报废设备。');
            if (! $this->scrapSettlementPending($wo, $units)) $this->fail('nothing_to_settle', '没有待处理的报废设备。');
            if (! $this->canSettleScrap($wo, $units)) $this->fail('scrap_return_pending', '报废设备拆回申请还在等库管审核，审核通过（或驳回后不再重提）再确认。');
            $recovered = \App\Models\Erp\MfgMaterialReturn::query()->where('work_order_id', $wo->id)->where('return_type', 'scrapped')->where('status', 'approved')->pluck('return_no')->all();
            $this->log($wo, 'scrap_settled', $wo->status, $wo->status, '确认报废设备已处理'.($recovered ? '（拆回退料 '.implode('、', $recovered).'）' : '（无可回收）').($remark ? '：'.mb_substr(trim($remark), 0, 300) : ''), $actor);
            $this->refreshCompletion($wo, $actor);
            return $wo->fresh();
        }, 5);
    }

    /** 技术选路线：调用方已锁工单和技术待办，不触碰 BOM 主档及本单用料依据。 */
    public function applyTechRouting(MfgWorkOrder $wo, int $routingId, object $actor): void
    {
        if ($wo->status !== 'planned') $this->fail('status_invalid', '只有“计划”状态的工单可以选择定制工艺路线。');
        CancellationProductionService::assertProductionAllowed((int) $wo->id);
        $bomId = $wo->bom_id;
        $bomSnapshot = $wo->bom_snapshot;
        $this->applyPlan($wo, Item::query()->findOrFail($wo->item_id), $bomId, $routingId, true, allowAnyActiveRouting: true);
        $wo->update(['bom_id' => $bomId, 'bom_snapshot' => $bomSnapshot,
            'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $this->actorId($actor)]);
        $this->syncAlert($wo, $actor);
    }

    /** 定制技术下发车间：用定制 BOM 快照重算用料，再下达生成序列号。调用方已锁工单。 */
    public function releaseCustom(MfgWorkOrder $wo, array $bomSnapshot, object $actor): void
    {
        if ($wo->status !== 'planned') $this->fail('status_invalid', '只有“计划”状态的工单可以下发车间。');
        $routingVersion = (int) $wo->routing_version;
        $allowAnyActiveRouting = self::isStandaloneCustomSnapshot($wo, $bomSnapshot) || ! empty($bomSnapshot['custom']);
        $wo->update(['bom_snapshot' => $bomSnapshot]);
        $this->applyPlan($wo, Item::query()->findOrFail($wo->item_id), $wo->bom_id, $wo->routing_id, true, false, null, $allowAnyActiveRouting);
        if ((int) $wo->routing_version !== $routingVersion)
            $this->fail('routing_changed', '工艺路线版本已变化，请重新保存工艺路线并确认定制 BOM 后下发。');
        if ($wo->block_reason) $this->fail('release_blocked', '不能下发：'.$wo->block_reason);
        $this->doRelease($wo, $actor);
    }

    private function doCancel(MfgWorkOrder $wo, string $reason, ?object $actor, bool $includeDescendants = true): MfgWorkOrder
    {
        if (! in_array($wo->status, self::OPEN, true) || app(OrderChangeLaborService::class)->hasActualWork([(int) $wo->id])) $this->fail('status_invalid', '工单已有实际工时或已结束，请办理生产处置。');
        $cuttingOrders = [(int) $wo->id];
        $pending = $includeDescendants ? $cuttingOrders : [];
        while ($pending) {
            $children = MfgWorkOrderLink::query()->whereIn('parent_work_order_id', $pending)->where('qty', '>', 0)
                ->whereIn('child_work_order_id', MfgWorkOrder::where('source_type', '!=', 'stock')->whereNotIn('status', ['closed', 'cancelled'])->select('id'))
                ->lockForUpdate()->pluck('child_work_order_id')->map(fn ($id) => (int) $id)->all();
            $pending = array_values(array_diff($children, $cuttingOrders));
            $cuttingOrders = array_values(array_unique(array_merge($cuttingOrders, $pending)));
        }
        if ($includeDescendants) do {
            $shared = MfgWorkOrderLink::whereIn('child_work_order_id', array_diff($cuttingOrders, [(int) $wo->id]))->where('qty', '>', 0)
                ->whereNotIn('parent_work_order_id', $cuttingOrders)->whereIn('parent_work_order_id', MfgWorkOrder::where('status', '!=', 'cancelled')->select('id'))
                ->lockForUpdate()->pluck('child_work_order_id')->map(fn ($id) => (int) $id)->all();
            $beforeIds = $cuttingOrders; $cuttingOrders = array_values(array_diff($cuttingOrders, $shared));
        } while ($beforeIds !== $cuttingOrders);
        if (app(OrderChangeLaborService::class)->hasActualWork($cuttingOrders)) $this->fail('started', '本工单或关联子工单已有实际工时，请按原订单办理生产处置。');
        if (MfgCuttingBatch::query()->whereIn('work_order_id', $cuttingOrders)->lockForUpdate()->first(['id'])
            || \App\Models\Erp\MfgCuttingAllocation::query()->whereIn('work_order_id', $cuttingOrders)->lockForUpdate()->first(['id'])
            || \App\Models\Erp\MfgCuttingRunAllocation::query()->whereIn('work_order_id', $cuttingOrders)->lockForUpdate()->first(['id']))
            $this->fail('cutting_already_issued', '本工单或关联半成品已有开料投入，不能直接取消。请保留原料、余料和半成品去向后再办理业务调整。');
        $delivery = \App\Models\Erp\MfgMaterialDelivery::query()->whereIn('work_order_id', $cuttingOrders)->whereIn('status', ['dispatched', 'rejected'])->lockForUpdate()->first();
        if ($delivery) $this->fail('material_delivery_open', "配料单 {$delivery->delivery_no} 已发出未签收或被拒收，请库管先收回入库，再取消工单；已签收的料请走退料并审核入库。");
        // 收错料的可以先全部退料，已领数量清零、没有待审核的退料申请后才能取消。
        if (MfgWorkOrderMaterial::query()->whereIn('work_order_id', $cuttingOrders)->where('issued_qty', '>', 0)->lockForUpdate()->first(['id'])
            || MfgMaterialReturn::query()->whereIn('work_order_id', $cuttingOrders)->where('status', 'pending')->lockForUpdate()->first(['id']))
            $this->fail('material_already_issued', '本工单或关联半成品已有真实领料（或待审核的退料），不能直接取消并遗留材料成本；领错的料请先退料并审核入库。');
        if ($includeDescendants) {
            foreach (MfgWorkOrder::whereIn('id', array_diff($cuttingOrders, [(int) $wo->id]))->whereIn('status', self::OPEN)->orderByDesc('id')->lockForUpdate()->get() as $child) {
                if (MfgWorkOrderLink::where('child_work_order_id', $child->id)->whereNotIn('parent_work_order_id', $cuttingOrders)
                    ->whereIn('parent_work_order_id', MfgWorkOrder::where('status', '!=', 'cancelled')->select('id'))->exists()) continue;
                $this->doCancel($child, $reason, $actor, false);
            }
        }
        $before = $wo->status;
        foreach (\App\Models\Erp\MfgMaterialDelivery::query()->where('work_order_id', $wo->id)->where('status', 'prepared')->lockForUpdate()->get() as $delivery) {
            $delivery->update(['status' => 'cancelled', 'closed_by_name' => $actor ? $this->actorName($actor) : '系统', 'closed_at' => now(), 'close_remark' => '工单取消，未发出的配料单自动取消']);
            $this->log($wo, 'material_delivery_cancelled', $wo->status, $wo->status, "工单取消，配料单 {$delivery->delivery_no} 未发出，自动取消", $actor, ['delivery_id' => $delivery->id]);
        }
        $wo->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_at' => now(), 'pause_reason' => null, 'paused_at' => null,
            'business_version' => (int) $wo->business_version + 1, 'updated_by_legacy_id' => $actor ? $this->actorId($actor) : null]);
        MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->whereIn('status', ['waiting'])->update(['status' => 'cancelled']);
        $this->log($wo, 'cancelled', $before, 'cancelled', '取消工单：'.$reason, $actor);
        return $this->syncAlert($wo, $actor);
    }

    private function doRelease(MfgWorkOrder $wo, object $actor, bool $automatic = false, ?string $releaseText = null): MfgWorkOrder
    {
        // 计划子单允许撤下旧图；补路线后手动下达或系统自动重试时，也不能留下无图的车间任务。
        if ($wo->source_type === 'work_order' && ! $wo->rework_of_work_order_id
            && ! \App\Models\Erp\MfgDrawing::where('work_order_id', $wo->id)->where('status', 'active')->lockForUpdate()->first(['id'])) {
            $this->fail('drawing_required', '下达半成品子工单请先上传对应的加工/焊接图纸。');
        }
        if ($this->bomExpansionIncomplete($wo))
            $this->fail('bom_expansion_incomplete', '不能下达：虚拟件用料尚未完整展开，请补齐资料后在“调整工单”中选择 BOM 并保存，重新规划用料。');
        if ($wo->bom_id !== null && ! $this->plans->isBomEligible((int) $wo->bom_id, (int) $wo->item_id))
            $this->fail('release_blocked', '不能下达：所选 BOM 已失效或不是这个产品的 BOM，请调整工单明确选择有效的 BOM。');
        if ($wo->source_type === 'sales_order' && data_get($wo->bom_snapshot, 'custom')
            && ! collect(data_get($wo->routing_snapshot, 'operations', []))->contains(fn ($op) => ($op['execution_context'] ?? null) === 'shipment'))
            $this->fail('shipment_routing_required', self::CUSTOM_SALES_ROUTING_REQUIRED);
        [$serials, $range] = $this->generateUnits($wo);
        $wo->update(['status' => 'released', 'released_at' => now(), 'released_by_legacy_id' => $this->actorId($actor),
            'block_reason' => null, 'business_version' => (int) $wo->business_version + 1]);
        $this->log($wo, 'released', 'planned', 'released', ($releaseText ?? ($automatic ? '自动下达' : '下达工单')).$range, $actor, ['serials' => $serials]);
        MfgTaskStateService::syncWorkStatus([(int) $wo->id]);
        return $this->syncAlert($wo, $actor);
    }

    /** 仅在最终状态确定后同步，避免 applyPlan 和紧接着的下达对同一张工单重复推送。 */
    private function syncAlert(MfgWorkOrder $wo, ?object $actor): MfgWorkOrder
    {
        $current = $wo->fresh();
        app(WorkOrderNotificationService::class)->syncWorkOrderAlert($current, $actor);
        return $current;
    }

    private function newWorkOrder(array $attributes, Item $item, float $qty, object $actor): MfgWorkOrder
    {
        if ($qty <= 0) $this->fail('qty_invalid', '工单数量必须大于 0。');
        $wo = MfgWorkOrder::create($attributes + [
            'work_order_no' => $attributes['work_order_no'] ?? $this->numbers->next('work_order', 'WO'),
            'item_id' => $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name,
            'unit_name' => $item->unit?->unit_name, 'planned_qty' => $qty,
            'warehouse_id' => $attributes['warehouse_id'] ?? $item->default_warehouse_id,
            'status' => 'planned', 'cost_status' => 'open', 'business_version' => 1,
            'created_by_legacy_id' => $this->actorId($actor), 'created_by_name' => $this->actorName($actor),
            'updated_by_legacy_id' => $this->actorId($actor),
        ]);
        // 开单时记下订单备注、地址等，之后销售改了车间能看出来。
        // 子工单关联在建单后才写入，需等 link 落库再沿父单读取销售行，避免把行备注冻结为空。
        if ($wo->source_type !== 'work_order' || $wo->rework_of_work_order_id) app(OrderBrief::class)->captureForWorkOrder($wo);
        return $wo->fresh();
    }

    /** 写入 BOM/路线快照、工序、用料；已下达工单换版本时只重建工序和用料，序列号不变。 */
    private function applyPlan(MfgWorkOrder $wo, Item $item, ?int $bomId, ?int $routingId, bool $replace = false, bool $refreshBom = false, ?array $confirmedPlan = null, bool $allowAnyActiveRouting = false): void
    {
        $bomSnapshot = null;
        if ($replace && ! $refreshBom && (int) $bomId === (int) $wo->bom_id) {
            if ($this->bomExpansionIncomplete($wo))
                $this->fail('bom_expansion_incomplete', '虚拟件用料尚未完整展开，请补齐资料后在“调整工单”中选择 BOM 并保存，重新规划用料；不能沿用原快照下达。');
            $snapshot = $wo->bom_snapshot;
            // 空明细或缺用量不能被转成零需求后覆盖原工单用料。
            $validSnapshot = $this->validBomSnapshot($wo, $snapshot);
            if ($validSnapshot) {
                $bomSnapshot = $snapshot;
            } elseif (($wo->status !== 'planned' && $wo->bom_id !== null) || $snapshot !== null) {
                $this->fail('bom_snapshot_missing', '工单的 BOM 快照不完整，不能重新计算用料，请先核实原工单资料。');
            }
        }
        $allowAnyActiveRouting = $allowAnyActiveRouting || self::isStandaloneCustomSnapshot($wo, $bomSnapshot)
            || ! empty($bomSnapshot['custom']);
        if ($routingId && ! $allowAnyActiveRouting) {
            $allowAnyActiveRouting = $wo->source_type === 'work_order' || ($wo->source_type === 'stock'
                && ((int) $wo->routing_id === $routingId || $this->plans->allowStockRouting($item, $wo->product_id, $wo->sku_id)));
        }
        // 已下达的无 BOM 工单换路线不能静默套入后来创建的标准版本。
        $keepEmpty = $replace && ($wo->status !== 'planned' || $allowAnyActiveRouting)
            && $bomId === null && $wo->bom_id === null && $wo->bom_snapshot === null;
        // 同次销售确认沿用锁内生成的路线和用料，不能在建工单时再次匹配主档。
        $plan = $confirmedPlan ?? $this->plans->build($item, $wo->product_id, $wo->sku_id, $wo->configuration_snapshot, (float) $wo->planned_qty,
            $bomId, $routingId, $bomSnapshot, null, $allowAnyActiveRouting, $keepEmpty, standardOnly: $wo->source_type === 'sales_order');
        if (! empty($plan['bom_selection_error'])) $this->fail('bom_unavailable', $plan['bom_selection_error']);
        if ($routingId && in_array($wo->source_type, ['stock', 'work_order'], true)
            && (! $plan['routing'] || ! collect($plan['operations'])->contains('execution_context', 'production'))) {
            $this->fail('routing_invalid', '请选择生效且包含车间工序的可用工艺路线。');
        }
        if ($replace) {
            MfgWorkOrderMaterial::query()->where('work_order_id', $wo->id)->delete();
            MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->delete();
        }
        $bom = $plan['bom'];
        $routing = $plan['routing'];
        if ($wo->source_type === 'sales_order' && ! empty($bom['custom'])
            && ! collect($plan['operations'])->contains(fn ($op) => ($op['execution_context'] ?? null) === 'shipment'))
            $plan['block_reasons'][] = self::CUSTOM_SALES_ROUTING_REQUIRED;
        if ($item->serialTrackingMode() !== 'none' && ! preg_match(SerialNumberService::PREFIX_PATTERN, (string) $item->serial_number_prefix))
            $plan['block_reasons'][] = '产品启用了序列号追溯但未维护序列号前缀，请先在物料资料里填写';
        // 车间按一台台设备报工：数量必须是整数，一张工单最多 1000 台设备，否则下达后没设备可做。
        $qty = (float) $wo->planned_qty;
        if (collect($plan['operations'])->contains(fn ($op) => ($op['execution_context'] ?? null) === 'production')) {
            if (abs($qty - round($qty)) > 0.00001) $plan['block_reasons'][] = '车间按一台台设备报工，工单数量必须是整数，请调整数量';
            elseif ($qty > self::UNIT_LIMIT) $plan['block_reasons'][] = '一张工单最多 '.self::UNIT_LIMIT.' 台设备，请拆成几张工单';
        }
        // 整套提成冻结：子工单工序计酬一律回到这张工单的 performance_plan 按位置路径查（见 PerformancePlanRateService）。
        $planBomId = (int) ($bom['id'] ?? 0);
        $planBom = $planBomId ? \App\Models\Erp\Bom::query()->find($planBomId) : null;
        if ($planBom) $bom['bom_type'] = $planBom->bom_type;
        // 按比例拆分的各行来自同一个位置及同一类规则，来源随 BOM 一起冻结，避免历史工单回查今天的分类。
        foreach ($plan['materials'] as $material) {
            $index = $material['source_line_index'] ?? null;
            if (isset($bom['items'][$index])) {
                $bom['items'][$index]['operation_assignment_source'] = $material['operation_assignment_source'] ?? null;
            }
        }
        $bom = app(\App\Services\Erp\TechnicalDrawingSourceService::class)->freezeForWorkOrder($wo, $bom, ! $replace || $refreshBom || $planBomId !== (int) $wo->bom_id);
        $wo->update([
            'bom_id' => ! empty($bom['standalone_custom']) ? null : ($bom['id'] ?? $bomId), 'bom_no' => $bom['bom_no'] ?? null, 'bom_version' => isset($bom['version']) ? (string) $bom['version'] : null,
            'bom_snapshot' => $bom, 'routing_id' => $routing['routing_id'] ?? $routingId, 'routing_no' => $routing['routing_no'] ?? null,
            'routing_name' => $routing['routing_name'] ?? null, 'routing_version' => $routing['version'] ?? null,
            'routing_snapshot' => $routing,
            'performance_plan' => $planBom || $plan['operations']
                ? app(\App\Services\Erp\BomPositionPerformanceService::class)->freezePlan($planBom, $plan['operations']) : null,
            'block_reason' => $plan['block_reasons'] ? mb_substr(implode('；', $plan['block_reasons']), 0, 500) : null,
        ]);
        $opIds = [];
        foreach ($plan['operations'] as $op) {
            $opIds[$op['key']] = MfgWorkOrderOperation::create([
                'work_order_id' => $wo->id, 'routing_operation_id' => $op['routing_operation_id'], 'operation_id' => $op['operation_id'],
                'sequence' => $op['sequence'], 'operation_no' => $op['operation_no'], 'operation_name' => $op['operation_name'] ?: '工序',
                'execution_context' => $op['execution_context'], 'production_stage_id' => $op['production_stage_id'], 'stage_name' => $op['stage_name'],
                'work_mode' => $op['work_mode'], 'output_mode' => $op['output_mode'], 'quality_mode' => $op['quality_mode'],
                'is_key_operation' => $op['is_key_operation'], 'setup_standard_minutes' => $op['setup_standard_minutes'] ?? null,
                'unit_standard_minutes' => $op['unit_standard_minutes'] ?? null, 'performance_rate' => $op['performance_rate'] ?? null,
                'pricing_mode' => $op['pricing_mode'] ?? 'sales_ratio', 'fixed_unit_price' => $op['fixed_unit_price'] ?? null,
                'packaging_scheme_name' => $op['packaging_scheme_name'], 'status' => 'pending',
            ])->id;
        }
        foreach ($plan['materials'] as $m) {
            // 规划结果还含分料来源和展开行号，不能作为工单用料表字段写入。
            MfgWorkOrderMaterial::create(collect($m)->only([
                'bom_item_id', 'position_path', 'component_item_id', 'component_item_code', 'component_item_name', 'unit_name',
                'unit_qty', 'loss_rate', 'fixed_qty', 'qty_ratio', 'required_qty', 'issued_qty', 'supply_mode',
                'participates_in_kitting', 'cutting_mode', 'remark',
            ])->all() + [
                'work_order_id' => $wo->id, 'work_order_operation_id' => $opIds[$m['operation_key']] ?? null,
            ]);
        }
        // 换路线复用已分配的 SN 并挂到新首道。
        if ($replace && ! $wo->started_at) {
            MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->where('status', 'waiting')
                ->update(['current_operation_id' => $this->firstProductionOperationId($wo)]);
        }
    }

    private function bomExpansionIncomplete(MfgWorkOrder $wo): bool
    {
        $complete = data_get($wo->bom_snapshot, 'phantom_expansion_complete');
        // 旧版失败快照没有完整标记，但会保留虚拟件阻断原因；不能让重下达抹掉该证据。
        return $complete === false || ($complete === null && str_contains((string) $wo->block_reason, '虚拟件'));
    }

    public static function isStandaloneCustomSnapshot(MfgWorkOrder $wo, mixed $snapshot = null): bool
    {
        $snapshot ??= $wo->bom_snapshot;
        return $wo->bom_id === null && is_array($snapshot) && ($snapshot['custom'] ?? false) === true
            && ($snapshot['standalone_custom'] ?? false) === true && is_array($snapshot['items'] ?? null) && ! empty($snapshot['items']);
    }

    private function validBomSnapshot(MfgWorkOrder $wo, mixed $snapshot): bool
    {
        if (! is_array($snapshot) || ! is_array($snapshot['items'] ?? null) || ! $snapshot['items']) return false;
        if (! self::isStandaloneCustomSnapshot($wo, $snapshot)
            && (! $wo->bom_id || (int) ($snapshot['id'] ?? 0) !== (int) $wo->bom_id)) return false;
        foreach ($snapshot['items'] as $line) {
            if (! is_array($line)) return false;
            $qty = data_get($line, 'cutting_quantity_snapshot.theoretical_qty') ?? ($line['qty'] ?? null);
            if ((int) ($line['component_item_id'] ?? 0) <= 0 || ! is_numeric($qty) || (float) $qty < 0
                || ! is_numeric($line['loss_rate'] ?? 0) || (float) ($line['loss_rate'] ?? 0) < 0
                || ! is_numeric($line['fixed_qty'] ?? 0) || (float) ($line['fixed_qty'] ?? 0) < 0) return false;
        }
        return true;
    }

    /** 第 1 阶段下达的工单台没有记当前工序：未开工的统一放到第一道车间工序。 */
    public function placeWaitingUnits(): void
    {
        $woIds = MfgWorkOrderUnit::query()->where('status', 'waiting')->whereNull('current_operation_id')
            ->whereIn('work_order_id', MfgWorkOrder::query()->select('id')->whereIn('status', ['released', 'paused'])->whereNull('started_at'))
            ->distinct()->limit(200)->pluck('work_order_id');
        foreach (MfgWorkOrder::query()->whereIn('id', $woIds)->whereNull('started_at')->whereIn('status', ['released', 'paused'])->get() as $wo) {
            $first = $this->firstProductionOperationId($wo);
            if ($first) MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->where('status', 'waiting')->whereNull('current_operation_id')->update(['current_operation_id' => $first]);
        }
        if ($woIds->isNotEmpty()) MfgTaskStateService::syncWorkStatus($woIds->map(fn ($id) => (int) $id)->all());
    }

    private function firstProductionOperationId(MfgWorkOrder $wo): ?int
    {
        $id = MfgWorkOrderOperation::query()->where('work_order_id', $wo->id)->where('execution_context', 'production')->orderBy('sequence')->orderBy('id')->value('id');
        return $id ? (int) $id : null;
    }

    /**
     * 下达时按设备建立追溯：整数设备数才逐台跟踪。启用序列号追溯的物料直接生成正式序列号，之后不再改号；
     * 未启用追溯的只用设备号（工单号-001）区分第几台。
     * @return array{0: list<string>, 1: string} [本次正式序列号, 日志说明]
     */
    private function generateUnits(MfgWorkOrder $wo): array
    {
        $qty = (float) $wo->planned_qty;
        if (MfgWorkOrderUnit::query()->where('work_order_id', $wo->id)->exists()) return [[], ''];
        if (abs($qty - round($qty)) > 0.00001 || $qty > self::UNIT_LIMIT) return [[], ''];
        $count = (int) round($qty);
        $item = Item::query()->find($wo->item_id);
        $numbers = app(SerialNumberService::class);
        $tracked = $item && $item->serialTrackingMode() !== 'none';
        $serials = $tracked ? $numbers->next($item, $count) : [];
        $firstOp = $this->firstProductionOperationId($wo);
        $codes = [];
        for ($unit = 1; $unit <= $count; $unit++) {
            $codes[] = $code = $tracked ? $serials[$unit - 1] : $numbers->unitNo($wo, $unit);
            MfgWorkOrderUnit::create(['work_order_id' => $wo->id, 'unit_no' => $unit, 'serial_no' => $code,
                'status' => 'waiting', 'current_operation_id' => $firstOp, 'warehouse_id' => $wo->warehouse_id]);
        }
        $range = count($codes) > 1 ? $codes[0].' ~ '.end($codes) : ($codes[0] ?? '');
        return [$serials, $range === '' ? '' : ($tracked ? '，生成序列号 ' : '，生成设备号 ').$range];
    }

    private function specialRequirement($line): ?string
    {
        $parts = array_filter([
            $line->customization_description,
            ...BomOptionDisplay::requirementParts($line, BomOptionDisplay::forLine($line)['bom_option_items']),
            $line->remark,
        ], fn ($v) => filled($v));
        return $parts ? implode('；', array_unique($parts)) : null;
    }

    private function changeText(array $changes): string
    {
        $labels = ['owner_legacy_id' => null, 'owner_name' => '负责人', 'planned_start_date' => '计划开工', 'planned_finish_date' => '计划完工',
            'is_urgent' => '加急', 'priority' => '优先级', 'remark' => '备注', 'warehouse_id' => '入库仓库', 'bom_id' => '换 BOM', 'bom_snapshot' => '用料依据', 'routing_id' => '换工艺路线', 'planned_qty' => '数量'];
        $parts = [];
        foreach ($changes as $field => [$old, $new]) {
            if (! ($labels[$field] ?? null)) continue;
            if ($field === 'is_urgent') { $parts[] = $new ? '设为加急' : '取消加急'; continue; }
            if (in_array($field, ['bom_id', 'routing_id', 'warehouse_id'], true)) { $parts[] = $labels[$field]; continue; }
            $parts[] = $labels[$field].' '.($old === null || $old === '' ? '空' : $old).' → '.($new === null || $new === '' ? '空' : $new);
        }
        return $parts ? implode('，', $parts) : '更新信息';
    }

    private function locked(int $id, int $expectedVersion): MfgWorkOrder
    {
        return app(MfgLockContextService::class)->lockWorkOrder($id, $expectedVersion);
    }

    public function log(MfgWorkOrder $wo, string $action, ?string $before, ?string $after, string $content, ?object $actor, array $payload = [], ?int $unitId = null): void
    {
        app(MfgWorkOrderAuditService::class)->log($wo, $action, $before, $after, $content, $actor, $payload, $unitId);
    }

    private function actorId(object $actor): ?int { $id = (int) ($actor->legacy_id ?? $actor->id ?? 0); return $id ?: null; }
    private function actorName(object $actor): string { return (string) (($actor->nickname ?? null) ?: ($actor->username ?? null) ?: '系统'); }
    private function fail(string $code, string $message, int $status = 422): never { throw new WorkOrderDomainException($code, $message, $status); }
}
