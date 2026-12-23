<template>
  <div class="crm-page">
    <header class="crm-head"><span class="crm-head-icon"><i class="el-icon-user" /></span><h1>团队管理</h1></header>
    <el-tabs v-model="tab" @tab-click="search"><el-tab-pane label="销售人员" name="staff" /><el-tab-pane v-if="abilities.grant" label="分配授权" name="grants" /><el-tab-pane v-if="abilities.grant" label="销售代班" name="sales-delegations" /></el-tabs>
    <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon />
    <div v-if="tab !== 'sales-delegations'" v-loading="initialLoading" class="team-layout">
      <aside v-if="tab === 'staff'" class="crm-box team-departments"><h3 class="crm-section-title">部门组织</h3><el-tree :data="departmentTree" node-key="id" :props="{ label: 'name', children: 'children' }" default-expand-all highlight-current :expand-on-click-node="false" @node-click="chooseDepartment" /><el-button v-if="query.department_id" type="text" size="small" @click="chooseDepartment({id:null})">全部授权部门</el-button></aside>
      <section class="team-main">
        <div class="crm-inline team-toolbar">
          <span class="crm-muted">{{ tab === 'staff' ? departmentName + ' · 销售 ' + total + ' 人' : 'CRM 分配授权' }}</span>
          <el-button
            v-if="tab === 'staff' && abilities.capability" class="crm-actions profile-refresh" size="small" icon="el-icon-refresh"
            :title="'刷新' + departmentName + '内的有效销售，每次最多 10 人'" :loading="teamRefreshing" @click="refreshTeamSuggestions"
          >AI 刷新画像建议</el-button>
          <el-button v-if="tab === 'grants' && abilities.grant" class="crm-actions" size="small" type="success" icon="el-icon-plus" @click="openGrant()">新增授权</el-button>
        </div>
        <section class="crm-filters">
          <el-input v-model.trim="query.keyword" size="small" clearable :placeholder="tab === 'staff' ? '销售姓名 / 能力标签' : '授权对象姓名'" @keyup.enter.native="search" />
          <label v-if="tab === 'staff'">承接状态
            <el-select popper-class="crm-select-popper" v-model="query.accepting" size="small" clearable placeholder="全部" @change="search">
              <el-option label="可接收" :value="1" />
              <el-option label="暂停接收" :value="0" />
              <el-option label="已停用" value="disabled" />
            </el-select>
          </label>
          <label v-else>授权状态<el-select popper-class="crm-select-popper" v-model="query.status" size="small" clearable placeholder="全部" @change="search"><el-option label="启用" value="active" /><el-option label="停用" value="disabled" /></el-select></label>
          <el-button size="small" type="success" @click="search">查询</el-button>
          <el-button size="small" @click="reset">重置</el-button>
        </section>
        <section class="crm-card">
          <el-table v-if="tab === 'staff'" key="staff" v-loading="loading" :data="rows" size="small">
            <el-table-column prop="name" label="销售姓名" min-width="76" />
            <el-table-column prop="department_name" label="所属小组" min-width="94" />
            <el-table-column label="负责区域" min-width="78"><template slot-scope="{row}">{{ row.region || '—' }}</template></el-table-column>
            <el-table-column label="能力标签" min-width="124">
              <template slot-scope="{row}">
                <el-tag v-for="tag in tags(row)" :key="tag" type="success" size="mini" class="crm-tag team-tag">{{ tag }}</el-tag>
                <button
                  v-if="row.ai_suggestion_count > 0" type="button" class="suggestion-badge" :disabled="!abilities.capability"
                  :title="row.ai_suggestions_updated_at ? '最近刷新 ' + row.ai_suggestions_updated_at : '待确认画像建议'"
                  @click="openCapability(row)"
                >AI 建议 +{{ row.ai_suggestion_count }}</button>
                <span v-else-if="!tags(row).length">—</span>
              </template>
            </el-table-column>
            <el-table-column label="在跟商机" min-width="74" align="right"><template slot-scope="{row}">{{ count(row.open_opportunities) }}</template></el-table-column>
            <el-table-column label="待接收线索" min-width="86" align="right"><template slot-scope="{row}">{{ count(row.pending_leads) }}</template></el-table-column>
            <el-table-column label="承接状态" min-width="84"><template slot-scope="{row}"><el-tag size="mini" :type="row.is_effective && row.accepting ? 'success' : 'info'">{{ !row.is_effective ? '已停用' : row.accepting ? '可接收' : '暂停接收' }}</el-tag></template></el-table-column>
            <el-table-column v-if="abilities.capability" label="操作" width="84" fixed="right"><template slot-scope="{row}"><el-button type="text" size="mini" @click="openCapability(row)">编辑能力</el-button></template></el-table-column>
          </el-table>
          <el-table v-else key="grants" v-loading="loading" :data="rows" size="small">
            <el-table-column prop="user_name" label="授权对象" min-width="130" /><el-table-column label="目标部门" min-width="160"><template slot-scope="{row}">{{ (row.department_names || []).join('、') || '—' }}</template></el-table-column><el-table-column label="来源渠道" min-width="140"><template slot-scope="{row}">{{ (row.channels || []).join('、') || '全部' }}</template></el-table-column><el-table-column label="权限" min-width="220"><template slot-scope="{row}">{{ (row.actions || []).map(actionLabel).join('、') }}</template></el-table-column>
            <el-table-column label="可分配销售" min-width="170"><template slot-scope="{row}">{{ row.assignee_mode === 'all' ? '目标部门全部可接收销售' : (row.assignee_names || []).join('、') || '—' }}</template></el-table-column><el-table-column label="有效期" min-width="160"><template slot-scope="{row}">{{ shortDate(row.effective_from) }} 至 {{ row.effective_to ? shortDate(row.effective_to) : '长期' }}<small class="crm-sub">{{ row.status === 'disabled' ? '已停用' : row.is_effective ? '生效中' : '当前未生效' }}</small></template></el-table-column>
            <el-table-column label="操作" min-width="140" fixed="right"><template slot-scope="{row}"><div class="crm-inline"><el-button type="text" size="mini" @click="openGrant(row)">编辑</el-button><el-button type="text" size="mini" :loading="switching === row.id" @click="toggleGrant(row)">{{ row.status === 'active' ? '停用' : '启用' }}</el-button></div></template></el-table-column>
          </el-table>
          <footer class="crm-pager"><el-pagination background layout="total, sizes, prev, pager, next, jumper" :total="total" :current-page.sync="query.page" :page-size.sync="query.per_page" :page-sizes="[10,20,50,100]" @size-change="search" @current-change="load" /></footer>
        </section>
      </section>
    </div>
    <crm-sales-delegations v-else-if="abilities.grant" ref="delegations" :departments="metadata.departments || []" />
    <el-dialog class="crm-dialog capability-dialog" title="编辑销售能力" :visible.sync="capability.visible" width="960px" append-to-body :close-on-click-modal="false" :before-close="closeCapability">
      <div v-loading="capability.loading">
        <p class="crm-muted capability-person">{{ capability.person.name }} / {{ capability.person.department_name }}</p>
        <section v-if="abilities.capability && !capability.loading && !capability.error" class="profile-panel">
          <header class="profile-head">
            <div class="profile-overview">
              <div class="profile-title">
                <h3>AI 业务画像建议</h3>
                <span v-if="profile.snapshot" class="crm-muted" :title="profile.snapshot.model_name || ''">
                  {{ profile.snapshot.generated_at ? '最近刷新 ' + profile.snapshot.generated_at : '尚未生成' }}
                </span>
              </div>
              <p v-if="sourceSummary" class="profile-summary">近 {{ profile.snapshot.window_days }} 天 · {{ sourceSummary }}</p>
            </div>
            <div class="profile-actions">
              <el-button
                size="mini" icon="el-icon-refresh" class="profile-refresh" :loading="profile.busy === 'refresh'"
                :disabled="profileBusy || !capability.person.is_effective" :title="capability.person.is_effective ? '' : '已停用的销售无法重新提炼'"
                @click="requestSuggestions('refresh')"
              >重新提炼</el-button>
              <el-button v-if="pendingSuggestions.length" size="mini" type="success" :disabled="profileBusy" @click="adoptSuggestions(pendingSuggestions)">一键全部采纳</el-button>
            </div>
          </header>
          <p v-if="teamRefreshing || profile.busy === 'read'" class="profile-hint" role="status">
            <i class="el-icon-loading" /> {{ teamRefreshing ? '正在批量刷新画像，完成后将自动更新建议' : '正在加载建议' }}
          </p>
          <div v-else-if="profile.error" class="profile-hint" role="alert">
            {{ profile.error }}
            <el-button type="text" size="mini" :disabled="profileBusy" @click="requestSuggestions('read')">重试</el-button>
          </div>
          <div v-else-if="pendingSuggestions.length" class="suggestion-list">
            <article v-for="item in pendingSuggestions" :key="item.id" class="suggestion-card">
              <div class="suggestion-detail">
                <div class="suggestion-labels">
                  <span class="crm-muted">{{ groupNames[item.group] }}</span>
                  <strong>{{ item.tag }}</strong>
                  <span :class="['suggestion-confidence', item.confidence]">{{ confidenceNames[item.confidence] }}置信度</span>
                </div>
                <p>{{ item.reason }}</p>
              </div>
              <div class="profile-actions">
                <el-button type="text" size="mini" :disabled="profileBusy" @click="adoptSuggestions([item])">采纳</el-button>
                <el-button type="text" size="mini" class="suggestion-dismiss" :loading="profile.dismissing === item.id" :disabled="profileBusy" @click="requestSuggestions('dismiss', item)">忽略</el-button>
              </div>
            </article>
          </div>
          <p v-else class="profile-hint">
            {{ profileHint }}
          </p>
        </section>
        <h3 class="crm-section-title">能力标签</h3>
        <el-form size="small" label-width="106px" :disabled="capability.saving || capability.loading || !!capability.error">
          <div class="crm-form-grid">
            <el-form-item v-for="group in metadata.tag_groups || []" :key="group.value" :label="group.label">
              <div class="capability-tags">
                <el-tag v-for="tag in capability.form.tags[group.value] || []" :key="tag" size="small" type="success" :closable="!capability.saving" class="crm-tag" @close="removeTag(group.value,tag)">{{ tag }}</el-tag>
                <el-input v-if="tagInput.group === group.value" ref="tagInput" v-model.trim="tagInput.value" size="mini" class="tag-input" maxlength="80" @keyup.enter.native="addTag" @blur="addTag" />
                <el-button v-else type="text" size="mini" @click="showTagInput(group.value)">+ 添加</el-button>
              </div>
            </el-form-item>
          </div>
          <h3 class="crm-section-title">确认信息</h3>
          <div class="crm-form-grid">
            <el-form-item label="标签来源" required>
              <el-select popper-class="crm-select-popper" v-model="capability.form.tag_source" filterable allow-create default-first-option @change="profile.previousSource = null">
                <el-option label="部组长确认" value="部组长确认" />
                <el-option label="本人申报后确认" value="本人申报后确认" />
                <el-option label="历史资料核实" value="历史资料核实" />
                <el-option :label="aiTagSource" :value="aiTagSource" />
              </el-select>
            </el-form-item>
            <el-form-item label="确认人"><el-input :value="(metadata.current_user || {}).name || '当前登录人员'" disabled /></el-form-item>
            <el-form-item label="确认日期" required><el-date-picker popper-class="crm-date-popper" v-model="capability.form.confirmed_at" type="date" value-format="yyyy-MM-dd" :picker-options="confirmationOptions" /></el-form-item>
            <el-form-item label="承接状态" required><el-radio-group v-model="capability.form.accepting" size="small"><el-radio-button :label="true">可接收</el-radio-button><el-radio-button :label="false">暂停接收</el-radio-button></el-radio-group></el-form-item>
            <el-form-item label="备注" class="crm-span-all"><el-input v-model.trim="capability.form.remark" type="textarea" :rows="2" maxlength="500" /></el-form-item>
          </div>
        </el-form><el-alert v-if="capability.error" :title="capability.error" type="error" :closable="false" show-icon /><div class="crm-note">能力标签由部组长确认，用于人工分配参考；在跟商机和待接收数量来自业务记录，不能手工填写。</div>
      </div>
      <span slot="footer">
        <el-button size="small" :disabled="capability.saving" @click="closeCapability">取消</el-button>
        <el-button size="small" type="success" :loading="capability.saving" :disabled="capability.loading || !!capability.error || !!profile.dismissing" @click="saveCapability">保存</el-button>
      </span>
    </el-dialog>
    <el-dialog class="crm-dialog" title="CRM 分配授权" :visible.sync="grant.visible" width="1000px" append-to-body :close-on-click-modal="false" :before-close="closeGrant">
      <el-form label-width="100px" size="small" :disabled="grant.saving">
        <el-form-item label="授权对象" required><div class="crm-inline grant-user"><el-input :value="grant.userName" readonly placeholder="选择现有账号" /><el-button v-if="!grant.form.id" @click="openUsers">选择人员</el-button></div></el-form-item>
        <el-form-item label="目标部门" required><el-checkbox-group v-model="grant.form.department_ids" @change="grantDepartmentsChanged"><el-checkbox v-for="department in grantDepartments" :key="department.id" :label="department.id">{{ department.name }}</el-checkbox></el-checkbox-group></el-form-item>
        <el-form-item label="来源渠道" required><el-checkbox v-model="grant.allChannels" :disabled="!grantLimits.all_channels" @change="grant.form.channels = []">全部渠道</el-checkbox><el-checkbox-group v-if="!grant.allChannels" v-model="grant.form.channels"><el-checkbox v-for="channel in metadata.channels || []" :key="channel.value" :label="channel.value">{{ channel.label }}</el-checkbox></el-checkbox-group></el-form-item>
        <el-form-item label="权限" required><el-checkbox-group v-model="grant.form.actions"><el-checkbox v-for="action in metadata.actions || []" :key="action.value" :label="action.value">{{ action.label }}</el-checkbox></el-checkbox-group></el-form-item>
        <el-form-item label="可分配销售" required><el-radio-group v-model="grant.form.assignee_mode" @change="loadGrantStaff"><el-radio label="all" :disabled="grantLimits.assignee_mode === 'specified'">目标部门全部可接收销售</el-radio><el-radio label="specified">指定销售</el-radio></el-radio-group></el-form-item>
        <template v-if="grant.form.assignee_mode === 'specified'">
          <div class="crm-filters"><el-input v-model.trim="grant.peopleQuery.keyword" size="small" clearable placeholder="销售姓名 / 能力标签" @keyup.enter.native="searchGrantStaff" /><el-button size="small" type="success" @click="searchGrantStaff">查询</el-button><span class="crm-muted">已选 {{ grant.form.assignee_ids.length }} 人</span></div>
          <el-table v-loading="grant.peopleLoading" :data="grant.people" size="small"><el-table-column width="44"><template slot-scope="{row}"><el-checkbox :value="grant.form.assignee_ids.includes(row.id)" :disabled="!row.is_effective" @change="selectAssignee(row.id,$event)" /></template></el-table-column><el-table-column prop="name" label="销售人员" min-width="140" /><el-table-column prop="department_name" label="所属部门" min-width="160" /><el-table-column label="承接状态" min-width="200"><template slot-scope="{row}"><el-tag size="mini" :type="row.is_effective && row.accepting ? 'success' : 'info'">{{ !row.is_effective ? '已停用' : row.accepting ? '可接收' : '暂停接收' }}</el-tag><span v-if="row.is_effective && !row.accepting" class="crm-muted"> 暂停期间分配时不可选</span></template></el-table-column></el-table>
          <div class="crm-pager"><el-pagination background layout="total, sizes, prev, pager, next" :total="grant.peopleTotal" :current-page.sync="grant.peopleQuery.page" :page-size.sync="grant.peopleQuery.per_page" :page-sizes="[10,20,50]" @size-change="searchGrantStaff" @current-change="loadGrantStaff" /></div>
          <div v-if="grant.form.assignee_ids.length" class="crm-note"><span v-for="id in grant.form.assignee_ids" :key="id"><el-tag closable type="success" size="small" class="crm-tag" @close="selectAssignee(id,false)">{{ grant.selectedNames[id] || id }}</el-tag></span></div>
        </template>
        <el-form-item label="有效期" required><div class="grant-dates"><el-date-picker popper-class="crm-date-popper" v-model="grant.form.effective_from" type="date" value-format="yyyy-MM-dd" :picker-options="grantDateOptions" /><span>至</span><el-date-picker popper-class="crm-date-popper" v-model="grant.form.effective_to" type="date" value-format="yyyy-MM-dd" :picker-options="grantDateOptions" :disabled="grant.longTerm" placeholder="长期" /><el-checkbox v-model="grant.longTerm" :disabled="!!grantLimits.effective_to" @change="grant.form.effective_to = null">长期有效</el-checkbox></div></el-form-item>
      </el-form><div class="crm-note">分配授权不增加金额、成本或其他部门客户的查看权限；停用或暂停接收的销售在分配时自动不可选。</div>
      <span slot="footer"><el-button size="small" :disabled="grant.saving" @click="closeGrant">取消</el-button><el-button size="small" type="success" :loading="grant.saving" :disabled="grant.peopleLoading" @click="saveGrant">保存授权</el-button></span>
    </el-dialog>
    <el-dialog class="crm-dialog" title="选择授权对象" :visible.sync="users.visible" width="700px" append-to-body :close-on-click-modal="false">
      <div class="crm-filters"><el-input v-model.trim="users.query.keyword" size="small" clearable placeholder="姓名 / 账号" @keyup.enter.native="searchUsers" /><el-button type="success" size="small" @click="searchUsers">查询</el-button></div><el-table v-loading="users.loading" :data="users.rows" size="small" @row-click="users.selected = $event"><el-table-column width="44"><template slot-scope="{row}"><el-radio :value="users.selected && users.selected.id" :label="row.id" @change="users.selected = row">&nbsp;</el-radio></template></el-table-column><el-table-column prop="name" label="授权对象" /></el-table><div class="crm-pager"><el-pagination background layout="total, prev, pager, next" :total="users.total" :current-page.sync="users.query.page" :page-size="10" @current-change="loadUsers" /></div><span slot="footer"><el-button size="small" @click="users.visible = false">取消</el-button><el-button size="small" type="success" :disabled="!users.selected" @click="confirmUser">确定选择</el-button></span>
    </el-dialog>
  </div>
