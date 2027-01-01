<template>
  <section v-loading="loading" class="invoice-detail-page">
    <header class="page-head">
      <div class="head-left">
        <div class="title-row">
          <h1 class="page-title">{{ invoice.invoice_direction === 'sales' ? '销项发票详情' : '进项发票详情' }}</h1>
          <span class="doc-pill">{{ invoice.document_no || '—' }}</span>
          <el-tag size="small" :type="invoice.status === 'confirmed' ? 'success' : 'info'">{{ statusText(invoice.status) }}</el-tag>
          <el-tag v-if="!invoice.red_invoice_of_id" size="small" :type="matchTagType">{{ matchText }}</el-tag>
        </div>
        <p class="page-desc">
          {{ invoice.party_name_snapshot || '—' }} · {{ invoiceType(invoice.invoice_type) }} · 开票日期 {{ invoice.invoice_date || '—' }}
        </p>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-back" @click="$router.push({ path: '/finance/invoices', query: { tab: invoice.invoice_direction === 'sales' ? 'sales' : 'purchase' } })">返回发票列表</el-button>
        <el-button size="small" icon="el-icon-printer" @click="printPage">打印</el-button>
        <el-button
          v-if="ordinaryDraft && !isSales && $can('finance.invoice.edit_draft')"
          size="small"
          icon="el-icon-edit"
          @click="$router.push(`/finance/invoices/${invoice.id}/edit`)"
        >编辑草稿</el-button>
        <el-button
          v-if="ordinaryDraft && $can('finance.invoice.match')"
          size="small"
          type="success"
          class="green-button"
          icon="el-icon-connection"
          @click="$router.push(`/finance/invoices/${invoice.id}/match`)"
        >发票匹配</el-button>
        <el-button
          v-if="canConfirm"
          size="small"
          type="success"
          class="green-button"
          icon="el-icon-circle-check"
          :loading="confirming"
          @click="confirmInvoice"
        >确认发票</el-button>
        <el-button
          v-if="redDraft && $can(['finance.invoice.create', 'finance.invoice.confirm'])"
          size="small"
          class="red-outline"
          icon="el-icon-refresh-left"
          @click="$router.push({ path: `/finance/invoices/${invoice.red_invoice_of_id}/red`, query: { draft_id: invoice.id } })"
        >继续红冲</el-button>
        <el-button
          v-if="invoice.status === 'confirmed' && !invoice.red_invoice_of_id && Number(invoice.red_remaining_amount) > 0 && $can('finance.invoice.create')"
          size="small"
          class="red-outline"
          icon="el-icon-refresh-left"
          @click="$router.push(`/finance/invoices/${invoice.id}/red`)"
        >红冲发票</el-button>
      </div>
    </header>

    <el-alert v-if="confirmError" key="confirm-error" class="invoice-alert" :title="confirmError" type="error" show-icon @close="confirmError = ''" />
    <el-alert v-if="missingInvoiceScan" key="missing-scan" class="invoice-alert" type="warning" show-icon :closable="false">
      <template slot="title">
        该采购进项发票尚未上传发票扫描件，无法确认匹配
        <el-button v-if="invoice.red_invoice_of_id == null && $can('finance.invoice.edit_draft')" size="mini" type="text" icon="el-icon-upload2"
          @click="$router.push(`/finance/invoices/${invoice.id}/edit`)">去上传扫描件</el-button>
      </template>
    </el-alert>

    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span v-if="invoice.red_invoice_of_id">
        {{ redDraft ? '红冲草稿须通过红冲页面处理，确认后才冲减原蓝票对应的结算金额。' : '红字发票保留原蓝票及匹配历史，按红冲金额冲减来源的开票覆盖金额。' }}
      </span>
      <span v-else-if="isSales">销项发票按销售订单匹配，确认红冲后将冲减订单净开票额。</span>
      <span v-else-if="invoice.status === 'confirmed'">
        该进项发票已确认匹配，可用于进项税额抵扣勾选与应付结算核销；如需冲减请发起红冲发票。
      </span>
      <span v-else>
        当前发票处于「{{ statusText(invoice.status) }}」状态，支持修改草稿、关联采购结算单匹配或撤销生效中的匹配记录。
      </span>
    </div>

    <section class="top-grid">
      <article class="panel invoice-info">
        <div class="panel-title">
          <h2>发票基础信息</h2>
          <span>完整记录票面要素与往来主体快照</span>
        </div>
        <div class="info-grid">
          <div class="kv-item">
            <span class="kv-label">发票记录号</span>
            <strong class="kv-val mono">{{ invoice.document_no || '—' }}</strong>
          </div>
          <div class="kv-item">
            <span class="kv-label">发票号码</span>
            <strong class="kv-val mono">{{ invoice.invoice_no || '—' }}</strong>
          </div>
          <div class="kv-item">
            <span class="kv-label">发票代码</span>
            <span class="kv-val mono">{{ invoice.invoice_code || '—' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">发票类型</span>
            <span class="kv-val">{{ invoiceType(invoice.invoice_type) }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ invoice.invoice_direction === 'sales' ? '客户名称' : '供应商名称' }}</span>
            <strong class="kv-val">{{ invoice.party_name_snapshot || '—' }}</strong>
          </div>
          <div class="kv-item">
            <span class="kv-label">发票状态</span>
            <span class="kv-val green-text">{{ statusText(invoice.status) }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">开票日期</span>
            <span class="kv-val">{{ invoice.invoice_date || '—' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ invoice.invoice_direction === 'sales' ? '登记日期' : '收票日期' }}</span>
            <span class="kv-val">{{ invoice.received_date || invoice.invoice_date || '—' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">结算币种</span>
            <span class="kv-val">{{ invoice.currency || '—' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">票面税率</span>
            <span class="kv-val">{{ taxRates || '未记录' }}</span>
          </div>
          <div class="kv-item full">
            <span class="kv-label">发票备注</span>
            <span class="kv-val">{{ invoice.remark || '—' }}</span>
          </div>
        </div>
      </article>

      <div class="side-panels">
        <article class="panel compact-panel tax-panel">
          <div class="panel-title compact">
            <h2>金额与税额</h2>
            <span class="currency-pill">{{ invoice.currency || '—' }}</span>
          </div>
          <div class="amount-row">
            <span>金额（不含税）</span>
            <b>{{ invoice.currency }} {{ money(invoice.amount_excl_tax) }}</b>
          </div>
          <div class="amount-row">
            <span>税额</span>
            <b>{{ invoice.currency }} {{ money(invoice.tax_amount) }}</b>
          </div>
          <div class="amount-row total">
            <span>价税合计</span>
            <b class="total-num">{{ invoice.currency }} {{ money(invoice.amount_incl_tax) }}</b>
          </div>
          <el-table v-if="taxRows.length > 1" :data="taxRows" size="small" border class="detail-table" aria-label="票面税额明细">
            <el-table-column label="税率" width="70"><template slot-scope="{row}">{{ row.tax_rate == null ? '—' : row.tax_rate + '%' }}</template></el-table-column>
            <el-table-column label="未税金额" align="right"><template slot-scope="{row}">{{ money(row.amount_excl_tax) }}</template></el-table-column>
            <el-table-column label="税额" align="right"><template slot-scope="{row}">{{ money(row.tax_amount) }}</template></el-table-column>
            <el-table-column label="含税金额" align="right"><template slot-scope="{row}">{{ money(row.amount_incl_tax ?? sumInvoiceAmounts([row.amount_excl_tax, row.tax_amount], 4)) }}</template></el-table-column>
          </el-table>
        </article>

        <article v-if="!invoice.red_invoice_of_id" class="panel compact-panel match-panel">
          <div class="panel-title compact">
            <h2>匹配进度</h2>
            <el-tag size="mini" :type="matchTagType">{{ matchText }}</el-tag>
          </div>
          <div class="amount-row">
            <span>已匹配金额（价税合计）</span>
            <b class="green">{{ invoice.currency }} {{ money(invoice.matched_amount) }}</b>
          </div>
          <div class="amount-row">
            <span>未匹配金额（价税合计）</span>
            <b :class="Number(invoice.unmatched_amount || 0) > 0 ? 'red' : 'muted'">{{ invoice.currency }} {{ money(invoice.unmatched_amount) }}</b>
          </div>
          <div class="amount-row">
            <span>可用匹配余额</span>
            <b>{{ invoice.currency }} {{ money(invoice.unmatched_amount) }}</b>
          </div>
        </article>
      </div>
    </section>

    <section class="panel match-table-panel">
      <div class="panel-head-bar">
        <div class="panel-title">
          <h2>本票匹配明细</h2>
          <span>匹配历史完整保留，草稿状态才允许撤销有效匹配。</span>
        </div>
        <div class="match-summary-pills">
          <span class="summary-chip">本页来源金额：<b>{{ invoice.currency }} {{ money(matchSourceTotal) }}</b></span>
          <span class="summary-chip active">本页匹配合计：<b>{{ invoice.currency }} {{ money(matchAllocatedTotal) }}</b></span>
        </div>
      </div>

      <el-table :data="matchRows" border stripe fit size="small" class="detail-table" empty-text="暂无匹配记录">
        <el-table-column prop="source_document_no" label="匹配来源 / 业务日期" min-width="118">
          <template slot-scope="{ row }">
            <div>{{ row.source_business_type_label }}</div>
            <div class="mono-strong">{{ row.source_document_no || '—' }}</div>
            <span>{{ row.business_date || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="!isSales" label="收货单号 / 采购订单号" min-width="103">
          <template slot-scope="{ row }">
            <div class="dual-doc">
              <span>{{ row.receipt_no || '—' }}</span>
              <small>{{ row.purchase_order_no || '—' }}</small>
            </div>
          </template>
        </el-table-column>
        <el-table-column :label="'来源金额 (' + invoice.currency + ')'" min-width="64" align="right">
          <template slot-scope="{ row }">{{ money(row.source_amount_snapshot) }}</template>
        </el-table-column>
        <el-table-column :label="'本次匹配金额 (' + invoice.currency + ')'" min-width="72" align="right">
          <template slot-scope="{ row }">
            <b class="green">{{ money(row.allocated_amount) }}</b>
          </template>
        </el-table-column>
        <el-table-column label="状态 / 匹配时间" min-width="94" align="center">
          <template slot-scope="{ row }">
            <el-tag size="mini" :type="allocationTone(row.status)">{{ allocationText(row.status) }}</el-tag>
            <div>{{ row.created_at }}</div>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="76" align="center">
          <template slot-scope="{ row }">
            <el-button v-if="canReverse(row)" type="text" class="danger-link" @click="openReverse(row)">撤销匹配</el-button>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager-bar">
        <el-pagination
          background
          layout="total, prev, pager, next, sizes, jumper"
          :current-page="matchPage"
          :page-size="matchPerPage"
          :page-sizes="[10, 20, 50]"
          :total="matchTotal"
          @current-change="changeMatchPage"
          @size-change="changeMatchSize"
        />
      </div>
    </section>

    <section class="bottom-grid">
      <article class="panel attachments-panel">
        <div class="panel-title">
          <h2>发票附件</h2>
          <span>共 {{ attachments.length }} 份电子票据/扫描件</span>
        </div>
        <div v-if="attachments.length" class="attachment-list">
          <div v-for="file in attachments" :key="file.id" class="attachment-row">
            <button type="button" class="attachment-thumb" :disabled="!canPreview(file.mime_type)" :aria-label="'预览 ' + file.original_name" @click="preview(file)">
              <img v-if="file.thumbnailUrl" :src="file.thumbnailUrl" :alt="file.original_name" @error="thumbnailFailed(file)">
              <i v-else class="el-icon-document" />
            </button>
            <div class="attachment-meta">
              <div class="meta-line">
                <span>文件名称</span>
                <b :title="file.original_name">{{ file.original_name }}</b>
              </div>
              <div class="meta-line">
                <span>文件大小</span>
                <b>{{ fileSize(file.file_size) }}</b>
              </div>
              <div class="meta-line">
                <span>上传时间</span>
                <b>{{ file.uploaded_at || '—' }}</b>
              </div>
              <span v-if="!canPreview(file.mime_type)" class="preview-hint">该格式不支持在线预览</span>
              <template v-else>
                <span v-if="file.thumbnailError" class="preview-hint">{{ file.thumbnailError }}</span>
                <el-button type="text" class="action-link" icon="el-icon-view" @click="preview(file)">在线预览</el-button>
              </template>
            </div>
          </div>
        </div>
        <el-empty v-else :image-size="56" description="暂无发票附件" />
      </article>

      <article class="panel log-panel">
        <div class="panel-title">
          <h2>操作日志</h2>
          <span>按发生时间倒序记录</span>
        </div>
        <el-table :data="logRows" border stripe fit size="small" class="log-table" empty-text="暂无操作日志">
          <el-table-column prop="created_at" label="操作时间" min-width="104" />
          <el-table-column prop="operator_name" label="操作人" min-width="72" />
          <el-table-column label="动作" min-width="98">
            <template slot-scope="{ row }">
              <span class="action-badge">{{ actionText(row.action) }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="content" label="操作说明" min-width="142" />
        </el-table>
        <div class="pager-bar">
          <el-pagination
            background
            small
            layout="total, prev, pager, next"
            :current-page="logPage"
            :page-size="logPerPage"
            :total="logTotal"
            @current-change="p => { logPage = p; load() }"
          />
        </div>
      </article>
    </section>

    <file-preview-dialog ref="filePreview" />
    <el-dialog title="撤销发票匹配" :visible.sync="reverseVisible" width="480px" :close-on-click-modal="false">
      <p class="dialog-tip">撤销会生成反向匹配事实并恢复来源可开票余额，原记录不会被删除。</p>
      <el-form label-width="84px">
        <el-form-item label="匹配来源">
          <span class="mono-strong">{{ reverseRow && reverseRow.source_document_no }}</span>
        </el-form-item>
        <el-form-item label="撤销原因" required>
          <el-input v-model.trim="reverseReason" type="textarea" :rows="3" maxlength="255" show-word-limit placeholder="请填写撤销原因" />
        </el-form-item>
      </el-form>
      <span slot="footer">
        <el-button size="small" @click="reverseVisible = false">取消</el-button>
        <el-button size="small" type="danger" :loading="reversing" @click="reverse">确认撤销</el-button>
      </span>
    </el-dialog>
  </section>
</template>

<script>
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { sumInvoiceAmounts } from '../../../utils/financeInvoiceAmount'
import { confirmFinanceInvoice, getFinanceInvoiceDetail, previewFinanceAttachment, reverseFinanceInvoiceMatch } from '../../../api/erp/finance'

export default {
  name: 'FinanceInvoiceDetail',
  components: { FilePreviewDialog },
  data: () => ({
    loading: false,
    confirming: false,
    confirmError: '',
    invoice: {},
    attachments: [],
    matchRows: [],
    matchPage: 1,
    matchPerPage: 10,
    matchTotal: 0,
    logRows: [],
    logPage: 1,
    logPerPage: 10,
    logTotal: 0,
    reverseVisible: false,
    reverseRow: null,
    reverseReason: '',
    reversing: false
  }),
  computed: {
    isSales() {
      return this.invoice.invoice_direction === 'sales'
    },
    missingInvoiceScan() {
      // 详情接口仅返回生效中的附件，投影不包含 status。
      return this.invoice.invoice_direction === 'purchase' && this.invoice.status === 'draft' &&
        !this.attachments.some(file => file.attachment_type === 'invoice_scan')
    },
    redDraft() {
      return this.invoice.status === 'draft' && this.invoice.red_invoice_of_id != null
    },
    ordinaryDraft() {
      return this.invoice.status === 'draft' && !this.redDraft
    },
    canConfirm() {
      // 已足额匹配的草稿可直接交给确认岗，无需授予其匹配写权限。
      return this.ordinaryDraft && this.$can('finance.invoice.confirm') && Number(this.invoice.amount_incl_tax) > 0 &&
        Number(this.invoice.amount_incl_tax) === Number(this.invoice.matched_amount)
    },
    taxRows() {
      return this.invoice.tax_detail || []
    },
    taxRates() {
      return [...new Set(this.taxRows.filter(row => row.tax_rate != null && row.tax_rate !== '').map(row => row.tax_rate + '%'))].join(' / ')
    },
    matchText() {
      const amount = Number(this.invoice.amount_incl_tax || 0)
      const matched = Number(this.invoice.matched_amount || 0)
      return matched <= 0 ? '未匹配' : matched >= amount ? '已匹配' : '部分匹配'
    },
    matchTagType() {
      const amount = Number(this.invoice.amount_incl_tax || 0)
      const matched = Number(this.invoice.matched_amount || 0)
      return matched <= 0 ? 'info' : matched >= amount ? 'success' : 'warning'
    },
    matchSourceTotal() {
      return this.matchRows.reduce((sum, row) => sum + Number(row.source_amount_snapshot || 0), 0)
    },
    matchAllocatedTotal() {
      return this.matchRows.reduce((sum, row) => sum + Number(row.allocated_amount || 0), 0)
    }
  },
  created() {
    this.load()
  },
  beforeDestroy() {
    this.clearThumbnails()
  },
  methods: {
    sumInvoiceAmounts,
    async load() {
      this.confirmError = ''
      this.loading = true
      try {
        const r = await getFinanceInvoiceDetail(this.$route.params.id, {
          match_page: this.matchPage,
          match_per_page: this.matchPerPage,
          log_page: this.logPage,
          log_per_page: this.logPerPage
        })
        const d = r.data.data || {}
        this.invoice = d.invoice || {}
        this.matchRows = d.match_history?.data || []
        this.matchTotal = Number(d.match_history?.total || 0)
        this.logRows = d.operation_logs?.data || []
        this.logTotal = Number(d.operation_logs?.total || 0)
        this.clearThumbnails()
        this.attachments = (d.attachments || []).map(x => ({ ...x, thumbnailUrl: '', thumbnailError: '' }))
        this.loadThumbnails()
      } catch (e) {
        this.$message.error(e.userMessage || '发票详情加载失败')
      } finally {
        this.loading = false
      }
    },
    canPreview(mime) {
      return String(mime || '').startsWith('image/') || mime === 'application/pdf'
    },
    previewError(error) {
      // 预览使用 blob 响应，通用拦截器无法从错误体读取 message。
      const status = error.response?.status
      return ({
        401: '登录已过期，请重新登录',
        403: '没有预览此发票附件的权限',
        404: '附件或所属发票已不存在',
        422: '该格式不支持在线预览'
      })[status] || '附件预览失败，请稍后重试'
    },
    clearThumbnails() {
      this.attachments.forEach(file => {
        if (file.thumbnailUrl) URL.revokeObjectURL(file.thumbnailUrl)
      })
    },
    thumbnailFailed(file) {
      if (file.thumbnailUrl) URL.revokeObjectURL(file.thumbnailUrl)
      file.thumbnailUrl = ''
      file.thumbnailError = '缩略图加载失败，请核对图片格式'
    },
    async loadThumbnails() {
      for (const file of this.attachments.filter(x => String(x.mime_type || '').startsWith('image/'))) {
        if (this._isDestroyed || !this.attachments.includes(file)) return
        try {
          const r = await previewFinanceAttachment(file.id)
          if (this._isDestroyed || !this.attachments.includes(file)) return
          if (r.data.size && r.data.type.startsWith('image/')) file.thumbnailUrl = URL.createObjectURL(r.data)
          else this.thumbnailFailed(file)
        } catch (e) {
          file.thumbnailError = this.previewError(e)
        }
      }
    },
    money(v) {
      return displayMoney(v || 0)
    },
    fileSize(v) {
      const n = Number(v || 0)
      return n < 1024 ? `${n} B` : n < 1048576 ? `${(n / 1024).toFixed(1)} KB` : `${(n / 1048576).toFixed(2)} MB`
    },
    statusText(v) {
      if (this.redDraft) return '红冲草稿'
      return ({ draft: '草稿', confirmed: '已确认', pending_red: '待红冲', red: '已红冲', voided: '已作废' })[v] || v || '—'
    },
    invoiceType(v) {
      return ({ vat_special: '增值税专用发票', vat_normal: '增值税普通发票', other: '其他' })[v] || v || '—'
    },
    allocationText(v) {
      return ({ active: '生效中', reversed: '已撤销', reversal: '反向事实' })[v] || v || '—'
    },
    allocationTone(v) {
      return ({ active: 'success', reversed: 'info', reversal: 'warning' })[v] || 'info'
    },
    actionText(v) {
      return ({ create: '登记发票', update_draft: '修改草稿', match: '保存匹配', clear_match: '清空匹配', reverse_match: '撤销匹配', confirm: '确认发票', create_red_invoice: '直接红冲', create_red_draft: '保存红冲草稿', update_red_draft: '修改红冲草稿', confirm_red_invoice: '确认红冲', red_invoice_issued: '关联红字发票', issue_sales_invoice: '登记销项发票' })[v] || v || '—'
    },
    changeMatchPage(p) {
      this.matchPage = p
      this.load()
    },
    changeMatchSize(s) {
      this.matchPerPage = s
      this.matchPage = 1
      this.load()
    },
    async confirmInvoice() {
      if (!this.canConfirm || this.confirming || this.loading) return
      this.confirmError = ''
      this.confirming = true
      try {
        await this.$confirm(`确认发票 ${this.invoice.document_no}，价税合计 ${this.money(this.invoice.amount_incl_tax)} ${this.invoice.currency}？`, '确认发票', { type: 'warning' })
        await confirmFinanceInvoice(this.invoice.id)
        this.$message.success('发票已确认')
        await this.load()
      } catch (e) {
        if (e === 'cancel' || e === 'close') return
        this.confirmError = e.userMessage || '发票确认失败'
        this.$message.error({ message: this.confirmError, showClose: true, duration: 6000 })
      } finally {
        this.confirming = false
      }
    },
    canReverse(row) {
      return this.invoice.status === 'draft' && row.status === 'active' && this.$can('finance.invoice.reverse_match')
    },
    openReverse(row) {
      this.reverseRow = row
      this.reverseReason = ''
      this.reverseVisible = true
    },
    async reverse() {
      if (!this.reverseReason) {
        this.$message.warning('请填写撤销原因')
        return
      }
      this.reversing = true
      try {
        await reverseFinanceInvoiceMatch(this.reverseRow.id, this.reverseReason)
        this.$message.success('已生成撤销匹配事实')
        this.reverseVisible = false
        await this.load()
      } catch (e) {
        this.$message.error(e.userMessage || '撤销匹配失败')
      } finally {
        this.reversing = false
      }
    },
    preview(file) {
      if (!this.canPreview(file.mime_type)) return this.$message.warning('该格式不支持在线预览')
      this.$refs.filePreview.open({
        file,
        canDownload: () => this.$can('finance.invoice.view'),
        loadBlob: async () => {
          const { data } = await previewFinanceAttachment(file.id).catch(error => {
            throw Object.assign(error, { userMessage: this.previewError(error) })
          })
          // 发票只接受非空的图片或 PDF，不能仅凭附件名放宽接口响应的类型限制。
          if (!data?.size || !this.canPreview(data.type)) {
            throw Object.assign(new Error(), { userMessage: '附件为空或格式不支持在线预览' })
          }
          return data
        }
      })
    },
    printPage() {
      window.print()
    }
  }
}
</script>

<style scoped>
.invoice-detail-page {
  min-width: 0;
  min-height: calc(100vh - 58px);
  padding: 16px;
  background: #f4f6f8;
  color: #17233b;
  box-sizing: border-box;
}

.invoice-alert {
  margin-bottom: 12px;
}
.invoice-alert .el-button {
  padding: 0;
  color: #008b4b;
}

.page-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 14px 18px;
  margin-bottom: 12px;
  background: #fff;
  border: 1px solid #e4e7ed;
  border-radius: 6px;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #17233b;
}

.doc-pill {
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 600;
  color: #008b4b;
  background: #eaf7f0;
  border: 1px solid #ccebd9;
  border-radius: 4px;
}

.page-desc {
  margin: 4px 0 0;
  font-size: 12px;
  color: #728096;
}

.head-left,
.head-actions,
.panel {
  min-width: 0;
}

.head-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.head-actions .el-button + .el-button {
  margin-left: 0;
}

.green-button {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #fff !important;
}

.green-button:hover,
.green-button:focus {
  background: #00743f !important;
  border-color: #00743f !important;
  color: #fff !important;
}

.red-outline {
  color: #e44d4d !important;
  border-color: #efb2b2 !important;
  background: #fff !important;
}

.erp-page-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px;
  margin-bottom: 12px;
  font-size: 12px;
  line-height: 1.5;
  color: #4a5a70;
  background: #f0f9f4;
  border: 1px solid #ccebd9;
  border-radius: 6px;
}

.erp-page-tip i {
  font-size: 14px;
  color: #008b4b;
}

.top-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.55fr) minmax(340px, 0.85fr);
  gap: 12px;
}

.panel {
  border: 1px solid #e4e7ed;
  border-radius: 6px;
  background: #fff;
  box-sizing: border-box;
}

.panel-title {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.panel-title.compact {
  margin-bottom: 8px;
}

.panel-title h2 {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #18243a;
}

.panel-title span {
  font-size: 12px;
  color: #8490a2;
}

.currency-pill {
  padding: 1px 7px;
  font-size: 11px !important;
  font-weight: 600;
  color: #5b687c !important;
  background: #f1f5f9;
  border-radius: 4px;
}

.invoice-info {
  padding: 16px 18px;
}

.info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 24px;
}

.kv-item {
  display: flex;
  align-items: baseline;
  gap: 8px;
  padding: 6px 10px;
  background: #f8fafc;
  border: 1px solid #eef2f6;
  border-radius: 4px;
}

.kv-item.full {
  grid-column: 1 / -1;
}

.kv-label {
  flex: 0 0 84px;
  font-size: 12px;
  color: #728096;
}

.kv-val {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  color: #1e2b3c;
  word-break: break-all;
}

.mono {
  font-family: Consolas, Monaco, monospace;
}

.mono-strong {
  font-weight: 600;
  color: #17233b;
}

.green-text,
.green {
  color: #008b4b !important;
}

.red {
  color: #e44d4d !important;
}

.muted {
  color: #98a2b3;
}

.side-panels {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.compact-panel {
  flex: 1;
  padding: 14px 16px;
}

.amount-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 5px 0;
  font-size: 13px;
  color: #64748b;
}

.amount-row b {
  font-size: 14px;
  color: #17233b;
  font-variant-numeric: tabular-nums;
}

.amount-row.total {
  margin-top: 6px;
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
}

.amount-row.total .total-num {
  font-size: 18px;
  color: #008b4b;
}

.match-table-panel {
  margin-top: 12px;
  padding: 14px 16px;
}

.panel-head-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.panel-head-bar .panel-title {
  margin-bottom: 0;
}

.match-summary-pills {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.summary-chip {
  padding: 4px 10px;
  font-size: 12px;
  color: #4a5a70;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
}

.summary-chip.active {
  color: #008b4b;
  background: #f0f9f4;
  border-color: #ccebd9;
}

.detail-table {
  width: 100%;
}

.detail-table ::v-deep .cell {
  padding: 0 4px;
  overflow-wrap: anywhere;
}

.dual-doc {
  display: flex;
  flex-direction: column;
  line-height: 1.35;
}

.dual-doc small {
  font-size: 11px;
  color: #8490a2;
}

.danger-link {
  padding: 0;
  color: #e44d4d !important;
}

.action-link {
  padding: 0;
  color: #008b4b !important;
  font-weight: 500;
}

.pager-bar {
  display: flex;
  justify-content: flex-end;
  padding-top: 12px;
}

.pager-bar .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  min-width: 0;
  row-gap: 6px;
}

.bottom-grid {
  display: grid;
  grid-template-columns: minmax(300px, 1fr) minmax(0, 2fr);
  gap: 12px;
  margin-top: 12px;
}

.attachments-panel,
.log-panel {
  padding: 14px 16px;
}

.attachment-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.attachment-row {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 10px;
  background: #f8fafc;
  border: 1px solid #e9eef5;
  border-radius: 6px;
}

.attachment-thumb {
  width: 88px;
  height: 88px;
  padding: 0;
  flex: 0 0 88px;
  border: 1px solid #dae3ec;
  border-radius: 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  background: #fff;
  cursor: pointer;
}

.attachment-thumb:disabled {
  cursor: default;
}

.preview-hint {
  font-size: 12px;
  line-height: 1.5;
  color: #92400e;
  overflow-wrap: anywhere;
}

.attachment-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.attachment-thumb i {
  font-size: 28px;
  color: #008b4b;
}

.attachment-meta {
  min-width: 0;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.meta-line {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
}

.meta-line span {
  flex: 0 0 54px;
  color: #7c8799;
}

.meta-line b {
  min-width: 0;
  flex: 1;
  color: #1d2a3f;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.action-badge {
  display: inline-block;
  padding: 1px 7px;
  font-size: 12px;
  color: #008b4b;
  background: #eaf7f0;
  border-radius: 4px;
}

.dialog-tip {
  margin: 0 0 14px;
  padding: 10px 12px;
  font-size: 12px;
  line-height: 1.5;
  color: #8a5a00;
  background: #fff8e7;
  border: 1px solid #f7d88c;
  border-radius: 4px;
}

@media (max-width: 1180px) {
  .detail-table ::v-deep .cell {
    font-size: 12px;
    line-height: 1.5;
    padding: 0 2px;
  }
  .top-grid,
  .bottom-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .side-panels {
    flex-direction: row;
  }
}

@media (max-width: 760px) {
  .page-head {
    flex-direction: column;
    align-items: flex-start;
  }
  .side-panels {
    flex-direction: column;
  }
  .info-grid {
    grid-template-columns: 1fr;
  }
}
</style>
