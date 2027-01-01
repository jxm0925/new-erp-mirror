<template>
  <section class="invoice-form-page" v-loading="loading">
    <!-- 顶部操作栏 -->
    <header class="form-heading">
      <h1>登记进项发票</h1>
      <div class="heading-actions">
        <el-button class="btn-default" @click="back">{{ canList ? '返回列表' : '返回控制台' }}</el-button>
        <el-button v-if="editable" class="btn-default" :loading="saving" @click="saveDraft()">保存草稿</el-button>
        <el-button v-if="editable && canMatch" type="success" class="btn-green" :loading="saving" @click="saveDraft(true)">
          保存并进入匹配
        </el-button>
      </div>
    </header>

    <!-- 顶部提示条 -->
    <div class="business-alert">
      <svg class="alert-info-icon" viewBox="0 0 20 20" fill="currentColor" width="16" height="16">
        <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.253a.25.25 0 0 1 .247.25v3.25a.75.75 0 0 0 1.5 0v-3.5A1.75 1.75 0 0 0 9.25 9H9Z" clip-rule="evenodd" />
      </svg>
      <span>保存草稿后，按发票币种匹配同一供应商的采购结算单，确认前请上传发票扫描件。</span>
    </div>

    <!-- 主表单 -->
    <el-form ref="form" :model="form" :rules="rules" label-width="112px" class="invoice-form" size="small" @submit.native.prevent>
      <section class="form-grid">
        <!-- 左侧卡片：发票基本信息 -->
        <article class="form-card">
          <h2>发票基本信息</h2>

          <el-form-item label="系统发票记录号">
            <el-input :value="form.document_no" disabled class="disabled-input erp-system-number" placeholder="正在生成编号" />
          </el-form-item>

          <el-form-item label="发票号码" prop="invoice_no" required>
            <el-input v-model.trim="form.invoice_no" :disabled="!editable" placeholder="请输入发票号码" />
          </el-form-item>

          <el-form-item label="发票代码">
            <el-input v-model.trim="form.invoice_code" :disabled="!editable" placeholder="请输入发票代码" />
          </el-form-item>

          <el-form-item label="发票类型" prop="invoice_type" required>
            <el-select v-model="form.invoice_type" :disabled="!editable" placeholder="请选择发票类型" style="width: 100%;">
              <el-option label="增值税专用发票" value="vat_special" />
              <el-option label="增值税普通发票" value="vat_normal" />
              <el-option label="其他" value="other" />
            </el-select>
          </el-form-item>

          <el-form-item label="供应商" prop="party_id" required>
            <div class="supplier-control">
              <el-input
                :value="form.party_name_snapshot"
                readonly
                placeholder="请选择供应商"
                class="supplier-input"
                @click.native="editable && (pickerVisible = true)"
              />
              <el-button v-if="editable" class="btn-default select-supplier-btn" @click="pickerVisible = true">
                选择供应商
              </el-button>
            </div>
          </el-form-item>

          <el-form-item label="开票日期" prop="invoice_date" required>
            <el-date-picker
              v-model="form.invoice_date"
              @change="loadCurrencies"
              :disabled="!editable"
              type="date"
              value-format="yyyy-MM-dd"
              placeholder="选择开票日期"
              style="width: 100%;"
            />
          </el-form-item>

          <el-form-item label="收票日期" prop="received_date" required>
            <el-date-picker
              v-model="form.received_date"
              :disabled="!editable"
              type="date"
              value-format="yyyy-MM-dd"
              placeholder="选择收票日期"
              style="width: 100%;"
            />
          </el-form-item>

          <el-form-item label="币种" prop="currency" required>
            <el-select v-model="form.currency" :loading="loadingCurrencies" :disabled="!editable || Boolean(form.allocations && form.allocations.length)" style="width: 100%">
              <el-option v-for="c in currencies" :key="c.currency_code" :value="c.currency_code" :label="c.currency_code + ' ' + c.currency_name" />
            </el-select>
            <div v-if="rateHint" class="rate-hint" :class="{ missing: !hasRate }">{{ rateHint }}</div>
          </el-form-item>
        </article>

        <!-- 右侧卡片：金额与税额 -->
        <article class="form-card amount-card">
          <h2>金额与税额</h2>

          <el-form-item label="未税金额" prop="amount_excl_tax" required>
            <el-input :value="settlementAmount(form.amount_excl_tax)" disabled placeholder="由税率明细自动汇总">
              <template slot="append">{{ form.currency }}</template>
            </el-input>
          </el-form-item>

          <el-form-item label="税额" prop="tax_amount" required>
            <el-input :value="settlementAmount(form.tax_amount)" disabled placeholder="由税率明细自动计算">
              <template slot="append">{{ form.currency }}</template>
            </el-input>
          </el-form-item>

          <el-form-item label="价税合计" required>
            <el-input :value="form.amount_incl_tax ? money(form.amount_incl_tax) : '0.00'" disabled class="disabled-input">
              <template slot="append">{{ form.currency }}</template>
            </el-input>
          </el-form-item>

          <el-form-item label="税率/明细" class="tax-detail-item" required>
            <p v-if="editable" class="tax-input-hint">按票面逐行填含税金额或未税金额，另一项和税额自动计算。</p>
            <div class="tax-table-wrapper">
              <table class="tax-table">
                <thead>
                  <tr>
                    <th class="th-index">序号</th>
                    <th class="th-rate">税率(%)</th>
                    <th class="th-amount">含税金额（{{ form.currency }}）</th>
                    <th class="th-amount">未税金额（{{ form.currency }}）</th>
                    <th class="th-tax">税额（{{ form.currency }}）</th>
                    <th class="th-op">操作</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, index) in taxRows" :key="index">
                    <td class="col-center">{{ index + 1 }}</td>
                    <td class="col-center">
                      <el-select v-model="row.tax_rate" :disabled="!editable" size="small" placeholder="选择税率" class="cell-select-rate" @change="syncTaxRow(row)">
                        <el-option v-for="rate in taxRateOptions(row.tax_rate)" :key="rate" :label="rate + '%'" :value="rate" />
                      </el-select>
                    </td>
                    <td class="col-center">
                      <el-input :value="row.amount_incl_tax" :disabled="!editable" size="small" placeholder="按含税金额反算" @input="editTaxAmount(row, 'gross', $event)" @blur="normalizeTaxRow(row)" />
                    </td>
                    <td class="col-center">
                      <el-input :value="editable ? row.amount_excl_tax : settlementAmount(row.amount_excl_tax)" :disabled="!editable" size="small" placeholder="按未税金额计算" @input="editTaxAmount(row, 'net', $event)" @blur="normalizeTaxRow(row)" />
                    </td>
                    <td class="col-center">
                      <el-input :value="settlementAmount(row.tax_amount)" disabled size="small" placeholder="按税率自动计算" class="cell-input-tax" />
                    </td>
                    <td class="col-center">
                      <el-button v-if="editable" type="text" class="btn-action-green" @click="removeTaxRow(index)">
                        删除
                      </el-button>
                    </td>
                  </tr>
                </tbody>
              </table>
              <button v-if="editable" type="button" class="btn-add-tax" @click="addTaxRow">
                <i class="el-icon-plus" /> 添加税率明细
              </button>
            </div>
          </el-form-item>

          <el-form-item label="备注" class="remark-form-item">
            <el-input
              v-model.trim="form.remark"
              :disabled="!editable"
              type="textarea"
              :rows="3"
              maxlength="200"
              show-word-limit
              placeholder="请输入备注（选填）"
            />
          </el-form-item>
        </article>
      </section>
    </el-form>

    <!-- 下方区域：发票附件与保存前校验 -->
    <section class="bottom-grid">
      <!-- 左侧：发票附件 -->
      <article class="attachments-card">
        <h2>发票附件</h2>
        <div class="attachment-grid">
          <!-- 1. 发票扫描件 -->
          <div class="attachment-column">
            <div class="attachment-col-title">发票扫描件（必传）</div>
            <el-upload
              v-if="canManageAttachments"
              action="#"
              :show-file-list="false"
              :http-request="req => uploadAttachment('invoice_scan', req)"
              class="upload-box"
              drag
            >
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#008b4b" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
                <path d="m12 13 3-3 3 3"/>
                <path d="M15 10v7"/>
              </svg>
              <div class="upload-primary-text">点击或拖拽文件上传</div>
              <div class="upload-secondary-text">支持 PDF、JPG、PNG，单个文件不超过 10MB</div>
            </el-upload>
            <div v-else class="upload-box muted">
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#9ca3af" stroke-width="1.8">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
              </svg>
              <div class="upload-primary-text">{{ attachmentsBy('invoice_scan').length ? '已上传附件' : attachmentHint }}</div>
            </div>

            <!-- 文件列表 -->
            <div v-if="attachmentsBy('invoice_scan').length" class="attachment-file-list">
              <div v-for="item in attachmentsBy('invoice_scan')" :key="item.id || item.original_name" class="file-item-row">
                <div class="badge-tag" :data-type="attachmentBadge(item)">{{ attachmentBadge(item) }}</div>
                <div class="file-info-block">
                  <span class="file-title" :title="item.original_name">{{ item.original_name }}</span>
                  <span class="file-size-text">{{ formatSize(item.file_size || item.size) }}</span>
                </div>
                <div class="file-action-btns">
                  <button type="button" class="btn-tool" title="预览" @click="previewAttachment(item)">
                    <i class="el-icon-view" />
                  </button>
                  <button v-if="canManageAttachments" type="button" class="btn-tool danger" title="删除" @click="removeAttachment(item)">
                    <i class="el-icon-delete" />
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- 2. 合同/对账凭证 -->
          <div class="attachment-column">
            <div class="attachment-col-title">合同/对账凭证（选传）</div>
            <el-upload
              v-if="canManageAttachments"
              action="#"
              :show-file-list="false"
              :http-request="req => uploadAttachment('reconciliation_voucher', req)"
              class="upload-box"
              drag
            >
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#008b4b" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
                <path d="m12 13 3-3 3 3"/>
                <path d="M15 10v7"/>
              </svg>
              <div class="upload-primary-text">点击或拖拽文件上传</div>
              <div class="upload-secondary-text">支持 PDF、JPG、PNG，单个文件不超过 10MB</div>
            </el-upload>
            <div v-else class="upload-box muted">
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#9ca3af" stroke-width="1.8">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
              </svg>
              <div class="upload-primary-text">{{ attachmentsBy('reconciliation_voucher').length ? '已上传附件' : attachmentHint }}</div>
            </div>

            <!-- 文件列表 -->
            <div v-if="attachmentsBy('reconciliation_voucher').length" class="attachment-file-list">
              <div v-for="item in attachmentsBy('reconciliation_voucher')" :key="item.id || item.original_name" class="file-item-row">
                <div class="badge-tag" :data-type="attachmentBadge(item)">{{ attachmentBadge(item) }}</div>
                <div class="file-info-block">
                  <span class="file-title" :title="item.original_name">{{ item.original_name }}</span>
                  <span class="file-size-text">{{ formatSize(item.file_size || item.size) }}</span>
                </div>
                <div class="file-action-btns">
                  <button type="button" class="btn-tool" title="预览" @click="previewAttachment(item)">
                    <i class="el-icon-view" />
                  </button>
                  <button v-if="canManageAttachments" type="button" class="btn-tool danger" title="删除" @click="removeAttachment(item)">
                    <i class="el-icon-delete" />
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- 3. 其他附件 -->
          <div class="attachment-column">
            <div class="attachment-col-title">其他附件（选传）</div>
            <el-upload
              v-if="canManageAttachments"
              action="#"
              :show-file-list="false"
              :http-request="req => uploadAttachment('other', req)"
              class="upload-box"
              drag
            >
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#008b4b" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
                <path d="m12 13 3-3 3 3"/>
                <path d="M15 10v7"/>
              </svg>
              <div class="upload-primary-text">点击或拖拽文件上传</div>
              <div class="upload-secondary-text">支持 PDF、JPG、PNG，单个文件不超过 10MB</div>
            </el-upload>
            <div v-else class="upload-box muted">
              <svg class="upload-cloud-icon" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#9ca3af" stroke-width="1.8">
                <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
              </svg>
              <div class="upload-primary-text">{{ attachmentsBy('other').length ? '已上传附件' : attachmentHint }}</div>
            </div>

            <!-- 文件列表 -->
            <div v-if="attachmentsBy('other').length" class="attachment-file-list">
              <div v-for="item in attachmentsBy('other')" :key="item.id || item.original_name" class="file-item-row">
                <div class="badge-tag" :data-type="attachmentBadge(item)">{{ attachmentBadge(item) }}</div>
                <div class="file-info-block">
                  <span class="file-title" :title="item.original_name">{{ item.original_name }}</span>
                  <span class="file-size-text">{{ formatSize(item.file_size || item.size) }}</span>
                </div>
                <div class="file-action-btns">
                  <button type="button" class="btn-tool" title="预览" @click="previewAttachment(item)">
                    <i class="el-icon-view" />
                  </button>
                  <button v-if="canManageAttachments" type="button" class="btn-tool danger" title="删除" @click="removeAttachment(item)">
                    <i class="el-icon-delete" />
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </article>

      <!-- 右侧：保存前校验 -->
      <article class="validation-card">
        <h2>保存前校验</h2>
        <div class="validation-checklist">
          <div class="check-item">
            <svg v-if="form.party_id && form.party_name_snapshot" class="check-svg pass" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
            </svg>
            <svg v-else class="check-svg fail" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span class="chk-label">供应商</span>
            <span class="chk-val">{{ form.party_id && form.party_name_snapshot ? `已选择：${form.party_name_snapshot}` : '未选择' }}</span>
          </div>

          <div class="check-item">
            <svg :class="['check-svg', hasRate ? 'pass' : 'fail']" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
            </svg>
            <span class="chk-label">币种</span>
            <span class="chk-val">{{ form.currency }}</span>
          </div>

          <div class="check-item">
            <svg v-if="amountValid" class="check-svg pass" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
            </svg>
            <svg v-else class="check-svg fail" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span class="chk-label">金额校验</span>
            <span class="chk-val">价税合计 = 未税金额 + 税额</span>
          </div>

          <div class="check-item">
            <svg v-if="amountUnderLimit" class="check-svg pass" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
            </svg>
            <svg v-else class="check-svg fail" viewBox="0 0 20 20" width="16" height="16" fill="currentColor">
              <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span class="chk-label">金额限制</span>
            <span class="chk-val">{{ limitText }}</span>
          </div>
        </div>

        <div class="validation-note-box">
          <svg class="alert-info-icon" viewBox="0 0 20 20" width="15" height="15" fill="currentColor">
            <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.253a.25.25 0 0 1 .247.25v3.25a.75.75 0 0 0 1.5 0v-3.5A1.75 1.75 0 0 0 9.25 9H9Z" clip-rule="evenodd" />
          </svg>
          <span>业务提示：请确保发票信息准确完整，以便后续匹配和入账。</span>
        </div>
      </article>
    </section>

    <!-- 选择供应商弹窗 -->
    <el-dialog title="选择供应商" :visible.sync="pickerVisible" width="min(884px, calc(100vw - 48px))" top="5vh" :close-on-click-modal="false" class="supplier-picker-dialog">
      <div class="picker-filters">
        <label>
          <span>供应商编码 / 名称</span>
          <el-input v-model.trim="supplierKeyword" size="small" placeholder="请输入供应商编码 / 名称" clearable @keyup.enter.native="searchSuppliers" />
        </label>
        <label>
          <span>供应商状态</span>
          <el-select v-model="supplierStatus" size="small" placeholder="请选择状态">
            <el-option label="全部" value="" />
            <el-option label="启用" value="enabled" />
            <el-option label="停用" value="disabled" />
          </el-select>
        </label>
        <el-button size="small" class="btn-default" @click="resetSuppliers">重置</el-button>
        <el-button size="small" class="btn-green" @click="searchSuppliers">查询</el-button>
      </div>

      <el-table v-loading="supplierLoading" :data="supplierRows" border height="246" class="picker-table" @selection-change="rows => supplierSelection = rows">
        <el-table-column type="selection" label="选择" width="55" align="center" />
        <el-table-column prop="supplier_code" label="供应商编码" min-width="140" />
        <el-table-column prop="supplier_name" label="供应商名称" min-width="200" />
        <el-table-column prop="contact_name" label="联系人" min-width="120" />
        <el-table-column prop="contact_phone" label="联系电话" min-width="130" />
        <el-table-column label="状态" width="90" align="center">
          <template slot-scope="{row}">
            <span :class="row.status === 'enabled' ? 'status-enabled' : 'status-disabled'">
              {{ row.status === 'enabled' ? '启用' : '停用' }}
            </span>
          </template>
        </el-table-column>
      </el-table>

      <div class="picker-footer">
        <span class="total-text">共 {{ supplierTotal }} 条</span>
        <el-pagination
          background
          layout="prev, pager, next, sizes, jumper"
          :current-page="supplierPage"
          :page-size="supplierPerPage"
          :page-sizes="[5, 10, 20]"
          :total="supplierTotal"
          @current-change="p => { supplierPage = p; loadSuppliers() }"
          @size-change="s => { supplierPerPage = s; supplierPage = 1; loadSuppliers() }"
        />
        <div class="dialog-actions">
          <el-button size="small" class="btn-default" @click="pickerVisible = false">取消</el-button>
          <el-button size="small" class="btn-green" @click="confirmSupplier">确认选择</el-button>
        </div>
      </div>
    </el-dialog>
    <file-preview-dialog ref="filePreview" />
  </section>
