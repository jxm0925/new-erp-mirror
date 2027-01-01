<?php

// 编号设置、初始化补缺和运行时兜底共用这一份目录。第三项为流水位数，省略时为 5 位。
$daily = [
    'sales_order' => ['销售订单', 'JT'],
    'sales_quotation' => ['销售报价', 'SQ'],
    'shipment' => ['发货单', 'SH'],
    'sales_shipment' => ['销售发货单', 'SHP'],
    'shipment_dispatch' => ['发运单', 'SD'],
    'shipment_rework' => ['发货返修单', 'SRW'],
    'sales_return' => ['销售退货单', 'SR'],
    'sales_return_receipt' => ['销售退货到货单', 'SRR'],
    'aftersales_case' => ['售后单', 'AS'],
    'aftersales_reship' => ['售后补发单', 'ASD'],
    'sales_order_change' => ['订单变更单', 'SOC'],
    'sales_order_candidate' => ['销售订单变更候选单', 'SOC'],

    'purchase_request' => ['采购需求', 'PRQ'],
    'purchase_plan' => ['采购计划', 'PPL'],
    'purchase_order' => ['采购订单', 'POD'],
    'purchase_inquiry' => ['采购询价', 'PIQ'],
    'supplier_quotation' => ['供应商报价记录', 'SQR'],
    'purchase_receipt' => ['采购到货单', 'PRC'],
    'purchase_stock_in' => ['采购入库单', 'PSI'],
    'purchase_return' => ['采购退货单', 'PRT'],
    'purchase_exchange_order' => ['采购换货单', 'PEX'],
    'purchase_defect_handling' => ['不合格品处置单', 'PDH'],
    'purchase_defect_exchange' => ['不合格品换货单', 'PEX'],
    'purchase_defect_concession' => ['让步接收单', 'PDC'],
    'purchase_defect_repair' => ['不合格品返修单', 'PRR'],
    'purchase_defect_scrap' => ['不合格品报废单', 'PSC'],

    'inventory_in' => ['入库单', 'IN'],
    'inventory_out' => ['出库单', 'OUT'],
    'inventory_transfer' => ['调拨单', 'TR'],
    'inventory_count' => ['盘点单', 'IC'],
    'inventory_stocktake' => ['库存盘点单', 'PD'],
    'inventory_adjustment' => ['库存调整单', 'IA'],
    'inventory_reservation' => ['库存占用单', 'IR'],
    'inventory_batch' => ['库存批次', 'BAT'],
    'inventory_transaction' => ['库存流水', 'ITX'],
    'inventory_quality_event' => ['库存质量事件', 'IQE'],
    'material_lot' => ['物料批次', 'ML'],
    'material_movement' => ['实物变动记录', 'MM'],
    'material_physical' => ['物料实物', 'TUBE'],
    'material_physical_transfer' => ['实物调拨单', 'MPT'],
    'material_disposal' => ['物料处置单', 'MD'],

    'production_requirement' => ['生产需求', 'PD'],
    'production_plan' => ['生产计划', 'PP'],
    'trial_order' => ['试制单', 'TO'],
    'work_order' => ['生产工单', 'WO'],
    'stock_prebuild' => ['备货来源号', 'SPB'],
    'operation_task' => ['工序任务', 'OT'],
    'material_issue' => ['领料单', 'MI'],
    'material_return' => ['生产退料单', 'MRT'],
    'material_delivery' => ['生产配料单', 'MDL'],
    'material_replenishment' => ['补料单', 'RP'],
    'work_report' => ['报工单', 'WR'],
    'production_stock_in' => ['完工入库单', 'PS'],
    'mfg_cutting_batch' => ['下料批次', 'MCB'],
    'mfg_cutting_run' => ['下料作业单', 'MCR'],
    'mfg_receipt' => ['生产入库单', 'MR'],

    'finance_account' => ['资金账户', 'FAC'],
    'finance_receipt' => ['收款单', 'FR'],
    'finance_payment' => ['付款单', 'FP'],
    'finance_invoice' => ['发票记录', 'FI'],
    'sales_invoice_request' => ['开票申请', 'KP'],
    'finance_transfer' => ['资金转账/换汇单', 'FT'],
    'finance_platform_fee' => ['平台手续费单', 'FF'],
    'payment_request' => ['付款申请', 'FK', 4],

    'approval_task' => ['审批任务单', 'RW'],
    'approval_form_submission' => ['审批表单提交单', 'AF'],
    'business_line' => ['业务线编码', 'BL'],
    'unit' => ['计量单位编码', 'UNIT'],
    'technical_drawing' => ['技术图纸', 'TZ'],
    'bom' => ['BOM编号', 'BOM'],
    'routing' => ['工艺路线编号', 'RT'],
    'operation' => ['工序编码', 'OP'],
];

$permanent = [
    'customer' => ['客户编码', 'CUST', 6],
    'supplier' => ['供应商编码', 'SUP', 6],
    'product' => ['商品编码', 'PROD', 6],
    'sku' => ['SKU编码', 'SKU', 8],
    'item' => ['物料编码', 'ITEM', 8],
    'item_category' => ['物料分类编号规则', 'IC', 6],
    'work_center' => ['工作中心编码', 'WC', 6],
    'warehouse' => ['仓库编码', 'WH', 5],
    'location' => ['库位编码', 'LOC', 6],
];

// 业务类型名称与管理员可编辑的规则名称分开，保留既有页面中文口径。
$labels = [
    'customer' => '客户', 'supplier' => '供应商', 'product' => '产品', 'sku' => '规格 SKU',
    'item' => '物料', 'item_category' => '物料分类', 'bom' => '物料清单', 'routing' => '工艺路线',
    'work_center' => '工作中心', 'operation' => '工序', 'warehouse' => '仓库', 'location' => '库位',
    'material_return' => '退料单', 'finance_transfer' => '资金转账与换汇',
];
$rules = $types = $lengths = [];
foreach ($daily + $permanent as $type => $definition) {
    [$name, $prefix] = $definition;
    $types[$type] = $labels[$type] ?? $name;
    $lengths[$type] = $definition[2] ?? 5;
    $rules[$type] = [
        'name' => $name,
        'prefix' => $prefix,
        'date_format' => isset($daily[$type]) ? 'Ymd' : '',
        'sequence_length' => $lengths[$type],
        'reset_cycle' => isset($daily[$type]) ? 'daily' : 'none',
    ];
}

return [
    'business_types' => $types,
    'default_rules' => $rules,
    'default_sequence_lengths' => $lengths,
    'legacy_rule_names' => ['product' => 'Product编码', 'item' => 'Item编码', 'item_category' => 'Item类目编号规则'],
    // 板材和管材共用流水，保持按实物种类选择前缀。管理员另设前缀后按新规则统一生成。
    'prefix_variants' => ['material_physical' => ['TUBE', 'PLATE']],
];
