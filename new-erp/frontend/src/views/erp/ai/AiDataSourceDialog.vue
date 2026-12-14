<template>
  <el-dialog class="mcp-dialog source-dialog" append-to-body top="0" width="960px" :visible="true"
    :title="dialogTitle" :show-close="!saving"
    :close-on-click-modal="false" :close-on-press-escape="!saving" @close="close">
    <div slot="title" class="source-head">
      <span class="el-dialog__title">{{ dialogTitle }}</span>
      <nav v-if="!row" class="steps" aria-label="新增白名单表步骤">
        <button class="step" :class="{ complete: !pickingTable }" :aria-current="pickingTable ? 'step' : null"
          :disabled="pickingTable || switching || saving || stale" @click="pickingTable = true">
          <span>{{ pickingTable ? '1' : '✓' }}</span>选择数据表
        </button>
        <span class="step-line" aria-hidden="true"></span>
        <button class="step" :aria-current="!pickingTable ? 'step' : null"
          :disabled="!table || !pickingTable || switching || saving || stale" @click="chooseTable(table)">
          <span>2</span>配置字段与权限
        </button>
      </nav>
    </div>
    <fieldset class="source-form" :disabled="saving || stale">
      <transition :name="stepDirection" mode="out-in" @before-leave="leaveStep"
        @enter="enterStep" @after-enter="switching = false">
        <section v-if="!row && pickingTable" key="tables" class="picker table-picker">
          <div class="inline search">
            <label class="search-box">
              <i class="el-icon-search" aria-hidden="true"></i>
              <input v-model="tables.keyword" class="input" type="search" maxlength="160" autocomplete="off"
                placeholder="表名或注释" aria-label="搜索数据表" @input="schedule(tables, $event)" @keyup.enter="load(tables)">
            </label>
            <button class="btn btn-primary" @click="load(tables)">搜索</button>
            <button class="btn" @click="tables.keyword = ''; load(tables)">重置</button>
          </div>
          <div v-if="tables.loading" class="option-grid" role="status" aria-label="正在查询数据表">
            <div v-for="n in 6" :key="n" class="skeleton table-skeleton" aria-hidden="true"></div>
          </div>
          <div v-else-if="tables.error" class="error-text" role="alert">
            {{ tables.error }} <button class="link-btn" @click="load(tables)">重试</button>
          </div>
          <template v-else>
            <div v-if="tables.items.length" class="option-grid">
              <button v-for="item in tables.items" :key="item.table_name" class="type-card table-option"
                :class="{ selected: table === item.table_name }" :aria-pressed="table === item.table_name"
                @click="chooseTable(item.table_name)">
                <i class="table-icon el-icon-s-grid" aria-hidden="true"></i>
                <span class="table-copy">
                  <strong>{{ item.table_name }}</strong>
                  <span v-if="item.table_comment" class="comment">{{ item.table_comment }}</span>
                </span>
                <span class="row-count">约 {{ item.table_rows.toLocaleString('zh-CN') }} 行</span>
                <i class="table-arrow" aria-hidden="true">→</i>
              </button>
            </div>
            <div v-else class="sub-text">没有可选数据表</div>
            <ai-mcp-pager :page="tables.page" :total="tables.total" @change="load(tables, $event)" />
          </template>
        </section>

        <section v-else key="configuration" class="configuration">
          <div class="inline section-head">
            <div class="inline">
              <strong>数据表</strong>
              <code class="code-pill">{{ table }}</code>
              <span v-if="softDelete" class="badge slate">软删列：{{ softDelete }}</span>
            </div>
            <button v-if="!row" class="link-btn" @click="pickingTable = true">
              <i class="el-icon-refresh" aria-hidden="true"></i> 更换数据表
            </button>
          </div>
          <div v-if="inspecting" class="configuration" role="status" aria-label="正在读取字段">
            <div class="form-grid" aria-hidden="true">
              <div v-for="n in 2" :key="n" class="skeleton form-skeleton"></div>
            </div>
            <div class="option-grid section-card" aria-hidden="true">
              <div v-for="n in 8" :key="n" class="skeleton"></div>
            </div>
          </div>
          <div v-else-if="inspectError" class="error-text" role="alert">
            {{ inspectError }} <button class="link-btn" @click="inspect(table)">重试</button>
          </div>
          <template v-else>
            <label v-if="softDeleteChanged" class="inline warn-box">
              <input v-model="confirmScope" type="checkbox">
              原软删列 {{ row.soft_delete_column }} 已失效，确认按当前表结构保存
            </label>
            <div class="form-grid">
              <div class="form-item">
                <label for="source-code">数据源编码</label>
                <input id="source-code" v-model.trim="code" class="input" maxlength="64" :readonly="!!row"
                  placeholder="小写字母开头，可用数字、下划线和短横线">
              </div>
              <div class="form-item">
                <label for="source-name">名称</label>
                <input id="source-name" v-model.trim="name" class="input" maxlength="100" placeholder="数据源名称">
              </div>
            </div>

            <section class="picker section-card">
              <div class="inline section-head">
                <div class="inline">
                  <strong><i class="el-icon-finished" aria-hidden="true"></i> 安全字段</strong>
                  <span class="selection-count">已选 {{ selected.length }} / 40</span>
                  <span class="selection-meter" aria-hidden="true">
                    <span :style="{ transform: 'scaleX(' + selected.length / 40 + ')' }"></span>
                  </span>
                </div>
                <div class="inline">
                  <button class="link-btn" :disabled="selected.length >= 40 || selected.length === safeColumns.length" @click="selectSafe">全选安全列</button>
                  <button class="link-btn" :disabled="!selected.length" @click="selected = []">清空</button>
                </div>
              </div>
              <div class="inline column-filters">
                <label class="search-box">
                  <i class="el-icon-search" aria-hidden="true"></i>
                  <input v-model="columnKeyword" type="search" class="input" maxlength="160" autocomplete="off"
                    placeholder="筛选列名或标签" aria-label="筛选列名或标签">
                </label>
                <div v-if="safeColumns.length < columns.length" class="segmented" role="group" aria-label="列范围">
                  <button :class="{ active: !safeOnly }" :aria-pressed="!safeOnly" @click="safeOnly = false">全部列</button>
                  <button :class="{ active: safeOnly }" :aria-pressed="safeOnly" @click="safeOnly = true">仅安全列</button>
                </div>
              </div>
              <div v-if="removed.length" class="warn-box">保存将移除失效字段 {{ removed.join('、') }}</div>
              <div v-if="visibleColumns.length" class="option-grid column-grid">
                <div v-for="col in visibleColumns" :key="col.column_name" class="column"
                  :class="{ locked: col.blocked, chosen: selected.includes(col.column_name) }">
                  <template v-if="col.blocked">
                    <i class="el-icon-lock" aria-label="已锁定"></i>
                    <span>{{ col.column_name }}</span>
                    <span class="lock-reason">{{ col.blocked_reason }}</span>
                  </template>
                  <template v-else>
                    <label class="field-name">
                      <input v-model="selected" type="checkbox" :value="col.column_name"
                        :disabled="selected.length >= 40 && !selected.includes(col.column_name)">
                      <span>{{ col.column_name }} <em>{{ col.data_type }}</em></span>
                    </label>
                    <input v-model="col.label" class="input" maxlength="100" placeholder="中文标签" :aria-label="col.column_name + ' 中文标签'"
                      :readonly="!selected.includes(col.column_name)"
                      @focus="editingColumn = col.column_name" @blur="editingColumn = ''">
                    <label class="amount">
                      <input v-model="col.amount" type="checkbox" :aria-label="col.column_name + ' 金额列'"
                        :disabled="col.fixedAmount || !selected.includes(col.column_name)">金额列
                    </label>
                  </template>
                </div>
              </div>
              <div v-else class="sub-text" role="status">没有匹配的字段</div>
            </section>

            <section ref="permissionSection" class="picker section-card">
              <div class="inline section-head">
                <div class="inline">
                  <strong><i class="el-icon-key" aria-hidden="true"></i> 所需 ERP 权限（任一）</strong>
                  <span class="badge green">{{ permissions.length }} / 20</span>
                </div>
                <button class="link-btn panel-trigger" :aria-expanded="pickingPermissions" @click="togglePermissions">
                  {{ pickingPermissions ? '收起' : '选择权限' }} <i class="el-icon-arrow-down" aria-hidden="true"></i>
                </button>
              </div>
              <transition-group name="mcp-item" tag="div" class="inline permission-list" @before-leave="$event.inert = true">
                <button v-for="item in permissions" :key="item" class="permission-chip" :aria-label="'移除 ' + item"
                  @click="permissions = permissions.filter(code => code !== item)">
                  <span>{{ item }}</span><i class="el-icon-close" aria-hidden="true"></i>
                </button>
              </transition-group>
              <transition name="panel-slide" @before-leave="$event.inert = true">
                <div v-if="pickingPermissions" class="picker">
                  <div class="inline search">
                    <label class="search-box">
                      <i class="el-icon-search" aria-hidden="true"></i>
                      <input v-model="rights.keyword" class="input" type="search" maxlength="160" autocomplete="off"
                        placeholder="权限名称或编码" aria-label="搜索 ERP 权限" @input="schedule(rights, $event)" @keyup.enter="load(rights)">
                    </label>
                    <button class="btn btn-primary" @click="load(rights)">搜索</button>
                    <button class="btn" @click="rights.keyword = ''; load(rights)">重置</button>
                  </div>
                  <div v-if="rights.loading" class="option-grid" role="status" aria-label="正在查询权限">
                    <div v-for="n in 6" :key="n" class="skeleton" aria-hidden="true"></div>
                  </div>
                  <div v-else-if="rights.error" class="error-text" role="alert">
                    {{ rights.error }} <button class="link-btn" @click="load(rights)">重试</button>
                  </div>
                  <template v-else>
                    <div v-if="rights.items.length" class="option-grid">
                      <label v-for="item in rights.items" :key="item.code" class="check-item">
                        <input v-model="permissions" type="checkbox" :value="item.code"
                          :disabled="permissions.length >= 20 && !permissions.includes(item.code)">
                        <span><strong>{{ item.name }}</strong>{{ item.code }}</span>
                      </label>
                    </div>
                    <div v-else class="sub-text">没有匹配的权限</div>
                    <ai-mcp-pager :page="rights.page" :total="rights.total" @change="load(rights, $event)" />
                  </template>
                </div>
              </transition>
            </section>

            <div class="form-item">
              <label>行级本人过滤</label>
              <div class="segmented">
                <button :class="{ active: owner === null }" :aria-pressed="owner === null" @click="owner = null">不限制（按权限全表）</button>
                <button v-for="col in ownerColumns" :key="col.column_name" :class="{ active: owner === col.column_name }"
                  :aria-pressed="owner === col.column_name" @click="owner = col.column_name">
                  {{ col.column_name }}{{ col.suggested_owner ? ' · 推荐' : '' }}
                </button>
              </div>
              <span v-if="invalidOwner" class="error-text" role="alert">{{ owner }} 不可用，请重选本人过滤列。</span>
            </div>
            <div class="inline section-head">
              <div class="inline">
                <strong>默认排序列</strong>
                <button class="btn panel-trigger order-trigger" :aria-expanded="pickingOrder" @click="pickingOrder = !pickingOrder">
                  <span>{{ order || '选择排序列' }}</span> <i class="el-icon-arrow-down" aria-hidden="true"></i>
                </button>
                <span v-if="invalidOrder" class="error-text" role="alert">请重选非金额列。</span>
              </div>
              <div class="inline">
                <strong>启用</strong>
                <label class="switch"><input v-model="enabled" type="checkbox" aria-label="启用数据源"><span class="slider"></span></label>
              </div>
            </div>
            <transition name="panel-slide" @before-leave="$event.inert = true" @enter="revealPanel">
              <div v-if="pickingOrder" class="segmented order-options">
                <button v-for="col in orderColumns" :key="col.column_name" :class="{ active: order === col.column_name }"
                  :aria-pressed="order === col.column_name" @click="order = col.column_name; pickingOrder = false">{{ col.column_name }}</button>
                <span v-if="!orderColumns.length" class="error-text">没有可用排序列</span>
              </div>
            </transition>
          </template>
        </section>
      </transition>
    </fieldset>
    <div slot="footer" class="dialog-foot">
      <span v-if="error && !pickingTable" class="error-text" role="alert">{{ error }}</span>
      <button class="btn" :disabled="saving" @click="close">取消</button>
      <button v-if="!pickingTable" class="btn btn-primary" :disabled="switching || !ready" @click="save">{{ saving ? '保存中…' : '保存' }}</button>
    </div>
  </el-dialog>
