<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\ProductionRouting;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPackingContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 发货打包用的库存来源与包装工艺解析（不依赖生产执行数据）。 */
class ShipmentSourceResolver
{
    private ?ShipmentSourceReadContext $readFacts = null;

    /** 只读工位在候选明细范围内批量预取，原写入口不使用这份快照。 */
    public function contextsForShipmentLines(\Illuminate\Support\Collection $lines): array
    {
        if ($lines->isEmpty()) return [];
        $reader = clone $this;
        $reader->readFacts = new ShipmentSourceReadContext($lines, $this);
        $contexts = [];
        foreach ($lines as $line) {
            $context = $reader->contextForShipmentLine($line);
            unset($context['source_rows']);
            $accessory = $context['direct_accessory'];
            $route = $reader->readFacts->contents->get($line->id, collect())->first()?->routing_snapshot ?? $context['routing_snapshot'];
            $context['direct_accessory'] = $accessory;
            $context['requires_route_selection'] = ! $accessory && collect($route['operations'] ?? [])->where('execution_context', 'shipment')->isEmpty();
            $contexts[(int) $line->id] = $context;
        }
        return $contexts;
    }
    /** 只在原证明仍成立时重签成本部分；设备、数量、来源截止和已选工艺保持原事实。 */
    public function repriceLegacyCostEvidence(array $movementCosts): array
    {
        if ($movementCosts === []) return [];
        $changed = DB::table('erp_inventory_transaction_items')->whereIn('id', array_keys($movementCosts))
            ->get(['id', 'item_id', 'batch_no'])->groupBy(fn ($row) => $row->item_id.':'.$row->batch_no);
        if ($changed->isEmpty()) return [];
        $lines = SalesShipmentLine::query()->whereNotNull('packing_source_snapshot')->where(function ($query) use ($changed): void {
            foreach ($changed as $rows) $query->orWhere(fn ($locator) => $locator->where('item_id', $rows->first()->item_id)->where('batch_no', $rows->first()->batch_no));
        })->orderBy('id')->lockForUpdate()->get();
        $audit = [];
        foreach ($lines as $line) {
            $before = $line->packing_source_snapshot; $after = $before;
            foreach ($after as &$source) {
                $frozen = $source['source_evidence'] ?? null;
                if (($source['source_origin'] ?? '') !== 'legacy_production_stock' || ($frozen['version'] ?? null) !== 2) continue;
                if (! $changed->get($line->item_id.':'.$line->batch_no)->contains(fn ($row) => (int) $row->id <= (int) ($frozen['ledger_through_id'] ?? 0))) continue;
                $current = $this->legacyProductionEvidence($line, $frozen);
                if (! $current || ! $this->sameEvidence($frozen, $current)) $this->costEvidenceFailure();
                $repriced = $this->legacyProductionEvidence($line, $frozen, $movementCosts);
                if (! $repriced || $this->costIndependentEvidence($current) !== $this->costIndependentEvidence($repriced)) $this->costEvidenceFailure();
                $source['source_evidence'] = $repriced;
            }
            unset($source);
            if ($this->canonicalSnapshot($before) === $this->canonicalSnapshot($after)) continue;
            $hash = fn (array $value): string => hash('sha256', json_encode($this->canonicalSnapshot($value), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
            foreach (DB::table('erp_shipment_packing_contents')->where('shipment_line_id', $line->id)->orderBy('id')->lockForUpdate()->get() as $content) {
                $contentBefore = json_decode($content->source_snapshot ?: '[]', true);
                if (! is_array($contentBefore) || $this->canonicalSnapshot($contentBefore) !== $this->canonicalSnapshot($before)) $this->costEvidenceFailure();
                $routeBefore = json_decode($content->routing_snapshot ?: 'null', true); $routeAfter = $routeBefore;
                if (isset($routeAfter['packing_route_selection'])) {
                    if (! hash_equals((string) ($routeAfter['packing_route_selection']['source_snapshot_hash'] ?? ''), $hash($before))) $this->costEvidenceFailure();
                    $routeAfter['packing_route_selection']['source_snapshot_hash'] = $hash($after);
                }
                DB::table('erp_shipment_packing_contents')->where('id', $content->id)->update([
                    'source_snapshot' => json_encode($after, JSON_THROW_ON_ERROR), 'routing_snapshot' => $routeAfter === null ? null : json_encode($routeAfter, JSON_THROW_ON_ERROR),
                ]);
                $audit[] = ['table' => 'erp_shipment_packing_contents', 'id' => (int) $content->id,
                    'before' => ['source_snapshot' => $contentBefore, 'routing_snapshot' => $routeBefore],
                    'after' => ['source_snapshot' => $after, 'routing_snapshot' => $routeAfter]];
            }
            DB::table('erp_sales_shipment_lines')->where('id', $line->id)->update(['packing_source_snapshot' => json_encode($after, JSON_THROW_ON_ERROR)]);
            $audit[] = ['table' => 'erp_sales_shipment_lines', 'id' => (int) $line->id,
                'before' => ['packing_source_snapshot' => $before], 'after' => ['packing_source_snapshot' => $after]];
        }
        return $audit;
    }

    private function costIndependentEvidence(array $evidence): array
    {
        unset($evidence['ledger_hash'], $evidence['cost_amount']);
        foreach ($evidence as &$value) if (is_array($value)) $value = $this->costIndependentEvidence($value);
        return $this->canonicalSnapshot($evidence);
    }

    private function costEvidenceFailure(): never
    {
        throw ValidationException::withMessages(['inventory_cost_amount' => '历史成品包装来源证明与原数量、身份或工艺关联不一致，不能自动重算成本。']);
    }

    public function contextForShipmentLine(SalesShipmentLine $line): array
    {
        $sources = $this->sources($line);
        $routes = []; $blockers = []; $continuations = [];
        foreach ($sources as $source) {
            if (($source['source_origin'] ?? '') === 'mfg_production') {
                $evidence = $this->manufacturingEvidence($line, (int) ($source['inventory_serial_id'] ?? 0));
                if (! $evidence || ! $this->sameEvidence($source['source_evidence'] ?? null, $evidence)) $blockers[] = '制造入库来源或原设备身份无法确认，请核对正式入库单。';
                elseif (! empty($evidence['routing_snapshot'])) $routes[$evidence['work_order_id']] = $evidence['routing_snapshot'];
                continue;
            }
            if (($source['source_origin'] ?? '') === 'legacy_production_stock') {
                $evidence = $this->legacyProductionEvidence($line, $source['source_evidence'] ?? null);
                if (! $evidence || ! $this->sameEvidence($source['source_evidence'] ?? null, $evidence)) $blockers[] = '历史成品缺少匹配原批次的正式入库证明。';
                continue;
            }
            // 新生产模块上线前，发货只认库存来源；来源无法唯一确认时仍然拦截。
            if (! app(ShipmentDirectSourcePolicy::class)->hasDirectEvidence($source)
                && ($source['source_origin'] ?? 'legacy_stock') !== 'legacy_stock') $blockers[] = '所选库存来源无法唯一确认，请核对库存批次。';
        }
        if (count($routes) > 1) $blockers[] = '发货行包含不同冻结工艺，请按来源分别配置包装。';
        // A direct shipment has no WO to freeze its route. Its own saved route is
        // therefore authoritative; later default-route edits cannot rewrite a sale.
        $route = $line->packing_source_snapshot !== null ? $line->packing_routing_snapshot : ($routes === [] ? null : reset($routes));
        if ($route === null && $line->packing_source_snapshot === null) {
            $orderLine = $line->orderLine;
            $matches = $this->readFacts ? ($this->readFacts->defaultRoutes[$line->id] ?? collect())
                : app(ProductionMasterDataService::class)->defaultRoutingMatches((int) $line->item_id,
                    $orderLine?->product_id ? (int) $orderLine->product_id : null, $orderLine?->sku_id ? (int) $orderLine->sku_id : null, false);
            if ($matches->count() > 1) $blockers[] = '该产品的默认包装工艺不唯一，请先核对工艺配置。';
            elseif ($matches->count() === 1) {
                $master = app(ProductionMasterDataService::class);
                // 工位批量预览只需路线结构，不逐行读取提成主档。正式冻结按本行的销售对象解析。
                $route = $this->readFacts ? $master->snapshot($matches->first(), (int) $line->item_id, $line->item)
                    : $master->shipmentSnapshot($matches->first(), $line);
            }
        }
        $firstContent = $this->readFacts ? $this->readFacts->contents->get($line->id, collect())->first()
            : $line->shipment->packingContents()->current()->where('shipment_line_id', $line->id)->orderBy('id')->first();
        $effectiveRoute = $firstContent?->routing_snapshot ?? $route;
        $sourceLine = clone $line;
        $sourceLine->packing_source_snapshot = $sources;
        $accessory = app(ShipmentPackingPolicy::class)->isDirectDispatchableAccessory($sourceLine, $this->readFacts?->workOrderLineIds->all());
        if (! $accessory
            && collect($effectiveRoute['operations'] ?? [])->where('execution_context', 'shipment')->isEmpty())
            $blockers[] = ShipmentPackingPolicy::MISSING_SHIPMENT_ROUTE;
        return ['routing_snapshot' => $route, 'source_rows' => $sources, 'direct_accessory' => $accessory, 'production_ready' => $blockers === [],
            'blockers' => array_values(array_unique($blockers)), 'continuations' => $continuations];
    }

    private function sources(SalesShipmentLine $line): array
    {
        // Requirements freeze the actual output, serial and quantity before stock moves.
        // A returned SN may later be produced and warehoused again; its live record must
        // never rewrite the source of an already dispatched shipment.
        if ($line->packing_source_snapshot !== null) return $this->snapshotRows($line);
        $rows = []; $serialIds = (array) data_get($line->serial_snapshot, 'inventory_serial_ids', []);
        $factor = bccomp((string) $line->base_qty, '0', 8) > 0 ? bcdiv((string) $line->sales_qty, (string) $line->base_qty, 12) : '0';
        if ($serialIds !== []) {
            $allocatedSalesQty = '0';
            foreach (array_values($serialIds) as $index => $id) {
                $serial = $this->readFacts ? $this->readFacts->serials->where('item_id', $line->item_id)->get($id)
                    : DB::table('erp_inventory_serials')->where('id', $id)->where('item_id', $line->item_id)->first();
                $outputId = null;
                $origin = ! $serial ? 'unresolved' : ($serial->source_document_type === 'production_output' ? 'production' : 'legacy_stock');
                $evidence = ! $outputId && $origin === 'legacy_stock' ? $this->directEvidence($line, $serial ? (array) $serial : null) : null;
                if ($serial?->source_document_type === 'mfg_receipt') {
                    $evidence = $this->manufacturingEvidence($line, (int) $id);
                    $origin = $evidence ? 'mfg_production' : 'unresolved';
                }
                $last = $index === count($serialIds) - 1 && bccomp((string) $line->base_qty, (string) count($serialIds), 8) === 0;
                $salesQty = app(ShipmentDirectSourcePolicy::class)->salesQuantitySlice((string) $line->sales_qty, (string) $line->base_qty, '1', $allocatedSalesQty, $last);
                $allocatedSalesQty = bcadd($allocatedSalesQty, $salesQty, 8);
                $rows[] = $this->row($line, $outputId, '1', $salesQty, (int) $id, $evidence['source_origin'] ?? $origin, $evidence);
            }
            $remaining = bcsub((string) $line->base_qty, (string) count($serialIds), 8);
            if (bccomp($remaining, '0', 8) > 0) {
                $evidence = $this->directEvidence($line);
                $rows[] = $this->row($line, null, $remaining, bcsub((string) $line->sales_qty, $allocatedSalesQty, 8), null, $evidence['source_origin'] ?? 'unresolved', $evidence);
            } elseif (bccomp($remaining, '0', 8) < 0) {
                $rows[] = $this->row($line, null, $remaining, bcmul($remaining, $factor, 8), null, 'unresolved');
            }
            return $rows;
        }
        if ($evidence = $this->manufacturingEvidence($line, 0)) {
            return [$this->row($line, null, (string) $line->base_qty, (string) $line->sales_qty, null, 'mfg_production', $evidence)];
        }
        $reservation = $this->readFacts ? $this->readFacts->reservations->get($line->inventory_reservation_id)
            : DB::table('erp_inventory_reservations')->where('id', $line->inventory_reservation_id)->first();
        $balance = $reservation ? ($this->readFacts ? $this->readFacts->balances->get($reservation->inventory_balance_id)
            : DB::table('erp_inventory_balances')->where('id', $reservation->inventory_balance_id)->first()) : null;
        if (! $balance) $balance = $this->readFacts ? $this->readFacts->balances->where('item_id', $line->item_id)->where('warehouse_id', $line->warehouse_id)
            ->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)->first()
            : DB::table('erp_inventory_balances')->where('item_id', $line->item_id)
                ->where('warehouse_id', $line->warehouse_id)->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)->first();
        $outputId = null;
        $origin = ! $balance ? 'unresolved' : ($this->hasProductionSource($balance) ? 'production' : 'legacy_stock');
        $evidence = ! $outputId && $origin === 'legacy_stock' ? $this->directEvidence($line) : null;
        if ($origin === 'production' && ($legacy = $this->legacyProductionEvidence($line))) { $origin = 'legacy_production_stock'; $evidence = $legacy; }
        return [$this->row($line, $outputId, (string) $line->base_qty, (string) $line->sales_qty, null, $evidence['source_origin'] ?? $origin, $evidence)];
    }

