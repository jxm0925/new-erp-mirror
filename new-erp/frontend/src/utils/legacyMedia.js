const legacyMediaOrigin = (process.env.VUE_APP_LEGACY_MEDIA_ORIGIN || 'https://media.sdjiantan.com').replace(/\/$/, '')

/**
 * Old master data stores an object key such as /uploads/YYYYMMDD/file.jpg.
 * Runtime pages only read the new ERP database; this helper merely renders
 * the already-imported key through the legacy CDN and never triggers a sync.
 */
export function legacyMediaUrl (path) {
  const value = String(path || '').trim()
  if (!value) return ''
  if (/^https?:\/\//i.test(value)) return value
  return `${legacyMediaOrigin}/${value.replace(/^\/+/, '')}`
}

export function ossImageThumbUrl (path, options = {}) {
  const source = legacyMediaUrl(path)
  if (!source) return ''
  const value = String(path || '').trim()
  // 历史 uploads 对象键仍走 CDN；本地资源及临时预览不能被改写为 OSS 地址。
  if (!/^https?:\/\//i.test(value) && !/^\/?uploads\//i.test(value)) return value
  let url
  try { url = new URL(source) } catch (_) { return source }
  if (!['http:', 'https:'].includes(url.protocol)) return source
  let originHostname = ''
  try { originHostname = new URL(legacyMediaOrigin).hostname } catch (_) { /* 相对媒体源不参与域名白名单。 */ }
  if (url.hostname !== 'media.sdjiantan.com' && url.hostname !== originHostname && !url.hostname.endsWith('.aliyuncs.com')) return source
  if (!/\.(?:jpe?g|png|webp|bmp)$/i.test(url.pathname)) return source
  const protectedKeys = ['x-oss-process', 'ossaccesskeyid', 'signature', 'x-oss-signature']
  if (Array.from(url.searchParams.keys()).some(key => protectedKeys.includes(key.toLowerCase()))) return source
  const width = Number(options.width)
  const quality = Number(options.quality)
  const w = Number.isFinite(width) && width > 0 ? Math.max(1, Math.round(width)) : 160
  const q = Number.isFinite(quality) && quality > 0 ? Math.min(100, Math.max(1, Math.round(quality))) : 80
  url.searchParams.set('x-oss-process', `image/auto-orient,1/resize,m_lfit,w_${w},limit_1/quality,q_${q}`)
  return url.toString()
}
