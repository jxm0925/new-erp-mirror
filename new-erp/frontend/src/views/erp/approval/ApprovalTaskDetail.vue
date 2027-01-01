<template>
  <div class="task-detail" v-loading="loading">
    <header class="task-title">
      <div>
        <div class="crumb">
          审核中心 / {{ backLabel }} / {{ task.task_no || "-" }}
        </div>
        <h1>审核任务详情</h1>
      </div>
      <div>
        <el-button size="small" icon="el-icon-back" @click="$router.back()"
          >返回待审</el-button
        ><el-button
          v-if="task.source_route"
          size="small"
          icon="el-icon-s-order"
          @click="openSource"
          >查看原业务单</el-button
        >
      </div>
    </header>

    <section class="task-meta card">
      <div>
        <span>任务编号</span><b>{{ task.task_no || "-" }}</b>
      </div>
      <div>
        <span>业务类型</span><b>{{ businessName }}</b>
      </div>
      <div>
        <span>业务单号</span><b>{{ task.business_no || "-" }}</b>
      </div>
      <div>
        <span>审核主题</span><b>{{ task.subject || "-" }}</b>
      </div>
      <div>
        <span>风险等级</span
        ><el-tag size="mini" :type="riskTag(task.risk_level)">{{
          riskText(task.risk_level)
        }}</el-tag>
      </div>
      <div>
        <span>状态</span
        ><el-tag size="mini" :type="statusTag(task.task_status)">{{
          statusText(task.task_status)
        }}</el-tag>
      </div>
      <div>
        <span>提交时间</span><b>{{ time(task.submitted_at) }}</b>
      </div>
    </section>

    <section class="progress-card card">
      <div
        v-for="(step, index) in progressSteps"
        :key="step.key"
        class="progress-step"
        :class="step.state"
      >
        <div class="step-line" v-if="index"><i /></div>
        <div class="step-dot">
          <i :class="step.state === 'done' ? 'el-icon-check' : ''">{{
            step.state === "done" ? "" : index + 1
          }}</i>
        </div>
        <b>{{ step.name }}</b
        ><small>{{ step.caption }}</small>
      </div>
    </section>

    <div class="content-grid">
      <section>
        <section v-if="isFormTask" class="card form-body">
          <h2>申请正文</h2>
          <el-alert
            v-if="formBodyMissing"
            type="error"
            show-icon
            :closable="false"
            title="申请正文缺失，暂时无法审核。请联系管理员核对申请快照。"
          />
          <dl v-else class="form-fields">
            <div v-for="field in formRows" :key="field.key" :class="{ wide: field.wide }">
              <dt>{{ field.label }}</dt>
              <dd>
                <span v-for="(part, index) in field.parts" :key="index">
                  <button v-if="part.href" type="button" class="attachment-link" @click="previewFormAttachment(part)">
                    <i class="el-icon-paperclip" /> {{ part.text }}
                  </button>
                  <template v-else>{{ part.text }}</template>
                </span>
              </dd>
            </div>
          </dl>
        </section>
        <section v-if="!isFormTask || diffRows.length || summaryRows.length" class="card diff-card">
          <h2>{{ diffRows.length ? "变更内容与业务影响" : "申请业务数据" }}</h2>
          <el-table v-if="diffRows.length" :data="diffRows" border size="mini"
            ><el-table-column
              type="index"
              label="序号"
              width="58"
              align="center"
            /><el-table-column
              prop="label"
              label="变更字段"
              min-width="130"
            /><el-table-column label="原值" min-width="150"
              ><template slot-scope="{ row }">{{
                display(row.before)
              }}</template></el-table-column
            ><el-table-column label="新值" min-width="150"
              ><template slot-scope="{ row }">{{
                display(row.after)
              }}</template></el-table-column
            ><el-table-column
              prop="business_impact_text"
              label="业务影响"
              min-width="220"
            /><el-table-column label="审核要求" min-width="150"
              ><template slot-scope="{ row }"
                ><el-tag size="mini" :type="requirementTag(row)">{{
                  requirementText(row)
                }}</el-tag></template
              ></el-table-column
            ></el-table
          >
          <div v-else class="snapshot-grid">
            <div v-for="row in summaryRows" :key="row.key">
              <span>{{ row.label }}</span
              ><b>{{ row.value }}</b>
            </div>
            <el-empty
              v-if="!summaryRows.length"
              description="当前任务没有可展示的业务快照"
              :image-size="72"
            />
          </div>
        </section>

        <section v-if="canDecide" class="card opinion-card">
          <h2>审核意见</h2>
          <el-form label-width="100px"
            ><el-form-item label="快速操作" required
              ><el-radio v-model="decision" label="approve">同意</el-radio
              ><el-radio
                v-if="task.can_reject"
                v-model="decision"
                label="reject"
                >驳回</el-radio
              ></el-form-item
            ><el-form-item label="审核意见" required
              ><el-input
                v-model.trim="comment"
                type="textarea"
                :rows="4"
                maxlength="500"
                show-word-limit
                placeholder="请输入审核意见，说明审核结论及理由（必填）" /></el-form-item
            ><el-form-item label="附件（可选）"
              ><el-upload
                action="#"
                :show-file-list="false"
                :http-request="upload"
                ><el-button size="small" icon="el-icon-upload2"
                  >上传附件</el-button
                ></el-upload
              ><span class="upload-tip"
                >支持 pdf、jpg、png、xlsx、docx，单个文件不超过 20MB</span
              >
              <div v-if="attachments.length" class="attachment-list">
                <span v-for="file in attachments" :key="file.id">
                  <button type="button" class="attachment-link" @click="preview(file)">{{ file.original_name }}</button>
                  <i class="el-icon-close" @click="removeAttachment(file)" />
                </span></div></el-form-item></el-form
          ><el-alert
            :title="
              task.can_reject
                ? '注意：审核决策一旦提交不可撤销，请谨慎操作。'
                : '当前节点只允许通过，不允许驳回。'
            "
            type="warning"
            show-icon
            :closable="false"
          />
        </section>
        <section v-else-if="!formBodyMissing" class="card opinion-card readonly-result">
          <h2>审核结果</h2>
          <div class="readonly-result__body">
            <el-result
              :icon="
                task.task_status === 'APPROVED'
                  ? 'success'
                  : task.task_status === 'REJECTED'
                  ? 'error'
                  : 'info'
              "
              :title="statusText(task.task_status)"
              :sub-title="readonlyResultSubtitle"
            />
          </div>
        </section>
      </section>

      <aside>
        <section class="card side-card">
          <h2>业务对象摘要</h2>
          <dl>
            <dt>流程名称</dt>
            <dd>{{ flowName }}</dd>
            <dt>业务类型</dt>
            <dd>{{ businessName }}</dd>
            <dt>业务单号</dt>
            <dd>{{ task.business_no || "-" }}</dd>
            <dt>数据来源</dt>
            <dd>{{ isFormTask ? '自定义表单' : '业务单据' }}</dd>
          </dl>
        </section>
        <section class="card side-card">
          <h2>当前节点与权限</h2>
          <dl>
            <dt>当前节点</dt>
            <dd>{{ currentNode.node_name || "流程已结束" }}</dd>
            <dt>审核角色</dt>
            <dd>
              {{
                (currentNode.approver_rule &&
                  currentNode.approver_rule.label) ||
                permissionText(currentNode.permission_code)
              }}
            </dd>
            <dt>剩余处理时间</dt>
            <dd class="orange">{{ dueText(currentNode.due_at) }}</dd>
            <dt>是否可驳回</dt>
            <dd>{{ canDecide && task.can_reject ? "是" : "否" }}</dd>
            <dt>是否可转交</dt>
            <dd>{{ task.can_transfer ? "是" : "否" }}</dd>
            <dt>是否可自审</dt>
            <dd>{{ allowSelf ? "是" : "否" }}</dd>
            <dt>是否允许重入决策</dt>
            <dd>否</dd>
          </dl>
        </section>
        <section class="card side-card history">
          <h2>审核记录</h2>
          <el-alert v-if="task.action_status === 'FAILED' && task.action_error" :title="task.action_error" type="error" :closable="false" show-icon />
          <div
            v-for="record in decisionHistory"
            :key="`decision-${record.id}`"
            class="history-row"
          >
            <i :class="record.decision === 'APPROVE' ? 'el-icon-success' : 'el-icon-error'" />
            <div>
              <b>{{ record.node_name }} · 第{{ record.round_no }}轮 · {{ record.decision === "APPROVE" ? "通过" : "驳回" }}</b>
              <span>{{ record.comment || "未填写审核意见" }}</span>
              <span>{{ record.approver_name || "系统" }}&emsp;{{ time(record.decided_at) }}</span>
            </div>
          </div>
          <div v-for="log in task.logs || []" :key="log.id" class="history-row">
            <i :class="logIcon(log.action)" />
            <div>
              <b>{{ log.content || actionText(log.action) }}</b
              ><span
                >{{ log.operator_name || "系统" }}&emsp;{{
                  time(log.operated_at)
                }}</span
              >
            </div>
          </div>
          <div v-if="!decisionHistory.length && !(task.logs || []).length" class="empty">暂无审核记录</div>
        </section>
      </aside>
    </div>

    <footer v-if="canDecide || task.can_transfer || task.can_retry_action" class="fixed-actions">
      <p>
        <i class="el-icon-info" />
        通过全部必需节点后执行流程中配置的业务动作；审核任务始终保留版本快照和操作记录。
      </p>
      <div>
        <el-button v-if="task.can_transfer" :disabled="busy" size="medium" @click="openTransfer">转交</el-button>
        <el-button v-if="task.can_retry_action && !task.can_decide" size="medium" type="danger" @click="retryAction">重试失败动作</el-button>
        <template v-else-if="canDecide">
        <el-button
          v-if="task.can_reject"
          :disabled="busy"
          size="medium"
          @click="submit('reject')"
          >驳回</el-button
        ><el-button size="medium" type="success" :disabled="busy" @click="submit('approve')"
          >通过当前节点</el-button
        >
        </template>
      </div>
    </footer>
    <file-preview-dialog ref="filePreview" />
    <el-dialog
      class="approval-transfer"
      title="转交审核任务"
      :visible.sync="transferDialog.visible"
      width="min(560px, calc(100vw - 32px))"
      :close-on-click-modal="false"
      :show-close="!submitting"
      :close-on-press-escape="!submitting"
      append-to-body
    >
      <el-form label-width="90px" size="small" :disabled="submitting">
        <el-form-item v-if="task.transfer_requires_source" label="原处理人" required>
          <el-select v-model="transferDialog.source_assignee_id" placeholder="选择被替换的当前待处理人">
            <el-option v-for="row in pendingAssignees" :key="row.id" class="approval-transfer-source" :label="row.user_name" :value="row.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="转交给" required>
          <el-input :value="transferTargetName" readonly placeholder="请选择处理人" @click.native="openCandidatePicker">
            <el-button slot="append" icon="el-icon-user" @click.stop="openCandidatePicker">选择</el-button>
          </el-input>
        </el-form-item>
        <el-form-item label="转交原因" required>
          <el-input v-model.trim="transferDialog.reason" type="textarea" :rows="4" maxlength="500" show-word-limit />
        </el-form-item>
      </el-form>
      <span slot="footer">
        <el-button :disabled="submitting" @click="transferDialog.visible = false">取消</el-button>
        <el-button type="success" :loading="submitting" @click="confirmTransfer">确认转交</el-button>
      </span>
    </el-dialog>
    <system-record-picker
      :visible.sync="pickingCandidate"
      :config="{ title: '选择转交处理人', placeholder: '姓名 / 登录账号' }"
      :columns="candidateColumns"
      :request="loadCandidates"
      :multiple="false"
      :value="transferDialog.target ? [transferDialog.target] : []"
      @confirm="transferDialog.target = $event[0]"
    />
  </div>
