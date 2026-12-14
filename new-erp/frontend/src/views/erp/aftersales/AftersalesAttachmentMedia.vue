<template>
  <div v-if="previewIssue" class="media-thumb media-fallback">
    <el-button v-if="$can('aftersales.view')" type="text" size="mini" :loading="downloading" @click="download">下载附件</el-button>
    <span v-else>无下载权限</span>
    <el-button type="text" size="mini" @click="preview">重试预览</el-button>
  </div>
  <img v-else-if="isImage && objectUrl" :src="objectUrl" :alt="attachment.original_name" class="media-thumb" role="button" tabindex="0" @error="unavailable('图片无法在线预览')" @click="preview" @keydown.enter.prevent="preview" @keydown.space.prevent="preview" />
  <div v-else class="media-thumb video-thumb" role="button" tabindex="0" :aria-label="attachment.original_name" @click="preview" @keydown.enter.prevent="preview" @keydown.space.prevent="preview"><i :class="loading ? 'el-icon-loading' : isImage ? 'el-icon-picture-outline' : 'el-icon-video-play'" />{{ isImage ? '图片' : '视频' }}</div>
</template>

<script>
import { downloadAftersalesAttachment, previewAftersalesAttachment } from '@/api/erp/aftersales'

export default {
  name: 'AftersalesAttachmentMedia',
  props: { attachment: { type: Object, required: true } },
  data: () => ({ objectUrl: '', loading: false, pending: null, released: false, previewIssue: '', downloading: false }),
  computed: {
    isImage() { return String(this.attachment.mime_type || '').startsWith('image/') }
  },
  mounted() {
    if (this.isImage) this.load().catch(() => {})
  },
  beforeDestroy() {
    this.released = true
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl)
  },
  methods: {
    async load() {
      if (this.objectUrl) return this.objectUrl
      if (this.pending) return this.pending
      this.loading = true
      this.pending = previewAftersalesAttachment(this.attachment.id).then(({ data }) => {
        if (this.released) return ''
        this.objectUrl = URL.createObjectURL(new Blob([data], { type: this.attachment.mime_type || 'application/octet-stream' }))
        return this.objectUrl
      }).finally(() => { this.loading = false; this.pending = null })
      return this.pending
    },
    unavailable(reason) {
      if (this.released) return
      this.previewIssue = reason
      this.$message.warning(this.$can('aftersales.view') ? reason + '，可点击“下载附件”在本地查看' : reason + '，当前账号无下载权限')
    },
    async preview() {
      const mime = this.attachment.mime_type || ''
      if (!this.isImage && (!mime.startsWith('video/') || !document.createElement('video').canPlayType(mime))) {
        return this.unavailable('浏览器不支持该附件在线预览')
      }
      // 必须在用户点击时打开窗口。视频容器可识别时也可能因编码不支持而解码失败。
      let popup
      try {
        popup = window.open('', '_blank')
        if (!popup || popup.closed) return this.unavailable('浏览器拦截了预览窗口')
        popup.opener = null
        const doc = popup.document
        doc.title = this.attachment.original_name || '附件预览'
        const url = await this.load()
        if (!url || popup.closed || popup.document !== doc) {
          if (!url) popup.close()
          return
        }
        const media = doc.createElement(this.isImage ? 'img' : 'video')
        media.style.maxWidth = '100%'
        media.style.maxHeight = '96vh'
        if (!this.isImage) media.controls = true
        media.onerror = () => {
          popup.close()
          this.unavailable('浏览器无法解码该附件')
        }
        this.previewIssue = ''
        doc.body.appendChild(media)
        media.src = url
      } catch {
        if (popup && !popup.closed) popup.close()
        this.unavailable('附件预览失败')
      }
    },
    async download() {
      if (this.downloading || !this.$can('aftersales.view')) return
      this.downloading = true
      try {
        // 共享订单的预览与下载范围不同，下载始终由专用接口重新鉴权。
        const { data } = await downloadAftersalesAttachment(this.attachment.id)
        if (this.released) return
        const link = document.createElement('a')
        const url = URL.createObjectURL(data)
        link.href = url
        link.download = this.attachment.original_name || '售后附件'
        link.click()
        setTimeout(() => URL.revokeObjectURL(url), 1000)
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
.media-fallback .el-button {
  padding: 2px 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
</style>
