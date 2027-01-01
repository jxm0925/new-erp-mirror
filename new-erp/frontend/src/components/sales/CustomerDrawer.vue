<template>
  <el-dialog
    :visible.sync="innerVisible"
    :show-close="false"
    width="1000px"
    top="5vh"
    append-to-body
    :close-on-click-modal="false"
    custom-class="customer-form-dialog"
    @closed="handleClosed"
  >
    <div class="customer-form-shell">
      <header class="drawer-header">
        <div>
          <small class="drawer-crumb">销售管理 / 客户档案</small>
          <h2>{{ form.id ? '编辑客户' : '新增客户' }}</h2>
        </div>
        <el-button type="text" icon="el-icon-close" class="close-btn" @click="innerVisible = false" />
      </header>

      <div v-loading="loading" class="customer-form-body">
        <el-alert
          :closable="false"
          type="info"
          show-icon
          title="客户资料修改仅影响后续业务；已生成销售订单保留客户、联系人和收货地址快照。"
          class="alert-tip"
        />

        <!-- 智能识别快捷录入 -->
        <section class="form-section smart-recognize-section">
          <div class="form-section-title">
            <h3><i class="el-icon-magic-stick" /> 智能识别快捷回填</h3>
            <span class="section-sub-tip">可粘贴姓名、电话、收件地址快速解析</span>
          </div>
          <el-input
            v-model="rawInputText"
            type="textarea"
            :rows="2"
            placeholder="粘贴姓名、电话、地址（例：张三 13800138000 广东省深圳市南山区高新南道1号），自动识别并拆分填入"
            @input="recognizeInfo"
          />
        </section>

        <!-- 基础资料 -->
        <section class="form-section">
          <h3>基础资料</h3>
          <el-form :model="form" label-width="84px" size="small" class="responsive-form">
            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="客户类型" required>
                  <el-radio-group v-model="form.customer_kind" size="small" class="kind-radio-group">
                    <el-radio-button label="individual">个人</el-radio-button>
                    <el-radio-button label="enterprise">企业</el-radio-button>
                  </el-radio-group>
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="客户状态" required>
                  <el-select v-model="form.status" style="width:100%">
                    <el-option label="启用" value="enabled" />
                    <el-option label="潜在" value="potential" />
                    <el-option label="停用" value="disabled" />
                    <el-option label="黑名单" value="blacklisted" />
                  </el-select>
                </el-form-item>
              </el-col>
            </el-row>

            <el-form-item :label="form.customer_kind === 'enterprise' ? '企业名称' : '客户名称'" required>
              <el-input
                v-model.trim="form.customer_name"
                :placeholder="form.customer_kind === 'enterprise' ? '请输入企业工商注册全称 / 公司名称' : '请输入客户姓名 / 买家名称'"
                clearable
              />
            </el-form-item>

            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="客户编码">
                  <el-input v-model.trim="form.customer_code" disabled class="erp-system-number" placeholder="自动生成客户编码" />
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="客户简称">
                  <el-input v-model.trim="form.customer_short_name" placeholder="选填，如品牌名或简写" clearable />
                </el-form-item>
              </el-col>
            </el-row>

            <el-row v-if="form.customer_kind === 'enterprise'" :gutter="14">
              <el-col :xs="24" :sm="24">
                <el-form-item label="信用代码">
                  <el-input v-model.trim="form.credit_code" maxlength="40" placeholder="统一社会信用代码，选填；填写后用于查重，不能与其他客户重复" clearable />
                </el-form-item>
              </el-col>
            </el-row>

            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="负责销售">
                  <el-input :value="ownerText" disabled />
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="首次来源">
                  <el-input :value="form.first_source || '—'" disabled />
                </el-form-item>
              </el-col>
            </el-row>

            <el-form-item label="备注">
              <el-input v-model.trim="form.remark" type="textarea" :rows="2" maxlength="300" show-word-limit placeholder="客户合作注意事项或备注" />
            </el-form-item>
          </el-form>
        </section>

        <!-- 经营画像：除客户类型和名称外均可留空，未填写按“未填写”统计 -->
        <section class="form-section">
          <div class="form-section-title">
            <h3><i class="el-icon-data-analysis" /> 经营画像</h3>
            <span class="section-sub-tip">均可留空，未填写的资料按“未填写”统计</span>
          </div>
          <el-form :model="form" label-width="84px" size="small" class="responsive-form">
            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="客户等级">
                  <el-select v-model="form.customer_grade" filterable allow-create clearable placeholder="未填写" style="width:100%">
                    <el-option v-for="item in profileOptions.customer_grade" :key="item" :label="item" :value="item" />
                  </el-select>
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="行业">
                  <el-select v-model="form.industry" filterable allow-create clearable placeholder="未填写" style="width:100%">
                    <el-option v-for="item in profileOptions.industry" :key="item" :label="item" :value="item" />
                  </el-select>
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="年采购力">
                  <el-select v-model="form.purchasing_power" clearable placeholder="未填写" style="width:100%">
                    <el-option v-for="item in profileOptions.purchasing_power" :key="item" :label="item" :value="item" />
                  </el-select>
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="业务线">
                  <el-select v-model="form.business_lines" multiple filterable placeholder="未填写，可多选" style="width:100%">
                    <el-option v-for="item in businessLineOptions" :key="item" :label="item" :value="item" />
                  </el-select>
                </el-form-item>
              </el-col>
            </el-row>
            <el-form-item label="公司背景">
              <el-input v-model.trim="form.company_background" type="textarea" :rows="2" maxlength="5000" placeholder="未填写" />
            </el-form-item>
          </el-form>
        </section>

        <!-- 联系人资料 -->
        <section class="form-section">
          <div class="form-section-title">
            <h3><i class="el-icon-user" /> 联系人</h3>
            <el-button size="mini" type="success" plain icon="el-icon-plus" @click="addContact">新增联系人</el-button>
          </div>
          <div v-if="!form.contacts.length" class="form-blank">
            <span>暂未添加联系人，点击上方按钮新增联系人</span>
          </div>
          <article v-for="(contact, index) in form.contacts" :key="contact.localId" class="sub-form">
            <header>
              <b>联系人 {{ index + 1 }} <span v-if="contact.is_default" class="badge-default">默认</span></b>
              <div>
                <el-checkbox v-model="contact.is_default" @change="handleContactDefaultChange(index)">设为默认</el-checkbox>
                <el-button type="text" class="danger-link" @click="removeContact(index)">删除</el-button>
              </div>
            </header>
            <el-row :gutter="12">
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.contact_name" size="small" placeholder="姓名（必填）" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.position" size="small" placeholder="身份（决策人 / 采购人等，选填）" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.mobile" size="small" placeholder="手机号码" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.phone" size="small" placeholder="联系方式2（电话 / 微信 / 邮箱）" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.wechat" size="small" placeholder="微信号" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="contact.email" size="small" placeholder="电子邮箱" />
              </el-col>
            </el-row>
          </article>
        </section>

        <!-- 收货地址资料 -->
        <section class="form-section">
          <div class="form-section-title">
            <h3><i class="el-icon-location-outline" /> 收货地址</h3>
            <el-button size="mini" type="success" plain icon="el-icon-plus" @click="addAddress">新增地址</el-button>
          </div>
          <div v-if="!form.addresses.length" class="form-blank">
            <span>暂未添加收货地址，点击上方按钮新增收货地址</span>
          </div>
          <article v-for="(address, index) in form.addresses" :key="address.localId" class="sub-form">
            <header>
              <b>收货地址 {{ index + 1 }} <span v-if="address.is_default" class="badge-default">默认</span></b>
              <div>
                <el-checkbox v-model="address.is_default" @change="handleAddressDefaultChange(index)">设为默认</el-checkbox>
                <el-button type="text" class="danger-link" @click="removeAddress(index)">删除</el-button>
              </div>
            </header>
            <el-row :gutter="12">
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="address.receiver_name" size="small" placeholder="收货人姓名（必填）" />
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-input v-model.trim="address.receiver_phone" size="small" placeholder="收货电话" />
              </el-col>
              <el-col :xs="24" :sm="24">
                <CustomerRegionSelect
                  v-model="address.region_id"
                  :disabled="saving"
                  :legacy-label="[address.country, address.province, address.city, address.district].filter(Boolean).join(' / ')"
                  @path-change="regionChanged(address, $event)"
                />
              </el-col>
              <el-col :xs="24" :sm="24">
                <el-input v-model.trim="address.detail_address" size="small" maxlength="500" placeholder="街道、门牌号等（选填，不含省市区）" @input="discardRecognizedAddress(address)" />
              </el-col>
            </el-row>
          </article>
        </section>

        <!-- 开票资料：销售申请开票时自动带出 -->
        <section class="form-section">
          <div class="form-section-title">
            <h3><i class="el-icon-tickets" /> 开票资料</h3>
            <span class="section-sub-tip">选填，订单里申请开票时自动带出</span>
          </div>
          <el-form label-position="top" size="small">
            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="默认发票类型">
                  <el-radio-group v-model="form.invoice_type"><el-radio label="vat_normal">普票</el-radio><el-radio label="vat_special">专票</el-radio></el-radio-group>
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="收票邮箱">
                  <el-input v-model.trim="form.invoice_email" maxlength="160" placeholder="电子发票发送邮箱" clearable />
                </el-form-item>
              </el-col>
            </el-row>
            <el-row :gutter="14">
              <el-col :xs="24" :sm="12">
                <el-form-item label="发票抬头">
                  <el-input v-model.trim="form.invoice_title" maxlength="200" placeholder="不填默认用客户名称" clearable />
                </el-form-item>
              </el-col>
              <el-col :xs="24" :sm="12">
                <el-form-item label="纳税人识别号">
                  <el-input v-model.trim="form.invoice_tax_no" maxlength="60" placeholder="统一社会信用代码" clearable />
                </el-form-item>
              </el-col>
            </el-row>
            <el-form-item label="地址、电话">
              <el-input v-model.trim="form.invoice_address_phone" maxlength="300" placeholder="专票必填，如：上海市XX路1号 021-12345678" clearable />
            </el-form-item>
            <el-form-item label="开户行及账号">
              <el-input v-model.trim="form.invoice_bank_account" maxlength="300" placeholder="专票必填，如：工商银行XX支行 6222 0000 0000" clearable />
            </el-form-item>
          </el-form>
        </section>
      </div>

      <footer class="drawer-footer">
        <el-button size="small" @click="innerVisible = false">取消</el-button>
        <el-button size="small" type="success" :loading="saving" :disabled="loading || (!form.id && !numberReservation)" @click="save">
          {{ submitButtonText }}
        </el-button>
      </footer>
    </div>
    <el-dialog title="查重结果" :visible.sync="duplicate.visible" width="860px" append-to-body custom-class="customer-duplicate-dialog">
      <el-alert :closable="false" :type="duplicate.requiresConfirmation ? 'warning' : 'error'" show-icon :title="duplicate.message" />
      <el-table :data="duplicate.rows" size="small" class="duplicate-table">
        <el-table-column label="疑似客户" min-width="200">
          <template slot-scope="{row}">
            <b>{{ row.visible ? row.customer_name : '其他部门客户' }}</b>
            <small class="cell-sub">{{ row.visible ? row.customer_code + ' · ' + (row.customer_kind === 'enterprise' ? '企业' : '个人') : '详情无权查看' }}</small>
          </template>
        </el-table-column>
        <el-table-column label="匹配依据" min-width="150">
          <template slot-scope="{row}"><el-tag v-for="label in row.reason_labels" :key="label" size="mini" type="warning" class="reason-tag">{{ label }}</el-tag></template>
        </el-table-column>
        <el-table-column label="所属部门 / 负责销售" min-width="150">
          <template slot-scope="{row}">{{ row.owner_department_name || '—' }} / {{ row.visible ? (row.owner_name || '暂无') : '无权查看' }}</template>
        </el-table-column>
        <el-table-column label="操作" width="120">
          <template slot-scope="{row}">
            <el-button v-if="row.visible" type="success" size="mini" :loading="duplicate.picking === row.id" @click="pickDuplicate(row)">是这个客户</el-button>
            <el-button v-else type="text" size="mini" @click="requestDuplicateReview(row)">申请核实</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div v-if="duplicate.requiresConfirmation" class="duplicate-new">
        <b>都不是已有客户</b>
        <el-input v-model.trim="duplicate.reason" type="textarea" :rows="2" maxlength="500" placeholder="请填写新建原因，例如：手机号为家人号码，本人此前未购买" />
      </div>
      <span slot="footer">
        <el-button size="small" @click="duplicate.visible = false">返回修改</el-button>
        <el-button v-if="duplicate.requiresConfirmation" size="small" type="success" :disabled="!duplicate.reason" :loading="saving" @click="confirmNewCustomer">都不是，新建客户</el-button>
      </span>
    </el-dialog>
    <crm-identity-review-dialog v-if="innerVisible" :key="openSession" ref="identityReview" @saved="duplicate.visible = false" />
  </el-dialog>