</template>

<script>
import cachedPageRoute from '@/utils/cachedPageRoute'
import financeRules from '@/mixins/financeRules'
import FilePreviewDialog from '@/components/common/FilePreviewDialog.vue'
import { formatMoney as displayMoney, settlementAmount } from '../../../utils/money.js'
import { listPurchase } from '@/api/erp/purchase'
import { listEntity } from '../../../api/erp/master'
import { reserveForCreatePage, clearCreatePageReservation } from '../../../utils/documentNumberReservation'
import { roundInvoiceAmount, invoiceTaxAmount, splitGrossInvoiceAmount, sumInvoiceAmounts } from '../../../utils/financeInvoiceAmount'
import { getFinanceInvoice, createFinanceInvoice, updateFinanceInvoice, uploadFinanceInvoiceAttachment, deleteFinanceInvoiceAttachment, previewFinanceAttachment } from '../../../api/erp/finance'

const emptyTaxRow = () => ({ tax_rate: '', amount_basis: 'net', amount_excl_tax: '', tax_amount: '', amount_incl_tax: '' })

const empty = () => ({
  id: null,
  document_no: '',
  invoice_no: '',
  invoice_code: '',
  invoice_type: '',
  party_type: 'supplier',
  party_id: null,
  party_name_snapshot: '',
  invoice_date: '',
  received_date: '',
  currency: '',
  amount_excl_tax: '',
  tax_amount: '',
  amount_incl_tax: '',
  remark: '',
  attachments: []
})

