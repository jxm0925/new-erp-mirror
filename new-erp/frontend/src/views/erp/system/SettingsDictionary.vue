<template>
  <section class="settings-card dictionary">
    <el-tabs class="settings-tabs" :value="value" @input="$emit('input', $event)">
      <el-tab-pane v-for="item in groups" :key="item.key" :name="item.key">
        <span slot="label" class="dict-tab">
          {{ item.name }}<span class="dict-count">{{ values[item.key].length }}</span>
        </span>
      </el-tab-pane>
    </el-tabs>
    <p v-if="group.location" class="location-notice">
      <i class="el-icon-warning-outline" /> 自定义用途为常规非冻结存放区，可用于常规出库。需要待发锁定或返修隔离时，请使用内置的「待发区」「返修区」。
    </p>
    <div class="settings-toolbar dictionary-tools">
      <span class="settings-hint">{{ group.hint || '内置项不可删除，锁定项必须启用。已被引用的自定义项可改为停用。' }}</span>
      <el-button v-if="canManage" size="small" type="primary" icon="el-icon-plus" :disabled="busy"
        @click="openEditor()">新增{{ group.name }}</el-button>
    </div>
    <settings-table :key="group.key" :data="rows" size="small" :row-class-name="rowClass">
      <el-table-column label="编码" min-width="144">
        <template slot-scope="{ row }"><code class="dict-code">{{ row.code }}</code></template>
      </el-table-column>
      <el-table-column label="名称" min-width="94">
        <template slot-scope="{ row }">
          <strong class="dict-name">{{ row.label }}</strong>
        </template>
      </el-table-column>
      <el-table-column label="排序" prop="sort_order" width="70" align="right" />
      <el-table-column label="状态" width="96" align="center">
        <template slot-scope="{ row }">
          <span class="dict-switch" :class="{ enabled: row.enabled }">
            <el-switch v-model="row.enabled" active-color="#008b4b" :aria-label="'启用' + row.label"
              :disabled="!canManage || busy || removed.includes(row) || locked(row) || lastEnabled(row)" />
            {{ row.enabled ? '启用' : '停用' }}
          </span>
        </template>
      </el-table-column>
      <el-table-column v-if="group.location" label="调拨目标" width="90" align="center">
        <template slot-scope="{ row }">
          <span class="transfer" :class="{ allowed: row.allow_transfer_target }">
            {{ row.allow_transfer_target ? '允许调入' : '禁止调入' }}
          </span>
        </template>
      </el-table-column>
      <el-table-column label="来源" width="80" align="center">
        <template slot-scope="{ row }">
          <span v-if="locked(row)"><i class="el-icon-lock" /> 锁定</span>
          <span v-else-if="row.is_system">系统内置</span>
          <span v-else class="custom-source">自定义</span>
        </template>
      </el-table-column>
      <el-table-column v-if="canManage" label="操作" width="96" align="right">
        <template slot-scope="{ row }">
          <div class="settings-actions dict-actions">
            <el-button v-if="removed.includes(row)" type="text" size="small" :disabled="busy"
              @click="$emit('remove', row)">撤销删除</el-button>
            <template v-else>
              <el-button type="text" size="small" :disabled="busy" @click="openEditor(row)">编辑</el-button>
              <el-button v-if="!row.is_system" type="text" size="small" class="row-op-danger"
                :disabled="busy || lastEnabled(row)" @click="$emit('remove', row)">删除</el-button>
            </template>
          </div>
        </template>
      </el-table-column>
    </settings-table>
    <el-dialog :title="(original ? '编辑' : '新增') + group.name" :visible.sync="visible"
      append-to-body width="500px" custom-class="settings-dialog erp-dialog-auto-height" :close-on-click-modal="false"
      @opened="focusEditor">
      <el-form v-if="draft" :model="draft" label-position="top" size="small" :disabled="!canManage || busy"
        @submit.native.prevent>
        <el-form-item label="唯一编码" required>
          <el-input ref="code" v-model.trim="draft.code" :maxlength="group.limit" :readonly="codeReadonly"
            :disabled="codeReadonly" placeholder="小写字母开头，可使用数字和下划线" />
        </el-form-item>
        <el-form-item label="显示名称" required>
          <el-input ref="name" v-model.trim="draft.label" maxlength="40" placeholder="请输入名称" />
        </el-form-item>
        <div class="dict-fields">
          <el-form-item label="排序" required>
            <el-input-number v-model="draft.sort_order" :min="0" :max="2147483647" :precision="0"
              controls-position="right" label="排序" />
          </el-form-item>
          <el-form-item label="启停状态">
            <el-switch v-model="draft.enabled" active-color="#008b4b" active-text="启用此项"
              :disabled="!!original && (locked(original) || lastEnabled(original))" />
          </el-form-item>
        </div>
        <el-form-item v-if="group.location" label="允许作为调拨目标">
          <el-switch v-model="draft.allow_transfer_target" active-color="#008b4b" :disabled="draft.is_system"
            aria-label="允许作为调拨目标" />
        </el-form-item>
      </el-form>
      <div slot="footer">
        <el-button size="small" @click="visible = false">取消</el-button>
        <el-button size="small" type="primary" :disabled="!canManage || busy" @click="confirm">确定</el-button>
      </div>
    </el-dialog>
  </section>
</template>

<script>
import SettingsTable from './SettingsTable.vue'

