export const cuttingRoleLabels = Object.freeze({
  none: '无',
  length_measure: '长度计量',
  length_piece: '定长件数',
  area_measure: '面积计量',
  area_piece: '定尺板片'
})

export function cuttingMetricName (role) {
  return ({ length_measure: '米', area_measure: '平方米' })[role] || ''
}
