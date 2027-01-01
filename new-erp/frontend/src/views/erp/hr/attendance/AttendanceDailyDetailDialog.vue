<template>
  <el-dialog
    :visible="true" width="960px" custom-class="att-dialog att-record-detail"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')"
  >
    <div slot="title" class="att-toolbar">
      <span class="el-dialog__title">{{ canVerify ? '单日考勤详情与核验' : '单日考勤详情' }}</span>
      <span v-if="record" class="att-chip">{{ record.work_date }} · {{ record.user_name }}</span>
    </div>
    <div v-if="loading || !record" v-loading="loading" class="record-state">
      <div v-if="error" class="att-warning" role="alert">
        {{ error }}
        <el-button type="text" @click="load">重新读取</el-button>
      </div>
    </div>
    <div v-else class="record-layout">
      <aside class="record-aside">
        <section class="conclusion" :class="{ exception: isException(record.status) }">
          <div class="att-muted">系统综合判定</div>
          <strong>{{ record.status_label }}</strong>
          <div v-if="record.exempt_reason">{{ record.exempt_reason }}</div>
        </section>
        <div v-if="record.manual_status" class="att-toolbar">
          <span class="att-muted">人工核验</span>
          <span class="att-chip" :class="{ 'is-warn': isException(record.manual_status) }">
            {{ record.effective_status_label }}
          </span>
        </div>
        <dl>
          <dt>员工</dt><dd>{{ record.user_name }}</dd>
          <dt>部门</dt><dd>{{ record.department_name || '—' }}</dd>
          <dt>钉钉考勤组</dt>
          <dd>{{ record.dingtalk_exempt ? '免打卡' : record.dingtalk_group_name || '—' }}</dd>
          <dt>考勤日</dt><dd :class="{ holiday: record.day_type === 'holiday' }">{{ dayLabel(record) }}</dd>
          <dt>基准作息</dt>
          <dd>{{ season }} <span class="time-range">{{ record.base_work_start }}–{{ record.base_work_end }}</span></dd>
          <template v-if="restPolicy">
            <dt>常规排休</dt>
            <dd>{{ restPolicy }}</dd>
          </template>
          <dt>当日排班</dt><dd>{{ dutyLabel(record) }}</dd>
          <dt>有效上班线</dt><dd>{{ record.effective_work_start || '—' }}</dd>
          <dt>有效下班线</dt><dd>{{ record.effective_work_end || '—' }}</dd>
          <template v-if="onlineUntil">
            <dt>线上值班至</dt><dd>{{ onlineUntil }}</dd>
          </template>
          <dt>生效规则</dt>
          <dd>
            {{ record.duty_rule_version ? '规则 v' + record.duty_rule_version : record.dingtalk_group_name ? '未设部门规则' : '默认公司作息' }}
            <div v-if="record.rule" class="att-muted">{{ record.rule.effective_from }} 起</div>
          </dd>
          <dt>同步时间</dt><dd>{{ record.synced_at || '—' }}</dd>
        </dl>
      </aside>
      <div class="record-main">
        <section>
          <h3 class="att-title">钉钉原始打卡记录</h3>
          <table v-if="record.punches.length" class="att-table">
            <thead>
              <tr>
                <th>打卡类型</th><th>基准时间</th><th>实际打卡</th>
                <th style="width: 30%">地点 / 外勤</th><th>钉钉原态</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(punch, index) in record.punches" :key="index">
                <td data-label="打卡类型"><div>{{ checkTypes[punch.check_type] || punch.check_type || '—' }}</div></td>
                <td data-label="基准时间"><div>{{ punchTime(punch.base_check_time, record.work_date) }}</div></td>
                <td data-label="实际打卡"><div><strong>{{ punchTime(punch.time, record.work_date, true) }}</strong></div></td>
                <td data-label="地点 / 外勤">
                  <div>
                    {{ locations[punch.location_result] || punch.location_result || '—' }}
                    <div v-if="punch.outside_address" class="att-muted">{{ punch.outside_address }}</div>
                  </div>
                </td>
                <td data-label="钉钉原态">
                  <div>
                    <span class="att-chip" :class="{ 'is-muted': punch.time_result !== 'Normal' }">
                      {{ punchStates[punch.time_result] || punch.time_result || '—' }}
                    </span>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-else class="att-muted">当天暂无打卡记录</div>
        </section>

        <section>
          <h3 class="att-title">关联钉钉考勤审批与流转</h3>
          <div v-if="!record.approvals.length" class="att-muted">当天暂无关联的钉钉考勤审批单</div>
          <article v-for="item in record.approvals" :key="item.id" class="att-card approval">
            <div class="att-toolbar">
              <span class="att-chip">{{ approvalLabel(item) }}</span>
              <strong>{{ item.title }}</strong>
              <span :class="item.result === 'agree' ? 'att-chip' : 'att-chip is-warn'">
                {{ item.result === 'agree' ? '已通过' : item.result === 'refuse' ? '已拒绝' : item.result || item.status }}
              </span>
            </div>
            <div class="att-muted">审批单号 {{ item.dingtalk_business_id || item.dingtalk_instance_id }}</div>
            <div>
              {{ item.start_time }}
              <template v-if="item.end_time && item.end_time !== item.start_time"> 至 {{ item.end_time }}</template>
              <strong v-if="item.duration_value != null"> · {{ Number(item.duration_value) }} {{ units[item.duration_unit] || item.duration_unit || '（单位未提供）' }}</strong>
            </div>
            <div v-if="item.reason" class="record-text">事由&emsp;{{ item.reason }}</div>
            <details v-if="item.form_fields.length">
              <summary>钉钉表单明细</summary>
              <div v-for="(field, index) in item.form_fields" :key="index" class="record-text">
                <span class="att-muted">{{ field.name }}&emsp;</span>{{ field.value }}
              </div>
            </details>
            <strong>钉钉原始审批流 · 北京时间</strong>
            <ol v-if="item.approval_flow.length" class="record-timeline">
              <li v-for="step in item.approval_flow" :key="step.step_no">
                <div class="att-toolbar">
                  <strong>{{ participant(step) }}</strong>
                  <span>{{ step.action_label || step.action_type }}</span>
                  <span v-if="step.result_label" class="att-chip" :class="{ 'is-warn': step.result === 'REFUSE' }">
                    {{ step.result_label }}
                  </span>
                  <time class="att-muted">{{ step.operated_at }}</time>
                </div>
                <div v-if="step.task_create_time || step.task_finish_time" class="att-muted">
                  <span v-if="step.task_create_time">任务创建 {{ step.task_create_time }} </span>
                  <span v-if="step.task_finish_time">任务结束 {{ step.task_finish_time }}</span>
                </div>
                <div v-if="step.cc_users && step.cc_users.length">抄送 {{ step.cc_users.map(participant).join('、') }}</div>
                <div v-if="step.remark" class="record-text">{{ step.remark }}</div>
              </li>
            </ol>
            <div v-else class="att-muted">此单暂无原始审批记录</div>
          </article>
        </section>

        <section v-if="canVerify || record.verifications.length">
          <h3 class="att-title">主管人工核验</h3>
          <div v-if="canVerify" class="verification">
            <el-select
              v-model="status" placeholder="保留当前判定" aria-label="核验状态"
              clearable size="small" popper-class="att-popper" :disabled="saving || conflict"
            >
              <el-option label="保留当前判定" value="" />
              <el-option v-if="record.manual_status" label="恢复系统判定" value="restore" />
              <el-option v-for="(label, key) in statuses" :key="key" :value="key" :label="label" />
            </el-select>
            <el-input
              v-model="remark" type="textarea" :rows="3" maxlength="500" show-word-limit
              :disabled="saving || conflict" :placeholder="status === 'restore' ? '请说明恢复系统判定的原因' : '填写核验备注，可单独补充备注'"
            />
            <div v-if="error" class="att-warning" role="alert">
              {{ error }}
              <el-button v-if="conflict" type="text" @click="load">重新读取</el-button>
            </div>
          </div>
          <div v-if="record.verifications.length" class="history">
            <strong>历史核验记录</strong>
            <ol class="record-timeline">
              <li v-for="(log, index) in record.verifications" :key="index">
                <div class="att-toolbar">
                  <strong>{{ log.operator_name }}</strong>
                  <span>{{ verificationLabel(log.verification) }}</span>
                  <time class="att-muted">{{ log.created_at }}</time>
                </div>
                <div v-if="log.verification.manual_remark" class="record-text">{{ log.verification.manual_remark }}</div>
              </li>
            </ol>
          </div>
        </section>
      </div>
    </div>
    <div slot="footer" class="att-toolbar record-footer">
      <span v-if="canVerify" class="att-muted">保留原始打卡记录，核验结论与备注可追溯。</span>
      <div class="att-toolbar">
        <el-button size="small" :disabled="saving" @click="$emit('close')">关闭</el-button>
        <el-button
          v-if="canVerify && record" type="success" size="small"
          :loading="saving" :disabled="!canSave" @click="save"
        >保存核验</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { getDailyAttendanceDetail, verifyDailyAttendance } from '@/api/erp/attendance'
