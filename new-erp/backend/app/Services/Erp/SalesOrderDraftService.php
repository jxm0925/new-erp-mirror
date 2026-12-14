<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\SalesOrderLog;
use App\Models\Erp\SalesOrderVersion;
use App\Services\Erp\Crm\CrmOpportunityOrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SalesOrderDraftService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly SalesOrderSnapshotService $snapshots,
        private readonly SalesOrderLineService $lines,
        private readonly SalesOrderAttachmentService $attachments,
        private readonly SalesOrderAmountService $amounts,
        private readonly SalesOrderStateCoordinator $orderStates,
    ) {
    }

    public function create(array $payload, string $operator, ?object $actor = null): SalesOrder
    {
        return DB::transaction(function () use ($payload, $operator, $actor) {
            $command = $this->beginCreation($payload, $actor);
            if ($command instanceof SalesOrder) return $command;
            [$header, $lines, $deletedLineIds, $draftToken, $platformPaid] = $this->split($payload);
            $opportunityId = $header['opportunity_id'] ?? null;
            app(SalesOrderVisibilityService::class)->prepareCreation($header, $actor);
            $reservationToken = $header['reservation_token'] ?? null;
            $creationSessionId = $header['creation_session_id'] ?? null;
            unset($header['reservation_token'], $header['creation_session_id']);
            if (!$reservationToken && $creationSessionId) {
                // 预占响应丢失时原编号可能已分配。按同一账号和会话取回或补占，随后与订单一起消费。
                $reservationToken = $this->numbers->reserve('sales_order', $creationSessionId,
                    $header['created_by_legacy_id'], '/sales/orders/create')->reservation_token;
            }
            // 先确定系统编号，再读取业务快照，确保首次衔接能看见最新提交的旧单号。
            $number = $reservationToken
                ? $this->numbers->reservedNumber($reservationToken, 'sales_order', $header['created_by_legacy_id'] ?? null, $creationSessionId)
                : $this->numbers->next('sales_order');
            $header = $this->normalize($header, null, $actor);
            unset($header['opportunity_id']);
            $header['sales_order_no'] = $number;
            $header['order_status'] = 'draft';
            $header['confirm_status'] = 'unconfirmed';
            $header['fulfillment_status'] = 'pending';
            $header['production_confirm_status'] = 'not_entered';
            $header['shipment_status'] = 'not_shipped';

            $order = SalesOrder::create($header);
            app(CrmOpportunityOrderService::class)->attachNew($order, $opportunityId, $actor);
            app(SalesOrderVisibilityService::class)->recordCreation($order, $actor);
            if ($reservationToken) {
                $this->numbers->consume(
                    $reservationToken,
                    'sales_order',
                    $order->sales_order_no,
                    $header['created_by_legacy_id'] ?? null,
                    'sales_order',
                    $order->id
                );
            }
            $this->lines->sync($order, $lines, $deletedLineIds, $draftToken, $operator, actor: $actor);
            $this->attachments->bindOrderDraft($order->id, $draftToken);
            $order = $this->amounts->refresh($order);
            if ($platformPaid !== null) app(SalesOrderPlatformPaymentService::class)->update($order, $platformPaid, $actor);
            $this->orderStates->handle(SalesOrderStateCoordinator::ORDER_TERMS_CHANGED, $order);
            $this->recordVersion($order, 'create', null, $order->fresh('lines')->toArray(), $operator);
            $this->recordLog($order, 'create', null, 'draft', '新增销售订单草稿', $operator);
            DB::table('erp_warehouse_commands')->where('id', $command)->update([
                'aggregate_id' => $order->id, 'status' => 'SUCCEEDED', 'updated_at' => now(),
                'response' => json_encode(['id' => $order->id], JSON_THROW_ON_ERROR),
            ]);

            return $order->fresh($this->relations());
        }, 5);
    }

    /** 与建单共用事务。先占唯一键，再取号、处理附件和商机，避免重试消费两次或被已消费的预占号拦截。 */
    private function beginCreation(array $payload, ?object $actor): int|SalesOrder
    {
        $actorId = (int) ($actor->legacy_id ?? 0);
        abort_unless($actorId > 0, 401, '请先登录 ERP。');
        $session = $payload['creation_session_id'] ?? $payload['reservation_token'] ?? $payload['draft_token'] ?? null;
        abort_if(blank($session), 422, '新建会话已失效，请重新打开新增页面。');
        $action = 'sales.order.create';
        $key = $action.':'.$actorId.':'.hash('sha256', strtolower($session));
        // 不复制联系人、金额等业务数据到仓管命令表。对象键排序，订单行及附件列表仍保留原顺序。
        unset($payload['created_by']);
        $hash = hash('sha256', json_encode($this->canonicalPayload($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        try {
            return DB::table('erp_warehouse_commands')->insertGetId([
                'client_command_id' => $key, 'action' => $action, 'actor_legacy_id' => $actorId, 'aggregate_id' => 0,
                'request_hash' => $hash, 'request_payload' => '{}', 'status' => 'PROCESSING',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $error) {
            $command = DB::table('erp_warehouse_commands')->where('client_command_id', $key)->sharedLock()->first();
            if (!$command) throw $error;
            abort_unless($command->action === $action && (int) $command->actor_legacy_id === $actorId
                && hash_equals($command->request_hash, $hash), 409, '该新建会话已保存过其他内容，请在订单列表核对原草稿。');
            abort_unless($command->status === 'SUCCEEDED', 409, '订单正在保存，请稍后按原内容重试。');
            $query = SalesOrder::query()->whereKey($command->aggregate_id);
            app(SalesOrderVisibilityService::class)->apply($query, $actor);
            $order = $query->sharedLock()->first();
            abort_unless($order && $order->order_status === 'draft', 409, '原草稿已变更或不可访问，请在订单列表核对。');
            app(CrmOpportunityOrderService::class)->assertDraftWrite($order, $actor);
            return $order->load($this->relations());
        }
    }

    private function canonicalPayload(array $values): array
    {
        if (!array_is_list($values)) ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) $values[$key] = $this->canonicalPayload($value);
        }
        return $values;
    }

    public function update(SalesOrder $order, array $payload, string $operator, ?object $actor = null): SalesOrder
    {
        $order->assertCurrentBusiness();
        abort_if($order->order_status !== 'draft', 422, '只有草稿订单允许直接编辑');
        abort_if($order->shipment_status !== 'not_shipped', 422, '已有发货记录的订单不能编辑草稿');

        return DB::transaction(function () use ($order, $payload, $operator, $actor) {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            abort_if($order->order_status !== 'draft', 422, 'Only draft orders can be edited directly.');
            abort_if($order->shipment_status !== 'not_shipped', 422, 'Orders with shipments cannot be edited as drafts.');
            $before = $order->fresh(['lines', 'attachments'])->toArray();
            [$header, $lines, $deletedLineIds, $draftToken, $platformPaid] = $this->split($payload);
            // Number reservations belong to the create-page lifecycle. They are
            // accepted in the shared form payload, but are not sales-order columns
            // and must never be persisted while editing an existing draft.
            unset($header['reservation_token'], $header['creation_session_id'], $header['created_by_legacy_id'], $header['created_by']);
            app(CrmOpportunityOrderService::class)->guardOrderUpdate($order, $header, $actor);
            $header = $this->normalize($header, $order, $actor);
            unset($header['sales_order_no']);
            // 草稿也可能已有预收核销，换客户同样要先由财务撤销核销。
            app(SalesOrderEditImpactService::class)->assertCustomerChangeAllowed($order, $header['customer_id'] ?? null);
            app(SalesOrderConfirmedDrawingService::class)->assertCustomer($order, $lines, (int) ($header['customer_id'] ?? $order->customer_id), $deletedLineIds);
            $header = app(SalesCostVisibilityService::class)->preserveStoredCosts($header, $order->attributesToArray());
            $header['order_status'] = 'draft';
            $header['confirm_status'] = 'unconfirmed';
            $header['fulfillment_status'] = 'pending';
            $header['production_confirm_status'] = 'not_entered';
            $header['shipment_status'] = 'not_shipped';

            $order->update($header);
            $this->lines->sync($order, $lines, $deletedLineIds, $draftToken, $operator, actor: $actor);
            $this->attachments->bindOrderDraft($order->id, $draftToken);
            $order = $this->amounts->refresh($order);
            if ($platformPaid !== null) app(SalesOrderPlatformPaymentService::class)->update($order, $platformPaid, $actor);
            $this->orderStates->handle(SalesOrderStateCoordinator::ORDER_TERMS_CHANGED, $order);
            $after = $order->fresh('lines')->toArray();
            $this->recordVersion($order, 'update', $before, $after, $operator);
            $this->recordLog($order, 'update', 'draft', 'draft', '编辑销售订单草稿', $operator);

            return $order->fresh($this->relations());
        });
    }

    public function delete(SalesOrder $order, string $operator, ?object $actor = null): void
    {
        abort_if($order->order_status !== 'draft', 422, '只有草稿订单允许删除');
        abort_if($order->fulfillments()->exists(), 422, '订单已产生库存、生产或交付记录，不能删除');
        abort_if(DB::table('erp_inventory_reservations')->where('source_order_id', $order->id)->exists(), 422, '订单已产生库存占用，不能删除');

        DB::transaction(function () use ($order, $operator, $actor) {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertDraftDeletable($order);
            app(CrmOpportunityOrderService::class)->deleteDraftLink($order, $actor);
            $attachments = SalesOrderAttachment::query()
                ->where('sales_order_id', $order->id)
                ->lockForUpdate()
                ->get(['id', 'storage_disk', 'storage_path']);
            SalesOrderAttachment::query()->whereKey($attachments->pluck('id'))->delete();
            $files = $attachments->map(fn (SalesOrderAttachment $attachment) => [
                'disk' => $attachment->storage_disk,
                'path' => $attachment->storage_path,
            ])->all();
            DB::afterCommit(function () use ($files): void {
                foreach ($files as $file) {
                    if (!$file['path']) continue;
                    try {
                        Storage::disk($file['disk'] ?: config('filesystems.default'))->delete($file['path']);
                    } catch (\Throwable $error) {
                        report($error);
                    }
                }
            });
            $this->recordLog($order, 'delete_draft', 'draft', 'deleted', '删除销售订单草稿', $operator);
            $order->lines()->delete();
            $order->delete();
        });
    }

    public function submitForConfirmation(SalesOrder $order, string $operator, ?object $actor = null): SalesOrder
    {
        abort_if($order->order_status !== 'draft', 422, '只有草稿订单可以提交确认');
        abort_if($order->confirm_status === 'pending_confirmation', 422, '订单已提交确认，请勿重复提交');
        $order->load(['lines.sku', 'lines.attachments']);
        abort_if($order->lines->isEmpty(), 422, '销售订单至少需要一行明细');
        SalesOrderFulfillmentPolicy::assertConfirmationRequirements($order);

        foreach ($order->lines as $line) {
            $priceProblem = SalesOrderFulfillmentPolicy::priceMessage($line->line_type, $line->unit_price, $line->line_no);
            abort_if($priceProblem !== null, 422, (string) $priceProblem);
            $sku = $line->sku;
            abort_if(!$sku, 422, "订单行 {$line->line_no} 的 SKU 已不存在");
            abort_if(
                $sku->electric_mode === 'required' && blank($line->electric),
                422,
                "订单行 {$line->line_no} 必须填写电压"
            );
            abort_if(
                $sku->need_pump_mode === 'required' && is_null($line->need_pump),
                422,
                "订单行 {$line->line_no} 必须选择原水泵控制"
            );
            if ($line->is_special_customized) {
                // 销售确认只要求说明，协议和图纸可后续补充。
                abort_if(
                    blank($line->customization_description),
                    422,
                    "订单行 {$line->line_no} 缺少特殊定制说明"
                );
            }
        }

        return DB::transaction(function () use ($order, $operator, $actor) {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertDraftConfirmationGate($order);
            app(CrmOpportunityOrderService::class)->beforeSubmit($order, $actor);
            $before = $order->fresh('lines')->toArray();
            $order->update(['confirm_status' => 'pending_confirmation']);
            $after = $order->fresh('lines')->toArray();
            $this->recordVersion($order, 'submit_confirmation', $before, $after, $operator);
            $this->recordLog(
                $order,
                'submit_confirmation',
                'unconfirmed',
                'pending_confirmation',
                '销售订单草稿已通过确认前校验，等待下一阶段正式确认',
                $operator
            );

            return $order->fresh($this->relations());
        });
    }

    /** 第五阶段只允许预校验，不变更订单状态或创建下游单据。 */
    public function precheckConfirmation(SalesOrder $order): array
    {
        $order->load(['lines.sku', 'lines.attachments']);
        $checks = [];
        $add = static function (string $code, bool $passed, string $passedMessage, string $blockedMessage, ?string $field = null) use (&$checks): void {
            $checks[] = array_filter([
                'code' => $code,
                'status' => $passed ? 'passed' : 'blocked',
                'message' => $passed ? $passedMessage : $blockedMessage,
                'field' => $field,
            ], static fn ($value) => $value !== null);
        };
        $requirements = SalesOrderFulfillmentPolicy::confirmationRequirements($order->attributesToArray(), $order->lines->map(fn ($line) => $line->getAttributes())->all());
        $add('DRAFT_STATUS', $order->order_status === 'draft', '订单处于草稿状态', '订单状态不是草稿，不能执行确认前检查', 'order_status');
        $add('CUSTOMER_COMPLETE', $requirements['customer_complete'] && $requirements['shipping_complete'], $requirements['requires_delivery'] ? '客户及收货信息完整' : '客户及联系信息完整', '客户名称、联系电话或实物收货地址不完整', 'customer');
        $platformProblem = app(SalesTradePlatformService::class)->problem($order->trade_type ?: 'domestic', $order->platform, $order->platform2);
        $add('TRADE_PLATFORM', $platformProblem === null, '成交平台已选择', (string) $platformProblem, 'platform');
        if ($order->channel_type_snapshot === 'online_platform') {
            $add('ORIGINAL_ORDER_NO', SalesTradePlatformService::originalOrderNumber($order) !== null, '已填写原始单号', SalesTradePlatformService::ORIGINAL_NUMBER_REQUIRED, 'origin_order_no');
        }
        $add('ORDER_LINES_REQUIRED', $order->lines->isNotEmpty(), '订单明细已填写', '订单至少需要一行明细', 'lines');
        $add('ORDER_AMOUNT_NOT_NEGATIVE', round((float) $order->lines->sum(fn ($line) => (float) ($line->amount_incl_tax ?? $line->amount)) + (float) $order->freight_amount, 2) >= 0,
            '订单金额正确', '扣减项（红包、优惠）合计不能超过商品金额，订单金额不能小于 0', 'lines');
        foreach ($order->lines as $line) {
            $prefix = "LINE_{$line->line_no}_";
            $priceProblem = SalesOrderFulfillmentPolicy::priceMessage($line->line_type, $line->unit_price, $line->line_no);
            $add($prefix.'UNIT_PRICE', $priceProblem === null, "第 {$line->line_no} 行单价正确", (string) $priceProblem, "lines.{$line->line_no}.unit_price");
            $sku = $line->sku;
            $add($prefix.'SKU_EXISTS', (bool) $sku, "第 {$line->line_no} 行 SKU 有效", "第 {$line->line_no} 行 SKU 无效或已停用", "lines.{$line->line_no}.sku_id");
            if (!$sku) continue;
            $add($prefix.'ELECTRIC', $sku->electric_mode !== 'required' || filled($line->electric), "第 {$line->line_no} 行电压配置符合 SKU 要求", "第 {$line->line_no} 行必须填写电压", "lines.{$line->line_no}.electric");
            $add($prefix.'PUMP', $sku->need_pump_mode !== 'required' || !is_null($line->need_pump), "第 {$line->line_no} 行原水泵控制配置符合 SKU 要求", "第 {$line->line_no} 行必须选择原水泵控制", "lines.{$line->line_no}.need_pump");
            if (!$line->is_special_customized) continue;
            $add($prefix.'DESCRIPTION', filled($line->customization_description), "第 {$line->line_no} 行特殊定制说明已填写", "第 {$line->line_no} 行缺少特殊定制说明", "lines.{$line->line_no}.customization_description");
        }
        return ['passed' => collect($checks)->every(fn (array $check) => $check['status'] === 'passed'), 'checks' => $checks, 'downstream_created' => false, 'message' => '当前仅进行确认前检查，不改变订单状态，不生成下游单据。'];
    }

    private function assertDraftDeletable(SalesOrder $order): void
    {
        $order->assertCurrentBusiness();
        abort_if($order->order_status !== 'draft' || $order->confirmed_at !== null
            || $order->confirm_status === 'pending_confirmation', 422, '只有未确认、未进入待审核状态的销售订单草稿可以删除。');
        abort_if($order->fulfillments()->exists(), 422, '订单已产生库存、生产或交付记录，不能删除。');
        abort_if(DB::table('erp_inventory_reservations')->where('source_order_id', $order->id)->exists(), 422, '订单已产生库存占用，不能删除。');
        $financeReferenced = DB::table('erp_finance_allocations')
            ->whereIn('source_business_type', ['sales_order', 'sales_order_refund'])->where('source_document_id', $order->id)->exists()
            || DB::table('erp_finance_invoice_allocations')->where('source_business_type', 'sales_order')->where('source_document_id', $order->id)->exists();
        abort_if($financeReferenced, 422, '该订单已有资金或发票匹配事实，不能删除。');
    }

    private function assertDraftConfirmationGate(SalesOrder $order): void
    {
        $order->assertCurrentBusiness();
        abort_if($order->order_status !== 'draft', 422, 'Only draft orders can be submitted.');
        abort_if($order->confirm_status === 'pending_confirmation', 422, 'Order has already been submitted.');
        $order->load(['lines.sku', 'lines.attachments']);
        abort_if($order->lines->isEmpty(), 422, 'At least one order line is required.');
        SalesOrderFulfillmentPolicy::assertConfirmationRequirements($order);

        foreach ($order->lines as $line) {
            $priceProblem = SalesOrderFulfillmentPolicy::priceMessage($line->line_type, $line->unit_price, $line->line_no);
            abort_if($priceProblem !== null, 422, (string) $priceProblem);
            $sku = $line->sku;
            abort_if(!$sku, 422, "Order line {$line->line_no} SKU no longer exists.");
            abort_if($sku->electric_mode === 'required' && blank($line->electric), 422, "Order line {$line->line_no} requires electric voltage.");
            abort_if($sku->need_pump_mode === 'required' && is_null($line->need_pump), 422, "Order line {$line->line_no} requires pump-control selection.");
            if (!$line->is_special_customized) continue;
            abort_if(blank($line->customization_description), 422, "订单行 {$line->line_no} 缺少特殊定制说明");
        }
    }


    private function split(array $payload): array
    {
        $lines = $payload['lines'] ?? [];
        $deleted = $payload['deleted_line_ids'] ?? [];
        $draftToken = $payload['draft_token'] ?? null;
        $platformPaid = isset($payload['platform_payment_confirmed']) ? (bool) $payload['platform_payment_confirmed'] : null;
        unset($payload['lines'], $payload['deleted_line_ids'], $payload['draft_token'], $payload['platform_payment_confirmed']);
        return [$payload, $lines, $deleted, $draftToken, $platformPaid];
    }

    private function normalize(array $payload, ?SalesOrder $order = null, ?object $actor = null): array
    {
        $payload = app(SalesCostVisibilityService::class)->redact($payload);
        if (array_key_exists('order_flags', $payload)) {
            $flags = (array) $payload['order_flags'];
            $key = SalesOrderPlatformPaymentService::FLAG;
            unset($flags[$key]);
            if (isset($order?->order_flags[$key])) $flags[$key] = $order->order_flags[$key];
            $payload['order_flags'] = $flags ?: null;
        }
        $payload = SalesOrderPriorityService::normalizeFlags($payload);
        foreach (['is_customized', 'is_special_customized', 'need_pump', 'is_share'] as $field) {
            $payload[$field] = (bool) ($payload[$field] ?? false);
        }
        $payload['share_user'] = $payload['is_share']
            ? app(SalesOrderVisibilityService::class)->normalizeShareUsers($payload['share_user'] ?? null,
                (int) ($payload['sales_user_legacy_id'] ?? $order?->sales_user_legacy_id), (int) ($actor->legacy_id ?? $actor->id ?? 0), $order) : null;
        $payload['order_source'] = $payload['order_source'] ?? 'manual';
        $payload['currency'] = $payload['currency'] ?? 'CNY';
        $payload['freight_amount'] = round((float) ($payload['freight_amount'] ?? 0), 2);
        $payload['order_date'] = $payload['order_date'] ?? (
            !empty($payload['order_time']) ? date('Y-m-d', strtotime($payload['order_time'])) : now()->toDateString()
        );
        $payload['order_remark'] = $payload['order_remark'] ?? $payload['remark'] ?? null;
        $payload['remark'] = $payload['order_remark'];

        return $this->snapshots->lock($payload, $order, $actor);
    }

    private function recordVersion(
        SalesOrder $order,
        string $type,
        ?array $before,
        ?array $after,
        string $operator
    ): void {
        SalesOrderVersion::create([
            'sales_order_id' => $order->id,
            'version_no' => (int) SalesOrderVersion::where('sales_order_id', $order->id)->max('version_no') + 1,
            'change_type' => $type,
            'before_snapshot' => $before,
            'after_snapshot' => $after,
            'operator' => $operator,
        ]);
    }

    private function recordLog(
        SalesOrder $order,
        string $action,
        ?string $before,
        ?string $after,
        string $content,
        string $operator
    ): void {
        SalesOrderLog::create([
            'sales_order_id' => $order->id,
            'order_no_snapshot' => $order->sales_order_no,
            'action' => $action,
            'before_status' => $before,
            'after_status' => $after,
            'operator' => $operator,
            'content' => $content,
        ]);
    }

    private function relations(): array
    {
        return [
            'lines.product',
            'lines.sku.salesUnit',
            'lines.item',
            'lines.attachments' => fn ($query) => $query->where('status', 'active')->latest('version_no'),
            'attachments' => fn ($query) => $query->where('status', 'active')->where('attachment_scope', 'order')->latest('version_no'),
            'versions',
            'logs',
            'crmOpportunityOrder',
        ];
    }
}
