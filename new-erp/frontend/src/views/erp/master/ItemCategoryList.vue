<template>
  <section class="category-page" :class="{ 'is-embedded': embedded }">
    <div class="category-workspace">
      <!-- 页面全局头部：图标、标题、统计标签与主要操作 -->
      <header class="page-head">
        <div class="head-left">
          <span class="head-icon"><i class="el-icon-folder-opened" /></span>
          <div class="head-title-wrap">
            <div class="title-row">
              <h1 class="page-title">物料分类</h1>
              <el-tag size="small" type="success" effect="plain" class="head-tag">
                共 {{ flatRows.length }} 个类目
              </el-tag>
              <el-tag v-if="selected.id" size="small" type="info" effect="plain" class="head-tag selected-tag">
                当前选中：{{ selected.category_name }}
              </el-tag>
            </div>
          </div>
        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="initialize">刷新</el-button>
          <el-button v-if="canManage" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openCreate(null)">
            新增一级类目
          </el-button>
        </div>
      </header>

      <!-- 全局统一页面提示条 -->
      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>按编码或名称检索类目，选中后可维护类目属性和下级类目，查看关联物料与供应商。</span>
      </div>

      <!-- 顶部筛选与检索栏 -->
      <div class="filter-card">
        <div class="filter-inputs">
          <div class="filter-item">
            <span class="filter-label">管理范围</span>
            <el-select v-model="query.management_scope" size="small" class="scope-select" @change="changeManagementScope">
              <el-option label="全部范围" value="" />
              <el-option label="工厂物料" value="factory" />
              <el-option label="办公用品" value="office" />
            </el-select>
          </div>
          <div class="filter-item">
            <span class="filter-label">类目检索</span>
            <el-input
              v-model="query.keyword"
              size="small"
              clearable
              prefix-icon="el-icon-search"
              placeholder="输入类目编码或名称..."
              @keyup.enter.native="search"
            />
          </div>
          <div class="filter-item">
            <span class="filter-label">类目状态</span>
            <el-select v-model="query.status" size="small" clearable placeholder="全部状态" class="status-select">
              <el-option label="正常启用" value="enabled" />
              <el-option label="已停用" value="disabled" />
            </el-select>
          </div>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh-left" class="btn-theme-reset" @click="reset">重置</el-button>
          </div>
        </div>
        <div class="filter-quick-info">
          <span class="path-hint">
            <i class="el-icon-guide" />
            当前路径：<strong>{{ selected.full_path || '全部根类目' }}</strong>
          </span>
        </div>
      </div>

      <!-- 核心工作区：左侧树形目录 + 右侧详情与子类列表 -->
      <div class="content-grid">
        <!-- 左侧类目树卡片 -->
        <aside class="tree-card">
          <div class="card-header">
            <div class="header-main">
              <span class="card-icon-badge"><i class="el-icon-s-operation" /></span>
              <h2 class="card-title">类目层级树</h2>
            </div>
            <el-button type="text" size="mini" icon="el-icon-refresh" class="btn-refresh-tree" @click="loadTree()">刷新树</el-button>
          </div>

          <div class="tree-search-wrap">
            <el-input
              v-model="treeKeyword"
              size="small"
              clearable
              prefix-icon="el-icon-search"
              placeholder="搜索类目名称/编码..."
              @input="filterTree"
            />
          </div>

          <div class="tree-scroll-container">
            <el-tree
              ref="categoryTree"
              :data="tree"
              node-key="id"
              default-expand-all
              highlight-current
              :filter-node-method="filterNode"
              :props="{ label: 'category_name', children: 'children' }"
              @node-click="selectCategory"
            >
              <div slot-scope="{ data, node }" class="custom-tree-node" :class="{ 'is-selected': selected.id === data.id }">
                <div class="node-main">
                  <i :class="data.is_leaf ? 'el-icon-document leaf-icon' : (node.expanded ? 'el-icon-folder-opened folder-icon' : 'el-icon-folder folder-icon')" />
                  <span class="node-name" :title="data.category_name">{{ data.category_name }}</span>
                </div>
                <div class="node-badges">
                  <el-tag size="mini" :type="categoryScope(data) === 'office' ? 'info' : 'success'" effect="plain" class="scope-tag">
                    {{ scopeName(data) }}
                  </el-tag>
                  <span v-if="data.subtree_item_count !== undefined && data.subtree_item_count !== null" class="count-badge" title="关联物料数">
                    {{ data.subtree_item_count }}
                  </span>
                  <span v-if="data.status === 'disabled'" class="disabled-dot" title="已停用" />
                </div>
              </div>
            </el-tree>
          </div>
        </aside>

        <!-- 右侧主体内容 -->
        <section class="detail-column">
          <!-- 当前选中类目卡片 -->
          <section v-if="selected.id" class="detail-card">
            <div class="detail-head">
              <div class="head-title-box">
                <div class="title-with-badge">
                  <h2 class="detail-title">{{ selected.category_name }}</h2>
                  <el-tag size="mini" :type="categoryScope(selected) === 'office' ? 'info' : 'success'" effect="plain" class="scope-tag">
                    {{ scopeName(selected) }}
                  </el-tag>
                  <el-tag size="mini" :type="selected.status === 'enabled' ? 'success' : 'info'" effect="plain">
                    {{ selected.status === 'enabled' ? '正常启用' : '已停用' }}
                  </el-tag>
                  <el-tag v-if="selected.is_default_packing_material_category" size="mini" type="success" effect="plain">默认包装耗材</el-tag>
                  <span class="code-chip">
                    <i class="el-icon-postcard" />
                    <strong class="code-mono">{{ selected.category_code }}</strong>
                  </span>
                </div>
                <div class="path-breadcrumb">
                  <i class="el-icon-location-outline" />
                  <span>完整路径：{{ selected.full_path || '-' }}</span>
                </div>
              </div>

              <div class="detail-actions">
                <el-button v-if="canManage" size="small" type="success" plain icon="el-icon-plus" @click="openCreate(selected)">
                  新增子类目
                </el-button>
                <el-button v-if="canManage" size="small" icon="el-icon-edit" @click="openEdit(selected)">
                  编辑
                </el-button>
                <el-button
                  v-if="canManage"
                  size="small"
                  :type="selected.status === 'enabled' ? 'danger' : 'success'"
                  plain
                  @click="toggleStatus(selected)"
                >
                  {{ selected.status === 'enabled' ? '停用' : '启用' }}
                </el-button>
                <el-button
                  v-if="canManage && selected.status !== 'enabled'"
                  size="small"
                  type="danger"
                  plain
                  icon="el-icon-delete"
                  @click="deleteCategory(selected)"
                >
                  删除
                </el-button>
              </div>
            </div>

            <!-- 属性元信息网格 -->
            <div class="meta-grid">
              <div class="meta-item">
                <span class="meta-label">类目编码</span>
                <span class="meta-val code-mono">{{ selected.category_code }}</span>
              </div>
              <div class="meta-item">
                <span class="meta-label">父级类目</span>
                <span class="meta-val">{{ selected.parent_id ? parentName(selected.parent_id) : '一级根类目' }}</span>
              </div>
              <div class="meta-item">
                <span class="meta-label">显示排序</span>
                <span class="meta-val code-mono">{{ selected.sort_order }}</span>
              </div>
              <div class="meta-item">
                <span class="meta-label">最后更新时间</span>
                <span class="meta-val code-mono text-muted">{{ formatDate(selected.updated_at) }}</span>
              </div>
              <div class="meta-item col-span-full">
                <span class="meta-label">类目备注说明</span>
                <span class="meta-val text-desc">{{ selected.remark || '无备注' }}</span>
              </div>
            </div>
          </section>

          <!-- 三项统计指标卡片 (支持点击快速穿透跳转) -->
          <div v-if="selected.id" class="stat-row">
            <div class="stat-card" :class="{ linkable: canViewItems }" v-on="canViewItems ? { click: () => goItems(selected) } : {}">
              <div class="stat-icon-box item-icon">
                <i class="el-icon-box" />
              </div>
              <div class="stat-info">
                <span class="stat-label">直属关联物料</span>
                <div class="stat-value-row">
                  <strong class="stat-number code-mono">{{ selected.direct_item_count || 0 }}</strong>
                  <span class="stat-unit">款物料</span>
                </div>
              </div>
              <i v-if="canViewItems" class="el-icon-arrow-right stat-arrow" />
            </div>

            <div class="stat-card" :class="{ linkable: canViewSuppliers }" v-on="canViewSuppliers ? { click: () => goSuppliers(selected) } : {}">
              <div class="stat-icon-box supplier-icon">
                <i class="el-icon-truck" />
              </div>
              <div class="stat-info">
                <span class="stat-label">直属关联供应商</span>
                <div class="stat-value-row">
                  <strong class="stat-number code-mono">{{ selected.direct_supplier_count || 0 }}</strong>
                  <span class="stat-unit">家供货商</span>
                </div>
              </div>
              <i v-if="canViewSuppliers" class="el-icon-arrow-right stat-arrow" />
            </div>

            <div class="stat-card">
              <div class="stat-icon-box child-icon">
                <i class="el-icon-folder" />
              </div>
              <div class="stat-info">
                <span class="stat-label">直接下级子类目</span>
                <div class="stat-value-row">
                  <strong class="stat-number code-mono">{{ selected.direct_child_count || 0 }}</strong>
                  <span class="stat-unit">个分支</span>
                </div>
              </div>
            </div>
          </div>

          <!-- 下级类目列表表格 -->
          <section class="children-card">
            <div class="card-header">
              <div class="header-main">
                <span class="card-icon-badge"><i class="el-icon-s-unfold" /></span>
                <div>
                  <h3 class="card-title">{{ selected.id ? `「${selected.category_name}」下级子类目` : '根级主类目列表' }}</h3>
                  <span class="card-subtitle">共 {{ total }} 个下级分支</span>
                </div>
              </div>
              <el-button v-if="canManage" size="mini" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openCreate(selected.id ? selected : null)">
                添加子类目
              </el-button>
            </div>

            <div class="table-container">
              <el-table
                v-loading="loading"
                :data="rows"
                size="small"
                stripe
                highlight-current-row
                class="category-data-table"
                @row-click="selectCategory"
              >
                <el-table-column prop="category_code" label="类目编码" min-width="124">
                  <template slot-scope="{ row }">
                    <span class="code-mono category-code-badge">
                      <i class="el-icon-postcard" />
                      {{ row.category_code }}
                    </span>
                  </template>
                </el-table-column>

                <el-table-column prop="category_name" label="类目名称" min-width="132">
                  <template slot-scope="{ row }">
                    <span class="category-name-cell">
                      <i :class="row.is_leaf ? 'el-icon-document leaf-icon' : 'el-icon-folder folder-icon'" />
                      <strong>{{ row.category_name }}</strong>
                    </span>
                    <el-tag v-if="row.is_default_packing_material_category" size="mini" type="success" effect="plain">默认包装耗材</el-tag>
                  </template>
                </el-table-column>

                <el-table-column label="管理范围" width="84" align="center">
                  <template slot-scope="{ row }">
                    <el-tag size="mini" :type="categoryScope(row) === 'office' ? 'info' : 'success'" effect="plain" class="scope-tag">
                      {{ scopeName(row) }}
                    </el-tag>
                  </template>
                </el-table-column>

                <el-table-column prop="direct_child_count" label="子类目数" width="76" align="center">
                  <template slot-scope="{ row }">
                    <span v-if="row.direct_child_count > 0" class="sub-count-tag">
                      {{ row.direct_child_count }} 个
                    </span>
                    <span v-else class="text-muted">0</span>
                  </template>
                </el-table-column>

                <el-table-column prop="direct_item_count" label="关联物料" width="84" align="center">
                  <template slot-scope="{ row }">
                    <el-button
                      v-if="canViewItems && row.direct_item_count > 0"
                      type="text"
                      size="small"
                      class="text-link-green code-mono"
                      @click.stop="goItems(row)"
                    >
                      <i class="el-icon-box" /> {{ row.direct_item_count }} 款
                    </el-button>
                    <span v-else class="text-muted">{{ row.direct_item_count || 0 }}</span>
                  </template>
                </el-table-column>

                <el-table-column prop="direct_supplier_count" label="供应商" width="76" align="center">
                  <template slot-scope="{ row }">
                    <el-button
                      v-if="canViewSuppliers && row.direct_supplier_count > 0"
                      type="text"
                      size="small"
                      class="text-link-green code-mono"
                      @click.stop="goSuppliers(row)"
                    >
                      <i class="el-icon-truck" /> {{ row.direct_supplier_count }} 家
                    </el-button>
                    <span v-else class="text-muted">{{ row.direct_supplier_count || 0 }}</span>
                  </template>
                </el-table-column>

                <el-table-column label="状态" width="84" align="center">
                  <template slot-scope="{ row }">
                    <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'" effect="plain">
                      {{ row.status === 'enabled' ? '正常启用' : '已停用' }}
                    </el-tag>
                  </template>
                </el-table-column>

                <el-table-column label="操作" width="146" fixed="right" align="center">
                  <template slot-scope="{ row }">
                    <div class="row-actions">
                      <el-button type="text" size="small" class="text-theme-btn" @click.stop="selectCategory(row)">下钻</el-button>
                      <el-button v-if="canManage" type="text" size="small" class="text-theme-btn" @click.stop="openEdit(row)">编辑</el-button>
                      <el-button v-if="canManage" type="text" size="small" class="text-link-green" @click.stop="openCreate(row)">加子类</el-button>
                    </div>
                  </template>
                </el-table-column>
              </el-table>
            </div>

            <!-- 分页栏 -->
            <div class="pager-row">
              <span class="total-text">共 {{ total }} 条类目数据</span>
              <el-pagination
                small
                background
                layout="prev, pager, next, sizes"
                :current-page.sync="query.page"
                :page-size.sync="query.per_page"
                :page-sizes="[10, 20, 50]"
                :total="total"
                @current-change="loadChildren"
                @size-change="loadChildren"
              />
            </div>
          </section>
        </section>
      </div>
    </div>

    <!-- 规范居中弹窗：新增/编辑类目 (替代原侧边狭窄抽屉) -->
    <el-dialog
      :title="form.id ? '编辑物料类目' : '新增物料类目'"
      :visible.sync="drawerVisible"
      width="580px"
      top="5vh"
      append-to-body
      destroy-on-close
      class="category-dialog"
      :close-on-click-modal="false"
      :close-on-press-escape="false"
      :before-close="beforeCloseForm"
      @closed="closeForm"
    >
      <div class="dialog-subtitle-chip">
        <i class="el-icon-folder" />
        <span>{{ form.parent_id ? `上级父类目：${parentName(form.parent_id)}` : '上级父类目：一级根类目' }}</span>
      </div>

      <el-form ref="form" :model="form" :rules="rules" label-position="top" size="small" class="dialog-form">
        <el-form-item label="管理范围" prop="management_scope" required>
          <el-select v-model="form.management_scope" class="full-width" :disabled="formScopeLocked || saving || numberLoading" @change="changeFormScope">
            <el-option label="工厂物料" value="factory" />
            <el-option label="办公用品" value="office" />
          </el-select>
        </el-form-item>
        <div class="dialog-grid-2">
          <el-form-item label="类目编码" prop="category_code">
            <el-input v-model.trim="form.category_code" disabled placeholder="系统预占生成" class="code-mono erp-system-number">
              <template slot="append">系统预占</template>
            </el-input>
          </el-form-item>

          <el-form-item label="类目名称" prop="category_name" required>
            <el-input v-model.trim="form.category_name" clearable maxlength="80" :placeholder="isOffice ? '如：办公文具 / 纸张' : '如：不锈钢材料 / 工业阀门'" />
          </el-form-item>
        </div>

        <el-form-item label="上级父级类目">
          <el-select v-model="form.parent_id" clearable filterable class="full-width" :disabled="saving || numberLoading" placeholder="不选择则自动作为一级根类目" @change="changeParent">
            <el-option v-for="row in parentOptions" :key="row.id" :label="row.full_path" :value="row.id" />
          </el-select>
        </el-form-item>

        <div class="dialog-grid-2">
          <el-form-item label="显示排序">
            <el-input-number v-model="form.sort_order" :min="0" :max="9999" controls-position="right" class="full-width" />
          </el-form-item>

          <el-form-item label="启用状态">
            <div class="dialog-switch-box">
              <el-radio-group v-model="form.status" size="small" class="dialog-radio-group">
                <el-radio-button label="enabled"><i class="el-icon-check" /> 正常启用</el-radio-button>
                <el-radio-button label="disabled"><i class="el-icon-close" /> 停用</el-radio-button>
              </el-radio-group>
            </div>
          </el-form-item>
        </div>

        <el-form-item v-if="form.management_scope === 'factory'" label="默认包装耗材分类">
          <div class="packing-default-setting">
            <el-switch
              v-model="form.is_default_packing_material_category"
              aria-label="默认包装耗材分类"
              active-color="#008b4b"
              :disabled="saving || numberLoading"
            />
            <span>包装工序未单独配置现场实耗时，默认可选此分类及其下级的物料。仅启用的分类生效。</span>
          </div>
        </el-form-item>

        <el-form-item label="类目备注说明">
          <el-input
            v-model="form.remark"
            type="textarea"
            :rows="3"
            maxlength="300"
            show-word-limit
            placeholder="填写类目定义、适用材料范围或业务使用说明..."
          />
        </el-form-item>

        <div class="dialog-alert-note">
          <i class="el-icon-info" />
          <span>类目编码由系统统一分配不可修改；已有业务物料或供应商引用的类目只允许停用，不可直接删除。</span>
        </div>
      </el-form>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="saving" @click="drawerVisible = false">取消</el-button>
        <el-button
          v-if="canManage"
          size="small"
          type="success"
          class="btn-dialog-save"
          :loading="saving || numberLoading"
          :disabled="!form.id && (!reservation || !form.category_code)"
          @click="save"
        >
          保存类目
        </el-button>
      </span>
    </el-dialog>
  </section>
