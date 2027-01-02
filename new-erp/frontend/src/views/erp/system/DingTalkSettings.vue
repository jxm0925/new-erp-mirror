<template>
  <section class="mcp-page ding-center" :aria-busy="!!busy">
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
            <h2>钉钉企业应用</h2>
            <span v-if="hasUnsavedChanges" class="badge amber">未保存</span>
            <span class="badge status" :class="saved.enabled ? 'green' : 'slate'">{{ saved.enabled ? '已启用' : '未启用' }}</span>
            <span class="badge slate">考勤底座</span>
            <span v-if="orgSyncEnabled" class="badge slate">通讯录同步</span>
            <span v-if="canFinance" class="badge slate">报销/付款实时同步</span>
          </div>
          <div class="inline meta">
            <span :title="saved.last_check_message">最近检测：<b :class="{ connected: verified }">{{ lastCheck }}</b></span>
            <span>连接版本 v{{ saved.versions.connection }}</span>
            <span>更新人：{{ saved.updated_by_name || '—' }}</span>
          </div>
        </div>
        <div class="inline actions">
          <label v-if="canManage" class="inline">
            {{ enabled ? '已启用' : '未启用' }}{{ enabled !== saved.enabled ? '（待保存）' : '' }}
            <span class="switch">
              <input v-model="enabled" type="checkbox" role="switch" aria-label="启用钉钉企业应用" :aria-checked="String(enabled)" :disabled="!!busy" @change="switchTab('connection')">
              <span class="slider"></span>
            </span>
          </label>
          <button v-if="canManage" class="btn" :disabled="!!busy" @click="checkConnection">
            {{ busy === 'check' ? '检测中…' : '连通性检测' }}
          </button>
          <button v-if="canSaveAny" type="button" class="btn btn-primary" :disabled="!!busy" @click="saveAll">
            {{ busy === 'save' ? '保存中…' : '保存配置' }}
          </button>
        </div>
      </header>

      <div class="readiness-bar" :class="{ compact: !canFinance }" aria-label="钉钉集成就绪检查">
        <button v-for="(step, index) in steps" :key="step.name" type="button" class="ready-step"
          :class="step.ready ? 'ok' : 'warn'" @click="switchTab(step.tab, step.anchor)">
          <span>
            <span class="ready-kicker"><b>{{ index + 1 }}</b>{{ step.name }}</span>
            <strong :class="{ connected: step.anchor === 'credentials' && step.ready }">{{ step.text }}</strong>
            <small v-if="step.status" :class="{ connected: step.tab === 'payment' && streamOnline }">{{ step.status }}</small>
          </span>
          <i class="el-icon-arrow-right"></i>
        </button>
      </div>
      <div class="inline spread tabs-bar">
        <div class="inline tabs-list" role="tablist" aria-label="钉钉配置">
          <button v-for="item in tabs" :key="item.key" type="button" class="tab-btn" role="tab"
            :aria-selected="tab === item.key" :class="{ active: tab === item.key }" @click="switchTab(item.key)">
            {{ item.label }}
            <span class="tab-count" :class="{ warn: item.warn }">{{ item.status }}</span>
          </button>
        </div>
        <span v-if="canSaveAny" class="sub-text">修改后点击右上角「保存配置」，仅提交有变动的模块</span>
      </div>
      <div v-if="notice" class="inline spread notice config-notice mcp-reveal" :class="{ failure: !notice.ok }" role="status">
        <span><i :class="notice.ok ? 'el-icon-circle-check' : 'el-icon-warning-outline'"></i> {{ notice.message }}</span>
        <button class="link-btn" :class="{ danger: !notice.ok }" @click="notice = null">关闭</button>
      </div>

      <section v-show="tab === 'connection'" class="tab-body">
        <section ref="credentials" class="block">
          <div class="inline spread block-head">
            <div class="inline">
              <h3>企业内部应用凭证</h3>
              <span v-if="canFinance" class="sub-text">全公司考勤、报销付款共用同一套钉钉应用</span>
            </div>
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
          <div class="inline block-foot">
            <label class="inline parameter">接口请求超时
              <input v-model.trim="timeout" class="input" type="number" min="5" max="30" step="1" :disabled="locked">
              秒（5～30）
            </label>
            <label v-if="canManage && !hasCredentials" class="inline parameter">
              <input v-model="verifyInitial" type="checkbox" :disabled="locked"> 保存前先检测连通性
            </label>
          </div>
        </section>

        <section ref="staff" class="block">
          <div class="inline spread block-head">
            <div class="inline">
              <h3>ERP 员工 ↔ 钉钉账号映射</h3>
              <span v-if="canFinance" class="badge green">考勤与付款共用</span>
            </div>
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
          <div v-if="!summary.bound_count" class="inline spread notice amber unbound">
            <span>尚未绑定员工钉钉账号。{{ !saved.enabled ? '请先启用钉钉企业应用。' : canManage ?
              '请按姓名匹配后确认员工映射。' : '请联系管理员匹配员工账号。' }}</span>
            <button v-if="canManage" type="button" class="btn mini btn-primary" :disabled="!saved.enabled || !!busy"
              @click="$refs.bindings.open('match')">立即自动匹配</button>
          </div>
          <div class="kpis" aria-live="polite">
            <div v-for="item in metrics" :key="item.key" class="inline spread kpi" :class="item.tone">
              <span>{{ item.label }}</span>
              <strong>{{ summary[item.key] }}</strong>
            </div>
          </div>
        </section>

        <ding-talk-org-sync ref="orgSync" :settings="saved.config.org_sync" :version="saved.versions.org_sync"
          :status="saved.org_sync_status" :stream-online="streamOnline" :enabled="saved.enabled"
          :can-manage="canManageOrgSync" :busy="!!busy" :connection-changed="orgConnectionChanged"
          @dirty="orgSyncDirty = $event" @saving="busy = $event ? 'org_sync' : ''"
          @updated="applyConfig($event, 'org_sync')" @denied="saved.can_manage_org_sync = false" />
      </section>

      <ding-talk-attendance-sync ref="attendance" v-show="tab === 'attendance'" :key="appRevision"
        :active="active && tab === 'attendance'"
        :saved-codes="saved.config.attendance_process_codes" :enabled="saved.enabled" :can-manage="canManage"
        :connection-version="saved.versions.connection"
        :busy="!!busy" @calendar="$emit('select-service', 'attendance_calendar')"
        @dirty="attendanceDirty = $event" @templates-loaded="refreshCheck" />
      <ding-talk-payment-sync v-if="canFinance && paymentOpened" v-show="tab === 'payment'" ref="payment"
        :active="active && tab === 'payment'" :enabled="saved.enabled" :version="saved.versions.payment"
        :connection-version="saved.versions.connection"
        :status="saved.stream_status" :busy="!!busy" @updated="paymentUpdated" @denied="saved.payment_summary = null"
        @dirty="paymentDirty = $event" @templates-loaded="refreshCheck" />

      <ding-talk-binding-dialog ref="bindings" :can-manage="canManage" :enabled="saved.enabled"
        :summary="summary" @changed="refreshSummary" />

      <secret-decrypt-dialog v-if="canManage && decryptVisible" class="mcp-dialog" :visible.sync="decryptVisible" service-name="钉钉企业应用"
        :target-key="target.key" :target-label="target.label" :masked-preview="saved.credentials[target.key + '_masked']"
        :fields="credentialFields" :decrypt-fn="decrypt" @decrypted="revealed = $event" />

      <el-dialog v-if="canManage" class="mcp-dialog" title="更换钉钉应用密钥" append-to-body width="560px" top="0"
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
        <p class="sub-text">切换至不同的应用将清空考勤审批流程码和自动建号初始密码，并关闭付款审批同步及通讯录入离职自动同步。</p>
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
import DingTalkAttendanceSync from './DingTalkAttendanceSync.vue'
import DingTalkOrgSync from './DingTalkOrgSync.vue'
import DingTalkPaymentSync from './DingTalkPaymentSync.vue'
import { getDingTalkConfig, saveDingTalkConnection, saveDingTalkAttendance, rotateDingTalkSecret, checkDingTalkConnection, decryptDingTalkSecret } from '@/api/erp/thirdPartyService'

