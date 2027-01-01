<template>
  <settings-panel title="CRM 业务规则配置" group="仓储与销服"
    description="设置线索超期时间、驾驶舱工作日历、客户画像和跟进选项。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="error" @reload="reload" @save="save">
    <template v-if="values">
      <section class="settings-card">
        <h3 class="settings-section">线索与经营驾驶舱</h3>
        <div class="rule-row">
          <span>线索超期时间</span>
          <div class="hours">
            <el-input-number v-model="values.lead_overdue_hours" :min="1" :max="720" :precision="0"
              size="small" :disabled="busy || !canManage" label="线索超期时间" />
            <span>小时</span>
          </div>
        </div>
        <div v-for="group in switches" :key="group.key" class="rule-row">
          <span>{{ group.name }}</span>
          <settings-chips :value="values[group.key]" :options="group.options" :aria-label="group.name"
            :disabled="busy || !canManage" @input="setChoices(group.key, $event)" />
        </div>
      </section>
      <section v-for="section in sections" :key="section.title" class="settings-card">
        <h3 class="settings-section">{{ section.title }}</h3>
        <div v-for="field in section.fields" :key="field.key" class="rule-row">
          <span>{{ field.name }}</span>
          <settings-terms v-model="wordGroup(field)[field.key]" :field="field.key" :label="field.name"
            :maxlength="field.max" :optional="field.extra" :limit="500" :entry.sync="entry"
            :disabled="busy || !canManage" />
        </div>
      </section>
    </template>
  </settings-panel>
</template>

<script>
import SettingsPanel from './SettingsPanel.vue'
import SettingsChips from './SettingsChips.vue'
import SettingsTerms from './SettingsTerms.vue'
import { getCrmRuleSettings, saveCrmRuleSettings } from '@/api/erp/thirdPartyService'

const switches = [
  { key: 'cockpit_rest_weekdays', name: '每周休息日',
    options: ['一', '二', '三', '四', '五', '六', '日'].map((day, i) => ({ label: '周' + day, value: (i + 1) % 7 })) },
  { key: 'cockpit_action_slots', name: '重点动作优先级',
    options: Array.from({ length: 10 }, (_, i) => ({ label: 'P' + (i + 1), value: 'P' + (i + 1) })) }
]
const sections = [
  { title: '客户画像', fields: [
    { key: 'customer_grades', name: '客户等级', max: 40 },
    { key: 'customer_industries', name: '客户行业', max: 80 },
    { key: 'purchasing_powers', name: '采购力', max: 40 }
  ] },
  { title: '跟进记录', fields: [
    { key: 'followup_actions', name: '跟进动作', max: 80 },
    { key: 'followup_blockers', name: '跟进卡点', max: 160 }
  ] },
  { title: '扩展行业词库', fields: [
    { key: 'products', name: '产品词', max: 80, extra: true },
    { key: 'scenes', name: '场景词', max: 80, extra: true },
    { key: 'public_terms', name: '通用行业词', max: 80, extra: true }
  ] }
]

export default {
  name: 'CrmRuleSettings',
  components: { SettingsPanel, SettingsChips, SettingsTerms },
  data: () => ({
    sections, switches, values: null, versions: {}, canManage: false, snapshot: '',
    loading: false, saving: false, conflict: false, error: '', entry: null
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() { return !!this.values && (!!this.entry?.text || this.snapshot !== JSON.stringify(this.values)) }
  },
  created() { this.reload() },
  methods: {
    wordGroup(field) {
      return field.extra ? this.values.industry_terms : this.values
    },
    setChoices(key, list) {
      if (!this.canManage || this.busy) return
      const days = key === 'cockpit_rest_weekdays'
      if (days && list.length > 6) return this.$message.warning('每周至少保留一个工作日')
      if (!days && !list.length) return this.$message.warning('请至少保留一个重点动作优先级')
      this.values[key] = list.slice().sort((a, b) => days ? a - b : Number(a.slice(1)) - Number(b.slice(1)))
    },
    apply({ values, versions, can_manage }) {
      this.values = values
      this.versions = versions
      this.canManage = can_manage
      this.snapshot = JSON.stringify(values)
      this.error = ''
      this.conflict = false
      this.entry = null
    },
    failed(error) {
      const status = error.response?.status
      if (status === 403) {
        this.canManage = false
        this.values = null
        this.entry = null
      }
      if (status === 409) this.conflict = true
      this.error = this.conflict ? '其他人已更新规则。请重新读取后再修改。'
        : (error.userMessage || error.response?.data?.message || '请求失败，请重试')
      this.$nextTick(() => this.$el.querySelector('.failure')?.scrollIntoView({ block: 'nearest' }))
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃尚未保存的 CRM 业务规则。', '重新读取', { type: 'warning' }) }
        catch { return }
      }
      this.loading = true
      try {
        const { data } = await getCrmRuleSettings()
        this.apply(data.data)
      } catch (error) {
        this.failed(error)
      } finally { this.loading = false }
    },
    async save() {
      if (!this.canManage || this.busy || this.conflict || !this.dirty) return
      if (this.entry?.text) return this.$message.warning('请先确认或取消当前输入')
      if (!this.values.lead_overdue_hours) return this.$message.warning('请填写线索超期时间')
      this.saving = true
      try {
        const { data } = await saveCrmRuleSettings({ values: this.values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('CRM 业务规则已保存')
      } catch (error) {
        this.failed(error)
      } finally { this.saving = false }
    }
  }
}
</script>

<style scoped>
.rule-row {
  display: grid;
  grid-template-columns: 120px minmax(0, 1fr);
  gap: 8px;
  margin-top: 12px;
  align-items: start;
}
.rule-row > span {
  color: #475569;
  line-height: 28px;
  font-weight: 500;
}
.hours {
  display: flex;
  align-items: center;
  gap: 8px;
}
@media (max-width: 780px) {
  .rule-row {
    grid-template-columns: minmax(0, 1fr);
    gap: 4px;
  }
}
</style>
