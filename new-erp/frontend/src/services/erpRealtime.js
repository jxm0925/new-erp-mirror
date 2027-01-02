import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

const noop = () => {}
const observers = new Set()
let privateClient = null
let publicClient = null
let state = 'disconnected'

export function getRealtimeState () {
  return state
}

export function onRealtimeStateChange (callback) {
  observers.add(callback)
  return () => observers.delete(callback)
}

function setState (value) {
  if (state === value) return
  state = value
  observers.forEach(cb => cb(value))
}

function resolvePort (secure, hostname) {
  const configured = (process.env.VUE_APP_REVERB_PORT || '').trim()
  const port = Number(configured)
  if (/^\d+$/.test(configured) && port > 0 && port <= 65535) return port

  // HTTPS 由站点反代终止 TLS，不能把浏览器直连到 Reverb 的明文监听端口。
  if (secure) return Number(window.location.port) || 443
  const local = hostname === 'localhost' || hostname === '127.0.0.1'
  if (local || ['8081', '8080', '5173'].includes(window.location.port)) return 8083
  return Number(window.location.port) || 80
}

function resolveRuntimeConfig () {
  let stored
  try {
    stored = JSON.parse(localStorage.getItem('erp_me') || '{}')
  } catch {
    // 公开大屏或旧会话没有可用配置时，仍可使用构建时的连接参数。
    stored = {}
  }
  const text = value => typeof value === 'string' ? value.trim() : ''
  const key = text(stored?.realtime_key) || text(process.env.VUE_APP_REVERB_APP_KEY) || 'erp-local-key-20260820'
  const path = (text(stored?.realtime_path) || text(process.env.VUE_APP_REVERB_PATH)).replace(/^\/+|\/+$/g, '')
  return { key, wsPath: path ? '/' + path : '' }
}

function connect (token, { key, wsPath } = resolveRuntimeConfig()) {
  const secure = window.location.protocol === 'https:'
  const hostname = window.location.hostname
  const host = process.env.VUE_APP_REVERB_HOST || (!secure && hostname === 'localhost' ? '127.0.0.1' : hostname)
  const port = resolvePort(secure, hostname)
  const echo = new Echo({
    broadcaster: 'reverb',
    Pusher,
    key,
    wsPath,
    wsHost: host,
    wsPort: port,
    wssPort: port,
    forceTLS: secure,
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
    withoutInterceptors: true,
    ...(token && {
      authEndpoint: (process.env.VUE_APP_BASE_API || '/api').replace(/\/$/, '') + '/broadcasting/auth',
      auth: { headers: { Authorization: 'Bearer ' + token } }
    })
  })
  const connection = echo.connector.pusher.connection
  const client = { echo, token, key, wsPath, channels: new Map(), pendingLeaves: new Map(), connection }
  client.changed = ({ current }) => {
    if (client.closed) return
    const value = ['connected', 'connecting', 'initialized'].includes(current) ? 'connecting'
      : current === 'disconnected' ? current : 'unavailable'
    client.channels.forEach(channel => changeChannel(client, channel, value))
  }
  client.retry = () => client.changed({ current: 'unavailable' })
  connection.bind('state_change', client.changed)
  connection.bind('connecting_in', client.retry)
  if (token) {
    const isDefaultPort = port === (secure ? 443 : 80)
    const endpoint = (secure ? 'wss://' : 'ws://') + host + (isDefaultPort ? '' : ':' + port) + wsPath
    window.Echo = echo
    window.__erpRealtime = {
      endpoint,
      get subscribedChannels () { return [...client.channels.keys()] },
      get state () { return getRealtimeState() }
    }
    window.__erpInventoryAlertRealtime = {
      endpoint, channel: 'private-inventory-alerts', event: '.inventory.alert.changed',
      get state () { return getRealtimeState() }
    }
  }
  return client
}

function changeChannel (client, channel, value) {
  if (client.closed || client.channels.get(channel.name) !== channel) return
  channel.state = value
  channel.listeners.forEach(listener => listener.onState?.(value))
  // 传输层已连接时私有频道仍可能鉴权失败，此时必须继续 HTTP 兜底。
  if (client.token) updatePrivateState(client)
}

function updatePrivateState (client) {
  const channels = [...client.channels.values()]
  const pending = channels.find(entry => entry.state !== 'connected')
  setState(pending ? pending.state : 'connected')
}

// Pusher 重连会重新订阅注册表中的频道。断线时只清本地记录，不发送退订帧。
function forgetChannel (connector, name) {
  connector.pusher.channels.remove(name)?.unbind()
  delete connector.channels[name]
}

function close (client) {
  client.closed = true
  client.connection.unbind('state_change', client.changed)
  client.connection.unbind('connecting_in', client.retry)
  client.channels.clear()
  client.pendingLeaves.clear()
  if (client.connection.state !== 'disconnected') client.echo.disconnect()
  const { connector } = client.echo
  Object.keys(connector.channels).forEach(name => forgetChannel(connector, name))
}

