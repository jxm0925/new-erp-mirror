<template>
  <base-archives :crm-tabs="tabs">
    <span slot="tip">来源渠道、客户池和业务线可同时绑定多个部门，下级部门继承上级配置。按适用部门筛选时，结果包含上级部门配置和全部门通用项。</span>
  </base-archives>
</template>

<script>
import BaseArchives from '../master/BaseArchives.vue'

export default {
  name: 'CrmSettings',
  components: { BaseArchives },
  data () {
    return {
      tabs: [
        { kind: 'crm-stage-templates', name: '销售推进阶段', createName: '推进模板', icon: 'el-icon-s-promotion' },
        { kind: 'crm-source-channels', name: '来源渠道', icon: 'el-icon-position' },
        { kind: 'customer-pools', name: '客户池', icon: 'el-icon-user' },
        { kind: 'business-lines', name: '业务线', icon: 'el-icon-connection' }
      ]
    }
  }
}
</script>
