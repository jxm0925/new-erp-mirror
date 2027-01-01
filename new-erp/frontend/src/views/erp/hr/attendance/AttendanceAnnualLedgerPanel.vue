<template>
  <section>
    <div class="att-toolbar annual-filter-bar">
      <div class="att-toolbar filter-pills" aria-label="年假快筛">
        <button v-for="(label, code) in pills" :key="code" type="button" class="pill"
          :class="code" :aria-pressed="filters.filter === code" @click="filterBy(code)">
          {{ label }} <span>{{ pageResult ? pageResult.summary[code] : '—' }}</span>
        </button>
      </div>
      <form class="att-toolbar annual-search" @submit.prevent="search">
        <el-input v-model="filters.keyword" size="small" placeholder="搜索姓名 / 账号 / 部门" prefix-icon="el-icon-search"
          clearable maxlength="100" @input="scheduleSearch" />
        <el-button size="small" @click="reset">重置</el-button>
      </form>
    </div>

    <div v-loading="loading" class="annual-results">
      <div v-if="error" class="att-warning" role="alert">
        {{ error }} <el-button type="text" @click="refresh()">重试</el-button>
      </div>
      <table v-else-if="rows.length" class="att-table annual-ledger">
        <colgroup>
          <col><col style="width: 13%"><col style="width: 17%">
          <col style="width: 8%"><col style="width: 10%"><col style="width: 11%"><col style="width: 12%">
          <col style="width: 190px">
        </colgroup>
        <thead>
          <tr>
            <th>员工 / 部门</th>
            <th>考勤档案<span class="att-muted">（自动同步）</span></th>
            <th>入职 / 社保工龄</th>
            <th class="annual-number">法定年假</th>
            <th class="annual-number">全年应享 / 已攒</th>
            <th class="annual-number">本年已休</th>
            <th class="annual-number">年假剩余 / 补休余</th>
            <th>操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.user_legacy_id"
            :class="{ 'is-overdrawn': row.is_overdraft_today, 'is-weekend': row.rest_label === '周末双休' }">
            <td data-label="员工 / 部门">
              <div>
                <strong>{{ row.user_name }}</strong>
                <div class="att-muted">{{ row.department_name || '—' }} · {{ row.username }}</div>
              </div>
            </td>
            <td data-label="考勤档案（自动同步）">
              <div>
                <span class="att-chip" :class="row.rest_label === '周末双休' ? 'teal' : 'is-muted'">{{ row.rest_label || '—' }}</span>
                <div class="att-muted">{{ row.dingtalk_group_name || '未同步考勤组' }}</div>
              </div>
            </td>
            <td data-label="入职 / 社保工龄">
              <div>
                <span>{{ row.hire_date || '入职日期待补' }} · </span>
                <span v-if="row.social_security_months == null" class="att-chip is-warn">待补社保</span>
                <strong v-else :title="socialBasis(row)">{{ row.social_security_months }} 个月</strong>
                <span v-if="!row.social_missing" class="att-muted">（工龄 {{ row.work_years }} 年）</span>
                <div>
                  <el-button v-if="row.has_proof || manageable(row)" type="text" size="mini" :class="{ 'missing-proof': !row.has_proof }"
                    @click="open('profile', row)">{{ row.has_proof ? '已传社保截图' : '待补截图' }}</el-button>
                  <span v-else class="att-muted">待补截图</span>
                </div>
              </div>
            </td>
            <td class="annual-number" data-label="法定年假">
              <div><span class="att-chip" :class="{ 'is-muted': !row.statutory_days }"
                :title="row.tier_label">{{ row.statutory_days }} 天</span></div>
            </td>
            <td class="annual-number" data-label="全年应享 / 截至今日已攒">
              <div>
                <strong>{{ row.full_year_entitlement }} 天</strong>
                <div class="att-muted" :title="'截至 ' + row.as_of">已攒 {{ row.accrued_today }} 天</div>
                <div v-if="row.manual_adjust" class="att-muted">调账 {{ row.manual_adjust > 0 ? '+' : '' }}{{ row.manual_adjust }} 天</div>
              </div>
            </td>
            <td class="annual-number" data-label="本年已休">
              <div>
                <strong>{{ used(row) }} 天</strong>
                <div class="att-muted">日常 {{ row.used_daily }} + 统筹 {{ row.used_plan }}</div>
              </div>
            </td>
            <td class="annual-number" data-label="年假剩余 / 补休账本余">
              <div>
                <strong class="balance" :class="{ negative: row.full_year_remain < 0 }">{{ row.full_year_remain }} 天</strong>
                <div v-if="row.is_overdraft_today" class="overdraft">已透支 {{ -row.accrued_remain }} 天</div>
                <div class="att-muted">补休余 <strong>{{ row.comp_balance }}</strong> 天</div>
              </div>
            </td>
            <td data-label="操作">
              <div class="att-toolbar row-actions">
                <el-button type="text" size="mini" @click="open('profile', row)">员工档案</el-button>
                <template v-if="manageable(row)">
                  <span v-if="row.year_closed || row.resign_completed" class="att-muted">
                    {{ row.resign_completed ? '离职已结算' : '已年结' }}
                  </span>
                  <template v-else>
                    <el-button type="text" size="mini" @click="open('adjust', row)">手动调账</el-button>
                    <el-button type="text" size="mini" @click="open('resign', row)">离职结算</el-button>
                  </template>
                </template>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <el-empty v-else-if="!loading" :image-size="72" description="当前范围没有符合条件的员工" />
    </div>
    <attendance-pager v-if="!error" unit="人" :page="page" :per-page="perPage" :total="total" @change="refresh" />
  </section>
