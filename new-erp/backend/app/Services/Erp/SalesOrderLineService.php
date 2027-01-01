<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\Item;
use App\Models\Erp\Product;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\Sku;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesOrderLineService
{
    public function __construct(
        private readonly SkuItemMatcher $matcher,
        private readonly SalesOrderAttachmentService $attachments,
        private readonly UnitConversionDomainService $conversions,
        private readonly LengthCutRequirementService $lengthCutRequirements,
        private readonly SalesOrderOptionValidator $options,
    ) {
    }

    public function sync(
        SalesOrder $order,
        array $lines,
        array $deletedLineIds = [],
        ?string $draftToken = null,
        string $operator = 'system',
        array $preservedLineIds = [],
        array $protectedLineSplits = [],
        ?object $actor = null,
        ?array $confirmedDrawingSelections = null
    ): void {
        $this->deleteExplicitLines($order, $deletedLineIds, $operator);
        $drawings = app(SalesOrderConfirmedDrawingService::class);
        $confirmedDrawingSelections ??= $drawings->prepare($order, $lines, $actor, protectedLineSplits: $protectedLineSplits);

        $pending = $configurable = $productDrafts = [];
        foreach (array_values($lines) as $index => $line) {
            $line = app(SalesCostVisibilityService::class)->redact($line);
            $existing = !empty($line['id'])
                ? $order->lines()->lockForUpdate()->findOrFail($line['id'])
                : null;
            if ($order->order_status === 'draft' && $existing && (int) $existing->sku_id === (int) $line['sku_id']
                && ($existing->configuration_snapshot['bom_option_source'] ?? null) === 'product') {
                // 同名同值也可能代表不同的用料条件，只有明确切换且提交整组选项才允许换来源。
                $productDrafts[$index] = ($line['use_current_bom_options'] ?? false) === true;
                if ($productDrafts[$index] && !is_array($line['configuration_snapshot']['bom_options'] ?? null)) {
                    throw ValidationException::withMessages(["lines.$index.configuration_snapshot.bom_options" => '请提交当前 BOM 的选配。']);
                }
            } elseif (!empty($line['use_current_bom_options'])) {
                throw ValidationException::withMessages(["lines.$index.use_current_bom_options" => '只有原商品选配草稿行可以切换到当前 BOM。']);
            }
            [$data, $splitSource] = $this->prepareLine($order, $line, $index, $existing, $preservedLineIds, $protectedLineSplits);
            $drawingSource = $existing ?: ($splitSource && (int) $splitSource->sku_id === (int) $line['sku_id'] ? $splitSource : null);
            // 所有行都在此按服务端解析结果冻结，不能让新行、拆行或保留行直接采信客户端提交的文件快照。
            $data['drawing_snapshot'] = $drawings->snapshot($order, $line, $drawingSource, $actor, $confirmedDrawingSelections, $index);
            $pending[$index] = [$existing, $data];
            if (isset($data['configuration_snapshot'])) $configurable[$index] = $data;
        }

        // 只按服务端已解析的实际物料批量取选配。仅改价或增量的保留行不能按当前 BOM 重算。
        $options = $this->options->prepare($configurable, $order->order_status !== 'draft', productDrafts: $productDrafts);
        foreach ($pending as $index => [$existing, $data]) {
            $data = array_replace($data, $options[$index] ?? []);
            if ($existing) {
                $data = app(SalesCostVisibilityService::class)->preserveStoredCosts($data, $existing->attributesToArray());
                $existing->update($data);
                $saved = $existing->fresh();
            } else {
                $saved = SalesOrderLine::create($data);
            }

            // 已发旧行保留原附件；新条件的未发行承接附件引用和本次新传的技术资料。
            if ($existing && isset($protectedLineSplits[$existing->id])) continue;
            $draftLineUuid = $saved->line_uuid;
            if (!$existing) foreach ($protectedLineSplits as $sourceId => $split) {
                if ($saved->line_uuid !== $split['line_uuid']) continue;
                foreach (SalesOrderAttachment::where('sales_order_id', $order->id)->where('sales_order_line_id', $sourceId)->where('status', 'active')->get() as $attachment) {
                    $copy = $attachment->replicate();
                    $copy->fill(['sales_order_line_id' => $saved->id, 'line_uuid' => $saved->line_uuid]); $copy->save();
                }
                $draftLineUuid = $split['draft_line_uuid'];
            }
            $this->attachments->bindLineDraft(
                $order->id,
                $saved->id,
                $draftToken,
                $draftLineUuid
            );
        }
    }

    /** 正式改单预览、提交时就校验新行和改选行，避免无效选配进入审批。保留行沿用原有的生产事实。 */
    public function prepareChangeOptions(SalesOrder $order, array $lines, array $splits): array
    {
        $current = $order->lines->keyBy('id');
        $changed = [];
        foreach ($lines as $index => $line) {
            if (!empty($line['use_current_bom_options'])) {
                throw ValidationException::withMessages(["lines.$index.use_current_bom_options" => '正式订单不能按草稿切换选配来源。']);
            }
            $old = $current->get((int) ($line['id'] ?? 0));
            if ($old && (int) $old->sku_id === (int) $line['sku_id'] && (int) $old->product_id === (int) $line['product_id']) {
                $stored = $old->bomConfiguration();
                $configuration = $this->configurationSnapshot($line, $stored);
                if ($this->sameOptions($configuration, $stored)) continue;
            }
            [$changed[$index]] = $this->prepareLine($order, $line, $index, $old, [], $splits);
        }
        foreach ($this->options->prepare($changed) as $index => $update) {
            // 默认值要一并进入差异和审核快照。正式落单仍按锁定的业务数据再次校验。
            foreach (['configuration_snapshot', 'electric', 'need_pump'] as $field) {
                $lines[$index][$field] = $update[$field];
            }
        }
        return $lines;
    }

    /** 拆分后的已发行仍按原价计算。预览复用正式行的计价和扣减方向，不采信客户端的小计或行类型。 */
    public function changeGoodsAmount(SalesOrder $order, array $lines, array $resetLineIds, array $splits): string
    {
        $current = $order->lines->keyBy('id');
        $preserved = array_diff($current->keys()->all(), $resetLineIds);
        $total = '0.0000';
        foreach ($lines as $index => $line) {
            $existing = $current->get((int) ($line['id'] ?? 0));
            [$data] = $this->prepareLine($order, $line, $index, $existing, $preserved, $splits);
            $total = Money::add($total, number_format($data['amount_incl_tax'], 4, '.', ''));
        }
        return $total;
    }

    private function prepareLine(SalesOrder $order, array $line, int $index, ?SalesOrderLine $existing, array $preservedLineIds, array $splits): array
    {
        $splitSource = null;
        if (!$existing) foreach ($splits as $sourceId => $split) {
            if (($line['line_uuid'] ?? null) === $split['line_uuid']) $splitSource = $order->lines->firstWhere('id', (int) $sourceId);
        }
        // 新增其他商品或只改价/增量时，原商品的物料、单位和生产快照必须继续有效。
        if ($existing && in_array((int) $existing->id, $preservedLineIds, true)) {
            $data = app(SalesOrderChangeApplicationService::class)->normalizeLine($existing, $line)
                + ['line_no' => $index + 1, 'sort_order' => (int) ($line['sort_order'] ?? $index)];
        } elseif ($splitSource && (int) $splitSource->sku_id === (int) $line['sku_id'] && (int) $splitSource->product_id === (int) $line['product_id']) {
            $data = $this->splitPayload($order, $line, $index, $splitSource);
        } else {
            $data = $this->payload($order, $line, $index, $existing);
        }
        return [$data, $splitSource];
    }

    /** 同一SKU的未发余额沿原物料及单位冻结；改价、改配置不能顺带重解释当前主档。 */
    private function splitPayload(SalesOrder $order, array $line, int $index, SalesOrderLine $source): array
    {
        $configuration = $this->lengthCutRequirements->normalizeConfiguration($this->configurationSnapshot($line, $source->configuration_snapshot));
        abort_if(!SalesOrderFulfillmentPolicy::isPhysical((string) $source->line_type)
            && ($configuration['is_customized'] || $configuration['is_special_customized']), 422, '非实物行不能选择普通定制或特殊定制');
        $data = $source->only([
            'product_id', 'sku_id', 'item_id', 'item_base_unit_id', 'item_base_unit_name_snapshot', 'item_base_unit_code_snapshot',
            'fulfillment_factor_snapshot', 'item_match_status', 'item_match_rule', 'item_match_block_reason', 'item_match_snapshot',
            'product_name', 'sku_name', 'item_name', 'legacy_goods_type', 'line_type', 'unit_id', 'unit_name_snapshot', 'unit_code_snapshot',
            'unit_conversion_ratio_snapshot', 'product_snapshot', 'sku_snapshot', 'item_snapshot', 'inspection_snapshot', 'image',
        ]);
        $commercial = app(SalesOrderChangeApplicationService::class)->normalizeLine($source, $line);
        $commercial['commercial_snapshot']['fulfillment_method'] = $line['fulfillment_method'] ?? $source->fulfillment_method;
        $baseQty = SalesOrderFulfillmentPolicy::isPhysical((string) $source->line_type)
            ? round((float) $commercial['order_qty'] * (float) $source->fulfillment_factor_snapshot, 8) : 0;
        $itemSnapshot = array_replace((array) $source->item_snapshot, ['item_base_required_qty' => $baseQty]);
        return array_replace($data, $commercial, [
            'sales_order_id' => $order->id, 'line_uuid' => $line['line_uuid'], 'line_no' => $index + 1, 'sort_order' => $index,
            'item_base_required_qty' => $baseQty, 'item_snapshot' => $itemSnapshot,
            'fulfillment_method' => $line['fulfillment_method'] ?? $source->fulfillment_method,
            'need_pump' => $configuration['need_pump'], 'electric' => $configuration['electric'],
            'is_customized' => $configuration['is_customized'], 'is_special_customized' => $configuration['is_special_customized'],
            'customization_description' => $configuration['special_custom_description'], 'configuration_snapshot' => $configuration,
            'technical_attachment_snapshot' => $line['technical_attachment_snapshot'] ?? $source->technical_attachment_snapshot,
            'remark' => $line['remark'] ?? $source->remark,
        ]);
    }

    private function deleteExplicitLines(SalesOrder $order, array $ids, string $operator): void
    {
        if (!$ids) return;

        $lines = $order->lines()
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->get();
        if ($order->order_status === 'confirmed') {
            $protected = SalesOrderFulfillmentPolicy::protectedLineQuantities($order);
            if ($lines->count() !== count(array_unique($ids)) || $lines->contains(fn ($line) => ($protected[$line->id] ?? 0) > 0.00000001)) {
                throw ValidationException::withMessages(['deleted_line_ids' => '订单行已变化或已有实际发货，请刷新后重新处理。']);
            }
            // 正式行保留原金额、配置和外键，旧发货、工单及附件仍可追溯；当前订单不再计入该行。
            foreach ($lines as $line) $line->update(['line_status' => 'removed']);
            return;
        }
        if ($lines->count() !== count(array_unique($ids)) || $lines->contains(fn ($line) => $line->line_status !== 'open')) {
            // Confirmed rows retain demand and fulfillment history. The draft
            // deletion path cannot pretend that an accepted line was removed.
            throw ValidationException::withMessages(['deleted_line_ids' => '正式订单行不能按草稿删除，请通过正式取消或变更流程处理。'])->status(409);
        }

        foreach ($lines as $line) {
            SalesOrderAttachment::query()
                ->where('sales_order_line_id', $line->id)
                ->where('status', 'active')
                ->update(['status' => 'deleted', 'deleted_by' => $operator, 'deleted_at' => now()]);
            $line->delete();
        }
    }

    private function payload(
        SalesOrder $order,
        array $line,
        int $index,
        ?SalesOrderLine $existing
    ): array {
        $sku = Sku::with(['product', 'salesUnit'])->find($line['sku_id'] ?? null);
        abort_if(!$sku, 422, '订单行必须选择有效 SKU');
        abort_if($sku->status !== 'enabled' || !$sku->is_sale_item, 422, 'SKU 未启用或不可销售');
        abort_if(!$sku->sales_unit_id || !$sku->salesUnit || $sku->salesUnit->status !== 'enabled', 422, 'SKU 未维护有效销售单位');

        $product = Product::find($line['product_id'] ?? $sku->product_id);
        abort_if(!$product || $product->status !== 'enabled', 422, '订单行必须选择已启用 Product');
        abort_if((int) $sku->product_id !== (int) $product->id, 422, 'SKU 不属于当前 Product');

        $lineType = $this->lineType($sku, $product, $line['legacy_goods_type'] ?? null);
        $qty = round((float) $line['order_qty'], 4);
        $match = $this->matcher->match(['product_id' => $product->id, 'sku_id' => $sku->id]);
        if ($lineType === 'physical') {
            abort_if($match['match_status'] !== 'matched', 422, $match['block_reason'] ?: '实物 SKU 未维护唯一有效默认物料');
        }
        $requirement = SalesOrderFulfillmentPolicy::isPhysical($lineType)
            ? $this->conversions->calculateSalesRequirement($sku, $qty)
            : ['item' => null, 'factor' => null, 'base_qty' => 0.0];
        $item = $requirement['item'];

        $previous = $existing?->configuration_snapshot;
        if ($previous && (int) $existing->sku_id !== (int) $sku->id) {
            // 换 SKU 不得继承旧版用料选项和电气值，报价有效期等其他配置仍沿用原合并规则。
            unset($previous['bom_options'], $previous['bom_option_labels'], $previous['bom_option_source'], $previous['electric'], $previous['need_pump']);
        }
        $configuration = $this->configurationSnapshot($line, $previous);
        $isCustomized = $configuration['is_customized'];
        $isSpecialCustomized = $configuration['is_special_customized'];
        abort_if(!SalesOrderFulfillmentPolicy::isPhysical($lineType)
            && ($isCustomized || $isSpecialCustomized), 422, '非实物行不能选择普通定制或特殊定制');
        $configuration = $this->lengthCutRequirements->normalizeConfiguration($configuration);
        $electric = $configuration['electric'];
        $needPump = $configuration['need_pump'];

        $price = round((float) ($line['unit_price'] ?? 0), 4);
        // 扣减项录入填正数，系统按负数存，订单应收自动减掉。
        if ($lineType === SalesOrderFulfillmentPolicy::DEDUCTION) $price = -abs($price);
        abort_if($price < 0 && $lineType !== SalesOrderFulfillmentPolicy::DEDUCTION, 422, '单价不能小于 0；要减钱请用扣减项（如红包、优惠）');
        $commercialRole = SalesOrderFulfillmentPolicy::commercialRole($lineType, $price);
        $discountRate = round((float) ($line['discount_rate'] ?? 1), 6);
        abort_if($discountRate < 0 || $discountRate > 1, 422, '订单行折扣率必须在 0 到 1 之间');
        $taxRate = round((float) ($line['tax_rate'] ?? 0), 6);
        if ($taxRate > 1) $taxRate = round($taxRate / 100, 6);
        abort_if($taxRate < 0 || $taxRate > 1, 422, '订单行税率不合法');
        $priceTaxMode = $line['price_tax_mode'] ?? 'tax_inclusive';
        abort_if(!in_array($priceTaxMode, ['tax_inclusive', 'tax_exclusive'], true), 422, '订单行含税方式不合法');
        $commercialAmount = round($qty * $price * $discountRate, 4);
        $amountExclTax = $priceTaxMode === 'tax_exclusive'
            ? $commercialAmount
            : round($commercialAmount / (1 + $taxRate), 4);
        $taxAmount = $priceTaxMode === 'tax_exclusive'
            ? round($amountExclTax * $taxRate, 4)
            : round($commercialAmount - $amountExclTax, 4);
        $amountInclTax = $priceTaxMode === 'tax_exclusive'
            ? round($commercialAmount + $taxAmount, 4)
            : $commercialAmount;
        $description = $configuration['special_custom_description'];

        return [
            'sales_order_id' => $order->id,
            'line_uuid' => $line['line_uuid'] ?? $existing?->line_uuid ?? (string) Str::uuid(),
            'line_no' => $index + 1,
            'sort_order' => (int) ($line['sort_order'] ?? $index),
            'legacy_order_product_id' => $line['legacy_order_product_id'] ?? $existing?->legacy_order_product_id,
            'legacy_goods_id' => $line['legacy_goods_id'] ?? $existing?->legacy_goods_id,
            'legacy_sku_id' => $line['legacy_sku_id'] ?? $existing?->legacy_sku_id,
            'product_id' => $product->id,
            'sku_id' => $sku->id,
            'item_id' => $item?->id,
            'item_base_unit_id' => $item?->unit_id,
            'item_base_unit_name_snapshot' => $item?->unit?->unit_name,
            'item_base_unit_code_snapshot' => $item?->unit?->unit_code,
            'fulfillment_factor_snapshot' => $requirement['factor'],
            'item_base_required_qty' => $requirement['base_qty'],
            'item_match_status' => $match['match_status'],
            'item_match_rule' => $match['match_rule'],
            'item_match_block_reason' => $match['block_reason'],
            'item_match_snapshot' => ['candidates' => $match['conflict_candidates']],
            'product_name' => $product->product_name,
            'sku_name' => $sku->sku_name,
            'item_name' => $item?->item_name,
            'legacy_goods_type' => $line['legacy_goods_type'] ?? null,
            'line_type' => $lineType,
            'commercial_role' => $commercialRole,
            'order_qty' => $qty,
            'unit_id' => $sku->salesUnit->id,
            'unit_name_snapshot' => $sku->salesUnit->unit_name,
            'unit_code_snapshot' => $sku->salesUnit->unit_code,
            'unit_conversion_ratio_snapshot' => 1,
            'unit_price' => $price,
            'amount' => $amountInclTax,
            'fulfillment_method' => $line['fulfillment_method'] ?? $existing?->fulfillment_method ?? 'auto',
            'price_tax_mode' => $priceTaxMode,
            'discount_rate' => $discountRate,
            'tax_rate' => $taxRate,
            'amount_excl_tax' => $amountExclTax,
            'tax_amount' => $taxAmount,
            'amount_incl_tax' => $amountInclTax,
            'need_pump' => $needPump,
            'electric' => $electric,
            'is_customized' => $configuration['is_customized'],
            'is_special_customized' => $configuration['is_special_customized'],
            'customization_description' => $description,
            'configuration_snapshot' => $configuration,
            'product_snapshot' => $product->only([
                'id', 'product_code', 'product_name', 'product_type', 'model', 'unit_id', 'image',
            ]),
            'sku_snapshot' => $sku->only([
                'id', 'product_id', 'sku_code', 'sku_name', 'spec_text', 'order_line_type',
                'fulfillment_type', 'production_policy', 'is_need_bom', 'is_need_production',
                'allow_customized', 'allow_special_customized',
                'special_custom_drawing_required', 'special_custom_agreement_required',
                'special_custom_description_required', 'delivery_inspection_required', 'image',
            ]),
            'commercial_snapshot' => [
                'commercial_role' => $commercialRole,
                'unit_price' => $price,
                'price_tax_mode' => $priceTaxMode,
                'discount_rate' => $discountRate,
                'tax_rate' => $taxRate,
                'amount_excl_tax' => $amountExclTax,
                'tax_amount' => $taxAmount,
                'amount_incl_tax' => $amountInclTax,
                'fulfillment_method' => $line['fulfillment_method'] ?? $existing?->fulfillment_method ?? 'auto',
            ],
            'item_snapshot' => $item ? [
                ...$item->only(['id', 'item_code', 'item_name', 'item_type', 'spec', 'unit_id']),
                'base_unit_code' => $item->unit?->unit_code,
                'base_unit_name' => $item->unit?->unit_name,
                'base_unit_decimal_places' => $item->unit?->decimal_places,
                'fulfillment_factor' => $requirement['factor'],
                'item_base_required_qty' => $requirement['base_qty'],
            ] : null,
            'technical_attachment_snapshot' => $line['technical_attachment_snapshot'] ?? $existing?->technical_attachment_snapshot,
            'inspection_snapshot' => ['delivery_inspection_required' => (bool) $sku->delivery_inspection_required],
            'image' => $sku->image ?: $product->image,
            'design' => null,
            'remark' => $line['remark'] ?? null,
        ];
    }

    /** Normalize editable mirrors only; frozen cutting facts never consult current master data here. */
    public function configurationSnapshot(array $line, ?array $storedConfiguration = null): array
    {
        $incoming = is_array($line['configuration_snapshot'] ?? null) ? $line['configuration_snapshot'] : [];
        // 显式提交整组选配时，同步列不能把刚被清空的选项从旧快照补回来。
        if (array_key_exists('bom_options', $incoming)) {
            foreach (['electric', 'need_pump'] as $code) {
                if (isset($storedConfiguration['bom_options'][$code]) && blank($incoming['bom_options'][$code] ?? null)) {
                    unset($storedConfiguration[$code]);
                }
            }
        }
        $configuration = array_key_exists('configuration_snapshot', $line) && $line['configuration_snapshot'] === null
            ? []
            : array_replace($storedConfiguration ?? [], $incoming);
        // 来源决定能否沿用历史选项，不能从请求直接继承；只有同一 SKU 的原始快照有此权限。
        unset($configuration['bom_option_labels'], $configuration['bom_option_source']);
        if (is_array($configuration['bom_options'] ?? null)) {
            $configuration['bom_options'] = array_filter($configuration['bom_options'],
                static fn ($value) => $value !== null && (!is_string($value) || trim($value) !== ''));
            if (!$configuration['bom_options']) unset($configuration['bom_options']);
        }
        if (($storedConfiguration['bom_option_source'] ?? null) === 'product'
            && $this->sameOptions($configuration, $storedConfiguration)) {
            $configuration['bom_option_source'] = 'product';
            $configuration['bom_options'] = $storedConfiguration['bom_options'];
            $configuration['bom_option_labels'] = $storedConfiguration['bom_option_labels'];
        }
        $value = fn (string $field, mixed $default = null) => array_key_exists($field, $line)
            ? $line[$field]
            : ($configuration[$field] ?? $default);
        $electric = trim((string) ($value('electric') ?? ''));
        $needPump = $value('need_pump');
        $description = array_key_exists('special_custom_description', $incoming)
            ? $incoming['special_custom_description']
            : (array_key_exists('customization_description', $line)
                ? $line['customization_description']
                : ($configuration['special_custom_description'] ?? null));
        $description = trim((string) ($description ?? ''));

        return [
            'need_pump' => $needPump === null ? null : (bool) $needPump,
            'electric' => $electric === '' ? null : $electric,
            'is_customized' => (bool) $value('is_customized', false),
            'is_special_customized' => (bool) $value('is_special_customized', false),
            'special_custom_description' => $description === '' ? null : $description,
        ] + $configuration + ['cut_requirements' => []];
    }

    private function sameOptions(array $current, array $stored): bool
    {
        // MySQL JSON 会调整对象键序。值的类型仍须完全一致，避免数字、布尔值冒充已冻结的字符串。
        $after = $current['bom_options'] ?? [];
        $before = $stored['bom_options'] ?? [];
        if (!is_array($after) || !is_array($before)) return false;
        ksort($after);
        ksort($before);
        return $after === $before;
    }

    private function lineType(Sku $sku, Product $product, ?string $legacyGoodsType): string
    {
        if ($legacyGoodsType === '6') return 'no_delivery';
        if ($legacyGoodsType === '5') return 'auxiliary';
        $type = $sku->order_line_type ?: $sku->fulfillment_type;
        if ($type === 'virtual') $type = 'no_delivery';
        if (in_array($type, ['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'], true)) return $type;
        return $product->product_type === 'service' ? 'service' : 'physical';
    }
}
