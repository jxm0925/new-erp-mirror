<template>
  <el-dialog
    :visible.sync="picker.visible"
    append-to-body
    :width="picker.mode === 'output' ? 'min(1160px, calc(100vw - 32px))' : 'min(1320px, calc(100vw - 32px))'"
    top="4vh"
    custom-class="item-picker-dialog bom-component-picker-dialog"
    :close-on-click-modal="false"
    @opened="layoutTable"
  >
    <div slot="title" class="dialog-custom-header">
      <div class="dialog-title-left">
        <div class="dialog-icon-circle">
          <i class="el-icon-goods"></i>
        </div>
        <div class="dialog-title-texts">
          <div class="dialog-title-line">
            <span class="dialog-title-main">{{ picker.mode === 'output' ? '选择产出物料' : '选择组成物料' }}</span>
            <span class="dialog-title-tag">主数据物料库</span>
          </div>
          <p class="dialog-subtitle-text">
            {{ picker.mode === 'output' ? '选择本 BOM 的成品或半成品；' : '' }}仅显示启用物料，单击整行即可选择
          </p>
        </div>
      </div>
    </div>

    <div class="bom-item-picker-body">
      <aside class="bom-item-categories">
        <div class="category-head">
          <i class="el-icon-folder-opened"></i>
          <span>物料分类</span>
        </div>
        <el-input v-model="categoryKeyword" size="small" clearable prefix-icon="el-icon-search" placeholder="搜索分类" aria-label="搜索物料分类" class="category-search" />
        <el-button
          type="text"
          class="category-all-btn"
          :class="{ active: !picker.category_id }"
          @click="clearItemCategory"
        >全部分类</el-button>
        <div class="picker-category-scroll">
          <el-tree
            :key="picker.mode"
            ref="pickerCategoryTree"
            :data="masterData ? factoryCategories : categories"
            :props="{ label: 'category_name', children: 'children' }"
            :filter-node-method="filterCategory"
            :current-node-key="picker.category_id || null"
            node-key="id"
            highlight-current
            :expand-on-click-node="false"
            class="picker-category-tree"
            @node-click="selectItemCategory"
          />
        </div>
      </aside>
      <div class="bom-item-results">
        <div class="picker-filter-toolbar">
          <el-input v-model="picker.keyword" size="small" clearable placeholder="物料编码 / 名称 / 规格" class="filter-search" @keyup.enter.native="searchItems" @clear="searchItems">
            <i slot="prefix" class="el-icon-search"></i>
          </el-input>

          <el-select v-model="picker.item_type" size="small" clearable placeholder="物料类型" class="filter-select" @change="searchItems">
            <el-option label="成品" value="finished_product" />
            <el-option label="半成品" value="semi_finished" />
            <el-option v-if="picker.mode !== 'output'" label="原材料" value="raw_material" />
            <el-option v-if="picker.mode !== 'output'" label="包材" value="packaging" />
            <el-option v-if="picker.mode !== 'output'" label="服务" value="service" />
          </el-select>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" @click="searchItems">查询</el-button>
            <el-button size="small" icon="el-icon-refresh" @click="resetItems">重置</el-button>
          </div>
        </div>

        <div class="picker-table-wrap">
          <el-table
            ref="table"
            :data="picker.rows"
            size="mini"
            height="100%"
            v-loading="picker.loading"
            class="picker-table"
            :row-class-name="pickerRowClassName"
            @row-click="onPickerRowClick"
          >
            <el-table-column width="44" align="center">
              <template slot="header" slot-scope="scope">
                <el-checkbox
                  v-if="picker.multiple"
                  :key="scope.$index"
                  :value="isAllPickerPageSelected"
                  :indeterminate="isPickerPageIndeterminate"
                  :disabled="!canEdit || !selectablePickerPageRows.length"
                  aria-label="全选当前页物料"
                  class="picker-header-checkbox"
                  @change="toggleSelectAllPickerPage"
                />
                <span v-else>选择</span>
              </template>
              <template slot-scope="{ row }">
                <div class="picker-select-cell" @click.stop>
                  <el-checkbox
                    v-if="picker.multiple"
                    :value="isPickerItemSelected(row)"
                    :disabled="!canEdit || isItemDisabled(row)"
                    :aria-label="`选择 ${row.item_code} ${row.item_name}`"
                    @change="togglePickerItem(row, $event)"
                  />
                  <el-radio
                    v-else
                    :value="currentSinglePickedItemId"
                    :label="row.id"
                    :disabled="!canEdit || isItemDisabled(row)"
                    :aria-label="`选择 ${row.item_code} ${row.item_name}`"
                    class="picker-row-radio"
                    @change="selectItem(row)"
                  >&nbsp;</el-radio>
                </div>
              </template>
            </el-table-column>
            <el-table-column v-if="picker.mode !== 'output'" label="图片" width="56" align="center">
              <template slot-scope="{ row }">
                <el-image v-if="row.image_url" :src="ossImageThumbUrl(row.image_url, { width: 160 })" :alt="row.item_name" :preview-src-list="[row.image_url]" fit="contain" class="picker-item-image" @click.native.stop>
                  <span slot="placeholder" class="picker-image-state"><i class="el-icon-loading" aria-label="图片加载中" /></span>
                  <span slot="error" class="picker-image-state"><i class="el-icon-picture-outline" aria-label="图片加载失败" /></span>
                </el-image>
              </template>
            </el-table-column>
            <el-table-column prop="item_name" label="物料名称 / 编码" min-width="180">
              <template slot-scope="{ row }">
                <div class="picker-name-cell">
                  <span class="picker-name-text">{{ row.item_name }}</span>
                  <el-tag v-if="picker.multiple && isPickerItemSelected(row)" size="mini" type="success" effect="plain" class="picked-inline-tag">已选</el-tag>
                </div>
                <div class="manufacturing-tags">
                  <span class="code-mono">{{ row.item_code }}</span>
                  <el-tag v-for="tag in manufacturingTags(row)" :key="tag" size="mini" type="success" effect="plain">{{ tag }}</el-tag>
                </div>
              </template>
            </el-table-column>
            <el-table-column prop="spec" label="规格型号" min-width="110">
              <template slot-scope="{ row }">{{ row.spec || '—' }}</template>
            </el-table-column>
            <el-table-column label="类型 / 分类" min-width="104">
              <template slot-scope="{ row }">
                <el-tag size="mini" type="info">{{ itemTypeText(row.item_type) }}</el-tag>
                <div class="picker-category-name">{{ row.category ? row.category.category_name : '—' }}</div>
              </template>
            </el-table-column>
            <el-table-column label="单位" width="52" align="center">
              <template slot-scope="{ row }">{{ row.unit ? row.unit.unit_name : '-' }}</template>
            </el-table-column>
            <el-table-column label="操作" width="76" align="center">
              <template slot-scope="{ row }">
                <div class="picker-select-cell" @click.stop>
                  <el-button
                    v-if="picker.multiple"
                    size="mini"
                    :type="isPickerItemSelected(row) ? 'success' : 'default'"
                    :plain="!isPickerItemSelected(row)"
                    :disabled="!canEdit || isItemDisabled(row)"
                    class="picker-action-btn"
                    @click="togglePickerItem(row, !isPickerItemSelected(row))"
                  >
                    {{ isItemDisabled(row) ? '不可选' : (isPickerItemSelected(row) ? '已选' : '选择') }}
                  </el-button>
                  <el-button
                    v-else
                    size="mini"
                    plain
                    type="success"
                    :disabled="!canEdit || isItemDisabled(row)"
                    class="picker-action-btn"
                    @click="selectItem(row)"
                  >
                    {{ isItemDisabled(row) ? '不可选' : '选择' }}
                  </el-button>
                  <small v-if="itemDisableReason(row)" class="disable-reason">{{ itemDisableReason(row) }}</small>
                </div>
              </template>
            </el-table-column>
          </el-table>
        </div>

        <div v-if="picker.multiple" class="picker-selected">
          <div class="picker-selected-head">
            <strong>已选 {{ picker.selected.length }} 项组成物料</strong>
            <el-button v-if="picker.selected.length" type="text" size="mini" :disabled="!canEdit" @click="picker.selected = []">清空已选</el-button>
          </div>
          <div v-if="picker.selected.length" class="picker-selected-tags">
            <el-tag v-for="item in picker.selected" :key="item.id" size="small" type="success" :closable="canEdit" @close="removePickerItem(item)">{{ item.item_code }} / {{ item.item_name }}</el-tag>
          </div>
        </div>

      </div>
    </div>
    <div slot="footer" class="picker-footer">
      <div class="picker-pager">
        <el-pagination
          background
          small
          layout="total, sizes, prev, pager, next"
          :current-page.sync="picker.page"
          :page-size.sync="picker.perPage"
          :page-sizes="[10, 20, 50]"
          :pager-count="5"
          :total="picker.total"
          popper-class="bom-component-picker-popper"
          @current-change="loadItems"
          @size-change="searchItems"
        />
      </div>
      <div class="picker-footer-actions">
        <el-button size="small" @click="picker.visible = false">{{ picker.multiple ? '取消' : '关闭' }}</el-button>
        <el-button v-if="picker.multiple" size="small" type="success" :disabled="!canEdit || !picker.selected.length" @click="confirmPickerItems">确认添加（{{ picker.selected.length }}）</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { ossImageThumbUrl } from '@/utils/legacyMedia'
