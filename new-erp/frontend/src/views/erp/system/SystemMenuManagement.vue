<template>
  <div class="system-menu-page" v-loading="loading">
    <!-- 页面全局头部卡片：白底圆角独立卡片 (100% 对齐主数据中心 / SkuList.vue 风格) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-menu" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">菜单管理</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">
              共 {{ stats.all }} 项权限/菜单
            </el-tag>
            <el-tag
              v-if="activeFilterTag"
              size="small"
              type="info"
              effect="plain"
              closable
              class="head-tag filter-status-tag"
              @close="clearFilterTag"
            >
              {{ activeFilterTag }}
            </el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button v-if="canSave" size="small" icon="el-icon-collection-tag" class="btn-refresh" @click="openGroupManager()">导航分组管理</el-button>
        <el-button
          v-if="canSave"
          size="small"
          type="success"
          icon="el-icon-plus"
          class="btn-theme-create"
          @click="openAddRoot"
        >
          新增一级模块
        </el-button>
      </div>
    </header>

    <!-- 全局统一页面业务提示条 -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>完整呈现 ERP 菜单与按钮的三级 RBAC 权限树（一级模块 → 业务菜单 → 按钮操作），结构与系统导航实时对齐并支持按角色分配权限。</span>
    </div>

    <!-- 顶部概览指标卡片 (100% 对齐主数据中心风格，支持即时点击联动筛选) -->
    <section class="metric-overview-grid">
      <div
        class="metric-card metric-all"
        :class="{ active: filterType === 'all' && !keyword }"
        title="点击查看全部权限节点"
        @click="switchFilter('all')"
      >
        <div class="metric-icon-box"><i class="el-icon-s-grid" /></div>
        <div class="metric-info">
          <span class="metric-label">全部权限节点</span>
          <strong class="metric-val code-mono">{{ stats.all }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-menu"
        :class="{ active: filterType === 'menu' }"
        title="点击筛选业务功能菜单"
        @click="switchFilter('menu')"
      >
        <div class="metric-icon-box"><i class="el-icon-menu" /></div>
        <div class="metric-info">
          <span class="metric-label">业务功能菜单</span>
          <strong class="metric-val code-mono">{{ stats.menu }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-button"
        :class="{ active: filterType === 'button' }"
        title="点击筛选操作按钮权限"
        @click="switchFilter('button')"
      >
        <div class="metric-icon-box"><i class="el-icon-mouse" /></div>
        <div class="metric-info">
          <span class="metric-label">按钮操作权限</span>
          <strong class="metric-val code-mono">{{ stats.button }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-disabled"
        :class="{ active: filterType === 'disabled' }"
        title="点击筛选已停用节点"
        @click="switchFilter('disabled')"
      >
        <div class="metric-icon-box"><i class="el-icon-circle-close" /></div>
        <div class="metric-info">
          <span class="metric-label">已停用节点</span>
          <strong class="metric-val code-mono">{{ stats.disabled }}</strong>
        </div>
      </div>
    </section>

    <!-- 主工作台卡片：包含筛选工具栏、树形表格与选中详情 -->
    <section class="table-container-card">
      <div class="filter-toolbar">
        <div class="toolbar-left">
          <el-input
            v-model="keyword"
            clearable
            size="small"
            prefix-icon="el-icon-search"
            placeholder="搜索名称、权限码或路由"
            title="可搜索名称、权限码、路由、分组和备注"
            class="filter-input-search"
            @input="searchLater"
            @keyup.enter.native="reload"
          />
          <el-radio-group v-model="filterType" size="small" class="type-filter-group" @change="reload">
            <el-radio-button label="all">全部 ({{ stats.all }})</el-radio-button>
            <el-radio-button label="menu">菜单 ({{ stats.menu }})</el-radio-button>
            <el-radio-button label="button">按钮 ({{ stats.button }})</el-radio-button>
            <el-radio-button label="disabled">停用 ({{ stats.disabled }})</el-radio-button>
          </el-radio-group>
        </div>

        <div class="toolbar-right">
          <el-button size="small" class="btn-default" icon="el-icon-sort" @click="toggleExpandAll">
            {{ isAllExpanded ? '折叠全部' : '展开全部' }}
          </el-button>
        </div>
      </div>

      <!-- 权限树与节点详情双栏工作台 -->
      <div class="menu-workbench">
        <section class="permission-main">
          <el-table
            ref="menuTable"
            :data="menuTree"
            row-key="id"
            border
            :default-expand-all="isAllExpanded"
            highlight-current-row
            :tree-props="{ children: 'children' }"
            size="small"
            class="menu-tree-table erp-page-table"
            @row-click="selectPermission"
          >
            <el-table-column label="菜单 / 按钮名称与图标" min-width="192">
              <template slot-scope="{ row }">
                <div class="node-info">
                  <div class="perm-node-cell" :class="`level-${nodeLevel(row)}`">
                    <i :class="iconFor(row)" class="node-icon" />
                    <span class="node-name">{{ row.name }}</span>
                    <span v-if="!row.parent_id" class="badge-tag badge-dark">模块</span>
                    <span v-else-if="row.type === 'menu'" class="badge-tag badge-green">菜单</span>
                    <span v-else-if="row.type === 'button'" class="badge-tag badge-teal">按钮</span>
                    <span v-else class="badge-tag badge-orange">接口</span>
                  </div>
                  <small v-if="row.icon" class="node-icon-name code-mono">{{ row.icon }}</small>
                </div>
              </template>
            </el-table-column>

            <el-table-column prop="code" label="权限标识码 / 路由地址" min-width="176">
              <template slot-scope="{ row }">
                <code class="perm-code-tag" :title="row.code">{{ row.code || '-' }}</code>
                <span v-if="row.path" class="path-text">{{ row.path }}</span>
              </template>
            </el-table-column>

            <el-table-column prop="sort" label="排序" width="60" align="center" />

            <el-table-column label="状态" width="68" align="center">
              <template slot-scope="{ row }">
                <span class="status-pill" :class="row.enabled ? 'enabled' : 'disabled'">
                  {{ row.enabled ? '启用' : '停用' }}
                </span>
              </template>
            </el-table-column>

            <el-table-column v-if="canSave" label="操作" width="154" align="center">
              <template slot-scope="{ row }">
                <el-button type="text" size="small" class="theme-btn-link" icon="el-icon-edit" @click.stop="openPermission(row)">编辑</el-button>
                
                <!-- 一级模块：支持快捷添加二级菜单 -->
                <el-button
                  v-if="!row.parent_id"
                  type="text"
                  size="small"
                  class="action-add-link"
                  icon="el-icon-plus"
                  @click.stop="openAddChildMenu(row)"
                >
                  加菜单
                </el-button>

                <!-- 二级业务菜单：支持快捷添加三级操作按钮 -->
                <el-button
                  v-if="row.type === 'menu' && row.parent_id"
                  type="text"
                  size="small"
                  class="action-add-link"
                  icon="el-icon-mouse"
                  @click.stop="openAddButton(row)"
                >
                  加按钮
                </el-button>
              </template>
            </el-table-column>
          </el-table>
          <el-pagination
            class="menu-pagination"
            background
            layout="total, sizes, prev, pager, next, jumper"
            :page-sizes="[10, 20, 50, 100]"
            :page-size="pageSize"
            :current-page="page"
            :total="total"
            @size-change="changePageSize"
            @current-change="changePage"
          />
        </section>

        <!-- 选中权限节点详情展示卡片 -->
        <aside class="permission-detail">
          <template v-if="selected">
            <div class="detail-card-head">
              <div class="selected-icon-box">
                <i :class="iconFor(selected)" />
              </div>
              <div class="selected-title-info">
                <strong>{{ selected.name }}</strong>
                <code class="perm-code-tag">{{ selected.code }}</code>
              </div>
            </div>

            <dl class="detail-dl">
              <dt>所属上级</dt><dd>{{ parentName(selected) }}</dd>
              <dt>节点类型</dt><dd><span class="node-type-badge">{{ typeText(selected.type) }}</span></dd>
              <dt v-if="selected.type === 'menu' && selected.parent_id && selected.path">所属分组</dt>
              <dd v-if="selected.type === 'menu' && selected.parent_id && selected.path">{{ effectiveGroupName(selected) || '未分组' }}</dd>
              <dt>路由地址</dt><dd class="code-mono">{{ selected.path || '-' }}</dd>
              <dt>备注</dt><dd>{{ selected.remark || '-' }}</dd>
              <dt>图标类名</dt><dd>{{ selected.icon || '-' }}</dd>
              <dt>显示排序</dt><dd>{{ selected.sort || 0 }}</dd>
              <dt>当前状态</dt>
              <dd>
                <span class="status-pill" :class="selected.enabled ? 'enabled' : 'disabled'">
                  {{ selected.enabled ? '启用' : '停用' }}
                </span>
              </dd>
            </dl>

            <div v-if="canSave" class="detail-action-wrap">
              <el-button size="small" type="success" icon="el-icon-edit" class="btn-edit-node" @click="openPermission(selected)">
                编辑此节点
              </el-button>
            </div>

            <section v-if="selected.type === 'button'" class="detail-desc-box">
              <h3>按钮权限说明</h3>
              <p>该权限控制上级菜单「{{ parentName(selected) }}」中的对应操作。</p>
            </section>
            <section v-else-if="!selected.parent_id" class="detail-desc-box">
              <h3>一级模块说明</h3>
              <p>一级模块对应系统左侧主导航分组，包含其下属的所有业务功能菜单。</p>
            </section>
            <section v-else class="detail-desc-box">
              <h3>业务菜单说明</h3>
              <p>业务菜单对应实际页面路由入口，下辖各个业务操作按钮权限。</p>
            </section>
          </template>
          <div v-else class="empty-panel">
            <i class="el-icon-mouse" />
            <span>点击左侧表格中的行查看详细信息与权限绑定</span>
          </div>
        </aside>
      </div>
    </section>

    <!-- 弹窗式编辑 / 新增 (严格遵循 2026-09-24 居中弹窗规范，全面替代旧版 el-drawer 抽屉) -->
    <el-dialog
      :visible.sync="dialogVisible"
      :title="editForm.id ? '编辑权限节点' : '新增权限节点'"
      width="640px"
      top="6vh"
      custom-class="erp-themed-dialog system-management-dialog"
      :close-on-click-modal="false"
      append-to-body
    >
      <div class="dialog-header-banner">
        <div class="dialog-banner-icon">
          <i :class="editForm.id ? 'el-icon-edit-outline' : 'el-icon-circle-plus-outline'" />
        </div>
        <div class="dialog-banner-text">
          <span class="dialog-banner-title">{{ editForm.id ? '编辑权限节点' : '新增权限节点' }}</span>
          <span class="dialog-banner-desc">配置三级 RBAC 权限（一级模块 / 业务菜单 / 操作按钮），绑定系统导航与操作拦截。</span>
        </div>
      </div>

      <el-form class="dialog-form" label-width="96px" size="small">
        <el-form-item label="节点类型" required>
          <el-radio-group v-model="editForm.type" @change="onTypeChange">
            <el-radio label="menu">菜单 / 模块</el-radio>
            <el-radio label="button">按钮权限</el-radio>
            <el-radio label="api">接口权限</el-radio>
          </el-radio-group>
        </el-form-item>

        <el-form-item label="所属上级">
          <el-select v-model="editForm.parent_id" clearable filterable placeholder="无（作为一级模块）" style="width: 100%;">
            <el-option
              v-for="item in parentCandidates"
              :key="item.id"
              :label="`${item.name} (${item.code})`"
              :value="item.id"
            />
          </el-select>
        </el-form-item>

        <!-- 按钮快捷预设 -->
        <el-form-item v-if="editForm.type === 'button' && !isBuiltinPermission" label="快捷常用动作">
          <div class="quick-btn-tags">
            <el-tag
              v-for="btn in presetButtons"
              :key="btn.action"
              size="small"
              class="quick-tag"
              @click="applyPresetButton(btn)"
            >
              {{ btn.name }} ({{ btn.action }})
            </el-tag>
          </div>
        </el-form-item>

        <div class="form-grid-row">
          <el-form-item label="权限名称" required>
            <el-input v-model.trim="editForm.name" placeholder="例如：采购订单新增 / 销售管理" />
          </el-form-item>

          <el-form-item label="权限标识码" required>
            <el-input
              v-model.trim="editForm.code"
              :readonly="isBuiltinPermission"
              :suffix-icon="isBuiltinPermission ? 'el-icon-lock' : ''"
              :title="isBuiltinPermission ? '系统内置权限的标识码不可修改' : ''"
              placeholder="例如：purchase.order.create"
            />
          </el-form-item>
        </div>

        <el-form-item v-if="editForm.type === 'menu'" label="路由地址">
          <el-input v-model.trim="editForm.path" maxlength="200" placeholder="/purchase/orders 或 https://example.com" />
          <div class="field-note">站内地址以 / 开头，可带参数，如 /master/items?tab=a。HTTP 和 HTTPS 外链在新标签页打开。</div>
        </el-form-item>

        <el-form-item v-if="editForm.type === 'menu' && editForm.parent_id && (editForm.path || !editForm.id)" label="左侧导航分组">
          <el-select
            v-model="editForm.group_input"
            filterable
            allow-create
            default-first-option
            clearable
            placeholder="选择已有分组或直接输入新分组名称（清空不分组）"
            style="width: 100%;"
          >
            <el-option
              v-for="gName in groupOptionsForParent(editForm.parent_id)"
              :key="gName"
              :label="gName"
              :value="gName"
            />
          </el-select>
        </el-form-item>

        <el-form-item :label="editForm.type === 'menu' ? '菜单备注' : '节点备注'">
          <el-input v-model.trim="editForm.remark" type="textarea" :rows="2" placeholder="选填，仅用于管理，不显示在导航栏" />
        </el-form-item>

        <div class="form-grid-row">
          <el-form-item label="图标类名">
            <el-input v-model.trim="editForm.icon" placeholder="例如：el-icon-shopping-cart-2" />
          </el-form-item>

          <el-form-item label="排序权重">
            <el-input-number v-model="editForm.sort" :min="0" :max="9999" controls-position="right" style="width: 100%;" />
          </el-form-item>
        </div>

        <el-form-item label="是否启用">
          <el-switch v-model="editForm.enabled" active-color="#008b4b" />
        </el-form-item>
      </el-form>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-default" @click="dialogVisible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-submit" :loading="saving" @click="save">保存权限</el-button>
      </span>
    </el-dialog>

    <!-- 左侧导航不可点击分组管理弹窗 -->
    <el-dialog
      :visible.sync="groupDialogVisible"
      title="左侧导航分组管理"
      width="760px"
      top="5vh"
      custom-class="erp-themed-dialog system-management-dialog"
      :close-on-click-modal="false"
      append-to-body
    >
      <div class="group-manager-body">
        <div class="dialog-header-banner">
          <div class="dialog-banner-icon">
            <i class="el-icon-collection-tag" />
          </div>
          <div class="dialog-banner-text">
            <span class="dialog-banner-title">修改或新增左侧导航「不可点击分组名称」</span>
            <span class="dialog-banner-desc">直接修改下方分组名称、调整组内菜单或点击新增分组，保存后左侧导航栏实时生效并写入数据库。</span>
          </div>
        </div>

        <div class="gm-module-bar">
          <span class="gm-module-label">选择一级模块</span>
          <el-select
            v-model="groupManager.moduleId"
            size="small"
            filterable
            class="gm-module-select"
            @change="onGroupModuleChange"
          >
            <el-option
              v-for="mod in selectorModules"
              :key="mod.id"
              :label="`${mod.name} (${mod.code})`"
              :value="mod.id"
            />
          </el-select>
          <div class="gm-module-tools">
            <el-button
              v-if="hasSystemDefaultGroups"
              size="small"
              icon="el-icon-refresh-left"
              class="btn-default"
              @click="resetGroupsToDefault"
            >
              恢复默认分组
            </el-button>
            <el-button
              size="small"
              type="success"
              icon="el-icon-plus"
              class="btn-theme-submit"
              @click="addGroupCard"
            >
              新增导航分组
            </el-button>
          </div>
        </div>

        <div class="gm-groups-scroll">
          <div
            v-for="(grp, gIdx) in groupManager.groups"
            :key="grp.uid"
            class="group-editor-card"
          >
            <div class="group-card-head">
              <span class="group-index-badge">分组 {{ gIdx + 1 }}</span>
              <el-input
                v-model="grp.name"
                size="small"
                maxlength="120"
                placeholder="输入不可点击分组标题（例如：客户与商机 (CRM)）"
                class="group-name-input"
                @input="groupManager.restoreSystemDefault = false"
              />
              <div class="group-card-ops">
                <el-button
                  size="mini"
                  icon="el-icon-top"
                  title="上移分组"
                  :disabled="gIdx === 0"
                  @click="moveGroupCard(gIdx, -1)"
                />
                <el-button
                  size="mini"
                  icon="el-icon-bottom"
                  title="下移分组"
                  :disabled="gIdx === groupManager.groups.length - 1"
                  @click="moveGroupCard(gIdx, 1)"
                />
                <el-button
                  size="mini"
                  type="danger"
                  plain
                  icon="el-icon-delete"
                  title="删除该分组（组内菜单将改为未分组平铺，不会删除菜单）"
                  @click="removeGroupCard(gIdx)"
                />
              </div>
            </div>

            <div class="group-card-menus">
              <span class="group-menus-label">包含菜单</span>
              <el-select
                v-model="grp.menuIds"
                multiple
                filterable
                size="small"
                placeholder="选择要归入此分组的业务菜单..."
                class="group-menus-select"
                @change="onGroupMenuIdsChange(gIdx)"
              >
                <el-option
                  v-for="m in activeModuleLeafMenus"
                  :key="m.id"
                  :label="`${m.name}${m.path ? ' (' + m.path + ')' : ''}`"
                  :value="m.id"
                />
              </el-select>
            </div>
          </div>

          <div v-if="!groupManager.groups.length" class="gm-empty-groups">
            <i class="el-icon-folder-opened" />
            <span>当前模块暂无命名分组，所有菜单将平铺显示；可点击右上角「新增导航分组」创建。</span>
          </div>
        </div>

        <div class="gm-ungrouped-box">
          <div class="gm-ungrouped-title">
            <i class="el-icon-info" />
            <span>未归入上方分组的菜单（将平铺显示）：</span>
          </div>
          <div v-if="ungroupedModuleMenus.length" class="gm-ungrouped-tags">
            <el-tag
              v-for="m in ungroupedModuleMenus"
              :key="m.id"
              size="small"
              effect="plain"
              class="gm-ungrouped-tag"
            >
              {{ m.name }}
            </el-tag>
          </div>
          <span v-else class="gm-all-grouped-tip">当前模块全部有效菜单均已分配到上方分组中。</span>
        </div>
      </div>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-default" @click="groupDialogVisible = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-submit" :loading="groupSaving" @click="saveGroupManager">
          保存分组配置
        </el-button>
      </span>
    </el-dialog>
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { listPermissions, savePermission, sortPermissions } from '@/api/erp/rbac'
import { SECTION_GROUPS, UNGROUPED_MENU_MARKER, defaultGroupNameForMenu, defaultGroupsForSection, menuGroupName, menuPathType, resolveMenuTarget, uniqueMenuTargets } from '@/utils/menuNav'
import '@/styles/system-management.css'

let groupCardUid = 0
const nextGroupUid = () => `grp-${++groupCardUid}`

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading && !this.saving && !this.groupSaving && !this.groupDialogVisible && !this.dialogVisible) this.load()
  })],
  name: 'SystemMenuManagement',
  data: () => ({
    loading: false,
    saving: false,
    groupSaving: false,
    page: 1,
    pageSize: 10,
    total: 0,
    requestId: 0,
    stats: { all: 0, menu: 0, button: 0, disabled: 0 },
    menuTree: [],
    selectorModules: [],
    selected: null,
    dialogVisible: false,
    groupDialogVisible: false,
    groupManager: {
      moduleId: null,
      groups: [],
      restoreSystemDefault: false
    },
    editForm: {},
    keyword: '',
    filterType: 'all',
    isAllExpanded: false,
    presetButtons: [
      { name: '查看详情', action: 'view' },
      { name: '新增', action: 'create' },
      { name: '编辑', action: 'edit' },
      { name: '删除', action: 'delete' },
      { name: '审核确认', action: 'audit' },
      { name: '导出数据', action: 'export' },
      { name: '开具红冲', action: 'red' },
      { name: '发票匹配', action: 'match' }
    ]
  }),
  computed: {
    isBuiltinPermission() {
      return !!this.editForm.id && Number(this.editForm.is_system) === 1
    },
    canSave() {
      return this.$can('system.menu.save')
    },
    permissions() {
      return this.flatten(this.selectorModules.length ? this.selectorModules : this.menuTree)
    },
    activeFilterTag() {
      if (this.filterType === 'menu') return '筛选: 业务菜单'
      if (this.filterType === 'button') return '筛选: 按钮权限'
      if (this.filterType === 'disabled') return '筛选: 已停用'
      if (this.keyword && this.keyword.trim()) return `搜索: ${this.keyword.trim()}`
      return ''
    },
    parentCandidates() {
      // 编辑行可能来自筛选后的树，用未过滤的节点排除所有层级的子孙。
      const current = this.permissions.find(item => item.id === this.editForm.id)
      const excluded = new Set(current ? this.flatten([current]).map(node => node.id) : [])
      return this.permissions.filter(item => item.type === 'menu' && !excluded.has(item.id))
    },
    activeGroupModule() {
      if (!this.groupManager.moduleId) return null
      return this.selectorModules.find(mod => mod.id === this.groupManager.moduleId) || null
    },
    activeModuleLeafMenus() {
      return this.collectModuleLeafMenus(this.activeGroupModule)
    },
    hasSystemDefaultGroups() {
      const mod = this.activeGroupModule
      return !!(mod && SECTION_GROUPS[mod.code] && SECTION_GROUPS[mod.code].length)
    },
    ungroupedModuleMenus() {
      const assigned = new Set()
      ;(this.groupManager.groups || []).forEach(grp => {
        ;(grp.menuIds || []).forEach(id => assigned.add(id))
      })
      return this.activeModuleLeafMenus.filter(menu => !assigned.has(menu.id))
    }
  },
  created() {
    this.load()
  },
  beforeDestroy() {
    clearTimeout(this.searchTimer)
  },
  methods: {
    async load() {
      clearTimeout(this.searchTimer)
      const id = ++this.requestId
      this.loading = true
      try {
        const { data: response } = await listPermissions({
          hierarchy: 1, page: this.page, per_page: this.pageSize, keyword: this.keyword.trim(), type: this.filterType
        })
        if (id !== this.requestId) return
        this.total = response.meta.total
        this.stats = response.stats
        this.selectorModules = []
        this.menuTree = response.data || []
        if (this.selected) this.selected = this.permissions.find(x => x.id === this.selected.id) || null
        if (this.isAllExpanded || this.keyword.trim() || this.filterType !== 'all') {
          this.isAllExpanded = true
          this.$nextTick(() => this.expandRows(this.menuTree, true))
        }
      } catch {
        if (id === this.requestId) this.$message.error('加载菜单权限失败')
      } finally {
        if (id === this.requestId) this.loading = false
      }
    },
    async loadSelector() {
      // 列表按根模块分页。只有编辑时才读取完整菜单层级，避免漏掉其他页的父节点或覆盖被筛选掉的菜单。
      if (this.selectorModules.length) return true
      this.loading = true
      try {
        const { data } = await listPermissions({ tree: 1, type: 'menu' })
        const byId = new Map(data.map(row => [row.id, { ...row, children: [] }]))
        const roots = []
        byId.forEach(row => {
          if (!row.parent_id) roots.push(row)
          else byId.get(row.parent_id)?.children.push(row)
        })
        this.selectorModules = roots
        return true
      } catch {
        this.$message.error('加载菜单层级失败，请刷新后重试')
        return false
      } finally {
        this.loading = false
      }
    },
    searchLater() {
      clearTimeout(this.searchTimer)
      this.searchTimer = setTimeout(() => this.reload(), 250)
    },
    reload() {
      this.changePage(1)
    },
    changePageSize(size) {
      this.pageSize = size
      this.reload()
    },
    changePage(page) {
      this.page = page
      this.load()
    },
    switchFilter(type) {
      this.filterType = type
      this.reload()
    },
    clearFilterTag() {
      this.filterType = 'all'
      this.keyword = ''
      this.reload()
    },
    flatten(nodes) {
      return (nodes || []).reduce((rows, node) => rows.concat(node, this.flatten(node.children)), [])
    },
    toggleExpandAll() {
      this.isAllExpanded = !this.isAllExpanded
      this.expandRows(this.menuTree, this.isAllExpanded)
    },
    expandRows(nodes, expand) {
      if (!this.$refs.menuTable) return
      (nodes || []).forEach(row => {
        this.$refs.menuTable.toggleRowExpansion(row, expand)
        if (row.children && row.children.length) {
          this.expandRows(row.children, expand)
        }
      })
    },
    selectPermission(row) {
      this.selected = row
    },
    nodeLevel(row) {
      if (!row.parent_id) return 1
      const parent = this.permissions.find(x => x.id === row.parent_id)
      if (parent && !parent.parent_id) return 2
      return 3
    },
    rootModuleOf(row) {
      if (!row) return null
      let cursor = row
      const visited = new Set()
      while (cursor && cursor.parent_id && !visited.has(cursor.id)) {
        visited.add(cursor.id)
        cursor = this.permissions.find(item => item.id === cursor.parent_id)
      }
      return cursor && !cursor.parent_id ? cursor : null
    },
    rawLeafMenus(rootNode) {
      if (!rootNode) return []
      const result = []
      const walk = nodes => {
        ;(nodes || []).forEach(node => {
          if (node.type === 'menu' && node.path) {
            result.push(node)
          }
          if (node.children && node.children.length) {
            walk(node.children)
          }
        })
      }
      walk(rootNode.children)
      return result
    },
    collectModuleLeafMenus(rootNode) {
      const targets = this.rawLeafMenus(rootNode).map(node => {
        const resolved = resolveMenuTarget(node.path, this.$router)
        return resolved && { ...resolved, node, enabled: node.enabled }
      }).filter(Boolean)
      return Array.from(uniqueMenuTargets(targets), item => item.node).sort((a, b) => {
        return a.sort - b.sort || a.id - b.id
      })
    },
    effectiveGroupName(row) {
      if (!row || row.type !== 'menu' || !row.parent_id || !row.path) return ''
      const raw = menuGroupName(row)
      if (raw === UNGROUPED_MENU_MARKER) return ''
      if (raw) return raw
      const root = this.rootModuleOf(row)
      const fallback = defaultGroupNameForMenu(root ? root.code : '', row.path)
      if (fallback) return fallback
      return root && SECTION_GROUPS[root.code] ? '其他功能' : ''
    },
    groupOptionsForParent(parentId) {
      const parent = this.permissions.find(item => item.id === parentId)
      const root = parent ? (parent.parent_id ? this.rootModuleOf(parent) : parent) : null
      if (!root) return []
      const options = []
      const seen = new Set()
      const addOpt = name => {
        const clean = (name || '').trim()
        if (clean && clean !== UNGROUPED_MENU_MARKER && !seen.has(clean)) {
          seen.add(clean)
          options.push(clean)
        }
      }
      this.collectModuleLeafMenus(root).forEach(menu => addOpt(this.effectiveGroupName(menu)))
      defaultGroupsForSection(root.code).forEach(addOpt)
      return options
    },
    buildModuleGroupDraft(moduleNode) {
      if (!moduleNode) {
        return { moduleId: null, groups: [], restoreSystemDefault: false }
      }
      const leafMenus = this.collectModuleLeafMenus(moduleNode)
      const groupMap = new Map()
      leafMenus.forEach(menu => {
        const groupName = this.effectiveGroupName(menu)
        if (!groupName) return
        if (!groupMap.has(groupName)) {
          groupMap.set(groupName, [])
        }
        groupMap.get(groupName).push(menu.id)
      })
      const groups = Array.from(groupMap.entries()).map(([name, menuIds]) => ({
        uid: nextGroupUid(),
        name,
        menuIds
      }))
      return {
        moduleId: moduleNode.id,
        groups,
        orderChanged: false,
        restoreSystemDefault: false
      }
    },
    async openGroupManager() {
      if (!await this.loadSelector()) return
      const root = this.rootModuleOf(this.selected) || this.menuTree[0]
      const targetRoot = this.selectorModules.find(item => item.id === root?.id) || this.selectorModules[0]
      if (!targetRoot) {
        this.$message.warning('暂无可配置分组的一级模块')
        return
      }
      this.groupManager = this.buildModuleGroupDraft(targetRoot)
      this.groupDialogVisible = true
    },
    onGroupModuleChange(moduleId) {
      const mod = this.selectorModules.find(item => item.id === moduleId) || null
      this.groupManager = this.buildModuleGroupDraft(mod)
    },
    addGroupCard() {
      this.groupManager.restoreSystemDefault = false
      this.groupManager.groups.push({
        uid: nextGroupUid(),
        name: '',
        menuIds: []
      })
    },
    removeGroupCard(index) {
      this.groupManager.restoreSystemDefault = false
      this.groupManager.groups.splice(index, 1)
    },
    moveGroupCard(index, delta) {
      const targetIndex = index + delta
      if (targetIndex < 0 || targetIndex >= this.groupManager.groups.length) return
      const groups = [...this.groupManager.groups]
      const [moved] = groups.splice(index, 1)
      groups.splice(targetIndex, 0, moved)
      this.groupManager.groups = groups
      this.groupManager.orderChanged = true
      this.groupManager.restoreSystemDefault = false
    },
    onGroupMenuIdsChange(changedIndex) {
      const current = this.groupManager.groups[changedIndex]
      const selectedIds = new Set((current && current.menuIds) || [])
      this.groupManager.groups.forEach((grp, idx) => {
        if (idx !== changedIndex && Array.isArray(grp.menuIds)) {
          grp.menuIds = grp.menuIds.filter(id => !selectedIds.has(id))
        }
      })
      this.groupManager.orderChanged = true
      this.groupManager.restoreSystemDefault = false
    },
    resetGroupsToDefault() {
      const mod = this.activeGroupModule
      if (!mod) return
      this.groupManager.orderChanged = false
      const defaultTitles = defaultGroupsForSection(mod.code)
      if (!defaultTitles.length) {
        this.groupManager.groups = []
        this.groupManager.restoreSystemDefault = true
        return
      }
      const buckets = new Map()
      this.activeModuleLeafMenus.forEach(menu => {
        const title = defaultGroupNameForMenu(mod.code, menu.path) || '其他功能'
        if (!buckets.has(title)) {
          buckets.set(title, [])
        }
        buckets.get(title).push(menu.id)
      })
      this.groupManager.groups = Array.from(buckets.entries())
        .filter(([, ids]) => ids.length > 0)
        .map(([name, menuIds]) => ({
          uid: nextGroupUid(),
          name,
          menuIds
        }))
      this.groupManager.restoreSystemDefault = true
    },
    async saveGroupManager() {
      const mod = this.activeGroupModule
      if (!mod || this.groupSaving) return
      const cleanedGroups = []
      const seenNames = new Set()
      const groups = this.groupManager.groups || []
      for (let i = 0; i < groups.length; i++) {
        const cleanName = (groups[i].name || '').trim()
        if (!cleanName) {
          this.$message.warning(`第 ${i + 1} 个分组名称不能为空，请填写或删除空白分组`)
          return
        }
        if (cleanName === UNGROUPED_MENU_MARKER) {
          this.$message.warning('分组名称不能使用系统保留标识')
          return
        }
        if (seenNames.has(cleanName)) {
          this.$message.warning(`分组名称「${cleanName}」重复，请合并或使用不同名称`)
          return
        }
        seenNames.add(cleanName)
        cleanedGroups.push({
          name: cleanName,
          menuIds: Array.isArray(groups[i].menuIds) ? [...groups[i].menuIds] : []
        })
      }

      const leafMenus = this.activeModuleLeafMenus
      const menuById = new Map(leafMenus.map(menu => [menu.id, menu]))
      const assignedIds = new Set()
      const targetGroupById = new Map()
      const orderedMenus = []
      const sortMenus = (a, b) => {
        const sa = Number.isFinite(Number(a.sort)) ? Number(a.sort) : 0
        const sb = Number.isFinite(Number(b.sort)) ? Number(b.sort) : 0
        if (sa !== sb) return sa - sb
        return (a.id || 0) - (b.id || 0)
      }

      cleanedGroups.forEach(grp => {
        const groupMenus = grp.menuIds
          .filter(id => menuById.has(id) && !assignedIds.has(id))
          .map(id => {
            assignedIds.add(id)
            targetGroupById.set(id, grp.name)
            return menuById.get(id)
          })
          .sort(sortMenus)
        orderedMenus.push(...groupMenus)
      })

      const ungroupedMenus = leafMenus.filter(menu => !assignedIds.has(menu.id)).sort(sortMenus)
      orderedMenus.push(...ungroupedMenus)

      const targetSortById = new Map()
      orderedMenus.forEach((menu, index) => {
        // 仅改名称或恢复默认分组时保留管理员设置的排序数字。
        targetSortById.set(menu.id, this.groupManager.orderChanged ? (index + 1) * 10 : Number(menu.sort))
      })

      const restoreDefault = !!this.groupManager.restoreSystemDefault
      const updates = []
      leafMenus.forEach(menu => {
        const currentRaw = menuGroupName(menu)
        const targetGroup = restoreDefault
          ? null
          : (targetGroupById.has(menu.id) ? targetGroupById.get(menu.id) : UNGROUPED_MENU_MARKER)
        const targetSort = targetSortById.get(menu.id)
        const currentSort = Number.isFinite(Number(menu.sort)) ? Number(menu.sort) : 0
        const normalizedCurrent = currentRaw || null
        const normalizedTarget = targetGroup || null
        if (normalizedCurrent !== normalizedTarget || currentSort !== targetSort) {
          updates.push({ id: menu.id, sort: targetSort, group_name: targetGroup })
        }
      })

      const collectContainerUpdates = node => {
        if (!node) return Infinity
        let minSort = targetSortById.has(node.id) ? targetSortById.get(node.id) : Infinity
        ;(node.children || []).forEach(child => {
          if (child.type === 'menu') {
            minSort = Math.min(minSort, collectContainerUpdates(child))
          }
        })
        if (node.id !== mod.id && node.type === 'menu' && !node.path && Number.isFinite(minSort)) {
          const currentSort = Number.isFinite(Number(node.sort)) ? Number(node.sort) : 0
          if (currentSort !== minSort) {
            updates.push({ id: node.id, sort: minSort })
          }
        }
        return minSort
      }
      if (this.groupManager.orderChanged) collectContainerUpdates(mod)

      if (!updates.length) {
        this.groupDialogVisible = false
        this.$message.info('当前分组配置未发生变化')
        return
      }

      this.groupSaving = true
      try {
        await sortPermissions(updates)
        this.$message.success(`已保存「${mod.name}」的导航分组配置`)
        this.groupDialogVisible = false
        await this.load()
        window.dispatchEvent(new CustomEvent('erp:menus-updated'))
      } catch (e) {
        this.$message.error((e && e.userMessage) || '保存导航分组失败')
        if (e?.response?.status === 409) {
          this.groupDialogVisible = false
          await this.load()
        }
      } finally {
        this.groupSaving = false
      }
    },
    permissionPayload(merged) {
      return {
        id: merged.id || undefined,
        parent_id: merged.parent_id || null,
        code: merged.code,
        name: merged.name,
        type: merged.type,
        path: merged.path || null,
        icon: merged.icon || null,
        sort: Number.isFinite(Number(merged.sort)) ? Number(merged.sort) : 0,
        enabled: !!merged.enabled,
        remark: merged.remark || null,
        group_name: merged.group_name !== undefined ? merged.group_name : null
      }
    },
    async openAddRoot() {
      if (!await this.loadSelector()) return
      this.editForm = {
        name: '',
        code: '',
        type: 'menu',
        parent_id: null,
        path: '',
        icon: 'el-icon-s-grid',
        sort: (this.selectorModules.length + 1) * 10,
        enabled: true,
        group_input: ''
      }
      this.dialogVisible = true
    },
    async openAddChildMenu(parentRow) {
      if (!await this.loadSelector()) return
      this.editForm = {
        name: '',
        code: parentRow.code ? `${parentRow.code}.` : '',
        type: 'menu',
        parent_id: parentRow.id,
        path: '',
        icon: 'el-icon-menu',
        sort: 10,
        enabled: true,
        group_input: ''
      }
      this.dialogVisible = true
    },
    async openAddButton(parentRow) {
      if (!await this.loadSelector()) return
      this.editForm = {
        name: '',
        code: parentRow.code ? `${parentRow.code}.` : '',
        type: 'button',
        parent_id: parentRow.id,
        path: '',
        icon: 'el-icon-mouse',
        sort: 10,
        enabled: true,
        group_input: ''
      }
      this.dialogVisible = true
    },
    async openPermission(row) {
      if (!await this.loadSelector()) return
      this.editForm = {
        ...row,
        enabled: !!row.enabled,
        group_input: this.effectiveGroupName(row),
        children: undefined
      }
      this.dialogVisible = true
    },
    onTypeChange(val) {
      if (val === 'button' && !this.editForm.icon) {
        this.editForm.icon = 'el-icon-mouse'
      }
    },
    applyPresetButton(btn) {
      if (this.isBuiltinPermission) return
      const parent = this.permissions.find(x => x.id === this.editForm.parent_id)
      const baseCode = parent && parent.code ? parent.code : 'action'
      this.editForm.name = btn.name
      this.editForm.code = `${baseCode}.${btn.action}`
      this.editForm.type = 'button'
      this.editForm.icon = 'el-icon-mouse'
    },
    async save() {
      if (!this.editForm.name || !this.editForm.code) {
        return this.$message.warning('请填写权限名称和权限标识码')
      }
      const payload = this.permissionPayload(this.editForm)
      if (payload.type === 'menu' && payload.path && !menuPathType(payload.path)) {
        return this.$message.warning('请输入以单个 / 开头的站内路径，或有效的 http://、https:// 外链')
      }
      if (payload.type === 'menu' && payload.parent_id && (payload.path || this.editForm.group_input)) {
        const inputGroup = (this.editForm.group_input || '').trim()
        if (inputGroup.length > 120) return this.$message.warning('分组名称不能超过 120 个字符')
        if (inputGroup === UNGROUPED_MENU_MARKER) {
          return this.$message.warning('分组名称不能使用系统保留标识')
        }
        if (inputGroup) {
          payload.group_name = inputGroup
        } else {
          const root = this.rootModuleOf({ id: payload.id, parent_id: payload.parent_id })
          const hasDefault = !!(root && (defaultGroupNameForMenu(root.code, payload.path) || SECTION_GROUPS[root.code]))
          payload.group_name = hasDefault ? UNGROUPED_MENU_MARKER : null
        }
      }
      this.saving = true
      try {
        await savePermission(payload)
        this.$message.success('权限节点已保存')
        this.dialogVisible = false
        await this.load()
        window.dispatchEvent(new CustomEvent('erp:menus-updated'))
      } catch (e) {
        this.$message.error(e.userMessage || '保存权限失败')
      } finally {
        this.saving = false
      }
    },
    parentName(row) {
      if (!row || !row.parent_id) return '一级根模块'
      const parent = this.permissions.find(item => item.id === row.parent_id)
      return parent ? parent.name : '一级根模块'
    },
    typeText(type) {
      return { menu: '菜单/模块', button: '按钮权限', api: '接口权限' }[type] || type
    },
    iconFor(row) {
      if (row.icon) return row.icon
      if (!row.parent_id) return 'el-icon-s-grid'
      return row.type === 'button' ? 'el-icon-mouse' : row.type === 'api' ? 'el-icon-connection' : 'el-icon-menu'
    }
  }
}
</script>

