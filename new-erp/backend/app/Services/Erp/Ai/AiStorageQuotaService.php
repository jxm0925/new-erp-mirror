<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\Crm\CrmAssignmentAccessService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** 只核算未删除的知识库文档及对话附件原件。暂存、模型上下文和对话分支文本不计入空间。 */
final class AiStorageQuotaService
{
    public const DEFAULT_MB = 2048;
    public const INSUFFICIENT_SPACE = '文件空间额度不足（个人知识库与对话附件共用额度），请清理部分旧文件或联系部门负责人/管理员调整额度。';
    private const MAX_MB = ['all' => 51200, 'department' => 20480];
    private const SERVICE_CODE = 'ai_storage_quota';
    private const CATEGORY = 'ai_storage';
    private const PROVIDER = 'AI 员工文件空间配额';

    public function __construct(
        private readonly AiToolAccess $access,
        private readonly CrmAssignmentAccessService $departments,
    ) {}

    private function employees(): Builder
    {
        return DB::table('erp_legacy_admin_users')->whereNull('deleted_at')->where('legacy_id', '>', 0)
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active']);
    }

    /** 保存文档、发送附件、清理与调整额度均先锁这一行，避免首条记录不存在时两个入口同时占用最后的空间。 */
    public function lockOwner(int $uid, int $status = 401): void
    {
        $owner = $this->employees()->where('legacy_id', $uid)->lockForUpdate()->first(['legacy_id']);
        abort_unless($owner, $status, '员工账号不存在或已停用。');
    }

    public function assertCapacity(int $uid, int $additionalBytes): void
    {
        // 调低到已用量以下后仍允许修改文字或移除原件。
        if ($additionalBytes <= 0) return;
        abort_if($additionalBytes > $this->summaryForUser($uid)['remaining_bytes'], 422, self::INSUFFICIENT_SPACE);
    }

    /** null 仅代表超级管理员。无权限返回 403，负责人没有有效根部门时返回空数组。 */
    public function managedUserIds(object $actor): ?array
    {
        $scope = $this->access->storageScope($actor);
        abort_unless($scope, 403, '没有员工文件空间管理权限。');
        if ($scope === 'all') return null;

        // 仅复用在用部门的递归方法，不使用 CRM 角色的“全部数据”范围或任务授权。
        $lock = DB::transactionLevel() > 0;
        $roots = DB::table('erp_department_users')->where('user_legacy_id', $actor->legacy_id)
            ->where('is_principal', true)->when($lock, fn ($q) => $q->sharedLock())
            ->pluck('department_legacy_id')->all();
        $ids = $this->departments->expandDepartments($roots, $lock);
        if (!$ids) return [];
        $members = DB::table('erp_department_users')->whereIn('department_legacy_id', $ids)
            ->when($lock, fn ($q) => $q->sharedLock())->pluck('user_legacy_id')->all();
        return $this->employees()->whereIntegerInRaw('legacy_id', $members)->orderBy('legacy_id')
            ->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
    }

    public function assertManaged(object $actor, int $uid): string
    {
        $ids = $this->managedUserIds($actor);
        $allowed = $ids === null ? $this->employees()->where('legacy_id', $uid)->exists() : in_array($uid, $ids, true);
        abort_unless($allowed, 403, '该员工不在可管理范围内。');
        return $ids === null ? 'all' : 'department';
    }

    private function config(): Builder
    {
        return DB::table('erp_third_party_services')->where('service_code', self::SERVICE_CODE)->where('category', self::CATEGORY);
    }

