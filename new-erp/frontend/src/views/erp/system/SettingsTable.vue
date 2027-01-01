<template>
  <div class="settings-table-wrap">
    <el-table v-bind="$attrs" :cell-style="columnLabel" v-on="$listeners">
      <slot />
    </el-table>
  </div>
</template>

<script>
export default {
  name: 'SettingsTable',
  inheritAttrs: false,
  methods: {
    // 直接复用列名，动态权限列、字典专属列也能在窄屏按原顺序展示。
    columnLabel({ column }) {
      return { '--column-label': JSON.stringify(column.label || '') }
    }
  }
}
</script>

<!-- 当前 Vue 2 的 scoped 编译器不会转换容器查询内的深层选择器，统一用专属容器隔离样式。 -->
<style>
.settings-table-wrap {
  container: settings-table / inline-size;
  min-width: 0;
  box-sizing: border-box;
}
@container settings-table (max-width: 671px) {
  .settings-table-wrap .el-table__header-wrapper,
  .settings-table-wrap .el-table__body colgroup,
  .settings-table-wrap .el-table::before {
    display: none;
  }
  /* Element 给表体写入所有列的最小总宽度。窄屏整行切为卡片，同时覆盖空态宽度。 */
  .settings-table-wrap .el-table__body,
  .settings-table-wrap .el-table__empty-block,
  .settings-table-wrap .el-table__body tbody {
    width: 100% !important;
  }
  .settings-table-wrap .el-table__body,
  .settings-table-wrap .el-table__body tbody {
    display: block;
  }
  .settings-table-wrap .el-table__row {
    display: block;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 6px 12px;
    margin-bottom: 8px;
  }
  .settings-table-wrap .el-table__row:last-child {
    margin-bottom: 0;
  }
  .settings-table-wrap .el-table .el-table__row > td.el-table__cell {
    display: grid;
    grid-template-columns: 94px minmax(0, 1fr);
    gap: 8px;
    align-items: center;
    padding: 4px 0;
    text-align: left;
    border: 0;
  }
  .settings-table-wrap .el-table__row > td::before {
    content: var(--column-label);
    font-size: 12px;
    line-height: 1.5;
    color: #64748b;
  }
  .settings-table-wrap .el-table .el-table__row > td .cell {
    padding: 0;
    min-width: 0;
    overflow-wrap: anywhere;
  }
}
@container settings-table (max-width: 320px) {
  .settings-table-wrap .el-table .el-table__row > td.el-table__cell {
    grid-template-columns: minmax(0, 1fr);
    gap: 2px;
  }
}
</style>
