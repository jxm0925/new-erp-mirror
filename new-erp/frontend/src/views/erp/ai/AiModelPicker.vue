<template>
  <div class="model-picker">
    <div v-for="group in groups" :key="group.code" class="provider">
      <div class="inline provider-head">
        <b>{{ group.provider }}</b>
        <span>{{ group.code }}</span>
        <span>{{ group.count }} / {{ group.items.length }}</span>
        <button type="button" class="link-btn" @click="toggleGroup(group)">{{ group.full ? '清空' : '全选' }}</button>
      </div>
      <div class="choices">
        <label v-for="item in group.items" :key="item.key" class="choice" :class="{ checked: value.includes(item.key) }">
          <input type="checkbox" :checked="value.includes(item.key)" @change="toggle([item.key], $event.target.checked)">
          <span>{{ item.model_name }}</span>
          <small v-if="item.supports_vision"><i class="el-icon-picture-outline"></i> 识图</small>
        </label>
      </div>
    </div>
    <div v-if="!models.length" class="sub-text">当前没有已启用的模型。</div>
    <div v-if="unavailable.length" class="inline warn-box">
      以下型号已停用，原配置仍保留
      <button v-for="key in unavailable" :key="key" class="link-btn" @click="toggle([key], false)">
        {{ key }} <i class="el-icon-close" aria-label="移除"></i>
      </button>
    </div>
  </div>
</template>

<script>
import { modelKey } from './aiModelPolicy'

export default {
  name: 'AiModelPicker',
  props: {
    models: { type: Array, required: true },
    value: { type: Array, required: true }
  },
  computed: {
    groups() {
      const groups = new Map()
      for (const model of this.models) {
        const code = model.service_code
        if (!groups.has(code)) groups.set(code, { code, provider: model.provider, items: [], count: 0 })
        const group = groups.get(code)
        const key = modelKey(model)
        group.items.push({ ...model, key })
        if (this.value.includes(key)) group.count++
      }
      return [...groups.values()].map(group => ({ ...group, full: group.count === group.items.length }))
    },
    unavailable() {
      const keys = this.models.map(modelKey)
      return this.value.filter(key => !keys.includes(key))
    }
  },
  methods: {
    toggle(keys, checked) {
      const rest = this.value.filter(key => !keys.includes(key))
      this.$emit('input', checked ? [...rest, ...keys] : rest)
    },
    toggleGroup(group) {
      this.toggle(group.items.map(model => model.key), !group.full)
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.model-picker {
  display: grid;
  gap: 12px;
}

.provider-head {
  margin-bottom: 6px;
  color: var(--text-sub);
  font-size: 12px;
}

.provider-head b {
  margin-right: auto;
  color: var(--text);
}

.choices {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(192px, 100%), 1fr));
  gap: 8px;
}

.choice {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 10px;
  border: 1px solid var(--border);
  border-radius: 8px;
  color: #475569;
  font-size: 13px;
  cursor: pointer;
  transition: var(--mcp-control);
}

.choice input,
.choice small {
  flex: none;
  margin: 0;
}

.choice small {
  margin-left: auto;
  padding: 1px 6px;
  border-radius: 6px;
  background: #e8f5ee;
  color: var(--green-hover);
}

.choice.checked {
  background: #f3faf6;
  border-color: #9cd6b7;
  color: var(--green-text);
}

.choice:hover {
  border-color: var(--green);
}

@media (max-width: 780px) {
  .choices {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
