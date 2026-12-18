<template>
  <el-dialog class="mcp-dialog" append-to-body top="0" width="780px" :visible="true"
    :title="'试跑 · ' + row.name" :close-on-click-modal="false" @close="$emit('close')">
    <div slot="title" class="inline">
      <span class="el-dialog__title">试跑 · {{ row.name }}</span>
      <span v-if="isL3" class="badge amber"><i class="el-icon-lock" aria-hidden="true"></i> L3 机密</span>
      <span class="code-pill">{{ row.code }}</span>
    </div>
    <template v-if="row.source_type === 'mcp_remote'">
      <div class="form-item">
        <label>远端参数（JSON 对象）</label>
        <textarea v-model="raw" :disabled="busy" rows="5" spellcheck="false" aria-label="远端工具参数"></textarea>
        <small v-if="!jsonArgs" class="error-text">请输入有效的 JSON 对象，例如 {}</small>
      </div>
      <details>
        <summary>查看参数定义</summary>
        <pre class="code-box">{{ pretty(row.parameters) }}</pre>
      </details>
    </template>
    <div v-else-if="Object.keys(properties).length" class="form-grid">
      <div v-for="(spec, key) in properties" :key="key" class="form-item" :class="{ full: fullWidth(key) }">
        <label :id="'trial-label-' + key" :for="spec.enum ? null : 'trial-' + key">
          {{ labels[key] || spec.title || key }}<span v-if="required.includes(key)" :class="{ 'required-mark': difyKb }"> *</span>
        </label>
        <div v-if="spec.enum" class="segmented" :class="{ 'dify-actions': difyKb && key === 'action' }"
          role="group" :aria-labelledby="'trial-label-' + key">
          <button v-if="!required.includes(key) && key !== 'scope' && spec.default == null" :disabled="busy"
            :aria-pressed="args[key] === ''" :class="{ active: args[key] === '' }" @click="args[key] = ''">
            {{ defaultLabels[key] || '使用默认值' }}
          </button>
          <button v-for="item in spec.enum" :key="item" :class="{ active: args[key] === item }"
            :aria-pressed="args[key] === item" :disabled="busy" @click="selectOption(key, item)">{{ optionLabels[item] || item }}</button>
        </div>
        <input v-else-if="numeric(spec)" :id="'trial-' + key" ref="numericInputs" v-model="args[key]" type="number" class="input"
          :min="spec.minimum" :max="spec.maximum" :step="spec.type === 'number' ? 'any' : 1" :disabled="busy"
          :placeholder="spec.minimum != null && spec.maximum != null ? spec.minimum + ' 至 ' + spec.maximum : spec.description">
        <input v-else :id="'trial-' + key" v-model.trim="args[key]" class="input" :maxlength="spec.maxLength"
          :aria-required="required.includes(key)"
          :placeholder="spec.format === 'date' ? 'YYYY-MM-DD' : spec.description" :disabled="busy">
        <small v-if="personalKb && key === 'media_type'">“纯文档”按正文筛选，也会返回附带图片或视频的文档。</small>
      </div>
    </div>
    <span v-else>无需参数</span>
    <div v-if="outcome" class="form-item trial-result" aria-live="polite">
      <div class="inline">
        <strong>{{ isL3 ? 'L3 核算结果（仅本次试跑可见）' : '脱敏结果' }}</strong>
        <span class="badge" :class="outcome.ok ? 'green' : outcome.status === 'denied' ? 'amber' : 'red'">{{ outcome.status }}</span>
        <span>{{ outcome.latency_ms }} ms</span>
        <button v-if="resultJson" type="button" class="btn copy-result" :class="{ copied: copyState === 'copied' }"
          :disabled="copyState === 'copying'" @click="copyResult">
          <i :class="copyState === 'copied' ? 'el-icon-check' : 'el-icon-document-copy'" aria-hidden="true"></i>
          {{ copyState === 'copied' ? '已复制' : '复制结果 JSON' }}
        </button>
      </div>
      <pre class="code-box">{{ resultJson }}</pre>
    </div>
    <div slot="footer">
      <p v-if="error" role="alert" class="error-text">{{ error }}</p>
      <div class="dialog-foot">
        <button class="btn btn-primary trial-run" :disabled="busy" :aria-busy="busy" @click="run">
          <i v-if="busy" class="trial-spinner" aria-hidden="true"></i>
          {{ busy ? '试跑中…' : outcome ? '重新试跑' : '试跑' }}
        </button>
        <button class="btn" @click="$emit('close')">关闭</button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { testAiTool } from '../../../api/erp/ai'
