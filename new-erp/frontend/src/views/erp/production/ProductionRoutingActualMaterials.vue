<template>
  <section class="actual-material">
    <header>
      <h3>{{ title }}</h3>
      <strong v-if="viewOnly" class="actual-status">
        {{ statusText }}
      </strong>
      <label v-else class="actual-toggle">
        <el-switch :value="value.enabled" active-color="#008b4b" aria-label="允许本工序现场按实登记用料" @input="change('enabled', $event)" />
        允许本工序现场按实登记用料
      </label>
      <span v-if="!viewOnly && followsDefault" class="actual-default">{{ defaultText }}</span>
      <small v-if="!viewOnly && !value.enabled">可按实际用量登记管材、板材、辅材等</small>
    </header>
    <small v-if="missingDefault" class="actual-hint">未指定默认包装材料分类，请到物料分类配置或手动选择</small>
    <small v-else-if="!viewOnly && followsDefault && !loadError && !loading" class="actual-hint">可改选分类、设置完工前必录或手动关闭。未修改时跟随默认分类。</small>
    <div v-if="value.enabled" class="actual-options">
      <div class="actual-categories">
        <strong>允许申报的物料分类</strong>
        <div v-if="loading">正在加载物料分类…</div>
        <div v-else-if="loadError">
          物料分类加载失败
          <el-button type="text" size="mini" @click="$emit('retry')">重新加载</el-button>
        </div>
        <div v-else-if="viewOnly" class="actual-selected">
          <span v-for="id in effectiveIds" :key="id">{{ labels[id] || ('分类 #' + id) }}</span>
          <small v-if="!effectiveIds.length">未指定分类</small>
        </div>
        <el-select v-else :value="effectiveIds" multiple filterable clearable
          size="small" placeholder="选择一个或多个物料分类" aria-label="允许申报的物料分类"
          popper-class="routing-actual-options" @input="change('category_ids', $event)">
          <el-option-group v-for="group in groups" :key="group.id" :label="group.category_name">
            <el-option v-for="node in group.options" :key="node.id" :value="Number(node.id)"
              :label="labels[node.id]" :disabled="node.status !== 'enabled' && !value.category_ids.includes(Number(node.id))" />
          </el-option-group>
        </el-select>
        <small v-if="!loadError && !loading">选父分类自动含子分类，计量单位按物料主档自动带出</small>
      </div>
      <label v-if="!viewOnly" class="actual-toggle">
        <el-switch :value="value.required_before_complete" active-color="#008b4b"
          aria-label="报完工前须至少登记 1 项实耗材料" @input="change('required_before_complete', $event)" />
        报完工前须至少登记 1 项实耗材料
      </label>
    </div>
  </section>
</template>

<script>
export default {
  name: 'ProductionRoutingActualMaterials',
  props: {
    title: { type: String, default: '现场按实申报材料' },
    value: { type: Object, required: true },
    viewOnly: Boolean,
    packingDefault: Boolean,
    defaultCategories: { type: Array, default: () => [] },
    groups: { type: Array, required: true },
    labels: { type: Object, required: true },
    loadError: Boolean,
    loading: Boolean
  },
  computed: {
    followsDefault() {
      return this.packingDefault && !this.value.explicit
    },
    defaultIds() {
      return this.packingDefault ? this.defaultCategories.map(node => Number(node.id)) : []
    },
    missingDefault() {
      return this.packingDefault && this.value.enabled && !this.loadError && !this.loading &&
        !this.defaultIds.length && !this.effectiveIds.length
    },
    defaultText() {
      if (this.loading || this.loadError || !this.defaultIds.length) return '跟随默认设置'
      return '默认开启（' + this.defaultCategories.map(node => node.category_name).join('、') + '）'
    },
    effectiveIds() {
      return this.followsDefault ? this.defaultIds : this.value.category_ids
    },
    statusText() {
      if (this.followsDefault) return this.defaultText + ' · 完工前选填'
      if (!this.value.enabled) return '未开启'
      return this.value.required_before_complete ? '完工前须登记至少 1 项' : '允许登记，完工前选填'
    }
  },
  methods: {
    change(key, value) {
      if (this.viewOnly) return
      if (key === 'enabled') {
        const ids = this.value.category_ids.length ? this.value.category_ids : this.defaultIds
        this.$emit('input', { explicit: true, enabled: value, category_ids: value ? ids : [], required_before_complete: false })
        return
      }
      // 仅在主动修改时带入预显分类。清空后保留空选项，让提交校验提示用户重新选择。
      this.$emit('input', { ...this.value, explicit: true, enabled: true, category_ids: this.effectiveIds, [key]: value })
    }
  }
}
</script>

<style scoped>
.actual-material,
.actual-material * {
  box-sizing: border-box;
  min-width: 0;
}
.actual-material {
  grid-column: 1 / -1;
  min-width: 0;
  padding: 14px 16px;
  border-top: 1px solid #e2e8f0;
  color: #475569;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.actual-material header,
.actual-options,
.actual-selected,
.actual-toggle {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 20px;
  min-width: 0;
}
.actual-material h3 {
  margin: 0;
  color: #0f172a;
  font-size: 13px;
  font-weight: 600;
}
.actual-options {
  margin-top: 10px;
}
.actual-hint {
  display: block;
  margin-top: 6px;
}
.actual-toggle {
  flex-wrap: nowrap;
  gap: 8px;
  cursor: pointer;
}
.actual-toggle .el-switch {
  flex-shrink: 0;
}
.actual-categories {
  flex: 1 1 360px;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 4px 12px;
  align-items: center;
  min-width: 0;
}
.actual-material small {
  color: #64748b;
  font-size: 12px;
}
.actual-categories small {
  grid-column: 2;
}
.actual-status,
.actual-categories .el-button--text {
  color: #008b4b;
}
.actual-selected {
  gap: 6px;
}
.actual-selected span,
.actual-default {
  background: #f0fdf4;
  padding: 2px 8px;
  color: #00763f;
  border-radius: 4px;
}
.actual-categories ::v-deep .el-tag {
  display: inline-flex;
  align-items: center;
  height: auto;
  max-width: calc(100% - 12px);
  white-space: normal;
  line-height: 20px;
}
.actual-categories ::v-deep .el-tag__close {
  flex-shrink: 0;
}
@media (max-width: 780px) {
  .actual-material {
    padding: 12px;
  }
  .actual-options {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
  }
  .actual-categories {
    grid-template-columns: minmax(0, 1fr);
  }
  .actual-categories small {
    grid-column: 1;
  }
}
</style>

<style>
.routing-actual-options.el-select-dropdown {
  max-width: min(560px, calc(100vw - 36px));
}
.routing-actual-options .el-select-group__title,
.routing-actual-options .el-select-dropdown__item {
  white-space: normal;
  overflow-wrap: anywhere;
  height: auto;
  padding-block: 6px;
  line-height: 22px;
}
.routing-actual-options.el-select-dropdown.is-multiple .el-select-dropdown__item.selected {
  color: #008b4b;
  background: #f0fdf4;
}
</style>
