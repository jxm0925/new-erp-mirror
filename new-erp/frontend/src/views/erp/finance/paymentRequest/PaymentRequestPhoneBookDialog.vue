<template>
  <el-dialog class="pr-overlay" custom-class="pr-dialog pr-phone-book" width="820px" append-to-body
    :visible="true" :lock-scroll="false" :close-on-click-modal="false" :before-close="close">
    <div slot="title" class="pr-tools-line">
      <span class="el-dialog__title">公司工作手机与宽带号码簿</span>
      <span class="pr-pill gray">话费充值提单可直接勾选</span>
    </div>

    <div class="pr-tools-line phone-filter">
      <el-input v-model.trim="keyword" placeholder="搜索号码、归属部门/人员或用途" clearable
        maxlength="120" @clear="search" @keyup.enter.native="search" />
      <el-select v-model="status" placeholder="全部状态" clearable @change="search">
        <el-option label="启用" value="enabled" />
        <el-option label="停用" value="disabled" />
      </el-select>
      <el-button type="success" icon="el-icon-search" :disabled="busy" @click="search">搜索</el-button>
      <el-button icon="el-icon-refresh" :disabled="busy" @click="reset">重置</el-button>
      <el-button type="success" icon="el-icon-plus" :disabled="busy" @click="edit()">新增号码</el-button>
    </div>

    <div v-loading="busy">
      <table class="pr-table pr-tools-list">
        <colgroup><col width="18%"><col width="15%"><col><col width="11%"><col width="14%"><col width="9%"><col width="126"></colgroup>
        <thead>
          <tr>
            <th>号码 / 宽带账号</th><th>归属部门/人员</th><th>用途备注</th><th>运营商</th>
            <th class="amount">常用充值额</th><th>状态</th><th>操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td data-label="号码 / 宽带账号"><strong>{{ row.phone_number }}</strong></td>
            <td data-label="归属部门/人员">{{ row.owner_name }}</td>
            <td data-label="用途备注"><div>{{ row.usage_label }}<small v-if="row.remark">{{ row.remark }}</small></div></td>
            <td data-label="运营商">{{ row.carrier || '—' }}</td>
            <td data-label="常用充值额" class="amount">{{ money(row.default_amount, meta.base_currency) }}</td>
            <td data-label="状态">
              <div><span class="pr-pill" :class="row.status === 'enabled' ? 'green' : 'gray'">
                {{ row.status === 'enabled' ? '启用' : '停用' }}
              </span></div>
            </td>
            <td data-label="操作">
              <div class="phone-actions">
                <el-button type="text" @click="edit(row)">编辑</el-button>
                <el-button type="text" :class="{ danger: row.status === 'enabled' }" @click="toggle(row)">
                  {{ row.status === 'enabled' ? '停用' : '启用' }}
                </el-button>
                <el-button type="text" class="danger" @click="removing = row">删除</el-button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="!rows.length" class="pr-tools-empty">
        {{ failed ? '号码簿加载失败' : busy ? '正在加载' : '暂无符合条件的号码' }}
        <el-button v-if="failed" type="text" @click="load(page)">重试</el-button>
      </div>
    </div>
    <el-pagination class="pr-tools-pager" background layout="total, sizes, prev, pager, next, jumper"
      :current-page="page" :page-size="perPage" :page-sizes="[10,20,50,100]" :pager-count="5"
      :total="total" :disabled="busy" @size-change="resize" @current-change="load" />

    <div slot="footer" class="pr-tools-foot">
      <span class="pr-hint">维护常用工作号后，充值申请无需反复手输手机号</span>
      <el-button type="success" :disabled="saving" @click="close">完成</el-button>
    </div>

    <el-dialog v-if="form" class="pr-overlay" custom-class="pr-dialog" style="--pr-width: 560px" append-to-body
      :title="form.id ? '编辑号码' : '新增号码'" :visible="true" :lock-scroll="false"
      :close-on-click-modal="false" :before-close="cancel">
      <div class="pr-grid">
        <label class="pr-field"><span>号码 / 宽带账号 <b>*</b></span>
          <el-input v-model.trim="form.phone_number" maxlength="40" />
        </label>
        <label class="pr-field"><span>归属部门/人员 <b>*</b></span>
          <el-input v-model.trim="form.owner_name" maxlength="80" />
        </label>
        <label class="pr-field"><span>用途 <b>*</b></span>
          <el-input v-model.trim="form.usage_label" maxlength="120" />
        </label>
        <label class="pr-field">运营商
          <el-input v-model.trim="form.carrier" maxlength="40" />
        </label>
        <label class="pr-field"><span>常用充值额（{{ meta.base_currency }}） <b>*</b></span>
          <el-input v-model.trim="form.default_amount" inputmode="decimal" maxlength="13" />
        </label>
        <label class="pr-field">排序
          <el-input-number v-model="form.sort" size="small" :min="0" :max="4294967295" :precision="0" controls-position="right" />
        </label>
        <label class="pr-field pr-wide">备注
          <el-input v-model.trim="form.remark" type="textarea" :rows="2" maxlength="255" />
        </label>
        <div class="pr-tools-line">启用
          <el-switch v-model="form.status" active-value="enabled" inactive-value="disabled" active-color="#008b4b" />
        </div>
      </div>
      <div slot="footer">
        <el-button :disabled="saving" @click="cancel">取消</el-button>
        <el-button type="success" :loading="saving" @click="save">保存</el-button>
      </div>
    </el-dialog>

    <el-dialog v-if="removing" class="pr-overlay" custom-class="pr-dialog" style="--pr-width: 440px" append-to-body
      title="删除号码" :visible="true" :lock-scroll="false" :close-on-click-modal="false" :before-close="cancel">
      确认删除 {{ removing.phone_number }}（{{ removing.owner_name }}）？已发起的充值申请仍会保留原始记录。
      <div slot="footer">
        <el-button :disabled="saving" @click="cancel">取消</el-button>
        <el-button type="danger" :loading="saving" @click="remove">确认删除</el-button>
      </div>
    </el-dialog>
  </el-dialog>
