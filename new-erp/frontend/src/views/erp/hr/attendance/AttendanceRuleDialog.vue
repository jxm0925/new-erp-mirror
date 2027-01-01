<template>
  <el-dialog
    :visible="true"
    title="部门值班与补休规则配置"
    custom-class="att-dialog"
    width="920px"
    append-to-body
    :lock-scroll="false"
    :close-on-click-modal="false"
    :close-on-press-escape="!saving && !confirming"
    :show-close="!saving"
    @close="$emit('close')"
  >
    <div slot="title" class="att-toolbar">
      <strong class="el-dialog__title">部门值班与补休规则配置</strong>
      <attendance-department-select :meta="meta" :value="departmentId" :disabled="loading || saving || confirming || previewing"
        @change="$emit('department', $event)" />
      <span v-if="form" class="att-chip">{{ meta.department_legacy_id ? departmentName + ' · ' : '' }}草稿 v{{ form.expected_version + 1 }}</span>
      <el-button class="att-ai" size="small" :disabled="!editable" @click="openAi">✦ 用 AI 对话调整</el-button>
    </div>
    <div v-if="loading" class="att-muted"><i class="el-icon-loading" /> 正在读取部门规则…</div>
    <div v-else-if="!form" class="att-warning">
      {{ error }}
      <el-button type="text" @click="load(draft)">重新加载</el-button>
    </div>
    <div v-else class="rule-editor">
      <div v-if="conflict" class="att-warning">{{ conflict }} 请重新加载最新版本后再调整。</div>
      <div v-else-if="baseChanged" class="att-warning att-toolbar">
        生效日已切换到{{ targetVersion ? '规则 v' + targetVersion.version_no : '默认公司作息' }}。沿用草稿会替换该区间的值班补休和特殊日期。
        <el-button size="mini" :disabled="!editable" @click="useTargetRule">重新载入该日规则</el-button>
        <el-button size="mini" :disabled="!editable" @click="baseVersion = targetVersion ? targetVersion.version_no : 0">保留当前草稿</el-button>
      </div>
      <div v-if="form.ai_assisted" class="rule-notice">
        已带入 AI 草案，绿色字段为建议变更项。请核对生效范围与补休天数后保存。
      </div>
      <div v-if="form.ai_assisted && !effectiveConfirmed" class="att-warning">
        当前日期仅供试算，请选择生效日期或
        <el-button type="text" :disabled="!editable" @click="effectiveConfirmed = true">确认从 {{ form.effective_from }} 生效</el-button>
      </div>
      <details class="rule-versions">
        <summary>{{ currentLabel }} · 查看未来版本（{{ versions.future.length }}）与历史版本（{{ versions.history.length }}）</summary>
        <p v-if="!allVersions.length" class="att-muted">尚未创建部门规则。{{ versions.recommendation }}</p>
        <details v-for="item in allVersions" :key="item.id" class="rule-version">
          <summary>
            <span class="att-chip" :class="{ 'is-muted': !item.enabled }">{{ item.state }} v{{ item.version_no }}</span>
            {{ item.effective_from }} 起 · {{ item.created_by_name }} {{ item.created_at }}
          </summary>
          <p v-if="item.change_summary">{{ item.change_summary }}</p>
          <div class="rule-grid">
            <section v-for="group in groups" :key="group.title">
              <strong>{{ group.title }}</strong>
              <div v-for="field in group.fields" :key="field.key" class="rule-row">
                <span>{{ field.label }}</span>
                <span>{{ ruleValue(field.key, (item.rule_json[field.section] || {})[field.name]) }}</span>
              </div>
            </section>
            <section class="rule-calendar">
              <strong>部门常规休息制度与特殊日期</strong>
              <div class="rule-row">
                <span>常规休息制度</span>
                <span>{{ ruleValue('rest_schedule', item.rule_json.rest_schedule) }}</span>
              </div>
              <div v-for="field in calendar" :key="field.key" class="rule-row">
                <span>{{ field.label }}</span>
                <span>{{ ruleValue(field.key, item.rule_json[field.key]) }}</span>
              </div>
              <div class="rule-row headcount-history">
                <span>指定日期人数</span>
                <span>{{ ruleValue('custom_headcounts', item.rule_json.custom_headcounts) }}</span>
              </div>
            </section>
          </div>
        </details>
      </details>

      <el-form size="small" :disabled="!editable" @submit.native.prevent>
        <div class="rule-grid">
          <section v-for="(group, index) in groups" :key="group.title" class="rule-section">
            <h4 class="att-title">{{ group.title }}</h4>
            <template v-if="index === 0">
              <div class="rule-row">
                <span>适用部门</span>
                <strong>{{ departmentName }}</strong>
              </div>
              <div class="rule-row">
                <span>生效日期</span>
                <el-date-picker
                  v-model="form.effective_from"
                  type="date"
                  popper-class="att-popper"
                  value-format="yyyy-MM-dd"
                  placeholder="选择生效日期"
                  :clearable="false"
                  @input="changeEffectiveDate"
                />
              </div>
              <div class="rule-row">
                <span>启用此版本</span>
                <el-switch v-model="form.enabled" active-color="#008b4b" @change="form.recalculate_existing = false" />
              </div>
            </template>
            <div
              v-for="field in group.fields"
              :key="field.key"
              class="rule-row"
              :class="{ 'rule-changed': changed.includes(field.key) }"
            >
              <span>{{ field.label }}</span>
              <el-select
                v-if="field.options"
                v-model="rule[field.section][field.name]"
                popper-class="att-popper"
                :aria-label="field.label"
              >
                <el-option v-for="(label, value) in field.options" :key="value" :label="label" :value="value" />
              </el-select>
              <el-switch
                v-else-if="field.toggle"
                v-model="rule[field.section][field.name]"
                active-color="#008b4b"
                :aria-label="field.label"
              />
              <el-input
                v-else-if="field.time"
                v-model.trim="rule[field.section][field.name]"
                maxlength="5"
                :aria-label="field.label"
                placeholder="HH:mm"
              />
              <el-input-number
                v-else
                v-model="rule[field.section][field.name]"
                :label="field.title"
                controls-position="right"
                :min="field.min || 0"
                :max="field.max || 5"
                :precision="field.integer ? 0 : 2"
                :step="field.integer ? 1 : 0.5"
              />
            </div>
          </section>

          <section class="rule-section rule-calendar">
            <h4 class="att-title">部门常规休息制度与特殊日期</h4>
            <div class="rest-policy" :class="{ 'rule-changed': changed.some(key => key.startsWith('rest_schedule')) }">
              <div class="att-toolbar">
                <button v-for="(label, key) in restModes" :key="key" type="button" class="policy-pill"
                  :disabled="!editable" :aria-pressed="rule.rest_schedule.mode === key" @click="setMode(key)">
                  {{ label }}
                </button>
              </div>
              <div v-if="rule.rest_schedule.mode === 'weekly'" class="att-toolbar" role="group" aria-label="每周固定休息日">
                <button v-for="(label, index) in week" :key="label" type="button" class="policy-pill"
                  :aria-pressed="rule.rest_schedule.rest_weekdays.includes(index + 1)"
                  :disabled="!editable" @click="toggleWeekday(index + 1)">{{ label }}</button>
                <span class="att-muted">不勾选表示无固定周休，最多选 6 天。</span>
              </div>
              <label v-else-if="rule.rest_schedule.mode === 'single_double'" class="att-toolbar">
                双休基准周日期
                <el-date-picker v-model="rule.rest_schedule.alternate_base_date" type="date" popper-class="att-popper"
                  placeholder="选择双休周内任一天" value-format="yyyy-MM-dd" />
              </label>
              <div v-else class="att-muted">{{ formatDeptRestSchedule(rule.rest_schedule, meta.schedule_reference) }}</div>
            </div>
            <div class="att-muted">
              {{ meta.schedule_reference.statutory_holidays_enabled ? '中国法定节假日已自动生效，无需手动重复添加。' : '公司已关闭中国法定节假日自动标记。' }}
              部门特殊日期优先于公司与法定日历，同一天只可添加一次。
            </div>
            <div class="special-dates">
              <div v-for="field in calendar" :key="field.key" :class="{ 'rule-changed': changed.includes(field.key) }">
                <label>
                  <strong>{{ field.label }}</strong>
                  <el-date-picker
                    :value="null"
                    :aria-label="field.label"
                    popper-class="att-popper"
                    type="date"
                    placeholder="选择日期添加"
                    value-format="yyyy-MM-dd"
                    :clearable="false"
                    @input="addDate(field.key, $event)"
                  />
                </label>
                <div v-if="rule[field.key].length" class="att-toolbar special-list">
                  <button
                    v-for="(date, i) in rule[field.key]"
                    :key="date"
                    type="button"
                    class="att-chip"
                    :aria-label="'移除' + field.label + date"
                    :disabled="!editable"
                    @click="rule[field.key].splice(i, 1)"
                  >{{ date }} <i class="el-icon-close" /></button>
                </div>
              </div>
            </div>
          </section>
          <section class="rule-section rule-calendar" :class="{ 'rule-changed': changed.includes('custom_headcounts') }">
            <h4 class="att-title">指定日期主/副值人数</h4>
            <div class="att-muted">批量按月历框选日期可在排班页点「指定日期人数」设置。移除后，在本版本生效范围内恢复默认人数。</div>
            <div v-if="headcountDates.length" class="att-toolbar special-list">
              <span v-for="date in headcountDates" :key="date" class="att-chip">
                {{ date }} · {{ rule.custom_headcounts[date].primary }}主/{{ rule.custom_headcounts[date].secondary }}副
                <button type="button" class="remove-headcount el-icon-close" :aria-label="'移除' + date + '指定人数'"
                  :disabled="!editable" @click="removeHeadcount(date)" />
              </span>
            </div>
            <div v-else class="att-muted">暂无单独指定人数的日期</div>
          </section>
        </div>
        <div class="rule-summary">
          <label for="attendance-rule-summary">变更说明</label>
          <el-input
            id="attendance-rule-summary"
            v-model="form.change_summary"
            type="textarea"
            :autosize="{ minRows: 2, maxRows: 4 }"
            maxlength="500"
            placeholder="填写本次规则调整的原因或内容"
          />
        </div>
        <el-checkbox v-if="form.enabled" v-model="form.recalculate_existing" class="rule-recalculate">
          同时重算生效日起已有排班与考勤
        </el-checkbox>
      </el-form>

      <div v-if="!form.enabled" class="att-warning">保存为未启用版本，原有生效规则保持不变。</div>
      <div v-else-if="versions.future.length" class="att-warning">
        本版适用范围为 {{ period }}。{{ targetVersion ? '该日原规则为 v' + targetVersion.version_no + '，请通过试算核对变更。' : '后续已计划的版本仍按期生效。' }}
      </div>
      <div v-if="form.enabled && form.recalculate_existing" class="att-warning">
        将按新规则冲正并重算 {{ period }} 的排班补休和考勤，请核对已结薪月份。
      </div>
      <attendance-rule-preview
        v-if="preview && previewKey === formKey"
        ref="preview"
        :preview="{ ...preview, effective_confirmed: effectiveConfirmed }"
        :version-label="previewVersion"
      />
    </div>

    <div slot="footer" class="att-toolbar rule-footer">
      <span v-if="form" class="att-muted">保存将新增版本并记录操作人</span>
      <div class="att-toolbar">
        <el-button size="small" :disabled="saving" @click="$emit('close')">取消</el-button>
        <el-button v-if="conflict" size="small" type="success" :loading="loading" @click="load(null)">
          放弃草案并重新加载
        </el-button>
        <template v-else>
          <el-button size="small" :disabled="!editable" :loading="previewing" @click="simulate()">即时试算预览</el-button>
          <el-button size="small" type="success" :loading="saving"
            :disabled="!editable || baseChanged || (form && form.ai_assisted && !effectiveConfirmed)" @click="save(false)">
            {{ saveLabel }}
          </el-button>
        </template>
      </div>
    </div>

    <div v-if="confirming" key="confirm-recalculation" class="att-dialog-host">
      <el-dialog
        :visible="true"
        custom-class="att-dialog"
        title="确认重算历史考勤"
        width="520px"
        append-to-body
        :lock-scroll="false"
        :close-on-click-modal="false"
        :close-on-press-escape="!saving"
        :show-close="!saving"
        @close="confirming = false"
      >
        <div class="att-warning">{{ departmentName }} 将重新核算 {{ period }} 的排班、考勤及补休流水，可能影响已结薪月份。请确认已核对范围。</div>
        <div slot="footer" class="att-toolbar rule-confirm">
          <el-button :disabled="saving" @click="confirming = false">返回核对</el-button>
          <el-button type="success" :loading="saving" @click="save(true)">确认重算并保存</el-button>
        </div>
      </el-dialog>
    </div>
  </el-dialog>
