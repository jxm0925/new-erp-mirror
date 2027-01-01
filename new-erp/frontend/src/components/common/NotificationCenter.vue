<template>
  <div v-if="active" class="notification-center">
    <el-popover
      :value="open"
      placement="bottom-end"
      width="432"
      trigger="manual"
      append-to-body
      popper-class="erp-notification-popover"
      @show="refresh()"
    >
      <button slot="reference" ref="bell" type="button" class="bell" :aria-label="'通知中心，' + total + ' 条未读'"
        :aria-expanded="String(open)" @click.stop="open = !open">
        <el-badge :value="total" :hidden="!total" :max="99"><i class="el-icon-bell" /></el-badge>
      </button>
      <section ref="preview" class="preview">
        <header>
          <strong>通知中心</strong>
          <span class="connection" :class="{ connected }">{{ connected ? '实时已连接' : '离线降级' }}</span>
          <button v-if="current.workbench" class="link" @click="navigate(current.workbench)">查看工作台</button>
          <button v-else class="link" :disabled="marking || !systemUnread" :title="markHint" @click="readAll(current)">全部已读</button>
          <button class="link" @click="showDialog">查看全部</button>
        </header>
        <nav aria-label="通知分类">
          <button
            v-for="tab in tabs"
            :key="tab.value"
            :aria-pressed="tab === current"
            @click="selectTab(tab)"
          >{{ tab.label }} ({{ tab.count }})</button>
        </nav>
        <div class="entries">
          <p v-for="source in failed" :key="source" role="alert">
            {{ sources[source] }}加载失败
            <button class="link" @click="refresh(source)">重试</button>
          </p>
          <p v-if="!preview.length && !failed.length">{{ busy ? '正在加载通知' : '暂无未读通知' }}</p>
          <button
            v-for="item in preview"
            :key="item.key"
            class="entry"
            :class="item.level"
            @click="visit(item)"
          >
            <span class="heading">
              <strong>{{ item.title }}</strong>
              <span class="badge">{{ item.label }}</span>
              <time :title="formatTime(item.notified_at)">{{ relative(item.notified_at) }}</time>
            </span>
            <span class="summary" :title="message(item)">{{ message(item) }}</span>
            <span class="link">{{ action(item) }} <i class="el-icon-arrow-right" /></span>
          </button>
        </div>
      </section>
    </el-popover>

    <notification-center-dialog
      v-if="dialog"
      ref="dialog"
      :tabs="tabs"
      :initial-tab="current.value"
      :normalize="normalize"
      :is-current="isCurrent"
      :marking="marking"
      :mark-hint="markHint"
      @close="dialog = false"
      @read-all="readAll"
      @visit="visit"
      @navigate="navigate"
    />

    <aside ref="toastStack" class="toast-stack" aria-live="polite">
      <article
        v-for="toast in toasts"
        :key="toast.id"
        class="toast"
        :class="toast.items[0].level"
        @mouseenter="clearTimer(toast)"
        @mouseleave="expire(toast)"
      >
        <header>
          <i :class="toast.items[0].category === 'production_order_confirm' ? 'el-icon-document-checked' : 'el-icon-bell'" />
          <strong>{{ toast.items[0].title }}</strong>
          <time>{{ relative(toast.items[0].notified_at) }}</time>
          <button aria-label="关闭通知" class="el-icon-close" @click="dismiss(toast)" />
        </header>
        <p>{{ message(toast.items[0]) }}</p>
        <footer>
          <span v-if="toast.items.length > 1">共 {{ toast.items.length }} 条新通知</span>
          <button @click="dismiss(toast)">稍后查看</button>
          <button class="primary" @click="visit(toast.items[0])">{{ action(toast.items[0], true) }}</button>
        </footer>
      </article>
    </aside>
  </div>
</template>

<script>
import { getNotificationSummary, getNotifications, markNotificationRead, markAllNotificationsRead } from '@/api/erp/notifications'
import { listApprovalNotifications, readApprovalNotification } from '@/api/erp/approval'
import { listUnreadInventoryAlerts } from '@/api/erp/inventory'
import { connectApprovalTasks, connectInventoryAlerts, disconnectRealtime, getRealtimeState, onRealtimeStateChange, subscribeUserNotifications } from '@/services/erpRealtime'
import { emitSystemNotification } from '@/utils/notificationBus'
import { canAccessRoute, sessionAccess } from '@/utils/routeAccess'
import { canApproveDefect } from '@/utils/purchaseDocumentAccess'
import { erpDateTime } from '@/utils/dateTime'
import NotificationCenterDialog from './NotificationCenterDialog.vue'

