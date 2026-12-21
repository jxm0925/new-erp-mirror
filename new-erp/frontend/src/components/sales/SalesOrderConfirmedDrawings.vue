<template>
  <section :class="inline ? 'inline-drawings' : 'confirmed-drawings'">
    <template v-if="inline">
      <div class="inline-drawing-files">
        <slot name="heading" />
        <span v-for="version in versions" :key="version.request_revision_id" class="drawing-pill">
          <span class="drawing-tag is-confirmed" :title="confirmationTitle(version)">确认 V{{ version.version_no }}</span>
          <span v-for="file in drawingFiles(version)" :key="file.file_id || 0" class="drawing-part">
            <span class="drawing-name" :title="file.original_name || versionLabel(version)">{{ file.original_name || versionLabel(version) }}</span>
            <button v-if="canReadFiles && previewable(file)" type="button" @click="preview(file)">预览</button>
            <button v-if="canReadFiles" type="button" @click="download(file)">下载</button>
          </span>
          <button v-if="editable" type="button" class="drawing-remove" title="移除整个确认版本" @click="remove(version)">移除</button>
        </span>
        <slot />
      </div>
      <slot name="actions" :openPicker="openPicker" />
    </template>
    <template v-else>
      <div class="confirmed-drawings-head">
        <div class="confirmed-drawings-title">
          <i class="el-icon-document-checked" />
          <strong>客户确认的方案 / 图纸</strong>
          <span class="confirmed-drawings-count">{{ versions.length }} 份</span>
        </div>
        <el-button v-if="editable" class="pick-version" size="small" type="success" plain :disabled="!customerId" @click="openPicker">选择客户确认版本</el-button>
      </div>
      <el-table v-if="versions.length" class="confirmed-drawings-table" :data="versions" size="mini" :cell-style="drawingCellStyle">
        <el-table-column label="来源需求" min-width="150">
          <template slot-scope="{row}">
            <div>{{ row.request_no || `需求 #${row.request_id}` }}<div class="drawing-secondary">{{ row.title || '' }}</div></div>
          </template>
        </el-table-column>
        <el-table-column label="图纸 / 文件" min-width="260">
          <template slot-scope="{row}">
            <div>
              {{ row.drawing_no }} · {{ row.drawing_name }}
              <div v-for="file in drawingFiles(row)" :key="file.file_id || 0" class="confirmed-drawing-file">
                <span class="drawing-secondary">{{ [file.file_type_label, file.original_name].filter(Boolean).join(' · ') }}</span>
                <el-button v-if="canReadFiles && previewable(file)" size="mini" type="text" @click="preview(file)">预览</el-button>
                <el-button v-if="canReadFiles" size="mini" type="text" @click="download(file)">下载</el-button>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="固定版本" width="82" align="center"><template slot-scope="{row}">V{{ row.version_no }}</template></el-table-column>
        <el-table-column label="客户确认记录" min-width="165">
          <template slot-scope="{row}">
            <div>{{ row.confirmed_by_name || '—' }}<div class="drawing-secondary">{{ row.confirmed_at || '—' }}</div></div>
          </template>
        </el-table-column>
        <el-table-column v-if="editable" label="操作" width="70" align="center">
          <template slot-scope="{row}">
            <el-button v-if="editable" size="mini" type="text" class="remove-version" @click="remove(row)">移除</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div v-else class="confirmed-drawings-empty">本行尚未关联客户确认版本</div>
    </template>
    <system-record-picker :visible.sync="pickerVisible" :request="requestCandidates" :params="pickerParams" :value="versions" value-key="request_revision_id" :columns="columns" :label="versionLabel" :selectable="selectable" :config="{title: '为本订单明细选择客户确认版本', placeholder: '图纸编号 / 名称'}" @confirm="picked" />
    <sales-order-attachment-preview-dialog :visible.sync="previewVisible" :file="previewFile" :preview-request="previewRequest" :download-request="downloadRequest" />
  </section>
</template>

<script>
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import SalesOrderAttachmentPreviewDialog from './SalesOrderAttachmentPreviewDialog.vue'
import { listConfirmedDrawingVersions, readOrderConfirmedDrawing, readConfirmedDrawingCandidate } from '@/api/erp/sales'