</template>

<script>
import { erpDateTime } from '../../../utils/dateTime'
import { canViewItemList } from '../../../utils/masterItemAccess'
import cachedPageRoute from '../../../utils/cachedPageRoute'
import { routeMaterialScope, materialRecordScope, materialScopeLabel, materialListPath, materialCategoryPath } from '../../../utils/materialManagementScope.mjs'
import { listItemCategories, getItemCategoryTree, getItemCategory, saveItemCategory, disableItemCategory, enableItemCategory, deleteItemCategory } from '../../../api/erp/master'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'

const validScope = value => ['factory', 'office'].includes(value) ? value : ''
const initialScope = route => routeMaterialScope(route)
  || (route?.path === '/master/office-categories' ? 'office' : '')
const flattenCategories = tree => (tree || []).flatMap(row => [row, ...flattenCategories(row.children)])
const emptyForm = () => ({
  id: null,
  management_scope: 'factory',
  is_default_packing_material_category: false,
  category_code: '',
  category_name: '',
  parent_id: null,
  sort_order: 0,
  status: 'enabled',
  remark: ''
})

export default {
  mixins: [cachedPageRoute],
  name: 'ItemCategoryList',
  props: {
    embedded: { type: Boolean, default: false },
    initialManagementScope: { type: String, default: '' }
  },
  data() {
    return {
      isDisposed: false,
      loading: false,
      saving: false,
      numberLoading: false,
      reservation: null,
      drawerVisible: false,
      tree: [],
      scopeTrees: { factory: [], office: [] },
      loadedScopes: { factory: false, office: false },
      treeLoadVersion: 0,
      listLoadVersion: 0,
      selectionVersion: 0,
      numberVersion: 0,
      lockedFormScope: 'factory',
      treeKeyword: '',
      rows: [],
      total: 0,
      selected: {},
      form: emptyForm(),
      query: {
        management_scope: this.embedded ? validScope(this.initialManagementScope) : initialScope(this.pageRoute || this.$route),
        keyword: '',
        status: '',
        page: 1,
        per_page: 10
      },
      rules: {
        management_scope: [{ required: true, message: '请选择管理范围', trigger: 'change' }],
        category_code: [{ required: true, message: '系统编号生成失败，请重新打开新增页', trigger: 'change' }],
        category_name: [{ required: true, message: '请输入类目名称', trigger: 'blur' }]
      }
    }
  },
  computed: {
    managementScope() { return this.query.management_scope },
    isOffice() { return this.form.management_scope === 'office' },
    scopeLabel() { return materialScopeLabel(this.form.management_scope) },
    formScopeLocked() { return !!(this.form.id || this.form.parent_id) },
    flatRows() { return flattenCategories(this.tree) },
    parentOptions() {
      const rows = flattenCategories(this.scopeTrees[this.form.management_scope])
      const self = rows.find(row => Number(row.id) === Number(this.form.id))
      const excluded = new Set(self ? flattenCategories([self]).map(row => Number(row.id)) : [])
      return rows.filter(row => this.categoryScope(row) === this.form.management_scope && !excluded.has(Number(row.id)))
    },
    canManage() {
      return this.$can('item_category.manage')
    },
    canViewItems() {
      return canViewItemList(this.$can)
    },
    canViewSuppliers() {
      return this.$can('master.supplier') || this.$can('master.supplier.view')
    }
  },
  watch: {
    'pageRoute.query.management_scope'(scope) {
      if (this.embedded) return
      if (validScope(scope) === this.query.management_scope) return
      this.query.management_scope = validScope(scope)
      this.changeManagementScope()
    }
  },
  created() {
    this.initialize()
  },
  beforeDestroy() {
    // 弹窗重开会创建新实例；使旧请求失效，避免旧树、详情或编号进入下一次维护。
    this.isDisposed = true
    this.treeLoadVersion++
    this.listLoadVersion++
    this.selectionVersion++
    this.drawerVisible = false
    this.closeForm()
  },
  methods: {
    categoryScope(row = {}) {
      const known = this.flatRows.find(value => Number(value.id) === Number(row.id))
      return validScope(row.management_scope) || validScope(known?.management_scope)
        || validScope(this.query.management_scope) || materialRecordScope(known || row)
    },
    scopeName(row) { return materialScopeLabel(this.categoryScope(row)) },
    scopeParams(scope) { return validScope(scope) ? { management_scope: scope } : {} },
    scopeVisible(scope) { return !this.query.management_scope || this.query.management_scope === scope },
    async initialize() {
      if (await this.loadTree() === false) return
      const current = this.flatRows.find(row => Number(row.id) === Number(this.selected.id))
      if (current) await this.selectCategory(current)
      else {
        this.selected = {}
        await this.loadChildren()
      }
    },
    async loadTree(scope = this.query.management_scope) {
      if (this.isDisposed) return false
      const version = ++this.treeLoadVersion
      const filterScope = this.query.management_scope
      try {
        const { data } = await getItemCategoryTree(this.scopeParams(scope))
        if (version !== this.treeLoadVersion || filterScope !== this.query.management_scope) return false
        const rows = data.data || []
        if (scope) {
          this.scopeTrees = { ...this.scopeTrees, [scope]: rows }
          this.loadedScopes = { ...this.loadedScopes, [scope]: true }
        } else {
          this.scopeTrees = {
            factory: rows.filter(row => this.categoryScope(row) === 'factory'),
            office: rows.filter(row => this.categoryScope(row) === 'office')
          }
          this.loadedScopes = { factory: true, office: true }
        }
        // 合并入口只重载被维护的范围，避免覆盖另一范围仍在使用的层级状态。
        if (!filterScope && scope) {
          this.tree = [...this.tree.filter(row => this.categoryScope(row) !== scope), ...rows]
            .sort((a, b) => Number(a.sort_order || 0) - Number(b.sort_order || 0) || Number(a.id) - Number(b.id))
        } else if (!scope || scope === filterScope) this.tree = rows
        return true
      } catch (e) {
        if (version === this.treeLoadVersion) this.$message.error(e.userMessage || '物料分类树加载失败')
        return false
      }
    },
    async loadChildren() {
      if (this.isDisposed) return
      const version = ++this.listLoadVersion
      this.loading = true
      const params = { ...this.query }
      if (!params.management_scope) delete params.management_scope
      if (this.selected.id) {
        params.parent_id = this.selected.id
        params.management_scope = this.categoryScope(this.selected)
      } else params.root_only = 1
      try {
        const { data } = await listItemCategories(params)
        if (version !== this.listLoadVersion) return
        this.rows = data.data || []
        this.total = data.total || 0
      } catch (e) {
        if (version === this.listLoadVersion) this.$message.error(e.userMessage || '类目列表加载失败')
      } finally {
        if (version === this.listLoadVersion) this.loading = false
      }
    },
    async selectCategory(row) {
      if (this.isDisposed) return
      const version = ++this.selectionVersion
      const scope = this.categoryScope(row)
      const filterScope = this.query.management_scope
      try {
        const { data } = await getItemCategory(row.id, this.scopeParams(scope))
        if (version !== this.selectionVersion || filterScope !== this.query.management_scope || !this.scopeVisible(scope)) return
        this.selected = { ...row, ...(data.data || {}), management_scope: scope }
        this.query.page = 1
        await this.loadChildren()
        this.$refs.categoryTree && this.$refs.categoryTree.setCurrentKey(row.id)
      } catch (e) {
        if (version === this.selectionVersion) this.$message.error(e.userMessage || '类目详情加载失败')
      }
    },
    async changeManagementScope() {
      this.query.management_scope = validScope(this.query.management_scope)
      this.query.page = 1
      this.selected = {}
      this.rows = []
      this.total = 0
      this.selectionVersion++
      this.listLoadVersion++
      if (await this.loadTree() !== false) await this.loadChildren()
    },
    search() {
      this.query.page = 1
      return this.loadChildren()
    },
    reset() {
      this.query = { management_scope: '', keyword: '', status: '', page: 1, per_page: 10 }
      this.treeKeyword = ''
      return this.changeManagementScope()
    },
    filterTree(value) {
      this.$refs.categoryTree && this.$refs.categoryTree.filter(value)
    },
    filterNode(value, data) {
      if (!value) return true
      const q = String(value).toLowerCase()
      return (String(data.category_code) + data.category_name + data.full_path).toLowerCase().includes(q)
    },
    async ensureParentOptions(scope) {
      if (this.isDisposed) return
      if (this.loadedScopes[scope]) return
      try {
        const { data } = await getItemCategoryTree(this.scopeParams(scope))
        if (this.isDisposed) return
        this.scopeTrees = { ...this.scopeTrees, [scope]: data.data || [] }
        this.loadedScopes = { ...this.loadedScopes, [scope]: true }
      } catch (e) {
        if (!this.isDisposed) this.$message.error(e.userMessage || '上级类目加载失败')
      }
    },
    async openCreate(parent) {
      const scope = parent ? this.categoryScope(parent) : validScope(this.query.management_scope) || 'factory'
      this.form = { ...emptyForm(), management_scope: scope, parent_id: parent?.id || null }
      this.lockedFormScope = scope
      this.drawerVisible = true
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
      await Promise.all([this.ensureParentOptions(scope), this.generateNumber()])
    },
    async openEdit(row) {
      this.numberVersion++
      this.reservation = null
      this.numberLoading = false
      const scope = this.categoryScope(row)
      this.form = { ...emptyForm(), ...row, management_scope: scope }
      this.lockedFormScope = scope
      this.drawerVisible = true
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
      await this.ensureParentOptions(scope)
    },
    async changeFormScope(scope) {
      if (this.formScopeLocked) {
        this.form.management_scope = this.lockedFormScope
        return
      }
      this.form.management_scope = validScope(scope) || 'factory'
      if (this.form.management_scope !== 'factory') this.form.is_default_packing_material_category = false
      this.form.parent_id = null
      this.lockedFormScope = this.form.management_scope
      await Promise.all([this.ensureParentOptions(this.form.management_scope), this.generateNumber()])
    },
    changeParent(id) {
      const parent = this.parentOptions.find(row => Number(row.id) === Number(id))
      this.form.parent_id = parent?.id || null
      if (parent) this.form.management_scope = this.categoryScope(parent)
      this.lockedFormScope = this.form.management_scope
    },
    async generateNumber(fresh = false) {
      if (this.isDisposed || !this.drawerVisible) return
      const version = ++this.numberVersion
      const scope = this.form.management_scope
      if (fresh) clearCreatePageReservation(this.reservation)
      this.reservation = null
      this.form.category_code = ''
      this.numberLoading = true
      try {
        const candidate = await reserveForCreatePage('item_category', materialCategoryPath(scope) + '#create:' + scope)
        if (version !== this.numberVersion || !this.drawerVisible || scope !== this.form.management_scope || this.isDisposed) {
          return
        }
        this.reservation = candidate
        this.form.category_code = candidate.document_no
      } catch (e) {
        if (version === this.numberVersion) this.$message.error(e.userMessage || '物料分类编号生成失败')
      } finally {
        if (version === this.numberVersion) this.numberLoading = false
      }
    },
    closeForm() {
      this.numberVersion++
      this.reservation = null
      this.numberLoading = false
    },
    beforeCloseForm(done) {
      if (this.saving) {
        this.$message.warning('分类正在保存，请稍后关闭')
        return
      }
      done()
    },
    save() {
      if (this.saving || this.isDisposed) return
      return this.$refs.form.validate(async valid => {
        if (!valid || this.isDisposed || this.saving) return
        this.saving = true
        const payload = { ...this.form }
        const scope = payload.management_scope
        // 预占凭据仅用于创建；新建后选中同一行再编辑时也不能带入更新请求。
        if (payload.id) {
          delete payload.reservation_token
          delete payload.creation_session_id
        } else if (this.reservation) {
          payload.reservation_token = this.reservation.reservation_token
          payload.creation_session_id = this.reservation.creation_session_id
        }
        try {
          const { data } = await saveItemCategory(payload, this.scopeParams(scope))
          if (!payload.id) clearCreatePageReservation(this.reservation)
          delete payload.reservation_token
          delete payload.creation_session_id
          if (this.isDisposed) return
          this.$message.success('物料分类保存成功')
          this.drawerVisible = false
          if (!this.scopeVisible(scope)) this.query.management_scope = scope
          await this.loadTree(scope)
          await this.selectCategory({ ...payload, ...(data?.data || {}), management_scope: scope })
          this.$emit('changed', { management_scope: scope, id: data?.data?.id || payload.id, action: 'saved' })
        } catch (e) {
          if (this.isDisposed) return
          const errors = e.response?.data?.errors || {}
          if (!payload.id && (errors.category_code || errors.reservation_token || errors.creation_session_id)) {
            await this.refreshGeneratedNumber(e)
            return
          }
          this.$message.error(e.userMessage || '保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async refreshGeneratedNumber(error) {
      if (this.isDisposed) return
      await this.generateNumber(true)
      if (!this.reservation) return
      const first = Object.values(error.response?.data?.errors || {})[0]
      this.$message.error((Array.isArray(first) ? first[0] : first || '编号冲突') + '，系统已刷新编号，请重新确认保存。')
    },
    async toggleStatus(row) {
      if (this.saving || this.isDisposed) return
      const enabling = row.status !== 'enabled'
      const scope = this.categoryScope(row)
      this.saving = true
      try {
        await this.$confirm(
          enabling ? '启用前系统会检查全部上级类目，确认继续？' : '停用前系统会检查启用的子类目；历史物料与供应商关系不会删除。',
          enabling ? '启用类目' : '停用类目',
          { type: 'warning' }
        )
        if (this.isDisposed) return
        await (enabling ? enableItemCategory : disableItemCategory)(row.id, this.scopeParams(scope))
        if (this.isDisposed) return
        this.$message.success(enabling ? '类目已启用' : '类目已停用')
        await this.loadTree(scope)
        if (this.scopeVisible(scope)) await this.selectCategory({ ...row, management_scope: scope })
        this.$emit('changed', { management_scope: scope, id: row.id, action: enabling ? 'enabled' : 'disabled' })
      } catch (e) {
        if (!this.isDisposed && e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '操作失败')
      } finally {
        this.saving = false
      }
    },
    async deleteCategory(row) {
      if (this.saving || this.isDisposed) return
      const scope = this.categoryScope(row)
      this.saving = true
      try {
        await this.$confirm(
          '确认删除物料分类 ' + row.category_code + ' / ' + row.category_name + '？仅无子类目且未被物料或供应商引用的停用类目可以删除。',
          '删除类目',
          { type: 'warning', confirmButtonText: '确认删除' }
        )
        if (this.isDisposed) return
        await deleteItemCategory(row.id, this.scopeParams(scope))
        if (this.isDisposed) return
        this.$message.success('物料分类已删除')
        await this.loadTree(scope)
        if (this.scopeVisible(scope) && (!this.selected.id || this.categoryScope(this.selected) === scope)) {
          const current = this.flatRows.find(value => Number(value.id) === Number(this.selected.id))
          if (current) await this.selectCategory(current)
          else {
            this.selected = {}
            await this.loadChildren()
          }
        }
        this.$emit('changed', { management_scope: scope, id: row.id, action: 'deleted' })
      } catch (e) {
        if (!this.isDisposed && e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '类目删除失败')
      } finally {
        this.saving = false
      }
    },
    parentName(id) {
      const rows = [...this.flatRows, ...flattenCategories(this.scopeTrees[this.form.management_scope])]
      return (rows.find(row => Number(row.id) === Number(id)) || {}).category_name || '-'
    },
    goItems(row = this.selected) {
      if (!this.canViewItems) return
      const scope = this.categoryScope(row)
      if (this.embedded) {
        this.$emit('select-items', { ...row, management_scope: scope })
        return
      }
      this.$router.push({ path: materialListPath(scope), query: { category_id: row.id, management_scope: scope } })
    },
    goSuppliers(row = this.selected) {
      if (!this.canViewSuppliers) return
      this.$router.push({ path: '/master/suppliers', query: { category_id: row.id } })
    },
    formatDate(v) {
      return v ? erpDateTime(v, 16) : '-'
    }
  }
}
</script>

<style scoped>
.category-page {
  position: relative;
  min-width: 0;
  min-height: calc(100vh - 52px);
  background: #f5f7fa;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  color: #1f2937;
  box-sizing: border-box;
}

.category-workspace {
  padding: 16px 20px 30px;
}

.category-page.is-embedded {
  min-height: 0;
  background: transparent;
}

.is-embedded .category-workspace {
  padding: 0;
}

/* 高清等宽数字与编码字体规范 */
.code-mono {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif !important;
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  letter-spacing: 0.5px;
}

/* 页面头部 */
.page-head {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 14px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
  max-width: 100%;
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
  min-width: 0;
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

.selected-tag {
  height: auto;
  max-width: 100%;
  line-height: 20px;
  white-space: normal;
  overflow-wrap: anywhere;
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

.btn-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}

.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 全局统一页面提示条 */
.erp-page-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 14px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #00763f;
  font-size: 13px;
  line-height: 1.5;
  margin-bottom: 14px;
}

.erp-page-tip i {
  font-size: 15px;
  color: #008b4b;
  flex-shrink: 0;
}

/* 顶部筛选与检索栏 */
.filter-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  margin-bottom: 14px;
  flex-wrap: wrap;
  gap: 12px;
}

.filter-inputs {
  display: flex;
  align-items: center;
  gap: 16px;
  flex-wrap: wrap;
}

.filter-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-label {
  font-size: 13px;
  font-weight: 600;
  color: #4b5563;
  white-space: nowrap;
}

.filter-item .el-input {
  width: 220px;
}

.status-select {
  width: 130px;
}

.scope-select {
  width: 140px;
  min-width: 0;
}

.scope-tag {
  flex-shrink: 0;
  white-space: nowrap;
}

.filter-actions {
  display: flex;
  gap: 8px;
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
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #4b5563 !important;
}

.btn-theme-reset:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

.filter-quick-info {
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: 12px;
  color: #6b7280;
}

.path-hint {
  display: flex;
  align-items: center;
  gap: 6px;
}

.path-hint strong {
  color: #111827;
}

/* 核心工作区两列网格 */
.content-grid {
  display: grid;
  grid-template-columns: 290px minmax(0, 1fr);
  gap: 14px;
  align-items: start;
}

/* 通用卡片容器 */
.tree-card,
.detail-card,
.children-card {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  overflow: hidden;
  box-sizing: border-box;
}

.card-header {
  flex-wrap: wrap;
  gap: 8px;
  padding: 12px 16px;
  background: #fafbfc;
  border-bottom: 1px solid #edf1f5;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.header-main {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  align-items: center;
  gap: 8px;
}

.card-icon-badge {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  background: #f0fdf4;
  color: #008b4b;
  display: grid;
  place-items: center;
  font-size: 15px;
  flex-shrink: 0;
}

.card-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #111827;
}

.card-subtitle {
  font-size: 12px;
  color: #6b7280;
}

/* 左侧类目树卡片 */
.tree-card {
  display: flex;
  flex-direction: column;
}

.btn-refresh-tree {
  color: #008b4b !important;
  font-size: 12px;
  padding: 0;
}

.tree-search-wrap {
  padding: 10px 14px;
  border-bottom: 1px solid #f3f4f6;
  background: #ffffff;
}

.tree-scroll-container {
  padding: 8px 10px 16px;
  max-height: 680px;
  overflow-y: auto;
}

/* 树节点样式定制 */
.custom-tree-node {
  display: flex;
  min-width: 0;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding-right: 8px;
  font-size: 13px;
  border-radius: 4px;
}

.node-main {
  display: flex;
  align-items: center;
  gap: 6px;
  overflow: hidden;
}

.folder-icon {
  color: #64748b;
  font-size: 15px;
}

.leaf-icon {
  color: #008b4b;
  font-size: 14px;
}

.node-name {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 150px;
  color: #374151;
}

.node-badges {
  display: flex;
  align-items: center;
  gap: 4px;
}

.count-badge {
  background: #f0fdf4;
  color: #00763f;
  border: 1px solid #bbf7d0;
  font-size: 10px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 10px;
  font-family: tabular-nums, sans-serif;
}

.disabled-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #ef4444;
}

.tree-scroll-container ::v-deep .el-tree-node__content {
  height: 32px;
  border-radius: 4px;
}

.tree-scroll-container ::v-deep .el-tree-node.is-current > .el-tree-node__content {
  background-color: #f0fdf4 !important;
  color: #008b4b !important;
  font-weight: 600;
}

.tree-scroll-container ::v-deep .el-tree-node.is-current > .el-tree-node__content .node-name {
  color: #008b4b;
}

/* 右侧详情列 */
.detail-column {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}

/* 当前选中类目卡片 */
.detail-card {
  padding: 16px 20px;
}

.detail-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  border-bottom: 1px solid #edf1f5;
  padding-bottom: 14px;
  flex-wrap: wrap;
  gap: 10px;
}