export default {
  mixins: [cachedPageRoute, financeRules],
  name: 'FinanceInvoiceForm',
  components: { FilePreviewDialog },
  data: () => ({
    loading: false,
    saving: false,
    reservation: null,
    currencies: [],
    baseCurrency: '',
    loadingCurrencies: false,
    form: empty(),
    taxRows: [emptyTaxRow()],
    pickerVisible: false,
    supplierLoading: false,
    supplierRows: [],
    supplierSelection: [],
    supplierKeyword: '',
    supplierStatus: 'enabled',
    supplierPage: 1,
    supplierPerPage: 10,
    supplierTotal: 0,
    rules: {
      currency: [{ required: true, message: '请选择币种', trigger: 'change' }],
      invoice_no: [{ required: true, message: '请输入发票号码', trigger: 'blur' }],
      invoice_type: [{ required: true, message: '请选择发票类型', trigger: 'change' }],
      party_id: [{ required: true, message: '请选择供应商', trigger: 'change' }],
      invoice_date: [{ required: true, message: '请选择开票日期', trigger: 'change' }],
      received_date: [{ required: true, message: '请选择收票日期', trigger: 'change' }],
      amount_excl_tax: [{ required: true, message: '请通过税率明细填写未税金额', trigger: 'change' }],
      tax_amount: [{ required: true, message: '请通过税率明细计算税额', trigger: 'change' }]
    }
  }),
  computed: {
    id() {
      return Number(this.pageRoute.params.id || 0)
    },
    editable() {
      if (this.pageRoute.query.mode === 'view') return false
      if (!this.id) return !this.form.id && !!this.reservation && this.$can('finance.invoice.create')
      return this.form.invoice_direction === 'purchase' && this.form.status === 'draft' &&
        this.form.red_invoice_of_id == null && this.$can('finance.invoice.edit_draft')
    },
    canMatch() {
      return this.$can('finance.invoice.view') && this.$can('finance.invoice.match')
    },
    canList() {
      return this.$can(['finance.invoice.view', 'finance.invoice_request.view'])
    },
    canManageAttachments() {
      return this.editable && !!this.form.id && this.$can('finance.invoice.edit_draft')
    },
    attachmentHint() {
      if (this.form.id) return '暂无附件'
      return this.$can('finance.invoice.edit_draft') && this.$can('finance.invoice.view')
        ? '保存草稿后可上传附件' : '保存后请由有编辑权限的人员上传附件'
    },
    amountValid() {
      const form = this.form
      return Number(form.amount_incl_tax) > 0 && sumInvoiceAmounts([form.amount_excl_tax, form.tax_amount]) === roundInvoiceAmount(form.amount_incl_tax)
    },
    currencyOption() {
      return this.currencies.find(c => c.currency_code === this.form.currency)
    },
    hasRate() {
      return !this.loadingCurrencies && Number(this.currencyOption?.business_exchange_rate) > 0
    },
    rateHint() {
      if (!this.form.currency || this.loadingCurrencies) return ''
      if (!this.currencyOption) return '当前币种不可用，请核对币种配置'
      if (!this.hasRate) return '请先在汇率管理维护开票日有效的业务汇率'
      if (this.form.currency === this.baseCurrency) return ''
      return `参考汇率 1 ${this.form.currency} = ${Number(this.currencyOption.business_exchange_rate)} ${this.baseCurrency}（${this.currencyOption.exchange_rate_date}）`
    },
    limitText() {
      const limit = this.financeRules.invoice_amount_limit
      return limit.enabled ? `单张发票价税合计不得超过 ${this.baseCurrency} ${this.money(limit.max_amount_base_currency)}（本位币）` : '未启用单张发票金额限制'
    },
    amountUnderLimit() {
      const limit = this.financeRules.invoice_amount_limit
      if (!limit.enabled) return true
      if (!this.hasRate) return false
      // 与后端对齐，原币分乘以十位小数汇率后再四舍五入到本位币分。
      const cents = BigInt(roundInvoiceAmount(this.form.amount_incl_tax || 0).replace('.', ''))
      const rate = BigInt(roundInvoiceAmount(this.currencyOption.business_exchange_rate, 10).replace('.', ''))
      const max = BigInt(roundInvoiceAmount(limit.max_amount_base_currency).replace('.', ''))
      return (cents * rate + 5000000000n) / 10000000000n <= max
    },
    taxDetailValid() {
      const rows = this.taxRows || []
      return rows.length > 0 && rows.every(row => row.tax_rate !== '' && roundInvoiceAmount(row.amount_excl_tax) &&
        roundInvoiceAmount(row.tax_amount) && roundInvoiceAmount(row.amount_incl_tax) === sumInvoiceAmounts([row.amount_excl_tax, row.tax_amount]))
    }
  },
  created() {
    this.init()
  },
  methods: {
    settlementAmount,
    async loadCurrencies() {
      const sequence = this._currencySequence = (this._currencySequence || 0) + 1
      this.loadingCurrencies = true
      try {
        const { data } = await listPurchase('currencies', { date: this.form.invoice_date || undefined })
        if (sequence !== this._currencySequence) return
        this.currencies = data.data.currencies
        this.baseCurrency = data.data.base_currency
        if (!this.form.currency) this.form.currency = this.baseCurrency
      } catch (e) {
        if (sequence !== this._currencySequence) return
        this.currencies = []
        this.$message.error(e.userMessage || '币种与汇率加载失败，请重新选择开票日期')
      } finally {
        if (sequence === this._currencySequence) this.loadingCurrencies = false
      }
    },
    async init() {
      this.loading = true
      try {
        await this.loadFinanceRules()
        if (this.pageRoute.params.id != null) {
          if (!Number.isSafeInteger(this.id) || this.id <= 0) {
            this.$message.error('发票编号无效')
            return this.back()
          }
          const r = await getFinanceInvoice(this.id)
          this.form = { ...empty(), ...r.data.data }
          if (this.form.red_invoice_of_id != null) {
            if (!this.isPageRouteActive) return this.$emit('form-finished', this.$vnode.key)
            const resume = this.form.status === 'draft' && this.$can(['finance.invoice.create', 'finance.invoice.confirm'])
            return this.$router.replace(resume
              ? { path: `/finance/invoices/${this.form.red_invoice_of_id}/red`, query: { draft_id: this.form.id } }
              : `/finance/invoices/${this.id}`)
          }
          this.taxRows = this.hydrateTaxRows(this.form.tax_detail)
          if (this.editable) this.taxRows.forEach(row => this.normalizeTaxRow(row))
        } else {
          this.form = empty()
          this.taxRows = [emptyTaxRow()]
          this.reservation = await reserveForCreatePage('finance_invoice', '/finance/invoices/create')
          this.form.document_no = this.reservation.document_no
        }
        await this.loadCurrencies()
        if (this.editable) await this.loadSuppliers()
      } catch (e) {
        this.$message.error(e.userMessage || '发票页面加载失败')
      } finally {
        this.loading = false
      }
    },
    money(v) {
      return displayMoney(v || 0)
    },
    hydrateTaxRows(rows) {
      const normalized = Array.isArray(rows) ? rows.map(x => ({
        ...emptyTaxRow(), ...x, tax_rate: x.tax_rate == null || x.tax_rate === '' ? '' : Number(x.tax_rate),
        amount_incl_tax: x.amount_incl_tax || sumInvoiceAmounts([x.amount_excl_tax, x.tax_amount])
      })) : []
      const detailExcl = normalized.reduce((sum, row) => sum + Number(row.amount_excl_tax || 0), 0)
      const detailTax = normalized.reduce((sum, row) => sum + Number(row.tax_amount || 0), 0)
      const formExcl = Number(this.form.amount_excl_tax || 0)
      const formTax = Number(this.form.tax_amount || 0)
      const complete = normalized.length > 0 && normalized.every(row => row.tax_rate !== '' && row.amount_excl_tax !== '' && row.tax_amount !== '')
      if (complete && Math.abs(detailExcl - formExcl) < 0.0001 && Math.abs(detailTax - formTax) < 0.0001) return normalized

      // Historical drafts without usable tax-detail data remain editable:
      // recover a single derived line from their stored header amounts, then
      // require the user to verify it before saving.
      const rate = formExcl > 0 ? Number((formTax * 100 / formExcl).toFixed(4)) : 0
      return [{ ...emptyTaxRow(), tax_rate: rate, amount_excl_tax: formExcl ? roundInvoiceAmount(this.form.amount_excl_tax) : '', tax_amount: roundInvoiceAmount(this.form.tax_amount), amount_incl_tax: roundInvoiceAmount(this.form.amount_incl_tax) }]
    },
    formatSize(bytes) {
      if (!bytes) return ''
      if (typeof bytes === 'string' && bytes.includes('B')) return bytes
      const num = Number(bytes)
      if (isNaN(num) || num <= 0) return ''
      if (num < 1024) return num + ' B'
      if (num < 1024 * 1024) return (num / 1024).toFixed(2) + ' KB'
      return (num / (1024 * 1024)).toFixed(2) + ' MB'
    },
    syncTaxRows() {
      this.form.amount_excl_tax = sumInvoiceAmounts(this.taxRows.map(row => row.amount_excl_tax))
      this.form.tax_amount = sumInvoiceAmounts(this.taxRows.map(row => row.tax_amount))
      this.form.amount_incl_tax = sumInvoiceAmounts([this.form.amount_excl_tax, this.form.tax_amount])
    },
    addTaxRow() {
      this.taxRows.push(emptyTaxRow())
    },
    editTaxAmount(row, basis, value) {
      row.amount_basis = basis
      row[basis === 'gross' ? 'amount_incl_tax' : 'amount_excl_tax'] = value.trim()
      this.syncTaxRow(row)
    },
    syncTaxRow(row) {
      if (row.amount_basis === 'gross') {
        const gross = roundInvoiceAmount(row.amount_incl_tax)
        const split = gross ? splitGrossInvoiceAmount(gross, row.tax_rate || 0) : { net: '', tax: '' }
        row.amount_excl_tax = split.net
        row.tax_amount = split.tax
      } else {
        row.tax_amount = invoiceTaxAmount(row.amount_excl_tax, row.tax_rate || 0)
        row.amount_incl_tax = row.tax_amount ? sumInvoiceAmounts([row.amount_excl_tax, row.tax_amount]) : ''
      }
      this.syncTaxRows()
    },
    normalizeTaxRow(row) {
      const field = row.amount_basis === 'gross' ? 'amount_incl_tax' : 'amount_excl_tax'
      row[field] = roundInvoiceAmount(row[field])
      this.syncTaxRow(row)
    },
    removeTaxRow(i) {
      if (this.taxRows.length === 1) return this.$message.warning('至少保留一条税率明细')
      this.taxRows.splice(i, 1)
      this.syncTaxRows()
    },
    async loadSuppliers() {
      this.supplierLoading = true
      try {
        const r = await listEntity('suppliers', {
          keyword: this.supplierKeyword,
          status: this.supplierStatus,
          page: this.supplierPage,
          per_page: this.supplierPerPage
        })
        this.supplierRows = r.data.data || []
        this.supplierTotal = Number(r.data.total || 0)
      } catch (e) {
        this.$message.error(e.userMessage || '供应商加载失败')
      } finally {
        this.supplierLoading = false
      }
    },
    searchSuppliers() {
      this.supplierPage = 1
      this.loadSuppliers()
    },
    resetSuppliers() {
      this.supplierKeyword = ''
      this.supplierStatus = 'enabled'
      this.searchSuppliers()
    },
    confirmSupplier() {
      if (this.supplierSelection.length !== 1) return this.$message.warning('请选择一名供应商')
      const row = this.supplierSelection[0]
      this.form.party_id = row.id
      this.form.party_name_snapshot = row.supplier_name
      this.pickerVisible = false
      this.$refs.form && this.$refs.form.validateField('party_id', () => {})
    },
    payload() {
      return {
        ...this.form,
        invoice_direction: 'purchase',
        party_type: 'supplier',
        tax_detail: this.taxRows.map(x => ({
          tax_rate: Number(x.tax_rate || 0),
          amount_basis: x.amount_basis,
          amount_incl_tax: roundInvoiceAmount(x.amount_incl_tax),
          amount_excl_tax: roundInvoiceAmount(x.amount_excl_tax || 0),
          tax_amount: roundInvoiceAmount(x.tax_amount || 0)
        }))
      }
    },
    saveDraft(enterMatch = false) {
      if (!this.editable || this.saving || this.loading || (enterMatch && !this.canMatch)) return
      return new Promise(resolve =>
        this.$refs.form.validate(async valid => {
          if (!this.hasRate) {
            this.$message.warning(this.rateHint || '请等待币种与汇率加载完成')
            return resolve(false)
          }
          if (!valid || !this.amountValid || !this.amountUnderLimit || !this.taxDetailValid) {
            if (!this.amountValid) this.$message.error('请核对未税金额、税额与价税合计')
            if (!this.taxDetailValid) this.$message.error('请完整填写税率明细，并使明细金额与发票金额一致')
            if (!this.amountUnderLimit) this.$message.error(this.limitText)
            return resolve(false)
          }
          this.saving = true
          try {
            const creating = !this.form.id
            const p = this.payload()
            const r = creating
              ? await createFinanceInvoice({
                  ...p,
                  reservation_token: this.reservation.reservation_token,
                  creation_session_id: this.reservation.creation_session_id
                })
              : await updateFinanceInvoice(this.form.id, p)
            this.form = { ...this.form, ...r.data.data }
            if (creating) clearCreatePageReservation(this.reservation)
            this.$message.success('草稿已保存')
            // 新建权限不包含编辑权，直接进入有权访问的目标页，避免先跳编辑再跳匹配。
            if (!this.isPageRouteActive && (creating || enterMatch)) {
              this.$emit('form-finished', this.$vnode.key)
              return resolve(true)
            }
            const detail = `/finance/invoices/${this.form.id}`
            if (enterMatch) {
              await this.$router.replace(`${detail}/match`)
            } else if (creating) {
              if (this.$can('finance.invoice.view')) {
                await this.$router.replace(this.$can('finance.invoice.edit_draft') ? `${detail}/edit` : detail)
              } else {
                await this.$router.replace(this.canList ? '/finance/invoices' : '/console')
              }
            }
            resolve(true)
          } catch (e) {
            this.$message.error(e.userMessage || '保存失败')
            resolve(false)
          } finally {
            this.saving = false
          }
        })
      )
    },
    back() {
      this.$router.push(this.canList ? '/finance/invoices' : '/console')
    },
    attachmentsBy(type) {
      return (this.form.attachments || []).filter(x => x.status === 'active' && x.attachment_type === type)
    },
    attachmentBadge(item) {
      const mime = String(item.mime_type || '').split(';')[0].trim().toLowerCase()
      const filename = String(item.original_name || item.name || '').trim().toLowerCase()
      if (mime === 'application/pdf') return 'PDF'
      if (mime === 'image/png') return 'PNG'
      if (mime === 'image/jpeg' || mime === 'image/jpg') return 'JPG'
      if (mime === 'image/webp') return 'WEBP'
      if (mime.startsWith('image/')) return 'IMG'
      if (/excel|spreadsheetml/.test(mime)) return 'XLS'
      if (/msword|wordprocessingml/.test(mime)) return 'DOC'
      if (/\.pdf$/.test(filename)) return 'PDF'
      if (/\.png$/.test(filename)) return 'PNG'
      if (/\.jpe?g$/.test(filename)) return 'JPG'
      if (/\.webp$/.test(filename)) return 'WEBP'
      if (/\.(gif|bmp|tiff?|svg|heic|avif)$/.test(filename)) return 'IMG'
      if (/\.xlsx?$/.test(filename)) return 'XLS'
      if (/\.docx?$/.test(filename)) return 'DOC'
      return 'FILE'
    },
    async uploadAttachment(type, req) {
      if (!this.canManageAttachments) return
      const fd = new FormData()
      fd.append('file', req.file)
      fd.append('attachment_type', type)
      try {
        await uploadFinanceInvoiceAttachment(this.form.id, fd)
        await this.reload()
        this.$message.success('附件已上传')
      } catch (e) {
        this.$message.error(e.userMessage || '附件上传失败')
      }
    },
    previewAttachment(item) {
      this.$refs.filePreview.open({
        file: item,
        loadBlob: () => previewFinanceAttachment(item.id),
        canDownload: () => this.$can('finance.invoice.view')
      })
    },
    async removeAttachment(item) {
      if (!this.canManageAttachments) return
      try {
        await this.$confirm(`删除附件“${item.original_name}”？`, '删除确认', { type: 'warning' })
        await deleteFinanceInvoiceAttachment(item.id)
        await this.reload()
        this.$message.success('附件已删除')
      } catch (e) {
        if (e !== 'cancel') this.$message.error(e.userMessage || '删除失败')
      }
    },
    async reload() {
      const r = await getFinanceInvoice(this.form.id)
      this.form = { ...empty(), ...r.data.data }
    }
  }
}
</script>

