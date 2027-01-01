<?php

namespace App\Services\Erp;

use App\Models\Erp\{Bom, FinanceInvoice, Item, MfgWorkOrder, Product, PurchaseOrder, PurchaseRequest, SalesCustomer, SalesOrder, Sku, Supplier};
use App\Services\Erp\Crm\CrmCustomerAccessService;
use App\Services\Erp\Manufacturing\WorkOrderQueryService;
use Illuminate\Database\Eloquent\Builder;

final class GlobalSearchService
{
    // 商品、SKU、物料以及客户、供应商各有独立读权和列表，分开限量才能准确地“查看全部”。
    private const GROUPS = [
        'sales_orders' => ['销售订单', '/sales/orders', ['sales_order.view']],
        'purchase_requests' => ['采购需求', '/purchase/requests', ['purchase.request.view']],
        'purchase_orders' => ['采购订单', '/purchase/orders', ['purchase.order.view']],
        'work_orders' => ['生产工单', '/production/work-orders', ['production.work_order.view']],
        'boms' => ['BOM 方案', '/bom/boms', ['bom.manage.view', 'bom.manage']],
        'finance_invoices' => ['财务发票', '/finance/invoices', ['finance.invoice.view', 'finance.view']],
        'master_items_products.products' => ['商品', '/master/products', ['master.product.view']],
        'master_items_products.skus' => ['SKU', '/master/skus', ['master.sku.view']],
        'master_items_products.items' => ['物料', '/master/items', ['master.item.view']],
        'counterparties.customers' => ['客户', '/sales/customers', ['sales.customer', 'sales.customer.view']],
        'counterparties.suppliers' => ['供应商', '/master/suppliers', ['master.supplier.view']],
    ];

    private const STATUS_LABELS = [
        'draft' => '草稿', 'confirmed' => '已确认', 'closed' => '已关闭', 'cancelled' => '已取消',
        'submitted' => '已提交', 'approved' => '已审核', 'rejected' => '已驳回', 'processing' => '处理中',
        'planned' => '已计划', 'partially_planned' => '部分计划', 'partially_received' => '部分到货', 'received' => '已到货',
        'active' => '已启用', 'inactive' => '已停用', 'archived' => '已归档', 'enabled' => '启用', 'disabled' => '停用',
        'potential' => '潜在', 'blacklisted' => '黑名单', 'pending_red' => '待红冲', 'red' => '已红冲', 'voided' => '已作废',
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly SalesOrderVisibilityService $orders,
        private readonly CrmCustomerAccessService $customers,
    ) {}

    public function search(object $user, string $keyword, int $limit = 5, ?string $scope = null, int $page = 1): array
    {
        $keyword = trim($keyword);
        if (mb_strlen($keyword) < 2) return [];

        $super = $this->auth->isSuperAdmin($user);
        $codes = $super ? [] : $this->auth->permissionCodes($user);
        $canOpenInvoice = $super || in_array('finance.invoice.view', $codes, true);
        $like = '%'.addcslashes($keyword, '\\%_').'%';
        $groups = [];
        foreach (self::GROUPS as $key => [$label, $path, $permissions]) {
            if ($scope !== null && $scope !== $key) continue;
            if (!$super && !array_intersect($permissions, $codes)) continue;

            // 权限通过后才构造该板块查询和数据范围。先限行再投影，额外一条仅用于判定是否还有结果。
            $query = $this->query($key, $like);
            if (!$super && $key === 'sales_orders') $this->orders->apply($query, $user, true);
            if (!$super && $key === 'counterparties.customers') $this->customers->applyVisible($query, $user);
            $rows = $query->orderByDesc($query->qualifyColumn('id'))
                ->offset(($page - 1) * $limit)->limit($limit + 1)->toBase()->get();
            if ($rows->isEmpty()) continue;

            $groups[] = [
                'key' => $key,
                'label' => $label,
                'has_more' => $rows->count() > $limit,
                'more_route' => $path.'?keyword='.rawurlencode($keyword),
                'items' => $rows->take($limit)->map(fn ($row) => $this->item($key, $row, $keyword, $canOpenInvoice))->all(),
            ];
        }

        return $groups;
    }

