<template>
  <settings-panel title="财务规则配置" group="财务与付款"
    description="设置发票限额、采购默认税率、账户与手续费类型以及付款申请的过账规则。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="failure" @reload="reload" @save="save">
    <template v-if="values">
      <div class="settings-grid">
        <section class="settings-card">
          <div class="settings-toolbar">
            <h3 class="settings-section">发票含税限额</h3>
            <span class="option">
              {{ limit.enabled ? '已启用' : '未启用' }}
              <el-switch v-model="limit.enabled" active-color="#008b4b" aria-label="启用发票限额" :disabled="readonly" />
            </span>
          </div>
          <label class="amount">
            单张发票含税上限（本位币）
            <el-input v-model.trim="limit.max_amount_base_currency" size="small" inputmode="decimal" maxlength="15"
              placeholder="请输入限额，最多两位小数" :disabled="readonly || !limit.enabled" aria-label="单张发票含税限额" />
          </label>
        </section>
        <section class="settings-card">
          <div class="settings-toolbar">
            <h3 class="settings-section">税率配置</h3>
            <span class="option">
              默认采购税率
              <el-select v-model="values.default_purchase_tax_rate" size="small" aria-label="默认采购税率" :disabled="readonly">
                <el-option v-for="rate in values.tax_rates" :key="rate" :value="rate" :label="rate + '%'" />
              </el-select>
            </span>
          </div>
          <div class="rate-list" role="group" aria-label="可选税率">
            <span v-for="rate in values.tax_rates" :key="rate" class="rate"
              :class="{ 'default-rate': rate === values.default_purchase_tax_rate }">
              {{ rate }}%
              <span v-if="rate === values.default_purchase_tax_rate"> · 默认</span>
              <button v-else-if="canManage" type="button" class="el-icon-close" :disabled="busy"
                :aria-label="'移除税率 ' + rate + '%'" @click="removeRate(rate)" />
            </span>
            <template v-if="canManage">
              <div v-if="addingRate" class="rate-entry">
                <el-input ref="rateInput" v-model.trim="newRate" size="small" placeholder="0 ~ 100"
                  :disabled="busy" inputmode="decimal" aria-label="新增税率"
                  @keyup.enter.native.prevent="addRate" @keyup.esc.native="cancelRate">
                  <span slot="suffix">%</span>
                </el-input>
                <el-button type="text" size="small" :disabled="busy || !newRate" @click="addRate">确定</el-button>
                <el-button type="text" size="small" :disabled="busy" @click="cancelRate">取消</el-button>
              </div>
              <button v-else class="add-rate" type="button" :disabled="busy" @click="startRate">
                <i class="el-icon-plus" /> 添加税率
              </button>
            </template>
          </div>
        </section>
      </div>
      <settings-dictionary v-model="active" :groups="groups" :values="values" editable-custom-code
        :removed="removed" :added="added" :can-manage="canManage" :busy="busy" @add="add" @remove="toggleRemoval" />
      <section class="settings-card posting">
        <div class="settings-toolbar">
          <h3 class="settings-section">付款申请同步过账资金流水</h3>
          <el-switch v-model="posting.enabled" active-color="#008b4b" :disabled="readonly" aria-label="付款申请同步过账资金流水" />
        </div>
        <p><i class="el-icon-warning-outline" /> 默认关闭。启用后，选择正式账户并勾选过账会扣减账户余额，请避免重复记账。历史已付单不补记，已过账单退款时可同步退回余额。</p>
        <div class="posting-options">
          <span class="option">
            <el-switch v-model="posting.default_checked" active-color="#008b4b" :disabled="readonly || !posting.enabled"
              aria-label="付款时默认勾选同步过账" />
            付款时默认勾选同步过账
          </span>
          <span class="option">
            <el-switch v-model="posting.allow_dingtalk_auto_post" active-color="#008b4b" :disabled="readonly || !posting.enabled"
              aria-label="允许钉钉同步单自动过账" />
            允许钉钉同步单自动过账
          </span>
        </div>
      </section>
    </template>
  </settings-panel>
</template>

<script>
import { getFinanceRuleSettings, saveFinanceRuleSettings } from '@/api/erp/finance'
import SettingsPanel from './SettingsPanel.vue'
import SettingsDictionary from './SettingsDictionary.vue'

