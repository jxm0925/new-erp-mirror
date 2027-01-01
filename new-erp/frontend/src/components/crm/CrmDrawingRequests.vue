<template>
  <section class="crm-drawing-requests" :class="{ 'crm-drawing-requests--compact': compact }">
    <template v-if="!dialogOnly">
    <div class="crm-inline crm-opportunity-section">
      <h3 v-if="!compact" class="crm-section-title">{{ mine ? '待我绘制' : '图纸需求' }}</h3>
      <div class="crm-actions crm-inline">
        <el-select v-if="mine" v-model="status" size="small" @change="query"><el-option value="" label="全部状态" /><el-option v-for="item in metadata.statuses || [{ value: 'todo', label: '待我处理' }]" :key="item.value" :value="item.value" :label="item.label" /></el-select>
        <el-input v-if="mine" v-model.trim="keyword" size="small" clearable placeholder="需求编号 / 需求名称" @keyup.enter.native="query" @clear="query" />
        <el-button v-if="!compact" size="small" icon="el-icon-refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button v-if="!mine && editable && (metadata.abilities || {}).create" size="small" type="success" icon="el-icon-plus" @click="edit()">提图纸需求</el-button>
      </div>
    </div>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <el-table v-if="mine" ref="groupsTable" key="groups" style="width: 100%" v-loading="loading" :data="rows" :row-key="groupKey" :expand-row-keys="expandedGroups" size="small" border @expand-change="expandGroup">
      <el-table-column type="expand" width="48"><template slot-scope="{row: group}">
        <div class="crm-drawing-group">
          <el-alert v-if="group.requests.error" :title="group.requests.error" type="error" :closable="false" show-icon />
          <el-table v-loading="group.requests.loading" :data="group.requests.rows" size="small" border>
            <el-table-column label="图纸需求" min-width="160"><template slot-scope="{row}">{{ row.title }}<span class="crm-sub">{{ row.request_no }}</span></template></el-table-column>
            <el-table-column prop="technician_name" label="负责技术" min-width="88" />
            <el-table-column label="状态" min-width="108"><template slot-scope="{row}"><el-tag size="mini" class="crm-drawing-status" :type="requestStatusType(row.status)">{{ row.status_label }}</el-tag></template></el-table-column>
            <el-table-column label="修改意见" min-width="230"><template slot-scope="{row}"><div v-for="item in row.pending_modifications || []" :key="item.return_request_revision_id || item.id" class="crm-drawing-return"><b>{{ item.drawing_no }} · V{{ item.version_no }}</b><div>{{ item.return_reason }}</div></div></template></el-table-column>
            <el-table-column label="客户确认版" min-width="144"><template slot-scope="{row}">{{ confirmedLabel(row) }}</template></el-table-column>
            <el-table-column label="操作" width="254" fixed="right"><template slot-scope="{row}"><div class="crm-actions crm-drawing-actions">
              <el-button type="text" size="mini" icon="el-icon-view" :disabled="cancelling === row.id" @click="open(row.id)">查看</el-button>
              <el-button v-if="(row.abilities || {}).edit" type="text" size="mini" icon="el-icon-edit" :disabled="writing" @click="edit(row.id)">编辑指派</el-button>
              <el-button v-if="(row.abilities || {}).deliver" type="text" size="mini" icon="el-icon-upload2" :disabled="writing" @click="open(row.id, true)">{{ deliveryText(row) }}</el-button>
              <el-button v-if="(row.abilities || {}).delete" type="text" size="mini" icon="el-icon-delete" class="crm-danger-link" :loading="deleting === row.id" :disabled="writing || loading || group.requests.loading" @click="remove(row)">删除</el-button>
              <el-button v-if="(row.abilities || {}).cancel" type="text" size="mini" icon="el-icon-circle-close" class="crm-danger-link" :loading="cancelling === row.id" :disabled="writing || loading || group.requests.loading" @click="cancel(row)">取消需求</el-button>
            </div></template></el-table-column>
          </el-table>
          <div class="crm-pager"><el-pagination background layout="total, sizes, prev, pager, next"
            :total="group.requests.total" :current-page.sync="group.requests.page" :pager-count="5"
            :page-sizes="[10, 20, 50, 100]" :page-size="group.requests.pageSize"
            @size-change="size => { group.requests.pageSize = size; group.requests.page = 1; loadGroup(group) }" @current-change="loadGroup(group)" /></div>
        </div>
      </template></el-table-column>
      <el-table-column prop="subject_label" label="来源" width="80" />
      <el-table-column prop="subject_no" label="来源单号" min-width="180" />
      <el-table-column prop="subject_name" label="业务名称" min-width="200" />
      <el-table-column prop="customer_name" label="客户" min-width="150" />
      <el-table-column prop="request_count" label="需求数" width="90" align="center" />
    </el-table>
    <el-table v-else key="requests" v-loading="loading" :data="rows" size="small" border>
      <el-table-column prop="title" label="图纸需求" min-width="160" />
      <el-table-column prop="technician_name" label="负责技术" min-width="88" />
      <el-table-column label="状态" min-width="108"><template slot-scope="{row}"><el-tag size="mini" class="crm-drawing-status" :type="requestStatusType(row.status)">{{ row.status_label }}</el-tag></template></el-table-column>
      <el-table-column label="客户确认版" min-width="144"><template slot-scope="{row}">{{ confirmedLabel(row) }}</template></el-table-column>
      <el-table-column label="操作" min-width="254"><template slot-scope="{row}"><div class="crm-inline crm-drawing-actions">
        <el-button type="text" size="mini" icon="el-icon-view" :disabled="cancelling === row.id" @click="open(row.id)">查看</el-button>
        <el-button v-if="(row.abilities || {}).edit" type="text" size="mini" icon="el-icon-edit" :disabled="writing" @click="edit(row.id)">编辑指派</el-button>
        <el-button v-if="(row.abilities || {}).deliver" type="text" size="mini" icon="el-icon-upload2" :disabled="writing" @click="open(row.id, true)">{{ deliveryText(row) }}</el-button>
        <el-button v-if="(row.abilities || {}).delete" type="text" size="mini" icon="el-icon-delete" class="crm-danger-link" :loading="deleting === row.id" :disabled="writing || loading" @click="remove(row)">删除</el-button>
        <el-button v-if="(row.abilities || {}).cancel" type="text" size="mini" icon="el-icon-circle-close" class="crm-danger-link" :loading="cancelling === row.id" :disabled="writing || loading" @click="cancel(row)">取消需求</el-button>
      </div></template></el-table-column>
    </el-table>
    <div class="crm-pager"><el-pagination background layout="total, sizes, prev, pager, next"
      :total="total" :current-page.sync="page" :pager-count="5"
      :page-sizes="[10, 20, 50, 100]" :page-size="pageSize"
      @size-change="size => { pageSize = size; query() }" @current-change="load" /></div>
    </template>

    <el-dialog class="crm-dialog" :title="form.id ? '编辑图纸需求与指派' : '提图纸需求'" :visible.sync="formVisible" width="780px" append-to-body :close-on-click-modal="false" :before-close="closeForm">
      <el-alert v-if="formError" :title="formError" type="error" :closable="false" show-icon />
      <div v-if="formLoading" class="crm-muted" role="status">正在读取已保存的图纸需求…</div>
      <el-form v-else-if="!formError" label-width="110px" size="small" :disabled="saving">
        <el-form-item label="图纸需求" required><el-input v-model.trim="form.title" maxlength="200" /></el-form-item>
        <el-form-item label="详细要求" required><el-input v-model.trim="form.requirement" type="textarea" :rows="4" maxlength="5000" /></el-form-item>
        <el-form-item label="负责技术" required><paged-record-select v-if="formVisible" :key="'technician-' + formSession" v-model="form.technician_legacy_id" :request="technicians" :columns="employeeColumns" :selected-rows="technicianRows" :label="employeeLabel" title="指派负责技术" placeholder="请选择负责技术" :clearable="false" /></el-form-item>
        <el-form-item label="客户参考资料"><crm-drawing-references v-if="formVisible" :key="'references-' + formSession" v-model="referenceRows" :subject="referenceSubject" :submitted-ids="form.reference_attachment_ids" :disabled="saving || formLoading" @busy="uploading = $event" /></el-form-item>
      </el-form>
      <span slot="footer"><el-button size="small" :disabled="saving" @click="closeForm">取消</el-button><el-button size="small" type="success" :loading="saving" :disabled="formLoading || uploading || !!formError" @click="save">保存并指派</el-button></span>
    </el-dialog>

    <el-dialog class="crm-dialog" title="图纸需求详情" :visible.sync="detailVisible" width="1100px" append-to-body :close-on-click-modal="false">
      <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" show-icon />
      <div v-loading="detailLoading" v-if="detail.id">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="需求编号">{{ detail.request_no }}</el-descriptions-item>
          <el-descriptions-item label="当前状态"><el-tag size="small" class="crm-drawing-status" :type="requestStatusType(detail.status)">{{ detail.status_label }}</el-tag></el-descriptions-item>
          <el-descriptions-item label="图纸需求">{{ detail.title }}</el-descriptions-item><el-descriptions-item label="负责技术">{{ detail.technician_name }}</el-descriptions-item>
          <el-descriptions-item label="来源业务">{{ detail.subject_label }}</el-descriptions-item><el-descriptions-item label="客户">{{ detail.customer_name }}</el-descriptions-item>
          <el-descriptions-item label="详细要求" :span="2"><span class="crm-drawing-requirement">{{ detail.requirement }}</span></el-descriptions-item>
          <el-descriptions-item label="客户参考资料" :span="2"><crm-drawing-references v-if="detailVisible" :value="detail.reference_attachments || []" readonly /></el-descriptions-item>
        </el-descriptions>
        <div v-if="detail.status === 'cancelled'" class="crm-drawing-cancellation">
          <div><b>取消原因：</b><span class="crm-drawing-requirement">{{ detail.cancel_reason || '—' }}</span></div>
          <div class="crm-inline crm-drawing-version-meta">
            <span>取消人：{{ detail.cancelled_by_name || '—' }}</span>
            <span>取消时间：{{ date(detail.cancelled_at) }}</span>
          </div>
        </div>
        <div class="crm-inline crm-opportunity-section"><h3 class="crm-section-title">技术交图版本</h3><el-button v-if="(detail.abilities || {}).deliver" size="small" type="success" icon="el-icon-upload2" class="crm-actions" :disabled="writing" @click="deliver">{{ (detail.pending_modifications || []).length ? '上传独立方案图' : '上传方案图' }}</el-button></div>
        <div class="crm-drawing-versions">
          <article v-for="row in detail.revisions || []" :key="row.id" class="crm-box crm-drawing-version" :class="'is-' + revisionStatus(row).type">
            <div class="crm-inline crm-drawing-version-head">
              <div class="crm-inline crm-drawing-version-title">
                <b>{{ row.drawing_no }}</b><span>V{{ row.version_no }}</span>
                <el-tag v-if="row.confirmed_at" size="mini" type="success" class="crm-drawing-status crm-drawing-version-badge">客户确认版</el-tag>
                <el-tag v-else-if="row.is_latest_in_request" size="mini" type="info" class="crm-drawing-version-badge">当前最新</el-tag>
                <span class="crm-drawing-version-name">{{ row.drawing_name }}</span>
              </div>
              <el-tag size="small" class="crm-drawing-status crm-drawing-version-status" :type="revisionStatus(row).type">{{ revisionStatus(row).label }}</el-tag>
            </div>
            <div class="crm-inline crm-drawing-version-meta">
              <span v-if="row.designer_name">绘制人：{{ row.designer_name }}</span>
              <span>文件：{{ revisionFiles(row).length }} 份</span>
              <span v-if="row.source_context && row.source_context.sales_user_name">负责销售：{{ row.source_context.sales_user_name }}</span>
              <span v-if="row.confirmed_at">客户确认：{{ date(row.confirmed_at) }}</span>
            </div>
            <div class="crm-drawing-version-files">
              <div v-for="file in revisionFiles(row)" :key="file.id" class="crm-drawing-file">
                <el-button type="text" size="small" class="crm-drawing-file-name" :disabled="row.can_download === false || file.can_download === false" @click="openRevisionFile(row, file)">{{ file.original_name || file.name || '图纸文件' }}</el-button>
                <el-tag v-if="file.file_type_label" size="mini" type="info">{{ file.file_type_label }}</el-tag>
                <div class="crm-drawing-file-actions">
                  <el-button v-if="canPreview(file)" type="text" size="mini" :disabled="row.can_download === false || file.can_download === false" @click="openRevisionFile(row, file)">预览</el-button>
                  <el-button type="text" size="mini" :disabled="row.can_download === false || file.can_download === false" :loading="downloadingFile === fileKey(row, file)" @click="downloadRevisionFile(row, file)">下载</el-button>
                </div>
              </div>
            </div>
            <div v-if="row.return_reason" class="crm-drawing-version-return">
              <div class="crm-drawing-return"><span class="crm-muted">修改意见：</span>{{ row.return_reason }}</div>
              <div v-if="row.returned_by_name || row.returned_at" class="crm-inline crm-drawing-version-meta"><span v-if="row.returned_by_name">提出人：{{ row.returned_by_name }}</span><span v-if="row.returned_at">提出时间：{{ date(row.returned_at) }}</span></div>
            </div>
            <div v-if="row.can_modify || row.can_request_changes || (row.can_confirm && !row.confirmed_at)" class="crm-inline crm-drawing-version-actions">
              <el-button v-if="row.can_modify" type="text" size="mini" icon="el-icon-edit" :disabled="writing" @click="modify(row)">按意见修改</el-button>
              <el-button v-if="row.can_request_changes" type="text" size="mini" :loading="requestingChanges === row.id" :disabled="writing" @click="requestChanges(row)">要求修改</el-button>
              <el-button v-if="row.can_confirm && !row.confirmed_at" type="text" size="mini" :loading="confirming === row.id" :disabled="writing" @click="confirm(row)">客户确认此版</el-button>
            </div>
          </article>
          <el-empty v-if="!(detail.revisions || []).length" description="暂无交图版本" :image-size="60" />
        </div>
      </div>
      <span slot="footer">
        <el-button v-if="(detail.abilities || {}).delete" type="text" size="small" icon="el-icon-delete" class="crm-danger-link" :loading="deleting === detail.id" :disabled="writing || detailLoading" @click="remove(detail)">删除需求</el-button>
        <el-button v-if="(detail.abilities || {}).cancel" type="text" size="small" icon="el-icon-circle-close" class="crm-danger-link" :loading="cancelling === detail.id" :disabled="writing || detailLoading" @click="cancel(detail)">取消需求</el-button>
        <el-button size="small" @click="detailVisible = false">关闭</el-button>
      </span>
    </el-dialog>
    <technical-drawing-register-dialog ref="register" @saved="delivered" />
    <sales-order-attachment-preview-dialog :visible.sync="previewVisible" :file="previewFile" :preview-request="previewRequest" :download-request="downloadRequest" />

  </section>
