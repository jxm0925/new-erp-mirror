// Vue 2 的内置 KeepAlive 按组件名筛选。同一组件可以打开多张单据，
// 这里由外壳提供完整实例键，Map 的插入顺序同时记录最近使用顺序。
export default {
  name: 'TabKeepAlive',
  abstract: true,
  props: {
    activeKeys: { type: Array, required: true },
    max: { type: Number, default: 20 }
  },
  created() {
    this.cache = new Map()
  },
  watch: {
    activeKeys(keys) {
      for (const key of this.cache.keys()) {
        if (!keys.includes(key)) this.evict(key)
      }
    }
  },
  mounted() { this.cacheCurrent() },
  updated() { this.cacheCurrent() },
  destroyed() {
    for (const key of this.cache.keys()) this.evict(key)
  },
  methods: {
    evict(key) {
      const entry = this.cache.get(key)
      if (!entry) return
      this.cache.delete(key)
      this.$emit('evict', key)
      const instance = entry.componentInstance
      if (instance._isDestroyed || instance._isBeingDestroyed) return
      // activeKeys 的 watcher 先于 patch。仍在屏幕上的旧节点交给 Vue
      // 在替换 DOM 时销毁，避免提前拆掉节点或让旧实例只停用却无人回收。
      if (!this._isDestroyed && this._vnode?.componentInstance === instance) {
        this._vnode.data.keepAlive = false
      } else {
        instance.$destroy()
      }
    },
    cacheCurrent() {
      // patch 后才能拿到新实例。命中也移到队尾，淘汰时当前页一定是最新项。
      const vnode = this._vnode
      if (vnode?.data?.keepAlive && vnode.componentInstance) {
        const { key, componentInstance } = vnode
        this.cache.delete(key)
        this.cache.set(key, { componentInstance })
      }
      const limit = Math.max(0, this.max)
      while (this.cache.size > limit) this.evict(this.cache.keys().next().value)
    }
  },
  render() {
    const slot = this.$slots.default || []
    const vnode = slot.find(child => child.componentOptions)
    if (!vnode) return slot[0]
    const key = vnode.key
    if (key == null || !this.activeKeys.includes(key) || this.max < 1) return vnode
    const entry = this.cache.get(key)
    if (entry) vnode.componentInstance = entry.componentInstance
    vnode.data.keepAlive = true
    return vnode
  }
}
