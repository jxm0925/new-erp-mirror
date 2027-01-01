<template>
  <el-dialog
    :visible="true" :title="'统一员工档案 · ' + person.user_name" width="780px" custom-class="att-dialog"
    append-to-body :lock-scroll="false" :close-on-click-modal="false"
    :close-on-press-escape="!saving" :show-close="!saving" @close="$emit('close')"
  >
    <div v-if="!detail" v-loading="loading" class="profile-state">
      <div v-if="failure" class="att-warning" role="alert">
        {{ failure }} <el-button type="text" @click="load">重新读取</el-button>
      </div>
    </div>
    <div v-else class="profile">
      <section class="att-card linked">
        <div class="att-toolbar section-title">
          <h4>基础账号与组织</h4><span class="att-chip is-muted">管理员管理同步</span>
        </div>
        <div class="facts">
          <div><span class="att-muted">登录账号</span><strong>{{ detail.account.username }}</strong></div>
          <div><span class="att-muted">姓名 / 部门</span><strong>{{ detail.account.user_name }} · {{ detail.account.department_name || '未分配部门' }}</strong></div>
          <div><span class="att-muted">账号状态</span><strong>{{ accountState }}</strong></div>
        </div>
      </section>
      <section class="att-card linked">
        <div class="att-toolbar section-title">
          <h4>钉钉与考勤档案</h4><span class="att-chip rest">{{ detail.attendance.rest_label || '作息待确认' }}</span>
        </div>
        <div class="facts">
          <div><span class="att-muted">钉钉考勤组</span><strong>{{ detail.attendance.dingtalk_group_name || '—' }}</strong></div>
          <div><span class="att-muted">打卡要求</span><strong>{{ attendanceStatus }}</strong></div>
          <div><span class="att-muted">当前补休余额</span><strong class="balance">{{ detail.attendance.comp_balance }} 天</strong></div>
        </div>
      </section>
      <section class="att-card">
        <div class="att-toolbar section-title">
          <h4>人事与年假档案</h4><span class="att-chip" :class="{ 'is-muted': !canManage }">{{ canManage ? '可编辑' : '只读' }}</span>
        </div>
        <div class="profile-form">
          <label for="annual-hire-date">入职日期</label>
          <el-date-picker id="annual-hire-date" v-model="form.hire_date" type="date" value-format="yyyy-MM-dd"
            popper-class="att-popper" placeholder="待补录" size="small" :disabled="basisLocked" />
          <label for="annual-social-months">累计社保月数</label>
          <div>
            <div class="att-toolbar">
              <el-input id="annual-social-months" v-model.trim="form.months" size="small" inputmode="numeric" clearable
                placeholder="留空为待补录" :disabled="basisLocked">
                <template slot="append">个月</template>
              </el-input>
              <span v-if="!validMonths" class="att-chip is-warn">请填写 0 至 720 的整数</span>
              <span v-else-if="form.months === ''" class="att-chip is-warn">待补社保</span>
              <span v-else-if="Number(form.months) === 0" class="att-chip is-muted">已核定 0 个月</span>
              <span v-if="basisChanged" class="att-muted">保存后按年假规则重新核算工龄</span>
              <span v-else-if="!detail.annual_leave.social_missing" class="att-muted">
                当前工龄 {{ detail.annual_leave.work_years }} 年 · 法定年假 {{ detail.annual_leave.statutory_days }} 天
              </span>
            </div>
          </div>
          <label for="annual-social-date">核定基准日</label>
          <el-date-picker id="annual-social-date" v-model="form.social_security_as_of" type="date" value-format="yyyy-MM-dd"
            popper-class="att-popper" placeholder="待补录" size="small" :disabled="basisLocked" />
          <span>社保缴费截图</span>
          <div>
            <div class="att-toolbar">
              <span class="att-chip" :class="{ 'is-warn': !pending && !hr.has_proof }">
                {{ pending ? '已选新截图，保存后生效' : hr.has_proof ? '已上传归档' : '待补传' }}
              </span>
              <template v-if="canManage">
                <input ref="file" hidden type="file" accept=".jpg,.jpeg,.png,.webp" @change="selectProof">
                <el-button class="att-soft" size="small" icon="el-icon-upload2" :disabled="saving || downloading || stale"
                  @click="$refs.file.click()">{{ pending || hr.has_proof ? '更换截图' : '上传社保截图' }}</el-button>
                <el-button v-if="pending" type="text" size="small" :disabled="saving" @click="restoreProof">取消更换</el-button>
              </template>
              <el-button v-if="hr.has_proof && !pending" type="text" icon="el-icon-download" size="small"
                :disabled="saving" :loading="downloading" @click="download">下载</el-button>
            </div>
            <div v-if="canManage" class="att-muted">支持 JPG、PNG、WebP，单张不超过 10 MB。</div>
            <div v-if="proofError" class="att-warning" role="alert">
              {{ proofError }}
              <el-button v-if="hr.has_proof && !pending" type="text" @click="restoreProof">重新读取</el-button>
            </div>
            <div v-if="previewLoading || previewUrl" v-loading="previewLoading" class="proof">
              <img v-if="previewUrl" :src="previewUrl" alt="社保缴费截图" @error="invalidPreview">
            </div>
          </div>
          <label for="annual-hr-remark">人事备注</label>
          <el-input id="annual-hr-remark" v-model="form.hr_remark" type="textarea" :rows="2" maxlength="500"
            show-word-limit :disabled="!canManage || saving || stale" placeholder="选填，可注明特殊工龄依据" />
        </div>
        <div v-if="settled" class="att-muted settled">已办理离职结算，年假核算依据已锁定。</div>
      </section>
      <div v-if="failure" class="att-warning" role="alert">{{ failure }}</div>
    </div>
    <template slot="footer">
      <el-button size="small" :disabled="saving" @click="$emit('close')">{{ canManage ? '取消' : '关闭' }}</el-button>
      <el-button v-if="canManage" size="small" type="success" :loading="saving" :disabled="!canSave" @click="save">
        保存档案
      </el-button>
    </template>
  </el-dialog>
