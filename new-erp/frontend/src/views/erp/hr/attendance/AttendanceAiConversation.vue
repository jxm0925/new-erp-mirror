<template>
  <section class="conversation" @dragover.prevent @drop.prevent="drop">
    <div ref="log" class="log" role="log" aria-live="polite">
      <slot name="context" />
      <article v-for="(message, index) in entries" :key="index" class="bubble" :class="message.role">
        <div v-if="message.steps && message.steps.length" class="att-muted steps">
          <div v-for="(step, i) in message.steps" :key="i"><i class="el-icon-check" /> {{ step }}</div>
        </div>
        <div v-if="message.content" class="copy">{{ message.content }}</div>
        <div v-if="message.urls && message.urls.length" class="thumbs">
          <img v-for="(url, i) in message.urls" :key="url" :src="url" :alt="'已附图片 ' + (i + 1)">
        </div>
        <details v-if="message.summary">
          <summary>查看本轮图片识别摘要</summary>
          <div class="copy">{{ message.summary }}</div>
        </details>
        <ul v-if="message.questions && message.questions.length">
          <li v-for="(question, i) in message.questions" :key="i">{{ question }}</li>
        </ul>
        <div v-for="(suggestion, i) in suggestions(message)" :key="'memory-' + i" class="suggestion">
          <div>
            <template v-if="suggestion.department_name">{{ suggestion.department_name }} · </template>
            {{ suggestion.scope === 'rule' ? '规则' : '排班' }}习惯 · {{ suggestion.content }}
          </div>
          <div v-if="suggestion.reason" class="att-muted">{{ suggestion.reason }}</div>
          <span v-if="suggestion.saved" class="att-chip"><i class="el-icon-check" /> 已记住</span>
          <el-button v-else type="text" size="mini" :disabled="blocked || memory.loading || !!memory.error || suggestion.can_save === false"
            @click="$emit('remember', suggestion)">记住这条习惯</el-button>
        </div>
        <div v-if="index === entries.length - 1 && message.replies && message.replies.length" class="choices">
          <button v-for="(text, i) in message.replies" :key="i" type="button" :disabled="blocked"
            @click="send(text)">{{ text }}</button>
        </div>
      </article>
      <span v-if="pending" class="att-muted" role="status">
        <i class="el-icon-loading" /> {{ pending.urls.length ? 'AI 正在读图并核对安排…' : 'AI 正在思考，按需查询考勤数据…' }}
      </span>
    </div>
    <slot name="notice" />
    <el-input v-model="input" type="textarea" :autosize="{ minRows: 2, maxRows: 4 }" maxlength="4000"
      :placeholder="placeholder" :aria-label="placeholder" :disabled="blocked"
      @paste.native="$refs.attach.paste($event)" @keydown.native.ctrl.enter.prevent="send()" />
    <div class="att-toolbar compose-actions">
      <attendance-image-attach ref="attach" v-model="images" :disabled="blocked" />
      <el-button type="success" size="small" :loading="!!pending" :disabled="blocked || (!input.trim() && !images.length)"
        title="Ctrl + Enter 发送" @click="send()">发送</el-button>
    </div>
  </section>
</template>

<script>
import AttendanceImageAttach from './AttendanceImageAttach.vue'

function assistant(response) {
  const content = response.reply || ''
  return {
    role: 'assistant', content,
    summary: response.recognized_summary,
    steps: response.tool_steps,
    suggestions: response.memory_suggestions,
    questions: (response.pending_questions || []).filter(question => !content.includes(question)),
    replies: response.quick_replies || []
  }
}

