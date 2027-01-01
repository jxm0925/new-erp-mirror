<template>
  <section v-loading="loading" class="red-invoice-page">
    <!-- 顶部操作栏 -->
    <header class="page-heading">
      <h1>{{ draftId ? '红冲草稿 ' + draft.document_no : '开具红字发票' }}</h1>
      <div class="heading-actions">
        <el-button class="btn-default" :disabled="busy" @click="back">{{ backLabel }}</el-button>
        <el-button v-if="canSave" class="btn-default" :disabled="busy" :loading="draftSaving" @click="saveDraft">保存草稿</el-button>
        <el-button v-if="canConfirm" type="danger" class="btn-red" :disabled="busy" :loading="submitting" @click="confirmRed">确认红冲</el-button>
      </div>
    </header>

    <!-- 顶部提示条 -->
    <div class="business-alert">
      <svg class="alert-info-icon" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
        <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.253a.25.25 0 0 1 .247.25v3.25a.75.75 0 0 0 1.5 0v-3.5A1.75 1.75 0 0 0 9.25 9H9Z" clip-rule="evenodd" />
      </svg>
      <span>{{ draftId && !canSave ? '请核对已保存的红冲草稿，确认后将按草稿金额冲减原票对应的结算金额。' : '红字发票将生成一条新的会计事实，不会修改原蓝字发票。' }}</span>
    </div>

    <!-- 上方栅格：原蓝票信息与红冲信息 -->
    <section class="top-grid">
      <!-- 左侧：原蓝票信息 -->
      <article class="panel original-panel">
        <h2>原蓝票信息 · {{ isSales ? '销项' : '进项' }}</h2>
        <dl class="original-grid">
          <div class="info-row"><dt>发票记录号</dt><dd>{{ original.document_no || '—' }}</dd></div>
          <div class="info-row"><dt>发票号码</dt><dd>{{ original.invoice_no || '—' }}</dd></div>
          <div class="info-row"><dt>发票代码</dt><dd>{{ original.invoice_code || '—' }}</dd></div>
          <div class="info-row"><dt>发票类型</dt><dd>{{ invoiceType(original.invoice_type) }}</dd></div>
          <div class="info-row"><dt>{{ isSales ? '客户' : '供应商' }}</dt><dd>{{ original.party_name_snapshot || '—' }}</dd></div>
          <div class="info-row"><dt>开票日期</dt><dd>{{ original.invoice_date || '—' }}</dd></div>
          <div class="info-row"><dt>币种</dt><dd>{{ original.currency }}</dd></div>
          <div class="info-row"><dt>原价税合计</dt><dd>{{ money(original.amount_incl_tax) }} {{ original.currency }}</dd></div>
          <div class="info-row"><dt>原未税金额</dt><dd>{{ money(original.amount_excl_tax) }} {{ original.currency }}</dd></div>
          <div class="info-row"><dt>原税额</dt><dd>{{ money(original.tax_amount) }} {{ original.currency }}</dd></div>
          <div class="info-row"><dt>已匹配金额（含税）</dt><dd>{{ money(original.matched_amount) }} {{ original.currency }}</dd></div>
          <div class="info-row red-highlight"><dt>可红冲剩余金额（不含税）</dt><dd>{{ money(preview.red_remaining_excl_tax) }} {{ original.currency }}</dd></div>
        </dl>
      </article>

      <!-- 右侧：红冲信息 -->
      <article class="panel red-info">
        <h2>红冲信息</h2>
        <div v-if="draft" class="draft-header">
          <span>{{ invoiceType(draft.invoice_type) }}</span>
          <span v-if="draft.invoice_no">发票号码 {{ draft.invoice_no }}</span>
          <span v-if="draft.invoice_code">发票代码 {{ draft.invoice_code }}</span>
        </div>
        <el-form label-position="left" label-width="110px" size="small" class="red-form">
          <el-form-item label="红冲方式">
            <el-radio-group v-model="form.red_scope" :disabled="!editable" class="red-radio-group" @change="changeScope">
              <el-radio label="full">全额红冲</el-radio>
              <el-radio label="partial">部分红冲</el-radio>
            </el-radio-group>
          </el-form-item>

          <el-form-item label="原蓝票">
            <span class="invoice-source">{{ blueLabel || '—' }}</span>
          </el-form-item>

          <el-form-item label="红字发票日期" required>
            <el-date-picker
              v-model="form.red_date"
              :disabled="!editable"
              type="date"
              value-format="yyyy-MM-dd"
              placeholder="选择日期"
              style="width: 100%;"
            />
          </el-form-item>

          <el-form-item label="红冲原因" required>
            <el-select v-model="form.red_reason" :disabled="!editable" placeholder="请选择红冲原因" style="width: 100%;">
              <el-option label="开票有误" value="开票有误" />
              <el-option v-if="isSales" label="销售退货" value="销售退货" />
              <el-option v-else label="采购退货" value="采购退货" />
              <el-option label="折让或金额调整" value="折让或金额调整" />
              <el-option label="其他" value="其他" />
            </el-select>
          </el-form-item>

          <el-form-item label="备注" class="remark-item">
            <el-input
              v-model.trim="form.remark"
              :disabled="!editable"
              type="textarea"
              :rows="3"
              maxlength="200"
              show-word-limit
              placeholder="请输入备注（选填）"
            />
          </el-form-item>
        </el-form>
      </article>
    </section>

    <!-- 中部：红冲金额与税额 -->
    <section class="panel amount-panel">
      <div class="section-title">
        <h2>红冲金额与税额</h2>
        <svg class="title-info-icon" viewBox="0 0 20 20" width="15" height="15" fill="currentColor">
          <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.253a.25.25 0 0 1 .247.25v3.25a.75.75 0 0 0 1.5 0v-3.5A1.75 1.75 0 0 0 9.25 9H9Z" clip-rule="evenodd" />
        </svg>
      </div>

      <div class="tax-wrap">
        <table class="red-amount-table">
          <thead>
            <tr>
              <th style="width: 9%;">税率</th>
              <th>原未税金额（{{ original.currency }}）</th>
              <th>原税额（{{ original.currency }}）</th>
              <th>已红冲未税金额（{{ original.currency }}）</th>
              <th style="width: 18%;">本次红冲未税金额（{{ original.currency }}）<span class="required-star">*</span></th>
              <th style="width: 17%;">本次红冲税额（{{ original.currency }}）<span class="required-star">*</span></th>
              <th>本次红冲价税合计（{{ original.currency }}）</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td class="col-center">{{ taxRates.map(rate => rate + '%').join(' / ') || '—' }}</td>
              <td class="col-center">{{ money(original.amount_excl_tax) }}</td>
              <td class="col-center">{{ money(original.tax_amount) }}</td>
              <td class="col-center">{{ money(preview.red_total_excl_tax) }}</td>
              <td class="col-center">
                <el-input
                  :value="form.amount_excl_tax"
                  @input="editAmount('amount_excl_tax', $event)"
                  :disabled="form.red_scope === 'full' || !editable"
                  size="small"
                  class="table-cell-input"
                  @blur="normalizeAmounts"
                />
              </td>
              <td class="col-center">
                <el-input
                  :value="form.tax_amount"
                  @input="editAmount('tax_amount', $event)"
                  :disabled="form.red_scope === 'full' || !editable"
                  size="small"
                  class="table-cell-input"
                  @blur="normalizeAmounts"
                />
              </td>
              <td class="col-center cell-bold">{{ money(form.amount_incl_tax) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <th class="col-center">合计</th>
              <th class="col-center">{{ money(original.amount_excl_tax) }}</th>
              <th class="col-center">{{ money(original.tax_amount) }}</th>
              <th class="col-center">{{ money(preview.red_total_excl_tax) }}</th>
              <th class="col-center cell-bold">{{ money(form.amount_excl_tax) }}</th>
              <th class="col-center cell-bold">{{ money(form.tax_amount) }}</th>
              <th class="col-center cell-bold">{{ money(form.amount_incl_tax) }}</th>
            </tr>
          </tfoot>
        </table>
      </div>

      <div v-if="savedTaxDetail.length > 1" class="draft-tax-detail">
        <span v-for="(row, index) in savedTaxDetail" :key="index">
          税率 {{ row.tax_rate == null ? '—' : row.tax_rate + '%' }} · 未税 {{ money(row.amount_excl_tax) }} · 税额 {{ money(row.tax_amount) }} {{ original.currency }}
        </span>
      </div>

      <!-- 提示与校验并列框 -->
      <div class="amount-bottom">
        <div class="warning-box">
          <svg class="warning-icon" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
            <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd" />
          </svg>
          <span>确认红冲后，按本次红冲金额生成负向匹配记录。原蓝票和原匹配记录保留。</span>
        </div>

        <div class="check-box">
          <h3>保存校验</h3>
          <p :class="amountValid ? 'pass' : 'fail'">
            <svg class="chk-svg" viewBox="0 0 20 20" width="14" height="14" fill="currentColor">
              <path v-if="amountValid" fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
              <path v-else fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span>红冲金额未超过可红冲余额：{{ money(form.amount_incl_tax) }} ≤ {{ money(preview.red_remaining_amount) }}</span>
          </p>
          <p :class="taxValid ? 'pass' : 'fail'">
            <svg class="chk-svg" viewBox="0 0 20 20" width="14" height="14" fill="currentColor">
              <path v-if="taxValid" fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
              <path v-else fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span>本次未税金额、税额均须在各自可红冲余额内</span>
          </p>
          <p :class="scopeValid ? 'pass' : 'fail'">
            <svg class="chk-svg" viewBox="0 0 20 20" width="14" height="14" fill="currentColor">
              <path v-if="scopeValid" fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
              <path v-else fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span>{{ scopeValid ? '价税合计校验通过' : '请核对价税合计及红冲方式' }}（未税 {{ money(form.amount_excl_tax) }}，税额 {{ money(form.tax_amount) }}）</span>
          </p>
        </div>
      </div>
    </section>

    <!-- 下方栅格：关联匹配处理与操作日志 -->
    <section class="bottom-grid">
      <!-- 左侧：原蓝票关联匹配处理 -->
      <article class="panel handling-panel">
        <h2>原蓝票关联匹配处理</h2>
        <p class="handling-rule">保留原匹配历史，通过负向记录冲减{{ isSales ? '销售订单' : '采购结算单' }}的已开票金额。</p>

        <h3>当前状态概览</h3>
        <div class="state-table">
          <div class="state-col">
            <span>已匹配金额（含税）</span>
            <b>{{ money(original.matched_amount) }} {{ original.currency }}</b>
          </div>
          <div class="state-col">
            <span>未匹配金额（含税）</span>
            <b>{{ money(original.unmatched_amount) }} {{ original.currency }}</b>
          </div>
          <div class="state-col">
            <span>本次红冲金额（含税）</span>
            <b>{{ money(form.amount_incl_tax) }} {{ original.currency }}</b>
          </div>
          <div class="state-col">
            <span>可红冲余额（含税）</span>
            <b>{{ money(preview.red_remaining_amount) }} {{ original.currency }}</b>
          </div>
        </div>
      </article>

      <!-- 右侧：草稿操作日志 -->
      <article class="panel log-panel">
        <h2>草稿操作日志</h2>
        <el-table :data="draft && draft.logs || []" size="small" border class="log-table" empty-text="暂无草稿操作记录">
          <el-table-column prop="created_at" label="操作时间" min-width="98" align="center" />
          <el-table-column prop="operator_name" label="操作人" width="80" align="center" />
          <el-table-column prop="content" label="操作内容" min-width="132" />
        </el-table>
      </article>
    </section>

    <!-- 底部操作按钮 -->
    <footer class="footer-actions">
      <el-button class="btn-default" :disabled="busy" @click="back">{{ backLabel }}</el-button>
      <el-button v-if="canSave" class="btn-default" :disabled="busy" :loading="draftSaving" @click="saveDraft">保存草稿</el-button>
      <el-button v-if="canConfirm" type="danger" class="btn-red" :disabled="busy" :loading="submitting" @click="confirmRed">确认红冲</el-button>
    </footer>
  </section>
</template>

<script>
import cachedPageRoute from '@/utils/cachedPageRoute'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'
import { getFinanceInvoiceRedPreview, createFinanceRedInvoice, createFinanceRedInvoiceDraft, confirmFinanceRedInvoiceDraft } from '../../../api/erp/finance'
import { roundInvoiceAmount, sumInvoiceAmounts } from '../../../utils/financeInvoiceAmount'

const today = () => {
  const date = new Date()
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

export default {
  mixins: [cachedPageRoute],
  name: 'FinanceInvoiceRed',
  data: () => ({
    loading: false,
    submitting: false,
    draftSaving: false,
    reservation: null,
    draft: null,
    savedForm: null,
    original: {},
    preview: {
      red_remaining_amount: '0',
      red_remaining_excl_tax: '0',
      red_remaining_tax_amount: '0'
    },
    form: {
      red_scope: 'full',
      red_date: today(),
      red_reason: '开票有误',
      invoice_type: 'vat_special',
      amount_excl_tax: '0.00',
      tax_amount: '0.00',
      amount_incl_tax: '0.00',
      remark: ''
    }
  }),
  computed: {
    isSales() {
      return this.original.invoice_direction === 'sales'
    },
    busy() {
      return this.loading || this.submitting || this.draftSaving
    },
    draftId() {
      return this.draft?.id
    },
    canSave() {
      return !!(this.draftId || this.reservation) && this.$can('finance.invoice.create')
    },
    editable() {
      return this.canSave && !this.busy
    },
    canConfirm() {
      return this.$can('finance.invoice.confirm') && !!(this.draftId || this.canSave)
    },
    backLabel() {
      return this.$can('finance.invoice.view') ? '返回发票详情' : '返回控制台'
    },
    amountScale() {
      const amounts = [this.original.amount_excl_tax, this.original.tax_amount, this.original.amount_incl_tax,
        this.draft?.amount_excl_tax, this.draft?.tax_amount, this.draft?.amount_incl_tax,
        this.preview.red_remaining_excl_tax, this.preview.red_remaining_tax_amount, this.preview.red_remaining_amount]
      return amounts.some(value => roundInvoiceAmount(value || 0, 4) !== roundInvoiceAmount(roundInvoiceAmount(value || 0), 4)) ? 4 : 2
    },
    blueLabel() {
      return [this.original.document_no, this.original.invoice_no || this.original.invoice_code].filter(Boolean).join(' / ')
    },
    taxRates() {
      const details = this.savedTaxDetail.length ? this.savedTaxDetail : this.original.tax_detail || []
      return [...new Set(details.map(row => row.tax_rate).filter(rate => rate != null && rate !== ''))]
    },
    savedTaxDetail() {
      // 仅修改日期、原因或备注时，保留原草稿的逐税率明细。
      if (!this.draft || !this.draft.tax_detail) return []
      return ['amount_excl_tax', 'tax_amount', 'amount_incl_tax'].every(key =>
        roundInvoiceAmount(this.form[key], 4) === roundInvoiceAmount(this.draft[key], 4)) ? this.draft.tax_detail : []
    },
    amountValid() {
      const a = Number(this.form.amount_incl_tax || 0)
      return a > 0 && a <= Number(this.preview.red_remaining_amount || 0)
    },
    taxValid() {
      return this.form.amount_excl_tax !== '' && this.form.tax_amount !== '' &&
        Number(this.form.amount_excl_tax) <= Number(this.preview.red_remaining_excl_tax) &&
        Number(this.form.tax_amount) <= Number(this.preview.red_remaining_tax_amount)
    },
    scopeValid() {
      const gross = roundInvoiceAmount(this.form.amount_incl_tax, this.amountScale)
      return gross === sumInvoiceAmounts([this.form.amount_excl_tax, this.form.tax_amount], this.amountScale) &&
        (this.form.red_scope === 'partial' || gross === roundInvoiceAmount(this.preview.red_remaining_amount, this.amountScale))
    }
  },
  created() {
    this.init()
  },
  methods: {
    async init() {
      this.loading = true
      try {
        const originalId = this.pageRoute.params.id
        const draftId = this.pageRoute.query.draft_id
        if (draftId !== undefined && (typeof draftId !== 'string' || !/^[1-9]\d*$/.test(draftId))) {
          throw new Error('红冲草稿编号无效，请从发票列表重新进入')
        }
        if (!draftId && !this.$can('finance.invoice.create')) throw new Error('请从已保存的红冲草稿进入确认')
        // 确认人仅按原蓝票和草稿的关联读取，不能为续办另取号，也不依赖通用发票查看权限。
        const preview = await getFinanceInvoiceRedPreview(originalId, draftId ? { draft_id: draftId } : {})
        this.original = preview.data.data.invoice || {}
        this.preview = preview.data.data || {}
        this.form.invoice_type = this.original.invoice_type || 'vat_special'
        if (draftId) {
          this.restoreDraft(this.preview.draft, draftId)
        } else {
          this.reservation = await reserveForCreatePage('finance_invoice', '/finance/invoices/' + originalId + '/red')
          this.changeScope()
        }
      } catch (e) {
        this.$message.error(e.userMessage || e.message || '红冲页面加载失败')
        if (this.isPageRouteActive) this.back()
      } finally {
        this.loading = false
      }
    },
    restoreDraft(draft, expectedId) {
      if (!draft?.draft_token || draft.status !== 'draft' || String(draft.id) !== String(expectedId) ||
          String(draft.red_invoice_of_id) !== String(this.pageRoute.params.id)) {
        throw new Error('红冲草稿已失效或不属于当前蓝票，请重新核对')
      }
      this.draft = draft
      this.form = {
        red_scope: draft.red_scope,
        red_date: draft.red_date || draft.invoice_date,
        red_reason: draft.red_reason,
        invoice_type: draft.invoice_type,
        invoice_no: draft.invoice_no,
        invoice_code: draft.invoice_code,
        amount_excl_tax: roundInvoiceAmount(draft.amount_excl_tax, this.amountScale),
        tax_amount: roundInvoiceAmount(draft.tax_amount, this.amountScale),
        amount_incl_tax: roundInvoiceAmount(draft.amount_incl_tax, this.amountScale),
        remark: draft.remark || ''
      }
      this.savedForm = { ...this.form }
    },
    money(v) {
      if (this.amountScale === 4) return roundInvoiceAmount(v || 0, 4)
      return displayMoney(v || 0)
    },
    invoiceType(v) {
      return { vat_special: '增值税专用发票', vat_normal: '增值税普通发票', other: '其他' }[v] || v || '—'
    },
    changeScope() {
      if (this.form.red_scope === 'full') {
        this.form.amount_excl_tax = roundInvoiceAmount(this.preview.red_remaining_excl_tax || 0, this.amountScale)
        this.form.tax_amount = roundInvoiceAmount(this.preview.red_remaining_tax_amount || 0, this.amountScale)
        this.form.amount_incl_tax = roundInvoiceAmount(this.preview.red_remaining_amount || 0, this.amountScale)
      } else this.normalizeAmounts()
    },
    editAmount(field, value) {
      this.form[field] = value.trim()
      this.syncGross()
    },
    syncGross() {
      this.form.amount_incl_tax = sumInvoiceAmounts([this.form.amount_excl_tax, this.form.tax_amount], this.amountScale)
    },
    normalizeAmounts() {
      if (!this.editable || this.form.red_scope === 'full') return
      this.form.amount_excl_tax = roundInvoiceAmount(this.form.amount_excl_tax, this.amountScale)
      this.form.tax_amount = roundInvoiceAmount(this.form.tax_amount, this.amountScale)
      this.syncGross()
    },
    validForm() {
      this.normalizeAmounts()
      if (!this.form.red_date || !this.form.red_reason || !this.amountValid || !this.taxValid || !this.scopeValid) {
        this.$message.error('请完成必填信息与金额校验')
        return false
      }
      return true
    },
    payload() {
      const wholeInvoice = this.form.red_scope === 'full' && Number(this.preview.red_total_amount) === 0 &&
        Number(this.preview.red_reserved_amount) === 0
      const taxDetail = wholeInvoice ? this.original.tax_detail : [{
        tax_rate: this.taxRates.length === 1 ? this.taxRates[0] : null,
        amount_excl_tax: this.form.amount_excl_tax,
        tax_amount: this.form.tax_amount
      }]
      return {
        ...this.form,
        currency: this.original.currency,
        invoice_direction: this.original.invoice_direction,
        tax_detail: this.savedTaxDetail.length ? this.savedTaxDetail : taxDetail,
        ...(this.draftId
          ? { draft_id: this.draftId, draft_token: this.draft.draft_token }
          : { reservation_token: this.reservation.reservation_token, creation_session_id: this.reservation.creation_session_id })
      }
    },
    async persistDraft() {
      const existingId = this.draftId
      const response = await createFinanceRedInvoiceDraft(this.original.id, this.payload())
      const draft = response.data.data
      this.restoreDraft(draft, existingId || draft.id)
      if (!existingId) {
        clearCreatePageReservation(this.reservation)
        this.reservation = null
        if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
        await this.$router.replace({ path: this.pageRoute.path, query: { draft_id: String(this.draftId) } })
      }
    },
    async saveDraft() {
      if (!this.editable || !this.validForm()) return
      try {
        this.draftSaving = true
        await this.persistDraft()
        this.$message.success('红冲草稿已保存，原蓝票和已匹配事实未被修改')
      } catch (e) {
        this.$message.error(e.userMessage || e.message || '保存红冲草稿失败')
        if (this.draftId && e.response?.status === 409) await this.init()
      } finally {
        this.draftSaving = false
      }
    },
    async confirmRed() {
      if (!this.canConfirm || this.busy || !this.validForm()) return
      this.submitting = true
      try {
        const dirty = this.draftId && this.canSave && Object.keys(this.savedForm).some(key => this.form[key] !== this.savedForm[key])
        await this.$confirm(
          (dirty ? '将先保存草稿修改。' : '') + '确认以 ' + this.money(this.form.amount_incl_tax) + ' ' + this.original.currency + ' 开具红字发票？该动作会生成不可修改的红冲事实。',
          '确认红冲',
          { type: 'warning' }
        )
        // 仅确认岗不发保存请求。编辑后确认必须使用本次保存得到的凭据，期间被他人修改则由后端拒绝。
        if (dirty) {
          const reviewed = { ...this.form }
          await this.persistDraft()
          if (['amount_excl_tax', 'tax_amount', 'amount_incl_tax'].some(key => roundInvoiceAmount(reviewed[key], 4) !== roundInvoiceAmount(this.form[key], 4))) {
            return this.$message.warning('草稿已保存，金额精度发生变化，请核对后重新确认')
          }
        }
        const response = this.draftId
          ? await confirmFinanceRedInvoiceDraft(this.draftId, this.draft.draft_token)
          : await createFinanceRedInvoice(this.original.id, this.payload())
        if (this.reservation) clearCreatePageReservation(this.reservation)
        this.$message.success('红字发票已确认并完成结算来源净额重算')
        if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
        this.$router.replace(this.$can('finance.invoice.view') ? '/finance/invoices/' + response.data.data.id : '/console')
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || e.message || '确认红冲失败')
        if (this.draftId && e.response?.status === 409) await this.init()
      } finally {
        this.submitting = false
      }
    },
    back() {
      this.$router.push(this.$can('finance.invoice.view') ? '/finance/invoices/' + this.pageRoute.params.id : '/console')
    }
  }
}
</script>

<style scoped>
/* 页面容器与全局字体优化 */
.red-invoice-page {
  min-width: 0;
  min-height: calc(100vh - 58px);
  padding: 16px 20px 76px;
  background: #f5f7fa;
  color: #1f2937;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  -webkit-font-smoothing: antialiased;
  -moz-osx-font-smoothing: grayscale;
  box-sizing: border-box;
}

/* 顶部操作 */
.page-heading {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
}
.page-heading h1 {
  min-width: 0;
  overflow-wrap: anywhere;
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #111827;
  line-height: 28px;
}
.heading-actions {
  display: flex;
  gap: 10px;
}
.heading-actions,
.footer-actions,
.draft-tax-detail {
  min-width: 0;
  flex-wrap: wrap;
}
.heading-actions .el-button + .el-button,
.footer-actions .el-button + .el-button {
  margin-left: 0;
}
.draft-tax-detail {
  display: flex;
  gap: 8px 20px;
  margin-top: 10px;
  font-size: 13px;
  color: #475569;
}
.draft-header {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 16px;
  margin-bottom: 12px;
  overflow-wrap: anywhere;
  font-size: 13px;
  color: #475569;
}

/* 按钮通用 */
.btn-default {
  height: 32px !important;
  line-height: 30px !important;
  padding: 0 16px !important;
  background: #ffffff !important;
  border: 1px solid #d9d9d9 !important;
  border-radius: 4px !important;
  color: #1f2937 !important;
  font-size: 13px !important;
  font-weight: 400 !important;
  transition: all 0.2s ease;
}
.btn-default:hover {
  color: #008b4b !important;
  border-color: #008b4b !important;
}
.btn-red {
  height: 32px !important;
  line-height: 30px !important;
  padding: 0 16px !important;
  background: #ff1f1f !important;
  border-color: #ff1f1f !important;
  border-radius: 4px !important;
  color: #ffffff !important;
  font-size: 13px !important;
  font-weight: 500 !important;
  transition: all 0.2s ease;
}
.btn-red:hover {
  background: #e61010 !important;
  border-color: #e61010 !important;
}

/* 顶部业务提示条 */
.business-alert {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  padding: 8px 14px;
  margin-bottom: 14px;
  display: flex;
  align-items: center;
  gap: 8px;
  color: #374151;
  font-size: 13px;
  line-height: 20px;
}
.alert-info-icon {
  width: 16px;
  height: 16px;
  color: #008b4b;
  flex-shrink: 0;
}

/* 上方左右分栏 */
.top-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr);
  gap: 14px;
}
.panel {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 4px;
  padding: 16px 20px;
  box-sizing: border-box;
}
.panel h2 {
  margin: 0 0 14px 0;
  font-size: 15px;
  font-weight: 700;
  color: #111827;
  line-height: 20px;
}