import { getItemCategoryTree, listEntity } from '@/api/erp/master'

export function createBomItemPicker(mode) {
  return {
    visible: false, mode, index: -1, multiple: false, selected: [],
    keyword: '', category_id: '', item_type: '', rows: [],
    page: 1, perPage: 10, total: 0, loading: false
  }
}

export default {
  name: 'BomItemPicker',
  props: {
    picker: { type: Object, required: true },
    masterData: Boolean,
    categories: { type: Array, default: () => [] },
    canEdit: Boolean,
    currentSinglePickedItemId: { default: null },
    disabledReason: Function
  },
  data: () => ({ categoryKeyword: '', factoryCategories: [], categorySeq: 0, itemSeq: 0 }),
  computed: {
    activeMasterPicker() {
      return this.masterData && this.picker.visible ? this.picker : null
    },
    selectablePickerPageRows() {
      return (this.picker.rows || []).filter(row => !this.isItemDisabled(row))
    },
    isAllPickerPageSelected() {
      if (!this.picker.multiple || !this.selectablePickerPageRows.length) return false
      return this.selectablePickerPageRows.every(row => this.isPickerItemSelected(row))
    },
    isPickerPageIndeterminate() {
      if (!this.picker.multiple || !this.selectablePickerPageRows.length) return false
      const selectedCount = this.selectablePickerPageRows.filter(row => this.isPickerItemSelected(row)).length
      return selectedCount > 0 && selectedCount < this.selectablePickerPageRows.length
    }
  },
  watch: {
    activeMasterPicker(picker) {
      // 关闭、切换用途时同时作废分类和物料请求，避免旧的失败提示或结果落到下一次选择。
      this.categorySeq += 1
      this.itemSeq += 1
      if (!picker) return
      if (!this.factoryCategories.length) this.loadFactoryCategories()
      this.loadItems()
    },
    'picker.mode'() { this.categoryKeyword = '' },
    categoryKeyword(value) {
      if (this.$refs.pickerCategoryTree) this.$refs.pickerCategoryTree.filter(value)
    },
    'picker.selected.length'() { this.layoutTable() }
  },
  beforeDestroy() {
    this.categorySeq += 1
    this.itemSeq += 1
  },
  methods: {
    ossImageThumbUrl,
    layoutTable() {
      this.$nextTick(() => {
        if (this.$refs.table) this.$refs.table.doLayout()
      })
    },
    filterCategory(value, data) {
      const keyword = value.trim().toLowerCase()
      return !keyword || String(data.category_name || '').toLowerCase().includes(keyword)
    },
    selectItemCategory(row) {
      this.picker.category_id = row.id
      this.searchItems()
    },
    clearItemCategory() {
      this.picker.category_id = ''
      if (this.$refs.pickerCategoryTree && typeof this.$refs.pickerCategoryTree.setCurrentKey === 'function') {
        this.$refs.pickerCategoryTree.setCurrentKey(null)
      }
      this.searchItems()
    },
    searchItems() {
      this.picker.page = 1
      this.loadItems()
    },
    resetItems() {
      this.categoryKeyword = ''
      Object.assign(this.picker, { keyword: '', category_id: '', item_type: '', page: 1 })
      if (this.$refs.pickerCategoryTree && typeof this.$refs.pickerCategoryTree.setCurrentKey === 'function') {
        this.$refs.pickerCategoryTree.setCurrentKey(null)
      }
      this.loadItems()
    },
    pickerRowClassName({ row }) {
      if (this.isItemDisabled(row)) return 'picker-row-disabled'
      if (this.picker.multiple && this.isPickerItemSelected(row)) return 'picker-row-selected picker-row-clickable'
      if (!this.picker.multiple && Number(row.id) === Number(this.currentSinglePickedItemId)) return 'picker-row-selected picker-row-clickable'
      return 'picker-row-clickable'
    },
    onPickerRowClick(row) {
      if (!this.canEdit) return
      if (this.isItemDisabled(row)) {
        this.$message.warning(this.itemDisableReason(row) || '停用物料或当前产出物料不能选择')
        return
      }
      if (this.picker.multiple) {
        this.togglePickerItem(row, !this.isPickerItemSelected(row))
      } else {
        this.selectItem(row)
      }
    },
    toggleSelectAllPickerPage(checked) {
      if (!this.canEdit || !this.picker.multiple) return
      this.selectablePickerPageRows.forEach(row => {
        this.togglePickerItem(row, Boolean(checked))
      })
    },
    isPickerItemSelected(item) {
      return this.picker.selected.some(row => Number(row.id) === Number(item.id))
    },
    togglePickerItem(item, selected) {
      if (!this.canEdit || this.isItemDisabled(item)) return
      if (selected && !this.isPickerItemSelected(item)) this.picker.selected.push(item)
      else if (!selected) this.removePickerItem(item)
    },
    removePickerItem(item) {
      if (!this.canEdit) return
      this.picker.selected = this.picker.selected.filter(row => Number(row.id) !== Number(item.id))
    },
    itemTypeText(value) {
      return ({ finished_product: '成品', semi_finished: '半成品', raw_material: '原材料', packaging: '包材', service: '服务' })[value] || value
    },
    manufacturingTags(item) {
      const tags = []
      const strategy = { phantom: '虚拟件', make: '自制', purchase: '外购' }[item.manufacturing_strategy]
      if (strategy) tags.push(strategy)
      const cuttingMode = item.cutting_mode || (item.is_length_cut_material ? 'length' : 'none')
      if (cuttingMode === 'sheet') tags.push('板材下料')
      if (cuttingMode === 'length') tags.push('管材下料')
      return tags
    },
    itemDisableReason(item) { return this.disabledReason ? this.disabledReason(item) : (['disabled', 'inactive'].includes(item.status) ? '停用物料不能选择' : '') },
    isItemDisabled(item) { return Boolean(this.itemDisableReason(item)) },
    async loadFactoryCategories() {
      const seq = this.categorySeq
      try {
        const { data } = await getItemCategoryTree({ management_scope: 'factory' })
        if (seq !== this.categorySeq || !this.activeMasterPicker) return
        this.factoryCategories = data.data || []
        this.$nextTick(() => {
          if (seq === this.categorySeq && this.categoryKeyword && this.$refs.pickerCategoryTree) {
            this.$refs.pickerCategoryTree.filter(this.categoryKeyword)
          }
        })
      } catch (error) {
        // 分类权限与物料查询权限独立，分类不可读时保留分页检索。
        if (seq === this.categorySeq && this.activeMasterPicker && error.response?.status !== 403) {
          this.$message.error(error.userMessage || '物料分类加载失败')
        }
      }
    },
    async loadItems() {
      // 定制工艺使用生产专用候选接口，由调用方按工单权限加载。
      if (!this.masterData) return this.$emit('load')
      const picker = this.activeMasterPicker
      if (!picker) return
      const seq = ++this.itemSeq
      picker.loading = true
      try {
        const { data } = await listEntity('items', {
          management_scope: 'factory',
          status: 'enabled',
          is_production_item: picker.mode === 'output' ? 1 : undefined,
          keyword: picker.keyword,
          category_id: picker.category_id,
          item_type: picker.item_type,
          page: picker.page,
          per_page: picker.perPage
        })
        if (seq !== this.itemSeq || picker !== this.activeMasterPicker) return
        picker.rows = data.data || []
        picker.total = data.total || 0
      } catch (error) {
        if (seq !== this.itemSeq || picker !== this.activeMasterPicker) return
        picker.rows = []
        picker.total = 0
        this.$message.error(error.userMessage || '物料加载失败，请重试')
      } finally {
        if (seq === this.itemSeq) picker.loading = false
      }
    },
    selectItem(item) { if (this.canEdit && !this.isItemDisabled(item)) this.$emit('select', item) },
    confirmPickerItems() { if (this.canEdit && this.picker.selected.length) this.$emit('confirm') }
  }
}
</script>

