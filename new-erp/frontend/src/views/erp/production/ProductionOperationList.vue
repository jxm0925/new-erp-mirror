<template>
  <section class="production-page operation-page">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-set-up" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">工序管理</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">
              共 {{ total }} 项
            </el-tag>
          </div>
          <div class="sub-row">
            维护工艺路线引用的标准工序主数据、作业准入人员资质
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="loading" @click="load">
          刷新
        </el-button>
        <el-button v-if="$can('production.operation.create')" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openCreate">
          新增工序
        </el-button>
      </div>
    </header>

    <div class="operation-layout">
      <section class="operation-main" v-loading="loading">
        <!-- 筛选工具栏 -->
        <section class="filter-card operation-filters">
          <label>
            <span>工序编码 / 名称</span>
            <el-input v-model.trim="filters.keyword" size="small" clearable prefix-icon="el-icon-search" placeholder="请输入工序编码或名称" @keyup.enter.native="search" />
          </label>
          <label>
            <span>状态</span>
            <el-select v-model="filters.status" size="small" clearable placeholder="全部状态">
              <el-option label="已启用" value="enabled" />
              <el-option label="已停用" value="disabled" />
            </el-select>
          </label>
          <label>
            <span>引用状态</span>
            <el-select v-model="filters.reference_status" size="small" clearable placeholder="全部引用状态">
              <el-option label="被生效路线引用" value="referenced" />
              <el-option label="未被生效路线引用" value="unreferenced" />
            </el-select>
          </label>
          <label>
            <span>工序属性</span>
            <el-select v-model="filters.is_public" size="small" clearable placeholder="全部属性">
              <el-option label="公共工序" value="1" />
              <el-option label="专用工序" value="0" />
            </el-select>
          </label>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh-right" class="btn-theme-reset" @click="reset">重置</el-button>
          </div>
        </section>

        <!-- 数据表格卡片 -->
        <section class="table-card operation-table-card">
          <el-table :data="rows" border highlight-current-row :row-class-name="rowClass" @row-click="selectRow">
            <el-table-column prop="operation_no" label="工序编码" min-width="110">
              <template slot-scope="s">
                <span class="mono-code">{{ s.row.operation_no }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="operation_name" label="工序名称" min-width="140">
              <template slot-scope="s">
                <span class="operation-name">{{ s.row.operation_name }}</span>
                <el-tag v-if="booleanFlag(s.row.is_public)" size="mini" type="success" effect="plain" class="public-operation-tag">公共工序</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="状态" width="75" align="center">
              <template slot-scope="s">
                <el-tag size="mini" :type="s.row.status==='enabled'?'success':'info'">{{ s.row.status==='enabled'?'启用':'停用' }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="sort" label="排序" width="55" align="center" />
            <el-table-column label="生效路线引用" width="108" align="center">
              <template slot-scope="s">
                <button class="reference-count" :class="{ active:Number(s.row.active_routing_count)>0 }" @click.stop="selectRow(s.row)">
                  {{ Number(s.row.active_routing_count || 0) }} 条
                </button>
              </template>
            </el-table-column>
            <el-table-column prop="description" label="工序说明" min-width="120">
              <template slot-scope="s">
                <span class="description-text">{{ s.row.description || '-' }}</span>
              </template>
            </el-table-column>
            <el-table-column label="更新时间" width="115">
              <template slot-scope="s">
                <span class="date-text">{{ time(s.row.updated_at) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="252" align="center" fixed="right">
              <template slot-scope="s">
                <span class="row-actions" @click.stop>
                  <el-button type="text" icon="el-icon-view" @click="selectRow(s.row)">详情</el-button>
                  <el-button v-if="$can('production.operation.edit')" type="text" icon="el-icon-edit" @click="openEdit(s.row)">编辑</el-button>
                  <el-button v-if="$can('production.operation.toggle')" type="text" :icon="s.row.status==='enabled'?'el-icon-video-pause':'el-icon-video-play'" :class="s.row.status==='enabled'?'danger-link':'success-link'" @click="toggle(s.row)">
                    {{ s.row.status==='enabled'?'停用':'启用' }}
                  </el-button>
                  <el-button v-if="canDelete(s.row)" type="text" icon="el-icon-delete" class="danger-link" @click="remove(s.row)">删除</el-button>
                </span>
              </template>
            </el-table-column>
          </el-table>
          <div class="table-footer">
            <span>共 {{ total }} 条</span>
            <el-pagination background layout="sizes, prev, pager, next" :current-page="page" :page-size="perPage" :page-sizes="[10,15,20]" :total="total" @current-change="changePage" @size-change="changePageSize" />
          </div>
        </section>
      </section>

    </div>

    <el-dialog title="工序详情" :visible="isPageRouteActive && !!selected" width="min(860px, calc(100vw - 32px))" custom-class="operation-detail-dialog" append-to-body @close="isPageRouteActive && closeDetail()">
      <div v-loading="detailLoading" class="operation-detail-body">
        <template v-if="selected">
          <dl class="operation-facts">
            <div><dt>工序编码</dt><dd class="mono-code">{{ selected.operation_no }}</dd></div>
            <div><dt>工序名称</dt><dd><b>{{ selected.operation_name }}</b></dd></div>
            <div><dt>状态</dt><dd><el-tag size="mini" :type="selected.status==='enabled'?'success':'info'">{{ selected.status==='enabled'?'启用':'停用' }}</el-tag></dd></div>
            <div><dt>排序</dt><dd>{{ selected.sort }}</dd></div>
            <div><dt>工序属性</dt><dd><el-tag size="mini" :type="booleanFlag(selected.is_public)?'success':'info'">{{ booleanFlag(selected.is_public)?'公共工序':'专用工序' }}</el-tag></dd></div>
            <div><dt>生效路线引用</dt><dd>{{ selected.active_routing_count || 0 }} 条</dd></div>
            <div><dt>更新人</dt><dd>{{ selected.updated_by_name || (selected.updater && (selected.updater.nickname || selected.updater.name || selected.updater.username)) || (selected.updated_by_legacy_id ? `用户 #${selected.updated_by_legacy_id}` : '-') }}</dd></div>
            <div class="wide"><dt>说明</dt><dd>{{ selected.description || '-' }}</dd></div>
            <div class="wide"><dt>更新时间</dt><dd>{{ time(selected.updated_at) }}</dd></div>
          </dl>

          <section class="routing-references">
            <div class="card-title sub">已生效路线引用</div>
            <p class="section-desc">当前工序已被下列生效工艺路线所引用：</p>
            <el-table v-loading="referencesLoading" :data="selected.active_routings || []" size="mini" border empty-text="当前没有已生效路线引用">
              <el-table-column label="路线编码" min-width="140">
                <template slot-scope="s"><el-button type="text" class="routing-link" icon="el-icon-view" :disabled="!$can('production.routing.view')" @click="$router.push('/production/routings/' + s.row.id)">{{ s.row.routing_no }}</el-button></template>
              </el-table-column>
              <el-table-column prop="routing_name" label="路线名称" min-width="90" />
              <el-table-column label="版本" width="50" align="center"><template slot-scope="s">V{{ s.row.version }}</template></el-table-column>
              <el-table-column label="适用物料 / 类目" min-width="100"><template slot-scope="s">{{ (s.row.applicabilities || []).map(x => x.item ? x.item.item_name : (x.category ? x.category.category_name + '（类目）' : '')).filter(Boolean).join('、') || '-' }}</template></el-table-column>
            </el-table>
            <div class="reference-pagination"><el-pagination background small layout="total, prev, pager, next" :page-size="10" :current-page="referencePage" :total="Number(selected.active_routing_count || 0)" :disabled="referencesLoading" @current-change="loadReferencePage" /></div>
          </section>

          <section class="routing-references worker-section" v-loading="workersLoading || workerSaving">
            <div class="card-title sub">工序准入人员资质</div>
            <p class="section-desc">仅具备本工序资质的人员可在移动端接单及报工；未配置时，具备车间作业权限的人员均可作业。</p>
            <el-alert v-if="workersError" :title="workersError" type="error" :closable="false" show-icon />
            <div v-else class="worker-tags">
              <el-tag v-for="w in workers" :key="w.id" size="small" type="success" effect="plain">{{ w.name }}</el-tag>
              <span v-if="!workers.length" class="field-help">未配置准入人员（全部报工权限人员可作业）</span>
            </div>
            <el-button v-if="$can('production.operation.edit')" :disabled="workersLoading || workerSaving || !!workersError" size="small" icon="el-icon-user" class="btn-workers" @click="openWorkers">配置准入人员</el-button>
          </section>

          <el-alert v-if="Number(selected.active_routing_count)>0 && selected.status==='enabled'" title="该工序正被已生效路线引用，暂不可停用" type="warning" :closable="false" show-icon />

        </template>
      </div>
    </el-dialog>

    <!-- 新增 / 编辑工序弹窗 -->
    <el-dialog class="operation-create-shell" :title="dialogMode==='edit'?'编辑工序':'新增工序'" :visible="isPageRouteActive && createDialog" @update:visible="createDialog = $event" width="min(540px, calc(100vw - 32px))" append-to-body custom-class="operation-create-dialog" :close-on-click-modal="false" :close-on-press-escape="!createSaving" :show-close="!createSaving" @close="isPageRouteActive && closeCreate()">
      <div v-loading="createLoading || createSaving" class="operation-create-body">
        <el-form :key="createFormKey" ref="createForm" :model="createForm" :rules="createRules" label-position="top" size="small">
          <div class="operation-create-grid">
            <el-form-item label="工序编码"><el-input v-model="createForm.operation_no" disabled class="erp-system-number" /></el-form-item>
            <el-form-item label="工序名称" prop="operation_name"><el-input v-model.trim="createForm.operation_name" maxlength="160" placeholder="请输入工序名称" /></el-form-item>
            <el-form-item label="排序" prop="sort"><el-input-number v-model="createForm.sort" controls-position="right" :min="0" :max="999999" /><p class="field-help">数值越小排在越前</p></el-form-item>
            <el-form-item label="状态" prop="status"><el-radio-group v-model="createForm.status" :disabled="statusRadioDisabled"><el-radio label="enabled">启用</el-radio><el-radio label="disabled">停用</el-radio></el-radio-group><p v-if="statusLockReason" class="field-help status-lock-help"><i class="el-icon-warning"/> {{ statusLockReason }}</p></el-form-item>
            <el-form-item label="工序属性"><el-switch v-model="createForm.is_public" active-color="#008b4b" active-text="公共工序" inactive-text="专用工序" /><p class="field-help">用于工序分类展示和筛选</p></el-form-item>
          </div>
          <el-form-item v-if="$can('production.operation.edit')" label="准入人员">
            <div class="worker-form-field">
              <el-input :value="createWorkers.map(workerLabel).join('、')" readonly :disabled="createLoading || createSaving" suffix-icon="el-icon-search" placeholder="选择准入人员" @click.native="openFormWorkers" />
              <el-button v-if="createWorkers.length" type="text" :disabled="createLoading || createSaving" @click="createWorkers=[]">清空</el-button>
            </div>
            <p class="field-help">不指定时，具备生产报工权限的人员均可作业。</p>
          </el-form-item>
          <el-form-item label="工序说明"><el-input v-model="createForm.description" type="textarea" :rows="3" maxlength="2000" show-word-limit placeholder="请输入工序说明（选填）" /></el-form-item>
        </el-form>
      </div>
      <template slot="footer">
        <el-button :disabled="createSaving" @click="createDialog=false">取消</el-button>
        <el-button type="success" :loading="createSaving" :disabled="createLoading" @click="saveCreate">保存</el-button>
      </template>
    </el-dialog>

    <system-record-picker
      :visible.sync="workerDialog"
      :request="fetchWorkers"
      :config="{ title: '配置准入人员 · ' + (workerTarget==='form' ? createForm.operation_name : (selected ? selected.operation_name : '')), placeholder: '姓名 / 登录账号 / 手机号' }"
      :columns="[{ prop: 'name', label: '姓名' }, { prop: 'department_name', label: '所属部门' }]"
      :label="workerLabel"
      :value="workerSelection"
      multiple
      @confirm="confirmWorkers"
    />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { erpDateTime } from '../../../utils/dateTime'
import { listProductionOperations, getProductionOperation, createProductionOperation, updateProductionOperation, enableProductionOperation, disableProductionOperation, deleteProductionOperation, getOperationReferences, getOperationWorkers, saveOperationWorkers } from '../../../api/erp/production'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import { parseSystemArray } from '@/utils/systemManagement'
import { listUsers } from '../../../api/erp/rbac'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'

const asBoolean = value => value === true || value === 1 || value === '1'
const blankCreateForm = () => ({ operation_no: '', operation_name: '', sort: 0, status: 'enabled', description: '', is_public: false, auto_assignment_enabled: false })

export default {
  name: 'ProductionOperationList',
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    if (!this.loading) this.load(false)
  })],
  components: { SystemRecordPicker },
  data: () => ({
    loading: false, loadSerial: 0, detailLoading: false, detailSerial: 0,
    referencePage: 1, referenceSerial: 0, referencesLoading: false,
    rows: [], selected: null, total: 0, page: 1, perPage: 10,
    filters: { keyword: '', status: '', reference_status: '', is_public: '' },
    createDialog: false, createLoading: false, createSaving: false, formSerial: 0, editOriginalStatus: null,
    createReservation: null, createFormKey: 0, dialogMode: 'create', createForm: blankCreateForm(),
    createRules: { operation_name: [{ required: true, message: '请输入工序名称', trigger: 'blur' }] },
    createWorkers: [], originalWorkerIds: [], workerTarget: 'detail',
    workers: [], workersLoading: false, workerDialog: false, workerSelection: [], workersError: '', workerSaving: false
  }),
  computed: {
    createWorkersChanged() { return JSON.stringify(this.createWorkers.map(row => Number(row.id)).sort((a, b) => a - b)) !== JSON.stringify(this.originalWorkerIds) },
    statusRadioDisabled() { return this.dialogMode === 'edit' && !this.createForm.status_editable },
    statusLockReason() { return this.dialogMode === 'edit' && !this.createForm.status_editable ? this.createForm.status_lock_reason || '当前工序状态不可修改' : '' }
  },
  watch: {
    'pageRoute.query.view'(value) {
      if (!value) {
        if (this.selected) this.closeDetail()
      } else if (Number(this.selected && this.selected.id) !== Number(value)) {
        this.selectRow({ id: Number(value) })
      }
    }
  },
  created() { this.load(false) },
  mounted() {
    // 只有 view 被排除在实例键外。初次按地址打开，避免列表迟到时弹出已切走的工序。
    const { create, edit, view } = this.pageRoute.query
    if (create === '1' && this.$can('production.operation.create')) this.openCreate()
    else if (edit && this.$can('production.operation.edit')) this.openEdit({ id: edit })
    if (view) this.selectRow({ id: Number(view) })
  },
  beforeDestroy() {
    this.detailSerial++
    this.loadSerial++
    this.formSerial++
  },
  methods: {
    async load(refreshDetail = true) {
      const serial = ++this.loadSerial
      this.loading = true
      try {
        const response = await listProductionOperations({ ...this.filters, page: this.page, per_page: this.perPage })
        if (serial !== this.loadSerial) return
        this.rows = response.data.data || []
        this.total = response.data.total || 0
        const selectedId = this.pageRoute.query.view || (this.selected && this.selected.id)
        if (refreshDetail !== false && selectedId) await this.selectRow(this.rows.find(row => Number(row.id) === Number(selectedId)) || { id: Number(selectedId) })
      } catch (error) { if (serial === this.loadSerial) this.$message.error(error.userMessage || '工序加载失败') } finally { if (serial === this.loadSerial) this.loading = false }
    },
    async selectRow(row) {
      const requestedId = Number(row.id)
      if (!Number.isInteger(requestedId) || requestedId < 1) return
      const serial = ++this.detailSerial
      this.referenceSerial += 1
      this.referencePage = 1
      this.referencesLoading = false
      this.selected = { ...row, id: requestedId, active_routings: [] }
      this.detailLoading = true
      this.loadWorkers(requestedId, serial)
      try {
        const response = await getProductionOperation(requestedId)
        if (serial === this.detailSerial && this.selected) {
          this.selected = response.data.data
          if (this.isPageRouteActive && Number(this.pageRoute.query.view) !== requestedId) {
            const { path, hash, query } = this.pageRoute
            this.$router.replace({ path, hash, query: { ...query, view: String(requestedId) } }).catch(() => {})
          }
        }
      } catch (error) {
        if (serial === this.detailSerial) {
          this.closeDetail()
          this.$message.error(error.userMessage || '工序详情加载失败')
        }
      } finally { if (serial === this.detailSerial) this.detailLoading = false }
    },
    closeDetail() {
      this.detailSerial += 1
      this.detailLoading = false
      this.workerDialog = false
      this.selected = null
      this.workers = []
      if (this.isPageRouteActive && this.pageRoute.query.view) {
        const query = { ...this.pageRoute.query }
        delete query.view
        this.$router.replace({ path: this.pageRoute.path, hash: this.pageRoute.hash, query }).catch(() => {})
      }
    },
    async loadReferencePage(page) {
      if (!this.selected) return
      const detailSerial = this.detailSerial
      const serial = ++this.referenceSerial
      this.referencesLoading = true
      try {
        const { data } = await getProductionOperation(this.selected.id, { page, per_page: 10 })
        if (detailSerial !== this.detailSerial || serial !== this.referenceSerial) return
        this.selected = data.data
        this.referencePage = page
      } catch (error) {
        if (detailSerial === this.detailSerial && serial === this.referenceSerial) this.$message.error(error.userMessage || '路线引用加载失败')
      } finally { if (detailSerial === this.detailSerial && serial === this.referenceSerial) this.referencesLoading = false }
    },
    canDelete(row) { return this.$can('production.operation.delete') && row.status === 'disabled' && asBoolean(row.deletable) },
    async remove(row) {
      try {
        await this.$confirm(`确认删除停用工序“${row.operation_name}”？删除后无法恢复。`, '删除工序', { type: 'warning', confirmButtonText: '删除' })
        await deleteProductionOperation(row.id, { client_command_id: `operation-delete-${row.id}-${row.business_version}`, expected_version: row.business_version })
        if (this.selected && Number(this.selected.id) === Number(row.id)) this.closeDetail()
        this.$message.success('工序已删除')
        if (this.rows.some(current => Number(current.id) === Number(row.id)) && this.rows.length === 1 && this.page > 1) this.page--
        await this.load()
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '删除失败')
      }
    },
    async loadWorkers(id, serial = this.detailSerial) {
      this.workers = []
      this.workersError = ''
      this.workersLoading = true
      try {
        const { data } = await getOperationWorkers(id)
        if (serial === this.detailSerial) this.workers = data.data || []
      } catch (error) {
        if (serial === this.detailSerial) this.workersError = error.userMessage || '准入人员加载失败，请重新打开详情'
      } finally { if (serial === this.detailSerial) this.workersLoading = false }
    },
    openWorkers() {
      if (this.workersLoading || this.workerSaving || this.workersError) return
      this.workerTarget = 'detail'
      this.workerSelection = this.workers.slice()
      this.workerDialog = true
    },
    openFormWorkers() {
      if (this.createLoading || this.createSaving || !this.$can('production.operation.edit')) return
      this.workerTarget = 'form'
      this.workerSelection = this.createWorkers.slice()
      this.workerDialog = true
    },
    confirmWorkers(rows) {
      if (this.workerTarget === 'form') this.createWorkers = rows
      else this.saveWorkers(rows)
    },
    workerLabel(row) { return row.name || '用户 #' + row.id },
    departmentText(value) {
      const text = typeof value === 'string' ? value.trim() : ''
      if (!Array.isArray(value) && !(text.startsWith('[') && text.endsWith(']'))) return text || '—'
      const names = parseSystemArray(value).filter(name => typeof name === 'string').map(name => name.trim())
      return names.filter(Boolean).join('、') || '—'
    },
    async fetchWorkers(params) {
      const response = await listUsers({ ...params, scope: 'production', capability: 'execute', status: 'normal' })
      return { data: { ...response.data, data: (response.data.data || []).map(user => ({
        id: Number(user.user_id), name: user.display_name || '用户 #' + user.user_id, department_name: this.departmentText(user.department_name)
      })) } }
    },
    async saveWorkers(rows) {
      if (!this.selected || this.workerSaving) return
      const id = this.selected.id
      const serial = this.detailSerial
      this.workerSelection = rows
      this.workerSaving = true
      try {
        const { data } = await saveOperationWorkers(id, { employee_legacy_ids: rows.map(row => row.id) })
        if (serial === this.detailSerial) this.workers = data.data || []
        this.$message.success(data.message || '工序准入人员资质已保存')
      } catch (error) {
        this.$message.error(error.userMessage || '保存失败')
        if (serial === this.detailSerial) this.workerDialog = true
      } finally { this.workerSaving = false }
    },
    search() { this.page = 1; this.load() },
    reset() { this.filters = { keyword: '', status: '', reference_status: '', is_public: '' }; this.search() },
    changePage(value) { this.page = value; this.load() },
    changePageSize(value) { this.perPage = value; this.page = 1; this.load() },
    rowClass({ row }) { return this.selected && Number(this.selected.id) === Number(row.id) ? 'selected-operation-row' : '' },
    async openCreate() {
      if (this.createDialog) return
      const serial = ++this.formSerial
      this.dialogMode = 'create'
      this.createWorkers = []
      this.originalWorkerIds = []
      this.createForm = blankCreateForm()
      this.createFormKey++
      this.createDialog = true
      this.createLoading = true
      this.$nextTick(() => this.$refs.createForm && this.$refs.createForm.clearValidate())
      try {
        const reservation = await reserveForCreatePage('operation', '/production/operations#create')
        if (serial !== this.formSerial || !this.createDialog) return
        this.createReservation = reservation
        this.createForm.operation_no = this.createReservation.document_no
      } catch (error) {
        if (serial === this.formSerial) {
          this.createDialog = false
          this.$message.error(error.userMessage || '工序编号生成失败')
        }
      } finally { if (serial === this.formSerial) this.createLoading = false }
    },
    async openEdit(row) {
      if (this.createDialog || !row || !row.id) return
      const serial = ++this.formSerial
      this.dialogMode = 'edit'
      this.createWorkers = []
      this.originalWorkerIds = []
      this.createReservation = null
      this.createForm = blankCreateForm()
      this.createFormKey++
      this.createDialog = true
      this.createLoading = true
      this.$nextTick(() => this.$refs.createForm && this.$refs.createForm.clearValidate())
      try {
        const [response, workerResponse] = await Promise.all([getProductionOperation(row.id), getOperationWorkers(row.id)])
        if (serial !== this.formSerial || !this.createDialog) return
        this.createWorkers = workerResponse.data.data || []
        this.originalWorkerIds = this.createWorkers.map(worker => Number(worker.id)).sort((a, b) => a - b)
        this.editOriginalStatus = response.data.data.status
        this.createForm = { ...blankCreateForm(), ...response.data.data, is_public: asBoolean(response.data.data.is_public), auto_assignment_enabled: asBoolean(response.data.data.auto_assignment_enabled) }
      } catch (error) {
        if (serial === this.formSerial) {
          this.createDialog = false
          this.$message.error(error.userMessage || '工序加载失败')
        }
      } finally { if (serial === this.formSerial) this.createLoading = false }
    },
    closeCreate() {
      if (this.createSaving) return
      this.formSerial += 1
      this.createLoading = false
      this.createDialog = false
      if (this.workerTarget === 'form') this.workerDialog = false
      if (this.isPageRouteActive && (this.pageRoute.query.create === '1' || this.pageRoute.query.edit)) {
        const query = { ...this.pageRoute.query }
        delete query.create
        delete query.edit
        this.$router.replace({ path: '/production/operations', query }).catch(() => {})
      }
    },
    saveCreate() {
      if (this.createLoading || this.createSaving) return
      this.$refs.createForm.validate(async valid => {
        if (!valid || (this.dialogMode === 'create' && !this.createReservation)) return
        if (this.dialogMode === 'edit' && this.editOriginalStatus === 'enabled' && this.createForm.status === 'disabled'
          && !await this.confirmDisable(this.createForm.id, this.createForm.operation_name)) return
        this.createSaving = true
        let workersPending = false
        const wasCreate = this.dialogMode === 'create'
        try {
          const response = this.dialogMode === 'edit'
            ? await updateProductionOperation(this.createForm.id, {
              client_command_id: `operation-update-${this.createForm.id}-${this.createForm.business_version}`,
              expected_version: this.createForm.business_version,
              operation_name: this.createForm.operation_name,
              sort: this.createForm.sort,
              status: this.createForm.status,
              is_public: Boolean(this.createForm.is_public),
              auto_assignment_enabled: Boolean(this.createForm.auto_assignment_enabled),
              description: this.createForm.description || null
            })
            : await createProductionOperation({
              client_command_id: `operation-create-${this.createReservation.creation_session_id}`,
              creation_session_id: this.createReservation.creation_session_id,
              reservation_token: this.createReservation.reservation_token,
              operation_name: this.createForm.operation_name,
              sort: this.createForm.sort,
              status: this.createForm.status,
              is_public: Boolean(this.createForm.is_public),
              auto_assignment_enabled: Boolean(this.createForm.auto_assignment_enabled),
              description: this.createForm.description || null
            })
          const saved = response.data.data
          if (this.dialogMode === 'create') {
            clearCreatePageReservation(this.createReservation)
            this.createReservation = null
          }
          // 两个既有保存接口分步执行；人员失败时保留已保存的档案 ID/版本和当前选择，重试不会重复建档。
          this.createForm = { ...this.createForm, ...saved }
          this.editOriginalStatus = saved.status
          this.dialogMode = 'edit'
          if (this.createWorkersChanged) {
            workersPending = true
            const { data } = await saveOperationWorkers(saved.id, { employee_legacy_ids: this.createWorkers.map(worker => worker.id) })
            this.createWorkers = data.data || []
            this.originalWorkerIds = this.createWorkers.map(worker => Number(worker.id)).sort((a, b) => a - b)
            workersPending = false
          }
          this.createSaving = false
          this.closeCreate()
          this.$message.success(wasCreate ? '工序已新增' : '工序已保存')
          await this.load(false)
          if (saved && this.selected && Number(this.selected.id) === Number(saved.id)) await this.selectRow(saved)
        } catch (error) { this.$message.error((workersPending ? '工序档案已保存，准入人员未保存，请重试：' : '') + (error.userMessage || '工序保存失败')) } finally { this.createSaving = false }
      })
    },
    // 停用前列出引用：生效路线或生效 BOM 会被后端阻止；草稿 BOM 不阻止，但停用后会解除其用料工序绑定。
    async confirmDisable(id, name) {
      let refs = null
      try { refs = (await getOperationReferences(id)).data.data } catch { refs = null }
      const boms = refs ? refs.boms : { active: [], draft: [] }
      const label = bom => [bom.bom_no, bom.bom_name, bom.version].filter(Boolean).join(' / ')
      const esc = text => String(text == null ? '' : text).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch])
      const lines = [`确认停用工序“${name}”？`]
      if (boms.active.length) lines.push(`以下生效 BOM 仍绑定此工序，停用会被阻止：${boms.active.map(label).join('；')}`)
      if (boms.draft.length) lines.push(`以下草稿 BOM 绑定了此工序，停用后会解除这些行的用料工序，改按工艺路线规则用料${boms.draft.some(bom => bom.submitted) ? '（已提交审核的会撤回提交）' : ''}：${boms.draft.map(bom => `${label(bom)}（${bom.component_item_names.join('、')}）`).join('；')}`)
      if (!refs) lines.push('引用情况加载失败，后端仍会校验。')
      try {
        await this.$confirm(lines.map(esc).join('<br/><br/>'), '停用确认', { type: 'warning', dangerouslyUseHTMLString: true })
        return true
      } catch { return false }
    },
    async toggle(row) {
      try {
        if (row.status === 'enabled') {
          if (!await this.confirmDisable(row.id, row.operation_name)) return
        } else {
          await this.$confirm(`确认启用工序“${row.operation_name}”？`, '状态确认', { type: 'warning' })
        }
        const request = row.status === 'enabled' ? disableProductionOperation : enableProductionOperation
        await request(row.id, { client_command_id: `operation-toggle-${row.id}-${Date.now()}`, expected_version: row.business_version })
        this.$message.success('工序状态已更新')
        await this.load()
      } catch (error) { if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '操作失败') }
    },
    booleanFlag(value) { return asBoolean(value) },
    time(value) { return value ? erpDateTime(value, 16) : '-' }
  }
}
</script>

