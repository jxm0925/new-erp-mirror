<template>
  <settings-panel class="payment-base" :class="{ embedded }" :embedded="embedded" title="付款基础配置" group="财务与付款"
    :description="embedded ? '保存后生效' : '设置新申请的付款主体、费用大类和钉钉匹配规则，历史单据保留原文。'"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving" :conflict="conflict" :error="failure"
    @reload="reload" @save="save">
    <template v-if="values">
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">付款主体</h3>
          <el-button v-if="canManage" icon="el-icon-plus" size="small" :disabled="busy" @click="openEntity()">新增主体</el-button>
        </div>
        <p class="settings-hint">默认主体用于新申请。排序数字越小，保存后越靠前。</p>
        <settings-table :data="entities" size="small">
          <el-table-column label="主体全称" min-width="172">
            <template slot-scope="{ row }">
              <strong>{{ row.name }}</strong>
              <span v-if="row.is_default" class="settings-pill default-badge">默认</span>
            </template>
          </el-table-column>
          <el-table-column v-for="field in termFields" :key="field.key" :label="field.label" min-width="106">
            <template slot-scope="{ row }">
              <div v-if="row[field.key].length" class="terms-preview">
                <span v-for="(term, index) in row[field.key]" :key="index" class="settings-pill">{{ term }}</span>
              </div>
              <span v-else class="settings-hint">—</span>
            </template>
          </el-table-column>
          <el-table-column prop="sort_order" label="排序" width="68" align="right" />
          <el-table-column label="启用" width="64" align="center">
            <template slot-scope="{ row }">
              <el-switch v-model="row.enabled" :disabled="!canManage || busy || row.is_default" active-color="#008b4b"
                :aria-label="'启用' + row.name" :title="row.is_default ? '先更换默认主体，再停用此主体' : ''" />
            </template>
          </el-table-column>
          <el-table-column v-if="canManage" label="操作" width="176" align="right">
            <template slot-scope="{ row, $index }">
              <div class="settings-actions payment-actions">
                <el-button size="small" type="text" :disabled="busy" @click="openEntity($index)">编辑</el-button>
                <el-button size="small" type="text" :disabled="busy || row.is_default || !row.enabled" @click="setDefault($index)">设为默认</el-button>
                <el-button size="small" type="text" class="row-op-danger" :disabled="busy || row.is_default"
                  :title="row.is_default ? '先更换默认主体，再移除此主体' : ''" @click="entities.splice($index, 1)">移除</el-button>
              </div>
            </template>
          </el-table-column>
        </settings-table>
      </section>
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">费用大类</h3>
          <el-button v-if="canManage" size="small" icon="el-icon-plus" :disabled="busy" @click="openCategory()">新增大类</el-button>
        </div>
        <ol class="category-list">
          <li v-for="(item, index) in categories" :key="index">
            <span class="category-order">{{ index + 1 }}</span>
            <span class="category-name">{{ item }}</span>
            <div v-if="canManage" class="settings-actions">
              <el-button size="small" type="text" icon="el-icon-top" :disabled="busy || !index" title="上移" aria-label="上移"
                @click="move(index, -1)" />
              <el-button size="small" type="text" icon="el-icon-bottom" :disabled="busy || index === categories.length - 1"
                title="下移" aria-label="下移" @click="move(index, 1)" />
              <el-button size="small" type="text" :disabled="busy" @click="openCategory(index)">编辑</el-button>
              <el-button size="small" type="text" class="row-op-danger" :disabled="busy || categories.length === 1"
                @click="categories.splice(index, 1)">移除</el-button>
            </div>
          </li>
        </ol>
      </section>
      <section class="settings-card">
        <div class="settings-toolbar">
          <h3 class="settings-section">钉钉主体匹配</h3>
          <el-button v-if="canManage" size="small" icon="el-icon-plus" :disabled="busy" @click="openMatch()">新增补充规则</el-button>
        </div>
        <settings-table class="matches" :data="rules.supplemental_matches" size="small" empty-text="暂无补充规则">
          <el-table-column label="补充关键词" min-width="140">
            <template slot-scope="{ row }">
              <div class="terms-preview">
                <span v-for="(term, index) in row.keywords" :key="index" class="settings-pill">{{ term }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="匹配结果" prop="entity" min-width="160" />
          <el-table-column v-if="canManage" label="操作" width="112" align="right">
            <template slot-scope="{ $index }">
              <div class="settings-actions payment-actions">
                <el-button type="text" size="small" :disabled="busy" @click="openMatch($index)">编辑</el-button>
                <el-button type="text" size="small" class="row-op-danger" :disabled="busy"
                  @click="rules.supplemental_matches.splice($index, 1)">移除</el-button>
              </div>
            </template>
          </el-table-column>
        </settings-table>
        <p class="settings-hint">未匹配主体时，付款方式含公司识别词且不含排除词才沿用原文，否则使用回退主体。</p>
        <div class="match-grid">
          <div class="match-field">
            公司识别词
            <payment-terms v-model="rules.company_keywords" label="公司识别词" :disabled="!canManage || busy" />
          </div>
          <div class="match-field">
            排除词
            <payment-terms v-model="rules.exclude_keywords" label="排除词" :disabled="!canManage || busy" />
          </div>
          <div class="match-field">
            回退主体
            <el-select v-model="rules.fallback_entity" clearable filterable size="small" :disabled="!canManage || busy"
              placeholder="沿用钉钉同步的默认主体">
              <el-option v-for="name in enabledNames" :key="name" :label="name" :value="name" />
            </el-select>
            <span v-if="invalidFallback" class="fallback-error">原回退主体已变更，请重新选择或清空。</span>
          </div>
        </div>
      </section>
    </template>

    <el-dialog :visible.sync="editorOpen" :title="editorTitle" width="560px" append-to-body
      custom-class="settings-dialog erp-dialog-auto-height" :close-on-click-modal="false" :lock-scroll="!embedded" destroy-on-close>
      <el-form v-if="draft" label-position="top" size="small" :disabled="!canManage || busy" @submit.native.prevent="confirmEdit">
        <template v-if="kind === 'entity'">
          <el-form-item label="主体全称" required>
            <el-input v-model.trim="draft.name" maxlength="160" placeholder="请输入付款主体全称" />
          </el-form-item>
          <el-form-item label="排序" required>
            <el-input-number v-model="draft.sort_order" :precision="0" :min="0" :max="2147483647"
              controls-position="right" aria-label="主体排序" />
          </el-form-item>
          <el-form-item label="主体别名">
            <payment-terms v-model="draft.aliases" label="主体别名" :disabled="!canManage || busy" />
          </el-form-item>
          <el-form-item label="钉钉付款方式关键词">
            <payment-terms v-model="draft.dingtalk_keywords" label="钉钉付款方式关键词" :disabled="!canManage || busy" />
          </el-form-item>
        </template>
        <el-form-item v-else-if="kind === 'category'" label="费用大类名称" required>
          <el-input v-model.trim="draft.name" maxlength="80" placeholder="请输入费用大类名称" />
        </el-form-item>
        <template v-else>
          <el-form-item label="补充关键词" required>
            <payment-terms v-model="draft.keywords" label="补充关键词" :disabled="!canManage || busy" />
          </el-form-item>
          <el-form-item label="匹配结果" required>
            <el-input v-model.trim="draft.entity" maxlength="160" placeholder="写入同步单的主体名称" />
          </el-form-item>
        </template>
        <span v-if="kind !== 'category'" class="term-tip">输入后按回车添加，多个词可用逗号分隔。</span>
      </el-form>
      <div slot="footer">
        <el-button size="small" @click="editorOpen = false">取消</el-button>
        <el-button size="small" type="primary" :disabled="!canManage || busy" @click="confirmEdit">确定</el-button>
      </div>
    </el-dialog>
  </settings-panel>
</template>

<script>
import { getPaymentBaseSettings, savePaymentBaseSettings } from '@/api/erp/paymentRequests'
import SettingsPanel from '../../system/SettingsPanel.vue'
import SettingsTable from '../../system/SettingsTable.vue'
import PaymentTerms from './PaymentTerms.vue'

export default {
  name: 'PaymentBaseSettings',
  components: { PaymentTerms, SettingsPanel, SettingsTable },
  props: { embedded: Boolean },
  data: () => ({
    values: null, versions: {}, snapshot: '', canManage: false,
    loading: false, saving: false, conflict: false, failure: '',
    editorOpen: false, kind: '', editIndex: -1, draft: null,
    termFields: [
      { key: 'aliases', label: '主体别名' },
      { key: 'dingtalk_keywords', label: '钉钉关键词' }
    ]
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() { return !!this.values && JSON.stringify(this.values) !== this.snapshot },
    entities() { return this.values.payment_entities },
    categories() { return this.values.payment_expense_categories },
    rules() { return this.values.payment_entity_match_rules },
    enabledNames() { return [...new Set(this.entities.filter(item => item.enabled && item.name).map(item => item.name))] },
    invalidFallback() { return !!this.rules.fallback_entity && !this.enabledNames.includes(this.rules.fallback_entity) },
    editorTitle() {
      const title = { entity: '付款主体', category: '费用大类', match: '补充规则' }[this.kind]
      return title ? (this.editIndex < 0 ? '新增' : '编辑') + title : ''
    }
  },
  created() { this.reload() },
  deactivated() { this.editorOpen = false },
  methods: {
    apply(data) {
      this.values = data.values
      this.versions = data.versions
      this.canManage = !!data.can_manage
      this.snapshot = JSON.stringify(data.values)
      this.failure = ''
      this.conflict = false
      this.editorOpen = false
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try {
          await this.$confirm('重新读取会放弃尚未保存的付款配置。', '重新读取', { type: 'warning' })
        } catch { return }
      }
      this.loading = true
      try {
        const { data } = await getPaymentBaseSettings()
        this.apply(data.data)
      } catch (error) {
        this.failure = error.userMessage || '付款配置读取失败，请重新读取'
        if (error.response?.status === 403) this.canManage = false
      } finally {
        this.loading = false
      }
    },
    openEntity(index = -1) {
      const order = Math.max(0, ...this.entities.map(item => item.sort_order || 0))
      this.openEditor('entity', index, this.entities[index] || {
        name: '', aliases: [], dingtalk_keywords: [], is_default: false,
        enabled: true, sort_order: Math.min(2147483647, order + 10)
      })
    },
    openCategory(index = -1) {
      this.openEditor('category', index, { name: this.categories[index] || '' })
    },
    openMatch(index = -1) {
      this.openEditor('match', index, this.rules.supplemental_matches[index] || { keywords: [], entity: '' })
    },
    openEditor(kind, index, item) {
      if (this.busy || !this.canManage) return
      this.kind = kind
      this.editIndex = index
      // 分离别名、关键词等数组，取消弹窗不会改变外层 dirty 或钉钉同步预览。
      this.draft = JSON.parse(JSON.stringify(item))
      this.editorOpen = true
    },
    confirmEdit() {
      if (this.busy || !this.canManage || !this.editorOpen) return
      const { kind, draft, editIndex } = this
      let rows, item
      if (kind === 'entity') {
        if (!draft.name || !Number.isInteger(draft.sort_order)) return this.$message.warning('请填写付款主体名称和排序')
        if (this.entities.some((row, i) => i !== editIndex && row.name.toLowerCase() === draft.name.toLowerCase())) {
          return this.$message.warning('付款主体名称不能重复')
        }
        rows = this.entities
        item = draft
      } else if (kind === 'category') {
        if (!draft.name || this.categories.some((name, i) => i !== editIndex && name.toLowerCase() === draft.name.toLowerCase())) {
          return this.$message.warning('费用大类名称不能为空或重复')
        }
        rows = this.categories
        item = draft.name
      } else {
        if (!draft.keywords.length || !draft.entity) return this.$message.warning('请填写补充关键词和匹配结果')
        rows = this.rules.supplemental_matches
        item = draft
      }
      if (editIndex < 0) rows.push(item)
      else rows.splice(editIndex, 1, item)
      this.editorOpen = false
    },
    setDefault(index) {
      if (this.busy || !this.canManage || !this.entities[index]?.enabled) return
      this.entities.forEach((item, i) => { item.is_default = index === i })
    },
    move(index, delta) {
      if (this.busy || !this.canManage || index + delta < 0 || index + delta >= this.categories.length) return
      this.categories.splice(index + delta, 0, ...this.categories.splice(index, 1))
    },
    async save() {
      if (this.busy || !this.canManage || this.conflict || this.editorOpen) return
      if (!this.dirty) return this.$message.info('付款配置未修改')
      if (this.entities.some(item => !item.name || !Number.isInteger(item.sort_order))) {
        return this.$message.warning('请填写付款主体名称和排序')
      }
      if (new Set(this.entities.map(item => item.name)).size !== this.entities.length) return this.$message.warning('付款主体名称不能重复')
      if (this.categories.some(name => !name) || new Set(this.categories).size !== this.categories.length) {
        return this.$message.warning('费用大类名称不能为空或重复')
      }
      if (this.rules.supplemental_matches.some(item => !item.keywords.length || !item.entity)) {
        return this.$message.warning('请补齐每条补充规则的关键词和匹配结果')
      }
      if (this.invalidFallback) return this.$message.warning('请重新选择或清空回退主体')
      this.saving = true
      this.$emit('saving', true)
      try {
        // 主体与回退规则互相引用，整组提交同一份读取版本，冲突时保留当前草稿供核对。
        const { data } = await savePaymentBaseSettings({ values: this.values, versions: this.versions })
        this.apply(data.data)
        this.$message.success('付款配置已保存')
        this.$emit('saved')
      } catch (error) {
        this.conflict = error.response?.status === 409
        this.failure = this.conflict ? '付款配置已由他人修改，请核对草稿后重新读取。' : error.userMessage || '保存结果未确认，请重新读取'
        if (error.response?.status === 403) this.canManage = false
        this.$message.error(this.failure)
      } finally {
        this.saving = false
        this.$emit('saving', false)
      }
    }
  }
}
</script>

<style>
/* 同步弹窗首次按短预览锁高，切到内嵌配置时给原有滚动区留出主体表的空间。 */
.pr-dialog.pr-ding:has(.payment-base.embedded:not([style*="display: none"])) {
  height: min(84vh, 760px, calc(100vh - 48px));
}
</style>

<style scoped>
.payment-base.embedded {
  gap: 10px;
}
.payment-base.embedded .settings-card {
  padding: 14px;
}
.payment-base .settings-card {
  container: payment-card / inline-size;
}
.settings-card > .settings-hint {
  margin: 6px 0 12px;
}
.payment-actions {
  justify-content: flex-end;
}
.default-badge {
  margin-left: 6px;
  vertical-align: middle;
}
.terms-preview {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}
.terms-preview .settings-pill {
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
}
.category-list {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px 12px;
  list-style: none;
  margin: 12px 0 0;
  padding: 0;
}
.category-list li {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  padding: 6px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.category-order {
  color: #64748b;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
  text-align: center;
  min-width: 20px;
  background: #f1f5f9;
  border-radius: 5px;
}
.category-name {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  color: #1e293b;
  font-weight: 500;
}
.category-list .settings-actions {
  flex: none;
}
.matches {
  margin: 12px 0;
}
.match-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}
.match-field {
  display: flex;
  flex-direction: column;
  gap: 7px;
  min-width: 0;
  padding: 12px;
  background: #f8fafc;
  border-radius: 8px;
  color: #475569;
}
.fallback-error {
  color: #b45309;
  font-size: 12px;
}
.term-tip {
  color: #64748b;
  font-size: 12px;
}
@container payment-card (max-width: 680px) {
  .payment-base .settings-card .category-list,
  .payment-base .settings-card .match-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@container settings-table (max-width: 671px) {
  .payment-base .settings-table-wrap .payment-actions {
    justify-content: flex-start;
  }
}
@media (max-width: 780px) {
  .category-list, .match-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
