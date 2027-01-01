<template>
  <section class="unit-page" :class="{ embedded }">
    <section class="unit-workspace">
      <!-- 独立访问时的页面头部 -->
      <header v-if="!embedded" class="page-head">
        <div class="head-left">
          <span class="head-icon"><i class="el-icon-c-scale-to-original" /></span>
          <div class="head-title-wrap">
            <div class="title-row">
              <h1 class="page-title">单位管理</h1>
              <el-tag size="small" type="success" effect="plain" class="total-tag">共 {{ total === null ? '—' : total }} 个单位</el-tag>
            </div>
          </div>
        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="load">刷新</el-button>
          <el-button v-if="canManage" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openCreate">新增单位</el-button>
        </div>
      </header>

      <!-- 概览指标卡片 -->
      <section class="metric-overview-grid">
        <div
          class="metric-card metric-all is-filter"
          :class="{ active: !query.status && !query.unit_type }"
          title="点击查看全部单位"
          @click="filterAll"
        >
          <div class="metric-icon-box"><i class="el-icon-c-scale-to-original" /></div>
          <div class="metric-info">
            <span class="metric-label">全部单位档案</span>
            <strong class="metric-val code-mono">{{ total === null ? '—' : total }}</strong>
          </div>
        </div>

        <div
          class="metric-card metric-enabled is-filter"
          :class="{ active: query.status === 'enabled' && !query.unit_type }"
          title="点击筛选正常启用单位"
          @click="filterStatus('enabled')"
        >
          <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
          <div class="metric-info">
            <span class="metric-label">正常启用单位</span>
            <strong class="metric-val code-mono text-success">{{ enabledCount }}</strong>
          </div>
        </div>

        <div
          class="metric-card metric-quantity is-filter"
          :class="{ active: query.unit_type === 'quantity' && !query.status }"
          title="点击筛选数量类单位"
          @click="filterType('quantity')"
        >
          <div class="metric-icon-box"><i class="el-icon-goods" /></div>
          <div class="metric-info">
            <span class="metric-label">数量类单位</span>
            <strong class="metric-val code-mono">{{ quantityCount }}</strong>
          </div>
        </div>

        <div
          class="metric-card metric-measure"
          title="度量衡单位（重/长/面/体/时间）"
        >
          <div class="metric-icon-box"><i class="el-icon-odometer" /></div>
          <div class="metric-info">
            <span class="metric-label">度量衡单位</span>
            <strong class="metric-val code-mono">{{ measureCount }}</strong>
          </div>
        </div>
      </section>

      <!-- 筛选工具栏与表格卡片 -->
      <section class="table-container-card">
        <div class="filter-toolbar">
          <div class="filter-fields">
            <div class="filter-item">
              <span class="filter-label">关键字</span>
              <el-input
                v-model.trim="query.keyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="编码 / 名称 / 符号..."
                @keyup.enter.native="search"
              />
            </div>
            <div class="filter-item">
              <span class="filter-label">单位类型</span>
              <el-select v-model="query.unit_type" size="small" clearable placeholder="全部类型" @change="search">
                <el-option v-for="type in unitTypes" :key="type.value" :label="type.label" :value="type.value" />
              </el-select>
            </div>
            <div class="filter-item">
              <span class="filter-label">状态</span>
              <el-select v-model="query.status" size="small" clearable placeholder="全部状态" @change="search">
                <el-option label="正常启用" value="enabled" />
                <el-option label="已停用" value="disabled" />
              </el-select>
            </div>
          </div>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh-left" class="btn-theme-reset" @click="reset">重置</el-button>
          </div>
        </div>

        <div class="table-wrap">
          <el-table :key="compact ? 'compact' : 'full'" ref="table" v-loading="loading" :data="rows" border size="small" row-key="id" class="enterprise-table">
            <el-table-column key="code" prop="unit_code" :label="compact ? '单位 / 编码' : '单位编码'" min-width="98">
              <template slot-scope="{ row }">
                <div v-if="compact" class="unit-name-text">{{ row.unit_name }} · {{ row.symbol || '-' }}</div>
                <span class="code-mono unit-code-chip">{{ row.unit_code }}</span>
              </template>
            </el-table-column>
            <el-table-column key="name" v-if="!compact" prop="unit_name" label="单位名称" min-width="90">
              <template slot-scope="{ row }">
                <span class="unit-name-text">{{ row.unit_name }}</span>
              </template>
            </el-table-column>
            <el-table-column key="symbol" v-if="!compact" prop="symbol" label="单位符号" width="78" align="center">
              <template slot-scope="{ row }">
                <span class="symbol-badge code-mono">{{ row.symbol || row.unit_name || '-' }}</span>
              </template>
            </el-table-column>
            <el-table-column key="type" :label="compact ? '类型 / 精度' : '单位类型'" width="82" align="center">
              <template slot-scope="{ row }">
                <el-tag size="mini" type="info" effect="plain" class="type-tag">
                  {{ unitTypeText(row.unit_type) }}
                </el-tag>
                <div v-if="compact" class="unit-subtext">{{ row.allow_decimal ? row.decimal_places + ' 位小数' : '仅整数' }}</div>
              </template>
            </el-table-column>
            <el-table-column key="cutting" label="下料角色 / 折算因子" min-width="138">
              <template slot-scope="{ row }">
                <span>{{ cuttingRoleLabels[row.cutting_measure_role] || '无' }}</span>
                <i v-if="row.cutting_role_locked" class="el-icon-lock role-lock" :title="row.cutting_role_lock_reason" aria-label="下料角色已锁定" />
                <div v-if="cuttingMetricName(row.cutting_measure_role)" class="unit-subtext">
                  {{ factorText(row.cutting_metric_factor) || '—' }} {{ cuttingMetricName(row.cutting_measure_role) }}
                </div>
              </template>
            </el-table-column>
            <el-table-column key="precision" v-if="!compact" prop="decimal_places" label="数量精度" width="84" align="center">
              <template slot-scope="{ row }">
                <el-tag v-if="row.allow_decimal" size="mini" type="success" effect="plain" class="decimal-tag">{{ row.decimal_places }} 位小数</el-tag>
                <span v-else class="text-muted text-xs">仅整数</span>
              </template>
            </el-table-column>
            <el-table-column key="usage" :label="compact ? '使用数' : '使用对象数'" :width="compact ? 58 : 86" align="right">
              <template slot-scope="{ row }">
                <span class="code-mono usage-badge" :class="{ 'has-usage': usageCount(row) > 0 }">
                  {{ usageCount(row).toLocaleString() }}
                </span>
              </template>
            </el-table-column>
            <el-table-column key="status" label="状态" width="74" align="center">
              <template slot-scope="{ row }">
                <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'" effect="light" class="status-tag">
                  <i :class="row.status === 'enabled' ? 'el-icon-circle-check' : 'el-icon-circle-close'" />
                  {{ statusText(row.status) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column key="sort" v-if="!compact" prop="sort_order" label="排序" width="54" align="center">
              <template slot-scope="{ row }">
                <span class="code-mono sort-val">{{ row.sort_order }}</span>
              </template>
            </el-table-column>
            <el-table-column key="updated" :label="compact ? '排序 / 更新时间' : '更新时间'" :min-width="compact ? 104 : 132">
              <template slot-scope="{ row }">
                <div v-if="compact" class="code-mono sort-val">{{ row.sort_order }}</div>
                <span class="code-mono text-muted date-text">{{ formatDate(row.updated_at) }}</span>
              </template>
            </el-table-column>
            <el-table-column key="actions" v-if="canManage || canDelete" label="操作" :width="actionWidth" :fixed="compact ? false : 'right'" align="center">
              <template slot-scope="{ row }">
                <div class="row-actions">
                  <el-button v-if="canManage" type="text" size="mini" class="btn-action-edit" icon="el-icon-edit" @click="openEdit(row)">编辑</el-button>
                  <el-button
                    v-if="canManage"
                    type="text"
                    size="mini"
                    :class="row.status === 'enabled' ? 'btn-action-disable' : 'btn-action-enable'"
                    :icon="row.status === 'enabled' ? 'el-icon-video-pause' : 'el-icon-video-play'"
                    @click="toggleStatus(row)"
                  >
                    {{ row.status === 'enabled' ? '停用' : '启用' }}
                  </el-button>
                  <el-button
                    v-if="row.status !== 'enabled' && canDelete"
                    type="text"
                    size="mini"
                    class="btn-action-delete"
                    icon="el-icon-delete"
                    @click="deleteUnit(row)"
                  >
                    删除
                  </el-button>
                </div>
              </template>
            </el-table-column>
          </el-table>
        </div>

        <footer v-if="total !== null" class="pager-row">
          <span class="total-info">共 <strong>{{ total }}</strong> 条记录</span>
          <el-pagination
            background
            small
            layout="prev, pager, next, sizes, jumper"
            :current-page.sync="query.page"
            :page-size.sync="query.per_page"
            :page-sizes="[10, 20, 50, 100]"
            :total="total"
            @current-change="load"
            @size-change="sizeChange"
          />
        </footer>
      </section>
    </section>

    <!-- 单位新增 / 编辑弹窗 -->
    <el-dialog
      :title="form.id ? '编辑单位档案' : '新增计量单位'"
      :visible.sync="drawerVisible"
      width="640px"
      top="7vh"
      append-to-body
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
      :before-close="beforeClose"
      custom-class="base-archive-dialog"
      @closed="clearValidation"
    >
      <div class="dialog-header-banner">
        <i :class="form.cutting_role_locked ? 'el-icon-lock' : 'el-icon-c-scale-to-original'" class="banner-icon" />
        <div class="banner-text">
          <p class="banner-title">{{ form.cutting_role_locked ? '下料物理角色与换算因子已锁定' : (form.id ? '修改计量单位属性' : '创建全局通用计量单位') }}</p>
          <p class="banner-sub">{{ form.cutting_role_locked ? (form.cutting_role_lock_reason || '该单位已有业务引用，如需调整下料换算，请新建单位。') : '单位被业务引用后，下料物理角色与换算因子将锁定。' }}</p>
        </div>
      </div>

      <el-form ref="form" :model="form" :rules="rules" :disabled="saving" label-position="top" size="small" class="unit-dialog-form">
        <div class="form-grid-2col">
          <el-form-item label="单位编码" prop="unit_code">
            <el-input v-model.trim="form.unit_code" :disabled="!!form.id" placeholder="如 PCS、KG、SET" class="code-mono" />
            <div v-if="form.id" class="field-help">创建后不可修改</div>
          </el-form-item>

          <el-form-item label="单位名称" prop="unit_name">
            <el-input v-model.trim="form.unit_name" maxlength="50" show-word-limit placeholder="如 件、千克、套" />
          </el-form-item>
        </div>

        <div class="form-grid-2col">
          <el-form-item label="单位符号" prop="symbol">
            <el-input v-model.trim="form.symbol" maxlength="20" show-word-limit placeholder="打印与表单缩写，如 pcs、kg" class="code-mono" />
          </el-form-item>

          <el-form-item label="单位类型" prop="unit_type">
            <el-select v-model="form.unit_type" class="full">
              <el-option v-for="type in unitTypes" :key="type.value" :label="type.label" :value="type.value" />
            </el-select>
          </el-form-item>
        </div>

        <div class="form-grid-2col">
          <el-form-item label="下料物理角色" prop="cutting_measure_role">
            <el-select v-model="form.cutting_measure_role" class="full" :disabled="form.cutting_role_locked" @change="changeRole">
              <el-option v-for="(label, role) in cuttingRoleLabels" :key="role" :label="label" :value="role" />
            </el-select>
          </el-form-item>
          <el-form-item v-if="metricName" label="折合基准因子" prop="cutting_metric_factor">
            <el-input v-model.trim="form.cutting_metric_factor" inputmode="decimal" :disabled="form.cutting_role_locked" placeholder="正数，最多 8 位小数">
              <template slot="append">{{ metricName }}</template>
            </el-input>
            <div class="field-help">{{ factorHint }}</div>
          </el-form-item>
          <el-form-item v-else-if="form.cutting_role_locked" label="折合基准因子">
            <el-input disabled placeholder="该角色不使用换算因子" />
          </el-form-item>
        </div>

        <div class="form-grid-2col">
          <el-form-item label="允许小数">
            <div class="switch-box">
              <el-switch v-model="form.allow_decimal" active-color="#008b4b" @change="decimalToggle" />
              <span class="switch-tip">{{ form.allow_decimal ? '允许业务输入小数' : '仅允许录入整数' }}</span>
            </div>
          </el-form-item>

          <el-form-item label="小数保留位数" prop="decimal_places">
            <el-input-number v-model="form.decimal_places" :min="0" :max="6" :disabled="!form.allow_decimal" controls-position="right" class="full" />
            <div class="field-help">范围 0-6 位；不允许小数时固定为 0</div>
          </el-form-item>
        </div>

        <div class="form-grid-2col">
          <el-form-item label="显示排序" prop="sort_order">
            <el-input-number v-model="form.sort_order" :min="0" :max="999999" controls-position="right" class="full" />
            <div class="field-help">数值越小排在越前（默认 1）</div>
          </el-form-item>

          <el-form-item label="启用状态">
            <el-radio-group v-model="form.status" class="status-radio-group">
              <el-radio label="enabled">
                <span class="radio-label-text text-success"><i class="el-icon-circle-check" /> 正常启用</span>
              </el-radio>
              <el-radio label="disabled">
                <span class="radio-label-text text-muted"><i class="el-icon-circle-close" /> 停用</span>
              </el-radio>
            </el-radio-group>
          </el-form-item>
        </div>

        <el-form-item label="备注说明">
          <el-input v-model="form.remark" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="选填，补充说明该单位适用场景或换算规则..." />
        </el-form-item>
      </el-form>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="saving" @click="closeDrawer">取消</el-button>
        <el-button size="small" type="success" :loading="saving" class="btn-theme-create" @click="save">保存单位</el-button>
      </span>
    </el-dialog>
  </section>
</template>

<script>
import { erpDateTime } from '../../../utils/dateTime'
import { deleteEntity, disableEntity, enableEntity, listEntity, saveEntity } from '../../../api/erp/master'
import { cuttingRoleLabels, cuttingMetricName } from './cuttingRoles'

const validFactor = value => /^\d{1,10}(?:\.\d{1,8})?$/.test(value) && Number(value) > 0
const factorText = value => String(value ?? '').replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1')

const emptyForm = () => ({
  id: null,
  unit_code: '',
  unit_name: '',
  symbol: '',
  unit_type: 'quantity',
  cutting_measure_role: 'none',
  cutting_metric_factor: null,
  cutting_role_locked: false,
  cutting_role_lock_reason: '',
  allow_decimal: false,
  decimal_places: 0,
  sort_order: 1,
  is_base: false,
  status: 'enabled',
  remark: ''
})

export default {
  name: 'UnitList',
  props: {
    embedded: { type: Boolean, default: false },
    active: { type: Boolean, default: true }
  },
  data () {
    return {
      loading: false,
      saving: false,
      drawerVisible: false,
      rows: [],
      total: null,
      loadSequence: 0,
      stats: {},
      compact: window.innerWidth <= 1330,
      cuttingRoleLabels,
      query: { keyword: '', unit_type: '', status: '', page: 1, per_page: 10 },
      form: emptyForm(),
      unitTypes: [
        { value: 'quantity', label: '数量' },
        { value: 'weight', label: '重量' },
        { value: 'length', label: '长度' },
        { value: 'area', label: '面积' },
        { value: 'volume', label: '体积' },
        { value: 'time', label: '时间' }
      ],
      rules: {
        unit_code: [{ required: true, message: '请输入单位编码', trigger: 'blur' }],
        unit_name: [{ required: true, message: '请输入单位名称', trigger: 'blur' }],
        symbol: [{ required: true, message: '请输入单位符号', trigger: 'blur' }],
        unit_type: [{ required: true, message: '请选择单位类型', trigger: 'change' }],
        cutting_measure_role: [{ required: true, message: '请选择下料物理角色', trigger: 'change' }],
        cutting_metric_factor: [{
          required: true,
          trigger: 'blur',
          validator: (rule, value, callback) => {
            if (!this.metricName || validFactor(value)) return callback()
            callback(new Error('请输入正数，最多 10 位整数和 8 位小数'))
          }
        }],
        decimal_places: [{ required: true, message: '请设置小数位数', trigger: 'change' }],
        sort_order: [{ required: true, message: '请设置排序', trigger: 'change' }]
      }
    }
  },
  computed: {
    actionWidth () {
      return this.canDelete && this.rows.some(row => row.status !== 'enabled') ? 178 : 126
    },
    metricName () {
      return cuttingMetricName(this.form.cutting_measure_role)
    },
    factorHint () {
      if (this.form.unit_name && validFactor(this.form.cutting_metric_factor)) {
        return '1 ' + this.form.unit_name + ' = ' + factorText(this.form.cutting_metric_factor) + ' ' + this.metricName
      }
      return this.form.cutting_measure_role === 'length_measure'
        ? '例如，1 厘米 = 0.01 米'
        : '例如，1 平方厘米 = 0.0001 平方米'
    },
    canManage () {
      return this.$can('master.base_archive.create')
    },
    canDelete () {
      return this.$can('master.base_archive.delete')
    },
    enabledCount () {
      return this.stats.enabled ?? '—'
    },
    quantityCount () {
      return this.stats.quantity ?? '—'
    },
    measureCount () {
      return this.stats.measure ?? '—'
    }
  },
  created () {
    this.load()
  },
  watch: {
    compact () {
      this.layoutTable()
    },
    active (value) {
      if (value) this.layoutTable()
    }
  },
  mounted () {
    window.addEventListener('resize', this.resizeTable)
  },
  beforeDestroy () {
    this.loadSequence++
    window.removeEventListener('resize', this.resizeTable)
  },
  methods: {
    cuttingMetricName,
    factorText,
    changeRole () {
      this.form.cutting_metric_factor = null
      this.$nextTick(() => this.$refs.form.clearValidate('cutting_metric_factor'))
    },
    resizeTable () {
      const compact = window.innerWidth <= 1330
      if (compact !== this.compact) this.compact = compact
      else if (this.active) this.layoutTable()
    },
    layoutTable () {
      this.$nextTick(() => {
        if (this.$refs.table) this.$refs.table.doLayout()
      })
    },
    async load () {
      const sequence = ++this.loadSequence
      this.loading = true
      try {
        const { data } = await listEntity('units', { ...this.query, include_stats: 1 })
        if (sequence !== this.loadSequence) return
        if (!Number.isSafeInteger(data.total) || data.total < 0) throw new Error('单位总数无效')
        this.rows = data.data || []
        this.total = data.total
        this.stats = data.stats || {}
        this.$emit('count-updated', this.total)
      } catch (e) {
        if (sequence !== this.loadSequence) return
        this.rows = []
        this.total = null
        this.stats = {}
        this.$emit('count-updated', null)
        this.$message.error(e.userMessage || '单位列表加载失败')
      } finally {
        if (sequence === this.loadSequence) this.loading = false
      }
    },
    search () {
      this.query.page = 1
      this.load()
    },
    reset () {
      this.query = { keyword: '', unit_type: '', status: '', page: 1, per_page: this.query.per_page }
      this.load()
    },
    sizeChange () {
      this.query.page = 1
      this.load()
    },
    filterAll () {
      this.reset()
    },
    filterStatus (status) {
      this.query.status = status
      this.query.unit_type = ''
      this.search()
    },
    filterType (type) {
      this.query.unit_type = type
      this.query.status = ''
      this.search()
    },
    openCreate () {
      if (!this.canManage) return
      this.form = emptyForm()
      this.drawerVisible = true
      this.clearValidation()
    },
    openEdit (row) {
      if (!this.canManage) return
      this.form = {
        ...emptyForm(),
        ...row,
        cutting_metric_factor: factorText(row.cutting_metric_factor) || null,
        allow_decimal: !!row.allow_decimal,
        sort_order: Number(row.sort_order || 0)
      }
      this.drawerVisible = true
      this.clearValidation()
    },
    closeDrawer () {
      if (!this.saving) this.drawerVisible = false
    },
    clearValidation () {
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
    },
    beforeClose (done) {
      if (!this.saving) done()
    },
    decimalToggle (value) {
      if (!value) this.form.decimal_places = 0
    },
    save () {
      if (this.saving || !this.canManage) return
      this.$refs.form.validate(async valid => {
        if (!valid) return
        this.saving = true
        try {
          const payload = { ...this.form, decimal_places: this.form.allow_decimal ? this.form.decimal_places : 0 }
          delete payload.cutting_role_locked
          delete payload.cutting_role_lock_reason
          if (!this.metricName) payload.cutting_metric_factor = null
          await saveEntity('units', payload)
          this.$message.success('单位保存成功')
          this.drawerVisible = false
          await this.load()
        } catch (e) {
          this.$message.error(e.userMessage || '单位保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async toggleStatus (row) {
      if (!this.canManage) return
      const enabling = row.status !== 'enabled'
      try {
        await this.$confirm(
          enabling ? '确认启用该单位？' : '被业务引用的单位不能停用，确认继续检查并停用？',
          enabling ? '启用单位' : '停用单位',
          { type: 'warning' }
        )
        await (enabling ? enableEntity : disableEntity)('units', row.id)
        this.$message.success(enabling ? '单位已启用' : '单位已停用')
        await this.load()
      } catch (e) {
        if (e !== 'cancel') this.$message.error(e.userMessage || '操作失败')
      }
    },
    async deleteUnit (row) {
      if (!this.canDelete || row.status === 'enabled') return
      try {
        await this.$confirm(
          `确认删除单位 ${row.unit_code} / ${row.unit_name}？被商品、SKU、物料、换算或业务单据引用的单位不能删除。`,
          '删除单位',
          { type: 'warning', confirmButtonText: '确认删除' }
        )
        await deleteEntity('units', row.id)
        this.$message.success('单位已删除')
        await this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '单位删除失败')
      }
    },
    usageCount (row) {
      return (
        Number(row.items_count || 0) +
        Number(row.skus_count || 0) +
        Number(row.products_count || 0) +
        Number(row.purchase_conversions_count || 0)
      )
    },
    unitTypeText (value) {
      return (this.unitTypes.find(type => type.value === value) || {}).label || value || '-'
    },
    statusText (value) {
      return value === 'enabled' ? '启用' : '停用'
    },
    formatDate (value) {
      return value ? erpDateTime(value, 16) : '-'
    }
  }
}
</script>

<style scoped>
.unit-page {
  min-width: 0;
  color: #1f2937;
}

.unit-workspace {
  padding: 0;
}

/* 独立头部 */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  background: #ffffff;
  border-bottom: 1px solid #e2e8f0;
  border-radius: 8px 8px 0 0;
  margin-bottom: 16px;
}

.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
}

.head-icon {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
}

.head-actions {
  display: flex;
  align-items: center;
  gap: 10px;
}

/* 指标卡片网格 */
.metric-overview-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}

.metric-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 16px;
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.metric-card.is-filter {
  cursor: pointer;
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.metric-card.is-filter:hover {
  transform: translateY(-1px);
  border-color: #cbd5e1;
  box-shadow: 0 4px 8px rgba(0, 0, 0, 0.05);
}

.metric-card.active {
  border-color: #86efac;
  background: #f0fdf4;
}

.metric-icon-box {
  width: 40px;
  height: 40px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 19px;
  flex-shrink: 0;
}

.metric-card.is-filter .metric-icon-box {
  background: #f0fdf4;
  color: #008b4b;
}

.metric-measure .metric-icon-box {
  background: #f1f5f9;
  color: #64748b;
}

.metric-info {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.metric-label {
  font-size: 12px;
  color: #64748b;
}

.metric-val {
  font-size: 20px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.2;
}

.text-success {
  color: #008b4b !important;
}

/* 筛选与表格卡片 */
.table-container-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.filter-toolbar {
  padding: 14px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  background: #fafbfc;
  border-bottom: 1px solid #e2e8f0;
}

.filter-fields {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}

.filter-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-label {
  font-size: 12px;
  color: #64748b;
  white-space: nowrap;
}

.filter-item .el-input {
  width: 200px;
}

.filter-item .el-select {
  width: 130px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-left: auto;
}

/* 主题按钮 */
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

.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}

.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 表格主体 */
.table-wrap {
  width: 100%;
  overflow-x: auto;
}

.enterprise-table ::v-deep th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  font-size: 12px;
  padding: 9px 0;
}

.enterprise-table ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}

.unit-page .el-tag.el-tag--success {
  color: #008b4b;
  background-color: #f0fdf4;
  border-color: #bbf7d0;
}

.enterprise-table ::v-deep td {
  padding: 8px 0;
  font-size: 13px;
  color: #1e293b;
}

.enterprise-table ::v-deep .cell {
  padding-inline: 6px;
  overflow-wrap: anywhere;
}

.unit-subtext,
.role-lock {
  font-size: 12px;
  color: #64748b;
  font-variant-numeric: tabular-nums;
}

.role-lock {
  margin-left: 4px;
}

.code-mono {
  font-family: SFMono-Regular, Consolas, "Liberation Mono", Menlo, Courier, monospace;
  font-variant-numeric: tabular-nums;
}

.unit-code-chip {
  display: inline-block;
  padding: 2px 7px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  color: #0f172a;
  font-size: 12px;
  font-weight: 600;
}

.unit-name-text {
  font-weight: 600;
  color: #0f172a;
}

.symbol-badge {
  display: inline-block;
  padding: 1px 6px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  border-radius: 4px;
  font-size: 12px;
  color: #334155;
}

.usage-badge {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
}

.usage-badge.has-usage {
  color: #008b4b;
}

.sort-val {
  color: #64748b;
  font-size: 12px;
}

.date-text {
  font-size: 12px;
  word-break: normal;
  white-space: normal;
}

.text-muted {
  color: #94a3b8;
}

.text-xs {
  font-size: 11px;
}

.status-tag {
  border-radius: 4px;
  font-size: 12px;
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.type-tag,
.decimal-tag {
  border-radius: 4px;
  font-size: 11px;
}

/* 操作按钮 */
.row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}

.row-actions .el-button + .el-button {
  margin-left: 0;
}

.btn-action-edit {
  color: #008b4b !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-edit:hover {
  color: #00763f !important;
}

.btn-action-disable {
  color: #ca8a04 !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-disable:hover {
  color: #a16207 !important;
}

.btn-action-enable {
  color: #008b4b !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-enable:hover {
  color: #00763f !important;
}

.btn-action-delete {
  color: #ef4444 !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-delete:hover {
  color: #dc2626 !important;
}

/* 分页 */
.pager-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 12px 16px;
  background: #ffffff;
  border-top: 1px solid #f1f5f9;
}

