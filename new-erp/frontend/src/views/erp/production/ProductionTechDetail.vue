<template>
  <div class="tech-detail-page" v-loading="loading">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head">
      <div class="head-left">
        <el-button size="small" icon="el-icon-back" class="btn-back" @click="goBack">
          {{ fromWorkOrder ? '返回工单详情' : '返回定制工艺列表' }}
        </el-button>
        <span class="head-icon"><i class="el-icon-set-up" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">{{ wo.product_name || '定制工单' }}</h1>
            <span v-if="wo.planned_qty" class="qty-tag">× {{ qty(wo.planned_qty) }} {{ wo.unit_name || '台' }}</span>
            <el-tag v-if="tech.status" size="small" :type="tech.status === 'pending' ? 'warning' : 'success'" effect="plain">
              {{ tech.status === 'pending' ? '待工艺确认' : '已下发车间' }}
            </el-tag>
            <el-tag size="small" type="info" effect="plain">定制工单</el-tag>
            <el-tag v-if="showProductionPriority(wo)" size="small" :type="priorityTagType(wo.priority || 2)" effect="dark" class="urgent-tag">{{ priorityText(wo) }}</el-tag>
          </div>
          <div class="sub-row">
            <span>工单编号：<b class="mono-code">{{ wo.work_order_no || '-' }}</b></span>
            <span>销售订单：<b class="mono-code">{{ wo.sales_order_no || '-' }}</b></span>
            <span>客户：<b>{{ wo.customer_name || '-' }}</b></span>
            <span>要求交期：<b>{{ shortDate(wo.required_date) }}</b></span>
            <span>生产负责人：<b>{{ wo.owner_name || '-' }}</b></span>
            <span>工艺负责人：<b>{{ tech.tech_owner_name || '待工艺认领' }}</b></span>
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button v-if="wo.id && !fromWorkOrder" size="small" icon="el-icon-document" class="btn-ghost" @click="$router.push(`/production/work-orders/${wo.id}`)">
          工单详情
        </el-button>
        <el-button v-if="editable" size="small" type="success" icon="el-icon-check" class="btn-theme-create" :loading="releasing" :disabled="!canRelease" @click="release">
          下发车间
        </el-button>
      </div>
    </header>

    <!-- 主体区域 -->
    <div v-if="d" class="page-body">
      <div class="layout-grid">
        <!-- 左侧主区 -->
        <div class="main-column">
          <!-- 卡片 1：客户定制需求 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">客户定制需求 <small class="text-muted">销售订单定制需求描述与附件</small></h2>
            </div>
            <div class="custom-desc-box">{{ d.custom_description || '当前订单未录入定制需求描述，可前往销售订单补充。' }}</div>
            <div v-if="d.configuration && d.configuration.length" class="config-tags">
              <span v-for="(c, i) in d.configuration" :key="i" class="config-chip">{{ c }}</span>
            </div>
            <div v-if="d.reference_attachments && d.reference_attachments.length" class="attachment-list">
              <span class="text-muted">参考技术附件：</span>
              <button v-for="a in d.reference_attachments" :key="a.id" type="button" class="theme-link" @click="previewFile(a)">
                <i class="el-icon-paperclip" /> {{ a.name }}
              </button>
            </div>
          </div>

          <!-- 卡片 2：工艺图纸资料 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">工艺图纸资料 <small class="text-muted">车间移动端与工位终端同步展示最新工程图纸</small></h2>
            </div>
            <div v-if="tech.drawings_updated_at" class="notice-alert">
              <i class="el-icon-info" />
              <span>图纸已于（{{ tech.drawings_updated_at.slice(5, 16) }}）完成版本更新，车间执行端已同步标记最新版本提醒。</span>
            </div>
            <div class="drawing-grid">
              <div v-for="g in d.drawings" :key="g.id" class="drawing-card">
                <button type="button" class="drawing-thumb" @click="openDrawing($event, g)">
                  <technical-drawing-thumbnail :drawing="g" />
                </button>
                <div class="drawing-info">
                  <div class="drawing-name" :title="g.drawing_name"><b>{{ g.drawing_name }}</b> <span class="ver-badge">V{{ g.version_no }}</span></div>
                  <div class="drawing-meta">{{ g.uploaded_by || '-' }} · {{ (g.uploaded_at || '').slice(5, 10) }}<span v-if="g.replaced_drawing_id"> · 更新自 V{{ g.version_no - 1 }}</span></div>
                  <div v-if="g.technical_drawing" class="drawing-identification">{{ g.technical_drawing.drawing_no }} · V{{ g.technical_drawing.version_no }} · {{ g.technical_drawing.designer_name }}</div>
                  <div v-if="canUpload" class="drawing-ops">
                    <el-button v-if="!g.technical_drawing" type="text" size="mini" @click="registerDrawing(g)">登记技术图纸</el-button>
                    <el-button v-else type="text" size="mini" @click="$refs.drawingDetail.open(g.technical_drawing.drawing_id)">图纸详情</el-button>
                    <span class="theme-link" @click="pickFile(g)"><i class="el-icon-refresh" /> 更新版本</span>
                    <span class="danger-link" @click="removeDrawing(g)"><i class="el-icon-delete" /> 删除</span>
                  </div>
                </div>
              </div>
              <div v-if="canUpload" class="drawing-upload-card" @click="pickFile(null)">
                <i class="el-icon-upload" />
                <div class="upload-title">上传工程图纸</div>
                <div class="upload-sub">支持 PDF / 图片 / DWG / DXF / STEP / ZIP</div>
              </div>
              <div v-if="!d.drawings.length && !canUpload" class="empty-tip">暂无工程图纸资料</div>
            </div>
            <input ref="file" type="file" class="hidden-file-input" accept=".pdf,.png,.jpg,.jpeg,.webp,.gif,.dwg,.dxf,.step,.stp,.zip" @change="upload">
            <div v-if="d.drawing_history && d.drawing_history.length" class="history-section">
              <span class="theme-link" @click="showHistory = !showHistory">
                <i :class="showHistory ? 'el-icon-arrow-up' : 'el-icon-arrow-down'" />
                {{ showHistory ? '收起历史版本' : '查看历史版本图纸' }}（{{ d.drawing_history.length }} 份）
              </span>
              <div v-if="showHistory" class="history-list">
                <div v-for="g in d.drawing_history" :key="g.id" class="history-item">
                  <button type="button" class="theme-link" @click="openDrawing($event, g)"><i class="el-icon-document" /> {{ g.drawing_name }} V{{ g.version_no }}</button>
                  <span class="text-muted">· {{ g.uploaded_by }} {{ (g.uploaded_at || '').slice(5, 16) }}</span>
                </div>
              </div>
            </div>
          </div>

          <div class="content-card"><technical-drawing-source-panel :source="{type:'work_order',id:wo.id,version:wo.business_version}" :source-label="'工单 · ' + wo.work_order_no" :editable="canUpload" @changed="load" /></div>

          <!-- 卡片 3：定制 BOM 清单 -->
          <div class="content-card">
            <div class="card-title-bar">
              <div class="title-left">
                <h2 class="section-title">定制 BOM 清单</h2>
                <el-tag size="mini" :type="tech.bom_confirmed ? 'success' : 'warning'" effect="plain">
                  {{ tech.bom_confirmed ? '已确认' : '待确认' }}
                </el-tag>
              </div>
              <div class="title-right">
                <span v-if="d.base_bom" class="base-bom-desc">基于标准BOM「{{ bomLabel(d.base_bom.bom_name, d.base_bom.bom_no, d.base_bom.version) }}」派生定制，仅对本工单有效</span>
                <el-button v-if="editable && (d.base_bom || d.standalone_custom_allowed)" size="mini" icon="el-icon-edit" class="btn-theme-plain" :disabled="savingRouting || saving || releasing" @click="openBom">
                  编辑定制BOM
                </el-button>
              </div>
            </div>

            <div v-if="!d.base_bom && d.standalone_custom_allowed" class="notice-alert standalone-guide">
              <i class="el-icon-info" />
              <div>
                <strong>无基础 BOM · 独立定制</strong>
                <p>先选定工艺路线，即可直接添加本品标准件、配件或已建好的自制半成品，仅供本工单使用。</p>
                <div class="standalone-links">
                  <el-button v-if="editable" type="text" size="mini" class="theme-link" @click="focusRouting">{{ d.routing ? '查看工艺路线' : '先选择工艺路线' }}</el-button>
                  <router-link v-if="$can('master.item.create')" class="theme-link" to="/master/items/new" target="_blank" rel="noopener">新建机架 / 电箱等半成品物料 <i class="el-icon-top-right" /></router-link>
                  <router-link v-if="$can('bom.manage.create')" class="theme-link" to="/bom/create" target="_blank" rel="noopener">维护半成品 BOM <i class="el-icon-top-right" /></router-link>
                </div>
              </div>
            </div>
            <template v-if="d.base_bom || d.bom_lines.length">
              <div v-if="d.base_bom" class="bom-diff-summary">
                <span class="diff-tag diff-changed">变更 {{ d.bom_changes.changed }} 项</span>
                <span class="diff-tag diff-added">新增 {{ d.bom_changes.added }} 项</span>
                <span class="diff-tag diff-removed">停用 {{ d.bom_changes.removed }} 项</span>
                <span class="diff-tag diff-same">沿用 {{ d.bom_changes.same }} 项</span>
              </div>
              <div class="table-shell">
                <table class="bom-table">
                  <thead>
                    <tr>
                      <th style="width: 80px;">变更状态</th>
                      <th>物料编码与名称</th>
                      <th>规格型号</th>
                      <th v-if="d.base_bom">标准单台定额</th>
                      <th>定制单台定额</th>
                      <th>适用工序</th>
                      <th>可用库存</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="r in visibleLines" :key="r.previewKey" :class="'row-' + r.change">
                      <td>
                        <span :class="['change-tag', 'tag-' + r.change]">{{ CHANGE[r.change] }}</span>
                      </td>
                      <td>
                        <div class="font-medium text-main">{{ r.component_item_name }}</div>
                        <div class="text-muted mono-code">
                          {{ r.component_item_code }}
                          <span v-if="r.base_item_name"> · 原基准：{{ r.base_item_name }}</span>
                          <span v-if="r.remark"> · {{ r.remark }}</span>
                        </div>
                      </td>
                      <td class="text-secondary">{{ r.spec || '-' }}</td>
                      <td v-if="d.base_bom" class="text-secondary">{{ r.base_qty === null ? '-' : qty(r.base_qty) + ' ' + (r.unit_name || '') }}</td>
                      <td>
                        <b :class="r.change === 'removed' ? 'text-removed' : 'text-main'">
                          {{ r.change === 'removed' ? '0' : qty(r.qty) + ' ' + (r.unit_name || '') }}
                        </b>
                        <div v-if="r.change !== 'removed' && altQtyText(r.component_item_id, r.qty)" class="text-muted small">{{ altQtyText(r.component_item_id, r.qty) }}</div>
                        <div v-if="r.loss_rate || r.fixed_qty" class="text-muted small">
                          损耗率 {{ qty(r.loss_rate) }}%<span v-if="r.fixed_qty"> · 固定 {{ qty(r.fixed_qty) }}</span>
                        </div>
                      </td>
                      <td class="text-secondary">{{ r.operation_name || '-' }}</td>
                      <td :class="r.change !== 'removed' && r.available_qty < r.stockRequired ? 'text-warning font-medium' : 'text-secondary'">
                        {{ qty(r.available_qty) }}
                      </td>
                    </tr>
                    <tr v-if="sameCount && !showSame" class="row-same-toggle">
                      <td><span class="change-tag tag-same">沿用</span></td>
                      <td colspan="6" class="text-muted">
                        其余 {{ sameCount }} 项与标准BOM保持一致 ·
                        <span class="theme-link" @click="showSame = true">展开明细</span>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div v-if="showSame && sameCount" class="fold-bar">
                <span class="theme-link" @click="showSame = false">收起一致项</span>
              </div>
            </template>
          </div>

          <!-- 卡片 3.5：本单工时与提成 -->
          <div v-if="stdNodes.length" class="content-card">
            <div class="card-title-bar">
              <div class="title-left">
                <h2 class="section-title">工时与提成（本工单）<small class="text-muted">只影响本工单；下发时冻结，之后改 BOM 不影响。</small></h2>
              </div>
              <div class="title-right">
                <el-button v-if="stdEditable" size="mini" icon="el-icon-check" class="btn-theme-plain" :loading="saving" :disabled="!stdDirty || savingRouting || releasing" @click="saveStandards">保存工时提成</el-button>
              </div>
            </div>
            <div class="table-shell">
              <table class="bom-table std-table">
                <thead>
                  <tr>
                    <th style="width: 56px;">顺序</th>
                    <th>工序</th>
                    <th style="width: 92px;">所属阶段</th>
                    <th>基础值（BOM）</th>
                    <th style="width: 120px;">本单准备(小时)</th>
                    <th style="width: 120px;">本单单件(小时)</th>
                    <th v-if="stdView" style="width: 196px;">提成方式</th>
                    <th v-if="stdView" style="width: 164px;">计酬方式与单价 / 比例</th>
                    <th v-if="stdView" style="width: 130px;">生效</th>
                    <th style="width: 96px;">本单覆盖</th>
                  </tr>
                </thead>
                <tbody v-for="group in routingStages" :key="group.index">
                  <tr v-for="(r, index) in group.operations" :key="r.routing_operation_id" :class="{ 'row-custom': rowChanged(r) || (r.customized && !r._reverted) }">
                    <td class="text-secondary">{{ r.sequence }}</td>
                    <td class="font-medium text-main">
                      {{ r.operation_name }}
                      <small v-if="r.execution_context === 'shipment'" class="capability-note">{{ capabilitySummary(r) }}</small>
                    </td>
                    <td v-if="index === 0" class="stage-name" :rowspan="group.operations.length">{{ group.name }}</td>
                    <td class="text-secondary small" data-label="基础值（BOM）">
                      <div>{{ stdBaseHours(r) }}</div>
                      <div v-if="stdView">{{ stdBasePerf(r) }}</div>
                    </td>
                    <td data-label="本单准备(小时)"><el-input v-model="r.setup_hours" size="mini" :disabled="!stdEditable" placeholder="未设" /></td>
                    <td data-label="本单单件(小时)"><el-input v-model="r.unit_hours" size="mini" :disabled="!stdEditable" placeholder="未设" /></td>
                    <td v-if="stdView" class="mode-cell" data-label="提成方式">
                      <el-radio-group v-model="r.performance_mode" size="mini" class="perf-mode-group" :disabled="!stdEditable || !stdEdit || r.price_locked">
                        <el-radio-button label="bom">沿用BOM</el-radio-button>
                        <el-radio-button label="inherit">沿用模板</el-radio-button>
                        <el-radio-button label="override">自定义</el-radio-button>
                        <el-radio-button label="zero">不计</el-radio-button>
                      </el-radio-group>
                    </td>
                    <td v-if="stdView" data-label="计酬方式与单价 / 比例">
                      <bom-pricing-input v-if="r.performance_mode === 'override'" :row="r" :disabled="!stdEditable || !stdEdit" />
                      <span v-else class="text-muted">{{ r.performance_mode === 'zero' ? '0' : '—' }}</span>
                    </td>
                    <td v-if="stdView" data-label="生效"><span class="std-pill" :class="stdPillClass(r)">{{ stdResolvedText(r) }}</span></td>
                    <td data-label="本单覆盖">
                      <template v-if="r.customized && !r._reverted">
                        <el-tag size="mini" type="success" effect="plain">本单</el-tag>
                        <span v-if="stdEditable && !r.price_locked" class="theme-link small" @click="revertStd(r)">恢复BOM</span>
                      </template>
                      <span v-else-if="r._reverted" class="text-muted small">将恢复BOM</span>
                      <span v-else class="text-muted">—</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- 卡片 4：制造工艺路线 -->
          <div ref="routingCard" class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">制造工艺路线 <small class="text-muted">{{ editable ? '可选用车间生效路线；变更后须重新确认定制 BOM' : '本工单制造与发货工序' }}</small></h2>
            </div>
            <div v-if="editable" class="routing-editor">
              <el-select ref="routingSelect" v-model="selectedRoutingId" filterable placeholder="搜索路线名称、编码或工序" size="small" class="routing-select" popper-class="production-tech-routing-options" :popper-append-to-body="false" :disabled="savingRouting || saving || releasing">
                <el-option v-for="route in d.routing_options" :key="route.id" :value="route.id" :label="routingLabel(route)" :disabled="isSalesOrder && !route.has_shipment_operation">
                  <div class="production-tech-routing-option-head">
                    <span>{{ route.routing_name }} V{{ route.version }}</span>
                    <el-tag size="mini" :type="route.has_shipment_operation ? 'success' : 'info'" effect="plain">{{ route.has_shipment_operation ? '含发货工序' : '仅车间工序' }}</el-tag>
                  </div>
                  <div class="production-tech-routing-option-path">{{ route.routing_no }} · {{ route.path }}</div>
                  <div v-if="isSalesOrder && !route.has_shipment_operation" class="production-tech-routing-option-reason">销售定制工单须含发货工序，该路线暂不可选</div>
                </el-option>
              </el-select>
              <el-button size="small" type="success" class="btn-theme-create" :loading="savingRouting" :disabled="!selectedRoutingId || saving || releasing" @click="saveRouting">保存工艺路线</el-button>
            </div>
            <p v-if="editable && isSalesOrder" class="routing-tip">销售定制工单须选用同时包含车间生产和发货工序的路线。</p>
            <p v-if="routingDirty" class="routing-tip text-warning">路线选择尚未保存，请先保存工艺路线，再确认定制 BOM。</p>
            <p v-if="editable && !d.routing_options.length" class="routing-tip text-warning">暂无含车间生产工序的生效路线，请先在工艺路线管理中维护并生效。</p>
            <div v-if="d.routing" class="routing-box">
              <span class="font-medium text-main">{{ d.routing.routing_name }} V{{ d.routing.version }}</span>
              <span v-for="group in routingStages" :key="group.index" class="routing-path">
                <b class="stage-name">{{ group.name }}</b> · {{ group.operations.map(op => op.operation_name).join(' › ') }}
              </span>
              <span v-if="!routingStages.length" class="routing-path">{{ d.routing.path }}</span>
            </div>
            <div v-else class="notice-alert">
              <i class="el-icon-warning text-warning" />
              <span>当前工单尚未配置工艺路线。</span>
            </div>
          </div>
        </div>

        <!-- 右侧侧边区 -->
        <div class="side-column">
          <!-- 卡片 5：工艺下发前校验 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">工艺下发前校验</h2>
            </div>
            <div class="check-list">
              <div v-for="(c, i) in d.checks" :key="i" class="check-item">
                <i :class="c.ok === true ? 'el-icon-circle-check check-ok' : (c.ok === false ? 'el-icon-circle-close check-fail' : 'el-icon-warning-outline check-warn')" />
                <span class="check-text">{{ c.text }}</span>
              </div>
            </div>
            <template v-if="editable">
              <el-input
                v-model="remark"
                type="textarea"
                :rows="3"
                maxlength="500"
                show-word-limit
                placeholder="车间作业指导备注（选填）"
                class="release-remark"
              />
              <el-button
                class="btn-release"
                type="success"
                :loading="releasing"
                :disabled="!canRelease"
                @click="release"
              >
                下发车间投产
              </el-button>
              <div class="tip-text">
                确认下发后，车间即可排产派工。已有设备编号的工单会沿用原编号。
              </div>
            </template>
            <div v-else-if="tech.status === 'released'" class="released-info">
              <i class="el-icon-circle-check text-success" />
              <span>{{ tech.released_by_name || '工艺员' }} 于 {{ (tech.released_at || '').slice(5, 16) }} 已下发车间<span v-if="tech.remark">：{{ tech.remark }}</span></span>
            </div>
            <div v-else class="tip-text">
              权限说明：仅工艺技术负责人拥有上传图纸、确认定制BOM及下发工单权限。
            </div>
          </div>

          <!-- 卡片 6：技术准备日志 -->
          <div class="content-card">
            <div class="card-title-bar">
              <h2 class="section-title">技术准备日志</h2>
            </div>
            <div v-if="!d.logs.length" class="empty-tip">暂无操作日志</div>
            <div v-for="(l, i) in d.logs" :key="i" class="log-item">
              <span class="log-date">{{ (l.created_at || '').slice(5, 10) }}</span>
              <span class="log-operator">{{ l.operator_name || '系统' }}</span>
              <span class="log-content">{{ l.content }}</span>
            </div>
          </div>

          <!-- 卡片 7：后续流转提示 -->
          <div class="content-card flow-tip-card">
            <div class="card-title-bar">
              <h2 class="section-title">后续流转提示</h2>
            </div>
            <p class="flow-tip-text">
              工艺确认下发后，工单遵循标准制造、检验、入库与发货流程；定制产品结算价格以销售订单锁定的合同金额为准。
            </p>
          </div>
        </div>
      </div>
    </div>

    <!-- 编辑定制 BOM 居中弹窗 -->
    <el-dialog v-if="d" title="编辑定制 BOM" :visible.sync="bomDialog" width="980px" custom-class="production-tech-bom-dialog" :close-on-click-modal="false" append-to-body>
      <div class="dialog-notice">
        <i class="el-icon-info" />
        <span>说明：修改仅作用于当前工单的定制BOM结构，不影响标准BOM主档案。单台定额用量请输入单件标准消耗。</span>
      </div>
      <div class="bom-edit-toolbar">
        <el-button size="small" type="success" plain icon="el-icon-plus" class="btn-theme-plain" :disabled="!canAddSelf" @click="addSelfItem">加入本品标准件（自用改装）</el-button>
        <span v-if="selfItemIncluded" class="text-muted">本品标准件已在清单中</span>
      </div>
      <p class="bom-edit-tip">板材 / 管材下料件仍通过半成品 BOM 维护尺寸；此处只添加标准件或已建好的自制半成品。</p>
      <p v-if="!d || !d.routing || routingDirty" class="bom-edit-tip text-warning">尚未保存当前工艺路线，可先暂存草稿；保存路线后再确认定制 BOM。</p>
      <div class="table-shell dialog-table-wrap">
        <table class="bom-table edit-mode">
          <thead>
            <tr>
              <th style="min-width: 220px;">物料编码与名称</th>
              <th style="width: 165px; min-width: 165px;">单台用量</th>
              <th style="width: 90px;">损耗率%</th>
              <th style="width: 90px;">固定用量</th>
              <th style="width: 130px;">关联工序</th>
              <th>备注说明</th>
              <th style="width: 50px;" align="center">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(r, i) in editRows" :key="r.uid">
              <td>
                <el-input
                  :value="itemLabel(r)"
                  size="mini"
                  readonly
                  :disabled="!editable || saving"
                  placeholder="选择组成物料"
                  suffix-icon="el-icon-search"
                  @click.native="openItemPicker(r)"
                  @keydown.native.enter.prevent="openItemPicker(r)"
                  @keydown.native.space.prevent="openItemPicker(r)"
                />
                <div v-if="r.base_line_id" class="sub-indicator text-muted">基准物料：{{ r.base_name }}</div>
                <div v-else class="sub-indicator text-success">定制新增物料</div>
              </td>
              <td>
                <el-input-number v-model="r.qty" size="mini" :min="0" :precision="isBaseCuttingLine(r) ? undefined : 4" :disabled="isBaseCuttingLine(r)" :controls="false" class="num-input" />
                <div v-if="isBaseCuttingLine(r)" class="sub-indicator text-muted">按正式 BOM 几何尺寸冻结</div>
              </td>
              <td><el-input-number v-model="r.loss_rate" size="mini" :min="0" :max="99.99" :precision="2" :controls="false" class="num-input" /></td>
              <td><el-input-number v-model="r.fixed_qty" size="mini" :min="0" :precision="4" :controls="false" class="num-input" /></td>
              <td>
                <el-select v-model="r.target_routing_operation_id" size="mini" clearable placeholder="不指定">
                  <el-option v-for="op in d.operations" :key="op.routing_operation_id" :label="[op.stage_name, op.operation_name].filter(Boolean).join(' · ')" :value="op.routing_operation_id" />
                </el-select>
              </td>
              <td><el-input v-model="r.remark" size="mini" maxlength="200" placeholder="备注" /></td>
              <td align="center">
                <el-button type="text" size="mini" icon="el-icon-delete" class="danger-link" @click="editRows.splice(i, 1)">删除</el-button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <el-button size="mini" icon="el-icon-plus" class="btn-theme-plain add-line-btn" @click="addLine">添加物料行</el-button>
      <span slot="footer" class="dialog-footer production-tech-bom-actions">
        <el-button size="small" @click="bomDialog = false">取消</el-button>
        <el-button size="small" :loading="saving" @click="saveBom(false)">暂存草稿</el-button>
        <el-button size="small" type="success" class="btn-theme-create" :loading="saving" :disabled="!d || !d.routing || routingDirty" @click="saveBom(true)">确认定制 BOM</el-button>
      </span>
    </el-dialog>
    <bom-item-picker :picker="itemPicker" :categories="itemCategories" :can-edit="editable && !saving" :current-single-picked-item-id="itemPickerRow && itemPickerRow.component_item_id" @load="loadItemPicker" @select="selectBomItem" />
    <technical-drawing-register-dialog ref="drawingRegister" @saved="load" /><entity-detail-dialog-host entity="drawing" ref="drawingDetail" @changed="load" /><entity-detail-dialog-host entity="drawing-files" ref="drawingFile" />
    <file-preview-dialog ref="filePreview" />
  </div>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { operationStageGroups } from '@/utils/operationStages'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import unitOptionsMixin from './unit-options-mixin'
