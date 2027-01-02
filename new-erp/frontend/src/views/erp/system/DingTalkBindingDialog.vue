<template>
  <div v-if="visible">
    <el-dialog v-for="list in dialogs" :key="list.kind" :visible="true" append-to-body top="0"
      class="mcp-dialog binding-dialog" :width="list === staff ? '1100px' : '960px'"
      :title="list === staff ? 'ERP 员工 ↔ 钉钉账号映射' : '选择钉钉成员'"
      :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy"
      :inert="list === staff && target ? '' : null" @close="close(list)">
      <div class="inline toolbar">
        <div v-if="list === staff" class="segmented" role="group" aria-label="绑定状态">
          <button v-for="filter in filters" :key="filter.value" :disabled="busy"
            :class="{ active: status === filter.value }" :aria-pressed="status === filter.value"
            @click="status = filter.value; load(staff)">
            {{ filter.label }}<span v-if="summary[filter.count] != null"> ({{ summary[filter.count] }})</span>
          </button>
        </div>
        <strong v-else>ERP 员工 · {{ target.nickname }}（{{ target.username }}）</strong>
        <div class="search-box">
          <i class="el-icon-search" aria-hidden="true"></i>
          <input v-model="list.keyword" class="input" :aria-label="list.placeholder" :placeholder="list.placeholder"
            :disabled="busy" maxlength="120" autocomplete="off" @input="search(list, $event)" @keyup.enter="load(list)">
          <button v-if="list.keyword" class="link-btn el-icon-close" aria-label="清空搜索" :disabled="busy"
            @click.prevent="list.keyword = ''; load(list)"></button>
        </div>
        <div v-if="list === staff && canManage" class="inline">
          <button class="btn" :disabled="busy || !enabled" :aria-expanded="panel === 'match'"
            @click="togglePanel('match')">自动匹配 <i class="el-icon-arrow-down"></i></button>
          <button class="btn btn-primary" :disabled="busy || !enabled" :aria-expanded="panel === 'sync'"
            @click="togglePanel('sync')">批量回填真实手机号</button>
        </div>
        <button v-if="list === directory" class="btn" :disabled="busy || directory.loading"
          @click="load(directory, 1, true)"><i class="el-icon-refresh"></i> 刷新通讯录</button>
      </div>

      <template v-if="list === staff">
        <span v-if="canManage && !enabled" class="sub-text">保存并启用钉钉应用后，可绑定成员与回填手机号。</span>
        <div v-if="canManage && panel" class="inline options mcp-reveal">
          <div v-if="panel === 'match'">
            <strong>匹配全部待绑定员工，优先按姓名，未命中再按手机号</strong>
            <label class="inline check">
              <input v-model="matchMobile" type="checkbox" :disabled="busy">匹配时顺便回填钉钉真实手机号到 ERP
            </label>
          </div>
          <span v-else-if="panel === 'sync'">
            将用钉钉通讯录中的有效号码覆盖全部已绑定在职员工的差异手机号，不受当前筛选或页码限制。
          </span>
          <span v-else>解除 {{ pendingUnbind.nickname }}（{{ pendingUnbind.username }}）与 {{ pendingUnbind.dingtalk_name }} 的绑定？</span>
          <div class="inline">
            <button class="btn" :disabled="busy" @click="panel = ''">取消</button>
            <button class="btn" :class="panel === 'unbind' ? 'btn-danger-outline' : 'btn-primary'"
              :disabled="busy || (!enabled && panel !== 'unbind')" @click="submit(panel, pendingUnbind)">
              {{ panel === 'match' ? '开始匹配' : panel === 'sync' ? '确认回填' : '确认解绑' }}
            </button>
          </div>
        </div>
        <section v-if="matchResult" class="results" role="status">
          <div class="inline">
            <strong>匹配 {{ matchResult.matched_count }} 人 · 同步手机号 {{ matchResult.synced_count }} 人 · 未匹配 {{ matchResult.unmatched_count }} 人</strong>
            <span v-if="matchResult.ambiguous.length" class="badge amber">待人工处理 {{ matchResult.ambiguous.length }} 人</span>
            <button class="link-btn" :disabled="busy" @click="matchResult = null">收起结果</button>
          </div>
          <div v-for="item in matchResult.ambiguous" :key="item.user_legacy_id" class="inline conflict">
            <strong>{{ item.nickname }}（{{ item.username }}）</strong>
            <span>{{ item.reason }}</span>
            <button v-if="canManage" class="link-btn" :disabled="busy || !enabled" @click="choose(item)">手工绑定</button>
          </div>
        </section>
      </template>
      <label v-else class="inline check">
        <input v-model="bindMobile" type="checkbox" :disabled="busy">同时将钉钉真实手机号回填到该 ERP 员工档案
      </label>
      <div v-if="list === active && busy" class="progress" role="status">{{ progress }}</div>
      <div v-if="list === active && error" class="error-text" role="alert">{{ error }}</div>

      <div :key="list.seq" class="table-box" :aria-busy="list.loading">
        <div v-if="list.loading" role="status" aria-label="正在加载">
          <div v-for="n in 10" :key="n" class="skeleton" aria-hidden="true"></div>
        </div>
        <div v-else-if="list.error" class="empty error-text" role="alert">
          {{ list.error }} <button class="link-btn" :disabled="busy" @click="load(list, list.page)">重试</button>
        </div>
        <div v-else-if="!list.items.length" class="empty">{{ list === staff ? '没有符合条件的员工' : '没有符合条件的钉钉成员' }}</div>
        <table v-else-if="list === staff" aria-label="员工映射">
          <thead>
            <tr>
              <th>ERP 员工</th><th>部门</th><th class="phone-col">ERP / 钉钉真实手机号</th>
              <th>钉钉成员</th><th class="source-col">绑定方式</th><th class="status-col">状态</th>
              <th v-if="canManage" class="action-col">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in staff.items" :key="row.user_legacy_id">
              <td data-label="ERP 员工"><strong>{{ row.nickname || '—' }}</strong><span class="sub-text">{{ row.username }}</span></td>
              <td data-label="部门">{{ row.department_names.join('、') || '—' }}</td>
              <td data-label="手机号">
                <div><span class="phone-label">ERP</span>{{ row.mobile || '—' }}</div>
                <div><span class="phone-label">钉钉</span>{{ row.dingtalk_mobile || '—' }}
                  <span v-if="row.mobile_diff" class="badge amber">待回填</span>
                </div>
              </td>
              <td data-label="钉钉成员">
                <strong>{{ row.dingtalk_name || '—' }}</strong>
                <code v-if="row.bound" class="sub-text">{{ row.dingtalk_userid }}</code>
                <span class="sub-text">{{ row.dingtalk_dept_names.join('、') }}</span>
              </td>
              <td data-label="绑定方式">{{ sources[row.bind_source] || '—' }}</td>
              <td data-label="状态"><span class="badge" :class="row.bound ? 'green' : 'amber'">{{ row.bound ? '已绑定' : '待绑定' }}</span></td>
              <td v-if="canManage" data-label="操作">
                <div class="inline actions">
                  <button v-if="row.mobile_diff" class="link-btn" :disabled="busy || !enabled" @click="submit('single', row)">回填手机号</button>
                  <button class="link-btn" :disabled="busy || !enabled" @click="choose(row)">{{ row.bound ? '改绑' : '手工绑定' }}</button>
                  <button v-if="row.bound" class="link-btn danger" :disabled="busy" @click="togglePanel('unbind', row)">解绑</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <table v-else aria-label="钉钉通讯录">
          <thead>
            <tr>
              <th>真实姓名</th><th>真实手机号</th><th>钉钉部门</th><th>userid</th><th>占用情况</th><th class="pick-col">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="member in directory.items" :key="member.userid">
              <td data-label="真实姓名"><strong>{{ member.name }}</strong></td>
              <td data-label="真实手机号">{{ member.mobile || '—' }}</td>
              <td data-label="钉钉部门">{{ member.dept_names.join('、') || '—' }}</td>
              <td data-label="userid"><code>{{ member.userid }}</code></td>
              <td data-label="占用情况">
                <span v-if="!member.bound" class="badge green">可绑定</span>
                <span v-else-if="String(member.bound_user_legacy_id) === String(target.user_legacy_id)" class="badge slate">当前绑定</span>
                <span v-else>已绑定 · {{ member.bound_user_name || member.bound_user_legacy_id }}</span>
              </td>
              <td data-label="操作">
                <button class="btn btn-primary" :disabled="busy || member.bound || !canManage || !enabled"
                  @click="submit('bind', member)">确认绑定</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <ai-mcp-pager slot="footer" :page="list.page" :total="list.total" :disabled="busy || list.loading || !!list.error"
        @change="load(list, $event)" />
    </el-dialog>
  </div>
