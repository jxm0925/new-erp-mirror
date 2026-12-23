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
use App\Services\Erp\Inventory\InventoryTransferService;
use App\Services\Erp\Manufacturing\BomOptionDisplay;
use App\Services\Erp\Manufacturing\WorkshopReferenceService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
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
        $scope = $this->stationScope($actor);
        $includeCounts = ! empty($filters['include_counts']);
        // 徽标沿用全工位计数；有关键词时共用未过滤候选集，不能把搜索 total 当成全局徽标。
        $candidateIds = in_array($station, ['pack', 'dispatch'], true)
            ? $this->stationShipmentIds($station, $includeCounts ? '' : $keyword, $scope) : null;

        $res = match ($station) {
            'pick' => $this->pickStation($keyword, $page, $perPage, $me, $scope),
            'water_test' => $this->waterTestStation($keyword, $page, $perPage, $me, $scope),
            'pack' => $this->packStation($keyword, $page, $perPage, $me, $candidateIds, $scope),
            'dispatch' => $this->dispatchStation($keyword, $page, $perPage, $me, $candidateIds, $scope),
            default => $this->fail('不支持的工位类型。'),
        };
        if ($includeCounts) {
            $known = $candidateIds !== null ? [$station => count($candidateIds)] : ($keyword === '' ? [$station => (int) $res['total']] : []);
            $res['station_counts'] = $this->stationCounts($actor, $known);
        }
        return $res;
    }

    /** 四工位实时待办计数（供小程序 Hub 与四工位页签徽标展示）。 */
    public function stationCounts(object $actor, array $known = []): array
    {
        $scope = $this->stationScope($actor);
        return [
            'pick' => $known['pick'] ?? $this->pickQuery($scope)->count(),
            'water_test' => $known['water_test'] ?? $this->waterTestQuery($scope)->count(),
            'pack' => $known['pack'] ?? count($this->stationShipmentIds('pack', '', $scope)),
            'dispatch' => $known['dispatch'] ?? count($this->stationShipmentIds('dispatch', '', $scope)),
        ];
    }

    /** 四工位单据详情（F5 未开始 / F6 计时中）。 */
    public function workstationDetail(string $station, int $id, object $actor, ?array $selectedOperation = null, ?int $dispatchId = null): array
    {
        $me = (int) $actor->legacy_id;
        $scope = $this->stationScope($actor);
        // selectedOperation 只能来自控制器已校验归属及人员权限的单条投影。
        if ($selectedOperation) $selectedOperation = $this->withContentDetails($selectedOperation);
        $detail = match ($station) {
            'pick' => $this->pickDetail($id, $me, $scope),
            'water_test' => $selectedOperation ? ['station' => 'water_test'] + $selectedOperation : $this->waterTestDetail($id, $me, $scope),
            'pack' => $this->packDetail($id, $me, $selectedOperation, $scope),
            'dispatch' => $this->dispatchDetail($id, $me, $scope, $selectedOperation, $dispatchId),
            default => $this->fail('不支持的工位类型。'),
        };
        $active = $station === 'pack' ? ($detail['active_packing_operations'] ?? []) : ($detail['loading_labor']['operations'] ?? []);
        if ($selectedOperation && $station !== 'water_test' && !collect($active)->contains('id', $selectedOperation['id'])) {
            $detail['history_operation'] = $selectedOperation;
        }
        if ($station === 'pick' || $station === 'water_test') {
            $detail['completed'] = ($station === 'pick' ? $detail['pick_task']['status'] : $detail['status']) === 'COMPLETED';
            if ($detail['completed']) {
                $detail['next_step'] = $this->nextAfterPreparation((int) $detail['shipment_id'], $station, $scope,
                    $station === 'pick' ? [$detail['shipment_line_id']] : []);
            }
        }
        return $detail + ['next_step' => null];
    }

    private function nextAfterPreparation(int $shipmentId, string $station, array $scope, array $lineIds): ?array
    {
        $shipment = $this->loadStationShipments(SalesShipment::query())->find($shipmentId);
        if (! $shipment) return null;
        return $this->nextStep($shipment, $station, $this->stationReadFacts(collect([$shipment]), false, $scope), $lineIds);
    }

    /** 仅在本步完成后调用。沿用工位的可见范围与就绪判定，不能为查下一步而建作业或补包裹。 */
    private function nextStep(SalesShipment $shipment, string $station, array $facts, array $preferredLineIds = []): ?array
    {
        if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped', 'outbound_posted'], true)) return null;
        $id = (int) $shipment->id;
        $scope = $facts['scope'];
        if ($station === 'pick' || $station === 'water_test') {
            $contents = $shipment->packingContents->whereIn('shipmentLine.line_status', ['prepared', 'outbound_posted']);
            $contentIds = $contents->pluck('id')->all();
            $preferred = $contents->whereIn('shipment_line_id', $preferredLineIds)->pluck('id')->all();
            $water = $shipment->packingOperations->where('shipment_operation_type_snapshot', 'water_test')
                ->whereIn('status', ['READY', 'IN_PROGRESS', 'WAIT_QUALITY'])
                ->filter(fn ($op) => isset($scope['operation_ids'][$op->id]) && array_intersect($op->packing_content_ids ?? [], $contentIds))
                ->sortBy('id');
            $op = $water->first(fn ($op) => array_intersect($op->packing_content_ids ?? [], $preferred)) ?? $water->first();
            if ($op) return ['station' => 'water_test', 'id' => (int) $op->id, 'label' => '试水', 'button_text' => '下一步：去试水'];
        }

        if ($station !== 'dispatch' && $shipment->shipment_status !== 'outbound_posted') {
            $active = $this->activePackingOperations($shipment, $scope);
            $packing = $active->firstWhere('status', '!=', 'WAITING') ?? $active->first();
            if ($packing) {
                $step = ['station' => 'pack', 'id' => $id, 'label' => '打包', 'button_text' => '下一步：去打包'];
                if ($station === 'pack') $step['operation_id'] = (int) $packing->id;
                return $step;
            }
            // 可随主件合包的免打包配件也出现在 ready_lines 中，单独剩下时不能拿它新建包裹。
            $lines = $facts['lines'][$id] ?? $this->readyPackingLines($shipment, $facts['sources'], $scope);
            if ($lines->contains(fn ($line) => $this->packingNodesInScope($facts['sources'][$line->id]['station_nodes'], $scope)->isNotEmpty())) {
                return $station === 'pack'
                    ? ['station' => 'pack', 'id' => $id, 'label' => '继续打包', 'button_text' => '下一步：继续打包', 'same_page_new_package' => true]
                    : ['station' => 'pack', 'id' => $id, 'label' => '打包', 'button_text' => '下一步：去打包'];
            }
        }

        if ($station === 'dispatch' && $shipment->shipment_status !== 'partially_shipped') return null;
        $direct = $station === 'dispatch' ? $facts['lines'][$id] : $this->directDispatchLines($shipment, $facts['sources'], $scope);
        if ($direct->isEmpty() && ($facts['eligible_packages'][$id] ?? $this->readyDispatchPackageIds($shipment, null, $scope)) === []) return null;
        return $station === 'dispatch'
            ? ['station' => 'dispatch', 'id' => $id, 'label' => '继续发运', 'button_text' => '继续发运剩余包裹']
            : ['station' => 'dispatch', 'id' => $id, 'label' => '发运', 'button_text' => '下一步：去发运'];
    }

    public function visibleReferenceLine(int $lineId, object $actor): SalesShipmentLine
    {
        $scope = $this->stationScope($actor);
        abort_unless(in_array(true, $scope['stations'], true), 403, '没有发货工位查看权限。');

        // 已出库、已发运的有效行仍可回看。历史参与和质检记录不能绕过当前仓库范围。
        $line = SalesShipmentLine::query()->current()->with(['shipment', 'orderLine.order'])->findOrFail($lineId);
        abort_unless($this->lineInScope($line, $scope), 403, '该发货行不在当前账号的仓库范围内。');
        abort_unless($line->shipment && $line->shipment->shipment_status !== 'cancelled', 404, '发货单不存在或已取消。');
        return $line;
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

        $result = $this->commands->run('workstation_pick_and_stage', $orderId, $payload, $actor, function () use ($payload, $actor, $operator, $commandId, $stagingLocationId, $orderId, $shipmentId): array {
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
        // 幂等重放只复用原移库凭据，下一步按此刻的作业和仓库权限重新读取。
        $result['next_step'] = $this->nextAfterPreparation((int) $result['shipment_id'], 'pick', $this->stationScope($actor), $result['staged_line_ids']);
        return $result;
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
            $scope = $this->stationScope($actor);
            if (! $lines->every(fn ($line) => $this->lineInScope($line, $scope))) $this->fail('所选打包商品不在当前账号的仓库范围内。');

            $schemeId = isset($payload['packaging_scheme_id']) && $payload['packaging_scheme_id'] !== '' ? (int) $payload['packaging_scheme_id'] : null;
            $hasMainPacking = $this->hasMainPacking($lines);
            $resolvedNodesByLine = [];
            $oldPackageIds = [];

            foreach ($lines as $line) {
                if ($line->line_status !== 'prepared') $this->fail('只有已移至待发区的产品才能开始打包。');
                $route = $line->packing_routing_snapshot;
                $shipmentNodes = $this->shipmentNodes($route);
                $packingNodes = $shipmentNodes->filter(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')->values();
                $direct = ! empty($route['direct_accessory']);
                if ($direct && ! $this->packing->isDirectDispatchableAccessory($line)) $this->fail(ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE);
                $loadingOnly = $this->onlyLoading($shipmentNodes) && ($direct || $this->packing->isDirectDispatchableAccessory($line));
                if ($packingNodes->isEmpty() && ! $loadingOnly) $this->fail('所选产品所在路线没有打包工序，请先核对发货工艺路线。');

                // 检查该行前置试水作业是否已完成、以及是否已有未取消的打包作业。
                $existingContents = ShipmentPackingContent::query()->where('shipment_id', $shipment->id)
                    ->where('shipment_line_id', $line->id)
                    ->whereHas('package', fn ($q) => $q->where('package_status', '!=', 'cancelled'))
                    ->get();
                $lineOperations = collect();
                foreach ($existingContents as $content) {
                    $ops = ShipmentPackingOperation::query()->where('package_id', $content->package_id)
                        ->where('status', '!=', 'CANCELLED')
                        ->whereJsonContains('packing_content_ids', (int) $content->id)->get();
                    $lineOperations = $lineOperations->concat($ops);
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

                // 与待打包列表一致：冻结路线中的每一道试水都必须存在且全部完成。
                foreach ($shipmentNodes->where('shipment_operation_type', 'water_test') as $node) {
                    $water = $lineOperations->where('shipment_operation_type_snapshot', 'water_test')
                        ->where('routing_operation_id', $node['routing_operation_id']);
                    if ($water->isEmpty() || ! $water->every(fn ($op) => $op->status === 'COMPLETED'))
                        $this->fail('所选设备须先完成全部试水工序并合格，再开始打包。');
                }

                // 有正式打包路线才借用主件的整条作业链。单独选择新版兜底件时，按自身默认包装开工。
                $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique()->values();
                $defaultPacking = $direct && $schemes->isEmpty();
                if ($loadingOnly || ($hasMainPacking && $defaultPacking)) {
                    $resolvedNodesByLine[$line->id] = ['route' => $route + ['mixed_accessory' => true],
                        'accessory' => true, 'loading_nodes' => $direct ? collect() : $shipmentNodes];
                    continue;
                }
                if ($defaultPacking && $schemeId) $this->fail('所选包装方案不在该产品冻结路线允许的包装方案内。');
                $lineSchemeId = $defaultPacking ? null : $schemeId;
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
                    // 作业完成仍覆盖全部合箱物品；包材参考量另按 mixed_accessory 排除借用工序的配件。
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
                        if (! $scope['super'] && ! ShipmentPackingApplicationService::forConfiguredWorker(ShipmentPackingOperation::query()->whereKey($op->id), $actorId)->exists()) {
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
     * - 调用权威 ShipmentDispatchApplicationService::dispatchFromPacking 完成收款校验与正式销售出库扣库。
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
                    if (! $this->onlyLoading($nodes)) $this->fail('该明细包含试水或打包工序，请先完成前置工序再发运。');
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
            // 工位只补现场参与人和附件；装车完成、停表与逐台结果由统一发运事务收口。
            $loadingOps = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)
                ->whereIn('package_id', $packageIds)
                ->where('shipment_operation_type_snapshot', 'loading')
                ->where('status', '!=', 'CANCELLED')
                ->orderBy('id')->lockForUpdate()->get();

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
                if ($media !== []) $op->media = array_merge($op->media ?? [], $media);
                if ($op->status !== 'COMPLETED') {
                    $op->fill([
                        'owner_legacy_id' => $op->owner_legacy_id ?: $actorId,
                        'claimed_at' => $op->claimed_at ?: $now,
                    ])->save();
                    if (! $op->participants()->where('employee_legacy_id', $actorId)->where('is_active', true)->exists())
                        $this->packing->recordParticipant($op, $actor, (int) $op->owner_legacy_id === $actorId ? 'OWNER' : 'COLLABORATOR', $actorId);
                    foreach ($companions as $companion) {
                        $this->packing->recordParticipant($op, $companion, 'COLLABORATOR', $actorId);
                    }
                } elseif ($media !== []) {
                    $op->save();
                }
            }

            // 同步已满足前置条件的包裹状态为 packed。
            $shipment->packages()->whereIn('id', $packageIds)->where('package_status', 'packing')->update(['package_status' => 'packed']);

            $dispatch = app(ShipmentDispatchApplicationService::class)->dispatchFromPacking($shipment, [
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
                        || ! $this->onlyLoading($this->shipmentNodes($line->packing_routing_snapshot))) {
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

            return $this->dispatchDetail((int) $shipment->id, $actorId, $this->stationScope($actor)) + ['selected_package_ids' => $packageIds];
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
            return $this->dispatchDetail((int) $shipment->id, $actorId, $this->stationScope($actor));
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
            return $this->dispatchDetail((int) $shipment->id, $actorId, $this->stationScope($actor));
        });
    }

    private function stationScope(object $actor): array
    {
        $auth = app(AuthContextService::class);
        $super = $auth->isSuperAdmin($actor);
        $permissions = $auth->permissionCodes($actor);
        $readPermissions = [
            'pick' => ['sales_order.shipment.post', 'sales_order.shipment.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view', 'inventory.outbound.execute'],
            'water_test' => ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view'],
            'pack' => ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view'],
            'dispatch' => ['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view'],
        ];
        return ['actor_id' => (int) $actor->legacy_id, 'super' => $super, 'all' => $auth->dataScope($actor) === 'all',
            'warehouse_ids' => $super ? null : InventoryTransferService::warehouseIds($actor),
            'quality' => in_array('sales_order.shipment.packing.quality', $permissions, true),
            'show_route_blockers' => $super || $auth->dataScope($actor) === 'all' || in_array('sales_order.shipment.packing.configure', $permissions, true),
            'stations' => array_map(fn ($codes) => $super || array_intersect($codes, $permissions) !== [], $readPermissions),
            // 未指定人员的工序开放；all 数据范围也不能跳过已配置的执行白名单。
            'excluded_operation_ids' => $super ? [] : ProductionOperationWorker::query()
                ->whereNotIn('operation_id', ProductionOperationWorker::query()->where('employee_legacy_id', $actor->legacy_id)->select('operation_id'))
                ->distinct()->pluck('operation_id')->map('intval')->all()];
    }

    public function pendingPickCount(object $actor): int
    {
        return $this->pickQuery($this->stationScope($actor))->count();
    }

    private function pickQuery(array $scope)
    {
        return SalesShipmentLine::query()->current()->where('line_status', 'pending_outbound')
            ->when(! $scope['stations']['pick'], fn ($query) => $query->whereRaw('1 = 0'))
            ->when($scope['warehouse_ids'] !== null, fn ($query) => $query->whereIn('warehouse_id', $scope['warehouse_ids']))
            ->whereHas('shipment', fn ($query) => $query->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped']));
    }

    private function waterTestQuery(array $scope)
    {
        return $this->scopeOperations(ShipmentPackingOperation::query(), $scope)
            ->when(! $scope['stations']['water_test'], fn ($query) => $query->whereRaw('1 = 0'))
            ->where('shipment_operation_type_snapshot', 'water_test')->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->whereHas('shipment', fn ($query) => $query->whereIn('shipment_status', ['prepared', 'partially_shipped', 'outbound_posted']));
    }

    private function scopeOperations($query, array $scope)
    {
        if ($scope['super']) return $query;
        $actorId = $scope['actor_id'];
        if ($scope['warehouse_ids'] !== null) {
            // 齐套投影会展示整包物品，合包中有越仓内容时不能只放行其中一道作业。
            $query->whereExists(fn ($content) => $content->selectRaw('1')->from('erp_shipment_packing_contents as scoped_content')
                ->join('erp_sales_shipment_lines as scoped_line', 'scoped_line.id', '=', 'scoped_content.shipment_line_id')
                ->whereColumn('scoped_content.package_id', 'erp_shipment_packing_operations.package_id')
                ->whereNotIn('scoped_line.line_status', ['cancelled', 'replaced'])->whereIn('scoped_line.warehouse_id', $scope['warehouse_ids']))
                ->whereNotExists(fn ($content) => $content->selectRaw('1')->from('erp_shipment_packing_contents as foreign_content')
                    ->join('erp_sales_shipment_lines as foreign_line', 'foreign_line.id', '=', 'foreign_content.shipment_line_id')
                    ->whereColumn('foreign_content.package_id', 'erp_shipment_packing_operations.package_id')
                    ->whereNotIn('foreign_line.line_status', ['cancelled', 'replaced'])->whereNotIn('foreign_line.warehouse_id', $scope['warehouse_ids']));
        }
        $history = fn ($inspected) => $inspected->selectRaw('1')->from('erp_shipment_serial_results as station_result')
            ->whereColumn('station_result.operation_id', 'erp_shipment_packing_operations.id')->where('station_result.inspected_by_legacy_id', $actorId);
        $query->where(fn ($visible) => $visible->where(fn ($eligible) => ShipmentPackingPolicy::forConfiguredWorker($eligible, $actorId))
            ->orWhereHas('participants', fn ($person) => $person->where('employee_legacy_id', $actorId))
            ->orWhere('inspected_by_legacy_id', $actorId)->orWhereExists($history));
        if (! $scope['all']) $query->where(fn ($visible) => $visible
            ->where(fn ($ready) => app(ShipmentPackingKittingService::class)->preparationCandidates($ready)->whereNull('owner_legacy_id'))
            ->orWhereHas('participants', fn ($person) => $person->where('employee_legacy_id', $actorId))
            ->orWhere('inspected_by_legacy_id', $actorId)->orWhereExists($history)
            ->when($scope['quality'], fn ($quality) => $quality->orWhere('status', 'WAIT_QUALITY')
                ->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('erp_shipment_serial_results as pending_result')
                    ->join('erp_sales_shipment_lines as pending_line', 'pending_line.id', '=', 'pending_result.shipment_line_id')
                    ->whereColumn('pending_result.operation_id', 'erp_shipment_packing_operations.id')->whereColumn('pending_result.round', 'pending_line.quality_round')
                    ->where('pending_line.line_status', 'prepared')->where('pending_result.status', 'wait_quality'))));
        return $query;
    }

    private function lineInScope(?SalesShipmentLine $line, ?array $scope): bool
    {
        return $line && ($scope === null || $scope['warehouse_ids'] === null || in_array((int) $line->warehouse_id, $scope['warehouse_ids'], true));
    }

    private function packingNodesInScope(Collection $nodes, ?array $scope): Collection
    {
        return $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing')
            ->groupBy(fn ($node) => (int) ($node['packaging_scheme_id'] ?? 0))
            ->filter(fn ($scheme) => $scope === null || ! in_array((int) ($scheme->first()['operation_id'] ?? 0), $scope['excluded_operation_ids'], true))
            ->flatten(1)->values();
    }

    private function pickStation(string $keyword, int $page, int $perPage, int $actorId, array $scope): array
    {
        $query = $this->pickQuery($scope)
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
        $images = $this->productImages($lines);
        $tasksByLine = app(ShipmentPickTaskService::class)->ensureForLines($lines);
        $serialIds = $lines->flatMap(fn ($l) => $l->serial_snapshot['inventory_serial_ids'] ?? [])->unique()->values()->all();
        $serialNos = InventorySerial::query()->whereIn('warehouse_id', $lines->pluck('warehouse_id')->unique())
            ->whereIn('id', $serialIds)->get(['id', 'warehouse_id', 'serial_no'])->keyBy('id');
        $warehouseNames = DB::table('erp_warehouses')->whereIn('id', $lines->pluck('warehouse_id')->filter()->unique()->all() ?: [0])->pluck('warehouse_name', 'id');
        $locationNames = DB::table('erp_locations')->whereIn('id', $lines->pluck('location_id')->filter()->unique()->all() ?: [0])->pluck('location_name', 'id');
        $brief = app(\App\Services\Erp\Manufacturing\OrderBrief::class);
        $noteSvc = app(OperationNoteService::class);
        $pickSvc = app(ShipmentPickTaskService::class);

        $paginator->setCollection($lines->map(function ($line) use ($tasksByLine, $images, $serialNos, $warehouseNames, $locationNames, $brief, $noteSvc, $pickSvc, $actorId, $scope): array {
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
                'product_image' => $images[$line->id],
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
                'serial_nos' => collect($line->serial_snapshot['inventory_serial_ids'] ?? [])
                    ->map(fn ($id) => $serialNos->get($id))->filter(fn ($sn) => $sn && (int) $sn->warehouse_id === (int) $line->warehouse_id)
                    ->pluck('serial_no')->all(),
                'labor_summary' => $this->formatLaborSummary($pickProj['participants'] ?? [], $pickProj['my']['timing'] ?? false),
                'pick_task' => $pickProj,
                ...app(ShipmentPickSerialService::class)->projection($line, $scope['warehouse_ids']),
            ];
        }));
        return $paginator->toArray();
    }

    private function waterTestStation(string $keyword, int $page, int $perPage, int $actorId, array $scope): array
    {
        $query = $this->waterTestQuery($scope)->with('shipment')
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
        $facts = new ShipmentPackingReadContext($paginator->getCollection(), $actorId, true);
        $paginator->setCollection($paginator->getCollection()->map(function ($op) use ($actorId, $facts) {
            $proj = $this->withContentDetails($this->packing->listProjection($op, $actorId, $facts), $facts->contents);
            $proj['labor_summary'] = $this->formatLaborSummary($proj['participants'] ?? [], $proj['my']['timing'] ?? false);
            return $proj;
        }));
        return $paginator->toArray();
    }

    /** 先由 SQL 缩小候选范围，路线/来源/逐台轮次再用批量事实判定。 */
    private function stationShipmentQuery(string $station, string $keyword, array $scope)
    {
        return SalesShipment::query()
            ->when(! $scope['stations'][$station], fn ($query) => $query->whereRaw('1 = 0'))
            ->when($scope['warehouse_ids'] !== null, fn ($query) => $query->whereHas('lines', fn ($line) => $line->current()
                ->whereIn('warehouse_id', $scope['warehouse_ids'])->whereNotIn('line_status', ['shipped', 'repair'])))
            ->whereIn('shipment_status', $station === 'pack' ? ['prepared', 'partially_shipped'] : ['prepared', 'partially_shipped', 'outbound_posted'])
            ->when($station === 'pack', fn ($q) => $q->whereHas('lines', fn ($l) => $l->current()->where('line_status', 'prepared')))
            ->where(function ($candidates) use ($station): void {
                // 缺路线的设备必须仍在工位提示，不能被“没有可执行作业”过滤掉。
                $candidates->whereHas('lines', function ($line): void {
                    $route = "COALESCE(NULLIF((SELECT c.routing_snapshot FROM erp_shipment_packing_contents c
                        JOIN erp_sales_shipment_packages p ON p.id = c.package_id
                        WHERE c.shipment_id = erp_sales_shipments.id AND c.shipment_line_id = erp_sales_shipment_lines.id
                        AND p.package_status != 'cancelled' ORDER BY c.id LIMIT 1), CAST('null' AS JSON)), erp_sales_shipment_lines.packing_routing_snapshot)";
                    $line->current()->where('line_status', 'prepared')->where(fn ($missing) => $missing->whereNull('packing_source_snapshot')
                        ->orWhereRaw("JSON_TYPE(packing_source_snapshot) = 'NULL'")
                        ->orWhereRaw("COALESCE(JSON_CONTAINS(JSON_EXTRACT({$route}, '$.operations'), JSON_OBJECT('execution_context', 'shipment')), 0) = 0"));
                });
                if ($station === 'pack') {
                    $candidates->orWhereHas('packingOperations', fn ($op) => $op->where('shipment_operation_type_snapshot', 'packing')
                        ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])->whereExists(fn ($content) => $content->selectRaw('1')
                            ->from('erp_shipment_packing_contents as c')->join('erp_sales_shipment_lines as l', 'l.id', '=', 'c.shipment_line_id')
                            ->join('erp_sales_shipment_packages as p', 'p.id', '=', 'c.package_id')
                            ->whereColumn('c.shipment_id', 'erp_sales_shipments.id')->whereNotIn('l.line_status', ['cancelled', 'replaced'])
                            ->where('p.package_status', '!=', 'cancelled')->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(c.id AS JSON))')));
                    $candidates->orWhereHas('lines', fn ($line) => $line->current()->where('line_status', 'prepared')
                        ->whereNotExists(fn ($used) => $used->selectRaw('1')->from('erp_shipment_packing_operations as op')
                            ->join('erp_shipment_packing_contents as c', fn ($j) => $j->whereRaw('JSON_CONTAINS(op.packing_content_ids, CAST(c.id AS JSON))'))
                            ->join('erp_sales_shipment_packages as p', 'p.id', '=', 'c.package_id')
                            ->whereColumn('op.shipment_id', 'erp_sales_shipments.id')->whereColumn('c.shipment_id', 'erp_sales_shipments.id')
                            ->whereColumn('c.shipment_line_id', 'erp_sales_shipment_lines.id')->where('p.package_status', '!=', 'cancelled')->where('op.status', '!=', 'CANCELLED')
                            ->where(fn ($blocked) => $blocked->where('op.shipment_operation_type_snapshot', 'packing')
                                ->orWhere(fn ($loading) => $loading->where('op.shipment_operation_type_snapshot', 'loading')->whereNotNull('op.started_at')))));
                } else {
                    $candidates->orWhereHas('lines', fn ($line) => $line->current()->where('line_status', 'prepared')
                        ->whereNotExists(fn ($content) => $content->selectRaw('1')->from('erp_shipment_packing_contents as c')
                            ->join('erp_sales_shipment_packages as p', 'p.id', '=', 'c.package_id')->whereColumn('c.shipment_id', 'erp_sales_shipments.id')
                            ->whereColumn('c.shipment_line_id', 'erp_sales_shipment_lines.id')->where('p.package_status', '!=', 'cancelled')))
                        ->orWhereHas('packages', fn ($package) => $package->whereNotIn('package_status', ['cancelled', 'shipped'])
                            ->whereHas('packingContents', fn ($content) => $content->current()->whereHas('shipmentLine', fn ($line) => $line->whereIn('line_status', ['prepared', 'outbound_posted']))));
                }
            })
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%'.$keyword.'%';
                $q->where(fn ($w) => $w->where('shipment_no', 'like', $like)
                    ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)));
            });
    }

    private function loadStationShipments($query)
    {
        return $query->with(['order', 'packages', 'lines' => fn ($q) => $q->current()->where('line_status', 'prepared')->with(['orderLine', 'item']),
            'packingContents' => fn ($q) => $q->current()->with(['shipmentLine.orderLine', 'shipmentLine.item']),
            'packingOperations' => fn ($q) => $q->where('status', '!=', 'CANCELLED')]);
    }

    private function stationShipmentIds(string $station, string $keyword, array $scope): array
    {
        $ids = [];
        // 内部批量筛选不受页面大小限制；不为统计加载工时、备注等详情投影。
        $this->loadStationShipments($this->stationShipmentQuery($station, $keyword, $scope))->chunkById(100, function ($shipments) use ($station, $scope, &$ids): void {
            $facts = $this->stationReadFacts($shipments, $station === 'dispatch', $scope);
            foreach ($shipments as $shipment) {
                $eligible = $station === 'pack'
                    ? ($this->activePackingOperations($shipment, $facts['scope'])->isNotEmpty() || $this->readyPackingLines($shipment, $facts['sources'], $facts['scope'])->isNotEmpty())
                    : ($this->directDispatchLines($shipment, $facts['sources'], $facts['scope'])->isNotEmpty() || $this->readyDispatchPackageIds($shipment, $facts['packages'], $facts['scope']) !== []);
                if ($eligible || $this->routeBlockers($shipment, $facts['sources'], $facts['scope']) !== []) $ids[] = (int) $shipment->id;
            }
        });
        return $ids;
    }

    private function stationReadFacts(Collection $shipments, bool $dispatch = false, ?array $scope = null): array
    {
        $lines = $shipments->flatMap(fn ($shipment) => $dispatch ? $shipment->lines->concat($shipment->packingContents->pluck('shipmentLine')) : $shipment->lines)->filter()->unique('id');
        $sources = app(ShipmentSourceResolver::class)->contextsForShipmentLines($lines);
        // 未冻结的配件按新规则显示打包；每批只查询一次兜底工序，不改写历史仅发货快照。
        $directNodes = null;
        foreach ($lines as $line) {
            $nodes = $this->shipmentNodes($line->packing_routing_snapshot ?? $sources[$line->id]['routing_snapshot'] ?? null);
            if ($nodes->isEmpty() && ! empty($sources[$line->id]['direct_accessory'])) {
                $nodes = $directNodes ??= collect($this->packing->directAccessoryNodes());
            }
            $sources[$line->id]['station_nodes'] = $nodes;
        }
        if ($scope !== null) $scope['operation_ids'] = $this->scopeOperations(ShipmentPackingOperation::query()->whereIn('shipment_id', $shipments->pluck('id')), $scope)
            ->pluck('id')->map('intval')->flip()->all();
        return ['sources' => $sources, 'packages' => $dispatch ? $this->packing->packageReadiness($shipments, $sources) : [], 'scope' => $scope];
    }

    private function activePackingOperations(SalesShipment $shipment, ?array $scope = null): Collection
    {
        $contentIds = $shipment->packingContents->pluck('id')->all();
        return $shipment->packingOperations->filter(fn ($op) => $op->shipment_operation_type_snapshot === 'packing'
            && ($scope === null || isset($scope['operation_ids'][$op->id]))
            && ! in_array($op->status, ['COMPLETED', 'CANCELLED'], true)
            && array_intersect($op->packing_content_ids ?? [], $contentIds) !== [])->sortBy('id')->values();
    }

    private function readyPackingLines(SalesShipment $shipment, array $sources, ?array $scope = null): Collection
    {
        $contentsByLine = $shipment->packingContents->groupBy('shipment_line_id');
        return $shipment->lines->filter(function ($line) use ($shipment, $contentsByLine, $sources, $scope): bool {
            if (! $this->lineInScope($line, $scope)) return false;
            $nodes = $sources[$line->id]['station_nodes'];
            $accessory = $sources[$line->id]['direct_accessory'] && $this->onlyLoading($nodes);
            if (! $accessory && ! $nodes->contains(fn ($n) => ($n['shipment_operation_type'] ?? 'packing') === 'packing')) return false;
            if (! $accessory && $this->packingNodesInScope($nodes, $scope)->isEmpty()) return false;
            $contentIds = $contentsByLine->get($line->id, collect())->pluck('id')->all();
            $packageIds = $contentsByLine->get($line->id, collect())->pluck('package_id')->all();
            if ($shipment->packingContents->whereIn('package_id', $packageIds)->contains(fn ($content) => ! $this->lineInScope($content->shipmentLine, $scope))) return false;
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

    private function directDispatchLines(SalesShipment $shipment, array $sources, ?array $scope = null): Collection
    {
        $packedLineIds = $shipment->packingContents->pluck('shipment_line_id')->all();
        return $shipment->lines->filter(function ($line) use ($packedLineIds, $sources, $scope): bool {
            if (! $this->lineInScope($line, $scope)) return false;
            if (in_array((int) $line->id, $packedLineIds, true)) return false;
            // 路线未确定的明细必须先配置，不能把缺失路线当作免打包。
            if ($sources[$line->id]['requires_route_selection']) return false;
            $nodes = $sources[$line->id]['station_nodes'];
            return $this->onlyLoading($nodes) && ! $nodes->contains(fn ($node) =>
                $scope !== null && in_array((int) ($node['operation_id'] ?? 0), $scope['excluded_operation_ids'], true));
        })->values();
    }

    private function readyDispatchPackageIds(SalesShipment $shipment, ?array $readiness = null, ?array $scope = null): array
    {
        $readiness ??= $this->packing->packageReadiness(collect([$shipment]));
        $shipment->loadMissing('packages');
        return $shipment->packages->whereNotIn('package_status', ['cancelled', 'shipped'])
            ->filter(function ($package) use ($shipment, $scope): bool {
                if ($scope === null) return true;
                $contents = $shipment->packingContents->where('package_id', $package->id);
                $loading = $shipment->packingOperations->where('package_id', $package->id)->where('shipment_operation_type_snapshot', 'loading')->where('status', '!=', 'CANCELLED');
                return $contents->isNotEmpty() && $contents->every(fn ($content) => $this->lineInScope($content->shipmentLine, $scope))
                    && $loading->every(fn ($op) => isset($scope['operation_ids'][$op->id]))
                    && ($loading->isNotEmpty() || $contents->every(fn ($content) => ! $this->shipmentNodes($content->routing_snapshot)
                        ->contains(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'loading'
                            && in_array((int) ($node['operation_id'] ?? 0), $scope['excluded_operation_ids'], true))));
            })
            ->filter(fn ($package) => ($readiness[(int) $package->id] ?? null) === [])->pluck('id')->map('intval')->values()->all();
    }

    /** 只读投影使用已通过工位范围判断的行；工位计数不会加载图片、资料或工时。 */
    private function stationPageFacts(Collection $shipments, bool $dispatch, array $scope): array
    {
        $this->preloadStationNotes($shipments);
        $facts = $this->stationReadFacts($shipments, $dispatch, $scope);
        $visible = collect();
        foreach ($shipments as $shipment) {
            if ($dispatch) {
                $packages = $this->readyDispatchPackageIds($shipment, $facts['packages'], $facts['scope']);
                $facts['eligible_packages'][$shipment->id] = $packages;
                $lines = $this->directDispatchLines($shipment, $facts['sources'], $facts['scope']);
                $packed = $shipment->packingContents->whereIn('package_id', $packages);
                $visible = $visible->concat($packed);
            } else {
                $lines = $this->readyPackingLines($shipment, $facts['sources'], $facts['scope']);
            }
            $facts['lines'][$shipment->id] = $lines;
            $visible = $visible->concat($lines);
        }
        $imageLines = $visible->map(fn ($row) => $row instanceof ShipmentPackingContent ? $row->shipmentLine : $row)->filter()->keyBy('id');
        $facts['images'] = $this->productImages($imageLines);
        $facts['references'] = app(WorkshopReferenceService::class)->shipmentReferences($visible);
        if (!$dispatch) return $facts;

        $loadingPackages = collect($facts['eligible_packages'] ?? [])->flatten();
        $loading = $shipments->flatMap(fn ($shipment) => $shipment->packingOperations->where('shipment_operation_type_snapshot', 'loading')
            ->whereIn('package_id', $facts['eligible_packages'][$shipment->id]));
        (new ModelCollection($loading->all()))->loadMissing(['participants', 'laborSessions']);
        $facts['loading_operations'] = $loading->groupBy('shipment_id');
        $facts['packed_labor'] = DB::table('erp_shipment_packing_labor_sessions as labor')
            ->join('erp_shipment_packing_operations as op', 'op.id', '=', 'labor.operation_id')
            ->leftJoin('erp_legacy_admin_users as emp', 'emp.legacy_id', '=', 'labor.employee_legacy_id')
            ->whereIn('op.shipment_id', $shipments->pluck('id'))->where('op.shipment_operation_type_snapshot', 'packing')->where('op.status', '!=', 'CANCELLED')
            ->whereIn('op.package_id', $loadingPackages)
            ->whereNotNull('labor.ended_at')->groupBy('op.shipment_id', 'labor.employee_legacy_id', 'emp.nickname', 'emp.username')
            ->selectRaw('op.shipment_id, emp.nickname, emp.username, SUM(labor.actual_labor_minutes) as minutes')->get()->groupBy('shipment_id');
        return $facts;
    }

    private function productImages(Collection $lines): array
    {
        // 发运就绪检查会重新载入包裹行，旧行上的 item 预载在此处不再可靠。
        (new ModelCollection($lines->all()))->loadMissing(['orderLine', 'item:id,item_code,image_url']);
        $references = app(WorkshopReferenceService::class);
        $missing = $lines->pluck('orderLine')->filter(fn ($line) => $line && !$references->productImageFromSnapshot($line));
        (new ModelCollection($missing->all()))->loadMissing(['product:id,image', 'sku:id,image']);
        return $lines->mapWithKeys(fn ($line) => [
            $line->id => $references->productImageForOrderLine($line->orderLine, (int) $line->item_id, $line->item),
        ])->all();
    }

    private function singleProductImage(Collection $rows): ?string
    {
        $products = $rows->unique(fn ($row) => !empty($row['product_id']) ? 'product:'.$row['product_id'] : 'line:'.$row['sales_order_line_id']);
        return $products->count() === 1 ? $rows->pluck('product_image')->filter()->first() : null;
    }

    /** 只补已有投影列出的内容。指定作业和历史深链必须保留控制器裁剪后的权限与工时页。 */
    private function withContentDetails(array $operation, ?Collection $contents = null): array
    {
        if (empty($operation['contents'])) return $operation;
        $contents ??= ShipmentPackingContent::query()->where('shipment_id', $operation['shipment_id'])
            ->where('package_id', $operation['package_id'])->whereIn('id', array_column($operation['contents'], 'id'))
            ->with('shipmentLine.orderLine')->get()->keyBy('id');
        foreach ($operation['contents'] as &$content) {
            $line = $contents->get($content['id'])?->shipmentLine?->orderLine;
            if (!$line || (int) $line->id !== (int) $content['sales_order_line_id']) continue;
            $content += ['product_id' => $line->product_id, 'sku_name' => $line->sku_name,
                'unit_name' => $line->item_base_unit_name_snapshot ?: ($line->unit_name_snapshot ?: '件')];
        }
        unset($content);
        return $operation;
    }

    private function stationNotes(SalesShipment $shipment, string $stage, array $lineIds, array $operationIds): array
    {
        // 空的销售行数组在通用备注服务中表示整单。阻塞态不应借此展示其他仓库的销售或包裹主管备注。
        $notes = app(OperationNoteService::class)->forShipmentStation($shipment, $stage, $lineIds ?: [0]);
        $visible = collect($notes['supervisor_notes'])->filter(fn ($note) => $note['scope_type'] === OperationNoteService::SCOPE_SHIPMENT_STAGE
            || in_array((int) $note['scope_id'], $operationIds, true))->values();
        if ($visible->count() === count($notes['supervisor_notes'])) return $notes;
        $notes['supervisor_notes'] = $visible->all();
        $notes['supervisor_note'] = $visible->first();
        if ($visible->count() > 1) {
            $notes['supervisor_note']['content'] = $visible->pluck('content')->filter()->unique()->implode('；');
            $notes['supervisor_note']['is_modified'] = $visible->contains('is_modified', true);
            $notes['supervisor_note']['previous_content'] = $visible->pluck('previous_content')->filter()->unique()->implode('；') ?: null;
        }
        return $notes;
    }

    private function packStation(string $keyword, int $page, int $perPage, int $actorId, array $candidateIds, array $scope): array
    {
        $paginator = $this->loadStationShipments($this->stationShipmentQuery('pack', $keyword, $scope)->whereIn('id', $candidateIds))
            ->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $pageFacts = $this->stationPageFacts($paginator->getCollection(), false, $scope);
        $paginator->setCollection($this->packShipmentRows($paginator->getCollection(), $actorId, $pageFacts));
        return $paginator->toArray();
    }

    private function packShipmentRows(Collection $shipments, int $actorId, array $page, ?array $selectedOperation = null): Collection
    {
        $operations = $shipments->flatMap(fn ($shipment) => $this->activePackingOperations($shipment, $page['scope'])
            ->map(fn ($op) => $op->setRelation('shipment', $shipment)));
        $facts = new ShipmentPackingReadContext($operations, $actorId, true);
        $serialNos = InventorySerial::query()->whereIn('id', collect($page['lines'] ?? [])->flatten(1)
            ->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])->unique())->pluck('serial_no', 'id');
        return $shipments->map(fn ($shipment) => $this->packShipmentRow($shipment, $actorId, $page, $facts, $serialNos, $selectedOperation));
    }

    private function packShipmentRow(SalesShipment $shipment, int $actorId, array $page, ShipmentPackingReadContext $facts, Collection $serialNos, ?array $selectedOperation): array
    {
        $lines = $page['lines'][$shipment->id];
        $scope = $page['scope'];
        $sources = $page['sources'];
        $readyLines = $lines->map(function ($line) use ($serialNos, $sources, $scope, $page): array {
            $nodes = $sources[$line->id]['station_nodes'];
            $schemes = $this->packingNodesInScope($nodes, $scope)
                ->map(fn ($n) => ['id' => (int) ($n['packaging_scheme_id'] ?? 0), 'name' => $n['packaging_scheme_name'] ?? ($n['operation_name'] ?? '默认包装')])
                ->unique('id')->values()->all();
            $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
            return ['shipment_line_id' => (int) $line->id, 'sales_order_line_id' => (int) $line->sales_order_line_id,
                ...BomOptionDisplay::forLine($line->orderLine),
                'product_image' => $page['images'][$line->id], 'product_id' => $line->orderLine?->product_id,
                'product_name' => $line->orderLine?->product_name, 'sku_name' => $line->orderLine?->sku_name,
                'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
                'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
                'base_qty' => (string) $line->base_qty, 'serial_ids' => $serialIds,
                'serial_nos' => collect($serialIds)->map(fn ($id) => $serialNos[$id] ?? null)->filter()->values()->all(),
                'water_test_passed' => $nodes->contains('shipment_operation_type', 'water_test'),
                'can_mix_without_scheme' => ! empty($sources[$line->id]['direct_accessory']) && ($schemes === []
                    || (! empty($line->packing_routing_snapshot['direct_accessory']) && count($schemes) === 1 && (int) $schemes[0]['id'] === 0)),
                'schemes' => $schemes, 'default_scheme_id' => count($schemes) === 1 ? $schemes[0]['id'] : null];
        })->all();
        $activePackOps = $this->activePackingOperations($shipment, $scope)
            ->map(fn ($op) => $selectedOperation && (int) $selectedOperation['id'] === (int) $op->id ? $selectedOperation
                : $this->withContentDetails($this->packing->listProjection($op, $actorId, $facts), $facts->contents)
                + ['outbound' => app(ShipmentOutboundApplicationService::class)->operationStatus($op, $actorId, $facts)])->all();
        $products = collect($readyLines)->merge(collect($activePackOps)->flatMap(fn ($op) => $op['contents'] ?? []));
        $lineIds = $products->pluck('sales_order_line_id')->filter()->unique()->values()->all();
        $orderInfo = app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id, visibleLineIds: $lineIds);
        $firstPackOp = $activePackOps[0] ?? null;
        return ['shipment_id' => (int) $shipment->id, 'shipment_no' => $shipment->shipment_no,
            'business_version' => (int) $shipment->business_version, 'sales_order_id' => (int) $shipment->sales_order_id,
            'sales_order_no' => $shipment->order?->sales_order_no, 'customer_name' => $orderInfo['customer_name'] ?? $shipment->order?->customer_name,
            'order_info' => $orderInfo, 'operation_notes' => $this->stationNotes($shipment, 'packing', $lineIds, array_column($activePackOps, 'id')),
            'product_image' => $this->singleProductImage($products),
            'workshop_reference' => app(WorkshopReferenceService::class)->forShipmentLines($shipment, $lines, $page['references']),
            'ready_lines' => $readyLines, 'active_packing_operations' => $activePackOps,
            'route_blockers' => $this->routeBlockers($shipment, $sources, $scope),
            'labor_summary' => $this->formatLaborSummary($firstPackOp['participants'] ?? [], $firstPackOp['my']['timing'] ?? false)];
    }

    private function dispatchStation(string $keyword, int $page, int $perPage, int $actorId, array $candidateIds, array $scope): array
    {
        $paginator = $this->loadStationShipments($this->stationShipmentQuery('dispatch', $keyword, $scope)->whereIn('id', $candidateIds))
            ->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $facts = $this->stationPageFacts($paginator->getCollection(), true, $scope);
        $projectionFacts = new ShipmentPackingReadContext($paginator->getCollection()->flatMap(fn ($shipment) => $shipment->packingOperations), $actorId, false, $paginator->getCollection());
        $paginator->setCollection($paginator->getCollection()->map(fn ($shipment) => $this->dispatchShipmentRow($shipment, $actorId, $facts, $projectionFacts)));
        return $paginator->toArray();
    }

    private function preloadStationNotes(Collection $shipments): void
    {
        app(OperationNoteService::class)->preloadShipments($shipments);
        app(\App\Services\Erp\Manufacturing\OrderBrief::class)->preload($shipments->pluck('sales_order_id')->filter()->all());
    }

    private function pickDetail(int $id, int $actorId, array $scope): array
    {
        // 列表返回 pick_task_id；不能把任务 ID 与发货行 ID 混用，否则同号时可能打开另一条业务。
        $task = \App\Models\Erp\ShipmentPickTask::query()->findOrFail($id);
        $line = SalesShipmentLine::query()->with(['shipment.order', 'orderLine', 'item'])->findOrFail($task->shipment_line_id);
        // 跨仓移位后发货行已指向待发仓，原仓库管仍可凭任务保留的来源仓回看已完成的拣配。
        $completedInSource = $task->status === 'COMPLETED'
            && ($scope['warehouse_ids'] === null || in_array((int) $task->warehouse_id, $scope['warehouse_ids'], true));
        abort_unless($this->lineInScope($line, $scope) || $completedInSource, 403, '该拣配任务不在当前账号的仓库范围内。');
        $shipment = $line->shipment;
        $orderInfo = $shipment?->sales_order_id ? app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id, $line->sales_order_line_id ? (int) $line->sales_order_line_id : null) : null;
        $notes = $shipment ? app(OperationNoteService::class)->forShipmentStation($shipment, 'pick', array_filter([(int) $line->sales_order_line_id]), null, $task) : ['sales_note' => null, 'supervisor_note' => null];
        $pickProj = app(ShipmentPickTaskService::class)->projection($task, $actorId);
        $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
        $serialNos = $serialIds === [] ? [] : InventorySerial::query()->where('warehouse_id', $line->warehouse_id)
            ->whereIn('id', $serialIds)->pluck('serial_no')->all();
        $whName = $line->warehouse_id ? DB::table('erp_warehouses')->where('id', $line->warehouse_id)->value('warehouse_name') : null;
        $locName = $line->location_id ? DB::table('erp_locations')->where('id', $line->location_id)->value('location_name') : null;
        // 待发目的地可跨工厂仓，也保留非工厂原仓的待发区。取货和选码仍限原仓。
        $stagingLocations = DB::table('erp_locations as l')->join('erp_warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->where('l.location_purpose', 'shipping_staging')->whereIn('l.status', ['enabled', 'active'])->whereIn('w.status', ['enabled', 'active'])
            ->where(fn ($q) => $q->where('w.management_scope', 'factory')->orWhere('l.warehouse_id', $line->warehouse_id))
            ->orderByRaw('CASE WHEN l.warehouse_id = ? THEN 0 ELSE 1 END', [$line->warehouse_id])
            ->orderBy('l.warehouse_id')->orderBy('l.id')->limit(10)
            ->get(['l.id', 'l.location_code', 'l.location_name', 'l.warehouse_id', 'w.warehouse_name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'location_code' => $r->location_code,
                'warehouse_id' => (int) $r->warehouse_id, 'warehouse_name' => $r->warehouse_name,
                'label' => $r->warehouse_name.' · '.$r->location_name.' ('.$r->location_code.')'])->all();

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
            'product_image' => $this->productImages(collect([$line]))[$line->id],
            'workshop_reference' => app(WorkshopReferenceService::class)->forShipmentLines($shipment, collect([$line])),
            'item_id' => (int) $line->item_id,
            'item_code' => $line->item?->item_code,
            'item_name' => $line->orderLine?->product_name ?: ($line->orderLine?->item_name ?: $line->item?->item_name),
            'sku_name' => $line->orderLine?->sku_name,
            'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
            'base_qty' => (string) $line->base_qty,
            'batch_no' => $line->batch_no,
            'serial_nos' => $serialNos,
            'warehouse_id' => (int) $line->warehouse_id,
            'warehouse_name' => $whName,
            'source_location_text' => trim(($whName ?: '').($locName ? ' · '.$locName : ''), ' ·') ?: '默认库位',
            'staging_locations' => $stagingLocations,
            'default_staging_location_id' => $stagingLocations[0]['id'] ?? null,
            'pick_task' => $pickProj,
            ...app(ShipmentPickSerialService::class)->projection($line, $scope['warehouse_ids']),
        ];
    }

    private function waterTestDetail(int $operationId, int $actorId, array $scope): array
    {
        $op = $this->scopeOperations(ShipmentPackingOperation::query(), $scope)->where('shipment_operation_type_snapshot', 'water_test')->with('shipment')->findOrFail($operationId);
        return ['station' => 'water_test'] + $this->withContentDetails($this->packing->projection($op, $actorId));
    }

    private function packDetail(int $shipmentId, int $actorId, ?array $selectedOperation, array $scope): array
    {
        $shipment = $this->loadStationShipments(SalesShipment::query())->findOrFail($shipmentId);
        $facts = $this->stationPageFacts(collect([$shipment]), false, $scope);
        $row = $this->packShipmentRows(collect([$shipment]), $actorId, $facts, $selectedOperation)->first();
        abort_unless($scope['super'] || $selectedOperation || $row['ready_lines'] || $row['active_packing_operations'] || $row['route_blockers']
            || $shipment->packingOperations->contains(fn ($op) => $op->shipment_operation_type_snapshot === 'packing' && isset($facts['scope']['operation_ids'][$op->id])),
            403, '没有本单打包工位的可见任务。');
        $completed = $selectedOperation ? $selectedOperation['status'] === 'COMPLETED'
            : (! $row['active_packing_operations'] && ! $row['ready_lines'] && ! $row['route_blockers']
                && $shipment->packingOperations->contains(fn ($op) => $op->shipment_operation_type_snapshot === 'packing'
                    && $op->status === 'COMPLETED' && isset($facts['scope']['operation_ids'][$op->id])));
        return ['station' => 'pack', 'completed' => $completed,
            'next_step' => $completed ? $this->nextStep($shipment, 'pack', $facts) : null] + $row;
    }

    private function dispatchDetail(int $shipmentId, int $actorId, array $scope, ?array $selectedOperation = null, ?int $dispatchId = null): array
    {
        $shipment = $this->loadStationShipments(SalesShipment::query())->findOrFail($shipmentId);
        $facts = $this->stationPageFacts(collect([$shipment]), true, $scope);
        $projectionFacts = new ShipmentPackingReadContext($shipment->packingOperations, $actorId, false, collect([$shipment]));
        $row = $this->dispatchShipmentRow($shipment, $actorId, $facts, $projectionFacts);
        abort_unless($scope['super'] || $selectedOperation || $row['ready_packages'] || $row['direct_lines'] || $row['route_blockers']
            || $shipment->packingOperations->contains(fn ($op) => $op->shipment_operation_type_snapshot === 'loading' && isset($facts['scope']['operation_ids'][$op->id])),
            403, '没有本单发运工位的可见任务。');
        // 部分发货后只有刚确认的批次已完成。重新打开剩余包裹时不携带批次，仍可正常装车。
        $completed = $shipment->shipment_status === 'shipped' || ($shipment->shipment_status === 'partially_shipped'
            && (($selectedOperation['status'] ?? null) === 'COMPLETED'
                || ($dispatchId && $shipment->dispatches()->whereKey($dispatchId)->where('operator_legacy_id', $actorId)->exists())));
        return ['station' => 'dispatch', 'completed' => $completed,
            'next_step' => $completed ? $this->nextStep($shipment, 'dispatch', $facts) : null] + $row;
    }

    private function dispatchShipmentRow(SalesShipment $shipment, int $actorId, array $facts, ShipmentPackingReadContext $projectionFacts): array
    {
        $eligiblePackageIds = $facts['eligible_packages'][$shipment->id];
        $contentsByPackage = $projectionFacts->currentContents->where('shipment_id', $shipment->id)->groupBy('package_id');
        $serialNos = $projectionFacts->serials->pluck('serial_no', 'id');
        $packages = collect($this->packing->dispatchablePackages($shipment, $facts['packages'], $projectionFacts))
            ->filter(fn ($p) => in_array((int) $p['id'], $eligiblePackageIds, true))
            ->map(function ($package) use ($contentsByPackage, $serialNos, $facts) {
                // 发运按整包扣库。确认时逐行展示有效内容，不能靠拆分名称、数量拼成的摘要还原交付范围。
                $lines = $contentsByPackage->get($package['id'], collect())
                    ->map(fn ($content) => ['content_id' => (int) $content->id] + $this->deliveryLine($content->shipmentLine, $serialNos, $facts['images'], $content))->values();
                return $package + ['delivery_lines' => $lines->all(), 'serial_nos' => $lines->pluck('serial_nos')->flatten()->unique()->values()->all()];
            })->values()->all();
        $direct = $facts['lines'][$shipment->id];
        $directLines = $direct->map(fn ($line) => $this->deliveryLine($line, $serialNos, $facts['images']))->values()->all();
        $products = collect($directLines)->merge(collect($packages)->flatMap(fn ($package) => $package['delivery_lines']));
        $lineIds = $products->pluck('sales_order_line_id')->filter()->unique()->values()->all();
        $lines = $direct->concat($shipment->packingContents->whereIn('package_id', $eligiblePackageIds));

        $loadingLabor = $this->loadingLaborProjection($facts['loading_operations']->get($shipment->id, collect()), $actorId);
        $laborSummary = $this->formatLaborSummary($loadingLabor['participants'] ?? [], $loadingLabor['my']['timing'] ?? false);
        $packedLabor = $facts['packed_labor']->get($shipment->id, collect());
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
            'order_info' => $shipment->sales_order_id ? app(\App\Services\Erp\Manufacturing\OrderBrief::class)->forSalesOrder((int) $shipment->sales_order_id, visibleLineIds: $lineIds) : null,
            'operation_notes' => $this->stationNotes($shipment, 'loading', $lineIds, $loadingLabor['operation_ids'] ?? []),
            'product_image' => $this->singleProductImage($products),
            'workshop_reference' => app(WorkshopReferenceService::class)->forShipmentLines($shipment, $lines, $facts['references']),
            'ready_packages' => $packages,
            'direct_lines' => $directLines,
            'route_blockers' => $this->routeBlockers($shipment, $facts['sources'], $facts['scope']),
            'loading_labor' => $loadingLabor,
            'labor_summary' => $laborSummary,
        ];
    }

    private function deliveryLine(SalesShipmentLine $line, Collection $serialNos, array $images, ?ShipmentPackingContent $content = null): array
    {
        $source = $content ?? $line;
        return [
            'shipment_line_id' => (int) $line->id,
            'sales_order_line_id' => (int) $line->sales_order_line_id,
            ...BomOptionDisplay::forLine($line->orderLine),
            'product_image' => $images[$line->id] ?? null, 'product_id' => $line->orderLine?->product_id,
            'product_name' => $line->orderLine?->product_name, 'sku_name' => $line->orderLine?->sku_name,
            'item_name' => $line->orderLine?->product_name ?: $line->orderLine?->item_name,
            'item_code' => $line->item?->item_code,
            'batch_no' => $line->batch_no,
            'serial_nos' => collect($source->serial_snapshot['inventory_serial_ids'] ?? [])
                ->map(fn ($id) => $serialNos[$id] ?? null)->filter(fn ($sn) => $sn !== null && $sn !== '')->values()->all(),
            'unit_name' => $line->orderLine?->item_base_unit_name_snapshot ?: ($line->orderLine?->unit_name_snapshot ?: '件'),
            'base_qty' => (string) $source->base_qty,
        ];
    }

    private function loadingLaborProjection(Collection $ops, int $actorId): array
    {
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

    private function routeBlockers(SalesShipment $shipment, array $sources, ?array $scope = null): array
    {
        if ($scope !== null && ! $scope['show_route_blockers']) return [];
        return $shipment->lines->filter(fn ($line) => $this->lineInScope($line, $scope) && $sources[$line->id]['requires_route_selection'])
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
        $hasMainPacking = $type === 'packing' && $this->hasMainPacking($lines);
        foreach ($lines as $line) {
            if ($type === 'loading') {
                $existingPackages = $shipment->packingContents()->current()->where('shipment_line_id', $line->id)->pluck('package_id');
                $existingOps = $shipment->packingOperations()->whereIn('package_id', $existingPackages)
                    ->where('shipment_operation_type_snapshot', 'loading')->where('status', '!=', 'CANCELLED')->pluck('operation_id');
                if ($existingOps->isNotEmpty()) { $ids = array_merge($ids, $existingOps->all()); continue; }
            }
            $route = $line->packing_routing_snapshot;
            if ($route === null && $line->packing_source_snapshot === null) $route = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null;
            $nodes = $this->shipmentNodes($route);
            if ($nodes->isEmpty() && $this->packing->isDirectDispatchableAccessory($line)) {
                if ($hasMainPacking) continue;
                $nodes = collect($this->packing->directAccessoryNodes());
            }
            if ($type === 'packing') {
                $packingNodes = $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
                $schemes = $packingNodes->pluck('packaging_scheme_id')->filter()->unique();
                if ($hasMainPacking && ! empty($route['direct_accessory']) && $schemes->isEmpty()) continue;
                $schemeId = (int) ($filters['packaging_scheme_id'] ?? 0);
                if (! $schemeId && $schemes->count() > 1) $this->fail('请先选择包装方案，再选择本次协同人员。');
                if ($schemeId && $schemes->isNotEmpty() && ! $schemes->contains($schemeId)) $this->fail('所选包装方案不属于该产品的冻结路线。');
                $nodes = $this->nodesFromPacking($nodes, $schemeId ?: ($schemes->first() ? (int) $schemes->first() : null))
                    ->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing');
            } else {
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

    /** 只有明确冻结为仅发货的路线可以直发，空路线不能跳过打包。 */
    private function onlyLoading(Collection $nodes): bool
    {
        return $nodes->isNotEmpty() && $nodes->every(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'loading');
    }

    private function hasMainPacking(Collection $lines): bool
    {
        return $lines->contains(fn ($line) => empty($line->packing_routing_snapshot['direct_accessory'])
            && $this->shipmentNodes($line->packing_routing_snapshot)->contains(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') === 'packing'));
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