import { approvalLabel, dayLabel, dutyLabel, isException, punchTime, statuses } from './records'
import { formatRestPolicy, restSummary, seasonLabels } from './schedule'

export default {
  name: 'AttendanceDailyDetailDialog',
  props: {
    id: { type: [Number, String], required: true },
    canVerify: Boolean
  },
  data() {
    return {
      loading: false, saving: false, record: null, error: '', conflict: false,
      status: '', remark: '', statuses,
      units: { day: '天', hour: '小时', minute: '分钟' },
      checkTypes: { OnDuty: '上班打卡', OffDuty: '下班打卡' },
      locations: { Normal: '正常范围', Outside: '外勤', NotSigned: '未打卡' },
      punchStates: {
        Normal: '正常', Late: '迟到', Early: '早退',
        SeriousLate: '严重迟到', Absenteeism: '旷工', NotSigned: '未打卡'
      }
    }
  },
  computed: {
    season() {
      return seasonLabels[this.record.season_code] || seasonLabels[this.record.schedule_mode] || ''
    },
    restPolicy() {
      // 旧记录没有排休快照，不用今天的设置解释历史考勤。
      return restSummary(this.record.effective_rest_summary) || formatRestPolicy(this.record)
    },
    onlineUntil() {
      if (this.record.day_type !== 'workday' || this.record.duty_role !== 'primary') return ''
      return this.record.rule?.rule_json?.workday_primary?.online_until
    },
    canSave() {
      return this.canVerify && !this.loading && !this.saving && !this.conflict &&
        Boolean((this.status && this.status !== 'restore') || this.remark.trim())
    }
  },
  created() {
    this.load()
  },
  methods: {
    approvalLabel, dayLabel, dutyLabel, isException, punchTime,
    participant(person) {
      const name = person.operator_name || person.operator_erp_name || person.operator_dingtalk_userid || '未知成员'
      return person.operator_erp_name && person.operator_erp_name !== name ? name + '（' + person.operator_erp_name + '）' : name
    },
    verificationLabel(item) {
      if (item.manual_status === undefined) return '补充备注'
      return item.manual_status ? '核验为' + statuses[item.manual_status] : '恢复系统判定'
    },
    async load() {
      this.loading = true
      this.error = ''
      this.record = null
      try {
        this.record = await getDailyAttendanceDetail(this.id)
        this.conflict = false
        this.status = ''
      } catch (error) {
        this.error = error.userMessage || '考勤详情加载失败'
      } finally {
        this.loading = false
      }
    },
    async save() {
      if (!this.canSave || !this.record) return
      // 首次核验也要提交 null 作为锁。省略未改字段才能避免只写备注时清除旧结论。
      const data = { expected_verified_at: this.record.verified_at ?? null }
      if (this.status) data.manual_status = this.status === 'restore' ? null : this.status
      if (this.remark.trim()) data.manual_remark = this.remark.trim()
      this.error = ''
      this.saving = true
      try {
        this.record = await verifyDailyAttendance(this.id, data)
        this.status = ''
        this.remark = ''
        this.$emit('changed')
        this.$message.success('核验已保存')
      } catch (error) {
        this.conflict = error.response?.status === 409 || !error.response
        this.error = error.response ? error.userMessage : '暂未收到核验结果，请重新读取后核对。'
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style>
.el-dialog__wrapper .el-dialog.att-dialog.att-record-detail > .el-dialog__body {
  padding: 0;
  display: flex;
  flex-direction: column;
}

@media (min-width: 1181px) {
  .el-dialog__wrapper .el-dialog.att-dialog.att-record-detail > .el-dialog__body {
    overflow: hidden;
    scrollbar-gutter: auto;
  }
}
</style>

<style scoped>
.record-state {
  flex: 1 1 auto;
  min-height: 160px;
  padding: 20px;
}

.record-layout {
  display: grid;
  flex: 1 1 auto;
  min-height: 0;
  grid-template-columns: 276px minmax(0, 1fr);
  line-height: 1.6;
  font-size: 13px;
  overflow-wrap: anywhere;
  color: #475569;
}

.record-aside,
.record-main {
  min-height: 0;
  overflow-y: auto;
  padding: 18px;
}

.record-aside {
  background: #f8fafc;
  border-right: 1px solid #edf1f5;
}

.conclusion {
  background: #fff;
  border: 1px solid #bbf7d0;
  border-radius: 10px;
  padding: 12px 14px;
  margin-bottom: 12px;
}

.conclusion strong {
  display: block;
  margin: 4px 0;
  font-size: 20px;
  color: #008b4b;
}

.conclusion.exception {
  border-color: #fde68a;
  background: #fffbeb;
}

.exception strong {
  color: #b45309;
}

.record-aside dl {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: 9px 12px;
  margin: 14px 0 0;
  color: #64748b;
}

.record-aside dd {
  margin: 0;
  color: #1e293b;
  font-weight: 600;
  text-align: right;
}
.record-aside dd.holiday {
  color: #b91c1c;
}

.time-range {
  white-space: nowrap;
}

.record-main {
  background: #fff;
  padding: 18px 20px;
  scrollbar-gutter: stable;
}

.record-main section + section {
  margin-top: 20px;
}

.record-main .att-title {
  margin: 0 0 10px;
}

.verification,
.record-main .approval {
  display: grid;
  gap: 8px;
}

.approval + .approval,
.history {
  margin-top: 14px;
}

.approval summary {
  color: #008b4b;
  cursor: pointer;
}

.record-text {
  white-space: pre-wrap;
}

.record-timeline {
  list-style: none;
  padding: 0 0 0 14px;
  margin: 8px 0 0 5px;
  border-left: 2px solid #e2e8f0;
}

.record-timeline li {
  position: relative;
}

.record-timeline li + li {
  margin-top: 12px;
}

.record-timeline li::before {
  content: "";
  position: absolute;
  left: -20px;
  top: 5px;
  width: 10px;
  height: 10px;
  box-sizing: border-box;
  border: 2px solid #fff;
  border-radius: 50%;
  background: #008b4b;
  box-shadow: 0 0 0 1px #008b4b;
}

.record-footer {
  width: 100%;
  justify-content: flex-end;
}

.record-footer > span {
  margin-right: auto;
  text-align: left;
}

@media (max-width: 1180px) {
  .record-layout {
    grid-template-columns: minmax(0, 1fr);
    flex-shrink: 0;
  }

  .record-aside,
  .record-main {
    overflow: visible;
    padding: 14px;
  }

  .record-aside {
    border-right: 0;
    border-bottom: 1px solid #edf1f5;
  }
}
</style>
