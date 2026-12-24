<template>
  <section v-if="notices.length" class="screen-notices" aria-label="实时生产告警">
    <header class="notice-heading">
      <strong aria-live="polite">⚡ 实时生产告警 ({{ notices.length }}) · 一对多同步</strong>
      <div class="notice-actions">
        <button
          type="button"
          class="replay"
          :disabled="!canReplay"
          :title="soundEnabled ? '重播当前告警' : '请先开启语音'"
          @click="replay"
        >
          <i class="el-icon-microphone" /> 重播语音
        </button>
        <button type="button" class="show-all" @click="page = 1; visible = true">
          全部告警 ({{ notices.length }}) <i class="el-icon-arrow-right" />
        </button>
      </div>
    </header>
    <div class="notice-track">
      <button
        v-for="notice in notices"
        :key="notice.dedup_key"
        type="button"
        class="notice-card"
        :class="notice.level"
        @click="select(notice)"
      >
        <span class="notice-identity">
          <b>{{ notice.badge_label }}</b>
          <strong>{{ notice.sales_order_no || notice.work_order_no }}</strong>
        </span>
        <strong class="notice-name">{{ notice.product_name || notice.title }}</strong>
        <span class="notice-description">
          <span>{{ reason(notice) }}</span>
          <time :datetime="notice.notified_at">{{ relativeTime(notice.notified_at) }}</time>
        </span>
      </button>
    </div>

    <el-dialog
      :visible.sync="visible"
      append-to-body
      width="min(920px, calc(100vw - 48px))"
      top="6vh"
      class="screen-notice-dialog"
      :title="'全部生产告警 (' + notices.length + ')'"
    >
      <button
        v-for="notice in pageNotices"
        :key="notice.dedup_key"
        type="button"
        class="notice-card"
        :class="notice.level"
        @click="select(notice)"
      >
        <span class="notice-identity">
          <b>{{ notice.badge_label }}</b>
          <strong>{{ [notice.sales_order_no, notice.work_order_no, notice.product_name].filter(Boolean).join(' · ') || notice.title }}</strong>
          <time :datetime="notice.notified_at">{{ relativeTime(notice.notified_at) }}</time>
        </span>
        <span class="notice-description">{{ reason(notice) }}</span>
      </button>
      <el-pagination
        slot="footer"
        background
        layout="prev, pager, next"
        :current-page="page"
        :page-size="pageSize"
        :total="notices.length"
        :pager-count="5"
        @current-change="page = $event"
      />
    </el-dialog>
  </section>
</template>

<script>
import { getScreenNotices } from '@/api/erp/notifications'
import { subscribeScreenNotices } from '@/services/erpRealtime'

const POLL_MS = 60000

