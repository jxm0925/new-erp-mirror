const { getErpApiBaseUrl } = require('../../config/erp');

function fileUrl(value) {
  const url = String(value || '').trim();
  if (!url || /^(?:data|javascript|file):/i.test(url)) return '';
  const origin = (getErpApiBaseUrl().match(/^https?:\/\/[^/]+/i) || [])[0] || '';
  if (/^https?:\/\//i.test(url)) {
    return url.replace(/^https?:\/\/(?:localhost|127\.0\.0\.1|0\.0\.0\.0)(?::\d+)?(?=\/(?:storage|uploads)\/)/i, origin);
  }
  if (url.startsWith('//')) return 'https:' + url;
  return origin + '/' + url.replace(/^\/+/, '');
}

const badges = { customer_confirmed: '客户过审', work_order_upload: '工单上传', order_upload: '订单上传' };

function sourceTag(file) {
  const source = String(file.source || '').trim();
  let kind = file.source_kind;
  // 旧接口的工单来源也可能包含客户确认。只认明确的确认段，避免把“客户图纸”或“待客户确认”当成定稿。
  if (!kind) {
    kind = Object.keys(badges).find(key => badges[key] === file.source_badge);
    if (!kind) {
      if (/(^|·)\s*客户(确认|过审)\s*(·|$)/.test(source)) kind = 'customer_confirmed';
      else if (/^(关联|本)?工单(\s|·|$)/.test(source)) kind = 'work_order_upload';
      else if (/^(?:(?:SO|JT)\d+|订单)|订单资料/.test(source)) kind = 'order_upload';
    }
  }
  if (!Object.prototype.hasOwnProperty.call(badges, kind)) return { source_kind: 'unknown', source_badge: '技术资料' };
  return { source_kind: kind, source_badge: file.source_badge || badges[kind] };
}

// 旧接口将产品外观图标为 image-<摘要>。列表、角标和首图入口必须按同一份清单显示。
function referenceFiles(reference) {
  const files = [];
  const seen = new Set();
  for (const file of (reference && Array.isArray(reference.files) ? reference.files : [])) {
    if (!file || (!file.source_kind && /^image-/.test(file.id))) continue;
    const url = fileUrl(file.url);
    if (!url || seen.has(url)) continue;
    seen.add(url);
    files.push(Object.assign({}, file, { url }));
  }
  return files;
}

function prepareFiles(reference) {
  const origin = (getErpApiBaseUrl().match(/^https?:\/\/[^/]+/i) || [])[0] || '';
  return referenceFiles(reference).map((file, index) => {
    const url = file.url;
    const extension = ((String(file.original_name || file.name || '').match(/\.([a-z0-9]+)$/i) || String(url).split(/[?#]/)[0].match(/\.([a-z0-9]+)$/i) || [])[1] || '').toLowerCase();
    const isImage = /^image\//i.test(file.mime_type || '') || /^(png|jpe?g|webp|gif|bmp)$/.test(extension);
    const canOpen = /^(pdf|doc|docx|xls|xlsx|ppt|pptx)$/.test(extension);
    const authenticated = url.startsWith(origin + '/api/');
    return Object.assign({}, file, sourceTag(file), {
      key: file.id || 'file-' + index, extension, isImage, canOpen, authenticated,
      previewUrl: isImage && !authenticated ? url : '',
      name: file.original_name || file.name || '生产资料',
      action: isImage ? '点图放大' : (canOpen ? '打开文档' : '复制链接'),
    });
  });
}

function download(file) {
  const origin = (getErpApiBaseUrl().match(/^https?:\/\/[^/]+/i) || [])[0];
  const token = wx.getStorageSync('erp_token');
  const header = token && file.url.startsWith(origin + '/') ? { Authorization: 'Bearer ' + token } : {};
  return new Promise((resolve, reject) => wx.downloadFile({ url: file.url, header, timeout: 30000,
    success: response => response.statusCode === 200 && response.tempFilePath ? resolve(response.tempFilePath) : reject(new Error('资料下载失败')),
    fail: reject }));
}

// 快捷入口与资料列表走同一套鉴权、格式判断与预览逻辑，预览期间不刷新计时和选台。
async function openReferenceFile(file, { activity, current, files, cacheImage }) {
  if (!file || !current()) return;
  if (!file.isImage && !file.canOpen) {
    wx.setClipboardData({ data: file.url });
    return;
  }
  let path = file.previewUrl;
  if (!path) {
    wx.showLoading({ title: '正在打开资料…', mask: true });
    path = await download(file).catch(() => null);
    wx.hideLoading();
    if (!current()) return;
    if (!path) {
      wx.showToast({ title: '资料下载失败，请检查权限或网络', icon: 'none' });
      return;
    }
    if (file.isImage && cacheImage) cacheImage(path);
  }

  activity(true);
  const complete = () => setTimeout(() => activity(false), 500);
  if (file.isImage) {
    // 预览 API 不能带鉴权头，滑图只提供已下载的临时路径或公开直链。
    const urls = files.filter(row => row.isImage).map(row => row.key === file.key ? path : row.previewUrl).filter(Boolean);
    wx.previewImage({ current: path, urls, complete,
      fail: () => wx.showToast({ title: '图片打开失败，请刷新重试', icon: 'none' }) });
  } else {
    wx.openDocument({ filePath: path, fileType: file.extension, showMenu: true, complete,
      fail: () => wx.showToast({ title: '该文件无法打开，可长按复制链接', icon: 'none' }) });
  }
}

function previewProductImage(url, page) {
  if (!url) return;
  page.mediaActive = true;
  wx.previewImage({
    current: url,
    urls: [url],
    fail: () => wx.showToast({ title: '产品图打开失败，请刷新重试', icon: 'none' }),
    complete: () => setTimeout(() => { page.mediaActive = false; }, 500),
  });
}

module.exports = { fileUrl, referenceFiles, prepareFiles, download, openReferenceFile, previewProductImage };
