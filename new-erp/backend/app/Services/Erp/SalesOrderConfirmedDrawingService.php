<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLine;
use App\Services\Erp\Crm\CrmDrawingRequestService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** 客户确认事实固定在订单行；后续交图、来源转交或默认版本变化都不重取。 */
final class SalesOrderConfirmedDrawingService
{
    public const FIELD = 'confirmed_drawing_revision_ids';
    public const SELECTIONS = 'confirmed_drawing_selections';
    private const PUBLIC_FIELDS = [
        'request_revision_id', 'request_id', 'request_no', 'title', 'subject', 'customer_id',
        'lead_id', 'opportunity_id', 'source_type', 'source_id', 'source_no',
        'revision_id', 'usage_id', 'drawing_id', 'drawing_no', 'drawing_name', 'version_no',
        'designer_name', 'completed_date', 'confirmed_at', 'confirmed_by_legacy_id',
        'confirmed_by_name', 'confirmation_note', 'confirmation_remark',
        'original_name', 'mime_type', 'file_size', 'files', 'file_count', 'selected_file_ids',
    ];

    public static function selectionRules(string $prefix = ''): array
    {
        // lines.* 下的 distinct 会跨行去重。版本只在同一行内唯一，不同设备可共用一次客户确认。
        $versions = $prefix.self::SELECTIONS;
        return [
            $prefix.self::FIELD => 'sometimes|array|max:1000',
            $prefix.self::FIELD.'.*' => 'required|integer|min:1',
            $versions => ['sometimes', 'array', 'max:1000', static function ($attribute, $value, $fail) {
                if (!is_array($value)) return;
                $ids = array_map('intval', array_column($value, 'request_revision_id'));
                if (count($ids) !== count(array_unique($ids))) $fail('同一订单行不能重复选择同一确认版本。');
            }],
            $versions.'.*' => 'required|array',
            $versions.'.*.request_revision_id' => 'required|integer|min:1',
            $versions.'.*.file_ids' => 'nullable|array|min:1|max:200',
            $versions.'.*.file_ids.*' => 'required|integer|min:0',
        ];
    }

    public static function hasSelection(array $line): bool
    {
        return array_key_exists(self::SELECTIONS, $line) || array_key_exists(self::FIELD, $line);
    }