/* 原蓝票信息 */
.original-panel {
  padding: 16px 20px;
}
.original-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px 20px;
  margin: 0;
  padding: 0;
}
.info-row {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  column-gap: 8px;
  justify-content: space-between;
  align-items: center;
  font-size: 13px;
  line-height: 22px;
}
.info-row dt {
  color: #6b7280;
  font-weight: 400;
  white-space: nowrap;
}
.info-row dd {
  min-width: 0;
  margin: 0;
  color: #1f2937;
  font-weight: 400;
  text-align: right;
  word-break: break-all;
}
.info-row.red-highlight dt {
  color: #ff1f1f;
  font-weight: 600;
}
.info-row.red-highlight dd {
  color: #ff1f1f;
  font-weight: 700;
}

/* 红冲信息表单 */
.red-form ::v-deep .el-form-item {
  margin-bottom: 12px;
}
.red-form ::v-deep .el-form-item__label {
  color: #374151;
  font-size: 13px;
  font-weight: 400;
  line-height: 32px;
  padding-right: 10px;
}
.red-form ::v-deep .el-form-item__label:before {
  color: #ff4d4f;
  margin-right: 3px;
}
.red-form ::v-deep .el-input__inner {
  height: 32px;
  line-height: 32px;
  border: 1px solid #d9d9d9;
  border-radius: 4px;
  font-size: 13px;
  color: #1f2937;
  padding: 0 10px;
}
.red-form ::v-deep .el-input__inner:focus {
  border-color: #008b4b;
}

