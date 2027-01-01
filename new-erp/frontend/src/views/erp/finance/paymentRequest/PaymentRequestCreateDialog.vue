<template>
  <el-dialog class="pr-overlay" custom-class="pr-dialog pr-create" width="1040px" :visible="true"
    append-to-body :lock-scroll="false" :close-on-click-modal="false" :before-close="close">
    <div slot="title" class="create-title">
      <span class="el-dialog__title">发起付款申请</span>
      <span class="match-hint">选择渠道后自动匹配必填项</span>
    </div>
    <div v-loading="saving" class="create-content">
      <div>
        <div class="pr-section">1. 选择付款渠道</div>
        <div class="channel-grid">
          <button v-for="(desc, channel) in channels" :key="channel" type="button"
            :aria-pressed="channel === draft.channel" :disabled="uploadingQr"
            class="channel-card" @click="selectChannel(channel)">
            <strong>{{ meta.channels[channel] }}</strong>
            <span>{{ desc }}</span>
          </button>
        </div>
      </div>

      <div class="create-card">
        <div class="currency-field">
          <label>付款币种</label>
          <el-select v-model="form.currency" :disabled="saving" size="small" placeholder="请选择币种" @change="changeCurrency">
            <el-option v-for="item in meta.currencies" :key="item.currency_code"
              :value="item.currency_code" :label="item.currency_code + ' · ' + item.currency_name" />
          </el-select>
        </div>
        <payment-channel-fields :key="draft.channel" :draft="draft" :meta="meta" :currency="form.currency" :disabled="saving"
          @busy="uploadingQr = $event" @refresh="$emit('refresh')" />
      </div>

      <div class="create-card">
        <div class="pr-section">3. 费用归属与开票要求</div>
        <div class="pr-grid form-columns">
          <div class="pr-field">
            <label>付款 / 开票主体 <b>*</b></label>
            <el-select v-model="form.payment_entity" filterable placeholder="请选择付款主体">
              <el-option v-for="item in meta.payment_entities" :key="item" :label="item" :value="item" />
            </el-select>
          </div>
          <div class="pr-field">
            <label>费用类别 <b>*</b></label>
            <el-select v-model="form.expense_category" filterable placeholder="请选择费用类别">
              <el-option v-for="item in meta.expense_categories" :key="item" :label="item" :value="item" />
            </el-select>
          </div>
          <div class="pr-field">
            <label>开票需求 <b>*</b></label>
            <el-select v-model="form.invoice_type">
              <el-option v-for="item in meta.invoice_types" :key="item" :value="item"
                :label="item === '无需开票' ? item : '需要' + item + '（提醒申请开票）'" />
            </el-select>
          </div>
          <div class="pr-field">
            <label>付款事项说明 <b>*</b></label>
            <el-input v-model.trim="form.title" maxlength="255" placeholder="例如：净水空间站用卡扣 / 客户货拉拉运费" />
          </div>
          <div class="pr-field">
            <label>关联客户 / 订单 / 采购单（选填）</label>
            <el-input v-model.trim="form.related_label" maxlength="255" placeholder="例如：客户 丁丽丽 / 采购单 PO2026122003" />
          </div>
          <div class="pr-field">
            <label>急迫程度与回执要求</label>
            <div class="create-flags">
              <el-checkbox v-model="form.is_urgent" @change="onUrgent">加急（设置失效/最晚付款时间）</el-checkbox>
              <el-checkbox v-model="form.need_receipt">需付款截图</el-checkbox>
            </div>
          </div>
        </div>
        <div v-if="form.is_urgent" class="urgent-panel">
          <div class="create-bar">
            <strong>加急付款时效设置（勾选加急后显示）</strong>
            <div class="presets">
              <el-button size="mini" @click="deadline(30)">30 分钟内</el-button>
              <el-button size="mini" @click="deadline(60)">1 小时内</el-button>
              <el-button size="mini" @click="deadline(120)">2 小时内</el-button>
              <el-button size="mini" @click="deadline(0, 17)">今日 17:00 前</el-button>
              <el-button size="mini" @click="deadline(0, 22)">今日 22:00 前</el-button>
            </div>
          </div>
          <div class="pr-grid">
            <div class="pr-field">
              <label>链接失效 / 最晚付款截止时间 <b>*</b></label>
              <el-date-picker v-model="form.urgent_deadline" type="datetime" format="yyyy-MM-dd HH:mm"
                value-format="yyyy-MM-dd HH:mm" popper-class="pr-date" placeholder="选择截止日期和时间" />
            </div>
            <div class="pr-field">
              <label>加急原因说明（选填）</label>
              <el-input v-model.trim="form.urgent_reason" maxlength="255" placeholder="例如：公众号认证码 30 分钟过期 / 司机现场等结运费" />
            </div>
          </div>
        </div>
      </div>

      <div class="create-card">
        <div class="create-bar">
          <div class="pr-section">4. 上传业务凭证 / 附件图片 <span class="pr-hint">（已传 {{ form.voucher_ids.length }} / 9 张）</span></div>
          <span class="pr-hint">运单照片、加油/购物小票、报价单、商品截图等（支持 Ctrl+V 粘贴）</span>
        </div>
        <payment-attachments v-model="form.voucher_ids" type="voucher" :limit="9" label="选择本地图片" :disabled="saving"
          :paste-default="draft.pay_qrcode_ids.length > 0" @busy="uploadingVoucher = $event" />
      </div>
    </div>
    <div slot="footer" class="create-bar">
      <div class="total">本单申请总额 <strong>{{ money(total || 0, form.currency) }}</strong></div>
      <div class="create-actions">
        <el-button @click="close">取消</el-button>
        <el-button type="success" :loading="saving" :disabled="uploadingQr || uploadingVoucher" @click="submit">提交付款申请</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { createPaymentRequest } from '@/api/erp/paymentRequests'
