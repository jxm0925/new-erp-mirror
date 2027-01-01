<template>
  <el-dialog
    :visible="true" :title="'手动调整年假 · ' + person.user_name" width="560px" custom-class="att-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')"
  >
    <div class="annual-calc" :class="{ 'is-danger': balance < 0 }" aria-live="polite">
      <div><span class="att-muted">{{ year }} 年全年应享</span><strong>{{ person.full_year_entitlement }} 天</strong></div>
      <div><span class="att-muted">已休（含统筹）</span><strong>{{ used }} 天</strong></div>
      <div><span class="att-muted">调整后剩余</span><strong>{{ balance == null ? '—' : balance + ' 天' }}</strong></div>
    </div>
    <el-form size="small" label-position="top" :disabled="saving || uncertain || !canManage" @submit.native.prevent>
      <el-form-item label="调整方向与天数" required>
        <div class="att-toolbar">
          <el-radio-group v-model="direction" aria-label="调整方向">
            <el-radio-button :label="1">增加（+）</el-radio-button>
            <el-radio-button :label="-1">扣减（-）</el-radio-button>
          </el-radio-group>
          <el-input v-model.trim="amount" aria-label="调整天数" inputmode="decimal" placeholder="0.01 至 30">
            <template slot="append">天</template>
          </el-input>
        </div>
        <div v-if="!validAmount" class="att-warning" role="alert">请填 0.01 至 30 天，最多保留两位小数。</div>
        <div v-else class="att-muted">调整前剩余 {{ person.full_year_remain }} 天</div>
      </el-form-item>
      <el-form-item label="调整原因" required>
        <el-input v-model="reason" type="textarea" :rows="3" maxlength="300" show-word-limit placeholder="请填写本次调整的原因" />
      </el-form-item>
    </el-form>
    <div v-if="failure" class="att-warning" role="alert">{{ failure }}</div>
    <template slot="footer">
      <span class="att-muted">每笔调整均记入年假变动流水。</span>
      <el-button size="small" :disabled="saving" @click="$emit('close')">{{ uncertain ? '关闭' : '取消' }}</el-button>
      <el-button v-if="canManage" size="small" type="success" :loading="saving" :disabled="!validAmount || !reason.trim()"
        @click="submit">{{ uncertain ? '重试原请求' : '确认保存' }}</el-button>
    </template>
  </el-dialog>
</template>

<script>
import { adjustAnnualLeave } from '@/api/erp/attendance'
import { safeUuid } from '@/utils/id'

export default {
  name: 'AttendanceAnnualAdjustDialog',
  props: {
    person: { type: Object, required: true },
    year: { type: Number, required: true },
    canManage: Boolean
  },
  data() {
    return { direction: 1, amount: '1', reason: '', requestId: safeUuid(), saving: false, uncertain: false, failure: '' }
  },
  computed: {
    validAmount() {
      return /^(?:\d+|\d*\.\d{1,2})$/.test(this.amount) && Number(this.amount) >= 0.01 && Number(this.amount) <= 30
    },
    used() {
      return Number((Number(this.person.used_daily) + Number(this.person.used_plan)).toFixed(2))
    },
    balance() {
      if (!this.validAmount) return null
      // 对齐后台流水的小数位和负数半入规则，避免负余额遇到 0.05 天时方向相反。
      const cents = Math.round(this.person.full_year_remain * 100) + this.direction * Math.round(this.amount * 100)
      return this.person.decimals === 1 ? Math.sign(cents) * Math.round(Math.abs(cents) / 10) / 10 : cents / 100
    }
  },
  methods: {
    async submit() {
      if (!this.canManage || this.saving || !this.validAmount || !this.reason.trim()) return
      this.saving = true
      this.failure = ''
      try {
        const result = await adjustAnnualLeave({
          user_legacy_id: this.person.user_legacy_id, year: this.year, request_id: this.requestId,
          change_days: this.direction * Number(this.amount), reason: this.reason.trim()
        })
        this.$message.success(this.person.user_name + ' 的年假已调整，余额 ' + result.summary.full_year_remain + ' 天')
        this.$emit('saved')
        this.$emit('close')
      } catch (error) {
        // 响应丢失时锁定原表单，同一次调账只能用同一请求号重试。重新打开弹窗才是新的一笔。
        this.uncertain = this.uncertain || !error.response || error.response.status >= 500
        this.failure = this.uncertain ? '暂时无法确认结果，可重试原请求，或关闭后先核对年假变动流水。' : error.userMessage
        if (this.uncertain) this.$emit('uncertain')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.el-form {
  margin-top: 14px;
}

.el-form-item {
  margin-bottom: 12px;
}

.el-form-item ::v-deep .el-form-item__label {
  padding: 0;
}

.el-input {
  width: 150px;
  max-width: 100%;
}

.el-form-item .att-warning {
  margin-top: 8px;
  line-height: 1.5;
}

.el-dialog__footer .att-muted {
  margin-right: auto;
}

@media (max-width: 500px) {
  .el-dialog__footer .att-muted,
  .el-input {
    width: 100%;
  }
}
</style>
