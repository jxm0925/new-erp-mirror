<template>
  <div class="model-panel">
    <div class="inline heading">
      <div class="segmented views" role="group" aria-label="模型管理">
        <button v-if="canManageModelPolicy" :class="{ active: showPolicy }" :aria-pressed="showPolicy"
          :disabled="busy" @click="switchView(true)">
          <i class="el-icon-s-operation"></i> 角色默认策略
        </button>
        <button :class="{ active: !showPolicy }" :aria-pressed="!showPolicy" :disabled="busy" @click="switchView(false)">
          <i class="el-icon-data-line"></i> 员工用量与特批
        </button>
      </div>
      <span v-if="showPolicy">员工有多个已定制角色时，可用模型合并，额度按宽松值生效。</span>
    </div>
    <ai-model-usage v-if="!showPolicy" :model-usage-scope="modelUsageScope" :storage-scope="storageScope"
      :storage-users="storageUsers" @forbidden="$emit('forbidden')" />
    <div v-else-if="loading" class="card load-state"><i class="el-icon-loading"></i> 正在读取角色策略…</div>
    <div v-else-if="!config" class="card load-state">
      <span class="error-text" role="alert">{{ error }}</span>
      <button class="btn" @click="load"><i class="el-icon-refresh"></i> 重新加载</button>
    </div>
    <div v-else class="policy-layout mcp-reveal">
      <nav class="roles card" aria-label="选择角色">
        <div class="mcp-controls">
          <div class="search-box">
            <i class="el-icon-search"></i>
            <input v-model.trim="keyword" type="search" placeholder="搜索角色名称或编码" aria-label="搜索角色">
            <button v-if="keyword" aria-label="清空" @click="keyword = ''">×</button>
          </div>
        </div>
        <div class="role-list">
          <button :class="{ chosen: !roleCode }" :disabled="saving" @click="select('')">
            <span><i class="el-icon-office-building"></i> 全公司默认</span>
            <i class="el-icon-arrow-right"></i>
          </button>
          <button v-for="role in roles" :key="role.code" :class="{ chosen: roleCode === role.code }"
            :disabled="saving" @click="select(role.code)">
            <span>{{ role.name }}</span>
            <span class="state" :class="{ custom: config.role_policies[role.code] }">
              {{ config.role_policies[role.code] ? '已定制' : '跟随默认' }}
            </span>
          </button>
          <span v-if="!roles.length" class="empty">没有匹配的角色</span>
        </div>
      </nav>

      <article class="card editor">
        <header class="inline">
          <div>
            <h3>{{ title }}</h3>
            <span class="sub-text">{{ subtitle }}</span>
          </div>
          <button v-if="custom" class="link-btn" :disabled="saving" @click="requestReset">
            <i class="el-icon-refresh-left"></i> 恢复跟随全公司默认
          </button>
          <button class="btn btn-primary" :disabled="saving" @click="save(false)">
            <i :class="saving ? 'el-icon-loading' : 'el-icon-check'"></i> {{ saving ? '保存中…' : '保存策略' }}
          </button>
        </header>
        <div v-if="pending" class="inline warn-box" role="alert">
          {{ pending.reset ? '恢复后该角色将跟随全公司默认，原定制策略将清除。' : '当前策略尚未保存，是否放弃修改并切换？' }}
          <button class="btn" @click="pending = null">取消</button>
          <button class="btn btn-primary" @click="proceed">{{ pending.reset ? '确认恢复' : '放弃修改' }}</button>
        </div>
        <div v-if="error" class="error-text" role="alert">{{ error }}</div>
        <div v-if="roleCode === 'admin'" class="warn-box">超级管理员仍记录用量，模型权限与额度不受限制。</div>
        <div :inert="saving ? '' : null">
          <section>
            <h4><i class="el-icon-connection"></i> 可访问模型权限</h4>
            <div class="segmented" role="group" aria-label="可访问模型权限">
              <button v-for="mode in accessModes" :key="String(mode.all)" :class="{ active: form.allow_all_models === mode.all }"
                :aria-pressed="form.allow_all_models === mode.all" @click="form.allow_all_models = mode.all">{{ mode.label }}</button>
            </div>
            <template v-if="!form.allow_all_models">
              <ai-model-picker v-model="form.allowed_models" :models="config.catalog_models" />
              <div v-if="!hasEnabledModel" class="warn-box">未选中已启用的模型。仅按此策略授权的员工将无法发起对话。</div>
            </template>
            <div class="inline">
              <label class="switch">
                <input v-model="form.allow_vision_relay" type="checkbox" aria-label="允许识图自动接力">
                <span class="slider"></span>
              </label>
              <strong>允许识图自动接力</strong>
              <span>处理图片时可自动调用白名单外已启用的识图模型。</span>
            </div>
          </section>

          <section>
            <h4><i class="el-icon-odometer"></i> 用量上限</h4>
            <ai-model-limits v-model="form" :models="config.catalog_models" />
          </section>

          <section>
            <h4><i class="el-icon-key"></i> 自助申请密钥策略</h4>
            <div class="inline">
              <label class="switch">
                <input v-model="token.enabled" type="checkbox" aria-label="允许该角色员工自助申请业务工具密钥">
                <span class="slider"></span>
              </label>
              <strong>允许该角色员工自助申请业务工具密钥</strong>
            </div>
            <div class="token-settings">
              <div class="form-item">
                <label>最高安全等级</label>
                <div class="segmented" role="group" aria-label="最高安全等级">
                  <button v-for="level in ['L1', 'L2']" :key="level" :class="{ active: token.max_security_level === level }"
                    :aria-pressed="token.max_security_level === level" @click="token.max_security_level = level">
                    {{ level === 'L1' ? 'L1 常规业务' : 'L2 敏感业务' }}
                  </button>
                </div>
              </div>
              <div class="form-item">
                <label>允许通道</label>
                <div class="inline channels">
                  <label><input v-model="token.channels" type="checkbox" value="mcp"> MCP</label>
                  <label><input v-model="token.channels" type="checkbox" value="openapi"> OpenAPI</label>
                </div>
              </div>
            </div>
            <div class="token-values">
              <label v-for="field in tokenFields" :key="field.key" class="form-item">
                {{ field.label }}
                <input v-model="token[field.key]" class="input" inputmode="numeric" :placeholder="field.optional ? '不限' : '必填'">
                <small>1 – {{ field.max }}{{ field.optional ? '，留空表示不限' : '' }}</small>
              </label>
            </div>
          </section>
        </div>
        <footer><span><i class="el-icon-lock"></i> 外部模型代理（方案二 · OpenAI 兼容网关）已预留扩展位，当前默认关闭</span></footer>
      </article>
    </div>
  </div>
