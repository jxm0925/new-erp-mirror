<template>
  <section :class="inline ? 'inline-drawings' : 'confirmed-drawings'">
    <template v-if="inline">
      <div class="inline-drawing-files">
        <slot name="heading" />
        <template v-for="version in versions">
          <span
            v-for="file in confirmedFiles(version)"
            :key="version.request_revision_id + ':' + file.id"
            class="drawing-pill confirmed-pill"
            :title="confirmationTitle(version)"
          >
            <span class="drawing-tag is-confirmed">确认 V{{ version.version_no }}</span>
            <span class="drawing-name" :title="[file.original_name, confirmationTitle(version)].join(' · ')">{{ file.original_name || versionLabel(version) }}</span>
            <button v-if="canReadFiles && previewable(file)" type="button" @click="preview(version, file)">预览</button>
            <button v-if="canReadFiles" type="button" @click="download(version, file)">下载</button>
            <button v-if="editable" type="button" class="drawing-remove" @click="remove(version, file)">移除</button>
          </span>
        </template>
        <slot />
      </div>
      <slot name="actions" :openPicker="openPicker" />
    </template>
    <template v-else>
      <div class="confirmed-drawings-head">
        <div class="confirmed-drawings-title">
          <i class="el-icon-document-checked" />
          <strong>客户确认的方案 / 图纸</strong>
          <span class="confirmed-drawings-count">{{ fileCount }} 份图纸</span>
        </div>
        <el-button v-if="editable" class="pick-version" size="small" type="success" plain :disabled="!customerId" @click="openPicker">关联客户确认图纸</el-button>
      </div>
      <el-table v-if="versions.length" class="confirmed-drawings-table" :data="versions" size="mini" :cell-style="drawingCellStyle">
        <el-table-column label="来源需求" min-width="176">
          <template slot-scope="{row}">
            <div>{{ row.request_no || `需求 #${row.request_id}` }}<div class="drawing-secondary">{{ row.title || '' }}</div></div>
          </template>
        </el-table-column>
        <el-table-column label="图纸 / 文件" min-width="260">
          <template slot-scope="{row}">
            <div>
              {{ row.drawing_no }} · {{ row.drawing_name }}
              <div v-for="file in confirmedFiles(row)" :key="file.id" class="confirmed-drawing-file">
                <span class="drawing-secondary">{{ [file.file_type_label, file.original_name].filter(Boolean).join(' · ') }}</span>
                <el-button v-if="canReadFiles && previewable(file)" size="mini" type="text" @click="preview(row, file)">预览</el-button>
                <el-button v-if="canReadFiles" size="mini" type="text" @click="download(row, file)">下载</el-button>
                <el-button v-if="editable" size="mini" type="text" class="remove-version" @click="remove(row, file)">移除</el-button>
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
            <el-button size="mini" type="text" class="remove-version" @click="remove(row)">移除整版</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div v-else class="confirmed-drawings-empty">本行尚未关联客户确认图纸</div>
    </template>
    <confirmed-drawing-file-picker
      v-if="editable"
      :visible.sync="pickerVisible"
      :params="pickerParams"
      :other-line-drawings="otherLineDrawings"
      :value="versions"
      :selectable="selectable"
      @confirm="picked"
    >
      <template slot="actions" slot-scope="{ row, file }">
        <div v-if="canReadFiles" class="candidate-actions">
          <el-button v-if="previewable(file)" type="text" size="mini" :disabled="file.can_download === false" @click="preview(row, file)">预览</el-button>
          <el-button type="text" size="mini" :disabled="file.can_download === false" @click="download(row, file)">下载</el-button>
        </div>
      </template>
    </confirmed-drawing-file-picker>
    <sales-order-attachment-preview-dialog :visible.sync="previewVisible" :file="previewFile" :preview-request="previewRequest" :download-request="downloadRequest" />
  </section>
</template>

<script>
import ConfirmedDrawingFilePicker, { confirmedFileCount, confirmedFiles, selectedVersion } from './ConfirmedDrawingFilePicker.vue'
import SalesOrderAttachmentPreviewDialog from './SalesOrderAttachmentPreviewDialog.vue'
import { readOrderConfirmedDrawing, readConfirmedDrawingCandidate } from '@/api/erp/sales'

