<template>
  <section class="production-page perf-stats-page">
    <!-- 统一主数据中心风格页头 -->
    <header class="page-head">
      <div class="head-left">
        <div class="head-icon"><i class="el-icon-s-data" /></div>
        <div class="head-text">
          <div class="title-row">
            <h1 class="page-title">提成与工时统计</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">{{ activeTabLabel }}</el-tag>
            <el-tag v-if="tab === 'month' || tab === 'production'" size="small" type="info" effect="plain" class="head-tag">
              {{ month }} 月份
            </el-tag>
            <el-tag v-if="tab === 'month' && monthData" size="small" type="info" effect="plain" class="head-tag">
              结算人员 {{ filteredMonthEmployees.length }} 人
            </el-tag>
            <el-tag v-if="tab === 'production' && prodData" size="small" type="info" effect="plain" class="head-tag">
              在岗人员 {{ prodPeople.length }} 人
            </el-tag>
            <el-tag v-if="tab === 'wos'" size="small" type="info" effect="plain" class="head-tag">
              共 {{ woTotal }} 批工单/开料
            </el-tag>
            <el-tag v-if="tab === 'orders'" size="small" type="info" effect="plain" class="head-tag">
              共 {{ total }} 张订单
            </el-tag>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" plain icon="el-icon-refresh" class="btn-Head-refresh" :loading="loading || monthLoading || prodLoading || woLoading || batchLoading" @click="reload">刷新数据</el-button>
        <el-button
          v-if="$can(['production.performance.view', 'production.performance.edit', 'production.performance.manage'])"
          size="small"
          type="success"
          icon="el-icon-s-operation"
          class="btn-theme-create"
          @click="$router.push('/production/performance/templates')"
        >工序提成模板</el-button>
      </div>
    </header>

    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span><b v-if="policy.settlement_trigger_label">{{ policy.settlement_trigger_label }} · </b>{{ policy.rule || '按销售比例或固定计件单价计算工序提成，实际工时独立记录。' }}</span>
    </div>

    <div class="perf-main-card">
      <el-tabs v-model="tab" class="archive-tabs perf-tabs">
        <!-- ==================== Tab 1: 月度结算 ==================== -->
        <el-tab-pane name="month">
          <span slot="label" class="tab-label-wrap">
            <i class="el-icon-date" />
            <span>月度结算</span>
            <span v-if="monthData && monthData.employees" class="tab-count-pill">{{ monthData.employees.length }}</span>
          </span>

          <div class="perf-toolbar">
            <div class="toolbar-left">
              <span class="filter-label">核算月份</span>
              <el-date-picker
                v-model="month"
                type="month"
                value-format="yyyy-MM"
                size="small"
                :clearable="false"
                placeholder="选择月份"
                style="width: 145px"
                @change="loadMonth"
              />
              <el-select v-model="monthStage" class="perf-stage-filter" size="small" clearable placeholder="全部阶段" aria-label="所属阶段" @change="loadMonth">
                <el-option label="全部阶段" value="" />
                <el-option v-for="stage in stages" :key="stage.id" :value="stage.id" :label="stage.stage_name" />
              </el-select>
              <el-input
                v-model="monthKeyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="筛选人员姓名 / 工单号 / 产品名称"
                style="width: 245px"
              />
              <el-button size="small" type="success" class="btn-theme-create" icon="el-icon-search" :loading="monthLoading" @click="loadMonth">查询</el-button>
              <el-button size="small" icon="el-icon-refresh-left" @click="resetMonthFilter">重置</el-button>
            </div>
            <div class="toolbar-right">
              <el-button
                v-if="filteredMonthEmployees.length"
                size="small"
                plain
                :icon="monthAllExpanded ? 'el-icon-arrow-up' : 'el-icon-arrow-down'"
                @click="toggleExpandAllMonth"
              >{{ monthAllExpanded ? '收起全部工单明细' : '展开全部工单明细' }}</el-button>
            </div>
          </div>

          <div v-if="monthLoading && !monthData" class="month-state" role="status">
            <i class="el-icon-loading" />
            <span>正在加载 {{ month }} 月度结算数据…</span>
          </div>
          <div v-else-if="monthError" class="month-state" role="alert">
            <i class="el-icon-warning-outline warn-text" />
            <span>{{ monthError }}</span>
            <el-button type="success" size="small" class="btn-theme-create" icon="el-icon-refresh" @click="loadMonth">重新加载</el-button>
          </div>
          <template v-else-if="monthData">
            <!-- 月度结转公式总览卡 -->
            <div class="formula-overview-grid">
              <div class="formula-card">
                <div class="formula-label">上月结转工时</div>
                <div class="formula-val">{{ hours(monthData.totals.opening) }} <small>小时</small></div>
                <div class="formula-sub">往月已完工尚未出库</div>
              </div>
              <div class="formula-term">
                <div class="formula-op">+</div>
                <div class="formula-card">
                  <div class="formula-label">本月新做工时</div>
                  <div class="formula-val">{{ hours(monthData.totals.new) }} <small>小时</small></div>
                  <div class="formula-sub">本月车间登记报工</div>
                </div>
              </div>
              <div class="formula-term">
                <div class="formula-op">−</div>
                <div class="formula-card is-ok">
                  <div class="formula-label">本月出库结算</div>
                  <div class="formula-val">{{ hours(monthData.totals.settled) }} <small>小时</small></div>
                  <div class="formula-sub">随产品发货正式结算</div>
                </div>
              </div>
              <div class="formula-term">
                <div class="formula-op">−</div>
                <div class="formula-card is-danger">
                  <div class="formula-label">本月报废（单独列）</div>
                  <div class="formula-val">{{ hours(monthData.totals.scrap) }} <small>小时</small></div>
                  <div class="formula-sub">报废审批不摊给合格品</div>
                </div>
              </div>
              <div class="formula-term">
                <div class="formula-op">=</div>
                <div class="formula-card is-warn">
                  <div class="formula-label">结转下月（未出库）</div>
                  <div class="formula-val">{{ hours(monthData.totals.closing) }} <small>小时</small></div>
                  <div class="formula-sub">留待后续出库月份结算</div>
                </div>
              </div>
              <div v-if="monthData.totals.rework" class="formula-card is-danger">
                <div class="formula-label">本月返工（单独列）</div>
                <div class="formula-val">{{ hours(monthData.totals.rework) }} <small>小时</small></div>
                <div class="formula-sub">返工工时不算提成</div>
              </div>
              <div class="formula-card is-money">
                <div class="formula-label">本月结算提成合计</div>
                <div class="formula-val">{{ moneySymbol(monthData.totals.commission) }}</div>
                <div class="formula-sub">{{ monthData.settlement_trigger_label || '按工序计酬规则核算' }}</div>
              </div>
            </div>

            <div v-if="monthData.returns && monthData.returns.length" class="return-box">
              <div class="sec-title">
                <i class="el-icon-warning-outline" />
                本月客户退货记录（仅记录备查，不自动倒扣工时和提成；售后按责任人手动处理）
              </div>
              <el-table ref="returnsTable" :data="monthData.returns" size="mini" border>
                <el-table-column prop="date" label="到货日期" min-width="84" />
                <el-table-column prop="no" :label="compact ? '退货单号 / 关联订单' : '退货单号'" min-width="130">
                  <template slot-scope="{ row }">
                    <div class="document-no">{{ row.no }}</div>
                    <div v-if="compact" class="document-no muted">{{ row.order_no }}</div>
                  </template>
                </el-table-column>
                <el-table-column v-if="!compact" key="return-order" prop="order_no" label="关联订单" min-width="128" class-name="document-cell" />
                <el-table-column key="return-item" prop="item_name" label="退货商品" min-width="100" />
                <el-table-column prop="qty" label="数量" min-width="48" align="right" />
                <el-table-column label="发货时对应工单" min-width="96">
                  <template slot-scope="{ row }">
                    <span v-for="w in row.work_orders" :key="w.work_order_id" class="emp">
                      <router-link :to="`/production/work-orders/${w.work_order_id}`" class="wo-link">{{ w.work_order_no }}</router-link>
                    </span>
                  </template>
                </el-table-column>
                <el-table-column label="工时 / 提成影响" min-width="99">
                  <template slot-scope="{ row }"><span class="muted">{{ row.adjustment_status }}</span></template>
                </el-table-column>
              </el-table>
            </div>

            <el-table
              v-if="monthData.employees.length"
              ref="monthTable"
              v-loading="monthLoading"
              :data="filteredMonthEmployees"
              size="small"
              border
              row-key="employee_legacy_id"
              :expand-row-keys="monthExpandedKeys"
              empty-text="没有符合筛选条件的人员或工单"
              class="perf-table clickable"
              @row-click="toggleMonthRow"
            >
              <el-table-column type="expand" width="36">
                <template slot-scope="{ row }">
                  <div class="sub-detail-panel">
                    <div class="sub-detail-head">
                      <span class="sub-detail-title">
                        <i class="el-icon-s-order" />
                        {{ row.employee_name }} · {{ month }} 工单与开料月度结算明细
                      </span>
                      <span class="sub-detail-meta">共 {{ (row.rows || []).length }} 项关联记录</span>
                    </div>
                    <el-table :ref="'detail-month-' + row.employee_legacy_id" :data="row.rows" size="mini" border class="inner-sub-table" :key="String(compact)">
                      <el-table-column label="工单 / 批次与所属阶段" min-width="178">
                        <template slot-scope="{ row: r }">
                          <div class="wo-cell-main">
                            <router-link v-if="r.work_order_id" :to="`/production/work-orders/${r.work_order_id}`" class="wo-link" @click.native.stop>{{ r.work_order_no }}</router-link>
                            <span v-else class="mono-bold">{{ r.work_order_no }}</span>
                            <el-tag size="mini" :type="sourceTagType(r.source_label)" effect="plain">{{ r.source_label }}</el-tag>
                          </div>
                          <div class="muted month-operation">{{ r.item_name }}</div>
                          <div v-for="(op, index) in r.operation_details" :key="index" class="perf-stage-op">
                            <span>{{ op.stage_name }}</span>{{ op.operation_name }}
                            <small v-if="op.pricing_mode" class="op-price">{{ operationPrice(op) }}</small>
                          </div>
                        </template>
                      </el-table-column>
                      <el-table-column label="产品出库与在库情况" min-width="128">
                        <template slot-scope="{ row: r }">
                          <div class="month-output">
                            <el-tag size="mini" :type="statusType(r.status_label)" effect="plain">{{ r.status_label }}</el-tag>
                            <span>
                              <span class="ok-text">已出库 <b>{{ r.shipped_qty }}</b></span>
                              <span class="muted"> / 产出 {{ r.output_qty }}</span>
                            </span>
                          </div>
                          <div v-if="r.pending_qty > 0" class="warn-text" style="font-size: 12px; margin-top: 2px">
                            未出库 {{ r.pending_qty }}
                            <template v-if="r.consumed_pending_qty">（{{ r.kind === 'cut' ? '已被工单领用待出库' : '已装进整机待出库' }} {{ r.consumed_pending_qty }}）</template>
                            <template v-if="r.in_stock_qty">（在库 {{ r.in_stock_qty }}）</template>
                            <template v-if="r.other_qty">（{{ r.kind === 'cut' ? '开了还没领' : '未完工/其他' }} {{ r.other_qty }}）</template>
                            <template v-if="r.scrapped_qty">（报废 {{ r.scrapped_qty }}）</template>
                          </div>
                        </template>
                      </el-table-column>
                      <el-table-column label="本月出库去向" min-width="132">
                        <template slot-scope="{ row: r }">
                          <div v-for="(x, i) in (r.shipped_in_month || [])" :key="i" :class="{ 'warn-text': x.type === 'return' }">
                            {{ x.date }} {{ x.type_label }} <span class="document-no">{{ x.sales_order_no }}</span> <span class="document-no">× {{ x.qty }}</span>
                          </div>
                          <span v-if="!(r.shipped_in_month || []).length" class="muted">本月没有出库</span>
                        </template>
                      </el-table-column>
                      <el-table-column v-if="compact" key="month-hours" label="工时（小时）" min-width="108">
                        <template slot-scope="{ row: r }">
                          <div>月初 {{ hours(r.opening) }}</div>
                          <div>新做 {{ hours(r.new) }}</div>
                          <div>结算 {{ hours(r.settled) }}</div>
                          <div>报废 {{ hours(r.scrap) }}</div>
                          <div>结转 {{ hours(r.closing) }}</div>
                        </template>
                      </el-table-column>
                      <template v-else>
                        <el-table-column label="月初未结(h)" :render-header="metricHeader" min-width="76" align="right">
                          <template slot-scope="{ row: r }">{{ hours(r.opening) }}</template>
                        </el-table-column>
                        <el-table-column label="本月新做(h)" :render-header="metricHeader" min-width="76" align="right">
                          <template slot-scope="{ row: r }">{{ hours(r.new) }}</template>
                        </el-table-column>
                        <el-table-column label="本月结算(h)" :render-header="metricHeader" min-width="76" align="right">
                          <template slot-scope="{ row: r }">
                            <b :class="r.settled < 0 ? 'bad-text' : 'ok-text'">{{ hours(r.settled) }}</b>
                          </template>
                        </el-table-column>
                        <el-table-column label="本月报废(h)" :render-header="metricHeader" min-width="76" align="right">
                          <template slot-scope="{ row: r }">
                            <span :class="r.scrap > 0 ? 'bad-text' : 'muted'">{{ hours(r.scrap) }}</span>
                          </template>
                        </el-table-column>
                        <el-table-column label="结转下月(h)" :render-header="metricHeader" min-width="76" align="right">
                          <template slot-scope="{ row: r }">
                            <span :class="r.closing > 0 ? 'warn-text' : 'muted'">{{ hours(r.closing) }}</span>
                          </template>
                        </el-table-column>
                      </template>
                      <el-table-column label="提成" min-width="85" align="right">
                        <template slot-scope="{ row: r }">
                          <b :class="Number(r.commission) < 0 ? 'bad-text' : Number(r.commission) > 0 ? 'ok-text' : 'muted'">
                            {{ moneySymbol(r.commission) }}
                          </b>
                        </template>
                      </el-table-column>
                    </el-table>
                  </div>
                </template>
              </el-table-column>

              <el-table-column label="人员" min-width="96">
                <template slot-scope="{ row }">
                  <div class="emp-cell">
                    <span class="emp-avatar">{{ (row.employee_name || '工').slice(0, 1) }}</span>
                    <span class="emp-name">{{ row.employee_name }}</span>
                    <el-tag size="mini" type="info" effect="plain" class="emp-wo-tag">{{ (row.rows || []).length }} 项</el-tag>
                  </div>
                </template>
              </el-table-column>
              <el-table-column label="上月结转（小时）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }">{{ hours(row.opening) }}</template>
              </el-table-column>
              <el-table-column label="本月新做（小时）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }">{{ hours(row.new) }}</template>
              </el-table-column>
              <el-table-column label="出库结算（小时）" :render-header="metricHeader" min-width="66" align="right">
                <template slot-scope="{ row }">
                  <b :class="row.settled < 0 ? 'bad-text' : 'ok-text'">{{ hours(row.settled) }}</b>
                </template>
              </el-table-column>
              <el-table-column label="本月报废（小时）" :render-header="metricHeader" min-width="59" align="right">
                <template slot-scope="{ row }">
                  <span :class="row.scrap > 0 ? 'bad-text' : 'muted'">{{ hours(row.scrap) }}</span>
                </template>
              </el-table-column>
              <el-table-column label="结转下月（小时）" :render-header="metricHeader" min-width="59" align="right">
                <template slot-scope="{ row }">
                  <b :class="row.closing > 0 ? 'warn-text' : 'muted'">{{ hours(row.closing) }}</b>
                </template>
              </el-table-column>
              <el-table-column label="返工工时（小时）" :render-header="metricHeader" min-width="59" align="right">
                <template slot-scope="{ row }">
                  <span :class="row.rework > 0 ? 'bad-text' : 'muted'">{{ row.rework ? hours(row.rework) : '—' }}</span>
                </template>
              </el-table-column>
              <el-table-column label="结算提成（元）" :render-header="metricHeader" min-width="69" align="right">
                <template slot-scope="{ row }">
                  <b :class="Number(row.commission) < 0 ? 'bad-text' : 'ok-text'">{{ moneySymbol(row.commission) }}</b>
                </template>
              </el-table-column>
              <el-table-column label="操作" width="86" align="center">
                <template slot-scope="{ row }">
                  <el-button type="text" size="small" class="action-btn-green" @click.stop="toggleMonthRow(row)">
                    {{ isMonthRowExpanded(row) ? '收起明细' : '工单明细' }}
                  </el-button>
                </template>
              </el-table-column>
            </el-table>
            <el-empty v-else class="month-state" :image-size="80" :description="month + ' 暂无员工工时与提成结算明细'" />
          </template>
          <el-empty v-else class="month-state" :image-size="80" description="请选择核算月份后查询" />
        </el-tab-pane>

        <!-- ==================== Tab 2: 本月生产明细 ==================== -->
        <el-tab-pane name="production">
          <span slot="label" class="tab-label-wrap">
            <i class="el-icon-user" />
            <span>本月生产明细</span>
            <span v-if="prodData && prodData.employees" class="tab-count-pill">{{ prodData.employees.length }}</span>
          </span>

          <div class="perf-toolbar">
            <div class="toolbar-left">
              <span class="filter-label">生产月份</span>
              <el-date-picker
                v-model="month"
                type="month"
                value-format="yyyy-MM"
                size="small"
                :clearable="false"
                placeholder="选择月份"
                style="width: 145px"
                @change="loadProduction"
              />
              <el-radio-group v-model="prodKind" size="small" @change="loadProduction">
                <el-radio-button label="">全部类别</el-radio-button>
                <el-radio-button label="finished">只看成品</el-radio-button>
                <el-radio-button label="semi">半成品 / 集中开料</el-radio-button>
                <el-radio-button label="packing">发货执行</el-radio-button>
              </el-radio-group>
              <el-select v-model="prodStage" class="perf-stage-filter" size="small" clearable placeholder="全部阶段" aria-label="所属阶段" @change="loadProduction">
                <el-option label="全部阶段" value="" />
                <el-option v-for="stage in stages" :key="stage.id" :value="stage.id" :label="stage.stage_name" />
              </el-select>
              <el-input
                v-model="prodKeyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="筛选人员姓名 / 工单号 / 产品"
                style="width: 220px"
              />
              <el-button size="small" type="success" class="btn-theme-create" icon="el-icon-search" :loading="prodLoading" @click="loadProduction">查询</el-button>
              <el-button size="small" icon="el-icon-refresh-left" @click="resetProdFilter">重置</el-button>
            </div>
            <div class="toolbar-right">
              <el-button
                v-if="prodPeople.length"
                size="small"
                plain
                :icon="prodAllExpanded ? 'el-icon-arrow-up' : 'el-icon-arrow-down'"
                @click="toggleExpandAllProd"
              >{{ prodAllExpanded ? '收起全部明细' : '展开全部明细' }}</el-button>
            </div>
          </div>

          <template v-if="prodData">
            <!-- 本月生产 4 宫格汇总指标卡 -->
            <div class="perf-kpi-grid">
              <div class="perf-kpi-card">
                <div class="kpi-title">参与生产人数</div>
                <div class="kpi-value">{{ prodPeople.length }} <small>人</small></div>
                <div class="kpi-desc">按干活时间统计（不论是否出库）</div>
              </div>
              <div class="perf-kpi-card is-green">
                <div class="kpi-title">参与完工成品累计</div>
                <div class="kpi-value">{{ prodSummary.finishedUnits }} <small>台次</small></div>
                <div class="kpi-desc">多人协作同一工单各自记参与台数</div>
              </div>
              <div class="perf-kpi-card is-amber">
                <div class="kpi-title">半成品 / 集中开料产出</div>
                <div class="kpi-value">{{ prodSummary.semiUnits }} <small>件</small> / {{ prodSummary.cutPieces }} <small>件</small></div>
                <div class="kpi-desc">电箱、架子半成品与集中开料件数</div>
              </div>
              <div class="perf-kpi-card">
                <div class="kpi-title">本月登记总工时</div>
                <div class="kpi-value">{{ hours(prodSummary.monthMinutes) }} <small>小时</small></div>
                <div class="kpi-desc">合 {{ prodSummary.monthMinutes }} 分钟实际报工</div>
              </div>
            </div>

            <el-table
              ref="productionTable"
              v-loading="prodLoading"
              :data="prodPeople"
              size="small"
              border
              row-key="employee_legacy_id"
              :expand-row-keys="prodExpandedKeys"
              empty-text="当前月份暂无生产报工记录"
              class="perf-table clickable"
              @row-click="toggleProdRow"
            >
              <el-table-column type="expand" width="36">
                <template slot-scope="{ row }">
                  <div class="sub-detail-panel">
                    <div class="sub-detail-head">
                      <span class="sub-detail-title">
                        <i class="el-icon-s-cooperation" />
                        {{ row.employee_name }} · {{ month }} 生产参与明细
                      </span>
                      <span class="sub-detail-meta">本人每台工时 = 本人累计工时 ÷ 工单投入台数；工单每台工时 = 全部人累计工时 ÷ 投入台数</span>
                    </div>
                    <el-table :ref="'detail-production-' + row.employee_legacy_id" :data="row.rows" size="mini" border class="inner-sub-table" :key="String(compact)">
                      <el-table-column label="类型" min-width="77" align="center">
                        <template slot-scope="{ row: r }">
                          <el-tag
                            size="mini"
                            :type="r.class === 'finished' ? 'success' : (r.class === 'packing' ? 'info' : 'warning')"
                            effect="plain"
                          >{{ r.class_label }}</el-tag>
                          <el-tag v-if="r.is_rework" size="mini" type="danger" effect="plain" class="tag">返工</el-tag>
                        </template>
                      </el-table-column>
                      <el-table-column label="工单 / 批次与所属阶段" min-width="163">
                        <template slot-scope="{ row: r }">
                          <div class="wo-cell-main">
                            <router-link v-if="r.work_order_id" :to="`/production/work-orders/${r.work_order_id}`" class="wo-link" @click.native.stop>{{ r.work_order_no }}</router-link>
                            <span v-else class="mono-bold">{{ r.work_order_no }}</span>
                            <span v-if="r.sales_order_no" class="muted document-no">{{ r.sales_order_no }}</span>
                          </div>
                          <div class="muted" style="margin-top: 2px">{{ r.item_name }}</div>
                          <div v-for="(op, index) in r.operation_details" :key="index" class="perf-stage-op">
                            <span>{{ op.stage_name }}</span>{{ op.operation_name }}
                          </div>
                        </template>
                      </el-table-column>
                      <el-table-column label="本月完工 / 工单数量" :render-header="metricHeader" min-width="92" align="right">
                        <template slot-scope="{ row: r }">
                          <template v-if="r.is_rework"><span class="muted">返工不算台数</span></template>
                          <template v-else-if="r.running"><span class="warn-text">开料进行中</span></template>
                          <template v-else><b>{{ qty(r.completed_in_month) }}</b> / {{ qty(r.base_qty) }} {{ r.unit_name }}</template>
                        </template>
                      </el-table-column>
                      <el-table-column v-if="compact" key="production-hours" label="工时（小时）" min-width="134">
                        <template slot-scope="{ row: r }">
                          <div>本月 {{ hours(r.my_month_minutes) }}</div>
                          <div>累计 {{ hours(r.my_total_minutes) }}</div>
                          <div>本人每台 {{ unitHours(r.my_minutes_per_unit) }}</div>
                          <div>全员每台 {{ unitHours(r.wo_minutes_per_unit) }}</div>
                        </template>
                      </el-table-column>
                      <template v-else>
                        <el-table-column label="本人本月工时(h)" :render-header="metricHeader" min-width="100" align="right">
                          <template slot-scope="{ row: r }"><b class="ok-text">{{ hours(r.my_month_minutes) }}</b></template>
                        </el-table-column>
                        <el-table-column label="本人累计工时(h)" :render-header="metricHeader" min-width="100" align="right">
                          <template slot-scope="{ row: r }">{{ hours(r.my_total_minutes) }}</template>
                        </el-table-column>
                        <el-table-column label="本人每台工时(h)" :render-header="metricHeader" min-width="100" align="right">
                          <template slot-scope="{ row: r }"><b>{{ unitHours(r.my_minutes_per_unit) }}</b></template>
                        </el-table-column>
                        <el-table-column label="工单每台工时（全部人）" :render-header="metricHeader" min-width="107" align="right">
                          <template slot-scope="{ row: r }">{{ unitHours(r.wo_minutes_per_unit) }}</template>
                        </el-table-column>
                      </template>
                      <el-table-column label="当前进度说明" min-width="122">
                        <template slot-scope="{ row: r }">
                          <span v-if="r.is_rework" class="bad-text">返工工时单列，不进本月工时</span>
                          <span v-else-if="r.running" class="warn-text">开料还没结束，件数结束后计入</span>
                          <span v-else-if="r.finished" class="ok-text">已全部做完</span>
                          <span v-else class="warn-text">已完工 {{ qty(r.completed_total) }}，每台工时还会变</span>
                        </template>
                      </el-table-column>
                    </el-table>
                  </div>
                </template>
              </el-table-column>

              <el-table-column label="人员" min-width="92">
                <template slot-scope="{ row }">
                  <div class="emp-cell">
                    <span class="emp-avatar">{{ (row.employee_name || '工').slice(0, 1) }}</span>
                    <span class="emp-name">{{ row.employee_name }}</span>
                  </div>
                </template>
              </el-table-column>
              <el-table-column label="完工成品（台）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }"><b class="ok-text">{{ qty(row.finished_units) }}</b></template>
              </el-table-column>
              <el-table-column label="半成品（件）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }">{{ qty(row.semi_units) || '—' }}</template>
              </el-table-column>
              <el-table-column label="集中开料（件）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }">{{ qty(row.cut_pieces) || '—' }}</template>
              </el-table-column>
              <el-table-column label="发货执行（道）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }">{{ row.packing_count || '—' }}</template>
              </el-table-column>
              <el-table-column label="本月工时（小时）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }"><b class="ok-text">{{ hours(row.month_minutes) }}</b></template>
              </el-table-column>
              <el-table-column label="返工工时（小时）" :render-header="metricHeader" min-width="61" align="right">
                <template slot-scope="{ row }"><span :class="row.month_rework_minutes > 0 ? 'bad-text' : 'muted'">{{ row.month_rework_minutes ? hours(row.month_rework_minutes) : '—' }}</span></template>
              </el-table-column>
              <el-table-column prop="work_order_count" label="参与工单（张）" :render-header="metricHeader" min-width="61" align="right" />
              <el-table-column label="操作" width="86" align="center">
                <template slot-scope="{ row }">
                  <el-button type="text" size="small" class="action-btn-green" @click.stop="toggleProdRow(row)">
                    {{ isProdRowExpanded(row) ? '收起明细' : '查看明细' }}
                  </el-button>
                </template>
              </el-table-column>
            </el-table>
          </template>
        </el-tab-pane>

        <!-- ==================== Tab 3: 工时去向（按工单） ==================== -->
        <el-tab-pane name="wos">
          <span slot="label" class="tab-label-wrap">
            <i class="el-icon-s-order" />
            <span>工时去向（按工单）</span>
            <span v-if="woTotal" class="tab-count-pill">{{ woTotal }}</span>
          </span>

          <!-- 工单工时汇总 4 宫格指标卡 -->
          <div v-if="woSummary" class="perf-kpi-grid">
            <div class="perf-kpi-card" :class="{ 'is-active-filter': !onlyUnsettled }" @click="toggleOnlyUnsettled(false)">
              <div class="kpi-title">筛选范围合计总工时</div>
              <div class="kpi-value">{{ hours(woSummary.labor_minutes) }} <small>小时</small></div>
              <div class="kpi-desc">点击查看全部工单与开料批次</div>
            </div>
            <div class="perf-kpi-card is-green">
              <div class="kpi-title">已随出库结算工时</div>
              <div class="kpi-value">{{ hours(woSummary.settled_minutes) }} <small>小时</small></div>
              <div class="kpi-desc">对应产品或所装整机已发货</div>
            </div>
            <div class="perf-kpi-card is-danger">
              <div class="kpi-title">报废工时（单列）</div>
              <div class="kpi-value">{{ hours(woSummary.scrap_minutes) }} <small>小时</small></div>
              <div class="kpi-desc">报废审批当月核销，不进订单</div>
            </div>
            <div class="perf-kpi-card is-amber" :class="{ 'is-active-filter': onlyUnsettled }" @click="toggleOnlyUnsettled(true)">
              <div class="kpi-title">未结算工时（待出库）</div>
              <div class="kpi-value">{{ hours(woSummary.unsettled_minutes) }} <small>小时</small></div>
              <div class="kpi-desc">点击只看还有未结算工时的工单</div>
            </div>
          </div>

          <div class="perf-toolbar">
            <div class="toolbar-left">
              <el-select v-model="woStage" class="perf-stage-filter" size="small" clearable placeholder="全部阶段" aria-label="所属阶段" @change="searchWos">
                <el-option label="全部阶段" value="" />
                <el-option v-for="stage in stages" :key="stage.id" :value="stage.id" :label="stage.stage_name" />
              </el-select>
              <el-input
                v-model="woKeyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="搜索工单号 / 开料单号 / 产品 / 订单号"
                style="width: 260px"
                @keyup.enter.native="searchWos"
                @clear="searchWos"
              />
              <el-checkbox v-model="onlyUnsettled" @change="searchWos">只看还有未结算的</el-checkbox>
              <el-button size="small" type="success" class="btn-theme-create" icon="el-icon-search" @click="searchWos">查询</el-button>
              <el-button size="small" icon="el-icon-refresh-left" @click="resetWosFilter">重置</el-button>
            </div>
          </div>

          <el-table ref="workOrdersTable" v-loading="woLoading" :data="wos" size="small" border stripe class="perf-table">
            <el-table-column label="工单 / 开料单号" min-width="126">
              <template slot-scope="{ row }">
                <div class="wo-cell-main">
                  <router-link v-if="row.work_order_id" :to="`/production/work-orders/${row.work_order_id}`" class="wo-link">{{ row.work_order_no }}</router-link>
                  <span v-else class="mono-bold">{{ row.work_order_no }}</span>
                  <el-tag size="mini" :type="sourceTagType(row.source_label)" effect="plain">{{ row.source_label }}</el-tag>
                  <span v-if="row.stage_name" class="muted">{{ row.stage_name }}</span>
                </div>
              </template>
            </el-table-column>
            <el-table-column label="产品 / 关联订单" min-width="132">
              <template slot-scope="{ row }">
                <div class="item-primary">{{ row.item_name }}</div>
                <div class="item-sub muted"><span v-if="row.sales_order_no" class="document-no">{{ row.sales_order_no }}</span><template v-else>库存备货 / 公共开料</template></div>
              </template>
            </el-table-column>
            <el-table-column label="出库状态" min-width="92" align="center">
              <template slot-scope="{ row }">
                <el-tag size="mini" :type="statusType(row.status_label)" effect="plain">{{ row.status_label }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="产出与实物去向分布" min-width="120">
              <template slot-scope="{ row }">
                <div class="dest-pills">
                  <span class="dest-pill">产出 <b>{{ row.output_qty }}</b></span>
                  <span class="dest-pill is-ok">已出库 <b>{{ row.shipped_qty }}</b></span>
                  <span v-if="row.consumed_pending_qty" class="dest-pill is-warn">装机/领用待出 <b>{{ row.consumed_pending_qty }}</b></span>
                  <span v-if="row.in_stock_qty" class="dest-pill">在库 <b>{{ row.in_stock_qty }}</b></span>
                  <span v-if="row.other_qty" class="dest-pill is-muted">未完/待领 <b>{{ row.other_qty }}</b></span>
                  <span v-if="row.scrapped_qty" class="dest-pill is-danger">报废 <b>{{ row.scrapped_qty }}</b></span>
                </div>
              </template>
            </el-table-column>
            <el-table-column v-if="compact" key="work-hours" label="工时（小时）" min-width="90">
              <template slot-scope="{ row }">
                <div>合计 {{ hours(row.labor_minutes) }}</div>
                <div>已结 {{ hours(row.settled_minutes) }}</div>
                <div>报废 {{ hours(row.scrap_minutes) }}</div>
                <div>未结 {{ hours(row.unsettled_minutes) }}</div>
              </template>
            </el-table-column>
            <template v-else>
              <el-table-column label="总工时(h)" :render-header="metricHeader" min-width="82" align="right">
                <template slot-scope="{ row }">{{ hours(row.labor_minutes) }}</template>
              </el-table-column>
              <el-table-column label="已结算(h)" :render-header="metricHeader" min-width="82" align="right">
                <template slot-scope="{ row }"><b class="ok-text">{{ hours(row.settled_minutes) }}</b></template>
              </el-table-column>
              <el-table-column label="报废工时(h)" :render-header="metricHeader" min-width="82" align="right">
                <template slot-scope="{ row }">
                  <span :class="row.scrap_minutes > 0 ? 'bad-text' : 'muted'">{{ row.scrap_minutes ? hours(row.scrap_minutes) : '—' }}</span>
                </template>
              </el-table-column>
              <el-table-column label="未结算(h)" :render-header="metricHeader" min-width="82" align="right">
                <template slot-scope="{ row }">
                  <b :class="row.unsettled_minutes > 0 ? 'warn-text' : 'muted'">{{ hours(row.unsettled_minutes) }}</b>
                </template>
              </el-table-column>
            </template>
            <el-table-column label="操作" width="95" align="center">
              <template slot-scope="{ row }">
                <el-button type="text" size="small" class="action-btn-green" icon="el-icon-connection" @click="showBatch(row.work_order_no)">查看去向</el-button>
              </template>
            </el-table-column>
          </el-table>

          <div class="pager">
            <el-pagination
              background
              layout="total, sizes, prev, pager, next, jumper"
              :total="woTotal"
              :page-size="woPerPage"
              :page-sizes="[10, 20, 50]"
              :current-page.sync="woPage"
              @current-change="loadWos"
              @size-change="onWoSizeChange"
            />
          </div>
        </el-tab-pane>

        <!-- ==================== Tab 4: 订单统计 ==================== -->
        <el-tab-pane name="orders">
          <span slot="label" class="tab-label-wrap">
            <i class="el-icon-tickets" />
            <span>订单统计</span>
            <span v-if="total" class="tab-count-pill">{{ total }}</span>
          </span>

          <!-- 当前页订单统计概览卡 -->
          <div class="perf-kpi-grid">
            <div class="perf-kpi-card" :class="{ 'is-active-filter': orderStatusFilter === '' }" @click="orderStatusFilter = ''">
              <div class="kpi-title">关联生产/发货订单总数</div>
              <div class="kpi-value">{{ total }} <small>单</small></div>
              <div class="kpi-desc">当前页展示 {{ filteredOrders.length }} 单（点击显示全部）</div>
            </div>
            <div class="perf-kpi-card is-green" :class="{ 'is-active-filter': orderStatusFilter === 'settleable' }" @click="orderStatusFilter = orderStatusFilter === 'settleable' ? '' : 'settleable'">
              <div class="kpi-title">本页可结算</div>
              <div class="kpi-value">{{ orderPageSummary.settleableCount }} <small>单</small></div>
              <div class="kpi-desc">{{ policy.settlement_trigger_label || '已满足结算条件' }}</div>
            </div>
            <div class="perf-kpi-card is-amber" :class="{ 'is-active-filter': orderStatusFilter === 'estimated' }" @click="orderStatusFilter = orderStatusFilter === 'estimated' ? '' : 'estimated'">
              <div class="kpi-title">本页暂不可结算</div>
              <div class="kpi-value">{{ orderPageSummary.estimatedCount }} <small>单</small></div>
              <div class="kpi-desc">未达结算条件或提成待配置</div>
            </div>
            <div class="perf-kpi-card">
              <div class="kpi-title">本页订单归集总工时</div>
              <div class="kpi-value">{{ hours(orderPageSummary.totalMinutes) }} <small>小时</small></div>
              <div class="kpi-desc">含订单工单、半成品与备货整机</div>
            </div>
          </div>

          <div class="perf-toolbar">
            <div class="toolbar-left">
              <el-input
                v-model="keyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="搜索订单号 / 客户名称"
                style="width: 240px"
                @keyup.enter.native="search"
                @clear="search"
              />
              <el-select v-model="orderStatusFilter" size="small" placeholder="本页状态筛选" clearable style="width: 170px">
                <el-option label="全部状态" value="" />
                <el-option label="可结算" value="settleable" />
                <el-option label="暂不可结算" value="estimated" />
                <el-option label="含待处理提醒" value="issues" />
              </el-select>
              <el-button size="small" type="success" class="btn-theme-create" icon="el-icon-search" @click="search">查询</el-button>
              <el-button size="small" icon="el-icon-refresh-left" @click="resetOrderFilter">重置</el-button>
            </div>
          </div>

          <el-table
            ref="ordersTable"
            v-loading="loading"
            :data="filteredOrders"
            size="small"
            border
            stripe
            highlight-current-row
            class="perf-table clickable"
            @row-click="openOrder"
          >
            <template v-if="compact">
              <el-table-column key="order-summary" label="订单 / 客户" min-width="144">
                <template slot-scope="{ row }">
                  <div class="mono-bold">{{ row.sales_order_no }}</div>
                  <div>{{ row.customer_name }}</div>
                  <div>{{ row.order_date }}</div>
                </template>
              </el-table-column>
              <el-table-column key="order-status" label="结算状态 / 提醒" min-width="112">
                <template slot-scope="{ row }">
                  <div>{{ row.status_label }}</div>
                  <div v-if="row.issue_count" class="warn-text">待处理 {{ row.issue_count }} 项</div>
                </template>
              </el-table-column>
              <el-table-column key="order-amount" label="金额 / 提成" min-width="120" align="right">
                <template slot-scope="{ row }">
                  <div>{{ moneySymbol(row.goods_amount) }}</div>
                  <b class="ok-text">{{ moneySymbol(row.performance_amount) }}</b>
                </template>
              </el-table-column>
              <el-table-column key="order-hours" label="工时（小时） / 参与" min-width="128">
                <template slot-scope="{ row }">
                  <div>正常 {{ hours(row.labor_minutes) }}</div>
                  <div>返工 {{ hours(row.rework_minutes) }}</div>
                  <div>{{ row.employee_count }} 人</div>
                </template>
              </el-table-column>
            </template>
            <template v-else>
              <el-table-column prop="sales_order_no" label="订单号" min-width="139" fixed="left">
                <template slot-scope="{ row }">
                  <span class="mono-bold">{{ row.sales_order_no }}</span>
                </template>
              </el-table-column>
              <el-table-column prop="customer_name" label="客户名称" min-width="120" />
              <el-table-column prop="order_date" label="下单日期" min-width="96">
                <template slot-scope="{ row }">{{ row.order_date || '—' }}</template>
              </el-table-column>
              <el-table-column label="结算状态" min-width="113" align="center">
                <template slot-scope="{ row }">
                  <el-tag size="mini" :type="row.status === 'settleable' ? 'success' : 'warning'" effect="plain" disable-transitions>
                    {{ row.status_label }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column label="商品金额" min-width="90" align="right">
                <template slot-scope="{ row }">{{ moneySymbol(row.goods_amount) }}</template>
              </el-table-column>
              <el-table-column label="已产生提成" min-width="79" align="right">
                <template slot-scope="{ row }"><b class="ok-text">{{ moneySymbol(row.performance_amount) }}</b></template>
              </el-table-column>
              <el-table-column label="工时（小时）" :render-header="metricHeader" min-width="76" align="right">
                <template slot-scope="{ row }">{{ hours(row.labor_minutes) }}</template>
              </el-table-column>
              <el-table-column label="返工工时" min-width="65" align="right">
                <template slot-scope="{ row }"><span :class="row.rework_minutes > 0 ? 'bad-text' : 'muted'">{{ row.rework_minutes ? hours(row.rework_minutes) : '—' }}</span></template>
              </el-table-column>
              <el-table-column prop="employee_count" label="参与人数" min-width="60" align="right">
                <template slot-scope="{ row }">{{ row.employee_count }} 人</template>
              </el-table-column>
              <el-table-column label="待处理提醒" min-width="78" align="center">
                <template slot-scope="{ row }">
                  <el-tag v-if="row.issue_count" size="mini" type="warning" effect="plain">{{ row.issue_count }} 项</el-tag>
                  <span v-else class="muted">—</span>
                </template>
              </el-table-column>
            </template>
            <el-table-column label="操作" width="80" fixed="right" align="center">
              <template slot-scope="{ row }">
                <el-button type="text" size="small" class="action-btn-green" icon="el-icon-view" title="提成与工时明细" @click.stop="openOrder(row)">
                  明细
                </el-button>
              </template>
            </el-table-column>
          </el-table>

          <div class="pager">
            <el-pagination
              background
              layout="total, sizes, prev, pager, next, jumper"
              :total="total"
              :page-size="orderPerPage"
              :page-sizes="[10, 20, 30]"
              :current-page.sync="page"
              @current-change="loadOrders"
              @size-change="onOrderSizeChange"
            />
          </div>
        </el-tab-pane>

        <!-- ==================== Tab 5: 备货/开料批次去向 ==================== -->
        <el-tab-pane name="batch">
          <span slot="label" class="tab-label-wrap">
            <i class="el-icon-connection" />
            <span>备货/开料批次去向</span>
          </span>

          <div class="perf-toolbar">
            <div class="toolbar-left">
              <el-input
                v-model="batchNo"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                placeholder="输入工单号（= 库存批次号）或开料记录号 MCR…"
                style="width: 290px"
                @keyup.enter.native="loadBatch"
              />
              <el-button size="small" type="success" class="btn-theme-create" icon="el-icon-search" :loading="batchLoading" @click="loadBatch">查询去向</el-button>
              <el-button v-if="batch" size="small" icon="el-icon-refresh-left" @click="clearBatch">清空结果</el-button>
            </div>
          </div>

          <!-- 快捷选择近期工单/开料批次 -->
          <div v-if="wos.length" class="quick-batch-bar">
            <span class="quick-batch-label"><i class="el-icon-collection-tag" /> 快捷选择工单/开料批次：</span>
            <el-tag
              v-for="item in wos.slice(0, 8)"
              :key="item.work_order_no"
              size="small"
              :type="batch && batch.work_order && batch.work_order.work_order_no === item.work_order_no ? 'success' : 'info'"
              :effect="batch && batch.work_order && batch.work_order.work_order_no === item.work_order_no ? 'dark' : 'plain'"
              class="quick-batch-tag"
              @click="showBatch(item.work_order_no)"
            >
              {{ item.work_order_no }} · {{ item.item_name }}
            </el-tag>
          </div>

          <template v-if="batch && batch.work_order">
            <div class="batch-overview-grid">
              <div class="batch-overview-cell">
                <div class="cell-label">工单 / 批次单号</div>
                <div class="cell-main">
                  <span class="mono-bold">{{ batch.work_order.work_order_no }}</span>
                  <el-tag size="mini" :type="statusType(batch.work_order.status_label)" effect="plain" style="margin-left: 6px">
                    {{ batch.work_order.status_label }}
                  </el-tag>
                </div>
                <div class="cell-sub">{{ batch.work_order.source_label }} · {{ batch.work_order.item_name }}</div>
              </div>
              <div class="batch-overview-cell">
                <div class="cell-label">产出与出库进度（{{ batch.work_order.unit_name }}）</div>
                <div class="cell-main">
                  产出 <b>{{ batch.work_order.output_qty }}</b> ·
                  <span class="ok-text">已出库 {{ batch.work_order.shipped_qty }}</span>
                </div>
                <div class="cell-sub">
                  <span class="warn-text">未出库 {{ batch.work_order.pending_qty }} {{ batch.work_order.unit_name }}</span>
                  <span v-if="batch.work_order.scrapped_qty" class="bad-text"> · 报废 {{ batch.work_order.scrapped_qty }} 件</span>
                </div>
              </div>
              <div class="batch-overview-cell">
                <div class="cell-label">整批总工时 / 单件工时</div>
                <div class="cell-main">{{ hours(batch.work_order.labor_minutes) }} 小时</div>
                <div class="cell-sub">
                  <template v-if="batch.work_order.labor_minutes_per_unit !== null">
                    每{{ batch.work_order.unit_name || '件' }}：{{ batch.work_order.kind === 'cut' ? batch.work_order.labor_minutes_per_unit + ' 分钟' : hours(batch.work_order.labor_minutes_per_unit) + ' 小时' }}
                  </template>
                  <template v-else>—</template>
                </div>
              </div>
              <div class="batch-overview-cell is-green">
                <div class="cell-label">已结算 / 未结算工时</div>
                <div class="cell-main">
                  <span class="ok-text">已结 {{ hours(batch.work_order.settled_minutes) }}h</span> ·
                  <span class="warn-text">未结 {{ hours(batch.work_order.unsettled_minutes) }}h</span>
                </div>
                <div class="cell-sub">
                  <span v-if="batch.work_order.scrapped_qty" class="bad-text">报废工时 {{ hours(batch.work_order.scrap_minutes) }}h（单列不摊合格品）</span>
                  <span v-else>随产品或所装整机出库按比例结算</span>
                </div>
              </div>
            </div>

            <el-table ref="batchTable" :data="batch.usage" size="small" border empty-text="这批还没有被领用或发货" class="perf-table">
              <el-table-column prop="type_label" label="去向类型" min-width="118" />
              <el-table-column label="去向工单 / 发货单" min-width="124">
                <template slot-scope="{ row }">
                  <router-link v-if="row.target_work_order_id" :to="`/production/work-orders/${row.target_work_order_id}`" class="wo-link">{{ row.target }}</router-link>
                  <span v-else class="mono-bold">{{ row.target }}</span>
                </template>
              </el-table-column>
              <el-table-column label="关联订单" min-width="127">
                <template slot-scope="{ row }">
                  <span v-if="row.sales_order_no" class="document-no">{{ row.sales_order_no }}</span><template v-else>{{ row.type === 'consumed' ? '备货（未关联订单）' : '—' }}</template>
                </template>
              </el-table-column>
              <el-table-column prop="qty" label="数量" min-width="50" align="right" />
              <el-table-column label="出库结算情况" min-width="124">
                <template slot-scope="{ row }">
                  <el-tag size="mini" :type="row.shipped ? 'success' : (row.shipped_qty > 0 ? 'warning' : 'info')" effect="plain">
                    {{ row.status_label }}
                  </el-tag>
                  <span v-if="row.date" class="muted"> {{ row.date }}</span>
                  <span v-if="row.type === 'consumed' && row.shipped_qty > 0 && row.pending_qty > 0" class="muted">
                    （已出 {{ row.shipped_qty }}，待出 {{ row.pending_qty }}）
                  </span>
                </template>
              </el-table-column>
              <el-table-column label="对应工时（小时）" min-width="110" align="right">
                <template slot-scope="{ row }"><b>{{ hours(row.labor_minutes) }}</b></template>
              </el-table-column>
            </el-table>
          </template>

          <el-empty
            v-else
            :description="wos.length > 0 ? '请输入工单号或开料记录号，或点击上方快捷标签查看产出去向' : '请输入工单号或开料记录号查询产出去向'"
            :image-size="90"
          />
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- ==================== 订单提成与工时明细弹窗（替代原侧滑抽屉） ==================== -->
    <el-dialog
      :visible.sync="drawer"
      :title="detail ? `订单 ${detail.order.sales_order_no} · 提成与工时核算明细` : '订单提成与工时核算明细'"
      width="min(1080px, calc(100vw - 32px))"
      top="4vh"
      custom-class="master-style-dialog perf-order-dialog"
      :close-on-click-modal="false"
      append-to-body
    >
      <div v-loading="detailLoading" class="detail-dialog-body">
        <template v-if="detail">
          <!-- 顶部 5 宫格指标卡 -->
          <div class="dialog-kpi-bar">
            <div class="dialog-kpi-item">
              <div class="d-kpi-label">客户名称 / 订单号</div>
              <div class="d-kpi-val">{{ detail.order.customer_name || '—' }}</div>
              <div class="d-kpi-sub">{{ detail.order.sales_order_no }}</div>
            </div>
            <div class="dialog-kpi-item">
              <div class="d-kpi-label">当前结算状态</div>
              <div class="d-kpi-val">
                <el-tag v-if="isOrderSettled" size="small" type="info" effect="plain">已确认结算</el-tag>
                <el-tag v-else size="small" :type="detail.status === 'settleable' ? 'success' : 'warning'" effect="plain">
                  {{ detail.status_label }}
                </el-tag>
              </div>
              <div class="d-kpi-sub">
                <template v-if="isOrderSettled">{{ detail.share_settlement.settled_by_name || '管理员' }} {{ String(detail.share_settlement.settled_at || '').slice(0, 16) }} 确认</template>
                <template v-else-if="detail.status === 'settleable'">{{ canAdjustOrderShares ? '可调整人员比例后确认结算' : '已满足结算条件' }}</template>
                <template v-else>{{ detail.settlement_trigger_label }}</template>
              </div>
            </div>
            <div class="dialog-kpi-item">
              <div class="d-kpi-label">订单商品折后金额</div>
              <div class="d-kpi-val">{{ orderAmountVisible ? moneySymbol(detail.totals.goods_amount) : '已隐藏' }}</div>
              <div class="d-kpi-sub">
                <span v-if="!orderAmountVisible">当前账号无金额查看权限</span>
                <span v-else-if="detail.order.exchange_rate">业务汇率 {{ detail.order.exchange_rate }}</span>
                <span v-else>提成比例核算基数</span>
              </div>
            </div>
            <div class="dialog-kpi-item is-green">
              <div class="d-kpi-label">已产生提成合计</div>
              <div class="d-kpi-val ok-text">{{ orderAmountVisible ? moneySymbol(detail.totals.performance_amount) : '已隐藏' }}</div>
              <div class="d-kpi-sub">{{ detail.share_settlement && detail.share_settlement.previous_settled ? '累计金额，含已确认部分' : detail.settlement_trigger_label }}</div>
            </div>
            <div class="dialog-kpi-item">
              <div class="d-kpi-label">本单归集总工时</div>
              <div class="d-kpi-val">{{ hours(detail.totals.labor_minutes) }} 小时</div>
              <div class="d-kpi-sub">共 {{ (detail.employees || []).length }} 名员工参与</div>
            </div>
            <div v-if="detail.totals.rework_minutes" class="dialog-kpi-item">
              <div class="d-kpi-label">返工工时（单独列）</div>
              <div class="d-kpi-val bad-text">{{ hours(detail.totals.rework_minutes) }} 小时</div>
              <div class="d-kpi-sub">返工工时不算提成</div>
            </div>
          </div>

          <el-alert
            v-if="isOrderSettled"
            title="当前可结算部分已确认，人员分摊比例已锁定。"
            type="info"
            :closable="false"
            show-icon
            class="issue-alert"
          />
          <el-alert
            v-if="detail.rule"
            :title="[detail.settlement_trigger_label, detail.rule].filter(Boolean).join(' · ')"
            :type="detail.status === 'settleable' || isOrderSettled ? 'info' : 'warning'"
            :closable="false"
            show-icon
            class="issue-alert"
          />
          <el-alert
            v-for="(adj, i) in adjustedOpSummaries"
            :key="'adj-' + i"
            :title="adj"
            type="success"
            :closable="false"
            show-icon
            class="issue-alert"
          />
          <el-alert
            v-if="(detail.block_reasons || []).length"
            title="暂不能结算的原因"
            type="warning"
            :closable="false"
            show-icon
            class="issue-alert"
          >
            <div v-for="(text, i) in detail.block_reasons" :key="'b' + i" class="block-reason-item">{{ text }}</div>
          </el-alert>
          <el-alert
            v-for="(text, i) in detail.issues"
            :key="'i' + i"
            :title="text"
            type="warning"
            :closable="false"
            show-icon
            class="issue-alert"
          />

          <div class="dialog-sec-head">
            <span class="sec-bar" />
            <span class="sec-txt">按人汇总（共 {{ (detail.employees || []).length }} 人）</span>
          </div>
          <el-table :data="detail.employees" size="small" border empty-text="还没有报工记录" class="perf-table mb-14">
            <el-table-column prop="employee_name" label="人员姓名" min-width="140">
              <template slot-scope="{ row }"><b>{{ row.employee_name }}</b></template>
            </el-table-column>
            <el-table-column prop="operations" label="参与工序数" width="120" align="right" />
            <el-table-column label="本单工时（小时）" width="150" align="right">
              <template slot-scope="{ row }">{{ hours(row.labor_minutes) }}</template>
            </el-table-column>
            <el-table-column v-if="orderAmountVisible" label="应得提成" width="150" align="right">
              <template slot-scope="{ row }"><b class="ok-text">{{ moneySymbol(row.performance_amount) }}</b></template>
            </el-table-column>
            <el-table-column label="返工工时（小时）" width="140" align="right">
              <template slot-scope="{ row }"><span :class="row.rework_minutes > 0 ? 'bad-text' : 'muted'">{{ row.rework_minutes ? hours(row.rework_minutes) : '—' }}</span></template>
            </el-table-column>
          </el-table>

          <div class="dialog-sec-head">
            <span class="sec-bar" />
            <span class="sec-txt">按订单商品行追溯（整机工单、库存半成品与发货作业明细）</span>
          </div>
          <div v-for="line in detail.lines" :key="line.sales_order_line_id" class="line-box">
            <div class="line-head">
              <div class="line-head-left">
                <span class="line-badge">订单商品</span>
                <b>{{ line.product_name || line.item_name }}</b>
                <span v-if="line.sku_name" class="muted">· {{ line.sku_name }}</span>
              </div>
              <div class="line-head-right">
                <span>数量：<b>{{ line.qty }}</b></span>
                <span v-if="orderAmountVisible">金额：<b>{{ moneySymbol(line.amount) }}</b></span>
                <span class="ok-text">已出库：<b>{{ line.shipped_qty }}</b></span>
                <span v-if="line.pending_qty > 0" class="warn-text">未出库：<b>{{ line.pending_qty }}</b></span>
                <span v-if="line.returned_qty > 0" class="bad-text">退货：<b>{{ line.returned_qty }}</b>（仅记录）</span>
              </div>
            </div>

            <el-table :data="line.detail_rows || []" size="mini" border :row-class-name="rowClass" class="perf-table order-line-table">
              <el-table-column label="来源工单 / 工序" min-width="184">
                <template slot-scope="{ row }">
                  <div v-if="row.kind === 'wo'" :style="{ paddingLeft: Math.min(row.level, 4) * 12 + 'px' }">
                    <i :class="row.level ? 'el-icon-share' : 'el-icon-s-order'" />
                    <router-link v-if="row.work_order_id" :to="`/production/work-orders/${row.work_order_id}`" class="wo-link" style="margin-left: 4px">
                      {{ row.work_order_no }}
                    </router-link>
                    <span v-else style="margin-left: 4px">{{ row.batch_no || '无批次' }}</span>
                    <el-tag type="info" size="mini" effect="plain" class="tag">{{ row.source_label }}</el-tag>
                    <span class="muted">{{ row.item_name }}</span>
                  </div>
                  <div v-else-if="row.kind === 'note'" :style="{ paddingLeft: Math.min(row.level + 1, 5) * 12 + 'px' }" class="note">{{ detailRowText(row) }}</div>
                  <div v-else :style="{ paddingLeft: Math.min(row.level + 1, 5) * 12 + 'px' }">
                    <span v-if="row.stage_name" class="perf-stage-label">{{ row.stage_name }}</span>
                    <b>{{ row.operation_name }}</b>
                    <span v-if="row.shipment_no" class="muted document-no">{{ row.shipment_no }}</span>
                  </div>
                </template>
              </el-table-column>
              <el-table-column label="用量/产出" width="90" align="right">
                <template slot-scope="{ row }">
                  <span v-if="row.kind === 'wo' && row.output_qty !== undefined">{{ row.used_qty }} / {{ row.output_qty }}</span>
                  <span v-else-if="row.kind === 'op' && row.pricing_mode === 'fixed_piece_rate' && row.effective_qty != null">{{ row.effective_qty }} 件</span>
                </template>
              </el-table-column>
              <el-table-column label="计酬方式" width="128" align="right">
                <template slot-scope="{ row }">
                  <span v-if="row.kind === 'op'">{{ operationPrice(row) }}</span>
                </template>
              </el-table-column>
              <el-table-column v-if="orderAmountVisible" label="工序提成" width="96" align="right">
                <template slot-scope="{ row }">
                  <template v-if="row.kind === 'op'">
                    <span v-if="row.estimated_pool && Number(row.performance_pool_amount) > 0" class="warn-text">预计 {{ moneySymbol(row.performance_pool_amount) }}</span>
                    <b v-else class="ok-text">{{ moneySymbol(row.performance_pool_amount) }}</b>
                  </template>
                </template>
              </el-table-column>
              <el-table-column label="本单/批次工时(h)" width="126" align="right">
                <template slot-scope="{ row }">
                  <span v-if="row.kind === 'op'">{{ hours(row.labor_minutes) }} / {{ hours(row.labor_minutes_total) }}</span>
                </template>
              </el-table-column>
              <el-table-column :label="orderAmountVisible ? '分到人（份额 · 提成 · 工时）' : '分到人（份额 · 工时）'" min-width="204">
                <template slot-scope="{ row }">
                  <span v-if="row.kind === 'op'">
                    <span v-for="e in row.employees" :key="e.employee_legacy_id" class="emp">
                      <b>{{ e.employee_name }}</b>
                      <template v-if="e.share_eligible === false"><span class="muted">（已移出，仅记工时）</span></template>
                      <template v-else>
                        {{ pct(e.share_ratio) }}
                        <b v-if="orderAmountVisible && e.performance_amount != null" class="ok-text">{{ moneySymbol(e.performance_amount) }}</b>
                      </template>
                      · {{ hours(e.labor_minutes) }}h
                    </span>
                    <span v-if="!row.employees.length" class="muted">还没有报工</span>
                    <el-tag
                      v-if="row.employees.length"
                      size="mini"
                      :type="row.share_mode === 'adjusted' ? 'success' : 'info'"
                      effect="plain"
                      class="tag"
                    >
                      {{ shareModeLabel(row) }}
                    </el-tag>
                    <el-button
                      v-if="canAdjustOrderShares && row.share_adjustable && row.share_source"
                      type="text"
                      size="mini"
                      class="action-btn-green adjust-inline-btn"
                      @click="openAdjustDialog(row, line)"
                    >调整比例</el-button>
                    <div v-if="row.rework_employees && row.rework_employees.length" class="bad-text">
                      返工（不算提成）：<span v-for="e in row.rework_employees" :key="'r' + e.employee_legacy_id" class="emp">{{ e.employee_name }} {{ hours(e.rework_minutes) }}h</span>
                    </div>
                  </span>
                </template>
              </el-table-column>
            </el-table>
          </div>
          <sales-order-change-labor :order-id="detail.order.id" :initial-result="detail.change_labor" :loader="loadOrderChangeLabor" />
        </template>
      </div>

      <span slot="footer" class="dialog-footer perf-order-footer">
        <span class="footer-left-hint">
          <template v-if="detail && isOrderSettled">
            已确认结算：{{ detail.share_settlement.settled_by_name || '管理员' }} {{ String(detail.share_settlement.settled_at || '').slice(0, 16) }}
          </template>
          <template v-else-if="detail && canAdjustOrderShares">
            确认后，本次结算的人员比例将锁定
          </template>
        </span>
        <span class="footer-right-actions">
          <el-button size="small" @click="drawer = false">关 闭</el-button>
          <el-button
            v-if="detail && canAdjustOrderShares"
            size="small"
            type="success"
            class="btn-theme-create"
            icon="el-icon-lock"
            @click="settleDialog.open = true"
          >确认结算</el-button>
        </span>
      </span>
    </el-dialog>

    <!-- 调整提成比例弹窗（对应 O03/O04） -->
    <el-dialog
      :visible.sync="adjustDialog.open"
      :title="adjustDialog.title || '调整提成比例'"
      width="780px"
      top="6vh"
      custom-class="master-style-dialog"
      :close-on-click-modal="false"
      append-to-body
    >
      <div v-if="adjustDialog.row" class="adjust-dlg-body">
        <div class="adjust-kpi-grid">
          <div class="dialog-kpi-item">
            <div class="d-kpi-label">订单 / 商品</div>
            <div class="d-kpi-val">{{ detail && detail.order ? detail.order.sales_order_no : '—' }}</div>
            <div class="d-kpi-sub">{{ adjustDialog.itemName || '—' }}</div>
          </div>
          <div class="dialog-kpi-item is-green">
            <div class="d-kpi-label">本道工序提成</div>
            <div class="d-kpi-val ok-text">{{ orderAmountVisible ? moneySymbol(adjustDialog.row.performance_pool_amount) : '已隐藏' }}</div>
            <div class="d-kpi-sub">{{ operationPrice(adjustDialog.row) }}</div>
          </div>
          <div class="dialog-kpi-item">
            <div class="d-kpi-label">分摊规则</div>
            <div class="d-kpi-val">{{ adjustRuleSummary }}</div>
            <div class="d-kpi-sub">{{ adjustDialog.hasFixedOwner ? '负责人比例按规则锁定，不能修改' : '未设固定规则，所有有效参与人均可调整' }}</div>
          </div>
        </div>

        <el-table :data="adjustDialog.rows" size="small" border class="perf-table">
          <el-table-column prop="employee_name" label="人员" min-width="110">
            <template slot-scope="{ row }"><b>{{ row.employee_name }}</b></template>
          </el-table-column>
          <el-table-column label="角色" width="90" align="center">
            <template slot-scope="{ row }">
              <el-tag size="mini" :type="row.is_owner ? 'success' : 'info'" effect="plain">
                {{ row.is_owner ? '负责人' : '协同' }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="规则比例" width="95" align="right">
            <template slot-scope="{ row }">{{ row.system_percent }}%</template>
          </el-table-column>
          <el-table-column label="调整后比例" width="165" align="right">
            <template slot-scope="{ row }">
              <el-input
                v-model="row.percent"
                size="mini"
                :disabled="row.locked || adjustDialog.saving"
                :class="{ 'is-input-error': !row.locked && adjustValidationError }"
                style="width: 120px"
              >
                <template slot="append">%</template>
              </el-input>
            </template>
          </el-table-column>
          <el-table-column v-if="orderAmountVisible" label="预计提成金额" width="120" align="right">
            <template slot-scope="{ row }">
              <b class="ok-text">{{ adjustPreviewMoney(row) }}</b>
            </template>
          </el-table-column>
          <el-table-column label="本单工时" width="90" align="right">
            <template slot-scope="{ row }">{{ hours(row.labor_minutes) }}h</template>
          </el-table-column>
        </el-table>

        <div class="adjust-summary-bar">
          <div>
            <span class="muted">{{ adjustDialog.hasFixedOwner ? `协同人合计（应为 ${adjustExpectedCollabPct}%）：` : '全部参与人合计（应为 100%）：' }}</span>
            <b :class="adjustValidationError ? 'bad-text' : 'ok-text'">{{ adjustActualEditablePct }}%</b>
            <span v-if="adjustValidationError" class="bad-text" style="margin-left: 10px">{{ adjustValidationError }}</span>
          </div>
          <el-button type="text" size="mini" class="action-btn-green" :disabled="adjustDialog.saving" @click="resetAdjustToRule">
            恢复规则比例
          </el-button>
        </div>

        <div class="adjust-reason-box">
          <div class="adjust-reason-label is-req">调整原因</div>
          <el-input
            v-model="adjustDialog.reason"
            type="textarea"
            :rows="2"
            maxlength="500"
            placeholder="请说明调整人员比例的原因（必填）"
            :disabled="adjustDialog.saving"
          />
        </div>

        <div class="adjust-hist-note">
          <template v-if="adjustDialog.row.share_adjustment">
            上次调整：{{ adjustDialog.row.share_adjustment.adjusted_by_name || '管理员' }} 于 {{ String(adjustDialog.row.share_adjustment.adjusted_at || '').slice(0, 16) }}（第 {{ adjustDialog.row.share_adjustment.version_no }} 版），原因：{{ adjustDialog.row.share_adjustment.reason }}
          </template>
          <template v-else>
            本道工序还没有调整过。保存后保留系统原算比例和调整记录，确认结算前可再次调整。
          </template>
        </div>
      </div>
      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="adjustDialog.saving" @click="adjustDialog.open = false">取消</el-button>
        <el-button
          size="small"
          type="success"
          class="btn-theme-create"
          :loading="adjustDialog.saving"
          :disabled="Boolean(adjustValidationError) || !adjustDialog.reason.trim()"
          @click="submitAdjustShares"
        >保存调整</el-button>
      </span>
    </el-dialog>

    <!-- 确认提成结算弹窗（对应 O06） -->
    <el-dialog
      :visible.sync="settleDialog.open"
      title="确认提成结算"
      width="480px"
      custom-class="master-style-dialog"
      :close-on-click-modal="false"
      append-to-body
    >
      <div v-if="detail" class="settle-dlg-body">
        <p class="settle-line">
          订单 <b>{{ detail.order.sales_order_no }}</b><template v-if="orderAmountVisible"> 累计提成 <b class="ok-text">{{ moneySymbol(detail.totals.performance_amount) }}</b></template>，共 <b>{{ (detail.employees || []).length }}</b> 人。
        </p>
        <p v-if="adjustedOpNames.length" class="settle-sub">
          其中 {{ adjustedOpNames.length }} 道工序已人工调整比例（{{ adjustedOpNames.join('、') }}）。
        </p>
        <p v-else class="settle-sub">
          本次未调整人员比例。
        </p>
        <el-alert
          type="warning"
          :closable="false"
          show-icon
          :title="(detail.settlement_trigger_label || '确认结算') + '。本次确认的人员比例将锁定，后续修改规则不影响已确认部分。'"
        />
      </div>
      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="settleDialog.saving" @click="settleDialog.open = false">取消</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="settleDialog.saving" @click="submitSettleOrder">
          确认结算
        </el-button>
      </span>
    </el-dialog>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { listPerformanceOrders, getPerformanceOrder, getPerformanceBatch, getPerformanceMonth, getPerformanceProduction, listPerformanceWorkOrders, adjustOrderPerformanceShare, settleOrderPerformanceShare } from '../../../api/erp/production'
import { pricingText } from '@/utils/performance-pricing'
import SalesOrderChangeLabor from '@/components/sales/SalesOrderChangeLabor.vue'

const isCompact = () => window.innerWidth <= 1320

const currentMonth = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

const TAB_LABELS = {
  month: '月度结算台账',
  production: '本月生产明细',
  wos: '工时去向（按工单）',
  orders: '订单提成与工时统计',
  batch: '备货/开料批次去向',
}

export default {
  mixins: [createTabRefreshMixin(function () {
    if (this.tab === 'month' && !this.monthLoading) this.loadMonth({ preserveView: true })
    if (this.tab === 'production' && !this.prodLoading) this.loadProduction({ preserveView: true })
    if (this.tab === 'wos' && !this.woLoading) this.loadWos()
    if (this.tab === 'orders' && !this.loading) this.loadOrders()
    if (this.tab === 'batch' && !this.batchLoading && this.batchNo?.trim()) this.loadBatch()
  })],
  name: 'ProductionPerformanceStats',
  components: { SalesOrderChangeLabor },
  data() {
    const month = currentMonth()
    return {
      tab: 'month',
      month,
      compact: isCompact(),
      stages: [],
      monthStage: '',
      prodStage: '',
      woStage: '',
      prodRequest: 0,
      woRequest: 0,
      monthKeyword: '',
      monthData: null,
      monthLoading: false,
      monthError: '',
      monthRequest: 0,
      monthExpandedKeys: [],
      prodData: null,
      prodLoading: false,
      prodKind: '',
      prodKeyword: '',
      prodExpandedKeys: [],
      wos: [],
      woTotal: 0,
      woPage: 1,
      woPerPage: 10,
      woKeyword: '',
      onlyUnsettled: true,
      woLoading: false,
      woSummary: null,
      woLoaded: false,
      keyword: '',
      orderStatusFilter: '',
      orders: [],
      orderPolicy: {},
      total: 0,
      page: 1,
      orderPerPage: 10,
      loading: false,
      drawer: false,
      detail: null,
      detailLoading: false,
      batchNo: '',
      batch: null,
      batchLoading: false,
      adjustDialog: { open: false, saving: false, title: '', itemName: '', row: null, hasFixedOwner: false, ownerPct: 0, rows: [], reason: '' },
      settleDialog: { open: false, saving: false },
    }
  },
  computed: {
    policy() {
      return this.tab === 'month' && this.monthData ? this.monthData : this.orderPolicy
    },
    orderAmountVisible() {
      return this.detail?.amount_visible === true
    },
    isOrderSettled() {
      return Boolean(this.detail && this.detail.share_settlement && this.detail.share_settlement.settled)
    },
    canAdjustOrderShares() {
      return Boolean(
        this.detail &&
        this.detail.status === 'settleable' &&
        !this.isOrderSettled &&
        this.detail.permissions &&
        this.detail.permissions.adjust_shares
      )
    },
    allDetailOperationRows() {
      return this.detail?.operation_rows || []
    },
    adjustedOpNames() {
      return this.allDetailOperationRows.filter(op => op.share_mode === 'adjusted').map(op => op.shipment_no ? `${op.operation_name}（${op.shipment_no}）` : op.operation_name)
    },
    adjustedOpSummaries() {
      if (this.isOrderSettled) return []
      return this.allDetailOperationRows.filter(op => op.share_mode === 'adjusted' && op.share_adjustment).map(op => {
        const title = op.shipment_no ? `${op.operation_name}（${op.shipment_no}）` : op.operation_name
        const who = op.share_adjustment.adjusted_by_name || '管理员'
        return `${title} 已由 ${who} 调整人员比例。原因：${op.share_adjustment.reason}`
      })
    },
    adjustRuleSummary() {
      if (this.adjustDialog.row?.rule_share_mode === 'labor_minutes') return '按实际工时分摊'
      if (!this.adjustDialog.hasFixedOwner) return '全部参与人平分'
      return `负责人 ${this.adjustDialog.ownerPct}% · 其余平分`
    },
    adjustExpectedCollabPct() {
      return (10000 - (this.adjustDialog.hasFixedOwner ? this.adjustDialog.row.adjustment_policy.owner_basis_points : 0)) / 100
    },
    adjustActualEditablePct() {
      const editable = (this.adjustDialog.rows || []).filter(r => !r.locked)
      const sum = editable.reduce((acc, r) => acc + (Number(r.percent) || 0), 0)
      return Number(sum.toFixed(2))
    },
    adjustValidationError() {
      const rows = this.adjustDialog.rows || []
      if (!rows.length) return ''
      for (const r of rows) {
        if (r.locked) continue
        const text = String(r.percent ?? '').trim()
        if (!text || !/^\d+(\.\d{1,2})?$/.test(text)) return '请为每位协同人填写 0 到 100 的数字（最多 2 位小数）'
        const val = Number(text)
        if (!Number.isFinite(val) || val < 0 || val > 100) return '个人比例必须在 0% 到 100% 之间'
      }
      const totalScaled = rows.reduce((acc, r) => acc + (r.locked ? this.adjustDialog.row.adjustment_policy.owner_basis_points : Math.round(Number(r.percent || 0) * 100)), 0)
      if (totalScaled !== 10000) {
        const diff = Number(((totalScaled - 10000) / 100).toFixed(2))
        const label = this.adjustDialog.hasFixedOwner ? `协同人比例合计必须等于 ${this.adjustExpectedCollabPct}%` : '所有参与人比例合计必须等于 100%'
        return `${label}，当前${diff > 0 ? '多了 ' + diff : '少了 ' + Math.abs(diff)}%`
      }
      return ''
    },
    adjustedShares() {
      const { rows, row } = this.adjustDialog
      if (!row || this.adjustValidationError) return []
      // 既有负责人占比可能精确到小数点后 8 位。锁定值不按展示基点取整，差额由末位有效协同人承接。
      const units = rows.map(person => person.locked
        ? Math.round(Number(row.owner_share_ratio) * 100000000)
        : Math.round(Number(person.percent) * 100) * 10000)
      const difference = 100000000 - units.reduce((sum, n) => sum + n, 0)
      for (let i = units.length - 1; difference && i >= 0; i--) {
        if (rows[i].locked || units[i] + difference < 0) continue
        units[i] += difference
        break
      }
      return rows.map((r, i) => ({ employee_legacy_id: r.employee_legacy_id, share_ratio: (units[i] / 100000000).toFixed(8) }))
    },
    activeTabLabel() {
      return TAB_LABELS[this.tab] || '提成与工时统计'
    },
    filteredMonthEmployees() {
      const list = (this.monthData && this.monthData.employees) || []
      const kw = (this.monthKeyword || '').trim().toLowerCase()
      if (!kw) return list
      return list.filter(emp => {
        if ((emp.employee_name || '').toLowerCase().includes(kw)) return true
        return (emp.rows || []).some(r =>
          (r.work_order_no || '').toLowerCase().includes(kw) ||
          (r.item_name || '').toLowerCase().includes(kw)
        )
      })
    },
    monthAllExpanded() {
      const list = this.filteredMonthEmployees
      return list.length > 0 && list.every(e => this.monthExpandedKeys.includes(e.employee_legacy_id))
    },
    prodPeople() {
      const kw = (this.prodKeyword || '').trim().toLowerCase()
      const list = (this.prodData && this.prodData.employees) || []
      if (!kw) return list
      return list.filter(emp => {
        if ((emp.employee_name || '').toLowerCase().includes(kw)) return true
        return (emp.rows || []).some(r =>
          (r.work_order_no || '').toLowerCase().includes(kw) ||
          (r.item_name || '').toLowerCase().includes(kw)
        )
      })
    },
    prodAllExpanded() {
      const list = this.prodPeople
      return list.length > 0 && list.every(e => this.prodExpandedKeys.includes(e.employee_legacy_id))
    },
    prodSummary() {
      const list = this.prodPeople
      let finishedUnits = 0
      let semiUnits = 0
      let cutPieces = 0
      let monthMinutes = 0
      list.forEach(emp => {
        finishedUnits += Number(emp.finished_units || 0)
        semiUnits += Number(emp.semi_units || 0)
        cutPieces += Number(emp.cut_pieces || 0)
        monthMinutes += Number(emp.month_minutes || 0)
      })
      return {
        finishedUnits: this.qty(finishedUnits),
        semiUnits: this.qty(semiUnits),
        cutPieces: this.qty(cutPieces),
        monthMinutes: Math.round(monthMinutes * 10) / 10,
      }
    },
    filteredOrders() {
      const list = this.orders || []
      if (!this.orderStatusFilter) return list
      if (this.orderStatusFilter === 'settleable') return list.filter(r => r.status === 'settleable')
      if (this.orderStatusFilter === 'estimated') return list.filter(r => r.status !== 'settleable')
      if (this.orderStatusFilter === 'issues') return list.filter(r => Number(r.issue_count || 0) > 0)
      return list
    },
    orderPageSummary() {
      const list = this.orders || []
      let settleableCount = 0
      let estimatedCount = 0
      let totalMinutes = 0
      list.forEach(r => {
        if (r.status === 'settleable') settleableCount += 1
        else estimatedCount += 1
        totalMinutes += Number(r.labor_minutes || 0)
      })
      return { settleableCount, estimatedCount, totalMinutes }
    },
  },
  watch: {
    tab(v) {
      this.layoutVisibleTables()
      if (v === 'wos' && !this.woLoaded) this.loadWos()
      if (v === 'production' && (!this.prodData || this.prodData.month !== this.month)) this.loadProduction()
      if (v === 'month' && (!this.monthData || this.monthData.month !== this.month)) this.loadMonth()
    },
  },
  created() {
    const q = this.$route.query || {}
    if (q.wo) {
      this.tab = 'batch'
      this.batchNo = String(q.wo)
      this.loadBatch()
    }
    this.loadMonth()
    this.loadOrders()
  },
  mounted() {
    window.addEventListener('resize', this.updateLayout)
  },
  beforeDestroy() {
    window.removeEventListener('resize', this.updateLayout)
    window.cancelAnimationFrame(this.layoutFrame)
  },
  methods: {
    updateLayout() {
      if (this.layoutFrame) return
      this.layoutFrame = window.requestAnimationFrame(() => {
        this.layoutFrame = null
        this.compact = isCompact()
        this.layoutVisibleTables()
      })
    },
    layoutVisibleTables() {
      // 先让父表的列切换和宽度生效，再按展开单元格的新宽度布局明细。隐藏页签显示时再计算。
      const layout = details => {
        Object.entries(this.$refs).forEach(([name, table]) => {
          if (name.startsWith('detail-') === details && table?.doLayout && table.$el.offsetWidth) table.doLayout()
        })
      }
      this.$nextTick(() => {
        layout(false)
        this.$nextTick(() => layout(true))
      })
    },
    metricHeader(h, { column }) {
      // 保持数字表头和单位各自完整，避免窄列把括号或“小时”拆开。
      const parts = column.label.split(/(?=[（(])| \/ /)
      return h('span', { class: 'metric-heading' }, parts.map(part => h('span', part)))
    },
    operationPrice(row) {
      if (row.pricing_mode === 'mixed') return [...new Set((row.pricing_details || []).map(pricingText))].join('、')
      return pricingText(row)
    },
    shareModeLabel(row) {
      const scope = { global: '全厂', stage: '阶段', operation: '工序' }[row.rule_scope]
      const mode = { owner_ratio_remainder_equal: '负责人固定', equal: '平分', labor_minutes: '按工时' }[row.rule_share_mode]
      const label = mode ? [scope, mode].filter(Boolean).join(' · ') : '按分摊规则'
      return { adjusted: '已人工调整', settled: '已确认结算', labor: '按工时分' }[row.share_mode] || label
    },
    openAdjustDialog(row, line) {
      if (!this.canAdjustOrderShares || !row.share_adjustable || !row.share_source) return
      const policy = row.adjustment_policy
      if (!policy) return this.$message.warning('分成信息尚未加载，请刷新订单详情后重试')
      const ownerPct = policy.has_fixed_owner ? Number((Number(row.owner_share_ratio) * 100).toFixed(6)) : 0
      const rows = policy.rows.map(employee => ({
        ...employee,
        system_percent: String(employee.locked ? ownerPct : employee.system_basis_points / 100),
        percent: String(employee.locked ? ownerPct : employee.basis_points / 100)
      }))
      this.adjustDialog = {
        open: true,
        saving: false,
        title: `调整提成比例 · ${row.operation_name}${row.shipment_no ? '（' + row.shipment_no + '）' : ''}`,
        itemName: (line && (line.product_name || line.item_name)) || '',
        row,
        hasFixedOwner: policy.has_fixed_owner,
        ownerPct,
        rows,
        reason: (row.share_adjustment && row.share_adjustment.reason) || '',
      }
    },
    resetAdjustToRule() {
      this.adjustDialog.rows.forEach(r => {
        r.percent = r.system_percent
      })
    },
    adjustPreviewMoney(person) {
      const pool = this.adjustDialog.row && this.adjustDialog.row.performance_pool_amount
      if (pool === null || pool === undefined) return '—'
      const share = this.adjustedShares.find(item => item.employee_legacy_id === person.employee_legacy_id)
      return share ? '¥' + displayMoney(Number(pool) * Number(share.share_ratio)) : '—'
    },
    async submitAdjustShares() {
      if (!this.detail || !this.adjustDialog.row || this.adjustDialog.saving || this.adjustValidationError) return
      const reason = this.adjustDialog.reason.trim()
      if (!reason) return this.$message.warning('请填写调整原因')
      const source = this.adjustDialog.row.share_source
      const expectedVersion = (this.adjustDialog.row.share_adjustment && this.adjustDialog.row.share_adjustment.version_no) || 0
      const shares = this.adjustedShares
      this.adjustDialog.saving = true
      try {
        await adjustOrderPerformanceShare(this.detail.order.id, {
          source_type: source.type,
          source_id: source.id,
          shares,
          reason,
          expected_version: expectedVersion,
        })
        this.$message.success('提成比例已调整')
        this.adjustDialog.open = false
        await this.reloadOrderDetail()
      } catch (e) {
        this.$message.error(e.userMessage || '比例调整失败')
      } finally {
        this.adjustDialog.saving = false
      }
    },
    async submitSettleOrder() {
      if (!this.detail || this.settleDialog.saving) return
      this.settleDialog.saving = true
      try {
        await settleOrderPerformanceShare(this.detail.order.id)
        this.$message.success('本次提成已确认结算并锁定')
        this.settleDialog.open = false
        await this.reloadOrderDetail()
        this.loadOrders()
        if (this.monthData) this.loadMonth()
      } catch (e) {
        this.$message.error(e.userMessage || '确认结算失败')
      } finally {
        this.settleDialog.saving = false
      }
    },
    async reloadOrderDetail() {
      if (!this.detail || !this.detail.order) return
      this.detailLoading = true
      try {
        const r = await getPerformanceOrder(this.detail.order.id)
        this.detail = r.data.data
      } catch (e) {
        this.$message.error(e.userMessage || '明细刷新失败')
      } finally {
        this.detailLoading = false
      }
    },
    reload() {
      if (this.tab === 'month') return this.loadMonth()
      if (this.tab === 'wos') return this.loadWos()
      if (this.tab === 'production') return this.loadProduction()
      if (this.tab === 'batch') return this.loadBatch()
      if (this.tab === 'orders') return this.loadOrders()
    },
    sourceTagType(label) {
      return label && label.includes('订单') ? 'success' : 'info'
    },
    async loadMonth(options) {
      if (!this.month) return
      const request = ++this.monthRequest
      if (!options?.preserveView || this.monthData?.month !== this.month) this.monthData = null
      this.monthError = ''
      this.monthLoading = true
      try {
        const r = await getPerformanceMonth({ month: this.month, production_stage_id: this.monthStage === '' ? undefined : this.monthStage })
        if (request !== this.monthRequest) return
        const data = r.data.data
        if (!data?.totals || !Array.isArray(data.employees)) throw new Error('月度结算数据不完整')
        this.stages = data.stages || []
        this.monthData = data
        const employees = data.employees
        if (!options?.preserveView) this.monthExpandedKeys = employees.length <= 5 ? employees.map(e => e.employee_legacy_id) : []
      } catch (e) {
        if (request !== this.monthRequest) return
        this.monthData = null
        this.monthError = e.userMessage || '月度结算加载失败，请重试'
      } finally {
        if (request === this.monthRequest) this.monthLoading = false
      }
    },
    resetMonthFilter() {
      this.month = currentMonth()
      this.monthStage = ''
      this.monthKeyword = ''
      this.loadMonth()
    },
    isMonthRowExpanded(row) {
      return this.monthExpandedKeys.includes(row.employee_legacy_id)
    },
    toggleMonthRow(row) {
      const id = row.employee_legacy_id
      const idx = this.monthExpandedKeys.indexOf(id)
      if (idx >= 0) this.monthExpandedKeys.splice(idx, 1)
      else this.monthExpandedKeys.push(id)
    },
    toggleExpandAllMonth() {
      if (this.monthAllExpanded) {
        this.monthExpandedKeys = []
      } else {
        this.monthExpandedKeys = this.filteredMonthEmployees.map(e => e.employee_legacy_id)
      }
    },
    async loadProduction(options) {
      if (!this.month) return
      const request = ++this.prodRequest
      if (!options?.preserveView) this.prodData = null
      this.prodLoading = true
      try {
        const r = await getPerformanceProduction({
          month: this.month, kind: this.prodKind || undefined, production_stage_id: this.prodStage === '' ? undefined : this.prodStage
        })
        if (request !== this.prodRequest) return
        this.stages = r.data.data.stages || []
        this.prodData = r.data.data
        const employees = (this.prodData && this.prodData.employees) || []
        if (!options?.preserveView) this.prodExpandedKeys = employees.length <= 5 ? employees.map(e => e.employee_legacy_id) : []
      } catch (e) {
        if (request === this.prodRequest) this.$message.error(e.userMessage || '生产明细加载失败')
      } finally {
        if (request === this.prodRequest) this.prodLoading = false
      }
    },
    resetProdFilter() {
      this.month = currentMonth()
      this.prodKind = ''
      this.prodStage = ''
      this.prodKeyword = ''
      this.loadProduction()
    },
    isProdRowExpanded(row) {
      return this.prodExpandedKeys.includes(row.employee_legacy_id)
    },
    toggleProdRow(row) {
      const id = row.employee_legacy_id
      const idx = this.prodExpandedKeys.indexOf(id)
      if (idx >= 0) this.prodExpandedKeys.splice(idx, 1)
      else this.prodExpandedKeys.push(id)
    },
    toggleExpandAllProd() {
      if (this.prodAllExpanded) {
        this.prodExpandedKeys = []
      } else {
        this.prodExpandedKeys = this.prodPeople.map(e => e.employee_legacy_id)
      }
    },
    qty(v) {
      const n = Number(v || 0)
      return Number.isInteger(n) ? n : Number(n.toFixed(2))
    },
    searchWos() {
      this.woPage = 1
      this.loadWos()
    },
    toggleOnlyUnsettled(val) {
      this.onlyUnsettled = val
      this.searchWos()
    },
    onWoSizeChange(size) {
      this.woPerPage = size
      this.woPage = 1
      this.loadWos()
    },
    resetWosFilter() {
      this.woStage = ''
      this.woKeyword = ''
      this.onlyUnsettled = true
      this.woPage = 1
      this.woPerPage = 10
      this.loadWos()
    },
    async loadWos() {
      const request = ++this.woRequest
      this.woLoading = true
      this.woLoaded = true
      try {
        const r = await listPerformanceWorkOrders({
          keyword: this.woKeyword,
          production_stage_id: this.woStage === '' ? undefined : this.woStage,
          only_unsettled: this.onlyUnsettled ? 1 : 0,
          page: this.woPage,
          per_page: this.woPerPage,
        })
        if (request !== this.woRequest) return
        this.stages = r.data.stages || []
        this.wos = r.data.data || []
        this.woTotal = r.data.total || 0
        this.woSummary = r.data.summary || null
      } catch (e) {
        if (request !== this.woRequest) return
        this.wos = []
        this.woTotal = 0
        this.woSummary = null
        this.$message.error(e.userMessage || '加载失败')
      } finally {
        if (request === this.woRequest) this.woLoading = false
      }
    },
    showBatch(no) {
      this.batchNo = no
      this.tab = 'batch'
      this.loadBatch()
    },
    clearBatch() {
      this.batchNo = ''
      this.batch = null
    },
    statusType(label) {
      return label === '已全部出库' || label === '已出库' || label === '已发货'
        ? 'success'
        : label === '部分出库'
          ? 'warning'
          : 'info'
    },
    search() {
      this.page = 1
      this.loadOrders()
    },
    onOrderSizeChange(size) {
      this.orderPerPage = size
      this.page = 1
      this.loadOrders()
    },
    resetOrderFilter() {
      this.keyword = ''
      this.orderStatusFilter = ''
      this.page = 1
      this.orderPerPage = 10
      this.loadOrders()
    },
    async loadOrders() {
      this.loading = true
      try {
        const r = await listPerformanceOrders({ keyword: this.keyword, page: this.page, per_page: this.orderPerPage })
        this.orders = r.data.data || []
        this.orderPolicy = { settlement_trigger: r.data.settlement_trigger, settlement_trigger_label: r.data.settlement_trigger_label, rule: r.data.rule }
        this.total = r.data.total || 0
      } catch (e) {
        this.$message.error(e.userMessage || '统计加载失败')
      } finally {
        this.loading = false
      }
    },
    async loadOrderChangeLabor(params) { const response = await getPerformanceOrder(this.detail.order.id, params); return response.data.data.change_labor },
    async openOrder(row) {
      this.drawer = true
      this.detail = null
      this.detailLoading = true
      try {
        const r = await getPerformanceOrder(row.id)
        this.detail = r.data.data
      } catch (e) {
        this.$message.error(e.userMessage || '明细加载失败')
      } finally {
        this.detailLoading = false
      }
    },
    async loadBatch() {
      if (!this.batchNo || !this.batchNo.trim()) {
        this.$message.warning('请输入工单号或集中开料记录号')
        return
      }
      this.batchLoading = true
      try {
        const r = await getPerformanceBatch({ work_order_no: this.batchNo.trim() })
        this.batch = r.data.data
      } catch (e) {
        this.batch = null
        this.$message.error(e.userMessage || '没有找到这张工单')
      } finally {
        this.batchLoading = false
      }
    },
    detailRowText(row) {
      if (!row.rework) return row.text
      const rework = row.rework
      const who = (rework.employees || []).map(employee => `${employee.employee_name} ${this.hours(employee.rework_minutes)}h`).join('、')
      return `返工工时 ${this.hours(rework.rework_minutes)} 小时（单独列，不算提成）${who ? '：' + who : ''}`
    },
    rowClass({ row }) {
      return row.kind === 'wo' ? 'wo-row' : (row.kind === 'note' ? 'note-row' : '')
    },
    moneySymbol(v) {
      return v === null || v === undefined ? '—' : '¥' + displayMoney(v)
    },
    unitHours(minutes) {
      // 返工只有实际时长，没有可分摊的产出台数。
      return minutes == null || minutes === '' ? '—' : this.hours(minutes)
    },
    hours(m) {
      const minutes = Number(m || 0)
      return (minutes / 60).toFixed(minutes > 0 && minutes < 0.3 ? 4 : 2)
    },
    pct(r, d = 1) {
      return (Number(r || 0) * 100).toFixed(d) + '%'
    },
  },
}
</script>

<style scoped src="./production-master.css"></style>
<style scoped>
/* ==================== 主数据中心统一页头 ==================== */
.perf-stats-page .page-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 14px 18px;
  margin-bottom: 12px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.perf-stats-page .head-left {
  display: flex;
  align-items: center;
  gap: 12px;
}
.perf-stats-page .head-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(0, 139, 75, 0.1);
  color: #008B4B;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}
.perf-stats-page .title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.perf-stats-page .page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.3;
}
.perf-stats-page .head-tag {
  font-weight: 600;
  border-radius: 6px;
}
.perf-stats-page .head-tag.total-tag {
  color: #008B4B;
  border-color: rgba(0, 139, 75, 0.3);
  background: rgba(0, 139, 75, 0.06);
}
.perf-stats-page .head-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}
.btn-theme-create {
  background: #008B4B !important;
  border-color: #008B4B !important;
  color: #fff !important;
}
.btn-theme-create:hover,
.btn-theme-create:focus {
  background: #00753f !important;
  border-color: #00753f !important;
  color: #fff !important;
}

/* ==================== 主卡片与品牌绿页签 ==================== */
.perf-main-card {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px 16px 16px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.perf-tabs ::v-deep .el-tabs__header {
  margin-bottom: 14px;
}
.perf-tabs ::v-deep .el-tabs__item {
  height: 42px;
  line-height: 42px;
  font-size: 14px;
  font-weight: 600;
  color: #475569;
}
.perf-tabs ::v-deep .el-tabs__item.is-active {
  color: #008B4B;
}
.perf-tabs ::v-deep .el-tabs__active-bar {
  background-color: #008B4B;
  height: 3px;
  border-radius: 2px;
}
.tab-label-wrap {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.tab-count-pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 18px;
  padding: 0 6px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(0, 139, 75, 0.1);
  color: #008B4B;
}

/* ==================== 工具栏 ==================== */
.perf-stage-filter {
  width: 160px;
  max-width: 100%;
}
.perf-stage-op {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 4px;
  min-width: 0;
  margin-top: 4px;
  overflow-wrap: anywhere;
}
.perf-stage-op span,
.perf-stage-label {
  color: #00763f;
  background: #f0fdf4;
  border-radius: 4px;
  padding: 1px 5px;
  margin-right: 4px;
}
.perf-toolbar {
  min-width: 0;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 12px;
}
.toolbar-left,
.toolbar-right {
  min-width: 0;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.filter-label {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}
.perf-toolbar ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008B4B;
  border-color: #008B4B;
  box-shadow: -1px 0 0 0 #008B4B;
}

/* ==================== 月度结转公式总览条 ==================== */
.month-state {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  min-width: 0;
  min-height: 180px;
  padding: 20px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
  color: #475569;
  text-align: center;
  overflow-wrap: anywhere;
}
.month-state > i {
  font-size: 24px;
}
.month-state .el-icon-loading {
  color: #008b4b;
}
.month-operation {
  margin-top: 2px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.formula-overview-grid {
  display: flex;
  align-items: stretch;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}
.formula-term {
  display: flex;
  flex: 1 1 164px;
  gap: 8px;
  min-width: 0;
}
.formula-term .formula-card {
  min-width: 0;
}
.formula-card {
  flex: 1 1 140px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 10px 12px;
  min-width: 135px;
}
.formula-card.is-ok {
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.formula-card.is-ok .formula-val {
  color: #15803d;
}
.formula-card.is-danger {
  background: #fef2f2;
  border-color: #fecaca;
}
.formula-card.is-danger .formula-val {
  color: #b91c1c;
}
.formula-card.is-warn {
  background: #fffbeb;
  border-color: #fde68a;
}
.formula-card.is-warn .formula-val {
  color: #b45309;
}
.formula-card.is-money {
  background: linear-gradient(135deg, rgba(0, 139, 75, 0.08), rgba(0, 139, 75, 0.03));
  border-color: rgba(0, 139, 75, 0.35);
}
.formula-card.is-money .formula-val {
  color: #008B4B;
  font-size: 18px;
}
.formula-label {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
}
.formula-val {
  font-size: 17px;
  font-weight: 700;
  color: #0f172a;
  margin: 4px 0 2px;
}
.formula-val small {
  font-size: 12px;
  font-weight: 500;
  color: #64748b;
}
.formula-sub {
  font-size: 11px;
  color: #94a3b8;
}
.formula-op {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  font-weight: 700;
  color: #64748b;
  padding: 0 2px;
}

/* ==================== 顶部 4 宫格 KPI 卡片 ==================== */
.perf-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 12px;
}
.perf-kpi-card {
  padding: 12px 14px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  cursor: pointer;
  transition: all 0.15s ease;
}
.perf-kpi-card:hover {
  border-color: #cbd5e1;
  transform: translateY(-1px);
}
.perf-kpi-card.is-active-filter {
  border-color: #008B4B;
  background: rgba(0, 139, 75, 0.04);
  box-shadow: 0 0 0 1px rgba(0, 139, 75, 0.25);
}
.perf-kpi-card.is-green .kpi-value {
  color: #008B4B;
}
.perf-kpi-card.is-amber .kpi-value {
  color: #d97706;
}
.perf-kpi-card.is-danger .kpi-value {
  color: #dc2626;
}
.kpi-title {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
}
.kpi-value {
  font-size: 19px;
  font-weight: 700;
  color: #0f172a;
  margin: 4px 0 2px;
}
.kpi-value small {
  font-size: 12px;
  font-weight: 500;
  color: #64748b;
}
.kpi-desc {
  font-size: 11px;
  color: #94a3b8;
}

/* ==================== 表格与展开子面板 ==================== */
.perf-tabs ::v-deep .metric-heading {
  display: inline-grid;
  justify-items: end;
  vertical-align: middle;
  font-size: 12px;
  line-height: 17px;
}
.perf-tabs ::v-deep .metric-heading > span,
.perf-tabs ::v-deep .document-cell .cell,
.document-no,
.wo-cell-main .wo-link,
.wo-cell-main .mono-bold {
  white-space: nowrap;
  word-break: normal;
  overflow-wrap: normal;
}
.document-no {
  display: inline-block;
  font-variant-numeric: tabular-nums;
}
.return-box .document-no {
  display: block;
}
.month-output {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: 6px;
}
.op-price {
  font-size: 12px;
  color: #475569;
}
.perf-table ::v-deep th {
  background: #f8fafc !important;
  color: #334155;
  font-weight: 600;
}
.perf-table ::v-deep .el-tag--success.el-tag--plain {
  color: #008b4b;
  border-color: #bbf7d0;
  background: #f0fdf4;
}
.clickable ::v-deep .el-table__row {
  cursor: pointer;
}
.emp-cell {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 6px;
}
.emp-avatar {
  width: 24px;
  height: 24px;
  border-radius: 6px;
  background: rgba(0, 139, 75, 0.12);
  color: #008B4B;
  font-size: 12px;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.emp-name {
  font-weight: 600;
  color: #0f172a;
}
.emp-wo-tag {
  margin-left: 2px;
}
.sub-detail-panel {
  padding: 10px 14px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin: 4px 8px;
}
.sub-detail-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-width: 0;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
}
.sub-detail-title {
  font-size: 13px;
  font-weight: 700;
  color: #0f172a;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.sub-detail-title i {
  color: #008B4B;
}
.sub-detail-meta {
  font-size: 12px;
  color: #64748b;
}
.wo-link {
  color: #008B4B;
  font-family: Consolas, Monaco, monospace;
  font-weight: 700;
  text-decoration: none;
}
.wo-link:hover {
  text-decoration: underline;
}
.mono-bold {
  font-family: Consolas, Monaco, monospace;
  font-weight: 700;
  color: #0f172a;
}
.action-btn-green {
  color: #008B4B !important;
  font-weight: 600;
}
.action-btn-green:hover {
  color: #006b3a !important;
}
.wo-cell-main {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.item-primary {
  font-weight: 600;
  color: #1e293b;
}
.item-sub {
  font-size: 12px;
}
.dest-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.dest-pill {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 12px;
  background: #f1f5f9;
  color: #334155;
}
.dest-pill.is-ok {
  background: #dcfce7;
  color: #15803d;
}
.dest-pill.is-warn {
  background: #fef3c7;
  color: #b45309;
}
.dest-pill.is-danger {
  background: #fee2e2;
  color: #b91c1c;
}
.dest-pill.is-muted {
  background: #f8fafc;
  color: #64748b;
}

/* ==================== 批次去向页签 ==================== */
.quick-batch-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 12px;
}
.quick-batch-label {
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.quick-batch-tag {
  cursor: pointer;
  transition: all 0.15s;
}
.quick-batch-tag:hover {
  border-color: #008B4B;
  color: #008B4B;
}
.batch-overview-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 12px;
}
.batch-overview-cell {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 10px 14px;
}
.batch-overview-cell.is-green {
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.cell-label {
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.cell-main {
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
  margin: 4px 0 2px;
}
.cell-sub {
  font-size: 12px;
  color: #64748b;
}

/* ==================== 退货记录与颜色状态 ==================== */
.return-box {
  margin-bottom: 14px;
  padding: 12px 14px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 8px;
}
.sec-title {
  font-size: 13px;
  font-weight: 700;
  color: #92400e;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  gap: 6px;
}
.ok-text {
  color: #15803d;
}
.warn-text {
  color: #d97706;
}
.bad-text {
  color: #dc2626;
}
.muted {
  color: #64748b;
}
.pager {
  margin-top: 14px;
  display: flex;
  justify-content: flex-end;
}

/* ==================== 订单提成与工时明细弹窗 ==================== */
.detail-dialog-body {
  max-height: 74vh;
  overflow-y: auto;
  padding-right: 4px;
}
.dialog-kpi-bar {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 12px;
}
.dialog-kpi-item {
  min-width: 0;
  overflow-wrap: anywhere;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 10px 12px;
}
.dialog-kpi-item.is-green {
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.d-kpi-label {
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.d-kpi-val {
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
  margin: 4px 0 2px;
}
.d-kpi-sub {
  font-size: 11px;
  color: #94a3b8;
}
.issue-alert {
  margin-bottom: 8px;
}
.dialog-sec-head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 12px 0 8px;
}
.sec-bar {
  width: 4px;
  height: 15px;
  border-radius: 2px;
  background: #008B4B;
}
.sec-txt {
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}
.line-box {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 12px;
  margin-bottom: 12px;
  background: #fcfcfd;
}
.line-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding-bottom: 8px;
  margin-bottom: 10px;
  border-bottom: 1px dashed #e2e8f0;
  font-size: 13px;
}
.line-head-left,
.line-head-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
.line-badge {
  padding: 2px 8px;
  border-radius: 4px;
  background: rgba(0, 139, 75, 0.1);
  color: #008B4B;
  font-size: 12px;
  font-weight: 700;
}
.tag {
  margin-left: 6px;
}
.order-line-table ::v-deep .cell {
  padding: 0 6px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.order-line-table .tag {
  margin: 2px 4px 2px 0;
}
.emp {
  display: block;
  overflow-wrap: anywhere;
}
.note {
  color: #64748b;
  font-size: 12px;
}
.perf-table ::v-deep .wo-row {
  background: #f8fafc;
  font-weight: 600;
}
.perf-table ::v-deep .note-row {
  background: #fffbeb;
}
.mb-14 {
  margin-bottom: 14px;
}
.adjust-inline-btn {
  margin-left: 6px;
  padding: 0 2px;
}
.perf-order-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.footer-left-hint {
  font-size: 12px;
  color: #64748b;
}
.footer-right-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}
.adjust-kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 12px;
}
.adjust-summary-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  font-size: 13px;
}
.adjust-reason-box {
  margin-top: 12px;
}
.adjust-reason-label {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  margin-bottom: 6px;
}
.adjust-reason-label.is-req::before {
  content: '* ';
  color: #ef4444;
}
.adjust-hist-note {
  margin-top: 10px;
  font-size: 12px;
  color: #64748b;
  line-height: 1.5;
}
.is-input-error ::v-deep .el-input__inner {
  border-color: #ef4444;
}
.settle-dlg-body {
  line-height: 1.7;
}
.settle-line {
  margin: 0 0 6px;
  font-size: 14px;
  color: #0f172a;
}
.settle-sub {
  margin: 0 0 12px;
  font-size: 13px;
  color: #64748b;
}

@media (max-width: 1440px) {
  .perf-tabs ::v-deep .el-table th .cell {
    padding: 0 5px;
    font-size: 12px;
  }
  .perf-tabs ::v-deep .el-table__expanded-cell {
    padding: 8px 0;
  }
}
@media (max-width: 1320px) {
  .perf-tabs ::v-deep .el-tabs__item {
    padding: 0 8px;
    font-size: 13px;
  }
  .perf-tabs ::v-deep .el-table .cell {
    padding-left: 5px;
    padding-right: 5px;
    font-size: 12px;
    line-height: 19px;
    overflow-wrap: anywhere;
  }
  .perf-tabs ::v-deep .el-table__expanded-cell {
    padding: 6px 0;
  }
  .sub-detail-panel {
    padding: 8px 6px;
    margin: 0;
  }
}
@media (max-width: 1100px) {
  .adjust-kpi-grid {
    grid-template-columns: 1fr;
  }
  .perf-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .batch-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .dialog-kpi-bar {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
