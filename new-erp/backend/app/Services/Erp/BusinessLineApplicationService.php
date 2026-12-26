<?php

namespace App\Services\Erp;

use App\Services\Erp\Crm\CrmBusinessLineReferences;
use App\Services\Erp\Crm\CrmDepartmentScope;
use App\Services\Erp\Crm\CrmSettingsAccessService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BusinessLineApplicationService
{
    private const TABLE = 'erp_business_lines';

    public function __construct(private readonly CrmSettingsAccessService $access) {}

    public static function version(object $row): string
    {
        return hash('sha256', json_encode([
            (int) $row->id, $row->code, $row->name, (int) $row->sort_order, $row->status,
            $row->remark, $row->updated_at, CrmDepartmentScope::ids($row->department_legacy_ids),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function present(object $row): array
    {
        return [
            'id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name,
            'department_legacy_ids' => CrmDepartmentScope::ids($row->department_legacy_ids),
            'sort_order' => (int) $row->sort_order, 'sort' => (int) $row->sort_order,
            'status' => $row->status, 'enabled' => $row->status === 'enabled', 'remark' => $row->remark,
            'business_version' => self::version($row), 'created_by' => $row->created_by, 'updated_by' => $row->updated_by,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    public function save(?int $id, array $data, object $operator): array
    {
        $requestedCode = trim((string) ($data['code'] ?? ''));
        $requestId = $id === null ? ($data['client_request_id'] ?? null) : null;
        $departmentIds = $requestId === null ? [] : CrmDepartmentScope::ids($data['department_legacy_ids'] ?? null);
        $fingerprint = $requestId === null ? null : hash('sha256', json_encode([
            'code' => $requestedCode, 'name' => trim($data['name']),
            'sort_order' => (int) ($data['sort_order'] ?? $data['sort'] ?? 0),
            'status' => $data['status'] ?? 'enabled', 'remark' => $data['remark'] ?? null,
            // 通用项保留原有请求指纹，避免升级前的重试被误判为修改了创建内容。
            ...($departmentIds ? ['department_legacy_ids' => $departmentIds] : []),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        try {
            return DB::transaction(function () use ($id, $data, $operator, $requestedCode, $requestId, $fingerprint): array {
                $old = $id !== null ? DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first() : null;
                abort_if($id !== null && ! $old, 404, '业务线不存在。');
                $context = $this->access->writeContext($operator, 'business_line', $old ? 'edit' : 'create', $old);
                $departmentIds = $this->access->target($data, $old, $context);
                if ($old) $this->checkVersion($old, (string) ($data['expected_version'] ?? ''));
                if ($requestId !== null) {
                    $existing = DB::table(self::TABLE)->where('create_request_id', $requestId)->lockForUpdate()->first();
                    if ($existing) return $this->replay($existing, $fingerprint, $operator);
                }
                $automaticCode = $old === null && $requestedCode === '';
                $values = [
                    'name' => trim($data['name']),
                    'code' => $requestedCode !== '' ? $requestedCode : ($old->code ?? $this->nextCode()),
                    'sort_order' => (int) ($data['sort_order'] ?? $data['sort'] ?? $old->sort_order ?? 0),
                    'status' => $data['status'] ?? $old->status ?? 'enabled',
                    'remark' => array_key_exists('remark', $data) ? $data['remark'] : ($old->remark ?? null),
                    'updated_by' => $operator->legacy_id ?? $operator->id, 'updated_at' => now()->format('Y-m-d H:i:s.u'),
                ];
                if (array_key_exists('department_legacy_ids', $data)) {
                    $values['department_legacy_ids'] = $departmentIds ? json_encode($departmentIds, JSON_THROW_ON_ERROR) : null;
                }
                if ($values['name'] === '') $this->fail('name', '请填写业务线名称。');
                foreach (['code' => '业务线编码已被使用。', 'name' => '已存在同名业务线。'] as $field => $message) {
                    if (DB::table(self::TABLE)->where($field, $values[$field])->when($id, fn ($query) => $query->where('id', '<>', $id))->exists()) {
                        $this->fail($field, $message);
                    }
                }
                if ($old) {
                    DB::table(self::TABLE)->where('id', $id)->update($values);
                } else {
                    do {
                        try {
                            $id = DB::table(self::TABLE)->insertGetId([
                                ...$values, 'created_by' => $operator->legacy_id ?? $operator->id, 'created_at' => $values['updated_at'],
                                'create_request_id' => $requestId, 'create_fingerprint' => $requestId === null ? null : $fingerprint,
                            ]);
                            break;
                        } catch (QueryException $error) {
                            // 人工编码可能恰好抢先占用自动号；在同一事务内续号，避免回滚后反复分配同一个号码。
                            if (! $automaticCode || (int) ($error->errorInfo[1] ?? 0) !== 1062
                                || ! str_contains($error->getMessage(), 'erp_business_lines_code_unique')) throw $error;
                            $values['code'] = $this->nextCode();
                        }
                    } while (true);
                }
                $new = DB::table(self::TABLE)->where('id', $id)->first();
                $this->log($old ? 'update' : 'create', $old, $new, $operator);
                return $this->access->row(self::present($new), $context);
            }, 5);
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            if ($requestId !== null) {
                $existing = DB::table(self::TABLE)->useWritePdo()->where('create_request_id', $requestId)->first();
                if ($existing) return $this->replay($existing, $fingerprint, $operator);
            }
            if (str_contains($error->getMessage(), 'erp_business_lines_code_unique')) $this->fail('code', '业务线编码已被使用。');
            if (str_contains($error->getMessage(), 'erp_business_lines_name_unique')) $this->fail('name', '已存在同名业务线。');
            throw $error;
        }
    }

    public function setStatus(int $id, string $status, string $version, object $operator): array
    {
        return DB::transaction(function () use ($id, $status, $version, $operator): array {
            $old = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            abort_unless($old, 404, '业务线不存在。');
            $context = $this->access->writeContext($operator, 'business_line', 'edit', $old);
            $this->access->target([], $old, $context);
            $this->checkVersion($old, $version);
            if ($old->status === $status) return $this->access->row(self::present($old), $context);
            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => $status, 'updated_by' => $operator->legacy_id ?? $operator->id,
                'updated_at' => now()->format('Y-m-d H:i:s.u'),
            ]);
            $new = DB::table(self::TABLE)->where('id', $id)->first();
            $this->log($status === 'enabled' ? 'enable' : 'disable', $old, $new, $operator);
            return $this->access->row(self::present($new), $context);
        }, 5);
    }

    public function delete(int $id, string $version, object $operator): void
    {
        DB::transaction(function () use ($id, $version, $operator) {
            // 下游写入按名称持有共享锁。先锁字典行再读取引用，避免读到等待锁之前的快照。
            $old = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            abort_unless($old, 404, '业务线不存在。');
            $this->access->writeContext($operator, 'business_line', 'delete', $old);
            $this->checkVersion($old, $version);
            abort_if(app(CrmBusinessLineReferences::class)->exists($old), 422, '业务线已有业务或历史记录引用，请改为停用。');
            $this->log('delete', $old, null, $operator);
            DB::table(self::TABLE)->where('id', $id)->delete();
        }, 5);
    }

    private function nextCode(): string
    {
        do {
            $code = app(DocumentNumberService::class)->next('business_line', 'BL');
        } while (DB::table(self::TABLE)->where('code', $code)->lockForUpdate()->exists());
        return $code;
    }

    private function replay(object $row, string $fingerprint, object $operator): array
    {
        // 幂等请求命中的档案可能已被管理员转挂，不能把现值回传给原部门。
        $context = $this->access->writeContext($operator, 'business_line', 'create', $row);
        if (! hash_equals((string) $row->create_fingerprint, $fingerprint)) {
            $this->fail('client_request_id', '该保存请求已用于其他业务线内容，请刷新后重试。');
        }
        return $this->access->row(self::present($row), $context);
    }

    private function checkVersion(object $row, string $version): void
    {
        abort_unless(hash_equals(self::version($row), $version), 409, '业务线已被其他人修改，请刷新后重新编辑。');
    }

    private function log(string $action, ?object $old, ?object $new, object $operator): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'business_line', 'action' => $action, 'target_type' => self::TABLE, 'target_id' => $new->id ?? $old->id,
            'old_snapshot' => $old ? json_encode(self::present($old), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'new_snapshot' => $new ? json_encode(self::present($new), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'reason' => '业务线基础档案维护', 'operator_id' => $operator->legacy_id ?? $operator->id,
            'operator_name' => $operator->nickname ?? $operator->username ?? null, 'created_at' => now(),
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
