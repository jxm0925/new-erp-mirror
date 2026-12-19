<template>
  <div class="paged-tables">
    <section v-for="(table, index) in tables" :key="revision + '-' + index"
      class="table-card" :class="{ collapsed: !table.expanded }" :aria-label="table.title">
      <header class="card-head" @click="table.expanded = !table.expanded">
        <div class="title-group">
          <strong>
            <i :class="table.chart ? 'el-icon-data-analysis' : 'el-icon-s-grid'" aria-hidden="true"></i>
            {{ table.title }}
          </strong>
          <span v-if="!table.expanded" class="badge kind">{{ table.chart ? '图表/明细' : '明细表' }}</span>
          <span v-if="table.total !== null" class="badge total">共 {{ table.total }} 条</span>
          <span v-if="table.expanded && table.rows.length" class="range">第 {{ table.start }}–{{ table.end }} 条</span>
        </div>
        <div class="page-info">
          <template v-if="table.expanded">
            <div v-if="table.chart" class="modes" role="group" :aria-label="table.title + '展示方式'" @click.stop>
              <button type="button" :aria-pressed="String(table.activeMode === 'chart')"
                @click.stop="table.activeMode = 'chart'">图表</button>
              <button type="button" :aria-pressed="String(table.activeMode === 'table')"
                @click.stop="table.activeMode = 'table'">明细表</button>
            </div>
            <span v-if="table.ms !== null" class="badge elapsed"><i class="el-icon-timer" aria-hidden="true"></i>{{ table.ms }} ms</span>
            <span>第 {{ table.page }} 页</span>
          </template>
          <button type="button" class="toggle" :aria-expanded="String(table.expanded)"
            :aria-label="(table.expanded ? '收起' : '展开查看') + table.title" @click.stop="table.expanded = !table.expanded">
            {{ table.expanded ? '收起' : '展开查看' }} <span aria-hidden="true">{{ table.expanded ? '▴' : '▾' }}</span>
          </button>
        </div>
      </header>

      <template v-if="table.expanded">
        <div class="table-body" :aria-busy="String(!!table.pending)">
          <div v-if="table.activeMode === 'chart' && table.chart" class="chart-panel">
            <div class="chart-title">{{ table.chart.title }}</div>
            <div v-if="table.chart.subtitle" class="chart-subtitle">{{ table.chart.subtitle }}</div>
            <div v-if="table.chart.highlights.length" class="highlights">
              <div v-for="(item, i) in table.chart.highlights" :key="i" class="highlight">
                <span>{{ item.label }}</span>
                <strong :class="{ negative: item.value.startsWith('-') }">{{ item.value }}</strong>
              </div>
            </div>
            <finance-chart :option="table.chart.option" :height="table.chart.height" :label="table.chart.title" />
          </div>
          <div v-else :ref="'scroll-' + index" class="table-scroll" tabindex="0" role="region" :aria-label="table.title + '明细'">
            <table v-if="table.columns.length && table.rows.length" :aria-label="table.title">
              <thead>
                <tr>
                  <th v-for="column in table.columns" :key="column.key" :class="columnClass(column.key)" scope="col">{{ column.label }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, rowIndex) in table.rows" :key="rowIndex">
                  <td v-for="column in table.columns" :key="column.key" :class="columnClass(column.key)">{{ cellText(row[column.key]) }}</td>
                </tr>
              </tbody>
            </table>
            <div v-else class="empty">暂无可显示的明细</div>
          </div>
          <div v-if="table.pending" class="loading" role="status">
            <span><i class="spinner" aria-hidden="true"></i>正在加载第 {{ table.pending.page }} 页</span>
          </div>
        </div>

        <div v-if="table.failure" class="page-error" role="alert">
          <span><i class="el-icon-warning-outline" aria-hidden="true"></i>{{ table.failure.message }}</span>
          <button type="button" :disabled="!ready" @click="load(table, index, table.failure.page, table.failure.perPage)">重试</button>
        </div>
        <footer v-if="showPager(table) || table.note" class="card-foot">
          <div class="summary" aria-live="polite">
            <span>第 {{ table.page }}<template v-if="table.last !== null"> / {{ table.last }}</template> 页</span>
            <span v-if="table.note" class="note">{{ table.note }}</span>
          </div>
          <div v-if="showPager(table)" class="controls">
            <nav class="pages" :aria-label="table.title + '分页'">
              <button type="button" :disabled="!ready || table.page <= 1" @click="load(table, index, table.page - 1)">上一页</button>
              <template v-for="number in table.numbers">
                <span v-if="typeof number === 'string'" :key="number" aria-hidden="true">…</span>
                <button v-else :key="number" type="button" :aria-label="'第 ' + number + ' 页'"
                  :aria-current="table.page === number ? 'page' : null" :disabled="!ready || table.page === number"
                  @click="load(table, index, number)">{{ number }}</button>
              </template>
              <button type="button" :disabled="!ready || !table.hasNext" @click="load(table, index, table.page + 1)">下一页</button>
            </nav>
            <div class="sizes" role="group" aria-label="每页条数">
              <button v-for="size in sizes" :key="size" type="button" :aria-pressed="String(size === table.perPage)"
                :disabled="!ready || size === table.perPage" @click="load(table, index, 1, size)">{{ size }} 条</button>
            </div>
          </div>
        </footer>
      </template>
    </section>
  </div>