import cachedPageRoute from '@/utils/cachedPageRoute'
import BomItemPicker from '@/components/bom/BomItemPicker.vue'
import { getItemCategoryTree } from '@/api/erp/master'
import TechnicalDrawingSourcePanel from '@/components/technical-drawings/TechnicalDrawingSourcePanel.vue'
import TechnicalDrawingRegisterDialog from '@/components/technical-drawings/TechnicalDrawingRegisterDialog.vue'


import TechnicalDrawingThumbnail from '@/components/technical-drawings/TechnicalDrawingThumbnail.vue'
import { getProductionTech, selectTechRouting, saveProductionTechBom, uploadProductionDrawing, deleteProductionDrawing, releaseProductionTech, searchProductionOptions } from '../../../api/erp/production'
import { qty, shortDate, bomLabel, errorText, isCancel } from './mfg-helpers'
import BomPricingInput from '@/components/bom/BomPricingInput.vue'
import { pricingIssue } from '@/components/bom/conditionRules'
import { pricingInputs, pricingPayload, pricingText, basePricingText } from '@/utils/performance-pricing'

const CHANGE = { changed: '变更', added: '新增', removed: '停用', same: '沿用' }
let uid = 0

export default {
  name: 'ProductionTechDetail',
  components: { BomPricingInput, EntityDetailDialogHost, FilePreviewDialog, BomItemPicker, TechnicalDrawingSourcePanel, TechnicalDrawingRegisterDialog, TechnicalDrawingThumbnail },
  mixins: [salesRulesMixin, unitOptionsMixin, cachedPageRoute, createTabRefreshMixin(function () {
    if (!this.loading && !this.stdEdit && !this.hasTechDraft) this.load({ preserveView: true })
  })],
  data: () => ({
    CHANGE,
    loading: false,
    d: null,
    remark: '',
    releasing: false,
    saving: false,
    savingRouting: false,
    selectedRoutingId: null,
    uploading: false,
    showSame: false,
    showHistory: false,
    replaceTarget: null,
    bomDialog: false,
    editVersion: '',
    itemPicker: { visible: false, mode: 'component', multiple: false, selected: [], keyword: '', category_id: '', item_type: '', rows: [], page: 1, perPage: 10, total: 0, loading: false },
    itemPickerRow: null,
    itemCategories: [],
    itemPickerSequence: 0,
    editRows: [],
    stdRows: []
  }),
  computed: {
    fromWorkOrder() { return this.pageRoute.query.from === 'work-order' },
    wo() { return (this.d && this.d.work_order) || {} },
    tech() { return (this.d && this.d.tech) || {} },
    editable() { return !!(this.d && this.d.can_manage && this.tech.status === 'pending' && this.wo.status === 'planned') },
    std() { return (this.d && this.d.operation_standards) || {} },
    stdNodes() { return this.std.nodes || [] },
    routingStages() { return operationStageGroups(this.stdRows) },
    stdView() { return !!(this.std.permissions && this.std.permissions.view) },
    stdEdit() { return !!(this.std.permissions && this.std.permissions.edit) },
    hasTechDraft() {
      // 工时、路线、下发备注和 BOM 编辑也可能独立于提成编辑权限存在。
      return this.stdDirty || this.routingDirty || this.bomDialog || this.itemPicker.visible
        || this.saving || this.savingRouting || this.releasing || this.uploading
        || (this.editable && this.remark !== (this.tech.remark || ''))
    },
    stdEditable() { return !!(this.editable && this.std.editable) },
    stdDirty() {
      return this.stdRows.some(r => this.normMinutes(r.setup_hours, r.setup_minutes) !== this.minuteValue(r.setup_minutes)
        || this.normMinutes(r.unit_hours, r.unit_minutes) !== this.minuteValue(r.unit_minutes)
        || this.stdPerformanceChanged(r) || (r.customized && r._reverted))
    },
    canUpload() { return !!(this.d && this.d.can_manage && !['completed', 'closed', 'cancelled'].includes(this.wo.status)) },
    isSalesOrder() { return this.wo.source_type === 'sales_order' },
    routingDirty() {
      if (!this.editable) return false
      const selected = this.d.routing_options.find(r => Number(r.id) === Number(this.selectedRoutingId))
      return Number(this.selectedRoutingId) !== Number(this.d.routing?.id || 0)
        || !!(selected && Number(selected.version) !== Number(this.d.routing?.version || 0))
    },
    selfItemIncluded() { return !!(this.d && this.d.item_self && this.editRows.some(r => Number(r.component_item_id) === Number(this.d.item_self.id))) },
    canAddSelf() { return !!(this.editable && !this.saving && this.d.item_self && this.d.item_self.cutting_mode === 'none' && !this.selfItemIncluded) },
    canRelease() {
      return !!(this.editable && !this.saving && !this.savingRouting && !this.releasing && !this.routingDirty && this.d.routing && this.tech.bom_confirmed
        && this.d.bom_lines.some(r => r.change !== 'removed') && this.d.checks.every(c => c.ok !== false))
    },
    sameCount() { return this.d && this.d.base_bom ? this.d.bom_lines.filter(r => r.change === 'same').length : 0 },
    visibleLines() {
      if (!this.d) return []
      const order = { changed: 0, added: 1, removed: 2, same: 3 }
      const rows = this.d.bom_lines.filter(r => !this.d.base_bom || this.showSame || r.change !== 'same')
      return rows.slice().sort((a, b) => order[a.change] - order[b.change])
    }
  },
  watch: {
    bomDialog(visible) { if (!visible) { this.itemPicker.visible = false; this.itemPickerRow = null; this.itemPickerSequence += 1 } }
  },
  beforeDestroy() { this.itemPickerSequence += 1 },
  created() { this.load() },
  methods: {
    capabilitySummary,
    qty,
    shortDate,
    bomLabel,
    goBack() {
      if (this.fromWorkOrder) return this.$router.push(`/production/work-orders/${this.pageRoute.params.id}`)
      const { mode, status, keyword, page, per_page } = this.pageRoute.query
      this.$router.push({ path: '/production/tech', query: { mode: mode === 'drawings' ? 'drawings' : 'workorders', status, keyword, page, per_page } })
    },
    openDrawing(event, drawing) {
      event.preventDefault()
      if (drawing.technical_drawing) return this.$refs.drawingFile.open(drawing)
      this.previewFile(drawing)
    },
    previewFile(file) {
      this.$refs.filePreview.open({
        file,
        title: file.original_name || file.drawing_name || file.name,
        src: file.url,
        downloadUrl: file.url
      })
    },
    registerDrawing(drawing) { this.$refs.drawingRegister.open({ source: {type:'work_order',id:this.wo.id,file_id:drawing.id,version:this.wo.business_version}, sourceLabel:'工单 · ' + this.wo.work_order_no, fileName:drawing.original_name || drawing.drawing_name }) },
    async load(options) {
      if (this._isDestroyed) return
      this.loading = true
      try {
        const { data } = await getProductionTech(this.pageRoute.params.id)
        if (options?.preserveView && (this.stdEdit || this.hasTechDraft)) return
        this.apply(data.data, options?.preserveView)
      } catch (e) {
        if (!this._isDestroyed && this.isPageRouteActive) this.$message.error(errorText(e, '定制工艺工单详情加载失败'))
      } finally {
        this.loading = false
      }
    },
    apply(data, preserveView = false) {
      if (this._isDestroyed) return
      if (!data) return this.load()
      if (Number(data.work_order.id) !== Number(this.pageRoute.params.id)) return
      // 在折叠、排序前固定位置，旧响应只带物料键时也能区分同料的多条工序行。
      const bomLines = (data.bom_lines || []).map((row, index) => ({
        ...row,
        stockRequired: row.item_required_qty ?? row.required_qty,
        previewKey: `${row.key || row.component_item_id}:${index}`
      }))
      this.ensureUnitOptions(bomLines.map(r => r.component_item_id))
      const canManage = data.can_manage === undefined && this.d ? this.d.can_manage : data.can_manage
      this.d = { ...data, bom_lines: bomLines, can_manage: canManage }
      this.selectedRoutingId = data.routing ? Number(data.routing.id) : null
      if ((preserveView || !this.remark) && data.tech?.status === 'pending') this.remark = data.tech.remark || ''
      this.initStandards()
    },
    async handleWriteError(error, fallback) {
      if (error.response?.status !== 409) return this.$message.error(errorText(error, fallback))
      this.$message.warning(errorText(error, '技术方案已更新，本次操作未生效，请核对最新方案。'))
      this.bomDialog = false
      this.editRows = []
      this.editVersion = ''
      this.remark = ''
      await this.load()
    },
    routingLabel(route) { return `${route.routing_name} V${route.version} · ${route.routing_no} · ${route.path}` },
    focusRouting() {
      this.$refs.routingCard?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      this.$refs.routingSelect?.focus()
    },
    async saveRouting() {
      if (!this.editable || this.savingRouting || this.saving || this.releasing) return
      if (!this.selectedRoutingId) return this.$message.warning('请先选择制造工艺路线')
      const route = this.d.routing_options.find(r => Number(r.id) === Number(this.selectedRoutingId))
      if (!route || (this.isSalesOrder && !route.has_shipment_operation)) return this.$message.warning('销售定制工单请选择同时含车间生产和发货工序的生效路线')
      if (this.stdDirty) return this.$message.warning('工时提成尚未保存，请先保存后再切换路线')
      this.savingRouting = true
      try {
        const { data } = await selectTechRouting(this.wo.id, { routing_id: this.selectedRoutingId, tech_version: this.tech.tech_version })
        this.apply(data.data)
        this.$message.success(data.message || '工艺路线已保存，请重新确认定制 BOM')
      } catch (e) {
        await this.handleWriteError(e, '工艺路线保存失败')
      } finally {
        this.savingRouting = false
      }
    },
    initStandards() {
      this.stdRows = this.stdNodes.map(n => ({
        ...n,
        _reverted: false,
        _saved_mode: n.performance_customized ? (n.performance_mode || 'inherit') : 'bom',
        _saved_pricing: pricingInputs(n),
        setup_hours: this.minutesToHoursText(n.setup_minutes),
        unit_hours: this.minutesToHoursText(n.unit_minutes),
        performance_mode: n.performance_customized ? (n.performance_mode || 'inherit') : 'bom',
        ...pricingInputs(n)
      }))
    },
    revertStd(r) {
      r._reverted = true
      r.setup_hours = this.minutesToHoursText(r.base_setup_minutes)
      r.unit_hours = this.minutesToHoursText(r.base_unit_minutes)
      if (this.stdEdit) {
        r.performance_mode = 'bom'
        Object.assign(r, pricingInputs({}))
      }
    },
    minutesToHoursText(v) { return v === null || v === undefined ? '' : String(Number((Number(v) / 60).toFixed(4))) },
    minuteValue(v) { return v === null || v === undefined ? null : Number(v) },
    normMinutes(v, original) {
      const s = String(v ?? '').trim()
      if (s === '') return null
      // 小时显示会舍入；未修改显示值时保留原分钟，避免保存其他节点时改写工时。
      if (original !== null && original !== undefined && Number(s) === Number(this.minutesToHoursText(original))) return Number(original)
      return Number((Number(s) * 60).toFixed(4))
    },
    stdPerformanceChanged(r) {
      if (!this.stdEdit) return false
      if (r.performance_mode !== (r._reverted ? 'bom' : r._saved_mode)) return true
      if (r.performance_mode !== 'override') return false
      const key = r.pricing_mode === 'fixed_piece_rate' ? 'fixed_unit_price' : 'performance_percent'
      return r.pricing_mode !== r._saved_pricing.pricing_mode || r[key] !== r._saved_pricing[key]
    },
    rowChanged(r) {
      if (this.normMinutes(r.setup_hours, r.base_setup_minutes) !== this.minuteValue(r.base_setup_minutes)) return true
      if (this.normMinutes(r.unit_hours, r.base_unit_minutes) !== this.minuteValue(r.base_unit_minutes)) return true
      return this.stdView && ((r.performance_customized && !r._reverted) || this.stdPerformanceChanged(r))
    },
    stdBaseHours(r) {
      const setup = r.base_setup_minutes === null || r.base_setup_minutes === undefined ? '未设' : this.minutesToHoursText(r.base_setup_minutes) + 'h'
      const unit = r.base_unit_minutes === null || r.base_unit_minutes === undefined ? '未设' : this.minutesToHoursText(r.base_unit_minutes) + 'h'
      return `准备 ${setup} · 单件 ${unit}`
    },
    stdBasePerf(r) {
      const source = r.base_performance_source
      if (source === 'zero') return '明确不计'
      const pct = basePricingText(r)
      const label = { bom: '本BOM', category: '分类模板', default: '默认模板' }[source]
      return label ? `${pct} · ${label}` : pct
    },
    stdResolvedText(r) {
      if (r.performance_mode === 'bom' && this.tech.status === 'pending') return this.stdBasePerf(r)
      if (r.performance_mode === 'override') {
        return pricingIssue(r) || pricingText(pricingPayload(r)) + ' · 本单'
      }
      if (r.performance_mode === 'zero') return '明确不计（本单）'
      if (!['inherit', 'bom'].includes(r._saved_mode)) return '保存后显示'
      const res = r.resolved || {}
      const price = pricingText(res)
      const label = { bom: '本BOM', category: '分类模板', default: '默认模板' }[res.source]
      return label ? `${price} · ${label}` : price
    },
    stdPillClass(r) {
      if (r.performance_mode === 'override' || r.performance_mode === 'zero') return 'ok'
      const source = r.performance_mode === 'bom' && this.tech.status === 'pending' ? r.base_performance_source : (r.resolved || {}).source
      if (source === 'missing' || !source) return 'muted'
      return source === 'zero' ? 'warn' : 'ok'
    },
    async saveStandards() {
      if (!this.stdEditable || this.saving || this.savingRouting || this.releasing) return
      // 服务端按提交的集合整体替换本单覆盖值：改动的行、已有本单覆盖的行都要提交，标了“恢复BOM”的行则省略以删除覆盖。
      const dirty = this.stdRows.filter(r => this.rowChanged(r) || (r.customized && !r._reverted))
      for (const r of dirty) {
        for (const [key, label] of [['setup_hours', '准备工时'], ['unit_hours', '单件工时']]) {
          const v = String(r[key] ?? '').trim()
          if (v !== '' && (!/^\d+(\.\d+)?$/.test(v) || Number(v) * 60 > 999999)) return this.$message.error(`「${r.operation_name}」的${label}须为不小于 0 的小时数，留空表示未设`)
        }
        const issue = this.stdEdit && pricingIssue(r)
        if (issue) return this.$message.error(`「${r.operation_name}」的${issue}`)
      }
      const standards = dirty.map(r => {
        const rec = { routing_operation_id: r.routing_operation_id }
        // 未改动且未覆盖的字段省略，继续跟随 BOM；不能因保存其他字段就固定当前基础值。
        for (const key of ['setup', 'unit']) {
          const minutes = this.normMinutes(r[key + '_hours'], r._reverted ? r['base_' + key + '_minutes'] : r[key + '_minutes'])
          if ((r[key + '_customized'] && !r._reverted) || minutes !== this.minuteValue(r['base_' + key + '_minutes'])) {
            rec[key + '_minutes'] = minutes
          }
        }
        if (this.stdEdit && r.performance_mode !== 'bom' && ((r.performance_customized && !r._reverted) || this.stdPerformanceChanged(r))) {
          Object.assign(rec, pricingPayload(r))
        }
        return rec
      })
      this.saving = true
      try {
        const { data } = await saveProductionTechBom(this.wo.id, {
          scope: 'standards', tech_version: this.tech.tech_version, operation_standards: standards
        })
        this.$message.success(data.message || '工时提成已保存')
        this.apply(data.data)
      } catch (e) {
        await this.handleWriteError(e, '工时提成保存失败')
      } finally {
        this.saving = false
      }
    },
    pickFile(target) {
      this.replaceTarget = target
      this.$refs.file.value = ''
      this.$refs.file.click()
    },
    async upload(ev) {
      const file = ev.target.files && ev.target.files[0]
      if (!file) return
      if (file.size > 50 * 1024 * 1024) return this.$message.error('工程图纸大小不能超过 50MB')
      const form = new FormData()
      form.append('file', file)
      if (this.replaceTarget) form.append('replace_drawing_id', this.replaceTarget.id)
      this.uploading = true
      const loading = this.$loading({ text: '正在上传工程图纸…' })
      try {
        const { data } = await uploadProductionDrawing(this.wo.id, form)
        this.$message.success(data.message || '工程图纸已上传')
        this.apply(data.data)
      } catch (e) {
        this.$message.error(errorText(e, '工程图纸上传失败'))
      } finally {
        loading.close()
        this.uploading = false
        this.replaceTarget = null
      }
    },
    async removeDrawing(g) {
      try {
        await this.$confirm(`确定删除工程图纸「${g.drawing_name} V${g.version_no}」？`, '删除图纸确认', {
          type: 'warning',
          confirmButtonText: '删除',
          cancelButtonText: '取消'
        })
        await deleteProductionDrawing(g.id)
        this.$message.success('工程图纸已删除')
        this.load()
      } catch (e) {
        if (!isCancel(e)) this.$message.error(errorText(e, '删除失败'))
      }
    },
    openBom() {
      // 弹窗中的行只对应打开时的版本，后台刷新不能把旧编辑内容配上新令牌。
      this.editVersion = this.tech.tech_version
      this.editRows = this.d.bom_lines.filter(r => r.change !== 'removed').map(r => ({
        uid: ++uid,
        base_line_id: r.base_line_id,
        base_component_item_id: r.base_component_item_id,
        base_qty: r.base_qty,
        base_name: r.base_item_name || r.component_item_name,
        component_item_id: r.component_item_id,
        cutting_mode: r.cutting_mode || 'none',
        qty: r.qty,
        loss_rate: r.loss_rate,
        fixed_qty: r.fixed_qty,
        target_routing_operation_id: r.target_routing_operation_id || null,
        remark: r.remark || '',
        item_name: r.component_item_name,
        item_code: r.component_item_code
      }))
      this.bomDialog = true
    },
    addLine() {
      this.editRows.push({
        uid: ++uid,
        base_line_id: null,
        base_component_item_id: null,
        base_qty: null,
        base_name: '',
        component_item_id: null,
        cutting_mode: 'none',
        qty: 1,
        loss_rate: 0,
        fixed_qty: 0,
        target_routing_operation_id: null,
        remark: '',
        item_name: '',
        item_code: ''
      })
    },
    addSelfItem() {
      if (!this.canAddSelf) return
      const item = this.d.item_self
      this.addLine()
      Object.assign(this.editRows[this.editRows.length - 1], {
        component_item_id: item.id, item_name: item.item_name, item_code: item.item_code, cutting_mode: item.cutting_mode,
        target_routing_operation_id: this.d.operations[0]?.routing_operation_id || null, remark: '本品标准件自用改装'
      })
    },
    itemLabel(item) { return [item.item_code, item.item_name].filter(Boolean).join(' / ') },
    isBaseCuttingLine(row) {
      return Boolean(row.base_line_id) && Number(row.component_item_id) === Number(row.base_component_item_id)
        && ['sheet', 'length'].includes(row.cutting_mode)
    },
    async openItemPicker(row) {
      if (!this.editable || this.saving) return
      this.itemPickerRow = row
      Object.assign(this.itemPicker, { visible: true, rows: [], total: 0, page: 1, perPage: 10 })
      this.loadItemPicker()
      if (!this.itemCategories.length) {
        try {
          const { data } = await getItemCategoryTree({ management_scope: 'factory' })
          this.itemCategories = data.data || []
        } catch (e) {
          this.itemCategories = []
          if (e.response?.status !== 403) this.$message.error(errorText(e, '物料分类加载失败'))
        }
      }
    },
    async loadItemPicker() {
      const sequence = ++this.itemPickerSequence
      this.itemPicker.loading = true
      try {
        const { keyword, category_id, item_type, page, perPage } = this.itemPicker
        const { data } = await searchProductionOptions('items', { keyword: keyword || undefined, category_id: category_id || undefined, item_type: item_type || undefined, page, per_page: perPage, purpose: 'routing' })
        if (sequence !== this.itemPickerSequence || !this.itemPicker.visible) return
        this.itemPicker.rows = data.data || []
        this.itemPicker.total = data.total || 0
      } catch (e) {
        if (sequence !== this.itemPickerSequence || !this.itemPicker.visible) return
        this.itemPicker.rows = []
        this.itemPicker.total = 0
        this.$message.error(errorText(e, '物料列表加载失败'))
      } finally { if (sequence === this.itemPickerSequence) this.itemPicker.loading = false }
    },
    selectBomItem(item) {
      const row = this.itemPickerRow
      if (!this.editable || this.saving || !row || !this.editRows.includes(row)) return
      if (item.manufacturing_strategy === 'phantom' || item.is_phantom) return this.$message.warning('虚拟件不能直接加入定制 BOM，请选择实际标准件或自制半成品')
      const cuttingMode = item.cutting_mode || (item.is_length_cut_material ? 'length' : 'none')
      const isCutting = ['sheet', 'length'].includes(cuttingMode)
      if (isCutting && (!row.base_line_id || Number(item.id) !== Number(row.base_component_item_id))) {
        this.$message.warning('板材／管材下料物料不能在定制 BOM 中直接新增或替换；请在正式 BOM 中维护下料尺寸与原材规格，再于工单切换 BOM 版本。')
        return
      }
      Object.assign(row, { component_item_id: item.id, item_name: item.item_name, item_code: item.item_code, cutting_mode: cuttingMode })
      // 回选基准下料物料时恢复冻结用量，不能带入此前普通物料的编辑数量。
      if (isCutting) row.qty = row.base_qty
      this.itemPicker.visible = false
    },
    async saveBom(confirmed) {
      if (!this.editable || this.saving || this.savingRouting || this.releasing) return
      if (confirmed && (!this.d.routing || this.routingDirty)) return this.$message.warning('请先暂存草稿，并选择保存工艺路线后再确认定制 BOM')
      const bad = this.editRows.findIndex(r => !r.component_item_id || !(Number(r.qty) > 0))
      if (!this.editRows.length) return this.$message.error('定制 BOM 至少须包含一行有效物料')
      if (bad >= 0) return this.$message.error(`第 ${bad + 1} 行请选择物料并输入大于 0 的定额用量`)
      this.saving = true
      try {
        const lines = this.editRows.map(r => ({
          base_line_id: r.base_line_id || null,
          component_item_id: r.component_item_id,
          qty: r.qty,
          loss_rate: r.loss_rate || 0,
          fixed_qty: r.fixed_qty || 0,
          target_routing_operation_id: r.target_routing_operation_id || null,
          remark: r.remark || null
        }))
        const { data } = await saveProductionTechBom(this.wo.id, { scope: 'materials', tech_version: this.editVersion, lines, confirmed })
        this.$message.success(data.message || (confirmed ? '定制 BOM 已确认' : '草稿已暂存'))
        this.bomDialog = false
        this.apply(data.data)
      } catch (e) {
        await this.handleWriteError(e, '定制 BOM 保存失败')
      } finally {
        this.saving = false
      }
    },
    async release() {
      if (!this.canRelease) return this.$message.warning('下发前校验尚有未达标项，暂不可下发')
      const id = this.wo.id
      const version = this.tech.tech_version
      try {
        await this.$confirm(
          '确认下发车间？下发后将锁定定制 BOM，已有设备编号会保留。',
          '下发车间确认',
          { type: 'warning', confirmButtonText: '确认下发', cancelButtonText: '取消' }
        )
      } catch {
        return
      }
      if (this.wo.id !== id || this.releasing) return
      this.releasing = true
      try {
        const { data } = await releaseProductionTech(id, { remark: this.remark || null, tech_version: version })
        this.$message.success(data.message || '工艺已成功下发车间')
        this.apply(data.data)
      } catch (e) {
        await this.handleWriteError(e, '工艺下发失败')
      } finally {
        this.releasing = false
      }
    }
  }
}
</script>