export default {
  name: 'AttendanceAiConversation',
  components: { AttendanceImageAttach },
  props: {
    greeting: { type: Object, required: true },
    placeholder: { type: String, required: true },
    request: { type: Function, required: true },
    memory: { type: Object, required: true },
    disabled: Boolean
  },
  data() {
    return { input: '', images: [], messages: [], pending: null }
  },
  computed: {
    blocked() { return this.disabled || !!this.pending },
    entries() {
      const log = [assistant(this.greeting), ...this.messages]
      if (this.pending) log.push(this.pending)
      return log
    }
  },
  beforeDestroy() {
    this.release(this.messages)
    this.images.forEach(image => URL.revokeObjectURL(image.url))
    this.pending = null
  },
  methods: {
    suggestions(message) {
      return (message.suggestions || []).map(item => {
        // 同部门相同内容只保留一条，跨类别重复采纳时展示服务端实际保存的类别。
        const same = !item.department_legacy_id || item.department_legacy_id === this.memory.departmentId
        const saved = (same ? this.memory.items : this.memory.otherSaved || []).find(row =>
          row.content === item.content && (same || row.department_legacy_id === item.department_legacy_id))
        return { ...item, scope: saved?.scope || item.scope, saved: !!saved }
      })
    },
    drop(event) {
      if (!this.blocked) this.$refs.attach.add(Array.from(event.dataTransfer?.files || []))
    },
    release(messages) {
      messages.forEach(message => message.urls?.forEach(url => URL.revokeObjectURL(url)))
    },
    scrollEnd() {
      this.$nextTick(() => {
        const log = this.$refs.log
        if (log) log.scrollTop = log.scrollHeight
      })
    },
    async send(shortcut) {
      if (this.blocked) return
      const content = shortcut || this.input.trim()
      const attachments = this.images
      if (!content && !attachments.length) return
      const user = { role: 'user', content, urls: attachments.map(image => image.url) }
      this.pending = user
      this.scrollEnd()
      // 至多回传 11 轮完整问答和本轮输入。原图仅发一次，后续靠接力摘要或视觉模型的回复续聊。
      const thread = [...this.messages.slice(-22), user].map(item => ({
        role: item.role,
        content: [item.content, ...(item.questions || [])].join('\n').slice(0, 4000) ||
          (item !== user && item.urls?.length ? '（该轮仅上传了图片）' : ''),
        image_context: item.image_context || undefined
      }))
      try {
        const response = await this.request(thread, attachments.map(image => image.file))
        if (!response || !this.pending) return
        user.image_context = response.recognized_summary
        this.images = []
        if (!shortcut) this.input = ''
        this.release(this.messages.splice(0, Math.max(0, this.messages.length - 22)))
        this.messages.push(user, assistant(response))
      } finally {
        this.pending = null
        this.scrollEnd()
      }
    }
  }
}
</script>

<style scoped>
.conversation,
.log {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-height: 0;
}

.conversation {
  overflow-y: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #f8fafc;
  padding: 12px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.conversation > :not(.log) {
  flex-shrink: 0;
}

.log {
  flex: 1;
  min-height: 128px;
  overflow-y: auto;
}

.steps {
  margin-bottom: 6px;
}

.steps i {
  color: #008b4b;
}

.suggestion {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid #e2e8f0;
}

.suggestion .att-chip {
  margin-top: 6px;
}

@media (max-width: 1180px) {
  .log {
    flex: auto;
    max-height: 35vh;
  }
}

.bubble {
  flex: none;
  max-width: 96%;
  align-self: flex-start;
  border-radius: 10px;
  padding: 9px 11px;
  border: 1px solid #e2e8f0;
  background: #fff;
}

.bubble.user {
  align-self: flex-end;
  color: #fff;
  background: #008b4b;
  border-color: #008b4b;
}

.copy {
  white-space: pre-wrap;
}

.thumbs,
.choices {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}

.thumbs img {
  width: 64px;
  height: 56px;
  object-fit: contain;
  border-radius: 6px;
  background: #fff;
}

.bubble summary,
.choices button {
  color: #00763f;
  cursor: pointer;
  font-size: 12px;
  font-weight: 600;
}

.bubble details,
.bubble ul {
  margin: 6px 0 0;
}

.bubble ul {
  padding-left: 18px;
}

.choices button {
  border: 1px solid #bbf7d0;
  background: #f0fdf4;
  border-radius: 16px;
  padding: 5px 10px;
  overflow-wrap: anywhere;
}

.choices button:hover:enabled {
  color: #fff;
  background: #008b4b;
}

.choices button:disabled {
  opacity: .6;
  cursor: default;
}

.compose-actions {
  justify-content: space-between;
  gap: 6px;
}

.compose-actions > .el-button {
  margin-left: auto;
}
</style>
