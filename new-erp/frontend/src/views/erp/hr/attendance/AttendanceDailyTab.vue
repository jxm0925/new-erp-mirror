<template>
  <section>
    <form class="daily-filters" :class="{ 'matrix-filters': isMatrix }" @submit.prevent="query()">
      <div class="att-toolbar daily-fields">
        <div v-if="isMatrix" class="segments" role="group" aria-label="快捷周期">
          <button v-for="period in periods" :key="period.label" type="button"
            :aria-pressed="filters.date_from === period.range.date_from && filters.date_to === period.range.date_to"
            @click="selectPeriod(period.label)">{{ period.label }}</button>
        </div>
        <div class="daily-dates">
          <el-date-picker
            v-model="filters.date_from" type="date" size="small" value-format="yyyy-MM-dd"
            placeholder="开始日期" aria-label="开始日期" popper-class="att-popper"
          />
          <span class="att-muted">至</span>
          <el-date-picker
            v-model="filters.date_to" type="date" size="small" value-format="yyyy-MM-dd"
            placeholder="结束日期" aria-label="结束日期" popper-class="att-popper"
          />
        </div>
        <button v-if="isMatrix" type="button" class="anomaly-pill" :aria-pressed="onlyAnomaly"
          @click="query(view, !onlyAnomaly)">
          <i />只看有异常的人<span>{{ anomalyEmployeeCount }}</span>
        </button>
        <template v-else>
          <el-select
            v-model="filters.status" clearable size="small" placeholder="全部考勤状态"
            aria-label="考勤状态" popper-class="att-popper"
          >
            <el-option label="全部考勤状态" value="" />
            <el-option v-for="(label, code) in statuses" :key="code" :value="code" :label="label" />
          </el-select>
          <el-select
            v-model="filters.duty_role" clearable size="small" placeholder="全部排班身份"
            aria-label="排班身份" popper-class="att-popper"
          >
            <el-option label="全部排班身份" value="" />
            <el-option v-for="(label, code) in recordRoles" :key="code" :value="code" :label="label" />
          </el-select>
        </template>
        <div class="att-toolbar daily-search">
          <el-input v-model.trim="filters.keyword" clearable maxlength="100" size="small"
            :placeholder="isMatrix ? '搜索姓名 / 部门 / 审批单号' : '搜索姓名 / 审批单号'" />
          <el-button type="success" icon="el-icon-search" size="small" native-type="submit">查询</el-button>
          <el-button icon="el-icon-refresh" size="small" @click="reset">重置</el-button>
        </div>
      </div>
      <div class="segments daily-views" role="group" aria-label="考勤视图">
        <button type="button" :aria-pressed="isMatrix" @click="query('matrix')">矩阵视图</button>
        <button type="button" :aria-pressed="!isMatrix" @click="query('list')">明细列表</button>
      </div>
    </form>
    <div v-if="error" class="att-warning" role="alert">
      {{ error }}
      <el-button type="text" @click="refresh()">重试</el-button>
    </div>
    <attendance-daily-matrix v-else-if="isMatrix" :items="rows" :dates="dates" :loading="loading"
      :page="page" :per-page="perPage" :total="total" @change="refresh" @select="detailRecord = $event" />
    <div v-else v-loading="loading" class="daily-results">
      <table class="att-table daily-table">
        <thead>
          <tr>
            <th style="width: 145px">日期 / 星期</th>
            <th style="width: 13%">员工 / 部门</th>
            <th style="width: 15%">当日排班身份</th>
            <th>钉钉上下班打卡</th>
            <th>关联钉钉审批</th>
            <th style="width: 18%">考勤判定</th>
            <th style="width: 116px">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td data-label="日期 / 星期">
              <div>
                <strong>{{ row.work_date }}</strong>
                <small class="att-muted" :class="{ holiday: row.day_type === 'holiday' }">{{ dayLabel(row) }}</small>
                <small v-if="row.effective_rest_summary || row.rest_policy" class="att-muted">
                  {{ restLabel(row) }}
                </small>
              </div>
            </td>
            <td data-label="员工 / 部门">
              <div>
                <strong>{{ row.user_name }}</strong>
                <small class="att-muted">{{ row.department_name || '—' }}</small>
                <small v-if="row.dingtalk_exempt" class="group-label">钉钉免打卡</small>
                <small v-else-if="row.effective_rest_summary && row.effective_rest_summary.source === 'dingtalk_user'"
                  class="group-label">{{ row.dingtalk_group_name || row.effective_rest_summary.group_name }}</small>
              </div>
            </td>
            <td data-label="当日排班身份">
              <div>
                <span class="att-chip" :class="{ 'is-muted': !row.duty_role, 'is-warn': row.duty_role && row.day_type !== 'workday' }">
                  {{ dutyLabel(row) }}
                </span>
                <small v-if="row.duty_role && row.day_type === 'workday'" class="att-muted">
                  {{ row.effective_work_start }}–{{ row.effective_work_end }}
                </small>
              </div>
            </td>
            <td data-label="钉钉打卡">
              <div>
                <span>上班 {{ punchTime(row.first_check_in, row.work_date) }}</span>
                <span>下班 {{ punchTime(row.last_check_out, row.work_date) }}</span>
                <small class="att-muted">外勤 {{ row.outside_count }} 次</small>
              </div>
            </td>
            <td data-label="关联钉钉审批">
              <div class="approval-chips">
                <span
                  v-for="approval in row.approvals" :key="approval.id"
                  class="att-chip" :class="{ 'is-warn': approval.approval_type === 'leave' }"
                >{{ approvalLabel(approval) }}</span>
                <span v-if="!row.approvals.length" class="att-muted">—</span>
              </div>
            </td>
            <td data-label="考勤判定">
              <div>
                <span class="att-chip" :class="{ 'is-warn': isException(row.effective_status), 'is-muted': row.effective_status === 'rest',
                  'is-danger': row.deviation && row.deviation.severity === 'danger' }">
                  {{ row.manual_status ? '人工核验 · ' : '' }}{{ row.deviation ? row.deviation.short_label : row.effective_status_label }}
                </span>
                <small v-if="row.manual_status" class="att-muted">系统判定 {{ row.status_label }}</small>
                <small v-else-if="row.deviation && row.status === 'attention'" class="att-muted">{{ row.status_label }}</small>
                <small v-if="!row.manual_status && row.manual_remark" class="att-muted">已补充核验备注</small>
              </div>
            </td>
            <td data-label="操作">
              <div>
                <el-button type="text" size="small" icon="el-icon-view" @click="detailRecord = row">
                  {{ canVerify(row) ? '详情 / 核验' : '详情' }}
                </el-button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <el-empty v-if="!loading && !rows.length" :image-size="72" description="当前筛选范围暂无考勤明细" />
      <attendance-pager :page="page" :per-page="perPage" :total="total" @change="refresh" />
    </div>
    <div v-if="detailRecord" class="att-dialog-host">
      <attendance-daily-detail-dialog :id="detailRecord.id" :can-verify="canVerify(detailRecord)"
        @close="detailRecord = null" @changed="$emit('changed')" />
    </div>
  </section>
