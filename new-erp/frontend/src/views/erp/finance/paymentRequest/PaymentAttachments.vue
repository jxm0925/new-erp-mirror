<template>
  <div class="file-wall" :class="{ large, 'paste-target': !readonly, 'paste-default': pasteDefault }"
    @focusin="selectTarget" @mousedown="selectTarget">
    <payment-attachment-tile v-for="file in items" :key="file.id" :file="file" :download="download"
      :removable="!readonly && !uploading && !disabled" @remove="remove(file.id)" />
    <template v-if="!readonly">
      <input ref="picker" type="file" hidden :accept="accept" :multiple="limit > 1" @change="choose">
      <button v-if="items.length < limit" type="button" class="add-file" :disabled="uploading || disabled"
        @click="$refs.picker.click()">
        <i :class="uploading ? 'el-icon-loading' : 'el-icon-plus'" />
        <template v-if="uploading">上传中 {{ position }} / {{ count }} · {{ progress }}%</template>
        <template v-else>{{ label }}<span>或 Ctrl+V 粘贴</span></template>
      </button>
    </template>
  </div>
</template>

<script>
import { uploadPaymentRequestAttachment } from '@/api/erp/paymentRequests'
import PaymentAttachmentTile from './PaymentAttachmentTile.vue'

// 退回、收票、个人收款码等弹窗可能同时挂在 body 上。剪贴板只能交给最上层可见弹窗，
// 该弹窗有多个上传区时以最后选中的区域为准，防止同一截图被重复上传或绑定为错误用途。
const targets = new WeakMap()

function pasteTarget() {
  const top = Array.from(document.querySelectorAll('.el-dialog__wrapper'))
    .filter(node => node.getClientRects().length)
    .sort((a, b) => Number(b.style.zIndex) - Number(a.style.zIndex))[0]
  if (!top) return null
  const selected = targets.get(top)
  if (selected && top.contains(selected) && selected.getClientRects().length) return selected
  return top.querySelector('.paste-target.paste-default') || top.querySelector('.paste-target')
}

export default {
  name: 'PaymentAttachments',
  components: { PaymentAttachmentTile },
  props: {
    value: { type: Array, default: () => [] },
    files: { type: Array, default: () => [] },
    label: { type: String, default: '上传图片' },
    limit: { type: Number, default: 1 },
    type: String, readonly: Boolean, large: Boolean, download: Boolean, pasteDefault: Boolean, disabled: Boolean
  },
  data: () => ({ uploaded: {}, uploading: false, progress: 0, position: 0, count: 0 }),
  computed: {
    items() {
      return (this.readonly ? this.files : this.value).filter(Boolean)
        .map(item => typeof item === 'object' ? item : (this.uploaded[item] || { id: item }))
    },
    accept() {
      return 'image/png,image/jpeg,image/webp,image/gif' + (this.type === 'invoice' ? ',application/pdf' : '')
    }
  },
  mounted() {
    if (!this.readonly) document.addEventListener('paste', this.paste)
  },
  beforeDestroy() {
    document.removeEventListener('paste', this.paste)
    if (this.uploading) this.$emit('busy', false)
  },
  methods: {
    selectTarget() {
      const dialog = this.$el.closest('.el-dialog__wrapper')
      if (!this.readonly && dialog) targets.set(dialog, this.$el)
    },
    paste(event) {
      const clipboard = event.clipboardData
      if (!clipboard || event.defaultPrevented || pasteTarget() !== this.$el) return
      const files = clipboard.files.length ? Array.from(clipboard.files)
        : Array.from(clipboard.items).filter(item => item.kind === 'file').map(item => item.getAsFile())
      const images = files.filter(file => file?.type.startsWith('image/'))
      if (!images.length) return
      event.preventDefault()
      this.upload(images)
    },
    choose(event) {
      const files = Array.from(event.target.files)
      event.target.value = ''
      if (files.length) this.upload(files)
    },
    remove(id) {
      if (this.disabled || this.uploading) return
      this.$emit('input', this.value.filter(item => item !== id))
      this.$delete(this.uploaded, id)
    },
    async upload(files) {
      if (this.disabled) return
      if (this.uploading) return this.$message.warning('请等待当前附件上传完成')
      if (files.length + this.value.length > this.limit) return this.$message.warning('本栏最多上传 ' + this.limit + ' 份附件')
      if (files.some(file => !this.accept.split(',').includes(file.type) || !file.size || file.size > 15 * 1024 * 1024)) {
        return this.$message.warning('请选择 15 MB 以内的 JPG、PNG、WebP、GIF 图片' + (this.type === 'invoice' ? '或 PDF 文件' : ''))
      }
      this.count = files.length
      this.uploading = true
      this.$emit('busy', true)
      // 每份草稿独立返回 ID，按选图顺序追加。中途关闭或换渠道后禁止回写新表单。
      const ids = this.value.slice()
      const type = this.type
      try {
        for (const [index, file] of files.entries()) {
          this.position = index + 1
          this.progress = 0
          const response = await uploadPaymentRequestAttachment(file, type, event => {
            this.progress = event.total ? Math.round(event.loaded * 100 / event.total) : 0
          })
          if (this._isDestroyed || type !== this.type) return
          const attachment = response.data.data
          this.$set(this.uploaded, attachment.id, attachment)
          ids.push(attachment.id)
          this.$emit('input', ids.slice())
        }
        // 选完商家码后，下一次直接粘贴按业务凭证接收，避免误把小票当作第二张收款码。
        const dialog = this.$el.closest('.el-dialog__wrapper')
        if (targets.get(dialog) === this.$el) targets.delete(dialog)
      } catch (error) {
        if (!this._isDestroyed) this.$message.error(error.userMessage || '附件上传失败，请重新选择')
      } finally {
        this.uploading = false
        this.$emit('busy', false)
      }
    }
  }
}
</script>

<style scoped>
.file-wall {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(96px, 100%), 1fr));
  gap: 10px;
}
.file-wall.large {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 260px));
  justify-content: center;
}
.add-file {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 92px;
  gap: 4px;
  padding: 8px;
  background: #f8fafc;
  color: #64748b;
  border: 1.5px dashed #cbd5e1;
  border-radius: 8px;
  font-size: 12px;
  cursor: pointer;
}
.add-file i {
  font-size: 18px;
}
.add-file:hover, .add-file:focus {
  background: #f0fdf4;
  color: #008b4b;
  border-color: #008b4b;
}
</style>
