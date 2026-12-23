<template>
  <el-dialog class="pr-overlay" custom-class="pr-dialog pr-ding" width="820px" append-to-body
    :visible="true" :lock-scroll="false" :close-on-click-modal="false" :before-close="close">
    <div slot="title" class="pr-tools-line">
      <span class="el-dialog__title">同步钉钉已审批报销单</span>
      <span v-if="config" class="pr-pill" :class="config.ready ? 'green' : 'amber'">
        {{ config.ready ? '已复用 ERP 钉钉企业应用与员工绑定' : '同步未就绪' }}
      </span>
    </div>
    <div class="ding-tabs">
      <button type="button" :class="{ active: !editing }" :disabled="!!busy" @click="showPreview">预览与同步</button>
      <button type="button" :class="{ active: editing }" :disabled="!!busy" @click="editing = true">同步配置</button>
    </div>
    <div v-if="busy === 'read'" class="pr-tools-empty">正在读取同步配置…</div>
    <div v-else-if="!config || stale" class="ding-status warning pr-tools-line">
      <span>{{ stale || '未能读取钉钉同步配置' }}</span>
      <el-button type="text" icon="el-icon-refresh" @click="read">重新读取配置</el-button>
    </div>
    <template v-else>
      <div class="ding-status pr-tools-line" :class="{ warning: !config.ready }">
        <div v-if="config.ready">
          <strong>已绑定 {{ config.payment_sync.process_codes.length }} 个钉钉审批模板</strong>
          <span v-if="preview && preview.last_synced_at"> · 最近同步 {{ preview.last_synced_at }}</span>
        </div>
        <span v-else>{{ config.message }}</span>
        <el-button v-if="!config.dingtalk_enabled" size="mini" :disabled="!canConfigure || !!busy"
          :title="canConfigure ? '' : '请联系有第三方服务权限的管理员启用'" @click="openServices">前往第三方服务</el-button>
        <el-button v-else-if="!config.ready && !editing" type="text" @click="editing = true">同步配置</el-button>
      </div>

      <payment-ding-talk-settings v-show="editing" ref="settings" :key="config.business_version"
        :settings="config.payment_sync" :meta="meta" :busy="!!busy" />
      <div v-show="!editing">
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
            @change="togglePage">本页待导入</el-checkbox>
          <el-button v-if="preview.total > preview.per_page" type="text" :disabled="!!busy"
            @click="selectAll">全选待导入项</el-button>
          <span class="pr-hint">已选 {{ selected.length }} 笔</span>
          <el-button v-if="selected.length" type="text" :disabled="!!busy" @click="selected = []">清空</el-button>
          <span v-if="busy === 'all'" class="pr-hint">正在核对第 {{ scanningPage }} 页…</span>
        </div>
        <table class="pr-table pr-tools-list">
          <colgroup><col width="27%"><col width="13%"><col><col width="15%"><col width="18%"></colgroup>
          <thead>
            <tr><th>钉钉审批单号 / 模板</th><th>申请人</th><th>报销/付款事由</th><th class="amount">金额</th><th>同步状态</th></tr>
          </thead>
          <tbody v-if="preview">
            <tr v-for="item in preview.items" :key="item.dingtalk_instance_id">
              <td data-label="审批单号 / 模板">
                <div class="ding-no">
                  <el-checkbox v-if="item.sync_status === 'pending'" v-model="selected" :disabled="!!busy"
                    :label="item.dingtalk_instance_id" :aria-label="'选择 ' + item.dingtalk_instance_id"><span /></el-checkbox>
                  <div>
                    <strong>{{ item.dingtalk_business_id || item.dingtalk_instance_id }}</strong>
                    <small>{{ item.dingtalk_template_name || item.dingtalk_process_code }} · {{ item.paid_at || '—' }}</small>
                  </div>
                </div>
              </td>
              <td data-label="申请人"><div>{{ item.applicant_name || '—' }}<small>{{ item.department_name }}</small></div></td>
              <td data-label="报销/付款事由">
                <div><strong>{{ item.title }}</strong><small>{{ item.payment_entity }} · {{ item.invoice_type }}</small></div>
              </td>
              <td data-label="金额" class="amount"><strong>{{ item.amount ? money(item.amount) : '—' }}</strong></td>
              <td data-label="同步状态">
                <div>
                  <span v-if="item.sync_status === 'pending'" class="pr-pill green">新单 · 待导入</span>
                  <span v-else-if="item.sync_status === 'skipped'" class="pr-pill amber">跳过</span>
                  <span v-else class="pr-pill gray">已同步（自动跳过）</span>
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
      <span class="pr-hint">每 15 分钟增量拉取一次，按钉钉实例 ID 去重</span>
      <div class="pr-tools-line">
        <el-button :disabled="writing" @click="close">关闭</el-button>
        <el-button v-if="editing" type="success" :disabled="!!busy || !config || !!stale" :loading="busy === 'save'"
          @click="save">保存配置</el-button>
        <el-button v-else type="success" :disabled="!canPull || !selected.length" :loading="busy === 'sync'"
          @click="sync">同步选中新单到台账</el-button>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { getPaymentDingTalkConfig, updatePaymentDingTalkConfig, syncPaymentDingTalk } from '@/api/erp/paymentRequests'
