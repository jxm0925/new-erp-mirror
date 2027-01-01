<template>
  <el-dialog
    class="pr-overlay" custom-class="pr-dialog pr-cash-frame"
    :visible="true" width="1040px" append-to-body :lock-scroll="false"
    :close-on-click-modal="false" :before-close="close"
  >
    <div slot="title" class="pr-cash-heading">
      <span class="el-dialog__title">{{ paying ? '出纳付款处理' : '付款申请详情' }}</span>
      <button type="button" title="复制单号" class="pr-pill green" @click="copyField(row.request_no, '单号')">
        {{ row.request_no }}
      </button>
      <span v-if="paying" class="pr-pill">
        {{ channel }}<template v-if="row.platform_name && channel !== row.platform_name"> · {{ row.platform_name }}</template>
      </span>
      <span v-else :class="['pr-pill', tones[row.status]]">{{ statusLabel(row.status) }}</span>
      <slot name="navigation" />
    </div>

    <div class="cash-split">
      <aside>
        <div class="amount-hero">
          <div class="hero-label">
            <span>{{ paying ? '申请付款金额' : '申请总额' }}</span>
            <span :class="['pr-pill', tones[paying ? row.status : row.channel]]">
              {{ paying ? statusLabel(row.status) : channel }}
            </span>
          </div>
          <div class="hero-amount">{{ money(row.amount, row.currency) }}</div>
          <div v-if="row.currency !== row.base_currency && row.base_amount != null" class="pr-hint">
            申请时折合 {{ money(row.base_amount, row.base_currency) }}
          </div>
          <div v-if="Number(row.refunded_amount)" class="hero-refund">
            已登记退回 {{ money(row.refunded_amount, row.currency) }} · 净实付 {{ money(subtractMoney(row.paid_amount, row.refunded_amount), row.currency) }}
          </div>
        </div>

        <div v-if="paying && row.duplicate_warnings.length" class="pr-cash-alert">
          <strong><i class="el-icon-warning-outline" /> 近 7 天相似付款，请核对后再支付</strong>
          <div v-for="item in row.duplicate_warnings" :key="item.id" class="similar">
            <b>{{ item.request_no }} · {{ money(item.amount, item.currency) }}</b>
            <div>{{ item.applicant_name }} · {{ item.created_at }} · {{ statusLabel(item.status) }}</div>
          </div>
        </div>

        <dl>
          <template v-if="!paying">
            <dt>单据来源</dt><dd>{{ row.source_type === 'dingtalk' ? '钉钉同步' : 'ERP 申请' }}</dd>
            <template v-if="row.dingtalk_template_name"><dt>钉钉模板</dt><dd>{{ row.dingtalk_template_name }}</dd></template>
          </template>
          <dt>申请人</dt>
          <dd>{{ row.applicant_name }}<template v-if="row.department_name">（{{ row.department_name }}）</template></dd>
          <dt>提交时间</dt><dd>{{ row.created_at }}</dd>
          <template v-if="Number(row.is_urgent)">
            <dt>加急截止</dt><dd class="deadline">{{ row.urgent_deadline }}<div v-if="row.urgent_reason">{{ row.urgent_reason }}</div></dd>
          </template>
          <dt>付款主体</dt><dd>{{ row.payment_entity }}</dd>
          <dt>费用类别</dt><dd>{{ row.expense_category }}</dd>
          <dt>业务归属</dt><dd>{{ row.related_label || '—' }}</dd>
          <template v-if="row.paid_at">
            <dt>实际支付</dt>
            <dd>
              <b>{{ money(row.paid_amount, row.currency) }}</b>
              <div v-if="row.currency !== row.base_currency && row.base_paid_amount != null" class="pr-hint">
                折合 {{ money(row.base_paid_amount, row.base_currency) }}
              </div>
            </dd>
            <template v-if="meta.permissions && meta.permissions.view && row.pay_account_name">
              <dt>出款账户</dt><dd>{{ row.pay_account_name }}</dd>
            </template>
            <dt>付款时间</dt><dd>{{ row.paid_at }}</dd>
            <template v-if="meta.permissions && meta.permissions.view && row.paid_by_name">
              <dt>付款人</dt><dd>{{ row.paid_by_name }}</dd>
            </template>
          </template>
          <dt>发票归属</dt>
          <dd>
            {{ row.invoice_entity || row.payment_entity }} · {{ row.invoice_type }}
            <template v-if="row.invoice_type !== row.invoice_status">（{{ row.invoice_status }}）</template>
            <el-button v-if="actions.includes('invoice')" type="text" :disabled="busy" @click="$emit('action', 'invoice')">
              {{ paying ? '修改' : '修改归属' }}
            </el-button>
            <div v-if="row.invoice_no" class="pr-hint">{{ row.invoice_no }}</div>
          </dd>
          <dt>回执要求</dt>
          <dd><b v-if="Number(row.need_receipt)">申请人需要付款截图</b><template v-else>常规记账</template></dd>
        </dl>

        <template v-if="paying">
          <section class="pr-cash-card">
            <strong>付款事项说明</strong>
            <div>{{ row.title }}</div>
          </section>
          <section v-if="row.attachments.voucher.length" class="pr-cash-card">
            <strong>业务凭证图片（点击放大核对）</strong>
            <payment-attachments :files="row.attachments.voucher" readonly />
          </section>
        </template>
      </aside>
      <div class="cash-workspace"><slot /></div>
    </div>
    <template slot="footer"><slot name="footer" /></template>
  </el-dialog>