<style scoped>
/* 容器 */
.invoice-form-page {
  min-height: calc(100vh - 58px);
  padding: 16px 20px 24px;
  background: #f5f7fa;
  color: #1f2937;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
  box-sizing: border-box;
}

/* 顶部操作 */
.form-heading {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 14px;
}
.form-heading h1 {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #111827;
  line-height: 28px;
}
.heading-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  gap: 10px;
}

/* 按钮通用 */
.btn-default {
  height: 32px !important;
  line-height: 30px !important;
  padding: 0 16px !important;
  background: #ffffff !important;
  border: 1px solid #d9d9d9 !important;
  border-radius: 4px !important;
  color: #1f2937 !important;
  font-size: 13px !important;
  font-weight: 400 !important;
  transition: all 0.2s ease;
}
.btn-default:hover {
  color: #008b4b !important;
  border-color: #008b4b !important;
}
.btn-green {
  height: 32px !important;
  line-height: 30px !important;
  padding: 0 16px !important;
  background: #008b4b !important;
  border-color: #008b4b !important;
  border-radius: 4px !important;
  color: #ffffff !important;
  font-size: 13px !important;
  font-weight: 500 !important;
  transition: all 0.2s ease;
}
.btn-green:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 顶部业务提示条 */
.business-alert {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  padding: 8px 14px;
  margin-bottom: 14px;
  display: flex;
  align-items: center;
  gap: 8px;
  color: #374151;
  font-size: 13px;
  line-height: 20px;
}
.alert-info-icon {
  width: 16px;
  height: 16px;
  color: #008b4b;
  flex-shrink: 0;
}

