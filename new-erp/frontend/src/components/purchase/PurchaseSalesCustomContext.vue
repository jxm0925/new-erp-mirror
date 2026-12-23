<template>
  <section v-if="rows.length" class="purchase-sales-context">
    <h3 v-if="title">{{ title }}</h3>
    <article v-for="{ row, files, remark } in lines" :key="row.fulfillment_id || row.sales_order_line_id" class="purchase-sales-context__line">
      <div class="purchase-sales-context__head">
        <div class="purchase-sales-context__identity">
          <strong>{{ row.sales_order_no }}</strong>
          <span v-if="row.line_no">第 {{ row.line_no }} 行</span>
          <span>{{ row.customer_name }}</span>
          <el-tag v-if="row.is_special_customized" size="mini" type="warning">特殊定制</el-tag>
          <el-tag v-else-if="row.is_customized" size="mini" type="warning">定制</el-tag>
          <span v-if="row.required_delivery_date">交期 {{ date(row.required_delivery_date) }}</span>
        </div>
        <slot name="action" :row="row" />
      </div>
      <div class="purchase-sales-context__material">
        <b>{{ row.item_name || row.product_name }}</b>
        <span>{{ row.item_code }}<template v-if="row.spec"> · {{ row.spec }}</template></span>
        <strong v-if="row.pending_base_qty != null" class="purchase-sales-context__quantity">
          待采 {{ number(row.pending_base_qty) }} {{ row.base_unit }}
          <small>销售数量 {{ number(row.pending_sales_qty) }} {{ row.sales_unit }}</small>
        </strong>
      </div>
      <p v-if="row.is_customized || row.is_special_customized || row.customization_description" class="purchase-sales-context__description">{{ row.customization_description || '未填写定制说明' }}</p>
      <p v-if="remark" class="purchase-sales-context__remark">行备注：{{ remark }}</p>
      <div v-if="files.length" class="purchase-sales-context__files">
        <div v-for="file in files" :key="file.download_url" class="purchase-sales-context__file">
          <span class="purchase-sales-context__badge" :class="{ 'is-drawing': file.drawing }">{{ file.drawing ? '客户确认图纸' : '销售附件' }}</span>
          <span class="purchase-sales-context__filename">{{ file.original_name }}<small v-if="file.caption">{{ file.caption }}</small></span>
          <div class="purchase-sales-context__actions">
            <el-button v-if="file.preview_url" type="text" size="mini" icon="el-icon-view" @click="preview(file)">预览</el-button>
            <el-button v-if="file.download_url" type="text" size="mini" icon="el-icon-download" :loading="busy === file.download_url" @click="download(file)">下载</el-button>
          </div>
        </div>
      </div>
      <span v-else class="purchase-sales-context__empty">暂无客户图纸或销售附件</span>
    </article>
    <file-preview-dialog ref="filePreview" />
  </section>
</template>

<script>
import { getPurchaseSalesFile } from '@/api/erp/purchase'
import FilePreviewDialog, { saveFileBlob } from '@/components/common/FilePreviewDialog.vue'

