<template>
  <section class="annual-tab">
    <div class="att-toolbar annual-tools">
      <div class="ledger-switch" aria-label="年假管理子视图">
        <button v-for="(title, code) in panels" :key="code" type="button" :aria-pressed="panel === code"
          @click="panel = code">{{ title }}</button>
      </div>
      <div class="att-toolbar annual-actions">
        <div v-if="panel !== 'plan'" class="year-stepper">
          <button type="button" aria-label="上一年" :disabled="year <= 1900" @click="year--">‹</button>
          <span aria-live="polite">{{ year }} 年</span>
          <button type="button" aria-label="下一年" :disabled="year >= 9998" @click="year++">›</button>
        </div>
        <el-button size="small" class="att-soft" icon="el-icon-setting" @click="dialog = 'rules'">年假规则配置</el-button>
      </div>
    </div>

    <attendance-annual-ledger-panel v-if="panel === 'ledger'" ref="panel" :meta="meta" :year="year" @open="openPerson" />
    <attendance-annual-logs-panel v-else-if="panel === 'logs'" ref="panel" :meta="meta" :year="year" />
    <attendance-annual-plan-panel v-else ref="panel" :meta="meta" :can-manage="canManageCompany"
      :initial-plan-id="planId" @select-plan="planId = $event" @changed="$emit('changed')"
      @jump-schedule="$emit('jump-schedule', $event)" />

    <div v-if="dialog === 'rules'" key="rules" class="att-dialog-host">
      <attendance-annual-rules-dialog :year="year" :can-manage="canManageCompany" @saved="changed" @close="close" />
    </div>
    <div v-else-if="person && personDialog" :key="dialog" class="att-dialog-host">
      <component :is="personDialog" :person="person" :year="year" :can-manage="canManagePerson"
        @saved="changed" @uncertain="changed" @close="close" />
    </div>
  </section>
</template>

<script>
import AttendanceAnnualLedgerPanel from './AttendanceAnnualLedgerPanel.vue'
import AttendanceAnnualPlanPanel from './AttendanceAnnualPlanPanel.vue'
import AttendanceAnnualLogsPanel from './AttendanceAnnualLogsPanel.vue'
import AttendanceAnnualRulesDialog from './AttendanceAnnualRulesDialog.vue'
import AttendanceEmployeeProfileDialog from './AttendanceEmployeeProfileDialog.vue'
import AttendanceAnnualAdjustDialog from './AttendanceAnnualAdjustDialog.vue'
import AttendanceAnnualResignDialog from './AttendanceAnnualResignDialog.vue'
import { canTarget, today } from './records'

const manage = 'attendance.annual_leave.manage'

export default {
  name: 'AttendanceAnnualLeaveTab',
  components: {
    AttendanceAnnualLedgerPanel, AttendanceAnnualPlanPanel, AttendanceAnnualLogsPanel, AttendanceAnnualRulesDialog
  },
  props: {
    meta: { type: Object, required: true },
    returnPlanId: Number
  },
  data() {
    return {
      panels: { ledger: '员工年假台账', plan: '放假年假统筹', logs: '年假变动流水' },
      year: Number(today().slice(0, 4)), panel: this.returnPlanId ? 'plan' : 'ledger',
      planId: this.returnPlanId || null, dialog: '', person: null
    }
  },
  computed: {
    canManageCompany() {
      return !!this.meta.permissions[manage] && this.meta.action_scopes?.[manage]?.scope === 'all'
    },
    canManagePerson() {
      return !!this.person && canTarget(this.meta, manage, this.person.department_legacy_id, this.person.user_legacy_id)
    },
    personDialog() {
      if (this.dialog === 'profile') return AttendanceEmployeeProfileDialog
      if (!this.canManagePerson) return null
      return { adjust: AttendanceAnnualAdjustDialog, resign: AttendanceAnnualResignDialog }[this.dialog]
    }
  },
  watch: {
    'meta.department_legacy_id': 'close'
  },
  mounted() {
    if (this.returnPlanId) this.$emit('plan-restored')
  },
  deactivated() {
    this.close()
  },
  methods: {
    openPerson(dialog, person) {
      this.person = person
      this.dialog = dialog
    },
    close() {
      this.person = null
      this.dialog = ''
    },
    refresh() {
      this.$refs.panel?.refresh()
    },
    changed() {
      this.refresh()
      this.$emit('changed')
    }
  }
}
</script>

<style scoped>
.annual-tools {
  justify-content: space-between;
  margin-bottom: 14px;
}

.ledger-switch {
  display: inline-flex;
  align-items: stretch;
  padding: 3px;
  background: #f1f5f9;
  border-radius: 8px;
}

.ledger-switch button {
  padding: 7px 12px;
  border: 1px solid transparent;
  border-radius: 6px;
  background: transparent;
  color: #475569;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.ledger-switch button[aria-pressed="true"] {
  color: #00763f;
  background: #fff;
  border-color: #bbf7d0;
  box-shadow: 0 1px 3px rgba(15, 23, 42, .06);
}

.year-stepper {
  display: inline-flex;
  align-items: center;
  height: 32px;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
  overflow: hidden;
}

.year-stepper button {
  width: 28px;
  height: 100%;
  border: 0;
  color: #475569;
  background: transparent;
  font-size: 18px;
  cursor: pointer;
}

.year-stepper button:hover {
  background: #f8fafc;
  color: #008b4b;
}

.year-stepper button:disabled {
  opacity: .4;
  cursor: default;
}

.year-stepper span {
  padding: 0 10px;
  font-size: 12px;
  font-weight: 700;
  border-inline: 1px solid #e2e8f0;
}

@media (max-width: 480px) {
  .ledger-switch {
    display: grid;
    width: 100%;
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }

  .ledger-switch button {
    font-size: 12px;
    padding: 6px 2px;
    text-wrap: balance;
  }

  .annual-actions {
    width: 100%;
    justify-content: space-between;
    gap: 6px;
  }
}
</style>

<style>
.annual-tab .annual-filter-bar {
  justify-content: space-between;
  margin-bottom: 12px;
}

.annual-tab .annual-search > .el-input,
.annual-tab .annual-search > .el-select {
  width: 200px;
  max-width: 100%;
}

.annual-tab .annual-results {
  min-height: 105px;
}

.annual-tab .att-table .annual-number {
  text-align: right;
}

.att-dialog .annual-calc {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
  padding: 12px 14px;
  border: 1px solid #bbf7d0;
  border-radius: 9px;
  background: #f0fdf4;
}

.att-dialog .annual-calc strong {
  display: block;
  font-size: 18px;
  margin-top: 2px;
  color: #00763f;
}

.att-dialog .annual-calc.is-danger {
  background: #fef2f2;
  border-color: #fecaca;
}

.att-dialog .annual-calc.is-danger strong {
  color: #b91c1c;
}

@media (max-width: 1180px) {
  .annual-tab .att-table .annual-number {
    text-align: left;
  }
}

@media (max-width: 780px) {
  .att-dialog .annual-calc {
    grid-template-columns: minmax(0, 1fr);
  }

  .annual-tab .annual-search {
    width: 100%;
  }

  .annual-tab .annual-search > .el-select {
    width: 100%;
  }

  .annual-tab .annual-search > .el-input {
    flex: 1;
    width: auto;
  }
}
</style>
