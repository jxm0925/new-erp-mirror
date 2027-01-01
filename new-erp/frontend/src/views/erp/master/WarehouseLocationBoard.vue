<template>
  <section class="wl-page">
    <div class="wl-workspace">
      <!-- 页面全局头部：图标、标题、统计标签与主要操作 -->
      <header class="page-head">
        <div class="head-left">
          <span class="head-icon"><i class="el-icon-office-building" /></span>
          <div class="head-title-wrap">
            <div class="title-row">
              <h1 class="page-title">仓库与库位管理</h1>
              <el-tag size="small" type="success" effect="plain" class="total-tag">共 {{ warehousePage.total }} 个实体仓库</el-tag>
              <el-tag v-if="selectedWarehouse.id" size="small" type="info" effect="plain" class="sub-total-tag">
                当前仓库 {{ locationStats.total || 0 }} 个库位
              </el-tag>
            </div>
          </div>
        </div>
        <div class="head-actions">
          <el-button v-if="$can('master.warehouse.create')" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openWarehouseCreate">新增仓库</el-button>
        </div>
      </header>

      <!-- 全局统一业务提示条 -->
      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>先选择仓库，再维护库位、设置混放规则或打印库位标签。自定义库位用途均为常规非冻结存放区，可正常出库。调拨目标按用途设置筛选。</span>
      </div>

      <!-- 主工作区：左侧仓库档案列表 + 右侧当前主仓库看板 -->
      <div class="board-layout-grid" :class="{ 'warehouse-table-mode': viewMode === 'table' }">
        <!-- 左侧：实体仓库档案列表卡片 -->
        <aside class="warehouse-card">
          <div class="card-header">
            <div class="card-header-left">
              <span class="card-title-icon"><i class="el-icon-office-building" /></span>
              <span class="card-title-text">实体仓库档案</span>
            </div>
            <div class="card-header-right">
              <el-radio-group v-model="viewMode" size="mini" class="view-toggle">
                <el-radio-button label="card"><i class="el-icon-menu" title="卡片视图" /></el-radio-button>
                <el-radio-button label="table"><i class="el-icon-s-grid" title="表格视图" /></el-radio-button>
              </el-radio-group>
            </div>
          </div>

          <!-- 搜索筛选栏 -->
          <div class="card-search-bar">
            <el-input
              v-model.trim="warehouseKeyword"
              size="small"
              clearable
              prefix-icon="el-icon-search"
              placeholder="搜索编码 / 名称 / 负责人..."
            />
            <el-select v-model="warehouseManagementScope" size="small" clearable placeholder="管理范围" popper-class="wl-select-popper" @change="changeWarehouseScope">
              <el-option label="工厂物料仓" value="factory" />
              <el-option label="办公用品仓" value="office" />
            </el-select>
            <el-select v-if="warehouseTypes.length" v-model="warehouseTypeFilter" size="small" clearable placeholder="仓库类型" popper-class="wl-select-popper" @change="changeWarehouseScope">
              <el-option v-for="option in warehouseTypes" :key="option.code" :value="option.code" :label="optionLabel(option)" />
            </el-select>
          </div>

          <!-- 视图 A：卡片式列表（默认推荐：每个字段完整呈现，无截断、无横向滚动条） -->
          <div v-if="viewMode === 'card'" v-paged-scroll="loadMoreWarehouses" v-loading="loading" class="wh-card-list">
            <div
              v-for="wh in filteredWarehouses"
              :key="wh.id"
              class="wh-item-card"
              :class="{ 'is-active': wh.id === selectedWarehouse.id }"
              @click="selectWarehouse(wh)"
            >
              <div class="wh-card-top">
                <div class="wh-card-title-row">
                  <h3 class="wh-card-title">{{ wh.warehouse_name }}</h3>
                  <el-tag size="mini" :type="wh.status === 'enabled' ? 'success' : 'info'" effect="light">
                    {{ statusText(wh.status) }}
                  </el-tag>
                </div>
                <div class="wh-card-badges-row">
                  <span class="font-tabular code-chip">{{ wh.warehouse_code }}</span>
                  <el-tag size="mini" :type="wh.management_scope === 'office' ? 'warning' : 'info'" effect="plain">{{ scopeText(wh.management_scope) }}</el-tag>
                  <el-tag size="mini" :type="warehouseTypeTag(wh.warehouse_type)" effect="plain" class="type-tag">
                    {{ whTypeText(wh) }}
                  </el-tag>
                  <span class="wh-card-loc-pill font-tabular" title="该仓库包含的库位数">
                    <i class="el-icon-files" /> {{ locationCount(wh.id) }} 库位
                  </span>
                  <span class="wh-card-area-pill font-tabular" title="规划的物理库区数">
                    <i class="el-icon-folder" /> {{ warehouseAreaCount(wh.id) }} 库区
                  </span>
                </div>
              </div>

              <!-- 仓库备注/定位说明摘要 -->
              <div v-if="wh.remark" class="wh-card-remark" :title="wh.remark">
                <i class="el-icon-document" /> {{ wh.remark }}
              </div>

              <div class="wh-card-bottom">
                <div class="wh-card-manager">
                  <i class="el-icon-user" />
                  <span>负责人：<strong>{{ managerName(wh) || '未指定' }}</strong></span>
                </div>
                <div class="wh-card-actions" @click.stop>
                  <el-button v-if="$can('master.warehouse.edit')" type="text" size="mini" class="btn-action-edit" icon="el-icon-edit" @click="editWarehouse(wh)">编辑</el-button>
                  <el-button
                    v-if="$can('master.warehouse.edit')"
                    type="text"
                    size="mini"
                    :class="wh.status === 'enabled' ? 'btn-action-disable' : 'btn-action-enable'"
                    @click="toggleWarehouse(wh)"
                  >
                    {{ wh.status === 'enabled' ? '停用' : '启用' }}
                  </el-button>
                  <el-button
                    v-if="wh.status !== 'enabled' && $can('master.warehouse.delete')"
                    type="text"
                    size="mini"
                    class="btn-action-delete"
                    icon="el-icon-delete"
                    @click="deleteWarehouse(wh)"
                  >
                    删除
                  </el-button>
                </div>
              </div>
            </div>

            <div v-if="!filteredWarehouses.length" class="empty-wh-list">
              <i class="el-icon-office-building" />
              <p>暂无匹配仓库数据</p>
            </div>
          </div>

          <!-- 表格视图使用整行宽度，类型和操作无需横向滚动。 -->
          <div v-else class="table-wrap">
            <el-table
              v-loading="loading"
              :data="filteredWarehouses"
              v-paged-scroll="loadMoreWarehouses"
              size="small"
              border
              highlight-current-row
              :row-class-name="warehouseRowClass"
              empty-text="暂无仓库数据"
              class="enterprise-table"
              @row-click="selectWarehouse"
            >
              <el-table-column prop="warehouse_code" label="仓库编码 / 名称" min-width="125">
                <template slot-scope="{ row }">
                  <span class="font-tabular code-chip">{{ row.warehouse_code }}</span>
                  <div class="wh-name-text" :class="{ 'is-active': row.id === selectedWarehouse.id }">{{ row.warehouse_name }}</div>
                </template>
              </el-table-column>

              <el-table-column label="仓库类型" min-width="88" align="center">
                <template slot-scope="{ row }">
                  <el-tag size="mini" :type="warehouseTypeTag(row.warehouse_type)" effect="plain" class="type-tag">
                    {{ whTypeText(row) }}
                  </el-tag>
                  <div>{{ scopeText(row.management_scope) }}</div>
                </template>
              </el-table-column>

              <el-table-column label="库区 / 库位" min-width="86" align="center">
                <template slot-scope="{ row }">
                  <span class="font-tabular stat-count">{{ warehouseAreaCount(row.id) }} / {{ locationCount(row.id) }}</span>
                </template>
              </el-table-column>

              <el-table-column prop="manager" label="负责人 / 说明" min-width="112">
                <template slot-scope="{ row }">
                  <span>{{ managerName(row) || '-' }}</span>
                  <div v-if="row.remark" class="text-muted">{{ row.remark }}</div>
                </template>
              </el-table-column>

              <el-table-column label="状态" width="70" align="center">
                <template slot-scope="{ row }">
                  <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'" effect="light" class="status-tag">
                    {{ statusText(row.status) }}
                  </el-tag>
                </template>
              </el-table-column>

              <el-table-column label="操作" width="170" align="center">
                <template slot-scope="{ row }">
                  <div class="row-actions">
                    <el-button v-if="$can('master.warehouse.edit')" type="text" size="mini" class="btn-action-edit" icon="el-icon-edit" @click.stop="editWarehouse(row)">编辑</el-button>
                    <el-button
                      v-if="$can('master.warehouse.edit')"
                      type="text"
                      size="mini"
                      :class="row.status === 'enabled' ? 'btn-action-disable' : 'btn-action-enable'"
                      @click.stop="toggleWarehouse(row)"
                    >
                      {{ row.status === 'enabled' ? '停用' : '启用' }}
                    </el-button>
                    <el-button
                      v-if="row.status !== 'enabled' && $can('master.warehouse.delete')"
                      type="text"
                      size="mini"
                      class="btn-action-delete"
                      icon="el-icon-delete"
                      @click.stop="deleteWarehouse(row)"
                    >
                      删除
                    </el-button>
                  </div>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <footer class="card-footer">
            <span class="footer-count-text">共 <strong>{{ warehousePage.total }}</strong> 个仓库</span>
          </footer>
        </aside>

        <!-- 右侧：当前主仓库全景档案与库位看板 -->
        <section class="location-card">
          <!-- 当前选中的主仓库全景档案卡片（四维档案全量呈现、实时库存资产联动、规划库区穿透） -->
          <div v-if="selectedWarehouse.id" class="wh-profile-card">
            <!-- 1. 顶部身份全景栏 -->
            <div class="wh-profile-top">
              <div class="wh-profile-main">
                <span class="wh-profile-avatar"><i class="el-icon-office-building" /></span>
                <div class="wh-profile-title-block">
                  <div class="wh-title-row">
                    <h2 class="wh-main-title">{{ selectedWarehouse.warehouse_name }}</h2>
                    <span class="font-tabular wh-main-code">{{ selectedWarehouse.warehouse_code }}</span>
                    <el-tag size="small" :type="warehouseTypeTag(selectedWarehouse.warehouse_type)" effect="plain" class="wh-type-badge">
                      {{ whTypeText(selectedWarehouse) }}
                    </el-tag>
                    <span class="wh-status-pill" :class="selectedWarehouse.status">
                      <i class="status-indicator-dot" />
                      {{ statusText(selectedWarehouse.status) }}
                    </span>
                    <span class="wh-id-pill font-tabular">#{{ selectedWarehouse.id }}</span>
                  </div>
                  <p v-if="warehouseTypes.length" class="wh-type-desc">
                    <i class="el-icon-info" />
                    {{ warehouseTypeDesc(selectedWarehouse.warehouse_type) }}
                  </p>
                </div>
              </div>

              <!-- 快捷操作栏 -->
              <div class="wh-profile-actions">
                <el-button size="small" icon="el-icon-refresh" class="btn-wh-refresh" :loading="inventoryLoading" @click="refreshWarehouseProfile">
                  刷新
                </el-button>
                <el-button v-if="$can('master.warehouse.edit')" size="small" icon="el-icon-edit" class="btn-wh-edit" @click="editWarehouse(selectedWarehouse)">
                  编辑主仓库
                </el-button>
                <el-button v-if="$can('master.location.create')" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" @click="openLocationCreate">
                  新增库位
                </el-button>
              </div>
            </div>

            <!-- 2. 四维全景档案矩阵（基础档案、权责时效、空间规划、实物库存） -->
            <div class="wh-specs-grid">
              <!-- 模块 1：基础档案 -->
              <div class="spec-card">
                <div class="spec-card-head">
                  <span class="spec-card-title"><i class="el-icon-tickets" /> 基础档案</span>
                  <span class="spec-card-tag">主数据</span>
                </div>
                <div class="spec-card-body">
                  <div class="spec-row">
                    <span class="spec-k">仓库编码</span>
                    <span class="spec-v font-tabular code-text">{{ selectedWarehouse.warehouse_code }}</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">仓库全称</span>
                    <span class="spec-v font-medium text-dark">{{ selectedWarehouse.warehouse_name }}</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">业务分类</span>
                    <span class="spec-v">{{ whTypeText(selectedWarehouse) }}</span>
                  </div>
                  <div class="spec-row"><span class="spec-k">管理范围</span><span class="spec-v">{{ scopeText(selectedWarehouse.management_scope) }}</span></div>
                  <div class="spec-row">
                    <span class="spec-k">实体状态</span>
                    <span class="spec-v" :class="selectedWarehouse.status === 'enabled' ? 'text-success' : 'text-muted'">
                      {{ selectedWarehouse.status === 'enabled' ? '正常启用' : '已停用' }}
                    </span>
                  </div>
                </div>
              </div>

              <!-- 模块 2：人员与时效 -->
              <div class="spec-card">
                <div class="spec-card-head">
                  <span class="spec-card-title"><i class="el-icon-user" /> 人员与时效</span>
                  <span class="spec-card-tag">权责追溯</span>
                </div>
                <div class="spec-card-body">
                  <div class="spec-row">
                    <span class="spec-k">仓管主管</span>
                    <span class="spec-v font-medium text-dark">
                      <i class="el-icon-user-solid user-icon" /> {{ managerName(selectedWarehouse) || '未指定负责人' }}
                    </span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">库区映射</span>
                    <span class="spec-v text-success"><i class="el-icon-check" /> 物理库区已对齐</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">建档时间</span>
                    <span class="spec-v font-tabular text-muted">{{ formatDate(selectedWarehouse.created_at) }}</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">最近维护</span>
                    <span class="spec-v font-tabular text-muted">{{ formatDate(selectedWarehouse.updated_at) }}</span>
                  </div>
                </div>
              </div>

              <!-- 模块 3：库区空间规划 -->
              <div class="spec-card">
                <div class="spec-card-head">
                  <span class="spec-card-title"><i class="el-icon-files" /> 库位空间规划</span>
                  <span class="spec-card-tag font-tabular">{{ locationStats.total || 0 }} 个库位</span>
                </div>
                <div class="spec-card-body">
                  <div class="spec-row">
                    <span class="spec-k">规划库区</span>
                    <span class="spec-v font-tabular">{{ areaOptions.length }} 个物理库区</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">通道与货架</span>
                    <span class="spec-v font-tabular">{{ uniqueAisleCount }} 通道 · {{ uniqueRackCount }} 货架</span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">混放策略</span>
                    <span class="spec-v font-tabular">
                      <span class="text-success">{{ mixedLocationCount }}</span> 混放 /
                      <span>{{ dedicatedLocationCount }}</span> 专放
                    </span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">库位启用率</span>
                    <span class="spec-v font-tabular text-success">{{ locationEnableRate }}% 正常在用</span>
                  </div>
                </div>
              </div>

              <!-- 模块 4：实物库存资产 -->
              <div v-if="$can('inventory.balance.view')" class="spec-card">
                <div class="spec-card-head">
                  <span class="spec-card-title"><i class="el-icon-box" /> 实物库存资产</span>
                  <span class="spec-card-tag">动态联动</span>
                </div>
                <div class="spec-card-body">
                  <div class="spec-row">
                    <span class="spec-k">在库物料</span>
                    <span class="spec-v font-tabular font-bold">{{ inventoryStats.item_count || 0 }} <small class="unit-text">种 SKU</small></span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">在库批次</span>
                    <span class="spec-v font-tabular font-bold">{{ inventoryStats.balance_line_count || 0 }} <small class="unit-text">批</small></span>
                  </div>
                  <div class="spec-row">
                    <span class="spec-k">在库实物总量</span>
                    <span class="spec-v font-tabular font-bold text-success">{{ inventoryStats.total_qty || 0 }}</span>
                  </div>
                  <div v-if="$can('inventory.amount.view')" class="spec-row">
                    <span class="spec-k">账面库存估值</span>
                    <span class="spec-v font-tabular font-bold text-dark">¥{{ formatCurrency(inventoryStats.inventory_value) }}</span>
                  </div>
                </div>
              </div>
            </div>

            <!-- 3. 规划库区快捷穿透条（快速过滤下方库位） -->
            <div class="wh-zone-nav-bar">
              <div class="zone-nav-left">
                <span class="zone-nav-title"><i class="el-icon-guide" /> 规划库区穿透：</span>
                <div class="zone-pills-list">
                  <button
                    type="button"
                    class="zone-pill-btn"
                    :class="{ 'is-active': !filters.area }"
                    @click="selectFilterArea('')"
                  >
                    全部库位 <span class="zone-count-pill">{{ locationStats.total || 0 }}</span>
                  </button>
                  <button
                    v-for="area in areaBreakdown"
                    :key="area.name"
                    type="button"
                    class="zone-pill-btn"
                    :class="{ 'is-active': filters.area === area.name }"
                    @click="selectFilterArea(area.name)"
                  >
                    {{ area.name }} <span class="zone-count-pill">{{ area.count }}</span>
                  </button>
                  <span v-if="!areaBreakdown.length" class="text-muted text-xs">（当前仓库尚未划分明确区域，编辑库位时可录入区域）</span>
                </div>
              </div>
              <div class="zone-nav-right">
                <span class="capacity-stat font-tabular">
                  <i class="el-icon-pie-chart" /> 标准库容总量：<strong>{{ totalCapacity.toLocaleString() }}</strong>
                </span>
              </div>
            </div>

            <!-- 4. 仓库补充说明与车间物理定位指引 -->
            <div class="wh-profile-remark-banner">
              <div class="remark-left">
                <i class="el-icon-location-information remark-icon" />
                <div class="remark-text-block">
                  <span class="remark-tag">仓库物理定位与管理指引</span>
                  <span class="remark-content-text">{{ selectedWarehouse.remark || '未录入车间具体物理位置与管理说明。' }}</span>
                </div>
              </div>
            </div>
          </div>

          <!-- 库位筛选工具栏 -->
          <div class="location-filter-toolbar">
            <div class="filter-fields">
              <div class="filter-item">
                <span class="filter-label">库位查询</span>
                <el-input
                  v-model.trim="filters.keyword"
                  size="small"
                  clearable
                  prefix-icon="el-icon-search"
                  placeholder="库位编码 / 库位名称..."
                />
              </div>
              <div class="filter-item">
                <span class="filter-label">区域</span>
                <el-select v-model="filters.area" size="small" clearable placeholder="全部区域" popper-class="wl-select-popper">
                  <el-option v-for="a in areaOptions" :key="a" :label="a" :value="a" />
                </el-select>
              </div>
              <div v-if="locationPurposes.length" class="filter-item">
                <span class="filter-label">用途</span>
                <el-select v-model="filters.location_purpose" size="small" clearable placeholder="全部用途" popper-class="wl-select-popper">
                  <el-option v-for="option in locationPurposes" :key="option.code" :value="option.code" :label="optionLabel(option)" />
                </el-select>
              </div>
              <div class="filter-item">
                <span class="filter-label">状态</span>
                <el-select v-model="filters.status" size="small" clearable placeholder="全部状态" popper-class="wl-select-popper">
                  <el-option label="正常启用" value="enabled" />
                  <el-option label="已停用" value="disabled" />
                </el-select>
              </div>
            </div>
            <div class="filter-actions">
              <el-button size="small" icon="el-icon-printer" :disabled="!selectedLabelLocations.length" @click="openLocationLabelPrint">打印标签</el-button>
              <el-button size="small" icon="el-icon-refresh-left" class="btn-theme-reset" @click="reset">重置</el-button>
            </div>
          </div>

          <!-- 库位数据表格 -->
          <div v-if="!selectedWarehouse.id" class="empty-wh-container">
            <i class="el-icon-office-building empty-icon" />
            <p>请先在左侧选择仓库，或点击右上角新增仓库。</p>
          </div>

          <div v-else class="table-wrap">
            <el-table
              ref="locationLabelTable"
              v-loading="loading"
              :data="filteredLocations"
              row-key="id"
              v-paged-scroll="loadMoreLocations"
              size="small"
              border
              empty-text="当前仓库下暂无库位档案，请点击上方「新增库位」录入。"
              class="enterprise-table warehouse-label-source"
              @row-click="handleLocationRowClick"
              @selection-change="selectedLabelLocations = $event"
            >
              <el-table-column type="selection" width="45" :reserve-selection="true" />
              <el-table-column prop="location_code" label="库位编码 / 名称" min-width="130">
                <template slot-scope="{ row }">
                  <span class="font-tabular code-chip" @click.stop="openLocation(row)">{{ row.location_code }}</span>
                  <div class="loc-name-text" :title="canEditLocation ? '点击编辑库位' : '点击查看库位'">{{ row.location_name }}</div>
                </template>
              </el-table-column>
              <el-table-column label="用途 / 状态" min-width="92" align="center">
                <template slot-scope="{ row }">
                  <div>{{ optionLabel(purposesByCode.get(row.location_purpose), row.location_purpose_label || row.location_purpose) }}</div>
                  <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'" effect="light" class="status-tag">
                    {{ statusText(row.status) }}
                  </el-tag>
                </template>
              </el-table-column>

              <el-table-column prop="area" label="库区位置" min-width="114">
                <template slot-scope="{ row }">
                  <span v-if="row.area" class="area-badge">{{ row.area }}</span>
                  <span v-if="row.aisle"> 通道 {{ row.aisle }}</span>
                  <div v-if="row.rack || row.level">货架 {{ row.rack || '—' }} · 层位 {{ row.level || '—' }}</div>
                  <span v-if="!row.area && !row.aisle && !row.rack && !row.level" class="text-muted">—</span>
                </template>
              </el-table-column>

              <el-table-column prop="standard_capacity" label="容量 / 混放" min-width="98" align="center">
                <template slot-scope="{ row }">
                  <div class="font-tabular">{{ Number(row.standard_capacity || 0).toLocaleString() }}</div>
                  <el-tag size="mini" :type="row.allow_mixed ? 'success' : 'info'" effect="plain">
                    {{ row.allow_mixed ? '允许混放' : '单品专放' }}
                  </el-tag>
                </template>
              </el-table-column>

              <el-table-column v-if="canEditLocation || $can('master.location.delete')" label="操作" width="170" align="center">
                <template slot-scope="{ row }">
                  <div class="row-actions">
                    <el-button v-if="canEditLocation" type="text" size="mini" class="btn-action-edit" icon="el-icon-edit" @click.stop="openLocation(row)">编辑</el-button>
                    <el-button
                      v-if="canEditLocation"
                      type="text"
                      size="mini"
                      :class="row.status === 'enabled' ? 'btn-action-disable' : 'btn-action-enable'"
                      @click.stop="toggleLocation(row)"
                    >
                      {{ row.status === 'enabled' ? '停用' : '启用' }}
                    </el-button>
                    <el-button
                      v-if="row.status !== 'enabled' && $can('master.location.delete')"
                      type="text"
                      size="mini"
                      class="btn-action-delete"
                      icon="el-icon-delete"
                      @click.stop="deleteLocation(row)"
                    >
                      删除
                    </el-button>
                  </div>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <footer class="card-footer">
            <span class="footer-count-text">当前仓库共 <strong>{{ locationPage.total }}</strong> 个库位</span>
          </footer>
        </section>
      </div>
    </div>

    <!-- 弹窗 1：新增 / 编辑仓库档案（免滚动紧凑弹窗） -->
    <el-dialog
      class="wl-dialog-shell"
      :visible.sync="warehouseDialogVisible"
      :title="warehouseDialogTitle"
      width="min(580px, calc(100vw - 32px))"
      top="12vh"
      custom-class="erp-modal-dialog warehouse-account-dialog"
      :close-on-click-modal="false"
    >
      <el-form ref="warehouseForm" :model="warehouseForm" :rules="warehouseRules" label-position="top" size="small" class="compact-modal-form">
        <div class="form-grid-2">
          <el-form-item label="仓库编码" prop="warehouse_code">
            <el-input v-model.trim="warehouseForm.warehouse_code" disabled class="font-tabular erp-system-number" placeholder="自动生成仓库编码" />
          </el-form-item>
          <el-form-item label="仓库名称" prop="warehouse_name">
            <el-input v-model.trim="warehouseForm.warehouse_name" placeholder="如 原材料一号总仓" />
          </el-form-item>
        </div>

        <div class="form-grid-2">
          <el-form-item label="仓库类型">
            <el-select v-model="warehouseForm.warehouse_type" class="full" popper-class="wl-select-popper">
              <el-option v-for="option in warehouseTypeOptions" :key="option.code" :value="option.code" :label="optionLabel(option)" />
            </el-select>
          </el-form-item>
          <el-form-item label="仓管负责人" prop="manager_user_id">
            <el-input :value="managerLabel" readonly placeholder="请选择员工" @click.native="managerPickerVisible = true" @keydown.native.enter.prevent="managerPickerVisible = true">
              <el-button slot="append" icon="el-icon-user" aria-label="选择仓管负责人" @click="managerPickerVisible = true" />
            </el-input>
            <el-button v-if="warehouseForm.manager_user_id || warehouseForm.manager" type="text" size="mini" @click="clearManager">清除负责人</el-button>
          </el-form-item>
        </div>

        <el-form-item label="管理范围" prop="management_scope">
          <el-select v-model="warehouseForm.management_scope" class="full" placeholder="选择工厂物料仓或办公用品仓" popper-class="wl-select-popper" :disabled="warehouseScopeLocked">
            <el-option label="工厂物料仓" value="factory" />
            <el-option label="办公用品仓" value="office" />
          </el-select>
        </el-form-item>

        <el-form-item label="仓库启用状态">
          <el-radio-group v-model="warehouseForm.status" class="status-radio-compact">
            <el-radio label="enabled"><span class="text-success"><i class="el-icon-circle-check" /> 正常启用</span></el-radio>
            <el-radio label="disabled"><span class="text-muted"><i class="el-icon-circle-close" /> 停用仓库</span></el-radio>
          </el-radio-group>
        </el-form-item>

        <el-form-item label="备注说明 / 地址定位">
          <el-input v-model="warehouseForm.remark" type="textarea" :rows="3" placeholder="补充说明仓库地址、管理规范或定位说明..." />
        </el-form-item>
      </el-form>

      <div slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-dialog-cancel" @click="warehouseDialogVisible = false">取消</el-button>
        <el-button size="small" type="success" :loading="saving" :disabled="warehouseNumberLoading || (!warehouseForm.id && !warehouseReservation)" class="btn-theme-create" icon="el-icon-check" @click="saveWarehouse">
          保存仓库档案
        </el-button>
      </div>
    </el-dialog>

    <warehouse-manager-picker :visible.sync="managerPickerVisible" :current="managerSelection" @selected="setManager" />

    <!-- 弹窗 2：库位详情与维护 -->
    <el-dialog
      class="wl-dialog-shell"
      :visible.sync="locationDialogVisible"
      :title="locationDialogTitle"
      width="680px"
      top="10vh"
      custom-class="erp-modal-dialog"
      :close-on-click-modal="false"
    >
      <el-form ref="locationForm" :model="locationForm" :rules="locationRules" :disabled="locationReadOnly" :hide-required-asterisk="locationReadOnly" label-position="top" size="small" class="compact-modal-form">
        <!-- 所属仓库徽标条 -->
        <div class="warehouse-anchor-banner">
          <i class="el-icon-office-building" />
          <span>所属仓库：<strong>{{ selectedWarehouse.warehouse_code || '-' }} · {{ selectedWarehouse.warehouse_name || '未选择' }}</strong> ({{ whTypeText(selectedWarehouse) }})</span>
        </div>

        <div class="form-grid-2">
          <el-form-item label="库位编码" prop="location_code">
            <el-input v-model.trim="locationForm.location_code" disabled class="font-tabular erp-system-number" placeholder="自动生成库位编码" />
          </el-form-item>
          <el-form-item label="库位名称" prop="location_name">
            <el-input v-model.trim="locationForm.location_name" placeholder="如 A区1号架1层位" />
          </el-form-item>
        </div>

        <div class="form-grid-4">
          <el-form-item label="区域 (Area)">
            <el-input v-model.trim="locationForm.area" :placeholder="locationReadOnly ? '—' : '如 A区'" />
          </el-form-item>
          <el-form-item label="通道 (Aisle)">
            <el-input v-model.trim="locationForm.aisle" class="font-tabular" :placeholder="locationReadOnly ? '—' : '如 01'" />
          </el-form-item>
          <el-form-item label="货架 (Rack)">
            <el-input v-model.trim="locationForm.rack" class="font-tabular" :placeholder="locationReadOnly ? '—' : '如 01'" />
          </el-form-item>
          <el-form-item label="层位 (Level)">
            <el-input v-model.trim="locationForm.level" class="font-tabular" :placeholder="locationReadOnly ? '—' : '如 01'" />
          </el-form-item>
        </div>

        <el-form-item label="库位用途">
          <el-input v-if="locationReadOnly" :value="optionLabel(currentPurpose, locationForm.location_purpose_label || locationForm.location_purpose)" readonly />
          <el-select v-else v-model="locationForm.location_purpose" class="full" popper-class="wl-select-popper">
            <el-option v-for="option in locationPurposeOptions" :key="option.code" :value="option.code" :label="optionLabel(option)" />
          </el-select>
          <div v-if="currentPurpose && !currentPurpose.is_system" class="purpose-note">
            常规非冻结存放区，可正常出库。{{ currentPurpose.enabled && currentPurpose.allow_transfer_target ? '允许' : '不允许' }}作为调拨目标。待发锁定或返修隔离请使用系统内置用途。
          </div>
        </el-form-item>
        <div class="form-grid-3">
          <el-form-item label="标准容量">
            <el-input-number v-model="locationForm.standard_capacity" :min="0" class="full font-tabular" controls-position="right" />
          </el-form-item>
          <el-form-item label="是否允许混放">
            <div class="switch-box-compact">
              <el-switch v-model="locationForm.allow_mixed" active-color="#008b4b" />
              <span class="text-xs">{{ locationForm.allow_mixed ? '允许混放' : '单品专放' }}</span>
            </div>
          </el-form-item>
          <el-form-item label="库位状态">
            <el-radio-group v-model="locationForm.status" class="status-radio-compact">
              <el-radio label="enabled"><span class="text-success">启用</span></el-radio>
              <el-radio label="disabled"><span class="text-muted">停用</span></el-radio>
            </el-radio-group>
          </el-form-item>
        </div>

        <el-form-item label="备注说明">
          <el-input v-model="locationForm.remark" type="textarea" :rows="2" :placeholder="locationReadOnly ? '—' : '补充说明该库位承重、存取方式或特殊存放限制...'" />
        </el-form-item>

        <div v-if="!locationReadOnly" class="dialog-note">
          <i class="el-icon-info" />
          <span>保存后更新库位基础档案，不影响历史库存结余与出入库流转记录。</span>
        </div>
      </el-form>

      <div slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-dialog-cancel" @click="locationDialogVisible = false">{{ locationReadOnly ? '关闭' : '取消' }}</el-button>
        <el-button v-if="!locationReadOnly" size="small" type="success" :loading="saving" :disabled="locationNumberLoading || (!locationForm.id && !locationReservation)" class="btn-theme-create" icon="el-icon-check" @click="saveLocation">
          保存库位档案
        </el-button>
      </div>
    </el-dialog>
    <warehouse-label-print-dialog :visible.sync="labelPrintVisible" :labels="printLabels" />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { sessionAccess } from '@/utils/routeAccess'
