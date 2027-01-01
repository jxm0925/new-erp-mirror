<template>
  <el-dialog title="登记实耗材料" :visible.sync="visible" append-to-body width="min(880px, calc(100vw - 32px))"
    top="5vh" custom-class="shipment-packing-dialog" :close-on-click-modal="false" :show-close="!saving"
    :close-on-press-escape="!saving" @close="onClose">
    <div class="actual-entry">
      <template v-if="!selectedItem">
        <div class="categories" aria-label="物料分类">
          <button v-for="category in categories" :key="category.id" type="button" :aria-pressed="categoryId === category.id"
            @click="categoryId = category.id; search()">{{ category.name }}</button>
        </div>
        <div class="search-bar">
          <el-input v-model="keyword" size="small" clearable maxlength="120" placeholder="编码 / 名称 / 规格 / 型号 / 材质"
            @keyup.enter.native="search()" @clear="search()" />
          <el-button type="success" size="small" icon="el-icon-search" @click="search()">查询</el-button>
        </div>
        <el-alert v-if="error" :title="error" type="error" show-icon :closable="false" />
        <table v-loading="loading" class="candidates">
          <thead>
            <tr><th>物料 / 编码</th><th>规格 / 型号 / 材质</th><th>分类</th><th class="stock">可用库存</th><th>操作</th></tr>
          </thead>
          <tbody>
            <tr v-for="item in rows" :key="item.id">
              <td><strong>{{ item.item_name }}</strong><small>{{ item.item_code }}</small></td>
              <td>{{ specText(item) || '—' }}</td>
              <td>{{ item.category_name || '—' }}</td>
              <td class="stock">
                {{ quantity(item.available_qty) }} {{ item.unit_name }}
                <small v-if="unavailable(item)" class="unavailable">{{ unavailable(item) }}</small>
              </td>
              <td>
                <el-button type="text" size="mini" :disabled="!!unavailable(item)" :title="unavailable(item)"
                  @click="select(item)">选择</el-button>
              </td>
            </tr>
            <tr v-if="!rows.length"><td colspan="5" class="empty">{{ loading ? '' : (error ? '请重新查询' : '没有符合条件的材料') }}</td></tr>
          </tbody>
        </table>
        <div class="paging">
          <span>共 {{ total }} 条</span>
          <el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :current-page="page"
            :total="total" @current-change="search" />
        </div>
      </template>

      <template v-else>
        <section class="selected">
          <div>
            <strong>{{ selectedItem.item_name }}</strong>
            <small>{{ [selectedItem.item_code, specText(selectedItem)].filter(Boolean).join(' · ') }}</small>
          </div>
          <div>
            可用库存 <b>{{ quantity(selectedItem.available_qty) }} {{ selectedItem.unit_name }}</b>
            <small>{{ precisionText }}</small>
          </div>
          <el-button type="text" size="small" icon="el-icon-refresh" :disabled="locked" @click="changeItem">更换物料</el-button>
        </section>
        <div class="amount-row">
          <label for="packing-actual-qty">实耗数量</label>
          <el-input id="packing-actual-qty" size="small" :value="qty" inputmode="decimal" :disabled="locked || useArea"
            :placeholder="useArea ? '按下方裁切面积换算' : precisionText" @input="manualQty = $event">
            <span slot="append">{{ selectedItem.unit_name }}</span>
          </el-input>
          <el-checkbox v-if="!['length_piece', 'length_measure'].includes(selectedItem.cutting_measure_role) && (selectedItem.unit_allow_decimal !== false || ['area_piece', 'area_measure'].includes(selectedItem.cutting_measure_role))" v-model="useArea" :disabled="locked">
            按板材裁切面积换算（选填）
          </el-checkbox>
        </div>

        <section v-if="useArea" class="area">
          <div class="board">
            <label>单片长度（mm）
              <el-input v-model.trim="area.board_length_mm" size="small" :disabled="locked" inputmode="decimal" placeholder="长度" />
            </label>
            <label>单片宽度（mm）
              <el-input v-model.trim="area.board_width_mm" size="small" :disabled="locked" inputmode="decimal" placeholder="宽度" />
            </label>
          </div>
          <div class="piece-head">
            <strong>裁切块</strong>
            <el-button type="text" size="mini" icon="el-icon-plus" :disabled="locked || area.pieces.length >= 50"
              @click="addPiece">添加裁切块（{{ area.pieces.length }}/50）</el-button>
          </div>
          <div v-for="(piece, i) in area.pieces" :key="piece.key" class="piece">
            <label>长（mm）
              <el-input v-model.trim="piece.length_mm" size="small" :disabled="locked" inputmode="decimal" placeholder="长度" />
            </label>
            <label>宽（mm）
              <el-input v-model.trim="piece.width_mm" size="small" :disabled="locked" inputmode="decimal" placeholder="宽度" />
            </label>
            <label>块数
              <el-input v-model.trim="piece.qty" size="small" :disabled="locked" inputmode="numeric" placeholder="块数" />
            </label>
            <el-button class="packing-danger" type="text" size="small" :disabled="locked || area.pieces.length === 1"
              @click="area.pieces.splice(i, 1)">移除</el-button>
          </div>
          <el-radio-group v-model="area.remnant" :disabled="locked" class="remnant">
            <el-radio label="return">余板回库（按面积扣）</el-radio>
            <el-radio label="loss">余板算损耗（按整片扣）</el-radio>
          </el-radio-group>
          <div v-if="calculation.issue" class="area-hint">{{ calculation.issue }}</div>
          <div v-else class="area-preview">
            <span>裁切面积 {{ calculation.used }} m²</span>
            <strong>扣库存 {{ qty }} {{ selectedItem.unit_name }}</strong>
            <span>损耗 {{ calculation.loss }} m²</span>
          </div>
        </section>

        <label class="remark">备注（选填）
          <el-input v-model="remark" type="textarea" :disabled="locked" :rows="2" maxlength="500" show-word-limit resize="vertical" />
        </label>
        <el-alert v-if="error" :title="error" :type="uncertain ? 'warning' : 'error'" show-icon :closable="false" />
      </template>
    </div>
    <div slot="footer">
      <el-button size="small" :disabled="saving" @click="visible = false">{{ uncertain ? '关闭并核对' : '取消' }}</el-button>
      <el-button v-if="selectedItem" type="success" size="small" :loading="saving" @click="submit">
        {{ uncertain ? '按原内容重试' : '登记并扣库' }}
      </el-button>
    </div>
  </el-dialog>
