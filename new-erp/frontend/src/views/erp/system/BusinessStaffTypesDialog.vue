<template>
  <el-dialog
    class="staff-types"
    custom-class="system-management-dialog"
    :title="draft ? (original ? '编辑岗位类型' : '新增岗位类型') : '管理岗位类型'"
    :visible="true"
    append-to-body
    :close-on-click-modal="false"
    :close-on-press-escape="!saving"
    :show-close="!saving"
    @close="$emit('close')"
  >
    <el-form v-if="draft" ref="editor" :model="draft" :rules="rules" size="small" label-position="top" class="form-grid" :disabled="saving">
      <el-form-item label="显示名称" prop="name">
        <el-input v-model.trim="draft.name" maxlength="40" placeholder="填写岗位名称" />
      </el-form-item>
      <el-form-item label="岗位编码" prop="code">
        <el-input v-model.trim="draft.code" :disabled="draft.is_system" maxlength="40" placeholder="小写字母开头，可含数字和下划线" />
      </el-form-item>
      <el-form-item label="图标" prop="icon">
        <el-select v-model="draft.icon" filterable default-first-option placeholder="选择岗位图标">
          <i slot="prefix" :class="draft.icon" />
          <el-option v-for="icon in icons" :key="icon" :value="icon">
            <i :class="icon" /> {{ icon }}
          </el-option>
        </el-select>
      </el-form-item>
      <el-form-item label="显示顺序" prop="sort_order">
        <el-input-number v-model="draft.sort_order" :min="0" :max="99999" :precision="0" controls-position="right" />
      </el-form-item>
      <el-form-item label="岗位说明" class="full-width">
        <el-input v-model.trim="draft.description" type="textarea" :rows="2" maxlength="200" show-word-limit />
      </el-form-item>
      <div v-if="draft.is_system" class="full-width locked"><i class="el-icon-lock" /> 系统岗位的编码和启用状态已锁定</div>
      <el-form-item v-else label="启用状态" class="full-width">
        <el-switch v-model="draft.enabled" active-color="#008b4b" :active-text="draft.enabled ? '启用' : '停用'" />
      </el-form-item>
    </el-form>
    <div v-else v-loading="loading || saving" class="type-list">
      <div class="type-tools">
        <span>系统岗位可修改名称、图标、顺序和说明。</span>
        <el-button size="small" type="success" icon="el-icon-plus" :disabled="!versions" @click="edit()">新增岗位类型</el-button>
      </div>
      <div class="type-row type-head"><span>岗位名称 / 编码</span><span>说明</span><span>顺序</span><span>状态</span><span>操作</span></div>
      <div v-for="item in pageRows" :key="item.code" class="type-row">
        <div class="type-identity">
          <i :class="item.icon" />
          <div><strong>{{ item.name }}</strong><small>{{ item.code }}</small></div>
        </div>
        <span>{{ item.description || '—' }}</span>
        <span>{{ item.sort_order }}</span>
        <span v-if="item.is_system" class="locked"><i class="el-icon-lock" /> 系统岗位</span>
        <span v-else :class="{ enabled: item.enabled }">{{ item.enabled ? '启用' : '停用' }}</span>
        <div class="row-actions">
          <el-button size="mini" type="text" @click="edit(item)">编辑</el-button>
          <template v-if="!item.is_system">
            <el-button size="mini" type="text" :class="{ danger: item.enabled }" @click="toggle(item)">{{ item.enabled ? '停用' : '启用' }}</el-button>
            <el-button size="mini" type="text" class="danger" @click="remove(item)">删除</el-button>
          </template>
        </div>
      </div>
      <el-pagination v-if="types.length > 10" background small layout="total, prev, pager, next" :page-size="10" :total="types.length" :current-page.sync="page" />
    </div>
    <div slot="footer">
      <template v-if="draft">
        <el-button size="small" :disabled="saving" @click="draft = null">取消</el-button>
        <el-button size="small" type="success" :loading="saving" @click="submit">保存</el-button>
      </template>
      <el-button v-else size="small" :disabled="saving" @click="$emit('close')">关闭</el-button>
    </div>
  </el-dialog>
</template>

<script>
import { getBusinessStaffTypes, saveBusinessStaffTypes } from '@/api/erp/rbac'