.title-with-badge {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.detail-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #111827;
}

.code-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  padding: 2px 8px;
  border-radius: 4px;
  color: #00763f;
  font-size: 12px;
}

.path-breadcrumb {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  font-size: 12px;
  color: #6b7280;
}

.detail-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

/* 元属性网格 */
.meta-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px 18px;
  padding-top: 14px;
}

.meta-item {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.meta-item.col-span-full {
  grid-column: 1 / -1;
}

.meta-label {
  font-size: 12px;
  color: #6b7280;
  font-weight: 500;
}

.meta-val {
  font-size: 13px;
  font-weight: 600;
  color: #1f2937;
}

.meta-val.text-muted {
  font-weight: 500;
  color: #6b7280;
}

.meta-val.text-desc {
  font-weight: normal;
  color: #4b5563;
  line-height: 1.5;
}

/* 统计指标卡片行 */
.stat-row {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
}

.stat-card {
  min-width: 0;
  position: relative;
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 14px 18px;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  transition: all 0.2s ease;
  box-sizing: border-box;
}

.stat-card.linkable {
  cursor: pointer;
}

.stat-card.linkable:hover {
  border-color: #008b4b;
  box-shadow: 0 4px 12px rgba(0, 139, 75, 0.08);
  transform: translateY(-1px);
}

.stat-icon-box {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  display: grid;
  place-items: center;
  font-size: 22px;
  flex-shrink: 0;
}

.item-icon,
.supplier-icon {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}

.child-icon {
  background: #f8fafc;
  color: #64748b;
  border: 1px solid #e2e8f0;
}

.stat-info {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  gap: 3px;
  flex: 1;
}

.stat-label {
  font-size: 12px;
  color: #6b7280;
  font-weight: 500;
}

.stat-value-row {
  flex-wrap: wrap;
  display: flex;
  align-items: baseline;
  gap: 6px;
}

.stat-number {
  font-size: 22px;
  font-weight: 700;
  color: #111827;
}

.stat-unit {
  font-size: 12px;
  color: #9ca3af;
}

.stat-arrow {
  color: #9ca3af;
  font-size: 14px;
  transition: transform 0.2s ease;
}

.stat-card.linkable:hover .stat-arrow {
  color: #008b4b;
  transform: translateX(3px);
}

/* 下级类目表格卡片 */
.children-card {
  display: flex;
  flex-direction: column;
}

.table-container {
  min-width: 0;
  overflow-x: auto;
}

.category-data-table ::v-deep .cell {
  padding-inline: 6px;
}

.category-data-table ::v-deep .el-table__body tr.current-row > td.el-table__cell {
  background-color: #f0fdf4;
}

.category-data-table ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}

