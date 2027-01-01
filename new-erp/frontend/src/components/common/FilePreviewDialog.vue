<template>
  <el-dialog
    :title="'附件预览：' + fileName"
    :visible="visible"
    width="84vw"
    top="5vh"
    append-to-body
    :close-on-click-modal="false"
    custom-class="file-preview-dialog"
    @close="close"
    @closed="clearPreview"
  >
    <div class="preview-meta">
      <strong :title="fileName">{{ fileName }}</strong>
      <span>{{ typeLabel }}</span>
    </div>
    <div v-loading="loading || mediaLoading" class="preview-body">
      <div v-if="error" class="preview-message" role="alert">
        <i class="el-icon-warning-outline" />
        <h3>附件暂时无法预览</h3>
        <p>{{ error }}</p>
        <el-button size="small" @click="loadPreview">重新加载</el-button>
      </div>
      <template v-else-if="previewUrl || !kind">
        <div v-if="kind === 'image'" class="preview-image">
          <img :key="requestSequence" ref="media" :src="previewUrl" :alt="fileName" referrerpolicy="no-referrer" @load="mediaReady" @error="mediaError">
        </div>
        <iframe
          v-else-if="kind === 'pdf'" :key="requestSequence" ref="media"
          :src="previewUrl" :title="fileName" referrerpolicy="no-referrer"
          @load="mediaReady" @error="mediaError"
        />
        <video
          v-else-if="kind === 'video'" :key="requestSequence" ref="media"
          :src="previewUrl" controls playsinline controlslist="nodownload" preload="metadata"
          @loadedmetadata="mediaReady" @error="mediaError"
        />
        <div v-else class="preview-message">
          <i class="el-icon-document" />
          <h3>该文件格式不支持在线预览</h3>
          <p>{{ canDownload() ? '请下载后使用相应软件打开。' : '当前账号无下载权限。' }}</p>
        </div>
      </template>
    </div>
    <span slot="footer">
      <el-button size="small" @click="close">关闭</el-button>
      <el-button v-if="canDownload()" size="small" type="success" class="file-preview-download" :loading="downloading" @click="download">下载</el-button>
    </span>
  </el-dialog>
</template>

<script>
import { createErpApi } from '@/api/erp/http'

function fileUrl(value) {
  if (!value || !String(value).trim()) return null
  try {
    const url = new URL(value, document.baseURI)
    return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url : null
  } catch {
    return null
  }
}

function urlName(url) {
  if (!url) return ''
  const name = url.pathname.split('/').pop()
  try { return decodeURIComponent(name) } catch { return name }
}

function mime(value) {
  return String(value || '').split(';')[0].trim().toLowerCase()
}

function previewKind(type, names) {
  // 文件识别服务会返回 image/vnd.dwg 等 CAD 类型，浏览器不能按普通图片显示。
  if (names.some(name => /\.(dwg|dxf)$/i.test(name)) || /^image\/(?:vnd\.|x-)?(?:dwg|dxf)$/.test(type)) return ''
  if (type.startsWith('image/')) return 'image'
  if (type.startsWith('video/')) return 'video'
  if (type === 'application/pdf') return 'pdf'
  if (type) return ''
  for (const name of names) {
    if (/\.(png|apng|jpe?g|jfif|gif|webp|bmp|avif|ico|tiff?|svgz?)$/i.test(name)) return 'image'
    if (/\.pdf$/i.test(name)) return 'pdf'
    if (/\.(mp4|m4v|mov|webm|ogv|ogg|mkv|avi|wmv|3gp)$/i.test(name)) return 'video'
  }
  return ''
}

function readBlob(result) {
  const blob = result instanceof Blob ? result : result?.data
  if (!(blob instanceof Blob) || !blob.size) throw Object.assign(new Error(), { userMessage: '文件为空或读取不完整，请重新加载。' })
  return blob
}

async function fetchFile(url) {
  // 外部或自填地址不能使用附带 ERP 令牌的请求客户端。
  const response = await fetch(url.href, { credentials: 'omit', referrerPolicy: 'no-referrer' })
  if (!response.ok) throw new Error()
  return readBlob(await response.blob())
}

function saveFile(url, name) {
  const link = document.createElement('a')
  link.href = url
  link.download = name
  document.body.appendChild(link)
  try { link.click() } finally { link.remove() }
}

