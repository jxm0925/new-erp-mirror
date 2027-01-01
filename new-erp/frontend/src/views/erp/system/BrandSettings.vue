<template>
  <settings-panel title="基础与品牌配置" group="基础与登录"
    description="设置系统名称、总装看板简称、公司显示名与业务图片域名。"
    :dirty="dirty" :can-manage="canManage" :loading="loading" :saving="saving"
    :conflict="conflict" :error="error" @reload="reload" @save="save">
    <el-form v-if="form" :model="form" label-position="top" size="small" class="settings-grid profile"
      :disabled="busy || !canManage" @submit.native.prevent>
      <section class="settings-card">
        <h3 class="settings-section">品牌身份</h3>
        <el-form-item label="系统名称" required>
          <el-input v-model.trim="form.system_name" maxlength="60" placeholder="浏览器标题及登录页名称" />
        </el-form-item>
        <el-form-item label="系统简称" required>
          <el-input v-model.trim="form.short_name" maxlength="16" placeholder="总装屏标识" />
        </el-form-item>
        <el-form-item label="公司显示名" required>
          <el-input v-model.trim="form.company_name" maxlength="160" placeholder="经营驾驶舱和日报导出使用的名称" />
        </el-form-item>
      </section>
      <section class="settings-card media">
        <h3 class="settings-section">媒体访问域名</h3>
        <el-form-item label="媒体基础域名">
          <el-input v-model.trim="form.media_domain" maxlength="255" clearable placeholder="如 media.example.com" />
          <div class="settings-hint">使用相对路径的图片会自动拼接此域名。</div>
        </el-form-item>
        <el-form-item label="旧媒体域名（兼容历史）">
          <el-input v-model.trim="form.legacy_media_host" maxlength="255" clearable placeholder="如 files.example.com" />
        </el-form-item>
        <div class="sidebar-preview">
          <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true">
            <polygon points="12,1 22,7 12,13 2,7" fill="#12d39a" />
            <polygon points="2,7 12,13 12,23 2,17" fill="#00a978" />
            <polygon points="22,7 12,13 12,23 22,17" fill="#008b67" />
          </svg>
          <div>
            <strong>{{ form.system_name || '系统名称' }}</strong>
            <span>侧栏品牌显示效果预览</span>
          </div>
        </div>
      </section>
    </el-form>
  </settings-panel>
</template>

<script>
import SettingsPanel from './SettingsPanel.vue'
import { applyBrand, readBrandSettings, saveBrandSettings } from '@/utils/brandConfig'

export default {
  name: 'BrandSettings',
  components: { SettingsPanel },
  data: () => ({
    form: null, versions: {}, original: '', canManage: false,
    loading: false, saving: false, conflict: false, error: ''
  }),
  computed: {
    busy() { return this.loading || this.saving },
    dirty() { return !!this.form && JSON.stringify(this.form) !== this.original }
  },
  created() { this.reload() },
  methods: {
    apply(data) {
      this.form = data.values.site_profile
      this.original = JSON.stringify(this.form)
      this.versions = data.versions
      this.canManage = data.can_manage
      this.conflict = false
      this.error = ''
      applyBrand(this.form)
    },
    async reload() {
      if (this.busy) return
      if (this.dirty) {
        try { await this.$confirm('重新读取将放弃未保存的品牌修改，是否继续？', '重新读取') } catch { return }
      }
      this.loading = true
      try {
        const { data } = await readBrandSettings()
        this.apply(data.data)
      } catch (error) {
        this.error = error.userMessage || '读取品牌配置失败，请重新读取'
        this.canManage = false
      } finally {
        this.loading = false
      }
    },
    async save() {
      if (!this.canManage || this.busy || this.conflict) return
      if (!this.dirty) return this.$message.info('品牌配置未修改')
      if (!this.form.system_name || !this.form.short_name || !this.form.company_name) {
        return this.$message.warning('请填写系统名称、简称和公司显示名')
      }
      this.saving = true
      try {
        const { data } = await saveBrandSettings({ values: { site_profile: this.form }, versions: this.versions })
        this.apply(data.data)
        this.$message.success('品牌配置已保存')
      } catch (error) {
        this.conflict = error.response?.status === 409
        if (error.response?.status === 403) this.canManage = false
        this.error = this.conflict ? '配置已由他人修改，请核对草稿后重新读取。' : error.userMessage || '保存失败，请重新读取核对'
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.profile .el-form-item {
  min-width: 0;
  margin-bottom: 12px;
}
.profile .el-form-item:last-child {
  margin-bottom: 0;
}
.profile ::v-deep .el-form-item__label {
  color: #475569;
  line-height: 22px;
  padding-bottom: 4px;
}
.media {
  display: flex;
  flex-direction: column;
}
.media .settings-hint {
  margin-top: 5px;
}
.sidebar-preview {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: auto;
  min-width: 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: linear-gradient(180deg, #071928, #0b2236);
  color: #fff;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.sidebar-preview svg {
  flex-shrink: 0;
}
.sidebar-preview > div {
  min-width: 0;
}
.sidebar-preview span {
  display: block;
  color: #94a3b8;
  font-size: 12px;
}
</style>