/* 左右分栏布局 */
/* 左右分栏布局 */
.form-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr);
  gap: 14px;
}
.form-card,
.attachments-card,
.validation-card {
  min-width: 0;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 4px;
  padding: 16px 20px;
  box-sizing: border-box;
}
.form-card h2,
.attachments-card h2,
.validation-card h2 {
  margin: 0 0 14px 0;
  font-size: 15px;
  font-weight: 700;
  color: #111827;
  line-height: 20px;
}

/* 表单项与错误提示 */
.invoice-form ::v-deep .el-form-item {
  margin-bottom: 14px;
  position: relative;
  transition: margin-bottom 0.18s ease-out;
}
.invoice-form ::v-deep .el-form-item.is-error {
  margin-bottom: 22px !important; /* 校验报错时动态扩展下边距，保证错误提示独立成行，绝不遮挡下一行控件 */
}
.invoice-form ::v-deep .el-form-item__error {
  position: absolute;
  top: 100%;
  left: 0;
  padding-top: 3px;
  font-size: 12px;
  line-height: 14px;
  color: #ff4d4f;
  white-space: nowrap;
  z-index: 5;
}
.invoice-form ::v-deep .el-form-item.is-error .el-input__inner,
.invoice-form ::v-deep .el-form-item.is-error .el-textarea__inner {
  border-color: #ff4d4f;
}
.invoice-form ::v-deep .el-form-item__label {
  color: #374151;
  font-size: 13px;
  font-weight: 400;
  line-height: 32px;
  padding-right: 10px;
}
.invoice-form ::v-deep .el-form-item__label:before {
  color: #ff4d4f;
  margin-right: 3px;
}
.invoice-form ::v-deep .el-input__inner {
  height: 32px;
  line-height: 32px;
  border: 1px solid #d9d9d9;
  border-radius: 4px;
  font-size: 13px;
  color: #1f2937;
  padding: 0 10px;
}
.invoice-form ::v-deep .el-input__inner:focus {
  border-color: #008b4b;
}
.invoice-form ::v-deep .el-input__inner::placeholder {
  color: #9ca3af;
}