import { money } from './payment'
import { channelDescriptions, channelDraft, draftTotal, validateDraft, createPayload } from './createForm'
import PaymentAttachments from './PaymentAttachments.vue'
import PaymentChannelFields from './PaymentChannelFields.vue'

export default {
  name: 'PaymentRequestCreateDialog',
  components: { PaymentAttachments, PaymentChannelFields },
  props: { meta: { type: Object, required: true } },
  data() {
    return {
      channels: channelDescriptions,
      active: 'link',
      drafts: { link: channelDraft('link') },
      form: {
        currency: this.meta.base_currency,
        payment_entity: this.meta.default_payment_entity || '',
        expense_category: this.meta.default_expense_category || this.meta.expense_categories[0] || '',
        invoice_type: '普票',
        title: '',
        related_label: '',
        is_urgent: false,
        urgent_deadline: '',
        urgent_reason: '',
        need_receipt: true,
        voucher_ids: []
      },
      uploadingQr: false,
      uploadingVoucher: false,
      saving: false
    }
  },
  computed: {
    draft() { return this.drafts[this.active] },
    total() { return draftTotal(this.draft) }
  },
  methods: {
    money,
    changeCurrency() {
      // 号码簿的默认充值额按本位币维护，切换币种后由申请人按实际金额重新填写。
      this.drafts.phone?.payload_json.phones.forEach(item => { item.amount = '' })
    },
    close() {
      if (!this.saving) this.$emit('close')
    },
    selectChannel(channel) {
      // 切换渠道保留当前弹窗内的草稿，只有激活渠道能参与合计和提交。
      if (!this.drafts[channel]) this.$set(this.drafts, channel, channelDraft(channel))
      this.active = channel
    },
    onUrgent(checked) {
      if (checked && !this.form.urgent_deadline) this.deadline(120)
    },
    deadline(minutes, hour) {
      const date = new Date(Date.now() + minutes * 60000)
      if (hour) {
        date.setHours(hour, 0, 0, 0)
        if (date.getTime() <= Date.now()) {
          date.setDate(date.getDate() + 1)
          this.$message.info('今日时段已过，已选次日同一时刻，请核对截止时间')
        }
      }
      const pad = value => String(value).padStart(2, '0')
      this.form.urgent_deadline = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
    },
    async submit() {
      if (this.saving || this.uploadingQr || this.uploadingVoucher) return
      if (!this.meta.payment_entities.includes(this.form.payment_entity) || !this.meta.expense_categories.includes(this.form.expense_category)) {
        return this.$message.warning('请重新选择有效的付款主体和费用类别')
      }
      const message = validateDraft(this.draft, this.form)
      if (message) return this.$message.warning(message)
      // 创建接口没有可重放的幂等键。禁止并发提交，结果不明时提示先查单，不自动重试。
      this.saving = true
      try {
        const { data } = await createPaymentRequest(createPayload(this.draft, this.form))
        if (this._isDestroyed) return
        this.$message.success(data.data.status === 'pending_approval'
          ? '付款申请已提交，已进入审批中心审核' : '付款申请已提交，待财务付款')
        this.$emit('saved', data.data)
      } catch (error) {
        if (this._isDestroyed) return
        const errors = error.response?.data?.errors
        if (errors?.payment_entity || errors?.expense_category) this.$emit('refresh')
        this.$message.error(!error.response || error.response.status >= 500
          ? '提交结果未确认，请先核对申请列表，避免重复提交' : error.userMessage)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.create-title,
.create-flags,
.create-actions,
.presets,
.create-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.create-bar { justify-content: space-between; }
.currency-field {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 14px;
  font-weight: 600;
}
.currency-field .el-select {
  width: 178px;
  max-width: 100%;
}
.create-bar > *, .create-title > *, .create-content > *, .channel-card {
  min-width: 0;
}
.match-hint {
  padding: 3px 8px;
  border: 1px solid #bbf7d0;
  border-radius: 999px;
  background: #f0fdf4;
  font-size: 11.5px;
  font-weight: 600;
  color: #008b4b;
}
.create-content {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.create-card {
  padding: 14px 16px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: white;
}
.channel-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 9px;
  margin-top: 8px;
}
.channel-card {
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 10px 12px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #fff;
  font: inherit;
  overflow-wrap: anywhere;
  color: #64748b;
  font-size: 11px;
  text-align: left;
  cursor: pointer;
  transition: .15s;
}
.channel-card:hover {
  border-color: #bbf7d0;
  background: #f8fafc;
}
.channel-card strong {
  color: #1e293b;
  font-size: 13px;
}
.channel-card[aria-pressed="true"] {
  border-color: #008b4b;
  background: #f0fdf4;
  box-shadow: 0 0 0 1px #008b4b;
}
.channel-card[aria-pressed="true"] strong { color: #008b4b; }
.pr-grid.form-columns {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  margin-top: 12px;
}
.pr-field b { color: #ef4444; }
.create-flags {
  min-height: 34px;
  gap: 6px 12px;
}
.create-flags .el-checkbox {
  display: flex;
  align-items: center;
  min-width: 0;
  margin: 0;
}
.create-flags ::v-deep .el-checkbox__label {
  padding-left: 5px;
  white-space: normal;
  font-size: 12px;
}
.urgent-panel {
  margin-top: 12px;
  padding: 12px 14px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 9px;
  color: #b45309;
  font-size: 12.5px;
}
.urgent-panel .pr-grid { margin-top: 10px; }
.urgent-panel .pr-field label { color: #92400e; }
.urgent-panel .el-date-editor { width: 100%; }
.presets { gap: 6px; }
.create-bar .el-button + .el-button { margin-left: 0; }
.create-card > .create-bar { margin-bottom: 12px; }
.create-card > .file-wall {
  grid-template-columns: repeat(auto-fill, minmax(min(110px, 100%), 1fr));
}
.create-card ::v-deep .add-file span {
  white-space: nowrap;
}
.total {
  color: #64748b;
  font-size: 12.5px;
}
.total strong {
  color: #008b4b;
  font-size: 18px;
  font-variant-numeric: tabular-nums;
}
@container pr-dialog (max-width: 940px) {
  .pr-create .pr-grid.form-columns {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .pr-create .channel-card {
    padding: 9px;
  }
}
@container pr-dialog (max-width: 780px) {
  .pr-create .channel-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .pr-create .pr-grid.form-columns {
    grid-template-columns: minmax(0, 1fr);
  }
  .pr-create .create-card {
    padding: 12px;
  }
  .pr-create .create-actions {
    margin-left: auto;
    justify-content: flex-end;
  }
}
@container pr-dialog (max-width: 420px) {
  .pr-create .channel-grid, .pr-create .create-title {
    gap: 6px;
  }
  .pr-create .create-card, .pr-create .urgent-panel {
    padding: 9px;
  }
  .pr-create .create-bar .pr-section {
    flex-wrap: wrap;
    margin-bottom: 0;
  }
  .pr-create .presets .el-button {
    padding-inline: 7px;
  }
}
</style>
