<template>
  <payment-request-frame
    :row="row" :meta="meta" :actions="actions"
    @action="$emit('action', $event)" @close="$emit('close')"
  >
    <section v-if="ding && row.status === 'pending_approval'" class="pr-cash-card pr-cash-group approval">
      <span class="pr-pill green">钉钉实时同步</span>
      <span class="pr-pill amber">待审批</span>
      <span>钉钉发起的申请请在钉钉中撤销，ERP 会自动实时同步</span>
    </section>
    <section v-if="row.approval_task_id" class="pr-cash-card pr-cash-group approval">
      <strong>审批进度</strong>
      <span class="pr-pill" :class="approvalTone">{{ approvalStatusText(row.approval_task_status) }}</span>
      <span v-if="row.approval_task">{{ row.approval_task.task_no }}</span>
      <span v-if="row.approval_task_status === 'PENDING' && row.approval_task">{{ row.approval_task.current_node_name }}</span>
      <el-button v-if="$can('approval.task.view')" type="text" size="small" icon="el-icon-view"
        @click="$router.push('/approvals/tasks/' + row.approval_task_id)">查看审核进度</el-button>
    </section>
    <section class="pr-cash-card evidence">
      <div class="pr-section">付款事项与回执凭证</div>
      <div v-if="meta.permissions.view && row.post_to_ledger">
        <span class="pr-pill green">已过账流水 #{{ row.ledger_movement_id }}</span>
      </div>
      <strong>{{ row.title }}</strong>
      <div v-if="row.attachments.voucher.length">
        <div class="pr-hint">申请人上传的业务凭证图片<template v-if="meta.permissions.view">（点击放大）</template></div>
        <payment-attachments v-if="meta.permissions.view" readonly :files="row.attachments.voucher" />
        <div v-else>{{ fileNames(row.attachments.voucher) }}</div>
      </div>
      <div v-if="row.return_reason" class="pr-cash-alert">
        <strong>退回更换码/链原因</strong>{{ row.return_reason }}
      </div>
      <div v-if="row.reject_reason" class="pr-cash-alert danger">
        <strong>驳回原因</strong>{{ row.reject_reason }}
      </div>
      <div v-if="row.pay_remark">付款备注&emsp;{{ row.pay_remark }}</div>
      <div v-if="row.attachments.receipt.length" class="receipt">
        <b>付款回执截图</b>
        <template v-if="meta.permissions.view">
          <div class="pr-hint">申请人可直接下载发给商家排产或核对</div>
          <payment-attachments :files="row.attachments.receipt" readonly download />
        </template>
        <div v-else>{{ fileNames(row.attachments.receipt) }}</div>
      </div>
      <span v-else class="pr-hint">暂无付款回执截图</span>
      <div v-if="row.attachments.invoice.length">
        <div class="pr-hint">电子发票</div>
        <payment-attachments v-if="meta.permissions.view" :files="row.attachments.invoice" readonly download />
        <div v-else>{{ fileNames(row.attachments.invoice) }}</div>
      </div>
      <div v-if="row.invoice_remark">归属调整说明&emsp;{{ row.invoice_remark }}</div>
    </section>

    <template v-if="ding">
      <section class="pr-cash-card ding-card">
        <div class="pr-section">钉钉原单与收款信息</div>
        <div v-if="!ding.payee" class="pr-hint">此单同步时未保存原单收款信息。</div>
        <dl class="pr-grid ding-fields">
          <div v-for="field in dingFields" :key="field.label" :class="{ 'pr-wide': field.wide }">
            <dt>{{ field.label }}</dt>
            <dd>
              <span>{{ field.value || '未填写' }}</span>
              <button v-if="field.copy" type="button" class="ding-copy" :title="'复制' + field.label"
                @click="copyField(field.copy, field.label)"><i class="el-icon-document-copy" />复制</button>
            </dd>
          </div>
        </dl>

        <template v-if="expenseItems.length">
          <h4>报销明细（{{ expenseItems.length }} 笔）</h4>
          <div v-if="multipleRecipients" class="pr-hint">涉及多位收款人或多个账户，请按明细逐笔核对。</div>
          <table class="pr-table expenses">
            <thead><tr><th>报销类别</th><th>费用明细</th><th>收款人 / 账户</th><th>金额（{{ row.currency }}）</th></tr></thead>
            <tbody>
              <tr v-for="(item, index) in expenseItems" :key="index">
                <td data-label="报销类别">{{ item.category || '—' }}</td>
                <td data-label="费用明细">{{ item.detail || '—' }}</td>
                <td data-label="收款信息">
                  <div v-if="item.recipient.length">
                    <div v-for="field in item.recipient" :key="field.label" class="ding-recipient">
                      <span><small>{{ field.label }}</small>{{ field.value }}</span>
                      <button v-if="field.copy" type="button" class="ding-copy el-icon-document-copy"
                        :title="'复制' + field.label" :aria-label="'复制' + field.label"
                        @click="copyField(field.copy, field.label)" />
                    </div>
                  </div>
                  <span v-else>—</span>
                </td>
                <td data-label="金额">{{ item.amount }}</td>
              </tr>
            </tbody>
          </table>
        </template>

        <template v-if="ding.attachments && ding.attachments.length">
          <h4>钉钉原单附件清单（{{ ding.attachments.length }} 份）</h4>
          <div v-for="(file, index) in ding.attachments" :key="index" class="ding-file">
            <i class="el-icon-paperclip" />
            <span>{{ file.file_name || ('附件 ' + (index + 1)) }}</span>
            <span class="pr-hint">{{ file.file_type }} {{ fileSize(file.file_size) }}</span>
          </div>
        </template>
        <details v-if="dingFormFields.length">
          <summary>全部表单字段（{{ dingFormFields.length }} 项）</summary>
          <dl class="pr-grid ding-fields">
            <div v-for="(field, index) in dingFormFields" :key="index">
              <dt>{{ field.name }}</dt>
              <dd>{{ field.value }}</dd>
            </div>
          </dl>
        </details>
      </section>

      <section class="pr-cash-card ding-card">
        <div class="pr-section">钉钉审批进度</div>
        <ol v-if="ding.approval_flow && ding.approval_flow.length" class="timeline">
          <li v-for="step in ding.approval_flow" :key="step.step_no">
            <div class="ding-step">
              <strong>{{ step.step_no }}. {{ step.operator_name || step.operator_dingtalk_userid || '未知成员' }}</strong>
              <span v-if="step.operator_erp_user_id" class="pr-pill green">
                已绑定 ERP<template v-if="step.operator_erp_name && step.operator_erp_name !== step.operator_name"> · {{ step.operator_erp_name }}</template>
              </span>
              <span v-else class="pr-pill">未绑定 ERP</span>
              <span class="pr-pill">{{ step.action_label || step.action_type }}</span>
              <span v-if="step.result_label" class="pr-pill" :class="resultTone(step.result)">{{ step.result_label }}</span>
              <time v-if="step.operated_at">北京时间 {{ step.operated_at }}</time>
              <time v-else-if="step.result === 'PENDING' && step.task_create_time">待办发起 {{ step.task_create_time }}</time>
            </div>
            <div v-if="step.cc_users && step.cc_users.length" class="pr-hint">抄送给 {{ ccNames(step.cc_users) }}</div>
            <div v-if="step.remark" class="ding-opinion">{{ step.remark }}</div>
          </li>
        </ol>
        <div v-else class="pr-hint">{{ row.status === 'pending_approval' ? '等待钉钉返回审批节点' : '此单未保存钉钉原始审批记录。' }}</div>
      </section>
    </template>

    <section v-if="row.refunds.length" class="pr-cash-card">
      <div class="pr-section">退款 / 差额退回记录</div>
      <div v-for="refund in row.refunds" :key="refund.id" class="refund">
        <strong>退回 {{ money(refund.refund_amount, row.currency) }}</strong>
        <span v-if="meta.permissions.view && refund.post_to_ledger" class="pr-pill green">已过账流水 #{{ refund.ledger_movement_id }}</span>
        （<template v-if="meta.permissions.view && refund.refund_account_name">退入 {{ refund.refund_account_name }} · </template>{{ refund.refunded_at }} · {{ refund.operator_name }}）
        <div v-if="row.currency !== refund.base_currency && refund.base_refund_amount != null" class="pr-hint">
          折合 {{ money(refund.base_refund_amount, refund.base_currency) }}
        </div>
        <div>{{ refund.refund_reason }}</div>
        <template v-if="refund.refund_proof_ids.length">
          <payment-attachments v-if="meta.permissions.view" :files="proofs(refund)" readonly download />
          <div v-else>{{ fileNames(proofs(refund)) }}</div>
        </template>
      </div>
    </section>

    <section class="pr-cash-card">
      <div class="pr-section">全链路流转日志</div>
      <ol class="timeline">
        <li v-for="log in row.logs" :key="log.id">
          <time>
            {{ log.created_at }}<template v-if="log.operator_name"> · {{ log.operator_name }}</template><template v-if="approvalLogs[log.action]"> · {{ approvalLogs[log.action] }}</template>
          </time>
          <div>{{ log.content }}</div>
          <template v-if="log.action === 'invoice'">
            <div v-for="change in invoiceChanges(log.meta_json)" :key="change" class="pr-hint">{{ change }}</div>
          </template>
        </li>
      </ol>
    </section>

    <div slot="footer" class="pr-cash-group detail-actions">
      <el-button v-if="actions.includes('reject')" class="pr-cash-danger" @click="$emit('action', 'reject')">驳回申请</el-button>
      <el-button v-if="actions.includes('withdraw')" class="pr-cash-danger" @click="$emit('action', 'withdraw')">撤回申请</el-button>
      <el-button v-if="actions.includes('invoice')" class="pr-cash-soft" @click="$emit('action', 'invoice')">
        修改发票归属 / 上传发票
      </el-button>
      <el-button v-if="actions.includes('refund')" class="pr-cash-warn" @click="$emit('action', 'refund')">登记退款</el-button>
      <el-button v-if="actions.includes('fix')" type="success" @click="$emit('action', 'fix')">更换新码/新链接</el-button>
      <el-button v-if="actions.includes('pay')" type="success" @click="$emit('action', 'pay')">立即去付款</el-button>
      <el-button @click="$emit('close')">关闭</el-button>
    </div>
  </payment-request-frame>
