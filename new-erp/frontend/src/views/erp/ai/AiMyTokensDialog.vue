<template>
  <AiTokenDialog v-if="visible && guide" :row="guide" guide self-service :take-credentials="takeCredentials"
    @saved="$emit('updated')" @stale="$emit('updated')" @toast="notify" @close="backToList" />
  <el-dialog v-else-if="visible" class="mcp-dialog my-tokens" append-to-body top="0" :visible="visible"
    width="min(920px, 94vw)" :title="form ? '申请新密钥' : '我的密钥'"
    :show-close="!saving" :close-on-click-modal="false" :close-on-press-escape="!saving" @close="close">
    <section v-if="policy" class="policy inline" aria-label="当前账号的自助签发策略">
      <strong><i class="el-icon-key"></i> {{ policy.enabled ? '可自助申请业务密钥' : '仅限个人工具' }}</strong>
      <span>最高 <b>{{ maxLevel }}</b></span>
      <span>{{ channelNames(channelOptions) }}</span>
      <span>有效密钥 <b :class="{ amber: atLimit }">{{ activeCount }} / {{ policy.max_active_tokens }}</b></span>
      <span>默认{{ policy.default_expires_days ? ' ' + policy.default_expires_days + ' 天' : '长期有效' }}</span>
    </section>
    <div v-if="atLimit" class="warn-box" role="status">有效密钥数已达上限，请先吊销不再使用的密钥。</div>
    <template v-if="!form">
      <div class="inline filters">
        <div class="inline search">
          <input v-model.trim="keyword" class="input" type="search" :disabled="saving" maxlength="160" placeholder="搜索密钥名称或前缀"
            aria-label="搜索密钥名称或前缀" @keyup.enter="load(1)">
          <button class="btn" aria-label="搜索" :disabled="saving" @click="load(1)"><i class="el-icon-search"></i>搜索</button>
        </div>
        <div class="segmented" role="group" aria-label="密钥状态">
          <button v-for="(label, key) in statuses" :key="key" :disabled="saving" :class="{ active: filter === key }"
            :aria-pressed="filter === key" @click="filter = key; load(1)">{{ label }}</button>
        </div>
        <button class="btn btn-primary" :disabled="saving || loading || !policy || atLimit || !!loadError" @click="begin">
          <i class="el-icon-plus"></i>申请新密钥
        </button>
      </div>
      <div v-if="loading" class="empty">正在读取密钥…</div>
      <div v-else-if="loadError" class="empty" role="alert">
        {{ loadError }} <button class="link-btn" @click="load(page)">重新加载</button>
      </div>
      <div v-else-if="!rows.length" class="empty">
        <i class="el-icon-key"></i>
        {{ filter || keyword ? '没有符合当前条件的密钥' : '暂无接入密钥，可申请新密钥连接工作客户端。' }}
      </div>
      <div v-else class="token-list">
        <article v-for="row in rows" :key="row.id" class="token-row">
          <div class="token-name">
            <div class="inline">
              <strong>{{ row.name }}</strong>
              <span class="badge" :class="{ active: 'green', revoked: 'slate', expired: 'amber' }[row.status]">
                {{ statuses[row.status] }}
              </span>
              <span class="badge slate">{{ row.is_self_issued ? '本人申请' : '管理员代签' }}</span>
            </div>
            <code>{{ row.token_prefix }}…</code>
            <small v-if="canCollect(row)">可重新生成并领取本人密钥</small>
          </div>
          <div class="scope">
            <b>{{ channelNames(row.channels) }} · {{ row.max_security_level }}</b>
            <span>生效工具 {{ row.effective_tool_count }} / {{ row.allowed_tools.length }}</span>
            <small v-if="row.status === 'active' && row.effective_tool_count < row.allowed_tools.length">
              当前权限下部分工具已不可用
            </small>
          </div>
          <div class="dates">
            <span>到期　{{ dateText(row.expires_at, '长期有效') }}</span>
            <span>最近使用 {{ dateText(row.last_used_at, '暂无') }}</span>
          </div>
          <div class="inline actions">
            <button class="link-btn" :disabled="saving" @click="openGuide(row)">
              <i class="el-icon-connection"></i> {{ canCollect(row) ? '领取新密钥' : '接入说明' }}
            </button>
            <button v-if="row.can_revoke" class="link-btn danger" :disabled="saving" @click="confirmId = row.id">吊销</button>
          </div>
          <div v-if="confirmId === row.id" class="inline warn-box confirm" role="alert">
            <span>吊销后，使用这把密钥的所有客户端将立即失去访问权限。</span>
            <button class="btn" :disabled="saving" @click="confirmId = null">取消</button>
            <button class="btn btn-danger-outline" :disabled="saving" @click="revoke(row)">{{ saving ? '吊销中…' : '确认吊销' }}</button>
          </div>
        </article>
      </div>
      <AiMcpPager v-if="!loading && !loadError && total" :page="page" :total="total" :disabled="saving" @change="load" />
    </template>
    <fieldset v-else class="application mcp-reveal" :disabled="saving">
      <div v-if="!policy.enabled" class="warn-box">
        当前角色暂未开放业务工具自助签发。可单独勾选已开放的个人工具，申请 L1 级 MCP 密钥。
      </div>
      <div class="form-grid">
        <div class="form-item">
          <label for="my-token-name">密钥名称</label>
          <input id="my-token-name" v-model="form.name" class="input" maxlength="100">
        </div>
        <div class="inline channel-fields">
          <div class="form-item">
            <label>接入通道</label>
            <div class="segmented">
              <button v-for="key in channelOptions" :key="key" :class="{ active: form.channels.includes(key) }"
                :aria-pressed="form.channels.includes(key)" :disabled="loading || channelOptions.length === 1"
                @click="toggleChannel(key)">{{ channelNames([key]) }}</button>
            </div>
          </div>
          <div class="form-item">
            <label>最高安全等级</label>
            <div class="segmented">
              <button v-for="key in maxLevel === 'L2' ? ['L1', 'L2'] : ['L1']" :key="key"
                :class="{ active: form.level === key }" :aria-pressed="form.level === key" :disabled="loading || maxLevel === 'L1'"
                @click="setLevel(key)">{{ key }}</button>
            </div>
          </div>
        </div>
        <div class="form-item">
          <label for="my-token-rate">每分钟限流（最多 {{ maxRate }} 次）</label>
          <input id="my-token-rate" v-model.number="form.rate" type="number" class="input" min="1" :max="maxRate">
        </div>
        <div class="form-item">
          <label for="my-token-days">有效期（天，{{ policy.default_expires_days ? '最多 ' + policy.default_expires_days + ' 天' : '留空长期有效' }}）</label>
          <input id="my-token-days" v-model.number="form.days" type="number" class="input" min="1" :max="policy.default_expires_days">
        </div>
      </div>
      <div v-if="policy.enabled" class="type-cards">
        <button v-for="(label, mode) in modes" :key="mode" class="type-card" :class="{ selected: form.mode === mode }"
          :aria-pressed="form.mode === mode" @click="form.mode = mode">
          <strong>{{ label }}</strong>
          <span>{{ mode === 'role_default' ? '签发时绑定当前清单，新工具需重新申请' : '仅授予勾选的工具，可随时缩小本次范围' }}</span>
        </button>
      </div>
      <div v-if="loading" class="empty">正在读取可用工具…</div>
      <div v-else-if="loadError" class="warn-box" role="alert">
        {{ loadError }} <button class="link-btn" @click="load(page)">重试</button>
      </div>
      <template v-else>
        <div v-if="personal.length" class="form-item">
          <strong>个人工具 · 需本人勾选</strong>
          <div class="check-grid">
            <label v-for="tool in personal" :key="tool.code" class="check-item">
              <input v-model="form.personal" type="checkbox" :value="tool.code">
              <div><strong>{{ tool.name }}</strong><span>{{ tool.description }}</span></div>
            </label>
          </div>
        </div>
        <span v-if="canChooseMemory && (form.channels.length !== 1 || form.channels[0] !== 'mcp')" class="sub-text">
          如需使用个人记忆，请只选 MCP 通道。
        </span>
        <section v-if="business.length" class="form-item">
          <div class="inline tool-head">
            <strong>业务工具 · {{ auto ? '自动绑定' : '已选' }} {{ chosenBusiness.length }} / {{ business.length }}</strong>
            <template v-if="!auto">
              <button class="link-btn" @click="form.tools = business.map(t => t.code)">全选</button>
              <button class="link-btn" @click="form.tools = []">清空</button>
            </template>
          </div>
          <div v-for="(tools, moduleName) in groups" :key="moduleName" class="tools">
            <b>{{ moduleName }}</b>
            <div class="tool-grid">
              <label v-for="tool in tools" :key="tool.code" class="tool" :title="tool.description">
                <i v-if="auto" class="el-icon-circle-check"></i>
                <input v-else v-model="form.tools" type="checkbox" :value="tool.code">
                <span>{{ tool.name }}</span><small>{{ tool.security_level }}</small>
              </label>
            </div>
          </div>
          <AiMcpPager v-if="business.length > 10" :page="toolPage" :total="business.length" @change="toolPage = $event" />
        </section>
        <div v-else-if="policy.enabled" class="sub-text">当前密级与通道下没有可对外开放的业务工具。</div>
        <div v-if="!business.length && !personal.length" class="warn-box">暂无可申请的工具，请联系管理员开通工具权限。</div>
      </template>
    </fieldset>
    <div slot="footer" class="dialog-foot">
      <span v-if="error" class="error-text" role="alert">{{ error }}</span>
      <span v-else-if="form && !loading && !loadError" class="hint">已选 {{ selectedCount }} 项工具</span>
      <button class="btn" :disabled="saving" @click="form ? backToList() : close()">{{ form ? '返回列表' : '关闭' }}</button>
      <button v-if="form" class="btn btn-primary" :disabled="saving || loading || atLimit || !!loadError || !selectedCount" @click="issue">
        {{ saving ? '申请中…' : '申请新密钥' }}
      </button>
    </div>
  </el-dialog>
