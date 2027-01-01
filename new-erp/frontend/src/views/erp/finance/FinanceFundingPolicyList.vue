<template>
  <div class="funding-page">
    <div class="page-title">
      <div><h1>付款条件</h1><p>设置新订单的默认付款条件，按约定的收款门槛发货或提货。</p></div>
      <el-button v-if="canManage" class="primary" type="success" icon="el-icon-plus" @click="openCreate">新增付款条件</el-button>
    </div>
    <section class="filter-card">
      <label>编码 / 名称<el-input v-model.trim="query.keyword" clearable placeholder="请输入编码或名称" @keyup.enter.native="search" /></label>
      <label>状态<el-select v-model="query.status" clearable placeholder="全部状态"><el-option label="启用" value="enabled" /><el-option label="停用" value="disabled" /></el-select></label>
      <div class="filter-actions"><el-button class="primary" type="success" @click="search">查询</el-button><el-button @click="reset">重置</el-button></div>
    </section>
    <section class="table-card">
      <el-table v-loading="loading" :data="rows" border size="small" class="policy-table">
        <el-table-column label="名称 / 编码" min-width="158">
          <template slot-scope="{ row }">
            <strong>{{ row.policy_name }}</strong>
            <span class="subtext">{{ row.policy_code }}</span>
            <span v-if="row.remark" class="subtext">备注 · {{ row.remark }}</span>
          </template>
        </el-table-column>
        <el-table-column label="类型 / 默认定金" min-width="112">
          <template slot-scope="{ row }">{{ typeLabel(row.policy_type) }}<span v-if="row.policy_type !== 'full_prepay'" class="subtext">{{ depositText(row) }}</span></template>
        </el-table-column>
        <el-table-column label="发货条件" min-width="132"><template slot-scope="{ row }">{{ shipmentText(row) }}</template></el-table-column>
        <el-table-column label="默认" width="62" align="center">
          <template slot-scope="{ row }"><el-tag v-if="row.is_default" type="success" size="mini">默认</el-tag><span v-else>—</span></template>
        </el-table-column>
        <el-table-column label="状态" width="64" align="center"><template slot-scope="{ row }"><el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'">{{ row.status === 'enabled' ? '启用' : '停用' }}</el-tag></template></el-table-column>
        <el-table-column v-if="canManage" label="操作" width="106" align="center">
          <template slot-scope="{ row }">
            <el-button type="text" class="success-text" @click="openEdit(row)">编辑</el-button>
            <el-button type="text" :disabled="row.is_default" :title="row.is_default ? '请先将其他启用中的付款条件设为默认后再停用' : ''" :class="row.status === 'enabled' ? 'danger-text' : 'success-text'" @click="toggle(row)">{{ row.status === 'enabled' ? '停用' : '启用' }}</el-button>
          </template>
        </el-table-column>
      </el-table>
      <el-pagination background layout="total, sizes, prev, pager, next" :pager-count="5"
          :page-sizes="[10, 20, 50, 100]" :page-size="pageSize"
          @size-change="size => { pageSize = size; search() }"
          :current-page="page" :total="total" @current-change="p => { page = p; load() }" />
    </section>

    <el-dialog :title="form.id ? '编辑付款条件' : '新增付款条件'" :visible.sync="dialog" width="560px" custom-class="funding-dialog" :close-on-click-modal="false">
      <el-form label-width="96px" size="small">
        <el-form-item label="编码" required><el-input v-model.trim="form.policy_code" :disabled="!!form.id" maxlength="60" placeholder="字母、数字、下划线，例如 DEPOSIT_30" /></el-form-item>
        <el-form-item label="名称" required><el-input v-model.trim="form.policy_name" maxlength="120" placeholder="例如：定金 30%" /></el-form-item>
        <el-form-item label="类型" required>
          <el-select v-model="form.policy_type" style="width:100%" @change="onTypeChange"><el-option v-for="t in types" :key="t.value" :label="t.label" :value="t.value" /></el-select>
        </el-form-item>
        <template v-if="form.policy_type !== 'full_prepay'">
          <el-form-item label="定金算法" required>
            <el-radio-group v-model="form.production_threshold_type"><el-radio label="ratio">按比例</el-radio><el-radio label="amount">按金额</el-radio></el-radio-group>
          </el-form-item>
          <el-form-item :label="form.production_threshold_type === 'ratio' ? '定金比例' : '定金金额'" required>
            <el-input-number v-if="form.production_threshold_type === 'ratio'" v-model="form.threshold" :min="0" :max="100" :precision="2" controls-position="right" />
            <el-input v-else v-model.trim="form.threshold" inputmode="decimal" placeholder="按订单币种填写" @blur="form.threshold = settlementAmount(form.threshold) || form.threshold" />
            <span v-if="form.production_threshold_type === 'ratio'" class="unit">% 净应收</span>
          </el-form-item>
        </template>
        <el-form-item label="发货条件">
          <el-switch v-model="form.shipment_requires_full_payment" :disabled="form.policy_type === 'full_prepay'" active-text="发货前须收齐全款" active-color="#008b4b" />
          <p class="hint">{{ shipmentHint }}</p>
        </el-form-item>
        <el-form-item label="设为默认">
          <el-switch v-model="form.is_default" :disabled="form.wasDefault || form.status !== 'enabled'" active-color="#008b4b" />
          <p class="hint">{{ defaultHint }}</p>
        </el-form-item>
        <el-form-item label="备注"><el-input v-model.trim="form.remark" type="textarea" :rows="2" maxlength="1000" /></el-form-item>
      </el-form>
      <span slot="footer"><el-button @click="dialog = false">取消</el-button><el-button class="primary" type="success" :loading="saving" @click="save">保存</el-button></span>
    </el-dialog>
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { formatMoney as displayMoney, settlementAmount } from '../../../utils/money.js'
import { listFundingPolicies, createFundingPolicy, updateFundingPolicy, setFundingPolicyStatus } from '../../../api/erp/finance'

