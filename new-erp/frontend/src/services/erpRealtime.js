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

// Pusher 的 ws 策略会按 forceTLS 自动发起 wss。仅启用名为 wss 的备用策略会跳过主连接。
function connect (token) {
  const secure = window.location.protocol === 'https:'
  const hostname = window.location.hostname
  const host = process.env.VUE_APP_REVERB_HOST || (hostname === 'localhost' ? '127.0.0.1' : hostname)
  const port = Number(process.env.VUE_APP_REVERB_PORT || 8083)
  const echo = new Echo({
    broadcaster: 'reverb',
    Pusher,
    key: process.env.VUE_APP_REVERB_APP_KEY || 'erp-local-key-20260820',
    wsHost: host,
    wsPort: port,
    wssPort: port,
    forceTLS: secure,
    enabledTransports: ['ws'],
    disableStats: true,
    withoutInterceptors: true,
    ...(token && {
      authEndpoint: (process.env.VUE_APP_BASE_API || '/api').replace(/\/$/, '') + '/broadcasting/auth',
      auth: { headers: { Authorization: 'Bearer ' + token } }
    })
  })
  const connection = echo.connector.pusher.connection
  const client = { echo, token, channels: new Map(), pendingLeaves: new Map(), connection }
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
    const endpoint = (secure ? 'wss://' : 'ws://') + host + ':' + port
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
    if (privateClient && privateClient.token !== token) disconnectRealtime()
    if (!token) return noop
    if (!privateClient) privateClient = connect(token)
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