.category-page .el-tag.el-tag--success {
  color: #008b4b;
  border-color: #bbf7d0;
}

.category-code-badge {
  display: inline-flex;
  max-width: 100%;
  overflow-wrap: anywhere;
  align-items: center;
  gap: 4px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 2px 7px;
  border-radius: 4px;
  color: #334155;
  font-size: 12px;
}

.category-name-cell {
  display: flex;
  min-width: 0;
  overflow-wrap: anywhere;
  align-items: center;
  gap: 8px;
  color: #1e293b;
}

.sub-count-tag {
  display: inline-block;
  padding: 2px 8px;
  background: #f1f5f9;
  border-radius: 10px;
  color: #475569;
  font-size: 11px;
  font-weight: 600;
}

.text-link-green {
  color: #008b4b !important;
  font-weight: 600;
  padding: 0 !important;
}

.text-theme-btn {
  color: #008b4b !important;
  font-weight: 600;
}

.row-actions {
  display: flex;
  justify-content: center;
  gap: 10px;
}

.text-muted {
  color: #9ca3af;
}

.pager-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding: 12px 18px;
  background: #ffffff;
  border-top: 1px solid #edf1f5;
}

.total-text {
  font-size: 13px;
  color: #6b7280;
}

/* 居中规范弹窗样式 */
.category-dialog ::v-deep .el-dialog {
  border-radius: 8px;
  overflow: hidden;
  width: min(580px, calc(100vw - 24px)) !important;
  max-height: 85vh;
  display: flex;
  flex-direction: column;
}

