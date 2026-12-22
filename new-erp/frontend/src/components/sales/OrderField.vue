<template>
  <div class="order-field" :class="{ 'is-invalid': message }" :data-error-field="message ? name : null">
    <slot />
    <small v-if="message" class="field-error">
      <i class="el-icon-warning-outline" aria-hidden="true" />{{ message }}
    </small>
  </div>
</template>

<script>
export default {
  name: 'OrderField',
  props: {
    name: { type: String, required: true },
    message: String
  }
}
</script>

<style scoped>
.order-field {
  min-width: 0;
}
.field-error {
  display: flex;
  align-items: baseline;
  gap: 3px;
  min-width: 0;
  margin-top: 3px;
  font-size: 11px;
  line-height: 1.4;
  color: #dc2626;
  overflow-wrap: anywhere;
}
.field-error i {
  flex: none;
}
</style>
