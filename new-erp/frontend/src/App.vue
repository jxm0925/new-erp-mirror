<template>
  <div id="app" class="erp-layout" :class="{ 'sidebar-collapsed': sidebarCollapsed }">
    <router-view v-if="$route.path === '/login' || isPublicDisplay" />
    <template v-else>
      <aside ref="sidebar" class="erp-sidebar" @click.capture="markMenuNavigation">
        <div class="erp-brand">
          <svg class="brand-logo-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true">
            <polygon points="12,1 22,7 12,13 2,7" fill="#12d39a" />
            <polygon points="2,7 12,13 12,23 2,17" fill="#00a978" />
            <polygon points="22,7 12,13 12,23 22,17" fill="#008b67" />
          </svg>
          <span :title="$brand.system_name" class="brand-name">{{ $brand.system_name }}</span>
        </div>

        <router-link class="console-link" :aria-label="homeTitle" :class="{ active: $route.path.startsWith('/console') }" :to="tagDestination('/console')">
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
                  <template v-for="child in visibleItems(item.children)">
                    <a v-if="child.isExternal" :key="child.to" :href="child.to" target="_blank" rel="noopener noreferrer" :title="child.name">
                      <i :class="child.icon || 'el-icon-menu'" class="sub-menu-icon" />
                      <span class="sub-menu-text">{{ child.name }}</span>
                      <i class="el-icon-link" aria-label="新标签页打开" />
                    </a>
                    <router-link
                      v-else
                      :key="child.to"
                      :to="tagDestination(child.to)"
                      active-class="menu-route-includes"
                      :class="{ 'router-link-active': isItemActive(child) }"
                    >
                      <i :class="child.icon || 'el-icon-menu'" class="sub-menu-icon" />
                      <span class="sub-menu-text">{{ child.name }}</span>
                    </router-link>
                  </template>
                </div>
                <a v-else-if="item.isExternal" :key="item.to" :href="item.to" target="_blank" rel="noopener noreferrer" :title="item.name">
                  <i :class="item.icon || 'el-icon-menu'" class="sub-menu-icon" />
                  <span class="sub-menu-text">{{ item.name }}</span>
                  <i class="el-icon-link" aria-label="新标签页打开" />
                </a>
                <router-link
                  v-else
                  :key="item.to"
                  :to="tagDestination(item.to)"
                  active-class="menu-route-includes"
                  :class="{ 'router-link-active': isItemActive(item) }"
                >
                  <i :class="item.icon || 'el-icon-menu'" class="sub-menu-icon" />
                  <span class="sub-menu-text">{{ item.name }}</span>
                </router-link>
              </template>
            </nav>
          </el-collapse-transition>
        </section>

      </aside>

      <main class="erp-shell">
        <header class="erp-topbar">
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
                  @click="bc.path && !bc.active && navigateToTag(tagDestination(bc.path))"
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
              @navigate="shellDestination = $event"
              @refresh="refreshCurrentView"
            />
          </div>

          <div class="top-actions">
            <notification-center
              v-if="notificationSession"
              ref="notificationCenter"
              :key="notificationGeneration"
              :session="notificationSession"
              :is-session-current="isCurrentSession"
              @navigate="navigateToTag"
            />
            <el-dropdown trigger="click" @command="handleAccountCommand">
              <button type="button" class="account-trigger" :disabled="loggingOut">
                <span class="avatar">{{ userInitial }}</span>
                <span class="user-meta-block">
                  <strong class="user-name">{{ currentUser.nickname || currentUser.username || '用户' }}</strong>
                  <small class="user-scope">{{ dataScopeText }}</small>
                </span>
                <i class="el-icon-arrow-down" />
              </button>
              <el-dropdown-menu slot="dropdown">
                <el-dropdown-item command="password" icon="el-icon-lock">修改密码</el-dropdown-item>
                <el-dropdown-item command="logout" divided icon="el-icon-switch-button">退出登录</el-dropdown-item>
              </el-dropdown-menu>
            </el-dropdown>
          </div>
        </header>

        <!-- 多标签页导航 TagsView -->
        <nav class="erp-tags-bar" aria-label="页面标签导航">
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
          <!-- 仍打开的表单和列表可能含未保存输入，随标签关闭回收，避免打开第 21 页时静默丢失。 -->
          <tab-keep-alive :active-keys="cachedViewKeys" :max="cachedViewKeys.length" @evict="forgetScroll">
            <router-view v-if="isRouterAlive" :key="routeViewKey" @form-finished="closeSavedBackgroundTag" />
          </tab-keep-alive>
        </section>
      </main>
      <change-password-dialog
        v-if="passwordVisible"
        @close="passwordVisible = false"
        @changed="logout(true)"
      />
    </template>
  </div>
