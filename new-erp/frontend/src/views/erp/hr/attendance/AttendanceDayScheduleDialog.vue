<template>
  <el-dialog :visible="true" :title="'编辑单日值班排班 · ' + day.date + ' ' + week[weekday(day.date)]"
    width="680px" custom-class="att-dialog" append-to-body :lock-scroll="false"
    :close-on-click-modal="false" :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')">
    <div class="day-editor">
      <div class="day-rule">
        <div class="att-toolbar rule-header">
          <strong :class="badge.tone">{{ badge.title }}</strong>
          <div v-if="canAdjust" class="att-toolbar">
            <el-button size="mini" class="att-soft" :disabled="saving || dirty"
              @click="$emit('adjust')">调整本日休息/上班</el-button>
            <el-button v-if="canRule" size="mini" class="att-soft" :disabled="saving || dirty"
              @click="$emit('headcounts')">设置本日人数</el-button>
          </div>
        </div>
        <div v-if="canAdjust && dirty" class="att-muted">调整本日{{ canRule ? '人数或' : '' }}作息前，请先保存排班改动或取消后重新打开。</div>
        <div>{{ rule.is_default_standard ? '默认公司作息' : '规则 v' + rule.version_no }} · {{ restSummary(day.effective_rest_summary || calendar.effective_rest_summary) }}</div>
        <div v-if="day.has_custom_headcount"><strong>本日已单独指定人数：主值 {{ headcounts.primary }} 人 · 副值 {{ headcounts.secondary }} 人</strong></div>
        <div v-if="rule.is_default_standard">本日没有生效的部门规则，值班默认不增加补休。</div>
        <div v-for="role in regularRoles" :key="role">{{ regularHint(role) }}</div>
        <div v-if="optionalSecondary && showSecondary">本日临时加排的副值按副值规则结算。</div>
        <div v-if="!rule.is_default_standard">活动值班补休 {{ rule.rule_json.promo.sales_comp_days }} 天，跨部门支援补休 {{ rule.rule_json.promo.support_comp_days }} 天。
          与{{ showSecondary ? '主副值' : '主值' }}撞期时{{ overlapText }}。</div>
      </div>
      <div v-if="settled" class="att-warning">当日已有排班结算。修改或清空后，系统将自动冲正受影响的原补休并重算。</div>
      <div v-if="conflicts.length" class="att-warning" role="alert">
        <strong>请假冲突提醒</strong>&#x3000;{{ conflicts.join('、') }} 当天已有请假获批，请核对后再排班。
      </div>
      <section class="att-card">
        <h4 class="att-title">当班人员</h4>
        <div v-for="role in regularRoles" :key="role" class="role-choice">
          <div class="att-toolbar" aria-live="polite">
            <strong>{{ roles[role] }}</strong>
            <span class="att-chip is-muted">{{ countLabel }} {{ headcounts[role] }} 人 · 已选 {{ regular[role].length }} 人</span>
            <span v-if="full(role)" class="att-chip is-warn">名额已满</span>
            <span v-else-if="regular[role].length > headcounts[role]" class="count-note">
              {{ headcounts[role] ? '已超' + countLabel + '人数，均按' + roles[role] + '结算' : '本日原定不排，临时加排按' + roles[role] + '结算' }}
            </span>
            <span v-if="regular[role].length >= 20" class="count-note">已达 20 人上限</span>
            <el-button v-if="role === 'secondary' && optionalSecondary && !regular.secondary.length"
              type="text" :disabled="saving" @click="expandSecondary = false">收起副值</el-button>
          </div>
          <div class="att-toolbar">
            <button type="button" class="choice" :aria-pressed="!regular[role].length"
              :disabled="saving || full(role)" @click="clearRole(role)">不排</button>
            <button v-for="person in calendar.staff" :key="person.user_legacy_id" type="button" class="choice"
              :aria-pressed="picked(role, person)" :disabled="cannotChoose(role, person)"
              @click="choose(role, person)">
              {{ person.user_name }} <i v-if="onLeave(person)" class="el-icon-warning" title="当日已请假" />
            </button>
          </div>
        </div>
        <div v-if="optionalSecondary && !showSecondary && !calendar.editable_user_legacy_id" class="att-toolbar add-secondary">
          <el-button type="text" icon="el-icon-plus" :disabled="saving"
            @click="expandSecondary = true">临时加排副值</el-button>
        </div>
      </section>
      <section class="att-card promotion">
        <h4 class="att-title">大促专项与跨部门支援</h4>
        <el-input v-model="campaign" size="small" :disabled="saving" :maxlength="80" clearable
          placeholder="可选大促活动名" aria-label="大促活动名" />
        <div class="att-toolbar">
          <strong>本部门活动值班</strong>
          <el-checkbox v-for="person in calendar.staff" :key="person.user_legacy_id"
            :value="sales.some(item => item.user_legacy_id === person.user_legacy_id)"
            :disabled="saving" @change="toggleSales(person, $event)">
            {{ person.user_name }} <i v-if="onLeave(person)" class="el-icon-warning" title="当日已请假" />
          </el-checkbox>
        </div>
        <div v-if="!calendar.editable_user_legacy_id" class="att-toolbar">
          <el-button class="att-soft" size="small" icon="el-icon-user" :disabled="saving" @click="picker = true">
            选择跨部门支援人员
          </el-button>
          <span class="att-muted">已选 {{ supports.length }} 人</span>
        </div>
      </section>
      <section v-if="assignments.length" class="att-card">
        <h4 class="att-title">单日特例与备注</h4>
        <div class="att-muted">留空按部门规则计算，填 0 表示当天不补休或不提前。提前下班只对工作日主副值生效。</div>
        <div v-for="row in assignments" :key="row.duty_role + row.user_legacy_id" class="extra-row">
          <div class="att-toolbar duty-name">
            <strong>
              {{ roles[row.duty_role] }} · {{ row.user_name }}
              <template v-if="row.duty_role === 'promo_support'">（{{ row.user_department_name || row.department_name || '未分配部门' }}）</template>
            </strong>
            <el-button type="text" :disabled="saving" @click="remove(row)">移除</el-button>
          </div>
          <div class="overrides">
            <label>
              特例补休天数
              <el-input v-model.trim="row.override_comp_days" inputmode="decimal" placeholder="0 至 5 天" size="small"
                :disabled="saving" />
            </label>
            <label>
              提前下班分钟
              <el-input v-model.trim="row.override_early_leave_minutes" inputmode="numeric" size="small"
                :placeholder="canLeaveEarly(row) ? '0 至 240 分钟' : '不适用'" :disabled="saving || !canLeaveEarly(row)" />
            </label>
            <label>
              备注
              <el-input v-model="row.remark" size="small" placeholder="可选" :maxlength="255" :disabled="saving" />
            </label>
          </div>
        </div>
      </section>
      <div v-if="!assignments.length && day.schedules.length" class="att-warning">
        确认保存后将清空 {{ day.date }} 的{{ calendar.editable_user_legacy_id ? '本人' : '全部' }}排班与单日特例。
      </div>
    </div>
    <div slot="footer" class="att-toolbar day-actions">
      <el-button type="text" class="clear-day" :disabled="saving || !(assignments.length || campaign)" @click="clear">
        清空当日排班
      </el-button>
      <div class="att-toolbar">
        <el-button :disabled="saving" @click="$emit('close')">取消</el-button>
        <el-button type="success" :loading="saving" :disabled="!assignments.length && !day.schedules.length" @click="save">
          保存当日排班
        </el-button>
      </div>
    </div>
    <attendance-staff-picker-dialog v-if="picker" :picked="supports" :department-id="calendar.department_legacy_id"
      @close="picker = false" @confirm="setSupports" />
  </el-dialog>
