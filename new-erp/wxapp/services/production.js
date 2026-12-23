// 车间报工（第 2 阶段）：生产任务列表、按台报工、协同人、拍照、工单只读。
const request = require('../utils/erp-request');
const base = 'production';
const get = (path, query) => request.request({ path: `${base}/${path}`, query: query || {}, loading: false });

async function uploadDrawing(token, path, file, name, formData) {
  let filePath = file.path;
  // 微信聊天文件的临时路径可能没有原扩展名，服务端按 multipart 文件名判断格式。
  // 只在扩展名不符时逐份复制，上传结束即清理，避免同时占用多份大文件空间。
  const suffix = file.name.slice(file.name.lastIndexOf('.')).toLowerCase();
  let copy;
  try {
    if (!filePath.toLowerCase().endsWith(suffix)) {
      copy = `${wx.env.USER_DATA_PATH}/${request.createClientCommandId('drawing')}${suffix}`;
      await new Promise((resolve, reject) => wx.getFileSystemManager().copyFile({
        srcPath: filePath, destPath: copy, success: resolve,
        fail: () => reject(new Error('无法读取图纸，请检查手机剩余空间并重新选择文件。')),
      }));
      filePath = copy;
    }
    if (wx.getStorageSync(request.ERP_TOKEN_KEY) !== token) throw new Error('登录状态已变化，请重新核对工单。');
    return await new Promise((resolve, reject) => wx.uploadFile({
      url: request.buildUrl(`${base}/${path}`), filePath, name, formData,
      header: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      timeout: 120000,
      success(response) {
        const status = response.statusCode;
        let body;
        try { body = typeof response.data === 'string' ? JSON.parse(response.data) : response.data; } catch (_) { body = null; }
        if (status >= 200 && status < 300 && body && body.data) return resolve(body);
        if (status === 401 && wx.getStorageSync(request.ERP_TOKEN_KEY) === token) wx.removeStorageSync(request.ERP_TOKEN_KEY);
        const error = new Error((body && body.message) || (status === 413 ? '图纸超出服务器上传限制。' : '图纸上传未得到有效响应。'));
        error.errorCode = body && (body.error_code || (body.errors && 'validation_error'));
        error.errors = body && body.errors;
        error.uncertain = !(status >= 400 && status < 500);
        reject(error);
      },
      fail() {
        const error = new Error('网络连接中断，未能确认图纸上传结果。');
        error.uncertain = true;
        reject(error);
      },
    }));
  } finally {
    if (copy) wx.getFileSystemManager().unlink({ filePath: copy, fail() {} });
  }
}

async function createSemiOrder(taskId, payload, files) {
  const token = wx.getStorageSync(request.ERP_TOKEN_KEY);
  if (!token) throw new Error('登录已失效，请重新登录 ERP。');
  if (!files || !files.length || files.length > 10) throw new Error('请上传 1 至 10 份加工/焊接图纸。');
  const result = await uploadDrawing(token, `tasks/${Number(taskId)}/actions`, files[0], 'drawing_file', {
    action: 'semi_order', lane: 'normal', component_item_id: String(payload.component_item_id),
    material_id: String(payload.material_id),
    qty: String(payload.qty), remark: payload.remark || '',
  });
  if (files.length === 1) return result;

  // 任务接口只返回开单消息和刷新后的任务。并发开单时绝不能按列表最后一条猜测子单。
  const children = (result.data.work_order && result.data.work_order.child_work_orders) || [];
  const child = Array.isArray(children) && children.find(row => row.work_order_no && String(result.message).startsWith(`半成品工单 ${row.work_order_no}（`));
  const childId = Number(result.child_id || (child && child.id));
  // 首份成功即已开单。后续请求独立提交，失败要返回已开单结果，不能按整单失败重试。
  for (let i = 1; i < files.length; i++) {
    try {
      if (!childId) throw new Error('无法确认子工单编号。');
      await uploadDrawing(token, `work-orders/${childId}/drawings`, files[i], 'file', {
        drawing_name: files[i].name.replace(/\.[^.]+$/, '').slice(0, 200),
      });
    } catch (error) {
      result.pendingDrawings = files.slice(i).map(file => file.name);
      result.uploadError = error;
      break;
    }
  }
  return result;
}

function uploadPhoto(filePath, media = false) {
  const token = wx.getStorageSync(request.ERP_TOKEN_KEY);
  return new Promise((resolve, reject) => {
    wx.uploadFile({
      url: request.buildUrl(`${base}/tasks/${media ? "media" : "photos"}`),
      filePath,
      name: 'file',
      header: Object.assign({ Accept: 'application/json' }, token ? { Authorization: `Bearer ${token}` } : {}),
      success(response) {
        let body = {};
        try { body = typeof response.data === 'string' ? JSON.parse(response.data) : (response.data || {}); } catch (_) { body = {}; }
        if (response.statusCode >= 200 && response.statusCode < 300 && body.data && body.data.url) resolve(media ? body.data : body.data.url);
        else reject(new Error(body.message || '影像上传失败，请重试'));
      },
      fail(error) { reject(new Error(error.errMsg || '网络连接失败，影像没传上去')); },
    });
  });
}

