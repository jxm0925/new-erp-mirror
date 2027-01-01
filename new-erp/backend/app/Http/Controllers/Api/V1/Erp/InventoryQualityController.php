<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesErpPermissions;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryQualityEvent;
use App\Models\Erp\InventoryTransactionItem;
use App\Services\Erp\InventoryQualityApplicationService;
use App\Services\Erp\PurchaseExchangeApplicationService;
use App\Services\Erp\SystemSettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventoryQualityController extends Controller
{
    use AuthorizesErpPermissions;

    public function index(Request $request)
    {
        $this->erpAuthorize($request, 'inventory.balance.view');
        $query = InventoryQualityEvent::query()
            ->with(['item.unit', 'warehouse', 'location', 'receipt.order', 'supplier'])
            ->latest('created_at');

        if ($request->filled('keyword')) {
            $keyword = trim((string) $request->input('keyword'));
            $query->where(fn ($q) => $q->where('event_no', 'like', "%{$keyword}%")
                ->orWhere('serial_no', 'like', "%{$keyword}%")
                ->orWhere('batch_no', 'like', "%{$keyword}%")
                ->orWhereHas('item', fn ($item) => $item->where('item_code', 'like', "%{$keyword}%")->orWhere('item_name', 'like', "%{$keyword}%")));
        }
        if ($request->filled('item_id')) $query->where('item_id', $request->integer('item_id'));
        if ($request->filled('batch_no')) $query->where('batch_no', trim((string) $request->input('batch_no')));
        if ($request->filled('event_status')) $query->where('event_status', $request->input('event_status'));
        if ($request->filled('handling_method')) $query->where('handling_method', $request->input('handling_method'));

        return response()->json($query->paginate($this->perPage($request)));
    }

    public function context(Request $request, int $balanceId)
    {
        $this->erpAuthorize($request, 'inventory.balance.view');
        $balance = InventoryBalance::query()
            ->with(['item.unit', 'warehouse', 'location', 'serials' => fn ($q) => $q->where('serial_status', 'available')->orderBy('serial_no')])
            ->findOrFail($balanceId);
        $sourceQuery = InventoryTransactionItem::query()
            ->with(['purchaseReceiptItem.receipt.order', 'purchaseReceiptItem.receipt.supplier'])
            ->where('source_type', 'purchase_receipt')
            ->where('item_id', $balance->item_id)
            ->where('batch_no', $balance->batch_no)
            ->where('change_qty', '>', 0);
        $source = (clone $sourceQuery)
            ->where('warehouse_id', $balance->warehouse_id)
            ->where('location_id', $balance->location_id)
            ->latest('id')->first();
        $source ??= $sourceQuery->latest('id')->first();
        $receipt = $source?->purchaseReceiptItem?->receipt;

        return response()->json([
            'balance' => $balance,
            'exchange_block_reason' => PurchaseExchangeApplicationService::inventoryExchangeBlockReason($balance->item),
            'source' => [
                'receipt_id' => $receipt?->id,
                'receipt_no' => $receipt?->receipt_no,
                'purchase_order_id' => $receipt?->order_id,
                'purchase_order_no' => $receipt?->order?->purchase_order_no,
                'supplier_id' => $receipt?->supplier_id,
                'supplier_name' => $receipt?->supplier?->supplier_name,
                'source_receipt_item_id' => $source?->source_item_id,
            ],
            'active_events' => InventoryQualityEvent::query()
                ->with('logs')
                ->where('inventory_balance_id', $balance->id)
                ->whereNotIn('event_status', ['completed', 'cancelled'])
                ->latest('created_at')
                ->get(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $this->erpAuthorize($request, 'inventory.balance.view');
        return response()->json(InventoryQualityEvent::with([
            'item.unit', 'warehouse', 'location', 'serial', 'receipt.order', 'supplier', 'logs',
        ])->findOrFail($id));
    }

    public function store(Request $request, InventoryQualityApplicationService $service)
    {
        $user = $this->erpAuthorize($request, 'inventory.quality.handle');
        // 字典的共享锁必须一直持有到质量事件落库，防止校验通过后并发删码。
        $event = DB::transaction(function () use ($request, $user, $service) {
            $settings = app(SystemSettingService::class);
            $payload = $request->validate([
                'inventory_balance_id' => 'required|exists:erp_inventory_balances,id',
                'serial_no' => 'nullable|string|max:120',
                'issue_qty' => 'required|numeric|min:0.00000001',
                'issue_category' => ['required', 'string', 'max:60', Rule::in(array_column($settings->qualityIssueCategories(true), 'code'))],
                'issue_description' => 'required|string|max:1000',
                'handling_method' => 'required|in:return_supplier,exchange',
                'responsible_party' => ['required', 'string', 'max:40', Rule::in(array_column($settings->qualityResponsibleParties(true), 'code'))],
                'attachments' => 'nullable|array',
                'attachments.*.name' => 'required_with:attachments|string|max:255',
                'attachments.*.url' => 'required_with:attachments|string|max:1000',
                'remark' => 'nullable|string|max:1000',
            ], [
                'issue_category.in' => '请选择已启用的质检问题分类。',
                'responsible_party.in' => '请选择已启用的质检责任方。',
            ]);

            return $service->create($payload, $user->legacy_id, $user->nickname ?: $user->username);
        }, 5);

        return response()->json([
            'message' => '库存质量事件已创建，问题库存已冻结并生成对应处理单。',
            'data' => $event,
        ], 201);
    }

    private function perPage(Request $request): int
    {
        return min(100, max(10, (int) $request->input('per_page', 10)));
    }
}
