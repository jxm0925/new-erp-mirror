<template>
  <settings-panel title="SSO 映射配置" group="基础与登录" description="按登录组名分配角色，本地托管账号沿用原有授权。"
    :can-manage="canManage" readonly-text="仅超级管理员可修改" :dirty="dirty" :error="error"
    :loading="loading" :saving="saving" :conflict="conflict" @reload="reload" @save="save">
    <template v-if="form">
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">登录组与角色映射</h3>
          <el-button v-if="canManage" size="small" icon="el-icon-plus" :disabled="busy" @click="openRule()">新增映射</el-button>
        </div>
        <p class="settings-hint">从上到下匹配，首条命中的规则生效。历史管理员组固定为精确匹配。</p>
        <settings-table :data="form.rules" size="small">
          <el-table-column type="index" label="优先级" width="68" align="center" />
          <el-table-column prop="group_name" label="组名" min-width="128" />
          <el-table-column label="匹配方式" width="102">
            <template slot-scope="{ row }">
              <span class="settings-pill" :class="{ partial: row.match === 'contains' }">
                {{ row.match === 'exact' ? '精确匹配' : '包含' }}
              </span>
            </template>
          </el-table-column>
          <el-table-column label="对应角色" min-width="120">
            <template slot-scope="{ row }">{{ roleNames[row.role_code] || row.role_code }}</template>
          </el-table-column>
          <el-table-column label="操作" :width="canManage ? 184 : 96" align="right">
            <template slot-scope="{ $index }">
              <span v-if="$index === 0" class="locked"><i class="el-icon-lock" /> 已锁定</span>
              <div v-else-if="canManage" class="settings-actions sso-actions">
                <el-button type="text" size="small" :disabled="busy || $index === 1" @click="move($index, -1)">上移</el-button>
                <el-button type="text" size="small" :disabled="busy || $index === form.rules.length - 1" @click="move($index, 1)">下移</el-button>
                <el-button type="text" size="small" :disabled="busy" @click="openRule($index)">编辑</el-button>
                <el-button type="text" size="small" class="row-op-danger" :disabled="busy" @click="form.rules.splice($index, 1)">删除</el-button>
              </div>
              <span v-else class="settings-hint">只读</span>
            </template>
          </el-table-column>
        </settings-table>
      </section>
      <section class="settings-card">
        <h3 class="settings-section">未匹配组名时的角色</h3>
        <p class="settings-hint">依次判断部门负责人、销售员身份，其余账号使用默认角色。</p>
        <el-form class="fallbacks" label-position="top" size="small" :disabled="!canManage || busy" @submit.native.prevent>
          <el-form-item v-for="field in fallbackFields" :key="field.key" :label="field.name">
            <el-select v-model="form[field.key]" filterable>
              <el-option v-for="role in fallbackRoles" :key="role.code" :value="role.code" :label="role.name" />
            </el-select>
          </el-form-item>
        </el-form>
      </section>
    </template>
    <el-dialog :visible.sync="editorOpen" :title="editIndex < 0 ? '新增映射' : '编辑映射'" width="500px"
      append-to-body custom-class="settings-dialog" :close-on-click-modal="false">
      <el-form v-if="draft" label-position="top" size="small" :disabled="!canManage || busy" @submit.native.prevent="confirmRule">
        <el-form-item label="组名" required>
          <el-input v-model.trim="draft.group_name" maxlength="120" placeholder="请输入登录组名" />
        </el-form-item>
        <el-form-item label="匹配方式" required>
          <el-select v-model="draft.match" :disabled="draft.role_code === 'admin'">
            <el-option value="exact" label="精确匹配" />
            <el-option value="contains" label="包含" />
          </el-select>
        </el-form-item>
        <el-form-item label="对应角色" required>
          <el-select v-model="draft.role_code" filterable placeholder="请选择对应角色" @change="role => onRoleChange(draft, role)">
            <el-option v-for="role in roles" :key="role.code" :value="role.code" :label="role.name" :disabled="role.code === 'admin'" />
          </el-select>
        </el-form-item>
      </el-form>
      <div slot="footer">
        <el-button size="small" @click="editorOpen = false">取消</el-button>
        <el-button size="small" type="primary" :disabled="!canManage || busy" @click="confirmRule">确定</el-button>
      </div>
    </el-dialog>
  </settings-panel>
</template>

<script>
import { readSsoMapping, saveSsoMapping } from '@/api/erp/thirdPartyService'
import SettingsPanel from './SettingsPanel.vue'
import SettingsTable from './SettingsTable.vue'

