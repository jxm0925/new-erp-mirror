import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

export function connectAssemblyDisplay(onEvent, onState) {
  const secure = window.location.protocol === 'https:'
  const host = ['localhost', '127.0.0.1'].includes(window.location.hostname) ? '127.0.0.1' : window.location.hostname
  const client = new Pusher(process.env.VUE_APP_REVERB_APP_KEY || 'erp-local-key-20260820', {
    wsHost: host,
    wsPort: Number(process.env.VUE_APP_REVERB_PORT || 8083),
    wssPort: Number(process.env.VUE_APP_REVERB_PORT || 8083),
    forceTLS: secure,
    enabledTransports: secure ? ['wss'] : ['ws'],
    cluster: process.env.VUE_APP_REVERB_CLUSTER || 'mt1',
    disableStats: true
  })
  const connection = client.connection
  // 传输层的 error 也可能只是一次重试。以连接状态和实际订阅回执区分重连与终止。
  const changed = ({ current }) => onState(['initialized', 'connected'].includes(current) ? 'connecting' : current)
  const retrying = () => onState('unavailable')
  let echo
  const stop = () => {
    connection.unbind('state_change', changed)
    connection.unbind('connecting_in', retrying)
    try {
      if (echo) echo.leave('assembly-display')
    } finally {
      client.disconnect()
    }
  }
  try {
    echo = new Echo({ broadcaster: 'reverb', client })
    connection.bind('state_change', changed)
    connection.bind('connecting_in', retrying)
    changed({ current: connection.state })
    echo.channel('assembly-display')
      .listen('.assembly-display.changed', onEvent)
      .subscribed(() => onState('connected'))
      .error(() => onState('failed'))
    return stop
  } catch (error) {
    // Echo 或订阅初始化失败时也要断开已创建的连接，防止手动重连后收到两份通知。
    stop()
    throw error
  }
}
