<template>
  <div class="rule-panel">
    <div v-if="loading" class="sync-state" role="status">
      <i class="el-icon-loading" />正在核对钉钉考勤组和在职员工
    </div>
    <div v-else-if="error" class="sync-state" role="alert">
      <div class="att-warning">{{ error }}</div>
      <el-button class="att-soft" size="small" icon="el-icon-refresh" @click="load">重新拉取</el-button>
    </div>
    <section v-else-if="result" class="sync-state sync-result" aria-live="polite">
      <i class="el-icon-circle-check" aria-hidden="true" />
      <h3 class="att-title">同步结果</h3>
      <p>{{ result }}</p>
      <p v-for="(warning, index) in warnings" :key="index" class="att-warning">{{ warning }}</p>
    </section>
    <div v-else-if="preview" class="sync-preview">
      <section>
        <div class="att-toolbar">
          <h3 class="att-title">钉钉考勤组</h3>
          <span class="att-chip">全公司</span>
          <span class="att-muted">已绑定 {{ summary.total_bound }} 人 · 打卡 {{ summary.checked_count }} 人 · 免打卡 {{ summary.exempt_count }} 人</span>
          <el-button v-if="groups.length < preview.groups.length || allGroups" type="text" size="small"
            :aria-expanded="String(allGroups)" @click="allGroups = !allGroups">
            {{ allGroups ? '收起' : '查看全部 ' + preview.groups.length + ' 个组' }}
          </el-button>
        </div>
        <div class="group-cards">
          <article v-for="group in groups" :key="group.group_id" class="att-card">
            <div class="att-toolbar">
              <strong>{{ group.group_name }}</strong>
              <span class="att-chip">{{ group.rest_label }}</span>
            </div>
            <div>{{ group.active_shift ? shift(group.active_shift) : '暂无固定班次' }}</div>
            <div class="att-muted">
              {{ groupType(group.type) }}<template v-if="group.member_count != null"> · 共 {{ group.member_count }} 人</template>
              · 打卡绑定 {{ group.checked_count }} 人 · 免打卡名单 {{ group.exempt_count }} 人
            </div>
            <details v-if="group.summer_shift || group.winter_shift">
              <summary>查看冬夏班次</summary>
              <div v-if="group.summer_shift">夏令时 {{ shift(group.summer_shift) }}</div>
              <div v-if="group.winter_shift">冬令时 {{ shift(group.winter_shift) }}</div>
            </details>
          </article>
        </div>
        <p v-if="!groups.length" class="att-muted">钉钉暂无考勤组</p>
        <p v-for="(warning, index) in preview.general_warnings.concat(departmentIds.map(id => preview.future_warnings[id]).filter(Boolean))" :key="index" class="att-warning">{{ warning }}</p>
      </section>

      <section>
        <div class="att-toolbar">
          <el-checkbox v-model="company" :disabled="busy || !schedule.has_changes">
            <strong>同步公司默认上下班时间与周休</strong>
          </el-checkbox>
          <span v-if="!schedule.has_changes" class="att-muted">{{ schedule.group_name ? '已一致' : '暂无可同步的建议' }}</span>
          <span v-else-if="!company" class="att-muted">本次不更新</span>
          <span v-if="schedule.group_name" class="att-muted">依据 {{ schedule.group_name }}</span>
        </div>
        <div class="comparison" :class="{ muted: !company }">
          <div v-for="item in comparisons" :key="item.label">
            <span>{{ item.label }}</span>
            <span>{{ item.before }}</span>
            <template v-if="item.before !== item.after">
              <i class="el-icon-right" />
              <strong>{{ item.after }}</strong>
            </template>
            <span v-else class="att-muted">已一致</span>
          </div>
        </div>
      </section>

      <section>
        <div class="att-toolbar">
          <el-checkbox :value="departmentIds.length > 0" :disabled="busy || !changes.length"
            :indeterminate="departmentIds.length > 0 && departmentIds.length < changes.length"
            @change="toggleDepartments"><strong>同步各部门每周休息日</strong></el-checkbox>
          <span class="att-muted">将发布 {{ departmentIds.length }} 个部门的周休规则，保留值班、补休和调休</span>
          <el-button v-if="rows.length < departmentList.length || allDepartments" type="text" size="small"
            :aria-expanded="String(allDepartments)" @click="allDepartments = !allDepartments">
            {{ allDepartments ? '收起' : '查看全部 ' + departmentList.length + ' 个部门' }}
          </el-button>
        </div>
        <table v-if="rows.length" class="sync-table" aria-label="部门周休对比">
          <thead>
            <tr><th>部门 / 绑定人数</th><th>钉钉考勤组</th><th style="width: 31%">ERP 当前 → 同步后</th><th>说明</th></tr>
          </thead>
          <tbody>
            <tr v-for="dept in rows" :key="dept.department_legacy_id">
              <td data-label="部门 / 绑定人数">
                <el-checkbox v-if="dept.will_update" :value="departmentIds.includes(dept.department_legacy_id)"
                  :disabled="busy || !departments" @change="toggleDepartment(dept.department_legacy_id, $event)">
                  {{ dept.department_name }} · {{ dept.bound_count }} 人
                </el-checkbox>
                <span v-else>{{ dept.department_name }} · {{ dept.bound_count }} 人</span>
              </td>
              <td data-label="钉钉考勤组"><span>{{ dept.group_names.join('、') || '—' }}</span></td>
              <td data-label="ERP 当前 → 同步后">
                <span>
                  {{ dept.current_rest_label }}
                  <strong v-if="dept.historyOnly && departmentIds.includes(dept.department_legacy_id)">（补齐历史）</strong>
                  <strong v-else-if="dept.future_only && departmentIds.includes(dept.department_legacy_id)">（同步未来版本）</strong>
                  <strong v-else-if="departmentIds.includes(dept.department_legacy_id)"> → {{ dept.proposed_rest_label }}</strong>
                  <strong v-else-if="followsChange(dept)"> → {{ schedule.proposed.rest_label }}（跟随公司）</strong>
                  <span v-else-if="dept.will_update" class="att-muted">（未选择）</span>
                </span>
              </td>
              <td data-label="说明">
                <div>
                  <span v-if="dept.mixed" class="att-chip is-warn">混组 · 按个人判定</span>
                  <span v-else-if="dept.all_exempt || !dept.checked_count" class="att-chip is-muted">全员免打卡</span>
                  <span v-else-if="dept.will_update && departmentIds.includes(dept.department_legacy_id)" class="att-chip">
                    {{ dept.rule_expected_version ? '将更新' : '将新建' }}
                  </span>
                  <span v-else-if="followsChange(dept)" class="att-chip">沿用公司规则</span>
                  <span v-else-if="dept.will_update" class="att-muted">不发布</span>
                  <span v-else-if="!dept.note && !dept.will_update" class="att-muted">已一致</span>
                  <div v-if="dept.mixed" class="att-muted">
                    该部门存在多个钉钉考勤组，{{ profiles ? '同步后按个人所属考勤组精准判定。' : '本次不更新个人考勤组。' }}
                  </div>
                  <div v-else-if="!dept.all_exempt && dept.note && (!dept.will_update || departmentIds.includes(dept.department_legacy_id))"
                    class="att-muted">{{ dept.note }}</div>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-else class="att-muted">{{ departmentList.length ? '各部门周休已一致' : '暂无已绑定员工的部门' }}</p>
      </section>

      <section>
        <div class="att-toolbar">
          <el-checkbox v-model="profiles" :disabled="busy"><strong>同步全员个人钉钉考勤组与免打卡识别</strong></el-checkbox>
          <el-button v-if="summary.total_bound" type="text" size="small" :aria-expanded="String(showPeople)"
            @click="showPeople = !showPeople">{{ showPeople ? '收起明细' : '查看 ' + summary.total_bound + ' 人明细' }}</el-button>
        </div>
        <div class="att-toolbar exemptions">
          <span class="att-muted">免打卡 {{ summary.exempt_count }} 人</span>
          <span v-for="user in preview.exempt_users" :key="user.user_legacy_id" class="att-chip"
            :title="[user.department_name, user.reason].filter(Boolean).join(' · ')">{{ user.user_name }}</span>
        </div>
        <template v-if="showPeople">
          <table class="sync-table" aria-label="个人考勤组明细">
            <thead><tr><th>员工</th><th>部门</th><th>钉钉考勤组</th><th>判定依据</th></tr></thead>
            <tbody>
              <tr v-for="user in people" :key="user.user_legacy_id">
                <td data-label="员工">{{ user.user_name }}</td>
                <td data-label="部门">{{ user.department_name || '—' }}</td>
                <td data-label="钉钉考勤组">{{ user.group_name || '—' }}</td>
                <td data-label="判定依据">{{ user.is_exempt ? '免打卡' : user.rest_label }}</td>
              </tr>
            </tbody>
          </table>
          <attendance-pager :page="page" :per-page="perPage" :total="summary.total_bound" @change="changePage" />
        </template>
      </section>

      <section>
        <div class="att-toolbar">
          <el-checkbox v-model="recalculate" :disabled="busy || !range.total"><strong>同时重算已有历史考勤</strong></el-checkbox>
          <span v-if="range.total" class="att-muted">{{ range.from }} 至 {{ range.to }}，共 {{ range.total }} 条</span>
          <span v-else class="att-muted">暂无已同步的考勤记录</span>
        </div>
        <div v-if="recalculate" class="att-toolbar dates">
          <el-date-picker v-model="from" size="small" type="date" value-format="yyyy-MM-dd" :picker-options="dateOptions"
            aria-label="重算开始日期" popper-class="att-popper" :disabled="busy" :clearable="false" />
          <span>至</span>
          <el-date-picker v-model="to" size="small" type="date" value-format="yyyy-MM-dd" :picker-options="dateOptions"
            aria-label="重算结束日期" popper-class="att-popper" :disabled="busy" :clearable="false" />
          <span class="att-muted">每次最多 62 天</span>
        </div>
        <p v-if="range.total" class="att-muted">
          {{ profiles ? '重算时按个人考勤组纠正休息日和免打卡判定' : '重算时沿用已保存的个人考勤组' }}，保留人工核验结论和已结算值班记录。
        </p>
        <p v-if="problem" class="att-warning" role="alert">{{ problem }}</p>
      </section>
    </div>

    <attendance-ai-confirmation v-if="confirmation" :confirmation="confirmation" :saving="saving"
      @cancel="confirmation = null" @confirm="persist({ ...confirmation.payload, confirm_history: true })" />
  </div>
