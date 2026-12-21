<template>
  <div class="global-search" @focusout="onFocusOut" @keydown="onKeydown">
    <el-input
      ref="input"
      :value="keyword"
      size="small"
      prefix-icon="el-icon-search"
      placeholder="搜索单据、商品、客户等"
      label="全局搜索"
      role="combobox"
      aria-autocomplete="list"
      :aria-expanded="String(open)"
      :aria-activedescendant="activeIndex >= 0 ? 'search-result-' + activeIndex : null"
      aria-controls="global-search-results"
      autocomplete="off"
      maxlength="80"
      clearable
      @input="onInput"
      @focus="onFocus"
    />
    <div v-if="open" id="global-search-results" ref="panel" class="search-panel" role="listbox" aria-label="全局搜索结果" @mousedown.prevent>
      <p v-if="loading" role="status"><i class="el-icon-loading" /> 正在搜索</p>
      <p v-else-if="failed" class="failure" role="alert">搜索失败，请按回车重试</p>
      <p v-else-if="!groups.length" role="status">没有找到匹配的记录</p>
      <section v-for="group in groups" :key="group.key" role="group" :aria-label="group.label">
        <header>
          <strong>{{ group.label }}</strong>
          <button type="button" class="more" @click="navigate(group.more_route)">
            查看全部 <i class="el-icon-arrow-right" />
          </button>
        </header>
        <button
          v-for="item in group.items"
          :id="'search-result-' + item.index"
          :key="item.id"
          type="button"
          role="option"
          :aria-selected="String(activeIndex === item.index)"
          tabindex="-1"
          class="search-result"
          :class="{ active: activeIndex === item.index }"
          @click="navigate(item.route)"
        >
          <span class="result-body">
            <b>{{ item.title || item.code }}</b>
            <small v-if="item.code || item.subtitle">
              <span v-if="item.code && item.code !== item.title">{{ item.code }}</span>
              <span v-if="item.subtitle">{{ item.subtitle }}</span>
            </small>
          </span>
          <span v-if="item.status_label" class="result-status">{{ item.status_label }}</span>
        </button>
      </section>
    </div>
  </div>
</template>

<script>
import VueRouter from 'vue-router'
import { globalSearch } from '../../api/erp/globalSearch'

