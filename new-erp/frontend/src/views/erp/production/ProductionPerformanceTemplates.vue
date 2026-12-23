<template>
  <section class="production-page perf-tpl-page">
    <!-- 顶部统一标头 (.page-head) -->
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-coin" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">工序提成模板</h1>
            <el-tag size="small" type="success" effect="plain" class="head-tag">
              共 {{ total }} 项
            </el-tag>
          </div>
          <div class="sub-row">
            统一配置标准工序销售提成比例与计酬规则，支持默认模板与按商品分类指定；BOM 节点上的指定比例优先，已生成的工单保持原计酬口径
          </div>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="listLoading || shareRuleLoading" @click="reloadAll">
          刷新
        </el-button>
        <el-button v-if="canEdit" size="small" type="success" icon="el-icon-plus" class="btn-theme-create" :disabled="saving" @click="createNew">
          新建模板
        </el-button>
      </div>
    </header>

    <!-- 全厂规则摘要，完整说明与示例收纳在浮层中 -->
    <section class="form-card share-rule-card" v-loading="shareRuleLoading">
      <div class="share-rule-summary">
        <div class="share-rule-title-wrap">
          <span class="card-title">提成分摊规则</span>
          <el-tag size="mini" type="success" effect="plain">全厂统一</el-tag>
        </div>
        <span v-if="shareRule" class="share-rule-summary-text">负责人 {{ shareRuleOwnerPct }}% · 其余协同人平分 {{ shareRuleRestPct }}% · 仅负责人 100%</span>
        <span v-else class="share-rule-empty-alert"><i class="el-icon-warning-outline" /> 未设置分摊规则，当前由全部有效参与人平分</span>
        <el-popover v-if="shareRule" placement="bottom-start" trigger="hover" width="420" popper-class="perf-tpl-rule-popover">
          <div>
            <div class="share-example-label">示例：张三负责，李四、王五协同</div>
            <div class="share-visual-bar" :title="`张三 ${shareRuleOwnerPct}% · 李四 ${shareRuleEachTwoPct}% · 王五 ${shareRuleEachTwoPct}%`">
              <span v-if="shareRuleOwnerNum > 0" class="seg-owner" :style="{ width: shareRuleOwnerNum + '%' }">张三 {{ shareRuleOwnerPct }}%</span>
              <span v-if="shareRuleEachTwoNum > 0" class="seg-c1" :style="{ width: shareRuleEachTwoNum + '%' }">李四 {{ shareRuleEachTwoPct }}%</span>
              <span v-if="shareRuleEachTwoNum > 0" class="seg-c2" :style="{ width: shareRuleEachTwoNum + '%' }">王五 {{ shareRuleEachTwoPct }}%</span>
            </div>
            <div class="share-example-label">张三 {{ shareRuleOwnerPct }}% · 李四 {{ shareRuleEachTwoPct }}% · 王五 {{ shareRuleEachTwoPct }}%</div>
            <p class="share-rule-tip">适用于生产工序和发货包装作业；集中开料按实际工时分摊。订单全部发货后，有权限的管理人员可在「提成与工时统计」里调整协同人比例并确认结算。</p>
            <div class="share-meta-info">最后修改：{{ shareRule.updated_by_name || '—' }} · {{ shareRuleUpdatedAt || '—' }}</div>
          </div>
          <el-button slot="reference" type="text" size="mini" class="share-rule-help" icon="el-icon-info">规则说明</el-button>
        </el-popover>
      </div>
      <el-button
        v-if="canEdit"
        size="small"
        :type="shareRule ? 'default' : 'success'"
        :class="shareRule ? 'btn-theme-plain' : 'btn-theme-create'"
        :icon="shareRule ? 'el-icon-edit' : 'el-icon-setting'"
        @click="openShareRuleDialog"
      >{{ shareRule ? '编辑规则' : '设置分摊规则' }}</el-button>
    </section>

    <div class="perf-tpl-layout">
      <!-- 左侧模板列表 -->
      <aside class="form-card perf-tpl-list" v-loading="listLoading">
        <div class="list-head">
          <div class="card-title">模板列表</div>
        </div>
        <el-input v-model="keyword" size="small" clearable prefix-icon="el-icon-search" placeholder="搜索模板名称" @change="search" />
        <div v-if="!templates.length" class="perf-tpl-empty">{{ canEdit ? '暂无提成模板，点击右上角「新建模板」' : '暂无提成模板' }}</div>
        <div class="tpl-cards-scroll">
          <div v-for="row in templates" :key="row.id" :class="['perf-tpl-card', { active: form && form.id === row.id }]" @click="select(row)">
            <div class="perf-tpl-card-title">
              <span class="tpl-name">{{ row.template_name }}</span>
              <span class="tpl-badges">
                <el-tag v-if="row.is_default" size="mini" type="warning" effect="dark">默认</el-tag>
                <el-tag size="mini" :type="row.status === 'enabled' ? 'success' : 'info'">{{ row.status === 'enabled' ? '启用' : '停用' }}</el-tag>
              </span>
            </div>
            <div class="perf-tpl-card-sub">{{ row.lines.length }} 道工序 · 比例合计 <b class="total-rate">{{ percent(row.total_rate) }}%</b></div>
            <div class="perf-tpl-card-ops">{{ row.lines.map(l => `${l.operation_name} ${percent(l.performance_rate)}%`).join('、') }}</div>
            <div v-if="row.category_count" class="perf-tpl-card-scope">适用分类 {{ row.category_count }} 个</div>
          </div>
        </div>
        <div v-if="total > 10" class="list-pagination">
          <el-pagination small background layout="prev, pager, next" :current-page="page" :page-size="10" :total="total" @current-change="changePage" />
        </div>
      </aside>

      <!-- 右侧模板配置器 -->
      <section class="form-card perf-tpl-editor" v-loading="saving || detailLoading">
        <div v-if="!form" class="perf-tpl-empty big">
          <i class="el-icon-document" />
          <p class="empty-title">{{ canEdit ? '请选择左侧模板查看与编辑，或新建提成模板' : '请选择左侧模板查看' }}</p>
          <p class="hint">按“订单折后金额 × 工序比例”计算工序总提成，再按分摊规则分配给作业人员。</p>
        </div>

        <template v-else>
          <div class="section-block">
            <div class="card-head">
              <div class="card-title">模板基础设置</div>
              <el-tag v-if="hasUnsavedChanges()" size="mini" type="warning" effect="plain" class="unsaved-tag">未保存</el-tag>
            </div>
            <div class="perf-tpl-form">
              <label>
                <span>模板名称</span>
                <el-input v-model="form.template_name" :disabled="!canEdit || detailLoading || saving" size="small" maxlength="120" placeholder="例如：内贸标准设备提成模板" />
              </label>
              <label>
                <span>启用状态</span>
                <el-switch v-model="form.enabled" :disabled="!canEdit || detailLoading || saving" active-color="#008b4b" active-text="启用" inactive-text="停用" />
              </label>
              <label class="wide">
                <span>模板说明</span>
                <el-input v-model="form.remark" :disabled="!canEdit || detailLoading || saving" size="small" maxlength="500" placeholder="说明适用的产品系列、工艺类型或销售业务范围（选填）" />
              </label>
            </div>
          </div>

          <div class="section-block">
            <div class="card-head">
              <div class="card-title">工序提成比例配置</div>
              <span class="sub-explain">计算公式：订单折后金额 × 工序提成比例，按提成分摊规则分配至参与人员</span>
            </div>
            <el-table :data="form.lines" border size="small" class="perf-tpl-table">
              <el-table-column label="工序名称" min-width="180">
                <template slot-scope="{ row }">
                  <el-select v-model="row.operation_id" :disabled="!canEdit || detailLoading || saving" filterable placeholder="选择工序" size="small" class="full">
                    <el-option v-for="op in operationOptions" :key="op.id" :label="op.operation_name" :value="op.id" :disabled="op.readonly || usedOperation(op.id, row)">
                      <span>{{ op.operation_name }}</span>
                      <span class="op-no">{{ op.operation_no }}</span>
                    </el-option>
                  </el-select>
                </template>
              </el-table-column>
              <el-table-column label="提成比例" width="160">
                <template slot-scope="{ row }">
                  <el-input v-model="row.percent" :disabled="!canEdit || detailLoading || saving" size="small" placeholder="如 1.5">
                    <template slot="append">%</template>
                  </el-input>
                </template>
              </el-table-column>
              <el-table-column label="每 1 万元订单金额参考" width="170" align="right">
                <template slot-scope="{ row }">
                  <span class="money">约 {{ sample(row.percent) }} 元</span>
                </template>
              </el-table-column>
              <el-table-column v-if="canEdit" label="操作" width="70" align="center">
                <template slot-scope="{ $index }">
                  <el-button type="text" class="danger-btn" icon="el-icon-delete" :disabled="detailLoading || saving" @click="form.lines.splice($index, 1)" />
                </template>
              </el-table-column>
            </el-table>
            <div class="perf-tpl-total">
              <el-button v-if="canEdit" size="small" type="success" plain class="btn-theme-plain" icon="el-icon-plus" :disabled="detailLoading || saving" @click="addLine">添加工序</el-button>
              <span class="total-summary">提成比例合计: <b>{{ totalPercent }}%</b>，每 1 万元订单提成额约 <b class="total-money">{{ sample(totalPercent) }}</b> 元</span>
            </div>
          </div>

          <div class="section-block scope-section" :class="{ 'is-readonly': !form.id }" :aria-disabled="!form.id">
            <div class="card-head">
              <div class="card-title">适用范围</div>
              <span class="sub-explain">兜底顺序：BOM 本行指定 → 商品分类（本级，再逐级上级）→ 默认模板 → 未配置；已生成的工单不受影响</span>
            </div>
            <div class="scope-row">
              <span class="scope-label">默认模板</span>
              <el-tag v-if="detail.is_default" size="small" type="success" effect="plain">是</el-tag>
              <el-tag v-else size="small" type="info" effect="plain">否</el-tag>
              <span class="empty-hint">所有没有命中分类模板、也没有在 BOM 里指定的工序，按默认模板计提成</span>
            </div>
            <div class="scope-row">
              <span class="scope-label">商品分类</span>
              <el-tag v-for="c in detail.categories" :key="c.id" size="small" type="success" effect="plain" :closable="canEdit && Boolean(form.id)" class="scope-tag" @close="unbindCategory(c)">
                {{ c.category_name }}
              </el-tag>
              <span v-if="!detail.categories.length" class="empty-hint">暂无绑定的商品分类</span>
              <el-button v-if="canEdit" size="mini" type="success" plain class="btn-theme-plain" icon="el-icon-plus" :disabled="!form.id || detailLoading || saving" @click="openCategoryPicker">选择商品分类</el-button>
            </div>
            <div class="scope-tip">{{ form.id ? '商品未填分类时按默认模板计提成。' : '保存模板后，即可在此绑定适用商品分类或设为全厂默认模板' }}</div>
          </div>

          <div v-if="canEdit" class="form-actions">
            <el-button v-if="form.id" type="danger" plain class="btn-danger-plain" @click="remove">删除模板</el-button>
            <el-button icon="el-icon-star-off" :disabled="!form.id || detail.is_default || detailLoading || saving" @click="makeDefault">{{ detail.is_default ? '已是默认模板' : '设为默认模板' }}</el-button>
            <el-button type="success" icon="el-icon-check" class="btn-theme-create" @click="save">保存模板</el-button>
          </div>
        </template>
      </section>
    </div>

    <!-- 选择商品分类弹窗 -->
    <el-dialog :visible.sync="categoryPicker.open" title="选择商品分类" width="560px" custom-class="perf-tpl-dialog" append-to-body :close-on-click-modal="false" :before-close="closeCategoryPicker">
      <p class="perf-tpl-tip">勾选使用本模板的商品分类；取消已勾选的分类将解除该分类与本模板的绑定。下级分类未单独指定时自动沿用上级的模板。</p>
      <div class="category-tree-box" v-loading="categoryPicker.loading">
        <el-tree
          v-if="categoryPicker.tree.length"
          ref="categoryTree"
          :data="categoryPicker.tree"
          show-checkbox
          check-strictly
          node-key="id"
          :props="{ label: 'category_name', children: 'children', disabled: categoryNodeDisabled }"
          :default-checked-keys="categoryPicker.checked"
          @check="checkCategories"
        />
        <div v-else-if="!categoryPicker.loading" class="perf-tpl-empty">暂无商品分类</div>
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="categoryPicker.saving" @click="closeCategoryPicker()">取消</el-button>
        <el-button size="small" type="success" :loading="categoryPicker.saving" :disabled="!canEdit || categoryPicker.loading || !categoryPicker.loaded" @click="confirmCategories">确认指定</el-button>
      </span>
    </el-dialog>

    <!-- 设置提成分摊规则弹窗（对应 R03/R04） -->
    <el-dialog
      :visible.sync="shareRuleDialog.open"
      title="设置提成分摊规则"
      width="560px"
      custom-class="perf-tpl-dialog share-rule-dialog"
      append-to-body
      :close-on-click-modal="false"
    >
      <div class="share-dlg-form">
        <div class="share-dlg-row">
          <div class="share-dlg-label is-req">负责人比例</div>
          <div class="share-dlg-ctrl">
            <div class="share-pct-input-wrap" :class="{ 'is-error': shareRuleValidationError }">
              <el-input
                v-model="shareRuleDialog.ownerPercent"
                size="small"
                placeholder="例如 60"
                :disabled="shareRuleDialog.saving"
                style="width: 140px"
              >
                <template slot="append">%</template>
              </el-input>
            </div>
            <div v-if="shareRuleValidationError" class="share-dlg-err">{{ shareRuleValidationError }}</div>
            <div v-else class="share-dlg-hint">接单或被派工的负责人拿这个比例</div>
          </div>
        </div>

        <div class="share-dlg-row">
          <div class="share-dlg-label">其余参与人</div>
          <div class="share-dlg-ctrl">
            <el-tag size="small" type="success" effect="plain">平分剩余部分</el-tag>
            <div class="share-dlg-hint">后续可扩展按设备或按工序覆盖规则</div>
          </div>
        </div>

        <div class="share-dlg-row is-top">
          <div class="share-dlg-label">效果预览</div>
          <div class="share-dlg-ctrl">
            <div class="share-preview-box">
              <div v-if="shareRuleValidationError" class="empty-hint">比例有误，暂无法预览</div>
              <template v-else>
                <div>只有负责人：张三 <b>100%</b></div>
                <div>1 位协同：张三 <b>{{ previewRuleOwner }}%</b>、李四 <b>{{ previewRuleRest }}%</b></div>
                <div>2 位协同：张三 <b>{{ previewRuleOwner }}%</b>、李四 <b>{{ previewRuleEachTwo }}%</b>、王五 <b>{{ previewRuleEachTwo }}%</b></div>
                <div class="share-visual-bar" :title="`张三 ${previewRuleOwner}% · 李四 ${previewRuleEachTwo}% · 王五 ${previewRuleEachTwo}%`">
                  <span v-if="Number(previewRuleOwner) > 0" class="seg-owner" :style="{ width: previewRuleOwner + '%' }">张三 {{ previewRuleOwner }}%</span>
                  <span v-if="Number(previewRuleRest) > 0" class="seg-c1" :style="{ width: (Number(previewRuleRest) / 2) + '%' }">李四 {{ previewRuleEachTwo }}%</span>
                  <span v-if="Number(previewRuleRest) > 0" class="seg-c2" :style="{ width: (Number(previewRuleRest) / 2) + '%' }">王五 {{ previewRuleEachTwo }}%</span>
                </div>
              </template>
            </div>
          </div>
        </div>

        <div class="share-dlg-row is-top">
          <div class="share-dlg-label">备注</div>
          <div class="share-dlg-ctrl">
            <el-input
              v-model="shareRuleDialog.remark"
              type="textarea"
              :rows="2"
              maxlength="500"
              placeholder="选填，说明规则生效背景"
              :disabled="shareRuleDialog.saving"
            />
          </div>
        </div>

        <el-alert
          type="info"
          :closable="false"
          show-icon
          title="修改后对还没确认结算的订单立即生效；已确认结算的订单保持结算时的比例。"
        />
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="shareRuleDialog.saving" @click="shareRuleDialog.open = false">取消</el-button>
        <el-button
          size="small"
          type="success"
          class="btn-theme-create"
          :loading="shareRuleDialog.saving"
          :disabled="Boolean(shareRuleValidationError)"
          @click="submitShareRule"
        >保存规则</el-button>
      </span>
    </el-dialog>
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { listPerformanceTemplates, getPerformanceTemplate, createPerformanceTemplate, updatePerformanceTemplate, deletePerformanceTemplate, syncPerformanceTemplateCategories, setDefaultPerformanceTemplate, listPerformanceTemplateOperations, getProductionShareRule, saveProductionShareRule } from '../../../api/erp/production'
import { listEntity } from '../../../api/erp/master'

