<template>
  <div class="third-party-page" v-loading="catalogLoading || (loading && activePanel !== 'dingtalk')">
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-setting" aria-hidden="true" /></span>
        <div class="head-title-wrap">
          <div class="title-row">
            <h1 class="page-title">系统配置</h1>
            <span v-if="canViewServices && services.length" class="head-tag enabled-count">
              第三方服务 {{ enabledServiceCount }}/{{ services.length }} 已启用
            </span>
            <span v-if="baseItems.length" class="head-tag">系统配置 {{ baseItems.length }} 项</span>
            <span v-if="activePanel && !canManage && !baseComponent" class="head-tag">
              {{ activePanel === 'dingtalk' ? '连接与考勤只读' : '只读' }}
            </span>
          </div>
          <p>集中管理外部第三方服务接入与 ERP 内部业务规则、字典及基础设置</p>
        </div>
      </div>
      <el-button size="small" icon="el-icon-refresh" class="btn-refresh" :loading="loading || refreshing"
        :disabled="catalogLoading" @click="refreshAll">刷新</el-button>
    </header>

    <el-alert v-if="catalogError" :title="catalogError" type="error" :closable="false" />
    <div class="service-layout">
      <aside class="service-nav-card" aria-label="配置目录">
        <el-input v-model="search" class="nav-search" size="small" prefix-icon="el-icon-search"
          placeholder="搜索配置，如税率、钉钉、字典" aria-label="搜索配置项" clearable />
        <section v-if="filteredServices.length" class="nav-section">
          <h2>第三方服务<small>外部接入</small></h2>
          <div class="nav-services">
            <button v-for="svc in filteredServices" :key="svc.code" type="button"
              :aria-pressed="String(activeService === svc.code)" class="nav-service-item"
              :class="{ active: activeService === svc.code }" @click="selectService(svc.code)">
              <span class="nav-item-main">
                <span class="status-dot" :class="svc.dotClass" />
                <span class="nav-item-text">
                  <span class="nav-item-name">{{ svc.name }}</span>
                  <span v-if="svc.subText" class="nav-item-sub" :title="svc.subText">{{ svc.subText }}</span>
                </span>
              </span>
              <span class="nav-item-badge" :class="svc.badgeClass">{{ svc.statusText }}</span>
            </button>
          </div>
        </section>
        <section v-if="baseGroups.length" class="nav-section">
          <h2>系统配置<small>内部规则与字典</small></h2>
          <div class="base-nav">
            <div v-for="group in baseGroups" :key="group.key" class="nav-group" :class="{ 'wide-group': group.items.length > 2 }">
              <h3>{{ group.label }}</h3>
              <button v-for="item in group.items" :key="item.code" type="button" class="nav-service-item"
                :aria-pressed="String(activeService === item.code)" :class="{ active: activeService === item.code }"
                @click="selectService(item.code)">
                <span class="nav-item-main">
                  <i :class="item.icon" aria-hidden="true" />
                  <span class="nav-item-name">{{ item.title }}</span>
                </span>
                <span class="nav-item-detail">{{ item.detail }}</span>
              </button>
            </div>
          </div>
        </section>
        <p v-if="!catalogLoading && !catalogError && !baseGroups.length && !filteredServices.length"
          class="nav-empty" role="status">{{ catalog.length ? '未匹配到相关配置项' : '暂无可查看的配置项' }}</p>
      </aside>

      <!-- 右侧配置工作区 -->
      <section class="service-workspace">
        <keep-alive>
          <component v-if="baseComponent" :is="baseComponent" :key="activeService" ref="basePanel"
            @select-service="selectService" />
        </keep-alive>
        <section v-if="activePanel === 'ai' && aiEmpty" class="workspace-card">
          <div class="workspace-head">
            <div class="workspace-head-left">
              <div class="workspace-title-row">
                <h2 class="workspace-title">AI 模型服务</h2>
                <el-tag size="small" type="info" effect="plain">未配置</el-tag>
              </div>
            </div>
            <div class="workspace-head-actions">
              <el-switch :value="false" disabled aria-label="AI 模型服务未配置" />
              <el-button v-if="canManage" size="small" type="success" @click="creatingAiProvider = true">配置厂商</el-button>
            </div>
          </div>
        </section>
        <crm-ai-provider-settings
          v-if="canViewServices"
          ref="ai"
          v-show="activePanel === 'ai' && !aiEmpty"
          :can-manage="canManage"
          @state="aiStatus = $event"
        />
        <ding-talk-settings
          v-if="canViewServices"
          ref="dingtalk"
          v-show="activePanel === 'dingtalk'"
          :active="activePanel === 'dingtalk'"
          :can-manage="canManage"
          @select-service="selectService"
          @state="dingtalkStatus = $event"
        />

        <section v-if="activePanel === 'oss'" class="workspace-card">
          <!-- 服务顶部状态与操作栏 -->
          <div class="workspace-head">
            <div class="workspace-head-left">
              <div class="workspace-title-row">
                <h2 class="workspace-title">阿里云对象存储 (OSS)</h2>
                <el-tag size="small" :type="serviceTagType" effect="plain">
                  {{ serviceHeaderBadge }}
                </el-tag>
              </div>
              <div class="workspace-meta-row">
                <span>生效来源：<b>{{ effectiveSourceLabel }}</b></span>
                <span class="meta-sep">·</span>
                <span>最近检测：{{ meta.last_checked_at || '尚未检测' }}</span>
                <template v-if="meta.updated_by_name">
                  <span class="meta-sep">·</span>
                  <span>更新人：{{ meta.updated_by_name }}</span>
                </template>
                <template v-if="meta.updated_at">
                  <span class="meta-sep">·</span>
                  <span>更新时间：{{ meta.updated_at }}</span>
                </template>
              </div>
            </div>

            <div class="workspace-head-actions">
              <el-button
                v-if="$can(['system.storage_files.view', 'system.storage_files.manage'])"
                size="small"
                icon="el-icon-folder-opened"
                class="btn-refresh"
                @click="$router.push('/system/storage-files')"
              >
                管理业务文件与图纸
              </el-button>
              <div class="enable-switch-wrap">
                <span class="enable-label">{{ form.enabled ? '已启用' : '未启用' }}</span>
                <el-switch
                  v-model="form.enabled"
                  :disabled="!canManage"
                  active-color="#008b4b"
                  inactive-color="#cbd5e1"
                />
              </div>
              <el-button
                v-if="canManage"
                size="small"
                icon="el-icon-link"
                class="btn-check"
                :loading="checking"
                :disabled="saving"
                @click="handleCheckConnection"
              >
                连通性检测
              </el-button>
              <el-button
                v-if="canManage"
                size="small"
                type="success"
                icon="el-icon-check"
                class="btn-theme-save"
                :loading="saving"
                :disabled="checking"
                @click="handleSave"
              >
                保存配置
              </el-button>
            </div>
          </div>

          <!-- 实时检测结果或最近检测摘要 -->
          <el-alert
            v-if="liveCheck"
            :title="liveCheck.ok ? '连通性检测通过' : '连通性检测失败'"
            :description="liveCheck.message"
            :type="liveCheck.ok ? 'success' : 'error'"
            show-icon
            closable
            class="check-alert"
            @close="liveCheck = null"
          />
          <div
            v-else-if="meta.last_check_status === 'failed' && meta.last_check_message"
            class="last-check-warn"
          >
            <i class="el-icon-warning-outline" />
            <span>上次检测异常（{{ meta.last_checked_at }}）：{{ meta.last_check_message }}</span>
          </div>

          <!-- 主配置表单 -->
          <el-form
            ref="ossForm"
            :model="form"
            :rules="rules"
            label-position="top"
            size="small"
            :disabled="!canManage"
            class="oss-config-form"
            :class="{ 'is-readonly-view': !canManage }"
          >
            <!-- 分块 1：基础连接信息 -->
            <div class="form-section">
              <div class="section-head">
                <div class="section-title-group">
                  <span class="section-bar" />
                  <h3>基础连接信息</h3>
                </div>
              </div>

              <div class="form-grid-2">
                <el-form-item label="地域 Region" prop="region">
                  <el-select
                    v-model="form.region"
                    filterable
                    allow-create
                    default-first-option
                    placeholder="选择或输入官方地域 ID，如 cn-qingdao"
                    style="width: 100%"
                    @change="onRegionChange"
                  >
                    <el-option
                      v-for="item in regions"
                      :key="item.region"
                      :label="`${item.label} · ${item.region}`"
                      :value="item.region"
                    />
                  </el-select>
                </el-form-item>

                <el-form-item label="访问端点 Endpoint（外网）" prop="endpoint">
                  <el-input
                    v-model.trim="form.endpoint"
                    placeholder="例如：oss-cn-qingdao.aliyuncs.com"
                  />
                </el-form-item>

                <el-form-item label="存储空间 Bucket" prop="bucket">
                  <el-input
                    v-model.trim="form.bucket"
                    placeholder="3~63 位小写字母、数字或短横线，如 example-erp-prod"
                  />
                </el-form-item>
              </div>
            </div>

            <!-- 分块 2：访问凭证 -->
            <div class="form-section">
              <div class="section-head">
                <div class="section-title-group">
                  <span class="section-bar" />
                  <h3>访问凭证（AccessKey）</h3>
                </div>
                <el-button
                  v-if="canManage && meta.has_credentials"
                  size="mini"
                  icon="el-icon-key"
                  class="btn-rotate-inline"
                  @click="openRotateDialog"
                >
                  更换密钥
                </el-button>
              </div>

              <!-- 已保存凭证：正常查看展示脱敏掩码，支持输密码解密展示并复制 -->
              <div v-if="meta.has_credentials">
                <div class="form-grid-2">
                  <el-form-item label="AccessKey ID">
                    <div class="secret-value-bar" :class="{ 'is-revealed': !!revealedSecrets.access_key_id }">
                      <div class="secret-value-main">
                        <code class="secret-code">{{ revealedSecrets.access_key_id || meta.access_key_id_masked || '已加密保存' }}</code>
                        <span v-if="revealedSecrets.access_key_id" class="secret-chip chip-revealed">
                          <i class="el-icon-view" /> 已解密明文
                        </span>
                        <span v-else-if="meta.has_secret_password" class="secret-chip chip-encrypted">
                          <i class="el-icon-lock" /> AES 加密存储
                        </span>
                        <span v-else class="secret-chip chip-legacy">
                          <i class="el-icon-warning-outline" /> 旧版未设密码
                        </span>
                      </div>
                      <div class="secret-value-actions">
                        <template v-if="revealedSecrets.access_key_id">
                          <el-button
                            size="mini"
                            icon="el-icon-document-copy"
                            class="btn-secret-action"
                            :disabled="false"
                            @click="copyRevealedField('access_key_id', 'AccessKey ID')"
                          >
                            复制
                          </el-button>
                          <el-button
                            size="mini"
                            icon="el-icon-view"
                            class="btn-secret-ghost"
                            :disabled="false"
                            @click="hideRevealedSecrets"
                          >
                            恢复掩码
                          </el-button>
                        </template>
                        <template v-else>
                          <el-button
                            size="mini"
                            icon="el-icon-document-copy"
                            class="btn-secret-action"
                            :disabled="!meta.has_secret_password"
                            :title="meta.has_secret_password ? '输入加密密码解密并复制 AccessKey ID' : '该密钥为旧版加密保存，请由管理员点击右上角「更换密钥」并设置加密密码'"
                            @click="openOssDecrypt('access_key_id', 'AccessKey ID', meta.access_key_id_masked)"
                          >
                            解密复制
                          </el-button>
                        </template>
                      </div>
                    </div>
                  </el-form-item>

                  <el-form-item label="AccessKey Secret">
                    <div class="secret-value-bar" :class="{ 'is-revealed': !!revealedSecrets.access_key_secret }">
                      <div class="secret-value-main">
                        <code class="secret-code">{{ revealedSecrets.access_key_secret || meta.access_key_secret_masked || '已加密保存' }}</code>
                        <span v-if="revealedSecrets.access_key_secret" class="secret-chip chip-revealed">
                          <i class="el-icon-view" /> 已解密明文
                        </span>
                        <span v-else-if="meta.has_secret_password" class="secret-chip chip-encrypted">
                          <i class="el-icon-lock" /> AES 加密存储
                        </span>
                        <span v-else class="secret-chip chip-legacy">
                          <i class="el-icon-warning-outline" /> 旧版未设密码
                        </span>
                      </div>
                      <div class="secret-value-actions">
                        <template v-if="revealedSecrets.access_key_secret">
                          <el-button
                            size="mini"
                            icon="el-icon-document-copy"
                            class="btn-secret-action"
                            :disabled="false"
                            @click="copyRevealedField('access_key_secret', 'AccessKey Secret')"
                          >
                            复制
                          </el-button>
                          <el-button
                            size="mini"
                            icon="el-icon-view"
                            class="btn-secret-ghost"
                            :disabled="false"
                            @click="hideRevealedSecrets"
                          >
                            恢复掩码
                          </el-button>
                        </template>
                        <template v-else>
                          <el-button
                            size="mini"
                            icon="el-icon-document-copy"
                            class="btn-secret-action"
                            :disabled="!meta.has_secret_password"
                            :title="meta.has_secret_password ? '输入加密密码解密并复制 AccessKey Secret' : '该密钥为旧版加密保存，请由管理员点击右上角「更换密钥」并设置加密密码'"
                            @click="openOssDecrypt('access_key_secret', 'AccessKey Secret', meta.access_key_secret_masked)"
                          >
                            解密复制
                          </el-button>
                        </template>
                      </div>
                    </div>
                  </el-form-item>
                </div>

                <div v-if="!meta.has_secret_password" class="field-hint secret-section-hint">
                  旧版方式保存，暂未设置解密密码；如需解密复制请点击右上角「更换密钥」。
                </div>
              </div>

              <!-- 只读模式且尚未配置凭证 -->
              <div v-else-if="!canManage" class="form-grid-2">
                <el-form-item label="AccessKey ID">
                  <div class="secret-value-bar">
                    <span class="secret-empty-text">尚未配置 AccessKey ID</span>
                  </div>
                </el-form-item>
                <el-form-item label="AccessKey Secret">
                  <div class="secret-value-bar">
                    <span class="secret-empty-text">尚未配置 AccessKey Secret</span>
                  </div>
                </el-form-item>
              </div>

              <!-- 首次配置：明文录入密钥（不隐藏）+ 设置加密密码 -->
              <div v-else>
                <div class="form-grid-2">
                  <el-form-item label="AccessKey ID" prop="access_key_id">
                    <div class="plain-input-row">
                      <el-input
                        v-model.trim="form.access_key_id"
                        type="text"
                        placeholder="输入阿里云 RAM 用户的 AccessKey ID"
                        autocomplete="off"
                      />
                      <el-button
                        v-if="form.access_key_id"
                        size="small"
                        icon="el-icon-document-copy"
                        class="btn-inline-copy"
                        :disabled="false"
                        @click="copyFormInput(form.access_key_id, 'AccessKey ID')"
                      >
                        复制
                      </el-button>
                    </div>
                  </el-form-item>

                  <el-form-item label="AccessKey Secret" prop="access_key_secret">
                    <div class="plain-input-row">
                      <el-input
                        v-model.trim="form.access_key_secret"
                        type="text"
                        placeholder="输入对应的 AccessKey Secret"
                        autocomplete="off"
                      />
                      <el-button
                        v-if="form.access_key_secret"
                        size="small"
                        icon="el-icon-document-copy"
                        class="btn-inline-copy"
                        :disabled="false"
                        @click="copyFormInput(form.access_key_secret, 'AccessKey Secret')"
                      >
                        复制
                      </el-button>
                    </div>
                  </el-form-item>

                  <el-form-item label="密钥加密密码" prop="encryption_password">
                    <el-input
                      v-model="form.encryption_password"
                      type="password"
                      show-password
                      placeholder="4 至 128 个字符，解密复制时需输入"
                      autocomplete="new-password"
                    />
                  </el-form-item>

                  <el-form-item label="确认加密密码" prop="encryption_password_confirm">
                    <el-input
                      v-model="form.encryption_password_confirm"
                      type="password"
                      show-password
                      placeholder="再次输入加密密码"
                      autocomplete="new-password"
                    />
                  </el-form-item>
                </div>
              </div>
            </div>

            <!-- 分块 3：高级配置 -->
            <el-collapse ref="advancedConfig" v-model="advancedPanels" class="advanced-config">
              <el-collapse-item name="advanced">
                <div slot="title" class="section-title-group">
                  <span class="section-bar" />
                  <h3>高级配置</h3>
                </div>

                <div class="form-grid-2">
                  <el-form-item label="对象目录前缀 Prefix（选填）" prop="prefix">
                    <el-input
                      v-model.trim="form.prefix"
                      placeholder="例如：erp/prod（留空写入根目录）"
                    />
                  </el-form-item>

                  <el-form-item label="启用内网连接">
                    <div class="switch-row">
                      <el-switch
                        v-model="useInternalEndpoint"
                        active-color="#008b4b"
                        inactive-color="#cbd5e1"
                        @change="onInternalEndpointChange"
                      />
                      <span class="switch-desc">{{ useInternalEndpoint ? '使用内网端点' : '使用外网端点' }}</span>
                    </div>
                  </el-form-item>

                  <el-form-item label="内网端点 Internal Endpoint" prop="internal_endpoint">
                    <el-input
                      v-model.trim="form.internal_endpoint"
                      :disabled="!canManage || !useInternalEndpoint"
                      placeholder="例如：oss-cn-qingdao-internal.aliyuncs.com"
                    />
                  </el-form-item>

                  <el-form-item label="签名版本 Signature Version" prop="signature_version">
                    <el-radio-group v-model="form.signature_version" class="theme-radio-group">
                      <el-radio label="v4">V4 签名</el-radio>
                      <el-radio label="v1">V1 签名</el-radio>
                    </el-radio-group>
                  </el-form-item>

                  <el-form-item label="启用 HTTPS (SSL)">
                    <div class="switch-row">
                      <el-switch
                        v-model="form.use_ssl"
                        active-color="#008b4b"
                        inactive-color="#cbd5e1"
                      />
                      <span class="switch-desc">{{ form.use_ssl ? 'https://' : 'http://' }}</span>
                    </div>
                  </el-form-item>

                  <el-form-item label="启用 CNAME 自定义域名">
                    <div class="switch-row">
                      <el-switch
                        v-model="form.is_cname"
                        active-color="#008b4b"
                        inactive-color="#cbd5e1"
                      />
                      <span class="switch-desc">{{ form.is_cname ? '已开启' : '未开启' }}</span>
                    </div>
                  </el-form-item>

                  <el-form-item label="自定义访问域名 Domain" prop="domain">
                    <el-input
                      v-model.trim="form.domain"
                      placeholder="例如：media.example.com（开启 CNAME 时必填）"
                    />
                  </el-form-item>
                </div>

                <div class="form-grid-3 timeout-grid">
                  <el-form-item label="请求超时 Timeout（秒）" prop="timeout">
                    <el-input-number
                      v-model="form.timeout"
                      :min="1"
                      :max="300"
                      controls-position="right"
                      style="width: 100%"
                    />
                  </el-form-item>

                  <el-form-item label="连接超时 Connect Timeout（秒）" prop="connect_timeout">
                    <el-input-number
                      v-model="form.connect_timeout"
                      :min="1"
                      :max="120"
                      controls-position="right"
                      style="width: 100%"
                    />
                  </el-form-item>

                  <el-form-item label="最大重试次数 Max Retries" prop="max_retries">
                    <el-input-number
                      v-model="form.max_retries"
                      :min="0"
                      :max="10"
                      controls-position="right"
                      style="width: 100%"
                    />
                  </el-form-item>
                </div>
              </el-collapse-item>
            </el-collapse>
          </el-form>
        </section>
      </section>
    </div>

    <!-- 居中遮罩弹窗：更换访问密钥 -->
    <el-dialog
      title="更换访问密钥（阿里云 OSS）"
      :visible.sync="rotate.visible"
      width="560px"
      top="8vh"
      custom-class="oss-secret-dialog"
      :close-on-click-modal="false"
      @closed="resetRotateForm"
    >
      <div class="dialog-warn-banner">
        <i class="el-icon-lock" />
        <span>
          密钥采用 AES 加密存储。解密复制时需输入本次设置的加密密码。
        </span>
      </div>

      <el-form
        ref="rotateForm"
        :model="rotate"
        :rules="rotateRules"
        label-position="top"
        size="small"
      >
        <el-form-item label="当前 AccessKey ID">
          <el-input :value="meta.access_key_id_masked" readonly class="readonly-secret-input" />
        </el-form-item>
        <el-form-item label="新 AccessKey ID" prop="access_key_id">
          <div class="plain-input-row">
            <el-input
              v-model.trim="rotate.access_key_id"
              type="text"
              placeholder="请输入新的阿里云 AccessKey ID"
              autocomplete="off"
            />
            <el-button
              v-if="rotate.access_key_id"
              size="small"
              icon="el-icon-document-copy"
              class="btn-inline-copy"
              @click="copyFormInput(rotate.access_key_id, '新 AccessKey ID')"
            >
              复制
            </el-button>
          </div>
        </el-form-item>
        <el-form-item label="新 AccessKey Secret" prop="access_key_secret">
          <div class="plain-input-row">
            <el-input
              v-model.trim="rotate.access_key_secret"
              type="text"
              placeholder="请输入对应的 AccessKey Secret"
              autocomplete="off"
            />
            <el-button
              v-if="rotate.access_key_secret"
              size="small"
              icon="el-icon-document-copy"
              class="btn-inline-copy"
              @click="copyFormInput(rotate.access_key_secret, '新 AccessKey Secret')"
            >
              复制
            </el-button>
          </div>
        </el-form-item>
        <div class="form-grid-2">
          <el-form-item label="密钥加密密码" prop="encryption_password">
            <el-input
              v-model="rotate.encryption_password"
              type="password"
              show-password
              placeholder="4 至 128 个字符，解密复制时需输入"
              autocomplete="new-password"
            />
          </el-form-item>
          <el-form-item label="确认加密密码" prop="encryption_password_confirm">
            <el-input
              v-model="rotate.encryption_password_confirm"
              type="password"
              show-password
              placeholder="请再次输入加密密码"
              autocomplete="new-password"
            />
          </el-form-item>
        </div>
      </el-form>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="rotate.saving" @click="rotate.visible = false">取消</el-button>
        <el-button
          size="small"
          class="btn-check"
          :loading="rotate.saving && rotate.verifyMode"
          :disabled="rotate.saving"
          @click="submitRotate(true)"
        >
          校验连通并更换
        </el-button>
        <el-button
          size="small"
          type="success"
          class="btn-theme-save"
          :loading="rotate.saving && !rotate.verifyMode"
          :disabled="rotate.saving"
          @click="submitRotate(false)"
        >
          直接更换
        </el-button>
      </span>
    </el-dialog>

    <!-- 解密复制弹窗（阿里云 OSS） -->
    <secret-decrypt-dialog
      :visible.sync="decryptDialog.visible"
      service-name="阿里云对象存储 (OSS)"
      :target-key="decryptDialog.targetKey"
      :target-label="decryptDialog.targetLabel"
      :masked-preview="decryptDialog.maskedPreview"
      :fields="[
        { key: 'access_key_id', label: 'AccessKey ID' },
        { key: 'access_key_secret', label: 'AccessKey Secret' }
      ]"
      :decrypt-fn="decryptOssRequest"
      @decrypted="onOssDecrypted"
    />
  </div>
