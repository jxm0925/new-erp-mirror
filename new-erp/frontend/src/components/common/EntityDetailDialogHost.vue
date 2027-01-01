<template>
  <div class="entity-detail-dialog-host">
    <component
      :is="entityComponents[entry.type]"
      v-for="entry in dialogs"
      :key="entry.key"
      :ref="'dialog-' + entry.key"
      v-bind="entry.root ? $attrs : entry.props"
      v-on="listeners(entry)"
    >
      <template #source-info="scope">
        <technical-drawing-source-info
          :source="scope.source"
          :class="scope.sourceClass"
          @open-entity="openEntity($event, entry.key)"
          @changed="scope.changed && scope.changed()"
        />
      </template>
      <template #drawing-requests="scope">
        <crm-drawing-requests
          :key="'requests-' + scope.session"
          :subject="scope.subject"
          :editable="scope.editable"
          @open-entity="openEntity($event, entry.key)"
          @close-entity="closeChildren(entry.key)"
          @hook:beforeDestroy="closeChildren(entry.key)"
          @changed="scope.changed && scope.changed()"
        />
      </template>
    </component>
    <customer-drawer ref="customerDrawer" @saved="customerSaved" />
  </div>
</template>

<script>
import CustomerDetailDialog from '@/components/sales/CustomerDetailDialog.vue'
import CustomerDrawer from '@/components/sales/CustomerDrawer.vue'
import CrmLeadDetailDialog from '@/components/crm/CrmLeadDetailDialog.vue'
import CrmOpportunityDetailDialog from '@/components/crm/CrmOpportunityDetailDialog.vue'
import CrmDrawingRequests from '@/components/crm/CrmDrawingRequests.vue'
import TechnicalDrawingDetailDialog from '@/components/technical-drawings/TechnicalDrawingDetailDialog.vue'
import TechnicalDrawingFileDialog from '@/components/technical-drawings/TechnicalDrawingFileDialog.vue'
import TechnicalDrawingSourceInfo from '@/components/technical-drawings/TechnicalDrawingSourceInfo.vue'

const entityComponents = Object.freeze({
  customer: CustomerDetailDialog,
  lead: CrmLeadDetailDialog,
  opportunity: CrmOpportunityDetailDialog,
  'drawing-requests': CrmDrawingRequests,
  drawing: TechnicalDrawingDetailDialog,
  'drawing-files': TechnicalDrawingFileDialog,
  'drawing-source': TechnicalDrawingSourceInfo
})

export default {
  name: 'EntityDetailDialogHost',
  inheritAttrs: false,
  components: { TechnicalDrawingSourceInfo, CrmDrawingRequests, CustomerDrawer },
  props: { entity: { type: String, required: true, validator: value => Boolean(entityComponents[value]) } },
  data: () => ({ stack: [], nextKey: 0, editingEntryKey: null }),
  computed: {
    entityComponents() { return entityComponents },
    dialogs() { return [{ key: 0, type: this.entity, root: true }, ...this.stack] }
  },
  deactivated() {
    this.stack = []
    this.editingEntryKey = null
  },
  methods: {
    instance(key) {
      const ref = this.$refs['dialog-' + key]
      return Array.isArray(ref) ? ref[0] : ref
    },
    getCurrent() { return this.instance(0) },
    async open(...args) {
      const route = this.$route.fullPath
      this.stack = []
      await this.$nextTick()
      if (!this._inactive && !this._isDestroyed && this.$route.fullPath === route) return this.getCurrent()?.open(...args)
    },
    close() { this.stack = []; this.getCurrent()?.close() },
    query() { return this.getCurrent()?.query() },
    listeners(entry) {
      const listeners = {
        ...(entry.root ? this.$listeners : {}),
        'open-entity': request => this.openEntity(request, entry.key),
        'close-entity': () => this.closeEntry(entry.key),
        changed: (...args) => entry.root ? this.$emit('changed', ...args) : entry.onChanged && entry.onChanged(...args)
      }
      if (entry.type === 'customer') {
        listeners.edit = customer => {
          if (entry.root && this.$listeners.edit) return this.$listeners.edit(customer)
          if (!(customer && customer.id && customer.abilities && customer.abilities.edit)) return
          this.editingEntryKey = entry.key
          this.$refs.customerDrawer.openEdit(customer.id)
        }
      }
      return listeners
    },
    async customerSaved(customer) {
      const entry = this.dialogs.find(item => item.key === this.editingEntryKey)
      this.editingEntryKey = null
      const dialog = entry && this.instance(entry.key)
      if (dialog && dialog.visible && customer && customer.id && Number(dialog.customerId) === Number(customer.id)) {
        await dialog.open(customer.id, dialog.tab)
      }
      if (entry && this.dialogs.some(item => item.key === entry.key)) {
        if (entry.onChanged) entry.onChanged(customer)
        else {
          // 线索、商机的“查看客户”未传回调，保存后仍须刷新打开的上层档案。
          this.dialogs.slice(0, this.dialogs.findIndex(item => item.key === entry.key)).forEach(parent => {
            const instance = this.instance(parent.key)
            if (!instance || !instance.visible) return
            if (parent.type === 'lead') instance.load(instance.lead.id)
            if (parent.type === 'opportunity') instance.load()
          })
        }
      }
      this.$emit('changed', customer)
    },
    closeChildren(key) {
      const index = key === 0 ? -1 : this.stack.findIndex(entry => entry.key === key)
      if (key !== 0 && index < 0) return
      this.stack = this.stack.slice(0, index + 1)
    },
    closeEntry(key) {
      if (key === 0) { this.stack = []; return }
      const index = this.stack.findIndex(entry => entry.key === key)
      if (index >= 0) this.stack = this.stack.slice(0, index)
    },
    async openEntity(request, parentKey = 0) {
      if (this._inactive || this._isDestroyed || !request || !entityComponents[request.type]) return
      if (parentKey !== 0 && !this.stack.some(entry => entry.key === parentKey)) return
      const route = this.$route.fullPath
      this.closeChildren(parentKey)
      const entry = { key: ++this.nextKey, type: request.type, props: request.props || {}, onChanged: request.onChanged }
      this.stack.push(entry)
      try {
        await this.$nextTick()
        if (this._isDestroyed || !this.stack.includes(entry)) return
        if (this._inactive || this.$route.fullPath !== route) return this.closeEntry(entry.key)
        await this.instance(entry.key).open(...(request.args || []))
      } catch (error) {
        this.closeEntry(entry.key)
        this.$message.error(error.userMessage || '详情加载失败，请重试')
      } finally {
        if (request.onOpened) request.onOpened()
      }
    }
  }
}
</script>

<style scoped>
.entity-detail-dialog-host { display: contents; }
</style>
