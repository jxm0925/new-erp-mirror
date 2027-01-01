<template>
  <settings-panel title="库存字典配置" group="仓储与销服"
    description="统一管理库存调整原因、质检分类、库位用途及仓库类型。编码保存后不可修改。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="failure" @reload="reload" @save="save">
    <settings-dictionary v-if="values" v-model="active" :groups="groups" :values="values"
      :removed="removed" :added="added" :can-manage="canManage" :busy="busy"
      @add="add" @remove="toggleRemoval" />
  </settings-panel>
</template>

<script>
import { getInventoryDictSettings, saveInventoryDictSettings } from '@/api/erp/inventory'
import SettingsPanel from './SettingsPanel.vue'
import SettingsDictionary from './SettingsDictionary.vue'

export default {
  name: 'InventoryDictSettings',
  components: { SettingsPanel, SettingsDictionary },
  data: () => ({
    active: 'adjustment_reasons',
    groups: [
      { key: 'adjustment_reasons', name: '库存调整原因', limit: 60, locked: ['stocktaking_difference'] },
      {
        key: 'quality_responsible_parties', name: '质检责任方', limit: 40, uniqueLabel: true,
        hint: '责任方名称不能重复。采购不合格品已使用的名称需要保留，如需更名，请停用后新增。'
      },
      { key: 'quality_issue_categories', name: '质检问题分类', limit: 60 },
      { key: 'location_purposes', name: '库位用途', limit: 30, location: true },
      { key: 'warehouse_types', name: '仓库类型', limit: 40, locked: ['general', 'semi_finished'] }
    ],
    values: null, versions: {}, snapshot: '', added: [], removed: [],
    canManage: false, loading: false, saving: false, conflict: false, failure: ''
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() { return !!this.values && (this.removed.length > 0 || this.snapshot !== JSON.stringify(this.values)) }
  },
  created() { this.reload() },
  methods: {
    apply({ values, versions, can_manage }) {
      this.values = values
      this.versions = versions
      this.canManage = can_manage
      this.snapshot = JSON.stringify(values)
      this.added = []
      this.removed = []
      this.conflict = false
      this.failure = ''
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃尚未保存的库存字典修改。', '重新读取', { type: 'warning' }) }
        catch { return }
      }
      this.loading = true
      try {
        const { data } = await getInventoryDictSettings()
        this.apply(data.data)
      } catch (error) {
        this.failure = error.userMessage || '库存字典读取失败，请重新读取'
        if (error.response?.status === 403) this.canManage = false
      } finally { this.loading = false }
    },
    add(row) {
      this.values[this.active].push(row)
      this.added.push(row)
    },
    toggleRemoval(row) {
      if (this.added.includes(row)) {
        this.added = this.added.filter(item => item !== row)
        this.values[this.active] = this.values[this.active].filter(item => item !== row)
      } else if (this.removed.includes(row)) {
        this.removed = this.removed.filter(item => item !== row)
      } else this.removed.push(row)
    },
    async save() {
      if (this.busy || !this.canManage || this.conflict) return
      if (!this.dirty) return this.$message.info('库存字典未修改')
      const values = {}
      // 服务端拒绝删除时保留原行，用户可直接撤销并改为停用。
      for (const { key, name, limit } of this.groups) {
        const rows = this.values[key].filter(row => !this.removed.includes(row))
        if (!rows.some(row => row.enabled)) return this.$message.warning('至少保留一个启用的' + name)
        if (rows.some(row => row.code.length > limit || !/^[a-z][a-z0-9_]*$/.test(row.code))) {
          return this.$message.warning(name + '编码须以小写字母开头，只能包含小写字母、数字和下划线，最多 ' + limit + ' 位')
        }
        if (new Set(rows.map(row => row.code)).size !== rows.length) return this.$message.warning(name + '编码不能重复')
        if (rows.some(row => !row.label || !Number.isInteger(row.sort_order))) return this.$message.warning('请填全' + name + '名称和排序')
        if (key === 'quality_responsible_parties' && new Set(rows.map(row => row.label.toLowerCase())).size !== rows.length) {
          return this.$message.warning('质检责任方名称不能重复')
        }
        values[key] = rows
      }
      this.saving = true
      try {
        const { data } = await saveInventoryDictSettings({ values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('库存字典已保存')
      } catch (error) {
        this.conflict = error.response?.status === 409
        const messages = error.response?.data?.errors || {}
        const key = Object.keys(messages)[0]?.split('.')[0]
        if (this.groups.some(group => group.key === key)) this.active = key
        this.failure = this.conflict ? '库存字典已由他人修改，请核对当前草稿后重新读取。'
          : Object.values(messages)[0]?.[0] || error.userMessage || '保存结果未确认，请重新读取'
        if (error.response?.status === 403) this.canManage = false
        this.$message.error(this.failure)
      } finally { this.saving = false }
    }
  }
}
</script>