function percentToRate (value) {
  const text = String(value ?? '').trim()
  if (!/^\d+(\.\d{1,4})?$/.test(text)) return null
  const [whole, decimals = ''] = text.split('.')
  const scaled = Number(whole) * 10000 + Number(decimals.padEnd(4, '0'))
  if (scaled > 1000000) return null
  return (scaled / 1000000).toFixed(6)
}
function rateToPercent (value) {
  if (value === null || value === undefined || value === '') return ''
  return String(Number((Number(value) * 100).toFixed(4)))
}

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.listLoading && !this.saving) this.load()
    if (!this.shareRuleLoading && !this.shareRuleDialog.open) this.loadShareRule()
  })],
  name: 'ProductionPerformanceTemplates',
  data: () => ({
    listLoading: false, saving: false, detailLoading: false, detailRequest: 0, templates: [], total: 0, page: 1, keyword: '', operations: [], form: null, detail: { is_default: false, categories: [] },
    savedSnapshot: '', confirmingDiscard: false,
    categoryPicker: { open: false, loading: false, saving: false, loaded: false, tree: [], checked: [], id: null, expected_version: 0, request: 0 },
    shareRuleLoading: false, shareRule: null,
    shareRuleDialog: { open: false, saving: false, ownerPercent: '60', remark: '' }
  }),
  computed: {
    canEdit () { return this.$can('production.performance.edit') || this.$can('production.performance.manage') },
    operationOptions () {
      const options = this.operations.map(op => ({ ...op, id: Number(op.id) }))
      for (const line of this.form?.lines || []) {
        if (!line.operation_id || options.some(op => op.id === Number(line.operation_id))) continue
        options.push({ id: Number(line.operation_id), operation_name: line.operation_name || line.operation_no || '历史工序（已停用或不可选）', operation_no: line.operation_no || '', readonly: true })
      }
      return options
    },
    totalPercent () { return rateToPercent(this.form ? this.form.lines.reduce((sum, row) => sum + Number(percentToRate(row.percent) || 0), 0).toFixed(6) : 0) || '0' },
    shareRuleOwnerNum () { return this.shareRule ? Math.round(Number(this.shareRule.owner_share_ratio || 0) * 10000) / 100 : 0 },
    shareRuleOwnerPct () { return String(Number(this.shareRuleOwnerNum.toFixed(2))) },
    shareRuleRestPct () { return String(Number((100 - this.shareRuleOwnerNum).toFixed(2))) },
    shareRuleEachTwoNum () { return Math.max(0, (100 - this.shareRuleOwnerNum) / 2) },
    shareRuleEachTwoPct () { return String(Number(this.shareRuleEachTwoNum.toFixed(2))) },
    shareRuleUpdatedAt () { return this.shareRule && this.shareRule.updated_at ? String(this.shareRule.updated_at).replace('T', ' ').slice(0, 16) : '' },
    shareRuleValidationError () {
      const text = String(this.shareRuleDialog.ownerPercent ?? '').trim()
      if (!text) return '请填写负责人比例'
      if (!/^\d+(\.\d{1,2})?$/.test(text)) return '请填写 0 到 100 之间的数字（最多 2 位小数）'
      const val = Number(text)
      if (!Number.isFinite(val) || val < 0 || val > 100) return '负责人比例必须在 0% 到 100% 之间'
      return ''
    },
    previewRuleOwner () { return this.shareRuleValidationError ? '0' : String(Number(Number(this.shareRuleDialog.ownerPercent).toFixed(2))) },
    previewRuleRest () { return this.shareRuleValidationError ? '0' : String(Number((100 - Number(this.shareRuleDialog.ownerPercent)).toFixed(2))) },
    previewRuleEachTwo () { return this.shareRuleValidationError ? '0' : String(Number(((100 - Number(this.shareRuleDialog.ownerPercent)) / 2).toFixed(2))) }
  },
  created () { this.load(); this.loadShareRule(); listPerformanceTemplateOperations().then(r => { this.operations = r.data.data || [] }).catch(() => {}) },
  methods: {
    reloadAll () { this.load(); this.loadShareRule() },
    async loadShareRule () {
      this.shareRuleLoading = true
      try {
        const r = await getProductionShareRule()
        this.shareRule = (r.data && r.data.data && r.data.data.rule) || null
      } catch (e) {
        this.$message.error(e.userMessage || '分摊规则加载失败')
      } finally {
        this.shareRuleLoading = false
      }
    },
    openShareRuleDialog () {
      if (!this.canEdit) return
      const pct = this.shareRule ? String(Number((Number(this.shareRule.owner_share_ratio) * 100).toFixed(2))) : '60'
      this.shareRuleDialog = { open: true, saving: false, ownerPercent: pct, remark: (this.shareRule && this.shareRule.remark) || '' }
    },
    async submitShareRule () {
      if (!this.canEdit || this.shareRuleDialog.saving || this.shareRuleValidationError) return
      const ratio = (Number(this.shareRuleDialog.ownerPercent) / 100).toFixed(8)
      this.shareRuleDialog.saving = true
      try {
        const r = await saveProductionShareRule({
          owner_share_ratio: ratio,
          expected_version: this.shareRule ? this.shareRule.business_version : 0,
          remark: this.shareRuleDialog.remark
        })
        this.shareRule = (r.data && r.data.data && r.data.data.rule) || null
        this.shareRuleDialog.open = false
        this.$message.success((r.data && r.data.message) || '分摊规则已保存')
      } catch (e) {
        this.$message.error(e.userMessage || '分摊规则保存失败')
      } finally {
        this.shareRuleDialog.saving = false
      }
    },
    percent: rateToPercent,
    sample (p) { const rate = percentToRate(p); return rate === null ? '-' : (Number(rate) * 10000).toFixed(2) },
    usedOperation (id, row) { return this.form.lines.some(line => line !== row && Number(line.operation_id) === Number(id)) },
    async load () {
      this.listLoading = true
      try { const r = await listPerformanceTemplates({ keyword: this.keyword, page: this.page, per_page: 10 }); this.templates = r.data.data || []; this.total = r.data.total || 0 } catch (e) { this.$message.error(e.userMessage || '提成模板加载失败') } finally { this.listLoading = false }
    },
    search () { this.page = 1; this.load() },
    changePage (p) { this.page = p; this.load() },
    toForm (t) { return { id: t.id, template_name: t.template_name, remark: t.remark || '', enabled: t.status === 'enabled', business_version: t.business_version, lines: t.lines.map(l => ({ operation_id: Number(l.operation_id), operation_name: l.operation_name, operation_no: l.operation_no, percent: rateToPercent(l.performance_rate) })) } },
    async select (row) {
      if (this.form && Number(this.form.id) === Number(row.id)) return
      if (this.saving || this.categoryPicker.saving || this.confirmingDiscard) return
      if (!(await this.confirmDiscardChanges('切换', '放弃并切换'))) return
      this.form = this.toForm(row)
      this.savedSnapshot = this.formSnapshot(this.form)
      this.detail = { is_default: row.is_default, categories: [] }
      this.loadDetail(row.id)
    },
    async loadDetail (id) {
      const sequence = ++this.detailRequest
      this.detailLoading = true
      try { const r = await getPerformanceTemplate(id); if (sequence === this.detailRequest && this.form?.id === id) { this.form = this.toForm(r.data.data); this.applyScope(r.data.data) } } catch (e) { if (sequence === this.detailRequest) this.$message.error(e.userMessage || '使用范围加载失败') }
      finally { if (sequence === this.detailRequest) this.detailLoading = false }
    },
    applyScope (data) {
      this.detail = { is_default: data.is_default, categories: data.categories || [] }
      this.form.business_version = data.business_version
      // 范围接口返回的是已保存模板，不能把当前尚未保存的输入当成新基线。
      this.savedSnapshot = this.formSnapshot(this.toForm(data))
      const index = this.templates.findIndex(row => Number(row.id) === Number(data.id))
      if (index >= 0) this.$set(this.templates, index, data)
    },
    hasUnsavedChanges () {
      if (!this.form) return false
      if (!this.form.id) {
        return Boolean(this.form.template_name || this.form.remark || !this.form.enabled || this.form.lines.some(line => line.operation_id || String(line.percent ?? '').trim()))
      }
      return this.formSnapshot(this.form) !== this.savedSnapshot
    },
    formSnapshot (form) {
      return JSON.stringify({
        id: Number(form.id) || null,
        template_name: String(form.template_name || '').trim(),
        remark: String(form.remark || ''),
        enabled: Boolean(form.enabled),
        lines: form.lines.filter(line => line.operation_id || String(line.percent ?? '').trim()).map(line => ({
          operation_id: Number(line.operation_id) || null,
          rate: percentToRate(line.percent) ?? String(line.percent ?? '').trim()
        }))
      })
    },
    async confirmDiscardChanges (action, confirmButtonText) {
      if (!this.hasUnsavedChanges()) return true
      this.confirmingDiscard = true
      try {
        await this.$confirm(`当前模板有未保存的修改，${action}后将丢失这些修改，是否继续？`, '放弃未保存修改', {
          type: 'warning', confirmButtonText, cancelButtonText: '继续编辑'
        })
        return true
      } catch (e) {
        return false
      } finally {
        this.confirmingDiscard = false
      }
    },
    async makeDefault () {
      if (!this.canEdit || this.saving || this.detailLoading || this.categoryPicker.saving || !this.form?.id) return
      if (this.hasUnsavedChanges()) return this.$message.warning('模板有未保存的修改，请先保存再设为默认')
      const saved = this.savedSnapshot ? JSON.parse(this.savedSnapshot) : null
      if (!saved || Number(saved.id) !== Number(this.form.id) || !saved.enabled) return this.$message.warning('模板已停用，请先启用并保存')
      try { await this.$confirm('设为默认后，未命中商品分类模板、也未在 BOM 里指定的工序都将按本模板计提成（已生成工单不受影响）。确认？', '设为默认模板', { type: 'warning' }) } catch (e) { return }
      this.saving = true
      try { const r = await setDefaultPerformanceTemplate(this.form.id); this.$message.success(r.data.message || '已设为默认模板'); this.applyScope(r.data.data); this.load() } catch (e) { this.$message.error(e.userMessage || '设置失败') } finally { this.saving = false }
    },
    async unbindCategory (category) {
      if (!this.canEdit || this.saving || this.detailLoading || this.categoryPicker.saving || !this.form?.id) return
      if (this.hasUnsavedChanges()) return this.$message.warning('模板有未保存的修改，请先保存再指定')
      try { await this.$confirm(`取消后分类“${category.category_name}”及其下级将改按上级分类或默认模板计提成。确认？`, '取消指定分类', { type: 'warning' }) } catch (e) { return }
      this.saving = true
      try {
        const r = await syncPerformanceTemplateCategories(this.form.id, { category_ids: this.detail.categories.filter(c => Number(c.id) !== Number(category.id)).map(c => Number(c.id)), expected_version: this.form.business_version })
        this.$message.success(r.data.message || '已取消指定'); this.applyScope(r.data.data); this.load()
      } catch (e) { this.$message.error(e.userMessage || '取消失败') } finally { this.saving = false }
    },
    async createNew () {
      if (!this.canEdit || this.saving || this.categoryPicker.saving || this.confirmingDiscard) return
      if (!(await this.confirmDiscardChanges('新建', '放弃并新建'))) return
      this.detailRequest++
      this.detailLoading = false
      this.detail = { is_default: false, categories: [] }
      this.form = { id: null, template_name: '', remark: '', enabled: true, business_version: 0, lines: [{ operation_id: null, percent: '' }] }
      this.savedSnapshot = this.formSnapshot(this.form)
    },
    addLine () { if (this.canEdit && !this.saving && !this.detailLoading) this.form.lines.push({ operation_id: null, percent: '' }) },
    payload () {
      const f = this.form
      if (!f.template_name.trim()) throw new Error('请填写模板名称')
      const lines = f.lines.filter(l => l.operation_id || String(l.percent).trim())
      if (!lines.length) throw new Error('请至少设置一道工序的提成比例')
      return { template_name: f.template_name.trim(), remark: f.remark, status: f.enabled ? 'enabled' : 'disabled', expected_version: f.business_version || undefined,
        lines: lines.map(l => { if (!l.operation_id) throw new Error('有比例未选择对应工序'); const rate = percentToRate(l.percent); if (rate === null) throw new Error('比例请填写 0 到 100 之间的数字，最多 4 位小数'); return { operation_id: l.operation_id, performance_rate: rate } }) }
    },
    async save () {
      if (!this.canEdit || this.saving || this.detailLoading || this.categoryPicker.saving) return
      let data; try { data = this.payload() } catch (e) { return this.$message.warning(e.message) }
      this.saving = true
      try {
        const r = this.form.id ? await updatePerformanceTemplate(this.form.id, data) : await createPerformanceTemplate(data)
        this.$message.success(r.data.message || '提成模板已保存')
        this.form = this.toForm(r.data.data)
        this.applyScope(r.data.data)
        this.load()
      } catch (e) { this.$message.error(e.userMessage || '保存失败') } finally { this.saving = false }
    },
    async remove () {
      if (!this.canEdit || this.saving || this.detailLoading || this.categoryPicker.saving || !this.form?.id) return
      try { await this.$confirm('正在作为默认模板或已绑定商品分类的模板不可删除。确认删除该模板？', '删除提成模板', { type: 'warning' }) } catch (e) { return }
      this.saving = true
      try { await deletePerformanceTemplate(this.form.id); this.$message.success('模板已删除'); this.form = null; if (this.templates.length === 1 && this.page > 1) this.page--; this.load() } catch (e) { this.$message.error(e.userMessage || '删除失败') } finally { this.saving = false }
    },
    async openCategoryPicker () {
      if (!this.canEdit || this.saving || this.detailLoading || this.categoryPicker.saving || !this.form?.id) return
      if (this.hasUnsavedChanges()) return this.$message.warning('模板有未保存的修改，请先保存再指定')
      if (!this.form.enabled) return this.$message.warning('模板已停用，请先启用并保存')
      const sequence = ++this.categoryPicker.request
      const id = this.form.id
      Object.assign(this.categoryPicker, { open: true, loading: true, loaded: false, tree: [], checked: [], id })
      try {
        const [categories, template] = await Promise.all([listEntity('categories', { category_type: 'product', status: 'enabled', tree: 1 }), getPerformanceTemplate(id)])
        if (sequence !== this.categoryPicker.request || !this.categoryPicker.open || this.form?.id !== id) return
        const data = template.data.data
        this.form = this.toForm(data)
        this.applyScope(data)
        this.categoryPicker.checked = (data.categories || []).map(c => Number(c.id))
        this.categoryPicker.expected_version = data.business_version
        this.categoryPicker.tree = categories.data.data || []
        this.categoryPicker.loaded = true
      } catch (e) { if (sequence === this.categoryPicker.request) this.$message.error(e.userMessage || '商品分类加载失败') }
      finally { if (sequence === this.categoryPicker.request) this.categoryPicker.loading = false }
    },
    closeCategoryPicker (done) {
      if (this.categoryPicker.saving) return
      this.categoryPicker.request++
      this.categoryPicker.open = false
      if (typeof done === 'function') done()
    },
    categoryNodeDisabled (node) { return !this.canEdit || this.categoryPicker.saving || node.status !== 'enabled' },
    checkCategories (node, state) { this.categoryPicker.checked = state.checkedKeys.map(Number) },
    async confirmCategories () {
      if (!this.canEdit || this.categoryPicker.saving || this.categoryPicker.loading || !this.categoryPicker.loaded || this.form?.id !== this.categoryPicker.id) return
      const checked = (this.$refs.categoryTree ? this.$refs.categoryTree.getCheckedKeys() : this.categoryPicker.checked).map(Number)
      const bound = this.detail.categories.map(c => Number(c.id))
      if (checked.length === bound.length && checked.every(id => bound.includes(id))) { this.closeCategoryPicker(); return }
      this.categoryPicker.checked = checked
      this.categoryPicker.saving = true
      try {
        const r = await syncPerformanceTemplateCategories(this.categoryPicker.id, { category_ids: checked, expected_version: this.categoryPicker.expected_version })
        this.$message.success('适用范围已更新')
        this.applyScope(r.data.data)
        this.categoryPicker.open = false
        this.load()
      } catch (e) { this.$message.error(e.userMessage || '指定失败') } finally { this.categoryPicker.saving = false }
    }
  }
}
</script>

