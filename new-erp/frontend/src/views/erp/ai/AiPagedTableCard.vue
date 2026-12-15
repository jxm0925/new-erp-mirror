<template>
  <div class="paged-tables">
    <section v-for="(table, index) in tables" :key="index" class="table-card" :aria-label="table.title">
      <header class="card-head">
        <div class="title-group">
          <strong><i class="el-icon-s-grid" aria-hidden="true"></i>{{ table.title }}</strong>
          <span v-if="table.total !== null" class="badge total">共 {{ table.total }} 条</span>
          <span v-if="table.rows.length" class="range">第 {{ table.start }}–{{ table.end }} 条</span>
        </div>
        <div class="page-info">
          <span v-if="table.ms !== null" class="badge elapsed"><i class="el-icon-timer" aria-hidden="true"></i>{{ table.ms }} ms</span>
          <span>第 {{ table.page }} 页</span>
        </div>
      </header>

      <div class="table-body" :aria-busy="String(!!table.pending)">
        <div ref="scroll" class="table-scroll" tabindex="0" role="region" :aria-label="table.title + '明细'">
          <table v-if="table.columns.length && table.rows.length" :aria-label="table.title">
            <thead>
              <tr>
                <th v-for="column in table.columns" :key="column.key" :class="{ nowrap: isIdentifier(column.key) }" scope="col">{{ column.label }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, rowIndex) in table.rows" :key="rowIndex">
                <td v-for="column in table.columns" :key="column.key" :class="{ nowrap: isIdentifier(column.key) }">{{ cellText(row[column.key]) }}</td>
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
      <footer class="card-foot">
        <div class="summary" aria-live="polite">
          <span>第 {{ table.page }}<template v-if="table.last !== null"> / {{ table.last }}</template> 页</span>
          <span v-if="table.note" class="note">{{ table.note }}</span>
        </div>
        <div class="controls">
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
    </section>
  </div>
</template>

<script>
import { fetchAiSessionTablePage } from '../../../api/erp/ai'

const sizes = [10, 20, 50]
// 与会话翻页接口的页码上限一致，保留真实总数，不给出后端无法执行的跳转。
const maxPage = 1000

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
  props: {
    sessionId: [Number, String],
    messageId: [Number, String],
    card: { type: Object, required: true }
  },
  data() {
    return { sizes, tables: [] }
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
    messageId: 'resetTables'
  },
  methods: {
    resetTables() {
      const tables = Array.isArray(this.card.tables) ? this.card.tables : []
      this.tables = tables.slice(0, 3).map(data => ({
        title: data.title || '业务明细', ...pageData(data), seq: 0, pending: null, failure: null
      }))
    },
    isIdentifier(key) {
      return /(?:^|_)(?:code|no|date)$/.test(key)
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
        this.$nextTick(() => {
          if (current() && this.$refs.scroll?.[index]) this.$refs.scroll[index].scrollTop = 0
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
  gap: 14px;
  margin: 14px 0 4px;
  font-size: 12px;
  line-height: 1.6;
  font-variant-numeric: tabular-nums;
  color: #475569;
}
.table-card {
  max-width: 100%;
  border: 1px solid #dce8e1;
  border-radius: 12px;
  background: #fff;
  overflow-wrap: anywhere;
}
.card-head,
.title-group,
.page-info,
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
.title-group strong {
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
  border-block: 1px solid #e8f0eb;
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
  min-width: 100px;
  max-width: 300px;
  padding: 9px 12px;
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
.sizes {
  gap: 2px;
  padding: 2px;
  border-radius: 16px;
  background: #f1f6f3;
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
.sizes button {
  min-height: 26px;
  border-color: transparent;
  border-radius: 14px;
  background: transparent;
}
button:enabled:hover {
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
@media (max-width: 780px) {
  .card-head,
  .card-foot {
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
