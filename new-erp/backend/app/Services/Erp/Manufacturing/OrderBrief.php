<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\SalesOrderChange;
use App\Models\Erp\SalesOrderChangeCandidate;
use App\Services\Erp\ErpUserProjectionService;
use App\Services\Erp\SalesOrderFundingGateService;
use App\Services\Erp\SalesOrderPriorityService;
use Illuminate\Support\Facades\DB;

/**
 * 车间看的订单信息：销售员、客户、联系人电话、收货地址、订单备注、客户备注、物流要求、本行备注。
 * 取实时要求，按生效记录展示历次变更，未记录的差异由开单快照补充。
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
    private array $pendingChanges = [];
    private array $appliedChanges = [];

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
        $this->preloadPendingChanges($ids);
        $this->preloadAppliedChanges($ids);
    }

    private function preloadAppliedChanges(array $ids): void
    {
        $changes = SalesOrderChange::query()->whereIn('sales_order_id', $ids)->where('change_status', 'applied')
            ->orderBy('applied_at')->orderBy('id')
            ->get(['id', 'sales_order_id', 'change_no', 'applied_at', 'operator', 'structured_diffs']);
        $carrierIds = [];
        foreach ($changes as $change) {
            foreach ((array) $change->structured_diffs as $diff) {
                if (! in_array($diff['semantic_key'] ?? null, ['carrier_id', 'default_carrier_id'], true)) continue;
                foreach (['before', 'after'] as $side) {
                    if (is_numeric($diff[$side] ?? null) && $diff[$side] > 0) $carrierIds[(int) $diff[$side]] = true;
                }
            }
        }
        $carriers = $carrierIds ? DB::table('erp_sales_order_deliveries')->whereIn('legacy_id', array_keys($carrierIds))
            ->pluck('name', 'legacy_id')->all() : [];
        foreach ($changes as $change) {
            $id = (int) $change->sales_order_id;
            foreach (WorkshopOrderChangeDisplay::items($change, $this->lines[$id] ?? [], $carriers) as $item) {
                $this->appliedChanges[$id][] = $item;
            }
        }
    }

    private function preloadPendingChanges(array $ids): void
    {
        $latestIds = SalesOrderChangeCandidate::query()->whereIn('sales_order_id', $ids)
            ->where('candidate_status', 'PENDING_APPROVAL')->groupBy('sales_order_id')->selectRaw('MAX(id)');
        $candidates = SalesOrderChangeCandidate::query()->whereIn('id', $latestIds)->get([
            'id', 'sales_order_id', 'candidate_no', 'submitted_by', 'submitted_at', 'structured_diffs', 'production_impact',
        ]);
        foreach ($candidates as $candidate) {
            $items = [];
            foreach ((array) $candidate->structured_diffs as $diff) {
                $key = $diff['semantic_key'] ?? null;
                if (! is_string($key) || $key === '') continue;
                $types = (array) ($diff['impact_types'] ?? []);
                $production = in_array('PRODUCTION', $types, true);
                $label = $this->pendingChangeLabel($key, $production, in_array('FULFILLMENT', $types, true));
                if ($label === null) continue;
                $items[] = [
                    'label' => $label, 'production' => $production, 'added' => $key === 'line_added',
                    'header' => ($diff['scope'] ?? null) === 'header', 'line_id' => (int) ($diff['line_id'] ?? 0),
                ];
            }
            if (! $items) continue;
            $this->pendingChanges[(int) $candidate->sales_order_id] = [
                'meta' => [
                    'candidate_no' => $candidate->candidate_no,
                    'submitted_by' => $candidate->submitted_by,
                    'submitted_at' => $candidate->submitted_at?->format('Y-m-d H:i'),
                ],
                'items' => $items,
                'work_order_ids' => array_map('intval', (array) ($candidate->production_impact['affected_work_order_ids'] ?? [])),
            ];
        }
    }

    /** 付款规则也可能标记交付影响。先排除商业字段，其他项只取固定文案，原标签和新旧值都可能含报价。 */
    private function pendingChangeLabel(string $key, bool $production, bool $fulfillment): ?string
    {
        if (in_array($key, WorkshopOrderChangeDisplay::EXCLUDED, true)) return null;
        return match ($key) {
            'product_id', 'sku_id' => '商品/规格变动',
            'order_qty' => '数量变动',
            'line_added' => '新增商品行',
            'line_removed' => '删除商品行',
            'fulfillment_method' => '备货方式变动',
            'electric', 'need_pump', 'bom_options', 'configuration_snapshot' => '配置选配变动',
            'is_customized', 'is_special_customized', 'customization_description', 'special_custom_description' => '定制要求变动',
            'confirmed_drawing_revision_ids', 'confirmed_drawing_selections', 'drawing_snapshot', 'technical_attachment_snapshot' => '图纸资料变动',
            'required_delivery_date', 'is_delay', 'delay_date' => '要求交期变动',
            'is_urgent' => '加急要求变动',
            'remark', 'order_remark', 'customer_remark' => '备注变动',
            'logistics_requirement', 'is_self_pickup', 'default_carrier_id', 'carrier_id', 'pcs', 'gw', 'vol',
            'si_date', 'cy_date', 'cargo_ready_date' => '物流要求变动',
            'full_address', 'address', 'customer_address_id', 'customer_contact_id', 'contact_name', 'contact_phone',
            'customer_name', 'customer_id', 'country_id', 'province_id', 'city_id', 'area_id' => '收货信息变动',
            default => $production ? '生产要求变动' : ($fulfillment ? '交付要求变动' : null),
        };
    }

    public function preloadWorkOrders(\Illuminate\Support\Collection $wos, array $additionalOrderIds = []): void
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
        $this->preload(array_merge($additionalOrderIds, array_column($this->resolved, 0)));
    }

    /** 比对是否被修改的字段 => 页面叫法 */
    public const WATCHED = [
        'customer_name' => '客户名称', 'contact_name' => '收货联系人', 'contact_phone' => '联系电话', 'address' => '收货地址',
        'order_remark' => '订单备注', 'customer_remark' => '客户备注', 'logistics_requirement' => '物流要求', 'line_remark' => '本行备注',
        'required_delivery_date' => '要求交期', 'bom_options_text' => '配置选配',
    ];

    /** 仅由开单流程调用。查询旧工单时不能把今天的要求补成开单快照，否则之后会漏掉开单至今的修改。 */
    public function captureForWorkOrder(MfgWorkOrder $wo): void
    {
        [$orderId, $lineId] = $this->resolve($wo);
        if (! $orderId || ! ($info = $this->current($orderId, $lineId))) return;
        $snapshot = $this->watched($info) + ['sales_order_id' => $orderId, 'taken_at' => now()->toDateTimeString()];
        $saved = MfgWorkOrder::query()->whereKey($wo->id)->whereNull('order_info_snapshot')
            ->update(['order_info_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
        if (! $saved) return;
        $wo->setAttribute('order_info_snapshot', $snapshot);
        if ($wo->sales_order_id) $this->snapshots[$orderId][(int) $lineId] ??= $snapshot;
    }

    public function forWorkOrder(MfgWorkOrder $wo): ?array
    {
        [$orderId, $lineId] = $this->resolve($wo);
        if (! $orderId || ! ($info = $this->current($orderId, $lineId))) return null;
        $snapshot = $wo->order_info_snapshot;
        if ((int) ($snapshot['sales_order_id'] ?? 0) !== $orderId) $snapshot = null;
        $baseline = ($snapshot['taken_at'] ?? null) ?: $wo->created_at?->toDateTimeString();
        $changes = $this->changes($snapshot, $info, $lineId);
        return $info + [
            'priority_label' => SalesOrderPriorityService::label($info['priority']),
            'changed' => $this->mergeChanges($orderId, $changes, $lineId, $lineId ? [$lineId] : [], $baseline, true),
            'snapshot_at' => $snapshot['taken_at'] ?? null,
            'pending_change' => $this->pendingChange($orderId, $lineId, workOrderId: (int) $wo->id),
        ];
    }

    /** 整单保留开单前的历史。包裹和指定行只显示自己可见的行级修改。 */
    public function forSalesOrder(int $orderId, ?int $lineId = null, ?array $visibleLineIds = null): ?array
    {
        if ($visibleLineIds !== null) {
            $visibleLineIds = array_map('intval', $visibleLineIds);
            if ($lineId !== null && ! in_array($lineId, $visibleLineIds, true)) {
                // 两个行范围没有交集时只展示表头，不借用其他商品的配置或备注。
                $lineId = null;
                $visibleLineIds = [];
            }
        }
        $info = $this->current($orderId, $lineId);
        if (! $info) return null;
        $snapshots = $this->snapshots[$orderId] ?? [];
        $snapshot = $lineId ? ($snapshots[$lineId] ?? null) : (reset($snapshots) ?: null);
        $changed = $this->changes($snapshot, $info, $lineId);
        if ($lineId === null) {
            $lines = array_filter($this->lines[$orderId] ?? [], fn ($line) => $line->line_status !== 'removed');
            if ($visibleLineIds !== null) {
                $lines = array_intersect_key($lines, array_flip($visibleLineIds));
                $info['operation_note_changes'] = array_values(array_filter($info['operation_note_changes'],
                    fn ($note) => isset($lines[(int) ($note['sales_order_line_id'] ?? 0)])));
            }
            foreach ($lines as $id => $line) {
                $config = BomOptionDisplay::forLine($line);
                // 合包/多商品不能把首行的配置套给整单，商品明细各自展示。
                if ($config['bom_option_items']) {
                    $info = count($lines) === 1 ? $config + $info
                        : ['electric' => null, 'need_pump' => null, 'pump_label' => null, 'config_summary' => null] + $info;
                }
                $lineInfo = ['line_no' => $line->line_no, 'line_remark' => $line->remark] + $config + $info;
                array_push($changed, ...$this->changes($snapshots[$id] ?? null, $lineInfo, $id, lineOnly: true));
            }
        }
        return $info + [
            'priority_label' => SalesOrderPriorityService::label($info['priority']),
            'changed' => $this->mergeChanges($orderId, $changed, $lineId, $visibleLineIds),
            'snapshot_at' => $snapshot['taken_at'] ?? null,
            'pending_change' => $this->pendingChange($orderId, $lineId, $visibleLineIds),
        ];
    }

    private function mergeChanges(int $orderId, array $snapshots, ?int $lineId, ?array $visibleLineIds,
        ?string $baseline = null, bool $workOrder = false): array
    {
        $visible = $visibleLineIds === null ? null : array_fill_keys($visibleLineIds, true);
        $changed = $covered = [];
        foreach ($this->appliedChanges[$orderId] ?? [] as $item) {
            if ($baseline !== null && ($item['applied_at'] ?? '') < $baseline) continue;
            $id = $item['line_id'];
            if ($id !== null) {
                if ($workOrder && $item['field'] === 'line_added') continue;
                if ($lineId !== null && $id !== $lineId) continue;
                if ($visible !== null && (! $id || ! isset($visible[$id]))) continue;
            }
            $changed[] = $item;
            // 按行归并，不能让一行的选配变更掩盖另一行只有快照才能发现的差异。
            $covered[$id][$item['field']] = true;
            $aliases = match ($item['field']) {
                'configuration_snapshot', 'electric', 'need_pump' => ['bom_options_text'],
                'customer_id' => ['customer_name'],
                'customer_contact_id' => ['contact_name', 'contact_phone'],
                'customer_address_id' => ['address'],
                default => [],
            };
            foreach ($aliases as $alias) $covered[$id][$alias] = true;
        }
        foreach ($snapshots as $item) {
            if (! isset($covered[$item['line_id']][$item['field']])) $changed[] = $item;
        }
        if ($lineId === null) {
            foreach ($changed as &$item) {
                if ($item['line_no']) $item['label'] = '第'.$item['line_no'].'行 '.$item['label'];
            }
            unset($item);
        }
        return $changed;
    }

    /** 待审要求尚未生效，只在返回时附加。按当前视角筛选后再定提醒级别，避免其他商品的生产变更误报。 */
    private function pendingChange(int $orderId, ?int $lineId, ?array $visibleLineIds = null, ?int $workOrderId = null): ?array
    {
        $change = $this->pendingChanges[$orderId] ?? null;
        if (! $change) return null;

        $wholeOrder = $workOrderId === null && $lineId === null;
        $visible = $visibleLineIds === null ? null : array_fill_keys($visibleLineIds, true);
        $direct = $workOrderId !== null && in_array($workOrderId, $change['work_order_ids'], true);
        $affectsProduction = $direct;
        $labels = [];
        $hasExistingChange = false;
        foreach ($change['items'] as $item) {
            // 新增行尚无正式行号，不能归入已有工单或限定商品行的包裹。
            if ($item['added']) {
                if (! $wholeOrder || $visible !== null) continue;
            } else {
                $hasExistingChange = true;
                if (! $item['header']) {
                    if (! $wholeOrder && $item['line_id'] !== $lineId) continue;
                    if ($visible !== null && ! isset($visible[$item['line_id']])) continue;
                }
            }
            $labels[$item['label']] = true;
            $affectsProduction = $affectsProduction || $item['production'];
        }
        // 关联子工单可能只命中生产处置清单。此时只提示生产影响，不展示其他行的具体变更项。
        if (! $labels && $direct && $hasExistingChange) $labels['生产要求变动'] = true;
        if (! $labels) return null;

        return $change['meta'] + [
            'affects_production' => $affectsProduction,
            'summary_items' => array_slice(array_keys($labels), 0, 6),
            'headline' => $affectsProduction
                ? '关联订单正在申请变更审核（涉及生产/规格或数量）'
                : '关联订单正在申请变更审核（涉及交期/备注或图纸）',
            'tip' => $affectsProduction
                ? '审核通过前仍可正常报工；为避免返工或浪费材料，建议先与销售或主管确认后再继续加工。'
                : '审核通过前仍可正常报工；正式生效后页面将自动同步最新要求。',
        ];
    }

    private function changes(mixed $snapshot, array $info, ?int $lineId, bool $lineOnly = false): array
    {
        if (! is_array($snapshot) || (int) ($snapshot['sales_order_id'] ?? 0) !== $info['sales_order_id']) return [];
        $changed = [];
        foreach (self::WATCHED as $key => $label) {
            $lineField = in_array($key, ['line_remark', 'bom_options_text'], true);
            if ($lineField ? $lineId === null : $lineOnly) continue;
            // 老快照没有选配基准，不能把首次展示当作销售修改。
            if ($key === 'bom_options_text' && ! array_key_exists($key, $snapshot)) continue;
            $before = WorkshopOrderChangeDisplay::safeText((string) ($snapshot[$key] ?? ''));
            $after = WorkshopOrderChangeDisplay::safeText((string) ($info[$key] ?? ''));
            if ($before === $after) continue;
            $id = $lineField ? $lineId : null;
            $changed[] = [
                'key' => 'snapshot-'.($id ?? 'header').'-'.$key, 'field' => $key, 'label' => $label,
                'before' => $before !== '' ? $before : '（空）', 'after' => $after !== '' ? $after : '（空）',
                'line_id' => $id, 'line_no' => $lineField ? $info['line_no'] : null,
            ];
        }
        return $changed;
    }

    /** @return array{0: ?int, 1: ?int} [订单 ID, 订单行 ID] */
    public function resolve(MfgWorkOrder $wo): array
    {
        if (! isset($this->resolved[(int) $wo->id])) $this->preloadWorkOrders(collect([$wo]));
        return $this->resolved[(int) $wo->id];
    }

    /** 跨工序摘要和发货进度只允许带出放行结果，不复制金额、条款快照及客户资料。 */
    public static function shipmentFunding(?array $info): ?array
    {
        return $info === null ? null : array_intersect_key($info, array_flip([
            'funding_ready', 'shipment_funding_status', 'funding_label', 'credit_shipment_enabled',
            'shipment_requires_full_payment', 'shipment_block_message',
        ]));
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
        // 车间批量列表只读订单冻结条款与放行投影，不逐单联查核销或泄露金额。发运提交时仍由门禁锁读复核。
        $policy = (array) json_decode((string) $o->funding_policy_snapshot, true);
        $credit = SalesOrderFundingGateService::supportsAgreedDeposit($policy['policy_type'] ?? null)
            && !SalesOrderFundingGateService::shipmentRequiresFullPayment($policy);
        $fundingLabel = match (true) {
            !$fundingReady => $credit ? '未达发货门槛' : '待放行',
            $o->payment_status === 'paid' => '款已收齐',
            $credit => '账期可发货',
            default => '已放行',
        };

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
            'funding_label' => $fundingLabel,
            'credit_shipment_enabled' => $credit,
            'shipment_requires_full_payment' => !$credit,
            'shipment_block_message' => $fundingReady ? null : ($credit ? SalesOrderFundingGateService::CREDIT_SHIPMENT_BLOCKED : '待财务确认收齐全款后可发运。'),
            'line_no' => $line && $line->line_no !== null ? (int) $line->line_no : null,
            'line_remark' => $line ? $text($line->remark) : null,
        ];
    }

    private function watched(array $info): array
    {
        return array_intersect_key($info, self::WATCHED);
    }
}
