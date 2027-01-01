<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmCustomerPool;
use App\Services\Erp\CachesRequestReads;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Scoped]
final class CrmCustomerPoolService
{
    use CachesRequestReads;

    public function __construct(private readonly CrmSettingsAccessService $access) {}

    private function dictionary(): Collection
    {
        // 含停用池及历史别名，仅用于名称映射；选用资格仍由 selectable 按部门实时锁读。
        return $this->rememberRead(__FUNCTION__, fn () => CrmCustomerPool::query()->orderBy('id')->get());
    }

    public function normalize(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        foreach ($this->dictionary() as $pool) {
            if ($value === $pool->pool_code || $value === $pool->pool_name || in_array($value, $pool->legacy_aliases ?? [], true)) {
                return $pool->pool_name;
            }
        }

        // 未收录的历史原值保留，不能以字典维护阻止历史记录读取和无关编辑。
        return $value;
    }

    public function assertSelectable(?string $value, ?string $scope = null, ?string $current = null, ?int $departmentLegacyId = null): ?string
    {
        $name = $this->normalize($value);
        if ($name === null) {
            return null;
        }
        if ($current !== null && $name === $this->normalize($current)) {
            return $current;
        }
        $pool = $this->selectable($name, $scope, $departmentLegacyId);
        abort_unless($pool, 422, '请选择当前部门和阶段适用且启用的客户池。');

        return $pool->pool_name;
    }

    public function defaultFor(string $scope, ?int $departmentLegacyId = null): ?string
    {
        $query = CrmCustomerPool::query()->where('status', 'enabled')->whereJsonContains('applicable_scopes', $scope);
        CrmDepartmentScope::constrain($query, $departmentLegacyId);
        $pools = $query->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())
            ->orderBy('sort_order')->orderBy('id')
            ->get(['pool_name', 'applicable_scopes', 'default_scopes', 'department_legacy_ids'])->toArray();

