<template>
  <section class="tab-body">
    <ding-talk-stream-status :status="status">
      <router-link class="btn mini ghost" to="/finance/payment-requests">前往付款申请 →</router-link>
    </ding-talk-stream-status>
    <div v-if="failure" role="alert" class="inline spread notice failure">
      <span>{{ failure }}</span>
      <button type="button" class="link-btn danger" :disabled="busy || loading || saving" @click="reload">重新读取</button>
    </div>
    <section v-loading="loading" class="block">
      <div class="inline block-head">
        <h3>同步开关与报销 / 付款审批模板</h3>
        <span v-if="config" class="badge" :class="config.ready ? 'green' : 'slate'">
          {{ config.ready ? '已就绪' : '未就绪' }}
        </span>
      </div>
      <template v-if="config && meta">
        <payment-ding-talk-settings :key="config.payment_version" ref="settings" :settings="config.payment_sync"
          :active="active" :connection-version="templateConnection.version" :dingtalk-enabled="templateConnection.enabled" :meta="meta"
          :busy="busy || loading || saving || conflict" @templates-loaded="$emit('templates-loaded')" />
        <div class="inline spread block-foot">
          <span class="sub-text">与「付款申请」中的同步配置共用同一份设置</span>
          <button type="button" class="btn btn-primary" :disabled="busy || loading || saving || conflict" @click="save">
            {{ saving ? '保存中…' : '保存付款同步配置' }}
          </button>
        </div>
      </template>
    </section>
  </section>
</template>

<script>
import { getPaymentRequestMeta, getPaymentDingTalkConfig, updatePaymentDingTalkConfig } from '@/api/erp/paymentRequests'
import PaymentDingTalkSettings from '../finance/paymentRequest/PaymentDingTalkSettings.vue'
import DingTalkStreamStatus from '../finance/paymentRequest/DingTalkStreamStatus.vue'

export default {
  name: 'DingTalkPaymentSync',
  components: { PaymentDingTalkSettings, DingTalkStreamStatus },
  props: {
    active: Boolean,
    enabled: Boolean,
    busy: Boolean,
    version: Number,
    connectionVersion: { type: Number, required: true },
    status: Object
  },
  data() {
    return {
      config: null, meta: null, loading: false, saving: false, conflict: false, failure: ''
    }
  },
  computed: {
    templateConnection() {
      // 付款页签与连接页签分别刷新。使用较新连接的启用状态，不改变付款草稿持有的版本。
      return this.config.connection_version >= this.connectionVersion
        ? { version: this.config.connection_version, enabled: this.config.dingtalk_enabled }
        : { version: this.connectionVersion, enabled: this.enabled }
    }
  },
  watch: {
    active(value) {
      if (value && !this.hasDraft()) this.reload()
    },
    version(value) {
      if (this.active && this.config && value !== this.config.payment_version && !this.hasDraft()) this.reload()
    }
  },
  created() {
    this.reload()
  },
  methods: {
    hasDraft() { return !!this.$refs.settings?.dirty },
    authorized() {
      // 页面会被 keep-alive 缓存，重新取数或提交前再读本次会话权限。
      if (this.$can('finance.payment_request.view') && this.$can('finance.payment_request.dingtalk_sync')) return true
      this.$emit('denied')
      return false
    },
    async reload() {
      if (this.loading || this.saving) return
      if (this.hasDraft()) {
        try { await this.$confirm('重新读取会放弃未保存的付款同步配置。', '重新读取', { type: 'warning' }) }
        catch { return }
        this.config = null
      }
      if (!this.authorized()) return
      this.failure = ''
      this.loading = true
      // 同版本切回页签时复用已加载的模板；付款版本变化由组件 key 重建表单。
      try {
        const [meta, config] = await Promise.all([getPaymentRequestMeta({ per_page: 10 }), getPaymentDingTalkConfig()])
        if (this._isDestroyed) return
        if (!meta.data.data.permissions.dingtalk_sync) return this.$emit('denied')
        this.meta = meta.data.data
        this.apply(config.data.data)
      } catch (error) {
        this.config = null
        if (error.response?.status === 403) return this.$emit('denied')
        this.failure = error.userMessage || '付款同步配置加载失败，请重新读取'
      } finally {
        this.loading = false
      }
    },
    apply(config) {
      this.config = config
      this.conflict = false
      this.failure = ''
      this.$emit('updated', config)
    },
    async save() {
      if (!this.config || this.saving || this.busy || this.loading || this.conflict || !this.authorized()) return
      const payment_sync = this.$refs.settings.payload()
      if (!payment_sync) return
      this.saving = true
      this.$emit('saving', true)
      try {
        // 提交的版本只取自本表单加载时的快照，不能使用后续心跳带回的新版本。
        const { data } = await updatePaymentDingTalkConfig({ payment_version: this.config.payment_version, payment_sync })
        this.apply(data.data)
        this.$message.success(data.message || '付款同步配置已保存')
      } catch (error) {
        if (error.response?.status === 403) return this.$emit('denied')
        this.conflict = error.response?.status === 409
        this.failure = error.userMessage || '付款同步配置保存失败，请稍后重试'
        this.$message.error(this.failure)
      } finally {
        this.saving = false
        this.$emit('saving', false)
      }
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped src="./dingTalkPanels.css"></style>