    public function updateQuota(object $actor, int $uid, ?int $mb): array
    {
        return DB::transaction(function () use ($actor, $uid, $mb) {
            $this->lockOwner($uid, 403);
            $scope = $this->assertManaged($actor, $uid);
            $max = self::MAX_MB[$scope];
            abort_if($mb !== null && ($mb < 100 || $mb > $max), 422, "文件空间额度须在 100 至 {$max} MB 之间。");

            // 首次配置可能同时来自两个部门。先由 service_code 唯一索引仲裁，再锁定这一行合并单人的修改。
            // 若该编码已被其他分类占用则拒绝更新，绝不覆盖其他第三方服务。
            $now = now();
            $created = DB::table('erp_third_party_services')->insertOrIgnore([
                'service_code' => self::SERVICE_CODE, 'category' => self::CATEGORY, 'provider_name' => self::PROVIDER,
                'enabled' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = $this->config()->lockForUpdate()->first(['id', 'config_json', 'business_version']);
            abort_unless($row, 409, '员工文件空间配置冲突，请联系管理员。');
            $config = json_decode($row->config_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $quotas = $config['user_quotas_mb'] ?? [];
            $meta = $config['updated_meta'] ?? [];
            $previous = $quotas[$uid] ?? null;
            if ($mb === null) unset($quotas[$uid]);
            else $quotas[$uid] = $mb;
            $name = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
            $meta[$uid] = ['by_id' => (int) $actor->legacy_id, 'by_name' => $name, 'at' => $now->toIso8601String()];
            $config['user_quotas_mb'] = (object) $quotas;
            $config['updated_meta'] = (object) $meta;
            $this->config()->where('id', $row->id)->update([
                'provider_name' => self::PROVIDER, 'enabled' => 1,
                'config_json' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'business_version' => $created ? 1 : $row->business_version + 1, 'updated_at' => $now,
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name,
            ]);
            DB::table('erp_operation_logs')->insert([
                'module' => 'ai', 'action' => 'storage_quota', 'target_type' => 'erp_legacy_admin_users', 'target_id' => $uid,
                'old_snapshot' => json_encode(['quota_mb' => $previous], JSON_THROW_ON_ERROR),
                'new_snapshot' => json_encode(['quota_mb' => $mb], JSON_THROW_ON_ERROR),
                'operator_id' => $actor->legacy_id, 'operator_name' => $name,
            ]);
            return $this->summaryForUser($uid);
        }, 3);
    }

    public function summaryForUser(int $uid): array
    {
        return $this->summaries([$uid])[$uid];
    }

    /** 单人与管辖范围走相同的聚合查询。数据库按员工分组，不把聊天正文、附件内容或原件地址读入列表。 */
    private function summaries(array $uids): array
    {
        if (!$uids) return [];
        $json = $this->config()->where('enabled', 1)->value('config_json');
        $quotas = json_decode($json ?? '{}', true, 512, JSON_THROW_ON_ERROR)['user_quotas_mb'] ?? [];
        $personal = DB::table('erp_ai_personal_docs')->whereNull('deleted_at')->whereIntegerInRaw('user_legacy_id', $uids)
            ->where('category', '!=', AiPersonalMemoryService::MEMORY_CATEGORY)
            ->groupBy('user_legacy_id')->selectRaw('user_legacy_id, SUM(media_bytes) AS bytes')->pluck('bytes', 'user_legacy_id');

        // 早期 MySQL 8 的 JSON_TABLE 直接映射 JSON null 会报错。只展开数组下标和必填属性，
        // 可空的 oss_key 在外层判断 JSON 类型，避免把已清理的 null 当成字符串 "null"。
        $key = "JSON_EXTRACT(m.attachments_json, CONCAT('$[', f.pos - 1, '].oss_key'))";
        $deleted = "JSON_EXTRACT(m.attachments_json, CONCAT('$[', f.pos - 1, '].oss_deleted'))";
        $chat = DB::table('erp_ai_sessions as s')->join('erp_ai_messages as m', 'm.session_id', '=', 's.id')
            ->crossJoin(DB::raw("JSON_TABLE(IF(JSON_TYPE(m.attachments_json) = 'ARRAY', m.attachments_json, JSON_ARRAY()),
                '$[*]' COLUMNS (pos FOR ORDINALITY, bytes BIGINT PATH '$.size', kind VARCHAR(32) PATH '$.kind')) AS f"))
            ->whereIntegerInRaw('s.user_legacy_id', $uids)->whereNull('s.deleted_at')->whereNotNull('m.attachments_json')
            ->whereRaw("JSON_TYPE({$key}) = 'STRING' AND TRIM(JSON_UNQUOTE({$key})) <> ''")
            ->whereRaw("COALESCE(JSON_UNQUOTE({$deleted}), 'false') IN ('false','0','null')")
            ->groupBy('s.user_legacy_id')->selectRaw("s.user_legacy_id, SUM(f.bytes) AS bytes, COUNT(*) AS files,
                SUM(f.kind = 'image') AS images, SUM(f.kind = 'archive') AS archives,
                COUNT(DISTINCT s.id) AS sessions, MAX(m.created_at) AS last_uploaded_at")
            ->get()->keyBy('user_legacy_id');

        $result = [];
        foreach ($uids as $uid) {
            $files = $chat->get($uid);
            $personalBytes = (int) $personal->get($uid, 0);
            $chatBytes = (int) ($files->bytes ?? 0);
            $count = (int) ($files->files ?? 0);
            $images = (int) ($files->images ?? 0);
            $archives = (int) ($files->archives ?? 0);
            $used = $personalBytes + $chatBytes;
            $mb = (int) ($quotas[$uid] ?? self::DEFAULT_MB);
            $max = $mb * 1024 * 1024;
            $result[$uid] = [
                'user_legacy_id' => $uid, 'personal_kb_bytes' => $personalBytes, 'chat_attachment_bytes' => $chatBytes,
                'chat_file_count' => $count, 'image_count' => $images, 'archive_count' => $archives,
                'doc_count' => $count - $images - $archives, 'session_count' => (int) ($files->sessions ?? 0),
                'last_uploaded_at' => $files->last_uploaded_at ?? null,
                'used_bytes' => $used, 'total_used_bytes' => $used, 'quota_mb' => $mb, 'quota_bytes' => $max, 'max_bytes' => $max,
                'remaining_bytes' => max(0, $max - $used), 'is_custom_quota' => isset($quotas[$uid]),
                'usage_percent' => round($used * 100 / $max, 2),
            ];
        }
        return $result;
    }

    public function users(object $actor, array $filters): array
    {
        $managed = $this->managedUserIds($actor);
        $scope = $managed === null ? 'all' : 'department';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 10)));
        $keyword = trim($filters['keyword'] ?? '');
        $employees = $this->employees()->when($managed !== null, fn ($q) => $q->whereIntegerInRaw('legacy_id', $managed))
            ->get(['legacy_id', 'nickname', 'username']);
        $uids = $employees->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
        $summaries = $this->summaries($uids);
        $departments = DB::table('erp_department_users as du')->join('erp_departments as d', 'd.legacy_id', '=', 'du.department_legacy_id')
            ->whereIntegerInRaw('du.user_legacy_id', $uids)->whereNull('d.deleted_at')->where('d.status', 'normal')
            ->orderBy('d.sort')->orderBy('d.legacy_id')->get(['du.user_legacy_id', 'd.name'])->groupBy('user_legacy_id');
        $kpi = [
            'scope' => $scope, 'default_quota_mb' => self::DEFAULT_MB, 'max_quota_mb' => self::MAX_MB[$scope],
            'total_used_bytes' => 0, 'personal_kb_bytes' => 0, 'chat_attachment_bytes' => 0,
            'total_chat_files' => 0, 'active_users' => 0, 'over_limit_users' => 0,
        ];
        $rows = [];
        foreach ($employees as $employee) {
            $uid = (int) $employee->legacy_id;
            $row = $summaries[$uid];
            // 先计入管辖范围汇总再筛选分页。没有任何文件的员工也允许提前调额。
            foreach (['total_used_bytes', 'personal_kb_bytes', 'chat_attachment_bytes'] as $key) $kpi[$key] += $row[$key];
            $kpi['total_chat_files'] += $row['chat_file_count'];
            if ($row['used_bytes'] > 0) $kpi['active_users']++;
            if ($row['used_bytes'] > $row['max_bytes']) $kpi['over_limit_users']++;
            $include = match ($filters['filter'] ?? '') {
                'has_chat' => $row['chat_file_count'] > 0,
                'over_80' => $row['used_bytes'] * 5 > $row['max_bytes'] * 4,
                'custom' => $row['is_custom_quota'],
                default => true,
            };
            if (!$include) continue;
            $names = $departments->get($uid)?->pluck('name')->all() ?? [];
            $name = $employee->nickname ?: ($employee->username ?: (string) $uid);
            if ($keyword !== '' && mb_stripos(implode("\n", [$uid, $name, $employee->username, ...$names]), $keyword) === false) continue;
            $rows[] = $row + ['user_name' => $name, 'username' => $employee->username, 'department_names' => $names];
        }
        usort($rows, static fn ($a, $b) => $b['total_used_bytes'] <=> $a['total_used_bytes'] ?: $a['user_legacy_id'] <=> $b['user_legacy_id']);
        return [
            'items' => $page > count($rows) ? [] : array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => count($rows),
            'page' => $page, 'per_page' => $perPage, 'kpi' => $kpi,
        ];
    }
}
