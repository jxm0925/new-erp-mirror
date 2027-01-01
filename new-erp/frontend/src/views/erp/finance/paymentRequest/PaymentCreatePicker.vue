<template>
  <div>
    <div class="picker-head">
      <el-input v-model="keyword" clearable maxlength="120" :disabled="review" prefix-icon="el-icon-search"
        :placeholder="suppliers ? '供应商名称 / 简称 / 编码' : '手机号 / 宽带号 / 归属 / 用途'"
        @input="schedule" @keyup.enter.native="load(1)" />
      <el-button type="success" icon="el-icon-search" :disabled="review" @click="load(1)">搜索</el-button>
      <el-button icon="el-icon-refresh" @click="reset">重置</el-button>
      <el-button v-if="!suppliers" type="text" @click="review = !review">
        {{ review ? '返回号码簿' : '查看已选（' + value.length + '）' }}
      </el-button>
    </div>
    <div v-loading="loading && !review">
      <table v-if="suppliers" class="create-lines">
        <thead>
          <tr><th>供应商编码</th><th>供应商名称</th><th>简称</th><th class="action-col">操作</th></tr>
        </thead>
        <tbody>
          <tr v-for="item in rows" :key="item.id">
            <td data-label="供应商编码">{{ item.supplier_code }}</td>
            <td data-label="供应商名称">{{ item.supplier_name }}</td>
            <td data-label="简称">{{ item.short_name || '—' }}</td>
            <td data-label="操作"><el-button type="text" @click="$emit('pick', item)">选择</el-button></td>
          </tr>
        </tbody>
      </table>
      <table v-else class="create-lines">
        <thead>
          <tr><th class="check-col">选</th><th>手机号 / 宽带号</th><th>归属与用途</th><th>运营商</th><th class="amount-col">充值金额 ({{ currency }})</th></tr>
        </thead>
        <tbody>
          <tr v-for="item in rows" :key="item.phone_number">
            <td data-label="选择">
              <el-checkbox :value="!!selected[item.phone_number]" :aria-label="item.phone_number" @change="toggle(item, $event)" />
            </td>
            <td data-label="手机号 / 宽带号"><strong>{{ item.phone_number }}</strong></td>
            <td data-label="归属与用途">{{ item.usage_label }}（{{ item.owner_name }}）</td>
            <td data-label="运营商">{{ item.carrier || '—' }}</td>
            <td :data-label="'充值金额 (' + currency + ')'">
              <el-input v-if="selected[item.phone_number]" v-model.trim="selected[item.phone_number].amount" size="small" maxlength="19" inputmode="decimal" />
              <el-input v-else :value="currency === baseCurrency ? item.default_amount : ''" disabled size="small" />
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="!rows.length && !loading" class="pr-hint empty">
        {{ review ? '尚未选择号码' : failed ? '加载失败，请重新搜索' : suppliers ? '暂无匹配的供应商' : '暂无匹配的启用号码' }}
      </div>
    </div>
    <el-pagination v-if="!review" background :page-size="10" :current-page="page" :total="total"
      :pager-count="5" layout="total, prev, pager, next" @current-change="load" />
  </div>
</template>

<script>
import { getPaymentRequestMeta } from '@/api/erp/paymentRequests'

export default {
  name: 'PaymentCreatePicker',
  props: {
    currency: String,
    baseCurrency: String,
    suppliers: Boolean,
    value: { type: Array, default: () => [] }
  },
  data() {
    return {
      keyword: '',
      list: [],
      page: 1,
      total: 0,
      loading: false,
      failed: false,
      review: false,
      sequence: 0,
      timer: null
    }
  },
  computed: {
    rows() { return this.review ? this.value : this.list },
    selected() {
      // 用实际充值号码关联跨页选择，号码簿管理员改号后不可把已填金额带到新号码。
      const map = Object.create(null)
      this.value.forEach(item => { map[item.phone_number] = item })
      return map
    }
  },
  created() { this.load(1) },
  beforeDestroy() {
    clearTimeout(this.timer)
    this.sequence++
  },
  methods: {
    reset() {
      this.keyword = ''
      this.review = false
      this.load(1)
    },
    schedule() {
      clearTimeout(this.timer)
      this.sequence++
      this.loading = true
      this.timer = setTimeout(() => this.load(1), 280)
    },
    async load(page) {
      clearTimeout(this.timer)
      const request = ++this.sequence
      const prefix = this.suppliers ? 'supplier' : 'phone'
      const field = this.suppliers ? 'suppliers' : 'phone_book'
      this.loading = true
      this.failed = false
      try {
        const { data } = await getPaymentRequestMeta({
          [prefix + '_keyword']: this.keyword.trim(),
          [prefix + '_page']: page,
          per_page: 10
        })
        if (request !== this.sequence) return
        this.list = data.data[field]
        this.total = data.data.pagination[field].total
        this.page = data.data.pagination[field].page
      } catch (error) {
        if (request !== this.sequence) return
        this.list = []
        this.total = 0
        this.failed = true
        this.$message.error(error.userMessage || '加载失败，请重新搜索')
      } finally {
        if (request === this.sequence) this.loading = false
      }
    },
    toggle(item, checked) {
      if (!checked) {
        this.$emit('input', this.value.filter(row => row.phone_number !== item.phone_number))
        return
      }
      if (this.value.length >= 200) return this.$message.warning('单次充值最多选择 200 个号码')
      if (!this.selected[item.phone_number]) this.$emit('input', [...this.value, { ...item, amount: this.currency === this.baseCurrency ? item.default_amount : '' }])
    }
  }
}
</script>

<style scoped src="./createLines.css"></style>
<style scoped>
.picker-head,
.el-pagination {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.picker-head { margin-bottom: 12px; }
.picker-head .el-input { flex: 1 1 200px; }
.picker-head .el-button { margin: 0; }
.empty {
  text-align: center;
  padding: 16px;
}
.el-pagination {
  justify-content: flex-end;
  margin-top: 12px;
  gap: 4px;
  white-space: normal;
}
.check-col { width: 40px; }
.amount-col { width: 130px; }
.action-col { width: 76px; }
@media (max-width: 780px) {
  .el-pagination ::v-deep .el-pager { white-space: normal; }
}
</style>