import { money } from './payment'
import PaymentDingTalkSettings from './PaymentDingTalkSettings.vue'
import './paymentTools.css'

const pendingIds = page => page.items.filter(row => row.sync_status === 'pending').map(row => row.dingtalk_instance_id)

export default {
  name: 'PaymentRequestDingTalkDialog',
  components: { PaymentDingTalkSettings },
  props: { meta: { type: Object, required: true } },
  data() {
    return {
      busy: '', editing: false, days: 7, config: null, stale: '', preview: null,
      selected: [], scanningPage: 0
    }
  },
  computed: {
    canConfigure() { return this.$can('system.third_party_service.view') },
    writing() { return this.busy === 'save' || this.busy === 'sync' },
    canPull() {
      return this.meta.permissions.dingtalk_sync && this.config?.ready && !!this.days && !this.busy && !this.stale
    },
    pending() { return this.preview ? pendingIds(this.preview) : [] },
    allOnPage() { return !!this.pending.length && this.pending.every(id => this.selected.includes(id)) },
    someOnPage() { return !this.allOnPage && this.pending.some(id => this.selected.includes(id)) }
  },
  created() { this.read() },
  methods: {
    money,
    close() { if (!this.writing) this.$emit('close') },
    showPreview() {
      if (this.editing && this.$refs.settings?.dirty) {
        this.$message.warning('配置修改尚未保存，预览和同步仍使用已保存的配置')
      }
      this.editing = false
    },
    openServices() {
      if (!this.canConfigure) return
      this.close()
      this.$router.push('/system/third-party-services')
    },
    reset() {
      this.preview = null
      this.selected = []
    },
    async read() {
      this.busy = 'read'
      this.reset()
      try {
        const { data } = await getPaymentDingTalkConfig()
        this.config = data.data
        this.stale = ''
      } catch (error) {
        this.$message.error(error.userMessage || '读取钉钉配置失败')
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
        const { data } = await updatePaymentDingTalkConfig({ business_version: this.config.business_version, payment_sync })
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
    async previewPage(page) {
      const { data } = await syncPaymentDingTalk({ days: this.days, dry_run: true, page, per_page: 10 })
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
      // 跨页全选仅收集明确待导入的实例 ID。拉取过程中若有定时同步或新单改变结果，要求先刷新，避免漏选或误导入。
      const initial = this.preview
      const ids = new Set(this.pending)
      try {
        for (let page = 1; page <= Math.ceil(initial.total / initial.per_page); page++) {
          if (this._isDestroyed) return
          if (ids.size === initial.pending) break
          if (page === initial.page) continue
          this.scanningPage = page
          const result = await this.previewPage(page)
          if (result.pending !== initial.pending || result.total !== initial.total) {
            ids.clear()
            break
          }
          pendingIds(result).forEach(id => ids.add(id))
        }
        if (ids.size !== initial.pending) {
          this.reset()
          return this.$message.warning('待导入单据已变动，请重新拉取预览')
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
  gap: 24px;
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
.ding-no {
  display: flex;
  align-items: center;
  gap: 5px;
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
</style>
