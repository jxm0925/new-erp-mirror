<template>
  <payment-request-frame
    :row="row" :meta="meta" :actions="actions" :busy="busy" paying
    @action="$emit('action', $event)" @close="$emit('close')"
  >
    <div slot="navigation" class="pr-cash-group">
      <el-button size="mini" :disabled="busy || !row.previous_pending_id" @click="$emit('navigate', row.previous_pending_id)">
        ← 上一笔待付
      </el-button>
      <el-button size="mini" :disabled="busy || !row.next_pending_id" @click="$emit('navigate', row.next_pending_id)">
        下一笔待付 →
      </el-button>
    </div>

    <payment-channel-stage :row="row" />
    <section class="pr-cash-card pr-grid">
      <div class="pr-section pr-wide">出纳付款登记与回执上传</div>
      <div class="pr-field">
        <label>出款资金账户 <span class="pr-cash-required">*</span></label>
        <payment-account v-model="account" :meta="meta" :disabled="saving" />
      </div>
      <div class="pr-field">
        <label>实际支付金额 (CNY) <span class="pr-cash-required">*</span></label>
        <el-input v-model.trim="amount" inputmode="decimal" maxlength="19" :disabled="saving" />
        <div v-if="diff === null" class="pr-hint pr-cash-required">请输入正数，最多保留两位小数</div>
        <div v-else-if="diff.startsWith('-')" class="pr-hint less">实付比申请少 {{ money(diff.slice(1)) }}（按实付入账）</div>
        <div v-else-if="diff !== '0.00'" class="pr-hint more">实付比申请多 {{ money(diff) }}，请核对是否含手续费</div>
        <div v-else class="pr-hint">实付金额与申请金额一致</div>
      </div>
      <div class="pr-field pr-wide">
        <label>付款备注</label>
        <el-input v-model.trim="remark" maxlength="500" :disabled="saving" placeholder="选填，可说明实际付款差额" />
      </div>
      <div class="pr-field pr-wide">
        <label>付款截图 / 电子回单
          <span v-if="Number(row.need_receipt)" class="pr-pill green">申请人需要此图发商家</span>
        </label>
        <payment-attachments v-model="receipts" type="receipt" :disabled="saving" :limit="5" label="上传付款截图" @busy="uploading = $event" />
      </div>
    </section>

    <div slot="footer" class="pr-cash-footer">
      <div class="pr-cash-group">
        <el-button v-if="actions.includes('returnFix')" class="pr-cash-warn" :disabled="busy" @click="$emit('action', 'returnFix')">
          码/链失效，退回更新
        </el-button>
        <el-button v-if="actions.includes('reject')" class="pr-cash-danger" :disabled="busy" @click="$emit('action', 'reject', autoNext)">
          驳回申请
        </el-button>
      </div>
      <div class="pr-cash-group">
        <el-checkbox v-model="autoNext" :disabled="saving">确认后自动打开下一笔</el-checkbox>
        <el-button :disabled="busy" @click="$emit('close')">取消</el-button>
        <el-button v-if="actions.includes('pay')" type="success" :disabled="uploading" :loading="saving" @click="submit">
          确认已付款并通知申请人
        </el-button>
      </div>
    </div>
  </payment-request-frame>
</template>

<script>
import { payPaymentRequest } from '@/api/erp/paymentRequests'
import PaymentRequestFrame from './PaymentRequestFrame.vue'
import PaymentChannelStage from './PaymentChannelStage.vue'
import PaymentAccount from './PaymentAccount.vue'
import PaymentAttachments from './PaymentAttachments.vue'
import { requestProps, saveRequest, accountFields } from './cashier'
import { money, subtractMoney, validAmount } from './payment'

export default {
  name: 'PaymentRequestPayDialog',
  components: { PaymentRequestFrame, PaymentChannelStage, PaymentAccount, PaymentAttachments },
  props: requestProps,
  data() {
    return {
      account: { id: null, name: '' }, amount: this.row.amount, remark: '', receipts: [],
      autoNext: true, saving: false, uploading: false
    }
  },
  computed: {
    diff() { return validAmount(this.amount) ? subtractMoney(this.amount, this.row.amount) : null },
    busy() { return this.saving || this.uploading }
  },
  methods: {
    money,
    async submit() {
      if (!this.actions.includes('pay') || this.busy) return
      if (!this.account.id && !this.account.name.trim()) return this.$message.warning('请选择或填写出款资金账户')
      if (this.diff === null) return this.$message.warning('请核对实付金额，最多保留两位小数')
      const updated = await saveRequest(this, payPaymentRequest, {
        ...accountFields('pay', this.account), paid_amount: this.amount,
        pay_remark: this.remark, receipt_ids: this.receipts
      }, '已登记付款 ' + money(this.amount))
      // 采用操作后的服务端队列，其他出纳可能已处理邻近单据。
      if (updated) this.$emit('saved', this.autoNext ? updated.next_pending_id : null)
    }
  }
}
</script>

<style scoped>
.pr-cash-card .pr-section {
  margin: 0;
}
.pr-hint.less {
  color: #008b4b;
}
.pr-hint.more {
  color: #b45309;
}
.pr-cash-group .el-checkbox {
  margin-right: 0;
}
</style>