<style scoped src="./production-master.css"></style>

<style scoped>
.operation-page {
  padding: 16px 20px 30px;
  background: #f8fafc;
  min-height: calc(100vh - 52px);
  box-sizing: border-box;
}

/* 顶部页面标头 (.page-head) */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  padding: 16px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 14px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
}
.head-icon {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}
.head-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}
.head-tag {
  border-radius: 4px;
  font-weight: 500;
}
.sub-row {
  font-size: 13px;
  color: #64748b;
}
.head-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  align-items: center;
  gap: 10px;
}
.btn-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}
.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 主列表占满可用宽度。 */
.operation-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  align-items: stretch;
}
.operation-main {
  min-width: 0;
  padding: 0;
  border: 0;
  background: transparent;
  box-shadow: none;
}

/* 筛选区 */
.operation-filters {
  display: grid;
  grid-template-columns: minmax(180px, 1.2fr) repeat(3, minmax(130px, 0.8fr)) auto;
  gap: 12px;
  align-items: end;
  padding: 14px 16px;
  margin-bottom: 14px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
}
.operation-filters label > span {
  display: block;
  margin-bottom: 6px;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
}
.operation-filters .el-select {
  width: 100%;
}
.operation-filters .filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  white-space: nowrap;
}
.btn-theme-search {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-search:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}
.btn-theme-reset {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-theme-reset:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

/* 表格卡片 */
.operation-table-card {
  padding: 0;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid #e2e8f0;
}
.operation-table-card ::v-deep .el-table th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  height: 44px;
  padding: 6px 0;
}
.operation-table-card ::v-deep .el-table td {
  height: auto;
  padding: 9px 0;
}
.operation-table-card ::v-deep .el-table .cell {
  padding-left: 10px;
  padding-right: 10px;
  word-break: normal;
  overflow-wrap: break-word;
}
.operation-table-card ::v-deep .selected-operation-row td {
  background: #f0fdf4 !important;
}

