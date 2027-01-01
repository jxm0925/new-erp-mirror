<template>
  <div class="att-dialog-host">
    <el-dialog :visible="true" :title="confirmation.rows ? '请假冲突提醒' : '确认重算历史考勤'"
      width="560px" custom-class="att-dialog erp-dialog-compact" append-to-body :lock-scroll="false"
      :close-on-click-modal="false" :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('cancel')">
      <div class="att-warning" role="alert">{{ confirmation.message }}</div>
      <div v-for="(row, i) in confirmation.rows" :key="i" class="conflict-line">
        {{ row.date }} · {{ row.user_name }} · {{ roles[row.duty_role] }}
      </div>
      <div slot="footer" class="att-toolbar">
        <el-button size="small" :disabled="saving" @click="$emit('cancel')">返回核对</el-button>
        <el-button type="success" size="small" :loading="saving" @click="$emit('confirm')">
          {{ confirmation.rows ? '忽略请假冲突仍保存' : '确认重算并保存' }}
        </el-button>
      </div>
    </el-dialog>
  </div>
</template>

<script>
import { dutyRoles } from './schedule'

export default {
  name: 'AttendanceAiConfirmation',
  props: {
    confirmation: { type: Object, required: true },
    saving: Boolean
  },
  data() {
    return { roles: dutyRoles }
  }
}
</script>

<style scoped>
.conflict-line {
  padding: 8px 0;
  border-bottom: 1px solid #f1f5f9;
}
</style>