</template>

<script>
import { listPackingActualMaterialCandidates, recordPackingActualMaterial, shipmentCommandId } from '@/api/erp/shipment-packing'
import { packingAreaQuantity, sheetDimensions } from '@/utils/cutting-quantity.mjs'

const newPiece = key => ({ key, length_mm: '', width_mm: '', qty: '1' })
const validSize = value => /^\d{1,6}(?:\.\d{1,2})?$/.test(value) && Number(value) > 0
const mm = value => Number(value).toFixed(2)
const hundredths = value => BigInt(mm(value).replace('.', ''))

// 长宽以 0.01 mm 为整数单位，面积以 0.0001 mm² 计。与 PHP 的 bcdiv 一样，显示平方米截到四位。
function squareMetres(area) {
  const scaled = area / 1000000n
  const digits = String(scaled < 0n ? -scaled : scaled).padStart(5, '0')
  return (scaled < 0n ? '-' : '') + digits.slice(0, -4) + '.' + digits.slice(-4)
}

function calculateArea(area, item) {
  if (!validSize(area.board_length_mm) || !validSize(area.board_width_mm)) {
    return { issue: '请填写单片长宽，毫米数须大于 0，整数最多 6 位，小数最多 2 位。' }
  }
  if (!area.pieces.length || area.pieces.length > 50) return { issue: '请登记 1 至 50 条裁切块。' }
  const board = hundredths(area.board_length_mm) * hundredths(area.board_width_mm)
  const pieces = []
  let used = 0n
  for (const piece of area.pieces) {
    if (!validSize(piece.length_mm) || !validSize(piece.width_mm)) {
      return { issue: `请填写第 ${pieces.length + 1} 行裁切长宽，毫米数须大于 0，整数最多 6 位，小数最多 2 位。` }
    }
    if (!/^\d+$/.test(piece.qty) || Number(piece.qty) < 1 || Number(piece.qty) > 10000) {
      return { issue: `第 ${pieces.length + 1} 行块数须为 1 至 10000 的整数。` }
    }
    used += hundredths(piece.length_mm) * hundredths(piece.width_mm) * BigInt(piece.qty)
    pieces.push({ length_mm: mm(piece.length_mm), width_mm: mm(piece.width_mm), qty: Number(piece.qty) })
  }

  const result = packingAreaQuantity(used, board, area.remnant === 'loss', item)
  if (!result) return { issue: '请核对库存单位精度和面积换算因子。' }
  const { units, places, lossArea } = result
  if (units === 0n || units > 1000000n * (10n ** BigInt(places))) {
    return { issue: '换算后的实耗数量须大于 0 且不超过 1000000，请核对尺寸与块数。' }
  }
  // 登记接口最多接收 4 位，不能再次取整改变后端根据面积认定的扣库数量。
  if (places > 4 && units % (10n ** BigInt(places - 4)) !== 0n) {
    return { issue: '换算后的扣库数量超过 4 位小数，无法按面积登记。请核对单位精度或改为手动填量。' }
  }
  return {
    qty: String(Number(units) / (10 ** places)),
    used: squareMetres(used), loss: squareMetres(lossArea),
    usage: { board_length_mm: mm(area.board_length_mm), board_width_mm: mm(area.board_width_mm), pieces, remnant: area.remnant }
  }
}

