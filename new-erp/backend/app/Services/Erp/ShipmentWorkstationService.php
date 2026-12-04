<?php

namespace App\Services\Erp;

use App\Models\Erp\InventorySerial;
use App\Models\Erp\ProductionOperationWorker;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 打包与发货工位服务（2026-12-01 重设计第 3 批）：
 * - 四工位查询（待拣配 / 待试水 / 待打包 / 待发运）；
 * - 仓管扫码拣配一步移待发区（pickAndStage）；
 * - 打包工位现场选设备/包装方案/合包并开始即接单计时（startPacking）；
 * - 独立发运台确认发运：解绑末道装车作业，确认发运时自动完成「发货」工序并记录负责人与同伴参与人（供提成分摊）。
 */
final class ShipmentWorkstationService
{
    public function __construct(
        private readonly ShipmentPackingApplicationService $packing,
        private readonly SalesShipmentApplicationService $shipments,
        private readonly ShipmentCommandService $commands,
    ) {}

    /** 四工位统一分页列表（默认每页 10 条）。 */
    public function workstations(string $station, array $filters, object $actor): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 10)));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $me = (int) $actor->legacy_id;

        $res = match ($station) {
            'pick' => $this->pickStation($keyword, $page, $perPage, $me),
            'water_test' => $this->waterTestStation($keyword, $page, $perPage, $me),
            'pack' => $this->packStation($keyword, $page, $perPage, $me),
            'dispatch' => $this->dispatchStation($keyword, $page, $perPage, $me),
            default => $this->fail('不支持的工位类型。'),
        };
        if (! empty($filters['include_counts'])) {
            $res['station_counts'] = $this->stationCounts($actor);
        }
        return $res;
    }

    /** 四工位实时待办计数（供小程序 Hub 与四工位页签徽标展示）。 */
    public function stationCounts(object $actor): array
    {
        return [
            'pick' => SalesShipmentLine::query()->current()
                ->where('line_status', 'pending_outbound')
                ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped']))
                ->count(),
            'water_test' => ShipmentPackingOperation::query()
                ->where('shipment_operation_type_snapshot', 'water_test')
                ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['prepared', 'partially_shipped', 'outbound_posted']))
                ->count(),
            'pack' => count($this->stationShipmentIds('pack')),
            'dispatch' => count($this->stationShipmentIds('dispatch')),
        ];
    }

    /** 四工位单据详情（F5 未开始 / F6 计时中）。 */
    public function workstationDetail(string $station, int $id, object $actor): array
    {
        $me = (int) $actor->legacy_id;
        return match ($station) {
            'pick' => $this->pickDetail($id, $me),
            'water_test' => $this->waterTestDetail($id, $me),
            'pack' => $this->packDetail($id, $me),
            'dispatch' => $this->dispatchDetail($id, $me),
            default => $this->fail('不支持的工位类型。'),
        };
    }

    /** 仓管扫码拣配并一步移至待发区：可选先锁 SN 加入发货单，再同一事务移至待发区并生成前置作业（全链路接入命令账本幂等重放）。 */
    public function pickAndStage(array $payload, object $actor): array
    {
        $operator = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '操作人'));
        $commandId = trim((string) ($payload['client_command_id'] ?? ''));
        if ($commandId === '') $this->fail('缺少幂等请求编号。');
        $stagingLocationId = (int) ($payload['staging_location_id'] ?? 0);
        if ($stagingLocationId <= 0) $this->fail('请选择待发库位。');

        $shipmentId = (int) ($payload['shipment_id'] ?? 0);
        $orderId = (int) ($payload['sales_order_id'] ?? 0);
        if ($orderId <= 0 && $shipmentId > 0) {
            $orderId = (int) SalesShipment::query()->whereKey($shipmentId)->value('sales_order_id');
        }
        if ($orderId <= 0) $this->fail('缺少销售订单或发货单编号。');

        return $this->commands->run('workstation_pick_and_stage', $orderId, $payload, $actor, function () use ($payload, $actor, $operator, $commandId, $stagingLocationId, $orderId, $shipmentId): array {
            $lineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            $subPrefix = substr($commandId, 0, 90);

            if (! empty($payload['lines'])) {
                $beforeIds = SalesShipmentLine::query()->whereHas('shipment', fn ($q) => $q->where('sales_order_id', $orderId))->pluck('id')->all();
                $shipment = $this->shipments->create($orderId, [
                    'client_command_id' => $subPrefix.'-add',
                    'lines' => $payload['lines'],
                    'remark' => $payload['remark'] ?? '小程序扫码拣配移待发区',
                ], $operator, $actor);
                $shipmentId = (int) $shipment->id;
                $addedIds = $shipment->lines()->whereNotIn('id', $beforeIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $lineIds = array_values(array_unique(array_merge($lineIds, $addedIds)));
            }

            if ($shipmentId <= 0) $this->fail('缺少发货单编号。');
            $shipment = SalesShipment::query()->lockForUpdate()->findOrFail($shipmentId);
            if ((int) $shipment->sales_order_id !== $orderId) $this->fail('发货单不属于所选销售订单。');
            if ($lineIds === []) {
                $lineIds = $shipment->lines()->where('line_status', 'pending_outbound')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
            if ($lineIds === []) $this->fail('没有待移至待发区的明细。');

            $lineIds = app(ShipmentPickSerialService::class)->bind($shipment, $lineIds, $payload, $actor);

            $shipment = $this->shipments->postOutbound($shipment, $operator, [
                'client_command_id' => $subPrefix.'-stage',
                'expected_version' => (int) $shipment->business_version,
                'staging_location_id' => $stagingLocationId,
                'line_ids' => $lineIds,
                'companion_employee_ids' => (array) ($payload['companion_employee_ids'] ?? []),
            ], $actor);

            $locked = SalesShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $packageIds = $locked->packingContents()->current()->whereIn('shipment_line_id', $lineIds)->pluck('package_id')->unique()->values()->all();

            return [
                'shipment_id' => (int) $shipment->id,
                'shipment_no' => $shipment->shipment_no,
                'staged_line_ids' => $lineIds,
                'package_ids' => $packageIds,
                'business_version' => (int) $locked->fresh()->business_version,
            ];
        });
    }

    /**
     * 打包工位现场开始打包：勾选同一发货单待发区里前置作业已完成的设备/配件 + 包装方案（唯一时自动），
     * 自动建包或合包（迁移原单台试水包裹，保留已完成试水作业事实），生成打包（及后续发货）作业并开始即接单计时。
     */
    public function startPacking(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_start_packing', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped'], true)) $this->fail('发货单尚未就绪或已经完结，不能开始打包。');
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->business_version) {
                $this->fail('发货单已变化，请刷新后重试。');
            }
            $lineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            if ($lineIds === []) $this->fail('请至少选择一项待打包的产品或设备。');

            $this->packing->freezeRequirements($shipment);
            $lines = $shipment->lines()->current()->whereIn('id', $lineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($lines->count() !== count($lineIds)) $this->fail('所选发货明细不存在或已撤销。');

            $schemeId = isset($payload['packaging_scheme_id']) && $payload['packaging_scheme_id'] !== '' ? (int) $payload['packaging_scheme_id'] : null;
            $resolvedNodesByLine = [];
            $oldPackageIds = [];

            foreach ($lines as $line) {
                if ($line->line_status !== 'prepared') $this->fail('只有已移至待发区的产品才能开始打包。');
                $route = $line->packing_routing_snapshot;
                $shipmentNodes = $this->shipmentNodes($route);
                $packingNodes = $shipmentNodes->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')->values();
                $accessory = $packingNodes->isEmpty() && $this->packing->isDirectDispatchableAccessory($line)
                    && ! $shipmentNodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
                if ($packingNodes->isEmpty() && ! $accessory) $this->fail('所选产品所在路线没有打包工序，请先核对发货工艺路线。');

                // 检查该行前置试水作业是否已完成、以及是否已有未取消的打包作业。
                $existingContents = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->where('shipment_line_id', $line->id)
                    ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))
                    ->get();
                foreach ($existingContents as $content) {
                    $ops = ShipmentPackingOperation::query()->where('package_id', $content->package_id)
                        ->where('status', '!=', 'CANCELLED')
                        ->whereJsonContains('packing_content_ids', (int) $content->id)->get();
                    foreach ($ops as $op) {
                        if ($op->shipment_operation_type_snapshot === 'packing') {
                            $this->fail('所选设备已经生成了打包作业，请直接进入对应打包任务操作。');
                        }
                        if ($op->shipment_operation_type_snapshot === 'water_test' && $op->status !== 'COMPLETED') {
                            $this->fail('所选设备尚未完成试水检验，试水合格后才能开始打包。');
                        }
                        if ($op->shipment_operation_type_snapshot === 'loading' && ($op->started_at || $op->laborSessions()->exists()))
                            $this->fail('所选配件已经开始装车，请保留其原装车作业，不能重新合包。');
                    }
                    $oldPackageIds[] = (int) $content->package_id;
                }

                // 校验路线是否含试水节点但尚未试水（无任何已完成的试水作业）。
                $hasWaterTestNode = $shipmentNodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? '') === 'water_test');
                if ($hasWaterTestNode) {
                    $passedWaterTest = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                        ->where('shipment_operation_type_snapshot', 'water_test')->where('status', 'COMPLETED')
                        ->whereIn('id', function ($sub) use ($shipment, $line) {
                            $sub->select('op.id')->from('erp_shipment_packing_operations as op')
                                ->join('erp_shipment_packing_contents as c', 'c.package_id', '=', 'op.package_id')
                                ->where('c.shipment_id', $shipment->id)->where('c.shipment_line_id', $line->id)
                                ->whereRaw('JSON_CONTAINS(op.packing_content_ids, CAST(c.id AS JSON))');
                        })->exists();
                    if (! $passedWaterTest) $this->fail('所选设备须先完成试水合格，再开始打包。');
                }

                if ($accessory) {
                    $resolvedNodesByLine[$line->id] = ['route' => ($route ?? []) + ['mixed_accessory' => true, 'direct_accessory' => $shipmentNodes->isEmpty()],
                        'accessory' => true, 'loading_nodes' => $shipmentNodes];
                    continue;
                }
                $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique()->values();
                $lineSchemeId = $schemeId;
                if ($lineSchemeId === null) {
                    if ($schemes->count() > 1) $this->fail('该产品有多个包装方案，请现场选择实际使用的包装方案。');
                    $lineSchemeId = $schemes->first() ? (int) $schemes->first() : null;
                } elseif ($schemes->isNotEmpty() && ! $schemes->contains($lineSchemeId)) {
                    $this->fail('所选包装方案不在该产品冻结路线允许的包装方案内。');
                }

                $nodesFromPacking = $this->nodesFromPacking($shipmentNodes, $lineSchemeId);
                if ($nodesFromPacking->isEmpty()) $this->fail('未找到匹配的打包工序节点，请核对包装方案。');
                $resolvedNodesByLine[$line->id] = ['route' => $route, 'scheme_id' => $lineSchemeId, 'nodes' => $nodesFromPacking];
            }

            $packingInfo = collect($resolvedNodesByLine)->first(fn ($info) => empty($info['accessory']));
            if (! $packingInfo) $this->fail('所选配件均免打包，请直接进入待发运。');
            foreach ($resolvedNodesByLine as &$info) {
                if (empty($info['accessory'])) continue;
                // 配件随整机合箱，共用实际打包/装车工序，仍保留各自来源及提成快照。
                $info += ['operation_route' => $packingInfo['route'], 'scheme_id' => $packingInfo['scheme_id'], 'nodes' => $packingInfo['nodes']];
            }
            unset($info);

            // 校验当前操作人没有其他正在计时的任务。
            $actorId = (int) $actor->legacy_id;
            DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->lockForUpdate()->first();
            \App\Services\Erp\Manufacturing\DispositionLaborService::assertNotTiming($actorId);

            // 合包迁移：将原仅用于前置试水的单台包裹平滑迁入新合包包裹，严禁复制重复的 packing_contents 行：
            // 1）复用已有 content 记录并把 package_id 指向新包裹（满足 ShipmentDirectSourcePolicy 数量守恒与单包裹全链路完结证明）；
            // 2）把旧包裹上已 COMPLETED 的试水作业一并迁至新包裹（加前缀区分 chain_key 防止多台同型号试水在同包裹触发唯一索引冲突，原参与人、工时、逐台判定 100% 保留）；
            // 3）将旧包裹剩余未完成作业置 CANCELLED，空壳旧包裹置 cancelled。
            $oldPackageIds = array_values(array_unique($oldPackageIds));
            $existingContentsByLine = collect();
            if ($oldPackageIds !== []) {
                $unselected = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->whereIn('package_id', $oldPackageIds)->whereNotIn('shipment_line_id', $lineIds)->current()->exists();
                if ($unselected) $this->fail('所选设备与其他未选设备在同一旧包裹中，请一并勾选或先在发货单拆包。');
                $existingContentsByLine = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->whereIn('package_id', $oldPackageIds)->whereIn('shipment_line_id', $lineIds)->lockForUpdate()->get()->groupBy('shipment_line_id');
            }

            // 新建包裹与明细，生成打包及后续发货工序。
            $packageNo = $this->packing->allocatePackageNo($shipment);
            $parcel = SalesShipmentPackage::create([
                'shipment_id' => $shipment->id,
                'package_no' => $packageNo,
                'carrier_name' => $shipment->carrier_name_snapshot,
                'tracking_no' => $shipment->tracking_no,
                'freight_amount' => 0,
                'remark' => trim((string) ($payload['remark'] ?? '')) ?: null,
                'package_status' => 'packing',
            ]);

            if ($oldPackageIds !== []) {
                $completedPreOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                    ->whereIn('package_id', $oldPackageIds)->where('status', 'COMPLETED')->lockForUpdate()->get();
                foreach ($completedPreOps as $preOp) {
                    $preOp->update([
                        'package_id' => $parcel->id,
                        'chain_key' => substr('m'.$preOp->id.'_'.$preOp->chain_key, 0, 100),
                    ]);
                }
                ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                    ->whereIn('package_id', $oldPackageIds)->where('status', '!=', 'COMPLETED')->update(['status' => 'CANCELLED']);
                $shipment->packages()->whereIn('id', $oldPackageIds)->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
            }

            $groups = [];
            foreach ($lines as $line) {
                $info = $resolvedNodesByLine[$line->id];
                $packNode = $info['nodes']->first(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing');
                $schemeName = $packNode['packaging_scheme_name'] ?? null;
                $migrated = $existingContentsByLine->get($line->id, collect());
                if ($migrated->isNotEmpty()) {
                    $lineContents = $migrated;
                    foreach ($lineContents as $content) {
                        $content->update([
                            'package_id' => $parcel->id,
                            'packaging_scheme_id' => $info['scheme_id'],
                            'packaging_scheme_name_snapshot' => $schemeName,
                            'routing_snapshot' => $info['route'],
                        ]);
                    }
                } else {
                    $lineContents = collect([ShipmentPackingContent::create([
                        'shipment_id' => $shipment->id,
                        'package_id' => $parcel->id,
                        'shipment_line_id' => $line->id,
                        'sales_order_line_id' => $line->sales_order_line_id,
                        'item_id' => $line->item_id,
                        'packaging_scheme_id' => $info['scheme_id'],
                        'packaging_scheme_name_snapshot' => $schemeName,
                        'base_qty' => CuttingDecimal::value((string) $line->base_qty, 8, true),
                        'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? [])],
                        'source_snapshot' => $line->packing_source_snapshot,
                        'routing_snapshot' => $info['route'],
                    ])]);
                }
                $chainKey = hash('sha256', json_encode([
                    'routing_id' => (int) (($info['operation_route'] ?? $info['route'])['routing_id'] ?? 0),
                    'scheme_id' => (int) ($info['scheme_id'] ?? 0),
                    'ops' => $info['nodes']->pluck('routing_operation_id')->all(),
                ], JSON_THROW_ON_ERROR));
                $groups[$chainKey] ??= ['route' => $info['operation_route'] ?? $info['route'], 'nodes' => $info['nodes'], 'ids' => [], 'qty' => '0'];
                foreach ($lineContents as $content) {
                    $groups[$chainKey]['ids'][] = (int) $content->id;
                    $groups[$chainKey]['qty'] = bcadd($groups[$chainKey]['qty'], (string) $content->base_qty, 8);
                    if (! empty($info['accessory']) && $info['loading_nodes']->isNotEmpty()) {
                        // 已配置的配件装车节点仍按自身路线执行；合箱只共享打包，不吞掉其人员和提成配置。
                        $groups[$chainKey]['separate_loading_ids'][] = (int) $content->id;
                        $groups[$chainKey]['separate_loading_qty'] = bcadd($groups[$chainKey]['separate_loading_qty'] ?? '0', (string) $content->base_qty, 8);
                        $groups['accessory-loading-'.$content->id] = ['route' => $info['route'], 'nodes' => $info['loading_nodes'],
                            'ids' => [(int) $content->id], 'qty' => (string) $content->base_qty];
                    }
                }
            }

            $packingOperation = null;
            $packingOpIds = collect($groups)->flatMap(fn ($g) => $g['nodes']->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')->pluck('operation_id'))->filter()->map('intval')->unique()->values()->all();
            $companions = $this->resolveCompanions(
                (array) ($payload['companion_employee_ids'] ?? []),
                $actorId,
                $packingOpIds,
                ['sales_order.shipment.packing.execute'],
                ['production_worker']
            );
            foreach ($groups as $chainKey => $group) {
                foreach ($group['nodes'] as $index => $node) {
                    $isFirstPacking = $index === 0 && ($node['shipment_operation_type'] ?? 'packing') === 'packing';
                    $separateLoading = ($node['shipment_operation_type'] ?? 'packing') === 'loading';
                    $contentIds = $separateLoading ? array_values(array_diff($group['ids'], $group['separate_loading_ids'] ?? [])) : $group['ids'];
                    $quantity = $separateLoading ? bcsub($group['qty'], $group['separate_loading_qty'] ?? '0', 8) : $group['qty'];
                    $op = ShipmentPackingOperation::create([
                        'shipment_id' => $shipment->id,
                        'package_id' => $parcel->id,
                        'routing_id' => $group['route']['routing_id'],
                        'routing_version_snapshot' => $group['route']['version'],
                        'routing_operation_id' => $node['routing_operation_id'],
                        'operation_id' => $node['operation_id'],
                        'operation_code_snapshot' => $node['operation_no'] ?? null,
                        'operation_name_snapshot' => $node['operation_name'],
                        'shipment_operation_type_snapshot' => $node['shipment_operation_type'] ?? 'packing',
                        'is_public_snapshot' => (bool) ($node['is_public'] ?? false),
                        'production_stage_id' => $node['production_stage_id'] ?? null,
                        'stage_code_snapshot' => $node['stage_code'] ?? $node['production_stage_code'] ?? null,
                        'stage_name_snapshot' => $node['stage_name'] ?? $node['production_stage_name'] ?? null,
                        'performance_rate_snapshot' => $node['performance_rate'] ?? null,
                        'sequence' => (int) $node['sequence'],
                        'chain_key' => $chainKey,
                        'packing_content_ids' => $contentIds,
                        'planned_base_qty' => $quantity,
                        'packaging_materials_snapshot' => $node['packaging_materials'] ?? [],
                        'setup_standard_minutes_snapshot' => $node['setup_standard_minutes'] ?? null,
                        'unit_standard_minutes_snapshot' => $node['unit_standard_minutes'] ?? null,
                        'quality_mode_snapshot' => $node['quality_mode'] ?? 'none',
                        'status' => $isFirstPacking ? 'IN_PROGRESS' : ($index === 0 ? 'READY' : 'WAITING'),
                        'owner_legacy_id' => $isFirstPacking ? $actorId : null,
                        'claimed_at' => $isFirstPacking ? now() : null,
                        'started_at' => $isFirstPacking ? now() : null,
                    ]);
                    if ($isFirstPacking) {
                        if (! ShipmentPackingApplicationService::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists()) {
                            $this->fail('你不在该打包工序配置的可操作人员中，不能开始打包。');
                        }
                        $this->packing->recordParticipant($op, $actor, 'OWNER', $actorId);
                        foreach ($companions as $companion) {
                            $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                        }
                        if ($packingOperation === null) {
                            ShipmentPackingLaborSession::create([
                                'operation_id' => $op->id,
                                'employee_legacy_id' => $actorId,
                                'status' => 'ACTIVE',
                                'started_at' => now(),
                            ]);
                            $packingOperation = $op;
                        }
                    }
                }
            }

            foreach ($lines as $line) $this->packing->resetSerialRound($line->fresh());

            $shipment->update([
                'packing_version' => (int) $shipment->packing_version + 1,
                'packing_configured_at' => $shipment->packing_configured_at ?: now(),
                'business_version' => (int) $shipment->business_version + 1,
            ]);

            return [
                'shipment_id' => (int) $shipment->id,
                'package_id' => (int) $parcel->id,
                'package_no' => $parcel->package_no,
                'operation_id' => $packingOperation ? (int) $packingOperation->id : null,
                'business_version' => (int) $shipment->business_version,
            ];
        });
    }

    /**
     * 独立发运台确认发运：
     * - 支持发运已打包完成的包裹，及免打包待发区小件明细（自动建包）；
     * - 校验操作人属于路线「发货」工序可操作人员（小件配仓管+装车工均可通过）；
     * - 自动完成包裹对应的「发货/装车」工序并记录负责人与同伴参与人（供提成分摊）；
     * - 调用权威 SalesShipmentApplicationService::dispatchFromPacking 完成收款校验与正式销售出库扣库。
     */
    public function dispatchFromWorkstation(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_dispatch', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->business_version) {
                $this->fail('发货单已变化，请刷新后重试。');
            }
            $packageIds = array_values(array_unique(array_map('intval', (array) ($payload['package_ids'] ?? []))));
            $directLineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            if ($packageIds === [] && $directLineIds === []) {
                $this->fail('请至少选择一个待发运的包裹或免打包明细。');
            }

            $actorId = (int) $actor->legacy_id;
            $rawCompanionIds = (array) ($payload['companion_employee_ids'] ?? []);

            // 免打包小件/配件直接发运：若尚未入包，在同事务自动建包并挂入 loading 作业（如有）。
            if ($directLineIds !== []) {
                $this->packing->freezeRequirements($shipment);
                $directLines = $shipment->lines()->current()->whereIn('id', $directLineIds)->orderBy('id')->lockForUpdate()->get();
                if ($directLines->count() !== count($directLineIds)) $this->fail('所选免打包明细不存在或已撤销。');
                $alreadyPacked = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->whereIn('shipment_line_id', $directLineIds)
                    ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))->exists();
                if ($alreadyPacked) $this->fail('所选明细已在包裹中，请直接勾选对应包裹发运。');

                $parcel = SalesShipmentPackage::create([
                    'shipment_id' => $shipment->id,
                    'package_no' => $this->packing->allocatePackageNo($shipment),
                    'carrier_name' => trim((string) ($payload['carrier_name'] ?? '')) ?: $shipment->carrier_name_snapshot,
                    'tracking_no' => trim((string) ($payload['tracking_no'] ?? '')) ?: $shipment->tracking_no,
                    'freight_amount' => 0,
                    'package_status' => 'packed',
                ]);
                foreach ($directLines as $line) {
                    if ($line->line_status !== 'prepared') $this->fail('免打包明细须先移至待发区再发运。');
                    if ($this->packing->requiresRouteSelection($line)) $this->fail(ShipmentPackingApplicationService::MISSING_SHIPMENT_ROUTE);
                    $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
                    $hasPreDispatch = $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
                    if ($hasPreDispatch) $this->fail('该明细包含试水或打包工序，请先完成前置工序再发运。');
                    $content = ShipmentPackingContent::create([
                        'shipment_id' => $shipment->id,
                        'package_id' => $parcel->id,
                        'shipment_line_id' => $line->id,
                        'sales_order_line_id' => $line->sales_order_line_id,
                        'item_id' => $line->item_id,
                        'base_qty' => CuttingDecimal::value((string) $line->base_qty, 8, true),
                        'serial_snapshot' => ['inventory_serial_ids' => array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? [])],
                        'source_snapshot' => $line->packing_source_snapshot,
                        'routing_snapshot' => $line->packing_routing_snapshot,
                    ]);
                    $loadingNode = $nodes->first(fn ($n) => ($n['shipment_operation_type'] ?? '') === 'loading');
                    if (! $loadingNode && $this->packing->isDirectDispatchableAccessory($line)) $loadingNode = $this->packing->directLoadingNode();
                    if ($loadingNode) {
                        ShipmentPackingOperation::create([
                            'shipment_id' => $shipment->id,
                            'package_id' => $parcel->id,
                            'routing_id' => $line->packing_routing_snapshot['routing_id'] ?? null,
                            'routing_version_snapshot' => $line->packing_routing_snapshot['version'] ?? null,
                            'routing_operation_id' => $loadingNode['routing_operation_id'],
                            'operation_id' => $loadingNode['operation_id'],
                            'operation_code_snapshot' => $loadingNode['operation_no'] ?? null,
                            'operation_name_snapshot' => $loadingNode['operation_name'],
                            'shipment_operation_type_snapshot' => 'loading',
                            'is_public_snapshot' => (bool) ($loadingNode['is_public'] ?? false),
                            'production_stage_id' => $loadingNode['production_stage_id'] ?? null,
                            'stage_code_snapshot' => $loadingNode['stage_code'] ?? $loadingNode['production_stage_code'] ?? null,
                            'stage_name_snapshot' => $loadingNode['stage_name'] ?? $loadingNode['production_stage_name'] ?? null,
                            'performance_rate_snapshot' => $loadingNode['performance_rate'] ?? null,
                            'sequence' => (int) $loadingNode['sequence'],
                            'chain_key' => 'direct-loading-'.$content->id,
                            'packing_content_ids' => [(int) $content->id],
                            'planned_base_qty' => (string) $content->base_qty,
                            'packaging_materials_snapshot' => [],
                            'quality_mode_snapshot' => 'none',
                            'status' => 'READY',
                        ]);
                    }
                }
                $packageIds[] = (int) $parcel->id;
            }

            $this->packing->ensureDirectLoadingOperations($shipment, $packageIds);
            // 校验并自动完成所选包裹上的 loading（发货/装车）工序，同时按实际装车工序校验同伴资格并记录参与人（供提成分摊）。
            $loadingOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                ->whereIn('package_id', $packageIds)
                ->where('shipment_operation_type_snapshot', 'loading')
                ->where('status', '!=', 'CANCELLED')
                ->lockForUpdate()->get();

            $loadingOpIds = $loadingOps->pluck('operation_id')->filter()->map('intval')->unique()->values()->all();
            $companions = $this->resolveCompanions(
                $rawCompanionIds,
                $actorId,
                $loadingOpIds,
                ['sales_order.shipment.packing.execute', 'sales_order.shipment.dispatch'],
                ['production_worker', 'warehouse']
            );

            $media = app(ProductionMediaService::class)->normalize($payload['media'] ?? [], $actor, 'loading');
            $now = now();
            foreach ($loadingOps as $op) {
                if (! $this->canOperateLoading($op, $actor)) {
                    $this->fail('你不在「'.$op->operation_name_snapshot.'」工序配置的可操作人员中，不能确认发运该包裹。');
                }
                app(ShipmentPackingKittingService::class)->confirmLoading($op, $actor);
                // 确认发运时同步结算关闭该装车工序上的活跃计时（对应 F6 ④ 确认发运结束计时）。
                foreach ($op->laborSessions()->where('status', 'ACTIVE')->lockForUpdate()->get() as $session) {
                    $mins = round(max(0, $session->started_at->diffInSeconds($now, false)) / 60, 2);
                    $session->update(['status' => 'COMPLETED', 'ended_at' => $now, 'actual_labor_minutes' => number_format($mins, 2, '.', '')]);
                }
                if ($media !== []) $op->media = array_merge($op->media ?? [], $media);
                if ($op->status !== 'COMPLETED') {
                    $op->fill([
                        'owner_legacy_id' => $op->owner_legacy_id ?: $actorId,
                        'claimed_at' => $op->claimed_at ?: $now,
                        'started_at' => $op->started_at ?: $now,
                        'completed_at' => $now,
                        'completed_base_qty' => $op->planned_base_qty,
                        'status' => 'COMPLETED',
                        'business_version' => (int) $op->business_version + 1,
                    ])->save();
                    if (! $op->participants()->where('role', 'OWNER')->where('is_active', true)->exists()) {
                        $this->packing->recordParticipant($op, $actor, 'OWNER', $actorId);
                    } elseif (! $op->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists()) {
                        $this->packing->recordParticipant($op, $actor, 'COLLABORATOR', $actorId);
                    }
                    foreach ($companions as $companion) {
                        $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                    }
                } elseif ($media !== []) {
                    $op->save();
                }
                foreach ($op->contents()->current()->with('shipmentLine')->get() as $content) {
                    $line = $content->shipmentLine;
                    $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
                    if (count($serialIds) !== 1 || bccomp((string) $line->base_qty, '1', 8) !== 0) continue;
                    $result = ShipmentSerialResult::firstOrCreate(['operation_id' => $op->id, 'shipment_line_id' => $line->id, 'round' => (int) $line->quality_round],
                        ['shipment_id' => $shipment->id, 'inventory_serial_id' => $serialIds[0], 'status' => 'waiting']);
                    if ($result->status !== 'completed') $result->update(['status' => 'completed', 'completed_by_legacy_id' => $actorId, 'completed_at' => $now]);
                }
            }

            // 同步已满足前置条件的包裹状态为 packed。
            $shipment->packages()->whereIn('id', $packageIds)->where('package_status', 'packing')->update(['package_status' => 'packed']);

            $dispatch = $this->shipments->dispatchFromPacking($shipment, [
                'package_ids' => $packageIds,
                'delivery_mode' => $payload['delivery_mode'],
                'carrier_name' => $payload['carrier_name'] ?? null,
                'tracking_no' => $payload['tracking_no'] ?? null,
            ], $actor);

            return [
                'shipment_id' => (int) $shipment->id,
                'dispatch_id' => (int) $dispatch->id,
                'dispatch_no' => $dispatch->dispatch_no,
                'package_ids' => $packageIds,
                'business_version' => (int) $shipment->fresh()->business_version,
            ];
        });
    }

    /**
     * 发运工位开始装车（开始即接单并开启装车计时，对应 F5 ④ → F6 ④）：
     * 多包裹同时装车时在首条 loading 作业开启本人 ACTIVE 计时会话（遵守 erp_packing_labor_one_active_employee_uq 唯一约束），全部包裹同步登记负责人与协同人。
     */
    public function startLoading(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_start_loading', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $shipment->business_version) $this->fail('发货单已变化，请刷新后重试。');
            if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('发货单尚未就绪或已经完结，不能开始装车。');
            $packageIds = array_values(array_unique(array_map('intval', (array) ($payload['package_ids'] ?? []))));
            $directLineIds = array_values(array_unique(array_map('intval', (array) ($payload['shipment_line_ids'] ?? []))));
            $actorId = (int) $actor->legacy_id;
            DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->lockForUpdate()->first();
            app(ShipmentPickTaskService::class)->assertNoActiveTimer($actorId);

            if ($directLineIds !== []) {
                $this->packing->freezeRequirements($shipment);
                $directLines = $shipment->lines()->current()->whereIn('id', $directLineIds)->orderBy('id')->lockForUpdate()->get();
                if ($directLines->count() !== count($directLineIds)) $this->fail('所选明细不属于本发货单或已撤销。');
                foreach ($directLines as $line) {
                    if ($line->line_status !== 'prepared' || $this->packing->requiresRouteSelection($line)
                        || $this->shipmentNodes($line->packing_routing_snapshot)->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading')) {
                        $this->fail('免打包明细须已移至待发区并具备有效的直接发货路线。');
                    }
                    $exists = ShipmentPackingContent::query()->current()->where('shipment_id', $shipment->id)->where('shipment_line_id', $line->id)->first();
                    if ($exists) {
                        $packageIds[] = (int) $exists->package_id;
                        continue;
                    }
                    $addedPkgIds = $this->packing->appendLinePackages($shipment, [(int) $line->id], $actor);
                    $packageIds = array_merge($packageIds, $addedPkgIds);
                }
                $packageIds = array_values(array_unique($packageIds));
            }
            if ($packageIds === []) {
                $packageIds = $this->readyDispatchPackageIds($shipment);
            }
            if ($packageIds === []) $this->fail('当前没有可开始装车的就绪包裹。');
            $packages = $shipment->packages()->whereIn('id', $packageIds)->whereNotIn('package_status', ['shipped', 'cancelled'])->lockForUpdate()->get();
            if ($packages->count() !== count($packageIds)) $this->fail('所选包裹不属于本单、已发出或已取消。');
            $this->packing->ensureDirectLoadingOperations($shipment, $packageIds);
            $this->packing->assertReady($shipment, $packageIds);

            $loadingOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                ->whereIn('package_id', $packageIds)
                ->where('shipment_operation_type_snapshot', 'loading')
                ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                ->orderBy('id')->lockForUpdate()->get();
            if ($loadingOps->isEmpty()) $this->fail('所选包裹没有待装车工序或已完成发运。');
            if (array_diff($packageIds, $loadingOps->pluck('package_id')->map('intval')->all()) !== []) $this->fail('每个所选包裹都必须具有未完成的装车工序。');

            foreach ($loadingOps as $op) {
                if (! $this->canOperateLoading($op, $actor)) {
                    $this->fail('你不在「'.$op->operation_name_snapshot.'」工序配置的可操作人员中，不能开始装车。');
                }
            }
            $companions = $this->resolveCompanions(
                (array) ($payload['companion_employee_ids'] ?? []),
                $actorId,
                $loadingOps->pluck('operation_id')->filter()->map('intval')->unique()->values()->all(),
                ['sales_order.shipment.packing.execute', 'sales_order.shipment.dispatch'],
                ['production_worker', 'warehouse']
            );

            $now = now();
            $primaryOp = $loadingOps->first();
            foreach ($loadingOps as $op) {
                if (! $op->owner_legacy_id) {
                    $op->fill(['owner_legacy_id' => $actorId, 'claimed_at' => $now, 'started_at' => $op->started_at ?: $now, 'status' => 'IN_PROGRESS', 'business_version' => (int) $op->business_version + 1])->save();
                    $this->packing->recordParticipant($op, $actor, 'OWNER', $actorId);
                } else {
                    if (! $op->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists()) {
                        $this->packing->recordParticipant($op, $actor, 'COLLABORATOR', $actorId);
                    }
                    if ($op->status !== 'IN_PROGRESS') {
                        $op->fill(['status' => 'IN_PROGRESS', 'started_at' => $op->started_at ?: $now, 'business_version' => (int) $op->business_version + 1])->save();
                    }
                }
                foreach ($companions as $companion) {
                    $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                }
            }

            // 装车前由现场明确核对所选内容；免打包件沿用同一齐套服务，不能绕过正式出库校验。
            if (! empty($payload['confirm_kitting'])) {
                $kitting = app(ShipmentPackingKittingService::class);
                foreach ($loadingOps as $op) {
                    if (! $kitting->applies($op)) continue;
                    $kitting->confirmLoading($op, $actor);
                    $kitting->assertConfirmed($op);
                }
            }

            ShipmentPackingLaborSession::create([
                'operation_id' => $primaryOp->id,
                'employee_legacy_id' => $actorId,
                'status' => 'ACTIVE',
                'started_at' => $now,
            ]);

            return $this->dispatchDetail((int) $shipment->id, $actorId) + ['selected_package_ids' => $packageIds];
        });
    }

    /** 暂停本人在该发货单装车工序上的活跃计时。 */
    public function pauseLoading(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_pause_loading', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($actor): array {
            $actorId = (int) $actor->legacy_id;
            $opIds = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                ->where('shipment_operation_type_snapshot', 'loading')->pluck('id')->all();
            $session = ShipmentPackingLaborSession::query()->whereIn('operation_id', $opIds ?: [0])
                ->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->lockForUpdate()->first();
            if (! $session) $this->fail('本人没有正在计时的装车作业。');
            $now = now();
            $mins = round(max(0, $session->started_at->diffInSeconds($now, false)) / 60, 2);
            $session->update(['status' => 'PAUSED', 'ended_at' => $now, 'actual_labor_minutes' => number_format($mins, 2, '.', '')]);
            return $this->dispatchDetail((int) $shipment->id, $actorId);
        });
    }

    public function loadingCollaborators(int $shipmentId, array $payload, object $actor): array
    {
        return $this->commands->run('workstation_loading_collaborators', $shipmentId, $payload, $actor, function (SalesShipment $shipment) use ($payload, $actor): array {
            if ((int) $payload['expected_version'] !== (int) $shipment->business_version) $this->fail('发货单已变化，请刷新后重试。');
            if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped', 'outbound_posted'], true)) $this->fail('当前发货单不能再调整装车协同人。');
            $actorId = (int) $actor->legacy_id;
            $packageIds = array_values(array_unique(array_map('intval', $payload['package_ids'])));
            $ops = $shipment->packingOperations()->whereIn('package_id', $packageIds)->where('shipment_operation_type_snapshot', 'loading')
                ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->orderBy('id')->lockForUpdate()->get();
            if ($ops->isEmpty() || array_diff($packageIds, $ops->pluck('package_id')->map('intval')->all()) !== []) $this->fail('所选包裹没有待装车工序。');
            if ($ops->contains(fn ($op) => (int) $op->owner_legacy_id !== $actorId)) $this->fail('请由所选包裹的装车负责人维护协同人员。');
            $people = $this->resolveCompanions((array) $payload['employee_legacy_ids'], $actorId,
                $ops->pluck('operation_id')->filter()->map('intval')->unique()->all(), self::executionPermissions('dispatch'), ['warehouse', 'production_worker']);
            $ids = $people->pluck('legacy_id')->map('intval')->all();
            foreach ($ops as $op) {
                $removed = $op->participants()->where('role', 'COLLABORATOR')->where('is_active', true)->whereNotIn('employee_legacy_id', $ids)->pluck('employee_legacy_id');
                if ($op->laborSessions()->whereIn('employee_legacy_id', $removed)->where('status', 'ACTIVE')->exists()) $this->fail('仍在计时的协同人须先暂停自己的作业。');
                $op->participants()->where('role', 'COLLABORATOR')->whereNotIn('employee_legacy_id', $ids)->update(['is_active' => false]);
                foreach ($people as $person) $this->packing->recordParticipant($op, $person, 'COLLABORATOR', $actorId);
                $op->increment('business_version');
            }
            return $this->dispatchDetail((int) $shipment->id, $actorId);
        });
    }

    private function pickStation(string $keyword, int $page, int $perPage, int $actorId = 0): array
    {
        $query = SalesShipmentLine::query()->current()
            ->where('line_status', 'pending_outbound')
            ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped']))
            ->with(['shipment.order', 'orderLine', 'item'])
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->whereHas('shipment', fn ($s) => $s->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)))
                    ->orWhereHas('orderLine', fn ($l) => $l->where('item_name', 'like', $like)->orWhere('product_name', 'like', $like)));
            })
            ->orderBy('shipment_id')->orderBy('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $lines = $paginator->getCollection();
        $this->preloadStationNotes($lines->pluck('shipment')->filter()->unique('id'));
        $tasksByLine = app(ShipmentPickTaskService::class)->ensureForLines($lines);
        $serialIds = $lines->flatMap(fn ($l) => $l->serial_snapshot['inventory_serial_ids'] ?? [])->unique()->values()->all();
        $serialNos = InventorySerial::query()->whereIn('id', $serialIds ?: [0])->pluck('serial_no', 'id');
        $warehouseNames = DB::table('erp_warehouses')->whereIn('id', $lines->pluck('warehouse_id')->filter()->unique()->all() ?: [0])->pluck('warehouse_name', 'id');
        $locationNames = DB::table('erp_locations')->whereIn('id', $lines->pluck('location_id')->filter()->unique()->all() ?: [0])->pluck('location_name', 'id');
        $brief = app(\App\Services\Erp\Manufacturing\OrderBrief::class);
        $noteSvc = app(OperationNoteService::class);
        $pickSvc = app(ShipmentPickTaskService::class);

        $paginator->setCollection($lines->map(function ($line) use ($tasksByLine, $serialNos, $warehouseNames, $locationNames, $brief, $noteSvc, $pickSvc, $actorId): array {
            $task = $tasksByLine->get($line->id);
            $pickProj = $task ? $pickSvc->projection($task, $actorId) : null;
            $shipment = $line->shipment;
            $orderInfo = $shipment?->sales_order_id ? $brief->forSalesOrder((int) $shipment->sales_order_id, $line->sales_order_line_id ? (int) $line->sales_order_line_id : null) : null;
            $notes = $shipment ? $noteSvc->forShipmentStation($shipment, 'pick', array_filter([(int) $line->sales_order_line_id]), null, $task) : ['sales_note' => null, 'supervisor_note' => null];
            $srcLoc = trim(($warehouseNames[$line->warehouse_id] ?? '').(($locationNames[$line->location_id] ?? null) ? ' · '.$locationNames[$line->location_id] : ''), ' ·');
            return [
                'pick_task_id' => $task ? (int) $task->id : null,
                'shipment_line_id' => (int) $line->id,
                'shipment_id' => (int) $line->shipment_id,
                'shipment_no' => $shipment?->shipment_no,
                'shipment_version' => (int) ($shipment?->business_version ?? 0),
                'sales_order_id' => (int) ($shipment?->sales_order_id ?? 0),
                'sales_order_no' => $shipment?->order?->sales_order_no,
                'customer_name' => $orderInfo['customer_name'] ?? $shipment?->order?->customer_name,
                'order_info' => $orderInfo,
                'operation_notes' => $notes,
                'item_id' => (int) $line->item_id,
                'item_code' => $line->item?->item_code,
                'item_name' => $line->orderLine?->product_name ?: ($line->orderLine?->item_name ?: $line->item?->item_name),
                'sku_name' => $line->orderLine?->sku_name,
                'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
                'base_qty' => (string) $line->base_qty,
                'warehouse_id' => (int) $line->warehouse_id,
                'location_id' => (int) $line->location_id,
                'source_location_text' => $srcLoc ?: '默认库位',
                'batch_no' => $line->batch_no,
                'serial_nos' => collect($line->serial_snapshot['inventory_serial_ids'] ?? [])->map(fn ($id) => $serialNos[$id] ?? null)->filter()->values()->all(),
                'labor_summary' => $this->formatLaborSummary($pickProj['participants'] ?? [], $pickProj['my']['timing'] ?? false),
                'pick_task' => $pickProj,
                ...app(ShipmentPickSerialService::class)->projection($line),
            ];
        }));
        return $paginator->toArray();
    }

    private function waterTestStation(string $keyword, int $page, int $perPage, int $actorId): array
    {
        $query = ShipmentPackingOperation::query()->with('shipment')
            ->where('shipment_operation_type_snapshot', 'water_test')
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['prepared', 'partially_shipped', 'outbound_posted']))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->whereHas('shipment', fn ($s) => $s->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)))
                    ->orWhereHas('package.packingContents.shipmentLine', fn ($l) => $l->whereIn('id', function ($sub) use ($like) {
                        $sub->select('sl.id')->from('erp_sales_shipment_lines as sl')
                            ->join('erp_inventory_serials as sn', fn ($j) => $j->whereRaw('JSON_CONTAINS(sl.serial_snapshot, CAST(sn.id AS JSON), \'$.inventory_serial_ids\')'))
                            ->where('sn.serial_no', 'like', $like);
                    })));
            })
            ->orderBy('shipment_id')->orderBy('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $this->preloadStationNotes($paginator->getCollection()->pluck('shipment')->filter()->unique('id'));
        $paginator->setCollection($paginator->getCollection()->map(function ($op) use ($actorId) {
            $proj = $this->packing->projection($op, $actorId);
            $proj['labor_summary'] = $this->formatLaborSummary($proj['participants'] ?? [], $proj['my']['timing'] ?? false);
            return $proj;
        }));
        return $paginator->toArray();
    }

    /** 工位资格先算完整 ID 集合，再交给数据库标准分页；计数和列表共用同一条件。 */
    private function stationShipmentQuery(string $station, string $keyword = '')
    {
        return SalesShipment::query()
            ->whereIn('shipment_status', $station === 'pack' ? ['prepared', 'partially_shipped'] : ['prepared', 'partially_shipped', 'outbound_posted'])
            ->when($station === 'pack', fn ($q) => $q->whereHas('lines', fn ($l) => $l->current()->where('line_status', 'prepared')))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)));
            });
    }

    private function loadStationShipments($query)
    {
        return $query->with(['order', 'lines' => fn ($q) => $q->current()->where('line_status', 'prepared')->with('orderLine'),
            'packingContents' => fn ($q) => $q->current(), 'packingOperations' => fn ($q) => $q->where('status', '!=', 'CANCELLED')]);
    }

    private function stationShipmentIds(string $station, string $keyword = ''): array
    {
        $ids = [];
        // 内部批量筛选不受页面大小限制；不为统计加载工时、备注等详情投影。
        $this->loadStationShipments($this->stationShipmentQuery($station, $keyword))->chunkById(100, function ($shipments) use ($station, &$ids): void {
            foreach ($shipments as $shipment) {
                $eligible = $station === 'pack'
                    ? ($this->activePackingOperations($shipment)->isNotEmpty() || $this->readyPackingLines($shipment)->isNotEmpty())
                    : ($this->directDispatchLines($shipment)->isNotEmpty() || $this->readyDispatchPackageIds($shipment) !== []);
                if ($eligible || $this->routeBlockers($shipment) !== []) $ids[] = (int) $shipment->id;
            }
        });
        return $ids;
    }

    private function activePackingOperations(SalesShipment $shipment): Collection
    {
        $contentIds = $shipment->packingContents->pluck('id')->all();
        return $shipment->packingOperations->filter(fn ($op) => $op->shipment_operation_type_snapshot === 'packing'
            && ! in_array($op->status, ['COMPLETED', 'CANCELLED'], true)
            && array_intersect($op->packing_content_ids ?? [], $contentIds) !== [])->sortBy('id')->values();
    }

    private function readyPackingLines(SalesShipment $shipment): Collection
    {
        $contentsByLine = $shipment->packingContents->groupBy('shipment_line_id');
        return $shipment->lines->filter(function ($line) use ($shipment, $contentsByLine): bool {
            $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
            $accessory = $this->packing->isDirectDispatchableAccessory($line)
                && ! $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
            if (! $accessory && ! $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')) return false;
            $contentIds = $contentsByLine->get($line->id, collect())->pluck('id')->all();
            $ops = $shipment->packingOperations->filter(fn ($op) => $op->status !== 'CANCELLED'
                && array_intersect($op->packing_content_ids ?? [], $contentIds) !== []);
            if ($ops->contains('shipment_operation_type_snapshot', 'packing')) return false;
            if ($ops->contains(fn ($op) => $op->shipment_operation_type_snapshot === 'loading' && $op->started_at)) return false;
            $waterNodes = $nodes->where('shipment_operation_type', 'water_test');
            foreach ($waterNodes as $node) {
                $water = $ops->where('shipment_operation_type_snapshot', 'water_test')
                    ->where('routing_operation_id', $node['routing_operation_id']);
                if ($water->isEmpty() || ! $water->every(fn ($op) => $op->status === 'COMPLETED')) return false;
            }
            return true;
        })->values();
    }

    private function directDispatchLines(SalesShipment $shipment): Collection
    {
        $packedLineIds = $shipment->packingContents->pluck('shipment_line_id')->all();
        return $shipment->lines->filter(function ($line) use ($packedLineIds): bool {
            if (in_array((int) $line->id, $packedLineIds, true)) return false;
            // 路线未确定的明细必须先配置，不能把缺失路线当作免打包。
            if ($this->packing->requiresRouteSelection($line)) return false;
            return ! $this->shipmentNodes($line->packing_routing_snapshot)
                ->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') !== 'loading');
        })->values();
    }

    private function readyDispatchPackageIds(SalesShipment $shipment): array
    {
        $ids = [];
        foreach ($shipment->packages()->whereNotIn('package_status', ['cancelled', 'shipped'])->pluck('id') as $id) {
            try {
                $this->packing->assertReady($shipment, [(int) $id]);
                $ids[] = (int) $id;
            } catch (ValidationException) {
                // 前置工序未完成的包裹留在上游；齐套核对在装车时完成，正式发运仍会再次校验。
            }
        }
        return $ids;
    }

    private function packStation(string $keyword, int $page, int $perPage, int $actorId = 0): array
    {
        $paginator = $this->loadStationShipments(SalesShipment::query()->whereIn('id', $this->stationShipmentIds('pack', $keyword)))
            ->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $this->preloadStationNotes($paginator->getCollection());
        $paginator->setCollection($paginator->getCollection()->map(fn ($shipment) => $this->packShipmentRow($shipment, $actorId)));
        return $paginator->toArray();
    }

    private function packShipmentRow(SalesShipment $shipment, int $actorId): array
    {
        $lines = $this->readyPackingLines($shipment);
        $serialNos = InventorySerial::query()->whereIn('id', $lines->flatMap(fn ($l) => $l->serial_snapshot['inventory_serial_ids'] ?? [])->unique()->all())->pluck('serial_no', 'id');
        $readyLines = $lines->map(function ($line) use ($serialNos): array {
            $nodes = $this->shipmentNodes($line->packing_routing_snapshot);
            $schemes = $nodes->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')
                ->map(fn ($n) => ['id' => (int) ($n['packaging_scheme_id'] ?? 0), 'name' => $n['packaging_scheme_name'] ?? ($n['operation_name'] ?? '默认包装')])
                ->unique('id')->values()->all();
            $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
            return ['shipment_line_id' => (int) $line->id, 'sales_order_line_id' => (int) $line->sales_order_line_id,
                'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
                'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
                'base_qty' => (string) $line->base_qty, 'serial_ids' => $serialIds,
                'serial_nos' => collect($serialIds)->map(fn ($id) => $serialNos[$id] ?? null)->filter()->values()->all(),
                'water_test_passed' => $nodes->contains('shipment_operation_type', 'water_test'),
                'schemes' => $schemes, 'default_scheme_id' => count($schemes) === 1 ? $schemes[0]['id'] : null];
        })->all();
        $activePackOps = $this->activePackingOperations($shipment)
            ->map(fn ($op) => $this->packing->projection($op->setRelation('shipment', $shipment), $actorId)
                + ['outbound' => app(ShipmentOutboundApplicationService::class)->operationStatus($op, $actorId)])->all();
        $orderInfo = app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id);
        $firstPackOp = $activePackOps[0] ?? null;
        return ['shipment_id' => (int) $shipment->id, 'shipment_no' => $shipment->shipment_no,
            'business_version' => (int) $shipment->business_version, 'sales_order_id' => (int) $shipment->sales_order_id,
            'sales_order_no' => $shipment->order?->sales_order_no, 'customer_name' => $orderInfo['customer_name'] ?? $shipment->order?->customer_name,
            'order_info' => $orderInfo, 'operation_notes' => app(OperationNoteService::class)->forShipmentStation($shipment, 'packing'),
            'ready_lines' => $readyLines, 'active_packing_operations' => $activePackOps,
            'route_blockers' => $this->routeBlockers($shipment),
            'labor_summary' => $this->formatLaborSummary($firstPackOp['participants'] ?? [], $firstPackOp['my']['timing'] ?? false)];
    }

    private function dispatchStation(string $keyword, int $page, int $perPage, int $actorId): array
    {
        $paginator = $this->loadStationShipments(SalesShipment::query()->whereIn('id', $this->stationShipmentIds('dispatch', $keyword)))
            ->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $this->preloadStationNotes($paginator->getCollection());
        $paginator->setCollection($paginator->getCollection()->map(fn ($shipment) => $this->dispatchShipmentRow($shipment, $actorId)));
        return $paginator->toArray();
    }

    private function preloadStationNotes(Collection $shipments): void
    {
        app(OperationNoteService::class)->preloadShipments($shipments);
        app(\App\Services\Erp\Manufacturing\OrderBrief::class)->preload($shipments->pluck('sales_order_id')->filter()->all());
    }

    private function pickDetail(int $id, int $actorId): array
    {
        // 列表返回 pick_task_id；不能把任务 ID 与发货行 ID 混用，否则同号时可能打开另一条业务。
        $task = \App\Models\Erp\ShipmentPickTask::query()->findOrFail($id);
        $line = SalesShipmentLine::query()->with(['shipment.order', 'orderLine', 'item'])->findOrFail($task->shipment_line_id);
        $shipment = $line->shipment;
        $orderInfo = $shipment?->sales_order_id ? app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id, $line->sales_order_line_id ? (int) $line->sales_order_line_id : null) : null;
        $notes = $shipment ? app(OperationNoteService::class)->forShipmentStation($shipment, 'pick', array_filter([(int) $line->sales_order_line_id]), null, $task) : ['sales_note' => null, 'supervisor_note' => null];
        $pickProj = app(ShipmentPickTaskService::class)->projection($task, $actorId);
        $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
        $serialNos = $serialIds === [] ? [] : InventorySerial::query()->whereIn('id', $serialIds)->pluck('serial_no')->all();
        $whName = $line->warehouse_id ? DB::table('erp_warehouses')->where('id', $line->warehouse_id)->value('warehouse_name') : null;
        $locName = $line->location_id ? DB::table('erp_locations')->where('id', $line->location_id)->value('location_name') : null;
        $stagingLocations = DB::table('erp_locations as l')->join('erp_warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->where('l.location_purpose', 'shipping_staging')->whereIn('l.status', ['enabled', 'active'])->whereIn('w.status', ['enabled', 'active'])
            ->orderByRaw('l.warehouse_id = ? DESC', [(int) $line->warehouse_id])->orderBy('l.id')
            ->limit(10)->get(['l.id', 'l.location_code', 'l.location_name', 'w.warehouse_name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'location_code' => $r->location_code, 'label' => $r->warehouse_name.' · '.$r->location_name.' ('.$r->location_code.')'])->all();

        return [
            'station' => 'pick',
            'pick_task_id' => (int) $task->id,
            'shipment_id' => (int) $line->shipment_id,
            'shipment_line_id' => (int) $line->id,
            'shipment_no' => $shipment?->shipment_no,
            'shipment_version' => (int) ($shipment?->business_version ?? 0),
            'sales_order_id' => (int) ($shipment?->sales_order_id ?? 0),
            'order_info' => $orderInfo,
            'operation_notes' => $notes,
            'item_id' => (int) $line->item_id,
            'item_code' => $line->item?->item_code,
            'item_name' => $line->orderLine?->product_name ?: ($line->orderLine?->item_name ?: $line->item?->item_name),
            'sku_name' => $line->orderLine?->sku_name,
            'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
            'base_qty' => (string) $line->base_qty,
            'batch_no' => $line->batch_no,
            'serial_nos' => $serialNos,
            'source_location_text' => trim(($whName ?: '').($locName ? ' · '.$locName : ''), ' ·') ?: '默认库位',
            'staging_locations' => $stagingLocations,
            'default_staging_location_id' => $stagingLocations[0]['id'] ?? null,
            'pick_task' => $pickProj,
            ...app(ShipmentPickSerialService::class)->projection($line),
        ];
    }

    private function waterTestDetail(int $operationId, int $actorId): array
    {
        $op = ShipmentPackingOperation::query()->where('shipment_operation_type_snapshot', 'water_test')->with('shipment')->findOrFail($operationId);
        return ['station' => 'water_test'] + $this->packing->projection($op, $actorId);
    }

    private function packDetail(int $shipmentId, int $actorId): array
    {
        $shipment = $this->loadStationShipments(SalesShipment::query())->findOrFail($shipmentId);
        $this->preloadStationNotes(collect([$shipment]));
        return ['station' => 'pack'] + $this->packShipmentRow($shipment, $actorId);
    }

    private function dispatchDetail(int $shipmentId, int $actorId): array
    {
        $shipment = $this->loadStationShipments(SalesShipment::query())->findOrFail($shipmentId);
        $this->preloadStationNotes(collect([$shipment]));
        return ['station' => 'dispatch'] + $this->dispatchShipmentRow($shipment, $actorId);
    }

    private function dispatchShipmentRow(SalesShipment $shipment, int $actorId): array
    {
        $eligiblePackageIds = $this->readyDispatchPackageIds($shipment);
        $contentsByPackage = $shipment->packingContents->groupBy('package_id');
        $serialNos = InventorySerial::query()->whereIn('id', $shipment->lines
            ->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])
            ->merge($shipment->packingContents->flatMap(fn ($content) => $content->serial_snapshot['inventory_serial_ids'] ?? []))
            ->unique()->values()->all())->pluck('serial_no', 'id');
        $packages = collect($this->packing->dispatchablePackages($shipment))
            ->filter(fn ($p) => in_array((int) $p['id'], $eligiblePackageIds, true))
            ->map(fn ($p) => $p + ['serial_nos' => $contentsByPackage->get($p['id'], collect())
                ->flatMap(fn ($content) => $content->serial_snapshot['inventory_serial_ids'] ?? [])
                ->map(fn ($id) => $serialNos[$id] ?? null)->filter()->unique()->values()->all()])->values()->all();
        $shipment->loadMissing('lines.item');
        $directLines = $this->directDispatchLines($shipment)->map(fn ($line) => [
            'shipment_line_id' => (int) $line->id,
            'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
            'item_code' => $line->item?->item_code,
            'batch_no' => $line->batch_no,
            'serial_nos' => collect($line->serial_snapshot['inventory_serial_ids'] ?? [])
                ->map(fn ($id) => $serialNos[$id] ?? null)->filter()->values()->all(),
            'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
            'base_qty' => (string) $line->base_qty,
        ])->values()->all();

        $loadingLabor = $this->loadingLaborProjection($shipment, array_column($packages, 'id'), $actorId);
        $laborSummary = $this->formatLaborSummary($loadingLabor['participants'] ?? [], $loadingLabor['my']['timing'] ?? false);
        $packedLabor = DB::table('erp_shipment_packing_labor_sessions as labor')
            ->join('erp_shipment_packing_operations as op', 'op.id', '=', 'labor.operation_id')
            ->leftJoin('erp_legacy_admin_users as emp', 'emp.legacy_id', '=', 'labor.employee_legacy_id')
            ->where('op.shipment_id', $shipment->id)->where('op.shipment_operation_type_snapshot', 'packing')->where('op.status', '!=', 'CANCELLED')
            ->whereNotNull('labor.ended_at')->groupBy('labor.employee_legacy_id', 'emp.nickname', 'emp.username')
            ->selectRaw('emp.nickname, emp.username, SUM(labor.actual_labor_minutes) as minutes')->get();
        $packText = $packedLabor->isEmpty() ? '' : '打包 '.round((float) $packedLabor->sum('minutes') / 60, 1).'h（'.$packedLabor->map(fn ($p) => $p->nickname ?: $p->username)->filter()->implode('、').'） · ';
        $laborSummary['text'] = $packText.'装车 '.$laborSummary['text'];
        return [
            'sales_order_id' => (int) $shipment->sales_order_id,
            'sales_order_no' => $shipment->order?->sales_order_no,
            'customer_name' => $shipment->order?->customer_name,
            'shipment_id' => (int) $shipment->id,
            'shipment_no' => $shipment->shipment_no,
            'business_version' => (int) $shipment->business_version,
            'carrier_name' => $shipment->carrier_name_snapshot,
            'tracking_no' => $shipment->tracking_no,
            'order_info' => $shipment->sales_order_id ? app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id) : null,
            'operation_notes' => app(OperationNoteService::class)->forShipmentStation($shipment, 'loading'),
            'ready_packages' => $packages,
            'direct_lines' => $directLines,
            'route_blockers' => $this->routeBlockers($shipment),
            'loading_labor' => $loadingLabor,
            'labor_summary' => $laborSummary,
        ];
    }

    private function loadingLaborProjection(SalesShipment $shipment, array $packageIds, int $actorId): array
    {
        $ops = ShipmentPackingOperation::query()->with(['participants', 'laborSessions'])
            ->where('shipment_id', $shipment->id)
            ->when($packageIds !== [], fn ($q) => $q->whereIn('package_id', $packageIds))
            ->where('shipment_operation_type_snapshot', 'loading')
            ->where('status', '!=', 'CANCELLED')
            ->get();
        if ($ops->isEmpty()) {
            return ['participants' => [], 'my' => ['is_participant' => false, 'timing' => false, 'started_at' => null, 'closed_minutes' => 0]];
        }
        $sessions = $ops->flatMap->laborSessions;
        $closedByEmp = $sessions->whereNotNull('ended_at')->groupBy('employee_legacy_id')
            ->map(fn ($rows) => round((float) $rows->sum('actual_labor_minutes'), 2));
        $activeByEmp = $sessions->where('status', 'ACTIVE')->keyBy('employee_legacy_id');
        $byEmp = [];
        foreach ($ops->flatMap->participants->where('is_active', true) as $p) {
            $eid = (int) $p->employee_legacy_id;
            $act = $activeByEmp->get($eid);
            $byEmp[$eid] ??= [
                'employee_legacy_id' => $eid,
                'name' => $p->employee_name_snapshot,
                'role' => $p->role,
                'is_active' => true,
                'actual_labor_minutes' => number_format((float) ($closedByEmp[$eid] ?? 0), 2, '.', ''),
                'is_timing' => $act !== null,
                'started_at' => $act?->started_at?->toIso8601String(),
            ];
        }
        $myAct = $activeByEmp->get($actorId);
        return [
            'media' => $ops->flatMap(fn ($op) => $op->media ?? [])->unique('path')->values()->all(),
            'can_start' => $ops->contains(fn ($op) => $op->status !== 'COMPLETED'),
            'operations' => $ops->map(fn ($op) => ['id' => (int) $op->id, 'package_id' => (int) $op->package_id, 'owner_id' => (int) $op->owner_legacy_id, 'status' => $op->status])->all(),
            'operation_ids' => $ops->pluck('id')->map('intval')->all(),
            'participants' => array_values($byEmp),
            'my' => [
                'is_participant' => isset($byEmp[$actorId]),
                'role' => $byEmp[$actorId]['role'] ?? null,
                'timing' => $myAct !== null,
                'started_at' => $myAct?->started_at?->toIso8601String(),
                'active_package_id' => $myAct ? (int) $ops->firstWhere('id', $myAct->operation_id)?->package_id : null,
                'closed_minutes' => (float) ($closedByEmp[$actorId] ?? 0),
            ],
        ];
    }

    private function formatLaborSummary(array $participants, bool $myTiming): array
    {
        if ($participants === []) return ['timing' => false, 'text' => '未开始'];
        $anyTiming = $myTiming || collect($participants)->contains(fn ($p) => ! empty($p['is_timing']));
        $parts = collect($participants)->map(function ($p): string {
            $mins = (float) ($p['actual_labor_minutes'] ?? 0);
            $hm = $mins >= 60 ? round($mins / 60, 1).'h' : ((int) round($mins)).'m';
            return ($p['name'] ?? '').($mins > 0 ? ' '.$hm : (! empty($p['is_timing']) ? ' 计时中' : ''));
        })->filter()->values()->all();
        return ['timing' => $anyTiming, 'text' => $parts !== [] ? implode(' · ', $parts) : '已接单'];
    }

    private function canOperateLoading(ShipmentPackingOperation $op, object $actor): bool
    {
        $auth = app(AuthContextService::class);
        if ($auth->isSuperAdmin($actor)) return true;
        if (! array_intersect(self::executionPermissions('dispatch'), $auth->permissionCodes($actor))) return false;
        if (! $op->operation_id) return true;
        $workers = ProductionOperationWorker::query()->where('operation_id', $op->operation_id)->pluck('employee_legacy_id')->map(fn ($v) => (int) $v)->all();
        return $workers === [] || in_array((int) $actor->legacy_id, $workers, true);
    }

    private function routeBlockers(SalesShipment $shipment): array
    {
        return $shipment->lines->filter(fn ($line) => $this->packing->requiresRouteSelection($line))
            ->map(fn ($line) => ['shipment_line_id' => (int) $line->id,
                'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
                'message' => ShipmentPackingApplicationService::MISSING_SHIPMENT_ROUTE])->values()->all();
    }

    /**
     * 校验协同同伴资格（防无资格账号混入提成分摊）：
     * 1）必须是在职启用账号；
     * 2）具备对应操作权限（打包需包装执行权限；发运需包装执行或发货权限）；
     * 3）属于有效业务员档案（生产工人或仓管员）；
     * 4）若目标工序配置了指定可操作人员白名单，则必须在列。
     */
    public function resolveCompanions(array $ids, int $actorId, array $operationIds = [], array $anyPermCodes = [], array $staffTypes = ['production_worker']): Collection
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0 && $id !== $actorId)));
        if ($clean === []) return collect();
        $users = $this->eligiblePeople($operationIds, $anyPermCodes, $staffTypes)->whereIn('legacy_id', $clean)
            ->orderBy('legacy_id')->lockForUpdate()->get();
        if ($users->count() !== count($clean)) $this->fail('所选协同人员须在职、具备本工位执行权限及有效业务员档案，并在配置的工序人员范围内。');
        return $users;
    }

    public static function executionPermissions(string $station): array
    {
        return match ($station) {
            'pick' => ['sales_order.shipment.post', 'sales_order.shipment.packing.execute', 'inventory.outbound.execute'],
            'dispatch' => ['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute'],
            default => ['sales_order.shipment.packing.execute'],
        };
    }

    public function workstationPeople(array $filters, object $actor): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        return $this->eligiblePeople(
            $this->targetOperationIds($filters),
            self::executionPermissions($filters['station']),
            $filters['station'] === 'pack' ? ['production_worker'] : ['warehouse', 'production_worker']
        )->where('legacy_id', '!=', $actor->legacy_id)
            ->when($keyword !== '', fn ($q) => $q->where(fn ($names) => $names
                ->where('username', 'like', '%'.$keyword.'%')->orWhere('nickname', 'like', '%'.$keyword.'%')))
            ->orderBy('legacy_id')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))),
                ['legacy_id', 'username', 'nickname'], 'page', max(1, (int) ($filters['page'] ?? 1)));
    }

    /** 候选与提交使用相同的路线节点和包装方案，多个白名单取交集。 */
    private function targetOperationIds(array $filters): array
    {
        $ids = array_filter([(int) ($filters['operation_id'] ?? 0)]);
        if ($filters['station'] === 'pick') return $ids;
        $lineIds = array_values(array_unique(array_map('intval', $filters['shipment_line_ids'] ?? [])));
        $packageIds = array_values(array_unique(array_map('intval', $filters['package_ids'] ?? [])));
        $shipmentId = (int) ($filters['shipment_id'] ?? 0);
        if (! $shipmentId && ($lineIds || $packageIds)) {
            $owners = SalesShipmentLine::query()->whereIn('id', $lineIds)->pluck('shipment_id')
                ->merge(SalesShipmentPackage::query()->whereIn('id', $packageIds)->pluck('shipment_id'))->unique();
            if ($owners->count() !== 1) $this->fail('请选择同一发货单的明细或包裹。');
            $shipmentId = (int) $owners->first();
        }
        if (! $shipmentId) return $ids;
        $shipment = SalesShipment::query()->findOrFail($shipmentId);
        $type = $filters['station'] === 'pack' ? 'packing' : 'loading';
        if ($packageIds !== [] || $lineIds === []) {
            $packages = $shipment->packages()->whereNotIn('package_status', ['cancelled', 'shipped'])
                ->when($packageIds !== [], fn ($q) => $q->whereIn('id', $packageIds))->pluck('id');
            if ($packageIds !== [] && $packages->count() !== count($packageIds)) $this->fail('所选包裹不存在、已取消或不属于本发货单。');
            $ids = array_merge($ids, $shipment->packingOperations()->whereIn('package_id', $packages)
                ->where('shipment_operation_type_snapshot', $type)->where('status', '!=', 'CANCELLED')
                ->when($type === 'packing', fn ($q) => $q->where('status', '!=', 'COMPLETED'))->pluck('operation_id')->all());
        }
        $lines = $packageIds !== [] && $lineIds === [] ? collect() : $shipment->lines()->current()->where('line_status', 'prepared')
            ->when($lineIds !== [], fn ($q) => $q->whereIn('id', $lineIds))->get();
        if ($lineIds !== [] && $lines->count() !== count($lineIds)) $this->fail('所选明细不存在、未移待发区或不属于本发货单。');
        foreach ($lines as $line) {
            if ($type === 'loading') {
                $existingPackages = $shipment->packingContents()->current()->where('shipment_line_id', $line->id)->pluck('package_id');
                $existingOps = $shipment->packingOperations()->whereIn('package_id', $existingPackages)
                    ->where('shipment_operation_type_snapshot', 'loading')->where('status', '!=', 'CANCELLED')->pluck('operation_id');
                if ($existingOps->isNotEmpty()) { $ids = array_merge($ids, $existingOps->all()); continue; }
            }
            $route = $line->packing_routing_snapshot;
            if ($line->packing_source_snapshot === null) $route = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null;
            $nodes = $this->shipmentNodes($route);
            if ($type === 'packing') {
                $packingNodes = $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
                $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique();
                $schemeId = (int) ($filters['packaging_scheme_id'] ?? 0);
                if (! $schemeId && $schemes->count() > 1) $this->fail('请先选择包装方案，再选择本次协同人员。');
                if ($schemeId && $schemes->isNotEmpty() && ! $schemes->contains($schemeId)) $this->fail('所选包装方案不属于该产品的冻结路线。');
                $nodes = $this->nodesFromPacking($nodes, $schemeId ?: ($schemes->first() ? (int) $schemes->first() : null))
                    ->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
            } else {
                if ($nodes->isEmpty() && $this->packing->isDirectDispatchableAccessory($line)) $nodes = collect([$this->packing->directLoadingNode()]);
                $nodes = $nodes->where('shipment_operation_type', 'loading');
            }
            $ids = array_merge($ids, $nodes->pluck('operation_id')->all());
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /** 候选列表与提交共用资格条件，先筛选再分页，不能分页后剔除无权限人员。 */
    private function eligiblePeople(array $operationIds, array $permissions, array $staffTypes): \Illuminate\Database\Query\Builder
    {
        $users = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active']);
        if ($permissions !== []) {
            $permitted = DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                ->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'r.id')
                ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('r.enabled', true)->where('p.enabled', true)->whereIn('p.code', $permissions)->select('ur.user_legacy_id');
            $admins = DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                ->where('r.enabled', true)->where('r.code', 'admin')->select('ur.user_legacy_id');
            $users->where(fn ($q) => $q->whereIn('legacy_id', $permitted)->orWhereIn('legacy_id', $admins)
                ->orWhere('username', 'admin')->orWhereJsonContains('auth_group_names', 'Admin group'));
        }
        if ($staffTypes !== []) {
            $staff = app(BusinessStaffService::class);
            $staff->ensureBackfilled();
            $users->where(function ($types) use ($staffTypes, $staff): void {
                foreach ($staffTypes as $type) $types->orWhere(fn ($q) => $staff->applyActive($q, $type));
            });
        }
        foreach (array_unique(array_filter(array_map('intval', $operationIds))) as $opId) {
            $users->where(fn ($q) => $q
                ->whereNotExists(fn ($configured) => $configured->selectRaw('1')->from('erp_production_operation_workers')->where('operation_id', $opId))
                ->orWhereIn('legacy_id', ProductionOperationWorker::query()->where('operation_id', $opId)->select('employee_legacy_id')));
        }
        return $users;
    }

    private function shipmentNodes(?array $route): Collection
    {
        return collect($route['operations'] ?? [])
            ->filter(fn ($n) => ($n['execution_context'] ?? 'production') === 'shipment')
            ->sortBy('sequence')->values();
    }

    private function nodesFromPacking(Collection $sortedShipmentNodes, ?int $schemeId): Collection
    {
        $started = false;
        $out = [];
        foreach ($sortedShipmentNodes as $node) {
            $type = $node['shipment_operation_type'] ?? 'packing';
            if ($type === 'packing') {
                $started = true;
                if ($schemeId !== null && (int) ($node['packaging_scheme_id'] ?? 0) !== $schemeId) continue;
                $out[] = $node;
            } elseif ($started) {
                $out[] = $node;
            }
        }
        return collect($out)->values();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['shipment' => $message]);
    }
}
