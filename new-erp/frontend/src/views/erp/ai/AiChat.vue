<template>
  <div class="ai-workspace" :class="{ 'history-visible': historyOpen }">
    <transition name="toast"><div v-if="toast.text" class="capsule-toast" role="status"><i class="el-icon-circle-check" aria-hidden="true"></i><span>{{ toast.text }}</span></div></transition>
    <div id="ai-history" class="history-track" :inert="historyOpen ? null : ''" :aria-hidden="String(!historyOpen)">
      <aside class="history-panel" aria-label="会话历史">
        <div class="history-top">
          <button v-if="narrow" ref="historyClose" class="icon-button" title="收起会话历史" aria-label="收起会话历史" @click="toggleHistory"><i class="el-icon-close" aria-hidden="true"></i></button>
          <button class="ai-button primary new-chat" :disabled="creatingSession || loadingSession" @click="newConversation">+ 开启新对话</button>
          <form class="search-row" @submit.prevent="searchSessions">
            <div class="history-search"><input v-model="sessionKeyword" class="ai-input" maxlength="160" placeholder="搜索历史对话 / 关联单据" aria-label="搜索历史对话"><button v-if="sessionKeyword" type="button" class="icon-button search-clear" aria-label="清空搜索" @click="clearSessionSearch">×</button></div>
            <button class="icon-button" aria-label="查询会话" :disabled="sessionsLoading" title="查询" type="submit"><i class="el-icon-search"></i></button>
          </form>
        </div>
        <div ref="historyList" class="history-list" :aria-busy="sessionsLoading">
          <div v-if="sessionsLoading" role="status" aria-label="正在加载会话">
            <div v-for="n in 6" :key="n" class="skeleton history-skeleton" aria-hidden="true">
              <span></span><span></span>
            </div>
          </div>
          <p v-else-if="sessionError" class="error-text">{{ sessionError }} <button class="text-button" @click="loadSessions()">重试</button></p>
          <p v-else-if="sessionsLoaded && !sessions.length" class="empty-note">暂无历史对话</p>
          <template v-if="!sessionsLoading">
            <section v-for="group in sessionGroups" :key="group.label" class="history-group">
              <h2>{{ group.label }}</h2>
              <article v-for="{ session, status, pinned } in group.sessions" :key="session.id" class="history-item"
                :class="{ selected: activeSessionId === session.id, 'is-running': status && status.kind === 'running' }">
                <form v-if="renamingId === session.id" class="inline-rename" @submit.prevent="saveRename(session)">
                  <input ref="renameInput" v-model="renameTitle" class="ai-input" maxlength="160" aria-label="重命名会话，回车保存，Esc 取消" :disabled="renameBusy" @keydown.esc.stop.prevent="cancelRename" @keydown.enter="ignoreComposingEnter" @blur="cancelRename">
                  <small>{{ renameBusy ? '保存中…' : 'Enter 保存 · Esc 取消' }}</small>
                </form>
                <button v-else class="history-open" :disabled="loadingSession || renameBusy || creatingSession" @click="openSession(session)">
                  <strong :title="session.title"><i v-if="pinned" class="el-icon-star-on pinned-star" aria-label="已置顶"></i>{{ session.title }}</strong>
                  <span class="history-agent">
                    <span class="history-agent-name" :title="session.agent_name_snapshot">{{ session.agent_name_snapshot }}</span>
                    <span v-if="session.security_level === 'L3'" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3</span>
                    <span v-if="status" class="history-status" :class="status.kind" :title="status.title">
                      <i v-if="status.kind === 'running'" class="status-pulse" aria-hidden="true"></i>
                      <i v-else-if="status.kind === 'done'" class="el-icon-check" aria-hidden="true"></i>
                      {{ status.label }}
                    </span>
                  </span>
                </button>
                <div v-if="renamingId !== session.id" class="history-actions">
                  <button class="icon-button" :class="{ 'pinned-star': pinned }" :aria-pressed="String(pinned)"
                    :title="pinned ? '取消置顶' : '置顶'" :aria-label="pinned ? '取消置顶' : '置顶'"
                    @click="togglePin(session.id)"><i :class="pinned ? 'el-icon-star-on' : 'el-icon-star-off'" aria-hidden="true"></i></button>
                  <button class="icon-button" :disabled="loadingSession || renameBusy" title="重命名" aria-label="重命名会话" @click="startRename(session)"><i class="el-icon-edit"></i></button>
                  <button class="icon-button danger-text" :disabled="loadingSession || renameBusy || isSessionRunning(session.id)"
                    :title="isSessionRunning(session.id) ? '该对话正在生成中，请先停止或等待完成' : '删除'"
                    aria-label="删除会话" @click="showAction('deleteSession', session)"><i class="el-icon-delete"></i></button>
                </div>
              </article>
            </section>
          </template>
        </div>
        <div class="history-foot">
          <span>共 {{ sessionTotal }} 条 · 10 条/页</span>
          <el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :total="sessionTotal" :current-page="sessionPage" :disabled="sessionsLoading" @current-change="changeSessionPage" />
        </div>
      </aside>
    </div>

    <section class="chat-shell" :class="{ 'cost-mode': isL3Mode }" @focusin="dismissHistory" @click="dismissHistory">
      <header class="chat-topbar" :inert="narrow && historyOpen ? '' : null">
        <div class="topbar-identity">
          <button ref="historyToggle" class="icon-button history-toggle" aria-controls="ai-history" :aria-expanded="String(historyOpen)" :title="historyOpen ? '收起会话历史' : '展开会话历史'" aria-label="切换会话历史" @click="toggleHistory"><i :class="historyOpen ? 'el-icon-s-fold' : 'el-icon-s-unfold'" aria-hidden="true"></i></button>
          <strong class="agent-title">{{ activeAgent.name }}</strong>
          <span v-if="sessionAgentUnavailable" class="level-badge unavailable">已不可用</span>
          <span v-if="isL3Mode" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
          <span v-else-if="activeAgent.security_level" class="level-badge">{{ activeAgent.security_level }}</span>
          <button ref="modelTrigger" class="model-picker" :disabled="generating || !providers.length" aria-haspopup="dialog" :aria-expanded="String(modelOpen)" aria-controls="ai-model-panel" aria-label="选择模型服务商与具体型号" @click.stop="toggleModelPanel" @keydown.down.prevent="openModelPanel">
            <span class="provider-name">{{ activeProvider ? activeProvider.name : bootLoading ? '加载模型…' : runtime.no_authorized_model ? '未分配模型' : '暂无服务商' }}</span><span class="model-divider" aria-hidden="true">/</span>
            <span class="model-name">{{ selectedModelName || '暂无可用型号' }}</span>
            <span v-if="supportsVision(selectedServiceCode, selectedModelName)" class="vision-mini">识图</span>
            <i class="el-icon-arrow-down" aria-hidden="true"></i>
          </button>
        </div>
        <div class="topbar-actions">
          <button v-if="!historyOpen" class="ai-button" :disabled="creatingSession || loadingSession" @click="newConversation">+ 新对话</button>
          <button class="ai-button kb-entry" :disabled="!bootReady" aria-haspopup="dialog" title="文档、图片和视频仅本人可见，可接入本人 WorkBuddy MCP" @click="openPersonalKb('list')">
            <i class="el-icon-collection" aria-hidden="true"></i>我的知识库
            <span v-if="personalKb.enabled_count > 0" class="kb-count-chip" :aria-label="personalKb.enabled_count + ' 篇已启用'">{{ personalKb.enabled_count }}</span>
          </button>
          <button class="ai-button kb-entry" :disabled="!bootReady" aria-haspopup="dialog"
            :title="personalMemory.suggest_refresh ? '近期新增 ' + personalMemory.recent_sessions_since_update + ' 个对话，可提炼个人习惯草稿' : '管理仅本人可见的常驻记忆'"
            @click="openPersonalMemory()">
            <i class="el-icon-notebook-2" aria-hidden="true"></i>我的记忆
            <span v-if="personalMemory.enabled_count > 0" class="kb-count-chip" :aria-label="personalMemory.enabled_count + ' 条已启用'">{{ personalMemory.enabled_count }}</span>
            <span v-if="personalMemory.suggest_refresh" class="memory-reminder" role="img" aria-label="可从近期对话提炼习惯" title="可从近期对话提炼个人习惯草稿"></span>
          </button>
          <button class="ai-button kb-entry" :disabled="!bootReady" aria-haspopup="dialog" @click="openMyTokens">
            <i class="el-icon-key" aria-hidden="true"></i>我的密钥
            <span v-if="activeTokenCount" class="kb-count-chip token-count" :aria-label="activeTokenCount + ' 把有效密钥'">{{ activeTokenCount }}</span>
          </button>
          <button class="ai-button" :disabled="!bootReady" @click="openManager">管理智能体</button>
          <button v-if="permissions.tools_manage || permissions.token_manage" class="ai-button accent" @click="$router.push('/ai/tools-mcp')"><i class="el-icon-connection" aria-hidden="true"></i>工具与 MCP</button>
          <button v-else-if="permissions.model_usage_scope || permissions.model_policy_manage" class="ai-button accent" @click="$router.push('/ai/tools-mcp?tab=models')"><i class="el-icon-data-analysis" aria-hidden="true"></i>模型权限与用量</button>
          <button v-else-if="permissions.storage_manage" class="ai-button accent" @click="$router.push('/ai/tools-mcp?tab=storage')"><i class="el-icon-folder-opened" aria-hidden="true"></i>空间与额度管理</button>
          <button v-if="permissions.audit_view" class="ai-button" @click="openAudit">调用审计</button>
          <button v-if="bootReady && !runtime.configured && !runtime.no_authorized_model && canViewServices()" class="ai-button" @click="configureModel">配置模型</button>
        </div>
      </header>
      <div v-if="isL3Mode" class="l3-banner" role="status">
        <i class="el-icon-lock" aria-hidden="true"></i>
        <span><strong>L3 核心机密成本分析模式</strong> · 仅限已授成本分析权限的账号在 ERP 内部独立对话使用，禁止对外 MCP 调用；使用当前已启用模型实时核算。</span>
      </div>
      <div v-if="businessContext" class="context-banner">
        <span><i class="el-icon-link" aria-hidden="true"></i> 已关联{{ businessContext.type }}：<strong>{{ businessContext.label }}</strong></span>
        <button v-if="!currentSession" class="text-button" :disabled="generating || loadingSession" @click="clearContext">取消关联</button>
      </div>
      <div v-if="bootReady && runtime.no_authorized_model" class="configuration-notice" role="status">
        <span>{{ noModelNotice }}</span>
        <button v-if="permissions.model_usage_scope" class="text-button" @click="$router.push('/ai/tools-mcp?tab=models')">查看模型权限</button>
        <button class="text-button" @click="refreshModelUsage">刷新权限</button>
      </div>
      <div v-else-if="bootReady && !runtime.configured" class="configuration-notice">
        <span>当前尚未启用 AI 模型服务，请先在「系统配置 → 第三方服务」启用 DeepSeek 或其他模型后即可对话</span>
        <button v-if="canViewServices()" class="text-button" @click="configureModel">前往配置</button>
      </div>
      <div v-if="sessionAgentUnavailable" class="configuration-notice" role="status">
        <span>该对话原使用的智能体「{{ activeAgent.name }}」已停用、删除或暂无权限，无法继续用原智能体续聊；请点击下方任意可用智能体开启新对话。</span>
      </div>
      <div v-if="bootError" class="notice error-text" role="alert">{{ bootError }} <button class="text-button" :disabled="bootLoading" @click="loadBootstrap">重新加载</button></div>
      <div v-if="notice.text" class="notice" :class="{ 'error-text': notice.error }" role="status">
        <span>{{ notice.text }}</span>
        <button v-if="notice.vision && canViewServices()" class="text-button" @click="configureModel">前往配置</button>
        <button class="icon-button" aria-label="关闭提示" @click="notice.text = ''">×</button>
      </div>
      <div v-if="pendingTurn" class="configuration-notice" role="status">
        <span>已保留本轮内容，保存状态待确认。刷新后再继续对话。</span>
        <button class="text-button" :disabled="syncingTurn" @click="syncPendingTurn(activeSessionId, true)">{{ syncingTurn ? '正在确认…' : '刷新对话' }}</button>
      </div>

      <div v-if="!streamLoading && currentSession && currentSession.context_compression && currentSession.context_compression.has_summary"
        class="compression-status" role="status" title="已压缩前情">
        <i class="el-icon-files" aria-hidden="true"></i>
        <span>已压缩较早的 {{ currentSession.context_compression.compressed_count }} 条对话，保留核心前情</span>
      </div>
      <div class="stream-area">
        <div v-if="streamLoading" class="stream-skeleton" role="status" aria-label="正在加载对话">
          <div class="skeleton question-skeleton" aria-hidden="true"><span></span></div>
          <div class="skeleton answer-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
        </div>
        <section ref="stream" class="chat-stream" :class="{ 'is-loading': streamLoading }" aria-label="对话消息" :aria-busy="generating || streamLoading" @scroll="onStreamScroll">
          <button v-if="messagePage < messageLastPage" class="text-button load-earlier" :disabled="loadingEarlier || generating || syncingTurn" @click="loadEarlier">{{ loadingEarlier ? '正在加载…' : '加载更早消息' }}</button>
          <transition v-if="!streamLoading && !messages.length && !generating" name="welcome-fade" mode="out-in" appear @before-leave="disableLeavingControls">
            <div :key="selectedAgentCode" class="welcome" :class="{ l3: isL3Mode }">
              <div class="avatar assistant welcome-avatar"><i :class="agentIcon(activeAgent.code)" aria-hidden="true"></i></div>
              <h1>{{ activeAgent.name }}</h1>
              <p>{{ activeAgent.description || '直接说出你的问题，或上传文档一起分析。' }}</p>
              <div class="welcome-capabilities">
                <span class="capability-label">{{ isL3Mode ? '当前已授权的 L3 成本核算工具' : '当前可实时查询的 ERP 数据' }}</span>
                <div v-if="activeTools.length" class="capability-pills"><span v-for="tool in activeTools" :key="tool.code"><i :class="isL3Mode ? 'el-icon-lock' : 'el-icon-connection'" aria-hidden="true"></i>{{ tool.name }}</span></div>
                <small v-else-if="isL3Mode">暂无已启用的成本核算工具，请联系管理员。</small>
                <small v-else>{{ selectedAgentCode === 'agent_builder' ? '通过对话配置智能体，确认发布后使用挂载能力' : '当前智能体暂无可用的 ERP 查询工具，可直接对话或分析文档' }}</small>
              </div>
              <div class="quick-prompts">
                <button v-for="(prompt, index) in quickPrompts" :key="prompt" class="prompt-pill" :disabled="!canStartTurn" @click="quickSend(prompt)"><i :class="['prompt-icon', ['el-icon-document', 'el-icon-chat-line-round', 'el-icon-data-analysis', 'el-icon-connection'][index % 4]]" aria-hidden="true"></i><span>{{ prompt }}</span><i class="el-icon-top-right prompt-arrow" aria-hidden="true"></i></button>
              </div>
            </div>
          </transition>
          <article v-for="row in conversation" :key="row.message._key" class="message-row" :class="[row.message.role, { 'last-assistant': row.message._key === lastAssistantKey, editing: editingKey === row.message._key }]">
            <div class="avatar" :class="row.message.role">{{ row.message.role === 'user' ? '我' : 'AI' }}</div>
            <div class="bubble-wrap">
              <div class="bubble-meta"><strong>{{ row.message.role === 'user' ? '我' : row.message.agent_name_snapshot || 'AI 助手' }}</strong><span v-if="row.message.role === 'assistant' && row.message.model_name" class="model-badge">{{ row.message.model_name }}</span><time>{{ formatTime(row.message.created_at) }}</time></div>
              <div class="bubble">
                <template v-if="row.message.role === 'user'">
                  <div v-if="row.message.attachments_json.length" class="attachment-list">
                    <span v-for="(file, index) in row.message.attachments_json" :key="index" class="attachment-pill">
                      <span v-if="file.kind === 'archive'" role="img" aria-label="压缩包">📦</span>
                      <i v-else-if="file.kind === 'image'" class="el-icon-picture-outline" aria-label="图片"></i>
                      <i v-else-if="file.type === 'pdf'" class="el-icon-document-checked" aria-label="PDF"></i>
                      <i v-else class="el-icon-document" aria-label="文档"></i>
                      <button v-if="hasPreview(file) && file.kind === 'image'" class="attachment-link" type="button" aria-haspopup="dialog"
                        title="查看大图，链接 30 分钟有效" @click="previewImage = { name: file.name, url: file.preview_url, failed: false }">{{ file.name }}</button>
                      <a v-else-if="hasPreview(file)" class="attachment-link" :href="file.preview_url" target="_blank" rel="noopener noreferrer"
                        title="在新标签页预览或下载原件，链接 30 分钟有效">{{ file.name }}{{ pdfLabel(file) }} <i class="el-icon-top-right" aria-hidden="true"></i></a>
                      <span v-else>{{ file.name }}{{ pdfLabel(file) }}</span>
                      <span v-if="file.kind === 'archive'" class="archive-count">{{ file.file_count }} 份</span>
                      <span v-if="file.oss_deleted" class="attachment-cleaned">已清理</span>
                    </span>
                  </div>
                  <div v-if="editingKey === row.message._key" class="message-editor">
                    <textarea ref="messageEditor" v-model="editContent" class="ai-input" rows="4" maxlength="50000" :disabled="generating" aria-label="编辑用户消息" @keydown.esc.stop.prevent="cancelEdit"></textarea>
                    <p v-if="row.message.attachments_json.length" class="muted">原附件仅参与原轮次，请在下方输入盒重新上传后发送。</p>
                    <div class="edit-actions"><button class="ai-button" :disabled="generating" @click="cancelEdit">取消</button><button class="ai-button primary" :disabled="!canStartTurn || !editContent.trim() && !attachments.length" @click="submitEdit(row.message)">保存并重新发送</button></div>
                  </div>
                  <div v-else class="user-content">{{ row.message.content }}</div>
                </template>
                <template v-else>
                  <details v-if="row.message.tool_trace_json.length" class="tool-traces">
                    <summary><i :class="hasRunningTool(row.message) ? 'green-spinner' : 'el-icon-connection'" aria-hidden="true"></i><span>{{ hasRunningTool(row.message) ? '正在查询业务资料' : '业务查询记录' }} · {{ row.message.tool_trace_json.length }} 步</span><i class="el-icon-arrow-down" aria-hidden="true"></i></summary>
                    <div class="tool-timeline"><div v-for="(trace, index) in row.message.tool_trace_json" :key="index" class="tool-step" :class="{ 'error-text': trace.ok === false }"><strong>{{ trace.name || trace.tool }}</strong><span>{{ toolSummary(trace) }}</span></div></div>
                  </details>
                  <div v-if="row.message.reasoning_content" class="reasoning">
                    <button type="button" class="reasoning-toggle" :aria-expanded="String(isReasoningOpen(row.message))" @click="toggleReasoning(row.message)">
                      <template v-if="row.message.streaming && !row.message._reasoningMs && !row.message.content">
                        <i class="green-spinner" aria-hidden="true"></i>正在深度思考…
                      </template>
                      <template v-else>
                        <i class="el-icon-magic-stick" aria-hidden="true"></i>
                        {{ row.message._reasoningMs ? '已深度思考 ' + Math.max(1, Math.round(row.message._reasoningMs / 1000)) + ' 秒' : '深度思考过程' }}
                      </template>
                      <i class="el-icon-arrow-down" aria-hidden="true"></i>
                    </button>
                    <div v-if="isReasoningOpen(row.message)">{{ stripAgentDraft(row.message.reasoning_content, row.message.agent_code === 'proposal_writer') }}</div>
                  </div>
                  <div v-if="isConnecting(row.message)" class="connecting" role="status"><span class="breathing-dots" aria-hidden="true"><i></i><i></i><i></i></span>正在连接 {{ selectedModelName || '模型' }}…</div>
                  <div v-copy-feedback="copiedBlock && copiedBlock.key === row.message._key ? copiedBlock : null" class="markdown-body" @click="copyMarkdown($event, row.message._key)" v-html="messageHtml(row.message)"></div>
                  <div v-if="row.message.streaming && proposalProgress" class="proposal-progress" role="status">
                    <i class="green-spinner" aria-hidden="true"></i>
                    <span>{{ proposalProgress }}</span>
                  </div>
                  <ai-proposal-card v-if="!isL3Mode && proposalCard(row.message.structured_card_json)" :card="proposalCard(row.message.structured_card_json)" />
                  <ai-attendance-card
                    v-if="!isL3Mode && attendanceCard(row.message.structured_card_json) && !row.message.streaming && row.message.status === 'completed'"
                    :card="attendanceCard(row.message.structured_card_json)" :validate-actor="isCurrentLogin"
                    :receipt-key="'erp:attendance:review:' + storageUid + ':' + activeSessionId + ':' + row.message.id"
                  />
                  <ai-prefill-card
                    v-if="!isL3Mode && isPrefill(row.message.structured_card_json)"
                    :card="row.message.structured_card_json"
                    :can-apply-order="canApplyOrder"
                    :can-apply-followup="canApplyFollowup(row.message.structured_card_json)"
                    :can-apply-lead-create="canApplyLeadCreate"
                    :can-apply-lead-assign="canApplyLeadAssign"
                    @apply-order="applyOrder"
                    @apply-followup="applyFollowup"
                    @apply-lead-create="applyLeadCreate"
                    @apply-lead-assign="applyLeadAssign"
                  />
                  <ai-paged-table-card
                    v-if="pagedCard(row.message.structured_card_json)"
                    :session-id="activeSessionId"
                    :message-id="row.message.id"
                    :card="pagedCard(row.message.structured_card_json)"
                  />
                  <span v-if="row.message.streaming && !proposalProgress && !isConnecting(row.message)" class="stream-cursor" aria-label="正在生成"></span>
                  <section v-if="!row.message.streaming && !isL3Mode && row.message.status === 'completed'
                    && row.message.agent_code === selectedAgentCode && intentSuggestions(row.message.structured_card_json)"
                    class="intent-suggestion-bar" aria-label="AI 意图识别 · 下一步协助">
                    <div class="intent-heading">
                      <strong><i class="el-icon-magic-stick" aria-hidden="true"></i>下一步协助建议</strong>
                      <span v-if="intentSuggestions(row.message.structured_card_json).summary">{{ intentSuggestions(row.message.structured_card_json).summary }}</span>
                    </div>
                    <div class="intent-action-list">
                      <button v-for="action in intentSuggestions(row.message.structured_card_json).actions"
                        :key="action.type + ':' + (action.target_agent_code || '')" type="button" class="intent-action"
                        :title="intentActionTitle(action)" :disabled="generating || loadingSession || !!pendingTurn || syncingTurn"
                        @click="runIntentAction(row.message, action)">
                        <i :class="intentActionIcon(action.type)" aria-hidden="true"></i>
                        <span>{{ action.label }}</span>
                      </button>
                    </div>
                  </section>
                  <div v-if="row.message.structured_card_json && row.message.structured_card_json.type === 'agent_draft'" class="agent-draft-card">
                    <template v-if="drafts[row.message._key]">
                      <div class="draft-heading"><strong>新智能体配置确认卡</strong><span class="level-badge">{{ drafts[row.message._key].security_level }}</span></div>
                      <h3>{{ drafts[row.message._key].name }}</h3>
                      <p>{{ drafts[row.message._key].description }}</p>
                      <div class="draft-tools"><span>挂载工具</span><span v-for="code in drafts[row.message._key].tool_codes" :key="code" class="context-chip">{{ toolName(code) }}</span><span v-if="!drafts[row.message._key].tool_codes.length" class="muted">无业务查询工具</span></div>
                      <div v-if="drafts[row.message._key].missing_capabilities.length" class="draft-warning"><strong>以下能力尚未挂载</strong><ul><li v-for="capability in drafts[row.message._key].missing_capabilities" :key="capability">{{ capability }}</li></ul></div>
                      <details class="draft-instructions">
                        <summary><i class="el-icon-document" aria-hidden="true"></i>查看 / 微调系统指引<i class="el-icon-arrow-down" aria-hidden="true"></i></summary>
                        <textarea v-model="drafts[row.message._key].system_prompt" class="ai-input prompt-editor" rows="5" maxlength="30000" :disabled="publishingKey === row.message._key || !!publishedCards[row.message._key]" aria-label="智能体系统指引"></textarea>
                      </details>
                      <div class="draft-footer">
                        <div v-if="permissions.studio_manage" class="scope-field"><span>发布范围</span><div class="segmented" role="group" aria-label="发布范围"><button v-for="scope in scopeOptions" :key="scope.value" type="button" :class="{ selected: drafts[row.message._key].scope_type === scope.value }" :aria-pressed="String(drafts[row.message._key].scope_type === scope.value)" :disabled="publishingKey === row.message._key || !!publishedCards[row.message._key]" @click="drafts[row.message._key].scope_type = scope.value">{{ scope.label }}</button></div></div>
                        <span v-else class="muted">个人智能体 · 仅本人可用</span>
                        <button class="ai-button primary" :disabled="!!publishingKey || !!publishedCards[row.message._key] || row.message.streaming" @click="publishDraft(row.message)">{{ publishedCards[row.message._key] ? '已发布，已加入智能体 Tag' : publishingKey === row.message._key ? '正在发布…' : '确认发布，加到智能体 Tag' }}</button>
                      </div>
                    </template>
                    <p v-else class="error-text">{{ row.message.structured_card_json.message || '草稿格式无效，请让助手重新生成。' }}</p>
                  </div>
                  <p v-if="row.message.error_message" class="error-text" role="alert">{{ row.message.error_message }}</p>
                  <p v-if="row.message.status === 'stopped'" class="muted">已停止生成，以上内容已保留。</p>
                  <div v-if="!generating && isTruncated(row.message)" class="continuation-notice" role="status">
                    <span>内容较长已暂存，尚未全部说完<template v-if="atContentLimit(row.message)">。已达单条消息上限，请发送新消息继续。</template></span>
                    <button type="button" class="ai-button primary" :disabled="!canContinueMessage(row.message)" @click="continueMessage(row.message)">继续生成</button>
                  </div>
                </template>
              </div>
              <div v-if="editingKey !== row.message._key" class="message-actions" :class="{ 'show-feedback': copiedKey === row.message._key || handoffKey === row.message._key || exportKey === row.message._key }">
                <div class="action-group">
                  <button class="text-button copy-message" :class="{ 'is-copied': copiedKey === row.message._key }" :disabled="!row.message.content" :aria-label="row.message.role === 'user' ? '复制用户消息' : '复制全文'" @click="copyMessage(row.message)"><i :class="copiedKey === row.message._key ? 'el-icon-check' : 'el-icon-document-copy'" aria-hidden="true"></i>{{ copiedKey === row.message._key ? '已复制' : row.message.role === 'user' ? '复制' : '复制全文' }}</button>
                  <button v-if="row.message.role === 'user' && isServerId(row.message.id)" class="text-button" :disabled="!canStartTurn" @click="startEdit(row.message)"><i class="el-icon-edit" aria-hidden="true"></i>编辑</button>
                  <button v-if="row.message.role === 'assistant'" class="text-button" :disabled="!canStartTurn || !isServerId(row.message.parent_id)" @click="regenerate(row.message)"><i class="el-icon-refresh-right" aria-hidden="true"></i>重新生成</button>
                  <button v-if="canRemember(row.message)" class="text-button" aria-haspopup="dialog" @click="openPersonalMemory(row.message)">
                    <i class="el-icon-star-off" aria-hidden="true"></i>记为习惯
                  </button>
                  <div v-if="canExport(row.message)" class="handoff-picker" @click.stop>
                    <button class="text-button" aria-haspopup="true" :aria-expanded="String(exportKey === row.message._key)" @click="toggleMessageMenu(row.message, $event, 'export')">
                      <i class="el-icon-download" aria-hidden="true"></i>导出
                    </button>
                    <transition name="popover-scale" @before-leave="disableLeavingControls">
                      <div v-if="exportKey === row.message._key" class="handoff-options" :style="handoffPosition" role="group" aria-label="导出回答">
                        <button class="at-option" @click="exportAnswer(row.message, 'doc')">导出 Word 文档 (.doc)</button>
                        <button class="at-option" @click="exportAnswer(row.message, 'md')">导出 Markdown (.md)</button>
                      </div>
                    </transition>
                  </div>
                  <div v-if="!isL3Mode && row.message.role === 'assistant'" class="handoff-picker" @click.stop>
                    <button class="text-button" :disabled="generating || loadingSession || !!pendingTurn || !messageText(row.message).trim()" aria-haspopup="true" :aria-expanded="String(handoffKey === row.message._key)" @click="toggleMessageMenu(row.message, $event, 'handoff')"><i class="el-icon-position" aria-hidden="true"></i>带结论问其他智能体</button>
                    <transition name="popover-scale" @before-leave="disableLeavingControls">
                      <div v-if="handoffKey === row.message._key" class="handoff-options" :style="handoffPosition" role="group" aria-label="选择接力智能体">
                        <span class="handoff-heading">带上结论，开始新对话</span>
                        <button v-for="agent in handoffAgents(row.message)" :key="agent.code" class="at-option" @click="handoffConclusion(row.message, agent)">{{ agent.name }}</button>
                        <span v-if="!handoffAgents(row.message).length" class="empty-note">暂无其他可用智能体</span>
                        <button v-if="agentPage < agentLastPage" class="at-option" :disabled="loadingMoreAgents" @click="loadMoreAgents">{{ loadingMoreAgents ? '加载中…' : '更多智能体' }}</button>
                      </div>
                    </transition>
                  </div>
                </div>
                <div v-if="row.branches.length > 1" class="branch-controls" :aria-label="row.message.role === 'user' ? '提问分支' : '回答分支'">
                  <button class="icon-button" :disabled="generating || !!pendingTurn || row.branchIndex === 0" aria-label="上一分支" @click="selectBranch(row, -1)">‹</button><span>{{ row.branchIndex + 1 }} / {{ row.branches.length }}</span><button class="icon-button" :disabled="generating || !!pendingTurn || row.branchIndex === row.branches.length - 1" aria-label="下一分支" @click="selectBranch(row, 1)">›</button>
                </div>
              </div>
            </div>
          </article>
          <div v-if="preparingTurn" class="connecting initial-connection" role="status"><span class="breathing-dots" aria-hidden="true"><i></i><i></i><i></i></span>正在连接 {{ selectedModelName || '模型' }}…</div>
        </section>
        <transition name="float"><button v-if="showScrollBottom && !streamLoading && messages.length" class="scroll-bottom" title="回到底部" aria-label="回到底部" @click="scrollToBottom(true, true)"><i class="el-icon-bottom" aria-hidden="true"></i><span class="sr-only">回到底部</span></button></transition>
      </div>

      <footer class="composer-area">
        <div class="composer-inner">
          <div class="agent-tag-bar" aria-label="选择智能体">
            <span class="tag-bar-label">智能体：</span>
            <button v-for="agent in tagAgents" :key="agent.code" class="agent-pill"
              :class="{ selected: selectedAgentCode === agent.code, mine: agent.is_mine, l3: agent.security_level === 'L3' }"
              :aria-pressed="String(selectedAgentCode === agent.code)" :disabled="creatingSession || loadingSession" @click="chooseAgent(agent)">
              <i :class="agentIcon(agent.code)" aria-hidden="true"></i>{{ agent.name }}
              <span v-if="agent.security_level === 'L3'" class="pill-sub">L3</span>
              <span v-else-if="agent.is_mine" class="pill-sub">我创建的</span>
            </button>
            <button v-if="agentPage < agentLastPage" class="agent-pill" :disabled="loadingMoreAgents" @click="loadMoreAgents">{{ loadingMoreAgents ? '加载中…' : '更多智能体' }}</button>
            <button class="agent-pill create" :class="{ selected: selectedAgentCode === 'agent_builder' }" :aria-pressed="String(selectedAgentCode === 'agent_builder')"
              :disabled="creatingSession || loadingSession || !bootReady" @click="chooseAgent(builderAgent)">+ 对话创建智能体</button>
          </div>
          <div class="input-box" :class="{ dragging: dragDepth > 0 }" @dragenter.prevent="onDragEnter" @dragover.prevent="onDragOver" @dragleave.prevent="onDragLeave" @drop.prevent="onDrop">
            <transition name="fade">
              <div v-if="dragDepth > 0" class="drop-overlay"><i class="el-icon-upload" aria-hidden="true"></i><span>{{ isL3Mode ? '松开以解析文档或图片' : '松开以解析文档、图片或压缩包' }}</span></div>
            </transition>
            <transition name="popover-scale" @before-leave="disableLeavingControls">
              <div v-if="atOpen" class="at-popover" role="listbox" aria-label="智能体快捷选择">
                <div class="at-heading"><span>选择智能体</span><button class="icon-button" aria-label="关闭智能体选择" @click="atOpen = false">×</button></div>
                <button v-for="(agent, index) in atAgents" :key="agent.code" class="at-option" :class="{ selected: selectedAgentCode === agent.code, highlighted: atIndex === index }" role="option" :aria-selected="String(selectedAgentCode === agent.code)" @mouseenter="atIndex = index" @click="pickAtAgent(agent)">
                  <strong>{{ agent.name }}</strong>
                  <span v-if="agent.security_level === 'L3'" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
                  <span v-else>{{ agent.security_level }}</span>
                </button>
                <p v-if="!atAgents.length" class="empty-note">没有匹配的智能体</p>
              </div>
            </transition>
            <transition name="popover-scale" @before-leave="disableLeavingControls">
              <div v-if="slashOpen" class="at-popover slash-popover" role="listbox" aria-label="快捷指令">
                <div class="at-heading"><span>快捷指令</span><button class="icon-button" aria-label="关闭快捷指令" @click="slashOpen = false">×</button></div>
                <button v-for="(command, index) in slashCommands" :key="command.name" class="at-option" :class="{ highlighted: atIndex === index }"
                  role="option" :aria-selected="String(atIndex === index)" @mouseenter="atIndex = index" @click="pickSlashCommand(command)">
                  <strong>/{{ command.name }}</strong><span>{{ command.prompt }}</span>
                </button>
                <p v-if="!slashCommands.length" class="empty-note">没有匹配的指令</p>
              </div>
            </transition>
            <transition-group name="chip-pop" tag="div" class="input-context-row">
              <span key="agent" class="context-chip" :class="{ l3: isL3Mode, unavailable: sessionAgentUnavailable }">当前智能体：{{ activeAgent.name }}{{ sessionAgentUnavailable ? '（已不可用）' : '' }}</span>
              <span v-for="file in attachments" :key="'file-' + file.extraction_id" class="context-chip">
                <button v-if="file.metadata.kind === 'archive'" class="archive-toggle" type="button"
                  :title="file.metadata.name + ' · 查看或收起文件清单'" :aria-expanded="String(archiveId === file.extraction_id)"
                  @click="toggleArchive(file)">
                  <span aria-hidden="true">📦</span><span class="attachment-name">{{ file.metadata.name }}</span>
                  <span class="archive-size">（{{ file.metadata.file_count }} 份）</span>
                  <i :class="archiveId === file.extraction_id ? 'el-icon-arrow-down' : 'el-icon-arrow-up'" aria-hidden="true"></i>
                </button>
                <template v-else>
                  <img v-if="file.previewUrl" class="attachment-thumb" :src="file.previewUrl" alt="">
                  <i v-else class="el-icon-document" aria-hidden="true"></i>
                  <span class="attachment-name" :title="file.metadata.name">{{ file.metadata.name }}</span>
                  <span v-if="file.metadata.type === 'pdf'" class="pdf-info">{{ pdfLabel(file.metadata) }}</span>
                </template>
                <button class="chip-remove" :disabled="generating || !!pendingTurn" :aria-label="'移除 ' + file.metadata.name" @click="removeAttachment(file)">×</button>
              </span>
            </transition-group>
            <section v-if="activeArchive" class="archive-panel" aria-label="压缩包文件清单">
              <div class="archive-heading">
                <strong class="attachment-name" :title="activeArchive.metadata.name">{{ activeArchive.metadata.name }}</strong>
                <span>可分析 {{ activeArchive.files.length }} 份</span>
                <span v-if="activeArchive.metadata.skipped_count" class="archive-skipped">已跳过 {{ activeArchive.metadata.skipped_count }} 项</span>
                <button class="icon-button" type="button" aria-label="收起文件清单" @click="archiveId = ''">×</button>
              </div>
              <div :key="archiveId + '-' + archivePage" class="archive-files" tabindex="0">
                <div v-for="(item, index) in activeArchive.files.slice((archivePage - 1) * 10, archivePage * 10)" :key="item.file_index" class="archive-entry">
                  <span>{{ (archivePage - 1) * 10 + index + 1 }}. {{ item.path }}</span>
                  <small>{{ archiveDescription(item) }}</small>
                </div>
              </div>
              <AiMcpPager v-if="activeArchive.files.length > 10" :page="archivePage" :total="activeArchive.files.length" @change="archivePage = $event" />
            </section>
            <textarea :key="handoffDraft ? 'handoff' : isL3Mode ? 'cost-' + sessionKey : 'ordinary'" ref="composer" v-model="input" class="chat-textarea" rows="2" maxlength="50000" :readonly="generating || loadingSession" aria-label="对话输入框"
              :placeholder="isL3Mode ? '输入成本核算问题，或上传文档、图片… 输入 / 用快捷指令' : '直接提问、粘贴截图，或上传文档、图片、压缩包… 输入 @ 选智能体，/ 用快捷指令'"
              @paste="onPaste" @input="onInput" @keydown="onComposerKeydown" @click="updateMention" @keyup.left.right.home.end="updateMention"></textarea>
            <div class="input-toolbar">
              <div class="input-tools">
                <input ref="fileInput" class="file-input" type="file" multiple :accept="documentExtensions.join(',')" @change="onFileChange">
                <button class="ai-button" :title="documentHint" :disabled="generating || uploading || attachments.length >= 3 || !bootReady || loadingSession || !!pendingTurn" @click="$refs.fileInput.click()"><i :class="uploading ? 'green-spinner' : 'el-icon-paperclip'" aria-hidden="true"></i>{{ uploading ? '正在解析…' : '传文件' }}</button>
                <button class="ai-button" :disabled="!bootReady" aria-haspopup="dialog" title="新建个人知识，支持文档、图片和视频" @click="openPersonalKb('create')"><i class="el-icon-collection" aria-hidden="true"></i>存入我的知识库</button>
                <button class="ai-button" :disabled="creatingSession || loadingSession || !bootReady" :aria-expanded="String(atOpen)" @click="toggleAt">@ 选智能体</button>
              </div>
              <div class="send-actions">
                <span class="input-hint">Enter 发送 · Shift+Enter 换行</span>
                <button ref="contextTrigger" type="button" class="context-ring-trigger" :class="contextLevel"
                  aria-haspopup="dialog" aria-controls="ai-context-panel" :aria-expanded="String(contextOpen)"
                  :aria-label="'上下文额度，已用 ' + contextPercentLabel + '，' + contextLevelLabel"
                  :title="'上下文额度 · 已用 ' + contextPercentLabel" @click.stop="toggleContextPanel"
                  @keydown.up.down.prevent="openContextPanel">
                  <i v-if="compacting" class="green-spinner" aria-hidden="true"></i>
                  <svg v-else width="18" height="18" viewBox="0 0 20 20" fill="none" stroke-width="2.5" aria-hidden="true">
                    <circle cx="10" cy="10" r="7.5" stroke="#e2e8f0" />
                    <circle class="context-arc" cx="10" cy="10" r="7.5" stroke="currentColor" stroke-linecap="round"
                      transform="rotate(-90 10 10)" pathLength="100" stroke-dasharray="100 100"
                      :stroke-dashoffset="100 - contextArcPercent" :opacity="contextArcPercent ? 1 : 0" />
                  </svg>
                  <span>{{ contextPercentLabel }}</span>
                </button>
                <div class="send-slot">
                  <transition name="send-switch" @before-leave="disableLeavingControls">
                    <button v-if="activeRun && !loadingSession" key="stop" class="send-button stop-button" title="停止生成" aria-label="停止生成" @click="stopGeneration"><span aria-hidden="true"></span></button>
                    <button v-else key="send" class="send-button" title="发送消息" aria-label="发送消息" :disabled="!canStartTurn || !!editingKey || !input.trim() && !attachments.length" @click="sendMessage"><i class="el-icon-top" aria-hidden="true"></i></button>
                  </transition>
                </div>
              </div>
            </div>
          </div>
        </div>
      </footer>
    </section>

    <AiMyTokensDialog v-if="myTokensOpen" :visible.sync="myTokensOpen" @updated="refreshModelUsage" />
    <AiPersonalKbDialog :visible.sync="personalKbOpen" :initial-mode="personalKbMode" :can-manage-tokens="!!permissions.token_manage"
      @updated="personalKb = $event" @token-updated="refreshModelUsage" />
    <AiPersonalMemoryDialog :visible.sync="personalMemoryOpen" :extract-source="extractSource" :initial-summary="personalMemory"
      @updated="personalMemory = $event" @connect-mcp="openPersonalKb('memory-mcp')" />
    <crm-followup-dialog ref="aiFollowupDialog" @saved="onFollowupSaved" />
    <crm-lead-form-dialog ref="aiLeadFormDialog" @saved="onLeadSaved" />
    <crm-lead-action-dialog ref="aiLeadActionDialog" @changed="onLeadAssigned" />
    <el-dialog class="ai-dialog image-dialog" modal-class="ai-chat-mask" title="图片预览" :visible="!!previewImage"
      width="960px" append-to-body top="0" :close-on-click-modal="false" :close-on-press-escape="true" @close="previewImage = null">
      <template v-if="previewImage">
        <p v-if="previewImage.failed" role="alert">图片无法加载。链接有效期为 30 分钟，请重新打开对话后再试。</p>
        <img v-else class="image-original" :src="previewImage.url" :alt="previewImage.name" referrerpolicy="no-referrer"
          @error="previewImage && (previewImage.failed = true)">
        <div class="image-caption">{{ previewImage.name }}</div>
      </template>
    </el-dialog>
    <el-dialog class="ai-dialog list-dialog" modal-class="ai-chat-mask" title="选择跟进对象" :visible.sync="targetOpen"
      width="780px" append-to-body top="0" :close-on-click-modal="false" @close="closeTargetPicker">
      <div class="dialog-content">
        <form class="dialog-filters" @submit.prevent="searchTargets">
          <div class="segmented" role="group" aria-label="跟进对象类型">
            <button v-for="type in targetTypes" :key="type" type="button" :class="{ selected: type === targetType }"
              :aria-pressed="String(type === targetType)" @click="switchTargetType(type)">{{ contextLabels[type] }}</button>
          </div>
          <input v-model="targetKeyword" class="ai-input" maxlength="160" aria-label="搜索跟进对象"
            :placeholder="targetType === 'opportunity' ? '商机编号、名称或客户名称' : '客户编码、名称、联系人或电话'">
          <button class="ai-button primary" :disabled="targetLoading"><i class="el-icon-search"></i>查询</button>
          <button class="ai-button" type="button" @click="resetTargets">重置</button>
        </form>
        <div ref="targetScroll" class="table-scroll" :aria-busy="targetLoading">
          <table class="management-table target-table">
            <thead><tr><th>{{ contextLabels[targetType] }}编号</th><th>名称</th><th>对接人</th><th>操作</th></tr></thead>
            <tbody>
              <tr v-if="targetLoading"><td colspan="4" class="empty-cell">正在查询…</td></tr>
              <tr v-else-if="targetError"><td colspan="4" class="empty-cell error-text" role="alert">{{ targetError }}</td></tr>
              <tr v-else-if="!targetRows.length"><td colspan="4" class="empty-cell">暂无匹配的{{ contextLabels[targetType] }}</td></tr>
              <tr v-for="row in targetRows" :key="targetType + row.id">
                <td>{{ targetType === 'opportunity' ? row.opportunity_no : row.customer_code }}</td>
                <td><strong v-if="targetType === 'opportunity'">{{ row.name }}</strong>{{ row.customer_name }}</td>
                <td>{{ row.contact_name || '—' }}</td>
                <td>
                  <button v-if="canSelectTarget(row)" class="text-button" @click="selectTarget(row)">选择并带入</button>
                  <span v-else class="muted">不可跟进</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <ai-mcp-pager slot="footer" :page="targetPage" :total="targetTotal" :size="10" :disabled="targetLoading" @change="loadTargets" />
    </el-dialog>

    <el-dialog class="ai-dialog list-dialog manager-dialog" modal-class="ai-chat-mask" title="管理智能体" :visible.sync="managerOpen" width="960px" append-to-body top="0" :close-on-click-modal="false">
      <div class="dialog-content">
        <form class="dialog-filters" @submit.prevent="searchAgents"><input v-model="managerKeyword" class="ai-input" placeholder="按名称搜索智能体" maxlength="160" aria-label="搜索智能体"><button class="ai-button primary" :disabled="managerLoading">查询</button></form>
        <p v-if="managerError" class="error-text" role="alert">{{ managerError }}</p>
        <div class="table-scroll" :aria-busy="managerLoading">
          <table class="management-table">
            <thead><tr><th>名称</th><th>归属</th><th>安全级</th><th>版本</th><th>状态</th><th>操作</th></tr></thead>
            <tbody v-if="managerLoading" aria-label="正在加载智能体">
              <tr v-for="n in 6" :key="n" aria-hidden="true">
                <td colspan="6"><div class="skeleton table-skeleton"><span v-for="bar in 6" :key="bar"></span></div></td>
              </tr>
            </tbody>
            <tbody v-else>
              <tr v-for="agent in managedAgents" :key="agent.id">
                <td>{{ agent.name }}</td>
                <td>{{ agent.scope_type === 'system' ? '系统' : agent.is_mine ? '个人 · 我创建的' : '个人 · ' + (agent.created_by_name || '其他用户') }}</td>
                <td>
                  <span v-if="agent.security_level === 'L3'" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
                  <span v-else class="level-badge">{{ agent.security_level }}</span>
                </td>
                <td>v{{ agent.published_version ? agent.published_version.version_no : '—' }}</td>
                <td><span class="status-pill" :class="{ ok: agent.status === 'published' }">{{ agent.status === 'published' ? '启用' : '停用' }}</span></td>
                <td>
                  <span v-if="agent.security_level === 'L3'" class="muted">系统内置（只读）</span>
                  <div v-else-if="agent.can_manage" class="table-actions">
                    <button class="text-button" :disabled="!!managerBusy || generating" @click="toggleAgent(agent)">{{ agent.status === 'published' ? '停用' : '启用' }}</button>
                    <button class="text-button" :disabled="!!managerBusy || generating" @click="showAction('editAgent', agent)">编辑</button>
                    <button class="text-button danger-text" :disabled="!!managerBusy || generating" @click="showAction('deleteAgent', agent)">删除</button>
                  </div>
                  <span v-else class="muted">只读</span>
                </td>
              </tr>
              <tr v-if="!managedAgents.length"><td colspan="6" class="empty-cell">暂无智能体</td></tr>
            </tbody>
          </table>
        </div>
        <div class="dialog-pager"><span>共 {{ managerTotal }} 条 · 10 条/页</span><el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :current-page="managerPage" :total="managerTotal" :disabled="managerLoading" @current-change="changeManagerPage" /></div>
      </div>
      <div slot="footer"><button class="ai-button" @click="managerOpen = false">关闭</button></div>
    </el-dialog>

    <el-dialog v-if="permissions.audit_view" class="ai-dialog list-dialog" modal-class="ai-chat-mask" title="调用审计" :visible.sync="auditOpen" width="1100px" append-to-body top="0" :close-on-click-modal="false">
      <div class="dialog-content">
        <form class="dialog-filters" @submit.prevent="searchAudit">
          <div class="segmented audit-status" role="group" aria-label="调用状态"><button v-for="option in auditStatusOptions" :key="option.value" type="button" :class="{ selected: auditStatus === option.value }" :aria-pressed="String(auditStatus === option.value)" @click="auditStatus = option.value">{{ option.label }}</button></div>
          <div class="segmented" role="group" aria-label="关键词类型"><button v-for="option in auditFieldOptions" :key="option.value" type="button" :class="{ selected: auditSearchField === option.value }" :aria-pressed="String(auditSearchField === option.value)" @click="auditSearchField = option.value">{{ option.label }}</button></div>
          <input v-model="auditKeyword" class="ai-input" placeholder="输入关键词（精确匹配）" maxlength="64" aria-label="审计关键词"><button class="ai-button primary" :disabled="auditLoading">查询</button>
        </form>
        <p v-if="auditError" class="error-text" role="alert">{{ auditError }}</p>
        <div class="table-scroll" :aria-busy="auditLoading">
          <table class="audit-table">
            <thead><tr><th>时间 / 调用追踪号</th><th>操作人</th><th>智能体</th><th>等级</th><th>调用工具</th><th>模型</th><th class="numeric">Tokens</th><th class="numeric">耗时</th><th>状态</th></tr></thead>
            <tbody v-if="auditLoading" aria-label="正在加载审计记录">
              <tr v-for="n in 6" :key="n" aria-hidden="true">
                <td colspan="9"><div class="skeleton table-skeleton"><span v-for="bar in 9" :key="bar"></span></div></td>
              </tr>
            </tbody>
            <tbody v-else>
              <tr v-for="log in auditRows" :key="log.id">
                <td>
                  <div class="audit-time">
                    <span>{{ formatTime(log.created_at) }}</span>
                    <button v-if="log.trace_id" type="button" class="text-button" title="复制调用追踪号" aria-label="复制调用追踪号" @click="copyText(log.trace_id, '调用追踪号已复制')">
                      <i class="el-icon-document-copy" aria-hidden="true"></i> 复制
                    </button>
                  </div>
                  <code class="audit-trace">{{ log.trace_id || '—' }}</code>
                </td>
                <td>{{ log.user_name }}<small>#{{ log.user_legacy_id }}</small></td>
                <td>{{ agentName(log.agent_code) }}<small>{{ log.agent_code }}</small></td>
                <td>
                  <span v-if="log.security_level === 'L3'" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
                  <span v-else class="level-badge">{{ log.security_level }}</span>
                </td>
                <td>
                  <div v-for="code in log.tool_codes_used || []" :key="code">{{ toolName(code, log.security_level) }}</div>
                  <span v-if="!log.tool_codes_used || !log.tool_codes_used.length">—</span>
                </td>
                <td>{{ log.model_name || '—' }}</td>
                <td class="numeric">{{ log.total_tokens || 0 }}</td>
                <td class="numeric">{{ log.latency_ms }}ms</td>
                <td>
                  <span class="status-pill" :class="log.status">{{ auditStatusText(log.status) }}</span>
                  <small v-if="log.error_message">{{ log.error_message }}</small>
                </td>
              </tr>
              <tr v-if="!auditRows.length"><td colspan="9" class="empty-cell">暂无调用记录</td></tr>
            </tbody>
          </table>
        </div>
        <div class="dialog-pager"><span>共 {{ auditTotal }} 条 · 10 条/页</span><el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :current-page="auditPage" :total="auditTotal" :disabled="auditLoading" @current-change="changeAuditPage" /></div>
      </div>
      <div slot="footer"><button class="ai-button" @click="auditOpen = false">关闭</button></div>
    </el-dialog>

    <el-dialog class="ai-dialog action-dialog" modal-class="ai-chat-action-mask" :title="actionTitle" :visible.sync="actionOpen" :width="actionType === 'editAgent' ? '660px' : '560px'" append-to-body top="0" :close-on-click-modal="false" :before-close="closeAction">
      <form class="action-form" @submit.prevent="submitAction">
        <template v-if="actionType === 'editAgent'">
          <label>名称<input v-model="actionForm.name" class="ai-input" maxlength="100" :disabled="actionBusy" required></label>
          <label>系统指引<textarea v-model="actionForm.system_prompt" class="ai-input prompt-editor" rows="4" maxlength="30000" :disabled="actionBusy" required></textarea></label>
          <div class="agent-tools" role="group" aria-label="挂载工具">
            <div class="agent-tools-heading">
              挂载工具
              <span class="kb-count-chip" aria-live="polite">已选 {{ actionForm.tool_codes.length }} / {{ toolLimit }}</span>
            </div>
            <p v-if="editingGeneral" class="muted">通用助手会自动接入已启用的公司知识库（仍按员工角色与权限隔离）。</p>
            <p v-if="actionForm.tool_codes.length >= toolLimit" class="muted">最多选择 {{ toolLimit }} 项，请先取消一项再添加。</p>
            <p v-if="editingGeneral && editToolOptions.some(tool => tool.automatic && !tool.selected)" class="muted">标为“自动”的工具即使未勾选，对话时仍会接入。</p>
            <div v-if="editToolOptions.length" class="agent-tool-grid">
              <button v-for="tool in editToolOptions" :key="tool.code" type="button" class="agent-tool"
                :aria-pressed="String(tool.selected)" :disabled="actionBusy || (!tool.selected && actionForm.tool_codes.length >= toolLimit)"
                @click="toggleAgentTool(tool.code)">
                <i :class="tool.selected ? 'el-icon-check' : 'el-icon-plus'" aria-hidden="true"></i>
                <span>{{ tool.name }}</span>
                <small>{{ tool.source }}{{ tool.automatic ? ' · 自动' : '' }}</small>
              </button>
            </div>
            <p v-else class="muted">当前账号在此密级下暂无可用工具。</p>
          </div>
        </template>
        <p v-if="actionType === 'deleteSession'">确定删除对话「{{ actionTarget.title }}」？所有分支的对话附件原件将同步删除，无法恢复。个人知识库不受影响。</p>
        <p v-if="actionType === 'deleteAgent'">确定删除「{{ actionTarget.name }}」？删除后无法再选择该智能体，新对话请改用其他智能体。</p>
        <p v-if="actionError" class="error-text" role="alert">{{ actionError }}</p>
      </form>
      <div slot="footer" class="action-group"><button class="ai-button" :disabled="actionBusy" @click="actionOpen = false">取消</button><button class="ai-button" :class="actionType.startsWith('delete') ? 'danger-outline' : 'primary'" :disabled="actionBusy" @click="submitAction">{{ actionBusy ? '正在保存…' : actionType.startsWith('delete') ? '确认删除' : '保存' }}</button></div>
    </el-dialog>
    <transition name="popover-scale" @before-leave="disableLeavingControls">
      <div v-if="modelOpen" id="ai-model-panel" ref="modelPanel" class="model-panel" :style="modelPosition" role="dialog" aria-label="选择模型" @click.stop @keydown="onModelKeydown">
        <div class="model-panel-columns">
          <div class="provider-list" role="group" aria-label="主要模型 / 服务商">
            <span class="panel-label">主要模型 / 服务商</span>
            <button v-for="provider in providers" :key="provider.service_code" type="button" :class="{ selected: hoveredProviderCode === provider.service_code }" :aria-pressed="String(hoveredProviderCode === provider.service_code)" @mouseenter="hoveredProviderCode = provider.service_code" @focus="hoveredProviderCode = provider.service_code" @click="hoveredProviderCode = provider.service_code">
              <span>{{ provider.name }}<small v-if="provider.service_code === runtime.service_code" class="default-badge">默认</small></span><small>{{ provider.models.length }} 个型号</small>
            </button>
          </div>
          <div class="model-list" role="group" aria-label="次要模型 / 具体型号">
            <span class="panel-label">次要模型 / 具体型号</span>
            <button v-for="model in hoveredProviderModels" :key="model" type="button" :class="{ selected: hoveredProviderCode === selectedServiceCode && model === selectedModelName }" :aria-pressed="String(hoveredProviderCode === selectedServiceCode && model === selectedModelName)" @click="chooseModel(model)">
              <span>
                <strong>{{ model }} <span v-if="supportsVision(hoveredProviderCode, model)" class="vision-mini">识图</span></strong>
                <span v-if="modelBadges[model]" class="quota-chips">
                  <small v-for="badge in modelBadges[model]" :key="badge.label" :class="{ full: badge.full }" :title="badge.hint">{{ badge.label }}</small>
                </span>
                <small v-else>{{ modelDescription(model) }}</small>
              </span>
              <small v-if="hoveredProvider && hoveredProvider.default_model === model" class="default-badge">默认</small><i v-if="hoveredProviderCode === selectedServiceCode && model === selectedModelName" class="el-icon-check" aria-label="已选中"></i>
            </button>
            <p v-if="!hoveredProviderModels.length" class="empty-note">该服务商暂无可用型号</p>
          </div>
        </div>
        <div v-if="accountUsage.length" class="account-usage" aria-label="账号总用量">
          <span v-for="item in accountUsage" :key="item.label" :class="{ full: item.full }">
            <strong>{{ item.label }}已用</strong> {{ item.value }}
          </span>
        </div>
        <div class="model-panel-foot"><button v-if="canViewServices()" class="text-button" @click="configureModel">前往系统配置 → 第三方服务 <i class="el-icon-top-right" aria-hidden="true"></i></button><span v-else>配置更多厂商请联系管理员</span><button class="icon-button" aria-label="关闭模型选择" @click="closeModelPanel(true)">×</button></div>
      </div>
    </transition>
    <transition name="popover-scale" @before-leave="disableLeavingControls">
      <section v-if="contextOpen" id="ai-context-panel" ref="contextPanel" class="context-panel" :class="contextLevel"
        :style="contextPosition" role="dialog" aria-labelledby="ai-context-title" @click.stop @keydown="onContextKeydown">
        <div class="context-heading">
          <strong id="ai-context-title">上下文额度</strong>
          <span class="context-badge">{{ contextLevelLabel }}</span>
          <button type="button" class="icon-button" aria-label="关闭上下文额度" @click="closeContextPanel(true)">×</button>
        </div>
        <div class="context-numbers" aria-live="polite">
          <strong>已用 {{ contextPercentLabel }}</strong>
          <span>{{ formatContextTokens(contextUsedTokens) }} / {{ formatContextTokens(contextWindow) }} Token</span>
        </div>
        <div class="context-meter" role="progressbar" aria-label="上下文使用率" aria-valuemin="0" aria-valuemax="100"
          :aria-valuenow="contextPercent" :aria-valuetext="contextPercentLabel">
          <span :style="{ width: (contextUsedTokens ? Math.max(1, contextPercent) : 0) + '%' }"></span>
          <i :style="{ left: contextThreshold + '%' }" :title="contextThreshold + '% 自动压缩'"></i>
        </div>
        <p class="context-notice">{{ contextNotice }}</p>
        <dl class="context-details">
          <dt>当前模型</dt>
          <dd class="context-model">
            <span :title="selectedModelName">{{ selectedModelName || '未选择' }}</span>
            <span>· 上限 {{ formatContextTokens(contextWindow) }} Token</span>
          </dd>
          <dt>当前分支</dt>
          <dd>{{ contextStats.active_messages || 0 }} 条原文<span v-if="contextStats.has_summary"> · 已压缩 {{ contextStats.compressed_count }} 条</span></dd>
          <dt>计量方式</dt>
          <dd>{{ contextMeasurement }}</dd>
        </dl>
        <button type="button" class="context-compact-btn" :disabled="!canCompact" :aria-busy="String(compacting)"
          aria-describedby="ai-context-help" @click="compactContext">
          <i :class="compacting ? 'green-spinner' : 'el-icon-files'" aria-hidden="true"></i>
          {{ compacting ? '正在压缩上下文…' : '手动压缩上下文' }}
        </button>
        <p id="ai-context-help" class="context-help">{{ contextCompactReason || '将较早对话提炼为前情摘要并释放上下文，本次压缩计入模型调用额度' }}</p>
      </section>
    </transition>
    <textarea ref="copyBuffer" class="copy-buffer" tabindex="-1" aria-hidden="true" readonly></textarea>
  </div>