.mono-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  color: #0f172a;
  font-weight: 600;
}
.operation-name {
  display: inline-block;
  font-weight: 600;
  color: #1e293b;
  word-break: normal;
}
.public-operation-tag {
  margin-left: 6px;
  vertical-align: middle;
}
.date-text {
  white-space: normal;
}
.description-text,
.date-text {
  display: block;
  font-size: 12px;
  color: #64748b;
  line-height: 1.45;
}
.reference-count {
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  border-radius: 4px;
  padding: 3px 8px;
  font-size: 12px;
  color: #64748b;
  cursor: pointer;
  transition: all 0.15s;
}
.reference-count.active {
  color: #008b4b;
  border-color: #bbf7d0;
  background: #f0fdf4;
  font-weight: 600;
}
.reference-count:hover {
  border-color: #008b4b;
  color: #008b4b;
}

.row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  white-space: nowrap;
  gap: 12px;
  flex-wrap: nowrap;
}
.row-actions .el-button {
  padding: 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
.row-actions .el-button:hover {
  color: #00763f;
}
.danger-link {
  color: #ef4444 !important;
}
.danger-link:hover {
  color: #b91c1c !important;
}
.success-link {
  color: #008b4b !important;
}
.table-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  justify-content: space-between;
  align-items: center;
  padding: 12px 16px;
  background: #ffffff;
  border-top: 1px solid #f1f5f9;
  color: #64748b;
  font-size: 13px;
}
.table-footer ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background-color: #008b4b !important;
  color: #ffffff;
}

