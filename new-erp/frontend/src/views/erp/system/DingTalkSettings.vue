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
          <h3>考勤审批流程码</h3>
          <span class="sub-text">均为选填，留空则不同步该类审批</span>
        </div>
        <div class="form-grid approval-grid">
          <label v-for="(label, key) in approvalTypes" :key="key" class="form-item">
            {{ label }}
            <input v-model.trim="config.attendance_process_codes[key]" class="input" placeholder="PROC- 开头的流程码"
              :disabled="locked" spellcheck="false" autocomplete="off" @input="notice = null">
          </label>
        </div>
      </section>

      <section class="block">
        <div class="inline spread block-head">
          <div class="inline">
            <h3>标准作息参数</h3>
            <div class="segmented" role="group" aria-label="作息模式">
              <button v-for="(label, key) in modes" :key="key" type="button" :disabled="locked"
                :class="{ active: config.schedule_mode === key }" :aria-pressed="config.schedule_mode === key"
                @click="config.schedule_mode = key">{{ label }}</button>
            </div>
          </div>
          <div class="inline">
            <label class="inline parameter">每日标准工时
              <input v-model.trim="config.standard_work_hours" class="input" type="number" min="0" max="24" step="0.1" :disabled="locked"> 小时
            </label>
            <label class="inline parameter">请求超时
              <input v-model.trim="config.timeout" class="input" type="number" min="5" max="30" step="1" :disabled="locked"> 秒
            </label>
          </div>
        </div>
        <div class="form-grid" :class="{ annual: allYear }">
          <article v-for="season in seasons" :key="season.key" class="season">
            <div class="inline spread">
              <strong>{{ season.label }}{{ seasonRange(season.key) }}</strong>
              <span v-if="scheduleChanged" class="badge slate">待保存</span>
              <span v-else-if="currentSeason === season.key" class="badge green status">当前生效</span>
              <span v-else class="badge slate">按期切换</span>
            </div>
            <div class="season-grid">
              <label v-if="!allYear" class="form-item">启用日期（月-日）
                <input v-model.trim="config[season.key].start_mmdd" class="input" placeholder="MM-DD" maxlength="5" :disabled="locked">
              </label>
              <label class="form-item lunch">午休时长（小时）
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
              <button v-for="(label, key) in policies" :key="key" type="button" :disabled="locked"
                :class="{ active: config.rest_policy === key }" :aria-pressed="config.rest_policy === key"
                @click="config.rest_policy = key">{{ label }}</button>
            </div>
          </div>
          <button v-if="$can('attendance.view')" type="button" class="btn ghost attendance-link"
            :disabled="!!busy" @click="$router.push('/hr/attendance')">
            <i class="el-icon-date"></i> 前往考勤与排班 <i class="el-icon-arrow-right"></i>
          </button>
        </div>
        <div v-if="config.rest_policy === 'single_double'" class="inline alternate">
          <label class="inline">双休基准周日期
            <input v-model="config.alternate_base_date" class="input" type="date" required :disabled="locked">
          </label>
          <span class="sub-text">所选日期所在周双休，前后相邻周仅周日休息。每周从周一开始。</span>
        </div>
        <div v-if="config.rest_policy === 'custom_weekly'" class="inline alternate">
          <div class="inline weekday-pills" role="group" aria-label="每周休息日">
            <button v-for="(label, index) in week" :key="label" type="button"
              :class="{ active: config.rest_weekdays.includes(index + 1) }"
              :aria-pressed="config.rest_weekdays.includes(index + 1)"
              :disabled="locked || (config.rest_weekdays.length >= 6 && !config.rest_weekdays.includes(index + 1))"
              @click="toggleWeekday(index + 1)">{{ label }}</button>
          </div>
          <span class="sub-text">{{ config.rest_weekdays.length ? '每周最多休息 6 天' : '无固定周休' }}</span>
        </div>
        <article class="calendar-settings">
          <div class="inline spread">
            <strong>中国法定节假日与公司放假/调休</strong>
            <span v-if="calendarChanged" class="badge slate">待保存</span>
          </div>
          <label class="inline">
            <span class="switch">
              <input v-model="config.statutory_holidays_enabled" type="checkbox" role="switch"
                :aria-checked="String(config.statutory_holidays_enabled)" :disabled="locked">
              <span class="slider"></span>
            </span>
            自动启用中国法定节假日（不含调休拼假）
          </label>
          <p class="sub-text">按现行《全国年节及纪念日放假办法》，2025 年起全年 13 天，元旦 1 天、春节 4 天、清明 1 天、劳动节 2 天、端午 1 天、中秋 1 天、国庆节 3 天。部门可单独调整。</p>
          <div class="inline spread">
            <div class="inline">
              <b>法定节假日年度预览</b>
              <span class="sub-text">{{ config.statutory_holidays_enabled ? '同日重合仅显示一次' : '仅供预览，未自动放假' }}</span>
            </div>
            <div class="segmented" role="group" aria-label="预览年份">
              <button v-for="year in previewYears" :key="year" type="button" :class="{ active: previewYear === year }"
                :aria-pressed="previewYear === year" @click="loadHolidays(year)">{{ year }} 年</button>
            </div>
          </div>
          <div v-if="previewError" class="inline" role="alert">
            <span class="error-text">{{ previewError }}</span>
            <button type="button" class="link-btn" @click="loadHolidays(previewYear)">重试</button>
          </div>
          <div v-else-if="previewLoading" class="sub-text" role="status">正在读取 {{ previewYear }} 年节假日…</div>
          <div v-else class="holiday-grid" aria-live="polite">
            <div v-for="day in statutoryHolidays" :key="day.date" class="holiday-chip">
              <span>{{ day.date.slice(5) }} {{ week[day.weekday - 1] }}</span>
              <b>{{ day.name }}</b>
            </div>
          </div>
          <div class="inline company-title">
            <b>公司级额外放假与统一调休</b>
            <span class="sub-text">全公司生效，部门可单独覆盖。每类最多 365 条，同一日期只能设置一次。</span>
          </div>
          <p v-if="canEditDates" class="sub-text">结束日留空只添加一天，填写结束日可批量添加连续多天，单次最多 62 天。</p>
          <div v-for="group in companyDates" :key="group.key" class="date-group">
            <div class="inline">
              <span class="date-label">{{ group.label }}</span>
              <template v-if="canEditDates">
                <div class="inline date-range">
                  <input v-model="group.date" type="date" class="input" :aria-label="group.label + '开始日'" :disabled="locked"
                    min="0001-01-01" max="9999-12-31">
                  <label class="inline date-end" title="至（可选结束日，批量添加连续多天）">
                    至（可选）
                    <input v-model="group.endDate" type="date" class="input" :aria-label="group.label + '结束日（可选）'"
                      :disabled="locked" :min="group.date || '0001-01-01'" max="9999-12-31"
                      @input="group.invalidEnd = $event.target.validity.badInput">
                  </label>
                </div>
                <div class="inline date-actions">
                  <input v-if="group.key === 'company_holidays'" v-model.trim="holidayName" class="input holiday-name"
                    aria-label="放假名称" placeholder="放假名称，留空为公司放假" maxlength="40" :disabled="locked"
                    @keydown.enter.prevent="addDate(group)">
                  <button type="button" class="btn ghost" :aria-label="'添加' + group.label" :disabled="locked || !group.date"
                    @click="addDate(group)"><i class="el-icon-plus"></i> 添加</button>
                </div>
              </template>
              <span v-else-if="!config[group.key].length" class="sub-text">未设置</span>
            </div>
            <div v-if="config[group.key].length" class="inline date-list">
              <span v-for="(entry, index) in config[group.key]" :key="entry.date || entry" class="date-tag" :class="group.key">
                <span>{{ entry.date || entry }} {{ entry.name || '' }}</span>
                <button v-if="canEditDates" type="button" class="el-icon-close" :disabled="locked"
                  :aria-label="'移除' + group.label + (entry.date || entry)" @click="config[group.key].splice(index, 1)"></button>
              </span>
            </div>
          </div>
        </article>
        <label class="form-item template-keywords">
          值班模板推荐部门
          <input v-model="config.duty_template_keywords" class="input" placeholder="部门名称关键词，以逗号分隔"
            :disabled="locked" autocomplete="off">
          <small>部门名称包含任一关键词时推荐值班模板，留空则统一推荐公司作息。已保存的部门规则不变。</small>
        </label>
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
        <p class="sub-text">切换至不同的应用将清空考勤审批流程码，并关闭付款审批同步。</p>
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
import { getDingTalkConfig, getDingTalkHolidays, saveDingTalkConfig, rotateDingTalkSecret, checkDingTalkConnection, decryptDingTalkSecret } from '@/api/erp/thirdPartyService'
import { approvalTypes, today } from '../hr/attendance/records'
import { activeSeason, restPolicyLabels, seasonLabels, week } from '../hr/attendance/schedule'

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
const validCalendarDate = day => /^(?!0000)\d{4}-\d{2}-\d{2}$/.test(day) && Number.isFinite(Date.parse(day)) &&
  new Date(day).toISOString().slice(0, 10) === day
