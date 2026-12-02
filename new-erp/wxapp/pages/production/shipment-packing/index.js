const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
const display = require('../../../utils/production-display');

Page({
  data: { station: '', stations: [], rows: [], keyword: '', page: 1, lastPage: 1, total: 0, counts: {}, loading: true, error: '' },
  onLoad(options = {}) {
    const stations = display.stations();
    const station = stations.some(row => row.key === options.station) ? options.station : (stations[0] && stations[0].key || '');
    this.setData({ stations, station, keyword: options.keyword ? decodeURIComponent(options.keyword) : '' });
    this.legacyOperation = Number(options.operation_id || 0);
  },
  onShow() {
    if (this.legacyOperation) return this.openLegacy();
    return this.load();
  },
  onUnload() { this.sequence = (this.sequence || 0) + 1; },
  onPullDownRefresh() { this.load().finally(() => wx.stopPullDownRefresh()); },
  openLegacy() {
    const id = this.legacyOperation;
    this.legacyOperation = 0;
    this.setData({ loading: true, error: '' });
    return packing.operation(id).then(response => {
      const op = response.data || response;
      const station = op.shipment_operation_type === 'water_test' ? 'water_test' : (op.shipment_operation_type === 'loading' ? 'dispatch' : 'pack');
      wx.redirectTo({ url: '/pages/production/shipment-station/index?station=' + station + '&id=' + (station === 'water_test' ? op.id : op.shipment_id) + '&operation_id=' + op.id });
    }).catch(error => this.setData({ loading: false, error: view.errorText(error) }));
  },
  load() {
    const sequence = this.sequence = (this.sequence || 0) + 1;
    if (!this.data.station) { this.setData({ loading: false, rows: [], error: '当前账号没有发货工位查看权限' }); return Promise.resolve(); }
    this.setData({ loading: true, error: '' });
    return packing.workstations({ station: this.data.station, keyword: this.data.keyword, page: this.data.page, per_page: 10, include_counts: 1 }).then(response => {
      if (sequence !== this.sequence) return;
      const body = response.data || response;
      const page = view.rows(response);
      if (page.page > page.lastPage) { this.setData({ page: page.lastPage }); return this.load(); }
      this.setData({ rows: page.rows.map(row => display.stationRow(row, this.data.station)), counts: body.station_counts || {},
        page: page.page, lastPage: page.lastPage, total: page.total, loading: false });
    }).catch(error => { if (sequence === this.sequence) this.setData({ loading: false, error: view.errorText(error) }); });
  },
  pickStation(event) { const station = event.currentTarget.dataset.station; if (station !== this.data.station) { this.setData({ station, page: 1, rows: [] }); this.load(); } },
  keywordInput(event) { this.setData({ keyword: event.detail.value }); },
  search() { this.setData({ page: 1 }); this.load(); },
  turnPage(event) { const page = this.data.page + Number(event.currentTarget.dataset.delta); if (!this.data.loading && page >= 1 && page <= this.data.lastPage) { this.setData({ page }); this.load(); } },
  open(event) { const id = Number(event.currentTarget.dataset.id); if (id) wx.navigateTo({ url: '/pages/production/shipment-station/index?station=' + this.data.station + '&id=' + id }); },
});
