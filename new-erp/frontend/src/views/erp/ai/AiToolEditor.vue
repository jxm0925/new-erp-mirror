<template>
  <el-dialog
    class="mcp-dialog" append-to-body top="0" :visible="true" :width="builtin ? '780px' : '880px'"
    :title="title" :close-on-click-modal="false" :show-close="!saving" :close-on-press-escape="!saving" @close="close"
  >
    <fieldset class="editor-fields" :disabled="saving">
      <div v-if="!builtin" class="form-item">
        <label>工具类型</label>
        <div class="type-cards">
          <button type="button" class="type-card" :class="{ selected: isView }" :disabled="!!row" :aria-pressed="isView" @click="switchType('erp_view')">
            <strong>ERP 业务数据视图</strong>
            <span>从白名单选择字段</span>
          </button>
          <button type="button" class="type-card" :class="{ selected: isHttp }" :disabled="!!row" :aria-pressed="isHttp" @click="switchType('http_readonly')">
            <strong>外部 HTTP 只读接口</strong>
            <span>检索乐享或其他知识库</span>
          </button>
        </div>
      </div>
      <div v-if="isHttp" class="inline">
        <button v-for="item in meta.http_templates" :key="item.name" type="button" class="btn" @click="applyTemplate(item)">
          套用{{ item.name }}
        </button>
      </div>

      <div class="form-grid">
        <div class="form-item">
          <label for="tool-code">工具编码</label>
          <input id="tool-code" v-model.trim="code" class="input" maxlength="80" :disabled="!!row" placeholder="如 custom.sales.overdue_orders">
        </div>
        <div class="form-item">
          <label for="tool-name">工具名称</label>
          <input id="tool-name" v-model.trim="form.name" class="input" maxlength="100" placeholder="如逾期未发货销售订单">
        </div>
        <div class="form-item full">
          <label for="tool-description">工具用途</label>
          <textarea id="tool-description" v-model="form.description" maxlength="600" placeholder="AI 何时调用、查询什么"></textarea>
        </div>
        <div v-if="isView" class="form-item full">
          <label>白名单数据源</label>
          <div class="segmented entity-options">
            <button v-for="(item, key) in meta.entities" :key="key" type="button" :class="{ active: view.entity === key }"
                    :title="key" :aria-pressed="view.entity === key" @click="selectEntity(key)">{{ item.name }}</button>
          </div>
          <span v-if="!entity.fields.length" class="error-text" role="alert">原数据源不可用，请重新选择。</span>
        </div>
        <div class="form-item">
          <label for="tool-limit">{{ builtin ? '' : '密级与' }}返回条数上限（1–15）</label>
          <div class="inline">
            <div v-if="!builtin" class="segmented">
              <button v-for="level in ['L1', 'L2']" :key="level" type="button" :class="{ active: securityLevel === level }"
                      :aria-pressed="securityLevel === level" @click="securityLevel = level">{{ level === 'L1' ? 'L1 一般' : 'L2 内部运营' }}</button>
            </div>
            <input id="tool-limit" v-model.number="maxLimit" class="input limit-input" type="number" min="1" max="15">
          </div>
        </div>
      </div>

      <template v-if="isView">
        <div v-if="entity.fields.length" class="form-item">
          <div class="inline">
            <label>返回字段与搜索字段</label>
            <span v-if="entity.fields.length > 20" class="field-count">返回 {{ view.fields.length }}/20 · 搜索 {{ view.search_fields.length }}/20</span>
            <span class="badge slate"><i class="el-icon-lock"></i>敏感列不可选</span>
          </div>
          <div class="check-grid">
            <div v-for="field in displayedFields" :key="field" class="check-item field-card">
              <label class="field-label">
                <input v-model="view.fields" type="checkbox" :value="field" :disabled="!entity.fields.includes(field) && !view.fields.includes(field)">
                <span>
                  <strong>{{ fieldLabel(field) }}</strong>
                  <span v-if="fieldLabel(field) !== field">{{ field }}</span>
                  <span v-if="!entity.fields.includes(field)" class="retired-field">已失效，请取消勾选</span>
                  <span v-else-if="(entity.amount_fields || []).includes(field)">需销售金额权限</span>
                </span>
              </label>
              <label class="search-field">
                <input v-model="view.search_fields" type="checkbox" :value="field" :aria-label="fieldLabel(field) + '参与搜索'"
                       :disabled="!entity.fields.includes(field) && !view.search_fields.includes(field)">搜索
              </label>
            </div>
          </div>
        </div>
        <transition-group name="mcp-item" tag="div" class="form-item" @before-leave="$event.inert = true">
          <div key="head" class="inline filter-head">
            <label>固定筛选（全部满足）</label>
            <button type="button" class="btn" :disabled="!entity.fields.length || view.filters.length >= 20" @click="addFilter">+ 添加条件</button>
          </div>
          <div v-for="(filter, index) in view.filters" :key="filter.key" class="filter-rule">
            <div class="inline">
              <button class="btn filter-field" type="button" :title="filter.field" :disabled="!entity.fields.length"
                      :aria-expanded="activeFilter === filter.key" @click="activeFilter = activeFilter === filter.key ? null : filter.key">
                <span>{{ fieldLabel(filter.field) }}<span v-if="!entity.fields.includes(filter.field)" class="retired-field">（已失效）</span></span>
                <i class="el-icon-arrow-down"></i>
              </button>
              <div class="segmented">
                <button v-for="op in meta.operators" :key="op" type="button" :class="{ active: filter.operator === op }"
                        :aria-pressed="filter.operator === op" @click="filter.operator = op">{{ op }}</button>
              </div>
              <input v-model="filter.text" class="input filter-value" :aria-label="'条件 ' + (index + 1) + ' 的值'"
                     :placeholder="filter.operator === 'in' ? '逗号分隔，最多 50 项' : '如 confirmed'">
              <button class="link-btn danger" type="button" @click="removeFilter(filter)">移除</button>
            </div>
            <div v-if="activeFilter === filter.key" class="segmented field-options mcp-reveal">
              <button v-for="field in entity.fields" :key="field" type="button" :class="{ active: field === filter.field }"
                      :title="field" @click="filter.field = field; activeFilter = null">{{ fieldLabel(field) }}</button>
            </div>
          </div>
        </transition-group>
      </template>

      <div v-if="isHttp" class="form-grid mcp-reveal">
        <div class="form-item full">
          <label for="tool-url">接口地址</label>
          <input id="tool-url" v-model.trim="httpConfig.url" class="input" type="url" maxlength="500" placeholder="https://example.com/api/search">
        </div>
        <div class="form-item">
          <label>请求方式</label>
          <div class="segmented">
            <button v-for="method in ['GET', 'POST']" :key="method" type="button" :class="{ active: httpConfig.method === method }"
                    :aria-pressed="httpConfig.method === method" @click="httpConfig.method = method">{{ method === 'GET' ? 'GET' : 'POST（检索型）' }}</button>
          </div>
        </div>
        <div class="form-item">
          <label for="tool-result">结果路径</label>
          <input id="tool-result" v-model.trim="httpConfig.result_path" class="input" maxlength="180" placeholder="如 data.list，留空取根节点">
        </div>
        <ai-outbound-fields v-model="secret" :config="httpConfig" :mask="secretMask" />
        <div class="form-item full">
          <label for="tool-body">{{ httpConfig.method === 'GET' ? '查询参数' : '请求体' }}模板（JSON 对象）</label>
          <textarea id="tool-body" v-model="bodyText" class="template-json" rows="5" spellcheck="false" :aria-invalid="!!bodyError"></textarea>
          <small v-if="bodyError" class="error-text" role="alert">{{ bodyError }}</small>
        </div>
      </div>
      <div class="form-grid">
        <div class="form-item">
          <label>允许对外 MCP</label>
          <div class="inline">
            <label class="switch"><input v-model="form.allow_external_mcp" type="checkbox" aria-label="允许对外 MCP"><span class="slider"></span></label>
          </div>
        </div>
        <div class="form-item">
          <label>启用工具</label>
          <div class="inline">
            <label class="switch"><input v-model="form.enabled" type="checkbox" aria-label="启用工具"><span class="slider"></span></label>
          </div>
        </div>
      </div>
    </fieldset>
    <div slot="footer" class="dialog-foot">
      <div v-if="error" class="error-text submit-error" role="alert">{{ error }}</div>
      <button v-if="builtin" type="button" class="btn" :disabled="saving || stale" @click="submit(false, true)">恢复系统默认</button>
      <button v-else type="button" class="btn" :disabled="saving || stale || !form.enabled" @click="submit(true)">保存并试跑</button>
      <button type="button" class="btn" :disabled="saving" @click="close">取消</button>
      <button type="button" class="btn btn-primary" :disabled="saving || stale" @click="submit()">
        {{ saving ? '保存中…' : row ? '保存修改' : form.enabled ? '保存并启用' : '保存工具' }}
      </button>
    </div>
  </el-dialog>
