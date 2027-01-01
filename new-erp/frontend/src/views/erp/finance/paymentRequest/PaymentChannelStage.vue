<template>
  <section class="pay-stage">
    <div v-if="scan" class="scan-banner">
      <div>{{ qrFiles.length ? '请核对本次扫码付款金额' : '请核对本次充值金额' }}<b>{{ money(row.amount, row.currency) }}</b></div>
      <span class="pr-pill">{{ payload.qr_type || payload.pay_way || (qrFiles.length ? '扫码支付' : '平台充值') }}</span>
    </div>
    <div v-else class="pr-cash-footer stage-head">
      <div class="pr-section">{{ heading }}</div>
      <span v-if="deadline" class="pr-pill red">{{ deadline }} 前</span>
      <span v-else-if="channel === 'reimburse'" class="pr-pill green">{{ payee.user_name || row.applicant_name }}</span>
      <span v-else-if="channel === 'phone'" class="pr-pill green">点右侧按钮一键复制号码</span>
    </div>

    <div :class="{ 'qr-stage': qrFiles.length || qr }">
      <div v-if="qr || qrFiles.length" class="qr-card">
        <img v-if="qr" :src="qr" alt="代付链接二维码" />
        <payment-attachments v-else :files="qrFiles" readonly large />
        <div>{{ caption }}</div>
      </div>

      <div v-if="shared" class="field-list">
        <div class="pr-hint">
          <template v-if="channel === 'link'">{{ qr ? '已从分享文案中自动提取代付链接并生成高清二维码，无需转发微信群即可直接扫码付款。' : '请核对并打开代付链接。' }}</template>
          <template v-else>复制完整口令后打开手机淘宝 / 支付宝代付{{ qr ? '，或直接扫描二维码' : '' }}。</template>
        </div>
        <div v-if="qrFailed" class="pr-cash-alert">无法生成二维码，请核对原文。</div>
        <div class="token-box">{{ channel === 'link' ? payload.url : payload.token }}</div>
        <div class="pr-cash-group">
          <template v-if="channel === 'link'">
            <el-button size="small" class="pr-cash-soft" @click="copyField(payload.url, '代付链接')">一键复制链接</el-button>
            <el-button size="small" :disabled="!validUrl" @click="openUrl">浏览器打开链接</el-button>
          </template>
          <template v-else>
            <el-button size="small" type="success" @click="copyField(payload.token, '代付口令')">一键复制完整口令</el-button>
            <el-button v-if="payload.url" size="small" @click="copyField(payload.url, '短链网址')">仅复制短链</el-button>
          </template>
        </div>
      </div>

      <div v-else class="field-list">
        <template v-if="channel === 'reimburse'">
          <table>
            <thead><tr><th>#</th><th>费用明细与归属</th><th>金额</th></tr></thead>
            <tbody>
              <tr v-for="(item, index) in payload.items" :key="index">
                <td>{{ index + 1 }}</td>
                <td><strong>{{ item.desc }}</strong><div class="pr-hint">{{ item.related }}</div></td>
                <td>{{ money(item.amount, row.currency) }}</td>
              </tr>
            </tbody>
          </table>
          <div class="pr-cash-footer sum"><span>合并应转总额</span><b>{{ money(row.amount, row.currency) }}</b></div>
          <div v-if="!payee.bank_account && !qrFiles.length" class="pr-cash-alert">原单未留存收款信息，请先与申请人核实。</div>
        </template>

        <div v-for="field in fields" :key="field.label + field.value" class="copy-field">
          <div>
            <div class="copy-label">{{ field.label }}</div>
            <b :class="{ amount: field.amount }">{{ field.value }}</b>
            <b v-if="field.charge" class="charge">充 {{ money(field.charge, row.currency) }}</b>
          </div>
          <el-button
            v-if="field.copy" size="mini" class="pr-cash-soft"
            @click="copyField(field.copy, field.copyLabel || field.label)"
          >{{ field.button || '复制' }}</el-button>
        </div>
      </div>
    </div>
  </section>
</template>

<script>
import PaymentAttachments from './PaymentAttachments.vue'
import { copyField } from './cashier'
import { money } from './payment'
import { makeQr, isPaymentUrl } from './share'