</template>

<script>
import FinanceChart from '@/components/finance/FinanceChart.vue'
import { fetchAiSessionTablePage } from '../../../api/erp/ai'

const colors = ['#008b4b', '#0d9488', '#f59e0b', '#64748b', '#10b981']
const numberFormat = new Intl.NumberFormat('zh-CN', { maximumFractionDigits: 20 })
const sizes = [10, 20, 50]
// 与会话翻页接口的页码上限一致，保留真实总数，不给出后端无法执行的跳转。
const maxPage = 1000

function hasValidChart(chart) {
  return ['bar', 'horizontal_bar', 'grouped_bar'].includes(chart?.chart_type) &&
    Array.isArray(chart.categories) && chart.categories.length > 0 &&
    chart.categories.every(label => typeof label === 'string') &&
    Array.isArray(chart.series) && chart.series.length > 0 &&
    chart.series.every(item => typeof item?.name === 'string' && Array.isArray(item.data) &&
      item.data.length === chart.categories.length && item.data.every(Number.isFinite))
}

// 图表只使用服务端本页允许展示的指标。类目可能是分组或成本拆项，不能用它推算明细条数。
function chartView(chart) {
  if (!hasValidChart(chart)) return null
  const { categories, series, unit = '' } = chart
  const horizontal = chart.chart_type === 'horizontal_bar'
  const grouped = series.length > 1
  const title = chart.title || series.map(item => item.name).join('、') + '对比'
  const axisName = chart.axis_label || (grouped ? (unit ? '单位：' + unit : '') : series[0].name + (unit ? '（' + unit + '）' : ''))
  const formatValue = value => numberFormat.format(value) + unit
  const barCount = categories.length * series.length
  const showLabels = barCount <= 12
  const values = series.flatMap(item => item.data)
  const negative = values.some(value => value < 0)
  const labelWidth = showLabels ? Math.max(...values.map(value => formatValue(value).length)) * 8 + 12 : 0
  const longest = Math.max(...categories.map(label => label.length))
  const tilt = !horizontal && categories.length > 5 && longest > 5
  // 把类目轴固定在绘图区外侧。负值柱尾的数字单独留白，避免覆盖工序、客户或分组名。
  const category = {
    type: 'category', data: categories, inverse: horizontal,
    axisTick: { show: false },
    axisLine: { onZero: false, lineStyle: { color: '#dce8e1' } },
    axisLabel: {
      color: '#475569', interval: 0, margin: 8 + (showLabels && negative ? (horizontal ? labelWidth : 20) : 0),
      width: horizontal ? 154 : tilt ? 82 : 116, overflow: horizontal ? 'breakAll' : 'truncate',
      lineHeight: 15, hideOverlap: !horizontal, rotate: tilt ? 25 : 0
    }
  }
  const value = {
    type: 'value', splitNumber: 4, name: axisName,
    nameLocation: horizontal ? 'middle' : 'end', nameGap: horizontal ? 32 : 26,
    nameTextStyle: { color: '#475569', align: horizontal ? 'center' : 'left', fontSize: 12 },
    axisLabel: { color: '#475569', hideOverlap: true },
    splitLine: { lineStyle: { color: '#e8f0eb' } }
  }
  const top = (grouped ? 30 : 0) + (horizontal ? 10 : 50)
  const option = {
    color: colors, animation: false,
    textStyle: { fontFamily: 'Microsoft YaHei, sans-serif', fontSize: 12 },
    grid: {
      containLabel: true, top, bottom: horizontal ? 30 : 8,
      left: tilt ? 54 : 8, right: horizontal ? Math.max(40, labelWidth) : 32
    },
    legend: {
      show: grouped, type: 'scroll', top: 0, itemWidth: 12, itemHeight: 10,
      textStyle: { color: '#334b3f', width: 120, overflow: 'truncate' }, pageIconColor: '#008b4b'
    },
    tooltip: {
      trigger: 'axis', confine: true, axisPointer: { type: 'shadow', shadowStyle: { color: 'rgba(0,139,75,.06)' } },
      // 保留 ECharts 内置的文本转义，远端列名和类目不拼接为 HTML。
      valueFormatter: formatValue,
      extraCssText: 'max-width: 95%; white-space: normal; overflow-wrap: anywhere;'
    },
    xAxis: horizontal ? value : category,
    yAxis: horizontal ? category : value,
    series: series.map(item => ({
      name: item.name, type: 'bar', barMaxWidth: grouped ? Math.max(36, labelWidth * 0.75) : horizontal ? 20 : 40,
      barGap: '40%',
      itemStyle: { borderRadius: horizontal ? [0, 6, 6, 0] : [6, 6, 0, 0] },
      label: {
        show: showLabels, position: horizontal ? 'right' : 'top', color: '#334b3f',
        fontSize: 11, formatter: params => formatValue(params.value)
      },
      data: item.data.map(number => number < 0 ? {
        value: number, label: { position: horizontal ? 'left' : 'bottom' },
        itemStyle: { color: '#dc2626', borderRadius: horizontal ? [6, 0, 0, 6] : [0, 0, 6, 6] }
      } : number)
    }))
  }
  // 用图表容器的实际宽度响应侧栏收展。恢复宽屏时要显式还原 media 覆盖过的配置。
  if (horizontal) {
    option.media = [
      { query: { maxWidth: 420 }, option: { yAxis: { axisLabel: { width: 98 } }, xAxis: { splitNumber: 2 } } },
      { option: { yAxis: { axisLabel: { width: 154 } }, xAxis: { splitNumber: 4 } } }
    ]
  } else if (showLabels) {
    // 并排柱间距小于金额宽度时，数字转为竖排，正负两端分别给轴名、类目让出空间。
    const labelLayout = rotate => ({
      grid: { top: top + (rotate ? labelWidth : 0) },
      yAxis: { nameGap: 26 + (rotate ? labelWidth : 0) },
      xAxis: { axisLabel: { margin: category.axisLabel.margin + (rotate && negative ? labelWidth : 0) } },
      series: series.map(() => ({ label: {
        rotate: rotate ? 90 : 0, verticalAlign: 'middle', distance: rotate ? labelWidth / 2 + 4 : 11
      } }))
    })
    option.media = [
      { query: { maxWidth: barCount * labelWidth + 100 }, option: labelLayout(true) },
      { option: labelLayout(false) }
    ]
  }
  const rowHeight = Math.ceil(longest / 8) * 15 + 10
  const height = horizontal
    ? Math.max(200, categories.length * Math.max(38, rowHeight) + 68)
    : 330 + Math.max(0, labelWidth - 60) * (negative ? 2 : 1)
  const highlights = Array.isArray(chart.highlights)
    ? chart.highlights.filter(item => typeof item?.label === 'string' && typeof item.value === 'string').slice(0, 4)
    : []
  return { title, subtitle: chart.subtitle, highlights, height, option }
}

