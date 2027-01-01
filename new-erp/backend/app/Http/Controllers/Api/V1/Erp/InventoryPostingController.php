<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Models\Erp\{InventoryTransaction, PurchaseReceipt};
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Inventory\PurchaseInventoryPosting;
use App\Services\Erp\PurchaseReceiptPostingEligibilityService;
use App\Services\Erp\PurchaseReceiptPostingRepairApplicationService;
use Illuminate\Http\Request;

class InventoryPostingController extends Controller
{
    public function pendingReceipts(Request $request, PurchaseReceiptPostingEligibilityService $eligibility, PurchaseReceiptPostingRepairApplicationService $repair)
    {
        $this->authorizePermission($request, 'inventory.post.view');
        $query = $this->receipts()
            ->where('stock_post_status', 'pending')
            ->where('receipt_status', 'confirmed')
            ->where('confirm_status', 'confirmed')
            ->whereHas('items', fn ($q) => $q
                ->where('is_stock_item_snapshot', true)
                ->where('final_stockable_base_qty', '>', 0))
            ->latest('updated_at');

        if ($request->filled('keyword')) {
            $keyword = $request->input('keyword');
            $query->where(function ($q) use ($keyword) {
                $q->where('receipt_no', 'like', "%{$keyword}%")
                    ->orWhereHas('order', fn ($oq) => $oq->where('purchase_order_no', 'like', "%{$keyword}%"))
                    ->orWhereHas('replacementExchange', fn ($eq) => $eq->where('exchange_no', 'like', "%{$keyword}%"))
                    ->orWhere('legacy_code', 'like', "%{$keyword}%")
                    ->orWhere('sync_batch_no', 'like', "%{$keyword}%");
            });
        }
        if ($request->filled('supplier_id')) $query->where('supplier_id', $request->input('supplier_id'));
        if ($request->filled('warehouse_id')) $query->whereHas('items', fn ($q) => $q->where('warehouse_id', $request->input('warehouse_id')));
        if ($request->filled('date_from')) $query->whereDate('receipt_date', '>=', $request->input('date_from'));
        if ($request->filled('date_to')) $query->whereDate('receipt_date', '<=', $request->input('date_to'));

        $page = $query->paginate($this->perPage($request));
        $page->getCollection()->transform(function (PurchaseReceipt $receipt) use ($eligibility, $repair): PurchaseReceipt {
            $receipt->setAttribute('posting_eligibility', $eligibility->evaluate($receipt));
            return $this->presentReceipt($receipt, $repair);
        });
        $payload = $page->toArray();
        $payload['stats'] = [
            'posted_today' => InventoryTransaction::query()
                ->where('source_type', 'purchase_receipt')
                ->where('transaction_type', 'purchase_receipt_posting')
                ->where('posting_status', 'posted')
                ->whereDate('posted_at', now()->toDateString())
                ->distinct('source_id')
                ->count('source_id'),
        ];

        return response()->json($payload);
    }

    public function showReceipt(Request $request, int $id, PurchaseReceiptPostingRepairApplicationService $repair)
    {
        $this->authorizePermission($request, 'inventory.post.view');
        return response()->json($this->presentReceipt($this->receipts()->findOrFail($id), $repair));
    }

    private function receipts(): \Illuminate\Database\Eloquent\Builder
    {
        return PurchaseReceipt::with([
            'supplier', 'order', 'replacementExchange:id,replacement_receipt_id,exchange_no',
            'items.item.unit.standardUnit', 'items.purchaseUnit.standardUnit', 'items.warehouse', 'items.location',
            'items.allocations.warehouse', 'items.allocations.location', 'items.allocations.physicalEntries',
        ]);
    }

    private function presentReceipt(PurchaseReceipt $receipt, PurchaseReceiptPostingRepairApplicationService $repair): PurchaseReceipt
    {
        // 补发单可能仍关联原采购订单。只认换货单的替换到货关联，原货退回不能改变原单来源。
        $exchange = $receipt->replacementExchange;
        $externalNo = filled($receipt->legacy_code) ? $receipt->legacy_code : $receipt->sync_batch_no;
        [$type, $label, $number] = match (true) {
            $exchange !== null || $receipt->settlement_mode === 'replacement_no_charge'
                => ['replacement', '退换补货', $exchange?->exchange_no],
            (bool) $receipt->order_id => ['purchase_order', '采购订单到货', $receipt->order?->purchase_order_no],
            $receipt->data_source !== 'manual' || filled($receipt->legacy_system) || filled($externalNo)
                => ['external_sync', '外部同步到货', $externalNo],
            default => ['manual', '手工到货', null],
        };
        $receipt->unsetRelation('replacementExchange');
        $receipt->receipt_source_type = $type;
        $receipt->receipt_source_label = $label;
        $receipt->receipt_source_no = filled($number) ? $number : null;

        return $repair->presentAllocations($receipt);
    }

    public function repairReceiptAllocations(
        Request $request,
        int $id,
        PurchaseReceiptPostingRepairApplicationService $service,
    ) {
        $this->authorizePermission($request, 'inventory.post.repair');
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.receipt_item_id' => 'required|integer',
            // 缺失也交由锁内的原始版本比对拒绝，旧客户端与并发覆盖都收到 409。
            'items.*.expected_revision' => 'nullable|string|max:64',
            'items.*.allocations' => 'required|array|min:1',
            'items.*.allocations.*.warehouse_id' => 'required|integer|exists:erp_warehouses,id',
            'items.*.allocations.*.location_id' => 'required|integer|exists:erp_locations,id',
            'items.*.allocations.*.base_qty' => 'required|numeric|gt:0',
            'items.*.allocations.*.serial_nos' => 'nullable|array',
            'items.*.allocations.*.serial_nos.*' => 'string|max:100',
            'items.*.allocations.*.physical_entries' => 'nullable|array|max:500',
            'items.*.allocations.*.physical_entries.*.dimensions' => 'required_with:items.*.allocations.*.physical_entries|array',
            'items.*.allocations.*.physical_entries.*.dimensions.length_mm' => ['required_with:items.*.allocations.*.physical_entries', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.width_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.thickness_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.nominal_thickness_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'],
        ]);

        try {
            $receipt = $service->repair($id, $data['items'], $request->user()?->name ?: $request->user()?->username);
        } catch (WorkOrderDomainException $exception) {
            // 仓管命令有统一领域异常映射，PC 过账接口需在这里保留相同的冲突状态与行号。
            return response()->json([
                'message' => $exception->getMessage(), 'error_code' => $exception->errorCode,
                'details' => $exception->details,
            ], $exception->status);
        }

        return response()->json(['message' => '入库分配已补充，可返回工作台执行过账。', 'data' => $this->presentReceipt($receipt->loadMissing(['order', 'replacementExchange:id,replacement_receipt_id,exchange_no']), $service)]);
    }

    public function postReceipt(Request $request, int $id, PurchaseInventoryPosting $service)
    {
        $user = $this->authorizePermission($request, 'inventory.post.execute');
        $transaction = $service->postPurchaseReceipt($id, (int) $user->legacy_id);
        return response()->json(['message' => '库存过账成功', 'data' => $transaction]);
    }

    private function perPage(Request $request): int
    {
        return min(100, max(10, (int) $request->input('per_page', 10)));
    }

    private function authorizePermission(Request $request, string $permission): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        abort_unless(
            $auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true),
            403,
            '无按钮权限：'.$permission,
        );

        return $user;
    }
}
