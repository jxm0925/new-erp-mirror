<template>
  <el-dialog
    class="mcp-dialog" :class="{ 'connect-dialog': showConfig }" append-to-body top="0"
    :width="showConfig ? 'min(860px, calc(100vw - 32px))' : '880px'"
    :visible="true" :title="title" :show-close="!saving && !issued"
    :close-on-click-modal="false" :close-on-press-escape="!saving && !issued" @close="close"
  >
    <div v-if="showConfig" slot="title" class="inline connect-title">
      <strong>{{ title }}</strong>
      <span class="badge" :class="local ? 'amber' : 'green'">当前站点自动识别 · {{ local ? '本地/内网' : '线上公网' }}</span>
      <span class="badge slate">通道：{{ channelNames }}</span>
    </div>
    <div v-if="showConfig" class="connect-body">
      <template v-if="issued">
        <div ref="notice" class="warn-box" role="alert">
          <i class="el-icon-warning-outline" aria-hidden="true"></i>
          密钥明文仅在本次展示一次，关闭弹窗后无法再次查看；如忘记可在「接入说明」中直接重新生成。
        </div>
        <div class="token-card inline spread">
          <div class="token-info">
            <strong>Bearer 接入密钥</strong>
            <code>{{ bearerToken() }}</code>
          </div>
          <div class="inline">
            <button class="btn" @click="masked = !masked">{{ masked ? '显示明文' : '隐藏明文' }}</button>
            <button class="btn btn-primary" :disabled="!ready" @click="copy('token')">复制密钥</button>
          </div>
        </div>
      </template>
      <div v-else-if="tokenStatus === 'active'" class="token-card existing inline spread">
        <div class="token-info">
          <strong>原密钥已加密隐藏（前缀：{{ row.token_prefix }}）</strong>
          <span v-if="personalLocked">个人知识库密钥仅允许本人重新生成，不可代为重置。</span>
          <span v-else>忘记密钥无需吊销重配——重新生成后旧密钥将立即失效，原员工与工具权限全部保留。</span>
        </div>
        <div v-if="!personalLocked && !stale" class="inline rotate-actions">
          <template v-if="confirmRotate">
            <button key="confirm" class="btn btn-primary" :disabled="saving" @click="rotate">
              {{ saving ? '正在重新生成…' : '确认重新生成（旧密钥将失效）' }}
            </button>
            <button class="btn" :disabled="saving" @click="confirmRotate = false">取消</button>
          </template>
          <button v-else key="rotate" class="btn btn-primary" @click="confirmRotate = true">重新生成密钥</button>
        </div>
      </div>
      <div v-else class="warn-box" role="status">
        密钥{{ tokenStatus === 'revoked' ? '已吊销，请重新签发' : '已过期，请先延长有效期或重新签发' }}。
      </div>

      <div class="endpoint-grid">
        <div v-for="item in endpoints" :key="item.id" class="endpoint-card">
          <div class="inline spread">
            <strong>{{ item.title }}</strong>
            <button class="btn" :disabled="!ready || !item.authorized" @click="copy(item.id)">复制地址</button>
          </div>
          <code>{{ item.authorized ? item.url : '未授权' }}</code>
        </div>
      </div>

      <section class="client-section">
        <div class="inline spread">
          <strong>选择你要接入的 AI 客户端</strong>
          <small>所有配置均按当前访问域名实时生成，线上 / 线下自动匹配</small>
        </div>
        <div class="client-tabs" role="group" aria-label="选择客户端">
          <button v-for="item in clients" :key="item.id" class="client-tab" :class="{ active: client === item.id }"
                  :aria-pressed="client === item.id" @click="client = item.id">
            <strong>{{ item.name }}</strong>
            <span>{{ item.sub }}</span>
          </button>
        </div>
        <div :key="client" class="guide-panel mcp-reveal">
          <div class="inline">
            <strong>{{ guideClient.name }} 接入方式</strong>
            <span class="badge green">{{ guideClient.badge }}</span>
          </div>
          <ol>
            <li v-for="step in guideClient.steps" :key="step">{{ step }}</li>
          </ol>
          <div v-if="local && guideClient.cloud" class="warn-box" role="status">
            {{ guideClient.name }} 云端服务无法直接访问本地或内网地址。请在线上公网域名打开 ERP，再复制接入配置。
          </div>
          <div v-if="!guideAvailable" class="warn-box" role="status">
            {{ guideClient.channel === 'openapi' ? 'OpenAPI' : 'MCP' }} 通道未授权，请先在「改权限」中开通。
          </div>
          <template v-else-if="tokenStatus === 'active'">
            <div v-if="guideFields.length" class="guide-fields">
              <div v-for="field in guideFields" :key="field" class="inline spread guide-row">
                <div>
                  <strong>{{ fieldLabels[field] }}</strong>
                  <code>{{ fieldValue(field) }}</code>
                </div>
                <button class="btn" :disabled="!ready" @click="copy(field)">复制</button>
              </div>
            </div>
            <div v-if="guideClient.json && channels.includes('mcp')" class="config-code">
              <div class="inline spread">
                <span>{{ guideClient.name }} MCP 配置（JSON）</span>
                <button class="btn btn-primary" :disabled="!ready" @click="copy('config')">复制 {{ guideClient.name }} 配置</button>
              </div>
              <pre class="code-box">{{ clientConfig() }}</pre>
            </div>
          </template>
        </div>
      </section>
    </div>
    <template v-else>
      <fieldset :disabled="saving" class="token-form">
        <div class="form-grid">
          <div class="form-item">
            <label for="mcp-token-name">密钥名称</label>
            <input id="mcp-token-name" v-model="name" class="input" maxlength="100" placeholder="如 张三 · Cursor">
          </div>
          <div class="form-item">
            <label>绑定员工</label>
            <input v-if="row" class="input" :value="row.user_name_snapshot + '（ID ' + row.user_legacy_id + '）'" disabled>
            <button v-else class="btn employee-trigger" :aria-expanded="picking" @click="picking = !picking">
              <span>{{ employee ? employee.name + '（' + employee.username + '）' : '请选择在职员工' }}</span>
              <span>{{ picking ? '收起' : '选择' }}</span>
            </button>
          </div>
          <div v-if="!row && picking" class="form-item full employee-picker mcp-reveal">
            <div class="inline">
              <input v-model="keyword" class="input" maxlength="160" placeholder="搜索员工姓名或登录名"
                     aria-label="搜索员工" @input="scheduleSearch" @keyup.enter="loadEmployees(1)">
              <button class="btn btn-primary" @click="loadEmployees(1)">搜索</button>
              <button class="btn" @click="keyword = ''; loadEmployees(1)">重置</button>
            </div>
            <div v-if="employeesLoading" class="sub-text">加载中…</div>
            <div v-else-if="employeeError" class="error-text" role="alert">{{ employeeError }}</div>
            <div v-else-if="employees.length" class="employee-list">
              <button v-for="item in employees" :key="item.legacy_id" class="type-card"
                      :class="{ selected: employee && employee.legacy_id === item.legacy_id }"
                      @click="employee = item; picking = false">
                <strong>{{ item.name }}</strong><span>{{ item.username }} · ID {{ item.legacy_id }}</span>
              </button>
            </div>
            <span v-else class="sub-text">未找到在职员工</span>
            <ai-mcp-pager v-if="!employeesLoading && !employeeError" :page="employeePage" :total="employeeTotal" @change="loadEmployees" />
          </div>
          <div class="form-item">
            <label>最高密级</label>
            <div class="segmented">
              <button v-for="(label, key) in levels" :key="key" :class="{ active: level === key }"
                      :aria-pressed="level === key" :disabled="toolsLoading" @click="setLevel(key)">{{ label }}</button>
            </div>
          </div>
          <div class="form-item">
            <label>开放通道</label>
            <div class="inline">
              <label class="check-item"><input v-model="channels" type="checkbox" value="mcp">MCP</label>
              <label class="check-item"><input v-model="channels" type="checkbox" value="openapi">OpenAPI</label>
            </div>
          </div>
          <div class="form-item">
            <label>有效期</label>
            <div class="segmented">
              <button v-if="row" :class="{ active: days === null }" :aria-pressed="days === null" @click="days = null">保持原期限</button>
              <button v-for="d in [30, 90, 180, 0]" :key="d" :class="{ active: days === d }"
                      :aria-pressed="days === d" @click="days = d">{{ d ? d + ' 天' : '长期有效' }}</button>
            </div>
            <small v-if="row">当前{{ row.expires_at ? new Date(row.expires_at).toLocaleString() + ' 到期' : '长期有效' }}</small>
          </div>
          <div class="form-item">
            <label for="mcp-rate">每分钟限流（次）</label>
            <input id="mcp-rate" v-model.number="rate" class="input" type="number" min="1" max="4294967295">
          </div>
          <div class="form-item full">
            <label for="mcp-ips">IP 白名单（留空不限）</label>
            <textarea id="mcp-ips" v-model="ips" rows="2" placeholder="IPv4、IPv6 或 IPv4 CIDR，换行或逗号分隔"></textarea>
          </div>
        </div>
        <div class="form-item">
          <div class="inline spread">
            <label>工具白名单 · 已选 {{ selected.length }} 项</label>
            <div class="inline">
              <button class="link-btn" :disabled="toolsLoading || !tools.length || !!toolsError" @click="selectAll">全选</button>
              <button class="link-btn" :disabled="toolsLoading || !selected.length" @click="selected = []">清空</button>
            </div>
          </div>
          <div v-if="toolsError" class="error-text" role="alert">
            {{ toolsError }} <button class="link-btn" @click="loadTools()">重试</button>
          </div>
          <span v-else-if="toolsLoading" class="sub-text">加载中…</span>
          <span v-else-if="!tools.length" class="sub-text">当前密级暂无可授权工具</span>
          <div v-if="removedCodes.length" class="warn-box">
            保存后移除授权 · {{ removedCodes.join('、') }}
          </div>
          <div class="check-grid">
            <label v-for="tool in visibleTools" :key="tool.code" class="check-item">
              <input v-model="selected" type="checkbox" :value="tool.code" :disabled="toolsLoading">
              <div><strong>{{ tool.name }}</strong><span>{{ tool.code }} · {{ tool.security_level }}</span></div>
            </label>
            <label class="check-item locked">
              <input type="checkbox" disabled>
              <strong>🔒 L3 成本禁止对外</strong>
            </label>
          </div>
          <ai-mcp-pager v-if="toolTotal > 10 && !toolsError" :disabled="toolsLoading" :page="toolPage" :total="toolTotal" @change="changeToolPage" />
        </div>
      </fieldset>
    </template>
    <div slot="footer" class="dialog-foot">
      <span v-if="error" class="error-text" role="alert">{{ error }}</span>
      <span v-else-if="showConfig" class="footer-hint">
        {{ guide && !issued && ready ? '请将配置中的 <你的密钥> 替换为自己的密钥。' : '权限与角色隔离均由 ERP 实时校验' }}
      </span>
      <button v-if="showConfig" class="btn btn-primary" :disabled="saving" @click="close">{{ issued ? '我已保存，关闭' : '关闭' }}</button>
      <template v-else>
        <button class="btn" :disabled="saving" @click="close">取消</button>
        <button class="btn btn-primary" :disabled="saving || stale || toolsLoading || !!toolsError" @click="save">
          {{ saving ? '提交中…' : row ? '保存权限' : '签发密钥' }}
        </button>
      </template>
    </div>
  </el-dialog>