</template>

<script>
import PaymentRequestFrame from './PaymentRequestFrame.vue'
import PaymentAttachments from './PaymentAttachments.vue'
import { requestProps, copyField } from './cashier'
import { money } from './payment'
import { approvalStatusText } from '../../approval/approvalDisplay'

const invoiceFields = {
  invoice_type: '票种', invoice_status: '开票状态', invoice_no: '发票号', invoice_remark: '归属调整说明'
}

// 占位符只在收款资料中标记，保留原值，避免把真实的零税额等表单内容当成缺失值。
function recipientField(label, value) {
  const text = String(value ?? '').trim()
  if (/^(?:0|00|1|11|无|-|—)$/.test(text)) return { label, value: text + '（疑似占位）' }
  return { label, value: text, copy: text }
}

function recipientFields(source) {
  return [
    recipientField('收款人', source.payee_name),
    recipientField('开户行', source.bank_name),
    recipientField('银行账户', source.bank_account)
  ]
}

export default {
  name: 'PaymentRequestDetailDialog',
  components: { PaymentRequestFrame, PaymentAttachments },
  props: requestProps,
  data: () => ({
    approvalLogs: { submit_approval: '提交审批', approval_approve: '审批通过', approval_reject: '审批驳回' }
  }),
  computed: {
    approvalTone() {
      return { PENDING: 'amber', APPROVED: 'green', REJECTED: 'red' }[this.row.approval_task_status]
    },
    ding() {
      if (!this.meta?.permissions?.view) return null
      const payload = this.row.payload_json || {}
      return payload.dingtalk || (this.row.source_type === 'dingtalk' ? payload : null)
    },
    dingFormFields() {
      const fields = [...(this.ding?.form_fields || [])]
      const items = this.ding?.expense_items || []
      items.forEach((item, index) => {
        for (const field of item.form_fields || []) {
          fields.push({ name: '明细 ' + (index + 1) + ' · ' + field.name, value: field.value })
        }
      })
      return fields
    },
    expenseItems() {
      return (this.ding?.expense_items || []).map(item => ({
        category: item.category, detail: item.detail,
        amount: item.amount == null || item.amount === '' ? '—' : money(item.amount, this.row.currency),
        recipient: recipientFields(item).filter(field => field.value)
      }))
    },
    multipleRecipients() {
      const items = this.ding?.expense_items || []
      return ['payee_name', 'bank_account'].some(key => new Set(items.map(item => item[key]).filter(Boolean)).size > 1)
    },
    dingFields() {
      const { payee, payment_method, create_time, finish_time } = this.ding || {}
      const fields = []
      if (payee) {
        // 汇总值可能包含多个账号，复制操作只提供给下方逐笔核对的原始字段。
        fields.push(...recipientFields(payee).map(field => this.multipleRecipients ? { ...field, copy: null } : field))
        fields.push(recipientField('钉钉付款方式 / 付款账号', payment_method))
        if (payee.bank_remark) fields.push({ ...recipientField('收款账号及开户行', payee.bank_remark), wide: true })
        if (payee.pay_date) fields.push({ label: '支付日期', value: payee.pay_date })
      }
      if (create_time) fields.push({ label: '钉钉发起时间（北京时间）', value: create_time })
      if (finish_time) fields.push({ label: payee ? '审批完成时间（北京时间）' : '原同步记录完成时间', value: finish_time })
      if (payee) {
        const extra = {
          project: '项目', customer: '客户', supplier: '供应商', product: '商品',
          tax_amount: '税额（' + this.row.currency + '）', record_time: '入账时间', remark: '备注'
        }
        Object.keys(extra).forEach(key => {
          if (payee[key] != null && payee[key] !== '') fields.push({ label: extra[key], value: payee[key], wide: key === 'remark' })
        })
      }
      return fields
    }
  },
  methods: {
    money, copyField, approvalStatusText,
    // 审批只读权限覆盖原单，不扩展付款附件的预览和下载权限。
    fileNames(files) {
      return files.map(file => file.original_name || '附件').join('、')
    },
    fileSize(value) {
      const size = Number(value)
      if (!Number.isFinite(size) || size <= 0) return ''
      if (size < 1024) return size + ' B'
      if (size < 1024 * 1024) return (size / 1024).toFixed(1) + ' KB'
      return (size / (1024 * 1024)).toFixed(1) + ' MB'
    },
    ccNames(users) {
      return users.map(user => user.operator_name || user.operator_dingtalk_userid || '未知成员').join('、')
    },
    resultTone(result) {
      return { AGREE: 'green', REFUSE: 'red', REFUSED: 'red', REDIRECTED: 'amber', PENDING: 'amber' }[result]
    },
    proofs(refund) {
      // 附件按父单分组，必须再按日志对应的退款 ID 过滤，避免多笔退款的凭证混在一起。
      return this.row.attachments.refund_proof.filter(file => refund.refund_proof_ids.includes(file.id))
    },
    invoiceChanges({ before = {}, after = {}, added_invoice_ids: ids = [] }) {
      const changes = Object.keys(after).filter(key => invoiceFields[key]).map(key =>
        invoiceFields[key] + '　' + (before[key] || '—') + ' → ' + (after[key] || '—')
      )
      if (ids.length) changes.push('新增 ' + ids.length + ' 份发票附件')
      return changes
    }
  }
}
</script>

