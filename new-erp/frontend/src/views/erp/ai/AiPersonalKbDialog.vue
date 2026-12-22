<template>
<div v-if="visible" class="kb-dialog-host">
  <el-dialog v-if="!memoryOnly" class="mcp-dialog kb-dialog" append-to-body top="0" :visible="visible"
    :width="draft ? 'min(880px, calc(100vw - 32px))' : 'min(980px, calc(100vw - 32px))'"
    :title="heading" :close-on-click-modal="false" :show-close="!writing && !syncing"
    :close-on-press-escape="!writing && !syncing" :before-close="closeView">
    <div slot="title" class="inline kb-heading">
      <strong>{{ heading }}</strong>
      <span class="badge green">{{ draft ? '私有 OSS 隔离存储' : '支持文档 / 图片 / 视频' }}</span>
      <span v-if="!draft" class="badge slate">仅本人可见 · 同步本人 WorkBuddy MCP</span>
    </div>

    <section v-if="!draft" key="list" class="kb-list">
      <div class="inline spread scope-banner">
        <span><i class="el-icon-lock" aria-hidden="true"></i> <strong>仅本人可见</strong> · 阿里云 OSS 独立私有目录隔离 · 同步本人 WorkBuddy MCP</span>
        <div v-if="quota" class="inline quotas">
          <div class="inline">
            条目 {{ quota.total_count }} / {{ quota.max_docs }}
            <span class="track"><i :style="{ width: percent(quota.total_count, quota.max_docs) }"></i></span>
          </div>
          <div class="inline" :title="'知识库 ' + formatStorageBytes(quota.personal_kb_bytes) + ' + 对话附件 ' + formatStorageBytes(quota.chat_attachment_bytes)">
            知识库 + 对话附件 {{ formatStorageBytes(quota.total_used_bytes) }} / {{ formatStorageQuota(quota.max_media_bytes) }}
            <span class="track"><i :style="{ width: percent(quota.total_used_bytes, quota.max_media_bytes) }"></i></span>
          </div>
        </div>
      </div>

      <div class="inline spread filters">
        <div class="inline filter-fields">
          <el-input v-model="filters.keyword" class="kb-search" size="small" clearable maxlength="200"
            :disabled="writing" placeholder="搜索标题、标签、正文或附件说明" aria-label="搜索个人知识"
            @input="searchSoon" @keyup.enter.native="loadList(1)" @clear="loadList(1)" />
          <div v-for="group in groups" :key="group.key" class="segmented" role="group" :aria-label="group.label">
            <button v-for="(label, value) in group.options" :key="value" :disabled="writing"
              :class="{ active: filters[group.key] === value }" :aria-pressed="filters[group.key] === value"
              :title="value === 'doc' ? docHint : label" @click="filterBy(group.key, value)">{{ label }}</button>
          </div>
          <el-select v-if="categories.length > 1" v-model="filters.category" size="small" class="category-filter"
            placeholder="全部分类" aria-label="个人分类" clearable filterable :disabled="writing" @change="loadList(1)">
            <el-option v-for="category in categories" :key="category" :label="category" :value="category" />
          </el-select>
        </div>
        <button class="btn btn-primary" :disabled="busy" @click="startEditor()">+ 新建 / 上传素材</button>
      </div>
      <small v-if="filters.media_type === 'doc'" class="muted">{{ docHint }}</small>

      <div ref="tableBox" class="table-box" :aria-busy="loading">
        <table aria-label="我的个人知识库">
          <colgroup>
            <col style="width: 34%"><col style="width: 11%"><col style="width: 17%">
            <col style="width: 14%"><col style="width: 10%"><col style="width: 14%">
          </colgroup>
          <thead>
            <tr>
              <th v-for="label in columns" :key="label" scope="col">{{ label }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="listError || !rows.length">
              <td colspan="6" class="empty">
                <template v-if="listError">
                  <span class="error-text">{{ listError }}</span>
                  <button class="link-btn" @click="loadList(page)">重试</button>
                </template>
                <template v-else>{{ loading ? '正在读取个人知识…' : '暂无符合条件的个人知识条目' }}</template>
              </td>
            </tr>
            <tr v-for="row in rows" v-else :key="row.id">
              <td :data-label="columns[0]">
                <strong>{{ row.title }}</strong>
                <div v-if="row.tags_json && row.tags_json.length" class="inline tags">
                  <span v-for="tag in row.tags_json" :key="tag" class="tag"># {{ tag }}</span>
                </div>
                <small v-if="row.content_preview" class="preview" :title="row.content_preview">{{ row.content_preview }}</small>
              </td>
              <td :data-label="columns[1]"><span class="badge slate category">{{ row.category }}</span></td>
              <td :data-label="columns[2]">
                <div class="inline media-badges">
                  <span v-if="row.doc_file_count" class="badge green">原件 {{ row.doc_file_count }}</span>
                  <span v-if="row.image_count" class="badge green">🖼 {{ row.image_count }} 图</span>
                  <span v-if="row.video_count" class="badge amber">🎬 {{ row.video_count }} 视频</span>
                  <span v-if="!row.doc_file_count && !row.video_count && !row.image_count" class="badge slate">📄 纯文档</span>
                </div>
                <small class="sub-text">{{ row.char_count.toLocaleString() }} 字<span v-if="row.media_bytes"> · {{ fileSize(row.media_bytes) }}</span></small>
              </td>
              <td :data-label="columns[3]" class="muted">{{ formatTime(row.updated_at) }}</td>
              <td :data-label="columns[4]">
                <label class="switch" :title="row.status === 'enabled' ? '已参与 AI 检索，点击停用' : '已停用，点击启用'">
                  <input type="checkbox" role="switch" :checked="row.status === 'enabled'"
                    :aria-label="row.title + ' 参与 AI 检索'" :disabled="busy" @click.prevent="changeRow(row, false)">
                  <span class="slider"></span>
                </label>
              </td>
              <td :data-label="columns[5]">
                <div class="inline row-actions">
                  <button class="link-btn" :disabled="busy" @click="editRow(row)">编辑</button>
                  <button class="link-btn danger" :disabled="busy" @click="deleting = row">删除</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-else key="editor" class="form-grid editor">
      <div class="form-item">
        <label for="kb-title"><span class="required">*</span> 标题</label>
        <input id="kb-title" ref="title" v-model="draft.title" class="input" maxlength="160" required
          :disabled="writing" placeholder="例如：项目现场接线图、常用报价话术、操作视频记录">
      </div>
      <div class="form-item">
        <div class="inline spread">
          <label for="kb-category">个人分类</label>
          <button class="link-btn" :disabled="writing" @click="toggleCustom">{{ custom ? '使用预设' : '自定义' }}</button>
        </div>
        <input v-if="custom" id="kb-category" ref="category" v-model="draft.category" maxlength="40"
          class="input" placeholder="输入个人分类，最多 40 字" :disabled="writing">
        <div v-else id="kb-category" class="segmented presets" role="group" aria-label="个人分类">
          <button v-for="name in presets" :key="name" :class="{ active: draft.category === name }"
            :aria-pressed="draft.category === name" :disabled="writing" @click="draft.category = name">{{ name }}</button>
        </div>
      </div>
      <div class="form-item full">
        <label for="kb-tags">标签（逗号或回车分隔，最多 12 个）</label>
        <div class="inline tag-field">
          <button v-for="(tag, index) in draft.tags_json" :key="tag" class="tag" :disabled="writing"
            :aria-label="'移除标签 ' + tag" @click="draft.tags_json.splice(index, 1)">{{ tag }} ×</button>
          <input id="kb-tags" ref="tags" v-model="tagInput" :disabled="writing" placeholder="添加标签，提升 AI 检索命中率"
            @keydown.enter="commitTags" @input="splitTags" @compositionend="splitTags">
        </div>
      </div>

      <div class="form-item full media-section">
        <div class="inline spread">
          <strong>📎 原件与媒体附件（{{ draft.media_json.length }} / 10 个）</strong>
          <span class="muted">原件 PDF ≤30 MB · Word/Excel ≤20 MB（原样保留格式） · 图片 ≤15 MB · 视频 ≤100 MB</span>
        </div>
        <input ref="docFiles" type="file" hidden multiple accept=".pdf,.docx,.doc,.xlsx,.xls" @change="pickMedia">
        <input ref="images" type="file" hidden multiple accept=".jpg,.jpeg,.png,.webp,.gif" @change="pickMedia">
        <input ref="videos" type="file" hidden multiple accept=".mp4,.mov,.webm" @change="pickMedia">
        <input ref="media" type="file" hidden multiple accept=".pdf,.docx,.doc,.xlsx,.xls,.jpg,.jpeg,.png,.webp,.gif,.mp4,.mov,.webm" @change="pickMedia">
        <div class="inline spread drop-area" :class="{ dragging }" @dragover.prevent="dragging = !uploadDisabled"
          @dragleave="dragging = false" @drop.prevent="dropMedia" @click="!uploadDisabled && $refs.media.click()">
          <span><strong>拖拽原件、图片或视频到此处</strong>，原样保存至私有 OSS</span>
          <div class="inline">
            <button class="btn accent" title="PDF、DOCX、DOC、XLSX、XLS" :disabled="uploadDisabled" @click.stop="$refs.docFiles.click()">+ 添加文档原件</button>
            <button class="btn accent" title="JPG、PNG、WEBP、GIF" :disabled="uploadDisabled" @click.stop="$refs.images.click()">+ 添加图片</button>
            <button class="btn accent" title="MP4、MOV、WEBM" :disabled="uploadDisabled" @click.stop="$refs.videos.click()">+ 添加视频</button>
          </div>
        </div>
        <div v-if="upload" class="inline upload" role="status">
          <span>{{ upload.name }}（{{ upload.index }} / {{ upload.count }}）</span>
          <span class="track"><i :style="{ width: upload.percent + '%' }"></i></span>
          <span>{{ upload.percent }}%{{ upload.percent === 100 ? ' · 正在存储' : '' }}</span>
        </div>
        <div v-for="item in draft.media_json" :key="item.id" class="media-row" :class="{ 'document-row': item.type === 'document' }">
          <span v-if="item.type === 'document'" class="document-type">{{ documentType(item.name) }}</span>
          <span v-else-if="!item.preview_url" class="muted">暂无法预览</span>
          <button v-else-if="item.type === 'image'" class="thumbnail" :aria-label="'查看大图 ' + item.name" @click="preview = item">
            <img :src="item.preview_url" :alt="item.name">
          </button>
          <video v-else :src="item.preview_url" controls preload="metadata" :aria-label="item.name"></video>
          <div class="form-item">
            <div class="inline">
              <strong>{{ item.name }}</strong>
              <span class="badge slate">{{ fileSize(item.size_bytes) }}</span>
              <span class="badge green">{{ item.type === 'document' ? 'OSS 原件已存' : 'OSS 私有已传' }}</span>
            </div>
            <input v-model="item.caption" class="input caption" maxlength="500" :disabled="writing"
              :aria-label="item.name + ' 一句话说明'" placeholder="一句话说明附件内容（参与 AI 检索）">
          </div>
          <div class="inline media-actions">
            <template v-if="item.type === 'document'">
              <a v-if="item.preview_url" class="btn accent" :href="item.preview_url" target="_blank" rel="noopener noreferrer"
                title="签名链接 30 分钟有效，过期请重新打开条目">预览 / 下载</a>
              <span v-else class="muted">暂无法预览或下载</span>
            </template>
            <button class="btn" :disabled="writing || extracting || referenced(item)" @click="insertMedia(item)">
              {{ referenced(item) ? '已插入正文' : '插入正文' }}
            </button>
            <button class="link-btn danger" :disabled="writing || extracting" @click="removeMedia(item)">移除</button>
          </div>
        </div>
        <span v-if="!draft.media_json.length && !upload" class="muted empty-media">暂无附件，也可直接填写正文保存</span>
      </div>

      <div class="form-item full">
        <div class="inline spread">
          <label for="kb-content">文字说明 / 正文（支持 Markdown，参与检索）</label>
          <div class="inline">
            <input ref="document" type="file" hidden accept=".txt,.md,.csv,.json,.docx,.xlsx,.xls,.pdf" @change="importDocument">
            <button class="btn" :disabled="writing || extracting" title="仅提取文字，不保存原件。文字型 PDF ≤ 15 MB，TXT、MD、CSV、JSON、DOCX、XLSX、XLS ≤ 5 MB。要保留格式或保存扫描件，请在上方添加文档原件。"
              @click="$refs.document.click()">{{ extracting ? '正在提取正文…' : '提取文字到正文（可选）' }}</button>
            <span class="muted">{{ charCount.toLocaleString() }} / 50,000 字</span>
          </div>
        </div>
        <textarea id="kb-content" ref="content" v-model="draft.content_text" maxlength="50000" rows="5"
          :disabled="writing || extracting" placeholder="写下要保存的经验、笔记或操作步骤…" @input="markMixed"></textarea>
      </div>
    </section>

    <div v-if="draft" slot="footer" class="inline spread kb-foot">
      <span v-if="saveError" class="error-text" role="alert">{{ saveError }}</span>
      <span v-else class="muted">正文和每个附件的「一句话说明」都会参与 AI 检索</span>
      <div class="inline">
        <button v-if="draft.directCreate" class="btn" :disabled="writing" @click="closeView">取消</button>
        <button v-else class="btn" :disabled="writing" @click="backToList">返回列表</button>
        <button class="btn btn-primary" :disabled="writing || !!upload || extracting || stale" @click="save">
          {{ writing ? '正在保存…' : '保存至我的知识库' }}
        </button>
      </div>
    </div>
    <div v-else slot="footer" class="inline kb-foot">
      <button class="btn workbuddy" :disabled="writing" @click="openBuddy">本机 WorkBuddy 接入</button>
      <AiMcpPager :page="page" :total="total" :size="10" :disabled="busy" @change="loadList" />
      <button class="btn" :disabled="writing || syncing" @click="closeView">关闭</button>
    </div>

    <el-dialog v-if="deleting" class="mcp-dialog" append-to-body width="440px" top="0" :visible="true"
      title="删除个人知识" :show-close="!writing" :close-on-click-modal="false" :close-on-press-escape="!writing" @close="deleting = null">
      <div>确认删除《{{ deleting.title }}》？删除后 AI 将无法检索，未被其他条目引用的附件也会清理。</div>
      <div slot="footer" class="dialog-foot">
        <button class="btn" :disabled="writing" @click="deleting = null">取消</button>
        <button class="btn btn-danger-outline" :disabled="writing" @click="changeRow(deleting, true)">{{ writing ? '正在删除…' : '确认删除' }}</button>
      </div>
    </el-dialog>
    <el-dialog v-if="preview" class="mcp-dialog" append-to-body width="900px" top="0" :visible="true" :close-on-click-modal="false"
      :title="preview.name" @close="preview = null">
      <img class="full-image" :src="preview.preview_url" :alt="preview.name">
    </el-dialog>
    <el-dialog v-if="replacement" class="mcp-dialog" append-to-body width="440px" top="0" :visible="true"
      title="导入文档" :close-on-click-modal="false" @close="replacement = null">
      <div>已有正文，是否用《{{ replacement.name }}》的提取结果替换？原有附件仍会保留。</div>
      <div slot="footer" class="dialog-foot">
        <button class="btn" @click="replacement = null">取消</button>
        <button class="btn btn-primary" @click="applyDocument(replacement)">替换正文</button>
      </div>
    </el-dialog>
  </el-dialog>

  <el-dialog v-if="buddy" class="mcp-dialog" append-to-body width="580px" top="0" :visible="true"
    :title="memoryOnly ? '同步个人记忆到本地客户端（MCP）' : '本机 WorkBuddy 接入'"
    :show-close="!buddy.issuing" :close-on-click-modal="false" :close-on-press-escape="!buddy.issuing" @close="closeBuddy">
    <div class="form-item">
      <strong>MCP 端点</strong>
      <code>{{ buddy.endpoint }}</code>
      <span>在本机 WorkBuddy 或 Cursor 的 MCP 设置中添加 Streamable HTTP 服务。此 L1 密钥仅可读取本人已启用的{{ buddyScope }}，{{ buddy.issued || canManageTokens ? '每分钟最多调用 ' + buddy.rate + ' 次' : '按角色限流，每分钟不超过 30 次' }}。</span>
    </div>
    <template v-if="buddy.issued">
      <div class="warn-box">密钥和配置仅显示一次。请复制到本人设备，关闭后无法再次查看。</div>
      <div class="secret-highlight">{{ credentials().token }}</div>
      <div class="segmented buddy-clients" role="group" aria-label="选择客户端配置">
        <button v-for="client in ['WorkBuddy', 'Cursor']" :key="client" :class="{ active: buddy.client === client }"
          :aria-pressed="buddy.client === client" @click="buddy.client = client">{{ client }}</button>
      </div>
      <pre class="code-box buddy-config">{{ credentials().config }}</pre>
    </template>
    <div v-else-if="!buddy.uid" class="warn-box">未读取到登录员工编号。请重新登录 ERP 后再生成本人专用密钥。</div>
    <label v-else-if="!memoryOnly" class="check-item">
      <input v-model="buddy.includeMemory" type="checkbox" :disabled="buddy.issuing || buddy.stale">
      <strong>同时同步我的个人记忆与习惯（推荐）</strong>
    </label>
    <span v-if="buddy.error" class="error-text" role="alert">{{ buddy.error }}</span>
    <div slot="footer" class="dialog-foot">
      <button class="btn" :disabled="buddy.issuing" @click="closeBuddy">关闭</button>
      <button v-if="buddy.issued" class="btn btn-primary" @click="copyConfig">复制 {{ buddy.client }} JSON 配置</button>
      <button v-else-if="buddy.uid" class="btn btn-primary" :disabled="buddy.issuing || buddy.stale" @click="issueToken">
        {{ buddy.issuing ? '正在生成…' : '生成本人 L1 MCP 密钥' }}
      </button>
    </div>
  </el-dialog>
</div>
</template>

<script>
import { listPersonalKb, getPersonalKb, createPersonalKb, updatePersonalKb, togglePersonalKbStatus, deletePersonalKb } from '../../../api/erp/ai'
import { extractPersonalKbDocument, uploadPersonalKbMedia, deletePersonalKbMedia, createAiToken, listMyAiTokens } from '../../../api/erp/ai'
import { clientMcpConfig, copyText, employeeId, errorText, resolveAiMcpEndpoint } from './aiMcpUtils'
import { formatStorageBytes, formatStorageQuota } from './aiStorageFormat'
import AiMcpPager from './AiMcpPager.vue'

const MB = 1024 * 1024
const mediaLimits = {
  pdf: 30, docx: 20, doc: 20, xlsx: 20, xls: 20,
  jpg: 15, jpeg: 15, png: 15, webp: 15, gif: 15,
  mp4: 100, mov: 100, webm: 100
}
const defaults = () => ({ keyword: '', media_type: '', status: '', category: '' })
const lengthOf = text => Array.from(text).length

// 只有当前草稿的新上传件可以走暂存清理。历史附件的其他引用由服务端在事务提交后复查。
function release(item) {
  const uid = employeeId()
  if (uid && !item.oss_key.startsWith('ai-personal-kb/u' + uid + '/')) return
  deletePersonalKbMedia(item.oss_key).catch(() => {
    // 断网或已有引用时保留对象，避免重试误删已经提交的媒体。
  })
}

function discard(draft) {
  draft.media_json.filter(item => item.staged).forEach(release)
}

function mediaFields({ id, type, oss_key, mime_type, size_bytes, name, caption }) {
  return { id, type, oss_key, mime_type, size_bytes, name, caption }
}

export default {
  name: 'AiPersonalKbDialog',
  components: { AiMcpPager },
  props: {
    visible: Boolean,
    canManageTokens: Boolean,
    initialMode: { type: String, default: 'list', validator: value => ['list', 'create', 'memory-mcp'].includes(value) }
  },
  data: () => ({
    columns: ['标题与标签', '个人分类', '附件 / 字数', '更新时间', 'AI 检索', '操作'],
    groups: [
      { key: 'media_type', label: '内容类型', options: { '': '全部内容', doc: '文档', image: '含图片', video: '含视频' } },
      { key: 'status', label: '检索状态', options: { '': '全部状态', enabled: '已启用', disabled: '已停用' } }
    ],
    docHint: '包含正文或文档原件的条目均会显示，也包括附带图片或视频的条目。',
    presets: ['工作笔记', '客户现场', '常用话术'],
    filters: defaults(), rows: [], total: 0, page: 1, categories: [], quota: null,
    requestId: 0, loading: false, listError: '', writing: false, syncing: false, deleting: null,
    draft: null, tagInput: '', custom: false, extracting: false, replacement: null,
    upload: null, dragging: false, preview: null, saveError: '', stale: false, buddy: null
  }),
  computed: {
    memoryOnly() {
      return this.initialMode === 'memory-mcp'
    },
    buddyScope() {
      if (this.memoryOnly) return '个人记忆'
      return this.buddy?.includeMemory ? '个人知识与个人记忆' : '个人知识'
    },
    heading() {
      if (!this.draft) return '我的个人知识库'
      return (this.draft.id ? '编辑' : '新建') + '个人知识（支持文档 + 图片 + 视频）'
    },
    busy() {
      return this.loading || this.writing
    },
    uploadDisabled() {
      return this.writing || !!this.upload || this.draft.media_json.length >= 10
    },
    charCount() {
      return lengthOf(this.draft.content_text)
    }
  },
  watch: {
    visible: {
      immediate: true,
      handler(open) {
        if (!open) {
          this.reset()
          return
        }
        this._owner = employeeId()
        if (this.memoryOnly) this.openBuddy()
        else if (this.initialMode === 'create') this.startEditor({}, true)
        else this.loadList(1)
      }
    }
  },
  mounted() {
    this._owner = employeeId()
    window.addEventListener('storage', this.sessionChanged)
    window.addEventListener('erp:session-cleared', this.sessionChanged)
    window.addEventListener('pagehide', this.closeBuddy)
  },
  beforeDestroy() {
    window.removeEventListener('storage', this.sessionChanged)
    window.removeEventListener('erp:session-cleared', this.sessionChanged)
    window.removeEventListener('pagehide', this.closeBuddy)
    this.reset()
  },
  methods: {
    formatStorageBytes,
    formatStorageQuota,
    percent(value, max) {
      return Math.min(100, 100 * value / max) + '%'
    },
    megabytes(bytes) {
      return bytes > 0 && bytes < MB / 10 ? '<0.1' : (bytes / MB).toLocaleString('zh-CN', { maximumFractionDigits: 1 })
    },
    fileSize(bytes) {
      return bytes < MB ? Math.ceil(bytes / 1024) + ' KB' : this.megabytes(bytes) + ' MB'
    },
    documentType(name) {
      if (/\.pdf$/i.test(name)) return 'PDF'
      return /\.docx?$/i.test(name) ? 'Word' : 'Excel'
    },
    formatTime(value) {
      if (!value) return '—'
      return new Date(value).toLocaleString('zh-CN', {
        year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false
      })
    },
    sessionChanged(event) {
      if (event.type === 'storage' && event.key && event.key !== 'erp_token' && this._owner === employeeId()) return
      this._owner = employeeId()
      this.reset()
      this.$emit('update:visible', false)
      this.$emit('updated', { enabled_count: 0, total_count: 0, media_bytes: 0 })
    },
    reset() {
      clearTimeout(this._search)
      this.requestId++
      this.clearBuddy()
      this.deleting = null
      // 保存期间路由卸载时等待写请求的最终结果，不能与提交并发清理。
      if (this.draft && !this.writing) discard(this.draft)
      this.clearEditor()
      this.filters = defaults()
      this.rows = []
      this.categories = []
      this.quota = null
      this.page = 1
      this.total = 0
      this.listError = ''
      this.syncing = this.writing = this.loading = false
    },
    closeView() {
      if (this.writing || this.syncing || this.buddy || this.preview || this.deleting || this.replacement) return
      this.$emit('update:visible', false)
    },
    clearEditor() {
      this.draft = this.upload = this.preview = this.replacement = null
      this.dragging = this.extracting = this.stale = false
      this.tagInput = this.saveError = ''
    },
    backToList() {
      if (this.writing) return
      discard(this.draft)
      this.clearEditor()
      this.loadList(this.page)
    },
    searchSoon() {
      clearTimeout(this._search)
      this._search = setTimeout(() => this.loadList(1), 300)
    },
    filterBy(key, value) {
      if (this.filters[key] === value) return
      this.filters[key] = value
      this.loadList(1)
    },
    async loadList(page) {
      clearTimeout(this._search)
      if (!this.visible || this.draft || this.writing) return
      const request = ++this.requestId
      this.loading = true
      this.listError = ''
      try {
        const { data: { data } } = await listPersonalKb({ ...this.filters, page, per_page: 10 })
        if (request !== this.requestId) return
        this.categories = data.categories
        if (this.filters.category && (this.categories.length < 2 || !this.categories.includes(this.filters.category))) {
          this.filters.category = ''
          return this.loadList(1)
        }
        const last = Math.max(1, Math.ceil(data.total / 10))
        if (page > last) return this.loadList(last)
        this.rows = data.items
        this.page = data.page
        this.total = data.total
        this.quota = data.quota
        this.$emit('updated', data.quota)
        this.$nextTick(() => {
          if (this.$refs.tableBox) this.$refs.tableBox.scrollTop = 0
        })
      } catch (e) {
        if (request !== this.requestId) return
        this.rows = []
        this.listError = errorText(e)
      } finally {
        if (request === this.requestId) this.syncing = this.loading = false
      }
    },
    refreshAfterWrite(page) {
      // 写接口不返回配额，回读完成前不能关窗丢弃本次徽标更新。
      this.writing = false
      this.syncing = true
      this.loadList(page)
    },
    async changeRow(row, remove) {
      if (this.busy) return
      clearTimeout(this._search)
      const request = ++this.requestId
      this.writing = true
      try {
        if (remove) await deletePersonalKb(row.id, row.business_version)
        else await togglePersonalKbStatus(row.id, {
          status: row.status === 'enabled' ? 'disabled' : 'enabled', business_version: row.business_version
        })
        if (request === this.requestId && remove) this.$message.success('已删除个人知识')
      } catch (e) {
        if (request === this.requestId) this.$message.error(errorText(e))
      } finally {
        // 启停返回文档，删除仅返回 ID，统一回读列表取最新版本、双配额和分类。
        if (request === this.requestId) {
          this.deleting = null
          this.refreshAfterWrite(this.page)
        }
      }
    },
    async editRow(row) {
      if (this.busy) return
      clearTimeout(this._search)
      const request = ++this.requestId
      this.loading = true
      try {
        const { data: { data } } = await getPersonalKb(row.id)
        if (request === this.requestId) this.startEditor(data)
      } catch (e) {
        if (request !== this.requestId) return
        this.$message.error(errorText(e))
        if (e.response?.status === 404) this.loadList(this.page)
      } finally {
        if (request === this.requestId) this.loading = false
      }
    },
    startEditor(row = {}, directCreate = false) {
      clearTimeout(this._search)
      this.draft = {
        directCreate,
        id: row.id, business_version: row.business_version, title: row.title || '',
        category: row.category || '工作笔记', tags_json: row.tags_json || [],
        content_text: row.content_text || '', media_json: row.media_json || [],
        source_type: row.source_type || 'manual', source_file_name: row.source_file_name || null
      }
      this.custom = !this.presets.includes(this.draft.category)
      this.$nextTick(() => this.$refs.title?.focus())
    },
    toggleCustom() {
      this.custom = !this.custom
      if (!this.custom) this.draft.category = this.presets[0]
      else this.$nextTick(() => this.$refs.category?.select())
    },
    splitTags(event) {
      if (!event.isComposing && /[,，]/.test(event.target.value)) this.commitTags(event)
    },
    commitTags(event) {
      if (event?.isComposing || event?.keyCode === 229) return false
      if (event?.key === 'Enter') event.preventDefault()
      const text = event ? event.target.value : this.tagInput
      const pending = text.split(/[,，]/).map(tag => tag.trim()).filter(Boolean)
      const tags = [...new Set([...this.draft.tags_json, ...pending])]
      if (tags.length > 12 || tags.some(tag => lengthOf(tag) > 30)) {
        this.$message.warning('最多添加 12 个标签，每个标签不超过 30 字。')
        this.$refs.tags.focus()
        return false
      }
      this.draft.tags_json = tags
      this.tagInput = ''
      return true
    },
    markMixed() {
      if (this.draft.source_type === 'upload') this.draft.source_type = 'mixed'
    },
    async importDocument(event) {
      const file = event.target.files[0]
      event.target.value = ''
      if (!file || this.extracting || this.writing) return
      if (!/\.(txt|md|csv|json|docx|xlsx|xls|pdf)$/i.test(file.name) || !file.size) {
        return this.$message.warning('请选择非空的文字型 PDF、TXT、MD、CSV、JSON、DOCX、XLSX 或 XLS 文档。')
      }
      const pdf = /\.pdf$/i.test(file.name)
      if (file.size > (pdf ? 15 : 5) * MB) {
        return this.$message.warning(pdf ? 'PDF 文件不超过 15 MB，超大 PDF 请在本地拆分后上传。' : '请选择不超过 5MB 的有效文件。')
      }
      const draft = this.draft
      this.extracting = true
      try {
        const { data: { data } } = await extractPersonalKbDocument(file)
        if (draft !== this.draft) return
        if (draft.content_text.trim()) this.replacement = data
        else this.applyDocument(data)
      } catch (e) {
        if (draft === this.draft) this.$message.error(errorText(e))
      } finally {
        if (draft === this.draft) this.extracting = false
      }
    },
    applyDocument(doc) {
      const draft = this.draft
      if (!draft.title.trim()) draft.title = Array.from(doc.name.replace(/\.[^.]+$/, '')).slice(0, 160).join('')
      draft.content_text = doc.text
      draft.source_type = draft.media_json.length ? 'mixed' : 'upload'
      draft.source_file_name = doc.name
      this.replacement = null
      if (doc.truncated) this.$message.warning('已导入正文，超出 50,000 字的部分已截断。')
      else this.$message.success('已导入正文，未发生字数截断。')
    },
    pickMedia(event) {
      const files = Array.from(event.target.files)
      event.target.value = ''
      this.uploadFiles(files)
    },
    dropMedia(event) {
      this.dragging = false
      this.uploadFiles(Array.from(event.dataTransfer.files))
    },
    async uploadFiles(files) {
      if (!files.length || this.writing || this.upload) return
      const draft = this.draft
      if (draft.media_json.length + files.length > 10) return this.$message.warning('每条知识最多添加 10 个附件。')
      for (const file of files) {
        const limit = mediaLimits[file.name.split('.').pop().toLowerCase()]
        if (!Number.isFinite(limit) || !file.name.includes('.')) {
          return this.$message.warning('仅支持 PDF、DOCX、DOC、XLSX、XLS、JPG、PNG、WEBP、GIF、MP4、MOV 和 WEBM。')
        }
        if (!file.size || file.size > limit * MB) return this.$message.warning(`请检查「${file.name}」，文件不能为空或超过 ${limit} MB。`)
      }
      // 串行上传避免并行大视频占满连接。取消时停止后续队列，仍接收在途回执以便回收 OSS。
      for (const [index, file] of files.entries()) {
        if (this._owner !== employeeId()) return
        const current = { name: file.name, index: index + 1, count: files.length, percent: 0 }
        this.upload = current
        try {
          const { data: { data } } = await uploadPersonalKbMedia(file, event => {
            if (event.total) current.percent = Math.min(100, Math.round(100 * event.loaded / event.total))
          })
          if (this.draft !== draft) return release(data)
          draft.media_json.push({ ...data, staged: true })
          this.markMixed()
        } catch (e) {
          if (this.draft !== draft) return
          this.$message.error(file.name + ' 上传失败。' + errorText(e))
        } finally {
          if (this.upload === current) this.upload = null
        }
      }
    },
    referenced(item) {
      return this.draft.content_text.includes(item.placeholder)
    },
    insertMedia(item) {
      if (this.referenced(item)) return
      const draft = this.draft
      const name = item.name.replace(/[\\[\]]/g, '\\$&')
      const text = (draft.content_text ? draft.content_text + '\n' : '') + '[' + name + '](' + item.placeholder + ')'
      if (lengthOf(text) > 50000) return this.$message.warning('插入后将超过 50,000 字，请先精简正文。')
      draft.content_text = text
      this.markMixed()
      this.$nextTick(() => {
        const field = this.$refs.content
        if (field) field.scrollTop = field.scrollHeight
      })
    },
    removeMedia(item) {
      const draft = this.draft
      if (this.referenced(item)) {
        // 只清除同一对象的 Markdown 链接和裸占位符。同名文件可能属于不同的上传回执。
        const target = item.placeholder.replace(/[.*+?^$()|[\]\\]/g, '\\$&')
        const link = new RegExp('!?\\[(?:\\\\.|[^\\[\\]\\\\\\r\\n])*\\]\\(' + target + '\\)', 'g')
        draft.content_text = draft.content_text.replace(link, '').split(item.placeholder).join('')
        this.markMixed()
        this.$message.info('已同步移除正文中对此附件的引用。')
      }
      draft.media_json = draft.media_json.filter(media => media.id !== item.id)
      if (item.staged) release(item)
    },
    async save() {
      const draft = this.draft
      if (!draft || this.writing || this.upload || this.extracting || this.stale || this._owner !== employeeId()) return
      this.saveError = ''
      if (!draft.title.trim()) {
        this.$refs.title.focus()
        this.saveError = '请填写标题。'
        return
      }
      if (!draft.content_text.trim() && !draft.media_json.length) {
        this.$refs.content.focus()
        this.saveError = '请填写正文说明或添加原件、图片、视频附件。'
        return
      }
      if (!this.commitTags()) return
      const payload = {
        title: draft.title.trim(), category: draft.category.trim() || '工作笔记', tags_json: draft.tags_json,
        content_text: draft.content_text, source_type: draft.source_type, source_file_name: draft.source_file_name,
        media_json: draft.media_json.map(mediaFields)
      }
      this.writing = true
      try {
        // 编辑时不写 status，保留原检索状态。提交成功即解除暂存标记，不等列表刷新。
        if (draft.id) await updatePersonalKb(draft.id, { ...payload, business_version: draft.business_version })
        else await createPersonalKb(payload)
      } catch (e) {
        if (draft !== this.draft) return discard(draft)
        this.writing = false
        this.saveError = errorText(e)
        this.stale = [404, 409].includes(e.response?.status)
        if (!e.response || e.response.status >= 500) {
          this.stale = true
          this.saveError = draft.directCreate
            ? '未能确认保存结果，请先复制需要保留的文字，关闭后在“我的知识库”中核对再操作。'
            : '未能确认保存结果，请先复制需要保留的文字，返回列表核对后再操作。'
        }
        return
      }
      draft.media_json.forEach(item => { item.staged = false })
      if (!this.visible || draft !== this.draft) return
      if (draft.directCreate) {
        // 保留编辑视图直到关窗。配额回读失败不影响已提交的知识，也不能让旧回执关闭新草稿。
        let quota
        try {
          const { data: { data } } = await listPersonalKb({ page: 1, per_page: 10 })
          quota = data.quota
        } catch {
          // 下次打开列表时再同步徽标。
        }
        if (!this.visible || draft !== this.draft) return
        if (quota) this.$emit('updated', quota)
        this.writing = false
        this.$message.success('已保存至我的知识库')
        this.$emit('update:visible', false)
        return
      }
      this.clearEditor()
      this.$message.success('已保存至我的知识库')
      this.refreshAfterWrite(1)
    },
    openBuddy() {
      this.buddy = {
        uid: employeeId(), endpoint: resolveAiMcpEndpoint(),
        client: 'WorkBuddy', includeMemory: false, rate: 30,
        issuing: false, issued: false, error: '', stale: false
      }
    },
    closeBuddy() {
      if (!this.buddy) return
      this.clearBuddy()
      if (this.memoryOnly) this.$emit('update:visible', false)
    },
    clearBuddy() {
      this._credentials = null
      this.buddy = null
    },
    credentials() {
      const { token, templates } = this._credentials
      return { token, config: clientMcpConfig(this.buddy.client.toLowerCase(), templates, token) }
    },
    async issueToken() {
      const buddy = this.buddy
      if (!buddy?.uid || buddy.issuing || buddy.issued || buddy.stale) return
      if (buddy.uid !== employeeId()) {
        buddy.uid = null
        return
      }
      buddy.issuing = true
      buddy.error = ''
      let submitted = false
      try {
        // 普通员工的旧入口也走本人策略，兼顾个人专用密钥每分钟 30 次的独立上限。
        if (!this.canManageTokens) {
          const { data: { data } } = await listMyAiTokens({ page: 1, per_page: 10 })
          if (this.buddy !== buddy || buddy.uid !== employeeId()) return
          const policy = data.self_service_policy
          buddy.rate = policy.enabled ? Math.min(30, policy.rate_limit_per_min) : 30
        }
        // 记忆入口只授权读取记忆。知识库入口每次都由本人主动选择是否扩大读取范围。
        const allowedTools = this.memoryOnly ? [] : ['erp.personal.knowledge']
        if (this.memoryOnly || buddy.includeMemory) allowedTools.push('erp.personal.memory_profile')
        submitted = true
        const { data: { data } } = await createAiToken({
          name: '我的' + this.buddyScope + ' MCP', user_legacy_id: buddy.uid, channels: ['mcp'],
          max_security_level: 'L1', allowed_tools: allowedTools, rate_limit_per_min: buddy.rate
        })
        if (this.buddy !== buddy) return
        const workbuddy = data?.mcp_config?.workbuddy?.mcpServers?.['jiantan-erp']
        const cursor = data?.mcp_config?.cursor?.mcpServers?.['jiantan-erp']
        if (!/^jterp_pat_[0-9a-f]{40}$/.test(data?.plain_token) || data.status !== 'active' ||
            !workbuddy?.url || !cursor?.url ||
            data.channels?.length !== 1 || data.channels[0] !== 'mcp' || data.max_security_level !== 'L1' ||
            !Array.isArray(data.allowed_tools) || data.allowed_tools.length !== allowedTools.length ||
            !allowedTools.every(code => data.allowed_tools.includes(code)) ||
            buddy.uid !== employeeId() || Number(data.user_legacy_id) !== buddy.uid || Number(data.created_by_legacy_id) !== buddy.uid) {
          buddy.stale = true
          buddy.error = '未取得可用的本人配置，请先核对此次密钥签发结果。'
          return
        }
        // 不缓存多份带明文的 JSON，切换客户端时按需填充，关闭时统一清理。
        buddy.endpoint = resolveAiMcpEndpoint()
        this._credentials = { token: data.plain_token, templates: data.mcp_config }
        buddy.issued = true
        this.$emit('token-updated')
      } catch (e) {
        if (this.buddy !== buddy) return
        buddy.error = errorText(e)
        if (submitted && (!e.response || e.response.status === 408 || e.response.status >= 500)) {
          buddy.stale = true
          buddy.error = '无法确认密钥是否已生成，请先核对签发结果，避免重复生成。'
        }
      } finally {
        buddy.issuing = false
      }
    },
    async copyConfig() {
      const buddy = this.buddy
      if (!buddy?.issued || !this._credentials || buddy.uid !== employeeId()) return
      buddy.error = ''
      const client = buddy.client
      try {
        await copyText(this.credentials().config)
        if (this.buddy === buddy) this.$message.success(client + ' 配置已复制')
      } catch {
        buddy.error = '复制失败，请手动选择并复制配置。'
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.kb-dialog-host {
  display: contents;
}
.mcp-dialog.kb-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  height: min(700px, 85vh, calc(100vh - 48px));
}
.kb-dialog ::v-deep .el-dialog__body {
  padding: 14px 20px;
}
.kb-heading {
  gap: 10px;
  font-size: 16px;
  color: #0f172a;
}
.kb-foot {
  gap: 12px;
  text-align: left;
}
.kb-foot .pager {
  flex: 1 1 auto;
  padding-top: 0;
}
.kb-foot > span {
  flex: 1 1 200px;
}
.spread {
  justify-content: space-between;
}
.kb-list {
  display: flex;
  flex: 1 0 0;
  min-height: 0;
  flex-direction: column;
  gap: 12px;
}
.kb-list > :not(.table-box) {
  flex: none;
}
.scope-banner {
  padding: 10px 14px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  border-radius: 8px;
  font-size: 12.5px;
  color: #065f46;
}
.quotas {
  font-weight: 600;
  gap: 14px;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}
.track {
  display: block;
  width: 72px;
  height: 7px;
  background: #d1fae5;
  border-radius: 999px;
  overflow: hidden;
}
.track i {
  display: block;
  height: 100%;
  background: var(--green);
  border-radius: inherit;
}
.filters {
  align-items: flex-start;
}
.filter-fields {
  flex: 1 1 540px;
}
.kb-search {
  width: 215px;
  max-width: 100%;
}
.category-filter {
  width: 132px;
  max-width: 100%;
}
.segmented {
  border: 0;
  background: #f1f5f9;
  gap: 2px;
}
.segmented button {
  border: 0;
  padding: 4px 9px;
  line-height: 18px;
  white-space: nowrap;
}
.segmented button.active {
  background: white;
  color: var(--green);
  box-shadow: 0 1px 2px rgba(0, 0, 0, .06);
}
.btn {
  padding: 6px 12px;
  line-height: 20px;
  border-radius: 8px;
  font-size: 13px;
}
.workbuddy,
.editor .btn {
  padding: 3px 9px;
  font-size: 12px;
  border-radius: 6px;
}
.workbuddy,
.accent {
  color: #00763f;
  border-color: #a7f3d0;
  background: #ecfdf5;
}
.table-box {
  flex: 1 1 0;
  min-height: 160px;
  overflow: auto;
  border-radius: 8px;
  border: 1px solid var(--border);
}
table {
  width: 100%;
  table-layout: fixed;
  border-spacing: 0;
  line-height: 1.55;
}
th,
td {
  padding: 9px 10px;
  text-align: left;
  border-bottom: 1px solid #f1f5f9;
}
th {
  position: sticky;
  z-index: 1;
  top: 0;
  background: #f8fafc;
  color: #334155;
  border-color: var(--border);
  white-space: nowrap;
}
tr:last-child td {
  border-bottom: 0;
}
tr:hover td {
  background: #f9fdfb;
}
td strong,
.media-section strong {
  color: #0f172a;
  font-size: 13.5px;
}
.tags,
.media-badges {
  gap: 4px;
  margin-top: 3px;
}
.tag {
  padding: 2px 7px;
  font-size: 11px;
  background: #f1f5f9;
  border-radius: 4px;
  border: 0;
  color: #475569;
  max-width: 100%;
}
.category {
  max-width: 100%;
  white-space: normal;
}
.media-badges .badge {
  padding-inline: 6px;
}
.row-actions {
  flex-wrap: nowrap;
}
.row-actions button {
  white-space: nowrap;
}
.preview,
.muted,
.empty {
  color: var(--text-sub);
  font-size: 12px;
}
.preview {
  display: -webkit-box;
  margin-top: 3px;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}
.empty {
  padding: 40px 10px;
  text-align: center;
}
.editor {
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  gap: 12px;
}
.required {
  color: var(--danger);
}
.editor .input,
.editor textarea,
.tag-field {
  width: 100%;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 13px;
}
.editor .input,
.presets {
  height: 34px;
}
.editor label {
  line-height: 22px;
}
.editor .form-item > .presets {
  align-self: stretch;
  flex-wrap: nowrap;
}
.presets button {
  flex: 1;
  padding-inline: 4px;
}
.tag-field {
  min-height: 34px;
  padding: 4px 10px;
  gap: 5px;
}
.tag-field:focus-within,
.editor textarea:focus {
  border-color: var(--green);
  box-shadow: 0 0 0 2px rgba(0, 139, 75, .1);
}
.tag-field input {
  flex: 1 1 190px;
  border: 0;
  outline: 0;
  font: inherit;
}
.tag-field .tag {
  color: var(--green-text);
  background: #ecfdf5;
  font-size: 12px;
}
.media-section {
  border: 1px solid var(--border);
  border-radius: 10px;
  padding: 12px 14px;
  background: #fbfdfb;
  gap: 10px;
}
.drop-area {
  border: 1.5px dashed #a7f3d0;
  background: white;
  border-radius: 8px;
  padding: 12px 14px;
  font-size: 12.5px;
  color: #334155;
  cursor: pointer;
}
.drop-area:hover,
.drop-area.dragging {
  background: #ecfdf5;
  border-color: var(--green);
}
.upload {
  font-size: 12px;
  color: var(--green-text);
  font-variant-numeric: tabular-nums;
}
.upload .track {
  flex: 1 0 100px;
}
.media-row {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 10px;
  align-items: center;
  background: white;
  border: 1px solid var(--border);
  border-radius: 8px;
  padding: 8px 10px;
}
.document-row {
  border-color: #ccebd7;
}
.document-type {
  display: grid;
  place-items: center;
  width: 64px;
  height: 52px;
  color: var(--green-text);
  background: var(--green-soft);
  border: 1px solid var(--green-border);
  border-radius: 6px;
  font-weight: 700;
}
.document-row .badge,
.media-actions > * {
  flex: none;
}
.media-actions a {
  text-decoration: none;
}
.media-actions a:hover,
.media-actions a:focus-visible {
  color: var(--green-hover);
  border-color: var(--green);
  outline-color: var(--green);
}
.thumbnail {
  width: 64px;
  height: 52px;
  padding: 0;
  border: 0;
  border-radius: 6px;
  overflow: hidden;
  cursor: zoom-in;
}
.thumbnail img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.media-row video {
  display: block;
  width: 242px;
  max-width: 100%;
  height: 136px;
  border-radius: 6px;
  background: #0f172a;
}
.media-row .caption {
  height: 30px;
  font-size: 12px;
}
.empty-media {
  text-align: center;
  padding: 8px;
}
.full-image {
  max-width: 100%;
  max-height: calc(100vh - 180px);
  object-fit: contain;
  align-self: center;
}
.buddy-clients {
  align-self: flex-start;
}
.buddy-config {
  white-space: pre-wrap;
}
@media (max-width: 1024px) {
  .kb-search {
    width: 182px;
  }
  .category-filter {
    width: 112px;
  }
  .filters .segmented button {
    padding-inline: 7px;
  }
}
@media (max-width: 960px) {
  .editor {
    grid-template-columns: minmax(0, 1fr);
  }
  .editor .form-item > .presets {
    align-self: flex-start;
  }
  .presets button {
    padding-inline: 12px;
  }
  .media-row {
    grid-template-columns: auto minmax(0, 1fr);
  }
  .media-actions {
    grid-column: 2;
  }
  .media-row > :first-child {
    grid-row: span 2;
  }
}
@media (max-width: 880px) {
  .filter-fields {
    flex-basis: 100%;
  }
  .filters .btn {
    margin-left: auto;
  }
  colgroup,
  thead {
    display: none;
  }
  table,
  tbody,
  tr {
    display: block;
  }
  tr + tr {
    border-top: 1px solid var(--border);
  }
  td:not(.empty) {
    display: grid;
    grid-template-columns: 100px minmax(0, 1fr);
    padding-block: 6px;
    border: 0;
    justify-items: start;
  }
  td:not(.empty)::before {
    content: attr(data-label);
    grid-column: 1;
    grid-row: 1 / span 3;
    font-weight: 600;
    color: #475569;
    font-size: 12px;
  }
  .empty {
    display: block;
  }
  .kb-foot .pager {
    order: -1;
    flex-basis: 100%;
  }
  .workbuddy {
    margin-right: auto;
  }
}
@media (max-width: 600px) {
  .kb-dialog ::v-deep .el-dialog__body {
    padding: 12px;
  }
  .kb-foot {
    gap: 6px;
  }
  .editor .form-item > .presets {
    flex-wrap: wrap;
    height: auto;
    min-height: 34px;
  }
  .media-row {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
  }
  .media-row .form-item {
    width: 100%;
  }
  .segmented button {
    padding-inline: 5px;
  }
  .kb-heading .badge,
  .editor .btn {
    white-space: normal;
    height: auto;
  }
}
</style>
