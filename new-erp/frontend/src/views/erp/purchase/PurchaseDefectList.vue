<template>
  <section class="defect-page">
    <div class="defect-head">
      <div>
        <h1>不合格品处理 <em>{{ pagination.total }}</em></h1>
        <p>来自采购到货验收结果；选择处理方式后立即生成对应业务单据，不能手工把未执行动作标成已完成。</p>
      </div>
      <div>
        <el-button v-if="$can('purchase.exchange.view')" size="small" icon="el-icon-refresh-right" @click="$router.push('/purchase/exchanges')">采购换货单</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="load">刷新</el-button>
        <el-button v-if="$can('purchase.receipt') && $can('purchase.receipt.view')" size="small" type="success" @click="$router.push('/purchase/receipts')">返回采购到货</el-button>
      </div>
    </div>

    <section v-if="targetId" class="defect-filter">
      <span v-if="rows[0] && rows[0].latest_handling">处理单 {{ rows[0].latest_handling.handling_no }}</span>
      <el-button type="text" size="small" @click="resetQuery">查看全部不合格品</el-button>
    </section>
    <section v-else class="defect-filter filter-fields">
      <el-select v-model="query.management_scope" size="small" clearable placeholder="全部管理类型" @change="search"><el-option v-for="scope in scopeOptions" :key="scope.value" :label="scope.label" :value="scope.value" /></el-select>
      <el-input v-model="query.receipt_no" size="small" placeholder="到货单号" clearable />
      <el-input v-model="query.purchase_order_no" size="small" placeholder="采购订单号" clearable />
      <paged-record-select v-model="query.supplier_id" entity="suppliers" title="选择供应商" placeholder="供应商" />
      <el-input v-model="query.keyword" size="small" placeholder="物料编码/名称" clearable />
      <el-input v-model.trim="query.handling_no" size="small" placeholder="处理单号 / 业务单号" clearable @keyup.enter.native="search" />
      <el-select v-model="query.handling_status" class="handling-status" size="small" clearable placeholder="处理状态">
        <el-option label="待审批（让步接收 / 报废）" value="pending_approval" />
        <el-option label="待处理" value="pending" />
        <el-option label="处理中" value="processing" />
        <el-option label="已完成" value="completed" />
        <el-option label="已取消" value="cancelled" />
      </el-select>
      <el-select v-model="query.handling_method" size="small" clearable placeholder="处理方式">
        <el-option label="退供应商" value="return_supplier" />
        <el-option label="换货" value="exchange" />
        <el-option label="让步接收" value="concession" />
        <el-option label="返修" value="repair" />
        <el-option label="报废" value="scrap" />
        <el-option label="待决定" value="pending" />
      </el-select>
      <el-date-picker v-model="query.dateRange" type="daterange" size="small" range-separator="至" start-placeholder="开始日期" end-placeholder="结束日期" value-format="yyyy-MM-dd" />
      <div class="filter-actions">
        <el-button size="small" type="success" @click="search">查询</el-button>
        <el-button size="small" @click="resetQuery">重置</el-button>
      </div>
    </section>

    <div ref="tableCard" class="defect-table-card">
      <el-alert title="退供应商会生成采购退货单。让步接收或返修合格后，已过账的库存物料自动补入库，非库存物料只调整结算。已入库货物的质量问题请从库存余额发起。" type="warning" :closable="false" show-icon class="defect-tip" />
      <el-table :key="compactTable ? 'compact' : 'wide'" v-loading="loading" :class="{ compact: compactTable }" :data="defectRows" size="mini" border empty-text="暂无不合格或待处理到货明细">
        <el-table-column :label="compactTable ? '到货 / 采购单号' : '到货单号 / 采购订单'" :min-width="compactTable ? 128 : 148">
          <template slot-scope="{row}">
            <div>{{ row.receipt_no }}</div>
            <div class="secondary">{{ row.purchase_order_no || '--' }}</div>
          </template>
        </el-table-column>
        <el-table-column :label="compactTable ? '供应商 / 类型' : '供应商 / 管理类型'" :min-width="compactTable ? 92 : 134">
          <template slot-scope="{row}">
            <div>{{ row.supplier_name }}</div>
            <el-tag size="mini" :type="row.management_scope === 'office' ? 'info' : 'success'">{{ scopeLabel(row.management_scope) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column :label="compactTable ? '物料 / 编码' : '物料名称 / 编码'" :min-width="compactTable ? 92 : 130">
          <template slot-scope="{row}">
            <div>{{ row.item_name }}</div>
            <div class="secondary item-code">{{ row.item_code }}</div>
          </template>
        </el-table-column>
        <el-table-column v-if="compactTable" label="验收数量" min-width="90" align="right">
          <template slot-scope="{ row }">
            <div>到货 {{ qtyText(row.receipt_qty, row.unit_name) }}</div>
            <div>不合格 {{ qtyText(row.unqualified_qty, row.unit_name) }}</div>
            <div>剩余 {{ qtyText(row.remaining_qty, row.unit_name) }}</div>
          </template>
        </el-table-column>
        <template v-else>
          <el-table-column label="到货" min-width="68" align="right"><template slot-scope="{ row }">{{ qtyText(row.receipt_qty, row.unit_name) }}</template></el-table-column>
          <el-table-column label="不合格" min-width="72" align="right"><template slot-scope="{ row }">{{ qtyText(row.unqualified_qty, row.unit_name) }}</template></el-table-column>
          <el-table-column label="剩余" min-width="68" align="right"><template slot-scope="{ row }">{{ qtyText(row.remaining_qty, row.unit_name) }}</template></el-table-column>
        </template>
        <el-table-column :label="compactTable ? '处置 / 业务单号' : '处理方式 / 业务单号'" :min-width="compactTable ? 128 : 144">
          <template slot-scope="{ row }">
            <div>{{ methodText(row.handling_method) }}</div>
            <div class="secondary">{{ row.business_doc_no }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态" :min-width="compactTable ? 92 : 104">
          <template slot-scope="{ row }">
            <el-tag v-if="row.pending_approval" size="mini" type="warning">{{ row.approval.pending ? '审批中' : '待审批' }} {{ row.pending_approval_count }} 笔</el-tag>
            <el-tag v-else size="mini" :type="statusType(row)">{{ statusText(row) }}</el-tag>
            <div v-if="row.approval.path">
              <el-button type="text" size="mini" :disabled="submitting" @click="openApproval(row)">{{ row.approval.pending ? '查看审核进度' : '查看审核记录' }}</el-button>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="操作" :width="compactTable ? 88 : 110" align="center">
          <template slot-scope="{ row }">
            <el-button v-if="row.directApproval" type="text" size="mini" :disabled="submitting" @click="openHandle(row, true)">审批</el-button>
            <el-button v-if="!row.directApproval || canHandle(row) || row.handlings.length > row.pending_approval_count" type="text" size="mini" :disabled="submitting" @click="openHandle(row)">{{ canHandle(row) ? '处理' : '查看处理' }}</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div class="defect-pager">
        <span />
        <el-pagination background small layout="total, sizes, prev, pager, next" :page-sizes="[10, 20, 50, 100]" :current-page.sync="pagination.page" :page-size.sync="pagination.per_page" :total="pagination.total" @current-change="load" @size-change="handleSizeChange" />
      </div>
    </div>

    <el-dialog
      class="defect-handle"
      title="不合格品处理"
      width="min(760px, calc(100vw - 48px))"
      append-to-body
      destroy-on-close
      :visible.sync="handleVisible"
      :show-close="!submitting"
      :close-on-press-escape="!submitting"
      :close-on-click-modal="false"
    >
      <div>
        <div class="handle-summary">
          <section class="handle-card">
            <h3>到货与物料</h3>
            <dl>
              <dt>到货单号</dt><dd>{{ selectedRow.receipt_no }}</dd>
              <dt>采购订单</dt><dd>{{ selectedRow.purchase_order_no }}</dd>
              <dt>供应商</dt><dd>{{ selectedRow.supplier_name }}</dd>
              <dt>物料编码</dt><dd>{{ selectedRow.item_code }}</dd>
              <dt>物料名称</dt><dd>{{ selectedRow.item_name }}</dd>
            </dl>
          </section>
          <section class="handle-card">
            <h3>验收数量</h3>
            <dl>
              <dt>到货数量</dt><dd>{{ qtyText(selectedRow.receipt_qty, selectedRow.unit_name) }}</dd>
              <dt>合格数量</dt><dd>{{ qtyText(selectedRow.qualified_qty, selectedRow.unit_name) }}</dd>
              <dt>不合格数量</dt><dd>{{ qtyText(selectedRow.unqualified_qty, selectedRow.unit_name) }}</dd>
              <dt>质量待处理数量</dt><dd>{{ qtyText(selectedRow.remaining_qty, selectedRow.unit_name) }}</dd>
            </dl>
          </section>
        </div>
        <section v-if="canHandleSelected" class="handle-card">
          <h3>执行处理</h3>
          <el-alert class="defect-method-tip" :title="methodTip" type="info" :closable="false" show-icon />
          <el-form class="handling-fields" label-position="top" size="small" :disabled="submitting">
            <el-form-item label="瑕疵原因"><el-input v-model="handleForm.defect_reason" placeholder="如：尺寸偏差、外观划伤、少件" /></el-form-item>
            <el-form-item label="责任方">
              <el-select v-model="handleForm.responsible_party" class="full" placeholder="请选择责任方" :disabled="partyLoading" :loading="partyLoading">
                <el-option v-for="row in partyOptions" :key="row.code" :label="row.label" :value="row.label" :disabled="!row.enabled" />
              </el-select>
            </el-form-item>
            <el-form-item label="处理方式">
              <el-select v-model="handleForm.handling_method" class="full">
                <el-option label="退供应商" value="return_supplier" />
                <el-option label="换货" value="exchange" />
                <el-option label="让步接收" value="concession" />
                <el-option label="返修" value="repair" />
                <el-option label="报废" value="scrap" />
                <el-option label="待决定" value="pending" />
              </el-select>
            </el-form-item>
            <el-form-item :label="`处理数量（${selectedRow.unit_name || '基本单位'}）`"><el-input-number ref="handleQtyInput" v-model="handleForm.handling_qty" :min="0" :max="maxHandleQty" controls-position="right" @input="syncHandlingQty" @change="syncHandlingQty" /></el-form-item>
            <el-form-item label="瑕疵描述"><el-input v-model="handleForm.defect_description" type="textarea" :rows="3" /></el-form-item>
            <el-form-item label="处理备注"><el-input v-model="handleForm.remark" type="textarea" :rows="3" /></el-form-item>
          </el-form>
        </section>
        <section v-if="selectedRow.handlings && selectedRow.handlings.length" class="handle-card">
          <h3>{{ selectedRow.approvalOnly ? '待审批处置' : '处理记录' }}</h3>
          <div v-for="h in selectedRow.handlings" :key="h.id" class="history-line">
            <div class="history-title">
              <b>{{ methodText(h.handling_method) }} / {{ qtyText(h.handling_qty, selectedRow.unit_name) }}</b>
              <el-tag size="mini" :type="statusType(h)">{{ statusText(h) }}</el-tag>
            </div>
            <span>处理单：{{ h.handling_no || '--' }}&emsp;业务单：{{ h.business_doc_no || '--' }}</span>
            <small>当前环节：{{ stepText(h.current_step) }}</small>
            <small>原因：{{ h.defect_reason || '-' }}&emsp;责任方：{{ h.responsible_party_label || h.responsible_party || '-' }}</small>
            <small v-if="h.defect_description">瑕疵描述：{{ h.defect_description }}</small>
            <small v-if="h.remark">处理备注：{{ h.remark }}</small>
            <small v-if="h.result_description">处理结果：{{ h.result_description }}</small>
            <small>创建：{{ dateTime(h.created_at) }}<template v-if="h.completed_at">&emsp;完成：{{ dateTime(h.completed_at) }}</template></small>
            <div v-if="h.logs && h.logs.length" class="handling-logs">
              <div v-for="log in h.logs" :key="log.id"><i />{{ dateTime(log.created_at) }}&emsp;{{ log.operator_name || '系统' }}&emsp;{{ log.content || actionText(log.action) }}</div>
            </div>
            <div class="history-actions">
              <el-button v-if="h.approval.path" type="text" size="mini" :disabled="submitting" @click="openApproval(h)">{{ h.approval.pending ? '查看审核进度' : '查看审核记录' }}</el-button>
              <el-button v-if="h.business_doc_type === 'purchase_return' && $can('purchase_return.view')" type="text" size="mini" @click="openReturn(h.business_doc_no)">查看采购退货</el-button>
              <el-button v-if="h.exchange_order && $can('purchase.exchange.view')" type="text" size="mini" @click="$router.push(`/purchase/exchanges/${h.exchange_order.id}`)">查看采购换货单</el-button>
              <el-button v-if="replacementRoute(h)" type="text" size="mini" @click="$router.push(replacementRoute(h))">查看替换品到货单</el-button>
              <el-button v-for="action in handlingActions(h)" :key="action.value" type="text" size="mini" :disabled="submitting" @click="runHandlingAction(h, action)">{{ action.label }}</el-button>
            </div>
          </div>
        </section>
        <el-alert :title="selectedRow.is_stock_item_snapshot ? '除待决定外，已发起的处置会占用处理数量，取消后可重新处理。' : '非库存物料只处理验收和结算，不办理库存过账或补入库。'" type="warning" :closable="false" show-icon />
      </div>
      <div slot="footer" class="handle-footer">
        <el-button size="small" :disabled="submitting" @click="handleVisible=false">{{ canHandleSelected ? '取消' : '关闭' }}</el-button>
        <el-button v-if="canHandleSelected" size="small" type="success" :loading="submitting" :disabled="submitting" @click="saveHandle">执行处理</el-button>
      </div>
    </el-dialog>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { erpDateTime } from '../../../utils/dateTime'
import { safeUuid } from '@/utils/id'
import { purchaseScopes, purchaseScopeLabel, validPurchaseScope } from '@/utils/purchaseManagementScope.mjs'
import { actionDefectHandling, listDefectHandlings, saveDefectHandling } from '@/api/erp/purchase'
import { getInventoryDictionaries } from '@/api/erp/inventory'
import { canApproveDefect, purchaseApproval, purchaseReceiptRoute } from '@/utils/purchaseDocumentAccess'

const emptyQuery = () => ({
  management_scope: '', receipt_no: '', purchase_order_no: '', supplier_id: '', keyword: '',
  handling_no: '', handling_status: '', handling_method: '', dateRange: []
})

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.submitting) this.loadTarget()
  })],
  components: { PagedRecordSelect },
  name: 'PurchaseDefectList',
  data() {
    return {
      loading: false,
      compactTable: false,
      submitting: false,
      listRevision: 0,
      rows: [],
      suppliers: [],
      query: emptyQuery(),
      targetId: this.$route.query.handling_id || '',
      pagination: { page: 1, per_page: 10, total: 0 },
      handleVisible: false,
      selectedRow: {},
      partyLoading: false,
      qualityParties: [],
      handleForm: this.emptyHandleForm()
    }
  },
  computed: {
    partyOptions() {
      return this.qualityParties.filter(row => row.enabled || row.label === this.handleForm.responsible_party)
    },
    scopeOptions() { return purchaseScopes },
    defectRows() {
      return this.rows.map(row => {
        const latest = row.pending_approval || row.latest_handling || {}
        const approval = purchaseApproval(latest, this.$can)
        return {
          ...row,
          approval,
          directApproval: !!row.pending_approval && !approval.pending && canApproveDefect(this.$can),
          // 同一到货行可能同时有旧直批单和新审批任务，历史按钮按各自处置单判定。
          handlings: row.handlings.map(h => ({ ...h, approval: purchaseApproval(h, this.$can) })),
          current_step: latest.current_step,
          handling_method: latest.handling_method || 'pending',
          handling_status: latest.handling_status || 'pending',
          business_doc_no: latest.business_doc_no || '--'
        }
      })
    },
    maxHandleQty() {
      return Number(this.selectedRow.remaining_qty || 0)
    },
    canHandleSelected() {
      return !this.selectedRow.approvalOnly && this.canHandle(this.selectedRow)
    },
    methodTip() {
      if (!this.selectedRow.is_stock_item_snapshot) {
        const tip = {
          return_supplier: '退回供应商后按拒收处理。',
          exchange: '换货后验收替换品，不新增应付。',
          concession: '让步接收通过后转为合格，更新可结算金额。',
          repair: '返修复检合格后更新可结算金额。',
          scrap: '报废完成后按拒付处理。',
          pending: '待决定只记录原因，不占用处理数量。'
        }
        return '非库存物料无需库存过账。' + (tip[this.handleForm.handling_method] || '')
      }
      return ({
        return_supplier: '退供应商：立即生成正式采购退货单；未入库不合格品不伪造库存出入库流水。',
        exchange: '换货：生成正式采购换货单，逐步登记原货退回、供应商收货、补发物流、替换验收及序列号对应；替换品不新增应付。',
        concession: '让步接收：审批通过后处理数量转为合格数量；到货单未过账的随过账入库，合格部分已先过账的自动补入库。',
        repair: '返修：生成返修处理单并进入处理中，返修完成和复检通过后才能完成；合格部分已先过账的，返修合格数量自动补入库。',
        scrap: '报废：生成报废审批单并进入处理中，审批和损失确认完成前不会标记完成。',
        pending: '待决定：只记录原因和说明，不关闭待处理数量。'
      })[this.handleForm.handling_method] || ''
    }
  },
  created() {
    if (this.$route.query.receipt_no) this.query.receipt_no = this.$route.query.receipt_no
    if (this.$route.query.handling_status === 'pending_approval') this.query.handling_status = 'pending_approval'
    this.loadTarget()
  },
  mounted() {
    // 按实际内容宽度合并三列数量，让侧栏展开时的审核入口也留在固定操作列左侧。
    this.compactTable = this.$refs.tableCard.clientWidth < 990
    this.tableObserver = new ResizeObserver(([entry]) => {
      const width = entry.contentRect.width
      cancelAnimationFrame(this.resizeFrame)
      if (!width || this.compactTable === (width < 990)) return
      this.resizeFrame = requestAnimationFrame(() => { this.compactTable = width < 990 })
    })
    this.tableObserver.observe(this.$refs.tableCard)
  },
  beforeDestroy() {
    this.tableObserver?.disconnect()
    cancelAnimationFrame(this.resizeFrame)
  },
  methods: {
    openApproval(row) {
      if (this.submitting || !row.approval.path || !this.$can('approval.task.view')) return
      this.handleVisible = false
      this.$router.push(row.approval.path)
    },
    async loadTarget() {
      const rows = await this.load()
      if (!this.targetId || !rows || this._inactive || this._isDestroyed) return
      const row = rows.find(item => item.handlings.some(h => String(h.id) === String(this.targetId)))
      if (row) this.openHandle(row, !!row.pending_approval)
      else this.$message.warning('未找到对应处理单，请返回全部不合格品核对')
    },
    scopeLabel(scope) { return purchaseScopeLabel(scope) },
    replacementRoute(handling) {
      return purchaseReceiptRoute(handling.replacement_receipt || { id: handling.replacement_receipt_id }, this.$can)
    },
    async load() {
      if (!this.$can('purchase.quality.view')) return
      const revision = ++this.listRevision
      this.loading = true
      try {
        const res = await listDefectHandlings({
          page: this.pagination.page,
          per_page: this.pagination.per_page,
          management_scope: this.query.management_scope || undefined,
          receipt_no: this.query.receipt_no,
          purchase_order_no: this.query.purchase_order_no,
          supplier_id: this.query.supplier_id,
          keyword: this.query.keyword,
          handling_id: this.targetId || undefined,
          handling_no: this.query.handling_no,
          handling_status: this.query.handling_status,
          handling_method: this.query.handling_method,
          date_from: this.query.dateRange?.[0] || '',
          date_to: this.query.dateRange?.[1] || ''
        })
        if (revision !== this.listRevision) return
        // 审完本页最后一单时，待审批可能已缩到上一页。
        if (this.pagination.page > Number(res.data.last_page || 1)) {
          this.pagination.page = Number(res.data.last_page || 1)
          return this.load()
        }
        this.rows = res.data.data || []
        this.pagination.page = Number(res.data.current_page || 1)
        this.pagination.per_page = Number(res.data.per_page || this.pagination.per_page)
        this.pagination.total = Number(res.data.total || 0)
        return this.defectRows
      } catch (e) {
        if (revision !== this.listRevision) return
        this.$message.error(e.userMessage || '不合格品数据加载失败')
      } finally {
        if (revision === this.listRevision) this.loading = false
      }
    },
    search() {
      this.pagination.page = 1
      this.load()
    },
    resetQuery() {
      if (this.targetId || this.$route.query.handling_status) return this.$router.replace('/purchase/defects')
      this.query = emptyQuery()
      this.search()
    },
    handleSizeChange(size) {
      this.pagination.per_page = size
      this.pagination.page = 1
      this.load()
    },
    emptyHandleForm() {
      return { defect_reason: '', defect_description: '', responsible_party: '', handling_method: 'pending', handling_qty: 0, remark: '' }
    },
    canHandle(row) {
      return !this.targetId && row.can_handle && validPurchaseScope(row.management_scope) && this.$can('purchase.quality.handle') && Number(row.remaining_qty) > 0
    },
    async openHandle(row, approvalOnly = false) {
      if (this.submitting) return
      this.selectedRow = { ...row, approvalOnly }
      if (approvalOnly) this.selectedRow.handlings = row.handlings.filter(h => this.isApprovalStep(h))
      // 一次打开对应一次处置意图。超时或断网后重试沿用原键，另一次主动处置才换键。
      this.handleForm = this.canHandleSelected
        ? { ...this.emptyHandleForm(), client_command_id: safeUuid(), receipt_item_id: row.receipt_item_id, handling_qty: Number(row.remaining_qty || 0) }
        : this.emptyHandleForm()
      this.handleVisible = true
      if (!this.canHandleSelected) return
      const form = this.handleForm
      this.partyLoading = true
      this.qualityParties = []
      try {
        const { data } = await getInventoryDictionaries()
        if (form !== this.handleForm) return
        this.qualityParties = data.data.quality_responsible_parties
        if (!form.responsible_party) form.responsible_party = this.qualityParties.find(item => item.enabled && item.code === 'undetermined')?.label || ''
      } catch (error) {
        if (form === this.handleForm) this.$message.error(error.userMessage || '质检责任方加载失败，请重新打开处理单。')
      } finally {
        if (form === this.handleForm) this.partyLoading = false
      }
    },
    methodText(v) {
      return ({ pending: '待决定', return_supplier: '退供应商', exchange: '换货', concession: '让步接收', repair: '返修', scrap: '报废' })[v] || '-'
    },
    statusType(row) {
      if (['concession_rejected', 'scrap_rejected'].includes(row.current_step)) return 'danger'
      return ({ completed: 'success', cancelled: 'info' })[row.handling_status] || 'warning'
    },
    statusText(row) {
      if (this.isApprovalStep(row)) return row.approval.pending ? '审批中' : '待审批'
      if (['concession_rejected', 'scrap_rejected'].includes(row.current_step)) return this.stepText(row.current_step)
      return ({ pending: '待处理', processing: '处理中', completed: '已完成', cancelled: '已取消' })[row.handling_status] || '-'
    },
    stepText(v) {
      return ({
        pending_decision: '待决定', return_pending_approval: '退货单待审核', return_pending_outbound: '待退回供应商', return_completed: '已退回供应商',
        exchange_pending_original_return: '待退回原不合格品', exchange_pending_replacement_receipt: '等待替换品到货验收', exchange_completed: '换货完成',
        concession_pending_approval: '让步接收待审批', concession_completed: '让步接收完成', concession_rejected: '让步已驳回',
        repair_pending_start: '待开始返修', repair_in_progress: '返修中', repair_completed: '返修复检完成',
        scrap_pending_approval: '报废待审批', scrap_pending_confirmation: '待确认实物报废', scrap_completed: '报废完成', scrap_rejected: '报废已驳回'
      })[v] || v || '-'
    },
    actionText(v) {
      return ({
        create: '创建处理单', create_return: '生成采购退货单', approve_concession: '批准让步接收', reject_concession: '驳回让步接收',
        start_repair: '开始返修', complete_repair: '返修完成', approve_scrap: '批准报废', reject_scrap: '驳回报废',
        confirm_scrap: '确认实物报废', confirm_exchange_return: '确认原件已退回', complete_exchange: '确认换货完成'
      })[v] || v || '-'
    },
    dateTime(value) {
      return value ? erpDateTime(value, 19) : '--'
    },
    isApprovalStep(h) {
      return h.handling_status === 'processing' && ['concession_pending_approval', 'scrap_pending_approval'].includes(h.current_step)
    },
    handlingActions(h) {
      // 历史处置已占用数量，剩余为零时仍可推进原处理单，不能沿用新增处置的余量判断。
      if (h.handling_status !== 'processing' || h.approval.pending) return []
      if (this.isApprovalStep(h) ? !canApproveDefect(this.$can) : !this.$can('purchase.quality.handle')) return []
      const map = {
        concession_pending_approval: [{ value: 'approve_concession', label: '审批让步接收', needsResult: true }],
        repair_pending_start: [{ value: 'start_repair', label: '开始返修' }],
        repair_in_progress: [{ value: 'complete_repair', label: '完成返修并复检', needsResult: true }],
        scrap_pending_approval: [{ value: 'approve_scrap', label: '审批报废' }],
        scrap_pending_confirmation: [{ value: 'confirm_scrap', label: '确认实物已报废', needsResult: true }],
        exchange_pending_original_return: [],
        exchange_pending_replacement_receipt: []
      }
      return map[h.current_step] || []
    },
    async runHandlingAction(handling, action) {
      if (this.submitting || !this.handlingActions(handling).some(item => item.value === action.value)) return
      this.submitting = true
      let fresh
      try {
        let result = ''
        if (action.needsResult) {
          const response = await this.$prompt(`请输入“${action.label}”的执行结果和复检/处置结论`, '业务确认', { confirmButtonText: action.label, cancelButtonText: '取消', inputType: 'textarea', inputValidator: value => String(value || '').trim() ? true : '处理结果不能为空' })
          result = response.value
        } else {
          await this.$confirm(`确认执行“${action.label}”？系统将记录操作人、时间和状态变化。`, '业务确认', { type: 'warning', confirmButtonText: action.label })
        }
        if (!this.handlingActions(handling).some(item => item.value === action.value)) return
        await actionDefectHandling(handling.id, { action: action.value, result_description: result })
        this.$message.success(`${action.label}已完成`)
        const rows = await this.load()
        fresh = rows?.find(row => String(row.id) === String(this.selectedRow.id))
        if (this.selectedRow.approvalOnly && !fresh?.pending_approval && !this.targetId) fresh = null
        if (!fresh) this.handleVisible = false
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || `${action.label}失败`)
      } finally {
        this.submitting = false
      }
      if (fresh) this.openHandle(fresh, this.selectedRow.approvalOnly && !!fresh.pending_approval)
    },
    qtyText(value, unit) {
      return `${Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 })} ${unit || ''}`.trim()
    },
    syncHandlingQty(value) {
      this.handleForm.handling_qty = Number(value || 0)
    },
    async openReturn(number) {
      this.handleVisible = false
      await this.$nextTick()
      if (!this._inactive && !this._isDestroyed) {
        return this.$router.push({ path: '/purchase/returns', query: number ? { return_no: number } : {} })
      }
    },
    async saveHandle() {
      if (this.submitting || !this.selectedRow.id || !this.$can('purchase.quality.handle')) return
      if (!validPurchaseScope(this.selectedRow.management_scope)) return this.$message.warning('来源到货单管理类型未明确，请拆分或纠正后再处理')
      if (!this.canHandleSelected) return
      const visibleInput = this.$refs.handleQtyInput && this.$refs.handleQtyInput.$el && this.$refs.handleQtyInput.$el.querySelector('input')
      this.handleForm.handling_qty = Number(visibleInput ? visibleInput.value : this.handleForm.handling_qty || 0)
      if (!this.handleForm.defect_reason) return this.$message.warning('请输入处理原因')
      if (!this.handleForm.responsible_party) return this.$message.warning('请输入责任方')
      if (Number(this.handleForm.handling_qty || 0) <= 0) return this.$message.warning('请输入处理数量')
      if (this.handleForm.handling_qty > this.maxHandleQty) return this.$message.warning('处理数量不能超过剩余待处理数量')
      if (Number(this.handleForm.handling_qty.toFixed(4)) !== this.handleForm.handling_qty) return this.$message.warning('处理数量最多支持 4 位小数')
      this.submitting = true
      try {
        const res = await saveDefectHandling({ ...this.handleForm })
        const handling = (res && res.data && res.data.data) || {}
        this.handleVisible = false
        // 按真实提交结果提示下一步，避免无需审核时仍引导用户重复找审核入口。
        if (handling.business_doc_type === 'purchase_return' && handling.business_doc_no && this.$can('purchase_return.view')) {
          const nextStep = handling.purchase_return_status === 'pending_outbound' ? '已通过，待确认退回供应商。' : '已提交审核，审核通过后确认退回供应商。'
          this.$confirm(`已生成采购退货单 ${handling.business_doc_no}，${nextStep}`, '处理已执行', { type: 'success', confirmButtonText: '去处理退货单', cancelButtonText: '留在本页' })
            .then(() => this.openReturn(handling.business_doc_no))
            .catch(() => {})
        } else if (this.isApprovalStep(handling)) {
          const result = handling.approval_task ? '已提交审批中心审核' : '已创建，待审批'
          this.$message.success(`${handling.business_doc_no || handling.handling_no} ${result}`)
        } else {
          this.$message.success(handling.business_doc_no ? `处理已执行，已生成单据 ${handling.business_doc_no}` : '处理已执行')
        }
        this.pagination.page = 1
        await this.load()
      } catch (e) {
        this.$message.error(e.userMessage || '保存处理失败')
      } finally {
        this.submitting = false
      }
    }
  }
}
</script>