    /** null 表示请求整版。旧快照参与比对时展开其全部文件，避免显式全选造成伪变更。 */
    public static function selections(array $line): array
    {
        if (self::hasSelection($line)) {
            Validator::make(Arr::only($line, [self::FIELD, self::SELECTIONS]), self::selectionRules())->validate();
            $rows = $line[self::SELECTIONS] ?? array_map(fn ($id) => ['request_revision_id' => $id], $line[self::FIELD]);
        } else {
            $rows = array_map(fn ($version) => [
                'request_revision_id' => $version['request_revision_id'],
                'file_ids' => self::allowedFileIds($version) ?? (array_column($version['files'] ?? [], 'id') ?: [0]),
            ], (array) data_get($line, 'drawing_snapshot.confirmed_versions', []));
        }
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['request_revision_id'];
            abort_if(isset($result[$id]), 422, '同一订单行不能重复选择同一确认版本。');
            $result[$id] = ['request_revision_id' => $id, 'file_ids' => isset($row['file_ids']) ? self::sortedIds($row['file_ids']) : null];
        }
        ksort($result);
        return array_values($result);
    }

    public function ids(array $line): array
    {
        return array_column(self::selections($line), 'request_revision_id');
    }

    private static function sortedIds(array $values): array
    {
        $ids = array_unique(array_map('intval', $values));
        sort($ids);
        return $ids;
    }

    public static function allowedFileIds(array $version): ?array
    {
        if (!isset($version['selected_file_ids'])) return null;
        return is_array($version['selected_file_ids']) ? self::sortedIds($version['selected_file_ids']) : [];
    }

    public static function filterRevisionFiles(array $version, array $revisionFiles): array
    {
        $ids = self::allowedFileIds($version);
        if ($ids === null) return $revisionFiles;
        $allowed = array_flip($ids);
        return array_values(array_filter($revisionFiles, fn ($file) => isset($allowed[(int) $file['id']])));
    }

    public static function summaryText(array $versions): string
    {
        $labels = [];
        foreach ($versions as $version) {
            $label = trim(($version['request_no'] ?? '').' '.($version['drawing_no'] ?? $version['drawing_name'] ?? '图纸').' V'.($version['version_no'] ?? ''));
            $files = self::filterRevisionFiles($version, $version['files'] ?? []);
            $names = array_column($files, 'original_name');
            if (!$names && !isset($version['selected_file_ids']) && !empty($version['original_name'])) $names[] = $version['original_name'];
            $labels[] = $label.($names ? '（'.implode('、', $names).'）' : '');
        }
        return implode('；', $labels);
    }

    public function prepare(SalesOrder $order, array $lines, ?object $actor, ?int $customerId = null, array $protectedLineSplits = []): array
    {
        $customerId ??= (int) $order->customer_id;
        $selections = [];
        $needsSnapshots = false;
        foreach (array_values($lines) as $index => $line) {
            if (self::hasSelection($line)) {
                $selections[$index] = self::selections($line);
                $needsSnapshots = $needsSnapshots || $selections[$index] !== [];
            } else $needsSnapshots = $needsSnapshots || !empty($line['id']);
        }
        // 普通空选版不读全单；有引用时只读一次，同时供历史版本复用和逐行客户校验。
        if (!$needsSnapshots) return $selections;
        $existing = $order->exists ? self::frozenVersionsByLine($order->lines()->get(['id', 'drawing_snapshot'])) : [];
        // 已发余额拆行换了 UUID，沿用服务端拆分计划中的原行，不能依赖客户端声明的来源。
        $splitSources = [];
        foreach ($protectedLineSplits as $sourceId => $split) $splitSources[$split['line_uuid']] = $sourceId;
        $verified = [];
        $result = [];
        foreach (array_values($lines) as $index => $line) {
            $lineId = (int) ($line['id'] ?? $splitSources[$line['line_uuid'] ?? ''] ?? 0);
            $known = array_column($existing[$lineId] ?? [], null, 'request_revision_id');
            if (!self::hasSelection($line)) {
                foreach ($known as $version) {
                    abort_unless((int) ($version['customer_id'] ?? 0) === $customerId, 422, '订单已更换客户，请移除原客户确认图纸后重新选择。');
                }
                continue;
            }
            $versions = [];
            foreach ($selections[$index] as ['request_revision_id' => $id, 'file_ids' => $ids]) {
                // 冻结证据只属于原行。另一行可能恰好冻结了别的设备，不能用它绕过新增文件的来源权限。
                $version = $this->reusableVersion($known[$id] ?? null, $customerId, $ids);
                $version ??= $verified[$id] ??= $this->confirmedVersion($order, $id, $actor, $customerId);
                $versions[] = $this->freeze($version, $ids);
            }
            $result[$index] = $versions;
        }
        return $result;
    }

    private function reusableVersion(?array $version, int $customerId, ?array $ids): ?array
    {
        if (!$version || (int) ($version['customer_id'] ?? 0) !== $customerId) return null;
        // 旧客户端请求整版时，文件级快照未必完整，必须按来源重新确认全量。
        if ($ids === null && isset($version['selected_file_ids'])) return null;
        $version['files'] = self::filterRevisionFiles($version, $version['files'] ?? []);
        if ($ids !== null && array_diff($ids, array_column($version['files'], 'id'))) return null;
        return $version;
    }

    /** 旧快照缺少选择标记即代表整版，即使当时只保存了首份文件的元信息。 */
    public static function frozenVersionsByLine(iterable $lines): array
    {
        $result = $legacy = [];
        foreach ($lines as $line) {
            $result[$line->id] = (array) data_get($line->drawing_snapshot, 'confirmed_versions', []);
            foreach ($result[$line->id] as $index => $version) {
                if (isset($version['selected_file_ids'])) {
                    $files = self::filterRevisionFiles($version, $version['files'] ?? []);
                    $result[$line->id][$index] = self::withFiles($version, $files);
                } elseif (!empty($version['revision_id'])) {
                    $legacy[(int) $version['revision_id']][] = [$line->id, $index];
                }
            }
        }
        if (!$legacy) return $result;

        // 仅批量补读原技术版本的文件身份，不重查 CRM 当前可见性。无文件表记录时才使用单文件 ID 0。
        $actual = [];
        $rows = DB::table('erp_technical_drawing_revision_files')->whereIn('revision_id', array_keys($legacy))
            ->orderBy('sort')->orderBy('id')->get(['revision_id', 'id', 'sort', 'file_type', 'original_name', 'mime_type', 'file_size']);
        foreach ($rows as $row) {
            $file = (array) $row;
            unset($file['revision_id']);
            $file['file_type_label'] = TechnicalDrawingApplicationService::FILE_TYPES[$row->file_type] ?? $row->file_type;
            $actual[$row->revision_id][] = $file;
        }
        foreach ($legacy as $revisionId => $positions) {
            foreach ($positions as [$lineId, $index]) {
                $version = $result[$lineId][$index];
                $known = array_column($version['files'] ?? [], null, 'id');
                $files = $actual[$revisionId] ?? [['id' => 0, 'sort' => 1, 'file_type' => 'technical', 'file_type_label' => TechnicalDrawingApplicationService::FILE_TYPES['technical']]];
                if (!isset($known[$files[0]['id']]) && (count($files) === 1 || $files[0]['original_name'] === ($version['original_name'] ?? null))) {
                    $files[0] = array_replace($files[0], Arr::only($version, ['original_name', 'mime_type', 'file_size']));
                }
                $files = array_map(fn ($file) => array_replace($file, $known[$file['id']] ?? []), $files);
                $result[$lineId][$index] = self::withFiles($version, $files);
            }
        }
        return $result;
    }

    private static function publicFiles(array $files): array
    {
        return array_map(fn ($file) => Arr::only($file, ['id', 'sort', 'file_type', 'file_type_label', 'original_name', 'mime_type', 'file_size']), $files);
    }

    private function confirmedVersion(SalesOrder $order, int $id, ?object $actor, int $customerId): array
    {
        abort_unless($actor, 401, '请先登录后选择客户确认图纸。');
        $opportunityId = $order->crmOpportunityOrder?->opportunity_id;
        $version = app(CrmDrawingRequestService::class)->confirmedForOrder($id, $actor, $customerId, $opportunityId ? (int) $opportunityId : null, true);
        abort_unless((int) ($version['revision_id'] ?? 0) > 0 && !empty($version['confirmed_at']), 422, '所选图纸还没有明确的客户确认版本。');
        $version['files'] = self::publicFiles($version['files']);
        return Arr::only(array_replace($version, ['request_revision_id' => $id, 'customer_id' => $customerId]), self::PUBLIC_FIELDS);
    }

    private function freeze(array $version, ?array $ids): array
    {
        $files = self::filterRevisionFiles(['selected_file_ids' => $ids], $version['files']);
        $selected = self::sortedIds(array_column($files, 'id'));
        abort_unless($files && ($ids === null || $ids === $selected), 422, '所选图纸文件不属于该确认版本');
        $version['selected_file_ids'] = $selected;
        return self::withFiles($version, $files);
    }

    private static function withFiles(array $version, array $files): array
    {
        return array_replace($version, [
            'files' => $files, 'file_count' => count($files),
            'original_name' => $files[0]['original_name'] ?? null, 'mime_type' => $files[0]['mime_type'] ?? null, 'file_size' => $files[0]['file_size'] ?? null,
        ]);
    }

    public function snapshot(SalesOrder $order, array $line, ?SalesOrderLine $existing, ?object $actor, ?array $prepared = null, int $index = 0): ?array
    {
        $base = array_key_exists('drawing_snapshot', $line) ? $line['drawing_snapshot'] : $existing?->drawing_snapshot;
        $base = is_array($base) ? $base : null;
        if (is_array($base)) unset($base['confirmed_versions']);
        $versions = (array) data_get($existing?->drawing_snapshot, 'confirmed_versions', []);
        if (self::hasSelection($line)) {
            $versions = $prepared !== null && array_key_exists($index, $prepared)
                ? $prepared[$index] : $this->prepare($order, [$line], $actor)[0];
            $selections = self::selections($line);
            $error = '客户确认图纸选择已变化，请重新预览后保存。';
            abort_unless(count($versions) === count($selections), 422, $error);
            foreach ($selections as $i => $selection) {
                abort_unless((int) $versions[$i]['request_revision_id'] === $selection['request_revision_id']
                    && ($selection['file_ids'] === null || self::allowedFileIds($versions[$i]) === $selection['file_ids']), 422, $error);
            }
        }
        foreach ($versions as $version) {
            abort_unless((int) ($version['customer_id'] ?? 0) === (int) $order->customer_id, 422, '订单已更换客户，请移除原客户确认图纸后重新选择。');
        }
        if ($versions) {
            $base ??= [];
            $base['confirmed_versions'] = $versions;
        }
        return $base;
    }

    public function assertCustomer(SalesOrder $order, array $lines, int $customerId, array $deletedLineIds = []): void
    {
        if ((int) $order->customer_id === $customerId) return;
        $incoming = collect($lines)->filter(fn ($line) => !empty($line['id']))->keyBy('id');
        foreach ($order->lines()->whereNotIn('id', $deletedLineIds)->get(['id', 'drawing_snapshot']) as $existing) {
            if (!(array) data_get($existing->drawing_snapshot, 'confirmed_versions', [])) continue;
            $line = $incoming->get($existing->id);
            abort_unless($line && self::hasSelection($line), 422, '订单已更换客户，请移除原客户确认图纸后重新选择。');
        }
    }

    /** 商业/信息字段保存不会重新同步生产行，客户确认引用仍须独立落到对应行。 */
    public function sync(SalesOrder $order, array $lines, ?object $actor, ?array $prepared = null): void
    {
        $prepared ??= $this->prepare($order, $lines, $actor);
        foreach (array_values($lines) as $index => $line) {
            if (!self::hasSelection($line)) continue;
            $query = $order->lines()->lockForUpdate();
            $saved = !empty($line['id']) ? $query->findOrFail($line['id'])
                : (!empty($line['line_uuid']) ? $query->where('line_uuid', $line['line_uuid'])->firstOrFail() : $query->where('line_no', $index + 1)->firstOrFail());
            $snapshot = $this->snapshot($order, $line, $saved, $actor, $prepared, $index);
            if ($snapshot !== $saved->drawing_snapshot) $saved->update(['drawing_snapshot' => $snapshot]);
        }
    }

}
