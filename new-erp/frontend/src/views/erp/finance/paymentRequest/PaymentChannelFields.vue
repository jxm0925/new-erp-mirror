<template>
  <div>
    <template v-if="draft.channel === 'link' || draft.channel === 'token'">
      <div class="pr-section">2. 粘贴代付链接 / 口令（自动识别平台、金额并实时生成二维码）</div>
      <payment-share v-model="draft.payload_json" :channel="draft.channel"
        @platform="draft.platform_name = $event" @amount="draft.amount = $event">
        <div class="pr-field">
          <label>识别平台</label>
          <el-input v-model.trim="draft.platform_name" maxlength="60" placeholder="自动识别或手填" />
        </div>
        <div class="pr-field">
          <label>付款金额 ({{ currency }}) <b>*</b></label>
          <el-input v-model.trim="draft.amount" inputmode="decimal" maxlength="19" placeholder="自动识别或手填" />
        </div>
      </payment-share>
    </template>

    <template v-else-if="draft.channel === 'qrcode'">
      <div class="pr-section">2. 上传商家收款码 / 公众号认证码</div>
      <div class="pr-grid">
        <div class="pr-field">
          <label>收款码图片（必填，支持 Ctrl+V 粘贴） <b>*</b></label>
          <payment-attachments v-model="draft.pay_qrcode_ids" :disabled="disabled" type="pay_qrcode" :limit="3" label="上传收款码" @busy="$emit('busy', $event)" />
        </div>
        <div class="field-stack">
          <div class="pr-field">
            <label>付款金额 ({{ currency }}) <b>*</b></label>
            <el-input v-model.trim="draft.amount" inputmode="decimal" maxlength="19" placeholder="请输入准确金额" />
          </div>
          <div class="pr-field">
            <label>收款方名称 / 备注</label>
            <el-input v-model.trim="payload.payee_hint" maxlength="255" placeholder="例如：临沂保温制品厂 / 公众号认证" />
          </div>
        </div>
      </div>
    </template>

    <payment-reimburse-fields v-else-if="draft.channel === 'reimburse'" :currency="currency" :meta="meta" :items="payload.items" @refresh="$emit('refresh')" />

    <template v-else-if="draft.channel === 'phone'">
      <div class="channel-head">
        <div class="pr-section">2. 勾选需要充值的工作手机号 / 宽带</div>
        <el-button v-if="meta.permissions.phone_book" size="mini" @click="manage = true">维护号码簿</el-button>
      </div>
      <payment-create-picker ref="phones" v-model="payload.phones" :currency="currency" :base-currency="meta.base_currency" />
      <payment-request-phone-book-dialog v-if="manage" :meta="meta" @close="manage = false" @refresh="reloadPhones" />
    </template>

    <template v-else-if="draft.channel === 'platform'">
      <div class="pr-section">2. 平台推广充值 / 店铺续费信息</div>
      <div class="pr-grid three">
        <div class="pr-field">
          <label>平台名称 <b>*</b></label>
          <el-select v-model="draft.platform_name" filterable allow-create default-first-option placeholder="请选择或输入平台">
            <el-option v-for="name in platforms" :key="name" :value="name" :label="name" />
          </el-select>
        </div>
        <div class="pr-field">
          <label>店铺 / 投放账号 <b>*</b></label>
          <el-input v-model.trim="payload.account_name" maxlength="160" />
        </div>
        <div class="pr-field">
          <label>充值金额 ({{ currency }}) <b>*</b></label>
          <el-input v-model.trim="draft.amount" inputmode="decimal" maxlength="19" />
        </div>
      </div>
      <div class="pr-grid">
        <div class="pr-field">
          <label>充值方式</label>
          <el-input v-model.trim="payload.pay_way" maxlength="80" placeholder="例如：支付宝扫码充值" />
        </div>
        <div class="pr-field">
          <label>支付二维码（选填）</label>
          <payment-attachments v-model="draft.pay_qrcode_ids" :disabled="disabled" type="pay_qrcode" :limit="3" label="上传支付码" @busy="$emit('busy', $event)" />
        </div>
      </div>
    </template>

    <template v-else-if="draft.channel === 'bank'">
      <div class="channel-head">
        <div class="pr-section">2. 对公 / 银行卡收款账户</div>
        <el-button size="mini" icon="el-icon-search" @click="choosing = true">从 ERP 供应商档案带出</el-button>
      </div>
      <div class="pr-grid three">
        <div class="pr-field">
          <label>收款户名 <b>*</b></label>
          <el-input v-model.trim="payload.payee_name" maxlength="160" placeholder="公司全称或个人姓名" />
        </div>
        <div class="pr-field">
          <label>开户银行 <b>*</b></label>
          <el-input v-model.trim="payload.bank_name" maxlength="160" placeholder="例如：中国银行青岛王台支行" />
        </div>
        <div class="pr-field">
          <label>银行账号 <b>*</b></label>
          <el-input v-model.trim="payload.bank_account" maxlength="120" placeholder="对公账号或银行卡号" />
        </div>
      </div>
      <div class="pr-grid">
        <div class="pr-field">
          <label>联行号（选填）</label>
          <el-input v-model.trim="payload.cnaps" maxlength="60" placeholder="12位联行号" />
        </div>
        <div class="pr-field">
          <label>打款金额 ({{ currency }}) <b>*</b></label>
          <el-input v-model.trim="draft.amount" inputmode="decimal" maxlength="19" placeholder="请输入打款金额" />
        </div>
      </div>
      <el-dialog v-if="choosing" class="pr-overlay" custom-class="pr-dialog" width="780px" title="选择供应商"
        append-to-body :lock-scroll="false" :visible="true" :close-on-click-modal="false" @close="choosing = false">
        <payment-create-picker suppliers @pick="applySupplier" />
        <div slot="footer"><el-button @click="choosing = false">取消</el-button></div>
      </el-dialog>
    </template>

    <template v-else-if="draft.channel === 'petty'">
      <div class="pr-section">2. 备用金 / 部门零用金预支</div>
      <div class="pr-grid">
        <div class="pr-field">
          <label>领用人 / 微信账号 <b>*</b></label>
          <el-input v-model.trim="payload.payee_name" maxlength="160" />
        </div>
        <div class="pr-field">
          <label>预支金额 ({{ currency }}) <b>*</b></label>
          <el-input v-model.trim="draft.amount" inputmode="decimal" maxlength="19" />
        </div>
      </div>
    </template>
  </div>