import { erpDateTime } from '../../../utils/dateTime'
import pagedScroll from '../../../directives/pagedScroll'
import { createPageState, queryPage } from '../../../utils/pagedQuery'
import { clearCreatePageReservation, reserveForCreatePage } from '../../../utils/documentNumberReservation'
import { deleteEntity, disableEntity, enableEntity, getEntity, listEntity, saveEntity } from '../../../api/erp/master'
import { getInventoryDictionaries, listInventoryBalances } from '../../../api/erp/inventory'
import WarehouseManagerPicker from '../../../components/master/WarehouseManagerPicker.vue'
import WarehouseLabelPrintDialog from '@/components/common/WarehouseLabelPrintDialog.vue'
import { createWarehouseLabel } from '@/utils/warehouseLabels'

// 滚动分页的两列都要保留已加载范围。用临时页按接口上限合并请求，拿齐后一次替换，
// 避免先缩到第一页导致滚动位置丢失；新的搜索或切换仓库仍可使旧请求失效。
async function queryBoardPage (state, request, params, append, preservePages) {
  if (!preservePages || state.page <= 1) return queryPage(state, request, params, append)
  const sequence = ++state.sequence
  const count = state.page * state.perPage
  const buffer = createPageState(Math.min(count, 100))
  state.loading = true
  try {
    const pageLimit = Math.ceil(count / buffer.perPage)
    for (let page = 1; page <= pageLimit; page++) {
      const data = await queryPage(buffer, request, params, page > 1)
      if (!data || sequence !== state.sequence || buffer.page !== page) return null
      if (page >= buffer.lastPage) break
    }
    const lastPage = Math.max(1, Math.ceil(buffer.total / state.perPage))
    Object.assign(state, {
      rows: buffer.rows.slice(0, count), total: buffer.total, page: Math.min(state.page, lastPage),
      lastPage, params: buffer.params, stats: buffer.stats, warehouseStats: buffer.warehouseStats
    })
    return state
  } finally {
    if (sequence === state.sequence) state.loading = false
  }
}