/* 红色单选钮 */
.red-radio-group ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 0 2px #008b4b;
}

.red-radio-group ::v-deep .el-radio {
  margin-right: 24px;
}
.red-radio-group ::v-deep .el-radio__input.is-checked .el-radio__inner {
  border-color: #ff1f1f;
  background: #ff1f1f;
}
.red-radio-group ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #ff1f1f;
  font-weight: 500;
}

/* 禁用输入框 */
.red-form ::v-deep .el-input.is-disabled .el-input__inner {
  background-color: #f9fafb !important;
  color: #6b7280 !important;
  border-color: #e5e7eb !important;
}

/* 日历图标靠右 */
.red-form ::v-deep .el-date-editor--date {
  width: 100%;
}
.red-form ::v-deep .el-date-editor--date .el-input__prefix {
  left: auto;
  right: 10px;
  color: #9ca3af;
}
.red-form ::v-deep .el-date-editor--date .el-input__inner {
  padding-left: 10px;
  padding-right: 30px;
}

.invoice-source {
  color: #1f2937;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.remark-item {
  margin-top: 10px !important;
}
.remark-item ::v-deep .el-textarea__inner {
  font-family: inherit;
  border-radius: 4px;
  border: 1px solid #d9d9d9;
  padding: 8px 10px;
  font-size: 13px;
  color: #1f2937;
  resize: vertical;
}
.remark-item ::v-deep .el-textarea__inner:focus {
  border-color: #008b4b;
}
.remark-item ::v-deep .el-input__count {
  bottom: 4px;
  right: 10px;
  font-size: 12px;
  color: #9ca3af;
  background: transparent;
}

