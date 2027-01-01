<template>
  <section>
    <form class="att-toolbar ledger-filters" @submit.prevent="query">
      <el-button v-if="filters.user_legacy_id" class="att-soft" size="small" @click="clearPerson">
        {{ personName }} <i class="el-icon-close" aria-label="取消员工筛选" />
      </el-button>
      <el-input v-else v-model.trim="filters.keyword" placeholder="搜索员工姓名" size="small" clearable maxlength="100" />
      <template v-if="logs">
        <el-select v-model="filters.change_type" popper-class="att-popper" clearable size="small" placeholder="全部变动类型">
          <el-option v-for="(name, type) in types" :key="type" :value="type" :label="name" />
        </el-select>
        <div class="ledger-dates">
          <el-date-picker v-model="filters.date_from" value-format="yyyy-MM-dd" size="small"
            popper-class="att-popper" placeholder="起始业务日期" type="date" />
          <span class="att-muted">至</span>
          <el-date-picker v-model="filters.date_to" value-format="yyyy-MM-dd" size="small"
            popper-class="att-popper" placeholder="结束业务日期" type="date" />
        </div>
      </template>
      <div class="att-toolbar">
        <el-button native-type="submit" size="small" icon="el-icon-search" type="success">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
      </div>
    </form>
    <div v-loading="loading" class="ledger-results">
      <div v-if="error" class="att-warning">
        {{ error }}
        <el-button type="text" @click="refresh()">重试</el-button>
      </div>
      <table v-else-if="logs" class="att-table">
        <thead>
          <tr>
            <th>员工 / 部门</th>
            <th>业务日 / 类型</th>
            <th class="amount">变动天数</th>
            <th class="amount">变动后余额</th>
            <th style="width: 17%">来源 / 规则版本</th>
            <th>有效期至</th>
            <th style="width: 16%">原因</th>
            <th>操作人 / 时间</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td data-label="员工 / 部门">
              <div><strong>{{ row.user_name }}</strong><div class="att-muted">{{ row.department_name || '—' }}</div></div>
            </td>
            <td data-label="业务日 / 类型">
              <div>
                {{ row.work_date }}
                <div><span class="att-chip" :class="{ 'is-warn': Number(row.change_days) < 0 }">{{ types[row.change_type] }}</span></div>
              </div>
            </td>
            <td class="amount" data-label="变动天数">
              <strong :class="Number(row.change_days) > 0 ? 'earned' : 'deducted'">
                {{ Number(row.change_days) > 0 ? '+' : '' }}{{ row.change_days }}
              </strong>
            </td>
            <td class="amount" data-label="变动后余额"><strong>{{ row.balance_after }} 天</strong></td>
            <td data-label="来源 / 规则版本">
              <div>
                {{ source(row) }}
                <div v-if="row.rule_version" class="att-muted">规则 v{{ row.rule_version }}</div>
              </div>
            </td>
            <td data-label="有效期至"><span>{{ row.expires_at || '—' }}</span></td>
            <td data-label="原因"><span>{{ row.reason }}</span></td>
            <td data-label="操作人 / 时间">
              <div>{{ row.operator_name }}<div class="att-muted">{{ row.created_at }}</div></div>
            </td>
          </tr>
        </tbody>
      </table>
      <table v-else class="att-table balances">
        <thead>
          <tr>
            <th>员工 / 部门</th>
            <th class="amount">可用补休余额</th>
            <th class="amount">15 日内即将到期</th>
            <th class="actions">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.user_legacy_id">
            <td data-label="员工 / 部门">
              <div><strong>{{ row.user_name }}</strong><div class="att-muted">{{ row.department_name || '—' }}</div></div>
            </td>
            <td class="amount" data-label="可用补休余额">
              <strong :class="row.balance < 0 ? 'deducted' : 'earned'">{{ row.balance }} 天</strong>
            </td>
            <td class="amount" data-label="15 日内即将到期">
              <span :class="row.expiring_days > 0 ? 'att-chip is-warn' : 'att-muted'">{{ row.expiring_days }} 天</span>
            </td>
            <td data-label="操作">
              <div class="att-toolbar actions">
                <el-button type="text" size="small" icon="el-icon-view" @click="$emit('history', row)">查看流水</el-button>
                <el-button v-if="canAdjust && canTarget(meta, 'attendance.verify', row.department_legacy_id, row.user_legacy_id)"
                  type="text" size="small" icon="el-icon-edit" @click="$emit('adjust', row)">手工调整补休</el-button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <el-empty v-if="!loading && !error && !rows.length" :image-size="72"
        :description="logs ? '当前筛选范围暂无补休流水' : '当前筛选范围暂无在职员工'" />
    </div>
    <attendance-pager v-if="!error" :page="page" :per-page="perPage" :total="total" @change="refresh" />
  </section>
</template>

<script>
import { listCompLeaveLogs, listCompLeaveSummary } from '@/api/erp/attendance'
import { attendanceReport } from './records'
import AttendancePager from './AttendancePager.vue'

function filters() {
  return { keyword: '', user_legacy_id: null, change_type: '', date_from: '', date_to: '' }
}

function list(params) {
  return this.logs ? listCompLeaveLogs(params) : listCompLeaveSummary(params)
}

export default {
  name: 'AttendanceCompReport',
  components: { AttendancePager },
  mixins: [attendanceReport(filters, list)],
  props: { logs: Boolean, canAdjust: Boolean },
  data() {
    return {
      personName: '',
      types: {
        duty_earn: '值班入账',
        next_morning_use: '次日上午核销',
        dingtalk_comp_deduct: '钉钉调休扣减',
        manual_adjust: '手工调整',
        schedule_reversal: '排班冲正',
        annual_plan_duty_bonus: '放假主值补贴',
        annual_plan_reversal: '放假统筹冲回',
        expire: '到期处理'
      }
    }
  },
  methods: {
    source(row) {
      if (row.change_type === 'expire') return '补休到期核算'
      const label = {
        schedule: '值班排班', approval: '钉钉审批记录', manual: '手工调账', annual_plan: '放假年假统筹'
      }[row.source_type]
      return (label || '补休流水') + ' #' + (row.source_id || row.id)
    },
    forPerson(row) {
      // 余额行跳转按员工 ID 精确查找，避免同名员工的流水混入。
      this.filters = { ...filters(), user_legacy_id: row.user_legacy_id }
      this.personName = row.user_name
      this.query()
    },
    clearPerson() {
      this.filters.user_legacy_id = null
      this.query()
    }
  }
}
</script>

<style scoped>
.ledger-filters {
  margin-bottom: 14px;
}

.ledger-filters > .el-input,
.ledger-filters > .el-select {
  width: 185px;
  max-width: 100%;
}

.ledger-dates {
  display: grid;
  width: 340px;
  max-width: 100%;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  gap: 6px;
  align-items: center;
}

.ledger-dates .el-date-editor {
  width: 100%;
}

.ledger-results {
  min-height: 100px;
}

.att-table .amount,
.att-table .actions {
  text-align: right;
}

.actions {
  justify-content: flex-end;
  gap: 12px;
}

.earned {
  color: #008b4b;
}

.deducted {
  color: #b45309;
}

@media (max-width: 1180px) {
  .actions {
    justify-content: flex-start;
  }
}

@media (max-width: 780px) {
  .ledger-filters > .el-input,
  .ledger-filters > .el-select,
  .ledger-dates {
    width: 100%;
  }
}

@media (max-width: 440px) {
  .ledger-dates {
    grid-template-columns: minmax(0, 1fr);
  }

  .ledger-dates > span {
    display: none;
  }
}
</style>