</template>

<script>
import {
  fetchEmployeeHrProofBlob, getEmployeeHrProfile, saveEmployeeHrProfile, uploadEmployeeHrProof
} from '@/api/erp/attendance'

const proofTypes = ['image/jpeg', 'image/png', 'image/webp']

export default {
  name: 'AttendanceEmployeeProfileDialog',
  props: {
    person: { type: Object, required: true },
    year: { type: Number, required: true },
    canManage: Boolean
  },
  data() {
    return {
      detail: null, form: {}, loading: false, saving: false, failure: '', stale: false,
      pending: null, previewUrl: '', proofError: '', previewLoading: false, downloading: false, proofSerial: 0
    }
  },
  computed: {
    hr() {
      return this.detail.hr_profile
    },
    accountState() {
      const status = this.detail.account.status
      return { normal: '正常启用', active: '正常启用', hidden: '已停用' }[status] || status || '—'
    },
    attendanceStatus() {
      const { binding, dingtalk_profile: profile } = this.detail.attendance
      if (!binding?.dingtalk_userid) return '未绑定钉钉'
      if (!profile) return '已绑定 · 待同步'
      return profile.is_exempt ? '免打卡 · 已绑定钉钉' : '正常打卡 · 已绑定钉钉'
    },
    settled() {
      return this.person.resign_completed || this.detail.annual_leave.resign_completed
    },
    basisLocked() {
      return !this.canManage || this.saving || this.stale || this.settled
    },
    validMonths() {
      return this.form.months === '' || (/^\d+$/.test(this.form.months) && Number(this.form.months) <= 720)
    },
    changes() {
      // 空值表示待补录。数字输入控件可能将 null 转成 0，使用字符串保留两种不同事实。
      const data = {
        hire_date: this.form.hire_date || null,
        social_security_months: this.form.months === '' ? null : Number(this.form.months),
        social_security_as_of: this.form.social_security_as_of || null,
        hr_remark: this.form.hr_remark.trim() || null
      }
      return Object.fromEntries(Object.entries(data).filter(([key, value]) => value !== this.hr[key]))
    },
    basisChanged() {
      return Object.keys(this.changes).some(key => key !== 'hr_remark')
    },
    canSave() {
      return this.canManage && !!this.detail && this.validMonths && !this.stale && !this.saving && !this.downloading &&
        !(this.pending && this.proofError) && (!!this.pending || Object.keys(this.changes).length > 0)
    }
  },
  created() {
    this.load()
  },
  beforeDestroy() {
    this.clearPreview()
    this.clearDownload()
  },
  methods: {
    async load() {
      if (this.loading) return
      this.loading = true
      this.failure = ''
      try {
        const detail = await getEmployeeHrProfile(this.person.user_legacy_id)
        if (this._isDestroyed) return
        this.detail = detail
        const { hire_date, social_security_as_of, social_security_months, hr_remark } = this.hr
        this.form = { hire_date, social_security_as_of, months: String(social_security_months ?? ''), hr_remark: hr_remark || '' }
        this.restoreProof()
      } catch (error) {
        this.failure = error.userMessage
      } finally {
        this.loading = false
      }
    },
    clearPreview() {
      // 关闭弹窗或更换文件后，旧请求不得再创建 URL 或把旧截图覆盖到新选择上。
      this.proofSerial++
      if (this.previewUrl) URL.revokeObjectURL(this.previewUrl)
      this.previewUrl = ''
      this.previewLoading = false
      this.proofError = ''
    },
    async restoreProof() {
      this.clearPreview()
      this.pending = null
      if (!this.hr.has_proof) return
      const serial = this.proofSerial
      this.previewLoading = true
      try {
        const blob = await fetchEmployeeHrProofBlob(this.person.user_legacy_id)
        if (serial !== this.proofSerial) return
        if (!proofTypes.includes(blob.type)) return this.invalidPreview()
        this.previewUrl = URL.createObjectURL(blob)
      } catch (error) {
        if (serial === this.proofSerial) this.proofError = error.userMessage || '截图读取失败。'
      } finally {
        if (serial === this.proofSerial) this.previewLoading = false
      }
    },
    invalidPreview() {
      this.clearPreview()
      this.proofError = '无法预览该截图，请核对图片内容。'
    },
    selectProof(event) {
      const file = event.target.files[0]
      event.target.value = ''
      if (!file || !this.canManage || this.saving) return
      if (!proofTypes.includes(file.type) || !/\.(jpe?g|png|webp)$/i.test(file.name) || !file.size || file.size > 10 * 1024 * 1024) {
        return this.$message.warning('请选择不超过 10 MB 的 JPG、PNG 或 WebP 图片')
      }
      this.clearPreview()
      this.pending = file
      this.previewUrl = URL.createObjectURL(file)
    },
    clearDownload() {
      clearTimeout(this.downloadTimer)
      if (this.downloadUrl) URL.revokeObjectURL(this.downloadUrl)
      this.downloadUrl = ''
    },
    async download() {
      if (!this.hr.has_proof || this.downloading || this.saving) return
      this.downloading = true
      try {
        const blob = await fetchEmployeeHrProofBlob(this.person.user_legacy_id, true)
        if (this._isDestroyed) return
        this.clearDownload()
        const anchor = document.createElement('a')
        this.downloadUrl = URL.createObjectURL(blob)
        anchor.href = this.downloadUrl
        anchor.download = this.hr.social_security_proof_name || '社保缴费截图'
        document.body.appendChild(anchor)
        try {
          anchor.click()
        } finally {
          anchor.remove()
          this.downloadTimer = setTimeout(this.clearDownload, 1000)
        }
      } catch (error) {
        if (!this._isDestroyed) this.$message.error(error.userMessage || '截图下载失败')
      } finally {
        this.downloading = false
      }
    },
    async save() {
      if (!this.canSave) return
      if (this.form.hire_date && this.hr.resign_date && this.form.hire_date > this.hr.resign_date) {
        return this.$message.warning('入职日期不能晚于离职日期')
      }
      this.saving = true
      this.failure = ''
      let savedFields = false
      try {
        const id = this.person.user_legacy_id
        // 截图与人事字段使用独立写接口。先校验档案版号，字段已保存而截图失败时只重传截图。
        if (Object.keys(this.changes).length) {
          this.detail = await saveEmployeeHrProfile(id, { expected_version: this.detail.business_version, ...this.changes })
          savedFields = true
        }
        if (this._isDestroyed) return
        if (this.pending && !this.canManage) {
          this.failure = '管理权限已变更，已保存档案字段，截图尚未上传。'
          this.$emit('saved')
          return
        }
        if (this.pending) await uploadEmployeeHrProof(id, this.pending)
        if (this._isDestroyed) return
        this.$message.success('已保存 ' + this.person.user_name + ' 的员工档案')
        this.$emit('saved')
        this.$emit('close')
      } catch (error) {
        const uncertain = !error.response || error.response.status >= 500
        // 上传没有幂等请求号。结果未知或发生并发冲突时先核对最新档案，避免重复覆盖凭证。
        this.stale = uncertain || error.response.status === 409
        this.failure = (savedFields ? '档案字段已保存。' : '') +
          (uncertain ? '暂时无法确认本次操作结果。' : error.userMessage) +
          (this.stale ? '请重新打开档案核对。' : '')
        if (savedFields) this.$emit('saved')
        else if (uncertain) this.$emit('uncertain')
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.profile-state {
  min-height: 140px;
}

.profile {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
}

.linked {
  background: #f8fafc;
}

.section-title {
  justify-content: space-between;
  margin-bottom: 10px;
}

h4 {
  margin: 0;
  font-size: 13px;
}

.facts {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px 12px;
}

.facts strong {
  display: block;
  font-weight: 600;
}

.rest,
.balance {
  color: #0f766e;
}

.rest {
  background: #f0fdfa;
  border-color: #99f6e4;
}

.profile-form {
  display: grid;
  grid-template-columns: 115px minmax(0, 1fr);
  align-items: center;
  gap: 10px 12px;
}

.profile-form > label,
.profile-form > span {
  color: #475569;
  font-size: 12px;
  font-weight: 600;
}

.profile-form .el-input {
  width: 190px;
  max-width: 100%;
}

.proof {
  display: flex;
  justify-content: center;
  min-height: 86px;
  margin-top: 8px;
  background: #f8fafc;
  border-radius: 8px;
}

.proof img {
  max-width: 100%;
  max-height: 40vh;
  object-fit: contain;
}

.att-warning,
.settled {
  margin-top: 8px;
}

@media (max-width: 780px) {
  .facts,
  .profile-form {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }

  .profile-form .el-input {
    width: 100%;
  }

  .facts > div {
    display: grid;
    grid-template-columns: 35% minmax(0, 1fr);
    gap: 6px;
  }
}
</style>
