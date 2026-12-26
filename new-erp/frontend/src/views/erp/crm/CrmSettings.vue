<template>
  <base-archives :crm-tabs="tabs">
    <template #tip="{ companyAdmin }">
      <span v-if="companyAdmin">公司级配置全公司通用。部门级配置仅绑定一个部门，下级部门自动继承。选择所属部门可查看直接绑定该部门的配置。</span>
      <span v-else>公司级和上级部门的配置仅供查看。您可按权限维护管辖部门的配置，每条配置仅归属一个部门，下级部门自动继承。</span>
    </template>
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