</template>

<script>
import { applyDingTalkAttendanceRules, previewDingTalkAttendanceRules } from '@/api/erp/attendance'
import AttendanceAiConfirmation from './AttendanceAiConfirmation.vue'
import AttendancePager from './AttendancePager.vue'
import { formatRestPolicy, seasonLabels } from './schedule'

export default {
  name: 'AttendanceDingTalkRuleSyncPanel',
  components: { AttendanceAiConfirmation, AttendancePager },
  data() {
    return {
      preview: null, loading: false, saving: false, confirmation: null, error: '', result: '', warnings: [],
      company: true, departments: true, profiles: true, excluded: [], recalculate: false, from: '', to: '',
      allGroups: false, allDepartments: false, showPeople: false, page: 1, perPage: 10
    }
  },
  computed: {
    busy() {
      return this.saving || !!this.confirmation
    },
    state() {
      const period = this.recalculate ? '重算 ' + this.from + ' 至 ' + this.to : '不重算历史考勤'
      const lastSync = this.preview?.synced_at
      return {
        loading: this.loading, saving: this.saving, busy: this.busy, result: !!this.result,
        canSubmit: !!this.preview && !this.result && !this.busy && !this.problem,
        hint: this.preview && !this.result ? period + (lastSync ? ' · 上次同步 ' + lastSync : '') : ''
      }
    },
    summary() {
      return this.preview.user_profiles_summary
    },
    groups() {
      // 免打卡名单可以在多个组中重复，不能把它加到参与打卡人数上作为绑定总数。
      const groups = [...this.preview.groups].sort((a, b) => b.checked_count - a.checked_count || b.member_count - a.member_count)
      const active = groups.filter(item => item.checked_count)
      return this.allGroups || !active.length ? groups : active
    },
    schedule() {
      return this.preview.company_schedule
    },
    comparisons() {
      const { current, proposed } = this.schedule
      const shifts = ['summer', 'winter'].map(key => ({
        label: seasonLabels[key], before: this.shift(current[key]), after: this.shift(proposed[key])
      }))
      return [...shifts, {
        label: '周休', before: current.rest_label || formatRestPolicy(current), after: proposed.rest_label || formatRestPolicy(proposed)
      }]
    },
    departmentList() {
      // “跟随公司”取决于本次是否更新公司周休，两个选项均使用后端按同一份钉钉数据算出的建议。
      const list = this.company ? this.preview.departments : this.preview.departments_without_company
      if (!this.recalculate || !this.from) return list
      return list.map(dept => dept.history_before && this.from < dept.history_before
        ? { ...dept, will_update: true, historyOnly: true, note: dept.history_before + ' 前周休不同' }
        : dept)
    },
    changes() {
      return this.departmentList.filter(dept => dept.will_update)
    },
    rows() {
      const rows = this.departmentList.filter(dept =>
        this.allDepartments || dept.will_update || dept.mixed || !dept.checked_count || dept.note || this.followsChange(dept))
      return rows.sort((a, b) => Number(b.will_update) - Number(a.will_update))
    },
    departmentIds() {
      if (!this.departments) return []
      return this.changes.map(dept => dept.department_legacy_id).filter(id => !this.excluded.includes(id))
    },
    people() {
      return this.preview.user_profiles.slice((this.page - 1) * this.perPage, this.page * this.perPage)
    },
    range() {
      return this.preview.existing_daily_range
    },
    dateOptions() {
      const min = new Date(this.range.from + 'T00:00:00')
      const max = new Date(this.range.to + 'T00:00:00')
      return { disabledDate: date => date < min || date > max }
    },
    problem() {
      if (!this.preview) return ''
      if (!this.company && !this.departmentIds.length && !this.profiles && !this.recalculate) return '请至少选择一项同步或重算内容。'
      if (!this.recalculate) return ''
      if (!this.from || !this.to || this.to < this.from || this.from < this.range.from || this.to > this.range.to) {
        return '请在已有考勤范围内选择有效的起止日期。'
      }
      if (Date.parse(this.to) - Date.parse(this.from) > 61 * 86400000) return '重算日期范围不能超过 62 天。'
      return ''
    }
  },
  watch: {
    state: {
      immediate: true,
      handler(state) {
        this.$emit('state', state)
      }
    }
  },
  created() {
    this.load()
  },
  methods: {
    groupType(type) {
      return { FIXED: '固定班制', TURN: '排班制', NONE: '自由工时' }[type] || type
    },
    shift(item) {
      return item ? item.work_start + '–' + item.work_end + ' · 午休 ' + Number(item.lunch_hours) + ' 小时' : '—'
    },
    followsChange(dept) {
      // 取消发布部门规则只保留原继承关系，公司周休变更仍会传递给跟随公司的部门。
      return this.company && dept.current_rest_schedule?.mode === 'inherit_company' &&
        this.schedule.current.rest_label !== this.schedule.proposed.rest_label
    },
    changePage(page, perPage) {
      this.page = page
      this.perPage = perPage
    },
    toggleDepartments(value) {
      this.departments = value
      if (value) this.excluded = []
    },
    toggleDepartment(id, value) {
      this.excluded = value ? this.excluded.filter(item => item !== id) : [...this.excluded, id]
    },
    async load() {
      if (this.loading || this.busy || this.result) return
      this.loading = true
      this.error = ''
      this.preview = null
      try {
        this.preview = await previewDingTalkAttendanceRules()
        this.company = this.schedule.has_changes
        this.departments = this.profiles = true
        this.excluded = []
        this.allGroups = this.allDepartments = this.showPeople = this.recalculate = false
        this.changePage(1, 10)
        this.from = this.range.default_from
        this.to = this.range.default_to
      } catch (error) {
        this.preview = null
        this.error = error.userMessage || '钉钉考勤规则读取失败，请重新拉取。'
      } finally {
        this.loading = false
      }
    },
    submit() {
      if (!this.state.canSubmit) return
      const payload = {
        sync_company_schedule: this.company,
        sync_department_rules: this.departmentIds.length > 0,
        sync_user_profiles: this.profiles,
        recalculate_existing: this.recalculate,
        expected_company_version: this.preview.company_version,
        expected_profiles_version: this.preview.profiles_version,
        preview_token: this.preview.preview_token || undefined
      }
      if (this.departmentIds.length) payload.department_ids = this.departmentIds
      if (this.recalculate) {
        payload.recalculate_from = this.from
        payload.recalculate_to = this.to
      }
      this.persist(payload)
    },
    async persist(payload) {
      if (this.saving) return
      this.saving = true
      try {
        const data = await applyDingTalkAttendanceRules(payload)
        this.confirmation = null
        const parts = []
        if (data.company_updated) parts.push('已更新公司作息')
        if (payload.sync_department_rules) parts.push('更新 ' + data.departments_updated + ' 个部门')
        if (payload.sync_user_profiles) parts.push('同步 ' + data.profiles_updated + ' 人，其中免打卡 ' + data.exempt_count + ' 人')
        if (payload.recalculate_existing) parts.push('重算 ' + data.recalculated_count + ' 条考勤')
        this.result = ['钉钉规则同步完成', ...parts].join('，') + '。'
        this.warnings = data.warnings || []
        this.$message.success(this.result)
        // 只刷新工作台，保留结果和另一分项尚未提交的选择。
        this.$emit('changed')
      } catch (error) {
        const { status, data } = error.response || {}
        this.confirmation = null
        // 仅对后端明确要求的历史重算复用原提交内容。版本变化及网络超时均须重新核对。
        if (status === 409 && data?.requires_confirmation === true && payload.recalculate_existing && !payload.confirm_history) {
          const period = payload.recalculate_from + ' 至 ' + payload.recalculate_to
          this.confirmation = { payload, message: '将重算全公司 ' + period + ' 的已有考勤，可能影响已结薪月份。人工核验结论与已结算值班记录将保留。' }
        } else if (!error.response || [401, 403, 409].includes(status)) {
          this.preview = null
          this.error = error.response ? error.userMessage || '请重新拉取并核对钉钉规则。' : '暂未收到同步结果，请重新拉取并核对上次同步时间后再操作。'
        } else {
          this.$message.error(error.userMessage || '同步失败，请重试。')
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.rule-panel {
  display: flex;
  flex-direction: column;
  min-height: 100%;
}

.sync-preview .att-toolbar > .el-button {
  margin-left: auto;
}

.sync-state {
  display: grid;
  justify-items: center;
  align-content: center;
  flex: 1;
  gap: 12px;
  color: #64748b;
}

.sync-state i {
  color: #008b4b;
  font-size: 26px;
}

.sync-result {
  color: #1e293b;
  text-align: center;
}

.sync-result p {
  margin: 0;
}

.sync-preview section + section {
  border-top: 1px solid #e2e8f0;
  margin-top: 14px;
  padding-top: 14px;
}

.sync-preview .att-title,
.sync-preview .el-checkbox {
  margin: 0;
}

.sync-preview p,
.exemptions,
.dates,
.sync-table {
  margin: 8px 0 0;
}

.group-cards {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  margin-top: 8px;
}

.group-cards article {
  display: grid;
  gap: 4px;
  background: #f8fafc;
  padding: 10px 12px;
}

.group-cards .att-toolbar {
  justify-content: space-between;
  gap: 6px;
}

.group-cards details {
  font-size: 12px;
  color: #475569;
}

.group-cards summary {
  color: #00763f;
  cursor: pointer;
}

.group-cards summary:hover {
  text-decoration: underline;
}

.comparison {
  display: grid;
  gap: 5px;
  padding: 8px 0 0 24px;
  color: #475569;
}

.comparison > div {
  display: grid;
  grid-template-columns: 52px minmax(0, 210px) 18px minmax(0, 1fr);
  align-items: center;
  gap: 4px 10px;
}

.comparison .att-muted {
  grid-column: span 2;
}

.comparison strong,
.comparison i,
.sync-table strong {
  color: #00763f;
}

.comparison.muted strong,
.comparison.muted i {
  color: #64748b;
}

.sync-table {
  table-layout: fixed;
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  text-align: left;
}

.sync-table th,
.sync-table td {
  padding: 8px;
  border-bottom: 1px solid #f1f5f9;
}

.sync-table th {
  background: #f8fafc;
  font-weight: 600;
  color: #475569;
}

.sync-table .el-checkbox {
  display: flex;
  align-items: center;
}

.dates .el-date-editor {
  width: 156px;
}

@media (max-width: 660px) {
  .group-cards {
    grid-template-columns: minmax(0, 1fr);
  }

  .comparison > div {
    grid-template-columns: 48px minmax(0, 1fr);
    gap: 2px 8px;
  }

  .comparison i {
    text-align: center;
  }

  .comparison .att-muted {
    grid-column: 2;
  }

  .sync-table,
  .sync-table tbody,
  .sync-table tr {
    display: block;
  }

  .sync-table thead {
    display: none;
  }

  .sync-table tr {
    padding: 6px 10px;
    background: #f8fafc;
    border-radius: 8px;
    margin-top: 8px;
  }

  .sync-table td {
    display: grid;
    grid-template-columns: 106px minmax(0, 1fr);
    gap: 8px;
    border: 0;
    padding: 3px 0;
  }

  .sync-table td::before {
    content: attr(data-label);
    color: #64748b;
    font-size: 12px;
  }
}
</style>