</template>

<script>
import VueRouter from 'vue-router'
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import CrmAiProviderSettings from '@/components/system/CrmAiProviderSettings.vue'
import SsoMappingSettings from './SsoMappingSettings.vue'
import BrandSettings from './BrandSettings.vue'
import FinanceRuleSettings from './FinanceRuleSettings.vue'
import CrmRuleSettings from './CrmRuleSettings.vue'
import SalesRuleSettings from './SalesRuleSettings.vue'
import AftersalesRuleSettings from './AftersalesRuleSettings.vue'
import InventoryDictSettings from './InventoryDictSettings.vue'
import PaymentBaseSettings from '@/views/erp/finance/paymentRequest/PaymentBaseSettings.vue'
import DingTalkSettings from './DingTalkSettings.vue'
import AttendanceCalendarSettings from './AttendanceCalendarSettings.vue'
import SecretDecryptDialog from '@/components/system/SecretDecryptDialog.vue'
import { copyPlainText } from '@/utils/clipboard'
import { getServiceCatalog, getAliyunOssConfig, saveAliyunOssConfig, rotateAliyunOssSecret, checkAliyunOssConnection, decryptAliyunOssSecret } from '../../../api/erp/thirdPartyService'

// 目录和可见范围以服务端为准。仅补充面板内可搜索的业务词，不预置条数或启用状态。
const panelDetails = {
  dingtalk: '考勤 · 报销付款 · Stream',
  attendance_calendar: '冬夏令时 · 休假',
  brand: '名称 · 域名',
  sso: '登录组 · 角色',
  finance_rules: '税率 · 限额',
  finance: '主体 · 费用',
  inventory: '质检 · 库位',
  crm_rules: '画像 · 词库',
  sales_rules: '优先级 · 附件',
  aftersales_rules: '字典 · 附件'
}
const searchTerms = {
  ai: '第三方服务 外部接入 厂商 识图 DeepSeek 千问',
  oss: '第三方服务 外部接入 对象存储 附件 图片 图纸 Bucket',
  dingtalk: '第三方服务 外部接入 考勤 审批 模板 员工映射 绑定 连接 凭据 密钥 报销 付款 Stream 实时同步',
  attendance_calendar: '作息 节假日 休假 法定假日 放假 调休 冬夏令时 工时 周休 单休 双休 大小周 值班 排班',
  brand: '系统名称 简称 媒体域名 公司名 公司显示名',
  sso: '权限组 默认角色 部门负责人 销售员',
  finance_rules: '发票 含税上限 采购 收款 付款 过账 流水 账户类型 手续费类型',
  finance: '费用大类 钉钉 报销 关键词 主体匹配 别名 回退',
  inventory: '库存调整原因 质检责任方 质检问题分类 库位用途 调拨目标 仓库类型',
  crm_rules: '线索 经营驾驶舱 超期 休息日 客户画像 等级 行业 跟进记录 重点动作',
  sales_rules: '订单 退货原因 允许格式 文件上限',
  aftersales_rules: '故障 问题分类 允许格式 文件上限'
}

