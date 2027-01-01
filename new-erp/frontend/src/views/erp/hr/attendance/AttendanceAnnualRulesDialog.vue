<template>
  <el-dialog
    :visible="true" title="年假规则配置" width="760px" custom-class="att-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!writing" :show-close="!writing" @close="$emit('close')"
  >
    <div slot="title" class="att-toolbar">
      <strong class="el-dialog__title">年假规则配置</strong>
      <span v-if="!canManage" class="att-chip is-muted">只读</span>
      <span v-else-if="dirty" class="att-chip is-warn">尚未保存</span>
    </div>
    <div v-if="loading" class="att-muted"><i class="el-icon-loading" /> 正在读取年假规则…</div>
    <div v-else-if="!form" class="att-warning">
      {{ error }} <el-button type="text" @click="load">重新加载</el-button>
    </div>
    <template v-else>
      <el-form size="small" :class="{ 'read-only': !canManage }" :disabled="!editable" @submit.native.prevent>
        <section class="att-card">
          <h4 class="att-title">统一年休假日值班抵扣</h4>
          <div class="scheme-options" role="group" aria-label="值班抵扣方案">
            <button v-for="scheme in schemes" :key="scheme.key" type="button" class="scheme-card"
              :disabled="!editable" :aria-pressed="form.duty_scheme === scheme.key" @click="form.duty_scheme = scheme.key">
              <strong>{{ scheme.name }}</strong>
              <span class="att-muted">{{ scheme.summary }}</span>
            </button>
          </div>
          <div v-if="schemeFields.length" class="options scheme-params">
            <label v-for="field in schemeFields" :key="field.key">
              <span>{{ field.name }}（天/次）</span>
              <el-input-number v-model="form[field.key]" :label="field.name" controls-position="right"
                :min="0" :max="100" :step="0.5" :precision="2" />
            </label>
            <label v-if="form.duty_scheme === 'scheme_b'">
              <span>超出年假基数的部分转补休</span>
              <el-switch v-model="form.scheme_b_excess_to_comp" active-color="#008b4b" />
            </label>
          </div>
        </section>

        <section class="att-card">
          <div class="att-toolbar section-head">
            <h4 class="att-title">工龄与法定年假档位</h4>
            <el-button v-if="canManage" type="text" icon="el-icon-plus" :disabled="!editable || form.tiers.length >= 100"
              @click="addTier">添加档位</el-button>
          </div>
          <table class="att-table tiers">
            <colgroup>
              <col /><col style="width: 21%"><col style="width: 18%"><col style="width: 21%">
              <col v-if="canManage" style="width: 11%">
            </colgroup>
            <thead>
              <tr><th>档位名称</th><th>满（年）</th><th>不满（年）</th><th>法定天数</th><th v-if="canManage">操作</th></tr>
            </thead>
            <tbody>
              <tr v-for="(tier, index) in form.tiers" :key="index">
                <td data-label="档位名称"><el-input v-model.trim="tier.label" maxlength="100" aria-label="档位名称" /></td>
                <td data-label="满（年）">
                  <el-input-number v-model="tier.min_years" label="最低工龄" :min="0" :max="998" :precision="0"
                    :disabled="index === 0" :controls="false" />
                </td>
                <td data-label="不满（年）">{{ upperLimit(index) === 999 ? '不限' : upperLimit(index) || '待填' }}</td>
                <td data-label="法定天数">
                  <el-input-number v-model="tier.days" label="法定天数" :min="0" :max="366" :precision="2" :controls="false" />
                </td>
                <td v-if="canManage" data-label="操作">
                  <el-button v-if="index" type="text" class="remove-tier" :disabled="!editable"
                    @click="form.tiers.splice(index, 1)">删除</el-button>
                  <span v-else class="att-muted">起始档</span>
                </td>
              </tr>
            </tbody>
          </table>
          <div class="options">
            <div class="field">
              <span>工龄计算依据</span>
              <el-select v-model="form.work_years_source" aria-label="工龄计算依据" popper-class="att-popper">
                <el-option value="social_months" label="累计社保月数" />
                <el-option value="company_tenure" label="本公司在职月数" />
                <el-option value="max_both" label="社保与在职取较长" />
              </el-select>
            </div>
            <label>
              <span>在职月数自动递增</span>
              <el-switch v-model="form.auto_increment_social_months" active-color="#008b4b" />
            </label>
            <div class="field">
              <span>折算分母</span>
              <el-select v-model="form.denominator_mode" aria-label="折算分母" popper-class="att-popper">
                <el-option value="actual_year_days" label="当年实际天数" />
                <el-option value="fixed_365" label="固定 365 天" />
              </el-select>
            </div>
            <div class="field">
              <span>保留小数位</span>
              <el-select v-model="form.decimals" aria-label="保留小数位" popper-class="att-popper">
                <el-option :value="1" label="1 位小数" />
                <el-option :value="2" label="2 位小数" />
              </el-select>
            </div>
          </div>
        </section>

        <section class="att-card">
          <h4 class="att-title">周休、透支与钉钉扣假</h4>
          <div class="options">
            <label>
              <span>按个人考勤组免扣周休</span>
              <el-switch v-model="form.respect_personal_rest_days" active-color="#008b4b" />
            </label>
            <label>
              <span>工龄满 1 年允许提前透支</span>
              <el-switch v-model="form.allow_advance_overdraft" active-color="#008b4b" />
            </label>
            <div class="field">
              <span>工龄不满 1 年</span>
              <el-select v-model="form.under_one_year_default" aria-label="工龄不满 1 年" popper-class="att-popper">
                <el-option value="personal_leave" label="按事假处理" />
                <el-option value="no_leave" label="不休 / 正常出勤" />
              </el-select>
            </div>
            <label>
              <span>钉钉年假审批自动扣减</span>
              <el-switch v-model="form.dingtalk_auto_deduct" active-color="#008b4b" />
            </label>
            <label>
              <span>自动扣减起始日</span>
              <el-date-picker v-model="form.dingtalk_auto_deduct_from" type="date" popper-class="att-popper"
                :clearable="false" value-format="yyyy-MM-dd" />
            </label>
            <label>
              <span>每天折算小时数</span>
              <el-input-number v-model="form.hours_per_day" label="每天折算小时数" controls-position="right"
                :min="0.01" :max="24" :step="0.5" :precision="2" />
            </label>
          </div>
        </section>

        <section class="att-card">
          <h4 class="att-title">年末剩余年假处理</h4>
          <div class="options">
            <div class="field">
              <span>结账方式</span>
              <el-select v-model="form.carryover_mode" aria-label="结账方式" popper-class="att-popper">
                <el-option value="clear_year_end" label="年底清零" />
                <el-option value="extend_until" label="限额顺延至次年" />
                <el-option value="unlimited" label="全额顺延（不限期）" />
              </el-select>
            </div>
            <template v-if="form.carryover_mode === 'extend_until'">
              <label>
                <span>次年截止月日</span>
                <el-input v-model.trim="form.carryover_until" maxlength="5" placeholder="MM-DD" />
              </label>
              <label>
                <span>顺延上限（天）</span>
                <el-input-number v-model="form.carryover_cap_days" label="顺延上限" controls-position="right"
                  :min="0" :max="9999" :precision="2" />
              </label>
            </template>
          </div>
        </section>
      </el-form>

      <details v-if="canManage" class="att-card close-year">
        <summary>{{ year }} 年 · 年末结账试算与执行</summary>
        <div class="att-toolbar">
          <span class="att-muted">全公司 · 勾选豁免的员工保留原账，不结转到次年。</span>
          <el-button size="small" class="att-soft" :disabled="!editable || dirty" :loading="previewing" @click="preview">
            {{ quote ? '重新试算' : '开始试算' }}
          </el-button>
        </div>
        <div v-if="dirty" class="att-warning">试算使用已保存的规则。请先保存本次修改。</div>
        <div v-else-if="closeError" class="att-warning" role="alert">{{ closeError }}</div>
        <div v-else-if="result" class="att-chip" role="status">
          已结账 {{ result.posted_count }} 人，本年结清 {{ result.clear_days }} 天，次年顺延 {{ result.carryover_days }} 天
        </div>
        <template v-if="quote && !dirty">
          <div class="att-toolbar">
            <strong>待结账 {{ totals.people }} 人</strong>
            <span>豁免 {{ exempt.length }} 人</span>
            <span>本年结清 {{ totals.clear }} 天</span>
            <span>次年顺延 {{ totals.carry }} 天</span>
          </div>
          <table v-if="quote.items.length" class="att-table">
            <thead><tr><th>员工 / 部门</th><th>本年剩余</th><th>本年结清</th><th>次年顺延</th><th>豁免 / 状态</th></tr></thead>
            <tbody>
              <tr v-for="row in pageRows" :key="row.user_legacy_id">
                <td data-label="员工 / 部门">
                  <div><strong>{{ row.user_name }}</strong><div class="att-muted">{{ row.department_name || '未分配部门' }}</div></div>
                </td>
                <td data-label="本年剩余">{{ row.full_year_remain }} 天</td>
                <td data-label="本年结清">{{ isExempt(row) ? 0 : row.clear_days }} 天</td>
                <td data-label="次年顺延">
                  <div>
                    {{ isExempt(row) ? 0 : row.carryover_days }} 天
                    <div v-if="!isExempt(row) && row.carryover_days && row.expires_at" class="att-muted">至 {{ row.expires_at }}</div>
                  </div>
                </td>
                <td data-label="豁免 / 状态">
                  <span v-if="row.skip_reason" class="att-muted">{{ row.skip_reason }}</span>
                  <el-checkbox v-else v-model="exempt" :label="row.user_legacy_id" :disabled="!editable"
                    @change="confirmed = false">豁免</el-checkbox>
                </td>
              </tr>
            </tbody>
          </table>
          <el-empty v-else :image-size="60" description="暂无参与年结的员工" />
          <attendance-pager :page="page" :per-page="perPage" :total="quote.items.length" unit="人" @change="paginate" />
          <div v-if="!yearEnded" class="att-warning">该年度尚未结束，{{ year }} 年 12 月 31 日起可执行年结。</div>
          <div v-else-if="totals.people" class="att-toolbar confirm-area">
            <el-checkbox v-model="confirmed" :disabled="!editable">
              已核对 {{ year }} 年全公司名单和豁免人员，确认按入账时的实际余额结账
            </el-checkbox>
            <el-button size="small" type="success" :disabled="!confirmed || !editable" :loading="closing" @click="closeYear">
              执行年结
            </el-button>
          </div>
        </template>
      </details>
    </template>
    <template slot="footer">
      <div v-if="form && error" class="att-warning" role="alert">
        {{ error }}
        <el-button v-if="stale" type="text" :disabled="writing" @click="load">放弃修改并重新加载</el-button>
      </div>
      <el-button size="small" :disabled="writing" @click="$emit('close')">{{ dirty ? '取消' : '关闭' }}</el-button>
      <el-button v-if="canManage && form" size="small" type="success" :loading="saving"
        :disabled="!editable || !dirty" @click="save">保存规则</el-button>
    </template>
  </el-dialog>