/* 禁用输入框 */
.invoice-form ::v-deep .disabled-input .el-input__inner,
.invoice-form ::v-deep .el-input.is-disabled .el-input__inner {
  background-color: #f9fafb !important;
  color: #6b7280 !important;
  border-color: #e5e7eb !important;
}

/* 日历图标靠右 */
.invoice-form ::v-deep .el-date-editor--date {
  width: 100%;
}
.invoice-form ::v-deep .el-date-editor--date .el-input__prefix {
  left: auto;
  right: 10px;
  color: #9ca3af;
}
.invoice-form ::v-deep .el-date-editor--date .el-input__inner {
  padding-left: 10px;
  padding-right: 30px;
}

.rate-hint {
  margin-top: 4px;
  line-height: 1.5;
  font-size: 12px;
  color: #64748b;
  overflow-wrap: anywhere;
}
.rate-hint.missing {
  color: #b45309;
}
.invoice-form ::v-deep .el-input-group__append {
  background-color: #f9fafb;
  color: #6b7280;
  border-color: #d9d9d9;
  border-left: 1px solid #d9d9d9;
  font-size: 13px;
  padding: 0 12px;
}

/* 供应商选择 */
.supplier-control {
  display: flex;
  gap: 8px;
}
.supplier-control .supplier-input {
  flex: 1;
}
.supplier-control .supplier-input ::v-deep .el-input__inner {
  cursor: pointer;
}
.select-supplier-btn {
  flex-shrink: 0;
  height: 32px !important;
  padding: 0 12px !important;
  line-height: 30px !important;
}

