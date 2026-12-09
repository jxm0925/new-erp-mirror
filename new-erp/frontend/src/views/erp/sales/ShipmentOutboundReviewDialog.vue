<template>
  <el-dialog title="出库申请审核" :visible="visible" append-to-body width="min(1000px, calc(100vw - 32px))" top="5vh" custom-class="sales-shipment-dialog" :close-on-click-modal="false" :close-on-press-escape="!busy" :show-close="!busy" @close="close">
    <div v-loading="loading" class="outbound-review">
      <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
      <template v-if="detail">
        <el-button size="small" icon="el-icon-back" :disabled="busy" @click="back">返回申请列表</el-button>
        <el-descriptions :column="2" size="small" border>
          <el-descriptions-item label="发货单号">{{ detail.shipment_no }}</el-descriptions-item>
          <el-descriptions-item label="申请类型">{{ kindText(detail.kind) }}</el-descriptions-item>
          <el-descriptions-item label="包裹">{{ detail.package_no || '—' }}</el-descriptions-item>
          <el-descriptions-item label="工序">{{ detail.operation_name || '—' }}</el-descriptions-item>
          <el-descriptions-item label="申请人">{{ detail.applicant_name }}</el-descriptions-item>
          <el-descriptions-item label="申请时间">{{ detail.created_at }}</el-descriptions-item>
          <el-descriptions-item label="状态">{{ statusText(detail) }}</el-descriptions-item>
          <el-descriptions-item label="审核人">{{ detail.reviewer_name || '—' }}</el-descriptions-item>
          <el-descriptions-item label="审核 / 撤回备注">{{ detail.review_reason || '—' }}</el-descriptions-item>
        </el-descriptions>
        <el-table :data="detail.lines || []" size="small" border>
          <el-table-column prop="name" label="物料" min-width="160" />
          <el-table-column prop="quantity" label="数量" min-width="95" align="right" />
          <el-table-column prop="unit_name" label="单位" width="70" />
          <el-table-column label="来源" min-width="180"><template slot-scope="{ row }">{{ [row.warehouse_name, row.location_name, row.batch_no].filter(Boolean).join(' / ') || '—' }}</template></el-table-column>
          <el-table-column label="序列号 / 实物编号" min-width="165"><template slot-scope="{ row }">{{ (row.serial_nos || []).concat(row.physical_nos || []).join('、') || '—' }}</template></el-table-column>
          <el-table-column prop="preparation_note" label="备注" min-width="160" />
        </el-table>
        <el-alert v-if="pending" :title="'上次' + (pending.payload.decision === 'approve' ? '通过' : '驳回') + '操作结果待确认，请重试原审核。'" type="warning" :closable="false" />
        <el-input v-if="rejecting && !pending" v-model.trim="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="请填写驳回原因" :disabled="busy" />
      </template>
      <template v-else>
        <form class="outbound-review-filter" @submit.prevent="search">
          <el-select v-model="status" size="small" @change="search"><el-option label="待审核" value="pending" /><el-option label="全部" value="all" /></el-select>
          <el-input v-model.trim="keyword" size="small" clearable maxlength="100" placeholder="发货单号 / 包裹 / 工序 / 申请人" />
          <el-button type="success" size="small" native-type="submit" icon="el-icon-search">查询</el-button>
        </form>
        <el-table :data="rows" size="small" border>
          <el-table-column prop="shipment_no" label="发货单号" min-width="175" />
          <el-table-column label="申请类型" min-width="110"><template slot-scope="{ row }">{{ kindText(row.kind) }}</template></el-table-column>
          <el-table-column prop="package_no" label="包裹" min-width="160" />
          <el-table-column prop="operation_name" label="工序" min-width="100" />
          <el-table-column prop="applicant_name" label="申请人" min-width="90" />
          <el-table-column label="状态" min-width="100"><template slot-scope="{ row }">{{ statusText(row) }}</template></el-table-column>
          <el-table-column label="操作" width="90"><template slot-scope="{ row }"><el-button type="text" icon="el-icon-view" :disabled="loading" @click="openDetail(row.id)">查看</el-button></template></el-table-column>
        </el-table>
        <el-pagination background :current-page="page" :page-size="10" :total="total" layout="total, prev, pager, next" @current-change="turnPage" />
      </template>
    </div>
    <span slot="footer">
      <el-button size="small" :disabled="busy" @click="close">关闭</el-button>
      <el-button v-if="pending" type="success" size="small" :loading="busy" :disabled="loading" @click="submit(pending.payload.decision)">重试原审核</el-button>
      <template v-else-if="detail && detail.can_review">
        <el-button v-if="rejecting" size="small" :disabled="busy" @click="rejecting = false">取消驳回</el-button>
        <el-button v-else type="success" size="small" :loading="busy" :disabled="loading" @click="submit('approve')">通过</el-button>
        <el-button size="small" type="danger" plain :loading="busy" :disabled="loading || (rejecting && !reason)" @click="rejecting ? submit('reject') : rejecting = true">{{ rejecting ? '确认驳回' : '驳回' }}</el-button>
      </template>
    </span>
  </el-dialog>
