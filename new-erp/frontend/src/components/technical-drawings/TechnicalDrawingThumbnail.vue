<template>
  <img v-if="image && src" :src="src" :alt="drawing.drawing_name">
  <span v-else class="file-icon-box"><i :class="loading ? 'el-icon-loading' : 'el-icon-document'" /> {{ drawing.original_name || drawing.drawing_name }}</span>
</template>
<script>
import { downloadTechnicalDrawing } from '@/api/erp/technicalDrawings'
export default {
  name: 'TechnicalDrawingThumbnail',
  props: { drawing: { type: Object, required: true } },
  data: () => ({ src: '', objectUrl: '', loading: false, sequence: 0 }),
  computed: {
    version() { return this.drawing.technical_drawing },
    primary() { return this.version?.files?.[0] },
    image() { return /^image\//.test(this.primary?.mime_type || this.drawing.mime_type || '') },
    fileParams() {
      if (!this.version) return null
      const { work_order_id, usage_id } = this.version
      return { file_id: this.primary?.id, ...(work_order_id ? { work_order_id } : { usage_id }) }
    },
    context() {
      return JSON.stringify([this.drawing.url, this.image, this.version?.revision_id, this.fileParams, this.version?.can_download])
    }
  },
  watch: { context: { immediate: true, handler() { this.load() } } },
  beforeDestroy() { this.release(); this.sequence += 1 },
  methods: {
    release() { if (this.objectUrl) URL.revokeObjectURL(this.objectUrl); this.objectUrl = ''; this.src = '' },
    async load() {
      const sequence = ++this.sequence; this.release(); this.loading = false
      if (!this.image) return
      if (!this.version) { this.src = this.drawing.url; return }
      if (this.version.can_download === false || this.primary?.can_download === false) return
      this.loading = true
      try {
        const { data } = await downloadTechnicalDrawing(this.version.revision_id, this.fileParams)
        if (sequence !== this.sequence) return
        this.objectUrl = URL.createObjectURL(data)
        this.src = this.objectUrl
      }
      catch (_) { /* 文件名仍提供进入鉴权预览和重试的入口。 */ }
      finally { if (sequence === this.sequence) this.loading = false }
    }
  }
}
</script>
