import { formatDeptRestSchedule, formatRestWeekdays } from './schedule'

// 规则数值和日历均由接口提供。表单、历史版本和试算差异共用同一套名称、单位及枚举。
const modes = { next_morning: '次日上午休', ledger: '记入补休余额' }
const restPolicies = { defer_next_workday: '顺延至下一工作日', to_ledger: '转入补休余额' }
const overlapPolicies = { max: '取高值（不叠加）', stack: '叠加补休', override: '大促覆盖日常值班' }

export const ruleGroups = [
  {
    title: '生效范围与补休账本',
    fields: [
      { key: 'comp_leave.expire_days', label: '有效期（天，0 为不过期）', integer: true, max: 730 },
      { key: 'comp_leave.min_unit_days', label: '最小请休粒度（天）', min: 0.01 },
      { key: 'comp_leave.auto_deduct_dingtalk_comp', label: '钉钉「调休」自动核减余额', toggle: true }
    ]
  },
  {
    title: '工作日 · 主值',
    fields: [
      { key: 'workday_primary.headcount', label: '每日主值人数', integer: true, min: 0, max: 20 },
      { key: 'workday_primary.early_leave_minutes', label: '提前下班（分钟）', integer: true, max: 240 },
      { key: 'workday_primary.online_until', label: '线上值班截止', time: true },
      { key: 'workday_primary.comp_days', label: '补休天数' },
      { key: 'workday_primary.comp_mode', label: '补休方式', options: modes },
      { key: 'workday_primary.next_day_rest_policy', label: '次日遇休息日', options: restPolicies }
    ]
  },
  {
    title: '工作日 · 副值（默认 0 人不设）',
    fields: [
      { key: 'workday_secondary.headcount', label: '每日副值人数（0 为不设）', integer: true, min: 0, max: 20 },
      { key: 'workday_secondary.early_leave_minutes', label: '提前下班（分钟）', integer: true, max: 240 },
      { key: 'workday_secondary.comp_days', label: '补休天数' },
      { key: 'workday_secondary.comp_mode', label: '补休方式', options: modes },
      { key: 'workday_secondary.next_day_rest_policy', label: '次日遇休息日', options: restPolicies }
    ]
  },
  {
    title: '休息日与节假日（主值/副值）',
    fields: [
      { key: 'rest_day_primary.headcount', label: '主值人数', integer: true, min: 0, max: 20 },
      { key: 'rest_day_primary.comp_days', label: '主值补休天数' },
      { key: 'rest_day_secondary.headcount', label: '副值人数（0 为不设副值）', integer: true, min: 0, max: 20 },
      { key: 'rest_day_secondary.comp_days', label: '副值补休天数' }
    ]
  },
  {
    title: '大促 / 专项跨部门值班',
    fields: [
      { key: 'promo.sales_comp_days', label: '本部门活动值班补休（天/日）' },
      { key: 'promo.support_comp_days', label: '跨部门支援补休（天/日）' },
      { key: 'promo.overlap_policy', label: '与主副值撞期', options: overlapPolicies }
    ]
  }
]

export const specialDates = [
  { key: 'custom_rest_days', label: '部门调休休息日' },
  { key: 'custom_workdays', label: '部门调休上班日' },
  { key: 'custom_holidays', label: '部门自定义节假日' }
]

export const restModes = { inherit_company: '跟随公司默认', weekly: '自定义每周休息日', single_double: '大小周' }
const restFields = {
  rest_schedule: '部门常规休息制度',
  'rest_schedule.mode': '部门常规休息制度',
  'rest_schedule.rest_weekdays': '每周固定休息日',
  'rest_schedule.alternate_base_date': '双休基准周日期'
}

const fields = {}
for (const group of ruleGroups) {
  for (const field of group.fields) {
    const [section, name] = field.key.split('.')
    const prefix = section.startsWith('workday_') ? group.title + ' · '
      : section.startsWith('rest_day_') ? '休息日 · '
        : section === 'promo' ? '大促 · ' : ''
    Object.assign(field, { section, name, title: prefix + field.label })
    fields[field.key] = field
  }
}

export function ruleFieldName(key) {
  if (key === 'custom_headcounts') return '指定日期人数'
  return restFields[key] || fields[key]?.title || specialDates.find(item => item.key === key)?.label || key
}

export function ruleValue(key, value) {
  if (key === 'custom_headcounts') {
    return Object.keys(value || {}).sort().map(date => {
      const { primary, secondary } = value[date]
      return `${date}（${primary}主/${secondary}副）`
    }).join('、') || '无'
  }
  if (key === 'rest_schedule') return formatDeptRestSchedule(value)
  if (key === 'rest_schedule.mode') return restModes[value] || restModes.inherit_company
  if (key === 'rest_schedule.rest_weekdays') return formatRestWeekdays(value)
  if (key === 'custom_rest_days' && !value) return '无'
  // 旧版详情没有人数字段，首次建规则时对比项中的 null 则表示此前未设置。
  if (key.endsWith('.headcount') && value === undefined) return key === 'workday_secondary.headcount' ? '0 人（不设）' : '1 人'
  if (value == null) return '未设置'
  if (Array.isArray(value)) return value.join('、') || '无'
  if (typeof value === 'boolean') return value ? '开启' : '关闭'
  if (key === 'comp_leave.expire_days' && Number(value) === 0) return '不过期'
  if (key.endsWith('.headcount')) return Number(value) === 0 ? '0 人（不设）' : value + ' 人'
  if (key.endsWith('_days')) return value + ' 天'
  if (key.endsWith('_minutes')) return value + ' 分钟'
  return fields[key]?.options?.[value] || value
}

export function ruleDepartmentName(meta, departmentId) {
  return meta.departments.find(item => item.legacy_id === departmentId)?.name || '当前部门'
}
