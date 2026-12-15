<template>
  <section class="mcp-page">
    <section class="page-header" :inert="dialog ? '' : null">
      <h1>AI 工具管理与 MCP 桥接中心</h1>
    </section>

    <div v-if="!canManage" class="panel-card empty" role="status">
      <span v-if="booting">正在获取管理权限…</span>
      <template v-else>
        <strong>{{ accessError || '当前账号没有工具管理权限。' }}</strong>
        <button class="btn" @click="init">重新加载</button>
      </template>
    </div>
    <template v-else>
      <section class="kpi-grid" aria-label="工具与连接概览" :inert="dialog ? '' : null">
        <button v-for="card in kpiCards" :key="card.id" type="button" class="kpi-card"
          :class="{ accent: tab === card.tab }" :aria-pressed="tab === card.tab"
          :disabled="!tabs.includes(card.tab)" @click="tab = card.tab">
          <span class="kpi-label">{{ card.label }}</span>
          <strong class="kpi-value">{{ count(card.value == null ? null : kpiValues[card.id]) }}</strong>
          <span class="kpi-sub">{{ card.sub }}</span>
        </button>
      </section>

      <!-- 权限改变时立即卸载原面板，避免失权内容留在离场动画里。 -->
      <section :key="tabs.join(',')" class="panel-card" :inert="dialog ? '' : null">
        <div class="tab-bar">
          <div ref="tabs" class="tabs">
            <button v-for="key in tabs" :key="key" class="tab-btn" :class="{ active: tab === key }"
              :aria-pressed="tab === key" @click="tab = key">
              {{ sections[key].name }} <span class="tab-count">{{ count(lists[key].total) }}</span>
            </button>
            <span v-if="inkStyle" class="tab-ink" :style="inkStyle" aria-hidden="true"></span>
          </div>
          <button class="endpoint-pill" :class="{ copied: endpointCopied }" title="点击复制完整 MCP 服务端点" @click="copyEndpoint">
            MCP 端点：/api/v1/erp/ai/mcp
            <span class="copy-state" aria-live="polite">
              <i class="el-icon-document-copy" aria-hidden="true"></i>
              <span :aria-hidden="!endpointCopied">✓ 已复制</span>
            </span>
          </button>
        </div>
        <transition name="pane-fade" mode="out-in" :css="!reducedMotion" @before-leave="disableLeavingPane">
          <div :key="tab" class="tab-pane">
            <div v-if="tab === 'dataSources' && canManageSources && builtins.length" class="inline builtins">
              <strong><i class="el-icon-lock"></i> 内置受保护</strong>
              <span v-for="item in builtins" :key="item.code" class="badge slate">{{ item.name }}</span>
            </div>
            <div v-if="catalogError" class="inline error-text" role="alert">
              {{ catalogError }} <button class="link-btn" @click="refreshCatalog">重新加载数据源</button>
            </div>

            <div class="filters" :class="{ 'tool-filters': tab === 'tools' }">
              <div class="filter-left">
                <input v-model="list.query.keyword" type="search" class="input search-input" autocomplete="off"
                  :placeholder="section.search" :aria-label="section.search" :maxlength="tab === 'connectors' ? 100 : 160"
                  @input="scheduleSearch" @keyup.enter="load(tab, 1)">
                <div v-for="(options, filter) in section.filters" :key="filter" class="segmented" :class="{ 'source-filter': filter === 'source_type' }"
                  role="group" :aria-label="options['']">
                  <button v-for="(label, key) in options" :key="key" :aria-pressed="list.query[filter] === key"
                    :class="{ active: list.query[filter] === key }" @click="filterBy(filter, key)">{{ label }}</button>
                </div>
              </div>
              <button class="btn btn-primary" :disabled="tab === 'tools' && toolEditorDisabled"
                @click="open(section.dialog)">{{ section.add }}</button>
            </div>

            <div v-if="list.error" class="empty">
              <span class="error-text" role="alert">{{ list.error }}</span>
              <button class="btn" @click="load(tab)">重新加载</button>
            </div>
            <template v-else>
              <div class="table-wrap" :aria-busy="list.loading">
                <table :class="'table-' + tab">
                  <thead>
                    <tr><th v-for="column in section.columns" :key="column">{{ column }}</th></tr>
                  </thead>
                  <tbody v-if="showSkeleton" class="placeholder-rows" aria-hidden="true">
                    <tr v-for="n in 4" :key="n">
                      <td :colspan="section.columns.length">
                        <div class="skeleton-row">
                          <span v-for="bar in 5" :key="bar"></span>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="!list.items.length" class="placeholder-rows">
                    <tr><td :colspan="section.columns.length" class="empty-cell">
                      {{ filtered ? '没有符合当前条件的记录' : section.empty }}
                      <button v-if="filtered" class="link-btn" @click="reset(tab)">清空筛选</button>
                    </td></tr>
                  </tbody>
                  <tbody v-else-if="tab === 'tools'">
                    <tr v-for="row in list.items" :key="row.code">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill" :class="{ 'builtin-code': row.source_type === 'builtin' }">{{ row.code }}</span></span>
                        <span v-if="rowErrors[row.code]" class="error-text" role="alert">{{ rowErrors[row.code] }}</span>
                      </td>
                      <td><span class="badge" :class="sourceColors[row.source_type]">{{ sources[row.source_type] }}</span></td>
                      <td>{{ row.description || '—' }}</td>
                      <td>
                        <span class="badge green">{{ row.security_level }}</span>
                        <span v-if="row.source_type === 'erp_view'" class="sub-text">{{ entityName(row) }} · {{ row.config.fields.length }} 个字段</span>
                        <details v-if="row.allowed_roles.length > 2" class="sub-text">
                          <summary>{{ roleName(row.allowed_roles[0]) }}等 {{ row.allowed_roles.length }} 个角色</summary>
                          {{ row.allowed_roles.map(roleName).join('、') }}
                        </details>
                        <span v-else-if="row.allowed_roles.length" class="sub-text">角色 · {{ row.allowed_roles.map(roleName).join('、') }}</span>
                        <details v-if="row.required_permissions.length > 2" class="sub-text">
                          <summary>ERP 权限 · {{ row.required_permissions.length }} 项</summary>
                          {{ row.required_permissions.join('、') }}
                        </details>
                        <span v-else-if="row.required_permissions.length" class="sub-text">ERP 权限 · {{ row.required_permissions.join('、') }}</span>
                        <span v-else-if="!row.allowed_roles.length" class="sub-text">{{ row.source_type === 'dify_kb' ? '未配置开放范围' : '登录员工' }}</span>
                      </td>
                      <td v-for="(label, field) in toggles" :key="field" :data-label="label">
                        <label class="switch" :title="switchHint(row, field)" :class="{ saving: savingTools[row.code] === field }"
                          :aria-busy="savingTools[row.code] === field">
                          <input type="checkbox" :aria-label="row.name + ' ' + label" :checked="row[field]"
                            :disabled="row.source_type === 'mcp_remote' || !!savingTools[row.code] || list.loading"
                            @change="toggle(row, field)">
                          <span class="slider"></span>
                        </label>
                        <span v-if="row.source_type === 'mcp_remote'" class="sub-text">{{ field === 'enabled' ? '连接器管理' : '禁止转发' }}</span>
                      </td>
                      <td>
                        <div class="action-row">
                          <button v-if="row.source_type === 'mcp_remote'" class="link-btn" @click="showConnector(row)">管理勾选</button>
                          <button class="link-btn" :disabled="!!savingTools[row.code] || list.loading || toolEditorDisabled" @click="open('tool', row)">
                            {{ row.source_type === 'mcp_remote' ? '开放范围' : '编辑' }}
                          </button>
                          <button class="link-btn" :disabled="!!savingTools[row.code] || list.loading" @click="open('trial', row)">试跑</button>
                          <button v-if="['erp_view', 'dify_kb', 'http_readonly'].includes(row.source_type)" class="link-btn danger"
                            :disabled="!!savingTools[row.code] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'tokens'">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.token_prefix }}…</span> · {{ channels(row) }}</span></td>
                      <td data-label="绑定员工"><strong>{{ row.user_name_snapshot }}</strong><span class="sub-text">ID {{ row.user_legacy_id }}</span></td>
                      <td data-label="允许查询">
                        <details v-if="row.allowed_tools.length > 4">
                          <summary>共 {{ row.allowed_tools.length }} 项</summary>{{ toolNames(row.allowed_tools) }}
                        </details>
                        <span v-else>{{ toolNames(row.allowed_tools) || '无' }}</span>
                      </td>
                      <td><span class="badge green">{{ row.max_security_level }} 上限</span>
                        <span class="sub-text">{{ row.rate_limit_per_min }} 次/分钟 · {{ row.ip_whitelist.length ? '限制 IP' : '不限 IP' }}</span>
                      </td>
                      <td>{{ row.expires_at ? localTime(row.expires_at) + ' 到期' : '长期有效' }}
                        <span class="sub-text">{{ row.last_used_at ? '最近使用 ' + localTime(row.last_used_at) : '尚未使用' }} {{ row.last_used_ip }}</span>
                      </td>
                      <td><span class="badge" :class="tokenColors[row.status]">{{ section.filters.status[row.status] }}</span></td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" @click="open('guide', row)">接入说明</button>
                          <template v-if="row.status !== 'revoked'">
                            <button class="link-btn" :disabled="list.loading" @click="open('token', row)">改权限</button>
                            <button class="link-btn danger" :disabled="list.loading" @click="open('confirm', row)">吊销</button>
                          </template>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'connectors'">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.code }}</span></span></td>
                      <td><span class="badge slate">MCP Streamable HTTP</span><span class="sub-text">{{ row.endpoint_url }}</span></td>
                      <td data-label="同步 / 启用">{{ (row.discovered_tools_json || []).length }} / {{ (row.enabled_tools_json || []).length }}</td>
                      <td>
                        <span v-if="syncing[row.id]">检测并同步中…</span>
                        <template v-else-if="row.last_checked_at">
                          <span class="badge" :class="row.last_check_ok ? 'green' : 'red'">{{ row.last_check_ok ? '连通' : '失败' }}</span>
                          <span class="sub-text">{{ localTime(row.last_checked_at) }}</span>
                          <span class="sub-text" :class="{ 'error-text': !row.last_check_ok }">{{ row.last_check_message }}</span>
                        </template>
                        <span v-else>尚未检测</span>
                        <span v-if="syncErrors[row.id]" class="error-text" role="alert">{{ syncErrors[row.id] }}</span>
                      </td>
                      <td><span class="badge" :class="row.status === 'enabled' ? 'green' : 'amber'">{{ section.filters.status[row.status] }}</span></td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="sync(row)">测试并同步</button>
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="open('pick', row)">勾选工具</button>
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="open('connector', row)">编辑</button>
                          <button class="link-btn danger" :disabled="!!syncing[row.id] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'dataSources' && canManageSources">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.code }}</span></span></td>
                      <td data-label="数据表">{{ row.table_name }}</td>
                      <td data-label="字段">{{ row.allowed_fields.length }} 个<span v-if="row.amount_fields.length" class="sub-text">金额 {{ row.amount_fields.length }} 个</span></td>
                      <td data-label="所需权限">
                        <details v-if="row.required_permissions.length > 1">
                          <summary>任一权限 · {{ row.required_permissions.length }} 项</summary>
                          {{ row.required_permissions.join(' / ') }}
                        </details>
                        <span v-else>{{ row.required_permissions[0] }}</span>
                      </td>
                      <td data-label="本人过滤">{{ row.owner_column || '不限制' }}</td>
                      <td data-label="启用">
                        <label class="switch" :class="{ saving: savingSources[row.id] }" :aria-busy="!!savingSources[row.id]">
                          <input type="checkbox" :aria-label="row.name + ' 启用'" :checked="row.enabled"
                            :disabled="!!savingSources[row.id] || list.loading" @change="toggleSource(row)">
                          <span class="slider"></span>
                        </label>
                      </td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" :disabled="!!savingSources[row.id] || list.loading" @click="open('source', row)">编辑</button>
                          <button class="link-btn danger" :disabled="!!savingSources[row.id] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <ai-mcp-pager :page="list.page" :total="list.total || 0" :size="list.size" :disabled="list.loading"
                sizeable @change="load(tab, $event)" @size="changeSize" />
            </template>
          </div>
        </transition>
      </section>
    </template>

    <ai-tool-editor v-if="dialog === 'tool'" :row="current" :meta="meta" @saved="toolSaved" @stale="refreshCatalog"
      @forbidden="loseAccess('tools')" @toast="notify" @close="close" />
    <ai-data-source-dialog v-if="canManageSources && dialog === 'source'" :row="current"
      @saved="sourceSaved" @stale="refreshSources()" @forbidden="loseAccess('dataSources')" @close="close" />
    <ai-tool-trial v-if="dialog === 'trial'" :row="current" @close="close" />
    <ai-token-dialog v-if="canIssue && (dialog === 'token' || dialog === 'guide')" :row="current" :guide="dialog === 'guide'"
      :endpoint="endpoint" @saved="tokenSaved" @stale="load('tokens')" @toast="notify" @close="close" />
    <ai-connector-dialog v-if="dialog === 'connector' || dialog === 'pick'" :row="current" :picking="dialog === 'pick'"
      @saved="connectorSaved" @stale="load('connectors')" @toast="notify" @close="close" />

    <el-dialog v-if="dialog === 'confirm'" class="mcp-dialog" append-to-body top="0" width="480px" :visible="true"
      :title="sections[confirmTab].action" :close-on-click-modal="false" :close-on-press-escape="!confirming" :show-close="!confirming" @close="close">
      <strong>确认{{ sections[confirmTab].action }}「{{ current.name }}」？</strong>
      <div class="warn-box">{{ sections[confirmTab].warning }}</div>
      <div slot="footer" class="dialog-foot">
        <span v-if="confirmError" class="error-text" role="alert">{{ confirmError }}</span>
        <button class="btn" :disabled="confirming" @click="close">取消</button>
        <button class="btn btn-danger-outline" :disabled="confirming || !!confirmError" @click="confirm">{{ confirming ? '处理中…' : confirmTab === 'tokens' ? '吊销' : '删除' }}</button>
      </div>
    </el-dialog>

    <transition name="toast" :css="!reducedMotion">
      <div v-if="message" class="toast" :class="{ failed: toastFailed }" role="status">
        <i :class="toastFailed ? 'el-icon-warning-outline' : 'el-icon-circle-check'" aria-hidden="true"></i>
        <span>{{ message }}</span>
      </div>
    </transition>
  </section>
