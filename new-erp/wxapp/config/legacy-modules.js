// 过渡兼容入口默认保留。仅在确认旧业务下线后关闭对应 enabled，不删除旧页面。
module.exports = [
  {
    key: 'legacy_work',
    enabled: true,
    url: '/pages/work/index/index',
    vanIcon: '/static/images/work_order.png',
    name: '旧工单',
    badge: '过渡兼容',
    sub: '使用旧 ERP 会话',
  },
  {
    key: 'legacy_stock',
    enabled: true,
    url: '/pages/stock/stockin/stockin',
    vanIcon: '/static/images/outin.png',
    name: '旧出入库',
    badge: '过渡兼容',
    sub: '使用旧 ERP 会话',
  },
];
