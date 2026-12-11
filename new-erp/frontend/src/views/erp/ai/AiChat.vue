<template>
  <div class="ai-workspace" :class="{ 'history-visible': historyOpen }">
    <transition name="toast"><div v-if="toast.text" class="capsule-toast" role="status"><i class="el-icon-circle-check" aria-hidden="true"></i><span>{{ toast.text }}</span></div></transition>
    <aside v-show="historyOpen" class="history-panel" aria-label="会话历史">
      <div class="history-top">
        <button class="ai-button primary new-chat" :disabled="generating || loadingSession" @click="newConversation">+ 开启新对话</button>
        <form class="search-row" @submit.prevent="searchSessions">
          <div class="history-search"><input v-model="sessionKeyword" class="ai-input" maxlength="160" placeholder="搜索历史对话 / 关联单据" aria-label="搜索历史对话"><button v-if="sessionKeyword" type="button" class="icon-button search-clear" aria-label="清空搜索" @click="clearSessionSearch">×</button></div>
          <button class="icon-button" aria-label="查询会话" :disabled="sessionsLoading" title="查询" type="submit"><i class="el-icon-search"></i></button>
        </form>
      </div>
      <div class="history-list" :aria-busy="sessionsLoading">
        <p v-if="sessionsLoading" class="empty-note"><i class="green-spinner"></i> 加载会话…</p>
        <p v-else-if="sessionError" class="error-text">{{ sessionError }} <button class="text-button" @click="loadSessions">重试</button></p>
        <p v-else-if="!sessions.length" class="empty-note">暂无历史对话</p>
        <section v-for="group in sessionGroups" :key="group.label" class="history-group">
          <h2>{{ group.label }}</h2>
          <article v-for="session in group.sessions" :key="session.id" class="history-item" :class="{ selected: currentSession && currentSession.id === session.id }">
          <form v-if="renamingId === session.id" class="inline-rename" @submit.prevent="saveRename(session)">
            <input ref="renameInput" v-model="renameTitle" class="ai-input" maxlength="160" aria-label="重命名会话，回车保存，Esc 取消" :disabled="renameBusy" @keydown.esc.stop.prevent="cancelRename" @keydown.enter="ignoreComposingEnter" @blur="cancelRename">
            <small>{{ renameBusy ? '保存中…' : 'Enter 保存 · Esc 取消' }}</small>
          </form>
          <button v-else class="history-open" :disabled="generating || loadingSession || renameBusy" @click="openSession(session)">
            <strong :title="session.title">{{ session.title }}</strong>
            <span>{{ session.agent_name_snapshot }}</span>
          </button>
          <div v-if="renamingId !== session.id" class="history-actions">
            <button class="icon-button" :disabled="generating || loadingSession || renameBusy" title="重命名" aria-label="重命名会话" @click="startRename(session)"><i class="el-icon-edit"></i></button>
            <button class="icon-button danger-text" :disabled="generating || loadingSession || renameBusy" title="删除" aria-label="删除会话" @click="showAction('deleteSession', session)"><i class="el-icon-delete"></i></button>
          </div>
        </article>
        </section>
      </div>
      <div class="history-foot">
        <span>共 {{ sessionTotal }} 条 · 10 条/页</span>
        <el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :total="sessionTotal" :current-page="sessionPage" :disabled="sessionsLoading" @current-change="changeSessionPage" />
      </div>
    </aside>

    <main class="chat-shell">
      <header class="chat-topbar">
        <div class="topbar-identity">
          <button class="icon-button history-toggle" :aria-expanded="String(historyOpen)" :title="historyOpen ? '收起会话历史' : '展开会话历史'" aria-label="切换会话历史" @click="historyOpen = !historyOpen"><i class="el-icon-s-fold"></i></button>
          <strong class="agent-title">{{ activeAgent.name }}</strong>
          <span v-if="activeAgent.security_level" class="level-badge">{{ activeAgent.security_level }}</span>
          <button ref="modelTrigger" class="model-picker" :disabled="generating || !providers.length" aria-haspopup="dialog" :aria-expanded="String(modelOpen)" aria-controls="ai-model-panel" aria-label="选择模型服务商与具体型号" @click.stop="toggleModelPanel" @keydown.down.prevent="openModelPanel">
            <span class="provider-name">{{ activeProvider ? activeProvider.name : bootLoading ? '加载模型…' : '暂无服务商' }}</span><span class="model-divider" aria-hidden="true">/</span><span class="model-name">{{ selectedModelName || '暂无可用型号' }}</span><i class="el-icon-arrow-down" aria-hidden="true"></i>
          </button>
        </div>
        <div class="topbar-actions">
          <button v-if="!historyOpen" class="ai-button" :disabled="generating || loadingSession" @click="newConversation">+ 新对话</button>
          <button class="ai-button" :disabled="!bootReady" @click="openManager">管理智能体</button>
          <button v-if="permissions.audit_view" class="ai-button" @click="openAudit">调用审计</button>
          <button v-if="bootReady && !runtime.configured && $can('system.third_party_service.view')" class="ai-button" @click="configureModel">配置模型</button>
        </div>
      </header>
      <div v-if="bootReady && !runtime.configured" class="configuration-notice">
        <span>当前尚未启用 AI 模型服务，请先在「系统管理 → 第三方服务」启用 DeepSeek 或其他模型后即可对话</span>
        <button v-if="$can('system.third_party_service.view')" class="text-button" @click="configureModel">前往配置</button>
      </div>
      <div v-if="bootError" class="notice error-text" role="alert">{{ bootError }} <button class="text-button" :disabled="bootLoading" @click="loadBootstrap">重新加载</button></div>
      <div v-if="notice.text" class="notice" :class="{ 'error-text': notice.error }" role="status">
        <span>{{ notice.text }}</span><button class="icon-button" aria-label="关闭提示" @click="notice.text = ''">×</button>
      </div>
      <div v-if="pendingTurn" class="configuration-notice" role="status">
        <span>已保留本轮内容，保存状态待确认。刷新后再继续对话。</span>
        <button class="text-button" :disabled="syncingTurn" @click="syncPendingTurn">{{ syncingTurn ? '正在确认…' : '刷新对话' }}</button>
      </div>

      <div class="stream-area">
      <section ref="stream" class="chat-stream" aria-label="对话消息" :aria-busy="generating || loadingSession" @scroll="onStreamScroll">
        <div v-if="loadingSession || bootLoading && !bootReady" class="empty-note"><i class="green-spinner"></i> 加载中…</div>
        <button v-if="messagePage < messageLastPage" class="text-button load-earlier" :disabled="loadingEarlier || generating" @click="loadEarlier">{{ loadingEarlier ? '正在加载…' : '加载更早消息' }}</button>
        <div v-if="!loadingSession && !messages.length && !generating" class="welcome">
          <div class="avatar assistant welcome-avatar"><i :class="agentIcon(activeAgent.code)" aria-hidden="true"></i></div>
          <h1>{{ activeAgent.name }}</h1>
          <p>{{ activeAgent.description || '直接说出你的问题，或上传文档一起分析。' }}</p>
          <div class="welcome-capabilities">
            <span class="capability-label">当前可实时查询的 ERP 数据</span>
            <div v-if="activeTools.length" class="capability-pills"><span v-for="tool in activeTools" :key="tool.code"><i class="el-icon-connection" aria-hidden="true"></i>{{ tool.name }}</span></div>
            <small v-else>{{ selectedAgentCode === 'agent_builder' ? '通过对话配置智能体，确认发布后使用挂载能力' : '当前智能体暂无可用的 ERP 查询工具，可直接对话或分析文档' }}</small>
          </div>
          <div class="quick-prompts">
            <button v-for="(prompt, index) in quickPrompts" :key="prompt" class="prompt-pill" :disabled="!canStartTurn" @click="quickSend(prompt)"><i :class="['prompt-icon', ['el-icon-document', 'el-icon-chat-line-round', 'el-icon-data-analysis', 'el-icon-connection'][index % 4]]" aria-hidden="true"></i><span>{{ prompt }}</span><i class="el-icon-top-right prompt-arrow" aria-hidden="true"></i></button>
          </div>
        </div>
        <article v-for="row in conversation" :key="row.message._key" class="message-row" :class="[row.message.role, { 'last-assistant': row.message._key === lastAssistantKey, editing: editingKey === row.message._key }]">
          <div class="avatar" :class="row.message.role">{{ row.message.role === 'user' ? '我' : 'AI' }}</div>
          <div class="bubble-wrap">
            <div class="bubble-meta"><strong>{{ row.message.role === 'user' ? '我' : row.message.agent_name_snapshot || 'AI 助手' }}</strong><span v-if="row.message.role === 'assistant' && row.message.model_name" class="model-badge">{{ row.message.model_name }}</span><time>{{ formatTime(row.message.created_at) }}</time></div>
            <div class="bubble">
              <template v-if="row.message.role === 'user'">
                <div v-if="row.message.attachments_json.length" class="attachment-list">
                  <span v-for="(file, index) in row.message.attachments_json" :key="index" class="attachment-pill">📎 {{ file.name }}</span>
                </div>
                <div v-if="editingKey === row.message._key" class="message-editor">
                  <textarea ref="messageEditor" v-model="editContent" class="ai-input" rows="4" maxlength="12000" :disabled="generating" aria-label="编辑用户消息" @keydown.esc.stop.prevent="cancelEdit"></textarea>
                  <p v-if="row.message.attachments_json.length" class="muted">原文档仅参与原轮次，请在下方输入盒重新上传后发送。</p>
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
                  <summary>深度思考过程</summary><div>{{ row.message.reasoning_content }}</div>
                </details>
                <div v-if="isConnecting(row.message)" class="connecting" role="status"><span class="breathing-dots" aria-hidden="true"><i></i><i></i><i></i></span>正在连接 {{ selectedModelName || '模型' }}…</div>
                <div class="markdown-body" @click="copyMarkdown($event)" v-html="messageHtml(row.message)"></div>
                <span v-if="row.message.streaming && !isConnecting(row.message)" class="stream-cursor" aria-label="正在生成"></span>
                <div v-if="row.message.structured_card_json && row.message.structured_card_json.type === 'agent_draft'" class="agent-draft-card">
                  <template v-if="drafts[row.message._key]">
                    <div class="draft-heading"><strong>新智能体配置确认卡</strong><span class="level-badge">{{ drafts[row.message._key].security_level }}</span></div>
                    <h3>{{ drafts[row.message._key].name }}</h3>
                    <p>{{ drafts[row.message._key].description }}</p>
                    <div class="draft-tools"><span>挂载工具</span><span v-for="code in drafts[row.message._key].tool_codes" :key="code" class="context-chip">{{ toolName(code) }}</span><span v-if="!drafts[row.message._key].tool_codes.length" class="muted">无业务查询工具</span></div>
                    <div v-if="drafts[row.message._key].missing_capabilities.length" class="draft-warning"><strong>以下能力尚未挂载</strong><ul><li v-for="capability in drafts[row.message._key].missing_capabilities" :key="capability">{{ capability }}</li></ul></div>
                    <details class="draft-instructions"><summary>查看 / 微调系统指引</summary><textarea v-model="drafts[row.message._key].system_prompt" class="ai-input prompt-editor" rows="5" maxlength="12000" :disabled="publishingKey === row.message._key || !!publishedCards[row.message._key]" aria-label="智能体系统指引"></textarea></details>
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
                <div v-if="editingKey !== row.message._key" class="message-actions">
                  <div class="action-group">
                    <button class="text-button" :disabled="!row.message.content" :aria-label="row.message.role === 'user' ? '复制用户消息' : '复制全文'" @click="copyMessage(row.message)"><i :class="copiedKey === row.message._key ? 'el-icon-check' : 'el-icon-document-copy'" aria-hidden="true"></i>{{ copiedKey === row.message._key ? '已复制' : row.message.role === 'user' ? '复制' : '复制全文' }}</button>
                    <button v-if="row.message.role === 'user' && isServerId(row.message.id)" class="text-button" :disabled="!canStartTurn" @click="startEdit(row.message)"><i class="el-icon-edit" aria-hidden="true"></i>编辑</button>
                    <button v-if="row.message.role === 'assistant'" class="text-button" :disabled="!canStartTurn || !isServerId(row.message.parent_id)" @click="regenerate(row.message)"><i class="el-icon-refresh-right" aria-hidden="true"></i>重新生成</button>
                    <div v-if="row.message.role === 'assistant'" class="handoff-picker" @click.stop>
                      <button class="text-button" :disabled="generating || loadingSession || !!pendingTurn || !messageText(row.message).trim()" aria-haspopup="true" :aria-expanded="String(handoffKey === row.message._key)" @click="toggleHandoff(row.message, $event)"><i class="el-icon-position" aria-hidden="true"></i>带结论问其他智能体</button>
                      <div v-if="handoffKey === row.message._key" class="handoff-options" :style="handoffPosition" role="group" aria-label="选择接力智能体">
                        <span class="handoff-heading">带上结论，开始新对话</span>
                        <button v-for="agent in handoffAgents(row.message)" :key="agent.code" class="at-option" @click="handoffConclusion(row.message, agent)">{{ agent.name }}</button>
                        <span v-if="!handoffAgents(row.message).length" class="empty-note">暂无其他可用智能体</span>
                        <button v-if="agentPage < agentLastPage" class="at-option" :disabled="loadingMoreAgents" @click="loadMoreAgents">{{ loadingMoreAgents ? '加载中…' : '更多智能体' }}</button>
                      </div>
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
      <transition name="float"><button v-if="showScrollBottom" class="scroll-bottom" title="回到底部" aria-label="回到底部" @click="scrollToBottom(true, true)"><i class="el-icon-bottom" aria-hidden="true"></i><span class="sr-only">回到底部</span></button></transition>
      </div>

      <footer class="composer-area">
        <div class="composer-inner">
          <div class="agent-tag-bar" aria-label="选择智能体">
            <span class="tag-bar-label">智能体：</span>
            <button v-for="agent in tagAgents" :key="agent.code" class="agent-pill" :class="{ selected: selectedAgentCode === agent.code, mine: agent.is_mine }" :aria-pressed="String(selectedAgentCode === agent.code)" :disabled="generating || loadingSession" @click="chooseAgent(agent)"><i :class="agentIcon(agent.code)" aria-hidden="true"></i>{{ agent.name }}<span v-if="agent.is_mine" class="pill-sub">我创建的</span></button>
            <button v-if="agentPage < agentLastPage" class="agent-pill" :disabled="loadingMoreAgents" @click="loadMoreAgents">{{ loadingMoreAgents ? '加载中…' : '更多智能体' }}</button>
            <button class="agent-pill create" :class="{ selected: selectedAgentCode === 'agent_builder' }" :disabled="generating || loadingSession || !bootReady" @click="chooseAgent(builderAgent)">+ 对话创建智能体</button>
          </div>
          <div class="input-box" :class="{ dragging: dragDepth > 0 }" @dragenter.prevent="onDragEnter" @dragover.prevent="onDragOver" @dragleave.prevent="onDragLeave" @drop.prevent="onDrop">
            <div v-if="dragDepth > 0" class="drop-overlay"><i class="el-icon-upload" aria-hidden="true"></i><span>松开即可解析 Word / Excel / TXT 文档</span></div>
            <div v-if="atOpen" class="at-popover" role="listbox" aria-label="智能体快捷选择">
              <div class="at-heading"><span>选择智能体</span><button class="icon-button" aria-label="关闭智能体选择" @click="atOpen = false">×</button></div>
              <button v-for="(agent, index) in atAgents" :key="agent.code" class="at-option" :class="{ selected: selectedAgentCode === agent.code, highlighted: atIndex === index }" role="option" :aria-selected="String(selectedAgentCode === agent.code)" @mouseenter="atIndex = index" @click="pickAtAgent(agent)"><strong>{{ agent.name }}</strong><span>{{ agent.security_level }}</span></button>
              <p v-if="!atAgents.length" class="empty-note">没有匹配的智能体</p>
            </div>
            <div class="input-context-row">
              <span class="context-chip">当前智能体：{{ activeAgent.name }}</span>
              <span v-for="file in attachments" :key="file.extraction_id" class="context-chip">📎 {{ file.metadata.name }}<button class="chip-remove" :disabled="generating" :aria-label="'移除 ' + file.metadata.name" @click="removeAttachment(file)">×</button></span>
            </div>
            <textarea ref="composer" v-model="input" class="chat-textarea" rows="2" maxlength="12000" :readonly="generating" aria-label="对话输入框" placeholder="直接打字提问、粘贴客户回复，或上传文档… 输入 @ 可切换智能体" @input="onInput" @keydown="onComposerKeydown" @click="updateMention"></textarea>
            <div class="input-toolbar">
              <div class="input-tools">
                <input ref="fileInput" class="file-input" type="file" accept=".txt,.md,.csv,.json,.docx,.xlsx,.xls,.jpg,.jpeg,.png,.webp" @change="uploadAttachment">
                <button class="ai-button" :disabled="generating || uploading || attachments.length >= 3 || !bootReady" @click="$refs.fileInput.click()"><i v-if="uploading" class="green-spinner"></i>{{ uploading ? '正在解析…' : '📎 传文档' }}</button>
                <button class="ai-button" :disabled="generating || !bootReady" :aria-expanded="String(atOpen)" @click="toggleAt">@ 选智能体</button>
              </div>
              <div class="send-actions"><span class="input-hint">Enter 发送 · Shift+Enter 换行</span><button v-if="generating" class="send-button stop-button" title="停止生成" aria-label="停止生成" @click="stopGeneration"><span aria-hidden="true"></span></button><button v-else class="send-button" title="发送消息" aria-label="发送消息" :disabled="!canStartTurn || !!editingKey || !input.trim() && !attachments.length" @click="sendMessage"><i class="el-icon-top" aria-hidden="true"></i></button></div>
            </div>
          </div>
        </div>
      </footer>
    </main>

    <el-dialog class="ai-dialog" title="管理智能体" :visible.sync="managerOpen" width="960px" append-to-body :close-on-click-modal="false">
      <div class="dialog-content">
        <form class="dialog-filters" @submit.prevent="searchAgents"><input v-model="managerKeyword" class="ai-input" placeholder="按名称搜索智能体" maxlength="160" aria-label="搜索智能体"><button class="ai-button primary" :disabled="managerLoading">查询</button></form>
        <p v-if="managerError" class="error-text" role="alert">{{ managerError }}</p>
        <p v-if="managerLoading" class="empty-note"><i class="green-spinner"></i> 加载智能体…</p>
        <div class="table-scroll">
          <table class="management-table"><thead><tr><th>名称</th><th>归属</th><th>安全级</th><th>版本</th><th>状态</th><th>操作</th></tr></thead><tbody>
            <tr v-for="agent in managedAgents" :key="agent.id"><td>{{ agent.name }}</td><td>{{ agent.scope_type === 'system' ? '系统' : agent.is_mine ? '个人 · 我创建的' : '个人 · ' + (agent.created_by_name || '其他用户') }}</td><td><span class="level-badge">{{ agent.security_level }}</span></td><td>v{{ agent.published_version ? agent.published_version.version_no : '—' }}</td><td>{{ agent.status === 'published' ? '启用' : '停用' }}</td><td><div v-if="agent.can_manage" class="table-actions"><button class="text-button" :disabled="!!managerBusy || generating" @click="toggleAgent(agent)">{{ agent.status === 'published' ? '停用' : '启用' }}</button><button class="text-button" :disabled="!!managerBusy || generating" @click="showAction('editAgent', agent)">编辑</button><button class="text-button danger-text" :disabled="!!managerBusy || generating" @click="showAction('deleteAgent', agent)">删除</button></div><span v-else class="muted">只读</span></td></tr>
            <tr v-if="!managedAgents.length && !managerLoading"><td colspan="6" class="empty-cell">暂无智能体</td></tr>
          </tbody></table>
        </div>
        <div class="dialog-pager"><span>共 {{ managerTotal }} 条 · 10 条/页</span><el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :current-page="managerPage" :total="managerTotal" :disabled="managerLoading" @current-change="changeManagerPage" /></div>
      </div>
      <div slot="footer"><button class="ai-button" @click="managerOpen = false">关闭</button></div>
    </el-dialog>

    <el-dialog v-if="permissions.audit_view" class="ai-dialog" title="调用审计" :visible.sync="auditOpen" width="1100px" append-to-body :close-on-click-modal="false">
      <div class="dialog-content">
        <form class="dialog-filters" @submit.prevent="searchAudit">
          <div class="segmented audit-status" role="group" aria-label="调用状态"><button v-for="option in auditStatusOptions" :key="option.value" type="button" :class="{ selected: auditStatus === option.value }" :aria-pressed="String(auditStatus === option.value)" @click="auditStatus = option.value">{{ option.label }}</button></div>
          <div class="segmented" role="group" aria-label="关键词类型"><button v-for="option in auditFieldOptions" :key="option.value" type="button" :class="{ selected: auditSearchField === option.value }" :aria-pressed="String(auditSearchField === option.value)" @click="auditSearchField = option.value">{{ option.label }}</button></div>
          <input v-model="auditKeyword" class="ai-input" placeholder="输入关键词（精确匹配）" maxlength="64" aria-label="审计关键词"><button class="ai-button primary" :disabled="auditLoading">查询</button>
        </form>
        <p v-if="auditError" class="error-text" role="alert">{{ auditError }}</p>
        <p v-if="auditLoading" class="empty-note"><i class="green-spinner"></i> 加载审计…</p>
        <div class="table-scroll"><table class="audit-table"><thead><tr><th>时间</th><th>操作人</th><th>智能体</th><th>等级</th><th>调用工具</th><th>模型</th><th>Tokens</th><th>耗时</th><th>状态</th></tr></thead><tbody>
          <tr v-for="log in auditRows" :key="log.id"><td>{{ formatTime(log.created_at) }}</td><td>{{ log.user_name }}<small>#{{ log.user_legacy_id }}</small></td><td>{{ agentName(log.agent_code) }}<small>{{ log.agent_code }}</small></td><td><span class="level-badge">{{ log.security_level }}</span></td><td><div v-for="code in log.tool_codes_used || []" :key="code">{{ toolName(code) }}</div><span v-if="!log.tool_codes_used || !log.tool_codes_used.length">—</span></td><td>{{ log.model_name || '—' }}</td><td class="numeric">{{ log.total_tokens || 0 }}</td><td class="numeric">{{ log.latency_ms }}ms</td><td><span :class="{ 'error-text': log.status === 'failed' || log.status === 'denied' }">{{ auditStatusText(log.status) }}</span><small v-if="log.error_message">{{ log.error_message }}</small></td></tr>
          <tr v-if="!auditRows.length && !auditLoading"><td colspan="9" class="empty-cell">暂无调用记录</td></tr>
        </tbody></table></div>
        <div class="dialog-pager"><span>共 {{ auditTotal }} 条 · 10 条/页</span><el-pagination small background layout="prev, pager, next" :pager-count="5" :page-size="10" :current-page="auditPage" :total="auditTotal" :disabled="auditLoading" @current-change="changeAuditPage" /></div>
      </div>
      <div slot="footer"><button class="ai-button" @click="auditOpen = false">关闭</button></div>
    </el-dialog>

    <el-dialog class="ai-dialog action-dialog" :title="actionTitle" :visible.sync="actionOpen" width="560px" append-to-body :close-on-click-modal="false" :before-close="closeAction">
      <form class="action-form" @submit.prevent="submitAction">
        <template v-if="actionType === 'editAgent'"><label>名称<input v-model="actionForm.name" class="ai-input" maxlength="100" :disabled="actionBusy" required></label></template>
        <label v-if="actionType === 'editAgent'">系统指引<textarea v-model="actionForm.system_prompt" class="ai-input prompt-editor" rows="10" maxlength="12000" :disabled="actionBusy" required></textarea></label>
        <p v-if="actionType === 'deleteSession'">确定删除「{{ actionTarget.title }}」及其会话入口？</p>
        <p v-if="actionType === 'deleteAgent'">确定删除「{{ actionTarget.name }}」？删除后无法再选择该智能体，新对话请改用其他智能体。</p>
        <p v-if="actionError" class="error-text" role="alert">{{ actionError }}</p>
      </form>
      <div slot="footer" class="action-group"><button class="ai-button" :disabled="actionBusy" @click="actionOpen = false">取消</button><button class="ai-button" :class="actionType.startsWith('delete') ? 'danger-outline' : 'primary'" :disabled="actionBusy" @click="submitAction">{{ actionBusy ? '正在保存…' : actionType.startsWith('delete') ? '确认删除' : '保存' }}</button></div>
    </el-dialog>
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
            <span><strong>{{ model }}</strong><small>{{ modelDescription(model) }}</small></span><small v-if="hoveredProvider && hoveredProvider.default_model === model" class="default-badge">默认</small><i v-if="hoveredProviderCode === selectedServiceCode && model === selectedModelName" class="el-icon-check" aria-label="已选中"></i>
          </button>
          <p v-if="!hoveredProviderModels.length" class="empty-note">该服务商暂无可用型号</p>
        </div>
      </div>
      <div class="model-panel-foot"><button v-if="$can('system.third_party_service.view')" class="text-button" @click="configureModel">配置更多厂商请前往第三方服务 <i class="el-icon-top-right" aria-hidden="true"></i></button><span v-else>配置更多厂商请联系管理员</span><button class="icon-button" aria-label="关闭模型选择" @click="closeModelPanel(true)">×</button></div>
    </div>
    <textarea ref="copyBuffer" class="copy-buffer" tabindex="-1" aria-hidden="true" readonly></textarea>
  </div>