<style scoped src="./production-master.css"></style>
<style scoped>
.perf-tpl-page {
  padding: 16px 20px 30px;
  background: #f8fafc;
  min-height: calc(100vh - 52px);
  box-sizing: border-box;
}

/* 顶部标头 (.page-head) */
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
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  gap: 12px;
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
  gap: 10px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}
.head-tag {
  border-radius: 4px;
  font-weight: 500;
}
.sub-row {
  font-size: 13px;
  color: #64748b;
}
.head-actions {
  min-width: 0;
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  gap: 10px;
}
.btn-refresh {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}
.btn-refresh:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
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

/* 布局 */
.perf-tpl-layout {
  display: grid;
  grid-template-columns: 340px minmax(0, 1fr);
  gap: 14px;
  align-items: start;
}
.perf-tpl-layout > * {
  min-width: 0;
  box-sizing: border-box;
}

/* 左侧列表 */
.perf-tpl-list {
  padding: 16px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.list-head {
  padding-bottom: 10px;
  border-bottom: 1px solid #e2e8f0;
}
.tpl-cards-scroll {
  display: flex;
  flex-direction: column;
  gap: 10px;
  max-height: calc(100vh - 210px);
  overflow-y: auto;
}
.perf-tpl-card {
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 12px;
  cursor: pointer;
  background: #ffffff;
  transition: all 0.2s;
}
.perf-tpl-card:hover {
  border-color: #bbf7d0;
  background: #fcfdfd;
}
.perf-tpl-card.active {
  border-color: #008b4b;
  background: #f0fdf4;
  box-shadow: 0 0 0 1px #008b4b;
}
.perf-tpl-card-title {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.tpl-name {
  font-weight: 700;
  color: #0f172a;
  font-size: 14px;
}
.tpl-badges {
  display: flex;
  align-items: center;
  gap: 4px;
}
.perf-tpl-card-sub {
  font-size: 12px;
  color: #64748b;
  margin-top: 6px;
}
.total-rate {
  color: #008b4b;
}
.perf-tpl-card-ops {
  font-size: 12px;
  color: #475569;
  margin-top: 6px;
  line-height: 1.5;
  word-break: break-all;
}
.perf-tpl-card-scope {
  font-size: 11px;
  color: #008b4b;
  margin-top: 6px;
  font-weight: 600;
}
.list-pagination {
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}

/* 空状态 */
.perf-tpl-empty {
  color: #94a3b8;
  font-size: 13px;
  text-align: center;
  padding: 20px 0;
}
.perf-tpl-empty.big {
  padding: 90px 20px;
  text-align: center;
}
.perf-tpl-empty.big i {
  font-size: 48px;
  color: #cbd5e1;
  margin-bottom: 12px;
}
.empty-title {
  font-size: 15px;
  font-weight: 600;
  color: #334155;
  margin: 0 0 8px;
}
.perf-tpl-empty .hint {
  font-size: 13px;
  color: #64748b;
  max-width: 480px;
  text-wrap: pretty;
  margin: 0 auto;
  line-height: 1.5;
}

/* 右侧编辑器 */
.perf-tpl-editor {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  padding: 20px 24px;
  min-height: 480px;
}
.section-block {
  margin-bottom: 24px;
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: 12px;
  margin-bottom: 16px;
  border-bottom: 1px solid #e2e8f0;
  flex-wrap: wrap;
  gap: 8px;
}
.card-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
}
.card-title::before {
  content: "";
  display: inline-block;
  width: 3px;
  height: 14px;
  background: #008b4b;
  border-radius: 2px;
}
.sub-explain {
  font-size: 12px;
  color: #64748b;
}

.perf-tpl-form {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  gap: 14px 24px;
  align-items: center;
}
.perf-tpl-form label > span {
  display: block;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
  margin-bottom: 6px;
}
.perf-tpl-form .wide {
  grid-column: 1 / -1;
}

.perf-tpl-table {
  border-radius: 6px;
  overflow: hidden;
}
.perf-tpl-table ::v-deep th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
}
.perf-tpl-table .full {
  width: 100%;
}
.op-no {
  float: right;
  color: #94a3b8;
  font-size: 12px;
  font-family: ui-monospace, monospace;
}
.money {
  color: #008b4b;
  font-family: ui-monospace, monospace;
  font-weight: 600;
}
.danger-btn {
  color: #dc2626;
  padding: 0;
}
.danger-btn:hover {
  color: #b91c1c;
}