export default {
  mixins: [createTabRefreshMixin(function () {
    if (this.refreshing || !this.canViewServices) return
    const { ai, dingtalk } = this.$refs
    if (ai && !ai.busy) ai.load({ preserveDraft: true })
    if (dingtalk && !dingtalk.busy) {
      if (dingtalk.saved) dingtalk.refreshSummary({ fromTab: true })
      else dingtalk.load()
    }
    if (!this.loading && !this.saving && !this.checking && !this.hasOssDraft()) this.loadOss({ preserveDraft: true })
  })],
  name: 'SystemThirdPartyServices',
  components: {
    DingTalkSettings,
    SecretDecryptDialog,
    // 共享表单在无记录时也会自动建立首个预设草稿。仅本页将首家厂商默认关闭，
    // 选择其他预设时同样保持关闭，已有配置仍按服务端状态回显。
    CrmAiProviderSettings: {
      extends: CrmAiProviderSettings,
      data: () => ({ form: { enabled: false } }),
      methods: {
        enterDraftFromPreset(...args) {
          CrmAiProviderSettings.methods.enterDraftFromPreset.apply(this, args)
          if (!this.providers.length) this.form.enabled = false
        }
      }
    }
  },
  data() {
    const validateDomain = (rule, value, callback) => {
      if (this.form.is_cname && !String(value || '').trim()) {
        return callback(new Error('启用 CNAME 自定义域名时必须填写自定义访问域名'))
      }
      callback()
    }
    const validateBucket = (rule, value, callback) => {
      const val = String(value || '').trim()
      if (!val) return callback(new Error('请填写存储空间 Bucket 名称'))
      if (!/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/.test(val)) {
        return callback(new Error('Bucket 须为 3~63 位小写字母、数字或短横线，且以字母或数字开头结尾'))
      }
      callback()
    }
    const validateInternalEndpoint = (rule, value, callback) => {
      if (this.useInternalEndpoint && !String(value || '').trim()) {
        return callback(new Error('启用内网连接时必须填写内网端点'))
      }
      callback()
    }
    const validateEncPassword = (rule, value, callback) => {
      const length = Array.from(String(value || '').trim()).length
      if (!length) return callback(new Error('请设置密钥加密密码'))
      if (length < 4 || length > 128) return callback(new Error('加密密码去除首尾空格后须为 4 至 128 个字符'))
      callback()
    }
    const validateFirstEncPassword = (rule, value, callback) => {
      if (this.meta.has_credentials) return callback()
      validateEncPassword(rule, value, callback)
    }
    const validateFirstEncPasswordConfirm = (rule, value, callback) => {
      if (this.meta.has_credentials) return callback()
      if (!value) return callback(new Error('请再次输入加密密码'))
      if (value !== this.form.encryption_password) return callback(new Error('两次输入的加密密码不一致'))
      callback()
    }
    const validateRotateEncPasswordConfirm = (rule, value, callback) => {
      if (!value) return callback(new Error('请再次输入加密密码'))
      if (value !== this.rotate.encryption_password) return callback(new Error('两次输入的加密密码不一致'))
      callback()
    }
    return {
      activeService: '',
      search: '',
      ossLoadError: false,
      catalog: [],
      catalogLoading: false,
      catalogError: '',
      aiStatus: {},
      creatingAiProvider: false,
      dingtalkStatus: {},
      refreshing: false,
      advancedPanels: [],
      useInternalEndpoint: false,
      loading: false,
      saving: false,
      checking: false,
      liveCheck: null,
      regions: [],
      revealedSecrets: {
        access_key_id: '',
        access_key_secret: ''
      },
      decryptDialog: {
        visible: false,
        targetKey: 'access_key_secret',
        targetLabel: 'AccessKey Secret',
        maskedPreview: ''
      },
      meta: {
        configured: false,
        effective_source: 'unconfigured',
        env_fallback_configured: false,
        has_credentials: false,
        has_secret_password: false,
        access_key_id_masked: '',
        access_key_secret_masked: '',
        encryption_algorithm: '',
        last_check_status: null,
        last_check_message: '',
        last_checked_at: '',
        business_version: 0,
        updated_by_name: '',
        updated_at: ''
      },
      form: {
        enabled: false,
        region: 'cn-qingdao',
        endpoint: 'oss-cn-qingdao.aliyuncs.com',
        internal_endpoint: '',
        bucket: '',
        prefix: '',
        is_cname: false,
        use_ssl: true,
        domain: '',
        signature_version: 'v4',
        timeout: 60,
        connect_timeout: 10,
        max_retries: 3,
        access_key_id: '',
        access_key_secret: '',
        encryption_password: '',
        encryption_password_confirm: ''
      },
      rules: {
        region: [{ required: true, message: '请选择或输入地域 Region', trigger: 'change' }],
        endpoint: [{ required: true, message: '请填写访问端点 Endpoint', trigger: 'blur' }],
        bucket: [{ required: true, validator: validateBucket, trigger: 'blur' }],
        internal_endpoint: [{ validator: validateInternalEndpoint, trigger: 'blur' }],
        domain: [{ validator: validateDomain, trigger: 'blur' }],
        access_key_id: [{ required: true, message: '首次配置请填写 AccessKey ID', trigger: 'blur' }],
        access_key_secret: [{ required: true, message: '首次配置请填写 AccessKey Secret', trigger: 'blur' }],
        encryption_password: [{ validator: validateFirstEncPassword, trigger: 'blur' }],
        encryption_password_confirm: [{ validator: validateFirstEncPasswordConfirm, trigger: 'blur' }]
      },
      rotate: {
        visible: false,
        saving: false,
        verifyMode: false,
        access_key_id: '',
        access_key_secret: '',
        encryption_password: '',
        encryption_password_confirm: ''
      },
      rotateRules: {
        access_key_id: [
          { required: true, message: '请输入新的 AccessKey ID', trigger: 'blur' },
          { min: 8, message: 'AccessKey ID 长度不能少于 8 位', trigger: 'blur' }
        ],
        access_key_secret: [
          { required: true, message: '请输入新的 AccessKey Secret', trigger: 'blur' },
          { min: 8, message: 'AccessKey Secret 长度不能少于 8 位', trigger: 'blur' }
        ],
        encryption_password: [{ required: true, validator: validateEncPassword, trigger: 'blur' }],
        encryption_password_confirm: [
          { required: true, validator: validateRotateEncPasswordConfirm, trigger: 'blur' }
        ]
      }
    }
  },
  computed: {
    canViewServices() {
      return this.$can(['system.third_party_service.view', 'system.third_party_service.manage'])
    },
    canManage() {
      return this.$can('system.third_party_service.manage')
    },
    aiConfigured() {
      return Array.isArray(this.aiStatus.providers) && this.aiStatus.providers.length > 0
    },
    aiEmpty() {
      return Array.isArray(this.aiStatus.providers) && !this.aiConfigured && !this.creatingAiProvider
    },
    aiEnabled() {
      return this.aiConfigured && this.aiStatus.providers.some(provider => !!provider.enabled)
    },
    activePanel() {
      return this.catalog.find(item => item.code === this.activeService)?.panel
    },
    baseItems() {
      return this.catalog.filter(item => item.category === 'base')
    },
    baseComponent() {
      return {
        attendance_calendar: AttendanceCalendarSettings,
        brand: BrandSettings,
        finance: PaymentBaseSettings,
        finance_rules: FinanceRuleSettings,
        crm_rules: CrmRuleSettings,
        sales_rules: SalesRuleSettings,
        aftersales_rules: AftersalesRuleSettings,
        inventory: InventoryDictSettings,
        sso: SsoMappingSettings
      }[this.activePanel]
    },
    enabledServiceCount() {
      return this.services.filter(item => item.enabled).length
    },
    services() {
      if (!this.canViewServices) return []
      const ding = this.dingtalkStatus
      const model = [this.aiStatus.active_vendor_name, this.aiStatus.active_model].filter(Boolean).join(' · ')
      const status = {
        ai: { enabled: this.aiEnabled, configured: this.aiConfigured, subText: this.aiConfigured ? model : '' },
        oss: { enabled: this.meta.configured && this.meta.enabled, configured: this.meta.configured,
          subText: this.meta.configured ? this.meta.region : '', error: this.ossLoadError },
        dingtalk: { ...ding, subText: ding.binding_summary ? `已绑定 ${ding.binding_summary.bound_count} 人` : '' }
      }
      return this.catalog.filter(item => item.category !== 'base').map(item => {
        const { configured, enabled, subText, error } = status[item.panel] || {}
        const state = error ? 'idle' : enabled ? 'active' : configured ? 'paused' : 'idle'
        return {
          ...item, enabled: enabled && !error, subText, detail: panelDetails[item.panel],
          statusText: error ? '加载失败' : enabled ? '已启用' : configured ? '未启用' : '未配置',
          dotClass: `dot-${state}`,
          badgeClass: `badge-${state}`
        }
      })
    },
    filteredServices() {
      return this.services.filter(this.matchesSearch)
    },
    baseGroups() {
      const groups = new Map()
      this.baseItems.forEach(item => {
        const key = item.group_key || 'base'
        const entry = { ...item, title: item.name.replace(/配置$/, ''), detail: panelDetails[item.panel] }
        if (!this.matchesSearch(entry)) return
        if (!groups.has(key)) groups.set(key, { key, label: item.group_label || '内部配置', items: [] })
        groups.get(key).items.push(entry)
      })
      return Array.from(groups.values())
    },
    serviceHeaderBadge() {
      if (!this.meta.configured) return '尚未配置'
      if (!this.form.enabled) return '已保存 · 未启用'
      if (this.meta.last_check_status === 'ok') return '已启用 · 连接正常'
      if (this.meta.last_check_status === 'failed') return '已启用 · 连接异常'
      return '已启用'
    },
    serviceTagType() {
      if (!this.meta.configured) return 'info'
      if (!this.form.enabled) return 'warning'
      if (this.meta.last_check_status === 'failed') return 'danger'
      return 'success'
    },
    effectiveSourceLabel() {
      if (this.meta.effective_source === 'database') return '本页数据库配置'
      if (this.meta.effective_source === 'env_fallback') return '服务器环境变量 (.env)'
      return '尚未配置'
    }
  },
  created() {
    this._savedOssForm = { ...this.form }
    this.loadCatalog()
    if (this.canViewServices) this.loadOss()
  },
  beforeRouteUpdate(to, from, next) {
    if (to.query.service === from.query.service) return next()
    this.leavePanel(next)
  },
  beforeRouteLeave(to, from, next) {
    this.leavePanel(next)
  },
  mounted() {
    window.addEventListener('beforeunload', this.confirmClose)
  },
  beforeDestroy() {
    window.removeEventListener('beforeunload', this.confirmClose)
  },
  watch: {
    aiStatus() {
      if (this.aiConfigured) this.creatingAiProvider = false
    },
    '$route.query.service'(code) {
      if (this.$route.path === '/system/third-party-services') this.applyService(code)
    },
    activePanel(next) {
      if (next !== 'dingtalk') this.$refs.dingtalk?.hideSecrets()
      if (next !== 'oss') this.hideRevealedSecrets()
    }
  },
  methods: {
    currentGuard() {
      if (this.activePanel === 'attendance_calendar') return this.$refs.basePanel
      if (this.activePanel === 'dingtalk') return this.$refs.dingtalk
    },
    confirmClose(event) {
      if (!this.currentGuard()?.hasDraft()) return
      event.preventDefault()
      event.returnValue = ''
    },
    async leavePanel(next) {
      const panel = this.currentGuard()
      if (panel && !await panel.confirmLeave()) return next(false)
      next()
    },
    matchesSearch(item) {
      const words = this.search.trim().toLowerCase()
      if (!words) return true
      const haystack = [item.name, item.label, item.code, item.group_label, item.detail, item.subText,
        item.category === 'base' ? '系统配置 内部规则与字典' : '', searchTerms[item.panel]].join(' ').toLowerCase()
      return words.split(/\s+/).every(word => haystack.includes(word))
    },
    applyService(code) {
      this.activeService = (this.catalog.find(item => item.code === code) || this.catalog[0])?.code || ''
    },
    selectService(code) {
      if (code === this.activeService) return
      this.$router.replace({ path: this.$route.path, query: { ...this.$route.query, service: code } }).catch(error => {
        if (!VueRouter.isNavigationFailure(error)) throw error
      })
    },
    async loadCatalog() {
      if (this.catalogLoading) return
      this.catalogLoading = true
      try {
        const { data } = await getServiceCatalog()
        this.catalog = data.data
        this.catalogError = ''
        this.applyService(this.$route.query.service)
      } catch (error) {
        this.catalogError = this.extractError(error, '读取服务目录失败，请刷新重试')
      } finally {
        this.catalogLoading = false
      }
    },
    extractError(error, fallback) {
      const resp = error && error.response && error.response.data
      if (resp && resp.errors) {
        const firstKey = Object.keys(resp.errors)[0]
        if (firstKey && resp.errors[firstKey] && resp.errors[firstKey][0]) {
          return resp.errors[firstKey][0]
        }
      }
      return (resp && resp.message) || error.userMessage || fallback
    },
    applyPayload(data) {
      if (!data) return
      const cfg = data.config || {}
      const creds = data.credentials || {}
      this.regions = Array.isArray(data.regions) ? data.regions : this.regions
      this.ossLoadError = false
      this.meta = {
        configured: !!data.configured,
        enabled: !!data.enabled,
        region: cfg.region || '',
        effective_source: data.effective_source || 'unconfigured',
        env_fallback_configured: !!data.env_fallback_configured,
        has_credentials: !!creds.has_credentials,
        has_secret_password: !!creds.has_secret_password,
        access_key_id_masked: creds.access_key_id_masked || '',
        access_key_secret_masked: creds.access_key_secret_masked || '',
        encryption_algorithm: creds.encryption_algorithm || '',
        last_check_status: data.last_check_status || null,
        last_check_message: data.last_check_message || '',
        last_checked_at: data.last_checked_at || '',
        business_version: Number(data.business_version || 0),
        updated_by_name: data.updated_by_name || '',
        updated_at: data.updated_at || ''
      }
      this.form = {
        enabled: !!data.enabled,
        region: cfg.region || 'cn-qingdao',
        endpoint: cfg.endpoint || '',
        internal_endpoint: cfg.internal_endpoint || '',
        bucket: cfg.bucket || '',
        prefix: cfg.prefix || '',
        is_cname: !!cfg.is_cname,
        use_ssl: cfg.use_ssl !== false,
        domain: cfg.domain || '',
        signature_version: cfg.signature_version || 'v4',
        timeout: Number(cfg.timeout || 60),
        connect_timeout: Number(cfg.connect_timeout || 10),
        max_retries: Number(cfg.max_retries != null ? cfg.max_retries : 3),
        access_key_id: '',
        access_key_secret: '',
        encryption_password: '',
        encryption_password_confirm: ''
      }
      this.hideRevealedSecrets()
      this.useInternalEndpoint = !!this.form.internal_endpoint.trim()
      this._savedOssForm = { ...this.form }
      this.$nextTick(() => {
        if (this.$refs.ossForm) this.$refs.ossForm.clearValidate()
      })
    },
    hasOssDraft() {
      if (this.rotate.visible || this.decryptDialog.visible) return true
      const saved = this._savedOssForm
      return !!saved && (this.useInternalEndpoint !== !!saved.internal_endpoint.trim() ||
        Object.keys(saved).some(key => this.form[key] !== saved[key]))
    },
    async loadOss({ preserveDraft = false } = {}) {
      this.loading = true
      try {
        const { data } = await getAliyunOssConfig()
        if (!preserveDraft || !this.hasOssDraft()) this.applyPayload(data.data)
      } catch (e) {
        this.ossLoadError = true
        this.$message.error(this.extractError(e, '加载阿里云 OSS 配置失败'))
      } finally {
        this.loading = false
      }
    },
    async refreshAll() {
      if (this.refreshing) return
      if (this.catalogError) return this.loadCatalog()
      if (this.$refs.basePanel) return this.$refs.basePanel.reload()
      if (!this.canViewServices) return this.loadCatalog()
      if (this.$refs.dingtalk.busy) return this.$message.info('钉钉配置处理中，请稍后刷新')
      if (!await this.$refs.dingtalk.confirmLeave()) return
      this.refreshing = true
      try {
        await Promise.all([this.loadOss(), this.$refs.ai.load(), this.$refs.dingtalk.load()])
      } finally {
        this.refreshing = false
      }
    },
    onRegionChange(regionCode) {
      const matched = this.regions.find(item => item.region === regionCode)
      if (!matched) return
      this.form.endpoint = matched.endpoint
      if (this.useInternalEndpoint && (!this.form.internal_endpoint || this.regions.some(r => r.internal_endpoint === this.form.internal_endpoint))) {
        this.form.internal_endpoint = matched.internal_endpoint
      }
    },
    onInternalEndpointChange(enabled) {
      if (enabled && (!this.form.internal_endpoint || this.regions.some(r => r.internal_endpoint === this.form.internal_endpoint))) {
        const matched = this.regions.find(item => item.region === this.form.region)
        if (matched) this.form.internal_endpoint = matched.internal_endpoint
      }
      if (this.$refs.ossForm) this.$refs.ossForm.clearValidate('internal_endpoint')
    },
    revealAdvancedErrors(errors) {
      const advancedFields = ['prefix', 'internal_endpoint', 'signature_version', 'use_ssl', 'is_cname', 'domain', 'timeout', 'connect_timeout', 'max_retries']
      if (!Object.keys(errors || {}).some(field => advancedFields.includes(field))) return
      this.advancedPanels = ['advanced']
      this.$nextTick(() => {
        if (!this.$refs.advancedConfig) return
        const section = this.$refs.advancedConfig.$el
        const target = section.querySelector('.el-form-item.is-error') || section
        target.scrollIntoView({ behavior: 'smooth', block: 'center' })
      })
    },
    buildSubmitPayload(includeEncryptionPassword = true) {
      const payload = {
        enabled: !!this.form.enabled,
        region: this.form.region,
        endpoint: this.form.endpoint,
        internal_endpoint: this.useInternalEndpoint ? this.form.internal_endpoint : '',
        bucket: this.form.bucket,
        prefix: this.form.prefix,
        is_cname: !!this.form.is_cname,
        use_ssl: !!this.form.use_ssl,
        domain: this.form.domain,
        signature_version: this.form.signature_version,
        timeout: this.form.timeout,
        connect_timeout: this.form.connect_timeout,
        max_retries: this.form.max_retries
      }
      if (this.meta.business_version > 0) {
        payload.expected_version = this.meta.business_version
      }
      if (!this.meta.has_credentials) {
        payload.access_key_id = this.form.access_key_id
        payload.access_key_secret = this.form.access_key_secret
        if (includeEncryptionPassword) {
          payload.encryption_password = this.form.encryption_password
        }
      }
      return payload
    },
    handleSave() {
      this.$refs.ossForm.validate(async (valid, errors) => {
        if (!valid) {
          this.revealAdvancedErrors(errors)
          return
        }
        this.saving = true
        try {
          const { data } = await saveAliyunOssConfig(this.buildSubmitPayload(true))
          this.applyPayload(data.data)
          this.$message.success(data.message || '阿里云 OSS 配置已保存')
        } catch (e) {
          this.revealAdvancedErrors(e && e.response && e.response.data && e.response.data.errors)
          this.$message.error(this.extractError(e, '保存配置失败'))
          if (e && e.response && e.response.status === 409) this.loadOss()
        } finally {
          this.saving = false
        }
      })
    },
    async handleCheckConnection() {
      // 连通性检测仅校验连接参数与密钥，不强制要求先填写加密密码
      const fieldsToCheck = ['region', 'endpoint', 'bucket', 'internal_endpoint', 'domain']
      if (!this.meta.has_credentials) {
        fieldsToCheck.push('access_key_id', 'access_key_secret')
      }
      const errors = {}
      await Promise.all(fieldsToCheck.map(prop => new Promise(resolve => {
        this.$refs.ossForm.validateField(prop, errMsg => {
          if (errMsg) errors[prop] = errMsg
          resolve()
        })
      })))
      if (Object.keys(errors).length > 0) {
        this.revealAdvancedErrors(errors)
        return
      }

      this.checking = true
      this.liveCheck = null
      try {
        const { data } = await checkAliyunOssConnection(this.buildSubmitPayload(false))
        this.liveCheck = data.check || { ok: !!data.ok, message: data.message }
        if (data.data) {
          this.meta.last_check_status = data.data.last_check_status || null
          this.meta.last_check_message = data.data.last_check_message || ''
          this.meta.last_checked_at = data.data.last_checked_at || ''
        }
        if (this.liveCheck.ok) {
          this.$message.success(this.liveCheck.message)
        } else {
          this.$message.error(this.liveCheck.message)
        }
      } catch (e) {
        this.revealAdvancedErrors(e && e.response && e.response.data && e.response.data.errors)
        const msg = this.extractError(e, '连通性检测失败')
        this.liveCheck = { ok: false, message: msg }
        this.$message.error(msg)
      } finally {
        this.checking = false
      }
    },
    openRotateDialog() {
      this.rotate.visible = true
    },
    resetRotateForm() {
      this.rotate.access_key_id = ''
      this.rotate.access_key_secret = ''
      this.rotate.encryption_password = ''
      this.rotate.encryption_password_confirm = ''
      this.rotate.verifyMode = false
      if (this.$refs.rotateForm) this.$refs.rotateForm.clearValidate()
    },
    submitRotate(verifyBeforeSave) {
      this.$refs.rotateForm.validate(async valid => {
        if (!valid) return
        this.rotate.saving = true
        this.rotate.verifyMode = verifyBeforeSave
        try {
          const payload = {
            access_key_id: this.rotate.access_key_id,
            access_key_secret: this.rotate.access_key_secret,
            encryption_password: this.rotate.encryption_password,
            verify_before_save: verifyBeforeSave
          }
          if (this.meta.business_version > 0) {
            payload.expected_version = this.meta.business_version
          }
          const { data } = await rotateAliyunOssSecret(payload)
          if (data.data) this.applyPayload(data.data)
          if (data.check) this.liveCheck = data.check
          this.$message.success(data.message || '访问密钥已加密更新')
          this.rotate.visible = false
        } catch (e) {
          this.$message.error(this.extractError(e, '更换密钥失败'))
          if (e && e.response && e.response.status === 409) {
            this.rotate.visible = false
            this.loadOss()
          }
        } finally {
          this.rotate.saving = false
        }
      })
    },
    openOssDecrypt(targetKey, targetLabel, maskedPreview) {
      if (!this.meta.has_secret_password) return
      this.decryptDialog = {
        visible: true,
        targetKey,
        targetLabel,
        maskedPreview: maskedPreview || ''
      }
    },
    decryptOssRequest(password) {
      return decryptAliyunOssSecret({ password })
    },
    onOssDecrypted(secrets) {
      this.revealedSecrets = {
        access_key_id: (secrets && secrets.access_key_id) || '',
        access_key_secret: (secrets && secrets.access_key_secret) || ''
      }
    },
    hideRevealedSecrets() {
      this.revealedSecrets = {
        access_key_id: '',
        access_key_secret: ''
      }
    },
    async copyRevealedField(key, label) {
      const val = this.revealedSecrets[key] || ''
      if (!val) return
      const ok = await copyPlainText(val)
      if (ok) {
        this.$message.success(`${label} 已复制到剪贴板`)
      } else {
        this.$message.warning('自动复制受限，请直接选中文本复制')
      }
    },
    async copyFormInput(val, label) {
      if (!val) return
      const ok = await copyPlainText(val)
      if (ok) {
        this.$message.success(`${label} 已复制到剪贴板`)
      }
    }
  }
}
</script>