</template>

<script>
import AiMcpPager from '../ai/AiMcpPager.vue'
import { listDingTalkDirectory, listDingTalkBindings, autoMatchDingTalkBindings } from '../../../api/erp/thirdPartyService'
import { syncDingTalkMobiles, bindDingTalkUser, unbindDingTalkUser } from '../../../api/erp/thirdPartyService'

function createList(kind) {
  const placeholder = kind === 'staff' ? '姓名 / 账号 / 手机号 / 钉钉 ID' : '姓名 / 手机号 / 部门 / userid'
  return { kind, placeholder, keyword: '', items: [], total: 0, page: 1, loading: false, error: '', timer: null, seq: 0 }
}

function invalidate(list) {
  clearTimeout(list.timer)
  list.seq++
}

export default {
  name: 'DingTalkBindingDialog',
  components: { AiMcpPager },
  props: {
    canManage: Boolean,
    enabled: Boolean,
    summary: { type: Object, required: true }
  },
  data() {
    return {
      visible: false,
      staff: createList('staff'),
      directory: createList('directory'),
      filters: [
        { value: 'all', label: '全部', count: 'total_staff' },
        { value: 'bound', label: '已绑定', count: 'bound_count' },
        { value: 'unbound', label: '待绑定', count: 'unbound_count' },
        { value: 'mobile_diff', label: '手机号不一致', count: 'mobile_diff_count' }
      ],
      sources: { auto_name: '按姓名自动', auto_mobile: '按手机自动', auto_stream: '通讯录自动同步', manual: '人工' },
      status: 'all', panel: '', pendingUnbind: null, target: null, matchResult: null,
      matchMobile: true, bindMobile: true, progress: '', error: ''
    }
  },
  computed: {
    busy() {
      return !!this.progress
    },
    dialogs() {
      return this.target ? [this.staff, this.directory] : [this.staff]
    },
    active() {
      return this.target ? this.directory : this.staff
    }
  },
  beforeDestroy() {
    invalidate(this.staff)
    invalidate(this.directory)
  },
  methods: {
    open(mode = 'list') {
      if (this.visible) return
      this.visible = true
      this.panel = this.canManage && this.enabled && ['match', 'sync'].includes(mode) ? mode : ''
      this.load(this.staff)
    },
    close(list) {
      if (this.busy || list !== this.active) return
      invalidate(list)
      this.error = ''
      if (list === this.directory) {
        this.clearDirectory()
      } else {
        this.visible = false
        this.status = 'all'
        this.panel = ''
        this.pendingUnbind = null
        this.matchResult = null
        this.matchMobile = true
        this.staff = createList('staff')
      }
    },
    clearDirectory() {
      this.target = null
      this.directory = createList('directory')
    },
    resetQuery(list) {
      invalidate(list)
      if (list === this.active) this.error = ''
      if (list === this.staff && this.panel === 'unbind') {
        this.panel = ''
        this.pendingUnbind = null
      }
    },
    search(list, event) {
      if (event.isComposing) return
      // 防抖等待期间也要立即禁用旧行，避免把前一关键词下的成员绑定给当前员工。
      this.resetQuery(list)
      list.loading = true
      list.timer = setTimeout(() => this.load(list), 300)
    },
    async load(list, page = 1, refresh = false) {
      if (this._isDestroyed || (list === this.directory && !this.enabled)) return
      this.resetQuery(list)
      const seq = list.seq
      Object.assign(list, { page, loading: true, error: '' })
      const params = { page, per_page: 10, keyword: list.keyword.trim() }
      try {
        const { data } = list === this.staff
          ? await listDingTalkBindings({ ...params, status: this.status })
          : await listDingTalkDirectory({ ...params, refresh: refresh ? 1 : 0 })
        if (seq !== list.seq) return
        const { total, items } = data.data
        // 解绑、回填等可能移除筛选结果的最后一条，保留筛选并退到实际末页。
        const last = Math.max(1, Math.ceil(total / params.per_page))
        if (page > last) return this.load(list, last)
        Object.assign(list, { total, items })
      } catch (err) {
        if (seq !== list.seq) return
        list.items = []
        list.total = 0
        list.error = err.userMessage || '查询失败，请稍后重试'
      } finally {
        if (seq === list.seq) list.loading = false
      }
    },
    togglePanel(mode, row = null) {
      this.error = ''
      this.panel = this.panel === mode && this.pendingUnbind === row ? '' : mode
      this.pendingUnbind = row
    },
    choose(row) {
      if (this.busy || !this.canManage || !this.enabled) return
      this.panel = ''
      this.pendingUnbind = null
      this.target = row
      this.bindMobile = true
      this.load(this.directory)
    },
    async submit(action, row) {
      if (this.busy || !this.canManage || (!this.enabled && action !== 'unbind')) return
      this.error = ''
      this.progress = action === 'unbind' ? '正在解绑…' : '正在核对钉钉通讯录…'
      try {
        if (action === 'match') {
          const { data } = await autoMatchDingTalkBindings({ sync_mobile: this.matchMobile })
          this.matchResult = data.data
        } else if (action === 'bind') {
          if (!this.target || row.bound) return
          const id = this.target.user_legacy_id
          const { data } = await bindDingTalkUser(id, { dingtalk_userid: row.userid, sync_mobile: this.bindMobile })
          if (this.matchResult) {
            this.matchResult.ambiguous = this.matchResult.ambiguous.filter(item => item.user_legacy_id !== id)
          }
          this.clearDirectory()
          this.$message.success(data.data.mobile_synced ? '绑定成功，已回填手机号' : '绑定成功，手机号未变更')
        } else if (action === 'unbind') {
          await unbindDingTalkUser(row.user_legacy_id)
          this.$message.success('已解除钉钉账号绑定')
        } else if (action === 'single' || action === 'sync') {
          // 只有明确确认的批量操作才允许发送空对象，单行缺少 ID 时绝不能降级为全员回填。
          const payload = action === 'sync' ? {} : { user_legacy_ids: [row.user_legacy_id] }
          const { data } = await syncDingTalkMobiles(payload)
          const result = data.data
          this.$message({
            type: result.skipped_count ? 'warning' : 'success',
            message: `已回填 ${result.synced_count} 人，跳过 ${result.skipped_count} 人`
          })
        } else return
        this.panel = ''
        this.pendingUnbind = null
        this.$emit('changed')
        this.load(this.staff, this.staff.page)
      } catch (err) {
        this.error = err.response ? err.userMessage || '操作失败' : '操作结果未确认，请先刷新核对。'
      } finally {
        this.progress = ''
      }
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped>
.binding-dialog >>> .el-dialog:not(.is-fullscreen) {
  height: min(680px, 85vh);
}

.binding-dialog >>> .el-dialog__body {
  padding: 16px 20px;
  gap: 12px;
}

.toolbar,
.options {
  justify-content: space-between;
}

.search-box {
  position: relative;
  flex: 1 1 214px;
  max-width: 360px;
}

.search-box .input {
  width: 100%;
  padding: 7px 28px;
}

.search-box i,
.search-box button {
  position: absolute;
  top: 50%;
  translate: 0 -50%;
}

.search-box i {
  left: 10px;
  color: var(--text-sub);
}

.search-box button {
  right: 5px;
}

.options,
.results {
  border: 1px solid var(--green-border);
  border-radius: 8px;
  padding: 8px 12px;
  background: var(--green-soft);
  color: var(--green-text);
  font-size: 12px;
}

.results {
  max-height: 130px;
  overflow-y: auto;
}

.conflict {
  margin-top: 6px;
  color: var(--amber-text);
}

.check {
  cursor: pointer;
  font-size: 12px;
}

.check input {
  margin: 0;
}

.progress {
  font-size: 12px;
  color: var(--green-hover);
}

.binding-dialog >>> .el-dialog__body > .table-box {
  flex: 1 1 auto;
  min-height: min(200px, 32vh);
  overflow-y: auto;
  border-radius: 9px;
  border: 1px solid #e2ebe6;
}

table {
  table-layout: fixed;
  border-collapse: separate;
  border-spacing: 0;
  width: 100%;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
  text-align: left;
}

th,
td {
  padding: 8px 10px;
  border-bottom: 1px solid #edf2ee;
}

th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f6f9f7;
  color: #475569;
  font-weight: 600;
}

tbody tr:hover {
  background: #f5fbf7;
}

.phone-col {
  width: 204px;
}

.phone-label {
  display: inline-block;
  width: 34px;
  color: var(--text-sub);
}

.source-col {
  width: 88px;
}

.status-col {
  width: 78px;
}

.action-col {
  width: 184px;
}

.actions {
  gap: 8px;
}

.actions .link-btn {
  white-space: nowrap;
}

.pick-col {
  width: 112px;
}

.empty {
  padding: 48px 12px;
  text-align: center;
}

.skeleton {
  position: relative;
  overflow: hidden;
  height: 56px;
  background:
    linear-gradient(#deede5, #deede5) left 12px top 13px / 45% 10px no-repeat,
    linear-gradient(#e7f2ec, #e7f2ec) left 12px bottom 13px / 64% 8px no-repeat,
    linear-gradient(#e1f0e7, #e1f0e7) right 12px center / 16% 16px no-repeat;
}

.skeleton::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(105deg, transparent 15%, rgba(0, 139, 75, .05) 38%, rgba(255, 255, 255, .88) 52%, transparent 80%);
  animation: binding-shimmer 1.4s ease-in-out infinite;
}

@keyframes binding-shimmer {
  from {
    transform: translateX(-100%);
  }
  to {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .skeleton::after {
    animation: none;
    display: none;
  }
}

@media (max-width: 860px) {
  .binding-dialog >>> .el-dialog__body {
    padding: 12px;
  }
  .search-box {
    max-width: none;
  }
  table,
  tbody {
    display: block;
  }
  thead {
    display: none;
  }
  tr {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
    gap: 8px;
    padding: 12px;
    border-bottom: 1px solid var(--border);
  }
  td {
    display: block;
    padding: 0;
    border: 0;
  }
  td::before {
    display: block;
    color: var(--text-sub);
    content: attr(data-label);
    font-size: 11px;
  }
}
</style>
