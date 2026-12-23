<template>
  <section class="mcp-page ding-settings" :aria-busy="!!busy">
    <div v-if="busy === 'load'" class="form-grid" role="status" aria-label="正在加载钉钉配置">
      <div v-for="n in 10" :key="n" class="skeleton" aria-hidden="true"></div>
    </div>
    <div v-else-if="!saved" class="inline spread notice failure" role="alert">
      <span>{{ loadError }}</span>
      <button class="btn" @click="load">重新加载</button>
    </div>
    <template v-else>
      <header class="inline spread workspace-head">
        <div>
          <div class="inline">
            <h2>钉钉企业应用（考勤底座）</h2>
            <span class="badge status" :class="saved.enabled ? 'green' : 'slate'">{{ saved.enabled ? '已启用' : '未启用' }}</span>
            <span class="badge slate tool">AI 工具：erp.dingtalk.attendance</span>
          </div>
          <div class="inline meta">
            <span :title="saved.last_check_message">最近检测：<b>{{ lastCheck }}</b></span>
            <span>更新人：{{ saved.updated_by_name || '—' }}</span>
          </div>
        </div>
        <div v-if="canManage" class="inline actions">
          <label class="inline">
            {{ enabled ? '已启用' : '未启用' }}{{ enabled !== saved.enabled ? '（待保存）' : '' }}
            <span class="switch">
              <input v-model="enabled" type="checkbox" role="switch" aria-label="启用钉钉企业应用" :aria-checked="String(enabled)" :disabled="!!busy">
              <span class="slider"></span>
            </span>
          </label>
          <button class="btn" :disabled="!!busy" @click="checkConnection">
            {{ busy === 'check' ? '检测中…' : '连通性检测' }}
          </button>
          <button class="btn btn-primary" :disabled="!!busy" @click="save">
            {{ busy === 'save' ? '保存中…' : '保存配置' }}
          </button>
        </div>
      </header>

      <div v-if="notice" class="inline spread notice mcp-reveal" :class="{ failure: !notice.ok }" role="status">
        <span><i :class="notice.ok ? 'el-icon-circle-check' : 'el-icon-warning-outline'"></i> {{ notice.message }}</span>
        <button class="link-btn" :class="{ danger: !notice.ok }" @click="notice = null">关闭</button>
      </div>

      <section class="block">
        <div class="inline spread block-head">
          <h3>应用凭证（企业内部应用）</h3>
          <div v-if="canManage && hasCredentials" class="inline">
            <button v-if="revealed" class="btn mini" @click="hideSecrets">恢复掩码</button>
            <button class="btn mini" :disabled="!!busy" @click="openRotate"><i class="el-icon-key"></i> 更换密钥</button>
          </div>
        </div>
        <div v-if="hasCredentials" class="form-grid">
          <div v-for="field in credentialFields" :key="field.key" class="form-item">
            <span>{{ field.label }}</span>
            <div class="inline secret-bar">
              <code>{{ revealed ? revealed[field.key] : saved.credentials[field.key + '_masked'] || '已加密保存' }}</code>
              <span v-if="!revealed" class="badge green"><i class="el-icon-lock"></i>AES 加密</span>
              <button v-if="revealed" class="link-btn" @click="copySecret(field)">复制</button>
              <button v-else-if="canManage" class="link-btn" :disabled="!!busy || !saved.credentials.has_secret_password"
                @click="openDecrypt(field)">解密复制</button>
            </div>
          </div>
        </div>
        <div v-else-if="canManage" class="form-grid">
          <label v-for="field in secretFields" :key="field.key" class="form-item">
            {{ field.label }}
            <input v-model="initial[field.key]" class="input" :type="field.type" :maxlength="field.max"
              :placeholder="field.placeholder" :disabled="!!busy" :autocomplete="field.type === 'password' ? 'new-password' : 'off'"
              spellcheck="false" @input="notice = null">
          </label>
        </div>
        <span v-else class="sub-text">尚未配置应用凭证</span>
      </section>

      <section class="block">
        <div class="inline spread block-head">
          <h3>标准作息参数</h3>
          <div class="inline">
            <label class="inline parameter">每日标准工时
              <input v-model.trim="config.standard_work_hours" class="input" type="number" min="0" max="24" step="0.1" :disabled="locked"> 小时
            </label>
            <label class="inline parameter">请求超时
              <input v-model.trim="config.timeout" class="input" type="number" min="5" max="30" step="1" :disabled="locked"> 秒
            </label>
          </div>
        </div>
        <div class="form-grid">
          <article v-for="season in seasons" :key="season.key" class="season">
            <div class="inline spread">
              <strong>{{ season.label }}{{ seasonRange(season.key) }}</strong>
              <span v-if="currentSeason === season.key" class="badge green status">当前生效</span>
              <span v-else class="badge slate">按期切换</span>
            </div>
            <div class="season-grid">
              <label class="form-item">启用日期（月-日）
                <input v-model.trim="config[season.key].start_mmdd" class="input" placeholder="MM-DD" maxlength="5" :disabled="locked">
              </label>
              <label class="form-item">午休时长（小时）
                <input v-model.trim="config[season.key].lunch_hours" class="input" type="number" min="0" max="24" step="0.1" :disabled="locked">
              </label>
              <label class="form-item">上班时间
                <input v-model.trim="config[season.key].work_start" class="input" placeholder="HH:MM" maxlength="5" :disabled="locked">
              </label>
              <label class="form-item">下班时间
                <input v-model.trim="config[season.key].work_end" class="input" placeholder="HH:MM" maxlength="5" :disabled="locked">
              </label>
            </div>
          </article>
        </div>
        <div class="inline spread rest">
          <div class="inline">
            常规休息制度
            <div class="segmented" role="group" aria-label="常规休息制度">
              <button v-for="policy in policies" :key="policy.key" :disabled="locked"
                :class="{ active: config.rest_policy === policy.key }" :aria-pressed="config.rest_policy === policy.key"
                @click="config.rest_policy = policy.key">{{ policy.label }}</button>
            </div>
          </div>
          <span class="badge amber">销售主副值 / 大促补休排班待二期接入，当前仅展示原始打卡事实</span>
        </div>
      </section>

      <section class="block">
        <div class="inline spread block-head">
          <h3>ERP 员工 ↔ 钉钉账号映射</h3>
          <div class="inline">
            <template v-if="canManage">
              <button class="btn ghost" :disabled="!saved.enabled || !!busy" :title="enableHint"
                @click="$refs.bindings.open('match')">自动匹配（按姓名）</button>
              <button class="btn" :disabled="!saved.enabled || !!busy" :title="enableHint"
                @click="$refs.bindings.open('sync')">同步真实手机号到 ERP</button>
            </template>
            <button class="btn btn-primary" :disabled="!!busy" @click="$refs.bindings.open('list')">
              {{ canManage ? '管理员工映射' : '查看员工映射' }}
            </button>
          </div>
        </div>
        <div class="kpis" aria-live="polite">
          <div v-for="item in metrics" :key="item.key" class="inline spread kpi" :class="item.tone">
            <span>{{ item.label }}</span>
            <strong>{{ summary[item.key] }}</strong>
          </div>
        </div>
      </section>

      <ding-talk-binding-dialog ref="bindings" :can-manage="canManage" :enabled="saved.enabled"
        :summary="summary" @changed="refreshSummary" />

      <secret-decrypt-dialog v-if="canManage && decryptVisible" class="mcp-dialog" :visible.sync="decryptVisible" service-name="钉钉企业应用"
        :target-key="target.key" :target-label="target.label" :masked-preview="saved.credentials[target.key + '_masked']"
        :fields="credentialFields" :decrypt-fn="decrypt" @decrypted="revealed = $event" />

      <el-dialog v-if="canManage" class="mcp-dialog" title="更换钉钉应用密钥" append-to-body width="580px" top="0"
        :visible.sync="rotateVisible" :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy"
        @closed="resetRotation">
        <div class="form-grid">
          <label v-for="field in secretFields" :key="field.key" class="form-item">
            {{ field.label }}
            <input v-model="rotation[field.key]" class="input" :type="field.type" :maxlength="field.max"
              :placeholder="field.placeholder" :disabled="!!busy" :autocomplete="field.type === 'password' ? 'new-password' : 'off'"
              spellcheck="false" @input="rotateError = ''">
          </label>
        </div>
        <label class="inline">
          <input v-model="verify" type="checkbox" :disabled="!!busy"> 保存前先检测连通性
        </label>
        <p v-if="rotateError" role="alert" class="error-text">{{ rotateError }}</p>
        <div slot="footer" class="dialog-foot">
          <button class="btn" :disabled="!!busy" @click="rotateVisible = false">取消</button>
          <button class="btn btn-primary" :disabled="!!busy" @click="rotate">
            {{ busy === 'rotate' ? '更新中…' : '更换密钥' }}
          </button>
        </div>
      </el-dialog>
    </template>
  </section>