</template>

<script>
import { createAiTool, updateBuiltinAiTool, updateCustomAiTool } from '../../../api/erp/ai'
import AiOutboundFields from './AiOutboundFields.vue'
import { errorText, outboundError } from './aiMcpUtils'

const labels = {
  sales_order_no: '销售订单号', customer_name: '客户名称', order_date: '下单日期', required_delivery_date: '要求交期',
  order_status: '订单状态', shipment_status: '发货状态', fulfillment_status: '履约状态', total_amount: '订单总额',
  final_receivable_amount: '最终应收金额', currency: '币种', customer_code: '客户编码', owner_name: '负责人',
  status: '状态', created_at: '创建时间', opportunity_no: '商机编号', name: '商机名称', stage: '商机阶段',
  current_blocker: '当前障碍', last_contact_at: '最近跟进时间', next_contact_at: '下次跟进时间', expected_amount: '预计金额',
  work_order_no: '工单号', order_type: '工单类型', product_name: '产品名称', sku_name: 'SKU 名称', planned_qty: '计划数量',
  completed_qty: '完工数量', due_date: '计划完工日期', priority: '优先级', sku_code: 'SKU 编码', spec_summary: '规格摘要', sale_price: '销售价'
}

function makeHttpConfig(config = {}) {
  return {
    url: config.url || '', method: config.method || 'GET', result_path: config.result_path || '',
    auth_type: config.auth_type || 'none', auth_header_name: config.auth_header_name || '',
    timeout_sec: config.timeout_sec || 15, allow_private_network: !!config.allow_private_network
  }
}