function pageNumbers(page, last) {
  if (last <= 5) return Array.from({ length: last }, (_, i) => i + 1)
  const start = Math.min(Math.max(2, page - 1), last - 3)
  const numbers = [1]
  if (start > 2) numbers.push('before')
  numbers.push(start, start + 1, start + 2)
  if (start + 2 < last - 1) numbers.push('after')
  numbers.push(last)
  return numbers
}

function pageData(data, live = false) {
  const page = Number(data.page) || 1
  const perPage = sizes.includes(Number(data.per_page)) ? Number(data.per_page) : 10
  const rows = Array.isArray(data.rows) ? data.rows : []
  const start = (page - 1) * perPage + 1
  const end = start + rows.length - 1
  // 部分 HTTP 工具只知道本次返回数，满页仍有后续时不能把它当作总数禁用下一页。
  const count = Number(data.total)
  let total = data.total != null && Number.isInteger(count) && count >= 0 ? count : null
  if (data.has_more && count <= page * perPage) total = null
  if (total !== null && rows.length && count < end) total = data.has_more ? null : end
  const last = total === null ? null : Math.max(1, Math.ceil(total / perPage))
  const hasNext = page < maxPage && (last === null ? !!data.has_more : page < last)
  return {
    page, perPage, total, start, end, last, hasNext, rows,
    chart: data.view_kind === 'text' ? null : chartView(data.chart),
    numbers: pageNumbers(page, Math.min(maxPage, last || page + Number(hasNext))),
    columns: Array.isArray(data.columns) ? data.columns : [],
    // 历史 SKU 首屏快照保存的是模型指令，打开旧会话时不会重新经过后端格式化。
    note: !live && data.tool === 'erp.master.products_skus_boms' ? '' : data.note || '',
    ms: live && data.ms != null ? data.ms : null
  }
}

