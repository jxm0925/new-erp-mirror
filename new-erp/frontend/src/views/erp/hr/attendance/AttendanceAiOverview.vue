<template>
  <div class="overview">
    <section>
      <h4 class="att-title">{{ month }} 部门日历</h4>
      <div v-if="staffError" class="att-warning" role="alert">
        {{ staffError }} <el-button type="text" @click="loadCalendar">重新加载</el-button>
      </div>
      <div v-else-if="!calendar" class="att-muted">正在读取日历…</div>
      <template v-else>
        <div>{{ monthRestSummary(calendar) }}</div>
        <div v-if="specialDays.length" class="att-toolbar special-days">
          <span v-for="day in specialDays" :key="day.date" class="att-chip"
            :class="{ 'is-warn': day.badge.tone === 'rest', holiday: day.badge.tone === 'holiday' }"
            :title="day.badge.title">{{ day.date.slice(5) }} {{ day.badge.text }}</span>
        </div>
        <span v-else class="att-muted">本月无节假日或调休</span>
      </template>
    </section>
    <section v-if="canSchedule && staff">
      <h4 class="att-title">本部门在职人员{{ staff ? '（' + staff.length + '）' : '' }}</h4>
      <div v-if="staff.length" class="att-toolbar">
        <span v-for="person in staff" :key="person.user_legacy_id" class="att-chip is-muted">
          {{ person.user_name }}<template v-if="duplicates.has(person.user_name)">（{{ person.user_legacy_id }}）</template>
        </span>
        <span v-if="selfOnly" class="att-muted">仅可调整本人排班</span>
      </div>
      <div v-else class="att-muted">暂无可排班的在职人员</div>
    </section>
    <section v-if="canRule">
      <h4 class="att-title">当前生效规则 / 公司作息</h4>
      <div v-if="ruleError" class="att-warning" role="alert">
        {{ ruleError }} <el-button type="text" @click="loadRule">重新加载</el-button>
      </div>
      <div v-else-if="!current" class="att-muted">正在读取规则…</div>
      <div v-else-if="current.enabled">
        <span class="att-chip">当前 v{{ current.version_no }}</span>
        <div>工作日{{ workdaySummary }}。</div>
        <div>休息日与节假日{{ restDaySummary }}。</div>
        <div v-if="customHeadcountDays">另有 {{ customHeadcountDays }} 个指定日期单独设置了值班人数。</div>
      </div>
      <div v-else>当前按公司作息执行，尚未启用部门值班与补休规则。</div>
      <div class="hours att-muted">
        <span v-for="season in seasons" :key="season.label">
          {{ season.label }} {{ season.hours.work_start }} – {{ season.hours.work_end }} · 午休 {{ season.hours.lunch_hours }} 小时
        </span>
        <span>公司 · {{ formatRestPolicy(reference) }}</span>
      </div>
    </section>
    <section>
      <div class="att-toolbar heading">
        <h4 class="att-title">AI 已记住的本部门习惯</h4>
        <el-button type="text" size="mini" icon="el-icon-plus" :disabled="busy || memory.loading"
          @click="$emit('open-memory')">新增</el-button>
      </div>
      <div v-if="memory.loading" class="att-muted">正在读取习惯…</div>
      <div v-else-if="memory.error" class="att-warning">
        {{ memory.error }} <el-button type="text" :disabled="busy" @click="$emit('retry-memory')">重新加载</el-button>
      </div>
      <div v-else-if="!memory.items.length" class="att-muted">暂无习惯。可以手动新增，也可以在对话里点「记住这条习惯」。</div>
      <div v-for="item in memory.items" :key="item.id" class="memory-row">
        <span class="att-chip">{{ item.scope === 'rule' ? '规则' : '排班' }}</span>
        <div>{{ item.content }}</div>
        <el-button v-if="memory.scopes.includes(item.scope)" type="text" size="mini" class="remove"
          :disabled="busy" @click="$emit('open-memory', item)">删除</el-button>
      </div>
    </section>
  </div>
</template>

<script>
import { getMonthlyDutySchedules, listDepartmentDutyRules } from '@/api/erp/attendance'
import { dayBadge, formatRestPolicy, monthRestSummary, seasonLabels } from './schedule'
import { ruleValue } from './attendanceRuleFields'