.category-dialog ::v-deep .el-dialog__header {
  padding: 16px 20px;
  background: #fafbfc;
  border-bottom: 1px solid #edf1f5;
}

.category-dialog ::v-deep .el-dialog__title {
  font-size: 16px;
  font-weight: 700;
  color: #111827;
}

.category-dialog ::v-deep .el-dialog__body {
  padding: 18px 22px 10px;
  overflow-y: auto;
  min-height: 0;
}

.category-dialog ::v-deep .el-dialog__header,
.category-dialog ::v-deep .el-dialog__footer {
  flex-shrink: 0;
}

.category-dialog ::v-deep .el-dialog__footer {
  padding: 12px 20px;
  border-top: 1px solid #edf1f5;
  background: #fafbfc;
}

.dialog-subtitle-chip {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #00763f;
  font-size: 13px;
  font-weight: 500;
  margin-bottom: 16px;
}

.dialog-form {
  display: flex;
  flex-direction: column;
}

.dialog-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.packing-default-setting {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
}

.packing-default-setting .el-switch {
  flex: none;
}

.packing-default-setting span {
  min-width: 0;
  overflow-wrap: anywhere;
}

.full-width {
  width: 100%;
}

.dialog-radio-group {
  width: 100%;
  display: flex;
}

.dialog-radio-group ::v-deep .el-radio-button {
  flex: 1;
}