function pageError(error) {
  const status = error.response?.status
  if (status === 403) return '当前账号已无权读取该表格。'
  if (status === 404) return '未找到这张表格，请重新打开对话。'
  if (status === 502) return '暂时无法读取表格数据，请稍后重试。'
  if (error.isAxiosError && !status) return '表格加载失败，请检查网络后重试。'
  return '表格加载失败，请稍后重试。'
}

export default {
  name: 'AiPagedTableCard',
  components: { FinanceChart },
  props: {
    sessionId: [Number, String],
    messageId: [Number, String],
    card: { type: Object, required: true }
  },
  data() {
    return { sizes, tables: [], revision: 0 }
  },
  computed: {
    // structured_card 可能早于 done 到达，此时 local-assistant-* 只是分支定位用的临时标识。
    ready() {
      return [this.sessionId, this.messageId].every(id => /^[1-9]\d*$/.test(String(id)))
    }
  },
  watch: {
    card: { immediate: true, handler: 'resetTables' },
    sessionId: 'resetTables',
    messageId(id, previous) {
      // 流式回答的 done 只回填正式 ID，同一张卡片保留用户刚刚选择的展开状态与视图。
      if (/^local-assistant-\d+$/.test(previous) && this.ready) return
      this.resetTables()
    }
  },
  methods: {
    resetTables() {
      const tables = Array.isArray(this.card.tables) ? this.card.tables : []
      // 不同消息会重复使用 t0、t1 等编号。换卡时重建子树，让 FinanceChart 释放旧实例与尺寸监听。
      this.revision++
      this.tables = tables.slice(0, 3).map((data, index) => {
        const page = pageData(data)
        return {
          title: data.title || '业务明细', ...page, seq: 0, pending: null, failure: null,
          expanded: typeof data.default_expanded === 'boolean' ? data.default_expanded : index === 0,
          activeMode: data.display_mode === 'chart' && page.chart ? 'chart' : 'table'
        }
      })
    },
    showPager(table) {
      return table.activeMode === 'table' || table.page > 1 || table.hasNext ||
        table.total > table.perPage || table.perPage !== sizes[0]
    },
    columnClass(key) {
      if (/(?:^|_)amount$/.test(key)) return 'nowrap amount'
      return /(?:^|_)(?:code|no|date)$/.test(key) ? 'nowrap identifier' : ''
    },
    cellText(value) {
      return value == null || value === '' ? '—' : value
    },
    async load(table, index, page, perPage = table.perPage, adjust = true) {
      if (!this.ready || page < 1 || page > maxPage || (table.pending?.page === page && table.pending.perPage === perPage)) return
      // 同一回答内各表独立翻页。只有本表最后一次请求可以整体替换可见页，失败时保留旧行和页码。
      const seq = ++table.seq
      const current = () => !this._isDestroyed && this.tables[index] === table && table.seq === seq
      table.pending = { page, perPage }
      table.failure = null
      try {
        const { data } = await fetchAiSessionTablePage(this.sessionId, {
          message_id: this.messageId, table_index: index, page, per_page: perPage
        })
        if (!current()) return
        const result = data?.data
        if (!Array.isArray(result?.rows) || !Array.isArray(result.columns) ||
          Number(result.page) !== page || Number(result.per_page) !== perPage) {
          throw new Error('无效的表格数据')
        }
        const next = pageData(result, true)
        // 未报告总数的上游可能恰好满页结束，试探下一页返回空时停在原页，不能把本页的 0 当作全表清空。
        if (table.total === null && page === table.page + 1 && !next.rows.length && !next.hasNext) {
          Object.assign(table, {
            total: table.end, last: table.page, hasNext: false, numbers: pageNumbers(table.page, table.page), ms: next.ms
          })
          return
        }
        // 实时删除可能使原目标页消失。最多回查一次新的末页，避免数据持续变化时循环请求。
        if (adjust && next.last !== null && next.page > next.last && !next.rows.length) {
          return this.load(table, index, next.last, perPage, false)
        }
        Object.assign(table, next)
        if (!next.chart) table.activeMode = 'table'
        this.$nextTick(() => {
          // 折叠或切到图表时明细节点会卸载，不能再按可见节点顺序定位。
          const scroll = this.$refs['scroll-' + index]?.[0]
          if (current() && scroll) scroll.scrollTop = 0
        })
      } catch (error) {
        if (current()) table.failure = { page, perPage, message: pageError(error) }
      } finally {
        if (current()) table.pending = null
      }
    }
  }
}
</script>

