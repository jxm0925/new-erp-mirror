import { getAftersalesRules } from '@/api/erp/aftersalesRules'

const dictionaries = {
  issue_type: 'issue_types',
  warranty_status: 'warranty_statuses',
  responsibility: 'responsibilities',
  return_method: 'return_methods',
  freight_payer: 'freight_payers',
  package_method: 'package_methods'
}

const actionLabels = { refund: '退货退款', exchange: '换货', reship: '补发', compensation: '赔付记录', record: '仅记录' }

export default {
  data: () => ({ aftersalesRules: {}, aftersalesActionLabels: actionLabels }),
  computed: {
    aftersalesDictionaries() {
      const result = {}
      for (const [field, key] of Object.entries(dictionaries)) {
        result[field] = (this.aftersalesRules[key] || []).map(option => option.enabled
          ? option
          : { ...option, label: option.label + '（已停用）' })
      }
      return result
    }
  },
  methods: {
    // 订单和客户资料也会挂载售后组件。仅在有权查看对应记录或打开表单时读取业务规则。
    async refreshAftersalesRules() {
      const request = getAftersalesRules()
      this.aftersalesRulesRequest = request
      try {
        const { data } = await request
        if (this._isDestroyed || request !== this.aftersalesRulesRequest) return false
        this.aftersalesRules = data.data
        return true
      } catch (error) {
        if (!this._isDestroyed && request === this.aftersalesRulesRequest) {
          this.$message.error(error.userMessage || '读取售后规则失败，请重试')
        }
        return false
      }
    },
    // 编辑时保留这张单据的原值，避免停用后回显成编码。筛选直接使用全量字典。
    aftersalesOptions(field, original) {
      return this.aftersalesDictionaries[field].filter(option => option.enabled || option.code === original)
    },
    aftersalesLabel(row, field) {
      const code = row[field]
      const label = field === 'compensation_method'
        ? this.aftersalesRules.compensation_method_labels?.[code]
        : this.aftersalesDictionaries[field].find(option => option.code === code)?.label
      return label || row[field + '_label'] || code || '—'
    },
    aftersalesActionLabel(code) { return actionLabels[code] || code }
  }
}

export const aftersalesUploads = {
  computed: {
    attachmentExtensions() { return this.aftersalesRules.attachment_policy?.allowed_extensions || [] },
    attachmentAccept() { return this.attachmentExtensions.map(ext => '.' + ext).join(',') },
    attachmentHint() {
      if (!this.attachmentAccept) return '未获取附件规则，暂不可上传'
      const types = this.attachmentExtensions.map(ext => {
        if (/^(jpe?g|png|gif|webp|bmp)$/.test(ext)) return '图片'
        if (/^(mp4|mov|avi|webm|mpe?g|wmv|mkv)$/.test(ext)) return '视频'
        if (/^(docx?|xlsx?)$/.test(ext)) return 'Office'
        return ext.toUpperCase()
      })
      return `支持${[...new Set(types)].join('、')}，单个文件不超过 ${this.aftersalesRules.attachment_policy.max_size_mb} MB`
    }
  },
  methods: {
    checkAftersalesFile(file) {
      const ext = file.name.match(/\.([^.]+)$/)?.[1].toLowerCase()
      if (!this.attachmentExtensions.includes(ext)) {
        this.$message.warning('不支持该文件格式。' + this.attachmentHint)
        return false
      }
      if (!file.size || file.size > this.aftersalesRules.attachment_policy.max_size_mb * 1024 * 1024) {
        this.$message.warning(!file.size ? '不能上传空文件' : this.attachmentHint)
        return false
      }
      return true
    }
  }
}
