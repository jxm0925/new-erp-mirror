<template>
  <el-dialog custom-class="product-sku-picker" :title="title" :visible.sync="visible" width="min(1220px, calc(100vw - 32px))" top="5vh" append-to-body :close-on-click-modal="false">
    <div slot="title" class="sku-picker-header">
      <span class="sku-picker-badge"><i class="el-icon-goods" /></span>
      <div><h2>{{ title }}</h2><p>{{ subtitle }}；单击选中、双击确认</p></div>
    </div>
    <div class="sku-picker-body" :class="{ 'with-categories': showCategories }">
      <aside v-if="showCategories" class="sku-picker-categories">
        <div class="sku-picker-category-head">
          <strong><i class="el-icon-folder-opened" /> 产品分类</strong>
          <el-button type="text" icon="el-icon-refresh" :loading="categoriesLoading" aria-label="刷新产品分类" title="刷新产品分类" @click="loadCategories(true)" />
        </div>
        <el-input v-model="categoryKeyword" size="small" clearable prefix-icon="el-icon-search" placeholder="搜索分类" aria-label="搜索产品分类" />
        <el-button class="sku-picker-all" :class="{ active: !query.category_id }" icon="el-icon-menu" size="small" @click="selectCategory(null)">全部分类</el-button>
        <el-alert v-if="categoryError" :title="categoryError" type="warning" show-icon :closable="false" />
        <div v-loading="categoriesLoading" class="sku-picker-tree-scroll">
          <el-tree ref="categoryTree" :data="categories" :props="{ label: 'category_name', children: 'children' }" :filter-node-method="filterCategory" :current-node-key="query.category_id || null" :expand-on-click-node="false" :indent="16" node-key="id" highlight-current empty-text="暂无产品分类" @node-click="selectCategory">
            <span slot-scope="{ data }" class="sku-picker-tree-label" :title="data.category_name">{{ data.category_name }}</span>
          </el-tree>
        </div>
      </aside>
      <section class="sku-picker-results">
        <div class="sku-picker-filters">
          <el-input v-model="query.keyword" class="sku-picker-search" size="small" clearable prefix-icon="el-icon-search" :placeholder="mode === 'product' ? '商品名称 / 商品编码' : 'SKU / 商品 / 规格 / 编码 / 别名'" aria-label="搜索商品或 SKU" @input="queueLoad" @keyup.enter.native="search" @clear="search" />
          <el-select v-if="mode === 'product'" v-model="query.status" class="sku-picker-status" size="small" clearable placeholder="产品状态" popper-class="sku-picker-select-popper" @change="search">
            <el-option label="启用" value="enabled" /><el-option label="停用" value="disabled" />
          </el-select>
          <div class="sku-picker-filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh" @click="reset">重置</el-button>
          </div>
        </div>
        <el-alert v-if="error" class="sku-picker-error" :title="error" type="error" show-icon :closable="false" />
        <div v-loading="loading" class="sku-picker-table-wrap" element-loading-text="正在加载">
          <el-table ref="table" :key="mode" :data="rows" :row-class-name="rowClassName" row-key="id" size="small" height="100%" empty-text="暂无匹配结果，请调整分类或搜索条件" @row-click="selectRow" @row-dblclick="confirmRow">
            <el-table-column width="42" align="center">
              <template slot-scope="{ row }"><el-radio :value="current && current.id" :label="row.id" :aria-label="'选择' + (row.sku_name || row.product_name)" @change="selectRow(row)" @click.native.stop><span class="sku-picker-sr-only">选择</span></el-radio></template>
            </el-table-column>
            <el-table-column label="图片" width="68" align="center">
              <template slot-scope="{ row }">
                <div class="sku-picker-image" @click.stop @dblclick.stop>
                  <img v-if="rowImage(row) && !brokenImages[rowImage(row)]" :src="ossImageThumbUrl(rowImage(row), { width: 160 })" alt="" loading="lazy" @error="$set(brokenImages, rowImage(row), true)">
                  <i v-else class="el-icon-picture-outline" aria-label="暂无图片" />
                </div>
              </template>
            </el-table-column>
            <el-table-column label="商品" min-width="160">
              <template slot-scope="{ row }">
                <div class="sku-picker-name">{{ productOf(row).product_name || '—' }}</div>
                <div class="sku-picker-secondary">{{ productOf(row).category && productOf(row).category.category_name || '未分类' }}</div>
              </template>
            </el-table-column>
            <el-table-column v-if="mode !== 'product'" label="SKU / 规格" min-width="180">
              <template slot-scope="{ row }">
                <div class="sku-picker-name">{{ row.sku_name || '—' }}</div>
                <div v-if="row.spec_text && row.spec_text !== row.sku_name" class="sku-picker-secondary">{{ row.spec_text }}</div>
              </template>
            </el-table-column>
            <el-table-column :label="mode === 'product' ? '商品编码' : 'SKU 编码'" min-width="135">
              <template slot-scope="{ row }"><span class="sku-picker-code">{{ mode === 'product' ? row.product_code : row.sku_code }}</span></template>
            </el-table-column>
            <el-table-column v-if="mode === 'product'" prop="product_type" label="产品类型" width="100" />
            <el-table-column v-if="mode === 'product'" label="状态" width="85">
              <template slot-scope="{ row }"><el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'">{{ statusText(row.status) }}</el-tag></template>
            </el-table-column>
            <el-table-column v-if="mode !== 'product'" label="销售单位" width="80" align="center">
              <template slot-scope="{ row }">{{ row.sales_unit && row.sales_unit.unit_name || '—' }}</template>
            </el-table-column>
            <el-table-column v-if="mode !== 'product'" label="可用库存" width="95" align="right">
              <template slot-scope="{ row }"><span class="sku-picker-stock" :class="{ available: Number(row.available_stock) > 0 }">{{ stockText(row.available_stock) }}</span></template>
            </el-table-column>
            <el-table-column v-if="mode !== 'product'" label="默认配置" min-width="135">
              <template slot-scope="{ row }">
                <div class="sku-picker-tags">
                  <el-tag v-if="row.allow_customized" size="mini" type="success">可普通定制</el-tag>
                  <el-tag v-if="row.allow_special_customized" size="mini" type="warning">可特殊定制</el-tag>
                  <el-tag v-if="row.is_need_production" size="mini" type="warning">需生产</el-tag>
                  <el-tag v-if="row.is_need_bom" size="mini" type="success">需 BOM</el-tag>
                  <span v-if="!row.allow_customized && !row.allow_special_customized && !row.is_need_production && !row.is_need_bom" class="sku-picker-secondary">标准</span>
                </div>
              </template>
            </el-table-column>
          </el-table>
        </div>
      </section>
    </div>
    <div slot="footer" class="sku-picker-footer">
      <el-pagination background layout="total, sizes, prev, pager, next" :total="page.total" :page-size="query.per_page" :current-page="query.page" :page-sizes="[10, 20, 50]" :pager-count="5" popper-class="sku-picker-select-popper" @size-change="changePageSize" @current-change="changePage" />
      <div class="sku-picker-confirm">
        <span class="sku-picker-selection" :title="selectionText">{{ selectionText }}</span>
        <el-button size="small" @click="visible = false">取消</el-button>
        <el-button size="small" type="success" :disabled="!current || loading" @click="confirm">确定选择</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { listEntity } from '@/api/erp/master'
