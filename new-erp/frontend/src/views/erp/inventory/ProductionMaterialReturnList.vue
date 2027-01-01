<template>
  <section class="return-page" v-loading="loading">
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-sold-out" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">生产退料接收</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">共 {{ total }} 张退料单</el-tag>
            <el-tag v-if="summary.pending > 0" size="small" type="warning" effect="plain" class="sub-total-tag">
              {{ summary.pending }} 张待仓库接收
            </el-tag>
            <el-tag v-if="summary.holding > 0" size="small" type="danger" effect="plain" class="sub-total-tag">
              {{ summary.holding }} 张不良待处置
            </el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="loading" @click="load">刷新</el-button>
      </div>
    </header>
    <el-alert v-for="job in recoverableReturns" :key="job.action + job.id" title="退料操作结果待核对" type="warning" :closable="false"><el-button type="text" :disabled="saving" @click="recoverReturn(job)">核对上次退料操作结果</el-button></el-alert>

    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>业务说明：退料经仓库确认后回归库存；不良品退回入库后处于“不良冻结”状态（不计入可用库存），可在当前页弹窗直接完成判定可用、报废或生成退供应商单。</span>
    </div>

    <div class="main-card">
      <div class="tabs-bar">
        <div class="tabs">
          <span v-for="tab in tabs" :key="tab.value" :class="{ on: filters.status === tab.value }" @click="pickTab(tab.value)">
            {{ tab.label }}
            <em v-if="tab.value === 'pending' || tab.value === 'holding'">{{ summary[tab.value] || 0 }}</em>
          </span>
        </div>
        <div class="flt">
          <el-input
            v-model="filters.keyword"
            class="w"
            size="small"
            clearable
            placeholder="搜退料单号 / 工单号 / 物料 / 编号 / 申请人"
            prefix-icon="el-icon-search"
            @keyup.enter.native="search"
            @clear="search"
          />
          <el-button size="small" type="success" class="btn-theme-create" @click="search">查询</el-button>
          <el-button v-if="filters.keyword" size="small" @click="filters.keyword = ''; search()">重置</el-button>
        </div>
      </div>

      <div class="desktop-only">
        <el-table :data="rows" border size="small" class="return-table" empty-text="当前筛选条件下暂无退料单" @row-click="openApprove">
          <el-table-column label="退料单号 / 关联工单" min-width="185">
            <template slot-scope="s">
              <div class="mono doc-code">{{ s.row.return_no }}</div>
              <div class="sub">
                <span v-if="s.row.work_order_id && $can('production.work_order.view')" class="lk wo-link" @click.stop="openWorkOrder(s.row)">{{ s.row.work_order_no }}</span>
                <span v-else class="wo-text" @click.stop>{{ s.row.work_order_no }}</span>
                · <span class="op-pill">{{ s.row.operation_name }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="退料类型与物料明细概览" min-width="280">
            <template slot-scope="s">
              <div class="summary-line">
                <span :class="['chip', s.row.return_type === 'defective' ? 'c-r' : 'c-n']">{{ s.row.return_type_label }}</span>
                <strong class="summary-text">{{ s.row.summary }}</strong>
              </div>
              <div class="sub">退料原因：{{ s.row.reason || '-' }}</div>
            </template>
          </el-table-column>
          <el-table-column label="申请人 / 申请时间" width="165">
            <template slot-scope="s">
              <div class="applicant-name">{{ s.row.requested_by_name || '-' }}</div>
              <div class="sub">{{ s.row.requested_at }}</div>
            </template>
          </el-table-column>
          <el-table-column label="接收状态 / 成本与处置" min-width="185">
            <template slot-scope="s">
              <div class="status-wrap">
                <span :class="['chip', chip(s.row.status)]">{{ s.row.status_label }}</span>
                <span v-if="s.row.held_qty > 0" class="chip c-o">不良冻结 {{ qty(s.row.held_qty) }}</span>
              </div>
              <div v-if="s.row.reviewed_by_name" class="sub">接收：{{ s.row.reviewed_by_name }} {{ s.row.reviewed_at }}</div>
              <div v-if="s.row.review_remark" class="sub">备注：{{ s.row.review_remark }}</div>
              <div v-if="$can('inventory.amount.view')" class="sub cost-sub">冲回成本：<b>{{ s.row.status === 'approved' ? money(s.row.cost_amount) : '待确认' }}</b></div>
              <div v-if="s.row.disposition_plan" class="sub">处置方案：{{ planStatus(s.row) }}</div>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="185" fixed="right">
            <template slot-scope="s">
              <div class="op-actions" @click.stop>
                <template v-if="s.row.status === 'pending'">
                  <el-button v-if="canApprove && s.row.receipt_ready" type="text" size="mini" class="lk-green" @click="openApprove(s.row)">确认接收</el-button>
                  <el-button v-if="canApprove && s.row.receipt_ready" type="text" size="mini" class="lk-danger" @click="reject(s.row)">驳回</el-button>
                  <el-button v-if="canCancel(s.row)" type="text" size="mini" class="lk-muted" @click="cancel(s.row)">撤回</el-button>
                </template>
                <el-button v-else type="text" size="mini" class="lk-green" @click="openApprove(s.row)">
                  {{ s.row.held_qty > 0 && canDispose ? '不良处置' : '查看明细' }}
                </el-button>
              </div>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="mobile-only">
        <el-empty v-if="!rows.length" description="暂无退料单" :image-size="60" />
        <div v-for="row in rows" :key="row.id" class="m-row">
          <div class="m-head"><span class="mono">{{ row.return_no }}</span><span :class="['chip', chip(row.status)]">{{ row.status_label }}</span></div>
          <div class="sub">
            <span v-if="row.work_order_id && $can('production.work_order.view')" class="lk" @click="openWorkOrder(row)">{{ row.work_order_no }}</span>
            <span v-else class="wo-text">{{ row.work_order_no }}</span>
            · {{ row.operation_name }} · {{ row.return_type_label }}
          </div>
          <div>{{ row.summary }}</div>
          <div class="sub">原因：{{ row.reason || '-' }} · {{ row.requested_by_name || '' }} {{ row.requested_at }}</div>
          <div v-if="row.review_remark" class="sub">接收：{{ row.review_remark }}</div>
          <div v-if="row.held_qty > 0"><span class="chip c-o">不良冻结待处置 {{ qty(row.held_qty) }}</span></div>
          <div class="m-foot">
            <template v-if="row.status === 'pending'">
              <span v-if="canApprove && row.receipt_ready" class="lk" @click="openApprove(row)">确认接收</span>
              <span v-if="canApprove && row.receipt_ready" class="lk danger" @click="reject(row)">驳回</span>
              <span v-if="canCancel(row)" class="lk muted" @click="cancel(row)">撤回</span>
            </template>
            <span v-else class="lk" @click="openApprove(row)">{{ row.held_qty > 0 && canDispose ? '不良处置' : '查看明细' }}</span>
          </div>
        </div>
      </div>

      <div class="pg">
        <el-pagination background small layout="total, sizes, prev, pager, next" :pager-count="5"
          :page-sizes="[10, 20, 50, 100]" :page-size="pageSize"
          @size-change="size => { pageSize = size; search() }"
          :current-page="page" :total="total" @current-change="v => { page = v; load() }" />
      </div>
    </div>

    <el-dialog
      :title="approve.row ? (approve.row.status === 'pending' ? '接收生产退料 · ' : '生产退料详情 · ') + approve.row.return_no : ''"
      :visible.sync="approve.visible"
      width="760px"
      custom-class="master-style-dialog"
      :close-on-click-modal="false"
    >
      <template v-if="approve.row">
        <div class="dialog-meta-bar">
          <span>工单：<b>{{ approve.row.work_order_no }}</b></span>
          <span>工序：<b>{{ approve.row.operation_name }}</b></span>
          <span>类型：<b>{{ approve.row.return_type_label }}</b></span>
          <span>退料原因：<b>{{ approve.row.reason || '-' }}</b></span>
        </div>
        <div v-if="approve.row.disposition_plan" class="sub">处置方案：{{ planStatus(approve.row) }}<div>{{ approve.row.disposition_plan.reviewed_by_name }} {{ approve.row.disposition_plan.reviewed_at }} {{ approve.row.disposition_plan.review_remark }}</div></div>
        <div v-if="approveMedia.length" class="return-media">
          <template v-for="(media, index) in approveMedia">
            <el-image v-if="media.type === 'image'" :key="`image-${index}`" :src="media.url" :preview-src-list="approveMedia.filter(item => item.type === 'image').map(item => item.url)" fit="cover" />
            <button v-else-if="media.type === 'video'" :key="`video-${index}`" type="button" class="return-video" aria-label="播放不良处置影像" @click="videoMedia = media; videoVisible = true"><img v-if="media.poster_url" :src="media.poster_url" alt="视频封面"><video v-else :src="media.url" preload="metadata" muted /><i class="el-icon-video-play" /><small>{{ mediaDuration(media.duration) }}</small></button>
          </template>
        </div>
        <el-table :data="approve.row.lines" border size="mini" class="line-table">
          <el-table-column label="物料名称" min-width="96" prop="component_item_name" />
          <el-table-column label="编号 / 拆自整机" min-width="100">
            <template slot-scope="s">
              {{ s.row.serial_no || '-' }}
              <div v-if="s.row.unit_serial_no" class="sub">拆自 {{ s.row.unit_serial_no }}</div>
            </template>
          </el-table-column>
          <el-table-column label="原领用批次" min-width="82" prop="batch_no" />
          <el-table-column label="原领用库位" min-width="82" prop="source_location" />
          <el-table-column v-if="approve.row.status === 'approved'" label="退入库位" min-width="82" prop="location" />
          <el-table-column label="退料数量" width="78" align="right">
            <template slot-scope="s"><b>{{ qty(s.row.qty) }}</b> {{ s.row.unit_name || '' }}</template>
          </el-table-column>
          <el-table-column v-if="isDefect" label="不良库存处置" min-width="154">
            <template slot-scope="s">
              <div v-for="d in s.row.dispositions" :key="d.id" class="sub">
                {{ d.action_label }} {{ qty(d.qty) }}{{ d.document_no && d.action === 'supplier_return' ? '（' + d.document_no + '）' : '' }} · {{ d.created_by_name }}
              </div>
              <template v-if="s.row.held_qty > 0 && canDispose && approve.dispose[s.row.id]">
                <el-select v-model="approve.dispose[s.row.id].action" :disabled="saving" size="mini" clearable placeholder="选处置方式" class="disp-sel">
                  <el-option v-for="a in actions" :key="a.value" :label="a.label" :value="a.value" />
                </el-select>
                <template v-if="approve.dispose[s.row.id].action === 'supplier_return'">
                  <label v-for="field in supplierReturnFields" :key="field.key" class="return-quality-field">
                    {{ field.label }}
                    <el-select v-model="approve.dispose[s.row.id][field.key]" :disabled="saving" size="mini" class="disp-sel" :placeholder="'请选择' + field.label">
                      <el-option v-for="option in field.options" :key="option.code" :value="option.code" :label="option.label" />
                    </el-select>
                  </label>
                </template>
                <el-input-number v-if="!s.row.serial_no && approve.dispose[s.row.id].action" v-model="approve.dispose[s.row.id].qty" :disabled="saving" size="mini" :min="0" :max="s.row.held_qty" :precision="4" controls-position="right" class="disp-qty" />
              </template>
              <span v-else-if="s.row.held_qty > 0" class="chip c-o">冻结 {{ qty(s.row.held_qty) }}</span>
            </template>
          </el-table-column>
        </el-table>
        <template v-if="isDefect && approve.row.held_qty > 0 && canDispose">
          <div class="defect-tip-box">
            不良退回的物料已冻结（不计入可用库存、编号不可领用）。<b>判定可用</b> = 解冻回可用库存；<b>报废</b> = 按退料单价报废出库；<b>退供应商</b> = 按原批次追溯采购到货，生成退供应商单。
          </div>
          <el-input v-model="approve.remark" :disabled="saving" size="small" maxlength="500" placeholder="填写处置备注（选填）" />
        </template>
        <el-form v-if="approve.row.status === 'pending' && canApprove && approve.row.receipt_ready" label-position="top" size="small" class="approve-form" :disabled="saving">
          <el-form-item label="实际接收库位" required>
            <div class="picker-row">
              <el-button size="small" @click="openPicker('warehouses')">{{ approve.warehouse_name || '选择仓库' }} <i class="el-icon-search" /></el-button>
              <el-button size="small" :disabled="!approve.warehouse_id" @click="openPicker('locations')">{{ approve.location_name || '选择库位' }} <i class="el-icon-search" /></el-button>
            </div>
          </el-form-item>
          <el-form-item v-if="expectedSerials.length" :label="'逐个核对序列号 · 已核对 ' + Object.keys(checkedSerials).length + ' / ' + expectedSerials.length" required><el-input v-model="serialCode" placeholder="扫描或输入序列号后回车" @keyup.enter.native="checkSerial"><el-button slot="append" @click="checkSerial">核对</el-button></el-input><span v-for="sn in expectedSerials" :key="sn" class="chip" :class="checkedSerials[sn] ? 'c-g' : 'c-n'">{{ sn }} · {{ checkedSerials[sn] ? '已核对' : '未核对' }}</span></el-form-item>
          <el-form-item label="接收入库备注">
            <el-input v-model="approve.remark" maxlength="500" placeholder="选填，记录实物清点情况" />
          </el-form-item>
        </el-form>
      </template>
      <span slot="footer">
        <el-button size="small" @click="approve.visible = false">关闭</el-button>
        <el-button
          v-if="approve.row && approve.row.status === 'pending' && canApprove && approve.row.receipt_ready"
          size="small"
          type="success"
          class="btn-theme-create"
          :loading="saving"
          :disabled="!approve.location_id || Object.keys(checkedSerials).length !== expectedSerials.length"
          @click="submitApprove"
        >确认接收入库</el-button>
        <el-button
          v-if="isDefect && approve.row.held_qty > 0 && canDispose"
          size="small"
          type="success"
          class="btn-theme-create"
          :loading="saving"
          :disabled="!disposeLines.length"
          @click="submitDispose"
        >确认处置</el-button>
      </span>
    </el-dialog>
    <el-dialog title="不良处置影像" :visible.sync="videoVisible" width="min(960px, calc(100vw - 48px))" top="6vh" append-to-body destroy-on-close @closed="videoMedia = null"><div v-if="videoMedia" class="return-video-preview"><video :src="videoMedia.url" :poster="videoMedia.poster_url || undefined" controls autoplay /></div></el-dialog>
    <system-record-picker :visible.sync="picker.visible" :request="requestLocators" :placeholder="picker.type === 'warehouses' ? '仓库编码 / 名称' : '库位编码 / 名称'" :params="{ mode: picker.type === 'warehouses' ? 'warehouse' : 'location', warehouse_id: picker.type === 'locations' ? approve.warehouse_id : undefined, location_purpose: picker.type === 'locations' ? 'general' : undefined }" :multiple="false" :value="[]" :config="{ title: picker.type === 'warehouses' ? '选择接收仓库' : '选择实际接收库位' }" :columns="[{ prop: 'code', label: '编码' }, { prop: 'name', label: '名称' }]" @confirm="pick" />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { listMaterialReturns, approveMaterialReturn, rejectMaterialReturn, cancelMaterialReturn, disposeMaterialReturn } from '../../../api/erp/production'
import SystemRecordPicker from '../../../components/system/SystemRecordPicker.vue'
import { qty, money, errorText, isCancel } from '../production/mfg-helpers'
import { submitWarehouseCommand, pendingWarehouseCommands, getWarehouseLocators } from '@/api/erp/warehouse'

const CHIP = { pending: 'c-o', approved: 'c-g', rejected: 'c-r', cancelled: 'c-n' }

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading) this.load()
  })],
  name: 'ProductionMaterialReturnList',
  components: { SystemRecordPicker },
  data: () => ({
    loading: false,
    saving: false,
    rows: [],
    total: 0,
    page: 1, pageSize: 10,
    summary: {},
    canApprove: false,
    canDispose: false,
    supplierReturnFields: [],
    pendingReturns: [],
    checkedSerials: {},
    serialCode: '',
    videoVisible: false,
    videoMedia: null,
    filters: { status: 'pending', keyword: '' },
    tabs: [
      { value: 'pending', label: '待仓库接收' },
      { value: 'holding', label: '不良待处置' },
      { value: 'approved', label: '已入库' },
      { value: 'rejected', label: '已驳回' },
      { value: 'cancelled', label: '已撤回' },
      { value: '', label: '全部退料单' }
    ],
    approve: { visible: false, row: null, original: true, warehouse_id: null, warehouse_name: '', location_id: null, location_name: '', remark: '', dispose: {} },
    actions: [{ value: 'release', label: '判定可用' }, { value: 'scrap', label: '报废' }, { value: 'supplier_return', label: '退供应商' }],
    picker: { visible: false, type: 'warehouses' }
  }),
  computed: {
    expectedSerials() { return (this.approve.row?.lines || []).map(line => line.serial_no).filter(Boolean) },
    approveMedia() {
      const row = this.approve.row || {}
      return Array.from(new Map([
        ...(row.media || []), ...(row.photos || []).map(photo => typeof photo === 'string' ? { type: 'image', url: photo } : { ...photo, type: 'image' })
      ].filter(item => item.url).map(item => [`${item.type}:${item.url}`, item])).values())
    },
    isDefect() { return !!(this.approve.row && this.approve.row.return_type === 'defective' && this.approve.row.status === 'approved') },
    recoverableReturns() {
      // 核对结果时可能重发原命令，因此仍须按原动作区分收货和处置权限。
      return this.pendingReturns.filter(job => {
        if (job.action === 'material_return.dispose') return this.canDispose
        if (['material_return.approve', 'material_return.reject'].includes(job.action)) return this.canApprove
        return true
      })
    },
    disposeLines() {
      if (!this.canDispose || !this.isDefect || !(this.approve.row.held_qty > 0)) return []
      const d = this.approve.dispose
      return ((this.approve.row && this.approve.row.lines) || []).filter(l => d[l.id] && d[l.id].action && (l.serial_no || Number(d[l.id].qty) > 0))
        .map(l => {
          const draft = d[l.id]
          const line = { line_id: l.id, action: draft.action, qty: l.serial_no ? 1 : Number(draft.qty) }
          if (draft.action === 'supplier_return') {
            for (const field of this.supplierReturnFields) line[field.key] = draft[field.key]
          }
          return line
        })
    }
  },
  created() {
    if (this.$route.query.status !== undefined) this.filters.status = String(this.$route.query.status)
    this.load()
  },
  methods: {
    qty,
    money,
    mediaDuration(seconds) {
      return seconds == null ? '视频' : `${Math.floor(seconds / 60).toString().padStart(2, '0')}:${Math.floor(seconds % 60).toString().padStart(2, '0')}`
    },
    chip(status) { return CHIP[status] || 'c-n' },
    planStatus(row) { const plan = row.disposition_plan; return !plan ? '' : plan.review_status === 'approved' ? (row.status === 'approved' ? '已通过并执行' : '已通过，待仓库接收') : plan.review_status === 'rejected' ? '已驳回' : '待负责人审核' },
    canCancel(row) { const user = JSON.parse(localStorage.getItem('erp_user') || '{}'); return row.status === 'pending' && Number(row.requested_by_legacy_id) === Number(user.legacy_id || user.id) },
    requestLocators: getWarehouseLocators,
    checkSerial() { const code = this.serialCode.trim().replace(/^ERP:SN:/i, ''); if (!this.expectedSerials.includes(code)) return this.$message.error('该序列号不属于本单'); if (this.checkedSerials[code]) return this.$message.warning('该序列号已核对'); this.$set(this.checkedSerials, code, true); this.serialCode = '' },
    async load() {
      const request = this._listRequest = {}
      this.loading = true
      try {
        const params = { page: this.page, per_page: this.pageSize, status: this.filters.status || undefined, keyword: this.filters.keyword || undefined }
        const { data } = await listMaterialReturns(params)
        if (request !== this._listRequest) return
        this.rows = data.data || []
        this.total = data.total || 0
        this.summary = data.summary || {}
        this.canApprove = !!data.can_approve
        this.canDispose = !!data.can_dispose
        this.supplierReturnFields = data.supplier_return_fields || []
        this.pendingReturns = ['request', 'approve', 'reject', 'cancel', 'dispose'].flatMap(action => pendingWarehouseCommands('material_return.' + action))
      } catch (e) {
        if (request !== this._listRequest) return
        this.$message.error(errorText(e, '退料单加载失败'))
      } finally {
        if (request === this._listRequest) this.loading = false
      }
    },
    search() { this.page = 1; this.load() },
    pickTab(status) { this.filters.status = status; this.search() },
    openWorkOrder(row) {
      if (this.$can('production.work_order.view')) this.$router.push(`/production/work-orders/${row.work_order_id}`)
    },
    openApprove(row) {
      const dispose = {}
      if (this.canDispose && row.status === 'approved' && row.return_type === 'defective') {
        for (const l of row.lines || []) if (l.held_qty > 0) dispose[l.id] = { action: '', qty: l.held_qty }
      }
      this.approve = { visible: true, row, original: true, warehouse_id: null, warehouse_name: '', location_id: null, location_name: '', remark: '', dispose }
      this.checkedSerials = {}; this.serialCode = ''
    },
    openPicker(type) { this.picker = { visible: true, type } },
    pick(rows) {
      const row = rows[0]
      if (!row) return
      const a = this.approve
      if (this.picker.type === 'warehouses') {
        if (Number(a.warehouse_id) !== Number(row.id)) { a.location_id = null; a.location_name = '' }
        a.warehouse_id = row.id
        a.warehouse_name = row.warehouse_name || row.name
      } else {
        a.location_id = row.id
        a.location_name = [row.location_code || row.code, row.location_name || row.name].filter(Boolean).join(' ')
      }
    },
    async submitApprove() {
      const a = this.approve
      if (!this.canApprove || this.saving || a.row?.status !== 'pending' || !a.row.receipt_ready) return
      if (await this.act(() => approveMaterialReturn(a.row.id, { expected_version: a.row.business_version, location_id: a.location_id, serial_nos: Object.keys(this.checkedSerials), remark: a.remark || undefined }), '已接收入库')) a.visible = false
    },
    async submitDispose() {
      const a = this.approve
      if (!this.canDispose || this.saving || !this.disposeLines.length) return
      for (const field of this.supplierReturnFields) {
        if (this.disposeLines.some(line => line.action === 'supplier_return' && !field.options.some(option => option.code === line[field.key]))) {
          return this.$message.warning('请为退供应商的明细选择' + field.label)
        }
      }
      if (await this.act(() => disposeMaterialReturn(a.row.id, { expected_version: a.row.business_version, lines: this.disposeLines, remark: a.remark || undefined }), '已处置')) a.visible = false
    },
    async reject(row) {
      if (!this.canApprove || this.saving || row.status !== 'pending' || !row.receipt_ready) return
      let remark
      try {
        const res = await this.$prompt(`驳回退料申请 ${row.return_no}，请写明原因（申请人能看到）。`, '驳回退料', {
          inputValidator: v => !!(v && v.trim()) || '请填写驳回原因'
        })
        remark = res.value.trim()
      } catch (e) {
        if (isCancel(e)) return
        return
      }
      await this.act(() => rejectMaterialReturn(row.id, { expected_version: row.business_version, remark }), '已驳回')
    },
    async cancel(row) {
      try {
        await this.$confirm(`撤回退料申请 ${row.return_no}？`, '撤回退料', { type: 'warning' })
      } catch {
        return
      }
      await this.act(() => cancelMaterialReturn(row.id, { expected_version: row.business_version }), '已撤回')
    },
    async act(fn, okText) {
      this.saving = true
      try {
        const { data } = await fn()
        this.$message.success(data.message || okText)
        this.load()
        return true
      } catch (e) {
        this.$message.error(errorText(e, '操作失败'))
        this.pendingReturns = ['request', 'approve', 'reject', 'cancel', 'dispose'].flatMap(action => pendingWarehouseCommands('material_return.' + action))
        return false
      } finally {
        this.saving = false
      }
    },
    async recoverReturn(job) {
      if (this.saving || !this.recoverableReturns.includes(job)) return
      await this.act(() => submitWarehouseCommand(job.action, job.id).then(result => ({ data: result })), '原操作结果已核对')
    }
  }
}
</script>

