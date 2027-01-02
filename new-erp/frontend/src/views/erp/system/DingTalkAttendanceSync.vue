<template>
  <section class="tab-body">
    <div class="inline spread notice" :class="{ amber: !enabled }">
      <span><strong>{{ enabled ? '' : '启用钉钉后，' }}每日 08:05 自动增量同步近 7 天考勤打卡与审批</strong> · 仅同步已选择模板的审批类别</span>
      <router-link v-if="$can('attendance.view')" to="/hr/attendance" class="btn mini ghost">前往考勤与排班 →</router-link>
    </div>
    <section class="block attendance-templates">
      <div class="inline spread block-head">
        <div class="inline">
          <h3>考勤审批模板映射</h3>
          <span class="sub-text">未选择模板的类别不参与同步</span>
        </div>
        <div class="inline">
          <button v-if="canManage" type="button" class="btn mini ghost" :disabled="busy || loading || !enabled || !templates.length"
            @click="match">按名称一键匹配</button>
          <button type="button" class="btn mini btn-primary" :disabled="busy || loading || !enabled" @click="load(true)">
            {{ loading ? '正在拉取…' : loaded ? '刷新审批模板' : '从钉钉拉取审批模板' }}
          </button>
        </div>
      </div>
      <p v-if="error" role="alert" class="notice amber">{{ error }}</p>
      <div class="map-list">
        <article v-for="slot in slots" :key="slot.key" class="map-card"
          :class="{ filled: slot.code, missing: slot.missing, current: current === slot.key }">
          <div class="inline spread">
            <button type="button" class="slot-choice" :disabled="busy" :aria-pressed="String(current === slot.key)"
              @click="current = slot.key">
              <strong>{{ slot.label }}</strong>
              <span v-if="slot.code && canManage && enabled">更换</span>
            </button>
            <button v-if="slot.code && canManage" type="button" class="link-btn danger clear" :disabled="busy"
              :aria-label="'清空' + slot.label + '模板'" @click="pick(slot.key, null)">清空</button>
          </div>
          <template v-if="slot.code">
            <b>{{ slot.name }}</b>
            <code>{{ slot.code }}</code>
            <small v-if="slot.item">修改于 {{ slot.item.updated_at || '暂无记录' }}</small>
          </template>
          <span v-else class="sub-text">{{ canManage && enabled ? '未选择模板，点击选择' : '未选择模板' }}</span>
        </article>
      </div>
      <p v-if="!enabled" class="sub-text picker-hint">启用并保存钉钉企业应用后，即可拉取审批模板。</p>
      <template v-else>
        <p class="picker-hint" aria-live="polite">
          {{ canManage ? '正在为「' + approvalTypes[current] + '」选择钉钉模板' : '正在查看「' + approvalTypes[current] + '」的钉钉模板' }}
        </p>
        <ding-talk-template-picker v-if="loaded" :templates="templates" :selected-codes="[codes[current]]"
          :unavailable="unavailable" :disabled="!canManage || busy || loading" @pick="pick(current, $event)" />
        <div v-else-if="loading" class="skeleton" role="status" aria-label="正在拉取审批模板"></div>
      </template>
      <div class="inline spread block-foot">
        <button type="button" class="link-btn" @click="$emit('calendar')">前往作息与节假日 →</button>
        <button v-if="canManage" type="button" class="btn btn-primary" :disabled="busy" @click="save">保存考勤同步配置</button>
      </div>
    </section>
  </section>
</template>

<script>
import { listDingTalkTemplates } from '@/api/erp/thirdPartyService'
import { approvalTypes } from '../hr/attendance/records'
import DingTalkTemplatePicker from '@/components/system/DingTalkTemplatePicker.vue'

const validCode = value => value.length <= 128 && /^PROC-[A-Za-z0-9_-]+$/.test(value)
const keys = Object.keys(approvalTypes)
const firstOpen = codes => keys.find(key => !codes[key]) || keys[0]