const validDate = mmdd => validCalendarDate('2000-' + mmdd)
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
      approvalTypes,
      modes: { seasonal: '冬夏令时', all_year: '全年单一作息' },
      policies: restPolicyLabels,
      week,
      previewYear: Number(today().slice(0, 4)), previewRequest: 0, previewLoading: false, previewError: '', statutoryHolidays: [],
      holidayName: '',
      companyDates: [
        { key: 'company_holidays', label: '公司额外放假日', date: '', endDate: '', invalidEnd: false },
        { key: 'company_rest_days', label: '公司统一调休休息日', date: '', endDate: '', invalidEnd: false },
        { key: 'company_workdays', label: '公司统一调休上班日', date: '', endDate: '', invalidEnd: false }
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
    allYear() {
      return this.config.schedule_mode === 'all_year'
    },
    seasons() {
      const keys = this.allYear ? ['standard'] : ['winter', 'summer']
      return keys.map(key => ({ key, label: seasonLabels[key] }))
    },
    currentSeason() {
      return activeSeason(this.saved.config, today())
    },
    previewYears() {
      const center = Math.max(1902, Math.min(2098, this.previewYear))
      return [center - 1, center, center + 1]
    },
    canEditDates() {
      return this.canManage && this.saved?.can_manage_company_calendar === true
    },
    pendingDate() {
      return this.companyDates.some(group => group.date || group.endDate || group.invalidEnd) || !!this.holidayName
    },
    calendarChanged() {
      const keys = ['rest_policy', 'rest_weekdays', 'alternate_base_date', 'statutory_holidays_enabled',
        ...this.companyDates.map(group => group.key)]
      return this.pendingDate || keys.some(key => JSON.stringify(this.config[key]) !== JSON.stringify(this.saved.config[key]))
    },
    scheduleChanged() {
      const saved = this.saved.config
      if (this.config.schedule_mode !== saved.schedule_mode) return true
      return this.seasons.some(({ key }) => {
        const draft = this.config[key]
        const original = saved[key]
        return draft.start_mmdd !== original.start_mmdd || draft.work_start !== original.work_start ||
          draft.work_end !== original.work_end || draft.lunch_hours !== hours(original.lunch_hours)
      })
    },
    templateKeywords() {
      return [...new Set(this.config.duty_template_keywords.split(/[,，、\n]/).map(word => word.trim()).filter(Boolean))]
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
    async loadHolidays(year) {
      // 年份可快速切换，仅采用最后一次请求的法定日；不以预览响应覆盖正在编辑的公司设置。
      const request = ++this.previewRequest
      this.previewYear = year
      this.previewLoading = true
      this.previewError = ''
      try {
        const { data } = await getDingTalkHolidays({ year })
        if (request === this.previewRequest) this.statutoryHolidays = data.data.statutory_holidays
      } catch (err) {
        if (request === this.previewRequest) this.previewError = err.userMessage || '法定节假日加载失败'
      } finally {
        if (request === this.previewRequest) this.previewLoading = false
      }
    },
    toggleWeekday(day) {
      if (this.locked) return
      const days = this.config.rest_weekdays
      if (days.includes(day)) this.config.rest_weekdays = days.filter(value => value !== day)
      else if (days.length < 6) this.config.rest_weekdays = [...days, day].sort()
    },
    validateCompanyDates(config) {
      const assigned = new Map()
      for (const { key, label } of this.companyDates) {
        if (config[key].length > 365) return label + '最多 365 条'
        for (const entry of config[key]) {
          const date = entry.date || entry
          if (!validCalendarDate(date)) return '请填写有效的' + label
          if (assigned.get(date) === label) return date + ' 已设为' + label + '，请勿重复添加'
          if (assigned.has(date)) return date + ' 不能同时设为' + assigned.get(date) + '和' + label + '，请先移除原设置'
          if (entry.name && Array.from(entry.name).length > 40) return '放假名称最多 40 字'
          assigned.set(date, label)
        }
      }
    },
    addDate(group) {
      if (!this.canEditDates || this.locked) return
      const { date, endDate, key } = group
      if (!validCalendarDate(date)) return this.$message.warning('请填写有效的开始日期')
      if (group.invalidEnd || (endDate && !validCalendarDate(endDate))) return this.$message.warning('请填写有效的结束日期')
      if (endDate && endDate < date) return this.$message.warning('结束日期不能早于开始日期')
      // 只按 UTC 的日期计算，不受本地夏令时影响。整批校验通过后再替换列表，避免冲突时部分添加。
      const start = Date.parse(date)
      const count = (Date.parse(endDate || date) - start) / 86400000 + 1
      if (count > 62) return this.$message.warning('单次最多添加连续 62 天')
      const holiday = key === 'company_holidays'
      const name = this.holidayName.trim() || '公司放假'
      const entries = [...this.config[key]]
      for (let offset = 0; offset < count; offset++) {
        const day = new Date(start + offset * 86400000).toISOString().slice(0, 10)
        entries.push(holiday ? { date: day, name } : day)
      }
      const error = this.validateCompanyDates({ ...this.config, [key]: entries })
      if (error) return this.$message.warning(error)
      this.config[key] = entries.sort((a, b) => (a.date || a).localeCompare(b.date || b))
      group.date = ''
      group.endDate = ''
      if (holiday) this.holidayName = ''
    },
    seasonRange(key) {
      if (key === 'standard') return ''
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
      const draft = {
        ...config,
        rest_weekdays: [...config.rest_weekdays],
        company_holidays: config.company_holidays.map(entry => ({ ...entry })),
        company_rest_days: [...config.company_rest_days],
        company_workdays: [...config.company_workdays],
        standard_work_hours: hours(config.standard_work_hours),
        attendance_process_codes: { ...config.attendance_process_codes },
        duty_template_keywords: (config.duty_template_keywords || []).join('，')
      }
      for (const key of ['winter', 'summer', 'standard']) {
        draft[key] = { ...config[key], lunch_hours: hours(config[key].lunch_hours) }
      }
      this.config = draft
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
        this.loadHolidays(this.previewYear)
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
          !this.pendingDate && !Object.values(this.initial).some(Boolean) && this.enabled === this.saved.enabled && JSON.stringify(this.config) === this._savedConfig) {
          return this.applyConfig(data.data)
        }
        this.publish({ ...this.saved, binding_summary: data.data.binding_summary })
      } catch {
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
      const codes = new Set()
      for (const [key, label] of Object.entries(approvalTypes)) {
        const code = config.attendance_process_codes[key]
        if (!code) continue
        if (code.length > 128 || !/^PROC-[A-Za-z0-9_-]+$/.test(code)) return label + '流程码格式错误，请填写 PROC- 开头的流程码或留空'
        if (codes.has(code)) return label + '流程码与其他审批重复，请核对'
        codes.add(code)
      }
      if (config.rest_policy === 'single_double' && !validCalendarDate(config.alternate_base_date)) return '请选择双休基准周的任意一天'
      if (config.rest_policy === 'custom_weekly') {
        const days = config.rest_weekdays
        if (days.length > 6 || days.length !== new Set(days).size || days.some(day => !Number.isInteger(day) || day < 1 || day > 7)) {
          return '每周可选择 0 至 6 个不同的休息日'
        }
      }
      if (typeof config.statutory_holidays_enabled !== 'boolean') return '请选择是否自动启用中国法定节假日'
      if (this.pendingDate) return '公司放假或调休仍有未添加的内容，请先点击添加或清空输入'
      const error = this.validateCompanyDates(config)
      if (error) return error
      if (this.templateKeywords.length > 50 || this.templateKeywords.some(word => Array.from(word).length > 80)) {
        return '部门关键词最多 50 个，每个不超过 80 字'
      }
      if (!(config.standard_work_hours > 0 && config.standard_work_hours <= 24)) return '每日标准工时须大于 0 且不超过 24 小时'
      for (const { key, label } of this.seasons) {
        const season = config[key]
        if (!this.allYear && !validDate(season.start_mmdd)) return label + '启用日期无效，请按 MM-DD 填写'
        const span = minutes(season.work_end) - minutes(season.work_start)
        if (!Number.isFinite(span)) return label + '上下班时间无效，请按 HH:MM 填写'
        if (span <= 0) return label + '下班时间须晚于上班时间'
        if (season.lunch_hours === '' || !(season.lunch_hours >= 0 && season.lunch_hours * 60 < span)) {
          return label + '午休时长须为非负数且小于上下班跨度'
        }
      }
      if (!this.allYear && config.winter.start_mmdd === config.summer.start_mmdd) return '冬夏令时的启用日期不能相同'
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
        const config = { ...this.config, timeout: Number(this.config.timeout), duty_template_keywords: this.templateKeywords }
        // 只提交当前模式的时间，切换前未完成的编辑不能覆盖另一套已保存作息。
        if (this.allYear) {
          delete config.winter
          delete config.summer
        } else {
          delete config.standard
        }
        if (config.rest_policy !== 'single_double') delete config.alternate_base_date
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
        // 流程码属于具体钉钉应用。切换时连本地未保存的旧码也要丢弃，以免下次保存带回。
        if (data.application_changed) {
          this.config.attendance_process_codes = { ...data.data.config.attendance_process_codes }
          const baseline = JSON.parse(this._savedConfig)
          baseline.attendance_process_codes = this.config.attendance_process_codes
          this._savedConfig = JSON.stringify(baseline)
        }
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

.badge.tool {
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

.approval-grid {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 330px), 1fr));
}

