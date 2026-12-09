// 平台无关的命令内核；PC 与小程序只注入身份和存储适配，不复制恢复规则。
const clone = value => JSON.parse(JSON.stringify(value));

function apiEnvHash(value) {
  let hash = 2166136261;
  for (let i = 0; i < value.length; i++) hash = Math.imul(hash ^ value.charCodeAt(i), 16777619);
  return (hash >>> 0).toString(16);
}

function definitiveRejection(error) {
  const status = Number(error.statusCode || (error.response && error.response.status) || 0);
  const code = error.errorCode || (error.response && error.response.data && error.response.data.error_code);
  return [400, 404, 409, 422].includes(status)
    && !['command_processing', 'command_recovery_required', 'idempotency_hash_conflict'].includes(code);
}

function commandFailure(response) {
  const failure = response || {};
  return Object.assign(new Error(failure.message || '原操作未成功，请调整后重新提交'), {
    userMessage: failure.message, errorCode: failure.error_code, statusCode: failure.status,
    response: { status: failure.status, data: failure.details || {} },
    details: failure.details || {}, errors: (failure.details || {}).errors || {},
  });
}

function createCommandStore({ prefix, storage, getContext, legacyPrefix, legacyScoped = true }) {
  const inflight = new Map();
  const scopedPrefix = context => `${prefix}:v2:${apiEnvHash(context.apiEnv)}:${context.actorLegacyId}:`;
  const location = bizKey => {
    const context = getContext();
    return { context, key: scopedPrefix(context) + bizKey,
      legacyKey: legacyPrefix ? legacyPrefix(context) + bizKey : null };
  };
  const readKey = key => {
    const raw = key && storage.getItem(key);
    if (!raw) return null;
    let job;
    try { job = JSON.parse(raw); } catch (_) { /* 保留损坏记录，禁止生成第二条命令。 */ }
    if (!job || !job.payload || !job.payload.client_command_id) throw new Error('上次操作记录无法读取，请联系管理员核对结果。');
    return job;
  };
  const readAt = entry => readKey(entry.key) || readKey(entry.legacyKey);
  const sameContext = context => {
    const current = getContext();
    return current.actorLegacyId === context.actorLegacyId && current.apiEnv === context.apiEnv
      && current.token === context.token;
  };
  const ensureContext = context => {
    if (!sameContext(context)) throw new Error('登录账号或环境已变化，请重新打开当前单据');
  };

  return {
    key(bizKey) { return location(bizKey).key; },
    read(bizKey) { return readAt(location(bizKey)); },
    list(bizPrefix) {
      const context = getContext();
      const prefixes = [scopedPrefix(context), legacyPrefix && legacyPrefix(context)].filter(Boolean);
      const bizKeys = new Set();
      storage.keys().forEach(key => prefixes.forEach(start => {
        if (key.startsWith(start + bizPrefix)) bizKeys.add(key.slice(start.length));
      }));
      return Array.from(bizKeys).map(bizKey => this.read(bizKey)).filter(Boolean);
    },
    execute(bizKey, prepare, { send, queryResult, recoverResponse = response => response }) {
      const entry = location(bizKey);
      const { key, context, legacyKey } = entry;
      if (inflight.has(key)) return inflight.get(key);
      let posting = false;
      let unknown = true;
      const operation = Promise.resolve().then(async () => {
        if (!Number.isSafeInteger(context.actorLegacyId) || context.actorLegacyId <= 0 || !context.token) throw new Error('请先登录 ERP');
        const previous = readAt(entry);
        if (previous && !readKey(key) && !legacyScoped) {
          throw new Error('旧版待确认操作缺少环境标识，请先在原环境核对结果，不能自动重新提交。');
        }
        const job = previous || clone(prepare());
        unknown = Boolean(previous);
        // 先保存原始参数再发请求；有环境身份的旧记录原样迁入，不能换命令号。
        storage.setItem(key, JSON.stringify(job));
        if (legacyKey && previous) storage.removeItem(legacyKey);
        const finish = response => {
          ensureContext(context);
          storage.removeItem(key);
          return response;
        };
        if (previous && queryResult) {
          ensureContext(context);
          const state = await queryResult(job.payload.client_command_id);
          ensureContext(context);
          if (state.status === 'SUCCEEDED') return finish(recoverResponse(state.response, job));
          if (state.status === 'FAILED') {
            const error = commandFailure(state.response);
            if (definitiveRejection(error)) storage.removeItem(key);
            throw error;
          }
          if (state.status !== 'NOT_FOUND') throw Object.assign(new Error('操作正在处理，请稍后核对结果'), { errorCode: 'command_processing' });
          unknown = false;
        }
        ensureContext(context);
        posting = true;
        return finish(await send(clone(job)));
      }).catch(error => {
        // 认证、限流、断网、服务端故障和恢复查询失败都不能证明原写入已回滚。
        if (posting && !unknown && sameContext(context) && definitiveRejection(error)) storage.removeItem(key);
        error.pendingCommand = Boolean(storage.getItem(key) || (legacyKey && storage.getItem(legacyKey)));
        error.userMessage = error.userMessage || error.message;
        throw error;
      }).finally(() => inflight.delete(key));
      inflight.set(key, operation);
      return operation;
    },
  };
}

module.exports = { createCommandStore };
