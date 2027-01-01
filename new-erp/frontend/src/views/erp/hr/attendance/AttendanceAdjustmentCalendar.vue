<template>
  <div class="adjust-form" :class="{ 'with-counts': headcounts }">
    <div class="att-toolbar month-nav">
      <div class="att-toolbar">
        <el-button icon="el-icon-arrow-left" aria-label="上月" :disabled="month === '1000-01'" @click="stepMonth(-1)" />
        <el-date-picker :value="month" size="small" type="month" value-format="yyyy-MM" popper-class="att-popper"
          :clearable="false" :editable="false" aria-label="调整月份" @input="showMonth" />
        <el-button icon="el-icon-arrow-right" aria-label="下月" :disabled="month === '9999-12'" @click="stepMonth(1)" />
      </div>
      <span class="att-muted">单击切换，Shift 连选，按住拖动可多选，点灰色日期跨月</span>
    </div>
    <div v-if="error && !stale" class="att-warning" role="alert">
      {{ error }}
      <el-button type="text" @click="showMonth(month)">重新读取</el-button>
    </div>
    <div ref="grid" v-loading="loading" class="adjust-grid" :class="{ 'is-dragging': gesture && gesture.active }"
      :aria-busy="loading" @touchmove="onTouchMove" @contextmenu="onContextMenu">
      <span v-for="label in week" :key="label" class="weekday">{{ label }}</span>
      <button v-for="day in days" :key="day.date" type="button" class="cell"
        :disabled="blocked || !day.available || (day.inMonth && (!day.badge || !brush))"
        :data-cal-date="day.available ? day.date : null"
        :class="[previewClass(day.date), { 'is-outside': !day.inMonth, located: day.inMonth && day.date === focusedDate,
          today: day.date === today, custom: headcounts && day.badge && day.badge.custom }]"
        :aria-pressed="day.inMonth ? !!pending[day.date] : null" :aria-label="day.title" :title="day.title"
        @pointerdown="startGesture($event, day)" @click="clickDay($event, day)">
        <span class="day-head">
          <b>{{ day.label }}</b>
          <span v-if="day.badge" class="badge" :class="day.badge.tone">
            <span class="badge-full">{{ day.badge.text }}</span>
            <span v-if="headcounts" class="badge-short">{{ shortType(day.badge) }}</span>
          </span>
        </span>
        <template v-if="headcounts">
          <span v-if="day.badge" class="current">
            <span>{{ day.badge.counts.primary }}主</span><span v-if="day.badge.counts.secondary">·{{ day.badge.counts.secondary }}副</span>
          </span>
          <span v-if="day.change" class="target">
            <span>拟:</span><span v-if="day.change.mode === 'default'">默认</span>
            <template v-else>
              <span>{{ day.change.primary }}主</span><span v-if="day.change.secondary">·{{ day.change.secondary }}副</span>
            </template>
          </span>
        </template>
        <span v-else-if="day.change" class="target" :class="day.change.mode">
          <span class="long">拟改：{{ day.target }}</span>
          <span class="short">{{ shortTargets[day.change.mode] }}</span>
        </span>
      </button>
    </div>
    <div>
      <div class="att-toolbar pending-head">
        <div>
          <strong aria-live="polite">本次待保存变更（共 {{ changes.length }} 天）</strong>
          <span class="att-muted">最多 {{ limit }} 天</span>
        </div>
        <el-button v-if="changes.length" type="text" @click="clearPending">清空全部</el-button>
      </div>
      <ul v-if="changes.length" class="pending-list">
        <li v-for="change in changes" :key="change.date">
          <span>{{ change.date }} {{ week[weekday(change.date)] }}</span>
          <span class="transition">
            <template v-if="headcounts">
              原 {{ countText(originals[change.date].counts) }} → <strong>{{ targetText(change) }}</strong>
            </template>
            <template v-else>{{ originals[change.date].title }} → <strong>{{ targetText(change) }}</strong></template>
          </span>
          <button type="button" class="remove" :disabled="blocked" :aria-label="'移除 ' + change.date"
            @click="remove(change.date)">×</button>
        </li>
      </ul>
    </div>
  </div>
