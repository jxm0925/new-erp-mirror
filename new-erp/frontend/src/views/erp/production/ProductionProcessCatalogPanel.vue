<template>
  <section class="process-catalog-panel">
    <div v-if="launchers" class="catalog-launchers">
      <el-button type="success" plain size="small" @click="open('stages',{mode:'manage'})">维护生产阶段</el-button>
      <el-button type="success" plain size="small" @click="open('packaging-schemes',{mode:'manage'})">维护包装方案</el-button>
    </div>
    <el-dialog :title="title" :visible.sync="visible"
      :width="catalogType === 'stages' ? 'min(900px, calc(100vw - 48px))' : 'min(780px, calc(100vw - 48px))'"
      append-to-body custom-class="production-process-dialog" :close-on-click-modal="false" @opened="layoutCatalogTable" @closed="close">
      <div class="catalog-toolbar">
        <el-input v-model="keyword" clearable size="small" prefix-icon="el-icon-search" placeholder="搜索编码或名称" @keyup.enter.native="search" @clear="search" />
        <el-select v-if="mode==='manage'" v-model="status" size="small" clearable placeholder="全部状态" @change="search"><el-option label="启用" value="enabled" /><el-option label="停用" value="disabled" /></el-select>
        <el-button type="success" plain size="small" @click="search">查询</el-button>
        <el-button v-if="canManage" type="success" size="small" @click="edit(null)">新增</el-button>
      </div>
      <el-table ref="catalogTable" :key="catalogType + mode" :data="rows" border size="small" v-loading="loading" highlight-current-row @row-click="selectRow">
        <el-table-column v-if="mode==='select'" label="选择" width="54"><template slot-scope="scope"><el-radio :value="selected && selected.id" :label="scope.row.id" @change="selectRow(scope.row)">&nbsp;</el-radio></template></el-table-column>
        <el-table-column prop="code" label="编码" min-width="112" />
        <el-table-column prop="name" label="名称" min-width="112" />
        <el-table-column v-if="catalogType === 'stages'" label="业务环节" width="104">
          <template slot-scope="{ row }">
            <span class="context-badge" :class="row.execution_context">{{ row.execution_context === 'shipment' ? '发货执行' : '车间工单' }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="catalogType === 'stages'" label="总装大屏" width="88" align="center">
          <template slot-scope="{ row }">
            <span v-if="row.show_on_assembly_display" class="display-enabled"><i class="el-icon-check" /> 展示</span>
            <span v-else class="display-off">—</span>
          </template>
        </el-table-column>
        <el-table-column v-if="catalogType==='packaging-schemes'" label="参考材料" width="90" align="right"><template slot-scope="scope">{{ scope.row.items_count !== undefined ? scope.row.items_count : (scope.row.items || []).length }}</template></el-table-column>
        <el-table-column label="状态" width="72"><template slot-scope="scope"><el-tag size="mini" :type="scope.row.status==='enabled'?'success':'info'">{{ scope.row.status==='enabled'?'启用':'停用' }}</el-tag></template></el-table-column>
        <el-table-column prop="sort" label="排序" width="64" />
        <el-table-column v-if="canManage" label="维护" width="108">
          <template slot-scope="scope">
            <span class="catalog-actions">
              <el-button type="text" @click.stop="edit(scope.row)">编辑</el-button>
              <el-button type="text" class="catalog-delete" @click.stop="remove(scope.row)">删除</el-button>
            </span>
          </template>
        </el-table-column>
      </el-table>
      <div class="catalog-footer">
        <el-pagination background layout="prev, pager, next, total" :current-page="page" :page-size="10" :pager-count="5" :total="total" @current-change="changePage" />
        <span v-if="mode==='select' && selected">已选：{{ selected.name }}</span>
      </div>
      <span slot="footer"><el-button @click="visible=false">{{ mode==='select'?'取消':'关闭' }}</el-button><el-button v-if="mode==='select'" type="success" :loading="confirming" :disabled="loading || confirming || !selected || selected.status==='disabled'" @click="confirm">确认选择</el-button></span>
    </el-dialog>
    <el-dialog :title="editForm.id?'编辑'+noun:'新增'+noun" :visible.sync="editorVisible" :width="catalogType==='packaging-schemes'?'960px':'600px'" append-to-body custom-class="production-process-dialog" :close-on-click-modal="false" :before-close="closeEditor">
      <el-form ref="catalogForm" :model="editForm" :rules="rules" label-position="top" size="small">
        <div class="catalog-form-grid">
          <el-form-item label="编码" prop="code">
            <el-input v-model.trim="editForm.code" maxlength="60" placeholder="字母、数字、下划线或连字符" />
          </el-form-item>
          <el-form-item label="名称" prop="name"><el-input v-model.trim="editForm.name" maxlength="120" /></el-form-item>
          <el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" :max="999999" :precision="0" /></el-form-item>
          <el-form-item label="状态"><el-select v-model="editForm.status"><el-option label="启用" value="enabled" /><el-option label="停用" value="disabled" /></el-select></el-form-item>
          <template v-if="catalogType === 'stages'">
            <el-form-item label="业务环节" prop="execution_context">
              <el-radio-group v-model="editForm.execution_context" class="stage-context-options" :disabled="saving">
                <el-radio label="production">车间工单</el-radio>
                <el-radio label="shipment">发货执行</el-radio>
              </el-radio-group>
              <p class="catalog-field-help">{{ editForm.execution_context === 'shipment' ? '随发货单执行，可配置检验、包装和交付。' : '随工单执行，可配置用料和完成去向。' }}</p>
            </el-form-item>
            <el-form-item label="纳入总装大屏展示">
              <el-switch v-model="editForm.show_on_assembly_display" aria-label="纳入总装大屏展示"
                active-color="#008b4b" :disabled="saving" />
              <p class="catalog-field-help">开启后，该阶段作业进度会在总装大屏展示</p>
            </el-form-item>
          </template>
        </div>
        <el-form-item label="说明"><el-input v-model="editForm.description" type="textarea" :rows="3" maxlength="2000" show-word-limit /></el-form-item>
        <section v-if="catalogType==='packaging-schemes'" class="packaging-reference-items">
          <div class="packaging-items-head">
            <h3>参考包装材料清单（选填，留空即可）</h3>
            <el-button type="success" plain size="small" icon="el-icon-plus" :disabled="saving" @click="addPackagingItem">添加参考材料</el-button>
          </div>
          <p class="catalog-field-help">可在这里列出常用包装材料，供现场参考。实际用料按工序的现场实耗设置登记。</p>
          <el-table :data="editForm.items" size="small" border empty-text="未配置参考包装材料（留空即可）">
            <el-table-column label="参考包装材料" min-width="250"><template slot-scope="scope">
              <paged-record-select :value="scope.row.item_id" entity="items" category-type="item" management-scope="factory" :params="{management_scope:'factory',status:'enabled'}" :selected-rows="scope.row.item?[scope.row.item]:[]" title="选择参考包装材料" placeholder="选择启用的工厂物料" :disabled="saving" @select="selectPackagingItem(scope.row,$event)" />
            </template></el-table-column>
            <el-table-column label="单台参考用量" min-width="130"><template slot-scope="scope"><el-input v-model.trim="scope.row.qty_per_unit" :disabled="saving" placeholder="大于 0" /></template></el-table-column>
            <el-table-column label="基本单位" min-width="90"><template slot-scope="scope">{{ itemUnit(scope.row.item) }}</template></el-table-column>
            <el-table-column label="备注" min-width="170"><template slot-scope="scope"><el-input v-model="scope.row.remark" :disabled="saving" maxlength="255" /></template></el-table-column>
            <el-table-column label="操作" width="65"><template slot-scope="scope"><el-button type="text" class="catalog-delete" :disabled="saving" @click="editForm.items.splice(scope.$index,1)">删除</el-button></template></el-table-column>
          </el-table>
        </section>
      </el-form>
      <span slot="footer"><el-button :disabled="saving" @click="closeEditor()">取消</el-button><el-button type="success" :loading="saving" @click="save">保存</el-button></span>
    </el-dialog>
  </section>
</template>

<script>
import { listProcessCatalog, getProcessCatalog, saveProcessCatalog, deleteProcessCatalog } from '../../../api/erp/production-process'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'

const freshForm = () => ({
  id: null, code: '', name: '', status: 'enabled', sort: 0, description: '', business_version: 1, items: [],
  execution_context: 'production', show_on_assembly_display: false
})
const newCreationId = () => 'catalog-new-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10)

export default {
  name: 'ProductionProcessCatalogPanel',
  components: { PagedRecordSelect },
  props: { launchers: { type: Boolean, default: true } },
  data: () => ({ visible: false, loading: false, confirming: false, saving: false, editorVisible: false, catalogType: 'stages', mode: 'manage',
    rows: [], selected: null, keyword: '', status: '', page: 1, total: 0, editForm: freshForm(), creationId: '', requestSequence: 0,
    rules: { code: [{ required: true, message: '请输入档案编码', trigger: 'blur' }, { pattern: /^[A-Za-z0-9_-]+$/, message: '编码仅允许字母、数字、下划线和连字符', trigger: 'blur' }],
      execution_context: [{ required: true, type: 'enum', enum: ['production', 'shipment'], message: '请选择业务环节', trigger: 'change' }],
      name: [{ required: true, message: '请输入名称', trigger: 'blur' }] } }),
  computed: {
    noun() { return this.catalogType === 'stages' ? '生产阶段' : '包装方案' },
    title() { return (this.mode === 'select' ? '选择' : '维护') + this.noun },
    canManage() { return this.$can('production.routing.create') || this.$can('production.routing.edit') }
  },
  beforeDestroy() {
    window.removeEventListener('resize', this.layoutCatalogTable)
  },
  methods: {
    layoutCatalogTable() {
      this.$nextTick(() => {
        if (this.visible && this.$refs.catalogTable) this.$refs.catalogTable.doLayout()
      })
    },
    open(type, options = {}) {
      this.close()
      this.catalogType = type === 'packaging-schemes' ? type : 'stages'
      this.mode = options.mode || 'select'
      this.selected = options.selected || null
      this.status = this.mode === 'select' ? 'enabled' : ''
      this.visible = true
      window.addEventListener('resize', this.layoutCatalogTable)
      return this.load()
    },
    close() {
      window.removeEventListener('resize', this.layoutCatalogTable)
      this.requestSequence++
      this.visible = false; this.rows = []; this.keyword = ''; this.page = 1; this.total = 0; this.status = ''; this.selected = null
      this.loading = false
      if (!this.saving) { this.editorVisible = false; this.editForm = freshForm(); this.creationId = '' }
    },
    async load() {
      const sequence = ++this.requestSequence
      this.loading = true
      try {
        const response = await listProcessCatalog(this.catalogType, { page: this.page, per_page: 10, keyword: this.keyword.trim(), status: this.status || undefined })
        if (sequence !== this.requestSequence || !this.visible) return
        this.rows = response.data.data || []; this.total = Number(response.data.total || 0)
        if (this.selected) { const current = this.rows.find(row => Number(row.id) === Number(this.selected.id)); if (current) this.selected = current }
      } catch (error) { if (sequence === this.requestSequence) this.$message.error(error.userMessage || '工艺档案加载失败') }
      finally {
        if (sequence === this.requestSequence) {
          this.loading = false
          this.layoutCatalogTable()
        }
      }
    },
    search() { this.page = 1; return this.load() },
    changePage(page) { this.page = page; return this.load() },
    selectRow(row) { if (this.mode === 'select' && row.status === 'enabled') this.selected = row },
    async confirm() {
      if (this.loading || this.confirming || !this.selected || this.selected.status === 'disabled') return
      const type = this.catalogType; const id = this.selected.id; const sequence = this.requestSequence
      this.confirming = true
      try {
        const needsDetail = type === 'stages' || !this.selected.status || !Array.isArray(this.selected.items)
        const row = needsDetail ? (await getProcessCatalog(type, id)).data.data : this.selected
        if (!this.visible || sequence !== this.requestSequence || this.catalogType !== type || Number(this.selected?.id) !== Number(id)) return
        if (row.status !== 'enabled') return this.$message.warning('所选档案已停用，请刷新后重选')
        this.$emit('select', { type, row }); this.visible = false
      } catch (error) { this.$message.error(error.userMessage || this.noun + '加载失败，请重试') }
      finally { this.confirming = false }
    },
    edit(row) {
      if (!this.canManage) return
      this.editForm = row ? { ...freshForm(), ...row, code: row.code || '', name: row.name || '', description: row.description || '', sort: Number(row.sort || 0), status: row.status || 'enabled',
        items: (row.items || []).map(line => ({ item_id: line.item_id, qty_per_unit: line.qty_per_unit, remark: line.remark || '', item: line.item })) } : freshForm()
      this.creationId = newCreationId(); this.editorVisible = true
      this.$nextTick(() => { if (this.$refs.catalogForm) this.$refs.catalogForm.clearValidate() })
    },
    closeEditor(done) {
      if (this.saving) return
      this.editorVisible = false; this.editForm = freshForm(); this.creationId = ''
      if (typeof done === 'function') done()
    },
    addPackagingItem() { if (!this.saving) this.editForm.items.push({ item_id: null, qty_per_unit: '', remark: '', item: null }) },
    selectPackagingItem(line, item) {
      if (this.saving) return
      if (item && this.editForm.items.some(other => other !== line && Number(other.item_id) === Number(item.id))) return this.$message.warning('参考包装材料不能重复')
      line.item_id = item ? item.id : null; line.item = item || null
    },
    itemUnit(item) {
      const unit = item && (item.unit?.standard_unit || item.unit?.standardUnit || item.unit)
      return unit?.symbol || unit?.unit_name || unit?.unit_code || item?.unit_name || '—'
    },
    async save() {
      if (this.saving || !this.canManage || !await this.$refs.catalogForm.validate().catch(() => false)) return
      const id = this.editForm.id; const type = this.catalogType
      const payload = { code: this.editForm.code.trim(), name: this.editForm.name.trim(), status: this.editForm.status, sort: this.editForm.sort,
        description: String(this.editForm.description || '').trim() || null }
      if (type === 'stages') {
        payload.execution_context = this.editForm.execution_context
        payload.show_on_assembly_display = this.editForm.show_on_assembly_display
      }
      if (type === 'packaging-schemes') {
        if (this.editForm.items.some(line => !line.item_id || !/^\d{1,10}(?:\.\d{1,8})?$/.test(String(line.qty_per_unit)) || Number(line.qty_per_unit) <= 0)) return this.$message.warning('请选择每行参考包装材料，并填写大于 0 的单台参考用量（最多 8 位小数）')
        if (new Set(this.editForm.items.map(line => Number(line.item_id))).size !== this.editForm.items.length) return this.$message.warning('参考包装材料不能重复')
        payload.items = this.editForm.items.map(line => ({ item_id: line.item_id, qty_per_unit: line.qty_per_unit, remark: String(line.remark || '').trim() || null }))
      }
      if (id) payload.expected_version = this.editForm.business_version
      this.saving = true
      try {
        const response = await saveProcessCatalog(type, id, payload, this.creationId)
        const row = response.data.data
        if (this.selected && Number(this.selected.id) === Number(row.id)) this.selected = row
        this.$message.success(this.noun + '已保存'); this.editorVisible = false; this.editForm = freshForm(); this.creationId = ''
        this.$emit('updated', { type, row })
        await this.load()
      } catch (error) {
        const message = String(error.response?.data?.errors?.execution_context?.[0] || error.userMessage || '保存失败，请重试原操作')
        this.$message.error(type === 'packaging-schemes' ? message.replace(/标准包装材料/g, '参考包装材料') : message)
      } finally { this.saving = false }
    },
    async remove(row) {
      if (!this.canManage) return
      try {
        await this.$confirm(`确定删除${this.noun}「${row.name}」？工艺路线用过的不能删，可以改为停用。`, '删除' + this.noun, { type: 'warning' })
      } catch { return }
      try {
        await deleteProcessCatalog(this.catalogType, row.id)
        this.$message.success(this.noun + '已删除')
        if (this.selected && Number(this.selected.id) === Number(row.id)) this.selected = null
        this.$emit('updated', { type: this.catalogType, row: null, deletedId: row.id })
        if (this.rows.length === 1 && this.page > 1) this.page--
        await this.load()
      } catch (error) { this.$message.error(error.userMessage || '删除失败') }
    }
  }
}
</script>
<style scoped>
.packaging-reference-items,
.packaging-reference-items *,
.catalog-form-grid,
.catalog-form-grid > *,
.catalog-toolbar,
.catalog-footer,
.catalog-footer > * {
  box-sizing: border-box;
  min-width: 0;
}
.packaging-reference-items .catalog-field-help {
  margin: 6px 0 12px;
  line-height: 1.7;
}
.packaging-items-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 12px;
}
.packaging-items-head .el-button {
  flex-shrink: 0;
}
.packaging-items-head h3 {
  margin: 0;
  color: #334155;
  font-size: 14px;
  line-height: 1.6;
}
.catalog-launchers,
.catalog-toolbar {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.catalog-launchers .el-button {
  margin: 0;
}
.catalog-toolbar {
  margin-bottom: 14px;
}
.catalog-toolbar .el-input {
  flex: 1;
  min-width: 160px;
}
.catalog-toolbar .el-select {
  width: 120px;
}
.catalog-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-top: 14px;
  flex-wrap: wrap;
  font-size: 12px;
  color: #66758a;
}
.catalog-form-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 0 16px;
}
.catalog-form-grid .el-input-number,
.catalog-form-grid .el-select {
  width: 100%;
}
.stage-context-options {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  min-height: 32px;
  gap: 8px 16px;
}
.stage-context-options .el-radio {
  margin: 0;
}
.context-badge {
  display: inline-block;
  border-radius: 5px;
  background: #e7f7ee;
  color: #00763f;
  padding: 2px 8px;
  font-weight: 500;
  font-size: 12px;
  line-height: 18px;
  white-space: nowrap;
}
.context-badge.shipment {
  color: #975709;
  background: #fff4da;
}
.display-enabled {
  color: #008b4b;
}
.display-off {
  color: #94a3b8;
}
.catalog-footer span {
  overflow-wrap: anywhere;
}
.catalog-field-help {
  margin: 6px 0 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
}
.process-catalog-panel .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.process-catalog-panel .el-button--success.is-plain {
  background: #fff;
  color: #008b4b;
}
@media (max-width: 800px) {
  .catalog-form-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .packaging-reference-items ::v-deep .el-table__header-wrapper,
  .packaging-reference-items ::v-deep colgroup {
    display: none;
  }
  .packaging-reference-items ::v-deep .el-table__body,
  .packaging-reference-items ::v-deep tbody {
    display: block;
    width: 100% !important;
  }
  .packaging-reference-items ::v-deep .el-table__empty-block,
  .packaging-reference-items ::v-deep .el-table__empty-text {
    width: 100% !important;
    line-height: 1.6;
  }
  .packaging-reference-items ::v-deep .el-table__row {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    padding: 6px 10px;
    border-bottom: 1px solid #e2e8f0;
  }
  .packaging-reference-items ::v-deep .el-table__row td {
    display: grid;
    grid-template-columns: 80px minmax(0, 1fr);
    align-items: center;
    min-width: 0;
    border: 0;
    padding: 4px 0;
  }
  .packaging-reference-items ::v-deep td:nth-child(1)::before {
    content: '参考包装材料';
  }
  .packaging-reference-items ::v-deep td:nth-child(2)::before {
    content: '单台参考用量';
  }
  .packaging-reference-items ::v-deep td:nth-child(3)::before {
    content: '基本单位';
  }
  .packaging-reference-items ::v-deep td:nth-child(4)::before {
    content: '备注';
  }
  .packaging-reference-items ::v-deep td:last-child .cell {
    grid-column: 1 / -1;
    text-align: right;
  }
}
@media (max-width: 500px) {
  .catalog-toolbar .el-input {
    flex-basis: 100%;
  }
  .catalog-toolbar .el-button {
    margin: 0;
  }
  .catalog-footer .el-pagination {
    max-width: 100%;
    white-space: normal;
    padding: 0;
  }
}
</style>
<style>
.production-process-dialog {
  display: flex;
  flex-direction: column;
  box-sizing: border-box;
  min-width: 0;
  max-width: calc(100vw - 48px) !important;
  max-height: min(85vh, calc(100vh - 48px)) !important;
  margin: 0 !important;
}
.production-process-dialog .el-dialog__body {
  min-width: 0;
  min-height: 0;
  overflow: auto;
}
.production-process-dialog .el-table {
  width: 100%;
  max-width: 100%;
}
.production-process-dialog .el-table__body-wrapper {
  overflow-x: auto;
}
.production-process-dialog .el-table .cell {
  white-space: normal;
  overflow-wrap: anywhere;
}
.production-process-dialog .catalog-actions {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}
.production-process-dialog .catalog-actions .el-button {
  margin-left: 0;
  padding-inline: 2px;
}
.production-process-dialog .el-table .current-row > td.el-table__cell {
  background: #f0fdf4;
}
.production-process-dialog .el-input__inner:focus,
.production-process-dialog .el-select .el-input.is-focus .el-input__inner,
.production-process-dialog .el-textarea__inner:focus,
.production-process-dialog .el-input-number__decrease:hover ~ .el-input .el-input__inner,
.production-process-dialog .el-input-number__increase:hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}
.production-process-dialog .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 2px 2px #bbf7d0;
}
.production-process-dialog .el-input-number__decrease:hover,
.production-process-dialog .el-input-number__increase:hover,
.production-process-dialog .el-dialog__headerbtn:hover .el-dialog__close {
  color: #008b4b;
}
.production-process-dialog .el-dialog__header {
  padding-right: 44px;
}
.production-process-dialog .el-dialog__header,
.production-process-dialog .el-dialog__footer {
  flex-shrink: 0;
}
.production-process-dialog .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.production-process-dialog .el-button--success.is-plain {
  background: #fff;
  color: #008b4b;
}
.production-process-dialog .el-button--success:not(.is-disabled):hover,
.production-process-dialog .el-button--success:not(.is-disabled):focus {
  background: #00763f;
  border-color: #00763f;
  color: #fff;
}
.production-process-dialog .el-button--text:not(.is-disabled) {
  color: #008b4b;
}
.production-process-dialog .el-button--text.catalog-delete:not(.is-disabled) {
  color: #ef4444;
}
.production-process-dialog .el-radio__input.is-checked .el-radio__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.production-process-dialog .el-radio__input.is-checked + .el-radio__label,
.production-process-dialog .el-pagination.is-background .el-pager li:not(.disabled):hover {
  color: #008b4b;
}
.production-process-dialog .el-radio__inner:hover {
  border-color: #008b4b;
}
.production-process-dialog .el-pagination.is-background .el-pager li:not(.disabled).active {
  background-color: #008b4b;
  color: #fff;
}
.production-process-dialog .el-dialog__footer {
  white-space: normal;
}
</style>
