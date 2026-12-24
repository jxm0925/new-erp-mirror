<template>
  <el-dialog
    class="opportunity-picker"
    title="从商机选择客户资料"
    width="min(860px, calc(100vw - 48px))"
    append-to-body
    :visible="visible"
    :close-on-click-modal="false"
    :close-on-press-escape="!submitting"
    :show-close="!submitting"
    @update:visible="$emit('update:visible', $event)"
  >
    <div class="picker-tools">
      <label>
        归入合同附件类型
        <el-select v-model="attachmentType" size="small" :disabled="submitting" @change="changeType">
          <el-option v-for="type in types" :key="type.type" :value="type.type" :label="type.label" />
        </el-select>
      </label>
      <span class="format-hint">{{ formatHint }}</span>
    </div>
    <div class="picker-tools">
      <label>
        资料分类
        <el-select v-model="category" size="small" :disabled="submitting" @change="search">
          <el-option label="全部" value="" />
          <el-option label="商机需求资料" value="requirement" />
          <el-option label="商机报价" value="quotation" />
          <el-option label="商机合同" value="contract" />
          <el-option label="商机方案" value="solution" />
          <el-option label="线索资料" value="lead" />
        </el-select>
      </label>
      <el-input v-model="keyword" size="small" clearable maxlength="255" placeholder="搜索文件名"
        :disabled="submitting" @keyup.enter.native="search" @clear="search" />
      <el-button type="primary" size="small" icon="el-icon-search" :disabled="submitting" @click="search">搜索</el-button>
      <el-button size="small" icon="el-icon-refresh" :disabled="submitting" @click="reset">重置</el-button>
    </div>
    <div ref="results" v-loading="loading" class="picker-results">
      <el-alert v-if="error" :title="error" type="error" show-icon :closable="false" />
      <div v-else-if="loading || !rows.length" class="picker-empty">
        {{ loading ? '' : category || filter ? '未找到匹配的资料' : '来源商机暂无可选资料' }}
      </div>
      <table v-else>
        <thead>
          <tr>
            <th class="check" :title="pageExceedsLimit ? '超出单次上限，请逐份选择' : '选择本页可用资料'">
              <el-checkbox :value="allChecked" :indeterminate="someChecked && !allChecked" aria-label="选择本页可用资料"
                :disabled="!eligible.length || pageExceedsLimit || submitting" @change="toggle(eligible, $event)" />
            </th>
            <th><span class="desktop-title">文件名称</span><span class="mobile-title">选择本页可用资料</span></th>
            <th class="source">资料来源 / 版本</th>
            <th class="size">大小</th>
            <th class="uploader">上传人 / 日期</th>
            <th class="actions">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.crm_attachment_id" :class="{ 'is-checked': selectedIds.has(row.crm_attachment_id) }">
            <td class="check">
              <el-checkbox :value="selectedIds.has(row.crm_attachment_id)" :aria-label="row.name"
                :disabled="!selectable(row) || submitting || (selected.length >= limit && !selectedIds.has(row.crm_attachment_id))"
                @change="toggle([row], $event)" />
            </td>
            <td class="file">
              {{ row.name }}
              <span v-if="added(row)" class="added">已加入</span>
              <small v-else-if="!selectable(row)">{{ row.allowed_order_types.includes('public_attachment') ? '该格式请选订单附件' : '不支持当前类型' }}</small>
            </td>
            <td class="source">
              {{ row.category_label }}
              <small>{{ [row.version_label, row.status_label].filter(Boolean).join(' · ') }}</small>
            </td>
            <td class="size">{{ fileSize(row.file_size) }}</td>
            <td class="uploader">
              {{ row.uploaded_by_name || '—' }}
              <small>{{ erpDateTime(row.created_at, 10) || '—' }}</small>
            </td>
            <td class="actions">
              <el-button v-if="row.can_preview" size="mini" type="text" :disabled="submitting" @click="preview(row)">预览</el-button>
              <el-button size="mini" type="text" :disabled="submitting || !!downloading" :loading="downloading === row" @click="download(row)">下载</el-button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <el-pagination
      background small
      layout="total, sizes, prev, pager, next, jumper"
      :page-sizes="[10, 20, 50, 100]"
      :pager-count="5"
      :current-page="page"
      :page-size="pageSize"
      :total="total"
      :disabled="submitting"
      @size-change="resize"
      @current-change="load"
    />
    <div slot="footer" class="picker-footer">
      <el-popover v-if="visible && selected.length" placement="top" trigger="click">
        <div class="selected-list">
          <div v-for="row in selected" :key="row.crm_attachment_id" class="selected-item">
            <span>{{ row.name }}</span>
            <el-button type="text" size="mini" :disabled="submitting" @click="toggle([row], false)">移除</el-button>
          </div>
        </div>
        <el-button slot="reference" type="text" size="small">已选 {{ selected.length }} 份 / 上限 {{ limit }} 份 <i class="el-icon-arrow-up" /></el-button>
      </el-popover>
      <span v-else>已选 0 份 / 上限 {{ limit }} 份</span>
      <el-button size="small" :disabled="submitting" @click="$emit('update:visible', false)">取消</el-button>
      <el-button type="primary" size="small" :loading="submitting"
        :disabled="loading || !!error || !selected.length" @click="submit">加入合同附件（{{ selected.length }}）</el-button>
    </div>
    <sales-order-attachment-preview-dialog
      class="picker-preview"
      :visible.sync="previewVisible"
      :file="previewFile"
      :preview-request="previewRequest"
      :download-request="downloadRequest"
    />
  </el-dialog>