export default {
  name: 'SalesOrderConfirmedDrawings',
  components: { SystemRecordPicker, SalesOrderAttachmentPreviewDialog },
  props: {
    line: { type: Object, required: true },
    orderId: { type: [Number, String], default: null },
    customerId: { type: [Number, String], default: null },
    opportunityId: { type: [Number, String], default: null },
    inline: Boolean,
    editable: Boolean,
    frozenSources: { type: Object, default: () => ({}) }
  },
  data: () => ({ pickerVisible: false, openedContext: '', previewVisible: false, previewFile: null }),
  computed: {
    versions() { return (this.line.drawing_snapshot && this.line.drawing_snapshot.confirmed_versions) || [] },
    pickerParams() { return { customer_id: this.customerId, opportunity_id: this.opportunityId || undefined } },
    context() { return JSON.stringify([this.orderId, this.customerId, this.opportunityId, this.line.id || this.line.line_uuid]) },
    canReadFiles() { return !this.$can || this.$can('sales_order.view_attachment') },
    columns() { return [
      { prop: 'request_no', label: '来源需求', width: 160 },
      { prop: 'drawing_no', label: '图纸编号', width: 150 },
      { prop: 'drawing_name', label: '图纸名称', width: 180 },
      { prop: 'version_no', label: '版本', width: 65, format: row => `V${row.version_no}` },
      { prop: 'confirmed_by_name', label: '确认记录人', width: 110 },
      { prop: 'confirmed_at', label: '客户确认时间', width: 160 }
    ] }
  },
  watch: { context() { this.pickerVisible = false; this.previewVisible = false } },
  methods: {
    requestCandidates: listConfirmedDrawingVersions,
    drawingCellStyle({ column }) {
      return { '--drawing-label': JSON.stringify(column.label) }
    },
    versionLabel(row) { return `${row.drawing_no || row.drawing_name} V${row.version_no}` },
    confirmationTitle(row) {
      return [row.request_no || `需求 #${row.request_id}`, row.title, row.drawing_no, row.drawing_name, row.confirmed_by_name, row.confirmed_at].filter(Boolean).join(' · ')
    },
    selectable(row) { return Boolean(row.confirmed_at) && Number(row.customer_id) === Number(this.customerId) },
    openPicker() { this.openedContext = this.context; this.pickerVisible = true },
    picked(rows) {
      if (this.openedContext !== this.context) return
      if (rows.some(row => !this.selectable(row))) return this.$message.error('请先移除其他客户的图纸，再选择本客户确认版本')
      this.$emit('change', rows.map(row => ({ ...row })).sort((a, b) => Number(a.request_revision_id) - Number(b.request_revision_id)))
    },
    remove(row) { this.$emit('change', this.versions.filter(item => Number(item.request_revision_id) !== Number(row.request_revision_id))) },
    drawingFiles(row) {
      if (!row.files || !row.files.length) return [row]
      return row.files.map(file => ({ ...file, file_id: file.id, revision_id: row.revision_id, request_revision_id: row.request_revision_id, usage_id: row.usage_id }))
    },
    previewable(row) { return ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'].includes(row.mime_type) },
    requestFile(file, preview) {
      const sourceLine = this.frozenSources[file.request_revision_id] || (!this.editable ? this.line.id : null)
      if (this.orderId && sourceLine) return readOrderConfirmedDrawing(this.orderId, sourceLine, file.request_revision_id, preview, file.file_id)
      return readConfirmedDrawingCandidate(file)
    },
    preview(row) {
      this.previewFile = { ...row, _version: { ...row }, attachment_id: row.request_revision_id, file_name: row.original_name || this.versionLabel(row), can_preview: true, can_download: true }
      this.previewVisible = true
    },
    previewRequest() { return this.requestFile(this.previewFile._version, true) },
    downloadRequest() { return this.requestFile(this.previewFile._version, false) },
    async download(row) {
      try {
        const { data } = await this.requestFile(row, false)
        const url = URL.createObjectURL(new Blob([data], { type: row.mime_type || 'application/octet-stream' }))
        const link = document.createElement('a')
        link.href = url; link.download = row.original_name || this.versionLabel(row)
        document.body.appendChild(link); link.click(); link.remove()
        window.setTimeout(() => URL.revokeObjectURL(url), 30000)
      } catch (error) { this.$message.error(error.userMessage || '图纸下载失败，请稍后重试') }
    }
  }
}
</script>

<style scoped>
.inline-drawings,
.inline-drawing-files,
.inline-drawing-files ::v-deep .drawing-pill,
.inline-drawing-files ::v-deep .drawing-part {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 8px;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  font-size: 12px;
}
.inline-drawing-files {
  flex: 1 1 300px;
}
.inline-drawing-files ::v-deep .drawing-pill {
  min-height: 30px;
  padding: 4px 10px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  color: #334155;
  line-height: 18px;
}
.inline-drawing-files ::v-deep .drawing-tag {
  padding: 0 6px;
  border-radius: 8px;
  color: #475569;
  background: #f1f5f9;
  overflow-wrap: anywhere;
}
.inline-drawing-files ::v-deep .drawing-tag.is-confirmed {
  color: #00763f;
  background: #dcfce7;
}
.inline-drawing-files ::v-deep .drawing-name {
  min-width: 0;
  max-width: 16em;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.inline-drawing-files ::v-deep .drawing-pill button {
  border: 0;
  padding: 0;
  color: #008b4b;
  background: transparent;
  font: inherit;
  cursor: pointer;
  white-space: nowrap;
}
.inline-drawing-files ::v-deep .drawing-pill button.drawing-remove {
  color: #dc2626;
}
.inline-drawing-files ::v-deep .drawing-pill button:disabled {
  color: #94a3b8;
  cursor: not-allowed;
}
.inline-drawing-files ::v-deep .drawing-pill button:hover:not(:disabled) {
  text-decoration: underline;
}

.confirmed-drawings {
  container-type: inline-size;
  min-width: 0;
  margin-bottom: 14px;
  box-sizing: border-box;
}
.confirmed-drawings-head,
.confirmed-drawings-title {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 8px;
}
.confirmed-drawings-head {
  justify-content: space-between;
  margin-bottom: 10px;
}
.confirmed-drawings-title i {
  color: #008b4b;
  font-size: 15px;
}
.confirmed-drawings-title strong {
  color: #1e293b;
  font-size: 13px;
  font-weight: 700;
}
.confirmed-drawings-count {
  padding: 1px 8px;
  border-radius: 10px;
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  color: #00763f;
  font-size: 12px;
  font-weight: 600;
  line-height: 18px;
}
.pick-version {
  border-radius: 6px;
}
.pick-version.is-disabled.is-plain {
  color: #94a3b8;
  background: #f8fafc;
  border-color: #e2e8f0;
}
.pick-version:not(.is-disabled) {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #00763f;
}
.pick-version:not(.is-disabled):hover,
.pick-version:not(.is-disabled):focus {
  background: #ecfdf5;
  border-color: #008b4b;
  color: #006334;
}
.confirmed-drawings-empty {
  padding: 10px 12px;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
  background: #f8fafc;
  color: #94a3b8;
  text-align: center;
  font-size: 12px;
  line-height: 20px;
}
.confirmed-drawings-table {
  min-width: 0;
  border-radius: 6px;
  color: #334155;
}
.confirmed-drawings-table::before {
  display: none;
}
.confirmed-drawings-table ::v-deep th.el-table__cell {
  background: #f8fafc;
  color: #475569;
}
.confirmed-drawings-table ::v-deep th.el-table__cell,
.confirmed-drawings-table ::v-deep td.el-table__cell {
  padding: 8px 0;
  border-bottom: 1px solid #f1f5f9;
}
.confirmed-drawings-table ::v-deep .el-table__row:hover > td.el-table__cell {
  background: #f4fbf7;
}
.confirmed-drawings-table ::v-deep .cell {
  overflow-wrap: anywhere;
  line-height: 20px;
}
.drawing-secondary {
  color: #64748b;
  min-width: 0;
}
.confirmed-drawing-file {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 4px 12px;
  min-width: 0;
}
.confirmed-drawing-file .el-button + .el-button {
  margin-left: 0;
}
.confirmed-drawings-table .el-button--text {
  color: #008b4b;
  padding: 3px 0;
}
.confirmed-drawings-table .el-button--text:hover,
.confirmed-drawings-table .el-button--text:focus {
  color: #00763f;
  text-decoration: underline;
}
.confirmed-drawings-table .remove-version {
  color: #ef4444;
}
.confirmed-drawings-table .remove-version:hover,
.confirmed-drawings-table .remove-version:focus {
  color: #dc2626;
}

@container (max-width: 730px) {
  .confirmed-drawings-table ::v-deep .el-table__header-wrapper,
  .confirmed-drawings-table ::v-deep colgroup {
    display: none;
  }
  .confirmed-drawings-table ::v-deep .el-table__body,
  .confirmed-drawings-table ::v-deep tbody,
  .confirmed-drawings-table ::v-deep .el-table__row {
    display: block;
    box-sizing: border-box;
    width: 100% !important;
  }
  .confirmed-drawings-table ::v-deep .el-table__row {
    padding: 6px 0;
    border-bottom: 1px solid #f1f5f9;
  }
  .confirmed-drawings-table ::v-deep td.el-table__cell {
    display: block;
    padding: 3px 0;
    border: 0;
    text-align: left;
  }
  .confirmed-drawings-table ::v-deep td .cell {
    display: grid;
    grid-template-columns: 76px minmax(0, 1fr);
    justify-items: start;
    padding: 0;
  }
  .confirmed-drawings-table ::v-deep td .cell::before {
    content: var(--drawing-label);
    color: #64748b;
  }
}
</style>