    private function query(string $key, string $like): Builder
    {
        // 搜索列与回传列分离。电话和采购备注仅参与匹配，不能把含价格的备注、整单或关联模型带回顶栏。
        return match ($key) {
            'sales_orders' => SalesOrder::query()
                ->select('id', 'sales_order_no as code', 'customer_name as title', 'origin_order_no as subtitle', 'order_status as status')
                ->whereAny(['sales_order_no', 'origin_order_no', 'customer_name', 'customer_phone'], 'like', $like),
            'purchase_requests' => PurchaseRequest::query()
                ->select('id', 'request_no as code', 'requester as title', 'request_date as subtitle', 'request_status as status')
                ->whereAny(['request_no', 'remark'], 'like', $like),
            'purchase_orders' => PurchaseOrder::query()
                ->leftJoin('erp_suppliers as supplier', 'supplier.id', '=', 'erp_purchase_orders.supplier_id')
                ->select('erp_purchase_orders.id', 'purchase_order_no as code', 'supplier.supplier_name as title',
                    'order_date as subtitle', 'purchase_status as status')
                ->whereAny(['purchase_order_no', 'supplier.supplier_name'], 'like', $like),
            'work_orders' => MfgWorkOrder::query()
                ->select('id', 'work_order_no as code', 'product_name as title', 'item_name', 'sku_name as subtitle', 'status')
                ->where('status', '!=', 'cancelled')
                ->whereAny(['work_order_no', 'product_name', 'sku_name', 'item_name'], 'like', $like),
            'boms' => Bom::query()
                ->leftJoin('erp_products as product', 'product.id', '=', 'erp_boms.product_id')
                ->select('erp_boms.id', 'bom_no as code', 'bom_name as title', 'product.product_name as subtitle',
                    'erp_boms.status', 'audit_status', 'submitted_at', 'effective_date', 'expire_date')
                ->whereAny(['bom_no', 'bom_name', 'product.product_name'], 'like', $like),
            'finance_invoices' => FinanceInvoice::query()
                ->select('id', 'invoice_no as code', 'party_name_snapshot as title', 'invoice_direction', 'document_no', 'status', 'currency')
                ->whereAny(['invoice_no', 'document_no', 'party_name_snapshot'], 'like', $like),
            'master_items_products.products' => Product::query()
                ->select('id', 'product_code as code', 'product_name as title', 'model as subtitle', 'status')
                ->whereAny(['product_code', 'product_name', 'model'], 'like', $like),
            'master_items_products.skus' => Sku::query()
                ->select('id', 'sku_code as code', 'sku_name as title', 'spec_text as subtitle', 'status')
                ->whereAny(['sku_code', 'sku_name', 'spec_text'], 'like', $like),
            'master_items_products.items' => Item::query()->withoutTestCategories()
                ->select('id', 'item_code as code', 'item_name as title', 'spec as subtitle', 'model', 'status')
                ->whereAny(['item_code', 'item_name', 'spec', 'model'], 'like', $like),
            'counterparties.customers' => SalesCustomer::query()
                ->select('id', 'customer_code as code', 'customer_name as title', 'contact_name as subtitle', 'status')
                ->whereAny(['customer_name', 'customer_code', 'contact_phone'], 'like', $like),
            'counterparties.suppliers' => Supplier::query()
                ->select('id', 'supplier_code as code', 'supplier_name as title', 'contact_name as subtitle', 'status')
                ->whereAny(['supplier_name', 'supplier_code', 'contact_phone', 'phone'], 'like', $like),
        };
    }

    private function item(string $key, object $row, string $keyword, bool $canOpenInvoice): array
    {
        [$label, $path] = self::GROUPS[$key];
        $id = (int) $row->id;
        $code = trim((string) $row->code);
        $subtitle = (string) ($row->subtitle ?? '');
        if ($key === 'finance_invoices') {
            $subtitle = ($row->invoice_direction === 'sales' ? '销项发票' : '进项发票').' · '.$row->currency;
        } elseif ($key === 'master_items_products.items' && $row->model && $row->model !== $subtitle) {
            $subtitle = trim($subtitle.' '.$row->model);
        }

        $route = match ($key) {
            'sales_orders', 'purchase_requests', 'purchase_orders' => "{$path}/{$id}/detail",
            'work_orders', 'master_items_products.skus' => "{$path}/{$id}",
            // 财务通用查看权只能查摘要。不能借快捷搜索进入包含金额、匹配记录和附件的发票详情。
            'finance_invoices' => $canOpenInvoice ? "{$path}/{$id}"
                : $path.'?keyword='.rawurlencode(mb_strlen($code) >= 2 && mb_strlen($code) <= 80 ? $code : $keyword),
            default => $path.'?keyword='.rawurlencode($code !== '' ? $code : $keyword),
        };

        return [
            'id' => $id,
            'code' => $code !== '' ? $code : (string) ($row->document_no ?? ''),
            'title' => $row->title ?: ($row->item_name ?? $label),
            'subtitle' => $subtitle,
            'status_label' => $this->statusLabel($key, $row),
            'route' => $route,
        ];
    }

    private function statusLabel(string $key, object $row): string
    {
        if ($key === 'work_orders') return WorkOrderQueryService::STATUS_LABELS[$row->status] ?? '';
        if ($key === 'sales_orders' && $row->status === 'closed') return '已完成';
        if ($key === 'boms' && $row->status !== 'inactive') {
            $today = today()->toDateString();
            if ($row->expire_date && $row->expire_date < $today) return '已失效';
            if ($row->effective_date && $row->effective_date > $today) return '未生效';
            if ($row->audit_status === 'pending' && $row->submitted_at) return '已提交';
            if ($row->audit_status === 'approved' && $row->status !== 'active') return '已审核';
        }

        return self::STATUS_LABELS[$row->status] ?? '';
    }
}