export default {
  name: 'SettingsDictionary',
  components: { SettingsTable },
  props: {
    value: { type: String, required: true },
    groups: { type: Array, required: true },
    values: { type: Object, required: true },
    removed: { type: Array, required: true },
    added: { type: Array, default: () => [] },
    canManage: Boolean,
    busy: Boolean,
    editableCustomCode: Boolean,
    uniqueLabel: Boolean
  },
  data: () => ({
    visible: false, draft: null, original: null
  }),
  computed: {
    group() { return this.groups.find(item => item.key === this.value) },
    rows() { return this.values[this.value] },
    enabledCount() { return this.rows.filter(row => row.enabled && !this.removed.includes(row)).length },
    codeReadonly() {
      return !!this.original && (this.original.is_system || (!this.editableCustomCode && !this.added.includes(this.original)))
    }
  },
  deactivated() { this.visible = false },
  methods: {
    rowClass({ row }) { return this.removed.includes(row) ? 'dict-removed' : '' },
    locked(row) { return row.is_system && !!(this.group.location || this.group.locked?.includes(row.code)) },
    lastEnabled(row) { return row.enabled && this.enabledCount === 1 },
    openEditor(row = null) {
      if (!this.canManage || this.busy || this.removed.includes(row)) return
      this.original = row
      // 编辑副本只在确定时合入整组草稿，取消不影响版本快照和待删除行的对象引用。
      if (row) this.draft = { ...row }
      else {
        const last = Math.max(0, ...this.rows.map(item => item.sort_order || 0))
        this.draft = {
          code: '', label: '', enabled: true, is_system: false, sort_order: Math.min(2147483647, last + 10),
          ...(this.group.location ? { is_blocking: false, allow_transfer_target: false } : {})
        }
      }
      this.visible = true
    },
    focusEditor() { this.$refs[this.codeReadonly ? 'name' : 'code']?.focus() },
    confirm() {
      if (!this.canManage || this.busy || !this.visible) return
      const { code, label, sort_order } = this.draft
      const { name, limit } = this.group
      if (code.length > limit || !/^[a-z][a-z0-9_]*$/.test(code)) {
        return this.$message.warning(name + '编码须以小写字母开头，只能包含小写字母、数字和下划线，最多 ' + limit + ' 位')
      }
      if (!label || !Number.isInteger(sort_order)) return this.$message.warning('请填全' + name + '名称和排序')
      const others = this.rows.filter(row => row !== this.original && !this.removed.includes(row))
      if (others.some(row => row.code === code)) return this.$message.warning(name + '编码不能重复')
      if ((this.uniqueLabel || this.group.uniqueLabel) && others.some(row => row.label.toLowerCase() === label.toLowerCase())) {
        return this.$message.warning(name + '名称不能重复')
      }
      if (this.original) Object.assign(this.original, this.draft)
      else this.$emit('add', this.draft)
      this.visible = false
    }
  }
}
</script>

<style scoped>
.dict-tab {
  display: inline-flex;
  align-items: center;
  height: 100%;
}
.dictionary ::v-deep .is-active .dict-tab {
  box-shadow: inset 0 -2px #008b4b;
}
.dictionary .dict-count {
  display: inline-block;
  margin-left: 5px;
  padding: 0 6px;
  border-radius: 10px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 11px;
  line-height: 18px;
}
.dictionary ::v-deep .is-active .dict-count {
  background: #eaf7ef;
  color: #008b4b;
}
.dictionary-tools {
  margin: 0 0 12px;
}
.dictionary-tools .settings-hint {
  flex: 1 1 220px;
  text-wrap: pretty;
}
.dictionary-tools .el-button {
  flex: none;
}
.location-notice {
  padding: 10px 12px;
  color: #92400e;
  border: 1px solid #fde68a;
  background: #fffbeb;
  border-radius: 8px;
  font-size: 12px;
}
.dict-code {
  padding: 2px 6px;
  color: #334155;
  background: #f1f5f9;
  border-radius: 4px;
  font: 12px/1.6 Consolas, monospace;
  overflow-wrap: anywhere;
}
.dict-name {
  color: #0f172a;
  font-weight: 500;
  overflow-wrap: anywhere;
}
.dict-switch {
  display: inline-flex;
  white-space: nowrap;
  gap: 6px;
  align-items: center;
  color: #64748b;
  font-size: 12px;
}
.dict-switch.enabled, .custom-source {
  color: #008b4b;
}
.transfer {
  display: inline-block;
  padding: 1px 8px;
  border-radius: 12px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 12px;
  white-space: nowrap;
}
.transfer.allowed {
  background: #eaf7ef;
  color: #00763f;
}
.dict-actions {
  justify-content: flex-end;
}
@container settings-table (max-width: 671px) {
  .dictionary .settings-table-wrap .dict-actions {
    justify-content: flex-start;
  }
}
.dictionary ::v-deep .el-table .dict-removed > td.el-table__cell {
  background-color: #fef2f2;
}
.dictionary ::v-deep .dict-removed > td:not(:last-child) .cell {
  text-decoration: line-through;
  text-decoration-color: #dc3d43;
  opacity: .7;
}
.dict-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 20px;
}
.dict-fields .el-input-number {
  width: 100%;
}
.settings-dialog .dict-fields .el-form-item {
  margin-bottom: 16px;
}
@media (max-width: 780px) {
  .dict-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
