<template>
  <el-dialog :visible="visible" title="✦ AI 考勤助手" width="1140px" custom-class="att-dialog att-assistant-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false" :close-on-press-escape="!committing"
    :show-close="!committing" @update:visible="$emit('close')" @opened="showReview">
    <div slot="title" class="att-toolbar assistant-header">
      <strong class="el-dialog__title">✦ AI 考勤助手</strong>
      <attendance-department-select v-if="!meta.department_legacy_id && meta.departments.length > 1"
        :meta="meta" :value="departmentId" :disabled="busy" label="部门" :all-label="allLabel" @change="$emit('department', $event)" />
      <span v-else class="att-chip">{{ departmentName }}</span>
      <attendance-ai-settings ref="settings" :meta="meta" :department-id="departmentId"
        :default-scope="canSchedule ? 'schedule' : 'rule'" :disabled="busy" @model="model = $event" @memory="memory = $event" />
      <el-button v-if="$can('ai.workspace.use')" type="text" size="small" :disabled="busy" @click="openWorkbench">
        在 AI 工作台打开 ↗
      </el-button>
    </div>

    <div class="assistant-columns">
      <attendance-ai-conversation :greeting="greeting" :request="chat" :disabled="busy" :memory="memory"
        :placeholder="placeholder" @remember="remember">
        <div v-if="error" slot="notice" class="att-warning" role="alert">{{ error }}</div>
      </attendance-ai-conversation>
      <section ref="review" class="review" aria-label="部门概览与草案审核">
        <div v-if="tabCount > 1" class="review-tabs" role="group" aria-label="切换审核草案">
          <button v-if="ruleDraft" type="button" :aria-pressed="String(active === 'rule')" @click="activate('rule')">
            规则草案 <span>{{ ruleSavedLabel || ruleDraft.diffs.length + ' 项变更' }}</span>
          </button>
          <button v-if="scheduleDraft" type="button" :aria-pressed="String(active === 'schedule')" @click="activate('schedule')">
            排班草案 <span>{{ scheduleDraft.month }} · {{ scheduleSaved ? '✓ 已保存' : changedCount + ' 天变动' }}</span>
          </button>
          <button v-if="actions.length" type="button" :aria-pressed="String(active === 'actions')" @click="activate('actions')">
            待确认操作 <span>{{ actions.length }} 项</span>
          </button>
        </div>
        <div ref="panel" class="att-card review-panel">
          <section v-if="!active && (!departmentId || (!canRule && !canSchedule))">
            <h4 class="att-title">{{ departmentName }} · 考勤概览</h4>
            <template v-if="overview">
              <div class="att-muted issue">
                {{ overview.department_legacy_id ? restSummary(overview.effective_rest_summary) : formatRestPolicy(overview.schedule_reference) }}
                <span v-if="overview.today_day_info"> · 今日{{ dayBadge(overview.today_day_info).title }}</span>
              </div>
              <attendance-indicators :meta="overview" compact />
            </template>
            <div v-else-if="overviewError" class="att-warning" role="alert">
              {{ overviewError }} <el-button type="text" @click="loadOverview">重新加载</el-button>
            </div>
            <div v-else class="att-muted">正在读取考勤概览…</div>
          </section>
          <attendance-ai-overview v-else-if="!active" :department-id="departmentId" :month="month"
            :reference="meta.schedule_reference" :can-schedule="canSchedule" :can-rule="canRule" :memory="memory"
            :busy="busy" @open-memory="$refs.settings.open($event)" @retry-memory="$refs.settings.load()" />

          <attendance-ai-action-cards v-if="actions.length" v-show="active === 'actions'" :key="actionSerial"
            :drafts="actions" :capabilities="capabilities" :validate-actor="validateActor" :disabled="busy"
            @busy="executing = $event" @changed="$emit('changed')" />
          <div v-if="active && stale[active]" class="att-warning issue" role="alert">
            {{ stale[active] }}
            <el-button type="text" :disabled="busy" @click="discardStale">放弃过期草案并刷新</el-button>
          </div>
          <div v-if="active && unchanged[active]" class="att-muted issue">
            本轮没有更新这份草案，以下仍是上次的内容。
          </div>
          <section v-if="ruleDraft" v-show="active === 'rule'" class="rule-review">
            <div class="att-toolbar">
              <strong>{{ ruleDraft.department_name || departmentName }} · 值班与补休规则</strong>
              <span v-if="savedVersion" class="att-chip">{{ ruleSavedLabel }}</span>
              <span v-if="!ruleDraft.effective_confirmed" class="att-chip is-warn">生效日待确认</span>
              <span v-else class="att-chip" :class="{ 'is-muted': !ruleDraft.enabled }">
                {{ ruleDraft.enabled ? ruleDraft.effective_from + ' 起生效' : '未启用' }}
              </span>
            </div>
            <div v-if="!savedVersion && !ruleDraft.effective_confirmed" class="att-warning">
              请在对话中说明哪天生效，或带入规则表单确认日期。当前仅供试算。
            </div>
            <div v-if="!savedVersion && ruleDraft.recalculate_existing" class="att-warning">
              保存时将重算生效日起适用该版本的排班、考勤和补休，请核对已结薪月份。
            </div>
            <div v-for="(warning, i) in ruleDraft.warnings" :key="i" class="att-warning">{{ warning }}</div>
            <label for="assistant-change-summary">变更说明</label>
            <div v-if="savedVersion" class="att-muted">{{ ruleDraft.change_summary || '未填写变更说明' }}</div>
            <el-input v-else id="assistant-change-summary" v-model="ruleDraft.change_summary" type="textarea"
              :autosize="{ minRows: 2, maxRows: 4 }" :disabled="busy" maxlength="500" placeholder="填写本次调整内容" />
            <attendance-rule-preview v-if="ruleDraft.simulations.length || ruleDraft.diffs.length" :preview="ruleDraft" :version-label="versionLabel" />
            <template v-else-if="savedVersion">
              <div v-for="group in ruleGroups" :key="group.title">
                <h4 class="att-title">{{ group.title }}</h4>
                <div v-for="field in group.fields" :key="field.key">
                  {{ field.label }}　{{ ruleValue(field.key, (ruleDraft.proposed_rule[field.section] || {})[field.name]) }}
                </div>
              </div>
              <div>部门常规休息制度　{{ ruleValue('rest_schedule', ruleDraft.proposed_rule.rest_schedule) }}</div>
              <div>指定日期人数　{{ ruleValue('custom_headcounts', ruleDraft.proposed_rule.custom_headcounts) }}</div>
              <div v-for="field in specialDates" :key="field.key">
                {{ field.label }}　{{ ruleValue(field.key, ruleDraft.proposed_rule[field.key]) }}
              </div>
            </template>
          </section>
          <section v-if="scheduleDraft" v-show="active === 'schedule'">
            <div v-if="rechecking" class="att-muted issue"><i class="el-icon-loading" /> 正在按新规则核对排班…</div>
            <div v-else-if="pendingRuleId && !stale.schedule" class="att-warning issue">
              {{ reviewError }}
              <el-button type="text" :disabled="busy" @click="reviewSchedule">按新规则重新核对</el-button>
            </div>
            <h4 class="att-title">{{ scheduleDraft.department_name || departmentName }}</h4>
            <attendance-ai-schedule-preview :draft="scheduleDraft" :saved="scheduleSaved" />
          </section>
        </div>
      </section>
    </div>

    <div slot="footer" class="att-toolbar assistant-footer">
      <span v-if="active" class="att-muted">{{ saveHint }}</span>
      <span v-else class="att-muted">对话或发图生成草案后，在<span class="review-position">右侧</span><span class="review-below">下方</span>审核保存</span>
      <div class="att-toolbar">
        <el-button size="small" :disabled="committing" @click="$emit('close')">关闭</el-button>
        <el-button v-if="!active && canRule && departmentId" size="small" :disabled="busy" @click="$emit('apply-rule', null)">手动配置规则</el-button>
        <template v-if="active === 'rule' && !savedVersion">
          <el-button size="small" :disabled="busy || !!stale.rule || !ruleAccess" @click="$emit('apply-rule', ruleDraft)">带入规则表单细调</el-button>
          <el-button type="success" size="small" :loading="saving" :disabled="!canSaveRule" @click="saveRule">
            确认保存规则
          </el-button>
        </template>
        <el-button v-if="active === 'schedule' && !scheduleSaved" type="success" size="small" :loading="saving"
          :disabled="!canSaveSchedule" @click="saveSchedule">审核通过，保存排班</el-button>
      </div>
    </div>

    <attendance-ai-confirmation v-if="confirmation" :confirmation="confirmation" :saving="saving"
      @cancel="confirmation = null" @confirm="confirmSave" />
  </el-dialog>