</template>

<script>
import { getAiBootstrap, listAiSessions, createAiSession, getAiSession, renameAiSession, deleteAiSession, extractAiAttachment, listAiAgents, publishAiAgentDraft, updateAiAgent, deleteAiAgent, listAiAuditLogs, streamAiMessage } from '../../../api/erp/ai'
import { renderAiMarkdown, stripAgentDraft } from '../../../utils/aiMarkdown'

const promptSuggestions = {
  general: ['列出本周待交付的销售订单，标明交期与当前进度', '帮我查看近期商机的跟进记录和待确认事项', '查看双滤高配智能款的现有 SKU 与默认 BOM', '梳理当前生产工单中需要协调的缺件问题'],
  water_config: ['整理一份选型前需向客户确认的水质、产水量和电源参数清单', '查询双滤高配智能款的现有配置，列出关键部件', '对比现有净水设备 SKU，说明用途与配置差异', '客户只提供了原水用途，下一步需要补充哪些选型资料？'],
  crm_reply: ['客户说双滤高配智能款报价偏高，帮我起草一段解释配置价值的微信回复', '客户催问交期，帮我写一段不擅自承诺日期的回复', '整理近期商机的客户顾虑，并建议下一次跟进怎么问', '客户还在比较不同配置，帮我准备三条需求确认问题'],
  daily_report: ['汇总本周可见日报中的目标、实际进展和待办事项', '查看最近七天的客户跟进，哪些商机需要优先推进？', '整理本周日报里提出的求助，标明已有的处理记录', '根据本周日报和商机记录，整理明天的跟进建议'],
  mfg_insight: ['查看本周待完工工单，按交期列出当前工序与风险', '哪些工单有缺件提醒或子件尚未开工？', '汇总本周焊接、打磨和总装的返工及实际工时', '整理当前工单的主子件进展，列出需要协调的环节'],
  agent_builder: ['帮我创建一个整理客户跟进记录的助手', '创建一个关注工单交期与缺件的生产助手', '我想把团队日报汇总成明日行动清单', '创建一个根据现有商品配置起草客户回复的助手']
}
const builtinOrder = ['general', 'water_config', 'crm_reply', 'daily_report', 'mfg_insight']
const unwrap = response => response.data.data