</template>

<script>
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import TechnicalDrawingRegisterDialog from '@/components/technical-drawings/TechnicalDrawingRegisterDialog.vue'
import SalesOrderAttachmentPreviewDialog from '@/components/sales/SalesOrderAttachmentPreviewDialog.vue'

import CrmDrawingReferences from './CrmDrawingReferences.vue'

import { listCrmDrawingRequests, getCrmDrawingRequestMetadata, listCrmDrawingTechnicians, getCrmDrawingRequest, saveCrmDrawingRequest, deleteCrmDrawingRequest, cancelCrmDrawingRequest, confirmCrmDrawingRequestRevision, returnCrmDrawingRequestRevision } from '@/api/erp/crmDrawingRequests'
import { crmDate, crmError } from '@/api/erp/crm'
import { previewTechnicalDrawing, downloadTechnicalDrawing, drawingError } from '@/api/erp/technicalDrawings'
import { systemFormCommand } from '@/utils/systemManagement'
import '@/styles/crm.css'

const blank = () => ({ id: null, subject_type: '', subject_id: null, title: '', requirement: '', technician_legacy_id: null, reference_attachment_ids: [] })
export default {
  name: 'CrmDrawingRequests',
  components: { PagedRecordSelect, CrmDrawingReferences, TechnicalDrawingRegisterDialog, SalesOrderAttachmentPreviewDialog },
  props: { subject: { type: Object, default: () => ({}) }, mine: Boolean, editable: Boolean, dialogOnly: Boolean, compact: Boolean },
  data: () => ({ rows: [], expandedGroups: [], metadata: {}, page: 1, pageSize: 10, total: 0, loading: false, error: '', keyword: '', status: '', sequence: 0, formVisible: false, formLoading: false, formSession: 0, formError: '', form: blank(), uploading: false, saving: false, deleting: null, cancelling: null, command: null, technicianRows: [], referenceRows: [], detailVisible: false, detailLoading: false, detailError: '', detail: {}, detailSequence: 0, previewVisible: false, previewFile: null, downloadingFile: null, confirming: null, requestingChanges: null, employeeColumns: [{ prop: 'name', label: '技术人员' }, { prop: 'department_name', label: '部门' }] }),
  computed: {
    writing() { return !!(this.saving || this.deleting || this.cancelling || this.confirming || this.requestingChanges) },
    context() { return JSON.stringify([this.subject.type, this.subject.id, this.mine]) },
    subjectParams() { return this.mine ? { tab: 'mine' } : { subject_type: this.subject.type, subject_id: this.subject.id } },
    formSubject() { return { subject_type: this.form.subject_type || this.subject.type, subject_id: this.form.subject_id || this.subject.id } },
    referenceSubject() { return { ...this.formSubject, ...(this.form.id ? { request_id: this.form.id } : {}) } }
  },
  watch: {
    context: { immediate: true, handler() { this.sequence += 1; this.formSession += 1; this.formVisible = false; this.detailVisible = false; this.uploading = false; this.page = 1; this.expandedGroups = []; this.status = this.mine ? 'todo' : ''; if (!this.dialogOnly) this.initialize() } },
    detailVisible(value) { if (!value) { this.detailSequence += 1; this.previewVisible = false; this.downloadingFile = null; this.$emit('close-entity') } }
  },
  beforeDestroy() { this.sequence += 1; this.formSession += 1; this.detailSequence += 1 },
  methods: {
    revisionFiles(row) { return row.files && row.files.length ? row.files : row.original_name ? [{ ...row, id: 0, file_type_label: row.file_type_label || '技术图' }] : [] },
    fileKey(row, file) { return `${row.revision_id || row.id}:${file.id}` },
    fileParams(row, fileId) { return { file_id: fileId, ...(row.work_order_id ? { work_order_id: row.work_order_id } : row.usage_id ? { usage_id: row.usage_id } : {}) } },
    canPreview(file) { return ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'].includes(String(file.mime_type || '').toLowerCase()) },
    previewRequest(id) { return previewTechnicalDrawing(id, this.fileParams(this.previewFile, this.previewFile.file_id)) },
    downloadRequest(id) { return downloadTechnicalDrawing(id, this.fileParams(this.previewFile, this.previewFile.file_id)) },
    openRevisionFile(row, file) {
      if (row.can_download === false || file.can_download === false) return
      if (!this.canPreview(file)) return this.downloadRevisionFile(row, file)
      this.previewFile = { ...file, file_id: file.id, attachment_id: row.revision_id || row.id, file_name: file.original_name || file.name, usage_id: row.usage_id, work_order_id: row.work_order_id, can_preview: true, can_download: true }
      this.previewVisible = true
    },
    async downloadRevisionFile(row, file) {
      if (this.downloadingFile !== null || row.can_download === false || file.can_download === false) return
      const sequence = this.detailSequence
      this.downloadingFile = this.fileKey(row, file)
      try {
        const { data } = await downloadTechnicalDrawing(row.revision_id || row.id, this.fileParams(row, file.id))
        if (sequence !== this.detailSequence || !this.detailVisible) return
        const url = URL.createObjectURL(data); const link = document.createElement('a')
        link.href = url; link.download = file.original_name || file.name || row.drawing_name; link.click()
        setTimeout(() => URL.revokeObjectURL(url), 30000)
      } catch (error) { if (sequence === this.detailSequence) this.$message.error(drawingError(error, '图纸文件下载失败')) }
      finally { if (sequence === this.detailSequence) this.downloadingFile = null }
    },
    technicians: listCrmDrawingTechnicians,
    employeeLabel: row => [row.name, row.department_name].filter(Boolean).join(' / '),
    date: crmDate,
    requestStatusType(status) { return { pending: 'warning', changes_requested: 'danger', delivered: 'warning', confirmed: 'success', cancelled: 'info' }[status] || 'info' },
    revisionStatus(row) {
      if (row.confirmed_at || row.review_status === 'confirmed') return { type: 'success', label: '客户已确认' }
      if (this.detail.status === 'cancelled') return { type: 'info', label: row.review_status === 'returned' ? '已退回' : '历史交图' }
      if (row.review_status === 'returned') {
        if (!row.return_resolved_revision_id) return { type: 'danger', label: '待技术修改' }
        return { type: 'info', label: row.resolved_version_no ? `已退回（已由 V${row.resolved_version_no} 替代）` : '已退回（已有修改版）' }
      }
      if (row.review_status === 'pending') return { type: 'warning', label: '待客户确认' }
      return { type: 'info', label: row.review_status === 'history' ? '历史旧版' : row.review_status_label || '—' }
    },
    confirmedLabel(row) { const revision = row.confirmed_revision || {}; return revision.drawing_no ? `${revision.drawing_no} · V${revision.version_no}` : '—' },
    deliveryText(row) { const count = (row.pending_modifications || []).length; return count === 1 ? '按意见修改' : count > 1 ? '查看修改版本' : '交图' },
    async initialize() {
      const context = this.context
      if (!this.mine && !this.subject.id) return
      this.metadata = {}; this.rows = []; this.total = 0
      try { const { data } = await getCrmDrawingRequestMetadata(this.subjectParams); if (context === this.context) this.metadata = data.data || data }
      catch (error) { if (context === this.context) this.error = crmError(error, '图纸需求资料加载失败') }
      if (context === this.context) this.load()
    },
    query() { this.page = 1; this.expandedGroups = []; this.load() },
    async load() {
      const sequence = ++this.sequence
      const filters = { status: this.status || undefined, keyword: this.keyword || undefined }
      this.loading = true; this.error = ''
      try {
        const { data } = await listCrmDrawingRequests({ ...this.subjectParams, grouped: this.mine ? 1 : undefined, ...filters, page: this.page, per_page: this.pageSize })
        if (sequence !== this.sequence) return
        const result = Array.isArray(data.data) ? data : data.data || data
        this.total = Number(result.total || (result.meta && result.meta.total) || 0)
        const lastPage = Math.max(1, Math.ceil(this.total / this.pageSize))
        if (this.page > lastPage) { this.page = lastPage; await this.load(); return }
        if (this.mine) {
          const previous = new Map(this.rows.filter(group => group.filters && group.filters.status === filters.status && group.filters.keyword === filters.keyword).map(group => [this.groupKey(group), group.requests]))
          this.rows = (result.data || []).map(group => ({ ...group, filters, requests: previous.get(this.groupKey(group)) || { rows: [], page: 1, pageSize: 10, total: group.request_count, loading: false, error: '', sequence: 0 } }))
          this.expandedGroups = this.expandedGroups.filter(key => this.rows.some(group => this.groupKey(group) === key))
          await Promise.all(this.rows.filter(group => this.expandedGroups.includes(this.groupKey(group))).map(group => this.loadGroup(group)))
        } else this.rows = result.data || []
      } catch (error) { if (sequence === this.sequence) { this.rows = []; this.total = 0; this.expandedGroups = []; this.error = crmError(error, '图纸需求加载失败') } }
      finally {
        if (sequence === this.sequence) {
          this.loading = false
          this.$nextTick(() => {
            if (this.$refs.groupsTable) this.$refs.groupsTable.doLayout()
          })
        }
      }
    },
    groupKey(group) { return `${group.subject_type}:${group.subject_id}` },
    expandGroup(group, expandedRows) {
      this.expandedGroups = expandedRows.map(this.groupKey)
      if (this.expandedGroups.includes(this.groupKey(group))) this.loadGroup(group)
      else { group.requests.sequence += 1; group.requests.loading = false }
    },
    async loadGroup(group) {
      const state = group.requests; const sequence = ++state.sequence; const listSequence = this.sequence; const key = this.groupKey(group)
      state.loading = true; state.error = ''
      try {
        const { data } = await listCrmDrawingRequests({ tab: 'mine', subject_type: group.subject_type, subject_id: group.subject_id, ...group.filters, page: state.page, per_page: state.pageSize })
        if (listSequence !== this.sequence || sequence !== state.sequence || !this.expandedGroups.includes(key)) return
        const result = Array.isArray(data.data) ? data : data.data || data
        state.rows = result.data || []; state.total = Number(result.total || (result.meta && result.meta.total) || 0); group.request_count = state.total
        const lastPage = Math.max(1, Math.ceil(state.total / state.pageSize))
        if (state.page > lastPage) { state.page = lastPage; await this.loadGroup(group) }
      } catch (error) { if (listSequence === this.sequence && sequence === state.sequence && this.expandedGroups.includes(key)) { state.rows = []; state.total = 0; state.error = crmError(error, '该业务的图纸需求加载失败') } }
      finally { if (listSequence === this.sequence && sequence === state.sequence) state.loading = false }
    },
    async edit(id) {
      const session = ++this.formSession
      this.formVisible = true; this.formLoading = !!id; this.formError = ''; this.command = null; this.uploading = false; this.technicianRows = []; this.referenceRows = []; this.form = { ...blank(), id: id || null, subject_type: this.subject.type || '', subject_id: this.subject.id || null }
      if (!id) return
      try {
        const { data } = await getCrmDrawingRequest(id)
        if (session !== this.formSession || !this.formVisible) return
        this.form = { ...blank(), ...(data.data || data) }
        const references = this.form.reference_attachments
        const selectedIds = new Set((references || []).map(file => String(file.id)))
        if (!Array.isArray(references) || (this.form.reference_attachment_ids || []).some(key => !selectedIds.has(String(key)))) {
          this.formError = '已选客户参考资料未能完整读取，请重新打开需求后再编辑'
          return
        }
        this.referenceRows = references
        this.technicianRows = [{ id: this.form.technician_legacy_id, name: this.form.technician_name }]
      } catch (error) { if (session === this.formSession) this.formError = crmError(error, '图纸需求加载失败') }
      finally { if (session === this.formSession) this.formLoading = false }
    },
    closeForm() { if (this.saving) return; this.formVisible = false; this.formSession += 1; this.uploading = false },
    async cancel(row) {
      if (this.writing || !(row.abilities || {}).cancel) return
      const { id, version } = row
      const context = this.context
      const sequence = this.detailSequence
      const isCurrent = () => !this._isDestroyed && context === this.context
      this.cancelling = id
      try {
        let result
        try {
          result = await this.$prompt('取消后原交图记录与绘图统计仍保留，该需求不能再交图、确认或被新订单选用；如需新方案可重新提图纸需求。请填写取消原因（1至500字）。', '取消图纸需求', {
            inputType: 'textarea',
            inputValidator: value => !!(value && value.trim()) && Array.from(value.trim()).length <= 500 || '请填写 1 至 500 字的取消原因',
            confirmButtonText: '取消需求',
            cancelButtonText: '返回'
          })
        } catch { return }
        if (!isCurrent() || sequence !== this.detailSequence) return
        try {
          await cancelCrmDrawingRequest(id, { version, reason: result.value.trim() })
          if (!isCurrent()) return
          this.$message.success('图纸需求已取消')
        } catch (error) {
          if (!isCurrent()) return
          if (!error.response || error.response.status !== 409) {
            this.$message.error(crmError(error, '取消图纸需求失败'))
            return
          }
          this.$message.warning('图纸需求已变化，正在刷新，请核对后重试')
        }
        // 列表与详情都可能持有旧版本。提交期间已关闭或切换的详情不能被旧请求重新打开。
        this.changed()
        if (this.detailVisible && this.detail.id === id) await this.open(id)
      } finally { this.cancelling = null }
    },
    async remove(row) {
      if (this.writing || !(row.abilities || {}).delete) return
      const { id, version, title } = row; const context = this.context
      this.deleting = id
      try {
        try { await this.$confirm(`确认删除图纸需求“${title}”？仅从未交图的需求可删除，删除后无法恢复。`, '删除图纸需求', { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' }) } catch { return }
        if (context !== this.context || this._isDestroyed) return
        await deleteCrmDrawingRequest(id, { version })
        if (context !== this.context || this._isDestroyed) return
        if (this.detail.id === id) { this.detailVisible = false; this.detail = {} }
        if (this.form.id === id) this.closeForm()
        this.$message.success('图纸需求已删除'); this.changed()
      } catch (error) {
        if (context !== this.context || this._isDestroyed) return
        this.$message.error(crmError(error, '图纸需求删除失败，请刷新后重试'))
        this.changed()
        if (this.detailVisible && this.detail.id === id) this.open(id)
      } finally { this.deleting = null }
    },
    async save() {
      if (this.saving || this.formLoading || this.uploading || this.formError) return
      if (!this.formSubject.subject_type || !this.formSubject.subject_id) return this.$message.warning('未取得来源业务，请关闭后重新打开图纸需求')
      if (!this.form.title || !this.form.requirement || !this.form.technician_legacy_id) return this.$message.warning('请填写图纸需求、详细要求并指派负责技术')
      const session = this.formSession
      const payload = { id: this.form.id, version: this.form.version, ...this.formSubject, title: this.form.title, requirement: this.form.requirement, technician_legacy_id: this.form.technician_legacy_id, reference_attachment_ids: Array.from(new Set(this.referenceRows.map(row => row.id))) }
      this.command = systemFormCommand(this.command, payload)
      this.saving = true
      try { await saveCrmDrawingRequest({ ...payload, request_key: this.command.id }); if (session !== this.formSession) return; this.$message.success('图纸需求已指派'); this.formVisible = false; this.formSession += 1; this.changed() }
      catch (error) { if (session === this.formSession) this.$message.error(crmError(error, '图纸需求保存失败')) }
      finally { this.saving = false }
    },
    async open(id, startDelivery = false) {
      const sequence = ++this.detailSequence
      this.confirming = null
      this.previewVisible = false; this.previewFile = null; this.downloadingFile = null
      this.detailVisible = true; this.detailLoading = true; this.detailError = ''; this.detail = {}
      try { const { data } = await getCrmDrawingRequest(id); if (sequence !== this.detailSequence) return; this.detail = data.data || data; if (startDelivery && (this.detail.abilities || {}).deliver) this.$nextTick(() => { const pending = this.detail.pending_modifications || []; if (pending.length === 1 && pending[0].can_modify) this.modify(pending[0]); else if (!pending.length) this.deliver() }) }
      catch (error) { if (sequence === this.detailSequence) this.detailError = crmError(error, '图纸需求详情加载失败') }
      finally { if (sequence === this.detailSequence) this.detailLoading = false }
    },
    deliver() {
      if (this.writing || !(this.detail.abilities || {}).deliver) return
      this.$refs.register.open({ source: { type: 'drawing_request', id: this.detail.id, version: this.detail.version }, sourceLabel: this.detail.title, designer: this.metadata.current_user })
    },
    modify(row) {
      if (this.writing || !row.can_modify || this.detailLoading) return
      this.$refs.register.open({ action: 'modify', source: { type: 'drawing_request', id: this.detail.id, version: this.detail.version }, sourceLabel: this.detail.title, designer: this.metadata.current_user, drawing: { ...row, id: row.drawing_id, current_revision_id: row.current_revision_id, current_version: row.current_version }, lockedDrawing: true, modificationOpinion: row.return_reason, modificationVersion: row.version_no, returnRequestRevisionId: row.return_request_revision_id || row.id })
    },
    delivered() { this.changed(); if (this.detailVisible) this.open(this.detail.id) },
    changed() { if (!this.dialogOnly) this.load(); this.$emit('changed') },
    async requestChanges(row) {
      if (this.writing || !row.can_request_changes) return
      const requestId = this.detail.id; const version = this.detail.version; const sequence = this.detailSequence
      this.requestingChanges = row.id
      try {
        let result
        try { result = await this.$prompt(`请填写 ${row.drawing_no} V${row.version_no} 需要修改的内容。`, '要求技术修改图纸', { inputType: 'textarea', inputValidator: value => !!(value && value.trim()) && value.trim().length <= 1000 || '请填写1至1000字修改意见', confirmButtonText: '要求修改', cancelButtonText: '取消' }) } catch { return }
        if (sequence !== this.detailSequence || !this.detailVisible) return
        const { data } = await returnCrmDrawingRequestRevision(requestId, row.id, { version, reason: result.value.trim() })
        this.$message.success('已要求技术修改此版图纸'); this.changed()
        if (sequence === this.detailSequence && this.detailVisible) this.detail = data.data || data
      } catch (error) { this.$message.error(crmError(error, '要求修改失败')); if (error.response && error.response.status === 409 && sequence === this.detailSequence && this.detailVisible) this.open(requestId) }
      finally { this.requestingChanges = null }
    },
    async confirm(row) {
      if (this.writing || !this.detailVisible || !row.can_confirm || row.confirmed_at) return
      const { id: requestId, version } = this.detail
      const context = this.context
      const sequence = this.detailSequence
      // 填写依据和提交请求都可能跨越商机切换、主动关闭或同一需求再次打开。
      const isCurrent = () => sequence === this.detailSequence && context === this.context &&
        this.detailVisible && this.detail.id === requestId
      this.confirming = row.id
      try {
        let result
        try {
          result = await this.$prompt(`记录客户已确认 ${row.drawing_no} V${row.version_no}，请填写确认依据（最多 1000 字）。`, '客户确认图纸版本', {
            inputType: 'textarea',
            inputValidator: value => !!(value && value.trim()) && Array.from(value.trim()).length <= 1000 || '请填写 1 至 1000 字的客户确认依据',
            confirmButtonText: '确认此版',
            cancelButtonText: '取消'
          })
        } catch { return }
        if (!isCurrent()) return
        const { data } = await confirmCrmDrawingRequestRevision(requestId, row.id, { version, reason: result.value.trim() })
        if (!isCurrent()) return
        this.detail = data.data || data
        this.$message.success('客户确认版本已记录')
        this.changed()
      } catch (error) {
        if (!isCurrent()) return
        this.$message.error(crmError(error, '客户确认记录失败'))
        if (error.response && error.response.status === 409) this.open(requestId)
      } finally {
        if (sequence === this.detailSequence) this.confirming = null
      }
    }
  }
}
</script>

<style scoped>
.crm-drawing-requests {
  min-width: 0;
  box-sizing: border-box;
}
.crm-drawing-requests--compact > .crm-opportunity-section {
  margin: 0 0 12px;
}
.crm-drawing-requests--compact > .crm-inline .crm-actions {
  margin-left: 0;
}
.crm-drawing-requests > .crm-inline {
  flex-wrap: wrap;
  gap: 12px;
}
.crm-drawing-requests > .crm-inline .el-input {
  width: 240px;
  max-width: 100%;
}
.crm-drawing-requests ::v-deep .el-button--text {
  color: #008b4b;
}
.crm-drawing-requests ::v-deep .el-table th.el-table__cell {
  background: #f8fafc;
  color: #475569;
}
.crm-drawing-requests ::v-deep .el-table .cell {
  word-break: break-word;
  overflow-wrap: anywhere;
}
.crm-drawing-requests ::v-deep .el-table__expanded-cell {
  padding: 0;
}
.crm-drawing-group {
  min-width: 0;
  padding: 12px 16px;
  box-sizing: border-box;
}
.crm-drawing-actions {
  gap: 12px;
}
.crm-drawing-actions .el-button + .el-button {
  margin-left: 0;
}
.crm-drawing-group .crm-pager {
  padding: 12px 0 0;
}
.crm-drawing-requests ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
  color: #ffffff;
}
.crm-drawing-requests ::v-deep .el-pagination.is-background .el-pager li:not(.disabled):hover {
  color: #008b4b;
}
.crm-drawing-requirement {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.crm-drawing-cancellation {
  margin-top: 12px;
  padding: 10px 14px;
  min-width: 0;
  box-sizing: border-box;
  background: #f8fafc;
  border-radius: 6px;
  color: #475569;
  overflow-wrap: anywhere;
  line-height: 1.6;
}
.crm-drawing-cancellation .crm-inline > span {
  min-width: 0;
}
.crm-drawing-return {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  line-height: 1.6;
}
.crm-drawing-status.el-tag--success {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.crm-drawing-status.el-tag--warning {
  color: #d97706;
  background: #fffbeb;
  border-color: #fde68a;
}
.crm-drawing-status.el-tag--danger {
  color: #dc2626;
  background: #fef2f2;
  border-color: #fecaca;
}
.crm-drawing-versions {
  display: grid;
  gap: 10px;
  min-width: 0;
}
.crm-drawing-version {
  min-width: 0;
  padding: 12px 14px;
  border-left: 3px solid #e2e8f0;
  overflow-wrap: anywhere;
}
.crm-drawing-version.is-info {
  background: #f8fafc;
}
.crm-drawing-version.is-success {
  border-left-color: #008b4b;
}
.crm-drawing-version.is-warning {
  border-left-color: #d97706;
}
.crm-drawing-version.is-danger {
  border-left-color: #dc2626;
}
.crm-drawing-version-head {
  align-items: flex-start;
  justify-content: space-between;
}
.crm-drawing-version-title {
  flex: 1;
  color: #334155;
}
.crm-drawing-version-name {
  min-width: 0;
}
.crm-drawing-version-badge {
  flex-shrink: 0;
  font-weight: 600;
}
.crm-drawing-version-status {
  max-width: 100%;
  height: auto;
  line-height: 20px;
  white-space: normal;
}
.crm-drawing-version-meta {
  margin-top: 6px;
  color: #64748b;
  font-size: 13px;
}
.crm-drawing-version-return {
  margin-top: 8px;
}
.crm-drawing-version-files {
  margin-top: 8px;
}
.crm-drawing-file {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
  padding: 4px 0;
  box-sizing: border-box;
}
.crm-drawing-file + .crm-drawing-file {
  border-top: 1px solid #e2e8f0;
}
.crm-drawing-file-name {
  flex: 1;
  min-width: 0;
  text-align: left;
  white-space: normal;
  overflow-wrap: anywhere;
}
.crm-drawing-file-actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 12px;
}
.crm-drawing-file .el-button--text {
  color: #008b4b;
}
.crm-drawing-file .el-button--text.is-disabled {
  color: #94a3b8;
}
.crm-drawing-file-actions .el-button + .el-button {
  margin-left: 0;
}
.crm-drawing-version-actions {
  margin-top: 10px;
  padding-top: 6px;
  border-top: 1px solid #e2e8f0;
}
.crm-drawing-version-actions .el-button {
  min-width: 0;
  max-width: 100%;
  min-height: 32px;
  margin: 0;
  white-space: normal;
  text-align: left;
}
</style>
