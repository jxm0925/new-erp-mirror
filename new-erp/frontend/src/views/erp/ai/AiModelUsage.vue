<template>
  <section class="model-usage" aria-label="员工用量与特批">
    <div class="metrics">
      <article v-for="card in cards" :key="card.key" class="metric" :title="exact(kpi[card.key])">
        <span>{{ card.label }}</span>
        <i :class="card.icon" aria-hidden="true"></i>
        <strong>{{ compact(kpi[card.key]) }}</strong>
      </article>
    </div>

    <div class="usage-list">
      <div class="toolbar mcp-controls">
        <div class="search-box">
          <i class="el-icon-search" aria-hidden="true"></i>
          <input v-model="query.keyword" type="search" autocomplete="off" maxlength="255"
            placeholder="搜索姓名、账号" aria-label="搜索姓名、账号" @input="scheduleSearch" @keyup.enter="load(1)">
          <button v-if="query.keyword" aria-label="清空搜索" @click="query.keyword = ''; load(1)">×</button>
        </div>
        <button v-if="canFindByDepartment" class="btn" @click="openPicker">
          <i class="el-icon-office-building" aria-hidden="true"></i>按部门找员工
        </button>
        <el-select v-model="query.role" clearable filterable size="small" class="role-select" popper-class="ai-usage-role-options"
          placeholder="全部角色" aria-label="按角色筛选" @change="load(1)">
          <el-option v-for="role in roles" :key="role.code" :value="role.code" :label="role.name" />
        </el-select>
        <div class="segmented" role="group" aria-label="按用量状态筛选">
          <button v-for="(label, key) in filters" :key="key" :class="{ active: query.filter === key }"
            :aria-pressed="query.filter === key" @click="query.filter = key; load(1)">{{ label }}</button>
        </div>
        <button class="btn refresh" :disabled="loading" @click="reload">
          <i :class="loading ? 'el-icon-loading' : 'el-icon-refresh'" aria-hidden="true"></i>刷新
        </button>
      </div>

      <div v-if="error" class="empty error-text" role="alert">
        {{ error }} <button class="link-btn" @click="reload">重新加载</button>
      </div>
      <div v-else-if="!rows.length" class="empty" role="status">
        {{ loading ? '正在获取用量…' : '暂无符合条件的员工' }}
        <button v-if="!loading && (query.keyword || query.role || query.filter)" class="link-btn" @click="reset">清空筛选</button>
      </div>
      <template v-else>
        <table :aria-busy="loading">
          <thead><tr>
            <th>员工与角色</th><th>可用模型</th><th>调用与 Token</th>
            <th>生效总上限</th><th>业务密钥自助申请</th><th>操作</th>
          </tr></thead>
          <tbody>
            <tr v-for="row in rows" :key="row.user_legacy_id">
              <td class="person">
                <div class="identity">
                  <span class="avatar" aria-hidden="true">{{ row.user_name.slice(0, 1) }}</span>
                  <div>
                    <strong>{{ row.user_name }}</strong>
                    <span class="sub-text">{{ row.username }} · #{{ row.user_legacy_id }}</span>
                  </div>
                </div>
                <span v-if="row.department_name" class="sub-text">{{ row.department_name }}</span>
                <div class="chips">
                  <span v-for="role in row.roles" :key="role.code">{{ role.name }}</span>
                  <span v-if="!row.roles.length">全公司默认</span>
                </div>
              </td>
              <td data-label="可用模型">
                <strong>{{ row.allow_all_models ? '全部 ' : row.effective_model_count + ' / ' }}{{ row.total_model_count }} 个</strong>
                <div v-if="row.has_override"><span class="badge green">已特批</span></div>
              </td>
              <td class="usage" data-label="调用与 Token">
                <div v-for="period in row.periods" :key="period.label" :title="period.details">
                  <span>{{ period.label }}</span> <b>{{ compact(period.calls) }}</b> 次 · <b>{{ compact(period.tokens) }}</b> Token
                </div>
                <div v-if="row.top.length" class="chips" aria-label="本月 Token 用量前三的模型">
                  <span v-for="model in row.top" :key="model.key" :title="model.details">{{ model.name }} · {{ compact(model.tokens) }}</span>
                </div>
              </td>
              <td data-label="生效总上限">
                <template v-if="row.limited">
                  <div v-for="period in row.periods" :key="period.label" :title="period.limitDetails">
                    {{ period.label }} {{ period.limits }}
                  </div>
                </template>
                <span v-else>不限</span>
                <div v-if="row.exhausted"><span class="badge red">已达上限</span></div>
                <div v-else-if="row.near_limit">
                  <span class="badge amber">{{ row.nearTotal ? '临近上限' : '单模型预警' }}</span>
                </div>
              </td>
              <td data-label="业务密钥自助申请">
                <span class="badge" :class="row.self_service_enabled ? 'green' : 'slate'">
                  {{ row.self_service_enabled ? '已开放' : '未开放' }}
                </span>
                <span v-if="row.active_count != null" class="sub-text">{{ row.active_count }} 把有效密钥</span>
              </td>
              <td class="action">
                <el-tooltip :disabled="row.can_override" content="部门负责人无权调整超级管理员的模型与额度" placement="top">
                  <span :tabindex="row.can_override ? null : 0">
                    <button class="link-btn" :disabled="loading || !row.can_override" @click="edit(row)">
                      <i class="el-icon-edit" aria-hidden="true"></i> 调整模型与额度
                    </button>
                  </span>
                </el-tooltip>
              </td>
            </tr>
          </tbody>
        </table>
        <ai-mcp-pager class="list-pager" :total="total" :page="page" :size="size" sizeable :disabled="loading"
          @change="load" @size="size = $event; load(1)" />
      </template>
    </div>

    <ai-model-override-dialog v-if="overrideVisible" :visible.sync="overrideVisible" :user="currentUser"
      :scope="scope" :models="models" :business-version="businessVersion" @updated="reload" />

    <el-dialog v-if="picker && canFindByDepartment" class="mcp-dialog" append-to-body top="0"
      title="按部门找员工" width="min(600px, 94vw)" :visible="true" :close-on-click-modal="false" @close="picker = null">
      <div class="toolbar mcp-controls">
        <div class="search-box">
          <i class="el-icon-search" aria-hidden="true"></i>
          <input v-model="picker.keyword" type="search" placeholder="输入部门名称、姓名或账号" autocomplete="off" maxlength="255"
            aria-label="输入部门名称、姓名或账号" @keyup.enter="searchEmployees(1)">
        </div>
        <button class="btn btn-primary" @click="searchEmployees(1)">搜索</button>
      </div>
      <div v-if="picker.error" class="error-text" role="alert">{{ picker.error }}</div>
      <div v-else-if="picker.loading || !picker.items.length" class="empty" role="status">
        {{ picker.loading ? '正在查找员工…' : (picker.seq ? '暂无符合条件的员工' : '按部门名称搜索，选择员工后将按账号查询用量。') }}
      </div>
      <div v-else>
        <button v-for="item in picker.items" :key="item.user_legacy_id" class="candidate" @click="choose(item)">
          <span><strong>{{ item.user_name }}</strong> · {{ item.username }}</span>
          <span>{{ item.department_names.join('、') || '未分配部门' }}</span>
          <i class="el-icon-arrow-right" aria-hidden="true"></i>
        </button>
      </div>
      <ai-mcp-pager v-if="picker.total" slot="footer" :page="picker.page" :total="picker.total" :disabled="picker.loading"
        @change="searchEmployees" />
    </el-dialog>
  </section>