export default {
  name: 'BusinessStaffTypesDialog',
  data: () => ({
    page: 1,
    loading: false,
    saving: false,
    versions: null,
    types: [],
    draft: null,
    original: null,
    rules: {
      name: [{ required: true, message: '请填写岗位名称', trigger: 'blur' }],
      code: [
        { required: true, message: '请填写岗位编码', trigger: 'blur' },
        { pattern: /^[a-z][a-z0-9_]{1,39}$/, message: '限 2–40 位小写字母、数字或下划线，以字母开头', trigger: 'blur' }
      ],
      sort_order: [{ required: true, type: 'number', message: '请填写顺序', trigger: 'blur' }]
    }
  }),
  computed: {
    pageRows() {
      return this.types.slice((this.page - 1) * 10, this.page * 10)
    },
    icons() {
      return [...new Set([...this.types.map(type => type.icon), 'el-icon-user', 'el-icon-truck', 'el-icon-service', 'el-icon-setting', 'el-icon-office-building', 'el-icon-suitcase'])]
    }
  },
  async created() {
    this.loading = true
    try {
      const { data } = await getBusinessStaffTypes()
      this.applySettings(data.data)
    } catch (error) {
      this.$message.error(error.userMessage || '无法读取岗位类型')
      this.$emit('close')
    } finally {
      this.loading = false
    }
  },
  methods: {
    applySettings(settings) {
      this.versions = settings.versions
      this.types = settings.values.business_staff_types.slice().sort((a, b) => a.sort_order - b.sort_order)
      this.page = Math.min(this.page, Math.max(1, Math.ceil(this.types.length / 10)))
    },
    edit(item) {
      this.original = item
      this.draft = item ? { ...item } : {
        code: '', name: '', description: '', icon: 'el-icon-user', enabled: true, is_system: false,
        sort_order: Math.min(99999, (this.types[this.types.length - 1]?.sort_order || 0) + 10)
      }
    },
    submit() {
      this.$refs.editor.validate(valid => {
        if (!valid) return
        if (this.types.some(type => type !== this.original && type.code === this.draft.code)) {
          this.$message.error('岗位编码不能重复')
          return
        }
        const types = this.original
          ? this.types.map(item => item === this.original ? this.draft : item)
          : [...this.types, this.draft]
        this.persist(types, this.draft.code)
      })
    },
    async toggle(item) {
      if (item.enabled && !await this.$confirm('停用后，该岗位的人员将暂停参与业务选人，现有档案保留。', '停用' + item.name, { type: 'warning' }).catch(() => false)) return
      this.persist(this.types.map(row => row === item ? { ...row, enabled: !row.enabled } : row))
    },
    async remove(item) {
      if (!await this.$confirm('确定删除“' + item.name + '”吗？已有业务员档案的岗位只能停用。', '删除岗位类型', { type: 'warning' }).catch(() => false)) return
      this.persist(this.types.filter(row => row !== item))
    },
    async persist(types, focusCode) {
      if (this.saving) return
      this.saving = true
      try {
        const { data } = await saveBusinessStaffTypes({ versions: this.versions, values: { business_staff_types: types } })
        this.applySettings(data.data)
        if (focusCode) this.page = Math.floor(this.types.findIndex(type => type.code === focusCode) / 10) + 1
        this.draft = null
        this.$message.success('岗位类型已保存')
        this.$emit('changed')
      } catch (error) {
        this.$message.error(error.userMessage || '保存岗位类型失败')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.staff-types ::v-deep .system-management-dialog {
  width: min(900px, calc(100vw - 48px)) !important;
}
.type-list {
  min-height: 150px;
}
.type-tools {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 12px;
  color: #64748b;
  font-size: 13px;
}
.type-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 48px 80px 120px;
  align-items: center;
  gap: 12px;
  padding: 9px 12px;
  border-bottom: 1px solid #f1f5f9;
  color: #475569;
  font-size: 13px;
  line-height: 1.5;
}
.type-row > *,
.type-identity > div {
  min-width: 0;
  overflow-wrap: anywhere;
}
.type-head {
  background: #f8fafc;
  font-weight: 600;
}
.type-identity {
  display: flex;
  align-items: center;
  gap: 10px;
  color: #1e293b;
}
.type-identity > i {
  display: grid;
  place-items: center;
  flex: 0 0 32px;
  height: 32px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  font-size: 17px;
}
.type-identity small {
  display: block;
  font-size: 12px;
  color: #64748b;
}
.enabled {
  color: #008b4b;
}
.locked {
  color: #64748b;
}
.row-actions {
  display: flex;
  gap: 12px;
}
.row-actions .el-button {
  margin: 0;
}
.row-actions .el-button.danger {
  color: #dc2626;
}
.el-pagination {
  margin-top: 12px;
  text-align: right;
  white-space: normal;
}
@media (max-width: 780px) {
  .type-row {
    grid-template-columns: minmax(0, 1fr) 44px 76px;
    gap: 6px;
  }
  .type-row > :nth-child(2) {
    grid-area: 2 / 1 / 3 / -1;
  }
  .type-row > :last-child {
    grid-column: 1 / -1;
  }
  .type-head > :nth-child(2),
  .type-head > :last-child {
    display: none;
  }
}
</style>