export default {
  name: 'DingTalkAttendanceSync',
  components: { DingTalkTemplatePicker },
  props: {
    active: Boolean,
    savedCodes: { type: Object, required: true },
    connectionVersion: { type: Number, required: true },
    canManage: Boolean,
    enabled: Boolean,
    busy: Boolean
  },
  data() {
    return {
      approvalTypes, codes: { ...this.savedCodes }, current: firstOpen(this.savedCodes),
      templates: [], loaded: false, loading: false, error: ''
    }
  },
  computed: {
    loadVersion() {
      return this.active && this.enabled && !this.busy ? this.connectionVersion : null
    },
    slots() {
      const byCode = new Map(this.templates.map(item => [item.process_code, item]))
      return keys.map(key => {
        const code = this.codes[key]
        const item = byCode.get(code)
        const missing = this.loaded && code && !item
        const name = item ? (item.name && item.name !== code ? item.name : '未命名模板')
          : missing ? '当前应用中未找到此模板' : this.loading ? '正在读取模板名称…' : '暂未获取模板名称'
        return { key, label: approvalTypes[key], code, item, name, missing }
      })
    },
    unavailable() {
      const blocked = Object.create(null)
      for (const item of this.templates) {
        if (!validCode(item.process_code)) blocked[item.process_code] = '编码不适用于考勤'
      }
      for (const key of keys) {
        if (key !== this.current && this.codes[key]) blocked[this.codes[key]] = '已用于：' + approvalTypes[key]
      }
      return blocked
    },
    dirty() {
      return keys.some(key => (this.codes[key] || '') !== (this.savedCodes[key] || ''))
    }
  },
  watch: {
    savedCodes() { this.reset() },
    connectionVersion() {
      // 另一位管理员有可能已更换企业应用。保留未提交的草稿及其旧版锁，但不再推荐上个应用拉取的模板。
      this.templates = []
      this.loaded = false
      this.loading = false
      this.error = ''
    },
    loadVersion: {
      immediate: true,
      handler(version) {
        if (version !== null && !this.loaded) this.load()
      }
    },
    dirty(value) { this.$emit('dirty', value) },
    canManage(value) { if (!value) this.reset() }
  },
  methods: {
    reset() {
      this.codes = { ...this.savedCodes }
      this.current = firstOpen(this.codes)
    },
    async load(refresh = false) {
      if (this.loading || this.loadVersion === null) return
      this.loading = true
      this.error = ''
      const connection = this.connectionVersion
      try {
        const { data } = await listDingTalkTemplates(refresh ? { refresh: 1 } : {})
        if (connection !== this.connectionVersion || this._isDestroyed) return
        this.templates = data.data.items
        this.loaded = true
        this.$emit('templates-loaded')
      } catch (error) {
        if (connection === this.connectionVersion) this.error = error.userMessage || '拉取审批模板失败，已保留原有配置'
      } finally {
        if (connection === this.connectionVersion) this.loading = false
      }
    },
    occupied(key, code) {
      return keys.some(other => other !== key && this.codes[other] === code)
    },
    pick(key, code) {
      if (!this.canManage || this.busy || (code && (!this.enabled || this.loading))) return
      if (code && (!validCode(code) || this.occupied(key, code))) return
      this.current = key
      this.codes[key] = code
    },
    match() {
      if (!this.canManage || this.busy || this.loading || !this.enabled) return
      let count = 0
      for (const [key, label] of Object.entries(approvalTypes)) {
        // 不覆盖手动选定的编码。同名多模板或模糊命中多个时交给用户选择，避免自动选中报销等无关审批。
        if (this.codes[key]) continue
        const keyword = label.replace(/申请$/, '')
        const candidates = this.templates.filter(item => validCode(item.process_code) && (item.name || '').includes(keyword))
        const exact = candidates.filter(item => item.name.trim() === label)
        const matches = exact.length ? exact : candidates.filter(item => !/报销|付款/.test(item.name))
        if (matches.length !== 1 || this.occupied(key, matches[0].process_code)) continue
        this.codes[key] = matches[0].process_code
        count++
      }
      if (count) this.current = firstOpen(this.codes)
      this.$message.info(count ? '已匹配 ' + count + ' 类空白模板，请核对后保存' : '没有能唯一匹配的空白项，已保留现有选择')
    },
    save() {
      if (!this.canManage || this.busy) return
      for (const [key, label] of Object.entries(approvalTypes)) {
        const code = this.codes[key]
        if (!code) continue
        if (!validCode(code)) return this.$message.warning(label + '模板编码无效，请更换或清空')
        if (this.occupied(key, code)) return this.$message.warning(label + '流程码重复，请重新选择')
      }
      this.$emit('save', { ...this.codes })
    }
  }
}
</script>

<style scoped src="../ai/aiMcpDialog.css"></style>
<style scoped src="./dingTalkPanels.css"></style>
<style scoped>
.attendance-templates {
  container: attendance-templates / inline-size;
}
.map-list {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}
.map-card {
  position: relative;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: 4px;
  min-height: 98px;
  padding: 12px 14px;
  border: 1px dashed #cbd5e1;
  border-radius: 9px;
  background: #f8fafc;
}
.map-card.filled {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #006334;
}
.map-card.missing {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}
.map-card:hover,
.map-card.current {
  border-color: #008b4b;
  border-style: solid;
}
.map-card.current {
  box-shadow: 0 0 0 1px #008b4b;
}
.slot-choice {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  background: transparent;
  border: 0;
  padding: 0;
  color: #008b4b;
  font: inherit;
}
.slot-choice strong {
  font-size: 14px;
  color: #0f172a;
}
.slot-choice::after {
  content: "";
  position: absolute;
  inset: 0;
  border-radius: 9px;
}
.map-card .clear {
  position: relative;
}
.map-card code,
.map-card small {
  color: #64748b;
  font-size: 12px;
}
.picker-hint {
  color: #00763f;
  font-weight: 600;
  margin: 16px 0 8px;
}
@container attendance-templates (max-width: 1000px) {
  .block.attendance-templates .map-list {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@container attendance-templates (max-width: 780px) {
  .block.attendance-templates .map-list {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