function makeFilter(filter, key) {
  const text = Array.isArray(filter.value) ? filter.value.join(', ') : String(filter.value)
  return { key, field: filter.field, operator: filter.operator, text, originalText: text, original: filter }
}

function filterPayload(filter) {
  const { field, operator, text, original, originalText } = filter
  // 编辑其他配置时保留既有数字、布尔值及含逗号的数组项，避免字符串化改变实际查询范围。
  if (original.operator === operator && originalText === text && text !== '') return { field, operator, value: original.value }
  const values = operator === 'in' ? text.split(/[,，]/).map(item => item.trim()) : [text.trim()]
  if (values.length > 50 || values.some(item => !item || item.length > 200)) {
    throw new Error('请填写筛选值，每项不超过 200 字，in 条件允许 1 至 50 个值。')
  }
  return { field, operator, value: operator === 'in' ? values : values[0] }
}

function changedFields(values, current) {
  return Object.fromEntries(Object.entries(values).filter(([key, value]) => JSON.stringify(current[key]) !== JSON.stringify(value)))
}

export default {
  name: 'AiToolEditor',
  components: { AiOutboundFields },
  props: {
    row: { type: Object, default: null },
    meta: { type: Object, required: true }
  },
  data() {
    const row = this.row || {}
    const config = row.config || {}
    const http = row.source_type === 'http_readonly' ? config : (this.meta.http_templates?.[0]?.config || {})
    const filters = (config.filters || []).map(makeFilter)
    return {
      code: row.code || '', source: row.source_type || 'erp_view',
      form: { name: row.name || '', description: row.description || '', enabled: row.enabled !== false, allow_external_mcp: !!row.allow_external_mcp },
      securityLevel: row.security_level || 'L2', maxLimit: row.max_limit || 10,
      view: {
        entity: config.entity || Object.keys(this.meta.entities)[0], fields: [...(config.fields || [])],
        search_fields: [...(config.search_fields || [])], filters
      },
      activeFilter: null, nextKey: filters.length,
      httpConfig: makeHttpConfig(http), bodyText: JSON.stringify(http.body_template || {}, null, 2), secret: '',
      saving: false, stale: false, error: ''
    }
  },
  computed: {
    builtin() { return this.source === 'builtin' },
    isView() { return this.source === 'erp_view' },
    isHttp() { return this.source === 'http_readonly' },
    title() {
      if (this.builtin) return '编辑内置工具 · ' + this.row.name
      return this.row ? '编辑业务工具 · ' + this.row.name : '新增业务工具'
    },
    entity() {
      const entity = this.meta.entities[this.view.entity]
      return entity?.fields ? entity : { fields: [] }
    },
    displayedFields() {
      // 白名单可能已收窄。旧选择只能手动取消，不能重新勾选或在加载时静默改变工具配置。
      return [...new Set([...this.entity.fields, ...this.view.fields, ...this.view.search_fields])]
    },
    secretMask() { return this.row?.secret_masks?.token || '' },
    bodyError() {
      if (!this.isHttp) return ''
      try {
        const body = JSON.parse(this.bodyText)
        if (!body || typeof body !== 'object' || Array.isArray(body) || !Object.keys(body).length) return '模板必须是非空的 JSON 对象。'
        if (Object.keys(body).length > 40) return '模板最多允许 40 个顶层参数。'
        if (this.httpConfig.method === 'POST' && !JSON.stringify(body).includes('{{keyword}}')) return 'POST 检索模板必须包含 {{keyword}}。'
        return ''
      } catch {
        return 'JSON 格式无效，请检查双引号、逗号和括号。'
      }
    }
  },
  beforeDestroy() {
    this.secret = ''
  },
  methods: {
    fieldLabel(field) {
      const label = this.entity.field_labels?.[field] || labels[field]
      return typeof label === 'string' && label ? label : field
    },
    close() {
      if (!this.saving) this.$emit('close')
    },
    switchType(source) {
      if (this.row || source === this.source) return
      this.source = source
      this.secret = ''
      this.error = ''
    },
    selectEntity(entity) {
      if (entity === this.view.entity) return
      this.view = { entity, fields: [], search_fields: [], filters: [] }
      this.activeFilter = null
      this.error = ''
    },
    addFilter() {
      this.activeFilter = this.nextKey++
      this.view.filters.push(makeFilter({ field: this.entity.fields[0], operator: '=', value: '' }, this.activeFilter))
    },
    removeFilter(filter) {
      // 离场期间旧节点短暂保留，重复点击不能按旧索引移除下一项。
      if (this.activeFilter === filter.key) this.activeFilter = null
      this.view.filters = this.view.filters.filter(item => item !== filter)
    },
    applyTemplate(item) {
      // 不把正在填写的令牌或先前授权的内网范围带到新模板。
      this.httpConfig = makeHttpConfig(item.config)
      this.secret = ''
      this.bodyText = JSON.stringify(item.config.body_template, null, 2)
      this.error = ''
      this.$emit('toast', '已套用' + item.name + '模板')
    },
    httpPayload() {
      const config = { ...this.httpConfig, max_limit: this.maxLimit }
      config.result_path = config.result_path || null
      config.auth_header_name = config.auth_type === 'header' ? config.auth_header_name.trim() : null
      let url
      try {
        url = new URL(config.url)
      } catch {
        throw new Error('请填写完整的接口地址。')
      }
      if (url.protocol !== 'https:' && !(config.allow_private_network && url.protocol === 'http:')) throw new Error('默认仅允许 HTTPS 地址。')
      if (url.username || url.password || /[?#]/.test(config.url)) throw new Error('接口地址不能包含凭证、查询参数或锚点。')
      if (config.method === 'POST' && !/\/(search|query|lookup|retrieve|list|find|_search)\/?$/i.test(url.pathname)) {
        throw new Error('POST 路径须以 search、query、lookup、retrieve、list、find 或 _search 结尾。')
      }
      const issue = this.bodyError || outboundError(config, this.secret, this.secretMask)
      if (issue) throw new Error(issue)
      if (this.secretMask && !this.secret && config.auth_type !== 'none' &&
          ['url', 'auth_type', 'auth_header_name', 'allow_private_network'].some(key => config[key] !== this.row.config[key])) {
        throw new Error('认证范围已变更，请重新填写密钥。')
      }
      return { ...config, body_template: JSON.parse(this.bodyText) }
    },
    payload() {
      if (!this.row && (!/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/.test(this.code) || /^ext[._]/.test(this.code))) {
        throw new Error('编码以小写字母开头，可含数字、点、下划线和短横线，禁用 ext. 和 ext_ 前缀。')
      }
      if (!this.form.name) throw new Error('请填写工具中文名称。')
      if (!Number.isInteger(this.maxLimit) || this.maxLimit < 1 || this.maxLimit > 15) throw new Error('最大返回条数须为 1 至 15 的整数。')
      const values = { ...this.form, description: this.form.description.trim() }
      if (this.builtin) return changedFields({ ...values, max_limit: this.maxLimit }, this.row)
      values.security_level = this.securityLevel
      if (this.isView && !this.view.fields.length) throw new Error('请至少勾选一个允许返回的安全字段。')
      const config = this.isView
        ? { ...this.view, filters: this.view.filters.map(filterPayload), max_limit: this.maxLimit }
        : this.httpPayload()
      if (this.isHttp && config.auth_type !== 'none' && this.secret) values.secrets = { token: this.secret }
      if (!this.row) return { ...values, code: this.code, source_type: this.source, config }
      const patch = changedFields(values, this.row)
      const configPatch = changedFields(config, this.row.config)
      if (Object.keys(configPatch).length) patch.config = configPatch
      return patch
    },
    async submit(runNow = false, reset = false) {
      if (this.saving || this.stale) return
      this.error = ''
      let payload
      try {
        payload = reset ? { reset_default: true } : this.payload()
      } catch (error) {
        this.error = error.message
        return
      }
      if (!Object.keys(payload).length) {
        if (runNow) this.$emit('saved', this.row, true)
        else this.error = '尚未修改工具配置。'
        return
      }
      if (this.row) payload.business_version = this.row.business_version
      this.saving = true
      try {
        const request = this.builtin
          ? updateBuiltinAiTool(this.code, payload)
          : this.row ? updateCustomAiTool(this.row.id, payload) : createAiTool(payload)
        const { data } = await request
        this.secret = ''
        this.$emit('saved', data.data, runNow)
      } catch (error) {
        this.error = errorText(error)
        if (error.response?.status === 403 || (this.row && [404, 409].includes(error.response?.status))) {
          this.stale = true
          this.error += ' 请关闭弹窗后重新打开。'
          this.$emit('stale')
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.editor-fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  margin: 0;
  padding: 0;
  border: 0;
  min-width: 0;
}
.type-card.selected:disabled {
  opacity: 1;
}
.entity-options {
  display: flex;
  flex-wrap: wrap;
  max-width: 100%;
}
.entity-options button,
.field-options button,
.filter-field {
  flex: 0 0 auto;
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
}
.field-count {
  font-size: 12px;
  color: var(--text-sub);
}
.field-card .retired-field,
.filter-field .retired-field {
  color: var(--danger);
}
.limit-input {
  width: 82px;
}
.field-card {
  justify-content: space-between;
  cursor: default;
}
.field-card .field-label,
.field-card .search-field {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  cursor: pointer;
}
.field-label {
  flex: 1;
  overflow-wrap: anywhere;
}
.field-label strong {
  color: #1e293b;
}
.field-card .search-field {
  flex-shrink: 0;
  font-weight: 400;
  color: #475569;
}
.filter-head {
  justify-content: space-between;
}
.filter-rule {
  padding: 8px;
  border-radius: 8px;
  background: #f7faf8;
}
.filter-value {
  flex: 1 1 180px;
}
.field-options {
  margin-top: 8px;
}
.form-item .template-json {
  font-family: Consolas, monospace;
}
.submit-error {
  margin-right: auto;
  text-align: left;
  overflow-wrap: anywhere;
}
</style>
