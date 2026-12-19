<template>
  <el-dialog v-if="visible" class="mcp-dialog memory-dialog" :class="{ managing: mode === 'list' }"
    append-to-body top="0" width="780px" :visible="visible" :title="heading" :close-on-click-modal="false"
    :before-close="closeView" :show-close="!writing" :close-on-press-escape="!writing">
    <div slot="title" class="inline memory-title">
      <i class="el-icon-notebook-2" aria-hidden="true"></i><strong>{{ heading }}</strong>
      <button v-if="mode === 'list'" class="link-btn connect-mcp" :disabled="writing" @click="$emit('connect-mcp')">
        <i class="el-icon-connection" aria-hidden="true"></i> 同步到本地客户端（MCP）
      </button>
    </div>

    <section class="summary">
      <div><i class="el-icon-lock" aria-hidden="true"></i> 仅本人可见，用于记住长期不变的表达风格、客户偏好和纠错规则（绝不记实时价格/库存，不注入 L3 成本分析）</div>
      <div class="meters">
        <div class="inline">
          <span>已启用 <b>{{ summary.enabled_count }}</b> / 共 {{ summary.total_count }} 条（上限 {{ summary.max_items }} 条）</span>
          <span class="track" aria-hidden="true"><i :style="{ width: percent(summary.total_count, summary.max_items) }"></i></span>
        </div>
        <div class="inline" title="仅计算已启用的记忆">
          <span>已用 <b>{{ summary.enabled_chars }}</b> / {{ summary.max_chars }} 字</span>
          <span class="track" aria-hidden="true"><i :style="{ width: percent(summary.enabled_chars, summary.max_chars) }"></i></span>
        </div>
      </div>
      <div v-if="summary.stale_count > 0" class="stale">
        <i class="el-icon-time" aria-hidden="true"></i> 有 {{ summary.stale_count }} 条记忆超过 90 天未更新，建议复核或停用
      </div>
    </section>

    <template v-if="mode === 'list'">
      <div class="mcp-controls">
        <div v-if="summary.suggest_refresh" class="inline spread recent-hint">
          <span>近期新增 <b>{{ summary.recent_sessions_since_update }}</b> 个对话，可一键提炼个人习惯草稿</span>
          <button class="btn extract" :disabled="busy" @click="extractRecent">从近期对话提炼</button>
        </div>
        <div class="inline actions">
          <div class="search-box">
            <i class="el-icon-search" aria-hidden="true"></i>
            <input v-model="filters.keyword" type="search" :disabled="writing" maxlength="200" aria-label="搜索记忆"
              placeholder="搜索分类或规则正文" @input="searchSoon" @keyup.enter="loadList(1)">
            <button v-if="filters.keyword" aria-label="清空搜索" :disabled="writing" @click="filterBy('keyword', '')">×</button>
          </div>
          <button class="btn extract" :disabled="busy" @click="startExtract"><i class="el-icon-magic-stick" aria-hidden="true"></i>AI 智能提炼</button>
          <button v-if="!summary.suggest_refresh" class="btn extract" :disabled="busy" @click="extractRecent">从近期对话提炼</button>
          <button class="btn btn-primary" :disabled="busy" @click="startEditor()"><i class="el-icon-plus" aria-hidden="true"></i>新增记忆</button>
        </div>
        <div class="inline spread">
          <div class="segmented" role="group" aria-label="筛选分类">
            <button v-for="tag in filterTags" :key="tag" :class="{ active: filters.tag === tag }"
              :aria-pressed="filters.tag === tag" :disabled="writing" @click="filterBy('tag', tag)">{{ tag || '全部' }}</button>
          </div>
          <div class="segmented" role="group" aria-label="筛选状态">
            <button v-for="(label, status) in statuses" :key="status" :class="{ active: filters.status === status }"
              :aria-pressed="filters.status === status" :disabled="writing" @click="filterBy('status', status)">{{ label }}</button>
          </div>
        </div>
      </div>
      <section ref="rows" class="rows" aria-label="常驻记忆列表" :aria-busy="loading">
        <div v-if="error" class="empty" role="alert">
          <span class="error-text">{{ error }}</span>
          <button class="link-btn" @click="loadList(page)">重新加载</button>
        </div>
        <div v-else-if="!rows.length" class="empty" role="status">
          <template v-if="loading"><i class="el-icon-loading" aria-hidden="true"></i>正在读取记忆…</template>
          <template v-else-if="filters.keyword || filters.tag || filters.status">暂无符合条件的记忆</template>
          <template v-else>
            <i class="el-icon-notebook-2" aria-hidden="true"></i>
            <strong>还没有常驻记忆</strong>
            <span>可以手动新增一条规则，也可以粘贴习惯描述让 AI 提炼</span>
          </template>
        </div>
        <article v-for="row in rows" v-else :key="row.id" class="memory-row">
          <div>
            <div class="inline meta">
              <span class="badge" :class="tagColors[row.tag]">{{ row.tag }}</span>
              <span>{{ row.char_count }} 字</span><span>更新于 {{ row.updated_at }}</span>
              <span v-if="row.is_stale" class="badge amber">超 90 天未更新</span>
            </div>
            <p :class="{ muted: row.status === 'disabled' }">{{ row.content }}</p>
          </div>
          <div class="inline row-actions">
            <label class="switch" :title="row.status === 'enabled' ? '点击停用' : '点击启用'">
              <input type="checkbox" role="switch" :checked="row.status === 'enabled'" :disabled="busy"
                :aria-label="'启用记忆 ' + row.content" @click.prevent="changeRow(row, false)">
              <span class="slider"></span>
            </label>
            <button class="link-btn" :disabled="busy" @click="startEditor(row)"><i class="el-icon-edit" aria-hidden="true"></i> 编辑</button>
            <button class="link-btn danger" :disabled="busy" @click="deleting = row"><i class="el-icon-delete" aria-hidden="true"></i> 删除</button>
          </div>
        </article>
      </section>
    </template>

    <template v-else-if="mode === 'recent'">
      <div v-if="extracting" class="inline extracting" role="status">
        <i class="el-icon-loading" aria-hidden="true"></i> 正在从近 30 天的对话提炼个人习惯，可随时取消
      </div>
      <div v-else-if="!candidates.length && !error" class="positive" role="status">
        已分析近 30 天的 {{ sessionCount }} 个对话，暂未发现值得新增或替换的长期习惯。
      </div>
      <div v-if="error" class="warn-box" role="alert">{{ error }}</div>
      <section v-if="candidates.length" class="review" aria-label="审核个人习惯草稿">
        <div class="inline spread meta">
          <strong>近 30 天 · {{ sessionCount }} 个对话 · {{ candidates.length }} 条待审核</strong>
          <span>可直接修改正文，仅保存勾选项，替换需手动勾选</span>
        </div>
        <article v-for="item in candidates" :key="item.key" class="form-item review-item" :class="{ checked: item.selected }">
          <div class="inline spread">
            <label class="inline">
              <input v-model="item.selected" type="checkbox" :disabled="writing || item.blocked" :aria-label="'选择草稿 ' + item.content">
              <span class="badge" :class="tagColors[item.tag]">{{ item.tag }}</span>
              <span :class="item.action === 'replace' ? 'replacement' : 'extracting'">{{ item.action === 'replace' ? '替换旧记忆' : '新增' }}</span>
            </label>
            <span class="muted">{{ ruleLength(item.content) }} / 120 字</span>
          </div>
          <textarea v-model="item.content" rows="3" maxlength="120" :aria-label="item.tag + '规则正文'" :readonly="writing || item.blocked"
            @input="editCandidate(item)"></textarea>
          <div v-if="item.target" class="old-rule">
            <b>原规则 · {{ item.target.tag }}{{ item.target.status === 'disabled' ? '（替换后仍停用）' : '' }}</b>
            <div>{{ item.target.content }}</div>
          </div>
          <span class="muted">提炼依据 · {{ item.reason }}</span>
          <small v-if="item.error" class="error-text" role="alert">{{ item.error }}</small>
        </article>
      </section>
    </template>

    <template v-else-if="mode === 'extract'">
      <div v-if="!extractSource" class="form-item">
        <label for="memory-description">习惯描述</label>
        <textarea id="memory-description" ref="description" v-model="description" rows="5" maxlength="4000"
          :disabled="extracting" placeholder="粘贴一段对话或描述习惯，例如「每次写报价邮件，请先列交期和付款条件」。"></textarea>
      </div>
      <div v-if="extracting" class="inline extracting" role="status">
        <i class="el-icon-loading" aria-hidden="true"></i> 正在提炼长期规则并检查冲突，可随时取消
      </div>
      <div v-else-if="error" class="warn-box" role="alert">{{ error }}</div>
      <span v-else class="muted">AI 只提供建议，核对并保存后才会写入记忆。</span>
    </template>

    <template v-else>
      <section v-if="candidate" class="result" :class="candidate.action === 'create' ? 'positive' : 'warn-box'" role="status">
        <strong v-if="candidate.action === 'replace'">发现相似或冲突的旧记忆，建议直接合并覆盖（不重复堆砌）</strong>
        <strong v-else-if="candidate.action === 'skip'">AI 判断这条内容偏一次性业务信息，通常不建议长期记住</strong>
        <strong v-else>已提炼为 1 句精炼规则，核对后点击保存才生效</strong>
        <div>{{ candidate.reason }}</div>
        <template v-if="candidate.action === 'replace'">
          <div class="old-rule">
            <b>旧记忆 · {{ candidate.replace_target.tag }} · {{ statuses[candidate.replace_target.status] }}</b>
            <div>{{ candidate.replace_target.content }}</div>
          </div>
          <div class="segmented" role="group" aria-label="合并方式">
            <button :disabled="writing || blocked" :class="{ active: replace }" :aria-pressed="replace" @click="replace = true">覆盖更新旧条（推荐）</button>
            <button :disabled="writing || blocked" :class="{ active: !replace }" :aria-pressed="!replace" @click="replace = false">另存为新记忆</button>
          </div>
        </template>
      </section>
      <div class="form-item">
        <strong>记忆分类</strong>
        <div class="segmented" role="group" aria-label="记忆分类">
          <button v-for="tag in tags" :key="tag" :disabled="writing" :class="{ active: draft.tag === tag }"
            :aria-pressed="draft.tag === tag" @click="draft.tag = tag">{{ tag }}</button>
        </div>
      </div>
      <div class="form-item">
        <div class="inline spread">
          <label for="memory-content">规则正文</label>
          <span class="muted">单行规则 1–120 字 · {{ contentLength }} / 120</span>
        </div>
        <textarea id="memory-content" ref="rule" v-model="content" maxlength="120" rows="3" required
          :disabled="writing" placeholder="写下可以长期复用的规则，例如「回复客户时，请先说结论，再分点说明原因」。"></textarea>
        <small v-if="preserveDisabled">该条记忆已停用，保存后仍保持停用。</small>
        <small v-if="error" class="error-text" role="alert">{{ error }}</small>
      </div>
    </template>

    <div slot="footer" class="dialog-foot">
      <template v-if="mode === 'list'">
        <AiMcpPager :page="page" :total="total" :size="10" :disabled="busy || !!error" @change="loadList" />
        <button class="btn" :disabled="writing" @click="closeView">关闭</button>
      </template>
      <template v-else-if="mode === 'recent'">
        <span v-if="selectionError" class="error-text" role="alert">{{ selectionError }}</span>
        <button class="btn" :disabled="writing" @click="cancel">{{ extracting ? '取消提炼' : '返回列表' }}</button>
        <button v-if="candidates.length" class="btn btn-primary" :disabled="writing || !selectedDrafts.length || !!selectionError" @click="saveSelected">
          {{ writing ? '正在保存…' : '确认保存已选（' + selectedDrafts.length + ' 条）' }}
        </button>
        <button v-else-if="!extracting && error" class="btn btn-primary" @click="extractRecent">重新提炼</button>
      </template>
      <template v-else>
        <button class="btn" :disabled="writing" @click="cancel">{{ extractSource ? '取消' : '返回列表' }}</button>
        <button v-if="mode === 'extract'" class="btn btn-primary" :disabled="extracting || (!extractSource && !description.trim())" @click="extract">
          <i :class="extracting ? 'el-icon-loading' : 'el-icon-magic-stick'" aria-hidden="true"></i>
          {{ extracting ? '提炼中…' : extractSource ? '重新提炼' : 'AI 提炼并检查冲突' }}
        </button>
        <button v-else class="btn btn-primary" :disabled="writing || blocked || !content.trim() || contentLength > 120" @click="save">
          {{ writing ? '保存中…' : replace ? '保存并覆盖旧记忆' : '保存记忆' }}
        </button>
      </template>
    </div>

    <el-dialog v-if="deleting" class="mcp-dialog" append-to-body top="0" width="440px" title="删除记忆" :visible="true"
      :close-on-click-modal="false" :show-close="!writing" :close-on-press-escape="!writing" @close="deleting = null">
      <div>确认删除以下记忆？删除后无法恢复。</div>
      <div class="old-rule">{{ deleting.content }}</div>
      <div slot="footer" class="dialog-foot">
        <button class="btn" :disabled="writing" @click="deleting = null">取消</button>
        <button class="btn btn-danger-outline" :disabled="writing" @click="changeRow(deleting, true)">{{ writing ? '删除中…' : '确认删除' }}</button>
      </div>
    </el-dialog>
  </el-dialog>
