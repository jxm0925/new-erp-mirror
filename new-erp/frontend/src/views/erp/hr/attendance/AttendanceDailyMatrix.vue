<template>
  <div v-loading="loading" class="daily-matrix" :aria-busy="loading">
    <div class="legend-row">
      <div class="legend-items">
        <span><i class="swatch ok" />正常 / 值班 / 补卡</span>
        <span><i class="swatch warn" />迟到 / 早退 / 缺卡（待核验）</span>
        <span><i class="swatch danger" />全天缺卡</span>
        <span><i class="swatch leave" />请假 / 出差</span>
        <span><i class="swatch rest" />休息日 / 免打卡</span>
      </div>
      <span>点击日期格查看详情，左右滑动时员工列固定</span>
    </div>
    <div v-if="rows.length" class="matrix-scroll" tabindex="0" role="region" aria-label="员工每日考勤">
      <table class="matrix-table" :style="{ '--dates-width': dates.length * 112 + 'px' }">
        <thead>
          <tr>
            <th class="col-emp" scope="col">员工 / 部门 / 周期概况</th>
            <th v-for="day in dates" :key="day.date" scope="col"
              :class="{ 'is-today': day.is_today, 'is-weekend': day.weekday >= 6, 'is-holiday': day.day_type === 'holiday' }"
              :title="day.date + ' · ' + dayBadge(day).title">
              <span class="th-date">{{ day.date.slice(5) }}</span>
              <span class="th-week">
                {{ week[day.weekday - 1] }}
                <span v-if="day.is_today" class="today-tag">今日</span>
                <span v-if="day.day_type === 'holiday'">{{ day.holiday_short_name || day.holiday_name || '节假日' }}</span>
              </span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="{ employee, cells } in rows" :key="employee.user_legacy_id">
            <th class="col-emp" scope="row">
              <div class="emp-top">
                <strong>{{ employee.user_name }}</strong>
                <span v-if="employee.dingtalk_exempt" class="emp-group is-exempt">免打卡</span>
                <span v-else-if="employee.dingtalk_group_name" class="emp-group">{{ employee.dingtalk_group_name }}</span>
              </div>
              <div class="emp-dept">
                {{ employee.department_name || '—' }}
                <span v-if="employee.rest_summary_label"> · {{ employee.rest_summary_label }}</span>
              </div>
              <div class="emp-stats">
                <span v-if="employee.summary.anomaly_count" class="is-warn">待核验 {{ employee.summary.anomaly_count }}</span>
                <span class="is-ok">正常 {{ employee.summary.normal_count }}</span>
                <span v-if="employee.summary.leave_count">假/差 {{ employee.summary.leave_count }}</span>
                <span v-if="employee.summary.duty_count" class="is-ok">值班 {{ employee.summary.duty_count }}</span>
              </div>
            </th>
            <td v-for="cell in cells" :key="cell.date">
              <button v-if="cell.record" type="button" class="matrix-cell-btn" :class="'cell-' + cell.tone"
                :title="cell.title" :aria-label="cell.title" :disabled="loading" @click="$emit('select', cell.record)">
                <span class="cell-head">
                  <span>{{ cell.head }}</span>
                  <span v-if="cell.badge" class="cell-badge">{{ cell.badge }}</span>
                  <i v-else-if="cell.sub && cell.tone !== 'exempt'" class="cell-dot" />
                </span>
                <span v-if="cell.sub" class="cell-sub">
                  {{ cell.sub }}
                  <span v-for="tag in cell.tags" :key="tag" class="cell-badge">{{ tag }}</span>
                </span>
              </button>
              <span v-else class="no-record" title="当天暂无同步记录">—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <el-empty v-else-if="!loading" :image-size="72" description="当前筛选条件下暂无员工记录" />
    <attendance-pager :page="page" :per-page="perPage" :total="total" unit="人" @change="changePage" />
  </div>
</template>