</template>

<script>
import { listAiTools, getAiToolsMeta, updateBuiltinAiTool, updateCustomAiTool, deleteCustomAiTool } from '../../../api/erp/ai'
import { listAiConnectors, deleteAiConnector, syncAiConnector, listAiTokens, revokeAiToken } from '../../../api/erp/ai'
import { listAiDataSources, updateAiDataSource, deleteAiDataSource } from '../../../api/erp/ai'
import AiDataSourceDialog from './AiDataSourceDialog.vue'
import AiToolEditor from './AiToolEditor.vue'
import AiToolTrial from './AiToolTrial.vue'
import AiTokenDialog from './AiTokenDialog.vue'
import AiConnectorDialog from './AiConnectorDialog.vue'
import AiMcpPager from './AiMcpPager.vue'
import { copyText, errorText } from './aiMcpUtils'

const sources = {
  builtin: 'ERP 内置', erp_view: '业务视图', dify_kb: 'Dify 知识库', http_readonly: '外部 HTTP', mcp_remote: '远端 MCP'
}
const sections = {
  tools: {
    name: '工具管理', search: '工具编码、名称或描述', empty: '暂无工具',
    dialog: 'tool', add: '+ 新增工具',
    filters: {
      source_type: { '': '全部来源', ...sources },
      security_level: { '': '全部密级', L1: 'L1 一般', L2: 'L2 运营' }
    },
    columns: ['工具名称 / 编码', '来源', '用途描述', '密级与权限', '对外 MCP', '启用', '操作'],
    list: listAiTools, remove: deleteCustomAiTool, action: '删除自定义工具',
    warning: '删除后，智能体和密钥将无法调用此工具。'
  },
  tokens: {
    name: '入向连接密钥', search: '密钥名称、前缀或员工姓名', empty: '暂无密钥',
    dialog: 'token', add: '🔑 颁发新密钥',
    filters: { status: { '': '全部状态', active: '生效中', expired: '已过期', revoked: '已吊销' } },
    columns: ['密钥名称 / 前缀', '绑定员工', '授权工具', '密级 / 限流', '有效期 / 最近使用', '状态', '操作'],
    list: listAiTokens, remove: revokeAiToken, action: '吊销密钥',
    warning: '吊销后，使用此密钥的客户端将立即失去访问权限。'
  },
  connectors: {
    name: '出向 MCP 连接器', search: '连接器名称或编码', empty: '暂无连接器',
    dialog: 'connector', add: '+ 新增外部 MCP 连接器',
    filters: { status: { '': '全部状态', enabled: '已启用', disabled: '未启用' } },
    columns: ['连接器名称 / 编码', '协议与地址', '同步 / 启用', '最近检测', '状态', '操作'],
    list: listAiConnectors, remove: deleteAiConnector, action: '删除连接器',
    warning: '删除后，同步的远端工具将一并移除。'
  },
  dataSources: {
    name: '数据源白名单', search: '编码、名称或数据表', empty: '暂无自定义白名单表',
    dialog: 'source', add: '+ 新增白名单表',
    filters: { enabled: { '': '全部状态', enabled: '已启用', disabled: '已停用' } },
    columns: ['名称 / 编码', '数据表', '字段', '所需权限', '本人过滤', '启用', '操作'],
    list: listAiDataSources, remove: deleteAiDataSource, action: '删除白名单表',
    warning: '删除后，原编码不可复用，业务表数据保留。'
  }
}

