const request = require('../utils/erp-request');
const { getErpApiBaseUrl } = require('../config/erp');
const base = 'production/shipment-packing';
const inflight = new Map();
const clone = value => JSON.parse(JSON.stringify(value));
const get = (path, query) => request.request({ path, query: query || {}, loading: false });
function actor() {
  const user = wx.getStorageSync('erp_user') || {};
  const id = Number(user.legacy_id || user.id || 0);
  if (!id || !wx.getStorageSync('erp_token')) throw new Error('请先登录ERP');
  return id;
}
function key(id) { return `erp_packing_pending:${encodeURIComponent(getErpApiBaseUrl())}:${actor()}:${Number(id)}`; }
function pending(id) { try { return wx.getStorageSync(key(id)) || null; } catch (_) { return null; } }
function action(id, payload) {
  let storageKey;
  try { storageKey = key(id); } catch (error) { return Promise.reject(error); }
  if (inflight.has(storageKey)) return inflight.get(storageKey);
  const actorId = actor();
  const old = wx.getStorageSync(storageKey);
  const job = old || { operation_id: Number(id), payload: Object.assign({}, clone(payload), { client_command_id: request.createClientCommandId('packing') }) };
  if (!old) wx.setStorageSync(storageKey, job);
  const sameActor = () => { if (actor() !== actorId) throw new Error('登录账号已变化，请重新打开当前发货作业'); };
  const finish = response => { sameActor(); if (Number(response.operation_id) !== Number(id)) throw new Error('返回结果与当前发货作业不一致'); wx.removeStorageSync(storageKey); return response; };
  let posting = false;
  const operation = Promise.resolve().then(async () => {
    if (old) {
      const queried = await get(`${base}/commands/result`, { client_command_id: job.payload.client_command_id });
      const result = queried.data || queried;
      if (result.status === 'SUCCEEDED') return finish(result.response);
      if (result.status !== 'NOT_FOUND') throw new Error('原操作正在处理，请稍后核对结果');
    }
    sameActor(); posting = true;
    const response = await request.request({ path: `${base}/operations/${Number(id)}/actions`, method: 'POST', data: clone(job.payload), loading: false });
    return finish(response.data || response);
  }).catch(error => {
    // A business rejection rolls back the entire packing command. Network and permission
    // errors cannot prove the previous attempt failed, so the exact request remains frozen.
    if (posting && error.statusCode === 422) wx.removeStorageSync(storageKey);
    error.pendingCommand = Boolean(wx.getStorageSync(storageKey));
    throw error;
  }).finally(() => inflight.delete(storageKey));
  inflight.set(storageKey, operation);
  return operation;
}
module.exports = {
  pending, action,
  workstations: query => get(`${base}/workstations`, Object.assign({ per_page: 10 }, query)),
  workstationDetail: (station, id, query) => get(`${base}/workstations/${station}/${Number(id)}`, query),
  workstationPeople: query => {
    const params = Object.assign({ per_page: 10 }, query);
    // erp-request 的普通值编码会把数组转成逗号串，Laravel 数组字段须用索引键。
    ['shipment_line_ids', 'package_ids'].forEach(key => {
      if (Array.isArray(params[key])) {
        params[key].forEach((id, index) => { params[`${key}[${index}]`] = id; });
        delete params[key];
      }
    });
    return get(`${base}/workstation-people`, params);
  },
  startPickTask: (id, payload) => request.write(`${base}/pick-tasks/${Number(id)}/start`, payload, { loading: false, commandPrefix: 'pick' }),
  pausePickTask: (id, payload) => request.write(`${base}/pick-tasks/${Number(id)}/pause`, payload, { loading: false, commandPrefix: 'pick' }),
  pickTaskCollaborators: (id, payload) => request.write(`${base}/pick-tasks/${Number(id)}/collaborators`, payload, { loading: false, commandPrefix: 'pick' }),
  pickAndStage: payload => request.write(`${base}/pick-and-stage`, payload, { loading: false, commandPrefix: 'pick' }),
  startWorkstationPacking: (id, payload) => request.write(`${base}/shipments/${Number(id)}/start-packing`, payload, { loading: false, commandPrefix: 'pack' }),
  startWorkstationLoading: (id, payload) => request.write(`${base}/shipments/${Number(id)}/start-loading`, payload, { loading: false, commandPrefix: 'loading' }),
  pauseWorkstationLoading: (id, payload) => request.write(`${base}/shipments/${Number(id)}/pause-loading`, payload, { loading: false, commandPrefix: 'loading' }),
  dispatchWorkstation: (id, payload) => request.write(`${base}/shipments/${Number(id)}/dispatch`, payload, { loading: false, commandPrefix: 'dispatch' }),
  loadingCollaborators: (id, payload) => request.write(`${base}/shipments/${Number(id)}/loading-collaborators`, payload, { loading: false, commandPrefix: 'loading' }),
  replacementSerials: (id, lineId, query) => get(`sales/shipments/${Number(id)}/serials/${Number(lineId)}/replacement-serials`, Object.assign({ per_page: 10 }, query)),
  replaceSerial: (id, lineId, payload) => request.write(`sales/shipments/${Number(id)}/serials/${Number(lineId)}/replace`, payload, { loading: false, commandPrefix: 'replace' }),
  operations: query => get(`${base}/operations`, query),
  operation: id => get(`${base}/operations/${Number(id)}`),
  actualMaterialCandidates: (id, query) => get(`${base}/operations/${Number(id)}/actual-materials/candidates`, Object.assign({ per_page: 10 }, query)),
  recordActualMaterial: (id, payload) => request.request({ path: `${base}/operations/${Number(id)}/actual-materials`, method: 'POST', data: payload, loading: false }),
  revokeActualMaterial: (id, materialId) => request.request({ path: `${base}/operations/${Number(id)}/actual-materials/${Number(materialId)}`, method: 'DELETE', loading: false }),
  people: (id, query) => get(`${base}/operations/${Number(id)}/people`, query),
  materials: (id, query) => get(`${base}/operations/${Number(id)}/material-sources`, query),
  identities: (id, query) => get(`${base}/operations/${Number(id)}/material-identities`, query),
  reworkOperations: (id, lineId, query) => get(`sales/shipments/${Number(id)}/serials/${Number(lineId)}/rework-operations`, query),
  // 检验不合格返修完成后先回成品位，再到待发区重新执行当前路线。
  repairReturn: (id, lineId, payload) => request.write(`sales/shipments/${Number(id)}/serials/${Number(lineId)}/repair-return`, payload, { loading: false, commandPrefix: 'repair' }),
};
