<template>
  <section class="schedule-preview">
    <div class="att-toolbar summary">
      <strong>{{ draft.month }} 排班审核</strong>
      <span v-if="draft.calendar.effective_rest_summary" class="att-chip is-muted">{{ monthRestSummary(draft.calendar) }}</span>
      <span v-if="saved" class="att-chip">✓ 已保存</span>
      <span class="att-chip">变动 {{ changedCount }} 天</span>
      <span v-if="draft.locked_dates.length" class="att-chip is-muted">保留历史 {{ draft.locked_dates.length }} 天</span>
      <span v-if="pastChanges" class="att-chip is-warn">含 {{ pastChanges }} 天历史变动</span>
    </div>
    <div v-if="draft.summary">{{ draft.summary }}</div>
    <div v-if="draft.warnings.length" class="att-warning" role="alert">
      <div v-for="(warning, i) in draft.warnings" :key="i">{{ warning }}</div>
    </div>
    <div class="att-toolbar heading">
      <h4 class="att-title">近 3 个月公平性对比</h4>
      <el-button v-if="comparison.length" type="text" :aria-expanded="showStats.toString()"
        @click="showStats = !showStats">{{ showStats ? '收起对比' : '展开对比' }}</el-button>
    </div>
    <div class="att-muted">
      历史统计 {{ draft.history_window.from }} 至 {{ draft.history_window.to }}
      · {{ draft.month }} 原排班 → {{ saved ? '已保存排班' : '草案' }}
    </div>
    <table v-if="showStats && comparison.length" class="plan-table counts" aria-label="近 3 个月公平性对比">
      <thead>
        <tr>
          <th>员工</th>
          <th>近 3 月<br>主 / 副 / 周日</th>
          <th v-for="label in labels" :key="label">{{ label }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in comparison" :key="row.id">
          <td data-label="员工">
            <div>
              {{ row.name }}
              <span v-if="row.newcomer" class="att-chip">新人均值起算</span>
            </div>
          </td>
          <td data-label="近 3 月主 / 副 / 周日"><div>{{ row.history }}</div></td>
          <td v-for="(label, i) in labels" :key="label" :data-label="label">
            <div>{{ row.before[i] }} → <strong :class="{ changed: row.before[i] !== row.after[i] }">{{ row.after[i] }}</strong></div>
          </td>
        </tr>
      </tbody>
    </table>
    <div v-if="!comparison.length" class="att-muted">暂无轮值人员</div>
    <div class="att-toolbar heading">
      <h4 class="att-title">排班明细</h4>
      <div class="att-toolbar filters">
        <button type="button" :aria-pressed="changesOnly.toString()" @click="changesOnly = true">
          仅看有变动 ({{ changedCount }})
        </button>
        <button type="button" :aria-pressed="(!changesOnly).toString()" @click="changesOnly = false">
          全部日期 ({{ draft.days.length }})
        </button>
      </div>
    </div>
    <table v-if="visibleDays.length" class="plan-table days" aria-label="排班明细">
      <thead>
        <tr><th>日期</th><th>日类型</th><th>主值</th><th>副值</th><th>活动值班 / 支援</th></tr>
      </thead>
      <tbody>
        <tr v-for="day in displayedDays" :key="day.date" :class="{ updated: day.changed }">
          <td data-label="日期">
            <div>
              {{ day.date.slice(5) }} {{ week[weekday(day.date)] }}
              <span v-if="day.changed" class="att-chip">有变动</span>
              <span v-else-if="day.locked" class="att-chip is-muted">已锁定</span>
            </div>
          </td>
          <td data-label="日类型"><div :class="day.badge.tone" :title="day.badge.title">{{ day.badge.text }}</div></td>
          <td data-label="主值"><div>{{ reviewRole(day, 'primary') }}</div></td>
          <td data-label="副值"><div>{{ reviewRole(day, 'secondary') }}</div></td>
          <td data-label="活动值班 / 支援"><div>{{ reviewRole(day, 'promo_sales', 'promo_support') }}</div></td>
        </tr>
      </tbody>
    </table>
    <div v-else class="att-muted">当前没有变动日期，可切换到全部日期查看。</div>
    <el-button v-if="compact && visibleDays.length > 8" type="text" :aria-expanded="String(expanded)" @click="expanded = !expanded">
      {{ expanded ? '收起排班明细' : '展开全部 ' + visibleDays.length + ' 天' }}
    </el-button>
  </section>
</template>

<script>
import { dayBadge, dutyStats, monthRestSummary, week, weekday } from './schedule'

export default {
  name: 'AttendanceAiSchedulePreview',
  props: {
    draft: { type: Object, required: true },
    saved: Boolean,
    compact: Boolean
  },
  data() {
    return { week, labels: ['主值', '副值', '周日', '活动'], showStats: false, changesOnly: false, expanded: false }
  },
  computed: {
    changedCount() { return this.draft.changed_dates.length },
    pastChanges() { return this.draft.changed_dates.filter(date => date < this.draft.calendar.today).length },
    visibleDays() {
      return this.changesOnly ? this.draft.days.filter(day => day.changed) : this.draft.days
    },
    displayedDays() {
      const rows = this.compact && !this.expanded ? this.visibleDays.slice(0, 8) : this.visibleDays
      return rows.map(day => ({ ...day, badge: dayBadge(this.savedDays.get(day.date) || day) }))
    },
    savedDays() { return new Map(this.draft.calendar.days.map(day => [day.date, day])) },
    duplicateNames() {
      const names = new Map()
      const duplicates = new Set()
      for (const { user_name: name, user_legacy_id: id } of [...this.draft.calendar.stats, ...this.draft.stats]) {
        if (names.has(name) && names.get(name) !== id) duplicates.add(name)
        names.set(name, id)
      }
      return duplicates
    },
    comparison() {
      // 已调岗或外部门支援人员可能只在原月历上出现，缺少历史记录不等于零次轮值。
      const rows = new Map()
      const add = person => {
        const id = person.user_legacy_id
        if (!rows.has(id)) {
          rows.set(id, { id, name: this.personLabel(person), history: '—', before: [0, 0, 0, 0], after: [0, 0, 0, 0] })
        }
        return rows.get(id)
      }
      for (const person of this.draft.calendar.stats) add(person).before = dutyStats(person)
      for (const person of this.draft.stats) {
        const row = add(person)
        if (person.history) row.history = dutyStats(person.history).slice(0, 3).join(' / ')
        row.after = dutyStats(person)
        row.newcomer = person.newcomer_baseline
      }
      return [...rows.values()]
    }
  },
  watch: {
    draft: {
      immediate: true,
      handler() {
        this.expanded = false
        this.changesOnly = this.changedCount > 0 && this.changedCount < this.draft.days.length
      }
    }
  },
  methods: {
    monthRestSummary,
    weekday,
    personLabel(row) {
      return this.duplicateNames.has(row.user_name) ? row.user_name + '（' + row.user_legacy_id + '）' : row.user_name
    },
    namesFor(day, roles) {
      const rows = day.schedules.filter(row => roles.includes(row.duty_role))
      if (!rows.length && day.occupied_roles?.includes(roles[0])) return '名额已满'
      return rows.map(row => {
        const name = (row.duty_role === 'promo_support' ? '支援 · ' : '') + this.personLabel(row)
        const comp = row.override_comp_days == null ? '' : '补休 ' + row.override_comp_days + ' 天'
        const early = row.override_early_leave_minutes == null ? '' : '提前 ' + row.override_early_leave_minutes + ' 分钟'
        return [name, row.campaign_name, comp, early, row.remark].filter(Boolean).join(' · ')
      }).join('、')
    },
    reviewRole(day, ...roles) {
      const empty = roles[0] === 'promo_sales' ? '—' : '未排'
      const original = this.namesFor(this.savedDays.get(day.date), roles)
      const proposed = this.namesFor(day, roles)
      if (roles[0] === 'secondary' && day.day_type === 'workday' && !original && !proposed) return '—'
      const before = original || empty
      const after = proposed || empty
      return before === after ? after : before + ' → ' + after
    }
  }
}
</script>

<style scoped>
.schedule-preview {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: 10px;
  overflow-wrap: anywhere;
}

.summary {
  padding-bottom: 10px;
  border-bottom: 1px solid #e2e8f0;
}

.summary strong {
  font-size: 16px;
  color: #00763f;
}

.heading {
  justify-content: space-between;
  margin-top: 4px;
}

.heading .att-title {
  margin-bottom: 0;
}

.plan-table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 12px;
}