<style scoped>
.third-party-page {
  position: relative;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  padding: 16px 20px 28px;
  background: #f8fafc;
  min-height: calc(100vh - 90px);
  box-sizing: border-box;
  color: #1e293b;
}

/* 顶部标准白底页头 */
.page-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  background: #ffffff;
  padding: 14px 20px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  margin-bottom: 16px;
}

.head-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex: 1 1 360px;
  min-width: 0;
}

.head-icon {
  width: 38px;
  height: 38px;
  background: #eaf7ef;
  color: #008b4b;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  flex-shrink: 0;
}

.head-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 3px;
  flex: 1;
  min-width: 0;
}

.title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.page-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #1e293b;
  line-height: 1.3;
}

.head-title-wrap p {
  margin: 0;
  font-size: 12px;
  color: #64748b;
  text-wrap: balance;
}

.head-tag {
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 500;
  color: #475569;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  background: #f1f5f9;
  white-space: nowrap;
}

.enabled-count {
  color: #00763f;
  background: #eaf7ef;
  border-color: #bbf7d0;
}

.service-layout {
  display: grid;
  grid-template-columns: 260px minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}

.service-nav-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, .035);
  min-width: 0;
}

.nav-search ::v-deep .el-input__inner {
  font-size: 12px;
  background-color: #f8fafc;
  border-radius: 8px;
  border-color: #e2e8f0;
}

