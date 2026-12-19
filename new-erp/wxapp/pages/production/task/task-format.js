function buildSpecText(obj) {
  if (!obj) return '';
  if (obj.specification) return obj.specification;
  const parts = [obj.item_spec || obj.component_item_spec, obj.material_grade, obj.cut_spec].filter(Boolean);
  if (parts.length) return parts.join(' · ');
  if (obj.sku_name && obj.sku_name !== obj.product_name && obj.sku_name !== obj.item_name) return obj.sku_name;
  return obj.sku_name || '';
}

// 只识别显式的序列号字段。路径和参数同时给码、重复字段、截断的转义都不能猜选。
function parseSerial(raw) {
  const code = String(raw || '').trim();
  if (!code) return '';
  try {
    if (code[0] === '{') {
      const data = JSON.parse(code);
      const keys = code.match(/"(?:serial_no|sn)"\s*:/g) || [];
      if (keys.length !== 1) return '';
      const value = data.serial_no === undefined ? data.sn : data.serial_no;
      return typeof value === 'string' ? value.trim() : '';
    }
    const label = code.match(/^(?:ERP:)?(?:SN|SERIAL_NO):([^:/?#&]+)$/i);
    if (label) return label[1].trim();
    if (!/[/?#=&]/.test(code)) return code;
    const values = [];
    // 小程序码也可使用相对路径或 hash 路由。不能把其他参数内嵌的跳转地址当作设备码。
    code.split('#').forEach(route => {
      const queryStart = route.indexOf('?');
      const fieldsOnly = queryStart < 0 && /^[^/?#&=]+=/.test(route);
      const path = (fieldsOnly ? '' : route.split('?', 1)[0]).replace(/^[a-z][a-z0-9+.-]*:\/\/[^/]+/i, '');
      const segments = path.split('/');
      segments.forEach((part, index) => {
        if (/^(sn|serial_no)$/i.test(part) && segments[index + 1]) values.push(decodeURIComponent(segments[index + 1]));
      });
      const query = queryStart >= 0 ? route.slice(queryStart + 1) : fieldsOnly ? route : '';
      query.split('&').forEach(pair => {
        const keyEnd = pair.indexOf('=');
        if (keyEnd > 0 && /^(serial_no|sn)$/i.test(decodeURIComponent(pair.slice(0, keyEnd)))) {
          values.push(decodeURIComponent(pair.slice(keyEnd + 1).replace(/\+/g, ' ')));
        }
      });
    });
    return values.length === 1 ? values[0].trim() : '';
  } catch (_) {
    return '';
  }
}

module.exports = { buildSpecText, parseSerial };
