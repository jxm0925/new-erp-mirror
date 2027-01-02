<template>
  <section class="mcp-page calendar-panel" :aria-busy="!!busy">
    <div v-if="busy === 'load'" class="form-grid" role="status" aria-label="正在加载作息与节假日">
      <div v-for="n in 10" :key="n" class="skeleton" aria-hidden="true"></div>
    </div>
    <div v-else-if="!saved" class="inline spread notice failure" role="alert">
      <span>{{ loadError }}</span>
      <button class="btn" @click="reload">重新加载</button>
    </div>
    <template v-else>
      <header class="inline spread workspace-head">
        <div>
          <div class="inline">
            <h2>作息与节假日</h2>
            <span class="badge green">人事与考勤</span>
            <span class="badge slate">独立于钉钉应用</span>
            <span v-if="dirty" class="badge amber">未保存</span>
            <span v-if="!canManage" class="badge slate">只读</span>
          </div>
          <div class="meta">全公司默认作息、常规周休、中国法定节假日与公司统一调休，未接入钉钉也可生效。</div>
        </div>
        <div class="inline actions">
          <button v-if="$can(['system.third_party_service.view', 'system.third_party_service.manage'])"
            type="button" class="btn ghost" @click="$emit('select-service', 'dingtalk')">返回钉钉企业应用</button>
          <button v-if="canManage" type="button" class="btn btn-primary" :disabled="locked" @click="save">
            {{ busy === 'save' ? '保存中…' : '保存配置' }}
          </button>
        </div>
      </header>
      <div class="tab-body">
        <div v-if="failure" class="inline spread notice failure" role="alert">
          <span>{{ failure }}</span>
          <button type="button" class="link-btn danger" :disabled="!!busy" @click="reload">重新读取</button>
        </div>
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
            <label class="inline parameter">每日标准工时
              <input v-model.trim="config.standard_work_hours" class="input" type="number" min="0" max="24" step="0.1" :disabled="locked"> 小时
            </label>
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
            <router-link v-if="$can('attendance.view')" to="/hr/attendance" class="btn ghost attendance-link">
              <i class="el-icon-date"></i> 前往考勤与排班 <i class="el-icon-arrow-right"></i>
            </router-link>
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
        </section>

        <section class="block">
          <div class="inline spread">
            <h3>中国法定节假日与公司统一调休</h3>
            <label class="inline">
              自动启用中国法定节假日（13 天）
              <span class="switch">
                <input v-model="config.statutory_holidays_enabled" type="checkbox" role="switch"
                  :aria-checked="String(config.statutory_holidays_enabled)" :disabled="locked">
                <span class="slider"></span>
              </span>
            </label>
          </div>
          <div class="calendar-settings">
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
          </div>
          <label class="form-item template-keywords">
            值班模板推荐部门关键词
            <input v-model="config.duty_template_keywords" class="input" placeholder="部门名称关键词，以逗号分隔"
              :disabled="locked" autocomplete="off">
            <small>部门名称包含任一关键词时推荐值班模板，留空则统一推荐公司作息。已保存的部门规则不变。</small>
          </label>
        </section>
      </div>
    </template>
  </section>
</template>

<script>
import { getDingTalkCalendar, saveDingTalkCalendar, getDingTalkHolidays } from '@/api/erp/thirdPartyService'
import { today } from '../hr/attendance/records'
import { activeSeason, restPolicyLabels, seasonLabels, week } from '../hr/attendance/schedule'

const hours = value => Number.isInteger(value) ? value.toFixed(1) : String(value)
const validCalendarDate = day => /^(?!0000)\d{4}-\d{2}-\d{2}$/.test(day) && Number.isFinite(Date.parse(day)) &&
  new Date(day).toISOString().slice(0, 10) === day
const validDate = mmdd => validCalendarDate('2000-' + mmdd)
const minutes = time => {
  if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) return NaN
  return Number(time.slice(0, 2)) * 60 + Number(time.slice(3))
}

