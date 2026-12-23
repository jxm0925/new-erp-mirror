<template>
  <section class="production-page routing-list-page" v-loading="loading">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-guide" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">工艺路线管理</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">
              共 {{ total }} 项
            </el-tag>
          </div>
          <div class="sub-row">
            维护标准工艺、用料定额与路线版本
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="loading" @click="load">
          刷新
        </el-button>
        <template v-if="$can('production.routing.create') || $can('production.routing.edit')">
          <el-button size="small" icon="el-icon-collection-tag" class="btn-refresh" @click="$refs.processCatalog.open('stages', { mode: 'manage' })">维护生产阶段</el-button>
          <el-button size="small" icon="el-icon-box" class="btn-refresh" @click="$refs.processCatalog.open('packaging-schemes', { mode: 'manage' })">维护包装方案</el-button>
        </template>
        <el-button v-if="$can('production.routing.create')" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="$router.push('/production/routings/new')">
          新增工艺路线
        </el-button>
      </div>
    </header>

    <!-- 筛选卡片 -->
    <section class="filter-card">
      <div class="filter-grid">
        <label>
          <span>路线编码 / 名称</span>
          <el-input v-model.trim="filters.keyword" size="small" clearable prefix-icon="el-icon-search" placeholder="请输入路线编码或名称" @keyup.enter.native="search" />
        </label>
        <label>
          <span>状态</span>
          <el-select v-model="filters.status" size="small" clearable placeholder="全部状态">
            <el-option label="草稿" value="draft" />
            <el-option label="已生效" value="active" />
            <el-option label="已退役" value="retired" />
          </el-select>
        </label>
        <label>
          <span>是否默认</span>
          <el-select v-model="filters.is_default" size="small" placeholder="全部">
            <el-option label="全部" value="" />
            <el-option label="仅默认" :value="1" />
          </el-select>
        </label>
        <label>
          <span>适用物料</span>
          <paged-record-select v-model="filters.item_id" entity="items" category-type="item" management-scope="factory" title="选择适用物料" placeholder="按物料查找路线" />
        </label>
        <label>
          <span>适用类目</span>
          <paged-record-select v-model="filters.category_id" :request="listItemCategories" :params="{ management_scope: 'factory' }" :columns="categoryColumns" :label="categoryLabel" title="选择适用类目" placeholder="按路线配置类目筛选" />
        </label>
      </div>
      <div class="filter-actions">
        <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="search">查询</el-button>
        <el-button size="small" icon="el-icon-refresh-right" class="btn-theme-reset" @click="reset">重置</el-button>
      </div>
    </section>

    <!-- 表格卡片 -->
    <section class="table-card">
      <el-table :data="rows" border stripe highlight-current-row class="routing-table">
        <el-table-column prop="routing_no" label="路线编码" min-width="140">
          <template slot-scope="s">
            <span class="mono-code">{{ s.row.routing_no }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="routing_name" label="路线名称" min-width="160">
          <template slot-scope="s">
            <span class="routing-name">{{ s.row.routing_name }}</span>
          </template>
        </el-table-column>
        <el-table-column label="适用物料 / 类目" min-width="190">
          <template slot-scope="s">
            <div class="wrap-text">
              <span class="item-name">{{ (s.row.applicabilities || []).map(x => x.item ? x.item.item_name : (x.category ? x.category.category_name + '（类目）' : '')).filter(Boolean).join('、') || '-' }}</span>
              <small v-if="s.row.sku" class="item-code">限定 SKU：{{ s.row.sku.sku_name || s.row.sku.sku_code }}</small>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="版本" width="75" align="center">
          <template slot-scope="s">
            <el-tag size="mini" type="info" effect="plain" class="version-tag">V{{ s.row.version }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="operations_count" label="工序数" width="75" align="center">
          <template slot-scope="s">
            <span>{{ s.row.operations_count }} 道</span>
          </template>
        </el-table-column>
        <el-table-column label="默认路线" width="85" align="center">
          <template slot-scope="s">
            <el-tag size="mini" :type="s.row.is_default ? 'success' : 'info'" :effect="s.row.is_default ? 'plain' : 'plain'">
              {{ s.row.is_default ? '默认' : '-' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="85" align="center">
          <template slot-scope="s">
            <el-tag size="mini" :type="s.row.status==='active'?'success':s.row.status==='retired'?'info':'warning'">
              {{ statusText(s.row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="280" align="center" fixed="right">
          <template slot-scope="s">
            <div class="row-actions">
              <el-button type="text" icon="el-icon-view" @click="$router.push('/production/routings/' + s.row.id)">详情</el-button>
              <el-button v-if="s.row.status==='draft'&&$can('production.routing.edit')" type="text" icon="el-icon-edit" @click="$router.push('/production/routings/' + s.row.id + '/edit')">编辑</el-button>
              <el-button v-if="s.row.status==='draft'&&$can('production.routing.activate')" type="text" icon="el-icon-circle-check" @click="activate(s.row)">启用</el-button>
              <el-dropdown v-if="hasMoreActions(s.row)" trigger="click" @command="runMoreAction($event, s.row)">
                <el-button type="text">更多 <i class="el-icon-arrow-down" /></el-button>
                <el-dropdown-menu slot="dropdown" class="routing-more-menu">
                  <el-dropdown-item v-if="s.row.status==='active'&&!s.row.is_default&&$can('production.routing.default')" command="default" icon="el-icon-star-off">设为默认</el-dropdown-item>
                  <el-dropdown-item v-if="$can('production.routing.create')" command="copy" icon="el-icon-document-copy">复制新版本</el-dropdown-item>
                  <el-dropdown-item v-if="s.row.status==='active'&&$can('production.routing.activate')" command="retire" icon="el-icon-video-pause" class="danger-link">退役</el-dropdown-item>
                  <el-dropdown-item v-if="s.row.status==='draft'&&$can('production.routing.delete')" command="delete" icon="el-icon-delete" class="danger-link">删除</el-dropdown-item>
                </el-dropdown-menu>
              </el-dropdown>
            </div>
          </template>
        </el-table-column>
      </el-table>
      <div class="table-footer">
        <span>共 {{ total }} 条</span>
        <el-pagination background layout="sizes, prev, pager, next" :current-page="page" :page-size="perPage" :page-sizes="[10, 15, 20]" :total="total" @current-change="changePage" @size-change="changePageSize" />
      </div>
    </section>
    <production-process-catalog-panel ref="processCatalog" :launchers="false" />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { listItemCategories } from '@/api/erp/master'
import ProductionProcessCatalogPanel from './ProductionProcessCatalogPanel.vue'
import { listProductionRoutings, activateProductionRouting, setDefaultProductionRouting, copyProductionRouting, retireProductionRouting, deleteProductionRouting } from '../../../api/erp/production'

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading) this.load()
  })],
  name: 'ProductionRoutingList',
  components: { ProductionProcessCatalogPanel, PagedRecordSelect },
  data: () => ({
    loading: false,
    loadSerial: 0,
    categoryColumns: [{ prop: 'category_code', label: '类目编码' }, { prop: 'category_name', label: '类目名称' }],
    rows: [],
    total: 0,
    page: 1,
    perPage: 10,
    filters: { keyword: '', status: '', is_default: '', item_id: null, category_id: null }
  }),
  created() {
    this.load()
  },
  methods: {
    listItemCategories,
    categoryLabel(row) { return [row.category_code, row.category_name].filter(Boolean).join(' / ') },
    hasMoreActions(row) {
      return this.$can('production.routing.create')
        || (row.status==='active' && ((!row.is_default && this.$can('production.routing.default')) || this.$can('production.routing.activate')))
        || (row.status==='draft' && this.$can('production.routing.delete'))
    },
    runMoreAction(action, row) {
      const handlers = { default: this.setDefault, copy: this.copyVersion, retire: this.retire, delete: this.remove }
      if (handlers[action]) handlers[action](row)
    },
    statusText(v) {
      return ({ draft: '草稿', active: '已生效', retired: '已退役', disabled: '已退役' })[v] || '未知'
    },
    async load() {
      const serial = ++this.loadSerial
      this.loading = true
      try {
        const r = await listProductionRoutings({ ...this.filters, page: this.page, per_page: this.perPage })
        if (serial !== this.loadSerial) return
        this.rows = r.data.data || []
        this.total = r.data.total || 0
      } catch (e) {
        if (serial === this.loadSerial) this.$message.error(e.userMessage || '工艺路线加载失败')
      } finally {
        if (serial === this.loadSerial) this.loading = false
      }
    },
    search() {
      this.page = 1
      this.load()
    },
    reset() {
      this.filters = { keyword: '', status: '', is_default: '', item_id: null, category_id: null }
      this.search()
    },
    changePage(v) {
      this.page = v
      this.load()
    },
    changePageSize(v) {
      this.perPage = v
      this.page = 1
      this.load()
    },
    async activate(row) {
      try {
        await this.$confirm('生效后路线结构不可直接修改，确认继续？', '生效工艺路线', { type: 'warning' })
        await activateProductionRouting(row.id, { client_command_id: `routing-activate-${row.id}-${Date.now()}`, expected_version: row.business_version })
        this.$message.success('工艺路线已生效')
        this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '生效失败')
      }
    },
    async setDefault(row) {
      try {
        await this.$confirm('确认将该版本设为默认生效路线？适用范围与它重叠的其他默认路线会被取消默认。', '设置默认路线')
        const r = await setDefaultProductionRouting(row.id, { client_command_id: `routing-default-${row.id}-${Date.now()}`, expected_version: row.business_version })
        const replaced = (r && r.data && r.data.data && r.data.data.replaced_defaults) || []
        this.$message.success(replaced.length ? `默认路线已更新，已取消 ${replaced.map(x => x.routing_no).join('、')} 的默认` : '默认路线已更新')
        this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '设置失败')
      }
    },
    async copyVersion(row) {
      try {
        await this.$confirm(`复制 ${row.routing_no} V${row.version} 为下一版本？`, '复制新版本')
        const r = await copyProductionRouting(row.id, { client_command_id: `routing-copy-${row.id}-${Date.now()}` })
        const draft = r.data.data
        this.$message.success(`已生成 ${draft.routing_no} V${draft.version} 草稿`)
        await this.$router.push('/production/routings/' + draft.id + (this.$can('production.routing.edit') ? '/edit' : ''))
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '复制失败')
      }
    },
    async retire(row) {
      try {
        await this.$confirm('退役后不能再被新工单选用，历史工单不受影响。', '退役工艺路线', { type: 'warning' })
        await retireProductionRouting(row.id, { client_command_id: `routing-retire-${row.id}-${Date.now()}`, expected_version: row.business_version })
        this.$message.success('工艺路线已退役')
        this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '退役失败')
      }
    },
    async remove(row) {
      try {
        await this.$confirm(`确认删除工艺路线“${row.routing_name}”的草稿？删除后无法恢复。`, '删除工艺路线', { type: 'warning', confirmButtonText: '删除' })
        await deleteProductionRouting(row.id, { client_command_id: `routing-delete-${row.id}-${row.business_version}`, expected_version: row.business_version })
        this.$message.success('工艺路线草稿已删除')
        if (this.rows.length === 1 && this.page > 1) this.page--
        await this.load()
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '删除失败')
      }
    }
  }
}
</script>

