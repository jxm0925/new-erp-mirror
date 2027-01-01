<template>
  <section class="settings-panel" v-loading="loading" :aria-busy="loading || saving">
    <header class="settings-toolbar" :class="embedded ? 'settings-compact' : 'settings-card settings-header'">
      <div class="settings-heading">
        <div class="settings-title">
          <span v-if="embedded" class="settings-hint">{{ description }}</span>
          <template v-else>
            <h2>{{ title }}</h2>
            <span class="settings-group">{{ group }}</span>
          </template>
          <span v-if="dirty" class="settings-dirty" role="status">未保存</span>
        </div>
        <p v-if="!embedded" class="settings-hint">{{ description }}</p>
      </div>
      <div class="settings-actions">
        <el-button size="small" icon="el-icon-refresh" :disabled="loading || saving"
          @click="$emit('reload')">重新读取</el-button>
        <el-button v-if="canManage" size="small" type="primary" icon="el-icon-check"
          :loading="saving" :disabled="loading || conflict" @click="save">保存</el-button>
        <span v-else-if="!loading && !error" class="settings-hint"><i class="el-icon-lock" /> {{ readonlyText }}</span>
      </div>
    </header>
    <el-alert v-if="error" class="failure" role="alert" :title="error" type="error" show-icon :closable="false" />
    <slot />
  </section>
</template>

<script>
export default {
  name: 'SettingsPanel',
  props: {
    title: { type: String, required: true },
    group: { type: String, required: true },
    description: { type: String, required: true },
    embedded: { type: Boolean, default: false },
    canManage: Boolean,
    readonlyText: { type: String, default: '只读' },
    loading: Boolean,
    saving: Boolean,
    dirty: Boolean,
    conflict: Boolean,
    error: String
  },
  methods: {
    save() {
      if (this.dirty) this.$emit('save')
      else this.$message.info('当前配置没有改动')
    }
  }
}
</script>

<!-- 字典、规则及付款同步弹窗共用。弹窗挂在 body 下，使用独立类限制样式范围。 -->
<style>
.settings-panel,
.settings-panel *,
.settings-dialog,
.settings-dialog * {
  box-sizing: border-box;
}

.settings-panel,
.settings-panel .settings-grid {
  display: grid;
  min-width: 0;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  color: #1e293b;
  font-size: 13px;
  line-height: 1.5;
}

.settings-panel .settings-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.settings-panel > *,
.settings-panel .settings-grid > *,
.settings-panel .settings-toolbar > *,
.settings-panel .el-form-item,
.settings-dialog .el-form-item {
  min-width: 0;
}

.settings-panel .settings-card {
  min-width: 0;
  padding: 18px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, .035);
}