</template>

<script>
import { listShipmentOutboundApplications, getShipmentOutboundApplication, reviewShipmentOutboundApplication, pendingPackingCommand } from '@/api/erp/shipment-packing'

export default {
  name: 'ShipmentOutboundReviewDialog',
  props: { visible: Boolean },
  data: () => ({ status: 'pending', keyword: '', page: 1, total: 0, rows: [], detail: null, loading: false, busy: false, error: '', rejecting: false, reason: '', pending: null, sequence: 0 }),
  watch: {
    visible (value) {
      if (value) { this.status = 'pending'; this.keyword = ''; this.page = 1; this.detail = null; this.pending = null; this.load() }
      else this.sequence++
    }
  },
  beforeDestroy () { this.sequence++ },
  methods: {
    kindText (kind) { return ({ materials: '包装用料', products: '产品缺项', dispatch: '原发货申请' })[kind] || kind },
    statusText (row) { return row.kind === 'products' && row.status === 'posted' ? '已交付' : ({ pending: '待审核', approved: '审核通过', rejected: '已驳回', posted: '已出库', withdrawn: '已撤回' })[row.status] || row.status },
    close () { if (!this.busy) this.$emit('update:visible', false) },
    search () { this.page = 1; this.load() },
    turnPage (page) { this.page = page; this.load() },
    back () { this.detail = null; this.pending = null; this.load() },
    async load () {
      const sequence = ++this.sequence
      this.loading = true; this.error = ''
      try {
        const { data } = await listShipmentOutboundApplications({ status: this.status, keyword: this.keyword, page: this.page, per_page: 10 })
        if (sequence !== this.sequence || !this.visible) return
        const result = data.data
        if (this.page > result.last_page) { this.page = result.last_page; return this.load() }
        this.rows = result.data; this.total = Number(result.total)
      } catch (e) { if (sequence === this.sequence) { this.rows = []; this.error = e.userMessage || '出库申请读取失败' } }
      finally { if (sequence === this.sequence) this.loading = false }
    },
    async openDetail (id) {
      const sequence = ++this.sequence
      this.loading = true; this.error = ''; this.rejecting = false; this.reason = ''; this.detail = null; this.pending = null
      try {
        const { data } = await getShipmentOutboundApplication(id)
        if (sequence !== this.sequence || !this.visible) return
        this.detail = data.data; this.pending = pendingPackingCommand('review-outbound', id)
      } catch (e) { if (sequence === this.sequence) this.error = e.userMessage || '申请详情读取失败' }
      finally { if (sequence === this.sequence) this.loading = false }
    },
    async submit (decision) {
      if (this.busy || this.loading || !this.detail || (!this.pending && !this.detail.can_review)) return
      if (!this.pending && decision === 'reject' && !this.reason) return
      const id = this.detail.id
      this.busy = true; this.error = ''
      try {
        if (!this.pending) await this.$confirm(decision === 'approve' ? '审核通过后将按申请办理领用，确认通过？' : '确认驳回此申请？', '出库申请审核', { type: 'warning' })
        await reviewShipmentOutboundApplication(id, { decision, reason: decision === 'reject' ? this.reason : '' })
        this.$message.success('审核已完成'); this.pending = null; this.detail = null
        this.$emit('reviewed'); await this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') {
          this.pending = pendingPackingCommand('review-outbound', id)
          const message = e.userMessage || '审核失败'
          if (!this.pending) await this.openDetail(id)
          this.error = message
        }
      } finally { this.busy = false }
    }
  }
}
</script>

<style scoped>
.outbound-review {
  display: grid;
  gap: 16px;
  min-width: 0;
  box-sizing: border-box;
}
.outbound-review-filter {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  min-width: 0;
}
.outbound-review-filter .el-select {
  width: 130px;
}
.outbound-review-filter .el-input {
  flex: 1;
  min-width: 180px;
}
.outbound-review .el-pagination {
  text-align: right;
}
</style>
