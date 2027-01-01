// 只在本标签页的下一次路由切换中交接，员工试算、部门习惯及草案不写入 URL 或浏览器持久存储。
let pending
let expiry

export function setAttendanceEntry(path, payload = {}) {
  clearTimeout(expiry)
  pending = { path, payload, login: localStorage.getItem('erp_token') }
  expiry = setTimeout(() => { pending = null }, 30000)
}

export function takeAttendanceEntry(path) {
  if (pending?.path !== path) return null
  const entry = pending
  pending = null
  clearTimeout(expiry)
  return entry.login && entry.login === localStorage.getItem('erp_token') ? entry.payload : null
}