<style scoped>
.system-menu-page {
  padding: 16px 20px 24px;
  background: #f8fafc;
  min-height: calc(100vh - 54px);
  box-sizing: border-box;
}
.system-menu-page *,
.dialog-form * {
  box-sizing: border-box;
  min-width: 0;
}
.head-actions .el-button + .el-button {
  margin-left: 0;
}

/* 顶部标头卡片 (100% 对齐主数据中心 / SkuList.vue 风格) */
.page-head {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: space-between;
  align-items: center;
  background: #ffffff;
  padding: 16px 20px;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
  margin-bottom: 12px;
}
.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
}
.head-icon {
  width: 40px;
  height: 40px;
  background: linear-gradient(135deg, #e8f5e9 0%, #c8e6c9 100%);
  color: #008b4b;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  flex-shrink: 0;
}
.head-title-wrap {
  display: flex;
  flex-direction: column;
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
  color: #1e293b;
  line-height: 1.2;
}
.head-tag {
  font-size: 12px;
  border-radius: 4px;
  height: 24px;
  line-height: 22px;
  padding: 0 8px;
}
.total-tag {
  background: #f0fdf4 !important;
  border-color: #bbf7d0 !important;
  color: #008b4b !important;
  font-weight: 600;
}
.filter-status-tag {
  background: #f1f5f9 !important;
  border-color: #cbd5e1 !important;
  color: #475569 !important;
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.head-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.btn-refresh {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #606266 !important;
}
.btn-refresh:hover {
  color: #008b4b !important;
  border-color: #bbf7d0 !important;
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

/* 全局统一提示条 */
.erp-page-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #008b4b;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
  margin-bottom: 14px;
}
.erp-page-tip i {
  font-size: 15px;
  flex-shrink: 0;
}

/* 顶部概览指标卡片 (100% 对齐主数据中心 / SkuList.vue 风格) */
.metric-overview-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 14px;
}
.metric-card {
  background: #ffffff;
  border-radius: 8px;
  padding: 14px 18px;
  display: flex;
  align-items: center;
  gap: 14px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  cursor: pointer;
  transition: all 0.2s ease;
  user-select: none;
}
.metric-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 8px rgba(0, 0, 0, 0.08);
}
.metric-card.active {
  border-color: #008b4b;
  background: #f0fdf4;
}
.metric-icon-box {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  flex-shrink: 0;
}
.metric-all .metric-icon-box { background: #f1f5f9; color: #475569; }
.metric-menu .metric-icon-box { background: #e8f5e9; color: #008b4b; }
.metric-button .metric-icon-box {
  background: #f0fdf4;
  color: #008b4b;
}
.metric-disabled .metric-icon-box { background: #fef2f2; color: #ef4444; }

.metric-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.metric-label {
  font-size: 13px;
  color: #64748b;
}
.metric-val {
  font-size: 22px;
  font-weight: 700;
  color: #1e293b;
  line-height: 1.2;
}
.code-mono {
  font-family: Consolas, Monaco, "Courier New", monospace;
}

/* 表格与操作卡片 */
.table-container-card {
  background: #ffffff;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
  border: 1px solid #e2e8f0;
}
.filter-toolbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  padding-bottom: 16px;
  margin-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.toolbar-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  flex: 1;
}
.filter-input-search {
  width: min(100%, 300px);
  flex: 0 1 300px;
}
.type-filter-group ::v-deep .el-radio-button__inner {
  font-size: 12px;
}
.type-filter-group ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

/* 工作台布局 */
.menu-workbench {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 16px;
}
.permission-main {
  min-width: 0;
}
.menu-pagination {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  row-gap: 6px;
  padding-top: 14px;
}
.menu-pagination ::v-deep .el-pager li:not(.disabled).active {
  background-color: #008b4b !important;
  color: #fff !important;
}
.menu-pagination ::v-deep .el-pager li:not(.disabled):hover {
  color: #008b4b;
}
.menu-tree-table ::v-deep .cell {
  padding: 0 5px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.menu-tree-table ::v-deep td:first-child .cell {
  display: flex;
  align-items: center;
}
.menu-tree-table ::v-deep td:first-child .cell > span {
  flex-shrink: 0;
}
.menu-tree-table ::v-deep th {
  background: #f8fafc !important;
  color: #334155 !important;
  font-weight: 600;
  font-size: 13px;
}
.node-info {
  min-width: 0;
}
.perm-node-cell {
  display: flex;
  align-items: center;
  gap: 5px;
}
.node-icon {
  font-size: 15px;
  color: #008b4b;
}
.level-1 .node-icon {
  color: #008b4b;
  font-size: 16px;
}
.level-3 .node-icon {
  color: #008b4b;
}
.node-name {
  font-weight: 500;
  color: #1e293b;
}
.level-1 .node-name {
  font-weight: 700;
  color: #0f172a;
}

/* 徽章 */
.node-icon-name {
  display: block;
  color: #64748b;
  font-size: 12px;
  line-height: 17px;
  word-break: normal;
  overflow-wrap: anywhere;
}
.badge-tag {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 3px;
  font-size: 11px;
  line-height: 16px;
  flex-shrink: 0;
  white-space: nowrap;
}
.badge-dark {
  background: #0f172a;
  color: #ffffff;
}
.badge-green {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}
.badge-teal {
  background: #f0fdfa;
  color: #0f766e;
  border: 1px solid #99f6e4;
}
.badge-orange {
  background: #fffbeb;
  color: #d97706;
  border: 1px solid #fde68a;
}

.perm-code-tag {
  display: inline-block;
  max-width: 100%;
  overflow-wrap: anywhere;
  padding: 2px 6px;
  background: #f1f5f9;
  color: #334155;
  border-radius: 4px;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
}
.path-text {
  display: block;
  line-height: 18px;
  overflow-wrap: anywhere;
  color: #475569;
  font-size: 12px;
}

/* 状态胶囊 */
.status-pill {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 12px;
  font-size: 12px;
  font-weight: 500;
}
.status-pill.enabled {
  background: #f0fdf4;
  color: #008b4b;
  border: 1px solid #bbf7d0;
}
.status-pill.disabled {
  background: #f1f5f9;
  color: #94a3b8;
  border: 1px solid #e2e8f0;
}

.theme-btn-link {
  color: #008b4b !important;
}
.theme-btn-link:hover {
  color: #00763f !important;
}
.menu-tree-table .action-add-link {
  color: #008b4b !important;
  margin-left: 12px;
}
.action-add-link:hover {
  color: #00763f !important;
}

/* 右侧详情面板 */
.permission-detail {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px;
  height: fit-content;
}
.detail-card-head {
  display: flex;
  align-items: center;
  gap: 12px;
  padding-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.selected-icon-box {
  width: 40px;
  height: 40px;
  display: grid;
  place-items: center;
  background: #f0fdf4;
  color: #008b4b;
  border-radius: 8px;
  font-size: 20px;
  flex-shrink: 0;
}
.selected-title-info {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}
.selected-title-info strong {
  font-size: 14px;
  color: #0f172a;
}
.detail-dl {
  display: grid;
  grid-template-columns: 75px 1fr;
  gap: 10px;
  margin: 14px 0;
  font-size: 13px;
}
.detail-dl dt {
  color: #64748b;
}
.detail-dl dd {
  margin: 0;
  color: #1e293b;
  word-break: break-all;
}
.node-type-badge {
  display: inline-block;
  padding: 1px 6px;
  background: #f1f5f9;
  border-radius: 3px;
  font-size: 12px;
}
.detail-action-wrap {
  margin-bottom: 14px;
}
.btn-edit-node {
  width: 100%;
  background: #008b4b !important;
  border-color: #008b4b !important;
}
.detail-desc-box {
  border-top: 1px solid #f1f5f9;
  padding-top: 12px;
}
.detail-desc-box h3 {
  margin: 0 0 6px;
  font-size: 13px;
  font-weight: 600;
  color: #1e293b;
}
.detail-desc-box p {
  color: #64748b;
  font-size: 12px;
  line-height: 1.6;
  margin: 0;
}
.empty-panel {
  height: 240px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  color: #94a3b8;
  font-size: 13px;
  text-align: center;
  padding: 20px;
}
.empty-panel i {
  font-size: 32px;
  margin-bottom: 8px;
  color: #cbd5e1;
}

/* 居中弹窗样式 (完全对齐 ERP 规范) */
.dialog-header-banner {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 12px 16px;
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 18px;
}
.dialog-banner-icon {
  width: 36px;
  height: 36px;
  background: #dcfce7;
  color: #008b4b;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}
.dialog-banner-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.dialog-banner-title {
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}
.dialog-banner-desc {
  font-size: 12px;
  color: #008b4b;
}
.dialog-form {
  padding: 0 4px;
}
.form-grid-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.quick-btn-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.quick-tag {
  cursor: pointer;
  background: #f8fafc;
  color: #475569;
  border-color: #e2e8f0;
}
.quick-tag:hover {
  background: #f0fdf4;
  color: #008b4b;
  border-color: #bbf7d0;
}
.btn-theme-submit {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}
.btn-theme-submit:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 左侧导航分组管理弹窗 */
.group-manager-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.gm-module-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
}
.gm-module-label {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  white-space: nowrap;
}
.gm-module-select {
  width: 240px;
}
.gm-module-tools {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 8px;
}
.gm-groups-scroll {
  max-height: 360px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding-right: 4px;
}
.group-editor-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition: border-color 0.15s ease;
}
.group-editor-card:hover {
  border-color: #86efac;
}
.group-card-head {
  display: flex;
  align-items: center;
  gap: 10px;
}
.group-index-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 600;
  color: #008b4b;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  white-space: nowrap;
}
.group-name-input {
  flex: 1;
  min-width: 0;
}
.group-card-ops {
  display: flex;
  align-items: center;
  gap: 4px;
}
.group-card-menus {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}
.group-menus-label {
  font-size: 12px;
  color: #64748b;
  line-height: 32px;
  white-space: nowrap;
}
.group-menus-select {
  flex: 1;
  min-width: 0;
}
.group-menus-select ::v-deep .el-tag {
  max-width: calc(100% - 12px);
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.gm-empty-groups {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 28px 16px;
  color: #64748b;
  font-size: 13px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
}
.gm-ungrouped-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 12px;
}
.gm-ungrouped-title {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  margin-bottom: 8px;
}
.gm-ungrouped-title i {
  color: #008b4b;
}
.gm-ungrouped-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.gm-ungrouped-tag {
  background: #ffffff;
  border-color: #cbd5e1;
  color: #334155;
}
.gm-all-grouped-tip {
  font-size: 12px;
  color: #008b4b;
}

/* 响应式断点 (2026-09-08 锁定) */
@media (max-width: 1300px) {
  .menu-workbench {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 1150px) {
  .metric-card {
    padding: 12px 10px;
    gap: 8px;
  }
  .metric-icon-box {
    width: 34px;
    height: 34px;
    font-size: 18px;
  }
  .filter-input-search {
    flex-basis: 226px;
  }
  .type-filter-group ::v-deep .el-radio-button__inner {
    padding: 9px 10px;
  }
}
@media (max-width: 930px) {
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 768px) {
  .system-menu-page {
    padding: 12px;
  }
  .page-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }
  .head-actions {
    width: 100%;
    justify-content: flex-end;
  }
  .metric-overview-grid {
    grid-template-columns: 1fr;
  }
  .filter-input-search {
    width: 100%;
  }
  .form-grid-row {
    grid-template-columns: 1fr;
  }
}
</style>
