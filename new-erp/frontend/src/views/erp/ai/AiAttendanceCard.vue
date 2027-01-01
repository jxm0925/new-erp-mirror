<template>
  <section class="att-workspace att-card workbench-review" aria-label="考勤审核卡片">
    <header class="att-toolbar">
      <strong><i class="el-icon-date" /> {{ departmentName }} · 考勤审核</strong>
      <el-button v-if="$can('attendance.view')" type="text" size="mini" :disabled="busy" @click="goToAttendance()">
        打开考勤页 ↗
      </el-button>
    </header>
    <div v-if="error" role="alert" class="att-warning">{{ error }}</div>
    <div v-if="!hasContent" class="att-muted">当前权限范围内没有可查看的审核内容。</div>
    <section v-if="ruleDraft" class="review-section">
      <div class="att-toolbar">
        <h4 class="att-title">{{ ruleDraft.department_name || departmentName }} · 值班与补休规则</h4>
        <span v-if="savedVersion" class="att-chip">{{ ruleSavedLabel }}</span>
        <span v-else-if="!ruleAccess" class="att-chip is-muted">只读</span>
        <span v-else-if="!ruleDraft.effective_confirmed" class="att-chip is-warn">请在对话中确认生效日</span>
        <span v-else class="att-chip">{{ ruleDraft.enabled ? ruleDraft.effective_from + ' 起生效' : '未启用' }}</span>
      </div>
      <div>{{ ruleDraft.change_summary || '未填写变更说明' }}</div>
      <div v-for="(warning, i) in ruleDraft.warnings" :key="i" class="att-warning">{{ warning }}</div>
      <div v-if="!savedVersion && ruleDraft.recalculate_existing" class="att-warning">
        将重算生效日起适用该版本的排班、考勤及补休，请核对已结薪月份。
      </div>
      <div v-if="stale.rule" role="alert" class="att-warning">{{ stale.rule }}</div>
      <details ref="rule">
        <summary>查看 {{ ruleDraft.diffs.length }} 项变更与{{ ruleDraft.uses_example_staff ? '示例' : '真人' }}试算</summary>
        <attendance-rule-preview :preview="ruleDraft" :version-label="versionLabel" />
      </details>
      <div v-if="!savedVersion" class="att-toolbar">
        <el-button size="small" type="success" :loading="saving && savingKind === 'rule'" :disabled="!canSaveRule" @click="saveRule">
          确认保存规则
        </el-button>
        <el-button size="small" type="text" :disabled="busy || !ruleAccess || !!stale.rule" @click="goToAttendance('rule')">
          去考勤页细调
        </el-button>
      </div>
    </section>
    <section v-if="scheduleDraft" ref="schedule" class="review-section">
      <div class="att-toolbar">
        <h4 class="att-title">{{ scheduleDraft.department_name || departmentName }} · 部门排班</h4>
        <span v-if="!scheduleAccess" class="att-chip is-muted">只读</span>
      </div>
      <div v-if="stale.schedule" role="alert" class="att-warning">{{ stale.schedule }}</div>
      <div v-else-if="rechecking" class="att-muted"><i class="el-icon-loading" /> 正在按新规则核对排班…</div>
      <div v-else-if="pendingRuleId" class="att-warning">
        {{ reviewError }}
        <el-button type="text" :disabled="busy || !scheduleAccess" @click="reviewSchedule">按新规则重新核对</el-button>
      </div>
      <div v-else-if="sameDepartment && !savedVersion && !scheduleSaved" class="att-muted">
        当前排班按已生效的规则生成，建议先保存规则，再核对排班。
      </div>
      <attendance-ai-schedule-preview compact :draft="scheduleDraft" :saved="scheduleSaved" />
      <div class="att-toolbar">
        <el-button v-if="!scheduleSaved" size="small" type="success" :disabled="!canSaveSchedule"
          :loading="saving && savingKind === 'schedule'" @click="saveSchedule">审核通过，保存排班</el-button>
        <el-button size="small" type="text" :disabled="busy" @click="goToAttendance('schedule')">前往考勤月历</el-button>
      </div>
    </section>
    <attendance-ai-action-cards v-if="actions.length" :drafts="actions" :capabilities="card" :disabled="busy"
      :validate-actor="validateActor" :receipts="receipts.actions" @busy="executing = $event" @receipt="saveActions" />
    <section v-for="(item, i) in suggestions" :key="'memory-' + i" class="review-section">
      <h4 class="att-title">{{ item.department_name || departmentName }} · {{ item.scope === 'rule' ? '规则' : '排班' }}习惯</h4>
      <div>{{ item.content }}</div>
      <div v-if="item.reason" class="att-muted">{{ item.reason }}</div>
      <div class="att-toolbar">
        <span v-if="receipts.memories[item.receipt_id]" class="att-chip">✓ 已记住</span>
        <el-button v-else type="text" size="small" :disabled="busy || !item.can_save" :loading="remembering === i"
          @click="remember(item, i)">记住这条习惯</el-button>
      </div>
    </section>
    <attendance-ai-confirmation v-if="confirmation" :confirmation="confirmation" :saving="saving"
      @cancel="confirmation = null" @confirm="confirmSave" />
  </section>
</template>

