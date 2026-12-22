<template>
  <el-dialog class="mcp-dialog override-dialog" :visible="visible" title="调整模型与额度" width="min(780px, 94vw)"
    append-to-body top="0" :close-on-click-modal="false" :show-close="!saving" :close-on-press-escape="!saving" @close="close">
    <div class="employee-panel">
      <div class="identity">
        <span class="avatar">{{ user.user_name.slice(0, 1) }}</span>
        <div>
          <strong>{{ user.user_name }}</strong>
          <span class="sub-text">{{ user.username }} · {{ user.department_name || '未提供部门' }}</span>
        </div>
      </div>
      <div class="inline">
        <span v-for="role in user.roles" :key="role.code" class="role">{{ role.name }}</span>
        <span v-if="!user.roles.length">全公司默认</span>
      </div>
      <div class="baseline">
        <div v-if="superUser" class="warn-box">超级管理员保留全部模型权限，仍计量。普通员工的额度限制不对该账号生效。</div>
        <div v-else-if="loading"><i class="el-icon-loading"></i> 正在读取角色基线…</div>
        <template v-else>
          <b>{{ baseline || !user.has_override ? '角色继承基线' : '当前生效设置（含个人特批）' }}</b>
          <span> · {{ baseline ? baseline.allowed_models.length : user.effective_model_count }} / {{ user.total_model_count }} 个模型</span>
          <span v-if="baseline"> · 识图接力{{ baseline.allow_vision_relay ? '允许' : '禁止' }}</span>
          <span> · 自助密钥{{ (baseline ? baseline.self_service_token.enabled : user.self_service_enabled) ? '允许' : '禁止' }}</span>
          <div>{{ limitSummary }}</div>
          <details v-if="baseline && baseline.allowed_models.length">
            <summary>查看角色可用模型</summary>
            <div class="inline">
              <span v-for="key in baseline.allowed_models" :key="key" class="role">{{ key }}</span>
            </div>
          </details>
          <div v-if="baselineError" class="error-text" role="alert">
            {{ baselineError }}
            <button class="link-btn" @click="loadBaseline">重新加载</button>
          </div>
          <span v-else-if="!baseline && user.has_override">当前管理范围仅显示生效设置，恢复后将按该员工的角色重新计算。</span>
        </template>
      </div>
    </div>

    <div class="sections" :inert="saving || confirmReset ? '' : null">
      <section>
        <h4><i class="el-icon-connection"></i> 模型权限</h4>
        <div class="segmented" role="group" aria-label="模型权限">
          <button v-for="mode in modes" :key="mode.key" :class="{ active: form.mode === mode.key }"
            :aria-pressed="form.mode === mode.key" @click="form.mode = mode.key">{{ mode.name }}</button>
        </div>
        <template v-for="group in pickers">
          <div :key="group.field">
            <div class="inline group-label">
              <strong>{{ group.label }}</strong>
              <span class="badge slate">已选 {{ form[group.field].length }}</span>
            </div>
            <ai-model-picker :models="models" :value="form[group.field]" @input="changeModels(group.field, $event)" />
          </div>
        </template>
        <div v-if="noModels" class="warn-box">该设置将使员工没有可用于对话的模型。</div>
        <div class="inline between">
          <strong>识图自动接力</strong>
          <div class="segmented" role="group" aria-label="识图自动接力">
            <button v-for="state in states" :key="state.name" :class="{ active: form.allow_vision_relay === state.value }"
              :aria-pressed="form.allow_vision_relay === state.value" @click="form.allow_vision_relay = state.value">{{ state.name }}</button>
          </div>
        </div>
      </section>
      <section>
        <h4><i class="el-icon-odometer"></i> 用量上限</h4>
        <ai-model-limits v-model="form" :models="models" personal />
      </section>
      <section>
        <div class="inline between">
          <h4><i class="el-icon-key"></i> 自助申请业务工具密钥</h4>
          <div class="segmented" role="group" aria-label="自助申请业务工具密钥">
            <button v-for="state in states" :key="state.name" :class="{ active: tokenEnabled === state.value }"
              :aria-pressed="tokenEnabled === state.value" @click="tokenEnabled = state.value">{{ state.name }}</button>
          </div>
        </div>
        <span v-if="tokenEnabled === true && !loading" :class="token ? 'sub-text' : 'warn-box'">
          {{ tokenInfo }}
        </span>
        <div class="form-item">
          <label for="ai-override-note">备注</label>
          <textarea id="ai-override-note" v-model.trim="form.note" maxlength="500" rows="2" placeholder="填写特批原因或适用期限"></textarea>
          <small>{{ form.note.length }} / 500</small>
        </div>
      </section>
    </div>

    <div slot="footer">
      <div v-if="error" class="error-text" role="alert">{{ error }}</div>
      <div v-if="confirmReset" class="dialog-foot">
        <span>恢复后将清除该员工的全部模型特批。</span>
        <button class="btn" :disabled="saving" @click="confirmReset = false">取消</button>
        <button class="btn btn-danger-outline" :disabled="saving" @click="save(true)">确认恢复</button>
      </div>
      <div v-else class="dialog-foot">
        <button v-if="user.has_override" class="link-btn restore" :disabled="busy" @click="confirmReset = true">
          <i class="el-icon-refresh-left"></i> 恢复跟随角色默认
        </button>
        <button class="btn" :disabled="saving" @click="close">取消</button>
        <button class="btn btn-primary" :disabled="busy || !user.can_override || !!baselineError" @click="save(false)">
          {{ saving ? '保存中…' : '保存特批' }}
        </button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { getAiModelPolicy, saveAiModelUserOverride } from '../../../api/erp/ai'
