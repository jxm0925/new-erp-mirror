<template>
  <el-dialog class="mcp-dialog" append-to-body top="0" width="780px" :visible="true" :title="title"
    :close-on-click-modal="false" :close-on-press-escape="!saving" :show-close="!saving" @close="close">
    <template v-if="picking">
      <div v-if="row.last_check_ok === false" class="warn-box">同步失败，当前为上次成功的目录</div>
      <div v-if="catalog.length" :key="page" class="check-grid mcp-reveal">
        <label v-for="tool in catalog.slice((page - 1) * 10, page * 10)" :key="tool.name" class="check-item">
          <input v-model="selected" :value="tool.name" type="checkbox" :disabled="saving">
          <div>
            <strong>{{ tool.name }}</strong>
            <span v-if="tool.description">{{ tool.description }}</span>
            <span class="badge" :class="tool.readOnlyHint === true ? 'green' : 'amber'">
              {{ tool.readOnlyHint === true ? '已声明只读' : '未声明只读，请核实' }}
            </span>
          </div>
        </label>
      </div>
      <div v-else class="sub-text">暂无工具，请先同步</div>
      <ai-mcp-pager :page="page" :total="catalog.length" :disabled="saving" @change="page = $event" />
      <div v-if="row.status !== 'enabled'" class="warn-box">连接器未启用，工具暂不可用</div>
    </template>
    <template v-else>
      <fieldset class="form-grid" :disabled="saving">
        <div class="form-item">
          <div class="inline code-label">
            <label for="connector-code">连接器编码</label>
            <button v-if="!row" type="button" class="link-btn" :disabled="saving" @click="preset">套用腾讯乐享 MCP 模板</button>
          </div>
          <input id="connector-code" v-model.trim="form.code" class="input" maxlength="64"
            :disabled="!!row" placeholder="如 lexiang_kb">
        </div>
        <div class="form-item">
          <label for="connector-name">连接器名称</label>
          <input id="connector-name" v-model.trim="form.name" class="input" maxlength="100" placeholder="请输入连接器名称">
        </div>
        <div class="form-item full">
          <label for="connector-url">MCP 地址（Streamable HTTP）</label>
          <input id="connector-url" v-model.trim="form.endpoint_url" type="url" class="input" maxlength="500"
            :placeholder="form.code === 'lexiang_kb' ? 'https://mcp.lexiang-app.com/mcp' : 'https://example.com/mcp'">
        </div>
        <ai-outbound-fields v-model="secret" :config="form" :mask="mask" />
        <div class="form-item">
          <label>连接器状态</label>
          <div class="segmented">
            <button v-for="(label, key) in statuses" :key="key" type="button" :class="{active: form.status === key}"
              :aria-pressed="form.status === key" @click="form.status = key">{{ label }}</button>
          </div>
        </div>
      </fieldset>
      <div v-if="scopeChanged || (row && secret)" class="warn-box mcp-reveal">
        保存后原工具将停用，需重新同步并勾选
      </div>
    </template>
    <div slot="footer" class="dialog-foot">
      <span v-if="picking" class="selection-count">已选 {{ selected.length }} 项</span>
      <span v-if="error" class="error-text" role="alert">{{ error }}</span>
      <button v-if="!picking" class="btn" :disabled="saving || stale" @click="save(true)">保存并同步</button>
      <button class="btn" :disabled="saving" @click="close">取消</button>
      <button class="btn btn-primary" :disabled="saving || stale || (picking && !catalog.length)" @click="save(false)">
        {{ saving ? '保存中…' : picking ? '确认勾选' : '保存' }}
      </button>
    </div>
  </el-dialog>
</template>

<script>
import { createAiConnector, updateAiConnector, enableAiConnectorTools } from '../../../api/erp/ai'
import AiMcpPager from './AiMcpPager.vue'
import AiOutboundFields from './AiOutboundFields.vue'
import { errorText, outboundError } from './aiMcpUtils'

function initialForm(row = {}) {
  return {
    code: row.code || '', name: row.name || '', endpoint_url: row.endpoint_url || '',
    auth_type: row.auth_type || 'bearer', auth_header_name: row.auth_header_name || '',
    timeout_sec: row.timeout_sec || 15, allow_private_network: !!row.allow_private_network,
    status: row.status || 'disabled'
  }
}

