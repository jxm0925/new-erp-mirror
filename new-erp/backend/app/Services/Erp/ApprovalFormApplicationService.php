<?php

namespace App\Services\Erp;

use App\Models\Erp\ApprovalFormSubmission;
use App\Models\Erp\ApprovalFormTemplate;
use App\Models\Erp\ApprovalFormVersion;
use App\Models\Erp\ApprovalTask;
use App\Services\Erp\ApprovalProviders\CustomFormSubmissionProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ApprovalFormApplicationService
{
    public const NO_MATCHING_FLOW = '当前未匹配到已启用的审批流程，请核对审批流配置或联系管理员';

    public function __construct(private readonly ApprovalTriggerEngine $triggers) {}

    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)->withCount('submissions');
        $page = $query->orderByDesc('updated_at')->paginate(min(max((int) ($filters['per_page'] ?? 10), 1), 100));
        $page->getCollection()->transform(function (ApprovalFormTemplate $form) {
            $version = ApprovalFormVersion::query()->where('form_template_id', $form->id)
                ->when(
                    $form->current_version > 0,
                    fn ($query) => $query->where('version_no', $form->current_version),
                    fn ($query) => $query->where('version_status', 'draft')->orderByDesc('version_no')
                )->first();
            $schema = (array) ($version?->schema_snapshot ?? []);
            $form->setAttribute('field_count', count($schema['fields'] ?? []));
            $form->setAttribute('current_version_status', $version?->version_status);
            $form->setAttribute('linked_flow_count', DB::table('erp_approval_flow_versions')
                ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(definition_snapshot, '$.form_template_id')) AS UNSIGNED) = ?", [$form->id])
                ->distinct()->count('flow_template_id'));
            return $form;
        });
        return $page;
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = ApprovalFormTemplate::query();
        if ($status = trim((string) ($filters['status'] ?? ''))) $query->where('status', $status);
        if ($module = trim((string) ($filters['business_module'] ?? ''))) $query->where('business_module', $module);
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) {
            $query->where(fn ($q) => $q->where('form_code', 'like', "%{$keyword}%")
                ->orWhere('form_name', 'like', "%{$keyword}%"));
        }
        return $query;
    }

    public function validateBatch(array $filters): array
    {
        $query = $this->filteredQuery($filters);
        if (isset($filters['ids'])) $query->whereIn('id', $filters['ids']);
        $results = [];
        // 与编辑详情保持一致：优先最新草稿，否则校验当前发布版；只读取，不改校验快照。
        $query->with(['versions' => fn ($q) => $q->orderByDesc('version_no')])
            ->chunkById(100, function ($templates) use (&$results) {
                foreach ($templates as $template) {
                    $version = $template->versions->firstWhere('version_status', 'draft')
                        ?: $template->versions->firstWhere('version_no', $template->current_version);
                    $results[] = [
                        'id' => (int) $template->id, 'name' => $template->form_name,
                        'version_no' => $version?->version_no,
                        'validation' => $this->validateSchema((array) ($version?->schema_snapshot ?? [])),
                    ];
                }
            });
        $invalid = count(array_filter($results, fn ($row) => !$row['validation']['valid']));
        return ['scope' => isset($filters['ids']) ? 'ids' : 'filtered', 'total' => count($results),
            'valid' => count($results) - $invalid, 'invalid' => $invalid, 'results' => $results];
    }

    public function summary(): array
    {
        return [
            'total' => ApprovalFormTemplate::query()->count(),
            'enabled' => ApprovalFormTemplate::query()->where('status', 'enabled')->count(),
            'draft' => ApprovalFormTemplate::query()->where('status', 'draft')->count(),
            'disabled' => ApprovalFormTemplate::query()->where('status', 'disabled')->count(),
        ];
    }

    public function show(int $id): ApprovalFormTemplate
    {
        $form = ApprovalFormTemplate::query()->with(['versions' => fn ($q) => $q->orderByDesc('version_no')])->findOrFail($id);
        $draft = $form->versions->firstWhere('version_status', 'draft');
        $current = $form->versions->firstWhere('version_no', $form->current_version);
        $form->setAttribute('editing_version', $draft ?: $current);
        $form->setAttribute('submissions_count', $form->submissions()->count());
        $form->setAttribute('linked_flow_count', DB::table('erp_approval_flow_versions')
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(definition_snapshot, '$.form_template_id')) AS UNSIGNED) = ?", [$form->id])
            ->distinct()->count('flow_template_id'));
        return $form;
    }

    public function saveDraft(?int $id, array $payload, string $operator): ApprovalFormTemplate
    {
        return DB::transaction(function () use ($id, $payload, $operator) {
            $form = $id ? ApprovalFormTemplate::query()->lockForUpdate()->findOrFail($id) : new ApprovalFormTemplate();
            $form->fill(Arr::only($payload, ['form_code', 'form_name', 'business_module', 'description']));
            if (!$form->exists) $form->created_by = $operator;
            $form->updated_by = $operator;
            $form->status = $form->status ?: 'draft';
            $form->save();

            $schema = (array) ($payload['schema'] ?? []);
            $validation = $this->validateSchema($schema);
            $draft = ApprovalFormVersion::query()->where('form_template_id', $form->id)
                ->where('version_status', 'draft')->lockForUpdate()->first();
            if (!$draft) {
                $next = max((int) $form->current_version, (int) ApprovalFormVersion::where('form_template_id', $form->id)->max('version_no')) + 1;
                $draft = new ApprovalFormVersion(['form_template_id' => $form->id, 'version_no' => $next, 'version_status' => 'draft']);
            }
            $draft->schema_snapshot = $schema;
            $draft->validation_snapshot = $validation;
            $draft->updated_by = $operator;
            $draft->save();
            return $this->show($form->id);
        });
    }

    public function publish(int $id, array $payload, string $operator): ApprovalFormTemplate
    {
        return DB::transaction(function () use ($id, $payload, $operator) {
            $form = ApprovalFormTemplate::query()->lockForUpdate()->findOrFail($id);
            if (isset($payload['schema'])) $this->saveDraft($id, $payload, $operator);
            $draft = ApprovalFormVersion::query()->where('form_template_id', $id)
                ->where('version_status', 'draft')->lockForUpdate()->firstOrFail();
            $validation = $this->validateSchema((array) $draft->schema_snapshot);
            if (!$validation['valid']) throw ValidationException::withMessages(['schema' => $validation['errors']]);
            $draft->update([
                'version_status' => 'published', 'validation_snapshot' => $validation,
                'published_by' => $operator, 'published_at' => now(), 'updated_by' => $operator,
            ]);
            $form->update(['status' => 'enabled', 'current_version' => $draft->version_no, 'updated_by' => $operator]);
            return $this->show($form->id);
        });
    }

    public function toggle(int $id, bool $enabled, string $operator): ApprovalFormTemplate
    {
        $form = ApprovalFormTemplate::query()->findOrFail($id);
        if ($enabled && $form->current_version < 1) {
            throw ValidationException::withMessages(['status' => '未发布的自定义表单不能启用。']);
        }
        $form->update(['status' => $enabled ? 'enabled' : 'disabled', 'updated_by' => $operator]);
        return $this->show($id);
    }

    public function copy(int $id, string $operator): ApprovalFormTemplate
    {
        $source = $this->show($id);
        $schema = (array) ($source->editing_version?->schema_snapshot ?? []);
        return $this->saveDraft(null, [
            'form_code' => $source->form_code.'_COPY_'.now()->format('His'),
            'form_name' => $source->form_name.'（复制）',
            'business_module' => $source->business_module,
            'description' => $source->description,
            'schema' => $schema,
        ], $operator);
    }

    public function delete(int $id): void
    {
        DB::transaction(function () use ($id) {
            $form = ApprovalFormTemplate::query()->lockForUpdate()->findOrFail($id);
            if ($form->submissions()->exists()) {
                throw ValidationException::withMessages(['form' => '该表单已有申请记录，不能删除；可以停用。']);
            }
            $referenced = ApprovalFormVersion::query()->where('form_template_id', $form->id)->where('version_status', 'published')->exists()
                || DB::table('erp_approval_flow_versions')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(definition_snapshot, '$.form_template_id')) = ?", [(string) $form->id])->exists();
            if ($referenced) {
                throw ValidationException::withMessages(['form' => '该表单已发布或已被审核流程引用，不能删除；可以停用。']);
            }
            $form->delete();
        });
    }

    public function submit(int $id, array $payload, object $user, ?int $flowTemplateId = null): ApprovalFormSubmission
    {
        return DB::transaction(function () use ($id, $payload, $user, $flowTemplateId) {
            $form = ApprovalFormTemplate::query()->lockForUpdate()->findOrFail($id);
            $data = (array) ($payload['form_data'] ?? []);
            $subject = trim((string) ($payload['subject'] ?? ''));
            $commandId = trim((string) ($payload['client_command_id'] ?? ''));
            $command = [];
            if ($commandId !== '') {
                // 同一表单由模板行锁串行化。先查已提交的命令，再校验当前版本，防止响应丢失后重试产生新申请。
                $key = 'custom_form:'.hash('sha256', $user->legacy_id.':'.$commandId);
                $hash = hash('sha256', json_encode([$id, $flowTemplateId, $subject, $this->orderedFields($data)], JSON_THROW_ON_ERROR));
                $task = ApprovalTask::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($task) {
                    if ($task->business_object_code !== 'CUSTOM_FORM_SUBMISSION'
                        || (int) $task->initiator_id !== (int) $user->legacy_id
                        || ($flowTemplateId !== null && (int) $task->flow_template_id !== $flowTemplateId)
                        || !hash_equals((string) ($task->metadata['submission_hash'] ?? ''), $hash)) {
                        throw new ConflictHttpException('该提交命令号已用于其他申请，请核对后重新提交。');
                    }
                    $submission = ApprovalFormSubmission::query()->where('submitted_by', $user->legacy_id)
                        ->where('form_template_id', $id)->find($task->business_id);
                    if (!$submission) throw new ConflictHttpException('原申请记录与任务不一致，请联系管理员核对。');
                    return $submission->setAttribute('approval_task', $task);
                }
                $command = ['form_command_key' => $key, 'submission_hash' => $hash];
            }
            if ($form->status !== 'enabled' || $form->current_version < 1) {
                throw ValidationException::withMessages(['form' => '自定义表单未启用，不能提交申请。']);
            }
            $version = ApprovalFormVersion::query()->where('form_template_id', $form->id)
                ->where('version_no', $form->current_version)->where('version_status', 'published')->firstOrFail();
            $this->validateSubmission((array) $version->schema_snapshot, $data);
            $operator = (string) ($user->nickname ?: $user->username ?: '系统');
            $submission = ApprovalFormSubmission::create([
                'form_template_id' => $form->id, 'form_version_id' => $version->id,
                'subject' => $subject !== '' ? $subject : $form->form_name,
                'submission_status' => 'submitted', 'form_data' => $data,
                'submitted_by' => $user->legacy_id, 'submitted_by_name' => $operator, 'submitted_at' => now(),
            ]);
            $submission->update(['submission_no' => 'AF'.now()->format('Ymd').str_pad((string) $submission->id, 6, '0', STR_PAD_LEFT)]);

            try {
                $trigger = $this->triggers->dispatch('CUSTOM_FORM_SUBMISSION', $submission->id, 'submit_form', $user, [
                    ...$command,
                    'source_mode' => 'custom_form', 'form_template_id' => $form->id,
                    'subject' => $submission->subject, 'business_no' => $submission->submission_no,
                ], 'MANUAL_START', $flowTemplateId);
            } catch (UniqueConstraintViolationException $exception) {
                // 跨表单误用同一命令时模板锁不同，仍由任务唯一键拦截并回滚，不吞掉无关的唯一约束异常。
                if (!$command || !ApprovalTask::query()->where('idempotency_key', $command['form_command_key'])->lockForUpdate()->first()) {
                    throw $exception;
                }
                throw new ConflictHttpException('该提交命令号已用于其他申请，请核对后重新提交。');
            }
            $task = $trigger['task'] ?? null;
            // 手动申请没有免审落单路径，必须在创建申请的事务内回滚，避免重试留下多张无任务的申请。
            if ($task === null) {
                throw ValidationException::withMessages(['approval_flow' => self::NO_MATCHING_FLOW]);
            }
            $submission->setAttribute('approval_task', $task);
            return $submission;
        }, 3);
    }

    private function orderedFields(array $data): array
    {
        // 字段键的排列不影响内容，附件和多选数组的顺序则应保留。
        if (!array_is_list($data)) ksort($data, SORT_STRING);
        foreach ($data as $key => $value) {
            if (is_array($value)) $data[$key] = $this->orderedFields($value);
        }
        return $data;
    }

    public function validateSchema(array $schema): array
    {
        $errors = [];
        $fields = array_values((array) ($schema['fields'] ?? []));
        if (!$fields) $errors[] = '表单至少需要一个字段。';
        $keys = [];
        $allowedTypes = ['text', 'textarea', 'number', 'date', 'select', 'multi_select', 'user', 'department', 'attachment', 'business_link'];
        foreach ($fields as $index => $field) {
            $prefix = '第'.($index + 1).'个字段';
            $key = trim((string) ($field['key'] ?? ''));
            if (!$key || !preg_match('/^[a-z][a-z0-9_]{1,79}$/', $key)) $errors[] = $prefix.'字段标识格式不正确。';
            if (in_array($key, $keys, true)) $errors[] = '字段标识重复：'.$key;
            $keys[] = $key;
            if (!trim((string) ($field['label'] ?? ''))) $errors[] = $prefix.'缺少字段名称。';
            if (!in_array((string) ($field['type'] ?? ''), $allowedTypes, true)) $errors[] = $prefix.'字段类型不支持。';
            if (in_array((string) ($field['type'] ?? ''), ['select', 'multi_select'], true) && empty($field['options'])) {
                $errors[] = $prefix.'为选择字段，必须配置选项。';
            }
        }
        return ['valid' => !$errors, 'errors' => array_values(array_unique($errors)), 'warnings' => []];
    }

    private function validateSubmission(array $schema, array $data): void
    {
        $rules = [];
        $attributes = [];
        foreach ((array) ($schema['fields'] ?? []) as $field) {
            $key = (string) ($field['key'] ?? '');
            if (!$key) continue;
            $rule = !empty($field['required']) ? ['required'] : ['nullable'];
            $type = (string) ($field['type'] ?? 'text');
            if ($type === 'number') $rule[] = 'numeric';
            elseif ($type === 'date') $rule[] = 'date';
            elseif (in_array($type, ['user', 'department'], true)) {
                $table = $type === 'user' ? 'erp_legacy_admin_users' : 'erp_departments';
                $rule = [...$rule, 'integer', 'min:1', Rule::exists($table, 'legacy_id')->whereNull('deleted_at')->where('status', 'normal')];
            } elseif (in_array($type, ['multi_select', 'attachment'], true)) $rule[] = 'array';
            elseif ($type === 'select' && !empty($field['options'])) $rule[] = 'in:'.collect($field['options'])->pluck('value')->implode(',');
            else $rule[] = 'string';
            $rules[$key] = $rule;
            $attributes[$key] = (string) ($field['label'] ?? $key);
        }
        Validator::make($data, $rules, [], $attributes)->validate();
        if (array_diff_key($data, $rules)) {
            throw ValidationException::withMessages(['form_data' => '申请中有当前表单未定义的字段，请刷新后重新填写。']);
        }
        if (!CustomFormSubmissionProvider::hasFormData($data)) {
            throw ValidationException::withMessages(['form_data' => '请至少填写一项申请内容。']);
        }
    }
}
