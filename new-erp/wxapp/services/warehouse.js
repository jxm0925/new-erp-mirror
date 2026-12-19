const request = require('../utils/erp-request');
const { getErpApiBaseUrl } = require('../config/erp');

const inflight = new Map();
const CREATE_TRANSFER = 'inventory_transfer.create';
const POST_TRANSFER = 'inventory_transfer.post';
const DISPOSE_RETURN = 'material_return.dispose';
const clone = value => JSON.parse(JSON.stringify(value));
const get = (path, query) => request.request({ path, query: query || {}, loading: false });
function locators(query) {
  const params = Object.assign({}, query); const purposes = params.location_purposes; delete params.location_purposes;
  (purposes || []).forEach((purpose, index) => { params['location_purposes[' + index + ']'] = purpose; });
  return get('inventory/warehouse-workspace/locators', params);
}

function actor() {
  const user = wx.getStorageSync('erp_user') || {};
  const id = Number(user.legacy_id || user.id || 0);
  if (!id || !wx.getStorageSync('erp_token')) throw new Error('请先登录ERP');
  return id;
}
function key(action, id) { return `erp_warehouse_pending:${encodeURIComponent(getErpApiBaseUrl())}:${actor()}:${action}:${id}`; }
function pending(action, id) {
  try {
    if (action === CREATE_TRANSFER) return pendingJobs(action).find(job => Number(job.aggregate_id) === Number(id)) || null;
    return wx.getStorageSync(key(action, id)) || null;
  } catch (_) { return null; }
}
function pendingJobs(action) {
  const prefix = `erp_warehouse_pending:${encodeURIComponent(getErpApiBaseUrl())}:${actor()}:${action}:`;
  return (wx.getStorageInfoSync().keys || []).filter(name => name.startsWith(prefix)).map(name => wx.getStorageSync(name)).filter(Boolean);
}

function pendingTransfer(sourceId, jobs = pendingJobs(CREATE_TRANSFER).concat(pendingJobs(POST_TRANSFER))) {
  return jobs.find(job => {
    if (job.action === CREATE_TRANSFER) return Number(job.aggregate_id) === Number(sourceId);
    // 旧版调出记录只存单据 ID，不知道来源仓时需先核对，不能把单据 ID 当仓库 ID。
    return job.action === POST_TRANSFER && (!job.sourceWarehouseId || Number(job.sourceWarehouseId) === Number(sourceId));
  });
}

function transferKey(job) {
  const base = key(job.action, job.aggregate_id);
  // 旧草稿没有 intent，恢复时仍取原键。新草稿按创建命令和按钮意图隔离，调出则按已生成的单据 ID 隔离。
  return job.action === CREATE_TRANSFER && job.intent ? `${base}:${job.intent}:${job.client_command_id}` : base;
}

async function recoverCommand(job, confirmRetry = () => false) {
  const storageKey = transferKey(job);
  const old = wx.getStorageSync(storageKey);
  if (!old || !old.client_command_id || old.client_command_id !== job.client_command_id) {
    throw new Error('待核对操作已变化，请刷新后重试');
  }
  return execute(storageKey, old, true, confirmRetry);
}

async function submit(action, id, payload, options = {}) {
  let storageKey = key(action, id);
  const old = wx.getStorageSync(storageKey);
  const transfer = action === CREATE_TRANSFER || action === POST_TRANSFER;
  if (action === DISPOSE_RETURN && (old || inflight.has(storageKey))) {
    throw Object.assign(new Error('退料处置结果待核对，请先核对上次操作'), { pendingCommand: true });
  }
  const sourceId = action === CREATE_TRANSFER ? Number(id) : Number(options.sourceWarehouseId);
  // 新建绝不复用同仓旧请求或正在发送的 Promise，否则后续的调出会误用旧草稿 ID。
  if (transfer && (!sourceId || old || inflight.has(storageKey) || pendingTransfer(sourceId))) {
    throw Object.assign(new Error('该仓库有调拨操作待核对，请先核对原操作结果'), { pendingCommand: true });
  }
  const job = old || { action, aggregate_id: Number(id), client_command_id: request.createClientCommandId('warehouse'), payload: clone(payload || {}) };
  if (action === CREATE_TRANSFER) {
    job.intent = options.post ? 'post' : 'draft';
    storageKey = transferKey(job);
  }
  if (action === POST_TRANSFER) job.sourceWarehouseId = sourceId;
  if (transfer) job.description = options.description || '';
  // Persist the immutable request before sending. A changed form never replaces an unknown
  // request, and different accounts or API environments cannot consume each other's records.
  if (!old) wx.setStorageSync(storageKey, job);
  return execute(storageKey, job, !!old);
}

