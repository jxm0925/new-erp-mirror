<template>
  <section class="permission-picker" aria-label="访问权限控制">
    <div class="inline permission-head">
      <strong><i class="el-icon-key" aria-hidden="true"></i> ERP 访问权限（任一）</strong>
      <span class="badge green" aria-live="polite">已选 {{ value.length }} / 50</span>
      <button type="button" class="link-btn panel-trigger" :aria-expanded="expanded" @click="toggle">
        {{ expanded ? '收起' : '选择权限' }} <i class="el-icon-arrow-down" aria-hidden="true"></i>
      </button>
    </div>
    <small>网页工作台与外部 MCP 共用，{{ required ? '至少选择一项' : '留空则全员可用' }}。</small>
    <transition-group name="mcp-item" tag="div" class="inline permission-list" @before-leave="$event.inert = true">
      <button v-for="code in value" :key="code" type="button" class="permission-chip" :aria-label="'移除 ' + code"
        @click="selected = value.filter(item => item !== code)">
        <span>{{ code }}</span><i class="el-icon-close" aria-hidden="true"></i>
      </button>
    </transition-group>
    <transition name="mcp-item" @before-leave="$event.inert = true">
      <div v-if="expanded" class="permission-panel">
        <div class="inline">
          <input v-model="keyword" class="input" type="search" autocomplete="off" maxlength="160"
            placeholder="权限名称或编码" aria-label="搜索 ERP 权限" @input="schedule" @keyup.enter="load()">
          <button type="button" class="btn btn-primary" @click="load()"><i class="el-icon-search" aria-hidden="true"></i>搜索</button>
          <button type="button" class="btn" @click="keyword = ''; load()">重置</button>
        </div>
        <div v-if="loading" class="form-grid" role="status" aria-label="正在查询权限">
          <div v-for="n in 10" :key="n" class="skeleton" aria-hidden="true"></div>
        </div>
        <div v-else-if="error" class="error-text" role="alert">
          {{ error }} <button type="button" class="link-btn" @click="load(page)">重试</button>
        </div>
        <div v-else-if="items.length" class="form-grid mcp-reveal">
          <label v-for="item in items" :key="item.code" class="check-item">
            <input v-model="selected" type="checkbox" :value="item.code"
              :disabled="value.length >= 50 && !value.includes(item.code)">
            <span><strong>{{ item.name }}</strong>{{ item.code }}</span>
          </label>
        </div>
        <small v-else role="status">没有匹配的权限</small>
        <ai-mcp-pager v-if="total && !error" :page="page" :total="total" :disabled="loading" @change="load" />
      </div>
    </transition>
  </section>
</template>

<script>
import { listAiToolPermissions } from '../../../api/erp/ai'
import AiMcpPager from './AiMcpPager.vue'
import { errorText } from './aiMcpUtils'

export default {
  name: 'AiToolPermissionPicker',
  components: { AiMcpPager },
  props: {
    value: { type: Array, required: true },
    required: Boolean
  },
  data: () => ({
    expanded: false, keyword: '', items: [], page: 1, total: 0, loading: false, error: '', seq: 0
  }),
  computed: {
    // 已选编码独立于当前页，搜索和翻页都不能清掉旧权限，尤其不能把 HTTP 工具意外改成全员可用。
    selected: {
      get() { return this.value },
      set(codes) { this.$emit('input', codes) }
    }
  },
  beforeDestroy() {
    clearTimeout(this.timer)
  },
  methods: {
    toggle() {
      this.expanded = !this.expanded
      if (!this.expanded) return
      if (!this.seq) this.load()
      this.$nextTick(() => this.$el.scrollIntoView({ block: 'nearest' }))
    },
    schedule(event) {
      if (event.target.composing) return
      clearTimeout(this.timer)
      // 输入时立刻使旧请求失效，避免在防抖期间展示可勾选的过期结果。
      this.seq++
      this.loading = true
      this.timer = setTimeout(() => this.load(), 300)
    },
    async load(page = 1) {
      clearTimeout(this.timer)
      const seq = ++this.seq
      this.loading = true
      this.error = ''
      this.page = page
      try {
        const { data } = await listAiToolPermissions({ keyword: this.keyword, page, per_page: 10 })
        if (this._isDestroyed || seq !== this.seq) return
        const { items, total } = data.data
        const last = Math.max(1, Math.ceil(total / 10))
        if (page > last) return this.load(last)
        this.items = items
        this.total = total
      } catch (err) {
        if (this._isDestroyed || seq !== this.seq) return
        if (err.response?.status === 403) return this.$emit('forbidden')
        this.error = errorText(err)
      } finally {
        if (seq === this.seq) this.loading = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.permission-picker,
.permission-panel {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}

.permission-picker {
  padding: 12px 14px;
  border: 1px solid #dbe9e0;
  border-radius: 10px;
  background: #fcfefc;
}

.permission-head i {
  color: var(--green);
}

.panel-trigger,
.permission-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.panel-trigger {
  margin-left: auto;
}

.panel-trigger i {
  transition: transform .18s var(--mcp-ease);
}

.panel-trigger[aria-expanded="true"] i {
  transform: rotate(180deg);
}

small {
  font-size: 12px;
  color: var(--text-sub);
}

.permission-list:empty {
  display: none;
}

.permission-chip {
  max-width: 100%;
  padding: 4px 10px;
  border: 1px solid #a5dbbb;
  border-radius: 14px;
  background: var(--green-soft);
  color: var(--green-text);
  font-size: 12px;
}

.permission-chip i {
  flex: none;
}

.input {
  flex: 1 1 180px;
}

.form-grid {
  gap: 8px;
}

.check-item strong {
  color: var(--text);
}

.check-item:has(input:disabled) {
  opacity: .6;
  cursor: not-allowed;
}

.skeleton {
  position: relative;
  overflow: hidden;
  min-height: 54px;
  border: 1px solid #e3eee7;
  border-radius: 7px;
  background:
    linear-gradient(#deede5, #deede5) 12px 12px / 44% 10px no-repeat,
    linear-gradient(#e7f2ec, #e7f2ec) 12px 32px / 70% 8px no-repeat,
    #f8fcfa;
}

.skeleton::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(105deg, transparent 18%, rgba(0, 139, 75, .05) 37%, white 52%, transparent 80%);
  animation: permissions-shimmer 1.4s ease-in-out infinite;
}

@keyframes permissions-shimmer {
  from { transform: translateX(-100%); }
  to { transform: translateX(100%); }
}

@media (prefers-reduced-motion: reduce) {
  .skeleton::after {
    display: none;
    animation: none;
  }
  .panel-trigger i {
    transition: none;
  }
}

@media (max-width: 460px) {
  .input {
    flex-basis: 100%;
  }
}
</style>
