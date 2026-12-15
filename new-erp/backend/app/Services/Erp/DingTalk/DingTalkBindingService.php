<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Models\Erp\DingTalkUserBinding;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class DingTalkBindingService
{
    private const MOBILE_PATTERN = '^1[3-9][0-9]{9}$';
    private const MOBILE_DIFF = "b.dingtalk_mobile REGEXP '".self::MOBILE_PATTERN."' AND b.dingtalk_mobile <> COALESCE(u.mobile, '')";

    public function __construct(private readonly DingTalkClient $client) {}

    /** 在职范围由绑定管理和考勤查询共用，考勤还须按登录人权限进一步收窄。 */
    public function staffQuery(): Builder
    {
        return DB::table('erp_legacy_admin_users as u')
            ->leftJoin('erp_dingtalk_user_bindings as b', 'b.user_legacy_id', '=', 'u.legacy_id')
            ->whereNull('u.deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(u.status))'), ['normal', 'active']);
    }

    public function summary(): array
    {
        $row = $this->staffQuery()->selectRaw('COUNT(*) AS total, COUNT(b.id) AS bound')
            ->selectRaw('COUNT(CASE WHEN '.self::MOBILE_DIFF.' THEN 1 END) AS mobile_diff')->first();

        return [
            'total_staff' => (int) $row->total,
            'bound_count' => (int) $row->bound,
            'unbound_count' => (int) $row->total - (int) $row->bound,
            'mobile_diff_count' => (int) $row->mobile_diff,
        ];
    }

    public function listing(array $filters): array
    {
        [$page, $size, $keyword] = $this->filters($filters);
        $query = $this->staffQuery();
        match ($filters['status'] ?? 'all') {
            'bound' => $query->whereNotNull('b.id'),
            'unbound' => $query->whereNull('b.id'),
            'mobile_diff' => $query->whereRaw(self::MOBILE_DIFF),
            'all' => null,
            default => abort(422, '无效的绑定状态。'),
        };
        if ($keyword !== '') {
            $like = '%'.addcslashes($keyword, '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('u.nickname', 'like', $like)
                ->orWhere('u.username', 'like', $like)->orWhere('u.mobile', 'like', $like)
                ->orWhere('b.dingtalk_name', 'like', $like)->orWhere('b.dingtalk_mobile', 'like', $like)
                ->orWhere('b.dingtalk_userid', 'like', $like));
        }
        $total = $query->count();
        $items = $query->select([
            'u.legacy_id as user_legacy_id', 'u.nickname', 'u.username', 'u.mobile', 'u.department_names',
            'b.dingtalk_userid', 'b.dingtalk_name', 'b.dingtalk_mobile', 'b.dingtalk_dept_names',
            'b.bind_source', 'b.bound_by_name', 'b.bound_at',
        ])->selectRaw('('.self::MOBILE_DIFF.') AS mobile_diff')
            ->orderByDesc('u.sort')->orderBy('u.legacy_id')->forPage($page, $size)->get()
            ->map(static function (object $row): array {
                $row->department_names = json_decode($row->department_names ?? '[]', true) ?: [];
                $row->dingtalk_dept_names = json_decode($row->dingtalk_dept_names ?? '[]', true) ?: [];
                $row->bound = $row->dingtalk_userid !== null;
                $row->mobile_diff = (bool) $row->mobile_diff;
                return (array) $row;
            })->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $size];
    }

    public function directory(array $filters): array
    {
        [$page, $size, $keyword] = $this->filters($filters);
        $users = $this->client->fetchDirectoryUsers(filter_var($filters['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN));
        if ($keyword !== '') {
            $users = array_filter($users, static fn (array $member) => mb_stripos(implode("\n", [
                $member['name'], $member['mobile'], $member['userid'], ...$member['dept_names'],
            ]), $keyword) !== false);
        }
        $items = array_slice($users, ($page - 1) * $size, $size);
        // 即使原账号已停用，唯一绑定仍然占用，不能把成员展示为可抢绑。
        $bindings = DB::table('erp_dingtalk_user_bindings as b')
            ->leftJoin('erp_legacy_admin_users as u', 'u.legacy_id', '=', 'b.user_legacy_id')
            ->whereIn('b.dingtalk_userid', array_column($items, 'userid'))
            ->get(['b.dingtalk_userid', 'b.user_legacy_id', 'u.nickname', 'u.username'])->keyBy('dingtalk_userid');
        foreach ($items as $index => $member) {
            $bound = $bindings->get($member['userid']);
            $items[$index]['bound'] = $bound !== null;
            $items[$index]['bound_user_legacy_id'] = $bound?->user_legacy_id;
            $items[$index]['bound_user_name'] = $bound?->nickname ?: $bound?->username;
        }

        return ['items' => array_values($items), 'total' => count($users), 'page' => $page, 'per_page' => $size];
    }

    public function autoMatch(object $actor, bool $syncMobile = false): array
    {
        return $this->withDirectory(function (array $members) use ($actor, $syncMobile): array {
            $staff = $this->staffQuery()->orderBy('u.legacy_id')->lockForUpdate()
                ->get(['u.legacy_id', 'u.nickname', 'u.username', 'u.mobile', 'b.id as binding_id']);
            $occupied = array_fill_keys(DingTalkUserBinding::query()->pluck('dingtalk_userid')->all(), true);
            $names = $phones = $erpNames = $erpPhones = [];
            foreach ($members as $member) {
                if ($member['name'] !== '') $names[$member['name']][] = $member;
                if ($this->validMobile($member['mobile'])) $phones[$member['mobile']][] = $member;
            }
            // 先统计两侧完整候选，包括已有绑定。不能因另一人已绑定就把重名变成唯一，
            // 也不能让先遍历到的随填手机号抢走后续员工的精确姓名匹配。
            foreach ($staff as $user) {
                foreach ($this->names($user) as $name) {
                    $erpNames[$name] = ($erpNames[$name] ?? 0) + 1;
                }
                $mobile = trim((string) $user->mobile);
                if ($this->validMobile($mobile)) $erpPhones[$mobile] = ($erpPhones[$mobile] ?? 0) + 1;
            }

            $result = ['matched_count' => 0, 'synced_count' => 0, 'already_bound_count' => 0,
                'unmatched_count' => 0, 'ambiguous' => [], 'ambiguous_names' => []];
            foreach ($staff as $user) {
                if ($user->binding_id !== null) {
                    $result['already_bound_count']++;
                    continue;
                }
                $aliases = $this->names($user);
                $matches = array_values(array_filter($aliases, static fn ($name) => isset($names[$name])));
                $source = $matches ? 'auto_name' : 'auto_mobile';
                $mobile = trim((string) $user->mobile);
                $candidates = $matches ? $names[$matches[0]] : ($phones[$mobile] ?? []);
                if (!$candidates) {
                    $result['unmatched_count']++;
                    continue;
                }
                $member = $candidates[0];
                $name = $member['name'];
                $reason = match (true) {
                    count($matches) > 1 => '姓名和账号命中不同成员',
                    count($names[$name] ?? []) > 1 => '钉钉存在同名成员',
                    $matches && $erpNames[$name] > 1 => '多个 ERP 员工命中同一姓名',
                    !$matches && array_filter($aliases, static fn ($alias) => $erpNames[$alias] > 1) => 'ERP 存在同名员工，请人工确认手机号匹配',
                    !$matches && (count($candidates) > 1 || $erpPhones[$mobile] > 1) => '手机号不唯一',
                    !$matches && isset($erpNames[$name]) => '该成员姓名命中其他 ERP 员工',
                    isset($occupied[$member['userid']]) => '该成员已绑定其他 ERP 员工',
                    default => null,
                };
                if ($reason !== null) {
                    $candidateNames = $matches ?: array_values(array_unique(array_column($candidates, 'name')));
                    $result['ambiguous'][] = [
                        'user_legacy_id' => $user->legacy_id, 'nickname' => $user->nickname,
                        'username' => $user->username, 'candidate_names' => $candidateNames, 'reason' => $reason,
                    ];
                    array_push($result['ambiguous_names'], ...$candidateNames);
                    continue;
                }
                $binding = new DingTalkUserBinding(['user_legacy_id' => $user->legacy_id]);
                $synced = $this->saveBinding($binding, $user, $member, $source, $syncMobile, $actor);
                $occupied[$member['userid']] = true;
                $result['matched_count']++;
                $result['synced_count'] += (int) $synced;
            }
            $result['ambiguous_names'] = array_values(array_unique($result['ambiguous_names']));
            return $result;
        });
    }

    public function bindManual(int $userLegacyId, string $dingtalkUserId, bool $syncMobile, object $actor): array
    {
        return $this->withDirectory(function (array $members) use ($userLegacyId, $dingtalkUserId, $syncMobile, $actor): array {
            $member = $members[$dingtalkUserId] ?? null;
            abort_unless($member, 422, '钉钉通讯录中找不到该成员，请刷新后重新选择。');
            $user = $this->staffQuery()->where('u.legacy_id', $userLegacyId)->lockForUpdate()
                ->first(['u.legacy_id', 'u.mobile']);
            abort_unless($user, 422, '请选择在职 ERP 员工。');
            $occupied = DingTalkUserBinding::query()->where('dingtalk_userid', $dingtalkUserId)
                ->where('user_legacy_id', '<>', $userLegacyId)->exists();
            abort_if($occupied, 409, '该钉钉成员已绑定其他员工，请先解绑。');
            $binding = DingTalkUserBinding::query()->firstOrNew(['user_legacy_id' => $userLegacyId]);
            $synced = $this->saveBinding($binding, $user, $member, 'manual', $syncMobile, $actor);

            return ['user_legacy_id' => $userLegacyId, 'dingtalk_userid' => $dingtalkUserId,
                'dingtalk_name' => $member['name'], 'mobile_synced' => $synced];
        });
    }

    public function unbind(int $userLegacyId, ?object $actor = null): void
    {
        DB::transaction(function () use ($userLegacyId, $actor): void {
            $binding = DingTalkUserBinding::query()->where('user_legacy_id', $userLegacyId)->lockForUpdate()->first();
            if (!$binding) return;
            $binding->delete();
            $this->audit('unbind', $userLegacyId, $actor, ['binding_id' => $binding->id]);
        });
    }

    public function syncMobiles(object $actor, ?array $userLegacyIds = null): array
    {
        $counts = ['bound_count' => 0, 'refreshed_count' => 0, 'synced_count' => 0, 'skipped_count' => 0];
        if ($userLegacyIds === []) return $counts;

        return $this->withDirectory(function (array $members) use ($actor, $userLegacyIds, $counts): array {
            $query = $this->staffQuery()->whereNotNull('b.id');
            if ($userLegacyIds !== null) $query->whereIn('u.legacy_id', $userLegacyIds);
            $staff = $query->orderBy('u.legacy_id')->lockForUpdate()->get([
                'u.legacy_id', 'u.mobile', 'b.id as binding_id', 'b.dingtalk_userid', 'b.dingtalk_unionid', 'b.dingtalk_mobile',
            ]);
            $counts['bound_count'] = $staff->count();
            foreach ($staff as $user) {
                // 按已绑定的 userid 查找，绝不重新按姓名推断。成员消失或身份变化时保留原档案。
                $member = $members[$user->dingtalk_userid] ?? null;
                if (!$member || ($user->dingtalk_unionid !== null && $member['unionid'] !== null && $user->dingtalk_unionid !== $member['unionid'])) {
                    $counts['skipped_count']++;
                    continue;
                }
                $mobile = $member['mobile'];
                $changed = $mobile !== $user->dingtalk_mobile;
                if ($changed) {
                    DingTalkUserBinding::query()->whereKey($user->binding_id)->update(['dingtalk_mobile' => $mobile]);
                    $counts['refreshed_count']++;
                }
                $synced = $this->writeMobile($user, $mobile);
                $counts['synced_count'] += (int) $synced;
                if (!$this->validMobile($mobile)) $counts['skipped_count']++;
                if ($changed || $synced) {
                    $this->audit('sync_mobile', (int) $user->legacy_id, $actor,
                        ['binding_id' => $user->binding_id, 'mobile_synced' => $synced]);
                }
            }
            return $counts;
        });
    }

    private function saveBinding(DingTalkUserBinding $binding, object $user, array $member, string $source, bool $syncMobile, object $actor): bool
    {
        abort_if(mb_strlen($member['userid']) > 128 || mb_strlen((string) $member['unionid']) > 128
            || mb_strlen($member['name']) > 120, 422, '钉钉成员标识或姓名过长，无法完整保存绑定。');
        $binding->fill([
            'dingtalk_userid' => $member['userid'], 'dingtalk_unionid' => $member['unionid'],
            'dingtalk_name' => $member['name'], 'dingtalk_mobile' => $member['mobile'],
            'dingtalk_dept_names' => $member['dept_names'], 'bind_source' => $source,
            'bound_by_legacy_id' => $actor->legacy_id, 'bound_by_name' => $this->actorName($actor), 'bound_at' => now(),
        ])->save();
        $synced = $syncMobile && $this->writeMobile($user, $member['mobile']);
        $this->audit('bind', (int) $user->legacy_id, $actor,
            ['binding_id' => $binding->id, 'bind_source' => $source, 'mobile_synced' => $synced]);
        return $synced;
    }

    private function writeMobile(object $user, ?string $mobile): bool
    {
        if (!$this->validMobile($mobile) || $mobile === $user->mobile) return false;
        // 调用方已锁定在职员工与绑定。只在号码变化时递增版本，防止旧的员工编辑表单覆盖本次同步。
        DB::table('erp_legacy_admin_users')->where('legacy_id', $user->legacy_id)->update([
            'mobile' => $mobile, 'updated_at' => now(), 'business_version' => DB::raw('business_version + 1'),
        ]);
        return true;
    }

    private function withDirectory(callable $operation): array
    {
        // 拉取通讯录期间不持有数据库锁。首绑期间管理员可能切换应用，写入前须确认仍是同一份配置。
        $config = DB::table('erp_third_party_services')
            ->where('service_code', DingTalkConfigService::CODE_DINGTALK)
            ->where('category', DingTalkConfigService::CATEGORY_OA)->where('enabled', true);
        $version = $config->value('business_version');
        abort_if($version === null, 422, '请先配置并启用钉钉企业应用。');
        $members = [];
        foreach ($this->client->fetchDirectoryUsers(true) as $member) {
            if (mb_strlen((string) $member['mobile']) > 40) $member['mobile'] = null;
            if (str_starts_with((string) $member['mobile'], '+86')) {
                $national = trim(substr($member['mobile'], 3));
                if ($this->validMobile($national)) $member['mobile'] = $national;
            }
            $members[$member['userid']] = $member;
        }
        try {
            return DB::transaction(function () use ($config, $version, $members, $operation): array {
                abort_if($config->lockForUpdate()->value('business_version') !== $version, 409, '钉钉配置已变更，请刷新后重试。');
                return $operation($members);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, '员工或钉钉账号已被绑定，请刷新后重试。');
        }
    }

    private function filters(array $filters): array
    {
        return [max(1, (int) ($filters['page'] ?? 1)), max(1, min(50, (int) ($filters['per_page'] ?? 10))),
            trim((string) ($filters['keyword'] ?? ''))];
    }

    private function names(object $user): array
    {
        return array_unique(array_filter([trim((string) $user->nickname), trim((string) $user->username)],
            static fn (string $value): bool => $value !== ''));
    }

    private function validMobile(?string $mobile): bool
    {
        return preg_match('/'.self::MOBILE_PATTERN.'/D', $mobile ?? '') === 1;
    }

    private function actorName(?object $actor): string
    {
        return mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
    }

    private function audit(string $action, int $userId, ?object $actor, array $snapshot): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'dingtalk', 'action' => $action, 'target_type' => 'erp_legacy_admin_users', 'target_id' => $userId,
            'new_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'operator_id' => $actor->legacy_id ?? null, 'operator_name' => $this->actorName($actor), 'created_at' => now(),
        ]);
    }
}