</template>

<script>
import { getAiBootstrap, listAiSessions, createAiSession, getAiSession, compactAiSession, renameAiSession, deleteAiSession, extractAiAttachment, deleteAiAttachment, listAiAgents, publishAiAgentDraft, updateAiAgent, deleteAiAgent, listAiAuditLogs, streamAiMessage } from '../../../api/erp/ai'
import { hasOpenProposal, renderAiMarkdown, stripAgentDraft } from '../../../utils/aiMarkdown'
import { writeOrderPrefill, clearOrderPrefill } from '@/utils/aiPrefillBridge'
import { listCrmOpportunities } from '@/api/erp/crm'
import { listSalesCustomers } from '@/api/erp/sales'
import CrmFollowupDialog from '@/components/crm/CrmFollowupDialog.vue'
import CrmLeadFormDialog from '@/components/crm/CrmLeadFormDialog.vue'
import CrmLeadActionDialog from '@/components/crm/CrmLeadActionDialog.vue'
import AiMcpPager from './AiMcpPager.vue'
import AiPrefillCard from './AiPrefillCard.vue'
import AiAttendanceCard from './AiAttendanceCard.vue'
import { takeAttendanceEntry } from '../hr/attendance/attendanceAiNavigation'
import AiProposalCard from './AiProposalCard.vue'
import AiPagedTableCard from './AiPagedTableCard.vue'
import AiPersonalKbDialog from './AiPersonalKbDialog.vue'
import AiMyTokensDialog from './AiMyTokensDialog.vue'
import AiPersonalMemoryDialog from './AiPersonalMemoryDialog.vue'

const quotaPeriods = [['today', '今日'], ['month', '本月']]
const quotaUnits = ['calls', 'tokens']
const pendingSyncNotice = '服务端尚未确认本轮保存，请稍后再刷新对话。'
const atLimit = period => quotaUnits.some(unit => period?.[unit + '_limit'] != null && period[unit] >= period[unit + '_limit'])

function quotaAmount(period, unit) {
  const used = period[unit].toLocaleString('zh-CN')
  const limit = period[unit + '_limit']
  return limit == null ? used : used + '/' + limit.toLocaleString('zh-CN')
}

const builtinQuickPrompts = {
  attendance_assistant: ['昨天谁迟到了？请结合打卡和审批核对', '汇总本月考勤和未绑定钉钉的人员', '哪些补休将在 15 天内过期？', '查看本月排班和近三个月轮值次数'],
  general: ['列出本周待交付的销售订单，标明交期与当前进度', '帮我查看近期商机的跟进记录和待确认事项', '查看双滤高配智能款的现有 SKU 与默认 BOM', '梳理当前生产工单中需要协调的缺件问题'],
  crm_reply: [
    '粘贴一段客户聊天记录或截图，帮我分析客户性格、提取行业地区和标签，并整理录线索',
    '客户说设备比别家贵 2000 元，结合他的顾虑和性格帮我写两套高情商微信回复',
    '帮我查近期重点商机的跟进记录，找出当前最大卡点并建议下一步推进话术',
    '按刚聊完的客户沟通情况，帮我直接整理一条 CRM 跟进记录预填卡'
  ],
  proposal_writer: [
    '客户是农村/工厂井水（发黄有铁锰和异味，每天10吨、380V），帮我梳理水质配置建议单',
    '结合这份配置需求，直接按公司一页式模板生成方案报价单草稿看渲染效果',
    '上传水质化验单图片，帮我核对关键超标指标并给出预处理与主机选型思路',
    '列出当前已录入的所有方案书模板类型与各自适用场景，帮我选一套合适的'
  ],
  daily_report: ['汇总本周可见日报中的目标、实际进展和待办事项', '查看最近七天的客户跟进，哪些商机需要优先推进？', '整理本周日报里提出的求助，标明已有的处理记录', '根据本周日报和商机记录，整理明天的跟进建议'],
  mfg_insight: ['查看本周待完工工单，按交期列出当前工序与风险', '哪些工单有缺件提醒或子件尚未开工？', '汇总本周焊接、打磨和总装的返工及实际工时', '整理当前工单的主子件进展，列出需要协调的环节'],
  cost_advisor: [
    '拆解最近发货的净水设备订单，分别列出材料、包装、承运费、提成和售后损耗',
    '双滤高配智能款做 3 台，按默认 BOM 测算成本，标出缺价物料和采购涨跌超过 10% 的物料',
    '查看近 30 天各产品的毛利和亏损订单，区分已结清与含在制的订单',
    '双滤高配智能款每台拟报价 8000 元，比较原价、95 折、9 折和 85 折的预计毛利'
  ],
  agent_builder: ['帮我创建一个整理客户跟进记录的助手', '创建一个关注工单交期与缺件的生产助手', '我想把团队日报汇总成明日行动清单', '创建一个根据现有商品配置起草客户回复的助手']
}
const generalCommands = [
  { name: '总结要点', prompt: '总结核心结论、异常点与下一步待办' },
  { name: '客户话术', prompt: '按微信沟通语气起草 2～3 版可直接发给客户的回复，不擅自承诺未核实的价格和交期' },
  { name: '对比表格', prompt: '按关键维度整理成简洁对比表，突出差异与选型建议' },
  { name: '风险排查', prompt: '逐项排查当前进度卡点、延期风险、缺料与待确认事项' },
  { name: '方案提纲', prompt: '整理面向客户的设备选型方案提纲，并列出还需向客户确认的参数清单' },
  { name: '简化润色', prompt: '压缩冗余表述，改写成更简短专业的汇报/回复文案' }
]
const costCommands = [
  { name: '成本拆解', prompt: '按材料、包装、承运费、提成与售后损耗拆解订单实际成本，标出暂估和缺价项' },
  { name: '毛利测算', prompt: '按默认 BOM 测算预计成本与不同折扣档位的毛利，标出采购涨跌异常物料' },
  { name: '亏损排查', prompt: '排查近期低毛利或亏损订单的主要原因，区分已证实原因与待核实因素' }
]
const builtinOrder = ['general', 'crm_reply', 'proposal_writer', 'daily_report', 'attendance_assistant', 'mfg_insight', 'cost_advisor']
const ordinaryToolLevels = { L1: ['L1'], L2: ['L1', 'L2'] }
const toolSources = { builtin: 'ERP 内置', dify_kb: '公司知识库', erp_view: '自定义视图', http_readonly: '外部接口', mcp_remote: '远端 MCP' }
const imageExtensions = ['.jpg', '.jpeg', '.png', '.webp']
const imageTypes = { 'image/jpeg': '.jpg', 'image/png': '.png', 'image/webp': '.webp' }
const directExtensions = ['.txt', '.md', '.csv', '.json', '.docx', '.xlsx', '.xls', '.pdf', ...imageExtensions]
const isArchive = file => /\.(zip|rar)$/i.test(file.name)
const costArchiveNotice = '成本分析对话请直接上传文档或图片，暂不支持压缩包。'
const MB = 1024 * 1024
const usesVision = file => ['image', 'scanned_pdf'].includes(file.metadata.kind)
const contextLabels = { opportunity: '商机', customer: '客户', lead: '线索', sales_order: '销售订单' }
const visionNotice = '已自动检测当前已启用的模型，均不支持识图。请在「系统配置 → 第三方服务 → AI 模型服务」添加并启用支持看图的模型（如通义千问 VL、豆包视觉、Gemini、GPT-4o）。'
const unwrap = response => response.data.data
const emptyMemory = () => ({ total_count: 0, enabled_count: 0, max_items: 20, enabled_chars: 0, max_chars: 1500, stale_count: 0, recent_sessions_since_update: 0, suggest_refresh: false })

function readStoredJson(key) {
  try { return JSON.parse(localStorage.getItem(key)) } catch { return null }
}

function chatAccountUid() {
  for (const key of ['erp_user', 'erp_me']) {
    const profile = readStoredJson(key)
    const user = profile?.user || profile
    for (const id of [user?.legacy_id, user?.id, user?.username]) {
      if ((typeof id === 'string' || typeof id === 'number') && id && String(id).trim()) return String(id).trim()
    }
  }
  return ''
}

const draftText = text => text.length <= 4000 ? text : Array.from(text).slice(0, 4000).join('')

// SSE 会替换 v-html 内的按钮。只记录消息、按钮类型和序号，每次渲染后在当前消息内定位。
function syncCopyFeedback(el, { value, oldValue }) {
  if (!value && !oldValue) return
  const previous = el.querySelector('button.is-copied')
  const current = value && el.querySelectorAll(value.selector)[value.index]
  if (previous === current) return
  if (previous) {
    previous.classList.remove('is-copied')
    previous.textContent = previous.getAttribute('aria-label')
  }
  if (current) {
    current.classList.add('is-copied')
    current.textContent = '✓ 已复制'
  }
}