export default {
  name: 'ScreenNoticeBar',
  props: {
    screenKey: { type: String, default: 'assembly-display' },
    soundEnabled: Boolean
  },
  data() {
    return {
      notices: [],
      visible: false,
      page: 1,
      pageSize: 10,
      now: Date.now()
    }
  },
  computed: {
    pageNotices() {
      const start = (this.page - 1) * this.pageSize
      return this.notices.slice(start, start + this.pageSize)
    },
    canReplay() {
      return this.soundEnabled && this.notices.some(notice => notice.speech_text) &&
        Boolean(window.speechSynthesis && window.SpeechSynthesisUtterance)
    }
  },
  watch: {
    screenKey() {
      this.disconnect()
      this.connect()
    },
    soundEnabled(enabled) {
      if (!enabled) this.voiceQueue = []
    }
  },
  mounted() {
    this.session = 0
    this.connect()
  },
  beforeDestroy() {
    this.disconnect()
  },
  methods: {
    connect() {
      const session = ++this.session
      this.revision = 0
      this.connected = false
      this.voiceQueue = []
      this.refresh()
      this.timer = window.setInterval(() => this.refresh(), POLL_MS)
      this.unsubscribe = subscribeScreenNotices(this.screenKey, {
        onPushed: notice => {
          if (session === this.session) this.pushed(notice)
        },
        onResolved: notice => {
          if (session === this.session) this.resolved(notice)
        }
      }, state => {
        // 每次重新订阅成功后补齐断线期间的变化，历史告警不重复播报。
        if (session !== this.session) return
        if (!this.connected && state === 'connected') {
          this.revision += 1
          this.refresh()
        }
        this.connected = state === 'connected'
      })
    },
    disconnect() {
      this.session += 1
      window.clearInterval(this.timer)
      if (this.unsubscribe) this.unsubscribe()
      this.unsubscribe = null
      this.refreshing = false
      this.visible = false
      this.notices = []
      this.voiceQueue = []
      this.speaking = false
    },
    async refresh() {
      if (this.refreshing) return
      const session = this.session
      const revision = this.revision
      this.refreshing = true
      this.now = Date.now()
      try {
        const rows = await getScreenNotices(this.screenKey)
        if (session !== this.session || revision !== this.revision || !Array.isArray(rows)) return
        const changed = rows.length !== this.notices.length || rows.some((row, index) => {
          const old = this.notices[index]
          return old.dedup_key !== row.dedup_key || old.notified_at !== row.notified_at || old.content !== row.content
        })
        this.replaceNotices(rows)
        if (changed) this.$emit('notice-changed')
      } catch {
        // 请求失败保留上次有效告警，不能将断网误判为全部消警。
      } finally {
        if (session === this.session) {
          this.refreshing = false
          // 拉取期间收到推送时，旧响应可能复活已消警的工单。重新对齐，避免漏掉初始列表。
          if (revision !== this.revision) this.refresh()
        }
      }
    },
    replaceNotices(rows) {
      this.notices = rows
      this.page = Math.min(this.page, Math.ceil(rows.length / this.pageSize)) || 1
      if (!rows.length) this.visible = false
    },
    pushed(notice) {
      if (!notice || !notice.dedup_key) return
      const existing = this.notices.find(row => row.dedup_key === notice.dedup_key)
      if (existing && (Date.parse(existing.notified_at) > Date.parse(notice.notified_at) ||
        (existing.notified_at === notice.notified_at && existing.title === notice.title && existing.content === notice.content))) return
      this.revision += 1
      this.now = Date.now()
      this.replaceNotices([notice, ...this.notices.filter(row => row !== existing)])
      this.$emit('notice-changed', notice.business_id)
      if (this.soundEnabled && notice.speech_text) this.enqueue([notice.dedup_key])
    },
    resolved(notice) {
      if (!notice || !notice.dedup_key) return
      // 即使首次拉取还没结束也必须使请求失效，避免迟到的快照盖过实时消警。
      this.revision += 1
      this.replaceNotices(this.notices.filter(row => row.dedup_key !== notice.dedup_key ||
        Date.parse(row.notified_at) > Date.parse(notice.resolved_at)))
      this.$emit('notice-changed', notice.business_id)
    },
    select(notice) {
      this.visible = false
      this.$emit('select-work-order', notice.business_id)
    },
    reason(notice) {
      const prefix = { production_block: '停在计划：', production_pause: '暂停：' }
      return (prefix[notice.category] || '') + notice.content
    },
    relativeTime(value) {
      const minutes = Math.floor((this.now - Date.parse(value)) / 60000)
      if (!Number.isFinite(minutes)) return '—'
      if (minutes < 1) return '刚刚'
      if (minutes < 60) return minutes + '分钟前'
      if (minutes < 1440) return Math.floor(minutes / 60) + '小时前'
      return Math.floor(minutes / 1440) + '天前'
    },
    replay() {
      this.enqueue(this.notices.map(notice => notice.dedup_key))
    },
    enqueue(keys) {
      if (!this.canReplay) return
      // 只排队键值，轮到时再取当前原因，已消警的跳过。不可取消全局队列中其他业务的语音。
      this.voiceQueue = [...new Set([...this.voiceQueue, ...keys])]
      if (this.speaking) return
      let notice
      while (this.voiceQueue.length && !notice) {
        const key = this.voiceQueue.shift()
        notice = this.notices.find(row => row.dedup_key === key && row.speech_text)
      }
      if (!notice) return
      const session = this.session
      try {
        const utterance = new window.SpeechSynthesisUtterance(notice.speech_text)
        utterance.lang = 'zh-CN'
        utterance.onend = utterance.onerror = () => {
          if (session !== this.session) return
          this.speaking = false
          if (this.voiceQueue.length) this.enqueue([])
        }
        this.speaking = true
        window.speechSynthesis.speak(utterance)
      } catch {
        this.speaking = false
        this.voiceQueue = []
      }
    }
  }
}
</script>

