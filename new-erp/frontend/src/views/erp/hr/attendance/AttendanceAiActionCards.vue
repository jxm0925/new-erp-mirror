<template>
  <div class="action-list" aria-label="考勤待确认操作">
    <article v-for="(draft, i) in drafts" :key="i" class="action">
      <header class="att-toolbar">
        <strong>{{ draft.title }}</strong>
        <span v-if="results[i].done" class="att-chip">✓ {{ labels[draft.action_type].done }}</span>
        <span v-else-if="!allowed(draft)" class="att-chip is-muted">无操作权限</span>
        <span v-else-if="!results[i].blocked" class="att-chip is-warn">待确认</span>
      </header>
      <div v-if="draft.summary && (draft.action_type === 'verify_daily' || !allowed(draft))" class="att-muted">{{ draft.summary }}</div>
      <template v-if="draft.action_type === 'verify_daily'">
        <section v-for="item in draft.items" :key="item.record_id" class="record">
          <div class="att-toolbar">
            <strong>{{ item.user_name }} · {{ item.work_date }}</strong>
            <span class="att-muted">{{ item.department_name || '未分配部门' }} · #{{ item.user_legacy_id }}</span>
            <span>{{ item.before_status_label || statuses[item.before_status] }} →
              <b>{{ item.after_status_label || statuses[item.after_status] }}</b>
            </span>
          </div>
          <div class="att-muted">{{ item.punch_summary || '暂无打卡记录' }}</div>
          <div v-if="item.approval_summary" class="att-muted">{{ item.approval_summary }}</div>
          <div>核验说明　{{ item.reason }}</div>
          <span v-if="results[i].verified[item.record_id]" class="att-chip">✓ 已核验</span>
          <span v-else-if="results[i].errors[item.record_id]" role="alert" class="failure">
            {{ results[i].errors[item.record_id] }}
          </span>
        </section>
      </template>
      <section v-else-if="draft.action_type === 'adjust_comp_leave'" class="record">
        <strong>{{ draft.preview.user_name }} · {{ draft.preview.department_name || '未分配部门' }} · #{{ draft.payload.user_legacy_id }}</strong>
        <div>
          余额 {{ draft.preview.current_balance }} 天 → <b>{{ draft.preview.projected_balance }} 天</b>
          （{{ draft.payload.change_days > 0 ? '+' : '' }}{{ draft.payload.change_days }} 天）
        </div>
        <div v-if="draft.payload.change_days > 0">到期日　{{ draft.payload.expires_at || '长期有效' }}</div>
        <div>调整原因　{{ draft.payload.reason }}</div>
      </section>
      <section v-else-if="draft.action_type === 'sync_dingtalk'" class="record">
        <strong>{{ draft.preview.scope_label }}<template v-if="draft.preview.date_range"> · {{ draft.preview.date_range }}</template></strong>
        <div v-if="draft.preview.categories">{{ draft.preview.categories.join('、') }}</div>
      </section>
      <section v-else-if="draft.action_type === 'export_monthly'" class="record">
        <strong>{{ draft.preview.scope_label }}<template v-if="draft.preview.month"> · {{ draft.preview.month }} · {{ draft.preview.record_count }} 条</template></strong>
        <div v-if="draft.preview.month">员工筛选　{{ draft.payload.keyword || '全部' }}</div>
      </section>
      <div v-for="(warning, j) in draft.warnings" :key="'warning-' + j" class="att-warning">{{ warning }}</div>
      <div v-if="results[i].feedback" role="status" :class="results[i].done ? 'success' : 'att-warning'">
        {{ results[i].feedback }}
      </div>
      <div class="att-toolbar">
        <el-button v-if="labels[draft.action_type] && (!results[i].done || draft.action_type === 'export_monthly')"
          type="success" size="small" :loading="running === i"
          :disabled="disabled || running !== null || results[i].blocked || !allowed(draft)" @click="execute(draft, i)">
          {{ labels[draft.action_type].button }}
        </el-button>
        <span v-if="draft.action_type === 'verify_daily'" class="att-muted">
          已核验 {{ Object.keys(results[i].verified).length }} / {{ draft.items.length }}
        </span>
      </div>
    </article>
  </div>
</template>

<script>
import { verifyDailyAttendance, adjustCompLeave, syncDingTalkAttendance, exportMonthlyAttendanceCsv } from '@/api/erp/attendance'
import { statuses } from './records'

const labels = {
  verify_daily: { button: '确认核验', done: '已核验', flag: 'can_verify' },
  adjust_comp_leave: { button: '确认调账', done: '已入账', flag: 'can_verify' },
  sync_dingtalk: { button: '立即同步钉钉', done: '已同步', flag: 'can_sync' },
  export_monthly: { button: '下载月报 CSV', done: '已下载', flag: 'can_export' }
}