</template>

<script>
import { createSalesCustomer, getSalesCustomer, updateSalesCustomer } from '@/api/erp/sales'
import { businessLineOptions } from '@/utils/crmProgress'
import { clearCreatePageReservation, reserveForCreatePage } from '@/utils/documentNumberReservation'
import { customerProfileOptions, loadCustomerCatalog } from '@/utils/customerProfileOptions'
import CustomerRegionSelect from './CustomerRegionSelect.vue'
import CrmIdentityReviewDialog from '@/components/crm/CrmIdentityReviewDialog.vue'

const blankContact = () => ({
  localId: `contact-${Date.now()}-${Math.random().toString(16).slice(2)}`,
  contact_name: '',
  position: '',
  mobile: '',
  phone: '',
  email: '',
  wechat: '',
  is_default: false,
  status: 'enabled'
})

const blankAddress = () => ({
  localId: `address-${Date.now()}-${Math.random().toString(16).slice(2)}`,
  receiver_name: '',
  receiver_phone: '',
  country: '',
  region_id: null,
  province: '',
  city: '',
  district: '',
  detail_address: '',
  is_default: false,
  status: 'enabled'
})

const blankForm = (kind = 'individual') => ({
  id: null,
  customer_kind: kind || 'individual',
  customer_code: '',
  customer_name: '',
  customer_short_name: '',
  customer_type: '',
  customer_grade: '',
  industry: '',
  purchasing_power: '',
  business_lines: [],
  credit_code: '',
  company_background: '',
  owner_name: '',
  first_source: '',
  crm_version: null,
  status: 'enabled',
  remark: '',
  invoice_type: 'vat_normal',
  invoice_title: '',
  invoice_tax_no: '',
  invoice_address_phone: '',
  invoice_bank_account: '',
  invoice_email: '',
  contacts: [],
  addresses: []
})