export default {
  name: 'AttendanceAiOverview',
  props: {
    departmentId: { type: Number, required: true },
    month: { type: String, required: true },
    reference: { type: Object, required: true },
    memory: { type: Object, required: true },
    canRule: Boolean,
    canSchedule: Boolean,
    busy: Boolean
  },
  data() {
    return { calendar: null, staff: null, selfOnly: false, current: null, staffError: '', ruleError: '', serial: 0 }
  },
  computed: {
    duplicates() {
      const seen = new Set()
      return new Set((this.staff || []).map(row => row.user_name).filter(name => {
        if (seen.has(name)) return true
        seen.add(name)
        return false
      }))
    },
    workdaySummary() {
      const rule = this.current.rule_json
      const describe = (role, section) => {
        const group = rule[section]
        const count = group.headcount ?? 1
        if (!count) return '不设' + role
        const early = group.early_leave_minutes ? `提前 ${group.early_leave_minutes} 分钟下班，` : ''
        const mode = group.comp_days ? '（' + ruleValue(section + '.comp_mode', group.comp_mode) + '）' : ''
        return `${role} ${count} 人，${early}每人补休 ${group.comp_days} 天${mode}`
      }
      const parts = [describe('主值', 'workday_primary')]
      if (rule.workday_secondary?.headcount > 0) parts.push(describe('副值', 'workday_secondary'))
      return parts.join('，')
    },
    customHeadcountDays() {
      return Object.keys(this.current.rule_json.custom_headcounts || {}).length
    },
    restDaySummary() {
      const rule = this.current.rule_json
      const describe = (role, group) => {
        const count = group.headcount ?? 1
        return count ? `${role} ${count} 人，每人补休 ${group.comp_days} 天` : '不设' + role
      }
      return [describe('主值', rule.rest_day_primary), describe('副值', rule.rest_day_secondary)].join('，')
    },
    specialDays() {
      return this.calendar.days.filter(day => day.day_type === 'holiday' || day.is_adjusted_rest || day.is_adjusted_workday)
        .map(day => ({ date: day.date, badge: dayBadge(day) }))
    },
    seasons() {
      const keys = this.reference.schedule_mode === 'all_year' ? ['standard'] : ['summer', 'winter']
      return keys.filter(key => this.reference[key]).map(key => ({ label: seasonLabels[key], hours: this.reference[key] }))
    }
  },
  created() {
    if (this.canRule) this.loadRule()
    this.loadCalendar()
  },
  watch: { month: 'loadCalendar' },
  methods: {
    formatRestPolicy, monthRestSummary,
    async loadRule() {
      this.ruleError = ''
      try {
        const result = await listDepartmentDutyRules({ department_legacy_id: this.departmentId })
        this.current = result.current
      } catch (error) {
        this.ruleError = error.userMessage || '读取规则失败'
      }
    },
    async loadCalendar() {
      const serial = ++this.serial
      this.staffError = ''
      this.calendar = this.staff = null
      try {
        const calendar = await getMonthlyDutySchedules({ department_legacy_id: this.departmentId, month: this.month })
        if (this.serial !== serial) return
        this.calendar = calendar
        if (!this.canSchedule) return
        if (!calendar.can_manage) {
          this.staffError = '该部门的排班权限已变化，请刷新页面。'
          return
        }
        const self = calendar.editable_user_legacy_id
        this.selfOnly = !!self
        this.staff = self ? calendar.staff.filter(person => person.user_legacy_id === self) : calendar.staff
      } catch (error) {
        if (this.serial === serial) this.staffError = error.userMessage || '读取部门日历失败'
      }
    }
  }
}
</script>

<style scoped>
.overview section + section {
  margin-top: 18px;
  border-top: 1px solid #e2e8f0;
  padding-top: 16px;
}

.hours {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin-top: 8px;
}

.special-days {
  margin-top: 8px;
  gap: 6px;
}

.special-days .holiday {
  color: #b91c1c;
  background: #fef2f2;
  border-color: #fecaca;
}

.heading {
  justify-content: space-between;
  margin-bottom: 8px;
}

.heading .att-title {
  margin: 0;
}

.memory-row {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px;
  padding: 8px 0;
  border-top: 1px solid #f1f5f9;
}

.memory-row .remove {
  color: #b91c1c;
}
</style>