import { errorText } from './aiMcpUtils'
import { modelKey, policyLimits, limitFields, roleBaseline } from './aiModelPolicy'
import AiModelPicker from './AiModelPicker.vue'
import AiModelLimits from './AiModelLimits.vue'

export default {
  name: 'AiModelOverrideDialog',
  components: { AiModelPicker, AiModelLimits },
  props: {
    visible: Boolean,
    user: { type: Object, required: true },
    scope: String,
    models: { type: Array, required: true },
    businessVersion: { type: Number, required: true }
  },
  data() {
    const override = this.user.override || {}
    const blocked = override.blocked_models || []
    return {
      form: {
        mode: override.mode || 'inherit_plus',
        // 禁用优先于额外放行。完全自定义以最终可用集合回显，避免转存时恢复已禁用的模型。
        extra_models: (override.extra_models || []).filter(key => !blocked.includes(key)),
        blocked_models: blocked,
        allow_vision_relay: override.allow_vision_relay ?? null, clear_total_limits: !!override.clear_total_limits,
        ...Object.fromEntries(limitFields.map(({ key }) => [key, override[key] ?? null])),
        model_limits: override.model_limits || {}, note: override.note || ''
      },
      tokenEnabled: override.self_service_token?.enabled ?? null,
      modes: [{ key: 'inherit_plus', name: '继承角色并增减' }, { key: 'replace', name: '完全自定义可用模型' }],
      states: [{ name: '跟随角色', value: null }, { name: '允许', value: true }, { name: '禁止', value: false }],
      loading: false, saving: false, confirmReset: false, error: '', baseline: null, baselineError: ''
    }
  },
  computed: {
    busy() { return this.loading || this.saving },
    superUser() { return this.user.roles.some(role => role.code === 'admin') },
    replace() { return this.form.mode === 'replace' },
    pickers() {
      if (this.replace) return [{ field: 'extra_models', label: '该员工可用模型' }]
      return [{ field: 'extra_models', label: '额外放行模型' }, { field: 'blocked_models', label: '单独禁用模型' }]
    },
    noModels() {
      if (this.superUser || (!this.baseline && !this.replace)) return false
      const allowed = this.replace ? [] : this.baseline.allowed_models
      return !this.models.some(model => {
        const key = modelKey(model)
        return (allowed.includes(key) || this.form.extra_models.includes(key)) && (this.replace || !this.form.blocked_models.includes(key))
      })
    },
    limitSummary() {
      return limitFields.map(({ key, short }) => {
        const limit = this.baseline ? this.baseline[key] : this.user[key + '_limit']
        return short + ' ' + (limit == null ? '不限' : limit.toLocaleString())
      }).join(' · ')
    },
    token() { return this.user.override?.self_service_token || this.baseline?.self_service_token },
    tokenInfo() {
      // 负责人不能读取全公司的角色策略。只提交个人开关时服务端会按整项缺省参数补齐，须在保存前说明。
      if (!this.token) return '单独允许后将采用系统默认值，最高 L2，MCP 与 OpenAPI，每分钟 30 次，默认 90 天，最多 3 把有效密钥。'
      const t = this.token
      const channels = t.channels.map(code => code === 'mcp' ? 'MCP' : 'OpenAPI').join(' / ')
      const days = t.default_expires_days == null ? '有效期不限' : '默认 ' + t.default_expires_days + ' 天'
      return '单独允许后固定为 ' + t.max_security_level + ' · ' + channels + ' · 每分钟 ' + t.rate_limit_per_min + ' 次 · ' + days + ' · 最多 ' + t.max_active_tokens + ' 把有效密钥'
    }
  },
  created() {
    if (this.scope === 'all' && !this.superUser) this.loadBaseline()
  },
  methods: {
    close() {
      if (!this.saving) this.$emit('update:visible', false)
    },
    finish() {
      this.$emit('update:visible', false)
      this.$emit('updated')
    },
    stale() {
      this.$message.warning('策略已被他人修改，正在刷新员工用量，请重新打开后核对。')
      this.finish()
    },
    async loadBaseline() {
      this.loading = true
      this.baselineError = ''
      try {
        const { data } = await getAiModelPolicy()
        if (this._isDestroyed) return
        if (data.data.business_version !== this.businessVersion) return this.stale()
        this.baseline = roleBaseline(this.user, data.data)
      } catch (err) {
        if (this._isDestroyed) return
        if (err.response?.status === 403) {
          this.$message.warning(errorText(err))
          this.finish()
        } else this.baselineError = errorText(err)
      } finally {
        this.loading = false
      }
    },
    changeModels(field, selected) {
      const other = field === 'extra_models' ? 'blocked_models' : 'extra_models'
      this.form[field] = selected
      this.form[other] = this.form[other].filter(key => !selected.includes(key))
    },
    async save(reset) {
      if (this.busy || !this.user.can_override || (reset && !this.confirmReset)) return
      this.error = ''
      let payload
      try {
        payload = reset ? { reset: true } : {
          ...this.form, ...policyLimits(this.form),
          blocked_models: this.replace ? [] : this.form.blocked_models,
          self_service_token: this.tokenEnabled == null ? null : { ...this.token, enabled: this.tokenEnabled }
        }
      } catch (err) {
        this.error = err.message
        return
      }
      this.saving = true
      try {
        await saveAiModelUserOverride(this.user.user_legacy_id, { ...payload, business_version: this.businessVersion })
        this.$message.success(reset ? '已恢复跟随角色默认' : '已保存员工模型特批')
        this.finish()
      } catch (err) {
        const status = err.response?.status
        if (status === 409) return this.stale()
        if ([403, 404].includes(status)) {
          this.$message.warning(errorText(err))
          this.finish()
        } else this.error = errorText(err)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.override-dialog {
  --green-hover: #00733d;
  --green-soft: #f3faf6;
}

.employee-panel {
  gap: 10px;
  background: #f3faf6;
  border-color: #d8ebdf;
}

.baseline {
  flex-basis: 100%;
  padding-top: 8px;
  border-top: 1px solid #d8ebdf;
  color: #475569;
}

.baseline summary {
  cursor: pointer;
  color: var(--green-hover);
}

.role {
  color: var(--green-text);
  background: #e8f5ee;
  border-radius: 6px;
  padding: 2px 7px;
}

.sections section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
}

.sections section + section {
  margin-top: 16px;
  padding-top: 16px;
  border-top: 1px solid #edf1f5;
}

.sections h4 {
  margin: 0;
  font-size: 14px;
}

.sections h4 i {
  color: var(--green);
  margin-right: 4px;
}

.sections section > .segmented {
  justify-self: start;
}

.group-label {
  margin-bottom: 6px;
}

.between {
  justify-content: space-between;
}

.form-item small {
  align-self: end;
}

.dialog-foot > span,
.restore {
  margin-right: auto;
  font-size: 12px;
}

.error-text {
  text-align: left;
  margin-bottom: 8px;
}
</style>