.approval-grid .input {
  font: 12px/1.5 Consolas, monospace;
}

.segmented button {
  white-space: nowrap;
}

.form-grid.annual {
  grid-template-columns: minmax(0, 1fr);
}

.annual .season-grid {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.annual .lunch {
  order: 1;
}

.form-item,
.parameter,
.alternate,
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

.calendar-settings,
.season,
.kpi {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 9px;
  padding: 10px 12px;
}

.calendar-settings strong,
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

.rest .btn.attendance-link {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
  border-radius: 7px;
}

.rest .btn.attendance-link:hover:not(:disabled) {
  border-color: #008b4b;
  color: #008b4b;
}

.alternate,
.template-keywords {
  margin-top: 10px;
}

.alternate .input {
  font-variant-numeric: tabular-nums;
}

.weekday-pills button {
  font: inherit;
  border: 1px solid #d7e3dc;
  border-radius: 999px;
  padding: 4px 13px;
  background: #fff;
  color: var(--text-sub);
}

.weekday-pills button.active {
  border-color: var(--green);
  color: #fff;
  background: var(--green);
}

.calendar-settings {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
  margin-top: 12px;
  padding: 14px;
  font-variant-numeric: tabular-nums;
}

.calendar-settings .sub-text {
  margin: 0;
  font-size: 12px;
}

.holiday-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 174px), 1fr));
  gap: 6px;
}