<style scoped>
.detail-actions {
  justify-content: flex-end;
}
.approval, .evidence, .refund {
  overflow-wrap: anywhere;
}
.pr-dialog .approval .el-button {
  margin-left: auto;
  color: #008b4b;
}
.evidence {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.evidence > strong {
  font-size: 14px;
}
.evidence .pr-hint {
  margin-bottom: 6px;
}
.receipt {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  padding: 10px 14px;
  border-radius: 8px;
  color: #008b4b;
}
.refund {
  padding: 8px 10px;
  background: #f5f3ff;
  border: 1px solid #ddd6fe;
  border-radius: 7px;
  font-size: 12.5px;
  margin-top: 8px;
}
.refund > div {
  color: #475569;
  margin-top: 4px;
}
.timeline {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding-left: 14px;
  border-left: 2px solid #e2e8f0;
  margin: 12px 0 0 6px;
  list-style: none;
}
.timeline li {
  position: relative;
  font-size: 12.5px;
}
.timeline li::before {
  content: '';
  position: absolute;
  left: -20px;
  top: 4px;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #008b4b;
  border: 2px solid #fff;
  box-shadow: 0 0 0 1px #008b4b;
  box-sizing: border-box;
}
.timeline time {
  font-size: 11px;
  color: #64748b;
}
.ding-card, .ding-card * {
  box-sizing: border-box;
  min-width: 0;
  overflow-wrap: anywhere;
}
.ding-card .ding-fields {
  margin: 0;
  gap: 10px 20px;
}
.ding-fields dt, .ding-recipient small {
  display: block;
  color: #64748b;
  font-size: 11.5px;
}
.ding-fields dd, .ding-recipient {
  display: flex;
  align-items: center;
  gap: 5px;
  margin: 2px 0 0;
  font-weight: 500;
  white-space: pre-wrap;
}
.ding-recipient + .ding-recipient {
  margin-top: 6px;
}
.ding-copy {
  flex: none;
  padding: 3px 4px;
  background: none;
  border: 0;
  border-radius: 4px;
  cursor: pointer;
  white-space: nowrap;
  color: #008b4b;
  font-size: 12px;
}
.ding-copy:hover, .ding-copy:focus-visible {
  background: #f0fdf4;
  color: #00763f;
}
.ding-copy i {
  margin-right: 2px;
}
.ding-card h4, .ding-card details {
  margin: 14px 0 6px;
  padding-top: 10px;
  border-top: 1px solid #f1f5f9;
}
.ding-card summary {
  color: #008b4b;
  font-weight: 600;
  cursor: pointer;
}
.ding-card details[open] summary {
  margin-bottom: 10px;
}
.expenses {
  table-layout: fixed;
  font-size: 12.5px;
}
.ding-card .expenses th, .ding-card .expenses td {
  padding: 7px;
  vertical-align: top;
}
.expenses th:first-child {
  width: 19%;
}
.ding-card .expenses th:last-child, .ding-card .expenses td:last-child {
  width: 20%;
  text-align: right;
  font-weight: 600;
}
.ding-file {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) minmax(0, max-content);
  align-items: center;
  gap: 6px;
  padding: 4px 0;
  font-size: 12.5px;
}
.ding-step {
  display: flex;
  align-items: center;
  gap: 5px;
  flex-wrap: wrap;
  margin-bottom: 4px;
}
.ding-step time {
  margin-left: auto;
  font-size: 12px;
}
.ding-opinion {
  margin-top: 5px;
  padding: 6px 10px;
  background: #f8fafc;
  border-radius: 5px;
  white-space: pre-wrap;
}
@container pr-dialog (max-width: 650px) {
  .ding-card .expenses, .ding-card .expenses tbody {
    display: block;
  }
  .ding-card .expenses thead {
    display: none;
  }
  .ding-card .expenses tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    padding: 8px 0;
    border-bottom: 1px solid #f1f5f9;
  }
  .ding-card .expenses td, .ding-card .expenses td:last-child {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 10px;
    width: 100%;
    padding: 0;
    border: none;
  }
  .ding-card .expenses td::before {
    content: attr(data-label);
    color: #64748b;
    font-weight: 400;
    text-align: left;
  }
  .ding-step time {
    flex-basis: 100%;
  }
  .ding-file {
    grid-template-columns: auto minmax(0, 1fr);
  }
  .ding-file .pr-hint {
    grid-column: 2;
  }
}
</style>
