<template>
  <section class="prefill-card" :aria-label="title">
    <header class="prefill-head">
      <div class="prefill-title">
        <strong>{{ title }}</strong>
        <template v-if="card.valid !== false">
          <span v-if="isOrder && lines.length" class="pill green">已核对真实 SKU</span>
          <span v-else-if="!isOrder" class="pill" :class="card.target_resolved ? 'green' : 'amber'">
            {{ card.target_resolved ? '已匹配对象' : '待选跟进对象' }}
          </span>
        </template>
      </div>
      <span class="pill amber">{{ isOrder ? '仅预填表单' : '仅预填弹窗' }} · 不自动提交</span>
    </header>

    <div v-if="card.valid === false" role="alert" class="prefill-error">
      <i class="el-icon-warning-outline" aria-hidden="true"></i>
      {{ card.message || '预填建议不完整，请让助手重新整理。' }}
    </div>
    <div v-else class="prefill-body">
      <dl class="facts">
        <div v-for="fact in facts" :key="fact.label" :class="{ wide: fact.wide }">
          <dt>{{ fact.label }}</dt>
          <dd>{{ fact.value || '—' }}</dd>
        </div>
      </dl>

      <div v-if="lines.length" class="line-table">
        <table aria-label="已核对的可售 SKU">
          <thead>
            <tr>
              <th scope="col" class="sku">SKU 编码</th>
              <th scope="col">商品与规格</th>
              <th scope="col" class="quantity">数量</th>
              <th scope="col">定制说明</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(line, index) in lines" :key="index">
              <td data-label="SKU 编码"><code>{{ line.sku_code }}</code></td>
              <td data-label="商品与规格">
                <strong>{{ line.product_name }}</strong>
                <span class="spec">{{ specification(line) }}</span>
              </td>
              <td data-label="数量" class="quantity"><strong>{{ line.quantity }}</strong> {{ line.unit_name }}</td>
              <td data-label="定制说明">
                <span v-if="line.is_custom" class="pill green">特殊定制</span>
                <span v-else>标准配置</span>
                {{ line.custom_requirements }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="unmatched.length" class="notice amber">
        <strong>未在可售 SKU 中找到，请在订单页手动选择</strong>
        <ul>
          <li v-for="(item, index) in unmatched" :key="index">{{ describeItem(item) }}</li>
        </ul>
      </div>
      <div v-if="missing" class="notice amber">
        <strong>{{ isOrder ? '需在订单页补充' : '需在跟进弹窗中确认' }}</strong> · {{ missing }}
      </div>

      <footer class="safety-strip">
        <div>
          <span v-if="isOrder">确认后仅将以上内容填入「新增销售订单」表单，<b>绝不自动保存草稿或提交订单</b>。</span>
          <span v-else>确认后仅打开 CRM「新增跟进」弹窗并填入草稿，<b>绝不自动保存或提交</b>。</span>
          <div v-if="!canApply" class="permission-note">
            {{ isOrder ? '当前账号暂无新建销售订单权限，可复制明细交给销售建单。' : '当前账号暂无对应的跟进权限，可复制摘要交给负责人。' }}
          </div>
        </div>
        <div class="prefill-actions">
          <button type="button" @click="copySummary">{{ isOrder ? '复制明细' : '复制摘要' }}</button>
          <button v-if="canApply" type="button" class="apply" @click="$emit(isOrder ? 'apply-order' : 'apply-followup', card)">
            {{ applyLabel }}
          </button>
        </div>
      </footer>
    </div>
  </section>
</template>

<script>
import { copyPlainText } from '@/utils/clipboard'

const schedules = { scheduled: '已约好下次联系', nurture: '暂不排期·长期培育', completed: '本轮已办结' }

export default {
  name: 'AiPrefillCard',
  props: {
    card: { type: Object, required: true },
    canApplyOrder: Boolean,
    canApplyFollowup: Boolean
  },
  computed: {
    isOrder() {
      return this.card.type === 'sales_order_prefill'
    },
    title() {
      return this.isOrder ? '销售订单预填建议卡' : 'CRM 跟进记录预填建议卡'
    },
    canApply() {
      return this.card.valid !== false && this.card.can_apply && (this.isOrder ? this.canApplyOrder : this.canApplyFollowup)
    },
    applyLabel() {
      if (this.isOrder) return '确认并带入销售订单表单'
      return this.card.target_resolved ? '确认并带入跟进弹窗' : '选择目标客户/商机并带入'
    },
    lines() {
      return this.isOrder && Array.isArray(this.card.lines) ? this.card.lines : []
    },
    unmatched() {
      return this.isOrder && Array.isArray(this.card.unmatched_items) ? this.card.unmatched_items : []
    },
    missing() {
      return Array.isArray(this.card.missing_fields) ? this.card.missing_fields.join('、') : ''
    },
    orderTarget() {
      const { customer, opportunity, suggested_customer_name: suggestion } = this.card
      const name = customer?.customer_name || opportunity?.customer_name || suggestion || ''
      const customerText = customer ? name : [name, '待销售手动选择'].filter(Boolean).join(' · ')
      return opportunity ? `${customerText}（商机 ${opportunity.opportunity_no || opportunity.name}）` : customerText
    },
    followupTarget() {
      const subject = this.card.subject || {}
      const contact = this.card.fields?.contact_name
      const parts = []
      if (!this.card.target_resolved) parts.push('待选跟进对象')
      else {
        if (subject.subject_type === 'opportunity') parts.push('商机', subject.opportunity_name)
        if (subject.subject_type === 'lead') parts.push('线索', subject.lead_no)
        if (subject.subject_type === 'customer') parts.push('客户')
        parts.push(subject.customer_name)
        if (subject.contact_name) parts.push('对接人 ' + subject.contact_name)
      }
      if (contact && contact !== subject.contact_name) parts.push('建议对接人 ' + contact)
      return parts.filter(Boolean).join(' · ')
    },
    facts() {
      if (this.isOrder) return [
        { label: '关联客户 / 商机', value: this.orderTarget },
        { label: '订单备注建议', value: this.card.remark }
      ]
      const fields = this.card.fields || {}
      return [
        { label: '关联对象', value: this.followupTarget },
        { label: '动作类型 / 沟通结果', value: [fields.method || '待选动作', fields.result || '待填结果'].join(' · ') },
        { label: '跟进内容摘要', value: fields.content, wide: true },
        { label: '当前最大卡点', value: fields.current_blocker },
        { label: '客户承诺', value: fields.customer_promise },
        { label: '排期方式', value: schedules[fields.followup_schedule_mode] },
        { label: '下次最小动作建议', value: fields.next_plan }
      ]
    }
  },
  methods: {
    specification(line) {
      return [line.sku_name, line.spec_text].filter((value, index, list) =>
        value && value !== line.product_name && list.indexOf(value) === index
      ).join(' · ')
    },
    describeItem(line) {
      return [
        line.sku_code, line.product_name || (!line.sku_code && '未识别型号'), this.specification(line),
        `数量 ${line.quantity} ${line.unit_name || ''}`.trim(), line.is_custom ? '特殊定制' : '标准配置', line.custom_requirements
      ].filter(Boolean).join(' · ')
    },
    async copySummary() {
      // 只复制卡片展示字段，避免对象中的内部 ID、电话和其他表格被一并复制。
      const summary = this.facts.map(fact => `${fact.label}：${fact.value || '—'}`)
      this.lines.forEach(item => summary.push(this.describeItem(item)))
      this.unmatched.forEach(item => summary.push('未匹配，需手选 · ' + this.describeItem(item)))
      if (this.missing) summary.push('待补充或确认：' + this.missing)
      if (await copyPlainText(summary.join('\n'))) {
        this.$message.success(this.isOrder ? '已复制订单明细' : '已复制跟进摘要')
      } else {
        this.$message.warning('自动复制受限，请选中文本手动复制。')
      }
    }
  }
}
</script>

<style scoped>
.prefill-card,
.prefill-card * {
  box-sizing: border-box;
  min-width: 0;
}

.prefill-card {
  margin-top: 12px;
  border: 1px solid #bbf7d0;
  border-radius: 12px;
  background: #fff;
  color: #1e293b;
  box-shadow: 0 4px 14px rgba(0, 139, 75, .06);
  overflow-wrap: anywhere;
  line-height: 1.6;
  container-type: inline-size;
}

.prefill-head,
.prefill-title,
.safety-strip,
.prefill-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.prefill-head {
  justify-content: space-between;
  gap: 10px;
  padding: 12px 16px;
  background: linear-gradient(135deg, #f0fdf4, #f8fafc);
  border-bottom: 1px solid #bbf7d0;
  border-radius: 12px 12px 0 0;
}

.prefill-title {
  font-size: 14px;
  color: #064e3b;
}

.prefill-card strong {
  font-weight: 600;
}

.pill {
  display: inline-flex;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 500;
}

.green {
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
}

.amber {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
}

.prefill-error,
.prefill-body {
  padding: 14px 16px;
}

.prefill-error {
  color: #b91c1c;
}

.facts {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 16px;
  margin: 0 0 12px;
}

.wide {
  grid-column: 1 / -1;
}

dt {
  margin-bottom: 2px;
  color: #64748b;
  font-size: 12px;
}

dd {
  margin: 0;
  font-size: 13.5px;
  font-weight: 500;
  white-space: pre-wrap;
}

.line-table {
  margin-bottom: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
}

table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 12.5px;
}

th,
td {
  text-align: left;
  padding: 8px 10px;
  vertical-align: top;
}

th {
  background: #f8fafc;
  color: #475569;
  border-bottom: 1px solid #e2e8f0;
  font-weight: 600;
}

.sku {
  width: 22%;
}

td code {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 12px;
}

.spec {
  display: block;
  color: #64748b;
}

.quantity {
  width: 14%;
  text-align: right;
  font-variant-numeric: tabular-nums;
}

tbody tr + tr {
  border-top: 1px solid #f1f5f9;
}

.notice,
.safety-strip {
  padding: 9px 12px;
  border-radius: 8px;
  font-size: 12.5px;
}

.notice {
  margin-bottom: 12px;
  color: #92400e;
}

.notice strong {
  color: #78350f;
}

.notice ul {
  padding-left: 18px;
  margin: 4px 0 0;
}

.safety-strip {
  justify-content: space-between;
  gap: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  color: #334155;
}

.safety-strip b {
  color: #00763f;
}

.permission-note {
  color: #92400e;
}

.prefill-actions {
  margin-left: auto;
  justify-content: flex-end;
}

button {
  padding: 5px 10px;
  font-size: 12px;
  line-height: 1.5;
  font-weight: 500;
  border-radius: 6px;
  border: 1px solid #e2e8f0;
  background: #fff;
  color: #1e293b;
  cursor: pointer;
}

button:hover {
  border-color: #008b4b;
  color: #008b4b;
  background: #f0fdf4;
}

button.apply {
  background: #008b4b;
  border-color: #008b4b;
  color: #fff;
}

button.apply:hover {
  background: #00763f;
  border-color: #00763f;
}

@media (max-width: 960px) {
  .facts {
    grid-template-columns: minmax(0, 1fr);
  }
}

/* 气泡宽度还取决于历史侧栏和菜单，按卡片实际可用宽度收起表头。 */
@container (max-width: 520px) {
  .facts {
    grid-template-columns: minmax(0, 1fr);
  }
  thead {
    display: none;
  }
  table,
  tbody,
  tr {
    display: block;
  }
  tr {
    padding: 5px 10px;
  }
  td,
  td.quantity {
    display: block;
    width: 100%;
    padding: 3px 0;
    text-align: left;
  }
  td::before {
    content: attr(data-label);
    display: inline-block;
    min-width: 6em;
    color: #64748b;
  }
}
</style>
