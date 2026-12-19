<template>
  <div class="ai-workspace" :class="{ 'history-visible': historyOpen }">
    <transition name="toast"><div v-if="toast.text" class="capsule-toast" role="status"><i class="el-icon-circle-check" aria-hidden="true"></i><span>{{ toast.text }}</span></div></transition>
    <div id="ai-history" class="history-track" :inert="historyOpen ? null : ''" :aria-hidden="String(!historyOpen)">
      <aside class="history-panel" aria-label="会话历史">
        <div class="history-top">
          <button v-if="narrow" ref="historyClose" class="icon-button" title="收起会话历史" aria-label="收起会话历史" @click="toggleHistory"><i class="el-icon-close" aria-hidden="true"></i></button>
          <button class="ai-button primary new-chat" :disabled="generating || loadingSession" @click="newConversation">+ 开启新对话</button>
          <form class="search-row" @submit.prevent="searchSessions">
            <div class="history-search"><input v-model="sessionKeyword" class="ai-input" maxlength="160" placeholder="搜索历史对话 / 关联单据" aria-label="搜索历史对话"><button v-if="sessionKeyword" type="button" class="icon-button search-clear" aria-label="清空搜索" @click="clearSessionSearch">×</button></div>
            <button class="icon-button" aria-label="查询会话" :disabled="sessionsLoading" title="查询" type="submit"><i class="el-icon-search"></i></button>
          </form>
        </div>
        <div class="history-list" :aria-busy="sessionsLoading">
          <div v-if="sessionsLoading" role="status" aria-label="正在加载会话">
            <div v-for="n in 6" :key="n" class="skeleton history-skeleton" aria-hidden="true">
              <span></span><span></span>
            </div>
          </div>
          <p v-else-if="sessionError" class="error-text">{{ sessionError }} <button class="text-button" @click="loadSessions">重试</button></p>
          <p v-else-if="!sessions.length" class="empty-note">暂无历史对话</p>
          <template v-if="!sessionsLoading">
            <section v-for="group in sessionGroups" :key="group.label" class="history-group">
              <h2>{{ group.label }}</h2>
              <article v-for="session in group.sessions" :key="session.id" class="history-item" :class="{ selected: currentSession && currentSession.id === session.id }">
                <form v-if="renamingId === session.id" class="inline-rename" @submit.prevent="saveRename(session)">
                  <input ref="renameInput" v-model="renameTitle" class="ai-input" maxlength="160" aria-label="重命名会话，回车保存，Esc 取消" :disabled="renameBusy" @keydown.esc.stop.prevent="cancelRename" @keydown.enter="ignoreComposingEnter" @blur="cancelRename">
                  <small>{{ renameBusy ? '保存中…' : 'Enter 保存 · Esc 取消' }}</small>
                </form>
                <button v-else class="history-open" :disabled="generating || loadingSession || renameBusy" @click="openSession(session)">
                  <strong :title="session.title">{{ session.title }}</strong>
                  <span class="history-agent">
                    <span>{{ session.agent_name_snapshot }}</span>
                    <span v-if="session.security_level === 'L3'" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3</span>
                  </span>
                </button>
                <div v-if="renamingId !== session.id" class="history-actions">
                  <button class="icon-button" :disabled="generating || loadingSession || renameBusy" title="重命名" aria-label="重命名会话" @click="startRename(session)"><i class="el-icon-edit"></i></button>
                  <button class="icon-button danger-text" :disabled="generating || loadingSession || renameBusy" title="删除" aria-label="删除会话" @click="showAction('deleteSession', session)"><i class="el-icon-delete"></i></button>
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
          <span v-if="isL3Mode" class="level-badge l3"><i class="el-icon-lock" aria-hidden="true"></i>L3 机密</span>
          <span v-else-if="activeAgent.security_level" class="level-badge">{{ activeAgent.security_level }}</span>
          <button ref="modelTrigger" class="model-picker" :disabled="generating || !providers.length" aria-haspopup="dialog" :aria-expanded="String(modelOpen)" aria-controls="ai-model-panel" aria-label="选择模型服务商与具体型号" @click.stop="toggleModelPanel" @keydown.down.prevent="openModelPanel">
            <span class="provider-name">{{ activeProvider ? activeProvider.name : bootLoading ? '加载模型…' : '暂无服务商' }}</span><span class="model-divider" aria-hidden="true">/</span>
            <span class="model-name">{{ selectedModelName || '暂无可用型号' }}</span>
            <span v-if="supportsVision(selectedServiceCode, selectedModelName)" class="vision-mini">识图</span>
            <i class="el-icon-arrow-down" aria-hidden="true"></i>
          </button>
        </div>
        <div class="topbar-actions">
          <button v-if="!historyOpen" class="ai-button" :disabled="generating || loadingSession" @click="newConversation">+ 新对话</button>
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
          <button class="ai-button" :disabled="!bootReady" @click="openManager">管理智能体</button>
          <button v-if="permissions.tools_manage || permissions.token_manage" class="ai-button accent" @click="$router.push('/ai/tools-mcp')"><i class="el-icon-connection" aria-hidden="true"></i>工具与 MCP</button>
          <button v-else-if="permissions.storage_manage" class="ai-button accent" @click="$router.push('/ai/tools-mcp?tab=storage')"><i class="el-icon-folder-opened" aria-hidden="true"></i>空间与额度管理</button>
          <button v-if="permissions.audit_view" class="ai-button" @click="openAudit">调用审计</button>
          <button v-if="bootReady && !runtime.configured && $can('system.third_party_service.view')" class="ai-button" @click="configureModel">配置模型</button>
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
      <div v-if="bootReady && !runtime.configured" class="configuration-notice">
        <span>当前尚未启用 AI 模型服务，请先在「系统管理 → 第三方服务」启用 DeepSeek 或其他模型后即可对话</span>
        <button v-if="$can('system.third_party_service.view')" class="text-button" @click="configureModel">前往配置</button>
      </div>
      <div v-if="bootError" class="notice error-text" role="alert">{{ bootError }} <button class="text-button" :disabled="bootLoading" @click="loadBootstrap">重新加载</button></div>
      <div v-if="notice.text" class="notice" :class="{ 'error-text': notice.error }" role="status">
        <span>{{ notice.text }}</span>
        <button v-if="notice.vision && permissions.third_party_manage" class="text-button" @click="configureModel">前往配置</button>
        <button class="icon-button" aria-label="关闭提示" @click="notice.text = ''">×</button>
      </div>
      <div v-if="pendingTurn" class="configuration-notice" role="status">
        <span>已保留本轮内容，保存状态待确认。刷新后再继续对话。</span>
        <button class="text-button" :disabled="syncingTurn" @click="syncPendingTurn">{{ syncingTurn ? '正在确认…' : '刷新对话' }}</button>
      </div>

      <div v-if="!streamLoading && currentSession && currentSession.context_compression && currentSession.context_compression.has_summary"
        class="compression-status" role="status" title="已压缩前情">
        <i class="el-icon-files" aria-hidden="true"></i>
        <span>已自动压缩较早的 {{ currentSession.context_compression.compressed_count }} 条对话，保留核心前情</span>
      </div>
      <div class="stream-area">
        <div v-if="streamLoading" class="stream-skeleton" role="status" aria-label="正在加载对话">
          <div class="skeleton question-skeleton" aria-hidden="true"><span></span></div>
          <div class="skeleton answer-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
        </div>
        <section ref="stream" class="chat-stream" :class="{ 'is-loading': streamLoading }" aria-label="对话消息" :aria-busy="generating || streamLoading" @scroll="onStreamScroll">
          <button v-if="messagePage < messageLastPage" class="text-button load-earlier" :disabled="loadingEarlier || generating" @click="loadEarlier">{{ loadingEarlier ? '正在加载…' : '加载更早消息' }}</button>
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
                  <details v-if="row.message.reasoning_content" class="reasoning" open>
                    <summary><i class="el-icon-magic-stick" aria-hidden="true"></i>深度思考过程<i class="el-icon-arrow-down" aria-hidden="true"></i></summary>
                    <div>{{ stripAgentDraft(row.message.reasoning_content) }}</div>
                  </details>
                  <div v-if="isConnecting(row.message)" class="connecting" role="status"><span class="breathing-dots" aria-hidden="true"><i></i><i></i><i></i></span>正在连接 {{ selectedModelName || '模型' }}…</div>
                  <div v-copy-feedback="copiedBlock && copiedBlock.key === row.message._key ? copiedBlock : null" class="markdown-body" @click="copyMarkdown($event, row.message._key)" v-html="messageHtml(row.message)"></div>
                  <ai-prefill-card
                    v-if="!isL3Mode && isPrefill(row.message.structured_card_json)"
                    :card="row.message.structured_card_json"
                    :can-apply-order="canApplyOrder"
                    :can-apply-followup="canApplyFollowup(row.message.structured_card_json)"
                    @apply-order="applyOrder"
                    @apply-followup="applyFollowup"
                  />
                  <ai-paged-table-card
                    v-if="pagedCard(row.message.structured_card_json)"
                    :session-id="activeSessionId"
                    :message-id="row.message.id"
                    :card="pagedCard(row.message.structured_card_json)"
                  />
                  <span v-if="row.message.streaming && !isConnecting(row.message)" class="stream-cursor" aria-label="正在生成"></span>
                  <div v-if="row.message.structured_card_json && row.message.structured_card_json.type === 'agent_draft'" class="agent-draft-card">
                    <template v-if="drafts[row.message._key]">
                      <div class="draft-heading"><strong>新智能体配置确认卡</strong><span class="level-badge">{{ drafts[row.message._key].security_level }}</span></div>
                      <h3>{{ drafts[row.message._key].name }}</h3>
                      <p>{{ drafts[row.message._key].description }}</p>
                      <div class="draft-tools"><span>挂载工具</span><span v-for="code in drafts[row.message._key].tool_codes" :key="code" class="context-chip">{{ toolName(code) }}</span><span v-if="!drafts[row.message._key].tool_codes.length" class="muted">无业务查询工具</span></div>
                      <div v-if="drafts[row.message._key].missing_capabilities.length" class="draft-warning"><strong>以下能力尚未挂载</strong><ul><li v-for="capability in drafts[row.message._key].missing_capabilities" :key="capability">{{ capability }}</li></ul></div>
                      <details class="draft-instructions">
                        <summary><i class="el-icon-document" aria-hidden="true"></i>查看 / 微调系统指引<i class="el-icon-arrow-down" aria-hidden="true"></i></summary>
                        <textarea v-model="drafts[row.message._key].system_prompt" class="ai-input prompt-editor" rows="5" maxlength="12000" :disabled="publishingKey === row.message._key || !!publishedCards[row.message._key]" aria-label="智能体系统指引"></textarea>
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
                </template>
              </div>
              <div v-if="editingKey !== row.message._key" class="message-actions" :class="{ 'show-feedback': copiedKey === row.message._key || handoffKey === row.message._key }">
                <div class="action-group">
                  <button class="text-button copy-message" :class="{ 'is-copied': copiedKey === row.message._key }" :disabled="!row.message.content" :aria-label="row.message.role === 'user' ? '复制用户消息' : '复制全文'" @click="copyMessage(row.message)"><i :class="copiedKey === row.message._key ? 'el-icon-check' : 'el-icon-document-copy'" aria-hidden="true"></i>{{ copiedKey === row.message._key ? '已复制' : row.message.role === 'user' ? '复制' : '复制全文' }}</button>
                  <button v-if="row.message.role === 'user' && isServerId(row.message.id)" class="text-button" :disabled="!canStartTurn" @click="startEdit(row.message)"><i class="el-icon-edit" aria-hidden="true"></i>编辑</button>
                  <button v-if="row.message.role === 'assistant'" class="text-button" :disabled="!canStartTurn || !isServerId(row.message.parent_id)" @click="regenerate(row.message)"><i class="el-icon-refresh-right" aria-hidden="true"></i>重新生成</button>
                  <button v-if="canRemember(row.message)" class="text-button" aria-haspopup="dialog" @click="openPersonalMemory(row.message)">
                    <i class="el-icon-star-off" aria-hidden="true"></i>记为习惯
                  </button>
                  <div v-if="!isL3Mode && row.message.role === 'assistant'" class="handoff-picker" @click.stop>
                    <button class="text-button" :disabled="generating || loadingSession || !!pendingTurn || !messageText(row.message).trim()" aria-haspopup="true" :aria-expanded="String(handoffKey === row.message._key)" @click="toggleHandoff(row.message, $event)"><i class="el-icon-position" aria-hidden="true"></i>带结论问其他智能体</button>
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
              :aria-pressed="String(selectedAgentCode === agent.code)" :disabled="generating || loadingSession" @click="chooseAgent(agent)">
              <i :class="agentIcon(agent.code)" aria-hidden="true"></i>{{ agent.name }}
              <span v-if="agent.security_level === 'L3'" class="pill-sub">L3</span>
              <span v-else-if="agent.is_mine" class="pill-sub">我创建的</span>
            </button>
            <button v-if="agentPage < agentLastPage" class="agent-pill" :disabled="loadingMoreAgents" @click="loadMoreAgents">{{ loadingMoreAgents ? '加载中…' : '更多智能体' }}</button>
            <button class="agent-pill create" :class="{ selected: selectedAgentCode === 'agent_builder' }" :disabled="generating || loadingSession || !bootReady" @click="chooseAgent(builderAgent)">+ 对话创建智能体</button>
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
            <transition-group name="chip-pop" tag="div" class="input-context-row">
              <span key="agent" class="context-chip" :class="{ l3: isL3Mode }">当前智能体：{{ activeAgent.name }}</span>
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
            <textarea ref="composer" v-model="input" class="chat-textarea" rows="2" maxlength="50000" :readonly="generating" aria-label="对话输入框"
              :placeholder="isL3Mode ? '输入成本核算问题，或上传文档、图片…' : '直接提问、粘贴截图，或上传文档、图片、压缩包… 输入 @ 可切换智能体'"
              @paste="onPaste" @input="onInput" @keydown="onComposerKeydown" @click="updateMention"></textarea>
            <div class="input-toolbar">
              <div class="input-tools">
                <input ref="fileInput" class="file-input" type="file" multiple :accept="documentExtensions.join(',')" @change="onFileChange">
                <button class="ai-button" :title="documentHint" :disabled="generating || uploading || attachments.length >= 3 || !bootReady || loadingSession || !!pendingTurn" @click="$refs.fileInput.click()"><i :class="uploading ? 'green-spinner' : 'el-icon-paperclip'" aria-hidden="true"></i>{{ uploading ? '正在解析…' : '传文件' }}</button>
                <button class="ai-button" :disabled="!bootReady" aria-haspopup="dialog" title="新建个人知识，支持文档、图片和视频" @click="openPersonalKb('create')"><i class="el-icon-collection" aria-hidden="true"></i>存入我的知识库</button>
                <button class="ai-button" :disabled="generating || !bootReady" :aria-expanded="String(atOpen)" @click="toggleAt">@ 选智能体</button>
                <button v-if="currentSession && messages.length" class="ai-button" :disabled="!canCompact" :aria-busy="compacting" @click="compactContext">
                  <i :class="compacting ? 'green-spinner' : 'el-icon-files'" aria-hidden="true"></i>{{ compacting ? '压缩中…' : '压缩上下文' }}
                </button>
              </div>
              <div class="send-actions">
                <span class="input-hint">Enter 发送 · Shift+Enter 换行</span>
                <div class="send-slot">
                  <transition name="send-switch" @before-leave="disableLeavingControls">
                    <button v-if="generating" key="stop" class="send-button stop-button" title="停止生成" aria-label="停止生成" @click="stopGeneration"><span aria-hidden="true"></span></button>
                    <button v-else key="send" class="send-button" title="发送消息" aria-label="发送消息" :disabled="!canStartTurn || !!editingKey || !input.trim() && !attachments.length" @click="sendMessage"><i class="el-icon-top" aria-hidden="true"></i></button>
                  </transition>
                </div>
              </div>
            </div>
          </div>
        </div>
      </footer>
    </section>

    <AiPersonalKbDialog :visible.sync="personalKbOpen" :initial-mode="personalKbMode" @updated="personalKb = $event" />
    <AiPersonalMemoryDialog :visible.sync="personalMemoryOpen" :extract-source="extractSource" :initial-summary="personalMemory"
      @updated="personalMemory = $event" @connect-mcp="openPersonalKb('memory-mcp')" />
    <crm-followup-dialog ref="aiFollowupDialog" @saved="onFollowupSaved" />
    <el-dialog class="ai-dialog image-dialog" modal-class="ai-chat-mask" title="图片预览" :visible="!!previewImage"
      width="960px" append-to-body :close-on-press-escape="true" @close="previewImage = null">
      <template v-if="previewImage">
        <p v-if="previewImage.failed" role="alert">图片无法加载。链接有效期为 30 分钟，请重新打开对话后再试。</p>
        <img v-else class="image-original" :src="previewImage.url" :alt="previewImage.name" referrerpolicy="no-referrer"
          @error="previewImage && (previewImage.failed = true)">
        <div class="image-caption">{{ previewImage.name }}</div>
      </template>
    </el-dialog>
    <el-dialog class="ai-dialog list-dialog" modal-class="ai-chat-mask" title="选择跟进对象" :visible.sync="targetOpen"
      width="780px" append-to-body :close-on-click-modal="false" @close="closeTargetPicker">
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

    <el-dialog class="ai-dialog list-dialog manager-dialog" modal-class="ai-chat-mask" title="管理智能体" :visible.sync="managerOpen" width="960px" append-to-body :close-on-click-modal="false">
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

    <el-dialog v-if="permissions.audit_view" class="ai-dialog list-dialog" modal-class="ai-chat-mask" title="调用审计" :visible.sync="auditOpen" width="1100px" append-to-body :close-on-click-modal="false">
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

    <el-dialog class="ai-dialog action-dialog" modal-class="ai-chat-action-mask" :title="actionTitle" :visible.sync="actionOpen" :width="actionType === 'editAgent' ? '660px' : '560px'" append-to-body :close-on-click-modal="false" :before-close="closeAction">
      <form class="action-form" @submit.prevent="submitAction">
        <template v-if="actionType === 'editAgent'">
          <label>名称<input v-model="actionForm.name" class="ai-input" maxlength="100" :disabled="actionBusy" required></label>
          <label>系统指引<textarea v-model="actionForm.system_prompt" class="ai-input prompt-editor" rows="4" maxlength="12000" :disabled="actionBusy" required></textarea></label>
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
              <span><strong>{{ model }} <span v-if="supportsVision(hoveredProviderCode, model)" class="vision-mini">识图</span></strong><small>{{ modelDescription(model) }}</small></span>
              <small v-if="hoveredProvider && hoveredProvider.default_model === model" class="default-badge">默认</small><i v-if="hoveredProviderCode === selectedServiceCode && model === selectedModelName" class="el-icon-check" aria-label="已选中"></i>
            </button>
            <p v-if="!hoveredProviderModels.length" class="empty-note">该服务商暂无可用型号</p>
          </div>
        </div>
        <div class="model-panel-foot"><button v-if="$can('system.third_party_service.view')" class="text-button" @click="configureModel">配置更多厂商请前往第三方服务 <i class="el-icon-top-right" aria-hidden="true"></i></button><span v-else>配置更多厂商请联系管理员</span><button class="icon-button" aria-label="关闭模型选择" @click="closeModelPanel(true)">×</button></div>
      </div>
    </transition>
    <textarea ref="copyBuffer" class="copy-buffer" tabindex="-1" aria-hidden="true" readonly></textarea>
  </div>
