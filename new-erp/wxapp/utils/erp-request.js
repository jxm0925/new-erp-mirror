const erpConfig = require('../config/erp');

const ERP_TOKEN_KEY = 'erp_token';

function buildUrl(path, query) {
  const baseUrl = erpConfig.getErpApiBaseUrl();
  // 登录、业务请求和文件上传共用此入口。发布环境只放行正式 HTTPS 主机，
  // 防止误配、回环地址及带用户名的伪装域名接收令牌。
  if (!erpConfig.isDevelop() && !/^https:\/\/erp\.sdjiantan\.com\/api\/v1\/erp\//i.test(baseUrl)) {
    const message = 'ERP 服务地址配置错误，体验版和正式版必须使用正式 HTTPS 域名，不能使用本机地址。';
    wx.showModal({ title: '无法连接 ERP', content: message, showCancel: false, confirmColor: '#008b4b' });
    const error = new Error(message);
    error.errorCode = 'erp_url_invalid';
    throw error;
  }
  const normalizedPath = String(path || '').replace(/^\/+/, '');
  const entries = Object.keys(query || {})
    .filter((key) => query[key] !== undefined && query[key] !== null && query[key] !== '')
    .map((key) => `${encodeURIComponent(key)}=${encodeURIComponent(query[key])}`);
  return `${baseUrl}${normalizedPath}${entries.length ? `?${entries.join('&')}` : ''}`;
}

function normalizeError(response, fallbackMessage) {
  const body = response && response.data ? response.data : {};
  const error = new Error(body.message || fallbackMessage || '请求失败，请稍后重试。');
  error.statusCode = response ? response.statusCode : 0;
  error.errorCode = body.error_code || 'request_failed';
  error.errors = body.errors || {};
  error.details = body.details || [];
  error.response = body;
  return error;
}

function request(options) {
  const opts = options || {};
  const token = opts.authToken !== undefined ? opts.authToken : wx.getStorageSync(ERP_TOKEN_KEY);
  const headers = Object.assign({
    'Content-Type': 'application/json',
    Accept: 'application/json',
  }, opts.header || {});

  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  if (opts.loading !== false) {
    wx.showLoading({ title: opts.loadingTitle || '加载中...', mask: true });
  }

  return new Promise((resolve, reject) => {
    const timeout = opts.timeout || 15000;
    let requestTask;
    let settled = false;
    const finish = (error, result) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      if (opts.loading !== false) wx.hideLoading();
      if (error) reject(error);
      else resolve(result);
    };
    // 防止客户端不回调时一直等待，并忽略超时后到达的认证响应。
    const timer = setTimeout(() => {
      finish(new Error('请求超时，请重试'));
      if (requestTask) requestTask.abort();
    }, timeout);
    try {
      requestTask = wx.request({
        url: buildUrl(opts.path, opts.query),
        data: opts.data || {},
        method: opts.method || 'GET',
        header: headers,
        timeout,
        success(response) {
          if (settled) return;
          if (response.statusCode >= 200 && response.statusCode < 300) {
            finish(null, response.data);
            return;
          }

          if (response.statusCode === 401 && token && wx.getStorageSync(ERP_TOKEN_KEY) === token) {
            wx.removeStorageSync(ERP_TOKEN_KEY);
          }
          finish(normalizeError(response));
        },
        fail(error) {
          const message = error && error.errMsg;
          const requestError = new Error(message && /timeout/i.test(message) ? '请求超时，请重试' : (message || '网络连接失败，请检查网络后重试。'));
          requestError.errorCode = 'network_error';
          requestError.originalError = error;
          finish(requestError);
        },
      });
    } catch (error) {
      finish(error);
    }
  });
}

function createClientCommandId(prefix) {
  const randomPart = Math.random().toString(36).slice(2, 10);
  return `${prefix || 'wx'}-${Date.now()}-${randomPart}`;
}

function write(path, data, options) {
  const opts = options || {};
  return request(Object.assign({}, opts, {
    path,
    method: opts.method || 'POST',
    data: Object.assign({}, data || {}, {
      client_command_id: (data && data.client_command_id) || createClientCommandId(opts.commandPrefix),
    }),
  }));
}

module.exports = {
  ERP_TOKEN_KEY,
  request,
  write,
  createClientCommandId,
  buildUrl,
};