export function saveFileBlob(blob, name) {
  const url = URL.createObjectURL(blob)
  try { saveFile(url, name) } finally {
    // 给浏览器留出接管下载的时间，弹窗关闭不会中断已经触发的下载。
    window.setTimeout(() => URL.revokeObjectURL(url), 30000)
  }
}

export default {
  name: 'FilePreviewDialog',
  data: () => ({
    visible: false,
    options: {},
    requestSequence: 0,
    loading: false,
    mediaLoading: false,
    downloading: false,
    objectUrl: '',
    blobType: '',
    error: ''
  }),
  computed: {
    file() { return this.options.file || {} },
    src() { return fileUrl(this.options.src) },
    downloadUrl() { return fileUrl(this.options.downloadUrl) },
    originalName() { return this.file.file_name || this.file.original_name || this.file.name },
    fileName() { return this.options.title || this.originalName || urlName(this.src) || '附件' },
    mimeTypes() {
      return [this.blobType, mime(this.options.mimeType), mime(this.file.mime_type)]
        .filter(type => type && !['application/octet-stream', 'binary/octet-stream'].includes(type))
    },
    mimeType() { return this.mimeTypes[0] || '' },
    kind() {
      const names = [this.originalName, this.fileName, urlName(this.src)]
      // SVG 只允许进入图片元素，即使其它元数据把文件错标为 PDF。
      if (names.some(name => /\.svgz?$/i.test(name)) || this.mimeTypes.includes('image/svg+xml')) return 'image'
      return previewKind(this.mimeType, names)
    },
    typeLabel() {
      return this.mimeType || ({ image: '图片', pdf: 'PDF 文档', video: '视频' })[this.kind] || '其他文件'
    },
    previewUrl() {
      if (!this.visible || this.loading || this.error) return ''
      return this.objectUrl || this.src?.href
    }
  },
  deactivated() {
    this.close()
  },
  beforeDestroy() {
    this.releaseUrl()
  },
  methods: {
    open(options) {
      // 仅对生产单据下发的站内附件路径带 ERP 令牌。外部或手填链接仍按普通 URL 处理。
      const workshop = /^\/api(\/v1\/erp\/production\/sales-attachments\/\d+\/download\?[a-z0-9=&]+)$/.exec(options.src || '')
      if (workshop && !options.loadBlob) {
        const read = () => createErpApi({ timeout: 120000 }).get(workshop[1], { responseType: 'blob' })
        this.options = { ...options, src: null, downloadUrl: null, loadBlob: read, downloadBlob: options.downloadUrl ? read : null }
      } else {
        this.options = options
      }
      this.visible = true
      this.loadPreview()
    },
    async loadPreview() {
      this.releaseUrl()
      const sequence = this.requestSequence
      const { loadBlob, verifyPdf } = this.options
      if (!loadBlob && !this.src) {
        this.error = '文件地址无效，请核对附件。'
        return
      }
      // 受控附件可能很大，不支持在线预览时只在用户点击下载后取文件。
      if (!this.kind) return
      if (!loadBlob && !(verifyPdf && this.kind === 'pdf')) {
        this.prepareMedia()
        return
      }
      this.loading = true
      try {
        const blob = loadBlob ? readBlob(await loadBlob()) : await fetchFile(this.src)
        if (sequence !== this.requestSequence) return
        this.blobType = mime(blob.type)
        // 自填链接、上传文件的后缀和 MIME 都可能不准确。只让带 PDF 文件头的内容进入 iframe。
        if (this.kind === 'pdf') {
          const header = await blob.slice(0, 5).text()
          if (sequence !== this.requestSequence) return
          if (header !== '%PDF-') this.error = '文件内容与 PDF 格式不符，请核对附件。'
        }
        const type = this.kind === 'pdf' ? 'application/pdf' : this.mimeType
        this.objectUrl = URL.createObjectURL(type && type !== blob.type ? blob.slice(0, blob.size, type) : blob)
        this.prepareMedia()
      } catch (error) {
        if (sequence === this.requestSequence) this.error = error?.userMessage || '文件读取失败，请检查网络或访问权限后重试。'
      } finally {
        if (sequence === this.requestSequence) this.loading = false
      }
    },
    prepareMedia() {
      if (this.error || !this.kind) return
      if (this.kind === 'pdf' && navigator.pdfViewerEnabled === false) {
        this.error = '当前浏览器未启用 PDF 预览。'
        return
      }
      this.mediaLoading = true
    },
    mediaReady(event) {
      if (event.target === this.$refs.media) this.mediaLoading = false
    },
    mediaError(event) {
      if (!this.visible || event.target !== this.$refs.media) return
      this.mediaLoading = false
      this.error = '浏览器无法显示此文件，请检查文件格式或重新加载。'
    },
    canDownload() {
      const { canDownload, downloadBlob } = this.options
      const allowed = typeof canDownload === 'function' ? canDownload() : canDownload
      if (allowed === false || this.file.can_download === false) return false
      // 仅有预览权限时不能自动把预览 Blob 当成下载授权。
      return Boolean(downloadBlob || this.downloadUrl || (allowed && (this.objectUrl || (!this.kind && this.options.loadBlob))))
    },
    async download() {
      if (!this.visible || this.downloading || !this.canDownload()) return
      const sequence = this.requestSequence
      const url = this.downloadUrl
      // 审批等入口显式授权后复用预览接口，未预拉时按需读取。
      const downloadBlob = this.options.downloadBlob || (!this.kind && !url && this.options.loadBlob)
      const useLoaded = this.objectUrl && (!url || (!this.options.loadBlob && url.href === this.src?.href))
      const name = this.originalName || this.fileName
      this.downloading = true
      try {
        // 跨域链接的 download 属性可能被忽略并导航离开单据，先读取为本地 Blob。
        if (downloadBlob || (!useLoaded && url.origin !== window.location.origin)) {
          const blob = downloadBlob ? readBlob(await downloadBlob()) : await fetchFile(url)
          if (sequence === this.requestSequence && this.canDownload()) saveFileBlob(blob, name)
        } else {
          saveFile(useLoaded ? this.objectUrl : url.href, name)
        }
      } catch (error) {
        if (sequence === this.requestSequence) {
          this.$message.error(error?.response?.status === 403 ? '当前账号无权下载此附件' : '附件下载失败，请检查网络或访问权限后重试')
        }
      } finally {
        if (sequence === this.requestSequence) this.downloading = false
      }
    },
    close() {
      if (!this.visible) return
      this.visible = false
      this.releaseUrl()
    },
    clearPreview() {
      if (!this.visible) {
        this.releaseUrl()
        this.options = {}
      }
    },
    releaseUrl() {
      this.requestSequence++
      if (this.objectUrl) URL.revokeObjectURL(this.objectUrl)
      this.objectUrl = ''
      this.blobType = ''
      this.error = ''
      this.loading = false
      this.mediaLoading = false
      this.downloading = false
    }
  }
}
</script>