<style scoped>
.bom-item-picker-body {
  display: grid;
  height: 100%;
  min-height: 0;
  grid-template-columns: 220px minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  gap: 0;
  align-items: stretch;
  min-width: 0;
  box-sizing: border-box;
}
.bom-item-categories {
  display: flex;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
  border-right: 1px solid #e2e8f0;
  background: #f8fafc;
  padding: 12px;
  box-sizing: border-box;
  min-width: 0;
}
.category-head {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  font-weight: 700;
  color: #1e293b;
  padding-bottom: 8px;
  margin-bottom: 8px;
  border-bottom: 1px solid #e2e8f0;
}
.category-head i {
  color: #008b4b;
  font-size: 15px;
}
.category-search {
  flex-shrink: 0;
  margin-bottom: 8px;
}
.category-all-btn {
  flex-shrink: 0;
  display: flex !important;
  align-items: center;
  width: 100%;
  padding: 7px 10px !important;
  margin: 0 0 6px 0 !important;
  border-radius: 4px !important;
  font-size: 13px !important;
  color: #334155 !important;
  text-align: left;
  box-sizing: border-box;
  transition: all 0.15s;
}
.category-all-btn:hover {
  background: #e2e8f0 !important;
  color: #0f172a !important;
}
.category-all-btn.active {
  background: #ecfdf5 !important;
  color: #008b4b !important;
  font-weight: 700 !important;
  border: 1px solid #a7f3d0 !important;
}
.picker-category-tree {
  background: transparent;
}
.picker-category-scroll {
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow: auto;
  box-sizing: border-box;
}
.picker-category-tree ::v-deep .el-tree-node.is-current > .el-tree-node__content,
.picker-category-tree ::v-deep .el-tree-node__content:hover {
  background: #f0fdf4;
  color: #00763f;
}
.bom-item-results {
  min-width: 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
  padding: 14px 16px;
  background: #ffffff;
  overflow: hidden;
  box-sizing: border-box;
}
@media (max-width: 1120px) {
  .bom-item-picker-body {
    grid-template-columns: 190px minmax(0, 1fr);
  }
  .bom-item-results {
    padding: 12px;
  }
  .picker-table ::v-deep .cell {
    padding-left: 6px;
    padding-right: 6px;
  }
}
@media (max-width: 860px) {
  .bom-item-picker-body {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: 126px minmax(0, 1fr);
  }
  .bom-item-categories {
    display: grid;
    grid-template-columns: 110px minmax(0, 1fr);
    grid-template-rows: 32px minmax(0, 1fr);
    gap: 8px;
    border-right: 0;
    border-bottom: 1px solid #e2e8f0;
  }
  .category-head {
    margin: 0;
    padding: 0;
    border: 0;
  }
  .category-search {
    margin-bottom: 0;
  }
  .category-all-btn {
    align-self: start;
  }
}

