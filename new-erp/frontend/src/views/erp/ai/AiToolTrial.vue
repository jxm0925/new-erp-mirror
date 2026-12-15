<template>
  <el-dialog class="mcp-dialog" append-to-body top="0" width="780px" :visible="true"
    :title="'试跑 · ' + row.name" :close-on-click-modal="false" @close="$emit('close')">
    <div slot="title" class="inline">
      <span class="el-dialog__title">试跑 · {{ row.name }}</span>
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
      <div v-for="(spec, key) in properties" :key="key" class="form-item">
        <label :id="'trial-label-' + key" :for="spec.enum ? null : 'trial-' + key">{{ labels[key] || spec.title || key }}{{ required.includes(key) ? ' *' : '' }}</label>
        <div v-if="spec.enum" class="segmented" role="group" :aria-labelledby="'trial-label-' + key">
          <button v-if="!required.includes(key) && key !== 'scope' && spec.default == null" :disabled="busy"
            :aria-pressed="args[key] === ''" :class="{ active: args[key] === '' }" @click="args[key] = ''">
            {{ key === 'management_scope' ? '全部范围' : '使用默认值' }}
          </button>
          <button v-for="item in spec.enum" :key="item" :class="{ active: args[key] === item }"
            :aria-pressed="args[key] === item" :disabled="busy" @click="args[key] = item">{{ optionLabels[item] || item }}</button>
        </div>
        <input v-else-if="numeric(spec)" :id="'trial-' + key" v-model.number="args[key]" type="number" class="input"
          :min="spec.minimum" :max="spec.maximum" :disabled="busy"
          :placeholder="spec.minimum != null && spec.maximum != null ? spec.minimum + ' 至 ' + spec.maximum : ''">
        <input v-else :id="'trial-' + key" v-model.trim="args[key]" class="input" :maxlength="spec.maxLength"
          :placeholder="spec.format === 'date' ? 'YYYY-MM-DD' : spec.description" :disabled="busy">
      </div>
    </div>
    <span v-else>无需参数</span>
    <div v-if="outcome" class="form-item trial-result" aria-live="polite">
      <div class="inline">
        <strong>脱敏结果</strong>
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

export default {
  name: 'AiToolTrial',
  props: { row: { type: Object, required: true } },
  data() {
    const properties = this.row.parameters?.properties || {}
    const args = {}
    if (this.row.source_type !== 'mcp_remote') {
      for (const [key, spec] of Object.entries(properties)) {
        args[key] = spec.default ?? (key === 'scope' && spec.enum?.includes('sales') ? 'sales' : '')
      }
    }
    return {
      args, properties, raw: '{}', busy: false, outcome: null, error: '', copyState: '',
      required: this.row.parameters?.required || [],
      labels: {
        keyword: '关键词', limit: '每页条数', page: '页码', days: '最近天数', scope: '订单来源',
        date_from: '开始日期', date_to: '结束日期', order_id: '订单 ID', bom_id: '默认 BOM ID',
        doc_type: '单据类型', management_scope: '管理范围', status: '状态编码'
      },
      optionLabels: {
        sales: '销售订单', stock: '备货订单',
        orders: '采购订单', requests: '采购需求', plans: '采购计划', receipts: '采购到货单',
        factory: '工厂物料', office: '办公用品'
      }
    }
  },
  computed: {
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
        for (const [key, spec] of Object.entries(this.properties)) {
          const value = this.args[key]
          if (value === '') continue
          if (this.numeric(spec) && (!Number.isFinite(value) || (spec.type === 'integer' && !Number.isInteger(value)) ||
            value < spec.minimum || value > spec.maximum)) {
            this.error = (this.labels[key] || key) + '超出允许范围或格式不正确。'
            return
          }
          if (spec.format === 'date' && (!/^\d{4}-\d{2}-\d{2}$/.test(value) || !Number.isFinite(Date.parse(value)) ||
            new Date(value).toISOString().slice(0, 10) !== value)) {
            this.error = '请按 YYYY-MM-DD 格式填写有效日期。'
            return
          }
          params[key] = value
        }
        if (params.date_from && params.date_to && params.date_from > params.date_to) {
          this.error = '结束日期不能早于开始日期。'
          return
        }
        if (params.date_from && params.date_to && Date.parse(params.date_to) - Date.parse(params.date_from) > 365 * 86400000) {
          this.error = '日期跨度最多 365 天。'
          return
        }
      }
      const missing = this.required.find(key => !Object.prototype.hasOwnProperty.call(params, key))
      if (missing) {
        this.error = '请填写必需参数 ' + missing
        return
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
  to { transform: rotate(360deg); }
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