    private function snapshotRows(SalesShipmentLine $line): array
    {
        $snapshot = $line->packing_source_snapshot;
        $rows = []; $baseTotal = '0'; $salesTotal = '0';
        if (! is_array($snapshot) || $snapshot === []) return [$this->row($line, null, (string) $line->base_qty, (string) $line->sales_qty, null, 'unresolved')];
        foreach ($snapshot as $source) {
            if (! is_array($source) || ! preg_match('/^\d+(?:\.\d+)?$/D', (string) ($source['base_qty'] ?? ''))
                || ! preg_match('/^\d+(?:\.\d+)?$/D', (string) ($source['sales_qty'] ?? ''))
                || bccomp((string) $source['base_qty'], '0', 8) <= 0) {
                return [$this->row($line, null, (string) $line->base_qty, (string) $line->sales_qty, null, 'unresolved')];
            }
            $outputId = empty($source['output_record_id']) ? null : (int) $source['output_record_id'];
            $origin = $source['source_origin'] ?? ($outputId ? 'production' : 'legacy_stock');
            if (! in_array($origin, array_merge(['production', 'mfg_production', 'legacy_production_stock', 'legacy_stock', 'unresolved'], ShipmentDirectSourcePolicy::ORIGINS), true)) $origin = 'unresolved';
            $evidence = isset($source['source_evidence']) && is_array($source['source_evidence']) ? $source['source_evidence'] : null;
            if (in_array($origin, ShipmentDirectSourcePolicy::ORIGINS, true) && ! $this->validFrozenDirectEvidence($line, $source)) {
                $origin = 'unresolved'; $evidence = null;
            }
            $rows[] = $this->row($line, $outputId, (string) $source['base_qty'], (string) $source['sales_qty'],
                empty($source['inventory_serial_id']) ? null : (int) $source['inventory_serial_id'], $origin, $evidence);
            $baseTotal = bcadd($baseTotal, (string) $source['base_qty'], 8); $salesTotal = bcadd($salesTotal, (string) $source['sales_qty'], 8);
        }
        if (bccomp($baseTotal, (string) $line->base_qty, 8) !== 0 || bccomp($salesTotal, (string) $line->sales_qty, 8) !== 0) {
            return [$this->row($line, null, (string) $line->base_qty, (string) $line->sales_qty, null, 'unresolved')];
        }
        return $rows;
    }