<style scoped>
.tech-detail-page {
  min-width: 0;
  overflow-wrap: anywhere;
  min-height: calc(100vh - 52px);
  padding: 16px 20px 30px;
  background: #f8fafc;
  color: #1e293b;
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
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.btn-back {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-back:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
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
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}
.qty-tag {
  font-size: 14px;
  font-weight: 700;
  color: #008b4b;
  margin-right: 4px;
}
.urgent-tag {
  margin-left: 2px;
}
.sub-row {
  display: flex;
  gap: 14px;
  font-size: 12px;
  color: #64748b;
  flex-wrap: wrap;
}
.sub-row b {
  color: #1e293b;
}
.mono-code {
  font-family: "DejaVu Sans Mono", Menlo, Consolas, monospace;
}
.head-actions {
  min-width: 0;
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  gap: 10px;
}
.btn-ghost {
  border-color: #cbd5e1 !important;
  color: #334155 !important;
}
.btn-ghost:hover {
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

/* 布局网格 */
.page-body {
  box-sizing: border-box;
}
.layout-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 16px;
  align-items: start;
}
.main-column, .side-column {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

/* 内容卡片规范 */
.content-card {
  min-width: 0;
  box-sizing: border-box;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 16px 20px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}
.card-title-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
  flex-wrap: wrap;
  gap: 8px;
}
.section-title {
  min-width: 0;
  flex-wrap: wrap;
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: #1e293b;
  display: flex;
  align-items: center;
  gap: 8px;
  padding-left: 10px;
  border-left: 3px solid #008b4b;
}
.section-title small {
  font-size: 12px;
  color: #64748b;
  font-weight: 400;
}
.title-left {
  min-width: 0;
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  gap: 8px;
}
.title-right {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

/* 提示条 */
.notice-alert {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 14px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #00763f;
  font-size: 12px;
  margin-bottom: 12px;
}
.notice-alert i {
  font-size: 15px;
  color: #008b4b;
}
.standalone-guide {
  align-items: flex-start;
}
.standalone-guide > div {
  min-width: 0;
  overflow-wrap: anywhere;
}
.standalone-guide p {
  margin: 4px 0;
  line-height: 1.7;
}
.standalone-links {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 14px;
}

/* 需求卡片 */
.custom-desc-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px 14px;
  line-height: 1.7;
  font-size: 13px;
  color: #334155;
  white-space: pre-wrap;
}
.config-tags {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  margin-top: 10px;
}
.config-chip {
  font-size: 12px;
  background: #f1f5f9;
  color: #475569;
  padding: 3px 10px;
  border-radius: 12px;
}
.attachment-list {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
  margin-top: 10px;
  font-size: 12px;
}
.attachment-list .theme-link,
.history-item .theme-link {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
  overflow-wrap: anywhere;
}
.theme-link {
  color: #008b4b;
  font-weight: 500;
  cursor: pointer;
  text-decoration: none;
}
.theme-link:hover {
  color: #00763f;
  text-decoration: underline;
}
.danger-link {
  color: #ef4444 !important;
  cursor: pointer;
}
.danger-link:hover {
  text-decoration: underline;
}

/* 图纸卡片 */
.drawing-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}
.drawing-card {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  background: #ffffff;
}
.drawing-thumb {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 96px;
  box-sizing: border-box;
  min-width: 0;
  border: 0;
  cursor: pointer;
  background: #f1f5f9;
  color: #64748b;
  font-size: 12px;
  text-decoration: none;
  padding: 6px 8px;
  text-align: center;
}
.drawing-thumb img {
  max-width: 100%;
  max-height: 96px;
  object-fit: contain;
}
.file-icon-box {
  display: flex;
  align-items: center;
  gap: 4px;
  word-break: break-all;
}
.file-icon-box i {
  font-size: 18px;
  color: #008b4b;
}
.drawing-info {
  padding: 8px 10px;
}
.drawing-name {
  font-size: 12px;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.ver-badge {
  color: #008b4b;
  font-weight: 600;
}
.drawing-meta {
  font-size: 11px;
  color: #64748b;
  margin-top: 2px;
}
.drawing-ops {
  display: flex;
  gap: 12px;
  margin-top: 6px;
  font-size: 12px;
}
.drawing-upload-card {
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 140px;
  color: #64748b;
  cursor: pointer;
  background: #f8fafc;
  transition: all 0.2s;
  padding: 10px;
  text-align: center;
}
.drawing-upload-card i {
  font-size: 24px;
  color: #008b4b;
  margin-bottom: 4px;
}
.upload-title {
  font-weight: 600;
  color: #334155;
  font-size: 13px;
}
.upload-sub {
  font-size: 11px;
  color: #94a3b8;
  margin-top: 2px;
}
.drawing-upload-card:hover {
  border-color: #008b4b;
  background: #f0fdf4;
}
.hidden-file-input {
  display: none;
}
.history-section {
  margin-top: 10px;
  font-size: 12px;
}
.history-list {
  margin-top: 6px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding-left: 12px;
}
.history-item {
  font-size: 12px;
}

/* BOM 表格与差异 */
.base-bom-desc {
  font-size: 12px;
  color: #64748b;
}
.btn-theme-plain {
  border-color: #008b4b !important;
  color: #008b4b !important;
  background: #ffffff !important;
}
.btn-theme-plain:hover {
  background: #f0fdf4 !important;
}
.bom-diff-summary {
  display: flex;
  gap: 8px;
  margin-bottom: 10px;
  flex-wrap: wrap;
}
.diff-tag {
  font-size: 11px;
  padding: 2px 8px;
  border-radius: 4px;
  font-weight: 500;
}
.diff-changed {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
}
.diff-added {
  background: #f0fdf4;
  color: #15803d;
  border: 1px solid #bbf7d0;
}
.diff-removed {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}
.diff-same {
  background: #f1f5f9;
  color: #475569;
  border: 1px solid #e2e8f0;
}

.table-shell {
  container-type: inline-size;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  overflow-x: auto;
}
.bom-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.bom-table th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  text-align: left;
  padding: 8px 10px;
  border-bottom: 1px solid #e2e8f0;
  white-space: nowrap;
}
.bom-table td {
  padding: 8px 10px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: top;
}
.row-changed {
  background: #fffdf5;
}
.row-added {
  background: #f8fdfa;
}
.row-removed {
  background: #fff8f7;
}
.row-removed td:not(:first-child) {
  text-decoration: line-through;
  color: #ef4444;
}
.change-tag {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  text-align: center;
}
.tag-changed {
  background: #fef3c7;
  color: #92400e;
}
.tag-added {
  background: #dcfce7;
  color: #166534;
}
.tag-removed {
  background: #fee2e2;
  color: #991b1b;
}
.tag-same {
  background: #f1f5f9;
  color: #64748b;
}
.row-same-toggle td {
  background: #fafbfc;
  padding: 10px;
}
.fold-bar {
  margin-top: 8px;
  text-align: right;
  font-size: 12px;
}

