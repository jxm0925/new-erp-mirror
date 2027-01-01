import { getSalesRules } from '@/api/erp/salesRules'

const fallback = [
  { level: 1, label: '特急', tag_type: 'danger', description: '最优先安排生产' },
  { level: 2, label: '加急', tag_type: 'warning', description: '优先安排生产' },
  { level: 3, label: '普通', tag_type: 'success', description: '按正常顺序安排' },
  { level: 4, label: '可延后', tag_type: 'info', description: '可延后安排生产' }
]

// 缺料和配料接口只下发优先级，独立复用展示逻辑，不要求采购或仓库访问销售配置接口。
export const priorityDisplay = {
  data: () => ({ salesRules: {} }),
  computed: {
    priorityOptions() {
      return this.salesRules.order_priorities || fallback
    }
  },
  methods: {
    showProductionPriority(row) {
      return Boolean(row.is_urgent) || [1, 2, 4].includes(Number(row.priority))
    },
    priorityRule(level) {
      return this.priorityOptions.find(item => item.level === Number(level)) || fallback[2]
    },
    priorityTagType(level) {
      return this.priorityRule(level).tag_type
    },
    priorityText(row) {
      const level = row.priority || (row.is_urgent ? 2 : 3)
      return (!this.salesRules.order_priorities && row.priority_label) || this.priorityRule(level).label
    }
  }
}

export default {
  mixins: [priorityDisplay],
  created() { this.refreshSalesRules() },
  activated() {
    if (this.rulesDeactivated) this.refreshSalesRules()
    this.rulesDeactivated = false
  },
  deactivated() { this.rulesDeactivated = true },
  methods: {
    async refreshSalesRules() {
      const request = getSalesRules()
      this.rulesRequest = request
      try {
        const { data } = await request
        if (request === this.rulesRequest) this.salesRules = data.data
      } catch {
        // 保留上次加载值。规则读取失败时仍可打开旧单，保存时由服务端复核。
      }
    }
  }
}
