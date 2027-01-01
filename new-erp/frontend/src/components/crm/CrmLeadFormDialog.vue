<template>
  <el-dialog class="crm-dialog lead-form-dialog" :visible.sync="visible" width="1320px" append-to-body :close-on-click-modal="false" :before-close="close">
    <div slot="title" class="form-dlg-head">
      <b>{{ form.id ? '编辑线索' : '新增线索' }}</b>
      <span v-if="currentUser.name" class="form-head-sub">
        {{ isFormal ? '当前经办人' : '录入人' }}：{{ currentUser.name }}{{ currentUser.department_name ? ' / ' + currentUser.department_name : '' }}
      </span>
      <el-tag size="mini" :type="selfEntry ? 'success' : 'info'">{{ selfEntry ? '销售自录' : '运营代录' }}</el-tag>
      <el-tag v-if="isFormal && !identityLocked" size="mini" type="success">修改将同步更新关联潜在客户档案</el-tag>
      <el-tag v-if="identityLocked" size="mini" type="warning">已关联产生业务的客户，身份与归属字段已锁定</el-tag>
    </div>

    <div v-loading="loading">
      <el-alert v-if="loadError" :title="loadError" type="error" :closable="false" show-icon />
      <el-form :model="form" size="small" label-width="88px" :disabled="loading || saving || !!loadError">
        <div class="lead-columns">
          <section class="crm-box form-col-box">
            <h3 class="crm-section-title customer-section-title">
              <span>客户与联系</span>
              <span
                class="duplicate-status"
                :class="{ 'is-visible': duplicateChecking || !!duplicateHint, 'is-warning': !duplicateChecking && !!duplicateHint }"
                :title="duplicateChecking ? '' : duplicateHint"
                :aria-hidden="!duplicateChecking && !duplicateHint"
                role="status"
              >
                <template v-if="duplicateChecking">
                  <i class="el-icon-loading" aria-hidden="true" />核对已有客户中…
                </template>
                <template v-else-if="duplicateHint">
                  <i class="el-icon-warning-outline" aria-hidden="true" />{{ duplicateCheckFailed ? '暂未完成查重' : `疑似重复(${liveDuplicates.length})` }}
                </template>
              </span>
            </h3>
            <el-form-item label="客户类型" required>
              <el-radio-group v-model="form.customer_kind" :disabled="identityLocked">
                <el-radio label="individual">个人</el-radio>
                <el-radio label="enterprise">企业</el-radio>
              </el-radio-group>
            </el-form-item>
            <el-form-item :label="form.customer_kind === 'enterprise' ? '企业名称' : '客户姓名'" required>
              <div class="crm-inline name-field">
                <el-input v-model.trim="form.customer_name" :disabled="identityLocked" maxlength="160" placeholder="请输入客户名称" @blur="checkDuplicate" />
                <el-button v-if="!isFormal && (!$can || $can('sales.customer'))" type="text" icon="el-icon-search" @click="$refs.picker.open()">选择已有客户</el-button>
              </div>
              <div v-if="form.customer_id" class="linked-cust-bar">
                <span><i class="el-icon-circle-check" /> 已关联已有客户</span>
                <el-button v-if="!isFormal" type="text" size="mini" class="crm-danger-link" @click="unlinkCustomer">取消关联</el-button>
              </div>
            </el-form-item>

            <el-form-item label="对接人">
              <el-input v-model.trim="form.contact_name" maxlength="80" placeholder="默认同客户姓名" />
            </el-form-item>

            <el-form-item label="手机">
              <el-input v-model.trim="form.mobile" maxlength="80" placeholder="真实手机号码，录入不打码" @blur="checkDuplicate" />
            </el-form-item>

            <el-form-item label="微信号">
              <el-input v-model.trim="form.wechat" maxlength="80" placeholder="客户微信号（选填）" @blur="checkDuplicate" />
            </el-form-item>

            <el-form-item label="业务线">
              <el-select popper-class="crm-select-popper" v-model="form.customer_business_lines" multiple filterable placeholder="未填写，可多选" @change="$set(profileEdited, 'customer_business_lines', true)">
                <el-option v-for="item in businessLineOptions" :key="item" :label="item" :value="item" />
              </el-select>
            </el-form-item>

            <el-collapse v-model="profileExpanded" class="lead-profile-collapse">
              <el-collapse-item name="profile">
                <template slot="title">
                  <span class="profile-collapse-title">更多客户画像 <el-tag v-if="customerProfileFilledCount" type="success" size="mini">已填 {{ customerProfileFilledCount }} 项</el-tag></span>
                </template>
                <div class="profile-col-fields">
                  <el-form-item v-if="form.customer_kind === 'enterprise'" label="信用代码">
                    <el-input v-model.trim="form.credit_code" :disabled="identityLocked" :maxlength="fromPrefill ? 40 : 32" placeholder="统一社会信用代码（选填）" />
                  </el-form-item>
                  <el-form-item label="对接人身份">
                    <el-input v-model.trim="form.contact_role" maxlength="80" placeholder="如：老板 / 采购 / 项目经理" />
                  </el-form-item>
                  <el-form-item label="联系方式2">
                    <el-input v-model.trim="form.contact_value2" placeholder="备用电话 / 座机 / 其他" maxlength="80" />
                  </el-form-item>
                  <el-form-item label="邮箱">
                    <el-input v-model.trim="form.email" maxlength="160" placeholder="客户邮箱（选填）" />
                  </el-form-item>
                  <el-form-item label="地区">
                    <customer-region-select v-model="form.region_id" :columns="2" :legacy-label="[form.province, form.city, form.district].filter(Boolean).join(' / ')" @input="clearPrefillAddress(true)" />
                  </el-form-item>
                  <el-form-item label="详细地址">
                    <el-input v-model.trim="form.detail_address" maxlength="500" placeholder="街道、门牌或项目现场地址（选填）" @input="clearPrefillAddress(false)" />
                  </el-form-item>
                  <el-form-item label="客户等级">
                    <el-select popper-class="crm-select-popper" v-model="form.customer_grade" filterable allow-create clearable placeholder="未填写" @change="$set(profileEdited, 'customer_grade', true)">
                      <el-option v-for="item in profileOptions.customer_grade" :key="item" :label="item" :value="item" />
                    </el-select>
                  </el-form-item>
                  <el-form-item label="行业">
                    <el-select popper-class="crm-select-popper" v-model="form.industry" filterable allow-create clearable placeholder="未填写" @change="$set(profileEdited, 'industry', true)">
                      <el-option v-for="item in profileOptions.industry" :key="item" :label="item" :value="item" />
                    </el-select>
                  </el-form-item>
                  <el-form-item label="年采购力">
                    <el-select popper-class="crm-select-popper" v-model="form.purchasing_power" clearable placeholder="未填写" @change="$set(profileEdited, 'purchasing_power', true)">
                      <el-option v-for="item in profileOptions.purchasing_power" :key="item" :label="item" :value="item" />
                    </el-select>
                  </el-form-item>
                </div>
              </el-collapse-item>
            </el-collapse>
          </section>

          <section class="crm-box form-col-box">
            <h3 class="crm-section-title">线索业务</h3>

            <el-form-item label="所属部门" required>
              <el-input v-if="departmentLocked" :value="departmentName" disabled />
              <el-select popper-class="crm-select-popper" v-else v-model="form.department_legacy_id" filterable placeholder="选择线索归属部门">
                <el-option v-for="item in departmentOptions" :key="item.id" :value="item.id" :label="item.pathLabel" :disabled="!canSelectDepartment(item.id)" class="crm-department-option">
                  <span class="crm-department-row" :class="{ 'is-root': item.depth === 0 }" :style="{ paddingLeft: `${item.depth * 18}px` }">
                    <span v-if="item.depth" class="crm-department-branch" aria-hidden="true">{{ item.branchPrefix }}</span>
                    <i v-else class="el-icon-office-building" aria-hidden="true" />
                    <span class="crm-department-name">{{ item.name }}</span>
                    <small v-if="item.hasChildren" class="crm-department-level">{{ item.parent_id ? '上级' : '总公司' }}</small>
                  </span>
                </el-option>
              </el-select>
            </el-form-item>
            <el-form-item label="负责人">
              <el-input :value="form.owner_name || form.pending_user_name || (isSales && !isFormal ? `${currentUser.name || ''}（本人）` : '待分配')" disabled />
              <small v-if="isSales && !isFormal" class="crm-sub">销售自录默认由本人直接负责跟进</small>
            </el-form-item>
            <el-form-item label="来源渠道" required>
              <el-select popper-class="crm-select-popper" v-model="form.source_channel" :disabled="channelLocked" filterable placeholder="请选择来源渠道" @change="sourceChanged">
                <el-option v-for="item in sourceChannelOptions" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>

            <el-form-item label="客户标签">
              <el-select popper-class="crm-select-popper" v-model="form.customer_tags" multiple filterable allow-create default-first-option placeholder="可多选或输入新标签">
                <el-option v-for="item in metadata.customer_tags || []" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>
            <el-form-item v-if="canEditPersonalTags" label="我的标签">
              <el-select popper-class="crm-select-popper" v-model="form.custom_tags" multiple filterable allow-create default-first-option placeholder="我的跟进标记，可输入回车创建">
                <el-option v-for="item in metadata.custom_tags || []" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>

            <el-form-item label="客户池">
              <el-select popper-class="crm-select-popper" v-model="form.customer_pool" clearable placeholder="选择线索所在客户池" @change="poolEdited = true">
                <el-option v-for="item in pools" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>
            <el-form-item label="预计成交额">
              <div class="lead-money">
                <el-select popper-class="crm-select-popper" v-model="form.currency">
                  <el-option v-for="item in currencies" :key="item" :value="item" :label="item" />
                </el-select>
                <el-input-number v-model="form.expected_amount" :min="0" :precision="2" :controls="false" placeholder="预估金额" />
              </div>
            </el-form-item>
            <el-form-item label="线索类型">
              <el-select popper-class="crm-select-popper" v-model="form.lead_type" filterable allow-create default-first-option clearable placeholder="如：普通咨询">
                <el-option v-for="item in metadata.lead_types || []" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>
            <el-form-item label="贸易类型">
              <el-select popper-class="crm-select-popper" v-model="form.trade_type" clearable filterable allow-create default-first-option>
                <el-option v-for="item in metadata.trade_types || []" :key="item" :value="item" :label="item" />
              </el-select>
            </el-form-item>
            <el-form-item label="是否新咨询">
              <el-radio-group v-model="form.is_new_inquiry">
                <el-radio :label="true">是</el-radio>
                <el-radio :label="false">否</el-radio>
              </el-radio-group>
            </el-form-item>
            <el-form-item label="录入方式">
              <el-input :value="selfEntry ? '销售自录' : '运营代录'" disabled />
            </el-form-item>
          </section>

          <section class="crm-box form-col-box">
            <h3 class="crm-section-title">沟通与附件</h3>
            <div v-if="online" class="online-identity-card">
              <div class="online-title">
                <i class="el-icon-shopping-bag-1" />
                <b>线上平台客户身份</b>
                <el-tag v-if="hasBuyerId || !scopeUnset" :type="scopeUnset ? 'warning' : 'success'" size="mini">
                  {{ scopeLabel }}
                </el-tag>
              </div>
              <el-form-item label="接待店铺" required>
                <el-select popper-class="crm-select-popper" v-model="form.platform_legacy_id" filterable :disabled="channelLocked" placeholder="请选择接待店铺">
                  <el-option v-for="item in platformOptions" :key="item.id" :value="item.id" :label="item.name" :disabled="item.disabled" />
                </el-select>
              </el-form-item>
              <el-form-item label="所属平台">
                <el-input :value="platform.buyer_platform_group || '—'" disabled />
              </el-form-item>
              <el-form-item label="平台买家ID">
                <el-input v-model.trim="form.platform_buyer_id" :disabled="channelLocked" maxlength="160" placeholder="选填，填写后用于唯一客户身份识别" />
                <small class="crm-sub">选填；若填写请使用真实平台买家ID，昵称、订单号、店铺ID不能代替</small>
              </el-form-item>
              <div v-if="buyerIdentityBlocked" class="crm-note warning">
                该店铺未设置买家ID识别方式。请清空买家ID后提交，或联系成交平台档案维护人员设置识别方式。
              </div>
            </div>

            <div class="stack-field">
              <div class="field-top-label">需求描述</div>
              <el-input v-model.trim="form.demand_summary" type="textarea" :rows="3" :maxlength="fromPrefill ? 5000 : 2000" placeholder="简要概括客户咨询的产品、场景或项目需求" />
            </div>
            <div class="stack-field">
              <div class="field-top-label">沟通内容</div>
              <el-input v-model.trim="form.content" type="textarea" :rows="4" :maxlength="fromPrefill ? 100000 : 20000" placeholder="详细记录客户咨询原话、技术参数、安装条件等沟通详情" />
            </div>
            <div class="stack-field">
              <div class="field-top-label">图片附件</div>
              <crm-attachments ref="attachments" v-model="attachments" images @busy="uploading = $event" />
            </div>
            <div class="stack-field">
              <div class="field-top-label">下次联系时间</div>
              <el-date-picker popper-class="crm-date-popper" v-model="form.next_contact_at" type="datetime" value-format="yyyy-MM-dd HH:mm:ss" placeholder="选择下次跟进时间" />
              <small class="crm-sub">保存后按该时间生成联系排期提醒</small>
            </div>
            <div class="stack-field">
              <div class="field-top-label">下次计划</div>
              <el-input v-model.trim="form.next_plan" type="textarea" :rows="2" :maxlength="fromPrefill ? 5000 : 2000" placeholder="下次联系的具体行动计划（如发送报价、回访确认）" />
            </div>
          </section>
        </div>

      </el-form>
    </div>

    <div slot="footer" class="crm-footer">
      <span v-if="!isFormal" class="crm-muted">查重通过后正式录入；发现疑似客户时需先人工确认，不会自动覆盖已有客户主资料</span>
      <el-button size="small" :disabled="saving" @click="close">取消</el-button>
      <el-button v-if="!isFormal" size="small" :loading="saving" :disabled="loading || uploading || !!loadError" @click="save('draft')">保存草稿</el-button>
      <el-button
        type="success"
        size="small"
        :loading="saving"
        :disabled="loading || uploading || !!loadError || buyerIdentityBlocked"
        @click="save('submit')"
      >{{ isFormal ? '保存修改' : '查重并录入' }}</el-button>
    </div>

    <customer-picker ref="picker" @select="selectCustomer" />
    <crm-followup-dialog ref="follow" @saved="followupSaved" />

    <el-dialog class="crm-dialog" title="该客户已有线索" :visible.sync="leadChoice.visible" width="1100px" append-to-body :close-on-click-modal="false" :before-close="cancelLeadChoice">
      <el-alert title="可继续跟进已有线索；本次咨询属于新的需求时，请选择新增需求。" type="warning" :closable="false" show-icon />
      <div class="crm-note">当前客户：<b>{{ form.customer_name }}</b></div>
      <el-alert v-if="leadChoice.error" :title="leadChoice.error" type="error" :closable="false" show-icon />
      <el-table v-loading="leadChoice.loading" :data="leadChoice.rows" size="small" empty-text="暂无可查看的线索">
        <el-table-column prop="lead_no" label="线索编号" min-width="150" />
        <el-table-column label="需求" min-width="220"><template slot-scope="{row}">{{ row.demand_summary || '未填写需求描述' }}</template></el-table-column>
        <el-table-column prop="status_label" label="状态" min-width="100" />
        <el-table-column label="负责人" min-width="100"><template slot-scope="{row}">{{ row.owner_name || '未分配' }}</template></el-table-column>
        <el-table-column label="最近联系" min-width="150"><template slot-scope="{row}">{{ date(row.last_contact_at) }}</template></el-table-column>
        <el-table-column label="操作" min-width="180">
          <template slot-scope="{row}">
            <el-button v-if="row.status === 'active' && row.abilities && row.abilities.follow" type="text" size="small" :disabled="leadChoice.loading || !!leadChoice.error || uploading" @click="continueLead(row)">继续跟进</el-button>
            <span v-else class="crm-muted">{{ row.status === 'active' ? '当前无跟进权限' : '当前状态不能继续跟进' }}</span>
          </template>
        </el-table-column>
      </el-table>
      <div class="crm-pager">
        <el-pagination background layout="total, prev, pager, next" :current-page="leadChoice.page" :page-size="10" :total="leadChoice.total" :disabled="leadChoice.loading" @current-change="loadExistingLeads" />
      </div>
      <div slot="footer" class="crm-footer">
        <el-button size="small" @click="cancelLeadChoice">返回录入</el-button>
        <el-button v-if="leadChoice.error" size="small" :loading="leadChoice.loading" @click="loadExistingLeads(leadChoice.page)">重试</el-button>
        <el-button type="success" size="small" :disabled="leadChoice.loading || !!leadChoice.error || !leadChoice.total || uploading" @click="confirmNewDemand">新增需求</el-button>
      </div>
    </el-dialog>

    <el-dialog class="crm-dialog" :title="duplicates.reviewRequired ? '客户身份需要核实' : '查重结果'" :visible.sync="duplicates.visible" width="1000px" append-to-body :close-on-click-modal="false">
      <el-alert :title="duplicates.message" :type="duplicates.reviewRequired ? 'error' : 'warning'" :closable="false" show-icon />
      <div class="crm-note">
        本次录入：<b>{{ form.customer_name }}</b> · {{ form.mobile || '未填手机' }} · 来源：{{ form.source_channel || '—' }}
      </div>
      <el-table :data="duplicates.rows" size="small">
        <el-table-column label="疑似客户" min-width="180">
          <template slot-scope="{row}">
            <b>{{ row.visible === false ? '其他部门客户' : row.customer_name }}</b>
            <small class="crm-sub">{{ row.visible === false ? '详情无权查看' : row.customer_code }}</small>
          </template>
        </el-table-column>
        <el-table-column label="匹配依据" min-width="160">
          <template slot-scope="{row}">
            <el-tag v-for="label in row.reason_labels" :key="label" size="mini" type="warning" class="crm-tag">{{ label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="所属部门 / 负责人" min-width="160">
          <template slot-scope="{row}">
            {{ row.owner_department_name || '—' }} / {{ row.visible === false ? '无权查看' : (row.owner_name || '—') }}
          </template>
        </el-table-column>
        <el-table-column label="最近联系" min-width="110">
          <template slot-scope="{row}">{{ row.last_contact_at || '—' }}</template>
        </el-table-column>
        <el-table-column v-if="!isFormal" label="操作" min-width="140">
          <template slot-scope="{row}">
            <el-button v-if="row.visible !== false && !duplicates.reviewRequired" size="mini" type="success" :loading="saving" :disabled="row.selectable === false" @click="chooseDuplicate(row)">是这个客户</el-button>
            <el-button v-else type="text" @click="duplicates.reviewMode = true">申请核实</el-button>
          </template>
        </el-table-column>
      </el-table>
      <el-form size="small" label-width="90px" class="duplicate-form">
        <el-form-item v-if="duplicates.requiresConfirmation && !duplicates.reviewMode && !duplicates.reviewRequired" :label="isFormal ? '确认原因' : '新建原因'" required>
          <el-input v-model.trim="duplicates.reason" type="textarea" :rows="2" maxlength="500" placeholder="请说明为何上述疑似客户均不是本次咨询客户" />
        </el-form-item>
        <el-form-item v-if="!isFormal && (duplicates.reviewMode || duplicates.reviewRequired)" label="申请说明" required>
          <el-input v-model.trim="duplicates.note" type="textarea" :rows="3" maxlength="500" placeholder="请填写核实申请说明，由对应部门负责人核实归属" />
        </el-form-item>
      </el-form>
      <div slot="footer" class="crm-footer">
        <el-button size="small" :disabled="saving" @click="duplicates.visible = false">返回修改</el-button>
        <el-button v-if="!isFormal" size="small" :loading="saving" @click="requestReview">{{ duplicates.reviewMode || duplicates.reviewRequired ? '提交核实申请' : '暂存待核实' }}</el-button>
        <el-button v-if="duplicates.requiresConfirmation && !duplicates.reviewRequired && !duplicates.reviewMode" size="small" type="success" :loading="saving" :disabled="!duplicates.reason" @click="createDespiteDuplicates">{{ isFormal ? '确认无误，保存修改' : '都不是，新建客户' }}</el-button>
      </div>
    </el-dialog>
  </el-dialog>
</template>

<script>
import { getCrmLeadMetadata, getCrmLead, listCrmLeads, saveCrmLead, crmDate, crmError } from '@/api/erp/crm'
import { checkCustomerDuplicates } from '@/api/erp/sales'
import { poolNames, defaultCustomerPool, crmCurrencyOptions, sourceChannelOptions, isOnlineSourceChannel, businessLineOptions, inferTradeType } from '@/utils/crmProgress'
import { erpDateTime } from '@/utils/dateTime'
import { customerProfileOptions } from '@/utils/customerProfileOptions'
import { crmDepartmentTree } from '@/utils/crmDepartmentTree'
import CustomerRegionSelect from '@/components/sales/CustomerRegionSelect.vue'
import CustomerPicker from '@/components/sales/CustomerPicker.vue'
import CrmAttachments from './CrmAttachments.vue'
import CrmFollowupDialog from './CrmFollowupDialog.vue'
import '@/styles/crm.css'

const customerProfileSourceFields = {
  customer_grade: 'customer_grade',
  industry: 'industry',
  purchasing_power: 'purchasing_power',
  customer_business_lines: 'business_lines'
}

// 只接收可编辑的业务字段。线索 ID、状态、查重确认和新增需求确认均由原弹窗管理。
const prefillFields = [
  'customer_kind', 'customer_name', 'customer_id', 'contact_id', 'contact_name', 'contact_role',
  'mobile', 'wechat', 'contact_value2', 'email', 'credit_code', 'region_id', 'province', 'city',
  'district', 'detail_address', 'full_address', 'customer_grade', 'industry', 'purchasing_power',
  'customer_business_lines', 'source_channel', 'platform_legacy_id', 'platform_buyer_id',
  'customer_tags', 'custom_tags', 'customer_pool', 'expected_amount', 'currency', 'lead_type',
  'trade_type', 'is_new_inquiry', 'demand_summary', 'content', 'next_contact_at', 'next_plan'
]

const blank = () => ({
  id: null,
  version: null,
  status: 'draft',
  customer_id: null,
  customer_kind: 'individual',
  customer_name: '',
  customer_grade: '',
  industry: '',
  purchasing_power: '',
  contact_id: null,
  contact_name: '',
  contact_role: '',
  mobile: '',
  contact_value2: '',
  wechat: '',
  email: '',
  credit_code: '',
  region_id: null,
  province: '',
  city: '',
  district: '',
  detail_address: '',
  full_address: '',
  trade_type: '',
  department_legacy_id: null,
  source_channel: '',
  lead_type: '',
  customer_tags: [],
  custom_tags: [],
  is_new_inquiry: true,
  customer_business_lines: [],
  customer_pool: '',
  expected_amount: null,
  currency: '',
  content: '',
  demand_summary: '',
  next_contact_at: '',
  next_plan: '',
  platform_legacy_id: null,
  platform_buyer_id: ''
})

const blankLeadChoice = () => ({ visible: false, loading: false, error: '', rows: [], total: 0, page: 1, customerId: null, submitAfterChoice: false })

export default {
  name: 'CrmLeadFormDialog',
  components: { CustomerRegionSelect, CustomerPicker, CrmAttachments, CrmFollowupDialog },
  data: () => ({
    visible: false,
    fromPrefill: false,
    loading: false,
    saving: false,
    uploading: false,
    session: 0, profileExpanded: [], duplicateTimer: null, duplicateSequence: 0, duplicateChecking: false, duplicateHint: '', liveDuplicates: [],
    duplicateCheckFailed: false,
    lastDuplicateIdentity: '',
    pendingDuplicateIdentity: '',
    form: blank(),
    metadata: {},
    savedSelection: {},
    poolEdited: false,
    initialDepartmentId: null,
    profileEdited: {},
    platforms: [],
    attachments: [],
    loadError: '',
    leadChoice: blankLeadChoice(),
    leadChoiceSequence: 0,
    confirmedCustomerId: null,
    submissionExtra: {},
    followupSession: null,
    duplicates: { visible: false, rows: [], message: '', reviewRequired: false, requiresConfirmation: false, reviewMode: false, reason: '', note: '' }
  }),
  computed: {
    prefillIdentity() {
      if (!this.fromPrefill) return null
      const { email, credit_code, region_id, full_address, platform_legacy_id, platform_buyer_id, contact_value2 } = this.form
      return { email, credit_code, region_id, full_address, platform_legacy_id, platform_buyer_id, contact_value2 }
    },
    duplicateIdentity() {
      return JSON.stringify([this.form.customer_kind, this.form.customer_name, this.form.mobile, this.form.wechat, this.form.customer_id, this.prefillIdentity])
    },
    preservedSelection() {
      // 既有草稿和原部门编辑保留历史值，正式线索主动改归属时按新部门重新检查。
      return this.isFormal && this.form.department_legacy_id !== this.initialDepartmentId ? {} : this.savedSelection
    },
    pools() { return poolNames(this.metadata, 'lead', this.preservedSelection.customer_pool, this.form) },
    currencies() { return crmCurrencyOptions(this.metadata, this.savedSelection.currency) },
    profileOptions() { return this.metadata.customer_profile_options || customerProfileOptions() },
    sourceChannelOptions() { return sourceChannelOptions(this.metadata, this.form, this.preservedSelection.source_channel) },
    customerProfileFilledCount() {
      const filled = value => value !== null && value !== undefined && String(value).trim() !== ''
      const fields = ['contact_role', 'contact_value2', 'email', 'detail_address', 'customer_grade', 'industry', 'purchasing_power']
      if (this.form.customer_kind === 'enterprise') fields.push('credit_code')
      const regionFilled = [this.form.region_id, this.form.province, this.form.city, this.form.district].some(filled)
      return fields.filter(key => filled(this.form[key])).length + Number(regionFilled)
    },
    businessLineOptions() { return businessLineOptions(this.metadata, this.form, this.preservedSelection.customer_business_lines) },
    currentUser() { return this.metadata.current_user || {} },
    isSales() { return !!this.currentUser.is_sales && (!this.isFormal || !JSON.parse(localStorage.getItem('erp_me') || '{}').is_super_admin) },
    selfEntry() { return this.form.entry_method ? this.form.entry_method === 'self' : this.isSales },
    hasBuyerId() { return Boolean(String(this.form.platform_buyer_id || '').trim()) },
    online() { return isOnlineSourceChannel(this.metadata, this.form.source_channel) || !!this.form.platform_legacy_id || this.hasBuyerId },
    scopeUnset() { return !this.platform.buyer_identity_scope || this.platform.buyer_identity_scope === 'unset' },
    buyerIdentityBlocked() { return this.hasBuyerId && !!this.form.platform_legacy_id && this.scopeUnset },
    platformOptions() {
      const options = this.platforms.filter(item => item.payment_mode === 'online')
      const id = this.form.platform_legacy_id
      if (id && !options.some(item => item.id === id)) {
        // 历史非线上或停用店铺仅回显，不能重新选择。
        options.push({ id, name: this.form.platform_name || ('平台 #' + id), disabled: true })
      }
      return options
    },
    platform() { return this.platforms.find(item => item.id === this.form.platform_legacy_id) || {} },
    scopeLabel() { return ({ platform: '按平台识别', shop: '按店铺识别' })[this.platform.buyer_identity_scope] || '未设置识别方式' },
    isFormal() { return !!this.form.id && this.form.status !== 'draft' },
    identityLocked() { return this.isFormal && !this.form.abilities?.edit_identity },
    departmentLocked() { return this.isSales || (this.isFormal && !this.form.abilities?.edit_department) },
    channelLocked() { return this.isFormal && !this.form.abilities?.edit_channel },
    entryDepartmentIds() {
      return (this.metadata.entry_department_ids || (this.metadata.departments || []).map(item => item.id)).map(Number)
    },
    departmentOptions() {
      const departments = this.metadata.departments || []
      const current = this.form.department_legacy_id && this.form.department_name && !departments.some(item => Number(item.id) === this.form.department_legacy_id)
        ? [{ id: this.form.department_legacy_id, name: this.form.department_name }]
        : []
      return crmDepartmentTree([...departments, ...current])
    },
    departmentName() {
      const department = this.departmentOptions.find(item => item.id === this.form.department_legacy_id)
      return (department && department.pathLabel) || this.form.department_name || (this.form.department_legacy_id === Number(this.currentUser.department_legacy_id) ? this.currentUser.department_name : '')
    },
    canEditPersonalTags() { return !this.form.id || !!(this.form.abilities && this.form.abilities.edit_custom_tags) }
  },
  watch: {
    prefillIdentity(value) { if (value) this.scheduleDuplicate() },
    'form.customer_kind'() { this.lastDuplicateIdentity = ''; this.scheduleDuplicate() },
    'form.customer_id'() { this.lastDuplicateIdentity = ''; this.scheduleDuplicate() },
    'form.customer_name'() { this.scheduleDuplicate() },
    'form.mobile'() { this.scheduleDuplicate() },
    'form.wechat'() { this.scheduleDuplicate() },
    'form.department_legacy_id'(id, previousId) {
      if (this.loading || !this.visible || (previousId == null && id === this.initialDepartmentId)) return
      this.inferTrade()
      this.syncDepartmentOptions()
    }
  },
  beforeDestroy() { this.session += 1; this.duplicateSequence += 1; clearTimeout(this.duplicateTimer) },
  methods: {
    syncDepartmentOptions() {
      if (!this.channelLocked && this.form.source_channel && !this.sourceChannelOptions.includes(this.form.source_channel)) {
        this.form.source_channel = ''
        this.sourceChanged()
      }
      if (!this.form.id && !this.poolEdited) {
        this.form.customer_pool = defaultCustomerPool(this.metadata, 'lead', this.form.department_legacy_id, this.pools)
      } else if (!this.pools.includes(this.form.customer_pool)) this.form.customer_pool = ''
      this.form.customer_business_lines = (this.form.customer_business_lines || []).filter(name => this.businessLineOptions.includes(name))
    },
    inferTrade() {
      const department = this.departmentOptions.find(item => item.id === Number(this.form.department_legacy_id)) || {}
      const value = inferTradeType(department, this.metadata)
      if (value) this.form.trade_type = value
    },
    scheduleDuplicate() {
      clearTimeout(this.duplicateTimer)
      this.duplicateSequence += 1
      this.duplicateChecking = false
      this.pendingDuplicateIdentity = ''
      if (!this.visible || this.loading ) return
      this.duplicateTimer = setTimeout(() => this.checkDuplicate(), 500)
    },
    async checkDuplicate() {
      clearTimeout(this.duplicateTimer)
      if (!this.visible || this.loading ) return
      const identity = this.duplicateIdentity
      // 已成功核对或正在核对的相同身份，失焦时不重复请求。
      if (identity === this.lastDuplicateIdentity || (this.duplicateChecking && identity === this.pendingDuplicateIdentity)) return
      const session = this.session
      const sequence = ++this.duplicateSequence
      this.lastDuplicateIdentity = ''
      this.duplicateCheckFailed = false
      if (!this.form.customer_name && !this.form.mobile && !this.form.wechat) {
        this.duplicateChecking = false
        this.pendingDuplicateIdentity = ''
        this.duplicateHint = ''
        this.liveDuplicates = []
        return
      }
      this.pendingDuplicateIdentity = identity
      this.duplicateChecking = true
      try {
        const { contact_value2, ...identityFields } = this.prefillIdentity || {}
        const { data } = await checkCustomerDuplicates({
          ...identityFields, customer_kind: this.form.customer_kind, customer_name: this.form.customer_name,
          phones: [this.form.mobile, contact_value2].filter(Boolean), wechat: this.form.wechat, customer_id: this.form.customer_id || undefined,
          exclude_lead_id: this.form.id || undefined, exclude_id: this.isFormal ? this.form.customer_id : undefined
        })
        // 异步查重只回填本次身份和本次弹窗，避免切客户或重开后迟到响应串值。
        if (session !== this.session || sequence !== this.duplicateSequence || identity !== this.duplicateIdentity) return
        this.liveDuplicates = Array.isArray(data.data) ? data.data : (data.matches || data.duplicates || [])
        this.duplicateHint = this.liveDuplicates.length ? `发现 ${this.liveDuplicates.length} 个疑似已有客户，请核对客户与联系方式` : ''
        this.lastDuplicateIdentity = identity
      } catch (error) {
        if (session === this.session && sequence === this.duplicateSequence && identity === this.duplicateIdentity) {
          this.duplicateCheckFailed = true
          this.duplicateHint = crmError(error, '暂未完成查重，保存时将再次核对')
        }
      } finally {
        if (session === this.session && sequence === this.duplicateSequence) {
          this.duplicateChecking = false
          this.pendingDuplicateIdentity = ''
        }
      }
    },
    async open(id, prefill = null) {
      const session = ++this.session
      this.fromPrefill = !id && !!prefill && typeof prefill === 'object' && !Array.isArray(prefill)
      clearTimeout(this.duplicateTimer)
      this.duplicateSequence += 1
      this.duplicateChecking = false
      this.lastDuplicateIdentity = ''
      this.pendingDuplicateIdentity = ''
      this.duplicateHint = ''
      this.duplicateCheckFailed = false
      this.liveDuplicates = []
      this.profileExpanded = []
      this.form = blank()
      this.metadata = {}
      this.savedSelection = {}
      this.poolEdited = false
      this.initialDepartmentId = null
      this.profileEdited = {}
      this.attachments = []
      this.visible = true
      this.loading = true
      this.saving = false
      this.uploading = false
      this.loadError = ''
      this.duplicates.visible = false
      this.resetLeadChoice()
      this.$nextTick(() => { if (this.$refs.attachments) this.$refs.attachments.reset() })
      try {
        const [meta, lead] = await Promise.all([getCrmLeadMetadata(), id ? getCrmLead(id) : Promise.resolve(null)])
        if (session !== this.session) return
        this.metadata = meta.data.data || meta.data
        this.metadata.departments = (this.metadata.departments || []).map(item => ({ ...item, id: Number(item.id) }))
        this.platforms = this.metadata.platforms || []
        if (lead) {
          this.form = { ...blank(), ...(lead.data.data || lead.data) }
          this.form.currency = this.form.currency || this.metadata.base_currency
          this.savedSelection = {
            currency: this.form.currency,
            source_channel: this.form.source_channel,
            customer_pool: this.form.customer_pool,
            customer_business_lines: [...(this.form.customer_business_lines || [])]
          }
          if (!this.form.customer_id) {
            Object.keys(customerProfileSourceFields).forEach(field => {
              if (Array.isArray(this.form[field]) ? this.form[field].length : this.form[field]) this.$set(this.profileEdited, field, true)
            })
          }
          this.form.next_contact_at = erpDateTime(this.form.next_contact_at)
          this.attachments = [...(this.form.attachments || [])]
        } else {
          this.form.currency = this.metadata.base_currency
          this.form.department_legacy_id = this.currentUser.department_legacy_id
          if (this.fromPrefill) {
            const department = Number(prefill.department_legacy_id)
            if (!this.metadata.abilities?.create || !this.canSelectDepartment(department)
              || !this.metadata.departments.some(item => item.id === department)
              || (this.departmentLocked && department !== Number(this.currentUser.department_legacy_id))) {
              this.loadError = '录入权限或所属部门已变化，请返回对话重新核对。'
              return
            }
            if (!this.departmentLocked) this.form.department_legacy_id = department
          }
          this.inferTrade()
          this.syncDepartmentOptions()
          if (this.fromPrefill) this.applyPrefill(prefill)
        }
        this.form.department_legacy_id = this.form.department_legacy_id ? Number(this.form.department_legacy_id) : null
        this.initialDepartmentId = this.form.department_legacy_id
        // 在 loading 期间处理完字段监听，避免再次推断贸易类型或重复发起查重。
        if (this.fromPrefill) await this.$nextTick()
      } catch (error) {
        if (session === this.session) this.loadError = crmError(error, '线索资料加载失败')
      } finally {
        if (session === this.session) this.loading = false
      }
      if (this.fromPrefill && session === this.session && !this.loadError && (this.form.customer_name || this.form.mobile || this.form.wechat)) {
        await this.checkDuplicate()
      }
    },
    applyPrefill(prefill) {
      if (prefill.currency && !this.currencies.includes(prefill.currency)) {
        this.loadError = '预填币种已停用，请返回对话重新选择。'
        return
      }
      // 历史卡片打开前字典可能被停用。不能把失效项当作历史值保留，或悄悄改成其他默认值。
      if ((prefill.source_channel && !this.sourceChannelOptions.includes(prefill.source_channel))
        || (prefill.customer_pool && !this.pools.includes(prefill.customer_pool))
        || prefill.customer_business_lines?.some(name => !this.businessLineOptions.includes(name))
        || (prefill.platform_legacy_id && !this.platformOptions.some(item => item.id === prefill.platform_legacy_id && !item.disabled))) {
        this.loadError = '可选渠道、店铺、客户池或业务线已变化，请返回对话重新选择。'
        return
      }
      const files = Array.isArray(prefill.attachments) ? prefill.attachments : []
      if (prefill.attachment_ids?.some(id => !files.some(file => file.id === id))) {
        this.loadError = '附件信息不完整，请返回对话重新核对。'
        return
      }
      this.attachments = files.map(file => ({ ...file }))
      prefillFields.forEach(field => {
        const value = prefill[field]
        if (value == null || value === '') return
        this.form[field] = Array.isArray(value) ? [...value] : value
        if (customerProfileSourceFields[field] && (!Array.isArray(value) || value.length)) this.$set(this.profileEdited, field, true)
      })
      this.poolEdited = !!prefill.customer_pool
      if (this.form.full_address && !this.form.region_id && !this.form.province && !this.form.city && !this.form.district && !this.form.detail_address) {
        this.form.detail_address = this.form.full_address
      }
      if (this.customerProfileFilledCount || this.form.full_address || this.form.customer_business_lines.length) this.profileExpanded = ['profile']
    },
    clearPrefillAddress(regionChanged) {
      if (!this.fromPrefill) return
      // 用户修改地址后原整段地址不能再参与查重，交给保存服务按当前地区和详情重新拼接。
      this.form.full_address = ''
      if (regionChanged) Object.assign(this.form, { province: '', city: '', district: '' })
    },
    sourceChanged() {
      if (!isOnlineSourceChannel(this.metadata, this.form.source_channel)) {
        this.form.platform_legacy_id = null
        this.form.platform_buyer_id = ''
      }
    },
    close() {
      if (this.saving) return
      this.session += 1
      this.duplicateSequence += 1
      clearTimeout(this.duplicateTimer)
      this.duplicateChecking = false
      this.lastDuplicateIdentity = ''
      this.pendingDuplicateIdentity = ''
      this.visible = false
      this.duplicates.visible = false
      this.resetLeadChoice()
      if (this.$refs.attachments) this.$refs.attachments.reset()
    },
    date: crmDate,
    canSelectDepartment(id) {
      return this.entryDepartmentIds.includes(id) || (!!this.form.id && id === this.initialDepartmentId)
    },
    resetLeadChoice() {
      this.leadChoiceSequence += 1
      this.leadChoice = blankLeadChoice()
      this.confirmedCustomerId = null
      this.submissionExtra = {}
      this.followupSession = null
      if (this.$refs.follow) this.$refs.follow.close()
    },
    unlinkCustomer() {
      if (this.isFormal) return
      this.lastDuplicateIdentity = ''
      Object.keys(customerProfileSourceFields).forEach(field => {
        if (!this.profileEdited[field]) this.form[field] = field === 'customer_business_lines' ? [] : ''
      })
      this.form.customer_id = null
      if (this.fromPrefill) this.form.contact_id = null
      this.scheduleDuplicate()
      this.resetLeadChoice()
    },
    applyCustomerProfile(row) {
      if (this.form.customer_id === row.id) return
      Object.keys(customerProfileSourceFields).forEach(field => {
        // 本次咨询手填的画像不随客户切换覆盖；仅替换自动带入的资料。
        if (!this.profileEdited[field]) {
          const value = row[customerProfileSourceFields[field]]
          this.form[field] = field === 'customer_business_lines' ? (value || []).filter(name => this.businessLineOptions.includes(name)) : (value || '')
        }
      })
    },
    selectCustomer(row) {
      if (this.isFormal || this.saving || row.visible === false || row.selectable === false) return
      this.lastDuplicateIdentity = ''
      this.scheduleDuplicate()
      if (this.form.customer_id === row.id) return this.loadExistingLeads(1)
      this.resetLeadChoice()
      this.applyCustomerProfile(row)
      this.form.customer_id = row.id
      this.form.customer_kind = row.customer_kind
      this.form.customer_name = row.customer_name
      this.form.contact_name = row.contact_name || ''
      this.form.mobile = row.contact_phone || ''
      this.form.contact_id = null
      this.$nextTick(() => this.checkDuplicate())
      this.loadExistingLeads(1)
    },
    async loadExistingLeads(page = 1) {
      const customerId = this.form.customer_id
      if (!customerId || this.isFormal) return
      const session = this.session
      const sequence = ++this.leadChoiceSequence
      this.leadChoice = { ...this.leadChoice, visible: true, loading: true, error: '', rows: [], total: 0, page, customerId }
      try {
        const { data } = await listCrmLeads({ customer_id: customerId, exclude_id: this.form.id || undefined, page, per_page: 10 })
        if (session !== this.session || sequence !== this.leadChoiceSequence || customerId !== this.form.customer_id) return
        this.leadChoice.rows = data.data || []
        this.leadChoice.total = data.total || 0
        this.leadChoice.loading = false
        if (!this.leadChoice.total) {
          this.leadChoice.visible = false
          if (this.leadChoice.submitAfterChoice) return this.save('submit', this.submissionExtra, customerId)
        }
      } catch (error) {
        if (session === this.session && sequence === this.leadChoiceSequence && customerId === this.form.customer_id) this.leadChoice.error = crmError(error, '已有线索加载失败，请重试')
      } finally {
        if (session === this.session && sequence === this.leadChoiceSequence) this.leadChoice.loading = false
      }
    },
    cancelLeadChoice() {
      this.leadChoiceSequence += 1
      this.leadChoice.visible = false
      this.leadChoice.loading = false
      this.leadChoice.submitAfterChoice = false
      this.submissionExtra = {}
    },
    confirmNewDemand() {
      if (this.leadChoice.loading || this.leadChoice.error || !this.leadChoice.total || this.uploading || this.leadChoice.customerId !== this.form.customer_id) return
      this.confirmedCustomerId = this.form.customer_id
      const submit = this.leadChoice.submitAfterChoice
      const extra = this.submissionExtra
      this.cancelLeadChoice()
      if (submit) this.save('submit', extra)
    },
    continueLead(row) {
      if (this.leadChoice.loading || this.leadChoice.error || this.uploading || row.status !== 'active' || !(row.abilities && row.abilities.follow) || this.leadChoice.customerId !== this.form.customer_id) return
      this.followupSession = this.session
      this.$refs.follow.open({ subject_type: 'lead', subject_id: row.id, delegated: row.delegated, customer_id: row.customer_id, customer_name: row.customer_name, lead_no: row.lead_no, contact_name: row.contact_name }, {
        contact_name: this.form.contact_name || row.contact_name || '',
        content: this.form.content,
        next_contact_at: this.form.next_contact_at,
        next_plan: this.form.next_plan,
        // 草稿附件已归属原线索，继续跟进只能带入本次新录入的未绑定附件。
        attachments: this.form.id ? [] : this.attachments.filter(file => !file.subject_type && !file.subject_id)
      })
    },
    followupSaved() {
      if (this.followupSession !== this.session) return
      this.close()
      this.$emit('saved')
    },
    async chooseDuplicate(row) {
      if (this.isFormal || row.visible === false || row.selectable === false || this.saving) return
      const session = this.session
      let confirmation = {}
      if (this.duplicates.rows.some(item => item.id !== row.id) && this.duplicates.requiresConfirmation) {
        try {
          const result = await this.$prompt('请说明其余疑似客户为何不是本次咨询客户', '确认客户关联', {
            inputType: 'textarea',
            inputValidator: value => !!value && !!value.trim() && value.length <= 500,
            inputErrorMessage: '请填写 500 字以内的确认说明',
            confirmButtonText: '确认关联',
            cancelButtonText: '返回'
          })
          confirmation = { duplicate_confirmed: true, duplicate_reason: result.value.trim() }
        } catch {
          return
        }
      }
      if (session !== this.session) return
      this.lastDuplicateIdentity = ''
      this.scheduleDuplicate()
      this.resetLeadChoice()
      this.applyCustomerProfile(row)
      if (this.fromPrefill && this.form.customer_id !== row.id) this.form.contact_id = null
      this.form.customer_id = row.id
      this.duplicates.visible = false
      await this.$nextTick()
      await this.checkDuplicate()
      return this.save('submit', confirmation)
    },
    createDespiteDuplicates() {
      return this.save('submit', { duplicate_confirmed: true, duplicate_reason: this.duplicates.reason })
    },
    requestReview() {
      if (this.isFormal) return
      if (!this.duplicates.reviewMode && !this.duplicates.reviewRequired) {
        this.duplicates.reviewMode = true
        return
      }
      if (!this.duplicates.note) return this.$message.warning('请填写申请说明')
      return this.save('review', { review_note: this.duplicates.note })
    },
    async save(mode, extra = {}, checkedCustomerId = null) {
      if (this.saving || this.loading || this.uploading || this.loadError || this.leadChoice.loading) return
      if (this.isFormal && mode !== 'submit') return
      if (mode !== 'draft' && (!this.form.customer_name || !this.form.department_legacy_id || !this.form.source_channel)) {
        return this.$message.warning('请填写客户姓名、所属部门和来源渠道')
      }
      if (!this.departmentLocked && this.form.department_legacy_id && !this.canSelectDepartment(this.form.department_legacy_id)) {
        return this.$message.warning('请选择有录入权限的所属部门')
      }
      if (mode === 'submit' && this.online && !this.form.platform_legacy_id) {
        return this.$message.warning('请选择接待店铺')
      }
      if (mode === 'submit') {
        this.submissionExtra = { ...this.submissionExtra, ...extra }
        extra = this.submissionExtra
        if (!this.isFormal && this.form.customer_id && this.confirmedCustomerId !== this.form.customer_id && checkedCustomerId !== this.form.customer_id) {
          this.leadChoice.submitAfterChoice = true
          return this.loadExistingLeads(1)
        }
      }
      const session = this.session
      this.saving = true
      this.submissionExtra = {}
      try {
        const payload = { ...this.form, ...extra, mode, new_demand_confirmed: mode === 'submit' && !this.isFormal && !!this.form.customer_id && this.confirmedCustomerId === this.form.customer_id, attachment_ids: this.attachments.map(file => file.id) }
        if (!this.canEditPersonalTags) delete payload.custom_tags
        const { data } = await saveCrmLead(payload)
        if (session !== this.session) return
        this.visible = false
        this.duplicates.visible = false
        this.resetLeadChoice()
        if (!this.fromPrefill) this.$message.success(mode === 'draft' ? '草稿已保存' : mode === 'review' ? '核实申请已提交' : '线索已保存')
        this.$emit('saved', data.data || data)
      } catch (error) {
        if (session !== this.session) return
        const data = error.response && error.response.data
        if (data && data.requires_lead_choice && !this.isFormal) {
          this.submissionExtra = extra
          this.form.customer_id = data.customer_id
          this.confirmedCustomerId = null
          this.duplicates.visible = false
          this.leadChoice.submitAfterChoice = true
          this.saving = false
          return this.loadExistingLeads(1)
        } else if (data && data.duplicates) {
          this.duplicates = {
            visible: true,
            rows: data.duplicates,
            message: data.message,
            reviewRequired: !!data.review_required,
            requiresConfirmation: !!data.requires_confirmation,
            reviewMode: false,
            reason: '',
            note: ''
          }
        } else {
          this.$message.error(crmError(error, '线索保存失败'))
        }
      } finally {
        if (session === this.session) this.saving = false
      }
    }
  }
}
</script>

<style>
/* append-to-body 弹窗外框使用专属非 scoped 选择器，避免依赖组件作用域祖先。 */
.lead-form-dialog .el-dialog {
  height: min(86vh, 800px);
  max-height: 88vh;
  display: flex;
  flex-direction: column;
}
.lead-form-dialog .el-dialog__body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  scrollbar-gutter: stable;
}
.lead-form-dialog .el-dialog__header,
.lead-form-dialog .el-dialog__footer {
  flex-shrink: 0;
}
</style>

<style scoped>
.lead-profile-collapse {
  min-width: 0;
  margin-top: 14px;
  border: 0;
}
.lead-profile-collapse ::v-deep .el-collapse-item__header {
  min-height: 40px;
  height: auto;
  padding: 8px 10px;
  gap: 8px;
  border: 0;
  border-radius: 6px;
  background: #f8fafc;
  color: #008b4b;
  line-height: 20px;
}
.lead-profile-collapse ::v-deep .el-collapse-item__header:hover {
  background: #f0fdf4;
  color: #008b4b;
}
.lead-profile-collapse ::v-deep .el-collapse-item__wrap {
  border: 0;
}
.lead-profile-collapse ::v-deep .el-collapse-item__content {
  padding: 12px 0 0;
}
.profile-collapse-title {
  display: flex;
  flex: 1;
  min-width: 0;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.profile-collapse-title .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.profile-col-fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
}
.profile-col-fields > .el-form-item,
.profile-col-fields .lead-money {
  min-width: 0;
}
.profile-col-fields ::v-deep .region-select-grid.is-two-col {
  grid-template-columns: minmax(0, 1fr);
}
.form-dlg-head {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.form-dlg-head b {
  font-size: 16px;
  color: #1e293b;
}
.form-head-sub {
  font-size: 12px;
  color: #64748b;
}
.lead-columns {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.05fr) minmax(0, 0.95fr);
  align-items: start;
  gap: 14px;
}
.form-col-box {
  background: #ffffff;
}
.customer-section-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  box-sizing: border-box;
  min-width: 0;
  height: 20px;
  line-height: 20px;
  white-space: nowrap;
}
.duplicate-status {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  box-sizing: border-box;
  min-width: 0;
  height: 20px;
  line-height: 20px;
  font-size: 12px;
  font-weight: 400;
  color: #64748b;
  visibility: hidden;
}
.duplicate-status.is-visible {
  visibility: visible;
}
.duplicate-status.is-warning {
  padding: 0 6px;
  border-radius: 4px;
  color: #b45309;
  background: #fffbeb;
}
.name-field {
  flex-wrap: nowrap;
  gap: 8px;
}
.name-field .el-input {
  flex: 1;
  min-width: 0;
}
.linked-cust-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 4px;
  padding: 2px 8px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  font-size: 12px;
  color: #00763f;
}
.lead-money {
  display: flex;
  gap: 8px;
}
.lead-money .el-select {
  width: 84px;
  flex: none;
}
.lead-money .el-input-number {
  flex: 1;
  min-width: 0;
}
.online-identity-card {
  padding: 12px;
  margin-bottom: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.online-title {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 10px;
  font-size: 13px;
  color: #1e293b;
}
.online-title i {
  color: #008b4b;
}
.stack-field {
  margin-bottom: 12px;
}
.stack-field:last-child {
  margin-bottom: 0;
}
.field-top-label {
  font-size: 13px;
  font-weight: 500;
  color: #475569;
  margin-bottom: 6px;
}
.duplicate-form {
  margin-top: 18px;
}
@media (max-width: 1180px) {
  .lead-columns {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 520px) {
  .lead-columns .form-col-box,
  .form-head-sub {
    min-width: 0;
    overflow-wrap: anywhere;
  }
  .online-title,
  .name-field,
  .customer-section-title,
  .linked-cust-bar {
    flex-wrap: wrap;
    height: auto;
  }
  .name-field .el-input {
    flex: 1 1 100%;
  }
  .lead-columns ::v-deep .el-form-item__label {
    float: none;
    width: auto !important;
    text-align: left;
  }
  .lead-columns ::v-deep .el-form-item__content {
    margin-left: 0 !important;
  }
}
</style>
