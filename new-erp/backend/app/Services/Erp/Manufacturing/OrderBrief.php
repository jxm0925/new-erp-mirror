<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Services\Erp\ErpUserProjectionService;
use Illuminate\Support\Facades\DB;

/**
 * 车间看的订单信息：销售员、客户、联系人电话、收货地址、订单备注、客户备注、物流要求、本行备注。
 * 都取订单现在的内容（销售改了马上能看到）；工单第一次读到时存一份快照，之后和快照不一样的字段标「销售已修改」。
 * 半成品工单、返工工单顺着总装工单找到订单。
 */
class OrderBrief
{
    private array $orders = [];
    private array $lines = [];
    private array $salespeople = [];
    private array $snapshots = [];
    private array $resolved = [];
    private array $noteChanges = [];

    /** 列表按本页订单批量取数，请求结束即释放缓存，销售变更在下一请求实时可见。 */
    public function preload(array $orderIds): void
    {
        $ids = array_values(array_diff(array_unique(array_filter(array_map('intval', $orderIds))), array_keys($this->orders)));
        if ($ids === []) return;
        foreach ($ids as $id) $this->orders[$id] = null;
        $orders = DB::table('erp_sales_orders')->whereIn('id', $ids)->get();
        foreach ($orders as $order) $this->orders[(int) $order->id] = $order;
        foreach (DB::table('erp_sales_order_lines')->whereIn('sales_order_id', $ids)->orderBy('sort_order')->orderBy('id')->get() as $line) {
            $this->lines[(int) $line->sales_order_id][(int) $line->id] = $line;
        }
        $this->salespeople += app(ErpUserProjectionService::class)->many($orders->pluck('sales_user_legacy_id')->filter()->all());
        foreach (\App\Models\Erp\OperationNote::query()->whereIn('sales_order_id', $ids)->where('note_source', 'sales')->where('is_modified', true)->orderBy('id')->get() as $note) {
            $this->noteChanges[(int) $note->sales_order_id][] = app(\App\Services\Erp\OperationNoteService::class)->presentNote($note);
        }
        foreach (MfgWorkOrder::query()->whereIn('sales_order_id', $ids)->whereNotNull('order_info_snapshot')->orderBy('id')
            ->get(['sales_order_id', 'sales_order_line_id', 'order_info_snapshot']) as $wo) {
            $this->snapshots[(int) $wo->sales_order_id][(int) $wo->sales_order_line_id] ??= $wo->order_info_snapshot;
        }
    }

    public function preloadWorkOrders(\Illuminate\Support\Collection $wos): void
    {
        $all = $wos->keyBy('id');
        $parents = [];
        $frontier = $all;
        for ($depth = 0; $depth < 6 && $frontier->isNotEmpty(); $depth++) {
            $unresolved = $frontier->filter(fn ($wo) => ! $wo->sales_order_id);
            if ($unresolved->isEmpty()) break;
            $links = MfgWorkOrderLink::query()->whereIn('child_work_order_id', $unresolved->keys())->pluck('parent_work_order_id', 'child_work_order_id');
            foreach ($unresolved as $wo) $parents[(int) $wo->id] = $links[$wo->id] ?? $wo->rework_of_work_order_id;
            $ids = array_values(array_diff(array_filter(array_values($parents)), $all->keys()->all()));
            $frontier = $ids === [] ? collect() : MfgWorkOrder::query()->whereIn('id', $ids)->get()->keyBy('id');
            $all = $all->union($frontier);
        }
        $legacyNumbers = $wos->filter(fn ($wo) => ! $wo->sales_order_id && $wo->sales_order_no)->pluck('sales_order_no')->unique()->all();
        $legacyIds = $legacyNumbers === [] ? collect() : DB::table('erp_sales_orders')->whereIn('sales_order_no', $legacyNumbers)->pluck('id', 'sales_order_no');
        foreach ($wos as $wo) {
            $cur = $wo;
            $result = [null, null];
            for ($depth = 0; $depth < 6 && $cur; $depth++) {
                if ($cur->sales_order_id) { $result = [(int) $cur->sales_order_id, $cur->sales_order_line_id ? (int) $cur->sales_order_line_id : null]; break; }
                $cur = $all->get($parents[(int) $cur->id] ?? 0);
            }
            if (! $result[0] && isset($legacyIds[$wo->sales_order_no])) $result = [(int) $legacyIds[$wo->sales_order_no], null];
            $this->resolved[(int) $wo->id] = $result;
        }
        $this->preload(array_column($this->resolved, 0));
    }

