export const capabilityOptions = [
  { key: 'supports_inspect_complete', label: '允许检验完工', summary: '检验' },
  { key: 'requires_packaging', label: '包装作业（需选包装方案）', summary: '包装' },
  { key: 'is_dispatch_step', label: '发运/装车交付环节', summary: '发运/装车' }
]

export function capabilityLabels(row) {
  const configured = row.capabilities ?? row.parameters?.capabilities ?? {}
  const labels = capabilityOptions
    .filter(item => [true, 1, '1'].includes(configured[item.key]))
    .map(item => item.summary)
  return labels.length ? labels : ['自定义发货作业']
}

export function capabilitySummary(row) {
  return capabilityLabels(row).join('、')
}
