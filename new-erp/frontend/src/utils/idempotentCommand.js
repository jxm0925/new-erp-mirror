import commandStore from '../../../wxapp/utils/command-store'

// 两端共用纯 JS 恢复内核，平台差异只留在这里的 localStorage / 登录上下文适配。
export function createIdempotentCommand(prefix, legacyPrefix, legacyScoped = true) {
  return commandStore.createCommandStore({
    prefix, legacyPrefix, legacyScoped,
    storage: {
      getItem: key => localStorage.getItem(key),
      setItem: (key, value) => localStorage.setItem(key, value),
      removeItem: key => localStorage.removeItem(key),
      keys: () => Object.keys(localStorage)
    },
    getContext: () => {
      let user = {}
      try { user = JSON.parse(localStorage.getItem('erp_user') || '{}') || {} } catch (_) { /* 未登录。 */ }
      const configuredApi = process.env.VUE_APP_BASE_API || ''
      return {
        apiEnv: new URL(configuredApi || '/', window.location.origin).href,
        configuredApi,
        actorLegacyId: Number(user.legacy_id || user.id || 0),
        token: localStorage.getItem('erp_token')
      }
    }
  })
}
