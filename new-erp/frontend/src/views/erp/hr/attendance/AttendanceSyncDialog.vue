<template>
  <el-dialog
    :visible="true" title="同步钉钉" width="820px" custom-class="att-dialog att-sync-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :show-close="!busy" :close-on-press-escape="!busy" @close="close"
  >
    <div class="sync-tabs">
      <div class="sync-tab-list" role="tablist" aria-label="钉钉同步内容">
        <button v-for="(tab, index) in tabs" :id="'sync-tab-' + tab.key" :key="tab.key" ref="tabButtons"
          type="button" role="tab" :aria-controls="'sync-panel-' + tab.key" :aria-selected="String(active === tab.key)"
          :tabindex="active === tab.key ? 0 : -1" :disabled="busy" @click="selectTab(tab.key)"
          @keydown.left.prevent="moveTab(index - 1)" @keydown.right.prevent="moveTab(index + 1)">
          {{ tab.label }}
        </button>
      </div>
      <el-button v-if="active === 'rules' && meta.dingtalk_enabled && !rules.result"
        type="text" size="small" icon="el-icon-refresh" :disabled="busy || rules.loading"
        @click="$refs.rulePanel.load()">重新拉取钉钉</el-button>
    </div>

    <div v-if="canSyncRecords" v-show="active === 'records'" id="sync-panel-records" ref="records" class="sync-body sync-content"
      role="tabpanel" aria-labelledby="sync-tab-records">
      <template v-if="saving || summary">
        <section class="att-card sync-progress">
          <div class="progress-heading">
            <div>
              <h3>{{ summary ? '同步结果' : '正在同步钉钉考勤与审批…' }}</h3>
              <div class="progress-range">{{ scopeName }} · {{ range.date_from }} 至 {{ range.date_to }}</div>
            </div>
            <div class="progress-value">
              <strong v-if="summary" class="progress-badge" role="status">
                <i class="el-icon-success" aria-hidden="true"></i>同步完成 · 100%
              </strong>
              <strong v-else class="progress-percent">{{ percent }}%</strong>
              <span class="att-muted">已耗时 {{ elapsed }} 秒</span>
            </div>
          </div>
          <div class="progress-track" role="progressbar" aria-label="考勤同步进度"
            :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-fill" :style="{ width: percent + '%' }"></div>
          </div>
          <div v-if="!summary" class="progress-detail" role="status">
            <i class="el-icon-loading" aria-hidden="true"></i>{{ progress.detail || '正在确认同步范围和权限' }}
          </div>
          <template v-else>
            <div class="sync-totals">
              <div>员工 <strong>{{ summary.employee_count }}</strong> 人</div>
              <div>日考勤 <strong>{{ summary.daily_count }}</strong> 条</div>
              <div v-if="summary.sources.approvals">审批单 <strong>{{ summary.approval_count }}</strong> 张</div>
            </div>
            <div v-if="summary.sources.approvals" class="att-toolbar">
              <span v-for="(count, type) in summary.approval_counts" :key="type" class="att-chip">
                {{ approvalTypes[type] }} {{ count }} 张
              </span>
              <span class="att-muted">{{ summary.approval_range_note }}</span>
            </div>
            <div v-for="(warning, index) in summary.warnings" :key="index" class="att-warning">{{ warning }}</div>
          </template>
        </section>
        <ol v-if="progress.stages.length" class="att-card sync-stages" :class="{ 'is-finished': summary }" aria-label="同步步骤">
          <li v-for="stage in progress.stages" :key="stage.key" class="sync-stage" :class="'is-' + stage.status">
            <i :class="stageStates[stage.status].icon" aria-hidden="true"></i>
            <strong>{{ stage.label }}</strong>
            <span class="stage-detail">{{ stage.detail }}</span>
            <span class="stage-status">{{ stageStates[stage.status].label }}</span>
          </li>
        </ol>
      </template>
      <template v-else>
        <div v-if="error" role="alert" class="att-warning">{{ error }}</div>
        <div class="sync-info">
          每日 {{ meta.scheduled_time }} 自动同步近 {{ meta.scheduled_days }} 天的考勤，单次手动同步最多 31 天，截止日期不能晚于今天。
        </div>
        <section class="att-card">
          <h3 class="att-title">同步范围与内容</h3>
          <div class="sync-row">
            <strong>同步日期范围</strong>
            <div class="sync-dates">
              <el-date-picker
                v-model="range.date_from" size="small" type="date" value-format="yyyy-MM-dd"
                :picker-options="pickerOptions" :clearable="false" :disabled="saving"
                aria-label="同步开始日期" placeholder="开始日期" popper-class="att-popper"
              />
              <span class="att-muted">至</span>
              <el-date-picker
                v-model="range.date_to" size="small" type="date" value-format="yyyy-MM-dd"
                :picker-options="pickerOptions" :clearable="false" :disabled="saving"
                aria-label="同步结束日期" placeholder="结束日期" popper-class="att-popper"
              />
            </div>
          </div>
          <div class="sync-row">
            <strong>员工范围</strong>
            <el-radio-group v-if="syncScope === 'all'" v-model="scope" :disabled="saving" class="att-toolbar">
              <el-radio v-if="meta.department_legacy_id" label="department">{{ departmentName }}</el-radio>
              <el-radio label="all">全公司</el-radio>
            </el-radio-group>
            <span v-else>{{ scopeName }}</span>
          </div>
          <div class="sync-row">
            <strong>同步数据类型</strong>
            <div class="sync-types">
              <el-checkbox v-for="(label, key) in sources" :key="key" v-model="options[key]" :disabled="saving">
                {{ label }}
              </el-checkbox>
            </div>
          </div>
          <div class="sync-row">
            <strong>考勤与补休</strong>
            <span class="att-muted">按各日期生效的规则自动核算，保留人工核验结果。</span>
          </div>
        </section>
        <div v-if="problem" role="alert" class="att-warning">{{ problem }}</div>
      </template>
    </div>
    <div v-if="canSyncRules" v-show="active === 'rules'" id="sync-panel-rules" class="sync-body"
      role="tabpanel" aria-labelledby="sync-tab-rules">
      <div v-if="!meta.dingtalk_enabled" class="att-warning" role="alert">请先配置并启用钉钉企业应用后再同步钉钉规则。</div>
      <attendance-ding-talk-rule-sync-panel v-else-if="rulesVisited" ref="rulePanel"
        @state="rules = $event" @changed="$emit('changed')" />
    </div>

    <div slot="footer" class="att-toolbar sync-footer" :class="{ 'records-footer': active === 'records' }">
      <span v-if="active === 'rules' && rules.hint" class="att-muted">{{ rules.hint }}</span>
      <el-button v-if="active === 'records' && summary" key="again" size="small" :disabled="busy" @click="summary = null">继续同步</el-button>
      <el-button key="close" size="small" :disabled="busy" @click="close">{{ hasResult ? '关闭' : '取消' }}</el-button>
      <el-button v-if="active === 'records' && !summary" key="records" type="success" size="small" :loading="saving"
        :disabled="busy || !!problem" @click="sync">{{ saving ? '正在同步' : '立即开始同步' }}</el-button>
      <el-button v-if="active === 'rules' && !rules.result" key="rules" class="submit" type="success" size="small"
        :loading="rules.saving" :disabled="busy || !meta.dingtalk_enabled || !rules.canSubmit"
        @click="$refs.rulePanel.submit()">确认同步到 ERP</el-button>
    </div>
  </el-dialog>
