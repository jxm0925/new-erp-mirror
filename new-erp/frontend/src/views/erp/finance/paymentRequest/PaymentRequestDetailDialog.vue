<template>
  <payment-request-frame
    :row="row" :meta="meta" :actions="actions"
    @action="$emit('action', $event)" @close="$emit('close')"
  >
    <section class="pr-cash-card evidence">
      <div class="pr-section">付款事项与回执凭证</div>
      <strong>{{ row.title }}</strong>
      <div v-if="row.attachments.voucher.length">
        <div class="pr-hint">申请人上传的业务凭证图片（点击放大）</div>
        <payment-attachments readonly :files="row.attachments.voucher" />
      </div>
      <div v-if="row.return_reason" class="pr-cash-alert">
        <strong>退回更换码/链原因</strong>{{ row.return_reason }}
      </div>
      <div v-if="row.reject_reason" class="pr-cash-alert danger">
        <strong>财务驳回原因</strong>{{ row.reject_reason }}
      </div>
      <div v-if="row.pay_remark">付款备注　{{ row.pay_remark }}</div>
      <div v-if="row.attachments.receipt.length" class="receipt">
        <b>付款回执截图</b>
        <div class="pr-hint">申请人可直接下载发给商家排产或核对</div>
        <payment-attachments :files="row.attachments.receipt" readonly download />
      </div>
      <span v-else class="pr-hint">暂无付款回执截图</span>
      <div v-if="row.attachments.invoice.length">
        <div class="pr-hint">电子发票</div>
        <payment-attachments :files="row.attachments.invoice" readonly download />
      </div>
      <div v-if="row.invoice_remark">归属调整说明　{{ row.invoice_remark }}</div>
    </section>

    <section v-if="row.refunds.length" class="pr-cash-card">
      <div class="pr-section">退款 / 差额退回记录</div>
      <div v-for="refund in row.refunds" :key="refund.id" class="refund">
        <strong>退回 {{ money(refund.refund_amount) }}</strong>
        （退入 {{ refund.refund_account_name }} · {{ refund.refunded_at }} · {{ refund.operator_name }}）
        <div>{{ refund.refund_reason }}</div>
        <payment-attachments v-if="refund.refund_proof_ids.length" :files="proofs(refund)" readonly download />
      </div>
    </section>

    <section class="pr-cash-card">
      <div class="pr-section">全链路流转日志</div>
      <ol class="timeline">
        <li v-for="log in row.logs" :key="log.id">
          <time>{{ log.created_at }} · {{ log.operator_name }}</time>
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
import { requestProps } from './cashier'
import { money } from './payment'

const invoiceFields = {
  invoice_type: '票种', invoice_status: '开票状态', invoice_no: '发票号', invoice_remark: '归属调整说明'
}

export default {
  name: 'PaymentRequestDetailDialog',
  components: { PaymentRequestFrame, PaymentAttachments },
  props: requestProps,
  methods: {
    money,
    proofs(refund) {
      // 附件按父单分组，必须再按日志对应的退款 ID 过滤，避免多笔退款的凭证混在一起。
      return this.row.attachments.refund_proof.filter(file => refund.refund_proof_ids.includes(file.id))
    },
    invoiceChanges({ before, after, added_invoice_ids: ids }) {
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
</style>
