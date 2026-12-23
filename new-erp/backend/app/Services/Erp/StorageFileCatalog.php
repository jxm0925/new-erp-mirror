<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 同一份引用目录用于列表、详情、孤儿比对及清理前复查，不能先按页面条件剔除共用文件。 */
final class StorageFileCatalog
{
    public const MODULES = [
        'work_order_drawing' => '工单加工及焊接图纸',
        'technical_drawing' => '工艺图纸版本库',
        'sales_order_attachment' => '销售订单附件',
        'purchase_attachment' => '采购附件',
        'aftersales_attachment' => '售后附件',
        'finance_attachment' => '财务凭证附件',
        'approval_attachment' => '审批附件',
        'crm_attachment' => 'CRM 附件',
        'master_image' => '商品、SKU 及物料展示图',
        'production_media' => '生产及发货现场影像',
        'import_batch' => '主数据导入原件',
    ];

    private const ATTACHMENTS = [
        'work_order_drawing' => 'erp_mfg_drawings',
        'sales_order_attachment' => 'erp_sales_order_attachments',
        'purchase_attachment' => 'erp_purchase_attachments',
        'aftersales_attachment' => 'erp_aftersales_attachments',
        'finance_attachment' => 'erp_finance_attachments',
        'approval_attachment' => 'erp_approval_task_attachments',
        'crm_attachment' => 'erp_crm_attachments',
    ];

    public function __construct(
        private readonly StorageFilePaths $paths,
        private readonly StorageProductionMedia $media,
    ) {}

    public function records(?string $target = null, bool $lock = false): iterable
    {
        $drawingKeys = [];
        foreach ($this->sources($target, $lock) as $row) {
            // 目标复核不对无关 URL 做解析，带转义的旧地址仍须完整解码比对。
            if ($target !== null && ! str_contains($row['storage_path'], '%')
                && mb_stripos($row['storage_path'], basename($target)) === false) {
                continue;
            }
            $location = $this->paths->resolve($row['storage_path'], $row['disk']);
            if (! $location) {
                continue;
            }
            [$row['disk'], $row['storage_path']] = $location;
            $row['identity'] = $this->paths->identity(...$location);
            if ($target !== null && mb_strtolower($target) !== mb_strtolower($row['storage_path'])) {
                continue;
            }
            // 版本文件先于 CRM 归集，同一份商机资料可被登记为正式图纸。
            if ($row['module'] === 'technical_drawing' && $row['usage_status'] === 'in_use') {
                $drawingKeys[$row['identity']] = $row['ref_no'];
            }
            if ($row['module'] === 'crm_attachment' && isset($drawingKeys[$row['identity']])) {
                $row['usage_status'] = 'in_use';
                $row['usage_detail'] = '工艺图纸 '.$drawingKeys[$row['identity']].' 仍在使用';
            }
            $row['source_kind'] = 'record';
            $row['file_name'] = $row['file_name'] ?: basename($row['storage_path']);
            $row['file_size'] = max(0, (int) ($row['file_size'] ?? 0));
            $row['ref_label'] ??= self::MODULES[$row['module']];
            yield $row + ['uploaded_by' => null, 'ref_no' => null, 'ref_route' => null];
        }
    }

    private function sources(?string $target, bool $lock): iterable
    {
        yield from $this->drawings();
        foreach (self::ATTACHMENTS as $module => $table) {
            yield from $this->attachments($module, $table);
        }
        yield from $this->images();
        yield from $this->imports();
        yield from $this->media->records($lock, $target);
    }