</template>

<script>
import {
  getAnnualLeaveRules, saveAnnualLeaveRules, previewAnnualLeaveYearEnd, executeAnnualLeaveYearEnd
} from '@/api/erp/attendance'
import AttendancePager from './AttendancePager.vue'
import { today } from './records'

const schemeParams = {
  scheme_a: [
    { key: 'scheme_a_primary_extra_comp', name: '主值额外补休' },
    { key: 'scheme_a_secondary_extra_comp', name: '副值额外补休' }
  ],
  scheme_b: [
    { key: 'scheme_b_primary_offset', name: '主值直抵' },
    { key: 'scheme_b_secondary_offset', name: '副值直抵' }
  ]
}

export default {
  name: 'AttendanceAnnualRulesDialog',
  components: { AttendancePager },
  props: {
    year: { type: Number, required: true },
    canManage: { type: Boolean, required: true }
  },
  data() {
    return {
      form: null, original: '', loading: false, error: '', stale: false, saving: false,
      quote: null, previewing: false, page: 1, perPage: 10, exempt: [], confirmed: false,
      closing: false, result: null, closeError: ''
    }
  },
  computed: {
    writing() {
      return this.saving || this.closing
    },
    editable() {
      return this.canManage && !!this.form && !this.stale && !this.writing && !this.previewing
    },
    dirty() {
      return !!this.form && JSON.stringify(this.form) !== this.original
    },
    schemes() {
      const f = this.form
      const amount = value => value ?? '—'
      return [
        { key: 'scheme_a', name: '方案 A · 免扣并补休',
          summary: '免扣当日年假，主值另补 ' + amount(f.scheme_a_primary_extra_comp) + ' 天，副值另补 ' + amount(f.scheme_a_secondary_extra_comp) + ' 天' },
        { key: 'scheme_b', name: '方案 B · 系数直抵',
          summary: '主值抵 ' + amount(f.scheme_b_primary_offset) + ' 天，副值抵 ' + amount(f.scheme_b_secondary_offset) + ' 天年假' },
        { key: 'scheme_c', name: '方案 C · 仅免扣当日', summary: '主副值均只免扣当日年假，不额外记补休' }
      ]
    },
    schemeFields() {
      return schemeParams[this.form.duty_scheme] || []
    },
    yearEnded() {
      return today() >= this.year + '-12-31'
    },
    pageRows() {
      return this.quote.items.slice((this.page - 1) * this.perPage, this.page * this.perPage)
    },
    totals() {
      // 年结是全公司一次提交，翻页只影响展示，汇总和豁免名单必须覆盖全体员工。
      const rows = this.quote.items.filter(row => !row.skip_reason && !this.isExempt(row))
      const sum = field => rows.reduce((value, row) => value + Math.round(row[field] * 100), 0) / 100
      return { people: rows.length, clear: sum('clear_days'), carry: sum('carryover_days') }
    }
  },
  watch: {
    dirty(changed) {
      if (changed) this.resetQuote()
    },
    year: 'resetQuote',
    canManage: 'resetQuote'
  },
  created() {
    this.load()
  },
  methods: {
    applyRules(rules) {
      this.form = rules
      this.original = JSON.stringify(rules)
      this.stale = false
      this.resetQuote()
    },
    async load() {
      if (this.loading || this.writing) return
      this.loading = true
      this.error = ''
      this.form = null
      try {
        this.applyRules(await getAnnualLeaveRules())
      } catch (error) {
        this.error = error.userMessage || '读取年假规则失败'
      } finally {
        this.loading = false
      }
    },
    addTier() {
      this.form.tiers.push({ label: '', min_years: undefined, max_years: 999, days: undefined })
    },
    upperLimit(index) {
      // 一个分界点只编辑一次。上一档上限与下一档下限共用，末档按接口约定覆盖其余工龄。
      const next = this.form.tiers[index + 1]
      return next ? next.min_years : 999
    },
    async save() {
      if (!this.editable || !this.dirty) return
      const { business_version: version, ...rules } = this.form
      rules.tiers = rules.tiers.map((tier, i) => ({ ...tier, max_years: this.upperLimit(i) }))
      if (rules.tiers.some(t => !t.label.trim() || !Number.isFinite(t.days) || !(t.min_years < t.max_years))) {
        return this.$message.warning('请补齐档位名称和法定天数，起始工龄须从 0 年开始逐档递增')
      }
      // 规则接口允许部分更新，数字被清空后不能让 JSON 忽略该字段而无提示地保留旧值。
      const missing = [...schemeParams.scheme_a, ...schemeParams.scheme_b,
        { key: 'hours_per_day', name: '每天折算小时数' }, { key: 'carryover_cap_days', name: '顺延上限' }]
        .find(field => !Number.isFinite(rules[field.key]))
      if (missing) return this.$message.warning('请填写' + missing.name)
      if (!rules.dingtalk_auto_deduct_from) return this.$message.warning('请选择钉钉自动扣减起始日')
      if (!/^\d{2}-\d{2}$/.test(rules.carryover_until)) return this.$message.warning('次年截止月日请按 MM-DD 格式填写')
      this.error = ''
      this.saving = true
      try {
        this.applyRules(await saveAnnualLeaveRules({ expected_version: version, rules }))
        this.$message.success('年假规则已保存')
        this.$emit('saved')
      } catch (error) {
        this.stale = error.response?.status === 409 || !error.response || error.response.status >= 500
        this.error = error.userMessage || '保存失败，请重新核对规则'
      } finally {
        this.saving = false
      }
    },
    resetQuote() {
      this.quote = null
      this.exempt = []
      this.confirmed = false
      this.page = 1
      this.perPage = 10
      this.result = null
      this.closeError = ''
    },
    isExempt(row) {
      return this.exempt.includes(row.user_legacy_id)
    },
    paginate(page, perPage) {
      this.page = page
      this.perPage = perPage
    },
    async preview() {
      if (!this.editable || this.dirty) return
      const selected = new Set(this.exempt)
      this.previewing = true
      this.resetQuote()
      try {
        const quote = await previewAnnualLeaveYearEnd({ year: this.year })
        if (!this.canManage || quote.year !== this.year) return
        if (quote.rules.business_version !== this.form.business_version) {
          this.stale = true
          this.error = '年假规则已更新，请载入最新规则后再试算。'
          return
        }
        this.exempt = quote.items.filter(row => !row.skip_reason && selected.has(row.user_legacy_id))
          .map(row => row.user_legacy_id)
        this.quote = quote
      } catch (error) {
        this.closeError = error.userMessage || '年末结账试算失败'
      } finally {
        this.previewing = false
      }
    },
    async closeYear() {
      if (!this.editable || this.dirty || !this.confirmed || !this.quote || !this.totals.people ||
          this.quote.year !== this.year || !this.yearEnded) return
      this.closing = true
      try {
        // 后端会加锁重算余额，入账人数与天数以提交返回值为准。响应丢失时须重新核对流水，不能自动重试。
        this.result = await executeAnnualLeaveYearEnd({
          year: this.quote.year, expected_version: this.quote.rules.business_version, exempt_user_ids: this.exempt
        })
        this.$emit('saved')
      } catch (error) {
        this.closeError = !error.response || error.response.status >= 500
          ? '未能确认入账结果，请先核对年假流水再重新试算。' : error.userMessage || '结账失败，请重新试算。'
      } finally {
        this.quote = null
        this.confirmed = false
        this.closing = false
      }
    }
  }
}
</script>