</template>

<script>
import { streamDingTalkAttendanceSync } from '@/api/erp/attendance'
import { approvalTypes, canTarget, recentWeek, today } from './records'
import AttendanceDingTalkRuleSyncPanel from './AttendanceDingTalkRuleSyncPanel.vue'

export default {
  name: 'AttendanceSyncDialog',
  components: { AttendanceDingTalkRuleSyncPanel },
  props: { meta: { type: Object, required: true } },
  data() {
    // Element 日期面板传入本地零时，按日历上的年月日与北京时间的“今天”比较。
    const lastDate = new Date(today() + 'T00:00:00')
    return {
      active: '', rulesVisited: false, rules: {},
      approvalTypes, range: recentWeek(), error: '', summary: null, saving: false,
      progress: { percent: 0, stages: [] }, elapsed: 0, timer: null,
      stageStates: {
        waiting: { icon: 'el-icon-time', label: '等待中' },
        running: { icon: 'el-icon-loading', label: '进行中' },
        completed: { icon: 'el-icon-success', label: '已完成' },
        skipped: { icon: 'el-icon-remove-outline', label: '已跳过' }
      },
      pickerOptions: { disabledDate: date => date > lastDate },
      scope: null,
      sources: {
        punches: '打卡与外勤', leave: '请假时长',
        overtime: '加班列（工作日、休息日、节假日）', approvals: '钉钉考勤审批单（仅同步已配置流程码的类别）'
      },
      // 后端对缺失的来源默认开启，必须把取消勾选的项目也作为 false 一并传回。
      options: { punches: true, leave: true, overtime: true, approvals: true }
    }
  },
  computed: {
    canSyncRecords() {
      return canTarget(this.meta, 'attendance.sync')
    },
    canSyncRules() {
      return this.meta.can_manage_company_calendar === true
    },
    tabs() {
      return [
        { key: 'records', label: '考勤与审批记录', visible: this.canSyncRecords },
        { key: 'rules', label: '考勤组与作息规则', visible: this.canSyncRules }
      ].filter(tab => tab.visible)
    },
    busy() {
      return this.saving || !!this.rules.busy
    },
    hasResult() {
      return this.active === 'records' ? !!this.summary : this.rules.result
    },
    syncScope() {
      return this.meta.action_scopes?.['attendance.sync']?.scope || this.meta.data_scope
    },
    aggregateName() {
      if (this.syncScope === 'self') return '本人'
      return this.syncScope === 'all' ? '全公司' : '全部可同步部门'
    },
    departmentName() {
      return this.meta.departments.find(item => item.legacy_id === this.meta.department_legacy_id)?.name || '当前部门'
    },
    scopeName() {
      return this.scope === 'department' && this.meta.department_legacy_id ? this.departmentName : this.aggregateName
    },
    percent() {
      return this.summary ? 100 : this.progress.percent
    },
    problem() {
      if (!this.canSyncRecords) return '当前账号无同步权限。'
      if (!this.meta.dingtalk_enabled) return '请先配置并启用钉钉企业应用。'
      if (this.scope === 'department' && !this.meta.departments.length) return '未找到可同步的部门。'
      if (this.scope === 'all' && this.syncScope !== 'all') return '当前账号无权同步全公司考勤。'
      const { date_from, date_to } = this.range
      if (!date_from || !date_to || date_from > date_to) return '请选择有效的起止日期。'
      if (date_to > today()) return '同步日期不能晚于今天。'
      if (Date.parse(date_to) - Date.parse(date_from) > 30 * 86400000) return '单次同步最多 31 天，请缩短日期范围。'
      if (!Object.values(this.options).some(Boolean)) return '请至少勾选一项同步内容。'
      return ''
    }
  },
  watch: {
    syncScope: {
      immediate: true,
      handler(value) {
        this.scope = value === 'all' && this.meta.department_legacy_id ? 'department' : value
      }
    }
  },
  created() {
    if (this.tabs.length) this.selectTab(this.tabs[0].key)
  },
  beforeDestroy() {
    // 离开页面仅停止本地计时，不能通过关闭连接推断后端写入已撤销。
    this.stopTimer()
  },
  methods: {
    selectTab(key) {
      if (this.busy) return
      this.active = key
      // 规则预览会实时访问钉钉。首次选中才挂载，之后仅隐藏以保留预览版本和勾选。
      if (key === 'rules') this.rulesVisited = true
    },
    moveTab(index) {
      if (this.busy) return
      const next = (index + this.tabs.length) % this.tabs.length
      this.selectTab(this.tabs[next].key)
      this.$refs.tabButtons[next].focus()
    },
    close() {
      if (!this.busy) this.$emit('close')
    },
    stopTimer() {
      clearInterval(this.timer)
      this.timer = null
    },
    onSyncEvent(event, payload) {
      if (this.timer === null) return
      if (event === 'error') {
        this.error = payload.message || '考勤同步未完成，请核对最近同步时间后重试。'
        return
      }
      this.progress = payload
      if (event === 'done') {
        this.summary = payload.summary
        this.$emit('changed')
      }
    },
    async sync() {
      if (this.active !== 'records' || this.problem || this.busy || this.summary) return
      this.saving = true
      this.error = ''
      this.$refs.records.scrollTop = 0
      this.progress = { percent: 0, stages: [] }
      this.elapsed = 0
      const started = Date.now()
      const tick = () => { this.elapsed = Math.floor((Date.now() - started) / 1000) }
      this.timer = setInterval(tick, 1000)
      try {
        await streamDingTalkAttendanceSync({
          ...this.range,
          department_legacy_id: this.scope === 'department' ? this.meta.department_legacy_id ?? undefined : undefined,
          options: { ...this.options }
        }, { onEvent: this.onSyncEvent })
      } catch (error) {
        if (this.timer === null) return
        this.error = error.userMessage || '同步失败，请稍后重试。'
        // 长耗时请求中断不代表事务回滚。先刷新工作台供人工核对，不能自动重发。
        if (error.disconnected) this.$emit('changed')
      } finally {
        if (this.timer !== null) {
          tick()
          this.stopTimer()
          this.saving = false
          this.$refs.records.scrollTop = 0
        }
      }
    }
  }
}
</script>

