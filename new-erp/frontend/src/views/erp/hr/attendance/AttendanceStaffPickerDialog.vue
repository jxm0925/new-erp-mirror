<template>
  <el-dialog :visible="true" title="选择跨部门支援人员" width="960px" custom-class="att-dialog" append-to-body
    :lock-scroll="false" :close-on-click-modal="false" @close="$emit('close')">
    <div class="picker-grid">
      <aside class="picker-departments">
        <button type="button" :aria-pressed="!category" @click="filter(null)">全部部门</button>
        <button v-for="dept in departmentTree" :key="dept.legacy_id" type="button" :aria-pressed="category === dept.legacy_id"
          :style="{ paddingLeft: 9 + Math.min(dept.depth, 5) * 12 + 'px' }" @click="filter(dept.legacy_id)">
          {{ dept.name }}
        </button>
      </aside>
      <div>
        <div class="att-toolbar picker-search">
          <el-input v-model="keyword" clearable size="small" :maxlength="100" placeholder="搜索姓名或账号"
            @input="searchSoon" @keyup.enter.native="query" />
          <el-button type="success" icon="el-icon-search" size="small" @click="query">查询</el-button>
          <el-button icon="el-icon-refresh" size="small" @click="reset">重置</el-button>
        </div>
        <div v-if="error" class="att-warning" role="alert">{{ error }}</div>
        <table v-else class="att-table">
          <thead>
            <tr><th>选择</th><th>员工</th><th>所属部门</th></tr>
          </thead>
          <tbody>
            <tr v-if="loading || !rows.length">
              <td colspan="3"><div>{{ loading ? '正在查询人员…' : '未找到符合条件的员工' }}</div></td>
            </tr>
            <tr v-for="row in rows" :key="row.user_legacy_id" :class="{ selectable: row.department_legacy_id !== departmentId }"
              @click="toggle(row)">
              <td data-label="选择">
                <div>
                  <span v-if="row.department_legacy_id === departmentId" class="att-muted">本部门</span>
                  <el-checkbox v-else :value="!!selected[row.user_legacy_id]" :aria-label="'选择' + row.user_name"
                    @click.native.stop @change="toggle(row)" />
                </div>
              </td>
              <td data-label="员工"><div>{{ row.user_name }} <span class="att-muted">#{{ row.user_legacy_id }}</span></div></td>
              <td data-label="所属部门"><div>{{ row.department_name || '未分配部门' }}</div></td>
            </tr>
          </tbody>
        </table>
        <attendance-pager v-if="!error" :page="page" :per-page="perPage" :total="total" @change="load" />
      </div>
    </div>
    <div slot="footer" class="picker-footer">
      <div v-if="expanded && people.length" class="att-toolbar picker-selected">
        <span v-for="row in people" :key="row.user_legacy_id" class="att-chip">
          {{ row.user_name }} · {{ row.department_name || row.user_department_name || '未分配部门' }}
          <button type="button" class="el-icon-close" :aria-label="'移除' + row.user_name" @click="remove(row)" />
        </span>
      </div>
      <div class="att-toolbar picker-actions">
        <el-button type="text" :disabled="!people.length" @click="expanded = !expanded">
          已选择 {{ people.length }} 人 <i :class="expanded ? 'el-icon-arrow-down' : 'el-icon-arrow-up'" />
        </el-button>
        <div class="att-toolbar">
          <el-button @click="$emit('close')">取消</el-button>
          <el-button type="success" @click="$emit('confirm', people)">确认带回</el-button>
        </div>
      </div>
    </div>
  </el-dialog>
</template>

<script>
import { listAttendanceStaffCandidates } from '@/api/erp/attendance'
import AttendancePager from './AttendancePager.vue'

export default {
  name: 'AttendanceStaffPickerDialog',
  components: { AttendancePager },
  props: {
    departmentId: { type: [Number, String], required: true },
    picked: { type: Array, required: true }
  },
  data() {
    return {
      selected: Object.fromEntries(this.picked.map(row => [row.user_legacy_id, row])),
      expanded: true,
      departments: [],
      category: null,
      keyword: '',
      rows: [],
      page: 1,
      perPage: 10,
      total: 0,
      serial: 0,
      searchTimer: null,
      loading: false,
      error: ''
    }
  },
  computed: {
    people() { return Object.values(this.selected) },
    departmentTree() {
      // 支援候选范围由选人接口给出，不能以负责人的考勤可见部门代替。
      const nodes = new Map(this.departments.map(dept => [dept.legacy_id, { ...dept, children: [] }]))
      const roots = []
      for (const dept of nodes.values()) {
        const parent = nodes.get(dept.parent_legacy_id)
        if (parent) parent.children.push(dept)
        else roots.push(dept)
      }
      const rows = []
      function visit(list, depth) {
        for (const dept of list) {
          rows.push({ ...dept, depth })
          visit(dept.children, depth + 1)
        }
      }
      visit(roots, 0)
      return rows
    }
  },
  created() { this.query() },
  beforeDestroy() {
    clearTimeout(this.searchTimer)
    this.serial++
  },
  methods: {
    searchSoon() {
      clearTimeout(this.searchTimer)
      this.serial++
      this.loading = true
      this.rows = []
      this.searchTimer = setTimeout(this.query, 280)
    },
    filter(id) {
      this.category = id
      this.query()
    },
    reset() {
      this.keyword = ''
      this.perPage = 10
      this.filter(null)
    },
    query() { this.load(1, this.perPage) },
    async load(page, perPage) {
      clearTimeout(this.searchTimer)
      const serial = ++this.serial
      this.loading = true
      this.error = ''
      this.rows = []
      try {
        const result = await listAttendanceStaffCandidates({
          department_legacy_id: this.category || undefined, keyword: this.keyword.trim(), page, per_page: perPage
        })
        if (serial !== this.serial) return
        this.departments = result.departments
        this.rows = result.items
        this.total = result.total
        this.page = result.page
        this.perPage = result.per_page || 10
      } catch (error) {
        if (serial === this.serial) this.error = error.userMessage || '人员查询失败，请重新查询'
      } finally {
        if (serial === this.serial) this.loading = false
      }
    },
    toggle(row) {
      if (row.department_legacy_id === this.departmentId) return
      if (this.selected[row.user_legacy_id]) this.remove(row)
      else this.$set(this.selected, row.user_legacy_id, row)
    },
    remove(row) { this.$delete(this.selected, row.user_legacy_id) }
  }
}
</script>

<style scoped>
.picker-grid {
  display: grid;
  grid-template-columns: 180px minmax(0, 1fr);
  gap: 16px;
}
.picker-departments {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 4px;
  padding-right: 12px;
  border-right: 1px solid #e2e8f0;
}
.picker-departments button {
  padding: 9px;
  text-align: left;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: #475569;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.picker-departments button:hover,
.picker-departments [aria-pressed="true"],
.selectable:hover {
  color: #00763f;
  background: #f0fdf4;
}
.picker-search {
  margin-bottom: 12px;
}
.picker-search .el-input {
  flex: 1 1 180px;
}
.selectable {
  cursor: pointer;
}
.picker-selected {
  max-height: 15vh;
  overflow-y: auto;
  margin-bottom: 6px;
}
.picker-footer {
  width: 100%;
}
.picker-selected button {
  border: 0;
  color: inherit;
  background: transparent;
  cursor: pointer;
  padding: 2px;
}
.picker-actions {
  justify-content: space-between;
}
@media (max-width: 780px) {
  .picker-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .picker-departments {
    flex-flow: row wrap;
    max-height: 19vh;
    overflow-y: auto;
    padding: 0;
    border: 0;
  }
}
</style>