.operation-detail-body {
  min-height: 120px;
  min-width: 0;
  box-sizing: border-box;
}
.routing-link {
  color: #008b4b;
}
.card-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
}
.card-title::before {
  content: "";
  display: inline-block;
  width: 3px;
  height: 14px;
  background: #008b4b;
  border-radius: 2px;
}
.card-title.sub {
  font-size: 13px;
  margin-bottom: 4px;
}
.card-title.sub::before {
  height: 12px;
}
.operation-facts {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px 16px;
  margin: 0;
  padding-bottom: 16px;
  border-bottom: 1px solid #e2e8f0;
}
.operation-facts div {
  min-width: 0;
}
.operation-facts .wide {
  grid-column: 1 / -1;
}
.operation-facts dt {
  margin-bottom: 3px;
  color: #64748b;
  font-size: 12px;
}
.operation-facts dd {
  margin: 0;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.routing-references {
  margin-top: 16px;
}
.reference-pagination {
  display: flex;
  justify-content: flex-end;
  margin-top: 10px;
}
.section-desc {
  margin: 0 0 10px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.4;
}
.routing-references ::v-deep .el-table th {
  background: #f8fafc;
  color: #475569;
  font-weight: 600;
}
.routing-references ::v-deep .el-table .cell {
  padding-left: 6px;
  padding-right: 6px;
  white-space: normal;
  line-height: 1.35;
  overflow-wrap: anywhere;
}
.worker-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 10px;
}
.btn-workers {
  border-color: #cbd5e1 !important;
  color: #334155 !important;
}
.btn-workers:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}
.operation-detail-body .el-alert {
  margin-top: 14px;
}