export default {
  name: 'FinanceRuleSettings',
  components: { SettingsPanel, SettingsDictionary },
  data: () => ({
    active: 'finance_account_types',
    addingRate: false,
    groups: [
      { key: 'finance_account_types', name: '账户类型', limit: 40 },
      { key: 'finance_fee_types', name: '手续费类型', limit: 40 }
    ].map(group => ({ ...group, hint: '内置编码不可更改或删除。历史单据已引用的类型仅可停用。' })),
    values: null, versions: {}, snapshot: '', newRate: '', added: [], removed: [],
    canManage: false, loading: false, saving: false, conflict: false, failure: ''
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() {
      return !!this.values && (!!this.newRate || this.removed.length > 0 || this.snapshot !== JSON.stringify(this.values))
    },
    readonly() { return !this.canManage || this.busy },
    limit() { return this.values.invoice_amount_limit },
    posting() { return this.values.payment_request_ledger_posting }
  },
  created() { this.reload() },
  methods: {
    apply({ values, versions, can_manage }) {
      this.values = values
      this.versions = versions
      this.canManage = can_manage
      this.snapshot = JSON.stringify(values)
      this.cancelRate()
      this.added = []
      this.removed = []
      this.conflict = false
      this.failure = ''
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃尚未保存的财务规则。', '重新读取', { type: 'warning' }) }
        catch { return }
      }
      this.loading = true
      try {
        const { data } = await getFinanceRuleSettings()
        this.apply(data.data)
      } catch (error) {
        this.failure = error.userMessage || '财务规则读取失败，请重新读取'
        if (error.response?.status === 403) this.canManage = false
      } finally { this.loading = false }
    },
    startRate() {
      this.addingRate = true
      this.$nextTick(() => this.$refs.rateInput?.focus())
    },
    cancelRate() {
      this.newRate = ''
      this.addingRate = false
    },
    addRate() {
      if (this.readonly) return
      const rate = Number(this.newRate)
      if (!/^\d{1,3}(?:\.\d{1,2})?$/.test(this.newRate) || rate > 100) {
        return this.$message.warning('税率须在 0 到 100 之间，最多保留两位小数')
      }
      if (this.values.tax_rates.includes(rate)) return this.$message.warning('该税率已存在')
      this.values.tax_rates.push(rate)
      this.values.tax_rates.sort((a, b) => a - b)
      this.cancelRate()
    },
    removeRate(rate) {
      if (this.readonly || rate === this.values.default_purchase_tax_rate) return
      this.values.tax_rates = this.values.tax_rates.filter(v => v !== rate)
    },
    add(row) {
      this.values[this.active].push(row)
      this.added.push(row)
    },
    toggleRemoval(row) {
      if (this.added.includes(row)) {
        this.added = this.added.filter(item => item !== row)
        this.values[this.active] = this.values[this.active].filter(item => item !== row)
      } else if (this.removed.includes(row)) {
        this.removed = this.removed.filter(item => item !== row)
      } else this.removed.push(row)
    },
    async save() {
      if (this.busy || !this.canManage || this.conflict) return
      if (!this.dirty) return this.$message.info('财务规则未修改')
      if (this.newRate) return this.$message.warning('请先添加或清空输入的税率')
      const amount = this.limit.max_amount_base_currency
      if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(amount) || (this.limit.enabled && Number(amount) <= 0)) {
        return this.$message.warning('发票限额最多为 999999999999.99，启用时须大于 0，最多保留两位小数')
      }
      const values = { ...this.values }
      // 保留待删除的原行。保存时服务端复核历史引用，若被拒绝可以撤销删除并改为停用。
      for (const { key, name } of this.groups) {
        const rows = values[key].filter(row => !this.removed.includes(row))
        if (!rows.some(row => row.enabled)) return this.$message.warning('至少保留一个启用的' + name)
        if (rows.some(row => !/^[a-z][a-z0-9_]{0,39}$/.test(row.code))) {
          return this.$message.warning(name + '编码须以小写字母开头，只能包含小写字母、数字和下划线')
        }
        if (new Set(rows.map(row => row.code)).size !== rows.length) return this.$message.warning(name + '编码不能重复')
        if (rows.some(row => !row.label || !Number.isInteger(row.sort_order))) return this.$message.warning('请填全' + name + '名称和排序')
        values[key] = rows
      }
      this.saving = true
      try {
        const { data } = await saveFinanceRuleSettings({ values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('财务规则已保存')
      } catch (error) {
        this.conflict = error.response?.status === 409
        const messages = error.response?.data?.errors || {}
        const key = Object.keys(messages)[0]?.split('.')[0]
        if (this.groups.some(group => group.key === key)) this.active = key
        this.failure = this.conflict ? '财务规则已由他人修改，请核对当前草稿后重新读取。'
          : Object.values(messages)[0]?.[0] || error.userMessage || '保存结果未确认，请重新读取'
        if (error.response?.status === 403) this.canManage = false
        this.$message.error(this.failure)
      } finally { this.saving = false }
    }
  }
}
</script>

<style scoped>
.amount, .option {
  font-size: 12px;
  color: #475569;
}
.amount {
  display: grid;
  gap: 6px;
  margin-top: 16px;
}
.option, .rate-list, .rate-entry, .rate, .posting-options {
  display: flex;
  gap: 8px;
  align-items: center;
}
.option .el-select {
  width: 108px;
}
.rate-list {
  margin-top: 14px;
  flex-wrap: wrap;
}
.rate, .add-rate {
  gap: 4px;
  border: 1px solid #bbf7d0;
  padding: 4px 10px;
  font-size: 12px;
  line-height: 18px;
  border-radius: 8px;
  color: #00763f;
  background: #f0fdf4;
}
.rate.default-rate {
  color: #fff;
  border-color: #008b4b;
  background: #008b4b;
}
.rate .el-icon-close {
  border: 0;
  padding: 2px;
  border-radius: 50%;
  color: #dc3d43;
  background: transparent;
  cursor: pointer;
}
.rate .el-icon-close:hover {
  color: #b91c1c;
  background: #fef2f2;
}
.add-rate {
  background: #fff;
  color: #008b4b;
  border: 1px dashed #008b4b;
  cursor: pointer;
}
.add-rate:hover {
  color: #00763f;
  background: #f0fdf4;
}
.rate-entry .el-input {
  width: 108px;
  line-height: 32px;
}
.rate-entry .el-button {
  margin-left: 0;
}
.settings-card.posting {
  border-color: #fde68a;
  background: #fffbeb;
}
.posting p {
  color: #92400e;
  font-size: 12px;
  line-height: 1.6;
  margin: 8px 0 14px;
}
.posting-options {
  flex-wrap: wrap;
  gap: 12px 28px;
}
@media (max-width: 780px) {
  .posting-options {
    align-items: flex-start;
    flex-direction: column;
  }
}
</style>