</template>

<script>
import { listDailyAttendance, listDailyAttendanceMatrix } from '@/api/erp/attendance'
import AttendanceDailyMatrix from './AttendanceDailyMatrix.vue'
import AttendanceDailyDetailDialog from './AttendanceDailyDetailDialog.vue'
import AttendancePager from './AttendancePager.vue'
import { formatRestPolicy, restSummary } from './schedule'
import { approvalLabel, attendanceReport, dailyPeriods, dailyRange, dayLabel, dutyLabel, isException, punchTime, rangeDays, recentWeek, recordRoles, statuses } from './records'

function defaultFilters() {
  return { ...recentWeek(), status: '', duty_role: '', keyword: '' }
}

export default {
  name: 'AttendanceDailyTab',
  components: { AttendanceDailyMatrix, AttendanceDailyDetailDialog, AttendancePager },
  mixins: [attendanceReport(defaultFilters, function (params) {
    return this.isMatrix ? listDailyAttendanceMatrix(params) : listDailyAttendance(params)
  })],
  data() {
    return { view: 'matrix', periods: dailyPeriods(), onlyAnomaly: false, detailRecord: null, statuses, recordRoles }
  },
  computed: {
    isMatrix() { return this.view === 'matrix' },
    dates() { return this.pageResult?.dates || [] },
    anomalyEmployeeCount() { return this.pageResult?.anomaly_employee_count ?? 0 }
  },
  methods: {
    approvalLabel, dayLabel, dutyLabel, isException, punchTime,
    selectPeriod(label) {
      this.periods = dailyPeriods()
      Object.assign(this.filters, this.periods.find(period => period.label === label).range)
      this.query()
    },
    reset() {
      this.filters = defaultFilters()
      this.periods = dailyPeriods()
      this.perPage = 10
      this.query(this.view, false)
    },
    departmentChanged() {
      this.detailRecord = null
      this.pageResult = null
      this.total = 0
      this.applied = { ...this.applied, department_legacy_id: this.meta.department_legacy_id ?? undefined }
      this.refresh(1)
    },
    query(view = this.view, onlyAnomaly = this.onlyAnomaly) {
      const { date_from, date_to, keyword, status, duty_role } = this.filters
      if (date_from && date_to && date_from > date_to) return this.$message.warning('开始日期不能晚于结束日期')
      const matrix = view === 'matrix'
      if (matrix && date_from && date_to && rangeDays(date_from, date_to) > 31) {
        return this.$message.warning('矩阵视图单次最多查看 31 天，请缩短日期范围或切换到明细列表。')
      }
      if (matrix) Object.assign(this.filters, dailyRange(date_from, date_to))
      if (view !== this.view) {
        // 两种视图的行结构不同，不能在请求返回前用上一次的行渲染。
        this.pageResult = null
        this.total = 0
        this.view = view
      }
      this.onlyAnomaly = onlyAnomaly
      this.applied = {
        date_from: this.filters.date_from, date_to: this.filters.date_to, keyword,
        department_legacy_id: this.meta.department_legacy_id ?? undefined,
        ...(matrix ? { only_anomaly: Number(onlyAnomaly) } : { status, duty_role })
      }
      return this.refresh(1)
    },
    restLabel(row) {
      const summary = row.effective_rest_summary
      // 个人组名称已在相邻员工列标明，日期列只显示周休天数。
      return summary?.source === 'dingtalk_user' ? summary.label : restSummary(summary) || formatRestPolicy(row)
    },
    canVerify(row) {
      return !!row && this.canTarget(this.meta, 'attendance.verify', row.department_legacy_id, row.user_legacy_id)
    }
  }
}
</script>

