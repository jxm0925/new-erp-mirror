<template>
  <div class="drawing-files" :class="{ compact }">
    <input ref="picker" type="file" hidden :multiple="!replace" :accept="accept" :disabled="disabled" @change="pick">
    <div class="file-toolbar">
      <el-button
        :type="replace ? 'text' : 'success'"
        :size="compact ? 'mini' : 'small'"
        :icon="replace ? '' : compact ? 'el-icon-plus' : 'el-icon-upload2'"
        :class="replace ? 'replace-file' : 'choose-files'"
        :disabled="disabled || value.length >= 10"
        @click="$refs.picker.click()"
      >{{ replace ? '替换' : '上传图纸' }}</el-button>
      <span v-if="!compact" class="file-hint">已选 {{ value.length }}/10 份 · 每份不超过 50 MB</span>
    </div>
    <template v-if="!compact">
      <div class="file-formats">支持 PDF、PNG、JPG、JPEG、WEBP、GIF、DWG、DXF、STEP、STP、ZIP</div>
      <div v-for="(file, index) in value" :key="index" class="file-row">
        <i class="el-icon-document" />
        <span class="file-name">{{ file.name }}</span>
        <span class="file-hint">{{ sizeText(file.size) }}</span>
        <el-button type="text" size="mini" class="remove-file" :disabled="disabled" @click="remove(index)">移除</el-button>
      </div>
    </template>
  </div>
</template>

<script>
const accept = '.pdf,.png,.jpg,.jpeg,.webp,.gif,.dwg,.dxf,.step,.stp,.zip'
const extensions = accept.split(',')

export default {
  name: 'WorkOrderDrawingFiles',
  props: {
    value: { type: Array, default: () => [] },
    disabled: Boolean,
    compact: Boolean,
    replace: Boolean
  },
  data: () => ({ accept }),
  methods: {
    pick(event) {
      const files = Array.from(event.target.files || [])
      event.target.value = ''
      if (this.disabled || !files.length) return
      if (this.replace && files.length !== 1) return this.$message.warning('替换时请选择 1 份图纸')
      if (this.value.length + files.length > 10) return this.$message.warning('一次最多上传 10 份图纸，请重新选择')
      for (const file of files) {
        const ext = file.name.slice(file.name.lastIndexOf('.')).toLowerCase()
        if (!extensions.includes(ext)) return this.$message.warning('请选择 PDF、PNG、JPG、JPEG、WEBP、GIF、DWG、DXF、STEP、STP 或 ZIP 文件')
        if (file.size > 50 * 1024 * 1024) return this.$message.warning(`图纸「${file.name}」超过 50 MB，请重新选择`)
      }
      this.$emit('input', this.value.concat(files))
    },
    remove(index) {
      this.$emit('input', this.value.filter((file, i) => i !== index))
    },
    sizeText(size) {
      if (size < 1024) return `${size} B`
      if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)} KB`
      return `${(size / 1024 / 1024).toFixed(2)} MB`
    }
  }
}
</script>

<style scoped>
.drawing-files,
.drawing-files * {
  box-sizing: border-box;
  min-width: 0;
}
.drawing-files {
  line-height: 1.5;
}
.drawing-files:not(.compact) {
  padding: 12px 14px;
  background: #f8fafc;
  border-radius: 8px;
}
.file-toolbar,
.file-row {
  display: flex;
  align-items: center;
  gap: 10px;
}
.file-toolbar {
  flex-wrap: wrap;
}
.choose-files {
  background: #008b4b;
  border-color: #008b4b;
  color: #fff;
}
.choose-files:not(.is-disabled):hover,
.choose-files:not(.is-disabled):focus {
  background: #00763f;
  border-color: #00763f;
}
.is-disabled {
  opacity: .55;
}
.file-formats,
.file-hint {
  font-size: 12px;
  color: #64748b;
}
.file-formats {
  margin-top: 6px;
  overflow-wrap: anywhere;
}
.file-row {
  margin-top: 8px;
  padding-top: 6px;
  border-top: 1px solid #e2e8f0;
  font-size: 13px;
  color: #334155;
}
.file-name {
  flex: 1;
  overflow-wrap: anywhere;
}
.file-row > :not(.file-name) {
  flex: none;
}
.file-row i,
.replace-file {
  color: #008b4b;
}
.remove-file {
  color: #b42318;
}
</style>
