<template>
  <section class="mcp-page">
    <section class="page-header" :inert="dialog ? '' : null">
      <div class="header-title">
        <i class="brand-icon" :class="tab === 'models' ? 'el-icon-data-analysis' : storageOnly ? 'el-icon-folder-opened' : 'el-icon-connection'" aria-hidden="true"></i>
        <div>
          <h1>{{ tab === 'models' ? '模型权限与用量' : storageOnly ? '空间与额度管理' : 'AI 工具管理与 MCP 桥接中心' }}</h1>
          <div class="header-sub">
            <template v-if="tab === 'models'">
              <span class="scope-label">{{ modelUsageScope === 'department' ? '本部门及子部门' : '全公司' }}</span>
              {{ canManageModelPolicy ? '设置角色权限与额度，按需为员工特批' : '查看管辖员工用量与个人特批' }}
            </template>
            <template v-else-if="tab === 'storage' && canManageStorage">
              <span class="scope-label">{{ companyScope ? '全公司治理' : '本部门治理' }}</span>
              管理员工文件占用与共享额度
            </template>
            <template v-else-if="canManageTools">管理工具权限、MCP 接入与外部连接</template>
          </div>
        </div>
      </div>
      <div class="header-actions">
        <button v-if="canManageTools && tab !== 'models'" class="endpoint-pill" :class="{ copied: endpointCopied }"
          :title="endpoint" aria-label="复制 MCP 端点" @click="copyEndpoint">
          <code>{{ endpoint }}</code>
          <span class="copy-state" aria-live="polite">
            <span :aria-hidden="endpointCopied"><i class="el-icon-document-copy" aria-hidden="true"></i>复制 MCP 端点</span>
            <span :aria-hidden="!endpointCopied"><i class="el-icon-check" aria-hidden="true"></i>已复制</span>
          </span>
        </button>
        <button v-if="canUseChat" class="btn" @click="$router.push('/ai/chat')">
          <i class="el-icon-chat-dot-round" aria-hidden="true"></i>返回 AI 工作台
        </button>
      </div>
    </section>

    <div v-if="!canManage" class="panel-card empty" role="status">
      <span v-if="booting">正在获取管理权限…</span>
      <template v-else>
        <strong>{{ accessError || '当前账号没有 AI 工具、模型或员工文件空间管理权限。' }}</strong>
        <button class="btn" @click="init">重新加载</button>
      </template>
    </div>
    <template v-else>
      <section v-if="tab !== 'models'" class="kpi-grid" :aria-label="tab === 'storage' ? '员工文件空间概览' : '工具与连接概览'" :inert="dialog ? '' : null">
        <component :is="card.tab ? 'button' : 'article'" v-for="card in (tab === 'storage' ? storageCards : kpiCards)"
          :key="card.id" class="kpi-card" :class="{ accent: card.tab !== 'storage' && tab === card.tab }"
          :title="card.hint" :disabled="card.tab && (!tabs.includes(card.tab) || waitingForScope)" @click="activateCard(card)">
          <span class="kpi-label">{{ card.label }}</span>
          <span v-if="card.warning" class="kpi-icon badge amber">{{ card.warning }}</span>
          <i v-else class="kpi-icon" :class="card.icon" aria-hidden="true"></i>
          <strong class="kpi-value">{{ tab === 'storage' ? card.value : count(card.value == null ? null : kpiValues[card.id]) }}</strong>
          <span class="kpi-sub">{{ card.sub }}</span>
        </component>
      </section>

      <!-- 权限改变时立即卸载原面板，避免失权内容留在离场动画里。 -->
      <section :key="tabs.join(',')" class="panel-card" :inert="dialog ? '' : null">
        <div class="tab-bar">
          <div ref="tabs" class="tabs">
            <button v-for="key in tabs" :key="key" class="tab-btn" :class="{ active: tab === key }"
              :aria-pressed="tab === key" @click="tab = key">
              <template v-if="key === 'models'">模型权限与用量</template>
              <template v-else>{{ sections[key].name }} <span class="tab-count">{{ count(key === 'storage' ? lists.storage.scopeTotal : lists[key].total) }}</span></template>
            </button>
            <span v-if="inkStyle" class="tab-ink" :style="inkStyle" aria-hidden="true"></span>
          </div>
        </div>
        <transition name="pane-fade" mode="out-in" :css="!reducedMotion" @before-leave="disableLeavingPane">
          <div v-if="tab === 'models'" key="models">
            <ai-model-policy-panel v-if="canManageModelPolicy || modelUsageScope"
              :can-manage-model-policy="canManageModelPolicy" :model-usage-scope="modelUsageScope"
              :storage-scope="canManageStorage ? meta.permissions.storage_scope : ''" :storage-users="lists.storage.items"
              @forbidden="loseAccess('models')" />
          </div>
          <div v-else :key="tab" class="tab-pane">
            <div v-if="tab === 'dataSources' && canManageSources && builtins.length" class="inline builtins">
              <strong><i class="el-icon-lock"></i> 内置受保护</strong>
              <span v-for="item in builtins" :key="item.code" class="badge slate">{{ item.name }}</span>
            </div>
            <div v-if="catalogError && tab !== 'storage'" class="inline error-text" role="alert">
              {{ catalogError }} <button class="link-btn" @click="refreshCatalog">重新加载数据源</button>
            </div>

            <div class="filters mcp-controls" :class="{ 'tool-filters': tab === 'tools' }">
              <div class="filter-left" :inert="waitingForScope ? '' : null">
                <div class="search-box">
                  <i class="el-icon-search" aria-hidden="true"></i>
                  <input v-model="list.query.keyword" type="search" autocomplete="off"
                    :placeholder="section.search" :aria-label="section.search" :maxlength="tab === 'connectors' ? 100 : 160"
                    @input="scheduleSearch" @keyup.enter="load(tab, 1)">
                  <button v-if="list.query.keyword" aria-label="清空搜索" @click="list.query.keyword = ''; load(tab, 1)">×</button>
                </div>
                <div v-for="(options, filter) in sectionFilters" :key="filter" class="segmented" :class="{ 'source-filter': filter === 'source_type' }"
                  role="group" :aria-label="options['']">
                  <button v-for="(label, key) in options" :key="key" :aria-pressed="list.query[filter] === key"
                    :class="{ active: list.query[filter] === key }" @click="filterBy(filter, key)">{{ label }}</button>
                </div>
              </div>
              <button v-if="tab === 'storage'" class="btn" :disabled="list.loading" @click="load('storage')">
                <i class="el-icon-refresh" :class="{ spinning: list.loading }" aria-hidden="true"></i>刷新统计
              </button>
              <div v-else class="inline filter-actions">
                <button v-if="tab === 'tools' && canManageTools" class="btn assign-btn"
                  :disabled="!!Object.keys(savingTools).length" @click="open('roleTools')">
                  <i class="el-icon-user" aria-hidden="true"></i>按角色批量分配
                </button>
                <button class="btn btn-primary" :disabled="tab === 'tools' && toolEditorDisabled"
                  @click="open(section.dialog)"><i :class="tab === 'tokens' ? 'el-icon-key' : 'el-icon-plus'" aria-hidden="true"></i>{{ section.add }}</button>
              </div>
            </div>

            <div v-if="list.error" class="empty">
              <span class="error-text" role="alert">{{ list.error }}</span>
              <button class="btn" @click="load(tab)">重新加载</button>
            </div>
            <template v-else>
              <div class="table-wrap" :aria-busy="list.loading">
                <table :class="'table-' + tab">
                  <thead>
                    <tr><th v-for="column in section.columns" :key="column">{{ column }}</th></tr>
                  </thead>
                  <tbody v-if="showSkeleton" class="placeholder-rows" aria-hidden="true">
                    <tr v-for="n in 4" :key="n">
                      <td :colspan="section.columns.length">
                        <div class="skeleton-row">
                          <span v-for="bar in 5" :key="bar"></span>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="!list.items.length" class="placeholder-rows">
                    <tr><td :colspan="section.columns.length" class="empty-cell">
                      {{ filtered ? '没有符合当前条件的记录' : section.empty }}
                      <button v-if="filtered" class="link-btn" @click="reset(tab)">清空筛选</button>
                    </td></tr>
                  </tbody>
                  <tbody v-else-if="tab === 'storage' && canManageStorage">
                    <tr v-for="row in list.items" :key="row.user_legacy_id">
                      <td>
                        <div class="employee">
                          <span class="avatar" aria-hidden="true">{{ row.user_name.slice(0, 1) }}</span>
                          <div>
                            <div class="employee-name">
                              <strong>{{ row.user_name }}</strong>
                              <span class="id-tag">#{{ row.user_legacy_id }}</span>
                              <span class="username">{{ row.username }}</span>
                            </div>
                            <div v-if="row.department_names.length" class="departments" :title="row.department_names.join('、')">
                              <span v-for="(name, index) in row.department_names.slice(0, 2)" :key="index">{{ name }}</span>
                              <span v-if="row.department_names.length > 2">+{{ row.department_names.length - 2 }}</span>
                            </div>
                            <span v-else class="sub-text muted">未分配部门</span>
                          </div>
                        </div>
                      </td>
                      <td data-label="知识库">
                        <strong class="bytes" :class="{ muted: !row.personal_kb_bytes }">{{ formatStorageBytes(row.personal_kb_bytes) }}</strong>
                      </td>
                      <td data-label="对话附件">
                        <strong class="bytes" :class="{ muted: !row.chat_file_count }">{{ formatStorageBytes(row.chat_attachment_bytes) }}</strong>
                        <div v-if="row.chat_file_count" class="file-count" :title="'共 ' + row.chat_file_count + ' 份原件'">
                          图 {{ row.image_count }} · 文 {{ row.doc_count }} · 包 {{ row.archive_count }}
                        </div>
                        <span v-else class="sub-text muted">暂无附件</span>
                      </td>
                      <td data-label="总占用 / 额度">
                        <div class="usage-head">
                          <span :title="row.quota_mb + ' MB'">
                            <strong class="bytes">{{ formatStorageBytes(row.total_used_bytes) }}</strong> / {{ formatStorageQuota(row.quota_bytes) }}
                          </span>
                          <span class="usage-status">
                            {{ row.usage_percent }}%
                            <span v-if="row.is_custom_quota" class="badge green">自定义</span>
                            <span v-if="row.total_used_bytes > row.quota_bytes" class="badge red">超额</span>
                          </span>
                        </div>
                        <div class="storage-meter storage-track" :class="{ near: row.total_used_bytes * 5 >= row.quota_bytes * 4, over: row.total_used_bytes > row.quota_bytes }"
                          :style="{ '--kb': row.personal_kb_bytes, '--chat': row.chat_attachment_bytes, '--quota': row.quota_bytes }"
                          :title="'个人知识库 ' + row.personal_kb_bytes + ' B · 对话附件 ' + row.chat_attachment_bytes + ' B'"></div>
                      </td>
                      <td data-label="最近上传">
                        <span v-if="row.last_uploaded_at" class="timestamp">{{ localTime(row.last_uploaded_at) }}</span>
                        <span v-else class="muted">—</span>
                      </td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" title="调整文件空间额度" :disabled="list.loading" @click="open('quota', row)">
                            <i class="el-icon-setting" aria-hidden="true"></i>调额
                          </button>
                          <button class="link-btn" title="查看对话附件明细" :disabled="list.loading" @click="open('attachments', row)">
                            <i class="el-icon-document" aria-hidden="true"></i>明细
                          </button>
                          <button class="link-btn danger" title="清空该员工全部对话附件" :disabled="list.loading" @click="open('confirm', row)">
                            <i class="el-icon-delete" aria-hidden="true"></i>清空
                          </button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'tools'">
                    <tr v-for="row in list.items" :key="row.code">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill" :class="{ 'builtin-code': row.source_type === 'builtin' }">{{ row.code }}</span></span>
                        <span v-if="rowErrors[row.code]" class="error-text" role="alert">{{ rowErrors[row.code] }}</span>
                      </td>
                      <td><span class="badge" :class="sourceColors[row.source_type]">{{ sources[row.source_type] }}</span></td>
                      <td>{{ row.description || '—' }}</td>
                      <td>
                        <span v-if="row.security_level === 'L3'" class="badge amber"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
                        <span v-else class="badge green">{{ row.security_level }}</span>
                        <span v-if="row.source_type === 'erp_view'" class="sub-text">{{ entityName(row) }} · {{ row.config.fields.length }} 个字段</span>
                        <details v-if="row.allowed_roles.length > 2" class="sub-text">
                          <summary :title="row.allowed_roles.map(roleName).join('、')">{{ roleSummary(row.allowed_roles) }}<span class="role-total">等 {{ row.allowed_roles.length }} 个角色</span></summary>
                          {{ row.allowed_roles.map(roleName).join('、') }}
                        </details>
                        <span v-else-if="row.allowed_roles.length" class="sub-text">角色 · {{ row.allowed_roles.map(roleName).join('、') }}</span>
                        <details v-if="row.required_permissions.length > 2" class="sub-text">
                          <summary>ERP 权限 · {{ row.required_permissions.length }} 项</summary>
                          {{ row.required_permissions.join('、') }}
                        </details>
                        <span v-else-if="row.required_permissions.length" class="sub-text">ERP 权限 · {{ row.required_permissions.join('、') }}</span>
                        <span v-else-if="row.code.startsWith('erp.personal.')" class="sub-text">工作台员工 · 仅本人</span>
                        <span v-else-if="row.code === 'erp.dingtalk.attendance'" class="sub-text">按本人数据范围</span>
                        <span v-else-if="!row.allowed_roles.length" class="sub-text">{{ row.source_type === 'dify_kb' ? '未配置开放范围' : '登录员工' }}</span>
                      </td>
                      <td v-for="(label, field) in toggles" :key="field" :data-label="label">
                        <label class="switch" :title="switchHint(row, field)" :class="{ saving: savingTools[row.code] === field }"
                          :aria-busy="savingTools[row.code] === field">
                          <input type="checkbox" :aria-label="row.name + ' ' + label" :checked="!externalLock(row, field) && row[field]"
                            :disabled="switchDisabled(row, field)"
                            @change="toggle(row, field)">
                          <span class="slider"></span>
                        </label>
                        <span v-if="externalLock(row, field)" class="sub-text external-lock">{{ externalLock(row, field) }}</span>
                        <span v-else-if="row.source_type === 'mcp_remote'" class="sub-text">{{ field === 'enabled' ? '连接器管理' : '禁止转发' }}</span>
                      </td>
                      <td>
                        <div class="action-row">
                          <button v-if="row.source_type === 'mcp_remote'" class="link-btn" @click="showConnector(row)">管理勾选</button>
                          <button class="link-btn" :disabled="!!savingTools[row.code] || list.loading || toolEditorDisabled" @click="open('tool', row)">
                            {{ row.source_type === 'mcp_remote' ? '开放范围' : '编辑' }}
                          </button>
                          <button class="link-btn" :disabled="!!savingTools[row.code] || list.loading" @click="open('trial', row)">试跑</button>
                          <button v-if="['erp_view', 'dify_kb', 'http_readonly'].includes(row.source_type)" class="link-btn danger"
                            :disabled="!!savingTools[row.code] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'tokens'">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.token_prefix }}…</span> · {{ channels(row) }}</span></td>
                      <td data-label="绑定员工"><strong>{{ row.user_name_snapshot }}</strong><span class="sub-text">ID {{ row.user_legacy_id }}</span></td>
                      <td data-label="允许查询">
                        <details v-if="row.allowed_tools.length > 4">
                          <summary>共 {{ row.allowed_tools.length }} 项</summary>{{ toolNames(row.allowed_tools) }}
                        </details>
                        <span v-else>{{ toolNames(row.allowed_tools) || '无' }}</span>
                      </td>
                      <td><span class="badge green">{{ row.max_security_level }} 上限</span>
                        <span class="sub-text">{{ row.rate_limit_per_min }} 次/分钟 · {{ row.ip_whitelist.length ? '限制 IP' : '不限 IP' }}</span>
                      </td>
                      <td>{{ row.expires_at ? localTime(row.expires_at) + ' 到期' : '长期有效' }}
                        <span class="sub-text">{{ row.last_used_at ? '最近使用 ' + localTime(row.last_used_at) : '尚未使用' }} {{ row.last_used_ip }}</span>
                      </td>
                      <td><span class="badge" :class="tokenColors[row.status]">{{ section.filters.status[row.status] }}</span></td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" @click="open('guide', row)">接入说明</button>
                          <template v-if="row.status !== 'revoked'">
                            <button class="link-btn" :disabled="list.loading" @click="open('token', row)">改权限</button>
                            <button class="link-btn danger" :disabled="list.loading" @click="open('confirm', row)">吊销</button>
                          </template>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'connectors'">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.code }}</span></span></td>
                      <td><span class="badge slate">MCP Streamable HTTP</span><span class="sub-text">{{ row.endpoint_url }}</span></td>
                      <td data-label="同步 / 启用">{{ (row.discovered_tools_json || []).length }} / {{ (row.enabled_tools_json || []).length }}</td>
                      <td>
                        <span v-if="syncing[row.id]">检测并同步中…</span>
                        <template v-else-if="row.last_checked_at">
                          <span class="badge" :class="row.last_check_ok ? 'green' : 'red'">{{ row.last_check_ok ? '连通' : '失败' }}</span>
                          <span class="sub-text">{{ localTime(row.last_checked_at) }}</span>
                          <span class="sub-text" :class="{ 'error-text': !row.last_check_ok }">{{ row.last_check_message }}</span>
                        </template>
                        <span v-else>尚未检测</span>
                        <span v-if="syncErrors[row.id]" class="error-text" role="alert">{{ syncErrors[row.id] }}</span>
                      </td>
                      <td><span class="badge" :class="row.status === 'enabled' ? 'green' : 'amber'">{{ section.filters.status[row.status] }}</span></td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="sync(row)">测试并同步</button>
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="open('pick', row)">勾选工具</button>
                          <button class="link-btn" :disabled="!!syncing[row.id] || list.loading" @click="open('connector', row)">编辑</button>
                          <button class="link-btn danger" :disabled="!!syncing[row.id] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                  <tbody v-else-if="tab === 'dataSources' && canManageSources">
                    <tr v-for="row in list.items" :key="row.id">
                      <td><strong>{{ row.name }}</strong><span class="sub-text"><span class="code-pill">{{ row.code }}</span></span></td>
                      <td data-label="数据表">{{ row.table_name }}</td>
                      <td data-label="字段">{{ row.allowed_fields.length }} 个<span v-if="row.amount_fields.length" class="sub-text">金额 {{ row.amount_fields.length }} 个</span></td>
                      <td data-label="所需权限">
                        <details v-if="row.required_permissions.length > 1">
                          <summary>任一权限 · {{ row.required_permissions.length }} 项</summary>
                          {{ row.required_permissions.join(' / ') }}
                        </details>
                        <span v-else>{{ row.required_permissions[0] }}</span>
                      </td>
                      <td data-label="本人过滤">{{ row.owner_column || '不限制' }}</td>
                      <td data-label="启用">
                        <label class="switch" :class="{ saving: savingSources[row.id] }" :aria-busy="!!savingSources[row.id]">
                          <input type="checkbox" :aria-label="row.name + ' 启用'" :checked="row.enabled"
                            :disabled="!!savingSources[row.id] || list.loading" @change="toggleSource(row)">
                          <span class="slider"></span>
                        </label>
                      </td>
                      <td>
                        <div class="action-row">
                          <button class="link-btn" :disabled="!!savingSources[row.id] || list.loading" @click="open('source', row)">编辑</button>
                          <button class="link-btn danger" :disabled="!!savingSources[row.id] || list.loading" @click="open('confirm', row)">删除</button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <ai-mcp-pager :page="list.page" :total="list.total || 0" :size="list.size" :disabled="list.loading"
                sizeable @change="load(tab, $event)" @size="changeSize" />
            </template>
          </div>
        </transition>
      </section>
    </template>

    <ai-storage-quota-dialog v-if="canManageStorage && dialog === 'quota'" :row="current" :max-mb="lists.storage.kpi.max_quota_mb"
      @saved="quotaSaved" @stale="storageStale" @close="close" />
    <ai-chat-attachments-dialog v-if="canManageStorage && dialog === 'attachments'" :row="current"
      @changed="load('storage')" @stale="storageStale" @close="close" />
    <ai-tool-editor v-if="dialog === 'tool'" :row="current" :meta="meta" @saved="toolSaved" @stale="refreshCatalog"
      @forbidden="loseAccess('tools')" @toast="notify" @close="close" />
    <ai-role-tool-assign-dialog v-if="canManageTools && dialog === 'roleTools'" @close="close" @saved="bindingsSaved"
      @forbidden="loseAccess('tools')" @stale="refreshCatalog" />
    <ai-data-source-dialog v-if="canManageSources && dialog === 'source'" :row="current"
      @saved="sourceSaved" @stale="refreshSources()" @forbidden="loseAccess('dataSources')" @close="close" />
    <ai-tool-trial v-if="dialog === 'trial'" :row="current" @close="close" />
    <ai-token-dialog v-if="canIssue && (dialog === 'token' || dialog === 'guide')" :row="current" :guide="dialog === 'guide'"
      @saved="tokenSaved" @stale="load('tokens')" @toast="notify" @close="close" />
    <ai-connector-dialog v-if="dialog === 'connector' || dialog === 'pick'" :row="current" :picking="dialog === 'pick'"
      @saved="connectorSaved" @stale="load('connectors')" @toast="notify" @close="close" />

    <el-dialog v-if="dialog === 'confirm'" class="mcp-dialog" append-to-body top="0" width="480px" :visible="true"
      :title="sections[confirmTab].action" :close-on-click-modal="false" :close-on-press-escape="!confirming" :show-close="!confirming" @close="close">
      <strong v-if="confirmTab === 'storage'">确认清空 {{ current.user_name }}（编号 {{ current.user_legacy_id }}）的全部对话附件？</strong>
      <strong v-else>确认{{ sections[confirmTab].action }}「{{ current.name }}」？</strong>
      <div class="warn-box">{{ sections[confirmTab].warning }}</div>
      <div slot="footer" class="dialog-foot">
        <span v-if="confirmError" class="error-text" role="alert">{{ confirmError }}</span>
        <button class="btn" :disabled="confirming" @click="close">取消</button>
        <button class="btn btn-danger-outline" :disabled="confirming || !!confirmError" @click="confirm">{{ confirming ? '处理中…' : confirmTab === 'tokens' ? '吊销' : confirmTab === 'storage' ? '确认清空' : '删除' }}</button>
      </div>
    </el-dialog>

    <transition name="toast" :css="!reducedMotion">
      <div v-if="message" class="toast" :class="{ failed: toastFailed }" role="status">
        <i :class="toastFailed ? 'el-icon-warning-outline' : 'el-icon-circle-check'" aria-hidden="true"></i>
        <span>{{ message }}</span>
      </div>
    </transition>
  </section>