const emptyWh = () => ({
  id: null,
  warehouse_code: '',
  warehouse_name: '',
  warehouse_type: 'general',
  management_scope: 'factory',
  manager: '',
  manager_user_id: null,
  manager_user: null,
  expected_manager_user_id: null,
  status: 'enabled',
  remark: ''
})

const emptyLoc = () => ({
  id: null,
  warehouse_id: null,
  location_code: '',
  location_name: '',
  location_purpose: 'general',
  area: '',
  aisle: '',
  rack: '',
  level: '',
  standard_capacity: 0,
  allow_mixed: false,
  status: 'enabled',
  remark: ''
})

export default {
  mixins: [createTabRefreshMixin(function () {
    if (this.loading || this.saving || this.warehousePage.loading || this.locationPage.loading || this.inventoryLoading) return
    clearTimeout(this.warehouseSearchTimer)
    clearTimeout(this.locationSearchTimer)
    this.fetchAll({ preservePages: true })
  })],
  name: 'WarehouseLocationBoard',
  directives: { pagedScroll },
  components: { WarehouseManagerPicker, WarehouseLabelPrintDialog },
  data () {
    return {
      loading: false,
      saving: false,
      managerPickerVisible: false,
      viewMode: 'card',
      warehouseDialogVisible: false,
      locationDialogVisible: false,
      warehouseReservation: null,
      warehouseNumberLoading: false,
      locationReservation: null,
      locationNumberLoading: false,
      warehouses: [],
      warehousePage: createPageState(10),
      locationPage: createPageState(10),
      inventorySequence: 0,
      warehouseSearchTimer: null,
      locationSearchTimer: null,
      locations: [],
      selectedLabelLocations: [],
      labelPrintVisible: false,
      printLabels: [],
      selectedWarehouse: {},
      warehouseForm: emptyWh(),
      warehouseOriginalScope: null,
      locationForm: emptyLoc(),
      locationPurposes: [],
      warehouseTypes: [],
      warehouseTypeFilter: '',
      originalType: '',
      originalPurpose: '',
      warehouseKeyword: '',
      warehouseManagementScope: '',
      warehouseScopeSequence: 0,
      filters: { keyword: '', area: '', location_purpose: '', status: '' },
      inventoryLoading: false,
      inventoryStats: {
        item_count: 0,
        balance_line_count: 0,
        total_qty: 0,
        inventory_value: 0
      },
      warehouseRules: {
        warehouse_code: [{ required: true, message: '请输入仓库编码', trigger: 'blur' }],
        warehouse_name: [{ required: true, message: '请输入仓库名称', trigger: 'blur' }],
        management_scope: [{ required: true, message: '请选择仓库管理范围', trigger: 'change' }]
      },
      locationRules: {
        location_code: [{ required: true, message: '请输入库位编码', trigger: 'blur' }],
        location_name: [{ required: true, message: '请输入库位名称', trigger: 'blur' }]
      }
    }
  },
  computed: {
    typesByCode () { return new Map(this.warehouseTypes.map(row => [row.code, row])) },
    purposesByCode () { return new Map(this.locationPurposes.map(row => [row.code, row])) },
    warehouseTypeOptions () { return this.warehouseTypes.filter(row => row.enabled || row.code === this.originalType) },
    locationPurposeOptions () { return this.locationPurposes.filter(row => row.enabled || row.code === this.originalPurpose) },
    currentPurpose () { return this.purposesByCode.get(this.locationForm.location_purpose) },
    warehouseScopeLocked () {
      return !!this.warehouseForm.id && ['factory', 'office'].includes(this.warehouseOriginalScope)
    },
    locationStats () { return this.locationPage.warehouseStats },
    managerSelection () {
      return this.warehouseForm.manager_user ? { ...this.warehouseForm.manager_user, id: this.warehouseForm.manager_user_id } : null
    },
    managerLabel () {
      const account = this.warehouseForm.manager_user
      if (!account) return this.warehouseForm.manager ? `${this.warehouseForm.manager}（请选择员工账号）` : ''
      const disabled = !['normal', 'active'].includes((account.status || '').trim().toLowerCase())
      return `${account.nickname || account.username}（${account.username || account.legacy_id}）${disabled ? ' · 已停用' : ''}`
    },
    warehouseDialogTitle () {
      return this.warehouseForm.id ? `编辑仓库档案 - ${this.warehouseForm.warehouse_name}` : '新增实体仓库档案'
    },
    canEditLocation () {
      return this.$can('master.warehouse.edit')
    },
    locationReadOnly () {
      return this.locationForm.id ? !this.canEditLocation : !this.$can('master.location.create')
    },
    locationDialogTitle () {
      if (!this.locationForm.id) return '新增库位档案'
      return `${this.locationReadOnly ? '库位详情' : '编辑库位档案'} - ${this.locationForm.location_code}`
    },
    filteredWarehouses () {
      return this.warehouses
    },
    currentLocations () {
      return this.locations
    },
    enabledLocationCount () {
      return Number(this.locationStats.enabled || 0)
    },
    disabledLocationCount () {
      return Number(this.locationStats.disabled || 0)
    },
    mixedLocationCount () {
      return Number(this.locationStats.mixed || 0)
    },
    dedicatedLocationCount () {
      return Math.max(0, Number(this.locationStats.total || 0) - this.mixedLocationCount)
    },
    totalCapacity () {
      return Number(this.locationStats.capacity || 0)
    },
    areaBreakdown () {
      return this.locationStats.areas || []
    },
    uniqueAisleCount () {
      return Number(this.locationStats.aisle_count || 0)
    },
    uniqueRackCount () {
      return Number(this.locationStats.rack_count || 0)
    },
    locationEnableRate () {
      return this.locationStats.total ? Math.round(this.enabledLocationCount / this.locationStats.total * 100) : 0
    },
    filteredLocations () {
      return this.currentLocations
    },
    areaOptions () {
      return this.areaBreakdown.map(area => area.name)
    }
  },
  watch: {
    warehouseKeyword () {
      clearTimeout(this.warehouseSearchTimer)
      this.warehouseSearchTimer = setTimeout(() => this.loadWarehouses(), 250)
    },
    filters: {
      deep: true,
      handler () {
        clearTimeout(this.locationSearchTimer)
        this.locationSearchTimer = setTimeout(() => this.loadLocations(), 200)
      }
    }
  },
  beforeDestroy () {
    clearTimeout(this.warehouseSearchTimer)
    clearTimeout(this.locationSearchTimer)
  },
  created () {
    this.fetchAll()
  },
  methods: {
    handleLocationRowClick (row, column) {
      if (column && column.type === 'selection') return
      this.openLocation(row)
    },
    clearLocationLabelSelection () {
      this.selectedLabelLocations = []
      if (this.$refs.locationLabelTable) this.$refs.locationLabelTable.clearSelection()
    },
    openLocationLabelPrint () {
      try {
        this.printLabels = this.selectedLabelLocations.map(row => createWarehouseLabel('location', row, { warehouse_name: this.selectedWarehouse.warehouse_name }))
        this.labelPrintVisible = true
      } catch (error) { this.$message.error(error.message || '标签数据不完整，请刷新后重试。') }
    },
    scopeText (scope) { return scope === 'office' ? '办公用品仓' : scope === 'factory' ? '工厂物料仓' : '待明确范围' },
    async changeWarehouseScope () {
      this.clearLocationLabelSelection()
      const sequence = ++this.warehouseScopeSequence
      clearTimeout(this.warehouseSearchTimer)
      this.warehousePage = createPageState(10)
      this.warehouses = []
      this.selectedWarehouse = {}
      this.locations = []
      this.locationPage = createPageState(10)
      ++this.inventorySequence
      this.inventoryStats = { item_count: 0, balance_line_count: 0, total_qty: 0, inventory_value: 0 }
      this.inventoryLoading = false
      await this.loadWarehouses()
      if (sequence === this.warehouseScopeSequence) await this.selectWarehouse(this.warehouses[0] || {})
    },
    managerName (warehouse) {
      if (!warehouse) return ''
      const account = warehouse.manager_user
      return (account && (account.nickname || account.username)) || warehouse.manager || ''
    },
    setManager (account) {
      this.warehouseForm.manager_user_id = account.id
      this.warehouseForm.manager_user = { ...account, legacy_id: account.id }
      this.warehouseForm.manager = account.nickname || account.username
    },
    clearManager () {
      this.warehouseForm.manager_user_id = null; this.warehouseForm.manager_user = null; this.warehouseForm.manager = ''
    },
    async loadWarehouses (append = false, preservePages = false) {
      const state = this.warehousePage
      try {
        const data = await queryBoardPage(state, params => listEntity('warehouses', params), {
          warehouse_type: this.warehouseTypeFilter || undefined,
          keyword: this.warehouseKeyword, management_scope: this.warehouseManagementScope || undefined, include_location_summary: 1
        }, append, preservePages)
        if (data && state === this.warehousePage) this.warehouses = state.rows
      } catch (e) { this.$message.error(e.userMessage || '仓库列表加载失败') }
    },
    loadMoreWarehouses () { return this.loadWarehouses(true) },
    async loadLocations (append = false, preservePages = false) {
      const warehouseId = this.selectedWarehouse.id
      if (!warehouseId) { this.locations = []; this.locationPage = createPageState(10); return }
      const state = this.locationPage
      try {
        const data = await queryBoardPage(state, params => listEntity('locations', params), {
          warehouse_id: warehouseId, ...this.filters, include_stats: 1
        }, append, preservePages)
        if (data && state === this.locationPage) this.locations = state.rows
      } catch (e) { this.$message.error(e.userMessage || '库位加载失败') }
    },
    loadMoreLocations () { return this.loadLocations(true) },
    async fetchAll ({ preservePages = false } = {}) {
      this.loading = true
      const scope = this.warehouseScopeSequence
      try {
        // 只有仓库库位菜单时仍可查看档案，直接显示分页结果中的名称，不请求完整配置。
        const business = sessionAccess().permissions.some(code => /^(inventory\.[\w-]+|master\.(warehouse|location|import)|purchase\.quality|production\.[\w-]+)\./.test(code))
        if (business || this.$can(['system.third_party_service.manage', 'system.third_party_service.view'])) {
          const { data } = await getInventoryDictionaries()
          if (this._isDestroyed) return
          this.warehouseTypes = data.data.warehouse_types
          this.locationPurposes = data.data.location_purposes
        }
        if (!this.typesByCode.has(this.warehouseTypeFilter)) this.warehouseTypeFilter = ''
        if (!this.purposesByCode.has(this.filters.location_purpose)) this.filters.location_purpose = ''
        if (scope !== this.warehouseScopeSequence) return
        await this.loadWarehouses(false, preservePages)
        if (scope !== this.warehouseScopeSequence || this._isDestroyed) return
        const selectedId = this.selectedWarehouse.id
        let selected = this.warehouses.find(row => Number(row.id) === Number(selectedId))
        // 当前仓库可能在列表后续页或搜索范围之外，刷新不能悄悄切换成第一页仓库。
        if (!selected && selectedId) {
          try { selected = (await getEntity('warehouses', selectedId, { include_location_summary: 1 })).data }
          catch (e) { if (!e.response || e.response.status !== 404) throw e }
        }
        if (scope !== this.warehouseScopeSequence || this._isDestroyed || selectedId !== this.selectedWarehouse.id) return
        if (!selected && this.locationDialogVisible) return
        await this.selectWarehouse(selected || this.warehouses[0] || {}, preservePages)
      } catch (e) { this.$message.error(e.userMessage || '仓库与库位加载失败') }
      finally { this.loading = false }
    },
    async fetchInventoryStats (warehouseId) {
      if (!this.$can('inventory.balance.view')) return
      const sequence = ++this.inventorySequence
      if (!warehouseId) {
        this.inventoryStats = { item_count: 0, balance_line_count: 0, total_qty: 0, inventory_value: 0 }
        return
      }
      this.inventoryLoading = true
      try {
        const { data } = await listInventoryBalances({ warehouse_id: warehouseId, per_page: 10, include_quantity_summary: 1 })
        if (sequence !== this.inventorySequence) return
        const stats = data.stats || {}
        const quantities = stats.quantity_by_unit || []
        this.inventoryStats = {
          item_count: stats.item_count || 0,
          balance_line_count: stats.balance_line_count || 0,
          total_qty: quantities.length ? quantities.map(row => `${String(row.quantity).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1')} ${row.unit_name}`).join(' / ') : 0,
          inventory_value: stats.inventory_value == null ? null : Number(stats.inventory_value)
        }
      } catch (e) {
        if (sequence !== this.inventorySequence) return
        this.inventoryStats = { item_count: '—', balance_line_count: '—', total_qty: '—', inventory_value: null }
        this.$message.error(e.userMessage || '库存统计加载失败')
      } finally { if (sequence === this.inventorySequence) this.inventoryLoading = false }
    },
    async refreshWarehouseProfile () {
      await this.fetchAll()
      this.$message.success('主仓库全量档案与在库指标已刷新')
    },
    async selectWarehouse (row, preservePages = false) {
      const changed = Number(row.id) !== Number(this.selectedWarehouse.id)
      this.selectedWarehouse = { ...row }
      if (changed) {
        this.clearLocationLabelSelection()
        this.filters.area = ''
        this.locationPage = createPageState(10)
        this.locations = []
      }
      await this.$nextTick()
      clearTimeout(this.locationSearchTimer)
      await Promise.all([this.loadLocations(false, preservePages === true && !changed), this.fetchInventoryStats(row.id)])
    },
    selectFilterArea (area) {
      this.filters.area = area === this.filters.area ? '' : area
    },
    reset () {
      this.filters = { keyword: '', area: '', location_purpose: '', status: '' }
    },
    async openWarehouseCreate () {
      this.originalType = ''
      this.warehouseOriginalScope = null
      this.warehouseForm = { ...emptyWh(), management_scope: this.warehouseManagementScope || 'factory' }
      const form = this.warehouseForm
      this.warehouseReservation = null
      this.warehouseNumberLoading = true
      this.warehouseDialogVisible = true
      this.$nextTick(() => { if (this.$refs.warehouseForm) this.$refs.warehouseForm.clearValidate() })
      try {
        const reservation = await reserveForCreatePage('warehouse', '/master/warehouses/create')
        if (form !== this.warehouseForm || !this.warehouseDialogVisible) return
        this.warehouseReservation = reservation
        form.warehouse_code = reservation.document_no
      } catch (error) {
        if (form === this.warehouseForm && this.warehouseDialogVisible) this.$message.error(error.userMessage || '仓库编码生成失败，请重新打开新增窗口')
      } finally {
        if (form === this.warehouseForm) this.warehouseNumberLoading = false
      }
    },
    editWarehouse (row) {
      this.originalType = row.warehouse_type
      this.warehouseReservation = null
      this.warehouseNumberLoading = false
      this.warehouseOriginalScope = row.management_scope || null
      this.warehouseForm = { ...emptyWh(), ...row, expected_manager_user_id: row.manager_user_id || null }
      this.warehouseDialogVisible = true
      this.$nextTick(() => { if (this.$refs.warehouseForm) this.$refs.warehouseForm.clearValidate() })
    },
    saveWarehouse () {
      if (this.saving || this.warehouseNumberLoading || (!this.warehouseForm.id && !this.warehouseReservation)) return
      if (this.warehouseForm.manager && !this.warehouseForm.manager_user_id) return this.$message.warning('请重新选择仓管负责人，或清除原负责人')
      this.$refs.warehouseForm.validate(async ok => {
        if (!ok) return
        this.saving = true
        try {
          const payload = { ...this.warehouseForm }
          delete payload.manager
          delete payload.manager_user
          delete payload.locations
          const reservation = this.warehouseReservation
          if (!payload.id) {
            payload.reservation_token = reservation.reservation_token
            payload.creation_session_id = reservation.creation_session_id
          }
          await saveEntity('warehouses', payload)
          if (!payload.id) clearCreatePageReservation(reservation)
          this.$message.success('仓库档案已保存')
          this.warehouseDialogVisible = false
          await this.fetchAll()
        } catch (e) {
          this.$message.error(e.userMessage || '仓库保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async openLocationCreate () {
      this.originalPurpose = ''
      if (!this.$can('master.location.create')) return
      if (!this.selectedWarehouse.id) return this.$message.warning('请先在左侧选择仓库')
      this.locationForm = { ...emptyLoc(), warehouse_id: this.selectedWarehouse.id }
      const form = this.locationForm
      this.locationReservation = null
      this.locationNumberLoading = true
      this.locationDialogVisible = true
      this.$nextTick(() => { if (this.$refs.locationForm) this.$refs.locationForm.clearValidate() })
      try {
        const reservation = await reserveForCreatePage('location', '/master/locations/create')
        if (form !== this.locationForm || !this.locationDialogVisible) return
        this.locationReservation = reservation
        form.location_code = reservation.document_no
      } catch (error) {
        if (form === this.locationForm && this.locationDialogVisible) this.$message.error(error.userMessage || '库位编码生成失败，请重新打开新增窗口')
      } finally {
        if (form === this.locationForm) this.locationNumberLoading = false
      }
    },
    openLocation (row) {
      if (!row.id) return
      this.originalPurpose = row.location_purpose
      this.locationReservation = null
      this.locationNumberLoading = false
      this.locationForm = {
        ...emptyLoc(),
        ...row,
        allow_mixed: !!row.allow_mixed,
        standard_capacity: Number(row.standard_capacity || 0)
      }
      this.locationDialogVisible = true
      this.$nextTick(() => { if (this.$refs.locationForm) this.$refs.locationForm.clearValidate() })
    },
    saveLocation () {
      if (this.locationReadOnly || this.saving || this.locationNumberLoading || (!this.locationForm.id && !this.locationReservation)) return
      this.$refs.locationForm.validate(async ok => {
        if (!ok || !this.$can(this.locationForm.id ? 'master.warehouse.edit' : 'master.location.create')) return
        this.saving = true
        try {
          const payload = { ...this.locationForm }
          const reservation = this.locationReservation
          if (!payload.id) {
            payload.reservation_token = reservation.reservation_token
            payload.creation_session_id = reservation.creation_session_id
          }
          await saveEntity('locations', payload)
          if (!payload.id) clearCreatePageReservation(reservation)
          this.$message.success('库位档案已保存')
          this.locationDialogVisible = false
          await this.fetchAll()
        } catch (e) {
          this.$message.error(e.userMessage || '库位保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async toggleWarehouse (row) {
      const enabling = row.status !== 'enabled'
      try {
        await this.$confirm(enabling ? `确认启用仓库 ${row.warehouse_code} / ${row.warehouse_name}？` : `确认停用仓库 ${row.warehouse_code} / ${row.warehouse_name}？`, '仓库状态确认', { type: 'warning' })
        if (enabling) await enableEntity('warehouses', row.id)
        else await disableEntity('warehouses', row.id)
        this.$message.success(enabling ? '仓库已启用' : '仓库已停用')
        await this.fetchAll()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '仓库状态更新失败')
      }
    },
    async deleteWarehouse (row) {
      try {
        await this.$confirm(`确认删除仓库 ${row.warehouse_code} / ${row.warehouse_name}？若已有库位或历史出入库记录，系统将安全拦截。`, '删除仓库', {
          type: 'warning',
          confirmButtonText: '确认删除'
        })
        await deleteEntity('warehouses', row.id)
        this.$message.success('仓库已删除')
        if (this.selectedWarehouse.id === row.id) this.selectedWarehouse = {}
        await this.fetchAll()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '仓库删除失败')
      }
    },
    async toggleLocation (row) {
      if (!this.canEditLocation) return
      const enabling = row.status !== 'enabled'
      try {
        await this.$confirm(enabling ? `确认启用库位 ${row.location_code}？` : `确认停用库位 ${row.location_code}？`, '库位状态确认', { type: 'warning' })
        if (enabling) await enableEntity('locations', row.id)
        else await disableEntity('locations', row.id)
        this.$message.success(enabling ? '库位已启用' : '库位已停用')
        await this.fetchAll()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '库位状态更新失败')
      }
    },
    async deleteLocation (row) {
      try {
        await this.$confirm(`确认删除库位 ${row.location_code} / ${row.location_name}？若当前库位存在库存结余，系统将安全拦截。`, '删除库位', {
          type: 'warning',
          confirmButtonText: '确认删除'
        })
        await deleteEntity('locations', row.id)
        this.$message.success('库位已删除')
        await this.fetchAll()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '库位删除失败')
      }
    },
    locationCount (id) {
      const warehouse = this.warehouses.find(row => Number(row.id) === Number(id))
      return Number((warehouse && warehouse.locations_count) || 0)
    },
    warehouseAreaCount (whId) {
      const warehouse = this.warehouses.find(row => Number(row.id) === Number(whId))
      return Number((warehouse && warehouse.area_count) || 0)
    },
    warehouseRowClass ({ row }) {
      return row.id === this.selectedWarehouse.id ? 'selected-row' : ''
    },
    optionLabel (row, fallback) {
      return row ? row.label + (row.enabled ? '' : '（已停用）') : fallback || '—'
    },
    whTypeText (row) { return this.optionLabel(this.typesByCode.get(row.warehouse_type), row.warehouse_type_label || row.warehouse_type) },
    warehouseTypeTag (v) { return this.typesByCode.get(v)?.enabled ? 'success' : 'info' },
    warehouseTypeDesc (v) {
      const type = this.typesByCode.get(v)
      if (!type) return '当前仓库保留历史类型。'
      if (!type.enabled) return '此类型已停用，可保留原值或改用已启用的仓库类型。'
      return type.is_system ? '系统内置仓库类型' : '自定义仓库类型'
    },
    statusText (v) {
      return v === 'disabled' ? '停用' : '启用'
    },
    formatDate (v) {
      return v ? erpDateTime(v, 16) : '-'
    },
    formatCurrency (val) {
      if (val === null || val === undefined || val === '') return '—'
      const num = Number(val || 0)
      return num.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    }
  }
}
</script>

<style scoped>
.wl-page,
.wl-dialog-shell,
.wl-page ::v-deep *,
.wl-dialog-shell ::v-deep * {
  box-sizing: border-box;
}

.wl-workspace *,
.wl-dialog-shell,
.wl-dialog-shell *,
.compact-modal-form,
.compact-modal-form * {
  min-width: 0;
}

.wl-page {
  position: relative;
  min-height: calc(100vh - 52px);
  background: #f8fafc;
  width: 100%;
  min-width: 0;
  box-sizing: border-box;
}

.wl-workspace {
  padding: 16px 20px 24px;
  width: 100%;
  min-width: 0;
  box-sizing: border-box;
}

/* 页面头部 */
.page-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px 16px;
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
  flex: 1 1 280px;
}

.head-icon {
  width: 38px;
  height: 38px;
  flex-shrink: 0;
  border-radius: 8px;
  background: #f0fdf4;
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}

.title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.total-tag,
.sub-total-tag {
  border-radius: 4px;
  font-weight: 500;
  white-space: nowrap;
  flex-shrink: 0;
}

.head-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
  margin-left: auto;
  max-width: 100%;
}

.head-actions .el-button,
.wh-profile-actions .el-button,
.wh-card-actions .el-button,
.filter-actions .el-button,
.dialog-footer .el-button {
  margin-left: 0;
  flex-shrink: 0;
  white-space: nowrap;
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

.btn-theme-outline {
  border-color: #86efac !important;
  color: #166534 !important;
  background: #f0fdf4 !important;
}

.btn-theme-outline:hover {
  border-color: #008b4b !important;
  color: #00763f !important;
  background: #dcfce7 !important;
}

/* 左侧仓库列表与可收缩的主仓库详情 */
.board-layout-grid {
  display: grid;
  grid-template-columns: minmax(300px, 340px) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}

.board-layout-grid.warehouse-table-mode {
  grid-template-columns: minmax(0, 1fr);
}

.warehouse-table-mode .warehouse-card > .table-wrap {
  max-height: 360px;
}

.warehouse-card,
.location-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  overflow: hidden;
}

.card-header {
  padding: 12px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  background: #fafbfc;
  border-bottom: 1px solid #e2e8f0;
}

.card-header-left {
  display: flex;
  align-items: center;
  gap: 8px;
}

.card-header-right {
  flex-shrink: 0;
}

.card-title-icon {
  color: #008b4b;
  font-size: 16px;
}

.card-title-text {
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}

.card-search-bar {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
  gap: 8px;
  padding: 10px 14px;
  background: #ffffff;
  border-bottom: 1px solid #f1f5f9;
}
.card-search-bar > .el-input {
  grid-column: 1 / -1;
}
.card-search-bar .el-input,
.card-search-bar .el-select {
  width: 100%;
  min-width: 0;
}

.view-toggle ::v-deep .el-radio-button__inner {
  padding: 5px 8px;
}

.view-toggle ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

.view-toggle ::v-deep .el-radio-button:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio-button__inner {
  box-shadow: 0 0 2px 2px rgba(0, 139, 75, 0.4);
}

/* 左侧仓库卡片式列表 */
.wh-card-list {
  max-height: 720px;
  overflow-y: auto;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  background: #f8fafc;
}

.warehouse-card > .table-wrap {
  max-height: 720px;
  overflow-y: auto;
}

.wh-item-card {
  flex-shrink: 0;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px 14px;
  cursor: pointer;
  transition: all 0.15s ease;
  position: relative;
}

.wh-item-card:hover {
  border-color: #86efac;
  box-shadow: 0 2px 6px rgba(0, 139, 75, 0.08);
}

.wh-item-card.is-active {
  background: #f0fdf4;
  border-color: #86efac;
  box-shadow: inset 4px 0 0 #008b4b, 0 2px 8px rgba(0, 139, 75, 0.1);
}

.wh-card-top {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 8px;
}

.wh-card-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.wh-card-title {
  flex: 1 1 150px;
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
  overflow-wrap: anywhere;
}

.wh-card-title-row .el-tag,
.wh-card-badges-row > * {
  flex-shrink: 0;
  white-space: nowrap;
}

.wh-item-card.is-active .wh-card-title {
  color: #00763f;
}

.wh-card-badges-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.wh-card-loc-pill,
.wh-card-area-pill {
  font-size: 11px;
  color: #475569;
  background: #f1f5f9;
  padding: 1px 6px;
  border-radius: 3px;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  flex-shrink: 0;
  white-space: nowrap;
}

.wh-card-area-pill {
  color: #047857;
  background: #ecfdf5;
  border: 1px solid #d1fae5;
}

.wh-card-remark {
  font-size: 11px;
  color: #64748b;
  background: #f8fafc;
  padding: 4px 8px;
  border-radius: 4px;
  border-left: 2px solid #10b981;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  gap: 4px;
}

.wh-card-bottom {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
  font-size: 12px;
  color: #64748b;
}

.wh-card-manager {
  display: flex;
  align-items: center;
  gap: 4px;
  flex: 1 1 130px;
  overflow-wrap: anywhere;
}

.wh-card-manager i {
  flex-shrink: 0;
}

.wh-card-manager strong {
  color: #1e293b;
}

.wh-card-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  margin-left: auto;
}

.empty-wh-list {
  padding: 40px 20px;
  text-align: center;
  color: #94a3b8;
  font-size: 12px;
}

.empty-wh-list i {
  font-size: 32px;
  margin-bottom: 8px;
  color: #cbd5e1;
}

/* 右侧主仓库全景卡片 */
.wh-profile-card {
  padding: 16px 20px;
  background: #ffffff;
  border-bottom: 1px solid #e2e8f0;
}

.wh-profile-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px 16px;
  flex-wrap: wrap;
}

