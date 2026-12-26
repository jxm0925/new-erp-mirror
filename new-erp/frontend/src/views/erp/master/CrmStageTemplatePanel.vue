<template>
  <div class="stage-template-panel">
    <el-empty v-if="!canRead" description="暂无查看权限" />
    <template v-else>
      <crm-settings-toolbar v-model="query" :company-admin="companyAdmin" :departments="departmentOptions"
        placeholder="模板名称 / 编码" @search="search" @reset="reset" />
      <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
      <el-table :key="narrow ? 'narrow' : 'wide'" ref="table" v-loading="loading" :data="rows" size="small" row-key="id" class="template-table">
        <el-table-column prop="name" :label="narrow ? '名称 / 编码' : '模板名称'" :min-width="narrow ? 124 : 135">
          <template slot-scope="{ row }">
            <strong>{{ row.name }}</strong>
            <div v-if="narrow" class="template-muted">{{ row.code }}</div>
          </template>
        </el-table-column>
        <el-table-column v-if="!narrow" key="code" prop="code" label="模板编码" min-width="105" />
        <el-table-column key="departments" label="归属范围" :min-width="narrow ? 105 : 145">
          <template slot-scope="{ row }">
            <div class="template-capsules">
              <el-tag v-if="row.scope_level === 'company'" type="success" size="mini">公司级</el-tag>
              <el-tag v-for="id in row.department_legacy_ids" :key="id" type="info" size="mini">{{ departmentName(id) }}</el-tag>
            </div>
          </template>
        </el-table-column>
        <el-table-column key="stages" label="阶段预览" :min-width="narrow ? 180 : 280"><template slot-scope="{ row }"><div class="stage-preview"><template v-for="(stage, index) in sortedStages(row)"><i v-if="index" :key="stage.key + '-arrow'" class="el-icon-arrow-right" /><span :key="stage.key" class="stage-preview-item">{{ stage.label }}</span></template></div></template></el-table-column>
        <el-table-column v-if="!narrow" key="default" label="默认" width="70" align="center"><template slot-scope="{ row }"><el-tag v-if="row.is_default" type="success" size="mini">默认</el-tag><span v-else class="template-muted">—</span></template></el-table-column>
        <el-table-column key="status" label="状态" width="80" align="center">
          <template slot-scope="{ row }">
            <div v-if="narrow && row.is_default"><el-tag type="success" size="mini">默认</el-tag></div>
            <el-tag :type="row.status === 'enabled' ? 'success' : 'info'" size="mini">{{ row.status === 'enabled' ? '启用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column key="actions" label="操作" width="188" align="center">
          <template slot-scope="{ row }">
            <span v-if="!canEditScoped(row) && !canDeleteScoped(row)" class="template-muted">{{ readOnlyReason(row) }}</span>
            <div v-else class="template-row-actions">
              <el-button v-if="canEditScoped(row)" type="text" size="mini" icon="el-icon-edit" @click="openEdit(row)">编辑</el-button>
              <el-button v-if="canEditScoped(row) && !row.is_default && !row.is_legacy_multi_department"
                type="text" size="mini" :class="{ 'danger-link': row.status === 'enabled' }" :disabled="toggling === row.id"
                :icon="row.status === 'enabled' ? 'el-icon-video-pause' : 'el-icon-video-play'" @click="toggle(row)">
                {{ row.status === 'enabled' ? '停用' : '启用' }}
              </el-button>
              <el-button v-if="canDeleteScoped(row)" type="text" size="mini" class="danger-link" icon="el-icon-delete"
                :disabled="toggling === row.id" @click="remove(row)">删除</el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
      <footer v-if="total !== null" class="template-pager"><el-pagination background layout="total, sizes, prev, pager, next, jumper" :pager-count="narrow ? 5 : 7" :total="total" :current-page.sync="query.page" :page-size.sync="query.per_page" :page-sizes="[10, 20, 50]" @size-change="search" @current-change="load" /></footer>
    </template>
    <el-dialog class="crm-dialog stage-template-dialog" :title="form.id ? '编辑销售推进模板' : '新增销售推进模板'" :visible.sync="visible" width="1100px" append-to-body :close-on-click-modal="false" :before-close="close">
      <el-form label-width="94px" size="small" :disabled="saving">
        <div class="crm-form-grid">
          <el-form-item label="模板名称" required><el-input v-model.trim="form.name" maxlength="100" /></el-form-item>
          <el-form-item label="模板编码" required><el-input v-model.trim="form.code" maxlength="40" /></el-form-item>
          <el-form-item v-if="visible" label="归属范围" class="crm-span-all" required>
            <archive-department-picker ref="departmentPicker" v-model="form.department_legacy_ids"
              :company-admin="companyAdmin" :departments="departmentOptions" :disabled="saving" />
          </el-form-item>
          <el-form-item v-if="companyAdmin" label="默认模板"><el-switch v-model="form.is_default" active-color="#008b4b" :disabled="wasDefault" /></el-form-item>
          <el-form-item label="状态"><el-radio-group v-model="form.status"><el-radio label="enabled">启用</el-radio><el-radio label="disabled" :disabled="form.is_default">停用</el-radio></el-radio-group></el-form-item>
          <el-form-item label="排序"><el-input-number v-model="form.sort_order" :min="0" :max="999999" :precision="0" controls-position="right" /></el-form-item>
          <el-form-item label="备注"><el-input v-model.trim="form.remark" maxlength="500" /></el-form-item>
        </div>
        <div class="template-section-head"><h3 class="crm-section-title">推进阶段</h3><el-button size="mini" type="success" icon="el-icon-plus" @click="addStage">新增阶段</el-button></div>
        <el-table :data="form.stages" size="small" class="template-editor-table" row-key="_rowKey">
          <el-table-column label="顺序" width="52" align="center"><template slot-scope="{ $index }">{{ $index + 1 }}</template></el-table-column>
          <el-table-column label="阶段名称" min-width="136"><template slot-scope="{ row }"><el-input v-model.trim="row.label" maxlength="80" placeholder="阶段名称" /></template></el-table-column>
          <el-table-column label="阶段标识" min-width="148"><template slot-scope="{ row }"><el-input v-model.trim="row.key" :maxlength="row.scope === 'opportunity' ? 30 : 80" placeholder="字母、数字和下划线" /></template></el-table-column>
          <el-table-column label="所属范围" width="94"><template slot-scope="{ row }"><el-select v-model="row.scope" popper-class="crm-select-popper"><el-option v-for="(label, value) in scopes" :key="value" :value="value" :label="label" /></el-select></template></el-table-column>
          <el-table-column label="默认成交概率" min-width="152"><template slot-scope="{ row }"><el-input v-model.trim="row.probability" maxlength="80" placeholder="50%｜方案匹配中" /></template></el-table-column>
          <el-table-column label="底层里程碑" width="120"><template slot-scope="{ row }"><el-select v-model="row.milestone" popper-class="crm-select-popper"><el-option v-for="(label, value) in milestones" :key="value" :value="value" :label="label" /></el-select></template></el-table-column>
          <el-table-column label="操作" width="106" align="center">
            <template slot-scope="{ $index }">
              <div class="stage-row-actions">
                <el-button type="text" icon="el-icon-top" :disabled="$index === 0" title="上移" aria-label="上移阶段" @click="moveStage($index, -1)" />
                <el-button type="text" icon="el-icon-bottom" :disabled="$index === form.stages.length - 1" title="下移" aria-label="下移阶段" @click="moveStage($index, 1)" />
                <el-button type="text" class="danger-link" icon="el-icon-delete" title="删除" aria-label="删除阶段" @click="removeStage($index)" />
              </div>
            </template>
          </el-table-column>
        </el-table>
      </el-form>
      <span slot="footer"><el-button size="small" :disabled="saving" @click="close">取消</el-button><el-button size="small" type="success" :loading="saving" @click="save">保存模板</el-button></span>
    </el-dialog>
  </div>
</template>

<script>
import { listCrmStageTemplates, saveCrmStageTemplate, toggleCrmStageTemplate, deleteCrmStageTemplate } from '@/api/erp/crmStageTemplates'
import { crmError } from '@/api/erp/crm'
import { canCreateInScope, crmSettingsReadPermissions, crmSettingsScope } from '@/utils/crmSettings'
import ArchiveDepartmentPicker from './ArchiveDepartmentPicker.vue'
import CrmSettingsToolbar from './CrmSettingsToolbar.vue'
import '@/styles/crm.css'

const newStage = (scope = 'lead', milestone = 'recorded') => ({ key: `stage_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 6)}`, label: '', scope, probability: '', milestone, _rowKey: Math.random().toString(36).slice(2) })
const blank = () => ({ id: null, name: '', code: '', status: 'enabled', is_default: false, sort_order: 100, remark: '', department_legacy_ids: [], stages: [newStage(), newStage('opportunity', 'proposal'), newStage('opportunity', 'won')] })
const initialQuery = () => ({ keyword: '', status: '', scope_level: '', department_legacy_id: null, page: 1, per_page: 10 })

export default {
  name: 'CrmStageTemplatePanel',
  components: { ArchiveDepartmentPicker, CrmSettingsToolbar },
  mixins: [crmSettingsScope],
  props: { active: Boolean },
  data: () => ({
    narrow: window.matchMedia('(max-width: 1280px)').matches,
    rows: [], total: null, query: initialQuery(), loading: false, error: '', sequence: 0, toggling: null,
    visible: false, saving: false, wasDefault: false, form: blank(),
    scopes: { lead: '线索', opportunity: '商机', customer: '客户' },
    milestones: { recorded: '已录入', contacted: '已联系', confirmed: '需求确认', proposal: '方案报价', negotiation: '商务洽谈', won: '已成交' }
  }),
  computed: {
    canRead() { return this.$can(crmSettingsReadPermissions('crm-stage-templates')) }
  },
  created() {
    this.widthQuery = window.matchMedia('(max-width: 1280px)')
    this.widthQuery.addEventListener('change', this.updateWidth)
    this.load()
  },
  beforeDestroy() {
    this.widthQuery.removeEventListener('change', this.updateWidth)
    this.sequence += 1
  },
  watch: {
    'form.is_default'(value) { if (value) this.form.status = 'enabled' },
    active(value) { if (value) this.layoutTable() }
  },
  methods: {
    updateWidth(event) { this.narrow = event.matches; this.layoutTable() },
    layoutTable() { this.$nextTick(() => this.$refs.table?.doLayout()) },
    sortedStages(row) { return [...(row.stages || [])].sort((a, b) => Number(a.sort_order || 0) - Number(b.sort_order || 0)) },
    async load() {
      if (!this.canRead) return
      const sequence = ++this.sequence
      this.loading = true
      this.error = ''
      try {
        const { data } = await listCrmStageTemplates(this.query)
        if (sequence !== this.sequence) return
        if (!Number.isSafeInteger(data.total) || data.total < 0) throw new Error('销售推进模板总数无效')
        this.rows = data.data || []
        this.total = data.total
        this.updateScope(data)
        this.$emit('count-updated', data.stats?.total ?? this.total)
        if (!this.rows.length && this.query.page > 1 && this.total <= (this.query.page - 1) * this.query.per_page) {
          this.query.page = Math.max(1, Math.ceil(this.total / this.query.per_page))
          return this.load()
        }
      } catch (error) {
        if (sequence !== this.sequence) return
        this.rows = []
        this.total = null
        this.updateScope(null)
        this.$emit('count-updated', null)
        this.error = crmError(error, '销售推进模板加载失败')
      } finally {
        if (sequence === this.sequence) {
          this.loading = false
          if (this.active) this.layoutTable()
        }
      }
    },
    search() { this.query.page = 1; this.load() },
    reset() { this.query = initialQuery(); this.load() },
    openCreate() {
      if (!canCreateInScope(this.scopeContext)) return
      this.form = { ...blank(), department_legacy_ids: this.initialDepartmentIds() }
      this.wasDefault = false
      this.visible = true
    },
    openEdit(row) {
      if (!this.canEditScoped(row)) return
      this.form = { ...blank(), ...row, is_default: !!row.is_default, department_legacy_ids: (row.department_legacy_ids || []).map(Number), stages: this.sortedStages(row).map(stage => ({ ...stage, probability: stage.probability || '', _rowKey: stage.key })) }
      this.wasDefault = !!row.is_default
      this.visible = true
    },
    close() { if (!this.saving) this.visible = false },
    addStage() { this.form.stages.push(newStage()) },
    moveStage(index, direction) { const stages = this.form.stages; const [stage] = stages.splice(index, 1); stages.splice(index + direction, 0, stage) },
    removeStage(index) { this.form.stages.splice(index, 1) },
    async save() {
      if (this.saving || !(this.form.id ? this.canEditScoped(this.form) : canCreateInScope(this.scopeContext))) return
      if (!this.$refs.departmentPicker?.validate()) return
      if (!this.form.name || !this.form.code) return this.$message.warning('请填写模板名称和编码')
      if (!this.form.stages.length || this.form.stages.some(stage => !stage.label || !stage.key || !stage.scope || !stage.milestone)) return this.$message.warning('请填写完整推进阶段')
      if (this.form.stages.some(stage => !/^[a-z][a-z\d_]*$/i.test(stage.key))) return this.$message.warning('阶段标识须以字母开头，仅使用字母、数字和下划线')
      if (this.form.stages.some(stage => stage.key.length > (stage.scope === 'opportunity' ? 30 : 80))) return this.$message.warning('商机阶段标识最多30字，线索和客户阶段标识最多80字')
      if (new Set(this.form.stages.map(stage => stage.key)).size !== this.form.stages.length) return this.$message.warning('阶段标识不能重复')
      if (!this.form.stages.some(stage => stage.scope === 'lead') || !this.form.stages.some(stage => stage.scope === 'opportunity')) return this.$message.warning('模板必须包含线索与商机阶段')
      if (!this.form.stages.some(stage => stage.scope === 'opportunity' && stage.milestone === 'won')) return this.$message.warning('模板必须包含商机成交阶段')
      if (this.form.stages.some(stage => stage.probability && !/^(100|[1-9]?[0-9])%([｜|].*)?$/.test(stage.probability))) return this.$message.warning('成交概率须为0至100%，可附加说明')
      const { id, name, code, status, is_default: isDefault, sort_order: sortOrder, remark, department_legacy_ids: departmentIds } = this.form
      const payload = { id, name, code, status, is_default: isDefault, sort_order: sortOrder, remark, department_legacy_ids: departmentIds, stages: this.form.stages.map((stage, index) => ({ key: stage.key, label: stage.label, scope: stage.scope, probability: stage.probability || null, milestone: stage.milestone, sort_order: index + 1 })), ...(id ? { expected_version: this.form.business_version } : {}) }
      this.saving = true
      try { await saveCrmStageTemplate(payload); this.visible = false; this.$message.success('销售推进模板已保存'); await this.load() }
      catch (error) { this.$message.error(crmError(error, '销售推进模板保存失败')) }
      finally { this.saving = false }
    },
    async toggle(row) {
      if (!this.canEditScoped(row) || row.is_default || row.is_legacy_multi_department || this.toggling) return
      this.toggling = row.id
      try { await toggleCrmStageTemplate(row, row.status === 'enabled' ? 'disabled' : 'enabled'); this.$message.success('模板状态已更新'); await this.load() }
      catch (error) { this.$message.error(crmError(error, '模板状态更新失败')) }
      finally { this.toggling = null }
    },
    async remove(row) {
      if (!this.canDeleteScoped(row) || this.toggling) return
      this.toggling = row.id
      try {
        await this.$confirm(`确认删除销售推进模板“${row.name}”？已有业务或历史记录引用的模板请改为停用。`, '删除销售推进模板', { type: 'warning', confirmButtonText: '删除' })
        await deleteCrmStageTemplate(row)
        this.$message.success('销售推进模板已删除')
        await this.load()
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(crmError(error, '删除失败'))
      } finally {
        this.toggling = null
      }
    }
  }
}
</script>

<style scoped>
.stage-template-panel,
.template-section-head {
  box-sizing: border-box;
  min-width: 0;
}
.stage-template-panel {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.stage-template-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
}
.template-table ::v-deep th,
.template-editor-table ::v-deep th {
  background: #f8fafc;
  color: #64748b;
}
.template-table ::v-deep .cell {
  word-break: break-word;
  overflow-wrap: anywhere;
  padding-inline: 6px;
}
.template-table ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.stage-template-dialog ::v-deep .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover {
  color: #008b4b;
}
.stage-template-dialog ::v-deep .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}
.template-capsules .el-tag {
  border-radius: 10px;
}
.template-capsules .el-tag--success {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #008b4b;
}
.template-capsules .el-tag,
.stage-preview-item {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  white-space: normal;
  height: auto;
  overflow-wrap: anywhere;
}
.template-capsules,
.stage-preview {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
}
.stage-preview-item {
  border-radius: 4px;
  background: #f0fdf4;
  color: #00763f;
  padding: 3px 6px;
  line-height: 1.5;
}
.stage-preview i,
.template-muted {
  color: #94a3b8;
}
.template-row-actions,
.stage-row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  white-space: nowrap;
}
.template-row-actions .el-button + .el-button {
  margin-left: 12px;
}
.stage-row-actions .el-button {
  flex: 0 0 26px;
  height: 28px;
  padding: 0;
}
.stage-row-actions .el-button + .el-button {
  margin-left: 4px;
}
.template-row-actions .el-button,
.stage-row-actions .el-button {
  color: #008b4b;
}
.template-row-actions .danger-link,
.stage-row-actions .danger-link {
  color: #ef4444;
}
.template-row-actions .el-button.is-disabled,
.stage-row-actions .el-button.is-disabled {
  color: #c0c4cc;
}
.template-pager {
  padding: 12px 16px;
}
.template-pager .el-pagination {
  box-sizing: border-box;
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  row-gap: 8px;
  justify-content: flex-end;
}
.template-section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}
.template-section-head h3 {
  margin: 0;
}
.template-editor-table .el-select {
  width: 100%;
}
.template-editor-table ::v-deep .cell {
  padding-inline: 6px;
}
.template-editor-table ::v-deep .el-input__inner {
  padding-left: 8px;
}
.template-editor-table ::v-deep .el-input:not(.el-input--suffix) .el-input__inner {
  padding-right: 8px;
}
.stage-template-panel ::v-deep .el-input__inner:focus,
.stage-template-panel ::v-deep .el-select .el-input.is-focus .el-input__inner {
  border-color: #008b4b;
}
.stage-template-panel ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
}
.stage-template-panel ::v-deep .el-pagination .el-pager li:not(.disabled):hover,
.stage-template-panel ::v-deep .el-pagination button:hover {
  color: #008b4b;
}
.stage-template-panel ::v-deep .el-button--success,
.stage-template-dialog ::v-deep .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.stage-template-panel ::v-deep .el-button--success:hover,
.stage-template-dialog ::v-deep .el-button--success:hover {
  background: #00763f;
  border-color: #00763f;
}
.stage-template-panel ::v-deep .el-button:not(.el-button--success):not(.el-button--text):hover,
.stage-template-dialog ::v-deep .el-button:not(.el-button--success):not(.el-button--text):hover {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
</style>