</template>

<script>
import { dayBadge, dayRequest, dutyRoles, restSummary, week, weekday } from './schedule'
import AttendanceStaffPickerDialog from './AttendanceStaffPickerDialog.vue'

function assignment(person, role) {
  return { override_comp_days: '', override_early_leave_minutes: '', remark: '', ...person, duty_role: role }
}

export default {
  name: 'AttendanceDayScheduleDialog',
  components: { AttendanceStaffPickerDialog },
  props: {
    day: { type: Object, required: true },
    calendar: { type: Object, required: true },
    canRule: Boolean,
    canCompanyCalendar: Boolean,
    saving: Boolean
  },
  data() {
    const regular = { primary: [], secondary: [] }
    const sales = []
    const supports = []
    for (const row of this.day.schedules) {
      if (row.duty_role === 'promo_sales') sales.push({ ...row })
      else if (row.duty_role === 'promo_support') supports.push({ ...row })
      else regular[row.duty_role].push({ ...row })
    }
    const campaign = [...sales, ...supports].find(row => row.campaign_name)?.campaign_name || ''
    return {
      regular, sales, supports, campaign, expandSecondary: false,
      original: JSON.stringify([regular, sales, supports, campaign]),
      originalCampaign: campaign,
      roles: dutyRoles, week,
      picker: false
    }
  },
  computed: {
    canAdjust() { return this.canCompanyCalendar || this.canRule },
    badge() { return dayBadge(this.day) },
    dirty() {
      return this.original !== JSON.stringify([this.regular, this.sales, this.supports, this.campaign])
    },
    countLabel() { return this.day.has_custom_headcount ? '指定' : '默认' },
    headcounts() {
      const workday = this.day.day_type === 'workday'
      const rule = this.rule?.rule_json || {}
      const counts = this.day.role_headcounts || {}
      return {
        primary: counts.primary ?? rule[workday ? 'workday_primary' : 'rest_day_primary']?.headcount ?? 1,
        secondary: counts.secondary ?? rule[workday ? 'workday_secondary' : 'rest_day_secondary']?.headcount ?? (workday ? 0 : 1)
      }
    },
    optionalSecondary() {
      return this.headcounts.secondary === 0
    },
    showSecondary() {
      // 部门取消副值后仍允许检查和移除原排班，不自动把历史副值改为主值。
      return !this.optionalSecondary || this.expandSecondary || this.regular.secondary.length > 0
    },
    regularRoles() {
      return this.showSecondary ? ['primary', 'secondary'] : ['primary']
    },
    rule() {
      return this.calendar.rules.find(rule => rule.id === this.day.rule_id)
    },
    overlapText() {
      return { max: '取高值', stack: '叠加', override: '按大促补休覆盖' }[this.rule.rule_json.promo.overlap_policy]
    },
    assignments() {
      return [...this.regular.primary, ...this.regular.secondary, ...this.sales, ...this.supports]
    },
    settled() { return this.day.schedules.some(row => Number(row.comp_settled)) },
    conflicts() {
      const people = this.assignments.filter(this.onLeave).map(row => [row.user_legacy_id, row.user_name])
      return [...new Map(people).values()]
    }
  },
  methods: {
    restSummary, weekday,
    canLeaveEarly(row) {
      return this.day.day_type === 'workday' && ['primary', 'secondary'].includes(row.duty_role)
    },
    regularHint(role) {
      const label = dutyRoles[role] + '（' + this.countLabel + ' ' + this.headcounts[role] + ' 人）'
      if (this.rule.is_default_standard) return label
      const workday = this.day.day_type === 'workday'
      const terms = this.rule.rule_json[(workday ? 'workday_' : 'rest_day_') + role] || { comp_days: 0 }
      const early = workday && terms.early_leave_minutes ? '提前下班 ' + terms.early_leave_minutes + ' 分钟，' : ''
      const mode = terms.comp_mode === 'next_morning' ? '优先安排次日上午补休' : '记入余额'
      return label + ' · ' + early + '补休 ' + terms.comp_days + ' 天' + (terms.comp_days ? '，' + mode : '')
    },
    onLeave(person) { return this.calendar.leave_conflicts[person.user_legacy_id]?.[this.day.date] },
    full(role) {
      return !!this.calendar.editable_user_legacy_id && !this.regular[role].length && (this.day.occupied_roles || []).includes(role)
    },
    picked(role, person) {
      return this.regular[role].some(row => row.user_legacy_id === person.user_legacy_id)
    },
    cannotChoose(role, person) {
      if (this.saving) return true
      if (this.picked(role, person)) return false
      return this.full(role) || this.regular[role].length >= 20 || this.picked(role === 'primary' ? 'secondary' : 'primary', person)
    },
    choose(role, person) {
      const selected = this.regular[role].find(row => row.user_legacy_id === person.user_legacy_id)
      if (selected) this.remove(selected)
      else this.regular[role].push(assignment(person, role))
    },
    clearRole(role) {
      this.regular[role] = []
      if (role === 'secondary') this.expandSecondary = false
    },
    toggleSales(person, checked) {
      if (checked) this.sales.push(assignment(person, 'promo_sales'))
      else this.sales = this.sales.filter(row => row.user_legacy_id !== person.user_legacy_id)
    },
    setSupports(people) {
      // 调整支援名单时，仍被选中的同一人沿用本次尚未保存的特例。
      const previous = new Map(this.supports.map(row => [row.user_legacy_id, row]))
      this.supports = people.map(person => previous.get(person.user_legacy_id) || assignment(person, 'promo_support'))
      this.picker = false
    },
    remove(row) {
      if (row.duty_role === 'promo_sales') this.toggleSales(row, false)
      else if (row.duty_role === 'promo_support') this.supports = this.supports.filter(item => item !== row)
      else {
        const role = row.duty_role
        this.regular[role] = this.regular[role].filter(item => item !== row)
        if (role === 'secondary' && !this.regular.secondary.length) this.expandSecondary = false
      }
    },
    clear() {
      this.clearRole('primary')
      this.clearRole('secondary')
      this.sales = []
      this.supports = []
      this.campaign = ''
    },
    save() {
      if (this.campaign.trim() && !this.sales.length && !this.supports.length) {
        return this.$message.warning('请为活动选择活动值班或跨部门支援人员，或清除活动名。')
      }
      for (const row of this.assignments) {
        const days = row.override_comp_days
        const minutes = row.override_early_leave_minutes
        const who = row.user_name + '的' + dutyRoles[row.duty_role]
        if (days != null && days !== '' && (!/^\d+(?:\.\d{1,2})?$/.test(days) || Number(days) > 5)) {
          return this.$message.warning(who + '补休天数须在 0 至 5 之间，最多两位小数。')
        }
        if (minutes != null && minutes !== '' && (!/^\d+$/.test(minutes) || Number(minutes) > 240)) {
          return this.$message.warning(who + '提前下班分钟须为 0 至 240 的整数。')
        }
      }
      const rows = this.assignments.map(row => {
        if (!row.duty_role.startsWith('promo_') || (row.id && this.campaign === this.originalCampaign)) return row
        return { ...row, campaign_name: this.campaign.trim() }
      })
      // 即使排班本身未动，调休也可能已经切换了本日的生效规则。
      this.$emit('save', { ...dayRequest(this.day, rows), rule_id: this.day.rule_id })
    }
  }
}
</script>

