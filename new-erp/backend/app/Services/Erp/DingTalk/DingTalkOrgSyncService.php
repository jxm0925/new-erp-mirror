<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\Attendance\AnnualLeaveBook;
use App\Services\Erp\AuthContextService;
use Illuminate\Cache\Lock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\{Cache, DB, Hash, Schema};
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DingTalkOrgSyncService
{
    private const OPERATOR = '钉钉通讯录同步';

    public function __construct(
        private readonly DingTalkConfigService $config,
        private readonly DingTalkClient $client,
        private readonly AuthContextService $auth,
    ) {}

    /** Stream 和子进程共用相同的边界。不截断超量事件，防止回执成功后丢失余下成员。 */
    public static function normalizeUserIds(mixed $ids): array
    {
        if (is_string($ids)) $ids = [$ids];
        if (!is_array($ids) || !array_is_list($ids)) throw new InvalidArgumentException('通讯录成员列表无效。');
        $unique = [];
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match('/[,\p{Cc}]/u', $id) !== 0) continue;
            $id = trim($id);
            if ($id === '' || mb_strlen($id) > 128) continue;
            $unique[$id] = $id;
            if (count($unique) > 50) throw new InvalidArgumentException('单次通讯录事件最多处理 50 名成员。');
        }
        if (!$unique) throw new InvalidArgumentException('通讯录事件缺少有效成员。');

        return array_values($unique);
    }

    public function handleStreamEvent(string $eventType, array $userIds, int $connectionVersion): array
    {
        $switch = match ($eventType) {
            'user_add_org' => 'auto_create_enabled',
            'user_leave_org' => 'auto_disable_enabled',
            default => throw new InvalidArgumentException('不支持的通讯录事件。'),
        };
        $userIds = self::normalizeUserIds($userIds);
        $client = $this->client->forDomains(['connection' => $connectionVersion]);
        $counts = $warnings = [];
        $refresh = $retry = false;
        foreach ($userIds as $userid) {
            try {
                $lock = Cache::lock("erp:dingtalk:org-sync:{$connectionVersion}:{$userid}", 30);
                $result = $lock->get(fn () => $this->syncMember($client, $lock, $switch, $connectionVersion, $userid));
                if ($result === false) throw new RuntimeException('成员同步锁已占用。');
            } catch (Throwable) {
                // 一人失败不回滚已提交的其他成员。只汇总固定文案，整批重投时按绑定和当前账号状态判重。
                $retry = true;
                $result = ['label' => '待重试', 'warning' => '部分成员未完成同步，请核查同步配置、接口权限及连接状态。'];
            }
            $label = $result['label'];
            $counts[$label] = ($counts[$label] ?? 0) + 1;
            if (!empty($result['warning'])) $warnings[] = $result['warning'];
            if (!empty($result['refresh'])) $refresh = true;
        }

        $summary = [];
        foreach ($counts as $result => $count) $summary[] = $result.' '.$count.' 人';
        $status = [
            'connection_version' => $connectionVersion,
            'last_event_at' => now(DingTalkClient::TIMEZONE)->toDateTimeString(),
            'last_event_type' => $eventType,
            'last_summary' => ($eventType === 'user_add_org' ? '入职同步 · ' : '离职同步 · ').implode('，', $summary),
            'last_warning' => implode(' ', array_unique($warnings)),
        ];
        // 换企业后旧批次晚到也不能覆盖新企业的最近状态。失效缓存只涉及通讯录，不清令牌或模板。
        if (($this->config->activeDomainVersions()['connection'] ?? null) === $connectionVersion) {
            if ($refresh) {
                $credentials = $this->config->runtimeCredentials();
                if (($credentials['connection_version'] ?? null) === $connectionVersion) {
                    $client->forgetDirectoryCache($credentials['client_id']);
                }
            }
            Cache::put(DingTalkConfigService::ORG_STATUS_KEY, $status, now()->addDays(7));
        }
        if ($retry) throw new RuntimeException('通讯录事件尚未全部处理完成。');

        return $status;
    }

    /** @return array{label:string,warning?:string,refresh?:bool} */
    private function syncMember(DingTalkClient $client, Lock $lock, string $switch, int $version, string $userid): array
    {
        $runtime = $this->config->orgSyncRuntimeConfig($version);
        if (empty($runtime['enabled']) || !$runtime[$switch]) return ['label' => '同步未开启'];
        unset($runtime);
        $joining = $switch === 'auto_create_enabled';
        $original = null;
        if (!$joining) {
            // MySQL 绑定列默认不区分大小写，离职必须再核对原始 userid，绝不能按近似值找人。
            $original = DB::table('erp_dingtalk_user_bindings')->where('dingtalk_userid', $userid)
                ->first(['id', 'user_legacy_id', 'dingtalk_userid']);
            if (!$original || $original->dingtalk_userid !== $userid) return ['label' => '未绑定'];
        }

        // 不跨网络请求持有数据库锁。成员未激活仍然在职，只有明确查无此人才允许停用。
        $member = $client->getUserDetail($userid);
        if ($joining && !$member) return ['label' => '已不在通讯录'];
        if ($joining && ($member['name'] === '' || mb_strlen($member['name']) > 120
            || mb_strlen((string) $member['unionid']) > 128 || mb_strlen((string) $member['mobile']) > 40)) {
            return ['label' => '资料不完整', 'warning' => '成员姓名为空或资料超长，请核实钉钉资料。'];
        }

        // 与管理员管理共用组织锁，序列化 legacy_id 分配、部门和超管资格变更。
        // 其他来源若抢先占用唯一键，整笔回滚再重新判重，不能只更换编号后继续插入。
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($lock, $version, $switch, $joining, $userid, $member, $original): array {
                    if (!DB::table('erp_rbac_roles')->where('code', AuthContextService::SUPER_ADMIN_ROLE)->lockForUpdate()->first(['id'])) {
                        throw new RuntimeException('系统管理员角色尚未初始化。');
                    }
                    $current = $this->config->orgSyncRuntimeConfig($version, true);
                    if (empty($current['enabled']) || !$current[$switch]) return ['label' => '同步未开启'];
                    if (!$lock->isOwnedByCurrentProcess()) throw new RuntimeException('成员同步锁已过期。');
                    $binding = DB::table('erp_dingtalk_user_bindings')->where('dingtalk_userid', $userid)->lockForUpdate()->first();
                    if ($joining) return $this->join($member, $binding, $current['default_password']);
                    if (!$binding) return ['label' => '未绑定'];
                    if ($binding->id !== $original->id || $binding->user_legacy_id !== $original->user_legacy_id
                        || $binding->dingtalk_userid !== $userid) {
                        return $this->conflict((int) $original->user_legacy_id);
                    }

                    return $this->leave((int) $binding->user_legacy_id, $member !== null);
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                if (!$joining || $attempt >= 3) throw $e;
            }
        }
    }

    private function join(array $member, ?object $binding, #[\SensitiveParameter] ?string $password): array
    {
        if ($binding) {
            $id = (int) $binding->user_legacy_id;
            if ($binding->dingtalk_userid !== $member['userid']) return $this->conflict($id);
            $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $id)->lockForUpdate()
                ->first(['status', 'deleted_at']);
            if (!$user || $user->deleted_at !== null || !$this->auth->isActiveUser($user)) return $this->rehire($id);
            // 与通讯录手机号同步保持一致，已有身份标识发生冲突时不能把另一人的资料覆盖到旧绑定。
            if ($binding->dingtalk_unionid && $member['unionid'] !== null && $binding->dingtalk_unionid !== $member['unionid']) {
                return $this->conflict($id);
            }
            $member['unionid'] ??= $binding->dingtalk_unionid;
            // 刷新资料不改原绑定人和来源，不覆盖 ERP 手机、角色或部门。
            DB::table('erp_dingtalk_user_bindings')->where('id', $binding->id)->update($this->metadata($member));
            $filled = $this->fillDate($id, 'hire_date', $member['hired_date']);

            return $this->changed('已刷新绑定', $filled);
        }

        $mobile = preg_match('/^1[3-9][0-9]{9}$/D', (string) $member['mobile']) ? $member['mobile'] : null;
        $id = null;
        if ($mobile !== null) {
            $matches = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')->where('mobile', $mobile)
                ->lockForUpdate()->get(['legacy_id', 'status']);
            $active = $matches->filter(fn ($user) => $this->auth->isActiveUser($user));
            if ($active->count() > 1) return $this->conflict(null);
            if ($active->isEmpty() && $matches->isNotEmpty()) return $this->rehire((int) $matches->first()->legacy_id);
            if ($active->isNotEmpty()) {
                $id = (int) $active->first()->legacy_id;
                if (DB::table('erp_dingtalk_user_bindings')->where('user_legacy_id', $id)->lockForUpdate()->first(['id'])) {
                    return $this->conflict($id);
                }
            }
        }

        $create = $id === null;
        $id ??= $this->createAccount($member, $mobile, $password);
        $bindingId = DB::table('erp_dingtalk_user_bindings')->insertGetId($this->metadata($member) + [
            'user_legacy_id' => $id, 'dingtalk_userid' => $member['userid'], 'bind_source' => 'auto_stream',
            'bound_by_legacy_id' => null, 'bound_by_name' => self::OPERATOR, 'bound_at' => now(), 'created_at' => now(),
        ]);
        $filled = $this->fillDate($id, 'hire_date', $member['hired_date']);
        $this->audit($create ? 'org_sync_create_account' : 'org_sync_auto_bind', $id, [
            'binding_id' => $bindingId, 'hire_date_filled' => $filled === true,
        ]);

        return $this->changed($create ? '已建号' : '已绑定', $filled);
    }

    private function metadata(array $member): array
    {
        return [
            'dingtalk_unionid' => $member['unionid'], 'dingtalk_name' => $member['name'],
            'dingtalk_mobile' => $member['mobile'], 'updated_at' => now(),
            'dingtalk_dept_names' => json_encode($member['dept_names'], JSON_THROW_ON_ERROR),
        ];
    }

    private function createAccount(array $member, ?string $mobile, #[\SensitiveParameter] ?string $password): int
    {
        // 先用 SQL 缩小范围，再按原始名称精确分组。数据库排序规则会把部分不同写法判为相同。
        $names = $member['dept_names'];
        $departments = DB::table('erp_departments')->whereNull('deleted_at')->where('status', 'normal')
            ->whereIn('name', $names)->orderBy('legacy_id')->lockForUpdate()->get(['legacy_id', 'name'])
            ->filter(fn ($dept) => in_array($dept->name, $names, true))->groupBy('name')
            ->filter(fn ($group) => $group->count() === 1)->map(fn ($group) => $group->first())->values();
        $id = $this->nextAccountId();
        // 只写普通成员关系，绝不继承或推导部门角色。设密时每个新账号独立散列。
        DB::table('erp_legacy_admin_users')->insert([
            'legacy_id' => $id, 'username' => $this->username($member['userid'], $mobile),
            'password_hash' => $password === null ? null : Hash::make($password),
            'nickname' => $member['name'], 'mobile' => $mobile,
            'email' => mb_strlen((string) $member['email']) <= 120 ? $member['email'] : null,
            'status' => 'normal', 'local_managed' => true, 'business_version' => 1,
            'department_ids' => $departments->pluck('legacy_id')->map(fn ($value) => (int) $value)->toJson(JSON_THROW_ON_ERROR),
            'department_names' => $departments->pluck('name')->toJson(JSON_THROW_ON_ERROR),
            'auth_group_names' => '[]', 'auth_group_ids' => '[]',
            'legacy_payload' => json_encode(['auth_source' => 'dingtalk_org_sync'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($departments as $dept) {
            DB::table('erp_department_users')->insert([
                'department_legacy_id' => $dept->legacy_id, 'user_legacy_id' => $id,
                'is_principal' => false, 'is_owner' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    private function nextAccountId(): int
    {
        $lastId = DB::table('erp_legacy_admin_users')->orderByDesc('legacy_id')->lockForUpdate()->value('legacy_id');
        // 老库的授权、令牌和成员关系没有账号外键。跳过仍被引用的编号，绝不继承历史权限或清理旧关系。
        $references = ['erp_rbac_user_roles', 'erp_rbac_user_role_sources', 'erp_department_users',
            'erp_auth_tokens', 'erp_dingtalk_user_bindings'];
        for ($id = max(1, (int) $lastId + 1); ; $id++) {
            foreach ($references as $table) {
                if (DB::table($table)->where('user_legacy_id', $id)->lockForUpdate()->first(['user_legacy_id'])) continue 2;
            }

            return $id;
        }
    }

    private function username(string $userid, ?string $mobile): string
    {
        $taken = static fn (string $name) => DB::table('erp_legacy_admin_users')->where('username', $name)->exists();
        if ($mobile !== null && !$taken($mobile)) return $mobile;
        $base = 'dt_'.preg_replace('/[^A-Za-z0-9_.@-]+/', '_', $userid);
        for ($i = 1; ; $i++) {
            $suffix = $i === 1 ? '' : '_'.$i;
            $name = substr($base, 0, 80 - strlen($suffix)).$suffix;
            if (!$taken($name)) return $name;
        }
    }

    private function rehire(int $id): array
    {
        $this->audit('org_sync_rehire_blocked', $id, ['manual_review' => true]);

        return ['label' => '返聘待核实', 'warning' => '关联账号已停用或删除，请人工核实返聘及原有权限。'];
    }

    private function conflict(?int $id): array
    {
        $this->audit('org_sync_conflict', $id, ['manual_review' => true]);

        return ['label' => '绑定冲突', 'warning' => '人员匹配不唯一或绑定已变化，请核实员工映射。'];
    }

    private function leave(int $id, bool $stillListed): array
    {
        $accounts = DB::table('erp_legacy_admin_users')->where('legacy_id', $id)->whereNull('deleted_at');
        $user = $accounts->lockForUpdate()->first(['legacy_id', 'username', 'status', 'business_version']);
        if (!$user) return ['label' => '账号不存在'];
        if ($stillListed) {
            $this->audit('org_sync_leave_skipped_active', $id, ['still_in_directory' => true]);

            return ['label' => '仍在通讯录', 'warning' => '成员仍在钉钉通讯录，已跳过停用。'];
        }

        $defaultAdmin = $user->username === AuthContextService::DEFAULT_ADMIN_USERNAME;
        if ($defaultAdmin || $this->auth->isSuperAdmin($user)) {
            // 与管理员管理共用在职超管口径。默认账号、最后一名超管必须保护，
            // 其余超管的交接也先留给人工核实，不由外部事件直接撤销管理员访问权。
            $remaining = AuthContextService::superAdminUsers()->where('admin_user.legacy_id', '<>', $id)->exists();
            $this->audit('org_sync_disable_blocked_admin', $id, [
                'default_admin' => $defaultAdmin, 'last_administrator' => !$remaining, 'manual_review' => true,
            ]);

            return ['label' => '管理员保护', 'warning' => '已保护系统管理员账号，请人工核实。'];
        }

        $active = $this->auth->isActiveUser($user);
        if ($active) {
            $accounts->update([
                'status' => 'hidden', 'local_managed' => true,
                'business_version' => (int) $user->business_version + 1, 'updated_at' => now(),
            ]);
        }
        // 重投不再递增账号版本，仍确保清掉残留会话并补齐空日期。保留绑定、负责人、审批和年假账本。
        $revoked = DB::table('erp_auth_tokens')->where('user_legacy_id', $id)->delete();
        $dateFilled = $this->fillDate($id, 'resign_date', now(DingTalkClient::TIMEZONE)->toDateString());
        $this->audit('org_sync_disable_account', $id, [
            'already_disabled' => !$active, 'disabled' => $active, 'tokens_revoked' => $revoked > 0,
            'resign_date_filled' => $dateFilled === true, 'is_department_principal' => $this->auth->isDepartmentPrincipal($user),
        ]);

        return $this->changed($active ? '已停用' : '原已停用', $dateFilled);
    }

    private function changed(string $label, ?bool $dateFilled): array
    {
        $result = ['label' => $label, 'refresh' => true];
        if ($dateFilled === null) $result['warning'] = '人事日期冲突或已办理离职结算，请人工核实档案。';

        return $result;
    }

    /** 已有日期或无来源时返回 false，违反人事档案约束时返回 null 并单独提示，不阻塞账号停用。 */
    private function fillDate(int $id, string $column, ?string $date): ?bool
    {
        if ($date === null || !Schema::hasTable(AnnualLeaveBook::PROFILES)) return false;
        $profiles = DB::table(AnnualLeaveBook::PROFILES)->where('user_legacy_id', $id);
        $profile = $profiles->lockForUpdate()->first(['hire_date', 'resign_date', 'business_version']);
        if ($profile && $profile->$column !== null) return false;
        // 沿用人事档案的时间顺序和结算冻结规则。这里只查已有结算，不创建、修改或撤销年假流水。
        if ($profile && (($column === 'resign_date' && $profile->hire_date > $date)
            || ($column === 'hire_date' && $profile->resign_date !== null && $profile->resign_date < $date)
            || (Schema::hasTable(AnnualLeaveBook::LOGS) && DB::table(AnnualLeaveBook::LOGS)
                ->where('user_legacy_id', $id)->where('change_type', 'resign_settlement')->lockForUpdate()->first(['id'])))) {
            $this->audit('org_sync_conflict', $id, ['manual_review' => true, 'date_field' => $column]);

            return null;
        }
        $fields = [
            $column => $date, 'business_version' => (int) ($profile->business_version ?? 0) + 1,
            'updated_by' => null, 'updated_by_name' => self::OPERATOR, 'updated_at' => now(),
        ];
        if ($profile) {
            $profiles->update($fields);
        } else {
            DB::table(AnnualLeaveBook::PROFILES)->insert($fields + ['user_legacy_id' => $id, 'created_at' => now()]);
        }

        return true;
    }

    private function audit(string $action, ?int $id, array $snapshot): void
    {
        DB::table('erp_operation_logs')->insert([
            'module' => 'dingtalk', 'action' => $action, 'target_type' => 'admin_account', 'target_id' => $id,
            'new_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'operator_id' => null, 'operator_name' => self::OPERATOR, 'created_at' => now(),
        ]);
    }
}
