const view = require('../../../utils/warehouse-page');
const display = require('../../../utils/production-display');
const { fileUrl } = require('../../../components/workshop-reference/files');

// 整单可能含多种配置。只有当前行确实对应订单摘要时，才允许借用摘要中的选配。
function productLine(line, info = null) {
  const productText = line.product_name || line.item_name || line.item_code || '';
  const spec = line.sku_name || line.specification || line.item_spec || '';
  const specText = spec === productText ? '' : spec;
  // BomOptionDisplay 对旧订单只在商品明细的摘要中保留电压和水泵。订单级摘要可能回填 SKU，不能取它补值。
  const legacy = line.sales_order_line_id && Array.isArray(line.bom_option_items) && !line.bom_option_items.length
    && line.config_summary ? line.config_summary.split(' · ').map(text => ({ text })) : [];
  const options = legacy.length ? { bom_option_items: legacy } : (line.bom_option_items?.length ? null : info);
  const configTags = display.configTags(options, { ...line, specText });
  return {
    ...line, productText, specText, configTags,
    imageUrl: fileUrl(line.product_image),
    qtyText: view.quantity(line.base_qty),
    unitText: line.unit_name || (line.serial_nos?.length ? '台' : '件'),
    serialText: (line.serial_nos || []).join('、'),
  };
}

module.exports = { productLine };
