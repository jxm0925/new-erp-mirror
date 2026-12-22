<template>
  <el-dialog
    class="drawing-picker"
    title="为本订单明细选择客户确认图纸"
    width="960px"
    :visible="visible"
    append-to-body
    :close-on-click-modal="false"
    @open="open"
    @close="$emit('update:visible', false)"
  >
    <div class="picker-search">
      <el-input
        v-model="keyword"
        size="small"
        clearable
        maxlength="200"
        placeholder="搜索图纸编号 / 名称 / 文件名"
        @keyup.enter.native="search"
        @clear="search"
      />
      <el-button type="success" size="small" icon="el-icon-search" @click="search">查询</el-button>
      <el-button size="small" @click="reset">重置</el-button>
    </div>
    <div ref="list" v-loading="loading" class="version-list">
      <el-alert v-if="error" :title="error" type="error" show-icon :closable="false" />
      <div v-else-if="!loading && !groups.length" class="empty">
        {{ filter ? '未找到匹配的客户确认图纸' : '当前客户暂无可选的确认图纸' }}
      </div>
      <article v-for="{ row, files, entries, checked, all, partial } in groups" :key="row.request_revision_id" class="version-card">
        <header class="version-head">
          <el-checkbox
            :value="all"
            :indeterminate="partial"
            :disabled="!selectable(row) || !files.length"
            @change="select(row, $event ? files : [])"
          >
            <span class="version-badge">确认 V{{ row.version_no }}</span>
            <span class="request-no">{{ row.request_no || ('需求 #' + row.request_id) }}</span>
            <strong>{{ row.drawing_no }} · {{ row.drawing_name }}</strong>
          </el-checkbox>
          <div class="version-meta">
            <span>{{ row.confirmed_by_name || '—' }} · {{ row.confirmed_at }}</span>
            <span>共 {{ files.length }} 份文件</span>
          </div>
        </header>
        <div v-for="{ file, refs } in entries" :key="file.id" class="file-row" :class="{ 'is-selected': checked.has(file.id) }">
          <el-checkbox
            :value="checked.has(file.id)"
            :disabled="!selectable(row)"
            @change="toggleFile(row, files, checked, file, $event)"
          >
            <span class="file-type">{{ file.file_type_label || '图纸' }}</span>
            <span class="file-name" :title="file.original_name">{{ file.original_name }}</span>
          </el-checkbox>
          <span v-if="refs.length === 1" class="usage-badge" :title="refs[0].title">已引用：{{ refs[0].label }}</span>
          <el-popover
            v-else-if="refs.length > 1 && visible"
            placement="top"
            trigger="hover"
            class="usage-popover"
            :value="activeUsage === file"
            @hide="hideUsage(file)"
          >
            <ul class="usage-list">
              <li v-for="(ref, index) in refs" :key="index">
                <strong>{{ ref.label }}</strong>
                <span>{{ ref.detail }}</span>
              </li>
            </ul>
            <button
              slot="reference"
              type="button"
              class="usage-badge"
              @focus="activeUsage = file"
              @click="activeUsage = file"
              @blur="hideUsage(file)"
            >已引用 {{ refs.length }} 处 <i class="el-icon-arrow-down" /></button>
          </el-popover>
          <span class="file-size">{{ fileSize(file.file_size) }}</span>
          <slot name="actions" :row="row" :file="file" />
        </div>
      </article>
    </div>
    <div slot="footer" class="picker-footer">
      <el-pagination
        background
        small
        layout="total, sizes, prev, pager, next, jumper"
        :page-sizes="[10, 20, 50, 100]"
        :pager-count="5"
        :current-page="page"
        :page-size="pageSize"
        :total="total"
        @size-change="resize"
        @current-change="load"
      />
      <div class="picker-actions">
        <el-popover v-if="count" placement="top" trigger="click">
          <div class="selected-list">
            <template v-for="row in selectedRows">
              <div v-for="file in confirmedFiles(row)" :key="row.request_revision_id + ':' + file.id" class="selected-file">
                <span class="version-badge">V{{ row.version_no }}</span>
                <span class="file-name" :title="row.request_no + ' · ' + file.original_name">{{ file.original_name }}</span>
                <el-button type="text" size="mini" @click="remove(row, file)">移除</el-button>
              </div>
            </template>
          </div>
          <el-button slot="reference" type="text" size="small">已选 {{ count }} 份 <i class="el-icon-arrow-up" /></el-button>
        </el-popover>
        <span v-else>已选 0 份</span>
        <el-button size="small" type="text" :disabled="!count" @click="selected = {}">清空</el-button>
        <el-button size="small" @click="$emit('update:visible', false)">取消</el-button>
        <el-button size="small" type="success" :disabled="loading || !!error" @click="confirm">确认关联</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { listConfirmedDrawingVersions } from '@/api/erp/sales'