</template>

<script>
import { listAnnualLeaveLedger } from '@/api/erp/attendance'
import { annualReport } from './records'
import AttendancePager from './AttendancePager.vue'

export default {
  name: 'AttendanceAnnualLedgerPanel',
  components: { AttendancePager },
  mixins: [annualReport(() => ({ keyword: '', filter: 'all' }), listAnnualLeaveLedger)],
  data() {
    return {
      pills: {
        all: '全部', eligible: '满 1 年', under1: '不满 1 年', weekend: '周末双休',
        overdraft: '提前透支', noproof: '缺社保截图', missing_social: '待补社保'
      }
    }
  },
  methods: {
    filterBy(code) {
      this.filters.filter = code
      this.search()
    },
    manageable(row) {
      return this.canTarget(this.meta, 'attendance.annual_leave.manage', row.department_legacy_id, row.user_legacy_id)
    },
    open(dialog, row) {
      if (this.loading || this.pageResult.year !== this.year) return
      this.$emit('open', dialog, { ...row, decimals: this.pageResult.rules.decimals })
    },
    socialBasis(row) {
      return (row.social_security_as_of || '基准日待补') + ' 核定 ' + row.social_security_months +
        ' 个月，计入递增后 ' + row.effective_social_months + ' 个月'
    },
    used(row) {
      return Math.round((row.used_daily + row.used_plan) * 100) / 100
    }
  }
}
</script>

<style scoped>
.filter-pills {
  gap: 7px;
}

.pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  border: 1px solid #e2e8f0;
  background: #fff;
  border-radius: 999px;
  font-weight: 600;
  padding: 5px 10px;
  color: #475569;
  font-size: 12px;
  cursor: pointer;
}

.pill span {
  background: #f1f5f9;
  border-radius: 999px;
  padding: 1px 6px;
  font-size: 11px;
}

.teal,
.pill.weekend {
  background: #f0fdfa;
  color: #0f766e;
  border-color: #99f6e4;
}

.pill.overdraft {
  background: #fffbeb;
  color: #b45309;
  border-color: #fde68a;
}

.pill:hover {
  border-color: #008b4b;
}

.pill[aria-pressed="true"] {
  color: white;
  background: #008b4b;
  border-color: transparent;
}

.weekend[aria-pressed="true"] {
  background: #0f766e;
}

.overdraft[aria-pressed="true"] {
  background: #b45309;
}

.pill[aria-pressed="true"] span {
  background: rgba(255, 255, 255, .24);
}

.is-weekend {
  background: #f5fefe;
}

.is-overdrawn {
  background: #fffdf5;
}

.balance {
  font-size: 15px;
  color: #00763f;
}

.negative {
  color: #b91c1c;
}

.overdraft,
.row-actions .att-muted,
.annual-ledger .missing-proof {
  color: #b45309;
  font-size: 12px;
}

.row-actions {
  gap: 0 12px;
}

.row-actions .el-button {
  white-space: nowrap;
}

@media (min-width: 1181px) {
  .annual-ledger th,
  .annual-ledger td {
    padding-inline: 7px;
  }

  .is-weekend td:first-child {
    box-shadow: inset 3px 0 0 #0d9488;
  }

  .is-overdrawn td:first-child {
    box-shadow: inset 3px 0 0 #f59e0b;
  }
}
</style>
