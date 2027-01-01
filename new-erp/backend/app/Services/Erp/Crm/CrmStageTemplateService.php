<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmStageTemplate;
use Illuminate\Support\Facades\DB;

final class CrmStageTemplateService
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    private ?array $templates = null;
    private ?array $departmentRows = null;

    public function enabledTemplates(): array
    {
        return array_values(array_filter($this->templates(), fn ($row) => $row['status'] === 'enabled'));
    }

    public function templates(): array
    {
        return $this->templates ??= CrmStageTemplate::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn ($row) => $this->present($row))->all();
    }

    public function departments(): array
    {
        return $this->departmentRows ??= DB::table('erp_departments')->whereNotNull('legacy_id')->orderBy('sort')->orderBy('legacy_id')
            ->get(['legacy_id', 'parent_legacy_id', 'name', 'status', 'deleted_at', 'trade_type'])->map(fn ($row) => [
                'legacy_id' => (int) $row->legacy_id, 'parent_legacy_id' => (int) $row->parent_legacy_id, 'name' => $row->name, 'status' => $row->status,
                'trade_type' => $row->trade_type, 'selectable' => $row->status === 'normal' && $row->deleted_at === null,
            ])->all();
    }

    public function clearDepartmentCache(): void
    {
        $this->departmentRows = null;
    }

    public function defaultTemplate(): array
    {
        foreach ($this->enabledTemplates() as $template) {
            if ($template['is_default']) {
                return $template;
            }
        }

        abort(422, '请先配置一个启用的默认销售推进模板。');
    }

    /** 从当前部门到根部门，保留历史停用部门的链路；组织数据成环时只访问每个节点一次。 */
    public function departmentPath(?int $departmentLegacyId): array
    {
        if (! $departmentLegacyId) return [];
        $parents = array_column($this->departments(), 'parent_legacy_id', 'legacy_id');
        $visited = [];
        while ($departmentLegacyId && ! isset($visited[$departmentLegacyId])) {
            $visited[$departmentLegacyId] = true;
            $departmentLegacyId = $parents[$departmentLegacyId] ?? null;
        }

        return array_keys($visited);
    }

    public function resolveForDepartment(?int $departmentLegacyId): array
    {
        // 推进模板只取最近命中，其他 CRM 字典则允许继承多个选项。
        foreach ($this->departmentPath($departmentLegacyId) as $departmentId) {
            foreach ($this->enabledTemplates() as $template) {
                if (in_array($departmentId, $template['department_legacy_ids'], true)) {
                    return $template;
                }
            }
        }

        return $this->defaultTemplate();
    }

    public function stageCatalogPayload(): array
    {
        $departments = array_map(fn ($row) => $row + [
            'effective_trade_type' => CrmNineStepCatalog::tradeType($row['legacy_id']),
        ], $this->departments());

        return ['stage_templates' => $this->enabledTemplates(), 'default_stage_template' => $this->defaultTemplate(), 'stage_template_departments' => $departments];
    }

    public function stages(string $scope, ?int $departmentLegacyId = null, bool $includeDisabled = false): array
    {
        $templates = $departmentLegacyId !== null ? [$this->resolveForDepartment($departmentLegacyId)] : ($includeDisabled ? $this->templates() : $this->enabledTemplates());
        $rows = [];
        foreach ($templates as $template) {
            foreach ($template['stages'] as $stage) {
                if ($stage['scope'] === $scope) {
                    $rows[$stage['key']] ??= $stage;
                }
            }
        }

        return array_values($rows);
    }

    public function initialStage(string $scope, ?int $departmentLegacyId): array
    {
        $stages = array_values(array_filter($this->resolveForDepartment($departmentLegacyId)['stages'], fn ($stage) => $stage['scope'] === $scope));
        abort_unless($stages, 422, '该部门的销售推进模板缺少当前业务阶段，请先维护模板。');

        return $stages[0];
    }

    public function wonStage(?int $departmentLegacyId): array
    {
        $stages = array_values(array_filter($this->resolveForDepartment($departmentLegacyId)['stages'], fn ($stage) => $stage['scope'] === 'opportunity' && $stage['milestone'] === 'won'));
        abort_unless($stages, 422, '该部门的销售推进模板缺少商机成交阶段，请先维护模板。');

        return $stages[count($stages) - 1];
    }

    public function present(CrmStageTemplate $template): array
    {
        $row = $template->toArray();
        $row['department_legacy_ids'] = array_values(array_map('intval', $row['department_legacy_ids'] ?? []));
        $row['stages'] = collect($row['stages'])->sortBy('sort_order')->values()->all();

        return $row + ['business_version' => $this->version($template)];
    }

    private function version(CrmStageTemplate $template): string
    {
        return hash('sha256', json_encode($template->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function save(?int $id, array $data, object $actor): array
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            // 锁整个小字典及其索引范围，让默认项与 JSON 部门绑定在并发保存时保持唯一。
            $rows = CrmStageTemplate::query()->orderBy('id')->lockForUpdate()->get();
            $template = $id !== null ? $rows->firstWhere('id', $id) : new CrmStageTemplate;
            abort_unless($template, 404, '销售推进模板不存在。');
            $original = $id === null ? null : $template;
            $context = $this->access->writeContext($actor, 'stage', $id === null ? 'create' : 'edit', $original);
            $ids = $this->access->target($data, $original, $context);
            if ($id !== null) {
                abort_unless(hash_equals($this->version($template), (string) ($data['expected_version'] ?? '')), 409, '销售推进模板已被修改，请刷新后重试。');
            }
            $before = $id !== null ? $template->attributesToArray() : null;
            $values = array_intersect_key($data, array_flip(['code', 'name', 'department_legacy_ids', 'is_default', 'stages', 'status', 'sort_order', 'remark']));
            $values['code'] = trim($values['code'] ?? $template->code ?? '');
            $values['name'] = trim($values['name'] ?? $template->name ?? '');
            $values['status'] ??= $template->status ?? 'enabled';
            $values['sort_order'] ??= $template->sort_order ?? 100;
            if (! array_key_exists('remark', $values)) $values['remark'] = $template->remark;
            $values['is_default'] = (bool) ($values['is_default'] ?? $template->is_default ?? false);
            abort_if(! $context['is_company_admin'] && $values['is_default'] !== (bool) $template->is_default, 403, '仅管理员可设置或变更默认销售推进模板。');
            $values['department_legacy_ids'] = $ids;
            $values['stages'] = $this->normalizeStages($values['stages'] ?? $template->stages ?? []);
            abort_if($values['code'] === '' || $values['name'] === '', 422, '请填写模板编码与名称。');
            if ($id === null) {
                foreach ($rows as $existing) {
                    if ($existing->code === $values['code'] && array_intersect_key($existing->attributesToArray(), $values) == $values) {
                        return $this->access->row($this->present($existing), $context);
                    }
                }
            }
            $this->checkStageChanges($template->stages ?? [], $values['stages']);
            abort_if($values['is_default'] && $values['status'] !== 'enabled', 422, '默认销售推进模板必须保持启用。');
            $otherDefault = false;
            foreach ($rows as $other) {
                if ((int) $other->id === (int) $id) {
                    continue;
                }
                abort_if(mb_strtolower($other->code) === mb_strtolower($values['code']), 422, '模板编码已被使用。');
                foreach ($values['stages'] as $stage) {
                    foreach ($other->stages as $existing) {
                        if ($stage['key'] === $existing['key']) {
                            abort_if(array_intersect_key($stage, array_flip(['label', 'scope', 'probability', 'milestone'])) != array_intersect_key($existing, array_flip(['label', 'scope', 'probability', 'milestone'])), 422, '不同模板共享阶段编码时，名称、适用范围、概率与里程碑必须一致。');
                        } else {
                            abort_if(mb_strtolower($stage['key']) === mb_strtolower($existing['key']) || $stage['key'] === $existing['label'] || $stage['label'] === $existing['key'], 422, '阶段编码与其他模板存在歧义，请使用独立编码。');
                        }
                    }
                }
                if ($other->status !== 'enabled') {
                    continue;
                }
                abort_if($values['status'] === 'enabled' && array_intersect($values['department_legacy_ids'], $other->department_legacy_ids ?? []), 422, '同一部门只能绑定一个启用的销售推进模板。');
                $otherDefault = $otherDefault || (bool) $other->is_default;
            }
            abort_unless(($values['status'] === 'enabled' && $values['is_default']) || $otherDefault, 422, '必须保留一个启用的默认销售推进模板。');
            if ($values['is_default'] && $context['is_company_admin']) {
                foreach ($rows as $other) {
                    if ((int) $other->id !== (int) $id && $other->is_default) {
                        $previous = $other->attributesToArray();
                        $other->fill(['is_default' => false, 'updated_by' => $actor->legacy_id])->save();
                        $this->log('update', $other, $previous, $actor);
                    }
                }
            }
            $template->fill($values + ['updated_by' => $actor->legacy_id]);
            if ($id === null) {
                $template->created_by = $actor->legacy_id;
            }
            if ($template->isDirty()) {
                $template->save();
                $this->log($id !== null ? 'update' : 'create', $template, $before, $actor);
            }
            $this->templates = null;

            return $this->access->row($this->present($template->fresh()), $context);
        }, 3);
    }

    public function setStatus(int $id, string $status, string $version, object $actor): array
    {
        return $this->save($id, ['status' => $status, 'expected_version' => $version], $actor);
    }

    public function delete(int $id, string $version, object $actor): void
    {
        DB::transaction(function () use ($id, $version, $actor) {
            // 沿用保存模板时的全表锁顺序，避免与切换默认模板、复用阶段编码并发。
            $rows = CrmStageTemplate::query()->orderBy('id')->lockForUpdate()->get();
            $template = $rows->firstWhere('id', $id);
            abort_unless($template, 404, '销售推进模板不存在。');
            $this->access->writeContext($actor, 'stage', 'delete', $template);
            abort_unless(hash_equals($this->version($template), $version), 409, '销售推进模板已被修改，请刷新后重试。');
            abort_if($template->is_default, 422, '默认销售推进模板不能删除。');
            foreach ($template->stages as $stage) {
                abort_if($this->stageReferenced($stage), 422, '该推进模板已有业务或历史记录引用，请改为停用。');
            }
            $this->log('delete', $template, $template->attributesToArray(), $actor);
            $template->delete();
            $this->templates = null;
        }, 3);
    }

    private function normalizeStages(array $stages): array
    {
        $keys = [];
        foreach ($stages as &$stage) {
            $stage = array_intersect_key($stage, array_flip(['key', 'label', 'scope', 'probability', 'milestone', 'sort_order']));
            $stage['key'] = trim((string) ($stage['key'] ?? ''));
            $stage['label'] = trim((string) ($stage['label'] ?? ''));
            abort_unless(preg_match('/^[A-Za-z][A-Za-z0-9_]{0,79}$/D', $stage['key']) && $stage['label'] !== '', 422, '请填写有效的阶段编码与名称。');
            abort_if(isset($keys[strtolower($stage['key'])]), 422, '同一模板中的阶段编码不能重复。');
            $keys[strtolower($stage['key'])] = true;
            abort_unless(in_array($stage['scope'] ?? '', ['lead', 'opportunity', 'customer'], true) && in_array($stage['milestone'] ?? '', ['recorded', 'contacted', 'confirmed', 'proposal', 'negotiation', 'won'], true), 422, '阶段适用范围或里程碑无效。');
            abort_if($stage['scope'] === 'opportunity' && strlen($stage['key']) > 30, 422, '商机阶段编码不能超过30个字符。');
            $allowed = ['lead' => ['recorded', 'contacted', 'confirmed'], 'opportunity' => ['proposal', 'negotiation', 'won'], 'customer' => ['won']];
            abort_unless(in_array($stage['milestone'], $allowed[$stage['scope']], true), 422, '里程碑不适用于该阶段范围。');
            $aliases = ['step_1' => 'step_1_self', 'step_2' => 'step_2_discover', 'step_3' => 'step_3_confirm'] + CrmNineStepCatalog::LEGACY
                + array_flip(CrmNineStepCatalog::OPPORTUNITY) + array_combine(CrmNineStepCatalog::LEAD, ['step_1_self', 'step_2_discover', 'step_3_confirm']) + [CrmNineStepCatalog::CUSTOMER => 'step_9_advocacy'];
            abort_if(isset($aliases[$stage['key']]), 422, '阶段编码不能使用系统保留的历史阶段别名。');
            abort_if(isset($aliases[$stage['label']]) && $aliases[$stage['label']] !== $stage['key'], 422, '阶段名称与系统保留的历史阶段存在歧义。');
            $canonicalScopes = ['step_1_self' => 'lead', 'step_2_discover' => 'lead', 'step_3_confirm' => 'lead', 'step_9_advocacy' => 'customer'] + array_fill_keys(array_keys(CrmNineStepCatalog::OPPORTUNITY), 'opportunity');
            abort_if(isset($canonicalScopes[$stage['key']]) && $canonicalScopes[$stage['key']] !== $stage['scope'], 422, '系统兼容阶段编码不能改为其他适用范围，请新增独立编码。');
            $stage['probability'] = trim((string) ($stage['probability'] ?? '')) ?: null;
            abort_if($stage['probability'] !== null && ! preg_match('/^(100|[1-9]?[0-9])%([｜|].*)?$/u', $stage['probability']), 422, '阶段成交概率须为0至100%。');
            $stage['sort_order'] = (int) ($stage['sort_order'] ?? 100);
        }
        unset($stage);
        $stages = collect($stages)->sortBy('sort_order')->values()->all();
        $scopeRank = ['lead' => 0, 'opportunity' => 1, 'customer' => 2];
        $milestoneRank = ['recorded' => 0, 'contacted' => 1, 'confirmed' => 2, 'proposal' => 3, 'negotiation' => 4, 'won' => 5];
        $previousScope = $previousMilestone = -1;
        $labels = [];
        foreach ($stages as $stage) {
            abort_if($scopeRank[$stage['scope']] < $previousScope || $milestoneRank[$stage['milestone']] < $previousMilestone, 422, '阶段须按线索、商机、客户及里程碑的推进顺序排列。');
            abort_if(isset($labels[$stage['label']]) || (isset($keys[strtolower($stage['label'])]) && $stage['label'] !== $stage['key']), 422, '同一模板中的阶段名称不能重复或与其他阶段编码相同。');
            $labels[$stage['label']] = true;
            $previousScope = $scopeRank[$stage['scope']];
            $previousMilestone = $milestoneRank[$stage['milestone']];
        }
        abort_unless(array_filter($stages, fn ($stage) => $stage['scope'] === 'lead') && array_filter($stages, fn ($stage) => $stage['scope'] === 'opportunity'), 422, '模板必须包含线索与商机阶段。');
        abort_unless(array_filter($stages, fn ($stage) => $stage['scope'] === 'opportunity' && $stage['milestone'] === 'won'), 422, '模板必须包含商机成交阶段。');

        return $stages;
    }

    private function checkStageChanges(array $before, array $after): void
    {
        $after = array_column($after, null, 'key');
        foreach ($before as $stage) {
            $replacement = $after[$stage['key']] ?? null;
            if ($replacement && $stage['scope'] === $replacement['scope'] && $stage['milestone'] === $replacement['milestone']) {
                continue;
            }
            abort_if($this->stageReferenced($stage), 422, '该阶段已有业务或历史记录引用，不能删除或更改编码、适用范围与里程碑。');
        }
    }

    private function stageReferenced(array $stage): bool
    {
        $scope = $stage['scope'];
        $tokens = array_values(array_unique(array_merge([$stage['key'], $stage['label']], array_filter(CrmNineStepCatalog::stageValues($scope), fn ($value) => CrmNineStepCatalog::normalizeStage($scope, $value) === $stage['key']))));
        [$table, $field, $logs] = match ($scope) {
            'lead' => ['erp_crm_leads', 'nine_step_stage', 'erp_crm_lead_logs'],
            'opportunity' => ['erp_crm_opportunities', 'stage', 'erp_crm_opportunity_stage_logs'],
            default => ['erp_sales_customers', 'lifecycle_stage', 'erp_crm_customer_logs'],
        };
        if (DB::table($table)->whereIn($field, $tokens)->exists()) {
            return true;
        }
        foreach ($tokens as $token) {
            $pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $token);
            // 转商机后仍保留线索阶段快照，商机视图也可在原单据变更后继续引用阶段。
            if ($scope === 'lead' && (DB::table('erp_crm_opportunities')->whereRaw("JSON_SEARCH(source_snapshot, 'one', ?, NULL, '$**.nine_step_stage') IS NOT NULL", [$pattern])->exists()
                || DB::table('erp_crm_opportunity_stage_logs')->whereRaw("JSON_SEARCH(before_snapshot, 'one', ?, NULL, '$**.nine_step_stage') IS NOT NULL OR JSON_SEARCH(after_snapshot, 'one', ?, NULL, '$**.nine_step_stage') IS NOT NULL", [$pattern, $pattern])->exists())) {
                return true;
            }
            if ($scope === 'opportunity' && (DB::table('erp_crm_saved_views')->whereJsonContains('configuration->filters->stage', $token)->exists()
                || DB::table('erp_operation_logs')->where('target_type', 'crm_saved_view')
                    ->where(fn ($q) => $q->whereJsonContains('old_snapshot->configuration->filters->stage', $token)
                        ->orWhereJsonContains('new_snapshot->configuration->filters->stage', $token))->exists())) {
                return true;
            }
            if (DB::table('erp_crm_followups')->where('subject_type', $scope)->whereRaw("JSON_SEARCH(combat_snapshot, 'one', ?) IS NOT NULL", [$pattern])->exists()
                || DB::table($logs)->whereRaw("JSON_SEARCH(before_snapshot, 'one', ?) IS NOT NULL OR JSON_SEARCH(after_snapshot, 'one', ?) IS NOT NULL", [$pattern, $pattern])->exists()
                || DB::table('erp_crm_daily_reports')->whereRaw("JSON_SEARCH(body, 'one', ?) IS NOT NULL OR JSON_SEARCH(analysis, 'one', ?) IS NOT NULL", [$pattern, $pattern])->exists()) {
                return true;
            }
        }

        return $scope === 'opportunity' && DB::table($logs)->where(fn ($query) => $query->whereIn('from_stage', $tokens)->orWhereIn('to_stage', $tokens))->exists();
    }

    private function log(string $action, CrmStageTemplate $template, ?array $before, object $actor): void
    {
        DB::table('erp_operation_logs')->insert(['module' => 'crm_stage_template', 'action' => $action, 'target_type' => $template->getTable(), 'target_id' => $template->id,
            'old_snapshot' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null, 'new_snapshot' => $action === 'delete' ? null : json_encode($template->attributesToArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => '销售推进模板基础档案维护', 'operator_id' => $actor->legacy_id, 'operator_name' => $actor->nickname ?? $actor->username ?? null, 'created_at' => now()]);
    }
}