.settings-panel .settings-toolbar,
.settings-panel .settings-title,
.settings-panel .settings-actions,
.settings-panel .settings-section {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.settings-panel .settings-toolbar {
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 12px;
}

.settings-panel .settings-toolbar > .el-button,
.settings-panel .settings-toolbar > .settings-actions {
  flex: none;
}

.settings-panel .settings-header {
  padding: 16px 20px;
}

.settings-panel .settings-heading {
  flex: 1 1 295px;
}

.settings-panel .settings-compact .settings-heading {
  flex-basis: auto;
}

.settings-panel .settings-compact .settings-hint {
  margin: 0;
}

.settings-panel .settings-heading .settings-hint {
  text-wrap: balance;
}

.settings-panel .settings-title {
  flex-wrap: wrap;
}

.settings-panel .settings-title h2,
.settings-panel .settings-section {
  font-size: 16px;
  line-height: 1.5;
  color: #0f172a;
  font-weight: 700;
  margin: 0;
}

.settings-panel .settings-section {
  margin-bottom: 14px;
}

.settings-panel .settings-toolbar .settings-section {
  margin-bottom: 0;
}

.settings-panel .settings-section::before {
  content: '';
  width: 3px;
  height: 16px;
  flex: none;
  border-radius: 2px;
  background: #008b4b;
}

.settings-panel .settings-hint {
  margin: 4px 0 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.settings-panel .settings-group,
.settings-panel .settings-dirty,
.settings-panel .settings-pill {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  gap: 4px;
  border-radius: 6px;
  border: 1px solid #bbf7d0;
  background: #f0fdf4;
  color: #00763f;
  font-size: 12px;
  font-weight: 500;
  padding: 2px 8px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.settings-panel .settings-pill {
  border-radius: 16px;
}

.settings-panel .settings-dirty {
  background: #fffbeb;
  border-color: #fde68a;
  color: #b45309;
}

.settings-panel .el-button,
.settings-dialog .el-button {
  border-radius: 6px;
}

.settings-panel .settings-actions {
  white-space: nowrap;
  gap: 10px;
}

.settings-panel .settings-actions .el-button + .el-button {
  margin-left: 0;
}

.settings-panel .el-button--text:not(.is-disabled),
.settings-dialog .el-button--text:not(.is-disabled) {
  padding: 3px 0;
  color: #008b4b;
}

.settings-panel .el-button--text:not(.is-disabled):hover,
.settings-dialog .el-button--text:not(.is-disabled):hover {
  color: #00763f;
}

.settings-panel .el-button.row-op-danger:not(.is-disabled),
.settings-dialog .el-button.row-op-danger:not(.is-disabled) {
  color: #dc3d43;
}

.settings-panel .el-button.row-op-danger:not(.is-disabled):hover,
.settings-dialog .el-button.row-op-danger:not(.is-disabled):hover {
  color: #b91c1c;
  background-color: #fef2f2;
}

.settings-panel .el-button.row-op-danger.is-disabled {
  color: #94a3b8;
}

.settings-panel .el-table {
  font-size: 13px;
  font-variant-numeric: tabular-nums;
  border-radius: 8px;
}

.settings-panel .el-table th.el-table__cell {
  font-size: 13px;
  font-weight: 600;
  color: #475569;
  background: #f8fafc;
  height: 40px;
}

.settings-panel .el-table td.el-table__cell {
  padding: 10px 0;
  color: #1e293b;
  border-bottom-color: #f1f5f9;
}

.settings-panel .el-table .cell {
  padding: 0 8px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.settings-panel .el-table__body tr:hover > td.el-table__cell {
  background-color: #f8fafc;
}

.settings-panel .el-table__body tr.current-row > td.el-table__cell {
  background-color: #f0fdf4;
}

.settings-panel .settings-tabs .el-tabs__nav-wrap::after {
  height: 1px;
  background: #e2e8f0;
}

.settings-panel .settings-tabs .el-tabs__item {
  font-size: 13px;
  padding: 0 10px;
  color: #64748b;
}

.settings-panel .settings-tabs .el-tabs__item.is-active,
.settings-panel .settings-tabs .el-tabs__item:hover {
  font-weight: 600;
  color: #008b4b;
}

/* 断点和缓存面板切换后，指示线随标签自身排版，避免沿用上一次测量的位置。 */
.settings-panel .settings-tabs .el-tabs__active-bar {
  display: none;
}

.settings-panel .el-form-item__label,
.settings-dialog .el-form-item__label {
  font-size: 13px;
  line-height: 1.5;
  color: #334155;
  font-weight: 600;
  padding-bottom: 6px;
}

.settings-panel .el-select,
.settings-dialog .el-select {
  width: 100%;
  min-width: 0;
}

.settings-panel .el-input-number__decrease:hover,
.settings-panel .el-input-number__increase:hover,
.settings-dialog .el-input-number__decrease:hover,
.settings-dialog .el-input-number__increase:hover {
  color: #008b4b;
}

.el-dialog__wrapper .el-dialog.settings-dialog:not(.is-fullscreen) {
  max-height: calc(100vh - 48px);
  max-width: min(560px, calc(100vw - 32px));
  border-radius: 10px;
}

.el-dialog__wrapper .el-dialog.settings-dialog[style*="width: 500px"] {
  max-width: min(500px, calc(100vw - 32px));
}

.settings-panel .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner,
.settings-dialog .el-input-number :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}

.settings-dialog .el-dialog__title {
  font-size: 16px;
  color: #0f172a;
  font-weight: 700;
}

.settings-dialog .el-dialog__header {
  padding: 18px 22px;
  border-bottom: 1px solid #f1f5f9;
}

.settings-dialog .el-dialog__body {
  padding: 18px 22px;
  color: #334155;
  font-size: 13px;
}

.settings-dialog .el-dialog__footer {
  padding: 14px 22px;
  border-top: 1px solid #f1f5f9;
}

.settings-dialog .el-form-item:last-child {
  margin-bottom: 0;
}

@media (max-width: 1180px) {
  .settings-panel .settings-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 780px) {
  .settings-panel,
  .settings-panel .settings-grid {
    gap: 12px;
  }

  .settings-panel .settings-card {
    padding: 14px;
  }

  .settings-panel .settings-tabs .el-tabs__item {
    padding: 0 6px;
    font-size: 12px;
  }
}

@media (max-width: 420px) {
  .settings-panel .settings-compact,
  .settings-panel .settings-compact :is(.settings-title, .settings-actions) {
    gap: 4px;
  }

  .settings-panel .settings-compact :is(.el-button, .settings-dirty) {
    padding-inline: 5px;
  }

  .settings-panel .settings-compact .el-button :is(.el-icon-refresh, .el-icon-check) {
    display: none;
  }

  .settings-panel .settings-compact .el-button i + span {
    margin-left: 0;
  }
}
</style>