/* 中部金额卡片 */
.amount-panel {
  margin-top: 14px;
  padding: 16px 20px;
}
.section-title {
  display: flex;
  align-items: center;
  margin-bottom: 12px;
}
.section-title h2 {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #111827;
}
.title-info-icon {
  margin-left: 6px;
  color: #9ca3af;
}

/* 红冲金额表格 */
.tax-wrap {
  border: 1px solid #e5e7eb;
  border-radius: 4px;
  overflow-x: auto;
  background: #ffffff;
}
.red-amount-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  overflow-wrap: anywhere;
  font-size: 13px;
}
.red-amount-table th {
  background: #f8fafc;
  font-weight: 600;
  color: #1f2937;
  height: 36px;
  padding: 0 8px;
  border-bottom: 1px solid #e5e7eb;
  border-right: 1px solid #e5e7eb;
  text-align: center;
}
.red-amount-table th:last-child {
  border-right: none;
}
.red-amount-table td {
  height: 40px;
  padding: 4px 8px;
  border-bottom: 1px solid #e5e7eb;
  border-right: 1px solid #e5e7eb;
}
.red-amount-table td:last-child {
  border-right: none;
}
.red-amount-table tfoot th {
  background: #fafbfc;
  font-weight: 700;
  height: 38px;
  color: #111827;
}
.col-center {
  text-align: center;
}
.cell-bold {
  font-weight: 700;
  color: #111827;
}
.required-star {
  color: #ff1f1f;
  margin-left: 2px;
}
.table-cell-input {
  width: 100%;
  min-width: 0;
  max-width: 150px;
  display: inline-block;
}
.table-cell-input ::v-deep .el-input__inner {
  height: 28px;
  line-height: 28px;
  text-align: center;
  padding: 0 6px;
}