    private function hasProductionSource(object $balance): bool
    {
        return $balance->material_lot_id && ($this->readFacts ? $this->readFacts->lots->get($balance->material_lot_id)?->source_type === 'production_output_record'
            : DB::table('erp_material_lots')->where('id', $balance->material_lot_id)->where('source_type', 'production_output_record')->exists());
    }

    private function directEvidence(SalesShipmentLine $line, ?array $serial = null): ?array
    {
        $reservation = $this->readFacts ? $this->readFacts->reservations->get($line->inventory_reservation_id)
            : DB::table('erp_inventory_reservations')->where('id', $line->inventory_reservation_id)->first();
        $balance = $reservation ? ($this->readFacts ? $this->readFacts->balances->get($reservation->inventory_balance_id)
            : DB::table('erp_inventory_balances')->where('id', $reservation->inventory_balance_id)->first()) : null;
        if (! $reservation || ! $balance) return null;
        $item = $this->readFacts ? $line->item : Item::find($line->item_id);
        // The order's explicit supply decision wins over later master-data edits.
        // A missing historical decision may use current qualification only when
        // the actual stock has no production-origin marker and has a real receipt.
        $strategy = data_get($line->orderLine?->item_match_snapshot, 'fulfillment_strategy');
        $purchase = $strategy === 'purchase' || ($strategy === null && ($item?->isPurchaseFulfilledItem() ?? false));
        $facts = ($this->readFacts ? $this->readFacts->inboundFacts($line) : $this->inboundFacts($line)->get())->map(fn ($fact) => (array) $fact)->all();
        return app(ShipmentDirectSourcePolicy::class)->inventoryEvidence($line->getAttributes(), (array) $reservation, (array) $balance,
            $facts, $purchase, $this->hasProductionSource($balance), $serial);
    }

    private function inboundFacts(SalesShipmentLine $line): \Illuminate\Database\Query\Builder
    {
        $origin = $line->preparation_snapshot ?? [];
        return $this->inboundFactsAt((int) $line->item_id, (int) ($origin['warehouse_id'] ?? $line->warehouse_id),
            (int) ($origin['location_id'] ?? $line->location_id), (string) $line->batch_no);
    }

