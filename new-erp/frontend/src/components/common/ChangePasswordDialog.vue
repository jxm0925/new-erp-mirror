<template>
  <el-dialog
    title="修改密码"
    :visible="true"
    width="min(440px, 92vw)"
    append-to-body
    :close-on-click-modal="false"
    :close-on-press-escape="!saving"
    :show-close="!saving"
    @close="$emit('close')"
  >
    <el-form ref="form" :model="form" :rules="rules" label-width="92px" :disabled="saving" @submit.native.prevent="submit">
      <el-form-item label="当前密码" prop="current_password">
        <el-input v-model="form.current_password" type="password" autocomplete="current-password" show-password />
      </el-form-item>
      <el-form-item label="新密码" prop="password">
        <el-input v-model="form.password" type="password" autocomplete="new-password" placeholder="8 至 128 个字符" show-password />
      </el-form-item>
      <el-form-item label="确认新密码" prop="password_confirmation">
        <el-input v-model="form.password_confirmation" type="password" autocomplete="new-password" show-password @keyup.enter.native="submit" />
      </el-form-item>
      <span>修改后所有设备都需要重新登录。</span>
    </el-form>
    <template slot="footer">
      <el-button :disabled="saving" @click="$emit('close')">取消</el-button>
      <el-button type="success" :loading="saving" @click="submit">确认修改</el-button>
    </template>
  </el-dialog>
</template>

<script>
import { changePassword } from '@/api/erp/auth'

export default {
  name: 'ChangePasswordDialog',
  data() {
    return {
      saving: false,
      form: { current_password: '', password: '', password_confirmation: '' },
      rules: {
        current_password: [{ required: true, message: '请输入当前密码', trigger: 'blur' }],
        password: [{ required: true, min: 8, max: 128, message: '请输入 8 至 128 个字符', trigger: 'blur' }],
        password_confirmation: [{
          validator: (rule, value, done) => done(value && value === this.form.password ? undefined : new Error('两次输入的新密码不一致')),
          trigger: 'blur'
        }]
      }
    }
  },
  methods: {
    submit() {
      this.$refs.form.validate(async valid => {
        if (!valid || this.saving) return
        this.saving = true
        const token = localStorage.getItem('erp_token')
        try {
          const { data } = await changePassword({ ...this.form })
          if (token !== localStorage.getItem('erp_token')) return
          this.$message.success(data.message)
          this.$emit('changed')
        } catch (e) {
          if (token === localStorage.getItem('erp_token')) this.$message.error(e.userMessage || '密码修改失败')
        } finally {
          this.saving = false
        }
      })
    }
  }
}
</script>
