<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 发运前的只读校验与批量就绪投影；正式命令仍在原事务锁内读取当前事实。 */
final class ShipmentPackageReadinessChecker
{
    private const MISSING_SHIPMENT_ROUTE = ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE;
    private const UNFINISHED = '所选包裹的前置发货作业尚未完成，混装配件也须一并完成。';

    public function __construct(private readonly ShipmentPackingPolicy $policy) {}

    public function assertReady(SalesShipment $shipment, ?array $packageIds = null): void
    {
        $contents = $shipment->packingContents()->current()->when($packageIds !== null, fn ($q) => $q->whereIn('package_id', $packageIds))
            ->with('shipmentLine')->get();
        if ($contents->isEmpty() || ($packageIds !== null && array_diff($packageIds, $contents->pluck('package_id')->all()))) {
            $this->fail('请先配置真实包裹及产品明细。');
        }
        $this->assertProductionReady($shipment, $contents->pluck('shipment_line_id')->all());
        $operations = $shipment->packingOperations()->whereIn('package_id', $contents->pluck('package_id')->unique())
            ->where('status', '!=', 'CANCELLED')->get()->groupBy('package_id');
        $results = $this->serialResults($operations->collapse()->pluck('id'));
        foreach ($contents as $content) {
            $line = $content->shipmentLine;
            if (! $line || (int) $line->shipment_id !== (int) $shipment->id) $this->fail('包裹产品必须属于当前发货单。');
            if ($line->line_status !== 'prepared' && ! ($line->line_status === 'outbound_posted' && $this->policy->legacyPosted($shipment))) $this->fail('所选设备尚未在待发区就绪。');
            $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
            if ($route === null && $line->packing_source_snapshot === null) $route = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null;
            if (! $this->policy->isDirectDispatchableAccessory($line) && $this->policy->shipmentNodes($route)->isEmpty()) $this->fail(self::MISSING_SHIPMENT_ROUTE);
            $blocker = $this->preDispatchBlocker($content, $route, $operations->get($content->package_id, collect()), $results);
            if ($blocker) $this->fail($blocker);
        }
        if ($operations->contains($this->hasUnfinishedOperations(...))) $this->fail(self::UNFINISHED);
    }

    /** 包裹可能只建了首个包装节点以前的作业，不能靠“已生成作业全部完成”提前标记完成。 */
    public function preDispatchOperationsComplete(SalesShipmentPackage $package): bool
    {
        $operations = $package->packingOperations()->where('status', '!=', 'CANCELLED')->get();
        if ($operations->isEmpty() || $this->hasUnfinishedOperations($operations)) return false;
        $contents = $package->packingContents()->current()->with('shipmentLine')->get();
        $results = $this->serialResults($operations->pluck('id'));
        return $contents->isNotEmpty() && $contents->every(fn ($content) => ! $this->preDispatchBlocker(
            $content, $content->routing_snapshot ?? $content->shipmentLine->packing_routing_snapshot, $operations, $results));
    }

    /** 即使旧记录没有正确关联到当前明细，包内其他未取消的链也必须完成。 */
    private function hasUnfinishedOperations(Collection $operations): bool
    {
        return $operations->contains(fn ($op) => ! ShipmentOperationCapabilities::isDispatchStep($op) && $op->status !== 'COMPLETED');
    }

    private function serialResults(Collection $ids): Collection
    {
        return ShipmentSerialResult::query()->whereIn('operation_id', $ids)->get()
            ->groupBy(fn ($row) => $row->operation_id.':'.$row->shipment_line_id);
    }

    /** 正式发运、批量列表及状态推进使用同一条覆盖规则，发运能力节点由确认发运或提货命令收口。 */
    private function preDispatchBlocker(ShipmentPackingContent $content, ?array $route, Collection $operations, Collection $results): ?string
    {
        $line = $content->shipmentLine;
        $route ??= [];
        $nodes = $this->policy->shipmentNodes($route)->reject(fn ($node) => ShipmentOperationCapabilities::isDispatchStep($node));
        if (! empty($route['mixed_accessory']) && isset($route['shared_operations'])) {
            // 主件已选过方案，不能用配件本身的空方案过滤其共享节点。
            $nodes = collect($route['shared_operations'])->reject(fn ($node) => ShipmentOperationCapabilities::isDispatchStep($node));
        }
        $ops = $operations->filter(fn ($op) => ! ShipmentOperationCapabilities::isDispatchStep($op)
            && in_array((int) $content->id, $op->packing_content_ids ?? [], true));
        if ($nodes->isNotEmpty() && $ops->isEmpty()) return '包裹缺少对应产品的前置发货作业。';
        if (! $this->coversPreDispatchNodes($nodes, $ops, $route, $content->packaging_scheme_id)) {
            return '包裹尚未生成完整的前置发货作业，请先核对现场作业。';
        }
        foreach ($ops as $op) {
            $rows = $results->get($op->id.':'.$line->id, collect());
            if (count($line->serial_snapshot['inventory_serial_ids'] ?? []) === 1 && $rows->isNotEmpty()
                && ! $rows->contains(fn ($row) => (int) $row->round === (int) $line->quality_round && $row->status === 'completed')) {
                return '所选设备的本轮前置发货作业尚未全部合格完成。';
            }
            if ($op->status !== 'COMPLETED') return self::UNFINISHED;
        }
        return null;
    }

