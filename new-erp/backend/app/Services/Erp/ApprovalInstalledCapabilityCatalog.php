<?php

namespace App\Services\Erp;

use App\Services\Erp\ApprovalActions\CompleteApplicationAction;
use App\Services\Erp\ApprovalActions\BomAction;
use App\Services\Erp\ApprovalActions\PaymentRequestAction;
use App\Services\Erp\ApprovalActions\PurchaseDefectAction;
use App\Services\Erp\ApprovalActions\SalesOrderChangeAction;
use App\Services\Erp\ApprovalActions\UpdateRegisteredFieldsAction;

/**
 * Code-installed approval capabilities.
 *
 * The approval designer may register database metadata from the browser, but it
 * must never accept an arbitrary PHP handler class from the browser. Business
 * side effects stay in this explicit allow-list and are only bound when the
 * matching adapter is selected on the registration page.
 */
class ApprovalInstalledCapabilityCatalog
{
    public function forTable(string $table): ?array
    {
        return collect($this->adapters())->firstWhere('source_table', $table);
    }

    public function adapters(): array
    {
        return [[
            'key' => 'sales_order_change',
            'label' => '销售订单变更业务适配器',
            'version' => 'v1.0',
            'source_table' => 'erp_sales_order_change_candidates',
            'defaults' => [
                'object_code' => 'SALES_ORDER_CHANGE',
                'object_name' => '销售订单变更候选版本',
                'business_module' => '销售管理',
                'primary_key' => 'id',
                'route_pattern' => '/sales/orders/{sales_order_id}/detail',
                'event_code' => 'submit_change',
                'event_name' => '提交销售订单变更审核',
                'manual_start_allowed' => false,
                'event_trigger_allowed' => true,
            ],
            'field_labels' => [
                'id' => '记录ID',
                'candidate_no' => '候选版本号',
                'sales_order_id' => '销售订单ID',
                'base_version' => '原版本',
                'candidate_version' => '候选版本',
                'candidate_status' => '候选状态',
                'submitted_by' => '提交人',
                'submitted_at' => '提交时间',
                'change_reason' => '变更原因',
                'structured_diffs' => '结构化差异',
                'impact_summary' => '影响摘要',
                'approval_requirements' => '审核要求',
                'approval_reasons' => '审核原因快照',
                'production_impact' => '生产影响',
                'activated_by' => '生效操作人',
                'activated_at' => '生效时间',
                'conflict_reason' => '冲突原因',
                'created_at' => '创建时间',
                'updated_at' => '更新时间',
            ],
            'field_defaults' => [
                'id' => ['display_enabled' => false, 'reference_enabled' => true],
                'candidate_no' => ['condition_enabled' => true, 'display_enabled' => true, 'search_enabled' => true],
                'sales_order_id' => ['condition_enabled' => true, 'display_enabled' => true, 'reference_enabled' => true],
                'candidate_version' => ['condition_enabled' => true, 'display_enabled' => true],
                'candidate_status' => ['condition_enabled' => true, 'display_enabled' => true],
                'submitted_by' => ['condition_enabled' => true, 'display_enabled' => true, 'reference_enabled' => true],
                'submitted_at' => ['condition_enabled' => true, 'display_enabled' => true],
                'change_reason' => ['condition_enabled' => true, 'display_enabled' => true],
                'impact_summary' => ['condition_enabled' => true, 'display_enabled' => true],
                'approval_requirements' => ['condition_enabled' => true, 'display_enabled' => true],
                'approval_reasons' => ['condition_enabled' => false, 'display_enabled' => true],
                'production_impact' => ['condition_enabled' => true, 'display_enabled' => true],
            ],
            'actions' => [[
                'action_code' => 'sales_order_change.decide',
                'action_name' => '执行销售订单变更节点决策',
                'result_event' => 'node_decision',
                'handler_class' => SalesOrderChangeAction::class,
            ]],
        ], [
            'key' => 'bom', 'label' => 'BOM 生效业务适配器', 'version' => 'v1.0', 'source_table' => 'erp_boms',
            'defaults' => [
                'object_code' => 'BOM', 'object_name' => '物料清单(BOM)', 'business_module' => '生产基础配置', 'primary_key' => 'id',
                'route_pattern' => '/bom/{id}/detail', 'event_code' => 'submit_approval', 'event_name' => '提交 BOM 生效审批',
                'manual_start_allowed' => false, 'event_trigger_allowed' => true,
            ],
            'field_labels' => [
                'id' => '记录编号', 'bom_no' => 'BOM 编码', 'bom_name' => '方案名称', 'product_id' => '归属商品', 'sku_id' => '关联 SKU',
                'output_item_id' => '产出物料', 'routing_id' => '工艺路线', 'bom_type' => '方案类型', 'version' => '版本',
                'is_default' => '默认版本', 'status' => '启用状态', 'audit_status' => '审核状态', 'submitted_at' => '提交时间',
                'effective_date' => '生效日期', 'expire_date' => '失效日期', 'created_by' => '创建人', 'remark' => '备注',
            ],
            'field_defaults' => [
                'id' => ['reference_enabled' => true],
                'bom_no' => ['condition_enabled' => true, 'display_enabled' => true, 'search_enabled' => true],
                'bom_name' => ['condition_enabled' => true, 'display_enabled' => true, 'search_enabled' => true],
                'output_item_id' => ['condition_enabled' => true, 'display_enabled' => true, 'reference_enabled' => true],
                'version' => ['condition_enabled' => true, 'display_enabled' => true],
                'status' => ['condition_enabled' => true, 'display_enabled' => true],
                'audit_status' => ['condition_enabled' => true, 'display_enabled' => true],
                'created_by' => ['condition_enabled' => true, 'reference_enabled' => true],
                'remark' => ['display_enabled' => true, 'approval_writable' => true],
            ],
            'actions' => [
                ['action_code' => 'bom.approve', 'action_name' => '审批通过后生效 BOM 并按提交选择设为默认', 'result_event' => 'approved', 'handler_class' => BomAction::class],
                ['action_code' => 'bom.reject', 'action_name' => '驳回 BOM 生效申请并返回草稿', 'result_event' => 'rejected', 'handler_class' => BomAction::class],
            ],
        ], [
            'key' => 'purchase_defect_handling', 'label' => '采购不合格品处置业务适配器', 'version' => 'v1.0',
            'source_table' => 'erp_purchase_defect_handlings',
            'assigned_progress_read' => true,
            'defaults' => [
                'object_code' => 'PURCHASE_DEFECT_HANDLING', 'object_name' => '采购不合格品处置',
                'business_module' => '采购管理', 'primary_key' => 'id',
                'route_pattern' => '/purchase/defects?handling_id={id}', 'view_permission_code' => 'purchase.quality.view',
                // created_by 保存显示名，不能按唯一登录名派单。
                'owner_column' => null, 'owner_column_type' => null, 'department_column' => null,
                'event_code' => 'submit_approval', 'event_name' => '提交不合格品处置审批',
                'manual_start_allowed' => false, 'event_trigger_allowed' => true, 'source_submit_only' => true,
            ],
            'field_labels' => [
                'id' => '记录编号', 'handling_no' => '处置单号', 'receipt_id' => '到货单ID', 'receipt_item_id' => '到货明细ID',
                'item_id' => '物料ID', 'supplier_id' => '供应商ID', 'handling_method' => '处置方式', 'handling_qty' => '处置数量',
                'amount_excl_tax' => '未税金额', 'tax_amount' => '税额', 'amount_incl_tax' => '含税金额',
                'settlement_effect_type' => '结算影响类型', 'finance_fact_status' => '财务事实状态',
                'handling_status' => '处置状态', 'current_step' => '当前步骤', 'business_doc_type' => '关联单据类型',
                'business_doc_no' => '关联单号', 'replacement_receipt_id' => '换货到货单ID', 'defect_reason' => '不合格原因',
                'defect_description' => '不合格描述', 'responsible_party' => '责任方', 'remark' => '备注',
                'result_description' => '处理结果', 'created_by' => '创建人', 'updated_by' => '更新人',
                'handled_at' => '处理时间', 'started_at' => '开始时间', 'approved_at' => '批准时间',
                'completed_at' => '完成时间', 'created_at' => '创建时间', 'updated_at' => '更新时间',
            ],
            'field_defaults' => $this->submissionFields(
                ['handling_no', 'handling_method', 'handling_qty', 'handling_status', 'current_step', 'receipt_id',
                    'receipt_item_id', 'item_id', 'supplier_id', 'amount_excl_tax', 'tax_amount', 'amount_incl_tax',
                    'defect_reason', 'responsible_party', 'created_at'],
                ['created_by', 'defect_description', 'remark'],
                ['handling_no', 'defect_reason', 'created_by'],
            ),
            'actions' => [
                ['action_code' => 'purchase_defect.approve', 'action_name' => '批准让步接收或报废', 'result_event' => 'approved', 'handler_class' => PurchaseDefectAction::class],
                ['action_code' => 'purchase_defect.reject', 'action_name' => '驳回不合格品处置并释放数量', 'result_event' => 'rejected', 'handler_class' => PurchaseDefectAction::class],
            ],
        ], [
            'key' => 'payment_request', 'label' => '付款申请业务适配器', 'version' => 'v1.0',
            'source_table' => 'erp_payment_requests',
            'assigned_progress_read' => true,
            'defaults' => [
                'object_code' => 'PAYMENT_REQUEST', 'object_name' => '付款申请', 'business_module' => '财务管理',
                'primary_key' => 'id', 'route_pattern' => '/finance/payment-requests?request_id={id}',
                'view_permission_code' => 'finance.payment_request.view',
                'owner_column' => 'applicant_id', 'owner_column_type' => 'user_id', 'department_column' => null,
                'event_code' => 'submit_approval', 'event_name' => '提交付款申请审批',
                'manual_start_allowed' => false, 'event_trigger_allowed' => true, 'source_submit_only' => true,
            ],
            'field_labels' => [
                'id' => '记录编号', 'request_no' => '付款申请单号', 'source_type' => '申请来源',
                'dingtalk_instance_id' => '钉钉实例ID', 'dingtalk_business_id' => '钉钉审批单号',
                'dingtalk_process_code' => '钉钉模板编码', 'dingtalk_template_name' => '钉钉模板名称',
                'channel' => '付款渠道', 'platform_name' => '平台名称', 'title' => '付款事项', 'expense_category' => '费用大类',
                'payment_entity' => '付款主体', 'invoice_entity' => '发票抬头', 'invoice_type' => '开票需求',
                'invoice_status' => '开票状态', 'invoice_no' => '发票号', 'invoice_remark' => '发票备注',
                'invoice_updated_by' => '发票更新人', 'invoice_updated_at' => '发票更新时间',
                'amount' => '申请金额', 'paid_amount' => '实付金额', 'refunded_amount' => '已退款金额', 'currency' => '币种',
                'status' => '申请状态', 'is_urgent' => '是否加急', 'urgent_deadline' => '最晚付款时间', 'urgent_reason' => '加急原因',
                'need_receipt' => '是否需要回执', 'related_type' => '关联业务类型', 'related_id' => '关联业务ID',
                'related_label' => '关联业务', 'payload_json' => '付款渠道明细', 'duplicate_fingerprint' => '查重标识',
                'applicant_id' => '申请人ID', 'applicant_name' => '申请人', 'department_name' => '申请部门',
                'pay_account_id' => '付款账户ID', 'pay_account_name' => '付款账户', 'paid_by' => '付款人ID',
                'paid_by_name' => '付款人', 'paid_at' => '付款时间', 'pay_remark' => '付款备注', 'return_reason' => '退回原因',
                'reject_reason' => '驳回原因', 'rejected_by' => '驳回人ID', 'rejected_by_name' => '驳回人',
                'rejected_at' => '驳回时间', 'withdrawn_at' => '撤回时间', 'lock_version' => '单据版本',
                'created_at' => '申请时间', 'updated_at' => '更新时间',
            ],
            // 付款口令、短链、收款账号和支付后的备注不进入审批上下文。
            'field_defaults' => $this->submissionFields(
                ['request_no', 'title', 'amount', 'currency', 'status', 'source_type', 'channel', 'platform_name',
                    'expense_category', 'payment_entity', 'invoice_entity', 'invoice_type', 'is_urgent', 'urgent_deadline',
                    'need_receipt', 'related_type', 'related_label', 'applicant_id', 'applicant_name', 'department_name', 'created_at'],
                ['urgent_reason'],
                ['request_no', 'title', 'applicant_name', 'related_label'],
                ['applicant_id'],
            ),
            'actions' => [
                ['action_code' => 'payment_request.approve', 'action_name' => '批准付款申请并转待付款', 'result_event' => 'approved', 'handler_class' => PaymentRequestAction::class],
                ['action_code' => 'payment_request.reject', 'action_name' => '驳回付款申请', 'result_event' => 'rejected', 'handler_class' => PaymentRequestAction::class],
            ],
        ]];
    }

