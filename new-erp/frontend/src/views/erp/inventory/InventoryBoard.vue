<template>
  <div class="inventory-page">
    <inventory-posting-view v-if="activeView === 'posting'" ref="posting" :page-route="pageRoute" :refresh-inventory="refreshInventory" />
    <inventory-balances-view v-if="activeView === 'balances'" ref="balances" :page-route="pageRoute" @open-adjustment="openAdjustment" />
    <inventory-transactions-view v-if="activeView === 'transactions'" ref="transactions" :page-route="pageRoute" @open-adjustment="openAdjustment" />
    <inventory-adjustments-view v-if="activeView !== 'posting'" ref="adjustments" :page-route="pageRoute" :show-list="activeView === 'adjustments'" :refresh-inventory="refreshInventory" />
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import InventoryPostingView from './components/InventoryPostingView.vue'
import InventoryBalancesView from './components/InventoryBalancesView.vue'
import InventoryTransactionsView from './components/InventoryTransactionsView.vue'
import InventoryAdjustmentsView from './components/InventoryAdjustmentsView.vue'

export default {
  name: 'InventoryBoard',
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    // 余额、流水也挂载调整弹窗，只对当前路由的列表取数。
    const panel = this.$refs[this.activeView]
    if (!panel) return
    if (this.activeView === 'posting' && !panel.postingLoading) panel.loadPostingRows()
    if (this.activeView === 'balances' && !panel.balanceLoading) panel.loadBalances(panel.stocktakeFreezes.current_page)
    if (this.activeView === 'transactions' && !panel.transactionLoading) panel.loadTransactions()
    if (this.activeView === 'adjustments' && !panel.adjustmentLoading) panel.loadAdjustments()
  })],
  components: { InventoryPostingView, InventoryBalancesView, InventoryTransactionsView, InventoryAdjustmentsView },
  computed: {
    activeView() {
      const path = this.pageRoute.path
      if (path.includes('/balances')) return 'balances'
      if (path.includes('/transactions')) return 'transactions'
      if (path.includes('/adjustments')) return 'adjustments'
      return 'posting'
    }
  },
  methods: {
    openAdjustment(row) {
      return this.$refs.adjustments.openAdjustmentFromBalance(row)
    },
    async refreshInventory(posted = false) {
      const requests = []
      // 只刷新当前挂载的业务视图；其他路由首次进入时由各自的单一入口加载。
      if (this.activeView === 'adjustments' && this.$can('inventory.adjustment.view')) requests.push(this.$refs.adjustments.loadAdjustments())
      if (this.$refs.balances && this.$can('inventory.balance.view')) requests.push(this.$refs.balances.refreshBalanceInventory(posted))
      if (this.$refs.transactions && this.$can('inventory.transaction.view')) requests.push(this.$refs.transactions.loadTransactions())
      const results = await Promise.allSettled(requests)
      if (results.some(result => result.status === 'rejected')) this.$message.warning('操作已完成，部分库存信息刷新失败，请手动刷新。')
    }
  }
}
</script>

<style scoped>
.inventory-page { padding: 16px 20px 24px; color: #1f2937; background: #f6f8fa; min-height: calc(100vh - 90px); font-size: 13px; }
</style>
<style src="./components/inventory-dialogs.css"></style>
