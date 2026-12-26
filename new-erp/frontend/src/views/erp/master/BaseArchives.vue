<template>
  <section class="base-archives-page">
    <el-empty v-if="!access" description="暂无查看权限" />
    <div v-else :key="sessionVersion" class="archives-workspace">
      <!-- 页面全局头部：图标、标题、当前模块与主要操作 -->
      <header class="page-head">
        <div class="head-left">
          <span class="head-icon"><i :class="crmTabs ? 'el-icon-setting' : 'el-icon-files'" /></span>
          <div class="head-title-wrap">
            <div class="title-row">
              <h1 class="page-title">{{ crmTabs ? 'CRM 业务配置' : '基础档案' }}</h1>
              <el-tag size="small" type="success" effect="plain" class="head-tag">
                当前模块：{{ currentTab.name }} ({{ currentTabCount }})
              </el-tag>
            </div>
          </div>
        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="refreshActiveTab">刷新</el-button>
          <el-button
            v-if="canCreateCurrent"
            :disabled="createDisabled"
            :title="createDisabled ? '当前账号无可管辖的部门' : ''"
            size="small"
            type="success"
            icon="el-icon-plus"
            class="btn-theme-create"
            @click="createInActiveTab"
          >
            新增{{ currentTab.createName || currentTab.name }}
          </el-button>
        </div>
      </header>

      <!-- 全局统一页面提示条 -->
      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <slot name="tip" :companyAdmin="companyAdmin"><span>统一维护计量单位、商品分类、付款方式、成交平台和承运商，供商品管理、采购结算、销售履约及财务核算使用。</span></slot>
      </div>

      <!-- 模块选项卡容器 -->
      <div class="tabs-card">
        <el-tabs v-model="activeTab" class="archive-tabs" @tab-click="visit">
          <el-tab-pane v-for="tab in tabs" :key="tab.kind" :name="tab.kind">
            <span slot="label" class="custom-tab-item">
              <i :class="tab.icon" />
              <span>{{ tab.name }}</span>
              <span class="tab-badge code-mono">{{ counts[tab.kind] }}</span>
            </span>
            <div v-if="visited[tab.kind]" class="tab-pane-content">
              <unit-list
                v-if="tab.kind === 'units'"
                :ref="tab.kind"
                embedded
                :active="activeTab === tab.kind"
                @count-updated="updateCount(tab.kind, $event)"
              />
              <crm-stage-template-panel
                v-else-if="tab.kind === 'crm-stage-templates'"
                :ref="tab.kind"
                :active="activeTab === tab.kind"
                @scope-loaded="updateScope(tab.kind, $event)"
                @count-updated="updateCount(tab.kind, $event)"
              />
              <archive-dictionary
                v-else
                :ref="tab.kind"
                :kind="tab.kind"
                :active="activeTab === tab.kind"
                @scope-loaded="updateScope(tab.kind, $event)"
                @count-updated="updateCount(tab.kind, $event)"
              />
            </div>
          </el-tab-pane>
        </el-tabs>
      </div>
    </div>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { canCreateInScope, crmSettingsReadPermissions } from '@/utils/crmSettings'
import { sessionAccess } from '@/utils/routeAccess'
import UnitList from './UnitList.vue'
import ArchiveDictionary from './ArchiveDictionary.vue'
import CrmStageTemplatePanel from './CrmStageTemplatePanel.vue'
import { listCrmStageTemplates } from '@/api/erp/crmStageTemplates'
import { listEntity } from '../../../api/erp/master'
import { listArchives } from '../../../api/erp/base-archives'

const baseTabs = [
  { kind: 'units', name: '单位管理', createName: '单位', icon: 'el-icon-c-scale-to-original' },
  { kind: 'categories', name: '商品分类', createName: '分类', icon: 'el-icon-price-tag' },
  { kind: 'payments', name: '付款方式', icon: 'el-icon-bank-card' },
  { kind: 'platforms', name: '成交平台', createName: '平台', icon: 'el-icon-shopping-cart-2' },
  { kind: 'carriers', name: '承运商', icon: 'el-icon-truck' }
]

const emptyCounts = tabs => Object.fromEntries(tabs.map(tab => [tab.kind, '—']))