.perf-tpl-total {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-top: 14px;
  color: #475569;
  font-size: 13px;
  flex-wrap: wrap;
  gap: 10px;
}
.total-summary b {
  color: #0f172a;
}
.total-money {
  color: #008b4b !important;
}
.btn-theme-plain {
  border-color: #008b4b !important;
  color: #008b4b !important;
  background: #ffffff !important;
}
.btn-theme-plain:hover {
  background: #f0fdf4 !important;
}

.scope-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}
.scope-label {
  width: 64px;
  flex-shrink: 0;
  font-size: 13px;
  font-weight: 600;
  color: #475569;
}
.scope-tag {
  font-size: 12px;
}
.scope-tip {
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 12px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
}
.scope-section.is-readonly .scope-row {
  color: #94a3b8;
  opacity: 0.7;
}
.scope-section.is-readonly .scope-tip {
  background: #f8fafc;
  border-color: #e2e8f0;
  color: #64748b;
}
.scope-section .btn-theme-plain.is-disabled {
  border-color: #e2e8f0 !important;
  color: #94a3b8 !important;
  background: #f8fafc !important;
}
.unsaved-tag {
  background: #fffbeb;
  border-color: #fde68a;
  color: #b45309;
}
.empty-hint {
  font-size: 12px;
  color: #94a3b8;
}
.form-actions {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 10px;
  margin-top: 24px;
  padding-top: 18px;
  border-top: 1px solid #f1f5f9;
}
.btn-danger-plain {
  border-color: #fecaca !important;
  color: #dc2626 !important;
  background: #fff !important;
}
.btn-danger-plain:hover {
  background: #fef2f2 !important;
  border-color: #dc2626 !important;
}