<style scoped src="./production-master.css"></style>
<style scoped>
.routing-list-page {
  padding: 16px 20px 30px;
  background: #f8fafc;
  min-height: calc(100vh - 52px);
  box-sizing: border-box;
}

/* 顶部页面标头 (.page-head) */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  padding: 16px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 14px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.head-left {
  flex: 1 1 280px;
  display: flex;
  align-items: center;
  gap: 12px;
}
.head-icon {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}
.head-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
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
  color: #0f172a;
}
.head-tag {
  border-radius: 4px;
  font-weight: 500;
}
.sub-row {
  font-size: 13px;
  color: #64748b;
}
.head-actions {
  display: flex;
  align-items: center;
  gap: 10px;
}
.btn-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-refresh:hover,
.btn-refresh:focus {
  border-color: #008b4b !important;
  color: #008b4b !important;
  background: #f0fdf4 !important;
}
.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

.routing-more-menu .el-dropdown-menu__item:focus,
.routing-more-menu .el-dropdown-menu__item:not(.is-disabled):hover {
  color: #008b4b;
  background: #f0fdf4;
}
.head-left,
.head-title-wrap,
.head-actions {
  min-width: 0;
}
.head-actions {
  flex-wrap: wrap;
  gap: 8px;
}
.head-actions .el-button + .el-button {
  margin-left: 0;
}
/* 筛选工具栏 */
.filter-card {
  padding: 14px 18px;
  margin-bottom: 14px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  flex-wrap: wrap;
}
.filter-grid {
  display: flex;
  gap: 16px;
  flex-wrap: wrap;
  flex: 1;
  min-width: 0;
}
.filter-grid label {
  flex: 1 1 150px;
  min-width: 0;
}
.filter-grid label:first-child {
  flex-basis: 230px;
}
.filter-grid label > span {
  display: block;
  margin-bottom: 6px;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
}
.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  white-space: nowrap;
}
.btn-theme-search {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-search:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}
.btn-theme-reset {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-theme-reset:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

/* 表格卡片 */
.table-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  padding: 0;
  overflow: hidden;
}
.routing-table ::v-deep th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  height: 44px;
  padding: 6px 0;
}
.routing-table ::v-deep td {
  padding: 10px 0;
}
.routing-table ::v-deep .cell {
  padding-left: 12px;
  padding-right: 12px;
}

