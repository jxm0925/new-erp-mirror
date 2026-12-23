/**
 * 首次打开由页面自己的 created / mounted 取数。只有真正切走再回来才刷新，
 * 页面回调沿用当前筛选、页码和子页签，不重新初始化弹窗或编辑草稿。
 */
export function createTabRefreshMixin(refreshFn) {
  return {
    created() {
      this._tabDeactivated = false
    },
    deactivated() {
      this._tabDeactivated = true
    },
    activated() {
      if (!this._tabDeactivated) return
      this._tabDeactivated = false
      if (typeof refreshFn === 'function') refreshFn.call(this)
    }
  }
}