export default {
  name: 'SalesOrderConfirmedDrawings',
  components: { ConfirmedDrawingFilePicker, SalesOrderAttachmentPreviewDialog },
  props: {
    line: { type: Object, required: true },
    orderId: { type: [Number, String], default: null },
    otherLineDrawings: { type: Array, default: () => [] },
    customerId: { type: [Number, String], default: null },
    opportunityId: { type: [Number, String], default: null },
    inline: Boolean,
    editable: Boolean,
    frozenSources: { type: Object, default: () => ({}) }
  },
  data: () => ({ pickerVisible: false, openedContext: '', previewVisible: false, previewFile: null }),
  computed: {
    versions() { return (this.line.drawing_snapshot && this.line.drawing_snapshot.confirmed_versions) || [] },
    pickerParams() {
      return {
        customer_id: this.customerId,
        opportunity_id: this.opportunityId || undefined,
        exclude_order_id: this.orderId || undefined
      }
    },
    context() { return JSON.stringify([this.orderId, this.customerId, this.opportunityId, this.line.id || this.line.line_uuid]) },
    canReadFiles() { return !this.$can || this.$can('sales_order.view_attachment') },
    fileCount() { return confirmedFileCount(this.versions) }
  },
  watch: { context() { this.pickerVisible = false; this.previewVisible = false } },
  methods: {
    confirmedFiles,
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
      if (this.openedContext !== this.context || !this.editable) return
      this.$emit('change', rows.slice().sort((a, b) => a.request_revision_id - b.request_revision_id))
    },
    remove(row, file) {
      const remaining = file ? confirmedFiles(row).filter(item => item.id !== file.id) : []
      this.$emit('change', this.versions.flatMap(version => {
        if (version.request_revision_id !== row.request_revision_id) return [version]
        return remaining.length ? [selectedVersion(version, remaining)] : []
      }))
    },
    previewable(row) { return ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'].includes(row.mime_type) },
    requestFile(row, file, preview) {
      // 同版不同设备的冻结范围按行独立。即使别的行已存这份文件，本行新勾选仍用 CRM 的候选权限。
      const lines = this.frozenSources[`${row.request_revision_id}:${file.id}`] || []
      if (this.orderId && this.line.id && (!this.editable || lines.includes(this.line.id))) {
        return readOrderConfirmedDrawing(this.orderId, this.line.id, row.request_revision_id, preview, file.id)
      }
      return readConfirmedDrawingCandidate({ ...row, file_id: file.id })
    },
    preview(row, file) {
      const target = { ...file, _version: row, attachment_id: row.request_revision_id, file_name: file.original_name || this.versionLabel(row), can_preview: true, can_download: true }
      this.previewFile = target
      // 公共预览弹窗分别监听 file 和 visible。先更新文件再打开，避免大图被重复请求。
      this.$nextTick(() => {
        if (this.previewFile === target) this.previewVisible = true
      })
    },
    previewRequest() { return this.requestFile(this.previewFile._version, this.previewFile, true) },
    downloadRequest() { return this.requestFile(this.previewFile._version, this.previewFile, false) },
    async download(row, file) {
      try {
        const { data } = await this.requestFile(row, file, false)
        const url = URL.createObjectURL(new Blob([data], { type: file.mime_type || 'application/octet-stream' }))
        const link = document.createElement('a')
        link.href = url; link.download = file.original_name || this.versionLabel(row)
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
.inline-drawing-files ::v-deep .drawing-pill {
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
  container-type: inline-size;
}
.candidate-actions {
  flex-shrink: 0;
  white-space: nowrap;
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
@container (min-width: 300px) {
  .inline-drawing-files .drawing-pill.confirmed-pill {
    flex-wrap: nowrap;
  }
  .confirmed-pill .drawing-tag,
  .confirmed-pill button {
    flex-shrink: 0;
  }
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
    grid-template-columns: 94px minmax(0, 1fr);
    justify-items: start;
    padding: 0;
  }
  .confirmed-drawings-table ::v-deep td .cell::before {
    content: var(--drawing-label);
    color: #64748b;
  }
}
</style>