.wh-profile-main {
  display: flex;
  align-items: flex-start;
  gap: 14px;
  flex: 1 1 280px;
  min-width: 0;
}

.wh-profile-avatar {
  width: 48px;
  height: 48px;
  border-radius: 8px;
  background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%);
  color: #008b4b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 26px;
  border: 1px solid #bbf7d0;
  flex-shrink: 0;
  box-shadow: 0 1px 3px rgba(0, 139, 75, 0.08);
}

.wh-profile-title-block {
  display: flex;
  flex-direction: column;
  gap: 4px;
  flex: 1;
  min-width: 0;
}

.wh-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.wh-main-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
  letter-spacing: -0.01em;
  overflow-wrap: anywhere;
}

.wh-main-code,
.wh-type-badge,
.wh-status-pill,
.wh-id-pill {
  white-space: nowrap;
  flex-shrink: 0;
}

.wh-main-code {
  padding: 2px 8px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  font-size: 13px;
  font-weight: 600;
  color: #00763f;
}

.wh-type-badge {
  font-weight: 500;
}

.wh-card-badges-row .type-tag,
.wh-title-row .wh-type-badge,
.enterprise-table .type-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 18px;
}

.wh-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  font-weight: 600;
  padding: 2px 8px;
  border-radius: 12px;
}

