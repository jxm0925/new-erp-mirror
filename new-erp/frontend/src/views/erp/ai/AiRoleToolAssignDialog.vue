<template>
  <el-dialog class="mcp-dialog role-tools" append-to-body top="0" width="min(920px, 94vw)"
    title="按角色批量分配工具" :visible="true" :close-on-click-modal="false" :before-close="requestClose"
    :show-close="!saving" :close-on-press-escape="!saving">
    <div v-if="loading" class="state" role="status"><i class="el-icon-loading"></i> 正在读取角色与工具…</div>
    <div v-else-if="!role" class="state">
      <span v-if="error" class="error-text" role="alert">{{ error }}</span>
      <span v-else>暂无启用角色</span>
      <button class="btn" @click="load">重新加载</button>
    </div>
    <div v-else class="assignment" :inert="saving || pending ? '' : null">
      <nav class="roles" aria-label="按角色查看工具">
        <div class="side-title">角色 <span>已配工具数</span></div>
        <div class="role-list">
          <button v-for="item in visibleRoles" :key="item.code" class="role" :aria-pressed="role.code === item.code"
            :title="item.name" @click="select(item)">
            <span v-if="item.code === 'admin'" class="inline">
              <i class="el-icon-lock" aria-hidden="true"></i>超管默认全权
            </span>
            <template v-else>
              <span>{{ item.name }}</span>
              <span v-if="!item.has_ai_workspace" class="badge slate">未开工作台</span>
              <span class="count">{{ role.code === item.code ? selected.length : item.tool_codes.length }}</span>
            </template>
          </button>
        </div>
        <ai-mcp-pager v-if="editableRoles.length > size" :page="rolePage" :size="size" :total="editableRoles.length"
          @change="rolePage = $event" />
      </nav>

      <section class="tools">
        <header class="mcp-controls">
          <div class="inline top-line">
            <strong>{{ role.name }}</strong>
            <span class="badge green">已选 {{ selected.length }} / {{ tools.length }}</span>
            <div v-if="!readOnly" class="inline shortcuts">
              <button class="link-btn" :disabled="!filtered.length" @click="apply('all')">{{ keyword ? '全选匹配' : '全选' }}</button>
              <button class="link-btn" :disabled="!hasDefaults" title="仅恢复匹配的内置工具，保留自定义工具和对外 MCP 设置"
                @click="apply('default')">恢复岗位推荐</button>
              <button class="link-btn" :disabled="!filtered.length" @click="apply('none')">{{ keyword ? '清空匹配' : '清空' }}</button>
            </div>
            <div class="search-box">
              <i class="el-icon-search" aria-hidden="true"></i>
              <input v-model.trim="keyword" type="search" placeholder="搜索工具名称或编码" aria-label="搜索工具名称或编码">
              <button v-if="keyword" aria-label="清空搜索" @click="keyword = ''">×</button>
            </div>
          </div>
          <p v-if="readOnly">超管默认全权，当前为只读视图。</p>
          <p v-else>
            <span v-if="!role.has_ai_workspace" class="remark">分配工具不会开通工作台。</span>
            勾选仅影响当前角色。对外 MCP 开关影响所有角色在「我的密钥」中申请该工具。
          </p>
        </header>
        <div ref="list" class="tool-list">
          <div v-if="!filtered.length" class="state">{{ keyword ? '没有匹配的工具' : '暂无可分配工具' }}</div>
          <article v-for="tool in visibleTools" :key="tool.code" class="tool">
            <label class="tool-choice">
              <input v-model="tool.bound" type="checkbox" :disabled="readOnly" :aria-label="tool.name">
              <span>
                <span class="inline title-line">
                  <strong :title="tool.code">{{ tool.name }}</strong>
                  <span class="badge" :class="tool.security_level === 'L2' ? 'amber' : 'green'">{{ tool.security_level }}</span>
                  <span class="badge slate">{{ sources[tool.source_type] }}</span>
                </span>
                <span class="description" :title="tool.description || tool.code">{{ tool.description || tool.code }}</span>
              </span>
            </label>
            <div class="external">
              <div class="inline">
                对外 MCP
                <label class="switch">
                  <input v-model="tool.external" type="checkbox" :disabled="readOnly || tool.external_mcp_locked"
                    :aria-label="tool.name + ' 对外 MCP（所有角色）'">
                  <span class="slider"></span>
                </label>
              </div>
              <span v-if="tool.external_mcp_locked" class="sub-text">远程 MCP 禁止转发</span>
            </div>
            <p v-if="!tool.bound && tool.matches.length" class="remark">
              该角色已拥有菜单权限（{{ tool.matches.join('、') }}），{{ role.has_ai_workspace ? '' : '开通工作台后，' }}不勾选角色仍可通过菜单权限使用。如需彻底禁止请到单个工具编辑中移除菜单权限。
            </p>
          </article>
        </div>
        <ai-mcp-pager v-if="filtered.length > size" :page="page" :size="size" :total="filtered.length" @change="page = $event" />
        <div class="rules">
          <p><i class="el-icon-lock" aria-hidden="true"></i> 个人知识库和个人记忆随 AI 工作台自动生效。钉钉考勤仅限网页工作台，L3 成本分析工具仅按 ai.cost.analyze 专权开放，均不参与批量分配。</p>
          <p>企业知识库仅支持只读检索，严禁在 AI 工作台上传或修改企业知识库。如需向企业知识库入库资料，请使用专用 SKILL 工具（AI 工作台仅支持对话临时附件与本人私有的「我的个人知识库」）。</p>
        </div>
      </section>
    </div>

    <div slot="footer" class="dialog-foot">
      <template v-if="pending">
        <span class="status remark" role="alert">有 {{ changes }} 项未保存，是否放弃修改并{{ pending.role ? '切换至「' + pending.role.name + '」' : '关闭' }}？</span>
        <button class="btn" @click="pending = null">继续编辑</button>
        <button class="btn btn-danger-outline" @click="discard">放弃修改</button>
      </template>
      <template v-else>
        <div v-if="role" class="status" aria-live="polite">
          <span v-if="error" class="error-text" role="alert">{{ error }}</span>
          <span v-else-if="notice" class="remark">{{ notice }}</span>
          <span v-else-if="!readOnly">{{ changes ? changes + ' 项修改未保存' : '尚无修改' }}</span>
          <span v-if="externalChanges.length" class="remark">含 {{ externalChanges.length }} 项全局开关</span>
        </div>
        <button class="btn" :disabled="saving" @click="requestClose">取消</button>
        <button class="btn btn-primary" :disabled="!changes || readOnly || saving || loading" @click="save">
          <i :class="saving ? 'el-icon-loading' : 'el-icon-check'" aria-hidden="true"></i>
          {{ saving ? '保存中…' : '保存该角色分配' }}
        </button>
      </template>
    </div>
  </el-dialog>
