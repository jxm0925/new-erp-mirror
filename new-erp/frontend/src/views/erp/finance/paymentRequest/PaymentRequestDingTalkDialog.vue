<template>
  <el-dialog class="pr-overlay" custom-class="pr-dialog pr-ding erp-dialog-fixed erp-dialog-h-lg" width="960px" append-to-body
    :visible="true" :lock-scroll="false" :close-on-click-modal="false" :before-close="close">
    <div slot="title" class="pr-tools-line">
      <span class="el-dialog__title">同步钉钉报销与付款申请</span>
      <span v-if="config" class="pr-pill" :class="config.ready ? 'green' : 'amber'">
        {{ config.ready ? '已复用 ERP 钉钉企业应用与员工绑定' : '同步未就绪' }}
      </span>
    </div>
    <div class="ding-tabs">
      <button type="button" :class="{ active: tab === 'preview' }" :disabled="!!busy || baseSaving" @click="showPreview">预览与同步</button>
      <button type="button" :class="{ active: editing }" :disabled="!!busy || baseSaving" @click="tab = 'sync'">同步配置</button>
      <button v-if="meta.permissions.dingtalk_sync" type="button" :class="{ active: tab === 'base' }"
        :disabled="!!busy || baseSaving" @click="openBase">付款基础配置</button>
    </div>
    <payment-base-settings v-if="baseOpened && meta.permissions.dingtalk_sync" v-show="tab === 'base'" ref="base" embedded
      @saving="baseSaving = $event" @saved="baseSaved" />
    <div v-if="busy === 'read'" v-show="tab !== 'base'" class="pr-tools-empty">正在读取同步配置…</div>
    <div v-else-if="!config || stale" v-show="tab !== 'base'" class="ding-status warning pr-tools-line">
      <span>{{ stale || '未能读取钉钉同步配置' }}</span>
      <el-button type="text" icon="el-icon-refresh" @click="read">重新读取配置</el-button>
    </div>
    <template v-if="config">
      <ding-talk-stream-status v-show="tab !== 'base'" class="ding-stream" :status="config.stream_status" />
      <div v-show="tab !== 'base' && !stale" class="ding-status pr-tools-line" :class="{ warning: !config.ready }">
        <div v-if="config.ready">
          <strong>已绑定 {{ config.payment_sync.process_codes.length }} 个钉钉审批模板</strong>
          <span v-if="preview && preview.last_synced_at"> · 最近同步 {{ preview.last_synced_at }}</span>
        </div>
        <span v-else>{{ config.message }}</span>
        <el-button v-if="!config.dingtalk_enabled" size="mini" :disabled="!canConfigure || !!busy"
          :title="canConfigure ? '' : '请联系有系统配置编辑权限的管理员启用'" @click="openServices">前往系统配置 → 第三方服务</el-button>
        <el-button v-else-if="!config.ready && !editing" type="text" @click="tab = 'sync'">同步配置</el-button>
      </div>

      <payment-ding-talk-settings v-show="editing" ref="settings" :key="config.payment_version"
        :active="editing" :connection-version="config.connection_version"
        :settings="config.payment_sync" :dingtalk-enabled="config.dingtalk_enabled" :meta="meta" :busy="!!busy || !!stale" />
      <div v-show="tab === 'preview'">
        <div class="pr-tools-line">
          <span>拉取最近</span>
          <el-input-number v-model="days" size="small" :min="1" :max="120" :precision="0" controls-position="right"
            :disabled="!!busy" @change="reset" />
          <span>天</span>
          <el-button type="success" icon="el-icon-refresh" :loading="busy === 'preview'"
            :disabled="!canPull" @click="pull(1, true)">拉取预览</el-button>
          <span v-if="preview" class="pr-hint">{{ preview.message }}</span>
        </div>
        <div v-if="preview && preview.pending" class="pr-tools-line ding-selection">
          <el-checkbox :value="allOnPage" :indeterminate="someOnPage" :disabled="!pending.length || !!busy"
            @change="togglePage">本页待同步</el-checkbox>
          <el-button v-if="preview.total > preview.per_page" type="text" :disabled="!!busy"
            @click="selectAll">全选待同步项</el-button>
          <span class="pr-hint">已选 {{ selected.length }} 笔</span>
          <el-button v-if="selected.length" type="text" :disabled="!!busy" @click="selected = []">清空</el-button>
          <span v-if="busy === 'all'" class="pr-hint">正在核对第 {{ scanningBatch }} 批…</span>
        </div>
        <table class="pr-table pr-tools-list ding-preview">
          <colgroup><col class="ding-id-column" width="24%"><col width="11%"><col><col width="18%"><col width="12%"><col width="12%"></colgroup>
          <thead>
            <tr>
              <th>审批单号 / 模板 / 时间</th><th>申请人</th><th>事由 / 类别 / 收款方</th>
              <th>付款主体 / 方式</th><th class="amount">金额</th><th>目标状态 / 同步</th>
            </tr>
          </thead>
          <tbody v-if="preview">
            <tr v-for="item in preview.items" :key="item.dingtalk_instance_id">
              <td data-label="审批单号 / 模板 / 时间">
                <div class="ding-no">
                  <el-checkbox v-if="item.sync_status === 'pending'" v-model="selected" :disabled="!!busy"
                    :label="item.dingtalk_instance_id" :aria-label="'选择 ' + item.dingtalk_instance_id"><span /></el-checkbox>
                  <div>
                    <strong>{{ item.dingtalk_business_id || item.dingtalk_instance_id }}</strong>
                    <small>{{ item.dingtalk_template_name || item.dingtalk_process_code }}</small>
                    <small>{{ item.display_time || item.paid_at || '—' }}</small>
                  </div>
                </div>
              </td>
              <td data-label="申请人"><div>{{ item.applicant_name || '—' }}<small v-if="item.department_name">{{ item.department_name }}</small></div></td>
              <td data-label="事由 / 类别 / 收款方">
                <div>
                  <strong>{{ item.title || '—' }}</strong>
                  <small>{{ item.expense_category || '—' }}<template v-if="item.invoice_type"> · {{ item.invoice_type }}</template></small>
                  <small v-if="item.payee_name" class="ding-payee">收款方：{{ item.payee_name }}</small>
                </div>
              </td>
              <td data-label="付款主体 / 方式">
                <div>{{ item.payment_entity || '—' }}<small v-if="item.payment_method">{{ item.payment_method }}</small></div>
              </td>
              <td data-label="金额" class="amount"><strong>{{ item.amount ? money(item.amount, item.currency) : '—' }}</strong></td>
              <td data-label="目标状态 / 同步">
                <div class="ding-result">
                  <span class="pr-pill" :class="tones[item.target_status]">
                    {{ item.target_status === 'pending_approval' ? '审批中' : statusLabel(item.target_status) }}
                  </span>
                  <span v-if="item.sync_status === 'pending'" class="pr-pill green">待同步</span>
                  <span v-else-if="item.sync_status === 'skipped'" class="pr-pill amber">跳过</span>
                  <span v-else class="pr-pill gray">已同步</span>
                  <span v-if="item.approval_steps_count" class="pr-pill">{{ item.approval_steps_count }} 步审批</span>
                  <small v-if="item.reason">{{ item.reason }}</small>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="!preview || !preview.items.length" class="pr-tools-empty">
          {{ preview ? '当前时间范围内暂无审批单' : busy === 'preview' ? '正在拉取…' : '暂无预览结果' }}
        </div>
        <el-pagination v-if="preview && preview.total" class="pr-tools-pager" background
          layout="total, prev, pager, next, jumper" :pager-count="5" :total="preview.total" :current-page="preview.page"
          :page-size="preview.per_page" :disabled="!!busy" @current-change="pull" />
      </div>
    </template>

    <div slot="footer" class="pr-tools-foot">
      <span class="pr-hint">{{ tab === 'base' ? '修改仅用于后续申请和同步，保留历史单据原文' : '钉钉 Stream 实时推送（提交即同步审批中，通过后自动转已付款）· 断线重连与每日凌晨自动补漏' }}</span>
      <div class="pr-tools-line">
        <el-button :disabled="writing" @click="close">关闭</el-button>
        <el-button v-if="editing" type="success" :disabled="!!busy || !config || !!stale" :loading="busy === 'save'"
          @click="save">保存付款同步配置</el-button>
        <el-button v-else-if="tab === 'preview'" type="success" :disabled="!canPull || !selected.length" :loading="busy === 'sync'"
          @click="sync">同步选中申请</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { getPaymentDingTalkConfig, updatePaymentDingTalkConfig, syncPaymentDingTalk } from '@/api/erp/paymentRequests'