    private function submissionFields(array $conditions, array $displayOnly, array $search, array $references = []): array
    {
        $fields = [];
        foreach (array_merge($conditions, $displayOnly) as $field) {
            $fields[$field] = [
                'condition_enabled' => in_array($field, $conditions, true),
                'display_enabled' => true,
                'search_enabled' => in_array($field, $search, true),
                'reference_enabled' => in_array($field, $references, true),
            ];
        }
        return $fields;
    }

    public function globalActions(): array
    {
        return [
            [
                'action_code' => 'generic.approve.update_fields', 'action_name' => '审核通过后更新业务字段',
                'result_event' => 'approved', 'handler_class' => UpdateRegisteredFieldsAction::class,
            ],
            [
                'action_code' => 'generic.reject.update_fields', 'action_name' => '审核驳回后更新业务字段',
                'result_event' => 'rejected', 'handler_class' => UpdateRegisteredFieldsAction::class,
            ],
            [
                'action_code' => 'approval.complete',
                'action_name' => '完成审核并保留申请结果',
                'result_event' => 'approved',
                'handler_class' => CompleteApplicationAction::class,
            ],
            [
                'action_code' => 'approval.reject',
                'action_name' => '驳回申请并保留审核记录',
                'result_event' => 'rejected',
                'handler_class' => CompleteApplicationAction::class,
            ],
        ];
    }
}
