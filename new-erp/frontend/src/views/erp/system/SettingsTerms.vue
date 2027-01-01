<template>
  <div class="terms" role="group" :aria-label="label">
    <span v-for="(word, index) in value" :key="word" class="term">
      <span>{{ word }}</span>
      <button v-if="!disabled" type="button" class="el-icon-close" :aria-label="'移除' + word"
        @click="remove(index)" />
    </span>
    <span v-if="disabled && !value.length" class="settings-hint">暂无扩展词</span>
    <div v-if="editing" class="term-entry">
      <el-input ref="input" :value="entry.text" :disabled="disabled" :maxlength="maxlength" size="small"
        :placeholder="'输入' + label" @input="input" @keydown.enter.native="add" @keyup.esc.native="cancel" />
      <el-button size="small" type="text" :disabled="disabled || !entry.text.trim()" @click="add">确定</el-button>
      <el-button size="small" type="text" :disabled="disabled" @click="cancel">取消</el-button>
    </div>
    <button v-else-if="!disabled" type="button" class="add-term" :aria-label="'添加' + label" @click="start">
      <i class="el-icon-plus" /> 添加
    </button>
  </div>
</template>

<script>
export default {
  name: 'SettingsTerms',
  props: {
    value: { type: Array, required: true },
    field: { type: String, required: true },
    label: { type: String, required: true },
    maxlength: { type: Number, required: true },
    limit: { type: Number, required: true },
    optional: Boolean,
    disabled: Boolean,
    entry: Object
  },
  computed: {
    editing() { return this.entry?.field === this.field }
  },
  methods: {
    start() {
      if (this.disabled) return
      if (this.entry?.text) return this.$message.warning('请先确认或取消当前输入')
      if (this.value.length >= this.limit) return this.$message.warning(this.label + '最多 ' + this.limit + ' 项')
      this.input('')
      this.$nextTick(() => this.$refs.input?.focus())
    },
    // 草稿保留在面板，未确认的输入参与未保存提示，但不进入提交的词库。
    input(text) {
      this.$emit('update:entry', { field: this.field, text })
    },
    cancel() {
      this.$emit('update:entry', null)
    },
    add(event) {
      if (event.isComposing || event.keyCode === 229 || this.disabled || !this.editing) return
      const word = this.entry.text.trim()
      if (!word) return
      if (this.value.some(item => item.toLowerCase() === word.toLowerCase())) {
        return this.$message.warning(this.label + '已存在')
      }
      this.$emit('input', [...this.value, word])
      this.cancel()
    },
    remove(index) {
      if (this.disabled) return
      if (!this.optional && this.value.length === 1) return this.$message.warning(this.label + '至少保留一项')
      this.$emit('input', this.value.filter((_, i) => i !== index))
    }
  }
}
</script>

<style scoped>
.terms, .term, .term-entry {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.terms {
  flex-wrap: wrap;
}
.term > span {
  min-width: 0;
}
.term, .add-term {
  padding: 4px 10px;
  font-size: 13px;
  line-height: 18px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
  overflow-wrap: anywhere;
}
.term button {
  flex: 0 0 16px;
  height: 16px;
  background: transparent;
  border: 0;
  border-radius: 50%;
  padding: 0;
  cursor: pointer;
  color: #dc3d43;
}
.term button:hover {
  color: #b91c1c;
  background: #fef2f2;
}
.add-term {
  border: 1px dashed #008b4b;
  color: #008b4b;
  background: #fff;
  cursor: pointer;
  white-space: nowrap;
}
.add-term:hover {
  background: #f0fdf4;
  color: #00763f;
}
.term-entry .el-input {
  width: 162px;
  min-width: 0;
}
.term-entry .el-button {
  flex-shrink: 0;
  margin: 0;
}
</style>