</template>

<script>
import { erpDateTime } from '../../../utils/dateTime'
import { approvalBusinessName, approvalStatusText, recordFieldText } from './approvalDisplay'
import { approvalDecisionCommand, deleteApprovalAttachment, decideApprovalTask, getApprovalTask, listApprovalTransferCandidates, previewApprovalAttachment, uploadApprovalAttachment, transferApprovalTask, retryApprovalTaskAction } from "@/api/erp/approval";
import { parseSystemArray } from "@/utils/systemManagement";
import FilePreviewDialog from "@/components/common/FilePreviewDialog.vue";
import SystemRecordPicker from "@/components/system/SystemRecordPicker.vue";

const transferForm = () => ({ visible: false, source_assignee_id: null, target: null, reason: "" });
const filled = value => Array.isArray(value)
  ? value.some(filled)
  : value != null && (typeof value !== "string" || value.trim() !== "");

function formPart(value, field) {
  const item = value && typeof value === "object" ? value : {};
  const option = (field.options || []).find(row => String(row.value) === String(value));
  const text = option?.label ?? (typeof value === "object" ? JSON.stringify(value) : String(value));
  if (field.type !== "attachment") return { text };
  const path = String(item.url || item.href || item.path || value).trim();
  // 附件地址来自申请人，只允许预览 HTTP(S) 及站内路径，其余原样展示。
  if (/^(https?:\/\/|\/(?![/\\]))/i.test(path)) {
    try {
      const url = new URL(path, window.location.origin);
      if (["http:", "https:"].includes(url.protocol)) {
        const name = item.name || item.original_name || item.file_name;
        return { href: url.href, name, text: name || path };
      }
    } catch { /* 保留不完整地址供核对 */ }
  }
  return { text };
}

