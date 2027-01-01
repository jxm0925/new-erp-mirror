export function stageDisplayName(node) {
  const id = node.production_stage_id || node.stage_id
  return node.stage_name || node.stage_code || (id ? '阶段 ' + id : '未归类')
}

// 只合并路线中连续的同阶段节点。返回同一阶段时另起一组，不重排节点或改变工时编辑行的身份。
export function operationStageGroups(nodes = []) {
  const groups = []
  nodes.forEach((node, index) => {
    const context = node.execution_context || 'production'
    const id = node.production_stage_id || node.stage_id
    const name = stageDisplayName(node)
    const key = context + ':' + (id || name)
    let group = groups[groups.length - 1]
    if (!group || group.key !== key) {
      group = { key, index, name, context, operations: [] }
      groups.push(group)
    }
    group.operations.push(node)
  })
  return groups
}

export function stageSpanMethod(nodes) {
  const spans = operationStageGroups(nodes).flatMap(({ operations }) =>
    operations.map((_, index) => index ? [0, 0] : [operations.length, 1]))
  return ({ column, rowIndex }) => column.property === 'stage_name' ? spans[rowIndex] : [1, 1]
}