import { money, tones, statusLabel } from './payment'
import DingTalkStreamStatus from './DingTalkStreamStatus.vue'
import PaymentDingTalkSettings from './PaymentDingTalkSettings.vue'
import PaymentBaseSettings from './PaymentBaseSettings.vue'
import './paymentTools.css'

const pendingIds = page => page.items.filter(row => row.sync_status === 'pending').map(row => row.dingtalk_instance_id)

export default {
  name: 'PaymentRequestDingTalkDialog',
  components: { PaymentDingTalkSettings, PaymentBaseSettings, DingTalkStreamStatus },
  props: { meta: { type: Object, required: true } },
  data() {
    return {
      busy: '', tab: 'preview', baseOpened: false, baseSaving: false, days: 7, config: null, stale: '', preview: null,
      selected: [], scanningBatch: 0, tones
    }
  },
  computed: {
    canConfigure() { return this.$can(['system.third_party_service.view', 'system.third_party_service.manage']) },
    editing() { return this.tab === 'sync' },
    writing() { return this.baseSaving || this.busy === 'save' || this.busy === 'sync' },
    canPull() {
      return this.meta.permissions.dingtalk_sync && this.config?.ready && !!this.days && !this.busy && !this.stale
    },
    pending() { return this.preview ? pendingIds(this.preview) : [] },
    allOnPage() { return !!this.pending.length && this.pending.every(id => this.selected.includes(id)) },
    someOnPage() { return !this.allOnPage && this.pending.some(id => this.selected.includes(id)) }
  },
  created() {
    this.read()
    this.timer = setInterval(this.refreshStatus, 15000)
  },
  beforeDestroy() { clearInterval(this.timer) },
  methods: {
    money, statusLabel,
    async refreshStatus() {
      if (document.hidden || this.busy || this.baseSaving || this.refreshing || this.stale || !this.config) return
      const current = this.config
      this.refreshing = true
      try {
        const { data } = await getPaymentDingTalkConfig()
        if (this._isDestroyed || this.busy || this.config !== current) return
        const latest = data.data
        current.stream_status = latest.stream_status
        if (latest.payment_version !== current.payment_version || latest.connection_version !== current.connection_version) {
          this.reset()
          // 另一入口可能已保存。草稿继续持有原付款版本，避免把旧内容覆盖到对方的新版本上。
          if (this.$refs.settings?.dirty && latest.payment_version !== current.payment_version) {
            this.stale = '付款同步配置已在其他页面修改，请重新读取最新设置。'
          } else {
            this.config = latest
          }
        }
      } catch (error) {
        if (this.config === current) current.stream_status = null
        if ([401, 403].includes(error.response?.status)) this.$emit('close')
      } finally {
        this.refreshing = false
      }
    },
    async close() {
      if (this.writing) return false
      if (this.$refs.base?.dirty || this.$refs.settings?.dirty) {
        try {
          await this.$confirm('关闭后将放弃未保存的配置。', '关闭配置', { type: 'warning' })
        } catch { return false }
      }
      this.$emit('close')
      return true
    },
    openBase() {
      this.baseOpened = true
      this.tab = 'base'
    },
    baseSaved() {
      // 新主体与匹配规则可能改变同步预览。清空勾选并重读默认值，仍保留未保存的钉钉草稿。
      this.reset()
      this.$emit('refresh')
      if (!this.$refs.settings?.dirty) this.read()
    },
    showPreview() {
      if (this.$refs.settings?.dirty || this.$refs.base?.dirty) {
        this.$message.warning('配置修改尚未保存，预览和同步仍使用已保存的配置')
      }
      this.tab = 'preview'
    },
    async openServices() {
      if (this.canConfigure && await this.close()) this.$router.push('/system/third-party-services?service=dingtalk')
    },
    reset() {
      this.preview = null
      this.selected = []
    },
    async read() {
      if (this.busy) return
      if (this.$refs.settings?.dirty) {
        try {
          await this.$confirm('重新读取会放弃未保存的付款同步配置。', '重新读取', { type: 'warning' })
        } catch { return }
      }
      this.busy = 'read'
      this.config = null
      this.reset()
      try {
        const { data } = await getPaymentDingTalkConfig()
        this.config = data.data
        this.stale = ''
      } catch (error) {
        this.stale = error.userMessage || '读取钉钉配置失败，请重新读取。'
        this.$message.error(this.stale)
      } finally {
        this.busy = ''
      }
    },
    async save() {
      if (this.busy || this.stale || !this.meta.permissions.dingtalk_sync) return
      const payment_sync = this.$refs.settings.payload()
      if (!payment_sync) return
      this.busy = 'save'
      try {
        const { data } = await updatePaymentDingTalkConfig({ payment_version: this.config.payment_version, payment_sync })
        this.config = data.data
        this.reset()
        this.$message.success(data.message)
        this.$emit('refresh')
      } catch (error) {
        if (error.response?.status === 409) this.stale = error.userMessage || '钉钉配置已变更，请重新读取。'
        else this.$message.error(error.userMessage || '保存配置失败')
      } finally {
        this.busy = ''
      }
    },
    async previewPage(page, perPage = 10) {
      const { data } = await syncPaymentDingTalk({ days: this.days, dry_run: true, page, per_page: perPage })
      if (!data.data.ready) {
        this.stale = data.data.message
        throw new Error(this.stale)
      }
      return data.data
    },
    async pull(page = 1, restart = false) {
      if (!this.canPull) return
      this.busy = 'preview'
      try {
        const result = await this.previewPage(page)
        if (restart || !this.preview || this.preview.pending !== result.pending || this.preview.total !== result.total) {
          this.selected = []
        } else {
          const excluded = result.items.filter(row => row.sync_status !== 'pending').map(row => row.dingtalk_instance_id)
          this.selected = this.selected.filter(id => !excluded.includes(id))
        }
        this.preview = result
      } catch (error) {
        this.reset()
        this.$message.error(error.userMessage || error.message || '拉取预览失败')
      } finally {
        this.busy = ''
      }
    },
    togglePage(checked) {
      this.selected = checked ? [...new Set([...this.selected, ...this.pending])] : this.selected.filter(id => !this.pending.includes(id))
    },
    async selectAll() {
      if (!this.canPull || !this.preview) return
      this.busy = 'all'
      // 仅跨页全选按接口上限批量核对，减少反复查询钉钉。当前展示页仍为 10 条，写入只提交待导入 ID。
      const initial = this.preview
      const batchSize = 100
      const ids = new Set()
      try {
        for (let page = 1; page <= Math.ceil(initial.total / batchSize); page++) {
          if (this._isDestroyed) return
          this.scanningBatch = page
          const result = await this.previewPage(page, batchSize)
          if (result.pending !== initial.pending || result.total !== initial.total) {
            ids.clear()
            break
          }
          pendingIds(result).forEach(id => ids.add(id))
        }
        if (ids.size !== initial.pending || [...this.pending, ...this.selected].some(id => !ids.has(id))) {
          this.reset()
          return this.$message.warning('待同步单据已变动，请重新拉取预览')
        }
        this.selected = [...ids]
      } catch (error) {
        this.$message.error(error.userMessage || error.message || '全选失败')
      } finally {
        this.busy = ''
      }
    },
    async sync() {
      if (!this.canPull || !this.selected.length) return
      this.busy = 'sync'
      // 提交只携带已确认的 ID。若请求超时，结果可能已经入库，必须重新预览，禁止自动重发写请求。
      try {
        const { data } = await syncPaymentDingTalk({
          days: this.days, dry_run: false, instance_ids: [...this.selected], page: 1, per_page: 10
        })
        if (!data.data.ready) {
          this.stale = data.data.message
          return
        }
        this.$message.success(data.data.message)
      } catch (error) {
        if (error.response?.status === 409) this.stale = error.userMessage
        this.$message.error(error.response ? error.userMessage : '同步结果未确认，请重新拉取预览后核对')
        return
      } finally {
        this.reset()
        this.busy = ''
        this.$emit('refresh')
      }
      await this.pull()
    }
  }
}
</script>