<style scoped>
.paged-tables,
.paged-tables * {
  box-sizing: border-box;
  min-width: 0;
}
.paged-tables {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
  margin: 14px 0 4px;
  font-size: 12px;
  line-height: 1.6;
  font-variant-numeric: tabular-nums;
  color: #475569;
}
.table-card {
  max-width: 100%;
  border: 1px solid #dce8e1;
  border-radius: 10px;
  background: #fff;
  overflow-wrap: anywhere;
}
.table-card.collapsed {
  background: #f6fbf8;
}
.card-head,
.title-group,
.page-info,
.modes,
.highlights,
.card-foot,
.controls,
.pages,
.sizes,
.page-error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.card-head,
.card-foot,
.page-error {
  justify-content: space-between;
  padding: 10px 12px;
}
.card-head {
  cursor: pointer;
  border-radius: 10px;
}
.collapsed .card-head {
  padding-block: 8px;
}
.card-head:hover {
  background: #f0faf4;
}
.title-group {
  flex: 1 1 auto;
  max-width: 100%;
}
.collapsed .title-group {
  flex-basis: 180px;
}
.title-group strong {
  display: flex;
  align-items: center;
  color: #1e352a;
  font-size: 14px;
}
.title-group i,
.elapsed i,
.page-error i {
  margin-right: 5px;
  vertical-align: middle;
}
.title-group i {
  flex: none;
  color: #008b4b;
  font-size: 16px;
}
.page-info,
.controls {
  margin-left: auto;
  justify-content: flex-end;
}
.badge,
.range,
.page-info,
.summary > span:first-child {
  white-space: nowrap;
}
.badge {
  border-radius: 99px;
  padding: 2px 8px;
}
.kind {
  border: 1px solid #dce8e1;
  background: #fff;
  color: #4d695a;
  font-size: 11px;
}
.total {
  background: #e7f7ec;
  color: #00763f;
  font-weight: 600;
}
.range,
.elapsed,
.note,
.empty {
  color: #64748b;
}
.elapsed {
  background: #f3f6f4;
}
.table-body {
  position: relative;
  border-top: 1px solid #e8f0eb;
}
.card-foot {
  border-top: 1px solid #e8f0eb;
}
.chart-panel {
  padding: 12px;
}
.chart-title {
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 700;
  color: #1e352a;
}
.chart-subtitle {
  margin: -5px 0 8px;
  color: #64748b;
}
.highlights {
  align-items: stretch;
  margin-bottom: 12px;
}
.highlight {
  flex: 1 1 130px;
  border: 1px solid #dce8e1;
  border-radius: 8px;
  padding: 8px 10px;
  background: #fff;
}
.highlight strong {
  display: block;
  margin-top: 2px;
  font-size: 18px;
  font-variant-numeric: tabular-nums;
  line-height: 1.4;
  color: #00763f;
}
.highlight .negative {
  color: #dc2626;
}
.table-scroll {
  max-width: 100%;
  max-height: min(440px, 42vh);
  overflow-x: auto;
  overflow-y: auto;
  scrollbar-color: #c4d9cc #f6faf8;
  scrollbar-width: thin;
}
table {
  width: 100%;
  border-spacing: 0;
  border-collapse: separate;
  font-size: 13px;
  color: #334155;
  text-align: left;
}
.table-scroll th,
.table-scroll td {
  min-width: 72px;
  max-width: 300px;
  padding: 8px;
  text-align: left;
  vertical-align: top;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.table-scroll th {
  position: sticky;
  top: 0;
  background: #f4faf6;
  color: #365344;
  box-shadow: inset 0 -1px #e2eee6;
}
.table-scroll th,
.table-scroll .nowrap {
  white-space: nowrap;
  max-width: none;
  overflow-wrap: normal;
}
.table-scroll .identifier {
  width: 1%;
  min-width: 0;
}
.table-scroll .amount {
  text-align: right;
  padding-right: 10px;
}
tbody tr + tr td {
  border-top: 1px solid #edf2ee;
}
tbody tr:hover {
  background: #f7fbf8;
}
.empty {
  padding: 22px;
  text-align: center;
}
.loading {
  position: absolute;
  inset: 0;
  z-index: 1;
  display: grid;
  place-items: center;
  background: rgba(245, 252, 248, .7);
}
.loading span {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 6px 12px;
  border-radius: 20px;
  background: #fff;
  color: #00763f;
  box-shadow: 0 2px 10px rgba(33, 85, 53, .1);
}
.spinner {
  width: 14px;
  height: 14px;
  border: 2px solid #ccead8;
  border-top-color: #008b4b;
  border-radius: 50%;
  animation: page-spin .8s linear infinite;
}
@keyframes page-spin {
  to {
    transform: rotate(360deg);
  }
}
.page-error {
  background: #fffbeb;
  color: #92400e;
}
.summary {
  flex: 1 1 90px;
}
.note {
  display: block;
  margin-top: 3px;
}
.pages {
  gap: 4px;
}
.sizes,
.modes {
  gap: 2px;
  padding: 2px;
  border-radius: 16px;
  background: #f1f6f3;
}
.modes {
  background: #eaf6ef;
  cursor: default;
}
.table-card button {
  flex: none;
  min-width: 28px;
  min-height: 28px;
  padding: 3px 7px;
  border: 1px solid #dce8e1;
  border-radius: 6px;
  background: #fff;
  color: #334b3f;
  font: inherit;
  white-space: nowrap;
  cursor: pointer;
}
.table-card .toggle {
  background: transparent;
  border-color: transparent;
  color: #00763f;
}
.sizes button,
.modes button {
  min-height: 26px;
  border-color: transparent;
  border-radius: 14px;
  background: transparent;
}
.modes button {
  padding-inline: 12px;
}
button:enabled:not([aria-pressed="true"]):hover {
  border-color: #008b4b;
  background: #f0fdf4;
  color: #00763f;
}
button:disabled {
  cursor: default;
  color: #87978d;
  background: #f8faf9;
}
button[aria-current="page"],
button[aria-pressed="true"] {
  border-color: #008b4b;
  background: #008b4b;
  color: #fff;
}
button:focus-visible,
.table-scroll:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: -2px;
}
button[aria-pressed="true"]:focus-visible {
  outline-color: #fff;
  outline-offset: -4px;
}
@media (max-width: 780px) {
  .card-head,
  .card-foot,
  .chart-panel {
    padding: 8px;
  }
  .pages,
  .controls {
    justify-content: center;
  }
  .controls {
    width: 100%;
  }
}
@media (prefers-reduced-motion: reduce) {
  .spinner {
    animation: none;
  }
  .table-card button {
    transition: none;
  }
}
</style>