    /** 比对是否被修改的字段 => 页面叫法 */
    public const WATCHED = [
        'customer_name' => '客户', 'contact_name' => '联系人', 'contact_phone' => '联系电话', 'address' => '收货地址',
        'order_remark' => '订单备注', 'customer_remark' => '客户备注', 'logistics_requirement' => '物流要求', 'line_remark' => '本行备注',
        'required_delivery_date' => '要求交期', 'bom_options_text' => '配置选配',
    ];

    public function forWorkOrder(MfgWorkOrder $wo): ?array
    {
        [$orderId, $lineId] = $this->resolve($wo);
        if (! $orderId) return null;
        $info = $this->current($orderId, $lineId);
        if (! $info) return null;
        $snapshot = $wo->order_info_snapshot;
        if (! is_array($snapshot) || (int) ($snapshot['sales_order_id'] ?? 0) !== $orderId) {
            // 第一次读到（或老工单）：以现在的内容为准存一份，之后销售再改就能比出来。
            $snapshot = $this->watched($info) + ['sales_order_id' => $orderId, 'taken_at' => now()->toDateTimeString()];
            MfgWorkOrder::query()->whereKey($wo->id)->update(['order_info_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
            $wo->setAttribute('order_info_snapshot', $snapshot);
            if ($wo->sales_order_id) $this->snapshots[$orderId][(int) $lineId] ??= $snapshot;
        }
        return $info + ['changed' => $this->changes($snapshot, $info), 'snapshot_at' => $snapshot['taken_at'] ?? null];
    }

    /** 发货单与订单进度：按订单取实时信息；若该订单已有工单快照则复用最早快照比对销售变更。 */
    public function forSalesOrder(int $orderId, ?int $lineId = null, ?array $visibleLineIds = null): ?array
    {
        $info = $this->current($orderId, $lineId);
        if (! $info) return null;
        $snapshots = $this->snapshots[$orderId] ?? [];
        // 整单客户、地址等仍对比最早快照。行备注和选配只能和同一商品行的快照比。
        $snapshot = $lineId ? ($snapshots[$lineId] ?? null) : (reset($snapshots) ?: null);
        $changed = $this->changes($snapshot, $info, $lineId === null);
        if ($lineId === null) {
            $lines = array_filter($this->lines[$orderId] ?? [], fn ($line) => $line->line_status !== 'removed');
            if ($visibleLineIds !== null) $lines = array_intersect_key($lines, array_flip($visibleLineIds));
            $before = $after = [];
            foreach ($lines as $id => $line) {
                $config = BomOptionDisplay::forLine($line);
                // 合包/多商品不能把首行的配置套给整单，商品明细各自展示。
                if ($config['bom_option_items']) {
                    $info = count($lines) === 1 ? $config + $info
                        : ['electric' => null, 'need_pump' => null, 'pump_label' => null, 'config_summary' => null] + $info;
                }
                $old = $snapshots[$id] ?? null;
                if (! is_array($old) || (int) ($old['sales_order_id'] ?? 0) !== $orderId || ! array_key_exists('bom_options_text', $old)) continue;
                $previous = trim((string) $old['bom_options_text']);
                $current = (string) $config['bom_options_text'];
                if ($previous === $current) continue;
                $prefix = count($lines) === 1 ? '' : '第'.($line->line_no ?: $id).'行 ';
                $before[] = $prefix.($previous !== '' ? $previous : '（空）');
                $after[] = $prefix.($current !== '' ? $current : '（空）');
            }
            if ($before) $changed[] = ['field' => 'bom_options_text', 'label' => self::WATCHED['bom_options_text'],
                'before' => implode('；', $before), 'after' => implode('；', $after)];
        }
        return $info + ['changed' => $changed, 'snapshot_at' => $snapshot['taken_at'] ?? null];
    }

    private function changes(mixed $snapshot, array $info, bool $orderOnly = false): array
    {
        if (! is_array($snapshot) || (int) ($snapshot['sales_order_id'] ?? 0) !== $info['sales_order_id']) return [];
        $changed = [];
        foreach (self::WATCHED as $key => $label) {
            if ($orderOnly && in_array($key, ['line_remark', 'bom_options_text'], true)) continue;
            // 旧快照没有选配基准，不能把第一次展示当作销售改过。新快照显式存 null 仍可检测首次选配。
            if ($key === 'bom_options_text' && ! array_key_exists($key, $snapshot)) continue;
            $before = trim((string) ($snapshot[$key] ?? ''));
            $after = trim((string) ($info[$key] ?? ''));
            if ($before !== $after) {
                $changed[] = ['field' => $key, 'label' => $label, 'before' => $before !== '' ? $before : '（空）', 'after' => $after !== '' ? $after : '（空）'];
            }
        }
        return $changed;
    }

    /** @return array{0: ?int, 1: ?int} [订单 ID, 订单行 ID] */
    public function resolve(MfgWorkOrder $wo): array
    {
        if (! isset($this->resolved[(int) $wo->id])) $this->preloadWorkOrders(collect([$wo]));
        return $this->resolved[(int) $wo->id];
    }

    private function current(int $orderId, ?int $lineId): ?array
    {
        $this->preload([$orderId]);
        $o = $this->orders[$orderId] ?? null;
        if (! $o) return null;
        $line = $lineId ? ($this->lines[$orderId][$lineId] ?? null) : null;
        $sales = $this->salespeople[$o->sales_user_legacy_id] ?? null;
        $text = fn ($v) => ($v = trim((string) $v)) !== '' ? $v : null;
        $electric = ($line ? $text($line->electric ?? null) : null) ?? $text($o->electric ?? null);
        $hasLinePump = $line && $line->need_pump !== null;
        $needPump = $hasLinePump ? (bool) $line->need_pump : (bool) ($o->need_pump ?? false);
        $pumpLabel = BomOptionDisplay::pumpLabel($hasLinePump || $needPump ? $needPump : null);
        $config = BomOptionDisplay::forLine($line);
        $due = $o->required_delivery_date ? substr((string) $o->required_delivery_date, 0, 10) : null;
        $delayDate = $o->delay_date ? substr((string) $o->delay_date, 0, 10) : null;
        $isDelay = (bool) (($o->is_delay ?? false) || ($o->delay ?? false));
        $effectiveDue = ($isDelay && $delayDate) ? $delayDate : $due;
        $daysDiff = $effectiveDue ? (int) now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($effectiveDue)->startOfDay(), false) : null;
        $fundingStatus = (string) ($o->shipment_funding_status ?? 'blocked');
        $fundingReady = $fundingStatus === 'passed';

        return [
            'sales_order_id' => (int) $o->id, 'sales_order_no' => $o->sales_order_no,
            'platform_name' => $text($o->sales_channel_name_snapshot ?? null) ?? $text($o->platform ?? null),
            'salesperson_name' => $sales['display_name'] ?? null,
            'customer_name' => $text($o->customer_name_snapshot ?? null) ?? $text($o->customer_name),
            'contact_name' => $text($o->contact_name_snapshot ?? null) ?? $text($o->contact_name),
            'contact_phone' => $text($o->contact_phone_snapshot ?? null) ?? $text($o->contact_phone) ?? $text($o->customer_phone ?? null),
            'address' => $text($o->full_address) ?? $text($o->address),
            'order_remark' => $text($o->order_remark) ?? $text($o->remark),
            'customer_remark' => $text($o->customer_remark),
            'logistics_requirement' => $text($o->logistics_requirement),
            'required_delivery_date' => $due,
            'due_short' => $due ? substr($due, 5) : null,
            'due_left_text' => $daysDiff === null ? null : ($daysDiff < 0 ? '已超期 '.abs($daysDiff).' 天' : ($daysDiff === 0 ? '今天到期' : "还剩 {$daysDiff} 天")),
            'is_overdue' => $daysDiff !== null && $daysDiff < 0,
            'priority' => (int) ($o->priority ?? 3),
            'is_urgent' => (bool) (($o->is_urgent ?? false) || ($o->quickly ?? false) || ((int) ($o->priority ?? 3) <= 2)),
            'is_delay' => $isDelay,
            'delay_date' => $delayDate,
            'delay_short' => $delayDate ? substr($delayDate, 5) : null,
            'is_customized' => (bool) (($line && ($line->is_customized ?? false)) || ($o->is_customized ?? false)),
            'is_special_customized' => (bool) (($line && ($line->is_special_customized ?? false)) || ($o->is_special_customized ?? false)),
            'electric' => $electric,
            'need_pump' => $needPump,
            'pump_label' => $pumpLabel,
            'bom_option_items' => $config['bom_option_items'],
            'bom_options_text' => $config['bom_options_text'],
            'config_summary' => $config['bom_options_text'] ?? (implode(' · ', array_filter([$electric, $pumpLabel])) ?: $text($line?->sku_name)),
            'shipment_funding_status' => $fundingStatus,
            'operation_note_changes' => array_values(array_filter($this->noteChanges[$orderId] ?? [], fn ($note) => ! $lineId || (int) ($note['sales_order_line_id'] ?? 0) === $lineId)),
            'funding_ready' => $fundingReady,
            'funding_label' => $fundingReady ? ($o->payment_status === 'paid' ? '款已收齐' : '已放行') : '待放行',
            'line_no' => $line && $line->line_no !== null ? (int) $line->line_no : null,
            'line_remark' => $line ? $text($line->remark) : null,
        ];
    }

    private function watched(array $info): array
    {
        return array_intersect_key($info, self::WATCHED);
    }
}
