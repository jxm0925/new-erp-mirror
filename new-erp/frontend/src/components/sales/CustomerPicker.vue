<template>
  <el-dialog class="customer-picker-dialog" title="选择客户" :visible.sync="visible" width="920px" append-to-body>
    <div class="picker-filters">
      <el-input
        v-model="query.keyword"
        size="small"
        clearable
        placeholder="客户名称 / 联系人 / 电话 / 地址"
        @keyup.enter.native="search"
      />
      <el-select v-model="query.customer_kind" size="small" clearable placeholder="客户类型" class="kind-select" @change="search">
        <el-option label="全部类型" value="" />
        <el-option label="个人" value="individual" />
        <el-option label="企业" value="enterprise" />
      </el-select>
      <el-select v-model="query.status" size="small" clearable placeholder="客户状态" class="status-select" @change="search">
        <el-option label="全部状态" value="" />
        <el-option label="启用" value="enabled" />
        <el-option v-if="opportunityPicker" label="潜在" value="potential" />
        <el-option label="停用" value="disabled" />
      </el-select>
      <div class="filter-actions">
        <el-button size="small" type="success" icon="el-icon-search" @click="search">查询</el-button>
        <el-button
          v-if="!$can || $can('sales.customer.create')"
          size="small"
          type="success"
          icon="el-icon-plus"
          class="btn-emerald-primary"
          @click="openCreateCustomer"
        >
          新增客户
        </el-button>
      </div>
    </div>

    <el-table
      v-loading="loading"
      :data="rows"
      border
      size="mini"
      height="420"
      highlight-current-row
      @row-click="selectRow"
      @row-dblclick="confirm"
    >
      <el-table-column width="48" align="center">
        <template slot-scope="{row}"><el-radio v-model="currentId" :label="row.id" :disabled="!isSelectable(row)">&nbsp;</el-radio></template>
      </el-table-column>
      <el-table-column label="客户类型" width="82" align="center">
        <template slot-scope="{row}">
          <span :class="['kind-badge', row.customer_kind === 'enterprise' ? 'kind-enterprise' : 'kind-individual']">
            {{ row.customer_kind === 'enterprise' ? '企业' : '个人' }}
          </span>
        </template>
      </el-table-column>
      <el-table-column prop="customer_name" label="客户名称" min-width="170" />
      <el-table-column label="所属部门 / 负责销售" min-width="150">
        <template slot-scope="{row}">{{ row.owner_department_name || '—' }} / {{ row.owner_name || '暂无' }}</template>
      </el-table-column>
      <el-table-column label="联系人" min-width="150">
        <template slot-scope="{row}">
          <span v-if="row.visible">{{ row.contact_name || '—' }} {{ row.contact_phone || '' }}</span>
          <span v-else class="muted">其他部门客户，无权查看</span>
        </template>
      </el-table-column>
      <el-table-column label="收货地址" min-width="200">
        <template slot-scope="{row}">{{ row.visible ? (row.full_address || '—') : '—' }}</template>
      </el-table-column>
      <el-table-column label="状态" width="80" align="center">
        <template slot-scope="{row}">
          <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'">{{ statusText(row.status) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column v-if="!opportunityPicker" label="操作" width="100">
        <template slot-scope="{row}"><el-button v-if="row.visible === false && ['enabled', 'potential'].includes(row.status)" type="text" size="mini" @click.stop="requestCollaboration(row)">申请协作</el-button></template>
      </el-table-column>
    </el-table>

    <div v-if="opportunityPicker" class="picker-hint">仅有协作权限的客户不能直接新建商机。可选择有权办理的启用或潜在客户。</div>
    <div v-else class="picker-hint">搜索范围为全公司客户；其他部门负责的客户只显示名称、部门和负责销售，可申请协作后选用。停用客户不可选。</div>
    <div class="picker-footer">
      <el-pagination
        layout="total, sizes, prev, pager, next"
        :total="page.total"
        :page-size.sync="query.per_page"
        :current-page.sync="query.page"
        :page-sizes="[10, 20, 50]"
        @size-change="search"
        @current-change="load"
      />
      <div class="footer-buttons">
        <el-button size="small" @click="visible = false">取消</el-button>
        <el-button size="small" type="success" :disabled="loading || !isSelectable(current)" @click="confirm">确定选择</el-button>
      </div>
    </div>

    <!-- 新增客户抽屉 -->
    <customer-drawer ref="customerDrawer" confirm-text="保存并选择" @saved="handleCustomerCreated" />
    <crm-identity-review-dialog v-if="visible" :key="openSession" ref="identityReview" />
  </el-dialog>
</template>

<script>
import { listSalesCustomers } from '@/api/erp/sales'
import { statusText } from '@/utils/erpStatus'
import CustomerDrawer from '@/components/sales/CustomerDrawer.vue'
import CrmIdentityReviewDialog from '@/components/crm/CrmIdentityReviewDialog.vue'