<style scoped>
.defect-page,
.defect-page * {
  box-sizing: border-box;
}
.defect-page {
  container-type: inline-size;
  position: relative;
  width: 100%;
  min-width: 0;
  min-height: calc(100vh - 52px);
  padding: 16px 18px;
  background: #f7f8f9;
}
.defect-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  min-height: 64px;
  gap: 10px;
  padding-bottom: 10px;
}
.defect-head > div {
  min-width: 0;
}
.defect-head h1 {
  margin: 0;
  font-size: 17px;
}
.defect-head h1 em {
  margin-left: 7px;
  color: #6c7882;
  font-style: normal;
  font-size: 12px;
  font-weight: 400;
}
.defect-head p {
  margin: 4px 0 0;
  color: #77828c;
  font-size: 10px;
}
.defect-head > div:last-child {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.defect-head .el-button + .el-button,
.defect-filter .el-button + .el-button {
  margin-left: 0;
}
.defect-filter {
  min-height: 58px;
  margin-bottom: 12px;
  padding: 10px 12px;
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  background: #fff;
  border: 1px solid #dfe5e9;
  border-radius: 4px;
}
.defect-filter > * {
  min-width: 0;
  max-width: 100%;
}
.filter-fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.25fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1fr);
}
.filter-fields > * {
  width: 100%;
}
.filter-actions {
  display: flex;
  gap: 10px;
}
@container (max-width: 1010px) {
  .filter-fields {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .filter-actions {
    grid-column: 1 / -1;
    justify-content: flex-end;
  }
}
@container (max-width: 690px) {
  .filter-fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .filter-fields .el-date-editor {
    grid-column: 1 / -1;
  }
}
@container (max-width: 440px) {
  .filter-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
.defect-filter ::v-deep .el-range-separator {
  flex: 0 0 24px;
  padding: 0;
}
.defect-table-card {
  min-width: 0;
  background: #fff;
  border: 1px solid #dfe5e9;
  border-radius: 4px;
  overflow: hidden;
}
.defect-table-card ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
}
.defect-table-card ::v-deep .cell {
  padding: 0 6px;
  overflow-wrap: anywhere;
}
.defect-table-card ::v-deep .compact .cell {
  padding-inline: 4px;
}
.defect-table-card .compact .item-code {
  font-size: 11px;
}
.defect-table-card ::v-deep .compact .el-button + .el-button {
  margin-left: 4px;
}
.secondary {
  color: #64748b;
}
.defect-page ::v-deep .el-button--text:not(.is-disabled),
.defect-handle ::v-deep .el-button--text:not(.is-disabled) {
  color: #008b4b;
}
.defect-tip {
  width: auto;
  margin: 10px;
}
.defect-pager {
  min-height: 46px;
  padding: 0 12px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  color: #69747d;
  border-top: 1px solid #edf0f2;
}
.defect-pager ::v-deep .el-pagination {
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  row-gap: 6px;
}
.defect-method-tip {
  margin-bottom: 10px;
}
.history-line {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 3px;
  padding: 8px 0;
  border-bottom: 1px solid #eef2f5;
  overflow-wrap: anywhere;
}
.history-line:last-child {
  border-bottom: 0;
}
.history-line > span {
  color: #66717c;
}
.history-line small {
  color: #8a96a3;
}
.defect-handle ::v-deep .el-dialog {
  max-height: min(85vh, calc(100vh - 48px));
  border-radius: 8px;
}
.defect-handle ::v-deep .el-dialog__header {
  border-bottom: 1px solid #e2e7eb;
}
.defect-handle ::v-deep .el-dialog__body {
  min-height: 0;
  padding: 10px 12px;
  overflow-y: auto;
  overscroll-behavior: contain;
}
.handle-summary,
.handling-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 12px;
  min-width: 0;
}
.handling-fields .el-form-item {
  min-width: 0;
  margin-bottom: 10px;
}
.handling-fields ::v-deep .el-form-item__label {
  line-height: 22px;
  padding-bottom: 4px;
}
@media (max-width: 780px) {
  .handle-summary,
  .handling-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
.handle-card {
  min-width: 0;
  margin-bottom: 8px;
  padding: 12px;
  border: 1px solid #e1e7eb;
  border-radius: 4px;
}
.handle-card h3 {
  margin: 0 0 10px;
  font-size: 12px;
}
.handle-card dl {
  display: grid;
  grid-template-columns: 104px minmax(0, 1fr);
  gap: 9px 10px;
  margin: 0;
}
.handle-card dt {
  color: #76818b;
}
.handle-card dd {
  min-width: 0;
  margin: 0;
  color: #2d3842;
  overflow-wrap: anywhere;
}
.full,
.handle-card .el-input,
.handle-card .el-select,
.handle-card .el-input-number {
  width: 100%;
  max-width: 100%;
}
.handle-card ::v-deep .el-input__inner {
  width: 100%;
  padding-right: 30px;
}
.handle-card ::v-deep .el-input-number .el-input__inner {
  padding-left: 10px;
  padding-right: 42px;
  text-align: left;
}
.handle-card ::v-deep textarea {
  width: 100%;
  box-sizing: border-box;
}
.defect-handle ::v-deep .el-dialog__footer {
  padding: 12px;
  border-top: 1px solid #e2e7eb;
}
.handle-footer {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
}
.handle-footer .el-button {
  margin-left: 0;
  flex: 1;
}
.history-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}
.handling-logs {
  margin-top: 3px;
  padding: 7px 8px;
  background: #f7f9fa;
  border-radius: 3px;
  color: #687680;
  font-size: 11px;
}
.handling-logs div {
  padding: 3px 0;
}
.handling-logs i {
  display: inline-block;
  width: 5px;
  height: 5px;
  margin-right: 6px;
  border-radius: 50%;
  background: #13a063;
  vertical-align: middle;
}
.history-actions {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
}
</style>
