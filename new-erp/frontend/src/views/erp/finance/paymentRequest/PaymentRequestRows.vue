<template>
  <div class="request-rows">
    <table>
      <colgroup>
        <col class="number"><col class="channel"><col><col class="applicant">
        <col class="amount"><col class="status"><col class="invoice"><col class="actions">
      </colgroup>
      <thead>
        <tr>
          <th>申请单号 / 时间</th>
          <th>付款渠道 / 来源</th>
          <th>付款事项与业务归属</th>
          <th>申请人 / 主体</th>
          <th class="right">申请金额</th>
          <th>付款状态</th>
          <th>发票跟进</th>
          <th>操作</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="{ row, actions, net } in records" :key="row.id"
          :class="{ urgent: row.status === 'pending_pay' && Number(row.is_urgent) }">
          <td class="identity">
            <strong>{{ row.request_no }}</strong>
            <small>{{ row.created_at }}</small>
            <button v-if="row.approval_task_id && $can('approval.task.view')" type="button"
              @click="$router.push('/approvals/tasks/' + row.approval_task_id)">查看审核进度</button>
          </td>
          <td class="source">
            <template v-if="row.source_type === 'dingtalk'">
              <strong>{{ row.dingtalk_template_name || row.platform_name || meta.channels[row.channel] }}</strong>
              <small><span class="pr-pill green">钉钉自动同步</span></small>
            </template>
            <span v-else class="pr-pill" :class="tones[row.channel]">
              {{ meta.channels[row.channel] }}<template v-if="row.platform_name && row.platform_name !== meta.channels[row.channel]"> · {{ row.platform_name }}</template>
            </span>
          </td>
          <td class="subject">
            <strong>{{ row.title }}</strong>
            <div class="meta">
              <span v-if="row.expense_category">{{ row.expense_category }}</span>
              <span v-if="row.related_label"><template v-if="row.expense_category">· </template>{{ row.related_label }}</span>
              <template v-if="row.status === 'pending_pay'">
                <span v-if="Number(row.is_urgent)" class="pr-pill red" :title="row.urgent_reason">
                  加急 · {{ row.urgent_deadline }}
                </span>
                <span v-if="row.duplicate_warnings.length" class="pr-pill amber">近7天相似付款</span>
                <span v-if="Number(row.need_receipt)" class="pr-pill">需付款截图</span>
              </template>
            </div>
          </td>
          <td class="owner">
            <strong>{{ row.applicant_name }}</strong>
            <small v-if="row.payment_entity">{{ row.payment_entity }}</small>
          </td>
          <td class="right total">
            <strong>{{ money(row.amount, row.currency) }}</strong>
            <small v-if="row.currency !== row.base_currency && row.base_amount != null">折合 {{ money(row.base_amount, row.base_currency) }}</small>
            <small v-if="row.paid_amount != null && row.paid_amount !== row.amount">实付 {{ money(row.paid_amount, row.currency) }}</small>
            <template v-if="Number(row.refunded_amount)">
              <small class="danger">已退 {{ money(row.refunded_amount, row.currency) }}</small>
              <small class="net">净付 {{ net }}</small>
            </template>
          </td>
          <td class="state">
            <span class="pr-pill" :class="tones[row.status]">{{ statusLabel(row.status) }}</span>
            <small v-if="meta.permissions.view && row.post_to_ledger"><span class="pr-pill green">已过账流水</span></small>
          </td>
          <td class="follow">
            <span v-if="row.invoice_type === '无需开票'" class="pr-pill">无需开票</span>
            <template v-else>
              <span class="pr-pill" :class="row.invoice_status === '已收票' ? 'green' : 'amber'">
                {{ row.invoice_type }} · {{ row.invoice_status }}
              </span>
              <small :class="{ adjusted: changed(row) }">
                抬头：{{ row.invoice_entity || row.payment_entity }}<template v-if="changed(row)">（已调）</template>
              </small>
            </template>
          </td>
          <td class="controls">
            <div class="links">
              <button v-for="action in actions" :key="action" type="button" :class="action"
                @click="$emit('open', action, row.id)">{{ label(action, row) }}</button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
    <div v-if="!records.length" class="empty"><slot /></div>
  </div>
</template>

<script>
import { availableActions, money, statusLabel, subtractMoney, tones } from './payment'