<style scoped src="../production/mfg-v2.css"></style>
<style scoped>
.return-page { min-height: calc(100vh - 52px); padding: 16px 20px 28px; background: #f6f8fa; color: #1f2937; box-sizing: border-box; font-size: 13px; }
.page-head { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 16px 20px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; margin-bottom: 14px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03); }
.head-left { display: flex; align-items: center; gap: 12px; }
.head-icon { width: 38px; height: 38px; border-radius: 8px; background: #f0fdf4; color: #008b4b; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
.head-title-wrap { display: flex; flex-direction: column; min-width: 0; }
.title-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.page-title { margin: 0; font-size: 18px; font-weight: 700; color: #0f172a; }
.head-tag, .total-tag, .sub-total-tag { border-radius: 4px; font-weight: 500; }
.head-actions { display: flex; gap: 10px; align-items: center; }
.btn-refresh { border-color: #cbd5e1 !important; color: #475569 !important; }
.btn-refresh:hover { border-color: #008b4b !important; color: #008b4b !important; }
.btn-theme-create { background: #008b4b !important; border-color: #008b4b !important; color: #fff !important; }
.btn-theme-create:hover, .btn-theme-create:focus { background: #00753f !important; border-color: #00753f !important; color: #fff !important; }
.erp-page-tip { display: flex; align-items: center; gap: 8px; padding: 10px 14px; margin-bottom: 12px; background: #f0f9f4; border: 1px solid #cce8d8; border-radius: 8px; color: #1f4d36; font-size: 13px; }
.erp-page-tip i { color: #008b4b; font-size: 16px; flex-shrink: 0; }

.main-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; }
.tabs-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; border-bottom: 1px solid #e5e7eb; padding-bottom: 10px; margin-bottom: 14px; }
.tabs { display: flex; gap: 6px; min-width: 0; flex-wrap: wrap; }
.tabs span { padding: 7px 14px; color: #4b5563; border-radius: 6px; cursor: pointer; white-space: nowrap; font-size: 13px; transition: all .15s; }
.tabs span:hover { color: #008b4b; background: #f0f9f4; }
.tabs span.on { color: #008b4b; background: #e8f7ee; font-weight: 600; }
.tabs em { font-style: normal; font-size: 11px; background: #fff; color: #008b4b; border: 1px solid #cce8d8; border-radius: 999px; padding: 0 6px; margin-left: 5px; }
.flt { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.flt .w { width: 290px; }

.return-table { cursor: pointer; }
.return-table ::v-deep th { color: #475569; font-weight: 600; font-size: 12px; background: #f8fafc; }
.return-table ::v-deep td { font-size: 12px; }
.doc-code { font-weight: 700; color: #111827; }
.wo-link { color: #008b4b !important; font-weight: 600; }
.wo-text {
  cursor: text;
  user-select: text;
}
.op-pill { color: #374151; font-weight: 500; }
.summary-line { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 2px; }
.summary-text { color: #111827; font-weight: 600; }
.applicant-name { color: #111827; font-weight: 600; }
.status-wrap { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 3px; }
.cost-sub b { color: #008b4b; }
.op-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.lk-green { padding: 0; color: #008b4b; font-weight: 600; }
.lk-danger { padding: 0; color: #dc2626; }
.lk-muted { padding: 0; color: #6b7280; }

.dialog-meta-bar { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 10px 12px; margin-bottom: 10px; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 6px; font-size: 12px; color: #4b5563; }
.dialog-meta-bar b { color: #111827; }
.defect-tip-box { margin: 10px 0; padding: 9px 12px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 6px; color: #92400e; font-size: 12px; line-height: 1.5; }
.picker-row { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px; }
.approve-form { margin-top: 12px; }
.line-table { width: 100%; }
.return-media {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 0 0 12px;
}
.return-media .el-image,
.return-video {
  width: 72px;
  height: 56px;
  border-radius: 4px;
}
.return-video {
  position: relative;
  overflow: hidden;
  border: 0;
  padding: 0;
  background: #f1f5f9;
  cursor: pointer;
}
.return-video img,
.return-video video {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.return-video > i {
  position: absolute;
  left: 50%;
  top: 50%;
  transform: translate(-50%, -50%);
  color: white;
  font-size: 28px;
  text-shadow: 0 1px 3px #64748b;
}
.return-video small {
  position: absolute;
  right: 1px;
  bottom: 1px;
  color: white;
  background: rgba(0, 0, 0, .65);
  padding: 1px 2px;
  font-size: 9px;
}
.return-video-preview {
  display: flex;
  justify-content: center;
}
.return-video-preview video {
  max-width: 100%;
  max-height: 68vh;
}
.line-table ::v-deep .cell {
  padding: 0 6px;
  overflow-wrap: anywhere;
}
.return-quality-field {
  display: block;
  min-width: 0;
  margin-top: 6px;
  color: #475569;
}
.disp-sel,
.disp-qty {
  display: block;
  width: 100%;
  min-width: 0;
}
.disp-qty {
  margin-top: 6px;
}
.pg { display: flex; justify-content: flex-end; align-items: center; margin-top: 12px; padding-top: 10px; border-top: 1px solid #eef2f6; color: #6b7280; font-size: 12px; flex-wrap: wrap; gap: 8px; }
.mobile-only { display: none; }
.m-row { border: 1px solid #e3e8f0; border-radius: 10px; padding: 12px; margin-bottom: 10px; display: grid; gap: 6px; font-size: 12px; }
.m-head, .m-foot { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; }

@media (max-width: 767px) {
  .return-page { padding: 12px; }
  .desktop-only { display: none; }
  .mobile-only { display: block; }
  .flt .w { width: 100%; }
}
</style>