</template>

<script>
import { listAiTools, getAiToolsMeta, updateBuiltinAiTool, updateCustomAiTool, deleteCustomAiTool } from '../../../api/erp/ai'
import { listAiConnectors, deleteAiConnector, syncAiConnector, listAiTokens, revokeAiToken } from '../../../api/erp/ai'
import { listAiDataSources, updateAiDataSource, deleteAiDataSource } from '../../../api/erp/ai'
import { listAiStorageUsers, purgeAiUserChatAttachments } from '../../../api/erp/ai'
import AiChatAttachmentsDialog from './AiChatAttachmentsDialog.vue'
import AiStorageQuotaDialog from './AiStorageQuotaDialog.vue'
import AiModelPolicyPanel from './AiModelPolicyPanel.vue'
import { formatStorageBytes, formatStorageQuota } from './aiStorageFormat'
import AiDataSourceDialog from './AiDataSourceDialog.vue'
import AiToolEditor from './AiToolEditor.vue'
import AiRoleToolAssignDialog from './AiRoleToolAssignDialog.vue'
import AiToolTrial from './AiToolTrial.vue'
import AiTokenDialog from './AiTokenDialog.vue'
import AiConnectorDialog from './AiConnectorDialog.vue'
import AiMcpPager from './AiMcpPager.vue'
import { copyText, errorText, resolveAiMcpEndpoint } from './aiMcpUtils'
import { canAccessRoute, sessionAccess } from '../../../utils/routeAccess'

