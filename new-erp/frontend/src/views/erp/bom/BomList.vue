<template>
  <div class="bom-list-page" v-loading="loading">
    <!-- 页面全局头部卡片：白底圆角独立卡片 (100% 对齐主数据中心 / SkuList.vue 风格) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-connection" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">BOM 管理</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">
              共 {{ (stats.total || total).toLocaleString() }} 款 BOM 方案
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
        <el-button v-if="$can(['bom.expand', 'bom.manage.view'])" size="small" icon="el-icon-share" class="btn-default" @click="$router.push('/bom/expand')">
          BOM 展开算量
        </el-button>
        <el-button
          v-if="$can('bom.manage.create')"
          size="small"
          type="success"
          icon="el-icon-plus"
          class="btn-theme-create"
          @click="$router.push('/bom/create')"
        >
          新增 BOM
        </el-button>
        <el-dropdown v-if="$can('bom.manage.edit') || $can('bom.manage.view')" trigger="click">
          <el-button size="small" class="btn-default">更多工具<i class="el-icon-arrow-down el-icon--right" /></el-button>
          <el-dropdown-menu slot="dropdown" class="bom-list-tools-menu">
            <el-dropdown-item v-if="$can('bom.manage.edit')" icon="el-icon-set-up" :disabled="!selected.length" @click.native="openBatch">批量设置工时提成</el-dropdown-item>
            <el-dropdown-item v-if="$can('bom.manage.view')" :icon="exporting ? 'el-icon-loading' : 'el-icon-download'" :disabled="!selected.length || exporting" :aria-busy="exporting" @click.native="!exporting && exportStandards()">导出工时提成</el-dropdown-item>
            <el-dropdown-item v-if="$can('bom.manage.edit')" icon="el-icon-upload2" @click.native="openImport">导入工时提成</el-dropdown-item>
            <el-dropdown-item v-if="$can('bom.manage.view')" icon="el-icon-delete" divided @click.native="openDeletedDialog">回收站</el-dropdown-item>
          </el-dropdown-menu>
        </el-dropdown>
      </div>
    </header>

    <!-- 全局统一页面业务提示条 -->
    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>维护生产用料、版本和有效期。启用后按有效期生效，订单临时 BOM 仅供所属工单使用，不参与全局默认匹配。</span>
    </div>

    <!-- 顶部概览指标卡片 (100% 对齐主数据中心风格，支持即时点击联动筛选) -->
    <section class="metric-overview-grid">
      <div
        class="metric-card metric-all"
        :class="{ active: !query.status && !query.bom_type && !query.is_default }"
        title="点击查看全部 BOM 方案"
        @click="filterOverview()"
      >
        <div class="metric-icon-box"><i class="el-icon-connection" /></div>
        <div class="metric-info">
          <span class="metric-label">全部 BOM 方案</span>
          <strong class="metric-val code-mono">{{ (stats.total || total).toLocaleString() }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-active"
        :class="{ active: query.status === 'active' && !query.bom_type && !query.is_default }"
        title="点击筛选正常启用方案"
        @click="filterOverview('active')"
      >
        <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
        <div class="metric-info">
          <span class="metric-label">正常启用方案</span>
          <strong class="metric-val code-mono">{{ (stats.active || 0).toLocaleString() }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-temporary"
        :class="{ active: query.bom_type === 'temporary' && !query.status && !query.is_default }"
        title="点击筛选订单临时 BOM"
        @click="filterOverview('', 'temporary')"
      >
        <div class="metric-icon-box"><i class="el-icon-document-copy" /></div>
        <div class="metric-info">
          <span class="metric-label">订单临时 BOM</span>
          <strong class="metric-val code-mono">{{ (stats.temporary || 0).toLocaleString() }}</strong>
        </div>
      </div>

      <div
        class="metric-card metric-default"
        :class="{ active: query.status === 'draft' && !query.bom_type && !query.is_default }"
        title="点击筛选草稿方案"
        @click="filterOverview('draft')"
      >
        <div class="metric-icon-box"><i class="el-icon-star-on" /></div>
        <div class="metric-info">
          <span class="metric-label">草稿方案</span>
          <strong class="metric-val code-mono">{{ (stats.draft || 0).toLocaleString() }}</strong>
        </div>
      </div>
    </section>

    <!-- 筛选工具栏与主表格卡片 -->
    <section class="table-container-card">
      <div class="filter-toolbar">
        <div class="filter-primary-row">
          <div class="filter-fields filter-primary-fields">
            <el-input
              v-model.trim="query.keyword"
              size="small"
              clearable
              prefix-icon="el-icon-search"
              placeholder="搜索 BOM 编号、名称、物料、SKU..."
              class="filter-input-search"
              @keyup.enter.native="search"
              @clear="search"
            />

            <el-select v-model="query.status" size="small" clearable placeholder="启用状态" class="filter-select-xs" @change="search">
              <el-option label="全部状态" value="" />
              <el-option label="草稿" value="draft" />
              <el-option label="启用" value="active" />
              <el-option label="已停用" value="inactive" />
              <el-option label="已归档" value="archived" />
            </el-select>

            <el-select v-model="query.bom_type" size="small" clearable placeholder="BOM类型" class="filter-select-xs" @change="search">
              <el-option label="全部类型" value="" />
              <el-option label="标准" value="standard" />
              <el-option label="定制" value="custom" />
              <el-option label="试制" value="trial" />
              <el-option label="临时 BOM" value="temporary" />
            </el-select>

          </div>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-submit" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh" class="btn-default" @click="reset">重置</el-button>
            <el-button size="small" type="text" class="theme-btn-link" :aria-expanded="showMoreFilters" @click="showMoreFilters = !showMoreFilters">
              {{ showMoreFilters ? '收起筛选' : '更多筛选' }}<span v-if="!showMoreFilters && advancedFilterCount"> ({{ advancedFilterCount }})</span><i :class="showMoreFilters ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" />
            </el-button>
          </div>
        </div>
        <div v-show="showMoreFilters" class="filter-fields filter-advanced-fields">
          <paged-record-select v-model="query.product_id" size="small" clearable placeholder="归属商品" class="filter-select-md" @change="search" entity="products" title="选择归属商品" category-type="product" />
          <paged-record-select v-model="query.sku_id" size="small" clearable placeholder="关联SKU" class="filter-select-md" @change="search" entity="skus" title="选择关联SKU" category-type="product" />
          <paged-record-select v-model="query.output_item_id" size="small" clearable placeholder="产出物料" class="filter-select-md" @change="search" entity="items" title="选择产出物料" :params="{ management_scope: 'factory' }" category-type="item" />
          <el-select v-model="query.is_default" size="small" clearable placeholder="是否默认" class="filter-select-xs" @change="search">
            <el-option label="全部" value="" />
            <el-option label="默认" value="true" />
            <el-option label="非默认" value="false" />
          </el-select>

          <el-date-picker
            v-model="query.dateRange"
            size="small"
            type="daterange"
            range-separator="至"
            start-placeholder="更新时间起"
            end-placeholder="更新时间止"
            value-format="yyyy-MM-dd"
            class="filter-date-picker"
            @change="search"
          />
        </div>

      </div>

      <div v-if="selected.length > 0" class="selection-toolbar">
        <strong>已勾选 {{ selected.length }} 项</strong>
        <el-button v-if="$can('bom.manage.edit')" size="small" type="text" icon="el-icon-set-up" class="theme-btn-link" :disabled="!selected.length" @click="openBatch">批量设置工时提成</el-button>
        <el-button v-if="$can('bom.manage.view')" size="small" type="text" icon="el-icon-download" class="theme-btn-link" :disabled="!selected.length" :loading="exporting" @click="exportStandards">导出工时提成</el-button>
        <el-button size="small" type="text" class="theme-btn-link" @click="$refs.bomTable.clearSelection()">清空勾选</el-button>
      </div>

      <!-- BOM 数据列表表格 -->
      <el-table ref="bomTable" :data="rows" border size="small" :class="{ 'compact-bom': compactBom }" class="bom-table erp-page-table" v-loading="loading" @selection-change="onSelection">
        <el-table-column type="selection" width="42" />
        <el-table-column :label="compactBom ? 'BOM / 版本与状态' : 'BOM 编号 / 名称'" :min-width="compactBom ? 137 : 168">
          <template slot-scope="{ row }">
            <div class="bom-code-row">
              <span class="item-code-chip cell-ellipsis" :title="row.bom_no">{{ row.bom_no }}</span>
            </div>
            <el-tooltip :content="row.bom_name || '-'" placement="top" :open-delay="300">
              <strong class="bom-name-text cell-ellipsis">{{ row.bom_name || '-' }}</strong>
            </el-tooltip>
            <div v-if="compactBom" class="compact-tags">
              <span class="version-tag">{{ row.version }}</span>
              <span v-if="row.is_default" class="default-badge is_default">★ 默认</span>
              <span class="status-pill" :class="displayStatusClass(row)">{{ statusText(row.status) }}</span>
              <span class="bom-type-tag" :class="row.bom_type">{{ bomTypeText(row.bom_type) }}</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column :label="compactBom ? '商品 / SKU 与产出物料' : '商品 / SKU'" :min-width="compactBom ? 143 : 150">
          <template slot-scope="{ row }">
            <div class="cell-stack">
              <span class="cell-ellipsis" :title="row.product && row.product.product_name">{{ (row.product && row.product.product_name) || '-' }}</span>
              <small class="cell-ellipsis" :title="skuText(row)">{{ skuText(row) }}</small>
              <div v-if="compactBom" class="cell-stack compact-output">
                <code class="code-mono">{{ (row.output_item && row.output_item.item_code) || '-' }}</code>
                <small>{{ (row.output_item && row.output_item.item_name) || '-' }}</small>
              </div>
            </div>
          </template>
        </el-table-column>

        <el-table-column v-if="!compactBom" key="output" label="产出物料" min-width="150">
          <template slot-scope="{ row }">
            <div class="cell-stack">
              <code class="code-mono cell-ellipsis" :title="row.output_item && row.output_item.item_code">{{ (row.output_item && row.output_item.item_code) || '-' }}</code>
              <small class="cell-ellipsis" :title="row.output_item && row.output_item.item_name">{{ (row.output_item && row.output_item.item_name) || '-' }}</small>
            </div>
          </template>
        </el-table-column>

        <el-table-column v-if="!compactBom" key="version" prop="version" label="版本" width="72" align="center">
          <template slot-scope="{ row }">
            <div class="cell-stack cell-stack-center">
              <span class="version-tag cell-ellipsis" :title="row.version">{{ row.version }}</span>
              <span v-if="row.is_default" class="default-badge is_default">★ 默认</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column key="validity" :label="compactBom ? '有效期 / 更新时间' : '有效期'" :width="compactBom ? 134 : 116" align="center">
          <template slot-scope="{ row }">
            <div class="cell-stack validity-text">
              <span>{{ dateText(row.effective_date) }} 起</span>
              <span>{{ row.expire_date ? dateText(row.expire_date) + ' 止' : '长期有效' }}</span>
              <span v-if="row.status === 'active' && !isEffective(row)" class="validity-alert">{{ isExpired(row) ? '已过期' : '未到生效日' }}</span>
              <span v-if="compactBom" class="updated-time compact-output">更新 {{ minuteText(row.updated_at) }}</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column v-if="!compactBom" key="status" label="启用状态" width="96" align="center">
          <template slot-scope="{ row }">
            <div class="cell-stack cell-stack-center">
              <span class="status-pill" :class="displayStatusClass(row)">{{ statusText(row.status) }}</span>
              <span class="bom-type-tag" :class="row.bom_type">{{ bomTypeText(row.bom_type) }}</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column v-if="!compactBom" key="updated" prop="updated_at" label="更新时间" width="100" align="center">
          <template slot-scope="{ row }">
            <span class="updated-time" :title="row.updated_at">{{ minuteText(row.updated_at) }}</span>
          </template>
        </el-table-column>

        <el-table-column label="操作" width="172" key="actions" align="center">
          <template slot-scope="{ row }">
            <div class="row-action-links">
              <el-button v-for="item in rowActionGroups[row.id].direct" :key="item.key" type="text" size="small" :class="item.danger ? 'danger-btn-link' : item.key === 'setDefault' ? 'warning-btn-link' : 'theme-btn-link'" @click="handleRowAction(row, item.key)">{{ item.label }}</el-button>
              <el-dropdown v-if="rowActionGroups[row.id].more.length" trigger="click" @command="handleRowAction(row, $event)">
                <el-button type="text" size="small" class="theme-btn-link">更多<i class="el-icon-arrow-down el-icon--right" /></el-button>
                <el-dropdown-menu slot="dropdown" class="bom-list-row-menu">
                  <el-dropdown-item v-for="item in rowActionGroups[row.id].more" :key="item.key" :command="item.key" :icon="item.icon" :class="{ 'is-danger': item.danger, 'is-warning': item.key === 'setDefault' }" :divided="item.danger">{{ item.label }}</el-dropdown-item>
                </el-dropdown-menu>
              </el-dropdown>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <!-- 底部分页器 (默认 10 条每页，主题绿高亮) -->
      <div class="pager-row">
        <span class="pager-total">共 {{ total }} 款 BOM 方案</span>
        <el-pagination
          background
          layout="sizes, prev, pager, next, jumper"
          :current-page.sync="page"
          :page-size.sync="perPage"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          @current-change="load"
          @size-change="load"
        />
      </div>
    </section>

    <el-dialog
      :visible.sync="deletedDialog.visible"
      title="BOM 回收站"
      width="1100px"
      top="5vh"
      custom-class="erp-themed-dialog bom-list-dialog bom-recycle-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <div slot="title" class="recycle-dialog-title">
        <i class="el-icon-delete" />
        <strong>BOM 回收站</strong>
        <el-tag size="mini" type="info">共 {{ deletedDialog.total }} 款</el-tag>
      </div>
      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>已删除方案可查看和恢复。恢复后保持删除前状态，不会自动启用。</span>
      </div>
      <div class="recycle-filter-bar">
        <el-input
          v-model.trim="deletedDialog.keyword"
          size="small"
          clearable
          prefix-icon="el-icon-search"
          placeholder="搜索 BOM 编号、名称、产出物料"
          @keyup.enter.native="searchDeleted"
          @clear="searchDeleted"
        />
        <el-button size="small" type="success" icon="el-icon-search" @click="searchDeleted">查询</el-button>
        <el-button size="small" icon="el-icon-refresh" @click="resetDeletedSearch">重置</el-button>
      </div>
      <el-table v-loading="deletedDialog.loading" :data="deletedDialog.rows" border size="small" class="bom-table erp-page-table">
        <el-table-column prop="bom_no" label="BOM编号" min-width="150">
          <template slot-scope="{ row }"><span class="item-code-chip">{{ row.bom_no }}</span></template>
        </el-table-column>
        <el-table-column prop="bom_name" label="BOM名称" min-width="180" />
        <el-table-column label="产出物料" min-width="200">
          <template slot-scope="{ row }">{{ outputItemText(row) }}</template>
        </el-table-column>
        <el-table-column prop="version" label="版本" width="75" align="center" />
        <el-table-column label="删除前状态" width="110" align="center">
          <template slot-scope="{ row }"><span class="status-pill disabled">{{ statusText(row.status) }}</span></template>
        </el-table-column>
        <el-table-column prop="deleted_at" label="删除时间" min-width="160" />
        <el-table-column label="操作" width="150" fixed="right" align="center">
          <template slot-scope="{ row }">
            <el-button type="text" size="small" class="theme-btn-link" icon="el-icon-view" @click="openDetail(row, true)">查看</el-button>
            <el-button v-if="$can('bom.manage.delete')" type="text" size="small" class="theme-btn-link" icon="el-icon-refresh-left" @click="action(row, 'restore')">恢复</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div class="pager-row">
        <span class="pager-total">共 {{ deletedDialog.total }} 款 BOM 方案</span>
        <el-pagination
          background
          layout="sizes, prev, pager, next, jumper"
          :current-page="deletedDialog.page"
          :page-size="deletedDialog.perPage"
          :page-sizes="[10, 20, 50, 100]"
          :total="deletedDialog.total"
          @current-change="changeDeletedPage"
          @size-change="changeDeletedSize"
        />
      </div>
      <div slot="footer" class="dialog-footer">
        <el-button size="small" @click="deletedDialog.visible = false">关闭</el-button>
      </div>
    </el-dialog>

    <!-- BOM 操作确认居中弹窗 (严格遵循 2026-09-24 居中遮罩规范) -->
    <el-dialog
      :visible.sync="opDialog.visible"
      :title="`BOM 操作确认 - ${opDialog.text}`"
      width="480px"
      top="15vh"
      custom-class="erp-themed-dialog bom-list-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <div class="dialog-header-banner">
        <div class="dialog-banner-icon warning"><i class="el-icon-warning-outline" /></div>
        <div class="dialog-banner-text">
          <span class="dialog-banner-title">请确认执行【{{ opDialog.text }}】操作</span>
          <span class="dialog-banner-desc">{{ opDialog.type === 'delete' ? '移入回收站后可恢复，原方案信息和物料明细会保留。' : opDialog.type === 'restore' ? '恢复后保持删除前状态，不会自动启用。' : opDialog.type === 'submit' ? '确认后直接启用，按方案有效期生效。' : '该操作会变更 BOM 的流转状态或默认生效配置，请核对方案信息。' }}</span>
        </div>
      </div>
      <div v-if="opDialog.row" class="dialog-target-card">
        <div class="target-row"><span class="target-label">BOM 编号：</span><span class="target-val code-mono">{{ opDialog.row.bom_no }}</span></div>
        <div class="target-row"><span class="target-label">BOM 名称：</span><span class="target-val">{{ opDialog.row.bom_name }}</span></div>
        <div class="target-row"><span class="target-label">当前版本：</span><span class="target-val code-mono">{{ opDialog.row.version }}</span></div>
      </div>
      <el-checkbox v-if="opDialog.type === 'submit' && opDialog.row.bom_type !== 'temporary' && $can('bom.manage.toggle_status')" v-model="opDialog.setDefault" :disabled="opDialog.loading">设为默认版本</el-checkbox>
      <span slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-default" @click="opDialog.visible = false">取消</el-button>
        <el-button v-if="canAction(opDialog.type)" size="small" type="success" class="btn-theme-submit" :loading="opDialog.loading" @click="confirmAction">确定{{ opDialog.text }}</el-button>
      </span>
    </el-dialog>

    <!-- 复制为新版本居中弹窗 (严格遵循 2026-09-24 居中遮罩规范) -->
    <el-dialog
      :visible.sync="versionDialog.visible"
      title="复制 BOM 版本"
      width="560px"
      top="15vh"
      custom-class="erp-themed-dialog bom-list-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <div class="dialog-header-banner">
        <div class="dialog-banner-icon"><i class="el-icon-document-copy" /></div>
        <div class="dialog-banner-text">
          <template v-if="versionDialog.target === 'other'">
            <span class="dialog-banner-title">跨物料复制，为目标物料创建草稿</span>
            <span class="dialog-banner-desc">保留用料结构、选配条件与用料规则、下料要求、适用的用料工序和图纸关联。</span>
            <span class="dialog-banner-desc">清空关联商品 / SKU、默认路线、工时、提成参数和失效日期。</span>
          </template>
          <template v-else>
            <span class="dialog-banner-title">同物料创建新版本草稿</span>
            <span class="dialog-banner-desc">保留关联商品 / SKU、用料结构、选配条件与用料规则、下料要求、适用的用料工序、图纸关联、默认路线、工时和提成参数。</span>
            <span class="dialog-banner-desc">清空失效日期。</span>
          </template>
          <span class="dialog-banner-desc">新草稿不设为默认版本，原方案不变。</span>
        </div>
      </div>
      <el-form label-width="90px" size="small" class="dialog-form">
        <el-form-item label="原 BOM 编号">
          <span class="code-mono fw-bold">{{ versionDialog.row ? versionDialog.row.bom_no : '-' }}</span>
        </el-form-item>
        <el-form-item v-if="versionDialog.row && canCopyToOther(versionDialog.row)" label="复制到">
          <el-radio-group v-model="versionDialog.target" class="copy-modes" @change="versionDialog.version = versionDialog.target === 'other' ? 'V1.0' : nextVersion(versionDialog.row.version)">
            <el-radio label="same">同物料新版本</el-radio>
            <el-radio label="other">跨物料复制</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="versionDialog.target === 'other'" label="目标物料" required>
          <paged-record-select v-model="versionDialog.output_item_id" size="small" clearable placeholder="选择已启用且可生产的物料" entity="items" title="选择目标物料" :params="{ management_scope: 'factory', status: 'enabled', is_production_item: 1 }" category-type="item" />
        </el-form-item>
        <el-form-item label="新版本号" required>
          <el-input v-model.trim="versionDialog.version" placeholder="例如：V1.1 / V2.0" />
        </el-form-item>
      </el-form>
      <span slot="footer" class="dialog-footer">
        <el-button size="small" class="btn-default" @click="versionDialog.visible = false">取消</el-button>
        <el-button v-if="$can('bom.manage.create')" size="small" type="success" class="btn-theme-submit" :loading="versionDialog.loading" @click="confirmCopyVersion">{{ $can('bom.manage.edit') ? '确认创建并编辑' : '确认创建' }}</el-button>
      </span>
    </el-dialog>

    <!-- BOM 详情居中查看弹窗 (2026-10-15 用户要求彻底弹窗化，废除独立详情页) -->
    <el-dialog
      :visible.sync="detailDialog.visible"
      width="1040px"
      top="5vh"
      custom-class="erp-themed-dialog bom-list-dialog bom-detail-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <div slot="title" class="dialog-header-banner">
        <div class="banner-title-row">
          <div class="banner-title-left">
            <i class="el-icon-connection"></i>
            <span class="dialog-main-title">{{ detailDialog.deleted ? '已删除 BOM 详情' : 'BOM 方案详情' }}</span>
            <span v-if="detailDialog.data" class="dialog-bom-no code-mono">{{ detailDialog.data.bom_no }}</span>
            <el-tag v-if="detailDialog.data && detailDialog.data.is_default" size="mini" type="success" effect="dark" class="tag-bold">★ 默认方案</el-tag>
            <el-tag v-if="detailDialog.data" size="mini" :type="displayStatusType(detailDialog.data)" effect="plain">
              {{ statusText(detailDialog.data.status) }}
            </el-tag>
            <el-tag v-if="detailDialog.data" size="mini" :type="detailDialog.data.bom_type === 'temporary' ? 'warning' : 'info'" effect="plain">
              {{ bomTypeText(detailDialog.data.bom_type) }}
            </el-tag>
          </div>
        </div>
        <p v-if="detailDialog.data" class="dialog-subtitle">
          方案名称：{{ detailDialog.data.bom_name }} · 版本：{{ detailDialog.data.version }} · 产出物料：{{ outputItemText(detailDialog.data) }}
        </p>
      </div>

      <div class="dialog-body-wrap" v-loading="detailDialog.loading">
        <template v-if="detailDialog.data">
          <!-- 快捷操作栏（顶部直达按钮） -->
          <div v-if="!detailDialog.deleted" class="detail-actions-bar">
            <div class="actions-left">
              <span class="actions-hint">
                <i class="el-icon-info"></i>
                {{ detailHint(detailDialog.data) }}
              </span>
            </div>
            <div class="actions-right">
              <el-button
                v-if="canEditBom(detailDialog.data)"
                size="mini"
                type="success"
                icon="el-icon-edit"
                @click="editFromDetail(detailDialog.data)"
              >
                编辑BOM
              </el-button>
              <el-button
                v-if="isDraftEditable(detailDialog.data) && canAction('submit')"
                size="mini"
                type="success"
                icon="el-icon-check"
                @click="action(detailDialog.data, 'submit')"
              >
                启用
              </el-button>
              <el-button
                v-if="detailDialog.data.status === 'inactive' && canAction('activate')"
                size="mini"
                type="success"
                icon="el-icon-video-play"
                @click="action(detailDialog.data, 'activate')"
              >
                启用
              </el-button>
              <el-button
                v-if="detailDialog.data.status === 'active' && detailDialog.data.is_default !== true && canAction('deactivate')"
                size="mini"
                type="danger"
                plain
                icon="el-icon-video-pause"
                @click="action(detailDialog.data, 'deactivate')"
              >
                停用
              </el-button>
              <el-button
                v-if="canSetDefault(detailDialog.data) && canAction('setDefault')"
                size="mini"
                type="warning"
                plain
                icon="el-icon-star-off"
                @click="action(detailDialog.data, 'setDefault')"
              >
                设为默认
              </el-button>
              <el-button
                v-if="detailDialog.data.status !== 'draft' && $can('bom.manage.create')"
                size="mini"
                icon="el-icon-document-copy"
                @click="copyVersion(detailDialog.data)"
              >
                复制新版
              </el-button>
              <el-button
                v-if="$can(['bom.expand', 'bom.manage.view']) && detailDialog.data.status === 'active' && isEffective(detailDialog.data)"
                size="mini"
                type="success"
                icon="el-icon-share"
                @click="expandFromDetail(detailDialog.data)"
              >
                展开算量
              </el-button>
              <el-button
                v-if="canDeleteBom(detailDialog.data)"
                size="mini"
                type="danger"
                plain
                icon="el-icon-delete"
                @click="action(detailDialog.data, 'delete')"
              >
                移入回收站
              </el-button>
            </div>
          </div>

          <el-tabs v-model="detailDialog.activeTab" class="detail-tabs">
            <el-tab-pane label="基本属性与产出" name="basic">
              <div class="detail-pane-content">
                <div class="detail-grid-section">
                  <h4 class="section-badge-title"><i class="el-icon-tickets"></i> 基础信息</h4>
                  <div class="info-grid-4">
                    <div class="info-item"><span class="info-k">BOM 编号</span><span class="info-v code-mono">{{ detailDialog.data.bom_no }}</span></div>
                    <div class="info-item"><span class="info-k">BOM 名称</span><span class="info-v font-bold">{{ detailDialog.data.bom_name }}</span></div>
                    <div class="info-item"><span class="info-k">BOM 类型</span><span class="info-v"><el-tag size="mini" type="info">{{ bomTypeText(detailDialog.data.bom_type) }}</el-tag></span></div>
                    <div class="info-item"><span class="info-k">版本号</span><span class="info-v code-mono font-bold">{{ detailDialog.data.version }}</span></div>
                    <div class="info-item"><span class="info-k">{{ detailDialog.deleted ? '删除前状态' : '方案状态' }}</span><span class="info-v"><span class="status-dot" :class="displayStatusClass(detailDialog.data)"></span>{{ statusText(detailDialog.data.status) }}</span></div>
                    <div class="info-item"><span class="info-k">生效日期</span><span class="info-v">{{ dateText(detailDialog.data.effective_date) }}</span></div>
                    <div class="info-item"><span class="info-k">失效日期</span><span class="info-v">{{ detailDialog.data.expire_date ? dateText(detailDialog.data.expire_date) : '长期有效' }}</span></div>
                  </div>
                </div>

                <div class="detail-grid-section">
                  <h4 class="section-badge-title"><i class="el-icon-goods"></i> 产出目标与单位</h4>
                  <div class="info-grid-4">
                    <div class="info-item"><span class="info-k">产出物料编码</span><span class="info-v code-mono">{{ detailDialog.data.output_item ? detailDialog.data.output_item.item_code : '-' }}</span></div>
                    <div class="info-item"><span class="info-k">产出物料名称</span><span class="info-v font-bold">{{ detailDialog.data.output_item ? detailDialog.data.output_item.item_name : '-' }}</span></div>
                    <div class="info-item"><span class="info-k">规格型号</span><span class="info-v">{{ detailDialog.data.output_item && detailDialog.data.output_item.spec ? detailDialog.data.output_item.spec : '—' }}</span></div>
                    <div class="info-item"><span class="info-k">标准计量单位</span><span class="info-v unit-tag">{{ outputUnitText(detailDialog.data) }}</span></div>
                    <div class="info-item"><span class="info-k">归属商品</span><span class="info-v">{{ detailDialog.data.product ? `${detailDialog.data.product.product_code} / ${detailDialog.data.product.product_name}` : '-' }}</span></div>
                    <div class="info-item"><span class="info-k">关联 SKU</span><span class="info-v">{{ detailDialog.data.sku ? `${detailDialog.data.sku.sku_code} / ${detailDialog.data.sku.sku_name}` : '-' }}</span></div>
                  </div>
                </div>

                <div v-if="['custom', 'temporary'].includes(detailDialog.data.bom_type)" class="detail-grid-section custom-section">
                  <h4 class="section-badge-title"><i class="el-icon-link"></i> {{ detailDialog.data.bom_type === 'temporary' ? '订单临时 BOM 来源' : '定制来源追溯' }}</h4>
                  <div class="info-grid-4">
                    <div class="info-item"><span class="info-k">来源商品</span><span class="info-v">{{ detailDialog.data.source_product ? detailDialog.data.source_product.product_name : '-' }}</span></div>
                    <div class="info-item"><span class="info-k">来源 SKU</span><span class="info-v">{{ detailDialog.data.source_sku ? detailDialog.data.source_sku.sku_name : '-' }}</span></div>
                    <div class="info-item span-2"><span class="info-k">来源标准 BOM</span><span class="info-v">{{ detailDialog.data.source_standard_bom ? `${detailDialog.data.source_standard_bom.bom_no} (${detailDialog.data.source_standard_bom.bom_name} · ${detailDialog.data.source_standard_bom.version})` : (detailDialog.data.source_standard_bom_id ? 'ID ' + detailDialog.data.source_standard_bom_id : '无') }}</span></div>
                  </div>
                </div>

                <div class="detail-grid-section">
                  <h4 class="section-badge-title"><i class="el-icon-document"></i> 方案描述与备注说明</h4>
                  <div class="desc-box">
                    <p><strong>{{ detailDialog.data.bom_type === 'temporary' ? '所属订单 / 工单' : '描述' }}</strong>{{ detailDialog.data.custom_description || '无补充描述' }}</p>
                    <p><strong>备注：</strong>{{ detailDialog.data.remark || '无备注' }}</p>
                  </div>
                </div>
              </div>
            </el-tab-pane>

            <el-tab-pane v-if="!detailDialog.deleted" label="技术图纸" name="drawings"><div class="detail-pane-content"><technical-drawing-source-panel :source="{type:'bom',id:detailDialog.data.id,version:detailDialog.data.version,position_uid:''}" :source-label="'BOM · ' + detailDialog.data.bom_no" :editable="canEditBom(detailDialog.data) && ['draft','inactive'].includes(detailDialog.data.status) && !detailDialog.data.submitted_at" /></div></el-tab-pane>

            <el-tab-pane label="物料组成清单" name="items">
              <div class="detail-pane-content">
                <div class="items-head-bar">
                  <span class="items-count">共 <strong>{{ (detailDialog.data.items || []).length }}</strong> 行组成物料</span>
                </div>
                <el-table :data="detailDialog.data.items || []" border size="small" class="detail-items-table">
                  <el-table-column prop="line_no" label="行号" width="60" align="center">
                    <template slot-scope="{ row }">
                      <span class="line-badge code-mono">{{ row.line_no }}</span>
                    </template>
                  </el-table-column>
                  <el-table-column prop="component_item_code" label="物料编码" width="130" show-overflow-tooltip>
                    <template slot-scope="{ row }">
                      <span class="code-mono font-bold">{{ row.component_item_code }}</span>
                    </template>
                  </el-table-column>
                  <el-table-column prop="component_item_name" label="物料名称" min-width="150" show-overflow-tooltip />
                  <el-table-column label="用料工序" min-width="130">
                    <template slot-scope="{ row }">{{ row.operation_binding && row.operation_binding.operation ? row.operation_binding.operation.operation_name : '按路线规则' }}</template>
                  </el-table-column>
                  <el-table-column label="子 BOM" min-width="170">
                    <template slot-scope="{ row }">{{ childBomText(row) }}</template>
                  </el-table-column>
                  <el-table-column label="规格" min-width="130" show-overflow-tooltip>
                    <template slot-scope="{ row }">
                      {{ (row.component_item && row.component_item.spec) || row.component_item_spec || '—' }}
                    </template>
                  </el-table-column>
                  <el-table-column label="下料要求" width="180" align="center">
                    <template slot-scope="{ row }">
                      <div class="cut-info-cell">
                        <span class="cut-main">{{ cutRequirement(row) }}</span>
                        <small v-if="stockRequirement(row)" class="cut-stock">{{ stockRequirement(row) }}</small>
                        <small v-for="warning in (row.cutting_quantity_snapshot && row.cutting_quantity_snapshot.warnings)" :key="warning" class="cut-warning">{{ warning }}</small>
                      </div>
                    </template>
                  </el-table-column>
                  <el-table-column label="定额用量" width="105" align="right">
                    <template slot-scope="{ row }">
                      <strong class="qty-highlight code-mono">{{ lineQuantity(row) }}</strong>
                    </template>
                  </el-table-column>
                  <el-table-column label="单位" width="75" align="center">
                    <template slot-scope="{ row }">
                      <span class="unit-tag">{{ (row.unit && row.unit.unit_name) || '-' }}</span>
                    </template>
                  </el-table-column>
                  <el-table-column prop="loss_rate" label="损耗率(%)" width="90" align="right">
                    <template slot-scope="{ row }">
                      {{ Number(row.loss_rate || 0).toFixed(2) }}%
                    </template>
                  </el-table-column>
                  <el-table-column prop="fixed_qty" label="固定用量" width="85" align="right">
                    <template slot-scope="{ row }">
                      {{ Number(row.fixed_qty || 0).toFixed(4) }}
                    </template>
                  </el-table-column>
                  <el-table-column label="可替代" width="75" align="center">
                    <template slot-scope="{ row }">
                      <el-tag size="mini" :type="row.replaceable ? 'success' : 'info'">{{ row.replaceable ? '是' : '否' }}</el-tag>
                    </template>
                  </el-table-column>
                  <el-table-column prop="remark" label="备注" min-width="120" show-overflow-tooltip>
                    <template slot-scope="{ row }">
                      {{ row.remark || '—' }}
                    </template>
                  </el-table-column>
                </el-table>
              </div>
            </el-tab-pane>

            <el-tab-pane label="选配条件与用料规则" name="rules" lazy>
              <div class="detail-pane-content">
                <bom-detail :bom="detailDialog.data" />
              </div>
            </el-tab-pane>

            <el-tab-pane label="工艺与工时提成" name="standards">
              <div class="detail-pane-content">
                <div class="detail-grid-section">
                  <h4 class="section-badge-title"><i class="el-icon-guide" /> 关联工艺路线</h4>
                  <div v-if="detailRouting" class="info-grid-4">
                    <div class="info-item"><span class="info-k">路线编码</span><span class="info-v code-mono">{{ detailRouting.routing_no }}</span></div>
                    <div class="info-item"><span class="info-k">路线名称</span><span class="info-v">{{ detailRouting.routing_name }}</span></div>
                    <div class="info-item"><span class="info-k">版本</span><span class="info-v">V{{ detailRouting.version }}</span></div>
                    <div class="info-item"><span class="info-k">状态</span><span class="info-v">{{ routingStatusText(detailRouting.status) }}</span></div>
                  </div>
                  <el-empty v-else description="未绑定工艺路线，暂无本级工序与工时定额" :image-size="64" />
                </div>
                <div v-if="detailRouting" class="detail-grid-section">
                  <h4 class="section-badge-title">本级工序与工时定额</h4>
                  <el-table :data="detailStandards.nodes || []" :span-method="standardSpan" size="small" class="detail-items-table" empty-text="所选路线暂无工序节点">
                    <el-table-column prop="sequence" label="序号" width="60" align="center" />
                    <el-table-column label="所属阶段" prop="stage_name" min-width="94" align="center">
                      <template slot-scope="{ row }"><span class="stage-name">{{ stageDisplayName(row) }}</span></template>
                    </el-table-column>
                    <el-table-column prop="operation_name" label="工序名称" min-width="112">
                      <template slot-scope="{ row }">
                        {{ row.operation_name }}
                        <small v-if="row.execution_context === 'shipment'" class="capability-note">{{ capabilitySummary(row) }}</small>
                      </template>
                    </el-table-column>
                    <el-table-column label="准备工时(h)" min-width="110" align="right"><template slot-scope="{ row }">{{ detailHours(row.setup_minutes) }}</template></el-table-column>
                    <el-table-column label="单件工时(h)" min-width="110" align="right"><template slot-scope="{ row }">{{ detailHours(row.unit_minutes) }}</template></el-table-column>
                    <el-table-column v-if="detailPerfView" label="提成模式" min-width="88"><template slot-scope="{ row }">{{ performanceModeText(row.performance_mode) }}</template></el-table-column>
                    <el-table-column v-if="detailPerfView" label="生效计酬" min-width="132" align="right"><template slot-scope="{ row }">{{ detailRate(row.resolved) }}</template></el-table-column>
                    <el-table-column v-if="detailPerfView" label="计酬来源" min-width="160"><template slot-scope="{ row }"><span class="performance-source-tag">{{ performanceSourceText(row.resolved) }}</span></template></el-table-column>
                  </el-table>
                </div>
                <template v-if="detailPerfView">
                  <div v-if="detailPositions.length" class="detail-grid-section">
                    <h4 class="section-badge-title">半成品工序提成（整机整套）</h4>
                    <div v-for="pos in detailPositions" :key="pos.position_path" class="detail-position-block" :style="{ marginLeft: (pos.depth * 20) + 'px' }">
                      <div class="detail-position-head">
                        <strong>{{ pos.item_name }}</strong><span>× {{ pos.qty_per_root }}</span>
                        <span v-if="pos.child_bom" class="code-mono">{{ pos.child_bom.bom_no }} / {{ pos.child_bom.version }}</span>
                        <span v-if="pos.reason" class="text-muted">{{ pos.reason }}</span>
                      </div>
                      <el-table :data="pos.nodes || []" size="small" class="detail-items-table" empty-text="此位置暂无可配置工序">
                        <el-table-column prop="sequence" label="序号" width="60" align="center" />
                        <el-table-column prop="operation_name" label="阶段 · 工序" min-width="120">
                          <template slot-scope="{ row }">{{ stageDisplayName(row) }} · {{ row.operation_name }}</template>
                        </el-table-column>
                        <el-table-column prop="occurrence" label="出现次数" width="85" align="center" />
                        <el-table-column label="提成模式" min-width="100"><template slot-scope="{ row }">{{ performanceModeText(row.mode) }}</template></el-table-column>
                        <el-table-column label="生效计酬" min-width="132" align="right"><template slot-scope="{ row }">{{ detailRate(row.resolved) }}</template></el-table-column>
                        <el-table-column label="计酬来源" min-width="160"><template slot-scope="{ row }"><span class="performance-source-tag">{{ performanceSourceText(row.resolved) }}</span></template></el-table-column>
                      </el-table>
                    </div>
                  </div>
                  <div class="detail-performance-summary">
                    <span>本级比例合计：<strong>{{ detailPerformance.own }}%</strong></span>
                    <span>半成品整套比例合计：<strong>{{ detailPerformance.children }}%</strong></span>
                    <span>含半成品整套总比例合计：<strong>{{ detailPerformance.total }}%</strong></span>
                    <span v-if="detailPerformance.pieceCount">固定计件 <strong>{{ detailPerformance.pieceCount }} 道</strong></span>
                    <span v-if="detailPerformance.missing" class="text-muted">{{ detailPerformance.missing }} 道工序未配置，合计仅含已确定比例</span>
                    <span v-if="detailPositions.some(pos => pos.reason)" class="text-muted">部分半成品缺少子 BOM 或路线，整套合计尚不完整</span>
                  </div>
                </template>
              </div>
            </el-tab-pane>

            <el-tab-pane label="版本与审计日志" name="history">
              <div class="detail-pane-content version-log-layout">
                <div class="version-section">
                  <h4 class="section-badge-title"><i class="el-icon-folder-opened"></i> 版本历史演进</h4>
                  <div class="version-list">
                    <div
                      v-for="v in detailDialog.data.version_history || []"
                      :key="v.id"
                      class="version-card-item"
                      :class="{ current: v.id === detailDialog.data.id, readonly: detailDialog.deleted }"
                      @click="!detailDialog.deleted && switchVersionInDialog(v.id)"
                    >
                      <div class="version-head">
                        <strong class="code-mono">{{ v.version }}</strong>
                        <el-tag v-if="v.is_default" size="mini" type="success">默认</el-tag>
                        <el-tag v-if="v.id === detailDialog.data.id" size="mini" type="success">当前</el-tag>
                      </div>
                      <div class="version-no code-mono">{{ v.bom_no }}</div>
                      <div class="version-sub">
                        <span>{{ statusText(v.status) }}</span>
                      </div>
                    </div>
                  </div>
                </div>

                <div class="log-section">
                  <h4 class="section-badge-title"><i class="el-icon-time"></i> 操作审计日志</h4>
                  <ul class="dialog-log-list">
                    <li v-for="log in detailDialog.data.logs || []" :key="log.id" class="log-item">
                      <div class="log-top">
                        <el-tag size="mini" type="info">{{ actionText(log.action) }}</el-tag>
                        <span class="log-time">{{ log.created_at }}</span>
                      </div>
                      <div class="log-msg">{{ log.message }}</div>
                    </li>
                    <li v-if="!(detailDialog.data.logs || []).length" class="empty-log">
                      暂无操作审计日志
                    </li>
                  </ul>
                </div>
              </div>
            </el-tab-pane>
          </el-tabs>
        </template>
      </div>

      <div slot="footer" class="dialog-footer">
        <el-button size="small" @click="detailDialog.visible = false">关 闭</el-button>
        <el-button v-if="detailDialog.deleted && detailDialog.data && $can('bom.manage.delete')" size="small" type="success" icon="el-icon-refresh-left" @click="action(detailDialog.data, 'restore')">恢复</el-button>
      </div>
    </el-dialog>

    <!-- 批量设置工时提成 -->
    <el-dialog
      :visible.sync="batchDialog.visible"
      :title="batchDialog.step === 1 ? '批量设置工时提成 · 选择来源' : '批量设置工时提成 · 预览'"
      width="760px"
      custom-class="erp-themed-dialog bom-list-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <template v-if="batchDialog.step === 1">
        <div class="batch-form">
          <div class="batch-row">
            <span class="batch-label">目标 BOM</span>
            <span>已选 <b>{{ selected.length }}</b> 个：{{ selected.slice(0, 8).map(r => r.bom_no).join('、') }}{{ selected.length > 8 ? ' 等' : '' }}</span>
          </div>
          <div class="batch-row">
            <span class="batch-label">来源</span>
            <el-radio-group v-model="batchDialog.source_type" size="small" class="perf-mode-group">
              <el-radio-button label="template">提成模板</el-radio-button>
              <el-radio-button label="bom">来源 BOM</el-radio-button>
            </el-radio-group>
          </div>
          <div v-if="batchDialog.source_type === 'template'" key="template" class="batch-row">
            <span class="batch-label">提成模板</span>
            <paged-record-select v-model="batchDialog.template_id" size="small" placeholder="选择提成模板" class="batch-select" title="选择提成模板" :request="requestTemplates" :label="templateLabel" :columns="templateColumns" />
          </div>
          <div v-else key="bom" class="batch-row">
            <span class="batch-label">来源 BOM</span>
            <paged-record-select v-model="batchDialog.source_bom_id" size="small" placeholder="选择来源 BOM" class="batch-select" title="选择来源 BOM" :request="requestSourceBoms" :label="sourceBomLabel" :columns="sourceBomColumns" />
          </div>
          <div class="batch-row">
            <span class="batch-label">范围</span>
            <el-checkbox v-model="batchDialog.scopeMinutes" size="small" :disabled="batchDialog.source_type === 'template'">工时</el-checkbox>
            <el-checkbox v-model="batchDialog.scopeRates" size="small">提成</el-checkbox>
            <span v-if="batchDialog.source_type === 'template'" class="text-muted small">提成模板只写提成设置</span>
          </div>
          <div class="batch-row">
            <span class="batch-label">覆盖</span>
            <el-switch v-model="batchDialog.overwrite" size="small" active-color="#008b4b" />
            <span class="text-muted small">默认只填空白项；开启后覆盖已有设置</span>
          </div>
        </div>
      </template>
      <template v-else>
        <div class="batch-preview" v-loading="batchDialog.loading">
          <div v-for="row in batchDialog.preview" :key="row.bom_id" class="batch-bom-block" :class="{ skipped: row.skipped_reason }">
            <div class="batch-bom-head">
              <b>{{ row.bom_no || '#' + row.bom_id }}</b>
              <span>{{ row.bom_name }}</span>
              <span v-if="row.skipped_reason" class="text-muted small">（跳过：{{ row.skipped_reason }}）</span>
              <span v-else-if="!row.changes.length" class="text-muted small">（无变化）</span>
            </div>
            <table v-if="row.changes && row.changes.length" class="batch-changes-table">
              <thead><tr><th>工序</th><th>项目</th><th>原值</th><th>新值</th></tr></thead>
              <tbody>
                <tr v-for="(c, i) in row.changes" :key="i">
                  <td>{{ c.operation_name }}</td>
                  <td>{{ batchFieldText(c.field) }}</td>
                  <td>{{ batchValueText(c.field, c.from) }}</td>
                  <td>{{ batchValueText(c.field, c.to) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="batch-summary">共 {{ batchDialog.summary.boms_changed || 0 }} 个 BOM、{{ batchDialog.summary.nodes_changed || 0 }} 道节点有改动，跳过 {{ batchDialog.summary.skipped || 0 }} 个</div>
        </div>
      </template>
      <span slot="footer">
        <el-button size="small" @click="batchDialog.step === 1 ? (batchDialog.visible = false) : (batchDialog.step = 1)">{{ batchDialog.step === 1 ? '取消' : '上一步' }}</el-button>
        <el-button v-if="batchDialog.step === 1" size="small" type="success" :loading="batchDialog.loading" @click="previewBatch">预览</el-button>
        <el-button v-else size="small" type="success" :loading="batchDialog.loading" :disabled="!batchDialog.summary.boms_changed" @click="applyBatch">确认应用</el-button>
      </span>
    </el-dialog>

    <!-- 导入工时提成 -->
    <el-dialog
      :visible.sync="importDialog.visible"
      title="导入工时提成"
      width="860px"
      custom-class="erp-themed-dialog bom-list-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <template v-if="importDialog.step === 1">
        <el-upload drag action="#" :auto-upload="false" :limit="1" accept=".xlsx,.xls" :on-change="importFile" :on-remove="() => { importDialog.rows = [] }">
          <i class="el-icon-upload" />
          <div class="el-upload__text">将文件拖到此处，或<em>点击选择</em></div>
          <div slot="tip" class="el-upload__tip">支持「导出工时提成」生成的 xlsx；工时按小时、比例按百分比、固定计件单价按元/件填写，空白表示未设</div>
        </el-upload>
        <div v-if="importDialog.error" class="import-error"><i class="el-icon-warning" />{{ importDialog.error }}</div>
      </template>
      <template v-else>
        <div v-if="importDialog.summary" class="import-summary">
          变更 {{ importDialog.summary.changed || 0 }} 行 · 一致 {{ importDialog.summary.unchanged || 0 }} 行 · 错误 {{ importDialog.summary.errors || 0 }} 行
        </div>
        <el-table :data="importDialog.preview" border size="mini" max-height="420" class="bom-table">
          <el-table-column type="index" label="行号" width="60" align="center" />
          <el-table-column prop="bom_no" label="BOM编号" min-width="110" />
          <el-table-column label="工序" min-width="90"><template slot-scope="{ row }">{{ row.operation_name || '-' }}</template></el-table-column>
          <el-table-column label="状态" width="80" align="center">
            <template slot-scope="{ row }">
              <el-tag size="mini" :type="row.status === 'error' ? 'danger' : (row.status === 'changed' ? 'success' : 'info')" effect="plain">{{ { changed: '变更', unchanged: '一致', error: '错误' }[row.status] || row.status }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="变更内容 / 错误" min-width="220">
            <template slot-scope="{ row }">{{ row.status === 'error' ? row.message : importChangeText(row) }}</template>
          </el-table-column>
        </el-table>
      </template>
      <span slot="footer">
        <el-button size="small" @click="importDialog.step === 1 ? (importDialog.visible = false) : (importDialog.step = 1)">{{ importDialog.step === 1 ? '取消' : '上一步' }}</el-button>
        <el-button v-if="importDialog.step === 1" size="small" type="success" :disabled="!importDialog.rows.length" :loading="importDialog.loading" @click="previewImport">预览</el-button>
        <el-button v-else size="small" type="success" :loading="importDialog.loading" :disabled="!importCanApply" @click="applyImport">确认导入</el-button>
      </span>
    </el-dialog>
  </div>
</template>

<script>
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { stageDisplayName, stageSpanMethod } from '@/utils/operationStages'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { routeSearchKeyword } from '../../../utils/routeAccess'
import BomDetail from './BomDetail.vue'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import TechnicalDrawingSourcePanel from '@/components/technical-drawings/TechnicalDrawingSourcePanel.vue'
import { listBoms, getBom, deleteBom, restoreBom, submitBom, activateBom, deactivateBom, setDefaultBom, copyBomVersion, exportBomOperationStandards, batchPreviewBomOperationStandards, batchApplyBomOperationStandards, importPreviewBomOperationStandards, importApplyBomOperationStandards } from '@/api/erp/bom'
import { executeProductionDecision, pendingProductionDecision } from '@/api/erp/production-decisions'
import { listPerformanceTemplates, getPerformanceTemplate } from '@/api/erp/production'
import { cuttingQuantityBasis, totalLengthMetres } from '@/utils/cutting-quantity.mjs'
import { pricingText, isPieceRate } from '@/utils/performance-pricing'

const createBatchDialog = (visible = false) => ({
  visible, step: 1, loading: false, source_type: 'template', template_id: null, source_bom_id: null,
  scopeMinutes: true, scopeRates: true, overwrite: false, preview: [], previewPayload: null, summary: {}
})

export default {
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    // 批量设置直接用表格勾选项构造预览，替换列表会清空正在编辑的目标。
    if (!this.loading && !this.batchDialog.visible) this.load()
  })],
  components: { PagedRecordSelect, TechnicalDrawingSourcePanel, BomDetail },
  name: 'BomList',
  data: () => ({
    loading: false,
    rows: [],
    total: 0,
    page: 1,
    compactBom: window.innerWidth <= 1280,
    perPage: 10,
    showMoreFilters: false,
    stats: { total: 0, active: 0, temporary: 0, draft: 0 },
    products: [],
    skus: [],
    items: [],
    query: {
      keyword: '',
      product_id: '',
      sku_id: '',
      output_item_id: '',
      status: '',
      bom_type: '',
      is_default: '',
      dateRange: []
    },
    opDialog: { visible: false, loading: false, row: null, type: '', text: '', setDefault: false },
    versionDialog: { visible: false, loading: false, row: null, version: '', target: 'same', output_item_id: null },
    deletedDialog: { visible: false, loading: false, keyword: '', rows: [], total: 0, page: 1, perPage: 10 },
    detailDialog: { visible: false, loading: false, activeTab: 'basic', data: null, deleted: false },
    selected: [],
    exporting: false,
    sourceBomColumns: [{ prop: 'bom_no', label: 'BOM编号' }, { prop: 'bom_name', label: 'BOM名称' }, { prop: 'version', label: '版本' }],
    templateColumns: [{ prop: 'template_name', label: '模板名称' }, { prop: 'is_default', label: '默认模板', format: row => row.is_default ? '是' : '否' }],
    batchDialog: createBatchDialog(),
    importDialog: { visible: false, step: 1, loading: false, rows: [], preview: [], summary: null, error: '' }
  }),
  computed: {
    advancedFilterCount() {
      const { product_id, sku_id, output_item_id, is_default, dateRange } = this.query
      return [product_id, sku_id, output_item_id, is_default, dateRange && dateRange.length].filter(Boolean).length
    },
    rowActionGroups() {
      return Object.fromEntries(this.rows.map(row => {
        const actions = this.getRowActions(row)
        return [row.id, { direct: actions.length > 3 ? actions.slice(0, 2) : actions, more: actions.length > 3 ? actions.slice(2) : [] }]
      }))
    },
    detailStandards() { return (this.detailDialog.data && this.detailDialog.data.operation_standards) || {} },
    standardSpan() { return stageSpanMethod(this.detailStandards.nodes || []) },
    detailRouting() { return this.detailStandards.routing || (this.detailDialog.data && this.detailDialog.data.routing) },
    detailPerfView() {
      const permissions = this.detailDialog.data && this.detailDialog.data.performance_permissions
      return permissions ? Boolean(permissions.view) : this.$can('master.bom.performance.view')
    },
    detailPositions() {
      const out = []
      const walk = (positions, depth) => (positions || []).forEach(pos => {
        out.push({ ...pos, depth })
        walk(pos.children, depth + 1)
      })
      const tree = this.detailDialog.data && this.detailDialog.data.position_performance
      walk(tree && tree.positions, 0)
      return out
    },
    detailPerformance() {
      if (!this.detailPerfView) return {}
      const own = this.detailStandards.nodes || []
      const children = this.detailPositions.flatMap(pos => pos.nodes || [])
      const configured = node => node.resolved && node.resolved.source !== 'missing' && (isPieceRate(node.resolved) || node.resolved.rate != null)
      const sum = nodes => nodes.filter(node => configured(node) && !isPieceRate(node.resolved)).reduce((total, node) => total + Math.round(Number(node.resolved.rate) * 1000000), 0)
      const ownRate = sum(own)
      // 整套比例按位置分配，同一位置的数量由结算池分摊，不再乘 qty_per_root。
      const childRate = sum(children)
      const pieceCount = [...own, ...children].filter(node => configured(node) && isPieceRate(node.resolved)).length
      return { pieceCount, own: ownRate / 10000, children: childRate / 10000, total: (ownRate + childRate) / 10000, missing: [...own, ...children].filter(node => !configured(node)).length }
    },
    activeFilterTag() {
      if (this.query.status) return '筛选: ' + this.statusText(this.query.status)
      if (this.query.bom_type) return '筛选: ' + this.bomTypeText(this.query.bom_type)
      if (this.query.is_default === 'true') return '筛选: 默认方案'
      if (this.query.keyword) return `搜索: ${this.query.keyword}`
      return ''
    },
    importCanApply() {
      const s = this.importDialog.summary
      return !!(s && s.errors === 0 && s.changed > 0)
    }
  },
  watch: {
    pageRoute: {
      immediate: true,
      handler(route) {
        const viewId = route.query.view_id || route.query.bom_id
        if (!viewId) return
        // 同一审批单可以反复打开。消费本次详情请求，保留列表筛选和回收站状态。
        this.$nextTick(() => {
          if (this.$route !== route || this._tabDeactivated || this._isDestroyed) return
          const query = { ...route.query }
          delete query.view_id
          delete query.bom_id
          this.$router.replace({ path: route.path, hash: route.hash, query }, () => {})
          if (typeof viewId !== 'string' || !/^[1-9]\d*$/.test(viewId)) return this.$message.warning('BOM 详情地址无效')
          const deleted = query.deleted === 'only'
          if (deleted && !this.deletedDialog.visible) this.openDeletedDialog()
          this.openDetailById(viewId, deleted)
        })
      }
    }
  },
  created() {
    this.query.keyword = routeSearchKeyword(this.$route)
    this.load()
    if (this.$route.query.deleted === 'only') this.openDeletedDialog()
  },
  mounted() {
    // 以表格真实宽度决定列组合，侧栏收起或展开时表头、数据行同步增减列，保留勾选。
    this.bomTableObserver = new ResizeObserver(([entry]) => {
      cancelAnimationFrame(this.bomResizeFrame)
      if (!entry.contentRect.width) return
      const compact = entry.contentRect.width < 1068
      if (compact === this.compactBom) return
      // 列切换会同步改变行高。在下一个绘制帧更新，避免在 ResizeObserver 通知周期内反复触发布局。
      this.bomResizeFrame = requestAnimationFrame(() => {
        this.compactBom = compact
        this.$nextTick(() => this.$refs.bomTable?.doLayout())
      })
    })
    this.bomTableObserver.observe(this.$refs.bomTable.$el)
  },
  beforeDestroy() {
    this.bomTableObserver?.disconnect()
    cancelAnimationFrame(this.bomResizeFrame)
  },
  methods: {
    capabilitySummary,
    stageDisplayName,
    getRowActions(row) {
      return [
        { key: 'view', label: '查看', icon: 'el-icon-view', visible: true },
        { key: 'edit', label: '编辑', icon: 'el-icon-edit', visible: this.canEditBom(row) },
        { key: 'activate', label: '启用', icon: 'el-icon-video-play', visible: row.status === 'inactive' && this.canAction('activate') },
        { key: 'expand', label: '展开算量', icon: 'el-icon-share', visible: this.$can(['bom.expand', 'bom.manage.view']) && row.status === 'active' && this.isEffective(row) },
        { key: 'submit', label: '启用', icon: 'el-icon-check', visible: this.isDraftEditable(row) && this.canAction('submit') },
        { key: 'setDefault', label: '设为默认', icon: 'el-icon-star-off', visible: this.canSetDefault(row) && this.canAction('setDefault') },
        { key: 'copyVersion', label: '复制新版', icon: 'el-icon-document-copy', visible: row.status !== 'draft' && this.$can('bom.manage.create') },
        { key: 'deactivate', label: '停用', icon: 'el-icon-video-pause', danger: true, visible: row.status === 'active' && row.is_default !== true && this.canAction('deactivate') },
        { key: 'delete', label: '移入回收站', icon: 'el-icon-delete', danger: true, visible: this.canDeleteBom(row) }
      ].filter(item => item.visible)
    },
    handleRowAction(row, key) {
      if (!this.getRowActions(row).some(item => item.key === key)) return
      if (key === 'view') return this.openDetail(row)
      if (key === 'edit') return this.$router.push(`/bom/${row.id}/edit`)
      if (key === 'copyVersion') return this.copyVersion(row)
      if (key === 'expand') return this.$router.push({ path: '/bom/expand', query: { bom_id: row.id } })
      return this.action(row, key)
    },
    minuteText(value) { return value ? String(value).replace('T', ' ').slice(0, 16) : '-' },
    skuText(row) { return (row.sku && [row.sku.sku_code, row.sku.sku_name].filter(Boolean).join(' ')) || '-' },
    onSelection(rows) { this.selected = rows },
    // ── 批量设置工时提成 ──
    openBatch() {
      if (!this.selected.length) return
      this.batchDialog = createBatchDialog(true)
    },
    async requestTemplates(params) {
      if (!params.ids) return listPerformanceTemplates({ per_page: 10, ...params })
      const responses = await Promise.all(params.ids.map(id => getPerformanceTemplate(id)))
      return { data: { data: responses.map(response => response.data.data), total: responses.length } }
    },
    templateLabel(row) { return row.template_name + (row.is_default ? '（默认）' : '') },
    requestSourceBoms(params) { return listBoms({ per_page: 10, ...params }) },
    sourceBomLabel(row) { return [row.bom_no, row.bom_name, row.version].filter(Boolean).join(' / ') },
    batchPayload() {
      const scope = []
      if (this.batchDialog.source_type === 'bom' && this.batchDialog.scopeMinutes) scope.push('minutes')
      if (this.batchDialog.scopeRates) scope.push('rates')
      const source = this.batchDialog.source_type === 'template'
        ? { template_id: this.batchDialog.template_id }
        : { source_bom_id: this.batchDialog.source_bom_id }
      return { bom_ids: this.selected.map(r => r.id), source_type: this.batchDialog.source_type, ...source, scope, overwrite: this.batchDialog.overwrite }
    },
    async previewBatch() {
      const dialog = this.batchDialog
      if (dialog.loading) return
      const payload = this.batchPayload()
      if (!payload.scope.length) return this.$message.warning('请至少勾选一项范围')
      if (payload.source_type === 'template' && !payload.template_id) return this.$message.warning('请选择提成模板')
      if (payload.source_type === 'bom' && !payload.source_bom_id) return this.$message.warning('请选择来源 BOM')
      dialog.loading = true
      try {
        const { data } = await batchPreviewBomOperationStandards(payload)
        if (dialog !== this.batchDialog || !dialog.visible) return
        // 保存生成本次预览的完整请求，应用时不重读可能已经刷新的列表勾选和来源。
        dialog.previewPayload = payload
        dialog.preview = data.data || []
        dialog.summary = data.summary || {}
        dialog.step = 2
      } catch (e) {
        if (dialog === this.batchDialog && dialog.visible) this.$message.error(e.userMessage || '批量预览失败')
      } finally { dialog.loading = false }
    },
    async applyBatch() {
      const dialog = this.batchDialog
      if (dialog.loading || dialog.step !== 2 || !dialog.previewPayload) return
      dialog.loading = true
      try {
        const { data } = await batchApplyBomOperationStandards(dialog.previewPayload)
        const s = data.summary || {}
        this.$message.success(`批量设置完成：${s.boms_changed || 0} 个 BOM、${s.nodes_changed || 0} 道节点有改动`)
        dialog.visible = false
        this.load()
      } catch (e) { this.$message.error(e.userMessage || '批量设置失败') } finally { dialog.loading = false }
    },
    batchFieldText(f) { return { setup_minutes: '准备工时', unit_minutes: '单件工时', performance: '提成' }[f] || f },
    batchValueText(f, v) {
      if (f === 'performance') {
        if (!v) return '—'
        const map = { inherit: '沿用模板', zero: '不计' }
        if (v.mode === 'override') return pricingText(v)
        return map[v.mode] || v.mode
      }
      return v === null || v === undefined ? '未设' : Number((Number(v) / 60).toFixed(3)) + ' 小时'
    },
    // ── 导出工时提成 ──
    async exportStandards() {
      if (!this.selected.length) return
      this.exporting = true
      try {
        const { data } = await exportBomOperationStandards({ bom_ids: this.selected.map(r => r.id) })
        const rows = data.data || []
        if (!rows.length) return this.$message.warning('所选 BOM 没有可导出的工时提成节点')
        const mod = await import('xlsx')
        const XLSX = mod.default || mod
        const hasPerf = rows.some(r => 'performance_mode' in r)
        const MODE = { inherit: '沿用模板', override: '自定义', zero: '不计' }
        const out = rows.map(r => {
          const row = {
            'BOM编号': r.bom_no, 'BOM名称': r.bom_name, '配置版本': r.version_token,
            '路线编号': r.routing_no, '路线版本': r.routing_version, '节点ID': r.routing_operation_id,
            '顺序': r.sequence, '工序': r.operation_name,
            '执行域(生产/发货)': r.execution_context === 'shipment' ? '发货' : '生产',
            '所属阶段': stageDisplayName(r), '发货能力': r.execution_context === 'shipment' ? capabilitySummary(r) : '',
            '准备工时(小时)': r.setup_minutes === null || r.setup_minutes === undefined ? '' : Number((r.setup_minutes / 60).toFixed(3)),
            '单件工时(小时)': r.unit_minutes === null || r.unit_minutes === undefined ? '' : Number((r.unit_minutes / 60).toFixed(3))
          }
          if (hasPerf) {
            row['提成方式(沿用模板/自定义/不计)'] = MODE[r.performance_mode] || r.performance_mode
            row['比例(%)'] = r.performance_rate === null || r.performance_rate === undefined ? '' : Number((r.performance_rate * 100).toFixed(4))
            row['计酬方式'] = r.performance_mode === 'override' ? (isPieceRate(r) ? '固定计件单价' : '按销售比例') : ''
            row['固定计件单价(元/件)'] = r.fixed_unit_price == null ? '' : Number(r.fixed_unit_price)
          }
          return row
        })
        const book = XLSX.utils.book_new()
        XLSX.utils.book_append_sheet(book, XLSX.utils.json_to_sheet(out), '工时提成')
        const ts = new Date()
        const pad = n => String(n).padStart(2, '0')
        XLSX.writeFile(book, `BOM工时提成_${ts.getFullYear()}${pad(ts.getMonth() + 1)}${pad(ts.getDate())}${pad(ts.getHours())}${pad(ts.getMinutes())}.xlsx`)
        this.$message.success('导出成功' + ((data.skipped || []).length ? `（跳过 ${data.skipped.length} 个未选工艺路线的 BOM）` : ''))
      } catch (e) { this.$message.error(e.userMessage || '导出失败') } finally { this.exporting = false }
    },
    // ── 导入工时提成 ──
    openImport() {
      this.importDialog = { visible: true, step: 1, loading: false, rows: [], preview: [], summary: null, error: '' }
    },
    async importFile(file) {
      this.importDialog.error = ''
      this.importDialog.rows = []
      try {
        const mod = await import('xlsx')
        const XLSX = mod.default || mod
        const book = XLSX.read(await file.raw.arrayBuffer(), { type: 'array' })
        const sheet = book.Sheets[book.SheetNames[0]]
        const grid = XLSX.utils.sheet_to_json(sheet, { header: 1, defval: '' })
        const header = (grid[0] || []).map(h => String(h).trim())
        const col = (...names) => names.map(n => header.indexOf(n)).find(i => i >= 0) ?? -1
        const cols = {
          bom_no: col('BOM编号'), version_token: col('配置版本'), node: col('节点ID'),
          setup: col('准备工时(小时)', '准备工时（小时）'), unit: col('单件工时(小时)', '单件工时（小时）'),
          mode: col('提成方式(沿用模板/自定义/不计)', '提成方式(沿用模板/指定比例/不计)', '提成方式（沿用模板/指定比例/不计）', '提成方式'), rate: col('比例(%)', '比例（%）'),
          pricing: col('计酬方式'), price: col('固定计件单价(元/件)', '固定计件单价（元/件）')
        }
        for (const [key, name] of [['bom_no', 'BOM编号'], ['version_token', '配置版本'], ['node', '节点ID'], ['setup', '准备工时(小时)'], ['unit', '单件工时(小时)']]) {
          if (cols[key] < 0) { this.importDialog.error = `缺少表头「${name}」，请使用导出的模板文件`; return }
        }
        const toMinutes = v => { const s = String(v ?? '').trim(); return s === '' ? null : Number((Number(s) * 60).toFixed(2)) }
        const MODE_CN = { 沿用模板: 'inherit', 自定义: 'override', 指定比例: 'override', 不计: 'zero' }
        this.importDialog.rows = grid.slice(1)
          .filter(cells => cells.some(c => String(c).trim() !== ''))
          .map(cells => {
            const rec = {
              bom_no: String(cells[cols.bom_no] ?? '').trim(),
              version_token: String(cells[cols.version_token] ?? '').trim(),
              routing_operation_id: Number(cells[cols.node]) || 0,
              setup_minutes: toMinutes(cells[cols.setup]),
              unit_minutes: toMinutes(cells[cols.unit])
            }
            if (cols.mode >= 0) {
              const m = String(cells[cols.mode] ?? '').trim()
              rec.performance_mode = m === '' ? null : (MODE_CN[m] ?? m)
              const p = cols.rate >= 0 ? String(cells[cols.rate] ?? '').trim() : ''
              const pricing = String(cells[cols.pricing] ?? '').trim()
              const price = String(cells[cols.price] ?? '').trim()
              const modes = { '按销售比例': 'sales_ratio', '固定计件单价': 'fixed_piece_rate' }
              rec.pricing_mode = rec.performance_mode === 'override' ? (modes[pricing] || pricing || 'sales_ratio') : null
              rec.performance_rate = p === '' ? null : /^\d+(\.\d{1,4})?$/.test(p) ? (Number(p) / 100).toFixed(6) : Number(p) / 100
              rec.fixed_unit_price = price === '' ? null : price
            }
            return rec
          })
        if (!this.importDialog.rows.length) this.importDialog.error = '文件里没有可导入的数据行'
      } catch {
        this.importDialog.error = '文件解析失败，请使用导出的 xlsx 模板'
      }
    },
    async previewImport() {
      if (!this.importDialog.rows.length) return
      this.importDialog.loading = true
      try {
        const { data } = await importPreviewBomOperationStandards({ rows: this.importDialog.rows })
        this.importDialog.preview = data.data || []
        this.importDialog.summary = data.summary || null
        this.importDialog.step = 2
      } catch (e) { this.$message.error(e.userMessage || '导入预览失败') } finally { this.importDialog.loading = false }
    },
    async applyImport() {
      this.importDialog.loading = true
      try {
        const { data } = await importApplyBomOperationStandards({ rows: this.importDialog.rows })
        this.$message.success(`导入完成：变更 ${(data.summary || {}).changed || 0} 行`)
        this.importDialog.visible = false
        this.load()
      } catch (e) {
        const payload = e.response && e.response.data
        if (payload && Array.isArray(payload.data)) {
          this.importDialog.preview = payload.data
          this.importDialog.summary = payload.summary || null
          this.importDialog.step = 2
        }
        this.$message.error(e.userMessage || '导入失败，存在错误行')
      } finally { this.importDialog.loading = false }
    },
    importChangeText(row) {
      if (row.status !== 'changed') return '—'
      return (row.changes || []).map(c => `${this.batchFieldText(c.field)} ${this.batchValueText(c.field, c.from)} → ${this.batchValueText(c.field, c.to)}`).join('；')
    },
    params() {
      const [date_from, date_to] = this.query.dateRange || []
      return {
        ...this.query,
        date_from,
        date_to,
        dateRange: undefined,
        page: this.page,
        per_page: this.perPage,
        include_stats: 1
      }
    },
    async load() {
      this.loading = true
      try {
        const { data } = await listBoms(this.params())
        this.rows = data.data || []
        this.selected = []
        this.total = data.total || 0
        if (data.last_page && this.page > data.last_page) {
          this.page = data.last_page
          return await this.load()
        }
        if (data.stats) {
          this.stats = data.stats
        } else {
          this.stats = {
            total: this.total,
            active: this.rows.filter(x => x.status === 'active').length,
            temporary: this.rows.filter(x => x.bom_type === 'temporary').length,
            draft: this.rows.filter(x => x.status === 'draft').length
          }
        }
      } catch {
        this.$message.error('加载 BOM 列表失败')
      } finally {
        this.loading = false
      }
    },
    search() {
      this.page = 1
      this.load()
    },
    openDeletedDialog() {
      if (!this.$can('bom.manage.view')) return
      Object.assign(this.deletedDialog, { visible: true, keyword: '', page: 1, perPage: 10 })
      this.loadDeleted()
    },
    async loadDeleted() {
      this.deletedDialog.loading = true
      try {
        const { data } = await listBoms({ deleted: 'only', keyword: this.deletedDialog.keyword, page: this.deletedDialog.page, per_page: this.deletedDialog.perPage })
        this.deletedDialog.rows = data.data || []
        this.deletedDialog.total = data.total || 0
        if (data.last_page && this.deletedDialog.page > data.last_page) {
          this.deletedDialog.page = data.last_page
          return await this.loadDeleted()
        }
      } catch (error) {
        this.$message.error(error.userMessage || '加载 BOM 回收站失败')
      } finally {
        this.deletedDialog.loading = false
      }
    },
    searchDeleted() {
      this.deletedDialog.page = 1
      this.loadDeleted()
    },
    resetDeletedSearch() {
      this.deletedDialog.keyword = ''
      this.searchDeleted()
    },
    changeDeletedPage(page) {
      this.deletedDialog.page = page
      this.loadDeleted()
    },
    changeDeletedSize(size) {
      this.deletedDialog.perPage = size
      this.searchDeleted()
    },
    reset() {
      this.query = {
        keyword: '',
        product_id: '',
        sku_id: '',
        output_item_id: '',
        status: '',
        bom_type: '',
        is_default: '',
        dateRange: []
      }
      this.search()
    },
    filterOverview(status = '', type = '') {
      this.query.status = status
      this.query.bom_type = type
      this.query.is_default = ''
      this.search()
    },
    clearFilterTag() {
      if (this.query.status) this.query.status = ''
      else if (this.query.bom_type) this.query.bom_type = ''
      else if (this.query.is_default === 'true') this.query.is_default = ''
      else this.query.keyword = ''
      this.search()
    },
    statusText(v) {
      return ({ draft: '草稿', active: '启用', inactive: '已停用', archived: '已归档' })[v] || v
    },
    detailHint(row) {
      if (row.status === 'inactive') return '已停用，保存为草稿后可重新启用。'
      if (row.status === 'draft') return '草稿可直接编辑或启用。'
      if (row.status === 'archived') return '已归档，仅供查阅。'
      if (this.isExpired(row)) return '方案已过期。'
      if (this.isNotYetEffective(row)) return '尚未到方案生效日。'
      return row.bom_type === 'temporary' ? '临时 BOM 仅供所属工单使用，不参与全局默认匹配。' : '已启用，可用于展开算量与生产工单。'
    },
    displayStatusClass(row) {
      return ({ active: 'enabled', draft: 'warning' })[row.status] || 'disabled'
    },
    isDraftEditable(row) { return row.status === 'draft' },
    canEditBom(row) { return this.$can('bom.manage.edit') && !row.deleted_at && ['draft', 'inactive'].includes(row.status) },
    canDeleteBom(row) { return this.$can('bom.manage.delete') && !row.deleted_at && !row.is_default && ['draft', 'inactive'].includes(row.status) },
    canCopyToOther(row) { return !['custom', 'temporary'].includes(row.bom_type) },
    canSetDefault(row) { return row.bom_type !== 'temporary' && row.status === 'active' && !row.is_default && this.isEffective(row) },
    isEffective(row) { return !this.isExpired(row) && !this.isNotYetEffective(row) },
    isExpired(row) {
      if (!row.expire_date) return false
      return this.toDateOnly(row.expire_date) < this.today()
    },
    isNotYetEffective(row) {
      if (!row.effective_date) return false
      return this.toDateOnly(row.effective_date) > this.today()
    },
    today() {
      const d = new Date()
      d.setHours(0, 0, 0, 0)
      return d
    },
    toDateOnly(value) {
      const d = new Date(value)
      d.setHours(0, 0, 0, 0)
      return d
    },
    dateText(value) {
      if (!value) return '-'
      return String(value).slice(0, 10)
    },
    displayStatusType(row) {
      return ({ active: 'success', draft: 'warning' })[row.status] || 'info'
    },
    openDetail(row, deleted = false) {
      if (!row || !row.id) return
      return this.openDetailById(row.id, deleted)
    },
    async openDetailById(id, deleted = false) {
      if (!id || (deleted && !this.$can('bom.manage.view'))) return
      // 详情入口共用缓存列表。切换单据时不让前一次慢响应覆盖新弹窗。
      const dialog = { visible: true, loading: true, activeTab: 'basic', data: null, deleted }
      this.detailDialog = dialog
      try {
        const { data } = await getBom(id, deleted ? { deleted: 'only' } : undefined)
        dialog.data = data
      } catch (e) {
        if (this.detailDialog !== dialog) return
        this.$message.error(e.userMessage || '加载 BOM 详情失败')
        dialog.visible = false
      } finally {
        dialog.loading = false
      }
    },
    outputItemText(bom) {
      if (!bom || !bom.output_item) return '-'
      return [bom.output_item.item_code, bom.output_item.item_name, bom.output_item.spec].filter(Boolean).join(' ')
    },
    childBomText(row) {
      if (row.child_bom) return `${row.child_bom.bom_no} / ${row.child_bom.version}`
      if (row.child_bom_id) return '指定子 BOM 不可用'
      const item = row.component_item
      if (!item || !['semi_finished', 'finished_product'].includes(item.item_type)) return '—'
      const purchased = item.manufacturing_strategy === 'purchase' || ((!item.manufacturing_strategy || item.manufacturing_strategy === 'unspecified') && item.is_purchase_item && !item.is_production_item)
      return purchased ? '—' : '默认生效子BOM'
    },
    routingStatusText(status) { return ({ draft: '草稿', active: '已生效', retired: '已退役' })[status] || status || '—' },
    detailHours(minutes) { return minutes == null ? '未设' : Number((Number(minutes) / 60).toFixed(4)) },
    detailRate: pricingText,
    performanceModeText(mode) { return ({ inherit: '沿用模板', override: '自定义', zero: '明确不计' })[mode] || '未配置' },
    performanceSourceText(resolved) {
      if (!resolved) return '未配置'
      const source = ({ bom: '本 BOM', zero: '明确不计', category: '分类模板', default: '默认模板', missing: '未配置' })[resolved.source] || '未配置'
      return resolved.template ? `${source} · ${resolved.template.template_name}` : source
    },
    outputUnitText(bom) {
      if (!bom || !bom.output_item || !bom.output_item.unit) return '-'
      const u = bom.output_item.unit.standard_unit || bom.output_item.unit
      return `${u.unit_code || ''} ${u.unit_name || ''}`.trim() || '-'
    },
    cutRequirement(row) {
      if (cuttingQuantityBasis(row) === 'total_length') {
        const length = totalLengthMetres(row.total_length_mm ?? row.cutting_quantity_snapshot?.total_length_mm)
        return length ? `每份总用量 ${length} m` : '总用量未填写'
      }
      if (row.cutting_quantity_snapshot?.quantity_source === 'manual' && row.cut_length_mm == null) return '按数量填写'
      if (row.cut_length_mm == null) return '无需下料'
      const dims = [row.cut_length_mm, row.cut_width_mm, row.cut_thickness_mm].filter(v => v != null).map(v => Number(v).toLocaleString('zh-CN')).join(' × ')
      return dims + ' mm' + (row.piece_qty ? ' × ' + Number(row.piece_qty).toLocaleString('zh-CN') + (row.cut_width_mm != null ? '件' : '段') : '')
    },
    stockRequirement(row) {
      if (!row) return ''
      const stock = row.cutting_quantity_snapshot && row.cutting_quantity_snapshot.stock_dimensions
      if (!stock) return ''
      const dims = [stock.length_mm, stock.width_mm].filter(v => v != null).map(v => Number(v).toLocaleString('zh-CN')).join(' × ')
      return dims ? `原料标准 ${dims} mm` : ''
    },
    lineQuantity(row) {
      if (!row) return '-'
      const qty = row.cutting_quantity_snapshot ? row.cutting_quantity_snapshot.theoretical_qty : row.qty
      return qty == null ? '-' : Number(qty).toLocaleString('zh-CN', { maximumFractionDigits: 8 })
    },
    bomTypeText(v) {
      return ({ standard: '标准 BOM', custom: '定制 BOM', trial: '试制 BOM', temporary: '临时 BOM' })[v] || v || '-'
    },
    actionText(v) {
      return ({ create: '新增', update: '编辑', submit: '提交', approve: '历史通过', reject: '历史驳回', order_delivery: '订单配料', sales_adjustment: '生产确认调整', activate: '启用', deactivate: '停用', set_default: '设默认', copy_version: '复制新版本', delete: '移入回收站', soft_delete: '移入回收站', restore: '恢复' })[v] || v
    },
    editFromDetail(bom) {
      if (this.detailDialog.deleted || !this.canEditBom(bom)) return
      this.detailDialog.visible = false
      this.$router.push(`/bom/${bom.id}/edit`)
    },
    expandFromDetail(bom) {
      if (this.detailDialog.deleted) return
      this.detailDialog.visible = false
      this.$router.push({ path: '/bom/expand', query: { bom_id: bom.id } })
    },
    async switchVersionInDialog(id) {
      const dialog = this.detailDialog
      if (dialog.deleted) return
      dialog.loading = true
      try {
        const { data } = await getBom(id)
        dialog.data = data
      } catch {
        if (this.detailDialog === dialog) this.$message.error('切换版本失败')
      } finally {
        dialog.loading = false
      }
    },
    canAction(type) {
      const permission = {
        submit: 'bom.manage.edit',
        activate: 'bom.manage.toggle_status',
        deactivate: 'bom.manage.toggle_status',
        setDefault: 'bom.manage.toggle_status',
        delete: 'bom.manage.delete',
        restore: 'bom.manage.delete'
      }[type]
      return Boolean(permission) && this.$can(permission)
    },
    action(row, type) {
      if (!row || !this.canAction(type) || (row.deleted_at && type !== 'restore')) return
      if (type === 'setDefault' && !this.canSetDefault(row)) return
      if (type === 'delete' && !this.canDeleteBom(row)) return
      if (type === 'restore' && (!row.deleted_at || !this.$can('bom.manage.delete'))) return
      const text = {
        submit: '启用',
        activate: '启用',
        deactivate: '停用',
        setDefault: '设为默认',
        delete: '移入回收站',
        restore: '恢复'
      }[type]
      this.opDialog = { visible: true, loading: false, row, type, text, setDefault: false }
    },
    async confirmAction() {
      const { row, type, text } = this.opDialog
      if (!row || !this.canAction(type) || this.opDialog.loading) return
      const api = {
        submit: submitBom,
        activate: activateBom,
        deactivate: deactivateBom,
        setDefault: setDefaultBom,
        delete: deleteBom,
        restore: restoreBom
      }[type]
      this.opDialog.loading = true
      try {
        let response
        if (type === 'submit') {
          const options = { set_default: Boolean(row.bom_type !== 'temporary' && this.opDialog.setDefault && this.$can('bom.manage.toggle_status')) }
          const key = 'bom_submit_' + row.id
          const pending = pendingProductionDecision(key)
          if (pending && Boolean(pending.set_default) !== options.set_default) return this.$message.warning('上次提交结果尚未确认，请先刷新核对 BOM 状态；继续重试时须保持上次默认版本选择。')
          response = await executeProductionDecision(key, options, payload => api(row.id, payload))
        } else response = await api(row.id)
        this.$message.success(response.data.message || `${text}成功`)
        this.opDialog.visible = false
        if (type === 'delete' || type === 'restore') {
          if (this.detailDialog.data && this.detailDialog.data.id === row.id) {
            this.detailDialog.visible = false
            this.detailDialog.data = null
          }
          if (this.deletedDialog.visible) await this.loadDeleted()
        }
        await this.load()
        if (this.detailDialog.visible && this.detailDialog.data && this.detailDialog.data.id === row.id) {
          const dialog = this.detailDialog
          const { data } = await getBom(row.id)
          if (dialog.data?.id === row.id) dialog.data = data
        }
      } catch (error) {
        this.$message.error(error.userMessage || `${text}失败`)
      } finally {
        this.opDialog.loading = false
      }
    },
    copyVersion(row) {
      if (!row || row.deleted_at || !this.$can('bom.manage.create')) return
      this.versionDialog = { visible: true, loading: false, row, version: this.nextVersion(row.version), target: 'same', output_item_id: null }
    },
    async confirmCopyVersion() {
      const { row, version, target, output_item_id: outputItemId } = this.versionDialog
      if (!row || !this.$can('bom.manage.create') || this.versionDialog.loading) return
      if (!version) return this.$message.error('请输入新版本号')
      if (target === 'other' && !this.canCopyToOther(row)) return this.$message.warning('定制和临时 BOM 仅支持复制同物料新版本')
      if (target === 'other' && !outputItemId) return this.$message.error('请选择目标物料')
      if (target === 'other' && Number(outputItemId) === Number(row.output_item_id)) return this.$message.error('跨物料复制请选择与原产出物料不同的目标物料')
      this.versionDialog.loading = true
      try {
        const { data } = await copyBomVersion(row.id, target === 'other' ? { version, output_item_id: outputItemId } : { version })
        this.$message.success(data.message || '已复制为新版本草稿')
        this.versionDialog.visible = false
        if (this.detailDialog.visible) {
          this.detailDialog.visible = false
        }
        this.$router.push(this.$can('bom.manage.edit') ? `/bom/${data.data.id}/edit` : { path: '/bom/boms', query: { view_id: data.data.id } })
      } catch (error) {
        this.$message.error(error.userMessage || '复制新版本失败')
      } finally {
        this.versionDialog.loading = false
      }
    },
    nextVersion(v) {
      const m = String(v || 'V1.0').match(/^(.*?)(\d+)$/)
      return m ? `${m[1]}${Number(m[2]) + 1}` : `${v}-2`
    }
  }
}
</script>

<style scoped>
.stage-name,
.capability-note {
  display: block;
  min-width: 0;
  overflow-wrap: anywhere;
  color: #008b4b;
}
.capability-note {
  line-height: 1.4;
  color: #64748b;
}
.bom-list-page {
  padding: 16px 20px 24px;
  background: #f8fafc;
  min-width: 0;
  min-height: calc(100vh - 54px);
  box-sizing: border-box;
}

/* 顶部标头卡片 (100% 对齐主数据中心 / SkuList.vue 风格) */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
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
  min-width: 0;
  max-width: 100%;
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
}
.head-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 10px;
  min-width: 0;
  max-width: 100%;
  margin-left: auto;
}
.head-actions .el-button,
.filter-actions .el-button {
  flex-shrink: 0;
}
.head-actions .el-button + .el-button,
.filter-actions .el-button + .el-button {
  margin-left: 0;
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
.btn-default {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #374151 !important;
}
.btn-default:hover {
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
.metric-all .metric-icon-box {
  background: #f1f5f9;
  color: #475569;
}
.metric-active .metric-icon-box {
  background: #e8f5e9;
  color: #008b4b;
}
.metric-temporary .metric-icon-box {
  background: #fef3c7;
  color: #d97706;
}
.metric-default .metric-icon-box {
  background: #f0fdf4;
  color: #008b4b;
}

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
.fw-bold {
  font-weight: 700;
}

/* 表格与筛选卡片容器 */
.table-container-card {
  container-type: inline-size;
  min-width: 0;
  box-sizing: border-box;
  background: #ffffff;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
  border: 1px solid #e2e8f0;
}
.filter-toolbar {
  display: grid;
  gap: 12px;
  min-width: 0;
  padding-bottom: 14px;
  margin-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.filter-primary-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  min-width: 0;
}
.filter-primary-fields {
  flex: 1;
}
.filter-advanced-fields {
  padding-top: 12px;
  border-top: 1px solid #f1f5f9;
}
.filter-fields {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
}
.filter-fields > * {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.filter-input-search {
  width: 230px;
}
.filter-select-md {
  width: 170px;
}
.filter-select-xs {
  width: 122px;
}
.filter-date-picker {
  width: 290px;
  flex: 0 1 290px;
}
.filter-date-picker ::v-deep .el-range-separator {
  flex: 0 0 24px;
  width: 24px;
  padding: 0;
  white-space: nowrap;
}
.filter-date-picker ::v-deep .el-range-input {
  flex: 1;
  min-width: 0;
  width: 0;
}
.metric-overview-grid,
.metric-card,
.metric-info {
  min-width: 0;
  box-sizing: border-box;
}
.bom-table ::v-deep .cell {
  padding-left: 8px;
  padding-right: 8px;
}
.compact-bom .cell-ellipsis,
.compact-bom .cell-stack,
.compact-bom .compact-tags {
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: normal;
}
.compact-bom .compact-tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  margin-top: 5px;
  line-height: 17px;
}
.compact-bom .compact-output {
  border-top: 1px solid #edf1f5;
  margin-top: 4px;
  padding-top: 4px;
  color: #64748b;
}
.compact-bom ::v-deep .cell {
  line-height: 1.5;
  padding: 0 6px;
}
.compact-bom ::v-deep th .cell {
  font-size: 12px;
}
.filter-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  max-width: 100%;
  margin-left: auto;
}
.filter-actions .el-button--text i {
  margin-left: 4px;
}
.selection-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  min-width: 0;
  padding: 4px 12px;
  margin-bottom: 10px;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  background: #f0fdf4;
  color: #008b4b;
  font-size: 12px;
}
.selection-toolbar .el-button + .el-button {
  margin-left: 0;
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

/* 表格样式 */
.bom-table ::v-deep th {
  background: #f8fafc !important;
  color: #334155 !important;
  font-weight: 600;
  font-size: 13px;
}
.item-code-chip {
  display: inline-block;
  padding: 2px 8px;
  background: #f1f5f9;
  color: #0f172a;
  border-radius: 4px;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  font-weight: 600;
  border: 1px solid #e2e8f0;
}
.bom-name-text {
  color: #0f172a;
  font-weight: 600;
  margin-top: 4px;
}
.bom-code-row {
  display: flex;
  align-items: center;
  gap: 4px;
  min-width: 0;
}
.bom-type-tag {
  flex-shrink: 0;
  padding: 0 4px;
  border-radius: 3px;
  background: #f1f5f9;
  color: #475569;
  font-size: 11px;
  white-space: nowrap;
}
.bom-type-tag.custom {
  background: #f0fdf4;
  color: #008b4b;
}
.bom-type-tag.trial {
  background: #f5f3ff;
  color: #6d28d9;
}
.bom-type-tag.temporary,
.validity-alert,
.cut-warning {
  background: #fffbeb;
  color: #92400e;
}
.cut-warning {
  display: block;
  padding: 3px 6px;
  border-radius: 4px;
  line-height: 1.45;
  white-space: normal;
}
.cell-ellipsis {
  display: block;
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  box-sizing: border-box;
}
.cell-stack {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.cell-stack-center {
  align-items: center;
}
.cell-stack small {
  color: #64748b;
  font-size: 12px;
}
.version-tag {
  display: inline-block;
  padding: 1px 6px;
  background: #f1f5f9;
  color: #334155;
  border-radius: 3px;
  font-family: Consolas, monospace;
  font-size: 12px;
  font-weight: 600;
}
.default-badge {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 12px;
  color: #64748b;
  background: #f1f5f9;
}
.default-badge.is_default {
  color: #008b4b;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  font-weight: 600;
}
.validity-text {
  font-size: 12px;
  color: #475569;
}
.updated-time {
  display: inline-block;
  font-size: 12px;
  line-height: 1.5;
  font-variant-numeric: tabular-nums;
  word-break: normal;
}
.text-muted {
  color: #94a3b8;
}

/* 启用状态 */
.status-pill {
  display: inline-block;
  padding: 2px 8px;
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
.status-pill.warning {
  background: #fffbeb;
  color: #d97706;
  border: 1px solid #fde68a;
}
/* 操作列链接 */
.row-action-links {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: nowrap;
  gap: 6px;
  white-space: nowrap;
}
.row-action-links .el-button,
.row-action-links .el-dropdown {
  flex-shrink: 0;
}
.row-action-links .el-button + .el-button {
  margin-left: 0;
}
.row-action-links .el-button {
  padding: 5px 0;
}
.theme-btn-link {
  color: #008b4b !important;
}
.theme-btn-link:hover {
  color: #00763f !important;
}
.danger-btn-link {
  color: #ef4444 !important;
}
.warning-btn-link {
  color: #d97706 !important;
}

/* 底部分页行 */
.pager-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: 14px;
  flex-wrap: wrap;
  gap: 12px;
}
.pager-total {
  font-size: 13px;
  color: #64748b;
}
/* 响应式断点 */
@media (max-width: 1200px) {
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 768px) {
  .bom-list-page {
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
    grid-template-columns: minmax(0, 1fr);
  }
  .filter-input-search,
  .filter-select-md,
  .filter-select-xs,
  .filter-date-picker {
    width: 100%;
  }
}

</style>

<style scoped>
::v-deep .bom-list-dialog {
  max-width: calc(100vw - 32px);
  box-sizing: border-box;
  min-width: 0;
}
::v-deep .bom-detail-dialog.el-dialog:not(.is-fullscreen) {
  display: flex;
  flex-direction: column;
  max-height: 88vh;
  margin-top: 6vh !important;
  margin-bottom: 6vh;
  overflow: hidden;
}
::v-deep .bom-detail-dialog .el-dialog__header,
::v-deep .bom-detail-dialog .el-dialog__footer {
  flex-shrink: 0;
}
::v-deep .bom-detail-dialog .el-dialog__body {
  min-height: 0;
  overflow-y: auto;
}
::v-deep .bom-list-dialog .info-grid-4,
::v-deep .bom-list-dialog .info-item,
::v-deep .bom-list-dialog .version-log-layout,
::v-deep .bom-list-dialog .version-section,
::v-deep .bom-list-dialog .log-section {
  min-width: 0;
  box-sizing: border-box;
}
::v-deep .bom-list-dialog .detail-position-block {
  min-width: 0;
  margin-bottom: 16px;
}
::v-deep .bom-list-dialog .detail-position-head,
::v-deep .bom-list-dialog .detail-performance-summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  padding: 10px 0;
  color: #475569;
}
::v-deep .bom-list-dialog .detail-performance-summary {
  border-top: 1px solid #e2e8f0;
}
::v-deep .bom-list-dialog .detail-performance-summary strong {
  color: #008b4b;
  font-variant-numeric: tabular-nums;
}
::v-deep .bom-list-dialog .performance-source-tag {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 10px;
  background: #f1f5f9;
  color: #475569;
  white-space: normal;
}
::v-deep .bom-list-dialog .batch-form .el-checkbox__input.is-checked .el-checkbox__inner,
::v-deep .bom-list-dialog .batch-form .el-checkbox__input.is-indeterminate .el-checkbox__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
::v-deep .bom-list-dialog .batch-form .el-checkbox__inner:hover,
::v-deep .bom-list-dialog .batch-form .el-checkbox__input.is-focus .el-checkbox__inner {
  border-color: #008b4b;
}
::v-deep .bom-list-dialog .batch-form .el-checkbox__input.is-checked + .el-checkbox__label,
::v-deep .bom-list-dialog .el-upload__text em {
  color: #008b4b;
}
::v-deep .bom-list-dialog .batch-form .el-radio-button__inner:hover {
  color: #008b4b;
}
::v-deep .bom-list-dialog .batch-form .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  color: #fff;
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

::v-deep .bom-list-dialog .recycle-dialog-title {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding-right: 40px;
  color: #1e293b;
}
::v-deep .bom-list-dialog .recycle-dialog-title i {
  color: #64748b;
}
::v-deep .bom-list-dialog .recycle-filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  margin-bottom: 12px;
}
::v-deep .bom-list-dialog .recycle-filter-bar .el-input {
  flex: 0 1 320px;
  max-width: 100%;
  min-width: 0;
}
::v-deep .bom-list-dialog .recycle-filter-bar .el-button + .el-button {
  margin-left: 0;
}

