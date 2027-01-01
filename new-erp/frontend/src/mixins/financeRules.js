import { getFinanceRules } from '@/api/erp/finance'

// 仅用于业务页首屏和接口短时不可用时的回退。配置中心必须读取真实版本后才能编辑。
const fallback = Object.freeze({
  tax_rates: [0, 1, 3, 6, 9, 13],
  default_purchase_tax_rate: 13,
  invoice_amount_limit: { enabled: true, max_amount_base_currency: '1000000.00' },
  finance_account_types: [
    { code: 'bank', label: '银行账户', enabled: true },
    { code: 'cash', label: '现金账户', enabled: true },
    { code: 'platform', label: '线上平台账户', enabled: true },
    { code: 'other', label: '其他账户', enabled: true }
  ],
  finance_fee_types: [
    { code: 'platform', label: '平台手续费', enabled: true },
    { code: 'bank', label: '银行手续费', enabled: true },
    { code: 'other', label: '其他手续费', enabled: true }
  ]
})

export default {
  data: () => ({ financeRules: fallback, financeRulesLoading: false }),
  computed: {
    taxRates() { return this.financeRules.tax_rates.map(Number) }
  },
  created() { this.loadFinanceRules() },
  deactivated() { this._financeRulesInactive = true },
  activated() {
    // 配置可在其他标签修改。只刷新候选项，不改写正在录入的税率和类型。
    if (this._financeRulesInactive) this.loadFinanceRules()
    this._financeRulesInactive = false
  },
  methods: {
    loadFinanceRules() {
      if (this._financeRulesRequest) return this._financeRulesRequest
      this.financeRulesLoading = true
      this._financeRulesRequest = getFinanceRules().then(({ data }) => {
        this.financeRules = data.data
      }).catch(() => {
        if (!this._isDestroyed) this.$message.warning('未能更新财务规则，暂用本地规则，请在保存前核对税率和类型。')
      }).finally(() => {
        this.financeRulesLoading = false
        this._financeRulesRequest = null
      })
      return this._financeRulesRequest
    },
    // 保留已有单据中有效的旧税率，仅本行可见，新增行使用当前规则。
    taxRateOptions(rate) {
      return rate == null || rate === '' || this.taxRates.includes(Number(rate))
        ? this.taxRates : [...this.taxRates, Number(rate)]
    }
  }
}