.wh-status-pill.enabled {
  background: #f0fdf4;
  color: #166534;
  border: 1px solid #bbf7d0;
}

.wh-status-pill.disabled {
  background: #f1f5f9;
  color: #64748b;
  border: 1px solid #cbd5e1;
}

.status-indicator-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #10b981;
  flex-shrink: 0;
}

.wh-status-pill.disabled .status-indicator-dot {
  background: #94a3b8;
}

.wh-id-pill {
  font-size: 11px;
  color: #94a3b8;
  background: #f8fafc;
  padding: 2px 6px;
  border-radius: 3px;
  border: 1px solid #e2e8f0;
}

.wh-type-desc {
  margin: 2px 0 0 0;
  font-size: 12px;
  color: #64748b;
  line-height: 1.5;
  display: flex;
  align-items: flex-start;
  gap: 5px;
}

.wh-type-desc i {
  color: #008b4b;
  flex-shrink: 0;
  line-height: inherit;
}

.wh-profile-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  margin-left: auto;
  max-width: 100%;
}

.btn-wh-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
  background: #ffffff !important;
}

.btn-wh-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
  background: #f0fdf4 !important;
}

.btn-wh-edit {
  border-color: #cbd5e1 !important;
  color: #008b4b !important;
  background: #ffffff !important;
}

