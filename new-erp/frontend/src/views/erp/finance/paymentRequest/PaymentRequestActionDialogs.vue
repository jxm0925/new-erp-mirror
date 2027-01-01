<template>
  <el-dialog
    class="pr-overlay" custom-class="pr-dialog" style="--pr-width: 540px" :visible="true" append-to-body
    :title="title" :lock-scroll="false" :close-on-click-modal="false" :before-close="close"
  >
    <div v-if="action === 'refund'" class="pr-grid">
      <div class="pr-cash-summary pr-wide">
        原单 <strong>{{ row.request_no }}</strong> · {{ row.title }}<br />
        已付金额 <strong>{{ money(row.paid_amount, row.currency) }}</strong> · 剩余可退 <b>{{ money(remaining, row.currency) }}</b>
      </div>
      <div class="pr-field">
        <label>本次退回金额 ({{ row.currency }}) <span class="pr-cash-required">*</span></label>
        <el-input v-model.trim="amount" inputmode="decimal" maxlength="19" :disabled="saving" placeholder="请输入退款金额" />
      </div>
      <div class="pr-field">
        <label>资金退回账户 <span class="pr-cash-required">*</span></label>
        <payment-account v-model="account" :meta="meta" :currency="row.currency" :disabled="saving" @manual="manual = $event" />
      </div>
      <div class="pr-field pr-wide">
        <template v-if="row.post_to_ledger">
          <el-checkbox :value="!manual && postToLedger" :disabled="saving || manual"
            @change="postToLedger = $event">同步退回资金账户流水</el-checkbox>
          <span v-if="manual" class="pr-hint">手填账户名不过账资金流水</span>
        </template>
        <span v-else class="pr-hint">原付款单未过账，本次退款不自动变动资金账户余额</span>
      </div>
      <div class="pr-field pr-wide">
        <label>退款原因 <span class="pr-cash-required">*</span></label>
        <el-input v-model.trim="reason" :disabled="saving" maxlength="500" placeholder="请填写退款原因" />
      </div>
      <div class="pr-field pr-wide">
        <label>退款凭证（选填）</label>
        <payment-attachments v-model="ids" type="refund_proof" :disabled="saving" :limit="5" label="上传退款凭证" @busy="uploading = $event" />
      </div>
    </div>

    <div v-else-if="action === 'withdraw'" class="pr-cash-summary">
      确定撤回 <strong>{{ row.request_no }} · {{ row.title }}</strong>（{{ money(row.amount, row.currency) }}）吗？撤回后出纳无法再付款。
    </div>

    <div v-else-if="action === 'fix'" class="pr-grid" :inert="saving ? '' : null">
      <div class="pr-cash-alert pr-wide"><strong>出纳退回原因</strong>{{ row.return_reason }}</div>
      <div class="pr-field pr-wide">
        <label>{{ fixLabel }} <span class="pr-cash-required">*</span></label>
        <payment-share v-if="shared" v-model="share" :channel="row.channel" />
        <payment-attachments v-else v-model="ids" type="pay_qrcode" :disabled="saving" :limit="3" label="上传新收款码" @busy="uploading = $event" />
      </div>
    </div>

    <div v-else class="pr-grid">
      <div v-if="reject" class="pr-cash-alert danger pr-wide">
        驳回后该单将标记为「已驳回」并移出待付列表，不再付款。
        <template v-if="actions.includes('returnFix')">若只是收款码或链接失效，请改用「码/链失效，退回更新」。</template>
      </div>
      <div v-else class="pr-wide">退回后申请人可在原单直接替换新收款码或新代付链接，无需重新填写其他信息。</div>
      <div class="pr-field pr-wide">
        <label>{{ reject ? '常用驳回原因' : '快捷原因' }}</label>
        <div class="pr-cash-group">
          <el-button
            v-for="item in reasons" :key="item[0]" size="mini" :disabled="saving" round
            :class="{ 'pr-cash-soft': reason === item[1] }" @click="reason = item[1]"
          >{{ item[0] }}</el-button>
        </div>
      </div>
      <div class="pr-field pr-wide">
        <label>{{ reject ? '驳回原因' : '退回说明' }} <span class="pr-cash-required">*</span></label>
        <el-input v-model="reason" type="textarea" :rows="3" maxlength="500" :disabled="saving"
          :placeholder="reject ? '请填写明确驳回原因' : '请写明原因，方便申请人快速补传'" />
      </div>
    </div>

    <div slot="footer" class="pr-cash-footer">
      <div>
        <el-checkbox v-if="reject && row.next_pending_id" v-model="goNext" :disabled="saving">
          驳回后打开下一笔待付
        </el-checkbox>
      </div>
      <div class="pr-cash-group">
        <el-button :disabled="busy" @click="close">取消</el-button>
        <el-button :type="reject || action === 'withdraw' ? 'danger' : 'success'" :loading="saving"
          :disabled="uploading || !actions.includes(action)" @click="submit">{{ config.confirm }}</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { returnFixPaymentRequest, resubmitFixPaymentRequest, rejectPaymentRequest, withdrawPaymentRequest, createPaymentRequestRefund } from '@/api/erp/paymentRequests'
