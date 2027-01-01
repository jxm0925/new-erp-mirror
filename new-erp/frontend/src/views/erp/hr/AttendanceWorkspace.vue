<template>
  <main v-loading="loading" class="att-workspace">
    <div v-if="error" class="att-toolbar att-warning" role="alert">
      {{ error }}
      <el-button type="text" @click="loadMeta(retryDepartment)">重新加载</el-button>
    </div>
    <template v-if="meta">
      <header class="page-head">
        <div class="heading">
          <div class="att-toolbar">
            <h1>考勤与部门值班排班</h1>
            <span class="att-chip">{{ scopeLabel }}</span>
            <span v-if="season" class="att-chip is-muted">{{ season }}</span>
            <span v-if="restPolicy" class="att-chip is-muted">{{ restPolicy }}</span>
            <span v-if="todayBadge && todayBadge.tone !== 'normal'" class="att-chip"
              :class="{ 'is-warn': todayBadge.tone === 'rest', 'is-holiday': todayBadge.tone === 'holiday' }"
              :title="todayBadge.title">今日{{ todayBadge.text }}</span>
          </div>
          <div class="att-muted">
            {{ meta.dingtalk_enabled ? '钉钉打卡、外勤与考勤审批' : '钉钉企业应用未启用' }}
            · 最近同步 {{ meta.last_synced_at || '暂无记录' }}
            <span v-if="canSyncRules"> · 规则同步 {{ meta.dingtalk_rules_synced_at || '暂无记录' }}</span>
          </div>
        </div>
        <div class="att-toolbar head-actions">
          <el-select
            v-if="meta.data_scope === 'all' || meta.departments.length > 1" :value="meta.department_legacy_id || ''"
            popper-class="att-popper" aria-label="切换部门" size="small" filterable
            :disabled="loading" @change="loadMeta($event || null)"
          >
            <el-option v-if="meta.data_scope !== 'self'" value=""
              :label="meta.data_scope === 'all' ? '全部部门（全公司）' : '全部可见部门'" />
            <el-option v-for="dept in meta.departments" :key="dept.legacy_id" :value="dept.legacy_id" :label="dept.name" />
          </el-select>
          <el-button v-if="meta.permissions['attendance.view']" size="small" class="att-ai" @click="openAssistant()">
            ✦ AI 考勤助手
          </el-button>
          <el-button v-if="canRule" size="small" class="att-soft" icon="el-icon-setting" @click="openRule()">
            部门值班规则
          </el-button>
          <el-button v-if="canAdjust" size="small" class="att-soft" icon="el-icon-date" @click="openAdjust">
            调休 / 设休息日
          </el-button>
          <el-button v-if="canOpenSync" size="small" type="success" icon="el-icon-refresh" @click="switchDialog('sync')">
            同步钉钉
          </el-button>
        </div>
      </header>

      <div v-if="showUnbound" class="att-warning att-toolbar unbound">
        <span><i class="el-icon-warning-outline" />
          {{ departmentName }}有 <strong>{{ meta.unbound_count }} 名</strong>在职员工未绑定钉钉（{{ unboundNames }}），未绑定期间不会按旷工处理。
        </span>
        <el-button v-if="$can('system.third_party_service.view')" type="text"
          @click="$router.push('/system/third-party-services?service=dingtalk')">前往员工映射 →</el-button>
      </div>
      <attendance-indicators :meta="meta" />
      <section class="workspace-card">
        <nav aria-label="考勤与排班" class="att-tabs">
          <button v-for="(tab, code) in tabs" :key="code" type="button" :aria-pressed="active === code"
            :class="{ active: active === code }" @click="active = code">{{ tab.title }}</button>
        </nav>
        <div class="tab-content">
          <component
            :is="tabs[active].component" ref="tab" :key="tabKey" :meta="meta"
            v-bind="tabProps"
            @department="calendarId = $event" @month="calendarMonth = $event"
            @jump-schedule="jumpToSchedule($event)" @plan-restored="returnPlanId = null"
            @ai="openAssistant" @rule="openRule()" @changed="onChanged"
          />
        </div>
      </section>
      <!-- Vue 2 只能用留在原父节点的外壳定位，不能用已被 append-to-body 移走的弹窗根节点。 -->
      <div v-if="assistant && meta.permissions['attendance.view']" :key="'assistant-' + assistant.departmentId" class="att-dialog-host">
        <attendance-ai-assistant-dialog ref="assistant" :visible="dialog === 'assistant'"
          :meta="meta" :department-id="assistant.departmentId" :month="assistant.month" :initial-rule-draft="assistant.draft"
          @department="openAssistant({ departmentId: $event })"
          @apply-rule="openRule" @close="closeDialog" @changed="refreshAll" @saved-schedule="scheduleSaved" />
      </div>
      <div v-if="dialog === 'rule' && canEditRule" :key="'rule-' + dialogId" class="att-dialog-host">
        <attendance-rule-dialog :meta="ruleMeta" :department-id="dialogId" :draft="draft"
          @department="openRule(null, $event)"
          @ai="openAssistant({ departmentId: dialogId }, $event)" @close="closeRule" @saved="ruleSaved" />
      </div>
      <div v-if="dialog === 'adjust' && canAdjust" key="adjust" class="att-dialog-host">
        <attendance-rest-adjust-dialog :meta="meta" :department-id="dialogId" :department-name="adjustDepartmentName"
          :initial-month="adjustMonth" @close="closeDialog" @rule="openRule()" @saved="adjusted" @reload="adjusted" />
      </div>
      <div v-if="dialog === 'sync' && canOpenSync" key="sync" class="att-dialog-host">
        <attendance-sync-dialog :meta="meta" @close="closeDialog" @changed="refreshAll" />
      </div>
    </template>
  </main>