const sources = {
  builtin: 'ERP 内置', erp_view: '业务视图', dify_kb: 'Dify 知识库', http_readonly: '外部 HTTP', mcp_remote: '远端 MCP'
}
const sections = {
  tools: {
    name: '工具管理', search: '工具编码、名称或描述', empty: '暂无工具',
    dialog: 'tool', add: '新建工具',
    filters: {
      source_type: { '': '全部来源', ...sources },
      security_level: { '': '全部密级', L1: 'L1 一般', L2: 'L2 运营' }
    },
    columns: ['工具名称 / 编码', '来源', '用途描述', '密级与权限', '对外 MCP', '启用', '操作'],
    list: listAiTools, remove: deleteCustomAiTool, action: '删除自定义工具',
    warning: '删除后，智能体和密钥将无法调用此工具。'
  },
  tokens: {
    name: '入向连接密钥', search: '密钥名称、前缀或员工姓名', empty: '暂无密钥',
    dialog: 'token', add: '颁发新密钥',
    filters: { status: { '': '全部状态', active: '生效中', expired: '已过期', revoked: '已吊销' } },
    columns: ['密钥名称 / 前缀', '绑定员工', '授权工具', '密级 / 限流', '有效期 / 最近使用', '状态', '操作'],
    list: listAiTokens, remove: revokeAiToken, action: '吊销密钥',
    warning: '吊销后，使用此密钥的客户端将立即失去访问权限。'
  },
  connectors: {
    name: '出向 MCP 连接器', search: '连接器名称或编码', empty: '暂无连接器',
    dialog: 'connector', add: '新增外部 MCP 连接器',
    filters: { status: { '': '全部状态', enabled: '已启用', disabled: '未启用' } },
    columns: ['连接器名称 / 编码', '协议与地址', '同步 / 启用', '最近检测', '状态', '操作'],
    list: listAiConnectors, remove: deleteAiConnector, action: '删除连接器',
    warning: '删除后，同步的远端工具将一并移除。'
  },
  dataSources: {
    name: '数据源白名单', search: '编码、名称或数据表', empty: '暂无自定义白名单表',
    dialog: 'source', add: '新增白名单表',
    filters: { enabled: { '': '全部状态', enabled: '已启用', disabled: '已停用' } },
    columns: ['名称 / 编码', '数据表', '字段', '所需权限', '本人过滤', '启用', '操作'],
    list: listAiDataSources, remove: deleteAiDataSource, action: '删除白名单表',
    warning: '删除后，原编码不可复用，业务表数据保留。'
  },
  storage: {
    name: '员工文件空间', search: '员工姓名、用户名、编号或部门', empty: '当前管辖范围内暂无员工',
    filters: { filter: { '': '全部员工', has_chat: '有对话附件', over_80: '占用超 80%', custom: '已调额度' } },
    columns: ['员工与部门', '知识库占用', '对话附件占用', '总占用 / 当前额度', '最近上传', '操作'],
    list: listAiStorageUsers, action: '清空对话附件',
    warning: '将永久删除该员工所有对话中的附件和对话附件目录下的残留文件。文字聊天记录和个人知识库保留。'
  }
}