</template>

<script>
import DingTalkBindingDialog from './DingTalkBindingDialog.vue'
import SecretDecryptDialog from '@/components/system/SecretDecryptDialog.vue'
import { copyPlainText } from '@/utils/clipboard'
import { getDingTalkConfig, saveDingTalkConfig, rotateDingTalkSecret, checkDingTalkConnection, decryptDingTalkSecret } from '@/api/erp/thirdPartyService'

const credentialFields = [
  { key: 'client_id', label: 'Client ID (AppKey)', type: 'text', max: 128, placeholder: '企业内部应用 Client ID' },
  { key: 'client_secret', label: 'Client Secret (AppSecret)', type: 'text', max: 256, placeholder: '对应的 Client Secret' }
]
const secretFields = [
  ...credentialFields,
  { key: 'encryption_password', label: '密钥加密密码', type: 'password', max: 128, placeholder: '4～128 位，解密复制时使用' },
  { key: 'confirm', label: '确认密码', type: 'password', max: 128, placeholder: '请再次输入加密密码' }
]
const emptySecret = () => ({ client_id: '', client_secret: '', encryption_password: '', confirm: '' })
const hours = value => Number.isInteger(value) ? value.toFixed(1) : String(value)
const validDate = mmdd => {
  const day = '2000-' + mmdd
  return /^\d{2}-\d{2}$/.test(mmdd) && Number.isFinite(Date.parse(day)) && new Date(day).toISOString().slice(0, 10) === day
}
const minutes = time => {
  if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) return NaN
  return Number(time.slice(0, 2)) * 60 + Number(time.slice(3))
}