export default {
  name: 'SsoMappingSettings',
  components: { SettingsPanel, SettingsTable },
  data: () => ({
    loading: false, saving: false, error: '', conflict: false,
    canManage: false, form: null, roles: [], versions: {}, original: '',
    editorOpen: false, editIndex: -1, draft: null,
    fallbackFields: [
      { key: 'principal_role', name: '部门负责人' },
      { key: 'sales_role', name: '销售员' },
      { key: 'default_role', name: '默认角色' }
    ]
  }),
  computed: {
    busy() { return this.loading || this.saving },
    roleNames() { return Object.fromEntries(this.roles.map(role => [role.code, role.name])) },
    fallbackRoles() { return this.roles.filter(role => role.code !== 'admin') },
    dirty() { return !!this.form && JSON.stringify(this.form) !== this.original }
  },
  created() { this.reload() },
  deactivated() { this.editorOpen = false },
  methods: {
    apply(data) {
      this.form = data.values.sso_role_mapping
      this.versions = data.versions
      this.original = JSON.stringify(this.form)
      this.canManage = data.can_manage && !!this.versions.sso_role_mapping
      if (data.roles) this.roles = data.roles
      this.conflict = false
      this.error = ''
      this.editorOpen = false
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取会放弃未保存的映射，是否继续？', '重新读取', { type: 'warning' }) } catch { return }
      }
      this.loading = true
      try {
        const { data } = await readSsoMapping()
        this.apply(data.data)
      } catch (error) {
        this.error = error.userMessage || '读取映射失败，请重新读取'
        this.canManage = false
      } finally {
        this.loading = false
      }
    },
    openRule(index = -1) {
      if (!this.canManage || this.busy || index === 0) return
      this.editIndex = index
      this.draft = index < 0 ? { group_name: '', match: 'exact', role_code: '' } : { ...this.form.rules[index] }
      this.editorOpen = true
    },
    confirmRule() {
      if (!this.canManage || this.busy || !this.editorOpen || this.editIndex === 0) return
      const { rules } = this.form
      const { group_name, role_code } = this.draft
      if (!group_name || !role_code) return this.$message.warning('请填写组名并选择对应角色')
      if (rules.some((row, i) => i !== this.editIndex && row.group_name.toLowerCase() === group_name.toLowerCase())) {
        return this.$message.warning('登录组名不能重复')
      }
      // 已有的管理员映射保留精确匹配，新增和改选角色均不可授予管理员。
      if (role_code === 'admin' && rules[this.editIndex]?.role_code !== 'admin') return this.$message.warning('不可选择管理员角色')
      this.onRoleChange(this.draft, role_code)
      if (this.editIndex < 0) rules.push(this.draft)
      else rules.splice(this.editIndex, 1, this.draft)
      this.editorOpen = false
    },
    move(index, delta) {
      const rules = this.form.rules
      if (!this.canManage || this.busy || index < 1 || index + delta < 1 || index + delta >= rules.length) return
      rules.splice(index + delta, 0, ...rules.splice(index, 1))
    },
    onRoleChange(rule, role) {
      if (role === 'admin') rule.match = 'exact'
    },
    async save() {
      if (!this.canManage || this.busy || this.conflict || this.editorOpen) return
      if (!this.dirty) return this.$message.info('映射配置未修改')
      if (this.form.rules.some(rule => !rule.group_name || !rule.role_code)) {
        return this.$message.warning('请填写每条映射的组名与角色')
      }
      this.saving = true
      try {
        const { data } = await saveSsoMapping({ values: { sso_role_mapping: this.form }, versions: this.versions })
        this.apply(data.data)
        this.$message.success('SSO 映射配置已保存')
      } catch (error) {
        this.conflict = error.response?.status === 409
        if (error.response?.status === 403) this.canManage = false
        this.error = this.conflict ? '配置已由他人修改，请核对草稿后重新读取。' : error.userMessage || '保存失败，请重新读取后核对'
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.settings-card > .settings-hint {
  margin: 6px 0 12px;
}
.locked {
  color: #64748b;
  white-space: nowrap;
}
.sso-actions {
  justify-content: flex-end;
}
.settings-pill.partial {
  background: #f8fafc;
  color: #475569;
  border-color: #e2e8f0;
}
.fallbacks {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
}
.fallbacks .el-form-item {
  min-width: 0;
  margin: 0;
}
.el-select {
  width: 100%;
}
@container settings-table (max-width: 671px) {
  .settings-panel .settings-table-wrap .sso-actions {
    justify-content: flex-start;
  }
}
@media (max-width: 780px) {
  .fallbacks {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
