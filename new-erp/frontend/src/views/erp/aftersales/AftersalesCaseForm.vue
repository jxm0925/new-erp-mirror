<template>
  <el-dialog :visible.sync="visible" :title="dialogTitle" class="case-form-dialog" width="min(1200px, calc(100vw - 48px))" top="4vh" :close-on-click-modal="false" append-to-body>
    <div v-if="errors.length" class="as-errors">
      <div class="as-errors-title">请修正以下问题后再保存：</div>
      <table><tr v-for="(e, i) in errors" :key="i"><td class="as-err-pos">{{ e.field }}</td><td>{{ e.msg }}</td></tr></table>
    </div>
    <div :key="formKey" class="as-grid">
      <div class="fi"><label>售后单号</label><span class="inp v mono">{{ editing ? editing.case_no : reservationNumber || '…' }}</span><small v-if="!editing">保存时正式占用</small></div>
      <div v-if="!order && !editing" class="fi"><label>原订单<b>*</b></label>
        <paged-record-select v-model="form.sales_order_id" :request="listAftersalesOrderSources" :selected-rows.sync="orderRows" :label="orderLabel" :columns="orderCols" title="选择原订单" placeholder="请选择已发货订单" :clearable="false" />
      </div>
      <div class="fi"><label>客户</label><span class="inp v">{{ customerLabel }}</span><small>取自原订单，不可改</small></div>
      <div class="fi"><label>负责人<b>*</b></label>
        <paged-record-select v-model="form.owner_legacy_id" :request="listUsers" :selected-rows.sync="ownerRows" :label="ownerLabel" :columns="ownerCols" :params="{ scope: 'sales', status: 'normal' }" title="选择负责人" placeholder="请选择负责人" />
      </div>
      <div class="fi">
        <label>问题类型<b>*</b></label>
        <el-select v-model="form.issue_type" size="small" filterable>
          <el-option v-for="t in issueTypeOptions" :key="t.code" :label="t.label" :value="t.code" :disabled="!t.enabled" />
        </el-select>
      </div>
      <div class="fi">
        <label>保修判断<b>*</b></label>
        <el-select v-model="form.warranty_status" size="small">
          <el-option v-for="t in warrantyStatusOptions" :key="t.code" :label="t.label" :value="t.code" :disabled="!t.enabled" />
        </el-select>
        <small>仅记录，本期不收费</small>
      </div>
      <div class="fi">
        <label>责任方</label>
        <el-select v-model="form.responsibility" size="small" clearable placeholder="选填">
          <el-option v-for="t in responsibilityOptions" :key="t.code" :label="t.label" :value="t.code" :disabled="!t.enabled" />
        </el-select>
      </div>
      <div class="fi">
        <label>客户反馈时间<b>*</b></label>
        <el-date-picker v-model="form.reported_at" size="small" type="datetime" format="yyyy-MM-dd HH:mm"
          value-format="yyyy-MM-dd HH:mm" placeholder="选择反馈时间" :picker-options="reportedAtPickerOptions" style="width:100%" />
      </div>
      <div class="fi full"><label>问题描述<b>*</b></label><el-input v-model="form.description" type="textarea" :rows="3" maxlength="2000" show-word-limit /></div>
      <div class="fi full"><label>问题附件</label>
        <el-upload v-if="canSave" action="" :disabled="saving || !attachmentAccept" :show-file-list="false" :http-request="uploadFile" :before-upload="checkAftersalesFile" :accept="attachmentAccept" multiple>
          <el-button size="mini" icon="el-icon-upload" :disabled="saving || !attachmentAccept" :loading="uploading > 0">上传</el-button>
          <small slot="tip" class="attachment-hint" :title="attachmentAccept">{{ attachmentHint }}</small>
        </el-upload>
        <div v-if="attachments.length" class="media-row" style="margin-top:6px">
          <div v-for="a in attachments" :key="a.id" class="media-item">
            <aftersales-attachment-media :attachment="a" />
            <i v-if="canSave" class="el-icon-close media-del" @click="removeAttachment(a)" />
          </div>
        </div>
      </div>
    </div>

    <div v-if="canEnterAction" class="as-sec" style="margin-bottom:12px">
      <div class="as-sec-h">处理方式<span class="r"><small>可先只登记问题，受理后再定处理方式</small></span></div>
      <div class="chips">
        <div class="chip" :class="{ on: form.action_type === 'refund' }" @click="form.action_type = 'refund'"><b>退货退款</b><span>客户退回，冲减应收</span></div>
        <div class="chip" :class="{ on: form.action_type === 'exchange' }" @click="form.action_type = 'exchange'"><b>换货</b><span>退回旧件 + 补发新件</span></div>
        <div class="chip" :class="{ on: form.action_type === 'reship' }" @click="form.action_type = 'reship'"><b>补发</b><span>只发配件或整机</span></div>
        <div class="chip" :class="{ on: form.action_type === 'record' }" @click="form.action_type = 'record'"><b>仅记录</b><span>电话指导 / 上门，不动库存</span></div>
        <div v-if="canViewAmount" class="chip" :class="{ on: form.action_type === 'compensation' }" @click="form.action_type = 'compensation'"><b>赔付记录</b><span>直接付给客户，只做记录</span></div>
        <div class="chip" :class="{ on: form.action_type === 'undecided' }" @click="form.action_type = 'undecided'"><b>暂不确定</b><span>受理后再选</span></div>
      </div>
    </div>

    <div v-if="itemsLocked" class="as-sec">
      <div class="as-sec-h">涉及商品<small>已有处理记录，商品明细只读</small></div>
      <el-table :data="editing.items" border size="mini">
        <el-table-column label="商品 / SKU" min-width="180"><template slot-scope="{ row }">
          {{ row.product_name || row.item_name }}<span v-if="row.sku_name" class="muted"> / {{ row.sku_name }}</span>
        </template></el-table-column>
        <el-table-column prop="serial_no" label="序列号" min-width="160" />
        <el-table-column label="数量" width="100" align="right"><template slot-scope="{ row }">{{ +row.qty }}</template></el-table-column>
        <el-table-column prop="remark" label="备注" min-width="150" />
      </el-table>
    </div>
    <div v-else class="as-sec">
      <div class="as-sec-h">涉及商品<span class="r"><small>从本订单已发货商品中选择；有序列号的逐台勾选</small></span></div>
      <el-table class="eligible-table" :data="eligibleRows" border size="mini" v-loading="loadingEligible">
        <el-table-column width="40"><template slot-scope="{ row }"><el-checkbox :value="row.checked" :disabled="!row.checked && row.available_qty <= 0" @change="v => toggleLine(row, v)" /></template></el-table-column>
        <el-table-column label="行号 / 商品规格" min-width="152">
          <template slot-scope="{ row }">
            <b>{{ row.line_no }} · {{ row.product_name || row.item_name }}</b>
            <div v-if="row.sku_name" class="muted">{{ row.sku_name }}</div>
          </template>
        </el-table-column>
        <el-table-column label="发货情况" min-width="98" align="right">
          <template slot-scope="{ row }">
            <div>已发货 {{ row.shipped_qty }}</div>
            <div>已补发 {{ row.reshipped_qty }}</div>
            <div>退货占用 {{ row.returned_qty }}</div>
          </template>
        </el-table-column>
        <el-table-column label="售后情况" min-width="110" align="right">
          <template slot-scope="{ row }">
            <div>售后中 {{ row.in_aftersales_qty }}</div>
            <div>已完成售后 {{ row.completed_aftersales_qty }}</div>
            <b>可售后 {{ row.available_qty }}</b>
          </template>
        </el-table-column>
        <el-table-column label="序列号" min-width="182"><template slot-scope="{ row }">
          <template v-if="row.serial_tracked">
            <div v-for="s in row.serials" :key="s.inventory_serial_id" class="ser-row">
              <el-checkbox v-model="s.checked" :disabled="!row.checked || (!s.checked && (s.unavailable || s.in_case || s.completed_case))">{{ s.serial_no }}</el-checkbox>
              <el-tag v-if="s.unavailable" size="mini" type="warning">已不可选</el-tag>
              <el-tag v-else-if="s.in_case" size="mini" type="warning">售后中</el-tag>
              <el-tag v-else-if="s.completed_case" size="mini" type="info">已完成售后</el-tag>
            </div>
          </template>
          <span v-else class="muted">不管理序列号</span>
        </template></el-table-column>
        <el-table-column label="本次数量" width="90" align="right"><template slot-scope="{ row }">
          <!-- Element UI 2 只在挂载时设置内部输入框的 aria-disabled，切换勾选时同步重建。 -->
          <el-input-number v-if="!row.serial_tracked" :key="`${row.sales_order_line_id}-${row.checked}`"
            v-model="row.qty" size="mini" :min="0" :max="Math.max(row.available_qty, row.originalQty)"
            :disabled="!row.checked" :controls="false" style="width:100%" />
          <span v-else>{{ selectedSerials(row).length }}</span>
        </template></el-table-column>
        <el-table-column label="备注" min-width="128"><template slot-scope="{ row }">
          <template v-if="editing && row.serial_tracked">
            <div v-for="s in selectedSerials(row)" :key="s.inventory_serial_id" class="serial-note">
              <small v-if="row.serials.length > 1" class="mono">{{ s.serial_no }}</small>
              <el-input v-model="s.remark" size="mini" placeholder="选填" maxlength="200" />
            </div>
          </template>
          <el-input v-else v-model="row.remark" size="mini" placeholder="选填" maxlength="200" :disabled="!row.checked" />
        </template></el-table-column>
      </el-table>
      <div v-if="!loadingEligible && orderSelected && !eligibleRows.length" class="empty-hint">该订单暂无已发货的可售后商品。</div>
      <div v-if="!orderSelected" class="empty-hint">请先选择原订单。</div>
    </div>

    <div slot="footer" class="as-foot">
      <span class="muted">已选 {{ selectedCount }} 件商品 · {{ serialCount }} 台设备</span>
      <div>
        <el-button size="small" @click="visible = false">取消</el-button>
        <el-button v-if="canSave" size="small" :type="editing ? 'success' : 'default'" :loading="saving" :disabled="loadingEligible || uploading > 0" @click="save(false)">{{ editing ? '保存修改' : '保存待受理' }}</el-button>
        <el-button v-if="canAccept" size="small" type="success" :loading="saving" :disabled="loadingEligible || uploading > 0" @click="save(true)">保存并受理</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import AftersalesAttachmentMedia from './AftersalesAttachmentMedia.vue'
