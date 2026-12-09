<template>
    <el-dialog
      title="供应商调整留痕"
      :visible.sync="recommendationOverrideVisible"
      width="960px"
      top="5vh"
      class="recommendation-override-dialog"
      :close-on-click-modal="false"
      @close="finishRecommendationOverrides(false)"
    >
      <div class="recommendation-override-batch">
        <label for="recommendation-override-reason">统一理由</label>
        <el-input id="recommendation-override-reason" v-model="recommendationOverrideReason" maxlength="1000" placeholder="填写后可应用到全部行，再逐行调整" />
        <el-button type="success" plain @click="applyRecommendationOverrideReason">应用到全部行</el-button>
      </div>
      <el-table :data="recommendationOverrideRows" size="small" class="recommendation-override-table">
        <el-table-column prop="itemName" label="物料名称" min-width="160" />
        <el-table-column prop="recommendedName" label="推荐供应商" min-width="150" />
        <el-table-column prop="actualName" label="实选供应商" min-width="150" />
        <el-table-column label="偏离理由" min-width="260">
          <template slot-scope="{ row }">
            <el-input v-model="row.remark" type="textarea" :rows="2" maxlength="1000" show-word-limit :aria-label="row.itemName + '偏离理由'" placeholder="请填写调整原因" />
          </template>
        </el-table-column>
      </el-table>
      <span slot="footer">
        <el-button @click="finishRecommendationOverrides(false)">取消</el-button>
        <el-button type="success" @click="confirmRecommendationOverrides">确认全部并继续保存</el-button>
      </span>
    </el-dialog>
</template>

<script>
export default {
  name: 'PurchaseSupplierOverrideDialog',
  data: () => ({ recommendationOverrideVisible: false, recommendationOverrideRows: [], recommendationOverrideReason: '' }),
  beforeDestroy() { this.finishRecommendationOverrides(false) },
  methods: {
    open(rows) {
      this.finishRecommendationOverrides(false)
      this.recommendationOverrideRows = rows
      this.recommendationOverrideReason = ''
      this.recommendationOverrideVisible = true
      return new Promise(resolve => { this.recommendationOverrideResolve = resolve })
    },
    cancel() { this.finishRecommendationOverrides(false) },
    applyRecommendationOverrideReason() {
      const reason = this.recommendationOverrideReason.trim()
      if (!reason) return this.$message.warning('请先填写统一理由')
      this.recommendationOverrideRows.forEach(row => { row.remark = reason })
    },
    confirmRecommendationOverrides() {
      if (this.recommendationOverrideRows.some(row => !row.remark.trim())) return this.$message.warning('请填写每一行的偏离理由')
      this.recommendationOverrideRows.forEach(({ target, remark }) => {
        this.$set(target, 'supplier_override_reason', target.supplier_override_reason || 'manual_business_judgement')
        this.$set(target, 'supplier_override_remark', remark.trim())
      })
      this.finishRecommendationOverrides(true)
    },
    finishRecommendationOverrides(confirmed) {
      const resolve = this.recommendationOverrideResolve
      this.recommendationOverrideResolve = null
      this.recommendationOverrideVisible = false
      if (resolve) resolve(confirmed)
    }
  }
}
</script>

<style scoped>

.recommendation-override-dialog {
  display: flex;
  align-items: center;
  justify-content: center;
}
.recommendation-override-dialog ::v-deep .el-dialog {
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 48px);
  max-height: min(85vh, calc(100vh - 48px));
  margin: 0 !important;
}
.recommendation-override-dialog ::v-deep .el-dialog__body {
  min-height: 0;
  overflow-y: auto;
}
.recommendation-override-dialog ::v-deep .el-dialog__header,
.recommendation-override-dialog ::v-deep .el-dialog__footer {
  flex-shrink: 0;
}
.recommendation-override-batch {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 16px;
  color: #475569;
}
.recommendation-override-batch .el-input {
  flex: 1;
  min-width: 180px;
}
.recommendation-override-table ::v-deep th {
  background: #f8fafc;
}
.recommendation-override-table ::v-deep .cell {
  white-space: normal;
  overflow-wrap: anywhere;
}

</style>
