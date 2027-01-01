<template>
  <div>
    <section v-if="showList" class="inventory-view">
      <div class="page-head">
        <div>
          <div class="head-left">
            <span class="head-icon"><i :class="'el-icon-edit-outline'" /></span>
            <div class="head-title-wrap">
              <div class="title-row">
                <h1 class="page-title">手工调整</h1>
                <el-tag size="small" type="success" effect="plain" class="head-tag total-tag">共 {{ adjustmentPagination.total }} 条调整单</el-tag>
                <el-tag v-if="adjustmentStats.submitted_count > 0" size="small" type="warning" effect="plain" class="sub-total-tag">{{ adjustmentStats.submitted_count }} 张待审批或过账</el-tag>
              </div>
            </div>
          </div>

        </div>
        <div class="head-actions">
          <el-button size="small" icon="el-icon-refresh" class="btn-refresh" @click="loadAdjustments()">刷新</el-button>
          <el-button v-if="$can('inventory.adjustment.create')" size="small" type="success" class="btn-theme-create" icon="el-icon-plus" @click="openAdjustmentDrawer()">手工调整</el-button>
        </div>
      </div>

      <div class="erp-page-tip">
        <i class="el-icon-info" />
        <span>库存流水为库存变化唯一依据，生成后只读不可编辑或删除；手工调整按审批设置办理，无需审批且有过账权限时提交即过账，后续反过账只能通过反向事务处理。</span>
      </div>

      <div class="metric-grid four">
        <article :class="{ 'clickable-card': true, 'active-metric': !adjustmentQuery.status }" @click="filterAdjustmentByStatus('')"><i class="el-icon-download green" /><span>调整单数</span><strong>{{ adjustmentPagination.total }}</strong></article>
        <article :class="{ 'clickable-card': true, 'active-metric': adjustmentQuery.status === 'posted' }" @click="filterAdjustmentByStatus('posted')"><i class="el-icon-refresh green" /><span>已过账调整</span><strong>{{ adjustmentStats.posted_count }}</strong></article>
        <article :class="{ 'clickable-card': true, 'active-metric': adjustmentQuery.status === 'submitted' }" @click="filterAdjustmentByStatus('submitted')"><i class="el-icon-time orange" /><span>待审批或过账</span><strong>{{ adjustmentStats.submitted_count }}</strong></article>
        <article :class="{ 'clickable-card': true, 'active-metric': adjustmentQuery.status === 'draft' }" @click="filterAdjustmentByStatus('draft')"><i class="el-icon-refresh-left neutral" /><span>草稿调整</span><strong>{{ adjustmentStats.draft_count }}</strong></article>
      </div>

      <section class="filter-panel tx-filter">
        <label>调整单号<el-input v-model="adjustmentQuery.no" size="small" placeholder="请输入调整单号" /></label>
        <label>调整原因<el-select v-model="adjustmentQuery.reason" size="small" clearable placeholder="全部"><el-option v-for="reason in adjustmentReasons" :key="reason.value" :label="reason.optionLabel" :value="reason.value" /></el-select></label>
        <label>物料编码/名称<el-input v-model="adjustmentQuery.keyword" size="small" placeholder="支持编码/名称查询" /></label>
        <label>状态<el-select v-model="adjustmentQuery.status" size="small" clearable placeholder="全部"><el-option label="草稿" value="draft" /><el-option label="已提交" value="submitted" /><el-option label="已过账" value="posted" /><el-option label="已取消" value="cancelled" /></el-select></label>
        <label>更新日期<el-date-picker v-model="adjustmentQuery.dateRange" type="daterange" size="small" range-separator="至" start-placeholder="开始日期" end-placeholder="结束日期" value-format="yyyy-MM-dd" /></label>
        <div class="filter-actions">
          <el-button size="small" type="success" @click="searchAdjustments">查询</el-button>
          <el-button size="small" @click="resetAdjustmentQuery">重置</el-button>
        </div>
      </section>

      <div class="disabled-legend">手工调整单提交后按审批设置办理，过账时生成库存流水并更新余额。详情请点击单据查看。</div>

      <section class="tx-layout">
        <div class="table-card">

          <el-table class="adjustment-table" :data="filteredAdjustmentRows" size="mini" border @row-click="viewAdjustment" @row-dblclick="viewAdjustment">
            <el-table-column label="调整单号 / 创建时间" min-width="124">
              <template slot-scope="{ row }">
                <div>{{ row.adjustment_no }}</div>
                <div class="adjustment-sub">{{ row.created_at }}</div>
              </template>
            </el-table-column>
            <el-table-column label="物料 / 规格" min-width="120">
              <template slot-scope="{ row }">
                <div>{{ row.item_name || '-' }}</div>
                <div class="adjustment-sub">{{ row.item_code }}</div>
                <div v-if="row.item_spec && !row.item_name.includes(row.item_spec)" class="adjustment-sub">{{ row.item_spec }}</div>
              </template>
            </el-table-column>
            <el-table-column label="仓库 / 库位 / 批次" min-width="116">
              <template slot-scope="{ row }">
                <div>{{ row.warehouse_name || '-' }} / {{ row.location_name || '-' }}</div>
                <div class="adjustment-sub">{{ row.batch_no || '-' }}</div>
              </template>
            </el-table-column>
            <el-table-column label="调整原因 / 数量" min-width="98" align="right">
              <template slot-scope="{ row }">
                <div>{{ adjustmentReasonLabel(row.reason) }}</div>
                <div :class="row.change_qty >= 0 ? 'green-text' : 'red-text'">{{ row.direction_text }} {{ row.change_qty > 0 ? '+' : '' }}{{ row.change_qty }}</div>
              </template>
            </el-table-column>
            <el-table-column label="状态 / 经办人" min-width="90">
              <template slot-scope="{ row }">
                <el-tag size="mini" :type="adjustmentStatusType(row.status)">{{ row.approval_pending ? '审批中' : adjustmentStatusText(row.status) }}</el-tag>
                <div class="adjustment-sub">制单 {{ row.created_by_name }}</div>
                <div class="adjustment-sub">过账 {{ row.posted_by_name }}</div>
              </template>
            </el-table-column>
            <el-table-column label="操作" :width="hasAdjustmentActions ? 142 : 82" align="center">
              <template slot-scope="{ row }">
                <div class="row-actions">
                  <el-button size="mini" type="text" @click.stop="viewAdjustment(row)">查看</el-button>
                  <el-button v-if="row.status === 'draft' && $can('inventory.adjustment.create')" size="mini" type="text" @click.stop="submitExistingAdjustment(row)">提交</el-button>
                  <el-button v-if="row.status === 'draft' && $can('inventory.adjustment.delete')" size="mini" type="text" class="red-text" @click.stop="deleteAdjustment(row)">删除</el-button>
                  <el-button v-if="row.status === 'submitted' && !row.approval_pending && $can('inventory.adjustment.confirm')" size="mini" type="success" @click.stop="postAdjustment(row)">确认过账</el-button>
                  <el-button v-if="row.status === 'submitted' && !row.approval_pending && ($can('inventory.adjustment.create') || $can('inventory.adjustment.confirm'))" size="mini" type="text" @click.stop="cancelAdjustment(row)">取消</el-button>
                  <span v-if="row.approval_pending" class="readonly-text">等待审批</span>
                  <span v-if="['posted', 'cancelled'].includes(row.status)" class="readonly-text">只读</span>
                </div>
              </template>
            </el-table-column>
          </el-table>

          <div class="table-footer">
            <span>双击行或点“查看”打开详情。</span>
            <el-pagination small layout="total, sizes, prev, pager, next" :page-sizes="[10, 20, 50, 100]" :current-page.sync="adjustmentPagination.page" :page-size.sync="adjustmentPagination.per_page" :total="adjustmentPagination.total" @current-change="loadAdjustments" @size-change="handleAdjustmentSizeChange" />
          </div>
        </div>
      </section>
    </section>
    <el-dialog
      title="手工库存调整单"
      :visible.sync="adjustmentDrawerVisible"
      width="min(580px, calc(100vw - 32px))"
      top="5vh"
      append-to-body
      custom-class="adjustment-dialog"
      :close-on-click-modal="false"
    >
      <div class="adjustment-dialog-body">
        <el-alert title="调整单过账后才会改变库存余额；调整后不允许出现负库存。" type="info" :closable="false" show-icon />
        <el-form :model="adjustmentForm" label-position="top" size="small">
          <el-form-item label="调整原因">
            <el-select v-model="adjustmentForm.reason" placeholder="请选择调整原因">
              <el-option v-for="reason in formAdjustmentReasons" :key="reason.value" :label="reason.optionLabel" :value="reason.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="库存对象（物料 / 仓库 / 库位 / 批次）">
            <div class="balance-picker-card">
              <div>
                <strong>{{ adjustmentForm.item_code ? `${adjustmentForm.item_code} / ${adjustmentForm.item_name}${adjustmentForm.item_spec ? '（' + adjustmentForm.item_spec + '）' : ''}` : '未选择库存对象' }}</strong>
                <span>{{ adjustmentForm.warehouse_name || '-' }} / {{ adjustmentForm.location_name || '-' }} / {{ adjustmentForm.batch_no || '-' }}</span>
                <small v-if="adjustmentForm.balance_id">
                  账面库存：{{ adjustmentForm.current_on_hand }}&emsp;可用库存：{{ adjustmentForm.current_available }}&emsp;锁定库存：{{ adjustmentForm.current_locked }}&emsp;不合格数量：{{ adjustmentForm.current_defective }}&emsp;待处理数量：{{ adjustmentForm.current_pending }}
                </small>
              </div>
              <el-button size="mini" type="success" plain @click="openBalancePicker">选择库存对象</el-button>
            </div>
          </el-form-item>
          <div class="adjustment-readonly-grid">
            <span><b>物料</b>{{ adjustmentForm.item_code || '-' }} / {{ adjustmentForm.item_name || '-' }}{{ adjustmentForm.item_spec ? '（' + adjustmentForm.item_spec + '）' : '' }}</span>
            <span><b>单位</b>{{ adjustmentForm.unit_name || '-' }}</span>
            <span><b>仓库</b>{{ adjustmentForm.warehouse_name || '-' }}</span>
            <span><b>库位</b>{{ adjustmentForm.location_name || '-' }}</span>
            <span><b>批次</b>{{ adjustmentForm.batch_no || '-' }}</span>
          </div>
          <div class="adjustment-stock-preview">
            <article><span>账面</span><strong>{{ adjustmentForm.current_on_hand }}</strong></article>
            <article><span>可用</span><strong>{{ adjustmentForm.current_available }}</strong></article>
            <article><span>锁定</span><strong>{{ adjustmentForm.current_locked }}</strong></article>
            <article :class="{ danger: adjustmentWillBeNegative }"><span>调整后账面</span><strong>{{ adjustmentAfterOnHand }}</strong></article>
            <article :class="{ danger: adjustmentWillBeNegative }"><span>调整后可用</span><strong>{{ adjustmentAfterAvailable }}</strong></article>
          </div>
          <el-form-item label="调整数量"><el-input-number ref="adjustmentQtyInput" v-model="adjustmentForm.change_qty" :min="0" :max="999999" controls-position="right" @input="syncAdjustmentQty" @change="syncAdjustmentQty" @input.native="syncAdjustmentQtyFromNative" /></el-form-item>
          <el-radio-group v-model="adjustmentForm.direction" @change="handleAdjustmentDirectionChange">
            <el-radio label="increase">增加（正数）</el-radio>
            <el-radio label="decrease">减少（负数）</el-radio>
          </el-radio-group>
          <section v-if="adjustmentForm.serial_tracking_mode !== 'none'" class="adjustment-serial-card">
            <div class="adjustment-serial-head">
              <div>
                <strong>设备编号 / 序列号</strong>
                <small>{{ adjustmentSerialPolicyText }}</small>
              </div>
              <el-tag size="mini" :type="adjustmentForm.serial_tracking_mode === 'required' ? 'warning' : 'info'">
                {{ adjustmentForm.serial_tracking_mode === 'required' ? '必须逐件编号' : '按需编号' }}
              </el-tag>
            </div>

            <template v-if="adjustmentForm.direction === 'increase'">
              <div class="adjustment-serial-actions">
                <el-button size="mini" type="success" plain :loading="adjustmentSerialGenerating" @click="generateAdjustmentSerials">一次生成 {{ adjustmentIntegerQty }} 个</el-button>
                <el-button size="mini" @click="adjustmentForm.serial_text = ''">清空</el-button>
              </div>
              <el-input v-model="adjustmentForm.serial_text" type="textarea" :rows="5" resize="vertical" placeholder="支持扫码枪连续扫描或手工输入；每行一个编号，扫描后回车自动进入下一行" @input="adjustmentForm.serial_number_source = 'manual'" />
            </template>

            <template v-else>
              <el-select
                v-model="adjustmentForm.selected_serial_numbers"
                multiple filterable remote reserve-keyword collapse-tags
                :remote-method="searchAdjustmentSerials"
                :loading="adjustmentSerialLoading"
                placeholder="搜索并选择当前库位、当前批次的可用编号">
                <el-option v-for="serial in adjustmentSerialOptions" :key="serial.id" :label="serial.serial_no" :value="serial.serial_no" />
              </el-select>
              <small class="adjustment-serial-stock">当前库存对象共有 {{ adjustmentSerialTotal }} 个可用编号；只允许选择本物料 / 仓库 / 库位 / 批次中的编号。</small>
            </template>

            <div class="adjustment-serial-count" :class="{ danger: !adjustmentSerialCountValid }">
              已{{ adjustmentForm.direction === 'increase' ? '录入' : '选择' }} {{ adjustmentSerialEntries.length }} 个，调整数量 {{ adjustmentIntegerQty }}
            </div>
          </section>
          <el-alert v-if="adjustmentWillBeNegative" class="rule-alert" title="调整后会出现负库存，系统不允许保存、提交或过账。" type="error" :closable="false" show-icon />
          <el-form-item label="备注"><el-input v-model="adjustmentForm.remark" type="textarea" :rows="4" maxlength="200" show-word-limit placeholder="请输入备注" /></el-form-item>
        </el-form>
      </div>
      <span slot="footer">
        <el-button size="small" @click="adjustmentDrawerVisible = false">取消</el-button>
        <el-button size="small" @click="saveAdjustmentDraft">保存草稿</el-button>
        <el-button size="small" type="success" @click="submitAdjustment">提交调整</el-button>
      </span>
    </el-dialog>
    <transition name="el-fade-in">
      <aside v-if="adjustmentDetailVisible" class="adjustment-panel adjustment-detail-panel" :style="{ zIndex: panelZIndex }">
        <header>
          <h3>调整单详情</h3>
          <button type="button" @click="adjustmentDetailVisible = false"><i class="el-icon-close" /></button>
        </header>
        <div v-if="selectedAdjustment" class="adjustment-panel-body">
          <dl class="detail-dl adjustment-detail-dl">
            <dt>调整单号</dt><dd>{{ selectedAdjustment.adjustment_no }}</dd>
            <dt>状态</dt><dd><el-tag size="mini" :type="adjustmentStatusType(selectedAdjustment.status)">{{ selectedAdjustment.approval_pending ? '审批中' : adjustmentStatusText(selectedAdjustment.status) }}</el-tag></dd>
            <dt>调整原因</dt><dd>{{ adjustmentReasonLabel(selectedAdjustment.reason) }}</dd>
            <dt>物料</dt><dd>{{ selectedAdjustment.item_code }} / {{ selectedAdjustment.item_name || '-' }}</dd>
            <dt>仓库</dt><dd>{{ selectedAdjustment.warehouse_name || '-' }}</dd>
            <dt>库位</dt><dd>{{ selectedAdjustment.location_name || '-' }}</dd>
            <dt>批次</dt><dd>{{ selectedAdjustment.batch_no || '-' }}</dd>
            <dt>调整方向</dt><dd>{{ selectedAdjustment.direction_text }}</dd>
            <dt>调整数量</dt><dd :class="selectedAdjustment.change_qty >= 0 ? 'green-text' : 'red-text'">{{ selectedAdjustment.change_qty > 0 ? '+' : '' }}{{ selectedAdjustment.change_qty }}</dd>
            <dt v-if="selectedAdjustment.serial_numbers && selectedAdjustment.serial_numbers.length">设备编号</dt>
            <dd v-if="selectedAdjustment.serial_numbers && selectedAdjustment.serial_numbers.length" class="adjustment-detail-serials">
              <el-tag v-for="serial in selectedAdjustment.serial_numbers" :key="serial" size="mini">{{ serial }}</el-tag>
            </dd>
            <dt>更新时间</dt><dd>{{ selectedAdjustment.updated_at || '-' }}</dd>
          </dl>
          <el-alert class="rule-alert" title="这是调整单详情。库存流水请在“库存流水”页面按来源单号追溯。" type="info" :closable="false" show-icon />
        </div>
        <footer>
          <el-button size="small" @click="adjustmentDetailVisible = false">关闭</el-button>
          <el-button v-if="selectedAdjustment && selectedAdjustment.status === 'draft' && $can('inventory.adjustment.create')" size="small" type="success" @click="submitExistingAdjustment(selectedAdjustment)">提交调整</el-button>
          <el-button v-if="selectedAdjustment && selectedAdjustment.status === 'draft' && $can('inventory.adjustment.delete')" size="small" type="danger" plain @click="deleteAdjustment(selectedAdjustment)">删除草稿</el-button>
          <el-button v-if="selectedAdjustment && selectedAdjustment.status === 'submitted' && !selectedAdjustment.approval_pending && $can('inventory.adjustment.confirm')" size="small" type="success" @click="postAdjustment(selectedAdjustment)">确认过账</el-button>
          <el-button v-if="selectedAdjustment && selectedAdjustment.status === 'submitted' && !selectedAdjustment.approval_pending && ($can('inventory.adjustment.create') || $can('inventory.adjustment.confirm'))" size="small" @click="cancelAdjustment(selectedAdjustment)">取消调整</el-button>
        </footer>
      </aside>
    </transition>

    <el-dialog title="选择库存对象" :visible.sync="balancePickerVisible" width="820px" append-to-body class="balance-picker-dialog">
      <section class="filter-panel picker-filter">
        <label>物料编码/名称<el-input v-model="balancePickerQuery.keyword" size="small" placeholder="支持编码、名称模糊查询" /></label>
        <label>仓库<paged-record-select v-model="balancePickerQuery.warehouse" entity="warehouses" title="选择仓库" placeholder="全部" @change="balancePickerQuery.location = ''" /></label>
        <label>库位<paged-record-select v-model="balancePickerQuery.location" entity="locations" :params="{ warehouse_id: balancePickerQuery.warehouse || undefined }" title="选择库位" placeholder="全部" /></label>
        <label>批次号<el-input v-model="balancePickerQuery.batch" size="small" placeholder="请输入批次号" /></label>
        <label>库存状态<el-select v-model="balancePickerQuery.status" size="small" clearable placeholder="全部"><el-option label="有库存" value="has_stock" /><el-option label="有异常数量" value="has_quality" /></el-select></label>
        <el-button size="small" type="success" @click="searchBalancePickerRows">查询</el-button>
        <el-button size="small" @click="resetBalancePickerQuery">重置</el-button>
      </section>
      <el-table :data="pagedBalancePickerRows" size="mini" border highlight-current-row>
        <el-table-column prop="item_code" label="物料编码" min-width="112" fixed show-overflow-tooltip />
        <el-table-column prop="item_name" label="物料名称" min-width="128" fixed show-overflow-tooltip />
        <el-table-column prop="warehouse_name" label="仓库" min-width="92" show-overflow-tooltip />
        <el-table-column prop="location_name" label="库位" width="86" show-overflow-tooltip />
        <el-table-column prop="batch_no" label="批次号" min-width="108" show-overflow-tooltip />
        <el-table-column prop="quantity_on_hand" label="账面" width="76" align="right" />
        <el-table-column prop="quantity_available" label="可用" width="76" align="right" />
        <el-table-column prop="quantity_locked" label="锁定" width="76" align="right" />
        <el-table-column prop="quantity_defective" label="不合格" width="76" align="right" />
        <el-table-column prop="quantity_pending" label="待处理" width="76" align="right" />
        <el-table-column label="操作" width="96" fixed="right">
          <template slot-scope="{ row }"><el-button size="mini" type="success" plain @click="chooseBalanceFromPicker(row)">选择</el-button></template>
        </el-table-column>
      </el-table>
      <div class="picker-footer">
        <span />
        <el-pagination small layout="total, sizes, prev, pager, next" :page-sizes="[10, 20, 50, 100]" :current-page.sync="balancePickerPagination.page" :page-size.sync="balancePickerPagination.per_page" :total="balancePickerPagination.total" @current-change="loadBalancePickerRows" @size-change="handleBalancePickerSizeChange" />
      </div>
    </el-dialog>
  </div>
