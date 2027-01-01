import { canAccessRoute, routeDeclaresPermission } from './routeAccess'

export const UNGROUPED_MENU_MARKER = '__UNGROUPED__'

const aiMenuPaths = new Map([['ai.chat', '/ai/chat'], ['ai.tools', '/ai/tools-mcp']])

function menuPath(node) {
  return node.path || aiMenuPaths.get(node.code)
}

function leaves(nodes) {
  return (nodes || []).reduce((list, node) => list.concat(node.children && node.children.length ? leaves(node.children) : (menuPath(node) ? [node] : [])), [])
}

export function menuGroupName(node) {
  // 新接口显式返回 null 时按默认分组处理，只有旧接口完全缺少字段才用备注。
  return String((node.group_name === undefined ? node.remark : node.group_name) || '').trim()
}

export function menuPathType(path) {
  if (!path || /[\p{Cc}\s\\]/u.test(path)) return ''
  if (/^\/(?!\/)/.test(path)) return 'internal'
  if (!/^https?:\/\/[^/?#@]/i.test(path)) return ''
  try {
    const url = new URL(path)
    return url.hostname && !url.username && !url.password ? 'external' : ''
  } catch {
    return ''
  }
}

export function resolveMenuTarget(path, router) {
  const type = menuPathType(path)
  if (!type) return null
  if (type === 'external') return { path, to: path, direct: true, isExternal: true }
  const route = router.resolve(path).route
  if (!route.matched.length || route.path === '/console') return null
  // Vue Router 已解析编码、空值与重复参数，只归一化键顺序，保留同名参数的值顺序。
  const query = Object.fromEntries(Object.keys(route.query).sort().map(key => [key, route.query[key]]))
  const to = router.resolve({ path: route.path, query, hash: route.hash }).route.fullPath
  return { path: route.path, to, query, direct: !route.redirectedFrom, isExternal: false, route }
}

export function uniqueMenuTargets(items) {
  // 旧别名常附带额外参数（例如物料类目）。先剔除已有直接入口的重定向，再区分直接入口的 query。
  const directPaths = new Set(items.filter(item => item.direct).map(item => item.path))
  const seen = new Map()
  items.forEach(item => {
    if (!item.direct && directPaths.has(item.path)) return
    const previous = seen.get(item.to)
    if (!previous || (item.enabled && !previous.enabled)) seen.set(item.to, item)
  })
  return new Set(seen.values())
}

// 站内路由与路由守卫共用权限校验。外链没有路由元数据，必须有明确的菜单授权。
function entry(node, router, access) {
  const resolved = resolveMenuTarget(menuPath(node), router)
  if (!resolved) return null
  const { route, ...target } = resolved
  const visible = route && routeDeclaresPermission(route)
    ? canAccessRoute(route, access)
    : access.profile.is_super_admin || (target.isExternal ? node.granted === true : node.granted !== false)
  if (!visible) return null
  return { ...target, name: node.name, icon: node.icon, rawGroupName: menuGroupName(node) }
}

export function matchingMenuItem(items, route) {
  const candidates = items.filter(item => !item.isExternal && item.path === route.path)
  const exact = candidates.find(item => item.to === route.fullPath)
  if (exact) return exact
  // 跳转时可能附加业务筛选条件，选择包含全部菜单参数、且命中参数最多的一项。
  return candidates.reduce((best, item) => {
    const keys = Object.keys(item.query)
    if (best && keys.length <= Object.keys(best.query).length) return best
    return keys.every(key => JSON.stringify(item.query[key]) === JSON.stringify(route.query[key])) ? item : best
  }, null)
}

/**
 * 全模块左侧导航默认二级业务分组定义：
 * - 优先使用后台「系统管理 -> 菜单管理」中配置的 group_name（自定义或修改后的分组名）；
 * - 仅提供默认分组名，组顺序与组内顺序均以后台 sort 为准。
 */
export const SECTION_GROUPS = Object.assign(Object.create(null), {
  ai: [{ name: '智能体对话', paths: Array.from(aiMenuPaths.values()) }],
  production: [
    { name: '工单与车间执行', paths: ['/production/order-confirmations', '/production/work-orders', '/production/board', '/production/serials'] },
    { name: '技术与绩效统计', paths: ['/production/tech', '/production/drawing-statistics', '/production/performance/orders'] },
    { name: '生产基础配置', paths: ['/production/operations', '/production/routings', '/production/performance/templates'] }
  ],
  master: [
    { name: '商品与物料体系', paths: ['/master/products', '/master/skus', '/master/items', '/master/sku-item-relations'] },
    { name: '往来与基础档案', paths: ['/master/suppliers', '/master/warehouse-locations', '/master/base-archives', '/master/imports'] }
  ],
  purchase: [
    { name: '需求与采购计划', paths: ['/purchase/production-shortages', '/purchase/requests', '/purchase/plans'] },
    { name: '订单与到货退货', paths: ['/purchase/orders', '/purchase/receipts', '/purchase/returns'] }
  ],
  inventory: [
    { name: '出入库与生产供料', paths: ['/inventory/posting', '/inventory/inbound-confirmations', '/inventory/material-deliveries', '/inventory/material-returns'] },
    { name: '库存查询与预警', paths: ['/inventory/balances', '/inventory/transactions', '/inventory/alerts'] },
    { name: '盘点调拨与调整', paths: ['/inventory/stocktakes', '/inventory/transfers', '/inventory/adjustments'] }
  ],
  sales: [
    { name: '工作台与看板', paths: ['/sales/workbench', '/sales/crm-dashboard', '/sales/crm-settings'] },
    { name: '客户与商机 (CRM)', paths: ['/sales/leads', '/sales/opportunities', '/sales/customers', '/sales/crm-team'] },
    { name: '订单与履约交付', paths: ['/sales/orders', '/sales/shipments', '/sales/returns', '/sales/aftersales'] }
  ],
  finance: [
    { name: '收付款与往来结算', paths: ['/finance/receipts', '/finance/payments', '/finance/payment-requests', '/finance/payables', '/finance/invoices'] },
    { name: '资金账户与换汇', paths: ['/finance/accounts', '/finance/transfers', '/finance/account-valuations'] },
    { name: '财务统计与规则', paths: ['/finance/statistics', '/finance/funding-policies'] }
  ],
  approval: [
    { name: '待办与审批', paths: ['/approvals/tasks'] },
    { name: '流程与表单配置', paths: ['/approvals/flows', '/approvals/forms'] }
  ],
  system: [
    { name: '组织与账号权限', paths: ['/system/departments', '/system/business-staff', '/system/admins', '/system/roles'] },
    { name: '系统与菜单配置', paths: ['/system/menus', '/system/document-number-rules', '/system/third-party-services', '/system/storage-files'] }
  ]
})

export function defaultGroupNameForMenu(sectionCode, path) {
  if (!sectionCode || !path) return ''
  const groups = SECTION_GROUPS[sectionCode] || []
  const matched = groups.find(group => group.paths.includes(path.split(/[?#]/, 1)[0]))
  return matched ? matched.name : ''
}

export function defaultGroupsForSection(sectionCode) {
  return (SECTION_GROUPS[sectionCode] || []).map(group => group.name)
}

function resolveEffectiveGroup(sectionCode, item, hasDefaultGroups) {
  if (item.rawGroupName === UNGROUPED_MENU_MARKER) return ''
  if (item.rawGroupName) return item.rawGroupName
  return defaultGroupNameForMenu(sectionCode, item.path) || (hasDefaultGroups ? '其他功能' : '')
}

function groupSectionItems(sectionCode, dedupedFlat, raw, keep) {
  const groupDefs = SECTION_GROUPS[sectionCode]
  const hasExplicitGroupConfig = dedupedFlat.some(item => !!item.rawGroupName)

  if (!hasExplicitGroupConfig && !groupDefs) {
    return raw.map(item => item.children ? { ...item, children: item.children.filter(keep) } : item)
      .filter(item => item.children ? item.children.length : keep(item))
  }

  // 接口按 sort、id 输出。按首次出现的组名聚合，组内保持同一顺序。
  const buckets = []
  const groupMap = new Map()
  dedupedFlat.forEach(item => {
    const groupName = resolveEffectiveGroup(sectionCode, item, !!groupDefs)
    if (!groupName) {
      buckets.push(item)
      return
    }
    let bucket = groupMap.get(groupName)
    if (!bucket) {
      bucket = { name: groupName, children: [], hasExplicit: false }
      groupMap.set(groupName, bucket)
      buckets.push(bucket)
    }
    if (item.rawGroupName && item.rawGroupName !== UNGROUPED_MENU_MARKER) {
      bucket.hasExplicit = true
    }
    bucket.children.push(item)
  })

  // 如果仅剩 1 个未显式命名且条目 <= 2 的默认兜底分组，精简平铺；显式命名的分组始终保留标题。
  if (buckets.length === 1 && buckets[0].children && buckets[0].children.length <= 2 && !buckets[0].hasExplicit) {
    return buckets[0].children
  }
  return buckets.map(bucket => (bucket.children ? { name: bucket.name, children: bucket.children } : bucket))
}

/**
 * 左侧导航：后台菜单树（一级是模块）→ 分区、条目、分组。
 * 对所有可见模块统一排除旧重定向别名，允许同一路由配置多个不同参数的业务入口。
 */
export function buildMenuSections(menus, router, access) {
  const sections = (menus || []).map(node => {
    const nodes = node.children && node.children.length ? node.children : [node]
    const raw = nodes.map(child => child.children && child.children.length
      ? { name: child.name, children: leaves(child.children).map(leaf => entry(leaf, router, access)).filter(Boolean) }
      : entry(child, router, access)).filter(Boolean)
    const flat = raw.flatMap(item => item.children || [item])
    return { node, raw, flat }
  })
  const visible = uniqueMenuTargets(sections.flatMap(section => section.flat))
  const keep = item => visible.has(item)
  return sections.map(({ node, raw, flat }) => {
    const dedupedFlat = flat.filter(keep)
    const items = groupSectionItems(node.code, dedupedFlat, raw, keep)
    return { key: node.code, title: node.name, icon: node.icon || 'el-icon-menu', items }
  }).filter(section => section.items.length)
}
