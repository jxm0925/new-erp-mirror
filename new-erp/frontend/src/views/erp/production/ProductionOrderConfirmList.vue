<template>
  <div class="order-confirm-list">
    <header class="page-head">
      <span class="head-icon"><i class="el-icon-document-checked" /></span>
      <h1>订单生产确认</h1>
      <el-button size="small" icon="el-icon-refresh" :loading="loading" @click="load()">刷新</el-button>
    </header>
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>生产主管与技术可在此接收全部已生效销售订单，核对现货与排产数量、按需调整本单 BOM 并下达工单（销售端也可在各自订单中直接确认）。</span>
    </div>

    <section class="list-card">
      <nav aria-label="生产确认状态">
        <button
          v-for="(label, key) in tabs"
          :key="key"
          type="button"
          :aria-pressed="query.tab === key"
          @click="search(key)"
        >
          {{ label }} <span>{{ counts[key] || 0 }}</span>
        </button>
      </nav>
      <form class="filters" @submit.prevent="search()">
        <el-input
          v-model="filters.keyword"
          maxlength="200"
          size="small"
          clearable
          prefix-icon="el-icon-search"
          placeholder="订单号 / 客户 / 商品 / 原始单号"
          aria-label="搜索订单号、客户、商品或原始单号"
          @clear="search()"
        />
        <el-select v-model="filters.is_urgent" size="small" aria-label="加急筛选" @change="search()">
          <el-option label="全部加急状态" value="" />
          <el-option label="加急" :value="1" />
          <el-option label="非加急" :value="0" />
        </el-select>
        <el-select v-model="filters.is_customized" size="small" aria-label="定制筛选" @change="search()">
          <el-option label="全部定制状态" value="" />
          <el-option label="定制" :value="1" />
          <el-option label="非定制" :value="0" />
        </el-select>
        <div>
          <el-button size="small" type="success" icon="el-icon-search" native-type="submit">查询</el-button>
          <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
        </div>
      </form>

      <div v-loading="loading" class="table-wrap">
        <table aria-label="已生效销售订单">
          <thead>
            <tr>
              <th class="order">订单信息</th>
              <th class="customer">客户 / 销售员</th>
              <th>产品明细</th>
              <th class="amount">订单金额</th>
              <th class="due">要求交期</th>
              <th class="status">确认状态 / 备货</th>
              <th class="work-orders">工单数</th>
              <th class="actions">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.id">
              <td class="order">
                <strong>{{ row.sales_order_no }}</strong>
                <small v-if="row.original_order_no">原单号 {{ row.original_order_no }}</small>
                <small>{{ dateTime(row.order_time || row.channel_ordered_at || row.order_date || row.created_at, 16) || '—' }}</small>
              </td>
              <td class="customer">
                <strong>{{ row.customer_name || '—' }}</strong>
                <small>销售员 {{ row.sales_user && row.sales_user.display_name || '—' }}</small>
              </td>
              <td class="products">
                <div v-for="line in row.lines.slice(0, 2)" :key="line.line_no" class="product">
                  <strong>{{ line.product_name || line.sku_name || '—' }}</strong>
                  <span v-if="line.is_customized" class="chip customized">定制</span>
                  <small v-if="line.product_name && line.sku_name && line.sku_name !== line.product_name">{{ line.sku_name }}</small>
                  <div class="pricing">
                    <span>{{ qty(line.order_qty) }} {{ line.unit_name_snapshot }}</span>
                    <span>单价 {{ price(line.unit_price, row.currency) }}</span>
                  </div>
                </div>
                <small v-if="row.lines.length > 2">另有 {{ row.lines.length - 2 }} 行，共 {{ row.lines.length }} 行</small>
                <span v-if="!row.lines.length">—</span>
              </td>
              <td class="amount" data-label="订单金额">
                <strong>{{ price(row.total_amount, row.currency) }}</strong>
              </td>
              <td class="due" data-label="要求交期">
                {{ dateTime(row.required_delivery_date, 10) || '未指定' }}
                <div class="flags">
                  <span v-if="row.priority && row.priority !== 3" class="chip" :class="{ urgent: row.priority <= 2 }">{{ row.priority_label }}</span>
                  <span v-if="row.is_urgent && ![1, 2].includes(row.priority)" class="chip urgent">加急</span>
                  <span v-if="row.is_customized && !row.lines.slice(0, 2).some(line => line.is_customized)" class="chip">定制</span>
                </div>
              </td>
              <td class="status">
                <span class="chip" :class="row.production_confirm_status">
                  {{ row.production_confirm_status === 'not_required' ? '无需确认' : tabs[row.production_confirm_status] || '—' }}
                </span>
                <small>{{ row.fulfillment_composition_label || '—' }}</small>
              </td>
              <td class="work-orders" data-label="工单数">{{ row.work_orders_count }}</td>
              <td class="actions">
                <el-button
                  v-if="['pending', 'blocked'].includes(row.production_confirm_status) && $can('sales_order.production_confirm')"
                  size="small"
                  type="success"
                  @click="open(row)"
                >去生产确认</el-button>
                <el-button v-else type="text" size="small" icon="el-icon-view" @click="open(row)">
                  {{ row.production_confirm_status === 'confirmed' ? '查看确认记录' : '查看订单' }}
                </el-button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="failed" role="alert">订单加载失败，请刷新重试</p>
        <p v-else-if="!rows.length && !loading">暂无符合条件的订单</p>
      </div>
      <el-pagination
        background
        layout="total, sizes, prev, pager, next, jumper"
        :pager-count="5"
        :page-sizes="[10, 20, 50, 100]"
        :current-page="query.page"
        :page-size="query.per_page"
        :total="total"
        @size-change="changeSize"
        @current-change="changePage"
      />
    </section>
  </div>
