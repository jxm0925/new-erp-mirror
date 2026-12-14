<template>
  <el-dialog
    class="mcp-dialog" append-to-body top="0" :width="showConfig ? '780px' : '880px'"
    :visible="true" :title="title" :show-close="!saving && !issued"
    :close-on-click-modal="false" :close-on-press-escape="!saving && !issued" @close="close"
  >
    <template v-if="showConfig">
      <div v-if="issued" ref="notice" class="warn-box" role="alert">
        明文仅展示一次，关闭后不可查看
      </div>
      <div v-if="tokenStatus !== 'active'" class="warn-box" role="status">
        密钥{{ tokenStatus === 'revoked' ? '已吊销' : '已失效' }}，无法复制接入配置。
      </div>
      <div v-if="issued" class="secret-highlight">
        <span>{{ bearerToken() }}</span>
        <button class="btn btn-primary" :disabled="!canCopy.token" @click="copy('token')">复制密钥</button>
      </div>
      <div class="form-item">
        <label>MCP 端点 <span v-if="!channels.includes('mcp')">（未授权）</span></label>
        <div class="inline">
          <code class="config-url">{{ mcpEndpoint() }}</code>
          <button class="btn" :disabled="!canCopy.endpoint" @click="copy('endpoint')">复制端点</button>
        </div>
      </div>
      <div class="form-item">
        <div class="inline spread">
          <div class="segmented" aria-label="选择客户端">
            <button v-for="(name, key) in clients" :key="key" :class="{ active: client === key }"
                    :aria-pressed="client === key" :disabled="!canCopy.config" @click="client = key">{{ name }}</button>
          </div>
          <button class="btn" :disabled="!canCopy.config" @click="copy('config')">复制 {{ clients[client] }} 配置</button>
        </div>
        <pre v-if="canCopy.config" :key="client" class="code-box mcp-reveal">{{ clientConfig() }}</pre>
      </div>
      <div class="form-item">
        <label>OpenAPI Schema <span v-if="!channels.includes('openapi')">（未授权）</span></label>
        <div class="inline">
          <code class="config-url">{{ openApiUrl() }}</code>
          <button class="btn" :disabled="!canCopy.schema" @click="copy('schema')">复制地址</button>
        </div>
        <div class="inline">
          <code class="config-url">Authorization: Bearer {{ canCopy.header ? bearerToken() : '—' }}</code>
          <button class="btn" :disabled="!canCopy.header" @click="copy('header')">复制请求头</button>
        </div>
      </div>
    </template>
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
      <button v-if="showConfig" class="btn btn-primary" @click="close">{{ issued ? '我已保存，关闭' : '关闭' }}</button>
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
import { issueAiToken, updateAiToken, searchAiTokenEmployees, listAiTools } from '../../../api/erp/ai'
import { copyText, errorText } from './aiMcpUtils'
import AiMcpPager from './AiMcpPager.vue'

export default {
  name: 'AiTokenDialog',
  components: { AiMcpPager },
  props: {
    row: { type: Object, default: null },
    guide: Boolean,
    endpoint: { type: String, required: true }
  },
  data() {
    const row = this.row
    return {
      saving: false, issued: false, stale: false, error: '',
      levels: { L1: '仅 L1 一般', L2: 'L2 内部运营' },
      clients: { workbuddy: 'WorkBuddy', cursor: 'Cursor', gemini: 'Gemini' },
      client: 'workbuddy',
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
    canCopy() {
      const active = this.tokenStatus === 'active'
      const mcp = active && this.channels.includes('mcp')
      const openapi = active && this.channels.includes('openapi')
      return { token: this.issued && (mcp || openapi), endpoint: mcp, config: mcp, schema: openapi, header: openapi }
    },
    visibleTools() {
      return this.tools.slice((this.toolPage - 1) * 10, this.toolPage * 10)
    },
    removedCodes() {
      return (this.row?.allowed_tools || []).filter(c => !this.selected.includes(c))
    }
  },
  mounted() {
    window.addEventListener('pagehide', this.discard)
    if (this.guide) return
    if (!this.row) this.loadEmployees(1)
    this.loadTools()
  },
  beforeDestroy() {
    window.removeEventListener('pagehide', this.discard)
    this.clearDialog()
  },
  methods: {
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
          // 明文与配置仅由当前弹窗持有，不进父组件、响应式列表、缓存或事件参数。
          const { plain_token, mcp_config, openapi_url, status, channels } = response.data.data
          if (!plain_token || !mcp_config || !openapi_url || !status || !Array.isArray(channels)) {
            this.error = '签发响应不完整，请关闭后核对列表并吊销本次密钥。'
            this.stale = true
            this.$emit('stale')
            return
          }
          this._credentials = { plain_token, mcp_config, openapi_url }
          this.tokenStatus = status
          this.channels = channels
          this.issued = true
          this.$emit('saved')
          this.$nextTick(() => this.$refs.notice?.scrollIntoView({ block: 'nearest' }))
        }
      } catch (e) {
        if (this._closed) return
        this.error = errorText(e)
        // 签发不是幂等操作，网络中断时服务端可能已写入，禁止原地重发。
        if (!this.row && (!e.response || e.response.status >= 500)) {
          this.error += ' 请关闭后核对列表。若已签发且未取得明文，请先吊销再重发。'
          this.stale = true
        } else if ([403, 404, 409].includes(e.response?.status)) {
          this.stale = true
        }
        if (this.stale) this.$emit('stale')
      } finally {
        this.saving = false
      }
    },
    bearerToken() {
      return this._credentials?.plain_token || '<你的密钥>'
    },
    mcpEndpoint() {
      return this._credentials?.mcp_config?.cursor?.mcpServers?.['jiantan-erp']?.url || this.endpoint
    },
    openApiUrl() {
      return this._credentials?.openapi_url || this.endpoint.replace(/\/mcp$/, '/openapi.json')
    },
    clientConfig() {
      if (this._credentials) return JSON.stringify(this._credentials.mcp_config[this.client], null, 2)
      const server = this.client === 'gemini' ? { httpUrl: this.endpoint } : { url: this.endpoint }
      if (this.client === 'workbuddy') server.type = 'streamableHttp'
      server.headers = { Authorization: 'Bearer <你的密钥>' }
      return JSON.stringify({ mcpServers: { 'jiantan-erp': server } }, null, 2)
    },
    async copy(kind) {
      if (!this.canCopy[kind] || this._closed) return
      this.error = ''
      const getText = {
        token: this.bearerToken, endpoint: this.mcpEndpoint, config: this.clientConfig,
        schema: this.openApiUrl, header: () => 'Authorization: Bearer ' + this.bearerToken()
      }
      try {
        await copyText(getText[kind]())
        this.$emit('toast', '已复制到剪贴板')
      } catch (e) {
        this.error = '复制失败，请选中内容后手动复制。'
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

.config-url, .employee-picker .input {
  flex: 1 1 180px;
}

.employee-list .type-card, .employee-trigger, .secret-highlight, .config-url, .warn-box {
  overflow-wrap: anywhere;
}

.code-box {
  margin: 0;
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
</style>