export default {
  name: 'CustomerPicker',
  components: { CustomerDrawer, CrmIdentityReviewDialog },
  props: { scene: { type: String, default: '' } },
  data: () => ({
    visible: false,
    loading: false,
    rows: [],
    current: null,
    openSession: 0,
    requestSequence: 0,
    query: { keyword: '', customer_kind: '', status: 'enabled', picker: 1, page: 1, per_page: 10 },
    page: { total: 0 }
  }),
  computed: {
    opportunityPicker() { return this.scene === 'opportunity_create' },
    currentId: {
      get() { return this.current && this.current.id },
      set(id) { this.current = this.rows.find(row => row.id === id) || null }
    }
  },
  watch: { visible(value) { if (!value) this.openSession += 1 } },
  methods: {
    statusText,
    selectRow(row) {
      this.current = this.isSelectable(row) ? row : null
    },
    async open() {
      this.openSession += 1
      this.visible = true
      this.current = null
      await this.search()
    },
    search() {
      this.query.page = 1
      return this.load()
    },
    async load() {
      const session = this.openSession
      const sequence = ++this.requestSequence
      if (this.opportunityPicker) this.current = null
      this.loading = true
      try {
        const { data } = await listSalesCustomers(this.opportunityPicker ? { ...this.query, scene: this.scene } : this.query)
        if (!this.visible || session !== this.openSession || sequence !== this.requestSequence) return
        this.rows = data.data || []
        this.page = { total: data.total || 0 }
      } catch (err) {
        if (!this.visible || session !== this.openSession || sequence !== this.requestSequence) return
        if (this.opportunityPicker) {
          this.rows = []
          this.page = { total: 0 }
        }
        this.$message.error('客户列表加载失败')
      } finally {
        if (session === this.openSession && sequence === this.requestSequence) this.loading = false
      }
    },
    isSelectable(customer) {
      if (this.opportunityPicker && (!customer || customer.selectable !== true || !(customer.abilities || {}).opportunity_create_relation)) return false
      return !!customer && customer.visible !== false && customer.selectable !== false && !(customer.abilities && customer.abilities.select === false) && ['enabled', 'potential'].includes(customer.status)
    },
    requestCollaboration(row) {
      this.$refs.identityReview.openRequest({ purpose: 'collaboration', subject_type: 'customer', subject_id: null,
        target_customer_id: row.id, input_snapshot: { customer_name: row.customer_name, customer_kind: row.customer_kind }, matches: [row] })
    },
    confirm() {
      if (!this.current || this.loading) return
      if (!this.isSelectable(this.current)) return this.$message.warning(this.current.visible === false ? '该客户不在可选范围，请申请协作后再选用' : (['enabled', 'potential'].includes(this.current.status) ? '该客户正在分配，请先通过所属线索接收或领取' : '仅可选择启用或潜在客户'))
      this.$emit('select', this.current)
      this.visible = false
    },
    openCreateCustomer() {
      this.$refs.customerDrawer.openCreate('individual')
    },
    async handleCustomerCreated(customer) {
      if (this.opportunityPicker) {
        // 新增客户响应不带选客场景资格，按 ID 回读，不能借创建回调绕过关系判断。
        const session = this.openSession
        const sequence = ++this.requestSequence
        this.loading = true
        try {
          const { data } = await listSalesCustomers({ picker: 1, scene: this.scene, ids: [customer.id] })
          if (!this.visible || session !== this.openSession || sequence !== this.requestSequence) return
          customer = (data.data || []).find(row => String(row.id) === String(customer.id))
        } catch (error) {
          if (this.visible && session === this.openSession && sequence === this.requestSequence) this.$message.error('客户已创建，选客资格加载失败，请重新查询')
          return
        } finally {
          if (session === this.openSession && sequence === this.requestSequence) this.loading = false
        }
      }
      if (!this.isSelectable(customer)) {
        this.current = null
        this.$message.warning('客户已创建，当前状态不可选择')
        this.search()
        return
      }
      this.$message.success(`客户【${customer.customer_name}】已创建并自动选择`)
      this.$emit('select', customer)
      this.visible = false
    }
  }
}
</script>

<style scoped>
.picker-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 12px;
  align-items: center;
}
.picker-filters .el-input {
  flex: 1 1 200px;
  min-width: 160px;
}
.kind-select {
  width: 110px;
}
.status-select {
  width: 105px;
}
.filter-actions {
  display: flex;
  gap: 8px;
  margin-left: auto;
}
.btn-emerald-primary {
  background-color: #008b4b;
  border-color: #008b4b;
  color: #fff;
}
.btn-emerald-primary:hover {
  background-color: #00763f;
  border-color: #00763f;
  color: #fff;
}
.picker-hint {
  margin-top: 8px;
  color: #64748b;
  font-size: 12px;
}
.muted {
  color: #94a3b8;
}
.picker-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-top: 14px;
}
.footer-buttons {
  display: flex;
  gap: 8px;
}
.customer-picker-dialog ::v-deep .el-dialog {
  max-width: calc(100vw - 48px);
}
.customer-picker-dialog ::v-deep .el-dialog__header {
  border-bottom: 1px solid #edf0f4;
  padding: 16px 20px;
}
.customer-picker-dialog ::v-deep .el-dialog__body {
  padding: 16px 20px 20px;
}
.customer-picker-dialog ::v-deep .el-table th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
}
.customer-picker-dialog ::v-deep .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.customer-picker-dialog ::v-deep .el-button--success:hover {
  background: #00763f;
  border-color: #00763f;
}

.kind-badge {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 500;
  line-height: 1.2;
}
.kind-enterprise {
  color: #d97706;
  background-color: #fef3c7;
  border: 1px solid #fde68a;
}
.kind-individual {
  color: #008b4b;
  background-color: #f0fdf4;
  border: 1px solid #bbf7d0;
}

@media (max-width: 768px) {
  .customer-picker-dialog ::v-deep .el-dialog {
    width: 95% !important;
    margin-top: 5vh !important;
  }
  .filter-actions {
    margin-left: 0;
    width: 100%;
    justify-content: flex-end;
  }
}
</style>