/* 物料挑选弹窗内部筛选 */
.picker-filter-toolbar {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
  flex-wrap: wrap;
  min-width: 0;
  box-sizing: border-box;
}
.filter-search {
  flex: 1 1 220px;
  min-width: 0;
}
.filter-select {
  width: 140px;
  min-width: 0;
}
.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.picker-table-wrap {
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  box-sizing: border-box;
}

.picker-table {
  width: 100%;
}

.picker-table ::v-deep th {
  background: #f8fafc !important;
  color: #1e293b;
  font-weight: 700;
}
.picker-table ::v-deep .cell {
  overflow-wrap: anywhere;
}

.picker-table ::v-deep .picker-row-clickable {
  cursor: pointer;
}

.picker-table ::v-deep .picker-row-selected > td {
  background-color: #f0fdf4 !important;
}

.picker-table ::v-deep .picker-row-disabled {
  color: #94a3b8;
  background-color: #f8fafc;
  cursor: not-allowed;
}

.picker-name-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 100%;
  min-width: 0;
}

.picker-name-text {
  min-width: 0;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.manufacturing-tags {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 4px;
  color: #64748b;
}
.picker-category-name {
  margin-top: 4px;
  color: #64748b;
}

.manufacturing-tags .el-tag {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
}

.picked-inline-tag {
  flex-shrink: 0;
  height: 18px;
  line-height: 16px;
  padding: 0 5px;
}

.picker-select-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
}
.picker-select-cell ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.picker-select-cell ::v-deep .el-checkbox__input.is-indeterminate .el-checkbox__inner,
.picker-header-checkbox ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.picker-header-checkbox ::v-deep .el-checkbox__input.is-indeterminate .el-checkbox__inner,
.picker-row-radio ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.picker-select-cell ::v-deep .el-checkbox__inner:hover,
.picker-header-checkbox ::v-deep .el-checkbox__inner:hover,
.picker-row-radio ::v-deep .el-radio__inner:hover {
  border-color: #008b4b;
}
.picker-row-radio {
  margin-right: 0 !important;
}
.picker-row-radio ::v-deep .el-radio__label {
  display: none !important;
  padding-left: 0 !important;
}
.picker-action-btn {
  padding: 5px 10px !important;
}
.picker-selected {
  flex-shrink: 0;
  max-height: 64px;
  overflow: auto;
  margin-top: 8px;
  padding: 6px 10px;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  background: #f0fdf4;
  box-sizing: border-box;
}
.picker-selected-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 12px;
  color: #166534;
  flex-wrap: wrap;
}
.picker-selected-head ::v-deep .el-button--text {
  color: #008b4b;
}
.picker-selected-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}
.picker-selected-tags .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.disable-reason {
  color: #d97706;
  font-size: 10px;
  line-height: 12px;
  text-align: center;
  white-space: normal;
}

