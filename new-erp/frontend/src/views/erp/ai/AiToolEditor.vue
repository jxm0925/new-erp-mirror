<template>
  <el-dialog
    class="mcp-dialog" :class="{ 'tool-editor-fixed': !builtin && !remote }"
    append-to-body top="0" :visible="true" :width="builtin || remote ? '780px' : '880px'"
    :title="title" :close-on-click-modal="false" :show-close="!saving" :close-on-press-escape="!saving" @close="close"
  >
    <fieldset class="editor-fields" :disabled="saving">
      <div v-if="l3Builtin" class="warn-box" role="status">
        <i class="el-icon-lock" aria-hidden="true"></i>
        L3 核心机密成本工具：权限固定为 ai.cost.analyze，永久禁止对外 MCP；仅可调整名称、用途说明或启停状态。
      </div>
      <div v-else-if="fixedAccess" class="warn-box" role="status">
        <i class="el-icon-lock" aria-hidden="true"></i>
        {{ attendance ? '考勤工具仅供系统内部使用，按实际考勤权限和数据范围开放，禁止对外 MCP。' : '个人工具随 AI 工作台自动生效，仅可读取本人数据。' }}
      </div>
      <div v-if="!builtin && !remote" class="form-item">
        <label>工具类型</label>
        <div class="type-cards">
          <button v-for="item in toolTypes" :key="item.type" type="button" class="type-card"
            :class="{ selected: source === item.type }" :disabled="!!row" :aria-pressed="source === item.type" @click="switchType(item.type)">
            <strong>{{ item.name }}</strong>
            <span>{{ item.detail }}</span>
          </button>
        </div>
      </div>
      <div v-if="isHttp" class="inline">
        <button v-for="item in meta.http_templates" :key="item.name" type="button" class="btn" @click="applyTemplate(item)">
          套用{{ item.name }}
        </button>
      </div>

      <div v-if="remote" class="inline">
        <strong>工具编码</strong>
        <code class="code-pill">{{ code }}</code>
      </div>
      <div v-else class="form-grid">
        <div class="form-item">
          <label for="tool-code">工具编码</label>
          <input id="tool-code" v-model.trim="code" class="input" maxlength="80" :disabled="!!row"
            :placeholder="isDify ? '如 custom.kb.products' : '如 custom.sales.overdue_orders'">
        </div>
        <div class="form-item">
          <label for="tool-name">工具名称</label>
          <input id="tool-name" v-model.trim="form.name" class="input" maxlength="100"
            :placeholder="isDify ? '如产品知识库' : '如逾期未发货销售订单'">
        </div>
        <div class="form-item" :class="{ full: !isDify }">
          <label for="tool-description">工具用途</label>
          <textarea id="tool-description" v-model="form.description" :class="{ compact: isDify }" maxlength="600" placeholder="AI 何时调用、查询什么"></textarea>
        </div>
        <div v-if="isView" class="form-item full">
          <label>白名单数据源</label>
          <div class="segmented entity-options">
            <button v-for="(item, key) in meta.entities" :key="key" type="button" :class="{ active: view.entity === key }"
                    :title="key" :aria-pressed="view.entity === key" @click="selectEntity(key)">{{ item.name }}</button>
          </div>
          <span v-if="!entity.fields.length" class="error-text" role="alert">原数据源不可用，请重新选择。</span>
        </div>
        <div v-if="!builtin" class="form-item" :class="{ full: !isDify }">
          <label>数据密级</label>
          <div class="segmented" role="group" aria-label="数据密级">
            <button v-for="level in ['L1', 'L2']" :key="level" type="button" :class="{ active: securityLevel === level }"
                    :aria-pressed="securityLevel === level" @click="securityLevel = level">{{ level === 'L1' ? 'L1 一般' : 'L2 内部运营' }}</button>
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

      <template v-if="isDify">
        <section class="dify-section mcp-reveal">
          <div class="kb-rule">
            企业知识库仅支持只读检索，严禁在 AI 工作台上传或修改企业知识库。如需向企业知识库入库资料，请使用专用 SKILL 工具（AI 工作台仅支持对话临时附件与本人私有的「我的个人知识库」）。
          </div>
          <div class="inline section-head">
            <strong><i class="el-icon-connection" aria-hidden="true"></i> Dify 连接</strong>
            <label class="inline network-option">
              <input v-model="dify.allow_private_network" type="checkbox">允许内网地址
            </label>
          </div>
          <div class="form-grid">
            <div class="form-item">
              <label for="dify-url">Dify API 地址</label>
              <input id="dify-url" v-model.trim="dify.base_url" type="url" class="input" autocomplete="off" maxlength="500"
                :placeholder="dify.allow_private_network ? 'http://192.168.1.50/v1' : 'https://api.dify.ai/v1'">
            </div>
            <div class="form-item">
              <label for="dify-key">Dify 知识库 API Key</label>
              <input id="dify-key" v-model="secret" class="input" type="password" maxlength="4096" autocomplete="new-password"
                :placeholder="secretMask && !difyScopeChanged ? '已加密保存，留空保持不变' : '填写 API Key，无需 Bearer 前缀'">
              <small v-if="difyScopeChanged && !secret" class="scope-warning" role="status">认证范围已变更，请重新输入 API Key。</small>
            </div>
          </div>
          <div class="form-item dataset-picker">
            <div class="inline">
              <label>知识库范围</label>
              <div class="segmented" role="group" aria-label="知识库范围">
                <button v-for="(label, scope) in datasetScopes" :key="scope" type="button"
                  :class="{ active: dify.dataset_scope === scope }" :aria-pressed="dify.dataset_scope === scope"
                  @click="dify.dataset_scope = scope">{{ label }}</button>
              </div>
              <span v-if="!allDatasets" class="badge green" aria-live="polite">已选 {{ dify.dataset_ids.length }} 个知识库</span>
              <button type="button" class="btn dataset-fetch" :disabled="loadingDatasets || stale" @click="loadDatasets">
                <i :class="loadingDatasets ? 'el-icon-loading' : 'el-icon-refresh'" aria-hidden="true"></i>
                {{ loadingDatasets ? '正在获取…' : '获取知识库列表' }}
              </button>
            </div>
            <small v-if="allDatasets">自动检索并浏览该 API Key 下的全部知识库，无需手填 Dataset ID。</small>
            <div v-else-if="dify.dataset_ids.length" class="inline dataset-tags" aria-label="已选知识库">
              <button v-for="id in dify.dataset_ids" :key="'selected-' + id" type="button" class="dataset-tag" :title="id"
                :aria-label="'移除 ' + (datasetNames.get(id) || id)" @click="toggleDataset(id)">
                <span>{{ datasetNames.get(id) || id }}</span>
                <i class="el-icon-close" aria-hidden="true"></i>
              </button>
            </div>
            <small v-else>获取列表后点击卡片选择，可多选，最多 50 个。</small>
            <small v-if="datasetError" class="error-text" role="alert">{{ datasetError }}</small>
            <template v-if="datasetResult">
              <small v-if="!datasetResult.items.length" role="status">当前 API Key 下未找到可用知识库。</small>
              <div v-else-if="allDatasets" class="inline dataset-tags" aria-label="知识库预览">
                <span v-for="item in datasetResult.items" :key="'preview-' + item.id" class="dataset-tag" :title="item.id">
                  <span>{{ item.name || item.id }}</span>
                  <span class="dataset-count">{{ item.document_count == null ? '篇数未知' : item.document_count + ' 篇' }}</span>
                </span>
              </div>
              <div v-else class="dataset-grid" role="group" aria-label="选择知识库">
                <button v-for="item in datasetResult.items" :key="'dataset-' + item.id" type="button" class="dataset-card"
                  :title="item.id" :aria-pressed="dify.dataset_ids.includes(item.id) ? 'true' : 'false'"
                  :disabled="dify.dataset_ids.length >= 50 && !dify.dataset_ids.includes(item.id)" @click="toggleDataset(item.id)">
                  <span class="dataset-head">
                    <strong>{{ item.name || item.id }}</strong>
                    <span class="dataset-count">{{ item.document_count == null ? '篇数未知' : item.document_count + ' 篇' }}</span>
                    <i class="el-icon-check" aria-hidden="true"></i>
                  </span>
                  <small v-if="item.description" :title="item.description">{{ item.description }}</small>
                </button>
              </div>
              <small v-if="datasetResult.has_more" class="scope-warning">列表最多显示前 200 个知识库，其他知识库可在指定模式下手动添加。</small>
            </template>
            <template v-if="!allDatasets">
              <small v-if="dify.dataset_ids.length >= 50" class="scope-warning" role="status">最多选择 50 个知识库，请先移除再添加。</small>
              <details class="dataset-manual">
                <summary>手动添加 Dataset ID（备用）</summary>
                <div class="inline">
                  <input v-model.trim="manualDatasetId" class="input" aria-label="Dataset ID" spellcheck="false" autocomplete="off"
                    placeholder="8–80 位字母、数字、下划线或短横线" @input="manualDatasetError = ''" @keyup.enter="addDataset">
                  <button type="button" class="btn" :disabled="dify.dataset_ids.length >= 50" @click="addDataset">添加</button>
                </div>
                <small v-if="manualDatasetError" class="error-text" role="alert">{{ manualDatasetError }}</small>
              </details>
            </template>
          </div>
          <div class="form-grid dify-options">
            <div class="form-item">
              <label>检索方式</label>
              <div class="segmented dify-methods" role="group" aria-label="检索方式">
                <button v-for="(label, method) in searchMethods" :key="method" type="button"
                  :class="{ active: dify.search_method === method }" :aria-pressed="dify.search_method === method"
                  @click="dify.search_method = method">{{ label }}</button>
              </div>
            </div>
            <div class="form-item">
              <label for="dify-score">相关度阈值（选填）</label>
              <input id="dify-score" v-model.number="dify.score_threshold" ref="score" class="input" type="number"
                min="0" max="1" step="any" placeholder="0–1，留空不设门槛">
            </div>
            <div class="form-item">
              <label for="dify-timeout">超时秒数（5–60）</label>
              <input id="dify-timeout" v-model.number="dify.timeout_sec" class="input" type="number" min="5" max="60">
            </div>
          </div>
        </section>
        <section class="dify-section mcp-reveal">
          <div class="inline section-head">
            <strong><i class="el-icon-picture-outline" aria-hidden="true"></i> 阿里云 OSS 文档与媒体动态签名</strong>
            <label class="switch">
              <input v-model="dify.oss_sign_enabled" type="checkbox" aria-label="启用 OSS 文档与媒体动态签名">
              <span class="slider"></span>
            </label>
          </div>
          <div v-if="dify.oss_sign_enabled" class="form-grid mcp-reveal">
            <div class="form-item">
              <label for="dify-prefix">允许目录前缀</label>
              <input id="dify-prefix" v-model.trim="dify.oss_allowed_prefix" class="input" placeholder="kb/" spellcheck="false">
            </div>
            <div class="form-item">
              <label>签名有效期</label>
              <div class="segmented" role="group" aria-label="签名有效期">
                <button v-for="ttl in ttlOptions" :key="ttl" type="button"
                  :class="{ active: dify.oss_sign_ttl_sec === ttl }" :aria-pressed="dify.oss_sign_ttl_sec === ttl"
                  @click="dify.oss_sign_ttl_sec = ttl">{{ ttl % 60 ? ttl + ' 秒' : ttl / 60 + ' 分钟' }}</button>
              </div>
            </div>
          </div>
        </section>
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
      <section v-if="!fixedAccess" class="access-section" aria-label="开放范围">
        <div class="inline section-head">
          <strong><i class="el-icon-user" aria-hidden="true"></i> 开放范围</strong>
          <span class="badge green" aria-live="polite">已选 {{ selectedRoles.length }} 个角色</span>
        </div>
        <small>满足任一已选角色或 ERP 权限即可使用（超管始终可用）</small>
        <div class="inline role-options" role="group" aria-label="ERP 角色快捷多选">
          <button v-for="role in roleOptions" :key="role.code" type="button" class="role-chip"
            :aria-pressed="selectedRoles.includes(role.code) ? 'true' : 'false'" :title="role.code"
            :disabled="selectedRoles.length >= 50 && !selectedRoles.includes(role.code)" @click="toggleRole(role.code)">
            <i v-if="selectedRoles.includes(role.code)" class="el-icon-check" aria-hidden="true"></i>
            {{ role.name }}
          </button>
        </div>
        <small v-if="needsAccess" ref="accessError" class="error-text" role="status">知识库工具请至少选择一个角色或一项 ERP 权限。</small>
        <ai-tool-permission-picker :key="source" v-model="permissions[source]"
          :required="isDify && !selectedRoles.length" @forbidden="$emit('forbidden')" />
      </section>
      <div v-if="!remote" class="form-grid">
        <div class="form-item">
          <label>允许对外 MCP</label>
          <div class="inline">
            <label class="switch">
              <input v-model="form.allow_external_mcp" type="checkbox" :disabled="l3Builtin || attendance" aria-label="允许对外 MCP">
              <span class="slider"></span>
            </label>
            <span v-if="l3Builtin" class="badge amber">L3 禁止外放</span>
            <span v-else-if="attendance" class="badge amber">仅限工作台</span>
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
      <button v-else-if="!remote" type="button" class="btn" :disabled="saving || stale || !form.enabled" @click="submit(true)">保存并试跑</button>
      <button type="button" class="btn" :disabled="saving" @click="close">取消</button>
      <button type="button" class="btn btn-primary" :disabled="saving || stale" @click="submit()">
        {{ saving ? '保存中…' : row ? '保存修改' : form.enabled ? '保存并启用' : '保存工具' }}
      </button>
    </div>
  </el-dialog>