/* 紧凑摘要条 */
.share-rule-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 12px;
  min-height: 50px;
  min-width: 0;
  box-sizing: border-box;
  background: #ffffff;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
  padding: 8px 14px;
  margin-bottom: 14px;
}
.share-rule-summary {
  display: flex;
  align-items: center;
  gap: 8px 12px;
  flex-wrap: wrap;
  min-width: 0;
  flex: 1;
}
.share-rule-title-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}
.share-rule-card > .el-button {
  flex-shrink: 0;
  margin-left: auto;
}
.share-rule-summary-text {
  font-size: 12px;
  color: #475569;
  line-height: 1.6;
}
.share-rule-help {
  color: #008b4b;
  padding: 4px 0;
}
.share-rule-help:hover,
.share-rule-help:focus {
  color: #00763f;
}
.share-rule-empty-alert {
  padding: 3px 8px;
  border-radius: 4px;
  background: #fffbeb;
  color: #92400e;
  font-size: 12px;
}
@media (min-width: 1181px) and (max-width: 1366px) {
  .perf-tpl-layout {
    grid-template-columns: 280px minmax(0, 1fr);
  }
}
@media (max-width: 1180px) {
  .perf-tpl-layout {
    grid-template-columns: minmax(0, 1fr);
  }
  .perf-tpl-form {
    grid-template-columns: minmax(0, 1fr);
  }
  .perf-tpl-editor {
    padding: 16px;
  }
  .form-actions {
    flex-wrap: wrap;
  }
}
</style>

