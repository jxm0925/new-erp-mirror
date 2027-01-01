<template>
  <section class="packing-panel" v-loading="loading">
    <div v-if="!operationOnly" class="packing-head">
      <h3>发货作业</h3>
      <div class="packing-actions">
        <div v-if="editable && $can('sales_order.shipment.packing.configure')" class="packing-remedy">
          <el-button size="small" icon="el-icon-setting" :disabled="busy || (!pendingPlan && !!serialNotice)" @click="openPlan">{{ pendingPlan ? '查询原方案结果' : '设置发货作业及包裹' }}</el-button>
          <small>正常由小程序现场合包，仅补救使用</small>
        </div>
        <el-button size="small" icon="el-icon-refresh" :disabled="busy" @click="load">刷新</el-button>
      </div>
    </div>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <el-alert v-if="editable && serialNotice" :title="serialNotice" type="warning" :closable="false" show-icon />
    <div v-if="stageNotes.length" class="packing-stage-notes">
      <h4>工序备注</h4>
      <el-table :data="stageNotes" size="small" border>
        <el-table-column prop="label" label="阶段" width="80" />
        <el-table-column label="销售备注" min-width="180">
          <template slot-scope="{ row }">
            <div v-for="note in row.sales_notes" :key="note.id" class="packing-note-content">
              <span v-if="row.sales_notes.length > 1" class="packing-note-muted">{{ noteLineName(note) }}： </span>{{ note.content || '无' }}
              <div v-if="note.is_modified" class="packing-note-history"><el-tag type="warning" size="mini">销售已修改</el-tag> 原内容：{{ note.previous_content || '无' }}</div>
            </div>
            <span v-if="!row.sales_notes.length" class="packing-note-muted">无</span>
          </template>
        </el-table-column>
        <el-table-column label="主管备注" min-width="180">
          <template slot-scope="{ row }"><div class="packing-note-content">{{ row.supervisor_note && row.supervisor_note.content || '无' }}</div></template>
        </el-table-column>
        <el-table-column v-if="canEditSupervisorNotes" label="操作" width="130">
          <template slot-scope="{ row }">
            <el-button v-if="row.editable" type="text" size="mini" icon="el-icon-edit" :disabled="loading || busy" @click="openStageNote(row)">主管备注</el-button>
            <span v-else class="packing-note-muted">已有完工作业</span>
          </template>
        </el-table-column>
      </el-table>
    </div>
    <div v-for="line in blockedProductionLines" :key="'continuation-' + line.shipment_line_id" class="packing-continuation">
      <strong>{{ line.product_name || line.item_name }}</strong>
      <p v-for="message in line.production_blockers" :key="message">{{ message }}</p>
    </div>
    <el-alert v-for="line in blockedRouteLines" :key="'route-blocker-' + line.shipment_line_id" :title="`商品 ${line.product_name || line.item_name}：尚未配置发货工艺路线，请先在「设置发货作业及包裹」中选择本次发货工艺版本，再安排后续作业。`" type="warning" :closable="false" show-icon />
    <el-table v-if="!operationOnly" :data="operations" border size="small" class="packing-table">
      <el-table-column label="包裹编号 / 工序" min-width="156">
        <template slot-scope="{ row }">
          <div>{{ row.package_no || '—' }}</div>
          <strong>{{ operationTitle(row) }}</strong>
          <div v-if="row.capabilities" class="operation-meta">{{ capabilitySummary(row) }}</div>
          <div v-if="row.next_step" class="packing-note-muted">{{ nextLabel(row.next_step) }}</div>
          <el-tag v-if="isPublicSnapshot(row.is_public_snapshot)" size="mini" type="success">公共工序</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="产品及数量" min-width="140"><template slot-scope="{ row }"><div v-for="content in row.contents" :key="content.id">{{ content.product_name || content.item_name }} · {{ qty(content.base_qty) }}<span v-if="content.packaging_scheme_name"> · {{ content.packaging_scheme_name }}</span></div></template></el-table-column>
      <el-table-column label="接单人 / 状态" min-width="92">
        <template slot-scope="{ row }">
          <div>{{ ownerName(row) }}</div>
          <el-tag size="mini" :type="row.status === 'COMPLETED' ? 'success' : 'warning'">{{ statusText(row.status) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="销售备注" min-width="96"><template slot-scope="{ row }"><div class="packing-note-content">{{ row.operation_notes && row.operation_notes.sales_note && row.operation_notes.sales_note.content || '无' }}</div></template></el-table-column>
      <el-table-column label="主管备注" min-width="96"><template slot-scope="{ row }"><div class="packing-note-content">{{ operationSupervisorContent(row) || '无' }}</div></template></el-table-column>
      <el-table-column label="操作" :width="canEditSupervisorNotes ? 224 : 134" fixed="right" align="center">
        <template slot-scope="{ row }">
          <div class="packing-note-actions">
            <el-button type="text" icon="el-icon-view" @click="openOperation(row)">查看作业</el-button>
            <el-button v-if="row.allowed_actions && row.allowed_actions.claim && $can('sales_order.shipment.packing.execute')" type="text" :disabled="busy" @click="execute(row, 'claim')">接单</el-button>
            <el-button v-if="canEditOperationNote(row)" type="text" icon="el-icon-edit" :disabled="loading || busy" @click="openOperationNote(row)">主管备注</el-button>
          </div>
        </template>
      </el-table-column>
    </el-table>
    <div v-if="!operationOnly" class="packing-pager"><el-pagination background :current-page="page" :page-size="10" :total="total" layout="total, prev, pager, next" @current-change="changePage" /></div>

    <el-dialog :title="`主管备注 · ${supervisorNote.title}`" :visible.sync="supervisorNote.visible" append-to-body width="min(520px, calc(100vw - 32px))" custom-class="shipment-packing-dialog" :close-on-click-modal="false" :show-close="!supervisorNote.saving" :close-on-press-escape="!supervisorNote.saving">
      <el-form label-position="top" size="small" class="packing-note-form">
        <el-form-item label="销售备注（只读）"><div class="packing-note-content">{{ supervisorNote.salesContent || '无' }}</div></el-form-item>
        <el-form-item label="主管备注"><el-input v-model="supervisorNote.content" type="textarea" :rows="4" maxlength="1000" show-word-limit :disabled="supervisorNote.saving" placeholder="选填，如有特殊要求写这里" /></el-form-item>
      </el-form>
      <el-alert v-if="supervisorNote.error" :title="supervisorNote.error" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="supervisorNote.saving" @click="supervisorNote.visible = false">取消</el-button><el-button size="small" type="success" :loading="supervisorNote.saving" @click="saveSupervisorNote">保存</el-button></span>
    </el-dialog>

    <el-dialog title="设置发货作业及包裹" :visible.sync="planOpen" append-to-body width="min(1100px, calc(100vw - 32px))" top="5vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy">
      <div v-if="pendingPlan" class="packing-notice">上次保存结果待确认，当前内容已锁定。</div>
      <section v-if="!executionOnly && $can('sales_order.shipment.packing.configure')" class="packing-route-settings">
        <h4>本次发货工艺版本</h4>
        <div v-for="line in openRequirements.filter(row => row.packing_required)" :key="'route-' + line.shipment_line_id" class="packing-route-entry">
          <strong>{{ line.product_name || line.item_name }} / {{ line.batch_no }}</strong>
          <p>来源版本：{{ routeLabel(line.packing_route) }}</p>
          <el-alert v-if="line.requires_route_selection && !routeSelections[line.shipment_line_id]" title="尚未配置发货工艺路线，请选择本次发货工艺版本。" type="warning" :closable="false" show-icon />
          <template v-if="routeSelections[line.shipment_line_id]">
            <p>本次选用：{{ routeSelections[line.shipment_line_id].pending_snapshot ? '已提交，等待回读确认版本' : routeLabel(routeSelections[line.shipment_line_id].packing_route) }}</p>
            <el-input v-model.trim="routeSelections[line.shipment_line_id].reason" type="textarea" :rows="2" maxlength="500" :disabled="busy || pendingPlan" placeholder="请填写本次选用该包装版本的原因" />
            <template v-if="!routeSelections[line.shipment_line_id].pending_snapshot">
              <el-table v-if="routeMaterialPreview(routeSelections[line.shipment_line_id]).length" :data="routeMaterialPreview(routeSelections[line.shipment_line_id])" border size="mini" class="packing-route-materials">
                <el-table-column prop="version_label" label="版本" width="100" />
                <el-table-column prop="operation_name" label="工序" min-width="110" />
                <el-table-column label="参考包装材料" min-width="180"><template slot-scope="{row}">{{ row.item_code }} {{ row.item_name }}</template></el-table-column>
                <el-table-column prop="base_qty_per_output_unit" label="每件参考用量" width="115" />
              </el-table>
              <p v-if="!routeSelections[line.shipment_line_id].packaging_materials.length" class="packing-balance">本版本未配置参考包装材料。</p>
            </template>
          </template>
          <p v-else>本次沿用来源版本。</p>
          <p v-if="line.pre_packing_completed" class="packing-balance">预包前序已完成，沿用原工艺和作业记录，可继续安排包裹。</p>
          <template v-else>
            <el-button size="small" :disabled="busy || pendingPlan" @click="openRoutePicker(line)">选择本次发货版本</el-button>
            <el-button v-if="routeSelections[line.shipment_line_id]" type="text" :disabled="busy || pendingPlan" @click="restoreRoute(line)">沿用来源版本</el-button>
          </template>
        </div>
      </section>
      <div v-for="parcel in lockedPackages" :key="'locked-' + parcel.id" class="packing-parcel packing-parcel-locked">
        <div class="packing-parcel-head"><b>{{ parcel.package_no }}</b><span class="packing-balance">{{ parcel.package_status === 'shipped' ? '已发出' : '已开工' }}，保持不变</span></div>
        <div v-for="(content, contentIndex) in parcel.contents" :key="contentIndex" class="packing-balance">{{ lineName(content.shipment_line_id) }} × {{ qty(content.base_qty) }}<template v-if="(content.inventory_serial_ids || []).length">（{{ serialNames(content) }}）</template></div>
      </div>
      <div v-if="planReady && !openRequirements.length" class="packing-notice">这张发货单的明细都已在开工或已发出的包裹里，不需要再设置。</div>
      <div v-for="(parcel, parcelIndex) in planPackages" :key="parcel.uid" class="packing-parcel">
        <div class="packing-parcel-head"><b>{{ lockedPackages.length ? '新包裹' : '包裹' }} {{ parcelIndex + 1 }}</b><el-button type="text" class="packing-danger" :disabled="busy || pendingPlan" @click="planPackages.splice(parcelIndex, 1)">移除包裹</el-button></div>
        <div class="packing-grid">
          <label>包裹编号<el-input v-model.trim="parcel.package_no" size="small" :disabled="busy || pendingPlan" /></label>
          <label>承运商<el-input v-model.trim="parcel.carrier_name" size="small" :disabled="busy || pendingPlan" /></label>
          <label>运单号<el-input v-model.trim="parcel.tracking_no" size="small" :disabled="busy || pendingPlan" /></label>
        </div>
        <div class="packing-table-scroll">
          <el-table :data="parcel.contents" border size="mini">
            <el-table-column label="本次发货产品 / 来源批次" min-width="235"><template slot-scope="{ row }"><el-select v-model="row.shipment_line_id" size="small" :disabled="busy || pendingPlan" @change="resetContent(row)"><el-option v-for="line in openRequirements" :key="line.shipment_line_id" :value="line.shipment_line_id" :label="`${line.product_name || line.item_name} / ${line.batch_no} / ${qty(line.base_qty)}`" /></el-select></template></el-table-column>
            <el-table-column label="包装方案 / 工序顺序" min-width="155">
              <template slot-scope="{ row }">
                <template v-if="requirement(row).schemes.length">
                  <el-select v-model="row.packaging_scheme_id" size="small" :disabled="busy || pendingPlan" placeholder="请选择">
                    <el-option v-for="scheme in requirement(row).schemes" :key="scheme.id" :value="scheme.id" :label="scheme.name || '默认方案'" />
                  </el-select>
                  <div v-for="scheme in requirement(row).schemes" :key="scheme.id" class="scheme-steps" :class="{ selected: scheme.id === row.packaging_scheme_id }">
                    <template v-if="scheme.operations && scheme.operations.length">
                      <strong v-if="requirement(row).schemes.length > 1">{{ scheme.name || '默认方案' }} · </strong>{{ schemeSteps(scheme) }}
                    </template>
                  </div>
                </template>
                <span v-else>{{ requirement(row).requires_route_selection && !routeSelections[row.shipment_line_id] ? '请先选择本次发货工艺' : '无需包装方案' }}</span>
              </template>
            </el-table-column>
            <el-table-column label="数量" width="125"><template slot-scope="{ row }"><el-input-number v-model="row.base_qty" size="mini" :min="0" :max="Number(requirement(row).base_qty || 0)" :precision="8" :controls="false" :disabled="busy || pendingPlan || requirement(row).serial_tracking_mode === 'required'" /></template></el-table-column>
            <el-table-column label="设备编号 / 序列号" min-width="210"><template slot-scope="{ row }"><el-select v-if="(requirement(row).serial_ids || []).length" v-model="row.inventory_serial_ids" multiple size="small" :disabled="busy || pendingPlan" @change="changeContentSerials(row)"><el-option v-for="serial in requirement(row).serials" :key="serial.id" :value="Number(serial.id)" :label="serial.serial_no" /></el-select><span v-else>—</span></template></el-table-column>
            <el-table-column label="操作" width="70"><template slot-scope="{ $index }"><el-button type="text" class="packing-danger" :disabled="busy || pendingPlan" @click="parcel.contents.splice($index, 1)">移除</el-button></template></el-table-column>
          </el-table>
        </div>
        <el-button size="mini" icon="el-icon-plus" :disabled="busy || pendingPlan" @click="parcel.contents.push(newContent())">添加产品</el-button>
      </div>
      <el-button v-if="openRequirements.length" size="small" icon="el-icon-plus" :disabled="busy || pendingPlan" @click="addParcel">添加包裹</el-button>
      <div v-for="line in openRequirements" :key="line.shipment_line_id" class="packing-balance">{{ line.product_name || line.item_name }} / {{ line.batch_no }}：已分配 {{ allocated(line.shipment_line_id) }} / {{ line.locked_base_qty ? '待装 ' + qty(line.base_qty) + '（本次发货 ' + qty(line.total_base_qty) + '）' : '本次发货 ' + qty(line.base_qty) }}</div>
      <el-alert v-if="planError" :title="planError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="busy" @click="planOpen = false">关闭</el-button><el-button type="success" size="small" :disabled="(!planReady || !openRequirements.length) && !pendingPlan" :loading="busy" @click="savePlan">{{ pendingPlan ? '查询原操作结果' : '保存发货作业安排' }}</el-button></span>
    </el-dialog>

    <el-dialog title="选择本次发货工艺版本" :visible.sync="routePicker.visible" append-to-body width="min(1000px, calc(100vw - 32px))" top="8vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <div class="packing-search"><el-input v-model.trim="routePicker.keyword" size="small" clearable placeholder="工艺编号 / 名称" @keyup.enter.native="searchRoutes" @clear="searchRoutes" /><el-button size="small" type="success" @click="searchRoutes">查询</el-button></div>
      <el-alert v-if="routePicker.error" :title="routePicker.error" type="error" :closable="false" />
      <el-table :data="routePicker.rows" v-loading="routePicker.loading" border size="small" highlight-current-row @row-click="routePicker.current = $event">
        <el-table-column width="55"><template slot-scope="{row}"><el-radio :value="routePicker.current && routePicker.current.id" :label="row.id" @change="routePicker.current = row">&nbsp;</el-radio></template></el-table-column><el-table-column prop="routing_no" label="工艺编号" min-width="150" /><el-table-column prop="routing_name" label="工艺名称" min-width="180" /><el-table-column prop="version" label="版本" width="90" />
      </el-table>
      <div class="packing-pager"><el-pagination background :pager-count="5" :current-page="routePicker.page" :page-size="10" :total="routePicker.total" layout="total, prev, pager, next" :disabled="routePicker.loading" @current-change="routePage" /></div>
      <template v-if="routePicker.current">
        <p class="packing-balance">来源版本：{{ routeLabel(routePicker.line && routePicker.line.packing_route) }}；本次选择：{{ routeLabel(routePicker.current) }}</p>
        <el-table v-if="routeMaterialPreview(routePicker.current).length" :data="routeMaterialPreview(routePicker.current)" border size="mini">
          <el-table-column prop="version_label" label="版本" width="100" />
          <el-table-column prop="operation_name" label="工序" min-width="110" />
          <el-table-column label="参考包装材料" min-width="180"><template slot-scope="{row}">{{ row.item_code }} {{ row.item_name }}</template></el-table-column>
          <el-table-column prop="base_qty_per_output_unit" label="每件参考用量" width="115" />
        </el-table>
        <p v-if="!(routePicker.current.packaging_materials || []).length" class="packing-balance">本版本未配置参考包装材料。</p>
      </template>
      <span slot="footer"><el-button size="small" @click="routePicker.visible = false">取消</el-button><el-button size="small" type="success" :disabled="routePicker.loading || !routePicker.current || busy || pendingPlan" @click="chooseRoute">确定选择</el-button></span>
    </el-dialog>

    <el-dialog :title="operationTitle(activeOperation)" :visible.sync="operationOpen" append-to-body width="min(850px, calc(100vw - 32px))" top="5vh" custom-class="shipment-packing-dialog" :show-close="!busy" :close-on-press-escape="!busy" :close-on-click-modal="false">
      <div v-if="activeOperation.capabilities" class="operation-meta">{{ capabilitySummary(activeOperation) }}</div>
      <div v-if="activeOperation.next_step" class="packing-note-muted">{{ nextLabel(activeOperation.next_step) }}</div>
      <el-tag v-if="isPublicSnapshot(activeOperation.is_public_snapshot)" size="mini" type="success">公共工序</el-tag>
      <div class="packing-grid"><div>包裹：{{ activeOperation.package_no }}</div><div>状态：{{ statusText(activeOperation.status) }}</div><div>接单人：{{ ownerName(activeOperation) }}</div></div>
      <div v-for="content in activeOperation.contents" :key="content.id" class="packing-balance">{{ content.product_name || content.item_name }} · {{ qty(content.base_qty) }}<span v-if="content.packaging_scheme_name"> · {{ content.packaging_scheme_name }}</span><div v-if="content.serial_nos && content.serial_nos.length">{{ content.serial_nos.join('、') }}</div></div>
      <template v-if="(activeOperation.serial_results || []).length">
        <h4>本次作业设备</h4>
        <el-table :data="activeOperation.serial_results" border size="small">
          <el-table-column width="55"><template slot-scope="{ row }"><el-checkbox :value="operationSerialIds.includes(row.inventory_serial_id)" :disabled="busy || pendingOperation || !serialSelectable(row)" @change="toggleOperationSerial(row, $event)" /></template></el-table-column>
          <el-table-column prop="serial_no" label="设备序列号" min-width="170" />
          <el-table-column label="本道结果" min-width="110"><template slot-scope="{ row }">{{ serialStatus(row.status) }}</template></el-table-column>
          <el-table-column label="本道检验" width="100"><template slot-scope="{ row }">{{ row.quality_result === 'passed' ? '合格' : (row.quality_result === 'failed' ? '不合格' : '未检验') }}</template></el-table-column>
          <el-table-column prop="location_name" label="当前位置" min-width="130" />
        </el-table>
      </template>
      <h4>参与人员及实际工时</h4>
      <el-table :data="activeOperation.participants || []" border size="small"><el-table-column prop="name" label="人员" /><el-table-column label="身份"><template slot-scope="{ row }">{{ row.role === 'OWNER' ? '接单人' : '协同人' }}{{ row.is_active ? '' : '（已移除）' }}</template></el-table-column><el-table-column prop="actual_labor_minutes" label="实际工时（分钟）" /><el-table-column label="计时状态"><template slot-scope="{ row }">{{ row.is_timing ? '计时中' : '已暂停' }}</template></el-table-column></el-table>
      <PackingLaborPanel v-if="activeOperation.labor" :labor="activeOperation.labor" :busy="busy || laborLoading || pendingOperation" @page="loadPackingLabor" />
      <template v-if="activeOperation.kitting">
        <h4>{{ operationTitle(activeOperation) }} · 齐套核对</h4>
        <el-alert :title="activeOperation.kitting.confirmed ? '已核对齐全' : kittingPrompt" :type="activeOperation.kitting.confirmed ? 'success' : 'warning'" :closable="false" />
        <el-table :data="activeOperation.kitting.products" border size="small">
          <el-table-column prop="item_name" label="整机 / 随货配件" min-width="150" />
          <el-table-column label="需要数量" width="130"><template slot-scope="{row}">{{ row.required_qty }} {{ row.unit_name }}</template></el-table-column>
          <el-table-column label="设备编号" min-width="150"><template slot-scope="{row}">{{ (row.serial_nos || []).join('、') || '—' }}</template></el-table-column>
          <el-table-column label="备货状态" width="130"><template slot-scope="{row}">{{ row.prepared ? '已备至待发区' : '待仓库交付' }}</template></el-table-column>
          <el-table-column label="缺项领用" width="110"><template slot-scope="{row}"><el-button v-if="activeOperation.kitting.can_request_products && $can('sales_order.shipment.packing.execute')" type="text" :disabled="busy || pendingOperation" @click="requestProduct(row)">填写缺少数量</el-button></template></el-table-column>
        </el-table>
        <el-table v-if="!actualMaterialMode && activeOperation.kitting.materials.length" :data="activeOperation.kitting.materials" border size="small">
          <el-table-column prop="item_name" label="包装材料" /><el-table-column prop="unit_name" label="单位" width="75" /><el-table-column prop="required_qty" label="需要数量" /><el-table-column prop="received_qty" label="已领数量" /><el-table-column prop="shortage_qty" label="缺少数量" />
        </el-table>
        <el-alert v-if="activeOperation.kitting.products_pending" title="产品缺项申请待仓库处理，交付后再核对齐套" type="warning" :closable="false" />
        <el-alert v-if="activeOperation.outbound && activeOperation.outbound.products && activeOperation.outbound.products.status === 'rejected'" :title="'产品领用被驳回：' + (activeOperation.outbound.products.review_reason || '')" type="warning" :closable="false" />
        <el-button v-if="activeOperation.outbound && activeOperation.outbound.products && activeOperation.outbound.products.can_withdraw && $can('sales_order.shipment.packing.execute')" size="small" :disabled="busy || pendingOperation" @click="execute(activeOperation, 'withdraw_outbound', {application_id: activeOperation.outbound.products.id})">撤回产品领用申请</el-button>
        <el-button v-if="activeOperation.kitting.can_confirm && $can('sales_order.shipment.packing.execute')" size="small" type="success" :disabled="busy || pendingOperation" @click="confirmKitting">已核对，确认齐套</el-button>
      </template>
      <section v-if="showActualMaterials" class="packing-actual">
        <div class="packing-actual-heading">
          <h4>现场用料实耗</h4>
          <el-tag v-if="actualReport.required_before_complete && !actualReport.records.length" type="warning" size="small">完工前须登记</el-tag>
          <el-tag v-else type="success" size="small">已登记 {{ actualReport.records.length }} 条</el-tag>
          <el-button v-if="canRecordActualMaterial" type="success" size="mini" icon="el-icon-plus" :disabled="busy || pendingOperation" @click="openActualMaterial()">登记实耗材料</el-button>
        </div>
        <div v-if="canRecordActualMaterial && actualReport.suggestions.length" class="packing-suggestions">
          <span>{{ actualReport.suggestion_source === 'reference' ? '工艺参考' : '常用材料' }}</span>
          <button v-for="item in actualReport.suggestions" :key="item.id" type="button"
            :title="unavailableReason(item) || item.item_code" :disabled="busy || pendingOperation || !!unavailableReason(item)"
            @click="openActualMaterial(item)">{{ item.item_name }} {{ materialSpec(item) }}</button>
        </div>
        <el-table :data="actualReport.records" size="small" row-key="id" class="packing-actual-records" empty-text="暂无现场实耗记录">
          <el-table-column label="物料 / 规格" min-width="148">
            <template slot-scope="{ row }">
              <strong>{{ row.item_name }}</strong>
              <div class="packing-actual-muted">{{ row.item_code }}</div>
              <div v-if="materialSpec(row)" class="packing-actual-muted">{{ materialSpec(row) }}</div>
            </template>
          </el-table-column>
          <el-table-column label="实耗数量" width="126" align="right">
            <template slot-scope="{ row }"><span class="packing-actual-qty">{{ qty(row.qty) }} {{ row.unit_name }}</span></template>
          </el-table-column>
          <el-table-column label="裁切面积 / 备注" min-width="180">
            <template slot-scope="{ row }">
              <div v-if="row.area_usage">{{ actualAreaText(row.area_usage) }}</div>
              <div v-if="row.remark" class="packing-note-content">{{ row.remark }}</div>
              <span v-if="!row.area_usage && !row.remark">—</span>
            </template>
          </el-table-column>
          <el-table-column label="登记人 / 时间" min-width="154">
            <template slot-scope="{ row }">{{ row.operator_name || '—' }}<div class="packing-actual-muted">{{ row.created_at }}</div></template>
          </el-table-column>
          <el-table-column v-if="actualReport.records.some(canRevokeActualRecord)" label="操作" width="70" align="center">
            <template slot-scope="{ row }">
              <el-button v-if="canRevokeActualRecord(row)" type="text" class="packing-danger" :disabled="busy || pendingOperation" @click="revokeTarget = row">撤销</el-button>
            </template>
          </el-table-column>
        </el-table>
      </section>
      <h4 v-if="!showActualMaterials || legacyMaterials.length">{{ showActualMaterials ? '历史领料记录' : '实际用料' }}</h4>
      <el-alert v-if="materialApplication && materialApplication.status === 'pending'" title="包装用料出库申请待库管审核" type="warning" :closable="false" />
      <el-alert v-if="materialApplication && materialApplication.status === 'rejected'" :title="'包装用料出库申请已驳回' + (materialApplication.review_reason ? '：' + materialApplication.review_reason : '')" type="warning" :closable="false" />
      <el-table v-if="!showActualMaterials || legacyMaterials.length" :data="legacyMaterials" border size="small"><el-table-column prop="item_name" label="物料" /><el-table-column label="实际耗用数量"><template slot-scope="{ row }">{{ qty(row.base_qty) }} {{ (row.usage_snapshot && row.usage_snapshot.unit_name) || row.unit_name }}</template></el-table-column><el-table-column label="裁切尺寸 / 用料备注" min-width="180"><template slot-scope="{ row }">{{ usageText(row.usage_snapshot) }}</template></el-table-column><el-table-column prop="posted_at" label="过账时间" /></el-table>
      <el-alert v-if="operationError" :title="operationError" type="error" :closable="false" />
      <div slot="footer" class="packing-actions">
        <el-button size="small" :disabled="busy" @click="operationOpen = false">关闭</el-button>
        <el-button v-if="pendingOperation && $can(['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'])" type="success" size="small" :loading="busy" @click="execute(activeOperation, 'recover')">查询原操作结果</el-button>
        <template v-else>
          <el-button v-if="allow('claim')" size="small" type="success" :loading="busy" @click="execute(activeOperation, 'claim')">接单</el-button>
          <el-button v-if="allow('collaborators')" size="small" :disabled="busy" @click="openPeople">选择协同人</el-button>
          <el-button v-if="allow('start')" size="small" type="success" :loading="busy" @click="execute(activeOperation, 'start')">开始我的作业</el-button>
          <el-button v-if="allow('pause')" size="small" :loading="busy" @click="execute(activeOperation, 'pause')">暂停我的作业</el-button>
          <el-button v-if="!actualMaterialMode && allow('materials')" size="small" :disabled="busy || materialApplicationPending" @click="openMaterials">申请用料出库</el-button>
          <el-button v-if="materialApplication && materialApplication.can_withdraw && $can('sales_order.shipment.packing.execute')" size="small" :disabled="busy" @click="withdrawMaterialApplication">撤回用料申请</el-button>
          <el-button v-if="allow('complete')" size="small" type="success" :disabled="materialApplicationPending" :loading="busy" @click="complete">完成工序</el-button>
          <el-button v-if="canInspectComplete" size="small" type="success" :disabled="busy || materialApplicationPending" @click="openInspection(true)">检验并完工</el-button>
          <el-button v-if="allow('inspect')" size="small" type="success" :disabled="busy" @click="openInspection(false)">作业质检</el-button>
        </template>
      </div>
    </el-dialog>

    <shipment-packing-actual-material-dialog v-if="operationOpen" :key="packingContext" ref="actualDialog" @refresh="refreshActualMaterials" />
    <el-dialog title="撤销实耗材料登记" :visible="!!revokeTarget" append-to-body width="min(460px, calc(100vw - 32px))" top="5vh"
      custom-class="shipment-packing-dialog" :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy" @close="revokeTarget = null">
      <div v-if="revokeTarget" class="packing-balance">
        <strong>{{ revokeTarget.item_name }} · {{ revokeTarget.item_code }}</strong>
        <div>规格：{{ materialSpec(revokeTarget) || '—' }}</div>
        <div>退回数量：<strong>{{ qty(revokeTarget.qty) }} {{ revokeTarget.unit_name }}</strong></div>
        <p>将按原批次和库位退回库存，并冲回本笔材料成本。</p>
      </div>
      <div slot="footer" class="packing-actions">
        <el-button size="small" :disabled="busy" @click="revokeTarget = null">取消</el-button>
        <el-button size="small" type="danger" :loading="busy" :disabled="pendingOperation" @click="revokeActualRecord">确认撤销</el-button>
      </div>
    </el-dialog>

    <el-dialog title="选择协同人" :visible.sync="peopleOpen" append-to-body width="min(850px, calc(100vw - 32px))" top="8vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <div class="packing-picker"><aside><el-tree :data="peopleTree" node-key="id" :props="{ label: 'name', children: 'children' }" default-expand-all @node-click="selectDepartment" /></aside><section>
        <div class="packing-search"><el-input v-model.trim="peopleQuery.keyword" size="small" clearable placeholder="姓名 / 账号" @keyup.enter.native="searchPeople" /><el-button size="small" type="success" @click="searchPeople">查询</el-button></div>
        <el-table :data="peopleRows" border size="small"><el-table-column width="60" label="选择"><template slot-scope="{ row }"><el-checkbox :value="Boolean(peopleSelected[row.legacy_id])" :disabled="busy || pendingOperation" @change="togglePerson(row, $event)" /></template></el-table-column><el-table-column prop="nickname" label="姓名" /><el-table-column prop="username" label="账号" /></el-table>
        <el-pagination background :current-page="peopleQuery.page" :page-size="10" :total="peopleTotal" layout="total, prev, pager, next" @current-change="peoplePage" />
      </section></div>
      <div class="packing-selected"><el-tag v-for="person in Object.values(peopleSelected)" :key="person.legacy_id" :closable="!busy && !pendingOperation" @close="togglePerson(person, false)">{{ person.nickname || person.username }}</el-tag></div>
      <el-alert v-if="peopleShareError" :title="peopleShareError" type="error" :closable="false" />
      <div slot="footer"><el-button size="small" :disabled="busy" @click="peopleOpen = false">取消</el-button><el-button size="small" type="success" :loading="busy" @click="savePeople">{{ pendingOperation ? '查询原操作结果' : '确认协同人员' }}</el-button></div>
    </el-dialog>

    <el-dialog title="申请用料出库" :visible.sync="materialsOpen" append-to-body width="min(1050px, calc(100vw - 32px))" top="5vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <div class="packing-requirements"><div v-for="material in activeOperation.material_requirements" :key="material.item_id">{{ material.item_name }} · 工艺用料数量 {{ qty(material.required_base_qty) }}</div></div>
      <div class="packing-picker"><aside><el-tree :data="materialTree" node-key="id" :props="{ label: 'name', children: 'children' }" default-expand-all @node-click="selectCategory" /></aside><section>
        <div class="packing-search"><el-input v-model.trim="materialQuery.keyword" size="small" clearable placeholder="物料编码 / 名称 / 规格" @keyup.enter.native="searchMaterials" /><el-button size="small" type="success" @click="searchMaterials">查询</el-button></div>
        <el-table :data="materialRows" border size="small"><el-table-column label="物料" min-width="165"><template slot-scope="{ row }">{{ row.item_code }} / {{ row.item_name }}<div>{{ row.spec }}</div></template></el-table-column><el-table-column label="库存来源" min-width="180"><template slot-scope="{ row }">{{ row.warehouse_name }} / {{ row.location_name }}<div>{{ row.batch_no }}</div></template></el-table-column><el-table-column prop="quantity_available" label="可用数量" width="95" /><el-table-column label="选择" width="85"><template slot-scope="{ row }"><el-button type="text" :disabled="Boolean(materialDrafts[row.id])" @click="addMaterial(row)">添加</el-button></template></el-table-column></el-table>
        <el-pagination background :current-page="materialQuery.page" :page-size="10" :total="materialTotal" layout="total, prev, pager, next" @current-change="materialPage" />
      </section></div>
      <h4>已选库存来源</h4>
      <div v-for="material in Object.values(materialDrafts)" :key="material.id" class="packing-material-entry">
        <div class="packing-material-draft"><div>{{ material.item_name }} / {{ material.batch_no }} / {{ material.unit_name }}</div><el-input-number v-model="material.base_qty" size="small" :controls="false" :min="0" :max="Number(material.quantity_available)" :precision="8" :disabled="material.physical || material.serial_tracking_mode === 'required' || busy || pendingOperation" /><el-button v-if="material.physical || material.serial_tracking_mode !== 'none'" size="small" :disabled="busy || pendingOperation" @click="openIdentities(material)">{{ material.physical ? '选择实物' : '选择序列号' }}（{{ material.identities.length }}）</el-button><el-button type="text" class="packing-danger" :disabled="busy || pendingOperation" @click="$delete(materialDrafts, material.id)">移除</el-button></div>
        <div class="packing-usage-dimensions">
          <label v-for="field in usageFields" :key="field.key">{{ field.label }}（mm）<el-input-number v-model="material.usage_dimensions[field.key]" size="small" :controls="false" :min="0" :precision="field.key === 'thickness_mm' ? 3 : 2" :disabled="busy || pendingOperation" /></label>
        </div>
        <div v-if="!material.physical && material.area && !['length_measure', 'length_piece'].includes(material.cutting_measure_role)" class="packing-area">
          <el-checkbox v-model="material.area.enabled" :disabled="busy || pendingOperation" @change="applyArea(material)">按板材裁切面积换算</el-checkbox>
          <template v-if="material.area.enabled">
            <div class="packing-area-row">单片<el-input-number v-model="material.area.board_length_mm" size="mini" :controls="false" :min="1" :precision="2" placeholder="长 mm" @change="applyArea(material)" />×<el-input-number v-model="material.area.board_width_mm" size="mini" :controls="false" :min="1" :precision="2" placeholder="宽 mm" @change="applyArea(material)" />mm</div>
            <div v-for="(piece, index) in material.area.pieces" :key="index" class="packing-area-row">裁切块<el-input-number v-model="piece.length_mm" size="mini" :controls="false" :min="1" :precision="2" placeholder="长 mm" @change="applyArea(material)" />×<el-input-number v-model="piece.width_mm" size="mini" :controls="false" :min="1" :precision="2" placeholder="宽 mm" @change="applyArea(material)" />mm ×<el-input-number v-model="piece.qty" size="mini" :min="1" :step="1" step-strictly @change="applyArea(material)" />块<el-button v-if="material.area.pieces.length > 1" type="text" class="packing-danger" @click="material.area.pieces.splice(index, 1); applyArea(material)">删除</el-button></div>
            <div class="packing-area-row"><el-button type="text" icon="el-icon-plus" @click="material.area.pieces.push({ length_mm: undefined, width_mm: undefined, qty: 1 })">加裁切块</el-button><el-radio-group v-model="material.area.remnant" size="mini" @change="applyArea(material)"><el-radio label="return">余板回库（按面积扣）</el-radio><el-radio label="loss">余板算损耗（按整片扣）</el-radio></el-radio-group></div>
            <div class="packing-area-tip">{{ areaText(material) }}</div>
          </template>
        </div>
        <el-input v-model.trim="material.usage_remark" type="textarea" :rows="2" maxlength="500" :disabled="busy || pendingOperation" placeholder="裁切与用料备注（选填）" />
      </div>
      <el-alert v-if="materialError" :title="materialError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" :disabled="busy" @click="materialsOpen = false">取消</el-button><el-button size="small" type="success" :loading="busy" @click="saveMaterials">提交出库申请</el-button></span>
    </el-dialog>

    <el-dialog :title="identityMaterial.physical ? '选择实物' : '选择序列号'" :visible.sync="identityOpen" append-to-body width="min(800px, calc(100vw - 32px))" top="8vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <div class="packing-search"><el-input v-model="identityKeyword" size="small" clearable placeholder="搜索实物编号 / 序列号" @keyup.enter.native="searchIdentities" @clear="searchIdentities" /><el-button type="success" size="small" @click="searchIdentities">查询</el-button></div>
      <el-table :data="identityRows" border size="small">
        <el-table-column label="选择" width="60"><template slot-scope="{ row }"><el-checkbox :value="Boolean(identitySelected[row.id])" @change="toggleIdentity(row, $event)" /></template></el-table-column>
        <el-table-column label="实物编号 / 序列号"><template slot-scope="{ row }">{{ row.physical_no || row.serial_no }}</template></el-table-column>
        <el-table-column v-if="identityMaterial.physical" label="实际尺寸"><template slot-scope="{ row }">{{ row.length_mm ? [row.length_mm, row.width_mm, row.thickness_mm].filter(Boolean).join(' × ') + ' mm' : '—' }}</template></el-table-column>
        <el-table-column v-if="identityMaterial.physical" label="库存数量"><template slot-scope="{ row }">{{ row.inventory_qty ? Number(row.inventory_qty) : '—' }} {{ row.unit_name || identityMaterial.unit_name }}</template></el-table-column>
      </el-table>
      <el-pagination background :current-page="identityPage" :page-size="10" :total="identityTotal" layout="total, prev, pager, next" @current-change="changeIdentityPage" />
      <div class="packing-selected"><el-tag v-for="row in Object.values(identitySelected)" :key="row.id" closable @close="$delete(identitySelected, row.id)">{{ row.physical_no || row.serial_no }}</el-tag></div>
      <span slot="footer"><el-button size="small" @click="identityOpen = false">取消</el-button><el-button size="small" type="success" @click="confirmIdentities">确认选择</el-button></span>
    </el-dialog>
    <el-dialog :title="operationTitle(activeOperation) + (inspectAndFinish ? ' · 检验并完工' : ' · 作业质检')" :visible.sync="inspectionOpen" append-to-body width="min(680px, calc(100vw - 32px))" top="8vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <p v-if="operationSerialIds.length">本次检验 {{ operationSerialIds.length }} 台</p>
      <el-radio-group v-model="inspection.result"><el-radio label="passed">合格</el-radio><el-radio label="failed">不合格，转返修</el-radio></el-radio-group>
      <el-form v-if="inspection.result === 'failed' && (activeOperation.serial_results || []).length" label-position="top" size="small">
        <el-form-item label="返修仓库"><el-button class="packing-locator" @click="openRepairLocator('warehouses')">{{ inspection.warehouse_name || '选择仓库' }}<i class="el-icon-search" /></el-button></el-form-item>
        <el-form-item label="返修库位"><el-button class="packing-locator" :disabled="!inspection.warehouse_id" @click="openRepairLocator('locations')">{{ inspection.location_name || '选择返修库位' }}<i class="el-icon-search" /></el-button></el-form-item>
        <el-form-item v-if="inspectionNeedsReturn" label="返回制造工序"><el-button class="packing-locator" @click="openReworkPicker">{{ inspection.return_operation_name || '选择返工工序' }}<i class="el-icon-search" /></el-button></el-form-item>
      </el-form>
      <el-input v-model.trim="inspection.reason" type="textarea" :rows="3" maxlength="500" placeholder="检验说明" class="packing-inspection-reason" />
      <el-alert v-if="inspectionError" :title="inspectionError" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" @click="inspectionOpen = false">取消</el-button><el-button size="small" type="success" :loading="busy" @click="saveInspection">确认检验结果</el-button></span>
    </el-dialog>
    <el-dialog title="选择返工工序" :visible.sync="reworkPicker.visible" append-to-body width="min(760px, calc(100vw - 32px))" top="8vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false">
      <div class="packing-search"><el-input v-model.trim="reworkPicker.keyword" size="small" placeholder="工序名称" @keyup.enter.native="searchReworkOperations" /><el-button type="success" size="small" @click="searchReworkOperations">查询</el-button></div>
      <el-table v-loading="reworkPicker.loading" :data="reworkPicker.rows" border size="small" @row-click="chooseReworkOperation">
        <el-table-column prop="sequence" label="顺序" width="100" /><el-table-column prop="operation_name" label="制造工序" min-width="160" /><el-table-column label="选择" width="90"><template slot-scope="{ row }"><el-button type="text" @click.stop="chooseReworkOperation(row)">选择</el-button></template></el-table-column>
      </el-table>
      <div class="packing-pager"><el-pagination background :current-page="reworkPicker.page" :page-size="10" :total="reworkPicker.total" layout="total, prev, pager, next" @current-change="reworkPage" /></div>
      <el-alert v-if="reworkPicker.error" :title="reworkPicker.error" type="error" :closable="false" />
      <span slot="footer"><el-button size="small" @click="reworkPicker.visible = false">取消</el-button></span>
    </el-dialog>
    <system-record-picker :visible.sync="repairLocator.visible" :type="repairLocator.type" :multiple="false" :value="repairLocatorValue" :warehouse-id="Number(inspection.warehouse_id || 0)" location-purpose="repair" @confirm="selectRepairLocator" />
  </section>
</template>

<script>
import { capabilitySummary } from '@/utils/shipmentCapabilities'
import { packingAreaQuantity, sheetDimensions } from '@/utils/cutting-quantity.mjs'
import { getShipmentPacking, configureShipmentPacking, listPackingOperations, getPackingOperation, revokePackingActualMaterial, actPackingOperation, listPackingPeople, listPackingMaterials, listPackingIdentities, listPackingRoutings, pendingPackingCommand, listShipmentReworkOperations, saveShipmentSupervisorNotes } from '@/api/erp/shipment-packing'
import ShipmentPackingActualMaterialDialog from './ShipmentPackingActualMaterialDialog.vue'
import PackingLaborPanel from './PackingLaborPanel.vue'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'

let localId = 0
const uid = () => `packing-${++localId}`
const tree = (rows, label) => {
  const nodes = rows.map(row => ({ ...row, name: row[label], children: [] }))
  const byId = Object.fromEntries(nodes.map(row => [row.id, row]))
  const roots = []
  nodes.forEach(row => { const parent = byId[row.parent_id]; if (parent && parent !== row) parent.children.push(row); else roots.push(row) })
  return [{ id: 0, name: '全部', children: roots }]
}
export default {
  name: 'ShipmentPackingPanel',
  components: { PackingLaborPanel, ShipmentPackingActualMaterialDialog, SystemRecordPicker },
  props: { operationOnly: Boolean, shipmentId: { type: Number, default: 0 }, shipmentStatus: String, executionOnly: { type: Boolean, default: false } },
  data: () => ({ loading: false, busy: false, error: '', page: 1, total: 0, operations: [], requirements: [], packingVersion: 1, loadSequence: 0,
    revokeTarget: null, actualDetailReady: false,
    operationNotes: { stages: {}, operation_supervisor_notes: {} },
    supervisorNote: { visible: false, saving: false, shipmentId: 0, title: '', target: {}, salesContent: '', content: '', error: '' },
    planOpen: false, planReady: false, planPackages: [], lockedPackages: [], planError: '', pendingPlan: false, routeSelections: {}, routeSequence: 0, routePicker: { visible: false, line: null, keyword: '', page: 1, rows: [], total: 0, current: null, loading: false, error: '' }, operationOpen: false, activeOperation: {}, operationError: '', pendingOperation: false, laborLoading: false, laborSequence: 0,
    peopleOpen: false, peopleRows: [], peopleSelected: {}, peopleShareError: '', peopleTree: [], peopleTotal: 0, peopleQuery: { keyword: '', department_id: 0, page: 1 },
    materialsOpen: false, materialRows: [], materialTree: [], materialTotal: 0, materialDrafts: {}, materialError: '', materialQuery: { keyword: '', category_id: 0, page: 1 },
    identityOpen: false, identityRows: [], identitySelected: {}, identityMaterial: {}, identityPage: 1, identityTotal: 0, identityKeyword: '',
    operationSerialIds: [], inspectAndFinish: false, inspectionOpen: false, inspectionError: '', inspection: { result: 'passed', reason: '', warehouse_id: null, warehouse_name: '', location_id: null, location_name: '', return_operation_id: null, return_operation_name: '' },
    repairLocator: { visible: false, type: 'warehouses' }, reworkPicker: { visible: false, loading: false, keyword: '', page: 1, total: 0, rows: [], error: '' }, reworkSequence: 0 }),
  computed: {
    stageNotes () { return Object.values(this.operationNotes.stages || {}) },
    canEditSupervisorNotes () {
      return !this.executionOnly && this.shipmentId > 0 && !!this.shipmentStatus
        && !['shipped', 'completed', 'cancelled'].includes(this.shipmentStatus)
        && this.$can(['sales_order.shipment.post', 'sales_order.shipment.packing.configure', 'production.work_order.edit'])
    },
    packingContext () { return `${this.executionOnly ? 'execution' : 'shipment'}:${this.shipmentId}` },
    materialApplication () { return this.activeOperation.outbound?.materials },
    materialApplicationPending () { return this.materialApplication?.status === 'pending' },
    actualReport () {
      return {
        enabled: false, required_before_complete: false, category_ids: [], categories: [], can_record: false,
        suggestion_source: 'common', suggestions: [], records: [], ...this.activeOperation.actual_material_report
      }
    },
    actualMaterialMode () { return this.actualReport.enabled === true },
    showActualMaterials () { return this.actualMaterialMode || this.actualReport.records.length > 0 },
    canHandleActualMaterials () {
      return this.actualDetailReady && this.$can(['sales_order.shipment.packing.execute', 'sales_order.shipment.post'])
    },
    canRecordActualMaterial () { return this.actualMaterialMode && this.actualReport.can_record && this.canHandleActualMaterials },
    legacyMaterials () {
      // 旧字段按库存批次返回，实耗记录已按整笔登记合并，不能把这些分批扣料再显示一次。
      const rows = this.activeOperation.materials || []
      return this.showActualMaterials ? rows.filter(row => row.usage_snapshot?.mode !== 'actual_report') : rows
    },
    kittingPrompt () {
      return this.actualMaterialMode
        ? '请现场核对整机和随货配件，只申请缺项。请在下方「现场用料实耗」登记实际用料。'
        : '请现场核对整机、随货配件和包装材料；已交接到位的不用再领，只申请缺项'
    },
    usageFields () { return [{ key: 'length_mm', label: '裁切长' }, { key: 'width_mm', label: '裁切宽' }, { key: 'thickness_mm', label: '厚度' }] },
    // 已开工或已发出的包裹重设时原样保留；只给剩下没装的明细排包裹
    openRequirements () {
      const lockedQty = {}; const lockedSerials = new Set()
      for (const parcel of this.lockedPackages) for (const content of parcel.contents) { lockedQty[content.shipment_line_id] = (lockedQty[content.shipment_line_id] || 0) + Number(content.base_qty || 0); (content.inventory_serial_ids || []).forEach(id => lockedSerials.add(Number(id))) }
      return this.requirements.map(line => {
        const locked = lockedQty[line.shipment_line_id] || 0
        if (!locked) return line
        return { ...line, total_base_qty: line.base_qty, locked_base_qty: locked, base_qty: Math.round((Number(line.base_qty) - locked) * 1e8) / 1e8,
          serial_ids: (line.serial_ids || []).filter(id => !lockedSerials.has(Number(id))), serials: (line.serials || []).filter(serial => !lockedSerials.has(Number(serial.id))) }
      }).filter(line => Number(line.base_qty) > 0)
    },
    unallocatedRequirements () {
      const allocated = new Set(this.planPackages.flatMap(parcel => parcel.contents.map(content => content.shipment_line_id)))
      return this.openRequirements.filter(line => !allocated.has(line.shipment_line_id))
    },
    serialNotice () {
      const missing = this.requirements.filter(line => line.awaiting_serial_selection)
      const names = [...new Set(missing.map(line => line.product_name || line.item_name || '待拣配设备'))]
      return names.length ? `请先将「${names.join('、')}」移至待发区并选定序列号，再设置发货作业及包裹。` : ''
    },
    blockedProductionLines () { return this.requirements.filter(line => !line.awaiting_serial_selection && line.production_ready === false) },
    blockedRouteLines () { return this.requirements.filter(line => line.requires_route_selection) },
    editable () { return !this.executionOnly && ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'].includes(this.shipmentStatus) },
    canInspectComplete () {
      const op = this.activeOperation
      // 同一作业可同时存在待完工、待质检的设备。能力不替代动作权限，也不能让只读角色提交完工。
      return this.actualDetailReady && op.capabilities?.supports_inspect_complete === true
        && this.allow('inspect_complete') && this.$can('sales_order.shipment.packing.quality')
    },
    inspectionSerialAction () { return this.inspectAndFinish ? 'complete' : 'inspect' },
    inspectionNeedsReturn () { return (this.activeOperation.serial_results || []).some(row => this.operationSerialIds.includes(row.inventory_serial_id) && row.requires_return_operation) },
    repairLocatorValue () { const row = this.inspection; return this.repairLocator.type === 'warehouses' ? (row.warehouse_id ? [{ id: row.warehouse_id, warehouse_name: row.warehouse_name }] : []) : (row.location_id ? [{ id: row.location_id, location_name: row.location_name }] : []) }
  },
  watch: { packingContext: { immediate: true, handler () { this.loadSequence++; this.page = 1; this.operations = []; this.total = 0; this.requirements = []; this.operationNotes = { stages: {}, operation_supervisor_notes: {} }; this.supervisorNote.visible = false; this.packingVersion = 1; this.operationOpen = false; this.activeOperation = {}; this.operationError = ''; this.pendingOperation = false; this.planOpen = false; this.planPackages = []; this.routeSelections = {}; this.planError = ''; this.pendingPlan = false; this.error = ''; this.loading = false; this.resetSelectors(); this.load() } }, planOpen(value) { if (!value) { this.routeSequence++; this.routePicker.visible = false } } },
  beforeDestroy () { this.loadSequence++; this.resetSelectors() },
  methods: {
    capabilitySummary,
    operationTitle (op) { return [op.stage_name, op.operation_name].filter(Boolean).join(' · ') || '发货作业' },
    nextLabel (step) {
      const name = step.label || step.operation_name || step.stage_name || step.button_text
      return name ? (step.preview ? '后续工序 · ' : '下一步 · ') + name : ''
    },
    schemeSteps (scheme) {
      return [...scheme.operations].sort((a, b) => a.sequence - b.sequence).map(op => op.operation_name || op.name).join(' → ')
    },
    noteLineName (note) {
      const line = this.requirements.find(line => line.sales_order_line_id === note.sales_order_line_id)
      return line?.product_name || line?.item_name || note.operation_name
    },
    operationSupervisorContent (row) {
      // 具体作业清空后不能回退到阶段备注；空字符串也是有效的已保存内容。
      const note = this.operationNotes.operation_supervisor_notes?.[`packing_operation:${row.id}`] || row.operation_notes?.supervisor_note
      return note?.content || ''
    },
    canEditOperationNote (row) {
      return this.canEditSupervisorNotes && !['COMPLETED', 'CANCELLED'].includes(row.status)
    },
    openStageNote (stage) {
      if (!this.canEditSupervisorNotes || !stage.editable) return
      this.supervisorNote = { visible: true, saving: false, shipmentId: this.shipmentId, title: stage.label, target: { stage_key: stage.stage_key },
        salesContent: stage.sales_notes.map(note => `${this.noteLineName(note)}：${note.content || '无'}`).join('\n'), content: stage.supervisor_note?.content || '', error: '' }
    },
    openOperationNote (row) {
      if (!this.canEditOperationNote(row)) return
      this.supervisorNote = { visible: true, saving: false, shipmentId: this.shipmentId, title: `${row.operation_name} · ${row.package_no || ''}`, target: { packing_operation_id: row.id },
        salesContent: row.operation_notes?.sales_note?.content || '', content: this.operationSupervisorContent(row), error: '' }
    },
    async saveSupervisorNote () {
      const form = this.supervisorNote
      if (form.saving || !this.canEditSupervisorNotes || form.shipmentId !== this.shipmentId) return
      form.saving = true; form.error = ''
      try {
        await saveShipmentSupervisorNotes(form.shipmentId, { ...form.target, content: form.content.trim() || null })
        if (this._isDestroyed || form !== this.supervisorNote || form.shipmentId !== this.shipmentId) return
        form.visible = false
        this.$message.success('主管备注已保存')
        await this.load()
      } catch (error) {
        if (!this._isDestroyed && form === this.supervisorNote && form.shipmentId === this.shipmentId) form.error = error.userMessage || '主管备注保存失败'
      } finally { form.saving = false }
    },
    usageText (snapshot) {
      if (snapshot?.area_usage) return [this.actualAreaText(snapshot.area_usage), snapshot.remark].filter(Boolean).join('；')
      const d = snapshot?.dimensions || {}
      const size = [['length_mm', '长'], ['width_mm', '宽'], ['thickness_mm', '厚']].filter(([key]) => d[key]).map(([key, label]) => `${label}${d[key]} mm`).join(' × ')
      return [size, snapshot?.remark].filter(Boolean).join('；') || '—'
    },
    isPublicSnapshot (value) { return value === true || value === 1 || value === '1' },
    resetSelectors () { this.revokeTarget = null; this.actualDetailReady = false; this.operationSequence = (this.operationSequence || 0) + 1; this.peopleSequence = (this.peopleSequence || 0) + 1; this.materialSequence = (this.materialSequence || 0) + 1; this.identitySequence = (this.identitySequence || 0) + 1; this.laborSequence++; this.routeSequence++; this.reworkSequence++; this.routePicker.visible = false; this.reworkPicker.visible = false; this.repairLocator.visible = false; this.operationSerialIds = []; this.laborLoading = false; this.peopleOpen = false; this.peopleShareError = ''; this.materialsOpen = false; this.identityOpen = false; this.inspectionOpen = false },
    qty (value) { return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    statusText (value) { return ({ READY: '待作业', WAITING: '等待前序', IN_PROGRESS: '作业中', WAIT_QUALITY: '待质检', COMPLETED: '已完成', CANCELLED: '已取消' })[value] || value || '—' },
    ownerName (op) { const owner = (op.participants || []).find(row => row.role === 'OWNER'); return owner ? owner.name : '未接单' },
    async load () {
      if (!this.executionOnly && !this.shipmentId) return
      const sequence = ++this.loadSequence
      const executionOnly = this.executionOnly
      this.loading = true; this.error = ''
      try {
        const params = { page: this.page, per_page: 10 }
        const { data } = executionOnly ? await listPackingOperations(params) : await getShipmentPacking(this.shipmentId, params)
        if (sequence !== this.loadSequence) return
        const result = data.data
        this.operations = executionOnly ? result.data : result.operations.data
        this.total = executionOnly ? result.total : result.operations.total
        this.requirements = executionOnly ? [] : result.requirements
        this.operationNotes = executionOnly ? { stages: {}, operation_supervisor_notes: {} } : (result.operation_notes || { stages: {}, operation_supervisor_notes: {} })
        this.packingVersion = executionOnly ? 1 : result.packing_version
        this.pendingPlan = !executionOnly && Boolean(pendingPackingCommand('configure', this.shipmentId))
      } catch (e) { if (sequence === this.loadSequence) this.error = e.userMessage || '发货作业读取失败' } finally { if (sequence === this.loadSequence) this.loading = false }
    },
    changePage (page) { this.page = page; this.load() },
    newContent (line) {
      // 分箱时先带回刚移出的产品，避免把已装箱的设备和序列号再次填入新包裹。
      if (!line) line = this.unallocatedRequirements[0] || this.openRequirements[0]
      const current = line && this.requirement(line)
      return { uid: uid(), shipment_line_id: current && current.shipment_line_id, base_qty: current ? Number(current.base_qty) : 0,
        packaging_scheme_id: current && current.schemes.length === 1 ? current.schemes[0].id : null,
        inventory_serial_ids: current ? [...current.serial_ids] : [] }
    },
    lineName (id) { const line = this.requirements.find(row => row.shipment_line_id === id); return line ? line.product_name || line.item_name : '' },
    serialNames (content) { const line = this.requirements.find(row => row.shipment_line_id === content.shipment_line_id) || {}; return content.inventory_serial_ids.map(id => ((line.serials || []).find(serial => Number(serial.id) === Number(id)) || {}).serial_no || ('#' + id)).join('、') },
    requirement (content) { const row = this.openRequirements.find(row => row.shipment_line_id === content.shipment_line_id) || { schemes: [], serial_ids: [], serials: [] }; const selected = this.routeSelections[content.shipment_line_id]; return selected && !selected.pending_snapshot ? { ...row, packing_required: true, schemes: selected.schemes || row.schemes } : row },
    resetContent (content) { const replacement = this.newContent(this.requirement(content)); Object.assign(content, replacement) },
    changeContentSerials (content) { if (this.requirement(content).serial_tracking_mode === 'required') content.base_qty = content.inventory_serial_ids.length },
    allocated (id) { return this.qty(this.planPackages.reduce((sum, parcel) => sum + parcel.contents.filter(row => row.shipment_line_id === id).reduce((total, row) => total + Number(row.base_qty || 0), 0), 0)) },
    routeLabel(route) { return route?.id === 0 ? '默认包装' : route ? [route.routing_no, route.routing_name, route.version == null ? '' : `V${route.version}`].filter(Boolean).join(' / ') || '版本待回读' : '来源版本未提供' },
    routeMaterialPreview(row) { return (row.before_materials || []).map(item => ({ ...item, version_label: '来源版本' })).concat((row.packaging_materials || []).map(item => ({ ...item, version_label: '本次版本' }))) },
    openRoutePicker(line) {
      if (this.busy || this.pendingPlan || !this.planOpen || this.executionOnly || !this.$can('sales_order.shipment.packing.configure')) return
      this.routeSequence++; this.routePicker = { visible: true, line, keyword: '', page: 1, rows: [], total: 0, current: null, loading: false, error: '' }; this.loadRoutes()
    },
    async loadRoutes() {
      const picker = this.routePicker; const context = this.packingContext; const sequence = ++this.routeSequence
      if (!picker.visible || !picker.line || !this.planOpen || this.executionOnly) return
      picker.loading = true; picker.error = ''
      try { const { data } = await listPackingRoutings(this.shipmentId, { shipment_line_id: picker.line.shipment_line_id, keyword: picker.keyword, page: picker.page, per_page: 10 }); if (picker === this.routePicker && sequence === this.routeSequence && context === this.packingContext && picker.visible && this.planOpen) { picker.rows = data.data.data; picker.total = Number(data.data.total) } }
      catch (e) { if (picker === this.routePicker && sequence === this.routeSequence && context === this.packingContext) picker.error = e.userMessage || '包装工艺版本读取失败' }
      finally { if (picker === this.routePicker && sequence === this.routeSequence) picker.loading = false }
    },
    searchRoutes() { this.routePicker.page = 1; this.routePicker.current = null; this.loadRoutes() },
    routePage(page) { this.routePicker.page = page; this.loadRoutes() },
    chooseRoute() {
      const picker = this.routePicker; const row = picker.current
      if (this.busy || this.pendingPlan || picker.loading || !picker.visible || !this.planOpen || !row) return
      const previous = this.routeSelections[picker.line.shipment_line_id]
      this.$set(this.routeSelections, picker.line.shipment_line_id, { shipment_line_id: picker.line.shipment_line_id, production_routing_id: row.id, expected_routing_version: row.business_version, reason: previous?.production_routing_id === row.id && previous?.expected_routing_version === row.business_version ? previous.reason : '', packing_route: { id: row.id, routing_no: row.routing_no, routing_name: row.routing_name, version: row.version }, schemes: row.schemes || [], before_materials: row.before_materials || [], packaging_materials: row.packaging_materials || [] })
      this.normalizeSchemes(picker.line.shipment_line_id)
      picker.visible = false
    },
    restoreRoute (line) {
      this.$delete(this.routeSelections, line.shipment_line_id)
      this.normalizeSchemes(line.shipment_line_id)
    },
    normalizeSchemes (lineId) {
      // 前序预包尚未选方案，默认包装在库中存 null、候选值为 0。多方案仍须人工选择。
      for (const parcel of this.planPackages) for (const content of parcel.contents) {
        if (lineId && content.shipment_line_id !== lineId) continue
        const schemes = this.requirement(content).schemes
        const current = schemes.find(scheme => scheme.id === content.packaging_scheme_id)
        content.packaging_scheme_id = current ? current.id : schemes.length === 1 ? schemes[0].id : null
      }
    },
    addParcel () { this.planPackages.push({ uid: uid(), package_no: '', carrier_name: '', tracking_no: '', contents: [this.newContent()] }) },
    async openPlan () {
      if (this.busy || this.executionOnly || !this.shipmentId || !this.$can('sales_order.shipment.packing.configure')) return
      const context = this.packingContext; const sequence = this.operationSequence
      this.busy = true; this.planError = ''; this.planReady = false; this.planOpen = true; this.routeSelections = {}; this.planPackages = []; this.lockedPackages = []
      this.pendingPlan = Boolean(pendingPackingCommand('configure', this.shipmentId))
      try {
        const { data } = await getShipmentPacking(this.shipmentId, { plan: 1, per_page: 10 })
        if (context !== this.packingContext || sequence !== this.operationSequence || !this.planOpen) return
        const result = data.data
        const continuingLines = new Set((result.plan_packages || []).filter(row => row.pre_packing_completed)
          .flatMap(row => row.contents.map(content => content.shipment_line_id)))
        this.packingVersion = result.packing_version
        this.requirements = result.requirements.map(line => ({ ...line, pre_packing_completed: continuingLines.has(line.shipment_line_id) }))
        const pending = pendingPackingCommand('configure', this.shipmentId)
        this.pendingPlan = Boolean(pending)
        if (!pending && this.serialNotice) {
          this.planOpen = false
          this.$message.warning(this.serialNotice)
          return
        }
        // 已完成前序的内容由后端沿用原内容快照，不能把旧选版记录再次作为重选请求提交。
        const savedRoutes = (result.packing_route_selections || []).filter(row => !continuingLines.has(row.shipment_line_id))
        const selections = pending ? (pending.payload.packing_route_selections || []).map(row => ({ ...(savedRoutes.find(saved => Number(saved.shipment_line_id) === Number(row.shipment_line_id) && Number(saved.production_routing_id) === Number(row.production_routing_id) && Number(saved.expected_routing_version) === Number(row.expected_routing_version)) || { pending_snapshot: true }), ...row })) : savedRoutes
        this.routeSelections = Object.fromEntries(selections.map(row => [row.shipment_line_id, { ...row }]))
        this.lockedPackages = (result.plan_packages || []).filter(row => row.locked)
        const parcels = pending ? pending.payload.packages : (result.plan_packages || []).filter(row => !row.locked)
        this.planPackages = (parcels || []).map(row => ({ ...row, uid: uid(), contents: row.contents.map(content => ({ ...content, uid: uid() })) }))
        if (!pending) {
          this.normalizeSchemes()
          // 前序预包可能只包含部分设备。把尚未装箱的行带回，同单配件不会因已存在预包而消失。
          const missing = this.unallocatedRequirements.map(line => this.newContent(line))
          if (missing.length && this.planPackages.length === 1) this.planPackages[0].contents.push(...missing)
          else if (missing.length) this.planPackages.push({ uid: uid(), package_no: '', carrier_name: '', tracking_no: '', contents: missing })
        }
        this.planReady = true
      } catch (e) { if (context === this.packingContext && sequence === this.operationSequence) this.planError = e.userMessage || '包装方案读取失败' }
      finally { this.busy = false }
    },
    async savePlan () {
      if (this.busy || this.executionOnly || !this.shipmentId || !this.planReady && !this.pendingPlan) return
      if (!this.pendingPlan && this.serialNotice) { this.planError = this.serialNotice; return }
      if (!this.pendingPlan && this.planPackages.some(parcel => parcel.contents.some(row => this.requirement(row).schemes.length && row.packaging_scheme_id == null))) {
        this.planError = '请为包裹中的每项产品选择包装方案。'
        return
      }
      if (!this.pendingPlan && Object.values(this.routeSelections).some(row => !String(row.reason || '').trim() || String(row.reason).trim().length > 500 || !Number.isInteger(Number(row.expected_routing_version)) || Number(row.expected_routing_version) < 1)) { this.planError = '请核对所选包装版本，并填写不超过500字的选用原因。'; return }
      const context = this.packingContext; const sequence = this.operationSequence
      this.busy = true; this.planError = ''
      try { await configureShipmentPacking(this.shipmentId, { expected_version: this.packingVersion, packing_route_selections: Object.values(this.routeSelections).map(row => ({ shipment_line_id: row.shipment_line_id, production_routing_id: row.production_routing_id, expected_routing_version: row.expected_routing_version, reason: String(row.reason || '').trim() })), packages: this.planPackages.map(parcel => ({ package_no: parcel.package_no, carrier_name: parcel.carrier_name, tracking_no: parcel.tracking_no, weight: parcel.weight, volume: parcel.volume, contents: parcel.contents.map(row => ({ shipment_line_id: row.shipment_line_id, packaging_scheme_id: row.packaging_scheme_id, base_qty: row.base_qty, inventory_serial_ids: row.inventory_serial_ids })) })) }); if (context !== this.packingContext || sequence !== this.operationSequence) return; this.planOpen = false; this.$message.success('发货作业已保存'); await this.load(); if (context === this.packingContext && sequence === this.operationSequence) this.$emit('refresh') } catch (e) { if (context === this.packingContext && sequence === this.operationSequence) { this.planError = e.userMessage || '包装方案保存失败'; this.pendingPlan = Boolean(e.pendingCommand) } } finally { this.busy = false }
    },
    openOperation (row) {
      if (!row.id || this.busy) return
      this.resetSelectors()
      this.activeOperation = row
      this.operationOpen = true
      this.pendingOperation = Boolean(pendingPackingCommand('operation', row.id))
      return this.loadOperationDetail()
    },
    async loadPackingLabor(page) {
      if (this.busy || this.laborLoading || this.pendingOperation || !this.operationOpen || !this.activeOperation.id) return
      return this.loadOperationDetail(page)
    },
    async loadOperationDetail (page) {
      // 工时翻页也返回整份作业，登记/撤销后须废弃先前未返回的快照，防止实耗或权限倒退。
      const id = this.activeOperation.id; const context = this.packingContext; const operationSequence = this.operationSequence; const sequence = ++this.laborSequence
      this.laborLoading = true; this.operationError = ''
      const current = () => sequence === this.laborSequence && operationSequence === this.operationSequence
        && context === this.packingContext && this.operationOpen && this.activeOperation.id === id
      try {
        const { data } = await getPackingOperation(id, { labor_page: page || 1, labor_per_page: 10 })
        if (!current()) return
        // 单作业明细不一定带路线预告。仅保留同一版本列表上的预告，避免已完工作业仍提示旧节点。
        const snapshot = this.operations.find(row => row.id === id) || this.activeOperation
        this.activeOperation = snapshot.business_version === data.data.business_version
          ? { next_step: snapshot.next_step, ...data.data } : data.data
        this.actualDetailReady = true
      } catch (e) {
        if (current()) this.operationError = e.userMessage || (this.actualDetailReady ? '实际工时读取失败' : '作业详情读取失败，请重新打开作业核对。')
      } finally {
        if (sequence === this.laborSequence) this.laborLoading = false
      }
    },
    materialSpec (item) {
      const fields = [item.spec, item.model, item.material_grade].map(value => String(value || '').trim())
      return [...new Set(fields.filter(Boolean))].join(' / ')
    },
    actualAreaText (area) {
      const remnant = area.remnant === 'loss' ? `损耗 ${this.qty(area.loss_area_m2)} m²` : '余板回库'
      return `单片 ${Number(area.board_length_mm)}×${Number(area.board_width_mm)} mm，裁切 ${this.qty(area.used_area_m2)} m²，${remnant}`
    },
    unavailableReason (item) {
      return item.unavailable_reason || (Number(item.available_qty) > 0 ? '' : '无可用库存')
    },
    openActualMaterial (item) {
      if (this.busy || this.pendingOperation || !this.canRecordActualMaterial || (item && this.unavailableReason(item))) return
      this.$refs.actualDialog.open(this.activeOperation, item)
    },
    async refreshActualMaterials () {
      if (this.busy || !this.operationOpen || !this.activeOperation.id) return
      const sequence = this.operationSequence
      this.busy = true
      this.actualDetailReady = false
      try {
        await Promise.all([this.load(), this.loadOperationDetail(this.activeOperation.labor?.sessions?.current_page)])
        if (sequence === this.operationSequence) this.$emit('refresh')
      } finally {
        this.busy = false
      }
    },
    canRevokeActualRecord (row) { return row.can_revoke && this.canHandleActualMaterials },
    async revokeActualRecord () {
      const op = this.activeOperation
      const row = this.actualReport.records.find(record => record.id === this.revokeTarget?.id)
      if (this.busy || this.pendingOperation) return
      if (!row || !this.canRevokeActualRecord(row)) {
        this.revokeTarget = null
        this.$message.warning('这笔实耗已不能撤销，请核对最新记录。')
        return
      }
      const sequence = this.operationSequence
      this.busy = true
      try {
        await revokePackingActualMaterial(op.id, row.id)
        this.$message.success('现场实耗已撤销，已退回原库存。')
      } catch (e) {
        this.$message.error(e.userMessage || '未能确认撤销结果，请核对最新记录。')
      } finally {
        this.busy = false
      }
      // 断网时服务端也可能已冲回库存，先刷新核对，不自动重发撤销请求。
      if (sequence !== this.operationSequence) return
      this.revokeTarget = null
      await this.refreshActualMaterials()
    },
    allow (action) { return this.actualDetailReady && Boolean((this.activeOperation.allowed_actions || {})[action]) && this.$can(action === 'inspect' ? 'sales_order.shipment.packing.quality' : 'sales_order.shipment.packing.execute') },
    async withdrawMaterialApplication () {
      const application = this.materialApplication
      if (!application?.can_withdraw || this.busy) return
      try {
        await this.$confirm('撤回这张包装用料出库申请？', '撤回申请', { type: 'warning', confirmButtonText: '撤回申请' })
      } catch { return }
      await this.execute(this.activeOperation, 'withdraw_outbound', { application_id: application.id })
    },
    async execute (op, action, extra = {}) {
      if (this.busy) return false
      const context = this.packingContext; const sequence = this.operationSequence
      this.busy = true; this.operationError = ''; this.error = ''
      try {
        await actPackingOperation(op.id, { action, expected_version: op.business_version, ...extra })
        if (context !== this.packingContext || sequence !== this.operationSequence) return true
        this.peopleOpen = false; this.materialsOpen = false; this.inspectionOpen = false; this.pendingOperation = false
        await this.load()
        if (context !== this.packingContext || sequence !== this.operationSequence) return true
        if (this.operationOpen && this.activeOperation.id === op.id) {
          this.actualDetailReady = false
          await this.loadOperationDetail()
        }
        if (context === this.packingContext && sequence === this.operationSequence) this.$emit('refresh')
        return true
      } catch (e) {
        if (context !== this.packingContext || sequence !== this.operationSequence) return false
        const message = e.userMessage || '发货作业操作失败'
        this.operationError = message; this.error = message
        this.materialError = this.materialsOpen ? message : ''
        this.peopleShareError = this.peopleOpen ? message : ''
        this.pendingOperation = Boolean(e.pendingCommand)
        return false
      } finally {
        this.busy = false
      }
    },
    async complete () {
      const op = this.activeOperation
      const rows = op.serial_results || []
      // 混装最后一台时一并确认无码配件。此前只提交了 SN 的包裹，也允许单独补记剩余配件。
      const mixed = rows.length > 0
        && op.contents.some(row => !row.inventory_serial_ids.length)
        && Number(op.completed_base_qty) === rows.filter(row => row.status === 'completed').length
      const reported = row => ['completed', 'wait_quality'].includes(row.status)
      const ids = mixed && rows.every(reported) ? [] : this.selectedSerials('complete')
      if (ids === false) return
      const includeAccessories = mixed && rows.every(row => reported(row) || ids.includes(row.inventory_serial_id))
      const completed = !ids || includeAccessories ? op.planned_base_qty : ids.length
      const subject = ids ? (ids.length ? `所选 ${ids.length} 台设备` : '') : this.qty(completed)
      const accessories = includeAccessories ? (ids.length ? '和随箱无码配件' : '剩余无码配件') : ''
      try {
        await this.$confirm(`确认${subject}${accessories}已完成本工序？`, '完成发货作业', { type: 'warning' })
        await this.execute(op, 'complete', { inventory_serial_ids: ids || undefined, completed_base_qty: completed })
        this.operationSerialIds = []
      }
      catch { /* User cancelled the confirmation. */ }
    },
    async openPeople () {
      this.peopleRows = []; this.peopleTotal = 0; this.peopleShareError = ''
      this.peopleSelected = Object.fromEntries((this.activeOperation.participants || []).filter(row => row.role === 'COLLABORATOR' && row.is_active).map(row => [row.employee_legacy_id, { legacy_id: row.employee_legacy_id, nickname: row.name }]))
      this.peopleQuery = { keyword: '', department_id: 0, page: 1 }; this.peopleOpen = true; await this.loadPeople(true)
    },
    async loadPeople (include = false) { const sequence = this.peopleSequence = (this.peopleSequence || 0) + 1; const operationId = this.activeOperation.id; try { const { data } = await listPackingPeople(operationId, { ...this.peopleQuery, department_id: this.peopleQuery.department_id || undefined, per_page: 10, include_departments: include ? 1 : undefined }); if (sequence !== this.peopleSequence || !this.peopleOpen || operationId !== this.activeOperation.id) return; this.peopleRows = data.data.data; this.peopleTotal = data.data.total; if (data.departments) this.peopleTree = tree(data.departments, 'name') } catch (e) { if (sequence === this.peopleSequence && this.peopleOpen) this.$message.error(e.userMessage || '人员读取失败') } },
    togglePerson (row, selected) { if (this.busy || this.pendingOperation) return; if (selected) this.$set(this.peopleSelected, row.legacy_id, row); else this.$delete(this.peopleSelected, row.legacy_id) },
    searchPeople () { this.peopleQuery.page = 1; this.loadPeople() },
    selectDepartment (row) { this.peopleQuery.department_id = row.id; this.searchPeople() },
    peoplePage (page) { this.peopleQuery.page = page; this.loadPeople() },
    savePeople () {
      if (this.pendingOperation) return this.execute(this.activeOperation, 'recover')
      return this.execute(this.activeOperation, 'collaborators', { employee_legacy_ids: Object.keys(this.peopleSelected).map(Number) })
    },
    async confirmKitting () {
      const op = this.activeOperation
      if (this.busy || this.pendingOperation || !op.kitting || !op.kitting.can_confirm) return
      try {
        const prompt = this.actualMaterialMode ? '请确认整机编号和随货配件均已现场核对，数量齐全。' : '请确认整机编号、随货配件和包装材料均已现场核对，数量齐全。'
        await this.$confirm(prompt, this.operationTitle(this.activeOperation) + ' · 齐套确认', { confirmButtonText: '已核对齐全', type: 'warning' })
        if (this.activeOperation.id === op.id) await this.execute(op, 'confirm_kitting', { kitting_fingerprint: op.kitting.fingerprint })
      } catch (e) { if (e !== 'cancel' && e !== 'close') this.operationError = e.userMessage || e.message }
    },
    async requestProduct (row) {
      const op = this.activeOperation
      if (this.busy || this.pendingOperation || !op.kitting.can_request_products) return
      try {
        const { value } = await this.$prompt(row.item_name + '：只填写现场缺少数量，已到位的不要重复申请。', '申请补齐产品', {
          inputValidator: value => (Number.isFinite(Number(value)) && Number(value) > 0 && Number(value) <= Number(row.required_qty)) || '缺少数量须大于0且不超过需要数量'
        })
        if (this.activeOperation.id === op.id) await this.execute(op, 'request_products', { products: [{ content_id: row.content_id, base_qty: value }] })
      } catch (e) { if (e !== 'cancel' && e !== 'close') this.operationError = e.userMessage || e.message }
    },
    async openMaterials () { this.materialDrafts = {}; this.materialRows = []; this.materialTotal = 0; this.materialError = ''; this.materialQuery = { keyword: '', category_id: 0, page: 1 }; this.materialsOpen = true; await this.loadMaterials(true) },
    async loadMaterials (include = false) { const sequence = this.materialSequence = (this.materialSequence || 0) + 1; const operationId = this.activeOperation.id; try { const { data } = await listPackingMaterials(operationId, { ...this.materialQuery, category_id: this.materialQuery.category_id || undefined, per_page: 10, include_categories: include ? 1 : undefined }); if (sequence !== this.materialSequence || !this.materialsOpen || operationId !== this.activeOperation.id) return; this.materialRows = data.data.data; this.materialTotal = data.data.total; if (data.categories) this.materialTree = tree(data.categories, 'category_name') } catch (e) { if (sequence === this.materialSequence && this.materialsOpen) this.materialError = e.userMessage || '库存来源读取失败' } },
    searchMaterials () { this.materialQuery.page = 1; this.loadMaterials() },
    selectCategory (row) { this.materialQuery.category_id = row.id; this.searchMaterials() },
    materialPage (page) { this.materialQuery.page = page; this.loadMaterials() },
    addMaterial (row) {
      const size = sheetDimensions(row)
      this.$set(this.materialDrafts, row.id, { ...row, base_qty: 0, identities: [], usage_dimensions: { length_mm: null, width_mm: null, thickness_mm: null }, usage_remark: '',
        area: { enabled: false, board_length_mm: size.length_mm || undefined, board_width_mm: size.width_mm || undefined, pieces: [{ length_mm: undefined, width_mm: undefined, qty: 1 }], remnant: 'return' } })
    },
    areaBoards (material) {
      const a = material.area
      const hundredths = value => BigInt(Number(value).toFixed(2).replace('.', ''))
      const valid = value => value > 0 && value < 1000000
      if (!valid(a.board_length_mm) || !valid(a.board_width_mm) || a.pieces.some(p => !(valid(p.length_mm) && valid(p.width_mm) && Number.isInteger(p.qty) && p.qty >= 1 && p.qty <= 10000))) return null
      const board = hundredths(a.board_length_mm) * hundredths(a.board_width_mm)
      const used = a.pieces.reduce((sum, p) => sum + hundredths(p.length_mm) * hundredths(p.width_mm) * BigInt(p.qty), 0n)
      const result = packingAreaQuantity(used, board, a.remnant === 'loss', material)
      if (!result) return null
      return { used: Number(used) / 1e10, loss: Number(result.lossArea) / 1e10, quantity: Number(result.units) / (10 ** result.places) }
    },
    applyArea (material) { const result = material.area.enabled ? this.areaBoards(material) : null; if (result) material.base_qty = result.quantity },
    areaText (material) {
      const r = this.areaBoards(material); if (!r) return '请核对单片尺寸、裁切块和库存单位换算'
      const loss = material.area.remnant === 'loss' ? `，损耗 ${r.loss.toFixed(4)} m²` : ''
      const whole = material.area.remnant !== 'loss' && (material.unit_allow_decimal === false || !Number(material.unit_decimal_places || 0)) ? '。当前库存单位仅支持整数，扣库数量已向上取整' : ''
      return `裁切面积 ${r.used.toFixed(4)} m²，扣库存 ${r.quantity} ${material.unit_name || ''}${loss}；成本按该批次单价计算${whole}`
    },
    async openIdentities (material) { this.identityMaterial = material; this.identitySelected = Object.fromEntries(material.identities.map(row => [row.id, row])); this.identityRows = []; this.identityTotal = 0; this.identityKeyword = ''; this.identityPage = 1; this.identityOpen = true; await this.loadIdentities() },
    async loadIdentities () { const sequence = this.identitySequence = (this.identitySequence || 0) + 1; const operationId = this.activeOperation.id; const sourceId = this.identityMaterial.id; try { const { data } = await listPackingIdentities(operationId, { inventory_balance_id: sourceId, keyword: this.identityKeyword.trim(), page: this.identityPage, per_page: 10 }); if (sequence !== this.identitySequence || !this.identityOpen || sourceId !== this.identityMaterial.id || operationId !== this.activeOperation.id) return; this.identityRows = data.data.data; this.identityTotal = data.data.total } catch (e) { if (sequence === this.identitySequence && this.identityOpen) this.$message.error(e.userMessage || '实物身份读取失败') } },
    searchIdentities () { this.identityPage = 1; this.loadIdentities() },
    changeIdentityPage (page) { this.identityPage = page; this.loadIdentities() },
    toggleIdentity (row, selected) { if (selected) this.$set(this.identitySelected, row.id, row); else this.$delete(this.identitySelected, row.id) },
    confirmIdentities () {
      const selected = Object.values(this.identitySelected)
      const material = this.identityMaterial
      let quantity = material.serial_tracking_mode === 'required' ? selected.length : Math.max(Number(material.base_qty) || 0, selected.length)
      if (material.physical) {
        // 实物逐件勾选，按库存单位扣减。只有旧版按件来源允许缺少折算量。
        const measured = ['length_measure', 'area_measure'].includes(material.cutting_measure_role)
        let total = 0n
        for (const row of selected) {
          const qty = row.inventory_qty ?? (measured ? null : '1')
          if (!/^\d{1,10}(?:\.\d{1,8})?$/.test(qty) || !(Number(qty) > 0)) return this.$message.warning('实物库存数量无效，请刷新后重新选择')
          const [whole, fraction = ''] = String(qty).split('.')
          total += BigInt(whole + fraction.padEnd(8, '0'))
        }
        const digits = total.toString().padStart(9, '0')
        quantity = Number(digits.slice(0, -8) + '.' + digits.slice(-8))
        if (quantity > Number(material.quantity_available)) return this.$message.warning('所选实物数量超过可用库存')
      }
      material.identities = selected
      material.base_qty = quantity
      this.identityOpen = false
    },
    async saveMaterials () {
      if (this.pendingOperation) return this.execute(this.activeOperation, 'recover')
      const rows = Object.values(this.materialDrafts)
      if (!rows.length || rows.some(row => !Number.isFinite(Number(row.base_qty)) || Number(row.base_qty) <= 0 || Number(row.base_qty) > Number(row.quantity_available))) { this.materialError = '请填写不超过可用库存的实际耗用数量，实物须选择真实身份。'; return }
      await this.execute(this.activeOperation, 'materials', { materials: rows.map(row => ({
        inventory_balance_id: row.id, base_qty: row.physical ? String(row.base_qty) : Number(row.base_qty).toFixed(8),
        physical_material_ids: row.physical ? row.identities.map(item => item.id) : [],
        inventory_serial_ids: !row.physical && row.serial_tracking_mode !== 'none' ? row.identities.map(item => item.id) : [],
        usage_dimensions: Object.fromEntries(Object.entries(row.usage_dimensions || {}).filter(([, value]) => value != null && value !== '').map(([key, value]) => [key, Number(value).toFixed(key === 'thickness_mm' ? 3 : 2)])),
        usage_remark: row.usage_remark || null,
        ...(row.area && row.area.enabled && !row.physical ? { area_usage: { board_length_mm: Number(row.area.board_length_mm).toFixed(2), board_width_mm: Number(row.area.board_width_mm).toFixed(2), remnant: row.area.remnant,
          pieces: row.area.pieces.map(p => ({ length_mm: Number(p.length_mm).toFixed(2), width_mm: Number(p.width_mm).toFixed(2), qty: Number(p.qty) })) } } : {})
      })) })
    },
    serialStatus (value) { return ({ waiting: '等待前序', ready: '可开始', completed: '已完成', wait_quality: '待检验', failed: '不合格' })[value] || value || '—' },
    serialSelectable (row) { return Boolean(row.allowed_actions && (row.allowed_actions.complete || row.allowed_actions.inspect)) },
    toggleOperationSerial (row, selected) { if (selected) this.operationSerialIds.push(row.inventory_serial_id); else this.operationSerialIds = this.operationSerialIds.filter(id => id !== row.inventory_serial_id) },
    selectedSerials (action) {
      const rows = this.activeOperation.serial_results || []
      if (!rows.length) return null
      if (!this.operationSerialIds.length) { this.operationError = '请选择本次作业的设备'; return false }
      if (this.operationSerialIds.some(id => !rows.some(row => row.inventory_serial_id === id && row.allowed_actions && row.allowed_actions[action]))) { this.operationError = '所选设备尚不满足本次操作条件，请重新选择'; return false }
      return [...this.operationSerialIds]
    },
    openInspection (finish) {
      this.inspectAndFinish = finish
      if (this.selectedSerials(this.inspectionSerialAction) === false) return
      const serial = (this.activeOperation.serial_results || []).find(row => this.operationSerialIds.includes(row.inventory_serial_id))
      this.inspection = { result: 'passed', reason: '', warehouse_id: serial && serial.warehouse_id || null, warehouse_name: serial && serial.warehouse_name || '', location_id: null, location_name: '', return_operation_id: null, return_operation_name: '' }
      this.inspectionError = ''; this.inspectionOpen = true
    },
    openRepairLocator (type) { if (!this.busy) this.repairLocator = { visible: true, type } },
    selectRepairLocator (rows) {
      const row = rows[0]
      if (!row) return
      if (this.repairLocator.type === 'warehouses') { if (this.inspection.warehouse_id !== row.id) { this.inspection.location_id = null; this.inspection.location_name = '' }; this.inspection.warehouse_id = row.id; this.inspection.warehouse_name = row.warehouse_name }
      else { this.inspection.location_id = row.id; this.inspection.location_name = [row.location_code, row.location_name].filter(Boolean).join(' ') }
    },
    openReworkPicker () { this.reworkPicker = { visible: true, loading: false, keyword: '', page: 1, total: 0, rows: [], error: '' }; this.loadReworkOperations() },
    async loadReworkOperations () {
      const serial = (this.activeOperation.serial_results || []).find(row => this.operationSerialIds.includes(row.inventory_serial_id) && row.requires_return_operation)
      if (!serial) return
      const sequence = ++this.reworkSequence; const operationId = this.activeOperation.id
      this.reworkPicker.loading = true; this.reworkPicker.error = ''
      try {
        const { data } = await listShipmentReworkOperations(this.shipmentId || this.activeOperation.shipment_id, serial.shipment_line_id, { keyword: this.reworkPicker.keyword, page: this.reworkPicker.page, per_page: 10 })
        if (sequence !== this.reworkSequence || !this.reworkPicker.visible || operationId !== this.activeOperation.id) return
        this.reworkPicker.rows = data.data.data; this.reworkPicker.total = Number(data.data.total)
      } catch (e) { if (sequence === this.reworkSequence) this.reworkPicker.error = e.userMessage || '返工工序加载失败' }
      finally { if (sequence === this.reworkSequence) this.reworkPicker.loading = false }
    },
    searchReworkOperations () { this.reworkPicker.page = 1; this.loadReworkOperations() },
    reworkPage (page) { this.reworkPicker.page = page; this.loadReworkOperations() },
    chooseReworkOperation (row) { this.inspection.return_operation_id = row.id; this.inspection.return_operation_name = row.operation_name; this.reworkPicker.visible = false },
    async saveInspection () {
      if (this.inspectAndFinish ? !this.canInspectComplete : !this.allow('inspect')) {
        this.inspectionError = '作业状态已变化，请重新打开作业核对'
        return
      }
      const ids = this.selectedSerials(this.inspectionSerialAction)
      if (ids === false) return
      if (this.inspection.result === 'failed' && !this.inspection.reason) { this.inspectionError = '请填写不合格原因'; return }
      if (ids && this.inspection.result === 'failed' && (!this.inspection.location_id || this.inspectionNeedsReturn && !this.inspection.return_operation_id)) {
        this.inspectionError = this.inspectionNeedsReturn ? '请选择返修库位和返工工序' : '请选择返修库位'
        return
      }
      const payload = { complete_before_inspect: this.inspectAndFinish, result: this.inspection.result, reason: this.inspection.reason, ...(ids ? { inventory_serial_ids: ids } : {}) }
      if (ids && this.inspection.result === 'failed') Object.assign(payload, { repair_location_id: this.inspection.location_id, ...(this.inspectionNeedsReturn ? { return_operation_id: this.inspection.return_operation_id } : {}) })
      const succeeded = await this.execute(this.activeOperation, 'inspect', payload)
      if (succeeded) this.operationSerialIds = []
      else this.inspectionError = this.operationError
    }
  }
}
</script>

<style scoped>
.operation-meta,
.scheme-steps {
  min-width: 0;
  font-size: 12px;
  margin-top: 4px;
  overflow-wrap: anywhere;
  color: #64748b;
}
.operation-meta,
.scheme-steps.selected {
  color: #00763f;
}
.packing-stage-notes {
  margin: 12px 0 16px;
}
.packing-stage-notes h4 {
  margin: 0 0 8px;
}
.packing-stage-notes,
.packing-stage-notes *,
.packing-note-form,
.packing-note-form *,
.packing-remedy {
  min-width: 0;
  box-sizing: border-box;
}
.packing-note-content {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.packing-note-muted,
.packing-note-history,
.packing-remedy small {
  color: #94a3b8;
  font-size: 12px;
}
.packing-note-history {
  margin-top: 4px;
}
.packing-note-content + .packing-note-content {
  margin-top: 8px;
}
.packing-remedy {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
}
.packing-table ::v-deep .cell {
  padding-inline: 7px;
  overflow-wrap: anywhere;
}
.packing-table ::v-deep .el-table__fixed-right {
  background: #fff;
}
.packing-table ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.packing-note-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: 8px;
}
.packing-note-actions .el-button--text {
  margin-left: 0;
  font-size: 12px;
}
.packing-panel,
.packing-panel * {
  box-sizing: border-box;
}
.packing-panel { min-width: 0; }
.packing-head,
.packing-parcel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.packing-head h3 { margin: 0; color: #1e293b; }
.packing-actions { display: flex; align-items: center; justify-content: flex-end; gap: 8px; flex-wrap: wrap; }
.packing-actions .el-button { margin: 0; }
.packing-panel .el-button--text { color: #008b4b; }
.packing-panel .packing-danger { color: #ef4444; }
.packing-pager {
  display: flex;
  justify-content: flex-end;
  padding-top: 12px;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.packing-actual,
.packing-actual * {
  min-width: 0;
  box-sizing: border-box;
}
.packing-actual {
  margin: 18px 0 12px;
  overflow-wrap: anywhere;
}
.packing-actual-heading,
.packing-suggestions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}
.packing-actual-heading h4 {
  margin: 0;
  color: #1e293b;
}
.packing-actual-heading .el-button {
  margin-left: auto;
}
.packing-actual-heading .el-tag--success,
.packing-suggestions button {
  color: #00763f;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
}
.packing-suggestions button {
  max-width: 100%;
  padding: 5px 10px;
  border-radius: 16px;
  line-height: 1.5;
  font-size: 12px;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.packing-suggestions button:enabled:hover,
.packing-suggestions button:enabled:focus {
  color: #fff;
  background: #00763f;
  border-color: #00763f;
}
.packing-suggestions button:disabled {
  color: #94a3b8;
  background: #f8fafc;
  border-color: #e2e8f0;
  cursor: not-allowed;
}
.packing-suggestions,
.packing-actual-muted {
  color: #64748b;
  font-size: 12px;
}
.packing-actual-qty {
  font-variant-numeric: tabular-nums;
}
.packing-actual-records ::v-deep .cell {
  overflow-wrap: anywhere;
  word-break: normal;
}
.packing-actual-records ::v-deep th.el-table__cell {
  color: #475569;
  background: #f8fafc;
}
@media (max-width: 780px) {
  .packing-actual-records ::v-deep .el-table__header-wrapper,
  .packing-actual-records ::v-deep colgroup {
    display: none;
  }
  .packing-actual-records ::v-deep .el-table__body,
  .packing-actual-records ::v-deep .el-table__empty-block {
    width: 100% !important;
  }
  .packing-actual-records ::v-deep .el-table__body,
  .packing-actual-records ::v-deep tbody {
    display: block;
  }
  .packing-actual-records ::v-deep .el-table__row {
    display: block;
    padding: 8px 0;
    border-top: 1px solid #e2e8f0;
  }
  .packing-actual-records ::v-deep td.el-table__cell {
    display: grid;
    grid-template-columns: 82px minmax(0, 1fr);
    border: 0;
    padding: 4px 0;
    text-align: left;
  }
  .packing-actual-records ::v-deep td::before {
    color: #64748b;
    font-size: 12px;
    line-height: 23px;
  }
  .packing-actual-records ::v-deep td:nth-child(1)::before { content: '物料 / 规格'; }
  .packing-actual-records ::v-deep td:nth-child(2)::before { content: '实耗数量'; }
  .packing-actual-records ::v-deep td:nth-child(3)::before { content: '裁切面积 / 备注'; }
  .packing-actual-records ::v-deep td:nth-child(4)::before { content: '登记人 / 时间'; }
  .packing-actual-records ::v-deep td:nth-child(5)::before { content: '操作'; }
}
.packing-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 12px 0; }
.packing-grid > * { min-width: 0; }
.packing-grid label { display: flex; flex-direction: column; gap: 7px; }
.packing-parcel { background: #fff; border-bottom: 1px solid #e2e8f0; padding: 12px 0 16px; }
.packing-parcel-locked { background: #f8fafc; }
.packing-table-scroll { min-width: 0; overflow-x: auto; margin-bottom: 12px; }
.packing-table-scroll .el-select { width: 100%; }
.packing-table-scroll .el-input-number { width: 100%; }
.packing-balance,
.packing-requirements { margin: 12px 0; color: #475569; line-height: 1.7; overflow-wrap: anywhere; }
.packing-notice { color: #a16207; margin-bottom: 12px; }
.packing-picker { display: grid; grid-template-columns: 170px minmax(0, 1fr); gap: 14px; }
.packing-picker aside { min-width: 0; padding-right: 8px; border-right: 1px solid #e2e8f0; max-height: 350px; overflow: auto; }
.packing-picker > section { min-width: 0; overflow-x: auto; }
.packing-search { display: flex; gap: 8px; margin-bottom: 12px; }
.packing-search .el-input { min-width: 0; }
.packing-selected { display: flex; gap: 8px; flex-wrap: wrap; padding-top: 12px; }
.packing-share-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 16px 0 12px; }
.packing-share-head h4 { margin: 0; }
.packing-route-entry { padding: 12px 0; border-bottom: 1px solid #e2e8f0; overflow-wrap: anywhere; }
.packing-route-materials { margin: 12px 0; }
.packing-material-draft { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; padding: 10px 0; border-bottom: 1px solid #e2e8f0; }
.packing-material-draft > div { flex: 1; min-width: 150px; overflow-wrap: anywhere; }
.packing-inspection-reason { margin-top: 18px; }
.packing-locator {
  width: 100%;
  text-align: left;
  white-space: normal;
}
.packing-locator i {
  margin-left: 10px;
}
@media (max-width: 780px) {
  .packing-grid { grid-template-columns: minmax(0, 1fr); }
  .packing-picker { grid-template-columns: minmax(0, 1fr); }
  .packing-picker aside { max-height: 140px; border-right: 0; border-bottom: 1px solid #e2e8f0; }
}
.packing-material-entry {
  margin: 12px 0;
  padding: 12px 0;
  border-bottom: 1px solid #e2e8f0;
  min-width: 0;
}
.packing-usage-dimensions {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  margin: 12px 0;
}
.packing-usage-dimensions label { min-width: 0; color: #475569; font-size: 13px; }
.packing-usage-dimensions .el-input-number { display: block; margin-top: 6px; width: 100%; }
.packing-continuation { margin: 12px 0; overflow-wrap: anywhere; color: #92400e; }
.packing-continuation p { margin: 8px 0; }
@media (max-width: 780px) {
  .packing-usage-dimensions { grid-template-columns: minmax(0, 1fr); }
}
.packing-area {
  margin: 6px 0;
  padding: 6px 8px;
  border: 1px dashed #dcdfe6;
  border-radius: 4px;
}
.packing-area-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  font-size: 12px;
}
.packing-area-row .el-input-number {
  width: 96px;
}
.packing-area-tip {
  margin-top: 6px;
  font-size: 12px;
  color: #64748b;
}
</style>
<style>
.shipment-packing-dialog {
  display: flex;
  flex-direction: column;
  box-sizing: border-box;
  min-width: 0;
  max-width: calc(100vw - 32px);
  max-height: min(85vh, calc(100vh - 48px));
}
.shipment-packing-dialog .el-dialog__body {
  box-sizing: border-box;
  min-height: 0;
  min-width: 0;
  max-height: 65vh;
  overflow: auto;
}
.shipment-packing-dialog .el-dialog__footer {
  border-top: 1px solid #e2e8f0;
}
.shipment-packing-dialog .el-button--text:not(.is-disabled) {
  color: #008b4b;
}
.shipment-packing-dialog .el-button--default:not(.is-disabled):hover,
.shipment-packing-dialog .el-button--default:not(.is-disabled):focus {
  color: #00763f;
  background-color: #f0fdf4;
  border-color: #bbf7d0;
}
.shipment-packing-dialog .el-dialog__headerbtn:hover .el-dialog__close,
.shipment-packing-dialog .el-dialog__headerbtn:focus .el-dialog__close {
  color: #00763f;
}
.shipment-packing-dialog .packing-danger:not(.is-disabled) {
  color: #ef4444;
}
.shipment-packing-dialog .el-button--danger:not(.is-disabled) {
  color: #fff;
  background-color: #ef4444;
  border-color: #ef4444;
}
.shipment-packing-dialog .el-button--success:not(.is-disabled) {
  color: #fff;
  background-color: #008b4b;
  border-color: #008b4b;
}
.shipment-packing-dialog .el-button--success:not(.is-disabled):hover,
.shipment-packing-dialog .el-button--success:not(.is-disabled):focus {
  background-color: #00763f;
  border-color: #00763f;
}
.packing-panel .el-pagination.is-background,
.shipment-packing-dialog .el-pagination.is-background {
  box-sizing: border-box;
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  row-gap: 6px;
  min-width: 0;
  max-width: 100%;
}
.packing-panel .el-pagination.is-background .el-pager li:not(.disabled):hover,
.shipment-packing-dialog .el-pagination.is-background .el-pager li:not(.disabled):hover {
  color: #008b4b;
}
.packing-panel .el-pagination.is-background .el-pager li:not(.disabled).active,
.shipment-packing-dialog .el-pagination.is-background .el-pager li:not(.disabled).active {
  color: #fff;
  background-color: #008b4b;
  border-radius: 4px;
}
@media (max-width: 780px) {
  .packing-panel .el-pagination.is-background .el-pager,
  .shipment-packing-dialog .el-pagination.is-background .el-pager {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    row-gap: 6px;
    min-width: 0;
  }
  .packing-panel .el-pagination.is-background .el-pager li,
  .shipment-packing-dialog .el-pagination.is-background .el-pager li {
    margin: 0 2px;
    min-width: 25px;
  }
}
</style>