/* 提示与校验并列 */
.amount-bottom {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 14px;
  margin-top: 14px;
}
.warning-box {
  background: #fffbe6;
  border: 1px solid #ffe58f;
  border-radius: 4px;
  padding: 10px 14px;
  display: flex;
  align-items: flex-start;
  gap: 8px;
  color: #d97706;
  font-size: 12px;
  line-height: 18px;
}
.warning-icon {
  width: 16px;
  height: 16px;
  color: #f59e0b;
  flex-shrink: 0;
  margin-top: 1px;
}
.check-box {
  background: #f6ffed;
  border: 1px solid #b7eb8f;
  border-radius: 4px;
  padding: 8px 14px;
}
.check-box h3 {
  margin: 0 0 6px 0;
  font-size: 13px;
  font-weight: 700;
  color: #15803d;
}
.check-box p {
  margin: 0;
  padding: 3px 0;
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  line-height: 16px;
}
.check-box .pass {
  color: #166534;
}
.check-box .fail {
  color: #dc2626;
}
.chk-svg {
  flex-shrink: 0;
}

/* 下方栅格 */
.bottom-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(0, 0.95fr);
  gap: 14px;
  margin-top: 14px;
}

/* 关联匹配处理 */
.handling-rule {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 20px;
  color: #475569;
}