<script>
import { addAttendanceAiMemory } from '@/api/erp/attendance'
import AttendanceRulePreview from '../hr/attendance/AttendanceRulePreview.vue'
import AttendanceAiSchedulePreview from '../hr/attendance/AttendanceAiSchedulePreview.vue'
import AttendanceAiActionCards from '../hr/attendance/AttendanceAiActionCards.vue'
import attendanceAiReview from '../hr/attendance/attendanceAiReview'
import { setAttendanceEntry, takeAttendanceEntry } from '../hr/attendance/attendanceAiNavigation'
import '../hr/attendance/attendance.css'

export default {
  name: 'AiAttendanceCard',
  components: { AttendanceRulePreview, AttendanceAiSchedulePreview, AttendanceAiActionCards },
  mixins: [attendanceAiReview],
  props: {
    card: { type: Object, required: true },
    validateActor: { type: Function, required: true },
    receiptKey: { type: String, required: true }
  },
  data() {
    return {
      executing: false, remembering: null,
      receipts: { actions: {}, memories: {} }
    }
  },
  computed: {
    actions() { return this.card.action_drafts || [] },
    suggestions() { return this.card.memory_suggestions || [] },
    hasContent() { return this.ruleDraft || this.scheduleDraft || this.actions.length || this.suggestions.length },
    departmentName() { return this.card.department_name || '当前授权范围' },
    ruleAccess() { return !!this.ruleDraft && this.card.can_save_rule === true },
    scheduleAccess() { return !!this.scheduleDraft && this.card.can_save_schedule === true },
    sameDepartment() { return this.ruleDraft?.department_legacy_id === this.scheduleDraft?.department_legacy_id },
    busy() { return this.saving || this.rechecking || !!this.confirmation || this.executing || this.remembering !== null }
  },
  created() {
    if (this.card.rule_draft) this.setRuleDraft({ ...this.card.rule_draft })
    if (this.card.schedule_draft) this.setScheduleDraft(this.card.schedule_draft)
    // 刷新或切回历史消息时只恢复按钮的完成状态。真实授权和并发校验仍以正式接口为准。
    try {
      const stored = JSON.parse(sessionStorage.getItem(this.receiptKey))
      if (stored?.actions && stored?.memories) this.receipts = stored
      if (this.ruleDraft && stored?.rule === this.ruleDraft.proposed_version) this.savedVersion = stored.rule
      if (this.scheduleDraft && stored?.schedule === this.scheduleDraft.month) this.scheduleSaved = true
    } catch { /* 禁用浏览器存储时仍可在本轮核对执行结果。 */ }
  },
  watch: {
    savedVersion(value) {
      if (value) this.record('rule', value)
    }
  },
  methods: {
    record(field, value) {
      this.$set(this.receipts, field, value)
      try { sessionStorage.setItem(this.receiptKey, JSON.stringify(this.receipts)) } catch { /* 仅保留本次展示状态。 */ }
    },
    saveActions(value) { this.record('actions', value) },
    activate(kind) {
      this.$nextTick(() => {
        if (kind === 'rule' && this.$refs.rule) this.$refs.rule.open = true
        if (kind === 'schedule') this.$refs.schedule?.scrollIntoView({ block: 'nearest' })
      })
    },
    scheduleCompleted(payload) { this.record('schedule', payload.month) },
    async remember(item, index) {
      if (this.busy || !item.can_save || this.receipts.memories[item.receipt_id] || !this.validateActor()) return
      this.remembering = index
      try {
        const { department_legacy_id, scope, content } = item
        await addAttendanceAiMemory({ department_legacy_id, scope, content })
        this.record('memories', { ...this.receipts.memories, [item.receipt_id]: true })
      } catch (error) {
        this.$message.error(error.userMessage || '未能记住该习惯。')
      } finally {
        this.remembering = null
      }
    },
    goToAttendance(kind) {
      if (this.busy || !this.validateActor() || !this.$can('attendance.view')) return
      const draft = kind === 'rule' ? this.ruleDraft : null
      if (draft && (!this.ruleAccess || this.stale.rule || this.savedVersion)) return
      const calendar = kind === 'schedule' ? this.scheduleDraft : null
      const departmentId = (draft || calendar || this.card).department_legacy_id || null
      setAttendanceEntry('/hr/attendance', { departmentId, draft, month: calendar?.month })
      this.$router.push('/hr/attendance').catch(() => {
        takeAttendanceEntry('/hr/attendance')
        this.$message.error('未能打开考勤页，请确认考勤查看权限。')
      })
    }
  }
}
</script>

<style scoped>
.workbench-review,
.review-section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}

.workbench-review {
  margin-top: 12px;
  width: 100%;
  border-color: #c9e5d5;
  background: linear-gradient(180deg, #f0fdf4, #fff 86px);
}

.workbench-review header {
  justify-content: space-between;
  color: #00763f;
  font-size: 14px;
}

.review-section {
  padding-top: 12px;
  border-top: 1px solid #e2e8f0;
}

.review-section .att-title {
  margin-bottom: 0;
}

.review-section summary {
  color: #008b4b;
  font-weight: 600;
  cursor: pointer;
}

.review-section details[open] summary {
  margin-bottom: 8px;
}

@media (max-width: 780px) {
  .workbench-review {
    padding: 10px;
  }
}
</style>