</template>

<script>
import { createAiTool, fetchDifyDatasets, updateBuiltinAiTool, updateCustomAiTool } from '../../../api/erp/ai'
import AiOutboundFields from './AiOutboundFields.vue'
import AiToolPermissionPicker from './AiToolPermissionPicker.vue'
import { errorText, outboundError } from './aiMcpUtils'

const toolTypes = [
  { type: 'erp_view', name: 'ERP 业务数据视图', detail: '从白名单选择字段' },
  { type: 'dify_kb', name: 'Dify 知识库', detail: '权限隔离 + 全文回读 + OSS 文档/媒体签名' },
  { type: 'http_readonly', name: '外部 HTTP 只读接口', detail: '检索乐享或其他接口' }
]
const searchMethods = {
  hybrid_search: '混合检索', semantic_search: '语义检索', full_text_search: '全文检索', keyword_search: '关键词'
}
const datasetIdRule = /^[a-zA-Z0-9_-]{8,80}$/
const datasetIdError = 'Dataset ID 须为 8 至 80 位字母、数字、下划线或短横线。'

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

function makeDifyConfig(config = {}) {
  // 未升级的工具只有单库 ID。首次编辑也必须沿用原范围，避免无意扩大到整个工作区。
  const ids = new Set(config.dataset_ids || [])
  if (config.dataset_id) ids.add(config.dataset_id)
  const scope = config.dataset_scope || (ids.size ? 'selected' : 'all')
  return {
    base_url: config.base_url || '', dataset_scope: scope, dataset_ids: scope === 'selected' ? [...ids] : [],
    allow_private_network: config.allow_private_network ?? true,
    search_method: config.search_method || 'hybrid_search', score_threshold: config.score_threshold ?? '',
    timeout_sec: config.timeout_sec ?? 20,
    oss_sign_enabled: config.oss_sign_enabled ?? true, oss_allowed_prefix: config.oss_allowed_prefix ?? 'kb/',
    oss_sign_ttl_sec: config.oss_sign_ttl_sec ?? 1800
  }
}