</template>

<script>
import { listDepartmentDutyRules, saveDutyRuleVersion, simulateDutyRule } from '@/api/erp/attendance'
import { restModes, ruleDepartmentName, ruleGroups, ruleValue, specialDates } from './attendanceRuleFields'
import { formatDeptRestSchedule, week } from './schedule'
import { today } from './records'
import AttendanceRulePreview from './AttendanceRulePreview.vue'
import AttendanceDepartmentSelect from './AttendanceDepartmentSelect.vue'

function tomorrow() {
  const date = new Date(today())
  date.setUTCDate(date.getUTCDate() + 1)
  return date.toISOString().slice(0, 10)
}

export default {
  name: 'AttendanceRuleDialog',
  components: { AttendanceRulePreview, AttendanceDepartmentSelect },
  props: {
    meta: { type: Object, required: true },
    departmentId: { type: Number, required: true },
    draft: { type: Object, default: null }
  },
  data() {
    return {
      groups: ruleGroups,
      calendar: specialDates,
      restModes, week,
      versions: null,
      baseVersion: 0,
      originalRule: '',
      form: null,
      effectiveConfirmed: false,
      error: '',
      conflict: '',
      loading: false,
      previewing: false,
      saving: false,
      confirming: false,
      preview: null,
      previewKey: '',
      previewVersion: '',
      changed: []
    }
  },
  computed: {
    departmentName() {
      return ruleDepartmentName(this.meta, this.departmentId)
    },
    rule() {
      return this.form?.rule_json
    },
    headcountDates() {
      return Object.keys(this.rule.custom_headcounts).sort()
    },
    editable() {
      return this.form && !this.loading && !this.previewing && !this.saving && !this.conflict && !this.confirming
    },
    saveLabel() {
      if (this.form && !this.form.enabled) return '保存未启用版本'
      if (this.draft && this.form && !this.effectiveConfirmed) return '确认 ' + this.form.effective_from + ' 生效并保存'
      return '确认保存并生效'
    },
    currentLabel() {
      const current = this.versions.current
      return current.enabled ? '当前 v' + current.version_no + ' · ' + current.effective_from + ' 起' : '默认公司作息'
    },
    allVersions() {
      const { current, future, history } = this.versions
      return [
        ...(current.enabled ? [{ ...current, state: '生效中' }] : []),
        ...future.map(item => ({ ...item, state: '待生效' })),
        ...history.map(item => ({ ...item, state: item.enabled ? '历史' : '未启用' }))
      ]
    },
    targetVersion() {
      return this.form && this.versionOn(this.form.effective_from)
    },
    baseChanged() {
      return !!this.form && (this.targetVersion?.version_no || 0) !== this.baseVersion
    },
    period() {
      const from = this.form.effective_from
      const next = this.allVersions.filter(item => item.enabled && item.effective_from > from)
        .map(item => item.effective_from).sort()[0]
      return next ? from + ' 至 ' + next + ' 前一日' : from + ' 起'
    },
    formKey() {
      return JSON.stringify([this.form?.effective_from, this.rule])
    }
  },
  created() {
    this.load(this.draft)
  },
  methods: {
    ruleValue, formatDeptRestSchedule,
    versionOn(date) {
      return this.allVersions.filter(item => item.enabled && item.effective_from <= date)
        .sort((a, b) => b.effective_from.localeCompare(a.effective_from) || b.version_no - a.version_no)[0]
    },
    editableRule(source, base) {
      const rule = JSON.parse(JSON.stringify(source))
      // 旧版草案未包含人数，沿用生效日原规则；显式填写的 0 必须保留。
      for (const section of ['workday_primary', 'rest_day_primary', 'rest_day_secondary']) {
        rule[section] = { headcount: base?.[section]?.headcount ?? 1, ...rule[section] }
      }
      rule.rest_schedule = { mode: 'inherit_company', rest_weekdays: [], alternate_base_date: null, ...rule.rest_schedule }
      rule.custom_rest_days = rule.custom_rest_days || []
      rule.workday_secondary = {
        headcount: 0, early_leave_minutes: 0, comp_days: 0, comp_mode: 'ledger', next_day_rest_policy: 'defer_next_workday',
        ...base?.workday_secondary, ...rule.workday_secondary
      }
      // 草案缺键时继承原值，显式空数组代表已清空。始终复制成对象，避免移除日期时修改来源版本。
      rule.custom_headcounts = { ...(rule.custom_headcounts ?? base?.custom_headcounts) }
      return rule
    },
    changeEffectiveDate(date) {
      this.effectiveConfirmed = true
      this.form.effective_from = date
      // 快速调休也会生成未来版本。仅自动切换未改动的表单，避免丢掉刚编辑的草稿或已保存的调休。
      if (this.baseChanged && !this.form.ai_assisted && JSON.stringify(this.rule) === this.originalRule) this.useTargetRule()
    },
    useTargetRule() {
      this.baseVersion = this.targetVersion?.version_no || 0
      this.form.rule_json = this.editableRule(this.targetVersion?.rule_json || this.versions.template)
      this.originalRule = JSON.stringify(this.rule)
      this.form.ai_assisted = false
      this.form.recalculate_existing = false
      this.changed = []
      this.preview = null
    },
    async load(draft) {
      this.loading = true
      this.form = null
      this.conflict = ''
      this.error = ''
      this.preview = null
      try {
        const department = this.departmentId
        const versions = await listDepartmentDutyRules({ department_legacy_id: department })
        this.versions = versions
        const from = draft?.proposed_effective_from || draft?.effective_from || tomorrow()
        const target = this.versionOn(from)
        this.baseVersion = target?.version_no || 0
        const initial = this.editableRule(target?.rule_json || versions.template)
        this.originalRule = JSON.stringify(initial)
        // 自动填入的明天仅供手工表单预览，进入对话不能把它视作用户已经指定的日期。
        this.effectiveConfirmed = draft?.effective_confirmed === true
        // 草案必须沿用生成时的锁。加载版本列表只为展示与核对，不能用新锁去保存旧草案。
        this.form = {
          department_legacy_id: department,
          expected_version: draft?.expected_version ?? versions.expected_version,
          rule_json: draft?.proposed_rule ? this.editableRule(draft.proposed_rule, initial) : initial,
          effective_from: from,
          change_summary: draft?.change_summary || '',
          enabled: draft?.enabled ?? true,
          ai_assisted: !!draft?.ai_assisted,
          recalculate_existing: !!draft?.recalculate_existing
        }
        if (this.form.expected_version !== versions.expected_version) {
          this.conflict = '生成草案后，该部门规则已更新。'
        }
        this.changed = draft?.diffs?.map(item => item.field) || []
        if (draft?.simulations && !this.conflict) {
          this.preview = draft
          this.previewKey = this.formKey
          this.previewVersion = (draft.comparison_label || !this.form.ai_assisted) ? '生效日原规则 → 试算草案' : '当前规则 → AI 草案'
        }
      } catch (error) {
        this.error = error.userMessage || '部门规则加载失败'
      } finally {
        this.loading = false
      }
    },
    setMode(mode) {
      if (this.rule.rest_schedule.mode !== mode) {
        this.rule.rest_schedule = { mode, rest_weekdays: [], alternate_base_date: null }
      }
    },
    toggleWeekday(day) {
      const days = this.rule.rest_schedule.rest_weekdays
      if (days.includes(day)) days.splice(days.indexOf(day), 1)
      else if (days.length === 6) this.$message.warning('每周最多可选 6 个休息日')
      else this.rule.rest_schedule.rest_weekdays = [...days, day].sort()
    },
    addDate(key, date) {
      if (!date || !this.editable) return
      if (this.rule[key].includes(date)) return this.$message.warning('该日期已添加')
      if (this.calendar.some(field => this.rule[field.key].includes(date))) {
        return this.$message.warning(date + ' 已属于另一类特殊日期，请先移除原设置。')
      }
      if (this.rule[key].length >= 730) return this.$message.warning('每类最多可添加 730 个日期')
      this.rule[key].push(date)
      this.rule[key].sort()
    },
    removeHeadcount(date) {
      if (!this.editable) return
      this.$delete(this.rule.custom_headcounts, date)
      if (!this.changed.includes('custom_headcounts')) this.changed.push('custom_headcounts')
    },
    valid() {
      if (this.baseChanged) {
        this.$message.warning('生效日对应的版本已改变，请先选择重新载入或保留草稿。')
        return false
      }
      if (this.rule.rest_schedule.mode === 'single_double' && !this.rule.rest_schedule.alternate_base_date) {
        this.$message.warning('请选择双休基准周日期')
        return false
      }
      const dates = this.calendar.flatMap(field => this.rule[field.key])
      if (new Set(dates).size !== dates.length) {
        this.$message.warning('调休休息日、调休上班日和节假日不能重复。')
        return false
      }
      if (!this.form.effective_from) {
        this.$message.warning('请选择生效日期')
        return false
      }
      if (!/^(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/.test(this.rule.workday_primary.online_until)) {
        this.$message.warning('线上值班截止时间请使用 HH:mm，最晚为 24:00')
        return false
      }
      for (const group of this.groups) {
        const missing = group.fields.find(field => this.rule[field.section][field.name] == null)
        if (missing) {
          this.$message.warning('请填写' + missing.title)
          return false
        }
      }
      return true
    },
    async openAi() {
      if (!this.editable || !this.valid()) return
      // 变更字段名无法还原真实差异和试算。只复用同一日期、同一份规则的结果，避免助手展示过时预览。
      const preview = this.previewKey === this.formKey && this.preview ? this.preview : await this.simulate(false)
      if (!preview || this._isDestroyed) return
      this.$emit('ai', {
        ...preview,
        current: this.versions.current,
        expected_version: this.form.expected_version,
        proposed_version: this.form.expected_version + 1,
        proposed_rule: this.rule,
        proposed_effective_from: this.form.effective_from,
        effective_confirmed: this.effectiveConfirmed,
        ready_to_apply: this.effectiveConfirmed && preview.diffs.length > 0,
        change_summary: this.form.change_summary,
        enabled: this.form.enabled,
        recalculate_existing: this.form.recalculate_existing,
        ai_assisted: this.form.ai_assisted
      })
    },
    async simulate(scroll = true) {
      if (!this.editable || !this.valid()) return
      this.previewing = true
      this.preview = null
      const { department_legacy_id, effective_from, rule_json } = this.form
      try {
        const result = await simulateDutyRule({ department_legacy_id, effective_from, rule_json })
        this.preview = { ...result, comparison_label: '生效日原规则' }
        this.previewKey = this.formKey
        this.previewVersion = '生效日原规则 → 试算草案'
        if (scroll) this.$nextTick(() => this.$refs.preview?.$el.scrollIntoView({ block: 'start' }))
        return this.preview
      } catch (error) {
        this.$message.error(error.userMessage || '规则试算失败')
      } finally {
        this.previewing = false
      }
    },
    async save(confirmHistory) {
      if (!this.form || this.saving || this.conflict || this.previewing || !this.valid() ||
        (this.form.ai_assisted && !this.effectiveConfirmed)) return
      // 日期只与北京时间的业务日比较。历史确认不存入表单，每次失败或返回修改后都要求重新核对。
      if (this.form.recalculate_existing && this.form.effective_from < today() && !confirmHistory) {
        this.confirming = true
        return
      }
      this.saving = true
      try {
        const saved = await saveDutyRuleVersion({ ...this.form, confirm_history: confirmHistory })
        const status = saved.enabled ? saved.effective_from + ' 起生效' : '已保存，未启用'
        this.$message.success('部门规则 v' + saved.version_no + ' ' + status)
        const preview = this.previewKey === this.formKey ? this.preview : null
        this.$emit('saved', saved, { ...preview, ...this.form })
      } catch (error) {
        const message = error.userMessage || '规则保存失败，请核对后重试'
        this.confirming = false
        if (error.response?.status === 409 && message.includes('重算涉及历史考勤')) {
          this.confirming = true
        } else {
          if (error.response?.status === 409) this.conflict = message
          this.$message.error(message)
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.rule-editor {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.rule-notice {
  padding: 10px 12px;
  color: #00763f;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
}

.rule-versions {
  border-radius: 8px;
  padding: 10px 12px;
  background: #f8fafc;
}

.rule-versions summary {
  cursor: pointer;
  color: #00763f;
  font-weight: 600;
}

.rule-version {
  margin-top: 10px;
  padding: 8px;
  border-radius: 6px;
  background: #fff;
}

.rule-version summary {
  margin-bottom: 8px;
}

.rule-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px 16px;
}

.rule-section {
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 12px 14px;
  background: #fff;
}

.rule-section .att-title {
  margin: 0 0 10px;
}

.rule-calendar {
  grid-column: 1 / -1;
}

.rest-policy,
.special-dates,
.special-dates label {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}

.rest-policy {
  margin-bottom: 10px;
}

.policy-pill {
  border: 1px solid #e2e8f0;
  background: #fff;
  color: #475569;
  font-size: 13px;
  border-radius: 18px;
  padding: 6px 12px;
  cursor: pointer;
}

.policy-pill:hover,
.policy-pill[aria-pressed="true"] {
  border-color: #008b4b;
}

.policy-pill[aria-pressed="true"] {
  background: #008b4b;
  color: #fff;
}

.policy-pill:disabled {
  cursor: not-allowed;
  opacity: .65;
}

.special-dates {
  margin-top: 12px;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
}

.special-dates .el-date-editor {
  width: 100%;
}

.rule-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  padding: 6px 0;
  font-size: 13px;
}

.rule-row + .rule-row {
  border-top: 1px solid #f1f5f9;
}

.rule-row .el-input-number,
.rule-row > .el-input:not(.el-date-editor) {
  width: 116px;
}

.rule-row .el-select,
.rule-row .el-date-editor {
  width: 180px;
}

.rule-changed {
  padding: 6px;
  border-radius: 6px;
  background: #f0fdf4;
  color: #00763f;
  font-weight: 600;
}

.rule-section.rule-changed {
  padding: 12px 14px;
  border-color: #bbf7d0;
}

.special-list {
  max-height: 145px;
  overflow-y: auto;
  padding-block: 4px;
}

.special-list button {
  cursor: pointer;
}

.headcount-history {
  align-items: flex-start;
}

.headcount-history span:first-child {
  flex-shrink: 0;
}

.headcount-history span:last-child {
  max-height: 145px;
  overflow-y: auto;
}

.remove-headcount {
  flex-shrink: 0;
  border: 0;
  padding: 3px;
  border-radius: 50%;
  color: inherit;
  background: transparent;
}

.remove-headcount:hover:not(:disabled),
.remove-headcount:focus-visible {
  color: #b91c1c;
  background: #fef2f2;
}

.special-list .remove-headcount:disabled {
  cursor: not-allowed;
  opacity: .55;
}

.rule-summary {
  display: grid;
  gap: 6px;
  margin: 14px 0;
}

.rule-recalculate {
  max-width: 100%;
  white-space: normal;
}

.rule-recalculate ::v-deep .el-checkbox__label {
  white-space: normal;
  line-height: 1.6;
}

.rule-footer {
  width: 100%;
  justify-content: space-between;
}

.rule-confirm {
  justify-content: flex-end;
}

@media (max-width: 780px) {
  .special-dates,
  .rule-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 430px) {
  .rule-row {
    flex-wrap: wrap;
  }

  .rule-row .el-select,
  .rule-row .el-date-editor {
    width: 100%;
  }
}
</style>
