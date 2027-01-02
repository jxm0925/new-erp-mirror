<template>
  <section class="block org-sync" @input="error = ''">
    <div class="inline spread block-head">
      <div class="inline">
        <h3>通讯录入离职自动同步</h3>
        <span v-if="!connectionChanged" class="badge status" :class="streamOnline ? 'green' : 'amber'">
          Stream 实时通道{{ streamOnline ? '在线' : '离线' }}
        </span>
      </div>
      <span class="sub-text">版本 v{{ version }}</span>
    </div>
    <div v-if="connectionChanged" class="notice amber" role="alert">
      应用连接已更新，请先刷新系统配置并核对企业应用。
    </div>
    <div v-else-if="stale" class="inline spread notice amber" role="alert">
      <span>应用或通讯录设置已变更，当前草稿已保留。请重新读取后核对设置。</span>
      <button type="button" class="btn mini" :disabled="busy" @click="reload">重新读取</button>
    </div>

    <label class="org-toggle">
      <span>
        <strong>新成员入职自动建号（user_add_org）</strong>
        <span class="sub-text">优先用手机号建号，ERP 中有唯一同名部门时自动加入，角色由管理员分配。</span>
      </span>
      <span class="switch">
        <input v-model="createEnabled" type="checkbox" role="switch" aria-label="新成员入职自动建号"
          :aria-checked="String(createEnabled)" :disabled="locked">
        <span class="slider"></span>
      </span>
    </label>
    <label class="org-toggle">
      <span>
        <strong>成员离职自动停用（user_leave_org）</strong>
        <span class="sub-text">确认离职后，停用已绑定的账号并立即下线，补记空缺的离职日期，保留历史数据。系统管理员账号交由人工核实。</span>
      </span>
      <span class="switch">
        <input v-model="disableEnabled" type="checkbox" role="switch" aria-label="成员离职自动停用"
          :aria-checked="String(disableEnabled)" :disabled="locked">
        <span class="slider"></span>
      </span>
    </label>

    <div class="org-password">
      <div class="inline spread">
        <span class="badge" :class="settings.has_default_password ? 'green' : 'slate'">
          {{ settings.has_default_password ? '已配置初始密码（AES 加密存储）' : '未配置初始密码（建号暂不可登录，分配角色时设密）' }}
        </span>
        <label v-if="settings.has_default_password && canManage" class="inline parameter">
          <input v-model="clearPassword" type="checkbox" :disabled="locked" @change="clearFields">清空已保存的初始密码
        </label>
      </div>
      <div v-if="canManage" class="form-grid">
        <label class="form-item">自动建号初始密码
          <input v-model="password" type="password" class="input" minlength="8" maxlength="128" autocomplete="new-password"
            :disabled="locked || clearPassword" :placeholder="settings.has_default_password ? '8～128 位，留空保持不变' : '可选，8～128 位'">
        </label>
        <label class="form-item">确认初始密码
          <input v-model="confirmation" type="password" class="input" minlength="8" maxlength="128" autocomplete="new-password"
            :disabled="locked || clearPassword" placeholder="请再次输入初始密码">
        </label>
      </div>
      <span class="sub-text">新账号默认不分配业务角色，请在「管理员管理」中统一分配角色。</span>
    </div>

    <div v-if="!connectionChanged && status && status.last_event_at" class="org-event" role="status">
      <div class="inline">
        <span class="sub-text">最近同步 {{ status.last_event_at }}</span>
        <span>{{ status.last_summary }}</span>
      </div>
      <span v-if="status.last_warning" class="org-warning">{{ status.last_warning }}</span>
    </div>
    <div v-if="!connectionChanged && !streamOnline && (createEnabled || disableEnabled)" class="notice amber" role="status">
      {{ enabled ? '' : '请先启用钉钉企业应用。' }}请确认 Stream 守护进程在线，且钉钉开放平台已订阅 user_add_org 和 user_leave_org。
    </div>
    <div class="block-foot">
      <span v-if="error" class="error-text" role="alert">{{ error }}</span>
      <span v-else-if="!canManage" class="sub-text">当前仅可查看。保存需具备系统配置编辑权限，以及管理员新增和启停权限。</span>
      <span v-else class="sub-text">仅处理实时事件，修改初始密码不影响已有账号。</span>
    </div>
  </section>
</template>

