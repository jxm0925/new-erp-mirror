<script>
export default {
  name: 'DashboardWidget',
  props: { configuration: Object, page: String, metricColumns: {type: Number, default: 6} },
  render(h) {
    const item = this.configuration
    if (!item || !item.enabled || item.position !== this.page) return null
    return h('section', {class: ['dashboard-configured-widget', `dashboard-widget-width-${item.width}`, item.width === 'metric' ? 'dashboard-configured-metric' : 'dashboard-panel', !item.drilldown && 'dashboard-widget-no-drill'], style: {order:item.order}, on: {
      '!click': event => this.blockDrill(event), '!keydown': event => {if (['Enter',' '].includes(event.key)) this.blockDrill(event)}
    }}, this.$slots.default)
  },
  methods: {
    blockDrill(event) {
      if (!this.configuration.drilldown && event.target.closest('.dashboard-chart, .dashboard-metric, .el-button--text, .dashboard-reminders button')) {
        event.preventDefault()
        event.stopPropagation()
      }
    }
  }
}
</script>