export default {
  name: 'GlobalSearchBar',
  data: () => ({
    keyword: '',
    open: false,
    loading: false,
    failed: false,
    activeIndex: -1,
    groups: [],
    sequence: 0,
    timer: null,
    controller: null
  }),
  computed: {
    items() { return this.groups.flatMap(group => group.items) },
    canSearch() { return Array.from(this.keyword.trim()).length >= 2 }
  },
  watch: {
    '$route.fullPath'() { this.close() }
  },
  mounted() {
    document.addEventListener('keydown', this.shortcut)
    document.addEventListener('pointerdown', this.onOutside, true)
  },
  beforeDestroy() {
    this.close()
    document.removeEventListener('keydown', this.shortcut)
    document.removeEventListener('pointerdown', this.onOutside, true)
  },
  methods: {
    shortcut(event) {
      if (this.$route.path.replace(/\/$/, '') === '/ai/chat' || event.isComposing || event.defaultPrevented) return
      if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'k' || !this.$el.offsetWidth) return
      event.preventDefault()
      this.$refs.input.focus()
      this.$refs.input.select()
    },
    onOutside(event) {
      if (this.open && !this.$el.contains(event.target)) this.close()
    },
    onFocusOut(event) {
      if (!this.$el.contains(event.relatedTarget)) this.close()
    },
    onFocus() {
      if (!this.open && this.canSearch) this.search()
    },
    onInput(value) {
      this.keyword = value
      // 输入变化就废弃旧请求，避免防抖等待期间上一批结果仍可被回车选中。
      this.close()
      if (!this.canSearch) return
      this.open = this.loading = true
      this.timer = setTimeout(this.search, 300)
    },
    close() {
      this.sequence++
      clearTimeout(this.timer)
      this.controller?.abort()
      this.controller = null
      this.open = this.loading = this.failed = false
      this.groups = []
      this.activeIndex = -1
    },
    async search() {
      this.close()
      if (!this.canSearch) return
      const sequence = this.sequence
      const token = localStorage.getItem('erp_token')
      this.controller = new AbortController()
      this.open = this.loading = true
      try {
        const { data } = await globalSearch({ q: this.keyword.trim() }, this.controller.signal)
        if (sequence !== this.sequence || token !== localStorage.getItem('erp_token')) return
        let index = 0
        this.groups = data.groups.map(group => ({
          ...group,
          items: group.items.map(item => ({ ...item, index: index++ }))
        }))
        this.$nextTick(() => { if (this.$refs.panel) this.$refs.panel.scrollTop = 0 })
      } catch (error) {
        if (sequence === this.sequence) this.failed = true
      } finally {
        if (sequence === this.sequence) {
          this.loading = false
          this.controller = null
        }
      }
    },
    onKeydown(event) {
      if (event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape') {
        this.$refs.input.focus()
        this.close()
        return
      }
      if (!this.$refs.input.$el.contains(event.target)) return
      if (event.key === 'Enter') {
        event.preventDefault()
        const active = this.items[this.activeIndex]
        if (active) this.navigate(active.route)
        else this.search()
        return
      }
      if (!this.items.length || !['ArrowDown', 'ArrowUp'].includes(event.key)) return
      event.preventDefault()
      const count = this.items.length
      const step = event.key === 'ArrowDown' ? 1 : -1
      this.activeIndex = this.activeIndex < 0 ? (step > 0 ? 0 : count - 1) : (this.activeIndex + step + count) % count
      this.$nextTick(() => {
        const active = this.$refs.panel?.querySelector('.search-result.active')
        if (active) active.scrollIntoView({ block: 'nearest' })
      })
    },
    navigate(path) {
      this.close()
      this.$refs.input.blur()
      if (this.$router.resolve(path).route.fullPath === this.$route.fullPath) {
        this.$emit('refresh')
        return
      }
      this.$router.push(path, route => this.$emit('navigate', route.fullPath), error => {
        if (!VueRouter.isNavigationFailure(error)) this.$message.error('页面打开失败，请重试')
      })
    }
  }
}
</script>

<style scoped>
.global-search {
  position: relative;
  min-width: 0;
}
.search-panel {
  position: absolute;
  top: calc(100% + 8px);
  left: 50%;
  transform: translateX(-50%);
  width: min(460px, 40vw);
  min-width: 100%;
  max-height: min(560px, calc(100vh - 72px));
  overflow-y: auto;
  overscroll-behavior: contain;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  box-shadow: 0 12px 32px rgba(15, 45, 34, 0.14);
  box-sizing: border-box;
  color: #1e293b;
  font-size: 13px;
  z-index: 2;
}
.search-panel p {
  margin: 0;
  padding: 24px 12px;
  color: #64748b;
  text-align: center;
}
.search-panel p.failure {
  color: #b45309;
}
.search-panel header,
.search-result {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-width: 0;
  gap: 12px;
  padding: 9px 16px;
}
.search-panel header {
  background: #f8fafc;
  color: #475569;
}
.search-panel button {
  border: 0;
  font: inherit;
  cursor: pointer;
  background: transparent;
}
.search-panel button:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: -2px;
}
.more {
  padding: 0;
  color: #008b4b;
}
.more:hover {
  color: #006334;
}
.search-result {
  width: 100%;
  box-sizing: border-box;
  text-align: left;
  color: inherit;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.search-panel .search-result:hover,
.search-panel .search-result.active {
  background: #f0fdf4;
  color: #006334;
  box-shadow: inset 3px 0 #008b4b;
}
.result-body {
  min-width: 0;
}
.result-body small {
  display: flex;
  gap: 2px 10px;
  flex-wrap: wrap;
  color: #64748b;
  font-size: 12px;
}
.result-status {
  flex: 0 0 auto;
  max-width: 35%;
  font-size: 12px;
  color: #00763f;
}
</style>