function execute(storageKey, job, old, confirmRetry) {
  if (inflight.has(storageKey)) return inflight.get(storageKey);
  const actorId = actor();
  const base = getErpApiBaseUrl();
  const token = wx.getStorageSync('erp_token');
  let posting = false;
  const sameActor = () => {
    if (actor() !== actorId || token !== wx.getStorageSync('erp_token') || base !== getErpApiBaseUrl()) {
      throw new Error('登录账号或环境已变化，请重新打开当前单据');
    }
  };
  const finish = response => {
    sameActor();
    if (response.action !== job.action || Number(response.aggregate_id) !== Number(job.aggregate_id)) throw new Error('返回结果与当前操作不一致，请重新核对');
    wx.removeStorageSync(storageKey);
    return response.result;
  };
  const operation = Promise.resolve().then(async () => {
    if (old) {
      sameActor();
      const queried = await get('inventory/warehouse-commands/result', { client_command_id: job.client_command_id });
      sameActor();
      const state = queried.data || queried;
      if (state.status === 'SUCCEEDED') return finish(state.response);
      if (state.status === 'FAILED') {
        sameActor(); wx.removeStorageSync(storageKey);
        const failure = new Error(state.response.message || '原操作未成功，请调整后重新提交');
        failure.errorCode = state.response.error_code; failure.statusCode = state.response.status;
        failure.details = state.response.details || {}; failure.errors = failure.details.errors || {};
        throw failure;
      }
      if (state.status !== 'NOT_FOUND') throw new Error('操作正在处理，请稍后核对结果');
      if (job.action === DISPOSE_RETURN) {
        // 旧版缓存可能包含自动勾选的全页解冻。查询不到时必须重新逐行确认。
        // 若原请求延迟完成，服务端在行锁内用退料单版本防止第二次处置。
        wx.removeStorageSync(storageKey);
        throw new Error('尚未查到原处置结果，未重发。请刷新核对退料明细后重新选择。');
      }
      if (confirmRetry && !await confirmRetry()) throw new Error('尚未查到原操作结果，已保留待核对记录');
    }
    sameActor(); posting = true;
    const { action, aggregate_id, client_command_id, payload } = job;
    const data = { action, aggregate_id, client_command_id, payload: clone(payload) };
    const response = await request.request({ path: 'inventory/warehouse-commands', method: 'POST', data, loading: false });
    return finish(response.data || response);
  }).catch(error => {
    error.errors = Object.assign({}, error.errors || {}, (error.details || {}).errors || {});
    // A failed status query cannot prove that the original write failed. Retain the job.
    // A first, definite business rejection has no ambiguous earlier attempt to recover.
    if (!old && posting && [422, 409].includes(error.statusCode)
        && !['idempotency_hash_conflict', 'command_processing'].includes(error.errorCode)) wx.removeStorageSync(storageKey);
    error.pendingCommand = !!wx.getStorageSync(storageKey);
    throw error;
  }).finally(() => inflight.delete(storageKey));
  inflight.set(storageKey, operation);
  return operation;
}

module.exports = {
  get, submit, pending, pendingJobs, pendingTransfer, recoverCommand,
  resolveScan: code => get('inventory/scan/resolve', { code: String(code || '').trim() }),
  summary: () => get('inventory/warehouse-workspace/summary'),
  queue: query => get('inventory/warehouse-workspace', query),
  locators,
  document: (kind, id, query) => get(`inventory/warehouse-workspace/documents/${kind}/${id}`, query),
  balances: query => get('inventory/balances', query),
  transit: query => get('inventory/transit', query),
  transfers: query => get('inventory/transfers', query),
  transfer: id => get(`inventory/transfers/${Number(id)}`),
  transferBalances: query => get('inventory/transfers/balances', query),
  physicalTransfers: query => get('inventory/material-physical-transfers', query),
  itemBatches: (itemId, query) => get(`inventory/balances/items/${Number(itemId)}/batches`, query),
  balanceSerials: (balanceId, query) => get(`inventory/balances/${Number(balanceId)}/serials`, query),
  itemPhysicals: (itemId, query) => get(`inventory/balances/items/${Number(itemId)}/physicals`, query),
  pendingDeliveries: query => get('production/material-deliveries/pending', query),
  deliveries: query => get('production/material-deliveries', query),
  deliverySelectionPreview: (workOrderId, operationId, data) => request.request({ path: `production/work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/delivery-preview`, method: 'POST', data, loading: false }),
  deliveryPurchasePreview: (workOrderId, operationId, data) => request.request({ path: `production/work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/shortage-purchase-preview`, method: 'POST', data, loading: false }),
  createDeliveryPurchaseRequest: (workOrderId, operationId, data) => request.request({ path: `production/work-orders/${Number(workOrderId)}/operations/${Number(operationId)}/shortage-purchase-requests`, method: 'POST', data, loading: false }),
  stocktakes: query => get('inventory/stocktakes', query),
  stocktake: (id, query) => get(`inventory/stocktakes/${Number(id)}`, query),
  stocktakeLocationPreview: query => get('inventory/stocktakes/location-preview', query),
  stocktakeItems: (id, query) => get(`inventory/stocktakes/${Number(id)}/items`, query),
  stocktakeEntries: (id, lineId, query) => get(`inventory/stocktakes/${Number(id)}/lines/${Number(lineId)}/entries`, query),
  stocktakeSourceEntries: (id, query) => get(`inventory/stocktakes/${Number(id)}/source-entries`, query),
};