.nav-search ::v-deep .el-input__inner:focus {
  background-color: #fff;
}

.nav-section {
  margin-top: 12px;
}

.nav-section + .nav-section {
  border-top: 1px solid #edf1f5;
  padding-top: 12px;
}

.nav-section h2 {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 0 8px 6px;
  font-size: 13px;
  color: #1e293b;
}

.nav-section small,
.nav-item-detail {
  color: #64748b;
  font-size: 11px;
  font-weight: 400;
  white-space: nowrap;
}

.base-nav,
.nav-services {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 8px;
}

.nav-services {
  gap: 3px;
}

.nav-group {
  min-width: 0;
}

.nav-group h3 {
  margin: 0 10px 3px;
  font-size: 12px;
  color: #64748b;
  font-weight: 500;
}

.nav-group i {
  color: #64748b;
  font-size: 15px;
}

.nav-group .nav-service-item.active i {
  color: #008b4b;
}

.nav-empty {
  font-size: 12px;
  text-align: center;
  color: #64748b;
  margin: 24px 0;
}

.nav-service-item {
  display: flex;
  width: 100%;
  box-sizing: border-box;
  min-width: 0;
  text-align: left;
  background: transparent;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 7px;
  cursor: pointer;
  border: 1px solid transparent;
  transition: background-color .15s, border-color .15s, transform .18s cubic-bezier(.22, 1, .36, 1);
}

