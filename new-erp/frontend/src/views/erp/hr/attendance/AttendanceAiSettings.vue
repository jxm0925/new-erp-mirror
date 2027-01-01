<template>
  <div class="att-toolbar ai-settings">
    <el-button v-if="memory.scopes.length" type="text" size="mini" icon="el-icon-collection" :disabled="disabled" @click="open()">
      已记住习惯（{{ memory.loading ? '…' : memory.error ? '重试' : memory.items.length }}）
    </el-button>
    <el-select v-if="models.length > 1" v-model="modelIndex" class="model" size="mini" aria-label="选择 AI 模型"
      popper-class="att-popper" :disabled="disabled" @change="selectModel">
      <el-option v-for="(model, i) in models" :key="i" :value="i" :label="model.label">
        {{ model.label }}{{ model.supports_vision ? ' · 可直接读图' : '' }}
      </el-option>
    </el-select>
    <div v-if="visible" class="att-dialog-host">
      <el-dialog :visible="true" :title="departmentName + ' · 已记住的习惯'" width="580px" custom-class="att-dialog"
        append-to-body :lock-scroll="false" :close-on-click-modal="false" :close-on-press-escape="!memory.saving"
        :show-close="!memory.saving" @close="visible = false">
        <div v-if="memory.loading" class="att-muted" role="status"><i class="el-icon-loading" /> 正在读取部门习惯…</div>
        <div v-else-if="memory.error" class="att-warning" role="alert">
          {{ memory.error }} <el-button type="text" @click="load">重新加载</el-button>
        </div>
        <template v-else>
          <div class="att-toolbar">
            <el-radio-group v-if="memory.scopes.length > 1" v-model="scope" size="mini" :disabled="memory.saving">
              <el-radio-button v-for="code in memory.scopes" :key="code" :label="code">添加{{ labels[code] }}习惯</el-radio-button>
            </el-radio-group>
            <strong v-else>添加{{ labels[scope] }}习惯</strong>
            <span class="att-muted">部门共 {{ memory.items.length }} / 20 条</span>
          </div>
          <div class="att-toolbar composer">
            <el-input v-model="content" size="small" :disabled="memory.saving" maxlength="160" show-word-limit
              :placeholder="'输入想要长期保留的' + labels[scope] + '习惯'" @keyup.enter.native="add" />
            <el-button type="success" size="small" :disabled="!content.trim() || memory.saving" @click="add">记住</el-button>
          </div>
          <div v-if="!items.length" class="att-muted">还没有记住习惯。</div>
          <div v-for="item in items" :key="item.id" class="memory-row">
            <div>
              <div><span class="att-chip">{{ labels[item.scope] }}</span> {{ item.content }}</div>
              <div class="att-muted">{{ item.created_by_name }}&#12288;{{ item.updated_at }}</div>
            </div>
            <div v-if="deleting === item.id" class="att-toolbar">
              <el-button type="text" size="mini" :disabled="memory.saving" @click="deleting = null">取消</el-button>
              <el-button type="text" size="mini" class="remove" :disabled="memory.saving" @click="remove(item)">确认删除</el-button>
            </div>
            <el-button v-else-if="memory.scopes.includes(item.scope)" type="text" size="mini" class="remove" :disabled="memory.saving"
              @click="deleting = item.id">删除</el-button>
            <span v-else class="att-muted">只读</span>
          </div>
        </template>
        <div slot="footer">
          <el-button size="small" :disabled="memory.saving" @click="visible = false">关闭</el-button>
        </div>
      </el-dialog>
    </div>
  </div>
</template>

<script>
import { listAttendanceAiMemories, addAttendanceAiMemory, deleteAttendanceAiMemory } from '@/api/erp/attendance'
import { canTarget } from './records'
import { ruleDepartmentName } from './attendanceRuleFields'

const permissions = { schedule: 'attendance.schedule.manage', rule: 'attendance.rule.manage' }

export default {
  name: 'AttendanceAiSettings',
  props: {
    meta: { type: Object, required: true },
    departmentId: { type: Number, default: null },
    defaultScope: { type: String, required: true },
    disabled: Boolean
  },
  data() {
    return {
      labels: { schedule: '排班', rule: '规则' },
      modelIndex: 0,
      visible: false,
      content: '',
      scope: this.defaultScope,
      deleting: null,
      items: [],
      otherSaved: [],
      loading: true,
      saving: false,
      error: ''
    }
  },
  computed: {
    models() { return this.meta.ai_models || [] },
    departmentName() { return ruleDepartmentName(this.meta, this.departmentId) },
    memory() {
      const scopes = Object.keys(permissions).filter(scope => this.departmentId && canTarget(this.meta, permissions[scope], this.departmentId))
      return {
        scopes, loading: this.loading, saving: this.saving, error: this.error, items: this.items,
        departmentId: this.departmentId, otherSaved: this.otherSaved
      }
    }
  },
  watch: {
    memory: {
      immediate: true,
      handler(value) { this.$emit('memory', value) }
    }
  },
  created() {
    this.selectModel()
    this.load()
  },
  methods: {
    selectModel() {
      const model = this.models[this.modelIndex]
      this.$emit('model', model ? { service_code: model.service_code, model_name: model.model_name } : {})
    },
    open(item = null) {
      if (!this.memory.scopes.length) return
      this.scope = item?.scope || this.defaultScope
      this.content = ''
      this.deleting = item?.id || null
      this.visible = true
      if (this.error) this.load()
    },
    async load() {
      if (!this.memory.scopes.length) {
        this.loading = false
        return
      }
      this.loading = true
      this.error = ''
      try {
        this.items = await listAttendanceAiMemories({ department_legacy_id: this.departmentId })
      } catch (error) {
        this.error = error.userMessage || '读取部门习惯失败'
      } finally {
        this.loading = false
      }
    },
    async add() {
      if (await this.remember({ scope: this.scope, content: this.content.trim() })) this.content = ''
    },
    async remember({ scope, content, department_legacy_id: dept = this.departmentId, can_save: allowed }) {
      if (!dept || allowed === false || !content || this.loading || this.saving || !canTarget(this.meta, permissions[scope], dept)) return
      this.saving = true
      try {
        // 对话建议与手动新增共用人工采纳入口。并发重复采纳时，服务端会返回同一条习惯。
        const saved = await addAttendanceAiMemory({ department_legacy_id: dept, scope, content })
        const list = dept === this.departmentId ? this.items : this.otherSaved
        if (!list.some(item => item.id === saved.id)) list.push({ ...saved, department_legacy_id: dept })
        this.$message.success('已记住这条' + this.labels[saved.scope] + '习惯')
        return true
      } catch (error) {
        this.$message.error(error.userMessage || '未能记住这条习惯')
      } finally {
        this.saving = false
      }
    },
    async remove(item) {
      if (this.saving || !this.memory.scopes.includes(item.scope)) return
      this.saving = true
      try {
        await deleteAttendanceAiMemory(item.id, { department_legacy_id: this.departmentId })
        this.items = this.items.filter(row => row.id !== item.id)
        this.deleting = null
      } catch (error) {
        this.$message.error(error.userMessage || '删除习惯失败')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.ai-settings {
  margin-left: auto;
}

.model {
  width: min(246px, 100%);
  min-width: 0;
}

.composer {
  margin: 14px 0;
}

.composer .el-input {
  flex: 1 1 200px;
}

.memory-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 10px;
  padding: 12px 0;
  border-top: 1px solid #e2e8f0;
}

.memory-row .remove {
  color: #b91c1c;
}

@media (max-width: 780px) {
  .ai-settings {
    margin-left: 0;
  }
}
</style>
