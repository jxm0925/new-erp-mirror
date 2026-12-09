// index.js
var util = require('../../utils/util.js');
var api = require('../../config/api.js');
const legacyModules = require('../../config/legacy-modules');

Page({
  data: {
    autosize: {
      minHeight: 100
    },
    pageHeight: 0,
    banner: [],
    entryGroups: [{ key: 'main', entries: [
      {
        key: 'suggests',
        url: '/pages/suggests/sub/index',
        icon: '/static/images/up.png',
        vanIcon: 'chart-trending-o',
        name: '改良改善'
      },
      {
        key: 'mall',
        url: '/pages/mall/index/index',
        icon: '/static/images/points-mall.png',
        vanIcon: 'shop-o',
        name: '积分商城'
      },
      {
        key: 'production_warehouse',
        url: '/pages/production/hub/index',
        icon: '/static/images/work_order.png',
        vanIcon: 'apps-o',
        name: '生产仓储',
        sub: '工单·仓库·发货·统计',
        badge: '整合入口',
        highlight: true
      },
      {
        key: 'report',
        url: '/pages/my/report/index/index',
        icon: '/static/images/todo.png',
        vanIcon: 'edit',
        name: '汇报中心'
      },
      {
        key: 'needs',
        url: '/pages/my/needs/needs',
        icon: '/static/images/needs.png',
        vanIcon: 'contact',
        name: '客户需求单'
      }
    ] }, { key: 'legacy', title: '旧 ERP · 过渡兼容', entries: legacyModules.filter(item => item.enabled) }]
  },
  onLoad: function () {
    this.getIndexData();
  },
  onShow: function () {
    var userInfo = wx.getStorageSync('userInfo');
    this.setData({
      userInfo: userInfo
    });
    if (typeof this.getTabBar === 'function' && this.getTabBar()) {
      this.getTabBar().setData({
        active: 0
      });
    }
  },
  onReady: function () {},
  onHide: function () {},
  getIndexData: function () {
    let that = this;
    util.request(api.IndexUrlHome, {}, 'POST', 'application/x-www-form-urlencoded', 0, { loading: false, timeout: 15000 }).then(function (res) {
      if (res && res.code && res.data && Array.isArray(res.data.banner)) {
        that.setData({ banner: res.data.banner });
      }
    }).catch(function () {});
  },
  jumpUrl: function (event) {
    var info = event.currentTarget.dataset || {};
    var item = this.data.entryGroups.reduce((rows, group) => rows.concat(group.entries), []).find(row => row.key === info.key);
    if (!item) return;
    var userInfo = wx.getStorageSync('userInfo') || {};

    // 新 ERP 入口只由生产仓储页检查新会话，不受旧 ERP 登录或首页请求影响。
    if (item.key === 'production_warehouse') {
      wx.navigateTo({
        url: '/pages/production/hub/index'
      });
      return;
    }
    if (item.key === 'suggests') {
      wx.navigateTo({
        url: '/pages/suggests/sub/index'
      });
      return;
    }
    if (item.key === 'mall') {
      wx.switchTab({
        url: '/pages/mall/index/index'
      });
      return;
    }
    if (!userInfo.user_id) {
      util.BadgePopup('unified');
      return;
    }
    if (item.url) {
      wx.navigateTo({
        url: item.url
      });
      return;
    }
    wx.navigateTo({
      url: '/pages/ucenter/help/help'
    });
  }
});
