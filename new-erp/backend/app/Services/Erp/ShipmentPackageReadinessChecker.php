<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesShipment;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentSerialResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 发运前的只读校验与批量就绪投影；正式命令仍在原事务锁内读取当前事实。 */
final class ShipmentPackageReadinessChecker
{
    private const MISSING_SHIPMENT_ROUTE = ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE;

    public function __construct(private readonly ShipmentPackingPolicy $policy) {}

    public function assertReady(SalesShipment $shipment, ?array $packageIds = null): void
    {
        $contents = $shipment->packingContents()->current()->when($packageIds !== null, fn ($q) => $q->whereIn('package_id', $packageIds))->get();
        $this->assertProductionReady($shipment, $contents->pluck('shipment_line_id')->all());
        foreach ($contents as $content) {
            $line = $shipment->lines()->findOrFail($content->shipment_line_id);
            if ($line->line_status !== 'prepared' && ! ($line->line_status === 'outbound_posted' && $this->policy->legacyPosted($shipment))) $this->fail('所选设备尚未在待发区就绪。');
            $route = $content->routing_snapshot ?? $line->packing_routing_snapshot;
            if ($route === null && $line->packing_source_snapshot === null) $route = app(ShipmentSourceResolver::class)->contextForShipmentLine($line)['routing_snapshot'] ?? null;
            if (! $this->policy->isDirectDispatchableAccessory($line) && $this->policy->shipmentNodes($route)->isEmpty()) $this->fail(self::MISSING_SHIPMENT_ROUTE);
            // 2026-12-01 重设计：三类路线（车间试水→打包→发货、大件打包→发货、小件仅发货）均合法；
            // 发运解绑末道 loading 作业（确认发运时自动完成并记参与人），此处只校验发运前的前置作业（试水、打包）已全部完成。
            $preDispatchNodes = $this->policy->shipmentNodes($route)->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') !== 'loading');
            if ($preDispatchNodes->isEmpty()) continue;
            $operations = ShipmentPackingOperation::query()->where('package_id', $content->package_id)
                ->where('status', '!=', 'CANCELLED')
                ->where('shipment_operation_type_snapshot', '!=', 'loading')
                ->whereJsonContains('packing_content_ids', (int) $content->id)->get();
            if ($operations->isEmpty()) $this->fail('包裹缺少对应产品的前置发货作业（试水/打包）。');
            if (! $this->coversPreDispatchNodes($preDispatchNodes, $operations, $route, $content->packaging_scheme_id))
                $this->fail('包裹尚未生成完整的前置发货作业，请先完成现场打包。');
            foreach ($operations as $operation) {
                $serialIds = $line->serial_snapshot['inventory_serial_ids'] ?? [];
                if (count($serialIds) === 1 && ShipmentSerialResult::query()->where('operation_id', $operation->id)->where('shipment_line_id', $line->id)->exists()) {
                    if (! ShipmentSerialResult::query()->where('operation_id', $operation->id)->where('shipment_line_id', $line->id)
                        ->where('round', $line->quality_round)->where('status', 'completed')->exists()) $this->fail('所选设备的本轮前置发货作业尚未全部合格完成。');
                }
                if ($operation->status !== 'COMPLETED') $this->fail('所选包裹的前置发货作业尚未完成，混装配件也须一并完成。');
            }
        }
        if ($contents->isEmpty()) $this->fail('请先配置真实包裹及产品明细。');
    }

    private function coversPreDispatchNodes(iterable $nodes, \Illuminate\Support\Collection $operations, array $route, ?int $schemeId): bool
    {
        foreach ($nodes as $node) {
            $type = $node['shipment_operation_type'] ?? 'packing';
            if ($type === 'packing' && ! empty($node['packaging_scheme_id']) && $schemeId
                && (int) $node['packaging_scheme_id'] !== $schemeId) continue;
            // 合箱的兜底件共用主件的打包作业，仍须检查该作业确实覆盖当前明细。
            if (! empty($route['direct_accessory']) && empty($node['routing_operation_id'])) {
                if (! $operations->contains(fn ($op) => $op->shipment_operation_type_snapshot === $type)) return false;
            } elseif (! $operations->contains('routing_operation_id', $node['routing_operation_id'] ?? null)) return false;
        }
        return true;
    }

    public function packageReadiness(\Illuminate\Support\Collection $shipments, ?array $sourceContexts = null): array
    {
        $shipments = new \Illuminate\Database\Eloquent\Collection($shipments->all());
        $shipments->load(['packages', 'packingContents' => fn ($q) => $q->current()->with('shipmentLine.orderLine'),
            'packingOperations' => fn ($q) => $q->where('status', '!=', 'CANCELLED')]);
        $lines = $shipments->flatMap(fn ($shipment) => $shipment->packingContents->pluck('shipmentLine'))->filter()->unique('id');
        $sourceContexts ??= app(ShipmentSourceResolver::class)->contextsForShipmentLines($lines);
        $legacyIds = DB::table('erp_inventory_transactions')->whereIn('source_id', $shipments->pluck('id'))->where('source_type', 'sales_shipment')
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->pluck('source_id')->flip();
        $results = ShipmentSerialResult::query()->whereIn('operation_id', $shipments->flatMap(fn ($shipment) => $shipment->packingOperations->pluck('id')))
            ->get()->groupBy(fn ($row) => $row->operation_id.':'.$row->shipment_line_id);
        $readiness = [];
        foreach ($shipments as $shipment) {
            foreach ($shipment->packages as $package) {
                $contents = $shipment->packingContents->where('package_id', $package->id);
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
                    $nodes = $nodes->filter(fn ($node) => ($node['shipment_operation_type'] ?? 'packing') !== 'loading');
                    if ($nodes->isEmpty()) continue;
                    $ops = $shipment->packingOperations->where('package_id', $package->id)->filter(fn ($op) => $op->status !== 'CANCELLED'
                        && $op->shipment_operation_type_snapshot !== null && $op->shipment_operation_type_snapshot !== 'loading'
                        && in_array((int) $content->id, $op->packing_content_ids ?? [], true));
                    if ($ops->isEmpty()) { $blockers = ['包裹缺少对应产品的前置发货作业（试水/打包）。']; break; }
                    if (! $this->coversPreDispatchNodes($nodes, $ops, $route, $content->packaging_scheme_id)) {
                        $blockers = ['包裹尚未生成完整的前置发货作业，请先完成现场打包。']; break;
                    }
                    foreach ($ops as $op) {
                        $rows = $results->get($op->id.':'.$line->id, collect());
                        if (count($line->serial_snapshot['inventory_serial_ids'] ?? []) === 1 && $rows->isNotEmpty()
                            && ! $rows->contains(fn ($row) => (int) $row->round === (int) $line->quality_round && $row->status === 'completed')) {
                            $blockers = ['所选设备的本轮前置发货作业尚未全部合格完成。']; break;
                        }
                        if ($op->status !== 'COMPLETED') { $blockers = ['所选包裹的前置发货作业尚未完成，混装配件也须一并完成。']; break; }
                    }
                    if ($blockers !== []) break;
                }
                if ($blockers === [] && $contents->isEmpty()) $blockers = ['请先配置真实包裹及产品明细。'];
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