export default {
  name: "ApprovalTaskDetail",
  components: { FilePreviewDialog, SystemRecordPicker },
  data: () => ({
    loading: false,
    submitting: false,
    task: {},
    decision: "approve",
    comment: "",
    transferDialog: transferForm(),
    pickingCandidate: false,
    candidateColumns: [
      { prop: "username", label: "登录账号" },
      { prop: "nickname", label: "姓名" },
      { prop: "department_names", label: "所属部门", format: row => parseSystemArray(row.department_names).join("、") || "—" },
    ],
  }),
  computed: {
    busy() { return this.loading || this.submitting; },
    canDecide() { return this.task.can_decide && this.$can("approval.task.decide") && !this.formBodyMissing; },
    transferTargetName() {
      const target = this.transferDialog.target;
      return target ? [target.nickname, target.username].filter(Boolean).join(" · ") : "";
    },
    isFormTask() {
      return [this.task.business_object_code, this.task.business_type].some(code => ["CUSTOM_FORM_SUBMISSION", "custom_form"].includes(code))
        || this.task.metadata?.source_mode === "custom_form"
        || this.task.flow_snapshot?.definition?.source_mode === "custom_form"
        || Object.prototype.hasOwnProperty.call(this.task.business_snapshot || {}, "form_data");
    },
    formBodyMissing() {
      return this.isFormTask && (this.task.missing_form_body || !this.formRows.length);
    },
    formRows() {
      const snapshot = this.task.business_snapshot || {};
      const data = snapshot.form_data;
      if (!data || typeof data !== "object") return [];
      const fields = Array.isArray(snapshot.form_fields) ? snapshot.form_fields : [];
      // 按冻结的字段顺序排列，缺少字段定义的历史答案也要完整展示。
      const byKey = new Map(fields.map(field => [field.key, field]));
      const keys = new Set([...byKey.keys(), ...Object.keys(data)]);
      return Array.from(keys).filter(key => Object.prototype.hasOwnProperty.call(data, key) && filled(data[key])).map(key => {
        const field = byKey.get(key) || {};
        const values = Array.isArray(data[key]) ? data[key] : [data[key]];
        return {
          key,
          label: field.label || snapshot.form_field_labels?.[key] || key,
          parts: values.filter(filled).map(value => formPart(value, field)),
          wide: ["textarea", "attachment"].includes(field.type),
        };
      });
    },
    pendingAssignees() { return (((this.task || {}).current_node || {}).assignees || []).filter(row => row.status === "PENDING"); },
    decisionHistory() {
      return (this.task.nodes || [])
        .flatMap((node) => (node.decisions || []).map((decision) => ({
          ...decision,
          node_name: node.node_name || node.node_key || "审核节点",
          round_no: decision.round_no || 1,
        })))
        .sort((left, right) => new Date(right.decided_at || 0) - new Date(left.decided_at || 0));
    },
    currentNode() {
      return this.task.current_node || {};
    },
    attachments() {
      return this.task.attachments || [];
    },
    diffRows() {
      return Array.isArray(this.task.diff_snapshot)
        ? this.task.diff_snapshot
        : [];
    },
    allowSelf() {
      return Boolean(
        this.task.flow_snapshot &&
          this.task.flow_snapshot.definition &&
          this.task.flow_snapshot.definition.allow_self_approval
      );
    },
    readonlyResultSubtitle() {
      if (this.task.task_status === "CONFLICTED") return (this.task.result_snapshot || {}).conflict_reason || "订单状态已变化，请重新提交修改。";
      return this.task.task_status === "PENDING"
        ? "当前账号不可处理本节点，请由具备对应审核权限且非发起人的审核人处理。"
        : "该任务已完成决策，仅保留审核结果、进度与操作记录供追溯。";
    },
    backLabel() {
      return this.task.task_status === "PENDING" ? "我的待审" : "审核记录";
    },
    flowName() {
      return (
        (this.task.flow_snapshot && this.task.flow_snapshot.flow_name) || "-"
      );
    },
    businessName() {
      return approvalBusinessName(this.task.business_object_code || this.task.business_type, this.task.business_object_name);
    },
    summaryRows() {
      const snapshot = this.task.business_snapshot || {};
      const registeredLabels = this.task.business_field_labels || {};
      const formFieldLabels = snapshot.form_field_labels || {};
      const skipped = [
        "id",
        "created_at",
        "updated_at",
        "deleted_at",
        "delete_time",
        "legacy_payload",
        "form_template_id",
        "form_code",
        "form_field_labels",
        "form_fields",
        "form_data",
      ];
      const labels = {
        supplier_code: "供应商编码",
        supplier_name: "供应商名称",
        supplier_id: "供应商编号",
        management_scope: "管理范围",
        created_by: "创建人",
        bom_no: "物料清单编号",
        bom_name: "方案名称",
        product_id: "商品编号",
        sku_id: "规格编号",
        output_item_id: "产出物料编号",
        routing_id: "工艺路线编号",
        bom_type: "方案类型",
        version: "版本",
        is_default: "默认版本",
        effective_date: "生效日期",
        expire_date: "失效日期",
        short_name: "简称",
        status: "状态",
        candidate_no: "变更单号",
        candidate_version: "候选版本",
        candidate_status: "候选状态",
        sales_order_id: "销售订单编号",
        base_version: "原版本",
        change_reason: "变更原因",
        approval_requirements: "审核要求",
        impact_summary: "影响摘要",
        submitted_by: "提交人编号",
        submitted_by_name: "提交人",
        submitted_at: "提交时间",
        audit_status: "审核状态",
        purchase_order_no: "采购订单号",
        purchase_status: "采购状态",
        order_date: "订单日期",
        expected_arrival_date: "预计到货",
        receipt_status: "到货状态",
        currency: "币种",
        tax_mode: "税率口径",
        settlement_method: "结算方式",
        amount_excl_tax: "未税金额",
        amount_incl_tax: "含税金额",
        tax_amount: "税额",
        freight_amount: "运费",
        other_purchase_cost_amount: "其他采购成本",
        finance_fact_status: "财务数据状态",
        plan_no: "计划单号",
        plan_date: "计划日期",
        plan_status: "计划状态",
        return_no: "退货单号",
        return_date: "退货日期",
        return_status: "退货状态",
        source_receipt_id: "来源到货单编号",
        source_order_id: "来源订单编号",
        return_scope: "退货范围",
        return_reason: "退货原因",
        currency_snapshot: "币种",
        reason: "原因",
        adjustment_no: "调整单号",
        adjustment_date: "调整日期",
        adjustment_status: "调整状态",
        total_qty: "总数量",
        total_amount: "总金额",
        handling_no: "处置单号",
        handling_method: "处置方式",
        handling_status: "处置状态",
        current_step: "当前环节",
        handling_qty: "处置数量",
        defect_reason: "不合格原因",
        defect_description: "不合格描述",
        request_no: "申请单号",
        title: "申请主题",
        applicant_name: "申请人",
        department_name: "所属部门",
        channel: "付款方式",
        payment_entity: "付款主体",
        expense_category: "费用类别",
        amount: "金额",
        is_urgent: "是否加急",
        invoice_type: "开票需求",
        invoice_status: "发票状态",
        remark: "备注",
        customer_name: "客户",
        sales_owner: "销售负责人",
        order_amount: "订单金额",
        required_delivery_date: "计划交货日期",
        submission_no: "申请单号",
        subject: "申请主题",
        submission_status: "提交时状态",
        form_name: "表单名称",
      };
      return Object.entries(snapshot)
        .filter(
          ([key, value]) =>
            !skipped.includes(key) &&
            value !== null &&
            value !== "" &&
            typeof value !== "object"
        )
        .slice(0, 12)
        .map(([key, value]) => ({
          key,
          // 旧登记可能仅把字段编码复制到名称，保留已有的中文回退。
          label: (registeredLabels[key] !== key && registeredLabels[key]) || formFieldLabels[key] || labels[key] || key.replace(/_/g, " "),
          value: this.display(this.isFormTask && key !== "submission_status" ? value : recordFieldText(key, value)),
        }));
    },
    progressSteps() {
      const nodes = this.task.nodes || [];
      const steps = [
        { key: "submit", name: "发起提交", state: "done", caption: "已完成" },
        ...nodes.map((n) => ({
          key: n.node_key,
          name: n.node_name,
          state:
            n.node_status === "APPROVED"
              ? "done"
              : n.node_status === "PENDING"
              ? "active"
              : ["REJECTED", "FAILED"].includes(n.node_status)
              ? "failed"
              : "wait",
          caption: n.node_status === "PENDING" ? "当前节点" : approvalStatusText(n.node_status),
        })),
      ];
      steps.push({
        key: "finish",
        name: "审核完成",
        state:
          this.task.task_status === "APPROVED"
            ? "done"
            : ["REJECTED", "CONFLICTED", "CANCELLED"].includes(this.task.task_status)
            ? "failed"
            : "wait",
        caption:
          this.task.task_status === "APPROVED"
            ? "已完成"
            : ["REJECTED", "CONFLICTED", "CANCELLED"].includes(this.task.task_status)
            ? "已终止"
            : "等待中",
      });
      return steps;
    },
  },
  created() {
    this.load();
  },
  methods: {
    async load() {
      this.loading = true;
      try {
        const response = await getApprovalTask(this.$route.params.id);
        this.task = (response && response.data && response.data.data) ||
          (response && response.data) || {};
        this.transferDialog = transferForm();
        this.pickingCandidate = false;
      } catch (error) {
        this.task = {};
        this.$message.error(error.userMessage || "审核任务加载失败，请刷新后重试");
      } finally {
        this.loading = false;
      }
    },
    async submit(decision) {
      if (this.busy || !this.canDecide) return;
      if (!this.comment.trim()) return this.$message.warning("请填写审核意见");
      this.submitting = true;
      const task = this.task;
      const command = approvalDecisionCommand(task, decision, this.comment);
      try {
        await this.$confirm(
          decision === "approve"
            ? "确认通过当前审核节点？"
            : "确认驳回该审核任务？审核决策不可撤销。",
          "提交审核决策",
          { type: decision === "approve" ? "warning" : "error" }
        );
        const { data } = await decideApprovalTask(task.id, command);
        this.comment = "";
        await this.load();
        if (this.task.task_status === "CONFLICTED") {
          this.$message.warning((this.task.result_snapshot || {}).conflict_reason || "订单状态或审核要求已变化，请重新提交修改");
        } else {
          this.$message.success(data.message);
        }
      } catch (e) {
        if (e !== "cancel" && e !== "close") this.$message.error(e.userMessage || "提交审核意见失败");
        if (e.response?.status === 409) {
          this.comment = "";
          await this.load();
        }
      } finally {
        this.submitting = false;
      }
    },
    openTransfer() {
      if (this.busy || !this.task.can_transfer) return;
      this.transferDialog = { ...transferForm(), visible: true };
      if (this.pendingAssignees.length === 1) this.transferDialog.source_assignee_id = this.pendingAssignees[0].id;
    },
    openCandidatePicker() {
      if (!this.busy && this.transferDialog.visible) this.pickingCandidate = true;
    },
    loadCandidates(params) {
      return listApprovalTransferCandidates(this.task.id, params);
    },
    async confirmTransfer() {
      if (this.busy || !this.transferDialog.visible) return;
      const { source_assignee_id, target, reason } = this.transferDialog;
      if (this.task.transfer_requires_source && !source_assignee_id) return this.$message.warning("请选择原处理人");
      if (!target || !reason) return this.$message.warning("请选择目标处理人并填写转交原因");
      this.submitting = true;
      try {
        await transferApprovalTask(this.task.id, {
          expected_node_id: this.currentNode.id,
          expected_round_no: this.currentNode.current_round,
          source_assignee_id: this.task.transfer_requires_source ? source_assignee_id : null,
          target_user_id: target.id,
          reason,
        });
        this.$message.success("审核任务已转交");
        this.transferDialog = transferForm();
        await this.load();
      } catch (error) {
        this.$message.error(error.userMessage || "转交失败，请重试");
        if (error.response?.status === 409) await this.load();
      } finally {
        this.submitting = false;
      }
    },
    async retryAction() {
      await this.$confirm("确认重新执行失败的业务动作？", "重试业务动作", { type: "warning" });
      await retryApprovalTaskAction(this.task.id);
      this.$message.success("业务动作已重新执行");
      await this.load();
    },
    async upload({ file }) {
      const form = new FormData();
      form.append("file", file);
      await uploadApprovalAttachment(this.task.id, form);
      this.$message.success("附件已上传");
      await this.load();
    },
    previewFormAttachment(part) {
      // 正文地址由申请人填写，不向该地址发送 ERP 令牌，PDF 需先核验文件内容。
      this.$refs.filePreview.open({
        title: part.name,
        src: part.href,
        downloadUrl: part.href,
        verifyPdf: true,
      });
    },
    preview(file) {
      // 审核意见附件只有预览接口，下载复用已校验任务查看权限的响应。
      this.$refs.filePreview.open({
        file,
        loadBlob: () => previewApprovalAttachment(file.id),
        canDownload: () => this.$can("approval.task.view"),
      });
    },
    async removeAttachment(file) {
      await this.$confirm(`确认删除附件“${file.original_name}”？`, "删除附件", {
        type: "warning",
      });
      await deleteApprovalAttachment(file.id);
      await this.load();
    },
    openSource() {
      if (this.task.source_route) this.$router.push(this.task.source_route);
    },
    riskText(v) {
      return { high: "高", medium: "中", low: "低" }[v] || v || "-";
    },
    riskTag(v) {
      return { high: "danger", medium: "warning", low: "success" }[v] || "info";
    },
    statusText: approvalStatusText,
    statusTag(v) {
      return (
        {
          PENDING: "",
          APPROVED: "success",
          REJECTED: "danger",
          CONFLICTED: "warning",
          CANCELLED: "info",
        }[v] || "info"
      );
    },
    display(v) {
      if (v == null || v === "") return "—";
      return typeof v === "object" ? JSON.stringify(v) : String(v);
    },
    requirementText(row) {
      const req = row.approval_requirements || [];
      const labels = { business: "业务审核", finance: "财务审核", fulfillment: "库存交付审核" };
      return req.map(type => labels[type] || type).join(" + ") || "无需审核";
    },
    requirementTag(row) {
      return (row.approval_requirements || []).includes("finance")
        ? "danger"
        : (row.approval_requirements || []).includes("fulfillment")
        ? "warning"
        : "success";
    },
    permissionText(v) {
      return (
        {
          "approval.task.decide": "审核处理人",
          "sales_order.change.approve_business": "销售负责人 / 管理员",
          "sales_order.change.approve_finance": "财务负责人",
          "sales_order.change.approve_fulfillment": "库存交付负责人",
        }[v] ||
        v ||
        "-"
      );
    },
    time(v) {
      return v
        ? erpDateTime(v, 16)
        : "-";
    },
    dueText(v) {
      if (!v) return "-";
      const ms = new Date(v).getTime() - Date.now();
      if (ms <= 0) return "已超时";
      const m = Math.floor(ms / 60000);
      return `${Math.floor(m / 60)}小时${m % 60}分`;
    },
    actionText(v) {
      return (
        {
          submitted: "发起提交",
          assignees_resolved: "已确定处理人",
          start_condition_passed: "满足启动条件",
          node_started: "进入审核节点",
          node_skipped: "节点已跳过",
          node_cc_completed: "抄送完成",
          node_approval_recorded: "已记录审核意见",
          node_approved: "节点通过",
          node_rejected: "节点驳回",
          transferred: "已转交",
          returned_previous: "已退回上一节点",
          condition_node_passed: "条件节点通过",
          business_action_succeeded: "业务动作执行成功",
          business_action_failed: "业务动作执行失败",
          business_action_retry: "重试业务动作",
          task_cancelled: "审核已取消",
          task_completed: "审核完成",
        }[v] || "审核操作"
      );
    },
    logIcon(v) {
      return v.includes("reject")
        ? "el-icon-circle-close danger"
        : v.includes("approve") || v === "task_completed"
        ? "el-icon-circle-check success"
        : "el-icon-time info";
    },
  },
};
</script>