function validateDifyUrl(base, allowPrivate) {
  let url
  try {
    url = new URL(base)
  } catch {
    throw new Error('请填写完整的 Dify API 地址。')
  }
  const host = /^https?:\/\/(\[[a-fA-F0-9:.]+\]|[a-zA-Z0-9.-]+)(?::\d+)?(?:\/|$)/.exec(base)?.[1]
  if (!host || /[\s\\{}?#]/.test(base) || url.port === '0') {
    throw new Error('请填写固定的 HTTP 或 HTTPS 地址，不能包含凭证、查询参数或锚点。')
  }
  if (!host.startsWith('[') && (url.hostname !== host.toLowerCase() ||
    host.split('.').some(part => !part || part.length > 63 || part.startsWith('-') || part.endsWith('-')))) {
    throw new Error('请填写有效的 Dify 服务主机名或 IP 地址。')
  }
  if (!allowPrivate && url.protocol !== 'https:') throw new Error('未允许内网地址时，请使用 HTTPS。')
  // 常见内网 IP 在表单中即时提示，完整的地址范围与域名解析仍由服务端校验。
  const privateV4 = /^[\d.]+$/.test(host) && /^(?:10\.|127\.|192\.168\.|172\.(?:1[6-9]|2\d|3[01])\.)/.test(host)
  const privateV6 = url.hostname === '[::1]' || /^\[f[cd][0-9a-f]{2}:/.test(url.hostname)
  if (!allowPrivate && (privateV4 || privateV6)) {
    throw new Error('Dify 地址位于内网，请勾选「允许内网地址」或更换地址。')
  }
  // 全部模式没有固定库 ID，按最长的知识库和文档 ID 校验回读路径。
  const datasetUrl = base + (base.endsWith('/v1') ? '' : '/v1') + '/datasets/' + 'a'.repeat(80)
  const segmentsUrl = datasetUrl + '/documents/' + 'a'.repeat(80) + '/segments'
  if (Array.from(segmentsUrl).length > 500) throw new Error('Dify API 地址过长，完整文档分段地址不能超过 500 个字符。')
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

function accessDrafts(source, codes) {
  if (source) return { [source]: [...(codes || [])] }
  return Object.fromEntries(toolTypes.map(item => [item.type, []]))
}

function sameCodes(selected, saved = []) {
  return selected.length === saved.length && selected.every(code => saved.includes(code))
}

export default {
  name: 'AiToolEditor',
  components: { AiOutboundFields, AiToolPermissionPicker },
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
      form: {
        name: row.name || '', description: row.description || '', enabled: row.enabled !== false,
        allow_external_mcp: row.security_level !== 'L3' && !row.external_mcp_locked && !!row.allow_external_mcp
      },
      toolTypes, searchMethods, securityLevel: row.security_level || 'L2',
      dify: makeDifyConfig(row.source_type === 'dify_kb' ? config : undefined),
      datasetScopes: { all: '全部知识库', selected: '指定知识库' },
      datasetResult: null, loadingDatasets: false, datasetError: '', datasetSeq: 0,
      manualDatasetId: '', manualDatasetError: '',
      roles: accessDrafts(row.source_type, row.allowed_roles),
      permissions: accessDrafts(row.source_type, row.required_permissions),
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
    l3Builtin() { return this.builtin && this.row?.security_level === 'L3' },
    attendance() { return this.builtin && !this.l3Builtin && !!this.row?.external_mcp_locked },
    fixedAccess() { return this.l3Builtin || this.attendance || (this.builtin && this.code.startsWith('erp.personal.')) },
    remote() { return this.source === 'mcp_remote' },
    isView() { return this.source === 'erp_view' },
    isDify() { return this.source === 'dify_kb' },
    isHttp() { return this.source === 'http_readonly' },
    selectedRoles() { return this.roles[this.source] },
    needsAccess() { return this.isDify && !this.selectedRoles.length && !this.permissions[this.source].length },
    roleOptions() {
      const options = this.meta.roles || []
      // 已停用的角色不会出现在元数据中，仍让管理员看见并取消，避免静默变成全员开放。
      const available = new Set(options.map(role => role.code))
      const missing = this.selectedRoles.filter(code => !available.has(code))
      return options.concat(missing.map(code => ({ code, name: code + '（已失效）' })))
    },
    difyBase() { return this.dify.base_url.replace(/\/+$/, '') },
    allDatasets() { return this.dify.dataset_scope === 'all' },
    datasetNames() {
      // 实时名称优先。未重新拉取、列表截断或手动添加时，保留同一实例已保存的名称。
      const names = new Map(Object.entries(this.difyScopeChanged ? {} : this.row?.config?.dataset_names || {}))
      for (const item of this.datasetResult?.items || []) {
        if (item.name) names.set(item.id, item.name)
      }
      return names
    },
    difyScopeChanged() {
      if (!this.isDify || !this.secretMask) return false
      const saved = this.row.config
      return this.difyBase !== saved.base_url.replace(/\/+$/, '') ||
        this.dify.allow_private_network !== (saved.allow_private_network ?? true)
    },
    ttlOptions() {
      // 接口允许 60–3600 秒，保留从其他入口配置的有效期，避免编辑时无意改变签名范围。
      const options = [900, 1800, 3600]
      const saved = this.row?.config?.oss_sign_ttl_sec
      if (saved && !options.includes(saved)) options.push(saved)
      return options
    },
    title() {
      if (this.builtin) return '编辑内置工具 · ' + this.row.name
      if (this.remote) return '开放范围 · ' + this.row.name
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
  watch: {
    difyBase: 'resetDatasetList',
    'dify.allow_private_network': 'resetDatasetList',
    secret: 'resetDatasetList'
  },
  beforeDestroy() {
    this.datasetSeq++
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
      this.$nextTick(() => {
        const body = this.$el?.querySelector?.('.el-dialog__body')
        if (body) body.scrollTop = 0
      })
    },
    selectEntity(entity) {
      if (entity === this.view.entity) return
      this.view = { entity, fields: [], search_fields: [], filters: [] }
      // 切换已保存视图的数据源时，后端会恢复新实体的默认权限，不能沿用旧实体的授权。
      if (this.row) {
        const original = entity === this.row.config.entity
        this.roles.erp_view = original ? [...this.row.allowed_roles] : []
        this.permissions.erp_view = [...(original ? this.row.required_permissions : this.entity.required_permissions)]
      }
      this.activeFilter = null
      this.error = ''
    },
    toggleRole(code) {
      this.roles[this.source] = this.selectedRoles.includes(code)
        ? this.selectedRoles.filter(item => item !== code)
        : [...this.selectedRoles, code]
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
    difyConnection() {
      const { allow_private_network, timeout_sec } = this.dify
      validateDifyUrl(this.difyBase, allow_private_network)
      if (!this.secret && (!this.secretMask || this.difyScopeChanged)) {
        throw new Error(this.difyScopeChanged ? '认证范围已变更，请重新输入 API Key。' : '请填写 Dify 知识库 API Key。')
      }
      if (!Number.isInteger(timeout_sec) || timeout_sec < 5 || timeout_sec > 60) {
        throw new Error('超时秒数须为 5 至 60 的整数。')
      }
      const issue = outboundError({ auth_type: 'bearer', timeout_sec }, this.secret, this.secretMask)
      if (issue) throw new Error(issue)
      return { base_url: this.difyBase, allow_private_network, timeout_sec }
    },
    resetDatasetList() {
      // 地址、内网开关或密钥变化后，旧请求即使稍后完成也不能覆盖当前连接的清单。
      this.datasetSeq++
      this.loadingDatasets = false
      this.datasetResult = null
      this.datasetError = ''
    },
    async loadDatasets() {
      if (this.loadingDatasets || this.stale || this.saving) return
      this.datasetError = ''
      let connection
      try {
        connection = this.difyConnection()
      } catch (error) {
        this.datasetError = error.message
        return
      }
      const seq = ++this.datasetSeq
      this.loadingDatasets = true
      try {
        const auth = this.secret ? { token: this.secret } : { tool_id: this.row.id }
        const { data } = await fetchDifyDatasets({ ...connection, ...auth })
        if (seq !== this.datasetSeq) return
        this.datasetResult = data.data
      } catch (error) {
        if (seq !== this.datasetSeq) return
        if (error.response?.status === 403) return this.$emit('forbidden')
        this.datasetResult = null
        this.datasetError = '获取知识库列表失败，' + errorText(error)
      } finally {
        if (seq === this.datasetSeq) this.loadingDatasets = false
      }
    },
    toggleDataset(id) {
      this.manualDatasetError = ''
      const ids = this.dify.dataset_ids
      if (ids.includes(id)) this.dify.dataset_ids = ids.filter(item => item !== id)
      else if (ids.length < 50) ids.push(id)
    },
    addDataset() {
      if (this.dify.dataset_ids.length >= 50) return
      if (!datasetIdRule.test(this.manualDatasetId)) {
        this.manualDatasetError = datasetIdError
        return
      }
      if (this.dify.dataset_ids.includes(this.manualDatasetId)) {
        this.manualDatasetError = '该知识库已选中。'
        return
      }
      this.toggleDataset(this.manualDatasetId)
      this.manualDatasetId = ''
    },
    difyPayload() {
      const config = { ...this.dify, ...this.difyConnection() }
      const ids = this.allDatasets ? [] : this.dify.dataset_ids
      if (!this.allDatasets && !ids.length) throw new Error('指定知识库模式请至少选择一个知识库。')
      if (ids.length > 50) throw new Error('最多选择 50 个知识库。')
      if (ids.some(id => !datasetIdRule.test(id))) throw new Error(datasetIdError)
      // 保留已存映射的键顺序，避免只因数据库 JSON 排序不同产生无意义的配置更新。
      const names = [...this.datasetNames].filter(([id]) => ids.includes(id))
      config.dataset_ids = ids
      config.dataset_id = ids.length === 1 ? ids[0] : null
      config.dataset_names = names.length ? Object.fromEntries(names) : []
      const score = config.score_threshold
      if (this.$refs.score.validity.badInput || (score !== '' && (!Number.isFinite(score) || score < 0 || score > 1))) {
        throw new Error('相关度阈值须在 0 至 1 之间，或留空。')
      }
      config.score_threshold = score === '' ? null : score
      if (config.oss_sign_enabled) {
        if (!/^[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\/?$/.test(config.oss_allowed_prefix)) {
          throw new Error('请填写 OSS 相对目录，如 kb/manuals/，每级仅限字母、数字、下划线和短横线。')
        }
        config.oss_allowed_prefix = config.oss_allowed_prefix.replace(/\/?$/, '/')
      } else {
        // 关闭签名后不提交隐藏的草稿值。编辑保留原配置，新建由服务端补默认值。
        delete config.oss_allowed_prefix
        delete config.oss_sign_ttl_sec
      }
      return config
    },
    httpPayload() {
      const config = { ...this.httpConfig }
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
    accessPayload() {
      if (this.fixedAccess) return {}
      const roles = this.selectedRoles
      const permissions = this.permissions[this.source]
      if (roles.length > 50) throw new Error('最多选择 50 个角色。')
      if (permissions.length > 50) throw new Error('最多选择 50 项 ERP 权限。')
      const access = { allowed_roles: roles, required_permissions: permissions }
      if (!this.row || this.remote) return access
      const changedEntity = this.isView && this.view.entity !== this.row.config.entity
      const rolesChanged = !sameCodes(roles, changedEntity ? [] : this.row.allowed_roles)
      const permissionsChanged = !sameCodes(permissions, changedEntity ? this.entity.required_permissions : this.row.required_permissions)
      if (!rolesChanged && !permissionsChanged) return {}
      // 旧视图首次自定义时后端会先清空实体权限，须一并提交界面上仍勾选的权限。
      if (!this.builtin) return access
      const patch = {}
      if (rolesChanged) patch.allowed_roles = roles
      if (permissionsChanged) patch.required_permissions = permissions
      return patch
    },
    payload() {
      const access = this.accessPayload()
      if (this.remote) return access
      if (!this.row && (!/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/.test(this.code) || /^ext[._]/.test(this.code))) {
        throw new Error('编码以小写字母开头，可含数字、点、下划线和短横线，禁用 ext. 和 ext_ 前缀。')
      }
      if (!this.form.name) throw new Error('请填写工具中文名称。')
      const values = { ...this.form, description: this.form.description.trim() }
      if (this.l3Builtin || this.attendance) delete values.allow_external_mcp
      if (this.builtin) return { ...changedFields(values, this.row), ...access }
      values.security_level = this.securityLevel
      if (this.isView && !this.view.fields.length) throw new Error('请至少勾选一个允许返回的安全字段。')
      let config
      if (this.isView) {
        config = { ...this.view, filters: this.view.filters.map(filterPayload) }
      } else {
        config = this.isDify ? this.difyPayload() : this.httpPayload()
        if (this.secret && (this.isDify || config.auth_type !== 'none')) values.secrets = { token: this.secret }
      }
      if (!this.row) return { ...values, ...access, code: this.code, source_type: this.source, config }
      const patch = { ...changedFields(values, this.row), ...access }
      const configPatch = changedFields(config, this.row.config)
      if (Object.keys(configPatch).length) patch.config = configPatch
      return patch
    },
    async submit(runNow = false, reset = false) {
      if (this.saving || this.stale) return
      this.error = ''
      if (this.needsAccess) {
        this.$refs.accessError.scrollIntoView({ block: 'nearest' })
        return
      }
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
.mcp-dialog {
  --green-hover: #00733d;
}
.kb-rule {
  color: var(--text-sub);
  font-size: 12px;
}
.tool-editor-fixed ::v-deep .el-dialog:not(.is-fullscreen) {
  height: min(760px, 85vh, calc(100vh - 48px));
}
.mcp-dialog ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__body {
  scrollbar-gutter: stable;
}
.mcp-dialog ::v-deep .el-dialog__title {
  overflow-wrap: anywhere;
}
.editor-fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  margin: 0;
  padding: 0;
  border: 0;
  min-width: 0;
}
.type-cards {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.type-card.selected:disabled {
  opacity: 1;
}
.form-item textarea.compact {
  min-height: 38px;
  height: 38px;
}
.access-section,
.dify-section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
  padding: 12px 14px;
  border: 1px solid #dbe9e0;
  border-radius: 10px;
  background: #fcfefc;
}
.section-head {
  justify-content: space-between;
}
.section-head strong i {
  color: var(--green);
}
.access-section > small:not(.error-text) {
  color: var(--text-sub);
  font-size: 12px;
}
.role-chip {
  position: relative;
  max-width: 100%;
  padding: 5px 19px;
  border: 1px solid #d5e4da;
  border-radius: 999px;
  background: #fff;
  color: #334155;
  font: inherit;
  font-size: 12px;
  transition: var(--mcp-control);
}
.role-chip:enabled:hover {
  border-color: var(--green);
  background: var(--green-soft);
  color: var(--green-hover);
}
.role-chip[aria-pressed="true"] {
  border-color: var(--green);
  background: var(--green);
  color: #fff;
}
.role-chip[aria-pressed="true"]:enabled:hover {
  border-color: var(--green-hover);
  background: var(--green-hover);
  color: #fff;
}
.role-chip i {
  position: absolute;
  top: 50%;
  left: 5px;
  transform: translateY(-50%);
  font-weight: 700;
}
.access-section .permission-picker {
  padding: 10px 0 0;
  border: 0;
  border-top: 1px solid #e2ece6;
  border-radius: 0;
  background: transparent;
}
/* 选择器的旧提示只考虑权限；现在统一在开放范围标题下说明角色与权限的关系。 */
.access-section ::v-deep .permission-picker > small {
  display: none;
}
.network-option {
  gap: 5px;
  color: #334155;
  font-size: 12px;
  cursor: pointer;
}
.network-option input {
  margin: 0;
}
.form-item .scope-warning {
  color: var(--amber-text);
}
.dataset-picker {
  gap: 8px;
}
.dataset-fetch {
  margin-left: auto;
  border-color: var(--green);
  color: var(--green);
}
.dataset-grid,
.dataset-tags {
  max-height: min(248px, 35vh);
  overflow-y: auto;
  padding: 2px;
}
.dataset-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(220px, 100%), 1fr));
  gap: 8px;
}
.dataset-tag,
.dataset-head {
  display: flex;
  align-items: center;
  gap: 6px;
}
.dataset-tag {
  max-width: 100%;
  padding: 3px 10px;
  border: 1px solid var(--green-border);
  border-radius: 14px;
  background: var(--green-soft);
  color: var(--green-text);
  font-size: 12px;
}
.dataset-card {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px;
  border: 1px solid #d5e4da;
  border-radius: 8px;
  background: #fff;
  color: var(--text);
  font: inherit;
  text-align: left;
  transition: var(--mcp-control);
}
.dataset-card:enabled:hover,
.dataset-tag:enabled:hover,
.dataset-card[aria-pressed="true"] {
  border-color: var(--green);
  background: var(--green-soft);
  color: var(--green-text);
}
.dataset-head {
  width: 100%;
}
.dataset-count,
.dataset-tag i,
.dataset-head i {
  flex: none;
}
.dataset-count {
  margin-left: auto;
  color: var(--text-sub);
  font-size: 11px;
}
.dataset-head i {
  visibility: hidden;
  color: var(--green);
  font-weight: 700;
}
.dataset-card[aria-pressed="true"] i {
  visibility: visible;
}
.dataset-card small {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow: hidden;
}
.dataset-manual summary {
  width: fit-content;
  color: var(--green-hover);
  font-size: 12px;
  cursor: pointer;
  outline-color: var(--green);
}
.dataset-manual .inline {
  margin-top: 6px;
}
.dataset-manual .input {
  flex: 1 1 140px;
}
@media (min-width: 781px) {
  .dify-options {
    grid-template-columns: minmax(0, 2fr) repeat(2, minmax(0, 1fr));
  }
}
.form-item > .dify-methods {
  align-self: stretch;
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
.dify-methods button {
  padding-inline: 4px;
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
  flex: 1 1 200px;
  margin-right: auto;
  text-align: left;
  overflow-wrap: anywhere;
}
@media (max-width: 780px) {
  .type-cards {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 460px) {
  .form-item > .dify-methods {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .access-section,
  .dify-section {
    padding: 10px;
  }
}
</style>
