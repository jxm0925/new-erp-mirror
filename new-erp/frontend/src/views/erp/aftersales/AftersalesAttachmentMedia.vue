<template>
  <div class="media-thumb">
    <div v-if="previewIssue" class="media-fallback">
      <el-button v-if="$can('aftersales.view')" type="text" size="mini" :loading="downloading" @click="download">下载附件</el-button>
      <span v-else>无下载权限</span>
      <el-button type="text" size="mini" @click="preview">重试预览</el-button>
    </div>
    <button v-else type="button" class="media-preview" :aria-label="attachment.original_name" @click="preview">
      <img v-if="isImage && objectUrl" :src="objectUrl" :alt="attachment.original_name" @error="previewIssue = true" />
      <template v-else>
        <i :class="loading ? 'el-icon-loading' : isImage ? 'el-icon-picture-outline' : 'el-icon-video-play'" />
        {{ isImage ? '图片' : '视频' }}
      </template>
    </button>
    <file-preview-dialog ref="filePreview" />
  </div>
</template>

<script>
import { downloadAftersalesAttachment, previewAftersalesAttachment } from '@/api/erp/aftersales'
import FilePreviewDialog, { saveFileBlob } from '@/components/common/FilePreviewDialog.vue'

export default {
  name: 'AftersalesAttachmentMedia',
  components: { FilePreviewDialog },
  props: { attachment: { type: Object, required: true } },
  data: () => ({ objectUrl: '', loading: false, released: false, previewIssue: false, downloading: false }),
  computed: {
    isImage() { return String(this.attachment.mime_type || '').startsWith('image/') }
  },
  async mounted() {
    if (!this.isImage) return
    this.loading = true
    try {
      const { data } = await previewAftersalesAttachment(this.attachment.id)
      if (!this.released) this.objectUrl = URL.createObjectURL(data)
    } catch {
      if (!this.released) this.previewIssue = true
    } finally {
      this.loading = false
    }
  },
  beforeDestroy() {
    this.released = true
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl)
  },
  methods: {
    preview() {
      const attachment = this.attachment
      this.$refs.filePreview.open({
        file: attachment,
        loadBlob: () => previewAftersalesAttachment(attachment.id),
        // 共享订单可预览不代表可下载。点击下载时再次检查权限，始终走专用接口。
        canDownload: () => this.$can('aftersales.view'),
        downloadBlob: () => downloadAftersalesAttachment(attachment.id)
      })
    },
    async download() {
      if (this.downloading || !this.$can('aftersales.view')) return
      this.downloading = true
      try {
        // 共享订单的预览与下载范围不同，下载始终由专用接口重新鉴权。
        const { data } = await downloadAftersalesAttachment(this.attachment.id)
        if (this.released) return
        saveFileBlob(data, this.attachment.original_name || '售后附件')
      } catch (error) {
        this.$message.error(error.response?.status === 403 ? '当前账号无权下载此附件' : '附件下载失败，请重试')
      } finally {
        this.downloading = false
      }
    }
  }
}
</script>

<style scoped>
.media-preview,
.media-fallback {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 100%;
  height: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
}
.media-preview i {
  font-size: 18px;
}
.media-preview img {
  width: 100%;
  height: 100%;
  border-radius: 4px;
  object-fit: cover;
}
.media-fallback .el-button {
  padding: 2px 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
</style>