import PaymentAccount from './PaymentAccount.vue'
import PaymentAttachments from './PaymentAttachments.vue'
import PaymentShare from './PaymentShare.vue'
import { requestProps, saveRequest, accountFields } from './cashier'
import { money, subtractMoney, validAmount } from './payment'
import { isPaymentUrl } from './share'

const configs = {
  returnFix: { title: '码 / 链失效，退回申请人更新', confirm: '确认退回更新', submit: returnFixPaymentRequest, message: '已退回申请人更新' },
  reject: { title: '驳回付款申请', confirm: '确认驳回', submit: rejectPaymentRequest, message: '已驳回付款申请' },
  fix: { title: '原单更换新收款码 / 链接', confirm: '重新提交待付款', submit: resubmitFixPaymentRequest, message: '已重新提交待付款' },
  refund: { title: '登记退款 / 差额退回', confirm: '确认登记并通知会计', submit: createPaymentRequestRefund, message: '已登记退款' },
  withdraw: { title: '撤回付款申请', confirm: '确认撤回', submit: withdrawPaymentRequest, message: '已撤回付款申请' }
}

const returnReasons = [
  ['链接/码已过期', '代付链接/二维码已过期失效，请重新生成发来'],
  ['截图模糊扫不了', '收款码截图模糊无法识别，请发高清原图'],
  ['发错码/金额有误', '发错收款码/金额核对有误，请确认后重传']
]
const rejectReasons = [
  ['重复申请已付过', '重复申请，该笔款项此前已支付'],
  ['金额与凭证不符', '申请金额与凭证/明细核对不符，请核实后重提'],
  ['缺凭证/说明不清', '缺少必要凭证图片或用途说明不清，请补充后重提'],
  ['不在付款范围', '该笔费用不符合公司付款范围，不予支付']
]

export default {
  name: 'PaymentRequestActionDialogs',
  components: { PaymentAccount, PaymentAttachments, PaymentShare },
  props: { ...requestProps, action: { type: String, required: true }, autoNext: Boolean },
  data() {
    return {
      saving: false, uploading: false, goNext: this.autoNext,
      manual: false, postToLedger: !!this.row.post_to_ledger,
      share: { url: '', token: '' }, ids: [], amount: '', account: { id: null, name: '' },
      reason: this.action === 'returnFix' ? returnReasons[0][1] : ''
    }
  },
  computed: {
    config() { return configs[this.action] },
    title() {
      return ['reject', 'fix'].includes(this.action) ? this.config.title + '（' + this.row.request_no + '）' : this.config.title
    },
    reject() { return this.action === 'reject' },
    reasons() { return this.reject ? rejectReasons : returnReasons },
    shared() { return ['link', 'token'].includes(this.row.channel) },
    fixLabel() { return { link: '新代付链接', token: '新代付口令' }[this.row.channel] || '新收款码高清原图' },
    remaining() { return subtractMoney(this.row.paid_amount, this.row.refunded_amount) },
    busy() { return this.saving || this.uploading }
  },
  methods: {
    money,
    close() { if (!this.busy) this.$emit('close') },
    replacement() {
      if (!this.shared) {
        if (!this.ids.length) throw new Error('请上传新的收款码')
        return { pay_qrcode_ids: this.ids }
      }
      const field = this.row.channel === 'link' ? 'url' : 'token'
      const payload = { url: this.share.url.trim(), token: this.share.token.trim() }
      if (!payload[field] || payload[field] === this.row.payload_json[field]) throw new Error('请填写' + this.fixLabel)
      if (payload.url && !isPaymentUrl(payload.url)) throw new Error('请核对付款链接')
      return { payload_json: payload }
    },
    payload() {
      if (this.action === 'withdraw') return {}
      if (this.action === 'fix') return this.replacement()
      const reason = this.reason.trim()
      if (this.action === 'refund') {
        // 多次退款共用原单版本，退款上限以已实付扣累计退款计算。
        if (!validAmount(this.amount)) throw new Error('请填写大于零的退款金额，最多保留两位小数')
        if (subtractMoney(this.remaining, this.amount).startsWith('-')) throw new Error('退款金额超过剩余可退金额')
        if (!this.account.id && !this.account.name.trim()) throw new Error('请选择或填写资金退回账户')
        if (!reason) throw new Error('请填写退款原因')
        return {
          ...accountFields('refund', this.account), refund_amount: this.amount,
          post_to_ledger: !!this.account.id && this.postToLedger,
          refund_reason: reason, refund_proof_ids: this.ids
        }
      }
      if (!reason) throw new Error(this.reject ? '请填写驳回原因' : '请填写退回说明')
      return this.reject ? { reject_reason: reason } : { return_reason: reason }
    },
    async submit() {
      if (this.busy || !this.actions.includes(this.action)) return
      let data
      try {
        data = this.payload()
      } catch (error) {
        return this.$message.warning(error.message)
      }
      const updated = await saveRequest(this, this.config.submit, data, this.config.message)
      if (updated) this.$emit('saved', this.reject && this.goNext ? updated.next_pending_id : null)
    }
  }
}
</script>
