import Vue from 'vue'
import { brandConfig } from './utils/brandConfig'
import { isRequestCanceled, isRequestTimeout, timeoutMessage } from './api/erp/http'
import { formatMoney } from './utils/money'
import MoneyInput from './components/common/MoneyInput.vue'
import VueRouter from 'vue-router'
import ElementUI from 'element-ui'
import 'element-ui/lib/theme-chalk/index.css'
import App from './App.vue'
import './styles.css'
import ConsoleDashboard from './views/erp/console/ConsoleDashboard.vue'
import AiChat from './views/erp/ai/AiChat.vue'
import AiToolsMcp from './views/erp/ai/AiToolsMcp.vue'
import ProductList from './views/erp/master/ProductList.vue'
import ProductForm from './views/erp/master/ProductForm.vue'
import SkuList from './views/erp/master/SkuList.vue'
import SkuForm from './views/erp/master/SkuForm.vue'
import SkuDetail from './views/erp/master/SkuDetail.vue'
import ItemList from './views/erp/master/ItemList.vue'
import ItemForm from './views/erp/master/ItemForm.vue'
import SkuItemRelationList from './views/erp/master/SkuItemRelationList.vue'
import BaseArchives from './views/erp/master/BaseArchives.vue'
import SupplierList from './views/erp/master/SupplierList.vue'
import WarehouseLocationBoard from './views/erp/master/WarehouseLocationBoard.vue'
import ImportWorkbench from './views/erp/master/ImportWorkbench.vue'
import PurchaseRequestList from './views/erp/purchase/PurchaseRequestList.vue'
import ProductionShortageList from './views/erp/purchase/ProductionShortageList.vue'
import PurchasePlanList from './views/erp/purchase/PurchasePlanList.vue'
import PurchaseOrderList from './views/erp/purchase/PurchaseOrderList.vue'
import PurchaseReceiptList from './views/erp/purchase/PurchaseReceiptList.vue'
import PurchaseDefectList from './views/erp/purchase/PurchaseDefectList.vue'
import PurchaseExchangeList from './views/erp/purchase/PurchaseExchangeList.vue'
import PurchaseExchangeDetail from './views/erp/purchase/PurchaseExchangeDetail.vue'
import ReturnList from './views/erp/returns/ReturnList.vue'
import ReturnForm from './views/erp/returns/ReturnForm.vue'
import ReturnDetail from './views/erp/returns/ReturnDetail.vue'
import AftersalesList from './views/erp/aftersales/AftersalesList.vue'
import AftersalesDetail from './views/erp/aftersales/AftersalesDetail.vue'
import PurchaseDocumentForm from './views/erp/purchase/PurchaseDocumentForm.vue'
import PurchaseReceiptForm from './views/erp/purchase/PurchaseReceiptForm.vue'
import PurchasePlanDetail from './views/erp/purchase/PurchasePlanDetail.vue'
import PurchaseSimpleDetail from './views/erp/purchase/PurchaseSimpleDetail.vue'
import InventoryBoard from './views/erp/inventory/InventoryBoard.vue'
import InventoryStocktakeList from './views/erp/inventory/InventoryStocktakeList.vue'
import InventoryTransferList from './views/erp/inventory/InventoryTransferList.vue'
import InventoryInboundList from './views/erp/inventory/InventoryInboundList.vue'
import InventoryAlertWorkbench from './views/erp/inventory/InventoryAlertWorkbench.vue'
import InventoryAlertDetail from './views/erp/inventory/InventoryAlertDetail.vue'
import BomList from './views/erp/bom/BomList.vue'
import BomForm from './views/erp/bom/BomForm.vue'
import BomExpand from './views/erp/bom/BomExpand.vue'
import SalesOrderList from './views/erp/sales/SalesOrderList.vue'
import SalesCustomerList from './views/erp/sales/SalesCustomerList.vue'
import CrmLeadList from './views/erp/crm/CrmLeadList.vue'
import CrmTeam from './views/erp/crm/CrmTeam.vue'
import CrmOpportunityList from './views/erp/crm/CrmOpportunityList.vue'
import CrmWorkbench from './views/erp/crm/CrmWorkbench.vue'
import CrmDashboard from './views/erp/crm/CrmDashboard.vue'
import CrmSettings from './views/erp/crm/CrmSettings.vue'
import SalesOrderForm from './views/erp/sales/SalesOrderForm.vue'
import SalesOrderDetail from './views/erp/sales/SalesOrderDetail.vue'
import SalesProductionConfirmation from './views/erp/sales/SalesProductionConfirmation.vue'
import ProductionOrderConfirmList from './views/erp/production/ProductionOrderConfirmList.vue'
import ProductionOperationList from './views/erp/production/ProductionOperationList.vue'
import ProductionRoutingList from './views/erp/production/ProductionRoutingList.vue'
import ProductionPerformanceTemplates from './views/erp/production/ProductionPerformanceTemplates.vue'
import SalesShipmentBoard from './views/erp/sales/SalesShipmentBoard.vue'
import ProductionRoutingForm from './views/erp/production/ProductionRoutingForm.vue'
import WorkOrderList from './views/erp/production/WorkOrderList.vue'
import WorkOrderDetail from './views/erp/production/WorkOrderDetail.vue'
import WorkOrderForm from './views/erp/production/WorkOrderForm.vue'
import ProductionSerialTrace from './views/erp/production/ProductionSerialTrace.vue'
import ProductionPerformanceStats from './views/erp/production/ProductionPerformanceStats.vue'
import ProductionMaterialReturnList from './views/erp/inventory/ProductionMaterialReturnList.vue'
import ProductionMaterialDeliveryList from './views/erp/inventory/ProductionMaterialDeliveryList.vue'
import ProductionBoard from './views/erp/production/ProductionBoard.vue'
import ProductionTechList from './views/erp/production/ProductionTechList.vue'
import ProductionTechDetail from './views/erp/production/ProductionTechDetail.vue'
import ApprovalWorkbench from './views/erp/approval/ApprovalWorkbench.vue'
import ApprovalTaskDetail from './views/erp/approval/ApprovalTaskDetail.vue'
import ApprovalFlowList from './views/erp/approval/ApprovalFlowList.vue'
import ApprovalFlowForm from './views/erp/approval/ApprovalFlowForm.vue'
import ApprovalFormList from './views/erp/approval/ApprovalFormList.vue'
import ApprovalFormEditor from './views/erp/approval/ApprovalFormEditor.vue'
import Login from './views/erp/system/Login.vue'
import SystemAdminManagement from './views/erp/system/SystemAdminManagement.vue'
import SystemRolePermission from './views/erp/system/SystemRolePermission.vue'
import SystemMenuManagement from './views/erp/system/SystemMenuManagement.vue'
import SystemDepartmentManagement from './views/erp/system/SystemDepartmentManagement.vue'
import DocumentNumberRuleList from './views/erp/system/DocumentNumberRuleList.vue'
import SystemBusinessStaff from './views/erp/system/SystemBusinessStaff.vue'
import SystemThirdPartyServices from './views/erp/system/SystemThirdPartyServices.vue'
import FinanceAccountList from './views/erp/finance/FinanceAccountList.vue'
import FinanceCashList from './views/erp/finance/FinanceCashList.vue'
import FinanceCashForm from './views/erp/finance/FinanceCashForm.vue'
import FinancePayableList from './views/erp/finance/FinancePayableList.vue'
import { getCashDocument } from './api/erp/finance'
import FinanceTransferForm from './views/erp/finance/FinanceTransferForm.vue'
import FinanceTransferList from './views/erp/finance/FinanceTransferList.vue'
import FinanceAccountValuation from './views/erp/finance/FinanceAccountValuation.vue'
import FinanceInvoiceList from './views/erp/finance/FinanceInvoiceList.vue'
import FinanceInvoiceForm from './views/erp/finance/FinanceInvoiceForm.vue'
import FinanceInvoiceMatch from './views/erp/finance/FinanceInvoiceMatch.vue'
import FinanceInvoiceDetail from './views/erp/finance/FinanceInvoiceDetail.vue'

