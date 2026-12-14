// 物料列表和详情走普通读取，编辑页还要预读综合表单，该接口只认 .view。
export const canViewItemList = can => can(['master.item', 'master.item.view'])
export const canEditItemForm = can => can('master.item.view') && can('master.item.edit')

const defaultItemWrite = ['master.sku_item_relation.create', 'master.sku_item_relation.set_primary']
export const hasDefaultItemWrite = can => can([...defaultItemWrite, 'sku_item_relation.change', 'sku_item_relation.set'])

export function canSetDefaultItem(can, sku) {
  if (!sku || (sku.line_type || sku.order_line_type) !== 'physical' || !Array.isArray(sku.item_relations)) return false
  if (!can(['master.sku_item_relation', 'master.sku_item_relation.view'])) return false
  // 后端锁内按当前主关系区分旧版首次设置权和更换权，物料停用或缺失仍算已有关系。
  const current = sku.item_relations.filter(row => row.status === 'active' && row.is_primary)
  return current.length <= 1 && can([...defaultItemWrite, current.length ? 'sku_item_relation.change' : 'sku_item_relation.set'])
}