/* 工艺路线 */
.routing-box {
  min-width: 0;
  box-sizing: border-box;
  flex-wrap: wrap;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 14px;
  display: flex;
  gap: 12px;
  align-items: center;
  font-size: 13px;
}
.routing-path {
  min-width: 0;
  overflow-wrap: anywhere;
  color: #475569;
}
.routing-editor {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}
.routing-select {
  flex: 1 1 300px;
  min-width: 0;
  max-width: 100%;
}
.routing-editor > .el-button {
  flex: 0 0 auto;
  margin: 0;
}
.routing-tip {
  margin: 6px 0 10px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.7;
  overflow-wrap: anywhere;
}

/* 侧边校验与操作卡片 */
.check-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 12px;
}
.check-item {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: #334155;
}
.check-ok {
  color: #008b4b;
  font-size: 16px;
}
.check-fail {
  color: #ef4444;
  font-size: 16px;
}
.check-warn {
  color: #f59e0b;
  font-size: 16px;
}
.release-remark {
  margin-bottom: 12px;
}
.btn-release {
  width: 100%;
  font-weight: 600;
  background: #008b4b !important;
  border-color: #008b4b !important;
}
.btn-release:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}
.tip-text {
  font-size: 12px;
  color: #64748b;
  line-height: 1.6;
  margin-top: 10px;
}
.released-info {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  font-size: 12px;
  color: #008b4b;
  line-height: 1.6;
}

