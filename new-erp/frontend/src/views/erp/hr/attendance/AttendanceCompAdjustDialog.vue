<template>
  <el-dialog
    :visible="true" title="手工调整补休" width="560px" custom-class="att-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')"
  >
    <div v-if="selecting">
      <form class="att-toolbar person-filter" @submit.prevent="query">
        <el-input v-model.trim="filters.keyword" clearable size="small" maxlength="100" :placeholder="searchPlaceholder" />
        <el-button type="success" size="small" native-type="submit" icon="el-icon-search">查询</el-button>
        <el-button size="small" @click="reset">重置</el-button>
      </form>
      <section v-loading="loading" class="person-list">
        <div v-if="error" class="att-warning">
          {{ error }} <el-button type="text" @click="refresh()">重试</el-button>
        </div>
        <button v-for="row in rows" :key="row.user_legacy_id" type="button" class="person" @click="choose(row)">
          <span>{{ row.user_name }} · {{ row.department_name || '未分配部门' }}（#{{ row.user_legacy_id }}）</span>
          <span class="att-muted">余额 {{ row.balance }} 天 <i class="el-icon-arrow-right" /></span>
        </button>
        <el-empty v-if="!loading && !error && !rows.length" :image-size="60" description="暂无匹配的在职员工" />
      </section>
      <attendance-pager v-if="!error" :total="total" :page="page" :per-page="perPage" @change="refresh" />
    </div>
    <el-form v-else label-position="top" size="small" :disabled="saving || unconfirmed" @submit.native.prevent>
      <div class="person selected">
        <div>
          <strong>{{ selected.user_name }} · {{ selected.department_name || '未分配部门' }}（#{{ selected.user_legacy_id }}）</strong>
          <div>可用余额 {{ selected.balance }} 天</div>
        </div>
        <el-button type="text" @click="selecting = true">更换员工</el-button>
      </div>
      <div class="adjust-grid">
        <el-form-item label="调整方向">
          <el-radio-group v-model="direction">
            <el-radio-button :label="1">增加</el-radio-button>
            <el-radio-button :label="-1">扣减</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="调整天数（最多 5 天）" required>
          <el-input-number v-model="amount" :precision="2" :step="0.5" :min="0" :max="5" label="调整天数" />
        </el-form-item>
      </div>
      <el-form-item v-if="direction === 1" label="有效期至">
        <el-date-picker v-model="expiry" popper-class="att-popper" type="date" value-format="yyyy-MM-dd"
          :picker-options="picker" placeholder="留空表示不过期" />
      </el-form-item>
      <el-form-item label="调整原因" required>
        <el-input v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="请填写本次调整的原因" />
      </el-form-item>
      <div v-if="failure" class="att-warning" role="alert">{{ failure }}</div>
    </el-form>
    <template slot="footer">
      <el-button size="small" :disabled="saving" @click="$emit('close')">取消</el-button>
      <el-button v-if="selecting && selected" size="small" @click="selecting = false">返回调整</el-button>
      <el-button v-if="!selecting" size="small" type="success" :loading="saving" :disabled="unconfirmed" @click="submit">确认调整</el-button>
    </template>
  </el-dialog>
</template>

<script>
import { adjustCompLeave, listCompLeaveSummary } from '@/api/erp/attendance'
import { attendanceReport, today } from './records'
import AttendancePager from './AttendancePager.vue'

// 调账走核验权限，不能借用要求排班管理权且可跨部门检索的支援人员接口。
export default {
  name: 'AttendanceCompAdjustDialog',
  components: { AttendancePager },
  mixins: [attendanceReport(() => ({ keyword: '', for_adjustment: 1 }), listCompLeaveSummary)],
  props: { person: { type: Object, default: null } },
  data() {
    return {
      selected: this.person, selecting: !this.person, amount: 0.5, direction: 1,
      reason: '', expiry: null, saving: false, unconfirmed: false, failure: '',
      picker: {
        disabledDate: date => Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) < Date.parse(today())
      }
    }
  },
  computed: {
    searchPlaceholder() {
      const scope = this.meta.action_scopes['attendance.verify'].scope
      if (scope === 'self') return '搜索本人'
      if (this.meta.department_legacy_id != null) return '搜索本部门在职员工'
      return scope === 'all' ? '搜索全公司在职员工' : '搜索可调整的在职员工'
    }
  },
  methods: {
    choose(row) {
      // 跨部门重新选人时不能沿用上一位员工的扣减天数、原因和有效期。
      if (this.selected && this.selected.user_legacy_id !== row.user_legacy_id) {
        this.direction = 1
        this.amount = 0.5
        this.reason = ''
        this.expiry = null
      }
      this.selected = row
      this.selecting = false
      this.failure = ''
    },
    async submit() {
      if (this.saving || this.unconfirmed || !this.meta.permissions['attendance.verify']) return
      if (!(this.amount > 0 && this.amount <= 5)) return this.$message.warning('请填写大于 0 且不超过 5 天的调整天数')
      if (!this.reason.trim()) return this.$message.warning('请填写调整原因')
      if (this.direction === 1 && this.expiry && this.expiry < today()) return this.$message.warning('到期日不能早于今天')
      this.saving = true
      this.failure = ''
      try {
        const entry = await adjustCompLeave({
          department_legacy_id: this.meta.department_legacy_id ?? this.selected.department_legacy_id ?? undefined,
          user_legacy_id: this.selected.user_legacy_id,
          change_days: this.direction * this.amount,
          expires_at: this.direction === 1 ? this.expiry : null,
          reason: this.reason.trim()
        })
        this.$message.success(entry.user_name + ' 的补休已调整，变动后余额 ' + entry.balance_after + ' 天')
        this.$emit('saved')
      } catch (error) {
        // 手工调账没有幂等键。响应丢失时不能自动重复扣减。
        this.unconfirmed = !error.response || error.response.status >= 500
        if (this.unconfirmed) this.$emit('uncertain')
        this.failure = this.unconfirmed ? '暂时无法确认调整结果，请先关闭弹窗核对流水，避免重复调账。' : error.userMessage
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.person-filter .el-input {
  flex: 1 1 160px;
}

.person-list {
  margin-top: 10px;
  min-height: 80px;
}

.person {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  padding: 10px;
  color: #1e293b;
  font-size: 13px;
  border: none;
  border-bottom: 1px solid #f1f5f9;
  background: #fff;
  cursor: pointer;
}

.person:hover,
.person.selected {
  color: #00763f;
  background: #f0fdf4;
}

.person.selected {
  margin-bottom: 14px;
  padding: 12px;
  cursor: default;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
}

.adjust-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 14px;
}

.el-form-item {
  margin-bottom: 14px;
}

.el-form-item ::v-deep .el-form-item__label {
  padding: 0;
}

@media (max-width: 780px) {
  .adjust-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