import { searchSalesOrderSkus } from '@/api/erp/sales'
import { statusText } from '@/utils/erpStatus'
import { legacyMediaUrl, ossImageThumbUrl } from '@/utils/legacyMedia'

const defaultQuery = () => ({ keyword: '', category_id: '', status: 'enabled', page: 1, per_page: 10 })

export default {
  props: {
    productOrderAvailable: { type: Boolean, default: true }
  },
  data: () => ({
    visible: false,
    mode: 'product',
    productId: null,
    rows: [],
    categories: [],
    categoryKeyword: '',
    categoriesLoadedAt: 0,
    categoriesLoading: false,
    categoryError: '',
    categoryRequestToken: 0,
    current: null,
    loading: false,
    error: '',
    brokenImages: {},
    searchTimer: null,
    requestToken: 0,
    query: defaultQuery(),
    page: { total: 0 }
  }),
  computed: {
    title() { return this.mode === 'product' ? '选择商品' : '选择 SKU' },
    showCategories() { return this.mode !== 'sku' },
    subtitle() {
      if (this.mode === 'product') return '左侧可按产品分类筛选，支持商品编码 / 名称搜索'
      return (this.showCategories ? '左侧可按产品分类筛选' : '仅展示当前商品下可销售 SKU') + '，支持编码 / 名称 / 规格 / 别名搜索'
    },
    selectionText() { return this.current ? '已选：' + (this.current.sku_name || this.current.product_name) : '尚未选择' }
  },
  watch: {
    categoryKeyword(value) { if (this.$refs.categoryTree) this.$refs.categoryTree.filter(value) },
    visible(value) {
      if (!value) {
        clearTimeout(this.searchTimer)
        this.requestToken += 1
        this.loading = false
      }
    }
  },
  beforeDestroy() {
    clearTimeout(this.searchTimer)
    this.requestToken += 1
    this.categoryRequestToken += 1
  },
  methods: {
    ossImageThumbUrl,
    statusText,
    openProduct() { return this.open('product') },
    async openSku(productId) {
      if (!productId) {
        this.$message.warning('请先选择产品')
        return
      }
      return this.open('sku', productId)
    },
    openGlobalSku() { return this.open('global_sku') },
    open(mode, productId = null) {
      clearTimeout(this.searchTimer)
      this.mode = mode
      this.productId = productId
      this.current = null
      this.rows = []
      this.page.total = 0
      this.query = defaultQuery()
      this.categoryKeyword = ''
      this.visible = true
      // 分类独立加载，不能阻塞列表首屏；重复打开在一分钟内复用分类。
      return Promise.all([this.load(), this.showCategories ? this.loadCategories() : Promise.resolve()])
    },
    queueLoad() {
      clearTimeout(this.searchTimer)
      this.requestToken += 1
      this.current = null
      this.loading = true
      this.searchTimer = setTimeout(() => this.search(), 280)
    },
    search() {
      clearTimeout(this.searchTimer)
      this.query.page = 1
      return this.load()
    },
    reset() {
      clearTimeout(this.searchTimer)
      this.query = defaultQuery()
      this.categoryKeyword = ''
      if (this.$refs.categoryTree) this.$refs.categoryTree.setCurrentKey(null)
      return this.search()
    },
    selectCategory(row) {
      this.query.category_id = row ? row.id : ''
      if (this.$refs.categoryTree) this.$refs.categoryTree.setCurrentKey(row ? row.id : null)
      return this.search()
    },
    filterCategory(value, row) { return !value || String(row.category_name || '').toLowerCase().includes(value.trim().toLowerCase()) },
    async loadCategories(force = false) {
      if (this.categoriesLoading || (!force && Date.now() - this.categoriesLoadedAt < 60000)) return
      const token = ++this.categoryRequestToken
      this.categoriesLoading = true
      this.categoryError = ''
      try {
        const { data } = await listEntity('categories', { category_type: 'product', status: 'enabled', tree: 1 })
        if (token !== this.categoryRequestToken) return
        this.categories = data.data || []
        this.categoriesLoadedAt = Date.now()
        this.$nextTick(() => { if (this.$refs.categoryTree) this.$refs.categoryTree.filter(this.categoryKeyword) })
      } catch (error) {
        if (token === this.categoryRequestToken) this.categoryError = '分类加载失败，请点击刷新重试'
      } finally {
        if (token === this.categoryRequestToken) this.categoriesLoading = false
      }
    },
    changePageSize(size) {
      this.query.per_page = size
      return this.search()
    },
    changePage(page) {
      if (page === this.query.page) return
      clearTimeout(this.searchTimer)
      this.query.page = page
      return this.load()
    },
    async load() {
      clearTimeout(this.searchTimer)
      const token = ++this.requestToken
      const params = { ...this.query }
      if (!params.category_id) delete params.category_id
      this.loading = true
      this.error = ''
      this.current = null
      try {
        let response
        if (this.mode === 'product') {
          if (this.productOrderAvailable) params.order_available = 1
          response = await listEntity('products', params)
        } else {
          delete params.status
          response = await searchSalesOrderSkus({ ...params, product_id: this.mode === 'sku' ? this.productId : undefined })
        }
        if (token !== this.requestToken) return
        this.rows = response.data.data || []
        this.page.total = response.data.total || 0
      } catch (error) {
        if (token !== this.requestToken) return
        this.rows = []
        this.page.total = 0
        this.error = error.userMessage || '加载失败，请点击查询重试'
      } finally {
        if (token === this.requestToken) this.loading = false
      }
    },
    productOf(row) { return this.mode === 'product' ? row : row.product || {} },
    rowImage(row) { return legacyMediaUrl(row.image || this.productOf(row).image) },
    stockText(value) { return value === null || value === undefined ? '—' : Number(value).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    rowClassName({ row }) { return this.current && this.current.id === row.id ? 'sku-picker-selected' : '' },
    selectRow(row) { if (!this.loading) this.current = row },
    confirmRow(row) { this.selectRow(row); this.confirm() },
    confirm() {
      if (!this.current || this.loading) return
      this.$emit('select', { mode: this.mode, row: this.current })
      this.visible = false
    }
  }
}
</script>

<style>
.product-sku-picker.el-dialog {
  height: min(86vh, 760px);
  max-height: calc(100vh - 48px);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-radius: 14px;
  color: #1e293b;
}
.product-sku-picker,
.product-sku-picker * {
  box-sizing: border-box;
}
.product-sku-picker .el-dialog__header {
  flex: 0 0 auto;
  padding: 20px 52px 18px 24px;
  border-bottom: 1px solid #e2e8f0;
  background: linear-gradient(110deg, #f0fdf4, #ffffff 65%);
}
.el-dialog__wrapper .product-sku-picker.el-dialog:not(.is-fullscreen) > .el-dialog__body {
  flex: 1;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}
.product-sku-picker .el-dialog__footer {
  flex: 0 0 auto;
  padding: 14px 20px;
  border-top: 1px solid #e2e8f0;
  background: #ffffff;
}
.product-sku-picker .sku-picker-header {
  display: flex;
  align-items: center;
  gap: 14px;
}
.product-sku-picker .sku-picker-header > div {
  min-width: 0;
}
.product-sku-picker .sku-picker-badge {
  display: grid;
  place-items: center;
  flex: 0 0 44px;
  height: 44px;
  border-radius: 12px;
  background: #008b4b;
  color: #ffffff;
  font-size: 23px;
}
.product-sku-picker .sku-picker-header h2 {
  margin: 0 0 6px;
  font-size: 20px;
  line-height: 1.3;
}
.product-sku-picker .sku-picker-header p {
  margin: 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
}
.product-sku-picker .sku-picker-body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  height: 100%;
  min-height: 0;
}
.product-sku-picker .sku-picker-body.with-categories {
  grid-template-columns: 210px minmax(0, 1fr);
}
.product-sku-picker .sku-picker-categories {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  padding: 12px;
  gap: 10px;
  border-right: 1px solid #e2e8f0;
  background: #f8fafc;
}
.product-sku-picker .sku-picker-category-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-width: 0;
  color: #475569;
  font-size: 13px;
}
.product-sku-picker .sku-picker-all {
  width: 100%;
  text-align: left;
  margin: 0;
  border-color: transparent;
  background: transparent;
}
.product-sku-picker .sku-picker-all.active {
  border-color: #bbf7d0;
  background: #e8f5ee;
  color: #008b4b;
  font-weight: 600;
}
.product-sku-picker .sku-picker-tree-scroll {
  flex: 1;
  min-height: 0;
  overflow: auto;
}
.product-sku-picker .el-tree {
  background: transparent;
  color: #475569;
  font-size: 12px;
}
.product-sku-picker .el-tree-node__content {
  height: 34px;
  border-radius: 6px;
}
.product-sku-picker .sku-picker-tree-label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.product-sku-picker .el-tree-node__content:hover,
.product-sku-picker .el-tree-node:focus > .el-tree-node__content,
.product-sku-picker .el-tree--highlight-current .el-tree-node.is-current > .el-tree-node__content {
  background: #e8f5ee;
  color: #008b4b;
}
.product-sku-picker .sku-picker-results {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  padding: 18px 18px 0;
}
.product-sku-picker .sku-picker-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  flex: 0 0 auto;
  margin-bottom: 14px;
}
.product-sku-picker .sku-picker-search {
  flex: 1 1 220px;
  min-width: 0;
}
.product-sku-picker .sku-picker-status {
  width: 112px;
}
.product-sku-picker .sku-picker-filter-actions {
  display: flex;
  flex: 0 0 auto;
}
.product-sku-picker .sku-picker-error {
  margin-bottom: 12px;
  flex: 0 0 auto;
}
.product-sku-picker .sku-picker-table-wrap {
  flex: 1;
  min-width: 0;
  min-height: 0;
}
.product-sku-picker .el-table th {
  background: #f8fafc;
  color: #475569;
}
.product-sku-picker .el-table td {
  border-bottom-color: #f1f5f9;
  padding: 12px 0;
}
.product-sku-picker .el-table .cell {
  word-break: break-word;
}
.product-sku-picker .el-table__row {
  cursor: pointer;
}
.product-sku-picker .el-table__body tr:hover > td {
  background: #f0fdf4;
}
.product-sku-picker .el-table__body tr.sku-picker-selected > td {
  background: #e8f5ee;
}
.product-sku-picker .sku-picker-image {
  display: grid;
  place-items: center;
  width: 46px;
  height: 46px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  background: #f8fafc;
  color: #94a3b8;
  font-size: 22px;
  cursor: default;
}
.product-sku-picker .sku-picker-image img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}
.product-sku-picker .sku-picker-name {
  font-weight: 600;
  color: #1e293b;
  line-height: 1.5;
}
.product-sku-picker .sku-picker-secondary {
  color: #94a3b8;
  font-size: 12px;
  line-height: 1.5;
}
.product-sku-picker .sku-picker-code {
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  color: #475569;
}
.product-sku-picker .sku-picker-stock {
  color: #94a3b8;
  font-variant-numeric: tabular-nums;
}
.product-sku-picker .sku-picker-stock.available {
  color: #008b4b;
  font-weight: 600;
}
.product-sku-picker .sku-picker-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.product-sku-picker .el-tag--success {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.product-sku-picker .sku-picker-footer,
.product-sku-picker .sku-picker-confirm {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  min-width: 0;
}
.product-sku-picker .sku-picker-footer {
  flex-wrap: wrap;
}
.product-sku-picker .sku-picker-confirm {
  flex: 1;
  justify-content: flex-end;
}
.product-sku-picker .sku-picker-confirm .el-button {
  flex: 0 0 auto;
  margin: 0;
}
.product-sku-picker .sku-picker-selection {
  min-width: 0;
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: #64748b;
  font-size: 12px;
}
.product-sku-picker .el-button--success,
.product-sku-picker .el-pagination.is-background .el-pager li:not(.disabled).active,
.product-sku-picker .el-radio__input.is-checked .el-radio__inner {
  background: #008b4b;
  border-color: #008b4b;
  color: #ffffff;
}
.product-sku-picker .el-button--success:hover,
.product-sku-picker .el-button--success:focus {
  background: #00763f;
  border-color: #00763f;
}
.product-sku-picker .el-button--success.is-disabled {
  background: #9dcbb6;
  border-color: #9dcbb6;
}
.product-sku-picker .el-button--text,
.product-sku-picker .el-dialog__headerbtn:hover .el-dialog__close,
.product-sku-picker .el-dialog__headerbtn:focus .el-dialog__close,
.product-sku-picker .el-radio__input.is-checked + .el-radio__label,
.product-sku-picker .el-pagination button:hover,
.product-sku-picker .el-pagination.is-background .el-pager li:not(.disabled):not(.active):hover,
.sku-picker-select-popper .el-select-dropdown__item.selected {
  color: #008b4b;
}
.product-sku-picker .el-button--default:hover,
.product-sku-picker .el-button--default:focus {
  color: #008b4b;
  border-color: #bbf7d0;
  background: #f0fdf4;
}
.product-sku-picker .el-input__inner:focus,
.product-sku-picker .el-select .el-input.is-focus .el-input__inner,
.product-sku-picker .el-select .el-input__inner:focus,
.product-sku-picker .el-radio__inner:hover {
  border-color: #008b4b;
}
.product-sku-picker .el-loading-spinner .path {
  stroke: #008b4b;
}
.product-sku-picker .el-loading-spinner .el-loading-text {
  color: #008b4b;
}
.product-sku-picker .sku-picker-sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
}
.product-sku-picker .el-radio__label {
  padding: 0;
}
.product-sku-picker .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 2px 2px #bbf7d0;
}
@media (max-width: 780px) {
  .product-sku-picker .sku-picker-body.with-categories {
    grid-template-columns: 150px minmax(0, 1fr);
  }
  .product-sku-picker .sku-picker-results {
    padding: 12px 10px 0;
  }
  .product-sku-picker .sku-picker-confirm {
    flex-basis: 100%;
  }
}
@media (max-width: 520px) {
  .product-sku-picker .sku-picker-body.with-categories {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: 130px minmax(0, 1fr);
  }
  .product-sku-picker .sku-picker-categories {
    display: grid;
    grid-template-columns: 110px minmax(0, 1fr);
    grid-template-rows: 32px minmax(0, 1fr);
    border-right: 0;
    border-bottom: 1px solid #e2e8f0;
  }
  .product-sku-picker .sku-picker-tree-scroll {
    grid-column: 2;
    grid-row: 2;
  }
  .product-sku-picker .sku-picker-all {
    align-self: start;
  }
  .product-sku-picker .sku-picker-footer > .el-pagination {
    max-width: 100%;
    overflow-x: auto;
  }
}
</style>
