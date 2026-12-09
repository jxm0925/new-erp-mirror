const production = require('../../../services/production');
const view = require('../../../utils/warehouse-page');
// 方法仍由原 Page 实例执行，保留事件名、状态与统一提交入口。
module.exports = {
  stopTiming(event) {
    const { id, name } = event.currentTarget.dataset;
    view.modal(this, {
      title: '停止人员计时',
      subtitle: '后续如需继续作业可重新开始计时',
      kvRows: [
        { k: '作业人员', v: name, red: true },
        { k: '当前工序', v: this.data.task.title || this.data.task.operation_name },
      ],
      confirmText: '确认停止计时',
      success: res => { if (res.confirm) this.run({ action: 'stop', employee_legacy_id: Number(id) }, '已停止计时'); },
    });
  },
  openPeople() {
    const task = this.data.task;
    const picked = (task.participants || []).filter(p => p.role !== 'owner')
      .map(p => ({ id: p.employee_legacy_id, name: p.employee_name }));
    this.setData({ panel: 'people', picked, peopleKeyword: '', peopleRows: [] });
    this.searchPeople();
  },
  openAssign() { this.setData({ panel: 'assign', peopleKeyword: '', peopleRows: [] }); this.searchPeople(); },
  peopleInput(event) { this.setData({ peopleKeyword: event.detail.value }); },
  clearPeopleKeyword() { this.setData({ peopleKeyword: '' }); this.searchPeople(); },
  decoratePeopleRows(rawRows, pickedList) {
    const pickedIds = (pickedList || this.data.picked || []).map(p => Number(p.id));
    return (rawRows || []).map(u => Object.assign({}, u, {
      selected: pickedIds.includes(Number(u.id)),
      avatarText: String(u.name || u.username || '工')[0],
    }));
  },
  searchPeople(event, keepPage = false) {
    if (!keepPage) this.setData({ peoplePage: 1 });
    const me = Number((wx.getStorageSync('erp_user') || {}).legacy_id || 0);
    const sequence = this.peopleSequence = (this.peopleSequence || 0) + 1;
    return production.people(this.data.id, { keyword: this.data.peopleKeyword, page: this.data.peoplePage }).then(response => {
      if (sequence !== this.peopleSequence) return;
      const rows = (response.data || []).filter(u => this.data.panel === 'assign' || u.id !== me);
      this.rawPeopleRows = rows;
      this.setData({ peopleRows: this.decoratePeopleRows(rows), peoplePage: response.current_page || 1, peopleLast: response.last_page || 1 });
    }).catch(error => wx.showToast({ title: view.errorText(error), icon: 'none' }));
  },
  togglePerson(event) {
    const id = Number(event.currentTarget.dataset.id);
    const name = event.currentTarget.dataset.name;
    const picked = this.data.picked.slice();
    const index = picked.findIndex(p => Number(p.id) === id);
    if (index >= 0) picked.splice(index, 1); else picked.push({ id, name });
    this.setData({
      picked,
      peopleRows: this.decoratePeopleRows(this.rawPeopleRows || this.data.peopleRows, picked),
    });
  },
  turnPeople(event) {
    const page = this.data.peoplePage + Number(event.currentTarget.dataset.delta);
    if (page < 1 || page > this.data.peopleLast || this.data.busy) return;
    this.setData({ peoplePage: page });
    return this.searchPeople(null, true);
  },
  savePeople() {
    return this.run({ action: 'collaborators', collaborators: this.data.picked.map(p => ({ employee_legacy_id: p.id })) }, '协同人员配置已保存');
  },
  assignTo(event) {
    const id = Number(event.currentTarget.dataset.id);
    const name = event.currentTarget.dataset.name;
    view.modal(this, {
      title: '确认主管派工',
      kvRows: [
        { k: '派工工序', v: this.data.task.title || this.data.task.operation_name },
        { k: '指派人员', v: name, red: true },
      ],
      confirmText: '确认派工',
      success: res => { if (res.confirm) this.run({ action: 'assign', employee_legacy_id: id }, '派工成功'); },
    });
  },
  personTap(event) { return this.data.panel === 'assign' ? this.assignTo(event) : this.togglePerson(event); },
};