export default {
  name: 'AiConnectorDialog',
  components: { AiMcpPager, AiOutboundFields },
  props: {
    row: { type: Object, default: null },
    picking: Boolean
  },
  data() {
    return {
      form: initialForm(this.row || {}), secret: '', mask: this.row?.secret_mask || '',
      statuses: { disabled: '未启用', enabled: '已启用' },
      businessVersion: this.row?.business_version,
      catalog: this.row?.discovered_tools_json || [], selected: [...(this.row?.enabled_tools_json || [])],
      page: 1, saving: false, stale: false, error: ''
    }
  },
  computed: {
    title() {
      if (this.picking) return '勾选只读工具 · ' + this.row.name
      return (this.row ? '编辑' : '新增') + '外部 MCP 连接器'
    },
    scopeChanged() {
      if (!this.row) return false
      const original = initialForm(this.row)
      return ['endpoint_url', 'auth_type', 'auth_header_name', 'allow_private_network']
        .some(key => original[key] !== this.form[key])
    }
  },
  beforeDestroy() {
    this.secret = ''
  },
  methods: {
    close() {
      if (!this.saving) this.$emit('close')
    },
    preset() {
      // 预留地址只作输入提示，不能将未确认的域名和现场凭据一起发往外部服务。
      this.form = initialForm({ code: 'lexiang_kb', name: '腾讯乐享企业知识库' })
      this.secret = ''
      this.error = ''
      this.$emit('toast', '已套用腾讯乐享模板，请填写实际服务地址')
    },
    validate() {
      if (!/^[a-z][a-z0-9_-]{0,63}$/.test(this.form.code)) return '连接器编码须以小写字母开头，仅限小写字母、数字、下划线与短横线。'
      if (!this.form.name) return '请填写连接器名称。'
      try {
        const url = new URL(this.form.endpoint_url)
        if (url.protocol !== 'https:' && !(this.form.allow_private_network && url.protocol === 'http:')) return '默认仅允许 HTTPS 地址。'
        if (url.username || url.password || /[?#]/.test(this.form.endpoint_url)) return '端点不得包含凭证、查询参数或锚点。'
      } catch {
        return '请填写完整的 MCP 服务地址。'
      }
      if (this.scopeChanged && this.form.auth_type !== 'none' && !this.secret) return '认证范围已变更，请重新填写密钥。'
      return outboundError(this.form, this.secret, this.mask)
    },
    async save(sync) {
      if (this.saving || this.stale) return
      this.error = this.picking ? '' : this.validate()
      if (this.error) return
      this.saving = true
      try {
        let response
        if (this.picking) {
          // 接口接收完整原名集合，分页只改变展示，不能用当前页覆盖其他页的勾选。
          response = await enableAiConnectorTools(this.row.id, this.selected, this.businessVersion)
        } else {
          const payload = { ...this.form }
          if (payload.auth_type !== 'header') delete payload.auth_header_name
          if (payload.auth_type !== 'none' && this.secret) payload.secrets = { token: this.secret }
          if (this.row) {
            const original = initialForm(this.row)
            for (const key of Object.keys(payload)) {
              if (key === 'code' || original[key] === payload[key]) delete payload[key]
            }
            if (!Object.keys(payload).length) {
              if (sync) this.$emit('saved', this.row, true)
              else this.error = '尚未修改连接器配置。'
              return
            }
            payload.business_version = this.businessVersion
            response = await updateAiConnector(this.row.id, payload)
          } else {
            response = await createAiConnector(payload)
          }
        }
        if (!this._isDestroyed) this.$emit('saved', response.data.data, sync)
      } catch (err) {
        this.error = errorText(err)
        if (err.response?.status === 403 || (this.row && [404, 409].includes(err.response?.status))) {
          this.stale = true
          this.error += ' 请关闭弹窗后重新打开。'
          this.$emit('stale')
        }
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
fieldset {
  padding: 0;
  margin: 0;
  border: 0;
}
.code-label {
  justify-content: space-between;
}
.selection-count {
  margin-right: auto;
  color: var(--green-text);
  font-size: 12px;
}
.dialog-foot .error-text {
  flex: 1 1 240px;
  text-align: left;
}
.check-item .badge {
  display: inline-flex;
  margin-top: 6px;
}
</style>