export default {
  name: 'AttendanceCalendarSettings',
  data() {
    return {
      saved: null, config: {}, snapshot: '', busy: '', loadError: '', failure: '', conflict: false,
      modes: { seasonal: '冬夏令时', all_year: '全年单一作息' },
      policies: restPolicyLabels,
      week,
      previewYear: Number(today().slice(0, 4)), previewRequest: 0, previewLoading: false, previewError: '', statutoryHolidays: [],
      holidayName: '',
      companyDates: [
        { key: 'company_holidays', label: '公司额外放假日', date: '', endDate: '', invalidEnd: false },
        { key: 'company_rest_days', label: '公司统一调休休息日', date: '', endDate: '', invalidEnd: false },
        { key: 'company_workdays', label: '公司统一调休上班日', date: '', endDate: '', invalidEnd: false }
      ]
    }
  },
  computed: {
    canManage() { return this.saved?.can_manage === true },
    locked() { return !this.canManage || !!this.busy || this.conflict },
    dirty() {
      return !!this.saved && (this.pendingDate || this.snapshot !== JSON.stringify(this.config))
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
    scheduleChanged() {
      const saved = this.saved.config
      if (this.config.schedule_mode !== saved.schedule_mode || this.config.standard_work_hours !== hours(saved.standard_work_hours)) return true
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
  activated() {
    if (!this.dirty) this.reload()
  },
  methods: {
    hasDraft() { return this.dirty },
    async confirmLeave() {
      if (this.busy === 'save') {
        this.$message.info('正在保存作息与节假日，请稍后再离开')
        return false
      }
      if (!this.dirty) return true
      try {
        await this.$confirm('作息与节假日尚未保存，离开会放弃本次修改。', '放弃修改？', {
          type: 'warning', confirmButtonText: '放弃修改', cancelButtonText: '继续编辑'
        })
        this.applyConfig(this.saved)
        return true
      } catch { return false }
    },
    async reload() {
      if (this.busy || (this.dirty && !await this.confirmLeave())) return
      this.busy = 'load'
      try {
        const { data } = await getDingTalkCalendar()
        this.applyConfig(data.data)
        this.loadHolidays(this.previewYear)
      } catch (err) {
        this.loadError = err.userMessage || '作息与节假日加载失败，请重试'
        this.saved = null
      } finally {
        this.busy = ''
      }
    },
    applyConfig(data) {
      this.saved = data
      this.conflict = false
      this.failure = ''
      this.holidayName = ''
      this.companyDates.forEach(group => Object.assign(group, { date: '', endDate: '', invalidEnd: false }))
      const config = data.config
      const draft = {
        ...config,
        rest_weekdays: [...config.rest_weekdays],
        company_holidays: config.company_holidays.map(entry => ({ ...entry })),
        company_rest_days: [...config.company_rest_days],
        company_workdays: [...config.company_workdays],
        standard_work_hours: hours(config.standard_work_hours),
        duty_template_keywords: (config.duty_template_keywords || []).join('，')
      }
      for (const key of ['winter', 'summer', 'standard']) {
        draft[key] = { ...config[key], lunch_hours: hours(config[key].lunch_hours) }
      }
      this.config = draft
      this.snapshot = JSON.stringify(this.config)
    },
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
    validateSchedule() {
      const config = this.config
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
    async save() {
      if (this.locked) return
      const error = this.validateSchedule()
      if (error) return this.$message.warning(error)
      this.busy = 'save'
      this.failure = ''
      try {
        const config = { ...this.config, duty_template_keywords: this.templateKeywords }
        if (!this.canEditDates) this.companyDates.forEach(({ key }) => { delete config[key] })
        // 只提交当前模式的时间，切换前未完成的编辑不能覆盖另一套已保存作息。
        if (this.allYear) {
          delete config.winter
          delete config.summer
        } else {
          delete config.standard
        }
        if (config.rest_policy !== 'single_double') delete config.alternate_base_date
        const { data } = await saveDingTalkCalendar({ expected_version: this.saved.versions.calendar, config })
        this.applyConfig(data.data)
        this.$message.success(data.message || '作息与节假日已保存')
      } catch (err) {
        this.conflict = [403, 409].includes(err.response?.status)
        this.failure = err.userMessage || '作息与节假日保存失败，请重试'
        this.$message.error(this.failure)
      } finally {
        this.busy = ''
      }
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped src="./dingTalkPanels.css"></style>
<style scoped>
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

.season {
  background: #fcfefd;
  border: 1px solid var(--border);
  border-radius: 9px;
  padding: 12px 14px;
}

.season strong {
  color: #0f172a;
  font-size: 13px;
}

.season-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px 10px;
  margin-top: 10px;
}

.season-grid .form-item {
  font-size: 11px;
  color: var(--text-sub);
  gap: 3px;
}

.season-grid .input {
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


@media (max-width: 780px) {
  .annual .season-grid {
    grid-template-columns: minmax(0, 1fr);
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
  .season-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
