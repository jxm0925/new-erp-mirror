<template>
  <el-pagination
    class="att-pager"
    popper-class="att-popper"
    background
    :current-page="page"
    :page-size="perPage"
    :page-sizes="[10, 20, 50, 100]"
    :pager-count="5"
    :total="total"
    :layout="unit === '条' ? 'total, sizes, prev, pager, next, jumper' : 'slot, sizes, prev, pager, next, jumper'"
    @size-change="$emit('change', 1, $event)"
    @current-change="$emit('change', $event, perPage)"
  >
    <span v-if="unit !== '条'" class="el-pagination__total">共 {{ total }} {{ unit }}</span>
  </el-pagination>
</template>

<script>
export default {
  name: 'AttendancePager',
  props: {
    page: { type: Number, default: 1 },
    perPage: { type: Number, default: 10 },
    total: { type: Number, required: true },
    unit: { type: String, default: '条' }
  }
}
</script>

<style scoped>
.att-pager {
  margin-top: 14px;
  padding: 0;
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 6px 0;
  flex-wrap: wrap;
  white-space: normal;
}

.att-pager ::v-deep .el-pagination__jump {
  margin-left: 10px;
}

@media (max-width: 780px) {
  .att-pager {
    justify-content: center;
  }

  .att-pager ::v-deep .el-pager li.number,
  .att-pager ::v-deep .el-pager li.more,
  .att-pager ::v-deep .btn-next,
  .att-pager ::v-deep .btn-prev {
    min-width: 24px;
    padding: 0 3px;
    margin: 0 1px;
  }
}

@media (max-width: 480px) {
  .att-pager ::v-deep .el-pager {
    display: none;
  }
}
</style>
