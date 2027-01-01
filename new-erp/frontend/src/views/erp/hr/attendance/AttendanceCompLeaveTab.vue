<template>
  <section>
    <div class="att-toolbar ledger-tools">
      <div class="ledger-switch">
        <button type="button" :aria-pressed="!logs" @click="logs = false">员工补休余额汇总</button>
        <button type="button" :aria-pressed="logs" @click="logs = true">全链路补休流水明细</button>
      </div>
      <el-button v-if="canAdjust" class="att-soft" icon="el-icon-edit" size="small" @click="adjust()">
        手工调整补休
      </el-button>
    </div>
    <attendance-comp-report v-show="!logs" ref="balances" :meta="meta" :can-adjust="canAdjust"
      @history="history" @adjust="adjust" />
    <attendance-comp-report v-show="logs" ref="history" :meta="meta" logs />
    <attendance-comp-adjust-dialog v-if="adjusting && canAdjust" :meta="meta" :person="person"
      @close="adjusting = false" @saved="saved" @uncertain="refreshAdjustment" />
  </section>
</template>

<script>
import AttendanceCompReport from './AttendanceCompReport.vue'
import AttendanceCompAdjustDialog from './AttendanceCompAdjustDialog.vue'
import { canTarget } from './records'

export default {
  name: 'AttendanceCompLeaveTab',
  components: { AttendanceCompReport, AttendanceCompAdjustDialog },
  props: { meta: { type: Object, required: true } },
  data() {
    return { logs: false, adjusting: false, person: null }
  },
  computed: {
    canAdjust() {
      return canTarget(this.meta, 'attendance.verify')
    }
  },
  methods: {
    history(person) {
      this.logs = true
      this.$refs.history.forPerson(person)
    },
    adjust(person = null) {
      this.person = person
      this.adjusting = true
    },
    refresh() {
      this.$refs.balances.refresh()
      this.$refs.history.refresh()
    },
    saved() {
      this.adjusting = false
      this.refreshAdjustment()
    },
    refreshAdjustment() {
      this.$refs.balances.refresh()
      this.$refs.history.refresh(1)
      this.$emit('changed')
    }
  }
}
</script>

<style scoped>
.ledger-tools {
  justify-content: space-between;
  margin-bottom: 16px;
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

@media (max-width: 480px) {
  .ledger-switch button {
    padding: 6px;
  }
}
</style>