const sources = { system: '系统通知', approval: '审批通知', inventory: '库存预警', category: '分类通知' }
const production = ['production_block', 'production_pause']
const categoryLabels = {
  production: '生产告警', production_order_confirm: '待生产确认', drawing_request: '图纸需求',
  lead_assign: '线索分配', purchase_defect_approval: '不合格品审批'
}
const statusLabels = { out_of_stock: '缺货', low_stock: '低库存', over_stock: '超储', normal: '正常' }
const stamp = value => Date.parse(String(value).replace(' ', 'T')) || 0
const group = key => production.includes(key) ? 'production' : key

function inventoryNotice(row) {
  const id = row.alert_id || row.id
  const item = row.item || row
  const critical = row.severity === 'critical'
  const status = statusLabels[row.alert_status] || row.alert_status
  return {
    id, title: '库存预警 · ' + (item.item_name || item.item_code || '物料'),
    content: row.alert_status === 'normal' ? '库存已恢复正常' :
      '当前可用库存 ' + row.available_qty + '，' + status + (critical ? '（严重）' : ''),
    level: critical ? 'danger' : row.alert_status === 'normal' ? 'success' : 'warning',
    business_no: item.item_code, notified_at: row.last_changed_at || row.occurred_at,
    target_route: '/inventory/alerts/' + id, status: 'unread'
  }
}

function approvalNotice(row) {
  // 原频道推送的是任务，未必产生站内通知。任务 ID 不能拿去调用通知已读接口。
  const taskId = row.approval_task_id || row.task?.id
  return {
    ...row, level: 'warning', status: String(row.status || 'unread').toLowerCase(),
    business_no: row.task?.task_no, target_route: taskId ? '/approvals/tasks/' + taskId : '/approvals/tasks'
  }
}