function listState(key) {
  const query = { keyword: '' }
  for (const filter of Object.keys(sections[key].filters)) query[filter] = ''
  return { query, page: 1, size: 10, total: null, scopeTotal: null, items: [], kpi: {}, loading: false, error: '', seq: 0 }
}

export default {
  name: 'AiToolsMcp',
  components: {
    AiToolEditor, AiRoleToolAssignDialog, AiToolTrial, AiTokenDialog, AiConnectorDialog, AiDataSourceDialog,
    AiMcpPager, AiStorageQuotaDialog, AiChatAttachmentsDialog, AiModelPolicyPanel
  },
  data: () => ({
    sections, sources, tab: 'tools', meta: {}, booting: false, accessError: '',
    lists: Object.fromEntries(Object.keys(sections).map(key => [key, listState(key)])),
    builtins: [], savingSources: {}, catalogBusy: false, catalogError: '', catalogSeq: 0, enabledConnectors: null,
    sourceColors: { builtin: 'slate', erp_view: 'green', dify_kb: 'dify', http_readonly: 'amber', mcp_remote: 'slate' },
    tokenColors: { active: 'green', revoked: 'red', expired: 'amber' },
    toggles: { allow_external_mcp: '允许对外 MCP', enabled: '启用' },
    connectorCount: null, rowErrors: Object.create(null), savingTools: Object.create(null), syncing: {}, syncErrors: {},
    dialog: '', current: null, confirmTab: '', confirming: false, confirmError: '', message: '', toastFailed: false,
    inkStyle: null, switchedWhileLoading: false, endpointCopied: false, reducedMotion: false,
    kpiValues: { tools: null, tokens: null, connectors: null, calls: null },
    endpoint: resolveAiMcpEndpoint()
  }),
  computed: {
    canManage() { return this.tabs.length > 0 },
    canManageModelPolicy() { return this.meta.permissions?.model_policy_manage === true },
    modelUsageScope() { return this.meta.permissions?.model_usage_scope || '' },
    canManageTools() { return !!(this.meta.permissions?.tools_manage || this.canIssue) },
    canAnalyzeCost() { return this.meta.permissions?.cost_analyze === true },
    canManageStorage() { return this.meta.permissions?.storage_manage === true },
    storageOnly() { return this.canManageStorage && !this.canManageTools },
    canUseChat() { return canAccessRoute(this.$router.resolve('/ai/chat').route, sessionAccess()) },
    storageKpi() { return this.lists.storage.kpi },
    // 首次未筛选请求负责提供管辖人数，完成前不让筛选覆盖它。加载失败可直接刷新。
    waitingForScope() { return this.tab === 'storage' && this.lists.storage.scopeTotal === null },
    companyScope() { return (this.storageKpi.scope || this.meta.permissions?.storage_scope) === 'all' },
    canIssue() { return !!this.meta.permissions?.token_manage },
    canManageSources() { return this.meta.permissions?.data_sources_manage === true },
    roleNames() { return new Map((this.meta.roles || []).map(role => [role.code, role.name])) },
    toolEditorDisabled() {
      return this.catalogBusy || !!this.catalogError || Object.keys(this.savingSources).length > 0
    },
    tabs() {
      const keys = []
      if (this.canManageTools) {
        keys.push('tools')
        if (this.canIssue) keys.push('tokens')
        keys.push('connectors')
        if (this.canManageSources) keys.push('dataSources')
      }
      if (this.canManageModelPolicy || this.modelUsageScope) keys.push('models')
      if (this.canManageStorage) keys.push('storage')
      return keys
    },
    section() { return sections[this.tab] },
    sectionFilters() {
      const filters = this.section.filters
      if (this.tab !== 'tools' || !this.canAnalyzeCost) return filters
      return { ...filters, security_level: { ...filters.security_level, L3: 'L3 机密' } }
    },
    list() { return this.lists[this.tab] },
    filtered() { return Object.values(this.list.query).some(Boolean) },
    toolStats() { return this.lists.tools.kpi },
    tokenStats() { return this.canIssue ? this.lists.tokens.kpi : {} },
    showSkeleton() { return this.list.loading && (!this.list.items.length || this.switchedWhileLoading) },
    storageCards() {
      const kpi = this.storageKpi
      const scope = this.companyScope ? '全公司' : '本部门含子部门'
      const over = '超额 ' + this.count(kpi.over_limit_users) + ' 人'
      return [
        {
          id: 'usage', tab: 'storage', filter: '', hint: '查看全部员工', icon: 'el-icon-folder-opened',
          label: '管辖总占用', value: formatStorageBytes(kpi.total_used_bytes),
          sub: scope + ' 共 ' + this.count(this.lists.storage.scopeTotal) + ' 人 · ' +
            (this.companyScope ? '已产生占用 ' : '已使用 ') + this.count(kpi.active_users) + ' 人'
        },
        {
          id: 'knowledge', label: '个人知识库占用', icon: 'el-icon-collection',
          value: formatStorageBytes(kpi.personal_kb_bytes), sub: '私有目录 ai-personal-kb/'
        },
        {
          id: 'attachments', tab: 'storage', filter: 'has_chat', hint: '查看有对话附件的员工', icon: 'el-icon-paperclip',
          label: '对话附件占用', value: formatStorageBytes(kpi.chat_attachment_bytes),
          sub: '共 ' + this.count(kpi.total_chat_files) + ' 份原件 · 删对话同步清理'
        },
        {
          id: 'quota', tab: 'storage', filter: 'over_80', hint: '查看占用超 80% 的员工', icon: 'el-icon-odometer',
          label: '默认额度与超额预警', warning: kpi.over_limit_users > 0 ? over : '',
          value: kpi.default_quota_mb == null ? '—' : formatStorageQuota(kpi.default_quota_mb * 1048576),
          sub: over + ' · 知识库与对话共用'
        }
      ]
    },
    kpiCards() {
      const tools = this.toolStats
      const tokens = this.tokenStats
      return [
        {
          id: 'tools', tab: 'tools', label: '已启用工具', icon: 'el-icon-set-up', value: tools.enabled_count,
          sub: '全部工具 · 内置 ' + this.count(tools.builtin_count) + ' · 自定义 ' + this.count(tools.custom_count)
        },
        {
          id: 'tokens', tab: 'tokens', label: '生效密钥', icon: 'el-icon-key', value: tokens.active_count,
          sub: this.canIssue ? '对外工具 ' + this.count(tools.external_count) : '无查看权限'
        },
        {
          id: 'connectors', tab: 'connectors', label: '外部 MCP 连接器', icon: 'el-icon-connection', value: this.connectorCount,
          sub: '启用 ' + this.count(this.enabledConnectors)
        },
        {
          id: 'calls', tab: 'tokens', label: '近 7 天 MCP / OpenAPI 调用', icon: 'el-icon-data-analysis', value: tokens.calls_7d,
          sub: this.canIssue ? '拦截 ' + this.count(tokens.denied_7d) + ' 次' : '无查看权限'
        }
      ]
    }
  },
  watch: {
    tabs(keys) {
      if (keys.length && !keys.includes(this.tab)) this.tab = keys[0]
      this.$nextTick(this.observeTabs)
    },
    '$route.query.tab'(key) {
      if (this.$route.path === '/ai/tools-mcp' && !this.dialog && this.tabs.length) {
        this.tab = this.tabs.includes(key) ? key : this.tabs[0]
      }
    },
    tab() {
      const storage = this.lists.storage
      if (this.tab === 'storage' && storage.total === null && !storage.loading) this.load('storage')
      this.switchedWhileLoading = !!this.list?.loading
      this.$nextTick(this.alignInk)
    },
    'list.loading'(loading) {
      if (!loading) this.switchedWhileLoading = false
    },
    kpiCards(cards, previous) {
      cards.forEach(({ id, value }, index) => {
        if (value !== previous[index].value) this.animateCount(id, value)
      })
    }
  },
  created() {
    this._timers = {}
    this._countFrames = {}
    this._motion = window.matchMedia('(prefers-reduced-motion: reduce)')
    this.reducedMotion = this._motion.matches
    this.init()
  },
  mounted() {
    this._motion.addEventListener('change', this.updateMotion)
    window.addEventListener('resize', this.alignInk)
    this.observeTabs()
  },
  beforeDestroy() {
    this._tabObserver?.disconnect()
    window.removeEventListener('resize', this.alignInk)
    this._motion.removeEventListener('change', this.updateMotion)
    for (const frame of Object.values(this._countFrames)) cancelAnimationFrame(frame)
    clearTimeout(this._copyTimer)
    for (const timer of Object.values(this._timers)) clearTimeout(timer)
    clearTimeout(this._toastTimer)
  },
  methods: {
    formatStorageBytes,
    formatStorageQuota,
    quotaSaved() {
      this.close()
      this.notify('文件空间额度已更新')
      this.load('storage')
    },
    storageStale() {
      // 单个员工调离管辖部门时只收回该员工详情，由员工列表重新判断全页权限。
      this.close()
      this.notify('员工状态或管辖范围已变化，正在刷新统计。', true)
      this.load('storage')
    },
    disableLeavingPane(el) {
      // 离场期间 tab 已指向新列表，旧面板不能再触发按钮或搜索事件。
      el.setAttribute('inert', '')
    },
    observeTabs() {
      this._tabObserver?.disconnect()
      const tabs = this.$refs.tabs
      if (!tabs || this._isDestroyed) {
        this.inkStyle = null
        return
      }
      if (window.ResizeObserver) {
        this._tabObserver = new ResizeObserver(this.alignInk)
        this._tabObserver.observe(tabs)
        // 总数更新可能只改变单个按钮宽度，整行宽度不变。
        tabs.querySelectorAll('.tab-btn').forEach(button => this._tabObserver.observe(button))
      }
      this.alignInk()
    },
    alignInk() {
      const tabs = this.$refs.tabs
      const active = tabs?.querySelector('.tab-btn.active')
      if (!active || this._isDestroyed) return
      const rect = active.getBoundingClientRect()
      const bar = tabs.getBoundingClientRect()
      // 以激活按钮所在行的底边定位。缩放 100px 基准条，滑动中不逐帧重排宽度。
      this.inkStyle = {
        transform: `translateX(${rect.left - bar.left}px) translateY(${rect.bottom - bar.bottom}px) scaleX(${rect.width / 100})`
      }
    },
    updateMotion() {
      this.reducedMotion = this._motion.matches
      if (!this.reducedMotion) return
      this.kpiCards.forEach(({ id, value }) => this.animateCount(id, value))
    },
    animateCount(id, value) {
      cancelAnimationFrame(this._countFrames[id])
      const from = this.kpiValues[id] ?? 0
      if (value == null || value === from || this.reducedMotion) {
        this.kpiValues[id] = value
        return
      }
      const start = performance.now()
      const step = now => {
        const progress = Math.min(1, Math.max(0, (now - start) / 320))
        this.kpiValues[id] = Math.round(value + (from - value) * (1 - progress) ** 3)
        if (progress < 1) this._countFrames[id] = requestAnimationFrame(step)
      }
      this._countFrames[id] = requestAnimationFrame(step)
    },
    count(value) { return value == null ? '—' : value.toLocaleString('zh-CN') },
    localTime(value) {
      return new Date(value).toLocaleString('zh-CN', { hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
    },
    entityName(row) {
      return this.meta.entities?.[row.config.entity]?.name || row.config.entity
    },
    roleName(code) {
      return this.roleNames.get(code) || code
    },
    roleSummary(codes) {
      const roles = codes.filter(code => code !== 'admin' && code !== 'department_principal')
      return (roles.length ? roles : codes).slice(0, 2).map(this.roleName).join('、')
    },
    channels(row) {
      return row.channels.map(c => c === 'mcp' ? 'MCP' : 'OpenAPI').join(' + ')
    },
    toolNames(codes) {
      const known = this.lists.tools.items
      return codes.map(code => known.find(tool => tool.code === code)?.name || code).join('、')
    },
    notify(message, failed = false) {
      if (this._isDestroyed) return
      clearTimeout(this._toastTimer)
      this.toastFailed = failed
      this.message = message
      this._toastTimer = setTimeout(() => { this.message = '' }, failed ? 4200 : 2600)
    },
    async copyEndpoint() {
      try {
        await copyText(this.endpoint)
        if (this._isDestroyed) return
        clearTimeout(this._copyTimer)
        this.endpointCopied = true
        this._copyTimer = setTimeout(() => { this.endpointCopied = false }, 1600)
      } catch {
        if (this._isDestroyed) return
        this.endpointCopied = false
        this.notify('复制失败，请手动复制 ' + this.endpoint, true)
      }
    },
    async init() {
      if (this.booting) return
      this.booting = true
      this.accessError = ''
      try {
        // 管理端可独立登录，先从元数据判权，避免触发工作台初始化或向无权限账号请求员工和密钥。
        const { data } = await getAiToolsMeta()
        if (this._isDestroyed) return
        this.meta = data.data
        if (this.canManage) {
          const requested = this.$route.query.tab
          this.tab = this.tabs.includes(requested) ? requested : this.tabs[0]
          // 模型面板独立按权限加载。仅有部门范围时绝不预取角色策略和工具目录。
          this.tabs.filter(key => key !== 'models').forEach(key => this.load(key))
        }
      } catch (err) {
        this.accessError = errorText(err)
      } finally {
        this.booting = false
      }
    },
    loseAccess(key) {
      if (!this.canManage) return
      if (key === 'models') {
        this.meta.permissions.model_policy_manage = false
        this.meta.permissions.model_usage_scope = null
        if (this.tab === key) this.tab = this.tabs[0] || 'tools'
        this.notify('当前账号已无模型用量管理权限', true)
        return
      }
      if (key === 'storage') {
        clearTimeout(this._timers.storage)
        this.meta.permissions.storage_manage = false
        this.lists.storage = listState('storage')
        if (this.tab === key) {
          this.close()
          this.tab = this.tabs[0] || 'tools'
        }
        this.notify('当前账号已无员工文件空间管理权限', true)
        return
      }
      if (key === 'dataSources') {
        clearTimeout(this._timers.dataSources)
        this.meta.permissions.data_sources_manage = false
        // 白名单管理权与工具权限独立。失权后连同工具元数据中的自定义列一起清掉。
        this.meta.entities = Object.fromEntries(Object.entries(this.meta.entities).filter(([, value]) => value.is_builtin))
        this.catalogSeq++
        this.catalogBusy = false
        this.catalogError = ''
        this.lists.dataSources = listState('dataSources')
        this.builtins = []
        if (['source', 'tool'].includes(this.dialog) || this.current?.source_type === 'erp_view' ||
            (this.dialog === 'confirm' && this.confirmTab === key)) this.close()
        if (this.tab === key) this.tab = 'tools'
        this.lists.tools = listState('tools')
        this.load('tools')
        this.notify('已无白名单管理权限', true)
        return
      }
      if (key === 'tokens') {
        // 超管始终拥有密钥管理权，密钥列表被拒绝时不能继续沿用旧的超管目录。
        if (this.canManageSources) this.loseAccess('dataSources')
        this.meta.permissions.token_manage = false
        this.lists.tokens = listState('tokens')
        if (this.dialog === 'token' || this.dialog === 'guide' || (this.dialog === 'confirm' && this.confirmTab === key)) this.close()
        if (this.tab === 'tokens') this.tab = 'tools'
        this.notify('当前账号已无密钥管理权限')
        return
      }
      const keepStorage = this.canManageStorage
      this.close()
      this.catalogSeq++
      this.catalogBusy = false
      this.catalogError = ''
      this.builtins = []
      this.enabledConnectors = null
      const department = this.modelUsageScope === 'department'
      this.meta = { permissions: {
        storage_manage: keepStorage, storage_scope: this.meta.permissions?.storage_scope,
        model_policy_manage: false, model_usage_scope: department ? 'department' : null
      } }
      this.accessError = '当前账号没有工具及连接器管理权限。'
      this.tab = this.tabs[0] || 'tools'
      for (const section of Object.keys(sections)) this.lists[section] = listState(section)
      if (keepStorage) this.load('storage')
      this.connectorCount = null
    },
    scheduleSearch(event) {
      if (event.target.composing) return
      const key = this.tab
      const prefix = this.list.query.keyword.match(/jterp_pat_[0-9a-f]{6}(?=[0-9a-f])/i)
      if (prefix) {
        this.list.query.keyword = prefix[0]
        this.notify('已自动截取密钥前缀用于搜索')
      }
      clearTimeout(this._timers[key])
      this.list.seq++
      this.list.loading = true
      this._timers[key] = setTimeout(() => this.load(key, 1), 300)
    },
    activateCard(card) {
      if (!card.tab || !this.tabs.includes(card.tab)) return
      if (card.tab !== 'storage') {
        this.tab = card.tab
        return
      }
      this.lists.storage.query.keyword = ''
      this.filterBy('filter', card.filter)
    },
    filterBy(filter, value) {
      this.list.query[filter] = value
      this.load(this.tab, 1)
    },
    changeSize(size) {
      this.list.size = size
      this.load(this.tab, 1)
    },
    reset(key) {
      this.lists[key].query = listState(key).query
      this.lists[key].size = 10
      this.load(key, 1)
    },
    async load(key, page = this.lists[key].page) {
      if (this._isDestroyed || !this.canManage || !this.tabs.includes(key)) return
      clearTimeout(this._timers[key])
      const state = this.lists[key]
      const seq = ++state.seq
      const params = { ...state.query, page, per_page: state.size }
      if (key === 'dataSources' && params.enabled) params.enabled = params.enabled === 'enabled' ? 1 : 0
      state.loading = true
      state.error = ''
      try {
        const { data } = await sections[key].list(params)
        // 每个页签独立排序请求，迟到的检索结果不能覆盖新条件或失权后的空态。
        if (this._isDestroyed || state !== this.lists[key] || seq !== state.seq) return
        const { items, total, kpi } = data.data
        const last = Math.max(1, Math.ceil(total / state.size))
        if (page > last) return this.load(key, last)
        Object.assign(state, { items, total, page, kpi: kpi || {} })
        // 接口的 total 会随过滤条件变化，页签与管辖总占用只使用未筛选人数。
        if (key === 'storage' && !params.keyword.trim() && !params.filter) state.scopeTotal = total
        if (key === 'dataSources') this.builtins = data.data.builtins
        if (key === 'connectors') {
          const unfiltered = !params.keyword.trim() && !params.status
          if (unfiltered) this.connectorCount = total
          if (unfiltered && items.length === total) {
            this.enabledConnectors = items.filter(item => item.status === 'enabled').length
          } else if (!params.keyword.trim() && params.status === 'enabled') {
            this.enabledConnectors = total
          } else if (this.enabledConnectors === null) this.refreshConnectorCount(state, seq, 'enabled')
          if (this.connectorCount === null) this.refreshConnectorCount(state, seq)
        }
      } catch (err) {
        if (this._isDestroyed || state !== this.lists[key] || seq !== state.seq) return
        if (err.response?.status === 403) return this.loseAccess(key)
        Object.assign(state, { items: [], total: null, error: errorText(err), kpi: {} })
        if (key === 'connectors' && !params.keyword.trim() && !params.status) this.connectorCount = null
      } finally {
        if (seq === state.seq) state.loading = false
      }
    },
    async refreshConnectorCount(state, seq, status = '') {
      try {
        const { data } = await listAiConnectors({ status })
        if (state !== this.lists.connectors || seq !== state.seq) return
        if (status) this.enabledConnectors = data.data.total
        else this.connectorCount = data.data.total
      } catch (err) {
        if (state !== this.lists.connectors || seq !== state.seq) return
        if (err.response?.status === 403) this.loseAccess('connectors')
        else this.notify('连接器总数加载失败，请清空筛选重试。', true)
      }
    },
    open(dialog, row = null) {
      if (dialog === 'tool' && this.toolEditorDisabled) return
      if ((dialog === 'source' || this.tab === 'dataSources' && dialog === 'confirm') && !this.canManageSources) return
      if (dialog === 'confirm') this.confirmTab = this.tab
      this.current = row
      this.dialog = dialog
      this.confirmError = ''
    },
    close() {
      this.dialog = ''
      this.current = null
    },
    externalLock(row, field) {
      if (field !== 'allow_external_mcp') return ''
      if (row.security_level === 'L3') return 'L3 禁止外放'
      return row.code === 'erp.dingtalk.attendance' ? '仅限工作台' : ''
    },
    switchDisabled(row, field) {
      return !!this.externalLock(row, field) || row.source_type === 'mcp_remote' ||
        !!this.savingTools[row.code] || this.lists.tools.loading
    },
    switchHint(row, field) {
      if (this.externalLock(row, field)) return this.externalLock(row, field)
      if (row.source_type !== 'mcp_remote') return this.toggles[field]
      return field === 'enabled' ? '请在出向连接器中勾选或停用' : '禁止将远端工具转发给外部客户端'
    },
    showConnector(row) {
      this.tab = 'connectors'
      this.list.query.status = ''
      this.list.query.keyword = row.code.split('.')[1] || ''
      this.load('connectors', 1)
    },
    async toggle(row, field) {
      if (this.switchDisabled(row, field)) return
      const previous = row[field]
      const payload = { [field]: !previous, business_version: row.business_version }
      this.$set(this.savingTools, row.code, field)
      this.$delete(this.rowErrors, row.code)
      row[field] = !previous
      try {
        const { data } = row.source_type === 'builtin'
          ? await updateBuiltinAiTool(row.code, payload)
          : await updateCustomAiTool(row.id, payload)
        Object.assign(row, data.data)
        this.notify('已更新' + this.toggles[field] + '设置')
        await this.load('tools')
      } catch (err) {
        row[field] = previous
        const reason = errorText(err)
        this.$set(this.rowErrors, row.code, reason)
        this.notify(reason, true)
        if (err.response?.status === 403) this.loseAccess('tools')
        else if (row.security_level === 'L3' && err.response?.status === 404) await this.refreshCatalog()
        else if ([404, 409].includes(err.response?.status) || !err.response) await this.load('tools')
      } finally {
        this.$delete(this.savingTools, row.code)
      }
    },
    async refreshCatalog() {
      if (!this.canManageTools || this._isDestroyed) return
      const seq = ++this.catalogSeq
      this.catalogBusy = true
      this.catalogError = ''
      this.load('tools')
      try {
        const { data } = await getAiToolsMeta()
        // 连续切换启停时只采纳最后一次目录，刷新成功前不能再按旧授权编辑。
        if (this._isDestroyed || seq !== this.catalogSeq) return
        if (this.canManageSources && !data.data.permissions.data_sources_manage) this.loseAccess('dataSources')
        if (this.canIssue && !data.data.permissions.token_manage) this.loseAccess('tokens')
        if (this.canManageStorage && !data.data.permissions.storage_manage) this.loseAccess('storage')
        const costRevoked = this.canAnalyzeCost && !data.data.permissions.cost_analyze
        this.meta = data.data
        if (!this.canManageTools && this.canManageStorage) this.loseAccess('tools')
        else if (costRevoked && this.canManageTools) {
          // 权限收回后清除旧目录和已隐藏的密级筛选，避免继续用上一次授权的数据编辑或试跑。
          if (this.current?.security_level === 'L3') this.close()
          this.lists.tools.items = []
          if (this.lists.tools.query.security_level === 'L3') this.lists.tools.query.security_level = ''
          this.load('tools', 1)
        }
      } catch (err) {
        if (this._isDestroyed || seq !== this.catalogSeq) return
        if (err.response?.status === 403) this.loseAccess('tools')
        else this.catalogError = errorText(err)
      } finally {
        if (seq === this.catalogSeq) this.catalogBusy = false
      }
    },
    refreshSources(created = false) {
      if (!this.canManageSources || this._isDestroyed) return
      if (created) this.reset('dataSources')
      else this.load('dataSources')
      this.refreshCatalog()
    },
    sourceSaved() {
      const created = !this.current
      this.close()
      this.notify('白名单表已保存')
      this.refreshSources(created)
    },
    async toggleSource(row) {
      if (!this.canManageSources || this.savingSources[row.id]) return
      const previous = row.enabled
      this.$set(this.savingSources, row.id, true)
      row.enabled = !previous
      try {
        const payload = { enabled: row.enabled, business_version: row.business_version }
        // 启停也会触发后端重算软删列，避免原列消失时无提示地扩大查询范围。
        if (row.soft_delete_column) payload.soft_delete_column = row.soft_delete_column
        const { data } = await updateAiDataSource(row.id, payload)
        Object.assign(row, data.data)
        this.notify(row.enabled ? '数据源已启用' : '数据源已停用')
        this.refreshSources()
      } catch (err) {
        row.enabled = previous
        if (err.response?.status === 403) return this.loseAccess('dataSources')
        this.notify(errorText(err), true)
        if ([404, 409].includes(err.response?.status) || !err.response) this.refreshSources()
      } finally {
        this.$delete(this.savingSources, row.id)
      }
    },
    bindingsSaved() {
      this.close()
      this.rowErrors = Object.create(null)
      this.notify('角色工具分配已保存')
      this.refreshCatalog()
    },
    toolSaved(row, trial) {
      const unchanged = this.current === row
      this.close()
      if (!unchanged) {
        this.$delete(this.rowErrors, row.code)
        this.notify('工具配置已保存')
        this.load('tools')
      }
      if (trial) this.$nextTick(() => this.open('trial', row))
    },
    tokenSaved() {
      if (this.current) this.load('tokens')
      else this.reset('tokens')
    },
    connectorSaved(row, sync) {
      const creating = !this.current
      const picking = this.dialog === 'pick'
      const unchanged = this.current === row
      this.close()
      if (unchanged && sync) return this.sync(row)
      this.enabledConnectors = null
      this.$delete(this.syncErrors, row.id)
      this.notify(picking ? '已更新工具勾选' : sync ? '连接器已保存，正在同步工具…' : '连接器已保存')
      if (creating) this.reset('connectors')
      else this.load('connectors')
      if (!creating) this.load('tools')
      if (sync) this.sync(row)
    },
    async sync(row) {
      if (this.syncing[row.id]) return
      this.$set(this.syncing, row.id, true)
      this.$delete(this.syncErrors, row.id)
      try {
        const { data } = await syncAiConnector(row.id)
        const result = data.data
        const ok = result.last_check_ok === true
        const message = result.last_check_message || (ok ? '同步成功' : '同步失败')
        Object.assign(row, result)
        this.notify(message, !ok)
        if (ok) this.load('tools')
        await this.load('connectors')
      } catch (err) {
        const reason = errorText(err)
        this.$set(this.syncErrors, row.id, reason)
        this.notify(reason, true)
        if (err.response?.status === 403) this.loseAccess('connectors')
        else await this.load('connectors')
      } finally {
        this.$delete(this.syncing, row.id)
      }
    },
    async confirm() {
      if (this.confirming || this.confirmError || !this.current) return
      const { id, business_version } = this.current
      const key = this.confirmTab
      if (key === 'dataSources' && !this.canManageSources) return
      this.confirming = true
      this.confirmError = ''
      try {
        if (key === 'storage') {
          const { data } = await purgeAiUserChatAttachments(this.current.user_legacy_id)
          this.close()
          this.notify(`已清理 ${data.data.deleted_files} 个对话附件，释放 ${formatStorageBytes(data.data.freed_bytes)}`)
          this.load('storage')
          return
        }
        await sections[key].remove(id, business_version)
        this.close()
        this.notify(sections[key].action + '成功')
        if (key === 'connectors') {
          this.load('tools')
          this.connectorCount = null
          this.enabledConnectors = null
        }
        if (key === 'dataSources') this.refreshSources()
        else this.load(key)
      } catch (err) {
        this.confirmError = errorText(err)
        if (key === 'storage' && [403, 404].includes(err.response?.status)) return this.storageStale()
        if (err.response?.status === 403) this.loseAccess(key)
        else if (key === 'dataSources') this.refreshSources()
        else this.load(key)
      } finally {
        this.confirming = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.mcp-page {
  --green-hover: #00733d;
  --green-soft: #f3faf6;
  background: var(--bg);
  color: var(--text);
  line-height: 1.6;
  min-height: calc(100vh - 90px);
  padding: 18px 22px 28px;
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

.page-header,
.kpi-card,
.panel-card {
  background: #fff;
  border: 1px solid #e6ece9;
  border-radius: 12px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .025);
}

.page-header,
.header-title,
.header-actions,
.header-sub {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
}

.page-header {
  justify-content: space-between;
  padding: 16px 20px;
  gap: 14px;
}

.header-title {
  flex-wrap: nowrap;
  gap: 12px;
}

.brand-icon {
  display: grid;
  place-items: center;
  flex: none;
  width: 38px;
  height: 38px;
  border-radius: 11px;
  background: linear-gradient(135deg, #008b4b 0%, #059669 100%);
  box-shadow: 0 4px 12px rgba(0, 139, 75, .2);
  color: #fff;
  font-size: 21px;
}

.page-header h1 {
  margin: 0;
  font-size: 20px;
  line-height: 1.35;
  font-weight: 700;
  color: #0f172a;
}

.header-sub {
  gap: 8px;
  margin-top: 3px;
  font-size: 12.5px;
  line-height: 20px;
  min-height: 20px;
  color: #64748b;
}

.scope-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--green-hover);
  background: #e8f7ef;
  padding: 0 7px;
  border-radius: 10px;
}

.header-actions {
  gap: 12px;
  max-width: 100%;
}

.header-actions .btn i,
.filters .btn i {
  font-size: 15px;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.kpi-card {
  position: relative;
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  grid-template-rows: 20px 32px minmax(18px, auto);
  gap: 5px 6px;
  padding: 15px 17px;
  text-align: left;
  font: inherit;
  transition: var(--mcp-control);
  animation: kpi-in .22s var(--mcp-ease);
}

@keyframes kpi-in {
  from {
    opacity: .35;
    transform: translateY(3px);
  }
}

.kpi-card:enabled:hover {
  transform: translateY(-2px);
  box-shadow: 0 5px 14px rgba(0, 105, 55, .08);
  border-color: #b6dfcb;
}

.kpi-card:enabled:active {
  transform: scale(.99);
  transition-duration: .08s;
}

.kpi-label {
  font-size: 13px;
  line-height: 20px;
  color: #475569;
}

.kpi-icon {
  grid-column: 2;
  grid-row: 1 / 3;
  align-self: start;
  justify-self: end;
}

i.kpi-icon {
  display: grid;
  place-items: center;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  font-size: 18px;
  background: #ecf9f1;
  color: var(--green);
}

.kpi-card:nth-child(2) i {
  color: #0e8076;
  background: #eaf9f6;
}

.kpi-card:nth-child(4) i {
  color: #52637b;
  background: #f1f5f9;
}

.kpi-value {
  grid-column: 1;
  font: 700 24px/32px Consolas, monospace;
  font-variant-numeric: tabular-nums;
  color: #0f172a;
}

.kpi-sub {
  grid-column: 1 / -1;
  font-size: 12px;
  line-height: 18px;
  color: var(--text-sub);
}

.kpi-card.accent .kpi-value,
.kpi-card:first-child .kpi-value {
  color: var(--green-hover);
}

.panel-card {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  min-width: 0;
}

.tab-bar {
  display: flex;
  padding: 0 20px;
  border-bottom: 1px solid #ebf0ed;
  background: #fff;
}

.tabs {
  position: relative;
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.tab-ink {
  position: absolute;
  left: 0;
  bottom: 0;
  width: 100px;
  height: 2.5px;
  border-radius: 2px;
  background: #008b4b;
  transform-origin: left center;
  transition: transform .26s cubic-bezier(.22, 1, .36, 1);
  pointer-events: none;
}

.tab-btn {
  padding: 14px 16px;
  border: 0;
  white-space: nowrap;
  background: transparent;
  color: var(--text-sub);
  font: inherit;
  font-size: 13.5px;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 7px;
}

.tab-btn:hover,
.tab-btn.active {
  color: var(--green);
}

.tab-count {
  transition: background-color .16s;
  font-size: 11px;
  font-weight: 600;
  padding: 0 7px;
  border-radius: 10px;
  background: #f1f5f9;
  color: var(--text-sub);
  line-height: 20px;
  min-width: 25px;
  font-variant-numeric: tabular-nums;
}

.tab-btn.active .tab-count {
  background: #e8f5ee;
  color: var(--green-hover);
}

.endpoint-pill {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  gap: 10px;
  min-height: 34px;
  padding: 5px 12px;
  background: #f8faf9;
  border: 1px solid #e6ece9;
  border-radius: 18px;
  transition: var(--mcp-control);
}

.endpoint-pill code {
  font: 12px/18px Consolas, monospace;
  color: #475569;
  text-align: left;
}

.endpoint-pill:hover,
.endpoint-pill.copied {
  background: var(--green-soft);
  border-color: #b6dfcb;
}

.endpoint-pill:active {
  transform: scale(.99);
}

/* 两种反馈占据同一格，避免改变页头宽度。 */
.copy-state {
  display: grid;
  flex: none;
  place-items: center;
  white-space: nowrap;
  border-left: 1px solid #dae5df;
  padding-left: 10px;
  color: var(--green-hover);
  font-size: 12px;
  font-weight: 600;
}

.copy-state span {
  display: flex;
  align-items: center;
  gap: 5px;
  grid-area: 1 / 1;
  transition: opacity .14s, transform .18s var(--mcp-ease);
}

.copy-state i {
  font-size: 14px;
}

.copy-state span[aria-hidden="true"] {
  opacity: 0;
  transform: translateY(3px);
}

.pane-fade-enter-active {
  transition: opacity .18s, transform .18s var(--mcp-ease);
}

.pane-fade-leave-active {
  pointer-events: none;
  transition: opacity .1s;
}

.pane-fade-enter {
  transform: translateY(6px);
}

.pane-fade-enter,
.pane-fade-leave-to {
  opacity: 0;
}

.tab-pane {
  padding: 16px 20px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}

/* Filter Toolbar */
.filters {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.filter-left {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  flex: 1;
  min-width: 0;
}

.filter-actions {
  margin-left: auto;
  justify-content: flex-end;
}

.tool-filters .assign-btn {
  color: var(--green);
  border-color: #b6dfcb;
  background: var(--green-soft);
}

.builtins {
  color: var(--text-sub);
  font-size: 12px;
}

.builtins .badge {
  padding: 3px 10px;
  font-size: 12px;
  font-weight: 500;
}

.filters .search-box {
  flex: 0 1 260px;
  max-width: 100%;
}

@media (min-width: 1240px) {
  .tool-filters .search-box {
    flex: 1 1 184px;
    max-width: 260px;
  }
}

.filters .spinning {
  animation: refresh-spin 1s linear infinite;
}

@keyframes refresh-spin {
  to {
    transform: rotate(360deg);
  }
}

.empty, .empty-cell {
  padding: 48px 14px;
  color: var(--text-sub);
  text-align: center;
}

.empty {
  align-items: center;
  gap: 14px;
}

summary {
  color: var(--green-text);
  cursor: pointer;
}

/* Table */
.table-wrap {
  width: 100%;
  overflow: hidden;
  border: 1px solid #edf2ef;
  border-radius: 10px;
}

table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  font-size: 13px;
}

th, td {
  padding: 13px 14px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
  vertical-align: middle;
}

th {
  background: #f8faf9;
  color: #64748b;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}

tbody tr:last-child td {
  border-bottom: 0;
}

.skeleton-row {
  position: relative;
  display: grid;
  grid-template-columns: 1.3fr .6fr 2fr 1fr .7fr;
  gap: 5%;
  align-items: center;
  min-height: 38px;
  overflow: hidden;
}

.skeleton-row span {
  height: 11px;
  border-radius: 6px;
  background: #eaf1ed;
}

.skeleton-row::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(100deg, transparent 24%, rgba(255, 255, 255, .8) 50%, transparent 76%);
  animation: mcp-shimmer 1.45s ease-in-out infinite;
}

@keyframes mcp-shimmer {
  from { transform: translateX(-100%); }
  to { transform: translateX(100%); }
}

tbody:not(.placeholder-rows) tr {
  transition: background-color .16s;
}

tbody:not(.placeholder-rows) tr:hover {
  background-color: #f3fbf6;
}

tbody:not(.placeholder-rows) td:first-child {
  position: relative;
}

tbody:not(.placeholder-rows) td:first-child::after {
  content: "";
  position: absolute;
  inset: 15% auto 15% 0;
  width: 3px;
  border-radius: 0 3px 3px 0;
  background: var(--green);
  opacity: 0;
  transform: translateX(-3px) scaleY(.7);
  transition: opacity .16s, transform .18s var(--mcp-ease);
}

tbody:not(.placeholder-rows) tr:hover td:first-child::after {
  opacity: 1;
  transform: translateX(0) scaleY(1);
}

.action-row {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 4px;
  margin-inline: -4px;
  white-space: nowrap;
}

.action-row .link-btn {
  flex: none;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px 4px;
}

.action-row i {
  font-size: 14px;
}

.table-tools th:first-child {
  width: max(242px, 21%);
}

.table-tools .badge.dify {
  background: var(--green);
  color: #fff;
  border: 1px solid var(--green-hover);
}

.table-tools th:nth-child(2) {
  width: 110px;
}

.table-tools th:nth-child(4) {
  width: 16%;
}

.table-tools th:nth-child(5) {
  width: 96px;
}

.table-tools .role-total,
.table-tools .external-lock {
  white-space: nowrap;
}

.table-tools .external-lock {
  color: var(--amber-text);
}

.table-tools th:nth-child(6),
.table-dataSources th:nth-child(6) {
  width: 64px;
}

.table-tools th:last-child {
  width: 180px;
}

.table-dataSources th:first-child {
  width: 22%;
}

.table-dataSources th:nth-child(3) {
  width: 94px;
}

.table-dataSources th:last-child {
  width: 106px;
}

.table-tokens th:first-child {
  width: 19%;
}

.table-tokens th:nth-child(2) {
  width: 108px;
}

.table-tokens th:nth-child(4) {
  width: 15%;
}

.table-tokens th:nth-child(5) {
  width: 17%;
}

.table-tokens th:nth-child(6), .table-connectors th:nth-child(5) {
  width: 85px;
}

.table-tokens th:last-child {
  width: 174px;
}

.table-connectors th:nth-child(2) {
  width: 19%;
}

.table-connectors th:nth-child(3) {
  width: 110px;
}

.table-connectors th:last-child {
  width: 254px;
}

.table-storage {
  font-variant-numeric: tabular-nums;
}

.table-storage th:first-child {
  width: 24%;
}

.table-storage th:nth-child(2) {
  width: 11%;
}

.table-storage th:nth-child(3) {
  width: 16%;
}

.table-storage th:nth-child(5) {
  width: 120px;
}

.table-storage th:last-child {
  width: 190px;
}

.employee,
.employee-name,
.departments,
.usage-head,
.usage-status {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.employee {
  gap: 10px;
  flex-wrap: nowrap;
}

.employee-name strong,
.bytes {
  font-weight: 600;
  color: #0f172a;
}

.username,
.usage-head {
  font-size: 12px;
  color: var(--text-sub);
}

.id-tag,
.departments span,
.file-count {
  border-radius: 10px;
  font-size: 11px;
  padding: 1px 7px;
  color: #64748b;
  background: #f1f5f9;
}

.id-tag {
  font: 11px/16px Consolas, monospace;
  color: #00763f;
  background: #ecf9f1;
}

.departments,
.file-count {
  margin-top: 4px;
}

.file-count {
  width: fit-content;
  color: #00763f;
  background: #effaf5;
}

.bytes,
.timestamp,
.usage-status {
  font-family: Consolas, monospace;
}

.timestamp {
  font-size: 12px;
  color: #475569;
}

.muted {
  font-weight: 400;
  color: #94a3b8;
}

.usage-head {
  justify-content: space-between;
  margin-bottom: 7px;
}

.usage-head .bytes {
  font-size: 13px;
}

.usage-status .badge {
  padding: 0 6px;
}

.table-storage .link-btn {
  font-size: 13px;
}

.dialog-foot .error-text {
  flex: 1 1 180px;
  text-align: left;
}

.toast {
  display: flex;
  align-items: center;
  gap: 8px;
  position: fixed;
  top: 20px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 99999;
  background: #fff;
  border: 1px solid var(--green-border);
  color: var(--green-text);
  padding: 9px 18px;
  border-radius: 24px;
  box-shadow: 0 8px 28px rgba(0, 80, 40, 0.16);
  font-size: 12px;
  font-weight: 600;
  pointer-events: none;
  max-width: calc(100% - 32px);
}

.toast i {
  color: var(--green);
  flex: none;
  font-size: 17px;
}

.toast.failed i {
  color: inherit;
}

.toast.failed {
  color: var(--danger);
  border-color: var(--danger-border);
}

.toast-enter-active {
  transition: opacity .16s, transform .26s cubic-bezier(.34, 1.45, .64, 1);
}

.toast-leave-active {
  transition: opacity .16s, transform .16s ease-in;
}

.toast-enter {
  opacity: 0;
  transform: translate(-50%, 10px) scale(.96);
}

.toast-leave-to {
  opacity: 0;
  transform: translate(-50%, -6px) scale(.97);
}

@media (prefers-reduced-motion: reduce) {
  .kpi-card:enabled:hover,
  .kpi-card:enabled:active,
  .endpoint-pill:active {
    transform: none;
  }

  .skeleton-row::after {
    display: none;
  }
}

@media (max-width: 1439px) {
  .mcp-page {
    padding: 16px;
  }
  .tab-pane {
    padding: 14px;
  }
  .filter-left .segmented button {
    padding-inline: 8px;
  }
  .tab-btn {
    padding-inline: 10px;
  }
}

@media (max-width: 1320px) {
  th,
  td {
    padding-inline: 9px;
  }
  .kpi-card {
    padding-inline: 12px;
  }
  .filter-left .segmented button {
    padding-inline: 6px;
  }
}

@media (max-width: 1239px) {
  .page-header {
    padding: 14px 16px;
  }
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }
  .kpi-card {
    padding: 11px 14px;
    row-gap: 2px;
  }
  .tab-bar {
    gap: 0;
    padding: 0 12px;
  }
  .tabs {
    gap: 0;
  }
  .tab-btn {
    padding: 12px 6px;
    gap: 5px;
  }
  .filters {
    align-items: flex-start;
  }
  .filter-left {
    flex-basis: 400px;
  }
  .filters .search-box {
    flex-grow: 1;
  }
  .tool-filters .source-filter {
    order: 1;
  }
  .filter-left .segmented {
    height: auto;
    min-height: 34px;
    flex-wrap: wrap;
  }
}

@media (max-width: 1180px) {
  table,
  tbody {
    display: block;
  }
  thead {
    display: none;
  }
  tbody tr {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    padding: 12px;
    gap: 10px 14px;
    align-items: center;
  }
  tbody tr + tr {
    border-top: 1px solid var(--border);
  }
  td {
    display: block;
    padding: 0;
    border: none;
  }
  td:first-child {
    grid-column: span 2;
  }
  tbody:not(.placeholder-rows) td:first-child::after {
    left: -12px;
  }
  td[data-label]::before {
    content: attr(data-label);
    display: inline-block;
    color: var(--text-sub);
    margin-right: 8px;
  }
  .table-tools td:nth-child(3),
  .table-tokens td:nth-child(3),
  .table-connectors td:nth-child(4),
  td:last-child {
    grid-column: 1 / -1;
  }
  .action-row {
    justify-content: flex-end;
  }
  .table-dataSources td:nth-child(4) details {
    display: inline;
  }
  .table-storage tbody:not(.placeholder-rows) tr {
    grid-template-columns: minmax(0, 1.3fr) minmax(0, .8fr) minmax(0, 1fr);
    align-items: start;
    gap: 14px;
    padding: 16px;
  }
  .table-storage tbody:not(.placeholder-rows) td:first-child {
    grid-column: auto;
  }
  .table-storage tbody:not(.placeholder-rows) td:first-child::after {
    left: -16px;
  }
  .table-storage td[data-label]::before {
    display: block;
    margin: 0 0 3px;
    font-size: 12px;
  }
  .table-storage td:nth-child(4) {
    grid-column: 1 / 3;
  }
  .table-storage .action-row {
    border-top: 1px solid #f1f5f9;
    padding-top: 10px;
  }
  .table-storage .file-count {
    display: inline-block;
    margin: 0 0 0 4px;
  }
}

@media (max-width: 780px) {
  .mcp-page {
    padding: 12px;
  }
  .page-header {
    padding: 14px;
  }
  .table-storage tbody:not(.placeholder-rows) tr,
  tbody tr {
    grid-template-columns: minmax(0, 1fr);
  }
  .table-storage td:nth-child(4) {
    grid-column: auto;
  }
  td:first-child {
    grid-column: auto;
  }
  .filter-left,
  .filters .search-box {
    flex-basis: 100%;
  }
  td.empty-cell {
    grid-column: 1 / -1;
  }
  .action-row {
    gap: 2px;
    flex-wrap: wrap;
  }
}

@media (max-width: 600px) {
  .kpi-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .kpi-card {
    grid-template-rows: minmax(20px, auto) auto auto;
  }
  .page-header h1 {
    font-size: 18px;
  }
  .endpoint-pill {
    flex-wrap: wrap;
    border-radius: 10px;
  }
  .copy-state {
    padding-left: 0;
    border: 0;
  }
}
</style>