<style scoped>
.preview-meta,
.preview-body,
.preview-image,
.preview-message {
  box-sizing: border-box;
  min-width: 0;
}
.preview-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 4px 16px;
  margin-bottom: 10px;
  color: #64748b;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.preview-meta strong {
  min-width: 0;
  color: #1e293b;
}
.preview-body {
  height: min(72vh, 760px);
  min-height: 0;
  overflow: auto;
  background: #f5f7fa;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
}
.preview-body iframe,
.preview-body video {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
  background: #fff;
}
.preview-body video {
  background: #1e293b;
  object-fit: contain;
}
.preview-image,
.preview-message {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100%;
  padding: 16px;
}
.preview-image img {
  display: block;
  max-width: 100%;
  height: auto;
}
.preview-message {
  flex-direction: column;
  color: #64748b;
  text-align: center;
  overflow-wrap: anywhere;
}
.preview-message i {
  color: #f59e0b;
  font-size: 42px;
}
.preview-message h3 {
  margin: 12px 0 5px;
  color: #334155;
}
.preview-message p {
  margin: 0 0 14px;
}
.file-preview-download {
  background: #008b4b;
  border-color: #008b4b;
}
.file-preview-download:hover,
.file-preview-download:focus {
  background: #00763f;
  border-color: #00763f;
}
</style>

<style>
.el-dialog__wrapper .el-dialog.file-preview-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
  min-width: 0;
}
.file-preview-dialog .el-dialog__title {
  display: block;
  margin-right: 28px;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.file-preview-dialog > .el-dialog__body {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding-top: 10px;
  padding-bottom: 10px;
}
</style>