export default {
  name: 'NotificationCenter',
  components: { NotificationCenterDialog },
  props: {
    session: { type: Object, required: true },
    isSessionCurrent: { type: Function, required: true }
  },
  data: () => ({
    active: true, open: false, dialog: false, marking: false, connected: false,
    now: Date.now(), selected: '', sources,
    summary: {}, approvals: [], inventory: [], filtered: [],
    approvalCount: 0, inventoryCount: 0,
    loading: {}, errors: {}, toasts: []
  }),
  computed: {
    total() { return Number(this.summary.unread_count || 0) + this.approvalCount + this.inventoryCount },
    tabs() {
      const tabs = [{ value: '', label: '全部', count: this.total, source: 'system' }]
      const counts = this.summary.category_counts || {}
      const labels = { ...categoryLabels, ...this.summary.category_labels }
      const access = {
        production: this.session.production,
        production_order_confirm: this.$can('production.order_confirm'),
        purchase_defect_approval: canApproveDefect(this.$can),
        drawing_request: this.session.drawingRequest,
        lead_assign: this.session.leadAssign
      }
      const keys = new Set([...Object.keys(labels).map(group), ...Object.keys(counts).map(group)])
      keys.forEach(value => {
        const count = value === 'production'
          ? production.reduce((sum, key) => sum + Number(counts[key] || 0), 0)
          : Number(counts[value] || 0)
        // 全局排产页签随菜单权限收回，其他分类仍允许指定收件人找到本人未读。
        if (value in access && !access[value] && (['production_order_confirm', 'purchase_defect_approval'].includes(value) || count <= 0)) return
        tabs.push({ value, source: 'system', label: labels[value] || value, count })
      })
      if (this.session.approval) tabs.push({ value: 'legacy:approval', source: 'approval', label: '审批', count: this.approvalCount, workbench: '/approvals/tasks' })
      if (this.session.inventory) tabs.push({ value: 'legacy:inventory', source: 'inventory', label: '库存预警', count: this.inventoryCount, workbench: '/inventory/alerts' })
      return tabs
    },
    current() { return this.tabs.find(tab => tab.value === this.selected) || this.tabs[0] },
    systemUnread() { return this.current.value ? this.current.count : this.summary.unread_count },
    markHint() { return '标记本人的系统通知，审批和库存预警在各自工作台处理' },
    visibleSources() {
      if (this.current.workbench) return [this.current.source]
      if (this.current.value) return ['category']
      return ['system', 'approval', 'inventory']
    },
    failed() { return this.visibleSources.filter(source => this.errors[source]) },
    busy() { return this.visibleSources.some(source => this.loading[source]) },
    preview() {
      const rows = { system: this.summary.items || [], approval: this.approvals, inventory: this.inventory, category: this.filtered }
      return this.visibleSources.flatMap(source => rows[source].map(row => this.normalize(row, source === 'category' ? 'system' : source)))
        .sort((a, b) => stamp(b.notified_at) - stamp(a.notified_at)).slice(0, 10)
    }
  },
  watch: {
    open(visible) {
      if (visible) {
        document.addEventListener('click', this.dismissOutside, true)
        document.addEventListener('keydown', this.dismissEscape)
      } else this.unbindPreview()
    },
    '$route.path'() { this.open = this.dialog = false }
  },
  mounted() {
    this.sequences = {}
    this.changedSources = new Set()
    this.stops = []
    this.toastId = 0
    if (!this.isCurrent()) return
    // 脱离顶栏的层叠上下文，让实时告警可以显示在弹窗上方。
    const stack = this.$refs.toastStack
    if (stack && stack.parentNode !== document.body) document.body.appendChild(stack)
    this.stops.push(subscribeUserNotifications(this.session.userId, {
      onPushed: payload => this.onSystem('pushed', payload),
      onResolved: payload => this.onSystem('resolved', payload)
    }))
    if (this.session.approval) this.stops.push(connectApprovalTasks(this.session.userId, this.onApproval))
    if (this.session.inventory) {
      this.stops.push(connectInventoryAlerts(this.onInventory))
      window.addEventListener('erp:inventory-alert-read', this.inventoryRead)
    }
    this.connected = getRealtimeState() === 'connected'
    this.stops.push(onRealtimeStateChange(state => {
      if (!this.isCurrent()) return
      if (!this.connected && state === 'connected') this.refresh()
      this.connected = state === 'connected'
    }))
    this.refresh()
    this.poll = setInterval(() => {
      this.now = Date.now()
      if (!this.connected && !document.hidden) this.refresh()
    }, 60000)
  },
  beforeDestroy() { this.stop() },
  methods: {
    formatTime: erpDateTime,
    dismissOutside(event) {
      // 弹层挂在 body 上，不能仅用顶栏元素判断点击是否来自通知内容。
      if (this.$refs.bell?.contains(event.target) || this.$refs.preview?.contains(event.target)) return
      this.open = false
    },
    dismissEscape(event) {
      if (event.key !== 'Escape') return
      this.open = false
      this.$refs.bell?.focus()
    },
    unbindPreview() {
      document.removeEventListener('click', this.dismissOutside, true)
      document.removeEventListener('keydown', this.dismissEscape)
    },
    isCurrent() {
      return this.active && this.isSessionCurrent(this.session.generation, this.session.key)
    },
    stop() {
      this.unbindPreview()
      if (!this.active) return
      // 在根节点的 v-if 释放 ref 前，移除本会话挂到 body 的弹卡。
      this.toasts.forEach(this.clearTimer)
      this.toasts = []
      const stack = this.$refs.toastStack
      if (stack && stack.parentNode === document.body) document.body.removeChild(stack)
      // 换号时父组件先同步调用，避免旧请求在下一轮 DOM 更新前覆盖新会话或发起导航。
      this.active = this.open = this.dialog = false
      clearInterval(this.poll)
      clearTimeout(this.refreshTimer)
      this.summary = {}
      this.approvals = this.inventory = this.filtered = []
      this.approvalCount = this.inventoryCount = 0
      window.removeEventListener('erp:inventory-alert-read', this.inventoryRead)
      this.stops.forEach(stop => stop())
      disconnectRealtime()
    },
    normalize(row, source) {
      const item = source === 'approval' ? approvalNotice(row) : source === 'inventory' ? inventoryNotice(row) : row
      const label = source === 'system' ? this.summary.category_labels?.[item.category] || item.category_label ||
        categoryLabels[group(item.category)] || item.category : sources[source]
      // 技术页还允许只看工单的人进入，图纸详情需单独检查技术权限。
      const route = item.target_route && this.$router.resolve(item.target_route).route
      const canOpen = (item.category !== 'drawing_request' || this.session.drawingRequest) &&
        (item.category !== 'purchase_defect_approval' || canApproveDefect(this.$can))
      const target = canOpen && route && !route.redirectedFrom && canAccessRoute(route, sessionAccess()) ? item.target_route : null
      const unreadAction = ['production_order_confirm', 'drawing_request', 'lead_assign', 'purchase_defect_approval'].includes(item.category) && item.action_label || '去处理'
      return { ...item, source, label, target, unreadAction, key: source + ':' + (item.event_group_key || item.id) }
    },
    relative(value) {
      const at = stamp(value)
      if (!at) return ''
      const minutes = Math.floor((this.now - at) / 60000)
      if (minutes < 1) return '刚刚'
      if (minutes < 60) return minutes + '分钟前'
      if (minutes < 1440) return Math.floor(minutes / 60) + '小时前'
      return erpDateTime(value, 16).slice(5)
    },
    action(item, toast = false) {
      if (!item.target) return '标为已读'
      if (toast && item.action_label) return item.action_label
      return item.status === 'unread' ? item.unreadAction : '查看'
    },
    message(item) {
      return [item.business_no, item.content].filter(Boolean).join(' · ')
    },
    showDialog() {
      this.open = false
      this.dialog = true
    },
    selectTab(tab) {
      this.selected = tab.value
      this.filtered = []
      if (tab.source === 'system' && tab.value) this.load('category')
    },
    refresh(source) {
      if (!this.isCurrent()) return
      this.now = Date.now()
      if (!source || source === 'system') this.load('system')
      if (this.open && this.current.value && !this.current.workbench && (!source || ['system', 'category'].includes(source))) this.load('category')
      if (this.session.approval && (!source || source === 'approval')) this.load('approval')
      if (this.session.inventory && (!source || source === 'inventory')) this.load('inventory')
      this.$refs.dialog?.refresh(source)
    },
    async load(source) {
      if (!this.isCurrent()) return
      const sequence = this.sequences[source] = (this.sequences[source] || 0) + 1
      const valid = () => this.isCurrent() && this.sequences[source] === sequence
      this.$set(this.loading, source, true)
      this.$set(this.errors, source, false)
      try {
        if (source === 'system') {
          const summary = await getNotificationSummary({ limit: 10 })
          if (valid()) {
            this.summary = summary
            this.selected = this.current.value
          }
        } else if (source === 'category') {
          // 最新 10 条可能全属其他分类，因此分类预览单独从服务端取首屏。
          const page = await getNotifications({ category: this.current.value, status: 'unread', per_page: 10 })
          if (valid()) this.filtered = page.items
        } else {
          const { data } = source === 'approval'
            ? await listApprovalNotifications({ status: 'UNREAD', per_page: 10 })
            : await listUnreadInventoryAlerts({ per_page: 10 })
          if (!valid()) return
          if (!Array.isArray(data.data)) throw new Error('通知列表响应不完整')
          if (source === 'approval') {
            this.approvals = data.data
            this.approvalCount = Number(data.unread_count)
          } else {
            this.inventory = data.data
            this.inventoryCount = Number(data.total)
          }
        }
      } catch {
        if (valid()) this.$set(this.errors, source, true)
      } finally {
        if (valid()) this.$set(this.loading, source, false)
      }
    },
    async readAll(tab) {
      if (!this.isCurrent() || this.marking || tab.source !== 'system') return
      this.marking = true
      try {
        await markAllNotificationsRead(tab.value || null)
        if (!this.isCurrent()) return
        this.removeItems(item => item.source === 'system' && (!tab.value || group(item.category) === tab.value))
        this.refresh('system')
      } catch {
        if (this.isCurrent()) this.$message.warning('系统通知标记已读失败，请重试')
      } finally {
        this.marking = false
      }
    },
    async visit(item) {
      if (!this.isCurrent()) return
      try {
        if (item.source === 'system' && !item.read_at) {
          // 一对多广播只发公共分组键，不会携带其他收件人的通知 ID。
          let id = item.id
          if (!id && item.event_group_key) {
            const page = await getNotifications({ event_group_key: item.event_group_key })
            if (!this.isCurrent()) return
            id = page.items.find(row => row.event_group_key === item.event_group_key)?.id
          }
          if (id) await markNotificationRead(id)
        } else if (item.source === 'approval' && item.id && item.status === 'unread') {
          await readApprovalNotification(item.id)
        }
      } catch {
        if (this.isCurrent()) this.$message.warning('通知标记已读失败，请重试')
      }
      if (!this.isCurrent()) return
      this.removeItems(row => row.key === item.key)
      this.refresh(item.source)
      if (item.target) this.navigate(item.target)
    },
    navigate(path) {
      if (!this.isCurrent()) return
      this.open = this.dialog = false
      this.$emit('navigate', path)
    },
    inventoryRead() { this.refresh('inventory') },
    onSystem(event, payload) {
      if (!this.isCurrent()) return
      if (event === 'pushed') this.pushToast(this.normalize({ ...payload, status: 'unread' }, 'system'))
      else this.removeItems(item => item.source === 'system' && item.event_group_key === payload.event_group_key)
      this.scheduleRefresh('system')
      emitSystemNotification(event, payload)
    },
    onApproval(payload) {
      if (!this.isCurrent()) return
      this.scheduleRefresh('approval')
      const task = payload.task || payload.data || payload
      const id = task.id || task.task_id
      if (!id) return
      this.pushToast({
        key: 'task:' + id, source: 'approval', title: '审核任务更新', business_no: task.task_no,
        content: task.subject || '审核状态已更新', notified_at: new Date().toISOString(),
        level: task.task_status === 'REJECTED' ? 'warning' : 'success', target: '/approvals/tasks/' + id
      })
    },
    onInventory(payload) {
      if (!this.isCurrent()) return
      this.scheduleRefresh('inventory')
      this.pushToast(this.normalize(payload, 'inventory'))
    },
    scheduleRefresh(source) {
      this.changedSources.add(source)
      if (this.refreshTimer) return
      this.refreshTimer = setTimeout(() => {
        this.refreshTimer = null
        this.changedSources.forEach(source => this.refresh(source))
        this.changedSources.clear()
      }, 200)
    },
    pushToast(item) {
      this.now = Date.now()
      this.removeItems(row => row.key === item.key)
      // 1.5 秒内共用一张弹卡，逐条保留分组键。消警仅移除对应工单，自动展示下一条。
      let toast = this.toasts[0]
      if (!toast || this.now - toast.start > 1500) {
        toast = { id: ++this.toastId, start: this.now, items: [], timer: null }
        this.toasts.unshift(toast)
        if (this.toasts.length > 3) this.dismiss(this.toasts[3])
      }
      toast.items.unshift(item)
      this.expire(toast)
    },
    removeItems(matches) {
      this.toasts.slice().forEach(toast => {
        toast.items = toast.items.filter(item => !matches(item))
        if (!toast.items.length) this.dismiss(toast)
      })
    },
    clearTimer(toast) { clearTimeout(toast.timer) },
    expire(toast) {
      this.clearTimer(toast)
      toast.timer = setTimeout(() => this.dismiss(toast), 9000)
    },
    dismiss(toast) {
      this.clearTimer(toast)
      this.toasts = this.toasts.filter(row => row !== toast)
    }
  }
}
</script>

