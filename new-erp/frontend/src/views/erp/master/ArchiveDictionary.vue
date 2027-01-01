<template>
  <div class="archive-dictionary" :class="{ 'carrier-dictionary': compactArchive, 'crm-archive': departmentScoped }">
    <el-empty v-if="!canRead" description="暂无查看权限" />
    <template v-else>
      <!-- 概览指标卡片网格 -->
      <section v-if="!compactArchive" class="metric-overview-grid">
        <!-- 分类模式指标卡片 -->
        <template v-if="kind === 'categories'">
          <div class="metric-card metric-all is-filter" :class="{ active: !query.status }" title="查看全部商品分类" @click="filterStatus('')">
            <div class="metric-icon-box"><i class="el-icon-price-tag" /></div>
            <div class="metric-info">
              <span class="metric-label">全部商品分类</span>
              <strong class="metric-val code-mono">{{ total === null ? '—' : total }}</strong>
            </div>
          </div>
          <div class="metric-card metric-enabled is-filter" :class="{ active: query.status === 'enabled' }" title="筛选正常启用分类" @click="filterStatus('enabled')">
            <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
            <div class="metric-info">
              <span class="metric-label">正常启用分类</span>
              <strong class="metric-val code-mono text-success">{{ enabledCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-root" title="一级（根）分类总数">
            <div class="metric-icon-box"><i class="el-icon-folder" /></div>
            <div class="metric-info">
              <span class="metric-label">一级大类</span>
              <strong class="metric-val code-mono">{{ rootCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-sub" title="二级与下级分类总数">
            <div class="metric-icon-box"><i class="el-icon-document-copy" /></div>
            <div class="metric-info">
              <span class="metric-label">下级子分类</span>
              <strong class="metric-val code-mono">{{ subCount }}</strong>
            </div>
          </div>
        </template>

        <!-- 付款方式模式指标卡片 -->
        <template v-else-if="kind === 'payments'">
          <div class="metric-card metric-all is-filter" :class="{ active: !query.status && !query.usage }" title="查看全部付款结算方式" @click="filterStatus('')">
            <div class="metric-icon-box"><i class="el-icon-bank-card" /></div>
            <div class="metric-info">
              <span class="metric-label">全部结算方式</span>
              <strong class="metric-val code-mono">{{ total === null ? '—' : total }}</strong>
            </div>
          </div>
          <div class="metric-card metric-enabled is-filter" :class="{ active: query.status === 'enabled' && !query.usage }" title="筛选正常启用结算方式" @click="filterStatus('enabled')">
            <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
            <div class="metric-info">
              <span class="metric-label">正常启用方式</span>
              <strong class="metric-val code-mono text-success">{{ enabledCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-sales is-filter" :class="{ active: query.usage === 'sales' && !query.status }" title="筛选支持销售订单/收款的方式" @click="filterUsage('sales')">
            <div class="metric-icon-box"><i class="el-icon-money" /></div>
            <div class="metric-info">
              <span class="metric-label">支持销售/收款</span>
              <strong class="metric-val code-mono">{{ salesCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-payment is-filter" :class="{ active: query.usage === 'payment' && !query.status }" title="筛选支持采购付款的方式" @click="filterUsage('payment')">
            <div class="metric-icon-box"><i class="el-icon-wallet" /></div>
            <div class="metric-info">
              <span class="metric-label">支持采购付款</span>
              <strong class="metric-val code-mono">{{ paymentCount }}</strong>
            </div>
          </div>
        </template>

        <!-- 成交平台模式指标卡片 -->
        <template v-else-if="kind === 'platforms'">
          <div class="metric-card metric-all is-filter" :class="{ active: !query.status }" title="查看全渠道成交平台" @click="filterStatus('')">
            <div class="metric-icon-box"><i class="el-icon-shopping-cart-2" /></div>
            <div class="metric-info">
              <span class="metric-label">全部成交平台</span>
              <strong class="metric-val code-mono">{{ total === null ? '—' : total }}</strong>
            </div>
          </div>
          <div class="metric-card metric-enabled is-filter" :class="{ active: query.status === 'enabled' }" title="筛选正常启用平台" @click="filterStatus('enabled')">
            <div class="metric-icon-box"><i class="el-icon-circle-check" /></div>
            <div class="metric-info">
              <span class="metric-label">正常启用平台</span>
              <strong class="metric-val code-mono text-success">{{ enabledCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-root" title="独立主渠道/电商平台">
            <div class="metric-icon-box"><i class="el-icon-s-shop" /></div>
            <div class="metric-info">
              <span class="metric-label">主流平台体系</span>
              <strong class="metric-val code-mono">{{ rootCount }}</strong>
            </div>
          </div>
          <div class="metric-card metric-sub" title="下属子店铺/授权店铺">
            <div class="metric-icon-box"><i class="el-icon-office-building" /></div>
            <div class="metric-info">
              <span class="metric-label">下属店铺/分支</span>
              <strong class="metric-val code-mono">{{ subCount }}</strong>
            </div>
          </div>
        </template>
      </section>

      <!-- 筛选工具栏与表格卡片 -->
      <section class="table-container-card">
        <crm-settings-toolbar v-if="departmentScoped" v-model="query" :company-admin="companyAdmin"
          :departments="departmentOptions" @search="search" @reset="reset" />
        <div v-else class="filter-toolbar">
          <div class="filter-fields">
            <div class="filter-item">
              <span class="filter-label">关键字</span>
              <el-input
                v-model.trim="query.keyword"
                size="small"
                clearable
                prefix-icon="el-icon-search"
                :placeholder="kind === 'platforms' ? '平台名称 / 简称' : '编码 / 名称...'"
                @keyup.enter.native="search"
              />
            </div>
            <div class="filter-item">
              <span class="filter-label">状态</span>
              <el-select v-model="query.status" size="small" clearable placeholder="全部状态" @change="search">
                <el-option label="正常启用" value="enabled" />
                <el-option label="已停用" value="disabled" />
              </el-select>
            </div>
            <div v-if="kind === 'payments'" class="filter-item">
              <span class="filter-label">适用业务</span>
              <el-select v-model="query.usage" size="small" clearable placeholder="全部业务" @change="search">
                <el-option label="销售订单" value="sales" />
                <el-option label="收款" value="receipt" />
                <el-option label="付款" value="payment" />
              </el-select>
            </div>
          </div>
          <div class="filter-actions">
            <el-button size="small" type="success" icon="el-icon-search" class="btn-theme-search" @click="search">查询</el-button>
            <el-button size="small" icon="el-icon-refresh-left" class="btn-theme-reset" @click="reset">重置</el-button>
          </div>
        </div>

        <div class="table-wrap">
          <el-table :key="kind + ':' + (narrowTable ? 'narrow' : 'wide')" ref="table" v-loading="loading" :data="rows" border size="small" row-key="id" class="enterprise-table">
            <el-table-column v-if="!compactArchive" :prop="codeField" :label="kind === 'platforms' ? '平台编号' : '编码'" min-width="120">
              <template slot-scope="{ row }">
                <span class="code-mono archive-code-chip">{{ row[codeField] }}</span>
              </template>
            </el-table-column>

            <el-table-column :prop="nameField" :label="narrowTable ? '名称 / 编码' : kind === 'carriers' ? '名称' : label + '名称'" :min-width="departmentScoped ? 108 : 150">
              <template slot-scope="{ row }">
                <span class="archive-name-text">{{ row[nameField] }}</span>
                <div v-if="narrowTable" class="code-mono remark-text">{{ row[codeField] || '—' }}</div>
              </template>
            </el-table-column>
            <el-table-column v-if="compactArchive && !narrowTable" key="code" :prop="codeField" label="业务编码" :min-width="isChannel || kind === 'business-lines' ? 92 : 150"><template slot-scope="{ row }">{{ row[codeField] || '—' }}</template></el-table-column>
            <el-table-column v-if="departmentScoped" key="departments" label="归属范围" :min-width="narrowTable ? 105 : 148">
              <template slot-scope="{ row }">
                <el-tag v-if="row.scope_level === 'company'" size="mini" type="success" class="department-tag">公司级</el-tag>
                <div v-else class="usage-tags-row">
                  <el-tag v-for="id in row.department_legacy_ids" :key="id" size="mini" type="info" class="department-tag">{{ departmentName(id) }}</el-tag>
                </div>
              </template>
            </el-table-column>
            <el-table-column v-if="isChannel" key="platform" label="线上平台" width="84" align="center">
              <template slot-scope="{ row }">
                <el-tag v-if="row.requires_platform_identity" type="success" size="mini">是</el-tag>
                <span v-else class="remark-text">否</span>
              </template>
            </el-table-column>
            <el-table-column v-if="kind === 'customer-pools'" key="scopes" :label="narrowTable ? '分组 / 范围' : '阶段分组 / 适用范围'" :min-width="narrowTable ? 111 : 160">
              <template slot-scope="{ row }">
                <div>{{ poolGroups[row.group_code] || row.group_code }}</div>
                <div class="usage-tags-row">
                  <el-tag v-for="scope in row.applicable_scopes || []" :key="scope" size="mini"
                    :type="(row.default_scopes || []).includes(scope) ? 'success' : 'info'" class="usage-tag">
                    {{ scopeLabels[scope] || scope }}{{ (row.default_scopes || []).includes(scope) ? '默认' : '' }}
                  </el-tag>
                </div>
              </template>
            </el-table-column>
            <el-table-column v-if="compactArchive && !narrowTable" key="sort" :prop="sortField" label="排序" :width="departmentScoped ? 62 : 90" align="center" />

            <el-table-column v-if="!compactArchive && kind !== 'payments'" label="所属层级" min-width="130">
              <template slot-scope="{ row }">
                <span v-if="isRoot(row)" class="root-badge"><i class="el-icon-folder" /> 一级（根）</span>
                <span v-else class="sub-badge"><i class="el-icon-caret-right" /> {{ parentName(row) }}</span>
              </template>
            </el-table-column>

            <el-table-column v-if="kind === 'platforms'" prop="short_name" label="简称" min-width="110">
              <template slot-scope="{ row }">
                <span class="short-badge">{{ row.short_name || '-' }}</span>
              </template>
            </el-table-column>

            <el-table-column v-if="kind === 'platforms'" prop="trade_type" label="交易类型" min-width="110">
              <template slot-scope="{ row }">
                <el-tag v-if="row.trade_type" size="mini" type="info" effect="plain">{{ tradeTypeText(row.trade_type) }}</el-tag>
                <span v-else class="text-muted">-</span>
              </template>
            </el-table-column>

            <el-table-column v-if="kind === 'platforms'" label="线上 / 线下" min-width="130">
              <template slot-scope="{ row }">
                <el-tag v-if="row.effective_payment_mode" size="mini" type="info" effect="plain">{{ row.effective_payment_mode === 'online' ? '线上' : '线下' }}{{ row.payment_mode ? '' : '（继承）' }}</el-tag>
                <span v-else class="text-muted">未设置</span>
              </template>
            </el-table-column>

            <el-table-column v-if="kind === 'platforms'" label="买家ID识别" min-width="160">
              <template slot-scope="{ row }">
                <template v-if="isRoot(row)">
                  <el-tag v-if="row.buyer_identity_scope" size="mini" type="info" effect="plain">{{ row.buyer_identity_scope === 'platform' ? `按电商平台：${row.buyer_platform_group || '-'}` : '按本店' }}</el-tag>
                  <span v-else class="text-muted">未设置</span>
                </template>
                <span v-else class="text-muted">-</span>
              </template>
            </el-table-column>

            <el-table-column v-if="kind === 'payments'" label="适用业务" min-width="210">
              <template slot-scope="{ row }">
                <div class="usage-tags-row">
                  <el-tag v-if="row.available_for_sales" size="mini" effect="plain" type="success" class="usage-tag">销售订单</el-tag>
                  <el-tag v-if="row.available_for_receipt" size="mini" effect="plain" type="success" class="usage-tag">收款</el-tag>
                  <el-tag v-if="row.available_for_payment" size="mini" effect="plain" type="success" class="usage-tag">付款</el-tag>
                  <span v-if="!row.available_for_sales && !row.available_for_receipt && !row.available_for_payment" class="text-muted text-xs">无适用</span>
                </div>
              </template>
            </el-table-column>

            <el-table-column key="status" :label="narrowTable ? '状态 / 排序' : '状态'" width="90" align="center">
              <template slot-scope="{ row }">
                <el-tag size="mini" :type="isEnabled(row) ? 'success' : 'info'" effect="light" class="status-tag">
                  <i :class="isEnabled(row) ? 'el-icon-circle-check' : 'el-icon-circle-close'" />
                  {{ isEnabled(row) ? '启用' : '停用' }}
                </el-tag>
                <div v-if="narrowTable" class="sort-val">{{ row[sortField] }}</div>
              </template>
            </el-table-column>

            <el-table-column v-if="!compactArchive" :prop="sortField" label="排序" width="70" align="center">
              <template slot-scope="{ row }">
                <span class="code-mono sort-val">{{ row[sortField] }}</span>
              </template>
            </el-table-column>

            <el-table-column v-if="showRemark && !narrowTable" key="remark" prop="remark" label="备注说明" :min-width="departmentScoped ? 112 : 140">
              <template slot-scope="{ row }">
                <span class="remark-text">{{ row.remark || '-' }}</span>
              </template>
            </el-table-column>

            <el-table-column key="updated_at" :label="showRemark && narrowTable ? '备注 / 时间' : '更新时间'" :min-width="narrowTable ? 98 : 140">
              <template slot-scope="{ row }">
                <div v-if="showRemark && narrowTable" class="remark-text">{{ row.remark || '—' }}</div>
                <span class="code-mono text-muted date-text">{{ dateText(row.updated_at) }}</span>
              </template>
            </el-table-column>

            <el-table-column v-if="departmentScoped || canManage || canDeleteCategory" key="actions" label="操作" :width="actionWidth" :fixed="compact || departmentScoped ? false : 'right'" align="center">
              <template slot-scope="{ row }">
                <span v-if="departmentScoped && !canEdit(row) && !canRemove(row)" class="text-muted">{{ readOnlyReason(row) }}</span>
                <div v-else class="row-actions">
                  <el-button v-if="canCreateChild(row)" type="text" size="mini" class="btn-action-child" icon="el-icon-plus" @click="openCreate(row)">新增下级</el-button>
                  <el-button v-if="canEdit(row)" type="text" size="mini" class="btn-action-edit" icon="el-icon-edit" @click="openEdit(row)">编辑</el-button>
                  <el-button
                    v-if="canEdit(row) && !row.is_legacy_multi_department"
                    type="text"
                    size="mini"
                    :class="isEnabled(row) ? 'btn-action-disable' : 'btn-action-enable'"
                    :icon="isEnabled(row) ? 'el-icon-video-pause' : 'el-icon-video-play'"
                    @click="toggleStatus(row)"
                  >
                    {{ isEnabled(row) ? '停用' : '启用' }}
                  </el-button>
                  <el-button
                    v-if="canRemove(row)"
                    type="text"
                    size="mini"
                    class="btn-action-delete"
                    icon="el-icon-delete"
                    @click="remove(row)"
                  >
                    删除
                  </el-button>
                </div>
              </template>
            </el-table-column>
          </el-table>
        </div>

        <footer v-if="total !== null" class="pager-row">
          <span class="total-info">共 <strong>{{ total }}</strong> 条记录</span>
          <el-pagination
            small
            background
            layout="prev, pager, next, sizes, jumper"
            :pager-count="narrowTable ? 5 : 7"
            :current-page.sync="query.page"
            :page-size.sync="query.per_page"
            :page-sizes="[10, 20, 50, 100]"
            :total="total"
            @current-change="load"
            @size-change="search"
          />
        </footer>
      </section>
    </template>

    <!-- 档案新增 / 编辑通用弹窗 -->
    <el-dialog
      :title="(form.id ? '编辑' : '新增') + label"
      :visible.sync="dialogVisible"
      :width="departmentScoped ? '680px' : compactArchive ? '568px' : '620px'"
      top="7vh"
      append-to-body
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
      :before-close="beforeClose"
      :custom-class="departmentScoped ? 'base-archive-dialog crm-archive-dialog' : compactArchive ? 'base-archive-dialog carrier-archive-dialog' : 'base-archive-dialog'"
      :class="{ 'carrier-dialog-shell': kind === 'carriers' }"
      @closed="clearValidation"
    >
      <div class="dialog-header-banner">
        <i :class="bannerIconClass" class="banner-icon" />
        <div class="banner-text">
          <p class="banner-title">{{ kind === 'carriers' ? '维护销售订单承运商' : (form.id ? '修改' + label + '基础属性' : '录入新' + label) }}</p>
          <p class="banner-sub">{{ compactArchive ? '请填写名称，停用不影响历史单据。' : '请确保编码在全系统内唯一且符合主数据编码规范' }}</p>
        </div>
      </div>

      <el-form ref="form" :model="form" label-position="top" size="small" :disabled="saving" class="archive-dialog-form" @submit.native.prevent>
        <template v-if="compactArchive">
          <div :class="{ 'form-grid-2col': departmentScoped }">
            <el-form-item :label="label + '名称'" :prop="nameField" :rules="[{ required: true, message: '请输入' + label + '名称', trigger: 'blur' }]">
              <el-input v-model.trim="form[nameField]" :maxlength="departmentScoped ? 80 : 160" />
            </el-form-item>
            <el-form-item :label="codeRequired ? '业务编码' : '业务编码（选填）'" :prop="codeField" :rules="[{ required: codeRequired, message: '请输入业务编码', trigger: 'blur' }]">
              <el-input v-model.trim="form[codeField]" :maxlength="departmentScoped ? 64 : 80" />
              <div v-if="!codeRequired" class="field-help">{{ kind === 'business-lines' ? (form.id ? '留空时保留原编码。' : '留空时自动生成。') : '用于业务识别，可留空。' }}</div>
            </el-form-item>
          </div>
          <template v-if="kind === 'customer-pools'">
            <div class="form-grid-2col">
              <el-form-item label="所属阶段分组" required><el-select v-model="form.group_code" class="full"><el-option v-for="(name,code) in poolGroups" :key="code" :value="code" :label="name" /></el-select></el-form-item>
              <el-form-item label="历史别名"><el-select v-model="form.legacy_aliases" class="full" multiple filterable allow-create default-first-option><el-option v-for="name in form.legacy_aliases || []" :key="name" :value="name" :label="name" /></el-select></el-form-item>
            </div>
            <div class="form-grid-2col">
              <el-form-item label="适用范围" required>
                <el-checkbox-group v-model="form.applicable_scopes" @change="syncDefaultScopes">
                  <el-checkbox v-for="(name,scope) in scopeLabels" :key="scope" :label="scope">{{ name }}</el-checkbox>
                </el-checkbox-group>
              </el-form-item>
              <el-form-item>
                <span slot="label">设为默认池
                  <el-tooltip content="仅可选择已勾选的适用范围。保存后将替换同一归属范围内的原默认池，停用后取消默认。" placement="top">
                    <i class="el-icon-question" />
                  </el-tooltip>
                </span>
                <el-checkbox-group v-model="form.default_scopes" :disabled="form.status !== 'enabled'">
                  <el-checkbox v-for="(name,scope) in scopeLabels" :key="scope" :label="scope"
                    :disabled="!(form.applicable_scopes || []).includes(scope)">{{ name }}</el-checkbox>
                </el-checkbox-group>
              </el-form-item>
            </div>
          </template>
          <el-form-item v-if="departmentScoped && dialogVisible" label="归属范围" required>
            <archive-department-picker ref="departmentPicker" v-model="form.department_legacy_ids"
              :company-admin="companyAdmin" :departments="departmentOptions" :disabled="saving" />
          </el-form-item>
          <el-form-item v-if="isChannel" label="线上平台（需填接待店铺，可选填买家 ID）">
            <el-switch v-model="form.requires_platform_identity" active-color="#008b4b" />
          </el-form-item>
          <div class="form-grid-2col carrier-last-fields">
            <el-form-item label="显示排序"><el-input-number v-model="form[sortField]" :min="0" :max="9999" :precision="0" controls-position="right" class="full" /></el-form-item>
            <el-form-item label="启用状态"><el-radio-group v-model="form.status" class="status-radio-group" @change="syncDefaultScopes"><el-radio label="enabled"><span class="radio-label-text text-success">正常启用</span></el-radio><el-radio label="disabled"><span class="radio-label-text text-muted">停用</span></el-radio></el-radio-group></el-form-item>
          </div>
          <el-form-item v-if="kind === 'business-lines' || isChannel" label="备注说明"><el-input v-model.trim="form.remark" type="textarea" :rows="3" maxlength="500" show-word-limit /></el-form-item>
        </template>
        <template v-else>
        <div class="form-grid-2col">
          <el-form-item
            v-if="kind !== 'platforms'"
            :label="label + '编码'"
            :prop="codeField"
            :rules="[{ required: true, message: '请输入编码', trigger: 'blur' }]"
          >
            <el-input v-model.trim="form[codeField]" :disabled="!!form.id" :maxlength="kind === 'payments' ? 60 : 80" class="code-mono" placeholder="如 CLOTH、WECHAT" />
            <div v-if="form.id" class="field-help">创建后不可修改</div>
          </el-form-item>

          <el-form-item :label="label + '名称'" :prop="nameField" :rules="[{ required: true, message: '请输入名称', trigger: 'blur' }]">
            <el-input v-model.trim="form[nameField]" :maxlength="kind === 'platforms' ? 160 : 120" placeholder="请输入名称" />
          </el-form-item>
        </div>

        <div v-if="kind !== 'payments'" class="form-grid-2col">
          <el-form-item label="所属上级">
            <el-input :value="formParentName || '无（一级/主平台）'" disabled />
          </el-form-item>

          <el-form-item v-if="kind === 'platforms'" label="平台简称">
            <el-input v-model.trim="form.short_name" maxlength="160" placeholder="选填，如 JD、TB" />
          </el-form-item>
        </div>

        <div v-if="kind === 'platforms'" class="form-grid-2col">
          <el-form-item label="交易类型" :required="!Number(form.parent_legacy_id)">
            <el-select v-model="form.trade_type" class="full" :disabled="!!Number(form.parent_legacy_id)" placeholder="请选择交易类型">
              <el-option label="国内交易" value="domestic" />
              <el-option label="国外交易" value="foreign" />
            </el-select>
            <div v-if="Number(form.parent_legacy_id)" class="field-help">子平台自动继承上级平台的交易类型</div>
          </el-form-item>
          <el-form-item label="线上 / 线下">
            <el-select v-model="form.payment_mode" class="full" :placeholder="Number(form.parent_legacy_id) ? '继承主平台' : '未设置'" clearable>
              <el-option label="线上" value="online" />
              <el-option label="线下" value="offline" />
            </el-select>
          </el-form-item>
        </div>

        <div v-if="kind === 'platforms' && !Number(form.parent_legacy_id)" class="form-grid-2col">
          <el-form-item label="买家ID识别">
            <el-select v-model="form.buyer_identity_scope" class="full" placeholder="未设置" clearable>
              <el-option label="各店买家ID相同（按电商平台识别）" value="platform" />
              <el-option label="各店买家ID不同（按本店识别）" value="shop" />
            </el-select>
            <div class="field-help">未设置时，CRM 线上线索可留空买家 ID 正式录入，填写买家 ID 后只能保存草稿</div>
          </el-form-item>
          <el-form-item label="所属电商平台" :required="form.buyer_identity_scope === 'platform'">
            <el-input v-model.trim="form.buyer_platform_group" maxlength="80" placeholder="如：京东、天猫；同一平台的店铺填写相同名称" />
          </el-form-item>
        </div>

        <template v-if="kind === 'payments'">
          <el-form-item label="适用业务范围" required class="full">
            <div class="checkbox-group-box">
              <el-checkbox v-model="form.available_for_sales">销售订单结算</el-checkbox>
              <el-checkbox v-model="form.available_for_receipt">财务日常收款</el-checkbox>
              <el-checkbox v-model="form.available_for_payment">采购款日常付款</el-checkbox>
            </div>
            <div class="field-help">请至少选择一项适用业务，单据结算时将据此过滤可用方式</div>
          </el-form-item>
        </template>

        <div class="form-grid-2col">
          <el-form-item label="显示排序">
            <el-input-number v-model="form[sortField]" :min="0" :max="9999" :precision="0" controls-position="right" class="full" />
            <div class="field-help">数值越小排序越靠前</div>
          </el-form-item>

          <el-form-item label="启用状态">
            <el-radio-group v-model="form.status" class="status-radio-group">
              <el-radio label="enabled">
                <span class="radio-label-text text-success"><i class="el-icon-circle-check" /> 正常启用</span>
              </el-radio>
              <el-radio label="disabled">
                <span class="radio-label-text text-muted"><i class="el-icon-circle-close" /> 停用</span>
              </el-radio>
            </el-radio-group>
          </el-form-item>
        </div>

        <el-form-item v-if="kind !== 'platforms'" label="备注说明" class="full">
          <el-input v-model="form.remark" type="textarea" :rows="3" :maxlength="kind === 'payments' ? 1000 : 200" show-word-limit placeholder="选填，补充说明该档案业务场景或约束..." />
        </el-form-item>
        </template>
      </el-form>

      <span slot="footer" class="dialog-footer">
        <el-button size="small" :disabled="saving" @click="dialogVisible = false">取消</el-button>
        <el-button type="success" size="small" :loading="saving" class="btn-theme-create" @click="save">保存档案</el-button>
      </span>
    </el-dialog>
  </div>
</template>

<script>
import ArchiveDepartmentPicker from './ArchiveDepartmentPicker.vue'
import CrmSettingsToolbar from './CrmSettingsToolbar.vue'
import { canCreateInScope, crmSettingsReadPermissions, crmSettingsScope } from '@/utils/crmSettings'
import { erpDateTime } from '../../../utils/dateTime'
import { safeUuid } from '../../../utils/id'
import { listArchives, saveArchive, setArchiveStatus, deleteArchive } from '../../../api/erp/base-archives'

const labels = { categories: '商品分类', payments: '付款方式', platforms: '成交平台', carriers: '承运商', 'business-lines': '业务线', 'customer-pools': '客户池', 'crm-source-channels': '来源渠道' }
const initialQuery = () => ({ keyword: '', status: '', usage: '', scope_level: '', department_legacy_id: null, page: 1, per_page: 10 })

export default {
  name: 'ArchiveDictionary',
  components: { ArchiveDepartmentPicker, CrmSettingsToolbar },
  mixins: [crmSettingsScope],
  props: {
    kind: { type: String, required: true },
    active: { type: Boolean, default: true }
  },
  data () {
    return {
      rows: [],
      total: null,
      stats: {},
      loading: false,
      saving: false,
      dialogVisible: false,
      form: {},
      formParentName: '',
      query: initialQuery(),
      windowWidth: window.innerWidth,
      loadSequence: 0,
      poolGroups: { lead: '线索快转与培育', opportunity: '商机重点攻坚', customer: '交付与老客经营' }, scopeLabels: { lead: '线索', opportunity: '商机', customer: '客户' }
    }
  },
  computed: {
    label () { return labels[this.kind] },
    isChannel () { return this.kind === 'crm-source-channels' },
    departmentScoped () { return this.isChannel || ['business-lines', 'customer-pools'].includes(this.kind) },
    compactArchive () { return this.departmentScoped || this.kind === 'carriers' },
    compact () { return this.windowWidth <= 900 },
    narrowTable () { return this.departmentScoped && this.windowWidth <= 1280 },
    codeRequired () { return this.isChannel || this.kind === 'customer-pools' },
    showRemark () { return !['platforms', 'carriers', 'customer-pools'].includes(this.kind) },
    codeField () { if (this.kind === 'customer-pools') return 'pool_code'; return this.compactArchive ? 'code' : (this.kind === 'payments' ? 'method_code' : this.kind === 'categories' ? 'category_code' : 'legacy_id') },
    nameField () { if (this.kind === 'customer-pools') return 'pool_name'; return this.kind === 'payments' ? 'method_name' : this.kind === 'categories' ? 'category_name' : 'name' },
    sortField () { return this.departmentScoped || this.kind === 'categories' ? 'sort_order' : 'sort' },
    canManage () {
      if (this.departmentScoped) return canCreateInScope(this.scopeContext)
      if (this.kind === 'payments') return this.$can('finance.payment_method.manage')
      return this.$can('master.base_archive.create')
    },
    canDeleteCategory () {
      return this.kind === 'categories' && this.$can('master.base_archive.delete')
    },
    actionWidth () {
      if (this.departmentScoped) return 188
      if (!this.canManage) return 90
      return ['payments', 'carriers'].includes(this.kind) ? 160 : 260
    },
    canRead () {
      if (this.kind === 'payments') return this.canManage || this.$can('finance.payment_method.view')
      if (this.departmentScoped) return this.$can(crmSettingsReadPermissions(this.kind))
      return this.canManage || this.$can('master.base_archive') || this.$can('master.base_archive.view')
    },
    bannerIconClass () {
      if (this.kind === 'categories') return 'el-icon-price-tag'
      if (this.kind === 'payments') return 'el-icon-bank-card'
      if (this.kind === 'carriers') return 'el-icon-truck'
      if (this.kind === 'business-lines') return 'el-icon-connection'
      if (this.kind === 'customer-pools') return 'el-icon-user'
      if (this.isChannel) return 'el-icon-position'
      return 'el-icon-shopping-cart-2'
    },
    enabledCount () {
      return this.stats.enabled ?? '—'
    },
    rootCount () {
      return this.stats.root ?? '—'
    },
    subCount () {
      return this.stats.sub ?? '—'
    },
    salesCount () {
      return this.stats.sales ?? '—'
    },
    paymentCount () {
      return this.stats.payment ?? '—'
    }
  },
  created () {
    if (this.canRead) this.load()
  },
  watch: {
    active (value) {
      if (value) this.layoutTable()
    }
  },
  mounted () {
    window.addEventListener('resize', this.resizeTable)
  },
  beforeDestroy () {
    this.loadSequence++
    window.removeEventListener('resize', this.resizeTable)
  },
  methods: {
    resizeTable () {
      this.windowWidth = window.innerWidth
      if (this.active) this.layoutTable()
    },
    layoutTable () {
      this.$nextTick(() => {
        if (this.$refs.table) this.$refs.table.doLayout()
      })
    },
    async load () {
      if (!this.canRead) return
      const sequence = ++this.loadSequence
      this.loading = true
      try {
        const { data } = await listArchives(this.kind, { ...this.query, include_stats: 1 })
        if (sequence !== this.loadSequence) return
        if (!Number.isSafeInteger(data.total) || data.total < 0) throw new Error('档案总数无效')
        this.rows = data.data || []
        this.total = data.total
        this.stats = data.stats || {}
        if (this.departmentScoped) this.updateScope(data)
        this.$emit('count-updated', this.compactArchive ? Number(this.stats.total ?? this.total) : this.total)
        if (!this.rows.length && this.query.page > 1 && this.total <= (this.query.page - 1) * this.query.per_page) {
          this.query.page = Math.max(1, Math.ceil(this.total / this.query.per_page))
          return this.load()
        }
      } catch (e) {
        if (sequence !== this.loadSequence) return
        this.rows = []
        this.total = null
        this.stats = {}
        if (this.departmentScoped) this.updateScope(null)
        this.$emit('count-updated', null)
        this.$message.error(e.userMessage || this.label + '加载失败')
      } finally {
        if (sequence === this.loadSequence) {
          this.loading = false
          if (this.active && this.departmentScoped) this.layoutTable()
        }
      }
    },
    search () {
      this.query.page = 1
      this.load()
    },
    reset () {
      this.query = initialQuery()
      this.load()
    },
    filterStatus (status) {
      this.query.status = status
      if (this.kind === 'payments') this.query.usage = ''
      this.search()
    },
    filterUsage (usage) {
      this.query.usage = usage
      this.query.status = ''
      this.search()
    },
    isEnabled (row) {
      return this.kind === 'platforms' ? !!row.enabled : row.status === 'enabled'
    },
    isRoot (row) {
      if (this.kind === 'categories') return !row.parent_id
      return !Number(row.parent_legacy_id)
    },
    parentName (row) {
      return this.kind === 'categories'
        ? (row.parent && row.parent.category_name) || '无（一级）'
        : row.parent_name || '无（主平台）'
    },
    canCreateChild (row) {
      return this.canManage && this.isEnabled(row) && (this.kind === 'categories' || (this.kind === 'platforms' && !Number(row.parent_legacy_id)))
    },
    canEdit (row) {
      return this.departmentScoped ? this.canEditScoped(row) : this.canManage
    },
    canRemove (row) {
      if (this.departmentScoped) return this.canDeleteScoped(row)
      return this.canDeleteCategory && !this.isEnabled(row)
    },
    tradeTypeText (value) {
      return { domestic: '国内交易', foreign: '国外交易' }[value] || value
    },
    dateText (value) {
      return value ? erpDateTime(value, 16) : '—'
    },
    openCreate (parent) {
      if (!this.canManage) return
      if (this.departmentScoped && this.total === null) return this.$message.warning(this.loading ? '正在加载部门，请稍候' : '请先刷新档案和部门列表')
      this.form = {
        [this.codeField]: '',
        [this.nameField]: '',
        [this.sortField]: 0,
        status: 'enabled', group_code: 'lead', applicable_scopes: ['lead'], default_scopes: [], legacy_aliases: [],
        department_legacy_ids: this.departmentScoped ? this.initialDepartmentIds() : [], requires_platform_identity: false,
        remark: '',
        parent_id: parent ? parent.id : null,
        parent_legacy_id: parent ? parent.legacy_id : 0,
        short_name: '',
        trade_type: parent && this.kind === 'platforms' ? (parent.trade_type || '') : '',
        payment_mode: '',
        buyer_identity_scope: '',
        buyer_platform_group: '',
        available_for_sales: true,
        available_for_receipt: true,
        available_for_payment: true
      }
      if (['platforms', 'carriers', 'business-lines'].includes(this.kind)) this.form.client_request_id = safeUuid()
      this.formParentName = parent ? parent[this.nameField] : ''
      this.dialogVisible = true
      this.clearValidation()
    },
    openEdit (row) {
      if (!this.canEdit(row)) return
      this.form = {
        ...row,
        applicable_scopes: [...(row.applicable_scopes || [])],
        default_scopes: [...(row.default_scopes || [])],
        department_legacy_ids: (row.department_legacy_ids || []).map(Number),
        requires_platform_identity: !!row.requires_platform_identity,
        payment_mode: row.payment_mode || '',
        buyer_identity_scope: row.buyer_identity_scope || '',
        buyer_platform_group: row.buyer_platform_group || '',
        status: this.isEnabled(row) ? 'enabled' : 'disabled',
        available_for_sales: !!row.available_for_sales,
        available_for_receipt: !!row.available_for_receipt,
        available_for_payment: !!row.available_for_payment
      }
      this.formParentName = this.parentName(row)
      this.dialogVisible = true
      this.clearValidation()
    },
    syncDefaultScopes () {
      if (this.kind !== 'customer-pools') return
      this.form.default_scopes = this.form.status === 'enabled'
        ? this.form.default_scopes.filter(scope => this.form.applicable_scopes.includes(scope))
        : []
    },
    clearValidation () {
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
    },
    beforeClose (done) {
      if (!this.saving) done()
    },
    save () {
      if (this.saving || !(this.form.id ? this.canEdit(this.form) : this.canManage)) return
      if (this.departmentScoped && !this.$refs.departmentPicker?.validate()) return
      this.$refs.form.validate(async valid => {
        if (!valid) return
        if (this.kind === 'payments' && !this.form.available_for_sales && !this.form.available_for_receipt && !this.form.available_for_payment) {
          return this.$message.error('请至少选择一个适用业务')
        }
        if (this.kind === 'platforms' && !Number(this.form.parent_legacy_id) && !['domestic', 'foreign'].includes(this.form.trade_type)) {
          return this.$message.error('请选择交易类型（国内交易 / 国外交易）')
        }
        const f = this.form
        let payload
        if (this.compactArchive) {
          payload = { id: f.id, name: f.name, code: f.code || null, [this.sortField]: f[this.sortField], status: f.status }
          if (this.kind === 'customer-pools') {
            if (!f.pool_code || !f.pool_name || !f.group_code || !f.applicable_scopes.length) return this.$message.warning('请填写客户池编码、名称、分组与适用范围')
            payload = {
              id: f.id, pool_code: f.pool_code, pool_name: f.pool_name, group_code: f.group_code,
              applicable_scopes: f.applicable_scopes, default_scopes: f.default_scopes,
              legacy_aliases: f.legacy_aliases || [], sort_order: f.sort_order, status: f.status
            }
          }
          if (this.departmentScoped) payload.department_legacy_ids = f.department_legacy_ids
          if (this.kind === 'business-lines' || this.isChannel) payload.remark = f.remark
          if (this.isChannel) payload.requires_platform_identity = f.requires_platform_identity
          if (f.id) payload.expected_version = f.business_version
          else if (f.client_request_id) payload.client_request_id = f.client_request_id
        } else if (this.kind === 'categories') {
          payload = {
            id: f.id,
            category_code: f.category_code,
            category_name: f.category_name,
            category_type: 'product',
            parent_id: f.parent_id || null,
            sort_order: f.sort_order,
            status: f.status,
            remark: f.remark
          }
        } else if (this.kind === 'payments') {
          payload = {
            id: f.id,
            method_name: f.method_name,
            available_for_sales: f.available_for_sales,
            available_for_receipt: f.available_for_receipt,
            available_for_payment: f.available_for_payment,
            status: f.status,
            sort: f.sort,
            remark: f.remark
          }
          if (f.id) payload.expected_version = f.business_version
          else payload.method_code = f.method_code
        } else {
          payload = {
            id: f.id,
            name: f.name,
            short_name: f.short_name,
            trade_type: f.trade_type || null,
            payment_mode: f.payment_mode || null,
            buyer_identity_scope: f.buyer_identity_scope || null,
            buyer_platform_group: f.buyer_platform_group || null,
            parent_legacy_id: Number(f.parent_legacy_id || 0),
            sort: f.sort,
            status: f.status
          }
          if (f.id) payload.expected_version = f.business_version
          else payload.client_request_id = f.client_request_id
        }
        this.saving = true
        try {
          await saveArchive(this.kind, payload)
          this.dialogVisible = false
          this.$message.success(this.label + '已保存')
          await this.load()
        } catch (e) {
          this.$message.error(e.userMessage || '保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async toggleStatus (row) {
      if (!this.canEdit(row) || row.is_legacy_multi_department) return
      const enabled = !this.isEnabled(row)
      try {
        const hint = !enabled && this.kind === 'customer-pools' && row.default_scopes?.length ? '停用后将同时取消默认池设置。' : ''
        await this.$confirm(`确认${enabled ? '启用' : '停用'}“${row[this.nameField]}”？${hint}`, this.label, { type: 'warning' })
        await setArchiveStatus(this.kind, row, enabled)
        this.$message.success('状态已更新')
        await this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '状态更新失败')
      }
    },
    async remove (row) {
      if (!this.canRemove(row)) return
      const hint = this.kind === 'categories' ? '已被引用或仍有下级的分类不能删除。' : `已有业务或历史记录引用的${this.label}请改为停用。`
      try {
        await this.$confirm(`确认删除${this.label}“${row[this.nameField]}”？${hint}`, '删除' + this.label, { type: 'warning', confirmButtonText: '删除' })
        await deleteArchive(this.kind, row)
        this.$message.success(this.label + '已删除')
        await this.load()
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '删除失败')
      }
    }
  }
}
</script>

<style scoped>
.archive-dictionary {
  min-width: 0;
  color: #1f2937;
}

.crm-archive .row-actions,
.crm-archive .pager-row {
  min-width: 0;
  box-sizing: border-box;
}

.crm-archive .btn-action-disable {
  color: #ef4444 !important;
}

.crm-archive .row-actions {
  gap: 12px;
  white-space: nowrap;
}

.crm-archive .row-actions .el-button + .el-button {
  margin-left: 0;
}

.crm-archive .enterprise-table ::v-deep .cell {
  padding-inline: 6px;
  overflow-wrap: anywhere;
}

.crm-archive .date-text {
  word-break: normal;
  overflow-wrap: normal;
  font-variant-numeric: tabular-nums;
}

.crm-archive .department-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
  border-radius: 10px;
}

.crm-archive .pager-row .el-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  min-width: 0;
  max-width: 100%;
  row-gap: 8px;
  box-sizing: border-box;
}

/* 指标卡片网格 */
.metric-overview-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}

.metric-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 14px 16px;
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.metric-card.is-filter {
  cursor: pointer;
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.metric-card.is-filter:hover {
  transform: translateY(-1px);
  border-color: #cbd5e1;
  box-shadow: 0 4px 8px rgba(0, 0, 0, 0.05);
}

.metric-card.active {
  border-color: #86efac;
  background: #f0fdf4;
}

.metric-icon-box {
  width: 40px;
  height: 40px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 19px;
  flex-shrink: 0;
}

.metric-card.is-filter .metric-icon-box {
  background: #f0fdf4;
  color: #008b4b;
}

.metric-root .metric-icon-box,
.metric-sub .metric-icon-box {
  background: #f1f5f9;
  color: #64748b;
}

.metric-info {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.metric-label {
  font-size: 12px;
  color: #64748b;
}

.metric-val {
  font-size: 20px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.2;
}

.text-success {
  color: #008b4b !important;
}

/* 筛选与表格卡片 */
.table-container-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
}

.filter-toolbar {
  padding: 14px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  background: #fafbfc;
  border-bottom: 1px solid #e2e8f0;
}

.filter-fields {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}

.filter-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-label {
  font-size: 12px;
  color: #64748b;
  white-space: nowrap;
}

.filter-item .el-input {
  width: 200px;
}

.filter-item .el-select {
  width: 130px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-left: auto;
}

/* 主题按钮 */
.btn-theme-search {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
}

.btn-theme-search:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

.btn-theme-reset {
  border-color: #cbd5e1 !important;
  color: #475569 !important;
}

.btn-theme-reset:hover {
  border-color: #008b4b !important;
  color: #008b4b !important;
}

.btn-theme-create {
  background: #008b4b !important;
  border-color: #008b4b !important;
  color: #ffffff !important;
  font-weight: 500;
}

.btn-theme-create:hover {
  background: #00763f !important;
  border-color: #00763f !important;
}

/* 表格主体 */
.table-wrap {
  width: 100%;
  overflow-x: auto;
}

.enterprise-table ::v-deep th {
  background: #f8fafc;
  color: #334155;
  font-weight: 600;
  font-size: 12px;
  padding: 9px 0;
}

.enterprise-table ::v-deep .el-loading-spinner .path {
  stroke: #008b4b;
}

.enterprise-table .el-tag.el-tag--success {
  color: #008b4b;
  background-color: #f0fdf4;
  border-color: #bbf7d0;
}

.enterprise-table .el-tag.el-tag--info {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}

.enterprise-table ::v-deep td {
  padding: 8px 0;
  font-size: 13px;
  color: #1e293b;
}

.code-mono {
  font-family: SFMono-Regular, Consolas, "Liberation Mono", Menlo, Courier, monospace;
  font-variant-numeric: tabular-nums;
}

.archive-code-chip {
  display: inline-block;
  padding: 2px 7px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  color: #0f172a;
  font-size: 12px;
  font-weight: 600;
}

.archive-name-text {
  font-weight: 600;
  color: #0f172a;
}

.root-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 1px 7px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  color: #64748b;
  font-size: 12px;
}

.sub-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: #334155;
  font-size: 12px;
}

.sub-badge i {
  color: #94a3b8;
  font-size: 11px;
}

.short-badge {
  display: inline-block;
  padding: 1px 6px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  font-size: 12px;
  color: #334155;
}

.usage-tags-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.usage-tag {
  border-radius: 4px;
  font-size: 11px;
}

.sort-val {
  color: #64748b;
  font-size: 12px;
}

.remark-text {
  color: #64748b;
  font-size: 12px;
}

.date-text {
  font-size: 12px;
}

.text-muted {
  color: #94a3b8;
}

.text-xs {
  font-size: 11px;
}

.status-tag {
  border-radius: 4px;
  font-size: 12px;
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

/* 操作按钮 */
.row-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
}

.btn-action-child {
  color: #008b4b !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-child:hover {
  color: #00763f !important;
}

.btn-action-edit {
  color: #008b4b !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-edit:hover {
  color: #00763f !important;
}

.btn-action-disable {
  color: #ca8a04 !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-disable:hover {
  color: #a16207 !important;
}

.btn-action-enable {
  color: #008b4b !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-enable:hover {
  color: #00763f !important;
}

.btn-action-delete {
  color: #ef4444 !important;
  font-weight: 500;
  padding: 0 !important;
}

.btn-action-delete:hover {
  color: #dc2626 !important;
}

/* 分页 */
.pager-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 12px 16px;
  background: #ffffff;
  border-top: 1px solid #f1f5f9;
}

.total-info {
  font-size: 13px;
  color: #64748b;
}

.total-info strong {
  color: #0f172a;
}

/* 弹窗设计 */
.dialog-header-banner {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 6px;
  padding: 12px 14px;
  margin-bottom: 16px;
}

.banner-icon {
  font-size: 20px;
  color: #008b4b;
  margin-top: 2px;
  flex-shrink: 0;
}

.banner-title {
  margin: 0 0 3px;
  font-size: 13px;
  font-weight: 600;
  color: #166534;
}

.banner-sub {
  margin: 0;
  font-size: 12px;
  color: #15803d;
  line-height: 1.4;
}

.archive-dialog-form {
  padding: 4px 2px;
}

.form-grid-2col {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.form-grid-2col > * {
  min-width: 0;
  box-sizing: border-box;
}

.full {
  width: 100%;
}

.field-help {
  margin-top: 3px;
  color: #94a3b8;
  font-size: 11px;
  line-height: 1.3;
}

.checkbox-group-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 10px 14px;
  display: flex;
  flex-wrap: wrap;
  gap: 18px;
}

.status-radio-group {
  height: 32px;
  display: flex;
  align-items: center;
  gap: 16px;
}

.status-radio-group ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 0 2px #008b4b;
}

.archive-dialog-form ::v-deep .el-input-number:not(.is-disabled) :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover {
  color: #008b4b;
}

.archive-dialog-form ::v-deep .el-input-number:not(.is-disabled) :is(.el-input-number__increase, .el-input-number__decrease):not(.is-disabled):hover ~ .el-input .el-input__inner {
  border-color: #008b4b;
}

.radio-label-text {
  font-size: 13px;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}

/* 响应式断点适配 */
@media (max-width: 1180px) {
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 780px) {
  .crm-archive-dialog .form-grid-2col {
    grid-template-columns: minmax(0, 1fr);
    gap: 0;
  }
}

@media (max-width: 600px) {
  .metric-overview-grid {
    grid-template-columns: 1fr;
  }

  .filter-toolbar {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-fields {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-item {
    width: 100%;
  }

  .filter-item .el-input,
  .filter-item .el-select {
    width: 100%;
    min-width: 0;
    flex: 1;
  }

  .filter-actions {
    margin-left: 0;
    justify-content: flex-end;
    width: 100%;
  }

  .form-grid-2col {
    grid-template-columns: 1fr;
    gap: 0;
  }

  .pager-row {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>

<style>
.base-archive-dialog {
  max-width: calc(100vw - 32px);
  border-radius: 8px;
}

.base-archive-dialog .el-dialog__header {
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
}

.base-archive-dialog .el-dialog__title {
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
}

.base-archive-dialog .el-dialog__body {
  max-height: calc(88vh - 132px);
  overflow-y: auto;
  padding: 16px 20px;
}

.base-archive-dialog .el-dialog__footer {
  border-top: 1px solid #e2e8f0;
  padding: 12px 20px;
}

.base-archive-dialog .el-form-item__label {
  font-weight: 600;
  color: #334155;
  padding-bottom: 4px;
}

.base-archive-dialog .el-form-item {
  margin-bottom: 16px;
}

.el-dialog__wrapper .el-dialog.crm-archive-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
}

.crm-archive-dialog .el-form-item__label {
  line-height: 22px;
}

.crm-archive-dialog .el-checkbox {
  margin-right: 18px;
}

.crm-archive-dialog .el-checkbox:last-child {
  margin-right: 0;
}

.crm-archive-dialog .el-select__tags .el-tag {
  max-width: 100%;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}

.carrier-dialog-shell {
  display: flex;
  align-items: center;
  justify-content: center;
  padding-top: 80px;
  box-sizing: border-box;
}
.carrier-archive-dialog {
  display: flex;
  flex-direction: column;
  margin: 0 !important;
  min-height: 596px;
  max-width: calc(100vw - 32px);
  max-height: calc(100vh - 112px);
}
.carrier-archive-dialog .el-dialog__header {
  flex-shrink: 0;
  padding: 20px 24px;
}
.carrier-archive-dialog .el-dialog__title {
  font-size: 18px;
  line-height: 22px;
}
.carrier-archive-dialog .el-dialog__body {
  flex: 1;
  min-height: 0;
  max-height: none;
  padding: 20px 24px;
  overflow-y: auto;
}
.carrier-archive-dialog .dialog-header-banner {
  min-height: 78px;
  padding: 14px 16px;
  margin-bottom: 24px;
  box-sizing: border-box;
}
.carrier-archive-dialog .banner-title { font-size: 16px; }
.carrier-archive-dialog .banner-sub { font-size: 13px; }
.carrier-archive-dialog .el-form-item { margin-bottom: 24px; }
.carrier-archive-dialog .el-form-item__label {
  padding-bottom: 8px;
  font-size: 14px;
  line-height: 20px;
}
.carrier-archive-dialog .el-input__inner {
  height: 40px;
  line-height: 40px;
}
.carrier-archive-dialog .el-input__inner:focus { border-color: #008b4b; }
.carrier-archive-dialog .el-radio__input.is-checked .el-radio__inner {
  border-color: #008b4b;
  background: #008b4b;
}
.carrier-archive-dialog .el-radio__input.is-checked + .el-radio__label,
.carrier-archive-dialog .el-radio__input.is-checked + .el-radio__label .radio-label-text { color: #008b4b; }
.carrier-archive-dialog .el-radio__inner:hover { border-color: #008b4b; }
.carrier-archive-dialog .el-input-number__increase,
.carrier-archive-dialog .el-input-number__decrease { line-height: 19px; }
.carrier-archive-dialog .field-help { margin-top: 6px; font-size: 13px; }
.carrier-archive-dialog .form-grid-2col { gap: 32px; }
.carrier-archive-dialog .status-radio-group { height: 40px; gap: 18px; }
.carrier-archive-dialog .el-radio { margin-right: 0; }
.carrier-archive-dialog .el-dialog__footer { flex-shrink: 0; padding: 20px 24px; }
.carrier-archive-dialog .el-dialog__footer .el-button { height: 40px; padding: 10px 20px; font-size: 14px; }
@media (max-width: 600px) {
  .carrier-dialog-shell { padding: 16px 0; }
  .carrier-archive-dialog { min-height: 0; max-height: calc(100vh - 32px); }
  .carrier-archive-dialog .form-grid-2col { grid-template-columns: minmax(0, 1fr); gap: 0; }
}
</style>
