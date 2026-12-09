// pages/my/index/index.js
var util = require('../../../utils/util.js');
var api = require('../../../config/api.js');
var erpAuth = require('../../../services/erp-auth.js');
import Notify from '@vant/weapp/notify/notify';

Page({
  /**
   * 页面的初始数据
   */
  data: {
    userInfo: {
      is_login: 0
    },
    score: 0,
    erpLoggedIn: false,
    erpUser: null,
    logoutBusy: false
  },

  /**
   * 生命周期函数--监听页面加载
   */
  onLoad(options) {},

  /**
   * 生命周期函数--监听页面初次渲染完成
   */
  onReady() {},

  /**
   * 生命周期函数--监听页面显示
   */
  onShow() {
    var userInfo = wx.getStorageSync('userInfo') || { is_login: 0 };
    const erpLoggedIn = Boolean(wx.getStorageSync('erp_token'));
    this.setData({
      userInfo: userInfo,
      erpUser: erpLoggedIn ? wx.getStorageSync('erp_user') || null : null,
      erpLoggedIn
    });
    if (userInfo && userInfo.is_login) {
      this.getAdminInfo();
    }
    if (typeof this.getTabBar === 'function' && this.getTabBar()) {
      this.getTabBar().setData({
        active: 2
      });
    }
  },

  closeTank() {
    if (!this.data.userInfo.is_login && !this.data.erpLoggedIn) {
      util.BadgePopup();
    }
  },

  getAdminInfo() {
    var that = this;
    const token = wx.getStorageSync('token');
    util.request(api.getAdminInfo, {}, 'POST', 'application/x-www-form-urlencoded', 0, { loading: false, timeout: 15000 }).then(function (res) {
      if (token !== wx.getStorageSync('token')) return;
      if (res && res.data) {
        that.setData({
          score: res.data.score || 0
        });
      }
    }).catch(() => {
      if (token === wx.getStorageSync('token')) Notify({ type: 'warning', message: '旧 ERP 个人信息暂不可用，新 ERP 作业不受影响' });
    });
  },

  loginPop() {
    util.BadgePopup();
  },

  /**
   * 页面通用快捷跳转
   */
  navTo(e) {
    const url = e.currentTarget.dataset.url;
    const needAuth = e.currentTarget.dataset.auth;
    const isTab = e.currentTarget.dataset.tab;

    const loggedIn = needAuth === 'production' ? this.data.erpLoggedIn : this.data.userInfo.is_login;
    if (needAuth && !loggedIn) {
      util.BadgePopup(needAuth === 'production' ? 'production' : 'unified');
      return;
    }
    if (!url) return;

    if (isTab) {
      wx.switchTab({ url: url });
    } else {
      wx.navigateTo({ url: url });
    }
  },

  /**
   * 生命周期函数--监听页面隐藏
   */
  onHide() {},

  /**
   * 生命周期函数--监听页面卸载
   */
  onUnload() {},

  /**
   * 页面相关事件处理函数--监听用户下拉动作
   */
  onPullDownRefresh() {
    if (this.data.userInfo && this.data.userInfo.is_login) {
      this.getAdminInfo();
    }
    wx.stopPullDownRefresh();
  },

  /**
   * 页面上拉触底事件的处理函数
   */
  onReachBottom() {},

  /**
   * 用户点击右上角分享
   */
  onShareAppMessage() {},

  suggestManage() {
    if (!this.data.userInfo.is_login) {
      util.BadgePopup();
      return;
    }
    util.request(api.CheckAccess).catch(() => {});
    wx.navigateTo({
      url: '/pages/suggests/manage/index'
    });
  },

  chooseLogout() {
    if (this.data.logoutBusy) return;
    const scopes = this.data.erpLoggedIn ? [false, true] : [true];
    wx.showActionSheet({
      itemList: scopes.map(all => all ? '退出全部（清理两套本机会话）' : '仅退出新 ERP（保留旧 ERP）'),
      success: result => this.endSession(scopes[result.tapIndex]),
    });
  },

  logoutAll() {
    return this.endSession(true);
  },

  endSession(all) {
    if (this.data.logoutBusy) return;
    this.setData({ logoutBusy: true });
    const logout = all ? erpAuth.logoutAll() : erpAuth.logout();
    this.setData({
      userInfo: wx.getStorageSync('userInfo') || { is_login: 0 },
      erpUser: null, erpLoggedIn: false,
      score: all ? 0 : this.data.score,
    });
    return logout.then(() => Notify({ type: 'success', message: all ? '已清理全部本机会话' : '已退出新 ERP，旧 ERP 会话保留' }))
      .finally(() => this.setData({ logoutBusy: false }));
  }
});