.holiday-chip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 4px;
  padding: 6px 9px;
  color: #b91c1c;
  background: #fef2f2;
  border-radius: 6px;
}

.company-title {
  margin-top: 2px;
  padding-top: 12px;
  border-top: 1px solid var(--border);
}

.date-label {
  width: 112px;
  color: #475569;
}

.date-group .input {
  height: 34px;
  max-width: 100%;
}

.date-range,
.date-end,
.date-actions {
  max-width: 100%;
  gap: 6px;
}

.date-range .input {
  width: 140px;
  padding: 6px 8px;
}

.date-end {
  color: #64748b;
}

.holiday-name {
  width: 190px;
}

.date-list {
  margin-top: 6px;
  gap: 6px;
  max-height: 180px;
  overflow-y: auto;
}

.date-tag {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  gap: 4px;
  padding: 3px 8px;
  border-radius: 6px;
  background: #dcfce7;
  color: #00763f;
}

.date-tag.company_holidays {
  background: #fef2f2;
  color: #b91c1c;
}

.date-tag.company_rest_days {
  background: #fffbeb;
  color: #b45309;
}

.date-tag button {
  flex: none;
  border: 0;
  padding: 4px;
  background: transparent;
  color: inherit;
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
  .approval-grid,
  .annual .season-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .kpis {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .block {
    padding: 12px;
  }
  .calendar-settings {
    padding: 10px;
  }
  .date-label {
    width: 100%;
  }
  .date-range,
  .date-actions {
    flex-wrap: wrap;
  }
}

@media (max-width: 560px) {
  .date-range,
  .date-actions {
    width: 100%;
  }
  .date-range > .input,
  .date-end {
    flex: 1 1 100%;
  }
  .date-end .input,
  .date-actions .input {
    flex: 1 1 140px;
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