</template>

<script>
import { getCompanyAttendanceCalendar, getMonthlyDutySchedules } from '@/api/erp/attendance'
import { dayBadge, week, weekday } from './schedule'

const dayMs = 86400000

function utcDate(stamp) {
  return new Date(stamp).toISOString().split('T')[0]
}

function validDate(date) {
  return /^[1-9]\d{3}-\d{2}-\d{2}$/.test(date) && Number.isFinite(Date.parse(date)) &&
    new Date(date).toISOString().slice(0, 10) === date
}

export default {
  name: 'AttendanceAdjustmentCalendar',
  props: {
    departmentId: { type: Number, default: null },
    departmentCalendar: { type: Object, default: null },
    companyCalendarVersion: Number,
    company: Boolean,
    canDepartment: Boolean,
    headcounts: Boolean,
    initialMonth: { type: String, required: true },
    initialDate: { type: String, default: '' },
    disabled: Boolean,
    brush: Object,
    value: { type: Array, required: true }
  },
  data() {
    return {
      week, limit: 62,
      month: this.initialDate.slice(0, 7) || this.initialMonth, today: '',
      focusedDate: this.initialDate, lastClickedDate: this.headcounts ? this.initialDate : '', gesture: null,
      shortTargets: { rest_day: '拟休', workday: '拟班', holiday: '拟假', default: '默认' },
      months: {}, originals: {}, version: null, companyVersion: null,
      loading: false, stale: '', error: '', serial: 0
    }
  },
  computed: {
    changes() { return this.value },
    pending() { return Object.fromEntries(this.value.map(row => [row.date, row])) },
    blocked() { return !!(this.disabled || this.stale || this.loading) },
    status() {
      return {
        ready: !this.loading && !this.stale && !this.error && this.version !== null,
        loading: this.loading, today: this.today, version: this.version, companyVersion: this.companyVersion
      }
    },
    targets() {
      return {
        rest_day: '调休休息', workday: '调休上班',
        holiday: this.company ? '公司放假' : '部门节假日', default: '恢复默认'
      }
    },
    gridDates() {
      // 以周一为第一列，跨月、跨年和夏令时均按 UTC 日历日连续排列。
      const first = this.month + '-01'
      const monday = Date.parse(first) - weekday(first) * dayMs
      return Array.from({ length: 42 }, (_, i) => utcDate(monday + i * dayMs))
    },
    days() {
      return this.gridDates.map(date => {
        const inMonth = date.slice(0, 7) === this.month
        const available = validDate(date)
        const number = Number(date.slice(-2))
        const label = !inMonth && number === 1 ? Number(date.slice(-5, -3)) + '月1日' : number
        const badge = this.originals[date]
        const change = this.pending[date]
        const target = change?.mode === 'holiday' && !this.company ? '节假日' : this.targets[change?.mode]
        let title = date + (badge ? ' ' + badge.title : '')
        if (this.headcounts && badge) {
          title += (badge.custom ? ' · 已指定 ' : ' · 默认 ') + this.countText(badge.counts)
        }
        if (change) title += ' → ' + this.targetText(change)
        if (!inMonth) title += available ? ' · 点击跳转至 ' + date : ' · 超出可选范围'
        return { date, inMonth, available, label, badge, target, title, change }
      })
    }
  },
  watch: {
    status(value) { this.$emit('status', value) },
    stale(value) { if (value) this.$emit('stale', value) },
    blocked(value) { if (value) this.cancelGesture() }
  },
  created() {
    this._monthRequests = new Map()
    this.loadMonths()
  },
  deactivated() { this.cancelGesture() },
  beforeDestroy() {
    this.serial++
    this.cancelGesture()
  },
  methods: {
    weekday,
    countText(counts) { return counts.primary + '主/' + counts.secondary + '副' },
    targetText(change) {
      if (!this.headcounts) return change.name || this.targets[change.mode]
      return change.mode === 'default' ? '恢复默认' : '新 ' + this.countText(change)
    },
    shortType(badge) { return { rest: '休', holiday: '假', work: '班', normal: '班' }[badge.tone] },
    stepMonth(delta) {
      const [year, month] = this.month.split('-').map(Number)
      this.showMonth(new Date(Date.UTC(year, month - 1 + delta, 1)).toISOString().slice(0, 7))
    },
    async showMonth(month, date = '') {
      if (this.blocked || !validDate(month + '-01')) return
      this.cancelGesture()
      if (month !== this.month || date) this.$emit('navigate', month, date)
      this.month = month
      this.focusedDate = date
      if (await this.loadMonths() && date && this.focusedDate === date) {
        await this.$nextTick()
        this.$refs.grid?.querySelector('.located')?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
      }
    },
    // 同一范围内，跳转和拖选可以直接等候已发出的邻月请求。切换范围后丢弃旧请求和版本。
    requestMonth(month) {
      if (this.months[month]) return Promise.resolve()
      if (this._monthRequests.has(month)) return this._monthRequests.get(month)
      const serial = this.serial
      const request = this.readMonth(month).finally(() => {
        if (serial === this.serial) this._monthRequests.delete(month)
      })
      this._monthRequests.set(month, request)
      return request
    },
    async readMonth(month) {
      const serial = this.serial
      const initial = this.departmentCalendar
      let result
      if (this.company) {
        result = await getCompanyAttendanceCalendar({ month })
      } else if (initial && initial.department_legacy_id === this.departmentId && initial.month === month &&
          initial.company_calendar_version === this.companyCalendarVersion) {
        result = initial
      } else {
        result = await getMonthlyDutySchedules({ department_legacy_id: this.departmentId, month })
      }
      if (serial !== this.serial || this.stale) return
      if (this.headcounts && result.days.some(day => !day.role_headcounts)) {
        this.stale = '未读取到排班人数，请刷新后重新选择。'
        return
      }
      const version = this.company ? result.expected_version : result.rule_expected_version
      const companyVersion = this.company ? version : result.company_calendar_version
      // 即使是预载月份也必须使用同一套版本，不能把旧月历的待改项带上新锁提交。
      if (result.month !== month || (!this.company && (!result.can_manage_rule || result.department_legacy_id !== this.departmentId)) ||
          !Number.isInteger(version) || !Number.isInteger(companyVersion) ||
          (this.version !== null && (version !== this.version || companyVersion !== this.companyVersion))) {
        this.stale = '日历或权限已变更，请刷新后重新选择。'
        return
      }
      this.version = version
      this.companyVersion = companyVersion
      this.today = result.today
      for (const day of result.days) {
        const badge = dayBadge(day)
        if (this.headcounts) {
          badge.counts = day.role_headcounts
          badge.custom = day.has_custom_headcount
          if (day.date === this.initialDate) this.$emit('initial-counts', badge.counts)
        }
        this.$set(this.originals, day.date, badge)
      }
      this.$set(this.months, month, result.days.map(day => day.date))
    },
    async loadMonths(selectionMonths) {
      const serial = this.serial
      if (!this.company && !this.canDepartment) {
        this.stale = '没有当前部门的考勤日历管理权限。'
        this.loading = false
        return false
      }
      const required = selectionMonths || [this.month]
      this.loading = required.some(month => !this.months[month])
      if (!selectionMonths) this.error = ''
      try {
        const requests = required.map(this.requestMonth)
        if (!selectionMonths) {
          const visible = new Set(this.gridDates.filter(validDate).map(date => date.slice(0, 7)))
          for (const month of visible) {
            if (month === this.month || this.months[month]) continue
            // 邻月网络失败只留空徽章，跳转或跨月标记时再按必需月份重试。
            this.requestMonth(month).catch(() => {})
          }
        }
        await Promise.all(requests)
        return serial === this.serial && !this.stale
      } catch (error) {
        if (serial === this.serial) {
          if (selectionMonths) this.$message.warning('跨月日历读取失败，已保留原选择，请重试。')
          else this.error = error.userMessage || '日历读取失败，请重新选择。'
        }
        return false
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    clearPending() {
      this.$emit('input', [])
      this.lastClickedDate = ''
    },
    remove(date) {
      this.$emit('input', this.value.filter(change => change.date !== date))
    },
    actionFor(date) {
      const change = this.pending[date]
      return change && change.mode === this.brush.mode && change.name === this.brush.name &&
        change.primary === this.brush.primary && change.secondary === this.brush.secondary ? 'remove' : 'mark'
    },
    clickDay(event, day) {
      // 拖动结束后浏览器可能再派发一次 click。键盘和辅助技术的 click 没有按下指针，仍正常响应。
      if (this.blocked || !day.available || (this._skipClick && event.detail)) return
      if (!day.inMonth) return this.showMonth(day.date.slice(0, 7), day.date)
      if (!this.brush) return
      const anchor = event.shiftKey && this.lastClickedDate ? this.lastClickedDate : day.date
      this.applySelection(anchor, day.date, this.actionFor(day.date), this.brush)
    },
    async applySelection(anchor, date, action, brush) {
      if (this.blocked) return
      const start = Math.min(Date.parse(anchor), Date.parse(date))
      const count = Math.abs(Date.parse(anchor) - Date.parse(date)) / dayMs + 1
      if (count > this.limit) return this.$message.warning('一次连续选择最多 ' + this.limit + ' 天，请缩短区间。')
      const dates = Array.from({ length: count }, (_, i) => utcDate(start + i * dayMs))
      if (action === 'mark') {
        if (new Set([...Object.keys(this.pending), ...dates]).size > this.limit) {
          return this.$message.warning('一次合计最多调整 ' + this.limit + ' 天，请减少选择后重试。')
        }
        // 先取得全段原状态再替换待改列表，防止网络失败或版本冲突只改了半段。
        const missing = [...new Set(dates.map(d => d.slice(0, 7)))].filter(month => !this.months[month])
        if (missing.length && !await this.loadMonths(missing)) return
        if (dates.some(d => !this.originals[d])) return this.$message.warning('日期信息不完整，请刷新月历后重试。')
      }
      const next = { ...this.pending }
      for (const d of dates) {
        if (action === 'remove') delete next[d]
        else next[d] = { date: d, ...brush }
      }
      this.$emit('input', Object.keys(next).sort().map(key => next[key]))
      this.lastClickedDate = date
    },
    startGesture(event, day) {
      if (event.button !== 0 || event.isPrimary === false || this.blocked || this.gesture) return
      this._skipClick = false
      if (!day.inMonth || !this.brush) return
      this.gesture = {
        id: event.pointerId, touch: event.pointerType === 'touch', x: event.clientX, y: event.clientY,
        anchorDate: day.date, currentDate: day.date, active: false, moved: false,
        dragAction: this.actionFor(day.date), brush: this.brush
      }
      this._pressTimer = setTimeout(() => { if (this.gesture) this.gesture.active = true }, 260)
      window.addEventListener('pointermove', this.moveGesture, true)
      window.addEventListener('pointerup', this.finishGesture, true)
      window.addEventListener('pointercancel', this.cancelGesture, true)
      window.addEventListener('blur', this.cancelGesture)
      window.addEventListener('keydown', this.onGestureKey, true)
    },
    onTouchMove(event) {
      // touch-action 在触摸开始时已确定。长按后通过非被动 touchmove 阻止滚动，之前仍可正常上下滑动。
      if (this.gesture?.touch && this.gesture.active && event.cancelable) event.preventDefault()
    },
    onContextMenu(event) {
      if (this.gesture?.touch) event.preventDefault()
    },
    onGestureKey(event) {
      if (event.key !== 'Escape') return
      // 先于 Element 的窗口冒泡监听取消本次操作，保留弹窗和已选日期。
      event.preventDefault()
      event.stopPropagation()
      this.cancelGesture()
    },
    moveGesture(event) {
      const drag = this.gesture
      if (!drag || event.pointerId !== drag.id) return
      // 在浏览器外松开鼠标可能收不到 pointerup，移回后不能继续沿用上一次拖选。
      if (!drag.touch && event.type === 'pointermove' && !(event.buttons & 1)) return this.cancelGesture()
      if (drag.touch && !drag.active) {
        if (Math.hypot(event.clientX - drag.x, event.clientY - drag.y) > 10) this.cancelGesture()
        return
      }
      const cell = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-cal-date]')
      if (!cell || !this.$refs.grid.contains(cell)) return
      const date = cell.dataset.calDate
      if (date === drag.currentDate) return
      drag.active = drag.moved = true
      drag.currentDate = date
    },
    previewClass(date) {
      const drag = this.gesture
      if (!drag?.active) return ''
      const { anchorDate, currentDate } = drag
      if ((date < anchorDate && date < currentDate) || (date > anchorDate && date > currentDate)) return ''
      return 'is-drag-' + drag.dragAction
    },
    finishGesture(event) {
      const drag = this.gesture
      if (!drag || event.pointerId !== drag.id) return
      this.moveGesture(event)
      if (!this.gesture) return
      this.endGesture()
      if (!drag.moved) return
      this._skipClick = true
      this.applySelection(drag.anchorDate, drag.currentDate, drag.dragAction, drag.brush)
    },
    cancelGesture(event) {
      if (!this.gesture || (event?.type === 'pointercancel' && event.pointerId !== this.gesture.id)) return
      this._skipClick = true
      this.endGesture()
    },
    endGesture() {
      clearTimeout(this._pressTimer)
      this.gesture = null
      window.removeEventListener('pointermove', this.moveGesture, true)
      window.removeEventListener('pointerup', this.finishGesture, true)
      window.removeEventListener('pointercancel', this.cancelGesture, true)
      window.removeEventListener('blur', this.cancelGesture)
      window.removeEventListener('keydown', this.onGestureKey, true)
    }
  }
}
</script>

<style scoped>
.adjust-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}
.adjust-form button:not(.el-button) {
  cursor: pointer;
  font: inherit;
  overflow-wrap: anywhere;
}
.adjust-form button:disabled {
  cursor: default;
}
.adjust-form button:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
}
.month-nav,
.pending-head {
  justify-content: space-between;
}
.month-nav .att-toolbar {
  gap: 6px;
}
.month-nav .el-date-editor {
  width: 136px;
}
.month-nav .el-button {
  padding: 7px 10px;
}
.adjust-grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  grid-template-rows: auto repeat(6, 50px);
  gap: 4px;
  user-select: none;
  -webkit-user-select: none;
  -webkit-touch-callout: none;
}
.adjust-grid.is-dragging,
.adjust-grid.is-dragging .cell {
  touch-action: none;
  cursor: crosshair;
}
.weekday {
  padding: 2px;
  border-radius: 5px;
  font-size: 12px;
  background: #f8fafc;
  color: #64748b;
  text-align: center;
}
.cell {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 2px;
  min-height: 0;
  padding: 3px 2px;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
  background: #fff;
  color: #334155;
}
.cell:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}
.cell.located {
  outline: 2px solid #008b4b;
  outline-offset: -2px;
  background: #f0fdf4;
}
.cell[aria-pressed="true"] {
  background: #f0fdf4;
  border-color: #008b4b;
  box-shadow: inset 0 0 0 1px #008b4b;
}
.cell.is-outside {
  border-color: #e2e8f0;
  background: #f8fafc;
  color: #94a3b8;
}
.cell.is-outside .badge {
  opacity: .65;
}
.cell.is-outside .target {
  opacity: .8;
}
.cell.is-outside:hover:not(:disabled) {
  border-color: #86cbaa;
  background: #f0fdf4;
  color: #00763f;
}
.adjust-grid .cell.is-drag-mark {
  border-color: #008b4b;
  background: #dcfce7;
  box-shadow: inset 0 0 0 1px #008b4b;
}
.adjust-grid .cell.is-drag-remove {
  border: 1px dashed #b45309;
  outline: none;
  background: #fffbeb;
  box-shadow: none;
}
.cell.is-drag-remove .target {
  text-decoration: line-through;
}
.day-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 2px;
  width: 100%;
  padding: 0 3px;
}
.day-head b {
  flex: none;
  white-space: nowrap;
}
.today:not(.is-outside) b {
  color: #00763f;
  text-decoration: underline;
  text-underline-offset: 2px;
}
.badge,
.target {
  border-radius: 7px;
  font-size: 12px;
  line-height: 1.4;
  max-width: 100%;
}
.badge {
  padding: 1px 4px;
  font-size: 11px;
  color: #64748b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.target {
  width: 100%;
  font-size: 11px;
  font-weight: 600;
  color: #475569;
  background: #f1f5f9;
}
.holiday {
  color: #b91c1c;
  background: #fef2f2;
}
.rest,
.rest_day {
  color: #b45309;
  background: #fffbeb;
}
.work,
.workday {
  color: #00763f;
  background: #dcfce7;
}
.short {
  display: none;
}
.badge-short {
  display: none;
}
.with-counts .adjust-grid {
  grid-template-rows: auto repeat(6, 58px);
}
.with-counts .cell {
  justify-content: flex-start;
  gap: 1px;
}
.with-counts .day-head {
  line-height: 16px;
}
.with-counts .cell.custom:not(.is-outside):not(.is-drag-remove):not(.is-drag-mark) {
  background: #eaf7ef;
}
.with-counts .custom:not(.is-outside) .current {
  font-weight: 600;
  color: #00763f;
}
.with-counts .current,
.with-counts .target {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  align-self: stretch;
  font-size: 11px;
  line-height: 15px;
}
.with-counts .target {
  color: #fff;
  background: #008b4b;
}
.with-counts .badge {
  padding-block: 0;
  line-height: 16px;
}
.pending-head {
  border-top: 1px solid #e2e8f0;
  padding-top: 8px;
  min-height: 38px;
}
.pending-head .att-muted {
  white-space: nowrap;
}
.pending-list {
  max-height: 256px;
  overflow-y: auto;
  scrollbar-gutter: stable;
  padding: 0;
  margin: 4px 0 0;
  list-style: none;
  color: #475569;
}
.pending-list li {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 10px;
  padding: 2px 0;
  border-bottom: 1px solid #f1f5f9;
}
.transition strong {
  color: #00763f;
}
.adjust-form button.remove {
  border: 0;
  border-radius: 6px;
  background: #f8fafc;
  color: #475569;
  font-size: 18px;
  line-height: 26px;
  width: 28px;
}
.adjust-form button.remove:hover {
  background: #fef2f2;
  color: #b91c1c;
}
@media (max-width: 760px) {
  .long {
    display: none;
  }
  .short {
    display: inline;
  }
  .day-head {
    padding: 0 1px;
  }
}
@media (max-width: 680px) {
  .adjust-grid {
    grid-template-rows: auto repeat(6, 64px);
  }
  .day-head {
    flex-direction: column;
    gap: 0;
    padding: 0;
  }
  .badge {
    padding: 0;
  }
  .with-counts .adjust-grid {
    grid-template-rows: auto repeat(6, 76px);
  }
}
@media (max-width: 590px) {
  .adjust-grid {
    gap: 2px;
  }
  .pending-list li {
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 2px;
  }
  .transition {
    grid-row: 2;
  }
  .remove {
    grid-column: 2;
    grid-row: 1 / 3;
  }
  .with-counts .adjust-grid {
    grid-template-rows: auto repeat(6, 104px);
  }
  .with-counts .badge-full {
    display: none;
  }
  .with-counts .badge-short {
    display: inline;
  }
  .with-counts .current,
  .with-counts .target {
    font-size: 10px;
    line-height: 12px;
  }
  .with-counts .current span,
  .with-counts .target span {
    white-space: nowrap;
  }
}
@media (max-width: 420px) {
  .cell {
    padding-inline: 0;
  }
  .is-outside .day-head b {
    font-size: 10px;
    white-space: normal;
    line-height: 1;
  }
  .badge.normal {
    display: none;
  }
  .with-counts .badge.normal {
    display: block;
  }
}
</style>
