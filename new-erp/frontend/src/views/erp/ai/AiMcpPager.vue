<template>
  <nav class="pager" aria-label="分页">
    <span>共 {{ total }} 条 · {{ size }} 条/页</span>
    <div class="pager-btns">
      <div v-if="sizeable && (total > 10 || size !== 10)" class="sizes">
        <button v-for="n in [10, 20, 50, 100]" :key="n" type="button" :disabled="disabled"
          :class="{ active: n === size }" :aria-pressed="n === size" :aria-label="'每页 ' + n + ' 条'" @click="$emit('size', n)">{{ n }}</button>
      </div>
      <button v-if="pages > 1" type="button" :disabled="disabled || page === 1" aria-label="上一页" @click="go(page - 1)">‹</button>
      <button v-for="n in numbers" :key="n" type="button" :disabled="disabled" :class="{ active: n === page }"
        :aria-current="page === n ? 'page' : null" @click="go(n)">{{ n }}</button>
      <button v-if="pages > 1" type="button" :disabled="disabled || page === pages" aria-label="下一页" @click="go(page + 1)">›</button>
      <label v-if="pages > 5">前往
        <input :key="page" :value="page" :disabled="disabled" type="number" min="1" :max="pages"
          @keyup.enter="$event.target.blur()" @change="jump"> / {{ pages }} 页
      </label>
    </div>
  </nav>
</template>

<script>
export default {
  name: 'AiMcpPager',
  props: {
    page: { type: Number, required: true },
    total: { type: Number, required: true },
    size: { type: Number, default: 10 },
    sizeable: Boolean,
    disabled: Boolean
  },
  computed: {
    pages() {
      return Math.max(1, Math.ceil(this.total / this.size))
    },
    numbers() {
      const first = Math.max(1, Math.min(this.pages - 4, this.page - 2))
      return Array.from({ length: Math.min(5, this.pages) }, (_, i) => first + i)
    }
  },
  methods: {
    jump(event) {
      const n = Number(event.target.value)
      event.target.value = this.page
      if (Number.isInteger(n)) this.go(Math.max(1, Math.min(this.pages, n)))
    },
    go(n) {
      if (n !== this.page && !this.disabled) this.$emit('change', n)
    }
  }
}
</script>

<style scoped>
.pager,
.pager-btns,
.sizes {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  min-width: 0;
}
.pager {
  justify-content: space-between;
  gap: 10px;
  font-size: 12px;
  color: #64748b;
  padding-top: 4px;
}
.sizes {
  background: #f7faf8;
  border-radius: 6px;
  margin-right: 6px;
}
button,
input {
  min-width: 28px;
  height: 28px;
  border: 1px solid #e2e8f0;
  border-radius: 5px;
  background: white;
  color: #1e293b;
  cursor: pointer;
  transition: transform .2s cubic-bezier(.34, 1.56, .64, 1), background-color .15s,
    border-color .15s, box-shadow .15s;
}
.sizes button {
  border-color: transparent;
  background: transparent;
}
input {
  width: 64px;
  cursor: text;
  padding-left: 5px;
}
button:hover:enabled,
:focus-visible {
  color: #00763f;
  border-color: #008b4b;
  outline-color: #008b4b;
  box-shadow: 0 0 0 2px rgba(0, 139, 75, .08);
}
button:hover:enabled {
  background-color: #f0fdf4;
}
button.active {
  background: #008b4b;
  border-color: #008b4b;
  color: white;
  font-weight: 600;
}
button.active:hover:enabled {
  background-color: #00763f;
  border-color: #00763f;
  color: white;
}
button:enabled:active {
  transform: scale(.94);
  transition-duration: .08s;
  transition-timing-function: ease-out;
}
button:disabled {
  cursor: default;
  opacity: .55;
}
@media (prefers-reduced-motion: reduce) {
  button,
  input {
    transition: none;
  }
  button:enabled:active {
    transform: none;
  }
}
</style>