.picker-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  min-width: 0;
  box-sizing: border-box;
}
.picker-pager {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.picker-pager ::v-deep .el-pagination {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  white-space: normal;
}
.picker-footer-actions {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  margin-left: auto;
  box-sizing: border-box;
}
.picker-pager ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background-color: #008b4b;
}
.picker-pager ::v-deep .el-pagination.is-background .el-pager li:not(.disabled):not(.active):hover,
.picker-pager ::v-deep .el-pagination button:not(:disabled):hover {
  color: #008b4b;
}
.bom-item-picker-body ::v-deep .el-input__inner:focus,
.picker-pager ::v-deep .el-input__inner:focus {
  border-color: #008b4b;
}

.picker-item-image {
  width: 40px;
  height: 40px;
  vertical-align: middle;
}
.picker-image-state {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  background: #f8fafc;
  color: #94a3b8;
  border-radius: 4px;
}
.code-mono {
  font-family: Consolas, Monaco, monospace;
}
@media (max-width: 768px) {
  .filter-search {
    flex: 1 1 100%;
    max-width: 100%;
    width: 100%;
  }
  .filter-select {
    flex: 1 1 110px;
    width: 110px;
  }
  .picker-pager {
    justify-content: center;
  }
}
</style>

<style>
.bom-component-picker-dialog.el-dialog {
  height: min(88vh, 800px);
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 32px);
  max-height: calc(100vh - 40px);
  overflow: hidden;
  margin-bottom: 16px !important;
  box-sizing: border-box;
}
.bom-component-picker-dialog .el-dialog__body {
  flex: 1;
  min-height: 0;
  padding: 0 !important;
  overflow: hidden;
  box-sizing: border-box;
}
.bom-component-picker-dialog .el-dialog__header,
.bom-component-picker-dialog .el-dialog__footer {
  flex-shrink: 0;
  box-sizing: border-box;
}
/* 针对 append-to-body 的物料选择弹窗全局层样式：浅底柔和标头、高对比度显眼关闭按钮 */
.item-picker-dialog.el-dialog {
  border-radius: 8px !important;
  overflow: hidden !important;
  box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04) !important;
}