<script>
import AttendancePager from './AttendancePager.vue'
import { dayLabel, dutyLabel, isException, punchTime, recordRoles } from './records'
import { dayBadge, week } from './schedule'

function punchRange(row) {
  const { first_check_in: start, last_check_out: end, work_date: date } = row
  if (!start && !end) return ''
  const from = start ? punchTime(start, date) : '未打卡'
  const waiting = row.effective_status === 'normal' && row.status_label === '未到下班时间'
  const to = end ? punchTime(end, date) : waiting ? '待下班' : '未打卡'
  return from + '–' + to
}

function leaveLabel(row) {
  // 只使用日记录的拆分时长。多种假别合计时不能把整天的时长归给第一张审批单。
  const types = new Set(row.approvals.filter(item => item.approval_type === 'leave').map(item => item.sub_type))
  const type = types.size === 1 && [...types][0]
  const days = Number(row.leave_days)
  const hours = Number(row.leave_hours)
  const duration = [days > 0 && days + '天', hours > 0 && hours + 'h'].filter(Boolean).join(' ')
  if (duration) return (type || '请假') + ' ' + duration
  return type || row.effective_status_label
}

function dutyTitle(row) {
  if (row.day_type === 'holiday') return '节假日值班'
  if (row.day_type === 'rest_day') return '休息日值班'
  if (row.duty_role === 'next_morning_comp') return '值班补休'
  const role = recordRoles[row.duty_role]
  return ['primary', 'secondary'].includes(row.duty_role) ? role + '正常' : role || row.effective_status_label
}

function cellSummary(row, day, range) {
  const status = row.effective_status
  const punches = range || '无打卡记录'
  // 人工结论优先。异常标签取后端按该日排班和核验结论派生的偏差，避免按今天的规则重算。
  if (['normal', 'exempt_normal', 'duty_settled'].includes(row.manual_status)) {
    return { tone: 'normal', head: range || '核验正常', badge: '已核验', sub: '人工核验' }
  }
  if (isException(status)) {
    return {
      tone: row.deviation?.severity === 'danger' ? 'danger' : 'warn',
      head: row.deviation?.short_label || row.effective_status_label,
      badge: row.manual_status ? '已核验' : '', sub: punches
    }
  }
  if (status === 'rest') {
    // 列头按当前部门日历生成。历史快照可能属于其他部门，只有同名节日才借用列头简称。
    if (row.day_type !== 'holiday') return { tone: 'rest', head: '休' }
    const short = row.holiday_name === day.holiday_name && day.holiday_short_name
    return { tone: 'holiday', head: short || row.holiday_name || '节假日' }
  }
  if (status === 'leave') {
    return { tone: 'leave', head: leaveLabel(row), sub: range || (row.manual_status ? '人工核验' : '审批已通过') }
  }
  if (status === 'duty_settled' || (row.day_type === 'workday' && row.duty_role)) {
    return { tone: 'duty', head: dutyTitle(row), sub: punches }
  }
  if (status === 'exempt_normal') {
    if (row.dingtalk_exempt) return { tone: 'exempt', head: '免打卡', sub: '正常出勤' }
    if (row.trip_hours > 0 || row.out_hours > 0) {
      return { tone: 'leave', head: row.trip_hours > 0 ? '出差' : '外出', sub: range || '审批已通过' }
    }
    const repair = row.approvals.some(item => item.approval_type === 'repair')
    return { tone: 'normal', head: punches, badge: repair ? '补卡' : '审批', sub: '审批覆盖' }
  }
  const tags = []
  if (row.outside_count > 0) tags.push('外勤×' + row.outside_count)
  if (row.overtime_workday_hours > 0 || row.overtime_rest_hours > 0 || row.overtime_holiday_hours > 0) tags.push('加班')
  return { tone: 'normal', head: range || row.effective_status_label, sub: range ? '打卡正常' : punches, tags }
}

