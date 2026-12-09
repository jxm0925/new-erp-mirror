const erpRequest = require('../utils/erp-request');

function login(username, password) {
  return erpRequest.request({
    path: 'auth/login',
    method: 'POST',
    data: { username, password },
    authToken: '',
    loading: false,
  });
}

function sso(ticket) {
  return erpRequest.request({
    path: 'auth/sso',
    method: 'POST',
    data: { ticket },
    authToken: '',
    loading: false,
  });
}

function saveSessionValues(values) {
  const previous = Object.keys(values).map(key => [key, wx.getStorageSync(key)]);
  try {
    Object.keys(values).forEach(key => wx.setStorageSync(key, values[key]));
  } catch (error) {
    // 只回滚本次登录所属系统的键，不清另一系统或幂等命令记录。
    previous.forEach(([key, value]) => {
      if (value === '') wx.removeStorageSync(key);
      else wx.setStorageSync(key, value);
    });
    throw error;
  }
}

function persistSession(result) {
  if (!result || !result.token || !result.user || !result.user.legacy_id) {
    throw new Error('新 ERP 未返回有效登录信息，请重试');
  }
  saveSessionValues({
    [erpRequest.ERP_TOKEN_KEY]: result.token,
    erp_user: result.user,
    erp_permissions: result.permissions || [],
  });
  return result;
}

function persistLegacySession(result) {
  const data = result && result.data;
  if (!data || !data.token || !data.staff_info || !data.staff_info.user_id) {
    throw new Error('旧 ERP 未返回有效登录信息，请重试');
  }
  saveSessionValues({ token: data.token, userInfo: Object.assign({}, data.staff_info, { is_login: 1 }) });
}

function me(options) {
  return erpRequest.request({ path: 'auth/me', loading: !(options && options.silent) });
}

function clearSession() {
  wx.removeStorageSync(erpRequest.ERP_TOKEN_KEY);
  wx.removeStorageSync('erp_user');
  wx.removeStorageSync('erp_permissions');
}

function logout() {
  const token = wx.getStorageSync(erpRequest.ERP_TOKEN_KEY);
  // 先清本地新 ERP 会话；延迟的注销响应不能抹掉随后登录的新账号。
  clearSession();
  return token
    ? erpRequest.request({ path: 'auth/logout', method: 'POST', authToken: token, loading: false })
      .catch(() => null)
    : Promise.resolve();
}

function logoutAll() {
  // 旧 ERP 仅清理本机凭证，不依赖旧服务可用，也不清待恢复的业务命令。
  wx.removeStorageSync('token');
  wx.removeStorageSync('userInfo');
  return logout();
}

module.exports = { login, sso, persistSession, persistLegacySession, clearSession, me, logout, logoutAll };
