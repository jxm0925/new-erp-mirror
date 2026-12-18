<template>
  <el-dialog class="mcp-dialog storage-dialog" append-to-body top="0" width="960px" :visible="true" title="对话附件明细"
    :close-on-click-modal="false" :close-on-press-escape="!pending" :show-close="!pending" @close="$emit('close')">
    <section class="details" :inert="pending ? '' : null">
      <div class="employee-panel">
        <div class="identity">
          <span class="avatar" aria-hidden="true">{{ row.user_name.slice(0, 1) }}</span>
          <div>
            <strong>{{ row.user_name }}</strong>
            <span class="sub-text">#{{ row.user_legacy_id }} · {{ row.username }}</span>
          </div>
        </div>
        <div v-if="summary" class="metrics">
          <div>对话附件<strong>{{ formatStorageBytes(summary.chat_attachment_bytes) }}</strong></div>
          <div>个人知识库<strong>{{ formatStorageBytes(summary.personal_kb_bytes) }}</strong></div>
          <div>总占用 / 当前额度<strong>{{ formatStorageBytes(summary.used_bytes) }} / {{ formatStorageQuota(summary.max_bytes) }}</strong></div>
        </div>
      </div>
      <div class="inline mcp-controls">
        <div class="search-box">
          <i class="el-icon-search" aria-hidden="true"></i>
          <input v-model="keyword" type="search" placeholder="搜索文件名或对话标题" aria-label="搜索文件名或对话标题"
            autocomplete="off" maxlength="160" @input="schedule" @keyup.enter="load(1)">
          <button v-if="keyword" aria-label="清空搜索" @click="keyword = ''; load(1)">×</button>
        </div>
        <div class="segmented" role="group" aria-label="附件类型">
          <button v-for="(label, key) in kinds" :key="key" :class="{ active: kind === key }" :aria-pressed="kind === key"
            @click="kind = key; load(1)">{{ label }}</button>
        </div>
        <div class="segmented" role="group" aria-label="上传时间">
          <button v-for="days in [0, 30, 90]" :key="days" :class="{ active: older === days }" :aria-pressed="older === days"
            @click="older = days; load(1)">{{ days ? days + ' 天前' : '全部时间' }}</button>
        </div>
      </div>
      <div v-if="error" class="inline" role="alert">
        <span class="error-text">{{ error }}</span>
        <button class="btn" @click="load(page)">重新加载</button>
      </div>
      <template v-else>
        <div v-if="feedback" class="feedback" role="status">{{ feedback }}</div>
        <div v-if="loading || !items.length" class="empty" role="status">
          <i :class="loading ? 'el-icon-loading' : 'el-icon-folder-opened'" aria-hidden="true"></i>
          {{ loading ? '正在读取附件明细…' : keyword || kind || older ? '没有符合条件的附件' : '暂无对话附件' }}
        </div>
        <table v-else>
          <thead>
            <tr><th>文件名</th><th>类型</th><th>所属对话</th><th>大小</th><th>上传时间</th><th>操作</th></tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.message_id + '-' + item.attachment_index">
              <td><strong>{{ item.name }}</strong></td>
              <td>
                <span class="badge slate">{{ kinds[item.kind] }}</span>
                <span class="sub-text">{{ (item.type || '').toUpperCase() }}</span>
              </td>
              <td data-label="所属对话">{{ item.session_title || '未命名对话' }}</td>
              <td data-label="大小">{{ formatStorageBytes(item.size_bytes) }}</td>
              <td data-label="上传时间">{{ localTime(item.created_at) }}</td>
              <td><button class="link-btn danger" @click="pending = { item }">
                <i class="el-icon-delete" aria-hidden="true"></i> 删除
              </button></td>
            </tr>
          </tbody>
        </table>
        <ai-mcp-pager :page="page" :total="total" :size="size" :disabled="loading" sizeable @change="load" @size="changeSize" />
      </template>
    </section>

    <div slot="footer" class="dialog-foot" :inert="pending ? '' : null">
      <span class="privacy">仅展示空间元数据保护隐私，删除后保留原文字聊天记录，不影响个人知识库。</span>
      <button v-for="days in [30, 90]" :key="days" class="btn btn-danger-outline" :disabled="loading || !!error"
        @click="pending = { days }"><i class="el-icon-delete" aria-hidden="true"></i>清理 {{ days }} 天前</button>
      <button class="btn" @click="$emit('close')">关闭</button>
    </div>

    <el-dialog v-if="pending" class="mcp-dialog" append-to-body top="0" width="480px" :visible="true" title="确认清理对话附件"
      :close-on-click-modal="false" :show-close="!deleting" :close-on-press-escape="!deleting" @close="cancel">
      <strong v-if="pending.item">确认永久删除 {{ row.user_name }} 在「{{ pending.item.session_title || '未命名对话' }}」中的「{{ pending.item.name }}」？</strong>
      <strong v-else>确认永久清理 {{ row.user_name }}（编号 {{ row.user_legacy_id }}）在 {{ pending.days }} 天前上传的所有对话附件？</strong>
      <div class="warn-box">
        <span v-if="!pending.item">此操作覆盖该员工的所有对话，不受搜索、类型或分页限制。</span>
        删除后无法恢复，保留文字聊天记录和个人知识库。
      </div>
      <div v-if="deleteError" class="error-text" role="alert">{{ deleteError }}</div>
      <div slot="footer" class="dialog-foot">
        <button class="btn" :disabled="deleting" @click="cancel">取消</button>
        <button class="btn btn-danger-outline" :disabled="deleting || !!deleteError" @click="remove">
          <i class="el-icon-delete" aria-hidden="true"></i>{{ deleting ? '正在清理…' : '确认清理' }}
        </button>
      </div>
    </el-dialog>
  </el-dialog>
