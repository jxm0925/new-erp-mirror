<template>
  <div class="archive-department-picker">
    <el-input
      v-model="keyword"
      size="small"
      prefix-icon="el-icon-search"
      placeholder="搜索部门名称"
      clearable
      @input="$refs.tree.filter($event.trim())"
    />
    <el-tree
      ref="tree"
      node-key="id"
      :data="tree"
      :default-checked-keys="value"
      :filter-node-method="matches"
      :props="{ label: 'name', disabled: isDisabled }"
      :expand-on-click-node="false"
      default-expand-all
      show-checkbox
      check-strictly
      check-on-click-node
      empty-text="无匹配部门"
      @check="changeSelection"
    />
    <div v-if="value.length" class="selected-departments">
      <el-tag
        v-for="id in value"
        :key="id"
        :closable="!disabled"
        :type="isDisabled(byId.get(id)) ? 'info' : 'success'"
        size="small"
        @close="remove(id)"
      >
        {{ byId.get(id) ? byId.get(id).name : '部门 ' + id }}{{ byId.get(id) && byId.get(id).selectable ? '' : '（已失效）' }}
      </el-tag>
    </div>
    <div class="scope-help">不选部门表示全公司通用。选择上级部门时，下级部门也可使用。</div>
  </div>
</template>

<script>
export default {
  name: 'ArchiveDepartmentPicker',
  props: {
    departments: { type: Array, required: true },
    value: { type: Array, required: true },
    disabled: Boolean
  },
  data: () => ({ keyword: '' }),
  computed: {
    byId () { return new Map(this.departments.map(item => [item.id, item])) },
    tree () {
      // 复用已防环的部门遍历顺序，按深度挂接，避免脏父 ID 把环带入 el-tree。
      const roots = []
      const path = [roots]
      this.departments.forEach(item => {
        const node = { ...item, children: [] }
        path[item.depth].push(node)
        path[item.depth + 1] = node.children
      })
      return roots
    }
  },
  methods: {
    isDisabled (node) { return this.disabled || !node?.selectable },
    matches (keyword, node) { return !keyword || node.name.toLowerCase().includes(keyword.toLowerCase()) },
    changeSelection (_, { checkedKeys }) {
      if (this.disabled) return
      // 历史绑定可能已从部门树消失，只在明确点击对应标签的关闭按钮时解除。
      const historical = this.value.filter(id => this.isDisabled(this.byId.get(id)))
      const selected = checkedKeys.filter(id => !this.isDisabled(this.byId.get(id)))
      this.$emit('input', [...historical, ...selected])
    },
    remove (id) {
      if (this.disabled) return
      this.$refs.tree.setChecked(id, false, false)
      this.$emit('input', this.value.filter(value => value !== id))
    }
  }
}
</script>

<style scoped>
.archive-department-picker {
  min-width: 0;
  box-sizing: border-box;
}
.el-tree {
  max-height: min(22vh, 180px);
  margin-top: 6px;
  padding: 4px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
}
.el-tree ::v-deep .el-tree-node__content {
  height: auto;
  min-height: 28px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.el-tree ::v-deep .el-tree-node__content:hover {
  background-color: #f0fdf4;
}
.selected-departments {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 8px;
}
.selected-departments .el-tag {
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.scope-help {
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.5;
  color: #64748b;
}
</style>