.item-picker-dialog .el-dialog__header {
  padding: 16px 56px 14px 20px !important;
  background: #ffffff !important;
  border-bottom: 1px solid #e2e8f0 !important;
  border-radius: 8px 8px 0 0 !important;
  position: relative !important;
}

.item-picker-dialog .el-dialog__footer {
  padding: 12px 20px !important;
  border-top: 1px solid #e2e8f0 !important;
  background: #ffffff !important;
}

.item-picker-dialog .dialog-custom-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-width: 0;
}

.item-picker-dialog .dialog-title-left {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.item-picker-dialog .dialog-icon-circle {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #ecfdf5;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  border: 1px solid #bbf7d0;
  flex-shrink: 0;
}

.item-picker-dialog .dialog-title-texts {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.item-picker-dialog .dialog-title-line {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.item-picker-dialog .dialog-title-main {
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
  letter-spacing: -0.2px;
}

.item-picker-dialog .dialog-title-tag {
  font-size: 11px;
  color: #15803d;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  padding: 1px 7px;
  border-radius: 4px;
  font-weight: 600;
}

.item-picker-dialog .dialog-subtitle-text {
  margin: 0;
  font-size: 12px;
  color: #64748b;
  line-height: 1.4;
}

/* 弹窗显眼高对比度关闭按钮 - 独立浅灰方块与深色粗体X，悬停醒目红色 */
.item-picker-dialog .el-dialog__headerbtn {
  top: 16px !important;
  right: 18px !important;
  width: 32px !important;
  height: 32px !important;
  border-radius: 6px !important;
  background: #f1f5f9 !important;
  border: 1px solid #cbd5e1 !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1) !important;
  cursor: pointer !important;
  z-index: 10 !important;
}

.item-picker-dialog .el-dialog__headerbtn .el-dialog__close {
  color: #334155 !important;
  font-size: 16px !important;
  font-weight: 700 !important;
  transition: color 0.2s !important;
}

.item-picker-dialog .el-dialog__headerbtn:hover {
  background: #fee2e2 !important;
  border-color: #fca5a5 !important;
}

.item-picker-dialog .el-dialog__headerbtn:hover .el-dialog__close {
  color: #dc2626 !important;
}

@media (max-width: 768px) {
  .bom-component-picker-dialog.el-dialog {
    width: calc(100vw - 16px) !important;
    max-width: calc(100vw - 16px) !important;
    margin-top: 2vh !important;
    max-height: calc(100vh - 32px) !important;
  }
  .item-picker-dialog .el-dialog__header {
    padding: 12px 48px 10px 14px !important;
  }
  .item-picker-dialog .el-dialog__footer {
    padding: 10px 14px !important;
  }
}
.bom-component-picker-popper .el-select-dropdown__item.selected {
  color: #008b4b;
}
</style>
