<?php

namespace App\Models\Erp;

class SalesOrderFulfillment extends MasterModel
{
    protected $table = 'erp_sales_order_fulfillments';

    protected $casts = [
        'match_snapshot' => 'array',
        'sales_qty' => 'decimal:8',
        'fulfillment_factor_snapshot' => 'decimal:8',
        'item_base_qty' => 'decimal:8',
    ];

    /** 销售接口和订单变更版本不公开内部计酬计划。工单仍直接读取未经裁剪的 match_snapshot。 */
    public function toArray(): array
    {
        $data = parent::toArray();
        if (isset($data['match_snapshot']['production_bom'])) {
            $this->hideRoutingPlan($data['match_snapshot']['production_bom']);
        }
        return $data;
    }

    private function hideRoutingPlan(array &$bom): void
    {
        unset($bom['routing_plan']);
        foreach (array_keys($bom['items'] ?? []) as $key) {
            if (isset($bom['items'][$key]['child_bom_snapshot'])) $this->hideRoutingPlan($bom['items'][$key]['child_bom_snapshot']);
        }
        foreach (array_keys($bom['sales_confirmation']['removed_items'] ?? []) as $key) {
            if (isset($bom['sales_confirmation']['removed_items'][$key]['child_bom_snapshot'])) {
                $this->hideRoutingPlan($bom['sales_confirmation']['removed_items'][$key]['child_bom_snapshot']);
            }
        }
    }

    public function order() { return $this->belongsTo(SalesOrder::class, 'sales_order_id'); }
    public function line() { return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id'); }
    public function item() { return $this->belongsTo(Item::class); }
    public function warehouse() { return $this->belongsTo(Warehouse::class); }
    public function location() { return $this->belongsTo(Location::class); }
}
