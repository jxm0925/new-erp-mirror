<!--
Design reference: D:\codex-introduce\new_erp\docs\product-design\phase6-order\phase6-order-add-edit.png
Design status: 已按用户要求重排（紧凑、自适应、结构清晰）：订单信息 / 客户与收货 / 订单行 / 物流·提醒·合同 四段式；去掉订单行“长度下料要求”。
Do not change layout without approval.
-->
<template>
  <section class="sales-form-page">
    <product-sku-picker ref="productSkuPicker" @select="applyPicker" />
    <customer-picker v-if="!customerLocked && canQueryCustomers" ref="customerPicker" @select="applyCustomer" />
    <crm-identity-review-dialog ref="identityReview" />
    <entity-detail-dialog-host entity="opportunity" v-if="form.opportunity_id && (!$can || $can('crm.opportunity.view'))" ref="sourceOpportunityDetail" />
    <warehouse-manager-picker :visible.sync="salesUserPickerVisible" title="选择销售人员" scope="sales" :current="selectedSalesUser" @selected="applySalesUser" />
    <sales-carrier-picker :visible.sync="carrierPickerVisible" :current="selectedCarrier" @selected="applyCarrier" />
    <order-edit-impact-dialog
      :visible.sync="impactDialogVisible"
      :changes="impactPreview.changes"
      :approvals="impactPreview.approvals"
      :approval-reasons="impactPreview.approvalReasons"
      :summary="impactPreview.summary"
      :level="impactPreview.level"
      :candidate-version="impactPreview.candidateVersion"
      :effective-version="impactPreview.effectiveVersion"
      :effect-summary="impactPreview.effectSummary"
      :reason.sync="impactReason"
      :submitting="impactSubmitting"
      :submit-error="impactSubmitError"
      :selection-groups="impactPreview.productionSelectionGroups || []"
      :selection-errors="impactPreview.productionSelectionErrors || []"
      :quantity-adjustments="impactPreview.quantityAdjustments || []"
      :can-submit="impactPreview.canSubmit !== false"
      :previewing="impactRechecking"
      @back="impactDialogVisible = false"
      @submit="submitImpactPreview"
      @choose-production-units="chooseProductionUnits"
    />
    <system-record-picker :visible.sync="productionUnitPicker.visible" :request="loadChangeProductionUnits" :params="productionUnitPicker.params" :columns="productionUnitColumns" :config="productionUnitPicker.config" :multiple="true" :required-count="productionUnitPicker.requiredCount" :max-count="productionUnitPicker.maxCount" :selectable="productionUnitSelectable" :required-selection="productionUnitRequired" :value="productionUnitPicker.value" :label="productionUnitLabel" @confirm="applyProductionUnitSelection" />

    <header class="form-toolbar hero-top-bar">
      <div class="toolbar-title">
        <button type="button" class="back-btn" :title="returnLabel" @click="$router.push(returnPath)"><i class="el-icon-back" /></button>
        <div class="toolbar-title-meta">
          <div class="toolbar-crumb">销售管理 / 销售订单 / <span>{{ platformPaymentOnly ? '核对平台付款' : (isEdit ? '编辑订单' : '新增订单') }}</span></div>
          <div class="toolbar-heading-row">
            <h1 class="main-title">{{ platformPaymentOnly ? '核对平台付款' : (isEdit ? '编辑销售订单' : '新增销售订单') }}</h1>
            <span v-if="form.sales_order_no" class="order-no-pill"><i class="pill-dot" />{{ form.sales_order_no }}</span>
            <span class="order-stage-pill" :class="{ 'is-confirmed': isConfirmedEdit }">
              {{ platformPaymentOnly ? '平台款核对' : (isConfirmedEdit ? `正式变更 · V${editOrderMeta.business_version || 1}` : (isEdit ? '草稿编辑中' : '草稿录制中')) }}
            </span>
          </div>
        </div>
      </div>
      <div v-if="!platformPaymentOnly" class="toolbar-kpi-capsule">
        <div class="kpi-mini-item">
          <span class="kpi-mini-icon"><i class="el-icon-s-order" /></span>
          <div class="kpi-mini-body">
            <span class="kpi-mini-label">订单明细</span>
            <span class="kpi-mini-val"><strong>{{ form.lines.length }}</strong> 行 · 共 <strong>{{ totalQty }}</strong> 件</span>
          </div>
        </div>
        <span class="kpi-mini-divider" />
        <div class="kpi-mini-item">
          <span class="kpi-mini-icon is-emerald"><i class="el-icon-box" /></span>
          <div class="kpi-mini-body">
            <span class="kpi-mini-label">备货组成</span>
            <span class="kpi-mini-val">需生产 <strong>{{ productionLineCount }}</strong> 行 · 外购 <strong>{{ purchaseLineCount }}</strong> 行</span>
          </div>
        </div>
        <span class="kpi-mini-divider" />
        <div class="kpi-mini-item">
          <span class="kpi-mini-icon is-emerald"><i class="el-icon-wallet" /></span>
          <div class="kpi-mini-body">
            <span class="kpi-mini-label">订单应收总额</span>
            <span class="kpi-mini-val summary-amount">{{ money(totalAmount) }}</span>
          </div>
        </div>
      </div>
      <div class="toolbar-actions">
        <el-button v-if="!isEdit && !platformPaymentOnly && $can('ai.workspace.use')" size="small" icon="el-icon-magic-stick" class="ai-order-action" :disabled="saveBusy || opportunityContextLoading" @click="openAiOrderAssistant">AI 辅助配单</el-button>
        <el-button size="small" @click="$router.push(returnPath)">{{ returnLabel }}</el-button>
        <el-button v-if="canEditOrder" size="small" class="btn-emerald-plain" :disabled="saveBusy" @click="save(false)">{{ isConfirmedEdit ? '保存修改' : '保存草稿' }}</el-button>
        <el-button v-if="canEditOrder && !isConfirmedEdit && ($can('sales_order.submit_confirmation') || $can('sales_order.formal_confirm'))" size="small" type="success" icon="el-icon-check" class="btn-emerald-primary" :disabled="saveBusy" @click="save(true)">保存并确认</el-button>
      </div>
    </header>

    <div v-if="!isEdit || canEditOrder || platformPaymentOnly" v-loading="aiPrefilling" class="form-body">
      <div v-if="aiPrefill && !isEdit && !platformPaymentOnly" class="ai-prefill-banner" role="status">
        <div><strong>已由 AI 预填 {{ aiPrefill.count }} 项（仅填入表单，尚未保存）</strong>，请核对含税单价、要求交期与收货信息后手动点击保存</div>
        <el-button size="small" :disabled="saveBusy" @click="clearAiPrefill">清空本次预填</el-button>
      </div>
      <!-- 按受影响主子工单实际工时及财务影响判断审核 -->
      <div v-if="!platformPaymentOnly && editStageTip" :class="['stage-tip', `stage-tip--${editStageTip.type}`]">
        <i :class="editStageTip.icon" />
        <span>{{ editStageTip.text }}</span>
      </div>

      <div :class="{ 'top-grid': !platformPaymentOnly }">
        <section ref="基本信息" class="panel order-basic-card">
          <div class="panel-header">
            <div class="panel-title-wrap">
              <h3>订单核心信息</h3>
            </div>
          </div>

          <div class="basic-layers">
            <div class="layer-block">
              <div class="layer-heading">
                <span class="layer-dot is-emerald" />
                <span>单据归属与渠道信息</span>
              </div>
              <div class="field-grid grid-cols-4">
                <div class="field">
                  <label>订单号 <span v-if="form.sales_order_no" class="field-label-tag">已预占</span></label>
                  <el-input :value="form.sales_order_no || '保存后系统生成'" size="small" disabled class="erp-system-number" />
                </div>
                <order-field v-bind="errorField('origin_order_no')" class="field">
                  <label for="sales-original-order-no" :class="{ required: isOnlinePlatform }">原始单号</label>
                  <el-input id="sales-original-order-no" v-model.trim="form.origin_order_no" size="small" maxlength="120" :placeholder="isOnlinePlatform ? '请填写原始单号' : '原始单号（选填）'" :required="isOnlinePlatform" :disabled="platformPaymentOnly" />
                </order-field>
                <order-field v-bind="errorField('order_time')" v-if="!platformPaymentOnly" class="field">
                  <label class="required">下单时间</label>
                  <el-date-picker ref="orderTime" v-model="form.order_time" type="datetime" size="small" value-format="yyyy-MM-dd HH:mm:ss" placeholder="选择下单时间" @focus="bindOrderTimeNow" @click.native="bindOrderTimeNow" />
                </order-field>
                <order-field v-bind="errorField('sales_user_legacy_id')" v-if="!platformPaymentOnly" class="field">
                  <label class="required">销售人员</label>
                  <el-input :value="selectedSalesUser && (selectedSalesUser.nickname || selectedSalesUser.username)" size="small" readonly :disabled="salesUserLocked" placeholder="请选择销售" suffix-icon="el-icon-search" @focus="openSalesUserPicker" @click.native="openSalesUserPicker" />
                  <span v-if="effectiveDelegatedSalesUser" class="platform-inline-meta">代班办理，销售归属{{ effectiveDelegatedSalesUser.nickname }}</span>
                </order-field>
                <div v-if="!platformPaymentOnly" class="field">
                  <label class="required">订单来源</label>
                  <el-select v-model="form.order_source" size="small" :disabled="!!form.opportunity_id">
                    <el-option label="销售订单" value="manual" />
                    <el-option label="历史迁移" value="legacy_sync" />
                    <el-option label="线索转单" value="crm_clue" />
                  </el-select>
                  <el-button v-if="sourceOpportunity.id && (!$can || $can('crm.opportunity.view'))" type="text" size="mini" class="source-opportunity-link" @click="$refs.sourceOpportunityDetail.open(form.opportunity_id)">来源商机：{{ sourceOpportunity.name || sourceOpportunity.opportunity_no }}</el-button>
                  <span v-else-if="form.opportunity_id" class="platform-inline-meta">来源商机 #{{ form.opportunity_id }}</span>
                </div>
                <div v-if="!platformPaymentOnly" class="field">
                  <label>贸易类型</label>
                  <el-radio-group v-model="form.trade_type" size="small" class="erp-segmented-radio" @change="handleTradeTypeChange">
                    <el-radio-button label="domestic">内贸订单</el-radio-button>
                    <el-radio-button label="foreign">外贸出口</el-radio-button>
                  </el-radio-group>
                </div>
                <div class="field span-2" :class="{ 'invalid-channel': fieldErrors.platform || fieldErrors.platform2 }">
                  <label class="required">成交平台与子渠道</label>
                  <div class="platform-inline-row">
                    <el-input v-if="platformPaymentOnly" :value="editOrderMeta.platform_label" size="small" disabled class="platform-select-item" />
                    <template v-else>
                      <order-field v-bind="errorField('platform')" class="platform-select-item">
                        <el-select v-model="form.platform" size="small" filterable :placeholder="form.trade_type === 'foreign' ? '国外交易平台' : '国内交易平台'" clearable @change="handlePlatformChange">
                          <el-option v-for="item in platformOptions" :key="item.id" :label="item.name" :value="String(item.id)" />
                        </el-select>
                      </order-field>
                      <order-field v-if="platformChildrenOptions.length" v-bind="errorField('platform2')" class="platform-select-item">
                        <el-select v-model="form.platform2" size="small" filterable placeholder="请选择子平台（必选）" clearable @change="resetPlatformPaymentCheck">
                          <el-option v-for="item in platformChildrenOptions" :key="item.id" :label="item.name" :value="String(item.id)" />
                        </el-select>
                      </order-field>
                    </template>
                    <order-field v-if="isOnlinePlatform || platformPaymentOnly" v-bind="errorField('platform_payment_confirmed')" class="platform-payment-field">
                      <div class="platform-payment-inline">
                        <el-checkbox v-model="platformPaymentChecked" :disabled="!canCheckPlatformPayment || saving || platformPaymentSaving">已核对买家在平台付清</el-checkbox>
                        <span class="platform-inline-meta">应收 <strong class="platform-amount">{{ money(platformPaymentAmount) }}</strong></span>
                        <span v-if="platformPaymentDisabledReason" class="platform-inline-meta">{{ platformPaymentDisabledReason }}</span>
                        <span v-else-if="platformPaymentAutoReset && !platformPaymentChecked && !fieldErrors.platform_payment_confirmed" class="platform-inline-meta platform-reset-tip" role="status">金额或平台信息已变更，请重新勾选确认</span>
                        <el-button v-if="standalonePlatformPayment && canCheckPlatformPayment" size="mini" type="success" class="btn-emerald-primary platform-save-btn" :loading="platformPaymentSaving" :disabled="saving || !platformPaymentChoiceChanged" @click="savePlatformPayment">{{ !platformPaymentChecked && savedPlatformReceipt ? '撤销原核对' : '保存核对' }}</el-button>
                      </div>
                    </order-field>
                  </div>
                </div>
              </div>
            </div>

            <div v-if="!platformPaymentOnly" class="layer-block layer-recessed">
              <div class="layer-heading">
                <span class="layer-dot is-amber" />
                <span>收款条款与交期控制</span>
              </div>
              <div class="field-grid grid-cols-4">
                <order-field v-bind="errorField('payment_method_id')" class="field">
                  <label class="required">付款方式</label>
                  <el-select v-model="form.payment_method_id" size="small" placeholder="请选择付款方式" clearable>
                    <el-option v-for="item in payTypeOptions" :key="item.id" :label="item.name" :value="String(item.id)" />
                  </el-select>
                </order-field>
                <order-field v-bind="errorField('funding_policy_id')" class="field">
                  <label>付款条件</label>
                  <el-select v-model="form.funding_policy_id" size="small" placeholder="请选择付款条件">
                    <el-option v-for="item in selectableFundingPolicies" :key="item.id" :label="item.policy_name" :value="item.id" />
                  </el-select>
                </order-field>
                <order-field v-bind="errorField('agreed_deposit_amount')" class="field">
                  <label>
                    <span>约定定金</span>
                    <span v-if="depositSupported && !depositEdited" class="field-label-tag">默认 {{ defaultDepositText }}</span>
                    <el-button v-if="depositSupported && depositEdited" type="text" size="mini" class="label-inline-btn" @click="resetDeposit">恢复默认</el-button>
                  </label>
                  <div v-if="depositSupported" class="input-addon">
                    <span class="addon">{{ currencyMark }}</span>
                    <el-input-number :value="depositInput" size="small" :min="0" :precision="2" :controls="false" placeholder="与客户约定的定金" @change="changeDeposit" />
                  </div>
                  <el-input v-else :value="effectiveFundingPolicy ? '全额付款无需定金' : '未选择付款条件'" size="small" disabled />
                </order-field>
                <order-field v-bind="errorField('required_delivery_date')" class="field">
                  <label>要求交期</label>
                  <el-date-picker v-model="form.required_delivery_date" :class="{ 'ai-review-field': aiPrefill && !form.required_delivery_date }" size="small" value-format="yyyy-MM-dd" placeholder="选择日期" />
                </order-field>
                <div v-if="creditShipmentHint" class="field span-full credit-hint" role="status">{{ creditShipmentHint }}</div>
                <div class="field span-2">
                  <label>加急 / 延期设置</label>
                  <div class="switch-card-pair">
                    <div class="switch-card" :class="{ 'is-urgent-on': form.is_urgent }">
                      <span class="switch-card-title" :title="priorityRule(2).description">{{ priorityRule(2).label }}</span>
                      <el-switch v-model="form.is_urgent" active-color="#ef4444" />
                    </div>
                    <div class="switch-card" :class="{ 'is-delay-on': form.is_delay }">
                      <span class="switch-card-title" :title="priorityRule(4).description">{{ priorityRule(4).label }}</span>
                      <el-switch v-model="form.is_delay" active-color="#008b4b" />
                    </div>
                  </div>
                </div>
                <order-field v-bind="errorField('delay_date')" class="field span-2">
                  <label>延期发货日期</label>
                  <el-date-picker v-model="form.delay_date" size="small" value-format="yyyy-MM-dd" :disabled="!form.is_delay" placeholder="开启延期后选择" />
                </order-field>
                <div class="field span-full">
                  <label>订单备注</label>
                  <el-input v-model="form.remark" size="small" maxlength="200" show-word-limit placeholder="填写整单生产、包装或商务注意事项（选填）" />
                </div>
              </div>
            </div>
          </div>
        </section>

        <section v-if="!platformPaymentOnly" ref="客户与收货" class="panel customer-card">
          <div class="panel-header">
            <div class="panel-title-wrap">
              <h3>客户与收货档案</h3>
            </div>
          </div>
          <div class="customer-body">
            <div class="field-grid grid-cols-2">
              <order-field v-bind="errorField('customer_id')" class="field span-2">
                <label class="required">客户名称</label>
                <el-input v-if="customerLocked" :value="form.customer_name" size="small" prefix-icon="el-icon-lock" placeholder="商机关联客户" readonly disabled />
                <div v-else class="inline-pair">
                  <el-input :value="form.customer_name" size="small" placeholder="点击选择客户" readonly @click.native="openCustomerPicker" />
                  <el-button size="small" plain type="success" class="btn-emerald-plain" @click="openCustomerPicker">选择客户</el-button>
                </div>
              </order-field>
              <div class="field">
                <label>客户类型</label>
                <el-radio-group v-model="form.customer_kind" size="small" class="erp-segmented-radio">
                  <el-radio-button label="individual">个人买家</el-radio-button>
                  <el-radio-button label="enterprise">企业单位</el-radio-button>
                </el-radio-group>
              </div>
              <order-field v-bind="errorField('platform_buyer_id')" class="field">
                <label>平台买家 ID</label>
                <el-input v-model.trim="form.platform_buyer_id" size="small" placeholder="选填，个人客户查重" />
              </order-field>
              <order-field v-bind="errorField('contact_name')" class="field">
                <label>收货联系人</label>
                <el-input v-model="form.contact_name" size="small" placeholder="企业联系人或收件人" @input="detachChangedAddress" />
              </order-field>
              <order-field v-bind="errorField('customer_phone')" class="field">
                <label>联系电话</label>
                <el-input v-model="form.customer_phone" :class="{ 'ai-review-field': aiPrefill }" size="small" placeholder="手机或固话" @input="detachChangedAddress" />
              </order-field>
              <order-field v-bind="errorField('shipping_region_id')" class="field span-full">
                <label :class="{ required: requiresDelivery }">收货省 / 市 / 区</label>
                <customer-region-select
                  v-model="form.shipping_region_id"
                  :use-default-country="form.trade_type === 'domestic'"
                  :default-country-id="form.trade_type === 'domestic' ? salesRules.default_country_id : null"
                  :columns="4"
                  :disabled="!canEditOrder || opportunityContextLoading"
                  :legacy-label="legacyRegionHint"
                  @input="detachChangedAddress"
                  @path-change="onRegionPathChange"
                />
              </order-field>
              <order-field v-bind="errorField('shipping_detail_address')" class="field span-full">
                <label :class="{ required: requiresDelivery }">详细地址（街道/门牌号）</label>
                <el-input v-model.trim="form.shipping_detail_address" size="small" maxlength="400" :disabled="!canEditOrder || opportunityContextLoading" placeholder="填写街道、路名、门牌号、园区/楼栋等（不含省市区）" @input="detachChangedAddress" />
              </order-field>
            </div>
          </div>
        </section>
      </div>

      <section
        v-if="!platformPaymentOnly"
        ref="订单行"
        class="panel order-lines"
        :class="{ 'precheck-focus': $route.query.focus === 'lines' || String($route.query.focus || '').startsWith('lines.') }"
      >
        <div class="panel-header">
          <div class="panel-title-wrap">
            <h3>订单行明细 <span class="count-pill">{{ form.lines.length }} 行</span></h3>
          </div>
          <div v-if="canEditOrder" class="panel-actions">
            <el-button size="small" icon="el-icon-document-copy" :disabled="!form.lines.length" @click="copyLine">复制当前行</el-button>
            <el-button size="small" type="success" icon="el-icon-plus" @click="addLine">添加订单行</el-button>
          </div>
        </div>
        <order-field v-if="fieldErrors.lines" class="lines-error" v-bind="errorField('lines')" tabindex="-1" />
        <div class="order-line-strips">
          <article
            v-for="(row, $index) in form.lines"
            :key="lineKey(row)"
            class="order-line-strip"
            :class="{ 'is-selected': selectedLine === row, 'is-expanded': isLineExpanded(row), 'is-invalid': invalidLineKeys.has(lineKey(row)) }"
            :data-line-uuid="lineKey(row)"
            @click="selectLine(row)"
          >
            <div class="strip-main">
              <order-field v-bind="errorField('sku_id', row)" class="strip-choice">
                <div class="strip-product">
                  <span class="strip-index">{{ String($index + 1).padStart(2, '0') }}</span>
                  <template v-if="row.product_name">
                    <div class="strip-thumbnail">
                      <el-image v-if="lineSnapshotImage(row)" :src="ossImageThumbUrl(lineSnapshotImage(row), { width: 96 })" :preview-src-list="[legacyMediaUrl(lineSnapshotImage(row))]" fit="contain" :alt="row.product_name">
                        <span slot="placeholder" class="product-image-state"><i class="el-icon-loading" aria-label="图片加载中" /></span>
                        <span slot="error" class="product-image-state"><i class="el-icon-box" aria-label="图片加载失败" /></span>
                      </el-image>
                      <i v-else class="el-icon-box" />
                    </div>
                    <div class="strip-identity">
                      <div class="strip-name">
                        <button type="button" :title="row.product_name" :disabled="!canEditOrder" @click="openProductPicker(row)">{{ row.product_name }}</button>
                        <span v-if="row.product_code_snapshot" class="strip-code" :title="row.product_code_snapshot">{{ row.product_code_snapshot }}</span>
                      </div>
                      <button
                        type="button"
                        class="strip-spec"
                        :class="{ 'sku-prompt': !row.sku_name }"
                        :title="[row.sku_name, row.spec_text_snapshot].filter(Boolean).join(' · ') || '选择规格'"
                        :disabled="!canEditOrder"
                        @click="openSkuPicker(row)"
                      >
                        {{ stripSkuName(row) }}
                        <span v-if="row.sku_id && lineNeedsItem(row)" class="strip-item" :title="lineItemTitle(row)">· {{ row.item_match_status === 'matched' ? row.item_code_preview || row.item_name : '待匹配' }}</span>
                        <span v-if="row.is_customized || row.is_special_customized" class="strip-tag is-custom">定制</span>
                        <span v-for="option in lineOptionTags(row)" :key="option.code" class="strip-tag is-electric" :title="option.name ? option.name + '：' + option.text : option.text">{{ option.short }}</span>
                      </button>
                    </div>
                  </template>
                  <div v-else class="strip-draft">
                    <button type="button" :disabled="!canEditOrder" @click="openProductPicker(row)">+ 选择产品</button>
                    <button type="button" :disabled="!canEditOrder" @click="openSkuPicker(row)">+ 选择规格</button>
                  </div>
                </div>
              </order-field>

              <div v-if="row.sku_id || row.product_id" class="strip-signals">
                <div v-for="signal in lineSignals(row)" :key="signal.label" class="strip-signal">
                    <span>{{ signal.label }}</span>
                  <div class="signal-value" :class="signal.tone">
                    <strong :class="{ 'with-dot': signal.dot }" :title="signal.title">{{ signal.text }}</strong>
                    <small v-if="signal.note">{{ signal.note }}</small>
                    <button
                      v-if="signal.price > 0"
                      type="button"
                      class="signal-price"
                      :disabled="!canEditOrder"
                      :title="canEditOrder ? '点击套用指导价' : '指导价'"
                      @click="applyReferencePrice(row)"
                    >指导 {{ money(signal.price) }}</button>
                  </div>
                </div>
              </div>
              <div v-else class="strip-signals is-empty">选品后自动带出可用库存、履约建议与参考价</div>

              <div class="strip-math">
                <order-field v-bind="errorField('order_qty', row)">
                  <div class="strip-input">
                    <el-input
                      v-model="row.order_qty"
                      size="small"
                      inputmode="decimal"
                      aria-label="销售数量"
                      :disabled="!canEditOrder"
                      @focus="selectLine(row)"
                      @input="recalc"
                      @change="normalizeLineQuantity(row)"
                    />
                    <span class="strip-unit" :title="salesUnitName(row)">{{ salesUnitName(row) }}</span>
                  </div>
                </order-field>
                <span class="strip-symbol">×</span>
                <order-field v-bind="errorField('unit_price', row)">
                  <div class="strip-input" :title="row.line_type === 'deduction' ? '扣减金额，填正数自动减钱' : '销售单价'">
                    <span class="strip-currency">{{ currencyMark }}</span>
                    <erp-money-input
                      v-model="row.unit_price"
                      size="small"
                      inputmode="decimal"
                      :aria-label="row.line_type === 'deduction' ? '扣减金额' : '销售单价'"
                      :class="{ 'ai-review-field': aiPrefill && linePriceEmpty(row) }"
                      :disabled="!canEditOrder"
                      placeholder="填写单价"
                      @focusin.native="selectLine(row)"
                      @input="recalc"
                      @change="normalizeLinePrice(row)"
                    />
                  </div>
                </order-field>
                <span class="strip-symbol">→</span>
                <strong class="strip-subtotal" :class="{ 'is-pending': linePriceEmpty(row), 'is-deduction': row.line_type === 'deduction' }" :title="lineAmountText(row)">{{ lineAmountText(row) }}</strong>
              </div>

              <div class="strip-ops">
                <button type="button" class="strip-drawing-count" :class="{ 'has-files': totalLineDrawingCount(row) }" title="展开图纸资料" @click="openLineDetail(row)">图纸 {{ totalLineDrawingCount(row) }}</button>
                <button type="button" class="strip-toggle" :aria-expanded="String(isLineExpanded(row))" @click="toggleLineDetail(row)">{{ isLineExpanded(row) ? '收起' : '配置' }}</button>
                <button type="button" class="strip-remove" title="删除订单行" aria-label="删除订单行" :disabled="!canEditOrder" @click.stop="removeLine($index)"><i class="el-icon-delete" /></button>
              </div>
            </div>

            <div v-if="isLineExpanded(row)" class="strip-config">
              <div v-if="needsBomSwitch(row)" class="strip-conversion">
                当前 SKU 已启用 BOM 选配，原商品选配仅供查阅。
                <el-button v-if="canEditOrder && !isConfirmedEdit" type="text" size="small" @click="useCurrentBom(row)">改用当前 BOM 选配</el-button>
              </div>
              <div class="strip-config-fields" :class="{ 'has-custom': row.is_customized || row.is_special_customized, 'has-options': lineOptionDefinitions(row).length }">
                <template v-if="!needsBomSwitch(row) && lineOptionDefinitions(row).length">
                  <order-field v-bind="errorField('bom:' + option.option_code, row)" v-for="option in lineOptionDefinitions(row)" :key="option.option_code" class="field">
                    <label :class="{ required: option.is_required }">{{ option.option_name }}</label>
                    <el-input
                      v-if="option.allow_custom && !option.option_values.length"
                      :value="bomOptionValue(row, option)"
                      size="small" :disabled="!canEditOrder" maxlength="100"
                      :placeholder="'请输入' + option.option_name"
                      @input="configureBomOptions(row, { code: option.option_code, value: $event })"
                    />
                    <el-select
                      v-else
                      :value="bomOptionValue(row, option)"
                      size="small"
                      :aria-label="option.option_name"
                      :title="bomOptionValue(row, option)"
                      :disabled="!canEditOrder"
                      :clearable="!option.default_value"
                      :filterable="!!option.allow_custom"
                      :allow-create="!!option.allow_custom"
                      :default-first-option="!!option.allow_custom"
                      :placeholder="option.allow_custom ? '选择或输入' : '请选择'"
                      popper-class="sales-bom-options"
                      @input="configureBomOptions(row, { code: option.option_code, value: $event })"
                    >
                      <el-option v-for="value in option.option_values" :key="value" :label="value" :value="value" />
                    </el-select>
                  </order-field>
                </template>
                <template v-if="!row.bom_option_definitions_preview.length">
                  <order-field v-if="!row.custom_options.length || lineSupportsElectric(row)" v-bind="errorField('electric', row)" class="field">
                    <label :class="{ required: lineElectricRequired(row) }">工作电压</label>
                    <el-select v-model="row.electric" size="small" clearable :disabled="!canEditOrder || !lineSupportsElectric(row)" :placeholder="lineSupportsElectric(row) ? '请选择电压' : '无需配置'" @change="configureBomOptions(row)">
                      <el-option v-for="option in lineElectricOptions(row)" :key="option" :label="option" :value="option" />
                    </el-select>
                  </order-field>
                  <order-field v-if="!row.custom_options.length || lineSupportsNeedPump(row)" v-bind="errorField('need_pump', row)" class="field">
                    <label :class="{ required: lineNeedPumpRequired(row) }">原水泵控制</label>
                    <el-select v-model="row.need_pump" size="small" clearable :disabled="!canEditOrder || !lineSupportsNeedPump(row)" :placeholder="lineSupportsNeedPump(row) ? '请选择' : '无需配置'" @change="configureBomOptions(row)">
                      <el-option label="需要控制水泵" :value="true" />
                      <el-option label="不需要控制水泵" :value="false" />
                    </el-select>
                  </order-field>
                </template>
                <order-field v-bind="errorField('valid_days', row)" class="field">
                  <label>报价有效期</label>
                  <el-input v-model="row.configuration_snapshot.valid_days" size="small" :disabled="!canEditOrder" maxlength="120" placeholder="如 60天" />
                </order-field>
                <order-field v-bind="errorField('customization_description', row)" v-if="row.is_customized || row.is_special_customized" class="field">
                  <label :class="{ required: row.is_special_customized }">定制说明{{ row.is_special_customized ? (legacyDescriptionLocked(row) ? '（只读）' : '（历史记录待补充）') : '' }}</label>
                  <el-input
                    :value="row.customization_description"
                    size="small"
                    type="textarea"
                    :autosize="{ minRows: 1, maxRows: 5 }"
                    :maxlength="2000"
                    :readonly="legacyDescriptionLocked(row)"
                    :disabled="!canEditOrder || !isPhysicalLine(row)"
                    placeholder="填写客户的定制要求"
                    @input="setCustomizationDescription(row, $event)"
                  />
                </order-field>
                <order-field v-bind="errorField('remark', row)" class="field strip-remark">
                  <label>行备注</label>
                  <el-input v-model="row.remark" size="small" :disabled="!canEditOrder" placeholder="包装、备货或交付要求" />
                </order-field>
                <div class="strip-custom">
                  <span v-if="row.is_special_customized" class="strip-tag is-custom">历史记录</span>
                  <template v-else>
                    <span>定制: {{ row.is_customized ? '开' : '关' }}</span>
                    <el-switch v-model="row.is_customized" :disabled="!canEditOrder || !isPhysicalLine(row)" active-color="#008b4b" aria-label="定制" @change="changeCustomization(row)" />
                  </template>
                  <span v-if="lineCapabilities(row).delivery_inspection_required" class="strip-tag is-custom">需交付前检验</span>
                </div>
              </div>
              <sales-order-bom-preview
                v-if="canEditOrder && row.sku_id && row.bom_option_definitions_preview.length && !needsBomSwitch(row)"
                :line="row"
                :order-id="form.id"
              />
              <div v-if="lineNeedsItem(row) && row.item_match_status === 'matched' && Number(fulfillmentFactor(row)) > 0" class="strip-conversion">
                库存换算：1 {{ salesUnitName(row) }} = {{ fulfillmentFactor(row).toLocaleString('zh-CN', { maximumFractionDigits: 6 }) }} {{ itemBaseUnitName(row) }} · 基本需求量 {{ itemBaseRequiredQty(row) }} {{ itemBaseUnitName(row) }}
              </div>

              <order-field v-if="errorField('drawings', row).message" v-bind="errorField('drawings', row)" tabindex="-1" />
              <sales-order-confirmed-drawings
                inline
                class="strip-drawings-bar"
                :line="row"
                :order-id="form.id"
                :other-line-drawings="otherLineDrawings(row)"
                :customer-id="form.customer_id"
                :opportunity-id="form.opportunity_id"
                :editable="canEditOrder"
                :frozen-sources="frozenDrawingSources"
                @change="setConfirmedDrawings(row, $event)"
              >
                <strong slot="heading" class="strip-drawings-title"><i class="el-icon-paperclip" /> 图纸资料</strong>
                <span v-if="!totalLineDrawingCount(row)" class="strip-drawings-empty">暂无图纸或技术资料</span>
                <span v-for="(file, fileIdx) in files(row)" :key="'file-' + (file.uid || fileIdx)" class="drawing-pill">
                  <span class="drawing-tag">{{ lineFileLabel(file) }}</span>
                  <span class="drawing-name" :title="file.file_name">{{ file.file_name }}</span>
                  <span v-if="file.is_main" class="drawing-tag is-confirmed">主图</span>
                  <button v-if="file.can_preview === true" type="button" @click.stop="previewAttachment(file)">预览</button>
                  <button v-if="file.can_download !== false" type="button" @click.stop="downloadAttachment(file)">下载</button>
                  <button v-if="canEditOrder && !file.is_main" type="button" @click.stop="setMainFile(row, file)">设为主图</button>
                  <button v-if="canDeleteAttachment(file)" type="button" class="drawing-remove" :disabled="deletingFiles.includes(file) || saving" @click.stop="removeLineFile(row, file)">删除</button>
                </span>
                <template slot="actions" slot-scope="{ openPicker }">
                  <div v-if="canEditOrder" class="strip-drawing-actions">
                    <el-select v-if="canUploadAttachment" v-model="fileCategory" class="strip-category" size="small" aria-label="图纸类型" :title="lineAttachmentRule.title">
                      <el-option v-for="rule in lineAttachmentRules" :key="rule.type" :label="rule.label" :value="rule.label" :disabled="rule.disabled" />
                    </el-select>
                    <el-button size="small" :disabled="!form.customer_id" :title="form.customer_id ? '关联客户确认图纸' : '请先选择客户'" @click="openPicker">关联客户确认图纸</el-button>
                    <el-upload v-if="canUploadAttachment" action="#" :disabled="lineAttachmentRule.disabled" :accept="lineAttachmentRule.accept" :auto-upload="false" :show-file-list="false" :on-change="file => addLineFileForRow(file, row)">
                      <el-button size="small" type="success" icon="el-icon-plus" :disabled="lineAttachmentRule.disabled" :title="lineAttachmentRule.title">{{ lineAttachmentRule.button }}</el-button>
                    </el-upload>
                    <small v-if="canUploadAttachment" class="strip-upload-hint" :title="lineAttachmentRule.title">{{ lineAttachmentRule.hint }}</small>
                  </div>
                </template>
              </sales-order-confirmed-drawings>
            </div>
          </article>
        </div>

        <div class="line-total-bar">
          <div class="line-metrics">
            <span>总数量 <strong>{{ totalQty }}</strong></span>
            <span>需生产 <strong>{{ productionLineCount }}</strong> 行</span>
            <span>外购备货 <strong>{{ purchaseLineCount }}</strong> 行</span>
            <span>{{ form.is_customized || form.is_special_customized ? '包含定制' : '标准产品' }}</span>
            <span>待补资料 <strong>{{ missingDataCount }}</strong> 行</span>
          </div>
          <div class="total-amount">订单应收总额 <strong>{{ money(totalAmount) }}</strong></div>
        </div>
      </section>

      <div v-if="!platformPaymentOnly" class="extra-grid">
        <section ref="外贸物流" class="panel logistics-card">
          <div class="panel-header">
            <div class="panel-title-wrap">
              <h3>物流{{ form.trade_type === 'foreign' ? '与外贸船务' : '与发货安排' }}</h3>
            </div>
          </div>
          <div class="field-grid grid-cols-3 compact">
            <order-field v-bind="errorField('default_carrier_id')" class="field span-2">
              <label>客户指定物流</label>
              <div class="inline-pair">
                <el-input :value="selectedCarrier && selectedCarrier.name" size="small" readonly placeholder="选填，发货时预填快递公司" suffix-icon="el-icon-search" @focus="carrierPickerVisible = true" @click.native="carrierPickerVisible = true" />
                <el-button v-if="form.carrier_id" size="small" type="text" @click="clearCarrier">清除</el-button>
              </div>
            </order-field>
            <div class="field">
              <label>是否客户自提</label>
              <div class="inline-switch-box">
                <span>工厂自提</span>
                <el-switch v-model="form.shipping_snapshot.is_self_pickup" active-color="#008b4b" />
              </div>
            </div>
            <div class="field span-full">
              <label>客户物流备注</label>
              <el-input v-model="form.shipping_snapshot.customer_logistics_note" size="small" placeholder="客户指定承运方式、运输注意事项" />
            </div>
            <template v-if="form.trade_type === 'foreign'">
              <div class="field span-full foreign-divider">
                <span>🌐 外贸船务与关务参数</span>
              </div>
              <div class="field"><label>件数（PCS）</label><el-input v-model="form.logistics_snapshot.pcs" size="small" placeholder="件数" /></div>
              <div class="field"><label>毛重（KG）</label><el-input v-model="form.logistics_snapshot.gw" size="small" placeholder="毛重" /></div>
              <div class="field"><label>体积（CBM）</label><el-input v-model="form.logistics_snapshot.vol" size="small" placeholder="体积" /></div>
              <div class="field"><label>截单时间（SI）</label><el-date-picker v-model="form.logistics_snapshot.si_date" size="small" value-format="yyyy-MM-dd" placeholder="选择日期" /></div>
              <div class="field"><label>截关时间（CY）</label><el-date-picker v-model="form.logistics_snapshot.cy_date" size="small" value-format="yyyy-MM-dd" placeholder="选择日期" /></div>
              <div class="field"><label>货好时间</label><el-date-picker v-model="form.logistics_snapshot.cargo_ready_date" size="small" value-format="yyyy-MM-dd" placeholder="Cargo Ready" /></div>
            </template>
          </div>
        </section>

        <section ref="订单共享" class="panel reminder-card">
          <div class="panel-header">
            <div class="panel-title-wrap">
              <h3>订单协同共享</h3>
            </div>
            <el-switch v-model="form.is_share" active-color="#008b4b" @change="handleShareToggle" />
          </div>
          <div class="share-card-body">
            <div class="field">
              <label>已授权共享人员 ({{ form.share_user.length }} 人)</label>
              <div class="share-line">
                <el-tag v-for="id in form.share_user" :key="id" size="small" closable class="share-user-pill" @close="removeShareUser(id)">
                  <span class="share-avatar">{{ String(shareUserName(id) || '销').slice(0, 1) }}</span>
                  {{ shareUserName(id) }}
                </el-tag>
                <el-button size="mini" plain icon="el-icon-plus" class="btn-add-share" :disabled="!form.is_share" @click="openShareDialog">选择人员</el-button>
              </div>
            </div>
          </div>
        </section>

        <section ref="合同附件" class="panel contract-card">
          <div class="panel-header">
            <div class="panel-title-wrap">
              <h3>合同附件 <span class="count-pill is-emerald">{{ contractFiles.length }} 个</span></h3>
            </div>
            <div class="contract-header-actions">
              <el-button v-if="canUploadAttachment && !!form.opportunity_id" size="mini" plain icon="el-icon-folder-add" class="btn-pick-opportunity-file"
                :disabled="saveBusy" @click="opportunityAttachmentVisible = true">从商机选择</el-button>
              <el-button size="mini" plain icon="el-icon-folder-opened" @click="contractDialogVisible=true">查看清单 ({{ contractFiles.length }})</el-button>
            </div>
          </div>
          <div v-if="canUploadAttachment" class="contract-upload-list">
            <el-upload v-for="rule in contractAttachmentRules" :key="rule.type" action="#" :disabled="rule.disabled" :accept="rule.accept" :auto-upload="false" :show-file-list="false" :on-change="file => addContractFile(file, rule)">
              <button type="button" class="upload-tile" :disabled="rule.disabled" :title="rule.title">
                <span class="tile-icon"><i :class="rule.icon" /></span>
                <span>{{ rule.label }}</span>
                <small :title="rule.title">{{ rule.hint }}</small>
              </button>
            </el-upload>
          </div>
          <div v-if="contractFiles.length" class="contract-inline-list">
            <div v-for="(file, idx) in contractFiles.slice(0, 2)" :key="idx" class="contract-inline-item">
              <span class="contract-inline-name" :title="file.file_name"><i class="el-icon-document" /> {{ file.file_name }}</span>
              <el-button v-if="file.can_preview === true" type="text" size="mini" @click="previewAttachment(file)">预览</el-button>
            </div>
          </div>
        </section>
      </div>
    </div>

    <system-record-picker :visible.sync="shareDialogVisible" :request="loadShareUsers" :value="selectedShareUsers" :categories="shareDepartmentTree" :config="{ title: '选择共享销售人员', placeholder: '销售人员姓名 / 账号' }" :columns="[{ prop: 'nickname', label: '销售人员姓名' }, { prop: 'username', label: '账号' }]" @confirm="selectShareUsers" />

    <opportunity-attachment-picker-dialog
      :visible.sync="opportunityAttachmentVisible"
      :types="contractAttachmentRules"
      :opportunity-id="form.opportunity_id"
      :sales-order-id="isEdit ? form.id : null"
      :draft-token="form.draft_token"
      :existing-crm-attachment-ids="existingContractCrmAttachmentIds"
      @imported="appendImportedContractFiles"
    />
    <el-dialog title="合同附件清单" :visible.sync="contractDialogVisible" width="640px" append-to-body>
      <el-table :data="contractFiles" border size="mini" empty-text="暂无合同附件">
        <el-table-column label="序号" width="44" align="center">
          <template slot-scope="{$index}">{{ $index + 1 }}</template>
        </el-table-column>
        <el-table-column prop="file_type" label="附件类型" width="100" show-overflow-tooltip />
        <el-table-column prop="file_name" label="文件名称" min-width="176" show-overflow-tooltip />
        <el-table-column label="上传时间" width="120">
          <template slot-scope="{row}">{{ formatFileTime(row.uploaded_at) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="150" align="center">
          <template slot-scope="{row}">
            <el-button v-if="row.can_preview === true" type="text" size="mini" @click.stop="previewAttachment(row)">预览</el-button>
            <el-button v-if="row.can_download !== false" type="text" size="mini" @click.stop="downloadAttachment(row)">下载</el-button>
            <el-button v-if="canDeleteAttachment(row)" type="text" size="mini" class="danger-link" :disabled="deletingFiles.includes(row) || saving" @click.stop="removeContractFile(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
      <span slot="footer">
        <el-button size="small" type="success" @click="contractDialogVisible=false">关闭</el-button>
      </span>
    </el-dialog>

    <sales-order-attachment-preview-dialog :visible.sync="previewVisible" :file="previewFile" />
  </section>
</template>

<script>
import salesRulesMixin from '@/components/sales/salesRulesMixin'
import EntityDetailDialogHost from '@/components/common/EntityDetailDialogHost.vue'
import { settlementAmount } from '../../../utils/money.js'
import { isCreditShipment, salesCurrencyMark, salesMoney, supportsAgreedDeposit } from '@/utils/salesAgreedDeposit'
import { erpDateTime } from '../../../utils/dateTime'
import cachedPageRoute from '@/utils/cachedPageRoute'
import ProductSkuPicker from '@/components/sales/ProductSkuPicker.vue'
import SalesOrderBomPreview from '@/components/sales/SalesOrderBomPreview.vue'
import { bomOptionValue, configureBomOptions, selectedBomOptions, lineOptionDefinitions } from '@/components/sales/orderLineOptions'
import SalesOrderAttachmentPreviewDialog from '@/components/sales/SalesOrderAttachmentPreviewDialog.vue'
import OpportunityAttachmentPickerDialog from '@/components/sales/OpportunityAttachmentPickerDialog.vue'
import { attachmentError, contractAttachmentRules, lineAttachmentRules } from '@/components/sales/attachmentRules'
import SalesOrderConfirmedDrawings from '@/components/sales/SalesOrderConfirmedDrawings.vue'
import OrderField from '@/components/sales/OrderField.vue'
import { confirmedFileCount, confirmedFiles } from '@/components/sales/ConfirmedDrawingFilePicker.vue'
import OrderEditImpactDialog from '@/components/sales/OrderEditImpactDialog.vue'
import { legacyMediaUrl, ossImageThumbUrl } from '@/utils/legacyMedia'
import CustomerPicker from '@/components/sales/CustomerPicker.vue'
import CustomerRegionSelect from '@/components/sales/CustomerRegionSelect.vue'
import CrmIdentityReviewDialog from '@/components/crm/CrmIdentityReviewDialog.vue'
import { getCrmOpportunity, getCrmOpportunityOrderContext, crmError } from '@/api/erp/crm'
import WarehouseManagerPicker from '@/components/master/WarehouseManagerPicker.vue'
import SalesCarrierPicker from '@/components/sales/SalesCarrierPicker.vue'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import { listUsers } from '@/api/erp/rbac'
import { getSalesOrder, saveSalesOrder, confirmSalesOrder, getSalesOrderOptions, searchSalesOrderSkus, listSalesCustomers, uploadSalesOrderAttachment, deleteSalesOrderAttachment, downloadSalesOrderAttachment, previewSalesOrderEditImpact, submitSalesOrderEditImpact, listSalesOrderChangeProductionUnits, updateSalesOrderPlatformPayment } from '@/api/erp/sales'
import { createPageSession, reserveForCreatePage, clearCreatePageReservation } from '@/utils/documentNumberReservation'
import { salesOrderOriginalNo } from '@/utils/salesOrderOriginalNo'
import { consumeOrderPrefill } from '@/utils/aiPrefillBridge'

const withoutInternalFreight = source => {
  const result = { ...(source || {}) }
  delete result.carrier_fee
  delete result.actual_freight
  delete result.actual_freight_amount
  for (const field of ['shipping_snapshot', 'logistics_snapshot']) {
    if (result[field] && typeof result[field] === 'object') result[field] = withoutInternalFreight(result[field])
  }
  return result
}

// 旧单可能只在行字段或配置快照之一记录说明。载入时以销售行回显值为准，保存时两者保持一致。
const customizationDescription = line => String(line?.customization_description || '').trim() || String(line?.configuration_snapshot?.special_custom_description || '').trim()

const stockQuantity = new Intl.NumberFormat('zh-CN', { maximumFractionDigits: 8 })
const validNumber = value => /^[-+]?(?:\d+\.?\d*|\.\d+)(?:e[-+]?\d+)?$/i.test(String(value).trim()) && Number.isFinite(Number(value))
// 新增页与编辑页是两个独立的缓存实例。确认失败时只在内存中向新草稿传一次校验结果。
let pendingDraftValidation = null

const emptyLineHints = {
  product_electric_mode: null,
  product_need_pump_mode: null,
  bom_option_definitions_preview: [],
  custom_options: [],
  available_stock_hint: null,
  reference_price_hint: null,
  bom_preview_name: '',
  item_code_preview: ''
}

// 编辑回显和选品提示只供录单参考，保存与变更预览都不能携带实时值。
const withoutLineHints = line => {
  const result = { ...line }
  for (const key of Object.keys(emptyLineHints)) delete result[key]
  return result
}

const drawingSelections = versions => {
  const selections = versions.map(version => ({
    request_revision_id: Number(version.request_revision_id),
    // 老快照只有版本级元信息时保留整版含义，不用展示占位 ID 推断实际文件。
    file_ids: version.selected_file_ids ?? (version.files?.length ? version.files.map(file => Number(file.id)).sort((a, b) => a - b) : null)
  }))
  return {
    confirmed_drawing_selections: selections,
    confirmed_drawing_revision_ids: selections.map(selection => selection.request_revision_id)
  }
}

const emptyLine = () => ({
  ...emptyLineHints,
  line_uuid: `line-${Date.now()}-${Math.random().toString(16).slice(2)}`,
  product_id: null,
  sku_id: null,
  product_name: '',
  product_code_snapshot: '',
  product_snapshot: null,
  sku_name: '',
  sku_code_snapshot: '',
  sku_snapshot: null,
  spec_text_snapshot: '',
  item_name: '待系统匹配',
  item_match_status: 'pending',
  is_purchase_fulfilled: false,
  fulfillment_factor_preview: null,
  item_base_unit_name_preview: null,
  line_type: 'physical',
  order_qty: 1,
  unit_price: undefined,
  discount_rate: 1,
  tax_rate: 0,
  price_tax_mode: 'tax_inclusive',
  fulfillment_method: 'auto',
  need_pump: null,
  electric: '',
  is_customized: false,
  is_special_customized: false,
  customization_description: '',
  configuration_snapshot: { special_custom_description: '' },
  bom_snapshot: null,
  drawing_snapshot: { files: [] },
  ...drawingSelections([]),
  technical_attachment_snapshot: { files: [] },
  inspection_snapshot: null,
  remark: ''
})

export default {
  mixins: [salesRulesMixin, cachedPageRoute],
  components: { EntityDetailDialogHost, ProductSkuPicker, SalesOrderBomPreview, CustomerPicker, CustomerRegionSelect, CrmIdentityReviewDialog, WarehouseManagerPicker, SalesCarrierPicker, SystemRecordPicker, SalesOrderAttachmentPreviewDialog, OpportunityAttachmentPickerDialog, SalesOrderConfirmedDrawings, OrderEditImpactDialog, OrderField },
  data: () => ({
    fieldErrors: {},
    aiPrefilling: false,
    aiPrefill: null,
    selectedLine: null,
    salesUserPickerVisible: false,
    selectedSalesUser: null,
    delegatedSalesUser: null,
    delegatedSalesUsers: [],
    carrierPickerVisible: false,
    selectedCarrier: null,
    expandedLineKeys: [],
    fileCategory: lineAttachmentRules()[0].label,
    selectedRegionPath: [],
    selectedRegionHasChildren: false,
    legacyFullAddress: '',
    shareDialogVisible: false,
    shareDepartments: [],
    contractDialogVisible: false,
    opportunityAttachmentVisible: false,
    previewVisible: false,
    previewFile: null,
    frozenDrawingSources: {},
    impactDialogVisible: false,
    impactReason: '',
    impactRechecking: false,
    productionUnitPicker: { visible: false, group: null, params: {}, config: {}, requiredCount: null, maxCount: null, value: [] },
    productionUnitColumns: [{ prop: 'serial_no', label: '设备 / 子件编号', width: 160 }, { prop: 'unit_no', label: '序号', width: 70 }, { prop: 'status_label', label: '当前进度', width: 120 }, { prop: 'disabled_reason', label: '不可选择原因', width: 160 }],
    impactSubmitting: false,
    impactSubmitError: '',
    impactPayload: null,
    impactPlatformPaymentBasis: null,
    editOrderMeta: null,
    opportunityContextLoading: false,
    opportunityContextError: '',
    sourceOpportunity: {},
    impactPreview: {
      level: 'low',
      candidateVersion: 'V1',
      effectiveVersion: 'V0',
      requiresApproval: false,
      approvals: { business: false, finance: false, fulfillment: false },
      approvalReasons: {},
      summary: { total: 0, none: 0, business: 0, finance: 0, fulfillment: 0 },
      changes: []
    },
    payTypeOptions: [],
    fundingPolicyOptions: [],
    // 约定定金：未手动修改时按付款条件默认值显示和计算；修改后按销售填写的金额保存。
    depositEdited: false,
    agreedDeposit: null,
    loadedAgreedDeposit: null,
    platformRawOptions: [],
    savedPlatformPaymentBasis: null,
    checkedPlatformPaymentBasis: null,
    platformPaymentAutoReset: false,
    platformPaymentSaving: false,
    saving: false,
    reservingNumber: false,
    deletingFiles: [],
    shareUserOptions: [],
    pickerLine: null,
    deletedLineIds: [],
    numberReservation: null,
    form: {
      sales_order_no: '',
      origin_order_no: '',
      trade_type: 'domestic',
      currency: undefined,
      order_source: 'manual',
      platform: '',
      platform2: '',
      platform_buyer_id: '',
      payment_method_id: '',
      funding_policy_id: null,
      sales_user_legacy_id: '',
      created_by_legacy_id: '',
      order_time: '',
      created_by: '',
      draft_token: `draft-${Date.now()}-${Math.random().toString(16).slice(2)}`,
      opportunity_id: null,
      customer_id: null,
      customer_contact_id: null,
      customer_address_id: null,
      shipping_region_id: null,
      shipping_detail_address: '',
      contact_name: '',
      customer_name: '',
      customer_kind: 'individual',
      customer_phone: '',
      customer_snapshot: { remark: '', delivery_note: '' },
      full_address: '',
      required_delivery_date: '',
      is_urgent: false,
      is_delay: false,
      is_customized: false,
      is_special_customized: false,
      delay_date: '',
      freight_amount: 0,
      is_share: false,
      share_user: [],
      carrier_id: '',
      shipping_snapshot: { is_self_pickup: false, customer_logistics_note: '' },
      logistics_snapshot: { express_no: '', pcs: '', gw: '', vol: '', si_date: '', cy_date: '', cargo_ready_date: '' },
      contract_attachment_snapshot: { files: [] },
      remark: '',
      lines: [emptyLine()]
    }
  }),
  computed: {
    invalidLineKeys() {
      return new Set(Object.keys(this.fieldErrors).filter(key => key.startsWith('line:')).map(key => key.split(':')[1]))
    },
    // 只跟踪报错项的值，兼顾选择器回填、指导价、自动解析地址和切换 SKU，不深度监听整份订单。
    invalidValues() {
      const values = {}
      const rows = new Map()
      if (this.invalidLineKeys.size) this.form.lines.forEach(row => rows.set(this.lineKey(row), row))
      for (const key of Object.keys(this.fieldErrors)) {
        if (!key.startsWith('line:')) {
          if (key === 'lines') values[key] = [this.form.lines.length, this.totalAmount].join('|')
          else if (key === 'agreed_deposit_amount') values[key] = this.agreedDepositPayload
          else if (key === 'default_carrier_id') values[key] = this.form.carrier_id
          else if (key === 'platform_payment_confirmed') values[key] = this.platformPaymentChecked
          else values[key] = this.form[key]
          continue
        }
        const [, id, field, code] = key.split(':')
        const row = rows.get(id)
        if (!row) continue
        if (field === 'bom') {
          const option = lineOptionDefinitions(row).find(item => item.option_code === code)
          if (option) values[key] = bomOptionValue(row, option)
        } else if (field === 'drawings') values[key] = row.drawing_snapshot
        else if (field === 'valid_days') values[key] = row.configuration_snapshot.valid_days
        else if (field === 'sku_id') values[key] = [row.product_id, row.sku_id].join('|')
        else values[key] = row[field]
      }
      return values
    },
    isEdit() {
      return Boolean(this.pageRoute.params.id)
    },
    saveBusy() {
      return this.aiPrefilling || this.saving || this.reservingNumber || this.impactRechecking || this.impactSubmitting || this.platformPaymentSaving || this.deletingFiles.length > 0
    },
    requiresDelivery() {
      return this.form.lines.some(row => row.sku_id && this.lineNeedsItem(row) && Number(row.order_qty) > Number(row.cancelled_qty || 0))
    },
    legacyRegionHint() {
      return this.legacyFullAddress && !this.form.shipping_region_id ? `原地址 ${this.legacyFullAddress}，请补选省/市/区并填写街道门牌` : ''
    },
    shippingPathReady() {
      const path = this.selectedRegionPath
      return !!path.length && Number(path[path.length - 1].id) === Number(this.form.shipping_region_id)
    },
    shippingFullAddress() {
      // 内贸默认展示国家时尚未选定收货地区，不能把“中国”作为销售填写的地址保存。
      const names = this.shippingPathReady ? this.selectedRegionPath.map(row => row.name) : []
      const address = [...names, this.form.shipping_detail_address].filter(Boolean).join(' ')
      return address || (!this.form.shipping_region_id ? this.legacyFullAddress : '')
    },
    customerLocked() {
      return Boolean(this.form.opportunity_id || (!this.isEdit && this.pageRoute.query.opportunity_id))
    },
    canQueryCustomers() {
      return this.$can(['sales.customer', 'sales.customer.view'])
    },
    isConfirmedEdit() {
      return this.isEdit && this.editOrderMeta && this.editOrderMeta.order_status === 'confirmed'
    },
    effectiveDelegatedSalesUser() {
      return this.delegatedSalesUser || (!this.isEdit && !this.form.opportunity_id && this.delegatedSalesUsers.find(user => String(user.id) === String(this.form.sales_user_legacy_id))) || null
    },
    salesUserLocked() { return Boolean(this.effectiveDelegatedSalesUser || this.opportunityContextLoading) },
    platformPaymentOnly() {
      return this.isEdit && this.pageRoute.query.platform_payment === '1' && Boolean(this.editOrderMeta?.allowed_actions?.platform_payment_confirm)
    },
    canEditOrder() {
      if (this.isEdit && this.pageRoute.query.platform_payment === '1') return false
      return this.isEdit ? Boolean(this.editOrderMeta?.allowed_actions?.edit) : this.$can('sales_order.create')
    },
    canUploadAttachment() {
      return this.canEditOrder && this.$can('sales_order.upload_attachment') &&
        (!this.isEdit || this.editOrderMeta?.allowed_actions?.upload_attachment === true)
    },
    contractAttachmentRules() {
      return contractAttachmentRules(this.salesRules?.order_attachment_policy)
    },
    lineAttachmentRules() {
      return lineAttachmentRules(this.salesRules?.order_attachment_policy)
    },
    lineAttachmentRule() {
      return this.lineAttachmentRules.find(rule => rule.label === this.fileCategory) || this.lineAttachmentRules[0]
    },
    returnPath() {
      if (!this.$can('sales_order.view')) return '/console'
      return this.platformPaymentOnly ? `/sales/orders/${this.editOrderMeta.id}/detail` : '/sales/orders'
    },
    returnLabel() {
      if (this.returnPath === '/console') return '返回控制台'
      return this.platformPaymentOnly ? '返回订单' : '返回列表'
    },
    editStageTip() {
      if (!this.isConfirmedEdit) return null
      const actions = (this.editOrderMeta && this.editOrderMeta.allowed_actions) || {}
      if ((this.editOrderMeta.lines || []).some(line => Number(line.shipped_qty || 0) > 0)) {
        return { type: 'warning', icon: 'el-icon-lock', text: '本次只调整剩余未发部分，行数量为含已发部分的合计；已发商品、配置、单价和退货记录保留。修改商品、配置或单价时，未发余额会另成一行；金额按财务规则审核，有实际工时的编号由接单人处置。' }
      }
      if (actions.production_released) {
        return { type: 'warning', icon: 'el-icon-lock', text: '受影响的主、子工单均未开工时免生产审核；已有实际工时须审核，正式生效后由接单人处理原工单。金额及结算条件按财务规则审核。' }
      }
      return { type: 'success', icon: 'el-icon-s-flag', text: '核实期：尚未生产确认，金额及结算条件修改需财务审核；影响生产的修改按受影响主、子工单实际工时判断是否审核。' }
    },
    totalQty() {
      // 扣减项、费用不是商品件数，不计入总数量
      return this.form.lines.filter(line => !['deduction', 'fee'].includes(line.line_type)).reduce((sum, line) => sum + Number(line.order_qty || 0), 0)
    },
    totalAmount() {
      return this.form.lines.reduce((sum, line) => sum + this.lineAmount(line), 0)
    },
    platformPairChanged() {
      const order = this.editOrderMeta || {}
      return this.form.platform !== String(order.platform || '') || this.form.platform2 !== String(order.platform2 || '')
    },
    isOnlinePlatform() {
      if (!this.form.platform) return false
      const parent = this.platformOptions.find(item => String(item.id) === this.form.platform)
      const child = this.platformChildrenOptions.find(item => String(item.id) === this.form.platform2)
      const mode = (!this.platformPairChanged && this.editOrderMeta?.platform_payment_mode) || child?.payment_mode || parent?.payment_mode
      return mode ? mode === 'online' : !this.platformPairChanged && this.editOrderMeta?.channel_type_snapshot === 'online_platform'
    },
    savedPlatformPayment() {
      return Boolean(this.editOrderMeta?.funding_status?.platform_payment)
    },
    savedPlatformReceipt() {
      return Boolean(this.editOrderMeta?.funding_status?.platform_payment_receipt)
    },
    platformPaymentChoiceChanged() {
      return this.platformPaymentChecked !== this.savedPlatformPayment || (!this.platformPaymentChecked && this.savedPlatformReceipt)
    },
    standalonePlatformPayment() {
      return this.platformPaymentOnly || (this.isConfirmedEdit && !this.platformPaymentBasisChanged &&
        this.editOrderMeta.allowed_actions?.platform_payment_confirm && Boolean(this.editOrderMeta.funding_status?.platform_payment_token))
    },
    canRecordPlatformPayment() {
      const actions = this.editOrderMeta?.allowed_actions
      return !this.isEdit || Boolean(actions?.platform_payment_recorder ?? actions?.platform_payment_confirm)
    },
    platformPaymentDisabledReason() {
      if (!this.canRecordPlatformPayment) return '由录单人核对'
      if (!this.platformPaymentOnly) {
        if (!this.isOnlinePlatform) return '先选线上成交平台'
        if (this.platformChildrenOptions.length && !this.form.platform2) return '先选子平台'
        if (!this.form.origin_order_no) return '先填原始单号'
      } else if (!this.editOrderMeta?.funding_status?.platform_payment_token) return '当前订单无法核对'
      return ''
    },
    canCheckPlatformPayment() {
      return !this.platformPaymentDisabledReason
    },
    platformPaymentError() {
      if (this.platformPaymentDisabledReason) return '请先补全线上平台与原始单号，再核对并勾选“已核对买家在平台付清”'
      if (this.platformPaymentAutoReset) return '订单金额或平台信息已变更，请重新核对并勾选“已核对买家在平台付清”'
      if (this.isConfirmedEdit) return '保存修改前请先核对并勾选“已核对买家在平台付清”'
      return '线上平台订单确认前请先核对并勾选“已核对买家在平台付清”'
    },
    platformPaymentFormAmount() {
      // 与订单行结算精度一致，逐行计税后加运费，最后按分结算。
      const round = (value, scale = 10000) => Math.sign(value) * Math.round(Math.abs(value) * scale) / scale
      const lineAmount = (line, qty) => {
        const price = round(Number(line.unit_price || 0))
        const amount = round(round(qty) * price * round(Number(line.discount_rate ?? 1), 1000000))
        let taxRate = round(Number(line.tax_rate || 0), 1000000)
        if (taxRate > 1) taxRate = round(taxRate / 100, 1000000)
        const taxed = line.price_tax_mode === 'tax_exclusive' ? amount + round(amount * taxRate) : amount
        return line.line_type === 'deduction' ? -Math.abs(taxed) : taxed
      }
      // 正式改单只对未发余额改价。删除剩余需求时，已发部分也仍按原价计入合同。
      const protectedLines = new Map((this.isConfirmedEdit ? this.editOrderMeta.lines || [] : [])
        .filter(line => Number(line.edit_protected_qty) > Number(line.cancelled_qty || 0))
        .map(line => [line.id, line]))
      let total = Number(settlementAmount(this.form.freight_amount || 0))
      for (const line of this.form.lines) {
        const original = protectedLines.get(line.id)
        let qty = Number(line.order_qty || 0)
        if (original) {
          protectedLines.delete(line.id)
          const fixed = Number(original.edit_protected_qty)
          if (Number(original.sku_id) !== Number(line.sku_id) || Math.abs(Number(original.unit_price)) !== Math.abs(Number(line.unit_price)) ||
            Number(original.discount_rate) !== Number(line.discount_rate) || Number(original.tax_rate) !== Number(line.tax_rate) ||
            original.price_tax_mode !== line.price_tax_mode) {
            total += lineAmount(original, fixed)
            qty = Math.max(0, qty - fixed)
          }
        }
        total += lineAmount(line, qty)
      }
      for (const line of protectedLines.values()) total += lineAmount(line, Number(line.edit_protected_qty))
      return round(total)
    },
    platformPaymentBasis() {
      return JSON.stringify([this.form.platform, this.form.platform2, this.form.origin_order_no,
        this.form.customer_id, this.form.currency || 'CNY', this.platformPaymentFormAmount])
    },
    platformPaymentBasisChanged() {
      return this.platformPaymentBasis !== this.savedPlatformPaymentBasis
    },
    platformPaymentAmount() {
      const funding = this.editOrderMeta?.funding_status
      if (funding?.net_receivable_amount != null && (this.platformPaymentOnly || !this.platformPaymentBasisChanged)) return funding.net_receivable_amount
      // 退货抵扣冲减应收，已退款额只冲减实收，不能再减一次。
      return Math.max(0, Number(settlementAmount(this.platformPaymentFormAmount)) - Number(funding?.return_credit_amount || 0))
    },
    platformPaymentChecked: {
      get() { return Boolean(this.checkedPlatformPaymentBasis) && this.checkedPlatformPaymentBasis === this.platformPaymentSelectionBasis },
      set(checked) {
        this.platformPaymentAutoReset = false
        this.checkedPlatformPaymentBasis = checked ? this.platformPaymentSelectionBasis : null
      }
    },
    platformPaymentSelectionBasis() {
      return this.platformPaymentOnly ? this.savedPlatformPaymentBasis : this.platformPaymentBasis
    },
    currencyMark() { return salesCurrencyMark(this.form.currency) },
    defaultFundingPolicy() {
      const enabled = this.fundingPolicyOptions.filter(item => item.status !== 'disabled')
      return enabled.find(item => item.is_default === true) || enabled[0] || null
    },
    selectableFundingPolicies() {
      // 正式改单沿用已冻结的条款。不能把后来修改的主档门槛显示在历史订单上。
      const snapshot = this.isConfirmedEdit && this.editOrderMeta.funding_policy_snapshot
      if (!snapshot || !snapshot.policy_type || !this.editOrderMeta.funding_policy_id) return this.fundingPolicyOptions
      const id = Number(this.editOrderMeta.funding_policy_id)
      return [{ ...snapshot, id }, ...this.fundingPolicyOptions.filter(item => Number(item.id) !== id)]
    },
    effectiveFundingPolicy() {
      const id = this.form.funding_policy_id
      if (id) return this.selectableFundingPolicies.find(item => Number(item.id) === Number(id)) || null
      return this.isEdit ? null : this.defaultFundingPolicy
    },
    depositSupported() {
      return supportsAgreedDeposit(this.effectiveFundingPolicy)
    },
    creditShipmentHint() {
      const policy = this.effectiveFundingPolicy
      if (!isCreditShipment(policy)) return ''
      const threshold = this.depositEdited ? this.agreedDeposit : policy.production_threshold_value
      if (Number(threshold) === 0) return '账期发货 · 无需预收即可发货，发货后仍需收回款项。'
      const amount = Math.min(this.depositInput, Number(this.platformPaymentAmount))
      const target = amount > 0 ? ` ${this.money(amount)} ` : ''
      return `账期发货 · 收齐约定定金${target}即可发货，尾款仍需收回。`
    },
    defaultDepositAmount() {
      const policy = this.effectiveFundingPolicy
      if (!policy) return 0
      // 与平台核对使用相同的净应收，含运费、折扣、行税额和已认可的退货冲减。
      const receivable = Number(this.platformPaymentAmount)
      const value = Number(policy.production_threshold_value || 0)
      const amount = policy.production_threshold_type === 'ratio' ? receivable * value : Math.min(value, receivable)
      return Number(settlementAmount(amount.toFixed(8)))
    },
    defaultDepositText() {
      const policy = this.effectiveFundingPolicy || {}
      const rule = policy.production_threshold_type === 'ratio' ? `净应收 ${Number((Number(policy.production_threshold_value || 0) * 100).toFixed(2))}%` : '固定金额'
      return `${rule}，${this.money(this.defaultDepositAmount)}`
    },
    depositInput() {
      return this.depositEdited ? this.agreedDeposit : this.defaultDepositAmount
    },
    agreedDepositPayload() {
      return this.depositSupported && this.depositEdited ? this.agreedDeposit : null
    },
    productionLineCount() {
      return this.form.lines.filter(line => line.sku_id && this.lineNeedsItem(line) && !line.is_purchase_fulfilled).length
    },
    purchaseLineCount() {
      return this.form.lines.filter(line => line.is_purchase_fulfilled).length
    },
    missingDataCount() {
      return this.form.lines.filter(line => line.sku_id && (Object.keys(this.lineAttributeErrors(line)).length || (this.lineNeedsItem(line) && line.item_match_status !== 'matched'))).length
    },
    // 订单原选的平台已停用时不在可选项里，补一条只读项，保证编辑时仍显示原名称。
    platformAllOptions() {
      const rows = [...this.platformRawOptions]
      const meta = this.editOrderMeta || {}
      const has = id => rows.some(item => String(item.id) === String(id))
      if (meta.platform && !has(meta.platform)) rows.push({ id: meta.platform, pid: 0, name: `${meta.platform_name || meta.platform}（已停用）`, trade_type: meta.trade_type || 'domestic', stale: true })
      if (meta.platform2 && !has(meta.platform2)) rows.push({ id: meta.platform2, pid: meta.platform, name: `${meta.platform2_name || meta.platform2}（已停用）`, stale: true })
      return rows
    },
    // 主平台按贸易类型筛选：domestic 国内交易、foreign 国外交易。
    platformOptions() {
      const trade = this.form.trade_type || 'domestic'
      return this.platformAllOptions.filter(item => Number(item.pid || 0) === 0 && (!item.trade_type || item.trade_type === trade))
    },
    // 主平台下有子平台时展开第二级（如“线下转款”下的各线索来源），没有就不显示。
    platformChildrenOptions() {
      if (!this.form.platform) return []
      return this.platformAllOptions.filter(item => String(item.pid || 0) === String(this.form.platform))
    },
    selectedShareUsers() {
      return this.form.share_user.map(id => this.shareUserOptions.find(user => String(user.id) === String(id)) || { id, nickname: String(id) })
    },
    shareDepartmentTree() {
      const nodes = this.shareDepartments.map(department => ({ ...department, category_name: department.name, children: [] }))
      const byId = new Map(nodes.map(department => [Number(department.id), department]))
      const roots = []
      nodes.forEach(department => {
        const parent = byId.get(Number(department.parent_id))
        if (parent && parent !== department) parent.children.push(department)
        else roots.push(department)
      })
      return roots
    },
    contractFiles() {
      return (this.form.contract_attachment_snapshot && this.form.contract_attachment_snapshot.files) || []
    },
    existingContractCrmAttachmentIds() {
      return this.contractFiles.map(file => file.source_crm_attachment_id).filter(Boolean)
    }
  },
  async created() {
    const fromAi = !this.isEdit && !this.platformPaymentOnly && this.pageRoute.query.ai_prefill === '1'
    this.aiPrefilling = fromAi
    try {
      const token = fromAi && localStorage.getItem('erp_token')
      const card = fromAi ? this.takeAiOrderPrefill() : null
      await this.loadOptions()
      if (this._isDestroyed || (fromAi && token !== localStorage.getItem('erp_token'))) return
      if (this.isEdit) await this.load()
      else {
        const form = this.form
        this.form.funding_policy_id = this.defaultFundingPolicy ? this.defaultFundingPolicy.id : null
        const [, , matches, customer] = await Promise.all([
          this.initializeSalesOrderNumber(fromAi), this.loadOpportunityContext(),
          card && this.matchAiOrderSkus(card.lines, token), this.resolveAiCustomer(card?.customer)
        ])
        if (this._isDestroyed || this.form !== form || this.isEdit) return
        if (card && token === localStorage.getItem('erp_token') && this.$can('sales_order.create') && this.$can('ai.workspace.use')) {
          this.applyAiOrderPrefill(card, matches, customer)
        }
      }
    } finally {
      this.aiPrefilling = false
    }
    if (!this.isEdit) await this.defaultSalesUser()
    if (!this.selectedLine) this.selectedLine = this.form.lines[0]
    if (process.env.NODE_ENV !== 'production' && this.pageRoute.query.impact_preview === 'master') this.impactDialogVisible = true
    this.$nextTick(() => window.setTimeout(() => this.focusRequestedField(), 300))
  },
  watch: {
    invalidValues(current, previous) {
      for (const key of Object.keys(previous)) {
        if (!(key in current) || current[key] !== previous[key]) this.$delete(this.fieldErrors, key)
      }
    },
    isOnlinePlatform(online) {
      if (!online) this.$delete(this.fieldErrors, 'platform_payment_confirmed')
      if (!online && [...this.form.origin_order_no.trim()].length <= 120) this.$delete(this.fieldErrors, 'origin_order_no')
    },
    platformPaymentError(message, previous) {
      if (this.fieldErrors.platform_payment_confirmed === previous) this.fieldErrors.platform_payment_confirmed = message
    },
    platformPaymentBasis() {
      this.resetPlatformPaymentCheck()
    },
    selectedLine(row) {
      if (!row || !this.isLineExpanded(row)) this.expandedLineKeys = this.expandedLineKeys.filter(key => this.invalidLineKeys.has(key))
    },
    'pageRoute.params.id': {
      async handler() {
        if (this.isEdit) {
          await this.load()
        } else {
          await this.initializeCreateForm()
        }
      }
    },
    'pageRoute.query.opportunity_id'() {
      if (!this.isEdit) this.initializeCreateForm()
    },
    'pageRoute.query.focus'() {
      this.$nextTick(() => window.setTimeout(() => this.focusRequestedField(), 100))
    }
  },
  methods: {
    bomOptionValue,
    configureBomOptions,
    lineOptionDefinitions,
    needsBomSwitch(line) {
      return line.bom_option_definitions_preview.length > 0 && line.configuration_snapshot.bom_option_source === 'product'
    },
    useCurrentBom(line) {
      this.$set(line, 'use_current_bom_options', true)
      configureBomOptions(line, { reset: true })
    },
    bindOrderTimeNow() {
      // Element 2 的 datetime 中间选日、调时也会发 input。仅在本实例“此刻”按钮完成取值后收起。
      this.$nextTick(() => {
        const panel = this.$refs.orderTime?.picker?.$el
        const now = panel?.querySelector('.el-picker-panel__footer .el-button--text')
        now?.addEventListener('click', this.closeOrderTime, { once: true })
      })
    },
    closeOrderTime() {
      this.$nextTick(() => {
        const picker = this.$refs.orderTime
        if (!picker?.picker) return
        picker.picker.timePickerVisible = false
        picker.hidePicker()
      })
    },
    ossImageThumbUrl,
    legacyMediaUrl,
    lineSnapshotImage(row) {
      return (row.sku_snapshot && row.sku_snapshot.image) || (row.product_snapshot && row.product_snapshot.image) || (row.sku && row.sku.image) || (row.product && row.product.image) || ''
    },
    openAiOrderAssistant() {
      if (this.isEdit || this.platformPaymentOnly || !this.$can('ai.workspace.use')) return
      const query = { agent: 'water_config' }
      if (this.form.opportunity_id) {
        query.context_type = 'opportunity'
        query.context_id = String(this.form.opportunity_id)
        query.context_label = [this.sourceOpportunity?.name, this.sourceOpportunity?.opportunity_no].filter(Boolean).join(' · ')
      } else if (this.form.customer_id) {
        query.context_type = 'customer'
        query.context_id = String(this.form.customer_id)
        query.context_label = this.form.customer_name
      }
      this.$router.push({ path: '/ai/chat', query })
    },
    takeAiOrderPrefill() {
      const card = consumeOrderPrefill()
      const { path, hash } = this.pageRoute
      const query = { ...this.pageRoute.query }
      delete query.ai_prefill
      this.$router.replace({ path, query, hash }).catch(() => {
        if (!this._isDestroyed) this.$message.warning('预填入口已失效，刷新页面不会重复带入')
      })
      if (!this.$can('ai.workspace.use') || !this.$can('sales_order.create')) return null
      if (!card || String(card.opportunity?.id || '') !== String(query.opportunity_id || '')) {
        this.$message.warning('本次预填已失效或关联商机不一致，请回到 AI 对话重新确认')
        return null
      }
      return card
    },
    async resolveAiCustomer(customer) {
      if (!customer?.id || this.customerLocked || !this.canQueryCustomers) return null
      // 卡片不含客户类型和代班关系，直接拿它选客会把企业默认为个人，且不能正确锁定代班销售。
      try {
        const { data } = await listSalesCustomers({ picker: 1, ids: [customer.id], page: 1, per_page: 10 })
        return data.data.find(row => row.id === customer.id && row.customer_code === customer.customer_code &&
          row.visible && row.selectable && row.abilities?.select && ['enabled', 'potential'].includes(row.status))
      } catch {
        return null
      }
    },
    async matchAiOrderSkus(lines, token) {
      const matches = new Map()
      // 卡片没有物料、换算或电气选项。按已核实编码复用选品查询，只接收同一商品、规格、销售单位的结果。
      const unique = [...new Map(lines.map(item => [item.sku_id, item])).values()]
      let unavailable = false
      for (let i = 0; i < unique.length; i += 4) {
        if (unavailable || this._isDestroyed || token !== localStorage.getItem('erp_token')) break
        await Promise.all(unique.slice(i, i + 4).map(async item => {
          try {
            const { data } = await searchSalesOrderSkus({ keyword: item.sku_code, product_id: item.product_id, page: 1, per_page: 10 })
            const row = data.data.find(sku => sku.id === item.sku_id && sku.sku_code === item.sku_code &&
              sku.product?.id === item.product_id && sku.sales_unit_id === item.unit_id)
            if (row) matches.set(item.sku_id, row)
          } catch {
            // 未取得当前匹配信息时保留卡片的已核实字段，绝不猜测物料或换算关系。
            unavailable = true
          }
        }))
      }
      return matches
    },
    applyAiOrderPrefill(card, matches, customer) {
      const form = this.form
      const prefill = { count: 0, customer: null, remark: '', lines: new Map() }
      if (!this.customerLocked && card.customer?.id && !form.customer_id && customer) {
        const before = { ...form }
        this.applyCustomer(customer)
        prefill.customer = Object.keys(form).filter(key => before[key] !== form[key])
          .map(key => ({ key, before: before[key], applied: form[key] }))
        prefill.count++
      } else if (!this.customerLocked && card.customer?.id && !customer) {
        this.$message.warning('未能核实客户当前可选状态，请手动选择客户')
      }
      if (card.remark && !form.remark) {
        form.remark = prefill.remark = card.remark
        prefill.count++
      }
      if (card.lines.length) {
        form.lines = card.lines.map(item => {
          const line = emptyLine()
          const sku = matches.get(item.sku_id) || {
            id: item.sku_id, sku_name: item.sku_name, sku_code: item.sku_code, spec_text: item.spec_text,
            product: { id: item.product_id, product_name: item.product_name, product_code: item.product_code },
            sales_unit_id: item.unit_id, sales_unit: { unit_name: item.unit_name, unit_code: item.unit_code },
            line_type: item.line_type, fulfillment_type: item.fulfillment_type
          }
          this.applySkuToLine(line, sku, false)
          line.order_qty = item.quantity
          // 服务和虚拟行的定制开关不可操作，正式建单也禁止打标，仍保留原要求供销售核对。
          line.is_customized = this.isPhysicalLine(line) && item.is_custom === true
          line.remark = item.custom_requirements || ''
          prefill.lines.set(line.line_uuid, JSON.stringify(line))
          return line
        })
        prefill.count += form.lines.length
        this.selectedLine = form.lines[0]
        this.syncHeaderFlags()
        if (card.lines.some(item => !matches.has(item.sku_id))) {
          this.$message.warning('部分 SKU 未能刷新物料匹配信息，请重新选择对应规格核对')
        }
      }
      if (prefill.count) this.aiPrefill = prefill
      else this.$message.info('没有可直接带入的商品或备注，请手动选择商品')
    },
    clearAiPrefill() {
      const { aiPrefill, form } = this
      if (!aiPrefill || this.isEdit || this.saveBusy) return
      // 仅回退本次带入且尚未更改的值，商机锁定客户、手改明细、附件及后来新增的行均保留。
      if (!this.customerLocked && aiPrefill.customer?.some(field => field.key === 'customer_snapshot' && field.applied === form.customer_snapshot)) {
        this.legacyFullAddress = ''
        aiPrefill.customer.forEach(({ key, before, applied }) => {
          if (form[key] === applied) form[key] = before
        })
        form.customer_address_id = null
        if (this.delegatedSalesUser) {
          this.selectedSalesUser = this.delegatedSalesUser = null
          this.defaultSalesUser()
        }
      }
      if (aiPrefill.remark && form.remark === aiPrefill.remark) form.remark = ''
      form.lines = form.lines.filter(line => !aiPrefill.lines.has(line.line_uuid) || aiPrefill.lines.get(line.line_uuid) !== JSON.stringify(line))
      if (!form.lines.length) form.lines = [emptyLine()]
      if (!form.lines.includes(this.selectedLine)) {
        this.selectedLine = form.lines[0]
        this.expandedLineKeys = []
      }
      if (form.lines.some(line => aiPrefill.lines.has(line.line_uuid))) this.$message.info('已保留手动修改过的商品行')
      this.syncHeaderFlags()
      this.aiPrefill = null
    },
    async initializeCreateForm() {
      this.legacyFullAddress = ''
      this.fieldErrors = {}
      this.aiPrefill = null
      this.aiPrefilling = false
      const form = this.emptyForm()
      this.form = form
      this.numberReservation = null
      this.savedPlatformPaymentBasis = null
      this.platformPaymentChecked = false
      this.selectedSalesUser = null
      this.delegatedSalesUser = null
      this.salesUserPickerVisible = false
      this.resetDeposit()
      this.loadedAgreedDeposit = null
      this.selectedLine = form.lines[0]
      this.expandedLineKeys = []
      await Promise.all([this.initializeSalesOrderNumber(), this.loadOpportunityContext()])
      if (this.form === form) await this.defaultSalesUser()
    },
    async loadOpportunityContext() {
      const id = this.pageRoute.query.opportunity_id
      this.opportunityContextError = ''
      this.sourceOpportunity = {}
      this.delegatedSalesUser = null
      if (this.isEdit || !id) { this.opportunityContextLoading = false; return }
      const form = this.form
      this.opportunityContextLoading = true
      try {
        const { data } = await getCrmOpportunityOrderContext(id)
        if (this._isDestroyed || this.isEdit || this.form !== form || String(this.pageRoute.query.opportunity_id) !== String(id)) return
        const context = data.data || data
        this.applyCustomer({
          ...context.customer,
          addresses: context.customer_addresses ?? context.customer.addresses,
          contact_name: context.contact_name,
          contact_phone: context.contact_phone
        })
        this.form.opportunity_id = context.opportunity_id
        this.sourceOpportunity = context.opportunity || {}
        this.form.customer_contact_id = context.customer_contact_id || null
        this.form.currency = context.currency || 'CNY'
        this.form.order_source = 'crm_clue'
        if (['domestic', 'foreign'].includes(context.trade_type)) this.form.trade_type = context.trade_type
        if (context.platform) this.form.platform = String(context.platform)
        if (context.platform2) this.form.platform2 = String(context.platform2)
        if (context.platform_buyer_id) this.form.platform_buyer_id = String(context.platform_buyer_id)
        this.delegatedSalesUser = context.delegated_sales_user || null
        if (this.delegatedSalesUser) this.salesUserPickerVisible = false
        if (this.delegatedSalesUser || !form.sales_user_legacy_id) {
          const salesUser = this.delegatedSalesUser || context.owner_sales_user
          this.selectedSalesUser = salesUser || null
          form.sales_user_legacy_id = salesUser ? String(salesUser.id) : ''
          if (!salesUser) this.$message.warning('商机原负责销售当前不可选，请手动选择销售人员')
        }
      } catch (error) {
        if (this.form === form && !this.isEdit && String(this.pageRoute.query.opportunity_id) === String(id)) {
          this.opportunityContextError = crmError(error,'商机来源加载失败，请重新从商机新建订单')
          this.$message.error(this.opportunityContextError)
        }
      } finally { if (this.form === form && String(this.pageRoute.query.opportunity_id) === String(id)) this.opportunityContextLoading = false }
    },
    openCustomerPicker() {
      if (this.customerLocked) return
      if (!this.canQueryCustomers) return this.$message.warning('缺少客户查询权限，请联系管理员开通客户查看权限')
      this.$refs.customerPicker.open()
    },
    async loadOpportunitySource() {
      const form = this.form
      this.sourceOpportunity = {}
      if (!form.opportunity_id || (this.$can && !this.$can('crm.opportunity.view'))) return
      try {
        const { data } = await getCrmOpportunity(form.opportunity_id)
        if (!this._isDestroyed && this.form === form) this.sourceOpportunity = data.data || data
      } catch { /* 商机超出查看范围时仅保留订单已有的关联编号。 */ }
    },
    async initializeSalesOrderNumber(deferReservation = false) {
      const form = this.form
      const opportunityId = this.pageRoute.query.opportunity_id
      const context = opportunityId ? `/sales/orders/create?opportunity_id=${opportunityId}` : '/sales/orders/create'
      this.reservingNumber = true
      try {
        const session = createPageSession('sales_order', context)
        this.numberReservation = session
        if (!form.creation_session_id) form.draft_token = session.creation_session_id
        form.creation_session_id = session.creation_session_id
        // 预填只建立本地幂等会话。等销售主动保存时，由建单事务按此会话取号，打开预填页不发送预占请求。
        if (deferReservation) return
        const reservation = await reserveForCreatePage('sales_order', '/sales/orders/create', context)
        if (this._isDestroyed || this.isEdit || this.form !== form) return
        // 上次建单已提交但浏览器未收到响应，刷新后继续打开原单。
        if (reservation.status === 'used' && reservation.business_type === 'sales_order' && reservation.business_id) {
          clearCreatePageReservation(reservation)
          await this.$router.replace(this.draftDestination(reservation.business_id))
          return
        }
        this.numberReservation = reservation
        this.form.sales_order_no = this.numberReservation.document_no
        this.form.reservation_token = this.numberReservation.reservation_token
      } catch (error) {
        if (this._isDestroyed || this.form !== form) return
        if (error.response?.data?.errors?.creation_session_id && this.numberReservation && /过期/.test(error.userMessage || '')) {
          clearCreatePageReservation(this.numberReservation)
          this.numberReservation = createPageSession('sales_order', context)
          form.creation_session_id = this.numberReservation.creation_session_id
        }
        this.$message.warning(error.userMessage || '订单号预占失败，保存时将按当前会话取号')
      } finally {
        if (this.form === form || this.isEdit) this.reservingNumber = false
      }
    },
    draftDestination(id, focus) {
      // 只负责录单的岗位可能没有查看或继续编辑草稿的权限。
      if (!this.$can('sales_order.view')) return '/console'
      if (!this.$can('sales_order.edit_draft')) return `/sales/orders/${id}/detail`
      return { path: `/sales/orders/${id}/edit`, query: focus ? { focus } : {} }
    },
    emptyForm() {
      return {
        sales_order_no: '',
        origin_order_no: '',
        trade_type: 'domestic',
        currency: undefined,
        order_source: 'manual',
        platform: '',
        platform2: '',
        platform_buyer_id: '',
        payment_method_id: '',
        funding_policy_id: this.defaultFundingPolicy ? this.defaultFundingPolicy.id : null,
        sales_user_legacy_id: '',
        created_by_legacy_id: '',
        order_time: '',
        created_by: '',
        draft_token: `draft-${Date.now()}-${Math.random().toString(16).slice(2)}`,
        customer_id: null,
        opportunity_id: null,
        customer_contact_id: null,
        customer_address_id: null,
        shipping_region_id: null,
        shipping_detail_address: '',
        contact_name: '',
        customer_name: '',
        customer_kind: 'individual',
        customer_phone: '',
        customer_snapshot: { remark: '', delivery_note: '' },
        full_address: '',
        required_delivery_date: '',
        is_urgent: false,
        is_delay: false,
        is_customized: false,
        is_special_customized: false,
        delay_date: '',
        freight_amount: 0,
        is_share: false,
        share_user: [],
        carrier_id: '',
        shipping_snapshot: { is_self_pickup: false, customer_logistics_note: '' },
        logistics_snapshot: { express_no: '', pcs: '', gw: '', vol: '', si_date: '', cy_date: '', cargo_ready_date: '' },
        contract_attachment_snapshot: { files: [] },
        remark: '',
        deleted_line_ids: [],
        lines: [emptyLine()]
      }
    },
    async loadOptions() {
      try {
        const { data } = await getSalesOrderOptions({ include_carriers: 0 })
        this.payTypeOptions = data.pay_types || []
        this.fundingPolicyOptions = data.funding_policies || []
        this.platformRawOptions = data.platforms || []
        this.delegatedSalesUsers = data.delegated_sales_users || []
      } catch {
        this.$message.warning('销售订单基础选项加载失败，请检查新系统基础数据配置')
      }
    },
    async defaultSalesUser() {
      const form = this.form
      const token = localStorage.getItem('erp_token')
      // 仅直接新建可默认本人。商机加载失败或负责人不可选时也不能回退到登录人。
      const canDefault = () => !this._isDestroyed && !this.isEdit && !this.customerLocked && !this.salesUserLocked &&
        this.form === form && !form.sales_user_legacy_id && localStorage.getItem('erp_token') === token
      if (!token || !canDefault()) return
      try {
        const actor = JSON.parse(localStorage.getItem('erp_user') || '{}')
        const actorId = Number(actor.legacy_id || actor.id || 0)
        if (!actorId) return
        const { data } = await listUsers({ scope: 'sales', ids: [actorId], page: 1, per_page: 10 })
        if (!canDefault()) return
        const currentActor = JSON.parse(localStorage.getItem('erp_user') || '{}')
        if (Number(currentActor.legacy_id || currentActor.id || 0) !== actorId) return
        const user = (data.data || []).find(row => Number(row.id) === actorId)
        if (user) this.applySalesUser(user)
      } catch (error) {
        if (canDefault()) {
          this.$message.warning(error.userMessage || '销售人员信息加载失败，请手动选择')
        }
      }
    },
    async load() {
      try {
      const { data: responseOrder } = await getSalesOrder(this.pageRoute.params.id)
      const data = withoutInternalFreight(responseOrder)
      this.editOrderMeta = data
      if (!this.canEditOrder && !this.platformPaymentOnly) {
        this.$message.warning(this.pageRoute.query.platform_payment === '1' ? '当前订单无法核对平台付款' : '当前订单仅可查看')
        this.$router.replace(`/sales/orders/${data.id}/detail`)
        return false
      }
      this.shareUserOptions = (data.share_users || []).map(user => ({ id: String(user.user_id), nickname: user.display_name }))
      const formData = { ...data }
      this.legacyFullAddress = ''
      const shipping = data.shipping_address_snapshot || {}
      // 旧快照曾把省市区整段写进 detail_address，不能再当成街道拼一次。新草稿可只填门牌暂存。
      const detail = shipping.region_id !== undefined ? (shipping.detail_address || '') : ''
      if (!shipping.region_id && !detail) {
        this.legacyFullAddress = shipping.full_address || data.full_address || shipping.address || data.address || shipping.detail_address || ''
      }
      delete formData.customer_addresses
      delete formData.can_sync_address
      delete formData.shipping_address_snapshot
      delete formData.external_order_no
      delete formData.delegated_sales_user
      delete formData.contact_phone
      delete formData.quickly
      delete formData.delay
      this.form = {
        ...withoutInternalFreight(this.form),
        ...formData,
        customer_address_id: data.customer_address_id ?? shipping.address_id ?? null,
        shipping_region_id: Number(shipping.region_id) || null,
        shipping_detail_address: detail,
        contact_name: data.contact_name ?? shipping.receiver_name ?? '',
        customer_phone: data.customer_phone ?? data.contact_phone ?? shipping.receiver_phone ?? '',
        is_urgent: Boolean(data.is_urgent ?? data.quickly),
        is_delay: Boolean(data.is_delay ?? data.delay),
        opportunity_id: data.opportunity_id || (data.crm_opportunity_order && data.crm_opportunity_order.opportunity_id) || null,
        origin_order_no: salesOrderOriginalNo(data),
        trade_type: data.trade_type || 'domestic',
        platform: data.platform ? String(data.platform) : '',
        platform2: data.platform2 ? String(data.platform2) : '',
        platform_buyer_id: data.platform_buyer_id || '',
        customer_kind: data.customer_kind || (data.customer_snapshot && data.customer_snapshot.customer_kind) || 'individual',
        payment_method_id: data.payment_method_id ? String(data.payment_method_id) : '',
        funding_policy_id: data.funding_policy_id ? Number(data.funding_policy_id) : null,
        sales_user_legacy_id: data.sales_user_legacy_id ? String(data.sales_user_legacy_id) : '',
        created_by_legacy_id: data.created_by_legacy_id ? String(data.created_by_legacy_id) : '',
        is_share: Boolean(data.is_share),
        share_user: Array.isArray(data.share_user) ? data.share_user.map(String) : String(data.share_user || '').split(',').filter(Boolean),
        carrier_id: (data.default_carrier_id || data.carrier_id) ? String(data.default_carrier_id || data.carrier_id) : '',
        customer_snapshot: { remark: '', delivery_note: '', ...(data.customer_snapshot || {}) },
        shipping_snapshot: { is_self_pickup: false, customer_logistics_note: '', ...(data.shipping_snapshot || {}) },
        logistics_snapshot: { express_no: '', pcs: '', gw: '', vol: '', si_date: '', cy_date: '', cargo_ready_date: '', ...(data.logistics_snapshot || {}) },
        contract_attachment_snapshot: { files: this.mergeAttachmentFiles(this.parseContractAttachments(data.contract_attachments), (data.attachments || []).map(this.mapAttachment)) },
        lines: (data.lines || []).map(({ default_bom_name: defaultBomName, bom_option_definitions: options, ...line }) => ({
          ...emptyLine(),
          ...line,
          bom_option_definitions_preview: options || [],
          available_stock_hint: line.available_stock_hint ?? null,
          reference_price_hint: line.reference_price_hint ?? null,
          bom_preview_name: line.bom_snapshot?.name || defaultBomName || '',
          item_code_preview: line.item?.item_code || line.item_snapshot?.item_code || '',
          order_qty: Number(line.order_qty),
          unit_price: line.line_type === 'deduction' ? Math.abs(Number(line.unit_price)) : Number(line.unit_price),
          item_name: line.item_name || line.item_snapshot?.item_name || line.item?.item_name || '待匹配',
          product_code_snapshot: line.product_snapshot && line.product_snapshot.product_code,
          sku_code_snapshot: line.sku_snapshot && line.sku_snapshot.sku_code,
          spec_text_snapshot: line.sku_snapshot && line.sku_snapshot.spec_text,
          customization_description: customizationDescription(line),
          configuration_snapshot: { ...line.configuration_snapshot, special_custom_description: customizationDescription(line) },
          drawing_snapshot: line.drawing_snapshot || { files: [] },
          ...drawingSelections(line.drawing_snapshot?.confirmed_versions || []),
          technical_attachment_snapshot: { files: this.mergeAttachmentFiles((line.technical_attachment_snapshot && line.technical_attachment_snapshot.files) || [], (line.attachments || []).map(this.mapAttachment)) }
        }))
      }
      // 已确认订单只读回显原选择，避免仅打开变更页就把新版默认值带入生产变更。
      if (data.order_status === 'draft' && this.canEditOrder) {
        this.form.lines.forEach(line => configureBomOptions(line))
      }
      this.frozenDrawingSources = (data.lines || []).reduce((sources, line) => {
        for (const version of line.drawing_snapshot?.confirmed_versions || []) {
          sources[version.request_revision_id] = line.id
          for (const file of confirmedFiles(version)) {
            const key = `${version.request_revision_id}:${file.id}`
            if (!sources[key]) sources[key] = []
            sources[key].push(line.id)
          }
        }
        return sources
      }, {})
      this.savedPlatformPaymentBasis = this.platformPaymentBasis
      this.platformPaymentChecked = this.savedPlatformPayment
      const funding = data.funding_status || {}
      const agreed = funding.agreed_deposit_amount !== undefined && funding.agreed_deposit_amount !== null
        ? funding.agreed_deposit_amount
        : ((data.funding_policy_snapshot || {}).agreed_deposit_amount ?? null)
      this.depositEdited = agreed !== null && agreed !== ''
      this.agreedDeposit = this.depositEdited ? Number(agreed) : null
      this.loadedAgreedDeposit = this.depositEdited ? Number(agreed) : null
      const salesUser = data.sales_user
      this.selectedSalesUser = salesUser ? { id: salesUser.user_id, nickname: salesUser.display_name, department_names: salesUser.department_name } : (data.sales_user_legacy_id ? { id: Number(data.sales_user_legacy_id), nickname: `账号 ${data.sales_user_legacy_id}` } : null)
      this.delegatedSalesUser = data.delegated_sales_user || null
      if (this.delegatedSalesUser && data.order_status === 'draft') {
        this.selectedSalesUser = this.delegatedSalesUser
        this.form.sales_user_legacy_id = String(this.delegatedSalesUser.id)
      }
      this.salesUserPickerVisible = false
      this.selectedCarrier = this.form.carrier_id ? { carrier_option_id: Number(this.form.carrier_id), name: data.default_carrier_name_snapshot || (data.shipping_snapshot || {}).default_carrier_name || (data.shipping_snapshot || {}).carrier_name || '' } : null
      this.selectedLine = this.form.lines[0] || null
      this.loadOpportunitySource()
      this.fieldErrors = {}
      if (pendingDraftValidation?.id === data.id) {
        const { issues, message } = pendingDraftValidation
        pendingDraftValidation = null
        if (!this.showServerErrors(issues)) this.$message.error(message)
      }
      return true
      } catch (error) {
        if (!this.isPageRouteActive) return false
        const status = error && error.response && error.response.status
        this.$message.error(status === 404 ? '订单不存在或已被删除，已返回订单列表' : '订单加载失败，请稍后重试')
        this.$router.replace('/sales/orders')
        return false
      }
    },
    addLine() {
      const line = emptyLine()
      this.form.lines.push(line)
      this.selectedLine = line
    },
    copyLine() {
      const source = this.selectedLine || this.form.lines[0]
      const line = JSON.parse(JSON.stringify(source))
      delete line.id
      delete line.use_current_bom_options
      configureBomOptions(line, { reset: this.needsBomSwitch(line) })
      // 复制得到的是新行，沿用说明但不能继承旧单的只读标记和确认要求。
      if (line.is_special_customized) {
        line.is_customized = true
        line.is_special_customized = false
        line.configuration_snapshot.is_customized = true
        line.configuration_snapshot.is_special_customized = false
      }
      line.line_uuid = `line-${Date.now()}-${Math.random().toString(16).slice(2)}`
      this.form.lines.push(line)
      this.selectedLine = line
      this.syncHeaderFlags()
    },
    removeLine(index) {
      if (this.form.lines.length === 1) return this.$message.warning('至少保留一行订单明细')
      const removed = this.form.lines[index]
      if (this.isConfirmedEdit && Number(removed.edit_protected_qty || 0) > 0) {
        if (Number(removed.order_qty) <= Number(removed.edit_protected_qty) + 0.00000001) return this.$message.warning('该行已发或已取消部分须保留，新增需求请另加一行')
        this.$message.info('本次仅移除该行剩余未发需求，已发部分及关联记录保留')
      }
      if (removed.id) this.deletedLineIds.push(removed.id)
      this.form.lines.splice(index, 1)
      if (this.selectedLine === removed) this.selectedLine = this.form.lines[0]
      this.syncHeaderFlags()
    },
    selectLine(row) {
      if (row) this.selectedLine = row
    },
    lineKey(row) {
      // 旧单可能没有 UUID，仅在视图中以已保存行的 ID 区分，不能改写附件关联键。
      return row.line_uuid || `saved-${row.id}`
    },
    otherLineDrawings(row) {
      return this.form.lines.flatMap((line, index) => {
        const versions = line.drawing_snapshot?.confirmed_versions
        if (line === row || line.line_status === 'removed' || !versions?.length) return []
        return [{ line_no: index + 1, product_name: line.product_name, sku_name: line.sku_name, versions }]
      })
    },
    isLineExpanded(row) {
      return this.expandedLineKeys.includes(this.lineKey(row))
    },
    stripSkuName(row) {
      const name = row.sku_name || ''
      return (name.startsWith(row.product_name) && name.slice(row.product_name.length).trim()) || name || '+ 选择规格'
    },
    lineItemTitle(row) {
      if (row.item_match_status !== 'matched') return '待匹配'
      return [row.item_name, row.item_code_preview].filter(Boolean).join(' · ')
    },
    lineSignals(row) {
      const physical = !row.sku_id || this.lineNeedsItem(row)
      const purchase = row.is_purchase_fulfilled
      const qty = Number(row.order_qty)
      const available = row.available_stock_hint == null ? null : Math.max(0, Number(row.available_stock_hint))
      const enough = available > 0 && available >= qty
      const partial = available > 0 && available < qty
      const stock = { label: '可用库存', text: physical ? '待匹配' : '无需库存' }
      if (physical && available != null) {
        stock.text = `${stockQuantity.format(available)} ${this.salesUnitName(row)}`
        stock.tone = enough ? 'is-ready' : 'is-warn'
        if (enough) stock.note = '充足'
        else if (partial) stock.note = `缺 ${stockQuantity.format(qty - available)}`
        else if (available === 0) stock.note = '无现货'
      }

      // 定制优先于现货建议。未匹配时库存未知，不能据此判断需要生产或采购。
      const plan = { label: '预估履约', text: '待匹配', dot: physical }
      if (!physical) {
        plan.text = this.lineTypeText(row)
      } else if (row.is_customized || row.is_special_customized) {
        plan.text = purchase ? '外购定制' : '定制生产'
        plan.tone = 'is-warn'
      } else if (enough && qty > 0) {
        plan.text = '现货直发'
        plan.tone = 'is-ready'
      } else if (partial) {
        plan.text = purchase ? '现货+外购' : '现货+生产'
        plan.tone = 'is-warn'
      } else if (available === 0) {
        plan.text = purchase ? '外购备货' : '排产制造'
        plan.tone = purchase ? 'is-neutral' : 'is-make'
      }

      const bom = { label: 'BOM / 参考价', text: '无需BOM', price: row.reference_price_hint }
      if (!row.sku_id) {
        bom.text = '待匹配'
      } else if (physical && !purchase && this.lineCapabilities(row).is_need_bom !== false) {
        bom.title = row.bom_snapshot?.name || row.bom_preview_name
        bom.text = bom.title ? 'BOM就绪' : '工单维护'
        if (bom.title) bom.tone = 'is-ready'
      }
      return [stock, plan, bom]
    },
    applyReferencePrice(row) {
      if (!this.canEditOrder || !(row.reference_price_hint > 0)) return
      row.unit_price = Number(row.reference_price_hint)
      this.recalc()
    },
    lineOptionTags(row) {
      const selected = selectedBomOptions(row)
      if (selected.length) return selected
      const pump = row.need_pump === true ? '原水泵' : (row.need_pump === false ? '无水泵' : '')
      const text = [row.electric, pump].filter(Boolean).join(' · ')
      return text ? [{ code: 'electric', text, short: text }] : []
    },
    // 不把 0、负数或低于保护量的输入静默改成下限，否则提交时会误存成有效数量。
    normalizeLineQuantity(row) {
      const qty = Number(row.order_qty)
      if (validNumber(row.order_qty) && qty >= 0.0001) row.order_qty = Math.round(qty * 10000) / 10000
    },
    normalizeLinePrice(row) {
      if (validNumber(row.unit_price)) row.unit_price = Number(row.unit_price)
    },
    toggleLineDetail(row) {
      if (!row) return
      if (this.isLineExpanded(row)) {
        this.expandedLineKeys = this.expandedLineKeys.filter(key => key !== this.lineKey(row))
      } else {
        this.openLineDetail(row)
      }
    },
    openLineDetail(row, forValidation = false) {
      if (!row) return
      const key = this.lineKey(row)
      if (!this.isLineExpanded(row)) {
        this.expandedLineKeys = [...this.expandedLineKeys.filter(id => forValidation || this.invalidLineKeys.has(id)), key]
      }
      if (forValidation) return
      this.selectedLine = row
      this.$nextTick(() => {
        if (this._isDestroyed || !this.isPageRouteActive) return
        const detail = this.$el.querySelector(`[data-line-uuid="${CSS.escape(key)}"] .strip-config`)
        if (detail) detail.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
      })
    },
    applyCustomer(row) {
      if (this.form.opportunity_id && Number(row.id) !== Number(this.form.customer_id)) return this.$message.warning('关联商机的订单须保留原客户')
      if (!this.isEdit && !this.form.opportunity_id) {
        if (row.relation === 'delegate' || (row.abilities || {}).relation === 'delegate') {
          this.delegatedSalesUser = { id: row.owner_legacy_id, nickname: row.owner_name }
          this.selectedSalesUser = this.delegatedSalesUser
          this.form.sales_user_legacy_id = String(row.owner_legacy_id)
        } else if (this.delegatedSalesUser) {
          this.delegatedSalesUser = null
          this.selectedSalesUser = null
          this.form.sales_user_legacy_id = ''
          this.defaultSalesUser()
        }
      }
      const contact = (row.contacts || []).find(item => item.is_default) || (row.contacts || [])[0] || null
      const addresses = (row.addresses || []).filter(item => !item.status || item.status === 'enabled')
      const address = addresses.find(item => item.is_default) || addresses[0]
      this.form.customer_id = row.id
      this.form.customer_contact_id = contact && contact.id
      this.form.customer_name = row.customer_name
      this.form.customer_kind = row.customer_kind || 'individual'
      this.form.platform_buyer_id = row.platform_buyer_id || ''
      // 地址簿中的收件人可能与客户联系人不同，不能用另一人的电话补空。
      this.form.contact_name = address ? (address.receiver_name || row.customer_name) : (contact?.contact_name || row.contact_name || '')
      this.form.customer_phone = address ? (address.receiver_phone || '') : (contact?.mobile || contact?.phone || row.contact_phone || '')
      this.form.customer_address_id = address?.id || null
      this.form.shipping_region_id = Number(address?.region_id) || null
      this.form.shipping_detail_address = address?.region_id ? (address.detail_address || '') : ''
      this.legacyFullAddress = address?.region_id ? '' : (address?.full_address || address?.detail_address || row.full_address || row.address || '')
      this.form.customer_snapshot = {
        id: row.id,
        legacy_customer_id: row.legacy_customer_id,
        name: row.customer_name,
        contact_name: (contact && contact.contact_name) || row.contact_name,
        contact_phone: (contact && (contact.mobile || contact.phone)) || row.contact_phone,
        full_address: (address && address.full_address) || row.full_address || row.address || ''
      }
    },
    onRegionPathChange(path, hasChildren) {
      this.selectedRegionPath = path
      this.selectedRegionHasChildren = hasChildren
    },
    detachChangedAddress() {
      // 收件人、电话、地区或门牌被手改后，由后端按新内容及客户编辑权限去重关联。
      this.form.customer_address_id = null
    },
    handleTradeTypeChange() {
      // 只在销售手动切换内外贸时清理不适用的平台，避免选项尚未返回就清空商机回填值。
      if (this.form.platform && !this.platformOptions.some(item => String(item.id) === this.form.platform)) {
        this.form.platform = ''
        this.handlePlatformChange()
      }
    },
    handlePlatformChange() {
      this.$delete(this.fieldErrors, 'platform2')
      if (!this.platformChildrenOptions.some(item => String(item.id) === String(this.form.platform2))) {
        this.form.platform2 = ''
      }
      this.resetPlatformPaymentCheck()
    },
    resetPlatformPaymentCheck() {
      if (this.platformPaymentOnly) return
      if (this.checkedPlatformPaymentBasis && this.checkedPlatformPaymentBasis !== this.platformPaymentBasis) {
        // 平台选择事件可能早于金额等字段的侦听器执行。只记录真实失效，手工取消不提示金额变更。
        this.platformPaymentAutoReset = true
        this.checkedPlatformPaymentBasis = null
      }
    },
    openSalesUserPicker() {
      if (!this.salesUserLocked) this.salesUserPickerVisible = true
    },
    applySalesUser(user) {
      if (this.salesUserLocked) return
      this.selectedSalesUser = user
      this.form.sales_user_legacy_id = String(user.id)
    },
    applyCarrier(carrier) {
      this.selectedCarrier = carrier
      this.form.carrier_id = String(carrier.carrier_option_id)
      this.$set(this.form.shipping_snapshot, 'default_carrier_id', carrier.carrier_option_id)
      this.$set(this.form.shipping_snapshot, 'default_carrier_name', carrier.name)
    },
    clearCarrier() {
      this.selectedCarrier = null
      this.form.carrier_id = ''
      this.form.default_carrier_name_snapshot = null
      this.$set(this.form.shipping_snapshot, 'default_carrier_id', null)
      this.$set(this.form.shipping_snapshot, 'default_carrier_name', null)
      this.$set(this.form.shipping_snapshot, 'carrier_name', null)
    },
    openProductPicker(row) {
      this.selectedLine = row
      this.pickerLine = row
      this.$refs.productSkuPicker.openGlobalSku()
    },
    openSkuPicker(row) {
      this.selectedLine = row
      this.pickerLine = row
      this.$refs.productSkuPicker.openGlobalSku()
    },
    applyPicker({ mode, row }) {
      const line = this.pickerLine || this.selectedLine
      if (!line) return
      // 换品会重建配置，旧 SKU 的选配错误不能留在新规格上。
      for (const key of Object.keys(this.fieldErrors)) {
        if (key.startsWith(this.lineField(line, '')) && /:(bom:|electric$|need_pump$|customization_description$)/.test(key)) this.$delete(this.fieldErrors, key)
      }
      // 更换 SKU 后不能再从旧关联对象回退到上一件商品的图片。
      line.sku = null
      line.product = null
      if (mode === 'product') {
        delete line.use_current_bom_options
        if (line.product_id && Number(line.product_id) !== Number(row.id)) line.unit_price = undefined
        line.product_id = row.id
        line.product_name = row.product_name
        line.product_code_snapshot = row.product_code
        line.product_snapshot = {
          id: row.id,
          product_code: row.product_code,
          product_name: row.product_name,
          product_type: row.product_type,
          image: row.image,
          category_name: row.category && row.category.category_name,
          status: row.status
        }
        line.sku_id = null
        line.sku_name = ''
        line.sku_code_snapshot = ''
        line.spec_text_snapshot = ''
        line.sku_snapshot = null
        line.configuration_snapshot = { special_custom_description: '' }
        line.electric = ''
        line.need_pump = null
        line.is_customized = false
        line.is_special_customized = false
        line.customization_description = ''
        this.syncHeaderFlags()
        line.bom_snapshot = null
        line.routing_snapshot = null
        line.item_snapshot = null
        line.item_match_snapshot = null
        line.is_purchase_fulfilled = false
        line.fulfillment_factor_preview = null
        line.fulfillment_factor_snapshot = null
        line.item_base_unit_name_preview = null
        line.item_base_unit_name_snapshot = null
        Object.assign(line, emptyLineHints)
        line.item_name = '待系统匹配'
        line.item_match_status = 'pending'
        return
      }
      this.applySkuToLine(line, row)
      this.syncHeaderFlags()
      this.$nextTick(() => this.openLineDetail(line))
    },
    applySkuToLine(line, row, useDefaultPrice = true) {
      const changedSku = Number(line.sku_id) !== Number(row.id)
      if (changedSku) delete line.use_current_bom_options
      const sameProduct = !line.product_id || Number(line.product_id) === Number(row.product?.id ?? row.product_id)
      if (row.product) {
        line.product_id = row.product.id
        line.product_name = row.product.product_name
        line.product_code_snapshot = row.product.product_code
      }
      line.product_snapshot = row.product ? {
        id: row.product.id,
        product_code: row.product.product_code,
        product_name: row.product.product_name,
        product_type: row.product.product_type,
        image: row.product.image || null,
        category_name: row.product.category && row.product.category.category_name,
        status: row.product.status
      } : null
      line.sku_id = row.id
      line.sku_name = row.sku_name
      line.sku_code_snapshot = row.sku_code
      line.spec_text_snapshot = row.spec_text
      // 同规格重选保留成交条件。换规格优先参考新售价（含 0），未定价仅同商品沿用，防止跨商品串价。
      const defaultPrice = row.default_price ?? row.sale_price
      if (!useDefaultPrice) {
        // AI 带入时保留空值，以触发正式的手填单价校验。
        line.unit_price = undefined
      } else if (changedSku || !validNumber(line.unit_price)) {
        if (validNumber(defaultPrice)) line.unit_price = Number(defaultPrice)
        else if (sameProduct && validNumber(line.unit_price)) this.$message.info('新规格未设置售价，已保留原单价，请核对单位及含税方式')
        else line.unit_price = undefined
      }
      if (changedSku) {
        line.discount_rate = 1
        line.tax_rate = Number(row.default_tax_rate || 0)
        line.price_tax_mode = row.default_price_tax_mode || 'tax_inclusive'
      }
      line.fulfillment_method = row.default_fulfillment_method || 'auto'
      line.unit_id = row.sales_unit_id || null
      line.unit_name_snapshot = row.sales_unit && row.sales_unit.unit_name
      line.unit_code_snapshot = row.sales_unit && row.sales_unit.unit_code
      line.available_stock_hint = row.available_stock ?? null
      line.reference_price_hint = row.default_price ?? row.sale_price ?? null
      line.bom_preview_name = row.default_bom_name || ''
      line.bom_option_definitions_preview = row.bom_option_definitions || []
      line.custom_options = row.custom_options || []
      line.product_electric_mode = row.product_electric_mode ?? row.electric_mode
      line.product_need_pump_mode = row.product_need_pump_mode ?? row.need_pump_mode
      line.item_code_preview = row.default_item_code || ''
      line.line_type = row.line_type || (row.fulfillment_type === 'service' ? 'service' : (row.fulfillment_type === 'virtual' ? 'no_delivery' : 'physical'))
      if (changedSku || !this.isPhysicalLine(line)) {
        line.is_customized = false
        line.is_special_customized = false
        this.setCustomizationDescription(line, '')
      }
      // SKU 更换后重新读取默认物料，旧 SKU 的物料和单位预览不能继续展示。
      line.item_name = '待系统匹配'
      line.item_match_status = 'pending'
      line.item_id = null
      line.item_snapshot = null
      line.item_match_snapshot = null
      line.is_purchase_fulfilled = false
      line.bom_snapshot = null
      line.routing_snapshot = null
      line.fulfillment_factor_preview = null
      line.fulfillment_factor_snapshot = null
      line.item_base_unit_name_preview = null
      line.item_base_unit_name_snapshot = null
      line.sku_snapshot = {
        id: row.id,
        image: row.image || null,
        sku_code: row.sku_code,
        sku_name: row.sku_name,
        spec_text: row.spec_text,
        fulfillment_type: row.fulfillment_type,
        production_policy: row.production_policy,
        electric_mode: row.electric_mode,
        need_pump_mode: row.need_pump_mode,
        allow_customized: row.allow_customized,
        allow_special_customized: row.allow_special_customized,
        special_custom_drawing_required: row.special_custom_drawing_required,
        special_custom_agreement_required: row.special_custom_agreement_required,
        special_custom_description_required: row.special_custom_description_required,
        delivery_inspection_required: row.delivery_inspection_required,
        is_need_production: row.is_need_production,
        is_need_bom: row.is_need_bom,
        status: row.status,
        sales_unit_id: row.sales_unit_id,
        sales_unit_name: row.sales_unit && row.sales_unit.unit_name,
        sales_unit_symbol: row.sales_unit && row.sales_unit.unit_symbol
      }
      const factor = Number(row.fulfillment_factor_preview)
      if (this.lineNeedsItem(line) && row.default_item_id && Number.isFinite(factor) && factor > 0) {
        line.item_name = row.default_item_name
        line.item_match_status = 'matched'
        line.fulfillment_factor_preview = factor
        line.item_base_unit_name_preview = row.item_base_unit_name_preview
        line.is_purchase_fulfilled = row.is_purchase_fulfilled === true
      } else if (!this.lineNeedsItem(line)) {
        line.item_name = '无需 Item'
        line.item_match_status = 'not_required'
      }
      configureBomOptions(line, { reset: changedSku })
    },
    salesUnitName(line) {
      const snapshot = line && line.sku_snapshot
      return (snapshot && (snapshot.sales_unit_symbol || snapshot.sales_unit_name)) || line.unit_name_snapshot || '件'
    },
    lineNeedsItem(line) {
      return line && !['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'].includes(line.line_type)
    },
    itemBaseUnitName(line) {
      return line.item_base_unit_name_preview || line.item_base_unit_name_snapshot || '-'
    },
    fulfillmentFactor(line) {
      return Number(line.fulfillment_factor_preview || line.fulfillment_factor_snapshot || 0)
    },
    itemBaseRequiredQty(line) {
      return (Number(line.order_qty || 0) * Number(line.fulfillment_factor_preview || line.fulfillment_factor_snapshot || 0)).toLocaleString('zh-CN', { maximumFractionDigits: 6 })
    },
    files(line) {
      return (line.technical_attachment_snapshot && line.technical_attachment_snapshot.files) || []
    },
    totalLineDrawingCount(row) {
      return this.files(row).length + confirmedFileCount(row.drawing_snapshot?.confirmed_versions || [])
    },
    lineFileLabel(file) {
      return this.lineAttachmentRules.find(rule => rule.type === file.file_type)?.label || file.file_type || '图纸'
    },
    setConfirmedDrawings(line, versions) {
      Object.assign(line, drawingSelections(versions))
      this.$set(line, 'drawing_snapshot', { ...(line.drawing_snapshot || {}), confirmed_versions: versions })
    },
    mapAttachment(item) {
      const contractRule = this.contractAttachmentRules.find(rule => rule.type === (item.attachment_type || item.file_type))
      return {
        attachment_id: item.attachment_id || item.id,
        uid: item.attachment_id || item.id,
        file_name: item.file_name || item.original_name,
        file_type: contractRule?.label || item.file_type || item.attachment_type || '其他附件',
        source_crm_attachment_id: item.source_crm_attachment_id || undefined,
        url: item.url,
        file_hash: item.file_hash,
        uploaded_at: item.uploaded_at,
        file_size: item.file_size,
        mime_type: item.mime_type,
        uploaded_by: item.uploaded_by,
        version_no: item.version_no || 1,
        status: item.status || 'active',
        temporary: Boolean(item.temporary),
        can_preview: item.can_preview === true,
        can_download: item.can_download !== false,
        can_delete: item.can_delete === true,
        is_main: Boolean(item.is_main),
        remark: item.remark || '',
        locked: Boolean(item.locked)
      }
    },
    mergeAttachmentFiles(snapshot, actual) {
      const result = []
      const actualFiles = actual || []
      const actualIds = new Set(
        actualFiles
          .map(file => file.attachment_id || file.id)
          .filter(id => id !== null && id !== undefined)
          .map(String)
      )
      const snapshotFiles = (snapshot || []).filter(file => {
        const id = file.attachment_id || file.id
        return id === null || id === undefined || actualIds.has(String(id))
      })
      ;[...snapshotFiles, ...actualFiles].forEach(file => {
        const normalized = file.attachment_id || file.id ? this.mapAttachment(file) : file
        const key = normalized.attachment_id || normalized.file_hash || `${normalized.file_name || ''}-${normalized.uploaded_at || ''}`
        const index = result.findIndex(item => (item.attachment_id || item.file_hash || `${item.file_name || ''}-${item.uploaded_at || ''}`) === key)
        if (index === -1) result.push(normalized)
        else result.splice(index, 1, { ...result[index], ...normalized })
      })
      return result
    },
    focusRequestedField() {
      if (!this.isPageRouteActive || Object.keys(this.fieldErrors).length) return
      const field = String(this.pageRoute.query.focus || '')
      if (!field) return
      let selector = '.order-basic-card'
      if (['customer', 'customer_address_id', 'full_address', 'shipping_region_id', 'shipping_detail_address'].includes(field)) selector = '.customer-card'
      else if (field === 'default_carrier_id') selector = '.logistics-card'
      else if (field === 'origin_order_no') selector = '#sales-original-order-no'
      else if (field === 'lines' || field.startsWith('lines.')) selector = '.order-lines'
      const lineMatch = field.match(/^lines\.(\d+)\./)
      const line = lineMatch && this.form.lines[Number(lineMatch[1]) - 1]
      if (line) this.openLineDetail(line)
      const target = this.$el.querySelector(selector)
      if (target) {
        if (!line) target.scrollIntoView({ behavior: 'smooth', block: 'center' })
        if (field === 'origin_order_no') target.focus({ preventScroll: true })
        target.classList.add('precheck-focus')
        window.setTimeout(() => target.classList.remove('precheck-focus'), 8000)
      }
      this.$message.warning('请处理确认前检查中的首个阻塞项')
    },
    handleShareToggle(value) {
      if (!value) {
        this.form.share_user = []
      }
    },
    openShareDialog() {
      this.shareDialogVisible = true
    },
    async loadShareUsers(params) {
      const { category_id: departmentId, ...filters } = params
      const response = await listUsers({ ...filters, scope: 'sales_share', sales_user_legacy_id: this.form.sales_user_legacy_id || undefined, department_id: departmentId || undefined, include_departments: this.shareDepartments.length ? undefined : 1 })
      if (response.data.departments) this.shareDepartments = response.data.departments
      return response
    },
    selectShareUsers(users) {
      this.shareUserOptions = users
      this.form.share_user = users.map(user => String(user.id))
    },
    removeShareUser(id) {
      this.form.share_user = this.form.share_user.filter(item => String(item) !== String(id))
    },
    shareUserName(id) {
      const user = this.shareUserOptions.find(item => String(item.id) === String(id))
      return user ? user.nickname : id
    },
    async addLineFileForRow(file, row) {
      if (!this.canUploadAttachment || !this.form.lines.includes(row)) return false
      // 文件选择和上传期间可以切换当前行，附件归属始终取触发上传的行。
      const rule = this.lineAttachmentRule
      const error = attachmentError(file.raw, rule)
      if (error) {
        this.$message.error({ message: error, customClass: 'sales-order-error' })
        return false
      }
      if (!this.form.draft_token && !(this.isEdit && this.form.id)) {
        this.$message.warning('请先保存销售订单草稿，再上传订单行附件')
        return false
      }
      if (!row.id && !row.line_uuid) this.$set(row, 'line_uuid', `line-${Date.now()}-${Math.random().toString(16).slice(2)}`)
      const form = new FormData()
      form.append('file', file.raw)
      form.append('attachment_scope', 'line')
      form.append('attachment_type', rule.type)
      if (this.isEdit && row.id) {
        form.append('sales_order_id', this.form.id)
        form.append('sales_order_line_id', row.id)
      } else {
        form.append('draft_token', this.form.draft_token)
        form.append('line_uuid', row.line_uuid)
      }
      let data
      try {
        const response = await uploadSalesOrderAttachment(form)
        data = response.data
      } catch (error) {
        this.$message.error(error.userMessage || '附件上传失败，请检查文件类型、内容和大小')
        return false
      }
      const uploaded = data.data
      const files = this.files(row)
      files.push({
        attachment_id: uploaded.id,
        uid: uploaded.id,
        file_name: uploaded.original_name,
        file_type: rule.label,
        file_hash: uploaded.file_hash,
        uploaded_at: uploaded.uploaded_at,
        file_size: uploaded.file_size,
        mime_type: uploaded.mime_type,
        uploaded_by: uploaded.uploaded_by,
        version_no: uploaded.version_no || 1,
        status: uploaded.status || 'active',
        temporary: Boolean(uploaded.temporary),
        can_preview: uploaded.can_preview === true,
        can_download: uploaded.can_download !== false,
        can_delete: uploaded.can_delete === true,
        is_main: files.length === 0,
        remark: '',
        locked: false
      })
      this.syncLineFiles(row, files)
      return false
    },
    async addContractFile(file, rule) {
      if (!this.canUploadAttachment) return false
      const error = attachmentError(file.raw, rule)
      if (error) {
        this.$message.error({ message: error, customClass: 'sales-order-error' })
        return false
      }
      if (!this.form.draft_token && !(this.isEdit && this.form.id)) {
        this.$message.warning('请先保存销售订单草稿，再上传合同附件')
        return false
      }
      const form = new FormData()
      form.append('file', file.raw)
      form.append('attachment_scope', 'order')
      form.append('attachment_type', rule.type)
      if (this.isEdit && this.form.id) form.append('sales_order_id', this.form.id)
      else form.append('draft_token', this.form.draft_token)
      let data
      try {
        const response = await uploadSalesOrderAttachment(form)
        data = response.data
      } catch (error) {
        const responseData = error && error.response && error.response.data
        const fileError = responseData && responseData.errors && responseData.errors.file
        const message = (Array.isArray(fileError) && fileError[0]) ||
          (responseData && responseData.message) ||
          '附件上传失败，请检查文件类型、内容和大小'
        this.$message.error(message)
        return false
      }
      this.appendImportedContractFiles([data.data])
      this.$message.success(`${rule.label} 已加入附件清单`)
      return false
    },
    appendImportedContractFiles(attachments) {
      const files = [...this.contractFiles]
      for (const attachment of attachments) {
        const file = this.mapAttachment(attachment)
        if (!files.some(item => item.attachment_id === file.attachment_id)) files.push(file)
      }
      this.form.contract_attachment_snapshot = { files }
    },
    canDeleteAttachment(file) {
      return this.canEditOrder && this.$can('sales_order.delete_attachment') && file?.can_delete === true &&
        !!file.attachment_id && (!this.isEdit || this.editOrderMeta?.allowed_actions?.delete_attachment === true)
    },
    async removeContractFile(target) {
      if (!this.canDeleteAttachment(target) || this.saving || this.deletingFiles.includes(target) || !this.contractFiles.includes(target)) return
      this.deletingFiles.push(target)
      try {
        await deleteSalesOrderAttachment(target.attachment_id)
        const index = this.contractFiles.indexOf(target)
        if (!this._isDestroyed && index !== -1) this.contractFiles.splice(index, 1)
      } finally {
        this.deletingFiles = this.deletingFiles.filter(file => file !== target)
      }
    },
    formatFileTime(value) {
      if (!value) return '-'
      return erpDateTime(value, 19)
    },
    previewAttachment(file) {
      if (!file || file.can_preview !== true) return this.$message.info('该附件不支持页面内预览，请下载后查看')
      this.previewFile = file
      this.previewVisible = true
    },
    async downloadAttachment(file) {
      if (!file || !file.attachment_id || file.can_download === false) return
      try {
        const { data } = await downloadSalesOrderAttachment(file.attachment_id)
        const url = URL.createObjectURL(new Blob([data], { type: file.mime_type || 'application/octet-stream' }))
        const link = document.createElement('a')
        link.href = url
        link.download = file.file_name || '附件'
        link.style.display = 'none'
        document.body.appendChild(link)
        link.click()
        link.remove()
        window.setTimeout(() => URL.revokeObjectURL(url), 30000)
      } catch {
        this.$message.error('附件下载失败，请稍后重试')
      }
    },
    parseContractAttachments(value) {
      if (!value) return []
      if (Array.isArray(value)) return value
      try {
        const parsed = JSON.parse(value)
        return Array.isArray(parsed) ? parsed : []
      } catch {
        return String(value).split(',').map((name, index) => ({
          uid: `legacy-contract-${index}`,
          file_name: name.trim(),
          file_type: '历史合同附件',
          uploaded_at: ''
        })).filter(item => item.file_name)
      }
    },
    async removeLineFile(row, target) {
      if (!this.canDeleteAttachment(target) || this.saving || this.deletingFiles.includes(target) || !this.files(row).includes(target)) return
      const { line_uuid: uuid, id: lineId, sku_id: skuId, product_id: productId } = row
      const { attachment_id: id, version_no: version } = target
      this.deletingFiles.push(target)
      try {
        await deleteSalesOrderAttachment(id)
        // 等待期间可切行、换商品、上传或调整主图。只在原行最新列表中按对象、附件 ID 和版本定位。
        if (this._isDestroyed || !this.form.lines.includes(row) || row.line_uuid !== uuid ||
          row.id !== lineId || row.sku_id !== skuId || row.product_id !== productId) return
        const files = this.files(row)
        const index = files.findIndex(file => file === target && file.attachment_id === id && file.version_no === version)
        if (index < 0) return
        files.splice(index, 1)
        if (files.length && !files.some(item => item.is_main)) files[0].is_main = true
        this.syncLineFiles(row, files)
      } finally {
        this.deletingFiles = this.deletingFiles.filter(file => file !== target)
      }
    },
    setMainFile(row, target) {
      const files = this.files(row)
      files.forEach(item => { item.is_main = item === target })
      this.syncLineFiles(row, files)
    },
    syncLineFiles(row, files) {
      row.technical_attachment_snapshot = { files }
      row.drawing_snapshot = { ...(row.drawing_snapshot || {}), files: files.filter(item => item.file_type === '设计图纸').length, main_file: files.find(item => item.is_main) || null }
    },
    recalc() {
      this.syncHeaderFlags()
    },
    syncHeaderFlags() {
      this.form.is_customized = this.form.lines.some(line => line.is_customized)
      this.form.is_special_customized = this.form.lines.some(line => line.is_special_customized)
    },
    isPhysicalLine(line) {
      return !['service', 'no_delivery', 'fee', 'auxiliary', 'deduction', 'virtual'].includes(line.line_type)
    },
    lineCapabilities(line) {
      return (line && (line.sku_snapshot || line.sku)) || {}
    },
    lineSupportsElectric(line) {
      return ['optional', 'required'].includes(line.product_electric_mode)
    },
    lineElectricRequired(line) {
      return line.product_electric_mode === 'required'
    },
    lineElectricOptions(line) {
      if (!this.lineSupportsElectric(line) || line.bom_option_definitions_preview.length) return []
      const options = this.lineCapabilities(line).electric_options
      return Array.isArray(options) && options.length ? options : ['220V', '380V', '其他']
    },
    lineSupportsNeedPump(line) {
      return ['optional', 'required'].includes(line.product_need_pump_mode)
    },
    lineNeedPumpRequired(line) {
      return line.product_need_pump_mode === 'required'
    },
    lineAttributeErrors(line, requireComplete = true) {
      const errors = {}
      const bom = line.bom_option_definitions_preview.length > 0
      const frozen = line.id && line.configuration_snapshot.bom_option_source === 'product'
      if (frozen && bom && requireComplete && !this.isConfirmedEdit) errors.sku_id = '请先改用当前 BOM 选配'
      for (const option of frozen ? [] : lineOptionDefinitions(line)) {
        const value = bomOptionValue(line, option).trim()
        const field = 'bom:' + option.option_code
        if ((requireComplete || !bom || line.use_current_bom_options) && !value && option.is_required && !option.default_value) errors[field] = `请填写${option.option_name}`
        if (value && !option.allow_custom && !option.option_values.includes(value)) errors[field] = `${option.option_name}已失效，请重新选择`
        if ([...value].length > 100) errors[field] = `${option.option_name}最多 100 个字`
      }
      if (!bom && requireComplete) {
        if (this.lineElectricRequired(line) && !String(line.electric || '').trim()) errors.electric = '请选择工作电压'
        if (this.lineNeedPumpRequired(line) && (line.need_pump == null || line.need_pump === '')) errors.need_pump = '请选择原水泵控制'
      }
      return errors
    },
    changeCustomization(line) {
      this.$delete(this.fieldErrors, this.lineField(line, 'customization_description'))
      if (!line.is_customized) this.setCustomizationDescription(line, '')
      this.syncHeaderFlags()
    },
    setCustomizationDescription(line, value) {
      line.customization_description = value
      this.$set(line.configuration_snapshot, 'special_custom_description', value)
    },
    legacyDescriptionLocked(line) {
      // 旧单有说明时只读；仅两处历史字段均为空的旧行允许补录，避免正式确认时无法满足后端校验。
      return line.is_special_customized && !!customizationDescription(this.editOrderMeta?.lines?.find(saved => saved.id === line.id))
    },
    applyImpactPreview(impact) {
      const summary = impact.approval_summary || {}
      const approvalLabels = { business: '业务审核', finance: '财务审核', fulfillment: '库存交付审核' }
      this.impactPreview = {
        level: impact.overall_risk_level || 'low',
        candidateVersion: `V${impact.candidate_version || 1}`,
        effectiveVersion: `V${impact.base_version || 0}`,
        effectSummary: impact.candidate_effect_summary || '',
        requiresApproval: Boolean(impact.requires_approval),
        canSubmit: impact.can_submit !== false,
        productionSelectionGroups: impact.production_selection_groups || [],
        productionSelectionErrors: impact.production_selection_errors || [],
        quantityAdjustments: impact.quantity_adjustments || [],
        approvals: {
          business: (impact.required_approval_types || []).includes('business'),
          finance: (impact.required_approval_types || []).includes('finance'),
          fulfillment: (impact.required_approval_types || []).includes('fulfillment')
        },
        approvalReasons: impact.approval_reasons || {},
        summary: { total: impact.change_count || 0, none: summary.none || 0, business: summary.business || 0, finance: summary.finance || 0, fulfillment: summary.fulfillment || 0 },
        changes: (impact.diffs || []).map(row => ({
          key: row.semantic_key,
          label: row.label,
          before: row.before ?? '—',
          after: row.after ?? '—',
          impact: row.business_impact_text,
          requirement: (row.approval_requirements || []).length
            ? (row.approval_requirements || []).map(type => approvalLabels[type] || type).join(' + ')
            : '直接保存'
        }))
      }
      if (this.impactPayload && impact.production_selection_groups) this.impactPayload = { ...this.impactPayload, production_unit_selections: this.productionSelectionPayload(impact.production_selection_groups) }
    },
    productionUnitLabel(unit) { return unit.serial_no || `第${unit.unit_no || unit.id}个` },
    productionUnitSelectable(unit) { return unit.selectable !== false },
    productionUnitRequired(unit) { return Boolean(unit.required || (this.productionUnitPicker.group?.required_unit_ids || []).includes(unit.id)) },
    productionSelectionKey(group) { return `${group.line_id}-${group.work_order_id}-${group.parent_unit_id || 0}` },
    productionSelectionPayload(groups) { return groups.map(group => ({ line_id: group.line_id, work_order_id: group.work_order_id, parent_unit_id: group.parent_unit_id || null, unit_ids: group.selected_unit_ids || [], expected_work_order_version: group.expected_work_order_version, selection_revision: group.selection_revision })) },
    loadChangeProductionUnits(params) { return listSalesOrderChangeProductionUnits(this.pageRoute.params.id, params) },
    chooseProductionUnits(group) {
      const lineCount = group.line_min_numbered_count !== undefined && group.line_max_numbered_count !== undefined ? `${group.line_min_numbered_count} 至 ${group.line_max_numbered_count}` : group.line_required_count
      const name = group.item_name + (group.parent_unit_serial_no ? ` · 所属主机 ${group.parent_unit_serial_no}` : '')
      this.productionUnitPicker = {
        visible: true, group,
        params: { line_id: group.line_id, work_order_id: group.work_order_id, parent_unit_id: group.parent_unit_id || undefined, expected_work_order_version: group.expected_work_order_version, selection_revision: group.selection_revision },
        config: { title: group.allow_count_change ? `${name} · 本工单最多选 ${group.max_count} 个，本商品编号合计选 ${lineCount} 个` : `${name} · 本次应选 ${group.required_count} 个`, placeholder: '搜索设备编号 / 子件编号' },
        requiredCount: group.allow_count_change ? null : Number(group.required_count), maxCount: group.allow_count_change ? Number(group.max_count) : null, value: group.selected_units || []
      }
    },
    async applyProductionUnitSelection(rows) {
      const selectedGroup = this.productionUnitPicker.group
      if (!selectedGroup || !this.impactPayload || this.impactRechecking) return
      const key = this.productionSelectionKey(selectedGroup)
      const pickedIds = rows.map(row => row.id)
      const removedParents = (selectedGroup.selected_unit_ids || []).filter(id => !pickedIds.includes(id))
      let groups = (this.impactPreview.productionSelectionGroups || []).map(group => this.productionSelectionKey(group) === key ? { ...group, selected_unit_ids: pickedIds, selected_units: rows } : group)
      // 主设备换了编号时，旧主设备下的子件选择必须一起撤下，交回后端生成新主设备所需的选择组。
      while (removedParents.length) {
        const parentId = removedParents.pop()
        groups = groups.filter(group => { if (group.parent_unit_id !== parentId) return true; removedParents.push(...(group.selected_unit_ids || [])); return false })
      }
      this.impactPreview.productionSelectionGroups = groups
      this.impactPreview.canSubmit = false
      this.impactPayload = { ...this.impactPayload, production_unit_selections: this.productionSelectionPayload(groups) }
      this.impactRechecking = true; this.impactSubmitError = ''
      try { const { data } = await previewSalesOrderEditImpact(this.pageRoute.params.id, this.impactPayload); this.applyImpactPreview(data.data) }
      catch (error) {
        const issues = this.validationIssues(error).filter(issue => ['platform_payment_confirmed', 'platform_payment_token'].includes(issue.field))
        if (this.showServerErrors(issues)) this.impactDialogVisible = false
        else this.impactSubmitError = error.userMessage || '所选编号的修改影响读取失败，请重新选择后重试'
      }
      finally { this.impactRechecking = false }
    },
    paymentPreviewCurrent() {
      // 等待预览时表单仍允许输入，不能把旧金额的勾选带入下一次提交。
      if (!this.impactPlatformPaymentBasis || (this.impactPlatformPaymentBasis === this.platformPaymentBasis && this.platformPaymentChecked)) return true
      if (this.isOnlinePlatform && !this.platformPaymentChecked) {
        this.showValidationErrors({ platform_payment_confirmed: this.platformPaymentError })
      } else {
        this.$message.warning('订单金额或平台信息已变更，请重新预览')
      }
      this.impactDialogVisible = false
      this.impactPayload = null
      return false
    },
    async submitImpactPreview() {
      if (this.saveBusy || !this.impactDialogVisible) return
      this.impactSubmitError = ''
      if (!this.impactPayload) { this.impactDialogVisible = false; return }
      if (!this.paymentPreviewCurrent()) return
      if (this.impactPreview.canSubmit === false) return this.$message.error('请按本次应选数量选择具体设备或子件编号')
      if (this.impactPreview.requiresApproval && !String(this.impactReason || '').trim()) return this.$message.error('请填写本次修改的变更原因')
      this.saving = this.impactSubmitting = true
      try {
        const { data } = await submitSalesOrderEditImpact(this.pageRoute.params.id, { ...this.impactPayload, change_reason: this.impactReason })
        this.$message.success(data.message || '订单修改已处理')
        this.impactDialogVisible = false
        this.$router.push(`/sales/orders/${this.pageRoute.params.id}/detail`)
      } catch (error) {
        if (this.handleCustomerIdentityConflict(error) || this.showServerErrors(this.validationIssues(error))) {
          this.impactDialogVisible = false
          return
        }
        this.impactSubmitError = error.userMessage || '订单修改提交失败，请检查后重试'
      } finally { this.saving = this.impactSubmitting = false }
    },
    async savePlatformPayment() {
      if (!this.standalonePlatformPayment || !this.canCheckPlatformPayment || this.saveBusy || !this.platformPaymentChoiceChanged) return
      await this.persistPlatformPayment()
    },
    async persistPlatformPayment() {
      const order = this.editOrderMeta
      const confirmed = this.platformPaymentChecked
      this.platformPaymentSaving = true
      try {
        const { data } = await updateSalesOrderPlatformPayment(order.id, {
          confirmed,
          confirmation_token: order.funding_status.platform_payment_token
        })
        if (this.editOrderMeta === order && this.isPageRouteActive) {
          this.$set(order, 'funding_status', data.funding_status)
          this.platformPaymentAutoReset = this.savedPlatformPayment && !this.platformPaymentOnly && this.platformPaymentBasisChanged
          this.checkedPlatformPaymentBasis = this.savedPlatformPayment && !this.platformPaymentAutoReset ? this.savedPlatformPaymentBasis : null
          this.$message.success(data.message)
        }
      } catch (error) {
        this.$message.error(error.userMessage || '平台付款核对保存失败')
      } finally {
        this.platformPaymentSaving = false
      }
    },
    handleCustomerIdentityConflict(error) {
      if (!error.response || !error.response.data || !error.response.data.crm_identity_conflict) return false
      this.$refs.identityReview.openRequest({
        purpose: 'duplicate', subject_type: this.isConfirmedEdit ? 'customer' : 'order_draft',
        subject_id: this.isConfirmedEdit ? this.form.customer_id : (this.form.id || null),
        input_snapshot: { customer_name: this.form.customer_name, customer_kind: this.form.customer_kind,
          phones: [this.form.customer_phone].filter(Boolean), full_address: this.shippingFullAddress || null,
          platform_legacy_id: Number(this.form.platform) || null, platform_buyer_id: this.form.platform_buyer_id || null }
      })
      return true
    },
    async save(andConfirm) {
      if (!this.canEditOrder || this.saveBusy || this.impactDialogVisible) return
      this.saving = true
      const form = this.form
      try {
        await this.persistOrder(andConfirm)
      } catch (error) {
        if (this._isDestroyed || this.form !== form) return
        if (!this.showServerErrors(this.validationIssues(error))) this.$message.error(error.userMessage || '订单保存失败，请稍后重试')
      } finally {
        this.saving = false
      }
    },
    lineField(row, field) {
      return `line:${this.lineKey(row)}:${field}`
    },
    errorField(field, row) {
      const name = row ? this.lineField(row, field) : field
      return { name, message: this.fieldErrors[name] }
    },
    keepLegacyOriginalOrderNo() {
      const saved = this.editOrderMeta
      const number = this.form.origin_order_no.trim()
      // 历史外部单号允许原样保留，新增或改动的单号仍限 120 字。
      return [...number].length > 120 && this.isEdit && saved && !this.platformPairChanged &&
        !String(saved.origin_order_no ?? '').trim() && number === salesOrderOriginalNo(saved)
    },
    confirmationContactErrors() {
      const form = this.form
      const errors = {}
      if (!form.customer_id || !String(form.customer_name || '').trim()) errors.customer_id = '请选择客户'
      if (!String(form.customer_phone || '').trim()) errors.customer_phone = '请填写联系电话'
      if (this.requiresDelivery) {
        if (!form.shipping_region_id || !this.shippingPathReady || this.selectedRegionHasChildren) {
          errors.shipping_region_id = '实物订单确认前请选择完整的收货省/市/区'
        }
        if (!form.shipping_detail_address.trim()) errors.shipping_detail_address = '实物订单确认前请填写街道门牌详细地址'
      }
      return errors
    },
    collectValidationErrors(andConfirm) {
      const form = this.form
      const changedShipping = this.isConfirmedEdit && (
        Number(form.shipping_region_id) !== Number(this.editOrderMeta.shipping_address_snapshot?.region_id || 0) ||
        this.shippingFullAddress !== (this.editOrderMeta.full_address || '')
      )
      const errors = andConfirm || changedShipping ? this.confirmationContactErrors() : {}
      if ([...form.shipping_detail_address].length > 400) errors.shipping_detail_address = '收货详细地址最多 400 个字符'
      if (!form.customer_id) errors.customer_id = this.canQueryCustomers ? '请选择客户' : '缺少客户查看权限，请联系管理员'
      if (!form.sales_user_legacy_id) errors.sales_user_legacy_id = '请选择销售人员'
      if (!form.order_time) errors.order_time = '请选择下单时间'
      if (!form.platform) errors.platform = '请选择成交平台'
      if (this.platformChildrenOptions.length && !form.platform2) errors.platform2 = '请选择子渠道'
      const number = form.origin_order_no.trim()
      if (this.isOnlinePlatform && !number) errors.origin_order_no = '线上成交请填写原始单号'
      if ((andConfirm || this.isConfirmedEdit || this.platformPaymentAutoReset) &&
        this.isOnlinePlatform && this.canRecordPlatformPayment && !this.platformPaymentChecked) {
        errors.platform_payment_confirmed = this.platformPaymentError
      }
      if ([...number].length > 120 && !this.keepLegacyOriginalOrderNo()) errors.origin_order_no = '原始单号最多 120 个字符'
      if (!form.payment_method_id) errors.payment_method_id = '请选择付款方式'
      if (!form.lines.length) errors.lines = '请添加订单行'
      if (andConfirm && this.totalAmount + Number(form.freight_amount || 0) < 0) errors.lines = '扣减项合计不能超过商品金额和运费之和'
      const originalLines = new Map((this.editOrderMeta?.lines || []).map(line => [line.id, line]))
      for (const line of form.lines) {
        const add = (field, message) => { errors[this.lineField(line, field)] = message }
        if (!line.sku_id) add('sku_id', line.product_id ? '请选择商品规格' : '请选择商品和规格')
        else if (!line.product_id) add('sku_id', '所选规格缺少所属商品，请重新选择')
        const protectedQty = Number(line.edit_protected_qty || 0)
        if (!validNumber(line.order_qty) || Number(line.order_qty) <= 0) add('order_qty', '数量需大于0')
        else if (Number(line.order_qty) < 0.0001) add('order_qty', '最少 0.0001')
        else if (Number(line.order_qty) < protectedQty) add('order_qty', `数量至少 ${protectedQty}`)
        const price = this.linePriceMessage(line)
        if (price) add('unit_price', price)
        if ((andConfirm || this.isConfirmedEdit) && line.is_special_customized && !customizationDescription(line)) {
          add('customization_description', '请填写特殊定制说明')
        }
        // 普通 BOM 草稿可暂缺选配，通用属性在首次保存时校验。正式改单换规格或重选配置要重新核对，但不能用新 BOM 阻止旧单改价。
        const original = originalLines.get(line.id)
        if (this.isConfirmedEdit && original && original.sku_id === line.sku_id &&
          (original.electric || '') === (line.electric || '') && original.need_pump === line.need_pump &&
          lineOptionDefinitions(line).every(option => bomOptionValue(original, option) === bomOptionValue(line, option))) continue
        const options = this.lineAttributeErrors(line, andConfirm || this.isConfirmedEdit)
        for (const [field, message] of Object.entries(options)) add(field, message)
      }
      return errors
    },
    showValidationErrors(errors) {
      this.fieldErrors = errors
      const count = Object.keys(errors).length
      if (!count) return false
      for (const row of this.form.lines) {
        if (this.invalidLineKeys.has(this.lineKey(row))) this.openLineDetail(row, true)
      }
      if (!this.isPageRouteActive) return true
      this.$message.error({ message: `有 ${count} 项信息需要补充或修正，已标红提示`, customClass: 'sales-order-error' })
      this.$nextTick(() => {
        if (this._isDestroyed || !this.isPageRouteActive) return
        const payment = this.canCheckPlatformPayment && this.$el.querySelector('[data-error-field="platform_payment_confirmed"]')
        const first = payment || this.$el.querySelector('[data-error-field]')
        if (!first) return
        // 日期、筛选框与销售人员在 focus 时弹出浮层。先聚焦字段容器，避免遮住其他提示。
        const opensPicker = first.querySelector('.el-date-editor, .el-select') || first.dataset.errorField === 'sales_user_legacy_id'
        const target = opensPicker ? first : first.querySelector('input:not(:disabled), textarea:not(:disabled), button:not(:disabled)') || first
        if (target === first) first.tabIndex = -1
        target.focus({ preventScroll: true })
        first.scrollIntoView({ behavior: 'smooth', block: 'center' })
      })
      return true
    },
    validationIssues(error) {
      if (error.response?.status !== 422) return []
      const body = error.response.data || {}
      const issues = Object.entries(body.errors || {}).map(([field, messages]) => ({
        field, message: (Array.isArray(messages) ? messages[0] : messages) || body.message
      }))
      const checks = body.data?.checks || body.precheck?.checks || body.checks || []
      return issues.concat(checks.filter(item => item.status === 'blocked'))
    },
    showServerErrors(issues) {
      if (!issues.length) return false
      const errors = {}
      for (const { field, message, status } of issues) {
        if (!field || !message) continue
        if (field === 'platform_payment_confirmed' || field === 'platform_payment_token') {
          this.platformPaymentChecked = false
          errors.platform_payment_confirmed = message
          continue
        }
        if (field === 'customer') {
          const missing = this.confirmationContactErrors()
          if (Object.keys(missing).length) Object.assign(errors, missing)
          else errors.customer_id = message
          continue
        }
        const match = field.match(/^lines\.(\d+)\.(.+)$/)
        if (match) {
          // Laravel errors 是提交数组的零基下标，确认预检的 checks 使用业务行号。
          const index = Number(match[1])
          const row = status === 'blocked'
            ? this.form.lines.find(line => Number(line.line_no) === index) || this.form.lines[index - 1]
            : this.form.lines[index]
          if (!row) { errors.lines = message; continue }
          let key = match[2].replace(/^configuration_snapshot\./, '').replace(/^bom_options\./, 'bom:')
          if (key === 'product_id') key = 'sku_id'
          if (key === 'special_custom_description') key = 'customization_description'
          if (/^(confirmed_drawing_|drawing_snapshot|technical_attachment_snapshot)/.test(key)) key = 'drawings'
          const options = lineOptionDefinitions(row)
          if (['electric', 'need_pump'].includes(key) && row.bom_option_definitions_preview.length) key = 'bom:' + key
          if (key.startsWith('bom:') && !options.some(option => option.option_code === key.slice(4))) {
            key = !options.length && ['bom:electric', 'bom:need_pump'].includes(key) ? key.slice(4) : 'sku_id'
          }
          if (key === 'customization_description' && !row.is_customized && !row.is_special_customized) key = 'sku_id'
          if (!key.startsWith('bom:') && !['sku_id', 'unit_price', 'order_qty', 'electric', 'need_pump', 'valid_days', 'customization_description', 'drawings', 'remark'].includes(key)) key = 'sku_id'
          errors[this.lineField(row, key)] = message
          continue
        }
        let key = ({ customer_name: 'customer_id', contact_phone: 'customer_phone', salesperson_id: 'sales_user_legacy_id', carrier_id: 'default_carrier_id' })[field] || field
        if (key === 'region_id' || key === 'customer_address_id') key = 'shipping_region_id'
        if (['full_address', 'address', 'addresses'].includes(key)) key = 'shipping_detail_address'
        if (key === 'platform' && this.platformChildrenOptions.length && /子平台|子渠道/.test(message)) key = 'platform2'
        if (key === 'platform2' && !this.platformChildrenOptions.length) key = 'platform'
        if (['customer_id', 'customer_phone', 'shipping_region_id', 'shipping_detail_address', 'contact_name', 'sales_user_legacy_id', 'order_time', 'platform', 'platform2',
          'platform_buyer_id', 'origin_order_no', 'payment_method_id', 'funding_policy_id', 'agreed_deposit_amount', 'required_delivery_date',
          'delay_date', 'default_carrier_id', 'lines'].includes(key)) errors[key] = message
      }
      return Object.keys(errors).length > 0 && this.showValidationErrors(errors)
    },
    async handleConfirmationFailure(id, issues, message) {
      if (this.pageRoute.path === `/sales/orders/${id}/edit`) {
        if (await this.load() && !this.showServerErrors(issues)) this.$message.error(message)
        return
      }
      // 新单已保存，即使确认失败也必须进入已保存的单据，避免重复创建。
      const destination = this.draftDestination(id)
      if (typeof destination === 'object' && issues.length) pendingDraftValidation = { id, issues, message }
      else this.$message.error(message)
      await this.$router.replace(destination)
    },
    async persistOrder(andConfirm) {
      if (this.opportunityContextLoading) return this.$message.warning('商机来源正在加载')
      if (this.opportunityContextError) return this.$message.error(this.opportunityContextError)
      if (this.showValidationErrors(this.collectValidationErrors(andConfirm))) return
      const savedOrder = this.editOrderMeta
      const originalOrderNo = this.form.origin_order_no.trim()
      const keepLegacyOriginalOrderNo = this.keepLegacyOriginalOrderNo()
      this.syncHeaderFlags()
      const carrier = this.selectedCarrier
      const payload = {
        ...withoutInternalFreight(this.form),
        contact_phone: this.form.customer_phone,
        customer_address_id: this.form.customer_address_id,
        shipping_region_id: this.form.shipping_region_id,
        shipping_detail_address: this.form.shipping_detail_address.trim(),
        full_address: this.shippingFullAddress,
        address: this.shippingFullAddress,
        quickly: this.form.is_urgent,
        delay: this.form.is_delay,
        origin_order_no: originalOrderNo || null,
        deleted_line_ids: this.deletedLineIds,
        funding_policy_id: this.form.funding_policy_id || null,
        agreed_deposit_amount: this.agreedDepositPayload,
        share_user: this.form.is_share ? this.form.share_user : [],
        default_carrier_id: this.form.carrier_id || null,
        order_remark: this.form.remark || null,
        logistics_requirement: (this.form.shipping_snapshot || {}).customer_logistics_note || null,
        customer_remark: (this.form.customer_snapshot || {}).remark || null,
        contract_attachments: JSON.stringify(this.contractFiles),
        shipping_snapshot: {
          ...withoutInternalFreight(this.form.shipping_snapshot),
          carrier_id: this.form.carrier_id || null,
          carrier_name: carrier ? carrier.name : null
        },
        logistics_snapshot: withoutInternalFreight(this.form.logistics_snapshot),
        lines: this.form.lines.map((line, index) => ({
          ...withoutLineHints(line),
          line_no: index + 1,
          amount: this.lineAmount(line),
          configuration_snapshot: {
            ...(line.configuration_snapshot || {}),
            need_pump: line.need_pump,
            electric: line.electric || null,
            is_customized: line.is_customized,
            is_special_customized: line.is_special_customized,
            special_custom_description: line.customization_description || null
          },
          item_id: null,
          item_name: null,
          product_snapshot: null,
          sku_snapshot: null,
          item_snapshot: null,
          bom_snapshot: null,
          routing_snapshot: null
        }))
      }
      delete payload.created_by
      delete payload.created_by_legacy_id
      delete payload.creator
      delete payload.sales_channel_id
      delete payload.transaction_mode
      delete payload.platform_payment_confirmed
      delete payload.platform_payment_token
      if (!this.isEdit && this.effectiveDelegatedSalesUser) payload.delegated_owner_legacy_id = this.effectiveDelegatedSalesUser.id
      else delete payload.delegated_owner_legacy_id
      if (keepLegacyOriginalOrderNo) delete payload.origin_order_no
      if (this.isOnlinePlatform && this.canRecordPlatformPayment) {
        const paymentChoiceChanged = this.platformPaymentBasisChanged
          ? this.platformPaymentChecked
          : this.platformPaymentChecked !== this.savedPlatformPayment
        if (!this.isEdit || paymentChoiceChanged) payload.platform_payment_confirmed = this.platformPaymentChecked
        // 预览和提交都使用打开订单时的令牌，退款或撤销核对后必须先读到最新状态。
        if (this.isConfirmedEdit && payload.platform_payment_confirmed && savedOrder.funding_status?.platform_payment_token) {
          payload.platform_payment_token = savedOrder.funding_status.platform_payment_token
        }
      }
      if (this.isConfirmedEdit) {
        this.impactPlatformPaymentBasis = this.isOnlinePlatform && this.canRecordPlatformPayment ? this.platformPaymentBasis : null
        payload.expected_version = this.editOrderMeta.business_version
        // 变更前后沿用同一载荷，返回修改或预览失败时保留原快照和原始定金基准。
        const cents = value => (value === null || value === undefined || value === '' ? null : Math.round(Number(value) * 100))
        const policyChanged = Number(payload.funding_policy_id) !== Number(savedOrder.funding_policy_id)
        const depositChanged = (this.depositSupported || policyChanged) && cents(this.agreedDepositPayload) !== cents(this.loadedAgreedDeposit)
        const actions = savedOrder.allowed_actions || {}
        if (depositChanged && !policyChanged && !actions.production_released && !actions.edit_agreed_deposit) return this.$message.error('没有修改约定定金的权限')
        if (depositChanged) payload.expected_agreed_deposit_amount = this.loadedAgreedDeposit
        else delete payload.agreed_deposit_amount
        let response
        try { response = await previewSalesOrderEditImpact(this.pageRoute.params.id, payload) } catch (error) {
          if (this.handleCustomerIdentityConflict(error)) return
          throw error
        }
        const { data } = response
        const impact = data.data
        if (!this.paymentPreviewCurrent()) return
        if (!impact || Number(impact.change_count || 0) === 0) {
          this.impactPayload = null
          this.impactDialogVisible = false
          if (impact && payload.platform_payment_confirmed && this.standalonePlatformPayment && this.canCheckPlatformPayment) {
            return this.persistPlatformPayment()
          }
          this.$message.info('未检测到需要保存的订单修改')
          return
        }
        this.impactPayload = payload
        this.impactReason = ''
        this.impactSubmitError = ''
        this.applyImpactPreview(impact)
        this.impactDialogVisible = true
        return
      }
      const form = this.form
      const reservation = this.numberReservation
      let draftMessage = '订单草稿已保存'
      if (this.canRecordPlatformPayment && this.platformPaymentAutoReset && !this.isOnlinePlatform) draftMessage += '，成交平台已变更，原平台款项核对已重置'
      let response
      try { response = await saveSalesOrder(payload) } catch (error) {
        const fields = error.response?.data?.errors
        // 只有服务端明确拒绝失效的编号才换会话。超时或网络错误必须用原键重试，附件仍按原草稿令牌绑定。
        if (!payload.id && this.form === form && !this._isDestroyed && error.response?.status === 422 &&
          (fields?.reservation_token || fields?.creation_session_id) && /失效|过期/.test(error.userMessage || '')) {
          clearCreatePageReservation(reservation)
          form.sales_order_no = ''
          delete form.reservation_token
          await this.initializeSalesOrderNumber()
          return this.$message.warning('预占编号已失效，已重新申请，请重试保存')
        }
        if (this.handleCustomerIdentityConflict(error)) return
        throw error
      }
      const { data } = response
      const id = data.data.id
      if (!payload.id) clearCreatePageReservation(reservation)
      if (this._isDestroyed || form !== this.form) return
      for (const line of form.lines) this.$delete(line, 'use_current_bom_options')
      if (!payload.id) {
        // 后续确认失败或超时也不能再走 POST 新建。
        this.$set(form, 'id', id)
        this.numberReservation = null
      }
      if (andConfirm) {
        let response
        try {
          response = await confirmSalesOrder(id)
        } catch (error) {
          if (this._isDestroyed || this.form !== form) return
          return this.handleConfirmationFailure(id, this.validationIssues(error), error.userMessage || '草稿已保存，请核对确认结果')
        }
        if (this._isDestroyed || form !== this.form) return
        const result = response.data.data || response.data
        const blocked = (result.checks || []).filter(item => item.status === 'blocked')
        if (!result.passed || blocked.length) {
          return this.handleConfirmationFailure(id, blocked, blocked[0]?.message || result.message || '确认前检查未通过，请补齐资料后重试')
        }
        this.$message.success(result.message || '订单已确认，可直接进行生产确认，或等待生产端核对排产。')
        if (!this.$can('sales_order.view')) return this.$router.push('/console')
        this.$router.push(`/sales/orders/${id}/detail`)
      } else {
        this.$message.success({ message: draftMessage, customClass: 'sales-order-saved' })
        const editPath = `/sales/orders/${id}/edit`
        if (this.pageRoute.path !== editPath) this.$router.push(this.draftDestination(id))
        else await this.load()
      }
    },
    changeDeposit(value) {
      // 清空恢复条款默认值。只有明确填写 0 才将账期发货的约定门槛降为零。
      if (value == null || value === '') return this.resetDeposit()
      this.depositEdited = true
      this.agreedDeposit = value
    },
    resetDeposit() {
      this.depositEdited = false
      this.agreedDeposit = null
    },
    lineAmount(line) {
      const amount = Number(line.order_qty || 0) * Math.abs(Number(line.unit_price || 0))
      return line.line_type === 'deduction' ? -amount : Number(line.order_qty || 0) * Number(line.unit_price || 0)
    },
    linePriceEmpty(line) {
      return line.unit_price === null || line.unit_price === undefined || String(line.unit_price).trim() === ''
    },
    lineAmountText(line) {
      if (this.linePriceEmpty(line)) return '待填单价'
      const amount = this.lineAmount(line)
      if (line.line_type !== 'deduction' && line.product_id && !Number(line.unit_price || 0)) return `${this.money(0)} 赠送`
      return this.money(amount)
    },
    linePriceMessage(line) {
      if (this.linePriceEmpty(line)) return line.line_type === 'deduction' ? '请填写扣减金额' : '请填写单价，赠送填 0'
      if (!validNumber(line.unit_price)) return '请填写有效单价'
      const price = Number(line.unit_price)
      if (line.line_type === 'deduction') return price > 0 ? '' : '扣减金额须大于 0'
      return price >= 0 ? '' : '单价不能小于 0'
    },
    money(value) {
      return salesMoney(value || 0, this.form.currency)
    },
    lineTypeText(line) {
      if (line.is_purchase_fulfilled) return '外购备货'
      return ({ physical: '实物备货', service: '服务项目', no_delivery: '无需发货', auxiliary: '辅助录入', fee: '费用', deduction: '扣减项' })[line.line_type] || line.line_type
    }
  }
}
</script>

<style scoped>
/* ==========================================================================
   销售订单新增 / 编辑：高质感工业森林绿 (#008b4b) 四段式工作台
   ========================================================================== */
.sales-form-page {
  position: relative;
  min-width: 0;
  z-index: 5;
  min-height: 100vh;
  background: #f4f7f9;
  color: #0f172a;
  max-width: 100%;
  overflow-x: hidden;
  padding: 12px 16px 28px;
  box-sizing: border-box;
}

/* 1. 顶部主控导航与实时 KPI 看板 */
.form-toolbar.hero-top-bar {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px 18px;
  min-height: 64px;
  padding: 12px 20px;
  margin-bottom: 14px;
  background: rgba(255, 255, 255, 0.98);
  backdrop-filter: blur(8px);
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04), 0 4px 12px rgba(15, 23, 42, 0.02);
  overflow: hidden;
}
.form-toolbar.hero-top-bar::before {
  content: '';
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 3px;
  background: linear-gradient(90deg, #008b4b 0%, #10b981 55%, #059669 100%);
}
.toolbar-title {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}
.back-btn {
  width: 36px;
  height: 36px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
  color: #475569;
  cursor: pointer;
  display: inline-flex;
  min-width: 0;
  overflow-wrap: anywhere;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  transition: all 0.15s ease;
  flex-shrink: 0;
}
.back-btn:hover {
  color: #008b4b;
  background: #ecfdf5;
  border-color: #86efac;
}
.toolbar-title-meta {
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.toolbar-crumb {
  font-size: 12px;
  color: #94a3b8;
  line-height: 1.3;
}
.toolbar-crumb span {
  color: #475569;
  font-weight: 500;
}
.toolbar-heading-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.main-title {
  margin: 0;
  font-size: 18px;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.01em;
  white-space: nowrap;
}
.order-no-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 10px;
  border-radius: 6px;
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  color: #00763f;
  font-size: 12px;
  font-weight: 600;
  font-family: Menlo, Consolas, monospace;
}
.order-no-pill .pill-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #008b4b;
}
.order-stage-pill {
  padding: 2px 8px;
  border-radius: 5px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
  font-size: 12px;
  font-weight: 600;
}
.order-stage-pill.is-confirmed {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #00763f;
}

/* 顶部嵌入式 KPI 胶囊条 */
.toolbar-kpi-capsule {
  display: flex;
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  flex-wrap: wrap;
  align-items: center;
  gap: 16px;
  margin-left: auto;
  padding: 6px 14px;
  border-radius: 8px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.kpi-mini-item {
  display: flex;
  align-items: center;
  gap: 8px;
}
.kpi-mini-icon {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  color: #64748b;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  font-weight: 700;
  flex-shrink: 0;
}
.kpi-mini-icon.is-emerald {
  background: #ecfdf5;
  border-color: #bbf7d0;
  color: #008b4b;
}
.kpi-mini-body {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.kpi-mini-label {
  font-size: 11px;
  color: #94a3b8;
  line-height: 1;
}
.kpi-mini-val {
  font-size: 12px;
  color: #334155;
  font-weight: 600;
  line-height: 1.2;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.kpi-mini-val strong {
  color: #0f172a;
  font-weight: 700;
}
.summary-amount {
  color: #008b4b !important;
  font-size: 15px !important;
  font-weight: 800 !important;
}
.kpi-mini-divider {
  width: 1px;
  height: 24px;
  background: #e2e8f0;
}
.toolbar-actions {
  display: flex;
  min-width: 0;
  max-width: 100%;
  gap: 8px;
  flex-wrap: wrap;
}
.toolbar-actions .el-button + .el-button {
  margin-left: 0;
}
.toolbar-actions .ai-order-action,
.ai-prefill-banner .el-button:hover,
.ai-prefill-banner .el-button:focus {
  color: #00763f;
  background: #f0fdf4;
  border-color: #bbf7d0;
  border-radius: 6px;
}
.toolbar-actions .ai-order-action:not(.is-disabled):hover {
  color: #006334;
  border-color: #008b4b;
}
.ai-prefill-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  box-sizing: border-box;
  min-width: 0;
  padding: 11px 16px;
  border: 1px solid #bbf7d0;
  border-left: 4px solid #008b4b;
  border-radius: 10px;
  background: #f0fdf4;
  color: #047857;
  font-size: 13px;
  line-height: 1.6;
}
.ai-prefill-banner > div {
  flex: 1 1 400px;
  min-width: 0;
  overflow-wrap: anywhere;
}
.ai-prefill-banner strong {
  color: #064e3b;
}
.ai-prefill-banner .el-button {
  flex-shrink: 0;
}
.sales-form-page .ai-review-field ::v-deep .el-input__inner {
  background: #fffbeb;
  border-color: #fcd34d;
}

/* 主体布局 */
.form-body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
  gap: 14px;
}
.stage-tip {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 14px;
  border-radius: 8px;
  font-size: 13px;
  line-height: 1.5;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #00763f;
}
.stage-tip i {
  font-size: 15px;
  color: #008b4b;
  flex-shrink: 0;
  margin-top: 2px;
}
.stage-tip--warning {
  background: #fffbeb;
  border-color: #fde68a;
  color: #92400e;
}
.stage-tip--warning i {
  color: #d97706;
}

.top-grid {
  display: grid;
  grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
  gap: 14px;
  align-items: stretch;
}
.extra-grid {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 3fr) minmax(0, 4fr);
  gap: 14px;
  align-items: stretch;
}

/* 卡片容器 */
.panel {
  min-width: 0;
  height: 100%;
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 0;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03), 0 4px 10px rgba(15, 23, 42, 0.015);
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
  overflow: hidden;
}
.panel:hover {
  border-color: #cbd5e1;
  box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04), 0 8px 18px rgba(15, 23, 42, 0.02);
}
.panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 12px;
  padding: 12px 18px;
  border-bottom: 1px solid #f1f5f9;
  background: linear-gradient(180deg, #ffffff 0%, #fafbfc 100%);
}
.panel-title-wrap {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  min-width: 0;
}
.panel-header h3 {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  font-weight: 700;
  color: #0f172a;
}
.panel-header h3::before {
  content: '';
  width: 4px;
  height: 16px;
  border-radius: 2px;
  background: linear-gradient(180deg, #008b4b 0%, #10b981 100%);
  box-shadow: 0 1px 3px rgba(0, 139, 75, 0.25);
}
.panel-subtitle {
  font-size: 12px;
  color: #94a3b8;
  font-weight: 400;
}
.panel-rule-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 5px;
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  color: #00763f;
  font-size: 12px;
  font-weight: 500;
}
.panel-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.panel-actions .el-button + .el-button {
  margin-left: 0;
}
.count-pill {
  padding: 1px 8px;
  line-height: 18px;
  border-radius: 10px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 12px;
  font-weight: 600;
}
.count-pill.is-emerald {
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  color: #00763f;
}

