<template>
  <div class="stream-status" :class="{ online: status && status.connected }" role="status">
    <div class="stream-summary">
      <strong v-if="status && status.connected">Stream 实时推送已连接 · 提交即秒级同步</strong>
      <strong v-else>Stream 长连接未运行 · 请启动 <code>php artisan erp:dingtalk:stream</code>，当前仍支持手动补拉</strong>
      <span>最近收到事件 {{ (status && status.last_event_at) || '暂无记录' }}</span>
    </div>
    <slot />
  </div>
</template>

<script>
export default {
  name: 'DingTalkStreamStatus',
  props: { status: Object }
}
</script>

<style scoped>
.stream-status {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 14px;
  padding: 11px 14px;
  border-radius: 9px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
  font-size: 13px;
  line-height: 1.6;
}
.stream-status, .stream-status > * {
  box-sizing: border-box;
  min-width: 0;
  overflow-wrap: anywhere;
}
.stream-status.online {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.stream-summary {
  flex: 1 1 340px;
  padding-left: 16px;
  position: relative;
}
.stream-summary::before {
  position: absolute;
  content: '';
  width: 8px;
  height: 8px;
  top: 6px;
  left: 0;
  background: #e88a16;
  border-radius: 50%;
}
.online .stream-summary::before {
  background: #008b4b;
}
.stream-summary span {
  display: block;
  font-size: 12px;
}
</style>