<style>
.el-dialog__wrapper > .el-dialog.att-dialog.att-sync-dialog > .el-dialog__body {
  padding: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  scrollbar-gutter: auto;
}
</style>

<style scoped>
.sync-tabs,
.sync-tab-list {
  display: flex;
  align-items: center;
  gap: 0 20px;
}

.sync-tabs {
  flex: none;
  justify-content: space-between;
  padding: 0 20px;
  border-bottom: 1px solid #e2e8f0;
}

.sync-tab-list {
  overflow-x: auto;
}

.sync-tab-list button {
  flex: none;
  padding: 13px 2px 11px;
  border: 0;
  border-bottom: 3px solid transparent;
  background: transparent;
  font-size: 14px;
  font-weight: 600;
  color: #64748b;
  cursor: pointer;
}

.sync-tab-list button[aria-selected="true"],
.sync-tab-list button:enabled:hover {
  color: #008b4b;
}

.sync-tab-list button[aria-selected="true"] {
  border-bottom-color: currentColor;
}

.sync-tab-list button:disabled {
  cursor: not-allowed;
  opacity: .6;
}

.sync-tabs .el-button {
  flex: none;
}

.sync-body {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  scrollbar-gutter: stable;
  padding: 16px 20px;
}

.sync-footer {
  width: 100%;
  justify-content: flex-end;
}

