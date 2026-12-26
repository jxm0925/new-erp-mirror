<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmSourceChannel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CrmSourceChannelService
{
    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public function options(?int $departmentLegacyId = null, bool $includeDisabled = false): array
    {
        $query = CrmSourceChannel::query();
        if (! $includeDisabled) $query->where('status', 'enabled');
        if ($departmentLegacyId !== null) CrmDepartmentScope::constrain($query, $departmentLegacyId);

        return $query->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'status', 'department_legacy_ids', 'requires_platform_identity', 'sort_order'])
            ->map(fn (CrmSourceChannel $channel) => [
                ...$channel->toArray(), 'department_legacy_ids' => CrmDepartmentScope::ids($channel->department_legacy_ids),
            ])->all();
    }

    public function present(CrmSourceChannel $channel): array
    {
        return [
            ...$channel->toArray(), 'department_legacy_ids' => CrmDepartmentScope::ids($channel->department_legacy_ids),
            'business_version' => $this->version($channel),
        ];
    }

    public function isOnlineChannel(?string $name): bool
    {
        $name = trim((string) $name);
        if ($name === '') return false;
        // 停用后仍需识别历史线上渠道。线索事务内使用当前读，避免早期快照与刚锁定的渠道配置不一致。
        $required = CrmSourceChannel::query()->where('name', $name)->sharedLock()->value('requires_platform_identity');

        return $required ?? ($name === '线上平台');
    }

    public function assertSelectable(?string $name, ?int $departmentLegacyId = null, ?string $current = null): string
    {
        $name = trim((string) $name);
        if ($name === '' || $name === $current) return $name;

        // 新选时锁住渠道直到线索保存完成，避免管理员同时删除尚未入库的引用。
        $query = CrmSourceChannel::query()->where('name', $name)->where('status', 'enabled');
        CrmDepartmentScope::constrain($query, $departmentLegacyId);
        $channel = $query->sharedLock()->first();
        abort_unless($channel, 422, '请选择当前部门适用且启用的来源渠道。');

        return $channel->name;
    }

    public function save(?int $id, array $data, object $actor): array
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            $channel = $id === null ? new CrmSourceChannel : CrmSourceChannel::query()->lockForUpdate()->findOrFail($id);
            $original = $id === null ? null : $channel;
            $context = $this->access->writeContext($actor, 'channel', $id === null ? 'create' : 'edit', $original);
            $ids = $this->access->target($data, $original, $context);
            if ($id !== null) $this->checkVersion($channel, $data['expected_version'] ?? '');
            $before = $id === null ? null : $channel->attributesToArray();

            $channel->code = trim($data['code'] ?? $channel->code ?? '');
            $channel->name = trim($data['name'] ?? $channel->name ?? '');
            $channel->status = $data['status'] ?? $channel->status ?? 'enabled';
            $channel->sort_order = $data['sort_order'] ?? $channel->sort_order ?? 0;
            $channel->requires_platform_identity = $data['requires_platform_identity'] ?? $channel->requires_platform_identity ?? false;
            if (array_key_exists('remark', $data)) $channel->remark = $data['remark'];
            if (array_key_exists('department_legacy_ids', $data)) {
                $channel->department_legacy_ids = $ids ?: null;
            }
            abort_if($channel->code === '' || $channel->name === '', 422, '请填写来源渠道编码与名称。');
            abort_unless(in_array($channel->status, ['enabled', 'disabled'], true), 422, '来源渠道状态无效。');
            foreach (['code' => '来源渠道编码已被使用。', 'name' => '已存在同名来源渠道。'] as $field => $message) {
                if ($channel->isDirty($field) && CrmSourceChannel::query()->where($field, $channel->$field)
                    ->when($id !== null, fn ($query) => $query->where('id', '<>', $id))->exists()) {
                    throw ValidationException::withMessages([$field => $message]);
                }
            }

            if (! $channel->isDirty()) return $this->access->row($this->present($channel->fresh()), $context);
            if ($id === null) $channel->created_by = $actor->legacy_id;
            $channel->updated_by = $actor->legacy_id;
            try {
                $channel->save();
            } catch (UniqueConstraintViolationException) {
                // 并发请求可能同时通过上面的预检，最终由两个唯一索引裁决。
                abort(422, '来源渠道编码或名称已被使用。');
            }
            $channel->refresh();
            $this->log($id === null ? 'create' : 'update', $channel, $before, $actor);

            return $this->access->row($this->present($channel), $context);
        }, 3);
    }

    public function setStatus(int $id, string $status, string $version, object $actor): array
    {
        return $this->save($id, ['status' => $status, 'expected_version' => $version], $actor);
    }

    public function delete(int $id, string $version, object $actor): void
    {
        DB::transaction(function () use ($id, $version, $actor) {
            $channel = CrmSourceChannel::query()->lockForUpdate()->findOrFail($id);
            $this->access->writeContext($actor, 'channel', 'delete', $channel);
            $this->checkVersion($channel, $version);
            abort_if(DB::table('erp_crm_leads')->where('source_channel', $channel->name)->exists(), 422, '来源渠道已有线索引用，请改为停用');
            $this->log('delete', $channel, $channel->attributesToArray(), $actor);
            $channel->delete();
        }, 3);
    }

    private function version(CrmSourceChannel $channel): string
    {
        return hash('sha256', json_encode($channel->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function checkVersion(CrmSourceChannel $channel, string $version): void
    {
        abort_unless(hash_equals($this->version($channel), $version), 409, '来源渠道已被修改，请刷新后重试。');
    }

    private function log(string $action, CrmSourceChannel $channel, ?array $before, object $actor): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'crm_source_channel', 'action' => $action, 'target_type' => $channel->getTable(), 'target_id' => $channel->id,
            'old_snapshot' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'new_snapshot' => $action === 'delete' ? null : json_encode($channel->attributesToArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => '来源渠道基础档案维护', 'operator_id' => $actor->legacy_id,
            'operator_name' => $actor->nickname ?? $actor->username ?? null, 'created_at' => now(),
        ]);
    }
}