<style scoped>
.ding-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 8px clamp(10px, 3vw, 24px);
  border-bottom: 1px solid #e2e8f0;
  margin-bottom: 14px;
}
.ding-tabs button {
  border: 0;
  border-bottom: 2px solid transparent;
  background: transparent;
  font-size: 14px;
  font-weight: 600;
  color: #64748b;
  padding: 0 0 12px;
  cursor: pointer;
}
.ding-tabs button.active {
  color: #008b4b;
  border-color: #008b4b;
}
.ding-stream {
  margin-bottom: 10px;
}
.pr-tools-foot > .pr-hint {
  flex: 1 1 320px;
  min-width: 0;
}
.pr-tools-foot > .pr-tools-line {
  margin-left: auto;
  justify-content: flex-end;
}
.ding-status {
  justify-content: space-between;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #00763f;
  padding: 12px 14px;
  border-radius: 9px;
  font-size: 12.5px;
  margin-bottom: 14px;
}
.ding-status.warning {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}
.pr-tools-line > .el-input-number {
  width: 96px;
}
.ding-selection {
  margin-top: 12px;
}
.ding-preview td {
  vertical-align: top;
}
.ding-preview td > div, .ding-result > * {
  min-width: 0;
  box-sizing: border-box;
}
.ding-preview td small {
  font-size: 12px;
}
.ding-preview td .ding-payee {
  color: #475569;
}
.ding-result {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}
.ding-result small {
  width: 100%;
}
.ding-no {
  display: flex;
  align-items: flex-start;
  gap: 7px;
}
.ding-no > div {
  min-width: 0;
}
.ding-no .el-checkbox {
  margin: 0;
  flex-shrink: 0;
}
.ding-no ::v-deep .el-checkbox__label {
  display: none;
}
@media (min-width: 781px) and (max-width: 950px) {
  .ding-id-column {
    width: 27%;
  }
  .ding-preview th, .ding-preview td {
    padding-inline: 5px;
  }
}
</style>