module.exports = {
  tasks: query => get('tasks', query),
  task: (id, lane) => get(`tasks/${Number(id)}`, lane ? { lane } : undefined),
  actualMaterialCandidates: (id, query) => get(`tasks/${Number(id)}/actual-materials/candidates`, query),
  recordActualMaterial: (id, payload) => request.write(`${base}/tasks/${Number(id)}/actual-materials`, payload, { loading: false, commandPrefix: 'actual' }),
  revokeActualMaterial: (id, issueId) => request.request({ path: `${base}/tasks/${Number(id)}/actual-materials/${Number(issueId)}`, method: 'DELETE', loading: false }),
  orderProgress: query => get('order-progress', query),
  orderProgressDetail: (id, scope) => get(`order-progress/${Number(id)}`, scope ? { scope } : undefined),
  // 待我审核：报废申请、不良处置（工单生产负责人）
  reviews: query => get('reviews', query),
  reviewScrap: (id, payload) => request.write(`${base}/scrap-reports/${Number(id)}/review`, payload, { loading: true, commandPrefix: 'review' }),
  reviewPlan: (id, payload) => request.write(`${base}/material-returns/${Number(id)}/plan-review`, payload, { loading: true, commandPrefix: 'review' }),
  board: query => get('board', query),
  serialLookup: query => get('serials/lookup', query),
  action: (id, payload) => request.write(`${base}/tasks/${Number(id)}/actions`, payload, { loading: false, commandPrefix: 'task' }),
  createSemiOrder,
  people: (id, query) => get(`tasks/${Number(id)}/people`, query),
  workOrder: id => get(`work-orders/${Number(id)}`),
  receivableUnits: (workOrderId, operationId, query) => get(`work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/serial-options`, Object.assign({}, query, { scope: 'units' })),
  dispositions: query => get('cancellation-dispositions', query),
  decideDisposition: (id, payload) => request.write(`${base}/cancellation-dispositions/${Number(id)}/decision`, payload, { loading: true, commandPrefix: 'disposition' }),
  dispositionLabor: id => get(`cancellation-dispositions/${Number(id)}/labor`),
  dispositionLaborAction: (id, action, payload) => request.write(`${base}/cancellation-dispositions/${Number(id)}/labor/${action}`, payload || {}, { loading: true, commandPrefix: 'disposition-labor' }),
  receiveMaterials: (workOrderId, operationId, payload) => request.write(`${base}/work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/material-receipts`, payload || {}, { loading: true, commandPrefix: 'issue' }),
  returnOptions: (workOrderId, operationId, query) => get(`work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/return-options`, query),
  createReturn: (workOrderId, operationId, payload) => request.write(`${base}/work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/material-returns`, payload, { loading: true, commandPrefix: 'return' }),
  // 工序内开料：读需求和批次、选原料、算方案、领料、登记产出与余料
  cutting: (workOrderId, query) => get(`work-orders/${Number(workOrderId)}/cutting`, query),
  cuttingSources: (workOrderId, query) => get(`work-orders/${Number(workOrderId)}/cutting/sources`, query),
  cuttingRecommend: (workOrderId, payload) => request.request({ path: `${base}/work-orders/${Number(workOrderId)}/cutting/recommend`, method: 'POST', data: payload, loading: false }),
  cuttingPreview: (workOrderId, payload) => request.request({ path: `${base}/work-orders/${Number(workOrderId)}/cutting/preview`, method: 'POST', data: payload, loading: true, loadingTitle: '计算中...' }),
  cuttingIssue: (workOrderId, payload) => request.write(`${base}/work-orders/${Number(workOrderId)}/cutting/issue`, payload, { loading: true, commandPrefix: 'cut' }),
  cuttingSettle: (batchId, payload) => request.write(`${base}/cutting-batches/${Number(batchId)}/settle`, payload, { loading: true, commandPrefix: 'cut' }),
  // 集中开料（不属于工单）：待切清单、领板、登记余料
  sharedCuttingDemand: query => get('cutting-sessions/demand', query),
  sharedCuttings: query => get('cutting-sessions', query),
  sharedCutting: id => get(`cutting-sessions/${Number(id)}`),
  sharedCuttingSources: query => get('cutting-sessions/sources', query),
  sharedCuttingIssue: payload => request.write(`${base}/cutting-sessions`, payload, { loading: true, commandPrefix: 'cut' }),
  sharedCuttingSettle: (id, payload) => request.write(`${base}/cutting-sessions/${Number(id)}/settle`, payload, { loading: true, commandPrefix: 'cut' }),
  // 自由开料走逐笔实耗、整批入库，旧 BOM 批次仍使用原有详情和动作。
  cuttingRunBoms: query => get('cutting-runs/boms', query),
  cuttingRunOutputItems: query => get('cutting-runs/output-items', query),
  cuttingRunMaterialCategories: query => get('cutting-runs/material-categories', query),
  cuttingRunMaterialCandidates: query => get('cutting-runs/material-candidates', query),
  cuttingRunInput: (id, payload) => request.write(`${base}/cutting-runs/${Number(id)}/inputs`, payload, { loading: false, commandPrefix: 'cut-input' }),
  revokeCuttingRunInput: (id, inputId) => request.request({ path: `${base}/cutting-runs/${Number(id)}/inputs/${Number(inputId)}`, method: 'DELETE', loading: false }),
  cuttingRuns: query => get('cutting-runs', query),
  cuttingRun: id => get(`cutting-runs/${Number(id)}`),
  cuttingRunStart: payload => request.write(`${base}/cutting-runs`, payload, { loading: true, commandPrefix: 'run' }),
  cuttingRunAction: (id, payload) => request.write(`${base}/cutting-runs/${Number(id)}/actions`, payload, { loading: true, commandPrefix: 'run' }),
  deliveryAction: (id, action, payload) => request.write(`${base}/material-deliveries/${Number(id)}/${action}`, payload || {}, { loading: true, commandPrefix: 'delivery' }),
  uploadPhoto,
  uploadMedia: filePath => uploadPhoto(filePath, true),
};