function commandScope(operationId) {
  const user = JSON.parse(localStorage.getItem('erp_user') || '{}')
  const actor = Number(user.legacy_id || user.id)
  if (!actor || !localStorage.getItem('erp_token')) throw new Error('请先登录 ERP')
  const env = new URL(process.env.VUE_APP_BASE_API || '/', window.location.origin).href
  return `erp_packing_actual:${env}:${actor}:${operationId}:`
}

// 实耗不进入发货命令表。用字段顺序固定、数字已规范化的请求作为指纹，
// 先持久化再发送，断网或刷新后只能用原命令重放相同内容，避免重复扣库。
function prepareCommand(scope, payload) {
  const key = scope + JSON.stringify(payload)
  const id = localStorage.getItem(key) || shipmentCommandId()
  localStorage.setItem(key, id)
  return {
    payload: { ...payload, client_command_id: id },
    clear() {
      // 旧响应不得误删另一次登记。清理失败也不能将已成功扣库的请求当作失败重发。
      try {
        if (localStorage.getItem(key) === id) localStorage.removeItem(key)
        return true
      } catch { return false }
    }
  }
}

export default {
  name: 'ShipmentPackingActualMaterialDialog',
  data: () => ({
    visible: false, operationId: null, scope: '', categories: [], categoryId: 0, keyword: '', query: '',
    loading: false, sequence: 0, rows: [], page: 1, total: 0, selectedItem: null,
    manualQty: '', useArea: false, area: null, pieceKey: 0, remark: '',
    saving: false, pendingCommand: null, error: ''
  }),
  computed: {
    uncertain() { return Boolean(this.pendingCommand) },
    locked() { return this.saving || this.uncertain },
    unitPlaces() {
      if (this.selectedItem?.unit_allow_decimal === false) return 0
      return Number(this.selectedItem?.unit_decimal_places || 0)
    },
    places() { return Math.min(4, this.unitPlaces) },
    precisionText() { return this.places ? `最多保留 ${this.places} 位小数` : '仅填整数' },
    calculation() {
      if (!this.useArea) return null
      if (!Number.isInteger(this.unitPlaces) || this.unitPlaces < 0 || this.unitPlaces > 8) return { issue: '请核对库存单位精度。' }
      return calculateArea(this.area, this.selectedItem)
    },
    qty() { return this.useArea ? this.calculation.qty || '' : this.manualQty.trim() }
  },
  beforeDestroy() { this.sequence++ },
  methods: {
    open(operation, item) {
      if (this.visible || this.saving || !operation?.actual_material_report?.can_record) return
      try {
        this.scope = commandScope(operation.id)
      } catch {
        this.$message.error('无法读取登录信息或浏览器存储，请检查后再登记。')
        return
      }
      this.operationId = operation.id
      this.categories = [{ id: 0, name: '全部' }, ...(operation.actual_material_report.categories || [])]
      this.keyword = this.query = this.error = ''
      this.categoryId = this.total = 0
      this.page = 1
      this.pendingCommand = null
      this.visible = true
      if (item && !this.unavailable(item)) this.select(item)
      else this.changeItem()
    },
    onClose() {
      this.sequence++
      this.loading = false
      if (this.uncertain) {
        this.pendingCommand = null
        this.$emit('refresh')
      }
    },
    specText(item) {
      return [...new Set([item.spec, item.model, item.material_grade].map(v => String(v || '').trim()).filter(Boolean))].join(' / ')
    },
    quantity(value) { return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 }) },
    unavailable(item) { return item.unavailable_reason || (Number(item.available_qty) > 0 ? '' : '无可用库存') },
    async search(page = 1) {
      if (!this.visible || this.selectedItem) return
      // 切换筛选、翻页和重开弹窗均可与上一次请求交叠，只接收当前查询的结果。
      const sequence = ++this.sequence
      const keyword = this.keyword.trim()
      this.page = keyword === this.query ? page : 1
      this.scrollToTop()
      this.query = keyword
      this.rows = []
      this.error = ''
      this.loading = true
      try {
        const { data } = await listPackingActualMaterialCandidates(this.operationId, {
          category_id: this.categoryId || undefined, keyword, page: this.page, per_page: 10
        })
        if (sequence !== this.sequence) return
        this.rows = data.data.list
        this.total = Number(data.data.total)
        this.page = Number(data.data.current_page)
      } catch (error) {
        if (sequence !== this.sequence) return
        this.total = 0
        this.error = error.userMessage || '读取实耗材料失败，请重新查询。'
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    changeItem() {
      if (this.locked) return
      this.selectedItem = null
      this.search(this.page)
    },
    select(item) {
      if (this.locked || this.unavailable(item)) return
      this.sequence++
      this.loading = false
      this.selectedItem = { ...item }
      this.scrollToTop()
      this.error = this.manualQty = this.remark = ''
      this.useArea = false
      const size = sheetDimensions(item)
      this.area = {
        board_length_mm: String(size.length_mm || ''), board_width_mm: String(size.width_mm || ''),
        pieces: [newPiece(++this.pieceKey)], remnant: 'return'
      }
    },
    addPiece() {
      if (this.area.pieces.length < 50) this.area.pieces.push(newPiece(++this.pieceKey))
    },
    scrollToTop() {
      this.$nextTick(() => {
        const body = this.$el.querySelector('.el-dialog__body')
        if (body) body.scrollTop = 0
      })
    },
    showError(message) {
      this.error = message
      this.$nextTick(() => this.$el.querySelector('.el-alert')?.scrollIntoView({ block: 'nearest' }))
    },
    async submit() {
      if (!this.visible || !this.selectedItem || this.saving) return
      if (this.calculation?.issue) return this.showError(this.calculation.issue)
      const qty = this.qty
      if (!/^(?:\d+|\d*\.\d+)$/.test(qty) || Number(qty) <= 0 || Number(qty) > 1000000) {
        return this.showError('实耗数量须大于 0 且不超过 1000000。')
      }
      if ((qty.split('.')[1] || '').length > this.places) return this.showError('实耗数量' + this.precisionText + '。')
      const payload = { item_id: this.selectedItem.id, qty: String(Number(qty)), remark: this.remark.trim() }
      if (this.useArea) payload.area_usage = this.calculation.usage
      // 另一标签页可能已重放成功并清掉缓存。本弹窗仍须沿用第一次发出的完整请求。
      let command = this.pendingCommand
      try {
        if (commandScope(this.operationId) !== this.scope) return this.showError('登录账号已变更，请关闭后重新打开作业。')
        if (!command) command = prepareCommand(this.scope, payload)
      } catch {
        return this.showError('无法保存登记请求，本次未提交。请检查登录状态和浏览器存储空间。')
      }
      this.saving = true
      this.error = ''
      try {
        await recordPackingActualMaterial(this.operationId, command.payload)
      } catch (error) {
        const status = error.response?.status
        const definite = [400, 403, 404, 409, 422].includes(status)
        if (definite && !command.clear()) this.$message.warning('请检查浏览器存储，未能清理本次登记请求。')
        if (this._isDestroyed) return
        this.pendingCommand = definite ? null : command
        if (this.uncertain) {
          return this.showError('登记结果待确认。请保留原内容重试，或关闭弹窗刷新核对实耗明细。')
        }
        const details = error.response?.data?.details
        if (status === 422 && Number(details?.short_qty) > 0) this.selectedItem.available_qty = details.available_qty
        return this.showError(error.userMessage || '实耗材料登记失败，请核对后重试。')
      } finally {
        this.saving = false
      }
      const cleared = command.clear()
      if (this._isDestroyed) return
      this.pendingCommand = null
      this.visible = false
      if (cleared) this.$message.success('实耗材料已登记并扣减库存。')
      else this.$message.warning('已登记并扣库，但浏览器未能清理请求，请核对明细。')
      this.$emit('refresh')
    }
  }
}
</script>