</template>

<script>
import { loadBrand } from './utils/brandConfig'
import GlobalSearchBar from './components/common/GlobalSearchBar.vue'
import ChangePasswordDialog from './components/common/ChangePasswordDialog.vue'
import NotificationCenter from './components/common/NotificationCenter.vue'
import TabKeepAlive from './components/common/TabKeepAlive'
import { buildMenuSections, matchingMenuItem } from './utils/menuNav'
import { canAccessRoute } from './utils/routeAccess'
import { logout as apiLogout, me as getCurrentSession } from './api/erp/auth'

function storedSession() {
  const token = localStorage.getItem('erp_token')
  const user = JSON.parse(localStorage.getItem('erp_user') || '{}') || {}
  // 审批私有频道使用 legacy_id，不能把用户表主键当成频道号。
  const userId = user.legacy_id
  return { user, userId, key: token && `${token}:${userId || user.id || ''}` }
}

function isTabRoute(route) {
  return route && route.matched.length && route.path !== '/login' && !(route.meta.public && route.meta.fullscreen)
}

export default {
  components: { GlobalSearchBar, NotificationCenter, TabKeepAlive, ChangePasswordDialog },
  provide() {
    return { currentMenuTitle: () => this.getMenuNameForPath(this.$route.fullPath) }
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
    notificationSession: null,
    notificationGeneration: 0,
    loggingOut: false,
    passwordVisible: false,
    visitedViews: [],
    shellDestination: null,
    cacheSessionKey: storedSession().key,
    sessionCacheEpoch: 0,
    tagRefreshSeq: {},
    scrollPositions: new Map(),
    isRouterAlive: true
  }),
  computed: {
    homeTitle() { return this.$router.resolve('/console').route.meta.title },
    routeViewKey() { return this.computeRouteViewKey(this.$route) },
    cachedViewKeys() {
      return this.isRouterAlive && isTabRoute(this.$route) ? this.visitedViews.filter(view => view.keepAlive).map(view => view.viewKey) : []
    },
    isPublicDisplay() { return this.$route.meta.public === true && this.$route.meta.fullscreen === true },
    menuSections() {
      return buildMenuSections(this.menus, this.$router, { profile: this.profile, permissions: this.permissions })
    },
    menuItems() {
      return this.menuSections.flatMap(section => section.items.flatMap(item => item.children || [item]))
    },
    menuPathsWithQuery() {
      return new Set(this.menuItems.filter(item => !item.isExternal && Object.keys(item.query).length).map(item => item.path))
    },
    activeMenuItem() {
      const route = this.$route
      const exact = matchingMenuItem(this.menuItems, route)
      if (exact) return exact
      const parent = route.meta.parentPath
      if (parent && parent !== route.path) {
        const match = matchingMenuItem(this.menuItems, { path: parent, query: route.query })
        if (match) return match
      }
      return this.menuItems.filter(item => !item.isExternal && !Object.keys(item.query).length && route.path.startsWith(item.path + '/'))
        .sort((a, b) => b.path.length - a.path.length)[0]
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
    loadBrand()
    window.addEventListener('focus', loadBrand)
    this.refreshSession()
    window.addEventListener('erp:menus-updated', this.refreshSession)
    window.addEventListener('erp:session-cleared', this.syncStoredSession)
    window.addEventListener('storage', this.syncStoredSession)
  },
  beforeDestroy() {
    window.removeEventListener('focus', loadBrand)
    window.removeEventListener('erp:menus-updated', this.refreshSession)
    window.removeEventListener('erp:session-cleared', this.syncStoredSession)
    window.removeEventListener('storage', this.syncStoredSession)
    this.resetNotifications()
  },
  watch: {
    '$brand.system_name'() {
      document.title = this.titleForRoute(this.$route) + ' - ' + this.$brand.system_name
    },
    '$route': {
      immediate: true,
      handler(to, from) {
        if (!from) this.loadVisitedViews()
        this.isRouterAlive = true
        if (to.meta.public === true && to.meta.fullscreen === true) {
          document.title = `${this.titleForRoute(to)} - ${this.$brand.system_name}`
          this.resetNotifications()
          return
        }
        this.closeFinishedFormTag(to, from)
        // 浏览器标签页标题跟随当前页面，便于多开标签时区分。
        document.title = `${this.titleForRoute(to)} - ${this.$brand.system_name}`
        // 原地登录不会重新创建根组件。路由切换时统一接收已落盘的用户和权限。
        this.syncStoredSession()
        if (from && from.path === '/display/assembly' && to.path !== '/login') {
          this.refreshSession()
        }
        if (to && to.path !== '/login') {
          this.addVisitedView(to)
          this.openedMenus = this.activeSection ? [this.activeSection.key] : []
          this.moveToCurrentTag()
          this.revealActiveMenu()
        }
      }
    },
    routeViewKey(next, previous) {
      // styles.css 中正文仅设 min-height 和 overflow-x: clip，纵向滚动属于文档。
      // 切换前记录窗口位置，等新页 DOM 接入后再恢复，侧栏和标签栏独立滚动。
      if (this.cachedViewKeys.includes(previous)) {
        this.scrollPositions.set(previous, { x: window.scrollX, y: window.scrollY })
      }
      this.$nextTick(() => {
        if (!this.isRouterAlive || this.routeViewKey !== next || !isTabRoute(this.$route)) return
        const position = this.scrollPositions.get(next)
        window.scrollTo(position?.x || 0, position?.y || 0)
      })
    }
  },
  methods: {
    forgetScroll(key) { this.scrollPositions.delete(key) },
    computeRouteViewKey(route) {
      const { path, query, hash, meta } = route
      let base = route.fullPath
      if (meta.viewKey === 'path') {
        base = path
      } else if (meta.viewKey === 'bom-form') {
        // BOM 内部 tab 切换沿用表单，不同单据及新增页仍各自拥有实例。
        base = `bom-form:${path}`
      } else if (meta.viewKeyIgnoredQuery?.length) {
        const viewQuery = { ...query }
        meta.viewKeyIgnoredQuery.forEach(key => { delete viewQuery[key] })
        base = this.$router.resolve({ path, query: viewQuery, hash }).route.fullPath
      }
      return `${this.sessionCacheEpoch}:${base}#r${this.tagRefreshSeq[path] || 0}`
    },
    resetSessionCache(key) {
      this.passwordVisible = false
      this.cacheSessionKey = key
      this.shellDestination = null
      this.sessionCacheEpoch++
      this.tagRefreshSeq = {}
      this.scrollPositions.clear()
      this.visitedViews = [this.createTag(this.$router.resolve('/console').route)]
      try { sessionStorage.removeItem('erp_visited_views') } catch { /* 浏览器存储不可用时仍可使用当前标签。 */ }
    },
    leavePreviousSession() {
      if (!isTabRoute(this.$route)) return
      const destination = this.cacheSessionKey ? '/console' : '/login'
      if (this.$route.fullPath === destination) return
      // 先卸载旧会话页面，避免用新账号短暂重挂旧单据，或被旧页上传守卫拦住。
      this.isRouterAlive = false
      const epoch = this.sessionCacheEpoch
      this.$nextTick(() => {
        if (epoch === this.sessionCacheEpoch) this.$router.replace(destination).catch(() => {})
      })
    },
    syncStoredSession(event) {
      if (event?.key && !['erp_token', 'erp_user', 'erp_me', 'erp_permissions', 'erp_menus'].includes(event.key)) return
      const session = storedSession()
      const changed = this.cacheSessionKey !== session.key
      this.currentUser = session.user
      this.permissions = JSON.parse(localStorage.getItem('erp_permissions') || '[]')
      this.menus = JSON.parse(localStorage.getItem('erp_menus') || '[]')
      this.profile = JSON.parse(localStorage.getItem('erp_me') || '{}')
      this.syncNotifications(session)
      if (changed) {
        this.resetSessionCache(session.key)
        if (event) this.leavePreviousSession()
      }
    },
    resetNotifications() {
      // 先作废请求和已排队的推送回调，再断开持有旧 Bearer 认证头的 Echo 实例。
      this.notificationGeneration++
      this.notificationSession = null
      this.$refs.notificationCenter?.stop()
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
      // 首次刷新会话可能补齐或更换 Reverb 配置，即使令牌和权限没变也要重新订阅。
      const access = JSON.stringify([
        this.profile.is_super_admin, this.profile.data_scope, this.permissions,
        this.profile.realtime_key || '', this.profile.realtime_path || ''
      ])
      const active = this.notificationSession
      if (active && active.key === key && active.access === access) return
      this.resetNotifications()
      this.notificationSession = {
        key, userId, approval, inventory, access, generation: this.notificationGeneration,
        production: this.$can(['production.work_order.view', 'production.work_order.edit', 'sales_order.view']),
        drawingRequest: this.$can('production.tech.manage'),
        leadAssign: this.$can('crm.lead.view')
      }
    },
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
          is_department_principal: !!data.is_department_principal,
          realtime_key: data.realtime?.key || '',
          realtime_path: data.realtime?.path || ''
        }
        localStorage.setItem('erp_me', JSON.stringify(this.profile))
        this.syncNotifications(storedSession())
      } catch {
        // Route guard keeps the current page responsive if the session has expired.
      }
    },
    isItemActive(item) {
      // RouterLink 默认只比较 query 键是否存在，不能区分同一键的不同值。
      return !!item && item === this.activeMenuItem
    },
    createTag(route) {
      return {
        title: this.computePageTitle(route),
        path: route.path,
        fullPath: route.fullPath,
        affix: route.path === '/console',
        keepAlive: route.meta?.keepAlive === true,
        viewKey: this.computeRouteViewKey(route)
      }
    },
    addVisitedView(route) {
      if (!isTabRoute(route)) return
      const existing = this.visitedViews.find(view => view.path === route.path)
      const tag = this.createTag(route)
      if (existing) Object.assign(existing, tag)
      else this.visitedViews.push(tag)
      this.saveVisitedViews()
    },
    saveVisitedViews() {
      try {
        const views = this.visitedViews.map(({ path, fullPath, title, affix }) => ({ path, fullPath, title, affix }))
        sessionStorage.setItem('erp_visited_views', JSON.stringify(views))
      } catch { /* 浏览器存储不可用时仍可使用当前标签。 */ }
    },
    loadVisitedViews() {
      const tags = new Map()
      tags.set('/console', this.createTag(this.$router.resolve('/console').route))
      try {
        const parsed = JSON.parse(sessionStorage.getItem('erp_visited_views') || '[]')
        if (this.cacheSessionKey && Array.isArray(parsed)) {
          parsed.forEach(view => {
            if (!view?.path || typeof (view.fullPath || view.path) !== 'string') return
            const route = this.$router.resolve(view.fullPath || view.path).route
            if (route.path !== view.path || !isTabRoute(route) || !canAccessRoute(route, this)) return
            tags.set(route.path, this.createTag(route))
          })
        }
      } catch { /* 浏览器存储不可用时仍可使用当前标签。 */ }
      this.visitedViews = Array.from(tags.values())
    },
    revealActiveMenu() {
      // 深链可以直接打开底部模块。只滚动侧栏，避免把正文和标签栏一起拉走。
      this.$nextTick(() => {
        const sidebar = this.$refs.sidebar
        const link = sidebar?.querySelector('.menu-section.open .router-link-active')
        if (!link || this.sidebarCollapsed) return
        const bounds = sidebar.getBoundingClientRect()
        const target = link.getBoundingClientRect()
        if (target.bottom > bounds.bottom) sidebar.scrollTop += target.bottom - bounds.bottom + 16
        else if (target.top < bounds.top) sidebar.scrollTop += target.top - bounds.top - 16
      })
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
    tagDestination(path) {
      // 有独立参数入口时，点击同页的基础菜单必须能退出该入口，不能恢复上一个参数标签。
      if (this.menuPathsWithQuery.has(path)) return path
      return this.visitedViews.find(view => view.path === path)?.fullPath || path
    },
    handleTagClick(tag) { this.navigateToTag(tag.fullPath) },
    navigateToTag(fullPath, onComplete) {
      if (this.$route.fullPath === fullPath) {
        if (onComplete) onComplete()
        return
      }
      this.$router.push(fullPath, route => {
        this.shellDestination = route.fullPath
        if (onComplete) onComplete()
      }, () => {})
    },
    markMenuNavigation(event) {
      const link = event.target.closest('a')
      if (!link || link.target === '_blank' || !link.hash || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
      // 沿用 router-link 的地址与组合键行为，只有成功的当前窗口导航才标记为切标签。
      event.preventDefault()
      this.navigateToTag(link.hash.slice(1))
    },
    closeFinishedFormTag(to, from) {
      // 只豁免这次外壳导航。固定时间窗会误伤快速保存，也会漏掉慢导航。
      const shellNavigation = to.fullPath === this.shellDestination
      this.shellDestination = null
      if (!from || from.path === to.path || shellNavigation) return
      const match = from.path.match(/^(.*?)\/(?:create|new|\d+\/edit)$/)
      if (!match) return
      const listPath = match[1]
      if (to.path !== listPath && !to.path.startsWith(listPath + '/')) return
      this.removeTag(this.visitedViews.find(view => view.path === from.path))
    },
    closeSavedBackgroundTag(key) {
      if (key !== this.routeViewKey) this.removeTag(this.visitedViews.find(view => view.viewKey === key))
    },
    removeTag(tag) {
      const index = this.visitedViews.indexOf(tag)
      if (index < 0 || tag.affix) return
      this.visitedViews.splice(index, 1)
      this.$delete(this.tagRefreshSeq, tag.path)
      this.saveVisitedViews()
    },
    closeTag(tag, index) {
      if (tag.affix) return
      if (!this.isTagActive(tag)) return this.removeTag(tag)
      // 采购附件上传中可以拒绝离开，导航确认后才能删除当前标签及缓存。
      const nextTag = this.visitedViews[index + 1] || this.visitedViews[index - 1]
      this.navigateToTag(nextTag?.fullPath || '/console', () => this.removeTag(tag))
    },
    closeOtherTags() {
      this.visitedViews = this.visitedViews.filter(tag => {
        if (tag.affix || this.isTagActive(tag)) return true
        this.$delete(this.tagRefreshSeq, tag.path)
        return false
      })
      this.saveVisitedViews()
    },
    handleTagAction(command) {
      if (command === 'closeOthers') {
        this.closeOtherTags()
      } else if (command === 'closeAll') {
        this.navigateToTag(this.tagDestination('/console'), this.closeOtherTags)
      } else if (command === 'refreshCurrent') {
        this.refreshCurrentView()
      }
    },
    refreshCurrentView() {
      const { path } = this.$route
      const tag = this.visitedViews.find(view => view.path === path)
      if (!tag) return
      this.$set(this.tagRefreshSeq, path, (this.tagRefreshSeq[path] || 0) + 1)
      tag.viewKey = this.computeRouteViewKey(this.$route)
    },
    computePageTitle(route) { return this.titleForRoute(route) },
    getMenuNameForPath(fullPath) {
      const route = fullPath === this.$route.fullPath ? this.$route : this.$router.resolve(fullPath).route
      return matchingMenuItem(this.menuItems, route)?.name || null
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
    handleAccountCommand(command) {
      if (command === 'password') this.passwordVisible = true
      if (command === 'logout') this.logout()
    },
    async logout(sessionRevoked = false) {
      if (this.loggingOut) return
      this.loggingOut = true
      this.resetNotifications()
      const token = localStorage.getItem('erp_token')
      try {
        if (token && !sessionRevoked) await apiLogout()
      } catch {
        // Clear the local session even if the server is unavailable.
      }
      this.loggingOut = false
      // 退出接口返回前可能已在另一标签页重新登录，不能清除新会话。
      const currentToken = localStorage.getItem('erp_token')
      if (currentToken && currentToken !== token) {
        this.syncStoredSession()
      } else {
        localStorage.removeItem('erp_token')
        localStorage.removeItem('erp_user')
        localStorage.removeItem('erp_me')
        localStorage.removeItem('erp_permissions')
        localStorage.removeItem('erp_menus')
        this.resetSessionCache(null)
      }
      this.leavePreviousSession()
    },
    titleForRoute(route) {
      if (!route) return this.$router.resolve('/console').route.meta.title
      const meta = route.meta || this.$router.resolve(route.path).route.meta
      return (meta.menuTitle !== false && this.getMenuNameForPath(route.fullPath || route.path)) || meta.title || '业务管理'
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
.master-menu,
.menu-subgroup {
  grid-template-columns: minmax(0, 1fr);
}
.menu-subgroup > span {
  overflow-wrap: anywhere;
}
.master-menu a > .el-icon-link:last-child {
  margin-left: auto;
  flex-shrink: 0;
}
.account-trigger {
  display: flex;
  align-items: center;
  gap: 8px;
  background: transparent;
  border: 0;
  padding: 4px;
  text-align: left;
  color: #475569;
  cursor: pointer;
}
.account-trigger:hover,
.account-trigger:focus-visible {
  color: #008b4b;
  background: #f0fdf4;
  border-radius: 6px;
}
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
@media (max-width: 380px) {
  .erp-topbar {
    gap: 4px;
    padding: 0 6px;
  }
  .top-actions {
    gap: 7px;
  }
  .user-meta-block {
    max-width: 54px;
  }
}
</style>

<style scoped>
.erp-brand .brand-name {
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
</style>
