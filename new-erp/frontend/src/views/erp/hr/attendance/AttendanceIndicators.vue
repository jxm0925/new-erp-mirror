<template>
  <section class="indicators" :class="{ compact }" aria-label="考勤概览">
    <article v-for="item in cards" :key="item.label">
      <div class="att-muted">{{ item.label }}</div>
      <strong :class="item.tone">{{ item.value }}</strong>
      <div class="att-muted">{{ item.note }}</div>
    </article>
    <div v-if="failed" class="att-warning">
      {{ failed }}
      <el-button type="text" @click="load">重试</el-button>
    </div>
  </section>
</template>

<script>
import { listDailyAttendance, listCompLeaveSummary } from '@/api/erp/attendance'

export default {
  name: 'AttendanceIndicators',
  props: { meta: { type: Object, required: true }, compact: Boolean },
  data() {
    return { total: null, pending: null, leave: null, failed: '', serial: 0 }
  },
  computed: {
    cards() {
      const rule = this.meta.current_rule
      const standard = !rule?.enabled || rule.is_default_standard
      const aggregate = this.meta.data_scope !== 'self' && this.meta.department_legacy_id == null
      const scope = this.meta.data_scope === 'self' ? '本人' : !aggregate ? '当前部门'
        : this.meta.data_scope === 'all' ? '全公司' : '可见部门'
      const ruleCard = aggregate
        ? { label: '已配规则部门', value: this.meta.configured_rule_dept_count + ' 个部门', note: '其余部门沿用公司作息', tone: 'green' }
        : { label: '当前生效规则', value: standard ? '公司作息' : 'v' + rule.version_no, note: standard ? '未启用部门规则' : rule.effective_from + ' 起生效', tone: 'green' }
      const unbound = this.meta.unbound_count
      return [
        { label: '已同步考勤', value: this.total == null ? '—' : this.total + ' 条', note: scope + '全部记录' },
        { label: '待核验异常', value: this.pending == null ? '—' : this.pending + ' 条', note: '按最新核验结果统计', tone: this.pending ? 'amber' : 'green' },
        ruleCard,
        { label: '未绑定钉钉', value: unbound + ' 人', note: unbound ? '未绑定不计旷工' : '当前范围无未绑定员工', tone: unbound ? 'amber' : '' },
        { label: scope + '结余补休', value: this.leave ? this.leave.balance + ' 天' : '—', note: this.leave ? '15 日内到期 ' + this.leave.expiring + ' 天' : '', tone: 'green' }
      ]
    }
  },
  watch: {
    meta: { immediate: true, handler: 'load' }
  },
  beforeDestroy() {
    this.serial++
  },
  methods: {
    async load() {
      const serial = ++this.serial
      this.total = this.pending = this.leave = null
      this.failed = ''
      const params = { department_legacy_id: this.meta.department_legacy_id ?? undefined, page: 1, per_page: 10 }
      const results = await Promise.allSettled([
        listDailyAttendance(params),
        listDailyAttendance({ ...params, status: 'attention' }),
        this.sumBalances(params, serial)
      ])
      if (serial !== this.serial) return
      this.total = results[0].value?.total
      this.pending = results[1].value?.total
      this.leave = results[2].value
      if (results.some(result => result.status === 'rejected')) this.failed = '部分概览数据加载失败'
    },
    async sumBalances(params, serial) {
      // 余额接口没有部门总计。按页累计百分之一天，不缓存人员清单，也不把第一页当作部门合计。
      let balance = 0
      let expiring = 0
      for (let page = 1; serial === this.serial; page++) {
        const result = await listCompLeaveSummary({ ...params, page })
        for (const person of result.items) {
          balance += Math.round(person.balance * 100)
          expiring += Math.round(person.expiring_days * 100)
        }
        if (!result.items.length || page * (result.per_page || 10) >= result.total) break
      }
      return { balance: balance / 100, expiring: expiring / 100 }
    }
  }
}
</script>

<style scoped>
.indicators {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
}

.indicators.compact {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.indicators.compact article:last-of-type {
  grid-column: 1 / -1;
}

.indicators article {
  padding: 13px 16px;
  border-radius: 10px;
  background: #fff;
  border: 1px solid #e2e8f0;
}

.indicators strong {
  display: block;
  font-size: 24px;
  font-weight: 800;
  margin: 4px 0 2px;
}

.green {
  color: #008b4b;
}

.amber {
  color: #b45309;
}

.indicators .att-warning {
  grid-column: 1 / -1;
}

@media (max-width: 1180px) {
  .indicators {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 960px) {
  .indicators {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }

  .indicators article {
    padding: 10px;
  }

  .indicators strong {
    font-size: 20px;
  }

  .indicators article:last-of-type {
    grid-column: 1 / -1;
  }
}
</style>