const TYPES = [
  { value: 'full_prepay', label: '全额付款' }, { value: 'deposit_production', label: '定金付款' },
  { value: 'installment_contract', label: '分期合同' }, { value: 'custom_threshold', label: '自定义定金' }
]
const blank = () => ({
  id: null, policy_code: '', policy_name: '', policy_type: 'deposit_production',
  production_threshold_type: 'ratio', threshold: 30, shipment_requires_full_payment: true,
  status: 'enabled', is_default: false, wasDefault: false, remark: '', business_version: 1
})

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading && !this.saving) this.load()
  })],
  name: 'FinanceFundingPolicyList',
  data: () => ({ loading: false, saving: false, rows: [], total: 0, page: 1, pageSize: 10, query: { keyword: '', status: '' }, dialog: false, form: blank(), types: TYPES }),
  computed: {
    canManage() { return this.$can('sales_order.funding_policy.manage') },
    shipmentHint() {
      if (this.form.policy_type === 'full_prepay') return '全额付款须收齐全款，不能开启账期发货。'
      if (this.form.shipment_requires_full_payment) return '关闭后允许按约定定金账期发货。'
      return Number(this.form.threshold) === 0
        ? '默认无需预收即可账期发货，发货后仍需收回款项。'
        : '收齐约定定金即可账期发货，发货后仍需收回尾款。'
    },
    defaultHint() {
      if (this.form.status !== 'enabled') return '请先启用此付款条件。'
      if (this.form.wasDefault) return '当前为默认付款条件。要更换，请将其他启用中的付款条件设为默认。'
      return '设为默认后，新订单将自动选用此条件，已确认订单不受影响。'
    }
  },
  created() { this.load() },
  methods: {
    settlementAmount,
    typeLabel(v) { return (TYPES.find(t => t.value === v) || {}).label || v },
    depositText(row) {
      if (row.policy_type === 'full_prepay') return '—'
      const v = Number(row.production_threshold_value || 0)
      if (row.production_threshold_type === 'ratio') return `净应收 ${Number((v * 100).toFixed(2))}%`
      return `${displayMoney(v)}（订单币种）`
    },
    shipmentText(row) {
      if (row.policy_type === 'full_prepay' || row.shipment_requires_full_payment !== false) return '发运前须收齐全款'
      return Number(row.production_threshold_value) === 0 ? '0 门槛直接账期发货' : '收齐约定定金后允许账期发货'
    },
    onTypeChange(type) {
      if (type === 'full_prepay') this.form.shipment_requires_full_payment = true
    },
    async load() {
      const request = this._listRequest = {}
      this.loading = true
      try {
        const params = { ...this.query, page: this.page, per_page: this.pageSize }
        Object.keys(params).forEach(k => { if (params[k] === '') delete params[k] })
        const { data } = await listFundingPolicies(params)
        if (request !== this._listRequest) return
        this.rows = data.data || []
        this.total = data.total || 0
      } catch (e) {
        if (request !== this._listRequest) return
        this.$message.error(e.userMessage || '付款条件加载失败')
      } finally {
        if (request === this._listRequest) this.loading = false
      }
    },
    search() { this.page = 1; this.load() },
    reset() { this.query = { keyword: '', status: '' }; this.search() },
    openCreate() { this.form = blank(); this.dialog = true },
    openEdit(row) {
      const v = Number(row.production_threshold_value || 0)
      this.form = { id: row.id, policy_code: row.policy_code, policy_name: row.policy_name, policy_type: row.policy_type,
        production_threshold_type: row.production_threshold_type || 'ratio', threshold: row.production_threshold_type === 'ratio' ? Number((v * 100).toFixed(2)) : settlementAmount(row.production_threshold_value),
        shipment_requires_full_payment: row.policy_type === 'full_prepay' || row.shipment_requires_full_payment !== false,
        status: row.status, is_default: !!row.is_default, wasDefault: !!row.is_default,
        remark: row.remark || '', business_version: row.business_version || 1 }
      this.dialog = true
    },
    async save() {
      const f = this.form
      if (!f.id && !/^[A-Za-z0-9_-]+$/.test(f.policy_code)) return this.$message.warning('编码只能用字母、数字、下划线或短横线')
      if (!f.policy_name) return this.$message.warning('请填写名称')
      const full = f.policy_type === 'full_prepay'
      const deposit = settlementAmount(f.threshold)
      if (!full && f.production_threshold_type === 'ratio' && (!deposit || Number(f.threshold) < 0 || Number(f.threshold) > 100)) return this.$message.warning('请填写有效的定金比例（0% 至 100%）')
      if (!full && f.production_threshold_type === 'amount' && (!deposit || Number(deposit) < 0 || Number(deposit) > 999999999)) return this.$message.warning('请填写有效的定金金额（0 至 999999999）')
      const payload = {
        policy_name: f.policy_name, policy_type: f.policy_type,
        production_threshold_type: full ? 'ratio' : f.production_threshold_type,
        production_threshold_value: full ? 1 : (f.production_threshold_type === 'ratio' ? Number((f.threshold / 100).toFixed(6)) : deposit),
        shipment_requires_full_payment: full || f.shipment_requires_full_payment, is_default: f.is_default, remark: f.remark || null
      }
      this.saving = true
      try {
        if (f.id) await updateFundingPolicy(f.id, { ...payload, expected_version: f.business_version })
        else await createFundingPolicy({ ...payload, policy_code: f.policy_code })
        this.$message.success('付款条件已保存')
        this.dialog = false
        this.load()
      } catch (e) {
        this.$message.error(e.userMessage || '保存失败')
      } finally {
        this.saving = false
      }
    },
    async toggle(row) {
      const next = row.status === 'enabled' ? 'disabled' : 'enabled'
      try {
        if (next === 'disabled') await this.$confirm('停用后新订单不能再选这个付款条件，已下的订单不受影响。', '停用付款条件', { type: 'warning' })
        await setFundingPolicyStatus(row.id, { status: next, expected_version: row.business_version || 1 })
        this.$message.success(next === 'enabled' ? '已启用' : '已停用')
        this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '操作失败')
      }
    }
  }
}
</script>

