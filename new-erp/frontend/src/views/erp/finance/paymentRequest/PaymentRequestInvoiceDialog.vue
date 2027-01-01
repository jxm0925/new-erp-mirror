<template>
  <el-dialog
    class="pr-overlay" custom-class="pr-dialog" style="--pr-width: 580px" :visible="true" append-to-body
    :lock-scroll="false" :close-on-click-modal="false" :before-close="close"
  >
    <div slot="title" class="pr-cash-heading">
      <span class="el-dialog__title">发票归属调整与收票管理</span>
      <span class="pr-pill green">财务可随时改抬头与票种</span>
    </div>
    <div class="pr-grid" :inert="saving ? '' : null">
      <div class="pr-cash-summary pr-wide">
        单号 <strong>{{ row.request_no }}</strong> · 付款主体 <strong>{{ row.payment_entity }}</strong><br />
        付款事项 {{ row.title }} ·
        <template v-if="row.paid_amount != null">净付金额 <b>{{ money(subtractMoney(row.paid_amount, row.refunded_amount), row.currency) }}</b></template>
        <template v-else>申请金额 <b>{{ money(row.amount, row.currency) }}</b></template>
      </div>
      <div class="pr-field">
        <label>发票抬头归属（财务可改）<span class="pr-cash-required">*</span></label>
        <el-select v-model="form.invoice_entity" filterable allow-create default-first-option placeholder="请选择或输入发票抬头">
          <el-option v-for="name in entities" :key="name" :value="name" :label="name" />
        </el-select>
      </div>
      <div class="pr-field">
        <label>开票票种要求（财务可改）<span class="pr-cash-required">*</span></label>
        <el-select v-model="form.invoice_type" @change="syncStatus">
          <el-option v-for="name in meta.invoice_types" :key="name" :value="name" :label="name" />
        </el-select>
      </div>
      <div class="pr-field">
        <label>当前开票状态</label>
        <el-select v-model="form.invoice_status" :disabled="exempt">
          <el-option v-for="name in statuses" :key="name" :value="name" :label="name" />
        </el-select>
      </div>
      <div class="pr-field">
        <label>电子发票号码（收票时填）</label>
        <el-input v-model.trim="form.invoice_no" maxlength="120" placeholder="请输入发票号" />
      </div>
      <div class="pr-field pr-wide">
        <label>财务归属调整说明（写入操作日志，选填）</label>
        <el-input v-model.trim="form.invoice_remark" maxlength="255" placeholder="例如按实际入账主体调整发票抬头" />
      </div>
      <div v-if="existing.length" class="pr-field pr-wide">
        <label>已归档电子发票（{{ existing.length }} / 10）</label>
        <payment-attachments readonly download :files="existing" />
      </div>
      <div v-if="existing.length < 10" class="pr-field pr-wide">
        <label>上传电子发票 PDF / 图片（选填）</label>
        <payment-attachments v-model="ids" type="invoice" :disabled="saving" :limit="10 - existing.length" label="选择发票文件" @busy="uploading = $event" />
      </div>
    </div>
    <div slot="footer" class="pr-cash-footer">
      <el-button :disabled="busy" @click="close">取消</el-button>
      <div class="pr-cash-group">
        <el-button class="pr-cash-soft" :disabled="busy" @click="save(false)">仅保存归属调整</el-button>
        <el-button type="success" :disabled="exempt || busy" @click="save(true)">保存并标记已收票</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { updatePaymentRequestInvoice } from '@/api/erp/paymentRequests'
import PaymentAttachments from './PaymentAttachments.vue'
import { requestProps, saveRequest } from './cashier'
import { money, subtractMoney } from './payment'

export default {
  name: 'PaymentRequestInvoiceDialog',
  components: { PaymentAttachments },
  props: requestProps,
  data() {
    const row = this.row
    return {
      saving: false, uploading: false, ids: [],
      form: {
        invoice_entity: row.invoice_entity || row.payment_entity || this.meta.default_payment_entity || '', invoice_type: row.invoice_type,
        invoice_status: row.invoice_status, invoice_no: row.invoice_no || '', invoice_remark: row.invoice_remark || ''
      }
    }
  },
  computed: {
    existing() { return this.row.attachments.invoice },
    entities() {
      // 旧抬头保留在原单中，即使付款主体已停用，财务也能继续收票。
      return [...new Set([...(this.meta.payment_entities || []), this.row.payment_entity, this.row.invoice_entity].filter(Boolean))]
    },
    exempt() { return this.form.invoice_type === '无需开票' },
    statuses() { return this.meta.invoice_statuses.filter(name => (name === '无需开票') === this.exempt) },
    busy() { return this.saving || this.uploading }
  },
  methods: {
    money, subtractMoney,
    close() { if (!this.busy) this.$emit('close') },
    syncStatus() {
      if (this.exempt) this.form.invoice_status = '无需开票'
      else if (this.form.invoice_status === '无需开票') this.form.invoice_status = '待申请'
    },
    async save(received) {
      if (this.busy || !this.actions.includes('invoice') || (received && this.exempt)) return
      const entity = this.form.invoice_entity.trim()
      if (!entity || entity.length > 160) return this.$message.warning('请填写发票抬头，最多 160 字')
      // 只有新上传的草稿可绑定，已有附件重复提交会被服务端拒绝。
      const updated = await saveRequest(this, updatePaymentRequestInvoice, {
        ...this.form, invoice_entity: entity, invoice_status: received ? '已收票' : this.form.invoice_status,
        invoice_ids: this.ids
      }, received ? '已保存并标记已收票' : '已保存发票信息')
      if (updated) this.$emit('saved', updated)
    }
  }
}
</script>
