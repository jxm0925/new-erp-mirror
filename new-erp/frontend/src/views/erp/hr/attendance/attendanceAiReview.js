import { reviewDutySchedule, saveDutyRuleVersion, saveMonthlyDutySchedules } from '@/api/erp/attendance'
import { dayRequest } from './schedule'
import AttendanceAiConfirmation from './AttendanceAiConfirmation.vue'

// 对话框与工作台仅决定草案如何展示。审核、版本锁、二次确认和保存后的重新核对必须走同一条路径。
export default {
  components: { AttendanceAiConfirmation },
  data() {
    return {
      ruleDraft: null, scheduleDraft: null, savedVersion: null, scheduleSaved: false,
      saving: false, savingKind: '', rechecking: false, confirmation: null,
      error: '', stale: { rule: '', schedule: '' }, unchanged: { rule: false, schedule: false },
      pendingRuleId: null, reviewError: ''
    }
  },
  computed: {
    changedCount() { return this.scheduleDraft?.changed_dates.length || 0 },
    ruleSavedLabel() { return this.savedVersion ? '✓ 已保存（v' + this.savedVersion + '）' : '' },
    versionLabel() {
      const current = this.ruleDraft.current?.version_no
      const before = this.ruleDraft.comparison_label || (current ? '当前 v' + current : '原规则')
      return this.savedVersion ? '保存时对比 · v' + this.savedVersion : before + ' → 拟定 v' + this.ruleDraft.proposed_version
    },
    canSaveRule() {
      return this.ruleAccess && !this.busy && !this.stale.rule && !this.savedVersion &&
        this.ruleDraft?.ready_to_apply && this.ruleDraft.effective_confirmed
    },
    canSaveSchedule() {
      return this.scheduleAccess && !this.busy && !this.stale.schedule && !this.pendingRuleId && !this.scheduleSaved && this.changedCount > 0
    }
  },
  methods: {
    setRuleDraft(draft) {
      this.ruleDraft = draft
      this.savedVersion = null
      this.stale.rule = ''
      this.unchanged.rule = false
    },
    setScheduleDraft(draft) {
      // 比较、续聊和正式保存必须取同一目标月历的锁，不能借用外部正在浏览的月份或部门。
      const base = draft.calendar
      if (!base || !draft.department_legacy_id || base.department_legacy_id !== draft.department_legacy_id ||
        draft.month !== base.month || draft.days.length !== base.days.length || draft.days.some((day, i) =>
          day.date !== base.days[i].date || day.lock_version !== base.days[i].lock_version || day.rule_id !== base.days[i].rule_id ||
          day.day_type !== base.days[i].day_type)) {
        this.error = '草案与目标月历不一致，请刷新后重新生成。'
        if (this.scheduleDraft) this.stale.schedule = this.error
        return false
      }
      this.scheduleDraft = draft
      this.scheduleSaved = false
      this.stale.schedule = ''
      this.pendingRuleId = null
      this.unchanged.schedule = false
      return true
    },
    requestDay(day) {
      const self = this.scheduleDraft.calendar.editable_user_legacy_id
      const rows = self ? day.schedules.filter(row => row.user_legacy_id === self &&
        (row.department_legacy_id == null || row.department_legacy_id === this.scheduleDraft.department_legacy_id)) : day.schedules
      return { ...dayRequest(day, rows), rule_id: day.rule_id }
    },
    ruleInput() {
      const draft = this.ruleDraft
      return {
        expected_version: draft.expected_version, effective_from: draft.effective_from,
        effective_confirmed: draft.effective_confirmed, proposed_rule: draft.proposed_rule,
        enabled: draft.enabled, recalculate_existing: draft.recalculate_existing, change_summary: draft.change_summary
      }
    },
    saveRule() {
      if (!this.canSaveRule) return
      const { proposed_rule, effective_confirmed, ...fields } = this.ruleInput()
      if (!effective_confirmed) return
      return this.persist('rule', {
        ...fields, department_legacy_id: this.ruleDraft.department_legacy_id, rule_json: proposed_rule,
        ai_assisted: !!this.ruleDraft.ai_assisted, confirm_history: false
      })
    },
    saveSchedule() {
      if (!this.canSaveSchedule) return
      const changed = new Set(this.scheduleDraft.changed_dates)
      const days = this.scheduleDraft.days.filter(day => changed.has(day.date)).map(this.requestDay)
      return this.persist('schedule', {
        department_legacy_id: this.scheduleDraft.department_legacy_id, month: this.scheduleDraft.month, days, ignore_leave_conflict: false
      })
    },
    confirmSave() {
      if (this.saving || !this.confirmation) return
      // 二次确认只重交刚才冲突的内容，绝不替换版本锁，也不把本次确认带到下一份草案。
      const { rows, payload } = this.confirmation
      if (rows && this.scheduleAccess) return this.persist('schedule', { ...payload, ignore_leave_conflict: true })
      if (!rows && this.ruleAccess) return this.persist('rule', { ...payload, confirm_history: true })
    },
    async persist(kind, payload) {
      if (this.saving || !this.validateActor()) return
      this.saving = true
      this.savingKind = kind
      this.error = ''
      try {
        if (kind === 'rule') {
          const saved = await saveDutyRuleVersion(payload)
          this.$message.success('部门规则 v' + saved.version_no + ' 已保存')
          this.ruleSaved(saved, this.ruleDraft)
        } else {
          await saveMonthlyDutySchedules(payload)
          this.scheduleSaved = true
          this.unchanged.schedule = false
          this.$message.success(payload.month + ' 排班已保存，共更新 ' + payload.days.length + ' 天')
          this.scheduleCompleted(payload)
        }
        this.confirmation = null
      } catch (error) {
        this.confirmation = null
        const message = error.userMessage || '保存失败，请核对后重试'
        const data = error.response?.data
        if (error.response?.status === 409) {
          if (kind === 'rule' && payload.recalculate_existing && !payload.confirm_history && message.includes('重算涉及历史考勤')) {
            this.confirmation = { payload, message: (this.ruleDraft.department_name || this.departmentName) + ' 将从 ' + payload.effective_from +
              ' 起重算适用本版本的排班、考勤及补休，可能影响已结薪月份。请确认已核对范围。' }
            return
          }
          if (kind === 'schedule' && data.error_code === 'leave_conflict' && data.conflicts?.length) {
            this.confirmation = { payload, message, rows: data.conflicts }
            return
          }
          this.stale[kind] = message
          this.activate(kind)
        }
        if (error.response?.status === 403) this.stale[kind] = message
        this.$message.error(message)
      } finally {
        this.saving = false
        this.savingKind = ''
      }
    },
    ruleSaved(saved, preview) {
      // 也接收手动表单的保存结果。若手动修改后没有重新试算，展示实际保存的配置，不能沿用此前的试算。
      this.ruleDraft = {
        ...preview, department_legacy_id: saved.department_legacy_id || preview.department_legacy_id,
        proposed_rule: saved.rule_json, change_summary: saved.change_summary, enabled: saved.enabled,
        effective_from: saved.effective_from, effective_confirmed: true, ready_to_apply: false,
        diffs: preview.diffs || [], simulations: preview.simulations || [], warnings: []
      }
      this.savedVersion = saved.version_no
      this.unchanged.rule = false
      this.stale.rule = ''
      this.$emit('changed')
      if (!this.scheduleDraft || this.scheduleSaved || this.scheduleDraft.department_legacy_id !== this.ruleDraft.department_legacy_id) return this.activate('rule')
      this.activate('schedule')
      if (saved.enabled && !this.stale.schedule && this.scheduleDraft.days.some(day => day.date >= saved.effective_from)) {
        this.pendingRuleId = saved.id
        this.reviewSchedule()
      }
    },
    async reviewSchedule() {
      if (this.rechecking || !this.pendingRuleId || !this.scheduleAccess || !this.validateActor()) return
      this.rechecking = true
      this.reviewError = ''
      try {
        const draft = await reviewDutySchedule({
          department_legacy_id: this.scheduleDraft.department_legacy_id, month: this.scheduleDraft.month, saved_rule_id: this.pendingRuleId,
          days: this.scheduleDraft.days.map(day => ({ ...this.requestDay(day), day_type: day.day_type })),
          original_days: this.ruleDraft.recalculate_existing ? this.scheduleDraft.calendar.days.map(this.requestDay) : undefined
        })
        this.setScheduleDraft({ ...draft, department_name: this.scheduleDraft.department_name })
      } catch (error) {
        this.reviewError = error.userMessage || '规则已保存，排班尚未重新核对。'
        if ([403, 409, 422].includes(error.response?.status)) this.stale.schedule = this.reviewError
      } finally {
        this.rechecking = false
      }
    }
  }
}
