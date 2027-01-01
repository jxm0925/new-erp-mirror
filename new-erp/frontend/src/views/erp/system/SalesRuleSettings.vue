<template>
  <settings-panel title="销售与退货规则配置" group="仓储与销服"
    description="维护订单优先级、附件上传限制和销售、采购退货的常用原因。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="error" @reload="reload" @save="save">
    <template v-if="values">
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">订单优先级</h3>
          <span class="settings-hint">等级越小越优先，1、2 级按加急处理</span>
        </div>
        <settings-table class="priorities" :data="values.order_priorities" row-key="level" size="small">
          <el-table-column prop="level" label="等级" width="58" align="center" />
          <el-table-column prop="label" label="名称" min-width="78" />
          <el-table-column label="安排说明" min-width="110">
            <template slot-scope="{ row }">{{ row.description || '—' }}</template>
          </el-table-column>
          <el-table-column label="标签颜色" width="100" align="center">
            <template slot-scope="{ row }">
              <span class="color-sample" :class="row.tag_type">{{ colors[row.tag_type] }}</span>
            </template>
          </el-table-column>
          <el-table-column v-if="canManage" label="操作" width="68" align="right">
            <template slot-scope="{ row }">
              <el-button type="text" size="small" :disabled="busy" @click="editPriority(row)">编辑</el-button>
            </template>
          </el-table-column>
        </settings-table>
      </section>

      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">销售订单附件</h3>
          <div class="file-limit">
            <span>单个文件上限</span>
            <el-input-number v-if="canManage" v-model="policy.max_size_mb" :min="1" :max="200"
              :precision="0" size="small" :disabled="busy" label="单个附件大小上限" />
            <strong v-else>{{ policy.max_size_mb }}</strong>
            <span>MB</span>
          </div>
        </div>
        <div class="rule-row">
          <span>允许格式</span>
          <settings-chips :value="policy.allowed_extensions" :options="formatOptions" aria-label="允许的附件格式"
            :disabled="!canManage || busy" @input="setExtensions" />
        </div>
      </section>

      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">退货原因</h3>
          <span class="settings-hint">开单时可选用以下原因，也可自行填写</span>
        </div>
        <div v-for="(name, type) in reasonTypes" :key="type" class="rule-row">
          <span>{{ name }}</span>
          <settings-terms v-model="values.return_reasons[type]" :field="type" :label="name + '原因'"
            :maxlength="80" :limit="100" :entry.sync="entry" :disabled="busy || !canManage" />
        </div>
      </section>

      <el-dialog v-if="canManage" :visible.sync="editingPriority" append-to-body custom-class="settings-dialog"
        width="500px" title="编辑订单优先级" :close-on-click-modal="false">
        <el-form v-if="priority" :model="priority" label-position="top" size="small" :disabled="busy"
          @submit.native.prevent="confirmPriority">
          <el-form-item :label="priority.level + ' 级名称'" required>
            <el-input v-model.trim="priority.label" :maxlength="20" placeholder="请输入优先级名称" />
          </el-form-item>
          <el-form-item label="安排说明">
            <el-input v-model.trim="priority.description" :maxlength="80" placeholder="安排说明（选填）" />
          </el-form-item>
          <el-form-item label="标签颜色" required>
            <el-select v-model="priority.tag_type">
              <el-option v-for="(name, type) in colors" :key="type" :value="type" :label="name">
                <span class="color-sample" :class="type">{{ name }}</span>
              </el-option>
            </el-select>
          </el-form-item>
        </el-form>
        <template slot="footer">
          <el-button size="small" @click="editingPriority = false">取消</el-button>
          <el-button size="small" type="primary" :disabled="busy" @click="confirmPriority">确定</el-button>
        </template>
      </el-dialog>
    </template>
  </settings-panel>
</template>

<script>
import SettingsPanel from './SettingsPanel.vue'
import SettingsTable from './SettingsTable.vue'
import SettingsChips from './SettingsChips.vue'
import SettingsTerms from './SettingsTerms.vue'
import { getSalesRuleSettings, saveSalesRuleSettings } from '@/api/erp/thirdPartyService'