</template>

<script>
import { listAiModelUsageUsers, listAiStorageUsers, listMyAiTokens } from '../../../api/erp/ai'
import { employeeId, errorText } from './aiMcpUtils'
import AiMcpPager from './AiMcpPager.vue'
import AiModelOverrideDialog from './AiModelOverrideDialog.vue'

const emptyQuery = () => ({ keyword: '', role: '', filter: '' })
const exact = value => value == null ? '—' : Number(value).toLocaleString('zh-CN')

function compact(value) {
  if (value == null) return '—'
  const unit = [[1e9, 'B'], [1e6, 'M'], [1e3, 'K']].find(([scale]) => value >= scale)
  return unit ? Number((value / unit[0]).toFixed(1)) + unit[1] : String(value)
}

function periodView(label, calls, tokens, callLimit, tokenLimit) {
  const limits = []
  if (callLimit != null) limits.push(exact(callLimit) + ' 次')
  if (tokenLimit != null) limits.push(compact(tokenLimit) + ' Token')
  const ratio = Math.max(callLimit ? calls / callLimit : 0, tokenLimit ? tokens / tokenLimit : 0)
  return {
    label, calls, tokens, ratio, limited: !!limits.length,
    details: label + ' ' + exact(calls) + ' 次 · ' + exact(tokens) + ' Token',
    limits: limits.join(' · ') || '不限',
    limitDetails: (callLimit == null ? '次数不限' : exact(callLimit) + ' 次') + ' · ' +
      (tokenLimit == null ? 'Token 不限' : exact(tokenLimit) + ' Token')
  }
}