</template>

<script>
import { getAiBootstrap, listAiSessions, createAiSession, getAiSession, compactAiSession, renameAiSession, deleteAiSession, extractAiAttachment, deleteAiAttachment, listAiAgents, publishAiAgentDraft, updateAiAgent, deleteAiAgent, listAiAuditLogs, streamAiMessage } from '../../../api/erp/ai'
import { renderAiMarkdown, stripAgentDraft } from '../../../utils/aiMarkdown'
import { writeOrderPrefill, clearOrderPrefill } from '@/utils/aiPrefillBridge'
import { listCrmOpportunities } from '@/api/erp/crm'
import { listSalesCustomers } from '@/api/erp/sales'
import CrmFollowupDialog from '@/components/crm/CrmFollowupDialog.vue'
import AiMcpPager from './AiMcpPager.vue'
import AiPrefillCard from './AiPrefillCard.vue'
import AiPagedTableCard from './AiPagedTableCard.vue'
import AiPersonalKbDialog from './AiPersonalKbDialog.vue'
import AiPersonalMemoryDialog from './AiPersonalMemoryDialog.vue'

const promptSuggestions = {
  general: ['列出本周待交付的销售订单，标明交期与当前进度', '帮我查看近期商机的跟进记录和待确认事项', '查看双滤高配智能款的现有 SKU 与默认 BOM', '梳理当前生产工单中需要协调的缺件问题'],
  water_config: ['整理一份选型前需向客户确认的水质、产水量和电源参数清单', '查询双滤高配智能款的现有配置，列出关键部件', '对比现有净水设备 SKU，说明用途与配置差异', '客户只提供了原水用途，下一步需要补充哪些选型资料？'],
  crm_reply: ['客户说双滤高配智能款报价偏高，帮我起草一段解释配置价值的微信回复', '客户催问交期，帮我写一段不擅自承诺日期的回复', '整理近期商机的客户顾虑，并建议下一次跟进怎么问', '客户还在比较不同配置，帮我准备三条需求确认问题'],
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
const builtinOrder = ['general', 'water_config', 'crm_reply', 'daily_report', 'mfg_insight', 'cost_advisor']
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
const visionNotice = '已自动检测当前已启用的模型，均不支持识图。请在「系统管理 → 第三方服务 → AI 模型服务」添加并启用支持看图的模型（如通义千问 VL、豆包视觉、Gemini、GPT-4o）。'
const unwrap = response => response.data.data
const emptyMemory = () => ({ total_count: 0, enabled_count: 0, max_items: 20, enabled_chars: 0, max_chars: 1500, stale_count: 0, recent_sessions_since_update: 0, suggest_refresh: false })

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
  components: { AiPagedTableCard, AiPersonalKbDialog, AiPersonalMemoryDialog, AiPrefillCard, AiMcpPager, CrmFollowupDialog },
  directives: {
    copyFeedback: { inserted: syncCopyFeedback, componentUpdated: syncCopyFeedback }
  },
  data() {
    return {
      historyOpen: window.innerWidth > 1180, narrow: window.innerWidth <= 1180,
      handoffDraft: false,
      archiveId: '', archivePage: 1, previewImage: null,
      contextLabels, pendingContext: null,
      targetOpen: false, targetCard: null, targetType: '', targetKeyword: '', targetQuery: '',
      targetLoading: false, targetRows: [], targetPage: 1, targetTotal: 0, targetError: '',
      bootLoading: false, bootReady: false, bootError: '', runtime: { configured: false, providers: [] }, permissions: {}, agents: [], tools: [],
      personalKb: { enabled_count: 0, total_count: 0, media_bytes: 0 }, personalKbOpen: false, personalKbMode: 'list',
      personalMemory: emptyMemory(), personalMemoryOpen: false, extractSource: null,
      compactingSessions: [],
      selectedAgentCode: 'general', selectedServiceCode: '', selectedModelName: '', agentPage: 1, agentLastPage: 1, loadingMoreAgents: false,
      modelOpen: false, hoveredProviderCode: '', modelPosition: {},
      sessions: [], sessionPage: 1, sessionTotal: 0, sessionKeyword: '', sessionQuery: '', sessionError: '', sessionsLoading: false,
      renamingId: null, renameTitle: '', renameBusy: false, editingKey: '', editContent: '', copiedKey: '', copiedBlock: null,
      currentSession: null, messages: [], branches: {}, branchAnchorId: null, messagePage: 1, messageLastPage: 1, messageTotal: 0, loadingSession: false, loadingEarlier: false,
      input: '', attachments: [], uploading: false, atOpen: false, atIndex: 0, mention: null, handoffKey: '', handoffPosition: {}, stickToBottom: true,
      generating: false, preparingTurn: false, pendingTurn: null, syncingTurn: false, notice: { text: '', error: false },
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
      return this.activeAgent.security_level === 'L3' || this.currentSession?.security_level === 'L3'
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
    compacting() { return this.compactingSessions.includes(this.activeSessionId) },
    canCompact() {
      return this.bootReady && !!this.currentBranchHeadId && !this.compacting && !this.generating
        && !this.loadingSession && !this.loadingEarlier && !this.pendingTurn
    },
    businessContext() {
      const ref = this.currentSession || this.pendingContext
      if (!ref?.context_ref_id) return null
      const type = ref.context_ref_type === 'crm_opportunity' ? 'opportunity' : ref.context_ref_type
      return { type: contextLabels[type] || '业务', label: ref.context_label || '#' + ref.context_ref_id }
    },
    canApplyOrder() {
      return !!this.permissions.sales_order_create && this.$can('sales_order.create')
    },
    targetTypes() {
      return ['opportunity', 'customer'].filter(this.canFollowType)
    },
    streamLoading() { return this.loadingSession || (this.bootLoading && !this.bootReady) },
    builderAgent() {
      return { code: 'agent_builder', name: '对话创建智能体', security_level: 'L2', description: '告诉我想创建的智能体做什么、需要哪些信息，我会在对话中生成配置确认卡。' }
    },
    activeAgent() {
      if (this.selectedAgentCode === 'agent_builder') return this.builderAgent
      return this.agents.find(agent => agent.code === this.selectedAgentCode) || {
        code: this.selectedAgentCode, name: this.currentSession?.agent_name_snapshot || '简谈 AI · 通用助手',
        security_level: this.currentSession?.security_level || '', description: '选择下方智能体，开始一段新对话。'
      }
    },
    tagAgents() {
      const rank = agent => {
        if (agent.scope_type !== 'system') return builtinOrder.length + (agent.is_mine ? 1 : 2)
        const index = builtinOrder.indexOf(agent.code)
        return index < 0 ? builtinOrder.length : index
      }
      return this.agents.filter(agent => agent.scope_type === 'system' || agent.is_mine).sort((left, right) => rank(left) - rank(right))
    },
    atAgents() {
      const query = (this.mention?.query || '').toLocaleLowerCase()
      return [...this.tagAgents, this.builderAgent].filter(agent => agent.name.toLocaleLowerCase().includes(query))
    },
    quickPrompts() {
      if (this.selectedAgentCode === 'cost_advisor' && !this.isL3Mode) return []
      const configured = this.activeAgent.published_version?.quick_prompts || []
      const suggestions = Array.isArray(promptSuggestions[this.selectedAgentCode]) ? promptSuggestions[this.selectedAgentCode] : ['介绍一下你能帮我做什么']
      return [...new Set([...configured, ...suggestions])].slice(0, 4)
    },
    providers() { return this.runtime.providers || [] },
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
      const groups = ['今天', '昨天', '近 7 天', '更早'].map(label => ({ label, sessions: [] }))
      this.sessions.forEach(session => {
        const date = this.parseDate(session.last_message_at || session.created_at)
        const index = date >= today ? 0 : date >= yesterday ? 1 : date >= week ? 2 : 3
        groups[index].sessions.push(session)
      })
      return groups.filter(group => group.sessions.length)
    },
    canStartTurn() {
      return this.bootReady && this.runtime.configured && !this.generating && !this.compacting && !this.loadingSession && !this.loadingEarlier && !this.uploading && !this.pendingTurn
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
  created() {
    this.alive = true
    this.entryToken = localStorage.getItem('erp_token')
    this.requests = { bootstrap: 0, runtime: 0, sessions: 0, detail: 0, compression: 0, manager: 0, audit: 0, targets: 0 }
    this.localSequence = 0
    this.markdownCache = new Map()
    this.streamController = null
    this.readEntryContext(this.$route.query)
    this.loadBootstrap()
    this.loadSessions()
  },
  beforeRouteUpdate(to, from, next) {
    // 清理关联参数不重建组件。相同智能体再次带着业务对象进入时仍须隔离前一个会话。
    if (to.query.agent === from.query.agent && to.query.context_id && to.query.context_type) {
      if (this.generating || this.loadingSession || this.pendingTurn) {
        this.notify('请先完成当前对话后再切换关联对象。', true)
        return next(false)
      }
      this.pendingContext = null
      this.newConversation()
      this.readEntryContext(to.query)
    } else if (!to.query.context_id) this.pendingContext = null
    next()
  },
  mounted() {
    window.addEventListener('resize', this.onResize)
    document.addEventListener('click', this.onOutsideClick)
    document.addEventListener('keydown', this.onGlobalKeydown)
    window.addEventListener('scroll', this.onOverlayScroll, true)
    this.streamObserver = new ResizeObserver(this.onStreamScroll)
    this.streamObserver.observe(this.$refs.stream)
  },
  beforeDestroy() {
    this.alive = false
    this.clearAttachments()
    this.streamController?.abort()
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
      return card?.type === 'sales_order_prefill' || card?.type === 'crm_followup_prefill'
    },
    pagedCard(card) {
      const page = this.isPrefill(card) ? card.secondary_paged_tables : card
      return page?.type === 'paged_tables' && page.tables?.length ? page : null
    },
    isCurrentLogin() {
      // 另一标签页可能已切换账号，禁止用新账号给旧会话的卡片重新签上归属。
      if (this.entryToken && this.entryToken === localStorage.getItem('erp_token') && this.$can('ai.workspace.use')) return true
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
      this.closeHandoff()
      this.closeModelPanel()
      const narrow = window.innerWidth <= 1180
      if (narrow !== this.narrow) this.historyOpen = !narrow
      this.narrow = narrow
    },
    toggleHistory() {
      this.historyOpen = !this.historyOpen
      if (this.narrow) {
        this.atOpen = false
        this.$nextTick(() => {
          const target = this.historyOpen ? this.$refs.historyClose : this.$refs.historyToggle
          target?.focus({ preventScroll: true })
        })
      }
    },
    dismissHistory(event) {
      if (this.narrow && this.historyOpen && !event.target.closest('.history-toggle')) this.historyOpen = false
    },
    configureModel() {
      if (!this.$can('system.third_party_service.view')) return this.notify('当前账号缺少第三方服务查看权限，请联系管理员。', true)
      this.closeModelPanel()
      this.$router.push({ path: '/system/third-party-services', query: { service: 'crm_ai' } })
    },
    agentIcon(code) {
      return { general: 'el-icon-magic-stick', water_config: 'el-icon-water-cup', crm_reply: 'el-icon-chat-dot-round', daily_report: 'el-icon-data-analysis', mfg_insight: 'el-icon-setting', cost_advisor: 'el-icon-lock', agent_builder: 'el-icon-circle-plus-outline' }[code] || 'el-icon-user'
    },
    modelDescription(model) {
      return { 'deepseek-chat': '对话与查数主力', 'deepseek-reasoner': '深度推理', 'deepseek-flash': '极速响应' }[model] || '已配置的可用型号'
    },
    toggleModelPanel() { if (this.modelOpen) this.closeModelPanel(); else this.openModelPanel() },
    openModelPanel() {
      if (this.generating || !this.providers.length) return
      this.closeHandoff()
      this.hoveredProviderCode = this.selectedServiceCode || this.providers[0].service_code
      const anchor = this.$refs.modelTrigger.getBoundingClientRect()
      const width = Math.min(540, window.innerWidth - 32)
      const below = window.innerHeight - anchor.bottom - 24
      const above = anchor.top - 24
      const opensBelow = below >= Math.min(380, above)
      this.modelPosition = {
        transformOrigin: opensBelow ? 'top left' : 'bottom left',
        width: `${width}px`, left: `${Math.max(16, Math.min(anchor.left, window.innerWidth - width - 16))}px`,
        maxHeight: `${Math.max(0, Math.min(440, opensBelow ? below : above))}px`,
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
      if (!event.target.closest('.handoff-picker')) this.closeHandoff()
      if (!event.target.closest('.model-picker, .model-panel')) this.closeModelPanel()
    },
    onGlobalKeydown(event) {
      if (event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape') {
        if (this.narrow && this.historyOpen && event.target.closest?.('.history-track')) this.toggleHistory()
        this.closeHandoff()
        this.closeModelPanel(true)
        this.atOpen = false
        this.archiveId = ''
        this.dragDepth = 0
      }
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        if (this.generating || this.loadingSession || this.pendingTurn || this.previewImage || this.personalKbOpen || this.personalMemoryOpen || this.managerOpen || this.auditOpen || this.actionOpen || this.renameBusy) return
        this.newConversation()
        this.$nextTick(() => this.$refs.composer?.focus())
      }
    },
    openPersonalKb(mode) {
      if (!this.bootReady || !this.isCurrentLogin()) return
      this.closeModelPanel()
      this.closeHandoff()
      this.atOpen = false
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
      this.closeHandoff()
      this.atOpen = false
      this.extractSource = message ? { session_id: this.currentSession.id, message_id: message.id } : null
      this.personalMemoryOpen = true
    },
    applyRuntime(runtime) {
      this.runtime = runtime
      if (!this.activeProvider) this.selectedServiceCode = this.providers.find(provider => provider.service_code === runtime.service_code)?.service_code || this.providers[0]?.service_code || ''
      if (!this.providerModels.includes(this.selectedModelName)) this.selectProvider()
      if (this.modelOpen && !this.hoveredProvider) this.closeModelPanel()
    },
    async loadBootstrap({ runtimeOnly = false } = {}) {
      // 上传被拒后仅同步最新模型能力，不重置用户已选智能体、翻页和当前对话。
      const request = runtimeOnly ? this.requests.bootstrap : ++this.requests.bootstrap
      const runtimeRequest = ++this.requests.runtime
      const previousQuota = this.personalKb
      const previousMemory = this.personalMemory
      if (!runtimeOnly) {
        this.bootLoading = true
        this.bootError = ''
      }
      try {
        const data = unwrap(await getAiBootstrap())
        if (!this.alive || request !== this.requests.bootstrap) return
        if (runtimeRequest === this.requests.runtime) this.applyRuntime(data.runtime)
        const costRevoked = this.permissions.cost_analyze && !data.permissions?.cost_analyze
        if (runtimeOnly && !costRevoked) return
        const wasCost = this.isL3Mode
        this.permissions = data.permissions || {}
        // 智能体发布也会刷新工作台，迟到的响应不能覆盖弹窗刚同步的配额。
        if (data.personal_kb && this.personalKb === previousQuota) this.personalKb = data.personal_kb
        if (this.personalMemory === previousMemory) this.personalMemory = data.personal_memory || emptyMemory()
        this.agents = data.agents.data || []
        this.tools = data.tools || []
        this.agentPage = Math.max(1, Math.ceil((data.agents.to || this.agents.length) / 10))
        this.agentLastPage = Math.max(1, Math.ceil((data.agents.total || this.agents.length) / 10))
        this.bootReady = true
        // 刷新目录发现参谋已不可用时，不能把机密草稿留给自动选中的普通助手。
        if (wasCost && !this.authorizedCostAgent) {
          this.newConversation()
        } else if (!this.currentSession && !this.agents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') {
          this.selectedAgentCode = this.defaultAgentCode()
        }
        if (costRevoked) {
          this.loadSessions()
          if (this.managerOpen) this.loadManagedAgents()
          if (this.auditOpen) this.loadAudit()
        }
      } catch (error) { if (!runtimeOnly && this.alive && request === this.requests.bootstrap) this.bootError = this.errorText(error) }
      finally { if (!runtimeOnly && this.alive && request === this.requests.bootstrap) this.bootLoading = false }
    },
    async loadMoreAgents() {
      if (this.loadingMoreAgents) return
      const bootstrapVersion = this.requests.bootstrap
      this.loadingMoreAgents = true
      try {
        const data = unwrap(await listAiAgents({ page: this.agentPage + 1, per_page: 10 }))
        if (!this.alive || bootstrapVersion !== this.requests.bootstrap) return
        this.agents = Array.from(new Map([...this.agents, ...data.data].map(agent => [agent.id, agent])).values())
        this.agentPage = data.current_page
        this.agentLastPage = data.last_page
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.loadingMoreAgents = false }
    },
    async loadSessions() {
      const request = ++this.requests.sessions
      this.sessionsLoading = true
      this.sessionError = ''
      try {
        const page = unwrap(await listAiSessions({ page: this.sessionPage, keyword: this.sessionQuery }))
        if (!this.alive || request !== this.requests.sessions) return
        this.sessions = page.data
        this.sessionTotal = page.total
        if (this.sessionPage > page.last_page) { this.sessionPage = Math.max(1, page.last_page); return this.loadSessions() }
      } catch (error) { if (this.alive && request === this.requests.sessions) this.sessionError = this.errorText(error) }
      finally { if (this.alive && request === this.requests.sessions) this.sessionsLoading = false }
    },
    searchSessions() { this.sessionQuery = this.sessionKeyword.trim(); this.sessionPage = 1; this.loadSessions() },
    clearSessionSearch() { this.sessionKeyword = ''; this.searchSessions() },
    changeSessionPage(page) { this.sessionPage = page; this.loadSessions() },
    startRename(session) {
      if (this.generating || this.loadingSession || this.renameBusy) return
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
        if (!this.alive) return
        // 重命名响应不含按分支计算的压缩状态。
        if (this.currentSession?.id === session.id) Object.assign(this.currentSession, updated)
        this.sessions = this.sessions.map(row => row.id === session.id ? updated : row)
        this.renamingId = null
        this.notify('对话已重命名')
        await this.loadSessions()
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.renameBusy = false }
    },
    normalizeMessage(message) {
      const row = { reasoning_content: '', content: '', error_message: '', model_name: '', structured_card_json: null, branch_index: 1, status: 'completed', streaming: false, ...message,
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
    initializeBranches(keepSelections = false) {
      const byId = new Map(this.messages.map(message => [message.id, message]))
      let last = this.messages.slice().sort((left, right) => Number(right.id) - Number(left.id))[0]
      if (!keepSelections) this.branchAnchorId = last?.id || null
      const visited = new Set()
      while (last && !visited.has(last.id)) {
        visited.add(last.id)
        const key = this.branchKey(last)
        if (!keepSelections || this.branches[key] === undefined) this.$set(this.branches, key, last.id)
        last = byId.get(last.parent_id)
      }
    },
    async openSession(session) {
      if (this.generating || this.loadingSession) return
      const request = ++this.requests.detail
      this.loadingSession = true
      this.loadingEarlier = false
      try {
        const data = unwrap(await getAiSession(session.id, { per_page: 10 }))
        if (!this.alive || request !== this.requests.detail) return
        this.clearContext()
        this.messages = data.messages.data.map(this.normalizeMessage)
        this.branches = {}
        this.initializeBranches()
        this.applySessionDetail(data)
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        this.selectedAgentCode = data.session.agent_code
        this.handoffDraft = false
        this.pendingTurn = null
        this.clearAttachments()
        this.input = ''
        this.atOpen = false
        this.mention = null
        this.handoffKey = ''
        this.closeModelPanel()
        this.cancelEdit()
        this.cancelRename()
        this.notice.text = ''
        this.markdownCache.clear()
        if (this.narrow) this.historyOpen = false
        this.scrollToBottom(true)
        this.resizeComposer()
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { if (this.alive && request === this.requests.detail) this.loadingSession = false }
    },
    async loadEarlier() {
      if (this.loadingEarlier || this.generating || !this.currentSession) return
      const request = this.requests.detail
      const sessionId = this.currentSession.id
      const viewport = this.$refs.stream
      const oldHeight = viewport.scrollHeight
      const oldTop = viewport.scrollTop
      this.loadingEarlier = true
      try {
        const data = unwrap(await getAiSession(sessionId, { page: this.messagePage + 1, per_page: 10 }))
        if (!this.alive || request !== this.requests.detail || this.currentSession?.id !== sessionId) return
        const previousHead = this.currentBranchHeadId
        const ids = new Set(this.messages.map(message => message.id))
        this.messages = [...data.messages.data.filter(message => !ids.has(message.id)).map(this.normalizeMessage), ...this.messages]
        this.initializeBranches(true)
        if (this.currentBranchHeadId !== previousHead) this.refreshCompression(true)
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        await this.$nextTick()
        viewport.scrollTop = oldTop + viewport.scrollHeight - oldHeight
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { if (request === this.requests.detail) this.loadingEarlier = false }
    },
    defaultAgentCode() {
      return this.agents.find(agent => agent.security_level !== 'L3')?.code || 'agent_builder'
    },
    newConversation() {
      if (this.generating || this.loadingSession) return
      this.requests.detail++
      this.currentSession = null
      this.clearContext()
      this.messages = []
      this.branches = {}
      this.branchAnchorId = null
      this.pendingTurn = null
      this.handoffDraft = false
      this.messagePage = 1
      this.messageLastPage = 1
      this.messageTotal = 0
      this.loadingEarlier = false
      this.clearAttachments()
      this.input = ''
      this.atOpen = false
      this.mention = null
      this.handoffKey = ''
      this.closeModelPanel()
      this.cancelEdit()
      this.cancelRename()
      this.showScrollBottom = false
      this.stickToBottom = true
      this.dragDepth = 0
      this.notice.text = ''
      this.markdownCache.clear()
      if (!this.agents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') this.selectedAgentCode = this.defaultAgentCode()
      if (this.narrow) this.historyOpen = false
      this.resizeComposer()
    },
    chooseAgent(agent) {
      if (this.generating || this.loadingSession || agent.code === this.selectedAgentCode) return
      if (this.pendingTurn || this.syncingTurn) { this.notify('请先刷新对话确认本轮已保存，再切换智能体。'); return }
      const hasConversation = !!this.currentSession || this.messages.length > 0
      const toCost = agent.security_level === 'L3'
      if (toCost !== this.isL3Mode && this.uploading) return this.notify('请等待附件解析完成后再切换智能体。', true)
      // 接力会先生成一段可编辑草稿。再次用 Tag 或 @ 切换时，不能把这段结论间接送进成本对话。
      if (!hasConversation && toCost && this.handoffDraft && this.input.trim()) {
        return this.notify('接力结论不能带入成本分析，请清空输入框或开启新对话。', true)
      }
      if (!hasConversation && this.isL3Mode && (this.input.trim() || this.attachments.length)) {
        return this.notify('为保护成本资料，请先清空草稿并移除附件，或开启新对话后再切换。', true)
      }
      if (hasConversation) this.newConversation()
      const archives = toCost ? this.attachments.filter(file => file.metadata.kind === 'archive') : []
      archives.forEach(this.removeAttachment)
      if (toCost !== this.isL3Mode) this.notice.text = ''
      this.selectedAgentCode = agent.code
      this.atOpen = false
      this.mention = null
      if (archives.length) this.notify('已移除暂存的压缩包。成本分析对话请直接上传文档或图片。')
      else this.notify(hasConversation ? `已为「${agent.name}」开启新对话，原对话保留在历史中` : `已切换至「${agent.name}」`)
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    handoffAgents(message) {
      if (this.isL3Mode || message.agent_code === 'cost_advisor') return []
      return this.tagAgents.filter(agent => agent.security_level !== 'L3' && agent.code !== this.selectedAgentCode && agent.code !== message.agent_code)
    },
    closeHandoff() { this.handoffKey = '' },
    onOverlayScroll(event) {
      if (!event.target.closest?.('.handoff-options')) this.closeHandoff()
      if (!event.target.closest?.('.model-panel')) this.closeModelPanel()
    },
    toggleHandoff(message, event) {
      if (this.handoffKey === message._key) { this.closeHandoff(); return }
      this.closeModelPanel()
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
      this.handoffKey = message._key
    },
    handoffConclusion(message, agent) {
      if (this.generating || this.loadingSession || this.pendingTurn || this.syncingTurn || !this.handoffAgents(message).some(item => item.code === agent.code)) return
      const text = this.messageText(message).replace(/^\s*(?:#{1,6}\s+|>\s*|[-*+]\s+)/gm, '')
        .replace(/\*\*|__/g, '').replace(/^[ \t]+|[ \t]+$/gm, '').replace(/\n{3,}/g, '\n\n').trim()
      if (!text) return
      const characters = Array.from(text)
      const summary = characters.length > 600 ? characters.slice(0, 599).join('') + '…' : text
      this.newConversation()
      this.selectedAgentCode = agent.code
      this.handoffDraft = true
      this.input = `参考以下前序结论，请继续处理：\n${summary.split('\n').map(line => `> ${line}`).join('\n')}`
      this.notify(`已带入结论至「${agent.name}」，核对后即可发送`)
      this.resizeComposer()
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    updateMention() {
      const cursor = this.$refs.composer?.selectionStart ?? this.input.length
      const match = this.input.slice(0, cursor).match(/(?:^|\s)@([^@\s]*)$/)
      this.mention = match ? { start: cursor - match[1].length - 1, end: cursor, query: match[1] } : null
      this.atOpen = !!match
      this.atIndex = 0
    },
    onInput() {
      if (!this.input.trim()) this.handoffDraft = false
      this.updateMention()
      this.resizeComposer()
    },
    toggleAt() { this.mention = null; this.atIndex = 0; this.atOpen = !this.atOpen; this.$nextTick(() => this.$refs.composer?.focus()) },
    pickAtAgent(agent) {
      if (this.generating || this.loadingSession || this.pendingTurn || this.syncingTurn) return
      if (this.mention) this.input = this.input.slice(0, this.mention.start) + this.input.slice(this.mention.end)
      this.mention = null
      this.atOpen = false
      this.chooseAgent(agent)
      this.resizeComposer()
    },
    onComposerKeydown(event) {
      if (event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape') { this.atOpen = false; return }
      if (this.atOpen && this.atAgents.length && ['ArrowUp', 'ArrowDown'].includes(event.key)) {
        event.preventDefault()
        this.atIndex = (this.atIndex + (event.key === 'ArrowDown' ? 1 : -1) + this.atAgents.length) % this.atAgents.length
        this.$nextTick(() => this.$el.querySelector('.at-option.highlighted')?.scrollIntoView({ block: 'nearest' }))
        return
      }
      if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault()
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
      if (force) this.stickToBottom = true
      this.$nextTick(() => {
        const stream = this.$refs.stream
        if (!this.alive || !stream) return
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
          else this.notify('请先在第三方服务中配置并启用可用的 AI 模型。', true)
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
    clearAttachments() {
      this.archiveId = ''
      this.attachments.forEach(file => { if (file.previewUrl) URL.revokeObjectURL(file.previewUrl) })
      this.attachments = []
    },
    quickSend(prompt) { if (this.canStartTurn) { this.input = prompt; this.sendMessage() } },
    sendMessage() {
      if (!this.canStartTurn || this.editingKey || !this.input.trim() && !this.attachments.length) return
      this.runTurn({ content: this.input.trim(), parent_id: this.currentBranchHeadId })
    },
    applySessionDetail({ session, messages }) {
      this.currentSession = session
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
        if (!this.alive || this.currentSession !== session || request !== this.requests.compression) return
        if (!this.conversation.some(row => row.message.id === head)) return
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
      this.compactingSessions.push(id)
      try {
        const result = unwrap(await compactAiSession(id, {
          parent_id: head, service_code: this.selectedServiceCode, model_override: this.selectedModelName
        }))
        if (!this.alive || this.activeSessionId !== id || !this.isCurrentLogin()) return
        if (head !== this.currentBranchHeadId) {
          // 两条分支可能共享压缩终点，只能重新询问当前分支。
          if (result.compressed) this.refreshCompression()
          return
        }
        if (!result.compressed) return this.notify(result.reason || '当前对话较短，暂无需压缩。')
        this.requests.compression++
        this.$set(this.currentSession, 'context_compression', {
          has_summary: true, compressed_count: result.total_compressed_count, upto_message_id: result.upto_message_id
        })
        this.scrollToBottom()
        this.notify(`已压缩较早的 ${result.compressed_count} 条对话（${result.summary_chars} 字前情摘要），继续聊不会忘掉开头内容`)
      } catch (error) {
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
        return this.runTurn({ content: user.content, parent_id: user.parent_id == null ? 0 : user.parent_id }, true)
      }
      this.runTurn({ regenerate: true, parent_id: message.parent_id })
    },
    selectBranch(row, direction) {
      const target = row.branches[row.branchIndex + direction]
      if (!target || this.generating || this.pendingTurn) return
      this.cancelEdit()
      this.closeHandoff()
      this.$set(this.branches, this.branchKey(row.message), target.id)
      this.branchAnchorId = target.id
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
      this.runTurn({ content: this.editContent.trim(), parent_id: message.parent_id == null ? 0 : message.parent_id }, true)
    },
    isConnecting(message) { return message.streaming && !message.content && !message.reasoning_content && !message.tool_trace_json.length && !message.error_message },
    async runTurn(turn, editing = false) {
      if (!this.canStartTurn || !this.isCurrentLogin()) return
      if (this.isL3Mode && this.attachments.some(file => file.metadata.kind === 'archive')) return this.notify(costArchiveNotice, true)
      if (this.attachments.some(file => file.expires_at <= Date.now())) { this.notify('附件已过期，请移除后重新上传。', true); return }
      const controller = new AbortController()
      this.streamController = controller
      this.generating = true
      this.preparingTurn = true
      this.atOpen = false
      this.archiveId = ''
      this.closeModelPanel()
      this.closeHandoff()
      this.notice.text = ''
      const files = this.attachments.slice()
      const agent = this.activeAgent
      const model = { service_code: this.selectedServiceCode, model_override: this.selectedModelName }
      let user = null
      let assistant = null
      let launched = false
      let gotMeta = false
      let gotDone = false
      let autoCompressed = false
      const previousAgent = this.conversation.find(row => row.message._key === this.lastAssistantKey)?.message.agent_code
      const changingBranch = editing || turn.regenerate || (previousAgent && previousAgent !== agent.code)
      const parent = turn.parent_id === 0 ? null : turn.parent_id
      const turnBranchKey = this.branchKey({ role: turn.regenerate ? 'assistant' : 'user', parent_id: parent })
      const previousBranch = this.branches[turnBranchKey]
      const previousAnchorId = this.branchAnchorId
      const previousEditingKey = this.editingKey
      const lastKnownId = Math.max(0, ...this.messages.map(message => Number(message.id) || 0))
      try {
        if (!this.currentSession) {
          const payload = { agent_code: agent.code }
          if (this.pendingContext) {
            payload.context_ref_type = this.pendingContext.context_ref_type
            payload.context_ref_id = this.pendingContext.context_ref_id
          }
          const session = unwrap(await createAiSession(payload))
          if (!this.alive) return
          this.currentSession = session
          this.clearContext()
        }
        if (controller.signal.aborted || !this.alive) return
        if (changingBranch) {
          // 编辑和重新生成可能在压缩终点之前分叉，不能沿用原分支的标识。
          this.requests.compression++
          this.$set(this.currentSession, 'context_compression', null)
        }
        if (!turn.regenerate) {
          const branchIndex = Math.max(0, ...this.messages.filter(message => message.role === 'user' && message.parent_id === parent).map(message => message.branch_index || 1)) + 1
          const defaultPrompt = files.some(file => file.metadata.kind === 'archive') ? '请逐个分析压缩包内的文件及本轮其他资料，并标明出处。'
            : files.some(usesVision) ? '请分析本轮所附图片和资料。' : '请分析所附文档。'
          user = this.normalizeMessage({ id: `local-user-${++this.localSequence}`, role: 'user', content: turn.content || defaultPrompt, parent_id: parent, branch_index: branchIndex,
            attachments_json: files.map(file => file.metadata), created_at: new Date().toISOString() })
          this.messages.push(user)
          this.$set(this.branches, turnBranchKey, user.id)
          if (editing) this.editingKey = ''
        }
        const parentId = turn.regenerate ? turn.parent_id : user.id
        const branchIndex = Math.max(0, ...this.messages.filter(message => message.role === 'assistant' && message.parent_id === parentId).map(message => message.branch_index || 1)) + 1
        assistant = this.normalizeMessage({ id: `local-assistant-${++this.localSequence}`, role: 'assistant', parent_id: parentId, branch_index: branchIndex,
          streaming: true, status: 'generating', agent_code: agent.code, agent_name_snapshot: agent.name, created_at: new Date().toISOString() })
        this.messages.push(assistant)
        this.preparingTurn = false
        this.$set(this.branches, this.branchKey(assistant), assistant.id)
        this.branchAnchorId = assistant.id
        this.scrollToBottom(true)
        launched = true
        await streamAiMessage(this.currentSession.id, { ...turn, agent_code: agent.code, attachment_ids: files.map(file => file.extraction_id),
          ...model }, {
          signal: controller.signal,
          onEvent: (event, payload) => {
            if (!this.alive || controller.signal.aborted) return
            if (event === 'meta') {
              gotMeta = true
              if (user) {
                user.id = payload.user_message_id
                if (Array.isArray(payload.attachments_json)) user.attachments_json = payload.attachments_json
                this.$set(this.branches, this.branchKey(user), user.id)
              }
              assistant.parent_id = payload.parent_id
              assistant.branch_index = payload.branch_index
              this.$set(this.branches, this.branchKey(assistant), assistant.id)
              if (!turn.regenerate && !editing) this.input = ''
              this.clearAttachments()
              this.resizeComposer()
            } else if (event === 'delta') assistant.content += payload.text || ''
            else if (event === 'reasoning') assistant.reasoning_content += payload.text || ''
            else if (event === 'tool_start') assistant.tool_trace_json.push({ ...payload, running: true })
            else if (event === 'tool_done') {
              if (payload.tool === 'ai.context.compress' && payload.ok === true) autoCompressed = true
              const index = assistant.tool_trace_json.findIndex(trace => trace.running && trace.tool === payload.tool)
              if (index < 0) assistant.tool_trace_json.push(payload)
              else this.$set(assistant.tool_trace_json, index, { ...payload, running: false })
            } else if (event === 'structured_card') {
              assistant.structured_card_json = payload
              this.prepareDraft(assistant)
            } else if (event === 'error') assistant.error_message = payload.message || '本轮生成未完成。'
            else if (event === 'done') {
              gotDone = true
              assistant.streaming = false
              assistant.status = payload.status
              assistant.model_name = payload.model_name || ''
              if (payload.message_id) {
                assistant.id = payload.message_id
                this.branchAnchorId = assistant.id
                assistant.parent_id = payload.parent_id
                assistant.branch_index = payload.branch_index
                if (user && payload.parent_id) { user.id = payload.parent_id; this.$set(this.branches, this.branchKey(user), user.id) }
                this.$set(this.branches, this.branchKey(assistant), assistant.id)
                this.messageTotal += turn.regenerate ? 1 : 2
                // tool_done 只有本次增量，归档摘要还可能挂在本轮回复上，须等正式 ID 回填后读取累计值。
                if (autoCompressed || changingBranch) this.refreshCompression()
                if (!gotMeta) {
                  if (!turn.regenerate && !editing) this.input = ''
                  this.clearAttachments()
                  this.resizeComposer()
                }
              } else {
                this.messages = this.messages.filter(message => message !== assistant && message !== user)
                this.notify(assistant.error_message || '本轮未保存，请检查后重试。', true)
              }
            }
            this.scrollToBottom()
          }
        })
      } catch (error) {
        if (!this.alive) return
        if (assistant) {
          assistant.status = error.name === 'AbortError' ? 'stopped' : 'failed'
          if (error.name !== 'AbortError') assistant.error_message = this.errorText(error)
          // HTTP 校验失败发生在建消息前，可直接重试；断流可能已经落库，禁止自动重发造成重复对话。
          if (error.status && !gotMeta) {
            this.messages = this.messages.filter(message => message !== assistant && message !== user)
            this.notifyAttachmentError(error, files.some(usesVision))
          }
        } else if (error.name !== 'AbortError') this.notify(this.errorText(error), true)
      } finally {
        if (this.alive) {
          if (assistant) {
            assistant.streaming = false
            assistant.tool_trace_json = assistant.tool_trace_json.map(trace => trace.running ? { ...trace, running: false, interrupted: true } : trace)
          }
          this.generating = false
          this.preparingTurn = false
          this.streamController = null
          if (launched && !gotDone && assistant && this.messages.includes(assistant)) {
            if (assistant.status === 'generating') assistant.status = 'failed'
            this.pendingTurn = { assistantKey: assistant._key, userKey: user?._key, userId: gotMeta ? assistant.parent_id : turn.regenerate ? turn.parent_id : null,
              branchIndex: assistant.branch_index, lastKnownId, previousParentId: turn.parent_id, content: user?.content, regenerate: !!turn.regenerate, editing, gotMeta }
            await this.syncPendingTurn()
          }
          if (assistant && !this.messages.includes(assistant)) {
            if (previousBranch === undefined) this.$delete(this.branches, turnBranchKey)
            else this.$set(this.branches, turnBranchKey, previousBranch)
            this.branchAnchorId = previousAnchorId
            if (changingBranch) this.refreshCompression()
            if (editing) { this.editingKey = previousEditingKey; this.$nextTick(() => this.$refs.messageEditor?.[0]?.focus()) }
          }
          // 新增消息会改变倒序分页偏移，重新从第一页扩展时按 ID 去重。
          this.messageLastPage = Math.max(1, Math.ceil(this.messageTotal / 10))
          this.messagePage = this.messages.filter(message => this.isServerId(message.id)).length >= this.messageTotal ? this.messageLastPage : 1
          this.loadSessions()
          this.scrollToBottom()
        }
      }
    },
    stopGeneration() { this.streamController?.abort() },
    async syncPendingTurn() {
      if (!this.pendingTurn || !this.currentSession || this.syncingTurn) return
      const pending = this.pendingTurn
      const sessionId = this.currentSession.id
      this.syncingTurn = true
      try {
        const data = unwrap(await getAiSession(sessionId, { per_page: 10 }))
        if (!this.alive || this.currentSession?.id !== sessionId || this.pendingTurn !== pending) return
        // meta 帧也可能丢失；只在本次请求之后出现、正文和父节点唯一匹配时认领用户消息。
        if (!pending.userId && pending.userKey) {
          const candidates = data.messages.data.filter(message => message.role === 'user' && message.id > pending.lastKnownId
            && message.content === pending.content && (pending.previousParentId === 0 ? message.parent_id == null : !pending.previousParentId || message.parent_id === pending.previousParentId))
          if (candidates.length === 1) {
            pending.userId = candidates[0].id
            const localUser = this.messages.find(message => message._key === pending.userKey)
            if (localUser) { Object.assign(localUser, this.normalizeMessage({ ...candidates[0], _key: localUser._key })); this.$set(this.branches, this.branchKey(localUser), localUser.id) }
          }
        }
        const savedAnswers = data.messages.data.filter(message => message.role === 'assistant' && message.id > pending.lastKnownId
          && message.parent_id === pending.userId && (!pending.gotMeta || message.branch_index === pending.branchIndex))
        const saved = savedAnswers.length === 1 ? savedAnswers[0] : null
        if (!saved) { this.notify('服务端尚未确认本轮保存，请稍后再刷新对话。', true); return }
        const local = this.messages.find(message => message._key === pending.assistantKey)
        if (local) Object.assign(local, this.normalizeMessage({ ...saved, _key: local._key }))
        this.$set(this.branches, this.branchKey(saved), saved.id)
        this.branchAnchorId = saved.id
        this.pendingTurn = null
        this.applySessionDetail(data)
        this.messagePage = 1
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        if (!pending.regenerate && !pending.editing) this.input = ''
        this.clearAttachments()
        this.resizeComposer()
        this.notify('已确认本轮保存，可以继续对话。')
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.syncingTurn = false }
    },
    messageText(message) { return message.role === 'assistant' ? stripAgentDraft(message.content) : message.content },
    messageHtml(message) {
      const cached = this.markdownCache.get(message._key)
      if (cached?.source === message.content) return cached.html
      const html = renderAiMarkdown(message.content, { stripDraft: true })
      this.markdownCache.set(message._key, { source: message.content, html })
      return html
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
    openManager() { this.closeModelPanel(); this.closeHandoff(); this.managerOpen = true; this.loadManagedAgents() },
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
      if (type === 'editAgent' && !this.actionForm.name.trim()) { this.actionError = '名称不能为空。'; return }
      if (type === 'editAgent' && !this.actionForm.system_prompt.trim()) { this.actionError = '系统指引不能为空。'; return }
      this.actionBusy = true
      this.actionError = ''
      try {
        if (type === 'deleteSession') {
          await deleteAiSession(target.id)
          if (this.currentSession?.id === target.id) this.newConversation()
          await this.loadSessions()
        } else {
          if (type === 'deleteAgent') await deleteAiAgent(target.id, target.business_version)
          else await updateAiAgent(target.id, {
            business_version: target.business_version, name: this.actionForm.name.trim(),
            system_prompt: this.actionForm.system_prompt.trim(), tool_codes: this.validAgentTools(this.actionForm.tool_codes)
          })
          await Promise.all([this.loadManagedAgents(), this.loadBootstrap()])
        }
        this.actionOpen = false
      } catch (error) { this.actionError = this.errorText(error) }
      finally { this.actionBusy = false }
    },
    openAudit() { if (this.permissions.audit_view) { this.closeModelPanel(); this.closeHandoff(); this.auditOpen = true; this.loadAudit() } },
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
  --chat-hover: #00763f;
  --chat-soft: #f0fdf4;
  --chat-tint: #edf7f0;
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
  padding: 10px 66px 10px 10px;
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

.history-agent {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 3px 6px;
}

.history-agent .level-badge {
  padding-inline: 5px;
  line-height: 16px;
  font-size: 10px;
}
.history-actions {
  position: absolute;
  right: 5px;
  top: 50%;
  transform: translateY(-50%);
  display: flex;
  justify-content: flex-end;
  gap: 3px;
  padding: 0;
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.18s;
}
.history-item:hover .history-actions,
.history-item.selected .history-actions,
.history-item:focus-within .history-actions {
  opacity: 1;
  pointer-events: auto;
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
.agent-title {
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
.chat-stream summary {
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
.chat-stream summary:hover {
  background: var(--chat-tint);
}
.chat-stream summary::-webkit-details-marker {
  display: none;
}
.chat-stream summary > i {
  flex: none;
}
.chat-stream summary > .el-icon-arrow-down {
  margin-left: auto;
  font-size: 11px;
  transition: transform .2s var(--chat-ease);
}
.chat-stream details[open] > summary > .el-icon-arrow-down {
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
}
.input-tools,
.send-actions {
  max-width: 100%;
  flex-wrap: wrap;
}
.send-actions {
  margin-left: auto;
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
    padding-block: 4px;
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
@media (max-width: 780px) {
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