export default {
  name: 'DingTalkSettings',
  components: { DingTalkBindingDialog, SecretDecryptDialog },
  props: { canManage: Boolean },
  data() {
    return {
      saved: null, config: {}, enabled: false, busy: '', loadError: '', notice: null, summaryRequest: 0,
      credentialFields, secretFields, initial: emptySecret(), rotation: emptySecret(),
      rotateVisible: false, rotateError: '', verify: true, decryptVisible: false, target: {}, revealed: null,
      seasons: [{ key: 'winter', label: '冬令时' }, { key: 'summer', label: '夏令时' }],
      policies: [
        { key: 'sunday_only', label: '周日单休 + 法定节假日' },
        { key: 'weekend', label: '双休 + 法定节假日' }
      ],
      metrics: [
        { key: 'total_staff', label: '在职 ERP 员工' },
        { key: 'bound_count', label: '已绑定钉钉', tone: 'positive' },
        { key: 'unbound_count', label: '待绑定', tone: 'pending' },
        { key: 'mobile_diff_count', label: '手机号待回填', tone: 'pending' }
      ]
    }
  },
  computed: {
    locked() {
      return !this.canManage || !!this.busy
    },
    hasCredentials() {
      return this.saved.credentials.has_credentials
    },
    summary() {
      return this.saved.binding_summary
    },
    enableHint() {
      return this.saved.enabled ? '' : '请先启用并保存钉钉企业应用'
    },
    lastCheck() {
      if (!this.saved.last_checked_at) return '尚未检测'
      return this.saved.last_checked_at + (this.saved.last_check_status === 'ok' ? ' 通过' : ' 失败')
    },
    currentSeason() {
      // 按已生效配置和钉钉的上海日期计算，切换当日包含在新季节内，兼容夏令时跨年。
      const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Shanghai' }).format(new Date()).slice(5)
      const summer = this.saved.config.summer.start_mmdd
      const winter = this.saved.config.winter.start_mmdd
      const inSummer = summer < winter ? today >= summer && today < winter : today >= summer || today < winter
      return inSummer ? 'summer' : 'winter'
    }
  },
  created() {
    this.load()
  },
  watch: {
    canManage(allowed) {
      if (allowed) return
      this.hideSecrets()
      this.initial = emptySecret()
      this.rotateVisible = false
      this.resetRotation()
    }
  },
  methods: {
    seasonRange(key) {
      const start = this.config[key].start_mmdd
      const next = this.config[key === 'winter' ? 'summer' : 'winter'].start_mmdd
      if (!validDate(start) || !validDate(next) || start === next) return ''
      const end = new Date(Date.parse('2000-' + next) - 86400000).toISOString().slice(5, 10)
      const label = date => Number(date.slice(0, 2)) + '月' + Number(date.slice(3)) + '日'
      return `（${label(start)} ～ ${end < start ? '次年' : ''}${label(end)}）`
    },
    publish(data) {
      this.summaryRequest++
      this.saved = data
      this.$emit('state', { configured: data.configured, enabled: data.enabled, binding_summary: data.binding_summary })
    },
    applyConfig(data) {
      this.publish(data)
      this.enabled = data.enabled
      const config = data.config
      this.config = { ...config, standard_work_hours: hours(config.standard_work_hours) }
      for (const { key } of this.seasons) {
        this.config[key] = { ...config[key], lunch_hours: hours(config[key].lunch_hours) }
      }
      this._savedConfig = JSON.stringify(this.config)
      this.initial = emptySecret()
      this.hideSecrets()
    },
    async load() {
      if (this.busy) return
      this.busy = 'load'
      this.summaryRequest++
      this.notice = null
      this.hideSecrets()
      try {
        const { data } = await getDingTalkConfig()
        this.applyConfig(data.data)
      } catch (err) {
        this.loadError = err.userMessage || '钉钉配置加载失败，请重试'
        if (this.saved) this.fail(this.loadError)
        else this.$emit('state', { error: true })
      } finally {
        this.busy = ''
      }
    },
    async refreshSummary({ fromTab = false } = {}) {
      if (fromTab && this._summaryLoading) return
      // 绑定回执不含全局统计。只更新人数，不能用新版本号替换尚未提交的作息草稿所依据的版本。
      const request = ++this.summaryRequest
      this._summaryLoading = request
      try {
        const { data } = await getDingTalkConfig()
        if (request !== this.summaryRequest) return
        // 正常 load 会卸载绑定弹窗。切回时仅在无草稿且没有操作进行时更新整份配置。
        if (fromTab && !this.busy && !this.rotateVisible && !this.decryptVisible && !this.$refs.bindings?.visible &&
          !Object.values(this.initial).some(Boolean) && this.enabled === this.saved.enabled && JSON.stringify(this.config) === this._savedConfig) {
          return this.applyConfig(data.data)
        }
        this.publish({ ...this.saved, binding_summary: data.data.binding_summary })
      } catch (err) {
        if (request === this.summaryRequest) this.$message.warning(fromTab ? '钉钉配置刷新失败' : '映射已更新，人数刷新失败，请刷新配置')
      } finally {
        if (request === this._summaryLoading) this._summaryLoading = null
      }
    },
    fail(message) {
      this.notice = { ok: false, message }
    },
    validateSecret(secret, withPassword) {
      for (const { key, label, max } of credentialFields) {
        if (!secret[key].trim()) return '请填写 ' + label
        if (!/^[!-~]+$/.test(secret[key]) || secret[key].length > max) return label + ' 包含无效字符或长度超限'
      }
      if (!withPassword) return
      const length = Array.from(secret.encryption_password.trim()).length
      if (length < 4 || length > 128) return '密钥加密密码须为 4～128 位'
      if (secret.encryption_password !== secret.confirm) return '两次输入的加密密码不一致'
    },
    validateTimeout() {
      const timeout = Number(this.config.timeout)
      if (!Number.isInteger(timeout) || timeout < 5 || timeout > 30) return '请求超时须为 5～30 秒的整数'
    },
    validateSchedule() {
      const config = this.config
      if (!(config.standard_work_hours > 0 && config.standard_work_hours <= 24)) return '每日标准工时须大于 0 且不超过 24 小时'
      for (const { key, label } of this.seasons) {
        const season = config[key]
        if (!validDate(season.start_mmdd)) return label + '启用日期无效，请按 MM-DD 填写'
        const span = minutes(season.work_end) - minutes(season.work_start)
        if (!Number.isFinite(span)) return label + '上下班时间无效，请按 HH:MM 填写'
        if (span <= 0) return label + '下班时间须晚于上班时间'
        if (season.lunch_hours === '' || !(season.lunch_hours >= 0 && season.lunch_hours * 60 < span)) {
          return label + '午休时长须为非负数且小于上下班跨度'
        }
      }
      if (config.winter.start_mmdd === config.summer.start_mmdd) return '冬夏令时的启用日期不能相同'
    },
    async checkConnection() {
      if (this.locked) return
      const error = this.validateTimeout() || (!this.hasCredentials && this.validateSecret(this.initial, false))
      if (error) return this.fail(error)
      this.busy = 'check'
      this.notice = null
      try {
        const payload = { timeout: Number(this.config.timeout) }
        if (!this.hasCredentials) {
          payload.client_id = this.initial.client_id
          payload.client_secret = this.initial.client_secret
        }
        const { data } = await checkDingTalkConnection(payload)
        if (data.data.business_version !== this.saved.business_version) return this.fail('配置已更新，请刷新后重新检测')
        this.publish(data.data)
        this.notice = data.check
      } catch (err) {
        this.fail(err.userMessage || '连通性检测失败，请重试')
      } finally {
        this.busy = ''
      }
    },
    async save() {
      if (this.locked) return
      const error = (!this.hasCredentials && this.validateSecret(this.initial, true)) || this.validateTimeout() || this.validateSchedule()
      if (error) return this.fail(error)
      this.busy = 'save'
      this.notice = null
      try {
        const config = { ...this.config, timeout: Number(this.config.timeout) }
        const payload = { enabled: this.enabled, expected_version: this.saved.business_version, config }
        if (!this.hasCredentials) Object.assign(payload, this.newCredentials(this.initial))
        const { data } = await saveDingTalkConfig(payload)
        this.applyConfig(data.data)
        this.$message.success(data.message)
      } catch (err) {
        this.fail(err.userMessage || '钉钉配置保存失败，请重试')
      } finally {
        this.busy = ''
      }
    },
    newCredentials({ client_id, client_secret, encryption_password }) {
      return { client_id, client_secret, encryption_password }
    },
    openRotate() {
      this.hideSecrets()
      this.resetRotation()
      this.rotateVisible = true
    },
    resetRotation() {
      this.rotation = emptySecret()
      this.verify = true
      this.rotateError = ''
    },
    async rotate() {
      if (this.locked) return
      this.rotateError = this.validateSecret(this.rotation, true)
      if (this.rotateError) return
      this.busy = 'rotate'
      try {
        const { data } = await rotateDingTalkSecret({
          ...this.newCredentials(this.rotation),
          expected_version: this.saved.business_version,
          verify_before_save: this.verify
        })
        this.publish(data.data)
        this.notice = data.check
        this.rotateVisible = false
        this.$message.success(data.message)
      } catch (err) {
        this.rotateError = err.userMessage || '密钥更新失败，请重试'
      } finally {
        this.busy = ''
      }
    },
    openDecrypt(field) {
      // 同一字段关窗后立即重开也属于新的一次解密，不能复用旧请求的目标对象。
      this.target = { ...field }
      this.decryptVisible = true
    },
    async decrypt(password) {
      const target = this.target
      const response = await decryptDingTalkSecret({ password })
      // 用户可能在请求返回前关窗或切换服务，不能再展示或自动复制旧请求的明文。
      if (!this.decryptVisible || !this.canManage || this._isDestroyed || this.target !== target) {
        throw new Error('解密已取消')
      }
      return response
    },
    hideSecrets() {
      this.revealed = null
      this.decryptVisible = false
      this.target = {}
    },
    async copySecret(field) {
      if (await copyPlainText(this.revealed[field.key])) this.$message.success(field.label + ' 已复制')
      else this.$message.warning('剪贴板不可用，请手动复制')
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped>
.ding-settings {
  --border: #e2ebe6;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  padding: 18px 20px;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: #fff;
  color: var(--text);
  box-shadow: 0 2px 10px rgba(17, 55, 35, .03);
  font-size: 12px;
  line-height: 1.5;
}

.spread {
  justify-content: space-between;
}

.workspace-head {
  align-items: flex-start;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--border);
}

.workspace-head > :first-child {
  flex: 1 1 420px;
}

h2, h3 {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
}

h3 {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
}

h3::before {
  content: "";
  flex: none;
  width: 3px;
  height: 14px;
  background: var(--green);
  border-radius: 2px;
}

.meta {
  margin-top: 5px;
  color: var(--text-sub);
}

.meta b {
  color: #334155;
  font-weight: 500;
}

.actions {
  margin-left: auto;
}

.actions label {
  cursor: pointer;
  color: var(--text-sub);
}

.status::before {
  content: "";
  width: 6px;
  height: 6px;
  background: currentColor;
  border-radius: 50%;
}

.badge.green,
.notice,
.btn.ghost {
  border-color: #c5ead3;
  color: var(--green-hover);
  background: var(--green-soft);
}

.badge.tool,
.rest .badge {
  white-space: normal;
}

.notice {
  padding: 8px 12px;
  border: 1px solid var(--green-border);
  border-radius: 8px;
}

.notice.failure {
  color: #b91c1c;
  background: var(--danger-bg);
  border-color: var(--danger-border);
}

.block {
  background: #fcfefd;
  border: 1px solid var(--border);
  border-radius: 10px;
  padding: 14px 16px;
}

.block-head {
  margin-bottom: 12px;
}

.btn.mini {
  padding: 4px 9px;
}

.form-grid {
  gap: 10px 14px;
}

.form-item,
.parameter,
.rest {
  color: #475569;
  font-size: 12px;
}

.form-item .input {
  width: 100%;
}

.secret-bar {
  padding: 6px 10px;
  min-height: 36px;
  border: 1px solid #d7e3dc;
  border-radius: 7px;
  background: #fff;
}

.secret-bar code {
  flex: 1 1 105px;
  color: #0f172a;
  user-select: all;
  font: 12px/1.5 Consolas, monospace;
}

.parameter .input {
  width: 74px;
  padding: 5px 7px;
}

.season,
.kpi {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 9px;
  padding: 10px 12px;
}

.season strong {
  color: #0f172a;
  font-size: 13px;
}

.season-grid,
.kpis {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px 10px;
}

.season-grid {
  margin-top: 10px;
}

.season-grid .form-item {
  font-size: 11px;
  color: var(--text-sub);
  gap: 3px;
}

.season-grid .input,
.parameter .input {
  font: 13px/1.4 Consolas, monospace;
}

.rest {
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px dashed var(--border);
}

.kpis {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.kpi {
  gap: 4px;
  color: var(--text-sub);
}

.kpi strong {
  color: var(--text);
  font-size: 20px;
  font-variant-numeric: tabular-nums;
}

.positive strong {
  color: var(--green);
}

.pending strong {
  color: #b45309;
}

.skeleton {
  position: relative;
  overflow: hidden;
  height: 76px;
  border-radius: 9px;
  background:
    linear-gradient(#deede5, #deede5) left 14px top 14px / 34% 10px no-repeat,
    linear-gradient(#e7f2ec, #e7f2ec) left 14px bottom 14px / 76% 24px no-repeat,
    #f8fcfa;
}

.skeleton::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(105deg, transparent 15%, rgba(0, 139, 75, .05) 38%, rgba(255, 255, 255, .88) 52%, transparent 80%);
  animation: ding-shimmer 1.4s ease-in-out infinite;
}

@keyframes ding-shimmer {
  from {
    transform: translateX(-100%);
  }
  to {
    transform: translateX(100%);
  }
}

@media (max-width: 1180px) {
  .ding-settings {
    padding: 14px;
  }
}

@media (max-width: 780px) {
  .kpis {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .block {
    padding: 12px;
  }
}

@media (max-width: 480px) {
  .season-grid,
  .kpis {
    grid-template-columns: minmax(0, 1fr);
  }
  .btn {
    max-width: 100%;
    white-space: normal;
  }
}

@media (prefers-reduced-motion: reduce) {
  .skeleton::after {
    animation: none;
    display: none;
  }
}
</style>
