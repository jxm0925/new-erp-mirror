<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\Item;
use App\Models\Erp\MfgDrawing;
use App\Models\Erp\MfgLaborSession;
use App\Models\Erp\MfgTaskParticipant;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderLink;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\MfgWorkOrderUnit;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\SalesOrderChange;
use App\Models\Erp\ShipmentPackingOperation;
use App\Services\Erp\ErpUserProjectionService;
use App\Services\Erp\Notification\ScreenNoticePayload;
use App\Services\Erp\Sales\SalesOrderProgressQueryService;
use App\Services\Erp\SalesOrderAttachmentService;
use App\Services\Erp\ShipmentOperationCapabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * 公共生产看板查询服务（免登录）：
 * 以销售订单为主体（常规备货单以顶层备货主工单为主体），主工单与半成品子工单树形下挂在对应订单内；
 * 仅投影车间展示所需的工单、工序、销售备注与设计图字段，不调用会写入或同步状态的生产方法。
 */
final class AssemblyDisplayQueryService
{
    private const CONFIG_FIELDS = ['bom_option_items', 'bom_options_text', 'config_summary'];
    private const ALERT_FIELDS = ['block_type', 'block_reason', 'pause_reason'];

    private const STATES = [
        'wait' => ['released'],
        'accept' => ['in_progress', 'paused'],
        'complete' => ['completed', 'closed'],
        'cancel' => ['cancelled'],
    ];

    private const PUBLIC_ATTACHMENT_TYPES = [
        'public_attachment',
        'design_drawing',
        'customer_drawing',
        'technical_agreement',
        'configuration_note',
        'other',
    ];