</template>

<script>
import { getAiModelPolicy, saveAiModelPolicy } from '../../../api/erp/ai'
import { errorText } from './aiMcpUtils'
import { modelKey, policyLimits, tokenFields, tokenPolicy } from './aiModelPolicy'
import AiModelLimits from './AiModelLimits.vue'
import AiModelPicker from './AiModelPicker.vue'
import AiModelUsage from './AiModelUsage.vue'

export default {
  name: 'AiModelPolicyPanel',
  components: { AiModelLimits, AiModelPicker, AiModelUsage },
  props: {
    canManageModelPolicy: Boolean,
    modelUsageScope: String,
    storageScope: String,
    storageUsers: Array
  },
  data() {
    return {
      showPolicy: this.canManageModelPolicy, config: null, form: null, roleCode: '', keyword: '',
      loading: false, saving: false, error: '', pending: null, tokenFields,
      accessModes: [{ all: true, label: '全部已启用模型' }, { all: false, label: '仅限指定模型白名单' }]
    }
  },
  computed: {
    busy() { return this.loading || this.saving },
    roles() {
      const keyword = this.keyword.toLowerCase()
      return this.config.roles.filter(role => (role.name + ' ' + role.code).toLowerCase().includes(keyword))
    },
    title() { return this.config.roles.find(role => role.code === this.roleCode)?.name || '全公司默认' },
    subtitle() {
      if (!this.roleCode) return '适用于没有定制角色策略的员工'
      return this.custom ? '已定制 · 独立于全公司默认' : '跟随默认 · 保存后将成为独立的角色策略'
    },
    custom() { return !!this.roleCode && !!this.config.role_policies[this.roleCode] },
    token() { return this.form.self_service_token },
    hasEnabledModel() { return this.config.catalog_models.some(model => this.form.allowed_models.includes(modelKey(model))) },
    source() { return this.custom ? this.config.role_policies[this.roleCode] : this.config.default_policy },
    dirty() { return this.form && JSON.stringify(this.form) !== JSON.stringify(this.source) }
  },
  watch: {
    canManageModelPolicy(enabled) {
      if (!enabled) this.switchView(false, true)
    }
  },
  created() {
    if (this.showPolicy) this.load()
  },
  methods: {
    switchView(showPolicy, discard = false) {
      if (showPolicy === this.showPolicy) return
      if (!discard && this.dirty) {
        this.pending = { usage: true }
        return
      }
      this.pending = null
      this.showPolicy = showPolicy
      this.config = null
      this.form = null
      // 员工特批与角色策略共用版本号，切回角色视图必须取最新配置。
      if (showPolicy) this.load()
    },
    select(code) {
      if (this.roleCode === code) return
      if (this.dirty) this.pending = { code }
      else this.edit(code)
    },
    requestReset() { this.pending = { reset: true } },
    proceed() {
      const pending = this.pending
      this.pending = null
      if (pending.reset) this.save(true)
      else if (pending.usage) this.switchView(false, true)
      else this.edit(pending.code)
    },
    edit(code) {
      this.pending = null
      this.error = ''
      this.roleCode = this.config.roles.some(role => role.code === code) ? code : ''
      this.form = JSON.parse(JSON.stringify(this.source))
    },
    async load() {
      if (!this.canManageModelPolicy || this.loading) return
      this.loading = true
      this.error = ''
      this.config = null
      this.form = null
      try {
        const { data } = await getAiModelPolicy()
        if (!this.showPolicy || this._isDestroyed) return
        this.config = data.data
        this.edit(this.roleCode)
      } catch (err) {
        this.error = errorText(err)
        if (err.response?.status === 403) this.$emit('forbidden')
      } finally {
        this.loading = false
      }
    },
    async save(reset) {
      if (this.busy || !this.canManageModelPolicy || (reset && !this.custom)) return
      this.pending = null
      this.error = ''
      // 保存接口整体替换所有角色策略，必须保留本次未编辑的角色和精确版本（首次为 0）。
      const payload = {
        business_version: this.config.business_version,
        default_policy: this.config.default_policy,
        role_policies: { ...this.config.role_policies }
      }
      if (reset) delete payload.role_policies[this.roleCode]
      else {
        try {
          const policy = { ...this.form, ...policyLimits(this.form), self_service_token: tokenPolicy(this.token) }
          if (this.roleCode) payload.role_policies[this.roleCode] = policy
          else payload.default_policy = policy
        } catch (err) {
          this.error = err.message
          return
        }
      }
      this.saving = true
      try {
        const { data } = await saveAiModelPolicy(payload)
        if (!this.showPolicy || this._isDestroyed) return
        this.config = data.data
        this.edit(this.roleCode)
        this.$message.success(reset ? '已恢复跟随全公司默认' : '模型策略已保存')
      } catch (err) {
        if (this._isDestroyed) return
        if (err.response?.status === 409) {
          this.$message.warning('模型策略已被他人修改，正在重新加载，请核对后再保存。')
          await this.load()
        } else if (err.response?.status === 403) this.$emit('forbidden')
        else this.error = errorText(err)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.model-panel {
  --green-hover: #00733d;
  --green-soft: #f3faf6;
  background: #f7f9f8;
  padding: 16px;
  font-size: 13px;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
}

.heading {
  justify-content: space-between;
}

.heading > span,
section .inline > span,
.empty {
  font-size: 12px;
  color: var(--text-sub);
}

.views {
  background: #eaf0ec;
  border-color: #e6ede9;
  border-radius: 10px;
}

.views button {
  padding: 6px 13px;
  font-size: 13px;
}

.views button.active {
  background: var(--green);
  color: #fff;
  border-color: var(--green);
}

.views button.active:enabled:hover {
  background: var(--green-hover);
  color: #fff;
}

.card {
  background: #fff;
  border: 1px solid #e3ebe6;
  border-radius: 12px;
  box-shadow: 0 2px 6px rgba(16, 54, 33, .035);
}

.load-state {
  padding: 42px 14px;
  text-align: center;
}

.policy-layout {
  display: grid;
  grid-template-columns: minmax(0, 22%) minmax(0, 1fr);
  gap: 14px;
  align-items: start;
}

.roles {
  padding: 12px;
}

.role-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 4px;
  margin-top: 10px;
  max-height: 60vh;
  overflow-y: auto;
  scrollbar-width: thin;
}

.role-list button {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 5px;
  padding: 10px 9px;
  font: inherit;
  color: #475569;
  text-align: left;
  background: transparent;
  border: 0;
  border-radius: 8px;
}

.role-list button:hover {
  color: var(--green-hover);
  background: var(--green-soft);
}

.role-list button.chosen {
  background: #e8f5ee;
  color: var(--green-hover);
  font-weight: 600;
}

.state {
  flex: none;
  padding: 2px 6px;
  font-size: 11px;
  font-weight: 400;
  background: #f1f5f9;
  color: var(--text-sub);
  border-radius: 10px;
}

.state.custom {
  color: var(--green-hover);
  background: #e8f5ee;
}

.chosen .state {
  background: #fff;
}

.editor {
  padding: 0 20px;
}

.editor header,
.editor section {
  padding: 16px 0;
}

.editor header > div {
  margin-right: auto;
}

.editor h3,
.editor h4 {
  margin: 0;
  color: var(--text);
  font-size: 16px;
}

.editor h4 {
  font-size: 14px;
}

.editor h4 i {
  color: var(--green);
  font-size: 16px;
  vertical-align: middle;
  margin-right: 4px;
}

.editor .warn-box,
.editor .error-text {
  margin-bottom: 12px;
}

.editor section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  border-top: 1px solid #edf1f5;
}

.editor section > .segmented {
  justify-self: start;
}

.token-settings,
.token-values {
  display: grid;
  gap: 14px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.token-values {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  font-size: 12px;
}

.channels {
  gap: 16px;
  min-height: 34px;
}

.channels label {
  cursor: pointer;
}

.editor footer {
  padding: 0 0 18px;
}

.editor footer span {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 12px;
  color: #64748b;
  background: #f5f7f6;
  font-size: 12px;
}

@media (max-width: 1180px) {
  .policy-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .role-list {
    grid-template-columns: repeat(auto-fill, minmax(min(188px, 100%), 1fr));
    max-height: 145px;
  }
}

@media (max-width: 780px) {
  .model-panel,
  .roles {
    padding: 10px;
  }

  .editor {
    padding: 0 12px;
  }

  .token-settings,
  .token-values {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
