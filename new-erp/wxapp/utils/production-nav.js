const WORK_ORDER = 'pages/production/work-order/index';
const TASK = 'pages/production/task/index';

function open(route, rawId, lane, replace = false) {
  const id = Number(rawId);
  if (!Number.isSafeInteger(id) || id <= 0) return;
  // 扫码未指定产线时保留服务端自动选择返工线的能力。
  const url = '/' + route + '?id=' + id + (lane ? '&lane=' + lane : '');
  if (replace) return wx.redirectTo({ url });
  const pages = getCurrentPages();
  const top = pages.length - 1;
  for (let i = top; i >= 0; i--) {
    const page = pages[i];
    if (page.route !== route || Number(page.data?.id || page.options?.id) !== id) continue;
    // 正常线和返工线共用工序 ID，页内切线后以实时 lane 为准。
    const currentLane = page.data?.lane || page.options?.lane || 'normal';
    if (route === TASK && currentLane !== (lane || 'normal')) continue;
    if (i !== top) wx.navigateBack({ delta: top - i });
    return;
  }

  const from = pages[top];
  // 深栈中来回切换工序时，两个方向都替换当前页，否则每次重新打开工单仍会增加一层。
  const sameOrder = from?.route === TASK && route === WORK_ORDER && Number(from.data?.task?.work_order?.id) === id;
  const switchingTask = route === TASK && (from?.route === WORK_ORDER || from?.route === TASK);
  if (pages.length >= 10 || (pages.length >= 7 && (sameOrder || switchingTask))) {
    wx.redirectTo({ url });
  } else {
    wx.navigateTo({ url });
  }
}

function openTask(id, lane, { replace = false } = {}) {
  open(TASK, id, lane === 'rework' || lane === 'normal' ? lane : '', replace);
}

function openWorkOrder(id) {
  open(WORK_ORDER, id);
}

module.exports = { openWorkOrder, openTask };