</template>

<script>
import { createPaymentPhoneBook, listPaymentPhoneBook, updatePaymentPhoneBook, deletePaymentPhoneBook } from '@/api/erp/paymentRequests'
import { money } from './payment'
import './paymentTools.css'

export default {
  name: 'PaymentRequestPhoneBookDialog',
  props: { meta: { type: Object, required: true } },
  data() {
    return {
      rows: [], keyword: '', status: '', filters: {}, page: 1, perPage: 10, total: 0,
      form: null, removing: null, loading: false, saving: false, failed: false, serial: 0
    }
  },
  computed: {
    busy() { return this.loading || this.saving }
  },
  created() { this.load(1) },
  methods: {
    money,
    close() { if (!this.saving) this.$emit('close') },
    search() {
      this.filters = { keyword: this.keyword, status: this.status }
      this.load(1)
    },
    reset() {
      this.keyword = this.status = ''
      this.perPage = 10
      this.search()
    },
    resize(size) {
      this.perPage = size
      this.load(1)
    },
    async load(page) {
      const serial = ++this.serial
      this.loading = true
      this.failed = false
      try {
        const { data } = await listPaymentPhoneBook({ ...this.filters, page, per_page: this.perPage })
        if (serial !== this.serial) return
        if (page > data.last_page) return this.load(data.last_page)
        this.rows = data.data
        this.page = data.current_page
        this.perPage = data.per_page || 10
        this.total = data.total
      } catch (error) {
        if (serial !== this.serial) return
        this.failed = true
        this.rows = []
        this.total = 0
        this.$message.error(error.userMessage || '号码簿加载失败')
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    edit(row = {}) {
      this.form = {
        id: row.id, phone_number: row.phone_number || '', owner_name: row.owner_name || '',
        usage_label: row.usage_label || '', carrier: row.carrier || '', default_amount: row.default_amount || '100.00',
        sort: row.sort || 0, status: row.status || 'enabled', remark: row.remark || ''
      }
    },
    cancel() {
      if (!this.saving) this.form = this.removing = null
    },
    save() {
      const { id, ...payload } = this.form
      if (!payload.phone_number || !payload.owner_name || !payload.usage_label) {
        return this.$message.warning('请填写号码或宽带账号、归属部门/人员和用途')
      }
      if (!/^\d{1,10}(\.\d{1,2})?$/.test(payload.default_amount) || Number(payload.default_amount) <= 0) {
        return this.$message.warning('常用充值额须大于零，最多保留两位小数')
      }
      this.change(() => id ? updatePaymentPhoneBook(id, payload) : createPaymentPhoneBook(payload), '号码已保存')
    },
    toggle(row) {
      const status = row.status === 'enabled' ? 'disabled' : 'enabled'
      this.change(() => updatePaymentPhoneBook(row.id, { status }), status === 'enabled' ? '号码已启用' : '号码已停用')
    },
    remove() {
      this.change(() => deletePaymentPhoneBook(this.removing.id), '号码已删除')
    },
    async change(request, message) {
      if (this.busy || !this.meta.permissions.phone_book) return
      this.saving = true
      try {
        await request()
        this.form = this.removing = null
        this.$message.success(message)
        this.$emit('refresh')
        await this.load(this.page)
      } catch (error) {
        this.$message.error(error.userMessage || '号码簿操作失败')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.phone-filter > .el-input {
  flex: 1 1 210px;
}
.phone-filter > .el-select {
  flex: 0 1 108px;
}
.phone-actions {
  display: flex;
  align-items: center;
  gap: 12px;
}
.phone-actions .el-button {
  margin: 0;
  padding: 2px 0;
  font-size: 12px;
}
.phone-actions .el-button.danger,
.pr-field b {
  color: #dc2626;
}
.pr-field .el-input-number {
  width: 100%;
}
@container pr-dialog (max-width: 680px) {
  .pr-phone-book .phone-filter > .el-input {
    flex-basis: 100%;
  }
  .pr-phone-book .phone-filter > .el-select {
    flex-grow: 1;
  }
}
@container pr-dialog (max-width: 460px) {
  .pr-phone-book .pr-tools-line.phone-filter {
    display: grid;
    grid-template-columns: 1fr 1fr 1.35fr;
    gap: 7px;
  }
  .pr-phone-book .phone-filter > .el-input,
  .pr-phone-book .phone-filter > .el-select {
    grid-column: 1 / -1;
  }
  .pr-phone-book .pr-tools-line.phone-filter .el-button {
    padding-inline: 4px;
  }
}
</style>
