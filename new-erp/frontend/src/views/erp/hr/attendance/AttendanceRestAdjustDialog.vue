<template>
  <el-dialog :visible="true" width="760px" custom-class="att-dialog" append-to-body :lock-scroll="false"
    title="调休 / 设休息日" :close-on-click-modal="false"
    :close-on-press-escape="!saving && !confirmation" :show-close="!saving" @close="$emit('close')">
    <el-form class="adjust-form" size="small" :disabled="blocked" @submit.native.prevent>
      <div>
        <div v-if="canCompany" class="scope" role="group" aria-label="生效范围">
          <button type="button" :disabled="saving || !!confirmation" :aria-pressed="company"
            @click="switchScope(true)">全公司统一生效</button>
          <button v-if="canDepartment" type="button" :disabled="saving || !!confirmation"
            :aria-pressed="!company" @click="switchScope(false)">仅本部门（{{ departmentName }}）</button>
        </div>
        <strong v-else>仅对 {{ departmentName }} 生效</strong>
        <div class="att-muted scope-note">
          {{ company ? '保存后立即对全公司所有部门生效（各部门单独设置的特例除外），同步更新公司作息日历。' : '仅对当前部门生效，优先于全公司日历。' }}
        </div>
      </div>
      <div class="att-toolbar brushes" role="group" aria-label="调整类型">
        <button v-for="(label, code) in modes" :key="code" type="button"
          :disabled="blocked" :aria-pressed="mode === code" @click="mode = code">{{ label }}</button>
        <el-input v-if="company" v-model="name" :class="{ 'name-hidden': mode !== 'holiday' }"
          :disabled="mode !== 'holiday'" size="small" maxlength="40" aria-label="放假名称" placeholder="放假名称，留空默认公司放假" />
      </div>
      <attendance-adjustment-calendar :key="serial" :initial-month="month" :initial-date="focusedDate"
        :company="company" :department-id="departmentId" :can-department="canDepartment"
        :company-calendar-version="meta.company_calendar_version" :department-calendar="departmentCalendar"
        :brush="brush" :disabled="blocked" :value="changes" @input="selectDays"
        @navigate="navigate" @status="status = $event" @stale="staleCalendar" />
      <label class="reason">
        <strong>调整原因</strong>
        <el-input v-model="reason" size="small" maxlength="200" placeholder="选填，最多 200 字" />
      </label>
      <el-checkbox v-if="hasHistory" v-model="recalculate">同时重算受影响的考勤与排班</el-checkbox>
      <el-button v-if="!company && canDepartment" class="to-rules" type="text" @click="$emit('rule')">
        需要修改本部门每周固定休息日（如双休/单休）？前往部门规则 →
      </el-button>
    </el-form>
    <div slot="footer" class="att-toolbar adjust-actions">
      <span v-if="stale" class="att-warning" role="alert">{{ stale }}</span>
      <el-button size="small" :disabled="saving" @click="$emit('close')">取消</el-button>
      <el-button v-if="stale" size="small" type="success" :disabled="saving" @click="$emit('reload')">刷新月历</el-button>
      <el-button v-else size="small" type="success" :disabled="!ready" :loading="saving" @click="submit">
        保存{{ company ? '全公司' : '部门' }}调休（{{ changes.length }} 天）
      </el-button>
    </div>
    <attendance-ai-confirmation v-if="confirmation" :confirmation="confirmation" :saving="saving"
      @cancel="confirmation = null" @confirm="persist({ ...confirmation.payload, confirm_history: true })" />
  </el-dialog>
</template>

<script>
import { applyCompanyDayOverrides, applyDepartmentDayOverrides } from '@/api/erp/attendance'
import AttendanceAdjustmentCalendar from './AttendanceAdjustmentCalendar.vue'
import { canTarget } from './records'
import AttendanceAiConfirmation from './AttendanceAiConfirmation.vue'

