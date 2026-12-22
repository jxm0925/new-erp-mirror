export const modelKey = model => model.service_code + '::' + model.model_name

export const limitFields = [
  { key: 'daily_calls', label: '每日总次数', short: '日次数', min: 1, max: 100000 },
  { key: 'monthly_calls', label: '每月总次数', short: '月次数', min: 1, max: 3000000 },
  { key: 'daily_tokens', label: '每日总 Token', short: '日 Token', min: 1000, max: 1000000000 },
  { key: 'monthly_tokens', label: '每月总 Token', short: '月 Token', min: 1000, max: 10000000000 }
]

export const tokenFields = [
  { key: 'rate_limit_per_min', label: '每分钟限流（次）', max: 120 },
  { key: 'default_expires_days', label: '默认有效期（天）', max: 365, optional: true },
  { key: 'max_active_tokens', label: '单人最大有效密钥数', max: 20 }
]

export function readNumber(value, field) {
  const text = String(value ?? '').trim()
  if (!text && field.optional) return null
  const n = Number(text)
  if (!/^\d+$/.test(text) || n < (field.min || 1) || n > field.max) {
    throw new Error(field.label + '须为 ' + (field.min || 1) + ' 至 ' + field.max + ' 的整数')
  }
  return n
}

function limits(input) {
  return Object.fromEntries(limitFields.map(field => [
    field.key, readNumber(input[field.key], { ...field, optional: true })
  ]))
}

export function policyLimits(form) {
  const map = {}
  for (const [key, row] of Object.entries(form.model_limits)) {
    // 个人特批中显式的空行解除该型号上限，删除整行才是恢复继承，不能过滤空值。
    try {
      map[key] = limits(row)
    } catch (err) {
      throw new Error(key + ' · ' + err.message)
    }
  }
  return { ...limits(form), model_limits: map }
}

export function tokenPolicy(token) {
  if (!token.channels.length) throw new Error('请至少选择一个接入通道')
  const result = { ...token }
  for (const field of tokenFields) result[field.key] = readNumber(token[field.key], field)
  return result
}

// 仅用于已获管理权限的基线预览。角色没有独立策略时，不把全公司默认再叠加到其他已定制角色上。
export function roleBaseline(user, config) {
  const policies = user.roles.map(role => config.role_policies[role.code]).filter(Boolean)
  if (!policies.length) policies.push(config.default_policy)
  const keys = config.catalog_models.map(modelKey)
  const widest = values => values.includes(null) ? null : Math.max(...values)
  const tokens = policies.map(policy => policy.self_service_token)
  return {
    allowed_models: keys.filter(key => policies.some(p => p.allow_all_models || p.allowed_models.includes(key))),
    allow_vision_relay: policies.some(p => p.allow_vision_relay),
    ...Object.fromEntries(limitFields.map(({ key }) => [key, widest(policies.map(p => p[key]))])),
    self_service_token: {
      enabled: tokens.some(token => token.enabled),
      channels: [...new Set(tokens.flatMap(token => token.channels))],
      max_security_level: tokens.some(token => token.max_security_level === 'L2') ? 'L2' : 'L1',
      ...Object.fromEntries(tokenFields.map(({ key }) => [key, widest(tokens.map(t => t[key]))]))
    }
  }
}
