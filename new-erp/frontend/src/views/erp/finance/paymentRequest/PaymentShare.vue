<template>
  <div class="smart-parse">
    <div class="paste-inputs">
      <el-input type="textarea" :rows="3" :value="value.token" maxlength="4000"
        placeholder="直接把拼多多、淘宝、1688、京东、支付宝复制出来的整段代付文案粘贴到这里..."
        @input="parse" />
      <div :class="{ 'paste-fields': $slots.default }">
        <slot />
        <div class="pr-field">
          <label>提取出的链接（用于生码）<b v-if="channel === 'link'">*</b></label>
          <el-input :value="value.url" maxlength="4096" placeholder="自动提取 https://..."
            @input="$emit('input', { ...value, url: $event.trim() })" />
        </div>
      </div>
    </div>
    <div class="preview">
      <div>
        <img v-if="image" :src="image" alt="付款二维码" />
        <span v-else-if="error">{{ error }}</span>
        <span v-else>粘贴含链接文本后<br />在此实时预览二维码</span>
      </div>
      <strong>{{ image ? '已生成高清付款二维码' : '出纳扫码即付' }}</strong>
    </div>
  </div>
</template>

<script>
import { isPaymentUrl, makeQr, parseShare } from './share'

export default {
  name: 'PaymentShare',
  props: {
    channel: { type: String, required: true },
    value: { type: Object, required: true }
  },
  data() {
    return { image: '', error: '' }
  },
  watch: {
    'value.url': {
      immediate: true,
      async handler(url) {
        this.image = ''
        this.error = ''
        if (!url) return
        if (!isPaymentUrl(url)) {
          this.error = '请核对代付链接'
          return
        }
        try {
          const image = await makeQr(url)
          // 连续粘贴时，较早的生成结果不能覆盖最新的付款码。
          if (url === this.value.url) this.image = image
        } catch {
          if (url === this.value.url) this.error = '链接无法生成二维码，请核对或更换短链'
        }
      }
    }
  },
  methods: {
    parse(token) {
      const { url, platform, amount } = parseShare(token)
      this.$emit('input', { url, token })
      this.$emit('platform', platform)
      this.$emit('amount', amount)
    }
  }
}
</script>

<style scoped>
.smart-parse {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 10px;
  padding: 14px;
  display: grid;
  grid-template-columns: minmax(0, 1fr) 168px;
  gap: 14px;
  align-items: start;
}
.paste-inputs {
  display: grid;
  min-width: 0;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}
.paste-fields {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}
.pr-field b {
  color: #ef4444;
}
.preview {
  min-width: 0;
  max-width: 100%;
  background: #fff;
  border: 1.5px solid #bbf7d0;
  border-radius: 12px;
  padding: 10px;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  box-shadow: 0 4px 14px rgba(0, 139, 75, .08);
  color: #008b4b;
  font-size: 11.5px;
  text-align: center;
}
.preview div {
  display: grid;
  place-items: center;
  width: 140px;
  max-width: 100%;
  aspect-ratio: 1;
  color: #94a3b8;
}
.preview img {
  display: block;
  width: 100%;
}
@container pr-dialog (max-width: 940px) {
  .pr-dialog .paste-fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .pr-dialog .paste-fields > :last-child {
    grid-column: 1 / -1;
  }
}
@container pr-dialog (max-width: 780px) {
  .pr-dialog .smart-parse, .pr-dialog .paste-fields {
    grid-template-columns: minmax(0, 1fr);
  }
  .pr-dialog .smart-parse {
    padding: 10px;
  }
  .pr-dialog .preview {
    justify-self: center;
  }
}
</style>