function archiveSessionKey () {
  const token = localStorage.getItem('erp_token')
  if (!token) return null
  const user = JSON.parse(localStorage.getItem('erp_user') || '{}') || {}
  return JSON.stringify([token, user.legacy_id || user.id, localStorage.getItem('erp_permissions'), localStorage.getItem('erp_me')])
}

export default {
  mixins: [createTabRefreshMixin(function () {
    if (this.archiveSession !== archiveSessionKey()) this.syncSession()
    else this.refreshActiveTab()
  })],
  name: 'BaseArchives',
  components: { UnitList, ArchiveDictionary, CrmStageTemplatePanel },
  props: {
    crmTabs: { type: Array, default: null }
  },
  data () {
    return {
      tabs: [],
      activeTab: '',
      visited: {},
      counts: {},
      scopes: {},
      sessionVersion: 0,
      access: null
    }
  },
  computed: {
    currentTab () {
      return this.tabs.find(tab => tab.kind === this.activeTab)
    },
    currentTabCount () {
      const c = this.counts[this.activeTab]
      return typeof c === 'number' ? `${c} 项` : c
    },
    currentScope () { return this.scopes[this.activeTab] },
    companyAdmin () { return this.currentScope?.is_company_admin ?? this.access?.companyAdmin },
    canCreateCurrent () {
      if (this.crmTabs) return !!this.currentScope?.permissions?.create
      return this.access && (this.activeTab === 'payments' ? this.access.managePayments : this.access.manageArchives)
    },
    createDisabled () {
      return !!this.currentScope && !canCreateInScope(this.currentScope)
    }
  },
  created () {
    this.syncSession()
    window.addEventListener('storage', this.syncSession)
    window.addEventListener('erp:session-cleared', this.syncSession)
  },
  beforeDestroy () {
    this.sessionVersion++
    window.removeEventListener('storage', this.syncSession)
    window.removeEventListener('erp:session-cleared', this.syncSession)
  },
  methods: {
    syncSession (event) {
      if (event?.key && !['erp_token', 'erp_user', 'erp_permissions', 'erp_me'].includes(event.key)) return
      const key = archiveSessionKey()
      if (this.archiveSession === key) return
      // 只在当前页面实例内缓存。切号时连同已访问子表一起重建，旧会话的响应不能覆盖新计数。
      this.archiveSession = key
      this.sessionVersion++
      this.tabs = this.crmTabs ? this.crmTabs.filter(tab => this.$can(crmSettingsReadPermissions(tab.kind))) : baseTabs
      const requested = this.activeTab || this.$route.query.tab
      this.activeTab = this.tabs.some(tab => tab.kind === requested) ? requested : (this.tabs[0]?.kind || '')
      this.scopes = {}
      this.counts = emptyCounts(this.tabs)
      this.visited = { [this.activeTab]: true }
      const canRead = this.crmTabs ? this.tabs.length > 0 : this.$can(['master.base_archive', 'master.base_archive.view'])
      this.access = key && canRead ? {
        companyAdmin: !!sessionAccess().profile.is_super_admin,
        manageArchives: this.$can('master.base_archive.create'),
        managePayments: this.$can('finance.payment_method.manage')
      } : null
      if (this.access) Object.keys(this.counts).forEach(tab => this.prefetchCount(tab))
    },
    // 纯组件内状态切换，不触发外部路由变更，避免 App.vue 中 router-view key 重建整个页面组件
    visit (tab) {
      this.$set(this.visited, tab.name, true)
    },
    updateScope (tab, scope) {
      if (this.archiveSession !== archiveSessionKey()) return this.syncSession()
      this.$set(this.scopes, tab, scope)
    },
    updateCount (tab, count) {
      // 同一窗口刷新登录资料不会触发 storage，响应落地前也要校验一次会话。
      if (this.archiveSession !== archiveSessionKey()) return this.syncSession()
      if (!this.access) return
      this.counts[tab] = Number.isSafeInteger(count) && count >= 0 ? count : '加载失败'
    },
    async prefetchCount (tab) {
      // 已挂载的页签由列表回传总数，避免重复查询和迟到的预取覆盖最新筛选结果。
      if (this.visited[tab]) return
      if (tab === 'payments' && !this.access.managePayments && !this.$can('finance.payment_method.view')) return
      const version = this.sessionVersion
      const params = { per_page: 10 }
      let count
      try {
        let response
        if (tab === 'units') response = await listEntity('units', params)
        else if (tab === 'crm-stage-templates') response = await listCrmStageTemplates(params)
        else response = await listArchives(tab, params)
        count = response.data.total
      } catch (_) {
        count = null
      }
      if (version === this.sessionVersion && !this.visited[tab]) this.updateCount(tab, count)
    },
    activeTabPanel () {
      const ref = this.$refs[this.activeTab]
      return Array.isArray(ref) ? ref[0] : ref
    },
    refreshActiveTab () {
      const panel = this.activeTabPanel()
      if (panel && !panel.loading) panel.load()
    },
    createInActiveTab () {
      if (!this.canCreateCurrent || this.createDisabled) return
      this.activeTabPanel()?.openCreate()
    }
  }
}
</script>

