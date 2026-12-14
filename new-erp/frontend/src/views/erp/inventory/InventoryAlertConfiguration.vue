<template>
  <section class="alert-config" v-loading="loading || saving">
    <el-result v-if="!canConfigure" icon="warning" title="当前账号无库存预警配置权限">
      <el-button v-if="$can('inventory.alert.view')" slot="extra" @click="$router.push('/inventory/alerts')">返回预警列表</el-button>
    </el-result>
    <header v-else class="heading">
      <div>
        <h1>库存预警配置 <el-tag v-if="hasDraft" size="mini" type="warning">未发布草稿</el-tag></h1>
        <p>为库存物料设置公司默认阈值，并可按仓库设置覆盖规则。</p>
      </div>
      <div>
        <el-button @click="$router.push('/inventory/alerts')">返回预警列表</el-button>
        <el-button :disabled="!item.id" :loading="saving" @click="save(false)">保存草稿</el-button>
        <el-button type="success" :disabled="!item.id" :loading="saving" @click="save(true)">保存并发布</el-button>
      </div>
    </header>
    <el-alert v-if="canConfigure" title="预警按实际可用库存计算，已启用的仓库规则优先。保存草稿不影响当前预警，发布后重新计算。" type="info" :closable="false" show-icon />
    <section v-if="canConfigure" class="grid">
      <section class="card item">
        <h2>物料基础信息</h2>
        <dl>
          <dt>物料编码</dt><dd>{{ item.item_code || '-' }}</dd>
          <dt>物料名称</dt><dd>{{ item.item_name || '-' }}</dd>
          <dt>物料类目</dt><dd>{{ item.category && item.category.category_name || '-' }}</dd>
          <dt>基本单位</dt><dd>{{ item.unit && (item.unit.symbol || item.unit.unit_name) || '-' }}</dd>
          <dt>库存管理</dt><dd><el-tag size="mini" type="success">{{ item.is_stock_item ? '是' : '否' }}</el-tag></dd>
        </dl>
        <el-button type="text" icon="el-icon-arrow-right" :disabled="!item.id" @click="$router.push(`/inventory/balances?item_id=${item.id}`)">查看库存余额</el-button>
      </section>
      <section class="card form">
        <h2>公司默认预警阈值</h2>
        <div class="switch-line">
          <span>启用库存预警</span>
          <el-switch v-model="form.enabled" active-color="#008b4b" active-text="启用" inactive-text="停用" />
        </div>
        <div class="thresholds">
          <label>最低库存<el-input-number v-model="form.min_stock" :min="0" controls-position="right" /><small>{{ unit }}</small></label>
          <label>安全库存<el-input-number v-model="form.safety_stock" :min="0" controls-position="right" /><small>{{ unit }}</small></label>
          <label>最高库存<el-input-number v-model="form.max_stock" :min="0" controls-position="right" /><small>{{ unit }}</small></label>
          <label>建议补货数量<el-input-number v-model="form.suggested_replenishment_qty" :min="0" controls-position="right" /><small>{{ unit }}</small></label>
        </div>
        <div class="rule">
          <h3>仓库覆盖规则 <el-button type="text" icon="el-icon-plus" @click="addOverride">新增仓库规则</el-button></h3>
          <el-table :data="overrides" border size="small">
            <el-table-column label="仓库" min-width="155">
              <template slot-scope="{ row }">
                <paged-record-select v-model="row.warehouse_id" entity="warehouses" :selected-rows="row.warehouse ? [row.warehouse] : []" title="选择仓库" placeholder="请选择" />
              </template>
            </el-table-column>
            <el-table-column label="最低库存" min-width="120">
              <template slot-scope="{ row }"><el-input-number v-model="row.min_stock" :min="0" controls-position="right" /></template>
            </el-table-column>
            <el-table-column label="安全库存" min-width="120">
              <template slot-scope="{ row }"><el-input-number v-model="row.safety_stock" :min="0" controls-position="right" /></template>
            </el-table-column>
            <el-table-column label="最高库存" min-width="120">
              <template slot-scope="{ row }"><el-input-number v-model="row.max_stock" :min="0" controls-position="right" /></template>
            </el-table-column>
            <el-table-column label="建议补货" min-width="120">
              <template slot-scope="{ row }"><el-input-number v-model="row.suggested_replenishment_qty" :min="0" controls-position="right" /></template>
            </el-table-column>
            <el-table-column label="启用" width="70" align="center">
              <template slot-scope="{ row }"><el-switch v-model="row.enabled" active-color="#008b4b" aria-label="启用仓库覆盖规则" /></template>
            </el-table-column>
            <el-table-column label="操作" width="74">
              <template slot-scope="{ $index }"><el-button type="text" class="danger" @click="overrides.splice($index, 1)">删除</el-button></template>
            </el-table-column>
          </el-table>
        </div>
        <p class="state"><i class="el-icon-info" /> 可用库存≤最低库存为严重低库存，≤安全库存为低库存，超过最高库存为超储，恢复后自动解除。</p>
      </section>
      <section class="card check">
        <h2>保存前检查</h2>
        <ul>
          <li :class="item.id ? 'yes' : 'no'"><i class="el-icon-circle-check" />已选择库存物料</li>
          <li :class="valid ? 'yes' : 'no'"><i class="el-icon-circle-check" />阈值关系有效</li>
          <li class="yes"><i class="el-icon-circle-check" />仓库覆盖优先级明确</li>
          <li class="yes"><i class="el-icon-circle-check" />预警状态变更会保存历史</li>
        </ul>
        <div class="states">
          <h3>状态与通知</h3>
          <p><el-tag type="warning" size="mini">低库存</el-tag> 可用库存 ≤ 安全库存</p>
          <p><el-tag type="danger" size="mini">缺货</el-tag> 可用库存 = 0</p>
          <p><el-tag type="info" size="mini">超储</el-tag> 可用库存 ＞ 最高库存</p>
          <p><el-tag type="success" size="mini">恢复</el-tag> 状态恢复正常后通知</p>
        </div>
      </section>
    </section>
  </section>