<style scoped>
.daily-filters {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  margin-bottom: 12px;
}

.daily-fields {
  flex: 1 1 auto;
  gap: 6px;
}

.segments {
  display: inline-flex;
  padding: 2px;
  gap: 2px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  border-radius: 7px;
}

.segments button,
.anomaly-pill {
  font: inherit;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  color: #475569;
  white-space: nowrap;
}

.segments button {
  padding: 4px 7px;
  border: 0;
  border-radius: 5px;
  background: transparent;
}

.segments button:hover {
  color: #00763f;
}

.segments button[aria-pressed="true"] {
  color: white;
  background: #008b4b;
  box-shadow: 0 1px 2px rgba(0, 139, 75, .2);
}

.daily-views {
  margin-left: auto;
  flex-shrink: 0;
}

.anomaly-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 32px;
  padding: 0 8px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #fff;
}

.anomaly-pill i {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #f59e0b;
}

.anomaly-pill span {
  padding: 0 5px;
  min-width: 18px;
  line-height: 18px;
  border-radius: 999px;
  background: rgba(180, 83, 9, .14);
  color: #b45309;
  font-size: 11px;
}

.anomaly-pill:hover,
.anomaly-pill[aria-pressed="true"] {
  background: #fffbeb;
  border-color: #f59e0b;
  color: #b45309;
}

.daily-filters button:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
}

.daily-dates {
  display: grid;
  align-items: center;
  gap: 6px;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  width: 280px;
  max-width: 100%;
}

.daily-dates .el-date-editor {
  width: 100%;
}

.daily-dates ::v-deep .el-input__inner {
  font-size: 12px;
  padding: 0 26px;
}

.daily-fields > .el-select {
  width: 146px;
}

.daily-search {
  gap: 6px;
  max-width: 100%;
}

.daily-search .el-input {
  width: 188px;
  max-width: 100%;
}

.daily-search ::v-deep .el-input__inner {
  padding: 0 26px 0 10px;
  font-size: 12px;
}

.daily-search .el-button {
  padding: 6px 8px;
}

.daily-results {
  min-height: 96px;
}

.daily-table small {
  display: block;
  margin-top: 3px;
  font-size: 12px;
}
.daily-table .holiday,
.daily-table .is-danger {
  color: #b91c1c;
}

.daily-table .is-danger {
  border-color: #fca5a5;
  background: #fef2f2;
}

.group-label {
  color: #00763f;
}

.approval-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

@media (max-width: 780px) {
  .daily-filters {
    flex-wrap: wrap;
    gap: 8px;
  }

  .daily-fields {
    display: contents;
  }

  .daily-views {
    order: -1;
  }

  .daily-fields > .segments,
  .daily-filters:not(.matrix-filters) .daily-dates {
    order: -2;
  }

  .matrix-filters .daily-dates {
    flex: 1 1 60%;
  }
}

@media (max-width: 580px) {
  .daily-dates,
  .daily-search,
  .daily-search .el-input {
    width: 100%;
  }

  .daily-fields > .el-select {
    flex: 1 1 140px;
  }

  .matrix-filters .daily-dates {
    flex-basis: 100%;
  }
}

@media (max-width: 420px) {
  .daily-dates {
    grid-template-columns: minmax(0, 1fr);
  }

  .daily-dates > span {
    display: none;
  }
}
</style>