import { orderStatusText } from '@/utils/erpStatus'

function usageLocation(line, local = false) {
  const label = local ? `本单第${line.line_no}行` : `${line.sales_order_no} 第${line.line_no}行`
  const detail = [local ? '' : orderStatusText(line.order_status), line.product_name, line.sku_name]
    .filter(Boolean).join(' · ') || '尚未选择商品'
  return { label, detail, title: `${label} · ${detail}` }
}

// 最早的单文件快照仅有版本级元信息，0 与后端的旧文件占位 ID 一致。
export function confirmedFiles(row) {
  const files = row.files?.length ? row.files : [{
    id: 0, original_name: row.original_name, mime_type: row.mime_type, file_size: row.file_size
  }]
  if (row.selected_file_ids == null) return files
  const allowed = new Set(row.selected_file_ids.map(Number))
  return files.filter(file => allowed.has(Number(file.id)))
}

export function confirmedFileCount(versions = []) {
  return versions.reduce((count, row) => count + confirmedFiles(row).length, 0)
}

export function selectedVersion(row, files) {
  const { original_name, mime_type, file_size, preview_url, download_url } = files[0]
  // 其他订单的引用信息仅用于当次选图提醒，不能随订单行快照一起保存或复制。
  const selectedFiles = files.map(file => {
    const copy = { ...file }
    delete copy.used_in_orders
    return copy
  })
  return {
    ...row, files: selectedFiles, file_count: files.length, original_name, mime_type, file_size, preview_url, download_url,
    selected_file_ids: files.map(file => Number(file.id)).sort((a, b) => a - b)
  }
}

