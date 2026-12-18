const mb = 1024 ** 2
const gb = 1024 ** 3

export function formatStorageQuota(bytes) {
  if (bytes == null) return '—'
  return bytes < gb ? (bytes / mb) + ' MB' : Number((bytes / gb).toFixed(1)) + ' GB'
}

export function formatStorageBytes(bytes) {
  if (bytes == null) return '—'
  const [scale, unit] = bytes >= gb ? [gb, 'GB'] : bytes >= mb ? [mb, 'MB'] : bytes >= 1024 ? [1024, 'KB'] : [1, 'B']
  return Number((bytes / scale).toFixed(2)) + ' ' + unit
}