function listen (client, name, event, callback, onState) {
  let channel = client.channels.get(name)
  if (client.pendingLeaves.has(name)) {
    channel = client.pendingLeaves.get(name)
    client.pendingLeaves.delete(name)
    client.channels.set(name, channel)
    if (client.token) updatePrivateState(client)
  }
  if (!channel) {
    const stream = client.token ? client.echo.private(name) : client.echo.channel(name)
    const initial = client.connection.state === 'unavailable' ? 'unavailable' : 'connecting'
    channel = { name, stream, listeners: new Set(), state: initial }
    client.channels.set(name, channel)
    stream.subscribed(() => changeChannel(client, channel, 'connected'))
      .error(() => changeChannel(client, channel, 'unavailable'))
    changeChannel(client, channel, initial)
  }
  const handler = payload => {
    if (!client.closed && channel.listeners.has(listener)) callback(payload)
  }
  const listener = { onState }
  channel.listeners.add(listener)
  channel.stream.listen(event, handler)
  onState?.(channel.state)

  return () => {
    if (client.closed || !channel.listeners.delete(listener)) return
    channel.stream.stopListening(event, handler)
    if (channel.listeners.size) return
    client.channels.delete(name)
    if (!client.channels.size) {
      if (client.token) disconnectRealtime()
      else {
        close(client)
        publicClient = null
      }
      return
    }

    // Pusher 延迟到定时器中发送帧。等同一轮路由卸载结束，整连接关闭或同名重订时跳过退订。
    client.pendingLeaves.set(name, channel)
    Promise.resolve().then(() => {
      if (client.closed || !client.pendingLeaves.delete(name)) return
      const { connection, echo } = client
      const streamName = channel.stream.name
      if (connection.state === 'connected' && connection.connection?.transport?.socket?.readyState === 1) {
        channel.stream.subscription.unbind()
        echo.leaveChannel(streamName)
      } else {
        forgetChannel(echo.connector, streamName)
      }
    })
    if (client.token) updatePrivateState(client)
  }
}

export function subscribePrivate (channel, event, callback) {
  if (typeof callback !== 'function') return noop
  try {
    const token = localStorage.getItem('erp_token')
    const config = resolveRuntimeConfig()
    if (privateClient && (
      privateClient.token !== token || privateClient.key !== config.key || privateClient.wsPath !== config.wsPath
    )) {
      disconnectRealtime()
    }
    if (!token) return noop
    if (!privateClient) privateClient = connect(token, config)
    return listen(privateClient, channel, event, callback)
  } catch {
    setState('unavailable')
    return noop
  }
}

export function subscribePublic (channel, event, callback, onState) {
  if (typeof callback !== 'function') return noop
  try {
    if (!publicClient) publicClient = connect(null)
    return listen(publicClient, channel, event, callback, onState)
  } catch {
    onState?.('disconnected')
    return noop
  }
}

export function connectInventoryAlerts (callback) {
  return subscribePrivate('inventory-alerts', '.inventory.alert.changed', callback)
}

export function connectApprovalTasks (userId, callback) {
  return userId ? subscribePrivate('approval-user.' + userId, '.approval.task.changed', callback) : noop
}

export function subscribeUserNotifications (userId, { onPushed, onResolved }) {
  if (!userId) return noop
  const channel = 'erp-user.' + userId
  const pushed = subscribePrivate(channel, '.erp.notification.pushed', onPushed)
  const resolved = subscribePrivate(channel, '.erp.notification.resolved', onResolved)
  return () => { pushed(); resolved() }
}

export function subscribeTopic (topic, event, callback) {
  return subscribePrivate('erp-topic.' + topic, '.erp.topic.event', payload => {
    if (!event || event === '.erp.topic.event' || event === 'erp.topic.event') callback(payload)
    else if (payload.type === event) callback(payload.data)
  })
}

export function subscribeScreenNotices (screenKey, { onPushed, onResolved }, onState) {
  const channel = 'erp-screen.' + screenKey
  const pushed = subscribePublic(channel, '.erp.screen.notice.pushed', onPushed, onState)
  const resolved = subscribePublic(channel, '.erp.screen.notice.resolved', onResolved, onPushed ? null : onState)
  return () => { pushed(); resolved() }
}

// 退出登录只清理登录态连接。公开页可同时订阅订单变化和生产告警，最后一个监听解绑时才断开。
export function disconnectRealtime () {
  if (privateClient) close(privateClient)
  privateClient = null
  setState('disconnected')
  if (typeof window !== 'undefined') {
    window.Echo = undefined
    window.__erpRealtime = undefined
    window.__erpInventoryAlertRealtime = undefined
  }
}
