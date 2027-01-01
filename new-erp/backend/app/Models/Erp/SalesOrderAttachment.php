<?php

namespace App\Models\Erp;

class SalesOrderAttachment extends MasterModel
{
    protected $table = 'erp_sales_order_attachments';

    // 草稿保存会直接序列化附件关联。历史公有盘路径也只能由服务端读取，客户端按附件 ID 鉴权取件。
    protected $hidden = ['metadata', 'stored_name', 'storage_disk', 'storage_path', 'url', 'file_hash', 'draft_token'];

    protected $casts = [
        'uploaded_at' => 'datetime',
        'deleted_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function order() { return $this->belongsTo(SalesOrder::class, 'sales_order_id'); }
    public function line() { return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id'); }
}