</template>

<script>
import { issueAiToken, rotateAiToken, updateAiToken, searchAiTokenEmployees, listAiTools } from '../../../api/erp/ai'
import { copyText, employeeId, errorText, isLocalOrigin, resolveAiMcpEndpoint, resolveAiOpenApiUrl } from './aiMcpUtils'
import AiMcpPager from './AiMcpPager.vue'

const clients = [
  {
    id: 'workbuddy', name: 'WorkBuddy', sub: 'MCP 直连', badge: 'Streamable HTTP MCP', channel: 'mcp', json: true,
    steps: ['打开 WorkBuddy 的 MCP 设置，添加自定义 MCP 服务。', '粘贴下方 JSON，填入自己的密钥并保存，刷新工具列表。']
  },
  {
    id: 'chatgpt', name: 'ChatGPT', sub: 'OpenAPI / MCP', badge: 'GPT Actions / MCP', cloud: true,
    fields: ['openapi', 'token', 'mcp'],
    steps: [
      '在 GPT 的 Actions 中导入 OpenAPI Schema，或在支持 Bearer 的远程 MCP 连接器里填写 MCP URL。',
      '认证选择 API Key → Bearer，粘贴密钥值。读取 Schema 也需认证，若无法带密钥导入，请先带请求头获取文档再粘贴。'
    ]
  },
  {
    id: 'qwen', name: '通义千问', sub: '百炼 / MCP', badge: 'MCP / OpenAPI', cloud: true, json: true,
    fields: ['mcp', 'header', 'openapi'],
    steps: [
      '在百炼智能体的工具中添加自定义 MCP 服务，选择 Streamable HTTP，或通过插件导入 OpenAPI。',
      '填写地址和请求头，读取 Schema 时也要带上请求头。使用 MCP 时可直接粘贴 JSON。'
    ]
  },
  {
    id: 'doubao', name: '豆包/扣子', sub: 'Coze / MCP', badge: 'OpenAPI 插件 / MCP', cloud: true,
    fields: ['openapi', 'headerName', 'headerValue', 'mcp'],
    steps: [
      '在扣子资源库新建插件，选择通过 OpenAPI 导入，或添加远程 MCP 服务。',
      '填入已开通通道的地址，按下方名称和值设置 Header 鉴权。导入 Schema 时也要带上这个请求头。'
    ]
  },
  {
    id: 'cursor', name: 'Cursor/Claude', sub: 'MCP JSON', badge: 'Streamable HTTP MCP', channel: 'mcp', json: true,
    steps: ['打开 Cursor 或 Claude 中支持远程 HTTP 的 MCP 配置。', '将下方服务合并到 mcpServers，确认密钥后保存，刷新工具列表。']
  },
  {
    id: 'gemini', name: 'Gemini', sub: 'CLI MCP', badge: 'Streamable HTTP MCP', channel: 'mcp', json: true,
    steps: ['打开本机 ~/.gemini/settings.json，将下方服务合并到 mcpServers。', '确认密钥后保存，重启 Gemini CLI，查看 jiantan-erp 下的工具。']
  },
  {
    id: 'openapi', name: '通用/Dify', sub: 'OpenAPI 3.1', badge: '标准 OpenAPI / HTTP', channel: 'openapi',
    fields: ['openapi', 'header', 'mcp'],
    steps: ['在 Dify 或其他支持 OpenAPI 3.1 的平台新建自定义工具。', '用下方请求头获取并导入 Schema，调用工具时也要配置相同的 Bearer 鉴权。']
  }
]