.sync-footer > span {
  margin-right: auto;
  text-align: left;
}

.records-footer .el-button:first-child {
  width: 88px;
}

.records-footer .el-button:last-child {
  width: 116px;
}

.sync-footer .submit {
  width: 156px;
}

.sync-footer .el-button.is-loading::before {
  inset: 0;
}

.sync-content {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: 12px;
}

.sync-info {
  padding: 10px 14px;
  color: #00763f;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
}

.sync-progress {
  padding: 18px 20px;
  border-color: #bbf7d0;
  background: linear-gradient(165deg, #f0fdf4, #fff 72%);
  font-variant-numeric: tabular-nums;
}

.progress-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.progress-heading h3 {
  margin: 0 0 5px;
  font-size: 17px;
  color: #1e293b;
}

.progress-range {
  color: #475569;
}

.progress-value {
  display: grid;
  justify-items: end;
  flex: none;
  gap: 4px;
}

.progress-percent {
  color: #008b4b;
  font-size: 32px;
  line-height: 1.1;
}

.progress-badge,
.progress-detail {
  display: flex;
  align-items: center;
  gap: 7px;
  color: #00763f;
  font-weight: 600;
}

.progress-badge {
  padding: 4px 10px;
  border: 1px solid #bbf7d0;
  border-radius: 20px;
  background: #f0fdf4;
}

.progress-track {
  height: 10px;
  margin-top: 14px;
  background: #e2e8f0;
  border-radius: 10px;
  overflow: hidden;
}

.progress-fill {
  height: 100%;
  border-radius: inherit;
  background: linear-gradient(90deg, #008b4b 0%, #10b981 100%);
  transition: width .3s ease-out;
}

.progress-detail {
  margin-top: 10px;
}

.sync-stages {
  margin: 0;
  padding: 4px 16px;
  list-style: none;
}

.sync-stage {
  display: grid;
  grid-template-columns: 18px auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 10px;
  padding: 11px 0;
  color: #64748b;
}

.sync-stage + .sync-stage {
  border-top: 1px solid #f1f5f9;
}

.sync-stages.is-finished {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 26px;
}

.sync-stages.is-finished .sync-stage {
  padding-block: 6px;
  column-gap: 7px;
}

.sync-stages.is-finished .sync-stage:nth-child(2) {
  border-top: 0;
}

.sync-stage > i {
  font-size: 17px;
  color: #94a3b8;
}

.stage-detail {
  text-align: right;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.stage-status {
  padding: 2px 10px;
  border-radius: 12px;
  color: #64748b;
  background: #f1f5f9;
  font-size: 12px;
  font-weight: 600;
}

.is-completed > strong {
  color: #1e293b;
}

.is-completed > i,
.is-running > i {
  color: #008b4b;
}

.is-completed .stage-status,
.is-running,
.is-running .stage-status {
  color: #00763f;
  background: #f0fdf4;
}

.sync-stage.is-running {
  margin: 0 -16px;
  padding-inline: 16px;
  border-color: #bbf7d0;
}

.is-running .stage-status {
  background: #bbf7d0;
  animation: sync-pulse 1.6s ease-in-out infinite;
}

.is-skipped .stage-status {
  background: #f8fafc;
  font-weight: 400;
}

@keyframes sync-pulse {
  50% { box-shadow: 0 0 0 4px rgba(0, 139, 75, .1); }
}

@media (prefers-reduced-motion: reduce) {
  .progress-fill {
    transition: none;
  }

  .is-running .stage-status,
  .is-running > i,
  .progress-detail > i {
    animation: none;
  }
}

.sync-row {
  display: grid;
  grid-template-columns: 105px minmax(0, 1fr);
  align-items: center;
  gap: 10px;
  padding: 12px 0;
}

.sync-row + .sync-row {
  border-top: 1px solid #f1f5f9;
}

.sync-dates {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 8px;
}

.sync-dates .el-date-editor {
  width: 100%;
}

.sync-types {
  display: grid;
  gap: 8px;
}

.sync-totals {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 24px;
  margin-top: 18px;
  padding: 12px 0;
  border-block: 1px solid #e2e8f0;
}

.sync-totals + .att-toolbar {
  margin-top: 14px;
}

.sync-totals strong {
  color: #008b4b;
  font-size: 20px;
}

.sync-progress .att-warning {
  margin-top: 8px;
}

@media (max-width: 780px) {
  .sync-tabs {
    padding: 0 14px;
    gap: 8px;
  }

  .sync-tab-list {
    gap: 14px;
  }

  .sync-body {
    padding: 12px 14px;
  }

  .sync-progress {
    padding: 14px;
  }

  .sync-stage {
    padding-block: 9px;
  }

  .sync-row {
    grid-template-columns: minmax(0, 1fr);
    padding-block: 10px;
  }
}

@media (max-width: 680px) {
  .sync-stages.is-finished {
    grid-template-columns: minmax(0, 1fr);
  }

  .sync-stages.is-finished .sync-stage:nth-child(2) {
    border-top: 1px solid #f1f5f9;
  }
}

@media (max-width: 560px) {
  .progress-heading {
    flex-wrap: wrap;
  }

  .progress-value {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  .sync-stage {
    grid-template-columns: 18px minmax(0, 1fr) auto;
    gap: 3px 8px;
  }

  .stage-detail {
    grid-area: 2 / 2 / 3 / -1;
    text-align: left;
  }

  .stage-detail:empty {
    display: none;
  }
}

@media (max-width: 420px) {
  .sync-tabs {
    flex-wrap: wrap;
    justify-content: flex-end;
    row-gap: 0;
  }

  .sync-tab-list {
    width: 100%;
  }

  .sync-tab-list button {
    font-size: 13px;
  }

  .sync-dates {
    grid-template-columns: minmax(0, 1fr);
  }

  .sync-dates > span {
    display: none;
  }
}
</style>