/* 订单核心信息：双层语义分区 */
.basic-layers {
  flex: 1;
  padding: 14px 18px 16px;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  gap: 14px;
}
.layer-block {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.layer-recessed {
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  padding: 12px 14px 14px;
  border-radius: 8px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.layer-heading {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 700;
  color: #475569;
}
.layer-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #008b4b;
}
.layer-dot.is-emerald {
  background: #10b981;
}
.layer-dot.is-amber {
  background: #f59e0b;
}
.layer-sub-hint {
  margin-left: auto;
  font-size: 12px;
  font-weight: 400;
  color: #94a3b8;
}

/* 客户与收货档案 */
.customer-body {
  flex: 1;
  min-width: 0;
  box-sizing: border-box;
  overflow-wrap: anywhere;
  padding: 14px 18px 16px;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  gap: 12px;
}
.customer-body > .field-grid {
  flex: 1;
  align-content: flex-start;
}

/* 字段网格与控件精修 */
.field-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px 12px;
}
.field-grid.grid-cols-4 {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
.field-grid.grid-cols-3 {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.field-grid.grid-cols-2 {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.field-grid.compact {
  gap: 8px 10px;
}
.logistics-card > .field-grid {
  padding: 14px 18px 16px;
}
.field {
  display: flex;
  flex-direction: column;
  gap: 5px;
  min-width: 0;
}
.field.span-2 {
  grid-column: span 2;
}
.field.span-full {
  grid-column: 1 / -1;
}
.credit-hint {
  color: #92500b;
  line-height: 1.5;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.field > label {
  display: flex;
  min-width: 0;
  flex-wrap: wrap;
  overflow-wrap: anywhere;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  line-height: 1.35;
  white-space: normal;
}
.field > label.required::before {
  content: '*';
  color: #ef4444;
  font-weight: 700;
  margin-right: 1px;
}
.field-label-tag {
  margin-left: auto;
  font-size: 11px;
  font-weight: 500;
  color: #008b4b;
}
.label-inline-btn {
  margin-left: auto !important;
  padding: 0 !important;
  font-size: 12px !important;
  color: #008b4b !important;
}
.field ::v-deep .el-select,
.field ::v-deep .el-date-editor.el-input,
.field ::v-deep .el-input-number {
  width: 100%;
}
.field ::v-deep .el-input-number .el-input__inner {
  text-align: left;
}
.field ::v-deep .el-input__inner,
.field ::v-deep .el-textarea__inner {
  border-radius: 6px;
  border-color: #cbd5e1;
  color: #0f172a;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.field ::v-deep .el-input__inner:hover,
.field ::v-deep .el-textarea__inner:hover {
  border-color: #94a3b8;
}
.field ::v-deep .el-input__inner:focus,
.field ::v-deep .el-textarea__inner:focus {
  border-color: #008b4b !important;
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.12);
}
.erp-system-number ::v-deep .el-input__inner {
  font-family: Menlo, Consolas, monospace;
  font-weight: 600;
  color: #475569 !important;
  background: #f8fafc !important;
}

/* 分段式单选按钮组（内贸/外贸、个人/企业） */
.erp-segmented-radio {
  display: inline-flex;
  min-width: 0;
  box-sizing: border-box;
  width: 100%;
  padding: 2px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 7px;
}
.erp-segmented-radio ::v-deep .el-radio-button {
  flex: 1;
  min-width: 0;
}
.erp-segmented-radio ::v-deep .el-radio-button__inner {
  width: 100%;
  border: 0 !important;
  border-radius: 5px !important;
  background: transparent;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
  padding: 6px 8px;
  box-shadow: none !important;
}
.erp-segmented-radio ::v-deep .el-radio-button__orig-radio:checked + .el-radio-button__inner {
  background: #ffffff !important;
  color: #008b4b !important;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08) !important;
}

/* 平台核对与子渠道共用一行，空间不足时整组下移，提示可继续折行。 */
.platform-inline-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.platform-select-item {
  flex: 1 1 128px;
  min-width: 0;
}
.platform-payment-field {
  flex: 0 1 auto;
  min-width: 0;
  max-width: 100%;
}
.platform-payment-inline {
  display: flex;
  box-sizing: border-box;
  min-width: 0;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  min-height: 32px;
  padding: 3px 10px;
  border-radius: 6px;
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  white-space: normal;
}
.platform-payment-inline .el-checkbox {
  min-width: 0;
  margin-right: 0;
  white-space: normal;
}
.platform-payment-inline ::v-deep .el-checkbox__label {
  padding-left: 6px;
  font-size: 12px;
  font-weight: 700;
  color: #00763f;
}
.platform-payment-inline ::v-deep .el-checkbox.is-disabled .el-checkbox__label {
  color: #64748b;
}
.platform-payment-inline ::v-deep .el-checkbox__input.is-checked .el-checkbox__inner {
  background-color: #008b4b;
  border-color: #008b4b;
}
.platform-payment-inline ::v-deep .el-checkbox__input.is-focus .el-checkbox__inner,
.platform-payment-inline ::v-deep .el-checkbox__input:not(.is-disabled) .el-checkbox__inner:hover {
  border-color: #008b4b;
}
.platform-payment-inline ::v-deep .el-checkbox__input.is-focus .el-checkbox__inner {
  box-shadow: 0 0 0 3px rgba(0, 139, 75, 0.15);
}
.platform-payment-field.is-invalid ::v-deep .el-checkbox__label {
  color: #dc2626;
}
.platform-inline-meta {
  font-size: 12px;
  color: #475569;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.platform-payment-inline .platform-inline-meta {
  min-width: 0;
  white-space: normal;
  overflow: visible;
  overflow-wrap: anywhere;
  line-height: 1.5;
}
.platform-payment-inline .platform-reset-tip {
  color: #b45309;
  font-weight: 600;
}
.source-opportunity-link {
  white-space: normal;
  text-align: left;
  word-break: break-word;
  line-height: 1.5;
  padding: 3px 0;
}
.platform-amount {
  color: #008b4b;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}
.platform-save-btn {
  padding: 4px 8px !important;
}

/* 加急与延期卡片式开关 */
.switch-card-pair {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
.switch-card {
  display: flex;
  min-width: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 32px;
  padding: 3px 8px;
  border-radius: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  transition: border-color 0.15s ease, background 0.15s ease;
  box-sizing: border-box;
}
.switch-card.is-urgent-on {
  background: #fef2f2;
  border-color: #fecaca;
}
.switch-card.is-delay-on {
  background: #ecfdf5;
  border-color: #bbf7d0;
}
.switch-card-title {
  overflow-wrap: anywhere;
  font-size: 12px;
  font-weight: 700;
  color: #1e293b;
  min-width: 0;
  white-space: normal;
}
.switch-card .el-switch {
  flex-shrink: 0;
}

.inline-pair {
  display: flex;
  gap: 8px;
  min-width: 0;
}
.inline-pair > * {
  flex: 1 1 0;
  min-width: 0;
}
.inline-pair > .el-button {
  flex: 0 0 auto;
}
.deposit-hint {
  color: #64748b;
  font-size: 12px;
  line-height: 18px;
}
.deposit-hint .el-button {
  padding: 0;
  margin-left: 4px;
  font-size: 12px;
}
.inline-switch-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  height: 32px;
  padding: 0 10px;
  border-radius: 6px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
}
.input-addon {
  display: flex;
  align-items: stretch;
  min-width: 0;
}
.input-addon ::v-deep .el-input-number {
  flex: 1;
  min-width: 0;
}
.input-addon .addon {
  display: inline-flex;
  align-items: center;
  padding: 0 9px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}
.input-addon .addon:first-child {
  border-right: 0;
  border-radius: 6px 0 0 6px;
}
.input-addon .addon:last-child {
  border-left: 0;
  border-radius: 0 6px 6px 0;
}
.input-addon .addon:first-child + ::v-deep .el-input-number .el-input__inner {
  border-radius: 0 6px 6px 0;
}
.input-addon ::v-deep .el-input-number:first-child .el-input__inner {
  border-radius: 6px 0 0 6px;
}
.muted-text {
  color: #94a3b8;
  font-size: 12px;
}
.danger-link {
  color: #ef4444 !important;
}
.danger-link:hover {
  color: #dc2626 !important;
}

/* 主题绿按钮 */
.btn-emerald-primary {
  background: linear-gradient(135deg, #008b4b 0%, #059669 100%) !important;
  border-color: #00763f !important;
  color: #ffffff !important;
  font-weight: 600;
  box-shadow: 0 1px 2px rgba(0, 139, 75, 0.2);
}
.btn-emerald-primary:hover {
  background: linear-gradient(135deg, #00763f 0%, #047857 100%) !important;
}
.btn-emerald-plain {
  color: #00763f !important;
  background: #ecfdf5 !important;
  border-color: #86efac !important;
  font-weight: 600;
}
.btn-emerald-plain:hover {
  background: #d1fae5 !important;
  border-color: #008b4b !important;
  color: #006334 !important;
}

/* 3. 订单行明细 */
.order-lines {
  container-type: inline-size;
}
.order-lines > .panel-header {
  background: #fff;
}
.order-lines h3 {
  font-size: 15px;
}
.order-lines h3::before {
  width: 3px;
  background: #008b4b;
  box-shadow: none;
}
.order-lines .count-pill {
  color: #475569;
  font-weight: 500;
}
.order-lines .panel-actions {
  margin-left: auto;
}
.order-lines .el-button {
  border-radius: 6px;
  font-weight: 600;
}
.order-lines .el-button--default:not(.is-disabled) {
  background: #fff;
  border-color: #d8e0e8;
  color: #334155;
}
.order-lines .el-button--default:not(.is-disabled):hover,
.order-lines .el-button--default:not(.is-disabled):focus-visible {
  border-color: #008b4b;
  color: #00763f;
}
.order-lines .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.order-lines .el-button--success:hover,
.order-lines .el-button--success:focus-visible {
  background: #00763f;
  border-color: #00763f;
}
.order-line-strips {
  --signals-width: clamp(278px, 24cqw, 356px);
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
  padding: 14px 16px;
  background: #f8fafc;
}
.order-line-strips:has(.signal-price) {
  --signals-width: clamp(334px, 16cqw + 154px, 416px);
  --bom-column: minmax(149px, 1.9fr);
}
.order-line-strip {
  position: relative;
  min-width: 0;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}
.order-line-strip.is-selected,
.order-line-strip.is-expanded {
  border-color: #86efac;
  box-shadow: 0 2px 6px rgba(0, 139, 75, 0.07);
}
.order-line-strip.is-selected::before,
.order-line-strip.is-expanded::before {
  content: '';
  position: absolute;
  inset: 0 auto 0 0;
  width: 3px;
  border-radius: 9px 0 0 9px;
  background: #008b4b;
  pointer-events: none;
}
.strip-main,
.strip-product,
.strip-name,
.strip-draft,
.strip-input,
.strip-custom,
.strip-drawing-actions,
.line-total-bar,
.line-metrics {
  display: flex;
  align-items: center;
  min-width: 0;
}
.strip-main {
  padding: 9px 16px;
  gap: clamp(10px, 5cqw - 46px, 18px);
}
.strip-main button {
  border: 0;
  padding: 0;
  color: inherit;
  background: transparent;
  cursor: pointer;
  white-space: nowrap;
}
.order-line-strip ::v-deep button:focus-visible,
.strip-drawing-actions ::v-deep .el-upload:focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 2px;
}
.strip-choice {
  flex: 1;
}
.strip-product {
  gap: 10px;
}
.strip-index {
  flex: 0 0 26px;
  text-align: center;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
  color: #64748b;
}
.is-selected .strip-index,
.is-expanded .strip-index {
  color: #008b4b;
  font-weight: 700;
}
.strip-thumbnail,
.product-image-state {
  display: grid;
  place-items: center;
  color: #91a89c;
  font-size: 20px;
}
.strip-thumbnail {
  flex: 0 0 44px;
  height: 44px;
  border-radius: 7px;
  border: 1px solid #eef2f6;
  background: #fff;
}
.strip-thumbnail .el-image,
.product-image-state {
  width: 100%;
  height: 100%;
  border-radius: inherit;
}
.strip-identity {
  flex: 1;
  min-width: 0;
}
.strip-name {
  gap: 6px;
  color: #0f172a;
  font-size: 14px;
  font-weight: 700;
  line-height: 17px;
}
.strip-identity .strip-spec {
  display: block;
  width: 100%;
  text-align: left;
  white-space: normal;
  overflow-wrap: anywhere;
  margin-top: 1px;
  color: #475569;
  font-size: 12px;
  line-height: 15px;
}
.strip-name button {
  min-width: 0;
  text-align: left;
  white-space: normal;
  overflow-wrap: anywhere;
}
.strip-code,
.strip-tag,
.strip-unit {
  min-width: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.strip-identity button:hover,
.strip-identity button:focus-visible,
.strip-identity .sku-prompt {
  color: #008b4b;
}
.strip-code {
  max-width: 42%;
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #64748b;
  font: 12px/18px Consolas, monospace;
}
.strip-item {
  color: #64748b;
  font-size: 11px;
  display: inline-block;
  max-width: 100%;
  vertical-align: top;
}
.strip-spec .strip-tag {
  display: inline-block;
  margin-left: 3px;
  line-height: 15px;
  vertical-align: top;
}
.strip-tag {
  flex-shrink: 0;
  max-width: 100%;
  padding: 0 7px;
  color: #475569;
  background: #f1f5f9;
  border-radius: 999px;
  font-size: 11px;
  line-height: 18px;
}
.strip-tag.is-custom {
  color: #92400e;
  background: #fef3c7;
}
.strip-tag.is-electric {
  color: #00763f;
  background: #ecfdf5;
}
.strip-spec .is-electric {
  max-width: calc(100% - 3px);
  white-space: normal;
  overflow-wrap: anywhere;
}
.strip-draft {
  flex-wrap: wrap;
  gap: 10px;
}
.strip-draft button {
  height: 30px;
  padding: 0 14px;
  background: #f0fdf4;
  border: 1px dashed #6ac899;
  border-radius: 999px;
  color: #008b4b;
  font-size: 13px;
  font-weight: 600;
}
.strip-draft button:hover {
  background: #dcfce7;
  border-color: #008b4b;
}

/* 可用量、履约建议和 BOM 均为录单时的参考值。 */
.strip-signals {
  box-sizing: border-box;
  flex: 0 0 var(--signals-width);
  min-width: 0;
  display: grid;
  grid-template-columns: minmax(min-content, 1fr) 86px var(--bom-column, minmax(0, 1fr));
  align-items: center;
  background: #f8fafc;
  border: 1px solid #edf2f7;
  border-radius: 7px;
  padding: 5px 12px;
  font-size: 11px;
  line-height: 14px;
  color: #94a3b8;
}
.strip-signals.is-empty {
  display: block;
  background: transparent;
  border-color: transparent;
  text-align: center;
  font-size: 12px;
  line-height: 18px;
}
.strip-signal {
  min-width: 0;
  padding-right: 6px;
}
.strip-signal + .strip-signal {
  border-left: 1px solid #e2e8f0;
  padding-left: 7px;
}
.strip-signal:last-child {
  padding-right: 0;
}
.signal-value {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0 4px;
  margin-top: 2px;
  color: #64748b;
  font: 700 12px/14px Consolas, monospace;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}
.signal-value strong {
  min-width: 0;
  font-weight: inherit;
}
.signal-value small {
  font-size: 11px;
  font-weight: 500;
}
.signal-value .with-dot::before {
  content: '';
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-right: 5px;
  vertical-align: 2px;
  border-radius: 50%;
  background: currentColor;
}
.signal-value.is-ready {
  color: #008b4b;
}
.signal-value.is-warn {
  color: #b45309;
}
.signal-value.is-make {
  color: #006334;
}
.signal-value.is-neutral .with-dot::before {
  background: #94a3b8;
}
.strip-main .signal-price {
  min-width: 0;
  font: 500 11px/14px Consolas, monospace;
  white-space: normal;
  overflow-wrap: anywhere;
  color: #64748b;
}
.strip-main .signal-price:disabled {
  cursor: default;
}
.strip-main .signal-price:enabled:hover,
.strip-main .signal-price:focus-visible {
  color: #008b4b;
  text-decoration: underline;
  text-underline-offset: 2px;
}

/* 数量、单价和小计在所有订单行共用一组列宽。 */
.strip-math {
  display: grid;
  grid-template-columns: 88px 14px 122px 14px 98px;
  align-items: center;
  gap: 8px;
  font-variant-numeric: tabular-nums;
}
.strip-input {
  height: 32px;
  background: #fff;
  border: 1px solid #d8e0e8;
  border-radius: 7px;
}
.strip-input .el-input {
  flex: 1;
  min-width: 0;
}
.strip-input ::v-deep .el-input__inner {
  height: 30px;
  line-height: 30px;
  padding: 0 8px;
  border: 0;
  border-radius: 7px;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
}
.strip-input ::v-deep .el-input__inner::placeholder {
  color: #94a3b8;
}
.strip-unit,
.strip-currency {
  padding: 0 8px;
  color: #475569;
  line-height: 16px;
}
.strip-unit {
  max-width: 45%;
  border-left: 1px solid #e2e8f0;
}
.strip-currency {
  border-right: 1px solid #e2e8f0;
}
.strip-input:has(.ai-review-field) {
  border-color: #fcd34d;
  background: #fffbeb;
}
.strip-input:focus-within {
  border-color: #008b4b;
  box-shadow: 0 0 0 2px rgba(0, 139, 75, 0.1);
}
.strip-symbol {
  color: #94a3b8;
  font-size: 16px;
  text-align: center;
}
.strip-subtotal {
  min-width: 0;
  text-align: right;
  font-size: 14px;
  color: #0f172a;
  overflow-wrap: anywhere;
}
.strip-subtotal.is-deduction {
  color: #dc2626;
}
.strip-subtotal.is-pending {
  color: #94a3b8;
  font-size: 13px;
  font-weight: 400;
}
.strip-ops {
  display: grid;
  grid-template-columns: 68px 36px 26px;
  align-items: center;
  justify-items: center;
  gap: 12px;
  margin-left: clamp(0px, 12cqw - 130px, 48px);
}
.strip-ops .strip-drawing-count {
  padding: 0 10px;
  border-radius: 999px;
  color: #64748b;
  background: #f1f5f9;
  line-height: 24px;
  font-size: 12px;
}
.strip-ops .strip-drawing-count.has-files {
  color: #00763f;
  background: #dcfce7;
}
.strip-ops .strip-toggle {
  color: #008b4b;
  font-size: 13px;
  font-weight: 600;
  line-height: 30px;
}
.strip-ops .strip-drawing-count:hover,
.strip-ops .strip-toggle:hover {
  color: #006334;
}
.strip-ops .strip-remove {
  width: 26px;
  height: 30px;
  font-size: 16px;
  color: #94a3b8;
}
.strip-ops .strip-remove:hover {
  color: #ef4444;
}

/* 配置和资料与主条共用卡片，不重复展示主条字段。 */
.strip-config {
  padding: 12px 16px 14px;
  border-top: 1px solid #edf2f0;
  border-radius: 0 0 10px 10px;
  background: #f9fbfb;
  scroll-margin-block: 90px 16px;
}
.strip-config-fields {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 14%)) minmax(0, 1fr) auto;
  gap: 10px 14px;
  align-items: start;
}
.strip-config-fields.has-custom {
  grid-template-columns: repeat(3, minmax(0, 14%)) repeat(2, minmax(0, 1fr)) auto;
}
/* 选配数量随 BOM 变化。留足水泵长选值的空间，多项时按当前卡片宽度折行。 */
.strip-config-fields.has-options {
  display: flex;
  flex-wrap: wrap;
}
.strip-config-fields.has-options .field {
  flex: 1 1 140px;
}
.strip-config-fields.has-options .strip-remark {
  flex-grow: 2;
}
.strip-config-fields.has-options .strip-custom {
  align-self: flex-end;
  margin-top: 0;
}
.strip-config-fields .field {
  gap: 4px;
}
.strip-config-fields .field > label {
  font-size: 11px;
  line-height: 15px;
  color: #64748b;
  font-weight: 500;
}
.strip-config ::v-deep .el-input__inner,
.strip-config ::v-deep .el-textarea__inner {
  height: 32px;
  padding: 0 10px;
  border-color: #d8e0e8;
  border-radius: 6px;
  line-height: 30px;
}
.strip-config ::v-deep .el-textarea__inner {
  padding-block: 5px;
  line-height: 20px;
  resize: none;
}
.strip-config ::v-deep .el-select .el-input__inner {
  padding-right: 28px;
  text-overflow: ellipsis;
}
.strip-config ::v-deep .el-select .el-input.is-focus .el-input__inner {
  border-color: #008b4b;
}
.strip-custom {
  gap: 6px;
  flex-wrap: wrap;
  min-height: 32px;
  margin-top: 19px;
  color: #334155;
  font-size: 12px;
  white-space: nowrap;
}
.strip-conversion {
  margin-top: 6px;
  color: #64748b;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.strip-drawings-bar {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid #edf2f0;
}
.strip-drawings-title {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: #334155;
  font-size: 13px;
  white-space: nowrap;
}
.strip-drawings-title i {
  font-size: 16px;
}
.strip-drawings-empty {
  color: #94a3b8;
}
.strip-drawing-actions {
  margin-left: auto;
  gap: 8px;
  flex-wrap: wrap;
}
.strip-drawing-actions .el-button {
  height: 30px;
  padding: 0 10px;
}
.strip-upload-hint {
  color: #64748b;
  font-size: 11px;
  line-height: 16px;
  overflow-wrap: anywhere;
}
.strip-category {
  width: 104px;
}
.strip-category ::v-deep .el-input__inner {
  height: 30px;
  font-size: 12px;
}
.strip-config .strip-category ::v-deep .el-input__inner {
  padding: 0 24px 0 6px;
}
.strip-category ::v-deep .el-input__suffix {
  right: 0;
}
.strip-category ::v-deep .el-input__icon {
  line-height: 30px;
}
.strip-drawing-actions ::v-deep .el-upload:focus {
  color: #00763f;
  border-color: #008b4b;
}

.line-total-bar {
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 16px;
  background: #fff;
  border-top: 1px solid #eef2f6;
  padding: 12px 18px;
  font-variant-numeric: tabular-nums;
}
.line-metrics {
  flex-wrap: wrap;
  gap: 8px 0;
  color: #475569;
  font-size: 12px;
}
.line-metrics span {
  padding-right: 14px;
  line-height: 14px;
  overflow-wrap: anywhere;
}
.line-metrics span + span {
  padding-left: 14px;
  border-left: 1px solid #e2e8f0;
}
.line-metrics strong {
  color: #0f172a;
}
.total-amount {
  min-width: 0;
  margin-left: auto;
  font-size: 13px;
  color: #64748b;
  text-align: right;
  overflow-wrap: anywhere;
}
.total-amount strong {
  margin-left: 8px;
  font-size: 22px;
  line-height: 1.25;
  font-weight: 700;
  vertical-align: middle;
  color: #008b4b;
}

/* 4. 下区：外贸物流、订单协同共享、合同附件 */
.logistics-card > .field-grid {
  flex: 1;
  align-content: space-between;
}
.foreign-divider {
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
  font-size: 12px;
  font-weight: 700;
  color: #00763f;
}
.share-card-body {
  flex: 1;
  padding: 14px 18px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.share-card-body > .field {
  flex: 1;
  display: flex;
  flex-direction: column;
}
.share-line {
  flex: 1;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  align-content: center;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 8px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
}
.share-line .el-tag {
  margin: 0;
}
.share-user-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 28px;
  line-height: 26px;
  padding: 0 10px 0 6px;
  border-radius: 999px;
  background: #ecfdf5;
  border-color: #bbf7d0;
  color: #00763f;
  font-weight: 600;
}
.share-avatar {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #008b4b;
  color: #ffffff;
  font-size: 11px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.btn-add-share {
  border-radius: 999px !important;
  border-style: dashed !important;
  border-color: #34d399 !important;
  color: #008b4b !important;
}
.btn-add-share:hover {
  background: #ecfdf5 !important;
}

.contract-header-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 0;
  margin-left: auto;
  justify-content: flex-end;
}
.contract-header-actions .el-button {
  margin: 0;
}
.contract-header-actions .btn-pick-opportunity-file:not(.is-disabled),
.contract-header-actions .el-button:not(.is-disabled):hover,
.contract-header-actions .el-button:not(.is-disabled):focus {
  color: #008b4b;
  border-color: #bbf7d0;
  background: #f0fdf4;
}
.contract-card {
  container: sales-files / inline-size;
}
.contract-upload-list {
  flex: 1;
  padding: 14px 18px 16px;
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
  align-items: stretch;
}
.contract-upload-list ::v-deep .el-upload {
  display: flex;
  width: 100%;
  height: 100%;
}
.upload-tile {
  min-width: 0;
  width: 100%;
  height: 100%;
  padding: 12px 8px;
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  background: #f8fafc;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  color: #1e293b;
  font-size: 12px;
  font-weight: 700;
  transition: all 0.15s ease;
  box-sizing: border-box;
}
.tile-icon {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  background: #ecfdf5;
  color: #008b4b;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  margin-bottom: 2px;
  transition: all 0.15s ease;
}
.upload-tile small {
  color: #64748b;
  font-size: 11px;
  font-weight: 400;
  line-height: 16px;
  overflow-wrap: anywhere;
  text-wrap: balance;
}
@container sales-files (max-width: 505px) {
  .contract-upload-list {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }
  .upload-tile {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 2px 10px;
    padding: 7px 10px;
    text-align: left;
  }
  .upload-tile .tile-icon {
    grid-row: span 2;
    margin-bottom: 0;
  }
  .upload-tile small {
    text-wrap: wrap;
  }
}
.upload-tile:disabled {
  color: #94a3b8;
  cursor: not-allowed;
}
.upload-tile:not(:disabled):hover {
  border-color: #008b4b;
  background: #f0fdf4;
}
.upload-tile:hover .tile-icon {
  background: #008b4b;
  color: #ffffff;
}
.contract-inline-list {
  padding: 0 18px 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.contract-inline-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-radius: 6px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  font-size: 12px;
}
.contract-inline-name {
  color: #334155;
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.contract-inline-name i {
  color: #008b4b;
  margin-right: 4px;
}

/* 控件和行卡片分别提示，不能让行卡片的错误样式污染同一行的其他输入框。 */
.order-field.is-invalid > label,
.field.invalid-channel > label {
  color: #dc2626;
}
.order-field.is-invalid ::v-deep .el-input__inner,
.order-field.is-invalid ::v-deep .el-textarea__inner,
.platform-payment-field.is-invalid .platform-payment-inline,
.strip-choice.is-invalid .strip-product,
.strip-math .is-invalid .strip-input {
  box-sizing: border-box;
  border: 1.5px solid #ef4444 !important;
  box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.14) !important;
  background: #fef2f2 !important;
}
.strip-choice.is-invalid .strip-product {
  padding: 4px;
  border-radius: 7px;
}
.strip-math .is-invalid ::v-deep .el-input__inner {
  border: 0 !important;
  box-shadow: none !important;
  background: transparent !important;
}
.strip-math:has(.is-invalid),
.platform-inline-row:has(.is-invalid) {
  align-items: start;
}
.strip-math:has(.is-invalid) > :is(.strip-symbol, .strip-subtotal) {
  line-height: 32px;
}
.order-line-strip.is-invalid {
  border-color: #fca5a5;
  box-shadow: inset 3px 0 #ef4444;
}
.order-line-strip.is-invalid::before {
  background: #ef4444;
}
.lines-error {
  padding: 0 16px;
}
.order-field.is-invalid:focus {
  outline: none;
}

/* 预检焦点高亮 */
.precheck-focus {
  outline: 2px solid #f59e0b;
  outline-offset: 2px;
  transition: outline-color 0.25s ease;
}

/* 响应式断点 */
@container (width > 1120px) {
  .strip-main:has(.strip-signal) {
    min-height: 62px;
    padding-block: 5px;
  }
  /* 允许小数库存、差额各占一行，完整保留销售单位和换算精度。 */
  .strip-signals:not(.is-empty) {
    flex: none;
    width: min-content;
    min-width: var(--signals-width);
  }
  .strip-signal:first-child .signal-value > * {
    white-space: nowrap;
  }
}
@container (1120px < width <= 1320px) {
  .order-line-strips,
  .strip-main {
    padding-inline: 10px;
  }
  .strip-main {
    gap: clamp(8px, 5cqw - 48px, 16px);
  }
  .strip-product {
    gap: 5px;
  }
  .strip-index {
    flex-basis: 18px;
  }
  .strip-name {
    gap: 4px;
    font-size: 13px;
  }
  .strip-code {
    padding-inline: 4px;
    font-size: 11px;
    line-height: 17px;
  }
  .strip-identity .strip-spec {
    font-size: 11px;
  }
  .strip-identity .strip-spec:has(.is-electric),
  .strip-spec .strip-tag {
    margin-top: 0;
    line-height: 13px;
  }
  .strip-tag {
    padding-inline: 4px;
  }
  .strip-draft {
    gap: 6px;
  }
  .strip-draft button {
    padding-inline: 9px;
  }
  .strip-math {
    grid-template-columns: 88px 14px 122px 14px 90px;
    gap: 3px;
  }
  .strip-ops {
    grid-template-columns: 56px 28px 26px;
    gap: 4px;
    margin-left: 0;
  }
  .strip-ops .strip-drawing-count {
    padding-inline: 8px;
  }
}
@container (max-width: 1120px) {
  .strip-main {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 36px 26px;
    gap: 9px 12px;
  }
  .strip-ops {
    display: contents;
  }
  .strip-toggle {
    grid-area: 1 / 2;
  }
  .strip-remove {
    grid-area: 1 / 3;
  }
  .strip-signals {
    grid-area: 2 / 1 / 3 / -1;
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .strip-math {
    grid-area: 3 / 1;
  }
  .strip-drawing-count {
    grid-area: 3 / 2 / 4 / 4;
    justify-self: center;
  }
  .strip-config-fields,
  .strip-config-fields.has-custom {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .strip-config-fields:not(.has-custom) .strip-remark {
    grid-column: span 2;
  }
}
@container (max-width: 680px) {
  .strip-config-fields,
  .strip-config-fields.has-custom {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .strip-config-fields:not(.has-custom) .strip-remark {
    grid-column: auto;
  }
  .strip-config-fields:not(.has-custom) .strip-custom {
    grid-column: 1 / -1;
    margin-top: 0;
  }
  .strip-drawing-actions {
    margin-left: 0;
  }
  .order-lines > .panel-header,
  .line-total-bar {
    padding: 12px;
  }
  .order-line-strips {
    padding: 10px;
  }
  .strip-main,
  .strip-config {
    padding-inline: 12px;
  }
  .line-metrics span {
    padding-right: 8px;
  }
  .line-metrics span + span {
    padding-left: 8px;
  }
}
@container (max-width: 520px) {
  .strip-main,
  .strip-draft,
  .strip-product {
    gap: 6px;
  }
  .strip-index {
    flex-basis: 20px;
  }
  .strip-name {
    flex-wrap: wrap;
    gap: 2px;
  }
  .strip-code {
    max-width: 100%;
  }
  .strip-draft button,
  .order-lines .panel-actions .el-button {
    padding-inline: 8px;
  }
  .strip-math {
    grid-template-columns: minmax(0, 0.9fr) 12px minmax(0, 1.28fr) 12px minmax(0, 1fr);
    gap: 4px;
  }
  .strip-input ::v-deep .el-input__inner,
  .strip-currency,
  .strip-unit {
    padding-inline: 4px;
  }
  .strip-subtotal {
    font-size: 13px;
  }
  .strip-config-fields,
  .strip-config-fields.has-custom {
    gap: 8px;
  }
}
@container (max-width: 420px) {
  .strip-config-fields.has-options .field {
    flex-basis: 100%;
  }
  .strip-signals {
    padding-inline: 6px;
  }
  .strip-signal {
    padding-right: 4px;
  }
  .strip-signal + .strip-signal {
    padding-left: 4px;
  }
  .strip-main {
    grid-template-columns: minmax(0, 1fr) 30px 26px;
    column-gap: 4px;
    padding-inline: 8px;
  }
  .order-line-strips {
    padding-inline: 6px;
  }
  .strip-ops .strip-drawing-count {
    padding-inline: 6px;
  }
  .strip-math {
    gap: 2px;
    grid-template-columns: minmax(0, 0.86fr) 10px minmax(0, 1.35fr) 12px minmax(0, 1fr);
  }
  .strip-input ::v-deep .el-input__inner,
  .strip-currency,
  .strip-unit,
  .strip-subtotal.is-pending {
    font-size: 12px;
    padding-inline: 2px;
  }
  .strip-custom {
    white-space: normal;
  }
}
@container (max-width: 320px) {
  .strip-main,
  .strip-config {
    padding-inline: 6px;
  }
  .strip-draft {
    gap: 4px;
  }
  .strip-draft button {
    padding-inline: 5px;
    font-size: 12px;
  }
  .strip-subtotal.is-pending {
    padding-inline: 0;
  }
  .strip-config-fields,
  .strip-config-fields.has-custom {
    grid-template-columns: minmax(0, 1fr);
  }
  .strip-custom {
    margin-top: 0;
  }
}
@container (max-width: 275px) {
  .strip-product {
    display: grid;
    grid-template-columns: 20px 44px minmax(0, 1fr);
  }
  .strip-draft {
    grid-column: 2 / -1;
  }
  .strip-identity {
    display: contents;
  }
  .strip-spec {
    grid-column: 1 / -1;
  }
  .strip-math {
    grid-template-columns: minmax(0, 1fr) 12px minmax(0, 1.45fr);
  }
  .strip-subtotal {
    grid-column: 2 / -1;
    text-align: left;
  }
}

@container (max-width: 420px) {
  /* 窄屏给数量和单价各留一列，合计换到下一行，右侧保留图纸入口。 */
  .strip-math {
    grid-area: 3 / 1 / 5 / -1;
    grid-template-columns: minmax(0, 1fr) 14px minmax(0, 1.35fr);
    gap: 5px;
  }
  .strip-math .strip-symbol:last-of-type {
    justify-self: end;
  }
  .strip-math .strip-subtotal {
    grid-column: 2 / -1;
    padding-right: 64px;
    text-align: left;
    min-height: 28px;
    line-height: 28px;
  }
  .strip-ops .strip-drawing-count {
    grid-area: 4 / 2 / 5 / 4;
    align-self: end;
    z-index: 1;
  }
}

@media (max-width: 1440px) {
  .toolbar-kpi-capsule {
    order: 3;
    width: 100%;
    margin-left: 0;
    justify-content: space-between;
  }
  .platform-payment-field {
    flex-basis: 100%;
  }
  .order-basic-card .field-grid.grid-cols-4 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .erp-segmented-radio ::v-deep .el-radio-button__inner {
    padding-inline: 4px;
    white-space: normal;
  }
}
@media (max-width: 1180px) {
  .top-grid,
  .extra-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 780px) {
  .customer-card .field-grid.grid-cols-2 {
    grid-template-columns: minmax(0, 1fr);
  }
  .customer-card .field.span-2 {
    grid-column: 1 / -1;
  }
  .sales-form-page {
    padding: 8px 10px 20px;
  }
  .form-toolbar.hero-top-bar {
    padding: 10px 12px;
  }
  .toolbar-actions {
    margin-left: auto;
  }
  .field-grid,
  .field-grid.grid-cols-4,
  .field-grid.grid-cols-3,
  .field-grid.grid-cols-2,
  .field-grid.compact {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 480px) {
  .order-basic-card .field-grid.grid-cols-4,
  .field-grid,
  .field-grid.grid-cols-4,
  .field-grid.grid-cols-3,
  .field-grid.grid-cols-2,
  .field-grid.compact,
  .switch-card-pair,
  .contract-upload-list {
    grid-template-columns: 1fr;
  }
  .field.span-2 {
    grid-column: 1 / -1;
  }
  .toolbar-actions {
    width: 100%;
  }
  .toolbar-actions .el-button {
    flex: 1;
  }
  .total-amount {
    width: 100%;
    text-align: right;
  }
}
</style>

<style>
.sales-order-error.el-message,
.sales-order-saved.el-message {
  min-width: 0;
  width: max-content;
  max-width: calc(100vw - 24px);
  overflow-wrap: anywhere;
}
.sales-order-error .el-message__content,
.sales-order-saved .el-message__content {
  line-height: 1.5;
}
/* 下拉面板挂在 body，长选值换行展示。 */
.sales-bom-options.el-select-dropdown {
  max-width: calc(100vw - 32px);
}
.sales-bom-options .el-select-dropdown__item {
  height: auto;
  padding-block: 7px;
  line-height: 20px;
  white-space: normal;
  overflow-wrap: anywhere;
}
.sales-bom-options .el-select-dropdown__item.selected {
  color: #008b4b;
}
</style>
