<?php

return [
    'work_order_technical_attachment_disk' => env('ERP_TECHNICAL_ATTACHMENT_DISK', 'oss'),
    'work_order_drawing_disk' => env('ERP_WORK_ORDER_DRAWING_DISK', 'oss'),
    'production_media_disk' => env('ERP_PRODUCTION_MEDIA_DISK', 'oss'),
    'crm_attachment_disk' => env('ERP_CRM_ATTACHMENT_DISK', 'oss'),
    'purchase_attachment_disk' => env('ERP_PURCHASE_ATTACHMENT_DISK', 'oss'),
    'finance_attachment_disk' => env('ERP_FINANCE_ATTACHMENT_DISK', 'oss'),
    'approval_attachment_disk' => env('ERP_APPROVAL_ATTACHMENT_DISK', 'oss'),
    'sales_order_attachment_disk' => env('ERP_ORDER_ATTACHMENT_DISK', 'oss'),
    // 总装完工、订单马上发货时自动记入的“成品待发区”库位编码；不配则找名称含“待发区”的库位。
    'ship_staging_location_code' => env('ERP_SHIP_STAGING_LOCATION', ''),
    'sales_order_attachment_prefix' => trim((string) env('ERP_ORDER_ATTACHMENT_PREFIX', ''), " \t\n\r/") ?: 'erp/sales-order',
];