<style scoped>
.actual-entry,
.actual-entry * {
  box-sizing: border-box;
  min-width: 0;
}
.actual-entry {
  color: #475569;
  font-size: 14px;
  line-height: 1.55;
  overflow-wrap: anywhere;
}
.actual-entry strong {
  color: #1e293b;
}
.actual-entry small {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.categories,
.search-bar,
.paging,
.selected,
.amount-row,
.piece-head,
.remnant,
.area-preview {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px 12px;
}
.categories button {
  padding: 5px 14px;
  border: 1px solid #e2e8f0;
  border-radius: 18px;
  color: #475569;
  background: #fff;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.categories button:hover {
  color: #00763f;
  border-color: #008b4b;
}
.categories button[aria-pressed="true"] {
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
}
.search-bar {
  margin: 14px 0;
}
.search-bar .el-input {
  flex: 1 1 140px;
}
.candidates {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  font-size: 13px;
}
.candidates th,
.candidates td {
  padding: 10px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
}
.candidates th {
  background: #f8fafc;
}
.candidates th:nth-child(3) {
  width: 16%;
}
.candidates th:last-child {
  width: 70px;
}
.candidates th:last-child,
.candidates td:last-child,
.candidates .empty {
  text-align: center;
}
.candidates .empty {
  height: 100px;
  color: #64748b;
}
.candidates .stock {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.candidates .unavailable {
  color: #ef4444;
}
.paging {
  justify-content: flex-end;
  color: #64748b;
  font-size: 13px;
  margin-top: 12px;
}
.selected {
  justify-content: space-between;
  padding: 12px 16px;
  border-radius: 8px;
  background: #f8fafc;
}
.selected > div:first-child {
  flex: 1 1 220px;
}
.selected b {
  color: #008b4b;
  font-variant-numeric: tabular-nums;
}
.amount-row {
  margin: 18px 0;
}
.amount-row .el-input {
  max-width: 255px;
}
.amount-row .el-checkbox,
.remnant .el-radio {
  margin-right: 0;
  white-space: normal;
}
.board,
.piece {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.area {
  border-top: 1px solid #e2e8f0;
  padding-top: 12px;
}
.board > label,
.piece > label,
.remark {
  display: grid;
  gap: 5px;
  color: #475569;
  font-size: 13px;
}
.piece-head {
  justify-content: space-between;
  margin: 12px 0 4px;
}
.piece {
  grid-template-columns: repeat(3, minmax(0, 1fr)) auto;
  align-items: end;
  margin-bottom: 8px;
}
.remnant {
  margin: 14px 0;
  gap: 14px;
}
.area-hint {
  font-size: 13px;
  color: #64748b;
}
.area-preview {
  padding: 10px 14px;
  border-radius: 6px;
  color: #00763f;
  background: #f0fdf4;
  font-variant-numeric: tabular-nums;
}
.area-preview strong {
  color: #00763f;
}
.remark,
.actual-entry .el-alert {
  margin-top: 14px;
}
.actual-entry ::v-deep .el-textarea__inner {
  padding-bottom: 20px;
}
.actual-entry ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner,
.actual-entry ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.actual-entry ::v-deep .el-checkbox__input.is-checked + .el-checkbox__label,
.actual-entry ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #00763f;
}
.actual-entry ::v-deep .el-input__inner:focus,
.actual-entry ::v-deep .el-textarea__inner:focus,
.actual-entry ::v-deep .el-checkbox__inner:hover,
.actual-entry ::v-deep .el-radio__inner:hover {
  border-color: #008b4b;
}
@media (max-width: 780px) {
  .amount-row,
  .board,
  .piece {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
  }
  .amount-row .el-input {
    max-width: none;
  }
  .piece {
    border-bottom: 1px solid #e2e8f0;
    padding-bottom: 6px;
  }
  .piece .el-button {
    justify-self: end;
  }
  .candidates,
  .candidates tbody {
    display: block;
  }
  .candidates thead {
    display: none;
  }
  .candidates tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    border-bottom: 1px solid #e2e8f0;
    padding: 10px 0;
  }
  .candidates td,
  .candidates .stock {
    grid-column: 1;
    text-align: left;
    padding: 1px 0;
    border: 0;
  }
  .candidates .stock::before {
    content: "可用库存 ";
    color: #64748b;
  }
  .candidates td:last-child:not(.empty) {
    grid-column: 2;
    grid-row: 1 / 5;
    padding-left: 10px;
  }
  .candidates .empty {
    grid-column: 1 / -1;
    line-height: 100px;
  }
  .paging ::v-deep .el-pagination {
    padding: 0;
  }
}
</style>