export default {
  components: { FilePreviewDialog },
  props: { rows: { type: Array, default: () => [] }, title: { type: String, default: '关联销售图纸与定制要求' } },
  data: () => ({ busy: '' }),
  computed: {
    lines() {
      return this.rows.map(row => {
        const remark = String(row.line_remark || '').trim()
        const drawings = (row.confirmed_drawings || []).flatMap(drawing => (drawing.files || []).map(file => ({
          ...file, drawing: true,
          caption: [drawing.drawing_no || drawing.request_no, drawing.version_no && `V${drawing.version_no}`].filter(Boolean).join(' · ')
        })))
        return {
          row,
          remark: remark === String(row.customization_description || '').trim() ? '' : remark,
          files: [...drawings, ...(row.attachments || [])]
        }
      })
    }
  },
  methods: {
    date(value) { return String(value || '').slice(0, 10) },
    number(value) { return value == null ? '—' : Number(value).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    preview(file) {
      if (!file.preview_url) return
      this.$refs.filePreview.open({
        file,
        loadBlob: () => getPurchaseSalesFile(file.preview_url),
        downloadBlob: file.download_url ? () => getPurchaseSalesFile(file.download_url) : null
      })
    },
    async download(file) {
      const url = file.download_url
      if (this.busy || !url) return
      this.busy = url
      try {
        const { data } = await getPurchaseSalesFile(url)
        saveFileBlob(data, file.original_name || '销售附件')
      } catch (error) {
        this.$message.error(error.userMessage || '文件读取失败，请刷新后重试')
      } finally { this.busy = '' }
    }
  }
}
</script>

<style scoped>
.purchase-sales-context {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  margin: 14px 0;
  padding: 16px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
  color: #1e293b;
}
.purchase-sales-context h3 {
  margin: 0 0 12px;
  padding-left: 10px;
  border-left: 3px solid #008b4b;
  font-size: 15px;
}
.purchase-sales-context__line {
  min-width: 0;
  box-sizing: border-box;
  padding: 12px 0;
  overflow-wrap: anywhere;
}
.purchase-sales-context__line + .purchase-sales-context__line {
  border-top: 1px solid #e2e8f0;
}
.purchase-sales-context__head,
.purchase-sales-context__identity,
.purchase-sales-context__material {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px 12px;
  min-width: 0;
  box-sizing: border-box;
}
.purchase-sales-context__head {
  justify-content: space-between;
}
.purchase-sales-context__identity {
  flex: 1 1 280px;
  font-size: 12px;
  color: #64748b;
}
.purchase-sales-context__identity ::v-deep .el-tag--warning {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}
.purchase-sales-context__identity strong,
.purchase-sales-context__quantity,
.purchase-sales-context__actions ::v-deep .el-button--text {
  color: #008b4b;
}
.purchase-sales-context__actions ::v-deep .el-button--text:hover,
.purchase-sales-context__actions ::v-deep .el-button--text:focus {
  color: #00763f;
  text-decoration: underline;
}
.purchase-sales-context__material {
  margin-top: 10px;
  font-size: 13px;
}
.purchase-sales-context__material span,
.purchase-sales-context__empty,
.purchase-sales-context__file small,
.purchase-sales-context__quantity small {
  font-size: 12px;
  font-weight: 400;
  color: #64748b;
}
.purchase-sales-context__quantity small,
.purchase-sales-context__file small {
  display: block;
  margin-top: 3px;
}
.purchase-sales-context__description {
  margin: 10px 0;
  padding: 10px 12px;
  background: #fffbeb;
  color: #92400e;
  border-radius: 4px;
  white-space: pre-wrap;
  line-height: 1.6;
}
.purchase-sales-context__remark {
  margin: 6px 0;
  color: #64748b;
  font-size: 12px;
  white-space: pre-wrap;
}
.purchase-sales-context__files {
  margin-top: 8px;
}
.purchase-sales-context__file {
  display: grid;
  grid-template-columns: 86px minmax(0, 1fr) auto;
  align-items: center;
  gap: 6px 12px;
  padding: 8px 0;
  min-width: 0;
  font-size: 12px;
}
.purchase-sales-context__file + .purchase-sales-context__file {
  border-top: 1px solid #f1f5f9;
}
.purchase-sales-context__badge {
  text-align: center;
  border-radius: 4px;
  padding: 2px 4px;
  background: #f1f5f9;
  color: #475569;
}
.purchase-sales-context__badge.is-drawing {
  background: #f0fdf4;
  color: #00763f;
}
.purchase-sales-context__filename {
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
}
.purchase-sales-context__actions {
  display: flex;
  justify-content: flex-end;
  white-space: nowrap;
  gap: 12px;
}
.purchase-sales-context__actions .el-button + .el-button {
  margin-left: 0;
}
.purchase-sales-context__empty {
  display: block;
  margin-top: 8px;
}
@media (max-width: 780px) {
  .purchase-sales-context__file {
    grid-template-columns: 86px minmax(0, 1fr);
    align-items: start;
  }
  .purchase-sales-context__actions {
    grid-column: 1 / -1;
  }
}
</style>
