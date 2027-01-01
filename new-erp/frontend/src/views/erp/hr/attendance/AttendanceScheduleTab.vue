<template>
  <section class="duty-tab">
    <div class="att-toolbar duty-tools">
      <div class="att-toolbar">
        <attendance-department-select :meta="meta" :value="departmentId" label="排班部门" :disabled="saving"
          @change="$emit('department', $event)" />
        <div class="att-toolbar duty-month">
          <el-button size="small" icon="el-icon-arrow-left" aria-label="上月" :disabled="month === '1000-01'" @click="stepMonth(-1)" />
          <el-date-picker :value="month" size="small" type="month" value-format="yyyy-MM"
            popper-class="att-popper" :clearable="false" :editable="false" @input="$emit('month', $event)" />
          <el-button size="small" icon="el-icon-arrow-right" aria-label="下月" :disabled="month === '9999-12'" @click="stepMonth(1)" />
        </div>
        <template v-if="calendar">
          <span v-if="calendar.effective_rest_summary" class="att-chip">{{ monthRestSummary(calendar) }}</span>
          <span v-if="calendar.effective_rest_summary && calendar.effective_rest_summary.statutory_holidays_enabled"
            class="att-muted">法定节假日自动标记</span>
          <span v-for="rule in calendar.rules" :key="rule.version_no" class="att-chip" :class="{ 'is-muted': rule.is_default_standard }">
            {{ rule.is_default_standard ? '默认公司作息' : '规则 v' + rule.version_no + ' · ' + rule.effective_from + ' 生效' }}
          </span>
        </template>
      </div>
      <div v-if="departmentId || canCompanyCalendar" class="att-toolbar">
        <el-button v-if="departmentId && meta.permissions['attendance.view']" class="att-ai" size="small" type="success"
          @click="$emit('ai', { departmentId, month })">
          ✦ AI 考勤助手
        </el-button>
        <el-button v-if="calendar && canRule" size="small" class="att-soft"
          icon="el-icon-setting" @click="$emit('rule')">编辑部门值班规则</el-button>
        <el-button v-if="calendar && canRule" size="small" class="att-soft"
          icon="el-icon-user" @click="openHeadcounts()">指定日期人数</el-button>
        <el-button v-if="canAdjust" size="small" type="success"
          icon="el-icon-date" @click="openAdjust()">调休 / 设休息日</el-button>
      </div>
    </div>
    <div v-if="!departmentId" class="att-muted">暂无可查看的排班部门</div>
    <div v-else-if="loading" class="att-muted" role="status"><i class="el-icon-loading" /> 正在加载排班</div>
    <div v-else-if="error" class="att-warning">
      {{ error }}
      <el-button type="text" icon="el-icon-refresh" @click="reload">重新加载</el-button>
    </div>
    <template v-if="calendar">
      <div class="att-toolbar duty-stats">
        <span class="att-muted">本月主值 / 副值 / 周日 / 活动</span>
        <span v-for="person in calendar.stats" :key="person.user_legacy_id" class="att-chip">
          {{ person.user_name }}&#x3000;{{ dutyStats(person).join(' / ') }}
        </span>
        <span v-if="!calendar.stats.length" class="att-muted">暂无成员</span>
      </div>
      <div class="att-muted">
        {{ manage ? (calendar.editable_user_legacy_id ? '点击日期调整本人在当前部门的排班。' : '点击日期安排主副值、大促或支援人员，保存时会核对已批准的请假。') : canAdjust ? '点击日期调整休息或上班，人员排班仅供查看。' : '当前排班仅供查看，调班请联系排班人员。' }}
      </div>
      <div class="duty-calendar">
        <div v-for="label in week" :key="label" class="week-label">{{ label }}</div>
        <button v-for="day in calendarDays" :key="day.date" type="button" class="duty-cell"
          :class="day.outside ? 'is-outside' : [day.badge.tone, { promotion: hasPromo(day), 'is-located': day.date === locatedDate }]"
          :disabled="day.outside && day.unavailable" :title="day.badge.title" :aria-label="day.outside ? day.badge.title :
            day.date + ' ' + day.badge.title + (manage ? ' 编辑排班' : canAdjust ? ' 调整休息或上班' : ' 只读排班')" @click="openDay(day)">
          <span class="day-title">
            <span>{{ dateLabel(day.date) }} <span class="mobile-week">{{ week[weekday(day.date)] }}</span></span>
            <span v-if="day.badge.tone !== 'normal'" :class="day.badge.tone + '-label'" :title="day.badge.title">{{ day.badge.text }}</span>
            <span v-if="!day.outside && day.has_custom_headcount" class="headcount-label">
              {{ day.role_headcounts.primary }}主<template v-if="day.role_headcounts.secondary">·{{ day.role_headcounts.secondary }}副</template>
            </span>
            <span v-if="hasPromo(day)" class="work-label">{{ campaign(day) || '大促' }}</span>
          </span>
          <span v-for="row in day.schedules" :key="row.id" class="duty-chip" :class="row.duty_role">
            <span>
              <i v-if="onLeave(row, day.date)" class="el-icon-warning" title="已有请假审批通过" aria-label="请假冲突" />
              {{ roles[row.duty_role] }} · {{ row.user_name }}
              <template v-if="row.duty_role === 'promo_support' && row.user_department_name">（{{ row.user_department_name }}）</template>
            </span>
            <span v-if="row.override_comp_days != null">+{{ daysText(row.override_comp_days) }}天(特例)</span>
            <span v-if="Number(row.comp_settled)">已结算 +{{ daysText(row.computed_comp_days) }}天</span>
            <span v-else-if="row.override_comp_days == null && Number(row.computed_comp_days)">预计 +{{ daysText(row.computed_comp_days) }}天</span>
            <span v-if="day.day_type === 'workday' && row.override_early_leave_minutes != null && !isPromo(row)">
              提前 {{ row.override_early_leave_minutes }} 分钟
            </span>
          </span>
        </button>
      </div>
    </template>

    <div v-if="selected && manage" key="day" class="att-dialog-host">
      <attendance-day-schedule-dialog :day="selected" :calendar="editableCalendar" :saving="saving" :can-rule="canRule"
        :can-company-calendar="canCompanyCalendar" @adjust="openAdjust(selected.date)" @headcounts="openHeadcounts(selected.date)"
        @close="selected = null" @save="save($event)" />
    </div>
    <div v-if="headcountsAdjust && canRule" key="headcounts" class="att-dialog-host">
      <attendance-day-headcount-dialog :meta="meta" :department-id="departmentId" :department-name="departmentName"
        :initial-month="month" :initial-date="headcountsAdjust.date" :department-calendar="calendar"
        @close="headcountsAdjust = null" @saved="adjusted" @reload="adjusted()" />
    </div>
    <div v-if="adjust && canAdjust" key="adjust" class="att-dialog-host">
      <attendance-rest-adjust-dialog :meta="meta" :department-id="departmentId" :department-name="departmentName"
        :initial-month="month" :initial-date="adjust.date" :department-calendar="calendar"
        @close="adjust = null" @saved="adjusted" @reload="adjusted()" @rule="editRule" />
    </div>
    <div v-if="conflict" key="conflict" class="att-dialog-host">
      <el-dialog :visible="true" :title="conflict.rows ? '请假冲突提醒' : '排班变更提醒'"
        width="560px" custom-class="att-dialog erp-dialog-compact" append-to-body :lock-scroll="false"
        :close-on-click-modal="false" :close-on-press-escape="!saving" :show-close="!saving" @close="conflict = null">
        <div class="att-warning" role="alert">{{ conflict.message }}</div>
        <div v-for="(row, i) in conflict.rows" :key="i" class="conflict-line">
          {{ row.date }} · {{ row.user_name }} · {{ roles[row.duty_role] }}
        </div>
        <div slot="footer" class="att-toolbar">
          <el-button :disabled="saving" @click="conflict = null">返回核对</el-button>
          <el-button v-if="conflict.rows" type="success" :loading="saving" @click="save(conflict.payload, true)">
            忽略请假冲突仍保存
          </el-button>
          <el-button v-else type="success" @click="reload">放弃本次修改并刷新</el-button>
        </div>
      </el-dialog>
    </div>
  </section>