</template>

<script>
import { listPersonalMemories, createPersonalMemory, extractPersonalMemory, extractRecentPersonalMemories, updatePersonalMemory, togglePersonalMemoryStatus, deletePersonalMemory } from '../../../api/erp/ai'
import { employeeId, errorText } from './aiMcpUtils'
import AiMcpPager from './AiMcpPager.vue'

const tagColors = { 表达风格: 'green', 客户偏好: 'plum', 业务习惯: 'teal', 纠错规则: 'clay' }
const tags = Object.keys(tagColors)
const emptySummary = () => ({ total_count: 0, enabled_count: 0, max_items: 20, enabled_chars: 0, max_chars: 1500, stale_count: 0, recent_sessions_since_update: 0, suggest_refresh: false })
const defaults = () => ({ keyword: '', tag: '', status: '' })
const singleLine = value => value.replace(/[\r\n\t\u2028\u2029]/g, ' ')
const ruleLength = value => Array.from(value).length
const editorState = () => ({
  mode: 'list', draft: null, description: '', extracting: false,
  candidate: null, replace: false, blocked: false, error: '', candidates: [], sessionCount: 0
})

// 版本失效时不能盲目覆盖，回执丢失时也不能直接重发创建请求。
function saveFailure(e) {
  if ([404, 409].includes(e.response?.status)) {
    return { blocked: true, error: '记忆已变更或删除。请复制需要保留的文字，回到「我的记忆」核对最新记录。' }
  }
  if (!e.response || e.response.status === 408 || e.response.status >= 500) {
    return { blocked: true, error: '保存结果暂时无法确认，请复制需要保留的文字，在「我的记忆」中核对后再操作。' }
  }
  return { blocked: false, error: errorText(e) }
}