export default {
  name: 'PaymentChannelStage',
  components: { PaymentAttachments },
  props: { row: { type: Object, required: true } },
  data: () => ({ qr: '', qrFailed: false }),
  computed: {
    channel() { return this.row.channel },
    payload() { return this.row.payload_json },
    shared() { return ['link', 'token'].includes(this.channel) },
    scan() { return ['qrcode', 'platform'].includes(this.channel) },
    validUrl() { return this.shared && this.payload.url && isPaymentUrl(this.payload.url) },
    deadline() { return Number(this.row.is_urgent) && this.shared ? this.row.urgent_deadline : '' },
    payee() { return this.payload.payee || {} },
    qrFiles() {
      if (this.scan) return this.row.attachments.pay_qrcode
      // 只使用随单冻结的附件，员工后来更换的个人收款方式不能覆盖原申请。
      if (this.channel === 'reimburse') {
        return this.row.attachments.user_payee_qr.filter(file => file.id === this.payee.qr_attachment_id)
      }
      return []
    },
    platform() {
      return ['代付链接', '电商口令'].includes(this.row.platform_name) ? '' : this.row.platform_name || ''
    },
    heading() {
      if (this.channel === 'link') return this.platform + '代付链接' + (this.qr ? ' · 扫码即付' : '')
      if (this.channel === 'token') return this.platform + '代付口令' + (this.qr ? ' + 自动短链二维码' : '')
      if (this.channel === 'reimburse') return '员工垫付合并报销' + (this.qrFiles.length ? ' · 扫码直转员工' : '')
      if (this.channel === 'phone') return '话费 / 宽带批量充值清单（共 ' + this.payload.phones.length + ' 个号码）'
      return '收款账户信息（逐项一键复制）'
    },
    caption() {
      if (this.channel === 'link') return (this.platform || '手机') + '扫码直接代付'
      if (this.channel === 'token') return '手机淘宝 / 支付宝扫码打开'
      if (this.channel === 'reimburse') return this.row.applicant_name + ' 的' + (this.payee.payee_type === 'wechat_qr' ? '微信' : '支付宝') + '收款码'
      return '高清收款码（点击可继续放大）'
    },
    fields() {
      const data = this.payload
      if (this.channel === 'phone') {
        return data.phones.map(phone => ({
          label: [phone.owner_name, phone.usage_label, phone.carrier].filter(Boolean).join(' · '),
          value: phone.phone_number, charge: phone.amount, copy: phone.phone_number,
          copyLabel: '号码', button: '复制号码'
        }))
      }
      const fields = []
      if (this.scan) {
        if (data.payee_hint) fields.push({ label: '收款方 / 商户说明', value: data.payee_hint })
        if (data.account_name) fields.push({
          label: '充值平台与投放账号', value: this.row.platform_name + ' · ' + data.account_name,
          copy: data.account_name, copyLabel: '平台账号', button: '复制账号'
        })
      } else {
        const employee = this.channel === 'reimburse'
        if (employee && !this.payee.bank_account) return []
        const { bank_name, bank_account, cnaps } = employee ? this.payee : data
        const name = employee ? this.payee.user_name : data.payee_name
        if (name) fields.push({ label: this.channel === 'petty' ? '领用人 / 账号' : '收款户名', value: name, copy: name })
        if (bank_name) fields.push({ label: '开户银行', value: bank_name, copy: bank_name })
        if (bank_account) fields.push({ label: '银行账号', value: bank_account, copy: bank_account.replace(/\s+/g, '') })
        if (cnaps) fields.push({ label: '联行号', value: cnaps, copy: cnaps })
      }
      fields.push({
        label: this.scan ? '实付核对金额' : '打款金额', amount: true, value: money(this.row.amount, this.row.currency),
        copy: this.row.amount, copyLabel: '金额', button: this.scan ? '复制金额' : '复制'
      })
      return fields
    }
  },
  watch: {
    'payload.url': {
      immediate: true,
      async handler(url) {
        this.qr = ''
        this.qrFailed = false
        if (!this.validUrl) return
        try {
          const qr = await makeQr(url)
          if (!this._isDestroyed && this.payload.url === url) this.qr = qr
        } catch {
          if (!this._isDestroyed && this.payload.url === url) this.qrFailed = true
        }
      }
    }
  },
  methods: {
    money, copyField,
    openUrl() {
      if (this.validUrl) window.open(this.payload.url, '_blank', 'noopener,noreferrer')
    }
  }
}
</script>

<style scoped>
.pay-stage {
  background: linear-gradient(180deg, #f8fafc 0%, #fff 100%);
  border: 1px solid #e2e8f0;
  border-radius: 11px;
  padding: 18px;
}
.stage-head {
  margin-bottom: 12px;
}
.stage-head .pr-section {
  margin: 0;
}
.scan-banner {
  background: linear-gradient(135deg, #008b4b 0%, #059669 100%);
  color: white;
  font-size: 12px;
  border-radius: 8px;
  padding: 10px 16px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
}
.scan-banner b {
  display: block;
  font-size: 24px;
  font-weight: 800;
}
.scan-banner span {
  background: rgba(255,255,255,0.18);
  border-color: rgba(255,255,255,0.3);
  color: white;
}
.qr-stage {
  display: grid;
  grid-template-columns: 204px minmax(0, 1fr);
  align-items: center;
  gap: 20px;
}
.qr-card {
  border: 1.5px solid #bbf7d0;
  border-radius: 12px;
  padding: 12px;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
  box-shadow: 0 4px 14px rgba(0, 139, 75, 0.08);
  background: white;
  font-size: 11.5px;
  font-weight: 600;
  color: #008b4b;
  text-align: center;
}
.qr-card img {
  width: 100%;
  max-width: 280px;
  margin: auto;
}
.token-box {
  background: #f0fdf4;
  border: 1px dashed #008b4b;
  border-radius: 8px;
  padding: 10px 12px;
  font: 12.5px/1.55 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  white-space: pre-wrap;
  word-break: break-all;
}
.field-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}
.copy-field {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 9px 12px;
  background: white;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.copy-field .el-button {
  flex-shrink: 0;
}
.copy-label {
  font-size: 11px;
  color: #64748b;
}
.charge {
  margin-left: 10px;
}
.charge, .amount, .sum b {
  color: #008b4b;
}
.sum b {
  font-size: 17px;
}
table {
  border-collapse: collapse;
  width: 100%;
  font-size: 12.5px;
  table-layout: fixed;
}
td, th {
  padding: 7px 8px;
  border-bottom: 1px solid #f1f5f9;
}
th {
  text-align: left;
  background: #f8fafc;
  color: #475569;
}
th:first-child {
  width: 15%;
}
th:last-child, td:last-child {
  width: 35%;
  text-align: right;
  font-weight: 700;
}
@media (max-width: 780px) {
  .pay-stage {
    padding: 10px;
  }
  .qr-stage {
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
  }
  .qr-card {
    width: 100%;
    max-width: 306px;
    justify-self: center;
  }
}
</style>