import aftersalesRulesMixin, { aftersalesUploads } from '@/components/sales/aftersalesRulesMixin'
import { listUsers } from '@/api/erp/rbac'
import { listAftersalesOrderSources, createAftersalesCase, updateAftersalesCase, getAftersalesEligible, uploadAftersalesAttachment, deleteAftersalesAttachment, problemAttachments } from '@/api/erp/aftersales'
import { reserveForCreatePage, clearCreatePageReservation } from '@/utils/documentNumberReservation'
import { erpDateTime } from '@/utils/dateTime'

export default {
  name: 'AftersalesCaseForm',
  mixins: [aftersalesRulesMixin, aftersalesUploads],
  components: { PagedRecordSelect, AftersalesAttachmentMedia },
  props: { order: { type: Object, default: null } },
  data() {
    return {
      visible: false, saving: false, loadingEligible: false, editing: null, uploading: 0,
      formKey: 0, openSerial: 0,
      reportedAtPickerOptions: { disabledDate: date => date.getTime() > Date.now() },
      reservation: null, reservationNumber: '', errors: [],
      attachments: [], draftToken: '',
      eligibleRows: [], orderRows: [], ownerRows: [], eligibleRequest: 0, originalItems: '',
      form: this.blankForm(),
      listAftersalesOrderSources, listUsers,
      orderCols: [{ prop: 'sales_order_no', label: '订单号' }, { prop: 'customer_name', label: '客户' }],
      ownerCols: [{ prop: 'username', label: '账号' }, { prop: 'nickname', label: '姓名' }]
    }
  },
  computed: {
    issueTypeOptions() { return this.aftersalesOptions('issue_type', this.editing?.issue_type) },
    warrantyStatusOptions() { return this.aftersalesOptions('warranty_status', this.editing?.warranty_status) },
    responsibilityOptions() { return this.aftersalesOptions('responsibility', this.editing?.responsibility) },
    currentOrder() {
      return this.order || this.orderRows.find(row => String(row.id) === String(this.form.sales_order_id))
    },
    dialogTitle() {
      const no = this.currentOrder ? ` · ${this.currentOrder.sales_order_no}` : ''
      return `${this.editing ? '编辑售后单' : '新建售后单'}${no}`
    },
    orderSelected() { return this.order || this.form.sales_order_id },
    customerLabel() {
      const o = this.currentOrder
      return o ? `${o.customer_name || ''}${o.customer_phone ? ' · ' + o.customer_phone : ''}` : '—'
    },
    canSave() { return this.$can('aftersales.create') && (!this.editing || this.editing.can_edit) },
    canAccept() { return !this.editing && this.canSave && this.$can('aftersales.handle') },
    canEnterAction() { return this.canAccept && this.$can('aftersales.view') },
    canViewAmount() { return this.$can(['sales_order.amount.view', 'finance.view']) },
    itemsLocked() { return this.editing && (this.editing.actions || []).some(action => action.status !== 'cancelled') },
    selectedRows() { return this.eligibleRows.filter(r => r.checked) },
    selectedCount() {
      return this.itemsLocked ? new Set(this.editing.items.map(item => item.sales_order_line_id)).size : this.selectedRows.length
    },
    serialCount() {
      if (this.itemsLocked) return this.editing.items.filter(item => item.inventory_serial_id).length
      return this.selectedRows.reduce((n, r) => n + this.selectedSerials(r).length, 0)
    }
  },
  methods: {
    // PagedRecordSelect 的 label 必须是函数（逐行渲染），传字符串会让选择弹窗渲染报错、无法确认和关闭。
    orderLabel(o) { return o ? `${o.sales_order_no} · ${o.customer_name || ''}` : '' },
    ownerLabel(u) { return u ? (u.nickname || u.username || u.name || String(u.id)) : '' },
    blankForm() {
      return { sales_order_id: null, owner_legacy_id: null, issue_type: '', warranty_status: 'pending_inspection', responsibility: null, reported_at: '', description: '', action_type: 'undecided' }
    },
    currentUser() {
      try { return JSON.parse(localStorage.getItem('erp_user') || '{}') } catch { return {} }
    },
    // 负责人候选来自业务员档案；当前登录人或原负责人可能不在档案里，先放进已选行，避免回显时报“已选记录不可用”。
    presetOwner(caseRow) {
      const u = this.currentUser()
      const id = caseRow ? caseRow.owner_legacy_id : u.legacy_id
      if (!id) return
      this.ownerRows = [{ id, nickname: caseRow ? caseRow.owner_name : (u.nickname || u.username) }]
      this.form.owner_legacy_id = id
    },
    async uploadFile({ file }) {
      if (!this.canSave || this.saving) return
      const form = this.form
      this.uploading++
      try {
        const { data } = await uploadAftersalesAttachment(file, {
          case_id: this.editing ? this.editing.id : null,
          draft_token: this.editing ? null : this.draftToken
        })
        if (form === this.form) this.attachments.push(data.data)
      } catch (e) { this.$message.error(e.response?.data?.message || '上传失败') } finally {
        if (form === this.form) this.uploading--
      }
    },
    async removeAttachment(a) {
      if (!this.canSave || !this.attachments.includes(a)) return
      try { await deleteAftersalesAttachment(a.id); this.attachments = this.attachments.filter(x => x.id !== a.id) }
      catch (e) { this.$message.error(e.response?.data?.message || '删除失败') }
    },
    async open(caseRow = null) {
      if (this.visible || this.saving || !this.$can('aftersales.create') || (caseRow && !caseRow.can_edit)) return
      // 连点新建或快速重新打开时，旧请求不能重置已开始填写的表单或带回旧的预占单号。
      const serial = ++this.openSerial
      if (!await this.refreshAftersalesRules() || serial !== this.openSerial || this.visible) return
      this.formKey++
      this.eligibleRequest++
      this.loadingEligible = false
      this.eligibleRows = []
      this.originalItems = ''
      this.editing = caseRow
      this.uploading = 0
      this.reservation = null
      this.reservationNumber = ''
      this.form = caseRow
        ? {
          sales_order_id: caseRow.sales_order_id, owner_legacy_id: caseRow.owner_legacy_id,
          issue_type: caseRow.issue_type, warranty_status: caseRow.warranty_status, responsibility: caseRow.responsibility,
          reported_at: erpDateTime(caseRow.reported_at, 16), description: caseRow.description
        }
        : { ...this.blankForm(), issue_type: this.issueTypeOptions[0]?.code || '', reported_at: erpDateTime(new Date().toISOString(), 16) }
      this.errors = []; this.orderRows = []; this.ownerRows = []
      this.attachments = problemAttachments(caseRow?.attachments)
      this.draftToken = caseRow ? '' : `as-draft-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`
      this.presetOwner(caseRow)
      this.visible = true
      const form = this.form
      if (!caseRow) await this.reserve(serial)
      // 已处理商品可能已被退回，不再出现在可选列表里，直接以本单明细只读展示。
      if (this.visible && form === this.form && (caseRow || this.order) && !this.itemsLocked) this.loadEligible()
    },
    async reserve(serial) {
      try {
        const reservation = await reserveForCreatePage('aftersales_case', `/sales/aftersales/${this.order ? this.order.id : 'create'}`)
        if (serial !== this.openSerial || !this.visible) return
        this.reservation = reservation
        this.reservationNumber = reservation.number || reservation.document_no || ''
      } catch (e) {
        if (serial === this.openSerial && this.visible) this.$message.error(e.userMessage || '售后单号预生成失败')
      }
    },
    async loadEligible() {
      const request = ++this.eligibleRequest
      this.eligibleRows = []
      this.loadingEligible = true
      try {
        const orderId = this.form.sales_order_id || this.order.id
        const { data } = await getAftersalesEligible(orderId, this.editing ? { exclude_case_id: this.editing.id } : {})
        if (request !== this.eligibleRequest || !this.visible) return
        this.eligibleRows = this.restoreItems(data.data || [], this.editing?.items || [])
        this.originalItems = JSON.stringify(this.buildItems())
      } catch (e) {
        if (request === this.eligibleRequest && this.visible) this.$message.error(e.response?.data?.message || '加载可售后商品失败')
      } finally {
        if (request === this.eligibleRequest) this.loadingEligible = false
      }
    },
    restoreItems(candidates, items) {
      // 一行商品可对应多台设备，按订单行和实物 ID 回填，不能用 SKU 或数组下标匹配。
      const rows = new Map()
      const serials = new Map()
      for (const candidate of candidates) {
        const row = {
          ...candidate, checked: false, qty: 0, originalQty: 0, remark: '',
          serials: (candidate.serials || []).map(s => ({ ...s, checked: false, remark: '' }))
        }
        rows.set(row.sales_order_line_id, row)
        for (const serial of row.serials) serials.set(`${row.sales_order_line_id}:${serial.inventory_serial_id}`, serial)
      }
      for (const item of items) {
        const lineId = item.sales_order_line_id
        // 资格变化时也不能静默丢掉原行，允许取消勾选，保存改动仍由后端复核。
        if (!rows.has(lineId)) rows.set(lineId, { ...item, available_qty: 0, serials: [], qty: 0, originalQty: 0 })
        const row = rows.get(lineId)
        row.checked = true
        row.serial_tracked = !!item.inventory_serial_id
        if (row.serial_tracked) {
          let serial = serials.get(`${lineId}:${item.inventory_serial_id}`)
          if (!serial) {
            serial = { inventory_serial_id: item.inventory_serial_id, serial_no: item.serial_no, unavailable: true }
            row.serials.push(serial)
          }
          serial.checked = true
          serial.remark = item.remark || ''
        } else {
          row.originalQty = Number(item.qty)
          row.qty = row.originalQty
          row.remark = item.remark || ''
        }
      }
      return Array.from(rows.values())
    },
    selectedSerials(row) { return (row.serials || []).filter(s => s.checked) },
    toggleLine(row, v) {
      row.checked = v
      if (!v) {
        row.serials.forEach(s => { s.checked = false })
        row.qty = 0
      } else if (!row.serial_tracked) {
        row.qty = Math.min(row.originalQty || 1, row.available_qty)
      }
    },
    buildItems() {
      const items = []
      for (const row of this.selectedRows) {
        if (row.serial_tracked) {
          for (const s of this.selectedSerials(row)) {
            const remark = this.editing ? s.remark : row.remark
            items.push({ sales_order_line_id: row.sales_order_line_id, qty: 1, inventory_serial_id: s.inventory_serial_id, serial_no: s.serial_no, remark: remark || null })
          }
        } else if (row.qty > 0) {
          items.push({ sales_order_line_id: row.sales_order_line_id, qty: row.qty, inventory_serial_id: null, serial_no: null, remark: row.remark || null })
        }
      }
      return items
    },
    mapErrors(err) {
      const messages = err.response?.data?.errors
      if (!messages) { this.$message.error(err.response?.data?.message || '保存失败'); return }
      this.errors = Object.entries(messages).flatMap(([field, msgs]) => (Array.isArray(msgs) ? msgs : [msgs]).map(msg => ({ field: this.fieldLabel(field), msg })))
    },
    fieldLabel(f) {
      const first = String(f).split('.')[0]
      return ({ items: '涉及商品', description: '问题描述', reported_at: '反馈时间', issue_type: '问题类型', warranty_status: '保修判断', responsibility: '责任方', sales_order_id: '原订单', owner_legacy_id: '负责人' })[first] || first
    },
    async save(accept) {
      if (!this.canSave || (accept && !this.canAccept) || this.saving || this.loadingEligible || this.uploading) return
      this.errors = []
      if (!this.form.reported_at || this.form.reported_at > erpDateTime(new Date().toISOString(), 16)) {
        this.errors = [{ field: '客户反馈时间', msg: this.form.reported_at ? '客户反馈时间不得晚于当前时间。' : '请选择客户反馈时间。' }]
        return
      }
      if (!this.orderSelected) { this.errors = [{ field: '原订单', msg: '请选择原订单' }]; return }
      if (!this.form.owner_legacy_id && (!this.editing || this.editing.owner_legacy_id)) {
        this.errors = [{ field: '负责人', msg: '请选择负责人' }]
        return
      }
      const payload = {}
      for (const field of ['owner_legacy_id', 'issue_type', 'warranty_status', 'description']) {
        if (!this.editing || this.form[field] !== this.editing[field]) payload[field] = this.form[field]
      }
      if (!this.editing || this.form.reported_at !== erpDateTime(this.editing.reported_at, 16)) {
        payload.reported_at = this.form.reported_at ? this.form.reported_at.replace('T', ' ').slice(0, 16) + ':00' : null
      }
      if (this.editing) {
        if (this.form.responsibility !== this.editing.responsibility) payload.responsibility = this.form.responsibility || null
      } else {
        if (this.form.responsibility) payload.responsibility = this.form.responsibility
        payload.sales_order_id = this.order ? this.order.id : this.form.sales_order_id
        payload.attachment_draft_token = this.draftToken
        if (accept) payload.accept = true
        if (this.reservation) {
          payload.reservation_token = this.reservation.reservation_token
          payload.creation_session_id = this.reservation.creation_session_id
        }
      }
      // 后端用 items 是否存在区分表头编辑与明细替换，未改商品时保留原行及其引用。
      if (!this.itemsLocked) {
        const incomplete = this.selectedRows.find(row => row.serial_tracked ? !this.selectedSerials(row).length : !(row.qty > 0))
        if (incomplete) {
          const message = incomplete.serial_tracked ? '请勾选序列号' : '请填写大于 0 的本次数量'
          this.errors = [{ field: '涉及商品', msg: `${incomplete.item_name || incomplete.product_name}：${message}` }]
          return
        }
        const items = this.buildItems()
        if (!items.length) { this.errors = [{ field: '涉及商品', msg: '请至少选择一件商品' }]; return }
        if (!this.editing || JSON.stringify(items) !== this.originalItems) payload.items = items
      }
      this.saving = true
      try {
        const res = this.editing
          ? await updateAftersalesCase(this.editing.id, payload)
          : await createAftersalesCase(payload)
        if (this.reservation) clearCreatePageReservation(this.reservation)
        this.$message.success(this.editing ? '售后单已保存' : accept ? '售后单已受理' : '售后单已保存待受理')
        const savedCase = res.data.data
        this.visible = false
        this.$emit('saved', savedCase)
        // 选了具体处理方式的新建单跳到详情并自动打开“添加处理”
        if (this.canEnterAction && savedCase?.id && this.form.action_type && this.form.action_type !== 'undecided') {
          this.$router.push(`/sales/aftersales/${savedCase.id}/detail?action=${this.form.action_type}`)
        }
      } catch (e) { this.mapErrors(e) } finally { this.saving = false }
    }
  },
  watch: {
    'form.sales_order_id'(v) { if (v && this.visible && !this.editing) this.loadEligible() }
  }
}
</script>

