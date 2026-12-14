<?php

namespace App\Services\Erp\ApprovalProviders;

use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalFormVersion;
use Illuminate\Support\Facades\DB;

class CustomFormSubmissionProvider extends DatabaseBusinessObjectProvider
{
    public static function hasFormData(mixed $data): bool
    {
        if (!is_array($data)) return false;
        foreach ($data as $value) {
            if (is_array($value) ? self::hasFormData($value) : is_scalar($value) && filled($value)) return true;
        }
        return false;
    }

    public function context(ApprovalBusinessObject $object, int|string $id, object $initiator): array
    {
        $context = parent::context($object, $id, $initiator);
        $formData = $this->formData($object, $id);
        return [...$context, ...$formData, 'form' => $formData];
    }

    public function snapshot(ApprovalBusinessObject $object, int|string $id, object $initiator): array
    {
        $row = $this->find($object, $id) ?: [];
        $formData = $this->formData($object, $id);
        return [
            'submission_no' => $row['submission_no'] ?? null, 'subject' => $row['subject'] ?? null,
            'submission_status' => $row['submission_status'] ?? null, 'form_data' => $formData,
            'form_fields' => $this->formFields((int) ($row['form_version_id'] ?? 0), $formData, true),
        ];
    }

    public function formFields(int $versionId, array $formData, bool $atSubmission = false): array
    {
        // 只保留已填字段的展示信息。历史任务只能回读提交时的表单版本，不能拿今天的组织名称冒充原始快照。
        $version = ApprovalFormVersion::query()->find($versionId);
        $fields = collect($version?->schema_snapshot['fields'] ?? [])
            ->filter(fn ($field) => isset($field['key']) && array_key_exists($field['key'], $formData));
        $labels = [];
        if ($atSubmission) {
            $ids = fn ($type) => $fields->where('type', $type)->map(fn ($field) => $formData[$field['key']])
                ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))->unique()->values()->all();
            if ($users = $ids('user')) {
                $labels['user'] = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $users)
                    ->get(['legacy_id', 'nickname', 'username'])
                    ->mapWithKeys(fn ($user) => [$user->legacy_id => $user->nickname ?: $user->username])->all();
            }
            if ($departments = $ids('department')) {
                $labels['department'] = DB::table('erp_departments')->whereIn('legacy_id', $departments)->pluck('name', 'legacy_id')->all();
            }
        }
        return $fields->map(function ($field) use ($formData, $labels) {
            $key = $field['key'];
            $type = $field['type'] ?? 'text';
            $value = $formData[$key];
            $options = [];
            if (is_scalar($value) && isset($labels[$type][$value])) {
                $options[] = ['value' => $value, 'label' => $labels[$type][$value]];
            } elseif (in_array($type, ['select', 'multi_select'], true)) {
                $selected = array_map('strval', array_filter((array) $value, 'is_scalar'));
                foreach ($field['options'] ?? [] as $option) {
                    if (isset($option['value']) && in_array((string) $option['value'], $selected, true)) {
                        $options[] = ['value' => $option['value'], 'label' => $option['label'] ?? $option['value']];
                    }
                }
            }
            return ['key' => $key, 'label' => $field['label'] ?? $key, 'type' => $type, 'options' => $options];
        })->values()->all();
    }

    private function formData(ApprovalBusinessObject $object, int|string $id): array
    {
        $raw = DB::table($object->source_table)->where($object->primary_key, $id)->value('form_data');
        if (is_array($raw)) return $raw;
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