/* 税率明细表格 */
.tax-detail-item ::v-deep .el-form-item__content {
  /* 标签与提示共用首行，明细表使用整张卡片的可用宽度。 */
  margin-left: 0 !important;
  line-height: normal;
  min-width: 0;
}
.tax-table-wrapper {
  clear: both;
  border: 1px solid #e5e7eb;
  border-radius: 4px;
  overflow-x: auto;
  max-width: 100%;
  background: #ffffff;
}
.tax-input-hint {
  margin: 0;
  padding: 7px 0;
  color: #4b5563;
  font-size: 12px;
  line-height: 18px;
}
.tax-table {
  width: 100%;
  table-layout: fixed;
  overflow-wrap: anywhere;
  border-collapse: collapse;
  font-size: 13px;
}
.tax-table th {
  background: #f8fafc;
  font-size: 12px;
  font-weight: 600;
  color: #1f2937;
  height: 34px;
  padding: 0 4px;
  border-bottom: 1px solid #e5e7eb;
  border-right: 1px solid #e5e7eb;
  text-align: center;
  white-space: nowrap;
}
.tax-table .th-index {
  width: 40px;
}
.tax-table .th-rate {
  width: 106px;
}
.tax-table .th-op {
  width: 44px;
}
.tax-table th:last-child {
  border-right: none;
}
.tax-table td {
  height: 38px;
  padding: 3px 4px;
  border-bottom: 1px solid #e5e7eb;
  border-right: 1px solid #e5e7eb;
}
.tax-table td:last-child {
  border-right: none;
}
.tax-table .col-center {
  text-align: center;
  color: #6b7280;
}

/* 紧凑比例的单元格输入框与下拉选择框 */
.cell-select-rate {
  width: 100%;
  display: inline-block;
}
.cell-input-excl {
  width: 100% !important;
  display: inline-block;
}
.cell-input-tax {
  width: 100% !important;
  display: inline-block;
}
.tax-table ::v-deep .el-input__inner {
  height: 28px;
  line-height: 28px;
  padding: 0 4px;
}
.tax-table .cell-select-rate ::v-deep .el-input__inner {
  padding: 0 30px 0 8px;
}
.btn-action-green {
  color: #008b4b !important;
  font-size: 13px !important;
  padding: 0 !important;
  font-weight: 400 !important;
}
.btn-action-green:hover {
  color: #00763f !important;
}
.btn-add-tax {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin: 6px 10px;
  background: transparent;
  border: none;
  color: #008b4b;
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  padding: 2px 0;
}
.btn-add-tax:hover {
  color: #00763f;
}