<style scoped>
.base-archives-page {
  min-width: 0;
  width: 100%;
  color: #1f2937;
  padding: 16px 20px 24px;
  box-sizing: border-box;
}

.archives-workspace {
  width: 100%;
  min-width: 0;
}

/* 页面头部 */
.page-head {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 14px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.head-left {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 12px;
}

.head-icon {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
}

.head-tag {
  border-radius: 4px;
  font-weight: 500;
}

.head-actions {
  display: flex;
  min-width: 0;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.btn-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}

.btn-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}

.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

.btn-theme-create.is-disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* 选项卡卡片容器 */
.tabs-card {
  min-width: 0;
}

.archive-tabs {
  min-width: 0;
}

.archive-tabs ::v-deep .el-tabs__header {
  margin: 0 0 14px;
  background: #ffffff;
  padding: 6px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.02);
}

.archive-tabs ::v-deep .el-tabs__nav-wrap::after {
  display: none;
}

.archive-tabs ::v-deep .el-tabs__item {
  height: 40px;
  line-height: 40px;
  padding: 0 18px !important;
  font-size: 14px;
  font-weight: 500;
  color: #475569;
  border-radius: 6px;
  transition: color 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.archive-tabs ::v-deep .el-tabs__item:hover {
  color: #008b4b;
  background: #f0fdf4;
}

.archive-tabs ::v-deep .el-tabs__item.is-active {
  color: #008b4b;
  font-weight: 600;
}

.archive-tabs ::v-deep .el-tabs__active-bar {
  background: #008b4b;
  height: 3px;
  border-radius: 2px;
  transition: transform 0.22s cubic-bezier(0.4, 0, 0.2, 1), width 0.22s cubic-bezier(0.4, 0, 0.2, 1);
}

.archive-tabs ::v-deep .el-tabs__content {
  overflow: visible;
}

.custom-tab-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  user-select: none;
}

.custom-tab-item i {
  font-size: 15px;
}

.tab-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 22px;
  height: 18px;
  line-height: 18px;
  padding: 0 5px;
  box-sizing: border-box;
  background: #f1f5f9;
  border-radius: 9px;
  font-size: 11px;
  font-weight: 600;
  color: #64748b;
  margin-left: 2px;
  transition: background-color 0.2s, color 0.2s;
}

.archive-tabs ::v-deep .el-tabs__item.is-active .tab-badge {
  background: #dcfce7;
  color: #15803d;
}

.code-mono {
  font-family: SFMono-Regular, Consolas, "Liberation Mono", Menlo, Courier, monospace;
  font-variant-numeric: tabular-nums;
}

.tab-pane-content {
  min-width: 0;
}

/* 响应式断点适配 */
@media (max-width: 1180px) {
  .archive-tabs ::v-deep .el-tabs__item {
    padding: 0 12px !important;
  }

  .page-head {
    padding: 12px 14px;
  }

  .head-actions .el-button + .el-button {
    margin-left: 0;
  }
}

@media (max-width: 900px) {
  .base-archives-page {
    padding: 12px;
  }

  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }

  .head-actions {
    width: 100%;
    justify-content: flex-end;
  }
}

@media (max-width: 600px) {
  .base-archives-page {
    padding: 8px;
  }

  .archive-tabs ::v-deep .el-tabs__item {
    padding: 0 10px !important;
    font-size: 13px;
  }

  .title-row {
    flex-wrap: wrap;
  }
}
</style>