export default {
  name: 'AiPersonalMemoryDialog',
  components: { AiMcpPager },
  props: {
    visible: Boolean,
    extractSource: { type: Object, default: null },
    initialSummary: { type: Object, default: emptySummary }
  },
  data: () => ({
    tagColors, tags, filterTags: ['', ...tags], statuses: { '': '全部', enabled: '启用', disabled: '停用' },
    filters: defaults(), rows: [], page: 1, total: 0, summary: emptySummary(),
    requestId: 0, loading: false, writing: false, deleting: null, ...editorState()
  }),
  computed: {
    heading() {
      if (this.mode === 'list') return '我的常驻记忆'
      if (this.mode === 'recent') return '审核个人习惯草稿'
      if (this.mode === 'extract') return this.extractSource ? '记为习惯' : 'AI 智能提炼'
      return this.candidate ? '确认提炼结果' : this.draft.id ? '编辑记忆' : '新增记忆'
    },
    busy() {
      return this.loading || this.writing
    },
    selectedDrafts() {
      return this.candidates.filter(item => item.selected && !item.blocked)
    },
    selectionError() {
      const rules = this.selectedDrafts.map(item => item.content.trim())
      if (rules.some(rule => !rule || ruleLength(rule) > 120)) return '已选规则请填写 1 至 120 字'
      return new Set(rules).size !== rules.length ? '已选规则正文重复，请修改或取消勾选' : ''
    },
    content: {
      get() { return this.draft.content },
      set(value) {
        this.draft.content = singleLine(value)
        if (!this.blocked) this.error = ''
      }
    },
    contentLength() {
      return ruleLength(this.content)
    },
    preserveDisabled() {
      return (this.replace ? this.candidate.replace_target : this.draft).status === 'disabled'
    }
  },
  watch: {
    visible: {
      immediate: true,
      handler(open) {
        this.reset()
        if (!open) return
        this.summary = this.initialSummary
        if (this.extractSource) this.startExtract()
        else this.loadList(1)
      }
    }
  },
  mounted() {
    this._owner = employeeId()
    window.addEventListener('storage', this.sessionChanged)
    window.addEventListener('erp:session-cleared', this.sessionChanged)
  },
  beforeDestroy() {
    window.removeEventListener('storage', this.sessionChanged)
    window.removeEventListener('erp:session-cleared', this.sessionChanged)
    this.reset()
  },
  methods: {
    ruleLength,
    percent(value, max) {
      return Math.min(100, 100 * value / max) + '%'
    },
    sessionChanged(event) {
      if (event?.type === 'storage' && event.key && event.key !== 'erp_token' && this._owner === employeeId()) return
      this._owner = employeeId()
      this.reset()
      this.$emit('update:visible', false)
      this.$emit('updated', emptySummary())
    },
    reset() {
      clearTimeout(this._search)
      this.requestId++
      Object.assign(this, editorState(), {
        filters: defaults(), rows: [], page: 1, total: 0, summary: emptySummary(),
        loading: false, writing: false, deleting: null
      })
    },
    closeView() {
      if (this.writing || this.deleting) return
      this.requestId++
      this.$emit('update:visible', false)
    },
    cancel() {
      if (this.writing) return
      if (this.extractSource) return this.closeView()
      Object.assign(this, editorState())
      this.loadList(this.page)
    },
    searchSoon(event) {
      if (event.target.composing) return
      clearTimeout(this._search)
      this.requestId++
      this.loading = true
      this._search = setTimeout(() => this.loadList(1), 300)
    },
    filterBy(key, value) {
      if (this.filters[key] === value) return
      this.filters[key] = value
      this.loadList(1)
    },
    async loadList(page) {
      clearTimeout(this._search)
      const request = ++this.requestId
      this.loading = true
      this.error = ''
      try {
        const { data: { data } } = await listPersonalMemories({ ...this.filters, page, per_page: 10 })
        if (request !== this.requestId) return
        const last = Math.max(1, Math.ceil(data.total / 10))
        if (page > last) return this.loadList(last)
        this.rows = data.items
        this.page = data.page
        this.total = data.total
        this.summary = data.summary
        this.$emit('updated', data.summary)
        if (this.$refs.rows) this.$refs.rows.scrollTop = 0
      } catch (e) {
        if (request !== this.requestId) return
        this.rows = []
        this.error = errorText(e)
      } finally {
        if (request === this.requestId) this.loading = this.writing = false
      }
    },
    async changeRow(row, remove) {
      if (this.busy) return
      const request = ++this.requestId
      this.writing = true
      try {
        if (remove) await deletePersonalMemory(row.id, row.business_version)
        else await togglePersonalMemoryStatus(row.id, {
          status: row.status === 'enabled' ? 'disabled' : 'enabled', business_version: row.business_version
        })
        if (request === this.requestId && remove) this.$message.success('已删除记忆')
      } catch (e) {
        if (request === this.requestId) this.$message.error(errorText(e))
      } finally {
        // 发生并发变更或删除末页最后一条时，也必须重新取列表、版本号和全局配额。
        if (request === this.requestId) {
          this.deleting = null
          this.loadList(this.page)
        }
      }
    },
    startEditor(row = {}) {
      this.error = ''
      this.draft = { tag: this.tags[0], content: '', ...row }
      this.mode = 'editor'
      this.$nextTick(() => this.$refs.rule?.focus({ preventScroll: !!this.candidate }))
    },
    startExtract() {
      this.mode = 'extract'
      this.error = ''
      if (this.extractSource) this.extract()
      else this.$nextTick(() => this.$refs.description?.focus())
    },
    async extract() {
      if (this.extracting || (!this.extractSource && !this.description.trim())) return
      this.extracting = true
      this.error = ''
      const request = ++this.requestId
      try {
        // 消息来源只传两个 ID，正文与密级由后端核对。取消或重开后不能把旧结果写入新草稿。
        const { data: { data } } = await extractPersonalMemory(this.extractSource || { text: this.description.trim() })
        if (request !== this.requestId) return
        if (data.action === 'replace' && (!data.replace_target?.id || !data.replace_target.business_version)) {
          this.error = '旧记忆信息不完整，请重新提炼。'
          return
        }
        this.candidate = data
        this.replace = data.action === 'replace'
        this.startEditor({ tag: data.tag, content: data.content })
      } catch (e) {
        if (request === this.requestId) this.error = errorText(e)
      } finally {
        if (request === this.requestId) this.extracting = false
      }
    },
    editCandidate(item) {
      item.content = singleLine(item.content)
      if (!item.blocked) item.error = ''
    },
    async extractRecent() {
      if (this.busy || this.extracting) return
      const request = ++this.requestId
      Object.assign(this, editorState(), { mode: 'recent', extracting: true })
      try {
        const { data: { data } } = await extractRecentPersonalMemories()
        if (request !== this.requestId) return
        this.sessionCount = data.session_count
        const drafts = data.candidates.map((item, key) => ({
          ...item, key, selected: item.action === 'create', target: null, blocked: false, error: ''
        }))
        await this.loadReplacementTargets(drafts, request)
        if (request === this.requestId) this.candidates = drafts
      } catch (e) {
        if (request === this.requestId) this.error = errorText(e)
      } finally {
        if (request === this.requestId) this.extracting = false
      }
    },
    async loadReplacementTargets(drafts, request) {
      // 跨会话接口不返回旧正文。当前列表可能被筛选，按需从未筛选的本人列表翻页，版本一致才允许勾选。
      const replacements = drafts.filter(item => item.action === 'replace')
      let page = 1
      let reason = '原记忆已变化或无法核对，请返回列表重新提炼。'
      try {
        while (replacements.some(item => !item.target)) {
          const { data: { data } } = await listPersonalMemories({ page, per_page: 10 })
          if (request !== this.requestId) return
          for (const item of replacements) {
            const target = data.items.find(row => row.id === item.replace_id)
            if (target && target.business_version === item.business_version && item.business_version > 0) item.target = target
          }
          if (!data.has_more) break
          page++
        }
      } catch (e) {
        // 无法回读时保留其他可用草稿，权限失效则整体退出审核。
        if ([401, 403].includes(e.response?.status)) throw e
        reason = '未能读取原记忆，请稍后重新提炼。'
      }
      for (const item of replacements) {
        if (!item.target) Object.assign(item, { blocked: true, error: reason })
      }
    },
    async saveSelected() {
      if (this.busy || this.mode !== 'recent' || !this.selectedDrafts.length || this.selectionError) return
      const request = ++this.requestId
      const selected = this.selectedDrafts
      const saved = new Set()
      let unsubmitted = 0
      this.writing = true
      // 逐条提交以保留后端配额与版本校验。换号、退出或销毁后，不再用新会话发送余下的个人草稿。
      for (const item of selected) {
        if (request !== this.requestId) return
        if (this._owner !== employeeId()) return this.sessionChanged()
        const payload = { tag: item.tag, content: item.content.trim() }
        if (item.action === 'replace') {
          payload.replace_id = item.target.id
          payload.business_version = item.target.business_version
        }
        try {
          await createPersonalMemory(payload)
          saved.add(item)
        } catch (e) {
          if (request !== this.requestId) return
          Object.assign(item, saveFailure(e))
          if (item.blocked) item.selected = false
          if ([401, 403].includes(e.response?.status)) {
            unsubmitted = selected.length - selected.indexOf(item) - 1
            break
          }
        }
      }
      if (request !== this.requestId) return
      const failed = selected.length - saved.size - unsubmitted
      let report = '保存成功 ' + saved.size + ' 条，失败 ' + failed + ' 条'
      if (unsubmitted) report += '，未提交 ' + unsubmitted + ' 条'
      if (failed) {
        this.candidates = this.candidates.filter(item => !saved.has(item))
        this.$message.warning(report + '，请查看各条提示')
      } else {
        this.$message.success(report)
        Object.assign(this, editorState())
      }
      this.filters = defaults()
      await this.loadList(1)
    },
    async save() {
      if (this.writing || this.blocked || this.mode !== 'editor' || !this.content.trim() || this.contentLength > 120) return
      const payload = { tag: this.draft.tag, content: this.content.trim() }
      const request = ++this.requestId
      this.writing = true
      this.error = ''
      try {
        if (this.draft.id) {
          await updatePersonalMemory(this.draft.id, { ...payload, business_version: this.draft.business_version })
        } else {
          if (this.replace) {
            const target = this.candidate.replace_target
            payload.replace_id = target.id
            payload.business_version = target.business_version
          }
          await createPersonalMemory(payload)
        }
      } catch (e) {
        if (request !== this.requestId) return
        this.writing = false
        Object.assign(this, saveFailure(e))
        return
      }
      if (request !== this.requestId) return
      this.$message.success('已保存记忆')
      // 写接口只回传单条，回读完成后再允许关闭。消息直达路径不闪回管理列表。
      if (this.extractSource) {
        const savedDraft = this.draft
        await this.loadList(1)
        if (this.visible && this.draft === savedDraft) {
          if (this.error) this.$message.warning('记忆已保存，请重新打开「我的记忆」刷新配额。')
          this.closeView()
        }
      } else {
        Object.assign(this, editorState())
        this.filters = defaults()
        this.loadList(1)
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.memory-dialog.managing ::v-deep .el-dialog:not(.is-fullscreen) {
  height: min(680px, 85vh, calc(100vh - 48px));
}
.memory-dialog ::v-deep .el-dialog__body {
  gap: 14px;
  padding-block: 14px;
}
.memory-title {
  color: var(--text);
  font-size: 16px;
}
.memory-title i,
.extracting {
  color: var(--green);
}
.connect-mcp {
  margin-left: auto;
  white-space: nowrap;
}
.recent-hint {
  margin-bottom: 10px;
  padding: 8px 12px;
  background: #f6fbf8;
  border: 1px solid #dce8e1;
  border-radius: 8px;
  color: var(--green-text);
}
.recent-hint .btn {
  padding-block: 3px;
}
.summary {
  padding: 11px 14px;
  border: 1px solid #d8ece1;
  border-radius: 9px;
  background: #f5fbf7;
  color: #38584a;
  font-size: 12px;
}
.meters {
  display: grid;
  grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
  gap: 6px 24px;
  margin-top: 8px;
  font-variant-numeric: tabular-nums;
}
.meters b {
  color: var(--green-text);
  font-size: 14px;
}
.track {
  flex: 1 1 50px;
  border-radius: 5px;
  height: 6px;
  background: #dcece3;
}
.track i {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--green);
}
.stale {
  margin-top: 8px;
  color: var(--amber-text);
}
.spread {
  justify-content: space-between;
}
.actions {
  margin-bottom: 10px;
}
.search-box {
  flex: 1 1 210px;
}
.btn {
  padding: 6px 12px;
  line-height: 20px;
  border-radius: 8px;
  font-size: 13px;
}
.extract {
  border-color: #bfdfcd;
  color: var(--green-hover);
}
.review {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}
.review-item {
  padding: 12px 14px;
  border-radius: 10px;
  border: 1px solid var(--border);
  background: #fafbfc;
  font-size: 12px;
}
.review-item.checked {
  background: #f6fbf8;
  border-color: #b9dfc9;
}
.review-item label {
  cursor: pointer;
}
.review-item input {
  margin: 0;
  width: 15px;
  height: 15px;
}
.review-item textarea {
  min-height: 80px;
  line-height: 1.6;
}
.review-item .replacement {
  color: var(--amber-text);
}
.dialog-foot .error-text {
  margin-right: auto;
}
.segmented button,
.row-actions button {
  white-space: nowrap;
}
.memory-dialog .rows {
  flex: 1 1 auto;
  min-height: 140px;
  overflow-y: auto;
  border-top: 1px solid var(--border);
}
.empty {
  min-height: 100%;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  text-align: center;
  gap: 6px;
  font-size: 12px;
  color: var(--text-sub);
}
.empty i {
  margin-bottom: 6px;
  color: var(--green);
  font-size: 28px;
}
.empty strong {
  font-size: 14px;
  color: var(--text);
}
.memory-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px 18px;
  padding: 12px 6px;
  border-bottom: 1px solid #edf1f5;
}
.memory-row:hover {
  background: #f8faf9;
}
.memory-row p {
  margin: 5px 0 0;
  line-height: 1.65;
}
.meta,
.muted {
  color: var(--text-sub);
}
.meta,
.form-item .muted {
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}
.badge.plum {
  color: #76528d;
  background: #f6effa;
  border: 1px solid #eadcf2;
}
.badge.teal {
  color: #14675e;
  background: #e5f6f6;
  border: 1px solid #c6ebe9;
}
.badge.clay {
  color: #9a4b38;
  background: #fff1eb;
  border: 1px solid #f8dfd4;
}
.row-actions {
  flex-wrap: nowrap;
  gap: 12px;
}
.result {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  font-size: 13px;
}
.positive {
  background: var(--green-soft);
  color: var(--green-text);
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--green-border);
}
.old-rule {
  width: 100%;
  padding: 8px 10px;
  border-radius: 6px;
  background: rgba(255, 255, 255, .8);
  color: #334155;
}
.form-item textarea {
  font-size: 13px;
}
.dialog-foot .pager {
  flex: 1 1 auto;
  padding-top: 0;
  margin-right: 6px;
}
@media (max-width: 700px) {
  .meters,
  .memory-row {
    grid-template-columns: minmax(0, 1fr);
  }
  .row-actions {
    justify-content: flex-end;
  }
  .search-box {
    flex-basis: 100%;
  }
  .segmented button,
  .btn {
    padding-inline: 7px;
  }
}
@media (max-width: 440px) {
  .dialog-foot .pager {
    flex-basis: 100%;
  }
  .dialog-foot .btn {
    font-size: 12px;
  }
}
</style>
