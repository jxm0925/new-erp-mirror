<template>
  <el-dialog
    class="return-physical-picker"
    title="选择退货实物"
    :visible.sync="visible"
    width="780px"
    append-to-body
    @closed="$emit('close')"
  >
    <div class="physical-source">
      <b>{{ line.item_code }} · {{ line.item_name }}</b>
      <span>{{ line.warehouse_name }} / {{ line.location_name }} · {{ line.batch_no }}</span>
      <span>可退 {{ line.available_return_base_qty }} {{ line.base_unit_name }}</span>
    </div>
    <div class="physical-search">
      <el-input v-model.trim="keyword" size="small" clearable placeholder="输入实物编号" @keyup.enter.native="reload" @clear="reload" />
      <el-button type="success" size="small" icon="el-icon-search" @click="reload">查询</el-button>
      <el-button size="small" @click="keyword = ''; reload()">重置</el-button>
    </div>
    <el-table v-loading="loading" :data="rows" size="mini" border max-height="320" empty-text="没有符合条件的可退实物">
      <el-table-column label="选择" width="58" align="center">
        <template slot-scope="{row}">
          <el-checkbox :value="selectedIds.has(row.id)" :disabled="selected.length >= 500 && !selectedIds.has(row.id)" @change="toggle(row, $event)" />
        </template>
      </el-table-column>
      <el-table-column prop="physical_no" label="实物编号" min-width="166" />
      <el-table-column label="实际尺寸（mm）" min-width="170">
        <template slot-scope="{row}">{{ dimensions(row.dimensions) }}</template>
      </el-table-column>
      <el-table-column :label="isSheet ? '面积（㎡）' : '长度（m）'" width="132" align="right">
        <template slot-scope="{row}">{{ Number(isSheet ? row.area_m2 : row.length_m) }}</template>
      </el-table-column>
      <el-table-column :label="'基本数量（' + line.base_unit_name + '）'" min-width="132" align="right">
        <template slot-scope="{row}">{{ Number(row.inventory_qty) }}</template>
      </el-table-column>
    </el-table>
    <el-pagination
      background
      layout="total, sizes, prev, pager, next, jumper"
      :current-page.sync="page"
      :page-size.sync="perPage"
      :page-sizes="[10, 20, 50]"
      :total="total"
      @current-change="load"
      @size-change="reload"
    />
    <div v-if="selected.length" class="physical-tags">
      <el-tag v-for="entry in selected" :key="entry.id" type="success" size="small" closable @close="toggle(entry, false)">
        {{ entry.physical_no }}
      </el-tag>
    </div>
    <div slot="footer" class="physical-footer">
      <span>已选 {{ selected.length }} {{ isSheet ? '张' : '根' }} · 合计 {{ measure }} {{ isSheet ? '㎡' : 'm' }}</span>
      <b>退货 {{ quantity }} {{ line.base_unit_name }}</b>
      <el-button size="small" @click="visible = false">取消</el-button>
      <el-button type="success" size="small" :disabled="loading || !selected.length" @click="confirm">确认选择</el-button>
    </div>
  </el-dialog>
</template>

<script>
import { listPurchaseReturnSourcePhysicals } from '@/api/erp/purchase'

export default {
  props: { line: { type: Object, required: true } },
  data() {
    return {
      visible: true,
      loading: false,
      revision: 0,
      keyword: '',
      page: 1,
      perPage: 10,
      rows: [],
      total: 0,
      selected: this.line.physical_entries.slice()
    }
  },
  computed: {
    isSheet() { return this.line.cutting_mode === 'sheet' },
    selectedIds() { return new Set(this.selected.map(entry => entry.id)) },
    quantity() {
      // 库存按张/根记账时每件为 1，按面积/长度记账时取服务端实测量。基本数量最多四位，整数累加避免浮点误差。
      return this.selected.reduce((sum, entry) => sum + Math.round(Number(entry.inventory_qty) * 10000), 0) / 10000
    },
    measure() {
      const total = this.selected.reduce((sum, entry) => sum + Number(this.isSheet ? entry.area_m2 : entry.length_m), 0)
      return Number(total.toFixed(8))
    }
  },
  created() { this.load() },
  methods: {
    dimensions(value) {
      if (value.area_m2 != null) return '按面积'
      return [value.length_mm, value.width_mm, value.thickness_mm].filter(part => part != null).map(Number).join(' × ')
    },
    reload() { this.page = 1; this.load() },
    async load() {
      const revision = ++this.revision
      this.loading = true
      try {
        const { data } = await listPurchaseReturnSourcePhysicals(this.line.inventory_transaction_item_id, {
          management_scope: this.line.management_scope, keyword: this.keyword, page: this.page, per_page: this.perPage
        })
        if (revision !== this.revision || !this.visible) return
        this.rows = data.data || []
        this.total = data.total || 0
        // 重新打开或翻页回来时，使用本页最新的实物尺寸。其他页仍保留原有勾选，最终由保存事务核实。
        const latest = new Map(this.rows.map(row => [row.id, row]))
        this.selected = this.selected.map(entry => latest.get(entry.id) || entry)
      } catch (error) {
        if (revision !== this.revision || !this.visible) return
        this.rows = []
        this.total = 0
        this.$message.error(error.userMessage || '可退实物加载失败')
      } finally {
        if (revision === this.revision) this.loading = false
      }
    },
    toggle(row, checked) {
      if (!checked) {
        this.selected = this.selected.filter(entry => entry.id !== row.id)
        return
      }
      if (this.selectedIds.has(row.id)) return
      if (this.selected.length >= 500) return this.$message.warning('每行最多选择 500 件实物')
      this.selected.push(row)
    },
    confirm() {
      if (this.quantity > Number(this.line.available_return_base_qty)) return this.$message.error('所选实物合计超过当前批次可退数量')
      this.$emit('select', this.line, this.selected.slice(), this.quantity)
      this.visible = false
    }
  }
}
</script>

<style scoped>
.return-physical-picker {
  display: flex;
  align-items: center;
  justify-content: center;
}

.return-physical-picker ::v-deep .el-dialog {
  display: flex;
  flex-direction: column;
  min-width: 0;
  max-width: calc(100vw - 48px);
  max-height: 85vh;
  margin: 0 !important;
  box-sizing: border-box;
}

.return-physical-picker ::v-deep .el-dialog__body {
  min-height: 0;
  padding: 12px 20px;
  overflow: auto;
}

.return-physical-picker ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
}

.physical-source,
.physical-search,
.physical-tags,
.physical-footer,
.return-physical-picker .el-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.physical-source,
.physical-search {
  margin-bottom: 12px;
  overflow-wrap: anywhere;
}

.physical-search .el-input {
  flex: 1 1 180px;
  min-width: 0;
}

.physical-tags {
  max-height: 76px;
  overflow: auto;
  margin-top: 10px;
}

.return-physical-picker .el-pagination {
  margin-top: 12px;
  justify-content: flex-end;
}

.physical-footer b {
  color: #008b4b;
  margin-right: auto;
}

.return-physical-picker ::v-deep .el-button--success,
.return-physical-picker ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.return-physical-picker ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
  border-color: #008b4b;
}
</style>
