<template>
  <section v-loading="loading || saving" class="annual-plan">
    <div class="att-toolbar spread">
      <div v-if="batches.total" class="att-toolbar batches">
        <strong>统筹批次</strong>
        <el-select :value="selectedId" size="small" popper-class="att-popper" placeholder="选择放假统筹"
          :disabled="dirty || busy" aria-label="统筹批次" @change="selectPlan">
          <el-option v-for="item in options" :key="item.id" :value="item.id"
            :label="item.name + ' · ' + item.start_date + ' · ' + (item.status === 'draft' ? '草稿' : '已生效')" />
        </el-select>
        <span v-if="batches.total > batches.per_page" class="att-muted">第 {{ batches.page }} 页</span>
      </div>
      <span v-else class="att-muted">放假年假统筹</span>
      <el-button v-if="canManage && !creating" type="success" icon="el-icon-plus" size="small"
        :disabled="busy || dirty" @click="createDraft">新建放假统筹</el-button>
    </div>
    <attendance-pager v-if="batches.total > 10" class="batch-pager" :page="batches.page"
      :per-page="batches.per_page" :total="batches.total" unit="批" @change="changeBatchPage" />
    <div v-if="error" class="att-warning" role="alert">
      {{ error }}
      <el-button type="text" size="small" @click="reload">重新加载</el-button>
    </div>
    <el-empty v-if="!form && !error && !loading" :image-size="76"
      :description="canManage ? '还没有放假统筹，点击新建后填写名称和起止日期。' : '暂无放假统筹'" />

    <template v-if="form">
      <div class="plan-config">
        <div class="att-toolbar plan-fields">
          <label>放假名称
            <el-input v-model="form.name" size="small" maxlength="120" placeholder="填写放假名称"
              :disabled="!editable" />
          </label>
          <label v-for="field in dateFields" :key="field.key">{{ field.label }}
            <el-date-picker v-model="form[field.key]" size="small" type="date" value-format="yyyy-MM-dd"
              popper-class="att-popper" :placeholder="field.label" :disabled="!editable" @change="datesChanged" />
          </label>
          <span v-if="validRange" class="att-chip is-muted">共 {{ span }} 天</span>
          <span class="att-chip" :class="{ 'is-warn': !committed }">{{ committed ? '已生效入账' : '草稿 · 未入账' }}</span>
        </div>
        <div v-if="validRange && years.length > 1" class="att-toolbar">
          <strong>选择扣减年度</strong>
          <button v-for="year in years" :key="year" type="button" class="pill"
            :disabled="!editable" :aria-pressed="form.leave_year === year" @click="form.leave_year = year">
            {{ year }} 年
          </button>
        </div>
        <div class="att-toolbar spread">
          <el-checkbox v-model="form.respect_personal_rest_days" :disabled="!editable">
            按个人考勤组自动免扣周休
          </el-checkbox>
          <div v-if="canManage" class="att-toolbar actions">
            <el-button v-if="committed" class="danger" size="small" @click="confirmAction('revert')">撤销入账并修改</el-button>
            <template v-else>
              <el-button v-if="dirty" size="small" @click="reload">{{ creating ? '取消新建' : '放弃修改' }}</el-button>
              <el-button v-if="!creating" size="small" class="danger" :disabled="dirty"
                @click="confirmAction('delete')">删除草稿</el-button>
              <el-button size="small" class="att-soft" icon="el-icon-document" :disabled="!canSave"
                @click="saveDraft">保存草稿</el-button>
              <el-button v-if="!creating" type="success" size="small" :disabled="!ready"
                @click="confirmAction('commit')">确认生效（扣年假 + 记主值补休）</el-button>
            </template>
          </div>
        </div>
      </div>
      <div class="att-toolbar spread schedule-link">
        <span>主值 / 副值实时读取自<strong>「部门值班排班（月历）」</strong>，{{ committed ? '已入账的个人明细按生效时的排班保留。' : '无需重复录入。' }}</span>
        <el-button v-if="meta.permissions['attendance.view']" type="text" size="small"
          :disabled="!validRange || dirty" @click="$emit('jump-schedule', form.start_date.slice(0, 7))">
          查看/调整排班表 →
        </el-button>
      </div>
      <div v-if="!validRange" :class="form.start_date && form.end_date ? 'att-warning' : 'att-muted'">
        请选择有效的起止日期，含首尾共 1 至 45 天，法定假日历支持 1901 至 2099 年。
      </div>
      <div v-else-if="calendarError" class="att-warning" role="alert">
        {{ calendarError }} <el-button type="text" @click="datesChanged">重新加载日历</el-button>
      </div>
      <div v-else-if="!days.length" class="att-muted">正在读取放假日历…</div>
      <template v-else>
        <div class="compare">
          <article class="att-card">
            <div class="att-toolbar spread">
              <strong>普通部门（周日单休）</strong>
              <span class="att-chip">基础需扣年假 {{ counts.annual }} 天</span>
            </div>
            <div class="att-muted">
              所选 {{ span }} 天 = 法定 {{ counts.statutory }} 天 + 周日休 {{ counts.sunday }} 天 +
              补班抵冲 {{ counts.makeup_offset }} 天 + 放假不扣 {{ counts.welfare }} 天 + 统一年休假 {{ counts.annual }} 天
            </div>
          </article>
          <article class="att-card weekend">
            <div class="att-toolbar spread">
              <strong>外贸部（周末双休）</strong>
              <span class="att-chip teal">基础需扣年假 {{ counts.annual - counts.exempt }} 天</span>
            </div>
            <div class="att-muted">
              统一年休假 {{ counts.annual }} 天 − 周六免扣 {{ counts.exempt }} 天。
              {{ form.respect_personal_rest_days ? '调休上班日除外，个人基数以明细为准。' : '已关闭个人周休免扣。' }}
            </div>
          </article>
        </div>
        <div class="att-toolbar spread">
          <h4 class="att-title">放假日期安排</h4>
          <span class="att-muted">法定假、周日锁定{{ editable ? '，点击其余日期切换' : '' }}</span>
          <div class="att-toolbar legend">
            <span v-for="(label, mode) in labels" :key="mode" :class="mode">{{ label }}</span>
          </div>
        </div>
        <div class="calendar">
          <button v-for="day in days" :key="day.date" type="button" class="day-card"
            :class="day.mode" :disabled="day.locked || !editable" @click="cycle(day)">
            <span class="att-toolbar spread">
              <strong>{{ day.date.slice(5) }} {{ week[day.weekday - 1] }}</strong>
              <span class="day-tag"><i v-if="day.locked" class="el-icon-lock" />
                {{ day.statutory_name || labels[day.mode] }}
              </span>
            </span>
            <span class="att-muted">{{ day.date }}<template v-if="day.duty_schedules"> · 排班 {{ dutyCount(day) }} 人</template></span>
            <span v-if="day.weekday === 6 && day.mode === 'annual'" class="saturday">
              {{ day.exempt ? '外贸周六双休自动免扣' : (day.company_day_source === 'company_workday' ? '公司调休上班日' : '周休免扣已关闭') }}
            </span>
          </button>
        </div>
        <div v-if="dirty" class="att-muted">保存草稿后读取排班人数、核算逐人明细，再确认生效。</div>
      </template>
    </template>

    <template v-if="ready">
      <div class="stats">
        <article class="att-card">
          <div class="att-muted">实扣年假合计</div>
          <strong>{{ detail.summary.final_deduct_days }} 天</strong>
          <div class="att-muted">{{ rows.length }} 人 · 提前透支 {{ detail.summary.overdraft_count }} 人</div>
        </article>
        <article class="att-card">
          <div class="att-muted">读取考勤排班 · 值班免扣</div>
          <strong class="green">{{ filtered.duty.length }} 人 / 抵 {{ detail.summary.duty_annual_offset_days }} 天</strong>
          <div class="att-muted">仅计本人适用的统一年休假日</div>
        </article>
        <article class="att-card">
          <div class="att-muted">{{ compTitle }}转入「补休账本」</div>
          <strong class="teal-text">+{{ detail.summary.duty_comp_credit_days }} 天</strong>
          <div class="att-muted">{{ schemeText }}</div>
        </article>
        <article class="att-card">
          <div class="att-muted">补班抵冲 / 无年假</div>
          <strong class="amber">{{ counts.makeup_offset }} 天 / {{ withoutLeave }} 人</strong>
          <div class="att-muted">法定假与周休值班按原考勤结算</div>
        </article>
      </div>
      <div class="att-toolbar spread">
        <h4 class="att-title">逐人核对抵扣与补休明细</h4>
        <div class="att-toolbar filters">
          <button v-for="(label, key) in filters" :key="key" type="button" class="pill" :class="key"
            :aria-pressed="filter === key" @click="filter = key; page = 1">
            {{ label }} <span>{{ filtered[key].length }}</span>
          </button>
        </div>
      </div>
      <div v-if="meta.department_legacy_id && canManage" class="att-muted">
        汇总和明细仅显示当前部门，批次生效或撤销会影响全公司。
      </div>
      <div v-if="!committed && filtered.missing.some(canOverride)" class="att-warning">
        待补社保员工如有应扣日期，请补录社保或逐人明确处理方式。沿用默认方式也需点击确认。
      </div>
      <table v-if="pageRows.length" class="att-table">
        <colgroup><col style="width:16%"><col style="width:12%"><col style="width:13%"><col style="width:16%">
          <col style="width:13%"><col style="width:11%"><col style="width:19%"></colgroup>
        <thead><tr>
          <th>员工 / 考勤制度</th><th>工龄 / 法定</th><th>本人应扣基数</th><th>已读排班（主/副值）</th>
          <th class="amount">实扣年假</th><th class="amount">计入补休</th><th>处理口径</th>
        </tr></thead>
        <tbody>
          <tr v-for="row in pageRows" :key="row.user_legacy_id" :class="{ 'has-duty': hasDuty(row) }">
            <td data-label="员工 / 考勤制度">
              <div>
                <strong>{{ row.user_name }}</strong> <span class="att-muted">{{ row.department_name || '—' }}</span>
                <div><span class="att-chip" :class="row.rest_mode === 'weekend' ? 'teal' : 'is-muted'">
                  {{ row.rest_label || '—' }}
                </span></div>
              </div>
            </td>
            <td data-label="工龄 / 法定">
              <div>
                <span v-if="row.social_missing" class="att-chip is-warn">待补社保</span>
                <span v-else>{{ row.work_years }} 年</span>
                <div class="att-muted">法定 {{ row.statutory_days }} 天</div>
              </div>
            </td>
            <td data-label="本人应扣基数">
              <div>
                <strong>{{ row.person_base_days }} 天</strong>
                <div v-if="row.personal_rest_exempt_days" class="att-muted teal-text">周休免 {{ row.personal_rest_exempt_days }} 天</div>
                <div v-else class="att-muted">统扣 {{ row.company_annual_days }} 天</div>
              </div>
            </td>
            <td data-label="已读排班（主/副值）">
              <div v-if="hasDuty(row)">
                <span v-if="row.duty_primary_days" class="att-chip">主值 {{ row.duty_primary_days }} 天</span>
                <span v-if="row.duty_secondary_days" class="att-chip is-muted">副值 {{ row.duty_secondary_days }} 天</span>
                <div class="att-muted">{{ dutyDates(row) }}</div>
              </div>
              <span v-else class="att-muted">无统筹值班</span>
            </td>
            <td data-label="实扣年假" class="amount">
              <div>
                <el-input-number v-if="canOverride(row) && row.under_one_year_action === 'deduct_annual'"
                  :key="inputKey" size="mini" :controls="false" :min="0" :max="row.person_base_days" :precision="2"
                  :value="row.final_deduct_days" :aria-label="row.user_name + '实扣年假'"
                  @change="changeDeduction(row, $event)" @keyup.enter.native="$event.target.blur()" />
                <strong v-else>{{ row.final_deduct_days }}</strong> 天
                <div v-if="row.manual_deduct_days != null" class="att-muted">
                  原算 {{ row.auto_deduct_days }} 天
                  <el-button v-if="canOverride(row)" size="mini" type="text"
                    @click="saveItemOverride(row, { manual_deduct_days: null })">恢复</el-button>
                </div>
                <div v-if="row.is_overdraft"><span class="att-chip is-warn">提前透支</span></div>
              </div>
            </td>
            <td data-label="计入补休" class="amount">
              <span :class="row.duty_comp_credit_days ? 'att-chip teal' : 'att-muted'">+{{ row.duty_comp_credit_days }} 天</span>
            </td>
            <td data-label="处理口径">
              <div>
                <template v-if="canOverride(row) && needsAction(row)">
                  <el-select :value="actions[row.under_one_year_action] ? row.under_one_year_action : ''"
                    size="mini" popper-class="att-popper" placeholder="选择处理方式"
                    aria-label="放假处理方式" @change="changeAction(row, $event)">
                    <el-option v-for="(name, key) in actions" :key="key" :label="name" :value="key" />
                  </el-select>
                  <el-button v-if="row.social_missing && actions[row.under_one_year_action]" type="text" size="mini"
                    @click="changeAction(row, row.under_one_year_action)">确认当前方式</el-button>
                </template>
                <template v-else>
                  {{ actions[row.under_one_year_action] || '统一抵扣年假' }}
                  <el-button v-if="canOverride(row) && actions[row.under_one_year_action]" type="text" size="mini"
                    @click="changeAction(row, null)">恢复按规则计算</el-button>
                </template>
                <div v-if="row.duty_annual_offset_days" class="att-muted">值班免扣 {{ row.duty_annual_offset_days }} 天</div>
                <div v-if="row.personal_leave_days" class="att-muted">事假 {{ row.personal_leave_days }} 天</div>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <el-empty v-else :image-size="64" description="当前范围没有匹配的员工" />
      <attendance-pager class="item-pager" :page="page" :per-page="perPage" :total="filtered[filter].length"
        unit="人" @change="changePage" />
    </template>

    <div v-if="confirmation && canManage" key="confirm-plan" class="att-dialog-host">
      <el-dialog :visible="true" custom-class="att-dialog" append-to-body width="560px" :lock-scroll="false"
        :title="confirmation.title" :close-on-click-modal="false" :close-on-press-escape="!saving"
        :show-close="!saving" @close="confirmation = null">
        <h4 class="att-title">{{ confirmation.plan.name }}</h4>
        <p>{{ confirmation.plan.start_date }} 至 {{ confirmation.plan.end_date }} · {{ confirmation.plan.leave_year }} 年年假</p>
        <div v-if="confirmation.action === 'delete'" class="att-warning">
          删除全公司统筹草稿后，逐人调整将一并删除。已产生的历史账本流水保留。
        </div>
        <div v-else class="att-warning">
          本次{{ confirmation.action === 'commit' ? '入账' : '冲回' }}影响全公司 {{ confirmation.summary.staff_count }} 人，
          涉及年假 {{ confirmation.summary.final_deduct_days }} 天、补休 {{ confirmation.summary.duty_comp_credit_days }} 天。
          {{ confirmation.action === 'commit' ? '以生效时最新排班、档案和规则为准。' : '按原入账明细冲回，批次恢复为草稿。' }}
        </div>
        <div slot="footer" class="att-toolbar">
          <el-button :disabled="saving" @click="confirmation = null">返回核对</el-button>
          <el-button type="success" :loading="saving" @click="executeAction">{{ confirmation.title }}</el-button>
        </div>
      </el-dialog>
    </div>
  </section>