</template>

<script>
import { chatAttendanceAi, getAttendanceMeta } from '@/api/erp/attendance'
import { canTarget, today } from './records'
import { dayBadge, formatRestPolicy, restSummary } from './schedule'
import attendanceAiReview from './attendanceAiReview'
import { setAttendanceEntry, takeAttendanceEntry } from './attendanceAiNavigation'
import AttendanceAiActionCards from './AttendanceAiActionCards.vue'
import AttendanceIndicators from './AttendanceIndicators.vue'
import { ruleDepartmentName, ruleGroups, ruleValue, specialDates } from './attendanceRuleFields'
import AttendanceAiConversation from './AttendanceAiConversation.vue'
import AttendanceAiOverview from './AttendanceAiOverview.vue'
import AttendanceAiSchedulePreview from './AttendanceAiSchedulePreview.vue'
import AttendanceAiSettings from './AttendanceAiSettings.vue'
import AttendanceDepartmentSelect from './AttendanceDepartmentSelect.vue'
import AttendanceRulePreview from './AttendanceRulePreview.vue'

export default {
  name: 'AttendanceAiAssistantDialog',
  mixins: [attendanceAiReview],
  components: {
    AttendanceAiActionCards, AttendanceIndicators, AttendanceAiConversation, AttendanceAiOverview, AttendanceAiSchedulePreview,
    AttendanceAiSettings, AttendanceDepartmentSelect, AttendanceRulePreview
  },
  props: {
    visible: { type: Boolean, default: true },
    meta: { type: Object, required: true },
    departmentId: { type: Number, default: null },
    month: { type: String, default: () => today().slice(0, 7) },
    initialRuleDraft: { type: Object, default: null }
  },
  data() {
    return {
      ruleGroups, specialDates, active: '', generating: false, executing: false,
      model: {}, memory: { loading: true, scopes: [], items: [] },
      actions: [], capabilities: {}, actionSerial: 0,
      scopedOverview: null, overviewError: ''
    }
  },
  computed: {
    canRule() { return canTarget(this.meta, 'attendance.rule.manage', this.departmentId) },
    canSchedule() { return canTarget(this.meta, 'attendance.schedule.manage', this.departmentId) },
    ruleAccess() {
      return !!this.ruleDraft && this.ruleDraft.can_save !== false &&
        canTarget(this.meta, 'attendance.rule.manage', this.ruleDraft.department_legacy_id)
    },
    scheduleAccess() {
      return !!this.scheduleDraft && this.scheduleDraft.can_save !== false &&
        canTarget(this.meta, 'attendance.schedule.manage', this.scheduleDraft.department_legacy_id)
    },
    allLabel() {
      return this.meta.data_scope === 'self' ? '仅本人' : this.meta.data_scope === 'all' ? '全公司' : '全部可见部门'
    },
    departmentName() { return this.departmentId ? ruleDepartmentName(this.meta, this.departmentId) : this.allLabel },
    overview() { return this.departmentId === this.meta.department_legacy_id ? this.meta : this.scopedOverview },
    greeting() {
      const choices = ['昨天谁迟到了，还有哪些异常待核验？', '汇总本月考勤', '查一下 15 天内到期的补休']
      if (this.canSchedule) choices.push('帮我排下个月的班', '调整本月值班，先核对请假')
      else choices.push('查本月值班安排')
      if (this.canRule) choices.push('调整部门休息日与值班补休规则')
      if (canTarget(this.meta, 'attendance.verify', this.departmentId)) choices.push('帮我核对待核验记录的打卡和审批')
      if (canTarget(this.meta, 'attendance.sync', this.departmentId)) choices.push('准备最近 7 天钉钉同步')
      if (canTarget(this.meta, 'attendance.export', this.departmentId)) choices.push('导出上月考勤月报')
      let reply = '可以问我每日异常、打卡和审批、月报、补休余额或值班安排。'
      if (this.canSchedule || this.canRule) reply += '也可以发截图，或直接告诉我想怎么调整' +
        [this.canSchedule && '排班', this.canRule && '规则'].filter(Boolean).join('和') + '。'
      if (this.canSchedule || this.canRule || ['attendance.verify', 'attendance.sync', 'attendance.export']
        .some(code => canTarget(this.meta, code, this.departmentId))) reply += '涉及变更或下载，我会先列出草案，等您确认。'
      if (this.initialRuleDraft) reply += '\n本次将接着规则表单里的草案继续调整。'
      return { reply, quick_replies: choices }
    },
    placeholder() { return '输入考勤问题、人员或日期，也可以粘贴或上传截图' },
    committing() { return this.executing || this.saving || this.rechecking || !!this.confirmation || this.memory.saving },
    busy() { return this.generating || this.committing },
    tabCount() { return Number(!!this.ruleDraft) + Number(!!this.scheduleDraft) + Number(!!this.actions.length) },
    saveHint() {
      if (this.active === 'actions') return '请逐项核对人员、日期和操作范围后确认。'
      if (this.stale[this.active]) return '这份草案已过期，请刷新后重新调整。'
      if (this.active === 'rule') {
        if (this.savedVersion) return this.ruleSavedLabel
        if (!this.ruleDraft.effective_confirmed) return '请先确认规则生效日期'
        if (!this.ruleDraft.diffs.length) return '规则参数未变，请在对话或表单中继续调整。'
        return '保存将新增规则版本 v' + this.ruleDraft.proposed_version
      }
      if (this.scheduleSaved) return this.scheduleDraft.month + ' 排班已保存'
      if (!this.changedCount) return '与已保存的排班一致，无需再次保存。'
      const hint = '请审核 ' + this.scheduleDraft.month + ' 排班草案（更新 ' + this.changedCount + ' 天，其余不变）'
      return this.ruleDraft && !this.savedVersion && this.ruleDraft.department_legacy_id === this.scheduleDraft.department_legacy_id ? hint + '，建议先保存规则。' : hint
    }
  },
  watch: {
    // 经手动表单细调后只替换规则稿，保留同部门的对话、附件和排班稿。
    initialRuleDraft: {
      immediate: true,
      handler(draft) {
        if (draft && canTarget(this.meta, 'attendance.rule.manage', draft.department_legacy_id)) {
          this.setRuleDraft({ ...draft })
          this.activate('rule')
        }
      }
    }
  },
  created() {
    this.entryToken = localStorage.getItem('erp_token')
    this.loadOverview()
  },
  methods: {
    dayBadge, formatRestPolicy, restSummary,
    ruleValue,
    validateActor() {
      if (this.entryToken && this.entryToken === localStorage.getItem('erp_token')) return true
      this.$message.warning('登录已变化，请刷新考勤页后重试。')
      return false
    },
    async loadOverview() {
      if (!this.departmentId || this.departmentId === this.meta.department_legacy_id || this.canRule || this.canSchedule) return
      this.overviewError = ''
      try {
        this.scopedOverview = await getAttendanceMeta({ department_legacy_id: this.departmentId })
      } catch (error) {
        this.overviewError = error.userMessage || '考勤概览加载失败'
      }
    },
    remember(item) {
      if (!this.busy && this.validateActor()) this.$refs.settings.remember(item)
    },
    openWorkbench() {
      if (this.busy || !this.$can('ai.workspace.use') || !this.validateActor()) return
      setAttendanceEntry('/ai/chat')
      this.$router.push({ path: '/ai/chat', query: { agent: 'attendance_assistant' } })
        .then(() => this.$emit('close'))
        .catch(() => {
          takeAttendanceEntry('/ai/chat')
          this.$message.error('未能打开 AI 工作台，请确认工作台权限。')
        })
    },
    scheduleCompleted(payload) {
      this.$emit('saved-schedule', { departmentId: payload.department_legacy_id, month: payload.month })
      if (this.ruleDraft && !this.savedVersion) this.activate('rule')
      else if (this.actions.length) this.activate('actions')
      else this.$emit('close')
    },
    activate(view) {
      this.active = view
      this.$nextTick(this.showReview)
    },
    showReview() {
      if (!this.visible || !this.active || !this.$refs.review) return
      this.$refs.panel.scrollTop = 0
      // 窄屏中审核区在对话下方，切稿后让用户先看到变更和警告。
      if (window.matchMedia('(max-width: 1180px)').matches) {
        this.$refs.review.scrollIntoView({ block: 'start' })
      }
    },
    async chat(messages, images) {
      if (this.busy || !this.validateActor()) return
      this.generating = true
      this.error = ''
      const pendingRule = this.ruleAccess && !this.savedVersion
      const pendingSchedule = this.scheduleAccess && !this.scheduleSaved
      try {
        const response = await chatAttendanceAi({
          department_legacy_id: this.departmentId, month: this.month, ...this.model, messages,
          current_rule_department_id: pendingRule ? this.ruleDraft.department_legacy_id : undefined,
          current_schedule_department_id: pendingSchedule ? this.scheduleDraft.department_legacy_id : undefined,
          current_rule_draft: pendingRule ? this.ruleInput() : undefined,
          current_schedule_draft: pendingSchedule ? {
            month: this.scheduleDraft.month, days: this.scheduleDraft.days.map(this.requestDay)
          } : undefined
        }, images)
        if (this._isDestroyed) return
        const rule = response.rule_draft
        const schedule = response.schedule_draft
        this.unchanged.rule = !!pendingRule && !rule
        this.unchanged.schedule = !!pendingSchedule && !schedule
        if (rule) this.setRuleDraft({ ...rule, can_save: response.can_save_rule === true })
        const updatedSchedule = schedule && this.setScheduleDraft({ ...schedule, can_save: response.can_save_schedule === true })
        if (response.action_drafts?.length) {
          this.actions = response.action_drafts
          this.capabilities = { can_verify: response.can_verify, can_sync: response.can_sync, can_export: response.can_export }
          this.actionSerial++
          this.activate('actions')
        } else if (rule || updatedSchedule) {
          this.activate(updatedSchedule && (!rule || response.last_updated === 'schedule') ? 'schedule' : 'rule')
        }
        return response
      } catch (error) {
        this.error = error.userMessage || '暂时无法生成草案，请重试。'
        if (error.errorCode === 'attendance_version_conflict') {
          const target = error.response.data.scope === 'rule' ? 'rule' : 'schedule'
          if (target === 'rule' ? pendingRule : pendingSchedule) {
            this.stale[target] = this.error
            this.activate(target)
          }
        }
      } finally {
        this.generating = false
      }
    },
    discardStale() {
      if (this.busy || !this.stale[this.active]) return
      this.stale[this.active] = ''
      this.error = ''
      if (this.active === 'rule') {
        this.setRuleDraft(null)
        this.activate(this.scheduleDraft ? 'schedule' : this.actions.length ? 'actions' : '')
      } else {
        this.scheduleDraft = null
        this.pendingRuleId = null
        this.scheduleSaved = false
        this.activate(this.ruleDraft ? 'rule' : this.actions.length ? 'actions' : '')
      }
      this.$emit('changed')
    }
  }
}
</script>

