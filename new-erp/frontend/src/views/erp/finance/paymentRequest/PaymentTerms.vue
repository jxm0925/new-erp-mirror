<template>
  <div class="payment-terms" :class="{ readonly: disabled }" @click.self="focus">
    <el-tag v-for="(term, index) in value" :key="index" size="small" type="success" :closable="!disabled"
      :disable-transitions="true" @close="remove(index)">{{ term }}</el-tag>
    <input v-if="!disabled" ref="editor" v-model="pending" type="text" :aria-label="label" autocomplete="off"
      :placeholder="value.length ? '添加…' : '输入后回车'" @keydown.enter="append" @blur="append" />
    <span v-else-if="!value.length">未设置</span>
  </div>
</template>

<script>
export default {
  name: 'PaymentTerms',
  props: {
    value: { type: Array, required: true },
    label: { type: String, required: true },
    disabled: Boolean
  },
  data: () => ({ pending: '' }),
  methods: {
    focus() { this.$refs.editor?.focus() },
    append(event) {
      // 点保存也会先移出焦点，未按回车的最后一项需一并提交。输入法选词时不提前截断。
      if (this.disabled || event.isComposing || event.keyCode === 229) return
      if (event.type === 'keydown') event.preventDefault()
      const additions = this.pending.split(/[，,、]/).map(term => term.trim()).filter(Boolean)
      if (additions.length) this.$emit('input', [...new Set([...this.value, ...additions])])
      this.pending = ''
    },
    remove(index) {
      if (!this.disabled) this.$emit('input', this.value.filter((_, i) => i !== index))
    }
  }
}
</script>

<style scoped>
.payment-terms {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-height: 34px;
  gap: 4px;
  padding: 4px 7px;
  border: 1px solid #dcdfe6;
  background: #fff;
  border-radius: 5px;
  cursor: text;
}
.payment-terms.readonly {
  background: #f8fafc;
  color: #64748b;
  cursor: default;
}
.payment-terms:focus-within {
  border-color: #008b4b;
}
.payment-terms .el-tag {
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  height: auto;
  background: #f0fdf4;
  color: #00763f;
  border-color: #bbf7d0;
}
.payment-terms input {
  flex: 1 1 84px;
  min-width: 0;
  padding: 0 3px;
  height: 24px;
  font: inherit;
  color: #1e293b;
  outline: none;
  border: 0;
}
.payment-terms input::placeholder {
  color: #94a3b8;
}
</style>
