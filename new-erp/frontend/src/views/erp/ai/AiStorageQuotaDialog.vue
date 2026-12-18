<template>
  <el-dialog class="mcp-dialog storage-dialog" append-to-body top="0" width="560px" :visible="true" title="调整文件空间额度"
    :close-on-click-modal="false" :show-close="!saving" :close-on-press-escape="!saving" @close="$emit('close')">
    <section class="employee-panel">
      <div class="identity">
        <span class="avatar" aria-hidden="true">{{ row.user_name.slice(0, 1) }}</span>
        <div>
          <strong>{{ row.user_name }}</strong>
          <span class="sub-text">#{{ row.user_legacy_id }} · {{ row.username }}</span>
        </div>
      </div>
      <div class="current-usage">
        <span>当前占用 {{ row.usage_percent }}%</span>
        <div><strong>{{ formatStorageBytes(row.total_used_bytes) }}</strong> / {{ formatStorageQuota(row.quota_bytes) }}</div>
      </div>
      <div class="breakdown storage-meter" :class="{ near: row.total_used_bytes * 5 >= row.quota_bytes * 4, over: row.total_used_bytes > row.quota_bytes }">
        <div class="storage-track"
          :style="{ '--kb': row.personal_kb_bytes, '--chat': row.chat_attachment_bytes, '--quota': row.quota_bytes }"
          :title="'个人知识库 ' + row.personal_kb_bytes + ' B · 对话附件 ' + row.chat_attachment_bytes + ' B'"></div>
        <div class="inline">
          <span>个人知识库 {{ formatStorageBytes(row.personal_kb_bytes) }}</span>
          <span>对话附件 {{ formatStorageBytes(row.chat_attachment_bytes) }}</span>
        </div>
      </div>
    </section>

    <div class="form-item mcp-controls presets">
      <label>快捷额度</label>
      <div class="segmented" role="group" aria-label="快捷额度">
        <button v-for="mb in [500, 1024, 2048, 5120, 10240]" :key="mb" :disabled="saving"
          :class="{ active: quotaMb === mb }" :aria-pressed="quotaMb === mb" @click="choose(mb)">
          {{ formatStorageQuota(mb * 1048576) }}{{ mb === 2048 ? ' 默认' : '' }}
        </button>
      </div>
    </div>
    <div class="form-item mcp-controls">
      <label for="storage-quota">自定义额度</label>
      <div class="inline">
        <input id="storage-quota" v-model="input" class="input" type="number" :disabled="saving"
          :min="100 / factor" :max="maxMb / factor" :step="unit === 'MB' ? 1 : 'any'"
          @input="error = ''" @keyup.enter="save()">
        <div class="segmented" role="group" aria-label="容量单位">
          <button v-for="key in ['MB', 'GB']" :key="key" :disabled="saving" :class="{ active: unit === key }"
            :aria-pressed="unit === key" @click="changeUnit(key)">{{ key }}</button>
        </div>
      </div>
      <small>可调整范围 100 MB 至 {{ maxMb / 1024 }} GB（{{ maxMb }} MB）<span v-if="unit === 'GB' && valid">，按 {{ quotaMb }} MB 保存</span></small>
      <small v-if="!valid" class="error-text">请输入范围内的额度，MB 须为整数。</small>
    </div>
    <div v-if="valid && row.total_used_bytes > quotaMb * 1048576" class="warn-box">
      新额度低于已用空间，原文件全部保留。员工清理出足够空间后才能继续上传。
    </div>
    <div v-if="error" class="error-text" role="alert">{{ error }}</div>
    <div slot="footer" class="dialog-foot">
      <button class="link-btn restore" :disabled="saving" @click="save(true)"><i class="el-icon-refresh-left" aria-hidden="true"></i> 恢复默认 2 GB</button>
      <button class="btn" :disabled="saving" @click="$emit('close')">取消</button>
      <button class="btn btn-primary" :disabled="saving || !valid" @click="save()">{{ saving ? '保存中…' : '保存额度' }}</button>
    </div>
  </el-dialog>
</template>

<script>
import { updateAiUserStorageQuota } from '../../../api/erp/ai'
import { errorText } from './aiMcpUtils'
import { formatStorageBytes, formatStorageQuota } from './aiStorageFormat'

export default {
  name: 'AiStorageQuotaDialog',
  props: {
    row: { type: Object, required: true },
    maxMb: { type: Number, required: true }
  },
  data() {
    return { input: this.row.quota_mb, unit: 'MB', saving: false, error: '' }
  },
  computed: {
    factor() { return this.unit === 'GB' ? 1024 : 1 },
    quotaMb() {
      const value = Number(this.input) * this.factor
      return this.unit === 'GB' ? Math.round(value) : value
    },
    valid() {
      const value = Number(this.input) * this.factor
      return Number.isInteger(this.quotaMb) && value >= 100 && value <= this.maxMb
    }
  },
  methods: {
    formatStorageBytes,
    formatStorageQuota,
    choose(mb) {
      this.error = ''
      this.unit = mb >= 1024 ? 'GB' : 'MB'
      this.input = mb / this.factor
    },
    changeUnit(key) {
      if (key === this.unit) return
      const mb = this.quotaMb
      this.unit = key
      if (this.input !== '') this.input = mb / this.factor
    },
    async save(restore = false) {
      if (this.saving || (!restore && !this.valid)) return
      this.saving = true
      this.error = ''
      try {
        // 默认项须清除单人覆盖值，才能在“已调额度”中及时移除。
        const quota = restore || this.quotaMb === 2048 ? null : this.quotaMb
        await updateAiUserStorageQuota(this.row.user_legacy_id, quota)
        this.$emit('saved')
      } catch (err) {
        if ([403, 404].includes(err.response?.status)) this.$emit('stale')
        else this.error = errorText(err)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.current-usage {
  text-align: right;
}

.current-usage strong {
  font: 700 16px/22px Consolas, monospace;
}

.breakdown {
  flex-basis: 100%;
}

.breakdown .inline {
  justify-content: space-between;
  margin-top: 8px;
}

.breakdown .inline span::before {
  content: "";
  display: inline-block;
  width: 7px;
  height: 7px;
  margin-right: 6px;
  border-radius: 50%;
  background: var(--kb-color);
}

.breakdown .inline span + span::before {
  background: var(--chat-color);
}

.presets .segmented {
  width: 100%;
}

.presets .segmented button {
  flex: 1 0 auto;
}

.input {
  flex: 1 1 100px;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
}

.restore {
  margin-right: auto;
}
</style>