/* 居中弹窗样式 (完全对齐 ERP 规范) */
::v-deep .bom-list-dialog .dialog-header-banner {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 12px 16px;
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 18px;
}
::v-deep .bom-list-dialog .dialog-banner-icon {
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
::v-deep .bom-list-dialog .dialog-banner-icon.warning {
  background: #fef3c7;
  color: #d97706;
}
::v-deep .bom-list-dialog .dialog-banner-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
::v-deep .bom-list-dialog .dialog-banner-title {
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}
::v-deep .bom-list-dialog .dialog-banner-desc {
  font-size: 12px;
  color: #008b4b;
  line-height: 1.5;
}
.copy-modes ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.copy-modes ::v-deep .el-radio__inner:hover {
  border-color: #008b4b;
}
.copy-modes ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}
::v-deep .bom-list-dialog .dialog-banner-icon.warning + .dialog-banner-text .dialog-banner-desc {
  color: #b45309;
}
::v-deep .bom-list-dialog .dialog-target-card {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px 16px;
  margin-bottom: 14px;
}
::v-deep .bom-list-dialog .target-row {
  display: flex;
  align-items: center;
  padding: 4px 0;
  font-size: 13px;
}
::v-deep .bom-list-dialog .target-label {
  color: #64748b;
  width: 90px;
}
::v-deep .bom-list-dialog .target-val {
  color: #0f172a;
  font-weight: 600;
}


