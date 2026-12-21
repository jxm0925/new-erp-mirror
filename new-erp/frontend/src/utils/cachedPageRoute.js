// TabKeepAlive 按标签实例键缓存页面，停用期间 Vue 2 仍会通知全局 $route 监听器。
// pageRoute 只接收自身路径的更新，异步跳转前用 isPageRouteActive 确认页面仍在前台。
// 同路径是否重建由 App 的 viewKey / viewKeyIgnoredQuery 规则决定。
export default {
  data() {
    return { pageRoute: this.$route }
  },
  computed: {
    isPageRouteActive() {
      return this.$route.path === this.pageRoute.path
    }
  },
  watch: {
    $route(route) {
      if (route.path === this.pageRoute.path) this.pageRoute = route
    }
  }
}