        return $this->defaultsForDepartment($pools, $departmentLegacyId)[$scope] ?? null;
    }

    /** 表单目录与正式写入共用解析规则。传入按 sort_order、id 排序的启用池，避免逐部门和业务域查询。 */
    public function defaultsForDepartment(array $pools, ?int $departmentLegacyId): array
    {
        $path = app(CrmStageTemplateService::class)->departmentPath($departmentLegacyId);
        $defaults = ['lead' => null, 'opportunity' => null, 'customer' => null];
        $ranks = [];
        foreach ($pools as $pool) {
            $ids = CrmDepartmentScope::ids($pool['department_legacy_ids']);
            $matches = array_intersect($path, $ids);
            if ($ids && !$matches) continue;
            // 每层先取本部门专属默认，再取历史多部门默认。保留上级继承，最后才用公司默认。
            $rank = $ids ? 2 * array_key_first($matches) + (count($ids) === 1 ? 0 : 1) : 2 * count($path);
            foreach ($pool['applicable_scopes'] as $scope) {
                if (!array_key_exists($scope, $defaults)) continue;
                $priority = in_array($scope, $pool['default_scopes'] ?? [], true) ? $rank : 2 * count($path) + 1;
                if (isset($ranks[$scope]) && $ranks[$scope] <= $priority) continue;
                $ranks[$scope] = $priority;
                $defaults[$scope] = $pool['pool_name'];
            }
        }

        return $defaults;
    }

    private function selectable(string $name, ?string $scope, ?int $departmentLegacyId): ?CrmCustomerPool
    {
        $query = CrmCustomerPool::query()->where('pool_name', $name)->where('status', 'enabled');
        if ($scope !== null) $query->whereJsonContains('applicable_scopes', $scope);
        CrmDepartmentScope::constrain($query, $departmentLegacyId);

        // 与默认匹配同用共享锁，避免两个并发录单同时将同一个默认池升级为排他锁。
        return $query->sharedLock()->first();
    }

    public function sqlName(string $column): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $column)) {
            throw new \InvalidArgumentException('Invalid pool column');
        }

        return "COALESCE((SELECT pool_name FROM erp_crm_customer_pools AS crm_pool_dict WHERE crm_pool_dict.pool_name = {$column} OR crm_pool_dict.pool_code = {$column} OR JSON_CONTAINS(crm_pool_dict.legacy_aliases, JSON_QUOTE({$column})) ORDER BY crm_pool_dict.id LIMIT 1), NULLIF({$column}, ''))";
    }

    public function queryNames(?string $value): array
    {
        $name = $this->normalize($value);
        $pool = $this->dictionary()->first(fn ($row) => $row->pool_name === $name);
        // 原查询按数据库排序规则匹配（如大小写、重音）。字典精确未命中时仍保留该语义。
        if (!$pool && $name !== null) {
            $pool = $this->rememberRead('pool:'.$name, fn () => CrmCustomerPool::query()->where('pool_name', $name)->first());
        }

        return $pool ? array_values(array_unique(array_merge([$pool->pool_name, $pool->pool_code], $pool->legacy_aliases ?? []))) : [(string) $value];
    }

    public function options(?string $scope = null, ?int $departmentLegacyId = null): array
    {
        return $this->optionsForDepartments($scope, $departmentLegacyId === null ? null : [$departmentLegacyId]);
    }

    public function optionsForDepartments(?string $scope, ?array $departmentLegacyIds): array
    {
        $query = CrmCustomerPool::query()->where('status', 'enabled')->when($scope, fn ($q) => $q->whereJsonContains('applicable_scopes', $scope));
        if ($departmentLegacyIds !== null) CrmDepartmentScope::constrainMany($query, $departmentLegacyIds);

        return $query->orderBy('sort_order')->orderBy('id')->get()->map(fn ($p) => $this->present($p))->all();
    }

    public function present(CrmCustomerPool $pool): array
    {
        return [
            ...$pool->toArray(), 'department_legacy_ids' => CrmDepartmentScope::ids($pool->department_legacy_ids),
            'default_scopes' => $pool->default_scopes ?? [],
            'business_version' => $this->version($pool), 'name' => $pool->pool_name, 'code' => $pool->pool_code,
        ];
    }

    private function version(CrmCustomerPool $pool): string
    {
        $attributes = $pool->getAttributes();
        $attributes['department_legacy_ids'] = CrmDepartmentScope::ids($pool->department_legacy_ids);

        return hash('sha256', json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function save(?int $id, array $data, object $actor): array
    {
        $saved = DB::transaction(function () use ($id, $data, $actor) {
            // 名称与别名共用一个命名空间；锁字典防止并发把同一历史值认到两个池。
            $rows = CrmCustomerPool::query()->orderBy('id')->lockForUpdate()->get();
            $pool = $id !== null ? $rows->firstWhere('id', $id) : new CrmCustomerPool;
            abort_unless($pool, 404, '客户池不存在。');
            $original = $id === null ? null : $pool;
            $context = $this->access->writeContext($actor, 'pool', $id === null ? 'create' : 'edit', $original);
            $ids = $this->access->target($data, $original, $context);
            if ($id !== null) {
                $this->checkVersion($pool, $data['expected_version'] ?? '');
            }
            $before = $id !== null ? $pool->attributesToArray() : null;
            $values = array_intersect_key($data, array_flip(['pool_code', 'pool_name', 'group_code', 'applicable_scopes', 'legacy_aliases', 'sort_order', 'status']));
            if (array_key_exists('department_legacy_ids', $data)) {
                $values['department_legacy_ids'] = $ids ?: null;
            }
            $values['pool_code'] = trim($values['pool_code'] ?? $pool->pool_code ?? '');
            $values['pool_name'] = trim($values['pool_name'] ?? $pool->pool_name ?? '');
            $values['status'] ??= $pool->status ?? 'enabled';
            $values['sort_order'] ??= $pool->sort_order ?? 0;
            $values['applicable_scopes'] = array_values(array_unique($values['applicable_scopes'] ?? $pool->applicable_scopes ?? []));
            $defaults = array_key_exists('default_scopes', $data) ? ($data['default_scopes'] ?? []) : ($pool->default_scopes ?? []);
            if ($values['status'] !== 'enabled') $defaults = [];
            abort_unless(is_array($defaults) && array_is_list($defaults)
                && !array_filter($defaults, fn ($scope) => !in_array($scope, ['lead', 'opportunity', 'customer'], true))
                && !array_diff($defaults, $values['applicable_scopes'])
                && count(array_unique($defaults)) === count($defaults), 422, '默认范围须为适用范围的子集，且不可重复。');
            // 主动清空存 []，区别于尚未回填的 NULL，避免重入初始化时恢复已撤销的默认池。
            $values['default_scopes'] = $defaults ?: ($pool->default_scopes === null ? null : []);
            $aliases = array_values(array_unique(array_filter(array_map('trim', $values['legacy_aliases'] ?? $pool->legacy_aliases ?? []))));
            if ($id && $pool->pool_name !== $values['pool_name']) {
                $aliases[] = $pool->pool_name;
            }
            $values['legacy_aliases'] = array_values(array_diff(array_unique($aliases), [$values['pool_name'], $values['pool_code']]));
            abort_if($values['pool_code'] === '' || $values['pool_name'] === '' || ! $values['applicable_scopes'], 422, '请填写编码、名称与适用范围。');
            $tokens = array_merge([$values['pool_code'], $values['pool_name']], $values['legacy_aliases']);
            foreach ($rows as $other) {
                if ((int) $other->id !== (int) $id && array_intersect($tokens, array_merge([$other->pool_code, $other->pool_name], $other->legacy_aliases ?? []))) {
                    if ($id === null && $other->pool_code === $values['pool_code'] && $other->pool_name === $values['pool_name']
                    && $other->group_code === ($values['group_code'] ?? 'lead')
                    && CrmDepartmentScope::ids($other->department_legacy_ids) === ($values['department_legacy_ids'] ?? [])
                    && ($other->default_scopes ?? []) === $defaults
                    && $other->applicable_scopes === $values['applicable_scopes'] && $other->legacy_aliases === $values['legacy_aliases']
                    && $other->sort_order === (int) ($values['sort_order'] ?? 0) && $other->status === ($values['status'] ?? 'enabled')) {
                        return $this->access->row($this->present($other), $context);
                    }
                    throw ValidationException::withMessages(['pool_name' => '编码、名称或历史别名已被其他客户池使用。']);
                }
            }
            // 只解除完全同域的冲突。历史多部门池还服务其他部门，解析时让位于单部门默认，不能整池撤销。
            if ($defaults) {
                foreach ($rows as $other) {
                    if ((int) $other->id === (int) $id || CrmDepartmentScope::ids($other->department_legacy_ids) !== $ids) continue;
                    if (!array_intersect($other->default_scopes ?? [], $defaults)) continue;
                    abort_unless($context['permissions']['edit'], 403, '替换已有默认池需要客户池编辑权限。');
                    $previous = $other->attributesToArray();
                    $remaining = array_values(array_diff($other->default_scopes, $defaults));
                    $other->fill(['default_scopes' => $remaining, 'updated_by' => $actor->legacy_id])->save();
                    $this->log('update', $other, $previous, $actor);
                }
            }
            $pool->fill($values + ['updated_by' => $actor->legacy_id]);
            if ($id === null) {
                $pool->created_by = $actor->legacy_id;
            }
            if ($pool->isDirty()) {
                $pool->save();
                $this->log($id !== null ? 'update' : 'create', $pool, $before, $actor);
            }

            // 无实质变更时也从数据库原值计算版本，避免 JSON 序列化空格导致下一次误报冲突。
            return $this->access->row($this->present($pool->fresh()), $context);
        }, 3);
        $this->clearCache();
        return $saved;
    }

    public function setStatus(int $id, string $status, string $version, object $actor): array
    {
        return $this->save($id, ['status' => $status, 'expected_version' => $version], $actor);
    }

    public function delete(int $id, string $version, object $actor): void
    {
        DB::transaction(function () use ($id, $version, $actor) {
            $pool = CrmCustomerPool::query()->lockForUpdate()->findOrFail($id);
            $this->access->writeContext($actor, 'pool', 'delete', $pool);
            $this->checkVersion($pool, $version);
            $names = array_merge([$pool->pool_name, $pool->pool_code], $pool->legacy_aliases ?? []);
            foreach (['erp_crm_leads', 'erp_crm_opportunities', 'erp_sales_customers'] as $table) {
                abort_if(DB::table($table)->whereIn('customer_pool', $names)->exists(), 422, '客户池已有业务引用，请改为停用。');
            }
            foreach ($names as $name) {
                $quoted = json_encode($name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $followup = DB::table('erp_crm_followups')->whereRaw("JSON_CONTAINS(combat_snapshot, ?, '$.pool_before') OR JSON_CONTAINS(combat_snapshot, ?, '$.pool_after')", [$quoted, $quoted])->exists();
                $pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $name);
                $daily = DB::table('erp_crm_daily_reports')->whereRaw("JSON_SEARCH(body, 'one', ?, NULL, '$**.pool', '$**.customer_pool') IS NOT NULL", [$pattern])->exists();
                abort_if($followup || $daily, 422, '客户池已有历史跟进或日报引用，请改为停用。');
            }
            $this->log('delete', $pool, $pool->attributesToArray(), $actor);
            $pool->delete();
        }, 3);
        $this->clearCache();
    }

    private function checkVersion(CrmCustomerPool $pool, string $version): void
    {
        abort_unless(hash_equals($this->version($pool), $version), 409, '客户池已被修改，请刷新后重试。');
    }

    private function log(string $action, CrmCustomerPool $pool, ?array $before, object $actor): void
    {
        DB::table('erp_operation_logs')->insert(['module' => 'crm_customer_pool', 'action' => $action, 'target_type' => $pool->getTable(), 'target_id' => $pool->id,
            'old_snapshot' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE) : null, 'new_snapshot' => $action === 'delete' ? null : json_encode($pool->attributesToArray(), JSON_UNESCAPED_UNICODE),
            'reason' => '客户池基础档案维护', 'operator_id' => $actor->legacy_id, 'operator_name' => $actor->nickname ?? $actor->username ?? null, 'created_at' => now()]);
    }
}