.btn-wh-edit:hover {
  border-color: #008b4b !important;
  background: #f0fdf4 !important;
}

/* 四维全景档案矩阵网格 */
.wh-specs-grid {
  margin-top: 14px;
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}

.spec-card {
  background: #fafbfc;
  border: 1px solid #e2e8f0;
  border-top: 3px solid #008b4b;
  border-radius: 6px;
  padding: 10px;
  transition: all 0.2s ease;
}

.spec-card:hover {
  background: #ffffff;
  border-color: #bbf7d0;
  border-top-color: #008b4b;
  box-shadow: 0 2px 8px rgba(0, 139, 75, 0.08);
}

.spec-card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  margin-bottom: 8px;
  padding-bottom: 6px;
  border-bottom: 1px dashed #e2e8f0;
}

.spec-card-title {
  font-size: 12px;
  font-weight: 700;
  color: #1e293b;
  display: flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
  white-space: nowrap;
}

.spec-card-title i {
  color: #008b4b;
  font-size: 13px;
}

.spec-card-tag {
  font-size: 10px;
  color: #008b4b;
  background: #f0fdf4;
  padding: 1px 6px;
  border-radius: 10px;
  border: 1px solid #dcfce7;
  flex-shrink: 0;
  white-space: nowrap;
}