<style scoped>
.case-form-dialog ::v-deep .el-dialog {
  max-height: 85vh;
  min-width: 0;
}
.case-form-dialog ::v-deep .el-dialog__body {
  padding-block: 12px;
}
.case-form-dialog ::v-deep .el-button--success,
.case-form-dialog ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.case-form-dialog ::v-deep .el-checkbox__input.is-checked + .el-checkbox__label {
  color: #008b4b;
}
.as-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px 16px;
  margin-bottom: 14px;
}
.as-grid,
.fi,
.as-sec,
.as-foot,
.inp {
  box-sizing: border-box;
  min-width: 0;
  overflow-wrap: anywhere;
}
.fi { display: flex; flex-direction: column; gap: 4px; }
.fi.full { grid-column: 1 / -1; }
.fi label { font-size: 12px; color: #5b6472; }
.fi label b { color: #ef4444; font-weight: 400; }
.fi small { color: #9aa3b2; font-size: 11px; }
.inp { border: 1px solid #dcdfe6; border-radius: 4px; padding: 7px 10px; font-size: 13px; color: #606266; }
.inp.v { background: #f7f8fa; }
.mono { font-family: Consolas, monospace; }
.muted { color: #9aa3b2; }
.media-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 8px;
  min-width: 0;
}
.media-item {
  position: relative;
  min-width: 0;
  max-width: 100%;
}
.fi .attachment-hint {
  color: #64748b;
  font-size: 12px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.case-form-dialog ::v-deep .el-upload {
  margin-right: 10px;
}
.media-del { position: absolute; top: -6px; right: -6px; background: #ef4444; color: #fff; border-radius: 50%; width: 16px; height: 16px; font-size: 10px; display: flex; align-items: center; justify-content: center; cursor: pointer; }
.chips {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 8px;
}
.chip {
  min-width: 0;
  box-sizing: border-box;
  border: 1px solid #dcdfe6;
  border-radius: 6px;
  padding: 8px 12px;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.chip b { font-size: 13px; }
.chip span { font-size: 11px; color: #8a94a6; }
.chip.on { border-color: #008b4b; background: rgba(0, 139, 75, .06); }
.as-sec { border-top: 1px solid #edf0f4; padding-top: 10px; }
.eligible-table ::v-deep .cell {
  padding-inline: 6px;
  line-height: 1.6;
  word-break: normal;
  overflow-wrap: anywhere;
}
.eligible-table ::v-deep .el-input-number .el-input__inner {
  padding-inline: 5px;
}
.as-sec ::v-deep .el-table__body-wrapper { overflow-x: auto; }
.as-sec-h { font-weight: 600; font-size: 14px; margin-bottom: 8px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; }
.as-sec-h small { color: #9aa3b2; font-weight: 400; }
.ser-row { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.ser-row ::v-deep .el-checkbox {
  display: flex;
  align-items: center;
  min-width: 0;
  margin-right: 0;
  white-space: normal;
}
.ser-row ::v-deep .el-checkbox__label {
  min-width: 0;
  font-family: Consolas, monospace;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.serial-note + .serial-note { margin-top: 6px; }
.as-errors { background: #fef0f0; border: 1px solid #fbc4c4; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; }
.as-errors-title { color: #cf3f3f; font-weight: 600; margin-bottom: 6px; }
.as-errors table { width: 100%; border-collapse: collapse; font-size: 12px; }
.as-errors td { padding: 4px 8px; border-top: 1px solid #f6d5d5; }
.as-err-pos { width: 180px; color: #8a94a6; }
.empty-hint { color: #9aa3b2; text-align: center; padding: 16px 0; font-size: 13px; }
.as-foot,
.as-foot > div {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.as-foot {
  justify-content: space-between;
  border-top: 1px solid #edf0f4;
  padding-top: 12px;
}
.as-foot .el-button + .el-button { margin-left: 0; }
@media (max-width: 1180px) {
  .chips { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .as-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 780px) {
  .chips { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .as-grid { grid-template-columns: minmax(0, 1fr); }
}
</style>