import { canAccessRoute, hasPermission, sessionAccess } from './utils/routeAccess'
import { crmSettingsReadPermissions } from './utils/crmSettings'
Vue.use(ElementUI)

// 只接住漏到入口的 Axios 取消和超时。开发服务器也监听冒泡阶段的 rejection，
// 仅 preventDefault 无法阻止其遮罩。其余异常仍交给浏览器和开发工具。
let timeoutNotice
window.addEventListener('unhandledrejection', event => {
  const error = event.reason
  const canceled = isRequestCanceled(error)
  if (!canceled && !isRequestTimeout(error)) return
  event.preventDefault()
  event.stopImmediatePropagation()
  if (!canceled && !timeoutNotice) {
    timeoutNotice = ElementUI.Message.warning({
      message: error.userMessage || timeoutMessage,
      onClose: () => { timeoutNotice = null }
    })
  }
}, true)
// 按声明宽度分档，min( ...px, calc(100vw - ...px)) 取设计宽度，避免随视口或异步内容重新分档。
function dialogHeightTier({ fullscreen, customClass, width }) {
  const classes = (customClass || '').split(/\s+/)
  if (fullscreen || classes.includes('erp-dialog-auto-height')) return ''
  if (classes.includes('erp-dialog-compact')) return 'sm'
  const match = /(\d+(?:\.\d+)?)\s*(px|vw|%)/i.exec(width || '50%')
  if (!match) return 'md'
  const value = Number(match[1])
  if (match[2].toLowerCase() !== 'px') return value >= 65 ? 'lg' : 'md'
  if (value >= 700) return 'lg'
  return value >= 560 ? 'md' : 'sm'
}

const fixedDialogHeightClasses = {
  lg: 'erp-dialog-h-lg',
  md: 'erp-dialog-h-md',
  sm: 'erp-dialog-h-sm-fixed'
}

// 缓存页停用时，挂在 body 的弹窗仍在文档内。沿用 Element 的关闭事件和
// PopupManager 释放各自的遮罩，不清空页面状态，也不删除其他弹窗的共享 v-modal。
const BaseDialog = Vue.component('ElDialog')
Vue.component('ElDialog', BaseDialog.extend({
  mounted() { this.syncDialogHeight() },
  beforeDestroy() { this.clearDialogHeight() },
  deactivated() { this.dismissForTab() },
  activated() {
    // 带关闭保护的表单可能有未保存的盘点结果。Vue 先激活子组件，恢复时须先开父窗。
    if (!this._suspendedForTab || !this.visible) return
    const dialogs = []
    for (let owner = this; owner; owner = owner.$parent) {
      if (owner._suspendedForTab && owner.visible) dialogs.unshift(owner)
    }
    dialogs.forEach(dialog => dialog.open())
  },
  watch: {
    visible(value) {
      if (!value) this._suspendedForTab = false
      this.syncDialogHeight()
    },
    width: 'syncDialogHeight',
    fullscreen: 'syncDialogHeight',
    customClass: 'syncDialogHeight',
    center: 'syncDialogHeight'
  },
  methods: {
    clearDialogHeight() {
      if (this._heightFrame != null) cancelAnimationFrame(this._heightFrame)
      this._heightFrame = null
      const el = this.$refs.dialog
      if (el && this._dialogHeightClass) {
        el.classList.remove(this._dialogHeightClass)
        el.style.removeProperty('--erp-dialog-locked-height')
      }
      this._dialogHeightClass = ''
    },
    syncDialogHeight() {
      if (!this.visible) return this.clearDialogHeight()
      if (this._heightQueued) return
      this._heightQueued = true
      this.$nextTick(() => {
        this._heightQueued = false
        this.applyDialogHeight(this.$refs.dialog, false)
      })
    },
    applyDialogHeight(el, inFrame) {
      if (!el || !this.visible || this._suspendedForTab || this._isBeingDestroyed || this._isDestroyed) return
      const tier = dialogHeightTier(this)
      if (!tier || el.style.height) return
      // Vue 切换 customClass 或居中状态时会重写 class。同一次打开只恢复原来的高度，避免随正文变化跳动。
      if (this._dialogHeightClass) return el.classList.add(this._dialogHeightClass)

      const compact = el.classList.contains('erp-dialog-compact')
      const fixed = !compact && (el.classList.contains('erp-dialog-fixed') || el.classList.contains('att-dialog'))
      // 考勤交互弹窗在 Vue 更新后立即定高。其余弹窗等首帧再判断，给 Element 留出插入加载遮罩的时间。
      if (!fixed && !inFrame) {
        if (this._heightFrame != null) return
        this._heightFrame = requestAnimationFrame(() => {
          this._heightFrame = null
          if (el === this.$refs.dialog) this.applyDialogHeight(el, true)
        })
        return
      }

      const selector = compact ? '.el-loading-mask, .el-icon-loading' : '.el-loading-mask, .el-icon-loading, .el-table, .el-tabs'
      if (fixed || el.querySelector(selector)) {
        this._dialogHeightClass = fixedDialogHeightClasses[tier]
      } else {
        // 入场动画会缩放可视边界，按未缩放的排版高度向上取整，避免正文出现微小滚动条。
        const computed = parseFloat(window.getComputedStyle(el).height)
        const height = Number.isFinite(computed) && computed > 0 ? computed : el.offsetHeight
        if (height <= 0) return
        el.style.setProperty('--erp-dialog-locked-height', Math.ceil(height) + 'px')
        this._dialogHeightClass = 'erp-dialog-h-locked'
      }
      el.classList.add(this._dialogHeightClass)
    },
    open(options) {
      // 第一次 open 由 Element 延迟到 nextTick，且后台请求也可能在离页后创建子弹窗。
      if (!this.visible || this._isBeingDestroyed || this._isDestroyed) return
      for (let owner = this; owner; owner = owner.$parent) {
        if (owner._inactive) return this.dismissForTab()
      }
      if (this._suspendedForTab) {
        this._suspendedForTab = false
        this.$el.style.display = ''
      }
      BaseDialog.options.methods.open.call(this, options)
      this.syncDialogHeight()
    },
    dismissForTab() {
      if (!this.visible || this._suspendedForTab) return
      this._suspendedForTab = true
      this.$el.style.display = 'none'
      // 不能在新页面触发 beforeClose 的放弃编辑确认，也不能绕开它清掉草稿。
      // 有关闭保护的表单由所属页面决定是否丢弃，本层只收起弹窗和遮罩。
      if (!this.beforeClose) this.hide()
      this.$nextTick(() => {
        if (this._isDestroyed || !this._suspendedForTab) return
        this.$el.style.display = 'none'
        if (this.opened) this.close()
      })
    }
  }
}))
Vue.use(VueRouter)
Vue.config.productionTip = false
Vue.prototype.$brand = brandConfig
Vue.prototype.$money = formatMoney
Vue.component('erp-money-input', MoneyInput)
Vue.prototype.$can = permission => hasPermission(permission, sessionAccess())