/* 日志卡片 */
.log-item {
  padding: 6px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 12px;
  line-height: 1.5;
  color: #475569;
  display: grid;
  grid-template-columns: 55px 76px minmax(0, 1fr);
  gap: 6px;
}
.log-date {
  color: #94a3b8;
}
.log-item > * {
  min-width: 0;
  overflow-wrap: anywhere;
}
.log-operator {
  color: #334155;
  font-weight: 500;
}
.empty-tip {
  color: #94a3b8;
  font-size: 12px;
  text-align: center;
  padding: 16px 0;
}
.flow-tip-card {
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.flow-tip-text {
  margin: 0;
  font-size: 12px;
  color: #00763f;
  line-height: 1.7;
}

/* 弹窗样式 */
.dialog-notice {
  align-items: flex-start;
  display: flex;
  gap: 6px;
  padding: 8px 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  color: #00763f;
  font-size: 12px;
  margin-bottom: 12px;
}
.bom-edit-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px 12px;
  min-width: 0;
}
.bom-edit-tip {
  margin: 8px 0 12px;
  font-size: 12px;
  line-height: 1.7;
  color: #64748b;
  overflow-wrap: anywhere;
}
.production-tech-bom-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.production-tech-bom-actions .el-button {
  margin: 0;
}
.edit-mode .el-select {
  width: 100%;
  min-width: 0;
}
.dialog-table-wrap {
  max-height: 60vh;
  overflow-y: auto;
}
.bom-table.edit-mode td {
  vertical-align: middle;
  padding: 6px 8px;
}
.num-input {
  width: 100%;
}
.sub-indicator {
  font-size: 11px;
  margin-top: 2px;
}
.add-line-btn {
  margin-top: 10px;
}

