<template>
  <div class="dashboard-chart">
    <div v-if="type === 'funnel' && points.length" class="dashboard-funnel" :aria-label="title" :style="{minHeight:chartHeight + 'px'}">
      <div class="dashboard-funnel-heading"><span>推进阶段</span><span>数量</span><span>较上层</span></div>
      <div v-for="(row,index) in points" :key="row.key || index" class="dashboard-funnel-row">
        <button type="button" class="dashboard-funnel-stage" :title="funnelTitle(row)" @click="$emit('select', row, series[0] && series[0].key)">
          <span class="dashboard-funnel-label">{{ row.label || row.name }}<small v-if="row.unknown_count" class="dashboard-funnel-unknown">未知 {{ row.unknown_count }}</small></span>
          <span class="dashboard-funnel-shape" aria-hidden="true"><span :style="funnelStyle(row,index)" /></span>
          <strong>{{ row[series[0].key] }}</strong>
        </button>
        <span class="dashboard-funnel-step-rate" :aria-label="'较上层转化率 ' + stepRate(row)">{{ stepRate(row) }}</span>
      </div>
    </div>
    <finance-chart v-else :option="option" :empty="!points.length" :empty-text="emptyText" :label="title" :height="chartHeight" @chart-click="select" />
    <div v-if="type !== 'funnel'" class="dashboard-chart-accessible"><button v-for="(row,index) in points" :key="index" type="button" @click="$emit('select', row, series[0] && series[0].key)">{{ row.label || row.name }}，查看明细</button></div>
  </div>
</template>
<script>
import FinanceChart from '@/components/finance/FinanceChart.vue'

const colors = ['#008b4b', '#64c977', '#a6e5a9', '#c5efbf', '#e1f7cf']
const funnelColors = ['#008b4b', '#139a5b', '#2aa96c', '#48b97f', '#6bc995', '#92d9af', '#bae8cc']
export default {
  name: 'DashboardChart',
  components: { FinanceChart },
  props: {
    title: String,
    rows: { type: Array, default: () => [] },
    series: { type: Array, default: () => [{ key: 'count', label: '数量' }] },
    type: { type: String, default: 'bar' },
    vertical: Boolean,
    height: { type: Number, default: 240 },
    funnelMinHeight: { type: Number, default: 320 },
    emptyText: { type: String, default: '暂无统计数据' }
  },
  computed: {
    points() { return this.rows.filter(row => this.series.some(item => row[item.key] !== null && row[item.key] !== undefined && Number.isFinite(Number(row[item.key])))) },
    chartHeight() { return this.type === 'funnel' ? Math.max(this.height, this.funnelMinHeight) : this.height },
    funnelGeometry() {
      const n = this.points.length
      if (!n) return []
      const key = this.series[0] && this.series[0].key
      const values = this.points.map(point => Math.max(0, Number(point[key]) || 0))
      const maximum = Math.max(0, ...values)
      // 无数据时各层保持等长满宽（100%），视觉饱满规整。
      if (maximum === 0) {
        return values.map(() => ({ top: 100, bottom: 100 }))
      }
      // 有数据时每层上底按占比映射，下底无缝衔接下一层上底，避免旧版固定 10% 斜边导致的锯齿断层。
      const widths = []
      let zeroStreak = 0
      values.forEach((value, index) => {
        if (value > 0) {
          zeroStreak = 0
          widths.push(Math.max(24, (value / maximum) * 100))
        } else {
          zeroStreak += 1
          const prev = index > 0 ? widths[index - 1] : 24
          widths.push(Math.max(14, Math.min(20, prev * 0.82) - (zeroStreak - 1) * 1.5))
        }
      })
      return widths.map((top, index) => ({
        top,
        bottom: index < n - 1 ? widths[index + 1] : Math.max(14, top * 0.72)
      }))
    },
    option() {
      const labels = this.points.map(row => row.label || row.name || '未填写')
      const base = { color: colors, animation: false, aria: { enabled: true }, textStyle: { fontFamily: 'Microsoft YaHei, sans-serif', color: '#1e293b', fontSize: 12 }, tooltip: { trigger: 'axis', confine: true } }
      const category = { type: 'category', data: labels, inverse: !this.vertical, axisTick: { show: false }, axisLine: { lineStyle: { color: '#cbd5e1' } }, axisLabel: { color: '#1e293b', interval: 0 } }
      const value = { type: 'value', minInterval: 1, axisLabel: { color: '#475569' }, splitLine: { lineStyle: { color: '#f1f5f9' } } }
      return { ...base, legend: { show: this.series.length > 1, top: 0, itemWidth: 10, itemHeight: 10, textStyle: { color: '#334155', fontSize: 12 } }, grid: { left: 8, right: 35, top: this.series.length > 1 ? 35 : 10, bottom: 10, containLabel: true }, xAxis: this.vertical ? category : value, yAxis: this.vertical ? value : category, series: this.series.map((item,index) => ({ name: item.label, type: 'bar', barMaxWidth: 20, barGap: '12%', itemStyle: { color: colors[index % colors.length] }, label: { show: true, position: this.vertical ? 'top' : 'right', color: '#1e293b', fontSize: 12 }, data: this.points.map(row => row[item.key] === null || row[item.key] === undefined ? null : Number(row[item.key])) })) }
    }
  },
  methods: {
    select(point) { if (this.points[point.dataIndex]) this.$emit('select', this.points[point.dataIndex], (this.series[point.seriesIndex] || {}).key) },
    stepRate(row) { return row.step_rate !== null && row.step_rate !== undefined && Number.isFinite(Number(row.step_rate)) ? `${Number(row.step_rate).toFixed(1)}%` : '—' },
    funnelTitle(row) { return `${row.label || row.name}，${row[this.series[0].key]}${row.unknown_count ? '，另有 ' + row.unknown_count + ' 条阶段未知' : ''}，查看明细` },
    funnelStyle(row,index) {
      const geo = this.funnelGeometry[index] || { top: 100, bottom: 76 }
      const lt = Number(((100 - geo.top) / 2).toFixed(2))
      const rt = Number((100 - lt).toFixed(2))
      const lb = Number(((100 - geo.bottom) / 2).toFixed(2))
      const rb = Number((100 - lb).toFixed(2))
      const colorIndex = this.points.length > 1
        ? Math.round((index / (this.points.length - 1)) * (funnelColors.length - 1))
        : 0
      return {
        width: '100%',
        clipPath: `polygon(${lt}% 0%, ${rt}% 0%, ${rb}% 100%, ${lb}% 100%)`,
        background: funnelColors[colorIndex]
      }
    }
  }
}
</script>
