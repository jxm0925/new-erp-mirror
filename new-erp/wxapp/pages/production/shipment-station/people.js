const packing = require('../../../services/packing');
const view = require('../../../utils/warehouse-page');
// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  companionIds() {
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    return this.data.companions.map(p => Number(p.legacy_id)).filter(id => id && id !== me && id !== this.data.detail.ownerId);
  },
  openPeople() {
    if (this.data.busy || this.data.pending || !this.data.detail.canPeople) return;
    this.peopleSelected = Object.fromEntries(this.data.companions.map(p => [p.legacy_id, p]));
    this.setData({ peopleOpen: true, peopleRows: [], peopleKeyword: '', peoplePage: 1, peopleLast: 1, departmentIndex: 0,
      selectedPeople: Object.values(this.peopleSelected), peopleError: '' }); this.loadPeople(true);
  },
  loadPeople(include) {
    const sequence = this.peopleSequence = (this.peopleSequence || 0) + 1;
    const opId = this.data.operation.id;
    const query = { keyword: this.data.peopleKeyword, page: this.data.peoplePage, per_page: 10 };
    const isOperation = Boolean(opId && ['water_test', 'pack'].includes(this.data.station));
    if (!isOperation) {
      query.shipment_id = this.data.shipmentId || (this.data.detail && this.data.detail.shipment_id) || undefined;
      if (this.data.station === 'pack') {
        if (this.data.lineIds.length) query.shipment_line_ids = this.data.lineIds;
        query.packaging_scheme_id = this.data.schemeId || undefined;
      } else if (this.data.station === 'dispatch') {
        if (this.data.packageIds.length) query.package_ids = this.data.packageIds;
        if (this.data.directIds.length) query.shipment_line_ids = this.data.directIds;
      }
    }
    const result = isOperation ? packing.people(opId, Object.assign(query, { department_id: this.data.departments[this.data.departmentIndex].id || undefined, include_departments: include ? 1 : undefined }))
      : packing.workstationPeople(Object.assign(query, { station: this.data.station }));
    return result.then(response => {
      if (sequence !== this.peopleSequence || !this.data.peopleOpen) return;
      const page = view.rows(response);
      this.setData({ peopleRows: page.rows.filter(p => Number(p.legacy_id) !== Number(this.data.detail.ownerId)).map(p => Object.assign({}, p, { selected: Boolean(this.peopleSelected[p.legacy_id]), avatarText: String(p.nickname || p.username || '工')[0] })),
        peoplePage: page.page, peopleLast: page.lastPage });
      if (response.departments) this.setData({ departments: [{ id: 0, name: '全部部门' }].concat(response.departments) });
    }).catch(error => { if (sequence === this.peopleSequence) this.setData({ peopleError: view.errorText(error) }); });
  },
  togglePerson(event) {
    if (this.data.busy || this.data.pending) return;
    const id = Number(event.currentTarget.dataset.id); const row = this.data.peopleRows.find(p => Number(p.legacy_id) === id) || this.peopleSelected[id];
    if (!row || id === Number(this.data.detail.ownerId)) return;
    if (this.peopleSelected[id]) delete this.peopleSelected[id]; else this.peopleSelected[id] = row;
    this.setData({ selectedPeople: Object.values(this.peopleSelected), peopleRows: this.data.peopleRows.map(p => Object.assign({}, p, { selected: Boolean(this.peopleSelected[p.legacy_id]) })) });
  },
  savePeople() {
    if (this.data.busy || this.data.pending) return;
    const ids = Object.keys(this.peopleSelected).map(Number);
    if (['water_test', 'pack'].includes(this.data.station) && this.data.operation.id) return this.execute('collaborators', { employee_legacy_ids: ids });
    if (this.data.station === 'pick' && this.data.detail.ownerId) return this.stationCommand('pickTaskCollaborators', { employee_legacy_ids: ids });
    if (this.data.station === 'dispatch' && this.data.detail.ownerId) {
      if (!this.data.packageIds.length) return this.setData({ peopleError: '请先勾选本次维护协同人的包裹' });
      return this.stationCommand('loadingCollaborators', { employee_legacy_ids: ids, package_ids: this.data.packageIds, expected_version: this.data.detail.business_version });
    }
    this.setData({ companions: Object.values(this.peopleSelected), peopleOpen: false });
  },
  peopleInput(event) { this.setData({ peopleKeyword: event.detail.value }); },
  clearPeopleKeyword() { this.setData({ peopleKeyword: '', peoplePage: 1 }); this.loadPeople(); },
  searchPeople() { this.setData({ peoplePage: 1 }); this.loadPeople(); },
  chooseDepartment(event) { this.setData({ departmentIndex: Number(event.detail.value), peoplePage: 1 }); this.loadPeople(); },
  turnPeople(event) { const page = this.data.peoplePage + Number(event.currentTarget.dataset.delta); if (page > 0 && page <= this.data.peopleLast) { this.setData({ peoplePage: page }); this.loadPeople(); } },
  closePeople() { if (!this.data.busy) { this.peopleSequence = (this.peopleSequence || 0) + 1; this.setData({ peopleOpen: false }); } },
};