.total-info {
  font-size: 13px;
  color: #64748b;
}

.total-info strong {
  color: #0f172a;
}

/* 弹窗设计 */
.dialog-header-banner {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 12px 14px;
  margin-bottom: 16px;
}

.banner-icon {
  font-size: 20px;
  color: #008b4b;
  margin-top: 2px;
  flex-shrink: 0;
}

.banner-title {
  margin: 0 0 3px;
  font-size: 13px;
  font-weight: 600;
  color: #166534;
}

.banner-sub {
  margin: 0;
  font-size: 12px;
  color: #15803d;
  line-height: 1.4;
}

.unit-dialog-form {
  padding: 4px 2px;
}

.form-grid-2col {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.form-grid-2col > .el-form-item {
  min-width: 0;
}

.full {
  width: 100%;
}

.field-help {
  margin-top: 3px;
  color: #64748b;
  font-size: 12px;
  overflow-wrap: anywhere;
  line-height: 1.3;
}

.switch-box {
  height: 32px;
  display: flex;
  align-items: center;
  gap: 10px;
}

.switch-tip {
  font-size: 12px;
  color: #475569;
}

.status-radio-group {
  height: 32px;
  display: flex;
  align-items: center;
  gap: 16px;
}

.status-radio-group ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 0 2px #008b4b;
}

.unit-dialog-form ::v-deep .el-input-number:not(.is-disabled) :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover {
  color: #008b4b;
}

.unit-dialog-form ::v-deep .el-input-number:not(.is-disabled) :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}

.radio-label-text {
  font-size: 13px;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}

/* 响应式断点适配 */
@media (max-width: 1180px) {
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .metric-overview-grid {
    grid-template-columns: 1fr;
  }

  .filter-toolbar {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-fields {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-item {
    width: 100%;
  }

  .filter-item .el-input,
  .filter-item .el-select {
    width: 100%;
    flex: 1;
  }

  .filter-actions {
    margin-left: 0;
    justify-content: flex-end;
    width: 100%;
  }

  .form-grid-2col {
    grid-template-columns: 1fr;
    gap: 0;
  }

  .pager-row {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