</template>

<script>
import { listAiUserChatAttachments, deleteAiChatAttachmentItem, purgeAiUserChatAttachments } from '../../../api/erp/ai'
import AiMcpPager from './AiMcpPager.vue'
import { errorText } from './aiMcpUtils'
import { formatStorageBytes, formatStorageQuota } from './aiStorageFormat'

export default {
  name: 'AiChatAttachmentsDialog',
  components: { AiMcpPager },
  props: { row: { type: Object, required: true } },
  data: () => ({
    kinds: { '': '全部类型', image: '图片', document: '文档', archive: '压缩包' },
    page: 1, size: 10, total: 0, keyword: '', kind: '', older: 0, items: [], summary: null,
    seq: 0, loading: false, error: '', pending: null, deleting: false, deleteError: '', feedback: ''
  }),
  created() {
    this.load(1)
  },
  beforeDestroy() {
    clearTimeout(this._timer)
    this.seq++
  },
  methods: {
    formatStorageBytes,
    formatStorageQuota,
    localTime(value) {
      return new Date(value).toLocaleString('zh-CN', {
        hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
      })
    },
    changeSize(n) {
      this.size = n
      this.load(1)
    },
    schedule(event) {
      if (event.target.composing) return
      clearTimeout(this._timer)
      this.seq++
      this.loading = true
      this._timer = setTimeout(() => this.load(1), 300)
    },
    async load(page) {
      clearTimeout(this._timer)
      const seq = ++this.seq
      this.loading = true
      this.error = ''
      try {
        const { data } = await listAiUserChatAttachments(this.row.user_legacy_id, {
          keyword: this.keyword, kind: this.kind, older_than_days: this.older || null, page, per_page: this.size
        })
        if (seq !== this.seq) return
        const { items, total, summary } = data.data
        const last = Math.max(1, Math.ceil(total / this.size))
        if (page > last) return this.load(last)
        Object.assign(this, { page, items, total, summary })
      } catch (err) {
        if (seq !== this.seq) return
        if ([403, 404].includes(err.response?.status)) return this.$emit('stale')
        this.items = []
        this.error = errorText(err)
      } finally {
        if (seq === this.seq) this.loading = false
      }
    },
    cancel() {
      if (this.deleting) return
      this.pending = null
      this.deleteError = ''
    },
    async remove() {
      if (this.deleting || !this.pending || this.deleteError) return
      const { item, days } = this.pending
      // 明细只允许按时间清理，防止漏传天数退化成整人清空。
      if (!item && ![30, 90].includes(days)) return
      this.deleting = true
      this.feedback = ''
      try {
        const { data } = item
          ? await deleteAiChatAttachmentItem(item.message_id, item.attachment_index)
          : await purgeAiUserChatAttachments(this.row.user_legacy_id, days)
        if (this._isDestroyed) return
        this.pending = null
        this.feedback = `已清理 ${data.data.deleted_files} 个附件，释放 ${formatStorageBytes(data.data.freed_bytes)}`
      } catch (err) {
        if (this._isDestroyed) return
        if (err.response?.status === 403) return this.$emit('stale')
        this.deleteError = errorText(err)
      } finally {
        this.deleting = false
      }
      // 超时或批量部分失败时也要重取两层列表，避免继续显示失效的附件。
      this.$emit('changed')
      this.load(this.page)
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.details {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.metrics {
  display: flex;
  flex-wrap: wrap;
  gap: 10px 24px;
}

.metrics > div {
  border-left: 1px solid #dfe8e4;
  padding-left: 24px;
}

.metrics strong {
  display: block;
  margin-top: 3px;
  font: 600 15px/20px Consolas, monospace;
}

.metrics > div:first-child strong {
  color: var(--green-hover);
}

.search-box {
  flex: 1 1 210px;
}

.feedback {
  color: var(--green);
  font-size: 12px;
}

.empty {
  display: grid;
  justify-items: center;
  gap: 9px;
  padding: 42px 0;
  border-block: 1px solid #edf2ef;
  color: var(--text-sub);
}

.empty i {
  color: var(--text-muted);
  font-size: 28px;
}

table {
  border-spacing: 0;
  width: 100%;
  table-layout: fixed;
  overflow: hidden;
  border: 1px solid #edf2ef;
  border-radius: 10px;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
}

th,
td {
  padding: 13px 14px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
}

tr:last-child td {
  border-bottom: 0;
}

th {
  font-size: 12px;
  background: #f8faf9;
  color: var(--text-sub);
}

th:nth-child(2) {
  width: 90px;
}

th:nth-child(4) {
  width: 104px;
}

th:nth-child(5) {
  width: 154px;
}

th:last-child {
  width: 86px;
}

td:nth-child(4),
td:nth-child(5) {
  font: 13px/1.5 Consolas, monospace;
}

td .link-btn {
  white-space: nowrap;
}

tbody tr:hover {
  background: #f3fbf6;
}

.privacy {
  color: var(--text-sub);
  font-size: 12px;
  flex: 1 1 320px;
  text-align: left;
}
@media (max-width: 780px) {
  .metrics {
    flex-basis: 100%;
    justify-content: space-between;
    gap: 10px;
  }
  .metrics > div {
    border: 0;
    padding: 0;
  }
  .search-box {
    flex-basis: 100%;
  }
  .privacy {
    flex-basis: 100%;
  }
  thead {
    display: none;
  }
  table,
  tbody,
  td {
    display: block;
  }
  tbody tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 6px;
    border-bottom: 1px solid var(--border);
    padding: 12px;
  }
  td {
    padding: 0;
    border: none;
  }
  td[data-label]::before {
    content: attr(data-label);
    color: var(--text-sub);
    margin-right: 6px;
  }
  td:nth-child(3),
  td:nth-child(4) {
    grid-column: 1 / -1;
  }
}
</style>