@media (max-width: 1280px) {
  .layout-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .drawing-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 767px) {
  .drawing-grid {
    grid-template-columns: 1fr;
  }
  .page-head {
    padding: 12px 14px;
  }
  .title-row {
    flex-direction: column;
    align-items: flex-start;
  }
}
.std-table .row-custom td {
  background: #f0fdf4;
}
.stage-name {
  color: #008b4b;
  overflow-wrap: anywhere;
}
.capability-note {
  display: block;
  margin-top: 4px;
  line-height: 1.45;
  color: #64748b;
}
@container (max-width: 1340px) {
  .std-table,
  .std-table tbody {
    display: block;
  }
  .std-table thead {
    display: none;
  }
  .std-table tr {
    display: grid;
    grid-template-columns: 40px repeat(2, minmax(0, 1fr)) minmax(0, 1.45fr) repeat(2, minmax(0, 1fr));
    border-bottom: 1px solid #e2e8f0;
  }
  .std-table td {
    min-width: 0;
    padding: 7px 5px;
    overflow-wrap: anywhere;
    border-bottom: 0;
  }
  .std-table td[data-label]::before {
    display: block;
    color: #64748b;
    margin-bottom: 4px;
    content: attr(data-label);
  }
  .std-table .stage-name {
    grid-column: 3;
  }
  .std-table .text-secondary.small {
    grid-column: 4;
  }
  .std-table .mode-cell {
    grid-column: 1 / 4;
  }
  .std-table .perf-mode-group {
    display: flex;
    flex-wrap: wrap;
  }
  .std-table .perf-mode-group ::v-deep .el-radio-button__inner {
    padding: 6px;
  }
}
.std-pill {
  display: inline-block;
  padding: 1px 8px;
  border-radius: 10px;
  font-size: 12px;
  background: #f3f4f6;
  color: #6b7280;
}
.std-pill.ok {
  background: #f0fdf4;
  color: #15803d;
}
.std-pill.warn {
  background: #fffbeb;
  color: #b45309;
}
.std-pill.muted {
  color: #9ca3af;
}
.perf-mode-group ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #008b4b;
  border-color: #008b4b;
  box-shadow: -1px 0 0 0 #008b4b;
}

::v-deep .production-tech-bom-dialog {
  max-width: calc(100vw - 32px);
  min-width: 0;
  box-sizing: border-box;
}
.routing-select ::v-deep .production-tech-routing-options {
  width: min(720px, 100%);
  min-width: 0 !important;
  max-width: calc(100vw - 48px);
  box-sizing: border-box;
}
.routing-select ::v-deep .production-tech-routing-options .el-select-dropdown__item {
  height: auto;
  padding: 10px 14px;
  white-space: normal;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.routing-select ::v-deep .production-tech-routing-options .el-select-dropdown__item.selected {
  color: #008b4b;
  background: #f0fdf4;
}
.production-tech-routing-option-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 10px;
}
.production-tech-routing-option-head > span:first-child {
  min-width: 0;
}
.production-tech-routing-option-path {
  margin-top: 3px;
  color: #64748b;
  font-size: 12px;
}
.production-tech-routing-option-reason {
  color: #b45309;
  font-size: 12px;
}
</style>