</template>

<script>
import {
  listAnnualLeavePlans, getAnnualLeavePlan, createAnnualLeavePlan, updateAnnualLeavePlan,
  deleteAnnualLeavePlan, commitAnnualLeavePlan, revertAnnualLeavePlan, saveAnnualLeavePlanItemOverride,
  getAttendanceHolidays, getAnnualLeaveRules
} from '@/api/erp/attendance'
import { canTarget, rangeDays } from './records'
import { week, weekday } from './schedule'
import AttendancePager from './AttendancePager.vue'

const modes = ['annual', 'makeup_offset', 'welfare']
const titles = { commit: '确认生效', revert: '确认撤销入账', delete: '确认删除草稿' }

function planForm(plan) {
  return {
    name: plan.name, start_date: plan.start_date, end_date: plan.end_date, leave_year: plan.leave_year,
    respect_personal_rest_days: !!Number(plan.respect_personal_rest_days), day_modes: { ...plan.day_modes }
  }
}

export default {
  name: 'AttendanceAnnualPlanPanel',
  components: { AttendancePager },
  props: {
    meta: { type: Object, required: true },
    canManage: Boolean,
    initialPlanId: Number
  },
  data() {
    return {
      week,
      dateFields: [{ key: 'start_date', label: '开始日期' }, { key: 'end_date', label: '结束日期' }],
      labels: { statutory: '法定假', sunday: '周日休', annual: '统一年休假', makeup_offset: '调休补班抵冲', welfare: '放假不扣' },
      filters: { all: '全部', duty: '有排班值班', weekend: '外贸双休', overdraft: '提前透支', junior: '工龄<1年', missing: '待补社保' },
      actions: { personal_leave: '按事假处理', no_leave: '不休/正常出勤', waive: '公司特批免扣' },
      batches: { items: [], total: 0, page: 1, per_page: 10 },
      selectedId: this.initialPlanId || null, detail: null, form: null, confirmation: null, detailDepartment: null,
      calendars: {}, calendarError: '', calendarSerial: 0,
      page: 1, perPage: 10, filter: 'all', inputKey: 0,
      loading: false, saving: false, error: '', serial: 0
    }
  },
  computed: {
    busy() { return this.loading || this.saving },
    options() {
      const { items } = this.batches
      const plan = this.detail?.plan
      return plan && !items.some(b => b.id === plan.id) ? [plan, ...items] : items
    },
    creating() { return !!this.form && !this.selectedId },
    committed() { return this.detail?.plan.status === 'committed' },
    editable() { return this.canManage && !this.committed && !this.busy && !this.error },
    dirty() {
      return !!this.form && (!this.detail || JSON.stringify(this.form) !== JSON.stringify(planForm(this.detail.plan)))
    },
    sameDepartment() { return this.detailDepartment === (this.meta.department_legacy_id ?? null) },
    ready() { return !!this.detail && this.sameDepartment && !this.dirty && !this.error },
    span() { return this.form ? rangeDays(this.form.start_date, this.form.end_date) : 0 },
    validRange() {
      return this.span >= 1 && this.span <= 45 && this.form.start_date >= '1901-01-01' && this.form.end_date <= '2099-12-31'
    },
    years() {
      if (!this.validRange) return []
      return [...new Set([this.form.start_date, this.form.end_date].map(date => Number(date.slice(0, 4))))]
    },
    // 未保存的日期只能使用考勤法定日历。逐人扣假、补休和有权查看的排班均由已保存批次接口返回。
    days() {
      if (!this.validRange || this.calendarError) return []
      const saved = new Map((this.detail?.days || []).map(day => [day.date, day]))
      const result = []
      for (let i = 0; i < this.span; i++) {
        const date = new Date(Date.parse(this.form.start_date) + i * 86400000).toISOString().slice(0, 10)
        let day = saved.get(date)
        if (!day) {
          const calendar = this.calendars[date.slice(0, 4)]
          if (!calendar) return []
          const holiday = calendar.statutory_holidays.find(h => h.date === date)
          const dow = weekday(date) + 1
          day = {
            date, weekday: dow, locked: !!holiday || dow === 7, statutory_name: holiday?.name,
            mode: holiday ? 'statutory' : dow === 7 ? 'sunday' : 'welfare',
            company_day_source: calendar.company_workdays.includes(date) ? 'company_workday' : null
          }
        }
        const mode = day.locked ? day.mode : this.form.day_modes[date] || 'welfare'
        const exempt = this.form.respect_personal_rest_days && mode === 'annual' &&
          day.weekday === 6 && day.company_day_source !== 'company_workday'
        result.push({ ...day, mode, exempt, duty_schedules: this.sameDepartment ? day.duty_schedules : null })
      }
      return result
    },
    counts() {
      const counts = { statutory: 0, sunday: 0, annual: 0, makeup_offset: 0, welfare: 0, exempt: 0 }
      for (const day of this.days) {
        counts[day.mode]++
        if (day.exempt) counts.exempt++
      }
      return counts
    },
    canSave() {
      return this.editable && this.dirty && this.form.name.trim() && this.days.length > 0 &&
        this.years.includes(this.form.leave_year)
    },
    rows() { return this.detail?.items || [] },
    filtered() {
      return {
        all: this.rows,
        duty: this.rows.filter(this.hasDuty),
        weekend: this.rows.filter(row => row.rest_mode === 'weekend'),
        overdraft: this.rows.filter(row => row.is_overdraft),
        junior: this.rows.filter(row => !row.social_missing && row.work_years < 1),
        missing: this.rows.filter(row => row.social_missing)
      }
    },
    withoutLeave() { return this.rows.filter(row => !row.social_missing && !row.statutory_days).length },
    pageRows() { return this.filtered[this.filter].slice((this.page - 1) * this.perPage, this.page * this.perPage) },
    compTitle() {
      const rules = this.detail.rules
      if (rules.duty_scheme !== 'scheme_a') return '值班补贴'
      return rules.scheme_a_secondary_extra_comp ? '主副值补贴' : '主值补贴'
    },
    schemeText() {
      const rules = this.detail.rules
      if (rules.duty_scheme === 'scheme_a') {
        return '方案 A · 主值 +' + rules.scheme_a_primary_extra_comp + ' 天 / 副值 +' + rules.scheme_a_secondary_extra_comp + ' 天'
      }
      if (rules.duty_scheme === 'scheme_b') return rules.scheme_b_excess_to_comp ? '方案 B · 超出抵扣部分转入补休' : '方案 B · 仅抵扣年假'
      return '方案 C · 只免扣当日年假'
    }
  },
  watch: {
    'meta.department_legacy_id'() {
      this.confirmation = null
      this.resetRows()
      this.refresh()
    }
  },
  created() { this.refresh() },
  beforeDestroy() {
    this.serial++
    this.calendarSerial++
  },
  methods: {
    resetRows() {
      this.filter = 'all'
      this.page = 1
      this.perPage = 10
    },
    changePage(page, perPage) {
      this.page = page
      this.perPage = perPage
    },
    async changeBatchPage(page, perPage) {
      if (this.busy) return
      const serial = ++this.serial
      this.loading = true
      try {
        const result = await listAnnualLeavePlans({ page, per_page: perPage })
        if (serial === this.serial) this.batches = result
      } catch (error) {
        if (serial === this.serial) this.$message.error(error.userMessage || '统筹批次加载失败')
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    selectPlan(id) {
      if (this.busy || this.dirty) return
      this.selectedId = id
      this.resetRows()
      this.reload()
    },
    reload() {
      if (this.busy) return
      this.calendarSerial++
      this.form = this.detail = null
      this.calendarError = ''
      this.refresh()
    },
    async refresh() {
      if (this.saving || this.creating) return
      const serial = ++this.serial
      const editing = this.dirty
      const version = this.detail?.plan.business_version
      this.loading = true
      this.error = ''
      try {
        const per_page = this.batches.per_page
        let page = this.batches.page
        let result = await listAnnualLeavePlans({ page, per_page })
        if (serial !== this.serial) return
        if (!result.items.length && page > 1) {
          page = Math.max(1, Math.ceil(result.total / per_page))
          result = await listAnnualLeavePlans({ page, per_page })
          if (serial !== this.serial) return
        }
        this.batches = result
        const id = this.selectedId || result.items[0]?.id || null
        const params = { department_legacy_id: this.meta.department_legacy_id ?? undefined }
        const detail = id ? await getAnnualLeavePlan(id, params) : null
        if (serial !== this.serial) return
        if (editing && version !== detail?.plan.business_version) {
          this.error = '其他人已改动这份草稿，请先核对修改后重新加载。'
          return
        }
        this.detail = detail
        this.detailDepartment = params.department_legacy_id ?? null
        this.selectedId = id
        this.$emit('select-plan', id)
        if (!editing) this.form = detail ? planForm(detail.plan) : null
        this.page = Math.min(this.page, Math.max(1, Math.ceil(this.filtered[this.filter].length / this.perPage)))
      } catch (error) {
        if (serial !== this.serial) return
        this.error = error.userMessage || '统筹明细加载失败，请重试'
        if (error.response?.status === 404) this.selectedId = null
        this.form = this.detail = null
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    async createDraft() {
      if (this.busy || !this.canManage || this.dirty) return
      const serial = ++this.serial
      this.loading = true
      try {
        const rules = await getAnnualLeaveRules()
        if (serial !== this.serial) return
        this.calendarSerial++
        this.detail = this.selectedId = null
        this.form = planForm({ name: '', start_date: '', end_date: '', leave_year: null,
          respect_personal_rest_days: rules.respect_personal_rest_days })
        this.error = this.calendarError = ''
        this.resetRows()
      } catch (error) {
        this.$message.error(error.userMessage || '无法读取年假规则')
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    async datesChanged() {
      const serial = ++this.calendarSerial
      this.calendarError = ''
      if (!this.validRange) return
      if (this.years.length === 1) this.form.leave_year = this.years[0]
      else if (!this.detail || !this.years.includes(this.detail.plan.leave_year) ||
        this.detail.plan.start_date.slice(0, 4) === this.detail.plan.end_date.slice(0, 4)) this.form.leave_year = null
      try {
        const years = this.years.filter(year => !this.calendars[year])
        const results = await Promise.all(years.map(year => getAttendanceHolidays({ year })))
        if (serial === this.calendarSerial) results.forEach(calendar => this.$set(this.calendars, calendar.year, calendar))
      } catch (error) {
        if (serial === this.calendarSerial) this.calendarError = error.userMessage || '无法识别法定假日期，请重新加载日历。'
      }
    },
    cycle(day) {
      if (!this.editable || day.locked) return
      this.$set(this.form.day_modes, day.date, modes[(modes.indexOf(day.mode) + 1) % modes.length])
    },
    dutyCount(day) { return new Set(day.duty_schedules.map(s => s.user_legacy_id)).size },
    hasDuty(row) { return !!(row.duty_primary_days || row.duty_secondary_days) },
    dutyDates(row) {
      return row.duty_dates_json.map(s => s.date.slice(5) + (s.role === 'primary' ? '（主）' : '（副）')).join('、')
    },
    canOverride(row) {
      return !this.committed && canTarget(this.meta, 'attendance.annual_leave.manage', row.department_legacy_id, row.user_legacy_id)
    },
    needsAction(row) { return row.social_missing || row.work_years < 1 || !row.statutory_days },
    changeDeduction(row, value) {
      if (value === row.final_deduct_days) return
      this.saveItemOverride(row, { manual_deduct_days: value ?? null })
    },
    changeAction(row, action) {
      // 非扣年假方式必须同步清除旧的手工扣假，避免事假和年假重复计入同一天。
      this.saveItemOverride(row, { under_one_year_action: action, manual_deduct_days: null })
    },
    saveItemOverride(row, changes) {
      if (this.busy || !this.ready || !this.canOverride(row)) return
      const payload = { ...changes, expected_version: this.detail.plan.business_version }
      this.write(() => saveAnnualLeavePlanItemOverride(this.selectedId, row.user_legacy_id, payload), '已保存个人调整')
    },
    saveDraft() {
      if (!this.canSave) return
      const data = { ...this.form, name: this.form.name.trim(), day_modes: {} }
      for (const day of this.days) {
        if (!day.locked) data.day_modes[day.date] = day.mode
      }
      if (this.creating) return this.write(() => createAnnualLeavePlan(data), '草稿已创建')
      data.expected_version = this.detail.plan.business_version
      this.write(() => updateAnnualLeavePlan(this.selectedId, data), '草稿已保存')
    },
    async confirmAction(action) {
      if (!this.canManage || !this.ready || this.busy) return
      const serial = ++this.serial
      this.loading = true
      try {
        // 部门筛选仅裁剪可见明细，整批写入必须展示未按部门过滤的影响人数与天数。
        const { plan, summary } = await getAnnualLeavePlan(this.selectedId)
        if (serial !== this.serial) return
        if (plan.business_version !== this.detail.plan.business_version || plan.status !== this.detail.plan.status) {
          this.error = '批次已变更，请重新加载后核对。'
          return
        }
        this.confirmation = { action, title: titles[action], plan, summary }
      } catch (error) {
        if (serial === this.serial) this.$message.error(error.userMessage || '无法读取全公司统筹汇总')
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    executeAction() {
      if (!this.canManage || !this.confirmation || this.busy) return
      const { plan, action } = this.confirmation
      const payload = { expected_version: plan.business_version }
      if (action === 'delete') return this.write(() => deleteAnnualLeavePlan(plan.id), '已删除草稿')
      if (action === 'commit') return this.write(() => commitAnnualLeavePlan(plan.id, payload), '放假统筹已生效', true)
      this.write(() => revertAnnualLeavePlan(plan.id, payload), '已撤销入账，批次恢复为草稿', true)
    },
    async write(request, message, changed = false) {
      this.saving = true
      try {
        const result = await request()
        if (this._isDestroyed) return
        this.selectedId = result.deleted ? null : result.id
        if (result.deleted) this.resetRows()
        // 逐人调整后保留当前表格和页码，重读期间不折叠页面，避免滚动位置跳回顶部。
        if (!result.user_legacy_id) this.form = this.detail = null
        this.inputKey++
        this.$message.success(message)
        if (changed) this.$emit('changed')
      } catch (error) {
        if (this._isDestroyed) return
        this.inputKey++
        // 写入超时时服务端可能已提交，保留重新读取入口，禁止自动重发同一笔统筹。
        if (!error.response || error.response.status >= 500) this.error = '暂无法确认写入结果，请重新加载并核对批次及账本。'
        else if ([403, 404, 409].includes(error.response.status)) this.error = error.userMessage || '批次或权限已变化，请刷新。'
        else this.$message.error(error.userMessage || '无法保存放假统筹')
        return
      } finally {
        this.saving = false
        this.confirmation = null
      }
      this.refresh()
    }
  }
}
</script>

<style scoped>
.annual-plan {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  min-height: 100px;
}

.spread {
  justify-content: space-between;
}

.batches {
  flex: 1 1 320px;
}

.batches .el-select {
  flex: 1 1 240px;
  max-width: min(400px, 100%);
}

.batch-pager,
.item-pager,
.att-title {
  margin: 0;
}

.plan-config {
  display: grid;
  gap: 12px;
  padding: 14px 16px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
}

.plan-fields label {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 6px;
  align-items: center;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
}

.plan-fields .el-input {
  width: 190px;
  max-width: 100%;
}

.plan-fields .el-date-editor {
  width: 148px;
}

.plan-config .el-checkbox {
  white-space: normal;
  margin-right: 0;
}

.plan-config ::v-deep .el-checkbox__label {
  font-size: 13px;
}

.plan-config ::v-deep .is-checked .el-checkbox__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}

.plan-config ::v-deep .is-checked .el-checkbox__label,
.green {
  color: #008b4b;
}

.plan-config ::v-deep .el-checkbox__inner:hover,
.plan-config ::v-deep .is-focus .el-checkbox__inner {
  border-color: #008b4b;
}

.el-button.danger {
  background: #fef2f2;
  color: #b91c1c;
  border-color: #fecaca;
}

.schedule-link {
  padding: 8px 14px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #006334;
  border: 1px solid #bbf7d0;
}

.schedule-link > span {
  flex: 1 1 400px;
}

.compare,
.stats {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.compare .att-card,
.stats .att-card {
  padding: 11px 14px;
}

.compare .att-muted {
  margin-top: 5px;
}

.compare .weekend,
.att-chip.teal {
  background: #f0fdfa;
  border-color: #99f6e4;
  color: #0f766e;
}

.legend {
  font-size: 12px;
  color: #64748b;
}

.legend span::before {
  content: '';
  display: inline-block;
  vertical-align: middle;
  width: 9px;
  height: 9px;
  margin-right: 4px;
  border-radius: 3px;
  background: #e2e8f0;
}

.legend .annual::before,
.annual .day-tag {
  color: #fff;
  background: #008b4b;
}

.legend .makeup_offset::before,
.makeup_offset .day-tag {
  color: #fff;
  background: #b45309;
}

.legend .sunday::before {
  background: #94a3b8;
}

.legend .statutory::before {
  background: #dc2626;
}

.calendar {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 175px), 1fr));
  gap: 8px;
}

.day-card {
  padding: 9px 10px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  text-align: left;
  background: #fff;
  font: inherit;
  color: inherit;
  font-size: 12px;
}

.day-card:not(:disabled) {
  cursor: pointer;
}

.day-card:not(:disabled):hover {
  border-color: #008b4b;
  box-shadow: 0 1px 4px rgba(0, 139, 75, .12);
}

.day-card > span {
  width: 100%;
  gap: 4px;
}

.day-tag {
  font-size: 11px;
  font-weight: 600;
  padding: 1px 6px;
  color: #475569;
  background: #f1f5f9;
  border-radius: 10px;
}

.day-card.annual {
  background: #f0fdf4;
  border-color: #008b4b;
}

.day-card.makeup_offset {
  background: #fffbeb;
  border-color: #f59e0b;
}

.day-card.sunday {
  background: #f8fafc;
  border-color: #cbd5e1;
}

.day-card.statutory {
  background: #fef2f2;
  border-color: #fecaca;
}

.statutory .day-tag {
  background: #fee2e2;
  color: #b91c1c;
}

.saturday,
.teal-text,
.filters .weekend {
  color: #0f766e;
}

.stats {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.stats strong {
  display: block;
  font-size: 18px;
  margin: 2px 0;
}

.filters {
  gap: 7px;
}

.pill {
  display: inline-flex;
  gap: 5px;
  align-items: center;
  padding: 5px 10px;
  color: #475569;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.pill span {
  background: #f1f5f9;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 11px;
}

.pill.weekend {
  background: #f0fdfa;
  border-color: #99f6e4;
}

.pill.overdraft,
.pill.missing {
  background: #fffbeb;
  border-color: #fde68a;
}

.filters .overdraft,
.filters .missing,
.amber {
  color: #b45309;
}

.pill:not(:disabled):hover {
  border-color: #008b4b;
}

.pill[aria-pressed="true"] {
  color: #fff;
  background: #008b4b;
  border-color: transparent;
}

.weekend[aria-pressed="true"] {
  background: #0f766e;
}

.overdraft[aria-pressed="true"],
.missing[aria-pressed="true"] {
  background: #b45309;
}

.pill[aria-pressed="true"] span {
  background: rgba(255, 255, 255, .24);
}

.att-table .has-duty {
  background: #f6fef9;
}

.att-table .el-input-number {
  width: 70px;
  max-width: calc(100% - 20px);
}

.att-table ::v-deep .el-input-number .el-input__inner {
  text-align: right;
  padding: 0 6px;
  font-weight: 600;
}

.att-table .el-select {
  width: 152px;
}

@media (min-width: 1181px) {
  .att-table .amount {
    text-align: right;
  }
}

@media (max-width: 1180px) {
  .compare {
    grid-template-columns: minmax(0, 1fr);
  }
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .plan-fields {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: start;
  }
  .plan-fields label,
  .plan-fields .el-input {
    width: 100%;
  }
  .actions {
    gap: 6px;
  }
}

@media (max-width: 480px) {
  .plan-config {
    padding: 10px;
  }
  .stats {
    grid-template-columns: minmax(0, 1fr);
  }
  .calendar {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 135px), 1fr));
  }
}
</style>