    private function coversPreDispatchNodes(Collection $nodes, Collection $operations, array $route, ?int $schemeId): bool
    {
        // 预包尚未选择方案时，仍需检查包装节点。错误的方案 ID 也不能让所有包装节点都被过滤。
        if ($schemeId && empty($route['direct_accessory'])) {
            $selected = $nodes->filter(fn ($node) => ShipmentPackingPolicy::matchesScheme($node, $schemeId));
            if ($nodes->contains(ShipmentPackingPolicy::isPackagingNode(...)) && ! $selected->contains(ShipmentPackingPolicy::isPackagingNode(...))) {
                return false;
            }
            $nodes = $selected;
        }
        $remaining = $operations->values();
        foreach ($nodes as $node) {
            // 每项作业只匹配一次。新合箱快照可精确对应主件节点，旧兜底快照缺节点 ID 时按能力兼容。
            $match = $remaining->search(function (ShipmentPackingOperation $op) use ($node, $route): bool {
                if (ShipmentOperationCapabilities::requiresPackaging($node) !== ShipmentOperationCapabilities::requiresPackaging($op)) return false;
                if (! empty($node['routing_operation_id'])) return (int) $node['routing_operation_id'] === (int) $op->routing_operation_id;
                if (! empty($route['direct_accessory']) && ! empty($route['mixed_accessory'])) return true;
                return ! $op->routing_operation_id && (int) $op->sequence === (int) $node['sequence'];
            });
            if ($match === false) return false;
            $remaining->forget($match);
        }
        return true;
    }

    public function packageReadiness(Collection $shipments, ?array $sourceContexts = null): array
    {
        $shipments = new \Illuminate\Database\Eloquent\Collection($shipments->all());
        $shipments->load(['packages', 'packingContents' => fn ($q) => $q->current()->with('shipmentLine.orderLine'),
            'packingOperations' => fn ($q) => $q->where('status', '!=', 'CANCELLED')]);
        $lines = $shipments->flatMap(fn ($shipment) => $shipment->packingContents->pluck('shipmentLine'))->filter()->unique('id');
        $sourceContexts ??= app(ShipmentSourceResolver::class)->contextsForShipmentLines($lines);
        $legacyIds = DB::table('erp_inventory_transactions')->whereIn('source_id', $shipments->pluck('id'))->where('source_type', 'sales_shipment')
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->pluck('source_id')->flip();
        $results = $this->serialResults($shipments->flatMap(fn ($shipment) => $shipment->packingOperations->pluck('id')));
        $readiness = [];
        foreach ($shipments as $shipment) {
            $operations = $shipment->packingOperations->groupBy('package_id');
            foreach ($shipment->packages as $package) {
                $contents = $shipment->packingContents->where('package_id', $package->id);
                $packageOperations = $operations->get($package->id, collect());
                $legacy = $legacyIds->has($shipment->id);
                $blockers = [];
                if (! $legacy) {
                    foreach ($contents->pluck('shipmentLine')->filter()->unique('id')->sortBy('id') as $line) {
                        $reasons = $sourceContexts[$line->id]['blockers'] ?? [];
                        if ($reasons !== []) { $blockers = [implode('；', $reasons)]; break; }
                    }
                }
                if ($blockers === []) foreach ($contents as $content) {
                    $line = $content->shipmentLine;
                    if (! $line || ($line->line_status !== 'prepared' && ! ($line->line_status === 'outbound_posted' && $legacy))) {
                        $blockers = ['所选设备尚未在待发区就绪。']; break;
                    }
                    $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
                    if ($route === null && $line->packing_source_snapshot === null) $route = $sourceContexts[$line->id]['routing_snapshot'] ?? null;
                    $nodes = $this->policy->shipmentNodes($route);
                    if (empty($sourceContexts[$line->id]['direct_accessory']) && $nodes->isEmpty()) { $blockers = [self::MISSING_SHIPMENT_ROUTE]; break; }
                    $blocker = $this->preDispatchBlocker($content, $route, $packageOperations, $results);
                    if ($blocker) { $blockers = [$blocker]; break; }
                }
                if ($blockers === [] && $contents->isEmpty()) $blockers = ['请先配置真实包裹及产品明细。'];
                if ($blockers === [] && $this->hasUnfinishedOperations($packageOperations)) $blockers = [self::UNFINISHED];
                $readiness[(int) $package->id] = $blockers;
            }
        }
        return $readiness;
    }