import { copyText, errorText } from './aiMcpUtils'

const difyModes = {
  retrieve: {
    fields: ['action', 'keyword', 'dataset_id', 'limit'], required: ['keyword'],
    hint: '请输入检索关键词', datasetHint: '选填，留空则跨全部知识库检索'
  },
  read_document: {
    fields: ['action', 'dataset_id', 'document_id', 'keyword', 'page', 'limit'], required: ['dataset_id', 'document_id'],
    hint: '选填，筛选文档内的段落', datasetHint: '填写检索结果或文档目录中的知识库 ID'
  },
  list_documents: {
    fields: ['action', 'keyword', 'dataset_id', 'page', 'limit'], required: [],
    hint: '选填，按文档标题筛选', datasetHint: '选填，留空则浏览全部知识库目录'
  }
}

export default {
  name: 'AiToolTrial',
  props: { row: { type: Object, required: true } },
  data() {
    const personalKb = this.row.code === 'erp.personal.knowledge'
    const difyKb = this.row.source_type === 'dify_kb'
    const properties = this.row.parameters?.properties || {}
    const args = {}
    if (this.row.source_type !== 'mcp_remote') {
      for (const [key, spec] of Object.entries(properties)) {
        args[key] = spec.default ?? (key === 'scope' && spec.enum?.includes('sales') ? 'sales' : '')
      }
    }
    return {
      args, personalKb, difyKb, raw: '{}', busy: false, outcome: null, error: '', copyState: '',
      // 关键词含义随查询方式变化，避免把检索词带到全文回读中漏掉其他段落。
      difyDrafts: difyKb ? {
        retrieve: args,
        read_document: { ...args, action: 'read_document', limit: 20 },
        list_documents: { ...args, action: 'list_documents' }
      } : null,
      labels: {
        keyword: '关键词', limit: '每页条数', page: '页码', days: '最近天数', scope: '订单来源',
        date_from: '开始日期', date_to: '结束日期', order_id: '订单 ID', bom_id: '默认 BOM ID',
        sku_id: 'SKU ID', quantity: '预计数量', quoted_unit_price: '拟报价单价（元）', group_by: '汇总维度',
        doc_type: '单据类型', management_scope: '管理范围', status: '状态编码',
        ...(personalKb ? { category: '个人分类', media_type: '内容类型' } : {}),
        ...(difyKb ? { action: '查询方式', dataset_id: '知识库 ID', document_id: '文档 ID', limit: '返回条数' } : {})
      },
      defaultLabels: personalKb ? { media_type: '全部' } : { management_scope: '全部范围' },
      optionLabels: difyKb ? {
        retrieve: '片段检索', read_document: '读取完整文档', list_documents: '浏览文档目录'
      } : personalKb ? { doc: '纯文档', image: '含图片', video: '含视频' } : {
        sales: '销售订单', stock: '备货订单',
        month: '按月份', product: '按产品', customer: '按客户', order: '按订单',
        orders: '采购订单', requests: '采购需求', plans: '采购计划', receipts: '采购到货单',
        factory: '工厂物料', office: '办公用品'
      }
    }
  },
  computed: {
    isL3() { return this.row.security_level === 'L3' },
    difyMode() {
      return this.difyKb ? difyModes[this.args.action || 'retrieve'] : null
    },
    required() {
      return this.difyMode ? this.difyMode.required.filter(key => this.properties[key]) : this.row.parameters?.required || []
    },
    properties() {
      const schema = this.row.parameters?.properties || {}
      if (!this.difyMode) return schema
      // 渲染与提交共用字段清单，隐藏参数不会进入后端各模式的严格校验。
      const fields = {}
      for (const key of this.difyMode.fields) {
        if (schema[key]) fields[key] = schema[key]
      }
      fields.keyword = { ...schema.keyword, description: this.difyMode.hint }
      if (this.difyMode !== difyModes.retrieve) fields.keyword.maxLength = 200
      if (fields.dataset_id) fields.dataset_id = { ...fields.dataset_id, description: this.difyMode.datasetHint }
      if (fields.document_id) fields.document_id = { ...fields.document_id, description: '填写检索结果或文档目录中的文档 ID' }
      return fields
    },
    resultJson() {
      return this.outcome ? this.pretty(this.outcome.result) : ''
    },
    jsonArgs() {
      try {
        const value = JSON.parse(this.raw)
        return value && typeof value === 'object' && !Array.isArray(value) ? value : null
      } catch {
        return null
      }
    }
  },
  beforeDestroy() {
    clearTimeout(this.copyTimer)
  },
  methods: {
    fullWidth(key) {
      if (this.difyKb) {
        const list = this.args.action === 'list_documents'
        return key === 'action' || (key === 'keyword' && (this.properties.dataset_id ? !list : list))
      }
      return this.personalKb && key === 'media_type'
    },
    selectOption(key, item) {
      if (this.difyKb && key === 'action') {
        this.args = this.difyDrafts[item]
        this.error = ''
        return
      }
      this.args[key] = item
    },
    pretty(value) {
      return JSON.stringify(value, null, 2)
    },
    numeric(spec) {
      return ['integer', 'number'].includes(spec.type)
    },
    async copyResult() {
      if (!this.resultJson || this.copyState === 'copying') return
      const outcome = this.outcome
      clearTimeout(this.copyTimer)
      this.error = ''
      this.copyState = 'copying'
      try {
        await copyText(this.resultJson)
        // 剪贴板授权期间可能已关闭或重新试跑，不能把旧结果的反馈带到新一轮。
        if (this._isDestroyed || this.outcome !== outcome) return
        this.copyState = 'copied'
        this.copyTimer = setTimeout(() => { this.copyState = '' }, 1600)
      } catch {
        if (this._isDestroyed || this.outcome !== outcome) return
        this.copyState = ''
        this.error = '复制失败，请手动复制结果。'
      }
    },
    async run() {
      if (this.busy) return
      clearTimeout(this.copyTimer)
      this.copyState = ''
      this.error = ''
      this.outcome = null
      const remote = this.row.source_type === 'mcp_remote'
      const params = remote ? this.jsonArgs : {}
      if (!params) {
        this.error = '请先修正 JSON 参数。'
        return
      }
      if (!remote) {
        // 浏览器会将未输完整的数字（如单独的负号）读作空字符串，不能误当作未填报价。
        const invalidInput = this.$refs.numericInputs?.find(input => input.validity.badInput)
        if (invalidInput) {
          this.error = '请填写有效的数字。'
          invalidInput.focus()
          return
        }
        for (const [key, spec] of Object.entries(this.properties)) {
          let value = this.args[key]
          if (value === '') continue
          if (this.numeric(spec)) {
            const number = Number(value)
            if (!Number.isFinite(number) || (spec.type === 'integer' && !Number.isInteger(number)) ||
              (spec.minimum != null && number < spec.minimum) || (spec.maximum != null && number > spec.maximum)) {
              this.error = (this.labels[key] || key) + '超出允许范围或格式不正确。'
              return
            }
            if (this.isL3 && key === 'quoted_unit_price') {
              // 成本服务接收精确十进制文本，12 位整数加 4 位小数直接转浮点会丢失末位。
              value = String(value).replace(/^\./, '0.')
              if (!/^\d{1,12}(?:\.\d{1,4})?$/.test(value)) {
                this.error = '拟报价单价请填写非负金额，整数最多 12 位，小数最多 4 位。'
                return
              }
            } else {
              value = number
            }
          }
          if (spec.format === 'date' && (!/^\d{4}-\d{2}-\d{2}$/.test(value) || !Number.isFinite(Date.parse(value)) ||
            new Date(value).toISOString().slice(0, 10) !== value)) {
            this.error = '请按 YYYY-MM-DD 格式填写有效日期。'
            return
          }
          params[key] = value
        }
        if (this.row.code === 'erp.cost.pre_quote_estimate' && !params.sku_id && !params.bom_id && !params.keyword) {
          this.error = '请填写 SKU ID、默认 BOM ID 或关键词中的至少一项。'
          return
        }
        if (params.date_from && params.date_to && params.date_from > params.date_to) {
          this.error = '结束日期不能早于开始日期。'
          return
        }
        const maxDayGap = this.isL3 ? 364 : 365
        if (params.date_from && params.date_to && Date.parse(params.date_to) - Date.parse(params.date_from) > maxDayGap * 86400000) {
          this.error = '日期跨度最多 365 天。'
          return
        }
      }
      const missing = this.required.find(key => !Object.prototype.hasOwnProperty.call(params, key))
      if (missing) {
        this.error = '请填写必需参数 ' + (this.difyKb ? this.labels[missing] : missing)
        return
      }
      if (this.difyKb) {
        for (const key of ['dataset_id', 'document_id']) {
          if (params[key] && !/^[a-zA-Z0-9_-]{8,80}$/.test(params[key])) {
            this.error = this.labels[key] + ' 须为 8 至 80 位字母、数字、下划线或短横线。'
            return
          }
        }
      }
      this.busy = true
      try {
        const { data } = await testAiTool(this.row.code, params)
        if (!this._isDestroyed) this.outcome = data.data
      } catch (err) {
        this.error = errorText(err)
      } finally {
        this.busy = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
summary {
  cursor: pointer;
  color: var(--green);
}
.code-box {
  max-height: 36vh;
  white-space: pre-wrap;
}
.error-text {
  margin-bottom: 6px;
  text-align: left;
}
.required-mark {
  color: var(--danger);
}
.form-item > .dify-actions {
  align-self: stretch;
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.dify-actions button {
  white-space: nowrap;
}
@media (max-width: 420px) {
  .form-item > .dify-actions {
    grid-template-columns: minmax(0, 1fr);
  }
}
.trial-run:disabled,
.copy-result.copied {
  color: var(--green-text);
  border-color: var(--green-border);
  background-color: var(--green-soft);
  opacity: 1;
}
.trial-spinner {
  width: 14px;
  height: 14px;
  border: 2px solid var(--green-border);
  border-top-color: var(--green);
  border-right-color: var(--green);
  border-radius: 50%;
  animation: trial-spin .72s linear infinite;
}
.copy-result {
  margin-left: auto;
  min-width: 124px;
  padding: 4px 10px;
}
.trial-result {
  transform-origin: top center;
  animation: result-reveal .18s cubic-bezier(.22, 1, .36, 1);
}
@keyframes trial-spin {
  to {
    transform: rotate(360deg);
  }
}
@keyframes result-reveal {
  from {
    opacity: 0;
    transform: translateY(5px) scaleY(.98);
  }
  to {
    opacity: 1;
    transform: translateY(0) scaleY(1);
  }
}
@media (prefers-reduced-motion: reduce) {
  .trial-spinner,
  .trial-result {
    animation: none;
  }
}
</style>