export default {
  name: 'PaymentRequestRows',
  props: { meta: Object, rows: Array, legacyId: [String, Number] },
  data: () => ({ tones }),
  computed: {
    records() {
      return this.rows.map(row => ({
        row,
        actions: availableActions(row, this.meta.permissions, this.legacyId).filter(key => key !== 'returnFix'),
        net: money(subtractMoney(row.paid_amount, row.refunded_amount), row.currency)
      }))
    }
  },
  methods: {
    money, statusLabel,
    changed(row) {
      return row.invoice_entity && row.invoice_entity !== row.payment_entity
    },
    label(action, row) {
      if (action === 'detail') return row.paid_at ? '详情/回执' : '详情'
      return { pay: '去付款', fix: '更换码/链', invoice: '发票/归属', refund: '登记退款', reject: '驳回', withdraw: '撤回' }[action]
    }
  }
}
</script>

<style scoped>
.request-rows {
  container-type: inline-size;
  min-width: 0;
}
table {
  table-layout: fixed;
  width: 100%;
  border-collapse: collapse;
}
col.number { width: 13.5%; }
col.channel { width: 11%; }
col.applicant { width: 9.5%; }
col.amount { width: 10%; }
col.status { width: 9%; }
col.invoice { width: 11.5%; }
col.actions { width: clamp(220px, 19cqw, 264px); }
th {
  white-space: nowrap;
  padding: 11px 12px;
  text-align: left;
  background: #f8fafc;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
  border-bottom: 1px solid #e2e8f0;
}
td {
  padding: 13px 12px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
  overflow-wrap: anywhere;
}
tr.urgent { background: #fffdf7; }
tbody tr:hover { background: #f8fafc; }
tr.urgent:hover { background: #fefce8; }
strong { font-weight: 600; }
.right { text-align: right; }
small {
  display: block;
  font-size: 11px;
  color: #94a3b8;
  margin-top: 2px;
}
.meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 4px;
  color: #64748b;
  font-size: 11.5px;
}
.meta .pr-pill, small .pr-pill {
  font-size: 10.5px;
  padding: 0 6px;
}
.total strong {
  font-size: 14px;
  font-weight: 700;
}
.total small { color: #64748b; }
.total .danger, .reject, .withdraw { color: #dc2626; }
.total .net, .adjusted {
  color: #008b4b;
  font-weight: 600;
}
.links {
  display: flex;
  align-items: center;
  gap: 12px;
}
.links:has(:nth-child(5)) {
  gap: 8px;
}
button {
  flex: none;
  padding: 4px 0;
  cursor: pointer;
  color: #008b4b;
  background: none;
  border: 0;
  font-size: 12.5px;
  font-weight: 600;
  white-space: nowrap;
}
button:hover { text-decoration: underline; }
.fix, .refund { color: #b45309; }
.empty {
  display: grid;
  place-content: center;
  gap: 6px;
  text-align: center;
  padding: 42px 12px;
  color: #64748b;
}
@container (max-width: 1280px) {
  .request-rows th, .request-rows td {
    padding-inline: 6px;
  }
  .request-rows td:first-child, .request-rows th:first-child {
    padding-left: 12px;
  }
  .request-rows button, .request-rows .identity {
    font-size: 12px;
  }
  .request-rows .pr-pill {
    padding-inline: 5px;
  }
  .request-rows .links:has(:nth-child(5)) {
    gap: 6px;
  }
}
@container (max-width: 1050px) {
  .request-rows th {
    font-size: 11.5px;
  }
  .request-rows col.invoice {
    width: 10%;
  }
}
@container (max-width: 900px) {
  .request-rows colgroup, .request-rows thead {
    display: none;
  }
  .request-rows table, .request-rows tbody {
    display: block;
  }
  .request-rows tbody {
    padding: 0 12px;
  }
  .request-rows tbody tr {
    margin: 12px 0;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    display: grid;
    padding: 12px;
    gap: 10px;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-template-areas: "identity state" "source total" "subject subject" "owner follow" "controls controls";
  }
  .request-rows tbody tr td, .request-rows tbody tr td:first-child {
    min-width: 0;
    padding: 0;
    border: 0;
  }
  .request-rows .identity { grid-area: identity; }
  .request-rows .state { grid-area: state; text-align: right; }
  .request-rows .source { grid-area: source; }
  .request-rows .total { grid-area: total; }
  .request-rows .subject { grid-area: subject; }
  .request-rows .owner { grid-area: owner; }
  .request-rows .follow { grid-area: follow; text-align: right; }
  .request-rows tbody tr .controls {
    grid-area: controls;
    border-top: 1px solid #f1f5f9;
    padding-top: 6px;
  }
}
@container (max-width: 280px) {
  .request-rows tbody {
    padding: 0 5px;
  }
  .request-rows tbody tr {
    padding: 7px;
  }
  .request-rows .controls .links {
    gap: 4px;
  }
  .request-rows .controls button {
    font-size: 11.5px;
  }
}
</style>
