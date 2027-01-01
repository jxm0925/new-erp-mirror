<template>
  <div class="attachment-file" :class="{ 'document-card': isDocument }">
    <template v-if="isDocument">
      <div class="document-info">
        <i class="document-icon" :class="isSheet ? 'el-icon-tickets' : 'el-icon-document'" aria-hidden="true" />
        <div class="document-name" :title="attachment.original_name">{{ attachment.original_name }}</div>
      </div>
      <div class="document-footer">
        <small>{{ fileSize }}</small>
        <div class="document-actions">
          <el-button v-if="isPdf" type="text" size="mini" icon="el-icon-view" @click="preview">预览</el-button>
          <el-button v-if="canDownload" type="text" size="mini" icon="el-icon-download" :loading="downloading" @click="download">下载</el-button>
          <small v-else>无下载权限</small>
        </div>
      </div>
    </template>
    <div v-else class="media-thumb">
      <div v-if="previewIssue" class="media-fallback">
        <el-button v-if="canDownload" type="text" size="mini" :loading="downloading" @click="download">下载附件</el-button>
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
      <div class="media-name" :title="attachment.original_name">{{ attachment.original_name }}</div>
    </div>
    <file-preview-dialog v-if="!isDocument || isPdf" ref="filePreview" />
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
    mime() { return String(this.attachment.mime_type || '').toLowerCase() },
    extension() { return String(this.attachment.original_name || '').split('.').pop().toLowerCase() },
    isImage() { return this.mime.startsWith('image/') && /^(jpe?g|png|gif|webp|bmp)$/.test(this.extension) },
    isVideo() { return this.mime.startsWith('video/') && /^(mp4|mov|avi|webm|mpg|mpeg|wmv|mkv)$/.test(this.extension) },
    isDocument() { return !this.isImage && !this.isVideo },
    isPdf() { return this.extension === 'pdf' && this.mime === 'application/pdf' },
    isSheet() { return /^xlsx?$/.test(this.extension) },
    canDownload() { return this.attachment.can_download !== false && this.$can('aftersales.view') },
    fileSize() {
      const bytes = Number(this.attachment.file_size)
      if (!Number.isFinite(bytes) || bytes < 0) return '大小未知'
      if (bytes < 1024) return `${bytes} B`
      return bytes < 1048576 ? `${(bytes / 1024).toFixed(1)} KB` : `${(bytes / 1048576).toFixed(1)} MB`
    }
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
        canDownload: () => this.canDownload,
        downloadBlob: () => downloadAftersalesAttachment(attachment.id)
      })
    },
    async download() {
      if (this.downloading || !this.canDownload) return
      this.downloading = true
      try {
        // 共享订单的预览与下载范围不同，下载始终由专用接口重新鉴权。
        const { data } = await downloadAftersalesAttachment(this.attachment.id)
        if (this.released || !this.canDownload) return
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
.attachment-file {
  box-sizing: border-box;
  width: 76px;
  max-width: 100%;
  min-width: 0;
  font-size: 12px;
  line-height: 1.45;
  color: #64748b;
  text-align: left;
}
.document-card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  width: 206px;
  gap: 6px;
  padding: 9px 10px 7px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.document-info {
  display: flex;
  align-items: center;
  gap: 8px;
}
.document-icon {
  flex: none;
  display: grid;
  place-items: center;
  width: 30px;
  height: 34px;
  border-radius: 5px;
  background: #f0fdf4;
  color: #008b4b;
  font-size: 19px;
}
.document-name,
.media-name {
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: normal;
  word-break: normal;
}
.document-name {
  color: #1e293b;
  font-weight: 500;
}
.document-footer,
.document-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 2px 8px;
  min-width: 0;
}
.document-footer {
  justify-content: space-between;
}
.document-footer small {
  font-size: 11px;
  font-variant-numeric: tabular-nums;
}
.media-name {
  margin-top: 3px;
  font-size: 11px;
}
.media-preview,
.media-fallback {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 100%;
  height: 56px;
  padding: 0;
  border: 1px solid #e2e8f0;
  border-radius: 5px;
  background: #f8fafc;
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
.media-fallback .el-button,
.document-actions .el-button {
  padding: 2px 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
.attachment-file .el-button:hover,
.attachment-file .el-button:focus {
  color: #00763f;
}
</style>