.spec-card-body {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.spec-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  font-size: 12px;
  gap: 4px 8px;
}

.spec-k {
  color: #64748b;
  flex-shrink: 0;
  white-space: nowrap;
}

.spec-v {
  color: #0f172a;
  text-align: right;
  flex: 1 1 auto;
  overflow-wrap: anywhere;
}

.code-text {
  color: #00763f;
  font-weight: 600;
}

.user-icon {
  color: #008b4b;
  margin-right: 2px;
}

.unit-text {
  font-size: 10px;
  font-weight: normal;
  color: #64748b;
  margin-left: 2px;
}

/* 规划库区快捷穿透条 */
.wh-zone-nav-bar {
  margin-top: 12px;
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.zone-nav-left {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  flex: 1 1 260px;
}

.zone-nav-title {
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}

.zone-nav-title i {
  color: #008b4b;
}

.zone-pills-list {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  flex: 1 1 220px;
}

.zone-pill-btn {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 3px 10px;
  border-radius: 14px;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  transition: all 0.15s ease;
  font-family: inherit;
  max-width: 100%;
  overflow-wrap: anywhere;
}

.zone-pill-btn:hover {
  border-color: #008b4b;
  color: #008b4b;
  background: #f0fdf4;
}

.zone-pill-btn.is-active {
  background: #008b4b;
  border-color: #008b4b;
  color: #ffffff;
  font-weight: 600;
}

.zone-count-pill {
  font-size: 10px;
  padding: 0 5px;
  border-radius: 10px;
  background: #f1f5f9;
  color: #475569;
  font-family: inherit;
  flex-shrink: 0;
}

.zone-pill-btn.is-active .zone-count-pill {
  background: rgba(255, 255, 255, 0.25);
  color: #ffffff;
}

.zone-nav-right {
  flex-shrink: 0;
  max-width: 100%;
}

.capacity-stat {
  font-size: 12px;
  color: #475569;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex-wrap: wrap;
}

.capacity-stat i {
  color: #008b4b;
}

.capacity-stat strong {
  color: #0f172a;
}

/* 仓库物理定位指引 */
.wh-profile-remark-banner {
  margin-top: 10px;
  padding: 8px 14px;
  background: #fafbfc;
  border: 1px dashed #cbd5e1;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
}

.remark-left {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1 1 280px;
  min-width: 0;
}

.remark-icon {
  color: #008b4b;
  font-size: 16px;
  flex-shrink: 0;
}

.remark-text-block {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 12px;
}

.remark-tag {
  font-weight: 600;
  color: #047857;
  background: #ecfdf5;
  padding: 1px 6px;
  border-radius: 3px;
  border: 1px solid #d1fae5;
  white-space: nowrap;
}

.remark-content-text {
  color: #334155;
  line-height: 1.4;
  overflow-wrap: anywhere;
}

/* 库位筛选工具栏 */
.location-filter-toolbar {
  padding: 10px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  background: #fafbfc;
  border-bottom: 1px solid #e2e8f0;
}

.filter-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 185px), 1fr));
  align-items: center;
  gap: 12px;
  flex: 1 1 100%;
  max-width: 100%;
}

.filter-item {
  display: flex;
  align-items: center;
  gap: 8px;
  max-width: 100%;
}