<style scoped>
.day-editor,
.promotion {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
}
.day-rule {
  padding: 10px 14px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #00763f;
  line-height: 1.8;
}
.rule-header {
  justify-content: space-between;
}
.rule-header .holiday {
  color: #b91c1c;
}
.rule-header .rest {
  color: #b45309;
}
.role-choice {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}
.role-choice + .role-choice {
  margin-top: 14px;
}
.add-secondary {
  margin-top: 10px;
}
.count-note {
  color: #b45309;
  font-size: 12px;
}
.choice {
  max-width: 100%;
  background: #fff;
  border: 1px solid #e2e8f0;
  padding: 6px 12px;
  border-radius: 16px;
  color: #475569;
  cursor: pointer;
  line-height: 1.3;
  overflow-wrap: anywhere;
}
.choice:disabled {
  opacity: .5;
  cursor: not-allowed;
}
.choice:hover:not(:disabled) {
  border-color: #008b4b;
}
.choice:focus-visible {
  outline: 2px solid #00763f;
  outline-offset: 2px;
}
.choice[aria-pressed="true"] {
  border-color: #008b4b;
  background: #008b4b;
  color: #fff;
}
.el-icon-warning {
  color: #b45309;
}
.promotion .el-checkbox {
  margin: 0;
  white-space: normal;
  overflow-wrap: anywhere;
}
.extra-row {
  padding: 8px 0;
  border-top: 1px solid #f1f5f9;
  margin-top: 8px;
}
.duty-name,
.day-actions {
  width: 100%;
  justify-content: space-between;
}
.overrides {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr)) minmax(0, 1.6fr);
  gap: 12px;
  font-size: 12px;
  line-height: 2;
}
.day-actions .clear-day {
  color: #b45309;
}
@media (max-width: 780px) {
  .overrides {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