export default {
  name: 'AiModelUsage',
  components: { AiMcpPager, AiModelOverrideDialog },
  props: {
    modelUsageScope: String,
    storageScope: String,
    storageUsers: { type: Array, default: () => [] }
  },
  data() {
    return {
      cards: [
        { key: 'total_users', label: '管辖员工', icon: 'el-icon-user' },
        { key: 'active_users', label: '本月活跃', icon: 'el-icon-data-line' },
        { key: 'month_calls', label: '本月总调用', icon: 'el-icon-connection' },
        { key: 'month_tokens', label: '本月总 Token', icon: 'el-icon-coin' },
        { key: 'override_users', label: '已配特批', icon: 'el-icon-setting' }
      ],
      filters: { '': '全部', has_override: '已配特批', near_limit: '临近上限', active_month: '本月活跃' },
      query: emptyQuery(), loading: false, error: '', seq: 0,
      kpi: {}, items: [], roles: [], models: [], page: 1, total: 0, size: 10, businessVersion: 0,
      overrideVisible: false, currentUser: null, picker: null, chosen: null, ownTokens: null
    }
  },
  computed: {
    scope() {
      return this.kpi.scope || this.modelUsageScope
    },
    canFindByDepartment() {
      return !!this.scope && this.scope === this.storageScope
    },
    rows() {
      // 用量接口只按姓名或账号搜索。部门名仅按同一管理范围、同一员工 ID 关联，不按两份列表的页码推断。
      const departments = new Map()
      if (this.canFindByDepartment) {
        for (const item of [...this.storageUsers, this.chosen].filter(Boolean)) {
          departments.set(item.user_legacy_id, item.department_names.join('、') || '未分配部门')
        }
      }
      return this.items.map(row => {
        const periods = [
          periodView('今日', row.today_calls, row.today_tokens, row.daily_calls_limit, row.daily_tokens_limit),
          periodView('本月', row.month_calls, row.month_tokens, row.monthly_calls_limit, row.monthly_tokens_limit)
        ]
        const top = Object.entries(row.by_model_month).map(([key, value]) => ({
          key, name: key.split('::')[1] || key, tokens: value.tokens,
          details: key + ' · 本月 ' + exact(value.calls) + ' 次 · ' + exact(value.tokens) + ' Token'
        }))
        return {
          ...row, department_name: departments.get(row.user_legacy_id), periods, top,
          active_count: row.active_count ?? (this.ownTokens?.uid === row.user_legacy_id ? this.ownTokens.count : null),
          limited: periods.some(period => period.limited),
          // near_limit 也包含分模型告警，只有可核对的总上限已用尽时才显示红色总量告警。
          exhausted: periods.some(period => period.ratio >= 1),
          nearTotal: periods.some(period => period.ratio >= 0.8)
        }
      })
    }
  },
  created() {
    this.load(1)
  },
  beforeDestroy() {
    clearTimeout(this._searchTimer)
    this.seq++
    this.picker = null
  },
  methods: {
    exact,
    compact,
    scheduleSearch(event) {
      if (event.target.composing) return
      clearTimeout(this._searchTimer)
      this.seq++
      this.loading = true
      this._searchTimer = setTimeout(() => this.load(1), 300)
    },
    reset() {
      this.query = emptyQuery()
      this.size = 10
      this.load(1)
    },
    reload() {
      this.load(this.page)
    },
    async load(page) {
      clearTimeout(this._searchTimer)
      const seq = ++this.seq
      this.loading = true
      this.error = ''
      try {
        const { data: { data } } = await listAiModelUsageUsers({ ...this.query, page, per_page: this.size })
        if (seq !== this.seq) return
        const last = Math.max(1, Math.ceil(data.total / this.size))
        if (page > last) return this.load(last)
        this.page = data.page
        this.total = data.total
        this.roles = data.roles
        this.models = data.catalog_models
        this.kpi = data.kpi
        this.items = data.items
        this.businessVersion = data.business_version
        this.loadOwnCount(seq)
      } catch (err) {
        if (seq !== this.seq) return
        this.kpi = {}
        this.items = []
        this.error = errorText(err)
        if (err.response?.status === 403) this.$emit('forbidden')
      } finally {
        if (seq === this.seq) this.loading = false
      }
    },
    async loadOwnCount(seq) {
      // 管理端密钥列表会隐藏他人的个人记忆密钥。用量行缺少把数时，只有本人能取到完整计数。
      this.ownTokens = null
      const uid = employeeId()
      if (!uid || !this.$can('ai.workspace.use') || !this.items.some(item => item.user_legacy_id === uid && item.active_count == null)) return
      try {
        const { data } = await listMyAiTokens({ page: 1, per_page: 10 })
        if (seq === this.seq && uid === employeeId()) this.ownTokens = { uid, count: data.data.active_count }
      } catch {
        // 本人工作台不可用时仍保留用量页的自助开关，不把未知把数显示为零。
      }
    },
    async edit(row) {
      if (!row.can_override || this.loading) return
      this.currentUser = row
      this.overrideVisible = true
      // 只按需补查打开的员工，避免按每行重复聚合部门的全量附件用量。
      if (row.department_name || !this.canFindByDepartment || !row.username) return
      try {
        const { data: { data } } = await listAiStorageUsers({ keyword: row.username, page: 1, per_page: 10 })
        if (this._isDestroyed || !this.overrideVisible || this.currentUser !== row || data.kpi.scope !== this.scope) return
        const item = data.items.find(item => item.user_legacy_id === row.user_legacy_id)
        if (item) {
          this.chosen = { user_legacy_id: item.user_legacy_id, department_names: item.department_names }
          this.currentUser.department_name = item.department_names.join('、') || '未分配部门'
        }
      } catch {
        // 空间读取异常不影响已获授权的特批操作。
      }
    },
    openPicker() {
      this.picker = { keyword: this.query.keyword, page: 1, total: 0, items: [], seq: 0, error: '', loading: false }
      if (this.query.keyword.trim()) this.searchEmployees(1)
    },
    async searchEmployees(page) {
      const picker = this.picker
      if (!picker || !this.canFindByDepartment) return
      const seq = ++picker.seq
      picker.error = ''
      picker.loading = true
      try {
        const { data: { data } } = await listAiStorageUsers({ page, per_page: 10, keyword: picker.keyword })
        if (picker !== this.picker || seq !== picker.seq) return
        if (data.kpi.scope !== this.scope) {
          picker.error = '管理范围已更新，请刷新页面。'
          picker.total = 0
          return
        }
        const last = Math.max(1, Math.ceil(data.total / data.per_page))
        if (page > last) return this.searchEmployees(last)
        picker.page = data.page
        picker.total = data.total
        picker.items = data.items
      } catch (err) {
        if (picker !== this.picker || seq !== picker.seq) return
        picker.error = errorText(err)
        picker.total = 0
      } finally {
        if (seq === picker.seq) picker.loading = false
      }
    },
    choose(item) {
      this.chosen = { user_legacy_id: item.user_legacy_id, department_names: item.department_names }
      this.picker = null
      this.query = { ...emptyQuery(), keyword: item.username || item.user_name }
      this.load(1)
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.model-usage, .mcp-dialog {
  --green-hover: #00733d;
  --green-soft: #f3faf6;
  font-variant-numeric: tabular-nums;
}

.model-usage {
  container-type: inline-size;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  font-size: 13px;
}

.metrics, .metric {
  display: grid;
  gap: 10px;
}

.metrics {
  grid-template-columns: repeat(5, minmax(0, 1fr));
}

.metric, .usage-list {
  background: #fff;
  border: 1px solid #e5ece8;
  border-radius: 12px;
  box-shadow: 0 2px 6px rgba(15, 23, 42, .025);
}

.metric {
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 4px;
  padding: 12px 16px;
  color: #475569;
}

.metric strong {
  grid-column: 1 / -1;
  font: 700 24px/30px Consolas, monospace;
  color: #0f172a;
}

.metric:first-child strong {
  color: var(--green-hover);
}

.metric i {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: #e8f5ee;
  color: var(--green);
  font-size: 16px;
}

.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.usage-list .toolbar {
  padding: 15px 16px;
}

.search-box {
  flex: 1 1 182px;
  max-width: 100%;
}

.toolbar .btn {
  height: 34px;
  border-color: #dce4e0;
  border-radius: 8px;
}

.refresh {
  margin-left: auto;
}

.toolbar .segmented {
  flex-wrap: wrap;
  height: auto;
}

.toolbar .segmented button.active {
  color: #00733d;
}

.role-select {
  width: 156px;
  max-width: 100%;
}

.role-select ::v-deep .el-input__inner {
  height: 34px;
  border-radius: 8px;
  border-color: #dce4e0;
}

.role-select ::v-deep .el-input__inner:focus,
.role-select ::v-deep .is-focus .el-input__inner {
  border-color: #008b4b;
}

table {
  table-layout: fixed;
  width: 100%;
  border-collapse: collapse;
  text-align: left;
  font-size: 12px;
  color: #475569;
}

th, td {
  padding: 14px 10px;
  border-bottom: 1px solid #edf2ef;
  vertical-align: middle;
}

th {
  background: #f8fafc;
  padding-block: 10px;
}

th:first-child, td:first-child {
  padding-left: 16px;
}

th:first-child { width: 21%; }
th:nth-child(2) { width: 11%; }
th:nth-child(3) { width: 25%; }
th:nth-child(5) { width: 119px; }
th:last-child { width: 141px; }

tbody tr:hover, .candidate:hover {
  background: #f3faf6;
}

td strong, .usage b {
  color: #1e293b;
}

.person strong {
  font-size: 14px;
}

.identity {
  flex-wrap: nowrap;
}

.usage > div:not(.chips) > span {
  color: #64748b;
  margin-right: 3px;
}

.chips {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 5px;
}

.chips span {
  background: #f1f5f9;
  border-radius: 5px;
  padding: 1px 6px;
  font-size: 11px;
}

.usage .chips span {
  color: #416258;
  background: #eef6f2;
}

td div > .badge {
  margin-top: 4px;
}

.action .link-btn {
  white-space: nowrap;
  font-weight: 600;
}

.action .link-btn:disabled {
  color: #64748b;
  pointer-events: none;
}

.list-pager {
  padding: 12px 16px;
}

.empty {
  padding: 30px 14px;
  text-align: center;
}

.candidate {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
  align-items: center;
  gap: 10px;
  text-align: left;
  color: #475569;
  background: #fff;
  border: 0;
  border-bottom: 1px solid #edf2ef;
  width: 100%;
  padding: 12px 8px;
}

.candidate i {
  color: #008b4b;
}

@container (max-width: 930px) {
  .metric {
    padding: 10px;
    font-size: 12px;
  }
  .metric i {
    width: 22px;
    height: 22px;
    font-size: 14px;
  }
  table, tbody, td {
    display: block;
  }
  thead {
    display: none;
  }
  tr {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    align-items: center;
    gap: 12px;
    padding: 14px 16px;
    border-block: 1px solid #e5ece8;
  }
  tr + tr {
    border-top: 6px solid #f8fafc;
  }
  td, td:first-child {
    padding: 0;
    border: 0;
  }
  td[data-label]::before {
    content: attr(data-label);
    display: block;
    color: #64748b;
    font-size: 11px;
    margin-bottom: 2px;
  }
  .person {
    grid-column: span 2;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }
  .action {
    grid-column: 3;
    grid-row: 1;
    text-align: right;
  }
  .usage {
    grid-area: 3 / 1 / auto / -1;
    border-top: 1px solid #edf2ef;
    padding-top: 8px;
  }
  .usage::before {
    display: none !important;
  }
  .usage > div:not(.chips) {
    display: inline-block;
    margin-right: 16px;
  }
}

@container (max-width: 650px) {
  .metrics {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .toolbar .search-box {
    flex-basis: 100%;
  }
  tr {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .action {
    grid-column: 2;
    grid-row: 4;
  }
}

@container (max-width: 400px) {
  .metrics {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .person, .usage, .action {
    grid-column: 1 / -1;
    grid-row: auto;
  }
}
</style>

<style>
.ai-usage-role-options .el-select-dropdown__item.selected {
  color: #008b4b;
}
.ai-usage-role-options .el-select-dropdown__item.hover,
.ai-usage-role-options .el-select-dropdown__item:hover {
  color: #00733d;
  background: #f3faf6;
}
</style>