    public function paginate(array $filters): array
    {
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 10)));
        $pageNo = max(1, (int) ($filters['page'] ?? 1));
        $displayStages = $this->displayStages();
        $stages = $this->selectedStages($displayStages, $filters);
        $production = $stages->where('execution_context', 'production');
        $shipment = $stages->where('execution_context', 'shipment');

        // 1. 先按筛选条件找出匹配的工单，并向上解析其所属销售订单或顶层主工单，按“订单组”去重分页
        $groupedSub = $this->filtered($filters, $production)
            ->leftJoin('erp_mfg_work_order_links as wl1', 'wl1.child_work_order_id', '=', 'erp_mfg_work_orders.id')
            ->leftJoin('erp_mfg_work_orders as p1', function ($join) {
                $join->on('p1.id', '=', DB::raw('COALESCE(wl1.parent_work_order_id, erp_mfg_work_orders.rework_of_work_order_id)'));
            })
            ->leftJoin('erp_mfg_work_order_links as wl2', 'wl2.child_work_order_id', '=', 'p1.id')
            ->leftJoin('erp_mfg_work_orders as p2', function ($join) {
                $join->on('p2.id', '=', DB::raw('COALESCE(wl2.parent_work_order_id, p1.rework_of_work_order_id)'));
            })
            ->leftJoin('erp_sales_orders as so_no', function ($join) {
                $join->on('so_no.sales_order_no', '=', 'erp_mfg_work_orders.sales_order_no')
                    ->whereNull('erp_mfg_work_orders.sales_order_id');
            })
            ->selectRaw("
                CASE
                    WHEN COALESCE(erp_mfg_work_orders.sales_order_id, p1.sales_order_id, p2.sales_order_id, so_no.id) IS NOT NULL
                        THEN CONCAT('so:', COALESCE(erp_mfg_work_orders.sales_order_id, p1.sales_order_id, p2.sales_order_id, so_no.id))
                    ELSE CONCAT('wo:', COALESCE(p2.id, p1.id, erp_mfg_work_orders.id))
                END AS group_key,
                MAX(COALESCE(erp_mfg_work_orders.sales_order_id, p1.sales_order_id, p2.sales_order_id, so_no.id)) AS resolved_sales_order_id,
                MIN(COALESCE(p2.id, p1.id, erp_mfg_work_orders.id)) AS resolved_root_wo_id,
                MIN(CASE WHEN erp_mfg_work_orders.status IN ('completed', 'closed', 'cancelled') THEN 1 ELSE 0 END) AS all_finished_flag,
                MIN(COALESCE(p2.priority, p1.priority, erp_mfg_work_orders.priority, 3)) AS group_priority,
                MAX(erp_mfg_work_orders.id) AS latest_wo_id
            ")
            ->groupBy('group_key');

        // 直发、共箱与库存来源不一定有关联工单。按发货单所属订单并入同一分页，不能靠工单反查，
        // 也不能按包裹内容逐行连接后计数，否则一项合箱作业会重复显示。
        $jobs = $this->shipmentJobs($filters, $shipment);
        if ($shipment->isNotEmpty()) {
            $shippingGroups = (clone $jobs)->selectRaw("
                CONCAT('so:', so.id) AS group_key, so.id AS resolved_sales_order_id, NULL AS resolved_root_wo_id,
                MIN(job.status IN ('COMPLETED', 'CANCELLED')) AS all_finished_flag,
                COALESCE(so.priority, 3) AS group_priority, MAX(job.id) AS latest_wo_id
            ")->groupBy('so.id', 'so.priority');
            $groupedSub = DB::query()->fromSub($groupedSub->toBase()->unionAll($shippingGroups->toBase()), 'sources')
                ->selectRaw('group_key, MAX(resolved_sales_order_id) AS resolved_sales_order_id,
                    MAX(resolved_root_wo_id) AS resolved_root_wo_id, MIN(all_finished_flag) AS all_finished_flag,
                    MIN(group_priority) AS group_priority, MAX(latest_wo_id) AS latest_wo_id')
                ->groupBy('group_key');
        }

        /** @var LengthAwarePaginator $groupPage */
        $groupPage = DB::query()
            ->fromSub($groupedSub, 'order_groups')
            ->orderBy('all_finished_flag')
            ->orderBy('group_priority')
            ->orderByDesc('latest_wo_id')
            ->orderBy('group_key')
            ->paginate($perPage, ['*'], 'page', $pageNo);

        $groupRows = collect($groupPage->items());
        $groupPage->setCollection($this->groupRows($groupRows, $production, $shipment, $jobs));

        // 免登录端仅统计生产数量。告警数按同一组检索条件下的工单计算，不能用本页订单组数代替。
        $today = $this->base($production, $filters['type'] ?? 'all')->whereDate('erp_mfg_work_orders.created_at', now()->toDateString());
        $stats = [
            'today_orders' => $today->count(),
            'blocked' => $this->filtered(['status' => 'blocked'] + $filters, $production)->count(),
            'paused' => $this->filtered(['status' => 'paused'] + $filters, $production)->count(),
        ];

        // 3. 当天交期且仍有待接单工序的紧急催办工单
        $urgent = $this->filtered(['type' => $filters['type'] ?? 'all', 'status' => 'wait'], $production)
            ->where(function ($q) {
                $q->whereDate('erp_mfg_work_orders.required_date', '<=', now()->toDateString())
                    ->orWhereHas('salesOrder', fn ($so) => $so->whereDate('required_delivery_date', '<=', now()->toDateString()));
            })
            ->orderBy('erp_mfg_work_orders.released_at')
            ->limit(20)
            ->get(['erp_mfg_work_orders.id', 'erp_mfg_work_orders.work_order_no', 'erp_mfg_work_orders.sales_order_no', 'erp_mfg_work_orders.product_name', 'erp_mfg_work_orders.item_name', 'erp_mfg_work_orders.created_at', 'erp_mfg_work_orders.released_at']);

        return [
            'display_stages' => $displayStages->values()->all(),
            'empty_message' => $displayStages->isEmpty() ? '尚未配置大屏展示阶段，请在生产阶段档案中开启大屏展示。' : null,
            'list' => $groupPage->toArray(),
            'stats' => $stats,
            'urgent_orders' => $urgent->map(fn ($wo) => [
                'id' => $wo->id,
                'work_order_no' => $wo->work_order_no,
                'sales_order_no' => $wo->sales_order_no,
                'product_name' => ScreenNoticePayload::safeText($wo->product_name ?: $wo->item_name),
                'wait_seconds' => $wo->released_at ? max(0, (int) $wo->released_at->diffInSeconds(now(), false)) : null,
            ])->all(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function detail(int $id): array
    {
        $stages = $this->displayStages();
        $production = $stages->where('execution_context', 'production');
        $shipment = $stages->where('execution_context', 'shipment');
        $wo = $this->base($production)->findOrFail($id);

        [$salesOrderId, $rootWoId] = $this->resolveGroupIdentity($wo);
        $groupDescriptor = (object) [
            'group_key' => $salesOrderId ? 'so:'.$salesOrderId : 'wo:'.$rootWoId,
            'resolved_sales_order_id' => $salesOrderId,
            'resolved_root_wo_id' => $rootWoId,
        ];

        $groupRow = $this->groupRows(collect([$groupDescriptor]), $production, $shipment, $this->shipmentJobs([], $shipment))->first();
        abort_unless($groupRow, 404);
        $groupRow['display_stages'] = $stages->values()->all();

        // 若前端点击的是具体的某个子工单或主工单，将顶层字段对齐到所点工单，同时携带整单与全部下挂工单树
        $selectedWo = collect($groupRow['work_orders'] ?? [])->firstWhere('id', $wo->id)
            ?? ($groupRow['work_orders'][0] ?? null);

        if ($selectedWo) {
            $groupRow['selected_work_order_id'] = $selectedWo['id'];
            $groupRow['selected_work_order'] = $selectedWo;
            $groupRow['work_order_no'] = $selectedWo['work_order_no'];
            $groupRow['status_label'] = $selectedWo['status_label'];
            $groupRow['status_code'] = $selectedWo['status_code'];
            $groupRow['tone'] = $selectedWo['tone'];
            $groupRow['device_name'] = $selectedWo['product_name'];
            $groupRow['quantity'] = $selectedWo['planned_qty'];
            $groupRow['unit'] = $selectedWo['unit_name'];
            $groupRow = array_replace($groupRow, Arr::only($selectedWo, [...self::CONFIG_FIELDS, ...self::ALERT_FIELDS]));
        }

        return $groupRow;
    }

    public function history(int $id): array
    {
        $wo = $this->base($this->displayStages()->where('execution_context', 'production'))->with('salesOrder.lines.attachments')->findOrFail($id);
        [$salesOrderId] = $this->resolveGroupIdentity($wo);
        $salesOrder = $wo->salesOrder ?: ($salesOrderId ? SalesOrder::query()->with('lines.attachments')->find($salesOrderId) : null);
        if (! $salesOrder) {
            return ['versions' => []];
        }
        $changes = SalesOrderChange::query()
            ->where('sales_order_id', $salesOrder->id)
            ->where('change_status', 'applied')
            ->whereNotNull('applied_at')
            ->orderBy('applied_at')
            ->orderBy('id')
            ->get();

        // 原数据取首次正式变更之前的事实；无变更时展示当前内容，不虚构修改记录。
        $original = $changes->first()?->before_snapshot ?? $salesOrder->toArray();
        $lineFiles = $this->salesOrderAttachments([$salesOrder->id])[$salesOrder->id]['lines'] ?? [];
        $versions = [[
            'id' => 'original',
            'label' => '原数据',
            'is_original' => true,
            'actor_name' => $original['created_by'] ?? $wo->created_by_name,
            'occurred_at' => ($salesOrder->created_at ?? $wo->created_at)?->toIso8601String(),
            'snapshot' => $this->snapshot($original, $lineFiles),
        ]];
        foreach ($changes as $index => $change) {
            $versions[] = [
                'id' => $change->id,
                'label' => '第'.($index + 1).'次修改',
                'is_original' => false,
                'actor_name' => $change->operator,
                'occurred_at' => $change->applied_at?->toIso8601String(),
                'snapshot' => $this->snapshot((array) $change->after_snapshot, $lineFiles),
            ];
        }

        return ['versions' => $versions];
    }

    public function change(int $id): array
    {
        $change = SalesOrderChange::query()->where('change_status', 'applied')->whereNotNull('applied_at')->findOrFail($id);
        $wo = $this->base($this->displayStages()->where('execution_context', 'production'))
            ->where('sales_order_id', $change->sales_order_id)
            ->orderByRaw("CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END")
            ->orderByDesc('id')
            ->firstOrFail();

        $lineFiles = $this->salesOrderAttachments([$change->sales_order_id])[$change->sales_order_id]['lines'] ?? [];
        return [
            'id' => $change->id,
            'work_order_no' => $wo->work_order_no,
            'sales_order_id' => (int) $change->sales_order_id,
            'sales_order_no' => $wo->sales_order_no,
            'before' => $this->snapshot((array) $change->before_snapshot, $lineFiles),
            'after' => $this->snapshot((array) $change->after_snapshot, $lineFiles),
            'actor_name' => $change->operator,
            'occurred_at' => $change->applied_at?->toIso8601String(),
        ];
    }

    /**
     * 为当前页的订单组构建完整的“订单主信息 + 醒目销售备注 + 图纸缩略图 + 下挂主/子工单树”。
     */
    private function buildOrderGroupRows(Collection $groupRows, Collection $production): array
    {
        if ($groupRows->isEmpty()) {
            return [];
        }

        $salesOrderIds = $groupRows->pluck('resolved_sales_order_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        $rootWoIds = $groupRows->pluck('resolved_root_wo_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();

        // 找出这些订单或顶层主工单下的全部工单（含最多 4 层半成品子工单及返工工单）
        $seedWos = MfgWorkOrder::query()
            ->where(function ($q) use ($salesOrderIds, $rootWoIds) {
                if ($salesOrderIds) {
                    $q->orWhereIn('sales_order_id', $salesOrderIds);
                }
                if ($rootWoIds) {
                    $q->orWhereIn('id', $rootWoIds);
                }
            })
            ->pluck('id')
            ->all();

        $allWoIds = $this->expandWorkOrderTreeIds($seedWos);
        if (! $allWoIds) {
            return [];
        }

        // 先解析整棵工单树，以便子工单继承原销售行，再裁剪未勾选阶段，避免同订单其它工单绕过展示范围。
        $workOrders = MfgWorkOrder::query()
            ->with(['salesOrder.lines', 'operations' => $this->visibleOperations($production), 'units', 'materials',
                'tech:work_order_id,status', 'item:id,item_type,spec,model,material_grade'])
            ->whereIn('id', $allWoIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        // 父子关系表：child_work_order_id => parent_work_order_id
        $parentLinks = MfgWorkOrderLink::query()
            ->whereIn('child_work_order_id', $allWoIds)
            ->orWhereIn('parent_work_order_id', $allWoIds)
            ->orderBy('id')
            ->get(['parent_work_order_id', 'child_work_order_id']);

        $parentByChild = [];
        $childrenByParent = [];
        foreach ($parentLinks as $link) {
            $pid = (int) $link->parent_work_order_id;
            $cid = (int) $link->child_work_order_id;
            $parentByChild[$cid] = $pid;
            $childrenByParent[$pid][] = $cid;
        }
        foreach ($workOrders as $wo) {
            if ($wo->rework_of_work_order_id && ! isset($parentByChild[$wo->id])) {
                $pid = (int) $wo->rework_of_work_order_id;
                $parentByChild[$wo->id] = $pid;
                $childrenByParent[$pid][] = $wo->id;
            }
        }

        // 批量预取工序接单人与实时计时人员、物料规格、技术图纸、销售员与订单修改记录
        $operationIds = $workOrders->flatMap(fn ($wo) => $wo->operations->pluck('id'))->unique()->values()->all();
        $ownersByOp = $operationIds
            ? MfgTaskParticipant::query()
                ->whereIn('work_order_operation_id', $operationIds)
                ->where('lane', 'normal')
                ->where('role', 'owner')
                ->where('is_active', true)
                ->pluck('employee_name', 'work_order_operation_id')
                ->all()
            : [];
        $timingByOp = $operationIds
            ? MfgLaborSession::query()
                ->whereIn('work_order_operation_id', $operationIds)
                ->where('status', 'active')
                ->get(['work_order_operation_id', 'employee_name', 'unit_ids'])
                ->groupBy('work_order_operation_id')
            : collect();

        $compItemIds = $workOrders->flatMap(fn ($wo) => $wo->materials->pluck('component_item_id'))->filter()->unique()->values()->all();
        $compItems = $compItemIds
            ? Item::query()->whereIn('id', $compItemIds)->get(['id', 'spec', 'model', 'material_grade'])->keyBy('id')
            : collect();

        $woDrawings = $this->drawings($allWoIds);

        $salesOrders = $salesOrderIds
            ? SalesOrder::query()->with('lines')->whereIn('id', $salesOrderIds)->get()->keyBy('id')
            : collect();
        $orderAttachments = $salesOrderIds ? $this->salesOrderAttachments($salesOrderIds) : [];
        $orderChanges = $salesOrderIds
            ? SalesOrderChange::query()
                ->whereIn('sales_order_id', $salesOrderIds)
                ->where('change_status', 'applied')
                ->whereNotNull('applied_at')
                ->orderBy('applied_at')
                ->orderBy('id')
                ->get(['id', 'sales_order_id', 'operator', 'applied_at'])
                ->groupBy('sales_order_id')
            : collect();

        $salesUserIds = $salesOrders->pluck('sales_user_legacy_id')
            ->merge($workOrders->pluck('salesOrder.sales_user_legacy_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $salespeople = app(ErpUserProjectionService::class)->many($salesUserIds);

        // 将每张工单归入对应的 group_key
        $wosByGroup = [];
        foreach ($workOrders as $wo) {
            if ($wo->operations->isEmpty()) continue;
            [$soId, $rootId] = $this->resolveGroupIdentityWithMap($wo, $workOrders, $parentByChild);
            $gKey = $soId ? 'so:'.$soId : 'wo:'.$rootId;
            $wosByGroup[$gKey][$wo->id] = $wo;
        }

        $result = [];
        foreach ($groupRows as $gRow) {
            $gKey = (string) $gRow->group_key;
            $groupWos = collect($wosByGroup[$gKey] ?? []);
            if ($groupWos->isEmpty()) {
                continue;
            }

            $soId = $gRow->resolved_sales_order_id ? (int) $gRow->resolved_sales_order_id : null;
            $order = $soId ? ($salesOrders->get($soId) ?? $groupWos->first()?->salesOrder) : null;

            // 找出该订单组内的顶层主工单（父工单不在本组内，或自身就是主工单）
            $roots = $groupWos->filter(function (MfgWorkOrder $wo) use ($parentByChild, $groupWos) {
                $pid = $parentByChild[$wo->id] ?? null;
                return ! $pid || ! $groupWos->has($pid);
            })->sortBy([
                ['sales_order_line_no', 'asc'],
                ['id', 'asc'],
            ])->values();

            if ($roots->isEmpty()) {
                $roots = $groupWos->values();
            }

            $primaryWo = $roots->first();
            $baseRow = $this->legacyRow(
                $primaryWo,
                $salespeople,
                $woDrawings[$primaryWo->id] ?? [],
                $order,
                $orderAttachments[$order?->id ?? 0] ?? []
            );
            // 多商品订单的选配可能互斥，子工单只继承所属主工单的销售行，不能借用整单第一行。
            $configsByLine = $order ? collect($baseRow['products'])->keyBy('id')
                ->map(fn ($product) => Arr::only($product, self::CONFIG_FIELDS))->all() : [];

            // 按树形前序遍历展开：主工单 -> 子工单（半成品/返工）
            $orderedWoNodes = [];
            $visited = [];
            $walk = function (MfgWorkOrder $wo, int $depth, ?MfgWorkOrder $parentWo, ?int $lineId = null) use (
                &$walk,
                &$orderedWoNodes,
                &$visited,
                $childrenByParent,
                $groupWos,
                $ownersByOp,
                $timingByOp,
                $compItems,
                $production,
                $woDrawings,
                $order,
                $configsByLine,
                $orderAttachments
            ) {
                if (isset($visited[$wo->id])) {
                    return;
                }
                $visited[$wo->id] = true;

                $childIds = array_values(array_filter(
                    $childrenByParent[$wo->id] ?? [],
                    fn ($cid) => $groupWos->has($cid) && ! isset($visited[$cid])
                ));
                $childModels = collect($childIds)->map(fn ($cid) => $groupWos->get($cid))->filter()->values();

                $lineId = $wo->sales_order_line_id ?: $lineId;
                $orderedWoNodes[] = $this->formatWorkOrderNode(
                    $wo,
                    $depth,
                    $parentWo,
                    $childModels,
                    $ownersByOp,
                    $timingByOp,
                    $compItems,
                    $production,
                    $woDrawings[$wo->id] ?? [],
                    $order,
                    $orderAttachments[$order?->id ?? 0] ?? []
                ) + ($configsByLine[$lineId] ?? $this->publicConfig($wo->bom_snapshot));

                foreach ($childModels as $childWo) {
                    $walk($childWo, $depth + 1, $wo, $lineId);
                }
            };

            foreach ($roots as $rootWo) {
                $parent = $workOrders->get($parentByChild[$rootWo->id] ?? null);
                $walk($rootWo, 0, $parent, $parent?->sales_order_line_id);
            }
            // 兜底：若仍有未遍历到的工单也一并附加上
            foreach ($groupWos as $leftoverWo) {
                if (! isset($visited[$leftoverWo->id])) {
                    $walk($leftoverWo, 0, null);
                }
            }

            // 汇总整张订单（含订单级、订单行级、主工单、子工单）的全部设计图纸与技术附件
            $allOrderDrawings = collect();
            if ($order) {
                foreach ($orderAttachments[$order->id]['order'] ?? [] as $att) {
                    $allOrderDrawings->push(array_merge($att, [
                        'scope_type' => 'order',
                        'scope_label' => '订单公共附图',
                        'work_order_id' => $primaryWo->id,
                    ]));
                }
                foreach ($order->lines as $line) {
                    $lineFiles = $orderAttachments[$order->id]['lines'][$line->id] ?? [];
                    foreach ($lineFiles as $lf) {
                        $matchedWo = $roots->firstWhere('sales_order_line_id', $line->id) ?? $primaryWo;
                        $allOrderDrawings->push(array_merge($lf, [
                            'scope_type' => 'order',
                            'scope_label' => '订单第'.($line->line_no ?: 1).'行附图',
                            'work_order_id' => $matchedWo->id,
                        ]));
                    }
                }
            }
            foreach ($orderedWoNodes as $woNode) {
                foreach ($woNode['drawings'] as $wd) {
                    $allOrderDrawings->push(array_merge($wd, [
                        'scope_type' => $woNode['is_sub'] ? 'sub' : 'main',
                        'scope_label' => ($woNode['is_sub'] ? '子工单 ' : '主工单 ').$woNode['work_order_no'],
                        'work_order_id' => $woNode['id'],
                    ]));
                }
            }
            $uniqueDrawings = $allOrderDrawings->unique('url')->values()->all();

            // 汇总订单行备注与定制说明
            $lineRemarks = [];
            $electricLabels = [];
            $pumpLabels = [];
            if ($order) {
                foreach ($order->lines as $line) {
                    if (($line->line_status ?? null) === 'removed') {
                        continue;
                    }
                    $lName = ScreenNoticePayload::safeText($line->product_name ?: $line->item_name ?: $line->sku_name) ?: '商品';
                    $lNo = $line->line_no ?: 1;
                    $customDesc = ScreenNoticePayload::safeText((string) ($line->customization_description ?: data_get($line->configuration_snapshot, 'special_custom_description')));
                    $lRemark = ScreenNoticePayload::safeText($line->remark);
                    // 看板已有独立电压、水泵标签，行说明只追加其余选配。
                    $options = array_column($configsByLine[$line->id]['bom_option_items'] ?? [], 'text', 'code');
                    $parts = array_filter([
                        $lRemark,
                        filled($customDesc) ? '定制：'.$customDesc : null,
                        ...array_values(Arr::except($options, ['electric', 'need_pump'])),
                    ]);
                    if ($parts) {
                        $lineRemarks[] = "第{$lNo}行 [{$lName}]：".implode('；', array_unique($parts));
                    }
                    $electric = $options['electric'] ?? ScreenNoticePayload::safeText($line->electric);
                    if (filled($electric)) {
                        $electricLabels[] = trim((string) $electric);
                    }
                    $pLabel = $options['need_pump'] ?? $this->pumpLabel($line->need_pump);
                    if ($pLabel) {
                        $pumpLabels[] = $pLabel;
                    }
                }
            } else {
                $options = array_column($baseRow['bom_option_items'], 'text', 'code');
                $lineRemarks = array_values(Arr::except($options, ['electric', 'need_pump']));
            }

            $changesForOrder = $soId ? ($orderChanges->get($soId) ?? collect()) : collect();
            $latestChange = $changesForOrder->last();

            $dueDate = $order?->required_delivery_date
                ? substr((string) $order->required_delivery_date, 0, 10)
                : ($primaryWo->required_date?->toDateString() ?: $primaryWo->planned_finish_date?->toDateString());

            $mainWoCount = collect($orderedWoNodes)->where('is_sub', false)->count();
            $subWoCount = collect($orderedWoNodes)->where('is_sub', true)->count();

            $result[] = array_merge($baseRow, [
                'order_group_key' => $gKey,
                'source_type' => $order ? 'sales_order' : 'stock',
                'status_code' => $orderedWoNodes[0]['status_code'],
                'tone' => $orderedWoNodes[0]['tone'],
                'source_label' => $order ? '销售订单' : '库存备货',
                'display_order_no' => $order?->sales_order_no ?: ($primaryWo->sales_order_no ?: $primaryWo->work_order_no),
                'required_delivery_date' => $dueDate,
                'due_hint' => $this->dueHint($dueDate, collect($orderedWoNodes)),
                'is_overdue' => $this->isOverdue($dueDate, collect($orderedWoNodes)),
                'electric_label' => $electricLabels ? implode(' / ', array_values(array_unique($electricLabels))) : $baseRow['electric_label'],
                'need_pump_label' => $pumpLabels ? implode(' / ', array_values(array_unique($pumpLabels))) : $baseRow['need_pump_label'],
                'logistics_requirement' => ScreenNoticePayload::safeText($order?->logistics_requirement) ?: ($baseRow['production_remarks']['logistics'] ?? null),
                'order_remark' => ScreenNoticePayload::safeText(($order?->order_remark ?: $order?->remark) ?: $primaryWo->remark),
                'customer_remark' => ScreenNoticePayload::safeText($order?->customer_remark),
                'line_remarks' => $lineRemarks,
                'has_changed' => $changesForOrder->isNotEmpty(),
                'change_count' => $changesForOrder->count(),
                'latest_change_id' => $latestChange?->id,
                'latest_change_by' => $latestChange?->operator,
                'latest_change_at' => $latestChange?->applied_at?->toIso8601String(),
                'main_work_order_count' => $mainWoCount,
                'sub_work_order_count' => $subWoCount,
                'work_orders' => $orderedWoNodes,
                'order_drawings' => $uniqueDrawings,
                'selected_work_order_id' => $orderedWoNodes[0]['id'],
            ]);
        }

        return $result;
    }

    /**
     * 格式化单张工单节点（主工单或半成品子工单），结合当前工单真实工序、用料、序列号情况。
     */
    private function formatWorkOrderNode(
        MfgWorkOrder $wo,
        int $depth,
        ?MfgWorkOrder $parentWo,
        Collection $childModels,
        array $ownersByOp,
        Collection $timingByOp,
        Collection $compItems,
        Collection $production,
        array $directDrawings,
        ?SalesOrder $order,
        array $orderAttMap
    ): array {
        $isSub = $depth > 0 || $parentWo !== null || $wo->source_type === 'work_order' || (bool) $wo->rework_of_work_order_id;
        $roleLabel = $wo->rework_of_work_order_id
            ? '返工工单'
            : ($isSub ? '子工单 · 半成品' : ($wo->source_type === 'stock' ? '备货主工单' : '主工单'));

        $specInfo = WorkOrderQueryService::itemSpecInfo($wo->relationLoaded('item') ? $wo->item : null, $wo);
        $plannedQty = (float) $wo->planned_qty;
        $completedQty = (float) $wo->completed_qty;
        $storedQty = (float) $wo->stored_qty;
        $todoQty = max(0.0, round($plannedQty - $completedQty, 4));
        $unitName = $wo->unit_name ?: ($isSub ? '个' : '台');

        // 1. 半成品齐套情况（主工单）或完工交接去向（子工单）
        $semiText = null;
        $semiReady = null;
        if ($childModels->isNotEmpty()) {
            $parts = $childModels->map(function (MfgWorkOrder $c) {
                $name = $c->item_name ?: $c->product_name;
                return $name.' '.$this->qty((float) $c->stored_qty).'/'.$this->qty((float) $c->planned_qty);
            })->all();
            $semiReady = $childModels->every(fn (MfgWorkOrder $c) => (float) $c->stored_qty + 0.0001 >= (float) $c->planned_qty);
            $semiText = '半成品：'.implode(' · ', $parts).($semiReady ? ' · 已齐' : ' · 在制');
        } elseif ($isSub && $parentWo) {
            $semiText = '所属主工单：'.$parentWo->work_order_no.' ('.($parentWo->product_name ?: $parentWo->item_name).')';
        }

        // 2. 本工单用料与缺料情况（对齐小程序“缺 X 项”）
        $bomLines = WorkOrderQueryService::materialPositions($wo->bom_snapshot);
        $materialsList = $wo->materials->map(function ($m) use ($compItems, $bomLines) {
            $ms = WorkOrderQueryService::materialSpecInfo($compItems->get($m->component_item_id), $bomLines->get($m->bom_item_id ?? $m->position_path));
            $req = (float) $m->required_qty;
            $iss = (float) $m->issued_qty;
            $isShort = $m->participates_in_kitting && ! in_array($m->supply_mode, MaterialDeliveryService::NOT_DELIVERED, true)
                && ($iss + 0.0001 < $req);
            return [
                'id' => $m->id,
                'component_item_id' => (int) $m->component_item_id,
                'component_item_code' => $m->component_item_code,
                'component_item_name' => $m->component_item_name,
                'specification' => $ms['specification'],
                'unit_name' => $m->unit_name,
                'required_qty' => $req,
                'issued_qty' => $iss,
                'is_short' => $isShort,
            ];
        })->values();

        $shortCount = $materialsList->where('is_short', true)->count();
        $totalMatCount = $materialsList->count();
        if ($wo->status === 'completed' || $wo->status === 'closed') {
            $kittingText = '已完工入库 '.$this->qty($storedQty).'/'.$this->qty($plannedQty).' '.$unitName;
            $kittingType = 'ready';
        } elseif ($shortCount > 0) {
            $kittingText = '本道用料 缺 '.$shortCount.' 项';
            $kittingType = 'short';
        } elseif ($totalMatCount > 0) {
            $kittingText = '本道用料 已齐套 ('.$totalMatCount.'项)';
            $kittingType = 'ready';
        } else {
            $kittingText = '标准用料';
            $kittingType = 'ready';
        }

        // 3. 工序加工进度链条（含谁在计时、谁已接单、待接单、已完成）
        $unitsByOp = $wo->units
            ->whereIn('status', ['waiting', 'in_progress', 'rework'])
            ->groupBy('current_operation_id')
            ->map->count();

        $alert = $this->alertFields($wo);
        $tone = $alert['block_type'] ?: match (true) {
            in_array($wo->status, ['completed', 'closed'], true) => 'completed',
            $wo->status === 'cancelled' => 'cancelled',
            $wo->rework_of_work_order_id || $wo->units->contains('status', 'rework') => 'rework',
            $wo->status === 'in_progress' => 'in_progress',
            default => 'pending',
        };
        $stageOrder = $production->keys()->flip();
        $operations = $wo->operations
            ->sortBy(fn ($op) => $stageOrder[$op->production_stage_id])
            ->values()
            ->map(function ($op) use ($wo, $plannedQty, $ownersByOp, $timingByOp, $unitsByOp, $production, $tone) {
                $comp = (float) $op->completed_qty;
                $hereQty = (int) ($unitsByOp[$op->id] ?? 0);
                $timingSessions = $timingByOp->get($op->id, collect());
                $timingNames = $timingSessions->pluck('employee_name')->filter()->unique()->values();
                $ownerName = $ownersByOp[$op->id] ?? null;

                $isDone = ($plannedQty > 0 && $comp + 0.0001 >= $plannedQty) || $op->status === 'done';
                if ($isDone) {
                    $state = 'done';
                    $workerText = $ownerName ? $ownerName.' 已完成' : '已完成';
                } elseif ($timingNames->isNotEmpty()) {
                    $state = 'timing';
                    $workerText = $timingNames->implode('、').' 计时中';
                } elseif ($ownerName) {
                    $state = 'claimed';
                    $workerText = $ownerName.' 已接单';
                } else {
                    $state = 'wait';
                    $workerText = match (true) {
                        $wo->status === 'planned' => $this->displayStatus($wo),
                        $hereQty === 0 && in_array($wo->status, ['released', 'in_progress'], true) => '待前序交接',
                        default => '待接单',
                    };
                }

                $stage = $production->get($op->production_stage_id);
                $opTone = match (true) {
                    $isDone => 'completed',
                    in_array($tone, ['blocked', 'paused', 'cancelled'], true) => $tone,
                    $tone === 'rework' && $hereQty > 0 => 'rework',
                    $state !== 'wait' => 'in_progress',
                    default => 'pending',
                };
                return [
                    'id' => $op->id,
                    'name' => ScreenNoticePayload::safeText($op->operation_name),
                    'execution_context' => 'production',
                    'stage_id' => $stage['id'],
                    'stage_code' => $stage['code'],
                    'stage_name' => ScreenNoticePayload::safeText($op->stage_name) ?: $stage['name'],
                    'status_code' => $opTone,
                    'tone' => $opTone,
                    'completed' => $this->qty($comp),
                    'planned' => $this->qty($plannedQty),
                    'here_qty' => $hereQty,
                    'state' => $state,
                    'worker' => $workerText,
                ];
            })
            ->all();

        // 4. 按台/按件设备序列号列表 (SN)
        $opNamesById = $wo->operations->pluck('operation_name', 'id');
        $activeWorkersByUnit = [];
        foreach ($wo->operations as $op) {
            foreach ($timingByOp->get($op->id, collect()) as $session) {
                foreach ($session->unit_ids ?: [] as $uid) {
                    $activeWorkersByUnit[(int) $uid][] = $session->employee_name;
                }
            }
        }

        $units = $wo->units
            ->where('status', '!=', 'cancelled')
            ->sortBy('unit_no')
            ->values()
            ->map(function ($u) use ($opNamesById, $activeWorkersByUnit) {
                $wNames = array_values(array_unique(array_filter($activeWorkersByUnit[$u->id] ?? [])));
                $curOp = $u->current_operation_id ? ($opNamesById[$u->current_operation_id] ?? '') : '';
                $uStatus = match (true) {
                    $wNames !== [] => '计时中 ('.implode('、', $wNames).')',
                    $u->status === 'waiting' && $u->started_at !== null => '等待本道加工',
                    default => WorkOrderQueryService::UNIT_LABELS[$u->status] ?? $u->status,
                };
                return [
                    'id' => $u->id,
                    'unit_no' => $u->unit_no,
                    'serial_no' => $u->serial_no ?: ('#'.$u->unit_no),
                    'current_op' => $curOp ?: ($u->status === 'stored' ? '已入库' : '—'),
                    'status' => $u->status,
                    'status_code' => $u->status,
                    'status_label' => $uStatus,
                    'worker' => implode('、', $wNames),
                ];
            })
            ->all();

        // 5. 本工单直接关联图纸（工单技术图纸 + 所属订单行图纸）
        $lineDrawings = [];
        if ($order && $wo->sales_order_line_id) {
            $line = $order->lines->firstWhere('id', $wo->sales_order_line_id);
            if ($line) {
                $lineDrawings = $orderAttMap['lines'][$line->id] ?? [];
            }
        }
        $mergedDrawings = collect(array_merge($directDrawings, $lineDrawings))->unique('url')->values()->all();
        $requirement = ScreenNoticePayload::safeText($wo->special_requirement);

        return [
            'id' => $wo->id,
            'work_order_no' => $wo->work_order_no,
            'source_type' => $wo->source_type,
            'is_sub' => $isSub,
            'depth' => $depth,
            'parent_work_order_id' => $parentWo?->id,
            'parent_work_order_no' => $parentWo?->work_order_no,
            'role_label' => $roleLabel,
            'product_name' => ScreenNoticePayload::safeText($wo->product_name ?: $wo->item_name),
            'item_name' => ScreenNoticePayload::safeText($wo->item_name),
            'item_code' => $wo->item_code,
            'sku_name' => ScreenNoticePayload::safeText($wo->sku_name),
            'specification' => ScreenNoticePayload::safeText($specInfo['specification']),
            'planned_qty' => $this->qty($plannedQty),
            'completed_qty' => $this->qty($completedQty),
            'stored_qty' => $this->qty($storedQty),
            'todo_qty' => $this->qty($todoQty),
            'unit_name' => $unitName,
            'status' => $wo->status,
            'status_label' => $this->displayStatus($wo),
            'status_code' => $tone,
            'tone' => $tone,
            ...$alert,
            'is_urgent' => (bool) $wo->is_urgent,
            'priority' => (int) ($wo->priority ?: 3),
            'required_date' => $wo->required_date?->toDateString() ?: $wo->planned_finish_date?->toDateString(),
            'semi_text' => ScreenNoticePayload::safeText($semiText),
            'semi_ready' => $semiReady,
            'kitting_text' => $kittingText,
            'kitting_type' => $kittingType,
            'shortage_count' => $shortCount,
            'wo_remark' => collect([
                ScreenNoticePayload::safeText($wo->remark),
                $requirement ? '特殊工艺要求：'.$requirement : null,
            ])->filter()->unique()->implode('；') ?: null,
            'operations' => $operations,
            'units' => $units,
            'materials' => $materialsList->all(),
            'drawings' => $mergedDrawings,
        ];
    }

    private function alertFields(MfgWorkOrder $wo): array
    {
        // 原因独立于备注，仅发布当前状态对应的内容，恢复后不能从历史备注继续显示旧告警。
        $alert = SalesOrderProgressQueryService::productionBlock($wo);
        $type = $alert['type'] ?? null;
        $reason = ScreenNoticePayload::safeText($alert['reason'] ?? null) ?? '请联系生产负责人查看原因';

        return [
            'block_type' => $type,
            'block_reason' => $type === 'blocked' ? $reason : null,
            'pause_reason' => $type === 'paused' ? $reason : null,
        ];
    }

    private function displayStatus(MfgWorkOrder $wo): string
    {
        if ($wo->status === 'planned') {
            if (SalesOrderProgressQueryService::productionBlock($wo)) return '生产受阻（停在计划）';
            return $wo->tech?->status === 'pending' ? '待技术确认' : '待下达';
        }
        return WorkOrderQueryService::STATUS_LABELS[$wo->status] ?? $wo->status;
    }

    private function displayStages(): Collection
    {
        return DB::table('erp_production_stages')->where('show_on_assembly_display', true)
            ->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'execution_context', 'sort'])
            ->mapWithKeys(function ($stage) {
                $name = ScreenNoticePayload::safeText($stage->name) ?: '阶段 '.$stage->id;
                return [$stage->id => [
                    'id' => (int) $stage->id, 'stage_id' => (int) $stage->id,
                    'code' => $stage->code, 'stage_code' => $stage->code, 'name' => $name, 'stage_name' => $name,
                    'execution_context' => $stage->execution_context, 'sort' => (int) $stage->sort,
                ]];
            });
    }

    private function selectedStages(Collection $stages, array $filters): Collection
    {
        if ($id = (int) ($filters['stage_id'] ?? 0)) $stages = $stages->only([$id]);
        // 旧链接保留业务环节筛选，任何入口均不能扩大档案勾选范围。
        return match ($filters['type'] ?? 'all') {
            'produce', 'stock' => $stages->where('execution_context', 'production'),
            'testing' => $stages->where('execution_context', 'shipment'),
            default => $stages,
        };
    }

    private function visibleOperations(Collection $production): \Closure
    {
        return fn ($query) => $query->where('execution_context', 'production')->whereIn('production_stage_id', $production->keys());
    }

    private function base(Collection $production, string $type = 'all'): Builder
    {
        return MfgWorkOrder::query()->whereHas('operations', $this->visibleOperations($production))
            ->when($type === 'stock', fn ($q) => $q->where('erp_mfg_work_orders.source_type', 'stock'));
    }

    private function filtered(array $filters, Collection $production): Builder
    {
        $query = $this->base($production, $filters['type'] ?? 'all');
        $claimed = fn ($q) => $q->selectRaw('1')->from('erp_mfg_task_participants as display_owner')
            ->whereColumn('display_owner.work_order_id', 'erp_mfg_work_orders.id')
            ->where('display_owner.role', 'owner')
            ->where('display_owner.is_active', true);

        $status = $filters['status'] ?? 'all';
        if ($status === 'all') {
            // 原有“全部”包含未下达的计划工单，仍保留待技术确认和普通计划。
            $query->where('erp_mfg_work_orders.status', '!=', 'cancelled');
        } elseif ($status === 'blocked') {
            $query->where('erp_mfg_work_orders.status', 'planned')
                ->whereNotNull('erp_mfg_work_orders.block_reason')
                ->where('erp_mfg_work_orders.block_reason', 'regexp', '[^[:space:]]');
        } elseif ($status === 'paused') {
            $query->where('erp_mfg_work_orders.status', 'paused');
        } elseif ($status === 'wait') {
            $query->whereIn('erp_mfg_work_orders.status', self::STATES['wait'])->whereNotExists($claimed);
        } elseif ($status === 'accept') {
            $query->where(fn ($q) => $q->whereIn('erp_mfg_work_orders.status', self::STATES['accept'])
                ->orWhere(fn ($q) => $q->whereIn('erp_mfg_work_orders.status', self::STATES['wait'])->whereExists($claimed)));
        } else {
            $query->whereIn('erp_mfg_work_orders.status', self::STATES[$status] ?? self::STATES['wait']);
        }

        foreach (['create_from', 'create_to'] as $key) {
            if (! empty($filters[$key])) {
                $query->whereDate('erp_mfg_work_orders.created_at', $key === 'create_from' ? '>=' : '<=', $filters[$key]);
            }
        }
        if (! empty($filters['customer'])) {
            $like = '%'.$filters['customer'].'%';
            $query->where(fn ($q) => $q->where('erp_mfg_work_orders.customer_name', 'like', $like)
                ->orWhereHas('salesOrder', fn ($o) => $o
                    ->where('customer_name', 'like', $like)
                    ->orWhere('customer_name_snapshot', 'like', $like)
                    ->orWhere('contact_phone_snapshot', 'like', $like)
                    ->orWhere('contact_phone', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)));
        }
        if (! empty($filters['product_name'])) {
            $like = '%'.$filters['product_name'].'%';
            $query->where(fn ($q) => $q->where('erp_mfg_work_orders.product_name', 'like', $like)
                ->orWhere('erp_mfg_work_orders.sku_name', 'like', $like)
                ->orWhere('erp_mfg_work_orders.item_name', 'like', $like));
        }
        if (! empty($filters['order_no'])) {
            $like = '%'.$filters['order_no'].'%';
            $query->where(fn ($q) => $q->where('erp_mfg_work_orders.work_order_no', 'like', $like)
                ->orWhere('erp_mfg_work_orders.sales_order_no', 'like', $like));
        }

        $orderType = $filters['order_type'] ?? 'all';
        $urgent = fn ($q) => $q->where('erp_mfg_work_orders.is_urgent', true)
            ->orWhereHas('salesOrder', fn ($o) => $o->where('is_urgent', true)->orWhere('quickly', true));
        $delayed = fn ($q) => $q->whereHas('salesOrder', fn ($o) => $o->where('is_delay', true)->orWhere('delay', true));
        $customized = fn ($q) => $q->whereHas('salesOrder', fn ($o) => $o->where('is_customized', true)->orWhere('is_special_customized', true))
            ->orWhereExists(fn ($line) => $line->selectRaw('1')->from('erp_sales_order_lines as display_custom_line')
                ->whereColumn('display_custom_line.id', 'erp_mfg_work_orders.sales_order_line_id')
                ->where('display_custom_line.is_special_customized', true));

        if ($orderType === 'urgent') {
            $query->where($urgent);
        } elseif ($orderType === 'delayed') {
            $query->where($delayed);
        } elseif ($orderType === 'customized') {
            $query->where($customized);
        } elseif ($orderType === 'ordinary') {
            $query->whereNot($urgent)->whereNot($delayed)->whereNot($customized);
        }

        return $query;
    }

    /**
     * 双向扩展工单树 ID（向上找主工单，向下找所有半成品子工单与返工工单）。
     * @param int[] $seedIds
     * @return int[]
     */
    private function expandWorkOrderTreeIds(array $seedIds): array
    {
        $all = array_fill_keys(array_map('intval', array_filter($seedIds)), true);
        if (! $all) {
            return [];
        }

        // 向上追溯父工单
        $upFrontier = array_keys($all);
        for ($i = 0; $i < 4 && $upFrontier; $i++) {
            $parentIds = MfgWorkOrderLink::query()
                ->whereIn('child_work_order_id', $upFrontier)
                ->pluck('parent_work_order_id')
                ->merge(
                    MfgWorkOrder::query()
                        ->whereIn('id', $upFrontier)
                        ->whereNotNull('rework_of_work_order_id')
                        ->pluck('rework_of_work_order_id')
                )
                ->map(fn ($v) => (int) $v)
                ->filter()
                ->unique()
                ->all();

            $newUp = [];
            foreach ($parentIds as $pid) {
                if (! isset($all[$pid])) {
                    $all[$pid] = true;
                    $newUp[] = $pid;
                }
            }
            $upFrontier = $newUp;
        }

        // 如果父工单有关联销售订单，把同一销售订单下的其他主工单也纳入
        $soIds = MfgWorkOrder::query()
            ->whereIn('id', array_keys($all))
            ->whereNotNull('sales_order_id')
            ->pluck('sales_order_id')
            ->unique()
            ->all();
        if ($soIds) {
            foreach (MfgWorkOrder::query()->whereIn('sales_order_id', $soIds)->pluck('id') as $siblingId) {
                $all[(int) $siblingId] = true;
            }
        }

        // 向下展开全部子工单与返工工单
        $downFrontier = array_keys($all);
        for ($i = 0; $i < 4 && $downFrontier; $i++) {
            $childIds = MfgWorkOrderLink::query()
                ->whereIn('parent_work_order_id', $downFrontier)
                ->pluck('child_work_order_id')
                ->merge(
                    MfgWorkOrder::query()
                        ->whereIn('rework_of_work_order_id', $downFrontier)
                        ->pluck('id')
                )
                ->map(fn ($v) => (int) $v)
                ->filter()
                ->unique()
                ->all();

            $newDown = [];
            foreach ($childIds as $cid) {
                if (! isset($all[$cid])) {
                    $all[$cid] = true;
                    $newDown[] = $cid;
                }
            }
            $downFrontier = $newDown;
        }

        return array_keys($all);
    }

    /**
     * @return array{0: ?int, 1: int} [sales_order_id, root_work_order_id]
     */
    private function resolveGroupIdentity(MfgWorkOrder $wo): array
    {
        $cur = $wo;
        $rootId = (int) $wo->id;
        for ($i = 0; $i < 5 && $cur; $i++) {
            $rootId = (int) $cur->id;
            if ($cur->sales_order_id) {
                return [(int) $cur->sales_order_id, $rootId];
            }
            $parentId = MfgWorkOrderLink::query()->where('child_work_order_id', $cur->id)->value('parent_work_order_id')
                ?: $cur->rework_of_work_order_id;
            $cur = $parentId ? MfgWorkOrder::query()->find($parentId) : null;
        }
        if ($wo->sales_order_no) {
            $soId = DB::table('erp_sales_orders')->where('sales_order_no', $wo->sales_order_no)->value('id');
            if ($soId) {
                return [(int) $soId, $rootId];
            }
        }

        return [null, $rootId];
    }

    /**
     * @return array{0: ?int, 1: int}
     */
    private function resolveGroupIdentityWithMap(MfgWorkOrder $wo, Collection $workOrders, array $parentByChild): array
    {
        $cur = $wo;
        $rootId = (int) $wo->id;
        for ($i = 0; $i < 5 && $cur; $i++) {
            $rootId = (int) $cur->id;
            if ($cur->sales_order_id) {
                return [(int) $cur->sales_order_id, $rootId];
            }
            $pid = $parentByChild[$cur->id] ?? null;
            $cur = $pid ? $workOrders->get($pid) : null;
        }

        return [null, $rootId];
    }

    private function shipmentJobs(array $filters, Collection $shipment): Builder
    {
        $query = ShipmentPackingOperation::query()->from('erp_shipment_packing_operations as job')
            ->join('erp_sales_shipments as ship', 'ship.id', '=', 'job.shipment_id')
            ->join('erp_sales_shipment_packages as pkg', 'pkg.id', '=', 'job.package_id')
            ->join('erp_sales_orders as so', 'so.id', '=', 'ship.sales_order_id')
            ->whereIn('job.production_stage_id', $shipment->keys());
        $status = $filters['status'] ?? 'all';
        $cancelled = fn ($q) => $q->where('job.status', 'CANCELLED')->orWhere('ship.shipment_status', 'cancelled')
            ->orWhere('pkg.package_status', 'cancelled');
        if ($status === 'cancel') {
            $query->where($cancelled);
        } else {
            $query->whereNot($cancelled);
            match ($status) {
                'wait' => $query->whereIn('job.status', ['WAITING', 'READY'])->whereNull('job.owner_legacy_id'),
                'accept' => $query->where(fn ($q) => $q->whereIn('job.status', ['IN_PROGRESS', 'WAIT_QUALITY'])
                    ->orWhere(fn ($claimed) => $claimed->whereIn('job.status', ['WAITING', 'READY'])->whereNotNull('job.owner_legacy_id'))),
                'complete' => $query->where('job.status', 'COMPLETED'),
                'blocked', 'paused' => $query->whereRaw('0 = 1'),
                default => null,
            };
        }
        // 校验作业实际引用的内容和行。共箱时按作业 ID 去重，不能按包裹把未关联商品一并展示。
        $query->whereExists(function ($content) use ($filters, $status) {
            $content->selectRaw('1')->from('erp_shipment_packing_contents as c')
                ->join('erp_sales_shipment_lines as l', 'l.id', '=', 'c.shipment_line_id')
                ->whereColumn('c.package_id', 'job.package_id')->whereColumn('c.shipment_id', 'job.shipment_id')
                ->whereRaw('JSON_CONTAINS(job.packing_content_ids, JSON_ARRAY(c.id))');
            if ($status !== 'cancel') $content->whereNotIn('l.line_status', ['cancelled', 'replaced']);
            if (! empty($filters['product_name'])) {
                $like = '%'.$filters['product_name'].'%';
                $content->join('erp_sales_order_lines as ol', 'ol.id', '=', 'l.sales_order_line_id')
                    ->where(fn ($q) => $q->where('ol.product_name', 'like', $like)->orWhere('ol.item_name', 'like', $like)
                        ->orWhere('ol.sku_name', 'like', $like));
            }
        });
        foreach (['create_from', 'create_to'] as $key) {
            if (! empty($filters[$key])) $query->whereDate('job.created_at', $key === 'create_from' ? '>=' : '<=', $filters[$key]);
        }
        if (! empty($filters['order_no'])) {
            $like = '%'.$filters['order_no'].'%';
            $query->where(fn ($q) => $q->where('so.sales_order_no', 'like', $like)->orWhere('ship.shipment_no', 'like', $like)
                ->orWhere('pkg.package_no', 'like', $like));
        }
        if (! empty($filters['customer'])) {
            $like = '%'.$filters['customer'].'%';
            $query->where(fn ($q) => $q->where('so.customer_name_snapshot', 'like', $like)->orWhere('so.customer_name', 'like', $like)
                ->orWhere('so.contact_phone_snapshot', 'like', $like)->orWhere('so.contact_phone', 'like', $like)
                ->orWhere('so.customer_phone', 'like', $like));
        }
        $types = [
            'urgent' => fn ($q) => $q->where('so.is_urgent', true)->orWhere('so.quickly', true),
            'delayed' => fn ($q) => $q->where('so.is_delay', true)->orWhere('so.delay', true),
            'customized' => fn ($q) => $q->where('so.is_customized', true)->orWhere('so.is_special_customized', true),
        ];
        $type = $filters['order_type'] ?? 'all';
        if (isset($types[$type])) $query->where($types[$type]);
        if ($type === 'ordinary') {
            foreach ($types as $condition) $query->whereNot($condition);
        }

        return $query;
    }

    private function groupRows(Collection $groups, Collection $production, Collection $shipment, Builder $jobs): Collection
    {
        $rows = collect($this->buildOrderGroupRows($groups->whereNotNull('resolved_root_wo_id'), $production))
            ->keyBy('order_group_key');
        $salesIds = $groups->pluck('resolved_sales_order_id')->filter();
        if ($salesIds->isEmpty() || $shipment->isEmpty()) return $rows->values();

        $stageOrder = $shipment->keys()->flip();
        $operations = $jobs->whereIn('so.id', $salesIds)
            ->orderBy('ship.id')->orderBy('pkg.id')->orderBy('job.sequence')->orderBy('job.id')
            ->get(['job.id', 'job.shipment_id', 'job.package_id', 'job.sequence', 'job.operation_name_snapshot',
                'job.production_stage_id', 'job.stage_name_snapshot', 'job.stage_code_snapshot', 'job.packing_content_ids',
                'job.capabilities_snapshot', 'job.shipment_operation_type_snapshot', 'job.quality_mode_snapshot',
                'job.planned_base_qty', 'job.completed_base_qty', 'job.status', 'job.owner_legacy_id', 'job.quality_result',
                'ship.shipment_no', 'ship.shipment_status', 'pkg.package_no', 'pkg.package_status', 'so.id as sales_order_id',
                'so.sales_order_no', 'so.created_at as order_created_at', 'so.order_remark', 'so.logistics_requirement',
                'so.is_urgent', 'so.quickly', 'so.is_customized', 'so.is_special_customized', 'so.is_delay', 'so.delay'])
            ->sortBy(fn ($job) => $stageOrder[$job->production_stage_id]);
        if ($operations->isEmpty()) return $rows->values();

        $contents = DB::table('erp_shipment_packing_contents as c')
            ->join('erp_sales_shipment_lines as l', 'l.id', '=', 'c.shipment_line_id')
            ->leftJoin('erp_sales_order_lines as ol', 'ol.id', '=', 'l.sales_order_line_id')
            ->whereIn('c.id', $operations->flatMap(fn ($op) => $op->packing_content_ids ?? [])->unique())
            ->get(['c.id', 'c.package_id', 'l.line_status', 'ol.product_name', 'ol.item_name', 'ol.sku_name'])->keyBy('id');
        // 唯一来源和 SN 可追溯原工单。不能凭同一销售单或同一物料把所有工单挂到发货作业上。
        $links = $this->shippingLinks()->whereIn('display_job.id', $operations->pluck('id'))
            ->whereNotIn('display_line.line_status', ['cancelled', 'replaced'])
            ->get(['display_job.id', 'display_wo.work_order_no'])->groupBy('id');

        foreach ($operations->groupBy('sales_order_id') as $orderId => $orderJobs) {
            $key = 'so:'.$orderId;
            $order = $orderJobs->first();
            $row = $rows->get($key);
            if (! $row) {
                // 无生产工单的发货单只公开作业所需字段，不伪造工单编号或提供错误的工单详情入口。
                $tags = [];
                if ($order->is_urgent || $order->quickly) $tags[] = ['code' => 'urgent', 'label' => '加急'];
                if ($order->is_delay || $order->delay) $tags[] = ['code' => 'delayed', 'label' => '延迟'];
                if ($order->is_customized || $order->is_special_customized) $tags[] = ['code' => 'customized', 'label' => '定制'];
                $row = [
                    'order_group_key' => $key, 'source_type' => 'sales_order', 'source_label' => '销售订单',
                    'sales_order_id' => $orderId, 'sales_order_no' => $order->sales_order_no, 'display_order_no' => $order->sales_order_no,
                    'tags' => $tags ?: [['code' => 'ordinary', 'label' => '普通']],
                    'order_remark' => ScreenNoticePayload::safeText($order->order_remark),
                    'logistics_requirement' => ScreenNoticePayload::safeText($order->logistics_requirement),
                    'created_at' => $order->order_created_at, 'work_orders' => [], 'main_work_order_count' => 0, 'sub_work_order_count' => 0,
                ];
            }
            $row['shipment_operations'] = $orderJobs->map(function ($job) use ($shipment, $contents, $links) {
                $stage = $shipment[$job->production_stage_id];
                $lines = $contents->only($job->packing_content_ids ?? [])->where('package_id', $job->package_id)
                    ->whereNotIn('line_status', ['cancelled', 'replaced']);
                [$tone, $label] = match (true) {
                    $job->status === 'CANCELLED' || $job->shipment_status === 'cancelled' || $job->package_status === 'cancelled' => ['cancelled', '已取消'],
                    $job->status === 'COMPLETED' => ['completed', '已完成'],
                    $job->quality_result === 'failed' || $lines->contains('line_status', 'repair') => ['rework', '返修中'],
                    $job->status === 'WAIT_QUALITY' => ['in_progress', '待质检'],
                    $job->status === 'IN_PROGRESS' => ['in_progress', '进行中'],
                    $job->owner_legacy_id !== null => ['in_progress', '已接单'],
                    $job->status === 'READY' => ['pending', '待接单'],
                    default => ['pending', '待前序交接'],
                };
                return [
                    'id' => (int) $job->id, 'shipment_id' => (int) $job->shipment_id, 'shipment_no' => $job->shipment_no,
                    'package_id' => (int) $job->package_id, 'package_no' => $job->package_no, 'sequence' => (int) $job->sequence,
                    'execution_context' => 'shipment', 'stage_id' => $stage['id'], 'stage_code' => $job->stage_code_snapshot ?: $stage['code'],
                    'stage_name' => ScreenNoticePayload::safeText($job->stage_name_snapshot) ?: $stage['name'],
                    'operation_name' => ScreenNoticePayload::safeText($job->operation_name_snapshot),
                    'capabilities' => ShipmentOperationCapabilities::fromPackingOperation($job),
                    'status' => $job->status, 'status_code' => $tone, 'tone' => $tone, 'status_label' => $label,
                    'planned' => $this->qty((float) $job->planned_base_qty), 'completed' => $this->qty((float) $job->completed_base_qty),
                    'product_name' => $lines->map(fn ($line) => ScreenNoticePayload::safeText($line->sku_name ?: $line->product_name ?: $line->item_name))
                        ->filter()->unique()->implode('、'),
                    'work_order_nos' => $links->get($job->id, collect())->pluck('work_order_no')->unique()->values()->all(),
                ];
            })->values()->all();
            $rows->put($key, $row);
        }

        return $groups->map(fn ($group) => $rows->get($group->group_key))->filter()->values();
    }

    private function shippingLinks()
    {
        return DB::table('erp_mfg_work_orders as display_wo')
            ->join('erp_shipment_packing_contents as display_content', function ($join) {
                $join->on('display_content.item_id', '=', 'display_wo.item_id')->where(function ($link) {
                    $link->whereExists(fn ($q) => $q->selectRaw('1')->from('erp_mfg_work_order_units as display_unit')
                        ->whereColumn('display_unit.work_order_id', 'display_wo.id')->whereNotNull('display_unit.inventory_serial_id')
                        ->whereRaw("JSON_CONTAINS(display_content.serial_snapshot, JSON_ARRAY(display_unit.inventory_serial_id), '$.inventory_serial_ids')"))
                        ->orWhereRaw("(COALESCE(JSON_LENGTH(display_content.serial_snapshot, '$.inventory_serial_ids'), 0) = 0
                            AND JSON_LENGTH(display_content.source_snapshot) = 1
                            AND JSON_UNQUOTE(JSON_EXTRACT(display_content.source_snapshot, '$[0].source_origin')) = 'mfg_production'
                            AND JSON_EXTRACT(display_content.source_snapshot, '$[0].work_order_id') = display_wo.id)");
                });
            })->join('erp_shipment_packing_operations as display_job', function ($join) {
                $join->on('display_job.package_id', '=', 'display_content.package_id')
                    ->on('display_job.shipment_id', '=', 'display_content.shipment_id')
                    ->whereRaw('JSON_CONTAINS(display_job.packing_content_ids, JSON_ARRAY(display_content.id))');
            })->join('erp_sales_shipment_lines as display_line', 'display_line.id', '=', 'display_content.shipment_line_id');
    }

    private function drawings(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return MfgDrawing::query()
            ->whereIn('work_order_id', $ids)
            ->where('status', 'active')
            // 免登录看板只放行公开工单目录。OSS 同时存放 CRM 和版本库的私有图纸，不能按盘名全部放行。
            ->where(fn (Builder $q) => $q->where('storage_disk', 'public')
                ->orWhere(fn (Builder $oss) => $oss->where('storage_disk', 'oss')
                    ->where('storage_path', 'like', WorkOrderDrawingService::PUBLIC_DIRECTORY.'%')))
            ->get(['id', 'work_order_id', 'drawing_name', 'original_name', 'url', 'storage_disk', 'storage_path', 'mime_type', 'version_no', 'uploaded_by', 'uploaded_at'])
            ->groupBy('work_order_id')
            ->map(function ($rows) {
                return $rows->map(function ($d) {
                    $url = $this->normalizeFileUrl(str_starts_with((string) $d->url, '/api/v1/erp/production/technical-drawings/') ? null : $d->url,
                        $d->storage_path, $d->storage_disk);
                    if (! $url) {
                        return null;
                    }
                    return [
                        'id' => 'wo-drawing-'.$d->id,
                        'name' => $d->drawing_name ?: $d->original_name ?: basename((string) parse_url($url, PHP_URL_PATH)),
                        'url' => $url,
                        'mime_type' => $d->mime_type,
                        'version' => $d->version_no ? 'V'.$d->version_no : null,
                        'uploaded_by' => $d->uploaded_by,
                        'updated_at' => $d->uploaded_at?->toDateTimeString(),
                    ];
                })->filter()->unique('url')->values()->all();
            })
            ->all();
    }

    /** 签发与取件使用相同范围。即使签名仍有效，撤下图纸、取消订单或撤销车间工单都应立即生效。 */
    private function publicAttachments(): Builder
    {
        $orders = MfgWorkOrder::query()->selectRaw('1')->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereColumn('erp_mfg_work_orders.sales_order_id', 'erp_sales_orders.id')
                ->orWhere(fn ($byNo) => $byNo->whereNull('erp_mfg_work_orders.sales_order_id')
                    ->where('erp_mfg_work_orders.sales_order_no', '!=', '')
                    ->whereColumn('erp_mfg_work_orders.sales_order_no', 'erp_sales_orders.sales_order_no')));
        return SalesOrderAttachment::query()->where('status', 'active')->whereNull('deleted_at')
            ->whereIn('attachment_type', self::PUBLIC_ATTACHMENT_TYPES)
            ->whereHas('order', fn ($q) => $q->whereIn('order_status', ['confirmed', 'closed'])
                ->whereExists($orders->toBase()))
            ->where(fn ($q) => $q->where(fn ($order) => $order->where('attachment_scope', 'order')->whereNull('sales_order_line_id'))
                ->orWhere(fn ($line) => $line->where('attachment_scope', 'line')->whereHas('line', fn ($l) => $l
                    ->whereColumn('erp_sales_order_lines.sales_order_id', 'erp_sales_order_attachments.sales_order_id')
                    ->where('line_status', '!=', 'removed'))));
    }

    private function isPublicAttachment(SalesOrderAttachment $attachment): bool
    {
        // 数据库排序规则不区分大小写，PHP 再按原码精确匹配。订单级“其他”只允许图片。
        return in_array($attachment->attachment_type, self::PUBLIC_ATTACHMENT_TYPES, true)
            && ($attachment->attachment_scope !== 'order' || $attachment->attachment_type !== 'other'
                || str_starts_with((string) $attachment->mime_type, 'image/'));
    }

    public function attachment(int $id): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $attachment = $this->publicAttachments()->findOrFail($id);
        abort_unless($this->isPublicAttachment($attachment), 404);
        return SalesOrderAttachmentService::response($attachment, true);
    }

    private function salesOrderAttachments(array $salesOrderIds): array
    {
        if (!$salesOrderIds) return [];
        $rows = $this->publicAttachments()->whereIn('sales_order_id', $salesOrderIds)->orderBy('id')->get();
        $map = [];
        $expires = now()->addHours(12);
        foreach ($rows as $att) {
            if (!$this->isPublicAttachment($att)) continue;
            // 同源相对签名不依赖代理改写前的 Host，不能回退为存储桶或 public 目录直链。
            $url = URL::temporarySignedRoute('erp.display.assembly.attachment', $expires, ['id' => $att->id], absolute: false);
            $item = [
                'id' => 'so-att-'.$att->id,
                'name' => $att->original_name ?: basename((string) parse_url($url, PHP_URL_PATH)),
                'url' => $url,
                'mime_type' => $att->mime_type,
                'version' => $att->version_no ? 'V'.$att->version_no : null,
                'uploaded_by' => $att->uploaded_by,
                'updated_at' => $att->uploaded_at?->toDateTimeString(),
            ];
            if ($att->attachment_scope === 'line' && $att->sales_order_line_id) {
                $map[(int) $att->sales_order_id]['lines'][(int) $att->sales_order_line_id][] = $item;
            } else {
                $map[(int) $att->sales_order_id]['order'][] = $item;
            }
        }

        return $map;
    }

    private function legacyRow(
        MfgWorkOrder $wo,
        array $salespeople,
        array $drawings = [],
        ?SalesOrder $resolvedOrder = null,
        array $orderAttMap = []
    ): array {
        $order = $resolvedOrder ?: $wo->salesOrder;
        $line = $order?->lines->firstWhere('id', $wo->sales_order_line_id);
        $data = $order?->toArray() ?? [];
        $tags = [];
        if ($wo->is_urgent || $order?->is_urgent || $order?->quickly) {
            $tags[] = ['code' => 'urgent', 'label' => '加急'];
        }
        if ($order?->is_delay || $order?->delay) {
            $tags[] = ['code' => 'delayed', 'label' => '延迟'];
        }
        if ($order?->is_customized || $order?->is_special_customized || $line?->is_special_customized) {
            $tags[] = ['code' => 'customized', 'label' => '定制'];
        }
        if (! $tags) {
            $tags[] = ['code' => 'ordinary', 'label' => '普通'];
        }

        $here = $wo->units->whereIn('status', ['waiting', 'in_progress', 'rework'])->pluck('current_operation_id')->filter()->unique();
        $current = $wo->operations->whereIn('id', $here);
        $stages = ($current->isEmpty() ? $wo->operations : $current)
            ->map(fn ($op) => ScreenNoticePayload::safeText($op->stage_name ?: $op->operation_name))->filter()->unique()->values()->all();

        $snapshot = $this->snapshot($data);
        $products = $snapshot['products'];
        $matchedProduct = $line ? collect($products)->firstWhere('id', $line->id) : null;
        $config = $matchedProduct ? Arr::only($matchedProduct, self::CONFIG_FIELDS) : $this->publicConfig($wo->bom_snapshot);
        $options = array_column($config['bom_option_items'], 'text', 'code');
        $requirement = ScreenNoticePayload::safeText($wo->special_requirement);
        $deviceName = ScreenNoticePayload::safeText($wo->product_name ?: $wo->item_name);
        if (! $order) {
            $products = [[
                'id' => $wo->id,
                'name' => $deviceName,
                'quantity' => $wo->planned_qty,
                'unit' => $wo->unit_name,
                'remark' => $config['bom_options_text']
                    ? collect([$requirement, $config['bom_options_text']])->filter(fn ($part) => filled($part))->unique()->implode("\n")
                    : $requirement,
                'attachments' => $drawings,
            ] + $config];
        } else {
            foreach ($products as &$product) {
                $lineId = $product['id'] ?? null;
                $extraLineAtts = $lineId ? ($orderAttMap['lines'][$lineId] ?? []) : [];
                $extraWoAtts = ($lineId === $wo->sales_order_line_id) ? $drawings : [];
                $product['attachments'] = collect(array_merge($product['attachments'] ?? [], $extraLineAtts, $extraWoAtts))
                    ->unique('url')
                    ->values()
                    ->all();
            }
            unset($product);
        }

        return [
            'id' => $wo->id,
            'work_order_no' => $wo->work_order_no,
            'sales_order_id' => $order?->id ?: $wo->sales_order_id,
            'sales_order_no' => $order?->sales_order_no ?: $wo->sales_order_no,
            'status_label' => $this->displayStatus($wo),
            ...$this->alertFields($wo),
            'tags' => $tags,
            'production_remarks' => [
                'welding' => null,
                'process' => $requirement,
                'logistics' => ScreenNoticePayload::safeText($order?->logistics_requirement),
            ],
            'salesperson' => $salespeople[(int) $order?->sales_user_legacy_id]['display_name'] ?? null,
            'customer_name' => $snapshot['customer_name'] ?: $wo->customer_name,
            'customer_phone' => $snapshot['customer_phone'],
            'device_name' => $deviceName,
            'quantity' => $wo->planned_qty,
            'unit' => $wo->unit_name,
            'order_note' => collect([
                $snapshot['order_note'],
                ScreenNoticePayload::safeText($wo->remark),
                $requirement ? '工单特殊要求：'.$requirement : null,
            ])->filter()->unique()->implode("\n") ?: null,
            'need_pump_label' => $options['need_pump'] ?? $this->pumpLabel($wo->sales_order_line_id ? $line?->need_pump : $order?->need_pump),
            'electric_label' => $options['electric'] ?? ScreenNoticePayload::safeText($line?->electric ?: $order?->electric),
            'platform_name' => $order?->sales_channel_name_snapshot ?: $order?->platform,
            'address' => $snapshot['address'],
            'stage_name' => implode('、', $stages),
            'created_at' => ($order?->created_at ?? $wo->created_at)?->toIso8601String(),
            'products' => $products,
        ] + $config;
    }

    private function snapshot(array $data, array $lineFiles = []): array
    {
        return [
            'customer_name' => ($data['customer_name_snapshot'] ?? null) ?: ($data['customer_name'] ?? null),
            'customer_phone' => ($data['contact_phone_snapshot'] ?? null) ?: (($data['contact_phone'] ?? null) ?: ($data['customer_phone'] ?? null)),
            'address' => ($data['full_address'] ?? null) ?: (($data['address'] ?? null) ?: data_get($data, 'shipping_address_snapshot.full_address')),
            'order_note' => ScreenNoticePayload::safeText((string) (($data['order_remark'] ?? null) ?: ($data['remark'] ?? ''))),
            'products' => collect($data['lines'] ?? [])
                ->reject(fn ($line) => ($line['line_status'] ?? null) === 'removed')
                ->map(fn ($line) => $this->product($line, $lineFiles[$line['id'] ?? 0] ?? []))->values()->all(),
        ];
    }

    private function pumpLabel(mixed $value): ?string
    {
        return match ($value) {
            true, 1, '1' => '需要控制原水泵',
            false, 0, '0' => '无需控制原水泵',
            default => null,
        };
    }

    private function publicConfig(mixed $snapshot, ?string $electric = null, ?bool $needPump = null): array
    {
        $config = BomOptionDisplay::fromSnapshot($snapshot, $electric, $needPump);
        if (! $config['bom_option_items']) {
            $config['config_summary'] = ScreenNoticePayload::safeText($config['config_summary']);
            return $config;
        }

        // 动态选配的编码、名称和值都可能来自原订单。敏感选项必须整体丢弃，不能只隐藏标签、留下裸数值。
        $items = array_values(array_filter($config['bom_option_items'], static function (array $item): bool {
            foreach ($item as $part) {
                if (ScreenNoticePayload::safeText($part) !== $part) return false;
            }
            return true;
        }));
        $summary = implode(' · ', array_column($items, 'text')) ?: null;

        return ['bom_option_items' => $items, 'bom_options_text' => $summary, 'config_summary' => $summary];
    }

    private function product(array $line, array $lineFiles): array
    {
        $config = $this->publicConfig($line['configuration_snapshot'] ?? null, $line['electric'] ?? null, $line['need_pump'] ?? null);
        $parts = array_column($config['bom_option_items'], 'text') ?: [
            filled($line['electric'] ?? null) ? '电压：'.$line['electric'] : null,
            $this->pumpLabel($line['need_pump'] ?? null),
        ];
        $remark = collect([
            $line['remark'] ?? null,
            $line['customization_description'] ?? data_get($line, 'configuration_snapshot.special_custom_description'),
            ...$parts,
        ])->filter(fn ($part) => filled($part))->unique()->implode("\n") ?: null;

        return [
            'id' => $line['id'] ?? null,
            'name' => ScreenNoticePayload::safeText($line['product_name'] ?? $line['item_name'] ?? $line['sku_name'] ?? null),
            'quantity' => $line['order_qty'] ?? null,
            'unit' => $line['unit_name_snapshot'] ?? null,
            'remark' => ScreenNoticePayload::safeText($remark),
            'attachments' => $this->snapshotAttachments($line, $lineFiles),
        ] + $config;
    }

    private function snapshotAttachments(array $line, array $lineFiles): array
    {
        if (!$lineFiles) return [];
        // 历史快照可能保留公有地址或合同引用，只认仍属于本行、当前可公开的附件 ID。
        $files = array_merge(
            (array) ($line['attachments'] ?? []),
            (array) data_get($line, 'technical_attachment_snapshot.files', []),
            (array) data_get($line, 'drawing_snapshot.files', [])
        );
        $ids = [];
        foreach ($files as $file) {
            if (!is_array($file) || ($file['status'] ?? 'active') !== 'active') continue;
            $id = $file['attachment_id'] ?? $file['id'] ?? null;
            if (is_numeric($id)) $ids['so-att-'.$id] = true;
        }
        return array_values(array_filter($lineFiles, fn ($file) => isset($ids[$file['id']])));
    }

    private function normalizeFileUrl(?string $url, ?string $storagePath, ?string $disk): ?string
    {
        if ($disk === 'oss') {
            $url = WorkOrderDrawingService::ossPreviewUrl($storagePath, $url);
        }
        $candidate = trim((string) $url);
        if ($candidate === '' && $storagePath && $disk === 'public') {
            $candidate = Storage::disk('public')->url($storagePath);
        }
        if ($candidate === '') {
            return null;
        }
        if ($disk !== 'oss' && (str_starts_with($candidate, '/storage/') || str_starts_with($candidate, 'storage/'))) {
            $candidate = url('/'.ltrim($candidate, '/'));
        }
        if (! filter_var($candidate, FILTER_VALIDATE_URL)) {
            return null;
        }
        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $candidate : null;
    }

    private function dueHint(?string $dueDate, Collection $woNodes): ?string
    {
        $allDone = $woNodes->isNotEmpty() && $woNodes->every(fn ($w) => in_array($w['status'], ['completed', 'closed'], true));
        if ($allDone) {
            return '已完工';
        }
        if (! $dueDate) {
            return null;
        }
        $today = now()->startOfDay();
        $target = \Illuminate\Support\Carbon::parse($dueDate)->startOfDay();
        $diff = (int) $today->diffInDays($target, false);
        if ($diff < 0) {
            return '逾期 '.abs($diff).' 天';
        }
        if ($diff === 0) {
            return '今日交期';
        }
        return '剩余 '.$diff.' 天';
    }

    private function isOverdue(?string $dueDate, Collection $woNodes): bool
    {
        $allDone = $woNodes->isNotEmpty() && $woNodes->every(fn ($w) => in_array($w['status'], ['completed', 'closed', 'cancelled'], true));
        if ($allDone || ! $dueDate) {
            return false;
        }
        return \Illuminate\Support\Carbon::parse($dueDate)->startOfDay()->lt(now()->startOfDay());
    }

    private function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
    }
}