export default {
  name: 'AiChat',
  data() {
    return {
      historyOpen: window.innerWidth > 1180, narrow: window.innerWidth <= 1180,
      bootLoading: false, bootReady: false, bootError: '', runtime: { configured: false, providers: [] }, permissions: {}, agents: [], tools: [],
      selectedAgentCode: 'general', selectedServiceCode: '', selectedModelName: '', agentPage: 1, agentLastPage: 1, loadingMoreAgents: false,
      modelOpen: false, hoveredProviderCode: '', modelPosition: {},
      sessions: [], sessionPage: 1, sessionTotal: 0, sessionKeyword: '', sessionQuery: '', sessionError: '', sessionsLoading: false,
      renamingId: null, renameTitle: '', renameBusy: false, editingKey: '', editContent: '', copiedKey: '',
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
      actionOpen: false, actionType: '', actionTarget: {}, actionForm: { name: '', system_prompt: '' }, actionBusy: false, actionError: ''
    }
  },
  computed: {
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
      return this.agents.filter(agent => agent.scope_type === 'system' || agent.is_mine).sort((left, right) => {
        const rank = agent => agent.scope_type === 'system' ? (builtinOrder.includes(agent.code) ? builtinOrder.indexOf(agent.code) : 5) : agent.is_mine ? 6 : 7
        return rank(left) - rank(right)
      })
    },
    atAgents() {
      const query = (this.mention?.query || '').toLocaleLowerCase()
      return [...this.tagAgents, this.builderAgent].filter(agent => agent.name.toLocaleLowerCase().includes(query))
    },
    quickPrompts() {
      const configured = this.activeAgent.published_version?.quick_prompts || []
      const suggestions = promptSuggestions[this.selectedAgentCode] || ['介绍一下你能帮我做什么']
      return [...new Set([...configured, ...suggestions])].slice(0, 4)
    },
    providers() { return this.runtime.providers || [] },
    activeProvider() { return this.providers.find(provider => provider.service_code === this.selectedServiceCode) },
    providerModels() { return this.activeProvider?.models || [] },
    hoveredProvider() { return this.providers.find(provider => provider.service_code === this.hoveredProviderCode) },
    hoveredProviderModels() { return this.hoveredProvider?.models || [] },
    activeTools() {
      const codes = this.activeAgent.published_version?.tool_codes || []
      return this.tools.filter(tool => codes.includes(tool.code) && (this.activeAgent.security_level !== 'L1' || tool.sensitivity_level === 'L1'))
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
      return this.bootReady && this.runtime.configured && !this.generating && !this.loadingSession && !this.loadingEarlier && !this.uploading && !this.pendingTurn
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
    lastAssistantKey() { return this.conversation.filter(row => row.message.role === 'assistant').slice(-1)[0]?.message._key },
    actionTitle() {
      return { deleteSession: '删除对话', editAgent: '编辑智能体', deleteAgent: '删除智能体' }[this.actionType] || '确认操作'
    }
  },
  created() {
    this.alive = true
    this.requests = { bootstrap: 0, sessions: 0, detail: 0, manager: 0, audit: 0 }
    this.localSequence = 0
    this.markdownCache = new Map()
    this.streamController = null
    this.loadBootstrap()
    this.loadSessions()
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
    this.streamController?.abort()
    window.removeEventListener('resize', this.onResize)
    document.removeEventListener('click', this.onOutsideClick)
    document.removeEventListener('keydown', this.onGlobalKeydown)
    window.removeEventListener('scroll', this.onOverlayScroll, true)
    this.streamObserver?.disconnect()
    clearTimeout(this.toastTimer)
    clearTimeout(this.copyTimer)
  },
  methods: {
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
    configureModel() { if (this.$can('system.third_party_service.view')) { this.closeModelPanel(); this.$router.push('/system/third-party-services') } },
    agentIcon(code) {
      return { general: 'el-icon-magic-stick', water_config: 'el-icon-water-cup', crm_reply: 'el-icon-chat-dot-round', daily_report: 'el-icon-data-analysis', mfg_insight: 'el-icon-setting', agent_builder: 'el-icon-circle-plus-outline' }[code] || 'el-icon-user'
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
    onModelKeydown(event) {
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
      if (event.key === 'Escape') { this.closeHandoff(); this.closeModelPanel(true); this.atOpen = false; this.dragDepth = 0 }
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        if (this.generating || this.loadingSession || this.pendingTurn || this.managerOpen || this.auditOpen || this.actionOpen || this.renameBusy) return
        this.newConversation()
        this.$nextTick(() => this.$refs.composer?.focus())
      }
    },
    async loadBootstrap() {
      const request = ++this.requests.bootstrap
      this.bootLoading = true
      this.bootError = ''
      try {
        const data = unwrap(await getAiBootstrap())
        if (!this.alive || request !== this.requests.bootstrap) return
        this.runtime = data.runtime
        this.permissions = data.permissions || {}
        this.agents = data.agents.data || []
        this.tools = data.tools || []
        this.agentPage = Math.max(1, Math.ceil((data.agents.to || this.agents.length) / 10))
        this.agentLastPage = Math.max(1, Math.ceil((data.agents.total || this.agents.length) / 10))
        this.bootReady = true
        if (!this.activeProvider) this.selectedServiceCode = this.providers.find(provider => provider.service_code === this.runtime.service_code)?.service_code || this.providers[0]?.service_code || ''
        if (!this.providerModels.includes(this.selectedModelName)) this.selectProvider()
        if (!this.currentSession && !this.agents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') this.selectedAgentCode = this.agents[0]?.code || 'agent_builder'
      } catch (error) { if (this.alive && request === this.requests.bootstrap) this.bootError = this.errorText(error) }
      finally { if (this.alive && request === this.requests.bootstrap) this.bootLoading = false }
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
        if (this.currentSession?.id === session.id) this.currentSession = updated
        this.sessions = this.sessions.map(row => row.id === session.id ? updated : row)
        this.renamingId = null
        this.notify('对话已重命名')
        await this.loadSessions()
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.renameBusy = false }
    },
    normalizeMessage(message) {
      const row = { reasoning_content: '', content: '', error_message: '', model_name: '', branch_index: 1, status: 'completed', streaming: false, ...message,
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
        this.currentSession = data.session
        this.messages = data.messages.data.map(this.normalizeMessage)
        this.branches = {}
        this.initializeBranches()
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        this.selectedAgentCode = data.session.agent_code
        this.pendingTurn = null
        this.attachments = []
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
        const ids = new Set(this.messages.map(message => message.id))
        this.messages = [...data.messages.data.filter(message => !ids.has(message.id)).map(this.normalizeMessage), ...this.messages]
        this.initializeBranches(true)
        this.messagePage = data.messages.current_page
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        await this.$nextTick()
        viewport.scrollTop = oldTop + viewport.scrollHeight - oldHeight
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { if (request === this.requests.detail) this.loadingEarlier = false }
    },
    newConversation() {
      if (this.generating || this.loadingSession) return
      this.requests.detail++
      this.currentSession = null
      this.messages = []
      this.branches = {}
      this.branchAnchorId = null
      this.pendingTurn = null
      this.messagePage = 1
      this.messageLastPage = 1
      this.messageTotal = 0
      this.loadingEarlier = false
      this.attachments = []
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
      if (!this.agents.some(agent => agent.code === this.selectedAgentCode) && this.selectedAgentCode !== 'agent_builder') this.selectedAgentCode = this.agents[0]?.code || 'agent_builder'
      if (this.narrow) this.historyOpen = false
      this.resizeComposer()
    },
    chooseAgent(agent) {
      if (this.generating || this.loadingSession || agent.code === this.selectedAgentCode) return
      if (this.pendingTurn || this.syncingTurn) { this.notify('请先刷新对话确认本轮已保存，再切换智能体。'); return }
      const hasConversation = !!this.currentSession || this.messages.length > 0
      if (hasConversation) this.newConversation()
      this.selectedAgentCode = agent.code
      this.atOpen = false
      this.mention = null
      this.notify(hasConversation ? `已为「${agent.name}」开启新对话，原对话保留在历史中` : `已切换至「${agent.name}」`)
      this.$nextTick(() => this.$refs.composer?.focus())
    },
    handoffAgents(message) {
      return this.tagAgents.filter(agent => agent.code !== this.selectedAgentCode && agent.code !== message.agent_code)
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
        width: `${width}px`, left: `${Math.max(16, Math.min(anchor.left, window.innerWidth - width - 16))}px`,
        maxHeight: `${Math.max(0, Math.min(240, opensBelow ? below : above))}px`,
        ...(opensBelow ? { top: `${anchor.bottom + 6}px` } : { bottom: `${window.innerHeight - anchor.top + 6}px` })
      }
      this.handoffKey = message._key
    },
    handoffConclusion(message, agent) {
      if (this.generating || this.loadingSession || this.pendingTurn || this.syncingTurn || !this.handoffAgents(message).some(item => item.code === agent.code)) return
      const text = stripAgentDraft(this.messageText(message)).replace(/^\s*(?:#{1,6}\s+|>\s*|[-*+]\s+)/gm, '')
        .replace(/\*\*|__/g, '').replace(/^[ \t]+|[ \t]+$/gm, '').replace(/\n{3,}/g, '\n\n').trim()
      if (!text) return
      const characters = Array.from(text)
      const summary = characters.length > 600 ? characters.slice(0, 599).join('') + '…' : text
      this.newConversation()
      this.selectedAgentCode = agent.code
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
    onInput() { this.updateMention(); this.resizeComposer() },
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
    async onDrop(event) {
      this.dragDepth = 0
      const files = Array.from(event.dataTransfer?.files || [])
      if (!files.length) return
      if (this.generating || this.uploading || !this.bootReady) { this.notify('请等待当前操作完成后再上传文档。', true); return }
      const detailVersion = this.requests.detail
      for (const file of files) {
        if (!this.alive || detailVersion !== this.requests.detail) break
        if (this.attachments.length >= 3) { this.notify('每轮最多上传 3 份文档，请移除后继续。', true); break }
        await this.uploadAttachment(file)
      }
    },
    async uploadAttachment(source) {
      const file = source instanceof File ? source : source.target.files[0]
      if (!(source instanceof File)) source.target.value = ''
      if (!file || this.uploading || this.generating || !this.bootReady || this.attachments.length >= 3) return
      if (!/\.(txt|md|csv|json|docx|xlsx|xls|jpg|jpeg|png|webp)$/i.test(file.name)) { this.notify('请选择 Word、Excel、TXT 等支持的文档或图片。', true); return }
      if (file.size > 5 * 1024 * 1024 || !file.size) { this.notify('请选择不超过 5MB 的有效文件。', true); return }
      const detailVersion = this.requests.detail
      this.uploading = true
      try {
        const result = unwrap(await extractAiAttachment(file))
        if (!this.alive || detailVersion !== this.requests.detail) return
        if (!result.supported) { this.notify(result.message, true); return }
        this.attachments.push({ extraction_id: result.extraction_id, metadata: result.metadata, expires_at: Date.now() + result.expires_in * 1000 })
        this.notify(`${result.metadata.name} 已解析${result.truncated ? '，内容较长已截取' : ''}。${result.message || ''}`)
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.uploading = false }
    },
    removeAttachment(file) { this.attachments = this.attachments.filter(item => item.extraction_id !== file.extraction_id) },
    quickSend(prompt) { if (this.canStartTurn) { this.input = prompt; this.sendMessage() } },
    sendMessage() {
      if (!this.canStartTurn || this.editingKey || !this.input.trim() && !this.attachments.length) return
      const last = this.conversation.map(row => row.message).filter(message => message.status !== 'failed' && this.isServerId(message.id)).pop()
      this.runTurn({ content: this.input.trim(), parent_id: last?.id || null })
    },
    regenerate(message) {
      if (!this.canStartTurn || this.editingKey) return
      const user = this.messages.find(row => row.id === message.parent_id)
      if (user?.attachments_json.length && !this.attachments.length) { this.notify('原文档正文只参与当轮，请先重新上传文档，再点击这条回答的「重新生成」。', true); return }
      this.runTurn({ regenerate: true, parent_id: message.parent_id })
    },
    selectBranch(row, direction) {
      const target = row.branches[row.branchIndex + direction]
      if (!target || this.generating || this.pendingTurn) return
      this.cancelEdit()
      this.closeHandoff()
      this.$set(this.branches, this.branchKey(row.message), target.id)
      this.branchAnchorId = target.id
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
      if (message.attachments_json.length && !this.attachments.length) { this.notify('请先重新上传原文档，再保存并重新发送。', true); return }
      this.runTurn({ content: this.editContent.trim(), parent_id: message.parent_id == null ? 0 : message.parent_id }, true)
    },
    isConnecting(message) { return message.streaming && !message.content && !message.reasoning_content && !message.tool_trace_json.length && !message.error_message },
    async runTurn(turn, editing = false) {
      if (!this.canStartTurn) return
      if (this.attachments.some(file => file.expires_at <= Date.now())) { this.notify('文档解析已过期，请移除后重新上传。', true); return }
      const controller = new AbortController()
      this.streamController = controller
      this.generating = true
      this.preparingTurn = true
      this.atOpen = false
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
      const parent = turn.parent_id === 0 ? null : turn.parent_id
      const turnBranchKey = this.branchKey({ role: turn.regenerate ? 'assistant' : 'user', parent_id: parent })
      const previousBranch = this.branches[turnBranchKey]
      const previousAnchorId = this.branchAnchorId
      const previousEditingKey = this.editingKey
      const lastKnownId = Math.max(0, ...this.messages.map(message => Number(message.id) || 0))
      try {
        if (!this.currentSession) {
          const session = unwrap(await createAiSession({ agent_code: agent.code }))
          if (!this.alive) return
          this.currentSession = session
        }
        if (controller.signal.aborted || !this.alive) return
        if (!turn.regenerate) {
          const branchIndex = Math.max(0, ...this.messages.filter(message => message.role === 'user' && message.parent_id === parent).map(message => message.branch_index || 1)) + 1
          user = this.normalizeMessage({ id: `local-user-${++this.localSequence}`, role: 'user', content: turn.content || '请分析所附文档。', parent_id: parent, branch_index: branchIndex,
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
              if (user) { user.id = payload.user_message_id; this.$set(this.branches, this.branchKey(user), user.id) }
              assistant.parent_id = payload.parent_id
              assistant.branch_index = payload.branch_index
              this.$set(this.branches, this.branchKey(assistant), assistant.id)
              if (!turn.regenerate && !editing) this.input = ''
              this.attachments = []
              this.resizeComposer()
            } else if (event === 'delta') assistant.content += payload.text || ''
            else if (event === 'reasoning') assistant.reasoning_content += payload.text || ''
            else if (event === 'tool_start') assistant.tool_trace_json.push({ ...payload, running: true })
            else if (event === 'tool_done') {
              const index = assistant.tool_trace_json.findIndex(trace => trace.running && trace.tool === payload.tool)
              if (index < 0) assistant.tool_trace_json.push(payload)
              else this.$set(assistant.tool_trace_json, index, { ...payload, running: false })
            } else if (event === 'structured_card') {
              this.$set(assistant, 'structured_card_json', payload)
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
                if (!gotMeta) {
                  if (!turn.regenerate && !editing) this.input = ''
                  this.attachments = []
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
            this.notify(this.errorText(error), true)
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
        this.currentSession = data.session
        this.messagePage = 1
        this.messageLastPage = data.messages.last_page
        this.messageTotal = data.messages.total
        if (!pending.regenerate && !pending.editing) this.input = ''
        this.attachments = []
        this.resizeComposer()
        this.notify('已确认本轮保存，可以继续对话。')
      } catch (error) { this.notify(this.errorText(error), true) }
      finally { this.syncingTurn = false }
    },
    messageText(message) { return message.structured_card_json?.type === 'agent_draft' ? stripAgentDraft(message.content) : message.content },
    messageHtml(message) {
      const stripDraft = message.structured_card_json?.type === 'agent_draft' || message.agent_code === 'agent_builder' && message.streaming
      const cached = this.markdownCache.get(message._key)
      if (cached?.source === message.content && cached.stripDraft === stripDraft) return cached.html
      const html = renderAiMarkdown(message.content, { stripDraft })
      this.markdownCache.set(message._key, { source: message.content, stripDraft, html })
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
      } catch (error) { this.notify('复制失败，请选中文字后手动复制。', true); return false }
    },
    async copyMessage(message) {
      if (!await this.copyText(this.messageText(message))) return
      clearTimeout(this.copyTimer)
      this.copiedKey = message._key
      this.copyTimer = setTimeout(() => { this.copiedKey = '' }, 1500)
    },
    copyMarkdown(event) {
      const button = event.target.closest('[data-copy-code], [data-copy-table]')
      if (!button || !event.currentTarget.contains(button)) return
      if (button.hasAttribute('data-copy-table')) {
        const table = button.closest('.ai-table-card')?.querySelector('table')
        if (!table) return
        const text = Array.from(table.rows).map(row => Array.from(row.cells).map(cell => (cell.innerText || cell.textContent).replace(/[\t\r\n]+/g, ' ').trim()).join('\t')).join('\n')
        this.copyText(text, '表格已复制，可直接粘贴到 Excel')
      } else {
        const code = button.closest('.ai-code-block')?.querySelector('pre code')
        if (code) this.copyText(code.textContent, '代码已复制')
      }
    },
    hasRunningTool(message) { return message.tool_trace_json.some(trace => trace.running) },
    toolSummary(trace) {
      if (trace.running) return `正在查询：${trace.name || trace.tool}…`
      if (trace.interrupted) return `查询已中断：${trace.name || trace.tool}`
      return `${trace.ok ? '✓ ' : '⚠ '}${trace.summary || trace.name || trace.tool} · ${trace.ms || 0}ms`
    },
    toolName(code) { return this.tools.find(tool => tool.code === code)?.name || code },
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
      if (!agent.can_manage || this.managerBusy) return
      this.managerBusy = agent.id
      this.managerError = ''
      try {
        await updateAiAgent(agent.id, { business_version: agent.business_version, status: agent.status === 'published' ? 'disabled' : 'published' })
        await Promise.all([this.loadManagedAgents(), this.loadBootstrap()])
      } catch (error) { this.managerError = this.errorText(error) }
      finally { this.managerBusy = null }
    },
    showAction(type, target) {
      this.actionType = type
      this.actionTarget = { ...target }
      this.actionForm = { name: target.name || '', system_prompt: target.published_version?.system_prompt || '' }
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
          else await updateAiAgent(target.id, { business_version: target.business_version, name: this.actionForm.name.trim(), system_prompt: this.actionForm.system_prompt.trim() })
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
.ai-workspace,
.ai-workspace *,
.ai-workspace *::before,
.ai-workspace *::after,
.ai-dialog,
.ai-dialog >>> *,
.ai-dialog >>> *::before,
.ai-dialog >>> *::after {
  box-sizing: border-box;
}
.ai-workspace {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  width: 100%;
  min-width: 0;
  height: calc(100vh - 172px);
  min-height: 520px;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.6;
}
.ai-workspace.history-visible {
  grid-template-columns: 264px minmax(0, 1fr);
}
.history-panel,
.chat-shell {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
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
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  background: #ffffff;
  color: #334155;
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}
.ai-button:hover,
.icon-button:hover,
.agent-pill:hover,
.prompt-pill:hover {
  border-color: #008b4b;
  background: #f0fdf4;
  color: #00763f;
}
.ai-button.primary,
.agent-pill.selected {
  border-color: #008b4b;
  background: #008b4b;
  color: #ffffff;
}
.ai-button.primary:hover,
.agent-pill.selected:hover {
  border-color: #00763f;
  background: #00763f;
  color: #ffffff;
}
.ai-button.danger-outline {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
}
.ai-button.danger-outline:hover {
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
  outline: 2px solid #008b4b;
  outline-offset: 2px;
}
.ai-input {
  width: 100%;
  min-width: 0;
  max-width: 100%;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 7px 10px;
  background: #ffffff;
  color: #1e293b;
  font: inherit;
  font-size: 12px;
  line-height: 20px;
  outline: none;
  accent-color: #008b4b;
}
.ai-input:focus {
  border-color: #008b4b;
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
  color: #008b4b;
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}
.text-button:hover {
  color: #00763f;
  text-decoration: underline;
}
.danger-text,
.error-text {
  color: #dc2626;
  overflow-wrap: anywhere;
}
.danger-text:hover {
  color: #b91c1c;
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
  background: #f8fafc;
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
  color: #8a9690;
  font-size: 11px;
  font-weight: 500;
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
  border-radius: 7px;
}
.history-item:hover {
  background: #f8fafc;
}
.history-item.selected {
  border-color: #bbf7d0;
  background: #f0fdf4;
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
  color: #00763f;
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
  border-bottom: 1px solid #e6ece9;
  background: #ffffff;
}
.topbar-identity,
.topbar-actions {
  flex-wrap: wrap;
}
.agent-title {
  font-size: 14px;
  overflow-wrap: anywhere;
}
.level-badge {
  display: inline-flex;
  flex: none;
  padding: 0 8px;
  border: 1px solid #bbf7d0;
  border-radius: 12px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 11px;
  line-height: 20px;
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
  transition: border-color 0.18s, box-shadow 0.18s;
}
.model-picker:hover:not(:disabled),
.model-picker[aria-expanded="true"] {
  border-color: #008b4b;
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.07);
}
.provider-name,
.model-name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.model-picker > i {
  flex: none;
  color: #008b4b;
  font-size: 10px;
  pointer-events: none;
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
  box-shadow: 0 16px 50px rgba(20, 54, 36, 0.16), 0 2px 6px rgba(20, 54, 36, 0.04);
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
  color: #008b4b;
  font-weight: 700;
}
.provider-list button.selected,
.model-list button.selected,
.model-list button:hover,
.provider-list button:hover {
  background: #edf7f0;
  color: #006c3c;
}
.model-list button.selected {
  border-color: #d3e9db;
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
.configuration-notice {
  border-bottom: 1px solid #fde68a;
  background: #fffbeb;
  color: #92400e;
}
.notice {
  border-bottom: 1px solid #e2e8f0;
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
  color: #008b4b;
  font-size: 17px;
}
.toast-enter-active,
.toast-leave-active,
.float-enter-active,
.float-leave-active {
  transition: opacity 0.22s, transform 0.22s;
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
  padding: 26px 24px;
  overflow-y: auto;
  overflow-x: hidden;
  overscroll-behavior: contain;
  background: #ffffff;
  scrollbar-gutter: stable;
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
  color: #008b4b;
  border-color: #b3d8c1;
}
.load-earlier {
  flex: none;
  align-self: center;
}
.welcome {
  width: 100%;
  max-width: 640px;
  min-width: 0;
  margin: auto;
  padding: 24px 8px;
  text-align: center;
}
.welcome h1 {
  margin: 16px 0 10px;
  font-size: 24px;
  font-weight: 600;
  letter-spacing: 0.5px;
  overflow-wrap: anywhere;
}
.welcome p {
  max-width: 480px;
  margin: 0 auto 18px;
  color: #64748b;
  line-height: 1.8;
  overflow-wrap: anywhere;
}
.welcome-capabilities {
  margin: 0 0 24px;
  color: #7a8d80;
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
  color: #5a7f68;
  overflow-wrap: anywhere;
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
  padding: 16px 14px;
  border: 1px solid #e6ece9;
  border-radius: 12px;
  background: #ffffff;
  color: #475569;
  font-size: 13px;
  line-height: 1.7;
  text-align: left;
  overflow-wrap: anywhere;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.025);
  transition: transform 0.18s, border-color 0.18s, box-shadow 0.18s;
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
.prompt-icon {
  flex: none;
  margin-top: 3px;
  color: #008b4b;
  font-size: 17px;
}
.prompt-arrow {
  flex: none;
  align-self: flex-end;
  color: #94a3b8;
  font-size: 12px;
}
.message-row {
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
  background: linear-gradient(135deg, #008b4b 0%, #059669 100%);
  color: #ffffff;
}
.avatar.user {
  background: #e2e8f0;
  color: #334155;
}
.welcome-avatar {
  width: 52px;
  height: 52px;
  margin: 0 auto;
  border-radius: 16px;
  box-shadow: 0 6px 18px rgba(0, 139, 75, 0.16);
  font-size: 18px;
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
  background: linear-gradient(135deg, #008b4b 0%, #059669 100%);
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
  min-width: 0;
  max-width: 100%;
  padding: 3px 8px;
  border: 1px solid rgba(255, 255, 255, 0.35);
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.16);
  font-size: 12px;
  overflow-wrap: anywhere;
}
.reasoning {
  min-width: 0;
  margin-bottom: 10px;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  background: #f8fafc;
  color: #64748b;
  font-size: 12px;
}
.reasoning summary {
  padding: 6px 9px;
  cursor: pointer;
  color: #00763f;
}
.reasoning > div {
  padding: 6px 10px 10px;
}
.reasoning > div {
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
.tool-traces summary {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  width: fit-content;
  max-width: 100%;
  padding: 4px 10px;
  border: 1px solid #d6ebdf;
  border-radius: 20px;
  background: #f0f9f3;
  color: #00763f;
  cursor: pointer;
  list-style: none;
}
.tool-traces summary::-webkit-details-marker {
  display: none;
}
.tool-traces summary > span {
  min-width: 0;
}
.tool-traces summary > i {
  flex: none;
}
.tool-traces[open] summary > .el-icon-arrow-down {
  transform: rotate(180deg);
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
  border: 2px solid #bbf7d0;
  border-top-color: #008b4b;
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
  background: #008b4b;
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
  white-space: normal;
  text-align: left;
}
.message-actions .text-button:not(:disabled):hover {
  color: #008b4b;
  text-decoration: none;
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
  box-shadow: 0 8px 28px rgba(15, 23, 42, 0.12);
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
  border: 1px solid #bbf7d0;
  border-radius: 8px;
  background: #f0fdf4;
}
.draft-heading,
.draft-footer {
  justify-content: space-between;
  flex-wrap: wrap;
}
.draft-heading strong {
  color: #00763f;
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
  margin-bottom: 6px;
  color: #00763f;
  cursor: pointer;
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
  border-top: 1px solid #bbf7d0;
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
.segmented button:hover,
.segmented button.selected {
  background: #eaf5ee;
  color: #00763f;
}
.segmented button.selected {
  border-color: #d6e9dd;
  box-shadow: 0 1px 3px rgba(0, 99, 52, 0.06);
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
  transition: border-color 0.18s, background 0.18s, box-shadow 0.18s;
}
.agent-pill.selected {
  color: #ffffff;
  box-shadow: 0 3px 8px rgba(0, 139, 75, 0.16);
}
.agent-pill.mine {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #00763f;
}
.agent-pill.create {
  border-style: dashed;
  border-color: #008b4b;
  background: #f0fdf4;
  color: #008b4b;
  font-weight: 600;
}
.agent-pill.mine.selected,
.agent-pill.create.selected {
  border-style: solid;
  background: #008b4b;
  color: #ffffff;
}
.pill-sub {
  flex: none;
  padding: 0 5px;
  border-radius: 8px;
  background: rgba(0, 139, 75, 0.12);
  color: #00763f;
  font-size: 10px;
}
.agent-pill.selected .pill-sub {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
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
  border-color: #008b4b;
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.07), 0 5px 22px rgba(0, 139, 75, 0.06);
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
  border: 2px dashed #76b590;
  border-radius: 12px;
  background: rgba(240, 253, 244, 0.96);
  color: #00763f;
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
  margin-bottom: 6px;
}
.context-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-width: 0;
  max-width: 100%;
  padding: 2px 8px;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  background: #f0fdf4;
  color: #00763f;
  font-size: 11px;
  overflow-wrap: anywhere;
}
.chip-remove {
  flex: none;
  border: 0;
  padding: 0 2px;
  background: transparent;
  color: #00763f;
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
  flex-wrap: wrap;
}
.send-actions {
  margin-left: auto;
}
.send-button {
  display: grid;
  place-items: center;
  flex: none;
  width: 36px;
  height: 36px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #008b4b;
  color: #ffffff;
  font-size: 22px;
  cursor: pointer;
  transition: background 0.18s, box-shadow 0.18s;
}
.send-button:hover:not(:disabled) {
  background: #00763f;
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
}
.stop-button > span {
  width: 12px;
  height: 12px;
  border-radius: 3px;
  background: #b75e50;
}
.stop-button:hover:not(:disabled) {
  background: #f3d9d2;
  box-shadow: none;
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
  left: 0;
  bottom: calc(100% + 6px);
  z-index: 20;
  width: 340px;
  max-width: 100%;
  max-height: min(320px, 45vh);
  overflow-y: auto;
  padding: 6px;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
  background: #ffffff;
  box-shadow: 0 10px 28px rgba(15, 23, 42, 0.14);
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
.at-option:hover,
.at-option.selected,
.at-option.highlighted {
  background: #f0fdf4;
  color: #00763f;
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
.markdown-body >>> * {
  box-sizing: border-box;
  min-width: 0;
}
.markdown-body >>> p {
  margin: 0 0 12px;
}
.markdown-body >>> p:last-child {
  margin-bottom: 0;
}
.markdown-body >>> h1,
.markdown-body >>> h2,
.markdown-body >>> h3,
.markdown-body >>> h4 {
  margin: 18px 0 8px;
  line-height: 1.5;
  font-weight: 600;
}
.markdown-body >>> h1 {
  font-size: 22px;
}
.markdown-body >>> h2 {
  font-size: 18px;
}
.markdown-body >>> h3 {
  font-size: 16px;
}
.markdown-body >>> h4 {
  font-size: 14px;
}
.markdown-body >>> h2,
.markdown-body >>> h3 {
  padding-left: 10px;
  border-left: 3px solid #008b4b;
  color: #0f172a;
}
.markdown-body >>> strong {
  color: #0f172a;
  font-weight: 600;
}
.markdown-body >>> p.ai-subhead {
  position: relative;
  margin: 18px 0 10px;
  padding: 7px 10px 8px 20px;
  border-bottom: 1px solid #e5eee8;
  border-radius: 5px 5px 0 0;
  background: #f6faf7;
  line-height: 1.65;
}
.markdown-body >>> .ai-subhead::before {
  content: '';
  position: absolute;
  top: 15px;
  left: 9px;
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: #008b4b;
}
.markdown-body >>> .ai-kv-key,
.markdown-body >>> .ai-kv-key strong,
.markdown-body >>> .ai-kv-sep {
  color: #64748b;
  font-weight: 400;
}
.markdown-body >>> .ai-kv-val {
  color: #0f172a;
}
.markdown-body >>> :first-child {
  margin-top: 0;
}
.markdown-body >>> ul,
.markdown-body >>> ol {
  padding-left: 24px;
  margin: 8px 0;
}
.markdown-body >>> li > p {
  margin: 3px 0;
}
.markdown-body >>> blockquote {
  margin: 12px 0;
  padding: 10px 14px;
  border-left: 3px solid #a6c9b5;
  border-radius: 0 9px 9px 0;
  background: #f2f7f4;
  color: #475569;
}
.markdown-body >>> .ai-callout {
  border: 1px solid #d4ebdc;
  border-left: 3px solid #008b4b;
  border-radius: 9px;
}
.markdown-body >>> .ai-callout.success {
  background: #f0fdf4;
  color: #006334;
}
.markdown-body >>> .ai-callout.warn {
  border-color: #f3dfb5;
  border-left-color: #d59a39;
  background: #fffbeb;
  color: #92400e;
}
.markdown-body >>> hr {
  border: 0;
  border-top: 1px solid #e2e8f0;
  margin: 14px 0;
}
.markdown-body >>> code {
  padding: 1px 5px;
  border: 1px solid rgba(0, 99, 52, 0.18);
  border-radius: 4px;
  background: #f0fdf4;
  color: #006334;
  font: 12px/1.6 Consolas, monospace;
}
.markdown-body >>> .ai-code-block {
  max-width: 100%;
  margin: 10px 0;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
  overflow: hidden;
  background: #f8fafc;
}
.markdown-body >>> .ai-code-head,
.markdown-body >>> .ai-table-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 5px 10px;
  border-bottom: 1px solid #e2e8f0;
  color: #64748b;
  font-size: 11px;
}
.markdown-body >>> [data-copy-code],
.markdown-body >>> [data-copy-table] {
  flex: none;
  padding: 2px 5px;
  border: 0;
  border-radius: 4px;
  background: #f0fdf4;
  color: #008b4b;
  cursor: pointer;
  font: inherit;
}
.markdown-body >>> [data-copy-code]:hover,
.markdown-body >>> [data-copy-table]:hover {
  color: #00763f;
}
.markdown-body >>> [data-copy-code]:focus-visible,
.markdown-body >>> [data-copy-table]:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 2px;
}
.markdown-body >>> pre {
  max-width: 100%;
  margin: 0;
  padding: 10px 12px;
  overflow-x: auto;
  background: #0f172a;
  white-space: pre;
  overflow-wrap: normal;
}
.markdown-body >>> pre code {
  padding: 0;
  border: 0;
  background: transparent;
  color: #e2e8f0;
}
.markdown-body >>> .ai-table-scroll {
  max-width: 100%;
  overflow-x: auto;
}
.markdown-body >>> .ai-table-card {
  max-width: 100%;
  margin: 14px 0;
  border: 1px solid #e0e9e3;
  border-radius: 10px;
  overflow: hidden;
}
.markdown-body >>> .ai-table-head {
  padding: 5px 10px;
  border-color: #edf2ee;
  background: #ffffff;
}
.markdown-body >>> [data-copy-table] {
  background: transparent;
}
.markdown-body >>> [data-copy-table]:hover {
  background: #f0f8f3;
}
.markdown-body >>> table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
}
.markdown-body >>> th,
.markdown-body >>> td {
  padding: 9px 12px;
  border-bottom: 1px solid #edf2ee;
  vertical-align: top;
  overflow-wrap: normal;
}
.markdown-body >>> th {
  background: #f4f7f5;
  color: #475569;
  white-space: nowrap;
}
.markdown-body >>> tbody tr:last-child td {
  border-bottom: 0;
}
.markdown-body >>> tbody tr:hover {
  background: #f5fbf7;
}
.markdown-body >>> .ai-numeric {
  color: #0f172a;
  white-space: nowrap;
}
.markdown-body >>> .ai-align-left {
  text-align: left;
}
.markdown-body >>> .ai-align-center {
  text-align: center;
}
.markdown-body >>> .ai-align-right {
  text-align: right;
}
.ai-dialog {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  overflow: hidden;
}
.ai-dialog >>> .el-dialog:not(.is-fullscreen) {
  display: flex;
  flex-direction: column;
  max-width: 100%;
  max-height: min(85vh, calc(100vh - 48px));
  margin: 0 !important;
  border-radius: 10px;
  overflow: hidden;
}
.ai-dialog >>> .el-dialog__header {
  flex: none;
  padding: 16px 48px 16px 20px;
  border-bottom: 1px solid #e2e8f0;
}
.ai-dialog >>> .el-dialog__title {
  color: #1e293b;
  font-size: 16px;
  font-weight: 600;
}
.ai-dialog >>> .el-dialog__headerbtn:hover .el-dialog__close,
.ai-dialog >>> .el-dialog__headerbtn:focus .el-dialog__close {
  color: #008b4b;
}
.ai-dialog >>> .el-dialog__body {
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow-y: auto;
  padding: 16px 20px;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.6;
}
.ai-dialog >>> .el-dialog__footer {
  flex: none;
  padding: 12px 20px;
  border-top: 1px solid #e2e8f0;
  background: #f8fafc;
}
.ai-dialog >>> .el-dialog__footer .action-group {
  justify-content: flex-end;
}
.dialog-content,
.action-form {
  min-width: 0;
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
.audit-status {
  flex-basis: 100%;
  width: fit-content;
}
.table-scroll {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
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
  padding: 9px 10px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
  vertical-align: top;
}
.management-table th,
.audit-table th {
  background: #f8fafc;
  color: #475569;
  font-weight: 600;
  white-space: nowrap;
}
.management-table td:first-child,
.audit-table td {
  overflow-wrap: anywhere;
}
.audit-table td {
  min-width: 80px;
}
.audit-table td:first-child {
  min-width: 110px;
}
.audit-table td:nth-child(3),
.audit-table td:nth-child(5) {
  min-width: 140px;
}
.management-table td:first-child {
  min-width: 150px;
}
.management-table td:nth-child(2) {
  min-width: 110px;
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
.ai-workspace >>> .el-pagination,
.ai-dialog >>> .el-pagination {
  max-width: 100%;
  padding: 2px 0;
  color: #475569;
}
.ai-workspace >>> .el-pagination.is-background .el-pager li:not(.disabled).active,
.ai-dialog >>> .el-pagination.is-background .el-pager li:not(.disabled).active {
  background: #008b4b;
  color: #ffffff;
}
.ai-workspace >>> .el-pagination.is-background .el-pager li:not(.disabled):hover,
.ai-dialog >>> .el-pagination.is-background .el-pager li:not(.disabled):hover,
.ai-workspace >>> .el-pagination button:hover,
.ai-dialog >>> .el-pagination button:hover {
  color: #008b4b;
}
.ai-workspace >>> .el-pagination.is-background .el-pager li:not(.disabled).active:hover,
.ai-dialog >>> .el-pagination.is-background .el-pager li:not(.disabled).active:hover {
  background: #00763f;
  color: #ffffff;
}
.ai-workspace >>> .el-pagination button:focus-visible,
.ai-dialog >>> .el-pagination button:focus-visible,
.ai-workspace >>> .el-pager li:focus-visible,
.ai-dialog >>> .el-pager li:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 1px;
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
@media (max-width: 1180px) {
  .ai-workspace,
  .ai-workspace.history-visible {
    grid-template-columns: minmax(0, 1fr);
    height: auto;
    min-height: 0;
  }
  .history-panel {
    max-height: 260px;
  }
  .history-top {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  }
  .history-foot {
    flex-direction: row;
    flex-wrap: wrap;
    justify-content: space-between;
  }
  .chat-shell {
    height: calc(100vh - 172px);
    min-height: 520px;
  }
  .topbar-identity {
    flex: 1 1 100%;
  }
  .topbar-actions {
    margin-left: 36px;
  }
}
@media (max-width: 780px) {
  .ai-workspace {
    gap: 10px;
  }
  .chat-topbar,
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
    grid-template-columns: minmax(0, 1fr);
  }
  .model-picker {
    flex: 1 1 260px;
    max-width: 100%;
  }
  .topbar-actions {
    margin-left: 0;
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
  .ai-dialog >>> .el-dialog__header,
  .ai-dialog >>> .el-dialog__body,
  .ai-dialog >>> .el-dialog__footer {
    padding-left: 14px;
    padding-right: 14px;
  }
  .ai-dialog >>> .el-dialog__header {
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
  .green-spinner,
  .stream-cursor,
  .breathing-dots i {
    animation: none;
  }
  .prompt-pill,
  .model-picker,
  .agent-pill,
  .input-box,
  .history-actions,
  .message-actions,
  .user .message-actions .action-group,
  .send-button,
  .toast-enter-active,
  .toast-leave-active,
  .float-enter-active,
  .float-leave-active {
    transition: none;
  }
  .prompt-pill:not(:disabled):hover {
    transform: none;
  }
}
</style>