.dialog-radio-group ::v-deep .el-radio-button__inner {
  width: 100%;
  padding: 9px 12px;
  text-align: center;
}

.dialog-radio-group ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

.dialog-radio-group ::v-deep .el-radio-button:focus:not(.is-focus):not(:active):not(.is-disabled) {
  box-shadow: 0 0 0 2px #008b4b;
}

.dialog-form ::v-deep .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover {
  color: #008b4b;
}

.dialog-form ::v-deep .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}

.dialog-alert-note {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  padding: 9px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.45;
  margin-top: 8px;
}

.dialog-alert-note i {
  color: #008b4b;
  margin-top: 2px;
  flex-shrink: 0;
}

.btn-dialog-save {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 600;
}

.btn-dialog-save:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 响应式断点适配规则 */
@media (max-width: 1366px) {
  .meta-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 1180px) {
  .content-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .tree-scroll-container {
    max-height: min(24vh, 220px);
  }
  .node-name {
    max-width: none;
  }
  .stat-row {
    grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr));
  }
}

@media (max-width: 768px) {
  .category-workspace {
    padding: 12px;
  }
  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
  }
  .head-actions {
    width: 100%;
    display: flex;
    gap: 8px;
  }
  .head-actions .el-button {
    flex: 1;
  }
  .filter-card {
    flex-direction: column;
    align-items: flex-start;
  }
  .filter-inputs {
    width: 100%;
    flex-direction: column;
    align-items: stretch;
  }
  .filter-item {
    width: 100%;
  }
  .filter-item .el-input,
  .scope-select,
  .status-select {
    width: 100%;
    min-width: 0;
  }
  .filter-actions {
    width: 100%;
    justify-content: flex-end;
  }
  .detail-head {
    flex-direction: column;
  }
  .detail-actions {
    width: 100%;
    justify-content: flex-start;
  }
  .dialog-grid-2 {
    grid-template-columns: 1fr;
  }
}
</style>