function listState(key) {
  const query = { keyword: '' }
  for (const filter of Object.keys(sections[key].filters)) query[filter] = ''
  return { query, page: 1, size: 10, total: null, items: [], kpi: {}, loading: false, error: '', seq: 0 }
}

export default {
  name: 'AiToolsMcp',
  components: { AiToolEditor, AiToolTrial, AiTokenDialog, AiConnectorDialog, AiDataSourceDialog, AiMcpPager },
  data: () => ({
    sections, sources, tab: 'tools', meta: {}, booting: false, accessError: '',
    lists: { tools: listState('tools'), tokens: listState('tokens'), connectors: listState('connectors'), dataSources: listState('dataSources') },
    builtins: [], savingSources: {}, catalogBusy: false, catalogError: '', catalogSeq: 0, enabledConnectors: null,
    sourceColors: { builtin: 'slate', erp_view: 'green', dify_kb: 'dify', http_readonly: 'amber', mcp_remote: 'slate' },
    tokenColors: { active: 'green', revoked: 'red', expired: 'amber' },
    toggles: { allow_external_mcp: '允许对外 MCP', enabled: '启用' },
    connectorCount: null, rowErrors: Object.create(null), savingTools: Object.create(null), syncing: {}, syncErrors: {},
    dialog: '', current: null, confirmTab: '', confirming: false, confirmError: '', message: '', toastFailed: false,
    inkStyle: null, switchedWhileLoading: false, endpointCopied: false, reducedMotion: false,
    kpiValues: { tools: null, tokens: null, connectors: null, calls: null },
    endpoint: new URL('/api/v1/erp/ai/mcp', window.location.origin).href
  }),
  computed: {
    canManage() { return !!(this.meta.permissions?.tools_manage || this.canIssue) },
    canIssue() { return !!this.meta.permissions?.token_manage },
    canManageSources() { return this.meta.permissions?.data_sources_manage === true },
    roleNames() { return new Map((this.meta.roles || []).map(role => [role.code, role.name])) },
    toolEditorDisabled() {
      return this.catalogBusy || !!this.catalogError || Object.keys(this.savingSources).length > 0
    },
    tabs() {
      const keys = this.canIssue ? ['tools', 'tokens', 'connectors'] : ['tools', 'connectors']
      if (this.canManageSources) keys.push('dataSources')
      return keys
    },
    section() { return sections[this.tab] },
    list() { return this.lists[this.tab] },
    filtered() { return Object.values(this.list.query).some(Boolean) },
    toolStats() { return this.lists.tools.kpi },
    tokenStats() { return this.canIssue ? this.lists.tokens.kpi : {} },
    showSkeleton() { return this.list.loading && (!this.list.items.length || this.switchedWhileLoading) },
    kpiCards() {
      const tools = this.toolStats
      const tokens = this.tokenStats
      return [
        {
          id: 'tools', tab: 'tools', label: '已启用工具', value: tools.enabled_count,
          sub: '全部工具 · 内置 ' + this.count(tools.builtin_count) + ' · 自定义 ' + this.count(tools.custom_count)
        },
        {
          id: 'tokens', tab: 'tokens', label: '生效密钥', value: tokens.active_count,
          sub: this.canIssue ? '对外工具 ' + this.count(tools.external_count) : '无查看权限'
        },
        {
          id: 'connectors', tab: 'connectors', label: '外部 MCP 连接器', value: this.connectorCount,
          sub: '启用 ' + this.count(this.enabledConnectors)
        },
        {
          id: 'calls', tab: 'tokens', label: '近 7 天 MCP / OpenAPI 调用', value: tokens.calls_7d,
          sub: this.canIssue ? '拦截 ' + this.count(tokens.denied_7d) + ' 次' : '无查看权限'
        }
      ]
    }
  },
  watch: {
    tabs() { this.$nextTick(this.observeTabs) },
    tab() {
      this.switchedWhileLoading = this.list.loading
      this.$nextTick(this.alignInk)
    },
    'list.loading'(loading) {
      if (!loading) this.switchedWhileLoading = false
    },
    kpiCards(cards, previous) {
      cards.forEach(({ id, value }, index) => {
        if (value !== previous[index].value) this.animateCount(id, value)
      })
    }
  },
  created() {
    this._timers = {}
    this._countFrames = {}
    this._motion = window.matchMedia('(prefers-reduced-motion: reduce)')
    this.reducedMotion = this._motion.matches
    this.init()
  },
  mounted() {
    this._motion.addEventListener('change', this.updateMotion)
    window.addEventListener('resize', this.alignInk)
    this.observeTabs()
  },
  beforeDestroy() {
    this._tabObserver?.disconnect()
    window.removeEventListener('resize', this.alignInk)
    this._motion.removeEventListener('change', this.updateMotion)
    for (const frame of Object.values(this._countFrames)) cancelAnimationFrame(frame)
    clearTimeout(this._copyTimer)
    for (const timer of Object.values(this._timers)) clearTimeout(timer)
    clearTimeout(this._toastTimer)
  },
  methods: {
    disableLeavingPane(el) {
      // 离场期间 tab 已指向新列表，旧面板不能再触发按钮或搜索事件。
      el.setAttribute('inert', '')
    },
    observeTabs() {
      this._tabObserver?.disconnect()
      const tabs = this.$refs.tabs
      if (!tabs || this._isDestroyed) {
        this.inkStyle = null
        return
      }
      if (window.ResizeObserver) {
        this._tabObserver = new ResizeObserver(this.alignInk)
        this._tabObserver.observe(tabs)
        // 总数更新可能只改变单个按钮宽度，整行宽度不变。
        tabs.querySelectorAll('.tab-btn').forEach(button => this._tabObserver.observe(button))
      }
      this.alignInk()
    },
    alignInk() {
      const tabs = this.$refs.tabs
      const active = tabs?.querySelector('.tab-btn.active')
      if (!active || this._isDestroyed) return
      const rect = active.getBoundingClientRect()
      const bar = tabs.getBoundingClientRect()
      // 以激活按钮所在行的底边定位。缩放 100px 基准条，滑动中不逐帧重排宽度。
      this.inkStyle = {
        transform: `translateX(${rect.left - bar.left}px) translateY(${rect.bottom - bar.bottom}px) scaleX(${rect.width / 100})`
      }
    },
    updateMotion() {
      this.reducedMotion = this._motion.matches
      if (!this.reducedMotion) return
      this.kpiCards.forEach(({ id, value }) => this.animateCount(id, value))
    },
    animateCount(id, value) {
      cancelAnimationFrame(this._countFrames[id])
      const from = this.kpiValues[id] ?? 0
      if (value == null || value === from || this.reducedMotion) {
        this.kpiValues[id] = value
        return
      }
      const start = performance.now()
      const step = now => {
        const progress = Math.min(1, Math.max(0, (now - start) / 320))
        this.kpiValues[id] = Math.round(value + (from - value) * (1 - progress) ** 3)
        if (progress < 1) this._countFrames[id] = requestAnimationFrame(step)
      }
      this._countFrames[id] = requestAnimationFrame(step)
    },
    count(value) { return value == null ? '—' : value.toLocaleString('zh-CN') },
    localTime(value) {
      return new Date(value).toLocaleString('zh-CN', { hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
    },
    entityName(row) {
      return this.meta.entities?.[row.config.entity]?.name || row.config.entity
    },
    roleName(code) {
      return this.roleNames.get(code) || code
    },
    channels(row) {
      return row.channels.map(c => c === 'mcp' ? 'MCP' : 'OpenAPI').join(' + ')
    },
    toolNames(codes) {
      const known = this.lists.tools.items
      return codes.map(code => known.find(tool => tool.code === code)?.name || code).join('、')
    },
    notify(message, failed = false) {
      if (this._isDestroyed) return
      clearTimeout(this._toastTimer)
      this.toastFailed = failed
      this.message = message
      this._toastTimer = setTimeout(() => { this.message = '' }, failed ? 4200 : 2600)
    },
    async copyEndpoint() {
      try {
        await copyText(this.endpoint)
        if (this._isDestroyed) return
        clearTimeout(this._copyTimer)
        this.endpointCopied = true
        this._copyTimer = setTimeout(() => { this.endpointCopied = false }, 1600)
      } catch {
        if (this._isDestroyed) return
        this.endpointCopied = false
        this.notify('复制失败，请手动复制 ' + this.endpoint, true)
      }
    },
    async init() {
      if (this.booting) return
      this.booting = true
      this.accessError = ''
      try {
        // 管理端可独立登录，先从元数据判权，避免触发工作台初始化或向无权限账号请求员工和密钥。
        const { data } = await getAiToolsMeta()
        if (this._isDestroyed) return
        this.meta = data.data
        if (this.canManage) this.tabs.forEach(key => this.load(key))
      } catch (err) {
        this.accessError = errorText(err)
      } finally {
        this.booting = false
      }
    },
    loseAccess(key) {
      if (!this.canManage) return
      if (key === 'dataSources') {
        clearTimeout(this._timers.dataSources)
        this.meta.permissions.data_sources_manage = false
        // 白名单管理权与工具权限独立。失权后连同工具元数据中的自定义列一起清掉。
        this.meta.entities = Object.fromEntries(Object.entries(this.meta.entities).filter(([, value]) => value.is_builtin))
        this.catalogSeq++
        this.catalogBusy = false
        this.catalogError = ''
        this.lists.dataSources = listState('dataSources')
        this.builtins = []
        if (['source', 'tool'].includes(this.dialog) || this.current?.source_type === 'erp_view' ||
            (this.dialog === 'confirm' && this.confirmTab === key)) this.close()
        if (this.tab === key) this.tab = 'tools'
        this.lists.tools = listState('tools')
        this.load('tools')
        this.notify('已无白名单管理权限', true)
        return
      }
      if (key === 'tokens') {
        // 超管始终拥有密钥管理权，密钥列表被拒绝时不能继续沿用旧的超管目录。
        if (this.canManageSources) this.loseAccess('dataSources')
        this.meta.permissions.token_manage = false
        this.lists.tokens = listState('tokens')
        if (this.dialog === 'token' || this.dialog === 'guide' || (this.dialog === 'confirm' && this.confirmTab === key)) this.close()
        if (this.tab === 'tokens') this.tab = 'tools'
        this.notify('当前账号已无密钥管理权限')
        return
      }
      this.close()
      this.catalogSeq++
      this.catalogBusy = false
      this.catalogError = ''
      this.builtins = []
      this.enabledConnectors = null
      this.meta = {}
      this.accessError = '当前账号没有工具及连接器管理权限。'
      this.tab = 'tools'
      for (const section of Object.keys(sections)) this.lists[section] = listState(section)
      this.connectorCount = null
    },
    scheduleSearch(event) {
      if (event.target.composing) return
      const key = this.tab
      const prefix = this.list.query.keyword.match(/jterp_pat_[0-9a-f]{6}(?=[0-9a-f])/i)
      if (prefix) {
        this.list.query.keyword = prefix[0]
        this.notify('已自动截取密钥前缀用于搜索')
      }
      clearTimeout(this._timers[key])
      this.list.seq++
      this.list.loading = true
      this._timers[key] = setTimeout(() => this.load(key, 1), 300)
    },
    filterBy(filter, value) {
      this.list.query[filter] = value
      this.load(this.tab, 1)
    },
    changeSize(size) {
      this.list.size = size
      this.load(this.tab, 1)
    },
    reset(key) {
      this.lists[key].query = listState(key).query
      this.lists[key].size = 10
      this.load(key, 1)
    },
    async load(key, page = this.lists[key].page) {
      if (this._isDestroyed || !this.canManage || !this.tabs.includes(key)) return
      clearTimeout(this._timers[key])
      const state = this.lists[key]
      const seq = ++state.seq
      const params = { ...state.query, page, per_page: state.size }
      if (key === 'dataSources' && params.enabled) params.enabled = params.enabled === 'enabled' ? 1 : 0
      state.loading = true
      state.error = ''
      try {
        const { data } = await sections[key].list(params)
        // 每个页签独立排序请求，迟到的检索结果不能覆盖新条件或失权后的空态。
        if (this._isDestroyed || state !== this.lists[key] || seq !== state.seq) return
        const { items, total, kpi } = data.data
        const last = Math.max(1, Math.ceil(total / state.size))
        if (page > last) return this.load(key, last)
        Object.assign(state, { items, total, page, kpi: kpi || {} })
        if (key === 'dataSources') this.builtins = data.data.builtins
        if (key === 'connectors') {
          const unfiltered = !params.keyword.trim() && !params.status
          if (unfiltered) this.connectorCount = total
          if (unfiltered && items.length === total) {
            this.enabledConnectors = items.filter(item => item.status === 'enabled').length
          } else if (!params.keyword.trim() && params.status === 'enabled') {
            this.enabledConnectors = total
          } else if (this.enabledConnectors === null) this.refreshConnectorCount(state, seq, 'enabled')
          if (this.connectorCount === null) this.refreshConnectorCount(state, seq)
        }
      } catch (err) {
        if (this._isDestroyed || state !== this.lists[key] || seq !== state.seq) return
        if (err.response?.status === 403) return this.loseAccess(key)
        Object.assign(state, { items: [], total: null, error: errorText(err), kpi: {} })
        if (key === 'connectors' && !params.keyword.trim() && !params.status) this.connectorCount = null
      } finally {
        if (seq === state.seq) state.loading = false
      }
    },
    async refreshConnectorCount(state, seq, status = '') {
      try {
        const { data } = await listAiConnectors({ status })
        if (state !== this.lists.connectors || seq !== state.seq) return
        if (status) this.enabledConnectors = data.data.total
        else this.connectorCount = data.data.total
      } catch (err) {
        if (state !== this.lists.connectors || seq !== state.seq) return
        if (err.response?.status === 403) this.loseAccess('connectors')
        else this.notify('连接器总数加载失败，请清空筛选重试。', true)
      }
    },
    open(dialog, row = null) {
      if (dialog === 'tool' && this.toolEditorDisabled) return
      if ((dialog === 'source' || this.tab === 'dataSources' && dialog === 'confirm') && !this.canManageSources) return
      if (dialog === 'confirm') this.confirmTab = this.tab
      this.current = row
      this.dialog = dialog
      this.confirmError = ''
    },
    close() {
      this.dialog = ''
      this.current = null
    },
    switchHint(row, field) {
      if (row.source_type !== 'mcp_remote') return this.toggles[field]
      return field === 'enabled' ? '请在出向连接器中勾选或停用' : '禁止将远端工具转发给外部客户端'
    },
    showConnector(row) {
      this.tab = 'connectors'
      this.list.query.status = ''
      this.list.query.keyword = row.code.split('.')[1] || ''
      this.load('connectors', 1)
    },
    async toggle(row, field) {
      if (row.source_type === 'mcp_remote' || this.savingTools[row.code]) return
      const previous = row[field]
      const payload = { [field]: !previous, business_version: row.business_version }
      this.$set(this.savingTools, row.code, field)
      this.$delete(this.rowErrors, row.code)
      row[field] = !previous
      try {
        const { data } = row.source_type === 'builtin'
          ? await updateBuiltinAiTool(row.code, payload)
          : await updateCustomAiTool(row.id, payload)
        Object.assign(row, data.data)
        this.notify('已更新' + this.toggles[field] + '设置')
        await this.load('tools')
      } catch (err) {
        row[field] = previous
        const reason = errorText(err)
        this.$set(this.rowErrors, row.code, reason)
        this.notify(reason, true)
        if (err.response?.status === 403) this.loseAccess('tools')
        else if ([404, 409].includes(err.response?.status) || !err.response) await this.load('tools')
      } finally {
        this.$delete(this.savingTools, row.code)
      }
    },
    async refreshCatalog() {
      if (!this.canManage || this._isDestroyed) return
      const seq = ++this.catalogSeq
      this.catalogBusy = true
      this.catalogError = ''
      this.load('tools')
      try {
        const { data } = await getAiToolsMeta()
        // 连续切换启停时只采纳最后一次目录，刷新成功前不能再按旧授权编辑。
        if (this._isDestroyed || seq !== this.catalogSeq) return
        if (this.canManageSources && !data.data.permissions.data_sources_manage) this.loseAccess('dataSources')
        if (this.canIssue && !data.data.permissions.token_manage) this.loseAccess('tokens')
        this.meta = data.data
      } catch (err) {
        if (this._isDestroyed || seq !== this.catalogSeq) return
        if (err.response?.status === 403) this.loseAccess('tools')
        else this.catalogError = errorText(err)
      } finally {
        if (seq === this.catalogSeq) this.catalogBusy = false
      }
    },
    refreshSources(created = false) {
      if (!this.canManageSources || this._isDestroyed) return
      if (created) this.reset('dataSources')
      else this.load('dataSources')
      this.refreshCatalog()
    },
    sourceSaved() {
      const created = !this.current
      this.close()
      this.notify('白名单表已保存')
      this.refreshSources(created)
    },
    async toggleSource(row) {
      if (!this.canManageSources || this.savingSources[row.id]) return
      const previous = row.enabled
      this.$set(this.savingSources, row.id, true)
      row.enabled = !previous
      try {
        const payload = { enabled: row.enabled, business_version: row.business_version }
        // 启停也会触发后端重算软删列，避免原列消失时无提示地扩大查询范围。
        if (row.soft_delete_column) payload.soft_delete_column = row.soft_delete_column
        const { data } = await updateAiDataSource(row.id, payload)
        Object.assign(row, data.data)
        this.notify(row.enabled ? '数据源已启用' : '数据源已停用')
        this.refreshSources()
      } catch (err) {
        row.enabled = previous
        if (err.response?.status === 403) return this.loseAccess('dataSources')
        this.notify(errorText(err), true)
        if ([404, 409].includes(err.response?.status) || !err.response) this.refreshSources()
      } finally {
        this.$delete(this.savingSources, row.id)
      }
    },
    toolSaved(row, trial) {
      const unchanged = this.current === row
      this.close()
      if (!unchanged) {
        this.$delete(this.rowErrors, row.code)
        this.notify('工具配置已保存')
        this.load('tools')
      }
      if (trial) this.$nextTick(() => this.open('trial', row))
    },
    tokenSaved() {
      if (this.current) this.load('tokens')
      else this.reset('tokens')
    },
    connectorSaved(row, sync) {
      const creating = !this.current
      const picking = this.dialog === 'pick'
      const unchanged = this.current === row
      this.close()
      if (unchanged && sync) return this.sync(row)
      this.enabledConnectors = null
      this.$delete(this.syncErrors, row.id)
      this.notify(picking ? '已更新工具勾选' : sync ? '连接器已保存，正在同步工具…' : '连接器已保存')
      if (creating) this.reset('connectors')
      else this.load('connectors')
      if (!creating) this.load('tools')
      if (sync) this.sync(row)
    },
    async sync(row) {
      if (this.syncing[row.id]) return
      this.$set(this.syncing, row.id, true)
      this.$delete(this.syncErrors, row.id)
      try {
        const { data } = await syncAiConnector(row.id)
        const result = data.data
        const ok = result.last_check_ok === true
        const message = result.last_check_message || (ok ? '同步成功' : '同步失败')
        Object.assign(row, result)
        this.notify(message, !ok)
        if (ok) this.load('tools')
        await this.load('connectors')
      } catch (err) {
        const reason = errorText(err)
        this.$set(this.syncErrors, row.id, reason)
        this.notify(reason, true)
        if (err.response?.status === 403) this.loseAccess('connectors')
        else await this.load('connectors')
      } finally {
        this.$delete(this.syncing, row.id)
      }
    },
    async confirm() {
      if (this.confirming || this.confirmError || !this.current) return
      const { id, business_version } = this.current
      const key = this.confirmTab
      if (key === 'dataSources' && !this.canManageSources) return
      this.confirming = true
      this.confirmError = ''
      try {
        await sections[key].remove(id, business_version)
        this.close()
        this.notify(sections[key].action + '成功')
        if (key === 'connectors') {
          this.load('tools')
          this.connectorCount = null
          this.enabledConnectors = null
        }
        if (key === 'dataSources') this.refreshSources()
        else this.load(key)
      } catch (err) {
        this.confirmError = errorText(err)
        if (err.response?.status === 403) this.loseAccess(key)
        else if (key === 'dataSources') this.refreshSources()
        else this.load(key)
      } finally {
        this.confirming = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.mcp-page {
  background: var(--bg);
  color: var(--text);
  line-height: 1.6;
  min-height: calc(100vh - 90px);
  padding: 18px 22px 28px;
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

/* Page Header */
.page-header {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 10px;
  padding: 16px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  flex-wrap: wrap;
}

.page-header h1 {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--text);
}

/* KPI Strip */
.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.kpi-card {
  position: relative;
  overflow: hidden;
  text-align: left;
  font: inherit;
  background: #fff;
  transition: var(--mcp-control);
  border: 1px solid var(--border);
  border-radius: 10px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.kpi-card::before {
  content: "";
  position: absolute;
  inset: 0 10% auto;
  height: 2px;
  background: linear-gradient(90deg, transparent, var(--green), transparent);
  opacity: 0;
  transform: scaleX(.55);
  transition: opacity .18s, transform .24s var(--mcp-ease);
}

.kpi-card:enabled:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(0, 105, 55, .09);
  border-color: #addfc4;
}

.kpi-card:enabled:active {
  transform: scale(.985);
  transition-duration: .08s;
}

.kpi-card.accent::before {
  opacity: 1;
  transform: scaleX(1);
}

.kpi-label {
  font-size: 12px;
  color: var(--text-sub);
}

.kpi-value {
  font-size: 22px;
  font-weight: 700;
  color: var(--text);
  font-variant-numeric: tabular-nums;
}

.kpi-sub {
  font-size: 11px;
  color: var(--text-sub);
}

.kpi-card.accent {
  border-color: #a6dfbf;
  background-color: #f8fefb;
  box-shadow: 0 2px 6px rgba(0, 139, 75, .06);
}

.kpi-card.accent .kpi-value {
  color: var(--green);
}

/* Tabs & Card */
.panel-card {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 10px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.tab-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  padding: 0 20px;
  border-bottom: 1px solid var(--border);
  background: #fafdfb;
}

.tabs {
  position: relative;
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
}

.tab-ink {
  position: absolute;
  left: 0;
  bottom: 0;
  width: 100px;
  height: 2.5px;
  border-radius: 2px;
  background: #008b4b;
  transform-origin: left center;
  transition: transform .26s cubic-bezier(.22, 1, .36, 1);
  pointer-events: none;
}

.tab-btn {
  padding: 14px 16px;
  border: 0;
  white-space: nowrap;
  background: transparent;
  color: var(--text-sub);
  font: inherit;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 7px;
}

.tab-btn:hover,
.tab-btn.active {
  color: var(--green);
}

.tab-count {
  transition: background-color .16s;
  font-size: 11px;
  font-weight: 600;
  padding: 0 7px;
  border-radius: 10px;
  background: #e9f2ec;
  color: var(--green-text);
  line-height: 18px;
}

.tab-btn.active .tab-count {
  background: var(--green);
  color: #fff;
}

.endpoint-pill {
  display: inline-flex;
  margin: 8px 0;
  transition: var(--mcp-control);
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border: 1px solid var(--green-border);
  border-radius: 16px;
  background: var(--green-soft);
  color: var(--green-text);
  font-size: 11px;
  font-family: Consolas, monospace;
}

.endpoint-pill:hover {
  border-color: var(--green);
}

.endpoint-pill:active {
  transform: scale(.97);
}

.endpoint-pill.copied {
  color: #fff;
  background-color: var(--green);
  border-color: var(--green);
  box-shadow: 0 0 0 3px rgba(0, 139, 75, .09);
}

/* 两种反馈占据同一格，复制成功时不把页签挤到下一行。 */
.copy-state {
  display: grid;
  place-items: center;
  white-space: nowrap;
}

.copy-state > * {
  grid-area: 1 / 1;
  transition: opacity .14s, transform .18s var(--mcp-ease);
}

.copy-state i {
  font-size: 13px;
}

.endpoint-pill:not(.copied) .copy-state span,
.endpoint-pill.copied .copy-state i {
  opacity: 0;
  transform: scale(.85);
}

.pane-fade-enter-active {
  transition: opacity .18s, transform .18s var(--mcp-ease);
}

.pane-fade-leave-active {
  pointer-events: none;
  transition: opacity .1s;
}

.pane-fade-enter {
  transform: translateY(6px);
}

.pane-fade-enter,
.pane-fade-leave-to {
  opacity: 0;
}

.tab-pane {
  padding: 16px 20px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}

/* Filter Toolbar */
.filters {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.filter-left {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  flex: 1;
  min-width: 0;
}

.builtins {
  color: var(--text-sub);
  font-size: 12px;
}

.builtins .badge {
  padding: 3px 10px;
  font-size: 12px;
  font-weight: 500;
}

.search-input {
  width: 250px;
  max-width: 100%;
}

.empty, .empty-cell {
  padding: 48px 14px;
  color: var(--text-sub);
  text-align: center;
}

.empty {
  align-items: center;
  gap: 14px;
}

summary {
  color: var(--green-text);
  cursor: pointer;
}

/* Table */
.table-wrap {
  width: 100%;
  overflow-x: auto;
  border: 1px solid var(--border);
  border-radius: 8px;
}

table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  font-size: 12px;
}

th, td {
  padding: 11px 12px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
  vertical-align: middle;
}

th {
  background: #f8faf9;
  color: #475569;
  font-weight: 600;
  white-space: nowrap;
}

tbody tr:last-child td {
  border-bottom: 0;
}

.skeleton-row {
  position: relative;
  display: grid;
  grid-template-columns: 1.3fr .6fr 2fr 1fr .7fr;
  gap: 5%;
  align-items: center;
  min-height: 38px;
  overflow: hidden;
}

.skeleton-row span {
  height: 11px;
  border-radius: 6px;
  background: #eaf1ed;
}

.skeleton-row::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(100deg, transparent 24%, rgba(255, 255, 255, .8) 50%, transparent 76%);
  animation: mcp-shimmer 1.45s ease-in-out infinite;
}

@keyframes mcp-shimmer {
  from { transform: translateX(-100%); }
  to { transform: translateX(100%); }
}

tbody:not(.placeholder-rows) tr {
  transition: background-color .16s;
}

tbody:not(.placeholder-rows) tr:hover {
  background-color: #f3fbf6;
}

tbody:not(.placeholder-rows) td:first-child {
  position: relative;
}

tbody:not(.placeholder-rows) td:first-child::after {
  content: "";
  position: absolute;
  inset: 15% auto 15% 0;
  width: 3px;
  border-radius: 0 3px 3px 0;
  background: var(--green);
  opacity: 0;
  transform: translateX(-3px) scaleY(.7);
  transition: opacity .16s, transform .18s var(--mcp-ease);
}

tbody:not(.placeholder-rows) tr:hover td:first-child::after {
  opacity: 1;
  transform: translateX(0) scaleY(1);
}

.action-row {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 2px;
  margin-inline: -4px;
  white-space: nowrap;
}

.action-row .link-btn {
  flex: none;
  padding: 3px 6px;
}

.table-tools th:first-child {
  width: max(242px, 21%);
}

.table-tools .builtin-code {
  white-space: nowrap;
}

.table-tools .badge.dify {
  background: var(--green);
  color: #fff;
  border: 1px solid var(--green-hover);
}

.table-tools th:nth-child(2) {
  width: 110px;
}

.table-tools th:nth-child(4) {
  width: 16%;
}

.table-tools th:nth-child(5) {
  width: 88px;
}

.table-tools th:nth-child(6),
.table-dataSources th:nth-child(6) {
  width: 64px;
}

.table-tools th:last-child {
  width: 180px;
}

.table-dataSources th:first-child {
  width: 22%;
}

.table-dataSources th:nth-child(3) {
  width: 94px;
}

.table-dataSources th:last-child {
  width: 106px;
}

.table-tokens th:first-child {
  width: 19%;
}

.table-tokens th:nth-child(2) {
  width: 108px;
}

.table-tokens th:nth-child(4) {
  width: 15%;
}

.table-tokens th:nth-child(5) {
  width: 17%;
}

.table-tokens th:nth-child(6), .table-connectors th:nth-child(5) {
  width: 85px;
}

.table-tokens th:last-child {
  width: 176px;
}

.table-connectors th:nth-child(2) {
  width: 19%;
}

.table-connectors th:nth-child(3) {
  width: 110px;
}

.table-connectors th:last-child {
  width: 246px;
}

.dialog-foot .error-text {
  flex: 1 1 180px;
  text-align: left;
}

.toast {
  display: flex;
  align-items: center;
  gap: 8px;
  position: fixed;
  top: 20px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 99999;
  background: #fff;
  border: 1px solid var(--green-border);
  color: var(--green-text);
  padding: 9px 18px;
  border-radius: 24px;
  box-shadow: 0 8px 28px rgba(0, 80, 40, 0.16);
  font-size: 12px;
  font-weight: 600;
  pointer-events: none;
  max-width: calc(100% - 32px);
}

.toast i {
  color: var(--green);
  flex: none;
  font-size: 17px;
}

.toast.failed i {
  color: inherit;
}

.toast.failed {
  color: var(--danger);
  border-color: var(--danger-border);
}

.toast-enter-active {
  transition: opacity .16s, transform .26s cubic-bezier(.34, 1.45, .64, 1);
}

.toast-leave-active {
  transition: opacity .16s, transform .16s ease-in;
}

.toast-enter {
  opacity: 0;
  transform: translate(-50%, 10px) scale(.96);
}

.toast-leave-to {
  opacity: 0;
  transform: translate(-50%, -6px) scale(.97);
}

@media (prefers-reduced-motion: reduce) {
  .kpi-card:enabled:hover,
  .kpi-card:enabled:active,
  .endpoint-pill:active {
    transform: none;
  }

  .skeleton-row::after {
    display: none;
  }
}

@media (max-width: 1439px) {
  .mcp-page {
    padding: 16px;
  }
  .tab-pane {
    padding: 14px;
  }
  .filter-left .segmented button {
    padding-inline: 8px;
  }
  .search-input {
    width: 215px;
  }
  th,
  td {
    padding: 10px 8px;
  }
  .tab-btn {
    padding-inline: 10px;
  }
}

@media (max-width: 1180px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .tab-bar {
    gap: 0;
    padding: 0 12px;
  }
  .tabs {
    gap: 0;
  }
  .tab-btn {
    padding: 11px 7px;
    font-size: 12px;
  }
  .filters {
    align-items: flex-start;
  }
  .filter-left {
    flex-basis: 420px;
  }
  .tool-filters .source-filter {
    order: 1;
    max-width: 100%;
  }
  table,
  tbody {
    display: block;
  }
  thead {
    display: none;
  }
  tbody tr {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    padding: 12px;
    gap: 10px 14px;
    align-items: center;
  }
  tbody tr + tr {
    border-top: 1px solid var(--border);
  }
  td {
    display: block;
    padding: 0;
    border: none;
  }
  td:first-child {
    grid-column: span 2;
  }
  tbody:not(.placeholder-rows) td:first-child::after {
    left: -12px;
  }
  td[data-label]::before {
    content: attr(data-label);
    display: inline-block;
    color: var(--text-sub);
    margin-right: 8px;
  }
  .table-tools td:nth-child(3),
  .table-tokens td:nth-child(3),
  .table-connectors td:nth-child(4),
  td:last-child {
    grid-column: 1 / -1;
  }
  .action-row {
    justify-content: flex-end;
  }
  .table-dataSources td:nth-child(4) details {
    display: inline;
  }
}

@media (max-width: 780px) {
  .mcp-page {
    padding: 12px;
  }
  .page-header {
    padding: 14px;
  }
  .kpi-grid,
  tbody tr {
    grid-template-columns: minmax(0, 1fr);
  }
  td:first-child {
    grid-column: auto;
  }
  .table-tools .builtin-code {
    white-space: normal;
  }
  td.empty-cell {
    grid-column: 1 / -1;
  }
  .action-row {
    gap: 6px;
    flex-wrap: wrap;
  }
}
</style>
