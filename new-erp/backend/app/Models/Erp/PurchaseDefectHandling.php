<?php

namespace App\Models\Erp;

use Illuminate\Database\Eloquent\Builder;

class PurchaseDefectHandling extends PurchaseBaseModel
{
    protected $table = 'erp_purchase_defect_handlings';

    public const APPROVAL_STEPS = ['concession_pending_approval', 'scrap_pending_approval'];

    protected $casts = [
        'handled_at' => 'datetime',
        'started_at' => 'datetime',
        'approved_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    // 退供应商的审核在采购退货单中进行，报废审批后的实物确认也不属于待审批。
    public function scopePendingApproval(Builder $query): Builder
    {
        return $query->where('handling_status', 'processing')->whereIn('current_step', self::APPROVAL_STEPS);
    }

    public function receipt() { return $this->belongsTo(PurchaseReceipt::class, 'receipt_id'); }
    public function receiptItem() { return $this->belongsTo(PurchaseReceiptItem::class, 'receipt_item_id'); }
    public function item() { return $this->belongsTo(Item::class); }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function replacementReceipt() { return $this->belongsTo(PurchaseReceipt::class, 'replacement_receipt_id'); }
    public function exchangeOrder() { return $this->hasOne(PurchaseExchangeOrder::class, 'defect_handling_id'); }
    public function logs() { return $this->hasMany(PurchaseDefectHandlingLog::class, 'handling_id')->latest('id'); }
}
