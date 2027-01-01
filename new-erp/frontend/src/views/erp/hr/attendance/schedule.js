export const dutyRoles = {
  primary: '主值',
  secondary: '副值',
  promo_sales: '活动值班',
  promo_support: '跨部门支援'
}

export const week = ['周一', '周二', '周三', '周四', '周五', '周六', '周日']

export const seasonLabels = {
  summer: '夏令时', winter: '冬令时', standard: '全年作息', all_year: '全年作息'
}

export const restPolicyLabels = {
  sunday_only: '周日单休', weekend: '周末双休', single_double: '大小周', custom_weekly: '自定义每周休息日'
}

export function formatRestWeekdays(weekdays) {
  return [...new Set(weekdays || [])].sort().map(n => week[n - 1]).join('、') || '无固定周休'
}

export function formatRestPolicy(config) {
  const policy = config?.rest_policy
  if (policy === 'custom_weekly' && Array.isArray(config.rest_weekdays)) {
    const days = formatRestWeekdays(config.rest_weekdays)
    return config.rest_weekdays.length ? '每' + days + '休' : days
  }
  if (policy === 'single_double' && config.alternate_base_date) {
    return '大小周（' + config.alternate_base_date + ' 所在周双休）'
  }
  return restPolicyLabels[policy] || ''
}

export function formatDeptRestSchedule(restSchedule, companyRef) {
  if (restSchedule?.mode === 'weekly') return '每周固定休息日（' + formatRestWeekdays(restSchedule.rest_weekdays) + '）'
  if (restSchedule?.mode === 'single_double') return formatRestPolicy({ ...restSchedule, rest_policy: 'single_double' })
  const policy = formatRestPolicy(companyRef)
  return policy ? policy + '（跟随公司）' : '跟随公司默认'
}

export function restSummary(summary) {
  if (!summary?.label) return ''
  if (summary.source === 'dingtalk_user') return summary.label + '（个人考勤组）'
  const label = summary.mode === 'single_double' && summary.alternate_base_date
    ? formatRestPolicy({ rest_policy: summary.mode, alternate_base_date: summary.alternate_base_date }) : summary.label
  return label + (summary.source === 'department' ? '（本部门）' : '（跟随公司）')
}

// 月中切换常规制度时分别标明起始日。仅调休个别日期不会增加重复的制度标签。
export function monthRestSummary(calendar) {
  const periods = []
  for (const day of calendar.days) {
    const label = restSummary(day.effective_rest_summary || calendar.effective_rest_summary)
    if (label && periods[periods.length - 1]?.label !== label) periods.push({ date: day.date, label })
  }
  if (periods.length <= 1) return periods[0]?.label || restSummary(calendar.effective_rest_summary)
  return periods.map(item => Number(item.date.slice(-2)) + ' 日起 ' + item.label).join(' · ')
}

export function activeSeason(config, date) {
  if (config.schedule_mode === 'all_year') return 'standard'
  const start = config.summer?.start_mmdd
  const end = config.winter?.start_mmdd
  if (!start || !end) return ''
  // 两个切换日均包含当天，夏令时可跨年。日期由调用方按考勤时区提供。
  const day = date.slice(5)
  const summer = start < end ? day >= start && day < end : day >= start || day < end
  return summer ? 'summer' : 'winter'
}

export function weekday(date) {
  return (new Date(date).getUTCDay() + 6) % 7
}

export function dayType(day) {
  return dayBadge(day).text
}

export function dayBadge(day) {
  const source = day.day_type_source
  const statutory = day.is_statutory_holiday || source === 'statutory_holiday'
  const origin = source?.startsWith('dept_') ? '（部门调整）' : source?.startsWith('company_') ? '（公司调整）' : ''
  let tone = 'normal'
  let text = '工作日'
  let title = text
  if (day.day_type === 'holiday') {
    tone = 'holiday'
    text = (statutory && day.holiday_short_name) || day.holiday_name || '节假日'
    const kind = statutory ? '法定节假日' : source === 'company_holiday' ? '公司放假' : source === 'dept_holiday' ? '部门节假日' : '节假日'
    title = day.holiday_name && day.holiday_name !== kind ? kind + ' · ' + day.holiday_name : kind
  } else if (day.day_type === 'rest_day') {
    tone = 'rest'
    const adjusted = day.is_adjusted_rest || ['dept_rest_day', 'company_rest_day'].includes(source)
    text = adjusted ? '调休休息' : '休息日'
    title = adjusted ? text + origin : text
  } else if (day.is_adjusted_workday || ['dept_workday', 'company_workday'].includes(source)) {
    tone = 'work'
    text = '调休上班'
    title = text + origin
  }
  if (!statutory && day.statutory_holiday_name) title += ' · 原法定节假日：' + day.statutory_holiday_name
  return { tone, text, title }
}

export function dutyStats(person) {
  return [person.primary, person.secondary, person.sunday, person.promo_sales + person.promo_support]
}

// 排班保存只传可编辑项，不能将日历展示用的人员、规则和结算快照写回。
export function dayRequest(day, schedules) {
  return {
    date: day.date,
    lock_version: day.lock_version,
    schedules: schedules.map(row => ({
      duty_role: row.duty_role,
      user_legacy_id: row.user_legacy_id,
      campaign_name: row.campaign_name || null,
      override_comp_days: numericOverride(row.override_comp_days),
      override_early_leave_minutes: numericOverride(row.override_early_leave_minutes),
      remark: row.remark || null
    }))
  }
}

// 输入留空时继承规则，明确填写 0 才是当天不补休或不提前。
function numericOverride(value) {
  return value == null || String(value).trim() === '' ? null : Number(value)
}