<style scoped>
.att-card + .att-card,
.close-year,
.close-year > * + *,
.scheme-params,
.tiers + .options {
  margin-top: 12px;
}

.scheme-options {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.scheme-card {
  display: grid;
  align-content: start;
  gap: 4px;
  padding: 10px 12px;
  background: #fff;
  color: #1e293b;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  font: inherit;
  text-align: left;
}

.scheme-card:not(:disabled),
.close-year summary {
  cursor: pointer;
}

.scheme-card[aria-pressed="true"],
.scheme-card:not(:disabled):hover {
  border-color: #008b4b;
  background: #f0fdf4;
  color: #00763f;
}

.section-head,
.close-year .att-toolbar {
  justify-content: space-between;
}

.section-head {
  margin-bottom: 10px;
}

.section-head .att-title {
  margin: 0;
}

.tiers th,
.tiers td {
  padding: 7px 8px;
}

.tiers .remove-tier {
  color: #b91c1c;
}

.options {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  align-items: center;
  gap: 12px 20px;
}

.read-only ::v-deep .el-input.is-disabled .el-input__inner {
  color: #475569;
  background: #f8fafc;
}

.options label,
.options .field {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 12px;
  color: #475569;
}

.options .el-select,
.options .el-input,
.options .el-input-number {
  width: 174px;
}

.close-year summary {
  color: #00763f;
  font-size: 14px;
  font-weight: 700;
}

.confirm-area {
  padding: 10px 12px;
  border-radius: 8px;
  background: #f0fdf4;
}

.confirm-area .el-checkbox {
  display: flex;
  align-items: center;
  flex: 1 1 260px;
}

.confirm-area ::v-deep .el-checkbox__input {
  flex-shrink: 0;
}

@media (max-width: 780px) {
  .options,
  .scheme-options {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 480px) {
  .att-card {
    padding: 10px;
  }

  .options .el-select,
  .options .el-input,
  .options .el-input-number,
  .tiers .el-input-number {
    width: 100%;
  }
}
</style>