.mono-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  color: #0f172a;
  font-weight: 600;
}
.routing-name {
  font-weight: 600;
  color: #1e293b;
}
.wrap-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.item-name {
  color: #1e293b;
  font-weight: 500;
}
.item-code {
  font-family: ui-monospace, SFMono-Regular, monospace;
  color: #64748b;
  font-size: 11px;
}
.version-tag {
  font-weight: 600;
}
.row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  flex-wrap: nowrap;
  white-space: nowrap;
}
.row-actions .el-button {
  padding: 0;
  margin: 0;
  font-size: 12px;
  color: #008b4b;
}
.row-actions .el-button:hover {
  color: #00763f;
}
.danger-link {
  color: #ef4444 !important;
}
.danger-link:hover {
  color: #b91c1c !important;
}

.table-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  justify-content: space-between;
  align-items: center;
  padding: 12px 16px;
  background: #ffffff;
  border-top: 1px solid #f1f5f9;
  color: #64748b;
  font-size: 13px;
}
.table-footer ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background-color: #008b4b !important;
  color: #ffffff;
}

@media (max-width: 767px) {
  .routing-list-page {
    padding: 12px;
  }
  .filter-card {
    flex-direction: column;
    align-items: stretch;
  }
  .filter-grid {
    width: 100%;
  }
  .filter-actions {
    justify-content: flex-end;
  }
}
</style>