function matrixCell(record, day) {
  if (!record) return { date: day.date }
  const range = punchRange(record)
  const view = cellSummary(record, day, range)
  const title = [
    record.user_name, record.department_name, record.work_date, dayLabel(record), dutyLabel(record),
    record.manual_status && '人工核验', record.effective_status_label, view.head, view.badge,
    range || '无打卡记录', ...(view.tags || [])
  ].filter(Boolean)
  return { date: day.date, record, ...view, title: [...new Set(title)].join(' · ') }
}

export default {
  name: 'AttendanceDailyMatrix',
  components: { AttendancePager },
  props: {
    items: { type: Array, required: true },
    dates: { type: Array, required: true },
    total: { type: Number, required: true },
    page: { type: Number, default: 1 },
    perPage: { type: Number, default: 10 },
    loading: Boolean
  },
  data() {
    return { week }
  },
  computed: {
    rows() {
      return this.items.map(employee => ({
        employee, cells: this.dates.map(day => matrixCell(employee.cells[day.date], day))
      }))
    }
  },
  methods: {
    dayBadge,
    changePage(page, perPage) {
      this.$emit('change', page, perPage)
    }
  }
}
</script>

<style scoped>
.daily-matrix {
  min-height: 96px;
}

.legend-row,
.legend-items,
.legend-items span,
.emp-top,
.emp-stats,
.th-week,
.cell-head,
.cell-sub {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
}

.legend-row {
  justify-content: space-between;
  gap: 8px 16px;
  margin-bottom: 10px;
  font-size: 12px;
  color: #64748b;
}

.legend-items {
  gap: 8px 14px;
}

.legend-items span {
  gap: 5px;
}

.swatch {
  width: 10px;
  height: 10px;
  border-radius: 3px;
}

.swatch.ok {
  background: #10b981;
}

.swatch.warn {
  background: #f59e0b;
}

.swatch.danger {
  background: #ef4444;
}

.swatch.leave {
  background: #fff;
  border: 1.5px dashed #008b4b;
}

.swatch.rest {
  background: #cbd5e1;
}

.matrix-scroll {
  --employee-width: 224px;
  width: 100%;
  overflow-x: auto;
  scroll-padding-left: var(--employee-width);
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  background: #fff;
}

.matrix-table {
  width: 100%;
  min-width: calc(var(--employee-width) + var(--dates-width));
  table-layout: fixed;
  border-collapse: separate;
  border-spacing: 0;
}

.matrix-table th,
.matrix-table td {
  border-bottom: 1px solid #f1f5f9;
  border-right: 1px solid #f1f5f9;
  padding: 8px 6px;
  vertical-align: middle;
}

.matrix-table th:last-child,
.matrix-table td:last-child {
  border-right: 0;
}

.matrix-table tr:last-child > td,
.matrix-table tbody tr:last-child > th {
  border-bottom: 0;
}

.matrix-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  padding: 9px 6px;
  color: #475569;
  background: #f8fafc;
  border-bottom-color: #e2e8f0;
  text-align: center;
}

.matrix-table .col-emp {
  position: sticky;
  left: 0;
  z-index: 3;
  width: var(--employee-width);
  padding: 10px 12px;
  text-align: left;
  font-weight: 600;
  background: #fff;
  border-right-color: #e2e8f0;
  box-shadow: 3px 0 6px -4px rgba(15, 23, 42, .09);
}

.matrix-table thead .col-emp {
  z-index: 4;
  background: #f8fafc;
}

.matrix-table .is-today {
  background: #f0fdf4;
  color: #00763f;
}

.matrix-table .is-weekend {
  background: #f1f5f9;
  color: #64748b;
}

.matrix-table .is-holiday {
  background: #fef2f2;
  color: #b91c1c;
}

.th-date {
  display: block;
  font-size: 13px;
  font-weight: 700;
  line-height: 1.2;
}

.th-week {
  justify-content: center;
  gap: 4px;
  margin-top: 2px;
  font-size: 11px;
  font-weight: 500;
}

