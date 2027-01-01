<template>
  <div class="crm-page lead-page">
    <header class="page-head-card">
      <div class="head-left">
        <span class="crm-head-icon">
          <i class="el-icon-attract" />
        </span>
        <div class="title-row">
          <h1>线索中心</h1>
          <span v-if="currentUser.name" class="user-pill">
            <i class="el-icon-user" />{{ currentUser.name }}{{ currentUser.department_name ? ' · ' + currentUser.department_name : '' }}<em v-if="currentUser.is_sales" class="role-badge">销售</em>
            <em v-else class="role-badge ops">运营/管理</em>
          </span>
        </div>
      </div>
      <div class="crm-actions">
        <nav class="minor-pills" aria-label="其他线索范围">
          <button v-for="tab in minorTabs" :key="tab.value" type="button" class="minor-pill" :class="{ active: query.tab === tab.value }" :aria-pressed="query.tab === tab.value" :title="tab.desc" @click="switchTab(tab.value)">
            {{ tab.label }}<span class="minor-count">{{ tab.count === null ? '—' : tab.count }}</span><span v-if="tab.hint" class="minor-hint" :class="{ 'is-danger': tab.value === 'delegated' }">{{ tab.hint }}</span>
          </button>
        </nav>
        <div class="view-switch" role="group" aria-label="线索显示方式">
          <button type="button" :class="{ active: viewMode === 'table' }" :aria-pressed="viewMode === 'table'" @click="setViewMode('table')">
            <i class="el-icon-s-grid" /> 表格</button>
          <button type="button" :class="{ active: viewMode === 'card' }" :aria-pressed="viewMode === 'card'" @click="setViewMode('card')">
            <i class="el-icon-postcard" /> 卡片</button>
        </div>
        <crm-list-view-controls ref="views" resource="leads" title="线索" :configuration="viewConfiguration" :filters="query" :column-groups="columnGroups" :filter-options="viewFilterOptions" @apply="applyView" />
        <el-button size="small" icon="el-icon-refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button v-if="abilities.create" size="small" type="success" icon="el-icon-plus" @click="$refs.form.open()">新增线索</el-button>
      </div>
    </header>
    <nav class="lead-kpi-grid" :style="{ '--kpi-columns': coreTabs.length }" :aria-busy="loading" aria-label="线索范围">
      <button v-for="tab in coreTabs" :key="tab.value" type="button" class="kpi-card" :class="{ active: query.tab === tab.value, 'is-zero': tab.count === 0 && query.tab !== tab.value }" :aria-pressed="query.tab === tab.value" :title="tab.desc" @click="switchTab(tab.value)">
        <span class="kpi-top">
          <span class="kpi-label">{{ tab.label }}</span><span v-if="tab.dot" class="kpi-dot" :class="'is-' + tab.dot" aria-hidden="true" />
        </span>
        <span class="kpi-num-row">
          <span class="kpi-num">{{ tab.count === null ? '—' : tab.count }}</span><span class="kpi-badge" :class="'is-' + tab.badge.tone">{{ tab.badge.text }}</span>
        </span>
        <span class="kpi-meta">
          <span v-for="detail in tab.details" :key="detail.label" class="kpi-meta-item">{{ detail.label }}<b v-if="detail.value !== undefined">{{ detail.value === null ? '—' : detail.value }}</b></span>
        </span>
      </button>
    </nav>
    <div v-if="query.tab === 'public_pool'" class="context-banner" :class="abilities.claim ? 'is-green' : 'is-slate'">
      <i :class="abilities.claim ? 'el-icon-circle-check' : 'el-icon-info'" />
      <span>{{ abilities.claim ? '当前公海包含你可见的本部门及上级公海线索，可领取的线索会显示“领取”，领取后即由你负责跟进。' : '当前展示你可见的公海线索；如需跟进，请联系有分配权限的人员分配。' }}</span>
      <span v-if="!metadata.automatic_recycle_enabled" class="banner-tag">人工回收模式</span>
    </div>
    <div v-else-if="query.tab === 'pending_review'" class="context-banner is-amber">
      <i class="el-icon-warning-outline" />
      <span>待核实线索因客户强身份冲突或跨部门疑似重复暂存，核实关联客户后自动进入“待分配”，退回则回到录入人草稿。</span>
    </div>
    <div v-else-if="query.tab === 'pending_acceptance' && counts.pending_acceptance > 0" class="context-banner is-amber">
      <i class="el-icon-bell" />
      <span>你有 <b>{{ counts.pending_acceptance }}</b> 条待接收线索，请及时确认接收并开展首次联系；如不属于负责范围可填写原因退回。</span>
    </div>
    <section class="filter-card">
      <el-tag v-if="query.customer_id" class="customer-filter-tag" size="small" type="info" closable @close="clearCustomerFilter">本客户线索</el-tag>
      <div class="filter-row">
        <el-input v-model.trim="query.keyword" size="small" clearable prefix-icon="el-icon-search" placeholder="客户 / 电话 / 需求 / 线索号" aria-label="搜索线索" class="kw-input" @keyup.enter.native="search" @clear="search" />
        <el-select v-if="departmentOptions.length > 1" v-model="query.department_legacy_id" class="department-filter" popper-class="crm-select-popper" size="small" filterable clearable placeholder="全部部门" aria-label="部门" @change="search">
          <el-option v-for="item in departmentOptions" :key="item.id" :value="item.id" :label="item.pathLabel" class="crm-department-option">
            <span class="crm-department-row" :class="{ 'is-root': item.depth === 0 }" :style="{ paddingLeft: item.depth * 18 + 'px' }">
              <span v-if="item.depth" class="crm-department-branch" aria-hidden="true">{{ item.branchPrefix }}</span>
              <i v-else class="el-icon-office-building" aria-hidden="true" />
              <span class="crm-department-name">{{ item.name }}</span>
              <small v-if="item.hasChildren" class="crm-department-level">{{ item.parent_id ? '上级' : '总公司' }}</small>
            </span>
          </el-option>
        </el-select>
        <el-select v-if="showPoolFilter" v-model="query.customer_pool" class="pool-filter" popper-class="crm-select-popper" size="small" filterable clearable placeholder="全部客户池" aria-label="客户池" @change="search">
          <el-option v-for="item in pools" :key="item" :value="item" :label="item" />
        </el-select>
        <el-select v-model="query.source_channel" class="source-filter" popper-class="crm-select-popper" size="small" filterable clearable placeholder="全部渠道" aria-label="来源渠道" @change="search">
          <el-option v-for="item in metadata.source_channels || []" :key="item" :value="item" :label="item" />
        </el-select>
        <div v-if="query.tab === 'mine'" class="due-quick-group" role="group" aria-label="跟进排期">
          <button v-for="item in dueOptions" :key="item.value || 'all'" type="button" class="due-pill" :class="{ active: query.due === item.value, 'is-overdue': item.value === 'overdue' }" :aria-pressed="query.due === item.value" @click="selectDue(item.value)">{{ item.label }}</button>
        </div>
        <div class="filter-btns">
          <el-button size="small" :aria-expanded="moreFiltersExpanded" @click="moreFiltersExpanded = !moreFiltersExpanded">更多筛选<span v-if="moreFilterCount" class="filter-count">{{ moreFilterCount }}</span>
            <i :class="moreFiltersExpanded ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" />
          </el-button>
          <el-button size="small" type="success" @click="search">查询</el-button>
          <el-button size="small" @click="reset">重置</el-button>
        </div>
      </div>
      <div v-if="moreFiltersExpanded" class="more-filters">
        <label v-if="showStatusFilter" class="filter-item">
          <span>线索状态</span>
          <el-select v-model="query.status" popper-class="crm-select-popper" size="small" clearable placeholder="全部状态" @change="search">
            <el-option v-for="(label, value) in metadata.statuses || {}" :key="value" :value="value" :label="label" />
          </el-select>
        </label>
        <label v-if="query.tab !== 'public_pool'" class="filter-item">
          <span>录入方式</span>
          <el-select v-model="query.entry_method" popper-class="crm-select-popper" size="small" clearable placeholder="全部方式" @change="search">
            <el-option v-for="(label, value) in metadata.entry_methods || { self: '销售自录', operations: '运营代录' }" :key="value" :value="value" :label="label" />
          </el-select>
        </label>
        <label class="filter-item">
          <span>客户标签</span>
          <el-select v-model="query.customer_tag" popper-class="crm-select-popper" size="small" filterable clearable placeholder="全部标签" @change="search">
            <el-option v-for="item in metadata.customer_tags || []" :key="item" :value="item" :label="item" />
          </el-select>
        </label>
        <label class="filter-item">
          <span>我的标签</span>
          <el-select v-model="query.custom_tag" popper-class="crm-select-popper" size="small" filterable clearable placeholder="全部标签" @change="search">
            <el-option v-for="item in metadata.custom_tags || []" :key="item" :value="item" :label="item" />
          </el-select>
        </label>
        <label v-if="isPublicPool" class="filter-item">
          <span>回收原因</span>
          <el-select v-model="query.recycle_reason" popper-class="crm-select-popper" size="small" filterable allow-create default-first-option clearable placeholder="选择或输入原因" @change="search">
            <el-option v-for="item in recycleReasonOptions" :key="item" :value="item" :label="item" />
          </el-select>
        </label>
      </div>
    </section>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <nav v-if="viewMode === 'card' && showPoolFilter" class="pool-strip" aria-label="按客户池筛选">
      <button type="button" class="pool-chip" :class="{ active: !query.customer_pool }" :aria-pressed="!query.customer_pool" @click="selectPool('')">全部客户池</button>
      <button v-for="pool in pools" :key="pool" type="button" class="pool-chip" :class="{ active: query.customer_pool === pool }" :aria-pressed="query.customer_pool === pool" @click="selectPool(pool)">{{ pool }}</button>
    </nav>
    <section class="crm-card table-card" :class="{ 'is-card-view': viewMode === 'card' }">
      <el-table v-if="viewMode === 'table'" :key="viewTableKey" v-loading="loading" :span-method="viewGroupSpan" :data="rows" size="small" class="lead-table">
        <el-table-column v-if="viewConfiguration.group_by" prop="__view_group" :label="groupTitle" min-width="72">
          <template slot-scope="{row}">{{ groupValue(row) }}</template>
        </el-table-column>
        <template v-for="column in viewColumns">
          <el-table-column v-if="column.key === 'identity'" :key="column.key" label="客户与联系" min-width="113">
            <template slot-scope="{row}">
              <div class="cell-primary-line">
                <el-button v-if="hasField('customer_name')" type="text" class="lead-name-link" @click="$refs.detail.open(row.id)">{{ row.customer_name || '未命名客户' }}</el-button>
                <span v-if="hasField('customer_kind')" class="kind-pill">{{ row.customer_kind === 'enterprise' ? '企业' : '个人' }}</span>
                <span v-if="hasField('customer_name') && row.is_new_inquiry" class="new-badge">新咨询</span>
              </div>
              <div v-if="hasField('contact_name') || hasField('mobile') || hasField('region')" class="cell-sub-line contact-line">
                <span v-if="hasField('contact_name')" class="text-strong">{{ row.contact_name || row.customer_name || '—' }}<span v-if="row.contact_role" class="role-text">（{{ row.contact_role }}）</span>
                </span>
                <template v-if="hasField('mobile')">
                  <button v-if="row.mobile || row.contact_value2" type="button" class="copy-link" :title="'复制电话：' + (row.mobile || row.contact_value2)" @click.stop="copyText(row.mobile || row.contact_value2, '电话', $event.currentTarget)">{{ row.mobile || row.contact_value2 }}<i class="el-icon-document-copy" />
                  </button>
                  <button v-if="row.mobile && row.contact_value2 && row.mobile !== row.contact_value2" type="button" class="copy-link" :title="'复制电话：' + row.contact_value2" @click.stop="copyText(row.contact_value2, '电话', $event.currentTarget)">{{ row.contact_value2 }}<i class="el-icon-document-copy" />
                  </button>
                  <button v-if="row.wechat" type="button" class="copy-link" :title="'复制微信：' + row.wechat" @click.stop="copyText(row.wechat, '微信', $event.currentTarget)">微信：{{ row.wechat }}<i class="el-icon-document-copy" />
                  </button>
                  <span v-if="!row.mobile && !row.contact_value2 && !row.wechat">未填联系方式</span>
                </template>
                <span v-if="hasField('region') && regionText(row)" class="muted-addr">
                  <i class="el-icon-location-outline" />{{ regionText(row) }}</span>
              </div>
              <div v-if="hasField('lead_no')" class="cell-sub-line">
                <button type="button" class="copy-link mono-no" :title="'复制线索编号：' + row.lead_no" @click.stop="copyText(row.lead_no, '线索编号', $event.currentTarget)">{{ row.lead_no }}<i class="el-icon-document-copy" />
                </button>
                <template v-if="row.customer && row.customer.customer_code">
                  <el-button v-if="row.customer.visible !== false && (!$can || $can('sales.customer'))" type="text" size="mini" class="cust-code-link" @click.stop="openCustomer(row.customer_id)">{{ row.customer.customer_code }}</el-button>
                  <span v-else class="crm-muted">{{ row.customer.customer_code }}</span>
                </template>
              </div>
            </template>
          </el-table-column>
          <el-table-column v-if="column.key === 'demand'" :key="column.key" label="需求摘要 / 业务" min-width="96">
            <template slot-scope="{row}">
              <div v-if="hasField('demand_summary')" class="demand-text" :title="row.demand_summary || row.content || '暂未填写需求描述'">{{ row.demand_summary || row.content || '暂未填写需求描述' }}</div>
              <div class="cell-tags-line">
                <span v-if="hasField('expected_amount') && row.expected_amount !== null && row.expected_amount !== undefined" class="amount-pill">{{ formatMoney(row.expected_amount, row.currency) }}</span>
                <span v-if="hasField('trade_type') && row.trade_type" class="meta-chip">{{ row.trade_type }}</span>
                <span v-if="hasField('trade_type') && row.lead_type" class="meta-chip">{{ row.lead_type }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column v-if="column.key === 'state'" :key="column.key" :label="isPublicPool ? '回收时间 / 原因' : '推进状态'" min-width="100">
            <template slot-scope="{row}">
              <template v-if="isPublicPool">
                <div v-if="hasField('recycle_reason')" class="cell-primary-line">
                  <span class="pool-badge is-amber">{{ row.recycle_reason || '人工回收' }}</span>
                </div>
                <div v-if="hasField('recycled_at')" class="cell-sub-line">{{ date(row.recycled_at) }}</div>
              </template>
              <template v-else>
                <div v-if="hasField('status')" class="status-line" :class="'is-' + statusType(row.status)">
                  <i class="status-dot" />{{ row.status_label || (metadata.statuses || {})[row.status] || row.status }}</div>
                <crm-progress-controls v-if="hasField('customer_pool') || hasField('nine_step_stage')" class="table-progress" scope="lead" :subject="row" :metadata="metadata" :show-pool="hasField('customer_pool')" :show-stage="hasField('nine_step_stage')" @changed="load" @refresh="load" />
                <div v-if="hasField('status') && row.status === 'invalid' && row.invalid_reason" class="cell-sub-line crm-overdue">原因：{{ row.invalid_reason }}</div>
              </template>
            </template>
          </el-table-column>
          <el-table-column v-if="column.key === 'followup'" :key="column.key" :label="isPublicPool ? '原负责人 / 回收人' : '最近跟进与下次计划'" min-width="114">
            <template slot-scope="{row}">
              <template v-if="isPublicPool">
                <div v-if="hasField('previous_owner_name')" class="cell-sub-line">原负责：<span class="text-strong">{{ row.previous_owner_name || '—' }}</span>
                </div>
                <div v-if="hasField('recycled_by_name')" class="cell-sub-line">回收人：{{ row.recycled_by_name || '—' }}</div>
              </template>
              <div v-else class="followup-box">
                <div v-if="hasField('last_contact_at') || hasField('latest_followup_summary')" class="latest-line">
                  <span v-if="hasField('last_contact_at')" class="latest-time">{{ date(row.latest_followup_at || row.last_contact_at) }}</span>
                  <template v-if="hasField('latest_followup_summary')">
                    <el-tooltip v-if="row.latest_followup_summary" :content="row.latest_followup_content || row.latest_followup_summary" placement="top">
                      <span class="latest-summary">{{ row.latest_followup_summary }}</span>
                    </el-tooltip>
                    <span v-else class="crm-muted">暂无跟进内容</span>
                  </template>
                </div>
                <div v-if="hasField('next_contact_at') || hasField('next_plan')" class="next-plan" :class="{ 'is-overdue': hasField('next_contact_at') && isOverdue(row), 'is-today': hasField('next_contact_at') && isDueToday(row) }">
                  <div v-if="hasField('next_contact_at')" class="cell-primary-line">
                    <span class="schedule-lbl">下次</span>
                    <span>{{ date(row.next_contact_at) }}</span>
                    <span v-if="isOverdue(row)" class="overdue-pill">已逾期</span>
                    <span v-else-if="isDueToday(row)" class="today-pill">今日</span>
                  </div>
                  <div v-if="hasField('next_plan') && row.next_plan" class="plan-summary" :title="row.next_plan">{{ row.next_plan }}</div>
                </div>
              </div>
            </template>
          </el-table-column>
          <el-table-column v-if="column.key === 'owner'" :key="column.key" :label="isPublicPool ? '所属部门 / 来源' : '负责人 / 来源'" min-width="78">
            <template slot-scope="{row}">
              <div v-if="(!isPublicPool && hasField('owner_name')) || hasField('department_name')" class="cell-primary-line">
                <template v-if="!isPublicPool && hasField('owner_name')">
                  <span class="text-strong">{{ row.pending_user_name || row.owner_name || '待分配' }}</span>
                  <span v-if="row.pending_user_name" class="pending-pill">待接收</span>
                </template>
                <span v-if="hasField('department_name')" class="owner-department">{{ row.department_name || '未指定部门' }}</span>
                <span v-if="!isPublicPool && hasField('owner_name') && row.assigned_by_name && (row.pending_user_name || row.owner_name)" class="crm-muted">{{ row.assigned_by_name }}分配</span>
              </div>
              <div v-if="hasField('source_channel') || hasField('entry_method') || hasField('platform_name')" class="cell-sub-line source-line">
                <span v-if="hasField('source_channel')">{{ row.source_channel || '—' }}</span>
                <span v-if="hasField('entry_method')" class="entry-pill">{{ (metadata.entry_methods || {})[row.entry_method] || (row.entry_method === 'self' ? '销售自录' : '运营代录') }}</span>
                <template v-if="hasField('platform_name') && (row.platform_name || row.platform_buyer_id)">
                  <span>{{ row.platform_name || '线上店铺' }}</span>
                  <span v-if="row.platform_buyer_id">ID: {{ row.platform_buyer_id }}</span>
                </template>
                <template v-if="hasField('entry_method')">
                  <span class="muted-addr">{{ row.created_by_name || '—' }}</span>
                  <span v-if="row.created_at" class="muted-addr">{{ shortDate(row.created_at) }}</span>
                </template>
              </div>
            </template>
          </el-table-column>
        </template>
        <el-table-column label="操作" min-width="132">
          <template slot-scope="{row}">
            <div class="row-ops">
              <el-button v-for="action in inlineActions(row)" :key="action.key" :loading="quickActionId === row.id && ['accept', 'claim'].includes(action.key)" :disabled="quickActionId === row.id" type="text" size="mini" :class="action.cls" @click="handleAction(row, action.key)">{{ action.label }}</el-button>
              <el-dropdown v-if="overflowActions(row).length" trigger="click" :disabled="quickActionId === row.id" @command="handleAction(row, $event)">
                <el-button type="text" size="mini" :disabled="quickActionId === row.id">更多<i class="el-icon-arrow-down el-icon--right" />
                </el-button>
                <el-dropdown-menu slot="dropdown" class="crm-select-popper lead-action-menu">
                  <el-dropdown-item v-for="action in overflowActions(row)" :key="action.key" :command="action.key" :class="action.cls">
                    <i v-if="action.icon" :class="action.icon" /> {{ action.label }}</el-dropdown-item>
                </el-dropdown-menu>
              </el-dropdown>
            </div>
          </template>
        </el-table-column>
        <template slot="empty">
          <div class="lead-empty">
            <i class="el-icon-attract" />
            <b>{{ emptyTitle }}</b>
            <p class="crm-muted">{{ emptySub }}</p>
            <div class="empty-actions">
              <el-button v-if="hasActiveFilters" size="mini" icon="el-icon-refresh" @click="reset">清空筛选条件</el-button>
              <el-button v-if="abilities.create && ['mine', 'all', 'draft'].includes(query.tab)" size="mini" type="success" icon="el-icon-plus" @click="$refs.form.open()">新增线索</el-button>
            </div>
          </div>
        </template>
      </el-table>
      <div v-else v-loading="loading" class="lead-card-area">
        <div v-if="rows.length" class="lead-card-grid">
          <template v-for="(row, index) in rows">
            <div v-if="viewConfiguration.group_by && (index === 0 || groupValue(rows[index - 1]) !== groupValue(row))" :key="'group-' + row.id" class="card-group-title">{{ groupTitle }}：{{ groupValue(row) }}</div>
            <article :key="row.id" class="lead-work-card">
              <div class="lead-card-top">
                <div class="lead-card-main">
                  <div class="cell-primary-line">
                    <el-button v-if="hasField('customer_name')" type="text" class="lead-name-link" @click="$refs.detail.open(row.id)">{{ row.customer_name || '未命名客户' }}</el-button>
                    <span v-if="hasField('customer_kind')" class="kind-pill">{{ row.customer_kind === 'enterprise' ? '企业' : '个人' }}</span>
                    <span v-if="hasField('customer_name') && row.is_new_inquiry" class="new-badge">新咨询</span>
                    <span v-if="hasField('status')" class="status-line" :class="'is-' + statusType(row.status)">
                      <i class="status-dot" />{{ row.status_label || (metadata.statuses || {})[row.status] || row.status }}</span>
                    <span v-if="!isPublicPool && hasField('next_contact_at') && isOverdue(row)" class="overdue-pill">已逾期</span>
                    <span v-else-if="!isPublicPool && hasField('next_contact_at') && isDueToday(row)" class="today-pill">今日待跟</span>
                  </div>
                  <div v-if="hasField('contact_name') || hasField('mobile') || hasField('region')" class="cell-sub-line contact-line">
                    <span v-if="hasField('contact_name')" class="text-strong">{{ row.contact_name || row.customer_name || '—' }}<span v-if="row.contact_role" class="role-text">（{{ row.contact_role }}）</span>
                    </span>
                    <template v-if="hasField('mobile')">
                      <button v-if="row.mobile || row.contact_value2" type="button" class="copy-link" :title="'复制电话：' + (row.mobile || row.contact_value2)" @click.stop="copyText(row.mobile || row.contact_value2, '电话', $event.currentTarget)">{{ row.mobile || row.contact_value2 }}<i class="el-icon-document-copy" />
                      </button>
                      <button v-if="row.mobile && row.contact_value2 && row.mobile !== row.contact_value2" type="button" class="copy-link" :title="'复制电话：' + row.contact_value2" @click.stop="copyText(row.contact_value2, '电话', $event.currentTarget)">{{ row.contact_value2 }}<i class="el-icon-document-copy" />
                      </button>
                      <button v-if="row.wechat" type="button" class="copy-link" :title="'复制微信：' + row.wechat" @click.stop="copyText(row.wechat, '微信', $event.currentTarget)">微信：{{ row.wechat }}<i class="el-icon-document-copy" />
                      </button>
                      <span v-if="!row.mobile && !row.contact_value2 && !row.wechat">未填联系方式</span>
                    </template>
                    <span v-if="hasField('region') && regionText(row)" class="muted-addr">
                      <i class="el-icon-location-outline" />{{ regionText(row) }}</span>
                  </div>
                  <div v-if="hasField('lead_no')" class="cell-sub-line">
                    <button type="button" class="copy-link mono-no" :title="'复制线索编号：' + row.lead_no" @click.stop="copyText(row.lead_no, '线索编号', $event.currentTarget)">{{ row.lead_no }}<i class="el-icon-document-copy" />
                    </button>
                    <template v-if="row.customer && row.customer.customer_code">
                      <el-button v-if="row.customer.visible !== false && (!$can || $can('sales.customer'))" type="text" size="mini" class="cust-code-link" @click.stop="openCustomer(row.customer_id)">{{ row.customer.customer_code }}</el-button>
                      <span v-else class="crm-muted">{{ row.customer.customer_code }}</span>
                    </template>
                  </div>
                </div>
                <div class="lead-card-meta">
                  <span v-if="hasField('expected_amount') && row.expected_amount !== null && row.expected_amount !== undefined" class="amount-pill">{{ formatMoney(row.expected_amount, row.currency) }}</span>
                  <div v-if="(!isPublicPool && hasField('owner_name')) || hasField('department_name')" class="cell-sub-line">
                    <template v-if="!isPublicPool && hasField('owner_name')">
                      <span class="text-strong">{{ row.pending_user_name || row.owner_name || '待分配' }}</span>
                      <span v-if="row.pending_user_name" class="pending-pill">待接收</span>
                    </template>
                    <span v-if="hasField('department_name')">{{ row.department_name || '未指定部门' }}</span>
                    <span v-if="!isPublicPool && hasField('owner_name') && row.assigned_by_name && (row.pending_user_name || row.owner_name)" class="crm-muted">{{ row.assigned_by_name }}分配</span>
                  </div>
                  <div v-if="hasField('source_channel') || hasField('entry_method') || hasField('platform_name')" class="cell-sub-line source-line">
                    <span v-if="hasField('source_channel')">{{ row.source_channel || '—' }}</span>
                    <span v-if="hasField('entry_method')">{{ (metadata.entry_methods || {})[row.entry_method] || (row.entry_method === 'self' ? '销售自录' : '运营代录') }}</span>
                    <template v-if="hasField('platform_name') && (row.platform_name || row.platform_buyer_id)">
                      <span>{{ row.platform_name || '线上店铺' }}</span>
                      <span v-if="row.platform_buyer_id">ID: {{ row.platform_buyer_id }}</span>
                    </template>
                    <template v-if="hasField('entry_method')">
                      <span class="muted-addr">{{ row.created_by_name || '—' }}</span>
                      <span v-if="row.created_at" class="muted-addr">{{ shortDate(row.created_at) }}</span>
                    </template>
                  </div>
                </div>
              </div>
              <div v-if="cardHasBody(row)" class="lead-card-body">
                <div v-if="hasField('demand_summary')" class="card-demand" :title="row.demand_summary || row.content || '暂未填写需求描述'">
                  <b>需求：</b>{{ row.demand_summary || row.content || '暂未填写需求描述' }}</div>
                <div v-if="hasField('trade_type') && (row.trade_type || row.lead_type)" class="cell-tags-line">
                  <span v-if="row.trade_type" class="meta-chip">{{ row.trade_type }}</span>
                  <span v-if="row.lead_type" class="meta-chip">{{ row.lead_type }}</span>
                </div>
                <template v-if="isPublicPool">
                  <div v-if="hasField('recycle_reason') || hasField('recycled_at')" class="cell-sub-line">
                    <span v-if="hasField('recycle_reason')" class="pool-badge is-amber">{{ row.recycle_reason || '人工回收' }}</span>
                    <span v-if="hasField('recycled_at')">回收于 {{ date(row.recycled_at) }}</span>
                  </div>
                  <div v-if="hasField('previous_owner_name')" class="cell-sub-line">原负责：{{ row.previous_owner_name || '—' }}</div>
                  <div v-if="hasField('recycled_by_name')" class="cell-sub-line">回收人：{{ row.recycled_by_name || '—' }}</div>
                </template>
                <template v-else>
                  <div v-if="hasField('last_contact_at')" class="cell-sub-line">
                    <b>最近跟进</b>{{ date(row.latest_followup_at || row.last_contact_at) }}</div>
                  <template v-if="hasField('latest_followup_summary')">
                    <el-tooltip v-if="row.latest_followup_summary" :content="row.latest_followup_content || row.latest_followup_summary" placement="top">
                      <div class="latest-summary">{{ row.latest_followup_summary }}</div>
                    </el-tooltip>
                    <span v-else class="crm-muted">暂无跟进内容</span>
                  </template>
                  <div v-if="hasField('next_contact_at') || hasField('next_plan')" class="next-plan" :class="{ 'is-overdue': hasField('next_contact_at') && isOverdue(row), 'is-today': hasField('next_contact_at') && isDueToday(row) }">
                    <div v-if="hasField('next_contact_at')" class="cell-primary-line">
                      <span>下次计划</span>{{ date(row.next_contact_at) }}<span v-if="isOverdue(row)" class="overdue-pill">已逾期</span>
                      <span v-else-if="isDueToday(row)" class="today-pill">今日</span>
                    </div>
                    <div v-if="hasField('next_plan') && row.next_plan" class="plan-summary" :title="row.next_plan">{{ row.next_plan }}</div>
                  </div>
                  <div v-if="hasField('status') && row.status === 'invalid' && row.invalid_reason" class="cell-sub-line crm-overdue">无效原因：{{ row.invalid_reason }}</div>
                </template>
              </div>
              <div class="lead-card-foot">
                <crm-progress-controls v-if="!isPublicPool && (hasField('customer_pool') || hasField('nine_step_stage'))" scope="lead" :subject="row" :metadata="metadata" :show-pool="hasField('customer_pool')" :show-stage="hasField('nine_step_stage')" @changed="load" @refresh="load" />
                <div class="card-ops">
                  <el-button
                    v-for="action in inlineActions(row, true)"
                    :key="action.key"
                    size="mini"
                    :type="action.key === cardPrimaryKey(row) ? 'success' : 'text'"
                    :class="action.cls"
                    :loading="quickActionId === row.id && ['accept', 'claim'].includes(action.key)"
                    :disabled="quickActionId === row.id"
                    @click="handleAction(row, action.key)"
                  >{{ action.key === 'follow' ? '写跟进' : action.label }}</el-button>
                  <el-dropdown v-if="overflowActions(row).length" trigger="click" :disabled="quickActionId === row.id" @command="handleAction(row, $event)">
                    <el-button type="text" size="mini" :disabled="quickActionId === row.id">更多<i class="el-icon-arrow-down el-icon--right" />
                    </el-button>
                    <el-dropdown-menu slot="dropdown" class="crm-select-popper lead-action-menu">
                      <el-dropdown-item v-for="action in overflowActions(row)" :key="action.key" :command="action.key" :class="action.cls">
                        <i v-if="action.icon" :class="action.icon" /> {{ action.label }}</el-dropdown-item>
                    </el-dropdown-menu>
                  </el-dropdown>
                </div>
              </div>
            </article>
          </template>
        </div>
        <div v-else class="lead-empty">
          <i class="el-icon-attract" />
          <b>{{ emptyTitle }}</b>
          <p class="crm-muted">{{ emptySub }}</p>
          <div class="empty-actions">
            <el-button v-if="hasActiveFilters" size="mini" icon="el-icon-refresh" @click="reset">清空筛选条件</el-button>
            <el-button v-if="abilities.create && ['mine', 'all', 'draft'].includes(query.tab)" size="mini" type="success" icon="el-icon-plus" @click="$refs.form.open()">新增线索</el-button>
          </div>
        </div>
      </div>
      <footer class="crm-pager table-footer">
        <div class="pager-summary">
          <span>当前页签：<b>{{ currentTabLabel }}</b>
          </span>
          <span class="sep">·</span>
          <span>共 <b>{{ total }}</b> 条线索</span>
          <span v-if="query.due" class="due-active-hint">（已筛选：{{ (dueOptions.find(d => d.value === query.due) || {}).label }}）</span>
        </div>
        <el-pagination background layout="total, sizes, prev, pager, next, jumper" :total="total" :current-page.sync="query.page" :page-size.sync="query.per_page" :page-sizes="[10, 20, 50, 100]" @size-change="search" @current-change="load" />
      </footer>
    </section>
    <crm-lead-form-dialog ref="form" @saved="load" />
    <entity-detail-dialog-host entity="lead" ref="detail" @changed="load" />
    <crm-lead-action-dialog ref="action" @busy="quickActionId = $event" @changed="load" />
    <crm-followup-dialog ref="follow" @saved="load" />
    <crm-identity-review-dialog ref="review" @saved="load" />
    <crm-opportunity-form-dialog ref="opportunityForm" @saved="opportunitySaved" />
    <entity-detail-dialog-host entity="opportunity" ref="opportunityDetail" @changed="load" />
    <entity-detail-dialog-host entity="customer" ref="customer" @changed="load" />
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import CrmProgressControls from '@/components/crm/CrmProgressControls.vue'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { getCrmLeadMetadata, listCrmLeads, crmError, crmDate } from '@/api/erp/crm'
import { poolNames, stageLabel } from '@/utils/crmProgress'
import { crmDepartmentTree } from '@/utils/crmDepartmentTree'
import cachedPageRoute from '@/utils/cachedPageRoute'
import { onSystemNotification } from '@/utils/notificationBus'
import { copyPlainText } from '@/utils/clipboard'
import CrmLeadFormDialog from '@/components/crm/CrmLeadFormDialog.vue'

import CrmLeadActionDialog from '@/components/crm/CrmLeadActionDialog.vue'
import CrmFollowupDialog from '@/components/crm/CrmFollowupDialog.vue'
import CrmIdentityReviewDialog from '@/components/crm/CrmIdentityReviewDialog.vue'
import CrmOpportunityFormDialog from '@/components/crm/CrmOpportunityFormDialog.vue'

import CrmListViewControls from '@/components/crm/CrmListViewControls.vue'
import { leadColumnGroups, orderedColumnGroups, listViewQuery, listViewGroupSpan } from '@/components/crm/listViewColumns'
import '@/styles/crm.css'

const PUBLIC_ONLY_FIELDS = ['recycle_reason', 'recycled_at', 'previous_owner_name', 'recycled_by_name']
const STANDARD_ONLY_FIELDS = ['owner_name', 'status', 'customer_pool', 'nine_step_stage', 'last_contact_at', 'latest_followup_summary', 'next_contact_at', 'next_plan']
const VIEW_ACTION = { key: 'view', label: '查看', icon: 'el-icon-view', cls: '' }
const OVERFLOW_ACTION_KEYS = new Set(['recycle', 'invalidate', 'return'])
const MINOR_TAB_KEYS = ['delegated', 'collaborating', 'draft']
const readViewMode = () => {
  try { return localStorage.getItem('erp_crm_lead_view_mode') === 'card' ? 'card' : 'table' }
  catch { return 'table' }
}

const blankQuery = (perPage = 10, tab = 'mine') => ({
  tab,
  keyword: '',
  department_legacy_id: null,
  source_channel: '',
  entry_method: '',
  recycle_reason: '',
  status: '',
  customer_pool: '',
  customer_id: '',
  customer_tag: '',
  custom_tag: '',
  due: '',
  page: 1,
  per_page: perPage
})

const ACTION_META = [
  { key: 'opportunity', label: '查看商机', icon: 'el-icon-connection', cls: '' },
  { key: 'convert', label: '转商机', icon: 'el-icon-aim', cls: '' },
  { key: 'follow', label: '跟进', icon: 'el-icon-chat-line-round', cls: '' },
  { key: 'accept', label: '接收', icon: 'el-icon-check', cls: '' },
  { key: 'assign', label: '分配', icon: 'el-icon-s-promotion', cls: '' },
  { key: 'claim', label: '领取', icon: 'el-icon-thumb', cls: '' },
  { key: 'review', label: '核实', icon: 'el-icon-coordinate', cls: 'crm-warn-link' },
  { key: 'edit', label: '编辑', icon: 'el-icon-edit', cls: '' },
  { key: 'transfer', label: '转交', icon: 'el-icon-sort', cls: '' },
  { key: 'return', label: '退回', icon: 'el-icon-refresh-left', cls: 'crm-danger-link' },
  { key: 'recycle', label: '回收', icon: 'el-icon-box', cls: 'crm-danger-link' },
  { key: 'invalidate', label: '无效', icon: 'el-icon-close', cls: 'crm-danger-link' }
]

export default {
  mixins: [cachedPageRoute, createTabRefreshMixin(function () {
    if (!this.metadataReady || this.loading) return
    // 首次加载元数据时若切到别页，回到相同 URL 也要消费尚未处理的通知。
    if (this.pageRoute.query.lead_id) return this.loadFromRoute(true)
    this.load({ preserveView: true })
  })],
  name: 'CrmLeadList',
  components: { EntityDetailDialogHost, CrmProgressControls, CrmListViewControls, CrmLeadFormDialog, CrmLeadActionDialog, CrmFollowupDialog, CrmIdentityReviewDialog, CrmOpportunityFormDialog },
  data: () => ({
    columnGroups: leadColumnGroups,
    viewConfiguration: { columns: leadColumnGroups.flatMap(group => group.fields), filters: {}, sort: { field: '', direction: 'desc' }, group_by: '' },
    viewMode: readViewMode(),
    moreFiltersExpanded: false,
    metadata: {}, quickActionId: null,
    rows: [],
    total: 0,
    counts: {},
    tabStats: {},
    query: blankQuery(),
    loading: true,
    loadedOnce: false,
    sequence: 0,
    error: '',
    metadataReady: false,
    recycleReasonOptions: ['超期未跟进', '暂缓采购', '原负责人停用', '客户无需求', '其他'],
    dueOptions: [
      { value: '', label: '全部' },
      { value: 'today', label: '今日待联', icon: 'el-icon-time' },
      { value: 'overdue', label: '逾期未联', icon: 'el-icon-warning-outline' },
      { value: 'pending', label: '已排期', icon: 'el-icon-date' }
    ]
  }),
  computed: {
    pools() { return poolNames(this.metadata, 'lead', this.query.customer_pool) },
    departmentOptions() { return crmDepartmentTree(this.metadata.departments || []) },
    isPublicPool() { return this.query.tab === 'public_pool' },
    viewColumns() {
      const hiddenFields = this.isPublicPool ? STANDARD_ONLY_FIELDS : PUBLIC_ONLY_FIELDS
      return orderedColumnGroups(this.viewConfiguration.columns, this.columnGroups)
        .filter(column => column.fields.some(field => this.hasField(field) && !hiddenFields.includes(field)))
    },
    moreFilterCount() {
      const keys = ['customer_tag', 'custom_tag']
      if (this.showStatusFilter) keys.push('status')
      keys.push(this.isPublicPool ? 'recycle_reason' : 'entry_method')
      return keys.filter(key => !!this.query[key]).length
    },
    viewTableKey() { return this.viewConfiguration.columns.join(',') + ':' + this.viewConfiguration.group_by + ':' + (this.query.tab === 'public_pool' ? 'pool' : 'std') },
    groupTitle() { const field = ((this.$refs.views && this.$refs.views.metadata.group_fields) || []).find(field => field.key === this.viewConfiguration.group_by); return field ? field.label : '分组' },
    viewFilterOptions() { return { tab: Object.fromEntries(this.visibleTabs.map(item => [item.value,item.label])), status: this.metadata.statuses || {}, department_legacy_id: Object.fromEntries(this.departmentOptions.map(item => [item.id,item.pathLabel])), entry_method: this.metadata.entry_methods || {}, due: Object.fromEntries(this.dueOptions.map(item => [item.value,item.label])) } },
    currentUser() { return this.metadata.current_user || {} },
    abilities() { return this.metadata.abilities || {} },
    visibleTabs() {
      return [
        { value: 'mine', label: '我负责的', icon: 'el-icon-user-solid', desc: '本人跟进中的线索', tone: 'is-green' },
        { value: 'pending_acceptance', label: '待接收', icon: 'el-icon-bell', desc: '本人及代班待接收线索', tone: 'is-amber' },
        ...(this.abilities.assign || this.abilities.review
          ? [
            { value: 'pending_assignment', label: '待分配', icon: 'el-icon-s-promotion', desc: '等待指派负责销售', tone: 'is-amber' }
          ]
          : []),
        { value: 'pending_review', label: '待核实', icon: 'el-icon-warning-outline', desc: '身份冲突或疑似客户核实', tone: 'is-red' },
        { value: 'public_pool', label: '公海', icon: 'el-icon-receiving', desc: '释放或回收后可重新领取分配', tone: '' },
        { value: 'all', label: '授权范围', icon: 'el-icon-Menu', desc: '授权范围内全部可见线索', tone: '' },
        { value: 'delegated', label: '我代办的', icon: 'el-icon-time', desc: '请假期间代办的线索', tone: '' },
        { value: 'collaborating', label: '我协作的', icon: 'el-icon-connection', desc: '跨部门协作客户线索', tone: '' },
        { value: 'draft', label: '草稿', icon: 'el-icon-edit-outline', desc: '本人暂存待提交草稿', tone: '' }
      ]
    },
    coreTabs() {
      return this.visibleTabs.filter(tab => !MINOR_TAB_KEYS.includes(tab.value)).map(this.tabCard)
    },
    minorTabs() {
      return this.visibleTabs.filter(tab => MINOR_TAB_KEYS.includes(tab.value)).map(tab => {
        const reminder = this.tabStat(tab.value, tab.value === 'draft' ? 'returned' : 'overdue')
        return { ...tab, count: this.tabCount(tab.value), hint: reminder > 0 ? `${tab.value === 'draft' ? '退回' : '逾期'}${reminder}` : '' }
      })
    },
    currentTabLabel() {
      const found = this.visibleTabs.find(item => item.value === this.query.tab)
      return found ? found.label : '线索列表'
    },
    showStatusFilter() {
      return ['mine', 'collaborating', 'delegated', 'all'].includes(this.query.tab)
    },
    showPoolFilter() {
      return !['public_pool', 'draft', 'pending_review'].includes(this.query.tab)
    },
    hasActiveFilters() {
      return !!(
        this.query.keyword ||
        this.query.department_legacy_id ||
        this.query.source_channel ||
        this.query.entry_method ||
        this.query.recycle_reason ||
        this.query.status ||
        this.query.customer_pool ||
        this.query.customer_id ||
        this.query.customer_tag ||
        this.query.custom_tag ||
        this.query.due
      )
    },
    emptyTitle() {
      const map = {
        mine: '暂无你负责的线索',
        collaborating: '暂无你参与协作的客户线索',
        delegated: '当前没有需要你代办的线索',
        all: '授权范围内暂无线索记录',
        pending_assignment: '当前没有待分配的线索',
        pending_acceptance: '当前没有待你接收的线索',
        pending_review: '当前没有待核实身份的线索',
        public_pool: '公海池中暂无可查看的线索',
        draft: '暂无保存的线索草稿'
      }
      return map[this.query.tab] || '暂无线索数据'
    },
    emptySub() {
      if (this.hasActiveFilters) return '当前筛选条件下未找到匹配记录，可尝试清空筛选条件后重新查询'
      if (this.query.tab === 'mine') return '可通过右上角“新增线索”录入咨询，或前往“公海”领取线索'
      if (this.query.tab === 'public_pool') return '释放或回收的线索将在此沉淀，供有领取权限的可见销售重新领取跟进'
      return '数据随线索录入、分配和跟进状态实时更新'
    }
  },
  async created() {
    this.stopNotifications = ['pushed', 'resolved'].map(event => onSystemNotification(event, this.onLeadNotification))
    this.readRouteQuery(true)
    try {
      await this.$nextTick()
      const [{ data }, configuration] = await Promise.all([
        getCrmLeadMetadata(),
        this.$refs.views ? this.$refs.views.initialize() : Promise.resolve(null)
      ])
      if (this._isDestroyed) return
      this.metadata = data.data || data
      this.metadataReady = true
      if (configuration) this.applyView(configuration, false)
      await this.loadFromRoute(true)
    } catch (error) {
      this.loading = false
      this.error = crmError(error, '线索中心加载失败')
    }
  },
  beforeDestroy() {
    this.sequence += 1
    this.stopNotifications.forEach(stop => stop())
  },
  watch: {
    'pageRoute.fullPath'() {
      if (!this.metadataReady || !this.isPageRouteActive) return
      this.loadFromRoute()
    }
  },
  methods: {
    viewGroupSpan: listViewGroupSpan,
    async loadFromRoute(initial = false) {
      const previous = this.query
      this.readRouteQuery(initial)
      const rawId = this.pageRoute.query.lead_id
      const leadId = typeof rawId === 'string' && /^[1-9]\d*$/.test(rawId) && Number.isSafeInteger(Number(rawId)) ? Number(rawId) : null
      // lead_id 是一次性打开指令，即使已在“待接收”也要处理。load 先同步筛选参数，清掉该指令。
      if (!initial && !leadId && Object.keys(this.query).every(key => String(previous[key] || '') === String(this.query[key] || ''))) return
      const current = await this.load()
      if (leadId && current && this.isPageRouteActive) this.$refs.detail?.open(leadId)
    },
    onLeadNotification(payload) {
      if (!this.isPageRouteActive) return
      if (payload?.category !== 'lead_assign' && !(Array.isArray(payload?.categories) && payload.categories.includes('lead_assign'))) return
      if (this.metadataReady && !this.loading) this.load({ preserveView: true })
    },
    tabCount(value) {
      if (!this.loadedOnce || this.error) return null
      const count = this.counts[value]
      return typeof count === 'number' && Number.isFinite(count) ? count : null
    },
    tabStat(value, key) {
      if (!this.loadedOnce || this.error) return null
      const stat = (this.tabStats[value] || {})[key]
      return typeof stat === 'number' && Number.isFinite(stat) ? stat : null
    },
    tabCard(tab) {
      const count = this.tabCount(tab.value)
      const stat = key => this.tabStat(tab.value, key)
      let badge = { text: '待更新', tone: 'gray' }
      let dot = ''
      let details = []
      if (tab.value === 'mine') {
        const overdue = stat('overdue')
        const today = stat('due_today')
        details = [{ label: '今日待跟', value: today }, { label: '本周新增', value: stat('week_new') }]
        if (overdue > 0) { badge = { text: `逾期 ${overdue}`, tone: 'red' }; dot = 'red' }
        else if (today > 0) { badge = { text: `今日 ${today}`, tone: 'amber' }; dot = 'amber' }
        else if (overdue === 0 && today === 0) badge = { text: '跟进正常', tone: 'green' }
      } else if (['pending_acceptance', 'pending_assignment', 'pending_review'].includes(tab.value)) {
        const hours = stat('max_wait_hours')
        if (hours !== null) badge = { text: `最久 ${hours}h`, tone: 'amber' }
        if (count > 0) dot = 'amber'
        details = tab.value === 'pending_assignment'
          ? [{ label: '其中新咨询', value: stat('new_inquiry') }, { label: '老客', value: stat('old_inquiry') }]
          : [{ label: tab.value === 'pending_acceptance' ? '今日新分' : '今日新增', value: stat('today_new') }]
      } else if (tab.value === 'public_pool') {
        const today = stat('today_in')
        if (today !== null) badge = { text: `今日 +${today}`, tone: 'green' }
        if (today > 0) dot = 'green'
        details = [{ label: '可领取', value: stat('claimable') }]
        if (typeof this.metadata.automatic_recycle_enabled === 'boolean') details.push({ label: this.metadata.automatic_recycle_enabled ? '自动回收模式' : '人工回收模式' })
      } else if (tab.value === 'all') {
        const rate = stat('conversion_rate')
        if (rate !== null) { badge = { text: `转化 ${rate}%`, tone: 'green' }; dot = count > 0 ? 'green' : '' }
        details = [{ label: '跟进中', value: stat('active') }, { label: '已转商机', value: stat('converted') }]
      }
      // 未获取数量时不能用“无积压”替代；只有真实的零数量才进入静默状态。
      if (count === null) { badge = { text: this.loading ? '加载中' : (this.error ? '加载失败' : '未获取'), tone: 'gray' }; dot = '' }
      else if (count === 0) { badge = { text: '无积压', tone: 'gray' }; dot = '' }
      return { ...tab, count, badge, dot, details }
    },
    hasField(key) { return this.viewConfiguration.columns.includes(key) },
    applyView(configuration, reload = true) {
      // 默认视图按合并后的五列排列；已保存视图继续按旧字段 key 的原顺序呈现。
      const columns = this.$refs.views && this.$refs.views.active ? configuration.columns
        : this.columnGroups.flatMap(group => group.fields.filter(field => configuration.columns.includes(field)))
      this.viewConfiguration = { ...configuration, columns }
      this.query = { ...blankQuery(this.query.per_page,this.abilities.assign && !this.currentUser.is_sales ? 'all' : 'mine'), ...configuration.filters, page: 1 }
      this.query.department_legacy_id = Number(this.query.department_legacy_id) || null
      if (!this.visibleTabs.some(item => item.value === this.query.tab)) this.query.tab = 'all'
      if (reload) this.load()
    },
    groupValue(row) { return this.viewConfiguration.group_by === 'nine_step_stage' ? stageLabel(this.metadata, 'lead', row, row.nine_step_stage, row.stage_label) : this.viewConfiguration.group_by === 'status' ? (row.status_label || (this.metadata.statuses || {})[row.status] || '—') : (row[this.viewConfiguration.group_by] || '未填写') },
    setViewMode(mode) {
      this.viewMode = mode
      try { localStorage.setItem('erp_crm_lead_view_mode', mode) }
      catch { /* 浏览器禁用本地存储时仍允许本次切换。 */ }
    },
    selectPool(pool) { this.query.customer_pool = pool; this.search() },
    cardHasBody(row) {
      const fields = this.isPublicPool ? PUBLIC_ONLY_FIELDS : ['last_contact_at', 'latest_followup_summary', 'next_contact_at', 'next_plan']
      return ['demand_summary', 'trade_type', ...fields].some(field => this.hasField(field))
        || (!this.isPublicPool && this.hasField('status') && row.status === 'invalid' && row.invalid_reason)
    },
    clearCustomerFilter() { this.query.customer_id = ''; this.search() },
    readRouteQuery(preserveCurrent = false) {
      const route = this.pageRoute.query
      const query = preserveCurrent ? { ...this.query } : blankQuery(10, this.abilities.assign && !this.currentUser.is_sales ? 'all' : 'mine')
      Object.keys(query).forEach(key => {
        if (typeof route[key] === 'string') query[key] = route[key]
      })
      query.page = Math.max(1, Number.parseInt(query.page, 10) || 1)
      query.per_page = [10, 20, 50, 100].includes(Number(query.per_page)) ? Number(query.per_page) : 10
      query.department_legacy_id = Number(query.department_legacy_id) || null
      if (!this.visibleTabs.some(item => item.value === query.tab)) query.tab = 'all'
      this.query = query
    },
    syncRouteQuery() {
      if (!this.isPageRouteActive || this._isDestroyed) return
      const query = {}
      Object.entries(this.query).forEach(([key, value]) => {
        if (value !== '' && value !== null && value !== undefined) query[key] = String(value)
      })
      const current = this.pageRoute.query
      if (Object.keys(query).length === Object.keys(current).length && Object.keys(query).every(key => current[key] === query[key])) return
      this.$router.replace({ path: '/sales/leads', query }).catch(() => {})
    },
    date: crmDate,
    shortDate(val) {
      const formatted = crmDate(val)
      return formatted && formatted !== '—' ? formatted.slice(0, 10) : '—'
    },
    regionText(row) {
      return [row.province, row.city, row.district].filter(Boolean).join(' / ')
    },
    formatMoney(value, currency) {
      if (value === null || value === undefined || value === '') return ''
      return `${currency || this.metadata.base_currency || '—'} ${displayMoney(value)}`
    },
    isOverdue(row) {
      if (!row.next_contact_at || row.status !== 'active') return false
      return new Date(row.next_contact_at).getTime() < Date.now()
    },
    isDueToday(row) {
      if (!row.next_contact_at || row.status !== 'active' || this.isOverdue(row)) return false
      const d = new Date(row.next_contact_at)
      const now = new Date()
      return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate()
    },
    statusType(status) {
      if (['draft', 'pending_assignment', 'pending_acceptance'].includes(status)) return 'warning'
      if (status === 'pending_review' || status === 'invalid') return 'danger'
      if (status === 'public_pool') return 'info'
      return 'success'
    },
    rowActions(row) {
      const allowed = row.abilities || {}
      return ACTION_META.filter(action => action.key === 'opportunity' ? !!row.opportunity_id : (action.key === 'review' ? row.review && row.review.can_resolve : allowed[action.key]))
        .map(action => {
          if (action.key === 'assign' && row.status === 'pending_acceptance') return { ...action, label: '改派' }
          if (action.key === 'recycle' && allowed.self_release) return { ...action, label: '释放公海' }
          return action
        })
    },
    cardPrimaryKey(row) {
      const actions = this.rowActions(row)
      return ['follow', 'accept', 'claim'].find(key => actions.some(action => action.key === key)) || ''
    },
    inlineActions(row, card = false) {
      const actions = this.rowActions(row).filter(action => !OVERFLOW_ACTION_KEYS.has(action.key))
      if (card) {
        const primary = actions.find(action => action.key === this.cardPrimaryKey(row))
        if (primary) return [primary, ...actions.filter(action => action.key !== primary.key), VIEW_ACTION]
      }
      return [...actions, VIEW_ACTION]
    },
    overflowActions(row) {
      return this.rowActions(row).filter(action => OVERFLOW_ACTION_KEYS.has(action.key))
    },
    handleAction(row, action) {
      if (action === 'view') this.$refs.detail.open(row.id)
      else if (action === 'opportunity') this.$refs.opportunityDetail.open(row.opportunity_id)
      else if (action === 'convert') this.$refs.opportunityForm.open({ lead: row })
      else if (action === 'edit') this.$refs.form.open(row.id)
      else if (action === 'review') this.$refs.review.openReview(row.review)
      else if (action === 'follow') {
        this.$refs.follow.open({
          subject_type: 'lead',
          subject_id: row.id,
          customer_id: row.customer_id,
          customer_name: row.customer_name,
          lead_no: row.lead_no,
          delegated: row.delegated,
          contact_name: row.contact_name
        })
      } else {
        this.$refs.action.open(action, row)
      }
    },
    openCustomer(customerId) {
      if (customerId && this.$refs.customer) {
        this.$refs.customer.open(customerId)
      }
    },
    opportunitySaved(row) {
      this.load()
      if (row && row.id && (!row.abilities || row.abilities.view !== false)) this.$refs.opportunityDetail.open(row.id)
    },
    async copyText(text, label, button) {
      if (!text) return
      const copied = await copyPlainText(text).catch(() => false)
      if (copied === true) {
        this.$message.success(`${label}已复制：${text}`)
        return
      }
      this.$message.warning(`${label}复制失败，请选中原文手动复制`)
      // 兼容分支可能返回 false。重新选中原字段，排除微信前缀，避免误选翻页后复用的单元格。
      const node = button && button.isConnected && button.firstChild
      const selection = window.getSelection && window.getSelection()
      if (!selection || !node || node.nodeType !== Node.TEXT_NODE || !node.data.endsWith(text)) return
      const range = document.createRange()
      range.setStart(node, node.length - String(text).length)
      range.setEnd(node, node.length)
      selection.removeAllRanges()
      selection.addRange(range)
    },
    switchTab(tabValue) {
      if (this.query.tab === tabValue) return
      this.query.tab = tabValue
      this.handleTabClick()
    },
    handleTabClick() {
      if (this.query.tab !== 'mine') this.query.due = ''
      if (!this.showStatusFilter) this.query.status = ''
      if (!this.showPoolFilter) this.query.customer_pool = ''
      if (this.query.tab !== 'public_pool') this.query.recycle_reason = ''
      this.search()
    },
    selectDue(dueVal) {
      this.query.due = this.query.due === dueVal ? '' : dueVal
      this.search()
    },
    async load(options) {
      if (!options?.preserveView) this.syncRouteQuery()
      const sequence = ++this.sequence
      this.loading = true
      this.error = ''
      try {
        const { data } = await listCrmLeads({ ...this.query, ...listViewQuery(this.viewConfiguration) })
        if (sequence !== this.sequence) return
        this.rows = data.data || []
        this.total = data.total || 0
        this.counts = data.tabs || {}
        this.tabStats = data.tab_stats || {}
        this.loadedOnce = true
      } catch (error) {
        if (sequence === this.sequence) {
          this.rows = []
          this.total = 0
          this.counts = {}
          this.tabStats = {}
          this.error = crmError(error, '线索列表加载失败')
        }
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
      return sequence === this.sequence
    },
    search() {
      this.query.page = 1
      this.load()
    },
    reset() {
      this.query = blankQuery(this.query.per_page, this.query.tab)
      this.load()
    }
  }
}
</script>

<style scoped>
.lead-page {
  gap: 10px;
}
.lead-page button {
  font-family: inherit;
}
.page-head-card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  min-width: 0;
  padding: 12px 14px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.head-left,
.title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
}
.head-left {
  flex: 1 1 260px;
  flex-wrap: nowrap;
  gap: 8px;
}
.head-left .crm-head-icon {
  flex-shrink: 0;
  width: 34px;
  height: 34px;
}
.title-row {
  flex: 1;
  gap: 4px 6px;
}
.title-row h1 {
  flex-shrink: 0;
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #1e293b;
  white-space: nowrap;
}
.user-pill {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  max-width: 100%;
  padding: 2px 6px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #f8fafc;
  color: #475569;
  font-size: 11px;
  overflow-wrap: anywhere;
}
.role-badge {
  padding: 0 6px;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 11px;
  line-height: 18px;
  font-style: normal;
}
.role-badge.ops {
  border-color: #fde68a;
  background: #fffbeb;
  color: #b45309;
}
.page-head-card .crm-actions {
  flex: 0 1 auto;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
  gap: 8px;
}
.page-head-card .crm-actions ::v-deep .el-button--small {
  padding: 9px 10px;
  white-space: nowrap;
  flex-shrink: 0;
}
.minor-pills {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  flex-shrink: 0;
  gap: 4px;
  min-width: 0;
  max-width: 100%;
}
.minor-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 7px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #ffffff;
  color: #475569;
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
  cursor: pointer;
  transition: background 0.15s, border-color 0.15s, color 0.15s;
}
.minor-pill:hover {
  border-color: #008b4b;
  color: #008b4b;
}
.minor-pill.active {
  border-color: #008b4b;
  background: #f0fdf4;
  color: #008b4b;
  font-weight: 600;
}
.minor-count {
  padding: 0 5px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 11px;
  font-variant-numeric: tabular-nums;
}
.minor-pill.active .minor-count {
  background: #008b4b;
  color: #ffffff;
}
.minor-hint {
  color: #d97706;
  font-size: 10px;
}
.minor-hint.is-danger {
  color: #dc2626;
}
.view-switch {
  display: inline-flex;
  flex-shrink: 0;
  gap: 2px;
  padding: 3px;
  border-radius: 7px;
  background: #f1f5f9;
}
.view-switch button {
  padding: 5px 8px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: #475569;
  font-size: 12px;
  cursor: pointer;
}
.view-switch button.active {
  background: #ffffff;
  color: #008b4b;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
}
.lead-kpi-grid {
  display: grid;
  align-items: stretch;
  grid-template-columns: repeat(var(--kpi-columns), minmax(0, 1fr));
  gap: 10px;
  min-width: 0;
}
.kpi-card {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  justify-content: space-between;
  width: 100%;
  height: 100%;
  min-width: 0;
  min-height: 106px;
  padding: 12px 14px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
  box-sizing: border-box;
  text-align: left;
  cursor: pointer;
  transition: border-color 0.16s, box-shadow 0.16s, transform 0.16s;
}
.kpi-card:hover {
  border-color: #86efac;
  box-shadow: 0 4px 14px rgba(0, 139, 75, 0.08);
  transform: translateY(-1px);
}
.kpi-card:focus {
  outline: none;
}
.kpi-card.active {
  border-color: #008b4b;
  background: linear-gradient(180deg, #f0fdf4 0%, #ffffff 100%);
  box-shadow: 0 0 0 1px rgba(0, 139, 75, 0.16), 0 4px 14px rgba(0, 139, 75, 0.1);
}
.kpi-card.active::before {
  position: absolute;
  top: 0;
  right: 0;
  left: 0;
  height: 3px;
  border-radius: 9px 9px 0 0;
  background: #008b4b;
  content: '';
}
.kpi-card.is-zero {
  background: #fafcfb;
}
.kpi-top,
.kpi-num-row,
.kpi-meta {
  width: 100%;
  box-sizing: border-box;
}
.kpi-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 4px;
  min-width: 0;
  margin-bottom: 2px;
}
.kpi-label {
  color: #475569;
  font-size: 12.5px;
  font-weight: 600;
  line-height: 18px;
  white-space: nowrap;
}
.kpi-dot {
  flex-shrink: 0;
  width: 7px;
  height: 7px;
  border-radius: 50%;
}
.kpi-dot.is-red {
  background: #dc2626;
  box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.14);
}
.kpi-dot.is-amber {
  background: #d97706;
  box-shadow: 0 0 0 3px rgba(217, 119, 6, 0.14);
}
.kpi-dot.is-green {
  background: #008b4b;
}
.kpi-num-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: nowrap;
  gap: 4px 6px;
  min-width: 0;
  margin: 2px 0 6px;
}
.kpi-num {
  flex: 0 1 auto;
  color: #1e293b;
  font-size: 24px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
  white-space: nowrap;
}
.kpi-card.active .kpi-label,
.kpi-card.active .kpi-num {
  color: #008b4b;
}
.kpi-card.is-zero .kpi-num {
  color: #94a3b8;
  font-weight: 600;
}
.kpi-badge {
  flex-shrink: 0;
  padding: 1px 7px;
  border: 1px solid transparent;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 500;
  line-height: 16px;
  white-space: nowrap;
}
.kpi-badge.is-red {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.kpi-badge.is-amber {
  border-color: #fde68a;
  background: #fffbeb;
  color: #d97706;
}
.kpi-badge.is-green {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #008b4b;
}
.kpi-badge.is-gray {
  background: #f1f5f9;
  color: #64748b;
}
.kpi-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  min-width: 0;
  min-height: 24px;
  padding-top: 6px;
  border-top: 1px dashed #f1f5f9;
  color: #64748b;
  font-size: 11.5px;
  line-height: 16px;
}
.kpi-meta-item {
  white-space: nowrap;
}
.kpi-meta-item + .kpi-meta-item::before {
  margin-right: 4px;
  color: #94a3b8;
  content: '·';
}
.kpi-meta-item b {
  margin-left: 4px;
  color: #475569;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.filter-count {
  padding: 0 6px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 11px;
  line-height: 18px;
  font-variant-numeric: tabular-nums;
}
.context-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 14px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
  color: #475569;
  font-size: 12px;
  line-height: 1.5;
}
.context-banner.is-green {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #166534;
}
.context-banner.is-amber {
  border-color: #fde68a;
  background: #fffbeb;
  color: #92400e;
}
.context-banner.is-slate {
  background: #f8fafc;
}
.banner-tag {
  flex-shrink: 0;
  margin-left: auto;
  padding: 1px 8px;
  border: 1px solid currentColor;
  border-radius: 4px;
  font-size: 11px;
}
.filter-card {
  min-width: 0;
  padding: 10px 14px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
}
.customer-filter-tag {
  margin-bottom: 8px;
}
.filter-row,
.more-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
}
.filter-row .kw-input {
  flex: 1 1 220px;
  min-width: 0;
  max-width: 100%;
}
.department-filter {
  width: 112px;
}
.pool-filter {
  width: 142px;
}
.source-filter {
  width: 108px;
}
.filter-row > .el-select {
  flex-shrink: 0;
  min-width: 0;
}
.due-quick-group,
.filter-btns {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  max-width: 100%;
  flex-shrink: 0;
  gap: 4px;
}
.due-pill {
  padding: 5px 6px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #ffffff;
  color: #475569;
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
  cursor: pointer;
}
.due-pill.is-overdue {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.due-pill.active {
  border-color: #008b4b;
  background: #008b4b;
  color: #ffffff;
}
.filter-btns {
  gap: 6px;
  margin-left: auto;
}
.filter-btns ::v-deep .el-button {
  padding: 9px 10px;
  margin-left: 0;
}
.filter-count {
  margin: 0 4px;
  background: #f0fdf4;
  color: #008b4b;
}
.more-filters {
  gap: 10px 18px;
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid #edf1f5;
}
.filter-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  color: #64748b;
  font-size: 12px;
}
.filter-item > span {
  flex-shrink: 0;
}
.filter-item .el-select {
  min-width: 0;
  width: 150px;
}
.table-card {
  min-width: 0;
}
.lead-table ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
  overscroll-behavior-x: contain;
}
.lead-table ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.lead-table ::v-deep .el-table__cell {
  vertical-align: top;
}
.lead-table ::v-deep .cell {
  padding-right: 10px;
  padding-left: 10px;
}
.cell-primary-line,
.cell-sub-line,
.cell-tags-line,
.status-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 6px;
  min-width: 0;
  line-height: 1.5;
}
.cell-sub-line {
  margin-top: 4px;
  color: #64748b;
  font-size: 12px;
}
.cell-tags-line {
  margin-top: 5px;
}
.cell-primary-line > *,
.cell-sub-line > *,
.cell-tags-line > * {
  min-width: 0;
  max-width: 100%;
}
.lead-name-link {
  padding: 0;
  color: #008b4b;
  font-size: 13px;
  font-weight: 700;
  text-align: left;
  white-space: normal;
}
.lead-name-link:hover {
  color: #006334;
  text-decoration: underline;
}
.cust-code-link {
  padding: 0;
  color: #008b4b;
  font-size: 11px;
  white-space: normal;
}
.copy-link {
  -webkit-user-select: text;
  user-select: text;
  display: inline;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font-size: inherit;
  line-height: inherit;
  text-align: left;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.copy-link i {
  margin-left: 3px;
  color: #94a3b8;
  font-size: 11px;
}
.copy-link:hover,
.copy-link:hover i {
  color: #008b4b;
}
.mono-no {
  color: #94a3b8;
  font-family: Consolas, Monaco, monospace;
  font-size: 11px;
}
.text-strong {
  color: #1e293b;
  font-weight: 600;
}
.role-text,
.owner-department {
  color: #64748b;
  font-size: 12px;
  font-weight: 400;
}
.muted-addr {
  color: #94a3b8;
}
.sep {
  color: #cbd5e1;
}
.kind-pill,
.new-badge,
.entry-pill,
.pending-pill,
.pool-badge,
.overdue-pill,
.today-pill,
.amount-pill,
.meta-chip {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  line-height: 18px;
  overflow-wrap: anywhere;
}
.kind-pill,
.entry-pill {
  background: #f1f5f9;
  color: #475569;
}
.new-badge,
.pool-badge {
  border: 1px solid #bbf7d0;
  background: #f0fdf4;
  color: #00763f;
}
.pending-pill,
.pool-badge.is-amber,
.today-pill {
  border: 1px solid #fde68a;
  background: #fffbeb;
  color: #b45309;
}
.overdue-pill {
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.amount-pill {
  background: #f0fdf4;
  color: #00763f;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.meta-chip {
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  color: #475569;
}
.demand-text,
.card-demand {
  display: -webkit-box;
  overflow: hidden;
  color: #1e293b;
  line-height: 1.6;
  overflow-wrap: anywhere;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}
.status-line {
  gap: 5px;
  color: #475569;
  font-size: 12px;
}
.status-dot {
  flex-shrink: 0;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #94a3b8;
}
.status-line.is-success .status-dot {
  background: #10b981;
}
.status-line.is-warning .status-dot {
  background: #f59e0b;
}
.status-line.is-danger .status-dot {
  background: #ef4444;
}
.table-progress {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  margin-top: 5px;
  width: 100%;
}
.lead-page ::v-deep .crm-progress-controls,
.lead-page ::v-deep .crm-progress-controls .el-dropdown {
  min-width: 0;
  max-width: 100%;
}
.lead-page ::v-deep .crm-progress-controls .el-tag {
  height: auto;
  max-width: 100%;
  white-space: normal;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.lead-page ::v-deep .crm-progress-pill {
  flex-shrink: 1;
}
.followup-box {
  display: flex;
  flex-direction: column;
  gap: 5px;
  min-width: 0;
}
.latest-line {
  display: flex;
  align-items: baseline;
  gap: 6px;
  min-width: 0;
  color: #475569;
  font-size: 12px;
}
.latest-time {
  flex-shrink: 0;
  color: #64748b;
  font-size: 11px;
}
.latest-line .latest-summary {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.next-plan {
  min-width: 0;
  padding: 5px 7px;
  border: 1px solid #edf1f5;
  border-radius: 5px;
  background: #f8fafc;
  color: #475569;
  font-size: 12px;
  line-height: 1.5;
}
.next-plan.is-overdue {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.next-plan.is-today {
  border-color: #fde68a;
  background: #fffbeb;
  color: #b45309;
}
.schedule-lbl {
  color: #94a3b8;
}
.plan-summary {
  margin-top: 2px;
  overflow-wrap: anywhere;
}
.row-ops,
.card-ops {
  display: flex;
  align-items: center;
  gap: 4px 10px;
  min-width: 0;
}
.row-ops {
  flex-wrap: wrap;
  white-space: nowrap;
}
.row-ops ::v-deep .el-button {
  padding: 2px 0;
  margin-left: 0;
  font-size: 12px;
}
.row-ops ::v-deep .el-button,
.row-ops ::v-deep .el-dropdown {
  flex-shrink: 0;
}
.row-ops ::v-deep .el-icon--right {
  margin-left: 2px;
}
.pool-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
}
.pool-chip {
  max-width: 100%;
  padding: 6px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  background: #ffffff;
  color: #475569;
  font-size: 12px;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.pool-chip.active {
  border-color: #008b4b;
  background: #008b4b;
  color: #ffffff;
}
.is-card-view {
  border: 0;
  background: transparent;
}
.lead-card-area {
  min-height: 150px;
}
.lead-card-grid {
  display: grid;
  align-items: stretch;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
  min-width: 0;
}
.card-group-title {
  grid-column: 1 / -1;
  padding: 6px 0;
  color: #475569;
  font-size: 13px;
  font-weight: 600;
}
.lead-work-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  height: 100%;
  min-width: 0;
  padding: 14px 16px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
  box-sizing: border-box;
}
.lead-work-card:hover {
  border-color: #86efac;
  box-shadow: 0 4px 14px rgba(0, 139, 75, 0.06);
}
.lead-card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  min-width: 0;
}
.lead-card-main {
  flex: 1;
  min-width: 0;
}
.lead-card-main .lead-name-link {
  font-size: 15px;
}
.lead-card-main .status-line {
  padding: 1px 6px;
  border-radius: 999px;
  background: #f1f5f9;
}
.lead-card-main .status-line.is-success {
  background: #f0fdf4;
  color: #00763f;
}
.lead-card-main .status-line.is-warning {
  background: #fffbeb;
  color: #b45309;
}
.lead-card-main .status-line.is-danger {
  background: #fef2f2;
  color: #dc2626;
}
.lead-card-meta {
  flex: 0 1 36%;
  min-width: 0;
  text-align: right;
}
.lead-card-meta .cell-sub-line {
  justify-content: flex-end;
}
.lead-card-body {
  display: flex;
  flex-direction: column;
  flex: 1;
  gap: 6px;
  min-width: 0;
  padding: 9px 11px;
  border-radius: 7px;
  background: #f8fafc;
  color: #475569;
  font-size: 12px;
}
.card-demand {
  -webkit-line-clamp: 3;
}
.lead-card-body .latest-summary {
  display: -webkit-box;
  overflow: hidden;
  line-height: 1.6;
  overflow-wrap: anywhere;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}
.lead-card-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  margin-top: auto;
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}
.lead-card-foot > .crm-progress-controls {
  flex: 1 1 160px;
}
.card-ops {
  flex-wrap: wrap;
  margin-left: auto;
}
.lead-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 44px 16px;
  color: #64748b;
  text-align: center;
}
.lead-empty > i {
  display: grid;
  place-items: center;
  width: 56px;
  height: 56px;
  margin-bottom: 4px;
  border-radius: 50%;
  background: #f0fdf4;
  color: #008b4b;
  font-size: 34px;
}
.lead-empty > b {
  color: #1e293b;
  font-size: 14px;
}
.lead-empty > p {
  margin: 0;
}
.empty-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 8px;
}
.table-footer {
  justify-content: space-between;
  gap: 12px;
  border-top: 1px solid #eef2f7;
}
.table-footer .el-pagination {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  row-gap: 6px;
  max-width: 100%;
  min-width: 0;
}
.is-card-view .table-footer {
  margin-top: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
}
.pager-summary {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
  color: #64748b;
  font-size: 12px;
}
.pager-summary b {
  color: #1e293b;
}
.due-active-hint {
  color: #008b4b;
}
.lead-page ::v-deep .el-button--success {
  border-color: #008b4b;
  background: #008b4b;
  color: #ffffff;
}
.lead-page ::v-deep .el-button--success:hover,
.lead-page ::v-deep .el-button--success:focus {
  border-color: #00763f;
  background: #00763f;
  color: #ffffff;
}
.lead-page ::v-deep .el-button--success:active {
  border-color: #006334;
  background: #006334;
}
.lead-page ::v-deep .el-button--success.is-disabled,
.lead-page ::v-deep .el-button--success.is-disabled:hover,
.lead-page ::v-deep .el-button--success.is-disabled:focus {
  border-color: #87bfa3;
  background: #87bfa3;
  color: #ffffff;
}
.lead-page ::v-deep .el-button--default:not(.is-disabled):hover,
.lead-page ::v-deep .el-button--default:not(.is-disabled):focus {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #00763f;
}
.lead-page ::v-deep .el-button--text:not(.is-disabled):hover,
.lead-page ::v-deep .el-button--text:not(.is-disabled):focus {
  color: #006334;
}
.lead-action-menu ::v-deep .el-dropdown-menu__item:not(.is-disabled):hover,
.lead-action-menu ::v-deep .el-dropdown-menu__item:focus {
  background: #f0fdf4;
  color: #008b4b;
}
.lead-page ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}
.lead-page ::v-deep .el-loading-spinner .el-loading-text,
.lead-page ::v-deep .el-loading-spinner i {
  color: #008b4b;
}
.lead-page ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
  color: #ffffff;
}
.lead-page ::v-deep .el-pagination.is-background .el-pager li:not(.disabled):not(.active):hover,
.lead-page ::v-deep .el-pagination button:not(:disabled):hover {
  color: #008b4b;
}
.view-switch button:focus-visible,
.minor-pill:focus-visible,
.kpi-card:focus-visible,
.due-pill:focus-visible,
.pool-chip:focus-visible,
.copy-link:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 2px;
}
@media (max-width: 1240px) {
  .lead-kpi-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
@media (max-width: 1100px) {
  .lead-table ::v-deep .cell {
    padding-inline: 5px;
    overflow-wrap: anywhere;
  }
  .lead-table ::v-deep th .cell {
    text-wrap: balance;
  }
  .latest-line {
    flex-wrap: wrap;
  }
  .latest-line .latest-summary {
    flex-basis: 100%;
    white-space: normal;
  }
  .row-ops {
    column-gap: 6px;
  }
  .filter-row {
    gap: 10px 8px;
  }
  .filter-row > .el-select {
    flex: 1 1 126px;
  }
  .context-banner,
  .kpi-num-row {
    flex-wrap: wrap;
  }
  .page-head-card {
    flex-wrap: wrap;
  }
  .head-left {
    flex-basis: 100%;
  }
  .page-head-card .crm-actions {
    flex-wrap: wrap;
    margin-left: 0;
  }
}
@media (max-width: 1024px) {
  .lead-card-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 780px) {
  .crm-actions {
    margin-left: 0;
  }
  .filter-row .kw-input {
    flex-basis: 100%;
    width: 100%;
  }
  .filter-row > .el-select {
    flex: 1 1 130px;
    width: 100%;
  }
  .table-footer {
    justify-content: center;
  }
}
@media (max-width: 560px) {
  .minor-pills {
    flex-wrap: wrap;
  }
  .lead-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .lead-card-top {
    flex-wrap: wrap;
  }
  .lead-card-meta {
    flex-basis: 100%;
    text-align: left;
  }
  .lead-card-meta .cell-sub-line {
    justify-content: flex-start;
  }
  .context-banner {
    flex-wrap: wrap;
  }
  .filter-item {
    width: 100%;
  }
  .filter-item .el-select {
    flex: 1;
  }
}
@media (max-width: 420px) {
  .lead-kpi-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