<style scoped>
.screen-notices {
  width: min(1680px, calc(100% - 40px));
  margin: 20px auto 0;
  padding: 16px 18px;
  border: 1px solid #fecaca;
  border-left: 5px solid #dc4747;
  border-radius: 9px;
  background: #fef2f2;
}

.screen-notices,
.screen-notices *,
.screen-notice-dialog * {
  box-sizing: border-box;
  min-width: 0;
}

.notice-heading,
.notice-actions,
.notice-identity,
.notice-description {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 10px;
}

.notice-heading {
  justify-content: space-between;
  margin-bottom: 12px;
}

.notice-heading strong,
.notice-identity b {
  border-radius: 16px;
  background: #cb3333;
  color: #fff;
  font-size: 14px;
  font-weight: 600;
  padding: 4px 12px;
}

.notice-actions button {
  background: transparent;
  color: #475569;
  font-size: 13px;
  border: 0;
  cursor: pointer;
  padding: 5px 0 5px 8px;
}

.notice-actions .replay {
  color: #1e293b;
  background: #fff;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  padding: 5px 12px;
  font-weight: 600;
}

.notice-actions :disabled {
  opacity: .6;
  cursor: not-allowed;
}

.notice-actions button:enabled:hover {
  color: #00763f;
}

.notice-track {
  display: flex;
  gap: 14px;
  overflow-x: auto;
  scroll-snap-type: x proximity;
}

.notice-card {
  box-sizing: border-box;
  flex: 0 0 min(380px, calc((100% - 14px) / 2));
  scroll-snap-align: start;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 12px 14px;
  border: 1px solid #f2adad;
  border-radius: 9px;
  background: #fff;
  text-align: left;
  color: #0f172a;
  font-size: 14px;
  line-height: 1.45;
  overflow-wrap: anywhere;
  cursor: pointer;
}

.notice-card.warning {
  border-color: #fcd082;
}

.notice-card:hover,
.notice-card:focus-visible {
  border-color: #008b4b;
}

.notice-identity,
.notice-description {
  width: 100%;
}

.notice-identity b {
  background: #dc4747;
  padding: 3px 9px;
  font-size: 12px;
}

.warning .notice-identity b {
  background: #c36509;
}

.notice-description {
  color: #b42323;
  white-space: pre-wrap;
  font-size: 13px;
  align-items: flex-end;
  flex-wrap: nowrap;
}

.warning .notice-description {
  color: #92400e;
}

.notice-card time {
  flex: none;
  color: #64748b;
  font-size: 11px;
  margin-left: auto;
}

.screen-notice-dialog ::v-deep .el-dialog {
  display: flex;
  flex-direction: column;
  max-height: 85vh;
}

.screen-notice-dialog ::v-deep .el-dialog__body {
  overflow-y: auto;
  padding: 8px 20px;
}

.screen-notice-dialog .notice-card {
  width: 100%;
  margin-bottom: 10px;
}

.screen-notice-dialog ::v-deep .el-dialog__close:hover,
.screen-notice-dialog ::v-deep .el-pager li:not(.active):hover {
  color: #008b4b;
}

.screen-notice-dialog ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
  color: #fff;
}

@media (max-width: 780px) {
  .screen-notices {
    padding: 12px;
  }

  .notice-card {
    flex-basis: 100%;
  }

  .notice-description {
    flex-wrap: wrap;
  }
}
</style>