</template>

<script>
import { listAiDataSourceTables, inspectAiDataSourceColumns, listAiDataSourcePermissions } from '../../../api/erp/ai'
import { createAiDataSource, updateAiDataSource } from '../../../api/erp/ai'
import AiMcpPager from './AiMcpPager.vue'
import { errorText } from './aiMcpUtils'

function picker(request) {
  return { request, keyword: '', page: 1, total: 0, items: [], loading: false, error: '', seq: 0, timer: null }
}

function fieldOption(col, row) {
  if (col.blocked) return col
  const key = col.column_name
  // 与服务端强制金额保护保持一致。total_qty 等只作建议，编辑时尊重已保存的选择。
  const fixedAmount = /amount|price|receivable|(?:^|_)(?:subtotal|grand_total|total|fee|currency)$/i.test(key)
  const existing = row?.allowed_fields.includes(key)
  const label = existing && Object.prototype.hasOwnProperty.call(row.field_labels, key) ? row.field_labels[key] : col.suggested_label
  return {
    ...col, label: (label || key).slice(0, 100), fixedAmount,
    amount: fixedAmount || (existing ? row.amount_fields.includes(key) : col.suggested_amount)
  }
}

export default {
  name: 'AiDataSourceDialog',
  components: { AiMcpPager },
  props: { row: { type: Object, default: null } },
  data() {
    return {
      tables: picker(listAiDataSourceTables), rights: picker(listAiDataSourcePermissions),
      pickingTable: !this.row, switching: false, pickingPermissions: false, pickingOrder: false,
      table: this.row?.table_name || '', code: '', name: '', softDelete: null, confirmScope: false, columns: [],
      columnKeyword: '', safeOnly: false, editingColumn: '',
      selected: [], permissions: [], owner: null, order: '', enabled: true,
      inspecting: false, inspectError: '', inspectSeq: 0, saving: false, stale: false, error: ''
    }
  },
  computed: {
    dialogTitle() {
      return this.row ? '编辑白名单表' : '新增白名单表'
    },
    stepDirection() {
      return this.pickingTable ? 'step-prev' : 'step-next'
    },
    visibleColumns() {
      const columns = this.safeOnly ? this.safeColumns : this.columns
      const keyword = this.columnKeyword.trim().toLowerCase()
      if (!keyword) return columns
      // 仅过滤视图。按标签搜索后改名时，保留正在编辑的输入框直到失焦。
      return columns.filter(col => col.column_name === this.editingColumn ||
        col.column_name.toLowerCase().includes(keyword) ||
        (col.label ?? col.suggested_label ?? '').toLowerCase().includes(keyword))
    },
    ready() {
      return !!this.table && !this.pickingTable && !this.inspecting && !this.inspectError && !this.saving && !this.stale
    },
    safeColumns() {
      return this.columns.filter(col => col.blocked === false)
    },
    softDeleteChanged() {
      return !!this.row?.soft_delete_column && this.row.soft_delete_column !== this.softDelete
    },
    removed() {
      return (this.row?.allowed_fields || []).filter(key => !this.safeColumns.some(col => col.column_name === key))
    },
    orderColumns() {
      // 只有已勾选的字段才会保存可选金额标记，不能让未选列的建议覆盖已有排序。
      return this.safeColumns.filter(col => !col.fixedAmount && !(col.amount && this.selected.includes(col.column_name)))
    },
    ownerColumns() {
      return this.orderColumns.filter(col => ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'].includes(col.data_type))
        .sort((a, b) => Number(b.suggested_owner) - Number(a.suggested_owner))
    },
    invalidOwner() {
      return this.owner !== null && !this.ownerColumns.some(col => col.column_name === this.owner)
    },
    invalidOrder() {
      return !this.orderColumns.some(col => col.column_name === this.order)
    }
  },
  created() {
    if (this.row) this.inspect(this.table)
    else this.load(this.tables)
  },
  beforeDestroy() {
    clearTimeout(this.tables.timer)
    clearTimeout(this.rights.timer)
  },
  methods: {
    leaveStep(el) {
      // 页头和保存按钮在过渡区之外，避免离场时误切表或保存上一屏的配置。
      this.switching = true
      el.inert = true
    },
    enterStep(el) {
      el.closest('.el-dialog__body').scrollTop = 0
    },
    revealPanel(el) {
      el.scrollIntoView({ block: 'nearest' })
    },
    close() {
      if (!this.saving) this.$emit('close')
    },
    schedule(state, event) {
      if (event.target.composing) return
      clearTimeout(state.timer)
      state.seq++
      state.loading = true
      state.timer = setTimeout(() => this.load(state), 300)
    },
    async load(state, page = 1) {
      if (this._isDestroyed) return
      clearTimeout(state.timer)
      const seq = ++state.seq
      state.error = ''
      state.loading = true
      try {
        const { data } = await state.request({ keyword: state.keyword, page, per_page: 10 })
        if (this._isDestroyed || seq !== state.seq) return
        const { items, total } = data.data
        const last = Math.max(1, Math.ceil(total / 10))
        if (page > last) return this.load(state, last)
        Object.assign(state, { items, total, page })
      } catch (err) {
        if (this._isDestroyed || seq !== state.seq) return
        if (err.response?.status === 403) return this.$emit('forbidden')
        state.error = errorText(err)
      } finally {
        if (seq === state.seq) state.loading = false
      }
    },
    chooseTable(table) {
      this.pickingTable = false
      if (table !== this.table || this.inspectError) this.inspect(table)
    },
    async inspect(table) {
      const seq = ++this.inspectSeq
      this.inspecting = true
      this.inspectError = this.error = ''
      this.columnKeyword = this.editingColumn = ''
      this.safeOnly = false
      this.table = table
      this.softDelete = null
      this.confirmScope = false
      this.pickingOrder = this.pickingPermissions = false
      try {
        const { data } = await inspectAiDataSourceColumns(table)
        // 换表时忽略迟到的列清单，字段、权限及本人条件不能跨表沿用。
        if (this._isDestroyed || seq !== this.inspectSeq) return
        const info = data.data
        const row = this.row
        this.columns = info.columns.map(col => fieldOption(col, row))
        this.softDelete = info.soft_delete_column
        this.code = row ? row.code : table.replace(/^erp_/i, '').toLowerCase()
        this.name = row ? row.name : (info.table_comment?.trim() || table).slice(0, 100)
        this.selected = (row?.allowed_fields || []).filter(key => !this.removed.includes(key))
        this.permissions = [...(row?.required_permissions || [])]
        this.owner = row?.owner_column ?? null
        this.order = row?.default_order_column || info.default_order_column
        if (!row && this.invalidOrder) this.order = this.orderColumns[0]?.column_name || ''
        this.enabled = row?.enabled ?? true
        if (!row) {
          clearTimeout(this.rights.timer)
          this.rights.seq++
          this.rights = picker(listAiDataSourcePermissions)
          this.togglePermissions()
        }
      } catch (err) {
        if (this._isDestroyed || seq !== this.inspectSeq) return
        if (err.response?.status === 403) return this.$emit('forbidden')
        this.inspectError = errorText(err)
      } finally {
        if (seq === this.inspectSeq) this.inspecting = false
      }
    },
    togglePermissions(event) {
      this.pickingPermissions = !this.pickingPermissions
      if (this.pickingPermissions && !this.rights.seq) this.load(this.rights)
      // 新建自动加载权限时保留顶部视野，手动展开才将面板带入视口。
      if (event && this.pickingPermissions) this.$nextTick(() => this.$refs.permissionSection?.scrollIntoView({ block: 'nearest' }))
    },
    selectSafe() {
      const keep = new Set(this.selected)
      for (const col of this.safeColumns) {
        if (keep.size >= 40) break
        keep.add(col.column_name)
      }
      this.selected = Array.from(keep)
    },
    validate() {
      if (this.softDeleteChanged && !this.confirmScope) return '请确认软删列变更。'
      if (!/^[a-z][a-z0-9_-]{0,63}$/.test(this.code)) return '编码须以小写字母开头，仅支持小写字母、数字、下划线和短横线。'
      if (!this.name) return '请填写数据源名称。'
      if (!this.selected.length || this.selected.length > 40) return '请选择 1 至 40 个安全字段。'
      if (!this.permissions.length || this.permissions.length > 20) return '请选择 1 至 20 项 ERP 权限。'
      // 已有本人条件失效时必须明确重选，不能自动放宽为按权限全表。
      if (this.invalidOwner) return '请重新选择本人过滤列。'
      if (this.invalidOrder) return '请选择安全的非金额排序列。'
      return ''
    },
    async save() {
      if (!this.ready) return
      this.error = this.validate()
      if (this.error) return
      const fields = this.safeColumns.filter(col => this.selected.includes(col.column_name))
      const payload = {
        name: this.name, allowed_fields: this.selected,
        field_labels: Object.fromEntries(fields.map(col => [col.column_name, col.label.trim() || col.column_name])),
        amount_fields: fields.filter(col => col.amount).map(col => col.column_name),
        required_permissions: this.permissions, owner_column: this.owner, default_order_column: this.order, enabled: this.enabled
      }
      if (this.row) {
        payload.business_version = this.row.business_version
        // 仅回传探查到的软删列做一致性校验，表结构再次变化时由服务端拒绝。
        if (this.softDelete) payload.soft_delete_column = this.softDelete
      } else Object.assign(payload, { code: this.code, table_name: this.table })
      this.saving = true
      try {
        if (this.row) await updateAiDataSource(this.row.id, payload)
        else await createAiDataSource(payload)
        if (!this._isDestroyed) this.$emit('saved')
      } catch (err) {
        if (this._isDestroyed) return
        const status = err.response?.status
        if (status === 403) return this.$emit('forbidden')
        this.error = errorText(err)
        // 新建重名允许原地修改；版本失效或写入结果未知时先核对列表，避免重发。
        if (!err.response || (this.row && [404, 409].includes(status))) {
          this.stale = true
          this.$emit('stale')
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
/* 搜索、翻页与两步切换共用固定的可视区，只有正文滚动。 */
.source-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  height: min(720px, 85vh, calc(100vh - 48px));
}

.source-dialog ::v-deep .el-dialog__body {
  overflow-x: hidden;
  scrollbar-gutter: stable;
  padding: 16px 20px;
}

.source-head {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 10px;
}

.steps,
.step,
.step > span,
.table-icon {
  display: flex;
  align-items: center;
  justify-content: center;
}

.steps {
  gap: 8px;
}

.step {
  gap: 7px;
  padding: 5px 12px 5px 6px;
  background: #f6f8f7;
  border: 1px solid transparent;
  border-radius: 20px;
  font-size: 12px;
  color: var(--text-sub);
  transition: var(--mcp-control);
}

.step:disabled {
  cursor: default;
  opacity: 1;
}

.step > span {
  flex: none;
  width: 21px;
  height: 21px;
  border-radius: 50%;
  color: #475569;
  font-weight: 700;
  background: #e4ebe7;
  transition: background-color .2s;
}

.step[aria-current],
.step.complete,
.step:enabled:hover {
  color: var(--green-text);
  background-color: var(--green-soft);
  border-color: #c5ead3;
  font-weight: 600;
}

.step[aria-current] > span,
.step.complete > span {
  background-color: var(--green);
  color: white;
}

.step:enabled:hover {
  box-shadow: 0 2px 8px rgba(0, 112, 60, .1);
  border-color: var(--green);
}

.step:enabled:active {
  transform: scale(.97);
}

.step-line,
.selection-meter {
  width: 68px;
  height: 3px;
  overflow: hidden;
  background: #e4ede7;
  border-radius: 4px;
}

.step-line::before,
.selection-meter > span {
  content: "";
  display: block;
  height: 100%;
  background: var(--green);
  transform-origin: left;
  transition: transform .26s var(--mcp-ease);
}

.step-line::before {
  transform: scaleX(0);
}

.complete + .step-line::before {
  transform: scaleX(1);
}

.source-form {
  border: 0;
  margin: 0;
  padding: 0;
}

.configuration,
.picker {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}

.configuration,
.table-picker {
  gap: 14px;
}

.section-head {
  justify-content: space-between;
}

.section-head strong,
.form-item label {
  font-size: 13px;
  color: #334155;
}

.section-card {
  padding: 14px;
  border-radius: 12px;
  border: 1px solid #dbe9e0;
  background: #fcfefc;
}

.section-head strong i {
  font-size: 16px;
  vertical-align: -2px;
  color: var(--green);
}

.search-box {
  flex: 1 1 180px;
  position: relative;
}

.search-box i {
  position: absolute;
  left: 10px;
  top: 50%;
  transform: translateY(-50%);
  color: var(--text-sub);
  pointer-events: none;
}

.search-box .input {
  width: 100%;
  padding-left: 30px;
}

.search-box:focus-within i {
  color: var(--green);
}

.option-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 9px;
}

.table-option {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  align-items: center;
  gap: 9px;
  min-height: 68px;
  padding: 9px 12px;
  border-radius: 10px;
}

.table-icon {
  width: 32px;
  height: 32px;
  color: var(--green);
  background: #ebf8f0;
  border-radius: 9px;
  font-size: 17px;
}

.table-option strong {
  font-family: Consolas, monospace;
  line-height: 1.4;
}

.table-option .table-copy,
.table-option .row-count {
  margin: 0;
}

.table-option .comment {
  font-size: 12px;
  line-height: 1.45;
}

.table-option .row-count {
  padding: 2px 8px;
  background-color: #f1f5f4;
  border-radius: 20px;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  transition: background-color .18s;
}

.table-arrow {
  font: 16px/1 sans-serif;
  opacity: 0;
  color: var(--green);
  transform: translateX(-4px);
  transition: opacity .18s, transform .18s var(--mcp-ease);
}

.table-option:enabled:hover,
.table-option:focus-visible {
  transform: translateY(-2px);
  border-color: var(--green);
  box-shadow: 0 5px 14px rgba(0, 110, 58, .12);
}

.table-option:enabled:active {
  transform: scale(.985);
  box-shadow: none;
}

.table-option:is(:hover, :focus-visible, .selected) .row-count {
  background-color: #e0f5e8;
  color: var(--green-text);
}

.table-option:is(:hover, :focus-visible) .table-arrow {
  opacity: 1;
  transform: translateX(0);
}

.selection-count {
  color: var(--green-text);
  font-size: 12px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.selection-meter {
  width: 76px;
}

.column-grid,
.order-options {
  max-height: min(36vh, 360px);
  overflow-y: auto;
  align-items: stretch;
}

.column-grid {
  padding: 5px;
  margin: -5px;
  scrollbar-width: thin;
  scrollbar-color: #c7dcd0 transparent;
}

.column {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px;
  padding: 7px 9px;
  border-radius: 8px;
  background: #fff;
  border: 1px solid var(--border);
  font-size: 12px;
}

.column.chosen,
.permission-chip {
  background-color: var(--green-soft);
  border-color: #a5dbbb;
}

.column.chosen {
  border-color: var(--green);
}

.column:not(.locked):focus-within,
.column:not(.locked):has(input:enabled):hover {
  border-color: #69ba8f;
  box-shadow: 0 3px 9px rgba(0, 104, 55, .1);
}

.column.chosen:not(.locked):is(:focus-within, :hover) {
  border-color: var(--green-hover);
}

.column.locked {
  grid-template-columns: auto minmax(0, 1fr) minmax(0, 1fr);
  min-height: 53px;
  background: repeating-linear-gradient(135deg, #f7f9fa 0 6px, #f1f4f6 6px 8px);
  color: var(--text-sub);
  cursor: not-allowed;
}

.column.locked i {
  padding: 5px;
  border-radius: 50%;
  font-size: 14px;
  background: #e6ecef;
}

.lock-reason {
  font-size: 11px;
  text-align: right;
}

.column .input {
  width: 100%;
  padding: 5px 7px;
  transition: var(--mcp-control);
}

.column:not(.chosen, :hover, :focus-within) .input {
  opacity: .72;
  background-color: #f8faf9;
}

.column .input:focus {
  border-color: var(--green);
  box-shadow: 0 0 0 3px rgba(0, 139, 75, .12);
}

.field-name,
.amount,
.permission-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  cursor: pointer;
}

.field-name input,
.amount input {
  flex: none;
  margin: 0;
}

.field-name em {
  display: block;
  color: var(--text-sub);
  font-size: 11px;
  font-style: normal;
}

.amount {
  white-space: nowrap;
}

.amount:has(input:disabled),
.field-name:has(input:disabled),
.check-item:has(input:disabled) {
  color: var(--text-sub);
  cursor: not-allowed;
}

.field-name input,
.amount input,
.check-item input,
.warn-box input {
  transition: transform .18s cubic-bezier(.34, 1.56, .64, 1);
}

.field-name:active input:enabled,
.amount:active input:enabled,
.check-item:active input:enabled,
.warn-box:active input:enabled {
  transform: scale(.84);
}

.check-item:not(.locked):has(input:enabled):active {
  transform: scale(.985);
}

.check-item strong {
  color: var(--text);
}

.permission-list:empty {
  display: none;
}

.permission-chip {
  max-width: 100%;
  border: 1px solid #a5dbbb;
  border-radius: 14px;
  color: var(--green-text);
  padding: 4px 10px;
  font-size: 12px;
}

.permission-chip i {
  flex: none;
}

.permission-chip.mcp-item-enter-active,
.permission-chip.mcp-item-move {
  transition: opacity .16s, transform .22s cubic-bezier(.34, 1.5, .64, 1);
}

.permission-chip.mcp-item-leave-active {
  transition: opacity .15s, transform .16s ease-in;
}

.permission-chip.mcp-item-enter,
.permission-chip.mcp-item-leave-to {
  opacity: 0;
  transform: scale(.88);
}

.panel-trigger {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.panel-trigger i {
  flex: none;
  transition: transform .18s var(--mcp-ease);
}

.panel-trigger[aria-expanded="true"] i {
  transform: rotate(180deg);
}

.order-trigger {
  white-space: normal;
}

.dialog-foot .error-text {
  flex: 1 1 200px;
  text-align: left;
}

.skeleton {
  position: relative;
  overflow: hidden;
  min-height: 56px;
  border: 1px solid #e3eee7;
  border-radius: 9px;
  background: #f8fcfa;
}

.skeleton::before {
  content: "";
  position: absolute;
  inset: 10px 14px;
  background:
    linear-gradient(#deede5, #deede5) left top 3px / 46% 10px no-repeat,
    linear-gradient(#e7f2ec, #e7f2ec) left bottom 3px / 68% 8px no-repeat;
}

.table-skeleton {
  min-height: 68px;
}

.table-skeleton::before {
  inset: 14px;
  background:
    linear-gradient(#e0efe6, #e0efe6) left center / 32px 32px no-repeat,
    linear-gradient(#d8ebe0, #d8ebe0) left 43px top 4px / 46% 11px no-repeat,
    linear-gradient(#e4f1e9, #e4f1e9) left 43px bottom 4px / 33% 8px no-repeat,
    linear-gradient(#e1f0e7, #e1f0e7) right center / 18% 16px no-repeat;
}

.form-skeleton::before {
  inset: 0;
  background:
    linear-gradient(#deede5, #deede5) left top / 25% 12px no-repeat,
    linear-gradient(#e7f2ec, #e7f2ec) left bottom / 100% 32px no-repeat;
}

.skeleton::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(105deg, transparent 15%, rgba(0, 139, 75, .05) 38%,
    rgba(255, 255, 255, .88) 52%, transparent 80%);
  animation: source-shimmer 1.4s ease-in-out infinite;
}

@keyframes source-shimmer {
  from { transform: translateX(-100%); }
  to { transform: translateX(100%); }
}

.step-next-enter-active,
.step-next-leave-active,
.step-prev-enter-active,
.step-prev-leave-active {
  transition: transform .2s var(--mcp-ease), opacity .2s var(--mcp-ease);
}

.step-next-enter,
.step-prev-leave-to {
  opacity: 0;
  transform: translateX(18px);
}

.step-prev-enter,
.step-next-leave-to {
  opacity: 0;
  transform: translateX(-18px);
}

.panel-slide-enter-active,
.panel-slide-leave-active {
  transition: transform .18s var(--mcp-ease), opacity .18s var(--mcp-ease);
}

.panel-slide-enter,
.panel-slide-leave-to {
  opacity: 0;
  transform: translateY(-7px);
}

.step-next-leave-active,
.step-prev-leave-active,
.panel-slide-leave-active {
  pointer-events: none;
}

@media (prefers-reduced-motion: reduce) {
  .skeleton::after {
    animation: none;
    display: none;
  }

  .step,
  .table-arrow,
  .step-next-enter-active,
  .step-prev-enter-active,
  .step-next-leave-active,
  .step-prev-leave-active,
  .panel-slide-enter-active,
  .panel-slide-leave-active,
  .source-form input[type="checkbox"] {
    transition: none;
    transform: none !important;
  }
}

@media (max-width: 780px) {
  .source-head,
  .option-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .steps {
    margin-right: -28px;
  }

  .step-line {
    flex: 0 1 48px;
  }

  .step {
    flex: none;
  }

  .section-card {
    padding: 10px;
  }

  .source-dialog ::v-deep .el-dialog__body {
    padding: 12px;
  }
}

@media (max-width: 460px) {
  .step {
    padding: 4px 6px;
    gap: 4px;
  }

  .steps {
    gap: 4px;
  }

  .table-option {
    grid-template-columns: auto minmax(0, 1fr) auto;
  }

  .table-arrow {
    display: none;
  }

  .column {
    grid-template-columns: minmax(0, 1fr) auto;
  }

  .field-name {
    grid-column: 1 / -1;
  }

  .search-box {
    flex-basis: 100%;
  }
}
</style>
