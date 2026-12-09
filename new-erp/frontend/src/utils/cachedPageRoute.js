// App 当前未使用 KeepAlive；实例是否重建由路由 meta 的 viewKey/viewKeyIgnoredQuery 决定。
// 被复用的实例只接受自身路径的 query 更新，避免切换路由时旧页面误加载其他单据。
// 这是路由归属守卫，不提供页面缓存；修改实例键策略时须保留此隔离。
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