export default {
  name: 'AiChat',
  components: {
    AiPagedTableCard, AiPersonalKbDialog, AiMyTokensDialog, AiPersonalMemoryDialog, AiPrefillCard, AiProposalCard, AiAttendanceCard,
    AiMcpPager, CrmFollowupDialog, CrmLeadFormDialog, CrmLeadActionDialog
  },
  directives: {
    copyFeedback: { inserted: syncCopyFeedback, componentUpdated: syncCopyFeedback }
  },
  data() {
    return {
      historyOpen: window.innerWidth > 1180, narrow: window.innerWidth <= 1180,
      handoffDraft: false, sessionDrafts: {}, pinnedSessionIds: [], reasoningExpanded: {},
      archiveId: '', archivePage: 1, previewImage: null,
      contextLabels, pendingContext: null,
      targetOpen: false, targetCard: null, targetType: '', targetKeyword: '', targetQuery: '',
      targetLoading: false, targetRows: [], targetPage: 1, targetTotal: 0, targetError: '',
      bootLoading: false, bootReady: false, bootError: '', runtime: { configured: false, providers: [] }, permissions: {}, agents: [], tools: [],
      myTokensOpen: false, modelQuota: {},
      noModelNotice: '当前角色暂未分配可用 AI 模型，请联系管理员或部门负责人在「工具与 MCP → 模型权限与用量」中开通。',
      personalKb: { enabled_count: 0, total_count: 0, media_bytes: 0 }, personalKbOpen: false, personalKbMode: 'list',
      personalMemory: emptyMemory(), personalMemoryOpen: false, extractSource: null,
      compactingSessions: [],
      contextOpen: false, contextPosition: {},
      selectedAgentCode: 'general', selectedServiceCode: '', selectedModelName: '', agentPage: 1, agentLastPage: 1, loadingMoreAgents: false,
      sessionAgent: null, sessionAgentStatus: 'active', pendingSessionModel: null,
      modelOpen: false, hoveredProviderCode: '', modelPosition: {},
      sessions: [], sessionPage: 1, sessionTotal: 0, sessionKeyword: '', sessionQuery: '', sessionError: '', sessionsLoading: false, sessionsLoaded: false,
      renamingId: null, renameTitle: '', renameBusy: false, editingKey: '', editContent: '', copiedKey: '', copiedBlock: null,
      currentSession: null, messages: [], branches: {}, branchAnchorId: null, messagePage: 1, messageLastPage: 1, messageTotal: 0, loadingSession: false, loadingEarlier: false,
      input: '', attachments: [], uploading: false, atOpen: false, slashOpen: false, atIndex: 0, mention: null,
      handoffKey: '', exportKey: '', handoffPosition: {}, stickToBottom: true,
      creatingSession: false, activeRuns: {}, pendingTurns: {}, syncingTurns: {}, pendingSyncTimers: {}, unreadSessionStatus: {},
      notice: { text: '', error: false },
      toast: { text: '' }, showScrollBottom: false, dragDepth: 0,
      drafts: {}, publishedCards: {}, publishingKey: '',
      managerOpen: false, managerKeyword: '', managerQuery: '', managedAgents: [], managerPage: 1, managerTotal: 0, managerLoading: false, managerBusy: null, managerError: '',
      auditOpen: false, auditStatus: '', auditSearchField: 'agent_code', auditKeyword: '', auditQuery: {}, auditRows: [], auditPage: 1, auditTotal: 0, auditLoading: false, auditError: '',
      auditStatusOptions: [{ value: '', label: '全部状态' }, { value: 'ok', label: '成功' }, { value: 'stopped', label: '已停止' }, { value: 'denied', label: '无权限' }, { value: 'failed', label: '失败' }],
      auditFieldOptions: [{ value: 'agent_code', label: '智能体代码' }, { value: 'user_legacy_id', label: '操作人编号' }, { value: 'trace_id', label: '调用追踪号' }],
      scopeOptions: [{ value: 'personal', label: '个人智能体' }, { value: 'system', label: '系统智能体' }],
      actionOpen: false, actionType: '', actionTarget: {}, actionForm: { name: '', system_prompt: '', tool_codes: [] }, toolLimit: 20, actionBusy: false, actionError: ''
    }
  },
  computed: {
    isL3Mode() {
      // 路由可在智能体目录加载前指定成本参谋，权限撤销时目录也会先被清空。
      return this.selectedAgentCode === 'cost_advisor' || this.currentSession?.agent_code === 'cost_advisor'
        || this.activeAgent.security_level === 'L3' || this.currentSession?.security_level === 'L3'
    },
    authorizedCostAgent() {
      return this.permissions.cost_analyze && this.activeAgent.code === 'cost_advisor' && this.activeAgent.security_level === 'L3'
    },
    documentExtensions() {
      return this.isL3Mode ? directExtensions : [...directExtensions, '.zip', '.rar']
    },
    documentHint() {
      const archive = this.isL3Mode ? '' : 'ZIP / RAR ≤30 MB，每包最多分析 30 份文件。'
      return `每轮最多 3 份附件。${archive}PDF ≤15 MB，扫描件识别前 3 页。TXT、MD、CSV、JSON、DOCX、XLSX、XLS、JPG、JPEG、PNG、WebP ≤5 MB。发送后按配置归档原件，与个人知识库共用空间。`
    },
    activeArchive() {
      return this.attachments.find(file => file.extraction_id === this.archiveId && file.metadata.kind === 'archive')
    },
    activeSessionId() { return this.currentSession?.id || null },
    sessionKey() { return String(this.activeSessionId || '__new__') },
    unreadCompletedCount() { return Object.values(this.unreadSessionStatus).filter(result => result.status === 'completed').length },
    activeRunCount() { return Object.keys(this.activeRuns).length },
    activeRun() { return this.activeSessionId ? (this.activeRuns[this.activeSessionId] || null) : null },
    proposalProgress() {
      const message = this.activeRun?.assistant
      if (this.isL3Mode || !message?.streaming || message.structured_card_json) return ''
      if (this.activeRun.phase === 'proposal_review') return '正在复核并优化原理图…'
      // 两个围栏可能分属不同的 SSE 分片，方案助手在文档闭合后保留进度条，直到成品卡到达。
      const waitingForCard = message.agent_code === 'proposal_writer' && /```[ \t]*proposal_doc\b/i.test(message.content)
      return waitingForCard || hasOpenProposal(message.content) ? '正在绘制高清矢量原理图与成品方案书…' : ''
    },
    generating() { return this.creatingSession || !!this.activeRun },
    preparingTurn() { return this.creatingSession || !!this.activeRun?.preparing },
    pendingTurn() { return this.activeSessionId ? (this.pendingTurns[this.activeSessionId] || null) : null },
    syncingTurn() { return this.activeSessionId ? !!this.syncingTurns[this.activeSessionId] : false },
    compacting() {
      return this.compactingSessions.includes(this.activeSessionId)
        || (this.activeRun?.phase === 'tool' && this.activeRun.toolName === 'ai.context.compress')
    },
    contextStats() { return this.currentSession?.context_compression || {} },
    contextWindow() {
      // 切换型号只改变分母，不能沿用上一次出站时服务端计算的百分比。
      const model = this.runtime.models?.find(item => item.service_code === this.selectedServiceCode && item.model_name === this.selectedModelName)
      return Math.max(4096, Number(model?.context_window) || Number(this.contextStats.context_window) || 128000)
    },
    contextUsedTokens() { return Math.max(0, Number(this.contextStats.used_tokens) || 0) },
    contextPercent() { return Math.min(100, Math.round(this.contextUsedTokens * 100 / this.contextWindow)) },
    contextPercentLabel() { return this.contextUsedTokens && !this.contextPercent ? '<1%' : this.contextPercent + '%' },
    contextArcPercent() { return this.contextUsedTokens ? Math.max(3, this.contextPercent) : 0 },
    contextThreshold() { return Math.round((this.contextStats.auto_compact_ratio || 0.8) * 100) },
    contextLevel() { return this.contextPercent >= 85 ? 'is-full' : this.contextPercent >= 65 ? 'is-high' : 'is-normal' },
    contextLevelLabel() { return { 'is-full': '快满了', 'is-high': '偏高', 'is-normal': '充裕' }[this.contextLevel] },
    contextNotice() {
      if (this.contextLevel === 'is-full') return '上下文快满了，建议立即手动压缩释放空间'
      if (this.contextLevel === 'is-high') return '上下文占用偏高，可适时手动压缩以节省额度'
      return `剩余约 ${this.formatContextTokens(this.contextWindow - this.contextUsedTokens)} Token · 达 ${this.contextThreshold}% 时自动压缩前情`
    },
    contextMeasurement() {
      if (this.contextStats.source === 'actual') return '上轮模型实测'
      if (this.contextStats.source === 'estimated') return '按系统指引与分支估算'
      return '开始对话后自动统计'
    },
    contextCanManualCompact() { return this.contextStats.can_manual_compact === true },
    contextCompactReason() {
      if (this.compacting) return '正在提炼较早对话，请稍候'
      if (this.generating) return '请等待本轮生成结束后再压缩'
      if (this.pendingTurn || this.syncingTurn) return '正在确认上轮回复，请稍后再压缩'
      if (!this.bootReady || this.bootLoading || this.loadingSession || this.loadingEarlier || this.uploading) return '正在加载对话或附件，请稍候'
      if (!this.currentSession || !this.messages.length || !this.currentBranchHeadId) return '发送消息后即可手动压缩上下文'
      if (this.sessionAgentUnavailable) return '当前智能体不可用，暂时无法压缩'
      if (!this.runtime.configured || !this.selectedModelName) return '请先选择可用模型'
      if (!this.contextCanManualCompact) {
        if (this.contextStats.active_messages == null) return '暂未获取到当前分支用量，请稍后重试'
        if (this.contextStats.active_messages < 4) return '当前对话不足 2 轮，暂无需压缩'
        return '当前分支缺少可写入摘要的助手回复，请继续对话后再压缩'
      }
      return ''
    },
    canCompact() { return !this.contextCompactReason },
    businessContext() {
      const ref = this.currentSession || this.pendingContext
      if (!ref?.context_ref_id) return null
      const type = ref.context_ref_type === 'crm_opportunity' ? 'opportunity' : ref.context_ref_type
      return { type: contextLabels[type] || '业务', label: ref.context_label || '#' + ref.context_ref_id }
    },
    canApplyOrder() {
      return !!this.permissions.sales_order_create && this.$can('sales_order.create')
    },
    canApplyLeadCreate() {
      return !!this.permissions.crm_lead_create && this.$can('crm.lead.create')
    },
    canApplyLeadAssign() {
      return !!this.permissions.crm_lead_assign && this.$can('crm.lead.assign')
    },
    targetTypes() {
      return ['opportunity', 'customer'].filter(this.canFollowType)
    },
    streamLoading() { return this.loadingSession || (this.bootLoading && !this.bootReady) },
    builderAgent() {
      return { code: 'agent_builder', name: '对话创建智能体', security_level: 'L2', description: '告诉我想创建的智能体做什么、需要哪些信息，我会在对话中生成配置确认卡。' }
    },
    sessionAgentUnavailable() {
      return !!this.currentSession && this.selectedAgentCode !== 'agent_builder' && this.sessionAgentStatus === 'unavailable'
    },
    activeAgent() {
      if (this.selectedAgentCode === 'agent_builder') return this.builderAgent
      const agent = this.agents.find(item => item.code === this.selectedAgentCode)
      if (agent && !this.sessionAgentUnavailable) return agent
      const latest = this.latestBranchAssistant
      const snapshot = latest?.agent_code === this.selectedAgentCode && latest.agent_name_snapshot
      return {
        code: this.selectedAgentCode, name: snapshot || this.currentSession?.agent_name_snapshot || (this.sessionAgentUnavailable ? '原智能体' : '简谈 AI · 通用助手'),
        security_level: this.currentSession?.security_level || '', description: '选择下方智能体，开始一段新对话。'
      }
    },
    tagAgents() {
      const rank = agent => {
        if (agent.scope_type !== 'system') return builtinOrder.length + (agent.is_mine ? 1 : 2)
        const index = builtinOrder.indexOf(agent.code)
        return index < 0 ? builtinOrder.length : index
      }
      return this.agents.filter(agent => agent.scope_type === 'system' || agent.is_mine || (this.currentSession && agent.code === this.selectedAgentCode))
        .sort((left, right) => rank(left) - rank(right))
    },
    atAgents() {
      const query = (this.mention?.query || '').toLocaleLowerCase()
      return [...this.tagAgents, this.builderAgent].filter(agent => agent.name.toLocaleLowerCase().includes(query))
    },
    slashCommands() {
      const query = (this.mention?.query || '').toLocaleLowerCase()
      return (this.isL3Mode ? costCommands : generalCommands)
        .filter(command => command.name.includes(query) || command.prompt.toLocaleLowerCase().includes(query))
    },
    quickPrompts() {
      if (this.selectedAgentCode === 'cost_advisor' && !this.authorizedCostAgent) return []
      const configured = this.activeAgent.published_version?.quick_prompts || []
      const fallback = builtinQuickPrompts[this.selectedAgentCode]
      const suggestions = Array.isArray(fallback) ? fallback : ['介绍一下你能帮我做什么']
      return [...new Set([...configured, ...suggestions])].slice(0, 4)
    },
    providers() { return this.runtime.providers || [] },
    activeTokenCount() { return this.permissions.self_service_token?.active_count || 0 },
    accountUsage() {
      return quotaPeriods.filter(([key]) => this.modelQuota[key]).map(([key, label]) => {
        const period = this.modelQuota[key]
        return { label, full: atLimit(period), value: quotaAmount(period, 'calls') + ' 次 · ' + quotaAmount(period, 'tokens') + ' Token' }
      })
    },
    modelBadges() {
      // 同名型号按服务商区分。后端 exhausted 也包含总额度耗尽，需同时核对账号的日/月计量。
      const result = Object.create(null)
      for (const model of this.modelQuota.models || []) {
        if (model.service_code !== this.hoveredProviderCode) continue
        const badges = []
        for (const [key, label] of quotaPeriods) {
          const period = model[key]
          const limits = quotaUnits.filter(unit => period?.[unit + '_limit'] != null)
          const value = limits.map(unit => quotaAmount(period, unit) + (unit === 'tokens' ? ' Token' : ' 次')).join(' · ')
          const totalFull = atLimit(this.modelQuota[key])
          const full = model.exhausted && (totalFull || atLimit(period))
          if (full || value) badges.push({
            full, label: label + (full ? '已满' : ' ' + value),
            hint: label + (totalFull ? '账号总额度已满' : '该模型已用 ' + value)
          })
        }
        if (badges.length) result[model.model_name] = badges
      }
      return result
    },
    activeProvider() { return this.providers.find(provider => provider.service_code === this.selectedServiceCode) },
    providerModels() { return this.activeProvider?.models || [] },
    hoveredProvider() { return this.providers.find(provider => provider.service_code === this.hoveredProviderCode) },
    hoveredProviderModels() { return this.hoveredProvider?.models || [] },
    activeTools() {
      const agent = this.activeAgent
      const codes = agent.published_version?.tool_codes || []
      // bootstrap 同时包含普通与成本工具。L3 为独立目录，不能按「不高于当前密级」继承。
      if (this.isL3Mode) {
        if (!this.authorizedCostAgent) return []
        return this.tools.filter(tool => tool.sensitivity_level === 'L3' && codes.includes(tool.code))
      }
      const levels = ordinaryToolLevels[agent.security_level] || []
      return this.tools.filter(tool => levels.includes(tool.sensitivity_level) && codes.includes(tool.code))
    },
    sessionGroups() {
      const today = new Date()
      today.setHours(0, 0, 0, 0)
      const yesterday = new Date(today)
      yesterday.setDate(today.getDate() - 1)
      const week = new Date(today)
      week.setDate(today.getDate() - 6)
      const pinned = { label: '置顶', sessions: [] }
      const groups = ['今天', '昨天', '近 7 天', '更早'].map(label => ({ label, sessions: [] }))
      this.sessions.forEach(session => {
        const rank = this.pinnedSessionIds.indexOf(String(session.id))
        const row = { session, status: this.sessionRunStatus(session.id), pinned: rank >= 0 }
        if (row.pinned) {
          pinned.sessions[rank] = row
          return
        }
        const date = this.parseDate(session.last_message_at || session.created_at)
        const index = date >= today ? 0 : date >= yesterday ? 1 : date >= week ? 2 : 3
        groups[index].sessions.push(row)
      })
      pinned.sessions = pinned.sessions.filter(Boolean)
      if (pinned.sessions.length) groups.unshift(pinned)
      return groups.filter(group => group.sessions.length)
    },
    canStartTurn() {
      return this.bootReady && this.runtime.configured && !this.sessionAgentUnavailable && !this.generating && !this.compacting && !this.loadingSession && !this.loadingEarlier && !this.uploading && !this.pendingTurn
        && (!this.isL3Mode || (this.authorizedCostAgent && (!this.currentSession || this.currentSession.security_level === 'L3')))
        && !!this.activeProvider && this.providerModels.includes(this.selectedModelName)
        && (this.selectedAgentCode === 'agent_builder' || this.agents.some(agent => agent.code === this.selectedAgentCode))
    },
    conversation() {
      const sorted = this.messages.slice().sort((left, right) => (Number(left.id) || Infinity) - (Number(right.id) || Infinity))
      const byId = new Map(sorted.map(message => [String(message.id), message]))
      const groups = new Map()
      sorted.forEach(message => {
        const key = this.branchKey(message)
        if (!groups.has(key)) groups.set(key, [])
        groups.get(key).push(message)
      })
      const selected = message => {
        const key = this.branchKey(message)
        const group = groups.get(key) || []
        return group.find(branch => branch.id === this.branches[key]) || group[group.length - 1]
      }
      const visible = sorted.filter(message => {
        let ancestor = message
        const visited = new Set()
        // 提问编辑与回答重生成共用一棵树，未选中祖先的整条子链均隐藏。
        while (ancestor && !visited.has(String(ancestor.id))) {
          visited.add(String(ancestor.id))
          if (selected(ancestor) !== ancestor) return false
          ancestor = byId.get(String(ancestor.parent_id))
        }
        return true
      })
      // 分页可能缺少祖先，只展示当前分支的连续片段，不能把另一根分支的旧尾巴拼进来。
      let anchor = visible.find(message => message.id === this.branchAnchorId) || visible[visible.length - 1]
      if (!anchor) return []
      const path = []
      const visited = new Set()
      while (anchor && !visited.has(anchor.id)) {
        path.unshift(anchor)
        visited.add(anchor.id)
        anchor = byId.get(String(anchor.parent_id))
      }
      const children = new Map()
      visible.forEach(message => {
        const key = String(message.parent_id)
        if (!children.has(key)) children.set(key, [])
        children.get(key).push(message)
      })
      let next = children.get(String(path[path.length - 1].id))?.slice(-1)[0]
      while (next && !visited.has(next.id)) {
        path.push(next)
        visited.add(next.id)
        next = children.get(String(next.id))?.slice(-1)[0]
      }
      return path.map(message => {
        const branches = groups.get(this.branchKey(message)) || []
        return { message, branches, branchIndex: branches.findIndex(branch => branch.id === message.id) }
      })
    },
    latestBranchAssistant() {
      const rows = this.conversation
      for (let index = rows.length - 1; index >= 0; index--) {
        const { message } = rows[index]
        if (message.role === 'assistant' && message.status !== 'failed') return message
      }
      return null
    },
    currentBranchHeadId() {
      // 续聊与压缩必须使用同一条可见父链。临时消息和失败回复都不能作为服务端压缩起点。
      const rows = this.conversation
      for (let index = rows.length - 1; index >= 0; index--) {
        const { message } = rows[index]
        if (message.status !== 'failed' && this.isServerId(message.id)) return message.id
      }
      return null
    },
    lastAssistantKey() { return this.conversation.filter(row => row.message.role === 'assistant').slice(-1)[0]?.message._key },
    editingGeneral() {
      return this.actionType === 'editAgent' && this.actionTarget.scope_type === 'system' && this.actionTarget.code === 'general'
    },
    editToolOptions() {
      const levels = ordinaryToolLevels[this.actionTarget.security_level] || []
      return this.tools.filter(tool => levels.includes(tool.sensitivity_level)).map(tool => {
        const personal = tool.code === 'erp.personal.knowledge'
        return {
          code: tool.code, name: tool.name, selected: this.actionForm.tool_codes.includes(tool.code),
          source: personal ? '个人知识库' : toolSources[tool.source_type] || tool.source_type,
          automatic: this.editingGeneral && (personal || tool.code === 'erp.purchase.documents' || tool.source_type === 'dify_kb')
        }
      })
    },
    actionTitle() {
      return { deleteSession: '删除对话', editAgent: '编辑智能体', deleteAgent: '删除智能体' }[this.actionType] || '确认操作'
    }
  },
  watch: {
    unreadCompletedCount: 'updateDocumentTitle',
    activeRunCount: 'updateDocumentTitle'
  },
  created() {
    this.alive = true
    this.entryToken = localStorage.getItem('erp_token')
    this.storageUid = chatAccountUid()
    this.draftOrder = []
    this.loadChatPreferences()
    this.requests = { bootstrap: 0, runtime: 0, usage: 0, sessions: 0, detail: 0, compression: 0, manager: 0, audit: 0, targets: 0 }
    this.localSequence = 0
    this.markdownCache = new Map()
    this.sessionsRefreshQueued = false
    takeAttendanceEntry('/ai/chat')
    this.readEntryContext(this.$route.query)
    this.restoreSessionDraft()
    this.loadBootstrap()
    this.loadSessions()
  },
  beforeRouteUpdate(to, from, next) {
    if (to.query.agent === 'attendance_assistant' && to.query.agent !== from.query.agent) {
      if (this.creatingSession || this.loadingSession) {
        this.notify('请等待当前对话加载完成后再切换考勤助手。', true)
        return next(false)
      }
      // 清理旧业务对象时不要通过 clearContext 再次 replace 路由，避免中断本次跳转。
      this.pendingContext = null
      this.newConversation({ agentCode: to.query.agent })
      if (this.bootReady && !this.agents.some(agent => agent.code === to.query.agent)) this.findAttendanceAgent()
      return next()
    }
    // 清理关联参数不重建组件。相同智能体再次带着业务对象进入时仍须隔离前一个会话。
    if (to.query.agent === from.query.agent && to.query.context_id && to.query.context_type) {
      if (this.creatingSession || this.loadingSession) {
        this.notify('请等待对话加载完成后再切换关联对象。', true)
        return next(false)
      }
      this.pendingContext = null
      this.newConversation()
      this.readEntryContext(to.query)
      this.restoreSessionDraft()
    } else if (!to.query.context_id) this.pendingContext = null
    next()
  },
  mounted() {
    this.baseDocumentTitle = document.title
    this.chatVisible = true
    document.addEventListener('visibilitychange', this.onVisibilityChange)
    window.addEventListener('storage', this.onChatStorage)
    window.addEventListener('erp:session-cleared', this.resetPendingTurns)
    window.addEventListener('resize', this.onResize)
    document.addEventListener('click', this.onOutsideClick)
    document.addEventListener('keydown', this.onGlobalKeydown)
    window.addEventListener('scroll', this.onOverlayScroll, true)
    this.streamObserver = new ResizeObserver(this.onStreamScroll)
    this.streamObserver.observe(this.$refs.stream)
  },
  activated() {
    if (this.chatVisible) return
    this.chatVisible = true
    // 相同 URL 会复用工作台实例。仅从考勤助手明确跳转时新开对话，普通标签切换仍保留原会话。
    if (takeAttendanceEntry('/ai/chat') && this.$route.query.agent === 'attendance_assistant') {
      this.newConversation({ agentCode: 'attendance_assistant' })
      this.loadBootstrap()
    } else this.refreshModelUsage()
    this.loadChatPreferences()
    this.onVisibilityChange()
  },
  deactivated() {
    this.chatVisible = false
    this.closeContextPanel()
    this.restoreDocumentTitle()
  },
  beforeDestroy() {
    this.alive = false
    document.removeEventListener('visibilitychange', this.onVisibilityChange)
    window.removeEventListener('storage', this.onChatStorage)
    window.removeEventListener('erp:session-cleared', this.resetPendingTurns)
    this.resetPendingTurns()
    this.restoreDocumentTitle()
    this.clearAttachments()
    Object.values(this.activeRuns).forEach(run => run.controller?.abort())
    this.activeRuns = {}
    window.removeEventListener('resize', this.onResize)
    document.removeEventListener('click', this.onOutsideClick)
    document.removeEventListener('keydown', this.onGlobalKeydown)
    window.removeEventListener('scroll', this.onOverlayScroll, true)
    this.streamObserver?.disconnect()
    clearTimeout(this.toastTimer)
    clearTimeout(this.copyTimer)
    clearTimeout(this.blockCopyTimer)
  },
  methods: {
    stripAgentDraft,
    restoreDocumentTitle() {
      // ERP 会缓存页面，路由切换时外壳可能已经写入下一个页面的标题。
      if (this.reminderTitle && document.title === this.reminderTitle) document.title = this.baseDocumentTitle
      this.reminderTitle = ''
    },
    updateDocumentTitle() {
      if (!this.alive || !this.chatVisible) return
      if (!document.hidden || (!this.unreadCompletedCount && !this.activeRunCount)) return this.restoreDocumentTitle()
      this.reminderTitle = this.unreadCompletedCount
        ? `(${this.unreadCompletedCount} 条新回复) ${this.baseDocumentTitle}`
        : `回复中… · ${this.baseDocumentTitle}`
      document.title = this.reminderTitle
    },
    onVisibilityChange() {
      if (!this.chatVisible) return
      if (!document.hidden && this.activeSessionId && !this.loadingSession) this.$delete(this.unreadSessionStatus, this.activeSessionId)
      this.updateDocumentTitle()
    },
    canStorePreferences() {
      return !!this.storageUid && this.loginUnchanged() && this.storageUid === chatAccountUid()
    },
    loadChatPreferences() {
      if (!this.canStorePreferences()) return
      const previous = this.sessionDrafts[this.sessionKey] || ''
      const pins = readStoredJson(`erp_ai_pinned_u${this.storageUid}`)
      this.pinnedSessionIds = Array.isArray(pins) ? [...new Set(pins.filter(this.isServerId).map(String))].slice(0, 30) : []
      const entries = readStoredJson(`erp_ai_drafts_u${this.storageUid}`)
      // 数字会话 ID 在对象枚举时会重新排序，显式保存最近使用顺序。
      const drafts = {}
      const order = []
      if (Array.isArray(entries)) {
        for (const entry of entries) {
          if (!Array.isArray(entry)) continue
          const [key, value] = entry
          if ((key !== '__new__' && !this.isServerId(key)) || drafts[key] || typeof value !== 'string' || !value.trim()) continue
          drafts[key] = draftText(value)
          order.push(String(key))
          if (order.length === 20) break
        }
      }
      this.sessionDrafts = drafts
      this.draftOrder = order
      // 其他标签页可能已发送或更新同一草稿。输入框仍是上一份副本时才跟随，避免覆盖正在编辑的内容。
      if (this.chatVisible && !this.handoffDraft && !this.isL3Mode && !this.generating && !this.$refs.composer?.composing
        && this.input === previous && previous !== (drafts[this.sessionKey] || '')) {
        this.closeShortcuts()
        this.restoreSessionDraft()
      }
    },
    onChatStorage(event) {
      if (!this.loginUnchanged()) return this.resetPendingTurns()
      if (!this.chatVisible) return
      if (event.key === `erp_ai_drafts_u${this.storageUid}` || event.key === `erp_ai_pinned_u${this.storageUid}`) this.loadChatPreferences()
    },
    storePreferences(key, entries) {
      if (!this.canStorePreferences()) return
      try {
        if (entries.length) localStorage.setItem(key, JSON.stringify(entries))
        else localStorage.removeItem(key)
      } catch {
        // 配额不足时继续使用内存，不能在恢复页面时用旧的磁盘副本覆盖本轮输入。
        this.storageUid = ''
      }
    },
    togglePin(sessionId) {
      const key = String(sessionId)
      if (this.pinnedSessionIds.includes(key)) this.pinnedSessionIds = this.pinnedSessionIds.filter(id => id !== key)
      else {
        if (this.pinnedSessionIds.length >= 30) return this.notify('最多置顶 30 个对话，请先取消一个置顶。', true)
        this.pinnedSessionIds.push(key)
      }
      this.storePreferences(`erp_ai_pinned_u${this.storageUid}`, this.pinnedSessionIds)
    },
    setSessionDraft(key, text, previousKey = key) {
      const clipped = draftText(text)
      const value = clipped.trim() ? clipped : ''
      if (!value && !this.sessionDrafts[key]) return
      if (value && this.sessionDrafts[key] === value && this.draftOrder[0] === key) return
      if (previousKey !== key) this.$delete(this.sessionDrafts, previousKey)
      this.draftOrder = this.draftOrder.filter(id => id !== key && id !== previousKey)
      if (value) {
        this.$set(this.sessionDrafts, key, value)
        this.draftOrder.unshift(key)
        if (this.draftOrder.length > 20) this.$delete(this.sessionDrafts, this.draftOrder.pop())
      } else this.$delete(this.sessionDrafts, key)
      this.storePreferences(`erp_ai_drafts_u${this.storageUid}`, this.draftOrder.map(id => [id, this.sessionDrafts[id]]))
    },
    saveSessionDraft(fromInput = false) {
      if (this.isL3Mode || this.handoffDraft || this.generating) return
      if (fromInput || this.input.trim()) this.setSessionDraft(this.sessionKey, this.input)
    },
    confirmSessionDraft(sessionId, submittedDraft) {
      if (!submittedDraft) return
      if (!this.chatVisible) this.loadChatPreferences()
      const key = String(sessionId)
      if (this.sessionDrafts[key] === submittedDraft) this.setSessionDraft(key, '')
    },
    restoreSessionDraft() {
      const value = this.sessionDrafts[this.sessionKey] || ''
      const submitted = this.activeRun?.submittedDraft || this.pendingTurn?.submittedDraft
      this.input = this.isL3Mode || value === submitted ? '' : value
      this.resizeComposer()
    },
    readEntryContext(query) {
      const { agent, context_type: type, context_id: id, context_label: label } = query
      if (typeof agent === 'string' && agent && (!this.bootReady || this.agents.some(item => item.code === agent))) this.selectedAgentCode = agent
      if (!Object.keys(contextLabels).includes(type) || typeof id !== 'string' || !this.isServerId(id) || !Number.isSafeInteger(Number(id))) return
      // 路由标签只供首问前显示。创建会话时由后端按当前账号重新检查对象并返回权威标签。
      this.pendingContext = { context_ref_type: type, context_ref_id: Number(id), context_label: typeof label === 'string' ? label.trim().slice(0, 200) : '' }
    },
    clearContext() {
      if (!this.pendingContext) return
      this.pendingContext = null
      const { path, query, hash } = this.$route
      const rest = { ...query }
      delete rest.context_type
      delete rest.context_id
      delete rest.context_label
      this.$router.replace({ path, query: rest, hash }).catch(() => {})
    },
    supportsVision(code, name) {
      return (this.runtime.models || []).some(model => model.service_code === code && model.model_name === name && model.supports_vision)
    },
    isPrefill(card) {
      return ['sales_order_prefill', 'crm_followup_prefill', 'crm_lead_prefill', 'crm_lead_assign_prefill'].includes(card?.type)
    },
    proposalCard(card) {
      return card?.type === 'proposal_doc' ? card : null
    },
    attendanceCard(card) {
      const review = card?.attendance_card || card
      return review?.type === 'attendance_workbench_card' ? review : null
    },
    intentSuggestions(card) {
      if (this.isL3Mode || this.selectedAgentCode === 'agent_builder' || this.sessionAgentUnavailable) return null
      const suggestions = card?.intent_suggestions
      return Array.isArray(suggestions?.actions) && suggestions.actions.length ? suggestions : null
    },
    intentActionIcon(type) {
      return {
        create_lead: 'el-icon-plus', assign_lead: 'el-icon-user', create_followup: 'el-icon-edit-outline',
        create_order: 'el-icon-document-add', handoff_agent: 'el-icon-position'
      }[type]
    },
    intentActionTitle(action) {
      const target = action.execution_mode === 'handoff' ? `带入「${action.target_agent_name || action.label}」核对后发送` : '在当前对话中发送'
      return [action.reason, target].filter(Boolean).join(' · ')
    },
    pagedCard(card) {
      const page = card?.secondary_paged_tables || card
      return page?.type === 'paged_tables' && page.tables?.length ? page : null
    },
    loginUnchanged() {
      return this.alive && !!this.entryToken && this.entryToken === localStorage.getItem('erp_token')
    },
    isCurrentLogin() {
      // 另一标签页可能已切换账号，禁止用新账号给旧会话的卡片重新签上归属。
      if (this.loginUnchanged() && this.$can('ai.workspace.use')) return true
      this.notify('登录状态已变化，请刷新工作台后重试。', true)
      return false
    },
    async applyOrder(card) {
      if (!this.isCurrentLogin()) return
      if (card.type !== 'sales_order_prefill' || !card.valid || !card.can_apply || !this.permissions.sales_order_create || !this.$can('sales_order.create')) {
        return this.notify('当前无法带入销售订单，请核对建单权限。', true)
      }
      if (!writeOrderPrefill(card)) return this.notify('预填内容暂存失败，请检查登录状态或浏览器存储权限。', true)
      const query = { ai_prefill: '1' }
      if (card.opportunity?.id) query.opportunity_id = String(card.opportunity.id)
      try {
        await this.$router.push({ path: '/sales/orders/create', query })
      } catch {
        clearOrderPrefill()
        this.notify('未能打开销售订单，已清除本次预填内容。', true)
      }
    },
    canFollowType(type) {
      if (!this.permissions.crm_followup_use) return false
      if (type === 'opportunity') return this.$can('crm.opportunity.view') && this.$can('crm.opportunity.follow')
      if (type === 'customer') return this.$can(['sales.customer', 'sales.customer.view']) && this.$can('crm.lead.follow')
      return type === 'lead' && this.$can('crm.lead.view') && this.$can('crm.lead.follow')
    },
    canApplyFollowup(card) {
      return card.target_resolved ? this.canFollowType(card.subject?.subject_type) : !!this.targetTypes.length
    },
    applyFollowup(card) {
      if (!this.isCurrentLogin()) return
      if (card.type !== 'crm_followup_prefill' || !card.valid || !card.fields || !card.can_apply || !this.canApplyFollowup(card)) {
        return this.notify('当前无法带入跟进，请核对跟进权限。', true)
      }
      if (card.target_resolved) return this.$refs.aiFollowupDialog.open(card.subject, null, card.fields)
      this.targetCard = card
      this.targetOpen = true
      this.switchTargetType(this.targetTypes[0])
    },
    onFollowupSaved() {
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    applyLeadCreate(card) {
      if (!this.isCurrentLogin()) return
      if (this.isL3Mode || card?.type !== 'crm_lead_prefill' || !card.fields || card.valid !== true
        || card.ready_to_confirm !== true || card.can_apply !== true || !this.canApplyLeadCreate) {
        return this.notify('当前无法带入新增线索，请核对录入权限和校验结果。', true)
      }
      return this.$refs.aiLeadFormDialog.open(null, card.fields)
    },
    applyLeadAssign(card) {
      if (!this.isCurrentLogin()) return
      if (this.isL3Mode || card?.type !== 'crm_lead_assign_prefill' || !card.lead?.id || !card.assignee?.id
        || card.valid !== true || card.ready_to_confirm !== true || card.can_apply !== true || !this.canApplyLeadAssign) {
        return this.notify('当前无法带入分配线索，请核对分配权限、线索和目标销售。', true)
      }
      return this.$refs.aiLeadActionDialog.open('assign', card.lead.id, {
        to_user_legacy_id: card.assignee.id, to_user_name: card.assignee.name, reason: card.reason || ''
      })
    },
    onLeadSaved(lead) {
      // 关联老客户后，用户也可能选择继续跟进已有线索。
      const text = !lead ? '跟进已保存' : lead.status === 'draft' ? '线索草稿已保存'
        : lead.status === 'pending_review' ? '身份核实申请已提交' : '线索已保存'
      this.finishLeadDialog(text)
    },
    onLeadAssigned(result) {
      const assigned = result?.action === 'assign'
      const id = result?.id || this.$refs.aiLeadActionDialog?.lead?.id
      const text = assigned ? '线索已分配，等待目标销售接收。' : '线索状态已变化，请重新查询后再分配。'
      // 提交和冲突刷新都会使当前对话内同一条线索的旧分配建议失效。
      this.messages.forEach(message => {
        const card = message.structured_card_json
        if (id && card?.type === 'crm_lead_assign_prefill' && card.lead?.id === id) {
          message.structured_card_json = {
            ...card, stale: true, ready_to_confirm: false, can_apply: false, candidate_assignees: [],
            validation_errors: [assigned ? '此线索已分配，原分配建议已失效。' : text]
          }
        }
      })
      this.finishLeadDialog(text, !assigned)
    },
    finishLeadDialog(text, error = false) {
      if (!this.loginUnchanged() || !this.chatVisible) return
      this.notify(text, error)
      this.$nextTick(() => {
        if (this.loginUnchanged() && this.chatVisible && !document.hidden) this.$refs.composer?.focus({ preventScroll: true })
      })
    },
    closeTargetPicker() {
      this.requests.targets++
      this.targetCard = null
      this.targetRows = []
      this.targetLoading = false
    },
    switchTargetType(type) {
      if (!this.canFollowType(type)) return
      this.targetType = type
      this.resetTargets()
    },
    resetTargets() {
      this.targetKeyword = ''
      this.searchTargets()
    },
    searchTargets() {
      this.targetQuery = this.targetKeyword.trim()
      this.loadTargets(1)
    },
    async loadTargets(page) {
      if (!this.targetOpen || !this.canFollowType(this.targetType)) return
      // 切换对象或重新查询时立即移除旧行，避免迟到的商机结果被当成客户带入。
      const request = ++this.requests.targets
      this.targetLoading = true
      this.targetError = ''
      this.targetRows = []
      const params = { tab: 'all', keyword: this.targetQuery, page, per_page: 10 }
      try {
        const { data } = await (this.targetType === 'opportunity' ? listCrmOpportunities(params) : listSalesCustomers({ ...params, picker: 1 }))
        if (!this.alive || request !== this.requests.targets) return
        this.targetRows = data.data || []
        this.targetTotal = Number(data.total) || 0
        this.targetPage = Number(data.current_page) || page
        if (this.$refs.targetScroll) this.$refs.targetScroll.scrollTop = 0
      } catch (error) {
        if (!this.alive || request !== this.requests.targets) return
        this.targetError = this.errorText(error)
        this.targetTotal = 0
        this.targetPage = 1
      } finally {
        if (request === this.requests.targets) this.targetLoading = false
      }
    },
    canSelectTarget(row) {
      const customer = this.targetType === 'customer' ? row : row.customer
      return this.canFollowType(this.targetType) && row.abilities?.follow && !!customer
        && (this.targetType === 'customer' || !!row.customer_id) && !['disabled', 'blacklisted'].includes(customer.status)
    },
    selectTarget(row) {
      const card = this.targetCard
      if (!this.isCurrentLogin()) { this.targetOpen = false; return }
      if (!this.targetOpen || !card?.can_apply || !this.targetRows.includes(row) || !this.canSelectTarget(row)) return
      const subject = {
        subject_type: this.targetType, subject_id: row.id,
        customer_id: this.targetType === 'customer' ? row.id : row.customer_id,
        customer_name: row.customer_name, opportunity_name: row.name, contact_name: row.contact_name
      }
      this.targetOpen = false
      this.$nextTick(() => this.$refs.aiFollowupDialog?.open(subject, null, card.fields))
    },
    isServerId(id) { return /^\d+$/.test(String(id)) && Number(id) > 0 },
    branchKey(message) { return `${message.role}:${message.parent_id ?? 'root'}` },
    selectProvider() {
      this.selectedModelName = this.providerModels.includes(this.activeProvider?.default_model) ? this.activeProvider.default_model : this.providerModels[0] || ''
    },
    errorText(error) { return error.userMessage || '请求未完成，请稍后重试。' },
    notify(text, error = false) {
      if (!this.alive) return
      if (error) { this.notice = { text, error: true }; return }
      clearTimeout(this.toastTimer)
      this.toast = { text }
      this.toastTimer = setTimeout(() => { this.toast.text = '' }, 2600)
    },
    parseDate(value) { return new Date(typeof value === 'string' ? value.replace(/^(\d{4}-\d{2}-\d{2}) /, '$1T') : value) },
    formatTime(value) {
      if (!value) return ''
      const date = this.parseDate(value)
      return Number.isNaN(date.getTime()) ? String(value).replace('T', ' ').slice(0, 16) : date.toLocaleString('zh-CN', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false })
    },
    onResize() {
      this.closeMessageMenu()
      this.closeModelPanel()
      this.closeContextPanel()
      const narrow = window.innerWidth <= 1180
      if (narrow !== this.narrow) this.historyOpen = !narrow
      this.narrow = narrow
    },
    toggleHistory() {
      this.historyOpen = !this.historyOpen
      if (this.narrow) {
        this.closeShortcuts()
        this.$nextTick(() => {
          const target = this.historyOpen ? this.$refs.historyClose : this.$refs.historyToggle
          target?.focus({ preventScroll: true })
        })
      }
    },
    dismissHistory(event) {
      if (this.narrow && this.historyOpen && !event.target.closest('.history-toggle')) this.historyOpen = false
    },
    canViewServices() {
      return this.$can(['system.third_party_service.view', 'system.third_party_service.manage'])
    },
    configureModel() {
      if (!this.canViewServices()) return this.notify('当前账号缺少系统配置查看权限，请联系管理员。', true)
      this.closeModelPanel()
      this.$router.push({ path: '/system/third-party-services', query: { service: 'crm_ai' } })
    },
    agentIcon(code) {
      return {
        general: 'el-icon-magic-stick', crm_reply: 'el-icon-chat-dot-round', proposal_writer: 'el-icon-document-checked',
        daily_report: 'el-icon-data-analysis', attendance_assistant: 'el-icon-date', mfg_insight: 'el-icon-setting', cost_advisor: 'el-icon-lock',
        agent_builder: 'el-icon-circle-plus-outline', water_config: 'el-icon-water-cup' // 旧会话快照
      }[code] || 'el-icon-user'
    },
    modelDescription(model) {
      return { 'deepseek-chat': '对话与查数主力', 'deepseek-reasoner': '深度推理', 'deepseek-flash': '极速响应' }[model] || '已配置的可用型号'
    },
    formatContextTokens(value) {
      if (value < 1000) return String(Math.round(value))
      if (value < 1000000) return Math.round(value / 100) / 10 + 'K'
      return Math.round(value / 100000) / 10 + 'M'
    },
    toggleContextPanel() {
      if (this.contextOpen) this.closeContextPanel()
      else this.openContextPanel()
    },
    openContextPanel() {
      this.closeModelPanel()
      this.closeMessageMenu()
      this.closeShortcuts()
      const anchor = this.$refs.contextTrigger.getBoundingClientRect()
      const width = Math.min(312, window.innerWidth - 32)
      const above = anchor.top - 24
      const below = window.innerHeight - anchor.bottom - 24
      const opensAbove = above >= Math.min(340, below)
      this.contextPosition = {
        transformOrigin: opensAbove ? 'bottom right' : 'top right',
        left: `${Math.max(16, Math.min(anchor.right - width, window.innerWidth - width - 16))}px`,
        maxHeight: `${Math.max(0, opensAbove ? above : below)}px`,
        ...(opensAbove ? { bottom: `${window.innerHeight - anchor.top + 8}px` } : { top: `${anchor.bottom + 8}px` })
      }
      this.contextOpen = true
      this.$nextTick(() => this.$refs.contextPanel?.querySelector('button')?.focus({ preventScroll: true }))
    },
    closeContextPanel(restoreFocus = false) {
      const wasOpen = this.contextOpen
      this.contextOpen = false
      if (wasOpen && restoreFocus) this.$nextTick(() => this.$refs.contextTrigger?.focus({ preventScroll: true }))
    },
    onContextKeydown(event) {
      if (!this.contextOpen || !['Tab', 'ArrowUp', 'ArrowDown'].includes(event.key)) return
      const buttons = Array.from(this.$refs.contextPanel.querySelectorAll('button:enabled'))
      const backwards = event.key === 'ArrowUp' || (event.key === 'Tab' && event.shiftKey)
      const next = buttons.indexOf(event.target) + (backwards ? -1 : 1)
      event.preventDefault()
      buttons[(next + buttons.length) % buttons.length]?.focus()
    },
    toggleModelPanel() { if (this.modelOpen) this.closeModelPanel(); else this.openModelPanel() },
    openModelPanel() {
      if (this.generating || !this.providers.length) return
      this.closeContextPanel()
      this.closeMessageMenu()
      this.closeShortcuts()
      this.hoveredProviderCode = this.selectedServiceCode || this.providers[0].service_code
      const anchor = this.$refs.modelTrigger.getBoundingClientRect()
      const width = Math.min(600, window.innerWidth - 32)
      const below = window.innerHeight - anchor.bottom - 24
      const above = anchor.top - 24
      const opensBelow = below >= Math.min(380, above)
      this.modelPosition = {
        transformOrigin: opensBelow ? 'top left' : 'bottom left',
        width: `${width}px`, left: `${Math.max(16, Math.min(anchor.left, window.innerWidth - width - 16))}px`,
        maxHeight: `${Math.max(0, Math.min(500, opensBelow ? below : above))}px`,
        ...(opensBelow ? { top: `${anchor.bottom + 8}px` } : { bottom: `${window.innerHeight - anchor.top + 8}px` })
      }
      this.modelOpen = true
      this.$nextTick(() => this.$refs.modelPanel?.querySelector('.provider-list .selected')?.focus())
    },
    closeModelPanel(restoreFocus = false) {
      const wasOpen = this.modelOpen
      this.modelOpen = false
      if (wasOpen && restoreFocus) this.$nextTick(() => this.$refs.modelTrigger?.focus())
    },
    chooseModel(model) {
      if (this.generating || !this.hoveredProviderModels.includes(model)) return
      this.selectedServiceCode = this.hoveredProviderCode
      this.selectedModelName = model
      this.closeModelPanel(true)
    },
    // Vue 在离场动画完成前仍保留旧按钮，阻止快速按键触发已经关闭的选项。
    disableLeavingControls(el) { el.setAttribute('inert', '') },
    onModelKeydown(event) {
      if (!this.modelOpen || !this.$refs.modelPanel) return
      const list = event.target.closest('.provider-list, .model-list')
      if (['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key) && list) {
        event.preventDefault()
        const buttons = Array.from(list.querySelectorAll('button'))
        const index = buttons.indexOf(document.activeElement)
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length
        buttons[next]?.focus()
      } else if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault()
        this.$refs.modelPanel.querySelector(event.key === 'ArrowRight' ? '.model-list button' : '.provider-list .selected')?.focus()
      } else if (event.key === 'Tab') {
        const buttons = Array.from(this.$refs.modelPanel.querySelectorAll('button'))
        if (event.shiftKey && event.target === buttons[0] || !event.shiftKey && event.target === buttons[buttons.length - 1]) {
          event.preventDefault()
          buttons[event.shiftKey ? buttons.length - 1 : 0]?.focus()
        }
      }
    },
    onOutsideClick(event) {
      if (!event.target.closest('.handoff-picker')) this.closeMessageMenu()
      if (!event.target.closest('.input-box')) this.closeShortcuts()
      if (!event.target.closest('.model-picker, .model-panel')) this.closeModelPanel()
      if (!event.target.closest('.context-ring-trigger, .context-panel')) this.closeContextPanel()
    },
    onGlobalKeydown(event) {
      if (!this.chatVisible || event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape') {
        if (this.narrow && this.historyOpen && event.target.closest?.('.history-track')) this.toggleHistory()
        this.closeMessageMenu()
        this.closeModelPanel(true)
        this.closeContextPanel(true)
        this.closeShortcuts()
        this.archiveId = ''
        this.dragDepth = 0
      }
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        if (this.$refs.aiLeadFormDialog?.visible || this.$refs.aiLeadActionDialog?.visible) return
        if (this.creatingSession || this.loadingSession || this.previewImage || this.myTokensOpen || this.personalKbOpen || this.personalMemoryOpen || this.managerOpen || this.auditOpen || this.actionOpen || this.renameBusy) return
        this.newConversation()
        this.$nextTick(() => this.$refs.composer?.focus())
      }
    },
    openMyTokens() {
      if (!this.bootReady || !this.isCurrentLogin()) return
      this.closeModelPanel()
      this.closeMessageMenu()
      this.closeShortcuts()
      this.myTokensOpen = true
    },
    openPersonalKb(mode) {
      if (!this.bootReady || !this.isCurrentLogin()) return
      this.closeModelPanel()
      this.closeMessageMenu()
      this.closeShortcuts()
      this.personalKbMode = mode
      this.personalKbOpen = true
    },
    canRemember(message) {
      return this.bootReady && !this.isL3Mode && !this.generating && !this.loadingSession && this.currentSession
        && this.currentSession.agent_code !== 'cost_advisor' && message.agent_code !== 'cost_advisor'
        && message.status !== 'failed' && this.isServerId(message.id) && !!this.messageText(message)?.trim()
    },
    openPersonalMemory(message) {
      if (!this.bootReady || (message && !this.canRemember(message)) || !this.isCurrentLogin()) return
      this.closeModelPanel()
      this.closeMessageMenu()
      this.closeShortcuts()
      this.extractSource = message ? { session_id: this.currentSession.id, message_id: message.id } : null
      this.personalMemoryOpen = true
    },
    mergeAgent(agent) {
      const index = this.agents.findIndex(item => item.code === agent.code || (agent.id != null && item.id === agent.id))
      if (index < 0) this.agents.push(agent)
      else this.$set(this.agents, index, agent)
    },
    removeUnavailableAgent(code) {
      this.agents = this.agents.filter(agent => agent.code !== code)
      Object.values(this.activeRuns).forEach(run => {
        if (run.agentCode === code) run.sessionAgent = null
      })
      if (this.currentSession && this.selectedAgentCode === code) {
        this.sessionAgent = null
        this.sessionAgentStatus = 'unavailable'
      }
    },
    applySessionModel(serviceCode, modelName) {
      if (!this.providers.length) {
        this.pendingSessionModel = { serviceCode, modelName }
        return
      }
      if (!modelName) return
      const provider = this.providers.find(item => item.service_code === serviceCode && item.models.includes(modelName))
        || this.providers.find(item => item.models.includes(modelName))
      // 旧型号下线时保留当前有效选择，不把历史名称写进发送参数。
      if (!provider) return
      this.selectedServiceCode = provider.service_code
      this.selectedModelName = modelName
    },
    scrollSelectedAgentIntoView() {
      this.$nextTick(() => {
        this.$el.querySelector('.agent-tag-bar .agent-pill.selected')?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
      })
    },
    applyRuntime(runtime) {
      this.runtime = runtime
      if (this.currentSession && this.pendingSessionModel) {
        const { serviceCode, modelName } = this.pendingSessionModel
        this.applySessionModel(serviceCode, modelName)
        this.pendingSessionModel = null
      }
      if (!this.activeProvider) this.selectedServiceCode = this.providers.find(provider => provider.service_code === runtime.service_code)?.service_code || this.providers[0]?.service_code || ''
      if (!this.providerModels.includes(this.selectedModelName)) this.selectProvider()
      if (this.modelOpen && !this.hoveredProvider) this.closeModelPanel()
    },
    refreshModelUsage() {
      if (this.bootReady && this.loginUnchanged()) return this.loadBootstrap({ runtimeOnly: true })
    },
    async loadBootstrap({ runtimeOnly = false } = {}) {
      // 后台会话可能同时结算。附件探测可单独更新 runtime，不能因此丢掉最新用量或让旧响应回写权限。
      const request = runtimeOnly ? this.requests.bootstrap : ++this.requests.bootstrap
      const runtimeRequest = ++this.requests.runtime
      const usageRequest = ++this.requests.usage
      const previousQuota = this.personalKb
      const previousMemory = this.personalMemory
      if (!runtimeOnly) {
        this.bootLoading = true
        this.bootError = ''
      }
      try {
        const data = unwrap(await getAiBootstrap())
        if (!this.loginUnchanged() || request !== this.requests.bootstrap) return
        if (runtimeRequest === this.requests.runtime) this.applyRuntime(data.runtime)
        const latestUsage = usageRequest === this.requests.usage
        const costRevoked = latestUsage && this.permissions.cost_analyze && !data.permissions?.cost_analyze
        const wasCost = this.isL3Mode
        if (latestUsage) {
          this.modelQuota = data.model_quota || {}
          this.permissions = data.permissions || {}
        }
        if (!runtimeOnly) this.applyWorkspace(data, previousQuota, previousMemory, wasCost)
        // 静默刷新只在撤销成本权限时清理受影响的数据，不重载其他会话、智能体分页和滚动位置。
        else if (costRevoked) {
          this.agents = this.agents.filter(agent => agent.security_level !== 'L3')
          this.tools = this.tools.filter(tool => tool.sensitivity_level !== 'L3')
          if (wasCost) this.newConversation({ discardDraft: true, agentCode: this.defaultAgentCode() })
        }
        if (costRevoked) {
          // 静默刷新失败也不能保留已失权的机密标题，或通过运行中的本地快照重开它。
          this.sessions = this.sessions.filter(session => session.security_level !== 'L3')
          Object.keys(this.unreadSessionStatus).forEach(id => {
            if (this.unreadSessionStatus[id].level === 'L3') this.$delete(this.unreadSessionStatus, id)
          })
          if (this.departingResult?.level === 'L3') this.departingResult = null
          Object.values(this.activeRuns).forEach(run => {
            if (run.session.security_level !== 'L3') return
            run.controller.abort()
            this.$delete(this.activeRuns, run.sessionId)
          })
          Object.keys(this.pendingTurns).forEach(id => {
            if (this.pendingTurns[id].preview.security_level !== 'L3') return
            this.clearPendingTurn(id)
          })
          this.loadSessions({ silent: true })
          if (this.managerOpen) this.loadManagedAgents()
          if (this.auditOpen) this.loadAudit()
        }
      } catch (error) { if (!runtimeOnly && this.alive && request === this.requests.bootstrap) this.bootError = this.errorText(error) }
      finally { if (!runtimeOnly && this.alive && request === this.requests.bootstrap) this.bootLoading = false }
    },
    applyWorkspace(data, previousQuota, previousMemory, wasCost) {
      // 智能体发布也会刷新工作台，迟到的响应不能覆盖弹窗刚同步的配额。
      if (data.personal_kb && this.personalKb === previousQuota) this.personalKb = data.personal_kb
      if (this.personalMemory === previousMemory) this.personalMemory = data.personal_memory || emptyMemory()
      this.agents = data.agents.data || []
      this.tools = data.tools || []
      this.agentPage = Math.max(1, Math.ceil((data.agents.to || this.agents.length) / 10))
      this.agentLastPage = Math.max(1, Math.ceil((data.agents.total || this.agents.length) / 10))
      if (this.currentSession && this.selectedAgentCode !== 'agent_builder') {
        const selected = this.agents.find(agent => agent.code === this.selectedAgentCode)
        if (selected) {
          this.sessionAgent = selected
          this.sessionAgentStatus = 'active'
        } else if (data.agents.total > this.agents.length) {
          // 首批只有 50 项，不能因详情先到而丢掉后续页的智能体。合并不得推进分页游标。
          if (this.sessionAgent?.code === this.selectedAgentCode) this.mergeAgent(this.sessionAgent)
        } else {
          this.sessionAgent = null
          this.sessionAgentStatus = 'unavailable'
        }
      }
      this.bootReady = true
      // 刷新目录发现参谋已不可用时，不能把机密草稿留给自动选中的普通助手。
      if (wasCost && !this.authorizedCostAgent) {
        this.newConversation({ discardDraft: true, agentCode: this.defaultAgentCode() })
      } else if (!this.currentSession && !this.agents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') {
        if (this.selectedAgentCode === 'attendance_assistant' && this.agentPage < this.agentLastPage) {
          this.findAttendanceAgent()
          return
        }
        if (this.selectedAgentCode === 'attendance_assistant') this.notify('考勤与排班助手当前不可用，请核对考勤权限。', true)
        this.selectedAgentCode = this.defaultAgentCode()
      }
      if (this.currentSession || this.selectedAgentCode === 'attendance_assistant') this.scrollSelectedAgentIntoView()
    },
    async findAttendanceAgent() {
      const version = this.requests.bootstrap
      const current = () => this.loginUnchanged() && version === this.requests.bootstrap &&
        !this.currentSession && this.selectedAgentCode === 'attendance_assistant'
      try {
        const data = unwrap(await listAiAgents({ keyword: '考勤与排班助手', workspace_only: 1, per_page: 10 }))
        if (!current()) return
        const agent = data.data.find(item => item.code === 'attendance_assistant')
        if (agent) {
          this.mergeAgent(agent)
          this.scrollSelectedAgentIntoView()
          return
        }
        this.notify('考勤与排班助手当前不可用，请核对考勤权限。', true)
      } catch (error) {
        if (current()) this.notify(this.errorText(error), true)
      }
      if (current()) this.selectedAgentCode = this.defaultAgentCode()
    },
    async loadMoreAgents() {
      if (this.loadingMoreAgents) return
      const bootstrapVersion = this.requests.bootstrap
      this.loadingMoreAgents = true
      try {
        const data = unwrap(await listAiAgents({ page: this.agentPage + 1, per_page: 10, workspace_only: 1 }))
        if (!this.alive || bootstrapVersion !== this.requests.bootstrap) return
        data.data.forEach(agent => {
          this.mergeAgent(agent)
          if (this.currentSession && agent.code === this.selectedAgentCode) {
            this.sessionAgent = agent
            this.sessionAgentStatus = 'active'
          }
        })
        this.agentPage = data.current_page
        this.agentLastPage = data.last_page
        if (this.currentSession) this.scrollSelectedAgentIntoView()
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.loadingMoreAgents = false }
    },
    isSessionRunning(sessionId) {
      return !!this.activeRuns[sessionId] || this.compactingSessions.includes(sessionId)
    },
    recordTurnResult(sessionId, status, level, reason = '') {
      if (this.activeSessionId !== sessionId || document.hidden || !this.chatVisible) this.$set(this.unreadSessionStatus, sessionId, { status, level, reason })
      // 详情加载期间原会话已被遮住。切换成功后才计未读，若加载失败则仍留在原会话。
      else if (this.loadingSession) this.departingResult = { sessionId, status, level, reason }
    },
    sessionRunStatus(sessionId) {
      const run = this.activeRuns[sessionId]
      if (run) {
        if (run.phase === 'proposal_review') return { kind: 'running', label: '复核中', title: '正在复核并优化原理图…' }
        if (run.segment) return { kind: 'running', label: `续写中 (第 ${run.segment} 段)`, title: '正在接续上一段回复' }
        if (run.phase === 'thinking') return { kind: 'running', label: '思考中', title: '模型正在思考' }
        if (run.phase === 'streaming') return { kind: 'running', label: '回复中', title: '正在生成回复' }
        if (run.phase === 'tool') {
          if (run.toolName === 'ai.context.compress') return { kind: 'running', label: '压缩中', title: '正在压缩对话上下文' }
          return { kind: 'running', label: '查资料', title: '正在查询资料' }
        }
        return { kind: 'running', label: '连接中', title: '正在连接模型' }
      }
      if (this.compactingSessions.includes(sessionId)) return { kind: 'running', label: '压缩中', title: '正在压缩对话上下文' }
      if (this.pendingTurns[sessionId]) return { kind: 'pending', label: '待确认', title: '生成中断，点击进入确认保存状态' }
      const status = this.unreadSessionStatus[sessionId]?.status
      if (status === 'completed') return { kind: 'done', label: '已回复', title: '后台已回复完成，点击查看' }
      if (status === 'failed') return { kind: 'failed', label: '失败', title: this.unreadSessionStatus[sessionId].reason || '本轮生成未完成，点击查看' }
      if (this.sessionKey !== String(sessionId) && this.sessionDrafts[String(sessionId)]?.trim()) {
        return { kind: 'draft', label: '草稿', title: '有未发送的草稿' }
      }
      return null
    },
    upsertSessionPreview(session, previewTitle) {
      const run = this.activeRuns[session.id]
      const agentLevel = run.sessionAgent?.security_level || this.builderAgent.security_level
      const title = session.title === '新对话' ? Array.from((previewTitle || '').replace(/\s+/g, ' ').trim()).slice(0, 24).join('') : session.title
      run.preview = {
        ...session, title: title || session.title, last_message_at: new Date().toISOString(),
        agent_code: run.agentCode, agent_name_snapshot: run.agentName,
        security_level: session.security_level > agentLevel ? session.security_level : agentLevel
      }
      if (this.sessionPage !== 1 || this.sessionQuery) return
      this.sessions = [run.preview, ...this.sessions.filter(item => item.id !== session.id)].slice(0, 10)
      this.sessionError = ''
    },
    sessionPageRows(rows) {
      if (this.bootReady && !this.permissions.cost_analyze) rows = rows.filter(session => session.security_level !== 'L3')
      if (this.sessionPage !== 1 || this.sessionQuery) return rows
      // 服务端在回答落库时才更新标题和时间。A 结束时的刷新不能挤掉仍在输出或待确认的 B。
      const previews = [...Object.values(this.activeRuns), ...Object.values(this.pendingTurns)].map(run => run.preview)
        .sort((left, right) => right.last_message_at.localeCompare(left.last_message_at))
      const ids = new Set(previews.map(session => session.id))
      return [...previews, ...rows.filter(session => !ids.has(session.id))].slice(0, 10)
    },
    async loadSessions({ silent = false } = {}) {
      // 搜索、翻页拥有自己的加载态。合并此间发生的后台刷新，避免旧页响应抢占新页。
      if (silent && this.sessionsLoading) {
        this.sessionsRefreshQueued = true
        return
      }
      const request = ++this.requests.sessions
      if (!silent) {
        this.sessionsLoading = true
        this.sessionError = ''
      }
      try {
        const keyword = this.sessionQuery
        const previousTotal = this.sessionTotal
        let page = unwrap(await listAiSessions({ page: this.sessionPage, keyword }))
        if (!this.loginUnchanged() || request !== this.requests.sessions) return
        if (this.sessionPage > page.last_page) {
          page = unwrap(await listAiSessions({ page: Math.max(1, page.last_page), keyword }))
          if (!this.loginUnchanged() || request !== this.requests.sessions) return
          this.sessionPage = page.current_page
        }
        const scrollTop = this.$refs.historyList?.scrollTop
        this.sessions = this.sessionPageRows(page.data)
        // 旧请求发出后可能又创建了会话，不能用它的旧总数撤销本地增量。
        this.sessionTotal = this.sessionTotal > previousTotal ? Math.max(page.total, this.sessionTotal) : page.total
        this.sessionsLoaded = true
        this.sessionError = ''
        if (silent && scrollTop != null) this.$nextTick(() => {
          if (this.loginUnchanged() && request === this.requests.sessions && this.$refs.historyList) this.$refs.historyList.scrollTop = scrollTop
        })
      } catch (error) {
        if (!silent && this.loginUnchanged() && request === this.requests.sessions) this.sessionError = this.errorText(error)
      } finally {
        if (!silent && this.loginUnchanged() && request === this.requests.sessions) {
          this.sessionsLoading = false
          if (this.sessionsRefreshQueued) {
            this.sessionsRefreshQueued = false
            this.loadSessions({ silent: true })
          }
        }
      }
    },
    searchSessions() { this.sessionQuery = this.sessionKeyword.trim(); this.sessionPage = 1; this.loadSessions() },
    clearSessionSearch() { this.sessionKeyword = ''; this.searchSessions() },
    changeSessionPage(page) { this.sessionPage = page; this.loadSessions() },
    startRename(session) {
      if (this.loadingSession || this.renameBusy) return
      this.renamingId = session.id
      this.renameTitle = session.title
      this.$nextTick(() => { const input = this.$refs.renameInput?.[0]; input?.focus(); input?.select() })
    },
    cancelRename() { if (!this.renameBusy) { this.renamingId = null; this.renameTitle = '' } },
    ignoreComposingEnter(event) { if (event.isComposing || event.keyCode === 229) event.preventDefault() },
    async saveRename(session) {
      if (this.renameBusy || this.renamingId !== session.id) return
      const title = this.renameTitle.trim()
      if (!title) { this.notify('请输入对话名称。', true); return }
      if (title === session.title) { this.cancelRename(); return }
      this.renameBusy = true
      try {
        const updated = unwrap(await renameAiSession(session.id, title))
        if (!this.loginUnchanged()) return
        // 重命名响应不含按分支计算的压缩状态。
        const run = this.activeRuns[session.id]
        if (run) {
          run.session.title = updated.title
          run.preview.title = updated.title
        } else if (this.activeSessionId === session.id) this.currentSession.title = updated.title
        if (this.pendingTurns[session.id]) this.pendingTurns[session.id].preview.title = updated.title
        this.sessions = this.sessions.map(row => row.id === session.id ? { ...row, title: updated.title } : row)
        this.renamingId = null
        this.notify('对话已重命名')
        await this.loadSessions({ silent: true })
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.renameBusy = false }
    },
    normalizeMessage(message) {
      const row = { content: '', error_message: '', model_name: '', structured_card_json: null, branch_index: 1, status: 'completed', streaming: false,
        _reasoningStartedAt: 0, _reasoningMs: 0, _truncated: false, ...message, reasoning_content: message.reasoning_content || '',
        _key: message._key || String(message.id), attachments_json: message.attachments_json || [], tool_trace_json: message.tool_trace_json || [] }
      this.prepareDraft(row)
      return row
    },
    prepareDraft(message) {
      const card = message.structured_card_json
      if (card?.type !== 'agent_draft' || !card.valid || !card.draft || this.drafts[message._key]) return
      const draft = card.draft
      this.$set(this.drafts, message._key, { ...draft, scope_type: this.permissions.studio_manage ? draft.scope_type || 'personal' : 'personal',
        tool_codes: draft.tool_codes || [], missing_capabilities: draft.missing_capabilities || [] })
    },
    initializeBranches(keepSelections = false, anchor = null) {
      const byId = new Map(this.messages.map(message => [message.id, message]))
      // 重新生成可能从旧分支发起。断流恢复要沿该回复回选祖先，不能默认沿最新的另一条链。
      let last = anchor || this.messages.slice().sort((left, right) => Number(right.id) - Number(left.id))[0]
      if (!keepSelections) this.branchAnchorId = last?.id || null
      const visited = new Set()
      while (last && !visited.has(last.id)) {
        visited.add(last.id)
        const key = this.branchKey(last)
        if (!keepSelections || this.branches[key] === undefined) this.$set(this.branches, key, last.id)
        last = byId.get(last.parent_id)
      }
    },
    syncRunPosition(run) {
      if (this.activeSessionId !== run.sessionId) return
      this.branchAnchorId = run.branchAnchorId
      this.messagePage = run.messagePage
      this.messageLastPage = run.messageLastPage
      this.messageTotal = run.messageTotal
    },
    resetSessionView() {
      this.closeContextPanel()
      this.handoffDraft = false
      this.clearAttachments()
      this.closeShortcuts()
      this.closeMessageMenu()
      this.previewImage = null
      this.closeModelPanel()
      this.editingKey = ''
      this.editContent = ''
      this.cancelRename()
      this.showScrollBottom = false
      this.stickToBottom = true
      this.dragDepth = 0
      this.notice.text = ''
      this.markdownCache.clear()
      if (this.narrow) this.historyOpen = false
      this.restoreSessionDraft()
    },
    async openSession(session) {
      if (this.creatingSession || this.loadingSession || this.renameBusy || this.activeSessionId === session.id || !this.isCurrentLogin()) return
      this.saveSessionDraft()
      const request = ++this.requests.detail
      this.loadingEarlier = false
      const run = this.activeRuns[session.id]
      if (run) {
        // Vue 2 必须复用同一组响应式引用；重新请求详情只会得到尚未写入本轮回复的旧分支。
        this.clearContext()
        this.currentSession = run.session
        this.messages = run.messages
        this.branches = run.branches
        this.syncRunPosition(run)
        this.selectedAgentCode = run.agentCode
        this.sessionAgent = run.sessionAgent
        this.sessionAgentStatus = run.sessionAgent || run.agentCode === 'agent_builder' ? 'active' : 'unavailable'
        if (this.sessionAgent) this.mergeAgent(this.sessionAgent)
        this.pendingSessionModel = null
        this.applySessionModel(run.serviceCode, run.modelName)
        this.messages.forEach(this.prepareDraft)
        this.$delete(this.unreadSessionStatus, session.id)
        this.resetSessionView()
        this.scrollSelectedAgentIntoView()
        this.scrollToBottom(true)
        return
      }
      this.loadingSession = true
      this.departingResult = null
      const pending = this.pendingTurns[session.id]
      try {
        let data = unwrap(await getAiSession(session.id, { per_page: 10 }))
        if (!this.loginUnchanged() || request !== this.requests.detail) return
        // 进入会话途中，后台确认可能已经读到更新的落库结果。旧详情不能覆盖刚确认的回复。
        if (pending && !this.pendingTurns[session.id] && !this.pendingAnswer(pending, data.messages.data)) {
          data = unwrap(await getAiSession(session.id, { per_page: 10 }))
          if (!this.loginUnchanged() || request !== this.requests.detail) return
        }
        if (data.session.security_level === 'L3' && this.bootReady && !this.permissions.cost_analyze) return
        this.clearContext()
        this.messages = data.messages.data.map(this.normalizeMessage)
        this.branches = {}
        if (this.pendingTurns[session.id]) this.restorePendingTurn(session.id)
        else this.initializeBranches()
        this.applySessionDetail(data, { restoreSelections: true })
        if (this.departingResult) this.recordTurnResult(this.departingResult.sessionId, this.departingResult.status, this.departingResult.level, this.departingResult.reason)
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        this.resetSessionView()
        // 开流前的拒绝不会形成服务端消息，切回后台会话时单独显示原始原因。
        const reason = this.unreadSessionStatus[session.id]?.reason
        if (reason) this.notify(reason, true)
        this.scrollToBottom(true)
      } catch (error) { if (this.loginUnchanged() && request === this.requests.detail) this.notify(this.errorText(error), true) }
      finally {
        if (this.loginUnchanged() && request === this.requests.detail) {
          this.loadingSession = false
          this.departingResult = null
          this.onVisibilityChange()
        }
      }
    },
    async loadEarlier() {
      if (this.loadingEarlier || this.loadingSession || this.generating || this.syncingTurn || !this.currentSession) return
      const request = this.requests.detail
      const sessionId = this.currentSession.id
      const pending = this.pendingTurn
      const viewport = this.$refs.stream
      const oldHeight = viewport.scrollHeight
      const oldTop = viewport.scrollTop
      this.loadingEarlier = true
      try {
        const data = unwrap(await getAiSession(sessionId, { page: this.messagePage + 1, per_page: 10 }))
        if (!this.loginUnchanged() || request !== this.requests.detail || this.activeSessionId !== sessionId || pending !== this.pendingTurn) return
        const previousHead = this.currentBranchHeadId
        const ids = new Set(this.messages.map(message => message.id))
        this.messages = [...data.messages.data.filter(message => !ids.has(message.id)).map(this.normalizeMessage), ...this.messages]
        this.initializeBranches(true)
        if (this.currentBranchHeadId !== previousHead) this.refreshCompression(true)
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        await this.$nextTick()
        if (this.loginUnchanged() && request === this.requests.detail) viewport.scrollTop = oldTop + viewport.scrollHeight - oldHeight
      } catch (error) { if (this.loginUnchanged() && request === this.requests.detail) this.notify(this.errorText(error), true) }
      finally { if (request === this.requests.detail) this.loadingEarlier = false }
    },
    defaultAgentCode() {
      return this.tagAgents.find(agent => agent.security_level !== 'L3')?.code || 'agent_builder'
    },
    newConversation({ agentCode, discardDraft = false } = {}) {
      if (this.creatingSession || this.loadingSession) return
      if (!discardDraft) this.saveSessionDraft()
      this.requests.detail++
      this.currentSession = null
      this.sessionAgent = null
      this.sessionAgentStatus = 'active'
      this.pendingSessionModel = null
      this.clearContext()
      this.messages = []
      this.branches = {}
      this.branchAnchorId = null
      this.messagePage = 1
      this.messageLastPage = 1
      this.messageTotal = 0
      this.loadingEarlier = false
      if (agentCode) this.selectedAgentCode = agentCode
      else if (!this.tagAgents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') this.selectedAgentCode = this.defaultAgentCode()
      this.resetSessionView()
    },
    chooseAgent(agent) {
      if (this.creatingSession || this.loadingSession || (agent.code === this.selectedAgentCode && !this.sessionAgentUnavailable)) return
      const hasConversation = !!this.currentSession || this.messages.length > 0
      const toCost = agent.security_level === 'L3' || agent.code === 'cost_advisor'
      const levelChanged = toCost !== this.isL3Mode
      if (levelChanged && this.uploading) return this.notify('请等待附件解析完成后再切换智能体。', true)
      // 接力会先生成一段可编辑草稿。再次用 Tag 或 @ 切换时，不能把这段结论间接送进成本对话。
      if (!hasConversation && toCost && this.handoffDraft && this.input.trim()) {
        return this.notify('接力结论不能带入成本分析，请清空输入框或开启新对话。', true)
      }
      if (!hasConversation && this.isL3Mode && (this.input.trim() || this.attachments.length)) {
        return this.notify('为保护成本资料，请先清空草稿并移除附件，或开启新对话后再切换。', true)
      }
      // 先确定目标密级，再恢复新对话草稿，避免把普通输入带入成本参谋。
      if (hasConversation) this.newConversation({ agentCode: agent.code })
      else {
        this.saveSessionDraft()
        this.selectedAgentCode = agent.code
        if (levelChanged) this.restoreSessionDraft()
      }
      const archives = toCost ? this.attachments.filter(file => file.metadata.kind === 'archive') : []
      archives.forEach(this.removeAttachment)
      if (levelChanged) this.notice.text = ''
      this.closeShortcuts()
      if (archives.length) this.notify('已移除暂存的压缩包。成本分析对话请直接上传文档或图片。')
      else this.notify(hasConversation ? `已为「${agent.name}」开启新对话，原对话保留在历史中` : `已切换至「${agent.name}」`)
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    handoffAgents(message) {
      if (this.isL3Mode || message.agent_code === 'cost_advisor') return []
      return this.tagAgents.filter(agent => agent.security_level !== 'L3' && agent.code !== this.selectedAgentCode && agent.code !== message.agent_code)
    },
    async runIntentAction(message, action) {
      const ready = () => !this.generating && !this.loadingSession && !this.pendingTurn && !this.syncingTurn
        && !message.streaming && message.agent_code === this.selectedAgentCode && this.isCurrentLogin()
        && this.conversation.some(row => row.message === message)
        && this.intentSuggestions(message.structured_card_json)?.actions.includes(action)
      if (!ready() || !action.prompt) return
      // 发送会移交附件，接力会重置输入区。不能将员工另备的资料随建议发出或丢弃。
      if (this.uploading || this.attachments.length || this.editingKey) return this.notify('请先处理待发附件或完成消息编辑，再使用建议。')
      if (action.execution_mode === 'handoff' && action.target_agent_code) {
        const code = action.target_agent_code
        let target = this.handoffAgents(message).find(agent => agent.code === code)
        if (!target && action.target_agent_name) {
          // 新发布或尚未翻到的自建智能体按名称查找，只接受同一编码，不推进工作台分页。
          try {
            const data = unwrap(await listAiAgents({ keyword: action.target_agent_name, workspace_only: 1, per_page: 10 }))
            if (!ready() || this.uploading || this.attachments.length || this.editingKey) return
            const agent = data.data.find(item => item.code === code)
            if (agent) this.mergeAgent(agent)
            target = this.handoffAgents(message).find(item => item.code === code)
          } catch (error) {
            if (ready()) this.notify(this.errorText(error), true)
            return
          }
        }
        if (!target || code === 'cost_advisor' || code === 'agent_builder'
          || (action.type !== 'handoff_agent' && (code !== 'general' || target.security_level !== 'L2'))) {
          return this.notify('接力智能体已不可用，请刷新对话后重试。', true)
        }
        this.newConversation({ agentCode: code })
        this.handoffDraft = true
        this.input = action.prompt
        this.notify(`已按识别意图带入至「${action.target_agent_name || action.label}」，核对后即可发送`)
        this.resizeComposer()
        this.$nextTick(() => this.$refs.composer?.focus())
      } else if (action.execution_mode === 'send' && this.activeAgent.security_level === 'L2') {
        if (!this.canStartTurn) return this.notify('当前暂时无法发送，请检查模型或等待当前操作完成。', true)
        const draft = this.input
        this.input = action.prompt
        this.sendMessage()
        if (draft.trim() && draft !== action.prompt) {
          this.input = draft
          this.resizeComposer()
        }
      }
    },
    closeMessageMenu() {
      this.handoffKey = ''
      this.exportKey = ''
    },
    onOverlayScroll(event) {
      if (!event.target.closest?.('.handoff-options')) this.closeMessageMenu()
      if (!event.target.closest?.('.model-panel')) this.closeModelPanel()
      if (!event.target.closest?.('.context-panel')) this.closeContextPanel()
    },
    toggleMessageMenu(message, event, type) {
      const exporting = type === 'export'
      const wasOpen = (exporting ? this.exportKey : this.handoffKey) === message._key
      this.closeMessageMenu()
      if (wasOpen) return
      this.closeContextPanel()
      this.closeModelPanel()
      this.closeShortcuts()
      const anchor = event.currentTarget.getBoundingClientRect()
      const width = Math.min(240, window.innerWidth - 32)
      const below = window.innerHeight - anchor.bottom - 16
      const above = anchor.top - 16
      const opensBelow = below >= Math.min(240, above)
      this.handoffPosition = {
        transformOrigin: opensBelow ? 'top left' : 'bottom left',
        width: `${width}px`, left: `${Math.max(16, Math.min(anchor.left, window.innerWidth - width - 16))}px`,
        maxHeight: `${Math.max(0, Math.min(240, opensBelow ? below : above))}px`,
        ...(opensBelow ? { top: `${anchor.bottom + 6}px` } : { bottom: `${window.innerHeight - anchor.top + 6}px` })
      }
      if (exporting) this.exportKey = message._key
      else this.handoffKey = message._key
    },
    handoffConclusion(message, agent) {
      if (this.generating || this.loadingSession || this.pendingTurn || this.syncingTurn || !this.handoffAgents(message).some(item => item.code === agent.code)) return
      const text = this.messageText(message).replace(/^\s*(?:#{1,6}\s+|>\s*|[-*+]\s+)/gm, '')
        .replace(/\*\*|__/g, '').replace(/^[ \t]+|[ \t]+$/gm, '').replace(/\n{3,}/g, '\n\n').trim()
      if (!text) return
      const characters = Array.from(text)
      const summary = characters.length > 2500 ? characters.slice(0, 2499).join('') + '…' : text
      this.newConversation({ agentCode: agent.code })
      this.handoffDraft = true
      this.input = `参考以下前序结论，请继续处理：\n${summary.split('\n').map(line => `> ${line}`).join('\n')}`
      this.notify(`已带入结论至「${agent.name}」，核对后即可发送`)
      this.resizeComposer()
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    closeShortcuts() {
      this.mention = null
      this.atOpen = false
      this.slashOpen = false
    },
    updateMention(event) {
      if (this.generating || this.loadingSession || event?.isComposing) return
      this.closeContextPanel()
      const cursor = this.$refs.composer?.selectionStart ?? this.input.length
      const before = this.input.slice(0, cursor)
      const slash = before.match(/(?:^|\s)\/([^/\s]*)$/)
      const match = slash || before.match(/(?:^|\s)@([^@\s]*)$/)
      this.mention = match ? { start: cursor - match[1].length - 1, end: cursor, query: match[1] } : null
      this.slashOpen = !!slash
      this.atOpen = !!match && !slash
      this.atIndex = 0
    },
    onInput(event) {
      if (event?.target.composing) return
      this.saveSessionDraft(true)
      if (this.handoffDraft && !this.input.trim()) {
        // 清空时更换输入控件，避免撤销操作把接力正文带回可落盘的普通草稿。
        this.handoffDraft = false
        this.$nextTick(() => this.$refs.composer?.focus())
      }
      this.updateMention()
      this.resizeComposer()
    },
    toggleAt() {
      this.closeContextPanel()
      this.slashOpen = false
      this.mention = null
      this.atIndex = 0
      this.atOpen = !this.atOpen
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    pickSlashCommand(command) {
      if (!this.slashOpen || !this.mention || this.generating || this.loadingSession || !this.slashCommands.includes(command)) return
      const { start, end } = this.mention
      const prefix = this.input.slice(0, start) + command.prompt + '。'
      const value = prefix + this.input.slice(end)
      if (value.length > this.$refs.composer.maxLength) return this.notify('内容过长，请精简后再插入指令。', true)
      this.input = value
      this.closeShortcuts()
      this.saveSessionDraft()
      this.resizeComposer()
      this.$nextTick(() => {
        this.$refs.composer?.focus()
        this.$refs.composer?.setSelectionRange(prefix.length, prefix.length)
      })
    },
    pickAtAgent(agent) {
      if (this.creatingSession || this.loadingSession) return
      if (this.mention) {
        this.input = this.input.slice(0, this.mention.start) + this.input.slice(this.mention.end)
        this.saveSessionDraft(true)
        if (!this.input.trim()) this.handoffDraft = false
      }
      this.closeShortcuts()
      this.chooseAgent(agent)
      this.resizeComposer()
    },
    onComposerKeydown(event) {
      if (event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape') { this.closeShortcuts(); return }
      const options = this.slashOpen ? this.slashCommands : this.atOpen ? this.atAgents : []
      if (options.length && ['ArrowUp', 'ArrowDown'].includes(event.key)) {
        event.preventDefault()
        this.atIndex = (this.atIndex + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length
        this.$nextTick(() => this.$el.querySelector('.at-option.highlighted')?.scrollIntoView({ block: 'nearest' }))
        return
      }
      if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault()
        if (this.slashOpen) { if (options[this.atIndex]) this.pickSlashCommand(options[this.atIndex]); return }
        if (this.atOpen) { if (this.atAgents[this.atIndex]) this.pickAtAgent(this.atAgents[this.atIndex]); return }
        this.sendMessage()
      }
    },
    resizeComposer() {
      this.$nextTick(() => {
        const input = this.$refs.composer
        if (!input) return
        input.rows = 2
        input.rows = Math.max(2, Math.min(5, Math.ceil(input.scrollHeight / 22)))
      })
    },
    onStreamScroll() {
      const stream = this.$refs.stream
      if (!stream) return
      const distance = stream.scrollHeight - stream.scrollTop - stream.clientHeight
      this.stickToBottom = distance <= 120
      this.showScrollBottom = distance > 120
    },
    scrollToBottom(force = false, smooth = false) {
      const sessionId = this.activeSessionId
      if (force) this.stickToBottom = true
      this.$nextTick(() => {
        const stream = this.$refs.stream
        if (!this.loginUnchanged() || sessionId !== this.activeSessionId || !stream) return
        if (this.stickToBottom) {
          stream.scrollTo({ top: stream.scrollHeight, behavior: smooth && !window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'smooth' : 'auto' })
          if (!smooth) this.showScrollBottom = false
        } else this.onStreamScroll()
      })
    },
    onDragEnter(event) {
      if (Array.from(event.dataTransfer?.types || []).includes('Files')) this.dragDepth++
    },
    onDragOver(event) {
      if (event.dataTransfer) event.dataTransfer.dropEffect = this.generating || this.uploading || !this.bootReady || this.attachments.length >= 3 ? 'none' : 'copy'
    },
    onDragLeave() { this.dragDepth = Math.max(0, this.dragDepth - 1) },
    onDrop(event) {
      this.dragDepth = 0
      this.uploadFiles(Array.from(event.dataTransfer?.files || []))
    },
    onFileChange(event) {
      const files = Array.from(event.target.files)
      event.target.value = ''
      this.uploadFiles(files)
    },
    onPaste(event) {
      const items = Array.from(event.clipboardData?.items || [])
      const files = items.filter(item => item.kind === 'file').map(item => item.getAsFile()).filter(Boolean)
      if (!files.length) return
      event.preventDefault()
      // 浏览器可能给截图提供空文件名，或将复制的 JPEG 重新编码为 PNG。后端会核实后缀和实际格式。
      this.uploadFiles(files.map((file, index) => {
        const ext = imageTypes[file.type]
        if (!ext || file.name.toLowerCase().endsWith(ext) || (ext === '.jpg' && /\.jpeg$/i.test(file.name))) return file
        return new File([file], (file.name.replace(/\.[^.]*$/, '') || '粘贴图片-' + (index + 1)) + ext, { type: file.type })
      }))
    },
    pdfLabel(file) {
      if (file.type !== 'pdf') return ''
      const pages = file.page_count ? ` · ${file.page_count} 页` : ''
      return (file.kind === 'scanned_pdf' ? ' · 扫描件' : '') + pages
    },
    toggleArchive(file) {
      this.archivePage = 1
      this.archiveId = this.archiveId === file.extraction_id ? '' : file.extraction_id
    },
    archiveDescription(item) {
      const parts = [item.kind === 'scanned_pdf' ? '扫描件 PDF' : item.ext.toUpperCase()]
      if (item.page_count) parts.push(`${item.page_count} 页`)
      if (item.char_count) parts.push(`${item.char_count.toLocaleString()} 字`)
      if (item.truncated) parts.push('已截取')
      return parts.join(' · ')
    },
    async uploadFiles(files) {
      if (!files.length) return
      // 先检查整批，避免前一个文件已开始上传才发现同批有超限压缩包。
      if (this.isL3Mode && files.some(isArchive)) return this.notify(costArchiveNotice, true)
      const oversized = files.find(file => isArchive(file) && file.size > 30 * MB)
      if (oversized) {
        const size = (Math.ceil(oversized.size * 100 / MB) / 100).toFixed(2)
        return this.notify(`压缩包「${oversized.name}」体积为 ${size} MB，超出在线分析上限（30 MB）。大文件包请先在本地电脑解压整理后分批上传，或使用本机 WorkBuddy / 知识库工具批量处理。`, true)
      }
      if (files.some(file => /\.pdf$/i.test(file.name) && file.size > 15 * MB)) {
        return this.notify('PDF 文件不超过 15 MB，超大 PDF 请在本地拆分后上传。', true)
      }
      if (this.generating || this.uploading || !this.bootReady || this.loadingSession || this.pendingTurn) {
        return this.notify('请等待当前操作完成后再上传附件。', true)
      }
      if (!this.isCurrentLogin()) return
      const detailVersion = this.requests.detail
      for (const file of files) {
        if (!this.alive || detailVersion !== this.requests.detail) break
        if (this.attachments.length >= 3) { this.notify('每轮最多上传 3 份附件，请移除后继续。', true); break }
        if (!this.documentExtensions.some(ext => file.name.toLowerCase().endsWith(ext))) { this.notify(this.documentHint, true); continue }
        if (!file.size || (!/\.(pdf|zip|rar)$/i.test(file.name) && file.size > 5 * MB)) {
          this.notify(!file.size ? '请选择非空文件。' : '请选择不超过 5MB 的有效文件。', true)
          continue
        }
        const isImage = imageExtensions.some(ext => file.name.toLowerCase().endsWith(ext))
        if (isImage && !this.runtime.vision_configured && !this.runtime.vision_unprobed) {
          if (this.runtime.configured) this.notice = { text: visionNotice, error: false, vision: true }
          else this.notify(this.runtime.no_authorized_model ? this.noModelNotice : '请先在「系统配置 → 第三方服务」中配置并启用可用的 AI 模型。', true)
          continue
        }
        await this.uploadAttachment(file, isImage)
      }
    },
    notifyAttachmentError(error, hasImage) {
      const text = this.errorText(error)
      if ((hasImage || text === visionNotice) && (error.response?.status || error.status) === 422) {
        this.notice = { text, error: true, image: true, vision: text === visionNotice }
        this.loadBootstrap({ runtimeOnly: true })
      } else this.notify(text, true)
    },
    async uploadAttachment(file, isImage) {
      const detailVersion = this.requests.detail
      this.uploading = true
      try {
        const result = unwrap(await extractAiAttachment(file, isImage || /\.pdf$/i.test(file.name) ? {
          service_code: this.selectedServiceCode, model_name: this.selectedModelName
        } : {}))
        if (!this.alive || detailVersion !== this.requests.detail) return
        if (!result.supported) { this.notify(result.message, true); return }
        if (result.runtime) {
          // 已在本次上传探测过，不能让更早发出的 bootstrap 覆盖新徽标。
          this.requests.runtime++
          this.applyRuntime(result.runtime)
          if (this.notice.image || this.notice.vision) this.notice.text = ''
        }
        const previewUrl = result.metadata.kind === 'image' ? URL.createObjectURL(file) : ''
        // 本地缩略图只供本轮输入框使用，消息气泡使用落库后签发的原件链接。
        this.attachments.push({ extraction_id: result.extraction_id, metadata: result.metadata, files: result.files || [],
          previewUrl, expires_at: Date.now() + result.expires_in * 1000 })
        this.notify(`${result.metadata.name} 已解析${result.truncated ? '，内容较长已截取' : ''}。${result.message || ''}`)
      } catch (error) { if (this.alive && detailVersion === this.requests.detail) this.notifyAttachmentError(error, isImage) }
      finally { this.uploading = false }
    },
    hasPreview(file) {
      return !file.oss_deleted && /^https?:\/\//i.test(file.preview_url || '')
    },
    removeAttachment(file) {
      if (this.generating || this.pendingTurn) return
      if (this.archiveId === file.extraction_id) this.archiveId = ''
      if (file.previewUrl) URL.revokeObjectURL(file.previewUrl)
      this.attachments = this.attachments.filter(item => item !== file)
      // 发送成功也会清空输入框，此时压缩包仍供模型逐项读取，只有主动移除才删除解析缓存。
      deleteAiAttachment(file.extraction_id).catch(() => { /* 断网时由服务端过期回收。 */ })
    },
    releaseAttachmentPreviews(files) {
      files.forEach(file => { if (file.previewUrl) URL.revokeObjectURL(file.previewUrl) })
    },
    clearAttachments() {
      this.archiveId = ''
      this.releaseAttachmentPreviews(this.attachments)
      this.attachments = []
    },
    quickSend(prompt) {
      if (this.canStartTurn && !this.editingKey) this.runTurn({ content: prompt, parent_id: this.currentBranchHeadId }, { quick: true })
    },
    sendMessage() {
      if (!this.canStartTurn || this.editingKey || !this.input.trim() && !this.attachments.length) return
      this.runTurn({ content: this.input.trim(), parent_id: this.currentBranchHeadId })
    },
    applySessionDetail(data, { restoreSelections = false } = {}) {
      const { session, messages } = data
      this.currentSession = session
      const latestAssistant = this.latestBranchAssistant
      const code = session.agent_code || latestAssistant?.agent_code
      this.selectedAgentCode = code || this.defaultAgentCode()
      this.sessionAgent = data.session_agent || null
      this.sessionAgentStatus = data.session_agent_status || 'active'
      if (this.sessionAgent) this.mergeAgent(this.sessionAgent)
      else if (code && this.sessionAgentUnavailable) this.removeUnavailableAgent(code)
      // 断流后确认保存也会刷新详情，此时保留用户刚手动切换的模型。
      if (restoreSelections) this.applySessionModel(session.last_service_code, session.last_model_name || latestAssistant?.model_name)
      this.scrollSelectedAgentIntoView()
      // 未传 parent_id 时详情按最新有效消息取状态，断流恢复或失败分叉可能显示另一条父链。
      const defaultHead = messages.data.find(message => message.status !== 'failed')?.id
      if (defaultHead !== this.currentBranchHeadId) this.refreshCompression(true)
    },
    async refreshCompression(clear = false) {
      // 只同步状态，不用返回的第一页覆盖已加载的历史、分支选择或滚动位置。
      const request = ++this.requests.compression
      const session = this.currentSession
      const head = this.currentBranchHeadId
      if (!session) return
      if (clear) this.$set(session, 'context_compression', null)
      if (!head) return
      try {
        const data = unwrap(await getAiSession(session.id, { page: 1, per_page: 10, parent_id: head }))
        if (!this.loginUnchanged() || this.currentSession !== session || request !== this.requests.compression) return
        if (this.currentBranchHeadId !== head) return
        this.$set(session, 'context_compression', data.session.context_compression)
        if (clear) this.$nextTick(this.onStreamScroll)
        else this.scrollToBottom()
      } catch {
        // 辅助标识读取失败不打断对话，下次切换分支或重开会话时重新读取。
      }
    },
    async compactContext() {
      if (!this.currentSession || !this.canCompact || !this.isCurrentLogin()) return
      const id = this.currentSession.id
      const head = this.currentBranchHeadId
      // 与生成共用服务端会话锁，等待期间允许查看其他分支、切换到其他会话。
      this.$refs.contextPanel?.querySelector('.icon-button')?.focus({ preventScroll: true })
      this.compactingSessions.push(id)
      try {
        const result = unwrap(await compactAiSession(id, {
          parent_id: head, service_code: this.selectedServiceCode, model_override: this.selectedModelName
        }))
        if (result.compressed) this.refreshModelUsage()
        if (!this.alive || this.activeSessionId !== id || !this.isCurrentLogin()) return
        if (head !== this.currentBranchHeadId) {
          // 两条分支可能共享压缩终点，只能重新询问当前分支。
          if (result.compressed) this.refreshCompression()
          return
        }
        if (!result.compressed) {
          this.refreshCompression()
          return this.notify(result.reason || '当前对话较短，暂无需压缩。')
        }
        this.requests.compression++
        if (result.context_compression) {
          this.$set(this.currentSession, 'context_compression', result.context_compression)
          this.$nextTick(this.onStreamScroll)
        } else this.refreshCompression()
        this.notify(`已压缩较早的 ${result.compressed_count} 条对话，生成 ${result.summary_chars} 字前情摘要`)
      } catch (error) {
        if ([403, 409, 429].includes(error.response?.status)) this.refreshModelUsage()
        if (this.activeSessionId === id && this.currentBranchHeadId === head) this.notify(this.errorText(error), true)
      } finally {
        this.compactingSessions = this.compactingSessions.filter(sessionId => sessionId !== id)
      }
    },
    regenerate(message) {
      if (!this.canStartTurn || this.editingKey) return
      const user = this.messages.find(row => row.id === message.parent_id)
      if (user?.attachments_json.length && !this.attachments.length) { this.notify('原附件只参与当轮，请先重新上传，再点击这条回答的「重新生成」。', true); return }
      if (this.attachments.length) {
        // 新上传的原件必须绑定到新问题分支，不能替换历史问题的原件。沿用编辑发送以保留输入框草稿。
        if (!user) return this.notify('请先加载更早消息，再携带新附件重新生成。', true)
        return this.runTurn({ content: user.content, parent_id: user.parent_id == null ? 0 : user.parent_id }, { editing: true })
      }
      this.runTurn({ regenerate: true, parent_id: message.parent_id })
    },
    isTruncated(message) {
      return message._truncated || !!message.structured_card_json?.continuation_meta?.truncated
    },
    atContentLimit(message) {
      return message.structured_card_json?.continuation_meta?.reason === 'total_limit'
    },
    canContinueMessage(message) {
      return this.canStartTurn && !this.editingKey && this.activeSessionId && this.isServerId(message.id)
        && message.role === 'assistant' && !message.streaming && message.status !== 'failed'
        && this.isTruncated(message) && !this.atContentLimit(message)
        && (!message.agent_code || message.agent_code === this.selectedAgentCode)
    },
    continueMessage(message) {
      if (!this.canContinueMessage(message) || !this.messages.includes(message)) return
      return this.runTurn({ continue_message_id: message.id }, { continuation: message })
    },
    selectBranch(row, direction) {
      const target = row.branches[row.branchIndex + direction]
      if (!target || this.generating || this.pendingTurn) return
      this.cancelEdit()
      this.closeMessageMenu()
      this.$set(this.branches, this.branchKey(row.message), target.id)
      this.branchAnchorId = target.id
      const latest = this.latestBranchAssistant
      const agent = latest?.agent_code === 'agent_builder' ? this.builderAgent : this.agents.find(item => item.code === latest?.agent_code)
      const costSession = this.currentSession?.security_level === 'L3'
      if (agent && (agent.security_level === 'L3') === costSession
        && (!costSession || (agent.code === 'cost_advisor' && this.permissions.cost_analyze))) {
        this.selectedAgentCode = agent.code
        this.sessionAgent = agent.code === 'agent_builder' ? null : agent
        this.sessionAgentStatus = 'active'
        this.scrollSelectedAgentIntoView()
      }
      if (latest?.model_name) this.applySessionModel(latest.service_code, latest.model_name)
      this.refreshCompression(true)
      this.$nextTick(this.onStreamScroll)
    },
    startEdit(message) {
      if (!this.canStartTurn || !this.isServerId(message.id)) return
      this.editingKey = message._key
      this.editContent = message.content
      this.$nextTick(() => { const input = this.$refs.messageEditor?.[0]; input?.focus(); input?.setSelectionRange(input.value.length, input.value.length) })
    },
    cancelEdit() { if (!this.generating) { this.editingKey = ''; this.editContent = '' } },
    submitEdit(message) {
      if (!this.canStartTurn || this.editingKey !== message._key || !this.editContent.trim() && !this.attachments.length) return
      if (message.attachments_json.length && !this.attachments.length) { this.notify('请先重新上传原附件，再保存并重新发送。', true); return }
      this.runTurn({ content: this.editContent.trim(), parent_id: message.parent_id == null ? 0 : message.parent_id }, { editing: true })
    },
    isReasoningOpen(message) {
      const expanded = this.reasoningExpanded[message._key]
      return expanded !== undefined ? expanded : message.streaming && !message.content
    },
    toggleReasoning(message) {
      this.$set(this.reasoningExpanded, message._key, !this.isReasoningOpen(message))
    },
    finishReasoning(message) {
      if (message._reasoningStartedAt && !message._reasoningMs) {
        message._reasoningMs = Math.max(1000, Date.now() - message._reasoningStartedAt)
      }
    },
    isConnecting(message) { return message.streaming && !message.content && !message.reasoning_content && !message.tool_trace_json.length && !message.error_message },
    async runTurn(turn, { editing = false, quick = false, continuation = null } = {}) {
      if (!this.canStartTurn || !this.isCurrentLogin()) return
      // 续写只使用原消息，不能把输入框中为下一轮准备的草稿、附件或预览一并移交。
      const files = continuation ? [] : this.attachments
      if (this.isL3Mode && files.some(file => file.metadata.kind === 'archive')) return this.notify(costArchiveNotice, true)
      if (files.some(file => file.expires_at <= Date.now())) { this.notify('附件已过期，请移除后重新上传。', true); return }
      this.closeShortcuts()
      this.archiveId = ''
      this.closeModelPanel()
      this.closeContextPanel()
      this.closeMessageMenu()
      this.notice.text = ''
      const agent = this.activeAgent
      const serviceCode = this.selectedServiceCode
      const modelName = this.selectedModelName
      const sendingInput = !continuation && !turn.regenerate && !editing && (!quick || !this.currentSession)
      // 新建成功后 sessionKey 会变成正式 ID。接力只覆盖输入框，不能清掉原先的普通草稿。
      const sourceDraftKey = sendingInput && !quick && !this.isL3Mode && !this.handoffDraft ? this.sessionKey : null
      if (!this.currentSession) {
        // 只在尚无 ID 时锁住入口。拿到 ID 后，生成、停止和断流确认均以该 ID 为界。
        this.creatingSession = true
        try {
          const payload = { agent_code: agent.code }
          if (this.pendingContext) {
            payload.context_ref_type = this.pendingContext.context_ref_type
            payload.context_ref_id = this.pendingContext.context_ref_id
          }
          const session = unwrap(await createAiSession(payload))
          if (!this.loginUnchanged() || (session.security_level === 'L3' && !this.permissions.cost_analyze)) return
          this.currentSession = session
          this.sessionAgent = agent.code === 'agent_builder' ? null : agent
          this.clearContext()
          if (!this.sessionQuery && !this.sessions.some(row => row.id === session.id)) this.sessionTotal += 1
        } catch (error) {
          if (this.loginUnchanged()) this.notify(this.errorText(error), true)
          return
        } finally {
          if (this.loginUnchanged()) this.creatingSession = false
        }
      }

      const sessionId = this.activeSessionId
      const previousAgent = this.conversation.find(row => row.message._key === this.lastAssistantKey)?.message.agent_code
      const run = {
        sessionId, session: this.currentSession, sessionAgent: agent.code === 'agent_builder' ? null : agent,
        agentCode: agent.code, agentName: agent.name, serviceCode, modelName, preview: null,
        controller: new AbortController(), phase: 'connecting', toolName: '', preparing: true,
        messages: this.messages, branches: this.branches, branchAnchorId: this.branchAnchorId,
        messagePage: this.messagePage, messageLastPage: this.messageLastPage, messageTotal: this.messageTotal,
        user: null, assistant: continuation, contextUpdated: false, segment: continuation ? 1 : 0,
        submittedDraft: sourceDraftKey && !this.isL3Mode ? draftText(this.input) : '',
        changingBranch: !continuation && (editing || !!turn.regenerate || !!(previousAgent && previousAgent !== agent.code))
      }
      const parent = turn.parent_id === 0 ? null : turn.parent_id
      const branchKey = this.branchKey({ role: turn.regenerate ? 'assistant' : 'user', parent_id: parent })
      const previousBranch = run.branches[branchKey]
      const previousAnchorId = run.branchAnchorId
      const lastKnownId = Math.max(0, ...run.messages.map(message => Number(message.id) || 0))
      const original = continuation && { ...continuation, tool_trace_json: continuation.tool_trace_json.slice() }
      const draft = { input: quick ? turn.content : this.input, handoff: !quick && this.handoffDraft, key: this.editingKey, editContent: this.editContent }
      const detailVersion = this.requests.detail
      const isLive = () => this.loginUnchanged() && this.activeRuns[sessionId] === run
      this.clearPendingSyncTimer(sessionId)
      this.$set(this.activeRuns, sessionId, run)
      if (run.changingBranch) {
        // 编辑和重新生成可能在压缩终点之前分叉，不能沿用原分支的标识。
        this.requests.compression++
        this.$set(run.session, 'context_compression', null)
      }
      if (!continuation && !turn.regenerate) {
        const branchIndex = Math.max(0, ...run.messages.filter(message => message.role === 'user' && message.parent_id === parent).map(message => message.branch_index || 1)) + 1
        const defaultPrompt = files.some(file => file.metadata.kind === 'archive') ? '请逐个分析压缩包内的文件及本轮其他资料，并标明出处。'
          : files.some(usesVision) ? '请分析本轮所附图片和资料。' : '请分析所附文档。'
        run.user = this.normalizeMessage({ id: 'local-user-' + ++this.localSequence, role: 'user', content: turn.content || defaultPrompt, parent_id: parent, branch_index: branchIndex,
          attachments_json: files.map(file => file.metadata), created_at: new Date().toISOString() })
        run.messages.push(run.user)
        this.$set(run.branches, branchKey, run.user.id)
      }
      if (continuation) {
        // 保留消息对象与 _key，切回后台生成中的会话也继续使用同一行。卡片由完整正文重新解析。
        Object.assign(continuation, { streaming: true, status: 'generating', error_message: '', structured_card_json: null,
          _reasoningStartedAt: 0, _reasoningMs: 0, _truncated: false })
      } else {
        const parentId = turn.regenerate ? turn.parent_id : run.user.id
        const branchIndex = Math.max(0, ...run.messages.filter(message => message.role === 'assistant' && message.parent_id === parentId).map(message => message.branch_index || 1)) + 1
        run.assistant = this.normalizeMessage({ id: 'local-assistant-' + ++this.localSequence, role: 'assistant', parent_id: parentId, branch_index: branchIndex,
          streaming: true, status: 'generating', agent_code: run.agentCode, agent_name_snapshot: run.agentName, created_at: new Date().toISOString() })
        run.messages.push(run.assistant)
        this.$set(run.branches, this.branchKey(run.assistant), run.assistant.id)
        run.branchAnchorId = run.assistant.id
      }
      const { user, assistant, controller } = run
      run.preparing = false
      this.upsertSessionPreview(run.session, user?.content)
      this.syncRunPosition(run)
      // 在发出请求前移交附件，不能等 meta 回来再清理另一个会话的草稿。开流被拒时仍可复用预览。
      if (!continuation && this.activeSessionId === sessionId) {
        // 首问取得 ID 后移交到正式会话，直到 meta 或落库确认再清稿，不能误删下一个新对话。
        if (sourceDraftKey === '__new__' && run.submittedDraft && this.sessionDrafts[sourceDraftKey] === run.submittedDraft) {
          this.setSessionDraft(String(sessionId), run.submittedDraft, sourceDraftKey)
        }
        if (sendingInput) { this.input = ''; this.handoffDraft = false }
        if (editing) { this.editingKey = ''; this.editContent = '' }
        this.attachments = []
        this.resizeComposer()
        this.scrollToBottom(true)
      }

      let gotMeta = false
      let gotDone = false
      let rejected = false
      let requestError = null
      try {
        await streamAiMessage(sessionId, {
          ...turn, agent_code: run.agentCode, ...(!continuation && { attachment_ids: files.map(file => file.extraction_id) }),
          service_code: run.serviceCode, model_override: run.modelName
        }, {
          signal: controller.signal,
          onEvent: (event, payload) => {
            if (!isLive()) { controller.abort(); return }
            if (controller.signal.aborted || gotDone) return
            if (event === 'meta') {
              gotMeta = true
              if (!continuation) this.bindRunMessages(run, payload)
              else if (payload.continue_message_id === assistant.id && typeof payload.existing_content === 'string') {
                // 其他标签页可能已接续过这条消息，后续增量必须拼在服务端锁定的最新正文之后。
                assistant.content = payload.existing_content
                original.content = payload.existing_content
              }
            } else if (event === 'continuation') {
              run.segment = Number(payload.segment) || 1
            } else if (event === 'proposal_review' && payload.status === 'repairing') {
              run.phase = 'proposal_review'
            } else if (event === 'content_replace' && typeof payload.content === 'string') {
              // 修图返回整条消息，沿用 messageHtml 的正文缓存校验和方案块过滤，避免重复追加摘要。
              assistant.content = payload.content
              if (typeof payload.reasoning_content === 'string') assistant.reasoning_content = payload.reasoning_content
            } else if (event === 'delta') {
              this.finishReasoning(assistant)
              run.phase = 'streaming'
              assistant.content += payload.text || ''
            } else if (event === 'reasoning') {
              if (!assistant._reasoningStartedAt) assistant._reasoningStartedAt = Date.now()
              run.phase = 'thinking'
              assistant.reasoning_content += payload.text || ''
            } else if (event === 'tool_start') {
              run.phase = 'tool'
              run.toolName = payload.tool || ''
              assistant.tool_trace_json.push({ ...payload, running: true })
            } else if (event === 'tool_done') {
              const index = assistant.tool_trace_json.findIndex(trace => trace.running && trace.tool === payload.tool)
              if (index < 0) assistant.tool_trace_json.push(payload)
              else this.$set(assistant.tool_trace_json, index, { ...payload, running: false })
              const running = assistant.tool_trace_json.find(trace => trace.running)
              run.toolName = running?.tool || ''
              run.phase = running ? 'tool' : 'thinking'
            } else if (event === 'structured_card') {
              assistant.structured_card_json = payload
              if (this.activeSessionId === sessionId) this.prepareDraft(assistant)
            } else if (event === 'error') {
              assistant.error_message = payload.message || '本轮生成未完成。'
            } else if (event === 'done') {
              this.finishReasoning(assistant)
              gotDone = true
              if (payload.context_compression) {
                // 并行会话只更新各自的响应式引用，后台完成不能取消前台分支的状态请求。
                if (this.currentSession === run.session) this.requests.compression++
                this.$set(run.session, 'context_compression', payload.context_compression)
                run.contextUpdated = true
              }
              assistant.streaming = false
              assistant.status = payload.status
              assistant.model_name = payload.model_name || ''
              assistant._truncated = !!payload.truncated
              rejected = !payload.message_id || !!continuation && (payload.message_id !== assistant.id || payload.status === 'failed')
              if (!rejected) {
                assistant.prompt_tokens = payload.usage?.prompt_tokens
                assistant.completion_tokens = payload.usage?.completion_tokens
                assistant.latency_ms = payload.latency_ms
                if (!continuation) {
                  assistant.id = payload.message_id
                  this.bindRunMessages(run, payload)
                  run.branchAnchorId = assistant.id
                  run.messageTotal += turn.regenerate ? 1 : 2
                  this.syncRunPosition(run)
                }
              }
            }
            if (this.activeSessionId === sessionId) this.scrollToBottom()
          }
        })
      } catch (error) {
        if (!isLive() || gotDone) return
        assistant.status = error.name === 'AbortError' ? 'stopped' : 'failed'
        // 已收到 meta 时先静默确认落库，避免连接错误催促手动刷新或覆盖服务端发来的错误。
        if (!gotMeta && error.name !== 'AbortError') assistant.error_message = this.errorText(error)
        // HTTP 校验失败发生在建消息前；网络中断或停止则可能已经落库，不能自动重发。
        rejected = !!error.status && !gotMeta
        requestError = error
      } finally {
        if (isLive()) {
          const visible = this.activeSessionId === sessionId
          const preflightDenied = rejected && [403, 409, 429].includes(requestError?.status)
          const denial = rejected ? assistant.error_message || '本轮未保存，请检查后重试。' : ''
          if (gotDone || preflightDenied) this.refreshModelUsage()
          this.finishReasoning(assistant)
          assistant.streaming = false
          assistant.tool_trace_json = assistant.tool_trace_json.map(trace => trace.running ? { ...trace, running: false, interrupted: true } : trace)
          if (rejected && continuation) {
            Object.assign(assistant, original)
            if (visible) this.notify(denial, true)
          } else if (rejected) {
            // 原地回滚，保证切回过该会话的视图仍持有正确的数组引用。
            run.messages.splice(run.messages.indexOf(user || assistant), user ? 2 : 1)
            if (user) this.$delete(run.branches, this.branchKey(assistant))
            if (previousBranch === undefined) this.$delete(run.branches, branchKey)
            else this.$set(run.branches, branchKey, previousBranch)
            run.branchAnchorId = previousAnchorId
            // 拒绝开流时只还给原会话。切走再返回也不能恢复机密输入、接力结论或临时附件。
            if (visible && detailVersion === this.requests.detail && !this.attachments.length && !this.editingKey && this.input === (sendingInput ? '' : draft.input)) {
              if (!gotMeta) {
                this.attachments = files
                if (sendingInput) { this.input = draft.input; this.handoffDraft = draft.handoff }
                this.resizeComposer()
              }
              if (draft.key) {
                this.editingKey = draft.key
                this.editContent = draft.editContent
              }
            }
            // 即使员工已输入下一条草稿也要显示拒绝原因，但绝不覆盖该草稿。
            if (visible && requestError) this.notifyAttachmentError(requestError, files.some(usesVision))
            else if (visible) this.notify(assistant.error_message || '本轮未保存，请检查后重试。', true)
          } else if (!gotDone) {
            // 中断时仍有一条已保存的原回复，不能产生待认领的新分支，也不能把原回复改成失败。
            if (continuation) {
              assistant.status = 'stopped'
              assistant._truncated = true
              assistant.structured_card_json = original.structured_card_json
            } else if (assistant.status === 'generating') assistant.status = 'failed'
            this.$set(this.pendingTurns, sessionId, {
              user, assistant, preview: run.preview, userId: gotMeta ? assistant.parent_id : turn.regenerate ? turn.parent_id : null,
              continuationPage: continuation ? Math.floor(run.messages.filter(row => row.id > assistant.id).length / 10) + 1 : null,
              original,
              branchIndex: assistant.branch_index, lastKnownId, previousParentId: turn.parent_id, gotMeta, submittedDraft: run.submittedDraft
            })
          } else {
            run.session.title = run.preview.title
          }
          // 新增消息会改变倒序分页偏移，重新从第一页扩展时按 ID 去重。
          if (!continuation) {
            run.messageLastPage = Math.max(1, Math.ceil(run.messageTotal / 10))
            run.messagePage = run.messages.filter(message => this.isServerId(message.id)).length >= run.messageTotal ? run.messageLastPage : 1
          }
          this.$delete(this.activeRuns, sessionId)
          if (visible) {
            if (rejected && !gotMeta && sourceDraftKey && detailVersion !== this.requests.detail) this.restoreSessionDraft()
            this.syncRunPosition(run)
            // 旧响应未附用量，或续写目标并非当前分支末条时，按实际可见末条补读。
            if ((!run.contextUpdated && (gotDone || run.changingBranch)) || (continuation && this.currentBranchHeadId !== assistant.id)) {
              this.refreshCompression()
            }
            this.scrollToBottom()
          }
          if (gotDone || rejected) this.recordTurnResult(sessionId, !rejected && assistant.status === 'completed' ? 'completed' : 'failed',
            run.preview.security_level, preflightDenied || continuation ? denial : '')
          if (this.pendingTurns[sessionId]) this.syncPendingTurn(sessionId)
          this.loadSessions({ silent: true })
        }
        if (!continuation && this.attachments !== files) this.releaseAttachmentPreviews(files)
      }
    },
    bindRunMessages(run, payload) {
      this.confirmSessionDraft(run.sessionId, run.submittedDraft)
      run.submittedDraft = ''
      const { user, assistant } = run
      const oldKey = this.branchKey(assistant)
      if (user) {
        user.id = payload.user_message_id || payload.parent_id
        if (Array.isArray(payload.attachments_json)) user.attachments_json = payload.attachments_json
        this.$set(run.branches, this.branchKey(user), user.id)
      }
      assistant.parent_id = payload.parent_id
      assistant.branch_index = payload.branch_index
      const key = this.branchKey(assistant)
      if (oldKey !== key) this.$delete(run.branches, oldKey)
      this.$set(run.branches, key, assistant.id)
    },
    stopGeneration() { if (!this.loadingSession) this.activeRun?.controller?.abort() },
    pendingUserId(pending, messages) {
      if (pending.userId || !pending.user) return pending.userId
      // meta 帧可能丢失；只认领本轮之后正文和父节点唯一匹配的问题。
      const candidates = messages.filter(message => message.role === 'user' && message.id > pending.lastKnownId
        && message.content === pending.user.content && (pending.previousParentId === 0 ? message.parent_id == null : !pending.previousParentId || message.parent_id === pending.previousParentId))
      return candidates.length === 1 ? candidates[0].id : null
    },
    pendingAnswer(pending, messages, manualRefresh = false) {
      if (pending.original) {
        // 停止时服务端可能还没有提交事务。自动回读不能用旧内容覆盖已经显示的增量。
        const saved = messages.find(row => row.id === pending.original.id && row.role === 'assistant')
        if (!manualRefresh && saved && saved.content === pending.original.content && saved.status === pending.original.status
          && saved.latency_ms === pending.original.latency_ms && pending.assistant.content !== saved.content) return null
        return saved
      }
      const userId = this.pendingUserId(pending, messages)
      if (!userId) return null
      const answers = messages.filter(message => message.role === 'assistant' && message.id > pending.lastKnownId
        && message.parent_id === userId && (!pending.gotMeta || message.branch_index === pending.branchIndex))
      return answers.length === 1 ? answers[0] : null
    },
    clearPendingSyncTimer(sessionId) {
      const timer = this.pendingSyncTimers[sessionId]
      if (timer == null) return
      clearTimeout(timer)
      this.$delete(this.pendingSyncTimers, sessionId)
    },
    clearPendingTurn(sessionId) {
      this.clearPendingSyncTimer(sessionId)
      this.$delete(this.pendingTurns, sessionId)
      this.$delete(this.syncingTurns, sessionId)
    },
    resetPendingTurns() {
      if (this.$refs.aiLeadFormDialog?.visible) this.$refs.aiLeadFormDialog.close()
      if (this.$refs.aiLeadActionDialog?.visible) this.$refs.aiLeadActionDialog.close()
      Object.keys(this.pendingSyncTimers).forEach(this.clearPendingSyncTimer)
      this.pendingTurns = {}
      this.syncingTurns = {}
    },
    confirmPendingTurn(sessionId, pending) {
      this.confirmSessionDraft(sessionId, pending.submittedDraft)
      this.clearPendingTurn(sessionId)
      this.refreshModelUsage()
      this.loadSessions({ silent: true })
    },
    restorePendingTurn(sessionId) {
      const pending = this.pendingTurns[sessionId]
      const saved = this.pendingAnswer(pending, this.messages)
      if (saved) {
        this.confirmPendingTurn(sessionId, pending)
        this.initializeBranches(false, saved)
        return
      }
      if (pending.original) {
        // 倒序第一页未必包含续写的旧消息，不能把它再插入该页。
        const local = this.messages.find(row => row.id === pending.original.id)
        if (local) Object.assign(local, pending.assistant)
        this.initializeBranches(false, local)
        return
      }
      // 重开时详情可能只有问题，保留本地半截回复和停止标记，不能重复插入已落库的问题。
      const userId = this.pendingUserId(pending, this.messages)
      if (pending.user) {
        const user = this.messages.find(message => message.id === userId) || pending.user
        if (userId) { user.id = userId; pending.userId = userId }
        if (!this.messages.includes(user)) this.messages.push(user)
        pending.assistant.parent_id = user.id
      }
      this.messages.push(pending.assistant)
      this.prepareDraft(pending.assistant)
      this.initializeBranches(false, pending.assistant)
    },
    async syncPendingTurn(targetSessionId = this.activeSessionId, manualRefresh = false, attempt = 0) {
      const sessionId = targetSessionId
      if (manualRefresh) this.clearPendingSyncTimer(sessionId)
      const pending = this.pendingTurns[sessionId]
      if (!pending || this.syncingTurns[sessionId] || !this.loginUnchanged()) return
      const retryDelays = [1000, 1500, 2500, 3500]
      const retryOrNotify = error => {
        if (!this.loginUnchanged() || this.pendingTurns[sessionId] !== pending) return
        const status = error?.response?.status
        const retryable = !status || status === 408 || status >= 500
        // 断流时服务端可能仍在提交事务。只补查本轮详情，重发生成请求会重复生成和计费。
        if (!manualRefresh && retryable && attempt < retryDelays.length) {
          const timer = setTimeout(() => {
            if (this.pendingSyncTimers[sessionId] !== timer) return
            this.$delete(this.pendingSyncTimers, sessionId)
            if (this.pendingTurns[sessionId] === pending) this.syncPendingTurn(sessionId, false, attempt + 1)
          }, retryDelays[attempt])
          this.$set(this.pendingSyncTimers, sessionId, timer)
          return
        }
        if (this.activeSessionId === sessionId && this.chatVisible && !document.hidden && !this.loadingSession) {
          this.notify(error && (manualRefresh || !retryable) ? this.errorText(error) : pendingSyncNotice, true)
        }
      }
      this.$set(this.syncingTurns, sessionId, pending)
      try {
        const data = unwrap(await getAiSession(sessionId, { per_page: 10, page: pending.continuationPage || 1 }))
        if (!this.loginUnchanged() || this.pendingTurns[sessionId] !== pending) return
        const saved = this.pendingAnswer(pending, data.messages.data, manualRefresh)
        if (!saved) return retryOrNotify()
        this.confirmPendingTurn(sessionId, pending)
        this.recordTurnResult(sessionId, saved.status === 'failed' ? 'failed' : 'completed', pending.preview.security_level)
        if (this.activeSessionId !== sessionId) return
        if (this.notice.text === pendingSyncNotice) this.notice.text = ''
        if (pending.original) {
          const local = this.messages.find(row => row.id === saved.id)
          const restored = saved.content === pending.original.content && saved.content !== pending.assistant.content
          if (local) Object.assign(local, this.normalizeMessage({ ...saved, _key: local._key }))
          this.scrollToBottom()
          if (restored) this.notify('暂未读取到续写结果，已恢复原回复。', true)
          return
        }
        // 确认期间允许输入下一条草稿，只合并这一轮消息，保留手选模型、输入框及已加载的早期消息。
        const savedUser = data.messages.data.find(message => message.id === saved.parent_id)
        const localUser = this.messages.find(message => message._key === pending.user?._key || message.id === saved.parent_id)
        if (savedUser && localUser) {
          Object.assign(localUser, this.normalizeMessage({ ...savedUser, _key: localUser._key }))
          this.$set(this.branches, this.branchKey(localUser), localUser.id)
        }
        const local = this.messages.find(message => message._key === pending.assistant._key || message.id === saved.id)
        if (local) {
          const oldKey = this.branchKey(local)
          Object.assign(local, this.normalizeMessage({ ...saved, _key: local._key }))
          if (oldKey !== this.branchKey(saved)) this.$delete(this.branches, oldKey)
        } else this.messages.push(this.normalizeMessage(saved))
        this.initializeBranches(false, local || saved)
        this.applySessionDetail(data)
        this.messagePage = 1
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        this.scrollToBottom()
        if (!this.loadingSession) this.notify('已确认本轮保存，可以继续对话。')
      } catch (error) {
        retryOrNotify(error)
      } finally {
        if (this.syncingTurns[sessionId] === pending) this.$delete(this.syncingTurns, sessionId)
      }
    },
    messageText(message) { return message.role === 'assistant' ? stripAgentDraft(message.content, message.agent_code === 'proposal_writer') : message.content },
    messageHtml(message) {
      const cached = this.markdownCache.get(message._key)
      if (cached?.source === message.content) return cached.html
      const html = renderAiMarkdown(this.messageText(message))
      this.markdownCache.set(message._key, { source: message.content, html })
      return html
    },
    canExport(message) {
      return !this.isL3Mode && message.role === 'assistant' && message.agent_code !== 'cost_advisor'
        && message.security_level !== 'L3' && !message.streaming && !!this.messageText(message).trim()
    },
    wordDocument(message, title) {
      const content = document.createElement('div')
      content.innerHTML = this.messageHtml(message)
      content.querySelectorAll('.ai-table-head, [data-copy-code], [data-copy-table], .ai-link-ext').forEach(node => node.remove())
      // 正文已由 Markdown 渲染器转义。对话名和智能体名由用户维护，只能作为纯文本插入。
      const heading = document.createElement('h1')
      heading.textContent = title
      const meta = document.createElement('p')
      meta.className = 'meta'
      const agent = message.agent_name_snapshot || (message.agent_code ? this.agentName(message.agent_code) : this.activeAgent.name)
      meta.textContent = `${agent} · 导出时间 ${new Date().toLocaleString('zh-CN', { hour12: false })}`
      return `<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">
        <style>
          body { font-family: "Microsoft YaHei", "微软雅黑", sans-serif; font-size: 11pt; color: #334155; line-height: 1.65; }
          h1, h2, h3, h4 { color: #14643e; line-height: 1.4; }
          h1 { font-size: 18pt; }
          h2 { font-size: 15pt; }
          h3 { font-size: 13pt; }
          h4 { font-size: 12pt; }
          a { color: #008b4b; text-decoration: underline; }
          .meta { color: #64748b; font-size: 10pt; border-bottom: 1pt solid #d5e1da; padding-bottom: 8pt; }
          table { border-collapse: collapse; width: 100%; }
          th, td { padding: 5pt; border: 1pt solid #bfd4c7; vertical-align: top; }
          th { background: #edf7f0; }
          .ai-align-right { text-align: right; }
          .ai-align-center { text-align: center; }
          blockquote { margin: 8pt 0; padding: 6pt 10pt; background: #f0fdf4; border-left: 3pt solid #008b4b; }
          pre { white-space: pre-wrap; background: #f8fafc; padding: 8pt; }
          code { font-family: Consolas, monospace; }
        </style></head><body>${heading.outerHTML}${meta.outerHTML}${content.innerHTML}</body></html>`
    },
    exportAnswer(message, format) {
      this.closeMessageMenu()
      if (!this.canExport(message) || this.loadingSession || !this.messages.includes(message) || !this.isCurrentLogin()) return
      const title = this.currentSession?.title || 'AI 对话'
      const name = Array.from(title).slice(0, 70).join('').replace(/[<>:"/\\|?*\u0000-\u001f]/g, '_').trim().replace(/[. ]+$/, '')
      const word = format === 'doc'
      const body = word ? '\ufeff' + this.wordDocument(message, title) : this.messageText(message)
      const blob = new Blob([body], { type: word ? 'application/msword;charset=utf-8' : 'text/markdown;charset=utf-8' })
      const link = document.createElement('a')
      link.href = URL.createObjectURL(blob)
      link.download = `${name || 'AI 对话'}-回答.${format}`
      try {
        document.body.appendChild(link)
        link.click()
      } finally {
        link.remove()
        URL.revokeObjectURL(link.href)
      }
    },
    async copyText(text, feedback = '已复制') {
      try {
        if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(text)
        else {
          const active = document.activeElement
          const buffer = this.$refs.copyBuffer
          buffer.value = text
          buffer.select()
          const copied = document.execCommand('copy')
          buffer.value = ''
          active?.focus()
          if (!copied) throw new Error('copy_failed')
        }
        this.notify(feedback)
        return true
      } catch (error) {
        const message = '复制失败，请选中文字后手动复制。'
        if (this.auditOpen) this.$message.error(message)
        else this.notify(message, true)
        return false
      }
    },
    async copyMessage(message) {
      if (!await this.copyText(this.messageText(message)) || !this.alive) return
      clearTimeout(this.copyTimer)
      this.copiedKey = message._key
      this.copyTimer = setTimeout(() => { this.copiedKey = '' }, 1600)
    },
    async copyMarkdown(event, key) {
      const button = event.target.closest('[data-copy-code], [data-copy-table]')
      if (!button || !event.currentTarget.contains(button)) return
      const isTable = button.hasAttribute('data-copy-table')
      const selector = isTable ? '[data-copy-table]' : '[data-copy-code]'
      const index = Array.from(event.currentTarget.querySelectorAll(selector)).indexOf(button)
      let text
      if (isTable) {
        const table = button.closest('.ai-table-card')?.querySelector('table')
        if (!table) return
        text = Array.from(table.rows).map(row => Array.from(row.cells).map(cell => (cell.innerText || cell.textContent).replace(/[\t\r\n]+/g, ' ').trim()).join('\t')).join('\n')
      } else {
        const code = button.closest('.ai-code-block')?.querySelector('pre code')
        if (!code) return
        text = code.textContent
      }
      if (!await this.copyText(text, isTable ? '表格已复制，可直接粘贴到 Excel' : '代码已复制') || !this.alive) return
      clearTimeout(this.blockCopyTimer)
      this.copiedBlock = { key, selector, index }
      this.blockCopyTimer = setTimeout(() => { this.copiedBlock = null }, 1600)
    },
    hasRunningTool(message) { return message.tool_trace_json.some(trace => trace.running) },
    toolSummary(trace) {
      if (trace.running) return `正在查询：${trace.name || trace.tool}…`
      if (trace.interrupted) return `查询已中断：${trace.name || trace.tool}`
      return `${trace.ok ? '✓ ' : '⚠ '}${trace.summary || trace.name || trace.tool} · ${trace.ms || 0}ms`
    },
    toolName(code, level) {
      const costAudit = level === 'L3' && this.permissions.cost_analyze
      const catalog = costAudit ? ['L3'] : ordinaryToolLevels.L2
      return this.tools.find(tool => tool.code === code && catalog.includes(tool.sensitivity_level))?.name || code
    },
    agentName(code) { return code === 'agent_builder' ? '对话创建智能体' : this.agents.find(agent => agent.code === code)?.name || code || '—' },
    async publishDraft(message) {
      if (this.publishingKey || this.publishedCards[message._key]) return
      const draft = this.drafts[message._key]
      if (!draft?.system_prompt?.trim()) { this.notify('系统指引不能为空。', true); return }
      this.publishingKey = message._key
      try {
        // 创建卡不能变成更新现有智能体的入口，即使模型正文里包含目标 ID 也不提交。
        const payload = { ...draft, scope_type: this.permissions.studio_manage ? draft.scope_type : 'personal' }
        delete payload.agent_id
        delete payload.business_version
        const published = unwrap(await publishAiAgentDraft(payload))
        if (!this.alive) return
        this.$set(this.publishedCards, message._key, published.id)
        await this.loadBootstrap()
        if (!this.agents.some(agent => agent.id === published.id)) this.agents.push({ ...published, is_mine: published.scope_type === 'personal', can_manage: true })
        this.notify(`「${published.name}」已发布，并加入输入框上方的智能体 Tag。`)
        if (this.managerOpen) this.loadManagedAgents()
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.publishingKey = '' }
    },
    openManager() { this.closeModelPanel(); this.closeMessageMenu(); this.managerOpen = true; this.loadManagedAgents() },
    searchAgents() { this.managerQuery = this.managerKeyword.trim(); this.managerPage = 1; this.loadManagedAgents() },
    changeManagerPage(page) { this.managerPage = page; this.loadManagedAgents() },
    async loadManagedAgents() {
      const request = ++this.requests.manager
      this.managerLoading = true
      this.managerError = ''
      try {
        const page = unwrap(await listAiAgents({ page: this.managerPage, keyword: this.managerQuery, include_disabled: 1 }))
        if (!this.alive || request !== this.requests.manager) return
        this.managedAgents = page.data
        this.managerTotal = page.total
        if (this.managerPage > page.last_page) { this.managerPage = Math.max(1, page.last_page); return this.loadManagedAgents() }
      } catch (error) { if (this.alive && request === this.requests.manager) this.managerError = this.errorText(error) }
      finally { if (this.alive && request === this.requests.manager) this.managerLoading = false }
    },
    async toggleAgent(agent) {
      if (!agent.can_manage || agent.security_level === 'L3' || this.managerBusy) return
      this.managerBusy = agent.id
      this.managerError = ''
      try {
        await updateAiAgent(agent.id, { business_version: agent.business_version, status: agent.status === 'published' ? 'disabled' : 'published' })
        if (agent.status === 'published') this.removeUnavailableAgent(agent.code)
        await Promise.all([this.loadManagedAgents(), this.loadBootstrap()])
      } catch (error) { this.managerError = this.errorText(error) }
      finally { this.managerBusy = null }
    },
    validAgentTools(codes) {
      const available = new Set(this.editToolOptions.map(tool => tool.code))
      // 列表含运行时补齐的知识库，按原版本顺序优先保留人工挂载项。
      return [...new Set(codes)].filter(code => available.has(code)).slice(0, this.toolLimit)
    },
    toggleAgentTool(code) {
      const codes = this.actionForm.tool_codes
      const index = codes.indexOf(code)
      if (index >= 0) codes.splice(index, 1)
      else if (codes.length < this.toolLimit) codes.push(code)
    },
    showAction(type, target) {
      if (type === 'deleteSession' && this.isSessionRunning(target.id)) return
      if (type !== 'deleteSession' && (!target.can_manage || target.security_level === 'L3')) return
      this.actionType = type
      this.actionTarget = { ...target }
      this.actionForm = {
        name: target.name || '', system_prompt: target.published_version?.system_prompt || '',
        tool_codes: type === 'editAgent' ? this.validAgentTools(target.published_version?.tool_codes || []) : []
      }
      this.actionError = ''
      this.actionOpen = true
    },
    closeAction(done) { if (!this.actionBusy) done() },
    async submitAction() {
      if (this.actionBusy) return
      const target = this.actionTarget
      const type = this.actionType
      if (type === 'deleteSession' && this.isSessionRunning(target.id)) { this.actionError = '该对话正在生成中，请先停止或等待完成'; return }
      if (type === 'editAgent' && !this.actionForm.name.trim()) { this.actionError = '名称不能为空。'; return }
      if (type === 'editAgent' && !this.actionForm.system_prompt.trim()) { this.actionError = '系统指引不能为空。'; return }
      this.actionBusy = true
      this.actionError = ''
      try {
        if (type === 'deleteSession') {
          await deleteAiSession(target.id)
          if (!this.loginUnchanged()) return
          this.clearPendingTurn(target.id)
          this.$delete(this.unreadSessionStatus, target.id)
          this.sessions = this.sessions.filter(row => row.id !== target.id)
          this.sessionTotal = Math.max(0, this.sessionTotal - 1)
          if (this.currentSession?.id === target.id) this.newConversation({ discardDraft: true })
          this.setSessionDraft(String(target.id), '')
          if (this.pinnedSessionIds.includes(String(target.id))) this.togglePin(target.id)
          await this.loadSessions({ silent: true })
        } else {
          if (type === 'deleteAgent') {
            await deleteAiAgent(target.id, target.business_version)
            this.removeUnavailableAgent(target.code)
          } else await updateAiAgent(target.id, {
            business_version: target.business_version, name: this.actionForm.name.trim(),
            system_prompt: this.actionForm.system_prompt.trim(), tool_codes: this.validAgentTools(this.actionForm.tool_codes)
          })
          await Promise.all([this.loadManagedAgents(), this.loadBootstrap()])
        }
        this.actionOpen = false
      } catch (error) { this.actionError = this.errorText(error) }
      finally { this.actionBusy = false }
    },
    openAudit() { if (this.permissions.audit_view) { this.closeModelPanel(); this.closeMessageMenu(); this.auditOpen = true; this.loadAudit() } },
    searchAudit() {
      const keyword = this.auditKeyword.trim()
      if (keyword && this.auditSearchField === 'user_legacy_id' && !/^[1-9]\d*$/.test(keyword)) { this.auditError = '操作人编号必须为正整数。'; return }
      this.auditQuery = { ...(this.auditStatus ? { status: this.auditStatus } : {}), ...(keyword ? { [this.auditSearchField]: keyword } : {}) }
      this.auditPage = 1
      this.loadAudit()
    },
    changeAuditPage(page) { this.auditPage = page; this.loadAudit() },
    async loadAudit() {
      if (!this.permissions.audit_view) return
      const request = ++this.requests.audit
      this.auditLoading = true
      this.auditError = ''
      try {
        const page = unwrap(await listAiAuditLogs({ ...this.auditQuery, page: this.auditPage }))
        if (!this.alive || request !== this.requests.audit) return
        this.auditRows = page.data
        this.auditTotal = page.total
      } catch (error) { if (this.alive && request === this.requests.audit) this.auditError = this.errorText(error) }
      finally { if (this.alive && request === this.requests.audit) this.auditLoading = false }
    },
    auditStatusText(status) { return { ok: '成功', stopped: '已停止', denied: '无权限', failed: '失败' }[status] || status }
  }
}
</script>

<style scoped>
/* Element 弹窗挂载在 body 下，和工作台各自提供同一组变量。 */
.ai-workspace,
.ai-dialog {
  --chat-green: #008b4b;
  --chat-hover: #00733d;
  --chat-soft: #f3faf6;
  --chat-tint: #e8f5ee;
  --chat-green-border: #bbf7d0;
  --chat-amber: #92400e;
  --chat-amber-bg: #fffbeb;
  --chat-amber-border: #fde68a;
  --chat-border: #e2ebe6;
  --chat-ease: cubic-bezier(0.22, 1, 0.36, 1);
  --chat-spring: cubic-bezier(.34, 1.45, .64, 1);
  --chat-control: transform .18s var(--chat-ease), box-shadow .16s, color .16s,
    border-color .16s, background-color .16s, opacity .16s;
  --chat-popover-shadow: 0 14px 42px rgba(20, 54, 36, .13), 0 2px 6px rgba(20, 54, 36, .04);
}
.ai-workspace,
.ai-workspace *,
.ai-workspace *::before,
.ai-workspace *::after,
.ai-dialog,
.ai-dialog ::v-deep *,
.ai-dialog ::v-deep *::before,
.ai-dialog ::v-deep *::after {
  box-sizing: border-box;
}
.ai-workspace {
  display: grid;
  --history-width: 264px;
  grid-template-columns: 0px minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  gap: 0;
  width: 100%;
  min-width: 0;
  height: calc(100vh - 172px);
  min-height: 520px;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.6;
  transition: grid-template-columns .28s var(--chat-ease), gap .28s var(--chat-ease);
}
.ai-workspace.history-visible {
  grid-template-columns: var(--history-width) minmax(0, 1fr);
  gap: 14px;
}
/* 固定内部排版，只改变外层占位，收起途中标题、搜索框与分页不参与挤压换行。 */
.history-track {
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  visibility: hidden;
  opacity: 0;
  transition: opacity .16s, visibility 0s .28s;
}
.history-visible .history-track {
  visibility: visible;
  opacity: 1;
  transition: opacity .22s var(--chat-ease);
}
.history-panel,
.chat-shell {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  border: 1px solid var(--chat-border);
  border-radius: 12px;
  background: #ffffff;
  box-shadow: 0 2px 4px rgba(17, 55, 35, .025), 0 6px 22px rgba(17, 55, 35, .035);
}
.history-panel {
  width: var(--history-width);
  height: 100%;
  background: #fbfdfb;
}
.ai-workspace ::v-deep button,
.ai-dialog ::v-deep button,
.ai-workspace ::v-deep .el-pager li,
.ai-dialog ::v-deep .el-pager li {
  transition: var(--chat-control);
}
.ai-button,
.icon-button,
.text-button,
.agent-pill,
.prompt-pill,
.chip-remove,
.at-option,
.history-open {
  font: inherit;
  cursor: pointer;
  min-width: 0;
}
.ai-button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  padding: 6px 12px;
  border: 1px solid #d5e1da;
  border-radius: 7px;
  background: #ffffff;
  color: #334155;
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}
.ai-button.accent {
  border-color: #a7daba;
  color: var(--chat-hover);
  background: #f8fdf9;
}
.ai-button > i,
.history-toggle > i {
  font-size: 15px;
}
.ai-button:enabled:hover,
.icon-button:enabled:hover,
.agent-pill:enabled:hover,
.prompt-pill:enabled:hover {
  border-color: var(--chat-green);
  background: var(--chat-soft);
  color: var(--chat-hover);
}
.ai-button:enabled:hover,
.agent-pill:enabled:hover {
  transform: translateY(-1px);
  box-shadow: 0 3px 8px rgba(0, 116, 63, .09);
}
.ai-button.primary,
.agent-pill.selected {
  border-color: var(--chat-green);
  background: var(--chat-green);
  color: #ffffff;
}
.ai-button.primary:enabled:hover,
.agent-pill.selected:enabled:hover {
  box-shadow: 0 4px 12px rgba(0, 139, 75, .2);
  border-color: var(--chat-hover);
  background: var(--chat-hover);
  color: #ffffff;
}
.ai-button.danger-outline {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.ai-button.danger-outline:enabled:hover {
  box-shadow: 0 3px 9px rgba(185, 28, 28, .09);
  border-color: #ef4444;
  background: #fef2f2;
  color: #b91c1c;
}
.ai-workspace button:disabled,
.ai-dialog button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.ai-workspace button:focus-visible,
.ai-dialog button:focus-visible,
.ai-workspace summary:focus-visible {
  outline: 2px solid var(--chat-green);
  outline-offset: 2px;
}
.ai-input {
  width: 100%;
  min-width: 0;
  max-width: 100%;
  border: 1px solid var(--chat-border);
  border-radius: 6px;
  padding: 7px 10px;
  background: #ffffff;
  color: #1e293b;
  font: inherit;
  font-size: 12px;
  line-height: 20px;
  outline: none;
  accent-color: var(--chat-green);
  transition: border-color .16s, background-color .16s, box-shadow .16s;
}
.ai-input:focus {
  border-color: var(--chat-green);
  box-shadow: 0 0 0 2px rgba(0, 139, 75, 0.08);
}
.ai-input:disabled {
  color: #64748b;
  background: #f8fafc;
}
.icon-button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: none;
  width: 28px;
  height: 28px;
  padding: 0;
  border: 1px solid transparent;
  border-radius: 5px;
  background: transparent;
  color: #64748b;
}
.text-button {
  padding: 2px 0;
  border: 0;
  background: transparent;
  color: var(--chat-green);
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}
.text-button:enabled:hover {
  color: var(--chat-hover);
  text-decoration: underline;
}
.danger-text,
.error-text {
  color: #dc2626;
  overflow-wrap: anywhere;
}
.danger-text:enabled:hover {
  color: #b91c1c;
  border-color: #fecaca;
  background: #fef2f2;
}
.muted,
.empty-note {
  color: #64748b;
  font-size: 12px;
}
.empty-note {
  padding: 14px 8px;
  text-align: center;
}
.history-top {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
  padding: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.new-chat {
  width: 100%;
  padding: 8px 12px;
  font-weight: 600;
}
.search-row {
  display: flex;
  gap: 4px;
  align-items: center;
  min-width: 0;
}
.search-row .ai-input {
  flex: 1;
  background: #fff;
  padding-right: 28px;
}
.history-search {
  position: relative;
  flex: 1;
  min-width: 0;
}
.search-clear {
  position: absolute;
  right: 3px;
  top: 4px;
}
.history-group h2 {
  margin: 12px 10px 6px;
  color: #6c8074;
  font-size: 11px;
  font-weight: 600;
}
.history-group:first-of-type h2 {
  margin-top: 2px;
}
.history-list {
  flex: 1;
  min-height: 0;
  min-width: 0;
  padding: 10px;
  overflow-y: auto;
  overflow-anchor: none;
}
.history-item {
  position: relative;
  min-width: 0;
  margin-bottom: 5px;
  border: 1px solid transparent;
  border-radius: 9px;
  transition: background-color .16s, border-color .16s, box-shadow .16s;
}
.history-item:hover,
.history-item:focus-within {
  background: var(--chat-tint);
}
.history-item.is-running {
  border-color: #d7f3e2;
}
.history-item.selected {
  border-color: #ccebd7;
  background: var(--chat-soft);
  box-shadow: inset 3px 0 var(--chat-green), 0 2px 6px rgba(0, 100, 51, .04);
}
.history-open {
  display: flex;
  flex-direction: column;
  gap: 2px;
  width: 100%;
  padding: 10px 12px;
  border: 0;
  background: transparent;
  color: #64748b;
  text-align: left;
  font-size: 11px;
  overflow-wrap: anywhere;
}
.history-open strong {
  display: block;
  max-width: 100%;
  overflow: hidden;
  color: #1e293b;
  font-size: 12px;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.history-item.selected .history-open strong {
  color: var(--chat-hover);
}
.history-open .pinned-star {
  margin-right: 4px;
  vertical-align: -1px;
}
.history-item .pinned-star {
  color: #008b4b;
  font-size: 14px;
}

.history-agent {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  align-self: flex-start;
  max-width: 100%;
  min-width: 0;
  min-height: 18px;
  gap: 3px 5px;
}
.history-agent-name {
  min-width: 0;
  flex: 1 1 36px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.history-status {
  display: inline-flex;
  align-items: center;
  flex: none;
  gap: 4px;
  padding: 0 6px;
  border: 1px solid #bbf7d0;
  border-radius: 999px;
  font-size: 10px;
  font-weight: 500;
  line-height: 16px;
  white-space: nowrap;
}
.history-status.running {
  background: #ecfdf5;
  color: #00763f;
}
.status-pulse {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #008b4b;
  animation: ai-status-pulse 1.6s ease-in-out infinite;
}
@keyframes ai-status-pulse {
  0%, 100% { opacity: .5; transform: scale(.8); }
  50% { opacity: 1; transform: scale(1); }
}
.history-status.done {
  background: #f0fdf4;
  color: #008b4b;
}
.history-status.draft {
  border-color: #dce7df;
  background: #f2f6f3;
  color: #597362;
}
.history-status.pending {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}
.history-status.failed {
  background: #fef2f2;
  border-color: #fecaca;
  color: #dc2626;
}

.history-agent .level-badge {
  padding-inline: 5px;
  line-height: 16px;
  font-size: 10px;
}
.history-actions {
  --action-bg: #edf7f0;
  position: absolute;
  right: 0;
  top: 0;
  bottom: 0;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 3px;
  padding: 0 5px 0 20px;
  border-radius: 0 8px 8px 0;
  background: linear-gradient(to right, transparent, var(--action-bg) 20px);
  opacity: 0;
  pointer-events: none;
  transition: opacity .16s;
}
.history-item.selected .history-actions {
  --action-bg: #f0fdf4;
}
.history-item:hover .history-actions,
.history-item:focus-within .history-actions {
  opacity: 1;
}
.history-item:hover .history-actions button,
.history-item:focus-within .history-actions button {
  pointer-events: auto;
}
@media (hover: hover) {
  .history-item:hover .history-agent,
  .history-item:focus-within .history-agent {
    max-width: calc(100% - 88px);
  }
  .history-item:hover .history-agent-name,
  .history-item:focus-within .history-agent-name {
    flex-basis: 12px;
  }
}
.inline-rename {
  padding: 8px;
}
.inline-rename small {
  display: block;
  margin-top: 4px;
  color: #809087;
  font-size: 10px;
}
.history-foot ::v-deep .el-pagination.is-background.el-pagination--small .el-pager li,
.history-foot ::v-deep .el-pagination.is-background.el-pagination--small button {
  margin-inline: 1px;
  padding-inline: 2px;
}
.history-foot {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 10px;
  border-top: 1px solid #f1f5f9;
  background: #fafdfb;
  font-size: 11px;
  color: #64748b;
}
.chat-topbar,
.topbar-identity,
.topbar-actions,
.input-toolbar,
.input-tools,
.send-actions,
.action-group,
.message-actions,
.branch-controls,
.draft-heading,
.draft-footer,
.dialog-pager {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.chat-topbar {
  flex: none;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 8px 12px;
  padding: 12px 16px;
  position: relative;
  border-bottom: 1px solid var(--chat-border);
  background: linear-gradient(180deg, #fff, #fcfefc);
  box-shadow: 0 3px 12px rgba(22, 62, 40, .035);
}
.topbar-identity,
.topbar-actions {
  /* 模型与操作区按整组换行，避免历史面板展开时先压扁型号或挤掉数量徽标。 */
  flex: 0 0 auto;
  max-width: 100%;
  flex-wrap: wrap;
}
.topbar-actions .ai-button,
.input-tools .ai-button {
  flex: none;
}
.topbar-actions {
  gap: 6px;
  margin-left: auto;
  justify-content: flex-end;
}
.topbar-actions .ai-button {
  padding-inline: 9px;
}
.ai-button.kb-entry {
  border-color: var(--chat-green-border);
  background: var(--chat-soft);
  color: var(--chat-green);
  font-weight: 600;
}
.memory-reminder {
  flex: none;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--chat-green);
  box-shadow: 0 0 0 2px rgba(0, 139, 75, .12);
}
.kb-count-chip {
  padding: 1px 6px;
  border-radius: 999px;
  background: var(--chat-green);
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  line-height: 16px;
  font-variant-numeric: tabular-nums;
}
.kb-count-chip.token-count {
  color: var(--chat-hover);
  background: var(--chat-tint);
}
.agent-title {
  min-width: 0;
  font-size: 14px;
  overflow-wrap: anywhere;
}
.level-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex: none;
  padding: 0 8px;
  border: 1px solid var(--chat-green-border);
  border-radius: 12px;
  background: var(--chat-soft);
  color: var(--chat-hover);
  font-size: 11px;
  line-height: 20px;
  white-space: nowrap;
}
.level-badge.unavailable,
.context-chip.unavailable,
.level-badge.l3,
.context-chip.l3,
.agent-pill.l3,
.welcome.l3 .capability-pills > span,
.welcome.l3 .welcome-avatar {
  border: 1px solid var(--chat-amber-border);
  background: var(--chat-amber-bg);
  color: var(--chat-amber);
}

.level-badge.l3 {
  font-weight: 600;
}

.vision-mini {
  display: inline-block;
  flex: none;
  padding: 0 5px;
  border: 1px solid var(--chat-green-border);
  border-radius: 4px;
  background: var(--chat-soft);
  color: var(--chat-hover);
  font-size: 11px;
  font-weight: 600;
  line-height: 17px;
  white-space: nowrap;
}
.model-picker {
  display: flex;
  align-items: center;
  gap: 8px;
  width: auto;
  min-width: 0;
  max-width: min(100%, 360px);
  padding: 7px 12px;
  border: 1px solid #dce7e0;
  border-radius: 20px;
  background: #f8fbf9;
  color: #334b3f;
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}
.model-picker:hover:not(:disabled),
.model-picker[aria-expanded="true"] {
  border-color: var(--chat-green);
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.07);
}
.provider-name,
.model-name {
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: normal;
}
.model-picker > i {
  flex: none;
  color: var(--chat-green);
  font-size: 10px;
  pointer-events: none;
  transition: transform .22s var(--chat-ease);
}
.model-picker[aria-expanded="true"] > i {
  transform: rotate(180deg);
}
.model-divider {
  flex: none;
  color: #c3d0c8;
}
.model-panel {
  position: fixed;
  z-index: 2200;
  display: flex;
  flex-direction: column;
  max-width: calc(100vw - 32px);
  min-width: 0;
  overflow: hidden;
  border: 1px solid #dde9e1;
  border-radius: 16px;
  background: #ffffff;
  box-shadow: var(--chat-popover-shadow);
}
.model-panel-columns {
  display: grid;
  grid-template-columns: minmax(0, 0.85fr) minmax(0, 1.4fr);
  min-height: 0;
  min-width: 0;
  flex: 1;
}
.provider-list,
.model-list {
  min-width: 0;
  min-height: 0;
  overflow-y: auto;
  padding: 12px 8px;
  overscroll-behavior: contain;
}
.provider-list {
  border-right: 1px solid #edf2ee;
  background: #f9fbfa;
}
.panel-label {
  display: block;
  margin: 0 8px 8px;
  color: #85948b;
  font-size: 11px;
}
.provider-list button,
.model-list button {
  display: flex;
  gap: 7px;
  width: 100%;
  min-width: 0;
  margin-bottom: 4px;
  padding: 10px;
  border: 1px solid transparent;
  border-radius: 10px;
  background: transparent;
  color: #33483c;
  font: inherit;
  font-size: 12px;
  text-align: left;
  cursor: pointer;
  overflow-wrap: anywhere;
}
.provider-list button {
  flex-direction: column;
  gap: 3px;
}
.provider-list button > span {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
}
.model-list button {
  align-items: center;
}
.model-list button > span {
  flex: 1;
  min-width: 0;
}
.model-list strong,
.model-list button > span > small {
  display: block;
}
.model-list strong {
  font-size: 12px;
  font-weight: 600;
}
.provider-list small,
.model-list small {
  color: #849289;
  font-size: 10px;
}
.model-list button > i {
  flex: none;
  color: var(--chat-green);
  font-weight: 700;
}
.quota-chips,
.account-usage {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  min-width: 0;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}
.quota-chips {
  margin-top: 4px;
}
.quota-chips small {
  font-size: 11px;
  color: var(--chat-hover);
  background: var(--chat-tint);
  padding: 2px 7px;
  border-radius: 8px;
}
.account-usage {
  flex: none;
  gap: 4px 16px;
  justify-content: space-between;
  padding: 10px 14px;
  font-size: 12px;
  color: #475569;
  background: var(--chat-soft);
  border-top: 1px solid var(--chat-border);
}
.account-usage strong {
  margin-right: 3px;
  font-weight: 600;
}
.account-usage .full,
.quota-chips small.full {
  color: var(--chat-amber);
  background: var(--chat-amber-bg);
}
.provider-list button.selected,
.model-list button.selected,
.model-list button:hover,
.provider-list button:hover {
  background: var(--chat-tint);
  color: #006c3c;
}
.model-list button:hover,
.provider-list button:hover,
.model-list button:focus-visible,
.provider-list button:focus-visible {
  transform: translateX(2px);
}
.provider-list button.selected,
.model-list button.selected {
  border-color: #cde9d7;
  box-shadow: inset 0 0 12px rgba(0, 139, 75, .045), 0 2px 6px rgba(0, 103, 54, .055);
}
.default-badge {
  flex: none;
  padding: 0 5px;
  border-radius: 5px;
  background: #e4f1e8;
  color: #4c7d60 !important;
  font-weight: 400;
}
.model-panel-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex: none;
  gap: 8px;
  padding: 8px 14px;
  border-top: 1px solid #edf2ee;
  color: #8a9690;
  font-size: 11px;
}
.model-panel-foot .text-button {
  white-space: normal;
  font-size: 11px;
}
/* 关联业务、附件和异常提示同时存在时保留消息阅读区，超高内容可纵向滚动到发送栏。 */
.chat-shell.cost-mode {
  overflow-y: auto;
}

.cost-mode .stream-area {
  min-height: 120px;
}

.l3-banner {
  display: flex;
  align-items: baseline;
  flex: none;
  gap: 8px;
  min-width: 0;
  padding: 8px 16px;
  border-bottom: 1px solid var(--chat-amber-border);
  background: var(--chat-amber-bg);
  color: var(--chat-amber);
  font-size: 12px;
  line-height: 1.65;
}

.l3-banner i {
  flex: none;
  font-size: 14px;
}

.l3-banner span {
  min-width: 0;
  overflow-wrap: anywhere;
  text-wrap: balance;
}

.context-banner,
.configuration-notice,
.notice {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 4px 12px;
  flex: none;
  min-width: 0;
  padding: 8px 18px;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.context-banner {
  border-bottom: 1px solid var(--chat-green-border);
  background: var(--chat-soft);
  color: #065f46;
  font-size: 12.5px;
}
.context-banner > span {
  min-width: 0;
  flex: 1 1 180px;
  max-height: 12vh;
  overflow-y: auto;
}
.context-banner button,
.notice button {
  flex: none;
}
.compression-status {
  display: inline-flex;
  align-self: center;
  align-items: center;
  flex: none;
  gap: 6px;
  max-width: calc(100% - 32px);
  min-width: 0;
  margin-top: 8px;
  padding: 3px 12px;
  border-radius: 16px;
  background: #f1f7f4;
  color: #466556;
  font-size: 12px;
  line-height: 18px;
}
.compression-status i {
  flex: none;
  color: var(--chat-green);
}
.configuration-notice {
  border-bottom: 1px solid #fde68a;
  background: #fffbeb;
  color: #92400e;
}
.configuration-notice > span,
.level-badge.unavailable {
  min-width: 0;
  overflow-wrap: anywhere;
}
.notice {
  border-bottom: 1px solid var(--chat-border);
  background: #fff8f4;
}
.notice > span {
  flex: 1;
  min-width: 0;
}
.capsule-toast {
  position: fixed;
  z-index: 3500;
  top: 88px;
  left: 50%;
  display: flex;
  align-items: center;
  gap: 9px;
  max-width: min(560px, calc(100vw - 32px));
  padding: 11px 20px;
  transform: translateX(-50%);
  border: 1px solid #dcebe1;
  border-radius: 28px;
  background: #ffffff;
  color: #256042;
  box-shadow: 0 8px 32px rgba(18, 52, 34, 0.15);
  font-size: 12px;
  overflow-wrap: anywhere;
  pointer-events: none;
}
.capsule-toast > i {
  flex: none;
  color: var(--chat-green);
  font-size: 17px;
}
.toast-enter-active,
.toast-leave-active,
.popover-scale-enter-active,
.welcome-fade-enter-active {
  transition: opacity .18s, transform .24s var(--chat-ease);
}
.popover-scale-leave-active,
.welcome-fade-leave-active,
.chip-pop-leave-active {
  pointer-events: none;
  transition: opacity .13s, transform .14s ease-in;
}
.popover-scale-enter,
.popover-scale-leave-to {
  opacity: 0;
  transform: scale(.96);
}
.welcome-fade-enter {
  opacity: 0;
  transform: translateY(6px);
}
.welcome-fade-leave-to {
  opacity: 0;
  transform: translateY(-3px);
}
.fade-enter-active,
.fade-leave-active {
  transition: opacity .16s;
}
.fade-enter,
.fade-leave-to {
  opacity: 0;
}
.chip-pop-enter-active,
.chip-pop-move {
  transition: opacity .14s, transform .22s var(--chat-spring);
}
.chip-pop-enter,
.chip-pop-leave-to {
  opacity: 0;
  transform: scale(.92) translateY(3px);
}
.send-slot {
  display: grid;
  flex: none;
  width: 36px;
  height: 36px;
}
.send-slot .send-button.send-switch-enter,
.send-slot .send-button.send-switch-leave-to {
  transform: scale(.76);
  opacity: 0;
}
.send-switch-leave-active,
.float-leave-active {
  pointer-events: none;
}
.toast-enter,
.toast-leave-to {
  opacity: 0;
  transform: translate(-50%, -8px);
}
.float-enter,
.float-leave-to {
  opacity: 0;
  transform: translateY(8px);
}
/* 同一束高光扫过每行，避免给每个占位条分别创建动画。 */
.skeleton {
  position: relative;
  overflow: hidden;
  border-radius: 9px;
}
.skeleton::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(105deg, transparent 15%, rgba(0, 139, 75, .05) 38%,
    rgba(255, 255, 255, .88) 52%, transparent 80%);
  animation: chat-shimmer 1.4s ease-in-out infinite;
}
@keyframes chat-shimmer {
  from {
    transform: translateX(-100%);
  }
  to {
    transform: translateX(100%);
  }
}
.skeleton > span {
  display: block;
  height: 11px;
  border-radius: 8px;
  background: #e5f1ea;
}
.history-skeleton {
  margin-bottom: 6px;
  padding: 13px 12px;
  background: #f6faf7;
  border: 1px solid #edf5ef;
}
.history-skeleton > span:first-child {
  width: 76%;
  background: #dceee3;
}
.history-skeleton:nth-child(even) > span:first-child {
  width: 61%;
}
.history-skeleton > span + span {
  width: 42%;
  height: 9px;
  margin-top: 9px;
}
.table-skeleton {
  display: grid;
  grid-template-columns: 2fr 1.4fr repeat(3, .7fr) 1fr;
  align-items: center;
  gap: 4%;
  min-height: 25px;
}
.audit-table .table-skeleton {
  grid-template-columns: 1fr .9fr 1.3fr .5fr 1.3fr 1fr .7fr .8fr .8fr;
  min-height: 38px;
  gap: 3%;
}
.table-skeleton span:first-child {
  background: #dceee3;
}
.stream-skeleton {
  position: absolute;
  inset: 0;
  max-width: 908px;
  margin: 0 auto;
  padding: 28px 24px;
  overflow: hidden;
}
.question-skeleton {
  width: 38%;
  padding: 16px 18px;
  margin: 0 0 32px auto;
  background: var(--chat-tint);
  border-radius: 18px 5px 18px 18px;
}
.question-skeleton > span {
  background: #cbe7d6;
}
.answer-skeleton {
  width: 84%;
  padding: 4px 0 4px 44px;
}
.answer-skeleton::before {
  content: "";
  position: absolute;
  left: 0;
  top: 0;
  width: 32px;
  height: 32px;
  background: #d3ecdd;
  border-radius: 9px;
}
.answer-skeleton > span:first-child {
  width: 26%;
  margin-bottom: 20px;
  background: #dceee3;
}
.answer-skeleton > span + span {
  margin-top: 13px;
}
.answer-skeleton > span:last-child {
  width: 64%;
}
.stream-area {
  position: relative;
  display: flex;
  flex: 1;
  min-height: 120px;
  min-width: 0;
}
.chat-stream {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 24px;
  min-height: 0;
  min-width: 0;
  padding: 20px 24px;
  overflow-y: auto;
  overflow-x: hidden;
  overscroll-behavior: contain;
  background: #ffffff;
  scrollbar-gutter: stable;
}
/* 保留原消息滚动容器，切换失败时恢复先前的阅读位置与折叠状态。 */
.chat-stream.is-loading {
  visibility: hidden;
}
.scroll-bottom {
  position: absolute;
  right: 24px;
  bottom: 16px;
  z-index: 5;
  display: grid;
  place-items: center;
  width: 38px;
  height: 38px;
  border: 1px solid #e1e9e4;
  border-radius: 50%;
  background: #ffffff;
  color: #42614f;
  box-shadow: 0 4px 16px rgba(18, 52, 34, 0.14);
  font-size: 18px;
  cursor: pointer;
}
.scroll-bottom:hover {
  color: var(--chat-green);
  background: var(--chat-soft);
  border-color: #b3d8c1;
  transform: translateY(-2px);
  box-shadow: 0 6px 18px rgba(0, 112, 60, .18);
}
.load-earlier {
  flex: none;
  align-self: center;
}
.welcome {
  flex: none;
  width: 100%;
  max-width: 640px;
  min-width: 0;
  margin: auto;
  padding: 12px 8px;
  text-align: center;
}
.welcome h1 {
  margin: 12px 0 6px;
  font-size: 23px;
  line-height: 1.4;
  font-weight: 600;
  letter-spacing: 0.5px;
  overflow-wrap: anywhere;
}
.welcome p {
  max-width: 480px;
  margin: 0 auto 14px;
  color: #64748b;
  line-height: 1.8;
  overflow-wrap: anywhere;
}
.welcome-capabilities {
  margin: 0 0 18px;
  color: #65796c;
  font-size: 11px;
}
.capability-label {
  display: block;
  margin-bottom: 9px;
}
.capability-pills {
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: 6px;
}
.capability-pills > span {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 100%;
  padding: 4px 9px;
  border: 1px solid #e2eee6;
  border-radius: 16px;
  background: #f5faf7;
  color: #467058;
  overflow-wrap: anywhere;
  transition: var(--chat-control);
}
.capability-pills > span:hover {
  border-color: #c7ead5;
  color: var(--chat-hover);
  background: var(--chat-soft);
}
.quick-prompts {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
  min-width: 0;
}
.prompt-pill {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  min-width: 0;
  max-width: 100%;
  padding: 13px 14px;
  border: 1px solid #e6ece9;
  border-radius: 12px;
  background: #ffffff;
  color: #475569;
  font-size: 13px;
  line-height: 1.7;
  text-align: left;
  overflow-wrap: anywhere;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.025);
  animation: chat-rise .3s var(--chat-ease) backwards;
}
.prompt-pill:nth-child(2) {
  animation-delay: .045s;
}
.prompt-pill:nth-child(3) {
  animation-delay: .09s;
}
.prompt-pill:nth-child(4) {
  animation-delay: .135s;
}
.prompt-pill:not(:disabled):hover {
  transform: translateY(-2px);
  border-color: #b5dec5;
  box-shadow: 0 5px 16px rgba(0, 139, 75, 0.07);
}
.prompt-pill > span {
  flex: 1;
  min-width: 0;
}
.prompt-icon,
.prompt-arrow {
  transition: transform .22s var(--chat-ease), color .16s;
}
.prompt-pill:enabled:hover .prompt-icon {
  transform: scale(1.12);
}
.prompt-pill:enabled:hover .prompt-arrow {
  transform: translate(2px, -2px);
  color: var(--chat-green);
}
.prompt-icon {
  flex: none;
  margin-top: 3px;
  color: var(--chat-green);
  font-size: 17px;
}
.prompt-arrow {
  flex: none;
  align-self: flex-start;
  margin-top: 4px;
  color: #8da297;
  font-size: 12px;
}
@keyframes chat-rise {
  from {
    opacity: 0;
    transform: translateY(6px);
  }
}
.message-row {
  /* 只在稳定的消息节点首次挂载时播放，结束后不保留影响 fixed 接力菜单定位的 transform。 */
  animation: chat-rise .22s var(--chat-ease);
  display: flex;
  gap: 10px;
  align-items: flex-start;
  flex: none;
  width: 100%;
  max-width: 860px;
  min-width: 0;
  margin: 0 auto;
}
.message-row.user {
  flex-direction: row-reverse;
}
.avatar {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: none;
  width: 32px;
  height: 32px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 700;
}
.avatar.assistant {
  background: linear-gradient(135deg, var(--chat-green) 0%, #059669 100%);
  color: #ffffff;
}
.avatar.user {
  background: var(--chat-border);
  color: #334155;
}
.welcome-avatar {
  position: relative;
  width: 52px;
  height: 52px;
  margin: 0 auto;
  border-radius: 16px;
  box-shadow: 0 6px 18px rgba(0, 139, 75, .16);
  font-size: 23px;
  transition: transform .28s var(--chat-spring);
}
.welcome-avatar::before {
  content: "";
  position: absolute;
  inset: -5px;
  border-radius: 21px;
  box-shadow: 0 0 0 4px rgba(0, 139, 75, .055), 0 0 24px rgba(0, 139, 75, .15);
  pointer-events: none;
  animation: chat-glow 3.4s ease-in-out infinite;
}
@keyframes chat-glow {
  0%, 100% {
    opacity: .4;
    transform: scale(.94);
  }
  50% {
    opacity: 1;
    transform: scale(1.03);
  }
}
.welcome-avatar:hover {
  transform: translateY(-2px) scale(1.06);
}

.welcome.l3 {
  max-width: 760px;
}

.welcome.l3 .welcome-avatar {
  box-shadow: 0 4px 12px rgba(146, 64, 14, .09);
}

.welcome.l3 .welcome-avatar::before {
  display: none;
}

.welcome.l3 .capability-label {
  color: var(--chat-amber);
  font-weight: 600;
}
.bubble-wrap {
  display: flex;
  flex-direction: column;
  gap: 7px;
  min-width: 0;
  max-width: calc(100% - 42px);
}
.message-row.assistant .bubble-wrap {
  flex: 1;
}
.message-row.user .bubble-wrap {
  align-items: flex-end;
  max-width: min(78%, calc(100% - 42px));
}
.message-row.user.editing .bubble-wrap {
  width: 100%;
  max-width: calc(100% - 42px);
}
.message-row.user.editing .bubble {
  background: #f6faf7;
  color: #334b3f;
  border: 1px solid #d6e8dd;
  box-shadow: none;
}
.message-editor textarea {
  resize: vertical;
  min-height: 110px;
  max-height: 300px;
  font-size: 14px;
  line-height: 1.7;
}
.edit-actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
}
.model-badge {
  padding: 1px 7px;
  border-radius: 8px;
  background: #f3f6f4;
  color: #849189;
  font-size: 10px;
}
.bubble-meta {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  min-width: 0;
  color: #64748b;
  font-size: 11px;
  overflow-wrap: anywhere;
}
.bubble {
  min-width: 0;
  max-width: 100%;
  width: 100%;
  padding: 2px 0;
  border: 0;
  background: transparent;
  line-height: 1.8;
  overflow-wrap: anywhere;
}
.user .bubble {
  padding: 12px 18px;
  border-color: transparent;
  border-radius: 18px 5px 18px 18px;
  background: linear-gradient(135deg, var(--chat-green) 0%, #059669 100%);
  color: #ffffff;
  box-shadow: 0 3px 10px rgba(0, 139, 75, 0.1);
}
.connecting {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  padding: 9px 0;
  color: #6b8c78;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.initial-connection {
  width: 100%;
  max-width: 860px;
  margin: 0 auto;
}
.breathing-dots {
  display: inline-flex;
  gap: 5px;
  flex: none;
}
.breathing-dots i {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: #4b9c6d;
  animation: ai-breathe 1.4s ease-in-out infinite;
}
.breathing-dots i:nth-child(2) {
  animation-delay: 0.18s;
}
.breathing-dots i:nth-child(3) {
  animation-delay: 0.36s;
}
@keyframes ai-breathe {
  0%, 70%, 100% {
    opacity: 0.35;
    transform: translateY(0);
  }
  35% {
    opacity: 1;
    transform: translateY(-3px);
  }
}
.user-content,
.reasoning > div {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.attachment-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
}
.attachment-pill {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-width: 0;
  max-width: 100%;
  padding: 3px 8px;
  border: 1px solid rgba(255, 255, 255, 0.35);
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.16);
  font-size: 12px;
  overflow-wrap: anywhere;
}
.attachment-link {
  min-width: 0;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: left;
  text-decoration: underline;
  text-underline-offset: 3px;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.attachment-link::after {
  content: '';
  position: absolute;
  inset: 0;
  border-radius: 6px;
}
.attachment-link:hover::after,
.attachment-link:focus-visible::after {
  background: rgba(255, 255, 255, .13);
  box-shadow: inset 0 0 0 1px currentColor;
}
.attachment-cleaned {
  flex: none;
  font-size: 11px;
  opacity: .85;
  white-space: nowrap;
}
.attachment-pill > span,
.archive-entry > span {
  min-width: 0;
  overflow-wrap: anywhere;
}
.attachment-pill .archive-count,
.pdf-info,
.archive-size {
  flex: none;
  white-space: nowrap;
}
.attachment-pill .archive-count {
  border-left: 1px solid rgba(255, 255, 255, .45);
  padding-left: 6px;
}
.reasoning {
  min-width: 0;
  margin-bottom: 10px;
  border: 1px solid var(--chat-border);
  border-radius: 10px;
  background: #fafcfb;
  color: #596d60;
  font-size: 12px;
}
.reasoning > div {
  padding: 8px 12px 12px;
  border-top: 1px solid var(--chat-border);
  max-height: 260px;
  overflow-y: auto;
}
.tool-traces {
  width: fit-content;
  max-width: 100%;
  min-width: 0;
  margin-bottom: 14px;
  font-size: 12px;
}
.reasoning-toggle {
  width: 100%;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
}
.chat-stream summary,
.reasoning-toggle {
  display: flex;
  align-items: center;
  gap: 7px;
  padding: 7px 10px;
  border-radius: 9px;
  color: var(--chat-hover);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  list-style: none;
  transition: var(--chat-control);
}
.chat-stream summary:hover,
.reasoning-toggle:hover {
  background: var(--chat-tint);
}
.chat-stream summary::-webkit-details-marker {
  display: none;
}
.chat-stream summary > i {
  flex: none;
}
.chat-stream summary > .el-icon-arrow-down,
.reasoning-toggle > .el-icon-arrow-down {
  margin-left: auto;
  font-size: 11px;
  transition: transform .2s var(--chat-ease);
}
.chat-stream details[open] > summary > .el-icon-arrow-down,
.reasoning-toggle[aria-expanded="true"] > .el-icon-arrow-down {
  transform: rotate(180deg);
}
.tool-traces summary {
  width: fit-content;
  max-width: 100%;
  padding: 4px 10px;
  border: 1px solid #d6ebdf;
  border-radius: 20px;
  background: #f0f9f3;
}
.tool-traces summary > span {
  min-width: 0;
}
.tool-timeline {
  margin: 12px 0 4px 10px;
  padding-left: 14px;
  border-left: 1px solid #d6ebdf;
}
.tool-step {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  padding: 0 0 12px;
  color: #64748b;
  overflow-wrap: anywhere;
}
.tool-step:last-child {
  padding-bottom: 0;
}
.tool-step::before {
  content: '';
  position: absolute;
  top: 7px;
  left: -18px;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #72b28e;
}
.tool-step strong {
  color: #334155;
  font-weight: 500;
}
.tool-step.error-text,
.tool-step.error-text strong {
  color: #b45309;
}
.tool-step.error-text::before {
  background: #d59a39;
}
.green-spinner {
  display: inline-block;
  flex: none;
  width: 13px;
  height: 13px;
  margin-right: 5px;
  border: 2px solid var(--chat-green-border);
  border-top-color: var(--chat-green);
  border-radius: 50%;
  vertical-align: -2px;
  animation: ai-spin 0.8s linear infinite;
}
@keyframes ai-spin {
  to {
    transform: rotate(360deg);
  }
}
.stream-cursor {
  display: inline-block;
  width: 6px;
  height: 15px;
  margin-left: 3px;
  background: var(--chat-green);
  vertical-align: -2px;
  animation: ai-blink 1s step-end infinite;
}
.intent-suggestion-bar,
.intent-suggestion-bar * {
  box-sizing: border-box;
  min-width: 0;
  max-width: 100%;
  overflow-wrap: anywhere;
}
.intent-suggestion-bar {
  margin-top: 10px;
  padding: 10px 12px;
  border: 1px solid var(--chat-green-border);
  border-radius: 10px;
  background: #f0fdf4;
  color: #475569;
  font-size: 12px;
  line-height: 1.6;
}
.intent-heading,
.intent-action-list {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 10px;
}
.intent-heading strong,
.intent-action {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--chat-green);
}
.intent-heading strong {
  font-size: 13px;
}
.intent-heading > span {
  flex: 1 1 220px;
}
.intent-suggestion-bar i {
  flex: none;
  font-size: 14px;
}
.intent-action-list {
  gap: 8px;
  margin-top: 8px;
}
.intent-action {
  padding: 5px 12px;
  border: 1px solid var(--chat-green-border);
  border-radius: 20px;
  background: #fff;
  font: inherit;
  font-weight: 600;
  white-space: normal;
  cursor: pointer;
}
.intent-action:enabled:hover {
  background: var(--chat-green);
  border-color: var(--chat-green);
  color: #fff;
}
.proposal-progress,
.continuation-notice {
  display: flex;
  align-items: center;
  min-width: 0;
  max-width: 100%;
  gap: 6px;
  margin-top: 10px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--chat-soft);
  color: var(--chat-hover);
  font-size: 12px;
  line-height: 1.6;
}
.proposal-progress > span,
.continuation-notice > span {
  min-width: 0;
  overflow-wrap: anywhere;
}
.continuation-notice {
  flex-wrap: wrap;
  justify-content: space-between;
  color: #475569;
}
.continuation-notice .ai-button {
  flex: none;
  padding: 4px 12px;
}
@keyframes ai-blink {
  50% {
    opacity: 0;
  }
}
.message-actions {
  justify-content: space-between;
  flex-wrap: wrap;
  width: 100%;
  margin-top: 3px;
  padding-top: 4px;
  opacity: 0.42;
  transition: opacity 0.18s;
}
.message-actions.show-feedback,
.message-row:hover .message-actions,
.message-row:focus-within .message-actions,
.message-row.last-assistant .message-actions,
.message-row.user .message-actions {
  opacity: 1;
}
.user .message-actions {
  justify-content: flex-end;
}
.user .message-actions .action-group {
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.18s;
}
.user .message-actions.show-feedback .action-group,
.user:hover .message-actions .action-group,
.user:focus-within .message-actions .action-group {
  opacity: 1;
  pointer-events: auto;
}
.message-actions .text-button {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: #7b8797;
  font-size: 11px;
  white-space: nowrap;
  text-align: left;
}
.message-actions .text-button:not(:disabled):hover {
  color: var(--chat-green);
  text-decoration: none;
}
.message-actions .copy-message {
  justify-content: center;
  min-width: 78px;
  padding: 3px 7px;
  border-radius: 7px;
}
.user .message-actions .copy-message {
  min-width: 68px;
}
.message-actions .copy-message.is-copied,
.message-actions .copy-message.is-copied:hover,
.markdown-body ::v-deep button.is-copied,
.markdown-body ::v-deep button.is-copied:hover {
  color: var(--chat-hover);
  background: #e3f7eb;
  box-shadow: inset 0 0 0 1px #c3ebd3;
}
.copy-message.is-copied:not(:active),
.markdown-body ::v-deep button.is-copied:not(:active) {
  transform: scale(1.025);
}
.message-actions .text-button > i {
  flex: none;
  font-size: 14px;
}
.handoff-picker {
  position: relative;
  min-width: 0;
  max-width: 100%;
}
.handoff-options {
  position: fixed;
  z-index: 2200;
  width: 240px;
  max-width: calc(100vw - 32px);
  max-height: 240px;
  overflow-y: auto;
  padding: 6px;
  border: 1px solid #d6ebdf;
  border-radius: 10px;
  background: #ffffff;
  box-shadow: var(--chat-popover-shadow);
}
.handoff-heading {
  display: block;
  padding: 5px 8px;
  color: #64748b;
  font-size: 11px;
}
.action-group {
  flex-wrap: wrap;
  gap: 12px;
}
.branch-controls {
  flex: none;
  color: #64748b;
  font-size: 12px;
}
.agent-draft-card {
  min-width: 0;
  margin-top: 12px;
  padding: 12px 14px;
  border: 1px solid var(--chat-green-border);
  border-radius: 8px;
  background: var(--chat-soft);
}
.draft-heading,
.draft-footer {
  justify-content: space-between;
  flex-wrap: wrap;
}
.draft-heading strong {
  color: var(--chat-hover);
}
.agent-draft-card h3 {
  margin: 8px 0 4px;
  font-size: 15px;
}
.agent-draft-card p {
  margin: 5px 0 10px;
}
.draft-tools {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
  font-size: 12px;
}
.draft-warning {
  margin: 10px 0;
  padding: 8px 10px;
  border: 1px solid #fde68a;
  border-radius: 6px;
  background: #fffbeb;
  color: #92400e;
  font-size: 12px;
}
.draft-warning ul {
  margin: 4px 0 0;
  padding-left: 20px;
}
.draft-instructions {
  margin-top: 10px;
}
.draft-instructions summary {
  border: 1px solid #d6ebdf;
  background: rgba(255, 255, 255, .72);
}
.draft-instructions[open] summary {
  margin-bottom: 8px;
}
.prompt-editor {
  resize: vertical;
  min-height: 100px;
  max-height: 320px;
}
.draft-footer {
  gap: 10px;
  padding-top: 10px;
  margin-top: 10px;
  border-top: 1px solid var(--chat-green-border);
}
.draft-footer label {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
  font-size: 12px;
}
.scope-field {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  font-size: 12px;
}
.segmented {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 3px;
  min-width: 0;
  max-width: 100%;
  padding: 3px;
  border: 1px solid #e0eae3;
  border-radius: 10px;
  background: #f7faf8;
}
.segmented button {
  min-width: 0;
  padding: 5px 10px;
  border: 1px solid transparent;
  border-radius: 7px;
  background: transparent;
  color: #6b7c71;
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}
.segmented button:enabled:hover {
  background: #edf5f0;
  color: var(--chat-hover);
}
.segmented button.selected,
.segmented button.selected:hover {
  color: #006c3c;
  font-weight: 600;
  border-color: #cde6d6;
  background: #eaf5ee;
  box-shadow: 0 1px 3px rgba(0, 94, 49, .1), 0 1px 1px rgba(0, 94, 49, .05);
}
.composer-area {
  min-width: 0;
  flex: none;
  padding: 12px 24px 18px;
  background: linear-gradient(180deg, #ffffff 0%, #fafcfb 100%);
}
.composer-inner {
  position: relative;
  max-width: 860px;
  min-width: 0;
  margin: 0 auto;
}
.agent-tag-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  max-height: 92px;
  min-width: 0;
  margin-bottom: 10px;
  padding: 3px 2px 5px;
  overflow-y: auto;
}
.tag-bar-label {
  color: #64748b;
  font-size: 11px;
  font-weight: 600;
}
.agent-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 100%;
  padding: 4px 10px;
  border: 1px solid #dce7e0;
  border-radius: 16px;
  background: #ffffff;
  color: #526159;
  font-size: 11px;
  text-align: left;
  overflow-wrap: anywhere;
}
.agent-pill.selected {
  color: #ffffff;
  box-shadow: 0 3px 8px rgba(0, 139, 75, .18), inset 0 1px 0 rgba(255, 255, 255, .16);
}
.agent-pill.mine {
  border-color: var(--chat-green-border);
  background: var(--chat-soft);
  color: var(--chat-hover);
}
.agent-pill.create {
  border-style: dashed;
  border-color: var(--chat-green);
  background: var(--chat-soft);
  color: var(--chat-green);
  font-weight: 600;
}
.agent-pill.mine.selected,
.agent-pill.create.selected {
  border-style: solid;
  border-color: var(--chat-green);
  background: var(--chat-green);
  color: #ffffff;
}
.pill-sub {
  flex: none;
  padding: 0 5px;
  border-radius: 8px;
  background: rgba(0, 139, 75, 0.12);
  color: var(--chat-hover);
  font-size: 10px;
}
.agent-pill.selected .pill-sub {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
}
.agent-pill.l3 .pill-sub {
  background: #fef3c7;
  color: var(--chat-amber);
  font-weight: 700;
}

.agent-pill.l3:enabled:hover,
.agent-pill.l3.selected,
.agent-pill.l3.selected:enabled:hover {
  border-color: #d9a34e;
  background: #fef3c7;
  color: var(--chat-amber);
  box-shadow: 0 2px 6px rgba(146, 64, 14, .10);
}

.agent-pill.l3.selected .pill-sub {
  background: var(--chat-amber);
  color: #fff;
}

.input-box {
  position: relative;
  min-width: 0;
  padding: 12px 14px 10px;
  border: 1px solid #dce7e0;
  border-radius: 16px;
  background: #ffffff;
  box-shadow: 0 5px 22px rgba(15, 23, 42, 0.055);
  transition: border-color 0.18s, box-shadow 0.18s;
}
.input-box:focus-within {
  border-color: var(--chat-green);
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.07), 0 5px 22px rgba(0, 139, 75, 0.06);
}
.input-box.dragging {
  border-style: dashed;
  border-color: var(--chat-green);
  animation: chat-drop-pulse 1.15s ease-in-out infinite;
}
@keyframes chat-drop-pulse {
  0%, 100% {
    box-shadow: 0 0 0 2px rgba(0, 139, 75, .08);
  }
  50% {
    box-shadow: 0 0 0 5px rgba(0, 139, 75, .16);
  }
}
.drop-overlay {
  position: absolute;
  z-index: 30;
  inset: 5px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 16px;
  border-radius: 12px;
  background: rgba(240, 253, 244, 0.96);
  color: var(--chat-hover);
  text-align: center;
  pointer-events: none;
}
.drop-overlay i {
  flex: none;
  font-size: 26px;
}
.input-context-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
  max-height: 84px;
  overflow-y: auto;
  margin: -2px -2px 4px;
  padding: 2px;
}
.context-chip {
  display: inline-flex;
  line-height: 18px;
  align-items: center;
  gap: 5px;
  min-width: 0;
  max-width: 100%;
  padding: 2px 8px;
  border: 1px solid var(--chat-green-border);
  border-radius: 12px;
  background: var(--chat-soft);
  color: var(--chat-hover);
  font-size: 11px;
  overflow-wrap: anywhere;
}
.attachment-thumb {
  width: 28px;
  height: 28px;
  flex: none;
  border-radius: 6px;
  object-fit: cover;
}
.attachment-name {
  min-width: 0;
  overflow-wrap: anywhere;
}
.archive-toggle,
.archive-heading,
.archive-entry {
  display: flex;
  align-items: center;
  min-width: 0;
  gap: 6px;
}
.archive-toggle {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.archive-toggle:hover .attachment-name,
.archive-toggle[aria-expanded="true"] .attachment-name {
  text-decoration: underline;
  text-underline-offset: 2px;
}
.archive-panel {
  display: flex;
  flex-direction: column;
  min-width: 0;
  max-height: min(196px, 23vh);
  margin: 6px 0 10px;
  padding: 4px 10px 8px;
  border: 1px solid var(--chat-green-border);
  border-radius: 10px;
  font-size: 12px;
  color: #334155;
  background: #fbfdfc;
}
.archive-heading {
  flex-wrap: wrap;
  color: var(--chat-hover);
  gap: 2px 10px;
}
.archive-heading .attachment-name {
  flex: 1;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.archive-skipped {
  color: #92400e;
}
.archive-files {
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  outline-color: var(--chat-green);
}
.archive-entry {
  flex-wrap: wrap;
  justify-content: space-between;
  border-top: 1px solid #edf2ef;
  padding: 5px 4px 5px 0;
  line-height: 1.5;
}
.archive-entry small {
  color: #64748b;
  font-size: 11px;
}
.chip-remove {
  flex: none;
  width: 18px;
  height: 18px;
  border: 0;
  border-radius: 50%;
  padding: 0;
  background: transparent;
  color: var(--chat-hover);
  font-size: 14px;
}
.chip-remove:enabled:hover {
  background: #d5f1df;
}
.chat-textarea {
  display: block;
  width: 100%;
  min-width: 0;
  min-height: 44px;
  max-height: 120px;
  padding: 0;
  border: none;
  outline: none;
  resize: none;
  background: transparent;
  color: #1e293b;
  font: inherit;
  line-height: 22px;
  overflow-y: auto;
}
.chat-textarea::placeholder,
.ai-input::placeholder {
  color: #94a3b8;
}
.input-toolbar {
  justify-content: space-between;
  flex-wrap: wrap;
  padding-top: 6px;
  border-top: 1px solid #f1f5f9;
  container-type: inline-size;
  container-name: ai-composer;
}
.input-tools {
  max-width: 100%;
  flex-wrap: wrap;
}
.send-actions {
  flex: none;
  flex-wrap: nowrap;
  margin-left: auto;
  white-space: nowrap;
}
.context-ring-trigger,
.context-panel {
  --context-color: var(--chat-green);
  --context-bg: #f0fdf4;
  --context-border: #e2e8f0;
  font-variant-numeric: tabular-nums;
}
.context-ring-trigger.is-high,
.context-panel.is-high {
  --context-color: #d97706;
  --context-bg: #fffbeb;
  --context-border: #fde68a;
}
.context-ring-trigger.is-full,
.context-panel.is-full {
  --context-color: #dc2626;
  --context-bg: #fef2f2;
  --context-border: #fecaca;
}
.context-ring-trigger,
.context-compact-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 0;
  gap: 5px;
  cursor: pointer;
  font-family: inherit;
  font-size: 12px;
  font-weight: 600;
  line-height: 18px;
}
.context-ring-trigger {
  flex: none;
  height: 30px;
  padding: 0 9px 0 7px;
  border: 1px solid var(--context-border);
  border-radius: 999px;
  background: var(--context-bg);
  color: var(--context-color);
}
.context-ring-trigger.is-normal {
  background: #fff;
}
.context-ring-trigger:hover,
.context-ring-trigger[aria-expanded="true"] {
  border-color: var(--context-color);
  background: var(--context-bg);
}
.context-ring-trigger .green-spinner {
  width: 18px;
  height: 18px;
  margin: 0;
}
.context-arc {
  transition: stroke-dashoffset .36s var(--chat-ease), color .2s, opacity .18s;
}
.context-panel {
  position: fixed;
  z-index: 2200;
  width: 312px;
  max-width: calc(100vw - 32px);
  min-width: 0;
  padding: 14px 16px 15px;
  overflow-y: auto;
  overscroll-behavior: contain;
  overflow-wrap: anywhere;
  border: 1px solid var(--context-border);
  border-radius: 16px;
  background: #fff;
  box-shadow: var(--chat-popover-shadow);
  font-size: 12px;
  line-height: 1.5;
}
.context-heading,
.context-numbers,
.context-model {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}
.context-heading strong {
  margin-right: auto;
  font-size: 15px;
}
.context-heading .icon-button {
  margin-right: -5px;
  font-size: 19px;
}
.context-badge {
  flex: none;
  padding: 2px 9px;
  border-radius: 99px;
  background: var(--context-bg);
  color: var(--context-color);
  font-weight: 600;
}
.context-numbers {
  justify-content: space-between;
  flex-wrap: wrap;
  margin: 12px 0 10px;
  color: #475569;
}
.context-numbers strong {
  color: var(--context-color);
  font-size: 20px;
  line-height: 1.3;
}
.context-meter {
  position: relative;
  height: 6px;
  border-radius: 6px;
  background: #e2e8f0;
}
.context-meter span {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--context-color);
  transition: width .36s var(--chat-ease), background-color .2s;
}
.context-meter i {
  position: absolute;
  top: -2px;
  width: 2px;
  height: 10px;
  border-radius: 1px;
  background: #64748b;
  box-shadow: 0 0 0 1px #fff;
}
.context-notice,
.context-help {
  margin: 8px 0 0;
  color: #64748b;
  font-size: 11px;
}
.context-panel.is-full .context-notice {
  color: var(--context-color);
}
.context-details {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 7px 10px;
  margin: 13px 0;
  padding: 12px 0;
  border-block: 1px solid #f1f5f9;
}
.context-details dt {
  color: #64748b;
}
.context-details dd {
  min-width: 0;
  margin: 0;
  color: #334155;
  text-align: right;
}
.context-model {
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 2px 4px;
}
.context-model span:first-child {
  min-width: 0;
  max-width: 100%;
}
.context-model span:last-child {
  flex: none;
  color: #64748b;
}
.context-compact-btn {
  width: 100%;
  min-height: 35px;
  padding: 7px;
  border: 1px solid var(--chat-green-border);
  border-radius: 9px;
  background: var(--chat-soft);
  color: var(--chat-green);
}
.context-compact-btn .green-spinner {
  margin: 0;
}
.context-compact-btn:enabled:hover,
.context-panel.is-high .context-compact-btn {
  border-color: var(--chat-green);
  background: var(--chat-green);
  color: #fff;
}
.context-panel.is-full .context-compact-btn {
  border-color: var(--context-color);
  background: var(--context-color);
  color: #fff;
}
.context-panel.is-high .context-compact-btn:enabled:hover,
.context-panel.is-full .context-compact-btn:enabled:hover {
  filter: brightness(.92);
}
/* 聊天栏宽度还受导航和历史栏影响，先收起键盘提示，保留圆环和发送键为一组。 */
@container ai-composer (max-width: 610px) {
  .input-hint {
    display: none;
  }
}
@container ai-composer (max-width: 285px) {
  .input-tools .ai-button {
    padding-inline: 4px;
    gap: 3px;
  }
  .input-tools .ai-button > i:not(.green-spinner) {
    display: none;
  }
}
.send-button {
  grid-area: 1 / 1;
  display: grid;
  place-items: center;
  flex: none;
  width: 36px;
  height: 36px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: var(--chat-green);
  color: #ffffff;
  font-size: 22px;
  cursor: pointer;
}
.send-button:not(.stop-button):enabled:hover:not(:active) {
  transform: translateY(-2px);
  background: var(--chat-hover);
  box-shadow: 0 3px 10px rgba(0, 139, 75, 0.16);
}
.ai-workspace .send-button:disabled {
  opacity: 1;
  background: #edf1ee;
  color: #b0bab4;
}
.stop-button {
  border-radius: 12px;
  background: #f9e8e4;
  animation: chat-stop-pulse 1.8s ease-in-out infinite;
}
@keyframes chat-stop-pulse {
  0%, 100% {
    box-shadow: 0 0 0 2px rgba(183, 94, 80, .04);
  }
  50% {
    box-shadow: 0 0 0 5px rgba(183, 94, 80, .13);
  }
}
.stop-button > span {
  width: 12px;
  height: 12px;
  border-radius: 3px;
  background: #b75e50;
}
.stop-button:hover:not(:disabled) {
  background: #f3d9d2;
  animation-play-state: paused;
}
.input-hint {
  font-size: 11px;
  color: #94a3b8;
}
.file-input {
  display: none;
}
.at-popover {
  position: absolute;
  transform-origin: bottom left;
  left: 0;
  bottom: calc(100% + 6px);
  z-index: 20;
  width: 340px;
  max-width: 100%;
  max-height: min(320px, 45vh);
  overflow-y: auto;
  padding: 6px;
  border: 1px solid var(--chat-green-border);
  border-radius: 8px;
  background: #ffffff;
  box-shadow: var(--chat-popover-shadow);
}
.at-heading,
.at-option {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-width: 0;
}
.at-heading {
  padding: 0 6px;
  font-size: 11px;
  color: #64748b;
}
.at-option {
  width: 100%;
  padding: 7px 10px;
  border: 0;
  border-radius: 6px;
  background: #ffffff;
  color: #334155;
  text-align: left;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.at-option:enabled:hover,
.at-option.selected,
.at-option.highlighted {
  background: var(--chat-soft);
  color: var(--chat-hover);
}
.at-option.highlighted {
  box-shadow: inset 3px 0 var(--chat-green);
}
.at-option span {
  flex: none;
  font-size: 11px;
}
.slash-popover {
  width: 420px;
}
.slash-popover .at-option {
  align-items: flex-start;
  justify-content: flex-start;
}
.slash-popover strong {
  flex: none;
  color: var(--chat-hover);
}
.slash-popover .at-option span {
  flex: 1;
  min-width: 0;
  color: #64748b;
  line-height: 1.7;
}
.markdown-body {
  min-width: 0;
  max-width: 100%;
  overflow-wrap: anywhere;
  color: #334155;
  font-size: 14px;
  line-height: 1.85;
}
.markdown-body ::v-deep * {
  box-sizing: border-box;
  min-width: 0;
}
.markdown-body ::v-deep p {
  margin: 0 0 12px;
}
.markdown-body ::v-deep p:last-child {
  margin-bottom: 0;
}
.markdown-body ::v-deep h1,
.markdown-body ::v-deep h2,
.markdown-body ::v-deep h3,
.markdown-body ::v-deep h4 {
  margin: 18px 0 8px;
  line-height: 1.5;
  font-weight: 600;
}
.markdown-body ::v-deep h1 {
  font-size: 22px;
}
.markdown-body ::v-deep h2 {
  font-size: 18px;
}
.markdown-body ::v-deep h3 {
  font-size: 16px;
}
.markdown-body ::v-deep h4 {
  font-size: 14px;
}
.markdown-body ::v-deep h2,
.markdown-body ::v-deep h3 {
  padding-left: 10px;
  border-left: 3px solid var(--chat-green);
  color: #0f172a;
}
.markdown-body ::v-deep strong {
  color: #0f172a;
  font-weight: 600;
}
.markdown-body ::v-deep a.ai-link {
  color: var(--chat-green);
  text-decoration: underline;
  text-decoration-color: color-mix(in srgb, currentColor 45%, transparent);
  text-underline-offset: 3px;
  word-break: break-word;
  overflow-wrap: anywhere;
  border-radius: 3px;
}
.markdown-body ::v-deep a.ai-link strong {
  color: inherit;
}
.markdown-body ::v-deep a.ai-link:hover,
.markdown-body ::v-deep a.ai-link:focus-visible {
  color: #006334;
  background: var(--chat-soft);
  text-decoration-color: currentColor;
}
.markdown-body ::v-deep a.ai-link .ai-link-ext {
  display: inline-block;
  margin-left: 2px;
  font-size: 0.85em;
  line-height: 1;
  vertical-align: 0.1em;
  text-decoration: none;
}
.markdown-body ::v-deep p.ai-subhead {
  position: relative;
  margin: 18px 0 10px;
  padding: 7px 10px 8px 20px;
  border-bottom: 1px solid #e5eee8;
  border-radius: 5px 5px 0 0;
  background: #f6faf7;
  line-height: 1.65;
}
.markdown-body ::v-deep .ai-subhead::before {
  content: '';
  position: absolute;
  top: 15px;
  left: 9px;
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: var(--chat-green);
}
.markdown-body ::v-deep .ai-kv-key,
.markdown-body ::v-deep .ai-kv-key strong,
.markdown-body ::v-deep .ai-kv-sep {
  color: #64748b;
  font-weight: 400;
}
.markdown-body ::v-deep .ai-kv-val {
  color: #0f172a;
}
.markdown-body ::v-deep :first-child {
  margin-top: 0;
}
.markdown-body ::v-deep ul,
.markdown-body ::v-deep ol {
  padding-left: 24px;
  margin: 8px 0;
}
.markdown-body ::v-deep li > p {
  margin: 3px 0;
}
.markdown-body ::v-deep blockquote {
  margin: 12px 0;
  padding: 10px 14px;
  border-left: 3px solid #a6c9b5;
  border-radius: 0 9px 9px 0;
  background: #f2f7f4;
  color: #475569;
}
.markdown-body ::v-deep .ai-callout {
  border: 1px solid #d4ebdc;
  border-left: 3px solid var(--chat-green);
  border-radius: 9px;
}
.markdown-body ::v-deep .ai-callout.success {
  background: var(--chat-soft);
  color: #006334;
}
.markdown-body ::v-deep .ai-callout.warn {
  border-color: #f3dfb5;
  border-left-color: #d59a39;
  background: #fffbeb;
  color: #92400e;
}
.markdown-body ::v-deep hr {
  border: 0;
  border-top: 1px solid var(--chat-border);
  margin: 14px 0;
}
.markdown-body ::v-deep code {
  padding: 1px 5px;
  border: 1px solid rgba(0, 99, 52, 0.18);
  border-radius: 4px;
  background: var(--chat-soft);
  color: #006334;
  font: 12px/1.6 Consolas, monospace;
}
.markdown-body ::v-deep .ai-code-block {
  max-width: 100%;
  margin: 10px 0;
  border: 1px solid var(--chat-border);
  border-radius: 7px;
  overflow: hidden;
  background: #f8fafc;
}
.markdown-body ::v-deep .ai-code-head,
.markdown-body ::v-deep .ai-table-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 5px 10px;
  border-bottom: 1px solid var(--chat-border);
  color: #64748b;
  font-size: 11px;
}
.markdown-body ::v-deep [data-copy-code],
.markdown-body ::v-deep [data-copy-table] {
  flex: none;
  min-width: 64px;
  padding: 3px 7px;
  border: 0;
  border-radius: 4px;
  background: var(--chat-soft);
  color: var(--chat-green);
  cursor: pointer;
  font: inherit;
}
.markdown-body ::v-deep [data-copy-code]:hover,
.markdown-body ::v-deep [data-copy-table]:hover {
  color: var(--chat-hover);
}
.markdown-body ::v-deep [data-copy-code]:focus-visible,
.markdown-body ::v-deep [data-copy-table]:focus-visible {
  outline: 2px solid var(--chat-green);
  outline-offset: 2px;
}
.markdown-body ::v-deep pre {
  max-width: 100%;
  margin: 0;
  padding: 10px 12px;
  overflow-x: auto;
  background: #0f172a;
  white-space: pre;
  overflow-wrap: normal;
}
.markdown-body ::v-deep pre code {
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--chat-border);
}
.markdown-body ::v-deep .ai-table-scroll {
  max-width: 100%;
  overflow-x: auto;
}
.markdown-body ::v-deep .ai-table-card {
  max-width: 100%;
  margin: 14px 0;
  border: 1px solid #e0e9e3;
  border-radius: 10px;
  overflow: hidden;
}
.markdown-body ::v-deep .ai-table-head {
  padding: 5px 10px;
  border-color: #edf2ee;
  background: #ffffff;
}
.markdown-body ::v-deep [data-copy-table] {
  background: transparent;
}
.markdown-body ::v-deep [data-copy-table]:hover {
  background: #f0f8f3;
}
.markdown-body ::v-deep table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
}
.markdown-body ::v-deep th,
.markdown-body ::v-deep td {
  padding: 9px 12px;
  border-bottom: 1px solid #edf2ee;
  vertical-align: top;
  overflow-wrap: normal;
}
.markdown-body ::v-deep th {
  background: #f4f7f5;
  color: #475569;
  white-space: nowrap;
}
.markdown-body ::v-deep tbody tr:last-child td {
  border-bottom: 0;
}
.markdown-body ::v-deep tbody tr:hover {
  background: #f5fbf7;
}
.markdown-body ::v-deep .ai-numeric {
  color: #0f172a;
  white-space: nowrap;
}
.markdown-body ::v-deep .ai-align-left {
  text-align: left;
}
.markdown-body ::v-deep .ai-align-center {
  text-align: center;
}
.markdown-body ::v-deep .ai-align-right {
  text-align: right;
}
.ai-dialog {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  overflow: hidden;
}
.ai-dialog.dialog-fade-enter-active,
.ai-dialog.dialog-fade-leave-active {
  animation: none;
  transition: opacity .2s;
}
.ai-dialog.dialog-fade-enter,
.ai-dialog.dialog-fade-leave-to {
  opacity: 0;
}
.ai-dialog.dialog-fade-leave-active {
  pointer-events: none;
}
.ai-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  display: flex;
  flex-direction: column;
  max-width: 100%;
  max-height: min(85vh, calc(100vh - 48px));
  margin: 0 !important;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 20px 60px rgba(15, 23, 42, .24);
  animation: chat-dialog-in .22s var(--chat-ease);
}
@keyframes chat-dialog-in {
  from {
    opacity: 0;
    transform: scale(.96) translateY(8px);
  }
}
.ai-dialog.list-dialog ::v-deep .el-dialog {
  height: min(680px, 85vh, calc(100vh - 48px));
}
.ai-dialog.manager-dialog ::v-deep .el-dialog {
  height: min(524px, 85vh, calc(100vh - 48px));
}
.image-dialog ::v-deep .el-dialog__header .el-dialog__title {
  color: var(--chat-green);
}
.image-original {
  display: block;
  max-width: 100%;
  max-height: calc(85vh - 144px);
  object-fit: contain;
  margin: 0 auto;
}
.image-caption {
  margin-top: 10px;
  text-align: center;
  overflow-wrap: anywhere;
  color: #475569;
}
.ai-dialog ::v-deep .el-dialog__header {
  flex: none;
  padding: 16px 48px 16px 20px;
  border-bottom: 1px solid var(--chat-border);
}
.ai-dialog ::v-deep .el-dialog__title {
  color: #1e293b;
  font-size: 16px;
  font-weight: 600;
}
.ai-dialog ::v-deep .el-dialog__headerbtn {
  top: 14px;
  right: 16px;
  width: 28px;
  height: 28px;
  border-radius: 6px;
}
.ai-dialog ::v-deep .el-dialog__headerbtn:hover,
.ai-dialog ::v-deep .el-dialog__headerbtn:focus-visible {
  background: var(--chat-soft);
}
.ai-dialog ::v-deep .el-dialog__headerbtn:hover .el-dialog__close,
.ai-dialog ::v-deep .el-dialog__headerbtn:focus .el-dialog__close {
  color: var(--chat-green);
}
.ai-dialog ::v-deep .el-dialog__body {
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 16px 20px;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.6;
}
.ai-dialog ::v-deep .el-dialog__footer {
  flex: none;
  padding: 12px 20px;
  border-top: 1px solid var(--chat-border);
  background: #f8fafc;
}
.ai-dialog ::v-deep .el-dialog__footer .action-group {
  justify-content: flex-end;
}
.dialog-content,
.action-form {
  min-width: 0;
}
.dialog-content {
  display: flex;
  flex-direction: column;
  height: 100%;
}
.dialog-content > :not(.table-scroll) {
  flex: none;
}
.dialog-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
  min-width: 0;
}
.dialog-filters > input {
  flex: 1 1 180px;
}
.table-scroll {
  flex: 1;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  min-height: 120px;
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-gutter: stable;
  border: 1px solid var(--chat-border);
  border-radius: 10px;
}
.management-table,
.audit-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.management-table th,
.management-table td,
.audit-table th,
.audit-table td {
  padding: 10px;
  border-bottom: 1px solid #edf2ee;
  text-align: left;
  vertical-align: middle;
}
.management-table th,
.audit-table th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f6f9f7;
  box-shadow: inset 0 -1px var(--chat-border);
  color: #475569;
  font-weight: 600;
  white-space: nowrap;
}
.table-scroll tbody tr {
  transition: background-color .16s;
}
.table-scroll tbody tr:not([aria-hidden]):hover {
  background: #f5fbf7;
}
.table-scroll td {
  overflow-wrap: anywhere;
}
.target-table {
  table-layout: fixed;
}
.target-table strong {
  display: block;
  color: #1e293b;
}
.target-table th:first-child {
  width: 23%;
}
.target-table th:nth-child(3) {
  width: 18%;
}
.target-table th:last-child {
  width: 100px;
}
.audit-table th:first-child {
  width: 19%;
}
.audit-time {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 4px;
}
.audit-trace {
  display: block;
  margin-top: 3px;
  color: #475569;
  font: 11px/1.45 Consolas, "SFMono-Regular", monospace;
  overflow-wrap: anywhere;
  user-select: all;
}
.audit-table th:nth-child(3),
.audit-table th:nth-child(5) {
  width: 13%;
}
.audit-table th:nth-child(6) {
  width: 11%;
}
.audit-table th:last-child {
  width: 12%;
}
.management-table th:first-child {
  width: 27%;
}
.management-table th:nth-child(2) {
  width: 22%;
}
.management-table th:last-child {
  width: 16%;
}
.status-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
  background: #f1f5f9;
  color: #586578;
  font-size: 11px;
  line-height: 17px;
  font-weight: 600;
  white-space: nowrap;
  vertical-align: middle;
}
.status-pill::before {
  content: "";
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}
.status-pill.ok {
  color: var(--chat-hover);
  background: var(--chat-soft);
  border-color: #ccebd7;
}
.status-pill.denied {
  color: #99550f;
  background: #fffbeb;
  border-color: #fde68a;
}
.status-pill.failed {
  color: #b91c1c;
  background: #fef2f2;
  border-color: #fecaca;
}
.management-table td small,
.audit-table td small {
  display: block;
  color: #64748b;
  font-size: 11px;
}
.audit-table .numeric {
  text-align: right;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.audit-table td.numeric {
  font-family: Consolas, "SFMono-Regular", monospace;
}
.table-actions {
  display: flex;
  align-items: center;
  gap: 12px;
  white-space: nowrap;
}
.management-table .empty-cell,
.audit-table .empty-cell {
  padding: 24px;
  color: #64748b;
  text-align: center;
}
.dialog-pager {
  flex-wrap: wrap;
  justify-content: flex-end;
  padding-top: 14px;
  color: #64748b;
  font-size: 12px;
}
.action-form label {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 16px;
  min-width: 0;
}
.action-form p {
  overflow-wrap: anywhere;
}
.agent-tools-heading {
  display: flex;
  align-items: center;
  gap: 8px;
}
.agent-tools p {
  margin: 4px 0 0;
}
.agent-tool-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin-top: 8px;
}
.agent-tool {
  display: flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
  padding: 8px 10px;
  border: 1px solid var(--chat-border);
  border-radius: 8px;
  background: #fff;
  color: #475569;
  font: inherit;
  line-height: 1.5;
  text-align: left;
  cursor: pointer;
}
.agent-tool > span {
  min-width: 0;
  overflow-wrap: anywhere;
}
.agent-tool > i {
  flex: none;
  font-size: 14px;
  font-weight: 700;
}
.agent-tool > small {
  flex: none;
  margin-left: auto;
  color: #64748b;
  font-size: 11px;
}
.agent-tool:enabled:hover,
.agent-tool[aria-pressed="true"] {
  border-color: var(--chat-green-border);
  background: var(--chat-soft);
  color: var(--chat-hover);
}
.agent-tool:enabled:hover {
  border-color: var(--chat-green);
}
.agent-tool[aria-pressed="true"] > i {
  color: var(--chat-green);
}
.ai-workspace ::v-deep .el-pagination,
.ai-dialog ::v-deep .el-pagination {
  max-width: 100%;
  padding: 2px 0;
  color: #475569;
}
.ai-workspace ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active,
.ai-dialog ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: var(--chat-green);
  color: #ffffff;
}
.ai-workspace ::v-deep .el-pagination.is-background .el-pager li:not(.disabled):hover,
.ai-dialog ::v-deep .el-pagination.is-background .el-pager li:not(.disabled):hover,
.ai-workspace ::v-deep .el-pagination button:hover,
.ai-dialog ::v-deep .el-pagination button:hover {
  color: var(--chat-green);
}
.ai-workspace ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active:hover,
.ai-dialog ::v-deep .el-pagination.is-background .el-pager li:not(.disabled).active:hover {
  background: var(--chat-hover);
  color: #ffffff;
}
.ai-workspace ::v-deep .el-pagination button:focus-visible,
.ai-dialog ::v-deep .el-pagination button:focus-visible,
.ai-workspace ::v-deep .el-pager li:focus-visible,
.ai-dialog ::v-deep .el-pager li:focus-visible {
  outline: 2px solid var(--chat-green);
  outline-offset: 1px;
}
.ai-workspace ::v-deep button:active:not(:disabled),
.ai-dialog ::v-deep button:active:not(:disabled),
.ai-workspace ::v-deep .el-pager li:active:not(.disabled),
.ai-dialog ::v-deep .el-pager li:active:not(.disabled) {
  transform: scale(.97);
  box-shadow: none;
  transition-duration: .08s;
}
.sr-only,
.copy-buffer {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  border: 0;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
}
@media (max-height: 920px) {
  .chat-stream {
    padding-top: 14px;
    padding-bottom: 14px;
  }
  .welcome {
    padding-block: 8px;
  }
  .welcome-capabilities {
    margin-bottom: 14px;
  }
  .composer-area {
    padding-block: 8px 14px;
  }
}
@media (max-height: 820px), (max-width: 1180px) {
  .chat-topbar {
    padding-block: 9px;
  }
  .stream-area {
    min-height: 0;
  }
  .agent-tag-bar,
  .input-context-row {
    max-height: 68px;
  }
  .chat-stream {
    padding-block: 10px;
  }
  .welcome-avatar {
    width: 40px;
    height: 40px;
    border-radius: 13px;
    font-size: 19px;
  }
  .welcome-avatar::before {
    border-radius: 17px;
  }
  .welcome h1 {
    margin: 9px 0 3px;
    font-size: 20px;
  }

  .welcome.l3 .welcome-avatar,
  .welcome.l3 h1 {
    display: inline-flex;
    margin: 0 4px 6px;
    vertical-align: middle;
  }

  .welcome.l3 .welcome-avatar {
    width: 30px;
    height: 30px;
    border-radius: 9px;
    font-size: 16px;
  }
  .welcome p {
    max-width: 580px;
    margin-bottom: 8px;
    line-height: 1.55;
  }
  .capability-label {
    margin-bottom: 5px;
  }
  .capability-pills > span {
    padding-block: 2px;
  }
  .welcome-capabilities {
    margin-bottom: 10px;
  }
  .quick-prompts {
    gap: 9px;
  }
  .prompt-pill {
    padding: 10px 12px;
    line-height: 1.55;
  }
  .composer-area {
    padding: 6px 18px 12px;
  }
  .agent-tag-bar {
    margin-bottom: 6px;
  }
  .input-box {
    padding-block: 9px;
  }
}
@media (max-width: 1440px) {
  .chat-topbar {
    padding: 8px 12px;
    gap: 6px 10px;
  }
  .input-tools {
    gap: 6px;
  }
  .topbar-actions .ai-button,
  .input-tools .ai-button {
    padding-inline: 8px;
  }
  .topbar-actions .ai-button {
    padding: 4px 7px;
    gap: 4px;
  }
}

@media (max-width: 1180px) {
  .ai-workspace,
  .ai-workspace.history-visible {
    grid-template-columns: minmax(0, 1fr);
    gap: 0;
    height: calc(100vh - 112px);
    min-height: 0;
  }
  /* 历史与聊天共用一格，只覆盖上方消息区，不为历史额外占用一行。 */
  .history-track,
  .chat-shell {
    grid-area: 1 / 1;
  }
  .history-track,
  .history-panel {
    background: #ffffff;
    border: 1px solid var(--chat-border);
  }
  .history-track {
    z-index: 10;
    align-self: start;
    justify-self: center;
    width: calc(100% - 24px);
    height: min(40%, 260px);
    margin-top: 8px;
    border-radius: 12px;
    box-shadow: var(--chat-popover-shadow);
    transition: opacity .16s, visibility 0s .16s;
  }
  .history-panel {
    width: 100%;
  }
  .history-top {
    display: grid;
    grid-template-columns: auto minmax(0, 180px) minmax(0, 1fr);
    align-items: center;
    padding: 8px 12px;
  }
  .history-foot {
    flex-direction: row;
    flex-wrap: wrap;
    justify-content: space-between;
  }
  .topbar-identity {
    flex-basis: 100%;
  }
  .topbar-actions {
    margin-left: 0;
    justify-content: flex-start;
    gap: 5px;
  }
  .audit-table th,
  .audit-table td {
    padding: 9px 6px;
  }
  .audit-table .status-pill {
    padding-inline: 6px;
  }
  .audit-table td.numeric {
    font-size: 11px;
  }
}
@media (max-width: 960px) {
  .intent-heading > span {
    flex-basis: 100%;
  }
}
@media (max-width: 780px) {
  .send-actions {
    gap: 6px;
  }
  .topbar-actions .ai-button {
    padding-inline: 6px;
  }
  .chat-topbar,
  .l3-banner,
  .context-banner,
  .notice,
  .configuration-notice {
    padding-left: 12px;
    padding-right: 12px;
  }
  .chat-stream,
  .composer-area {
    padding-left: 12px;
    padding-right: 12px;
  }
  .history-top {
    grid-template-columns: auto minmax(0, 1fr);
  }
  .history-top .search-row {
    grid-column: 1 / -1;
  }
  .model-picker {
    flex: 1 1 260px;
    max-width: 100%;
  }
  .agent-title {
    font-size: 14px;
  }
  .message-row {
    gap: 6px;
  }
  .message-row .avatar {
    width: 26px;
    height: 26px;
    font-size: 11px;
  }
  .bubble-wrap,
  .message-row.user .bubble-wrap {
    max-width: calc(100% - 32px);
  }
  .bubble {
    padding: 2px 0;
  }
  .input-hint {
    display: none;
  }
  .agent-pill {
    padding: 3px 8px;
  }
  .draft-footer {
    align-items: stretch;
    flex-direction: column;
  }
  .draft-footer .ai-button {
    white-space: normal;
  }
  .ai-dialog {
    padding: 16px;
  }
  .agent-tool-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .ai-dialog ::v-deep .el-dialog__header,
  .ai-dialog ::v-deep .el-dialog__body,
  .ai-dialog ::v-deep .el-dialog__footer {
    padding-left: 14px;
    padding-right: 14px;
  }
  .ai-dialog ::v-deep .el-dialog__header {
    padding-right: 40px;
  }
  .dialog-filters {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
  }
  .dialog-pager {
    justify-content: center;
  }
}
@media (max-width: 540px) {
  .input-toolbar {
    gap: 5px;
  }
  .input-tools {
    gap: 4px;
  }
  .input-tools .ai-button {
    padding-inline: 5px;
  }
  .context-ring-trigger {
    gap: 3px;
    padding-inline: 6px;
  }
  .context-panel {
    padding-inline: 13px;
  }
  .target-table thead {
    display: none;
  }
  .target-table tbody,
  .target-table tr,
  .target-table td {
    display: block;
    min-width: 0;
  }
  .target-table tr {
    padding: 8px 12px;
    border-bottom: 1px solid var(--chat-border);
  }
  .target-table td {
    padding: 2px 0;
    border-bottom: 0;
  }
  .quick-prompts {
    grid-template-columns: minmax(0, 1fr);
  }
  .welcome {
    padding: 18px 0;
  }
  .welcome h1 {
    font-size: 20px;
  }
  .prompt-pill {
    padding: 12px;
  }
  .model-picker {
    flex-basis: 100%;
  }
  .provider-list,
  .model-list {
    padding: 8px 5px;
  }
  .provider-list button,
  .model-list button {
    padding: 8px 6px;
    flex-wrap: wrap;
  }
  .model-panel-columns {
    grid-template-columns: minmax(0, 0.85fr) minmax(0, 1.2fr);
  }
  .default-badge {
    font-size: 9px;
  }
}
@media (hover: none) {
  .history-open {
    padding-right: 96px;
  }
  .history-actions {
    padding-left: 0;
    background: transparent;
  }
  .history-actions,
  .message-actions,
  .user .message-actions .action-group {
    opacity: 1;
    pointer-events: auto;
  }
}
@media (prefers-reduced-motion: reduce) {
  .ai-workspace,
  .ai-dialog,
  .ai-workspace ::v-deep *,
  .ai-workspace ::v-deep *::before,
  .ai-workspace ::v-deep *::after,
  .ai-dialog ::v-deep *,
  .ai-dialog ::v-deep *::before,
  .ai-dialog ::v-deep *::after {
    animation: none !important;
    transition: none !important;
    scroll-behavior: auto !important;
  }
  .skeleton::after {
    display: none;
  }
  .ai-workspace ::v-deep button,
  .ai-dialog ::v-deep button,
  .ai-workspace ::v-deep .el-pager li,
  .ai-dialog ::v-deep .el-pager li,
  .welcome-avatar,
  .prompt-icon,
  .prompt-arrow,
  .popover-scale-enter,
  .popover-scale-leave-to,
  .welcome-fade-enter,
  .welcome-fade-leave-to,
  .chip-pop-enter,
  .chip-pop-leave-to {
    transform: none !important;
  }
  .toast-enter,
  .toast-leave-to {
    transform: translateX(-50%);
  }
}
</style>

<style>
/* Element 的遮罩是 body 的直接子元素。确认框与列表分用类名，关闭上层时保留下层遮罩。 */
.v-modal.ai-chat-mask,
.v-modal.ai-chat-action-mask,
body:has(> .ai-dialog.dialog-fade-leave-active) > .v-modal.v-modal-leave {
  background-color: #142e23;
  opacity: .34;
}
@media (prefers-reduced-motion: reduce) {
  .v-modal.ai-chat-mask,
  .v-modal.ai-chat-action-mask {
    animation: none !important;
  }
  /* 末层关闭时 Element 先移除 modal-class，遮罩还会保留 200ms。 */
  body:has(> .ai-dialog) > .v-modal.v-modal-leave {
    animation: none !important;
    opacity: 0;
    pointer-events: none;
  }
}
</style>
