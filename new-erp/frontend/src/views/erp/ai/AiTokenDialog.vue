<template>
  <el-dialog
    class="mcp-dialog" :class="{ 'connect-dialog': showConfig }" append-to-body top="0"
    :width="showConfig ? 'min(860px, calc(100vw - 32px))' : '880px'"
    :visible="true" :title="title" :show-close="!saving && !hasSecret"
    :close-on-click-modal="false" :close-on-press-escape="!saving && !hasSecret" @close="close"
  >
    <div v-if="showConfig" slot="title" class="inline connect-title">
      <strong>{{ title }}</strong>
      <span class="badge" :class="local ? 'amber' : 'green'">当前站点自动识别 · {{ local ? '本地/内网' : '线上公网' }}</span>
      <span class="badge slate">通道：{{ channelNames }}</span>
    </div>
    <div v-if="showConfig" class="connect-body">
      <div v-if="handoff" ref="notice" class="token-card token-info" role="status">
        <strong>已为员工「{{ handoff.name }}」{{ row ? '重新生成' : '创建' }}接入密钥（前缀 {{ handoff.prefix }}）</strong>
        <span>为保护密钥安全，明文仅限本人领取。请通知该员工在 AI 工作台右上角「我的密钥」中打开接入说明，点击「重新生成密钥」领取本人明文密钥与客户端配置。</span>
      </div>
      <template v-else-if="hasSecret">
        <div ref="notice" class="warn-box" role="alert">
          <i class="el-icon-warning-outline" aria-hidden="true"></i>
          密钥明文仅在本次展示，请妥善保存配置。关闭后如有需要，可在「接入说明」中重新生成。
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
          <strong>原密钥明文不可查看（前缀 {{ row.token_prefix }}）</strong>
          <span v-if="personalLocked">个人知识库密钥仅允许本人重新生成，不可代为重置。</span>
          <span v-else-if="selfService">点击「重新生成密钥」领取一次性明文和完整配置。旧密钥会立即失效，工具权限保留。</span>
          <span v-else>重新生成后旧密钥立即失效，原员工与工具权限保留。为他人操作时，仍需本人到「我的密钥」中重新生成并领取。</span>
        </div>
        <div v-if="!personalLocked && !stale && (!selfService || row.can_rotate)" class="inline rotate-actions">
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
          <strong>选择接入格式</strong>
          <small>所有配置均按当前访问域名实时生成，线上 / 线下自动匹配</small>
        </div>
        <div class="client-tabs" role="group" aria-label="选择接入格式">
          <div v-for="item in clients" :key="item.id" class="client-option">
            <button type="button" class="client-tab" :class="{ active: client === item.id }"
                    :aria-pressed="client === item.id" @click="client = item.id">
              <strong>{{ item.name }}</strong>
              <span>{{ item.sub }}</span>
            </button>
            <el-tooltip effect="dark" placement="top">
              <span slot="content" class="client-tip">{{ item.tip }}</span>
              <button type="button" class="client-help" :aria-label="item.name + ' 支持的客户端'" @click.stop>?</button>
            </el-tooltip>
          </div>
        </div>
        <div :key="client" class="guide-panel mcp-reveal">
          <div class="inline spread">
            <div class="inline">
              <strong>{{ guideClient.fields ? '接入参数' : guideClient.name }}</strong>
              <span class="badge green">{{ guideClient.badge }}</span>
            </div>
            <button v-if="guideAvailable && tokenStatus === 'active' && guideFields.length"
                    class="btn btn-primary" :disabled="!ready" @click="copy('connection')">复制地址和请求头</button>
          </div>
          <p class="guide-hint">{{ guideClient.hint }}</p>
          <div v-if="local && guideClient.cloud" class="warn-box" role="status">
            {{ guideClient.name }} 云端服务无法直接访问本地或内网地址。请在线上公网域名打开 ERP，再复制接入配置。
          </div>
          <div v-if="!guideAvailable" class="warn-box" role="status">
            {{ guideClient.channel === 'openapi' ? 'OpenAPI' : 'MCP' }} 通道未授权，{{ selfService ? '请申请含该通道的新密钥或联系管理员' : '请先在「改权限」中开通' }}。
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
            <div v-for="block in guideClient.blocks" :key="block.key" class="config-code">
              <div class="inline spread">
                <strong>{{ block.title }}</strong>
                <button class="btn btn-primary" :disabled="!ready" @click="copy(block.key)">复制 {{ fieldLabels[block.key] }}</button>
              </div>
              <pre class="code-box">{{ fieldValue(block.key) }}</pre>
            </div>
            <details v-if="client === 'mcp-direct'" class="bridge-details">
              <summary>Claude Desktop 本地桥接配置（mcp-remote JSON）</summary>
              <div class="config-code">
                <p class="guide-hint">请先安装可信的 mcp-remote，使用 HTTPS 或本机回环地址。将配置合并到 claude_desktop_config.json 后重启客户端。</p>
                <div class="inline spread">
                  <span>通过环境变量 JIANTAN_AUTH 传入请求头</span>
                  <button class="btn btn-primary" :disabled="!ready" @click="copy('bridge')">复制桥接 JSON</button>
                </div>
                <pre class="code-box">{{ fieldValue('bridge') }}</pre>
              </div>
            </details>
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
        {{ !hasSecret && ready ? '模板中的 <你的密钥> 需要由本人替换。' : '权限与角色隔离均由 ERP 实时校验' }}
      </span>
      <button v-if="showConfig" class="btn btn-primary" :disabled="saving" @click="close">{{ hasSecret ? '我已保存，' : '' }}{{ selfService ? '返回列表' : '关闭' }}</button>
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
import { issueAiToken, rotateAiToken, rotateMyAiToken, updateAiToken, searchAiTokenEmployees, listAiTools } from '../../../api/erp/ai'
import { clientMcpConfig, codexMcpCommand, codexMcpToml, copyText, employeeId, errorText, isLocalOrigin, resolveAiMcpEndpoint, resolveAiOpenApiUrl } from './aiMcpUtils'
import AiMcpPager from './AiMcpPager.vue'