    private function attachments(string $module, string $table): iterable
    {
        $query = DB::table($table.' as a')->select('a.*')->where('a.storage_path', '<>', '');
        $requests = [];
        switch ($module) {
            case 'work_order_drawing':
                $query->leftJoin('erp_mfg_work_orders as w', 'w.id', 'a.work_order_id')->addSelect('w.work_order_no as ref_no');
                break;
            case 'sales_order_attachment':
                $query->leftJoin('erp_sales_orders as s', 's.id', 'a.sales_order_id')->addSelect('s.sales_order_no as ref_no');
                break;
            case 'purchase_attachment':
            case 'finance_attachment':
                $types = $module === 'purchase_attachment' ? [
                    'order' => ['erp_purchase_orders', 'purchase_order_no'],
                    'receipt' => ['erp_purchase_receipts', 'receipt_no'],
                    'exchange' => ['erp_purchase_exchange_orders', 'exchange_no'],
                ] : [
                    'cash_document' => ['erp_finance_cash_documents', 'document_no'],
                    'account_transfer' => ['erp_finance_account_transfers', 'transfer_no'],
                    'finance_invoice' => ['erp_finance_invoices', 'document_no'],
                    'payment_request' => ['erp_payment_requests', 'request_no'],
                ];
                $numbers = [];
                foreach ($types as $type => [$parent, $number]) {
                    $query->leftJoin($parent, fn ($j) => $j->on($parent.'.id', 'a.document_id')->where('a.document_type', $type));
                    $numbers[] = $parent.'.'.$number;
                }
                $query->selectRaw('COALESCE('.implode(',', $numbers).') as ref_no');
                break;
            case 'aftersales_attachment':
                $query->leftJoin('erp_aftersales_claims as c', 'c.id', 'a.claim_id')
                    ->leftJoin('erp_aftersales_cases as h', 'h.id', DB::raw('COALESCE(a.case_id,c.case_id)'))
                    ->addSelect('h.case_no as ref_no');
                break;
            case 'approval_attachment':
                $query->leftJoin('erp_approval_tasks as t', 't.id', 'a.approval_task_id')
                    ->addSelect('t.id as task_id', 't.task_no as ref_no');
                break;
            case 'crm_attachment':
                // 移除商机资料不会撤销绘图需求的历史下载权。需求与版本通过 request_id 关联，
                // 实际引用的附件 ID 在需求主表的 JSON 中，不能拿 revision_id 当作附件 ID。
                foreach (DB::table('erp_crm_drawing_requests as q')
                    ->leftJoin('erp_crm_drawing_request_revisions as r', 'r.request_id', 'q.id')
                    ->select('q.request_no', 'q.reference_attachment_ids', 'r.revision_id')->cursor() as $request) {
                    foreach (json_decode($request->reference_attachment_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $id) {
                        $requests[$id][$request->request_no] = ['ref_label' => $request->revision_id ? '绘图需求版本' : '绘图需求',
                            'ref_no' => $request->request_no, 'ref_route' => null];
                    }
                }
                break;
        }

        foreach ($query->cursor() as $a) {
            $payment = $module === 'finance_attachment' && in_array($a->document_type, ['payment_request', 'payment_user_payee'], true);
            $status = match ($module) {
                'work_order_drawing' => in_array($a->status, ['replaced', 'deleted'], true) ? 'historical' : 'in_use',
                'approval_attachment' => $a->task_id !== null ? 'in_use' : 'historical',
                'crm_attachment' => isset($requests[$a->id]) ? 'in_use'
                    : ($a->subject_type === null ? 'unused' : ($a->is_active ? 'in_use' : 'historical')),
                'sales_order_attachment' => match (true) {
                    $a->deleted_at !== null, in_array($a->status, ['deleted', 'replaced'], true) => 'historical',
                    $a->status === 'active' && $a->sales_order_id === null => 'unused',
                    default => 'in_use',
                },
                'purchase_attachment' => $a->status !== 'active' ? 'historical' : ($a->document_id === null ? 'unused' : 'in_use'),
                'aftersales_attachment' => $a->status !== 'active' ? 'historical'
                    : ($a->case_id === null && $a->claim_id === null ? 'unused' : 'in_use'),
                'finance_attachment' => match (true) {
                    // 退回换码仍需保留原付款记录。仅未绑定的草稿按既有保护期进入清理候选。
                    $a->document_type === 'payment_request' && $a->status === 'replaced' => 'in_use',
                    $a->status !== 'active' => 'historical',
                    $payment && $a->document_id === null => 'unused',
                    default => 'in_use',
                },
            };
            $refs = array_values($requests[$a->id] ?? []);
            $route = match ($module) {
                'work_order_drawing' => '/production/work-orders/'.$a->work_order_id,
                'sales_order_attachment' => $a->sales_order_id ? '/sales/orders/'.$a->sales_order_id : null,
                default => null,
            };
            $parentId = $a->work_order_id ?? $a->sales_order_id ?? $a->document_id ?? $a->case_id
                ?? $a->claim_id ?? $a->approval_task_id ?? $a->subject_id ?? null;
            yield [
                'module' => $module, 'id' => $a->id, 'table' => $table, 'disk' => $a->storage_disk,
                'payment_attachment_id' => $payment ? $a->id : null,
                'storage_path' => $a->storage_path, 'file_name' => $a->original_name ?? $a->name,
                'file_size' => $a->file_size ?? $a->size, 'usage_status' => $status,
                'usage_detail' => match ($status) {
                    'unused' => '上传后尚未绑定业务单据',
                    'historical' => ($a->status ?? '') === 'replaced' ? '已被新版本替换' : '已移除或关联单据不存在',
                    default => $refs ? '绘图需求仍保留引用' : '有效业务记录正在使用',
                },
                'ref_no' => $a->ref_no ?? $refs[0]['ref_no'] ?? ($parentId ? '#'.$parentId : null),
                'ref_route' => $route, 'references' => $refs,
                'uploaded_by' => $a->uploaded_by_name ?? $a->uploaded_by ?? null,
                'uploaded_at' => $a->uploaded_at ?? $a->created_at,
            ];
        }
    }

    private function drawings(): iterable
    {
        $active = [];
        foreach (DB::table('erp_technical_drawing_usages')->where('active', 1)
            ->select('revision_id', 'source_no', 'source_name')->cursor() as $u) {
            $active[$u->revision_id][] = ['ref_no' => $u->source_no, 'ref_label' => $u->source_name,
                'ref_route' => '/production/drawing-statistics'];
        }
        $query = DB::table('erp_technical_drawing_revisions as r')
            ->join('erp_technical_drawings as d', 'd.id', 'r.drawing_id')
            ->leftJoin('erp_technical_drawing_revision_files as f', 'r.id', 'f.revision_id')
            ->select('r.id as revision', 'r.version_no', 'r.confirmed_at', 'r.created_at', 'r.created_by_name',
                'd.drawing_no', 'd.current_revision_id', 'd.id as drawing', 'f.id as file_id',
                'r.storage_disk as primary_disk', 'r.storage_path as primary_path',
                'r.original_name as primary_name', 'r.file_size as primary_size',
                'f.storage_disk', 'f.storage_path', 'f.original_name', 'f.file_size')
            ->orderBy('r.id')->orderBy('f.sort');
        // 主表通常镜像首个文件；旧版本也可能只有主表。按版本内实际键去重，不能漏掉旧主文件。
        $primary = null;
        foreach ($query->cursor() as $r) {
            if ($primary && $primary['revision'] !== $r->revision) {
                yield $primary;
                $primary = null;
            }
            $detail = match (true) {
                $r->current_revision_id === $r->revision => '当前版本',
                isset($active[$r->revision]) => '仍有有效使用记录',
                $r->confirmed_at !== null => '已确认版本',
                default => null,
            };
            $base = [
                'module' => 'technical_drawing', 'revision' => $r->revision, 'drawing' => $r->drawing,
                'usage_status' => $detail ? 'in_use' : 'historical', 'usage_detail' => $detail ?? '非当前、未确认且无有效使用的旧版',
                'ref_label' => '工艺图纸 V'.$r->version_no, 'ref_no' => $r->drawing_no,
                'ref_route' => '/production/drawing-statistics', 'references' => $active[$r->revision] ?? [],
                'uploaded_at' => $r->created_at, 'uploaded_by' => $r->created_by_name,
            ];
            if ($r->primary_path !== '' && ($last ?? null) !== $r->revision) {
                $primary = $base + ['table' => 'erp_technical_drawing_revisions', 'id' => $r->revision,
                    'disk' => $r->primary_disk, 'storage_path' => $r->primary_path,
                    'file_name' => $r->primary_name, 'file_size' => $r->primary_size];
            }
            $last = $r->revision;
            if ($r->file_id && $r->storage_path !== '') {
                if ($r->primary_disk === $r->storage_disk && $r->primary_path === $r->storage_path) {
                    $primary = null;
                }
                yield $base + ['table' => 'erp_technical_drawing_revision_files', 'id' => $r->file_id,
                    'disk' => $r->storage_disk, 'storage_path' => $r->storage_path,
                    'file_name' => $r->original_name, 'file_size' => $r->file_size];
            }
        }
        if ($primary) {
            yield $primary;
        }
    }

    private function images(): iterable
    {
        // 现库三张主数据表没有 deleted_at，disabled 仍属有效归档。销售行另存选品快照，也要参与共用保护。
        foreach ([
            'erp_products' => ['image', 'product_code', '商品'],
            'erp_skus' => ['image', 'sku_code', 'SKU'],
            'erp_items' => ['image_url', 'item_code', '物料'],
            'erp_sales_order_lines' => ['image', 'sales_order_id', '销售单行快照'],
        ] as $table => [$field, $code, $label]) {
            foreach (DB::table($table)->whereNotNull($field)->where($field, '<>', '')
                ->select('id', $field.' as path', $code.' as ref', 'created_at')->cursor() as $row) {
                yield [
                    'module' => 'master_image', 'table' => $table, 'id' => $row->id, 'disk' => null,
                    'storage_path' => $row->path, 'file_name' => null, 'uploaded_at' => $row->created_at,
                    'ref_no' => (string) $row->ref, 'ref_label' => $label, 'usage_status' => 'in_use',
                    'usage_detail' => $label.'仍引用此展示图',
                ];
            }
        }
    }

    private function imports(): iterable
    {
        foreach (DB::table('erp_import_batches')->where('stored_path', '<>', '')
            ->select('id', 'stored_path', 'file_name', 'created_at', 'status', 'batch_no')->cursor() as $r) {
            $disk = 'local';
            $legacy = false;
            // 与 MasterImportPipeline::sourceFile 顺序一致，旧根与 public 同名时不可误删公开文件。
            if (preg_match('~^erp-imports/[^/]+$~D', $r->stored_path)
                && $this->paths->localSafe('local', $r->stored_path) && ! Storage::disk('local')->fileExists($r->stored_path)) {
                $legacy = realpath(Storage::disk('local')->path('')) === realpath(storage_path('app/private'))
                    && $this->paths->localSafe('local', $r->stored_path, true) && is_file(storage_path('app/'.$r->stored_path));
                if (! $legacy && $this->paths->localSafe('public', $r->stored_path) && Storage::disk('public')->fileExists($r->stored_path)) {
                    $disk = 'public';
                }
            }
            $history = in_array($r->status, ['confirmed', 'failed', 'cancelled'], true);
            yield [
                'module' => 'import_batch', 'table' => 'erp_import_batches', 'id' => $r->id,
                'disk' => $disk, 'legacy_import' => $legacy, 'storage_path' => $r->stored_path,
                'file_name' => $r->file_name, 'uploaded_at' => $r->created_at, 'ref_no' => $r->batch_no,
                'usage_status' => $history ? 'historical' : 'in_use',
                'usage_detail' => $history ? '导入已结束，保留批次和行明细' : '导入尚未结束',
            ];
        }
    }
}