</template>

<script>
import { importSalesOrderOpportunityAttachments, listSalesOrderOpportunityAttachments, readSalesOrderOpportunityAttachment } from '@/api/erp/sales'
import { erpDateTime } from '@/utils/dateTime'
import { contractAttachmentRules } from './attachmentRules'
import SalesOrderAttachmentPreviewDialog from './SalesOrderAttachmentPreviewDialog.vue'

export default {
  name: 'OpportunityAttachmentPickerDialog',
  components: { SalesOrderAttachmentPreviewDialog },
  props: {
    visible: Boolean,
    opportunityId: [Number, String],
    salesOrderId: [Number, String],
    draftToken: String,
    existingCrmAttachmentIds: { type: Array, default: () => [] }
  },
  data: () => ({
    types: contractAttachmentRules, limit: 20,
    attachmentType: 'customer_agreement',
    category: '', keyword: '', filter: '', rows: [], selected: [],
    page: 1, pageSize: 10, total: 0, sequence: 0,
    loading: false, submitting: false, error: '',
    previewVisible: false, previewFile: null, downloading: null
  }),
  computed: {
    context() { return [this.opportunityId, this.salesOrderId, this.draftToken].join(':') },
    params() { return { opportunity_id: this.opportunityId, sales_order_id: this.salesOrderId || null } },
    formatHint() {
      // 商机导入按后端白名单，合同与技术协议都支持完整 Office 格式。
      const type = this.attachmentType === 'contract' ? 'customer_agreement' : this.attachmentType
      return this.types.find(rule => rule.type === type).title
    },
    existingIds() { return new Set(this.existingCrmAttachmentIds.map(Number)) },
    selectedIds() { return new Set(this.selected.map(row => row.crm_attachment_id)) },
    eligible() { return this.rows.filter(this.selectable) },
    uncheckedCount() { return this.eligible.filter(row => !this.selectedIds.has(row.crm_attachment_id)).length },
    allChecked() { return this.eligible.length > 0 && !this.uncheckedCount },
    someChecked() { return this.uncheckedCount < this.eligible.length },
    pageExceedsLimit() { return this.selected.length + this.uncheckedCount > this.limit }
  },
  watch: {
    visible: {
      immediate: true,
      handler(open) {
        this.sequence++
        this.rows = []
        this.total = 0
        this.selected = []
        this.previewVisible = false
        this.previewFile = null
        if (open) {
          this.attachmentType = 'customer_agreement'
          this.reset()
        }
      }
    },
    context() {
      if (this.visible) this.$emit('update:visible', false)
    },
    existingIds() {
      if (this.visible) this.selected = this.selected.filter(this.selectable)
    }
  },
  methods: {
    erpDateTime,
    reset() {
      this.category = ''
      this.keyword = ''
      this.pageSize = 10
      this.search()
    },
    search() {
      this.filter = this.keyword.trim()
      this.load(1)
    },
    resize(size) {
      this.pageSize = size
      this.load(1)
    },
    async load(page) {
      if (!this.visible || this.submitting) return
      const sequence = ++this.sequence
      this.loading = true
      this.error = ''
      this.page = page
      try {
        const { data } = await listSalesOrderOpportunityAttachments({
          ...this.params, category: this.category || undefined, keyword: this.filter, page, per_page: this.pageSize
        })
        if (sequence !== this.sequence) return
        this.rows = data.data
        this.total = Number(data.meta.total)
        if (this.$refs.results) this.$refs.results.scrollTop = 0
      } catch (error) {
        if (sequence !== this.sequence) return
        this.rows = []
        this.total = 0
        this.error = error.userMessage || '资料读取失败，请重新搜索'
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    added(row) { return this.existingIds.has(Number(row.crm_attachment_id)) },
    selectable(row) { return !this.added(row) && row.allowed_order_types.includes(this.attachmentType) },
    changeType() {
      const remaining = this.selected.filter(this.selectable)
      if (remaining.length !== this.selected.length) this.$message.info('已移除不支持当前类型的文件')
      this.selected = remaining
    },
    toggle(rows, checked) {
      // 仅更新当前操作的 ID，翻页或切换资料分类不影响其他已选文件。
      const selection = new Map(this.selected.map(row => [row.crm_attachment_id, row]))
      for (const row of rows) {
        if (checked && this.selectable(row)) selection.set(row.crm_attachment_id, row)
        else selection.delete(row.crm_attachment_id)
      }
      this.selected = Array.from(selection.values())
    },
    preview(row) {
      const file = { ...row, attachment_id: row.crm_attachment_id, file_name: row.name }
      this.previewFile = file
      // 共用预览弹窗同时监听文件与开关，分两步更新以免重复读取大文件。
      this.$nextTick(() => {
        if (this.visible && this.previewFile === file) this.previewVisible = true
      })
    },
    previewRequest(id) { return readSalesOrderOpportunityAttachment(id, { ...this.params, inline: 1 }) },
    downloadRequest(id) { return readSalesOrderOpportunityAttachment(id, { ...this.params, inline: 0 }) },
    async download(row) {
      this.downloading = row
      try {
        const { data } = await this.downloadRequest(row.crm_attachment_id)
        const url = URL.createObjectURL(data)
        const link = document.createElement('a')
        link.href = url
        link.download = row.name
        link.click()
        window.setTimeout(() => URL.revokeObjectURL(url), 30000)
      } catch {
        this.$message.error('资料下载失败，请稍后重试')
      } finally {
        if (this.downloading === row) this.downloading = null
      }
    },
    async submit() {
      if (this.submitting || this.loading || !this.selected.length || this.error) return
      if (!this.salesOrderId && !this.draftToken) return this.$message.warning('请先保存销售订单草稿，再加入合同附件')
      const context = this.context
      this.submitting = true
      try {
        const { data } = await importSalesOrderOpportunityAttachments({
          ...this.params, draft_token: this.salesOrderId ? undefined : this.draftToken,
          attachment_type: this.attachmentType, crm_attachment_ids: Array.from(this.selectedIds)
        })
        if (this._isDestroyed || context !== this.context) return
        this.$emit('imported', data.data)
        this.$emit('update:visible', false)
        this.$message.success(data.message || '已加入合同附件')
      } catch (error) {
        this.$message.error(error.userMessage || '加入合同附件失败，请稍后重试')
      } finally {
        this.submitting = false
      }
    },
    fileSize(bytes) {
      if (bytes == null) return '—'
      if (bytes < 1024) return bytes + ' B'
      if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB'
      return (bytes / 1048576).toFixed(1) + ' MB'
    }
  }
}
</script>

<style scoped>
.opportunity-picker ::v-deep .el-dialog:not(.is-fullscreen) {
  max-width: calc(100vw - 48px);
  max-height: min(85vh, calc(100vh - 48px));
  border-radius: 12px;
}
.opportunity-picker ::v-deep .el-dialog__title {
  color: #1e293b;
  font-size: 17px;
  font-weight: 600;
}
.opportunity-picker ::v-deep .el-dialog__body {
  padding: 12px 20px;
}
.opportunity-picker ::v-deep .el-dialog__footer {
  padding: 14px 20px;
  border-top: 1px solid #e2e8f0;
}
.picker-preview ::v-deep .el-dialog__header {
  padding-right: 46px;
  overflow-wrap: anywhere;
}
.picker-preview ::v-deep .el-loading-spinner .path,
.opportunity-picker ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.opportunity-picker .el-button--text:not(.is-disabled):active,
.selected-item .el-button--text:not(.is-disabled):active {
  color: #006334;
}
.picker-tools,
.picker-tools label,
.picker-footer,
.selected-item,
.opportunity-picker .el-pagination {
  display: flex;
  align-items: center;
  min-width: 0;
  gap: 10px;
  font-size: 13px;
  color: #475569;
}
.picker-tools,
.picker-footer,
.opportunity-picker .el-pagination {
  flex-wrap: wrap;
}
.picker-tools {
  margin-bottom: 12px;
}
.picker-tools .el-select {
  width: 158px;
  min-width: 0;
}
.picker-tools .el-input,
.format-hint {
  flex: 1 1 180px;
  min-width: 0;
}
.picker-tools .el-button,
.picker-footer .el-button {
  margin: 0;
}
.format-hint,
small,
.picker-empty {
  color: #64748b;
  font-size: 12px;
}
.picker-results {
  max-height: min(45vh, 480px);
  overflow-y: auto;
  overscroll-behavior: contain;
}
.picker-empty {
  padding: 60px 0;
  text-align: center;
}
table {
  width: 100%;
  table-layout: fixed;
  border-spacing: 0;
  font-size: 13px;
  text-align: left;
  color: #334155;
}
th,
td {
  padding: 9px 8px;
  border-bottom: 1px solid #f1f5f9;
  overflow-wrap: anywhere;
}
th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f8fafc;
  color: #475569;
}
tbody tr:hover,
tr.is-checked {
  background: #f0fdf4;
}
.check {
  width: 40px;
  text-align: center;
}
.mobile-title {
  display: none;
}
.source {
  width: 132px;
}
.size {
  width: 88px;
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.uploader {
  width: 118px;
}
.actions {
  width: 108px;
  text-align: center;
  white-space: nowrap;
}
small {
  display: block;
}
.added {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 4px;
  color: #008b4b;
  background: #dcfce7;
  font-size: 12px;
}
.opportunity-picker .el-pagination {
  justify-content: flex-end;
  gap: 6px 0;
  padding: 12px 0 0;
}
.picker-footer > :first-child {
  margin-right: auto;
}
.selected-list {
  width: min(340px, calc(100vw - 80px));
  max-height: 36vh;
  overflow-y: auto;
}
.selected-item {
  justify-content: space-between;
  padding: 5px 0;
  overflow-wrap: anywhere;
}
@media (max-width: 780px) {
  .opportunity-picker ::v-deep .el-dialog__body,
  .opportunity-picker ::v-deep .el-dialog__footer {
    padding: 10px 12px;
  }
  .picker-tools label {
    flex: 1 1 100%;
    flex-wrap: wrap;
  }
  .picker-tools .el-select {
    flex: 1 1 135px;
  }
  .picker-results {
    max-height: none;
    overflow: visible;
  }
  table,
  tbody,
  thead {
    display: block;
  }
  tr {
    display: grid;
    grid-template-columns: 30px minmax(0, 1fr) auto;
    align-items: center;
    padding: 6px 0;
    border-bottom: 1px solid #e2e8f0;
  }
  th,
  td {
    padding: 3px;
    border: 0;
  }
  th:nth-child(n+3),
  .desktop-title {
    display: none;
  }
  .mobile-title {
    display: inline;
  }
  thead tr {
    background: #f8fafc;
  }
  thead th:nth-child(2) {
    grid-column: 2 / -1;
  }
  .check,
  .source,
  .size,
  .uploader,
  .actions {
    width: auto;
  }
  .file {
    grid-column: 2 / -1;
    font-weight: 600;
  }
  .source,
  .uploader {
    grid-column: 2;
  }
  .actions {
    text-align: right;
  }
}
@media (max-width: 480px) {
  .picker-footer > :first-child {
    flex-basis: 100%;
    text-align: left;
  }
  .opportunity-picker ::v-deep .el-pagination.is-background.el-pagination--small .el-pager li {
    margin: 0 1px;
    padding: 0 2px;
  }
}
</style>