const clients = [
  {
    id: 'mcp-json', name: '通用 MCP (JSON)', sub: 'JSON 配置直连', badge: 'Streamable HTTP MCP', channel: 'mcp',
    tip: '支持 WorkBuddy、Cursor、Claude Code、Windsurf、Cline、Trae、通义千问等主流支持远程 Streamable HTTP MCP JSON 的客户端。',
    hint: 'WorkBuddy / Cursor / Windsurf 等直接粘贴合并到 mcpServers 即可；Claude Code 粘贴到个人 .mcp.json 时将 type 改为 "http" 即可（切勿提交到代码库）。',
    blocks: [{ key: 'config', title: 'mcpServers · JSON' }]
  },
  {
    id: 'codex', name: 'Codex (TOML)', sub: 'CLI / config.toml', badge: 'Streamable HTTP MCP', channel: 'mcp',
    tip: '支持 OpenAI Codex CLI 与 Codex Desktop App（原生远程 MCP，使用 TOML 与环境变量鉴权，密钥明文不写入配置文件）。',
    hint: '先执行环境变量与 codex mcp add 命令（或将下方 TOML 合并到 ~/.codex/config.toml），重启 Codex 即可自动加载已授权的 ERP 工具。',
    blocks: [
      { key: 'command', title: '1. PowerShell 一键配置' },
      { key: 'toml', title: '2. 或写入 ~/.codex/config.toml（仍需执行第一行设置环境变量）' }
    ]
  },
  {
    id: 'mcp-direct', name: 'MCP 表单 / 桥接', sub: 'URL + Header / 桥接', badge: 'Streamable HTTP / mcp-remote', channel: 'mcp',
    tip: '支持 Cherry Studio、ChatGPT 远程 MCP、扣子（Coze）/ 百炼表单填写模式；下方也附带 Claude Desktop 本地 mcp-remote 桥接配置。',
    hint: '新增 Streamable HTTP 服务，填写 MCP URL 和 Authorization 请求头，保存并启用。',
    fields: ['mcp', 'header']
  },
  {
    id: 'openapi', name: 'OpenAPI 3.1', sub: 'Dify / 插件 / HTTP', badge: 'OpenAPI 3.1', channel: 'openapi', cloud: true,
    tip: '支持 Dify 自定义工具、ChatGPT Actions、扣子（Coze）插件、通义百炼及自研系统的标准 HTTP 调用。',
    hint: '使用下方请求头读取并导入 OpenAPI Schema。选择 Bearer 认证时，只需粘贴密钥值。',
    fields: ['openapi', 'header', 'token']
  }
]