.handling-panel h3 {
  font-size: 13px;
  font-weight: 700;
  color: #111827;
  margin: 12px 0 6px 0;
}
.state-table {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  border: 1px solid #e5e7eb;
  border-radius: 4px;
  background: #ffffff;
}
.state-col {
  min-width: 0;
  overflow-wrap: anywhere;
  padding: 8px 10px;
  border-right: 1px solid #e5e7eb;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.state-col:last-child {
  border-right: none;
}
.state-col span {
  font-size: 11px;
  color: #6b7280;
  line-height: 16px;
}
.state-col b {
  font-size: 12px;
  color: #1f2937;
  font-weight: 500;
  line-height: 18px;
}

/* 操作日志表格 */
.log-table ::v-deep th {
  background: #f8fafc;
  color: #1f2937;
  font-size: 13px;
  font-weight: 600;
}
.log-table ::v-deep td {
  font-size: 12px;
  color: #374151;
}

/* 底部操作栏 */
.footer-actions {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 10px;
  margin-top: 20px;
  padding: 12px 0;
}

/* 响应式 */
@media (max-width: 1200px) {
  .top-grid,
  .amount-bottom,
  .bottom-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .red-amount-table th,
  .red-amount-table td {
    padding: 4px;
    font-size: 12px;
  }
}
@media (max-width: 780px) {
  .original-grid,
  .state-table {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
