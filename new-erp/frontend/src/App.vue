<template>
  <div id="app" class="erp-layout" :class="{ 'sidebar-collapsed': sidebarCollapsed }">
    <router-view v-if="$route.path === '/login' || isPublicDisplay" />
    <template v-else>
      <aside class="erp-sidebar" @click.capture="markMenuNavigation">
        <div class="erp-brand">
          <svg class="brand-logo-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true">
            <polygon points="12,1 22,7 12,13 2,7" fill="#12d39a" />
            <polygon points="2,7 12,13 12,23 2,17" fill="#00a978" />
            <polygon points="22,7 12,13 12,23 22,17" fill="#008b67" />
          </svg>
          <span>ERP系统</span>
        </div>

        <router-link class="console-link" :aria-label="homeTitle" :class="{ active: $route.path.startsWith('/console') }" to="/console">
          <i class="el-icon-s-home" />
          <span>{{ homeTitle }}</span>
        </router-link>

        <section
          v-for="section in menuSections"
          :key="section.key"
          class="menu-section"
          :data-section-key="section.key"
          :class="{ open: isMenuOpen(section.key), active: section === activeSection }"
        >
          <button
            class="menu-title"
            type="button"
            :aria-label="section.title"
            :aria-expanded="String(!sidebarCollapsed && isMenuOpen(section.key))"
            @click.stop="openMenuSection(section)"
          >
            <i :class="section.icon" />
            <span>{{ section.title }}</span>
            <i class="el-icon-arrow-up menu-arrow" />
          </button>
          <el-collapse-transition>
            <nav v-show="isMenuOpen(section.key)" class="master-menu">
              <template v-for="item in visibleItems(section.items)">
                <div v-if="item.children" :key="item.name" class="menu-subgroup">
                  <span>{{ item.name }}</span>
                  <router-link
                    v-for="child in visibleItems(item.children)"
                    :key="child.to"
                    :to="child.to"
                    :class="{ 'router-link-active': isItemActive(child) }"
                  >
                    <i :class="child.icon || 'el-icon-menu'" class="sub-menu-icon" />
                    <span class="sub-menu-text">{{ child.name }}</span>
                  </router-link>
                </div>
                <router-link
                  v-else
                  :key="item.to"
                  :to="item.to"
                  :class="{ 'router-link-active': isItemActive(item) }"
                >
                  <i :class="item.icon || 'el-icon-menu'" class="sub-menu-icon" />
                  <span class="sub-menu-text">{{ item.name }}</span>
                </router-link>
              </template>
            </nav>
          </el-collapse-transition>
        </section>

        <button class="collapse" type="button" :aria-label="sidebarCollapsed ? '展开菜单' : '收起菜单'" @click="sidebarCollapsed = !sidebarCollapsed">
          <i :class="sidebarCollapsed ? 'el-icon-s-unfold' : 'el-icon-s-fold'" />
          <span>{{ sidebarCollapsed ? '展开菜单' : '收起菜单' }}</span>
          <i v-if="!sidebarCollapsed" class="el-icon-d-arrow-left collapse-tail" />
        </button>
      </aside>

      <main class="erp-shell">
        <header class="erp-topbar" @click.capture="markShellNavigation">
          <div class="topbar-left">
            <button
              class="sidebar-toggle-btn"
              type="button"
              :title="sidebarCollapsed ? '展开菜单' : '收起菜单'"
              @click="sidebarCollapsed = !sidebarCollapsed"
            >
              <i :class="sidebarCollapsed ? 'el-icon-s-unfold' : 'el-icon-s-fold'" />
            </button>
            <nav class="erp-breadcrumb" aria-label="breadcrumb">
              <template v-for="(bc, bcIdx) in breadcrumbList">
                <span v-if="bcIdx > 0" :key="'sep-' + bcIdx" class="bc-sep">/</span>
                <span
                  :key="'bc-' + bcIdx"
                  class="bc-item"
                  :class="{ 'is-link': !!bc.path && !bc.active, active: !!bc.active }"
                  @click="bc.path && !bc.active && $router.push(bc.path)"
                >
                  <i v-if="bc.icon" :class="bc.icon" />
                  {{ bc.title }}
                </span>
              </template>
            </nav>
          </div>

          <div class="topbar-search">
            <global-search-bar
              v-if="!loggingOut && notificationSession"
              :key="notificationGeneration"
              @navigate="markShellNavigation"
              @refresh="refreshCurrentView"
            />
          </div>

          <div class="top-actions">
            <el-popover
              v-if="notificationSession && (notificationSession.approval || notificationSession.inventory)"
              placement="bottom-end"
              width="380"
              trigger="hover"
              :open-delay="120"
              :close-delay="180"
              popper-class="inventory-alert-popover"
            >
              <section class="inventory-alert-notices">
                <template v-if="notificationSession.approval">
                  <header>
                    <strong>审批通知</strong>
                    <el-button type="text" @click="$router.push('/approvals/tasks')">查看待审</el-button>
                  </header>
                  <p v-if="approvalState === 'failed'" class="notice-error" role="alert">
                    审批通知加载失败 <el-button type="text" @click="refreshApprovalNotifications">重试</el-button>
                  </p>
                  <p v-else-if="approvalState === 'loading'">正在加载审批通知</p>
                  <p v-else-if="!approvalNotifications.length">当前没有未读审批通知</p>
                  <button v-for="notice in approvalNotifications" :key="'approval-' + notice.id" type="button" class="inventory-alert-notice" @click="openApprovalNotification(notice)">
                    <b class="warning" />
                    <span><strong>{{ notice.title }}</strong><small>{{ notice.content }}</small></span>
                  </button>
                </template>
                <template v-if="notificationSession.inventory">
                  <header>
                    <strong>库存预警通知</strong>
                    <el-button type="text" @click="$router.push('/inventory/alerts')">查看工作台</el-button>
                  </header>
                  <p v-if="inventoryState === 'failed'" class="notice-error" role="alert">
                    库存预警加载失败 <el-button type="text" @click="refreshInventoryAlerts">重试</el-button>
                  </p>
                  <p v-else-if="inventoryState === 'loading'">正在加载库存预警</p>
                  <p v-else-if="!inventoryAlerts.length">当前没有未读库存预警</p>
                  <button v-for="alert in inventoryAlerts" :key="'inventory-' + alert.id" type="button" class="inventory-alert-notice" @click="openInventoryAlert(alert)">
                    <b :class="alert.severity" />
                    <span>
                      <strong>{{ alert.item && (alert.item.item_code || alert.item.item_name) }}</strong>
                      <small>当前可用库存 {{ alert.available_qty }}，{{ inventoryAlertLabel(alert) }}</small>
                    </span>
                  </button>
                </template>
              </section>
              <el-badge slot="reference" :value="totalNotificationCount" :hidden="!totalNotificationCount"><i class="el-icon-bell" aria-label="未读通知" /></el-badge>
            </el-popover>
            <span class="avatar">{{ userInitial }}</span>
            <div class="user-meta-block">
              <strong class="user-name">{{ currentUser.nickname || currentUser.username || '用户' }}</strong>
              <small class="user-scope">{{ dataScopeText }}</small>
            </div>
            <el-button type="text" class="btn-logout" @click="logout"><i class="el-icon-switch-button" /> 退出</el-button>
          </div>
        </header>

        <!-- 多标签页导航 TagsView -->
        <nav class="erp-tags-bar" aria-label="页面标签导航" @click.capture="markShellNavigation">
          <div ref="tagsContainer" class="tags-scroll-container">
            <div
              v-for="(tag, index) in visitedViews"
              :key="tag.path"
              class="tag-tab-item"
              :class="{ active: isTagActive(tag) }"
              @click="handleTagClick(tag)"
            >
              <span class="tag-dot" />
              <span class="tag-title" :title="tag.title">{{ tag.title }}</span>
              <i
                v-if="!tag.affix"
                class="el-icon-close tag-close-icon"
                title="关闭标签"
                @click.stop="closeTag(tag, index)"
              />
            </div>
          </div>
          <div class="tags-action-menu">
            <el-dropdown trigger="click" size="small" @command="handleTagAction">
              <button type="button" class="btn-tags-more" title="标签操作选项">
                <i class="el-icon-arrow-down" />
              </button>
              <el-dropdown-menu slot="dropdown">
                <el-dropdown-item command="closeOthers" icon="el-icon-circle-close">关闭其他标签</el-dropdown-item>
                <el-dropdown-item command="closeAll" icon="el-icon-close">关闭全部标签</el-dropdown-item>
                <el-dropdown-item command="refreshCurrent" icon="el-icon-refresh" divided>刷新当前页面</el-dropdown-item>
              </el-dropdown-menu>
            </el-dropdown>
          </div>
        </nav>

        <section class="erp-content-container">
          <router-view v-if="isRouterAlive" :key="routeViewKey" />
        </section>
      </main>
    </template>
  </div>