<style>
.perf-tpl-dialog .category-tree-box {
  max-height: 50vh;
  overflow-y: auto;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px;
}


/* 弹窗 */
.perf-tpl-dialog .perf-tpl-tip {
  margin: 0 0 12px;
  color: #64748b;
  font-size: 13px;
  line-height: 1.5;
}


.perf-tpl-rule-popover .share-example-label,
.share-rule-dialog .share-example-label {
  font-size: 12px;
  color: #64748b;
  margin-bottom: 6px;
}
.perf-tpl-rule-popover .share-visual-bar,
.share-rule-dialog .share-visual-bar {
  display: flex;
  height: 24px;
  border-radius: 6px;
  overflow: hidden;
  font-size: 11px;
  font-weight: 600;
  line-height: 24px;
  text-align: center;
  margin: 8px 0;
}
.perf-tpl-rule-popover .share-visual-bar > span,
.share-rule-dialog .share-visual-bar > span {
  box-sizing: border-box;
  flex-shrink: 0;
  min-width: 0;
}
.perf-tpl-rule-popover .share-visual-bar .seg-owner,
.share-rule-dialog .share-visual-bar .seg-owner {
  background: #008b4b;
  color: #ffffff;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.perf-tpl-rule-popover .share-visual-bar .seg-c1,
.share-rule-dialog .share-visual-bar .seg-c1 {
  background: #34d399;
  color: #064e3b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.perf-tpl-rule-popover .share-visual-bar .seg-c2,
.share-rule-dialog .share-visual-bar .seg-c2 {
  background: #a7f3d0;
  color: #065f46;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.perf-tpl-rule-popover .share-meta-info,
.share-rule-dialog .share-meta-info {
  font-size: 12px;
  color: #64748b;
  text-align: right;
  line-height: 1.6;
}
.perf-tpl-rule-popover .share-rule-tip,
.share-rule-dialog .share-rule-tip {
  margin-top: 10px;
  font-size: 12px;
  color: #64748b;
}

.share-rule-dialog .share-dlg-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.share-rule-dialog .share-dlg-row {
  display: grid;
  grid-template-columns: 90px minmax(0, 1fr);
  gap: 12px;
  align-items: center;
}
.share-rule-dialog .share-dlg-row.is-top {
  align-items: start;
}
.share-rule-dialog .share-dlg-label {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  text-align: right;
}
.share-rule-dialog .share-dlg-label.is-req::before {
  content: '* ';
  color: #ef4444;
}
.share-rule-dialog .share-dlg-hint {
  margin-top: 4px;
  font-size: 12px;
  color: #64748b;
}
.share-rule-dialog .share-dlg-err {
  margin-top: 4px;
  font-size: 12px;
  color: #dc2626;
}
.share-rule-dialog .share-pct-input-wrap.is-error .el-input__inner {
  border-color: #ef4444;
}
.share-rule-dialog .share-preview-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 12px;
  font-size: 12px;
  color: #334155;
  line-height: 1.8;
}


.perf-tpl-dialog {
  position: absolute;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 48px);
  max-height: calc(100vh - 48px);
  margin: 0 !important;
}
.perf-tpl-dialog .el-dialog__header,
.perf-tpl-dialog .el-dialog__footer {
  flex-shrink: 0;
}
.perf-tpl-dialog .el-dialog__body {
  min-height: 0;
  overflow: auto;
}
.perf-tpl-dialog .el-button--success,
.perf-tpl-dialog .el-checkbox__input.is-checked .el-checkbox__inner,
.perf-tpl-dialog .el-checkbox__input.is-indeterminate .el-checkbox__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.perf-tpl-dialog .el-checkbox__inner:hover,
.perf-tpl-dialog .el-checkbox__input.is-focus .el-checkbox__inner {
  border-color: #008b4b;
}
</style>