.plan-table th,
.plan-table td {
  padding: 8px 5px;
  border-bottom: 1px solid #f1f5f9;
  text-align: center;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}

.plan-table th {
  color: #475569;
  background: #f8fafc;
}

.plan-table th:first-child,
.plan-table td:first-child {
  text-align: left;
  width: 22%;
}

.counts th:nth-child(2),
.days th:last-child {
  width: 23%;
}

.plan-table .att-chip {
  padding: 1px 5px;
  font-size: 11px;
}

.updated {
  background: #f0fdf4;
}

.work,
.changed {
  color: #008b4b;
}

.rest {
  color: #b45309;
}

.holiday {
  color: #b91c1c;
}

.filters {
  gap: 4px;
}

.filters button {
  color: #475569;
  cursor: pointer;
  border: 1px solid #e2e8f0;
  background: #fff;
  border-radius: 6px;
  padding: 6px 10px;
  font-size: 12px;
}

.filters button[aria-pressed=true] {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
  font-weight: 600;
}

@media (max-width: 620px) {
  .plan-table,
  .plan-table tbody,
  .plan-table tr {
    display: block;
  }

  .plan-table thead {
    display: none;
  }

  .plan-table tr {
    padding: 6px 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
  }

  .plan-table tr + tr {
    margin-top: 8px;
  }

  .plan-table td[data-label] {
    display: grid;
    grid-template-columns: minmax(0, 40%) minmax(0, 1fr);
    gap: 6px;
    width: 100%;
    padding: 5px 0;
    text-align: left;
  }

  .plan-table td::before {
    content: attr(data-label);
    color: #64748b;
  }

  .plan-table td:last-child {
    border-bottom: none;
  }
}
</style>