<style>
@media (min-width: 1181px) {
  .el-dialog__wrapper > .el-dialog.att-dialog.att-assistant-dialog > .el-dialog__body {
    display: flex;
    flex-direction: column;
    overflow: hidden;
    scrollbar-gutter: auto;
  }
}
</style>

<style scoped>
.assistant-columns {
  display: grid;
  flex: 1 1 auto;
  min-height: 0;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  grid-template-rows: minmax(0, 1fr);
  gap: 16px;
  height: auto;
  overflow-wrap: anywhere;
}

.assistant-header {
  row-gap: 6px;
}

.review {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-height: 0;
}

.review-tabs {
  flex: none;
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: minmax(0, 1fr);
  border-bottom: 1px solid #e2e8f0;
}

.review-tabs button {
  display: flex;
  gap: 4px 8px;
  align-items: baseline;
  justify-content: center;
  flex-wrap: wrap;
  padding: 8px 4px;
  border: 0;
  border-bottom: 3px solid transparent;
  background: #fff;
  color: #64748b;
  font-weight: 600;
  cursor: pointer;
}

.review-tabs button:hover,
.review-tabs button[aria-pressed=true] {
  color: #008b4b;
  border-bottom-color: currentColor;
}

.review-tabs span {
  font-size: 12px;
}

.review-panel {
  flex: 1;
  overflow-y: auto;
  scrollbar-gutter: stable;
}

.rule-review {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}

.rule-review > .att-toolbar strong {
  font-size: 16px;
  color: #00763f;
}

.rule-review label {
  font-weight: 600;
}

.rule-review .rule-preview {
  border: none;
  padding: 4px 0 0;
}

.issue {
  margin-bottom: 10px;
}

.assistant-footer {
  width: 100%;
  justify-content: flex-end;
}

.assistant-footer .att-muted {
  margin-right: auto;
  text-align: left;
}

.review-below {
  display: none;
}

@media (max-width: 1180px) {
  .review-position {
    display: none;
  }

  .review-below {
    display: inline;
  }

  .assistant-columns {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: auto auto;
  }

  .review-panel {
    flex: auto;
    overflow: visible;
  }
}

@media (max-width: 780px) {
  .assistant-footer,
  .assistant-header {
    justify-content: flex-start;
    gap: 6px;
  }

  .assistant-columns {
    gap: 10px;
  }

  .review-panel {
    padding: 10px;
  }
}
</style>