</template>

<script>
import inventoryViewHelpers from './inventoryViewHelpers'
import PopupManager from 'element-ui/lib/utils/popup/popup-manager'
import PagedRecordSelect from '@/components/common/PagedRecordSelect.vue'
import { listInventoryBalances, listInventoryBalanceSerials, listInventoryAdjustments, listInventoryAdjustmentReasons, generateInventoryAdjustmentSerials, saveInventoryAdjustment, submitInventoryAdjustment, postInventoryAdjustment, cancelInventoryAdjustment, deleteInventoryAdjustment } from '@/api/erp/inventory'

export default {
  name: 'InventoryAdjustmentsView',
  components: { PagedRecordSelect },
  props: {
    pageRoute: { type: Object, required: true },
    refreshInventory: { type: Function, required: true },
    showList: { type: Boolean, default: true }
  },
  data() {
    return {
      adjustmentQuery: { no: '', reason: '', keyword: '', status: '', dateRange: [] },
      adjustmentPagination: { page: 1, per_page: 10, total: 0 },
      adjustmentStats: { posted_count: 0, submitted_count: 0, draft_count: 0 },
      adjustmentDetailVisible: false,
      selectedAdjustment: null,
      adjustmentDrawerVisible: false,
      panelZIndex: 2000,
      adjustmentForm: this.defaultAdjustmentForm(),
      adjustmentReasons: [],
      reasonRequestSeq: 0,
      selectedAdjustmentBalance: null,
      adjustmentSaving: false,
      balancePickerVisible: false,
      balancePickerQuery: { keyword: '', warehouse: '', location: '', batch: '', status: '' },
      balancePickerPagination: { page: 1, per_page: 10, total: 0 },
      balancePickerRequestSeq: 0,
      balancePickerRows: [],
      adjustmentSerialOptions: [],
      adjustmentSerialLoading: false,
      adjustmentSerialGenerating: false,
      adjustmentSerialTotal: 0,
      adjustmentRows: [],
      adjustmentReqSeq: 0,
      adjustmentLoading: false
    }
  },
  computed: {
    formAdjustmentReasons() {
      const savedReason = this.adjustmentForm.id && this.adjustmentForm.savedReason
      return this.adjustmentReasons.filter(row => row.enabled || row.value === savedReason)
    },
    filteredAdjustmentRows() {
      return this.adjustmentRows
    },
    hasAdjustmentActions() {
      return this.filteredAdjustmentRows.some(row => row.status === 'draft' || row.status === 'submitted')
    },
    adjustmentBalanceOptions() {
      return this.balancePickerRows.filter(row => row.item_id && row.warehouse_id && row.location_id)
    },
    filteredBalancePickerRows() {
      return this.adjustmentBalanceOptions
    },
    pagedBalancePickerRows() {
      return this.filteredBalancePickerRows
    },
    adjustmentAfterOnHand() {
      return Number(this.adjustmentForm.current_on_hand || 0) + this.normalizedAdjustmentQty()
    },
    adjustmentAfterAvailable() {
      return Number(this.adjustmentForm.current_available || 0) + this.normalizedAdjustmentQty()
    },
    adjustmentWillBeNegative() {
      if (!this.adjustmentForm.balance_id || !this.normalizedAdjustmentQty()) return false
      return this.adjustmentAfterOnHand < 0 || this.adjustmentAfterAvailable < 0
    },
    adjustmentIntegerQty() {
      const qty = Number(this.adjustmentForm.change_qty || 0)
      return Number.isInteger(qty) && qty > 0 ? qty : 0
    },
    adjustmentSerialEntries() {
      const values = this.adjustmentForm.direction === 'increase'
        ? this.serialNumberList(this.adjustmentForm.serial_text)
        : (this.adjustmentForm.selected_serial_numbers || [])
      return values.map(value => String(value || '').trim()).filter(Boolean)
    },
    adjustmentSerialHasDuplicates() {
      return new Set(this.adjustmentSerialEntries).size !== this.adjustmentSerialEntries.length
    },
    adjustmentSerialCountValid() {
      const qty = Number(this.adjustmentForm.change_qty || 0)
      const count = this.adjustmentSerialEntries.length
      if (!Number.isInteger(qty) || qty <= 0 || this.adjustmentSerialHasDuplicates) return false
      if (this.adjustmentForm.serial_tracking_mode === 'required') return count === qty
      return count <= qty
    },
    adjustmentSerialPolicyText() {
      if (this.adjustmentForm.direction === 'increase') return '增加库存时可一次生成，也可扫描供应商编号或手工逐行录入。'
      return '减少库存时必须从当前库存对象的可用编号中选择，过账后编号同步转为“已调整出库”。'
    }
  },
  watch: {
    'pageRoute.fullPath': {
      immediate: true,
      handler() {
        if (!this.showList) return
        const query = this.pageRoute.query || {}
        if (query.adjustment_no) {
          this.adjustmentQuery.no = String(query.adjustment_no)
          this.adjustmentPagination.page = 1
        }
        this.loadAdjustments()
      }
    },
    adjustmentDetailVisible(visible) { if (visible) this.panelZIndex = PopupManager.nextZIndex() },
    balancePickerQuery: { deep: true, handler() { this.balancePickerPagination.page = 1 } }
  },
  beforeDestroy() {
    ++this.reasonRequestSeq
    ++this.balancePickerRequestSeq
    ++this.adjustmentReqSeq
  },
  methods: {
    ...inventoryViewHelpers,
    async loadAdjustmentReasons() {
      const seq = ++this.reasonRequestSeq
      try {
        const reasons = await listInventoryAdjustmentReasons()
        if (seq !== this.reasonRequestSeq) return
        this.adjustmentReasons = reasons.data.map(row => ({
          ...row, optionLabel: row.enabled ? row.label : row.label + '（已停用）'
        }))
      } catch {
        if (seq !== this.reasonRequestSeq) return
        this.$message.error('调整原因加载失败，请刷新后重试。')
        return false
      }
      return true
    },
    async loadAdjustments() {
      const seq = ++this.adjustmentReqSeq
      this.adjustmentLoading = true
      try {
        const [res] = await Promise.all([listInventoryAdjustments({
          page: this.adjustmentPagination.page,
          per_page: this.adjustmentPagination.per_page,
          adjustment_no: this.adjustmentQuery.no,
          reason: this.adjustmentQuery.reason,
          keyword: this.adjustmentQuery.keyword,
          status: this.adjustmentQuery.status,
          date_from: this.adjustmentQuery.dateRange?.[0] || '',
          date_to: this.adjustmentQuery.dateRange?.[1] || ''
        }), this.loadAdjustmentReasons()])
        if (seq !== this.adjustmentReqSeq) return
        this.adjustmentRows = (res.data.data || []).map(this.mapAdjustment)
        this.applyPagination(this.adjustmentPagination, res.data)
        this.adjustmentStats = { ...this.adjustmentStats, ...(res.data.stats || {}) }
      } catch (error) {
        if (seq === this.adjustmentReqSeq) this.$message.error(error.userMessage || '列表加载失败，请重试。')
      } finally {
        if (seq === this.adjustmentReqSeq) this.adjustmentLoading = false
      }
    },
    async loadBalancePickerRows() {
      const requestSeq = ++this.balancePickerRequestSeq
      const res = await listInventoryBalances(this.balancePickerParams())
      if (requestSeq !== this.balancePickerRequestSeq) return
      this.balancePickerRows = (res.data.data || []).map(this.mapBalance)
      this.applyPagination(this.balancePickerPagination, res.data)
    },
    balancePickerParams() {
      return {
        page: this.balancePickerPagination.page,
        per_page: this.balancePickerPagination.per_page,
        keyword: this.balancePickerQuery.keyword,
        warehouse_id: this.balancePickerQuery.warehouse,
        location_id: this.balancePickerQuery.location,
        batch_no: this.balancePickerQuery.batch,
        inventory_status: this.balancePickerQuery.status
      }
    },
    filterAdjustmentByStatus(status) {
      this.adjustmentQuery.status = this.adjustmentQuery.status === status ? '' : status
      this.searchAdjustments()
    },
    searchAdjustments() {
      this.adjustmentPagination.page = 1
      this.loadAdjustments()
    },
    resetAdjustmentQuery() {
      this.adjustmentQuery = { no: '', reason: '', keyword: '', status: '', dateRange: [] }
      this.searchAdjustments()
    },
    handleAdjustmentSizeChange(size) {
      this.adjustmentPagination.per_page = size
      this.adjustmentPagination.page = 1
      this.loadAdjustments()
    },
    searchBalancePickerRows() {
      this.balancePickerPagination.page = 1
      this.loadBalancePickerRows()
    },
    resetBalancePickerQuery() {
      this.balancePickerQuery = { keyword: '', warehouse: '', location: '', batch: '', status: '' }
      this.searchBalancePickerRows()
    },
    handleBalancePickerSizeChange(size) {
      this.balancePickerPagination.per_page = size
      this.balancePickerPagination.page = 1
      this.loadBalancePickerRows()
    },
    mapAdjustment(row) {
      const first = (row.items || [])[0] || {}
      return {
        id: row.id,
        adjustment_no: row.adjustment_no,
        status: row.adjustment_status,
        approval_pending: !!row.approval_pending,
        reason: row.reason || '-',
        reason_label: this.adjustmentReasonLabel(row.reason),
        item_code: first.item?.item_code || '',
        item_name: first.item?.item_name || '',
        item_spec: [first.item?.spec, first.item?.model].filter(Boolean).join(' / '),
        created_by_name: row.created_by_name || '—',
        posted_by_name: row.posted_by_name || (row.adjustment_status === 'posted' ? '未记录' : '—'),
        warehouse_name: first.warehouse?.warehouse_name || '',
        location_name: first.location?.location_name || '',
        batch_no: first.batch_no || '',
        serial_numbers: (first.serials || []).map(serial => serial.serial_no),
        change_qty: Number(first.change_qty || 0),
        direction_text: Number(first.change_qty || 0) >= 0 ? '增加' : '减少',
        created_at: this.dateTime(row.created_at || row.updated_at),
        updated_at: this.dateTime(row.updated_at || row.created_at)
      }
    },
    defaultAdjustmentForm() {
      return {
        id: null,
        reason: '',
        savedReason: '',
        balance_id: null,
        item_id: null,
        item_code: '',
        item_name: '',
        unit_id: null,
        unit_name: '',
        warehouse_id: null,
        warehouse_name: '',
        location_id: null,
        location_name: '',
        batch_no: '',
        current_on_hand: 0,
        current_available: 0,
        current_locked: 0,
        current_defective: 0,
        current_pending: 0,
        serial_tracking_mode: 'none',
        serial_text: '',
        serial_number_source: 'manual',
        selected_serial_numbers: [],
        change_qty: 0,
        direction: 'increase',
        remark: ''
      }
    },
    viewAdjustment(row) {
      this.selectedAdjustment = row
      this.adjustmentDetailVisible = true
    },
    async openAdjustmentFromBalance(row) {
      if (!await this.loadAdjustmentReasons()) return
      const target = row
      this.adjustmentForm = this.defaultAdjustmentForm()
      this.selectedAdjustmentBalance = null
      if (target) this.applyAdjustmentBalance(target)
      this.adjustmentDrawerVisible = true
    },
    openAdjustmentDrawer() { return this.openAdjustmentFromBalance(null) },
    async openBalancePicker() {
      this.balancePickerPagination.page = 1
      this.balancePickerVisible = true
      await this.loadBalancePickerRows()
    },
    chooseBalanceFromPicker(row) {
      this.applyAdjustmentBalance(row)
      this.balancePickerVisible = false
    },
    applyAdjustmentBalance(balance) {
      if (!balance) return
      this.selectedAdjustmentBalance = balance
      this.adjustmentForm = {
        ...this.adjustmentForm,
        balance_id: balance.id,
        item_id: balance.item_id,
        item_code: balance.item_code,
        item_name: balance.item_name,
        item_spec: balance.spec || '',
        unit_id: balance.unit_id,
        unit_name: balance.unit,
        warehouse_id: balance.warehouse_id,
        warehouse_name: balance.warehouse_name,
        location_id: balance.location_id,
        location_name: balance.location_name,
        batch_no: balance.batch_no,
        current_on_hand: Number(balance.quantity_on_hand || 0),
        current_available: Number(balance.quantity_available || 0),
        current_locked: Number(balance.quantity_locked || 0),
        current_defective: Number(balance.quantity_defective || 0),
        current_pending: Number(balance.quantity_pending || 0),
        serial_tracking_mode: balance.serial_tracking_mode || 'none',
        serial_text: '',
        selected_serial_numbers: []
      }
      this.adjustmentSerialOptions = []
      this.adjustmentSerialTotal = 0
      if (this.adjustmentForm.serial_tracking_mode !== 'none') this.loadAdjustmentSerialOptions()
    },
    handleAdjustmentDirectionChange() {
      this.adjustmentForm.serial_text = ''
      this.adjustmentForm.selected_serial_numbers = []
      if (this.adjustmentForm.direction === 'decrease' && this.adjustmentForm.serial_tracking_mode !== 'none') this.loadAdjustmentSerialOptions()
    },
    async loadAdjustmentSerialOptions(keyword = '') {
      if (!this.adjustmentForm.balance_id || this.adjustmentForm.serial_tracking_mode === 'none') {
        this.adjustmentSerialOptions = []
        this.adjustmentSerialTotal = 0
        return
      }
      this.adjustmentSerialLoading = true
      try {
        const response = await listInventoryBalanceSerials(this.adjustmentForm.balance_id, {
          keyword: String(keyword || '').trim(),
          serial_status: 'available',
          page: 1,
          per_page: 10
        })
        const page = response.data || {}
        this.adjustmentSerialOptions = page.data || []
        this.adjustmentSerialTotal = Number(page.total || 0)
      } catch (error) {
        this.$message.error(error.userMessage || '可用设备编号加载失败')
      } finally {
        this.adjustmentSerialLoading = false
      }
    },
    searchAdjustmentSerials(keyword) {
      this.loadAdjustmentSerialOptions(keyword)
    },
    async generateAdjustmentSerials() {
      if (!this.adjustmentForm.item_id || !this.adjustmentIntegerQty) return this.$message.warning('请先选择库存对象，并输入大于 0 的整数调整数量。')
      this.adjustmentSerialGenerating = true
      try {
        const response = await generateInventoryAdjustmentSerials({ item_id: this.adjustmentForm.item_id, quantity: this.adjustmentIntegerQty })
        this.adjustmentForm.serial_text = (response.data.data || []).join('\n')
        this.adjustmentForm.serial_number_source = 'system'
        this.$message.success(`已一次生成 ${this.adjustmentSerialEntries.length} 个唯一编号`)
      } catch (error) {
        this.$message.error(error.userMessage || '设备编号生成失败')
      } finally {
        this.adjustmentSerialGenerating = false
      }
    },
    async saveAdjustmentDraft() {
      if (this.adjustmentSaving) return
      this.syncAdjustmentQtyFromInput()
      if (!this.validateAdjustmentForm()) return
      this.adjustmentSaving = true
      try {
        await saveInventoryAdjustment(this.adjustmentPayload())
        this.$message.success('已保存草稿')
        this.adjustmentDrawerVisible = false
        await this.refreshAdjustmentInventory()
      } catch (error) {
        this.$message.error(error.userMessage || '保存调整单失败')
      } finally {
        this.adjustmentSaving = false
      }
    },
    async submitAdjustment() {
      if (this.adjustmentSaving) return
      this.syncAdjustmentQtyFromInput()
      if (!this.validateAdjustmentForm()) return
      const draftForm = this.adjustmentForm
      const payload = this.adjustmentPayload()
      this.adjustmentSaving = true
      try {
        await this.$confirm('确认提交当前调整单？提交后按审批设置办理，无需审批且有过账权限时会立即更新库存，提交后不能再编辑。', '提交调整', { type: 'warning' })
        const saved = await saveInventoryAdjustment(payload)
        draftForm.id = saved.data.data.id
        draftForm.savedReason = saved.data.data.reason
        const response = await submitInventoryAdjustment(saved.data.data.id)
        this.$message.success(response.data.message || '调整单已提交。')
        if (this.adjustmentForm === draftForm) this.adjustmentDrawerVisible = false
        await this.refreshAdjustmentInventory(response.data.data?.adjustment_status === 'posted')
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') {
          const message = error.userMessage || '提交调整单失败'
          this.$message.error(draftForm.id ? `草稿已保存，提交未完成：${message}` : message)
        }
      } finally {
        this.adjustmentSaving = false
      }
    },
    async postAdjustment(adj) {
      try {
        await this.$confirm(`确认过账调整单 ${adj.adjustment_no}？过账后将生成库存流水并改变库存余额，不能直接撤销。`, '确认调整过账', { type: 'warning' })
        await postInventoryAdjustment(adj.id)
        this.$message.success('调整已过账，已生成库存流水。')
        await this.refreshAdjustmentInventory(true)
        this.adjustmentDetailVisible = false
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '调整过账失败')
      }
    },
    async submitExistingAdjustment(adj) {
      try {
        await this.$confirm(`确认提交调整单 ${adj.adjustment_no}？提交后按审批设置办理，无需审批且有过账权限时会立即更新库存，提交后不能再编辑。`, '提交调整', { type: 'warning' })
        const response = await submitInventoryAdjustment(adj.id)
        this.$message.success(response.data.message || '调整单已提交。')
        await this.refreshAdjustmentInventory(response.data.data?.adjustment_status === 'posted')
        this.adjustmentDetailVisible = false
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '提交调整单失败')
      }
    },
    async cancelAdjustment(adj) {
      try {
        await this.$confirm(`确认取消调整单 ${adj.adjustment_no}？取消后不改变库存，单据转为只读。`, '取消调整', { type: 'warning' })
        await cancelInventoryAdjustment(adj.id)
        this.$message.success('调整单已取消，未改变库存。')
        this.adjustmentDetailVisible = false
        await this.loadAdjustments()
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '取消调整单失败')
      }
    },
    refreshAdjustmentInventory(posted = false) { return this.refreshInventory(posted) },
    async deleteAdjustment(adj) {
      try {
        await this.$confirm(`确认删除草稿调整单 ${adj.adjustment_no}？删除后无法恢复。`, '删除草稿', { type: 'warning' })
        await deleteInventoryAdjustment(adj.id)
        this.$message.success('草稿调整单已删除。')
        this.adjustmentDetailVisible = false
        await this.loadAdjustments()
      } catch (error) {
        if (error !== 'cancel' && error !== 'close') this.$message.error(error.userMessage || '删除草稿调整单失败')
      }
    },
    validateAdjustmentForm() {
      if (!this.adjustmentForm.reason) {
        this.$message.warning('请选择调整原因。')
        return false
      }
      if (!this.formAdjustmentReasons.some(row => row.value === this.adjustmentForm.reason)) {
        this.$message.warning('请选择已启用的调整原因。')
        return false
      }
      if (!this.adjustmentForm.balance_id || !this.adjustmentForm.item_id || !this.adjustmentForm.warehouse_id || !this.adjustmentForm.location_id) {
        this.$message.warning('请先从真实库存余额中选择一个物料 + 仓库 + 库位 + 批次对象。')
        return false
      }
      if (Number(this.adjustmentForm.change_qty || 0) <= 0) {
        this.$message.warning('调整数量必须大于 0。')
        return false
      }
      if (this.adjustmentWillBeNegative) {
        this.$message.warning('调整后不能出现负库存，请重新输入数量。')
        return false
      }
      if (this.adjustmentForm.serial_tracking_mode !== 'none') {
        const qty = Number(this.adjustmentForm.change_qty || 0)
        if (!Number.isInteger(qty)) {
          this.$message.warning('涉及设备编号或序列号时，调整数量必须为整数。')
          return false
        }
        if (this.adjustmentSerialHasDuplicates) {
          this.$message.warning('设备编号或序列号存在重复，请逐件核对。')
          return false
        }
        if (!this.adjustmentSerialCountValid) {
          const policy = this.adjustmentForm.serial_tracking_mode === 'required'
            ? `必须录入或选择与调整数量一致的 ${qty} 个唯一编号。`
            : '编号数量不能超过调整数量。'
          this.$message.warning(policy)
          return false
        }
      }
      return true
    },
    syncAdjustmentQty(value) {
      if (value !== undefined && value !== null && value !== '') this.adjustmentForm.change_qty = Number(value)
    },
    syncAdjustmentQtyFromNative(event) {
      const value = event && event.target ? event.target.value : ''
      if (value !== '') this.adjustmentForm.change_qty = Number(value)
    },
    syncAdjustmentQtyFromInput() {
      const component = this.$refs.adjustmentQtyInput
      const input = component && component.$el && component.$el.querySelector('input')
      if (input && input.value !== '') this.adjustmentForm.change_qty = Number(input.value)
    },
    adjustmentPayload() {
      return {
        id: this.adjustmentForm.id,
        reason: this.adjustmentForm.reason,
        remark: this.adjustmentForm.remark,
        items: [{
          item_id: this.adjustmentForm.item_id,
          warehouse_id: this.adjustmentForm.warehouse_id,
          location_id: this.adjustmentForm.location_id,
          batch_no: this.adjustmentForm.batch_no,
          change_qty: this.normalizedAdjustmentQty(),
          unit_id: this.adjustmentForm.unit_id,
          remark: this.adjustmentForm.remark,
          serial_entries: this.adjustmentSerialEntries.map(serialNo => ({
            serial_no: serialNo,
            source: this.adjustmentForm.direction === 'increase' ? this.adjustmentForm.serial_number_source : 'manual'
          }))
        }]
      }
    },
    normalizedAdjustmentQty() {
      const qty = Math.abs(Number(this.adjustmentForm.change_qty || 0))
      return this.adjustmentForm.direction === 'decrease' ? -qty : qty
    },
    adjustmentStatusText(status) {
      return ({ draft: '草稿', submitted: '已提交', posted: '已过账', cancelled: '已取消' })[status] || status
    },
    adjustmentStatusType(status) {
      return ({ draft: 'info', submitted: 'warning', posted: 'success', cancelled: 'info' })[status] || 'info'
    },
    adjustmentReasonLabel(reason) {
      return this.adjustmentReasons.find(row => row.value === reason)?.label || reason || '-'
    }
  }
}
</script>

<style scoped src="./inventory-board.css"></style>
<style scoped>
.adjustment-table ::v-deep .cell {
  padding-inline: 5px;
  line-height: 1.55;
  word-break: normal;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}
.adjustment-sub {
  color: #64748b;
}
.adjustment-table .row-actions {
  gap: 8px;
  min-width: 0;
}
.adjustment-table .row-actions .el-button--success {
  padding: 6px;
}
.adjustment-table .row-actions .el-button--text:not(.red-text) {
  color: #008b4b;
}
.table-card ::v-deep .el-table__empty-block {
  position: sticky;
  left: 0;
  max-width: 100%;
}
.filter-actions {
  display: inline-flex;
  flex-wrap: nowrap;
  gap: 8px;
  flex-shrink: 0;
}
.filter-actions .el-button {
  margin: 0;
  white-space: nowrap;
  flex-shrink: 0;
}
</style>
