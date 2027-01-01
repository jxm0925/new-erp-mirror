<template>
  <el-dialog :visible="true" width="760px" custom-class="att-dialog" append-to-body :lock-scroll="false"
    :title="'指定日期主/副值人数 · ' + departmentName" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')">
    <el-form class="counts-form" size="small" :disabled="blocked" @submit.native.prevent>
      <div class="brushes" role="group" aria-label="指定日期人数">
        <button type="button" :disabled="blocked" :aria-pressed="mode === 'custom'"
          @click="chooseMode('custom')">指定主/副值人数</button>
        <button type="button" :disabled="blocked" :aria-pressed="mode === 'default'"
          @click="chooseMode('default')">恢复默认人数</button>
        <label>主值
          <el-input-number v-model="primary" aria-label="主值人数" controls-position="right"
            :min="0" :max="20" :precision="0" :disabled="mode === 'default'" @change="editInitial" />
        </label>
        <label>副值
          <el-input-number v-model="secondary" aria-label="副值人数" controls-position="right"
            :min="0" :max="20" :precision="0" :disabled="mode === 'default'" @change="editInitial" />
        </label>
      </div>
      <span v-if="!brush" class="att-muted invalid" role="alert">请填写主值和副值人数，范围为 0 到 20 人。</span>
      <span v-else class="att-muted">工作日与休息日均可单独指定人数；设为 0 表示当日不排该岗位。不会删除已排班次。</span>
      <attendance-adjustment-calendar headcounts :initial-month="initialMonth" :initial-date="initialDate"
        :department-id="departmentId" :can-department="canDepartment" :department-calendar="departmentCalendar"
        :company-calendar-version="meta.company_calendar_version" :brush="brush" :disabled="blocked"
        :value="changes" @input="selectDays" @initial-counts="prefill" @navigate="directEdit = false"
        @status="status = $event" @stale="stale = $event" />
      <label class="reason">
        <strong>调整原因</strong>
        <el-input v-model="reason" size="small" maxlength="200" placeholder="选填，最多 200 字" />
      </label>
    </el-form>
    <div slot="footer" class="att-toolbar adjust-actions">
      <span v-if="stale" class="att-warning" role="alert">{{ stale }}</span>
      <el-button size="small" :disabled="saving" @click="$emit('close')">取消</el-button>
      <el-button v-if="stale" size="small" type="success" :disabled="saving" @click="$emit('reload')">刷新月历</el-button>
      <el-button v-else size="small" type="success" :disabled="!ready" :loading="saving" @click="submit">
        保存指定人数（{{ changes.length }} 天）
      </el-button>
    </div>
  </el-dialog>
</template>

<script>
import { applyDepartmentDayHeadcounts } from '@/api/erp/attendance'
import { canTarget } from './records'
import AttendanceAdjustmentCalendar from './AttendanceAdjustmentCalendar.vue'

export default {
  name: 'AttendanceDayHeadcountDialog',
  components: { AttendanceAdjustmentCalendar },
  props: {
    meta: { type: Object, required: true },
    departmentId: { type: Number, required: true },
    departmentName: { type: String, default: '' },
    initialMonth: { type: String, required: true },
    initialDate: { type: String, default: '' },
    departmentCalendar: { type: Object, default: null }
  },
  data() {
    return {
      mode: 'custom', primary: 1, secondary: 0, directEdit: false, changes: [], reason: '',
      status: {}, stale: '', saving: false
    }
  },
  computed: {
    canDepartment() {
      return this.departmentCalendar?.can_manage_rule !== false &&
        canTarget(this.meta, 'attendance.rule.manage', this.departmentId)
    },
    brush() {
      if (this.mode === 'default') return { mode: 'default' }
      if (![this.primary, this.secondary].every(n => Number.isInteger(n) && n >= 0 && n <= 20)) return null
      return { mode: 'custom', primary: this.primary, secondary: this.secondary }
    },
    blocked() { return !!(this.saving || this.stale || this.status.loading || !this.canDepartment) },
    ready() { return !this.blocked && this.status.ready && !!this.brush && this.changes.length > 0 }
  },
  methods: {
    prefill(counts) {
      this.primary = counts.primary
      this.secondary = counts.secondary
      this.directEdit = true
    },
    chooseMode(mode) {
      this.mode = mode
      this.editInitial()
    },
    editInitial() {
      // 从单日排班进入时可直接改人数。开始框选或跨月后，换画笔不回写已经标好的日期。
      if (this.directEdit && this.brush) this.changes = [{ date: this.initialDate, ...this.brush }]
    },
    selectDays(changes) {
      this.directEdit = false
      this.changes = changes
    },
    async submit() {
      if (!this.ready) return
      const payload = {
        department_legacy_id: this.departmentId,
        expected_version: this.status.version,
        company_calendar_version: this.status.companyVersion,
        changes: this.changes,
        reason: this.reason.trim() || null
      }
      this.saving = true
      try {
        await applyDepartmentDayHeadcounts(payload)
        if (this._isDestroyed) return
        this.$message.success(this.departmentName + '指定日期人数已保存')
        this.$emit('saved', payload.changes)
      } catch (error) {
        if (this._isDestroyed) return
        if (error.response?.status === 409) this.stale = error.userMessage || '部门规则已变更，请刷新月历后重新选择。'
        else if (!error.response) this.stale = '暂未收到保存结果，请刷新月历核对。'
        else this.$message.error(error.userMessage || '指定日期人数保存失败，请核对后重试。')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.counts-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}
.brushes {
  display: grid;
  grid-template-columns: auto auto repeat(2, minmax(0, 1fr));
  align-items: center;
  gap: 10px;
}
.brushes button {
  min-height: 32px;
  padding: 5px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 18px;
  color: #475569;
  background: #fff;
  cursor: pointer;
  font: inherit;
}
.brushes button:enabled:hover {
  color: #00763f;
  border-color: #bbf7d0;
}
.brushes button:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
}
.brushes button[aria-pressed="true"] {
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
}
.brushes label,
.reason {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 8px;
}
.brushes .el-input-number {
  width: 100%;
}
.invalid {
  color: #b45309;
}
.adjust-actions {
  justify-content: flex-end;
}
.adjust-actions .att-warning {
  text-align: left;
}
@media (max-width: 680px) {
  .brushes {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
  }
  .brushes button {
    padding-inline: 4px;
  }
}
</style>
