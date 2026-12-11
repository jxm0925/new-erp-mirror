<template>
  <section v-if="rows.length" class="purchase-sales-context">
    <h3 v-if="title">{{ title }}</h3>
    <article v-for="row in rows" :key="row.fulfillment_id || row.sales_order_line_id" class="purchase-sales-context__line">
      <div class="purchase-sales-context__head">
        <div class="purchase-sales-context__identity">
          <strong>{{ row.sales_order_no }}</strong>
          <span>{{ row.customer_name }}</span>
          <el-tag v-if="row.is_special_customized" size="mini" type="warning">特殊定制</el-tag>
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
      <p v-if="row.is_special_customized || row.customization_description" class="purchase-sales-context__description">{{ row.customization_description || '未填写定制说明' }}</p>
      <div v-if="files(row).length" class="purchase-sales-context__files">
        <div v-for="file in files(row)" :key="file.download_url" class="purchase-sales-context__file">
          <span><i class="el-icon-document" /> {{ file.original_name }}<small v-if="file.caption">{{ file.caption }}</small></span>
          <div class="purchase-sales-context__actions">
            <el-button v-if="file.preview_url" type="text" size="mini" icon="el-icon-view" :loading="busy === file.preview_url" @click="openFile(file, true)">预览</el-button>
            <el-button type="text" size="mini" icon="el-icon-download" :loading="busy === file.download_url" @click="openFile(file, false)">下载</el-button>
          </div>
        </div>
      </div>
      <span v-else class="purchase-sales-context__empty">暂无客户图纸或销售附件</span>
    </article>
  </section>
</template>

<script>
import { getPurchaseSalesFile } from '@/api/erp/purchase'

export default {
  props: { rows: { type: Array, default: () => [] }, title: { type: String, default: '关联销售定制要求与图纸' } },
  data: () => ({ busy: '' }),
  methods: {
    date(value) { return String(value || '').slice(0, 10) },
    number(value) { return value == null ? '—' : Number(value).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    files(row) {
      return [...(row.attachments || []), ...(row.confirmed_drawings || []).flatMap(drawing => (drawing.files || []).map(file => ({
        ...file, caption: `客户确认 · ${drawing.drawing_no || drawing.request_no || ''} V${drawing.version_no || 1}`
      })))]
    },
    async openFile(file, preview) {
      const url = preview ? file.preview_url : file.download_url
      if (this.busy || !url) return
      this.busy = url
      // 同步开窗避免异步鉴权下载后被浏览器拦截；文件仍通过带登录凭证的请求读取。
      const popup = preview ? window.open('', '_blank') : null
      if (popup) popup.opener = null
      try {
        const { data } = await getPurchaseSalesFile(url)
        const blobUrl = URL.createObjectURL(data)
        if (preview && popup) popup.location.replace(blobUrl)
        else {
          const link = document.createElement('a')
          link.href = blobUrl; link.download = file.original_name || '销售附件'
          document.body.appendChild(link); link.click(); link.remove()
        }
        window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60000)
      } catch (error) {
        if (popup) popup.close()
        this.$message.error(error.userMessage || '文件读取失败，请刷新后重试')
      } finally { this.busy = '' }
    }
  }
}
</script>

<style scoped>
.purchase-sales-context {
  min-width: 0;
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
.purchase-sales-context__identity strong,
.purchase-sales-context__quantity,
.purchase-sales-context__actions .el-button {
  color: #008b4b;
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
.purchase-sales-context__file {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 5px 0;
  min-width: 0;
  font-size: 12px;
}
.purchase-sales-context__file > span {
  min-width: 0;
}
.purchase-sales-context__actions {
  display: flex;
  flex: 0 0 auto;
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
    align-items: flex-start;
    flex-wrap: wrap;
  }
}
</style>