<style scoped>
.task-detail,
.task-detail * {
  box-sizing: border-box;
}
.task-detail {
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  min-height: calc(100vh - 90px);
  padding: 14px 18px 0;
  background: #f7f8fa;
  color: #172535;
}
.task-title {
  min-height: 72px;
  gap: 12px;
  flex-wrap: wrap;
  padding-bottom: 12px;
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}
.crumb {
  font-size: 13px;
  margin-bottom: 12px;
}
.task-title h1 {
  font-size: 22px;
  margin: 0;
}
.card {
  background: #fff;
  border: 1px solid #e2e7ec;
  border-radius: 6px;
}
.task-meta {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 12px;
  padding: 17px 20px;
  margin-bottom: 12px;
}
.task-meta span:not(.el-tag) {
  display: block;
  color: #788594;
  font-size: 12px;
  margin-bottom: 9px;
}
.task-meta b {
  font-size: 15px;
  overflow-wrap: anywhere;
}
.progress-card {
  min-height: 116px;
  overflow-x: auto;
  padding: 22px 38px;
  display: flex;
  margin-bottom: 12px;
}
.progress-step {
  position: relative;
  flex: 1;
  min-width: 100px;
  text-align: center;
}
.step-line {
  position: absolute;
  right: 50%;
  left: -50%;
  top: 13px;
  height: 3px;
  background: #dfe4e9;
}
.step-line i {
  display: block;
  width: 100%;
  height: 100%;
  background: transparent;
}
.progress-step.done .step-line,
.progress-step.active .step-line {
  background: #1cab65;
}
.step-dot {
  position: relative;
  z-index: 1;
  margin: auto;
  width: 28px;
  height: 28px;
  border-radius: 50%;
  border: 1px solid #b9c3ce;
  background: #fff;
  display: grid;
  place-items: center;
}
.step-dot i {
  font-style: normal;
}
.done .step-dot {
  background: #11a760;
  color: #fff;
  border-color: #11a760;
}
.active .step-dot {
  color: #09964f;
  border: 2px solid #14ae67;
}
.failed .step-dot {
  color: #e55353;
  border-color: #e55353;
}
.progress-step b,
.progress-step small {
  display: block;
}
.progress-step b {
  font-size: 13px;
  margin-top: 10px;
}
.progress-step small {
  font-size: 12px;
  color: #7d8995;
  margin-top: 5px;
}
.content-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 310px;
  gap: 12px;
}
.content-grid > section,
.content-grid aside {
  min-width: 0;
}
.content-grid .card {
  margin-bottom: 12px;
}
.card h2 {
  font-size: 15px;
  margin: 0;
  padding: 13px 16px;
  border-bottom: 1px solid #e6eaee;
}
.form-body {
  padding-bottom: 14px;
}
.form-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 24px;
  margin: 16px;
}
.form-fields > div,
.task-meta > div,
.history-row > div {
  min-width: 0;
}
.form-fields .wide {
  grid-column: 1 / -1;
}
.form-fields dt {
  color: #64748b;
  font-size: 13px;
}
.form-fields dd {
  margin: 6px 0 0;
  font-size: 14px;
  line-height: 1.6;
  color: #1e293b;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.form-fields dd span {
  display: block;
}
.attachment-link,
.side-card .el-button--text,
.approval-transfer ::v-deep .el-input-group__append .el-button,
.opinion-card ::v-deep .el-radio__input.is-checked + .el-radio__label {
  color: #008b4b;
}
.opinion-card ::v-deep .el-radio__input.is-checked .el-radio__inner {
  background: #008b4b;
  border-color: #008b4b;
}
.approval-transfer .el-select {
  width: 100%;
}
.approval-transfer ::v-deep .el-button--default:not(.is-disabled):hover,
.approval-transfer ::v-deep .el-button--default:not(.is-disabled):focus,
.task-detail .el-button--default:not(.is-disabled):hover,
.task-detail .el-button--default:not(.is-disabled):focus {
  color: #008b4b;
  background: #f0fdf4;
  border-color: #bbf7d0;
}
.approval-transfer ::v-deep .el-select .el-input.is-focus .el-input__inner,
.approval-transfer ::v-deep .el-textarea__inner:focus,
.approval-transfer ::v-deep .el-input__inner:focus,
.opinion-card ::v-deep .el-textarea__inner:focus {
  border-color: #008b4b;
}
.diff-card {
  padding-bottom: 12px;
}
.diff-card .el-table {
  width: calc(100% - 24px);
  margin: 0 12px;
}
.diff-card ::v-deep th {
  background: #f7f9fb;
}
.opinion-card {
  padding-bottom: 14px;
}
.opinion-card .el-form {
  padding: 15px 18px 0;
}
.upload-tip {
  font-size: 12px;
  color: #8995a1;
  margin-left: 12px;
}
.attachment-list {
  margin-top: 9px;
}
.attachment-list span {
  display: inline-flex;
  max-width: calc(100% - 9px);
  box-sizing: border-box;
  align-items: center;
  gap: 6px;
  margin: 0 9px 5px 0;
  padding: 4px 8px;
  background: #f4f7fa;
  border-radius: 3px;
}
.attachment-link {
  min-width: 0;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.attachment-list i {
  cursor: pointer;
  color: #e55353;
}
.side-card {
  padding-bottom: 12px;
}
.side-card dl {
  display: grid;
  grid-template-columns: 110px minmax(0, 1fr);
  gap: 10px;
  margin: 14px 16px;
  font-size: 12px;
}
.side-card dt {
  color: #758290;
}
.side-card dd {
  margin: 0;
  text-align: right;
}
.side-card > .el-button {
  margin-left: 16px;
}
.orange {
  color: #ec8d17 !important;
}
.history {
  padding-bottom: 13px;
}
.history-row {
  display: flex;
  gap: 9px;
  margin: 0 14px;
  padding: 9px 0;
  border-bottom: 1px solid #edf0f3;
}
.history-row > i {
  font-size: 17px;
}
.history-row b,
.history-row span {
  display: block;
}
.history-row b {
  font-size: 12px;
  font-weight: 500;
}
.history-row span {
  margin-top: 5px;
  color: #8a96a2;
  font-size: 11px;
}
.success {
  color: #12a35d;
}
.danger {
  color: #e44f4f;
}
.info {
  color: #64748b;
}
.empty {
  padding: 16px;
  text-align: center;
  color: #9aa6b2;
}
.fixed-actions {
  /* 让底栏沿内容区吸底，展开或收起侧栏时宽度由外壳同步。 */
  position: sticky;
  z-index: 9;
  bottom: 0;
  margin: auto -18px 0;
  min-height: 64px;
  padding: 8px 24px;
  gap: 12px;
  background: #fff;
  border-top: 1px solid #dfe5ea;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.fixed-actions > div {
  display: flex;
  max-width: 100%;
  flex-shrink: 0;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: flex-end;
}
.fixed-actions .el-button {
  margin-left: 0;
}
.fixed-actions p {
  min-width: 0;
  margin: 0;
  line-height: 1.5;
  font-size: 12px;
  color: #627184;
}
.fixed-actions i {
  margin-right: 8px;
}
@media (max-width: 1500px) {
  .task-meta {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
  }
  .progress-card {
    padding-inline: 18px;
  }
  .content-grid {
    grid-template-columns: minmax(0, 1fr) 280px;
  }
}
@media (max-width: 1180px) {
  .content-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .task-meta {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .fixed-actions {
    padding-inline: 14px;
  }
  .progress-step {
    min-width: 112px;
  }
}
.readonly-result__body {
  min-height: 220px;
  display: grid;
  place-items: center;
}
.readonly-result ::v-deep .el-result {
  padding: 18px 30px;
}
.readonly-result ::v-deep .el-result__icon svg {
  width: 52px;
  height: 52px;
}
.readonly-result ::v-deep .el-result__title p {
  font-size: 18px;
  color: #172535;
}
.snapshot-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0;
  margin: 0 12px 12px;
  border: 1px solid #e5e9ed;
  border-right: 0;
  border-bottom: 0;
}
.snapshot-grid > div {
  min-height: 66px;
  padding: 11px 13px;
  border-right: 1px solid #e5e9ed;
  border-bottom: 1px solid #e5e9ed;
}
.snapshot-grid span,
.snapshot-grid b {
  display: block;
}
.snapshot-grid span {
  margin-bottom: 7px;
  color: #788594;
  font-size: 12px;
}
.snapshot-grid b {
  font-size: 13px;
  line-height: 1.5;
  word-break: break-word;
}
.snapshot-grid .el-empty {
  grid-column: 1/-1;
  border-right: 1px solid #e5e9ed;
  border-bottom: 1px solid #e5e9ed;
}
@media (max-width: 1200px) {
  .snapshot-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 780px) {
  .form-fields,
  .snapshot-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .fixed-actions {
    justify-content: flex-end;
  }
  .fixed-actions p {
    display: none;
  }
}
/* 下拉菜单挂在 body，直接限定选项根节点，避免依赖页面祖先。 */
.approval-transfer-source.el-select-dropdown__item.selected {
  color: #008b4b;
}
</style>