</template>

<script>
import PaymentAttachments from './PaymentAttachments.vue'
import { requestProps, copyField } from './cashier'
import { money, statusLabel, subtractMoney, tones } from './payment'

export default {
  name: 'PaymentRequestFrame',
  components: { PaymentAttachments },
  props: { ...requestProps, paying: Boolean, busy: Boolean },
  data: () => ({ tones }),
  computed: {
    channel() { return this.meta.channels[this.row.channel] || this.row.channel }
  },
  methods: {
    money, statusLabel, subtractMoney, copyField,
    close() { if (!this.busy) this.$emit('close') }
  }
}
</script>

<style scoped>
button.pr-pill {
  cursor: pointer;
  font-family: inherit;
}
.cash-split {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}
.cash-split > aside, .cash-workspace {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
  padding: 20px;
}
.cash-split > aside {
  background: #f8fafc;
  border-bottom: 1px solid #edf1f5;
}
.cash-workspace {
  padding: 20px 24px;
  gap: 16px;
}
.cash-split > aside > *, .cash-workspace > *, dd {
  min-width: 0;
}
.amount-hero {
  background: white;
  border: 1px solid #bbf7d0;
  border-radius: 10px;
  padding: 14px 16px;
}
.hero-label {
  font-size: 12px;
  color: #64748b;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}
.hero-amount {
  overflow-wrap: anywhere;
  font-size: 28px;
  font-weight: 800;
  color: #008b4b;
  margin-top: 4px;
  letter-spacing: -0.5px;
}
.hero-refund, .deadline {
  font-size: 12px;
  color: #dc2626;
  font-weight: 600;
}
.similar + .similar {
  border-top: 1px solid #fde68a;
  margin-top: 5px;
  padding-top: 5px;
}
dl {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: 9px 12px;
  font-size: 12.5px;
  margin: 0;
}
dt {
  color: #64748b;
}
dd {
  margin: 0;
  text-align: right;
  font-weight: 500;
}
dd b, dd .el-button {
  color: #008b4b;
}
dd .el-button {
  padding: 0 3px;
  font-size: 11.5px;
}
aside .pr-cash-card {
  padding: 12px;
  line-height: 1.55;
}
aside strong {
  display: block;
  font-size: 12px;
  color: #475569;
  margin-bottom: 6px;
}
@media (min-width: 1181px) {
  @container pr-dialog (min-width: 941px) {
    .pr-cash-frame .cash-split {
      grid-template-columns: min(31%, 320px) minmax(0, 1fr);
      min-height: min(540px, 60vh);
    }
    .pr-cash-frame .cash-split > aside {
      border-bottom: none;
      border-right: 1px solid #edf1f5;
    }
  }
}
@container pr-dialog (max-width: 780px) {
  .pr-cash-frame .cash-split > aside, .pr-cash-frame .cash-workspace {
    padding: 12px;
  }
  .pr-cash-frame .hero-amount {
    font-size: 23px;
  }
}
</style>