/* 备注 */
.remark-form-item {
  margin-top: 10px !important;
}
.remark-form-item ::v-deep .el-textarea__inner {
  font-family: inherit;
  border-radius: 4px;
  border: 1px solid #d9d9d9;
  padding: 8px 10px;
  font-size: 13px;
  color: #1f2937;
  resize: vertical;
}
.remark-form-item ::v-deep .el-textarea__inner:focus {
  border-color: #008b4b;
}
.remark-form-item ::v-deep .el-input__count {
  bottom: 4px;
  right: 10px;
  font-size: 12px;
  color: #9ca3af;
  background: transparent;
}

/* 下方栅格 */
.bottom-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr);
  gap: 14px;
  margin-top: 14px;
}

/* 附件区域 */
.attachment-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 12px;
}
.attachment-column {
  display: flex;
  flex-direction: column;
}
.attachment-col-title {
  font-size: 13px;
  font-weight: 600;
  color: #1f2937;
  margin-bottom: 8px;
}
.upload-box {
  width: 100%;
}
.upload-box ::v-deep .el-upload {
  width: 100%;
}

.upload-box ::v-deep .el-upload:focus {
  color: #008b4b;
  border-color: #008b4b;
}

.upload-box ::v-deep .el-upload-dragger {
  width: 100%;
  height: auto !important;
  min-height: 84px !important;
  border: 1px dashed #d1d5db !important;
  border-radius: 4px !important;
  background: #fafbfc !important;
  padding: 8px 6px !important;
  display: flex !important;
  flex-direction: column !important;
  align-items: center !important;
  justify-content: center !important;
  box-sizing: border-box !important;
  cursor: pointer;
  transition: all 0.2s ease;
}
.upload-box ::v-deep .el-upload:focus .el-upload-dragger,
.upload-box ::v-deep .el-upload-dragger.is-dragover,
.upload-box ::v-deep .el-upload-dragger:hover {
  border-color: #008b4b !important;
  background: #f0fdf4 !important;
}
.upload-box.muted {
  min-height: 84px;
  text-align: center;
  border: 1px dashed #e5e7eb;
  border-radius: 4px;
  background: #f9fafb;
  padding: 8px 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
}
.upload-cloud-icon {
  width: 24px !important;
  height: 24px !important;
  max-width: 24px !important;
  max-height: 24px !important;
  margin-bottom: 3px;
  flex-shrink: 0;
}
.upload-primary-text {
  font-size: 12px;
  color: #374151;
  line-height: 16px;
}
.upload-secondary-text {
  font-size: 10px;
  color: #9ca3af;
  line-height: 14px;
  margin-top: 1px;
}

/* 附件文件项 */
.attachment-file-list {
  margin-top: 8px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.file-item-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 5px 8px;
  background: #ffffff;
  border: 1px solid #edf0f3;
  border-radius: 4px;
}
.badge-tag {
  min-width: 28px;
  width: auto;
  padding: 0 4px;
  box-sizing: border-box;
  background: #64748b;
  height: 22px;
  border-radius: 3px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #ffffff;
  font-size: 10px;
  font-weight: 700;
  flex-shrink: 0;
}
.badge-tag[data-type="PDF"] {
  background: #dc2626;
}
.badge-tag[data-type="PNG"],
.badge-tag[data-type="JPG"],
.badge-tag[data-type="WEBP"],
.badge-tag[data-type="IMG"] {
  background: #008b4b;
}
.badge-tag[data-type="XLS"] {
  background: #107c41;
}
.file-info-block {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}
.file-title {
  font-size: 12px;
  color: #1f2937;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.file-size-text {
  font-size: 10px;
  color: #9ca3af;
}
.file-action-btns {
  display: flex;
  align-items: center;
  gap: 4px;
}
.btn-tool {
  background: none;
  border: none;
  padding: 2px;
  color: #9ca3af;
  cursor: pointer;
  font-size: 13px;
  line-height: 1;
}
.btn-tool:hover {
  color: #008b4b;
}
.btn-tool.danger:hover {
  color: #ff4d4f;
}

/* 保存前校验 */
.validation-checklist {
  display: flex;
  flex-direction: column;
  padding: 2px 0;
}
.check-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  font-size: 13px;
}
.check-svg {
  width: 16px !important;
  height: 16px !important;
  max-width: 16px !important;
  max-height: 16px !important;
  flex-shrink: 0;
}
.check-svg.pass {
  color: #008b4b;
}
.check-svg.fail {
  color: #ff4d4f;
}
.chk-label {
  min-width: 65px;
  color: #1f2937;
  font-weight: 500;
}
.chk-val {
  color: #374151;
  font-weight: 400;
}
.validation-note-box {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 4px;
  padding: 8px 12px;
  margin-top: 14px;
  display: flex;
  align-items: center;
  gap: 8px;
  color: #374151;
  font-size: 12px;
  line-height: 18px;
}

/* 供应商弹窗 */
.supplier-picker-dialog ::v-deep .el-dialog {
  border-radius: 6px;
  overflow: hidden;
}
.supplier-picker-dialog ::v-deep .el-dialog__header {
  padding: 16px 20px;
  border-bottom: 1px solid #e5e7eb;
}
.supplier-picker-dialog ::v-deep .el-dialog__title {
  font-size: 16px;
  font-weight: 700;
  color: #111827;
}
.supplier-picker-dialog ::v-deep .el-dialog__body {
  padding: 16px 20px;
}
.picker-filters {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}
.picker-filters label {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: #374151;
}
.picker-filters .el-input {
  width: 200px;
}
.picker-filters .el-select {
  width: 140px;
}
.picker-table ::v-deep th {
  background: #f8fafc;
  color: #1f2937;
  font-size: 13px;
  font-weight: 600;
}
.picker-table ::v-deep td {
  font-size: 13px;
  color: #374151;
}
.status-enabled {
  color: #008b4b;
  font-weight: 500;
}
.status-disabled {
  color: #9ca3af;
}
.picker-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-top: 14px;
}
.total-text {
  font-size: 13px;
  color: #6b7280;
}
.dialog-actions {
  display: flex;
  gap: 10px;
}

/* 响应式 */
@media (max-width: 1320px) {
  .form-grid,
  .bottom-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
