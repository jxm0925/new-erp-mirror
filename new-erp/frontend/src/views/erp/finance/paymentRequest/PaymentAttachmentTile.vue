<template>
  <div class="file-tile">
    <button type="button" class="preview" :title="name" :disabled="loading" @click="open">
      <span v-if="loading" class="thumb"><i class="el-icon-loading" /></span>
      <span v-else-if="failed" class="thumb">加载失败，重试</span>
      <span v-else-if="pdf" class="thumb pdf"><i class="el-icon-document" /> PDF</span>
      <img v-else class="thumb" :src="url" :alt="name">
      <span class="filename">{{ name }}</span>
    </button>
    <button v-if="removable" type="button" class="remove" :aria-label="'移除' + name" @click="$emit('remove')">
      <i class="el-icon-close" />
    </button>
    <el-button v-if="download" type="text" icon="el-icon-download" :loading="downloading" @click="save">下载</el-button>
    <payment-attachment-preview-dialog v-if="show && url" :url="url" :name="name" :pdf="pdf"
      :downloading="downloading" @close="close" @download="save" />
  </div>
</template>

<script>
import { fetchPaymentRequestAttachmentBlob } from '@/api/erp/paymentRequests'
import PaymentAttachmentPreviewDialog from './PaymentAttachmentPreviewDialog.vue'

export default {
  name: 'PaymentAttachmentTile',
  components: { PaymentAttachmentPreviewDialog },
  props: {
    file: { type: Object, required: true }, removable: Boolean, download: Boolean
  },
  data: () => ({ loading: false, failed: false, show: false, url: '', downloading: false }),
  computed: {
    name() { return this.file.original_name || '收款码' },
    pdf() { return this.file.mime_type === 'application/pdf' || /\.pdf$/i.test(this.name) }
  },
  mounted() {
    if (!this.pdf) this.load()
  },
  beforeDestroy() { this.release() },
  methods: {
    release() {
      if (this.url) URL.revokeObjectURL(this.url)
      this.url = ''
    },
    close() {
      this.show = false
      // 图片弹窗与缩略图共用原图，由缩略图销毁时释放。PDF 不留后台预览实例。
      if (this.pdf) this.release()
    },
    async load() {
      this.loading = true
      this.failed = false
      try {
        const { data } = await fetchPaymentRequestAttachmentBlob(this.file.id)
        if (!this._isDestroyed) this.url = URL.createObjectURL(data)
      } catch {
        this.failed = true
      } finally {
        this.loading = false
      }
    },
    async open() {
      if (!this.url) await this.load()
      this.show = !!this.url
    },
    async save() {
      this.downloading = true
      try {
        const { data } = await fetchPaymentRequestAttachmentBlob(this.file.id, true)
        if (this._isDestroyed) return
        const link = document.createElement('a')
        const url = URL.createObjectURL(data)
        link.href = url
        link.download = this.name
        document.body.appendChild(link)
        link.click()
        link.remove()
        setTimeout(() => URL.revokeObjectURL(url), 1000)
      } catch {
        this.$message.error('附件下载失败，请检查权限或稍后重试')
      } finally {
        this.downloading = false
      }
    }
  }
}
</script>

<style scoped>
.file-tile {
  position: relative;
  text-align: center;
}
.preview {
  width: 100%;
  display: block;
  padding: 0;
  cursor: zoom-in;
  background: white;
  color: #475569;
  text-align: left;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
}
.preview:hover {
  border-color: #008b4b;
  box-shadow: 0 2px 8px rgba(0,139,75,.12);
}
.thumb {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  aspect-ratio: 4 / 3;
  object-fit: cover;
  background: #f1f5f9;
  font-size: 12px;
}
.pdf {
  color: #b45309;
  gap: 5px;
  font-weight: 600;
}
.filename {
  display: block;
  padding: 4px 6px;
  font-size: 11px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  border-top: 1px solid #f1f5f9;
}
.remove {
  position: absolute;
  right: 4px;
  top: 4px;
  border-radius: 50%;
  border: 0;
  background: rgba(15,23,42,.65);
  width: 21px;
  height: 21px;
  padding: 0;
  color: white;
  cursor: pointer;
}
.remove:hover {
  background: #dc2626;
}
.large .thumb {
  aspect-ratio: 1;
  object-fit: contain;
  background: white;
}
</style>