export default {
  name: 'AttendanceAiActionCards',
  props: {
    drafts: { type: Array, required: true },
    capabilities: { type: Object, required: true },
    validateActor: { type: Function, required: true },
    receipts: { type: Object, default: () => ({}) },
    disabled: Boolean
  },
  data() {
    return {
      labels, statuses, running: null,
      results: this.drafts.map(draft => {
        const receipt = draft.receipt_id && this.receipts[draft.receipt_id]
        const verified = {}
        draft.items?.forEach((item, i) => {
          if (receipt?.verified?.[i]) verified[item.record_id] = true
        })
        return {
          done: !!receipt?.done, blocked: !!receipt?.blocked, verified, errors: {},
          feedback: receipt?.blocked ? '请先到考勤页核对执行结果，重新起草后再操作。' : ''
        }
      })
    }
  },
  methods: {
    allowed(draft) {
      return draft.can_execute === true && this.capabilities[labels[draft.action_type]?.flag] === true
    },
    failed(result, error, write) {
      // 未收到响应时可能已入账或同步。禁用这份申请并刷新外页，绝不自动重发。
      const uncertain = write && (!error.response || error.response.status >= 500)
      result.blocked = uncertain || [401, 403, 409].includes(error.response?.status)
      if (uncertain) return '暂时无法确认执行结果，请到考勤页核对后再操作。'
      return error.userMessage || '操作未完成，请重新核对。'
    },
    async verify(draft, result) {
      for (const item of draft.items) {
        if (result.verified[item.record_id]) continue
        if (this._isDestroyed || !this.allowed(draft) || !this.validateActor()) return
        this.$delete(result.errors, item.record_id)
        try {
          await verifyDailyAttendance(item.record_id, {
            manual_status: item.after_status, manual_remark: item.reason, expected_verified_at: item.expected_verified_at
          })
          this.$set(result.verified, item.record_id, true)
        } catch (error) {
          const message = this.failed(result, error, true)
          this.$set(result.errors, item.record_id, message)
          if (result.blocked) {
            result.feedback = '核验已暂停，请到考勤页核对未完成的记录。'
            return
          }
        }
      }
      result.done = draft.items.every(item => result.verified[item.record_id])
      if (!result.done) result.feedback = '部分记录未完成，再次确认只会提交未成功的记录。'
    },
    async execute(draft, index) {
      const result = this.results[index]
      const write = draft.action_type !== 'export_monthly'
      if (this.disabled || this.running !== null || result.blocked || (result.done && write) ||
        !this.allowed(draft) || !this.validateActor()) return
      this.running = index
      this.$emit('busy', true)
      result.feedback = ''
      try {
        if (draft.action_type === 'verify_daily') return await this.verify(draft, result)
        if (draft.action_type === 'adjust_comp_leave') {
          // 保留预检时的余额与最后流水锁，旧消息不能拿刷新后的余额再次调账。
          const entry = await adjustCompLeave(draft.payload)
          result.feedback = '入账后余额 ' + entry.balance_after + ' 天'
        } else if (draft.action_type === 'sync_dingtalk') {
          const data = await syncDingTalkAttendance(draft.payload)
          result.feedback = ['员工 ' + data.employee_count + ' 人', '考勤 ' + data.daily_count + ' 条',
            data.sources?.approvals ? '审批 ' + data.approval_count + ' 张' : '', ...(data.warnings || [])].filter(Boolean).join(' · ')
          if (!data.employee_count || !Object.values(data.sources || {}).some(Boolean)) {
            result.feedback = '本次未执行同步。' + result.feedback
            return
          }
        } else if (draft.action_type === 'export_monthly') {
          await exportMonthlyAttendanceCsv(draft.payload)
        } else return
        result.done = true
      } catch (error) {
        result.done = false
        result.feedback = this.failed(result, error, write)
      } finally {
        this.running = null
        this.$emit('busy', false)
        if (write && (result.done || result.blocked || Object.keys(result.verified).length)) {
          // 只记录该审核对象的完成标记，不把员工、日期、打卡或审批数据写入浏览器存储。
          if (draft.receipt_id) this.$emit('receipt', {
            ...this.receipts,
            [draft.receipt_id]: {
              done: result.done, blocked: result.blocked, verified: draft.items?.map(item => !!result.verified[item.record_id])
            }
          })
          this.$emit('changed')
        }
      }
    }
  }
}
</script>

<style scoped>
.action-list,
.action,
.record {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
  overflow-wrap: anywhere;
}

.action {
  padding: 12px;
  border: 1px solid #dce9e2;
  border-radius: 9px;
  background: #fff;
}

.action header strong {
  font-size: 14px;
  margin-right: auto;
}

.record {
  padding: 10px;
  gap: 4px;
  background: #f8fafc;
  border-radius: 7px;
}

.record .att-chip {
  justify-self: start;
}

.record b,
.success {
  color: #00763f;
}

.failure {
  color: #b91c1c;
}

@media (max-width: 780px) {
  .action,
  .record {
    padding: 8px;
  }
}
</style>