const router = new VueRouter({
  mode: 'hash',
  routes: [
    { path: '/login', component: Login, meta: { title: '登录', module: '主数据中心' } },
    { path: '/display/assembly', component: () => import('./views/erp/display/AssemblyDisplay.vue'), meta: { title: '总装通知屏', module: '主数据中心', public: true, fullscreen: true } },
    { path: '/', redirect: '/console' },
    { path: '/console', component: ConsoleDashboard, meta: { keepAlive: true, title: '运营控制台', module: 'ERP', menuTitle: false } },
    { path: '/ai/chat', component: AiChat, meta: { keepAlive: true, title: 'AI 对话工作台', module: 'AI 智能体', permission: 'ai.workspace.use', viewKeyIgnoredQuery: ['context_type', 'context_id', 'context_label'] } },
    { path: '/ai/tools-mcp', component: AiToolsMcp, meta: { title: '工具管理与 MCP 桥接', module: 'AI 智能体', permission: ['ai.studio.manage', 'ai.mcp.token.manage'] } },
    { path: '/master/products', component: ProductList, meta: { keepAlive: true, title: '商品管理', module: '主数据中心', parentPath: '/master/products', permission: ['master.product', 'master.product.view'] } },
    { path: '/master/products/new', component: ProductForm, meta: { keepAlive: true, title: '商品管理 / 新增商品', module: '主数据中心', parentPath: '/master/products', permission: 'master.product.create' } },
    { path: '/master/products/:id/edit', component: ProductForm, meta: { keepAlive: true, title: '商品管理 / 编辑商品', module: '主数据中心', parentPath: '/master/products', permission: 'master.product.edit' } },
    { path: '/master/skus', component: SkuList, meta: { keepAlive: true, title: 'SKU管理', module: '主数据中心', parentPath: '/master/skus', permission: ['master.sku', 'master.sku.view'] } },
    { path: '/master/skus/new', component: SkuForm, meta: { keepAlive: true, title: 'SKU管理 / 新增', module: '主数据中心', parentPath: '/master/skus', permission: 'master.sku.create' } },
    { path: '/master/skus/:id/complete', component: SkuForm, meta: { keepAlive: true, title: 'SKU管理 / 详情', module: '主数据中心', parentPath: '/master/skus', permission: 'master.sku.edit' } },
    { path: '/master/skus/:id/edit', component: SkuForm, meta: { keepAlive: true, title: 'SKU管理 / 编辑', module: '主数据中心', parentPath: '/master/skus', permission: 'master.sku.edit' } },
    { path: '/master/skus/:id', component: SkuDetail, meta: { title: 'SKU管理 / 详情', module: '主数据中心', parentPath: '/master/skus', permission: ['master.sku', 'master.sku.view', 'master.sku.edit'] } },
    { path: '/master/items', component: ItemList, meta: { keepAlive: true, title: '物料管理', module: '主数据中心', parentPath: '/master/items', permission: ['master.item', 'master.item.view', 'item_category.view'] } },
    { path: '/master/items/new', component: ItemForm, meta: { keepAlive: true, title: '物料管理 / 新增', module: '主数据中心', parentPath: '/master/items', permission: 'master.item.create' } },
    { path: '/master/items/:id/edit', component: ItemForm, meta: { keepAlive: true, title: '物料管理 / 编辑', module: '主数据中心', parentPath: '/master/items', permission: 'master.item.edit' } },
    { path: '/master/items/:id/material-policy', redirect: to => `/master/items/${to.params.id}/edit` },
    { path: '/master/office-items', redirect: to => ({ path: '/master/items', query: { ...to.query, management_scope: 'office' } }) },
    { path: '/master/office-items/new', redirect: to => ({ path: '/master/items/new', query: { ...to.query, management_scope: 'office' } }) },
    { path: '/master/office-items/:id/edit', redirect: to => ({ path: `/master/items/${to.params.id}/edit`, query: { ...to.query } }) },
    { path: '/master/sku-item-relations', component: SkuItemRelationList, meta: { keepAlive: true, title: 'SKU-物料默认关系', module: '主数据中心', parentPath: '/master/sku-item-relations', viewKeyIgnoredQuery: ['integrity','set_sku_id','history_sku_id'], permission: ['master.sku_item_relation', 'master.sku_item_relation.view'] } },
    { path: '/master/sku-item-relations/integrity-check', redirect: { path: '/master/sku-item-relations', query: { integrity: '1' } } },
    { path: '/master/sku-item-relations/:skuId/set-primary', redirect: to => ({ path: '/master/sku-item-relations', query: { set_sku_id: to.params.skuId } }) },
    { path: '/master/sku-item-relations/:skuId', redirect: to => ({ path: '/master/sku-item-relations', query: { history_sku_id: to.params.skuId } }) },
    { path: '/master/base-archives', component: BaseArchives, meta: { keepAlive: true, title: '基础档案', module: '主数据中心', permission: ['master.base_archive', 'master.base_archive.view'] } },
    { path: '/master/units', redirect: '/master/base-archives' },
    { path: '/master/categories', redirect: to => ({ path: '/master/items', query: { ...to.query, manage_categories: '1' } }) },
    { path: '/master/office-categories', redirect: to => ({ path: '/master/items', query: { ...to.query, management_scope: 'office', manage_categories: '1' } }) },
    { path: '/master/suppliers', component: SupplierList, meta: { keepAlive: true, title: '供应商管理', module: '主数据中心', permission: ['master.supplier', 'master.supplier.view'] } },
    { path: '/master/warehouse-locations', component: WarehouseLocationBoard, meta: { keepAlive: true, title: '仓库与库位', module: '主数据中心', permission: ['master.warehouse_location', 'master.warehouse.view'] } },
    { path: '/master/warehouses', component: WarehouseLocationBoard, meta: { keepAlive: true, title: '仓库与库位', module: '主数据中心', permission: ['master.warehouse_location', 'master.warehouse.view'] } },
    { path: '/master/locations', component: WarehouseLocationBoard, meta: { keepAlive: true, title: '仓库与库位', module: '主数据中心', permission: ['master.warehouse_location', 'master.warehouse.view'] } },
    { path: '/master/imports', component: ImportWorkbench, meta: { keepAlive: true, title: '数据导入', module: '主数据中心', permission: ['master.import', 'master.import.upload', 'master.import.execute'] } },
    { path: '/purchase/requests', component: PurchaseRequestList, meta: { keepAlive: true, title: '采购需求', module: '采购管理', parentPath: '/purchase/requests', permission: 'purchase.request.view' } },
    { path: '/purchase/production-shortages', component: ProductionShortageList, meta: { keepAlive: true, title: '生产缺料', module: '采购管理', permission: 'purchase.production_shortage' } },
    { path: '/purchase/requests/create', component: PurchaseDocumentForm, props: { type: 'request' }, meta: { keepAlive: true, title: '采购需求 / 新增', module: '采购管理', parentPath: '/purchase/requests', permission: 'purchase.request.create' } },
    { path: '/purchase/requests/:id/edit', component: PurchaseDocumentForm, props: { type: 'request' }, meta: { keepAlive: true, title: '采购需求 / 编辑', module: '采购管理', parentPath: '/purchase/requests', permission: 'purchase.request.edit', allPermissions: ['purchase.request.view'] } },
    { path: '/purchase/requests/:id/detail', component: PurchaseSimpleDetail, props: { type: 'requests' }, meta: { title: '采购需求 / 详情', module: '采购管理', parentPath: '/purchase/requests', permission: 'purchase.request.view' } },
    { path: '/purchase/plans', component: PurchasePlanList, meta: { keepAlive: true, title: '采购计划', module: '采购管理', parentPath: '/purchase/plans', permission: 'purchase.plan' } },
    { path: '/purchase/plans/create', component: PurchaseDocumentForm, props: { type: 'plan' }, meta: { keepAlive: true, title: '采购计划 / 新增', module: '采购管理', parentPath: '/purchase/plans', permission: 'purchase.plan.create' } },
    { path: '/purchase/plans/:id/edit', component: PurchaseDocumentForm, props: { type: 'plan' }, meta: { keepAlive: true, title: '采购计划 / 编辑', module: '采购管理', parentPath: '/purchase/plans', permission: 'purchase.plan.edit', allPermissions: ['purchase.plan.view'] } },
    { path: '/purchase/plans/:id/detail', component: PurchasePlanDetail, meta: { title: '采购计划 / 详情', module: '采购管理', parentPath: '/purchase/plans', permission: 'purchase.plan.view' } },
    { path: '/purchase/orders', component: PurchaseOrderList, meta: { keepAlive: true, title: '采购订单', module: '采购管理', parentPath: '/purchase/orders', permission: 'purchase.order.view' } },
    { path: '/purchase/orders/create', component: PurchaseDocumentForm, props: { type: 'order' }, meta: { keepAlive: true, title: '采购订单 / 新增', module: '采购管理', parentPath: '/purchase/orders', permission: 'purchase.order.create' } },
    { path: '/purchase/orders/:id/edit', component: PurchaseDocumentForm, props: { type: 'order' }, meta: { keepAlive: true, title: '采购订单 / 编辑', module: '采购管理', parentPath: '/purchase/orders', permission: 'purchase.order.edit', allPermissions: ['purchase.order.view'] } },
    { path: '/purchase/orders/:id/detail', component: PurchaseSimpleDetail, props: { type: 'orders' }, meta: { title: '采购订单 / 详情', module: '采购管理', parentPath: '/purchase/orders', permission: 'purchase.order.view' } },
    { path: '/purchase/receipts', component: PurchaseReceiptList, meta: { keepAlive: true, title: '采购到货', module: '采购管理', parentPath: '/purchase/receipts', permission: 'purchase.receipt' } },
    { path: '/purchase/receipts/create', component: PurchaseReceiptForm, meta: { keepAlive: true, title: '采购到货 / 新增', module: '采购管理', parentPath: '/purchase/receipts', permission: 'purchase.receipt.create' } },
    { path: '/purchase/receipts/:id/edit', component: PurchaseReceiptForm, meta: { keepAlive: true, title: '采购到货 / 编辑', module: '采购管理', parentPath: '/purchase/receipts', permission: 'purchase.receipt.edit', allPermissions: ['purchase.receipt.view'] } },
    { path: '/purchase/defects', component: PurchaseDefectList, meta: { keepAlive: true, title: '不合格品处理', module: '采购管理', permission: 'purchase.quality.view' } },
    { path: '/purchase/exchanges', component: PurchaseExchangeList, meta: { keepAlive: true, title: '采购换货', module: '采购管理', permission: 'purchase.exchange.view' } },
    { path: '/purchase/exchanges/:id', component: PurchaseExchangeDetail, meta: { title: '采购换货单', module: '采购管理', parentPath: '/purchase/exchanges', permission: 'purchase.exchange.view' } },
    { path: '/purchase/returns', component: ReturnList, props: { kind: 'purchase' }, meta: { keepAlive: true, title: '采购退货', module: '采购管理', parentPath: '/purchase/returns', permission: 'purchase_return.view' } },
    { path: '/purchase/returns/create', component: ReturnForm, props: { kind: 'purchase' }, meta: { keepAlive: true, title: '采购退货 / 新建', module: '采购管理', parentPath: '/purchase/returns', permission: 'purchase_return.create' } },
    { path: '/purchase/returns/:id/detail', component: ReturnDetail, props: { kind: 'purchase' }, meta: { title: '采购退货 / 详情', module: '采购管理', parentPath: '/purchase/returns', permission: 'purchase_return.view' } },
    { path: '/inventory', redirect: '/inventory/posting' },
    { path: '/inventory/posting', component: InventoryBoard, meta: { keepAlive: true, title: '库存过账工作台', module: '库存管理', permission: 'inventory.posting' } },
    { path: '/inventory/balances', component: InventoryBoard, meta: { keepAlive: true, title: '库存余额', module: '库存管理', permission: 'inventory.balance' } },
    { path: '/inventory/transactions', component: InventoryBoard, meta: { keepAlive: true, title: '库存流水', module: '库存管理', permission: 'inventory.transaction' } },
    { path: '/inventory/adjustments', component: InventoryBoard, meta: { keepAlive: true, title: '手工调整', module: '库存管理', permission: 'inventory.adjustment' } },
    { path: '/inventory/stocktakes', component: InventoryStocktakeList, meta: { keepAlive: true, title: '库存盘点', module: '库存管理', permission: 'inventory.stocktake' } },
    { path: '/inventory/transfers', component: InventoryTransferList, meta: { keepAlive: true, title: '库存调拨', module: '库存管理', permission: 'inventory.transfer' } },
    { path: '/inventory/inbound-confirmations', alias: '/inventory/inbound', component: InventoryInboundList, meta: { keepAlive: true, title: '入库确认', module: '库存管理', parentPath: '/inventory/inbound-confirmations', permission: ['inventory.inbound.confirm', 'production.receipt.execute', 'production.task.execute', 'production.work_order.view', 'production.work_order.edit', 'inventory.transfer.view', 'inventory.physical.manage'] } },
    { path: '/inventory/alerts', component: InventoryAlertWorkbench, meta: { keepAlive: true, title: '库存预警', module: '库存管理', parentPath: '/inventory/alerts', permission: 'inventory.alert.view', viewKeyIgnoredQuery: ['configure', 'item_id'] } },
    // 旧书签先于 :id 匹配，配置权限由工作台在打开弹窗前单独核验。
    { path: '/inventory/alerts/config', redirect: to => ({ path: '/inventory/alerts', query: { ...to.query, configure: '1' } }) },
    { path: '/inventory/alerts/:id', component: InventoryAlertDetail, meta: { title: '库存预警 / 详情', module: '库存管理', parentPath: '/inventory/alerts', permission: 'inventory.alert.view' } },
    { path: '/inventory/material-returns', component: ProductionMaterialReturnList, meta: { keepAlive: true, title: '生产退料审核', module: '库存管理', permission: 'inventory.material_return' } },
    { path: '/inventory/material-deliveries', component: ProductionMaterialDeliveryList, meta: { keepAlive: true, title: '生产配料', module: '库存管理', permission: 'inventory.material_delivery' } },
    { path: '/bom', redirect: '/bom/boms' },
    { path: '/bom/boms', component: BomList, meta: { keepAlive: true, title: 'BOM管理', module: 'BOM管理', parentPath: '/bom/boms', permission: ['bom.manage', 'bom.manage.view'], viewKeyIgnoredQuery: ['view_id', 'bom_id'] } },
    { path: '/bom/create', component: BomForm, meta: { keepAlive: true, title: 'BOM管理 / 新增', module: 'BOM管理', parentPath: '/bom/boms', viewKey: 'bom-form', permission: 'bom.manage.create' } },
    { path: '/bom/:id/edit', component: BomForm, meta: { keepAlive: true, title: 'BOM管理 / 编辑', module: 'BOM管理', parentPath: '/bom/boms', viewKey: 'bom-form', permission: ['bom.manage.edit', 'bom.manage.view'] } },
    // 历史审批单已保存详情路径，保留回收站等查询条件，统一交给列表弹窗。
    { path: '/bom/:id/detail', redirect: to => ({ path: '/bom/boms', query: { ...to.query, view_id: to.params.id } }) },
    { path: '/bom/expand', component: BomExpand, meta: { keepAlive: true, title: 'BOM展开', module: 'BOM管理', parentPath: '/bom/expand', permission: ['bom.expand', 'bom.manage.view', 'bom.manage'] } },
    { path: '/sales', redirect: '/sales/orders' },
    { path: '/sales/customers', component: SalesCustomerList, meta: { keepAlive: true, title: '客户管理', module: '销售管理', parentPath: '/sales/customers', permission: ['sales.customer', 'sales.customer.view'] } },
    { path: '/sales/workbench', component: CrmWorkbench, meta: { keepAlive: true, title: '销售工作台', module: '销售管理', permission: 'crm.workbench.view' } },
    { path: '/sales/crm-dashboard', component: CrmDashboard, meta: { keepAlive: true, title: '经营看板', module: '销售管理', permission: 'crm.dashboard.view' } },
    { path: '/sales/crm-settings', component: CrmSettings, meta: { keepAlive: true, title: 'CRM 业务配置', module: '销售管理', permission: crmSettingsReadPermissions() } },
    { path: '/sales/leads', component: CrmLeadList, meta: { keepAlive: true, title: '线索中心', module: '销售管理', viewKey: 'path', permission: 'crm.lead.view' } },
    { path: '/sales/opportunities', component: CrmOpportunityList, meta: { keepAlive: true, title: '商机中心', module: '销售管理', permission: 'crm.opportunity.view' } },
    { path: '/sales/crm-team', component: CrmTeam, meta: { keepAlive: true, title: '销售团队管理', module: '销售管理', permission: 'crm.team.view' } },
    { path: '/sales/orders', component: SalesOrderList, meta: { keepAlive: true, title: '销售订单', module: '销售管理', parentPath: '/sales/orders', permission: 'sales_order.view' } },
    { path: '/sales/orders/create', component: SalesOrderForm, meta: { keepAlive: true, title: '销售订单 / 新增订单', module: '销售管理', parentPath: '/sales/orders', permission: 'sales_order.create', viewKeyIgnoredQuery: ['ai_prefill'] } },
    { path: '/sales/orders/:id/edit', component: SalesOrderForm, meta: { keepAlive: true, title: '销售订单 / 编辑订单', module: '销售管理', parentPath: '/sales/orders', permission: 'sales_order.view', orderEditPermissions: ['sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit'] } },
    { path: '/sales/orders/:id/detail', component: SalesOrderDetail, meta: { keepAlive: true, title: '销售订单 / 订单详情', module: '销售管理', parentPath: '/sales/orders', permission: 'sales_order.view' } },
    { path: '/sales/orders/:id/production-confirmation', component: SalesProductionConfirmation, meta: { keepAlive: true, title: '订单生产确认', module: '销售管理', parentPath: '/sales/orders', permission: ['sales_order.production_confirm', 'production.order_confirm', 'sales_order.view'] } },
    { path: '/production/operations', component: ProductionOperationList, meta: { keepAlive: true, title: '工序管理', module: '生产管理', parentPath: '/production/operations', permission: 'production.operation.view', viewKeyIgnoredQuery: ['view'] } },
    { path: '/production/operations/new', redirect: { path: '/production/operations', query: { create: '1' } }, meta: { permission: 'production.operation.create' } },
    { path: '/production/operations/:id/edit', redirect: to => ({ path: '/production/operations', query: { edit: to.params.id } }), meta: { permission: 'production.operation.edit' } },
    { path: '/production/operations/:id', redirect: to => ({ path: '/production/operations', query: { ...to.query, view: to.params.id } }), meta: { permission: 'production.operation.view' } },
    { path: '/production/routings', component: ProductionRoutingList, meta: { keepAlive: true, title: '工艺路线', module: '生产管理', parentPath: '/production/routings', permission: 'production.routing.view' } },
    { path: '/production/performance/templates', component: ProductionPerformanceTemplates, meta: { keepAlive: true, title: '工序提成模板', module: '生产管理', parentPath: '/production/performance/templates', permission: ['production.performance.view', 'production.performance.edit', 'production.performance.manage'] } },
    { path: '/sales/shipments', component: SalesShipmentBoard, meta: { keepAlive: true, title: '销售发货单', module: '销售管理', permission: ['sales_order.shipment.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'] } },
    { path: '/production/routings/new', component: ProductionRoutingForm, meta: { keepAlive: true, title: '工艺路线 / 新增', module: '生产管理', parentPath: '/production/routings', permission: 'production.routing.create' } },
    { path: '/production/routings/:id/edit', component: ProductionRoutingForm, meta: { keepAlive: true, title: '工艺路线 / 编辑', module: '生产管理', parentPath: '/production/routings', permission: 'production.routing.edit' } },
    { path: '/production/routings/:id', component: ProductionRoutingForm, meta: { keepAlive: true, title: '工艺路线 / 详情', module: '生产管理', parentPath: '/production/routings', permission: 'production.routing.view' } },
    { path: '/production/order-confirmations', component: ProductionOrderConfirmList, meta: { keepAlive: true, title: '订单生产确认', module: '生产管理', permission: 'production.order_confirm' } },
    { path: '/production/order-confirmations/:id', component: SalesProductionConfirmation, meta: { keepAlive: true, title: '订单生产确认详情', module: '生产管理', parentPath: '/production/order-confirmations', permission: 'production.order_confirm' } },
    { path: '/production/work-orders', component: WorkOrderList, meta: { keepAlive: true, title: '工单管理', module: '生产管理', parentPath: '/production/work-orders', permission: 'production.work_order.view' } },
    { path: '/production/work-orders/new', component: WorkOrderForm, meta: { keepAlive: true, title: '工单管理 / 新建备货工单', module: '生产管理', parentPath: '/production/work-orders', permission: 'production.work_order.create' } },
    { path: '/production/work-orders/:id(\\d+)', component: WorkOrderDetail, meta: { keepAlive: true, title: '工单管理 / 工单详情', module: '生产管理', parentPath: '/production/work-orders', permission: 'production.work_order.view' } },
    { path: '/production/serials', component: ProductionSerialTrace, meta: { keepAlive: true, title: '序列号查询', module: '生产管理', permission: 'production.serial.view', viewKeyIgnoredQuery: ['sn'] } },
    { path: '/production/performance/orders', component: ProductionPerformanceStats, meta: { keepAlive: true, title: '提成与工时统计', module: '生产管理', permission: 'production.performance_stats' } },
    { path: '/production/board', component: ProductionBoard, meta: { keepAlive: true, title: '生产作业看板', module: '生产管理', permission: 'production.board' } },
    { path: '/production/tech', component: ProductionTechList, meta: { keepAlive: true, title: '定制工艺管理', module: '生产管理', viewKey: 'path', permission: ['production.tech.manage', 'production.work_order.view'] } },
    { path: '/production/drawing-statistics', component: () => import('./views/erp/production/TechnicalDrawingStatistics.vue'), meta: { keepAlive: true, title: '图纸统计', module: '生产管理', permission: 'production.drawing_stats' } },
    { path: '/production/tech/:id(\\d+)', component: ProductionTechDetail, meta: { keepAlive: true, title: '定制工艺管理 / 详情', module: '生产管理', permission: ['production.tech.manage', 'production.work_order.view'] } },
    { path: '/approvals', redirect: '/approvals/tasks' },
    { path: '/approvals/workbench', redirect: '/approvals/tasks' },
    { path: '/approvals/tasks', component: ApprovalWorkbench, meta: { keepAlive: true, title: '审核工作台', module: '审核中心', parentPath: '/approvals/tasks', permission: 'approval.task.view' } },
    { path: '/approvals/processed', redirect: { path: '/approvals/tasks', query: { scope: 'processed' } } },
    { path: '/approvals/all', redirect: { path: '/approvals/tasks', query: { scope: 'all' } } },
    { path: '/approvals/tasks/:id', component: ApprovalTaskDetail, meta: { title: '审核任务详情', module: '审核中心', parentPath: '/approvals/tasks', permission: 'approval.task.view' } },
    { path: '/approvals/flows', component: ApprovalFlowList, meta: { keepAlive: true, title: '流程配置', module: '审核中心', parentPath: '/approvals/flows', permission: 'approval.flow.view' } },
    { path: '/approvals/flows/create', component: ApprovalFlowForm, meta: { keepAlive: true, title: '流程配置 / 新增流程', module: '审核中心', parentPath: '/approvals/flows', permission: 'approval.flow.edit' } },
    { path: '/approvals/flows/:id/edit', component: ApprovalFlowForm, meta: { keepAlive: true, title: '流程配置 / 编辑流程', module: '审核中心', parentPath: '/approvals/flows', permission: 'approval.flow.edit' } },
    { path: '/approvals/forms', component: ApprovalFormList, meta: { keepAlive: true, title: '表单管理', module: '审核中心', parentPath: '/approvals/forms', permission: 'approval.form.view' } },
    { path: '/approvals/forms/create', component: ApprovalFormEditor, meta: { keepAlive: true, title: '表单管理 / 新建表单', module: '审核中心', parentPath: '/approvals/forms', permission: 'approval.form.edit' } },
    { path: '/approvals/forms/:id/edit', component: ApprovalFormEditor, meta: { keepAlive: true, title: '表单管理 / 编辑表单', module: '审核中心', parentPath: '/approvals/forms', permission: 'approval.form.edit' } },
    { path: '/finance', redirect: '/finance/receipts' },
    { path: '/finance/cash/create', redirect: '/finance/receipts/create' },
    { path: '/finance/receipts', component: FinanceCashList, props: { direction: 'receipt' }, meta: { keepAlive: true, title: '收款管理', module: '财务管理', parentPath: '/finance/receipts', permission: 'finance.view' } },
    { path: '/finance/receipts/create', component: FinanceCashForm, props: { direction: 'receipt' }, meta: { keepAlive: true, title: '收款管理 / 新增收款单', module: '财务管理', parentPath: '/finance/receipts', permission: 'finance.receipt.create' } },
    { path: '/finance/receipts/:id', component: FinanceCashForm, props: { direction: 'receipt' }, meta: { keepAlive: true, title: '收款管理 / 收款单详情', module: '财务管理', parentPath: '/finance/receipts', permission: 'finance.view' } },
    { path: '/finance/payments', component: FinanceCashList, props: { direction: 'payment' }, meta: { keepAlive: true, title: '付款管理', module: '财务管理', parentPath: '/finance/payments', permission: 'finance.view' } },
    { path: '/finance/payment-requests', component: () => import('./views/erp/finance/FinancePaymentRequestList.vue'), meta: { keepAlive: true, title: '付款申请', module: '财务管理', parentPath: '/finance/payment-requests', permission: ['finance.payment_request.view', 'approval.task.view'], viewKeyIgnoredQuery: ['request_id'] } },
    { path: '/finance/payments/create', component: FinanceCashForm, props: { direction: 'payment' }, meta: { keepAlive: true, title: '付款管理 / 新增付款单', module: '财务管理', parentPath: '/finance/payments', permission: 'finance.payment.create' } },
    { path: '/finance/payments/:id', component: FinanceCashForm, props: { direction: 'payment' }, meta: { keepAlive: true, title: '付款管理 / 付款单详情', module: '财务管理', parentPath: '/finance/payments', permission: 'finance.view' } },
    { path: '/finance/payables', component: FinancePayableList, meta: { keepAlive: true, title: '应付管理', module: '财务管理', parentPath: '/finance/payables', viewKey: 'path', permission: ['finance.payable.view', 'finance.supplier-ledger.view'] } },
    { path: '/finance/supplier-ledgers', redirect: to => ({ path: '/finance/payables', query: { ...to.query, view: 'suppliers' } }) },
    { path: '/finance/statistics', component: () => import('./views/erp/finance/FinanceDashboard.vue'), meta: { keepAlive: true, title: '财务统计', module: '财务管理', parentPath: '/finance/statistics', permission: 'finance.view' } },
    { path: '/finance/purchase-payment-statistics', redirect: '/finance/statistics' },
    { path: '/finance/supplier-statistics', redirect: '/finance/statistics' },
    { path: '/finance/sales-order-statistics', redirect: '/finance/statistics' },
    { path: '/finance/invoice-requests', redirect: { path: '/finance/invoices', query: { tab: 'requests' } } },
    { path: '/finance/invoices', component: FinanceInvoiceList, meta: { keepAlive: true, title: '发票管理', module: '财务管理', parentPath: '/finance/invoices', permission: ['finance.invoice.view', 'finance.invoice_request.view'], searchPermission: ['finance.invoice.view', 'finance.view'] } },
    { path: '/finance/invoices/create', component: FinanceInvoiceForm, meta: { keepAlive: true, title: '发票管理 / 登记进项发票', module: '财务管理', parentPath: '/finance/invoices', permission: 'finance.invoice.create' } },
    { path: '/finance/invoices/:id/edit', component: FinanceInvoiceForm, meta: { keepAlive: true, title: '发票管理 / 登记进项发票', module: '财务管理', parentPath: '/finance/invoices', permission: 'finance.invoice.edit_draft', allPermissions: ['finance.invoice.view'] } },
    { path: '/finance/invoices/:id/match', component: FinanceInvoiceMatch, meta: { keepAlive: true, title: '发票管理 / 发票匹配', module: '财务管理', parentPath: '/finance/invoices', permission: 'finance.invoice.match', allPermissions: ['finance.invoice.view'] } },
    { path: '/finance/invoices/:id/red', component: () => import('./views/erp/finance/FinanceInvoiceRed.vue'), meta: { keepAlive: true, title: '发票管理 / 开具红字发票', module: '财务管理', parentPath: '/finance/invoices', permission: ['finance.invoice.create', 'finance.invoice.confirm'] } },
    { path: '/finance/invoices/:id', component: FinanceInvoiceDetail, meta: { title: '发票管理 / 发票详情', module: '财务管理', parentPath: '/finance/invoices', permission: 'finance.invoice.view' } },
    // 保留历史书签，但所有新操作统一回到收付款页面，避免留下第二套核销入口。
    { path: '/finance/allocations', redirect: to => ({ path: to.query.direction === 'payment' ? '/finance/payments' : '/finance/receipts', query: { ...to.query, allocation_status: 'pending' } }) },
    { path: '/finance/allocations/:id', meta: { title: '收付款核销', module: '财务管理', permission: 'finance.view' }, beforeEnter: async (to, from, next) => {
      try {
        const response = await getCashDocument(to.params.id)
        const document = response.data.data
        next({ path: `/finance/${document.direction === 'receipt' ? 'receipts' : 'payments'}/${document.id}`, query: { allocation: '1' }, replace: true })
      } catch (error) {
        ElementUI.Message.error(error.userMessage || '资金单加载失败')
        next('/finance/payments')
      }
    } },
    { path: '/finance/accounts', component: FinanceAccountList, meta: { keepAlive: true, title: '资金账户', module: '财务管理', permission: 'finance.view' } },
    { path: '/finance/funding-policies', component: () => import('./views/erp/finance/FinanceFundingPolicyList.vue'), meta: { keepAlive: true, title: '付款条件', module: '财务管理', permission: ['sales_order.view', 'sales_order.funding_policy.manage', 'finance.receipt.view', 'finance.payment.view'] } },
    { path: '/finance/exchange-rates', redirect: { path: '/finance/account-valuations', query: { rate_maintenance: '1' } } },
    { path: '/finance/transfers', component: FinanceTransferList, meta: { keepAlive: true, title: '资金转账 / 换汇', module: '财务管理', parentPath: '/finance/transfers', permission: 'finance.view' } },
    { path: '/finance/transfers/create', component: FinanceTransferForm, meta: { keepAlive: true, title: '资金转账 / 换汇', module: '财务管理', parentPath: '/finance/transfers', permission: 'finance.payment.create' } },
    { path: '/finance/transfers/:id', component: FinanceTransferForm, meta: { keepAlive: true, title: '资金转账 / 换汇详情', module: '财务管理', parentPath: '/finance/transfers', permission: 'finance.view' } },
    { path: '/finance/account-valuation', redirect: '/finance/account-valuations' },
    { path: '/finance/account-valuations', component: FinanceAccountValuation, meta: { keepAlive: true, title: '资金账户估值', module: '财务管理', permission: 'finance.view' } },
    { path: '/sales/returns', component: ReturnList, props: { kind: 'sales' }, meta: { keepAlive: true, title: '销售退货', module: '销售管理', parentPath: '/sales/returns', permission: 'sales_return.view' } },
    { path: '/sales/returns/create', component: ReturnForm, props: { kind: 'sales' }, meta: { keepAlive: true, title: '销售退货 / 新建', module: '销售管理', parentPath: '/sales/returns', permission: 'sales_return.create' } },
    { path: '/sales/returns/:id/detail', component: ReturnDetail, props: { kind: 'sales' }, meta: { title: '销售退货 / 详情', module: '销售管理', parentPath: '/sales/returns', permission: 'sales_return.view' } },
    { path: '/sales/aftersales', component: AftersalesList, meta: { keepAlive: true, title: '售后单', module: '销售管理', parentPath: '/sales/aftersales', permission: 'aftersales.view' } },
    { path: '/sales/aftersales/:id/detail', component: AftersalesDetail, meta: { title: '售后单 / 详情', module: '销售管理', parentPath: '/sales/aftersales', permission: 'aftersales.view', viewKeyIgnoredQuery: ['action'] } },
    { path: '/hr/attendance', component: () => import('./views/erp/hr/AttendanceWorkspace.vue'), meta: { keepAlive: true, title: '考勤与排班', module: '考勤与排班', parentPath: '/hr/attendance', permission: 'attendance.view' } },
    { path: '/system', redirect: '/system/admins' },
    { path: '/system/document-number-rules', component: DocumentNumberRuleList, meta: { keepAlive: true, title: '编号规则', module: '系统管理', permission: 'document_number_rule.view' } },
    { path: '/system/admins', component: SystemAdminManagement, meta: { keepAlive: true, title: '管理员管理', module: '系统管理', parentPath: '/system/admins', permission: 'system.admin.view' } },
    { path: '/system/roles', component: SystemRolePermission, meta: { keepAlive: true, title: '角色权限', module: '系统管理', parentPath: '/system/roles', permission: 'system.role.view' } },
    { path: '/system/menus', component: SystemMenuManagement, meta: { keepAlive: true, title: '菜单管理', module: '系统管理', parentPath: '/system/menus', permission: 'system.menu.view' } },
    { path: '/system/departments', component: SystemDepartmentManagement, meta: { keepAlive: true, title: '部门管理', module: '系统管理', parentPath: '/system/departments', permission: 'system.department.view' } },
    { path: '/system/business-staff', component: SystemBusinessStaff, meta: { keepAlive: true, title: '业务员档案', module: '系统管理', permission: 'system.business_staff.view' } },
    { path: '/system/settings', redirect: '/system/third-party-services' },
    { path: '/system/third-party-services', component: SystemThirdPartyServices, meta: {
      keepAlive: true, viewKeyIgnoredQuery: ['service'], title: '系统配置', module: '系统管理',
      permission: ['system.third_party_service.view', 'system.third_party_service.manage', 'aftersales.view', 'attendance.view',
        ...crmSettingsReadPermissions().filter(code => /^crm\.settings\.[a-z_]+\.view$/.test(code))],
      alternatePermissionSets: [
        ['aftersales.handle', 'aftersales.close'],
        ['crm.settings.stage.edit', 'crm.settings.pool.edit'],
        ['sales_order.view', 'sales_return.view'],
        ['sales_order.formal_confirm', 'sales_return.confirm'],
        ['finance.payment_method.view', 'finance.account.view', 'finance.invoice.view'],
        ['finance.payment_method.manage', 'finance.account.manage', 'finance.invoice.confirm'],
        ['master.warehouse.view', 'inventory.adjustment.view'],
        ['master.warehouse.edit', 'inventory.adjustment.confirm']
      ]
    } },
    { path: '/system/storage-files', component: () => import('./views/erp/system/SystemStorageFiles.vue'), meta: { keepAlive: true, title: '业务文件与图纸管理', module: '系统管理', permission: ['system.storage_files.view', 'system.storage_files.manage'] } },
    { path: '*', redirect: '/console' }
  ]
})

router.beforeEach((to, from, next) => {
  if (to.path === '/display/assembly' && to.meta.public === true) return next()
  if (to.path === '/login') return next()
  if (!localStorage.getItem('erp_token')) return next(`/login?redirect=${encodeURIComponent(to.fullPath)}`)
  if (!canAccessRoute(to, sessionAccess())) {
    ElementUI.Message.error('无权访问该页面')
    return next('/console')
  }
  // 原录单人可独立核对平台收款，表单仍按该单的 platform_payment_confirm 判权。
  if (to.meta.orderEditPermissions && to.query.platform_payment !== '1' && !Vue.prototype.$can(to.meta.orderEditPermissions)) {
    ElementUI.Message.error('缺少销售订单编辑或变更权限')
    return next('/sales/orders')
  }
  next()
})

Vue.directive('permission', {
  inserted(el, binding) {
    if (!Vue.prototype.$can(binding.value)) {
      if (el.parentNode) {
        el.parentNode.removeChild(el)
      } else {
        el.style.display = 'none'
      }
    }
  }
})

new Vue({ router, render: h => h(App) }).$mount('#app')
