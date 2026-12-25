<template>
  <el-dialog
    class="notification-history"
    :visible="true"
    append-to-body
    width="min(920px, calc(100vw - 48px))"
    top="6vh"
    title="全站通知中心"
    @close="$emit('close')"
  >
    <header slot="title">
      <strong>全站通知中心</strong>
      <span class="pill success">支持一对多实时推送 · 自动消警</span>
    </header>
    <div class="filters">
      <nav aria-label="通知分类">
        <button v-for="tab in tabs" :key="tab.value" :aria-pressed="tab === current" @click="select(tab)">
          {{ tab.source === 'approval' ? '审批通知' : tab.label }}
        </button>
      </nav>
      <div v-if="current.source === 'system'" class="search-controls">
        <el-select v-model="status" size="small" aria-label="通知状态" @change="search">
          <el-option v-for="(label, value) in statuses" :key="value" :label="label" :value="value" />
        </el-select>
        <el-input
          v-model="input"
          placeholder="请输入单号/内容…"
          size="small"
          clearable
          maxlength="100"
          @keyup.enter.native="search"
          @clear="search"
        />
        <button class="primary" @click="search">搜索</button>
        <button :title="markHint" :disabled="marking" @click="$emit('read-all', current)">全部标为已读</button>
      </div>
      <template v-else>
        <span v-if="current.source === 'inventory'">未读库存预警</span>
        <button class="link" @click="$emit('navigate', current.workbench)">
          前往{{ current.label }}工作台 <i class="el-icon-arrow-right" />
        </button>
      </template>
    </div>

    <div ref="scroll" v-loading="loading" class="records">
      <table>
        <thead>
          <tr>
            <th>级别/分类</th>
            <th>通知标题与详细原因</th>
            <th>关联单据</th>
            <th>状态</th>
            <th>时间</th>
            <th>操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.key">
            <td><span class="pill" :class="row.status === 'resolved' ? 'success' : row.level">{{ row.label }}</span></td>
            <td><strong>{{ row.title }}</strong><div class="content">{{ row.content }}</div></td>
            <td><div v-for="(number, i) in numbers(row)" :key="i">{{ number }}</div></td>
            <td>
              <span class="pill" :class="{ danger: row.status === 'unread', warning: row.status === 'read', success: row.status === 'resolved' }">
                {{ statusLabel(row) }}
              </span>
            </td>
            <td><time :title="formatTime(row.notified_at)">{{ formatTime(row.notified_at, 16).slice(5) }}</time></td>
            <td>
              <button v-if="row.target || !row.read_at" class="link" @click="$emit('visit', row)">
                {{ !row.target ? '标为已读' : row.status === 'unread' ? row.unreadAction : '查看' }}
              </button>
              <span v-else>—</span>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-if="failed" role="alert">通知加载失败，<button class="link" @click="load()">重新加载</button></p>
      <p v-else-if="!loading && !rows.length">暂无符合条件的{{ current.source === 'system' ? '系统通知' : '通知' }}</p>
    </div>

    <el-pagination
      slot="footer"
      background
      layout="total, sizes, prev, pager, next, jumper"
      :pager-count="5"
      :page-sizes="[10, 20, 50, 100]"
      :page-size="perPage"
      :current-page="page"
      :total="total"
      @size-change="changeSize"
      @current-change="changePage"
    />
  </el-dialog>
</template>

<script>
import { getNotifications } from '@/api/erp/notifications'
import { listApprovalNotifications } from '@/api/erp/approval'
import { listUnreadInventoryAlerts } from '@/api/erp/inventory'
import { erpDateTime } from '@/utils/dateTime'