.today-tag {
  padding: 0 5px;
  border-radius: 999px;
  background: #008b4b;
  color: #fff;
  font-size: 10px;
  font-weight: 700;
}

.emp-top {
  justify-content: space-between;
  gap: 2px 6px;
}

.emp-group {
  padding: 1px 6px;
  border: 1px solid #bbf7d0;
  border-radius: 999px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 10px;
}

.emp-group.is-exempt {
  background: #f1f5f9;
  color: #475569;
  border-color: #e2e8f0;
}

.emp-dept {
  margin-top: 2px;
  color: #64748b;
  font-size: 11px;
  font-weight: 400;
}

.emp-stats {
  gap: 4px;
  margin-top: 5px;
}

.emp-stats span {
  font-size: 11px;
  padding: 0 5px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #475569;
  white-space: nowrap;
}

.emp-stats .is-warn {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fcd34d;
}

.emp-stats .is-ok {
  background: #f0fdf4;
  color: #00763f;
}

.matrix-table tbody tr:hover > * {
  background: #f8fafc;
}

.no-record {
  display: block;
  text-align: center;
  color: #94a3b8;
}

.matrix-cell-btn {
  width: 100%;
  min-height: 58px;
  border-radius: 8px;
  border: 1px solid transparent;
  padding: 5px 6px;
  text-align: left;
  font: inherit;
  font-variant-numeric: tabular-nums;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 3px;
  transition: transform .12s ease, box-shadow .12s ease, border-color .12s ease;
}

.matrix-cell-btn:enabled:hover {
  transform: translateY(-1px);
  box-shadow: 0 3px 10px rgba(15, 23, 42, .08);
}

.matrix-cell-btn:focus-visible,
.matrix-scroll:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
}

.cell-head {
  justify-content: space-between;
  gap: 0 4px;
  font-size: 12px;
  font-weight: 700;
  line-height: 1.2;
}

.cell-sub {
  gap: 2px 4px;
  font-size: 11px;
  line-height: 1.25;
  color: #64748b;
}

.cell-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.cell-badge {
  font-size: 10px;
  padding: 0 4px;
  border-radius: 3px;
  background: rgba(0, 139, 75, .11);
  color: #00763f;
  font-weight: 600;
}

.cell-normal {
  background: #f8fdf9;
  border-color: #dcfce7;
  color: #00763f;
}

.cell-normal .cell-dot {
  background: #10b981;
}

.cell-normal:hover {
  border-color: #86efac;
  background: #f0fdf4;
}

.cell-warn {
  background: #fffbeb;
  border-color: #fcd34d;
  color: #b45309;
}

.cell-warn .cell-sub {
  color: #92400e;
}

.cell-warn .cell-dot {
  background: #f59e0b;
}

.cell-warn:hover {
  border-color: #f59e0b;
}

.cell-danger {
  background: #fef2f2;
  border-color: #fca5a5;
  color: #b91c1c;
}

.cell-danger .cell-sub {
  color: #991b1b;
}

.cell-danger .cell-dot {
  background: #ef4444;
}

.cell-danger:hover {
  border-color: #ef4444;
}

.cell-leave {
  background: #fff;
  border: 1px dashed #86efac;
  color: #00763f;
}

.cell-duty {
  background: #ecfdf5;
  border-color: #6ee7b7;
  color: #047857;
}

.cell-rest,
.cell-holiday,
.cell-exempt {
  align-items: center;
  text-align: center;
  background: #f8fafc;
  border-color: #f1f5f9;
  color: #94a3b8;
}

.cell-holiday {
  color: #b91c1c;
}

.cell-exempt {
  border-color: #e2e8f0;
  color: #475569;
}

.cell-exempt .cell-sub {
  color: #008b4b;
}

@media (max-width: 780px) {
  .matrix-scroll {
    --employee-width: 158px;
  }

  .matrix-table .col-emp {
    padding: 8px;
  }
}
</style>