const credentialFields = [
  { key: 'client_id', label: 'Client ID (AppKey)', type: 'text', max: 128, placeholder: '企业内部应用 Client ID' },
  { key: 'client_secret', label: 'Client Secret (AppSecret)', type: 'password', max: 256, placeholder: '对应的 Client Secret' }
]
const secretFields = [
  ...credentialFields,
  { key: 'encryption_password', label: '密钥加密密码', type: 'password', max: 128, placeholder: '4～128 位，解密复制时使用' },
  { key: 'confirm', label: '确认密码', type: 'password', max: 128, placeholder: '请再次输入加密密码' }
]
const emptySecret = () => ({ client_id: '', client_secret: '', encryption_password: '', confirm: '' })

export default {
  name: 'DingTalkSettings',
  components: { DingTalkBindingDialog, SecretDecryptDialog, DingTalkAttendanceSync, DingTalkPaymentSync, DingTalkOrgSync },
  props: { canManage: Boolean, active: Boolean },
  data() {
    return {
      tab: 'connection', paymentOpened: false, paymentDirty: false, attendanceDirty: false, orgSyncDirty: false, appRevision: 0,
      orgConnectionChanged: false,
      saved: null, enabled: false, timeout: '', busy: '', loadError: '', notice: null, summaryRequest: 0,
      credentialFields, secretFields, initial: emptySecret(), verifyInitial: true, rotation: emptySecret(),
      rotateVisible: false, rotateError: '', verify: true, decryptVisible: false, target: {}, revealed: null,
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
    verified() {
      return this.hasCredentials && this.saved.last_check_status === 'ok'
    },
    credentialStatus() {
      const state = !this.hasCredentials ? '未配置' : this.verified ? '已连通'
        : this.saved.last_check_status === 'failed' ? '连接异常' : '待检测'
      return [state, this.saved.credentials.client_id_masked].filter(Boolean).join(' · ')
    },
    lastCheck() {
      if (this.verified) return [this.credentialStatus, this.saved.last_checked_at].filter(Boolean).join(' · ')
      return this.saved.last_checked_at ? this.saved.last_checked_at + ' 失败' : '尚未检测'
    },
    canFinance() {
      return !!this.saved?.payment_summary && this.$can('finance.payment_request.view') &&
        this.$can('finance.payment_request.dingtalk_sync')
    },
    canManageOrgSync() {
      return this.canManage && !!this.saved?.can_manage_org_sync
    },
    canSaveAny() {
      return this.canManage || this.canManageOrgSync || this.canFinance
    },
    hasUnsavedChanges() {
      return this.connectionDirty || this.orgSyncDirty || this.attendanceDirty || this.paymentDirty
    },
    orgSyncEnabled() {
      const settings = this.saved?.config.org_sync
      return !!(settings?.auto_create_enabled || settings?.auto_disable_enabled)
    },
    streamOnline() {
      return !!this.saved.stream_status?.connected
    },
    connectionDirty() {
      return !!this.saved && (this.enabled !== this.saved.enabled || Number(this.timeout) !== Number(this.saved.config.timeout) ||
        Object.values(this.initial).some(Boolean))
    },
    attendanceCount() {
      return Object.values(this.saved.config.attendance_process_codes).filter(Boolean).length
    },
    steps() {
      const { bound_count, total_staff } = this.summary
      const { payment_summary } = this.saved
      const steps = [
        { tab: 'connection', anchor: 'credentials', name: '应用凭据', ready: this.verified, text: this.credentialStatus },
        { tab: 'connection', anchor: 'staff', name: '员工账号映射', ready: bound_count > 0,
          text: '已绑定 ' + bound_count + ' / ' + total_staff + ' 人',
          status: bound_count === 0 && this.canManage ? '点击去自动匹配' : '' },
        { tab: 'attendance', name: '考勤审批同步', ready: this.attendanceCount === 5,
          text: '已配 ' + this.attendanceCount + ' / 5 类模板' }
      ]
      if (this.canFinance) steps.push({
        tab: 'payment', name: '报销 / 付款同步', ready: payment_summary.ready && this.streamOnline,
        text: (payment_summary.enabled ? '已启用' : '未启用') + ' · ' + payment_summary.template_count + ' 个模板',
        status: this.streamOnline ? 'Stream 实时推送在线' : 'Stream 实时推送离线'
      })
      return steps
    },
    tabs() {
      const { bound_count, total_staff } = this.summary
      const pending = this.connectionDirty || this.orgSyncDirty
      const tabs = [
        { key: 'connection', label: '连接与人员', status: pending ? '待保存' : bound_count + '/' + total_staff,
          warn: pending || !bound_count },
        { key: 'attendance', label: '考勤同步', status: this.attendanceDirty ? '待保存' : this.attendanceCount + '/5',
          warn: this.attendanceDirty || this.attendanceCount < 5 }
      ]
      if (this.canFinance) {
        const payment = this.saved.payment_summary
        tabs.push({ key: 'payment', label: '报销与付款同步', warn: this.paymentDirty || !payment.ready,
          status: this.paymentDirty ? '待保存' : payment.enabled ? payment.template_count + ' 模板' : '未启用' })
      }
      return tabs
    }
  },
  created() {
    this.load()
  },
  mounted() { this.watchStream() },
  activated() { this.watchStream() },
  deactivated() {
    clearInterval(this._heartbeat)
    this.hideSecrets()
  },
  beforeDestroy() { clearInterval(this._heartbeat) },
  watch: {
    active(value) {
      this.watchStream()
      if (value && this.saved && !this.busy) this.refreshSummary({ fromTab: true })
    },
    canFinance(value) {
      if (value) return
      if (this.tab === 'payment') this.tab = 'connection'
      this.paymentOpened = false
    },
    paymentOpened(value) {
      if (!value) this.paymentDirty = false
    },
    canManage(allowed) {
      if (allowed) return
      if (this.saved) this.resetConnection()
      this.rotateVisible = false
      this.resetRotation()
    }
  },
  methods: {
    switchTab(tab, anchor) {
      if (tab === 'payment') {
        if (!this.canFinance) return
        this.paymentOpened = true
      }
      if (tab !== 'connection') this.hideSecrets()
      this.tab = tab
      if (anchor) this.$nextTick(() => {
        const target = this.$refs[anchor]
        const element = target?.$el || target
        element?.scrollIntoView({ block: 'nearest' })
      })
    },
    watchStream() {
      clearInterval(this._heartbeat)
      if (!this.active) return
      this._heartbeat = setInterval(() => {
        const watch = this.canFinance || this.canManageOrgSync || this.orgSyncEnabled || (this.saved?.enabled && !this.verified)
        if (watch && !document.hidden && !this.busy && !this._summaryLoading) {
          this.refreshSummary({ heartbeat: true })
        }
      }, 30000)
    },
    hasDraft() {
      return this.hasUnsavedChanges || (this.rotateVisible && Object.values(this.rotation).some(Boolean))
    },
    async confirmLeave() {
      if (['save', 'rotate', 'org_sync'].includes(this.busy)) {
        this.$message.info('正在保存钉钉配置，请稍后再离开')
        return false
      }
      if (this.hasDraft()) {
        try {
          await this.$confirm('钉钉企业应用尚有未保存的修改，是否放弃？', '放弃修改？', {
            type: 'warning', confirmButtonText: '放弃修改', cancelButtonText: '继续编辑'
          })
        } catch { return false }
        this.resetConnection()
        this.$refs.orgSync?.reset()
        this.$refs.attendance?.reset()
        this.paymentOpened = false
        this.tab = 'connection'
      }
      this.hideSecrets()
      this.rotateVisible = false
      return true
    },
    publish(data, connectionChanged = false) {
      this.summaryRequest++
      this.orgConnectionChanged = connectionChanged
      this.saved = data
      this.$emit('state', { configured: data.configured, enabled: data.enabled, binding_summary: data.binding_summary })
    },
    resetConnection() {
      this.enabled = this.saved.enabled
      this.timeout = this.saved.config.timeout
      this.initial = emptySecret()
      this.verifyInitial = true
      this.hideSecrets()
    },
    applyConfig(data, domain = 'load') {
      // 连接和考勤的原版本由父组件保留。通讯录和付款各自持有草稿版本，
      // 需要收到最新版本才能显示冲突，但不能用它替换提交时的子版本。
      const old = this.saved
      const preserveConnection = !['load', 'connection'].includes(domain) && this.connectionDirty
      const connectionChanged = preserveConnection && data.versions.connection !== old.versions.connection
      if (old && domain !== 'load') {
        if (domain !== 'attendance' && (this.attendanceDirty || old.versions.attendance === data.versions.attendance)) {
          data.config.attendance_process_codes = old.config.attendance_process_codes
          data.versions.attendance = old.versions.attendance
        }
        if (preserveConnection) {
          if (connectionChanged) Object.assign(data, this.checkFields(old), { org_sync_status: null })
          data.versions.connection = old.versions.connection
          data.config.timeout = old.config.timeout
          data.enabled = old.enabled
          data.credentials = old.credentials
        }
      }
      this.publish(data, connectionChanged)
      if (!preserveConnection) this.resetConnection()
    },
    paymentUpdated({ payment_sync, payment_version, ready, stream_status }) {
      if (!this.canFinance || payment_version < this.saved.versions.payment) return
      this.summaryRequest++
      this.saved.payment_summary = { enabled: payment_sync.enabled, template_count: payment_sync.process_codes.length, ready }
      this.saved.stream_status = stream_status
      this.saved.versions.payment = payment_version
    },
    async load() {
      if (this.busy) return
      this.busy = 'load'
      this.paymentDirty = false
      this.summaryRequest++
      this.notice = null
      this.hideSecrets()
      try {
        const { data } = await getDingTalkConfig()
        this.applyConfig(data.data)
        this.attendanceDirty = false
        this.orgSyncDirty = false
      } catch (err) {
        this.loadError = err.userMessage || '钉钉配置加载失败，请重试'
        this.saved = null
        this.$emit('state', { error: true })
      } finally {
        this.busy = ''
      }
    },
    checkFields({ last_check_status, last_check_message, last_checked_at }) {
      return { last_check_status, last_check_message, last_checked_at }
    },
    refreshCheck() {
      // 模板可能直接命中缓存，只有服务端确认过的同版本凭据才能显示已连通。
      if (this.active && !this.busy && !this.verified) this.refreshSummary({ heartbeat: true })
    },
    async refreshSummary({ fromTab = false, heartbeat = false } = {}) {
      if ((fromTab || heartbeat) && this._summaryLoading) return
      const request = ++this.summaryRequest
      this._summaryLoading = request
      try {
        const { data } = await getDingTalkConfig()
        if (request !== this.summaryRequest || this._isDestroyed || this.busy) return
        const sameConnection = data.data.versions.connection === this.saved.versions.connection
        if (this.rotateVisible || this.decryptVisible || this.revealed || this.$refs.bindings?.visible || (heartbeat && sameConnection)) {
          // 只把同一连接的通讯录状态合并到当前应用。保留中的草稿由子组件独立持有编辑前的版本。
          this.publish({
            ...this.saved,
            ...(sameConnection ? this.checkFields(data.data) : {}),
            binding_summary: data.data.binding_summary, payment_summary: data.data.payment_summary,
            stream_status: data.data.stream_status, can_manage_org_sync: data.data.can_manage_org_sync,
            org_sync_status: sameConnection ? data.data.org_sync_status : null,
            config: { ...this.saved.config, org_sync: data.data.config.org_sync },
            versions: { ...this.saved.versions, payment: data.data.versions.payment, org_sync: data.data.versions.org_sync }
          }, !sameConnection)
          return
        }
        this.applyConfig(data.data, 'refresh')
      } catch {
        if (request === this.summaryRequest && !heartbeat) this.$message.warning(fromTab ? '钉钉配置刷新失败' : '映射已更新，人数刷新失败，请刷新配置')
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
      const timeout = Number(this.timeout)
      if (!Number.isInteger(timeout) || timeout < 5 || timeout > 30) return '请求超时须为 5～30 秒的整数'
    },
    async checkConnection() {
      if (this.locked) return
      const error = this.validateTimeout() || (!this.hasCredentials && this.validateSecret(this.initial, false))
      if (error) return this.fail(error)
      this.busy = 'check'
      this.notice = null
      try {
        const payload = { timeout: Number(this.timeout) }
        if (!this.hasCredentials) {
          payload.client_id = this.initial.client_id
          payload.client_secret = this.initial.client_secret
        }
        const { data } = await checkDingTalkConnection(payload)
        if (data.data.versions.connection !== this.saved.versions.connection) return this.fail('连接设置已更新，请刷新后重新检测')
        this.applyConfig(data.data, 'check')
        this.notice = data.check
      } catch (err) {
        this.fail(err.userMessage || '连通性检测失败，请重试')
      } finally {
        this.busy = ''
      }
    },
    prepareConnection() {
      const error = (!this.hasCredentials && this.validateSecret(this.initial, true)) || this.validateTimeout()
      if (error) return { error }
      const payload = { enabled: this.enabled, expected_version: this.saved.versions.connection, timeout: Number(this.timeout) }
      if (!this.hasCredentials) {
        Object.assign(payload, this.newCredentials(this.initial), { verify_before_save: this.verifyInitial })
      }
      return { payload }
    },
    showSaveError(domain, message) {
      if (domain === 'org_sync' && this.canManageOrgSync) {
        this.$refs.orgSync.error = message
        this.switchTab('connection', 'orgSync')
        return
      }
      const tab = domain === 'org_sync' || (domain === 'payment' && !this.canFinance) ? 'connection' : domain
      this.switchTab(tab)
      if (tab !== 'payment' || !this.$refs.payment?.failure) this.fail(message)
    },
    reportSaveFailure({ domain, label }, completed, message) {
      this.showSaveError(domain, message)
      const prefix = completed.length ? '已保存' + completed.join('、') + '，但' : ''
      this.$message.error(prefix + label + '保存失败：' + message)
    },
    async saveAll() {
      if (this.busy || !this.canSaveAny) return
      if (!this.hasUnsavedChanges) return this.$message.info('当前配置没有改动')
      this.notice = null
      // 每个草稿先完成校验并固定自己的子版本。后续全量响应只更新基线，不重新从页面取提交值。
      const jobs = []
      if (this.connectionDirty && this.canManage) {
        const { payload, error } = this.prepareConnection()
        if (error) return this.showSaveError('connection', error)
        jobs.push({ domain: 'connection', label: '连接设置', payload })
      }
      if (this.orgSyncDirty && this.canManageOrgSync) {
        const { payload, error } = this.$refs.orgSync.prepareSave()
        if (error) return this.showSaveError('org_sync', error)
        jobs.push({ domain: 'org_sync', label: '通讯录同步', payload })
      }
      if (this.attendanceDirty && this.canManage) {
        const { payload, error } = this.$refs.attendance.prepareSave()
        if (error) return this.showSaveError('attendance', error)
        payload.expected_version = this.saved.versions.attendance
        jobs.push({ domain: 'attendance', label: '考勤同步', payload })
      }
      if (this.paymentDirty && this.canFinance) {
        const { payload, error } = this.$refs.payment.prepareSave()
        if (error) return this.showSaveError('payment', error)
        jobs.push({ domain: 'payment', label: '付款同步', payload })
      }
      if (!jobs.length) return this.$message.warning('当前没有权限保存这些修改')

      this.busy = 'save'
      const completed = []
      let message
      try {
        for (const job of jobs) {
          // 上一步响应可能收回后续模块权限。已完成的独立写入不可回滚，也不能自动重试。
          const { domain, label, payload } = job
          const allowed = domain === 'org_sync' ? this.canManageOrgSync : domain === 'payment' ? this.canFinance : this.canManage
          if (!allowed) return this.reportSaveFailure(job, completed, '权限已变更，请刷新后重试。')
          try {
            message = await this.saveDomain(domain, payload)
          } catch (err) {
            return this.reportSaveFailure(job, completed, err.userMessage || '请求失败，请稍后重试')
          }
          completed.push(label)
          if (domain === 'connection' && payload.client_id && this.saved.versions.connection === payload.expected_version + 1) {
            const org = jobs.find(item => item.domain === 'org_sync')
            if (org && this.canManageOrgSync) this.$refs.orgSync.acceptInitialConnection(org.payload)
          }
        }
        this.$message.success(completed.length === 1 ? message || completed[0] + '已保存' : '已保存 ' + completed.length + ' 项钉钉配置')
      } finally {
        this.busy = ''
      }
    },
    async saveDomain(domain, payload) {
      if (domain === 'org_sync') return this.$refs.orgSync.save(payload)
      if (domain === 'payment') return this.$refs.payment.save(payload)
      const save = domain === 'connection' ? saveDingTalkConnection : saveDingTalkAttendance
      const { data } = await save(payload)
      this.applyConfig(data.data, domain)
      await this.$nextTick()
      return data.message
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
          connection_version: this.saved.versions.connection,
          verify_before_save: this.verify
        })
        // 更换应用后必须连同旧应用拉取过的模板列表和未提交的编码一起丢弃。
        if (data.application_changed) {
          this.appRevision++
          this.attendanceDirty = false
          this.paymentOpened = false
        } else {
          data.data.config.attendance_process_codes = this.saved.config.attendance_process_codes
          data.data.versions.attendance = this.saved.versions.attendance
        }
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
<style scoped src="./dingTalkPanels.css"></style>
<style scoped>
.workspace-head .actions {
  justify-content: flex-end;
}

.readiness-bar {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
  padding: 14px var(--inset);
  border-bottom: 1px solid var(--border);
  background: #f8fafc;
}

.readiness-bar.compact {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.ready-step {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  padding: 10px 12px;
  border: 1px solid var(--green-border);
  border-radius: 9px;
  text-align: left;
  font: inherit;
  color: #0f172a;
  background: #fbfefc;
}

.ready-step.warn {
  border-color: var(--amber-border);
  background: #fffdf5;
  color: var(--amber-text);
}

.ready-step:hover {
  border-color: var(--green);
  box-shadow: 0 2px 6px rgba(0, 139, 75, .07);
}

.ready-kicker {
  display: flex;
  align-items: center;
  gap: 6px;
  color: var(--text-sub);
  font-size: 12px;
}

.ready-kicker b {
  display: grid;
  place-items: center;
  flex: none;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #dcfce7;
  color: var(--green-hover);
  font-size: 11px;
}

.ready-step i {
  color: #94a3b8;
  flex: none;
}

.ready-step strong,
.ready-step small {
  display: block;
  margin-top: 3px;
}

.ready-step small {
  color: #b45309;
}

.meta b.connected,
.ready-step .connected {
  color: #008b4b;
}

.tabs-bar {
  padding: 0 var(--inset);
  border-bottom: 1px solid var(--border);
  gap: 0 8px;
}

.tabs-bar .sub-text {
  padding: 6px 0;
}

.tabs-list {
  gap: 0 22px;
}

.tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 13px 2px 10px;
  border: 0;
  border-bottom: 3px solid transparent;
  background: transparent;
  font: inherit;
  font-size: 14px;
  font-weight: 500;
  color: var(--text-sub);
}

.tab-btn:hover,
.tab-btn.active {
  color: #008b4b;
}

.tab-btn.active {
  border-color: #008b4b;
  font-weight: 600;
}

.tab-count {
  padding: 1px 7px;
  border-radius: 999px;
  color: #475569;
  background: #f1f5f9;
  font-size: 11px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.tab-btn.active .tab-count {
  background: #eaf7ef;
  color: var(--green-hover);
}

.ready-step.warn b,
.tab-btn .tab-count.warn {
  background: #fef3c7;
  color: #b45309;
}

.config-notice {
  margin: 12px var(--inset) 0;
}

.unbound {
  margin-bottom: 12px;
}

.secret-bar {
  padding: 6px 10px;
  min-height: 36px;
  border: 1px solid #d7e3dc;
  border-radius: 7px;
  background: #fcfefd;
}

.secret-bar code {
  flex: 1 1 105px;
  color: #0f172a;
  user-select: all;
  font: 12px/1.5 Consolas, monospace;
}

.kpis {
  display: grid;
  gap: 10px;
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.kpi {
  background: #f8fafc;
  border: 1px solid var(--border);
  border-radius: 9px;
  padding: 12px 14px;
  font-size: 12px;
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

@media (max-width: 1180px) {
  .readiness-bar {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .kpis {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .tabs-list {
    gap: 0 10px;
  }
  .tab-btn {
    font-size: 13px;
    gap: 4px;
  }
}

@media (max-width: 560px) {
  .readiness-bar,
  .readiness-bar.compact,
  .kpis {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