export default {
  name: 'AiTokenDialog',
  components: { AiMcpPager },
  props: {
    row: { type: Object, default: null },
    guide: Boolean,
    selfService: Boolean,
    takeCredentials: Function
  },
  data() {
    const row = this.row
    const endpoint = resolveAiMcpEndpoint()
    return {
      saving: false, issued: false, handoff: null, stale: false, error: '',
      confirmRotate: false, masked: false, currentVersion: row?.business_version,
      endpoint, schema: resolveAiOpenApiUrl(), local: isLocalOrigin(endpoint),
      levels: { L1: '仅 L1 一般', L2: 'L2 内部运营' },
      clients, client: row && !row.channels.includes('mcp') ? 'openapi' : 'mcp-json',
      fieldLabels: {
        mcp: 'MCP URL', openapi: 'OpenAPI Schema', token: 'Bearer 密钥值', header: 'Authorization 请求头',
        config: 'JSON 配置', command: '命令', toml: 'TOML 配置', bridge: '桥接 JSON', connection: '地址和请求头'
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
    hasSecret() {
      return this.issued && !this.handoff
    },
    title() {
      if (this.showConfig) return (this.issued ? '接入配置 · ' : '接入说明 · ') + this.name
      return this.row ? '修改密钥权限' : '颁发新密钥'
    },
    ready() {
      return this.tokenStatus === 'active' && !this.stale && !this.saving
    },
    personalLocked() {
      return !this.selfService && this.row?.allowed_tools?.some(code => ['erp.personal.knowledge', 'erp.personal.memory_profile'].includes(code))
        && Number(this.row.user_legacy_id) !== employeeId()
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
    if (this.guide) {
      const data = this.selfService && this.takeCredentials?.()
      if (data) this.showCredentials(data, true)
      return
    }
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
    async loadTools(target = 10) {
      if (this.toolsLoading) return
      this.toolsLoading = true
      this.toolsError = ''
      try {
        // 编辑时必须找齐原授权，不能因第一页没有就撤掉它。
        const codes = new Set(this.tools.map(t => t.code))
        do {
          const params = { enabled: 1, allow_external_mcp: 1, per_page: 10, page: this.batches + 1 }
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
          this.toolTotal = this.tools.length + Math.max(0, total - this.batches * 10)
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
    showCredentials(data, initial = false) {
      const owner = this.row?.user_legacy_id || this.employee?.legacy_id
      // 代签/代轮换的响应只有元数据。绝不把缺失明文误判成失败，引导管理员重复签发。
      const handoff = !this.selfService && data?.owner_rotation_required === true
      const validSecret = /^jterp_pat_[0-9a-f]{40}$/.test(data?.plain_token) && data.mcp_config && data.openapi_url &&
        this._owner === employeeId() && Number(owner) === this._owner
      if (!(handoff ? data.token_prefix : validSecret) ||
          data.status !== 'active' || !Array.isArray(data.channels) || !data.channels.length ||
          Number(data.user_legacy_id) !== Number(owner) || !Number.isInteger(data.business_version) ||
          (this.row && (data.id !== this.row.id || data.business_version !== this.currentVersion + (initial ? 0 : 1)))) {
        this.markStale('未取得完整的密钥配置，操作可能已生效。请关闭后核对列表，再从「接入说明」重新生成。')
        return
      }
      // 只在当前弹窗保留一次明文，客户端配置按需生成，避免响应式数据、事件或计算属性缓存保存凭据。
      if (handoff) {
        this.handoff = { name: data.user_name_snapshot || this.employee?.name || '员工 ' + owner, prefix: data.token_prefix }
      } else {
        this._credentials = { plain_token: data.plain_token, templates: data.mcp_config }
      }
      this.currentVersion = data.business_version
      this.tokenStatus = data.status
      this.channels = data.channels
      if (!this.channels.includes('mcp')) this.client = 'openapi'
      this.issued = true
      this.masked = false
      if (!initial) this.$emit('saved')
      if (this.row && !initial) this.$emit('toast', '已重新生成新密钥，旧密钥已失效')
      this.$nextTick(() => this.$refs.notice?.scrollIntoView({ block: 'nearest' }))
    },
    async rotate() {
      if (!this.confirmRotate || this.issued || this.personalLocked || !this.ready || this._closed) return
      this.saving = true
      this.error = ''
      try {
        const rotate = this.selfService ? rotateMyAiToken : rotateAiToken
        const response = await rotate(this.row.id, this.currentVersion)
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
    fieldValue(field, forCopy = false) {
      switch (field) {
        case 'mcp': return this.endpoint
        case 'openapi': return this.schema
        case 'connection': return [this.fieldValue(this.guideClient.channel), this.fieldValue('header', forCopy)].join('\n')
        case 'config': return clientMcpConfig('workbuddy', this._credentials?.templates, this.bearerToken(forCopy))
        case 'bridge': return clientMcpConfig('claude-desktop', this._credentials?.templates, this.bearerToken(forCopy))
        case 'command': return codexMcpCommand(this.bearerToken(forCopy))
        case 'toml': return codexMcpToml()
        case 'header': return 'Authorization: Bearer ' + this.bearerToken(forCopy)
        case 'token': return this.bearerToken(forCopy)
      }
    },
    async copy(kind) {
      if (!this.ready || this._closed) return
      if (['mcp', 'openapi'].includes(kind) && !this.channels.includes(kind)) return
      if (['config', 'bridge', 'command', 'toml'].includes(kind) && !this.channels.includes('mcp')) return
      if (['connection', 'header'].includes(kind) && !this.guideAvailable) return
      this.error = ''
      const label = this.fieldLabels[kind]
      const template = !this.hasSecret && !['mcp', 'openapi', 'toml'].includes(kind)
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

.mcp-dialog {
  --green-hover: #00733d;
  --green-soft: #e8f5ee;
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
  --green-soft: #f3faf6;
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

.token-card .token-info {
  flex: 1 1 320px;
}

.token-info {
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

.token-info span, .guide-hint, .config-code {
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
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
}

.client-option {
  display: grid;
  position: relative;
  grid-template-columns: minmax(0, 1fr);
}

.client-tab {
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  gap: 2px;
  padding: 9px 29px 9px 13px;
  border-radius: 8px;
  border: 1px solid #d7e4dc;
  background: #fff;
  color: var(--text);
  font: inherit;
  font-size: 13px;
  transition: var(--mcp-control);
}

.client-tab span {
  color: var(--text-sub);
  font-size: 11.5px;
}

.client-tab:hover {
  color: var(--green-hover);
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

.client-help {
  position: absolute;
  top: 11px;
  right: 10px;
  display: grid;
  place-items: center;
  width: 16px;
  height: 16px;
  padding: 0;
  border: 1px solid #cbd5e1;
  border-radius: 50%;
  background: #fff;
  color: var(--text-sub);
  font: 600 11px/1 Arial, sans-serif;
  cursor: help;
  transition: var(--mcp-control);
}

.client-tab.active + .client-help,
.client-help:hover,
.client-help:focus-visible {
  border-color: var(--green);
  color: var(--green);
}

.client-tab:focus-visible,
.client-help:focus-visible,
.bridge-details summary:focus-visible {
  outline: 2px solid var(--green-hover);
  outline-offset: 2px;
}

.client-tip {
  display: block;
  max-width: min(320px, calc(100vw - 48px));
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.guide-panel {
  padding: 13px 14px;
  gap: 11px;
  border-radius: 9px;
  border: 1px solid #e1ebe5;
  background: #fcfefc;
  font-size: 13px;
}

.guide-hint {
  margin: 0;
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

.bridge-details {
  border-top: 1px solid var(--border);
  padding-top: 10px;
}

.bridge-details summary {
  color: var(--green);
  font-weight: 600;
  cursor: pointer;
}

.bridge-details summary:hover {
  color: var(--green-hover);
}

.bridge-details .config-code {
  margin-top: 8px;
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
  .client-tabs,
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

@media (max-width: 520px) {
  .client-tabs {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
