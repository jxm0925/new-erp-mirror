<template>
  <el-dialog class="pr-overlay" custom-class="pr-dialog" append-to-body style="--pr-width: 560px" :visible="true"
    title="个人收款码" :lock-scroll="false" :close-on-click-modal="false" :before-close="close">
    <div v-if="failed" class="pr-hint">个人收款资料读取失败 <el-button type="text" @click="load">重新加载</el-button></div>
    <div v-else v-loading="loading || saving" class="pr-grid">
      <div class="pr-field pr-wide">
        <label>员工垫付收款方式 <b>*</b></label>
        <el-select v-model="type" :disabled="busy" @change="switchType">
          <el-option v-for="(name, key) in types" :key="key" :label="name" :value="key" />
        </el-select>
      </div>
      <template v-if="type === 'bank'">
        <div class="pr-field">
          <label>开户银行 <b>*</b></label>
          <el-input v-model.trim="bankName" maxlength="160" placeholder="请输入开户银行" />
        </div>
        <div class="pr-field">
          <label>银行账号 <b>*</b></label>
          <el-input v-model.trim="account" maxlength="120" placeholder="请输入本人银行账号" />
        </div>
      </template>
      <div v-else-if="!loading" class="pr-field pr-wide">
        <label>{{ types[type] }} <b>*</b></label>
        <payment-attachments :key="type" v-model="qrIds" type="user_payee_qr" :limit="1" :disabled="saving"
          :label="'上传' + types[type]" @busy="busy = $event" />
      </div>
      <div class="pr-field pr-wide">
        <label>备注（选填）</label>
        <el-input v-model.trim="remark" maxlength="255" type="textarea" :rows="2" />
      </div>
    </div>
    <div slot="footer">
      <el-button @click="close">取消</el-button>
      <el-button type="success" :loading="saving" :disabled="loading || failed || busy" @click="save">保存收款方式</el-button>
    </div>
  </el-dialog>
</template>

<script>
import { getMyPaymentPayee, saveMyPaymentPayee } from '@/api/erp/paymentRequests'
import PaymentAttachments from './PaymentAttachments.vue'

export default {
  name: 'PaymentRequestMyPayeeDialog',
  components: { PaymentAttachments },
  props: { meta: { type: Object, required: true } },
  data() {
    return {
      types: { wechat_qr: '微信收款码', alipay_qr: '支付宝收款码', bank: '银行卡' },
      type: 'wechat_qr',
      bankName: '',
      account: '',
      remark: '',
      qrIds: [],
      original: null,
      loading: true,
      saving: false,
      failed: false,
      busy: false
    }
  },
  created() {
    this.load()
  },
  methods: {
    close() {
      if (!this.saving) this.$emit('close')
    },
    async load() {
      this.loading = true
      this.failed = false
      try {
        const { data } = await getMyPaymentPayee()
        if (this._isDestroyed) return
        this.original = data.data
        if (this.original) {
          this.type = this.original.payee_type
          this.switchType()
          this.bankName = this.original.bank_name || ''
          this.account = this.original.bank_account || ''
          this.remark = this.original.remark || ''
        }
      } catch (error) {
        if (this._isDestroyed) return
        this.failed = true
        this.$message.error(error.userMessage || '无法读取个人收款资料')
      } finally {
        this.loading = false
      }
    },
    switchType() {
      // 微信、支付宝的码图不可随类型切换而沿用，防止保存到错误的付款渠道。
      const previous = this.original
      this.qrIds = previous && previous.payee_type === this.type && previous.qr_attachment
        ? [previous.qr_attachment.id] : []
    },
    async save() {
      if (this.saving || this.loading || this.busy || this.failed) return
      const payload = { payee_type: this.type, remark: this.remark }
      if (this.type === 'bank') {
        if (!this.bankName || !this.account) return this.$message.warning('请输入开户银行和银行账号')
        payload.bank_name = this.bankName
        payload.bank_account = this.account
      } else {
        if (!this.qrIds.length) return this.$message.warning('请上传个人收款码')
        payload.qr_attachment_id = this.qrIds[0]
      }
      this.saving = true
      try {
        const { data } = await saveMyPaymentPayee(payload)
        if (this._isDestroyed) return
        this.$message.success('已保存个人收款方式')
        this.$emit('saved', data.data)
      } catch (error) {
        if (this._isDestroyed) return
        this.$message.error(error.userMessage || '保存收款方式失败')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.pr-field b {
  color: #ef4444;
}
</style>
