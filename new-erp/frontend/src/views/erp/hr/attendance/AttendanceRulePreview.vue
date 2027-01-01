<template>
  <section class="rule-preview">
    <h4 class="att-title">
      规则变更对比
      <span class="att-muted">
        {{ versionLabel }} · {{ preview.effective_confirmed === false ? '生效日待确认，暂按 ' + preview.effective_from + ' 试算' : preview.effective_from + ' 起' }}
      </span>
    </h4>
    <div v-if="preview.effective_rest_summary" class="att-muted">
      常规休息制度 · {{ restSummary(preview.effective_rest_summary) }}
    </div>
    <div v-if="!preview.diffs.length" class="att-muted">规则参数未变</div>
    <div v-for="item in preview.diffs" :key="item.field" class="rule-diff">
      <span>{{ ruleFieldName(item.field) }}</span>
      <div>
        <del>{{ ruleValue(item.field, item.before) }}</del>
        <strong> → {{ ruleValue(item.field, item.after) }}</strong>
      </div>
    </div>
    <h4 v-if="preview.simulations.length" class="att-title">{{ preview.uses_example_staff ? '示例试算' : '真人实景试算' }}</h4>
    <div v-else class="att-muted">未找到适合试算的日期。</div>
    <article v-for="item in preview.simulations" :key="item.title" class="rule-case">
      <strong>{{ item.title }} · {{ item.user_name }} · {{ item.date }}</strong>
      <div class="att-muted">原规则　{{ describe(item.before) }}</div>
      <div class="rule-new">新草案　{{ describe(item.after) }}</div>
    </article>
  </section>
</template>

<script>
import { ruleFieldName, ruleValue } from './attendanceRuleFields'
import { dayBadge, restSummary } from './schedule'

export default {
  name: 'AttendanceRulePreview',
  props: {
    preview: { type: Object, required: true },
    versionLabel: { type: String, required: true }
  },
  methods: {
    restSummary,
    ruleFieldName,
    ruleValue,
    describe(result) {
      const end = result.effective_work_end
        ? result.effective_work_end + (result.early_leave_exempt ? ' 下班免早退' : ' 下班')
        : ''
      const morning = result.morning_date
        ? (result.next_morning_exempt ? '次日' : result.morning_date) + '上午免卡 ' + result.morning_days + ' 天'
        : '无次日免卡'
      return [dayBadge(result).title, end, morning, '余额 +' + result.ledger_days + ' 天'].filter(Boolean).join('，')
    }
  }
}
</script>

<style scoped>
.rule-preview {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 14px;
  border: 1px solid #bbf7d0;
  border-radius: 10px;
  background: #fff;
  line-height: 1.65;
  font-size: 13px;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}

.rule-preview .att-title {
  margin: 0;
}

.rule-preview .att-muted {
  font-weight: 400;
}

.rule-diff {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 4px 8px;
  padding: 7px 9px;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  background: #f0fdf4;
}

.rule-diff del {
  color: #64748b;
}

.rule-diff strong,
.rule-new {
  color: #00763f;
  font-weight: 600;
}

.rule-case {
  padding: 9px 11px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
}

.rule-case strong {
  color: #1e293b;
}
</style>