<style>
.el-popover.erp-notification-popover {
  padding: 0;
  box-sizing: border-box;
  max-width: calc(100vw - 24px);
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 10px 28px rgba(15, 23, 42, .13);
  text-align: left;
}
</style>

<style scoped>
.notification-center, .preview, .toast-stack {
  box-sizing: border-box;
  color: #1e293b;
  min-width: 0;
  font-size: 13px;
  white-space: normal;
  overflow-wrap: anywhere;
}
button {
  border: none;
  padding: 0;
  cursor: pointer;
  background: transparent;
  color: inherit;
  font-size: inherit;
  font-family: inherit;
}
.bell {
  display: block;
  font-size: 19px;
  width: 34px;
  height: 32px;
  border-radius: 6px;
}
.bell[aria-expanded="true"], .bell:focus-visible {
  color: #008b4b;
  background: #f0fdf4;
}
.bell ::v-deep .el-badge {
  pointer-events: none;
}
.bell ::v-deep .el-badge__content {
  background: #ef4444;
  min-width: 17px;
  height: 17px;
  line-height: 16px;
  font-size: 11px;
  right: 8px;
  padding: 0 4px;
}
.preview {
  max-height: calc(100vh - 84px);
  overflow-y: auto;
  padding: 18px 20px 6px;
}
header, nav, .heading, footer {
  display: flex;
  align-items: center;
  min-width: 0;
  gap: 9px;
}
.preview header {
  flex-wrap: wrap;
  margin-bottom: 12px;
}
.preview header strong {
  color: #0f172a;
  font-size: 16px;
}
.connection {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  font-size: 12px;
  line-height: 22px;
  padding: 0 8px;
  border-radius: 20px;
  color: #64748b;
  background: #f1f5f9;
  margin-right: auto;
}
.connection::before {
  content: '';
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}
.connected {
  color: #00763f;
  background: #f0fdf4;
}
.connected::before {
  background: #10b981;
  box-shadow: 0 0 0 3px #d1fae5;
}
.link, button.bell:hover, nav button:hover {
  color: #008b4b;
}
button.link:hover:enabled, .entry:hover .link {
  color: #006334;
}
.link:disabled {
  cursor: default;
  color: #94a3b8;
}
nav {
  gap: 6px;
  padding: 0 0 12px;
  flex-wrap: wrap;
  border-bottom: 1px solid #e2e8f0;
}
nav button {
  color: #475569;
  padding: 4px 9px;
  border-radius: 6px;
  font-size: 12px;
  border: 1px solid #e2e8f0;
  white-space: nowrap;
}
nav button[aria-pressed="true"] {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.entries {
  max-height: min(430px, calc(100vh - 220px));
  overflow-y: auto;
  overscroll-behavior: contain;
}
.entries p {
  margin: 24px 0;
  text-align: center;
  color: #64748b;
}
.entries [role="alert"] { color: #b45309; }
.entry, .toast {
  --accent: #64748b;
  --ink: #475569;
  --tint: #f1f5f9;
}
.danger {
  --accent: #ef4444;
  --ink: #b91c1c;
  --tint: #fef2f2;
}
.warning {
  --accent: #f59e0b;
  --ink: #a16207;
  --tint: #fffbeb;
}
.success {
  --accent: #008b4b;
  --ink: #00763f;
  --tint: #f0fdf4;
}
.entry {
  position: relative;
  display: block;
  width: 100%;
  padding: 14px 0 14px 17px;
  line-height: 1.55;
  text-align: left;
}
.entry + .entry {
  border-top: 1px solid #edf1f5;
}
.entry:hover { background: #fafcfc; }
.entry::before {
  content: '';
  position: absolute;
  top: 21px;
  left: 0;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--accent);
}
.heading strong, .toast strong {
  font-size: 14px;
  min-width: 0;
  color: #0f172a;
}
.badge {
  flex-shrink: 0;
  font-size: 12px;
  max-width: 32%;
  color: var(--ink);
  background: var(--tint);
  border-radius: 5px;
  padding: 2px 6px;
}
time {
  margin-left: auto;
  flex-shrink: 0;
  color: #94a3b8;
  font-size: 12px;
}
.summary {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow: hidden;
  margin: 4px 0;
  color: #475569;
  white-space: pre-wrap;
}
.entry:hover .summary, .entry:focus-visible .summary {
  -webkit-line-clamp: unset;
}
.entry .el-icon-arrow-right { font-size: 11px; }
.toast-stack {
  position: fixed;
  z-index: 2100;
  bottom: 18px;
  right: 20px;
  width: min(392px, calc(100vw - 40px));
  display: flex;
  flex-direction: column-reverse;
  gap: 12px;
  pointer-events: none;
}
.toast {
  min-width: 0;
  pointer-events: auto;
  border: 1px solid #edf1f5;
  border-left: 4px solid var(--accent);
  background: #fff;
  border-radius: 10px;
  box-shadow: 0 8px 24px rgba(15, 23, 42, .14);
  padding: 16px;
  max-height: 29vh;
  overflow-y: auto;
}
.toast .el-icon-bell,
.toast .el-icon-document-checked {
  color: var(--accent);
  font-size: 18px;
}
.toast .el-icon-close {
  color: #64748b;
  font-family: element-icons !important;
  font-size: 16px;
}
.toast p {
  margin: 10px 0 14px;
  line-height: 1.6;
  white-space: pre-wrap;
}
footer {
  flex-wrap: wrap;
  justify-content: flex-end;
}
footer span {
  color: #64748b;
  margin-right: auto;
}
footer button {
  min-height: 32px;
  padding: 0 12px;
  border: 1px solid #dce2ea;
  border-radius: 5px;
}
footer button:hover {
  color: #00763f;
  border-color: #bbf7d0;
}
footer .primary {
  color: #fff;
  border-color: #008b4b;
  background: #008b4b;
}
footer .primary:hover {
  color: #fff;
  background: #00763f;
}
footer .primary:active {
  background: #006334;
}
@media (max-width: 480px) {
  .toast-stack {
    width: calc(100vw - 88px);
    right: 12px;
  }
  .preview, .toast {
    padding: 12px;
  }
  .heading {
    flex-wrap: wrap;
  }
}
</style>