.nav-service-item:hover {
  background: #f8fafc;
  transform: translateY(-1px);
}

.nav-service-item:focus-visible {
  outline: 2px solid #008b4b;
}

.nav-service-item:active {
  transform: scale(.98);
}

.nav-service-item.active {
  background: #f0fdf4;
  border-color: #bbf7d0;
}

.nav-item-main {
  display: flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
  flex: 1;
}

.nav-item-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.nav-item-sub {
  font-size: 11px;
  color: #64748b;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  overflow-wrap: anywhere;
  margin-top: 1px;
}

.status-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.status-dot.dot-active {
  background: #008b4b;
}

.status-dot.dot-paused {
  background: #f59e0b;
}

.status-dot.dot-idle {
  background: #cbd5e1;
}

.nav-item-name {
  font-size: 13px;
  font-weight: 500;
  color: #1e293b;
  overflow-wrap: anywhere;
}

.nav-service-item.active .nav-item-name {
  color: #00763f;
  font-weight: 600;
}

.nav-item-badge {
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 999px;
  flex-shrink: 0;
}

.nav-item-badge.badge-active {
  background: #dcfce7;
  color: #00763f;
  font-weight: 600;
}

.nav-item-badge.badge-paused {
  background: #fef3c7;
  color: #b45309;
}

