<?php

namespace App\Services\Erp;

use App\Models\Erp\{SalesShipmentLine, ShipmentPackingContent};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 候选发货明细的来源事实，仅供只读资格判定；写接口仍重新读取并校验。 */
final class ShipmentSourceReadContext
{
    public Collection $reservations;
    public Collection $balances;
    public Collection $serials;
    public Collection $lots;
    public Collection $receipts;
    public Collection $units;
    public Collection $workOrders;
    public Collection $transactions;
    public Collection $ledger;
    public Collection $inbound;
    public Collection $contents;
    public Collection $workOrderLineIds;
    public Collection $movementProofs;
    public array $returnLinks;
    public array $defaultRoutes;

    public function __construct(Collection $lines, ShipmentSourceResolver $resolver)
    {
        $lines = new \Illuminate\Database\Eloquent\Collection($lines->all());
        $lines->loadMissing(['shipment', 'orderLine', 'item']);
        $ids = $lines->pluck('id');
        $this->contents = ShipmentPackingContent::query()->current()->whereIn('shipment_line_id', $ids)->orderBy('id')->get()->groupBy('shipment_line_id');
        $this->workOrderLineIds = DB::table('erp_mfg_work_orders')->where(function ($q) use ($lines) {
            $q->whereIn('sales_order_line_id', $lines->pluck('sales_order_line_id')->filter());
            if ($lines->contains(fn ($line) => $line->sales_order_line_id === null)) $q->orWhereNull('sales_order_line_id');
        })->pluck('sales_order_line_id')->map(fn ($id) => (int) $id)->flip();
        $this->reservations = DB::table('erp_inventory_reservations')->whereIn('id', $lines->pluck('inventory_reservation_id')->filter())->get()->keyBy('id');
        $balanceIds = $this->reservations->pluck('inventory_balance_id')->merge($lines->map(fn ($line) => data_get($line->preparation_snapshot, 'inventory_balance_id')))->filter()->unique();
        $this->balances = DB::table('erp_inventory_balances as balance')->where(fn ($q) => $q->whereIn('balance.id', $balanceIds)
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('erp_sales_shipment_lines as line')->whereIn('line.id', $ids)
                ->whereColumn('line.item_id', 'balance.item_id')->whereColumn('line.warehouse_id', 'balance.warehouse_id')
                ->whereColumn('line.location_id', 'balance.location_id')->whereColumn('line.batch_no', 'balance.batch_no')))->orderBy('balance.id')->get()->keyBy('id');
        $serialIds = $lines->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])
            ->merge($lines->flatMap(fn ($line) => array_column($line->packing_source_snapshot ?? [], 'inventory_serial_id')))->filter()->unique();
        $this->serials = DB::table('erp_inventory_serials')->whereIn('id', $serialIds)->get()->keyBy('id');
        $this->lots = DB::table('erp_material_lots')->whereIn('id', $this->balances->pluck('material_lot_id')->filter()->unique())->get()->keyBy('id');
        $receiptIds = $this->serials->where('source_document_type', 'mfg_receipt')->pluck('source_document_id')
            ->merge($this->reservations->map(fn ($r) => json_decode($r->reservation_snapshot ?: 'null', true)['mfg_receipt_id'] ?? null))->filter()->unique();
        $this->receipts = DB::table('erp_mfg_receipts')->whereIn('id', $receiptIds)->get()->keyBy('id');
        $this->units = DB::table('erp_mfg_work_order_units')->whereIn('inventory_serial_id', $serialIds)->orderBy('id')->get();
        $this->workOrders = DB::table('erp_mfg_work_orders')->whereIn('id', $this->receipts->pluck('work_order_id')->unique())->get()->keyBy('id');
        $this->transactions = DB::table('erp_inventory_transactions')->whereIn('id', $this->receipts->pluck('inventory_transaction_id')->filter()->unique())->get()->keyBy('id');
        $legacyLineIds = $lines->filter(function ($line): bool {
            if (collect($line->packing_source_snapshot ?? [])->contains('source_origin', 'legacy_production_stock')) return true;
            if ($line->packing_source_snapshot !== null || ! empty($line->serial_snapshot['inventory_serial_ids'])) return false;
            $reservation = $this->reservations->get($line->inventory_reservation_id);
            $balance = $reservation ? $this->balances->get($reservation->inventory_balance_id) : null;
            $balance ??= $this->balances->where('item_id', $line->item_id)->where('warehouse_id', $line->warehouse_id)
                ->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)->first();
            return $balance && $this->lots->get($balance->material_lot_id)?->source_type === 'production_output_record';
        })->pluck('id');
        // 通过明细 ID 联接批次，沿用数据库的批次比较口径，读取历史守恒证明所需的完整流水。
        $this->ledger = DB::table('erp_sales_shipment_lines as line')
            ->join('erp_inventory_transaction_items as fact', fn ($j) => $j->on('fact.item_id', '=', 'line.item_id')->on('fact.batch_no', '=', 'line.batch_no'))
            ->join('erp_inventory_transactions as tx', 'tx.id', '=', 'fact.transaction_id')->whereIn('line.id', $ids)->where('tx.posting_status', 'posted')
            ->where(fn ($q) => $q->whereIn('line.id', $legacyLineIds)->orWhereIn('tx.id', $this->transactions->keys()))
            ->orderBy('fact.id')->get(['fact.*', 'line.id as shipment_line_id', 'tx.transaction_type', 'tx.posting_status',
                'tx.source_type as transaction_source_type', 'tx.source_id as transaction_source_id'])->groupBy('shipment_line_id');
        $inboundQueries = [];
        foreach ($lines as $line) {
            $origin = $line->preparation_snapshot ?? [];
            $frozenIds = collect($line->packing_source_snapshot ?? [])->flatMap(fn ($row) => data_get($row, 'source_evidence.inbound_facts', []))->pluck('id')->filter()->unique()->all();
            if ($line->packing_source_snapshot !== null && $frozenIds === []) continue;
            $inboundQueries[] = $resolver->inboundFactsAt((int) $line->item_id, (int) ($origin['warehouse_id'] ?? $line->warehouse_id),
                (int) ($origin['location_id'] ?? $line->location_id), (string) $line->batch_no)
                ->when($line->packing_source_snapshot !== null, fn ($q) => $q->whereIn('inbound.id', $frozenIds))
                ->addSelect(DB::raw((int) $line->id.' AS shipment_line_id'));
        }
        $inboundRows = collect();
        foreach (array_chunk($inboundQueries, 100) as $batch) {
            $query = array_shift($batch);
            foreach ($batch as $part) $query->unionAll($part);
            $inboundRows = $inboundRows->concat($query->get());
        }
        $this->inbound = $inboundRows->groupBy('shipment_line_id');
        $facts = $this->ledger->flatten(1)->unique('id');
        $this->movementProofs = $this->movementProofs($facts, $resolver);
        $this->returnLinks = $resolver->legacyReturnLinks($facts->map(fn ($row) => (array) $row)->all());
        $this->defaultRoutes = app(ProductionMasterDataService::class)->defaultRoutingMatchesForShipmentLines(
            $lines->filter(fn ($line) => $line->packing_source_snapshot === null));
    }

    public function inboundFacts(SalesShipmentLine $line): Collection
    {
        return $this->inbound->get($line->id, collect())->map(function ($row) {
            $copy = clone $row; unset($copy->shipment_line_id); return $copy;
        });
    }

    public function legacyFacts(SalesShipmentLine $line, ?int $cutoff): array
    {
        $columns = ['id', 'transaction_id', 'item_id', 'warehouse_id', 'location_id', 'batch_no', 'unit_id', 'material_lot_id',
            'change_qty', 'cost_amount', 'source_type', 'source_id', 'source_item_id', 'transaction_type', 'transaction_source_type', 'transaction_source_id'];
        return $this->ledger->get($line->id, collect())->when($cutoff !== null, fn ($rows) => $rows->where('id', '<=', $cutoff))
            ->map(fn ($row) => collect($columns)->mapWithKeys(fn ($column) => [$column => $row->{$column}])->all())->values()->all();
    }

    private function movementProofs(Collection $facts, ShipmentSourceResolver $resolver): Collection
    {
        $groups = $facts->whereIn('source_type', ['inventory_transfer', 'sales_shipment_movement'])->groupBy(fn ($row) => $row->source_type === 'inventory_transfer'
            ? $row->source_type.':'.$row->source_id.':'.$row->source_item_id : $row->transaction_id.':'.$row->source_type.':'.$row->source_item_id);
        $queries = [];
        foreach ($groups as $group) foreach ($group->where('change_qty', '<', 0) as $outRow) foreach ($group->where('change_qty', '>', 0) as $inRow) {
            $out = (array) $outRow; $in = (array) $inRow;
            if ($out['source_type'] === 'inventory_transfer') {
                $single = $out['transaction_type'] === 'inventory_transfer' && $in['transaction_type'] === 'inventory_transfer'
                    && (int) $out['transaction_id'] === (int) $in['transaction_id'];
                $split = $out['transaction_type'] === 'inventory_transfer_outbound' && $in['transaction_type'] === 'inventory_transfer_inbound'
                    && (int) $out['transaction_id'] !== (int) $in['transaction_id'];
                if (! $single && ! $split) continue;
                $query = $resolver->legacyTransferQuery($out, $in, $single, (int) $out['material_lot_id'], (int) $out['unit_id']);
            } else {
                $query = $resolver->legacyShipmentMovementQuery($out, $in, (int) $out['unit_id']);
            }
            $queries[] = $query->selectRaw('? AS outbound_id, ? AS inbound_id', [(int) $out['id'], (int) $in['id']])->limit(1);
        }
        $proofs = collect();
        foreach (array_chunk($queries, 100) as $batch) {
            $query = array_shift($batch);
            foreach ($batch as $part) $query->unionAll($part);
            foreach ($query->get() as $row) $proofs->put($row->outbound_id.':'.$row->inbound_id, true);
        }
        return $proofs;
    }
}