    /**
     * 直接来源包括采购到货、手工调整、期初入库，以及携带来源口径的库存调拨入库。
     * 调拨入库的 cost_source_type 记录其来源口径（见 ShipmentDirectSourcePolicy::TRANSFER_*）。
     */
    public function inboundFactsAt(int $itemId, int $warehouseId, int $locationId, string $batchNo): \Illuminate\Database\Query\Builder
    {
        return DB::table('erp_inventory_transaction_items as inbound')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'inbound.transaction_id')
            ->where('inbound.item_id', $itemId)->where('inbound.warehouse_id', $warehouseId)
            ->where('inbound.location_id', $locationId)->where('inbound.batch_no', $batchNo)
            ->where('inbound.change_qty', '>', 0)->where('tx.posting_status', 'posted')
            ->where(fn ($types) => $types->where(fn ($purchase) => $purchase->where('inbound.source_type', 'purchase_receipt')
                ->whereIn('tx.transaction_type', ['purchase_receipt_posting', 'purchase_receipt_quality_release']))
                ->orWhere(fn ($stock) => $stock->where('inbound.source_type', 'inventory_adjustment')->where('tx.source_type', 'inventory_adjustment')->where('tx.transaction_type', 'manual_adjustment'))
                ->orWhere(fn ($opening) => $opening->where('inbound.source_type', 'opening_inventory')
                    ->where('tx.source_type', 'opening_inventory')->where('tx.transaction_type', 'opening_inbound'))
                ->orWhere(fn ($transfer) => $transfer->where('inbound.source_type', 'inventory_transfer')
                    ->where(fn ($mode) => $mode->where('tx.transaction_type', 'inventory_transfer')
                        ->orWhere(fn ($split) => $split->where('tx.transaction_type', 'inventory_transfer_inbound')
                            ->whereExists(fn ($posted) => $posted->selectRaw('1')->from('erp_inventory_transfers as confirmed_transfer')
                                ->whereColumn('confirmed_transfer.id', 'inbound.source_id')->where('confirmed_transfer.transfer_status', 'posted')
                                ->whereColumn('confirmed_transfer.inbound_transaction_id', 'tx.id')->whereNotNull('confirmed_transfer.confirmed_at'))))
                    ->whereIn('inbound.cost_source_type', ShipmentDirectSourcePolicy::TRANSFER_SOURCES)))
            ->select('inbound.id', 'inbound.transaction_id', 'inbound.item_id', 'inbound.warehouse_id', 'inbound.location_id', 'inbound.batch_no', 'inbound.unit_id',
                'inbound.source_type', 'inbound.source_id', 'inbound.source_item_id', 'inbound.change_qty', 'inbound.cost_source_type', 'tx.transaction_type', 'tx.posting_status');
    }

    private function validFrozenDirectEvidence(SalesShipmentLine $line, array $source): bool
    {
        if (! app(ShipmentDirectSourcePolicy::class)->hasDirectEvidence($source)) return false;
        $evidence = $source['source_evidence'];
        foreach (['item_id', 'warehouse_id', 'location_id', 'batch_no', 'unit_id', 'inventory_reservation_id'] as $field) {
            $value = in_array($field, ['warehouse_id', 'location_id'], true) ? data_get($line->preparation_snapshot, $field, $line->{$field}) : $line->{$field};
            if ((string) ($evidence[$field] ?? '') !== (string) $value) return false;
        }
        if ((int) ($source['inventory_serial_id'] ?? 0) !== (int) ($evidence['inventory_serial_id'] ?? 0)) return false;
        $ids = array_column($evidence['inbound_facts'], 'id');
        $live = $this->readFacts ? $this->readFacts->inboundFacts($line)->whereIn('id', $ids)->keyBy('id')
            : $this->inboundFacts($line)->whereIn('inbound.id', $ids)->get()->keyBy('id');
        foreach ($evidence['inbound_facts'] as $fact) {
            $row = $live->get($fact['id'] ?? 0);
            if (! $row) return false;
            foreach ($fact as $key => $value) if ((string) ($row->{$key} ?? '') !== (string) $value) return false;
        }
        return count($ids) === $live->count();
    }

    private function directShipmentCompleted(SalesShipmentLine $line): bool
    {
        $shipment = $line->shipment;
        if (! $shipment || ! in_array($shipment->shipment_status, ['partially_shipped', 'shipped', 'completed'], true) || ! $shipment->shipped_at || $line->line_status !== 'shipped') return false;
        $posted = DB::table('erp_inventory_transaction_items as outbound')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'outbound.transaction_id')
            ->where(fn ($q) => $q->where(fn ($old) => $old->where('tx.source_type', 'sales_shipment')->where('tx.source_id', $line->shipment_id))
                ->orWhere(fn ($batch) => $batch->where('tx.source_type', 'sales_shipment_dispatch')->whereIn('tx.source_id', DB::table('erp_shipment_dispatches')->where('shipment_id', $line->shipment_id)->select('id'))))
            ->where('tx.transaction_type', 'sales_shipment_outbound')->where('tx.posting_status', 'posted')
            ->where('outbound.source_type', 'sales_shipment')->where('outbound.source_id', $line->shipment_id)->where('outbound.source_item_id', $line->id)
            ->where('outbound.item_id', $line->item_id)->where('outbound.warehouse_id', $line->warehouse_id)->where('outbound.location_id', $line->location_id)
            ->where('outbound.batch_no', $line->batch_no)->where('outbound.change_qty', bcsub('0', (string) $line->base_qty, 8))
            ->select('outbound.*', 'tx.posting_status', 'tx.transaction_type')->first();
        if (! $posted) return false;
        $contents = DB::table('erp_shipment_packing_contents')->where('shipment_id', $line->shipment_id)->where('shipment_line_id', $line->id)->get()
            ->map(fn ($content) => (array) $content)->all();
        $operations = DB::table('erp_shipment_packing_operations')->where('shipment_id', $line->shipment_id)->get()->map(fn ($op) => (array) $op)->all();
        $currentContents = ShipmentPackingContent::query()->current()->where('shipment_id', $line->shipment_id)->get();
        foreach ($operations as &$operation) {
            // 冻结计划保留原分摊口径；发货证明只核对仍在本次包裹中的有效商品。
            $ids = json_decode((string) $operation['packing_content_ids'], true) ?: [];
            $currentQuantity = $currentContents->whereIn('id', $ids)->reduce(fn ($quantity, $content) => bcadd($quantity, (string) $content->base_qty, 8), '0');
            $operation['planned_base_qty'] = $currentQuantity;
            if (bccomp((string) $operation['completed_base_qty'], $currentQuantity, 8) > 0) $operation['completed_base_qty'] = $currentQuantity;
            $result = DB::table('erp_shipment_serial_results')->where('operation_id', $operation['id'])->where('shipment_line_id', $line->id)->where('round', $line->quality_round)->first();
            if ($result) {
                $operation['planned_base_qty'] = '1'; $operation['completed_base_qty'] = $result->status === 'completed' ? '1' : '0';
                $operation['status'] = $result->status === 'completed' ? 'COMPLETED' : 'WAITING'; $operation['quality_result'] = $result->quality_result;
            }
        }
        unset($operation);
        return app(ShipmentDirectSourcePolicy::class)->shipmentCompleted($line->getAttributes(), $shipment->getAttributes(), (array) $posted,
            $line->packing_routing_snapshot ?? [], $contents, $operations);
    }

    private function row(SalesShipmentLine $line, ?int $outputId, string $qty, string $salesQty, ?int $serialId, ?string $origin = null, ?array $evidence = null): array
    {
        $row = ['source_key' => $line->id.':'.($serialId ?: 'batch'), 'shipment_line_id' => (int) $line->id,
            'sales_order_line_id' => (int) $line->sales_order_line_id, 'output_record_id' => $outputId,
            'base_qty' => $qty, 'sales_qty' => $salesQty, 'inventory_serial_id' => $serialId,
            'source_origin' => $origin ?? ($outputId ? 'production' : 'legacy_stock'),
            'trace_status' => $outputId || ($origin === 'mfg_production' && $evidence !== null) ? 'complete' : 'pending'];
        if ($evidence !== null) $row['source_evidence'] = $evidence;
        // 工位只判来源与路线，不展示历史出库追溯；详情仍核对完整出库证明。
        if (! $this->readFacts && app(ShipmentDirectSourcePolicy::class)->hasDirectEvidence($row) && $this->directShipmentCompleted($line)) $row['trace_status'] = 'complete';
        return $row;
    }

    private function sameEvidence(?array $frozen, array $current): bool
    {
        // MySQL JSON objects may reorder keys; lists and scalar types remain authoritative.
        return $frozen !== null && $this->canonicalSnapshot($frozen) === $this->canonicalSnapshot($current);
    }

    private function canonicalSnapshot(array $snapshot): array
    {
        if (! array_is_list($snapshot)) ksort($snapshot, SORT_STRING);
        foreach ($snapshot as &$value) if (is_array($value)) $value = $this->canonicalSnapshot($value);
        return $snapshot;
    }

    private function manufacturingEvidence(SalesShipmentLine $line, int $serialId): ?array
    {
        if (! $serialId) {
            // 无 SN 的直交仍须追溯本批正式入库预留；移待发后用原来源快照核对，不能借当前库位猜来源。
            $reservation = $this->readFacts ? $this->readFacts->reservations->where('source_type', \App\Models\Erp\InventoryReservation::SOURCE_SALES_ORDER)
                ->where('source_order_id', $line->shipment->sales_order_id)->where('source_order_line_id', $line->sales_order_line_id)
                ->where('sales_order_fulfillment_id', $line->sales_order_fulfillment_id)->where('item_id', $line->item_id)->get($line->inventory_reservation_id)
                : DB::table('erp_inventory_reservations')->where('id', $line->inventory_reservation_id)
                ->where('source_type', \App\Models\Erp\InventoryReservation::SOURCE_SALES_ORDER)
                ->where('source_order_id', $line->shipment->sales_order_id)->where('source_order_line_id', $line->sales_order_line_id)
                ->where('sales_order_fulfillment_id', $line->sales_order_fulfillment_id)->where('item_id', $line->item_id)->first();
            $snapshot = $reservation ? json_decode($reservation->reservation_snapshot ?: 'null', true) : null;
            $receipt = ! empty($snapshot['mfg_receipt_id']) ? ($this->readFacts ? $this->readFacts->receipts->get($snapshot['mfg_receipt_id'])
                : DB::table('erp_mfg_receipts')->where('id', $snapshot['mfg_receipt_id'])->first()) : null;
            $wo = $receipt ? ($this->readFacts ? $this->readFacts->workOrders->where('item_id', $line->item_id)
                ->where('sales_order_id', $line->shipment->sales_order_id)->where('sales_order_line_id', $line->sales_order_line_id)
                ->where('sales_fulfillment_id', $line->sales_order_fulfillment_id)->get($receipt->work_order_id)
                : DB::table('erp_mfg_work_orders')->where('id', $receipt->work_order_id)->where('item_id', $line->item_id)
                ->where('sales_order_id', $line->shipment->sales_order_id)->where('sales_order_line_id', $line->sales_order_line_id)
                ->where('sales_fulfillment_id', $line->sales_order_fulfillment_id)->first()) : null;
            if (! $receipt || ! $wo || (int) ($snapshot['mfg_work_order_id'] ?? 0) !== (int) $wo->id
                || (string) $line->batch_no !== (string) $wo->work_order_no
                || (int) $receipt->warehouse_id !== (int) data_get($line->preparation_snapshot, 'warehouse_id', $line->warehouse_id)
                || (int) $receipt->location_id !== (int) data_get($line->preparation_snapshot, 'location_id', $line->location_id)
                || bccomp((string) $line->base_qty, '0', 8) <= 0 || bccomp((string) $line->base_qty, (string) $receipt->qty, 8) > 0
                || bccomp((string) $line->base_qty, (string) $reservation->reserved_qty, 8) !== 0
                || bccomp((string) ($snapshot['receipt_qty'] ?? '0'), (string) $receipt->qty, 8) !== 0) return null;
            $posted = $this->readFacts ? $this->readFacts->ledger->get($line->id, collect())
                ->where('transaction_id', $receipt->inventory_transaction_id)->where('transaction_source_type', 'mfg_receipt')->where('transaction_source_id', $receipt->id)
                ->where('transaction_type', 'production_receipt_inbound')->where('source_type', 'mfg_receipt')->where('source_id', $receipt->id)
                ->where('warehouse_id', $receipt->warehouse_id)->where('location_id', $receipt->location_id)->where('batch_no', $wo->work_order_no)
                ->where('unit_id', $line->unit_id)->first(fn ($row) => bccomp((string) $row->change_qty, (string) $receipt->qty, 8) === 0)
                : DB::table('erp_inventory_transaction_items as inbound')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'inbound.transaction_id')
                ->where('tx.id', $receipt->inventory_transaction_id)->where('tx.source_type', 'mfg_receipt')->where('tx.source_id', $receipt->id)
                ->where('tx.transaction_type', 'production_receipt_inbound')->where('tx.posting_status', 'posted')
                ->where('inbound.source_type', 'mfg_receipt')->where('inbound.source_id', $receipt->id)->where('inbound.item_id', $line->item_id)
                ->where('inbound.warehouse_id', $receipt->warehouse_id)->where('inbound.location_id', $receipt->location_id)
                ->where('inbound.batch_no', $wo->work_order_no)->where('inbound.unit_id', $line->unit_id)->where('inbound.change_qty', $receipt->qty)->first(['inbound.id']);
            if (! $posted) return null;
            return ['version' => 2, 'source_origin' => 'mfg_production', 'mfg_receipt_id' => (int) $receipt->id,
                'work_order_id' => (int) $wo->id, 'inventory_reservation_id' => (int) $reservation->id,
                'item_id' => (int) $line->item_id, 'base_qty' => (string) $line->base_qty,
                'inventory_transaction_id' => (int) $receipt->inventory_transaction_id, 'inventory_transaction_item_id' => (int) $posted->id,
                'routing_snapshot' => json_decode($wo->routing_snapshot ?: 'null', true)];
        }
        $serial = $serialId ? ($this->readFacts ? $this->readFacts->serials->where('item_id', $line->item_id)->where('source_document_type', 'mfg_receipt')->get($serialId)
            : DB::table('erp_inventory_serials')->where('id', $serialId)->where('item_id', $line->item_id)->where('source_document_type', 'mfg_receipt')->first()) : null;
        if (! $serial) return null;
        $receipt = $this->readFacts ? $this->readFacts->receipts->get($serial->source_document_id) : DB::table('erp_mfg_receipts')->where('id', $serial->source_document_id)->first();
        $unit = $this->readFacts ? $this->readFacts->units->where('inventory_serial_id', $serial->id)->where('serial_no', $serial->serial_no)->first()
            : DB::table('erp_mfg_work_order_units')->where('inventory_serial_id', $serial->id)->where('serial_no', $serial->serial_no)->first();
        $wo = $receipt ? ($this->readFacts ? $this->readFacts->workOrders->where('item_id', $line->item_id)->get($receipt->work_order_id)
            : DB::table('erp_mfg_work_orders')->where('id', $receipt->work_order_id)->where('item_id', $line->item_id)->first()) : null;
        if (! $receipt || ! $wo || ! $unit || (int) $unit->work_order_id !== (int) $wo->id) return null;
        $posted = $this->readFacts ? $this->readFacts->transactions->where('source_type', 'mfg_receipt')->where('source_id', $receipt->id)
            ->where('transaction_type', 'production_receipt_inbound')->where('posting_status', 'posted')->get($receipt->inventory_transaction_id)
            : DB::table('erp_inventory_transactions')->where('id', $receipt->inventory_transaction_id)->where('source_type', 'mfg_receipt')
            ->where('source_id', $receipt->id)->where('transaction_type', 'production_receipt_inbound')->where('posting_status', 'posted')->first();
        if (! $posted) return null;
        return ['version' => 1, 'source_origin' => 'mfg_production', 'mfg_receipt_id' => (int) $receipt->id,
            'work_order_id' => (int) $wo->id, 'unit_id' => (int) $unit->id, 'inventory_serial_id' => (int) $serial->id,
            'inventory_transaction_id' => (int) $posted->id, 'routing_snapshot' => json_decode($wo->routing_snapshot ?: 'null', true)];
    }

    private function legacyProductionEvidence(SalesShipmentLine $line, ?array $frozen = null, array $movementCosts = []): ?array
    {
        $balanceId = data_get($line->preparation_snapshot, 'inventory_balance_id');
        if (! $balanceId) $balanceId = $this->readFacts ? $this->readFacts->reservations->get($line->inventory_reservation_id)?->inventory_balance_id
            : DB::table('erp_inventory_reservations')->where('id', $line->inventory_reservation_id)->value('inventory_balance_id');
        $balance = $balanceId ? ($this->readFacts ? $this->readFacts->balances->where('item_id', $line->item_id)->get($balanceId)
            : DB::table('erp_inventory_balances')->where('id', $balanceId)->where('item_id', $line->item_id)->first()) : null;
        $item = $this->readFacts ? $line->item : Item::find($line->item_id);
        $lot = $balance?->material_lot_id ? ($this->readFacts ? $this->readFacts->lots->where('item_id', $line->item_id)->where('material_form', 'PRODUCT')
            ->where('source_type', 'production_output_record')->whereNull('configuration_id')->whereNull('stage_id')->get($balance->material_lot_id)
            : DB::table('erp_material_lots')->where('id', $balance->material_lot_id)->where('item_id', $line->item_id)
                ->where('material_form', 'PRODUCT')->where('source_type', 'production_output_record')->whereNull('configuration_id')->whereNull('stage_id')->first()) : null;
        if (! $lot || $item?->item_type !== 'finished_product' || $item->materialManagementMode() !== 'quantity') return null;
        if (($frozen['version'] ?? null) === 2) return $this->legacyTransferredEvidence($line, $balance, $lot, $frozen, $movementCosts);
        if ($frozen !== null && (($frozen['version'] ?? null) !== 1 || ! is_array($frozen['inbound_facts'] ?? null))) return null;
        $facts = $this->readFacts ? $this->readFacts->ledger->get($line->id, collect())->where('material_lot_id', $lot->id)
            ->where('warehouse_id', $balance->warehouse_id)->where('location_id', $balance->location_id)->where('change_qty', '>', 0)
            ->where('source_type', 'work_order_finished_goods_receipt')->where('transaction_type', 'finished_goods_receipt')
            ->when($frozen !== null, fn ($rows) => $rows->whereIn('id', array_column($frozen['inbound_facts'] ?? [], 'id')))
            ->map(fn ($row) => ['id' => $row->id, 'transaction_id' => $row->transaction_id, 'change_qty' => $row->change_qty, 'source_type' => $row->source_type, 'source_id' => $row->source_id])->values()->all()
            : DB::table('erp_inventory_transaction_items as inbound')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'inbound.transaction_id')
            ->where('inbound.item_id', $line->item_id)->where('inbound.material_lot_id', $lot->id)->where('inbound.warehouse_id', $balance->warehouse_id)
            ->where('inbound.location_id', $balance->location_id)->where('inbound.batch_no', $line->batch_no)->where('inbound.change_qty', '>', 0)
            ->where('inbound.source_type', 'work_order_finished_goods_receipt')->where('tx.transaction_type', 'finished_goods_receipt')->where('tx.posting_status', 'posted')
            ->when($frozen !== null, fn ($query) => $query->whereIn('inbound.id', array_column($frozen['inbound_facts'] ?? [], 'id')))
            ->orderBy('inbound.id')->get(['inbound.id', 'inbound.transaction_id', 'inbound.change_qty', 'inbound.source_type', 'inbound.source_id'])->map(fn ($row) => (array) $row)->all();
        $quantity = array_reduce($facts, fn ($sum, $fact) => bcadd($sum, (string) $fact['change_qty'], 8), '0');
        if ($facts === [] || bccomp($quantity, (string) $line->base_qty, 8) < 0) {
            return $frozen === null ? $this->legacyTransferredEvidence($line, $balance, $lot) : null;
        }
        return ['version' => 1, 'source_origin' => 'legacy_production_stock', 'material_lot_id' => (int) $lot->id,
            'inventory_balance_id' => (int) $balance->id, 'item_id' => (int) $line->item_id, 'source_output_id' => (int) $lot->source_id, 'inbound_facts' => $facts];
    }

    /** 历史无号成品按正式流水守恒追溯；冻结截止后自身待发移位、出库不能改写原来源。 */
    private function legacyTransferredEvidence(SalesShipmentLine $line, object $balance, object $lot, ?array $frozen = null, array $movementCosts = []): ?array
    {
        if ((string) $balance->batch_no !== (string) $line->batch_no || (int) $balance->unit_id !== (int) $line->unit_id
            || bccomp((string) $line->base_qty, '0', 8) <= 0) return null;
        $cutoff = $frozen['ledger_through_id'] ?? null;
        if ($frozen !== null && (! is_int($cutoff) || $cutoff <= 0)) return null;
        $facts = $this->readFacts ? $this->readFacts->legacyFacts($line, $cutoff)
            : DB::table('erp_inventory_transaction_items as fact')->join('erp_inventory_transactions as tx', 'tx.id', '=', 'fact.transaction_id')
            ->where('fact.item_id', $line->item_id)->where('fact.batch_no', $line->batch_no)->where('tx.posting_status', 'posted')
            ->when($cutoff !== null, fn ($query) => $query->where('fact.id', '<=', $cutoff))->orderBy('fact.id')
            ->get(['fact.id', 'fact.transaction_id', 'fact.item_id', 'fact.warehouse_id', 'fact.location_id', 'fact.batch_no', 'fact.unit_id',
                'fact.material_lot_id', 'fact.change_qty', 'fact.cost_amount', 'fact.source_type', 'fact.source_id', 'fact.source_item_id',
                'tx.transaction_type', 'tx.source_type as transaction_source_type', 'tx.source_id as transaction_source_id'])
            ->map(fn ($fact) => (array) $fact)->all();
        if ($facts === [] || ($cutoff !== null && (int) end($facts)['id'] !== $cutoff)) return null;
        $pairs = $this->legacyMovementPairs($facts, (int) $lot->id, (int) $line->unit_id);
        // 原证明先按旧流水和调拨缓存核实；改价只替换金额，成对移位的新成本仍须守恒。
        foreach ($facts as &$fact) if (array_key_exists($fact['id'], $movementCosts)) $fact['cost_amount'] = (string) $movementCosts[$fact['id']];
        unset($fact);
        $byId = array_column($facts, null, 'id');
        foreach ($pairs as $outId => $inId) if (bccomp(bcadd((string) $byId[$outId]['cost_amount'], (string) $byId[$inId]['cost_amount'], 4), '0', 4) !== 0) return null;
        $returns = $this->legacyReturnLinks($facts);
        $proven = []; $moving = []; $sold = []; $returned = []; $restocked = []; $receipts = []; $returnProof = [];
        foreach ($facts as $fact) {
            $key = $fact['warehouse_id'].':'.$fact['location_id'];
            $quantity = (string) $fact['change_qty'];
            $available = $proven[$key] ?? '0';
            $matchesLot = (int) $fact['material_lot_id'] === (int) $lot->id && (int) $fact['unit_id'] === (int) $line->unit_id;
            if (bccomp($quantity, '0', 8) < 0) {
                $required = bcsub('0', $quantity, 8);
                $covered = $matchesLot && bccomp($available, $required, 8) >= 0;
                if ($covered && isset($pairs[$fact['id']])) $moving[$pairs[$fact['id']]] = $required;
                if ($covered && $fact['transaction_type'] === 'sales_shipment_outbound' && $fact['source_type'] === 'sales_shipment') $sold[$fact['id']] = $required;
                // 无法证明的入库不扩充来源；所有出库先扣证明量，不能用回流重复放大原入库。
                $proven[$key] = bccomp($available, $required, 8) > 0 ? bcsub($available, $required, 8) : '0';
                continue;
            }
            if (! $matchesLot || bccomp($quantity, '0', 8) <= 0) continue;
            $credit = $moving[$fact['id']] ?? '0';
            if ($fact['source_type'] === 'work_order_finished_goods_receipt' && $fact['transaction_type'] === 'finished_goods_receipt') {
                $credit = $quantity; $receipts[] = $fact;
            } elseif ($fact['source_type'] === 'sales_return_receipt' && $fact['transaction_type'] === 'sales_return_inbound'
                && $fact['transaction_source_type'] === 'sales_return_receipt' && (int) $fact['transaction_source_id'] === (int) $fact['source_id']) {
                $remaining = $quantity; $eventProof = [];
                foreach ($returns[$fact['source_item_id']] ?? [] as $link) {
                    if ((int) $link['receipt_id'] !== (int) $fact['source_id'] || (int) $link['item_id'] !== (int) $fact['item_id']
                        || (int) $link['warehouse_id'] !== (int) $fact['warehouse_id'] || (int) $link['location_id'] !== (int) $fact['location_id']
                        || (string) $link['batch_no'] !== (string) $fact['batch_no']
                        || ($link['base_unit_id'] !== null && (int) $link['base_unit_id'] !== (int) $fact['unit_id'])) continue;
                    $limit = bcsub((string) $link['allocated_base_qty'], $returned[$link['id']] ?? '0', 8);
                    $lineLimit = bcsub((string) $link['restock_base_qty'], $restocked[$fact['source_item_id']] ?? '0', 8);
                    $take = $remaining;
                    foreach ([$limit, $lineLimit, $sold[$link['outbound_transaction_item_id']] ?? '0'] as $maximum) {
                        if (bccomp($maximum, $take, 8) < 0) $take = $maximum;
                    }
                    if (bccomp($take, '0', 8) <= 0) continue;
                    $remaining = bcsub($remaining, $take, 8);
                    $returned[$link['id']] = bcadd($returned[$link['id']] ?? '0', $take, 8);
                    $restocked[$fact['source_item_id']] = bcadd($restocked[$fact['source_item_id']] ?? '0', $take, 8);
                    $sold[$link['outbound_transaction_item_id']] = bcsub($sold[$link['outbound_transaction_item_id']], $take, 8);
                    $eventProof[] = ['inbound_id' => (int) $fact['id'], 'allocation_id' => (int) $link['id'],
                        'outbound_id' => (int) $link['outbound_transaction_item_id'], 'quantity' => $take];
                    if (bccomp($remaining, '0', 8) === 0) break;
                }
                if (bccomp($remaining, '0', 8) === 0) { $credit = $quantity; array_push($returnProof, ...$eventProof); }
            }
            $proven[$key] = bcadd($available, $credit, 8);
        }
        $quantity = $proven[$balance->warehouse_id.':'.$balance->location_id] ?? '0';
        if ($receipts === [] || bccomp($quantity, (string) $line->base_qty, 8) < 0) return null;
        return ['version' => 2, 'source_origin' => 'legacy_production_stock', 'material_lot_id' => (int) $lot->id,
            'inventory_balance_id' => (int) $balance->id, 'item_id' => (int) $line->item_id, 'source_output_id' => (int) $lot->source_id,
            'ledger_through_id' => (int) end($facts)['id'], 'proven_qty' => $quantity, 'inbound_facts' => $receipts,
            // 只冻结已发生的退回分配；后续分次收货增加 posted 数量或调整未接收额度不改旧证明。
            'ledger_hash' => hash('sha256', json_encode([$facts, $pairs, $returnProof], JSON_THROW_ON_ERROR))];
    }

    /** 调拨必须有已过账单据和真实源余额；发货内部移位只认同一次正式日志的成对流水。 */
    private function legacyMovementPairs(array $facts, int $lotId, int $unitId): array
    {
        $groups = [];
        foreach ($facts as $fact) {
            if (in_array($fact['source_type'], ['inventory_transfer', 'sales_shipment_movement'], true)) {
                $group = $fact['source_type'] === 'inventory_transfer' ? $fact['source_type'].':'.$fact['source_id'].':'.$fact['source_item_id']
                    : $fact['transaction_id'].':'.$fact['source_type'].':'.$fact['source_item_id'];
                $groups[$group][] = $fact;
            }
        }
        $pairs = [];
        foreach ($groups as $group) {
            if (count($group) !== 2) continue;
            [$out, $in] = $group;
            if (bccomp((string) $out['change_qty'], '0', 8) >= 0 || bccomp((string) $in['change_qty'], '0', 8) <= 0
                || bccomp(bcadd((string) $out['change_qty'], (string) $in['change_qty'], 8), '0', 8) !== 0
                || bccomp(bcadd((string) $out['cost_amount'], (string) $in['cost_amount'], 4), '0', 4) !== 0
                || bccomp((string) $out['cost_amount'], '0', 4) > 0 || bccomp((string) $in['cost_amount'], '0', 4) < 0
                || (int) $out['material_lot_id'] !== $lotId || (int) $in['material_lot_id'] !== $lotId
                || (int) $out['unit_id'] !== $unitId || (int) $in['unit_id'] !== $unitId
                || (int) $out['source_id'] !== (int) $in['source_id'] || (int) $out['location_id'] === (int) $in['location_id']
                || $out['transaction_source_type'] !== $out['source_type'] || (int) $out['transaction_source_id'] !== (int) $out['source_id']) continue;
            if ($out['source_type'] === 'inventory_transfer') {
                $single = $out['transaction_type'] === 'inventory_transfer' && $in['transaction_type'] === 'inventory_transfer'
                    && (int) $out['transaction_id'] === (int) $in['transaction_id'];
                $split = $out['transaction_type'] === 'inventory_transfer_outbound' && $in['transaction_type'] === 'inventory_transfer_inbound'
                    && (int) $out['transaction_id'] !== (int) $in['transaction_id'];
                if (! $single && ! $split) continue;
                $proven = $this->readFacts ? $this->readFacts->movementProofs->has($out['id'].':'.$in['id'])
                    : $this->legacyTransferQuery($out, $in, $single, $lotId, $unitId)->exists();
                if (! $proven) continue;
            } else {
                $movement = $this->readFacts ? $this->readFacts->movementProofs->has($out['id'].':'.$in['id'])
                    : $this->legacyShipmentMovementQuery($out, $in, $unitId)->exists();
                if (! $movement || $out['transaction_type'] !== 'shipment_internal_transfer') continue;
            }
            $pairs[$out['id']] = (int) $in['id'];
        }
        return $pairs;
    }

    /** 单条正式核验与批量只读预取复用 SQL，保留金额、JSON 及数据库字符串比较口径。 */
    public function legacyTransferQuery(array $out, array $in, bool $single, int $lotId, int $unitId): \Illuminate\Database\Query\Builder
    {
        $transfer = DB::table('erp_inventory_transfer_lines as line')->join('erp_inventory_transfers as transfer', 'transfer.id', '=', 'line.transfer_id')
            ->join('erp_inventory_balances as balance', 'balance.id', '=', 'line.inventory_balance_id')
            ->where('line.id', $out['source_item_id'])->where('line.transfer_id', $out['source_id'])->where('transfer.transfer_status', 'posted')
            ->where('transfer.source_warehouse_id', $out['warehouse_id'])
            ->where('transfer.target_warehouse_id', $in['warehouse_id'])->where('line.item_id', $out['item_id'])
            ->where('line.source_location_id', $out['location_id'])->where('line.target_location_id', $in['location_id'])
            ->where('line.batch_no', $out['batch_no'])->where('line.unit_id', $unitId)->where('line.quantity', $in['change_qty'])
            ->where('line.cost_amount', $in['cost_amount']);
        if ($single) $transfer->where('transfer.inventory_transaction_id', $out['transaction_id'])
            ->where('balance.item_id', $out['item_id'])->where('balance.warehouse_id', $out['warehouse_id'])
            ->where('balance.location_id', $out['location_id'])->where('balance.batch_no', $out['batch_no'])
            ->where('balance.material_lot_id', $lotId)->where('balance.unit_id', $unitId);
        else $transfer->where('transfer.outbound_transaction_id', $out['transaction_id'])->where('transfer.inbound_transaction_id', $in['transaction_id'])
            ->whereNotNull('transfer.confirmed_at')->whereColumn('transfer.source_warehouse_id', '!=', 'transfer.target_warehouse_id')
            ->where('line.source_snapshot->outbound_transaction_item_id', $out['id'])->where('line.source_snapshot->material_lot_id', $lotId)
            ->where('line.source_snapshot->unit_id', $unitId)->where('line.source_snapshot->warehouse_id', $out['warehouse_id'])
            ->where('line.source_snapshot->location_id', $out['location_id'])->where('line.source_snapshot->batch_no', $out['batch_no']);
        return $transfer;
    }

    public function legacyShipmentMovementQuery(array $out, array $in, int $unitId): \Illuminate\Database\Query\Builder
    {
        return DB::table('erp_sales_shipment_logs as log')->join('erp_sales_shipment_lines as line', 'line.shipment_id', '=', 'log.shipment_id')
            ->where('log.id', $out['source_id'])->where('log.action', 'internal_move')->where('line.id', $out['source_item_id'])
            ->where('line.item_id', $out['item_id'])->where('line.batch_no', $out['batch_no'])->where('line.unit_id', $unitId)->where('line.base_qty', $in['change_qty']);
    }

    /** 退回只能恢复已证明的原销售出库数量，并受原成本分摊及本次合格入库数量约束。 */
    public function legacyReturnLinks(array $facts): array
    {
        $ids = array_column(array_filter($facts, fn ($fact) => $fact['source_type'] === 'sales_return_receipt'), 'source_item_id');
        if ($ids === []) return [];
        if ($this->readFacts) return array_intersect_key($this->readFacts->returnLinks, array_flip($ids));
        return DB::table('erp_sales_return_receipt_items as line')->join('erp_sales_return_receipts as receipt', 'receipt.id', '=', 'line.receipt_id')
            ->join('erp_sales_return_cost_allocations as allocation', 'allocation.sales_return_item_id', '=', 'line.sales_return_item_id')
            ->whereIn('line.id', $ids)->where('receipt.receipt_status', 'confirmed')->where('receipt.stock_post_status', 'posted')
            ->whereIn('allocation.allocation_status', ['reserved', 'posted'])->orderBy('line.id')->orderBy('allocation.id')
            ->get(['line.id as receipt_line_id', 'line.receipt_id', 'line.item_id', 'line.warehouse_id', 'line.location_id', 'line.batch_no', 'line.base_unit_id',
                'line.restock_base_qty', 'allocation.id', 'allocation.outbound_transaction_item_id', 'allocation.allocated_base_qty'])
            ->groupBy('receipt_line_id')->map(fn ($rows) => $rows->map(fn ($row) => (array) $row)->all())->all();
    }
}