export default {
  name: 'AttendanceRestAdjustDialog',
  components: { AttendanceAdjustmentCalendar, AttendanceAiConfirmation },
  props: {
    meta: { type: Object, required: true },
    departmentId: { type: Number, default: null },
    departmentName: { type: String, default: '' },
    initialMonth: { type: String, required: true },
    initialDate: { type: String, default: '' },
    departmentCalendar: { type: Object, default: null }
  },
  data() {
    return {
      company: false, month: this.initialDate.slice(0, 7) || this.initialMonth, focusedDate: this.initialDate,
      changes: [], status: {}, mode: 'rest_day', name: '', reason: '', recalculate: false,
      confirmation: null, saving: false, stale: '', serial: 0
    }
  },
  computed: {
    canCompany() {
      return this.meta.can_manage_company_calendar === true && this.departmentCalendar?.can_manage_company_calendar !== false
    },
    canDepartment() {
      return !!this.departmentId && this.departmentCalendar?.can_manage_rule !== false &&
        canTarget(this.meta, 'attendance.rule.manage', this.departmentId)
    },
    modes() {
      return {
        rest_day: '设为休息日', workday: '设为调休上班',
        holiday: this.company ? '设为公司放假' : '设为部门节假日', default: '恢复默认'
      }
    },
    brush() {
      const name = this.company && this.mode === 'holiday' ? this.name.trim() : ''
      return name ? { mode: this.mode, name } : { mode: this.mode }
    },
    hasHistory() { return this.changes.some(change => change.date < this.status.today) },
    blocked() { return !!(this.saving || this.confirmation || this.stale || this.status.loading) },
    ready() {
      return !this.blocked && this.status.ready && this.changes.length > 0 &&
        (this.company ? this.canCompany : this.canDepartment)
    }
  },
  watch: {
    departmentId() { this.resetCalendar() },
    canCompany(value) {
      this.company = value
      this.resetCalendar()
    }
  },
  created() { this.company = this.canCompany },
  beforeDestroy() { this.serial++ },
  methods: {
    navigate(month, date) {
      this.month = month
      this.focusedDate = date
    },
    selectDays(changes) {
      this.changes = changes
      this.recalculate = false
    },
    staleCalendar(message) {
      this.confirmation = null
      this.stale = message
    },
    switchScope(company) {
      if (this.company === company || this.saving || this.confirmation) return
      this.company = company
      this.resetCalendar()
    },
    resetCalendar() {
      this.serial++
      this.selectDays([])
      this.status = {}
      this.stale = ''
      this.name = this.reason = ''
      this.mode = 'rest_day'
      this.confirmation = null
    },
    submit() {
      if (!this.ready) return
      const payload = {
        expected_version: this.status.version,
        changes: this.changes,
        reason: this.reason.trim() || null,
        recalculate_existing: this.hasHistory && this.recalculate
      }
      if (!this.company) {
        payload.department_legacy_id = this.departmentId
        payload.company_calendar_version = this.status.companyVersion
      }
      this.persist(payload)
    },
    async persist(payload) {
      if (this.saving || this.stale) return
      this.saving = true
      const serial = this.serial
      const scope = this.company ? '全公司' : this.departmentName
      try {
        const result = await (this.company ? applyCompanyDayOverrides : applyDepartmentDayOverrides)(payload)
        if (serial !== this.serial) return
        if (result.warnings?.length) {
          const h = this.$createElement
          this.$message({
            type: 'warning', duration: 0, showClose: true,
            message: h('div', { style: { maxHeight: '40vh', maxWidth: '75vw', overflowY: 'auto', lineHeight: '1.6' } },
              [h('strong', scope + '调休已保存'), ...result.warnings.map(text => h('div', text))])
          })
        } else this.$message.success(scope + '调休已保存')
        this.$emit('saved', payload.changes)
      } catch (error) {
        if (serial !== this.serial) return
        this.confirmation = null
        const message = error.userMessage || '调休保存失败，请核对后重试'
        if (error.response?.status === 409) {
          // 只有明确的历史重算提示才能原样重交。版本冲突必须重新加载月历。
          if (this.stale) return
          if (error.response.data?.requires_confirmation === true && payload.recalculate_existing && !payload.confirm_history) {
            const dates = payload.changes.map(entry => entry.date).join('、')
            this.confirmation = { payload, message: scope + '将重算 ' + dates + ' 受影响的考勤、排班与补休，可能影响已结薪月份。' }
          } else this.stale = message
        } else if (!error.response) this.stale = '暂未收到保存结果，请刷新月历核对。'
        else this.$message.error(message)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.adjust-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}
.scope {
  display: inline-flex;
  max-width: 100%;
  padding: 3px;
  border-radius: 9px;
  background: #f1f5f9;
}
.scope-note {
  margin-top: 4px;
}
.adjust-form button:not(.el-button) {
  cursor: pointer;
  font: inherit;
  overflow-wrap: anywhere;
}
.adjust-form button:disabled {
  cursor: default;
}
.adjust-form button:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
}
.scope button,
.brushes button {
  padding: 5px 12px;
  border: 1px solid transparent;
  border-radius: 7px;
  background: transparent;
  color: #475569;
}
.brushes {
  flex-wrap: nowrap;
  gap: 6px;
}
.brushes button {
  flex: none;
  height: 32px;
  padding: 5px 10px;
  border-radius: 18px;
  border-color: #e2e8f0;
}
.scope button:hover,
.brushes button:hover {
  color: #00763f;
  border-color: #bbf7d0;
}
.scope button[aria-pressed="true"],
.brushes button[aria-pressed="true"] {
  color: #fff;
  border-color: #008b4b;
  background: #008b4b;
}
.brushes .el-input {
  flex: 1 1 200px;
  min-width: 0;
}
.brushes .name-hidden {
  visibility: hidden;
}
.reason {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 12px;
}
.to-rules {
  justify-self: start;
  text-align: left;
}
.adjust-actions {
  justify-content: flex-end;
}
.adjust-actions .att-warning {
  text-align: left;
}
@media (max-width: 680px) {
  .brushes {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .brushes .el-input {
    grid-column: 1 / -1;
  }
}
</style>
