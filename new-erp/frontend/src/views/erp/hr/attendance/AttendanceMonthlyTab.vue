<template>
  <section>
    <form class="att-toolbar monthly-filters" @submit.prevent="query">
      <el-date-picker
        v-model="filters.month" type="month" value-format="yyyy-MM" format="yyyy 年 MM 月"
        :clearable="false" size="small" placeholder="核算月份" aria-label="核算月份" popper-class="att-popper"
      />
      <el-input v-model.trim="filters.keyword" size="small" placeholder="搜索姓名" maxlength="100" clearable />
      <div class="att-toolbar">
        <el-button type="success" size="small" icon="el-icon-search" native-type="submit">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
      </div>
      <el-button
        v-if="canTarget(meta, 'attendance.export')" size="small" class="monthly-export"
        icon="el-icon-download" :loading="exporting" @click="download"
      >导出算薪月报 (CSV)</el-button>
    </form>
    <div v-loading="loading" class="monthly-results">
      <div v-if="error" class="att-warning" role="alert">
        {{ error }}
        <el-button type="text" @click="refresh()">重试</el-button>
      </div>
      <table v-else class="att-table monthly-table">
        <thead>
          <tr>
            <th style="width: 13%">员工 / 部门</th>
            <th style="width: 13%">出勤（天）</th>
            <th style="width: 20%">请假（小时）</th>
            <th style="width: 15%">加班（小时）</th>
            <th style="width: 13%">值班（次）</th>
            <th>补休（天）</th>
            <th style="width: 90px">待核异常</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.user_legacy_id">
            <td data-label="员工 / 部门">
              <div>
                <strong>{{ row.user_name }}</strong>
                <div class="att-muted">{{ row.department_name || '—' }}</div>
              </div>
            </td>
            <td data-label="出勤（天）">
              <div class="metrics">
                <span>应出勤 <b>{{ row.expected_days }}</b></span>
                <span>实出勤 <b>{{ row.actual_days }}</b></span>
                <span>已同步 <b>{{ row.recorded_days }}</b></span>
              </div>
            </td>
            <td data-label="请假（小时）">
              <div class="metrics grouped">
                <span>事假 <b>{{ row.personal_leave_hours }}</b></span>
                <span>病假 <b>{{ row.sick_leave_hours }}</b></span>
                <span>年假 <b>{{ row.annual_leave_hours }}</b></span>
                <span>调休 <b>{{ row.comp_leave_hours }}</b></span>
                <span>其他 <b>{{ row.other_leave_hours }}</b></span>
                <span>合计 <b>{{ row.leave_hours }}</b></span>
              </div>
            </td>
            <td data-label="加班（小时）">
              <div class="metrics">
                <span>工作日 <b>{{ row.overtime_workday_hours }}</b></span>
                <span>休息日 <b>{{ row.overtime_rest_hours }}</b></span>
                <span>节假日 <b>{{ row.overtime_holiday_hours }}</b></span>
              </div>
            </td>
            <td data-label="值班（次）">
              <div class="metrics">
                <span>主值 <b>{{ row.primary_count }}</b></span>
                <span>副值 <b>{{ row.secondary_count }}</b></span>
                <span>大促 <b>{{ row.promo_count }}</b></span>
              </div>
            </td>
            <td data-label="补休（天）">
              <div class="metrics grouped">
                <span>新增 <b>{{ row.comp_earned_days }}</b></span>
                <span>已休 <b>{{ row.comp_used_days }}</b></span>
                <span>调整 <b>{{ row.comp_adjusted_days }}</b></span>
                <span>到期 <b>{{ row.comp_expired_days }}</b></span>
                <span class="balance">结余 <b>{{ row.comp_balance_days }}</b></span>
              </div>
            </td>
            <td data-label="待核异常">
              <div>
                <span :class="row.attention_count ? 'att-chip is-warn' : 'att-muted'">{{ row.attention_count }}</span>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <el-empty v-if="!error && !loading && !rows.length" :image-size="72" description="当前月份暂无匹配的考勤汇总" />
    </div>
    <attendance-pager v-if="!error" :page="page" :per-page="perPage" :total="total" @change="refresh" />
  </section>
</template>

<script>
import { exportMonthlyAttendanceCsv, listMonthlyAttendance } from '@/api/erp/attendance'
import AttendancePager from './AttendancePager.vue'
import { attendanceReport, today } from './records'

function defaultFilters() {
  return { month: today().slice(0, 7), keyword: '' }
}

export default {
  name: 'AttendanceMonthlyTab',
  components: { AttendancePager },
  mixins: [attendanceReport(defaultFilters, listMonthlyAttendance)],
  data() {
    return { exporting: false }
  },
  methods: {
    async download() {
      if (this.exporting || !this.canTarget(this.meta, 'attendance.export')) return
      this.exporting = true
      try {
        await exportMonthlyAttendanceCsv({ ...this.filters, department_legacy_id: this.meta.department_legacy_id ?? undefined })
      } catch (error) {
        this.$message.error(error.userMessage || '算薪月报导出失败')
      } finally {
        this.exporting = false
      }
    }
  }
}
</script>

<style scoped>
.monthly-filters {
  margin-bottom: 14px;
}

.monthly-filters > .el-input {
  width: 200px;
}

.monthly-filters > .el-date-editor {
  width: 168px;
}

.monthly-filters .monthly-export {
  margin-left: auto;
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #00763f;
}

.monthly-filters .monthly-export:hover {
  background: #dcfce7;
}

.monthly-results {
  min-height: 96px;
}

.monthly-table .metrics {
  display: grid;
  column-gap: 10px;
  row-gap: 3px;
  font-size: 12px;
  color: #64748b;
}

.metrics.grouped {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.metrics > span {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 4px;
}

.metrics b {
  color: #1e293b;
  font-variant-numeric: tabular-nums;
  text-align: right;
}

.metrics .balance {
  color: #00763f;
  grid-column: 1 / -1;
}

.balance b {
  color: inherit;
}

@media (max-width: 1180px) {
  .monthly-table .metrics {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 90px), 1fr));
  }
}

@media (max-width: 780px) {
  .monthly-filters > .el-input {
    width: 100%;
  }

  .monthly-filters .monthly-export {
    margin-left: 0;
  }
}
</style>
