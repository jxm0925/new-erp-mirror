<template>
  <div class="crm-attachments">
    <el-upload
      v-if="!readonly && !atLimit"
      :key="session"
      ref="uploader"
      action="#"
      :before-upload="beforeUpload"
      :http-request="upload"
      :show-file-list="false"
      :disabled="uploading"
      :accept="accept"
      :multiple="multiple"
      :limit="remaining"
      :on-exceed="exceeded"
    >
      <el-button size="small" :loading="uploading" icon="el-icon-upload2">{{ images ? '上传图片' : '上传附件' }}</el-button>
    </el-upload>
    <span v-else-if="!readonly && value.length === max" class="crm-muted crm-attachment-limit">{{ limitHint || `最多上传 ${max} 份，如需替换请先移除已选附件` }}</span>
    <span v-for="file in value" :key="file.id" class="crm-attachment">
      <el-button type="text" size="small" class="crm-attachment-name" :title="file.name || file.original_name || '附件'" @click="download(file)">{{ file.name || file.original_name || '附件' }}</el-button>
      <span v-if="file.size" class="crm-muted crm-attachment-size">{{ Math.ceil(file.size / 1024) }} KB</span>
      <el-button v-if="!readonly" type="text" size="mini" icon="el-icon-close" class="crm-attachment-remove" :disabled="uploading" aria-label="移除附件" @click="$emit('input', value.filter(item => item.id !== file.id))" />
    </span>
  </div>
</template>
<script>
import { uploadCrmAttachment, downloadCrmAttachment, crmError } from '@/api/erp/crm'
export default {
  name: 'CrmAttachments',
  props: {
    value: { type: Array, default: () => [] },
    readonly: Boolean,
    images: Boolean,
    transferLeadId: [Number, String],
    downloadRequest: { type: Function, default: downloadCrmAttachment },
    max: { type: Number, default: 0 },
    multiple: { type: Boolean, default: false },
    limitHint: { type: String, default: '' }
  },
  data: () => ({ activeUploads: 0, batch: [], session: 0 }),
  computed: {
    accept() { return this.images ? 'image/*' : '' },
    uploading() { return this.activeUploads > 0 },
    atLimit() { return this.max > 0 && this.value.length >= this.max },
    remaining() { return this.max > 0 ? Math.max(0, this.max - this.value.length) : undefined }
  },
  beforeDestroy() { this.session += 1 },
  methods: {
    reset() {
      this.session += 1
      this.batch = []
      this.activeUploads = 0
      this.$emit('busy', false)
    },
    exceeded() {
      this.$message.warning(`最多上传 ${this.max} 份，还可选择 ${this.remaining} 份，本次未上传，请重新选择`)
    },
    beforeUpload(file) {
      if (this.images && !file.type.startsWith('image/')) {
        this.$message.warning('请选择图片文件')
        return false
      }
      if (this.max > 0 && this.value.length + this.activeUploads >= this.max) {
        this.exceeded()
        return false
      }
      return true
    },
    async upload(request) {
      const session = this.session
      const form = new FormData()
      form.append('file', request.file)
      if (this.transferLeadId) {
        form.append('scene', 'lead_transfer')
        form.append('lead_id', this.transferLeadId)
      }
      // 同一批并发请求按选择顺序保留，避免多个响应在 Vue 回写 value 前相互覆盖。
      const index = this.batch.push(null) - 1
      this.activeUploads += 1
      if (this.activeUploads === 1) this.$emit('busy', true)
      try {
        const { data } = await uploadCrmAttachment(form)
        if (session !== this.session) return
        this.batch[index] = data.data || data
      } catch (error) {
        if (session === this.session) this.$message.error(`${request.file.name}：${crmError(error, '附件上传失败')}`)
      } finally {
        if (session === this.session) {
          this.activeUploads -= 1
          if (!this.uploading) {
            const files = this.batch.filter(Boolean)
            this.batch = []
            // 已完成的文件由外部 v-model 持有，避免 Element 在下次选择时重复占用名额。
            this.$refs.uploader?.clearFiles()
            if (files.length) this.$emit('input', [...this.value, ...files])
            this.$emit('busy', false)
          }
        }
      }
    },
    async download(file) {
      try {
        const response = await this.downloadRequest(file.id)
        const url = URL.createObjectURL(response.data)
        const link = document.createElement('a')
        link.href = url
        link.download = file.name || file.original_name || '附件'
        link.click()
        setTimeout(() => URL.revokeObjectURL(url), 1000)
      } catch (error) { this.$message.error(crmError(error, '附件下载失败')) }
    }
  }
}
</script>
<style scoped>
.crm-attachments {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  line-height: 1.4;
  box-sizing: border-box;
}
.crm-attachment-limit {
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: 12px;
}
.crm-attachment {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 8px;
  min-height: 28px;
  line-height: 1.4;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 5px;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
  overflow: hidden;
}
.crm-attachment-name {
  flex: 0 1 auto;
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 4px 0;
}
.crm-attachment-name ::v-deep > span {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.crm-attachment-size,
.crm-attachment-remove {
  flex-shrink: 0;
  white-space: nowrap;
}
.crm-attachment-remove {
  margin-left: 0;
  padding: 4px 2px;
}
</style>