.filter-label {
  font-size: 12px;
  color: #64748b;
  white-space: nowrap;
  flex-shrink: 0;
}

.filter-item .el-input,
.filter-item .el-select {
  width: 100%;
  max-width: 100%;
}

.filter-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  margin-left: auto;
  max-width: 100%;
}

.btn-theme-reset {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}

.btn-theme-reset:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

/* 表格主体通用 */
.table-wrap {
  width: 100%;
  max-width: 100%;
  overflow-x: auto;
}

.enterprise-table ::v-deep th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  font-size: 12px;
  padding: 10px 0;
}

.enterprise-table ::v-deep td {
  padding: 9px 0;
  font-size: 13px;
  color: #1e293b;
}

/* 字体与编码徽标：自然UI字体、tabular-nums高清晰 */
.font-tabular,
.code-chip {
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  font-variant-numeric: tabular-nums;
}

.code-chip {
  display: inline-block;
  max-width: 100%;
  overflow-wrap: anywhere;
  padding: 2px 7px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  color: #00763f;
  font-size: 12px;
  font-weight: 600;
  white-space: normal;
}

.wh-name-text {
  font-weight: 600;
  color: #0f172a;
  cursor: pointer;
  transition: color 0.15s;
}

.wh-name-text:hover,
.wh-name-text.is-active {
  color: #008b4b;
}

.loc-name-text {
  font-weight: 600;
  color: #0f172a;
  cursor: pointer;
  transition: color 0.15s;
}

.loc-name-text:hover {
  color: #008b4b;
}

.area-badge {
  display: inline-block;
  padding: 1px 6px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 3px;
  font-size: 11px;
  color: #475569;
}

.stat-count {
  font-size: 12px;
  color: #94a3b8;
}

.stat-count.has-val {
  color: #008b4b;
  font-weight: 600;
}

.type-tag,
.status-tag {
  border-radius: 4px;
  font-size: 11px;
}

.text-muted {
  color: #94a3b8;
}

.text-xs {
  font-size: 11px;
}

/* 操作列排版：无挤压、绝对无蓝色 */
.row-actions {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: center;
  gap: 8px;
}

.row-actions .el-button--text {
  padding: 2px 4px !important;
  font-size: 12px !important;
  font-weight: 500;
  display: inline-flex;
  align-items: center;
  gap: 2px;
  margin-left: 0 !important;
  flex-shrink: 0;
  white-space: nowrap;
}

.btn-action-edit {
  color: #008b4b !important;
}

.btn-action-edit:hover {
  color: #00763f !important;
}

.btn-action-disable {
  color: #d97706 !important;
}

.btn-action-disable:hover {
  color: #b45309 !important;
}

.btn-action-enable {
  color: #008b4b !important;
}

.btn-action-enable:hover {
  color: #00763f !important;
}

.btn-action-delete {
  color: #ef4444 !important;
}

.btn-action-delete:hover {
  color: #dc2626 !important;
}

/* 选中行高亮 */
.enterprise-table ::v-deep .selected-row td {
  background: #f0fdf4 !important;
}

.enterprise-table ::v-deep .selected-row td:first-child {
  box-shadow: inset 4px 0 0 #008b4b;
}

/* 卡片底部统计 */
.card-footer {
  padding: 10px 16px;
  background: #ffffff;
  border-top: 1px solid #f1f5f9;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.footer-count-text {
  font-size: 12px;
  color: #64748b;
}

.footer-count-text strong {
  color: #0f172a;
}

.empty-wh-container {
  padding: 60px 20px;
  text-align: center;
  color: #94a3b8;
}

.empty-icon {
  font-size: 44px;
  color: #cbd5e1;
  margin-bottom: 12px;
}

/* 弹窗通过自身外壳定位样式，移到 body 后仍保留作用域。 */
.wl-dialog-shell ::v-deep .erp-modal-dialog {
  min-width: 0;
  border-radius: 8px;
  overflow: hidden;
  box-shadow: 0 12px 32px rgba(15, 23, 42, 0.12);
}

.wl-dialog-shell ::v-deep .el-dialog__header {
  padding: 14px 44px 14px 20px;
  border-bottom: 1px solid #e2e8f0;
  background: #ffffff;
}

.wl-dialog-shell ::v-deep .el-dialog__title {
  display: block;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
  overflow-wrap: anywhere;
}

.wl-dialog-shell ::v-deep .el-dialog__headerbtn:hover .el-dialog__close,
.wl-dialog-shell ::v-deep .el-dialog__headerbtn:focus .el-dialog__close {
  color: #008b4b;
}

.wl-dialog-shell ::v-deep .el-dialog__body {
  padding: 16px 20px 8px;
  background: #ffffff;
  min-width: 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.wl-dialog-shell ::v-deep .el-dialog__footer {
  padding: 12px 20px;
  border-top: 1px solid #e2e8f0;
  background: #f8fafc;
}

.dialog-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
}

.compact-modal-form .el-form-item {
  margin-bottom: 14px;
}

.compact-modal-form ::v-deep .el-form-item__label {
  padding-bottom: 2px;
  font-size: 12px;
  font-weight: 500;
  color: #475569;
  line-height: 1.4;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 16px;
}

.form-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0 16px;
}

.form-grid-4 {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 0 12px;
}

.full {
  width: 100%;
}

.status-radio-compact {
  min-height: 32px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
}

.status-radio-compact ::v-deep .el-radio {
  margin-right: 0;
}

.text-success {
  color: #008b4b !important;
}

.switch-box-compact {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 32px;
}

.warehouse-anchor-banner {
  padding: 8px 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #166534;
  font-size: 12px;
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 14px;
  overflow-wrap: anywhere;
}

.warehouse-anchor-banner i {
  color: #008b4b;
  font-size: 14px;
  flex-shrink: 0;
}

.purpose-note {
  margin-top: 5px;
  font-size: 12px;
  line-height: 1.5;
  color: #95520e;
}

.dialog-note {
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  color: #64748b;
  font-size: 12px;
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 4px;
}

.dialog-note i {
  flex-shrink: 0;
}

.wl-page ::v-deep .el-tag--primary {
  color: #008b4b;
  border-color: #bbf7d0;
  background-color: #f0fdf4;
}

.wl-page ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}

.wl-page ::v-deep .el-loading-spinner i,
.wl-page ::v-deep .el-loading-text {
  color: #008b4b;
}

.wl-page ::v-deep .el-input__inner:focus,
.wl-page ::v-deep .el-textarea__inner:focus,
.wl-page ::v-deep .el-select .el-input.is-focus .el-input__inner,
.compact-modal-form ::v-deep .el-input__inner:focus,
.compact-modal-form ::v-deep .el-textarea__inner:focus,
.compact-modal-form ::v-deep .el-input-number__increase:hover:not(.is-disabled) ~ .el-input .el-input__inner,
.compact-modal-form ::v-deep .el-input-number__decrease:hover:not(.is-disabled) ~ .el-input .el-input__inner,
.compact-modal-form ::v-deep .el-select .el-input.is-focus .el-input__inner {
  border-color: #008b4b;
}

.compact-modal-form ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 2px 2px rgba(0, 139, 75, 0.4);
}

.wl-page ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.wl-page ::v-deep .el-checkbox__input.is-indeterminate .el-checkbox__inner,
.compact-modal-form ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}

.wl-page ::v-deep .el-checkbox__input.is-focus .el-checkbox__inner,
.wl-page ::v-deep .el-checkbox__inner:hover,
.compact-modal-form ::v-deep .el-radio__inner:hover {
  border-color: #008b4b;
}

.wl-page ::v-deep .el-button--text,
.compact-modal-form ::v-deep .el-button--text,
.compact-modal-form ::v-deep .el-input-number__increase:hover,
.compact-modal-form ::v-deep .el-input-number__decrease:hover,
.compact-modal-form ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}

.wl-page ::v-deep .el-button--default:not(.is-disabled):hover,
.wl-page ::v-deep .el-button--default:not(.is-disabled):focus,
.wl-dialog-shell ::v-deep .el-button--default:not(.is-disabled):hover,
.wl-dialog-shell ::v-deep .el-button--default:not(.is-disabled):focus {
  color: #008b4b;
  border-color: #008b4b;
  background-color: #f0fdf4;
}

.btn-dialog-cancel {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}

.btn-dialog-cancel:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

/* 响应式断点适配 */
@media (max-width: 1240px) {
  .board-layout-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .wh-card-list,
  .warehouse-card > .table-wrap {
    max-height: 360px;
  }
}

@media (max-width: 1180px) {
  .wh-specs-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .wl-workspace {
    padding: 12px;
  }

  .head-actions {
    width: 100%;
    justify-content: flex-end;
  }

  .wh-profile-actions {
    width: 100%;
    justify-content: flex-start;
    flex-wrap: wrap;
  }

  .wh-specs-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .location-filter-toolbar {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-fields {
    grid-template-columns: minmax(0, 1fr);
    align-items: stretch;
    flex-basis: auto;
  }

  .filter-item {
    width: 100%;
  }

  .filter-item .el-input,
  .filter-item .el-select {
    width: 100%;
  }

  .filter-actions {
    margin-left: 0;
    justify-content: flex-end;
    width: 100%;
    display: flex;
  }

  .form-grid-2,
  .form-grid-3,
  .form-grid-4 {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>

<style>
.wl-select-popper .el-select-dropdown__item {
  height: auto;
  min-height: 34px;
  max-width: min(380px, calc(100vw - 48px));
  line-height: 20px;
  padding-top: 7px;
  padding-bottom: 7px;
  white-space: normal;
  overflow-wrap: anywhere;
}

.wl-select-popper .el-select-dropdown__item.selected {
  color: #008b4b;
}

.wl-select-popper .el-select-dropdown__item.hover,
.wl-select-popper .el-select-dropdown__item:hover {
  background-color: #f0fdf4;
}
</style>
