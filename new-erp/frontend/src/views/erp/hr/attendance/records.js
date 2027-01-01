import { erpDateTime } from '@/utils/dateTime'
import { dayType, dutyRoles, week, weekday } from './schedule'

export const statuses = {
  normal: '正常',
  exempt_normal: '规则豁免正常',
  leave: '请假',
  duty_settled: '值班已结算',
  attention: '待核验',
  rest: '休息',
  late: '迟到',
  early_leave: '早退',
  missing: '缺卡',
  absent: '旷工'
}

export const recordRoles = { ...dutyRoles, next_morning_comp: '值班次日补休' }

export const approvalTypes = {
  leave: '请假',
  overtime: '加班',
  repair: '补卡申请',
  out: '外出',
  trip: '出差'
}

// 按钮由权限码决定，操作目标还要落在该权限的部门和人员范围内。
export function canTarget(meta, permission, departmentId = meta.department_legacy_id, userId = null) {
  if (!meta.permissions[permission]) return false
  const action = meta.action_scopes?.[permission]
  if (!action) return false
  if (departmentId != null && !action.department_ids.includes(departmentId)) return false
  return userId == null || action.scope !== 'self' || userId === meta.user_legacy_id
}

export function today() {
  return erpDateTime(new Date().toISOString(), 10, 'Asia/Shanghai')
}

// 先取上海考勤日，再按纯日期加减，避免浏览器所在时区和夏令时改变区间。
function shiftDay(date, days) {
  const value = new Date(date)
  value.setUTCDate(value.getUTCDate() + days)
  return value.toISOString().slice(0, 10)
}

export function recentWeek() {
  return dailyRange()
}

export function dailyRange(from, to, days = 7) {
  const end = to || (from ? shiftDay(from, days - 1) : today())
  return { date_from: from || shiftDay(end, 1 - days), date_to: end }
}

export function dailyPeriods() {
  const end = today()
  const first = end.slice(0, 7) + '-01'
  const last = new Date(first)
  last.setUTCMonth(last.getUTCMonth() + 1, 0)
  return [
    { label: '近 7 天', range: dailyRange(null, end) },
    { label: '近 14 天', range: dailyRange(null, end, 14) },
    { label: '本月', range: { date_from: first, date_to: last.toISOString().slice(0, 10) } }
  ]
}

export function rangeDays(from, to) {
  return (Date.parse(to) - Date.parse(from)) / 86400000 + 1
}

export function dayLabel(row) {
  const kind = row.day_type_source === 'statutory_holiday' ? '法定节假日' : '节假日'
  const label = row.day_type === 'holiday' && row.holiday_name ? kind + '（' + row.holiday_name + '）' : dayType(row)
  return [week[weekday(row.work_date)], label].filter(Boolean).join(' · ')
}

export function dutyLabel(row) {
  if (!row.duty_role) return row.day_type === 'workday' ? '常规班' : '未排班'
  const role = recordRoles[row.duty_role] || row.duty_role
  return ['primary', 'secondary'].includes(row.duty_role) ? dayType(row) + role : role
}

export function isException(status) {
  return ['attention', 'late', 'early_leave', 'missing', 'absent'].includes(status)
}

export function approvalLabel(item) {
  return [item.approval_type_label || approvalTypes[item.approval_type], item.sub_type].filter(Boolean).join(' · ')
}

// 打卡可能跨午夜。只在与考勤日相同的情况下省略日期，避免次日签退看起来早于签到。
export function punchTime(value, date, seconds = false) {
  if (!value) return '—'
  return value.slice(value.startsWith(date) ? 11 : 0, seconds ? 19 : 16)
}

// 台账和流水共用年份步进、即时搜索与部门切换。切换账年时先移除旧行，
// 防止在新年份的表头下沿用上一年员工余额打开调账弹窗。
export function annualReport(defaultFilters, list) {
  return {
    mixins: [attendanceReport(defaultFilters, function (params) {
      return list({ ...params, year: this.year })
    })],
    props: { year: { type: Number, required: true } },
    watch: {
      year() {
        this.pageResult = null
        this.search()
      }
    },
    beforeDestroy() {
      clearTimeout(this.searchTimer)
      this.requestId++
    },
    methods: {
      departmentChanged() {
        this.pageResult = null
        this.reset()
      },
      reset() {
        this.filters = defaultFilters()
        this.perPage = 10
        this.search()
      },
      search() {
        clearTimeout(this.searchTimer)
        this.query()
      },
      scheduleSearch() {
        clearTimeout(this.searchTimer)
        this.searchTimer = setTimeout(this.search, 300)
      }
    }
  }
}

// 翻页和核验后刷新沿用上次查询条件，避免把搜索框尚未提交的内容混入当前结果。
export function attendanceReport(defaultFilters, list) {
  return {
    props: { meta: { type: Object, required: true } },
    data() {
      return {
        filters: defaultFilters(),
        applied: {},
        page: 1, perPage: 10, total: 0, pageResult: null,
        loading: false, error: '', requestId: 0
      }
    },
    created() {
      this.query()
    },
    computed: {
      rows() { return this.pageResult?.items || [] }
    },
    watch: {
      'meta.department_legacy_id': 'departmentChanged'
    },
    methods: {
      canTarget,
      requestPage: list,
      departmentChanged() {
        this.reset()
      },
      reset() {
        this.filters = defaultFilters()
        this.perPage = 10
        this.query()
      },
      query() {
        const { date_from, date_to } = this.filters
        if (date_from && date_to && date_from > date_to) {
          this.$message.warning('开始日期不能晚于结束日期')
          return
        }
        this.applied = { ...this.filters, department_legacy_id: this.meta.department_legacy_id ?? undefined }
        return this.refresh(1)
      },
      async refresh(page = this.page, perPage = this.perPage) {
        const requestId = ++this.requestId
        this.loading = true
        this.error = ''
        try {
          const result = await this.requestPage({ ...this.applied, page, per_page: perPage })
          if (requestId !== this.requestId) return
          // 核验后该行可能离开“待核验”结果集，最后一页变空时自动回到最后一个有效页。
          const lastPage = Math.max(1, Math.ceil(result.total / (result.per_page || 10)))
          if (page > lastPage) return this.refresh(lastPage, perPage)
          this.page = result.page
          this.perPage = result.per_page || 10
          this.total = result.total
          // 日期表头、异常人数和记录须来自同一次有效响应，过期请求不能单独改写表头。
          this.pageResult = result
        } catch (error) {
          if (requestId !== this.requestId) return
          this.pageResult = null
          this.total = 0
          this.error = error.userMessage || '考勤数据加载失败，请重试'
        } finally {
          if (requestId === this.requestId) this.loading = false
        }
      }
    }
  }
}
