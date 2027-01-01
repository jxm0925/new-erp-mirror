<template>
  <settings-panel title="售后规则配置" group="仓储与销服"
    description="管理售后单据的字典选项、附件大小与允许上传的文件格式。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="error" @reload="reload" @save="save">
    <template v-if="values">
      <settings-dictionary v-model="active" :groups="groups" :values="values" unique-label
        :removed="removed" :added="added" :can-manage="canManage" :busy="busy"
        @add="add" @remove="toggleRemoval" />
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">售后附件策略</h3>
          <div class="size-limit">
            <span>单个文件上限</span>
            <el-input-number v-model="policy.max_size_mb" size="small" :precision="0"
              :min="1" :max="200" controls-position="right" label="单个文件上限" :disabled="!canManage || busy" />
            <span>MB</span>
          </div>
        </div>
        <div class="formats">
          <span>允许格式</span>
          <settings-chips :value="policy.allowed_extensions" :options="formatOptions" aria-label="允许的附件格式"
            :disabled="!canManage || busy" @input="setExtensions" />
        </div>
      </section>
    </template>
  </settings-panel>
</template>

<script>
import { getAftersalesRuleSettings, saveAftersalesRuleSettings } from '@/api/erp/thirdPartyService'
import SettingsPanel from './SettingsPanel.vue'
import SettingsDictionary from './SettingsDictionary.vue'
import SettingsChips from './SettingsChips.vue'

export default {
  name: 'AftersalesRuleSettings',
  components: { SettingsPanel, SettingsDictionary, SettingsChips },
  data: () => ({
    values: null, versions: {}, groups: [], active: '', extensions: [], snapshot: '',
    added: [], removed: [], canManage: false, conflict: false, loading: false, saving: false, error: ''
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() { return !!this.values && (this.removed.length > 0 || this.snapshot !== JSON.stringify(this.values)) },
    group() { return this.groups.find(item => item.key === this.active) },
    policy() { return this.values.attachment_policy },
    formatOptions() { return this.extensions.map(value => ({ label: value.toUpperCase(), value })) }
  },
  created() { this.reload() },
  methods: {
    add(row) {
      this.values[this.active].push(row)
      this.added.push(row)
    },
    toggleRemoval(row) {
      // 已保存行暂留，服务端发现历史引用后可直接撤销删除并停用。
      if (this.added.includes(row)) {
        this.added = this.added.filter(item => item !== row)
        this.values[this.active] = this.values[this.active].filter(item => item !== row)
      } else if (this.removed.includes(row)) {
        this.removed = this.removed.filter(item => item !== row)
      } else this.removed.push(row)
    },
    setExtensions(list) {
      if (!list.length) return this.$message.warning('至少保留一种附件格式')
      this.policy.allowed_extensions = this.extensions.filter(item => list.includes(item))
    },
    apply({ values, versions, can_manage, safe_extensions, option_groups }) {
      if (option_groups) this.groups = option_groups
      if (!this.group) this.active = this.groups[0].key
      if (safe_extensions) this.extensions = safe_extensions
      this.values = values
      this.versions = versions
      this.canManage = can_manage
      this.snapshot = JSON.stringify(values)
      this.added = []
      this.removed = []
      this.conflict = false
      this.error = ''
    },
    failed(error) {
      const { status, data } = error.response || {}
      if (status === 403) {
        this.canManage = false
        this.values = null
      }
      const [field, messages] = Object.entries(data?.errors || {})[0] || []
      const key = field?.split('.')[0]
      if (this.groups.some(item => item.key === key)) this.active = key
      if (status === 409) this.conflict = true
      this.error = this.conflict ? '其他人已更新规则，请重新读取后再修改。'
        : (messages?.[0] || error.userMessage || data?.message || '请求失败，请重试')
      this.$nextTick(() => this.$el.querySelector('.failure')?.scrollIntoView({ block: 'nearest' }))
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃未保存的售后规则。', '重新读取', { type: 'warning' }) }
        catch { return }
      }
      this.loading = true
      try {
        const { data } = await getAftersalesRuleSettings()
        this.apply(data.data)
      } catch (error) {
        this.failed(error)
      } finally { this.loading = false }
    },
    async save() {
      if (!this.canManage || this.busy || this.conflict || !this.dirty) return
      const size = this.policy.max_size_mb
      if (!Number.isInteger(size) || size < 1 || size > 200) return this.$message.warning('单个附件大小必须是 1 至 200 MB 的整数')
      const values = { attachment_policy: this.policy }
      for (const { key } of this.groups) {
        values[key] = this.values[key].filter(row => !this.removed.includes(row))
      }
      this.saving = true
      try {
        const { data } = await saveAftersalesRuleSettings({ values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('售后规则已保存')
      } catch (error) {
        this.failed(error)
      } finally { this.saving = false }
    }
  }
}
</script>

<style scoped>
.size-limit {
  display: flex;
  align-items: center;
  gap: 8px;
}
.size-limit .el-input-number {
  width: 104px;
}
.formats {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 10px 14px;
  align-items: baseline;
  margin-top: 16px;
}
@media (max-width: 780px) {
  .formats {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