</template>
<script>
import { getInventoryAlertPolicy, saveInventoryAlertPolicyBatch } from '@/api/erp/inventory'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { policyForm, readPolicyEditor, validPolicyForm, policyBatchPayload } from './inventoryAlertPolicyForm'

export default {
  name: 'InventoryAlertConfiguration',
  components: { PagedRecordSelect },
  data: () => ({ loading: false, saving: false, item: {}, form: policyForm(), overrides: [], warehouseIds: [], hasDraft: false }),
  computed: {
    canConfigure() { return this.$can('inventory.alert.view') && this.$can('inventory.alert.configure') },
    unit() { return this.item.unit && (this.item.unit.symbol || this.item.unit.unit_name) || 'PCS' },
    valid() {
      return validPolicyForm(this.form) && this.overrides.every(validPolicyForm)
    }
  },
  created() { this.init() },
  methods: {
    async init() {
      if (!this.canConfigure) return
      this.loading = true
      try {
        if (this.$route.query.item_id) await this.load(this.$route.query.item_id)
      } catch (e) {
        this.$message.error(e.userMessage || '预警配置加载失败')
      } finally {
        this.loading = false
      }
    },
    async load(id) {
      if (!this.canConfigure) return
      const r = await getInventoryAlertPolicy(id)
      const editor = readPolicyEditor(r.data.editor)
      this.item = r.data.item || {}
      this.form = editor.company
      this.overrides = editor.overrides
      this.warehouseIds = editor.warehouseIds
      this.hasDraft = editor.hasDraft
    },
    addOverride() {
      if (this.canConfigure) this.overrides.push({ ...policyForm(), warehouse_id: null })
    },
    async save(activate) {
      if (!this.canConfigure || !this.item.id || this.loading || this.saving) return
      if (activate && !this.valid) return this.$message.error('请检查所有启用规则的库存阈值和建议补货数量。')
      this.saving = true
      try {
        const payload = policyBatchPayload(this.form, this.overrides, this.warehouseIds, activate)
        const result = await saveInventoryAlertPolicyBatch(this.item.id, payload)
        this.$message.success(result.data.message)
        this.hasDraft = !activate
        this.warehouseIds = this.overrides.map(row => Number(row.warehouse_id))
        if (!activate) this.warehouseIds.push(...payload.removed_warehouse_ids)
      } catch (e) {
        this.$message.error(e.userMessage || '保存失败')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>
<style scoped>
.alert-config {
  min-width:0;
  max-width:100%;
  min-height:calc(100vh - 52px);
  padding:22px 24px;
  background:#f7f9fb;
  color:#172033;
  box-sizing:border-box;
}
.heading {
  display:flex;
  flex-wrap:wrap;
  justify-content:space-between;
  gap:20px;
  margin-bottom:16px;
}
.heading>div:last-child {
  display:flex;
  flex-wrap:wrap;
  gap:10px;
}
.heading h1 {
  margin:0 0 7px;
  font-size:28px;
}
.heading p {
  margin:0;
  color:#6d798a;
  font-size:14px;
}
.heading .el-button {
  height:40px;
  margin-left:0;
}
.heading .el-button--success {
  background:#008b4b;
  border-color:#008b4b;
}
.el-alert {
  margin-bottom:14px;
  border:1px solid #bbf7d0;
  background:#f0fdf4;
}
.grid {
  display:grid;
  grid-template-columns:230px minmax(0,1fr) 240px;
  gap:14px;
}
.card {
  min-width:0;
  box-sizing:border-box;
  padding:18px;
  border:1px solid #e1e7ee;
  border-radius:7px;
  background:#fff;
}
.card h2 {
  margin:0 0 17px;
  font-size:17px;
}
.item dl {
  display:grid;
  grid-template-columns:82px minmax(0,1fr);
  gap:18px 8px;
  margin:0;
  padding:13px 0 20px;
  border-top:1px solid #e8edf2;
}
.item dt {
  color:#6d798a;
}
.item dd {
  margin:0;
  word-break:break-word;
}
.item>.el-button {
  padding:0;
  color:#008b4b;
}
.switch-line {
  display:flex;
  flex-wrap:wrap;
  gap:8px;
  justify-content:space-between;
  padding:14px 0 18px;
  border-top:1px solid #e8edf2;
  font-size:14px;
}
.thresholds {
  display:grid;
  grid-template-columns:repeat(4,minmax(0,1fr));
  gap:12px;
}
.thresholds label {
  min-width:0;
  position:relative;
  display:flex;
  flex-direction:column;
  gap:7px;
  font-size:13px;
}
.thresholds .el-input-number {
  width:100%;
}
.thresholds small {
  text-align:right;
  color:#788595;
  pointer-events:none;
}
.rule {
  min-width:0;
  overflow-x:auto;
  margin-top:18px;
}
.rule h3 {
  display:flex;
  flex-wrap:wrap;
  justify-content:space-between;
  align-items:center;
  font-size:15px;
  margin:0 0 11px;
}
.rule h3 .el-button {
  color:#008b4b;
}
.rule ::v-deep .el-input-number {
  width:100%;
}
.rule ::v-deep .el-table__body-wrapper {
  overflow-x:auto;
}
.danger {
  color:#e24242;
}
.state {
  margin:17px 0 0;
  padding:10px 12px;
  border:1px solid #bbf7d0;
  border-radius:5px;
  background:#f0fdf4;
  color:#00763f;
  font-size:12px;
}
.state i {
  font-size:16px;
  margin-right:4px;
}
.check ul {
  padding:0;
  margin:0;
  list-style:none;
}
.check li {
  padding:11px 0;
  border-bottom:1px solid #e8edf2;
  font-size:13px;
}
.check li i {
  font-size:18px;
  margin-right:7px;
}
.yes {
  color:#008b4b;
}
.no {
  color:#e24242;
}
.states {
  margin-top:18px;
  border:1px solid #e1e7ee;
  border-radius:5px;
  padding:12px;
}
.states h3 {
  margin:0 0 12px;
  font-size:15px;
}
.states p {
  margin:9px 0;
  font-size:12px;
}
@media(max-width:1480px) {
  .thresholds {
    grid-template-columns:repeat(2,minmax(0,1fr));
  }
}
@media(max-width:1410px) {
  .grid {
    grid-template-columns: 220px minmax(0, 1fr);
  }
  .check {
    grid-column: 1 / -1;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 18px;
  }
  .check h2 {
    grid-column: 1 / -1;
  }
  .states {
    margin-top: 0;
  }
}
@media(max-width:1180px) {
  .grid {
    grid-template-columns:minmax(0,1fr);
  }
}
@media(max-width:720px) {
  .check {
    grid-template-columns: minmax(0, 1fr);
    row-gap: 12px;
  }
  .alert-config {
    padding:16px 12px;
  }
  .heading {
    display:block;
  }
  .heading>div:last-child {
    margin-top:12px;
  }
  .thresholds {
    grid-template-columns:minmax(0,1fr);
  }
}
</style>