.nav-item-badge.badge-idle {
  background: #f1f5f9;
  color: #64748b;
}

.service-workspace,
.service-workspace > * {
  min-width: 0;
}

.service-workspace > .ai-workspace {
  border-radius: 10px;
  padding: 18px 20px;
}

@media (min-width: 1181px) and (max-height: 920px) {
  .service-nav-card {
    padding-block: 10px;
  }

  .nav-service-item {
    padding-block: 6px;
  }

  .nav-section {
    margin-top: 8px;
  }

  .nav-section + .nav-section {
    padding-top: 8px;
  }

  .base-nav {
    gap: 5px;
  }
}

@media (min-width: 1181px) and (max-height: 800px) {
  .nav-service-item {
    padding-block: 4px;
  }
  .nav-section h2 {
    margin-bottom: 3px;
  }
}

.workspace-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 18px 20px 12px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  box-sizing: border-box;
}

.workspace-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 14px;
  padding-bottom: 16px;
  margin-bottom: 18px;
  border-bottom: 1px solid #e2e8f0;
}

.workspace-head-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
  flex: 1 1 320px;
}

.workspace-title-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.workspace-title {
  margin: 0;
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
}

.workspace-meta-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 12px;
  color: #64748b;
}

.workspace-meta-row b {
  color: #334155;
  font-weight: 600;
}

