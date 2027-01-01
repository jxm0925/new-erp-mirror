<template>
  <section>
    <div class="att-toolbar annual-filter-bar">
      <form class="att-toolbar annual-search" @submit.prevent="search">
        <el-select v-model="filters.change_type" clearable size="small" popper-class="att-popper"
          placeholder="全部变动类型" aria-label="变动类型" @change="search">
          <el-option v-for="(label, code) in types" :key="code" :value="code" :label="label" />
        </el-select>
        <el-input v-model="filters.keyword" size="small" placeholder="搜索姓名 / 部门 / 备注"
          clearable maxlength="100" prefix-icon="el-icon-search" @input="scheduleSearch" />
        <el-button size="small" @click="reset">重置</el-button>
      </form>
      <span class="att-muted">值班转入的补休可在「补休账本」查看</span>
    </div>
    <div v-loading="loading" class="annual-results">
      <div v-if="error" class="att-warning" role="alert">
        {{ error }} <el-button type="text" @click="refresh()">重试</el-button>
      </div>
      <table v-else-if="rows.length" class="att-table">
        <thead>
          <tr>
            <th style="width: 13%">发生时间</th><th>员工 / 部门</th><th>变动类型</th>
            <th class="annual-number" style="width: 10%">变动天数</th>
            <th class="annual-number" style="width: 10%">变动后余额</th>
            <th>来源 / 单号</th><th style="width: 10%">操作人</th><th style="width: 19%">备注说明</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td data-label="发生时间"><span>{{ row.created_at }}</span></td>
            <td data-label="员工 / 部门">
              <div><strong>{{ row.user_name }}</strong><div class="att-muted">{{ row.department_name || '—' }}</div></div>
            </td>
            <td data-label="变动类型">
              <div><span class="att-chip" :class="{ 'is-warn': row.change_type === 'manual_adjust' }">
                {{ types[row.change_type] || row.change_type }}
              </span></div>
            </td>
            <td class="annual-number" data-label="变动天数">
              <strong :class="Number(row.change_days) < 0 ? 'negative' : 'positive'">
                {{ Number(row.change_days) > 0 ? '+' : '' }}{{ row.change_days }} 天
              </strong>
            </td>
            <td class="annual-number" data-label="变动后余额"><strong>{{ row.balance_after }} 天</strong></td>
            <td data-label="来源 / 单号"><span>{{ source(row) }}</span></td>
            <td data-label="操作人"><span>{{ row.operator_name || (row.change_type === 'init_baseline' ? '系统建账' : '—') }}</span></td>
            <td data-label="备注说明"><span>{{ row.reason || '—' }}</span></td>
          </tr>
        </tbody>
      </table>
      <el-empty v-else-if="!loading" :image-size="72" description="当前筛选范围暂无年假流水" />
    </div>
    <attendance-pager v-if="!error" :page="page" :per-page="perPage" :total="total" @change="refresh" />
  </section>
</template>

<script>
import { listAnnualLeaveLogs } from '@/api/erp/attendance'
import { annualReport } from './records'
import AttendancePager from './AttendancePager.vue'

export default {
  name: 'AttendanceAnnualLogsPanel',
  components: { AttendancePager },
  mixins: [annualReport(() => ({ keyword: '', change_type: '' }), listAnnualLeaveLogs)],
  data() {
    return {
      types: {
        init_baseline: '期初台账建账', dingtalk_leave: '钉钉年假审批', holiday_plan: '放假统一抵扣',
        holiday_plan_reversal: '放假统筹冲回', manual_adjust: '手动调账', resign_settlement: '离职结算',
        year_end_clear: '年末结清', carryover_in: '上年顺延'
      }
    }
  },
  methods: {
    source(row) {
      if (row.source_type === 'excel_baseline') return '期初台账 · 第 ' + row.source_id + ' 行'
      if (row.source_type === 'resign') return '离职结算流水 #' + row.id
      const label = { holiday_plan: '放假统筹', approval: '钉钉审批', manual: '手动调账', year_close: '年结流水' }
      return (label[row.source_type] || '年假流水') + ' #' + (row.source_id || row.id)
    }
  }
}
</script>

<style scoped>
.positive {
  color: #008b4b;
}

.negative {
  color: #b91c1c;
}
</style>
