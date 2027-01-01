<template>
  <div>
    <div class="line-header">
      <div class="pr-section">2. 员工垫付明细（支持多笔合并自动求和，默认带出个人预存收款码）</div>
      <el-button size="mini" icon="el-icon-plus" :disabled="items.length >= 200" @click="add">添加一笔明细</el-button>
    </div>
    <table class="create-lines">
      <thead>
        <tr><th>事项说明</th><th class="related-col">关联客户/订单（选填）</th><th class="amount-col">金额 ({{ currency }})</th><th class="action-col">操作</th></tr>
      </thead>
      <tbody>
        <tr v-for="(item, index) in items" :key="index">
          <td data-label="事项说明"><el-input v-model.trim="item.desc" size="small" maxlength="255" placeholder="请输入事项说明" /></td>
          <td data-label="关联客户/订单"><el-input v-model.trim="item.related" size="small" maxlength="255" placeholder="如：丁丽丽客户" /></td>
          <td :data-label="'金额 (' + currency + ')'"><el-input v-model.trim="item.amount" size="small" inputmode="decimal" maxlength="19" /></td>
          <td data-label="操作"><el-button type="text" class="remove" :disabled="items.length === 1" @click="items.splice(index, 1)">删除</el-button></td>
        </tr>
      </tbody>
    </table>
    <div class="payee-row">
      <template v-if="payee">
        <span><i class="el-icon-check" /> 自动带出当前登录人预存收款方式</span>
        <strong v-if="payee.payee_type === 'bank'">{{ payee.bank_name }} · {{ payee.bank_account }}</strong>
        <strong v-else>{{ payee.payee_type === 'wechat_qr' ? '微信收款码' : '支付宝收款码' }}</strong>
        <payment-attachments v-if="payee.qr_attachment" :files="[payee.qr_attachment]" readonly />
      </template>
      <span v-else class="pr-hint">尚未设置个人收款方式</span>
      <el-button type="text" icon="el-icon-edit" @click="editing = true">{{ payee ? '修改收款方式' : '设置个人收款码' }}</el-button>
    </div>
    <payment-request-my-payee-dialog v-if="editing" :meta="meta" @close="editing = false" @saved="onSaved" />
  </div>
</template>

<script>
import { emptyLine } from './createForm'
import PaymentRequestMyPayeeDialog from './PaymentRequestMyPayeeDialog.vue'
import PaymentAttachments from './PaymentAttachments.vue'

export default {
  name: 'PaymentReimburseFields',
  components: { PaymentRequestMyPayeeDialog, PaymentAttachments },
  props: {
    currency: { type: String, required: true },
    meta: { type: Object, required: true },
    items: { type: Array, required: true }
  },
  data() {
    return { editing: false, payee: this.meta.my_payee }
  },
  methods: {
    add() {
      if (this.items.length < 200) this.items.push(emptyLine())
    },
    onSaved(data) {
      this.payee = data
      this.editing = false
      this.$emit('refresh')
    }
  }
}
</script>

<style scoped src="./createLines.css"></style>
<style scoped>
.line-header,
.payee-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.line-header {
  justify-content: space-between;
  margin-bottom: 12px;
}
.line-header .pr-section { margin: 0; }
.payee-row {
  margin-top: 10px;
  font-size: 12px;
  color: #008b4b;
  font-weight: 600;
  overflow-wrap: anywhere;
}
.payee-row .file-wall { width: 60px; }
.related-col { width: 200px; }
.amount-col { width: 130px; }
.action-col { width: 66px; }
.remove:not(.is-disabled) { color: #ef4444; }
</style>