</template>

<script>
import { listProductionOrderConfirmations } from '@/api/erp/sales'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { onSystemNotification } from '@/utils/notificationBus'
import { erpDateTime } from '@/utils/dateTime'
import { formatMoney } from '@/utils/money'
import { qty } from './mfg-helpers'

const emptyFilters = () => ({ keyword: '', is_urgent: '', is_customized: '' })
const initialQuery = () => ({ tab: 'pending', page: 1, per_page: 10 })

export default {
  name: 'ProductionOrderConfirmList',
  mixins: [cachedPageRoute, createTabRefreshMixin(function () { this.load() })],
  data: () => ({
    tabs: { pending: '待生产确认', blocked: '资料待补齐', confirmed: '已生产确认', all: '全部订单' },
    filters: emptyFilters(),
    query: initialQuery(),
    rows: [],
    total: 0,
    counts: {},
    sequence: 0,
    loading: false,
    failed: false
  }),
  created() {
    this.stopNotifications = ['pushed', 'resolved'].map(event => onSystemNotification(event, this.onNotification))
    this.load()
  },
  beforeDestroy() {
    this.sequence++
    this.stopNotifications.forEach(stop => stop())
  },
  methods: {
    qty,
    dateTime: erpDateTime,
    price(value, currency) {
      const prefix = !currency || currency === 'CNY' ? '¥' : currency + ' '
      return prefix + formatMoney(value)
    },
    open(row) {
      this.$router.push('/production/order-confirmations/' + row.id)
    },
    search(tab = this.query.tab) {
      // 实时刷新只沿用已提交的条件，避免把正在输入的关键词提前带入查询。
      const { keyword, is_urgent, is_customized } = this.filters
      this.query = {
        tab, page: 1, per_page: this.query.per_page,
        keyword: keyword.trim() || undefined,
        is_urgent: is_urgent === '' ? undefined : is_urgent,
        is_customized: is_customized === '' ? undefined : is_customized
      }
      this.load()
    },
    reset() {
      this.filters = emptyFilters()
      this.query = initialQuery()
      this.load()
    },
    changeSize(size) {
      this.query.per_page = size
      this.changePage(1)
    },
    changePage(page) {
      this.query.page = page
      this.load()
    },
    onNotification(payload) {
      if (!this.isPageRouteActive) return
      const category = 'production_order_confirm'
      if (payload?.category === category || payload?.categories?.includes(category)) this.load()
    },
    async load() {
      const sequence = ++this.sequence
      this.loading = true
      this.failed = false
      try {
        const { data } = await listProductionOrderConfirmations({ ...this.query })
        if (sequence !== this.sequence) return
        // 其他人确认或取消了末页最后一张订单时，回到仍有数据的页码。
        if (this.query.page > data.last_page) return this.changePage(data.last_page)
        this.rows = data.data
        this.total = data.total
        this.counts = data.counts
      } catch (error) {
        if (sequence !== this.sequence) return
        this.rows = []
        this.total = 0
        this.counts = {}
        this.failed = true
        this.$message.error(error.userMessage || '订单生产确认列表加载失败，请重试')
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.order-confirm-list {
  padding: 16px 20px 24px;
  color: #1e293b;
  font-variant-numeric: tabular-nums;
}
.order-confirm-list, .order-confirm-list * {
  box-sizing: border-box;
  min-width: 0;
}
.page-head, .list-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, .04);
}
.page-head, nav, nav button, .filters, .flags, .pricing, .el-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.page-head {
  margin-bottom: 12px;
  padding: 16px 20px;
}
.head-icon {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border-radius: 8px;
  background: linear-gradient(135deg, #e8f5e9, #c8e6c9);
  color: #008b4b;
  font-size: 22px;
}
h1 {
  margin: 0 auto 0 0;
  font-size: 20px;
}
nav {
  gap: 4px;
  padding: 8px 18px 0;
  border-bottom: 1px solid #edf1f5;
}
nav button {
  gap: 6px;
  flex-wrap: nowrap;
  padding: 10px 14px;
  background: transparent;
  border: 0;
  border-bottom: 2px solid transparent;
  color: #475569;
  cursor: pointer;
}
nav button span {
  padding: 1px 7px;
  font-size: 12px;
  border-radius: 12px;
  background: #f1f5f9;
}
nav button:hover, nav button[aria-pressed="true"], .amount strong {
  color: #008b4b;
}
nav button[aria-pressed="true"] {
  border-color: #008b4b;
  font-weight: 600;
}
nav button[aria-pressed="true"] span, .confirmed {
  color: #00763f;
  background: #eaf7ef;
}
.filters {
  padding: 14px 18px;
}
.filters > .el-input {
  flex: 1 1 260px;
  max-width: 400px;
}
.filters .el-select {
  width: 136px;
}
.el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.el-button--success:hover, .el-button--success:focus {
  background: #00763f;
  border-color: #00763f;
}
.table-wrap {
  overflow-x: auto;
  min-height: 132px;
}
.table-wrap p {
  margin: 32px 0;
  color: #64748b;
  text-align: center;
}
table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
}
th, td {
  padding: 12px 8px;
  text-align: left;
  border-bottom: 1px solid #edf1f5;
  overflow-wrap: anywhere;
}
th {
  color: #475569;
  background: #f8fafc;
}
tbody tr:hover {
  background: #fafdfb;
}
.order {
  width: 172px;
  padding-left: 18px;
}
.customer {
  width: 13%;
}
.amount {
  width: 11%;
  text-align: right;
  padding-right: 16px;
}
.due {
  width: 104px;
}
.status {
  width: 130px;
}
.work-orders {
  width: 64px;
  text-align: center;
}
.actions {
  width: 136px;
  text-align: center;
}
small {
  display: block;
  margin-top: 3px;
  color: #64748b;
  font-size: 12px;
}
.product + .product {
  padding-top: 8px;
  margin-top: 8px;
  border-top: 1px solid #f1f5f9;
}
.pricing {
  justify-content: space-between;
  gap: 2px 8px;
  color: #475569;
  margin-top: 3px;
}
.flags {
  gap: 4px;
}
.flags:not(:empty) {
  margin-top: 4px;
}
.chip {
  display: inline-block;
  border-radius: 5px;
  padding: 2px 7px;
  font-size: 12px;
}
.customized, .flags .chip, .not_required {
  background: #f1f5f9;
  color: #475569;
}
.customized {
  margin-left: 4px;
}
.pending {
  color: #a16207;
  background: #fffbeb;
}
.blocked, .flags .urgent {
  color: #b91c1c;
  background: #fef2f2;
}
.el-pagination {
  justify-content: flex-end;
  gap: 8px 0;
  padding: 14px 18px;
  white-space: normal;
}
@media (max-width: 1260px) {
  .order-confirm-list {
    padding: 12px;
  }
  .filters > .el-input {
    flex-basis: 218px;
  }
  .filters .el-select {
    width: 126px;
  }
  table, tbody {
    display: block;
  }
  thead {
    display: none;
  }
  tbody tr {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    grid-template-areas: "order customer status actions" "products products amount due" "products products count due";
    align-items: center;
    padding: 14px 18px;
    border-top: 1px solid #e2e8f0;
    gap: 10px 18px;
  }
  tbody td[class] {
    width: auto;
  }
  tbody td {
    display: block;
    border: 0;
    padding: 0;
    text-align: left;
  }
  td[data-label]::before {
    content: attr(data-label);
    display: block;
    font-size: 12px;
    color: #64748b;
  }
  .order {
    grid-area: order;
    padding-left: 0;
  }
  .customer {
    grid-area: customer;
  }
  .status {
    grid-area: status;
  }
  .actions {
    grid-area: actions;
    text-align: right;
  }
  .products {
    grid-area: products;
  }
  .amount {
    grid-area: amount;
    padding-right: 0;
    text-align: left;
  }
  .due {
    grid-area: due;
    align-self: start;
    text-align: right;
  }
  .flags {
    justify-content: flex-end;
  }
  .work-orders {
    grid-area: count;
    text-align: left;
  }
}
@media (max-width: 780px) {
  .filters > .el-input {
    flex-basis: 100%;
    max-width: none;
  }
  .filters .el-select {
    flex: 1 1 122px;
  }
  tbody tr {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-template-areas: "order status" "customer customer" "products products" "amount due" "count actions";
    gap: 12px 8px;
  }
  .status {
    text-align: right;
  }
  nav, .filters, .el-pagination, tbody tr, .page-head {
    padding-left: 12px;
    padding-right: 12px;
  }
  nav button {
    justify-content: center;
    padding: 8px 4px;
    flex: 1 1 118px;
  }
  .el-pagination {
    justify-content: center;
  }
}
</style>