export default {
  name: 'SalesRuleSettings',
  components: { SettingsPanel, SettingsTable, SettingsChips, SettingsTerms },
  data: () => ({
    colors: { danger: '红色', warning: '橙色', success: '绿色', info: '灰色' },
    reasonTypes: { sales: '销售退货', purchase: '采购退货' },
    values: null, versions: {}, extensions: [], snapshot: '', canManage: false,
    loading: false, saving: false, conflict: false, error: '', entry: null,
    editingPriority: false, priority: null
  }),
  computed: {
    formatOptions() { return this.extensions.map(value => ({ value, label: value.toUpperCase() })) },
    policy() { return this.values.order_attachment_policy },
    busy() { return this.loading || this.saving },
    dirty() { return !!this.values && (!!this.entry?.text || this.snapshot !== JSON.stringify(this.values)) }
  },
  created() { this.reload() },
  deactivated() { this.editingPriority = false },
  methods: {
    setExtensions(list) {
      if (!this.canManage || this.busy) return
      if (!list.length) return this.$message.warning('至少保留一种附件格式')
      this.policy.allowed_extensions = this.extensions.filter(extension => list.includes(extension))
    },
    editPriority(row) {
      if (!this.canManage || this.busy) return
      this.priority = { ...row }
      this.editingPriority = true
    },
    confirmPriority() {
      if (!this.canManage || this.busy || !this.editingPriority) return
      const { level, label, description, tag_type } = this.priority
      if (!label) return this.$message.warning('请填写优先级名称')
      const rows = this.values.order_priorities
      if (rows.some(row => row.level !== level && row.label.toLowerCase() === label.toLowerCase())) {
        return this.$message.warning('优先级名称不能重复')
      }
      // 等级关联工单加急判断。弹窗只确认该等级的展示信息，整组保存时再提交。
      Object.assign(rows.find(row => row.level === level), { label, description, tag_type })
      this.editingPriority = false
    },
    apply({ values, versions, can_manage, safe_extensions }) {
      this.values = values
      this.versions = versions
      if (safe_extensions) this.extensions = safe_extensions
      this.canManage = can_manage
      this.snapshot = JSON.stringify(values)
      this.conflict = false
      this.error = ''
      this.entry = null
    },
    failed(error) {
      const { status, data } = error.response || {}
      if (status === 403) {
        this.canManage = false
        this.values = null
        this.entry = null
      }
      if (status === 409) this.conflict = true
      this.error = this.conflict ? '其他人已更新规则，请重新读取后再修改。'
        : (Object.values(data?.errors || {})[0]?.[0] || error.userMessage || data?.message || '请求失败，请重试')
      this.$nextTick(() => this.$el.querySelector('.failure')?.scrollIntoView({ block: 'nearest' }))
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃未保存的销售与退货规则。', '重新读取', { type: 'warning' }) }
        catch { return }
      }
      this.loading = true
      try {
        const { data } = await getSalesRuleSettings()
        this.apply(data.data)
      } catch (error) {
        this.failed(error)
      } finally { this.loading = false }
    },
    async save() {
      if (!this.canManage || this.busy || this.conflict || !this.dirty) return
      if (this.editingPriority || this.entry?.text) return this.$message.warning('请先确认或取消当前输入')
      const labels = this.values.order_priorities.map(item => item.label.trim().toLowerCase())
      if (labels.includes('') || new Set(labels).size !== labels.length) {
        return this.$message.warning('请完整填写四个不重复的优先级名称')
      }
      if (!this.policy.max_size_mb) return this.$message.warning('请填写单个附件大小上限')
      this.saving = true
      try {
        const { data } = await saveSalesRuleSettings({ values: this.values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('销售与退货规则已保存')
      } catch (error) {
        this.failed(error)
      } finally { this.saving = false }
    }
  }
}
</script>

<style scoped>
.priorities {
  margin-top: 14px;
}
.rule-row {
  display: grid;
  grid-template-columns: 80px minmax(0, 1fr);
  align-items: start;
  gap: 8px;
  margin-top: 12px;
}
.rule-row > span {
  line-height: 28px;
  color: #475569;
  font-weight: 500;
}
.file-limit {
  display: flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}
.file-limit .el-input-number {
  width: 130px;
}
.color-sample {
  display: inline-flex;
  padding: 2px 10px;
  font-size: 12px;
  font-weight: 500;
  line-height: 18px;
  border: 1px solid;
  border-radius: 99px;
}
.color-sample.danger {
  background: #fef2f2;
  border-color: #fecaca;
  color: #b91c1c;
}
.color-sample.warning {
  background: #fffbeb;
  border-color: #fde68a;
  color: #b45309;
}
.color-sample.success {
  background: #eaf7ef;
  border-color: #bbf7d0;
  color: #008b4b;
}
.color-sample.info {
  background: #f1f5f9;
  border-color: #e2e8f0;
  color: #475569;
}
@media (max-width: 780px) {
  .rule-row {
    grid-template-columns: minmax(0, 1fr);
    gap: 4px;
  }
}
</style>