/* 弹窗样式 */
.operation-create-body {
  min-height: 0;
}
.operation-create-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0 16px;
}
.operation-create-grid .el-input-number {
  width: 100%;
}
.worker-form-field {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;
}
.worker-form-field .el-input {
  flex: 1;
  min-width: 0;
}
.worker-form-field .el-button {
  color: #008b4b;
}
.field-help {
  margin: 4px 0 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.4;
}

.operation-create-shell ::v-deep .operation-create-dialog {
  margin: 8vh auto !important;
  max-width: calc(100vw - 32px);
  box-sizing: border-box;
  border-radius: 8px;
  display: flex;
  flex-direction: column;
  max-height: 85vh;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-dialog__header {
  padding: 16px 22px 12px;
  border-bottom: 1px solid #e2e8f0;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-dialog__title {
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-dialog__body {
  padding: 16px 22px 6px;
  min-height: 0;
  overflow-y: auto;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-dialog__footer {
  padding: 12px 22px 16px;
  border-top: 1px solid #f1f5f9;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-radio-group {
  display: flex;
  align-items: center;
  height: 32px;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-radio__input.is-checked .el-radio__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.operation-create-shell ::v-deep .operation-create-dialog .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}
.status-lock-help {
  color: #d97706;
}

@media (max-width: 1200px) {
  .operation-layout {
    grid-template-columns: 1fr;
  }
  .operation-filters {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .operation-filters .filter-actions {
    grid-column: 1 / -1;
    justify-content: flex-end;
  }
}
@media (max-width: 767px) {
  .operation-page {
    padding: 12px;
  }
  .operation-filters {
    grid-template-columns: 1fr;
  }
  .operation-filters .filter-actions {
    grid-column: auto;
  }
  .operation-facts,
  .operation-create-grid {
    grid-template-columns: 1fr;
  }
  .operation-facts .wide {
    grid-column: auto;
  }
  .operation-create-shell ::v-deep .operation-create-dialog {
    width: calc(100% - 24px) !important;
  }
}
</style>

<style>
.operation-detail-dialog.el-dialog:not(.is-fullscreen) {
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 32px);
  max-height: 88vh;
  min-width: 0;
  box-sizing: border-box;
  margin: 6vh auto !important;
  overflow: hidden;
}
.operation-detail-dialog .el-dialog__header,
.operation-detail-dialog .el-dialog__footer {
  flex-shrink: 0;
}
.operation-detail-dialog .el-dialog__body {
  min-height: 0;
  overflow-y: auto;
}
</style>