</template>

<script>
import { getMonthlyDutySchedules, saveDayDutySchedule } from '@/api/erp/attendance'
import { dayBadge, dutyRoles, dutyStats, monthRestSummary, week, weekday } from './schedule'
import { ruleDepartmentName } from './attendanceRuleFields'
import { canTarget } from './records'
import AttendanceDepartmentSelect from './AttendanceDepartmentSelect.vue'
import AttendanceDayScheduleDialog from './AttendanceDayScheduleDialog.vue'
import AttendanceDayHeadcountDialog from './AttendanceDayHeadcountDialog.vue'
import AttendanceRestAdjustDialog from './AttendanceRestAdjustDialog.vue'

export default {
  name: 'AttendanceScheduleTab',
  components: { AttendanceDepartmentSelect, AttendanceDayScheduleDialog, AttendanceDayHeadcountDialog, AttendanceRestAdjustDialog },
  props: {
    meta: { type: Object, required: true },
    departmentId: Number,
    month: { type: String, required: true }
  },
  data() {
    return {
      roles: dutyRoles,
      week,
      calendar: null,
      locatedDate: '',
      selected: null,
      adjust: null,
      headcountsAdjust: null,
      conflict: null,
      loading: false,
      saving: false,
      error: '',
      serial: 0
    }
  },
  computed: {
    calendarKey() {
      return this.departmentId + '/' + this.month
    },
    calendarDays() {
      const days = this.calendar.days
      if (!days.length) return []
      // 首尾周只在展示层补齐，不把相邻月的导航格混入可编辑排班与统计。
      const first = days[0].date
      const offset = weekday(first)
      const monday = Date.parse(first) - offset * 86400000
      const length = Math.ceil((offset + days.length) / 7) * 7
      return Array.from({ length }, (_, index) => {
        const day = days[index - offset]
        if (day) {
          const badge = dayBadge(day)
          if (day.has_custom_headcount) {
            badge.title += ' · 本日指定 ' + day.role_headcounts.primary + ' 主 / ' + day.role_headcounts.secondary + ' 副'
          }
          return { ...day, badge }
        }
        const adjacent = new Date(monday + index * 86400000)
        const date = adjacent.toISOString().split('T')[0]
        const unavailable = adjacent.getUTCFullYear() < 1000 || adjacent.getUTCFullYear() > 9999
        const title = unavailable ? '超出可查看的月份范围' : '点击跳转至 ' + date
        return { date, outside: true, unavailable, schedules: [], badge: { tone: 'normal', title } }
      })
    },
    canRule() {
      return !!this.departmentId && this.calendar?.can_manage_rule !== false &&
        canTarget(this.meta, 'attendance.rule.manage', this.departmentId)
    },
    canCompanyCalendar() {
      return this.meta.can_manage_company_calendar === true && this.calendar?.can_manage_company_calendar !== false
    },
    canAdjust() { return this.canCompanyCalendar || this.canRule },
    departmentName() {
      return ruleDepartmentName(this.meta, this.departmentId)
    },
    manage() {
      return canTarget(this.meta, 'attendance.schedule.manage', this.departmentId) && this.calendar?.can_manage !== false
    },
    editableCalendar() {
      const calendar = this.calendar
      const id = calendar?.editable_user_legacy_id
      if (!id) return calendar
      // 本人可看到借调班次，但不能在本部门的编辑器中把它们再提交一遍。
      const own = row => row.user_legacy_id === id
      const days = calendar.days.map(day => ({
        ...day, schedules: day.schedules.filter(row => own(row) && row.department_legacy_id === calendar.department_legacy_id)
      }))
      return {
        ...calendar, days, staff: calendar.staff.filter(own), stats: calendar.stats.filter(own),
        history_stats: calendar.history_stats.filter(own)
      }
    }
  },
  watch: {
    departmentId() { this.locatedDate = '' },
    // 助手可能同时切换部门和月份，合并监听后仅请求最终目标月历。
    calendarKey: { immediate: true, handler: 'reload' }
  },
  beforeDestroy() { this.serial++ },
  methods: {
    monthRestSummary, dutyStats, weekday,
    dateLabel(date) {
      const day = Number(date.slice(-2))
      return day === 1 ? Number(date.slice(-5, -3)) + '月1日' : day + '日'
    },
    daysText(value) { return Number(value).toFixed(2).replace(/0$/, '') },
    isPromo(row) { return row.duty_role.startsWith('promo_') },
    hasPromo(day) { return day.schedules.some(this.isPromo) },
    campaign(day) {
      return [...new Set(day.schedules.filter(this.isPromo).map(row => row.campaign_name).filter(Boolean))].join('、')
    },
    onLeave(row, date) { return this.calendar.leave_conflicts[row.user_legacy_id]?.[date] },
    stepMonth(delta) {
      const [year, month] = this.month.split('-').map(Number)
      this.$emit('month', new Date(Date.UTC(year, month - 1 + delta, 1)).toISOString().slice(0, 7))
    },
    openDay(day) {
      if (day.outside) {
        this.locatedDate = day.date
        return this.$emit('month', day.date.slice(0, 7))
      }
      this.locatedDate = ''
      if (this.manage) this.selected = this.editableCalendar.days.find(item => item.date === day.date)
      else if (this.canAdjust) this.openAdjust(day.date)
      else this.$message.info('当前排班仅供查看，调班请联系排班人员。')
    },
    openAdjust(date = '') {
      if (!this.canAdjust) return this.$message.warning('日历管理权限已变化，请刷新考勤页面。')
      this.adjust = { date }
    },
    openHeadcounts(date = '') {
      if (!this.canRule || !this.calendar) return this.$message.warning('部门规则权限已变化，请刷新考勤页面。')
      this.headcountsAdjust = { date }
    },
    editRule() {
      this.adjust = null
      this.selected = null
      this.$emit('rule')
    },
    async adjusted(changes = []) {
      const selected = this.selected?.date
      const keepSelected = selected && this.headcountsAdjust
      this.headcountsAdjust = null
      this.adjust = null
      this.$emit('changed')
      // 跨月勾选包含当前月时保持原位置，避免首个日期在上月导致单日编辑器意外关闭。
      if (!keepSelected && changes.length && !changes.some(change => change.date.slice(0, 7) === this.month)) {
        return this.$emit('month', changes[0].date.slice(0, 7))
      }
      // 先取回规则与排班的新版本，再打开原日期，防止用旧锁继续排班。
      const key = this.calendarKey
      await this.reload()
      if (selected && key === this.calendarKey && this.calendar && this.manage) {
        this.selected = this.editableCalendar.days.find(day => day.date === selected)
      }
    },
    async reload() {
      const serial = ++this.serial
      if (this.locatedDate.slice(0, 7) !== this.month) this.locatedDate = ''
      this.adjust = null
      this.headcountsAdjust = null
      this.conflict = null
      this.selected = null
      this.calendar = null
      this.error = ''
      this.loading = !!this.departmentId
      if (!this.loading) return
      try {
        const result = await getMonthlyDutySchedules({ department_legacy_id: this.departmentId, month: this.month })
        if (serial !== this.serial) return
        this.calendar = result
        if (this.locatedDate) {
          this.$nextTick(() => {
            if (serial !== this.serial) return
            this.$el.querySelector('.duty-cell.is-located')?.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' })
          })
        }
      } catch (error) {
        if (serial === this.serial) this.error = error.userMessage || '排班加载失败'
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    async save(payload, ignore = false) {
      if (this.saving || !this.manage || !this.departmentId) return
      this.saving = true
      this.conflict = null
      const serial = this.serial
      try {
        await saveDayDutySchedule({ ...payload, department_legacy_id: this.departmentId, ignore_leave_conflict: ignore })
        if (serial !== this.serial) return
        this.$message.success('当日排班已保存')
        this.reload()
        this.$emit('changed')
      } catch (error) {
        if (serial !== this.serial) return
        const message = error.userMessage || '排班保存失败'
        if (error.response?.status === 409) {
          // 只允许在明确核对后原样重交这次冲突请求，其他 409 不得更新版本锁或自动重试。
          const data = error.response.data
          const rows = data.error_code === 'leave_conflict' && data.conflicts?.length ? data.conflicts : null
          this.conflict = { message, rows, payload }
        } else this.$message.error(message)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.duty-tab {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  container: duty-tab / inline-size;
}
.duty-tools {
  justify-content: space-between;
}
.duty-month .el-date-editor {
  width: 140px;
  max-width: 100%;
}
.duty-stats {
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}
.duty-calendar {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 6px;
}
.week-label {
  background: #f8fafc;
  color: #475569;
  text-align: center;
  padding: 6px;
  border-radius: 6px;
  font-weight: 700;
}
.holiday-label {
  background: #fef2f2;
  color: #b91c1c;
}
.rest-label {
  background: #fffbeb;
  color: #b45309;
}
.duty-cell {
  display: flex;
  flex-direction: column;
  gap: 5px;
  padding: 7px 8px;
  min-height: 98px;
  background: #fff;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  text-align: left;
  font: inherit;
  font-size: 12px;
  color: #334155;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.duty-cell.rest {
  background: #fffdf5;
  border-color: #fde68a;
}
.duty-cell.holiday {
  background: #fffafa;
  border-color: #fecaca;
}
.duty-cell.work,
.duty-cell.normal.promotion {
  background: #f0fdf4;
  border-color: #86efac;
}
.duty-cell.is-outside {
  background: #f8fafc;
  color: #94a3b8;
}
.duty-cell.is-outside:disabled {
  cursor: default;
}
.duty-cell.is-outside:enabled:hover {
  color: #00763f;
  background: #f0fdf4;
}
.duty-calendar .duty-cell.is-located {
  border-color: #008b4b;
  box-shadow: inset 0 0 0 1px #008b4b;
  /* 避开顶部 52px 工具栏和 38px 标签栏。 */
  scroll-margin-block: 102px 12px;
}
.duty-cell:enabled:hover,
.duty-cell:focus-visible {
  border-color: #008b4b;
}
.day-title,
.duty-chip {
  display: flex;
  width: 100%;
  min-width: 0;
  flex: none;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  white-space: normal;
  gap: 4px;
}
.day-title {
  font-weight: 700;
}
.holiday-label,
.rest-label,
.headcount-label,
.work-label {
  max-width: 100%;
  padding: 1px 5px;
  border-radius: 6px;
}
.headcount-label {
  background: #eaf7ef;
  color: #00763f;
  overflow-wrap: anywhere;
}
.work-label {
  background: #dcfce7;
  color: #00763f;
}
.duty-chip {
  background: #f1f5f9;
  border-radius: 5px;
  padding: 2px 6px;
  line-height: 1.45;
  row-gap: 2px;
}
.duty-chip > span {
  max-width: 100%;
  overflow-wrap: anywhere;
}
.duty-chip.primary {
  color: #166534;
  background: #dcfce7;
}
.duty-chip.promo_sales,
.duty-chip.promo_support {
  color: #92400e;
  background: #fef3c7;
}
.el-icon-warning {
  color: #b45309;
}
.mobile-week {
  display: none;
}
.conflict-line {
  padding: 8px 0;
  border-bottom: 1px solid #f1f5f9;
}
@media (max-width: 960px) {
  .duty-calendar {
    gap: 4px;
  }
  .duty-cell {
    padding: 6px 4px;
  }
}
@container duty-tab (max-width: 780px) {
  .duty-cell {
    padding-inline: 4px;
  }
  .duty-chip {
    padding-inline: 4px;
  }
}
@media (max-width: 780px) {
  .duty-calendar {
    grid-template-columns: minmax(0, 1fr);
  }
  .duty-cell.is-outside,
  .week-label {
    display: none;
  }
  .mobile-week {
    display: inline;
  }
  .duty-cell {
    padding: 10px;
    min-height: 42px;
  }
}
</style>
