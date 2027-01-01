<template>
  <el-dialog
    :visible="true" :title="'中途离职年假折算 · ' + person.user_name" width="620px" custom-class="att-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')"
  >
    <div class="settlement">
      <div class="field">
        <label for="annual-resign-date" class="field-label">离职日期</label>
        <el-date-picker id="annual-resign-date" v-model="date" type="date" size="small" value-format="yyyy-MM-dd"
          :default-value="year + '-01-01'" :picker-options="picker" popper-class="att-popper"
          :placeholder="'请选择 ' + year + ' 年的日期'" :disabled="saving || !canManage" @change="preview" />
      </div>
      <div v-if="loading" v-loading="true" class="loading" element-loading-text="正在折算年假" />
      <div v-if="failure" class="att-warning" role="alert">
        {{ failure }}
        <el-button v-if="date && !loading" type="text" :disabled="saving" @click="preview">重新试算</el-button>
      </div>
      <template v-if="quote">
        <div class="annual-calc" :class="{ 'is-danger': quote.settlement_days < 0 }" aria-live="polite">
          <div><span class="att-muted">截至离职日应享</span><strong>{{ quote.full_year_entitlement }} 天</strong></div>
          <div><span class="att-muted">本年已休（含统筹）</span><strong>{{ used }} 天</strong></div>
          <div><span class="att-muted">{{ quote.settlement_label }}</span><strong>{{ Math.abs(quote.settlement_days) }} 天</strong></div>
        </div>
        <div v-if="quote.manual_adjust || quote.carryover_in" class="att-muted">
          手动调账 {{ quote.manual_adjust }} 天 · 上年顺延 {{ quote.carryover_in }} 天 · 顺延失效 {{ quote.carryover_expired }} 天
        </div>
        <div v-if="quote.social_missing" class="att-warning">累计社保月数待补录，请核对工龄与应享年假。</div>
        <div v-if="closed" class="att-warning">该员工本年度年假已结清，不能再次结算。</div>
        <div v-else-if="quote.conflicts.length" class="att-warning" role="alert">
          以下已入账假期超出离职日期，请先核对后再结算。
          <ul><li v-for="(item, index) in quote.conflicts" :key="index">{{ item }}</li></ul>
        </div>
        <template v-else>
          <div class="field">
            <label class="field-label" for="annual-confirm-days">最终确认天数</label>
            <div>
              <el-input id="annual-confirm-days" v-model.trim="days" size="small" :disabled="saving" aria-label="最终确认天数">
                <template slot="append">天</template>
              </el-input>
              <div class="att-muted">负数为扣回，正数为结清，0 为无需补扣。</div>
            </div>
          </div>
          <div v-if="!validDays" class="att-warning">请填写有效天数，最多六位整数、两位小数。</div>
          <div v-else-if="Number(days) !== quote.settlement_days" class="att-warning">
            已修改建议天数。入账后年假余额为 {{ balanceAfter }} 天，本年度将不能再次结算。
          </div>
          <div class="field">
            <label class="field-label" for="annual-resign-reason">结算备注</label>
            <el-input id="annual-resign-reason" v-model="reason" type="textarea" :rows="2" maxlength="300"
              show-word-limit :disabled="saving" placeholder="选填，可说明调整依据" />
          </div>
        </template>
      </template>
      <div class="att-muted">补休账本余额 <strong>{{ quote ? quote.comp_balance : person.comp_balance }} 天</strong>，单独核对。本次入账仅记录年假结算，不自动扣款。</div>
    </div>
    <template slot="footer">
      <el-button size="small" :disabled="saving" @click="$emit('close')">关闭</el-button>
      <el-button v-if="canManage" size="small" type="success" :loading="saving" :disabled="!canSubmit" @click="submit">
        确认离职结算
      </el-button>
    </template>
  </el-dialog>
</template>

<script>
import { commitAnnualLeaveResign, previewAnnualLeaveResign } from '@/api/erp/attendance'
import { today } from './records'

export default {
  name: 'AttendanceAnnualResignDialog',
  props: {
    person: { type: Object, required: true },
    year: { type: Number, required: true },
    canManage: Boolean
  },
  data() {
    const initial = this.person.resign_date || today()
    return {
      date: initial.startsWith(this.year + '-') && (!this.person.hire_date || initial >= this.person.hire_date) ? initial : null,
      quote: null, days: '', reason: '', loading: false, saving: false, serial: 0, failure: '',
      picker: {
        disabledDate: date => date.getFullYear() !== this.year ||
          !!this.person.hire_date && Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) < Date.parse(this.person.hire_date)
      }
    }
  },
  computed: {
    used() {
      return Number((this.quote.used_daily + this.quote.used_plan).toFixed(2))
    },
    validDays() {
      return /^[+-]?(?:\d+|\d*\.\d{1,2})$/.test(this.days) && Math.abs(Number(this.days)) <= 999999.99
    },
    closed() {
      return this.quote && (this.quote.year_closed || this.quote.resign_completed)
    },
    canSubmit() {
      return this.canManage && !this.loading && !this.saving && !this.failure && this.validDays &&
        !!this.quote && this.quote.resign_date === this.date && !this.closed && !this.quote.conflicts.length
    },
    balanceAfter() {
      return Number((this.quote.settlement_days - Number(this.days)).toFixed(2))
    }
  },
  created() {
    this.preview()
  },
  beforeDestroy() {
    this.serial++
  },
  methods: {
    async preview() {
      const serial = ++this.serial
      this.quote = null
      this.days = ''
      this.failure = ''
      this.loading = Boolean(this.canManage && this.date)
      if (!this.loading) return
      try {
        const quote = await previewAnnualLeaveResign(this.person.user_legacy_id, { resign_date: this.date, year: this.year })
        // 连续改日期时，较早返回的建议和版本不能套到另一个离职日。
        if (serial !== this.serial) return
        this.quote = quote
        this.days = String(quote.settlement_days)
      } catch (error) {
        if (serial === this.serial) this.failure = error.userMessage
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    async submit() {
      if (!this.canSubmit) return
      this.saving = true
      try {
        // 同时携带试算时的档案版号和最后一笔流水，拒绝覆盖期间发生的调账或工龄变化。
        const result = await commitAnnualLeaveResign(this.person.user_legacy_id, {
          year: this.year, resign_date: this.date, expected_version: this.quote.business_version,
          last_log_id: this.quote.last_log_id, settlement_days: Number(this.days), reason: this.reason.trim() || null
        })
        this.$message.success(result.already_settled ? '该笔离职结算已入账' : this.person.user_name + ' 的离职年假结算已入账')
        this.$emit('saved')
        this.$emit('close')
      } catch (error) {
        if (!error.response || error.response.status >= 500) {
          this.failure = '暂时无法确认入账结果，请重新试算或核对年假变动流水。'
          this.$emit('uncertain')
        } else {
          this.failure = error.userMessage
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.settlement {
  display: grid;
  gap: 14px;
  grid-template-columns: minmax(0, 1fr);
}

.field {
  display: grid;
  grid-template-columns: 112px minmax(0, 1fr);
  align-items: center;
  gap: 8px;
}

.field-label {
  font-weight: 600;
  color: #475569;
}

.field .el-input {
  width: 200px;
  max-width: 100%;
}

.field .att-muted {
  margin-top: 4px;
}

.loading {
  min-height: 90px;
}

ul {
  margin: 6px 0 0;
  padding-left: 18px;
}

@media (max-width: 780px) {
  .field {
    grid-template-columns: minmax(0, 1fr);
  }

  .field .el-input {
    width: 100%;
  }
}
</style>