<script>
import { getDingTalkConfig, saveDingTalkOrgSync } from '@/api/erp/thirdPartyService'

export default {
  name: 'DingTalkOrgSync',
  props: {
    settings: { type: Object, required: true },
    version: { type: Number, required: true },
    status: Object,
    streamOnline: Boolean,
    enabled: Boolean,
    canManage: Boolean,
    busy: Boolean,
    connectionChanged: Boolean
  },
  data() {
    return {
      baseline: this.settings, draftVersion: this.version,
      createEnabled: this.settings.auto_create_enabled, disableEnabled: this.settings.auto_disable_enabled,
      password: '', confirmation: '', clearPassword: false, error: '', conflict: false
    }
  },
  computed: {
    dirty() {
      return this.createEnabled !== this.baseline.auto_create_enabled || this.disableEnabled !== this.baseline.auto_disable_enabled ||
        !!(this.password || this.confirmation || this.clearPassword)
    },
    stale() {
      return this.conflict || this.version !== this.draftVersion
    },
    locked() {
      return !this.canManage || this.busy || this.connectionChanged || this.stale
    }
  },
  watch: {
    // 心跳、换应用和保存其他配置都可能返回更新的版本。旧草稿不能借新版本覆盖新企业的设置。
    version() { if (!this.dirty) this.reset() },
    dirty(value) { this.$emit('dirty', value) },
    canManage(value) { if (!value) this.reset() }
  },
  methods: {
    clearFields() {
      this.password = ''
      this.confirmation = ''
    },
    reset() {
      this.baseline = this.settings
      this.draftVersion = this.version
      this.createEnabled = this.settings.auto_create_enabled
      this.disableEnabled = this.settings.auto_disable_enabled
      this.clearFields()
      this.clearPassword = false
      this.conflict = false
      this.error = ''
    },
    async reload() {
      if (this.busy) return
      try {
        await this.$confirm('重新读取将放弃通讯录同步草稿，其他配置不受影响。', '重新读取通讯录设置', {
          type: 'warning', confirmButtonText: '重新读取', cancelButtonText: '取消'
        })
      } catch { return }
      if (this.busy) return
      this.$emit('saving', true)
      try {
        const { data } = await getDingTalkConfig()
        this.$emit('updated', data.data)
        await this.$nextTick()
        this.reset()
      } catch (err) {
        this.error = err.userMessage || '通讯录设置读取失败，请重试'
      } finally {
        this.$emit('saving', false)
      }
    },
    prepareSave() {
      this.error = ''
      if (this.connectionChanged) return { error: '应用连接已更新，请先刷新系统配置并核对企业应用。' }
      if (this.stale) return { error: '应用或通讯录设置已变更，请重新读取后核对设置。' }
      if (this.locked) return { error: '当前无法保存通讯录同步设置，请核对权限或稍后重试。' }
      const payload = {
        expected_version: this.draftVersion,
        auto_create_enabled: this.createEnabled,
        auto_disable_enabled: this.disableEnabled,
        clear_default_password: this.clearPassword
      }
      if (this.password || this.confirmation) {
        if (this.password !== this.confirmation) return { error: '两次输入的初始密码不一致' }
        const length = Array.from(this.password).length
        if (!this.password.trim() || length < 8 || length > 128) {
          return { error: '初始密码须为 8～128 位，不能全为空格' }
        }
        if (this.password.includes('\0')) return { error: '初始密码不能含空字符' }
        payload.default_password = this.password
        payload.default_password_confirmation = this.confirmation
      }
      return { payload }
    },
    acceptInitialConnection(payload) {
      // 首次录入凭据时服务端会同时清空通讯录设置并递增一次版本。只接续本次写入，
      // 不借用其他管理员的版本，后续若提交失败，保留草稿和接续后的锁供重试。
      if (this.version !== payload.expected_version + 1 || this.draftVersion !== payload.expected_version) return
      this.draftVersion = this.version
      payload.expected_version = this.draftVersion
    },
    async save(payload) {
      try {
        const { data } = await saveDingTalkOrgSync(payload)
        this.$emit('updated', data.data)
        await this.$nextTick()
        this.reset()
        return data.message
      } catch (err) {
        if (err.response?.status === 403) this.$emit('denied')
        this.conflict = err.response?.status === 409
        throw err
      }
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped src="./dingTalkPanels.css"></style>