</template>

<script>
import { getAttendanceMeta } from '@/api/erp/attendance'
import AttendanceIndicators from './attendance/AttendanceIndicators.vue'
import AttendanceDailyTab from './attendance/AttendanceDailyTab.vue'
import AttendanceMonthlyTab from './attendance/AttendanceMonthlyTab.vue'
import AttendanceScheduleTab from './attendance/AttendanceScheduleTab.vue'
import AttendanceCompLeaveTab from './attendance/AttendanceCompLeaveTab.vue'
import AttendanceAnnualLeaveTab from './attendance/AttendanceAnnualLeaveTab.vue'
import AttendanceAiAssistantDialog from './attendance/AttendanceAiAssistantDialog.vue'
import AttendanceRuleDialog from './attendance/AttendanceRuleDialog.vue'
import AttendanceRestAdjustDialog from './attendance/AttendanceRestAdjustDialog.vue'
import AttendanceSyncDialog from './attendance/AttendanceSyncDialog.vue'
import { canTarget, today } from './attendance/records'
import { ruleDepartmentName } from './attendance/attendanceRuleFields'
import { takeAttendanceEntry } from './attendance/attendanceAiNavigation'
import { activeSeason, dayBadge, formatRestPolicy, restSummary, seasonLabels } from './attendance/schedule'
import './attendance/attendance.css'