</template>

<script>
import { getAiRoleToolBindings, saveAiRoleToolBindings } from '../../../api/erp/ai'
import AiMcpPager from './AiMcpPager.vue'
import { errorText } from './aiMcpUtils'

export default {
  name: 'AiRoleToolAssignDialog',
  components: { AiMcpPager },
  data: () => ({
    sources: { builtin: '内置', dify_kb: '知识库', erp_view: '数据视图', http_readonly: 'HTTP', mcp_remote: '远程 MCP' },
    loading: false, saving: false, error: '', notice: '', pending: null,
    roles: [], role: null, tools: [], matches: {}, keyword: '', page: 1, rolePage: 1, size: 10
  }),
  computed: {
    readOnly() { return !this.role || this.role.code === 'admin' },
    editableRoles() { return this.roles.filter(item => item.code !== 'admin') },
    visibleRoles() {
      const start = (this.rolePage - 1) * this.size
      return this.roles.filter(item => item.code === 'admin').concat(this.editableRoles.slice(start, start + this.size))
    },
    filtered() {
      const key = this.keyword.toLowerCase()
      return this.tools.filter(tool => (tool.name + ' ' + tool.code).toLowerCase().includes(key))
    },
    visibleTools() {
      const start = (this.page - 1) * this.size
      return this.filtered.slice(start, start + this.size)
    },
    hasDefaults() { return this.filtered.some(tool => tool.source_type === 'builtin') },
    selected() { return this.tools.filter(tool => tool.bound) },
    externalChanges() { return this.tools.filter(tool => !tool.external_mcp_locked && tool.external !== tool.allow_external_mcp) },
    changes() { return this.tools.filter(tool => tool.bound !== tool.initial).length + this.externalChanges.length }
  },
  watch: {
    keyword() { this.resetList() },
    page() { this.scrollTop() },
    changes() { this.notice = '' }
  },
  created() { this.load() },
  methods: {
    scrollTop() {
      if (this.$refs.list) this.$refs.list.scrollTop = 0
    },
    resetList() {
      this.page = 1
      this.scrollTop()
    },
    async load() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      const current = this.role?.code
      this.role = null
      this.tools = []
      try {
        const { data } = await getAiRoleToolBindings()
        if (this._isDestroyed) return
        const { roles, tools, role_perm_matches } = data.data
        this.roles = roles
        this.matches = role_perm_matches
        this.tools = tools
        const target = this.roles.find(item => item.code === current) || this.editableRoles[0] || this.roles[0]
        if (target) {
          this.rolePage = Math.max(1, Math.floor(this.editableRoles.indexOf(target) / this.size) + 1)
          this.edit(target)
        }
      } catch (err) {
        if (this._isDestroyed) return
        if (err.response?.status === 403) this.$emit('forbidden')
        else this.error = errorText(err)
      } finally {
        this.loading = false
      }
    },
    edit(role) {
      this.role = role
      this.keyword = this.notice = this.error = ''
      this.resetList()
      this.tools = this.tools.map(tool => {
        const bound = this.readOnly || role.tool_codes.includes(tool.code)
        return {
          ...tool, bound, initial: bound, external: tool.allow_external_mcp,
          matches: this.matches[role.code]?.[tool.code] || []
        }
      })
    },
    select(role) {
      if (this.saving || this.role.code === role.code) return
      if (this.changes) this.pending = { role }
      else this.edit(role)
    },
    requestClose() {
      if (this.saving) return
      if (this.changes) this.pending = {}
      else this.$emit('close')
    },
    discard() {
      const { role } = this.pending
      this.pending = null
      if (role) this.edit(role)
      else this.$emit('close')
    },
    apply(action) {
      if (this.readOnly || this.saving) return
      // 搜索时只批量操作匹配项。恢复岗位推荐只调整内置工具绑定，不覆盖自定义工具和全局开关。
      for (const tool of this.filtered) {
        if (action !== 'default') tool.bound = action === 'all'
        else if (tool.source_type === 'builtin') tool.bound = tool.default_allowed_roles.includes(this.role.code)
      }
    },
    async save() {
      if (this.readOnly || !this.changes || this.saving || this.pending) return
      this.saving = true
      this.error = ''
      try {
        // 这是该角色的完整分配，不能只提交当前搜索结果或当前页。未落库内置工具的初始版本为 0。
        const payload = {
          role_code: this.role.code, tool_codes: this.selected.map(tool => tool.code),
          expected_versions: Object.fromEntries(this.tools.map(tool => [tool.code, tool.business_version]))
        }
        if (this.externalChanges.length) {
          payload.external_mcp = Object.fromEntries(this.externalChanges.map(tool => [tool.code, tool.external]))
        }
        await saveAiRoleToolBindings(payload)
        if (!this._isDestroyed) this.$emit('saved')
      } catch (err) {
        if (this._isDestroyed) return
        if (err.response?.status === 403) this.$emit('forbidden')
        else if (err.response?.status === 409) {
          this.$emit('stale')
          await this.load()
          this.notice = '分配已被其他人修改，已重新加载，请核对后再保存。'
        } else this.error = errorText(err)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.mcp-dialog.role-tools {
  --green-hover: #00733d;
}
.role-tools ::v-deep .el-dialog:not(.is-fullscreen) {
  height: min(750px, 85vh);
}
.role-tools ::v-deep .el-dialog:not(.is-fullscreen) > .el-dialog__body {
  padding: 0;
}
.state {
  display: grid;
  justify-items: center;
  align-content: center;
  color: var(--text-sub);
  padding: 28px 16px;
  gap: 12px;
  margin: auto;
}
.assignment {
  display: grid;
  grid-template-columns: 232px minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  height: 100%;
  min-height: 0;
}
.roles,
.tool-list {
  overflow-y: auto;
  overscroll-behavior: contain;
}
.roles {
  padding: 12px;
  background: #f8faf9;
  border-right: 1px solid var(--border);
}
.role-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 3px;
}
.role,
.side-title {
  display: flex;
  gap: 5px;
  align-items: center;
  justify-content: space-between;
  padding: 6px 8px;
}
.side-title {
  font-size: 12px;
  color: var(--text-sub);
}
.role {
  font: inherit;
  border: 1px solid transparent;
  border-radius: 8px;
  text-align: left;
  background: transparent;
  color: #334155;
}
.role:hover,
.role[aria-pressed="true"] {
  color: var(--green-hover);
  background: #edf8f1;
}
.role[aria-pressed="true"] {
  font-weight: 600;
  border-color: #b6dfcb;
}
.count {
  flex: none;
  min-width: 24px;
  padding: 0 6px;
  font-size: 12px;
  text-align: center;
  border-radius: 12px;
  font-variant-numeric: tabular-nums;
  background: #e9eeec;
  color: #52625b;
}
.role[aria-pressed="true"] .count {
  color: white;
  background: var(--green);
}
.tools {
  display: flex;
  flex-direction: column;
  min-height: 0;
}
header,
.tools .pager,
.rules {
  flex: none;
  padding: 10px 16px;
}
header {
  border-bottom: 1px solid var(--border);
}
.top-line strong {
  font-size: 15px;
}
.shortcuts {
  gap: 3px;
}
.top-line .search-box {
  flex: 1 1 164px;
  margin-left: auto;
  max-width: 220px;
}
.tool-list {
  flex: 1;
  padding: 0 16px;
}
.tool {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 2px 16px;
  padding: 10px 0;
  border-bottom: 1px solid #edf1ef;
}
.tool:last-child {
  border-bottom: 0;
}
.tool-choice {
  display: grid;
  grid-template-columns: 15px minmax(0, 1fr);
  gap: 9px;
  cursor: pointer;
}
.tool-choice input {
  margin: 4px 0 0;
  width: 15px;
  height: 15px;
  cursor: inherit;
}
.tool-choice:has(input:disabled) {
  cursor: default;
}
.tool-choice:hover strong {
  color: var(--green-hover);
}
.title-line .badge,
.role .badge {
  flex: none;
  padding: 0 6px;
}
.description,
.external,
p,
.status {
  font-size: 12px;
  color: var(--text-sub);
}
.description {
  display: block;
  margin-top: 3px;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.external {
  text-align: right;
}
p {
  margin: 4px 0 0;
}
.remark {
  color: var(--amber-text);
}
.tool .remark {
  grid-column: 1 / -1;
  padding-left: 24px;
}
.rules {
  border-top: 1px solid var(--border);
  background: #fcfdfd;
}
.rules p:first-child {
  margin-top: 0;
}
.status {
  margin-right: auto;
  text-align: left;
}
.status span + span {
  margin-left: 8px;
}
@media (max-width: 960px) {
  .assignment {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: auto minmax(0, 1fr);
  }
  .roles {
    max-height: 156px;
    border-right: none;
    border-bottom: 1px solid var(--border);
    padding: 8px 12px;
  }
  .role-list {
    grid-template-columns: repeat(auto-fit, minmax(min(196px, 100%), 1fr));
  }
  .role {
    padding-block: 4px;
  }
  .side-title {
    display: none;
  }
}
@media (max-width: 780px), (max-height: 640px) {
  .assignment {
    height: auto;
    grid-template-rows: auto;
  }
  .tool-list {
    flex: none;
  }
  .roles {
    max-height: 128px;
  }
  .top-line .search-box {
    max-width: none;
  }
}
@media (max-width: 520px) {
  .tool {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }
  .external {
    padding-left: 24px;
    text-align: left;
  }
  .status {
    flex-basis: 100%;
  }
}
</style>