</template>
<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { getCrmTeamMetadata, listCrmTeamStaff, getCrmTeamStaff, saveCrmStaffCapability, listCrmGrants, saveCrmGrant, listCrmTeamUsers, crmError } from '@/api/erp/crm'
import { getCrmStaffAiSuggestions, refreshCrmStaffAiSuggestions, refreshCrmTeamAiSuggestions, dismissCrmStaffAiSuggestion } from '@/api/erp/crm'
import { erpDateTime } from '@/utils/dateTime'
import CrmSalesDelegations from '@/components/crm/CrmSalesDelegations.vue'
import '@/styles/crm.css'
const sourceLabels = {
  customers: '客户', opportunities: '商机', orders: '订单商品', followups: '跟进',
  daily_reports: '日报', ai_sessions: '工作台提问', mcp_calls: '工具调用'
}
const blankProfile = () => ({ snapshot: null, busy: '', dismissing: null, error: '', adopted: [], previousSource: null })
// 与 CrmStaffTagSnapshot::key 的同组匹配规则保持一致，防止手工输入的大小写或空格差异造成重复采纳。
const tagKey = value => value.replace(/\s+/g, '').toLowerCase()
function suggestionError(error) {
  const status = error.response && error.response.status
  if (status === 429) return '同一销售每 60 秒只能提炼一次，请稍后再试。'
  if (status === 409) return crmError(error, '该销售的建议正在更新，请稍后重试。')
  if (status === 503) return crmError(error, '画像建议服务暂不可用，请稍后再试。')
  if (error.code === 'ECONNABORTED') return '获取画像建议超时，请稍后查看最新结果。'
  return crmError(error, '无法获取画像建议，请稍后重试。')
}
const blankQuery = (size = 10) => ({ keyword: '', accepting: null, status: '', department_id: null, page: 1, per_page: size })
const blankGrant = () => ({ id: null, user_legacy_id: null, department_ids: [], channels: [], actions: [], assignee_mode: 'all', assignee_ids: [], effective_from: erpDateTime(new Date().toISOString(), 10), effective_to: null, status: 'active' })
export default {
  mixins: [createTabRefreshMixin(function () {
    if (this.tab === 'sales-delegations') {
      const list = this.$refs.delegations
      if (list && !list.loading) list.load()
    } else if (!this.initialLoading && !this.loading) this.load()
  })],
  name: 'CrmTeam',
  components: { CrmSalesDelegations },
  data: () => ({
    tab: 'staff', metadata: {}, initialLoading: false, rows: [], total: 0, query: blankQuery(), loading: false, error: '',
    sequence: 0, switching: null, capSession: 0, grantSession: 0, grantPeopleSequence: 0, userSequence: 0,
    capability: { visible: false, loading: false, saving: false, error: '', person: {}, form: { tags: {} } },
    tagInput: { group: '', value: '' },
    teamRefreshing: false,
    profile: blankProfile(),
    aiTagSource: 'AI 画像提炼后确认',
    confidenceNames: { high: '高', medium: '中', low: '低' },
    grant: { visible: false, saving: false, form: blankGrant(), userName: '', allChannels: true, longTerm: true, people: [], peopleTotal: 0, peopleLoading: false, peopleQuery: { page: 1, per_page: 10, keyword: '' }, selectedNames: {} },
    users: { visible: false, loading: false, selected: null, rows: [], total: 0, query: { keyword: '', page: 1, per_page: 10 } },
    confirmationOptions: { disabledDate: date => date.getTime() > Date.now() }
  }),
  computed: {
    abilities() { return this.metadata.abilities || {} },
    groupNames() { return Object.fromEntries((this.metadata.tag_groups || []).map(group => [group.value, group.label])) },
    profileBusy() { return this.teamRefreshing || !!this.profile.busy || this.capability.saving },
    sourceSummary() {
      const counts = this.profile.snapshot && this.profile.snapshot.source_counts
      if (!counts) return ''
      return Object.keys(sourceLabels).filter(key => counts[key] > 0).map(key => `${sourceLabels[key]} ${counts[key]}`).join(' · ')
    },
    pendingSuggestions() {
      if (!this.profile.snapshot) return []
      // 仅在本地排除已加入表单的建议。删除未保存标签后建议会重新出现，列表计数仍以服务端正式档案为准。
      return this.profile.snapshot.suggestions.filter(item => {
        const tags = this.capability.form.tags[item.group]
        return tags && !tags.some(tag => tagKey(tag) === tagKey(item.tag))
      })
    },
    profileHint() {
      const snapshot = this.profile.snapshot
      if (snapshot && snapshot.suggestions.length) return '已加入下方标签，点击底部「保存」后正式生效。'
      if (!this.capability.person.is_effective) return '该销售已停用，暂无待确认建议。'
      return snapshot && snapshot.generated_at ? '暂无待确认建议，积累更多业务记录后可重新提炼。' : '点击「重新提炼」，根据近期业务记录生成建议。'
    },
    grantLimits() { return this.metadata.grant_limits || {} },
    grantDepartments() { return (this.metadata.departments || []).filter(item => (this.grantLimits.department_ids || []).includes(Number(item.id))) },
    grantDateOptions() { return { disabledDate: date => (this.grantLimits.effective_from && date.getTime() < new Date(`${this.grantLimits.effective_from}T00:00:00`).getTime()) || (this.grantLimits.effective_to && date.getTime() > new Date(`${this.grantLimits.effective_to}T23:59:59`).getTime()) } },
    departmentName() { return ((this.metadata.departments || []).find(item => item.id === this.query.department_id) || {}).name || '全部授权部门' },
    departmentTree() { const rows = (this.metadata.departments || []).map(item => ({ ...item, children: [] })); const byId = new Map(rows.map(item => [Number(item.id), item])); const roots = []; rows.forEach(item => { const parent = byId.get(Number(item.parent_id)); if (parent && parent !== item) parent.children.push(item); else roots.push(item) }); return roots }
  },
  async created() { this.initialLoading = true; try { const { data } = await getCrmTeamMetadata(); this.metadata = data.data || data; await this.load() } catch (error) { this.error = crmError(error, '团队资料加载失败') } finally { this.initialLoading = false } },
  beforeDestroy() { this.sequence += 1; this.capSession += 1; this.grantSession += 1; this.userSequence += 1 },
  methods: {
    shortDate(value) { return erpDateTime(value,10) || '—' },
    count(value) { return value === null || value === undefined ? '—' : value },
    tags(row) { return [...new Set(Object.values(row.tags || {}).flat())] },
    actionLabel(value) { return ((this.metadata.actions || []).find(item => item.value === value) || {}).label || value },
    chooseDepartment(row) { this.query.department_id = row.id; this.search() },
    search() { this.query.page = 1; this.load() },
    reset() { this.query = { ...blankQuery(this.query.per_page), department_id: this.query.department_id }; this.load() },
    async load() {
      const sequence = ++this.sequence
      if (this.tab === 'sales-delegations') { this.loading = false; this.error = ''; return }
      this.loading = true
      this.error = ''
      try {
        // 授权状态和人员承接状态分属两个页签，切换时只传当前页签的条件。
        const { accepting, status, ...base } = this.query
        const staffFilter = accepting === 'disabled' ? { status: 'disabled' } : { accepting }
        const { data } = await (this.tab === 'staff'
          ? listCrmTeamStaff({ ...base, ...staffFilter })
          : listCrmGrants({ ...base, status }))
        if (sequence !== this.sequence) return
        this.rows = data.data || []
        this.total = data.total || 0
      } catch (error) {
        if (sequence !== this.sequence) return
        this.rows = []
        this.total = 0
        this.error = crmError(error, '团队列表加载失败')
      } finally {
        if (sequence === this.sequence) this.loading = false
      }
    },
    async refreshTeamSuggestions() {
      if (this.tab !== 'staff' || !this.abilities.capability || this.teamRefreshing) return
      const scope = this.departmentName
      this.teamRefreshing = true
      try {
        const { data } = await refreshCrmTeamAiSuggestions({ department_id: this.query.department_id || undefined })
        if (this._isDestroyed) return
        const { success, skipped, failed, remaining } = data.data
        // remaining 只表示本次上限以外的人数。后端每轮按更新时间排序，并不维护跨批次进度。
        let message = `${scope}已刷新 ${success} 位销售画像建议，跳过 ${skipped} 位，失败 ${failed} 位`
        if (remaining) message += `。本轮还有 ${remaining} 位未覆盖，可再次点击继续`
        this.$message({ type: failed || skipped ? 'warning' : 'success', message, duration: 6000 })
      } catch (error) {
        if (!this._isDestroyed) this.$message.error(suggestionError(error))
      } finally {
        this.teamRefreshing = false
        if (!this._isDestroyed && this.tab === 'staff') {
          this.load()
          // 批次可能在编辑弹窗中途结束，只读回建议，不重置未保存的标签、来源和备注。
          if (this.capability.visible) this.requestSuggestions('read')
        }
      }
    },
    async openCapability(row) {
      if (!this.abilities.capability || this.tab !== 'staff') return
      const session = ++this.capSession
      this.capability = { visible: true, loading: true, saving: false, error: '', person: row, form: { tags: {} } }
      this.profile = blankProfile()
      this.tagInput = { group: '', value: '' }
      try {
        const { data } = await getCrmTeamStaff(row.id)
        if (session !== this.capSession) return
        const person = data.data || data
        this.capability.person = person
        this.capability.form = {
          tags: Object.fromEntries((this.metadata.tag_groups || []).map(group => [group.value, [...((person.tags || {})[group.value] || [])]])),
          tag_source: person.tag_source || '部组长确认', confirmed_at: erpDateTime(new Date().toISOString(), 10),
          accepting: person.accepting, remark: person.remark || '', expected_version: person.version || 0
        }
      } catch (error) {
        if (session === this.capSession) this.capability.error = crmError(error, '销售能力加载失败')
      } finally {
        if (session === this.capSession) this.capability.loading = false
      }
      if (session === this.capSession) this.requestSuggestions('read')
    },
    async requestSuggestions(action, item) {
      const { visible, loading, error, person } = this.capability
      if (!this.abilities.capability || !visible || loading || error || this.teamRefreshing || this.profile.busy) return
      if (action !== 'read' && this.capability.saving) return
      if (action === 'refresh' && !person.is_effective) return
      const session = this.capSession
      this.profile.busy = action
      this.profile.dismissing = item ? item.id : null
      this.profile.error = ''
      try {
        let response
        if (action === 'refresh') response = await refreshCrmStaffAiSuggestions(person.id, {})
        else if (action === 'dismiss') response = await dismissCrmStaffAiSuggestion(person.id, { group: item.group, tag: item.tag })
        else response = await getCrmStaffAiSuggestions(person.id)
        if (session !== this.capSession) {
          // 弹窗关闭后写操作仍可能成功。只更新列表和重新打开的同一人，不能把旧请求的快照放入新表单。
          if (action !== 'read' && !this._isDestroyed && this.tab === 'staff') {
            this.load()
            if (person.id === this.capability.person.id) this.requestSuggestions('read')
          }
          return
        }
        const snapshot = response.data.data
        if (!Array.isArray(snapshot.suggestions)) {
          // 操作成功但查看权限被收回时，写接口只返回 success，不能再展示原来的建议。
          this.profile.snapshot = null
          this.profile.error = '无法查看画像建议，请检查团队查看权限。'
          this.load()
          return
        }
        this.profile.snapshot = snapshot
        const row = this.rows.find(staff => staff.id === person.id)
        if (row) {
          row.ai_suggestion_count = snapshot.suggestions.length
          row.ai_suggestions_updated_at = snapshot.generated_at
        }
        if (this.loading && action !== 'read') this.load()
        if (action === 'dismiss') this.$message.success('已忽略该建议')
        if (action === 'refresh') this.$message.success('已刷新画像建议')
      } catch (err) {
        if (session !== this.capSession) return
        const status = err.response && err.response.status
        if (!this.profile.snapshot || [401, 403, 404].includes(status) || (action === 'dismiss' && status === 409)) {
          this.profile.snapshot = null
          this.profile.error = suggestionError(err)
        } else {
          this.$message.error(suggestionError(err))
        }
      } finally {
        if (session === this.capSession) {
          this.profile.busy = ''
          this.profile.dismissing = null
        }
      }
    },
    adoptSuggestions(items) {
      if (this.profileBusy || !this.abilities.capability || !this.capability.visible) return
      const form = this.capability.form
      let added = 0
      let full = 0
      for (const item of items) {
        const tags = form.tags[item.group]
        if (!tags || tags.some(tag => tagKey(tag) === tagKey(item.tag))) continue
        if (tags.length >= 30) { full += 1; continue }
        tags.push(item.tag)
        this.profile.adopted.push({ group: item.group, tag: item.tag })
        added += 1
      }
      if (added && (!form.tag_source || form.tag_source === '部组长确认')) {
        this.profile.previousSource = form.tag_source
        form.tag_source = this.aiTagSource
      }
      const message = added ? '已加入下方标签，点击底部「保存」后正式生效。' : ''
      if (full) this.$message.warning(`${message}每组最多 30 个标签，另有 ${full} 条建议未加入。`)
      else if (added) this.$message.success(message)
    },
    closeCapability() { if (this.capability.saving) return; this.capSession += 1; this.capability.visible = false },
    removeTag(group, value) {
      const form = this.capability.form
      form.tags[group] = form.tags[group].filter(tag => tag !== value)
      // 撤回最后一条采纳时仅还原自动切换的来源，保留手工选择和原档案中已有的 AI 来源。
      this.profile.adopted = this.profile.adopted.filter(item => item.group !== group || item.tag !== value)
      if (!this.profile.adopted.length && this.profile.previousSource !== null) {
        form.tag_source = this.profile.previousSource
        this.profile.previousSource = null
      }
    },
    showTagInput(group) { this.addTag(); this.tagInput = { group, value: '' }; this.$nextTick(() => { const input = this.$refs.tagInput; if (input) (Array.isArray(input) ? input[0] : input).focus() }) },
    addTag() { const { group, value } = this.tagInput; if (group && value && !this.capability.form.tags[group].includes(value)) this.capability.form.tags[group].push(value); this.tagInput = { group: '', value: '' } },
    async saveCapability() {
      if (this.capability.saving || this.capability.loading || this.capability.error || this.profile.dismissing) return
      this.addTag()
      if (!this.capability.form.tag_source || !this.capability.form.confirmed_at) return this.$message.warning('请填写标签来源和确认日期')
      const session = this.capSession
      this.capability.saving = true
      try {
        await saveCrmStaffCapability(this.capability.person.id, this.capability.form)
        if (session !== this.capSession) return
        this.capability.saving = false
        this.closeCapability()
        this.$message.success('销售能力已保存')
        this.load()
      } catch (error) {
        if (session === this.capSession) {
          this.capability.saving = false
          this.$message.error(crmError(error, '销售能力保存失败'))
        }
      }
    },
    async openGrant(row) {
      ++this.grantSession
      this.grant = { visible: true, saving: false, form: row ? this.grantPayload(row) : blankGrant(), userName: row ? row.user_name : '', allChannels: row ? !(row.channels || []).length : !!this.grantLimits.all_channels, longTerm: row ? !row.effective_to : !this.grantLimits.effective_to, people: [], peopleTotal: 0, peopleLoading: false, peopleQuery: { page: 1, per_page: 10, keyword: '' }, selectedNames: Object.fromEntries(row ? (row.assignees || []).map(person => [person.id, person.name]) : []) }
      if (!row) {
        if (this.grantLimits.assignee_mode === 'specified') this.grant.form.assignee_mode = 'specified'
        if (this.grantLimits.effective_from && this.grant.form.effective_from < this.grantLimits.effective_from) this.grant.form.effective_from = this.grantLimits.effective_from
        if (this.grantLimits.effective_to) this.grant.form.effective_to = this.grantLimits.effective_to
      }
      if (this.grant.form.assignee_mode === 'specified') this.loadGrantStaff()
    },
    grantPayload(row) { return { ...blankGrant(), id: row.id, user_legacy_id: row.user_legacy_id, department_ids: [...row.department_ids], channels: [...row.channels], actions: [...row.actions], assignee_mode: row.assignee_mode, assignee_ids: [...row.assignee_ids], effective_from: erpDateTime(row.effective_from,10), effective_to: row.effective_to ? erpDateTime(row.effective_to,10) : null, status: row.status, expected_version: row.version } },
    closeGrant() { if (this.grant.saving) return; this.grantSession += 1; this.grant.visible = false; this.users.visible = false; this.userSequence += 1 },
    grantDepartmentsChanged() { this.grant.form.assignee_ids = []; this.grant.selectedNames = {}; this.searchGrantStaff() },
    searchGrantStaff() { this.grant.peopleQuery.page = 1; this.loadGrantStaff() },
    async loadGrantStaff() {
      const session = this.grantSession
      const sequence = ++this.grantPeopleSequence
      if (this.grant.form.assignee_mode !== 'specified' || !this.grant.form.department_ids.length) { this.grant.people = []; this.grant.peopleTotal = 0; this.grant.peopleLoading = false; return }
      this.grant.peopleLoading = true
      try { const { data } = await listCrmTeamStaff({ ...this.grant.peopleQuery, department_ids: [...this.grant.form.department_ids], ...(this.grantLimits.assignee_mode === 'specified' ? { ids: this.grantLimits.assignee_ids || [] } : {}) }); if (session !== this.grantSession || sequence !== this.grantPeopleSequence) return; this.grant.people = data.data || []; this.grant.peopleTotal = data.total || 0; this.grant.people.forEach(person => this.$set(this.grant.selectedNames, person.id, person.name)) } catch (error) { if (session === this.grantSession && sequence === this.grantPeopleSequence) this.$message.error(crmError(error, '销售人员加载失败')) } finally { if (session === this.grantSession && sequence === this.grantPeopleSequence) this.grant.peopleLoading = false }
    },
    selectAssignee(id, checked) { this.grant.form.assignee_ids = checked ? [...new Set([...this.grant.form.assignee_ids,id])] : this.grant.form.assignee_ids.filter(value => value !== id) },
    openUsers() { this.users = { visible: true, loading: false, selected: null, rows: [], total: 0, query: { keyword: '', page: 1, per_page: 10 } }; this.loadUsers() },
    searchUsers() { this.users.query.page = 1; this.loadUsers() },
    async loadUsers() { const sequence = ++this.userSequence; this.users.loading = true; try { const { data } = await listCrmTeamUsers({ ...this.users.query }); if (sequence !== this.userSequence) return; this.users.rows = data.data || []; this.users.total = data.total || 0 } catch (error) { if (sequence === this.userSequence) this.$message.error(crmError(error, '授权对象加载失败')) } finally { if (sequence === this.userSequence) this.users.loading = false } },
    confirmUser() { if (!this.users.selected) return; this.grant.form.user_legacy_id = this.users.selected.id; this.grant.userName = this.users.selected.name; this.users.visible = false; this.userSequence += 1 },
    async saveGrant() {
      if (this.grant.saving || this.grant.peopleLoading) return
      const form = this.grant.form
      if (!form.user_legacy_id || !form.department_ids.length || !form.actions.length || !form.effective_from || (!this.grant.allChannels && !form.channels.length) || (!this.grant.longTerm && !form.effective_to) || (form.assignee_mode === 'specified' && !form.assignee_ids.length)) return this.$message.warning('请填写完整授权范围与有效期')
      const session = this.grantSession
      this.grant.saving = true
      try { await saveCrmGrant({ ...form, channels: this.grant.allChannels ? [] : form.channels, assignee_ids: form.assignee_mode === 'all' ? [] : form.assignee_ids, effective_to: this.grant.longTerm ? null : form.effective_to }); if (session !== this.grantSession) return; this.grant.visible = false; this.$message.success('分配授权已保存'); this.load() } catch (error) { if (session === this.grantSession) this.$message.error(crmError(error, '分配授权保存失败')) } finally { if (session === this.grantSession) this.grant.saving = false }
    },
    async toggleGrant(row) {
      if (this.switching) return
      const status = row.status === 'active' ? 'disabled' : 'active'
      try { await this.$confirm(`确认${status === 'disabled' ? '停用' : '启用'} ${row.user_name} 的 CRM 分配授权？`, '分配授权', { type: 'warning', confirmButtonText: '确认', cancelButtonText: '取消' }) } catch (error) { return }
      this.switching = row.id
      const payload = status === 'disabled' ? { id: row.id, expected_version: row.version, status } : { ...this.grantPayload(row), status }
      try { await saveCrmGrant(payload); this.$message.success('授权状态已更新'); this.load() } catch (error) { this.$message.error(crmError(error, '授权状态修改失败')) } finally { this.switching = null }
    }
  }
}
</script>
<style scoped>
.team-layout { display: flex; align-items: flex-start; gap: 14px; min-width: 0; }
.team-departments {
  flex: 0 0 220px;
  min-height: 330px;
  overflow: auto;
}
.team-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.team-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 12px; }
.team-toolbar .crm-muted {
  flex: 1 1 200px;
  min-width: 0;
  overflow-wrap: anywhere;
}
.profile-refresh.el-button {
  flex: none;
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbebd1;
}
.suggestion-badge {
  display: inline-block;
  margin: 2px 0;
  padding: 0 7px;
  border: 1px dashed #63b58c;
  border-radius: 12px;
  background: #f6fbf8;
  color: #00763f;
  font-size: 12px;
  line-height: 19px;
  white-space: nowrap;
  cursor: pointer;
}
.suggestion-badge:disabled {
  cursor: default;
}
.profile-refresh.el-button:not(:disabled):hover,
.profile-refresh.el-button:not(:disabled):focus,
.suggestion-badge:not(:disabled):hover,
.suggestion-badge:not(:disabled):focus-visible {
  color: #006334;
  border-color: #008b4b;
  background: #e5f8ed;
}
.profile-refresh.el-button:disabled {
  opacity: .65;
}
.capability-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
  min-width: 0;
}
.capability-person {
  margin: 0 0 12px;
  overflow-wrap: anywhere;
}
.profile-panel {
  min-width: 0;
  margin-bottom: 18px;
  padding: 12px 14px;
  background: #f6fbf8;
  border: 1px solid #dce8e1;
  border-radius: 10px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.profile-head,
.profile-title,
.profile-actions,
.suggestion-card,
.suggestion-labels,
.capability-tags {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 6px 10px;
}
.profile-title h3 {
  margin: 0;
  font-size: 14px;
  color: #006334;
}
.profile-overview,
.suggestion-detail {
  flex: 1 1 290px;
  min-width: 0;
}
.profile-summary,
.profile-hint,
.suggestion-detail p {
  margin: 4px 0 0;
  font-size: 12px;
  color: #475569;
}
.profile-actions {
  flex: 0 0 auto;
  max-width: 100%;
  margin-left: auto;
  gap: 6px 12px;
}
.profile-actions .el-button + .el-button {
  margin-left: 0;
}
.profile-actions .el-button--text:disabled {
  color: #94a3b8;
}
.profile-actions .suggestion-dismiss {
  color: #64748b;
}
.suggestion-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
  min-width: 0;
  max-height: 30vh;
  margin-top: 10px;
  overflow-y: auto;
}
.suggestion-card {
  padding: 8px 12px;
  background: #fff;
  border: 1px solid #e3eee7;
  border-radius: 8px;
}
.suggestion-labels strong {
  min-width: 0;
  font-size: 13px;
  color: #1e293b;
}
.suggestion-confidence {
  padding: 1px 8px;
  border-radius: 12px;
  background: #f1f5f9;
  color: #475569;
  font-size: 12px;
  white-space: nowrap;
}
.suggestion-confidence.high {
  background: #e5f8ed;
  color: #00763f;
}
.suggestion-confidence.low {
  background: #fffbeb;
  color: #a16207;
}
.capability-tags {
  min-height: 32px;
  gap: 0 4px;
}
.capability-tags .crm-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.tag-input { width: 130px; }
.grant-user { flex-wrap: nowrap; }
.grant-user .el-input { flex: 1; min-width: 0; }
.grant-dates { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.grant-dates .el-date-editor { flex: 1; width: auto; min-width: 150px; }
@media (max-width: 1180px) {
  .team-layout {
    flex-direction: column;
    align-items: stretch;
  }
  .team-departments {
    flex: none;
    width: 100%;
    min-height: 0;
    max-height: 240px;
  }
  .team-main {
    flex: none;
    width: 100%;
  }
  .team-main ::v-deep .el-pagination {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    row-gap: 6px;
  }
}
</style>