export default {
  name: 'AttendanceWorkspace',
  components: {
    AttendanceIndicators, AttendanceAiAssistantDialog, AttendanceRuleDialog, AttendanceRestAdjustDialog,
    AttendanceSyncDialog
  },
  data() {
    return {
      active: 'daily', meta: null, error: '', loading: false, serial: 0, returnPlanId: null,
      dialog: '', dialogSerial: 0, draft: null, returning: false, retryDepartment: null,
      calendarId: null, calendarMonth: today().slice(0, 7), adjustMonth: '', dialogId: null, assistant: null
    }
  },
  computed: {
    tabs() {
      const tabs = {
        daily: { title: '每日考勤明细', component: AttendanceDailyTab },
        monthly: { title: '月度考勤汇总', component: AttendanceMonthlyTab },
        schedule: { title: '部门值班排班（月历）', component: AttendanceScheduleTab },
        leave: { title: '补休账本', component: AttendanceCompLeaveTab }
      }
      if (this.meta?.permissions['attendance.annual_leave.view']) {
        tabs.annual = { title: '年假管理', component: AttendanceAnnualLeaveTab }
      }
      return tabs
    },
    tabProps() {
      if (this.active === 'schedule') return { departmentId: this.scheduleDepartment, month: this.calendarMonth }
      if (this.active === 'annual') return { returnPlanId: this.returnPlanId }
      return {}
    },
    tabKey() {
      if (this.active === 'annual') {
        // 切部门由面板重新查询。换账号或年假范围变化时必须连同档案、附件和草稿一起释放。
        const scopes = this.meta.action_scopes
        return JSON.stringify(['annual', this.meta.user_legacy_id, scopes?.['attendance.annual_leave.view'],
          scopes?.['attendance.annual_leave.manage']])
      }
      // 每日页自行换部门并清空旧结果，保留矩阵/列表选择。切账号或可见范围变化仍重建页签。
      if (this.active === 'daily') {
        return ['daily', this.meta.user_legacy_id, this.meta.data_scope, ...this.meta.departments.map(d => d.legacy_id).sort()].join('-')
      }
      return String(this.meta.department_legacy_id || 'all')
    },
    departmentName() {
      if (this.meta.data_scope === 'self') return '本人'
      if (this.meta.department_legacy_id == null) return this.meta.data_scope === 'all' ? '全公司' : '全部可见部门'
      return this.meta.departments.find(d => d.legacy_id === this.meta.department_legacy_id)?.name || '当前可见范围'
    },
    scopeLabel() {
      const { data_scope, department_legacy_id, departments, configured_rule_dept_count, current_rule } = this.meta
      if (data_scope === 'self') return '个人考勤视图 · 仅本人'
      if (department_legacy_id == null) {
        const label = data_scope === 'all' ? `全公司（共 ${departments.length} 个部门）` : `全部可见部门（${departments.length} 个）`
        return `${label} · ${configured_rule_dept_count} 个部门已配规则`
      }
      const rule = current_rule?.enabled && !current_rule.is_default_standard ? '规则 v' + current_rule.version_no + ' 生效中' : '默认公司作息'
      return this.departmentName + ' · ' + rule
    },
    scheduleDepartment() {
      const { department_legacy_id, departments } = this.meta
      if (department_legacy_id != null) return department_legacy_id
      if (this.active === 'schedule' && departments.some(d => d.legacy_id === this.calendarId)) return this.calendarId
      return (departments.find(d => canTarget(this.meta, 'attendance.schedule.manage', d.legacy_id)) || departments[0])?.legacy_id
    },
    ruleMeta() {
      return { ...this.meta, departments: this.meta.departments.filter(d => canTarget(this.meta, 'attendance.rule.manage', d.legacy_id)) }
    },
    canRule() {
      return this.ruleMeta.departments.length > 0 && canTarget(this.meta, 'attendance.rule.manage')
    },
    canAdjust() {
      // 汇总视图不能擅自采用第一个可管理部门。月历则有自己的单部门选择器。
      const id = this.active === 'schedule' ? this.scheduleDepartment : this.meta.department_legacy_id
      return this.meta.can_manage_company_calendar === true || (id != null && canTarget(this.meta, 'attendance.rule.manage', id))
    },
    adjustDepartmentName() {
      return this.dialogId ? ruleDepartmentName(this.meta, this.dialogId) : ''
    },
    canEditRule() {
      return this.dialogId && canTarget(this.meta, 'attendance.rule.manage', this.dialogId)
    },
    canSchedule() {
      return this.meta.departments.some(d => canTarget(this.meta, 'attendance.schedule.manage', d.legacy_id)) &&
        canTarget(this.meta, 'attendance.schedule.manage')
    },
    canSync() {
      return canTarget(this.meta, 'attendance.sync')
    },
    canSyncRules() {
      return this.meta.can_manage_company_calendar === true
    },
    canOpenSync() {
      return this.canSync || this.canSyncRules
    },
    showUnbound() {
      return this.meta.unbound_count > 0 && (this.canSync || this.canRule || this.canSchedule || this.meta.permissions['attendance.verify'])
    },
    unboundNames() {
      return this.meta.unbound_staff.slice(0, 4).map(row => row.user_name).join('、') + (this.meta.unbound_count > 4 ? '等' : '')
    },
    season() {
      const config = this.meta.schedule_reference
      const key = activeSeason(config, today())
      const ref = config[key]
      if (!ref) return ''
      return seasonLabels[key] + ' ' + ref.work_start + '–' + ref.work_end + '（午休 ' + ref.lunch_hours + ' 小时）'
    },
    restPolicy() {
      const summary = this.meta.effective_rest_summary
      if (this.meta.department_legacy_id && summary) return restSummary(summary)
      const label = formatRestPolicy(this.meta.schedule_reference)
      return label ? '公司 · ' + label : ''
    },
    todayBadge() {
      return this.meta.today_day_info ? dayBadge(this.meta.today_day_info) : null
    }
  },
  created() {
    this.enterWorkspace()
  },
  deactivated() {
    this.dialogSerial++
    this.returning = true
  },
  activated() {
    if (this.returning) this.enterWorkspace()
    this.returning = false
  },
  beforeDestroy() {
    this.serial++
    this.dialogSerial++
  },
  methods: {
    async enterWorkspace() {
      const entry = takeAttendanceEntry('/hr/attendance')
      if (!entry) return this.meta ? this.refreshAll() : this.loadMeta()
      this.closeDialog()
      const { departmentId, month, draft } = entry
      // 跳转前的工作台卡片不能代替考勤页实时授权。重新加载成功后才带入同部门的表单或月历。
      const sameCalendar = this.active === 'schedule' && this.meta?.department_legacy_id === departmentId && this.calendarMonth === month
      if (!await this.loadMeta(departmentId)) return
      if (draft && draft.department_legacy_id === departmentId) {
        if (canTarget(this.meta, 'attendance.rule.manage', departmentId)) this.openRule(draft, departmentId)
        else this.$message.warning('当前已无该部门的规则管理权限。')
      } else if (month) {
        this.active = 'schedule'
        this.calendarId = departmentId
        this.calendarMonth = month
        if (sameCalendar) this.$refs.tab?.reload()
      } else if (this.active === 'schedule') this.$refs.tab?.reload()
      else this.$refs.tab?.refresh()
    },
    dialogAccessChanged(next) {
      if (!this.assistant && !this.dialogId && !['adjust', 'sync'].includes(this.dialog)) return false
      // 同步弹窗会保留两个分项的表单和预览，任一分项授权变化都要一并丢弃旧状态。
      if (this.dialog === 'sync' && (this.meta.department_legacy_id !== next.department_legacy_id ||
        this.meta.dingtalk_enabled !== next.dingtalk_enabled ||
        JSON.stringify(this.meta.permissions) !== JSON.stringify(next.permissions))) return true
      // 即便部门未变，行范围收窄后也不能继续展示上一轮的人员、草案和对话。
      const ids = meta => meta.departments.map(d => d.legacy_id).sort().join(',')
      return this.meta.user_legacy_id !== next.user_legacy_id || ids(this.meta) !== ids(next) ||
        this.meta.can_manage_company_calendar !== next.can_manage_company_calendar ||
        JSON.stringify(this.meta.action_scopes) !== JSON.stringify(next.action_scopes)
    },
    async loadMeta(id = this.meta?.department_legacy_id, preserveAssistant = false) {
      const serial = ++this.serial
      this.loading = true
      this.error = ''
      try {
        const result = await getAttendanceMeta(id ? { department_legacy_id: id } : undefined)
        if (serial !== this.serial) return
        if (this.meta && ((!preserveAssistant && this.meta.department_legacy_id !== result.department_legacy_id) ||
          this.meta.data_scope !== result.data_scope || this.dialogAccessChanged(result))) {
          this.closeDialog()
          this.calendarId = null
        }
        // 相同优先级沿用组织档案顺序，保留所有有效部门供历史查询。
        const staffed = new Set(result.staff_department_ids)
        const priority = d => (staffed.has(d.legacy_id) ? 0 : 2) + (d.parent_legacy_id ? 0 : 1)
        result.departments.sort((a, b) => priority(a) - priority(b))
        if (!result.permissions['attendance.annual_leave.view'] || this.meta?.user_legacy_id !== result.user_legacy_id) {
          this.returnPlanId = null
          if (this.active === 'annual') this.active = 'daily'
        }
        this.meta = result
        return true
      } catch (error) {
        if (serial !== this.serial) return
        this.error = error.userMessage || '考勤工作台加载失败'
        this.retryDepartment = id
        if ([401, 403, 404].includes(error.response?.status)) {
          this.retryDepartment = null
          this.closeDialog()
          this.meta = null
        }
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    jumpToSchedule(month) {
      if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) return
      this.returnPlanId = this.$refs.tab?.planId || null
      const department = this.meta.department_legacy_id
      this.calendarId = department && canTarget(this.meta, 'attendance.schedule.manage', department)
        ? department : this.scheduleDepartment
      this.calendarMonth = month
      this.active = 'schedule'
    },
    onChanged() {
      // 年假和排班在各自面板内刷新。补休页签切入时重新挂载，余额和流水均从服务端重读。
      this.loadMeta()
      if (this.active === 'daily') this.$refs.tab.refresh()
    },
    refreshAll() {
      this.loadMeta()
      const tab = this.$refs.tab
      if (!tab) return
      if (this.active === 'schedule') tab.reload()
      else tab.refresh()
    },
    openAdjust() {
      if (!this.canAdjust) return
      // 月历入口共用已加载的部门日历，其他页签按当前查询月份独立加载，不切换页签。
      if (this.active === 'schedule') return this.$refs.tab.openAdjust()
      const filters = this.$refs.tab?.applied
      this.adjustMonth = filters?.month || (filters?.date_to || filters?.date_from || today()).slice(0, 7)
      this.dialogId = this.meta.department_legacy_id
      this.switchDialog('adjust')
    },
    adjusted() {
      this.closeDialog()
      this.refreshAll()
    },
    openRule(draft = null, departmentId = draft?.department_legacy_id || this.dialogId || this.scheduleDepartment) {
      if (!draft && !this.canRule) return
      if (!canTarget(this.meta, 'attendance.rule.manage', departmentId)) {
        if (draft) return
        departmentId = this.ruleMeta.departments[0]?.legacy_id
      }
      if (!departmentId || (draft && departmentId !== draft.department_legacy_id)) return
      if (departmentId !== this.dialogId && !draft) this.assistant = null
      this.dialogId = departmentId
      this.draft = draft
      this.switchDialog('rule')
    },
    openAssistant({ departmentId = this.meta.department_legacy_id, month = this.calendarMonth } = {}, draft = null) {
      if (!this.meta.permissions['attendance.view']) return
      if (draft && !canTarget(this.meta, 'attendance.rule.manage', departmentId)) return
      if (departmentId && !this.meta.departments.some(d => d.legacy_id === departmentId)) return
      if (draft && this.assistant) departmentId = this.assistant.departmentId
      // 同部门转表单时只隐藏助手，保留对话和排班。切部门则按 key 重挂，绝不沿用附件、草案和版本锁。
      this.dialogId = departmentId
      this.assistant = { departmentId, month, draft }
      this.draft = null
      this.switchDialog('assistant')
    },
    switchDialog(next) {
      // 先释放旧遮罩，连续切换或关闭时只有最后一次请求可以显示弹窗。
      const serial = ++this.dialogSerial
      this.dialog = ''
      this.$nextTick(() => {
        if (serial !== this.dialogSerial || !this.meta) return
        this.dialog = next
      })
    },
    closeDialog() {
      this.dialogSerial++
      this.dialog = ''
      this.dialogId = null
      this.draft = null
      this.assistant = null
    },
    closeRule() {
      if (!this.assistant) return this.closeDialog()
      this.draft = null
      this.dialogId = this.assistant.departmentId
      this.switchDialog('assistant')
    },
    ruleSaved(saved, preview) {
      if (this.assistant && this.$refs.assistant) {
        this.closeRule()
        this.$refs.assistant.ruleSaved(saved, preview)
        return
      }
      this.closeDialog()
      this.refreshAll()
    },
    scheduleSaved({ departmentId, month }) {
      // 只在正式保存后联动月历。切部门或月份时由月历自身监听加载，同月同部门才显式刷新。
      const unchanged = this.active === 'schedule' && this.scheduleDepartment === departmentId && this.calendarMonth === month
      this.calendarId = departmentId
      this.calendarMonth = month
      if (this.meta.department_legacy_id && this.meta.department_legacy_id !== departmentId) {
        // 对话允许明确指定另一授权部门。切换外页筛选后仍保留尚未确认的其他草案。
        this.loadMeta(departmentId, true).then(ok => { if (ok) this.active = 'schedule' })
        return
      }
      this.active = 'schedule'
      if (unchanged) this.$refs.tab.reload()
      this.loadMeta()
    }
  }
}
</script>

<style scoped>
.att-workspace {
  padding: 18px 22px 28px;
  min-height: 240px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.page-head,
.workspace-card {
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 1px 3px rgba(15, 23, 42, .04);
  background: #fff;
}

.page-head {
  padding: 16px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
}

.heading {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 5px;
}

.is-holiday {
  color: #b91c1c;
  border-color: #fecaca;
  background: #fef2f2;
}

.heading h1 {
  font-size: 20px;
  color: #1e293b;
  margin: 0;
}

.head-actions {
  max-width: 100%;
}

.head-actions .el-select {
  width: 184px;
}

.unbound {
  justify-content: space-between;
}

.unbound .el-button {
  color: inherit;
}

.att-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0 22px;
  padding: 0 20px;
  border-bottom: 1px solid #e2e8f0;
}

.att-tabs button {
  padding: 13px 2px 11px;
  border: 0;
  border-bottom: 3px solid transparent;
  background: transparent;
  color: #64748b;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
}

.att-tabs button.active,
.att-tabs button:hover {
  color: #008b4b;
}

.att-tabs button.active {
  border-bottom-color: currentColor;
}

.tab-content {
  padding: 16px 20px 20px;
}

@media (max-width: 1060px) {
  .head-actions {
    gap: 6px;
  }

  .head-actions .el-select {
    width: 152px;
  }

  .head-actions .el-button {
    padding-inline: 8px;
    font-size: 12px;
  }
}

@media (max-width: 960px) {
  .att-workspace {
    padding: 14px;
  }
}

@media (max-width: 780px) {
  .att-workspace {
    padding: 10px;
    gap: 10px;
  }

  .page-head,
  .tab-content {
    padding: 12px;
  }

  .att-tabs {
    padding: 0 10px;
    display: grid;
    gap: 0 8px;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .att-tabs button {
    padding: 10px 0;
    font-size: 13px;
  }
}
</style>
