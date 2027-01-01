<template>
  <div class="production-person">
    <el-select
      :value="value" :size="size" :clearable="!operationId" filterable remote :default-first-option="!!typed"
      :remote-method="search" :loading="waiting" :no-data-text="error || '没有匹配的人员'"
      :placeholder="operationId ? '姓名 / 账号 / 手机号' : '搜索负责人'"
      @visible-change="toggle" @input.native="typing" @compositionend.native="typing" @input="choose"
    >
      <el-option v-for="person in waiting ? [] : options" :key="person.id" :value="person.id" :label="person.name" />
    </el-select>
    <div v-if="unconfirmed && !open" class="owner-warning" role="alert">
      请从候选中选择负责人，或
      <el-button type="text" size="mini" @click="unconfirmed = false">暂不指定</el-button>
    </div>
  </div>
</template>

<script>
import { listTaskPeople } from '../../../api/erp/production'
import { searchProductionUsers, errorText } from './mfg-helpers'

export default {
  name: 'ProductionPersonSelect',
  props: {
    value: { type: [Number, String], default: null },
    initialName: { type: String, default: '' },
    operationId: { type: [Number, String], default: null },
    size: { type: String, default: '' }
  },
  data() {
    const selected = this.value ? { id: this.value, name: this.initialName } : null
    return {
      selected, options: selected ? [selected] : [], open: false, sequence: 0, loading: false,
      typed: '', keyword: '', unconfirmed: false, error: ''
    }
  },
  computed: {
    waiting() { return this.loading || (this.open && this.typed !== this.keyword) }
  },
  beforeDestroy() { this.sequence++ },
  methods: {
    toggle(open) {
      this.open = open
      if (open) {
        this.typed = ''
        this.search('')
        return
      }
      this.sequence++
      this.loading = false
      this.options = this.selected ? [this.selected] : []
      if (this.typed && this.selected) this.$message.info('没有选中新人员，已保留原选择')
    },
    typing(event) {
      // Element 的远程回调有防抖。立即记录实际输入，防止快速失焦、保存时把未选中的文字当成主动留空。
      this.typed = event.target.value.trim()
      this.unconfirmed = !this.operationId && !this.value && !!this.typed
    },
    async search(text) {
      if (!this.open) return
      const keyword = text.trim()
      const sequence = ++this.sequence
      this.keyword = keyword
      this.error = ''
      this.loading = true
      try {
        const rows = this.operationId
          ? (await listTaskPeople(this.operationId, { keyword: keyword || undefined })).data.data
          : await searchProductionUsers(keyword)
        // 展开时的空查询和连续输入可能乱序返回，旧响应不能覆盖新候选。
        if (sequence === this.sequence) this.options = rows || []
      } catch (error) {
        if (sequence !== this.sequence || keyword !== this.typed) return
        this.options = []
        this.error = errorText(error, '人员加载失败，请重新搜索')
        if (error.code !== 'ERR_CANCELED') this.$message.error(this.error)
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    choose(id) {
      if (id && this.waiting) return
      this.selected = this.options.find(person => person.id === id) || null
      this.typed = ''
      this.keyword = ''
      this.unconfirmed = false
      this.$emit('input', id || null)
    },
    validateOwner() {
      if (!this.unconfirmed) return true
      this.$message.warning('负责人尚未选中，请从候选中选择或点击“暂不指定”')
      return false
    }
  }
}
</script>

<style scoped>
.production-person,
.production-person .el-select {
  box-sizing: border-box;
  min-width: 0;
  width: 100%;
}
.owner-warning {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  color: #92400e;
  overflow-wrap: anywhere;
}
.owner-warning .el-button {
  padding: 0;
  color: #008b4b;
}
</style>