</template>

<script>
import PaymentShare from './PaymentShare.vue'
import PaymentAttachments from './PaymentAttachments.vue'
import PaymentRequestPhoneBookDialog from './PaymentRequestPhoneBookDialog.vue'
import PaymentReimburseFields from './PaymentReimburseFields.vue'
import PaymentCreatePicker from './PaymentCreatePicker.vue'

export default {
  name: 'PaymentChannelFields',
  components: { PaymentShare, PaymentAttachments, PaymentRequestPhoneBookDialog, PaymentReimburseFields, PaymentCreatePicker },
  props: {
    currency: { type: String, required: true },
    disabled: Boolean,
    draft: { type: Object, required: true },
    meta: { type: Object, required: true }
  },
  data() {
    return {
      platforms: ['1688 推广充值', '1688 店铺续费', '巨量引擎推广', '微信公众号认证'],
      choosing: false,
      manage: false
    }
  },
  computed: {
    payload() { return this.draft.payload_json }
  },
  methods: {
    applySupplier(supplier) {
      // 无权获取账户或新供应商缺少字段时必须清空上一家的银行信息，防止户名与账号错配。
      this.payload.payee_name = supplier.supplier_name
      this.payload.bank_name = supplier.bank_name || ''
      this.payload.bank_account = supplier.bank_account || ''
      this.payload.cnaps = ''
      this.choosing = false
    },
    reloadPhones() {
      this.$refs.phones.load(1)
      this.$emit('refresh')
    }
  }
}
</script>

<style scoped>
.pr-section { margin-bottom: 12px; }
.channel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 12px;
}
.channel-head .pr-section { margin: 0; }
.field-stack {
  display: grid;
  gap: 10px;
  grid-template-columns: minmax(0, 1fr);
}
.pr-field b { color: #ef4444; }
.pr-grid.three {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin-bottom: 10px;
}
@media (max-width: 780px) {
  .pr-grid.three { grid-template-columns: minmax(0, 1fr); }
}
</style>