export default {
  name: 'AiTokenDialog',
  components: { AiMcpPager },
  props: {
    row: { type: Object, default: null },
    guide: Boolean
  },
  data() {
    const row = this.row
    const endpoint = resolveAiMcpEndpoint()
    return {
      saving: false, issued: false, stale: false, error: '',
      confirmRotate: false, masked: false, currentVersion: row?.business_version,
      endpoint, schema: resolveAiOpenApiUrl(), local: isLocalOrigin(endpoint),
      levels: { L1: '仅 L1 一般', L2: 'L2 内部运营' },
      clients, client: row && !row.channels.includes('mcp') ? 'openapi' : 'workbuddy',
      fieldLabels: {
        mcp: 'MCP URL', openapi: 'OpenAPI Schema', token: 'Bearer 密钥值',
        header: 'Authorization 请求头', headerName: 'Header 名称', headerValue: 'Header 值'
      },
      name: row?.name || '', tokenStatus: row?.status || '', channels: row ? [...row.channels] : ['mcp', 'openapi'],
      level: row?.max_security_level || 'L1', rate: row?.rate_limit_per_min || 30,
      ips: (row?.ip_whitelist || []).join('\n'), days: row ? null : 90,
      employee: null, picking: !row, keyword: '', employees: [],
      employeesLoading: false, employeeError: '', employeePage: 1, employeeTotal: 0, searchId: 0,
      selected: [...(row?.allowed_tools || [])], tools: [],
      toolsLoading: false, toolsError: '', toolPage: 1, toolTotal: 0, batches: 0
    }
  },
  computed: {
    showConfig() {
      return this.guide || this.issued
    },
    title() {
      if (this.showConfig) return (this.issued ? '接入配置 · ' : '接入说明 · ') + this.name
      return this.row ? '修改密钥权限' : '颁发新密钥'
    },
    ready() {
      return this.tokenStatus === 'active' && !this.stale && !this.saving
    },
    personalLocked() {
      return this.row?.allowed_tools?.includes('erp.personal.knowledge') && Number(this.row.user_legacy_id) !== employeeId()
    },
    endpoints() {
      return [
        { id: 'mcp', title: 'MCP 端点（Streamable HTTP）', url: this.endpoint, authorized: this.channels.includes('mcp') },
        { id: 'openapi', title: 'OpenAPI Schema（插件 / Actions）', url: this.schema, authorized: this.channels.includes('openapi') }
      ]
    },
    channelNames() {
      return this.channels.map(c => c === 'mcp' ? 'MCP' : 'OpenAPI').join(' + ')
    },
    guideClient() {
      return clients.find(item => item.id === this.client)
    },
    guideAvailable() {
      return !this.guideClient.channel || this.channels.includes(this.guideClient.channel)
    },
    guideFields() {
      return (this.guideClient.fields || []).filter(key => !['mcp', 'openapi'].includes(key) || this.channels.includes(key))
    },
    visibleTools() {
      return this.tools.slice((this.toolPage - 1) * 10, this.toolPage * 10)
    },
    removedCodes() {
      return (this.row?.allowed_tools || []).filter(c => !this.selected.includes(c))
    }
  },
  mounted() {
    this._owner = employeeId()
    window.addEventListener('storage', this.sessionChanged)
    window.addEventListener('erp:session-cleared', this.discard)
    window.addEventListener('pagehide', this.discard)
    if (this.guide) return
    if (!this.row) this.loadEmployees(1)
    this.loadTools()
  },
  beforeDestroy() {
    window.removeEventListener('storage', this.sessionChanged)
    window.removeEventListener('erp:session-cleared', this.discard)
    window.removeEventListener('pagehide', this.discard)
    this.clearDialog()
  },
  methods: {
    sessionChanged(event) {
      if (!event.key || event.key === 'erp_token' || this._owner !== employeeId()) this.discard()
    },
    clearDialog() {
      this._closed = true
      this._credentials = null
      clearTimeout(this._searchTimer)
    },
    discard() {
      if (this._closed) return
      this.clearDialog()
      this.$emit('close')
    },
    close() {
      if (!this.saving) this.discard()
    },
    scheduleSearch() {
      this.searchId++
      this.employeesLoading = true
      clearTimeout(this._searchTimer)
      this._searchTimer = setTimeout(() => this.loadEmployees(1), 300)
    },
    async loadEmployees(page) {
      clearTimeout(this._searchTimer)
      const id = ++this.searchId
      this.employeesLoading = true
      this.employeeError = ''
      try {
        const response = await searchAiTokenEmployees({ page, per_page: 10, keyword: this.keyword.trim() })
        if (id !== this.searchId || this._closed) return
        const { items, total } = response.data.data
        this.employees = items
        this.employeePage = page
        this.employeeTotal = total
      } catch (e) {
        if (id === this.searchId) this.employeeError = errorText(e)
      } finally {
        if (id === this.searchId) this.employeesLoading = false
      }
    },
    setLevel(level) {
      if (this.level === level || this.toolsLoading) return
      if (level === 'L1' && !this.toolsError) {
        const safeCodes = new Set(this.tools.filter(t => t.security_level === 'L1').map(t => t.code))
        this.selected = this.selected.filter(c => safeCodes.has(c))
      }
      this.level = level
      this.toolPage = 1
      this.toolTotal = this.batches = 0
      this.tools = []
      this.loadTools()
    },
    async loadTools(target = 1) {
      if (this.toolsLoading) return
      this.toolsLoading = true
      this.toolsError = ''
      try {
        // 接口按 100 条分批，弹窗按 10 条展示。编辑时必须找齐原授权，不能因第一页没有就撤掉它。
        const codes = new Set(this.tools.map(t => t.code))
        do {
          const params = { enabled: 1, allow_external_mcp: 1, per_page: 100, page: this.batches + 1 }
          if (this.level === 'L1') params.security_level = 'L1'
          const response = await listAiTools(params)
          if (this._closed) return
          const { items, total } = response.data.data
          this.batches++
          for (const { code, name, source_type, enabled, allow_external_mcp, security_level } of items) {
            if (!enabled || !allow_external_mcp || source_type === 'mcp_remote' || codes.has(code)) continue
            if (security_level !== 'L1' && !(this.level === 'L2' && security_level === 'L2')) continue
            codes.add(code)
            this.tools.push({ code, name, security_level })
          }
          this.toolTotal = this.tools.length + Math.max(0, total - this.batches * 100)
        } while (this.tools.length < this.toolTotal && (this.tools.length < target || this.selected.some(c => !codes.has(c))))
        this.selected = this.selected.filter(c => codes.has(c))
      } catch (e) {
        this.toolsError = errorText(e)
      } finally {
        this.toolsLoading = false
      }
    },
    async changeToolPage(page) {
      if (this.toolsLoading) return
      if (page * 10 > this.tools.length && this.toolTotal > this.tools.length) await this.loadTools(page * 10)
      if (!this.toolsError) this.toolPage = Math.min(page, Math.max(1, Math.ceil(this.toolTotal / 10)))
    },
    async selectAll() {
      this.error = ''
      if (this.toolTotal > 500) {
        this.error = '工具总数超过 500 项，请分项勾选最多 500 个工具。'
        return
      }
      if (this.tools.length < this.toolTotal) await this.loadTools(this.toolTotal)
      if (!this.toolsError) this.selected = this.tools.map(t => t.code)
    },
    validate() {
      if (!this.name.trim()) return '请填写密钥名称。'
      if (!this.row && !this.employee) return '请选择一名在职员工。'
      if (!this.channels.length) return '至少开放一个协议通道。'
      if (!Number.isInteger(this.rate) || this.rate < 1 || this.rate > 4294967295) return '每分钟限流须为 1 至 4294967295 的整数。'
      if (!this.selected.length || this.selected.length > 500) return '请勾选 1 至 500 个允许查询的工具。'
      return ''
    },
    async save() {
      if (this.saving || this.stale || this.toolsLoading || this.toolsError || this.showConfig || this._closed) return
      this.error = this.validate()
      if (this.error) return
      const payload = {
        name: this.name.trim(), channels: this.channels, max_security_level: this.level,
        rate_limit_per_min: this.rate, allowed_tools: this.selected,
        ip_whitelist: [...new Set(this.ips.split(/[\n,，]/).map(s => s.trim()).filter(Boolean))]
      }
      // 编辑时未明确选择期限，不能借修改名称或通道延长原授权。
      if (this.days !== null) payload.expires_at = this.days ? new Date(Date.now() + this.days * 86400000).toISOString() : null
      if (this.row) {
        Object.keys(payload).forEach(key => {
          if (JSON.stringify(payload[key]) === JSON.stringify(this.row[key])) delete payload[key]
        })
        if (!Object.keys(payload).length) {
          this.error = '权限和配置尚未修改。'
          return
        }
      }
      this.saving = true
      try {
        if (this.row) {
          payload.business_version = this.row.business_version
          await updateAiToken(this.row.id, payload)
          if (this._closed) return
          this.$emit('saved')
          this.$emit('toast', '密钥权限已更新')
          this.discard()
        } else {
          payload.user_legacy_id = this.employee.legacy_id
          const response = await issueAiToken(payload)
          if (this._closed) return
          this.showCredentials(response.data?.data)
        }
      } catch (e) {
        if (this._closed) return
        this.error = errorText(e)
        // 签发不是幂等操作，网络中断时服务端可能已写入，禁止原地重发。
        if (!this.row && (!e.response || e.response.status >= 500)) {
          this.error += ' 请关闭后核对列表。若已签发且未取得明文，可在「接入说明」中重新生成。'
          this.stale = true
        } else if ([403, 404, 409].includes(e.response?.status)) {
          this.stale = true
        }
        if (this.stale) this.$emit('stale')
      } finally {
        this.saving = false
      }
    },
    markStale(message) {
      this.error = message
      this.stale = true
      this.$emit('stale')
    },
    showCredentials(data) {
      const owner = this.row?.user_legacy_id || this.employee?.legacy_id
      if (!/^jterp_pat_[0-9a-f]{40}$/.test(data?.plain_token) || !data.mcp_config || !data.openapi_url ||
          data.status !== 'active' || !Array.isArray(data.channels) || !data.channels.length ||
          Number(data.user_legacy_id) !== Number(owner) || !Number.isInteger(data.business_version) ||
          (this.row && (data.id !== this.row.id || data.business_version !== this.currentVersion + 1))) {
        this.markStale('未取得完整的密钥配置，操作可能已生效。请关闭后核对列表，再从「接入说明」重新生成。')
        return
      }
      // 只在当前弹窗保留一次明文，客户端配置按需生成，避免响应式数据、事件或计算属性缓存保存凭据。
      this._credentials = { plain_token: data.plain_token }
      this.currentVersion = data.business_version
      this.tokenStatus = data.status
      this.channels = data.channels
      if (!this.channels.includes('mcp')) this.client = 'openapi'
      this.issued = true
      this.masked = false
      this.$emit('saved')
      if (this.row) this.$emit('toast', '已重新生成新密钥，旧密钥已失效')
      this.$nextTick(() => this.$refs.notice?.scrollIntoView({ block: 'nearest' }))
    },
    async rotate() {
      if (!this.confirmRotate || this.issued || this.personalLocked || !this.ready || this._closed) return
      this.saving = true
      this.error = ''
      try {
        const response = await rotateAiToken(this.row.id, this.currentVersion)
        if (!this._closed) this.showCredentials(response.data?.data)
      } catch (e) {
        if (this._closed) return
        // 网络中断时旧密钥可能已经失效。强制回列表核对版本，不能用当前弹窗再次提交。
        const status = e.response?.status
        if (!status || status >= 500 || status === 408) {
          this.markStale('无法确认重新生成结果，旧密钥可能已失效。请关闭后刷新列表，核对密钥前缀再操作。')
        } else if ([403, 404, 409, 422].includes(status)) {
          this.markStale(errorText(e) + ' 请关闭后核对列表。')
        } else {
          this.error = errorText(e)
        }
      } finally {
        this.confirmRotate = false
        this.saving = false
      }
    },
    bearerToken(forCopy = false) {
      if (!this._credentials) return '<你的密钥>'
      return this.masked && !forCopy ? '••••••••••••••••' : this._credentials.plain_token
    },
    clientConfig(forCopy = false) {
      const server = this.client === 'gemini' ? { httpUrl: this.endpoint } : { url: this.endpoint }
      if (['workbuddy', 'qwen'].includes(this.client)) server.type = 'streamableHttp'
      server.headers = { Authorization: 'Bearer ' + this.bearerToken(forCopy) }
      return JSON.stringify({ mcpServers: { 'jiantan-erp': server } }, null, 2)
    },
    fieldValue(field, forCopy = false) {
      switch (field) {
        case 'mcp': return this.endpoint
        case 'openapi': return this.schema
        case 'config': return this.clientConfig(forCopy)
        case 'headerName': return 'Authorization'
        case 'headerValue': return 'Bearer ' + this.bearerToken(forCopy)
        case 'header': return 'Authorization: Bearer ' + this.bearerToken(forCopy)
        case 'token': return this.bearerToken(forCopy)
      }
    },
    async copy(kind) {
      if (!this.ready || this._closed) return
      if (['mcp', 'openapi'].includes(kind) && !this.channels.includes(kind)) return
      if (kind === 'config' && !this.channels.includes('mcp')) return
      this.error = ''
      const label = kind === 'config' ? this.guideClient.name + ' 配置' : this.fieldLabels[kind]
      const template = !this.issued && ['config', 'header', 'headerValue', 'token'].includes(kind)
      try {
        await copyText(this.fieldValue(kind, true))
        if (!this._closed) this.$emit('toast', template ? '已复制模板，请替换 <你的密钥>' : '已复制' + label)
      } catch (e) {
        if (!this._closed) this.error = '复制失败，请选中内容后手动复制。'
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.token-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  min-width: 0;
  padding: 0;
  margin: 0;
  border: 0;
}

.spread, .employee-trigger {
  justify-content: space-between;
}

.employee-trigger {
  white-space: normal;
}

.employee-trigger span:last-child {
  flex: none;
  color: var(--green);
}

.employee-picker {
  padding: 12px;
  border-radius: 8px;
  border: 1px solid var(--border);
  background: #fafdfb;
  gap: 10px;
}

.employee-list {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 6px;
}

.employee-list .type-card {
  padding: 6px 8px;
}

.employee-list .type-card strong {
  font-size: 12px;
}

.employee-picker .input {
  flex: 1 1 180px;
}

.mcp-dialog.connect-dialog {
  padding-inline: 16px;
}

.connect-title {
  font-size: 16px;
}

.connect-title .badge, .guide-panel .badge {
  padding: 2px 9px;
  font-size: 12px;
  white-space: normal;
}

.connect-body,
.client-section,
.guide-panel,
.guide-fields,
.config-code,
.token-info {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
}

.connect-body {
  --green-soft: #eef8f2;
  --green-border: #bfe3cd;
  --border: #dfe8e2;
  --amber-bg: #fff9eb;
  --amber-border: #f3d9a4;
  --amber-text: #925408;
  line-height: 1.5;
}

.connect-body .btn {
  padding: 5px 10px;
  border-radius: 7px;
  white-space: normal;
}

.token-card {
  gap: 10px;
  padding: 12px 14px;
  background: var(--green-soft);
  border: 1px solid var(--green-border);
  border-radius: 10px;
  color: #065f36;
  font-size: 12px;
}

.token-info {
  flex: 1 1 320px;
  gap: 3px;
}

.token-info code {
  font: 700 13.5px/1.5 Consolas, Monaco, monospace;
  color: #054729;
}

.token-card.existing {
  background: #f7faf8;
  border-color: #d5e4da;
  color: var(--text);
}

.token-info span, .guide-panel ol, .config-code {
  color: #475569;
}

.rotate-actions {
  justify-content: flex-end;
  margin-left: auto;
}

.endpoint-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.endpoint-card {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 11px 13px;
  border: 1px solid var(--border);
  border-radius: 9px;
  background: #f7faf8;
  font-size: 12.5px;
}

.endpoint-card code, .guide-row {
  padding: 6px 8px;
  background: #fff;
  border: 1px solid #e2eae5;
  border-radius: 6px;
}

.endpoint-card code, .guide-row code {
  display: block;
  font: 12px/1.5 Consolas, Monaco, monospace;
  color: var(--text);
}

.client-section {
  gap: 12px;
  padding: 14px;
  border: 1px solid var(--border);
  border-radius: 10px;
  font-size: 14px;
}

.client-section small, .footer-hint {
  font-size: 12px;
  color: var(--text-sub);
}

.footer-hint {
  flex: 1 1 180px;
  text-align: left;
}

.client-tabs {
  display: flex;
  flex-wrap: nowrap;
  gap: 6px;
  overflow-x: auto;
  padding-bottom: 2px;
  scrollbar-width: thin;
}

.client-tab {
  flex: 1 0 auto;
  white-space: nowrap;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  gap: 2px;
  padding: 7px 10px;
  border-radius: 8px;
  border: 1px solid #d7e4dc;
  background: #fff;
  color: var(--text);
  font: inherit;
  font-size: 12.5px;
  transition: var(--mcp-control);
}

.client-tab span {
  color: var(--text-sub);
  font-size: 11px;
}

.client-tab:hover {
  background: var(--green-soft);
  border-color: var(--green);
}

.client-tab.active {
  color: #fff;
  background: var(--green);
  border-color: var(--green);
  box-shadow: 0 3px 10px rgba(0,139,75,.22);
}

.client-tab.active span {
  color: #d6f5e5;
}

.guide-panel {
  padding: 13px 14px;
  gap: 11px;
  border-radius: 9px;
  border: 1px solid #e1ebe5;
  background: #fcfefc;
  font-size: 13px;
}

.guide-panel ol {
  display: grid;
  gap: 4px;
  margin: 0;
  padding-left: 18px;
  font-size: 12.5px;
}

.guide-fields, .config-code {
  gap: 7px;
  font-size: 12px;
}

.guide-row > div {
  flex: 1 1 260px;
}

.guide-row strong {
  color: var(--text-sub);
  font-size: 11.5px;
}

.code-box {
  max-height: 220px;
  overflow: auto;
  background: #0f1c18;
  color: #e6f4ec;
  font-size: 12.5px;
  line-height: 1.55;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.dialog-foot .error-text {
  flex: 1 1 180px;
  text-align: left;
}

@media (max-width: 780px) {
  .employee-list {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 720px) {
  .endpoint-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .client-section, .guide-panel {
    padding: 10px;
  }

  .guide-row > div {
    flex-basis: 120px;
  }
}
</style>