</template>

<script>
import GlobalSearchBar from './components/common/GlobalSearchBar.vue'
import { buildMenuSections } from './utils/menuNav'
import { canAccessRoute } from './utils/routeAccess'
import { logout as apiLogout, me as getCurrentSession } from './api/erp/auth'
import { listUnreadInventoryAlerts } from './api/erp/inventory'
import { listApprovalNotifications, readApprovalNotification } from './api/erp/approval'
import { connectApprovalTasks, connectInventoryAlerts, disconnectRealtime } from './services/erpRealtime'

function storedSession() {
  const token = localStorage.getItem('erp_token')
  const user = JSON.parse(localStorage.getItem('erp_user') || '{}') || {}
  // 审批私有频道使用 legacy_id，不能把用户表主键当成频道号。
  const userId = user.legacy_id
  return { user, userId, key: token && `${token}:${userId || ''}` }
}

export default {
  components: { GlobalSearchBar },
  provide() {
    return { currentMenuTitle: () => this.getMenuNameForPath(this.$route.path) }
  },
  data: () => ({
    // 左侧导航完全来自后台菜单管理（登录/刷新会话时下发，已按当前账号权限过滤）。
    menus: JSON.parse(localStorage.getItem('erp_menus') || '[]'),
    openedMenus: [],
    sidebarCollapsed: false,
    currentUser: JSON.parse(localStorage.getItem('erp_user') || '{}'),
    permissions: JSON.parse(localStorage.getItem('erp_permissions') || '[]'),
    // 登录身份（超级管理员、数据范围）放进响应式数据：切换账号后菜单立即按新账号重算，不沿用上一个账号的显示。
    profile: JSON.parse(localStorage.getItem('erp_me') || '{}'),
    inventoryAlertCount: 0,
    inventoryAlerts: [],
    approvalNotificationCount: 0,
    approvalNotifications: [],
    approvalState: '',
    inventoryState: '',
    approvalSequence: 0,
    inventorySequence: 0,
    stopRealtime: null,
    stopApprovalRealtime: null,
    notificationSession: null,
    notificationGeneration: 0,
    shellNotices: new Set(),
    loggingOut: false,
    visitedViews: [],
    shellNavigationAt: 0,
    isRouterAlive: true
  }),
  computed: {
    homeTitle() { return this.$router.resolve('/console').route.meta.title },
    routeViewKey() {
      const { path, query, hash, fullPath, meta } = this.$route
      if (meta.viewKey === 'path') return path
      if (meta.viewKey === 'bom-form') return 'bom-form'
      // 关键词仍按登录会话隔离，但弹窗参数不应参与列表实例的标识。
      const prefix = query.keyword ? `${this.notificationGeneration}:` : ''
      const ignored = meta.viewKeyIgnoredQuery || []
      if (!ignored.length) return prefix + fullPath
      const viewQuery = { ...query }
      ignored.forEach(key => { delete viewQuery[key] })
      return prefix + this.$router.resolve({ path, query: viewQuery, hash }).route.fullPath
    },
    isPublicDisplay() { return this.$route.meta.public === true && this.$route.meta.fullscreen === true },
    totalNotificationCount() { return this.inventoryAlertCount + this.approvalNotificationCount },
    menuSections() {
      return buildMenuSections(this.menus, this.$router, { profile: this.profile, permissions: this.permissions })
    },
    userInitial() {
      return (this.currentUser.nickname || this.currentUser.username || '用').slice(0, 1)
    },
    dataScopeText() {
      return ({ all: '全部数据', department: '部门数据', self: '本人数据' })[this.profile.data_scope] || '权限用户'
    },
    activeSection() {
      // 自定义模块可以挂跨业务菜单，按授权后的实际入口定位，非菜单页再回退到路由模块。
      return this.menuSections.find(section => section.items.some(item =>
        item.children ? item.children.some(this.isItemActive) : this.isItemActive(item)
      )) || this.menuSections.find(section => section.title === this.$route.meta.module)
    },
    currentModule() {
      return this.activeSection ? this.activeSection.title : this.$route.meta.module
    },
    currentTitle() { return this.titleForRoute(this.$route) },
    breadcrumbList() {
      const path = this.$route.path
      if (path === '/console') {
        return [{ title: this.homeTitle, path: '/console', icon: 'el-icon-s-home', active: true }]
      }
      const list = [{ title: '首页', path: '/console', icon: 'el-icon-s-home' }]
      const moduleName = this.currentModule
      if (moduleName) {
        list.push({ title: moduleName })
      }
      const title = this.currentTitle
      if (title) {
        const parts = title.split(' / ')
        if (parts.length > 1) {
          const parent = this.$route.meta.parentPath
          const parentRoute = parent && canAccessRoute(this.$router.resolve(parent).route, this) ? parent : null
          list.push({ title: parts[0], path: parentRoute !== path ? parentRoute : null })
          list.push({ title: parts[1], active: true })
        } else {
          list.push({ title, active: true })
        }
      }
      return list
    }
  },
  created() {
    this.refreshSession()
    this.loadVisitedViews()
    this.addVisitedView(this.$route)
    window.addEventListener('erp:inventory-alert-read', this.refreshInventoryAlerts)
    window.addEventListener('erp:menus-updated', this.refreshSession)
    window.addEventListener('erp:session-cleared', this.syncStoredSession)
    window.addEventListener('storage', this.syncStoredSession)
  },
  beforeDestroy() {
    window.removeEventListener('erp:inventory-alert-read', this.refreshInventoryAlerts)
    window.removeEventListener('erp:menus-updated', this.refreshSession)
    window.removeEventListener('erp:session-cleared', this.syncStoredSession)
    window.removeEventListener('storage', this.syncStoredSession)
    this.resetNotifications()
  },
  watch: {
    '$route': {
      immediate: true,
      handler(to, from) {
        if (to.meta.public === true && to.meta.fullscreen === true) {
          document.title = `${this.titleForRoute(to)} - 简谈ERP`
          this.resetNotifications()
          return
        }
        this.closeFinishedFormTag(to, from)
        // 浏览器标签页标题跟随当前页面，便于多开标签时区分。
        document.title = `${this.titleForRoute(to)} - 简谈ERP`
        // 原地登录不会重新创建根组件。路由切换时统一接收已落盘的用户和权限。
        this.syncStoredSession()
        if (from && from.path === '/display/assembly' && to.path !== '/login') {
          this.refreshSession()
        }
        if (to && to.path !== '/login') {
          this.addVisitedView(to)
          this.openedMenus = this.activeSection ? [this.activeSection.key] : []
          this.moveToCurrentTag()
        }
      }
    }
  },
  methods: {
    syncStoredSession(event) {
      if (event?.key && !['erp_token', 'erp_user', 'erp_me', 'erp_permissions', 'erp_menus'].includes(event.key)) return
      const session = storedSession()
      const changed = this.notificationSession && this.notificationSession.key !== session.key
      this.currentUser = session.user
      this.permissions = JSON.parse(localStorage.getItem('erp_permissions') || '[]')
      this.menus = JSON.parse(localStorage.getItem('erp_menus') || '[]')
      this.profile = JSON.parse(localStorage.getItem('erp_me') || '{}')
      this.syncNotifications(session)
      if (changed) {
        // 其它标签页也可能切换账号，不能从标签历史恢复上个账号搜过的电话和单号。
        this.visitedViews = [{ title: this.homeTitle, path: '/console', fullPath: '/console', affix: true }]
        this.saveVisitedViews()
        if (event && this.$route.query.keyword) {
          this.$router.replace(session.key ? '/console' : '/login').catch(() => {})
        }
      }
    },
    resetNotifications() {
      // 先作废请求和已排队的推送回调，再断开持有旧 Bearer 认证头的 Echo 实例。
      this.notificationGeneration++
      this.notificationSession = null
      this.inventoryAlerts = []
      this.inventoryAlertCount = 0
      this.approvalNotifications = []
      this.approvalNotificationCount = 0
      this.approvalState = this.inventoryState = ''
      this.shellNotices.forEach(notice => notice.close())
      this.shellNotices.clear()
      if (this.stopRealtime) this.stopRealtime()
      if (this.stopApprovalRealtime) this.stopApprovalRealtime()
      this.stopRealtime = null
      this.stopApprovalRealtime = null
      disconnectRealtime()
    },
    isCurrentSession(generation, key) {
      // 其他标签页已改写存储时，storage 事件可能排在旧请求回调之后。
      return generation === this.notificationGeneration && !!key && storedSession().key === key
    },
    syncNotifications({ key, userId }) {
      if (this.loggingOut || this.isPublicDisplay || this.$route.path === '/login' || !key || !userId) {
        this.resetNotifications()
        return
      }
      const approval = this.$can('approval.task.view')
      const inventory = this.$can('inventory.alert.view')
      // 登录、换号或授权刷新时销毁旧搜索组件，连同输入、待执行的防抖和未返回的结果一起失效。
      const access = JSON.stringify([this.profile.is_super_admin, this.profile.data_scope, this.permissions])
      const active = this.notificationSession
      if (active && active.key === key && active.access === access) return
      this.resetNotifications()
      this.notificationSession = { key, approval, inventory, access }
      const generation = this.notificationGeneration
      if (approval) this.refreshApprovalNotifications()
      if (inventory) this.refreshInventoryAlerts()
      if (approval) {
        this.stopApprovalRealtime = connectApprovalTasks(userId, payload => {
          if (this.isCurrentSession(generation, key)) this.onApprovalTaskChanged(payload)
        })
      }
      if (inventory) {
        this.stopRealtime = connectInventoryAlerts(payload => {
          if (this.isCurrentSession(generation, key)) this.onInventoryAlert(payload)
        })
      }
    },
    showShellNotice(options, path) {
      const generation = this.notificationGeneration
      const { key } = this.notificationSession
      const notice = this.$notify({
        ...options,
        duration: 6000,
        onClick: () => {
          if (this.isCurrentSession(generation, key)) this.$router.push(path)
        },
        onClose: instance => this.shellNotices.delete(instance)
      })
      this.shellNotices.add(notice)
    },
    onApprovalTaskChanged(payload) {
      this.refreshApprovalNotifications()
      const task = payload && (payload.task || payload.data || payload)
      const id = task && (task.id || task.task_id)
      if (!id) return
      this.showShellNotice({ title: '审核任务更新', message: `${task.task_no || ''} ${task.subject || '审核状态已更新'}`, type: task.task_status === 'REJECTED' ? 'warning' : 'success' }, `/approvals/tasks/${id}`)
    },
    async refreshInventoryAlerts() {
      const { notificationSession: session, notificationGeneration: generation } = this
      if (!session?.inventory || !this.isCurrentSession(generation, session.key)) return
      const sequence = ++this.inventorySequence
      this.inventoryState = 'loading'
      try {
        const { data } = await listUnreadInventoryAlerts({ per_page: 10 })
        if (sequence !== this.inventorySequence || !this.isCurrentSession(generation, session.key)) return
        if (!Array.isArray(data.data)) throw new Error('库存预警响应不完整')
        this.inventoryAlerts = data.data
        this.inventoryAlertCount = Number(data.total ?? this.inventoryAlerts.length)
        this.inventoryState = 'ready'
      } catch {
        if (sequence !== this.inventorySequence || !this.isCurrentSession(generation, session.key)) return
        this.inventoryAlerts = []
        this.inventoryAlertCount = 0
        this.inventoryState = 'failed'
      }
    },
    async refreshApprovalNotifications() {
      const { notificationSession: session, notificationGeneration: generation } = this
      if (!session?.approval || !this.isCurrentSession(generation, session.key)) return
      const sequence = ++this.approvalSequence
      this.approvalState = 'loading'
      try {
        const { data } = await listApprovalNotifications({ status: 'UNREAD', per_page: 10 })
        if (sequence !== this.approvalSequence || !this.isCurrentSession(generation, session.key)) return
        if (!Array.isArray(data.data)) throw new Error('审批通知响应不完整')
        this.approvalNotifications = data.data
        this.approvalNotificationCount = Number(data.unread_count || 0)
        this.approvalState = 'ready'
      } catch {
        if (sequence !== this.approvalSequence || !this.isCurrentSession(generation, session.key)) return
        this.approvalNotifications = []
        this.approvalNotificationCount = 0
        this.approvalState = 'failed'
      }
    },
    async openApprovalNotification(notice) {
      const { notificationSession: session, notificationGeneration: generation } = this
      if (!session?.approval || !this.isCurrentSession(generation, session.key)) return
      try { await readApprovalNotification(notice.id) } catch {
        if (this.isCurrentSession(generation, session.key)) this.$message.warning('审批通知标记已读失败')
      }
      if (!this.isCurrentSession(generation, session.key)) return
      await this.refreshApprovalNotifications()
      if (!this.isCurrentSession(generation, session.key)) return
      const taskId = notice.approval_task_id || (notice.task && notice.task.id)
      if (taskId) this.$router.push(`/approvals/tasks/${taskId}`)
    },
    onInventoryAlert(payload) {
      this.refreshInventoryAlerts()
      const text = payload.alert_status === 'normal'
        ? `物料 ${payload.item_code} 库存已恢复正常`
        : `物料 ${payload.item_code} 当前可用库存 ${payload.available_qty}，状态：${({ low_stock: '低库存', out_of_stock: '缺货', over_stock: '超储' })[payload.alert_status] || payload.alert_status}`
      this.showShellNotice({ title: '库存预警', message: text, type: payload.severity === 'critical' ? 'error' : 'warning' }, `/inventory/alerts/${payload.alert_id || payload.id}`)
    },
    openInventoryAlert(alert) {
      const session = this.notificationSession
      if (session?.inventory && this.isCurrentSession(this.notificationGeneration, session.key)) {
        this.$router.push(`/inventory/alerts/${alert.id}`)
      }
    },
    inventoryAlertLabel(alert) { if (alert.alert_status === 'out_of_stock') return '缺货（严重）'; if (alert.alert_status === 'low_stock') return alert.severity === 'critical' ? '低库存（严重）' : '低库存（一般）'; if (alert.alert_status === 'over_stock') return '超储'; return '正常' },
    async refreshSession() {
      const { key } = storedSession()
      const generation = this.notificationGeneration
      if (!key || this.loggingOut || this.isPublicDisplay || this.$route.path === '/login') return
      try {
        const { data } = await getCurrentSession()
        if (!this.isCurrentSession(generation, key)) return
        this.currentUser = data.user || this.currentUser
        this.permissions = data.permissions || []
        this.menus = data.menus || []
        localStorage.setItem('erp_menus', JSON.stringify(this.menus))
        localStorage.setItem('erp_user', JSON.stringify(this.currentUser))
        localStorage.setItem('erp_permissions', JSON.stringify(this.permissions))
        this.profile = {
          data_scope: data.data_scope,
          is_super_admin: !!data.is_super_admin,
          is_department_principal: !!data.is_department_principal
        }
        localStorage.setItem('erp_me', JSON.stringify(this.profile))
        this.syncNotifications(storedSession())
      } catch {
        // Route guard keeps the current page responsive if the session has expired.
      }
    },
    isItemActive(item) {
      if (!item || !item.path) return false
      const { path, meta } = this.$route
      return path === item.path || meta.parentPath === item.path || path.startsWith(item.path + '/')
    },
    addVisitedView(route) {
      if (!route || !route.path || route.path === '/login' || (route.path === '/display/assembly' && route.meta && route.meta.public === true)) return
      const path = route.path
      const fullPath = route.fullPath || route.path
      const title = this.computePageTitle(route)
      const existing = this.visitedViews.find(v => v.path === path)
      if (existing) {
        existing.fullPath = fullPath
        existing.title = title
        existing.query = route.query
      } else {
        this.visitedViews.push({
          title,
          path,
          fullPath,
          query: route.query,
          affix: path === '/console'
        })
      }
      this.saveVisitedViews()
    },
    saveVisitedViews() {
      try {
        sessionStorage.setItem('erp_visited_views', JSON.stringify(this.visitedViews))
      } catch {}
    },
    loadVisitedViews() {
      try {
        const cached = sessionStorage.getItem('erp_visited_views')
        if (cached) {
          const parsed = JSON.parse(cached)
          if (Array.isArray(parsed) && parsed.length) {
            this.visitedViews = parsed.filter(v => v && v.path && v.title && typeof v.title === 'string' && v.title.trim().length > 0 && v.title !== '页面' && v.title !== '业务页面')
            if (!this.visitedViews.some(v => v.path === '/console')) {
              this.visitedViews.unshift({ title: this.homeTitle, path: '/console', fullPath: '/console', affix: true })
            }
            return
          }
        }
      } catch {}
      this.visitedViews = [
        { title: this.homeTitle, path: '/console', fullPath: '/console', affix: true }
      ]
    },
    moveToCurrentTag() {
      this.$nextTick(() => {
        const container = this.$refs.tagsContainer
        if (!container) return
        if (this.$route.path === '/console') {
          container.scrollLeft = 0
          return
        }
        const activeEl = container.querySelector('.tag-tab-item.active')
        if (activeEl) {
          const cRect = container.getBoundingClientRect()
          const eRect = activeEl.getBoundingClientRect()
          if (eRect.left < cRect.left) {
            container.scrollLeft -= (cRect.left - eRect.left + 8)
          } else if (eRect.right > cRect.right) {
            container.scrollLeft += (eRect.right - cRect.right + 8)
          }
        }
      })
    },
    isTagActive(tag) {
      return this.$route.path === tag.path
    },
    handleTagClick(tag) {
      if (this.$route.fullPath !== tag.fullPath) {
        this.$router.push(tag.fullPath).catch(() => {})
      }
    },
    closeFinishedFormTag(to, from) {
      if (!to || !from || !from.path) return
      // 通过菜单、标签或面包屑主动切换页面时，表单可能还有未保存内容，不自动关闭。
      if (Date.now() - this.shellNavigationAt < 1500) return
      const match = from.path.match(/^(.*?)\/(?:create|new|\d+\/edit)$/)
      if (!match) return
      const listPath = match[1]
      if (to.path !== listPath && !to.path.startsWith(listPath + '/')) return
      const index = this.visitedViews.findIndex(v => v.path === from.path)
      if (index > -1 && !this.visitedViews[index].affix) {
        this.visitedViews.splice(index, 1)
        this.saveVisitedViews()
      }
    },
    markMenuNavigation(event) {
      if (event.target.closest('a')) this.markShellNavigation()
    },
    markShellNavigation() { this.shellNavigationAt = Date.now() },
    closeTag(tag, index) {
      if (tag.affix) return
      this.visitedViews.splice(index, 1)
      this.saveVisitedViews()
      if (this.isTagActive(tag)) {
        const nextTag = this.visitedViews[index] || this.visitedViews[index - 1] || this.visitedViews[0]
        if (nextTag) {
          this.$router.push(nextTag.fullPath).catch(() => {})
        } else {
          this.$router.push('/console').catch(() => {})
        }
      }
    },
    handleTagAction(command) {
      if (command === 'closeOthers') {
        this.visitedViews = this.visitedViews.filter(v => v.affix || this.isTagActive(v))
        this.saveVisitedViews()
      } else if (command === 'closeAll') {
        this.visitedViews = this.visitedViews.filter(v => v.affix)
        this.saveVisitedViews()
        this.$router.push('/console').catch(() => {})
      } else if (command === 'refreshCurrent') {
        this.refreshCurrentView()
      }
    },
    refreshCurrentView() {
      this.isRouterAlive = false
      this.$nextTick(() => {
        this.isRouterAlive = true
      })
    },
    computePageTitle(route) { return this.titleForRoute(route) },
    getMenuNameForPath(path) {
      const items = this.menuSections.flatMap(section => section.items.flatMap(item => item.children || [item]))
      const item = items.find(entry => entry.path === path && entry.direct) || items.find(entry => entry.path === path)
      return item ? item.name : null
    },
    openMenuSection(section) {
      const close = !this.sidebarCollapsed && this.isMenuOpen(section.key)
      this.sidebarCollapsed = false
      this.openedMenus = close ? [] : [section.key]
    },
    isMenuOpen(key) {
      return this.openedMenus.includes(key)
    },
    visibleItems(items) {
      return items.filter(item => item.children ? this.visibleItems(item.children).length : !!item.path)
    },
    async logout() {
      if (this.loggingOut) return
      this.loggingOut = true
      this.resetNotifications()
      const token = localStorage.getItem('erp_token')
      try {
        if (token) await apiLogout()
      } catch {
        // Clear the local session even if the server is unavailable.
      } finally {
        this.loggingOut = false
        // 退出接口返回前可能已在另一标签页重新登录，不能清除新会话。
        const currentToken = localStorage.getItem('erp_token')
        if (currentToken && currentToken !== token) {
          this.syncStoredSession()
          return
        }
        localStorage.removeItem('erp_token')
        localStorage.removeItem('erp_user')
        localStorage.removeItem('erp_me')
        localStorage.removeItem('erp_permissions')
        localStorage.removeItem('erp_menus')
        // 页面标签属于当前账号，换账号登录后不能残留上一个人打开过的单据页面。
        try { sessionStorage.removeItem('erp_visited_views') } catch {}
        this.visitedViews = [{ title: this.homeTitle, path: '/console', fullPath: '/console', affix: true }]
        this.$router.replace('/login')
      }
    },
    titleForRoute(route) {
      if (!route) return this.$router.resolve('/console').route.meta.title
      const meta = route.meta || this.$router.resolve(route.path).route.meta
      return (meta.menuTitle !== false && this.getMenuNameForPath(route.path)) || meta.title || '业务管理'
    }
  }
}
</script>
<style>
.el-loading-mask {
  background-color: rgba(255, 255, 255, 0.82) !important;
}
.el-loading-spinner .path {
  stroke: #008b4b !important;
}
.el-loading-spinner .el-loading-text,
.el-loading-spinner i {
  color: #008b4b !important;
}
</style>