export default {
  name: 'ConfirmedDrawingFilePicker',
  props: {
    visible: Boolean,
    value: { type: Array, required: true },
    params: { type: Object, required: true },
    otherLineDrawings: { type: Array, default: () => [] },
    selectable: { type: Function, required: true }
  },
  data: () => ({
    rows: [], selected: {}, activeUsage: null, keyword: '', filter: '', page: 1, pageSize: 10,
    total: 0, loading: false, error: '', requestSerial: 0
  }),
  computed: {
    selectedRows() { return Object.values(this.selected) },
    count() { return confirmedFileCount(this.selectedRows) },
    currentOrderRefs() {
      const byRevision = new Map()
      for (const line of this.otherLineDrawings) {
        for (const version of line.versions) {
          const revision = Number(version.request_revision_id)
          if (!byRevision.has(revision)) byRevision.set(revision, [])
          // 与后端 allowedFileIds 一致：仅缺失或 null 代表旧整版，显式空数组不引用任何文件。
          const ids = version.selected_file_ids
          const allowed = ids == null ? null : new Set(Array.isArray(ids) ? ids.map(Number) : [])
          byRevision.get(revision).push({ allowed, location: usageLocation(line, true) })
        }
      }
      return byRevision
    },
    groups() {
      return this.rows.map(row => {
        const files = confirmedFiles(row)
        const local = this.currentOrderRefs.get(Number(row.request_revision_id)) || []
        const entries = files.map(file => {
          const refs = local.filter(ref => !ref.allowed || ref.allowed.has(Number(file.id))).map(ref => ref.location)
          for (const line of file.used_in_orders || []) refs.push(usageLocation(line))
          return { file, refs }
        })
        const selected = this.selected[row.request_revision_id]
        const checked = new Set(selected ? confirmedFiles(selected).map(file => Number(file.id)) : [])
        const all = !!files.length && files.every(file => checked.has(file.id))
        return { row, files, entries, checked, all, partial: !all && files.some(file => checked.has(file.id)) }
      })
    }
  },
  methods: {
    confirmedFiles,
    hideUsage(file) {
      if (this.activeUsage === file) this.activeUsage = null
    },
    open() {
      // 仅在确认时提交副本，翻页、搜索和取消均不影响订单原行。
      this.selected = Object.fromEntries(this.value.map(row => [row.request_revision_id, row]))
      this.rows = []
      this.total = 0
      this.reset()
    },
    reset() {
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
      const serial = ++this.requestSerial
      this.activeUsage = null
      this.page = page
      this.loading = true
      this.error = ''
      try {
        const { data } = await listConfirmedDrawingVersions({
          ...this.params, keyword: this.filter, page, per_page: this.pageSize
        })
        if (!this.visible || serial !== this.requestSerial) return
        this.rows = data.data
        this.total = Number(data.total)
        // 历史快照未列出文件时，候选页一旦读到真实文件 ID，就按旧单整版语义回显勾选。
        for (const row of this.rows) {
          const stored = this.selected[row.request_revision_id]
          if (stored && stored.selected_file_ids == null && !stored.files?.length && row.files?.length && this.selectable(stored)) {
            this.select(stored, row.files)
          }
        }
        if (this.$refs.list) this.$refs.list.scrollTop = 0
      } catch (error) {
        if (!this.visible || serial !== this.requestSerial) return
        this.rows = []
        this.total = 0
        this.error = error.userMessage || '图纸读取失败，请重新查询'
      } finally {
        if (serial === this.requestSerial) this.loading = false
      }
    },
    select(row, files) {
      if (!files.length) this.$delete(this.selected, row.request_revision_id)
      else this.$set(this.selected, row.request_revision_id, selectedVersion(row, files))
    },
    toggleFile(row, files, checked, file, value) {
      // 按候选版本的原始顺序构造子集，避免勾选顺序改变默认预览文件。
      this.select(row, files.filter(item => item.id === file.id ? value : checked.has(item.id)))
    },
    remove(row, file) {
      this.select(row, confirmedFiles(row).filter(item => item.id !== file.id))
    },
    confirm() {
      if (this.selectedRows.some(row => !this.selectable(row))) {
        return this.$message.error('请先移除其他客户的图纸，再选择本客户确认图纸')
      }
      this.$emit('confirm', this.selectedRows)
      this.$emit('update:visible', false)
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
.drawing-picker ::v-deep .el-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
  border-radius: 12px;
}
.drawing-picker ::v-deep .el-dialog__title {
  color: #1e293b;
  font-size: 17px;
  font-weight: 600;
}
.drawing-picker ::v-deep .el-dialog__header {
  padding-right: 44px;
}
.drawing-picker ::v-deep .el-dialog__body {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 10px 20px 16px;
}
.drawing-picker ::v-deep .el-dialog__footer {
  padding: 14px 20px;
  border-top: 1px solid #e2e8f0;
}
.drawing-picker ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.picker-search,
.picker-footer,
.picker-actions,
.version-head,
.version-meta,
.file-row,
.selected-file {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}
.picker-search {
  flex-shrink: 0;
}
.picker-search .el-input {
  flex: 1;
  min-width: 0;
}
.picker-search .el-button,
.picker-actions .el-button {
  margin: 0;
}
.version-list {
  min-height: 0;
  max-height: 54vh;
  overflow-y: auto;
  overscroll-behavior: contain;
}
.version-list:empty {
  min-height: 130px;
}
.empty {
  margin: 12vh 0;
  color: #64748b;
  text-align: center;
}
.version-card {
  overflow: hidden;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.version-card + .version-card {
  margin-top: 12px;
}
.version-head {
  flex-wrap: wrap;
  justify-content: space-between;
  padding: 10px 14px;
  background: #f8fafc;
}
.version-meta,
.file-size,
.picker-actions {
  font-size: 12px;
  color: #64748b;
  font-variant-numeric: tabular-nums;
}
.version-meta {
  flex-wrap: wrap;
  gap: 4px 16px;
}
.version-card .el-checkbox,
.version-card ::v-deep .el-checkbox__label {
  display: flex;
  align-items: center;
  min-width: 0;
  margin: 0;
}
.version-card ::v-deep .el-checkbox__label {
  gap: 6px 10px;
  color: #334155;
  font-size: 13px;
}
.version-head ::v-deep .el-checkbox__label {
  flex-wrap: wrap;
  white-space: normal;
  overflow-wrap: anywhere;
}
.request-no {
  color: #475569;
  font-size: 12px;
}
.version-badge,
.file-type {
  flex-shrink: 0;
  padding: 2px 8px;
  border-radius: 5px;
  color: #00763f;
  background: #dcfce7;
  font-size: 12px;
  font-weight: 600;
}
.file-type {
  color: #475569;
  background: #f1f5f9;
  font-weight: 400;
}
.file-row {
  min-height: 44px;
  padding: 6px 14px;
  border-top: 1px solid #f1f5f9;
}
.file-row:hover,
.file-row.is-selected {
  background: #f0fdf4;
}
.file-row .el-checkbox,
.file-name {
  flex: 1;
  min-width: 0;
}
.file-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.file-row .file-name {
  white-space: normal;
  overflow-wrap: anywhere;
}
.usage-popover,
.usage-badge {
  flex: 0 0 auto;
  min-width: 0;
  max-width: 42%;
  box-sizing: border-box;
}
.usage-badge {
  display: inline-block;
  padding: 1px 8px;
  border: 1px solid #fde68a;
  border-radius: 12px;
  background: #fffbeb;
  color: #92400e;
  font-size: 12px;
  line-height: 18px;
  white-space: normal;
  overflow-wrap: anywhere;
}
button.usage-badge {
  max-width: 100%;
  cursor: pointer;
}
button.usage-badge:hover,
button.usage-badge:focus-visible {
  outline: 1px solid #f59e0b;
}
.usage-list {
  width: min(320px, calc(100vw - 64px));
  max-height: 36vh;
  padding: 0;
  margin: 0;
  list-style: none;
  overflow-y: auto;
  overscroll-behavior: contain;
  overflow-wrap: anywhere;
  white-space: normal;
  color: #475569;
  font-size: 12px;
  line-height: 18px;
}
.usage-list li + li {
  margin-top: 6px;
  padding-top: 6px;
  border-top: 1px solid #e2e8f0;
}
.usage-list strong {
  display: block;
  color: #1e293b;
}
.file-size {
  white-space: nowrap;
}
.selected-list {
  width: min(350px, calc(100vw - 60px));
  max-height: 36vh;
  overflow-y: auto;
}
.selected-file {
  font-size: 13px;
}
.picker-footer,
.picker-actions,
.picker-footer .el-pagination {
  flex-wrap: wrap;
}
.picker-footer {
  justify-content: space-between;
}
.picker-footer .el-pagination {
  display: flex;
  align-items: center;
  max-width: 100%;
  padding: 0;
}
.picker-actions {
  margin-left: auto;
}
@media (max-width: 620px) {
  .drawing-picker ::v-deep .el-dialog__body,
  .drawing-picker ::v-deep .el-dialog__footer {
    padding: 10px 12px;
  }
  .picker-search {
    flex-wrap: wrap;
  }
  .picker-search .el-input {
    flex-basis: 100%;
  }
  .file-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    row-gap: 6px;
  }
  .file-row .el-checkbox,
  .file-row > .usage-popover,
  .file-row > .usage-badge {
    grid-column: 1 / -1;
    max-width: 100%;
  }
  .file-row > .usage-badge,
  .file-row > .usage-popover {
    justify-self: start;
  }
  .picker-footer .el-pagination {
    gap: 4px 0;
  }
}
</style>