    public function dispatchablePackages(SalesShipment $shipment, ?array $readiness = null, ?ShipmentPackingReadContext $facts = null): array
    {
        $readiness ??= $this->packageReadiness(collect([$shipment]));
        $shipment->loadMissing('packages');
        $facts ??= new ShipmentPackingReadContext($shipment->packingOperations, 0, false, collect([$shipment]));
        // 每次发出记一条：这次的包裹共用一个快递公司和运单号；以发出时填的为准，没填才看包裹原来的
        $dispatchOf = [];
        foreach ($facts->dispatches->where('shipment_id', $shipment->id) as $dispatch) {
            foreach ((array) $dispatch->package_ids as $packageId) $dispatchOf[(int) $packageId] = $dispatch;
        }
        $serialNos = $facts->serials->pluck('serial_no', 'id');
        $requested = $facts->applications->where('shipment_id', $shipment->id)->where('kind', 'dispatch')
            ->filter(fn ($row) => $facts->openApplicationIds->has($row->id))->flatMap(fn ($row) => $row->package_ids)->unique()->values()->all();
        return $shipment->packages->where('package_status', '!=', 'cancelled')->sortBy('id')->values()->map(function ($package) use ($shipment, $dispatchOf, $serialNos, $requested, $readiness, $facts): array {
            $blockers = [];
            $dispatchPending = in_array((int) $package->id, $requested, true);
            if ($package->package_status === 'shipped') $blockers[] = '该包裹已经发出。';
            else {
                $blockers = $readiness[(int) $package->id];
                if ($blockers === []) $blockers = app(ShipmentPackingKittingService::class)->dispatchBlockers($shipment, (int) $package->id, $facts);
            }
            $contents = $facts->currentContents->where('package_id', $package->id)->map(function ($c) use ($serialNos): string {
                $order = $c->shipmentLine?->orderLine;
                $name = $order?->item_name ?: ($order?->product_name ?: '');
                $serials = collect($c->serial_snapshot['inventory_serial_ids'] ?? [])->map(fn ($id) => $serialNos[$id] ?? null)->filter()->implode('、');
                return trim($name.' × '.rtrim(rtrim((string) $c->base_qty, '0'), '.').($serials !== '' ? '（'.$serials.'）' : ''));
            })->implode('；');
            $dispatch = $dispatchOf[(int) $package->id] ?? null;
            return ['id' => (int) $package->id, 'package_no' => $package->package_no, 'package_status' => $package->package_status,
                'ready' => $blockers === [], 'blockers' => $blockers, 'dispatch_pending' => $dispatchPending, 'contents_text' => $contents,
                'dispatch_no' => $dispatch?->dispatch_no, 'dispatched_at' => $dispatch?->dispatched_at?->toDateTimeString(),
                'carrier_name' => $dispatch ? $dispatch->carrier_name : $package->carrier_name, 'tracking_no' => $dispatch ? $dispatch->tracking_no : $package->tracking_no];
        })->all();
    }

    public function assertProductionReady(SalesShipment $shipment, ?array $lineIds = null, bool $selectingRoute = false): void
    {
        if ($this->policy->legacyPosted($shipment)) return;
        foreach ($shipment->lines()->current()->when($lineIds !== null, fn ($query) => $query->whereKey($lineIds))->get() as $line) {
            $blockers = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['blockers'] ?? [];
            if ($selectingRoute) $blockers = array_values(array_diff($blockers, [self::MISSING_SHIPMENT_ROUTE]));
            if ($blockers !== []) $this->fail(implode('；', $blockers));
        }
    }

    public function dispatchSelection(SalesShipment $shipment, array $packageIds, bool $lock = true): array
    {
        if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped', 'outbound_posted'], true)) throw ValidationException::withMessages(['shipment' => '只有待发货的包裹可以申请或确认发货。']);
        $packages = $shipment->packages()->whereIn('id', $packageIds)->whereNotIn('package_status', ['shipped', 'cancelled'])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($packageIds === [] || $packages->count() !== count($packageIds)) throw ValidationException::withMessages(['package_ids' => '请选择本单尚未发货的真实包裹。']);
        $this->assertReady($shipment, $packageIds);
        app(ShipmentPackingKittingService::class)->assertDispatchReady($shipment, $packageIds);
        $contents = $shipment->packingContents()->current()->whereIn('package_id', $packageIds)->get()->groupBy('shipment_line_id');
        $lines = $shipment->lines()->whereIn('id', $contents->keys())->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($lines->isEmpty()) throw ValidationException::withMessages(['package_ids' => '包裹没有可发货的产品明细。']);
        foreach ($lines as $line) {
            $quantity = $contents[$line->id]->reduce(fn (string $sum, $content) => bcadd($sum, (string) $content->base_qty, 8), '0');
            if (in_array($line->line_status, ['shipped', 'replaced', 'repair', 'cancelled'], true)
                || bccomp($quantity, (string) $line->base_qty, 8) !== 0) {
                throw ValidationException::withMessages(['package_ids' => '所选包裹必须完整覆盖对应发货明细，返修、换出或已发设备不能发货。']);
            }
        }

        return [$packages, $lines];
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['packing' => $message]); }
}
