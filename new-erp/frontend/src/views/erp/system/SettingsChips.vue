<template>
  <div class="choice-chips" role="group">
    <button v-for="item in options" :key="item.value" type="button" class="choice-chip"
      :class="{ selected: value.includes(item.value) }" :aria-pressed="String(value.includes(item.value))"
      :disabled="disabled || item.disabled" @click="toggle(item.value)">
      <i v-if="value.includes(item.value)" class="el-icon-check" aria-hidden="true" />
      {{ item.label }}
    </button>
  </div>
</template>

<script>
export default {
  name: 'SettingsChips',
  props: {
    value: { type: Array, required: true },
    options: { type: Array, required: true },
    disabled: Boolean
  },
  methods: {
    toggle(option) {
      const next = this.value.includes(option)
        ? this.value.filter(value => value !== option)
        : this.value.concat(option)
      this.$emit('input', next)
    }
  }
}
</script>

<style scoped>
.choice-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  min-width: 0;
}

.choice-chip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  max-width: 100%;
  min-height: 30px;
  padding: 4px 12px;
  font: inherit;
  font-size: 13px;
  line-height: 1.5;
  color: #475569;
  background: #fff;
  border: 1px solid #dce3ea;
  border-radius: 6px;
  overflow-wrap: anywhere;
  cursor: pointer;
}

.choice-chip.selected {
  border-color: #bbf7d0;
  color: #00763f;
  background: #f0fdf4;
  font-weight: 600;
}

.choice-chip i {
  font-weight: 700;
}

.choice-chip:enabled:hover,
.choice-chip:focus-visible {
  color: #00763f;
  border-color: #008b4b;
}

.choice-chip:disabled {
  cursor: default;
  opacity: .8;
}
</style>