::v-deep .bom-list-dialog .tag-bold {
  font-weight: 700;
}
::v-deep .bom-list-dialog .detail-actions-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  background: #fff;
  padding: 10px 20px;
  border-bottom: 1px solid #e2e8f0;
  flex-wrap: wrap;
}
::v-deep .bom-list-dialog .actions-hint {
  font-size: 12px;
  color: #64748b;
  display: flex;
  align-items: center;
  gap: 5px;
}
::v-deep .bom-list-dialog .actions-right {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
}
::v-deep .bom-list-dialog .actions-right .el-button + .el-button {
  margin-left: 0;
}
::v-deep .bom-list-dialog .detail-tabs .el-tabs__header {
  margin: 0;
  background: #fff;
  padding: 0 20px;
  border-bottom: 1px solid #e2e8f0;
}
::v-deep .bom-list-dialog .detail-tabs .el-tabs__item {
  font-size: 13px;
  height: 40px;
  line-height: 40px;
}
::v-deep .bom-list-dialog .detail-tabs .el-tabs__item.is-active,
::v-deep .bom-list-dialog .detail-tabs .el-tabs__item:hover {
  color: #008b4b;
  font-weight: 700;
}
::v-deep .bom-list-dialog .detail-tabs .el-tabs__active-bar {
  background-color: #008b4b;
}
::v-deep .bom-list-dialog .detail-pane-content {
  padding: 16px 20px;
  max-height: 60vh;
  overflow-y: auto;
}
::v-deep .bom-list-dialog .detail-grid-section {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 16px;
  margin-bottom: 14px;
}
::v-deep .bom-list-dialog .custom-section {
  background: #f0fdf4;
  border-color: #bbf7d0;
}
::v-deep .bom-list-dialog .section-badge-title {
  margin: 0 0 12px;
  font-size: 14px;
  font-weight: 700;
  color: #1e293b;
  display: flex;
  align-items: center;
  gap: 6px;
}
::v-deep .bom-list-dialog .section-badge-title i {
  color: #008b4b;
  font-size: 15px;
}
::v-deep .bom-list-dialog .info-grid-4 {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px 16px;
}
::v-deep .bom-list-dialog .info-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
::v-deep .bom-list-dialog .info-k {
  font-size: 12px;
  color: #64748b;
}
::v-deep .bom-list-dialog .info-v {
  font-size: 13px;
  color: #1e293b;
  word-break: break-all;
}
::v-deep .bom-list-dialog .info-item.span-2 {
  grid-column: span 2;
}
::v-deep .bom-list-dialog .font-bold {
  font-weight: 600;
}
::v-deep .bom-list-dialog .unit-tag {
  color: #008b4b;
  font-weight: 600;
  background: #f0fdf4;
  border: 1px solid #dcfce7;
  padding: 1px 6px;
  border-radius: 4px;
  display: inline-block;
  width: fit-content;
}
::v-deep .bom-list-dialog .desc-box {
  background: #f8fafc;
  border-radius: 6px;
  padding: 10px 14px;
  font-size: 13px;
  color: #334155;
  line-height: 1.6;
}
::v-deep .bom-list-dialog .desc-box p {
  margin: 4px 0;
  overflow-wrap: anywhere;
}
::v-deep .bom-list-dialog .items-head-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
}
::v-deep .bom-list-dialog .items-count {
  font-size: 13px;
  color: #475569;
}
::v-deep .bom-list-dialog .items-count strong {
  color: #008b4b;
  font-size: 15px;
}
::v-deep .bom-list-dialog .detail-items-table {
  border-radius: 6px;
  overflow: hidden;
}
::v-deep .bom-list-dialog .detail-items-table th {
  background: #f8fafc !important;
  color: #1e293b;
  font-weight: 700;
}
::v-deep .bom-list-dialog .line-badge {
  background: #e2e8f0;
  color: #334155;
  padding: 2px 6px;
  border-radius: 3px;
  font-size: 12px;
}
::v-deep .bom-list-dialog .cut-info-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
}
::v-deep .bom-list-dialog .cut-main {
  font-size: 12px;
  color: #1e293b;
}
::v-deep .bom-list-dialog .cut-stock {
  font-size: 11px;
  color: #64748b;
}
::v-deep .bom-list-dialog .qty-highlight {
  color: #008b4b;
  font-size: 13px;
}
::v-deep .bom-list-dialog .version-log-layout {
  display: grid;
  grid-template-columns: 280px minmax(0, 1fr);
  gap: 16px;
}
::v-deep .bom-list-dialog .version-section,
::v-deep .bom-list-dialog .log-section {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 16px;
}
::v-deep .bom-list-dialog .version-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
::v-deep .bom-list-dialog .version-card-item {
  border: 1px solid #e2e8f0;
  border-left: 4px solid #94a3b8;
  border-radius: 6px;
  padding: 8px 12px;
  cursor: pointer;
  background: #f8fafc;
  transition: all 0.2s;
}
::v-deep .bom-list-dialog .version-card-item:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}
::v-deep .bom-list-dialog .version-card-item.current {
  border-left-color: #008b4b;
  background: #f0fdf4;
}
::v-deep .bom-list-dialog .version-card-item.readonly {
  cursor: default;
  pointer-events: none;
}
::v-deep .bom-list-dialog .version-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 4px;
}
::v-deep .bom-list-dialog .version-no {
  font-size: 12px;
  color: #475569;
}
::v-deep .bom-list-dialog .version-sub {
  font-size: 11px;
  color: #64748b;
  margin-top: 2px;
}
::v-deep .bom-list-dialog .dialog-log-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
::v-deep .bom-list-dialog .log-item {
  border-left: 3px solid #008b4b;
  background: #f8fafc;
  border-radius: 0 6px 6px 0;
  padding: 8px 12px;
}
::v-deep .bom-list-dialog .log-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 4px;
}
::v-deep .bom-list-dialog .log-time {
  font-size: 11px;
  color: #94a3b8;
}
::v-deep .bom-list-dialog .log-msg {
  font-size: 12px;
  color: #334155;
  line-height: 1.5;
}
::v-deep .bom-list-dialog .empty-log {
  color: #94a3b8;
  font-size: 13px;
  text-align: center;
  padding: 24px 0;
}
@media (max-width: 900px) {
  ::v-deep .bom-list-dialog .info-grid-4 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  ::v-deep .bom-list-dialog .version-log-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 600px) {
  ::v-deep .bom-list-dialog .info-grid-4 {
    grid-template-columns: minmax(0, 1fr);
  }
  ::v-deep .bom-list-dialog .detail-actions-bar {
    flex-direction: column;
    align-items: flex-start;
  }
}
::v-deep .bom-list-dialog .small {
  font-size: 12px;
}
::v-deep .bom-list-dialog .batch-form {
  display: grid;
  gap: 14px;
}
::v-deep .bom-list-dialog .batch-row {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
::v-deep .bom-list-dialog .batch-label {
  width: 80px;
  flex: none;
  color: #6b7280;
  font-size: 13px;
}
::v-deep .bom-list-dialog .batch-select {
  width: 320px;
  max-width: 100%;
}
::v-deep .bom-list-dialog .batch-preview {
  max-height: 55vh;
  overflow: auto;
}
::v-deep .bom-list-dialog .batch-bom-block {
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  padding: 8px 12px;
  margin-bottom: 8px;
}
::v-deep .bom-list-dialog .batch-bom-block.skipped {
  background: #f9fafb;
  color: #9ca3af;
}
::v-deep .bom-list-dialog .batch-bom-head {
  display: flex;
  gap: 8px;
  align-items: baseline;
}
::v-deep .bom-list-dialog .batch-changes-table {
  width: 100%;
  margin-top: 6px;
  border-collapse: collapse;
  font-size: 12px;
}
::v-deep .bom-list-dialog .batch-changes-table th,
::v-deep .bom-list-dialog .batch-changes-table td {
  border: 1px solid #e5e7eb;
  padding: 4px 8px;
  text-align: left;
}
::v-deep .bom-list-dialog .batch-changes-table th {
  background: #f9fafb;
  color: #6b7280;
  font-weight: 500;
}
::v-deep .bom-list-dialog .batch-summary,
::v-deep .bom-list-dialog .import-summary {
  margin-top: 10px;
  font-size: 13px;
  color: #374151;
}
::v-deep .bom-list-dialog .import-summary {
  margin: 0 0 10px;
}
::v-deep .bom-list-dialog .import-error {
  margin-top: 10px;
  color: #b45309;
  font-size: 13px;
}

.bom-list-tools-menu ::v-deep .el-dropdown-menu__item:not(.is-disabled):hover,
.bom-list-tools-menu ::v-deep .el-dropdown-menu__item:focus,
.bom-list-row-menu ::v-deep .el-dropdown-menu__item:not(.is-disabled):hover,
.bom-list-row-menu ::v-deep .el-dropdown-menu__item:focus {
  background: #f0fdf4;
  color: #008b4b;
}
.bom-list-row-menu ::v-deep .el-dropdown-menu__item.is-danger {
  color: #ef4444;
}
.bom-list-row-menu ::v-deep .el-dropdown-menu__item.is-danger:hover,
.bom-list-row-menu ::v-deep .el-dropdown-menu__item.is-danger:focus {
  background: #fef2f2;
  color: #dc2626;
}
.bom-list-row-menu ::v-deep .el-dropdown-menu__item.is-warning {
  color: #d97706;
}
::v-deep .bom-recycle-dialog {
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 32px);
  max-height: 85vh;
  box-sizing: border-box;
  overflow: hidden;
}
::v-deep .bom-recycle-dialog .el-dialog__header,
::v-deep .bom-recycle-dialog .el-dialog__footer {
  flex-shrink: 0;
}
::v-deep .bom-recycle-dialog .el-dialog__body {
  min-height: 0;
  overflow-y: auto;
}
::v-deep .bom-recycle-dialog .el-table__empty-block {
  width: 100% !important;
  min-width: 0;
}
::v-deep .bom-recycle-dialog .el-pagination {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  max-width: 100%;
  white-space: normal;
}
/* 以弹窗根节点的作用域限定挂载到 body 的 BOM 详情样式 */
::v-deep .bom-detail-dialog .el-dialog__header {
  padding: 0 !important;
  border-bottom: 0 !important;
}
::v-deep .bom-detail-dialog .el-dialog__body {
  padding: 0 !important;
  background: #f8fafc !important;
}
::v-deep .bom-detail-dialog .el-dialog__footer {
  padding: 12px 20px !important;
  background: #fff !important;
  border-top: 1px solid #e2e8f0 !important;
}
::v-deep .bom-detail-dialog .dialog-header-banner {
  background: #ffffff !important;
  padding: 16px 20px 14px !important;
  color: #0f172a !important;
  border-radius: 8px 8px 0 0 !important;
  border-bottom: 1px solid #e2e8f0 !important;
  margin-bottom: 0 !important;
  display: flex !important;
  flex-direction: column !important;
  align-items: stretch !important;
  gap: 4px !important;
}
::v-deep .bom-detail-dialog .banner-title-row {
  display: flex !important;
  padding-right: 40px;
  min-width: 0;
  align-items: center !important;
  justify-content: space-between !important;
}
::v-deep .bom-detail-dialog .banner-title-left {
  display: flex !important;
  min-width: 0;
  overflow-wrap: anywhere;
  align-items: center !important;
  gap: 8px !important;
  flex-wrap: wrap !important;
}
::v-deep .bom-detail-dialog .banner-title-left i {
  width: 28px !important;
  height: 28px !important;
  border-radius: 6px !important;
  background: #ecfdf5 !important;
  color: #008b4b !important;
  display: inline-flex !important;
  align-items: center !important;
  justify-content: center !important;
  font-size: 15px !important;
  border: 1px solid #bbf7d0 !important;
}
::v-deep .bom-detail-dialog .dialog-main-title {
  color: #0f172a !important;
  font-size: 16px !important;
  font-weight: 700 !important;
  letter-spacing: -0.2px !important;
}
::v-deep .bom-detail-dialog .dialog-bom-no {
  background: #f1f5f9 !important;
  color: #1e293b !important;
  border: 1px solid #cbd5e1 !important;
  padding: 1px 7px !important;
  border-radius: 4px !important;
  font-size: 12px !important;
  font-weight: 600 !important;
}
::v-deep .bom-detail-dialog .dialog-subtitle {
  color: #64748b !important;
  font-size: 12px !important;
  margin: 4px 0 0 !important;
}

/* 详情弹窗与确认弹窗高对比度显眼关闭按钮 */
::v-deep .bom-detail-dialog .el-dialog__headerbtn,
::v-deep .bom-list-dialog .el-dialog__headerbtn {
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

::v-deep .bom-detail-dialog .el-dialog__headerbtn .el-dialog__close,
::v-deep .bom-list-dialog .el-dialog__headerbtn .el-dialog__close {
  color: #334155 !important;
  font-size: 16px !important;
  font-weight: 700 !important;
  transition: color 0.2s !important;
}

::v-deep .bom-detail-dialog .el-dialog__headerbtn:hover,
::v-deep .bom-list-dialog .el-dialog__headerbtn:hover {
  background: #fee2e2 !important;
  border-color: #fca5a5 !important;
}

::v-deep .bom-detail-dialog .el-dialog__headerbtn:hover .el-dialog__close,
::v-deep .bom-list-dialog .el-dialog__headerbtn:hover .el-dialog__close {
  color: #dc2626 !important;
}
</style>