</template>

<script>
import { listMyAiTokens, issueMyAiToken, revokeMyAiToken } from '../../../api/erp/ai'
import { employeeId, errorText } from './aiMcpUtils'
import AiTokenDialog from './AiTokenDialog.vue'
import AiMcpPager from './AiMcpPager.vue'

const modules = {
  sales: '销售', crm: '客户管理', mfg: '生产', master: '基础资料', purchase: '采购', dingtalk: '钉钉', kb: '知识库'
}
function groupName(tool) {
  const [, module] = tool.code.split('.')
  return Object.hasOwn(modules, module) ? modules[module] : (tool.source_type === 'dify_kb' ? '知识库' : '其他业务')
}

export default {
  name: 'AiMyTokensDialog',
  components: { AiTokenDialog, AiMcpPager },
  props: { visible: Boolean },
  data: () => ({
    statuses: { '': '全部', active: '有效', revoked: '已吊销', expired: '已过期' },
    modes: { role_default: '按当前角色自动配权（推荐）', custom: '自选角色内工具子集' },
    keyword: '', filter: '', page: 1, total: 0, rows: [], policy: null, activeCount: 0,
    business: [], personal: [], toolPage: 1, form: null, guide: null, confirmId: null,
    request: 0, loading: false, loadError: '', saving: false, error: ''
  }),
  computed: {
    atLimit() {
      return !!this.policy && this.activeCount >= this.policy.max_active_tokens
    },
    maxLevel() {
      return this.policy.enabled ? this.policy.max_security_level : 'L1'
    },
    channelOptions() {
      return this.policy.enabled ? this.policy.channels : ['mcp']
    },
    maxRate() {
      return this.policy.enabled ? this.policy.rate_limit_per_min : Math.min(this.policy.rate_limit_per_min, 30)
    },
    canChooseMemory() {
      return this.channelOptions.includes('mcp')
    },
    auto() {
      return this.form.mode === 'role_default'
    },
    chosenBusiness() {
      return this.auto ? this.business : this.business.filter(tool => this.form.tools.includes(tool.code))
    },
    selectedCount() {
      return this.chosenBusiness.length + this.form.personal.length
    },
    groups() {
      const groups = {}
      this.business.slice((this.toolPage - 1) * 10, this.toolPage * 10).forEach(tool => {
        const name = groupName(tool)
        if (!groups[name]) groups[name] = []
        groups[name].push(tool)
      })
      return groups
    }
  },
  watch: {
    visible: {
      immediate: true,
      handler(open) {
        this.clear()
        if (!open) return
        this._owner = employeeId()
        this.keyword = this.filter = this.error = ''
        this.load(1)
      }
    }
  },
  mounted() {
    window.addEventListener('storage', this.sessionChanged)
    window.addEventListener('erp:session-cleared', this.discard)
    window.addEventListener('pagehide', this.discard)
  },
  beforeDestroy() {
    this.clear()
    window.removeEventListener('storage', this.sessionChanged)
    window.removeEventListener('erp:session-cleared', this.discard)
    window.removeEventListener('pagehide', this.discard)
  },
  methods: {
    channelNames(channels) {
      return channels.map(key => key === 'mcp' ? 'MCP' : 'OpenAPI').join(' + ')
    },
    dateText(value, empty) {
      return value ? new Date(value).toLocaleString('zh-CN', { hour12: false, dateStyle: 'short', timeStyle: 'short' }) : empty
    },
    canCollect(row) {
      // 列表没有领取记录，更新人也可能只改过名称。只提示可领取，不推断明文归属。
      const changedByAdmin = row.updated_by_legacy_id && row.updated_by_legacy_id !== row.user_legacy_id
      return row.can_rotate && !row.last_used_at && ((!row.is_self_issued && row.business_version === 1) || changedByAdmin)
    },
    notify(message) {
      this.$message.success(message)
    },
    sessionChanged(event) {
      if (!event.key || event.key === 'erp_token' || this._owner !== employeeId()) this.discard()
    },
    clear() {
      this.request++
      this.saving = this.loading = false
      this._issued = this.guide = this.form = this.policy = null
      this.rows = this.business = this.personal = []
    },
    discard() {
      if (!this.visible) return
      this.clear()
      this.$emit('update:visible', false)
    },
    close() {
      if (!this.saving) this.discard()
    },
    backToList() {
      if (this.saving || !this.visible || !this.policy) return
      this._issued = this.guide = this.form = null
      this.load(this.page)
    },
    openGuide(row) {
      this.guide = row
      this.confirmId = null
    },
    takeCredentials() {
      // 新签发的密钥只移交给配置弹窗一次，列表、响应式属性与事件中不保留明文。
      const data = this._issued
      this._issued = null
      return data
    },
    async load(page, message = '') {
      if (this.saving || !this.visible) return
      const id = ++this.request
      this.confirmId = null
      this.loading = true
      this.loadError = ''
      this.error = message
      const params = { page, per_page: 10, keyword: this.keyword, status: this.filter }
      if (this.form) {
        params.max_security_level = this.form.level
        params.channels = [...this.form.channels]
      }
      try {
        const { data: { data } } = await listMyAiTokens(params)
        if (id !== this.request) return
        if (page > Math.max(1, Math.ceil(data.total / 10)) && !this.form && !data.items.length) {
          return this.load(Math.max(1, Math.ceil(data.total / 10)), message)
        }
        this.policy = data.self_service_policy
        this.activeCount = data.active_count
        this.page = data.page
        this.total = data.total
        this.rows = data.items
        this.toolPage = 1
        this.business = data.available_tools.business.slice().sort((a, b) => groupName(a).localeCompare(groupName(b), 'zh-CN'))
        this.personal = data.available_tools.personal
        if (this.form) {
          this.form.personal = this.form.personal.filter(code => this.personal.some(t => t.code === code))
          if (!this.policy.enabled) this.form.mode = 'custom'
        }
      } catch (e) {
        if (id === this.request) this.loadError = errorText(e)
      } finally {
        if (id === this.request) this.loading = false
      }
    },
    begin() {
      if (this.loading || this.saving || this.atLimit) return
      this.confirmId = null
      this.error = ''
      this.form = {
        name: this.channelOptions.includes('mcp') ? '我的 WorkBuddy 密钥' : '我的 OpenAPI 密钥',
        channels: [...this.channelOptions], level: this.maxLevel, days: this.policy.default_expires_days,
        rate: this.maxRate, mode: this.policy.enabled ? 'role_default' : 'custom', personal: [], tools: this.business.map(t => t.code)
      }
    },
    toggleChannel(key) {
      const channels = this.form.channels
      if (channels.includes(key)) {
        if (channels.length === 1) {
          this.error = '请至少保留一个接入通道。'
          return
        }
        this.form.channels = channels.filter(c => c !== key)
      } else {
        this.form.channels = [...channels, key]
      }
      this.load(this.page)
    },
    setLevel(key) {
      if (key === this.form.level) return
      this.form.level = key
      this.load(this.page)
    },
    validate() {
      const { rate, name, days } = this.form
      if (!name.trim()) return '请填写密钥名称。'
      if (!Number.isInteger(rate) || rate < 1 || rate > this.maxRate) return '每分钟限流须为 1 至 ' + this.maxRate + ' 的整数。'
      if (days === null || days === '') {
        if (this.policy.default_expires_days) return '请填写有效期天数。'
      } else if (!Number.isInteger(days) || days < 1 || (this.policy.default_expires_days && days > this.policy.default_expires_days)
        || Date.now() + days * 86400000 > 2147483647000) {
        return '请填写符合策略的正整数天数，到期时间不能晚于 2038 年 1 月 19 日。'
      }
      if (!this.selectedCount || this.selectedCount > 500) return '请授权 1 至 500 项工具。'
      return ''
    },
    async issue() {
      if (this.saving || this.loading || !this.form || this.atLimit || this.loadError) return
      this.error = this.validate()
      if (this.error) return
      const { channels, level, name, rate, days, mode, personal } = this.form
      const payload = {
        name: name.trim(), channels, max_security_level: level, rate_limit_per_min: rate, mode,
        // 自动模式由服务端按当前权限展开，个人工具只随显式勾选提交。
        allowed_tools: this.auto ? [...personal] : [...this.chosenBusiness.map(t => t.code), ...personal]
      }
      if (days && (!this.policy.enabled || days !== this.policy.default_expires_days)) {
        payload.expires_at = new Date(Date.now() + days * 86400000).toISOString()
      }
      this.saving = true
      const id = ++this.request
      try {
        const { data: { data } } = await issueMyAiToken(payload)
        if (id !== this.request) return
        if (!data?.id || data.user_legacy_id !== this._owner || this._owner !== employeeId() || !Array.isArray(data.channels)) {
          this.recover('未取得可用的本人密钥配置，请先核对签发结果。')
          return
        }
        this.$emit('updated')
        this._issued = data
        this.form = null
        this.filter = this.keyword = ''
        this.page = 1
        this.openGuide({
          id: data.id, name: data.name, status: data.status, channels: data.channels, user_legacy_id: data.user_legacy_id,
          token_prefix: data.token_prefix, business_version: data.business_version
        })
      } catch (e) {
        if (id !== this.request) return
        const status = e.response?.status
        if (!status || status >= 500 || status === 408) {
          this.recover('无法确认签发结果。请先核对列表，如已签发，可通过「接入说明」重新生成。')
        } else if ([403, 409, 422].includes(status)) {
          this.saving = false
          this.load(this.page, errorText(e))
        } else this.error = errorText(e)
      } finally {
        if (id === this.request) this.saving = false
      }
    },
    recover(message) {
      // 签发结果不确定时不允许原地重发，回到未筛选列表核对前缀。
      this.saving = false
      this.form = null
      this.filter = this.keyword = ''
      this.load(1, message)
      this.$emit('updated')
    },
    async revoke(row) {
      if (this.loading || this.saving || !row.can_revoke || this.confirmId !== row.id) return
      this.saving = true
      const id = ++this.request
      let message = ''
      try {
        await revokeMyAiToken(row.id, row.business_version)
        if (id === this.request) this.notify('密钥已吊销')
      } catch (e) {
        message = errorText(e)
      } finally {
        if (id === this.request) {
          this.saving = false
          this.load(this.page, message)
          this.$emit('updated')
        }
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.my-tokens {
  --green-hover: #00733d;
  --green-soft: #e8f5ee;
}

.policy {
  padding: 12px 14px;
  gap: 8px 18px;
  border: 1px solid #d5ebdf;
  border-radius: 10px;
  background: #f3faf6;
  color: #486355;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.policy strong {
  margin-right: auto;
  color: var(--green-text);
  font-size: 14px;
}

.policy .amber,
.token-row small {
  color: var(--amber-text);
}

.filters {
  gap: 10px;
}

.search {
  flex: 1 1 210px;
}

.search input {
  flex: 1 1 120px;
}

.empty {
  padding: 36px 12px;
  text-align: center;
  color: var(--text-sub);
}

.token-list {
  border-top: 1px solid var(--border);
}

.token-row {
  display: grid;
  align-items: center;
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr) minmax(0, 1.05fr) auto;
  gap: 10px 14px;
  padding: 14px 2px;
  border-bottom: 1px solid #edf1f5;
  color: var(--text-sub);
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.token-row strong {
  font-size: 14px;
  color: var(--text);
}

.token-name,
.scope,
.dates {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.token-name code {
  font: 12px Consolas, monospace;
}

.scope b {
  color: #475569;
  font-weight: 500;
}

.token-row small,
.application .sub-text {
  font-size: 12px;
}

.actions {
  justify-content: flex-end;
  gap: 12px;
}

.actions button {
  white-space: nowrap;
}

.confirm {
  grid-column: 1 / -1;
}

.confirm span,
.dialog-foot .error-text,
.dialog-foot .hint {
  flex: 1 1 220px;
  text-align: left;
}

.dialog-foot .hint {
  color: var(--text-sub);
  font-size: 12px;
}

.application {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  padding: 0;
  margin: 0;
  border: 0;
}

.channel-fields {
  justify-content: space-between;
}

.tool-head strong {
  margin-right: auto;
}

.tools {
  display: grid;
  grid-template-columns: 76px minmax(0, 1fr);
  align-items: baseline;
  gap: 10px;
  padding: 10px 0;
  border-top: 1px solid #edf1f5;
  font-size: 12px;
}

.tools b {
  color: var(--text-sub);
}

.tool-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px 12px;
}

.tool-grid .tool {
  display: flex;
  align-items: baseline;
  gap: 5px;
  font-weight: 400;
}

.tool i {
  color: var(--green);
}

.tool input {
  margin: 0;
  cursor: pointer;
}

.tool i,
.tool input,
.tool small {
  flex: none;
}

@media (max-width: 960px) {
  .token-row {
    grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr) auto;
  }

  .dates {
    grid-column: 1 / -1;
    grid-row: 2;
    flex-direction: row;
    flex-wrap: wrap;
    column-gap: 18px;
  }

  .tool-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .token-row,
  .tools,
  .tool-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .token-row .actions {
    justify-content: flex-start;
  }
}
</style>