export default {
  name: 'NotificationCenterDialog',
  props: {
    tabs: { type: Array, required: true },
    initialTab: { type: String, required: true },
    normalize: { type: Function, required: true },
    isCurrent: { type: Function, required: true },
    marking: Boolean,
    markHint: String
  },
  data() {
    return {
      selected: this.initialTab, status: 'all', input: '', keyword: '',
      statuses: { all: '全部状态', unread: '未读 · 待处置', read: '已读 · 待处置', resolved: '已自动消警' },
      rows: [], page: 1, perPage: 10, total: 0, sequence: 0,
      failed: false, loading: false
    }
  },
  computed: {
    current() { return this.tabs.find(tab => tab.value === this.selected) || this.tabs[0] }
  },
  watch: {
    'current.value'(value) {
      // 仅因未读而展示的分类在最后一条已读或消警后会消失，列表也要切回全部。
      if (value !== this.selected) this.select(this.current)
    }
  },
  created() { this.load() },
  beforeDestroy() { this.sequence++ },
  methods: {
    formatTime: erpDateTime,
    numbers(row) { return (row.business_no || '—').split(' / ') },
    statusLabel(row) {
      if (row.source === 'system') return this.statuses[row.status]
      return row.status === 'read' ? '已读' : '未读'
    },
    select(tab) {
      this.selected = tab.value
      this.input = ''
      this.status = 'all'
      this.search()
    },
    search() {
      this.keyword = this.input.trim()
      this.changePage(1)
    },
    changeSize(value) {
      this.perPage = value
      this.changePage(1)
    },
    changePage(page) {
      this.page = page
      this.load()
    },
    refresh(source) {
      if (!source || this.current.source === source) this.load(true)
    },
    async load(silent = false) {
      if (!this.isCurrent()) return
      const sequence = ++this.sequence
      const valid = () => this.isCurrent() && this.sequence === sequence
      const params = { page: this.page, per_page: this.perPage }
      const { source, value } = this.current
      this.failed = false
      if (!silent) {
        this.loading = true
        this.rows = []
        if (this.$refs.scroll) this.$refs.scroll.scrollTop = 0
      }
      try {
        // 审批状态、库存共享已读与个人通知语义不同，分别调用各自的分页接口。
        let result
        if (source === 'system') {
          result = await getNotifications({ ...params, category: value || undefined, status: this.status, keyword: this.keyword || undefined })
        } else {
          const { data } = source === 'approval' ? await listApprovalNotifications(params) : await listUnreadInventoryAlerts(params)
          result = { items: data.data, total: data.total }
        }
        if (!valid()) return
        const last = Math.max(1, Math.ceil(result.total / this.perPage))
        if (this.page > last) return this.changePage(last)
        this.rows = result.items.map(row => this.normalize(row, source))
        this.total = Number(result.total)
      } catch {
        if (valid()) {
          this.rows = []
          this.failed = true
          this.total = 0
        }
      } finally {
        if (valid()) this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.notification-history ::v-deep .el-dialog {
  border-radius: 10px;
}
.notification-history ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__header {
  padding: 18px 56px 18px 24px;
  border-bottom: 1px solid #e2e8f0;
}
.notification-history ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__body {
  display: flex;
  flex-direction: column;
  max-height: 65vh;
  padding: 0 24px;
}
.notification-history ::v-deep .el-dialog__footer {
  padding: 16px 24px 20px;
}
.notification-history ::v-deep .el-dialog__headerbtn:hover .el-dialog__close,
.notification-history ::v-deep .el-dialog__headerbtn:focus .el-dialog__close {
  color: #008b4b;
}
header, .filters, .search-controls, nav, .el-pagination {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  min-width: 0;
}
header {
  font-size: 17px;
  color: #0f172a;
}
header .pill {
  border-radius: 20px;
  border: 1px solid #bbf7d0;
}
.filters {
  flex: 0 0 auto;
  padding: 16px 0;
  font-size: 13px;
}
.search-controls {
  flex: 1 1 480px;
  gap: inherit;
}
nav {
  flex: 1 1 auto;
  gap: 2px;
  padding: 2px;
  border: 1px solid #dce2ea;
  border-radius: 7px;
}
button {
  border: 1px solid #dce2ea;
  background: #fff;
  color: #1e293b;
  font: inherit;
  cursor: pointer;
  min-height: 32px;
  padding: 0 12px;
  border-radius: 5px;
}
nav button {
  flex-grow: 1;
  white-space: nowrap;
  min-height: 26px;
  padding: 0 10px;
  border: none;
}
button:hover:not(:disabled) {
  color: #00763f;
  border-color: #bbf7d0;
}
button:disabled {
  cursor: default;
  color: #94a3b8;
}
button.primary, button[aria-pressed="true"] {
  border-color: #008b4b;
  background: #008b4b;
  color: #fff;
}
button:is(.primary, [aria-pressed="true"]):hover:not(:disabled) {
  background: #00763f;
  color: #fff;
}
button.link {
  color: #008b4b;
  border: 0;
  padding: 0;
  background: transparent;
}
.filters .el-input {
  flex: 1 1 150px;
  min-width: 130px;
}
.filters .el-select {
  width: 135px;
}
.records {
  min-height: 92px;
  overflow-y: auto;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.55;
}
.records p {
  text-align: center;
  color: #64748b;
  margin: 24px auto;
}
table {
  width: 100%;
  table-layout: fixed;
  border-collapse: separate;
  border-spacing: 0;
  text-align: left;
}
th, td {
  padding: 12px 8px;
  border-bottom: 1px solid #edf1f5;
  overflow-wrap: anywhere;
}
th {
  position: sticky;
  top: 0;
  background: #f8fafc;
}
th:first-child { width: 13%; }
th:nth-child(3) { width: 19%; }
th:nth-child(4) { width: 14%; }
th:nth-child(5) { width: 13%; }
th:last-child { width: 92px; }
tbody tr:hover { background: #fafcfc; }
.content {
  color: #475569;
  white-space: pre-wrap;
}
.pill {
  display: inline-block;
  white-space: nowrap;
  padding: 3px 7px;
  color: #475569;
  background: #f1f5f9;
  border-radius: 5px;
  line-height: 1.4;
  font-size: 12px;
}
.danger {
  color: #b91c1c;
  background: #fef2f2;
}
.warning {
  color: #a16207;
  background: #fffbeb;
}
.success {
  color: #00763f;
  background: #f0fdf4;
}
.el-pagination {
  justify-content: flex-end;
  gap: 8px 0;
  white-space: normal;
  padding: 0;
}
@media (max-width: 780px) {
  .notification-history ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__body {
    padding: 0 14px;
  }
  .notification-history ::v-deep .el-dialog__footer {
    padding: 12px 14px;
  }
  .filters {
    gap: 8px;
    padding: 10px 0;
  }
  nav {
    flex-basis: 100%;
  }
  nav button {
    padding: 0 5px;
  }
  thead { display: none; }
  table, tbody { display: block; }
  tr {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 12px;
    padding: 12px 0;
    border-bottom: 1px solid #edf1f5;
  }
  td {
    padding: 0;
    border: 0;
    min-width: 0;
  }
  td:nth-child(2), td:nth-child(3) { flex-basis: 100%; }
  td:nth-child(3) { color: #475569; }
  td:nth-child(4), td:nth-child(5) { order: -1; }
  td:last-child { margin-left: auto; }
  .el-pagination { justify-content: center; }
  .el-pagination ::v-deep .el-pagination__jump { margin-left: 0; }
}
@media (max-width: 480px) {
  .el-pagination ::v-deep :is(.el-pager li, button) {
    margin: 0 1px !important;
    min-width: 24px !important;
  }
  .el-pagination ::v-deep .el-pagination__jump { display: none; }
  .notification-history ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__header {
    padding: 12px 46px 12px 14px;
  }
}
</style>
