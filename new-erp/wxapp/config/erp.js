const DEVELOPMENT_URL = 'http://localhost:8011/api/v1/erp/';
const PRODUCTION_URL = 'https://erp.sdjiantan.com/api/v1/erp/';

function isDevelop() {
  try {
    return wx.getAccountInfoSync().miniProgram.envVersion === 'develop';
  } catch (_) {
    // 无法识别运行环境时也不能把登录凭据发送到调试地址。
    return false;
  }
}

function getErpApiBaseUrl() {
  if (!isDevelop()) return PRODUCTION_URL;
  const baseUrl = String(wx.getStorageSync('erp_api_base_url') || '').trim() || DEVELOPMENT_URL;
  return baseUrl.endsWith('/') ? baseUrl : `${baseUrl}/`;
}

module.exports = {
  get DEFAULT_ERP_API_BASE_URL() { return isDevelop() ? DEVELOPMENT_URL : PRODUCTION_URL; },
  isDevelop,
  getErpApiBaseUrl,
};