export default {
  name: 'CustomerDrawer',
  components: { CustomerRegionSelect, CrmIdentityReviewDialog },
  props: {
    visible: {
      type: Boolean,
      default: false
    },
    confirmText: {
      type: String,
      default: ''
    }
  },
  data: () => ({
    innerVisible: false,
    loading: false,
    saving: false,
    openSession: 0,
    numberReservation: null,
    rawInputText: '',
    recognizedCustomerName: '',
    recognizedAddress: null,
    regionNames: new WeakMap(),
    duplicate: { visible: false, rows: [], message: '', requiresConfirmation: false, reason: '', picking: null },
    crmCatalog: {},
    form: blankForm()
  }),
  computed: {
    profileOptions() { return this.crmCatalog.customer_profile_options || customerProfileOptions() },
    businessLineOptions() {
      const department = this.form.id ? this.form.owner_department_legacy_id : this.crmCatalog.customer_owner_department_legacy_id
      return businessLineOptions(this.crmCatalog, department || null, this.form.business_lines)
    },
    ownerText() {
      if (this.form.owner_name) return this.form.owner_name
      return this.form.id ? '暂无（首次录入线索或有效订单的销售自动归属）' : '保存后自动归属：销售本人建档即为负责销售'
    },
    submitButtonText() {
      if (this.confirmText) return this.confirmText
      return this.form.id ? '保存修改' : '保存客户'
    }
  },
  watch: {
    visible(val) {
      this.innerVisible = val
    },
    innerVisible(val) {
      if (!val) this.openSession += 1
      this.$emit('update:visible', val)
    }
  },
  methods: {
    async loadOptions(session) {
      try {
        const catalog = await loadCustomerCatalog()
        if (session !== this.openSession || !this.innerVisible) return
        this.crmCatalog = catalog
      } catch {
        if (session === this.openSession && this.innerVisible) this.$message.error('客户属性与业务线选项加载失败，请重新打开客户窗口')
      }
    },
    requestDuplicateReview(row) {
      const contacts = this.form.contacts || []
      const addresses = this.form.addresses || []
      const address = addresses.find(item => item.is_default) || addresses[0] || {}
      const contact = contacts.find(item => item.is_default) || contacts[0] || {}
      this.$refs.identityReview.openRequest({
        purpose: 'duplicate', subject_type: 'customer', subject_id: this.form.id || null, target_customer_id: row.id,
        input_snapshot: {
          customer_kind: this.form.customer_kind, customer_name: this.form.customer_name, credit_code: this.form.credit_code || null,
          phones: contacts.flatMap(item => [item.mobile, item.phone]).filter(Boolean), wechat: contact.wechat || null, email: contact.email || null,
          region_id: address.region_id || this.form.region_id || null, detail_address: address.detail_address || null,
          full_address: address.full_address || [address.province, address.city, address.district, address.detail_address].filter(Boolean).join('') || null
        }, matches: this.duplicate.rows
      })
    },
    // 关闭或重开后，晚到请求不能回填或结束新客户会话。
    openForm(defaultKind = 'individual') {
      this.openSession += 1
      this.form = blankForm(defaultKind)
      this.recognizedAddress = null
      this.crmCatalog = {}
      this.numberReservation = null
      this.rawInputText = ''
      this.recognizedCustomerName = ''
      this.loading = false
      this.saving = false
      this.innerVisible = true
    },
    async openCreate(defaultKind = 'individual') {
      this.openForm(defaultKind)
      const session = this.openSession
      this.loading = true
      try {
        const [reservation] = await Promise.all([reserveForCreatePage('customer', '/sales/customers/create'), this.loadOptions(session)])
        if (session !== this.openSession || !this.innerVisible) return
        this.numberReservation = reservation
        this.form.customer_code = reservation.document_no
      } catch (error) {
        if (session !== this.openSession || !this.innerVisible) return
        this.$message.error(error.userMessage || '客户编码生成失败，请重新打开新增窗口')
      } finally {
        if (session === this.openSession) this.loading = false
      }
    },
    async openEdit(id) {
      this.openForm()
      const session = this.openSession
      this.loading = true
      try {
        const [{ data }] = await Promise.all([getSalesCustomer(id), this.loadOptions(session)])
        if (session !== this.openSession || !this.innerVisible) return
        if (!(data.abilities && data.abilities.edit)) {
          this.innerVisible = false
          return this.$message.warning('无权修改该客户资料')
        }
        this.form = {
          ...blankForm(data.customer_kind || 'individual'),
          ...data,
          customer_kind: data.customer_kind || 'individual',
          // 旧档案的“所属行业”存于 customer_type；新行业为空时带出原值供确认，customer_type 原样保留。
          industry: data.industry || data.customer_type || '',
          business_lines: Array.isArray(data.business_lines) ? data.business_lines : [],
          invoice_type: data.invoice_type || 'vat_normal',
          contacts: (data.contacts || []).filter(item => item.status !== 'disabled').map(item => ({ ...item, localId: `contact-${item.id}` })),
          addresses: (data.addresses || []).filter(item => item.status !== 'disabled').map(item => ({ ...item, localId: `address-${item.id}` }))
        }
      } catch {
        if (session !== this.openSession || !this.innerVisible) return
        this.$message.error('客户档案加载失败')
        this.innerVisible = false
      } finally {
        if (session === this.openSession) this.loading = false
      }
    },
    handleClosed() {
      if (this.innerVisible) return
      this.form = blankForm()
      this.recognizedAddress = null
      this.numberReservation = null
      this.rawInputText = ''
      this.recognizedCustomerName = ''
      this.saving = false
      this.loading = false
      this.$emit('closed')
    },
    addContact() {
      const isFirst = this.form.contacts.length === 0
      const contact = blankContact()
      if (isFirst) contact.is_default = true
      this.form.contacts.push(contact)
    },
    removeContact(index) {
      const removed = this.form.contacts.splice(index, 1)[0]
      if (removed && removed.is_default && this.form.contacts.length > 0) {
        this.form.contacts[0].is_default = true
      }
    },
    handleContactDefaultChange(index) {
      if (this.form.contacts[index].is_default) {
        this.form.contacts.forEach((c, i) => {
          if (i !== index) c.is_default = false
        })
      }
    },
    addAddress() {
      const isFirst = this.form.addresses.length === 0
      const address = blankAddress()
      if (isFirst) address.is_default = true
      this.form.addresses.push(address)
    },
    removeAddress(index) {
      const removed = this.form.addresses.splice(index, 1)[0]
      if (removed && removed.is_default && this.form.addresses.length > 0) {
        this.form.addresses[0].is_default = true
      }
    },
    handleAddressDefaultChange(index) {
      if (this.form.addresses[index].is_default) {
        this.form.addresses.forEach((a, i) => {
          if (i !== index) a.is_default = false
        })
      }
    },
    normalizeDefaults(rows) {
      if (!rows.length) return []
      const selected = rows.find(item => item.is_default) || rows[0]
      return rows.map(({ localId, ...item }) => ({
        ...item,
        is_default: !!selected && localId === selected.localId,
        status: item.status || 'enabled'
      }))
    },
    regionChanged(address, path) {
      this.regionNames.set(address, path.map(item => item.name))
      this.applyRecognizedAddress(address)
    },
    discardRecognizedAddress(address) {
      if (this.recognizedAddress?.row === address) this.recognizedAddress = null
    },
    applyRecognizedAddress(address) {
      if (this.recognizedAddress?.row !== address) return
      // 仅拆除快捷粘贴文本中与所选地区完全相符的前缀。手填街道和历史地址不参与拆分。
      const raw = this.recognizedAddress.text
      const [country, ...region] = this.regionNames.get(address) || []
      let detail = country && raw.startsWith(country) ? raw.slice(country.length).trim() : raw
      for (const name of region) {
        if (!detail.startsWith(name)) {
          detail = raw
          break
        }
        detail = detail.slice(name.length).trim()
      }
      // 只选到国家或省时不能把“中国银行”“山东省立医院”等地名误拆成街道。
      address.detail_address = detail && region.length < 2 ? raw : detail
    },
    recognizeInfo(value) {
      const raw = String(value || '').replace(/[，,]/g, ' ').replace(/\s+/g, ' ').trim()
      if (!raw) return
      const phoneMatch = raw.match(/1[3-9]\d{9}|(?:0\d{2,3}[-\s]?)?\d{7,8}/)
      const phone = phoneMatch ? phoneMatch[0].replace(/\s+/g, '') : ''
      const looksAddress = text => /(省|市|区|县|镇|乡|街道|路|街|号|村|小区|公司|园区|室|栋|单元|楼|座|巷|弄)/.test(text)
      let name = ''
      let address = ''
      if (phoneMatch) {
        const before = raw.slice(0, phoneMatch.index).trim()
        const after = raw.slice(phoneMatch.index + phoneMatch[0].length).trim()
        if (before && after) {
          if (before.length <= 8 && !looksAddress(before)) {
            name = before
            address = after
          } else if (after.length <= 8 && !looksAddress(after)) {
            name = after
            address = before
          } else {
            address = looksAddress(after) ? after : before
            name = (looksAddress(before) ? after : before).split(' ')[0]
          }
        } else {
          const remain = (before || after).trim()
          if (looksAddress(remain)) {
            address = remain
          } else {
            name = remain
          }
        }
      } else if (looksAddress(raw)) {
        address = raw
      } else {
        name = raw
      }

      if (name && (!this.form.customer_name || this.form.customer_name === this.recognizedCustomerName)) {
        this.form.customer_name = name
        this.recognizedCustomerName = name
      }
      if (name || phone) {
        let contact = this.form.contacts[0]
        if (!contact) {
          contact = blankContact()
          contact.is_default = true
          this.form.contacts.push(contact)
        }
        if (name) contact.contact_name = name
        if (phone) contact.mobile = phone
      }
      if (address || name || phone) {
        let addr = this.form.addresses[0]
        if (!addr) {
          addr = blankAddress()
          addr.is_default = true
          this.form.addresses.push(addr)
        }
        if (name) addr.receiver_name = name
        if (phone) addr.receiver_phone = phone
        if (address) {
          this.recognizedAddress = { row: addr, text: address }
          this.applyRecognizedAddress(addr)
        }
      }
    },
    async pickDuplicate(row) {
      this.duplicate.picking = row.id
      try {
        const { data } = await getSalesCustomer(row.id)
        if (data.selectable === false || (data.abilities && data.abilities.select === false)) return this.$message.warning('该客户正在分配，请先通过所属线索接收或领取')
        this.duplicate.visible = false
        this.innerVisible = false
        this.$emit('saved', data)
      } catch (error) {
        this.$message.error((error.response && error.response.data && error.response.data.message) || '客户加载失败')
      } finally {
        this.duplicate.picking = null
      }
    },
    confirmNewCustomer() {
      this.save({ duplicate_confirmed: true, duplicate_reason: this.duplicate.reason })
    },
    async save(extra = {}) {
      if (this.loading || this.saving || !this.innerVisible) return
      if (this.form.id && !(this.form.abilities && this.form.abilities.edit)) return this.$message.warning('无权修改该客户资料')
      if (!this.form.id && !this.numberReservation) return this.$message.warning('请重新打开新增窗口生成客户编码')
      if (!this.form.customer_name) {
        return this.$message.warning(this.form.customer_kind === 'enterprise' ? '请填写企业客户全称' : '请填写客户姓名')
      }
      if (!this.form.status) {
        return this.$message.warning('请选择客户状态')
      }
      if (this.form.contacts.some(item => !item.contact_name)) {
        return this.$message.warning('请填写联系人姓名或删除空白行')
      }
      if (this.form.addresses.some(item => !item.receiver_name || (!item.id && !item.region_id))) {
        return this.$message.warning('请填写收货人并选择收货地区，或删除空白行')
      }

      const session = this.openSession
      const reservation = this.numberReservation
      this.saving = true
      try {
        const fields = { ...this.form }
        ;['owner_name', 'owner_legacy_id', 'owner_department_legacy_id', 'owner_department_name', 'first_source', 'identities', 'collaborators', 'abilities',
          'source_platform', 'platform_buyer_id', 'platform_identity_key', 'legacy_snapshot', 'created_at', 'updated_at'].forEach(key => delete fields[key])
        const payload = {
          ...fields,
          ...(extra && extra.duplicate_confirmed ? extra : {}),
          customer_kind: this.form.customer_kind || 'individual',
          credit_code: this.form.customer_kind === 'enterprise' ? (this.form.credit_code || null) : null,
          contacts: this.normalizeDefaults(this.form.contacts),
          addresses: this.normalizeDefaults(this.form.addresses)
        }
        if (payload.id) delete payload.customer_code
        if (!payload.id) {
          delete payload.crm_version
          payload.reservation_token = reservation.reservation_token
          payload.creation_session_id = reservation.creation_session_id
        }

        const res = this.form.id
          ? await updateSalesCustomer(this.form.id, payload)
          : await createSalesCustomer(payload)

        if (!payload.id) clearCreatePageReservation(reservation)
        if (session !== this.openSession || !this.innerVisible) return
        const savedData = res.data.data
        this.duplicate.visible = false
        this.$message.success(res.data.message || '客户资料已保存')
        this.innerVisible = false
        this.$emit('saved', savedData)
      } catch (error) {
        if (session !== this.openSession || !this.innerVisible) return
        const body = (error.response && error.response.data) || {}
        if (error.response && error.response.status === 422 && Array.isArray(body.duplicates)) {
          this.duplicate = { visible: true, rows: body.duplicates, message: body.message, requiresConfirmation: !!body.requires_confirmation, reason: (extra && extra.duplicate_reason) || '', picking: null }
          return
        }
        const errors = error.response && error.response.data && error.response.data.errors
        this.$message.error(errors ? Object.values(errors)[0][0] : ((error.response && error.response.data && error.response.data.message) || '客户保存失败'))
      } finally {
        if (session === this.openSession) this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.customer-form-shell {
  max-height: 85vh;
  display: grid;
  grid-template-rows: auto 1fr auto;
  background: #f7f8fa;
  min-width: 0;
  box-sizing: border-box;
}
.drawer-header {
  padding: 16px 20px;
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  background: #fff;
  border-bottom: 1px solid #e7ebef;
}
.drawer-crumb {
  color: #89939e;
  font-size: 12px;
}
.drawer-header h2 {
  margin: 3px 0 0;
  font-size: 19px;
  color: #17212b;
  font-weight: 600;
}
.close-btn {
  font-size: 18px;
  color: #9aa4af;
  padding: 4px;
}
.close-btn:hover {
  color: #334155;
}
.customer-form-body {
  overflow-y: auto;
  padding: 14px 18px;
  box-sizing: border-box;
}
.alert-tip {
  margin-bottom: 12px;
}
.form-section {
  margin-bottom: 12px;
  padding: 14px 16px;
  background: #fff;
  border: 1px solid #e7ebef;
  border-radius: 6px;
}
.form-section h3 {
  margin: 0 0 12px;
  font-size: 14px;
  color: #1e293b;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 6px;
}
/* Element 14px 列间距在行两侧各产生 7px 负边距，保留相同的输入框对齐并让行落在表单内。 */
.form-section > .el-form {
  box-sizing: border-box;
  padding-inline: 7px;
  margin-inline: -7px;
  min-width: 0;
}
.form-section-title {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
}
.form-section-title h3 {
  margin: 0;
}
.section-sub-tip {
  font-size: 12px;
  color: #94a3b8;
}
.smart-recognize-section {
  background: #fbfdfe;
  border-color: #d1fae5;
}
.smart-recognize-section h3 {
  color: #047857;
}
.kind-radio-group ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background-color: #00984f;
  border-color: #00984f;
  box-shadow: -1px 0 0 0 #00984f;
}
.form-blank {
  padding: 18px 0;
  text-align: center;
  color: #9aa4af;
  font-size: 12px;
  background: #f8fafc;
  border: 1px dashed #e2e8f0;
  border-radius: 4px;
}
.sub-form {
  margin-top: 10px;
  padding: 12px;
  border: 1px solid #edf0f2;
  border-radius: 6px;
  background: #fcfdfe;
}
.sub-form:hover {
  border-color: #cbd5e1;
}
.sub-form > header {
  margin-bottom: 10px;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.sub-form > header b {
  font-size: 13px;
  color: #334155;
  display: flex;
  align-items: center;
  gap: 6px;
}
.badge-default {
  display: inline-block;
  padding: 1px 5px;
  font-size: 10px;
  font-weight: 500;
  color: #059669;
  background: #d1fae5;
  border-radius: 3px;
}
.sub-form ::v-deep .el-col {
  margin-bottom: 8px;
}
.drawer-footer {
  padding: 12px 18px;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  background: #fff;
  border-top: 1px solid #e7ebef;
}
.drawer-footer .el-button {
  min-width: 80px;
}
.danger-link {
  color: #ef4444 !important;
  margin-left: 10px;
}
.danger-link:hover {
  color: #dc2626 !important;
}

.duplicate-table {
  margin-top: 12px;
}
.reason-tag {
  margin: 0 4px 2px 0;
}
.cell-sub {
  display: block;
  color: #64748b;
  font-size: 12px;
}
.muted {
  color: #94a3b8;
}
.duplicate-new {
  margin-top: 14px;
  display: grid;
  gap: 8px;
}
@media (max-width: 768px) {
  .customer-form-shell {
    max-height: 90vh;
  }
  .customer-form-body {
    padding: 10px;
  }
}
</style>

<style>
.customer-form-dialog .el-dialog__header {
  display: none;
}
.customer-form-dialog .el-dialog__body {
  padding: 0;
}
@media (max-width: 1060px) {
  .customer-form-dialog {
    width: 95% !important;
  }
}
</style>
