<template>
  <div class="attachments">
    <input ref="picker" hidden multiple type="file" accept="image/jpeg,image/png,image/webp"
      :disabled="disabled" @change="pick">
    <div v-if="value.length" class="att-toolbar">
      <span v-for="image in value" :key="image.url" class="thumb">
        <img :src="image.url" :alt="image.file.name">
        <button type="button" :disabled="disabled" :aria-label="'移除图片 ' + image.file.name" @click="remove(image)">
          <i class="el-icon-close" />
        </button>
      </span>
    </div>
    <div class="att-toolbar">
      <el-button type="text" icon="el-icon-picture-outline" :disabled="disabled || value.length >= 3"
        @click="$refs.picker.click()">上传图片（{{ value.length }}/3）</el-button>
      <span class="att-muted">拖拽或 Ctrl+V 粘贴 · 每张 ≤ 8MB</span>
    </div>
  </div>
</template>

<script>
export default {
  name: 'AttendanceImageAttach',
  props: {
    value: { type: Array, required: true },
    disabled: Boolean
  },
  methods: {
    pick(event) {
      this.add(Array.from(event.target.files))
      event.target.value = ''
    },
    paste(event) {
      const clipboard = event.clipboardData
      const files = clipboard?.files?.length ? Array.from(clipboard.files) :
        Array.from(clipboard?.items || []).filter(item => item.kind === 'file').map(item => item.getAsFile()).filter(Boolean)
      if (!files.length) return
      event.preventDefault()
      this.add(files)
    },
    add(files) {
      if (this.disabled || !files.length) return
      if (files.length + this.value.length > 3) return this.$message.warning('每次最多上传 3 张图片，请重新选择。')
      if (files.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
        return this.$message.warning('仅支持 JPG、PNG 或 WebP 图片。')
      }
      if (files.some(file => !file.size || file.size > 8 * 1024 * 1024)) {
        return this.$message.warning('图片不能为空，每张不能超过 8MB。')
      }
      this.$emit('input', this.value.concat(files.map(file => ({ file, url: URL.createObjectURL(file) }))))
    },
    remove(image) {
      URL.revokeObjectURL(image.url)
      this.$emit('input', this.value.filter(item => item !== image))
    }
  }
}
</script>

<style scoped>
.thumb {
  position: relative;
  display: inline-flex;
  margin-top: 6px;
}

.thumb img {
  width: 56px;
  height: 48px;
  object-fit: contain;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  background: #fff;
}

.thumb button {
  position: absolute;
  top: -6px;
  right: -6px;
  width: 20px;
  height: 20px;
  padding: 0;
  border: 1px solid #fff;
  border-radius: 50%;
  background: #475569;
  color: #fff;
  cursor: pointer;
}
</style>