.meta-sep {
  color: #cbd5e1;
}

.workspace-head-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  flex: 0 1 auto;
  max-width: 100%;
}

.enable-switch-wrap {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
}

.enable-label {
  font-size: 12px;
  font-weight: 600;
  color: #475569;
}

.btn-refresh {
  background: #ffffff !important;
  border: 1px solid #dcdfe6 !important;
  color: #475569 !important;
}

.btn-refresh:hover {
  color: #00703c !important;
  border-color: #bbf7d0 !important;
  background: #f0fdf4 !important;
}

.btn-check {
  background: #f0fdf4 !important;
  border: 1px solid #bbf7d0 !important;
  color: #00763f !important;
  font-weight: 500;
}

.btn-check:hover:not(.is-disabled) {
  background: #dcfce7 !important;
  border-color: #86efac !important;
  color: #006334 !important;
}

.btn-theme-save {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}

.btn-theme-save:hover:not(.is-disabled) {
  background: #00763f !important;
  border-color: #00763f !important;
}

.check-alert {
  margin-bottom: 16px;
}

.last-check-warn {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 12px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  border-radius: 6px;
  color: #b91c1c;
  font-size: 12px;
  margin-bottom: 16px;
  line-height: 1.5;
}

/* 表单分块 */
.form-section {
  padding-bottom: 10px;
  margin-bottom: 18px;
  border-bottom: 1px solid #f1f5f9;
}

.section-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}

.section-title-group {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
}

.section-bar {
  width: 3px;
  height: 14px;
  border-radius: 2px;
  background: #008b4b;
  flex-shrink: 0;
}

.section-title-group h3 {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #1e293b;
}

.section-sub {
  font-size: 12px;
  color: #94a3b8;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 4px 20px;
}

.form-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px 20px;
}

.timeout-grid {
  padding-top: 8px;
  border-top: 1px dashed #eef2f6;
}

.field-hint {
  margin-top: 4px;
  font-size: 12px;
  color: #94a3b8;
  line-height: 1.45;
}

.secret-section-hint {
  margin-top: -6px;
  margin-bottom: 8px;
}

.secret-value-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  min-height: 40px;
  padding: 6px 10px 6px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  box-sizing: border-box;
}

.secret-value-bar.is-revealed {
  background: #f0fdf4;
  border-color: #86efac;
}

.secret-value-main {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
  flex: 1 1 160px;
}

.secret-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 13px;
  color: #0f172a;
  word-break: break-all;
  user-select: all;
}

.secret-empty-text {
  font-size: 13px;
  color: #94a3b8;
}

.secret-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 600;
  padding: 1px 7px;
  border-radius: 999px;
  flex-shrink: 0;
}

.chip-encrypted {
  background: #dcfce7;
  color: #00763f;
}

.chip-revealed {
  background: #008b4b;
  color: #ffffff;
}

.chip-legacy {
  background: #fef3c7;
  color: #b45309;
}

.secret-value-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.btn-secret-action {
  background: #f0fdf4 !important;
  border: 1px solid #bbf7d0 !important;
  color: #00763f !important;
  font-weight: 500;
}

.btn-secret-action:hover:not(.is-disabled) {
  background: #dcfce7 !important;
  border-color: #86efac !important;
}

.btn-secret-ghost {
  background: #ffffff !important;
  border: 1px solid #d1d5db !important;
  color: #475569 !important;
}

.plain-input-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-inline-copy {
  background: #f0fdf4 !important;
  border: 1px solid #bbf7d0 !important;
  color: #00763f !important;
  flex-shrink: 0;
}

.btn-rotate-inline {
  background: #f0fdf4 !important;
  border: 1px solid #bbf7d0 !important;
  color: #00763f !important;
}

.btn-rotate-inline:hover {
  background: #dcfce7 !important;
  border-color: #86efac !important;
}

.switch-row {
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 32px;
  flex-wrap: wrap;
}

.switch-desc {
  font-size: 12px;
  color: #475569;
}

.dialog-warn-banner {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 12px;
  background: #f0f9f4;
  border: 1px solid #cce8d8;
  border-radius: 6px;
  color: #1f4d36;
  font-size: 12px;
  line-height: 1.5;
  margin-bottom: 14px;
}

.dialog-warn-banner i {
  font-size: 15px;
  color: #008b4b;
  margin-top: 2px;
  flex-shrink: 0;
}

/* 品牌森林绿覆盖，清除 Element UI 原生蓝 */
.advanced-config {
  border: 0;
}

.advanced-config ::v-deep .el-collapse-item__header {
  min-height: 44px;
  height: auto;
  line-height: 1.4;
  border-bottom: 0;
}

.advanced-config ::v-deep .el-collapse-item__wrap {
  border-bottom: 0;
}

.advanced-config ::v-deep .el-collapse-item__content {
  padding-bottom: 0;
}

.third-party-page ::v-deep .el-input__inner:focus,
.third-party-page ::v-deep .el-textarea__inner:focus,
.third-party-page ::v-deep .el-select .el-input.is-focus .el-input__inner {
  border-color: #008b4b;
}

.third-party-page ::v-deep .readonly-secret-input .el-input__inner {
  background-color: #f1f5f9;
  color: #334155;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.third-party-page ::v-deep .is-readonly-view .el-input.is-disabled .el-input__inner {
  background-color: #f8fafc;
  border-color: #e2e8f0;
  color: #334155;
  cursor: default;
}

.third-party-page ::v-deep .theme-radio-group .el-radio__input.is-checked .el-radio__inner {
  border-color: #008b4b;
  background: #008b4b;
}

.third-party-page ::v-deep .theme-radio-group .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
  font-weight: 600;
}

.third-party-page ::v-deep .el-form-item__label {
  font-weight: 600;
  color: #334155;
  padding-bottom: 4px;
  line-height: 1.4;
}

@media (max-width: 1180px) {
  .service-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .nav-services {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 6px;
  }

  .nav-service-item {
    padding: 5px 6px;
    gap: 4px;
  }

  .nav-item-detail {
    display: none;
  }

  .nav-group h3 {
    margin-left: 6px;
  }

  .wide-group {
    display: grid;
    grid-column: span 2;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 4px 8px;
  }

  .wide-group h3 {
    grid-column: 1 / -1;
  }

  .base-nav {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (min-width: 760px) and (max-width: 900px) {
  .base-nav,
  .nav-item-main {
    gap: 4px;
  }
  .nav-service-item {
    padding-inline: 4px;
  }
}

@media (max-width: 759px) {
  .nav-services {
    grid-template-columns: repeat(auto-fit, minmax(min(174px, 100%), 1fr));
  }

  .base-nav {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 520px) {
  .base-nav,
  .wide-group {
    grid-template-columns: minmax(0, 1fr);
    grid-column: auto;
  }
}

@media (prefers-reduced-motion: reduce) {
  .nav-service-item {
    transition: none;
    transform: none !important;
  }
}

@media (max-width: 780px) {
  .page-head {
    gap: 8px;
    padding: 12px;
  }
  .head-left {
    gap: 8px;
  }
  .third-party-page {
    padding: 12px 10px 20px;
  }
  .workspace-card,
  .service-workspace > .ai-workspace {
    padding: 14px 14px 10px;
  }
  .form-grid-2,
  .form-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>