<style scoped>
.topbar-search,
.user-meta-block {
  min-width: 0;
}
.user-meta-block {
  max-width: 120px;
}
.user-name {
  overflow: hidden;
  text-overflow: ellipsis;
}
.inventory-alert-notices {
  max-height: min(420px, calc(100vh - 100px));
  overflow-y: auto;
  overflow-wrap: anywhere;
}
.inventory-alert-notices header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 4px 8px;
  border-bottom: 1px solid #edf0f4;
}
.inventory-alert-notices header strong {
  font-size: 15px;
  color: #172033;
}
.inventory-alert-notices .el-button {
  padding: 0;
  color: #008b4b;
}
.inventory-alert-notices > p {
  margin: 18px 4px;
  color: #64748b;
  text-align: center;
  font-size: 13px;
}
.inventory-alert-notices > .notice-error {
  color: #b45309;
}
.inventory-alert-notice {
  display: flex;
  width: 100%;
  min-width: 0;
  gap: 9px;
  padding: 11px 4px;
  background: #fff;
  border: 0;
  border-bottom: 1px solid #f0f2f5;
  text-align: left;
  cursor: pointer;
}
.inventory-alert-notice:hover {
  background: #f5f9f7;
}
.inventory-alert-notice b {
  width: 8px;
  height: 8px;
  margin-top: 6px;
  border-radius: 50%;
  background: #f59e0b;
  flex: 0 0 auto;
}
.inventory-alert-notice b.critical {
  background: #ef4444;
}
.inventory-alert-notice b.info {
  background: #008b4b;
}
.inventory-alert-notice span {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.inventory-alert-notice strong {
  font-size: 13px;
  color: #253043;
}
.inventory-alert-notice small {
  font-size: 12px;
  color: #718096;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
@media (max-width: 1100px) {
  .erp-topbar {
    gap: 10px;
    padding: 0 12px;
  }
  .top-actions {
    gap: 10px;
  }
  .user-meta-block {
    max-width: 88px;
  }
}
</style>
