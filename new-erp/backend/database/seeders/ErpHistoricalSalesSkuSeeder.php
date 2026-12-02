<?php

namespace Database\Seeders;

use App\Models\Erp\{Item, Product, Sku, Unit};
use App\Services\Erp\{DocumentNumberService, MasterDataApplicationService, SkuAggregateApplicationService, SkuItemDefaultRelationService};
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 手动导入已核对的历史成交规格；只补档案、空图片及首次默认物料，不恢复历史业务。 */
class ErpHistoricalSalesSkuSeeder extends Seeder
{
    private const BATCH = 'historical-sales-20261201';
    private const DATA = __DIR__.'/data/erp_historical_sales_skus_20261201.json';
    private const PHOTOS = __DIR__.'/data/erp_historical_sales_sku_photos_20261201.json';

    /** SELECT-only 预检；不分配编号、不调用上传、不创建或更新任何记录。 */
    public function preflight(): array
    {
        SeedSafety::assertSchema();
        return $this->plan(false)['report'];
    }

    public function run(): void
    {
        SeedSafety::assertSchema();
        $report = DB::transaction(function (): array {
            $plan = $this->plan(true);
            if ($plan['report']['dependencies']) {
                throw new RuntimeException('历史成交 SKU 尚有待补齐或冲突的依赖，请先运行 preflight() 核对；本批未写入。');
            }
            foreach ($plan['counters'] as $counter) SeedSafety::restoreCounterMinimum($counter);
            $products = [];
            foreach ($plan['products'] as $key => $entry) {
                $product = $entry['existing'];
                if (! $product) {
                    $product = app(MasterDataApplicationService::class)->create('products', Product::class, [
                        'product_code' => app(DocumentNumberService::class)->next('product'),
                        'product_name' => $entry['name'], 'product_type' => 'standard',
                        'unit_id' => count($entry['units']) === 1 ? array_key_first($entry['units']) : null,
                        'status' => 'enabled', 'remark' => $entry['marker'],
                    ], null);
                }
                if ($entry['image'] && blank($product->image)) {
                    $product->update(['image' => $entry['image']]);
                }
                $products[$key] = $product;
            }
            // CLI 的系统操作者仅用于正式 SKU 应用服务；不创建账号、角色或登录令牌。
            $operator = (object) ['legacy_id' => null, 'username' => 'system-seeder', 'nickname' => '系统', 'auth_group_names' => '["Admin group"]'];
            foreach ($plan['rows'] as $entry) {
                $row = $entry['source'];
                $sku = $entry['existing'];
                if (! $sku) {
                    $sku = app(SkuAggregateApplicationService::class)->save(null, [
                        'product_id' => $products[$entry['product_key']]->id, 'sku_code' => null,
                        'sku_name' => $entry['sku_name'], 'spec_text' => $row['specification'],
                        'sales_unit_id' => $entry['unit']->id, 'sales_unit_snapshot' => $entry['unit']->unit_name,
                        'sale_price' => null, 'order_line_type' => 'physical', 'fulfillment_type' => 'physical',
                        'is_sale_item' => true, 'is_need_production' => false, 'is_need_bom' => false,
                        'status' => 'draft', 'image' => $entry['sku_image'], 'remark' => $entry['marker'],
                    ], $operator);
                } elseif (! $entry['identity_changed']) {
                    $changes = [];
                    if ($entry['rename_seeded_spec']) {
                        $changes['spec_text'] = $row['specification'];
                        if ($sku->sku_name !== $entry['sku_name']) $changes['sku_name'] = $entry['sku_name'];
                    }
                    if ($entry['sku_image'] && blank($sku->image)) $changes['image'] = $entry['sku_image'];
                    if ($changes) $sku->update($changes);
                }
                if ($entry['relation_action'] === 'create') {
                    app(SkuItemDefaultRelationService::class)->setPrimary((int) $sku->id, (int) $entry['item']->id,
                        '首次设置', '历史成交规格与已核对物料对应', null, '系统');
                }
            }
            return $plan['report'];
        }, 5);
        $this->command?->info(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function plan(bool $lock): array
    {
        $rows = $this->sourceRows();
        $photos = $this->photos($rows);
        $materialRows = array_column($this->readJson(__DIR__.'/data/warehouse_raw_materials.json')['materials'] ?? [], null, 'item_code');
        $query = static fn (string $model) => $model::query()->when($lock, fn ($q) => $q->lockForUpdate());
        $counters = $this->counters($lock);
        $products = $query(Product::class)->orderBy('id')->get();
        $skus = $query(Sku::class)->orderBy('id')->get();
        $seededSkus = [];
        foreach ($skus as $sku) {
            if (preg_match('/\['.self::BATCH.':sku:([a-f0-9]{64})\]/', (string) $sku->remark, $match)) {
                if (isset($seededSkus[$match[1]])) throw new RuntimeException('历史成交 SKU 来源标记重复，须先人工核对。');
                $seededSkus[$match[1]] = $sku;
            }
        }
        $units = $query(Unit::class)->orderBy('id')->get()->keyBy('id');
        $items = $query(Item::class)->whereIn('item_code', array_values(array_filter(array_column($rows, 'matched_item_code'))))->get()->keyBy('item_code');
        $relations = DB::table('erp_sku_item_relations')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('sku_id');
        $plan = ['products' => [], 'rows' => [], 'counters' => $counters];
        $report = ['batch' => self::BATCH, 'mode' => $lock ? 'apply_plan' : 'read_only', 'source_rows' => count($rows),
            'new_sku_status' => 'draft', 'products_create' => 0, 'products_reuse' => 0, 'skus_create' => 0, 'skus_reuse' => 0,
            'relations_create' => 0, 'relations_unchanged' => 0, 'relations_preserved' => 0, 'unmatched_skus' => 0,
            'relations_pending_material' => 0, 'product_images_fill' => 0, 'sku_images_fill' => 0,
            'asset_base_url' => $this->assetBaseUrl(), 'asset_paths' => [], 'dependencies' => [], 'warnings' => [], 'rows' => []];
        // 项目默认 localhost:80 指向 phpStudy 首页；未明确配置时不能把占位地址写成永久图片链接。
        $assetHost = parse_url($report['asset_base_url'], PHP_URL_HOST);
        if (! config('app.asset_url') && in_array($assetHost, ['localhost', '127.0.0.1', '::1'], true)
            && ! parse_url($report['asset_base_url'], PHP_URL_PORT)) {
            $report['dependencies'][] = ['type' => 'asset_base_url_configuration_required', 'configured_app_url' => $report['asset_base_url']];
        }
        foreach ($rows as $row) {
            $sourceRow = $row['source_row'];
            $key = hash('sha256', $row['product_name']);
            $hash = hash('sha256', $row['product_name']."\0".$row['specification']);
            $marker = '['.self::BATCH.':sku:'.$hash.']';
            $item = $row['matched_item_code'] ? $items->get($row['matched_item_code']) : null;
            if ($row['matched_item_code'] && (! $item || $item->item_name !== $row['matched_item_name'] || $item->spec !== $row['matched_item_spec'])) {
                $material = $materialRows[$row['matched_item_code']] ?? [];
                $previous = $material['previous_identity'] ?? null;
                $awaitingApprovedCorrection = $item && is_array($previous)
                    && $item->item_name === ($previous['item_name'] ?? null) && $item->spec === ($previous['spec'] ?? null)
                    && $row['matched_item_name'] === ($material['item_name'] ?? null) && $row['matched_item_spec'] === ($material['spec'] ?? null);
                $report['dependencies'][] = ['source_row' => $sourceRow,
                    'type' => ! $item || $awaitingApprovedCorrection ? 'material_seeder_required' : 'item_identity_conflict', 'item_code' => $row['matched_item_code']];
                $item = null;
            }
            $unit = $item ? $units->get($item->unit_id) : null;
            if (! $unit) {
                $matches = $units->filter(fn ($u) => $row['unit_name'] && $u->unit_name === $row['unit_name'] && $u->status === 'enabled' && ! $u->is_legacy);
                if ($matches->count() > 1) throw new RuntimeException('历史成交销售单位存在歧义（第 '.$sourceRow.' 行）。');
                $unit = $matches->first() ?: $units->firstWhere('unit_code', 'EA');
            }
            if (! $unit || $unit->status !== 'enabled' || $unit->is_legacy) {
                $report['dependencies'][] = ['source_row' => $sourceRow, 'type' => 'enabled_standard_sales_unit_required'];
                $unit = null;
            }
            if (! isset($plan['products'][$key])) {
                $productMarker = '['.self::BATCH.':product:'.$key.']';
                $tagged = $products->filter(fn ($p) => str_contains((string) $p->remark, $productMarker));
                if ($tagged->count() > 1) throw new RuntimeException('历史成交商品来源标记重复，须先人工核对。');
                $candidates = $products->filter(fn ($p) => $p->product_name === $row['product_name'] && $p->product_type === 'standard');
                $product = $tagged->first() ?: ($candidates->count() === 1 ? $candidates->first() : null);
                $plan['products'][$key] = ['existing' => $product, 'name' => $row['product_name'], 'marker' => $productMarker, 'units' => [], 'image' => null];
                $report[$product ? 'products_reuse' : 'products_create']++;
                if (! $product && $candidates->count() > 1) $report['warnings'][] = '第 '.$sourceRow.' 行同名商品存在多份档案，将独立建立本批商品，保留原档案。';
            }
            $productEntry = &$plan['products'][$key];
            if ($unit) $productEntry['units'][$unit->id] = true;
            $product = $productEntry['existing'];
            $candidates = $skus->filter(fn ($s) => $product && (int) $s->product_id === (int) $product->id
                && (string) $s->spec_text === $row['specification'] && $s->line_type === 'physical');
            $prior = [];
            foreach ($row['prior_spec_hashes'] ?? [] as $oldHash) {
                if (isset($seededSkus[$oldHash])) $prior[] = $seededSkus[$oldHash];
            }
            $sku = $seededSkus[$hash] ?? ($candidates->count() === 1 ? $candidates->first() : null) ?? ($prior[0] ?? null);
            // 旧版本可能已导入多个历史写法；保留其业务引用，重跑仅更新仍保持原始规格的本批档案。
            if (count($prior) > (in_array($sku, $prior, true) ? 1 : 0)) {
                $report['warnings'][] = '第 '.$sourceRow.' 行已有多个旧规格档案归入同一现行规格，请核对其业务引用后处理。';
            }
            $oldHash = $sku ? hash('sha256', $row['product_name']."\0".$sku->spec_text) : null;
            $rename = $sku && $product && (int) $sku->product_id === (int) $product->id && $sku->line_type === 'physical'
                && in_array($oldHash, $row['prior_spec_hashes'] ?? [], true) && ($seededSkus[$oldHash] ?? null) === $sku;
            $skuName = $sku?->sku_name ?? $this->skuName($row);
            if ($rename && $skuName === $this->skuName(array_replace($row, ['specification' => $sku->spec_text]))) $skuName = $this->skuName($row);
            $identityChanged = $sku && (! $product || (int) $sku->product_id !== (int) $product->id
                || ((string) $sku->spec_text !== $row['specification'] && ! $rename) || $sku->line_type !== 'physical');
            $report[$sku ? 'skus_reuse' : 'skus_create']++;
            if ($identityChanged) $report['warnings'][] = '第 '.$sourceRow.' 行已导入 SKU 的商品、规格或行类型已人工修改，整行配置与照片保持。';
            if (! $sku && $candidates->count() > 1) $report['warnings'][] = '第 '.$sourceRow.' 行同商品同规格有多份 SKU，将独立建立本批 SKU，保留原档案。';

            $existingRelations = $sku ? $relations->get($sku->id, collect()) : collect();
            $action = 'unmatched';
            if ($item) {
                $primary = $existingRelations->where('status', 'active')->where('is_primary', 1);
                $matching = $primary->count() === 1 && (int) $primary->first()->item_id === (int) $item->id
                    && (int) $primary->first()->unit_id === (int) $item->unit_id && bccomp((string) $primary->first()->qty, '1', 8) === 0;
                $eligible = $item->status === 'enabled' && $item->managementScope() === 'factory' && $item->item_type !== 'office_consumable';
                $action = $matching ? 'unchanged' : ($existingRelations->isEmpty() && ! $identityChanged && $eligible
                    && $unit && (! $sku || (int) $sku->sales_unit_id === (int) $unit->id) ? 'create' : 'preserved');
                $report['relations_'.$action]++;
                if ($action === 'preserved') $report['warnings'][] = '第 '.$sourceRow.' 行保留已有关系、销售单位或物料启停配置，未自动设置默认物料。';
            } elseif ($row['matched_item_code']) {
                $action = 'pending_material';
                $report['relations_pending_material']++;
            } else {
                $report['unmatched_skus']++;
            }
            $photo = $row['import_legacy_photo'] ? ($photos[$sourceRow] ?? []) : [];
            $skuImage = $item ? $this->existingItemImage($item, $sourceRow, $report['warnings']) : ($photo['sku'] ?? null);
            $productImage = $item ? $skuImage : ($photo['product'] ?? null);
            foreach ($photo as $image) $report['asset_paths'][$image] = $image;
            if ($productImage && ! $productEntry['image'] && (! $product || blank($product->image))) {
                $productEntry['image'] = $productImage;
                $report['product_images_fill']++;
            }
            if ($skuImage && ! $identityChanged && (! $sku || blank($sku->image))) $report['sku_images_fill']++;
            $plan['rows'][] = ['source' => $row, 'product_key' => $key, 'marker' => $marker, 'existing' => $sku, 'sku_name' => $skuName,
                'identity_changed' => $identityChanged, 'rename_seeded_spec' => $rename, 'unit' => $unit, 'item' => $item, 'relation_action' => $action, 'sku_image' => $skuImage];
            $report['rows'][] = ['source_row' => $sourceRow, 'product_action' => $product ? 'reuse' : 'create',
                'sku_action' => $sku ? 'reuse' : 'create', 'existing_sku_code' => $sku?->sku_code,
                'sku_name' => $skuName,
                'rename_seeded_spec' => $rename, 'matched_item_code' => $row['matched_item_code'],
                'relation_action' => $action, 'identity_changed' => (bool) $identityChanged];
            unset($productEntry);
        }
        $report['asset_paths'] = array_values($report['asset_paths']);
        $plan['report'] = $report;
        return $plan;
    }

    private function sourceRows(): array
    {
        $data = $this->readJson(self::DATA);
        if (! preg_match('/^[a-f0-9]{64}$/D', $data['metadata']['source_sha256'] ?? '')) throw new RuntimeException('历史成交清单缺少固定来源工作簿 SHA256。');
        $rows = $data['rows'] ?? null;
        if (! is_array($rows) || ! $rows || count($rows) !== ($data['metadata']['rows'] ?? null)) throw new RuntimeException('历史成交 SKU 清单条数与核对结果不符。');
        $finished = $data['metadata']['confirmed_finished_products'] ?? [];
        $sourceRows = $identities = $legacySkus = $materialCodes = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['source_row'] ?? null) || $row['source_row'] < 8 || $row['source_row'] > 903
                || isset($sourceRows[$row['source_row']])) throw new RuntimeException('历史成交 SKU 来源行号缺失或重复。');
            $sourceRows[$row['source_row']] = true;
            if (empty($row['legacy_product_ids']) || empty($row['legacy_sku_ids'])) throw new RuntimeException('历史成交 SKU 缺少核对过的旧商品或规格编号。');
            foreach ($row['legacy_sku_ids'] as $id) {
                if (! is_int($id) || $id < 1 || isset($legacySkus[$id])) throw new RuntimeException('有效旧规格编号缺失或重复：'.$id);
                $legacySkus[$id] = true;
            }
            foreach (['product_name' => 160, 'specification' => 255] as $field => $maximum) {
                if (! is_string($row[$field] ?? null) || trim($row[$field]) === '' || mb_strlen($row[$field]) > $maximum) {
                    throw new RuntimeException('历史成交 SKU 字段缺失或超长：'.$field.'（第 '.$row['source_row'].' 行）。');
                }
            }
            foreach (['unit_name', 'matched_item_code', 'matched_item_name', 'matched_item_spec'] as $field) {
                if (! array_key_exists($field, $row) || ($row[$field] !== null && ! is_string($row[$field]))) {
                    throw new RuntimeException('历史成交 SKU 缺少明确字段：'.$field.'。');
                }
            }
            if (! is_bool($row['import_legacy_photo'] ?? null)) throw new RuntimeException('历史成交 SKU 必须明确是否导入旧照片。');
            if (! $row['matched_item_code'] && ($row['matched_item_name'] !== null || $row['matched_item_spec'] !== null)) {
                throw new RuntimeException('未匹配历史成交 SKU 不得携带物料身份。');
            }
            if ($code = $row['matched_item_code']) {
                if (isset($materialCodes[$code]) || $row['product_name'] !== $row['matched_item_name']
                    || $row['specification'] !== (filled($row['matched_item_spec']) ? $row['matched_item_spec'] : $row['matched_item_name'])) {
                    throw new RuntimeException('销售物料重复或商品名称、规格与物料档案不一致：'.$code);
                }
                $materialCodes[$code] = true;
            } elseif (! in_array($row['product_name'], $finished, true) || count($row['legacy_product_ids']) !== 1) {
                throw new RuntimeException('未关联物料的销售规格必须属于已确认的成品：'.$row['product_name']);
            }
            $identity = $row['product_name']."\0".$row['specification'];
            if (isset($identities[$identity])) throw new RuntimeException('历史成交商品与规格重复，不能按行号重复建档。');
            $identities[$identity] = true;
        }
        usort($rows, fn ($a, $b) => $a['source_row'] <=> $b['source_row']);
        return $rows;
    }

    private function skuName(array $row): string
    {
        if ($row['matched_item_code']) return $row['matched_item_name'];
        $name = mb_stripos($row['specification'], $row['product_name']) !== false
            ? $row['specification'] : $row['product_name'].' '.$row['specification'];
        // 完整规格仍保存在 spec_text；名称字段只保留可供选择器直接辨认的前缀。
        return mb_strlen($name) <= 160 ? $name : mb_substr($name, 0, 159).'…';
    }

    private function photos(array $rows): array
    {
        $data = $this->readJson(self::PHOTOS);
        if (! is_array($data['rows'] ?? null)) throw new RuntimeException('历史成交照片映射缺少 rows。');
        $source = $this->readJson(self::DATA);
        if (($data['metadata']['source_sha256'] ?? null) !== $source['metadata']['source_sha256']) {
            throw new RuntimeException('历史成交照片与 SKU 清单的来源工作簿 SHA256 不一致，不可按行号绑定图片。');
        }
        $allowed = array_column($rows, 'import_legacy_photo', 'source_row');
        $sourceRows = array_column($rows, null, 'source_row');
        $result = [];
        $assetRoot = realpath(dirname(__DIR__, 2).'/public/seed-assets/'.self::BATCH);
        foreach ($data['rows'] as $row) {
            $sourceRow = $row['source_row'] ?? null;
            if (! is_int($sourceRow) || ! array_key_exists($sourceRow, $allowed)) throw new RuntimeException('历史成交照片映射的来源行无效。');
            if (! $allowed[$sourceRow]) continue;
            if (($row['visually_reviewed'] ?? false) !== true) throw new RuntimeException('历史成交照片尚未经目视核对（第 '.$sourceRow.' 行）。');
            if (($row['product_name'] ?? null) !== $sourceRows[$sourceRow]['product_name']
                || ($row['specification'] ?? null) !== $sourceRows[$sourceRow]['specification']) {
                throw new RuntimeException('历史成交照片的商品或规格与来源行不符（第 '.$sourceRow.' 行）。');
            }
            $entries = [];
            // 行级核实的商品图也只落到此 SKU；只有显式通用图才能共享给整个商品。
            if (! empty($row['image'])) $entries[] = ['scope' => $row['image_scope'] ?? null, 'target' => 'sku', 'image' => $row['image'], 'sha256' => $row['sha256'] ?? null];
            if (! empty($row['product_image'])) $entries[] = ['scope' => 'product', 'target' => 'product', 'image' => $row['product_image'], 'sha256' => $row['product_sha256'] ?? null];
            foreach ($entries as $entry) {
                $scope = $entry['scope'];
                $image = $entry['image'];
                if (! in_array($scope, ['sku', 'product'], true) || ! is_string($image)
                    || ! str_starts_with($image, '/seed-assets/'.self::BATCH.'/') || str_contains($image, '..')) {
                    throw new RuntimeException('历史成交照片的适用范围或资源路径无效（第 '.$sourceRow.' 行）。');
                }
                $path = realpath(dirname(__DIR__, 2).'/public'.$image);
                if (! $assetRoot || ! $path || ! str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $assetRoot).'/')
                    || ! is_file($path) || ! preg_match('/^[a-f0-9]{64}$/D', $entry['sha256'] ?? '') || ! hash_equals($entry['sha256'], hash_file('sha256', $path))) {
                    throw new RuntimeException('历史成交照片文件缺失或内容校验失败（第 '.$sourceRow.' 行）。');
                }
                $url = $this->assetBaseUrl().$image;
                if (mb_strlen($url) > 191) throw new RuntimeException('历史成交照片 URL 超过商品/SKU 图片字段长度。');
                $target = $entry['target'];
                if (isset($result[$sourceRow][$target]) && $result[$sourceRow][$target] !== $url) throw new RuntimeException('同一历史成交规格存在多张不同的同用途照片，请先明确封面。');
                $result[$sourceRow][$target] = $url;
            }
        }
        return $result;
    }

    private function assetBaseUrl(): string
    {
        $origin = rtrim((string) (config('app.asset_url') ?: config('app.url')), '/');
        if (! preg_match('~^https?://[^/?#]+(?:/[^?#]*)?$~D', $origin)) throw new RuntimeException('ASSET_URL/APP_URL 必须是可访问本系统静态资源的 HTTP(S) 地址。');
        return $origin;
    }

    private function existingItemImage(Item $item, int $sourceRow, array &$warnings): ?string
    {
        $image = trim((string) $item->image_url);
        if ($image === '') return null;
        if (! preg_match('~^https?://~i', $image) || mb_strlen($image) > 191) {
            $warnings[] = '第 '.$sourceRow.' 行物料图片不符合 SKU 图片 URL/长度要求，保留原物料图片，本行不复制。';
            return null;
        }
        return $image;
    }

    private function counters(bool $lock): array
    {
        $result = [];
        foreach (['product' => ['erp_products', 'product_code', 'PROD', 6], 'sku' => ['erp_skus', 'sku_code', 'SKU', 8]] as $type => [$table, $field, $prefix, $length]) {
            $rule = DB::table('erp_document_number_rules')->where('document_type', $type)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (! $rule || ! $rule->enabled || $rule->prefix !== $prefix || $rule->date_format !== ''
                || (int) $rule->sequence_length !== $length || $rule->reset_cycle !== 'none') {
                throw new RuntimeException('历史成交 SKU 导入要求已启用的正式 '.$type.' 编号规则；保留现有自定义配置，请先人工核对。');
            }
            $minimum = 0;
            foreach (DB::table($table)->pluck($field) as $code) {
                if (preg_match('/^'.$prefix.'(\d{'.$length.',})$/D', $code, $parts)) $minimum = max($minimum, (int) $parts[1]);
            }
            $result[] = ['document_type' => $type, 'prefix' => $prefix, 'date_format' => '', 'reset_cycle' => 'none',
                'number_date' => '1970-01-01', 'minimum_sequence' => $minimum];
        }
        return $result;
    }

    private function readJson(string $path): array
    {
        if (! is_file($path)) throw new RuntimeException('历史成交导入包缺少文件：'.basename($path));
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) throw new RuntimeException('历史成交导入文件格式无效：'.basename($path));
        return $data;
    }
}
