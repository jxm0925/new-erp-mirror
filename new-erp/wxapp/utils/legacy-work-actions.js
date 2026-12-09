const util = require('./util.js');
const api = require('../config/api.js');

module.exports = function legacyWorkActions(notify) {
  return {
    subInStock() {
      const instock = JSON.stringify(this.data.instock_arr);
      util.request(api.WorkInStock, { id: this.data.id, instock_arr: instock }).then(res => {
        if (res.code) {
          notify({ type: 'success', message: '入库成功' });
          this.setData({ show_goods: false });
          this.onLoad({ id: this.data.id });
        } else {
          notify({ type: 'warning', message: res.msg });
        }
      });
    },
    cartStepChange(e) {
      const index = e.currentTarget.dataset.idx;
      const carts = this.data.info.products;
      carts[index].nums = e.detail;
      this.setData({ instock_arr: carts });
    },
    deleteCart(e) {
      const carts = this.data.instock_arr;
      carts.splice(e.currentTarget.dataset.idx, 1);
      this.setData({ instock_arr: carts });
    },
    copyNo(e) {
      wx.setClipboardData({
        data: e.currentTarget.dataset.no,
        success() {
          wx.getClipboardData({ success(res) { } });
        },
      });
    },
  };
};
