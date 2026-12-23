<template>
  <el-dialog :visible="true" append-to-body :lock-scroll="false" :close-on-click-modal="false"
    class="pr-overlay" custom-class="pr-dialog pr-preview" width="960px" @close="$emit('close')">
    <div slot="title" class="preview-title">{{ name }}</div>
    <iframe v-if="pdf" :src="url" :title="name"></iframe>
    <div v-else class="image-stage" :style="{ width: zoom + '%', '--scale': zoom / 100 }">
      <img :src="url" :alt="name">
    </div>
    <div slot="footer" class="preview-controls">
      <template v-if="!pdf">
        <el-button icon="el-icon-zoom-out" aria-label="缩小" :disabled="zoom <= 50" @click="zoom -= 25" />
        <el-button @click="zoom = 100">{{ zoom }}%</el-button>
        <el-button icon="el-icon-zoom-in" aria-label="放大" :disabled="zoom >= 400" @click="zoom += 25" />
      </template>
      <el-button @click="$emit('close')">关闭</el-button>
      <el-button type="success" icon="el-icon-download" :loading="downloading" @click="$emit('download')">下载原文件</el-button>
    </div>
  </el-dialog>
</template>

<script>
export default {
  name: 'PaymentAttachmentPreviewDialog',
  props: {
    name: String, url: { type: String, required: true }, pdf: Boolean, downloading: Boolean
  },
  data: () => ({ zoom: 100 })
}
</script>

<style scoped>
.preview-title {
  font-size: 16px;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.preview-controls {
  display: flex;
  justify-content: center;
  gap: 8px;
  flex-wrap: wrap;
}
.image-stage {
  margin: auto;
}
.image-stage img {
  display: block;
  width: 100%;
  max-height: calc((85vh - 180px) * var(--scale));
  object-fit: contain;
}
iframe {
  display: block;
  width: 100%;
  height: 62vh;
  border: 0;
}
</style>
