<template>
  <div class="auth-fields">
    <div class="form-item">
      <label>鉴权方式</label>
      <div class="segmented">
        <button v-for="(label, key) in authTypes" :key="key" type="button" :class="{ active: config.auth_type === key }"
          :aria-pressed="config.auth_type === key" @click="choose(key)">{{ label }}</button>
      </div>
      <small v-if="mask && config.auth_type === 'none'">保存后清除原密钥</small>
    </div>
    <div v-if="config.auth_type === 'header'" class="form-item">
      <label>认证头名称</label>
      <input v-model.trim="config.auth_header_name" class="input" maxlength="80" placeholder="X-API-Key" aria-label="认证头名称">
    </div>
    <div v-if="config.auth_type !== 'none'" class="form-item" :class="{ full: config.auth_type === 'header' }">
      <label>认证密钥{{ mask ? '（留空保留）' : '' }}</label>
      <input :value="value" class="input" type="password" autocomplete="new-password" maxlength="4096"
        :placeholder="mask || '请输入认证密钥'" aria-label="认证密钥" @input="$emit('input', $event.target.value)">
      <small v-if="mask" class="scope-warning">变更 URL、认证或网络范围需重填密钥</small>
    </div>
    <div class="form-item">
      <label>超时（秒）</label>
      <input v-model.number="config.timeout_sec" type="number" class="input" min="1" max="60" aria-label="单次调用超时（秒）">
    </div>
    <div class="form-item">
      <label>允许访问可信内网</label>
      <div class="inline">
        <label class="switch">
          <input v-model="config.allow_private_network" type="checkbox" aria-label="允许内网地址">
          <span class="slider"></span>
        </label>
      </div>
    </div>
  </div>
</template>

<script>
export default {
  name: 'AiOutboundFields',
  props: {
    config: { type: Object, required: true },
    value: { type: String, default: '' },
    mask: { type: String, default: '' }
  },
  data: () => ({
    authTypes: { none: '无认证', bearer: 'Bearer Token', header: '自定义 Header' }
  }),
  methods: {
    choose(key) {
      if (this.config.auth_type === key) return
      this.config.auth_type = key
      this.config.auth_header_name = ''
      this.$emit('input', '')
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.auth-fields {
  display: contents;
}
.form-item .scope-warning {
  color: var(--amber-text);
}
</style>