<style scoped>
.funding-page { padding: 26px 26px 40px; background: #f7f9fb; min-height: calc(100vh - 64px); box-sizing: border-box; color: #202938; }
.page-title { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; margin: 0 0 20px; }
.page-title h1 { margin: 0 0 7px; font-size: 27px; line-height: 1.25; color: #151d2b; }
.page-title p { margin: 0; font-size: 14px; color: #728095; }
.primary {
  background: #008b4b;
  border-color: #008b4b;
}

.funding-page ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 0 2px #008b4b;
}

.funding-page ::v-deep .el-input-number__decrease:hover:not(.is-disabled),
.funding-page ::v-deep .el-input-number__increase:hover:not(.is-disabled) {
  color: #008b4b;
}

.funding-page ::v-deep .el-input-number__decrease:hover:not(.is-disabled) ~ .el-input .el-input__inner:not(.is-disabled),
.funding-page ::v-deep .el-input-number__increase:hover:not(.is-disabled) ~ .el-input .el-input__inner:not(.is-disabled) {
  border-color: #008b4b;
}

.filter-card, .table-card { background: #fff; border: 1px solid #e0e6ee; border-radius: 6px; box-shadow: 0 2px 6px rgba(16, 24, 40, .04); }
.filter-card { display: grid; grid-template-columns: repeat(3, minmax(150px, 1fr)); gap: 18px 40px; padding: 20px 24px; margin-bottom: 10px; }
.filter-card label { display: block; font-size: 14px; font-weight: 600; color: #343d4a; }
.filter-card .el-input, .filter-card .el-select { width: 100%; display: block; margin-top: 7px; }
.filter-actions { display: flex; align-items: flex-end; gap: 12px; }
.table-card { padding: 14px 14px 16px; }
.policy-table { width: 100%; }
.el-pagination { margin: 18px 4px 0; text-align: right; }
.unit { margin-left: 8px; color: #728095; }
.hint {
  color: #64748b;
  font-size: 12px;
  margin: 2px 0 0;
  line-height: 1.5;
}
.subtext {
  display: block;
  color: #64748b;
  font-size: 12px;
  word-break: normal;
  overflow-wrap: anywhere;
}
.funding-page ::v-deep .funding-dialog .el-switch__label.is-active {
  color: #008b4b;
}
.funding-page ::v-deep .funding-dialog .el-dialog__body {
  padding-block: 14px 0;
}
.danger-text:not(.is-disabled) { color: #dc2626; }
.success-text {
  color: #008b4b;
}
@media (max-width: 1080px) {
  .funding-page {
    padding: 18px 12px;
  }
  .filter-card {
    grid-template-columns: repeat(2, minmax(0, 1fr)) auto;
    padding: 16px;
    gap: 16px;
  }
  .table-card {
    padding-inline: 8px;
  }
  .policy-table ::v-deep .cell {
    padding-inline: 6px;
  }
}
@media (max-width: 820px) {
  .filter-card { grid-template-columns: 1fr; padding: 16px; }
  .el-pagination {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 6px 0;
  }
  ::v-deep .funding-dialog { width: 94% !important; }
}
@media (max-width: 560px) {
  .page-title { flex-direction: column; }
}
</style>
