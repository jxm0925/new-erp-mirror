<?php

namespace Database\Seeders;

use App\Models\Erp\CrmAssignGrant;
use Database\Seeders\Support\RunsSafeSeed;
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 正式人员按快照补缺。存量变更只允许处理已核实身份的指定岗位及离职名单。 */
class ErpOfficialUsersSeeder extends Seeder
{
    use RunsSafeSeed;

    private const DEPARTED = [120, 141, 169, 176];
    private const ADVISOR_DEPARTMENT = 40;
    private const ROLE_CHANGES = [18 => 'crm_operator', 98 => 'wenzheng', 171 => 'crm_operator', 177 => 'crm_operator', 182 => 'sales_user'];

    // 仅校验本次本地建号快照。没有旧系统身份，也不参与存量岗位升级。
    // 登录名、姓名、部门、销售标记、初始角色、业务档案类型、岗位备注。
    private const DINGTALK_ONBOARDED_USERS = [
        183 => ['JT_shejiCWJ', '崔文娟', 31, 0, [], null, null],
        184 => ['JT_waimaoTD', '滕迪', 35, 0, [], null, null],
        185 => ['JT_waimaoSYR', '宋伊然', 35, 0, ['crm_operator'], null, null],
        186 => ['JT_waimaoJXX', '景新秀', 35, 1, ['sales_user'], 'sales', '外贸销售'],
        187 => ['JT_waimaoYHF', '易鸿飛', 35, 1, ['sales_user'], 'sales', '外贸销售'],
        188 => ['JT_cangchuSYP', '邵禹鹏', 29, 0, ['production_operator', 'warehouse_manager'], 'production_worker', '焊接'],
        189 => ['JT_cangchuCHJ', '崔焕江', 29, 0, ['production_operator', 'warehouse_manager'], 'production_worker', '焊接'],
        190 => ['JT_cangchuZZH', '张子浩', 29, 0, ['production_operator', 'warehouse_manager'], 'production_worker', '总装'],
    ];

    public const ACCOUNT_FIELDS = ['id', 'legacy_id', 'username', 'password_hash', 'nickname', 'mobile', 'email', 'status', 'sort',
        'is_sales', 'department_ids', 'department_names', 'auth_group_ids', 'auth_group_names', 'local_managed', 'business_version', 'created_at', 'updated_at', 'deleted_at', 'deleted_by'];
    public const DEPARTMENT_FIELDS = ['id', 'legacy_id', 'parent_legacy_id', 'name', 'status', 'trade_type', 'sort', 'local_managed', 'business_version', 'legacy_payload', 'created_at', 'updated_at', 'deleted_at', 'deleted_by'];
    public const MEMBERSHIP_FIELDS = ['id', 'department_legacy_id', 'user_legacy_id', 'is_principal', 'is_owner', 'legacy_payload', 'created_at', 'updated_at'];
    public const STAFF_FIELDS = ['id', 'user_legacy_id', 'staff_type', 'department_legacy_id', 'status', 'effective_from', 'effective_to',
        'source', 'remark', 'business_version', 'created_by_legacy_id', 'updated_by_legacy_id', 'created_at', 'updated_at'];
    private array $newUsers = [];
    private array $denied = [];

    private function seed(): void
    {
        $bytes = file_get_contents(__DIR__.'/data/erp_official_users.json');
        if ($bytes === false) throw new RuntimeException('正式人员数据包缺失，停止初始化，不能回退创建其他默认密码。');
        try { $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new RuntimeException('正式人员数据包JSON无效，未输出认证数据。'); }
        $this->validatePackage($data);
        $ssoIdentities = array_column($data['legacy_sso_identities'], null, 'admin_id');
        $this->denied = array_map('intval', $data['tombstones']['user_legacy_ids']);
        $this->newUsers = [];
        DB::connection()->disableQueryLog();
        if (!DB::table('erp_rbac_roles')->where('code', 'admin')->lockForUpdate()->first()) throw new RuntimeException('请先初始化正式角色定义，再补正式人员。');
        $timezone = DB::selectOne('SELECT @@session.time_zone AS value')->value;
        $phpTimezone = date_default_timezone_get();
        try {
            DB::statement("SET SESSION time_zone = '+00:00'");
            date_default_timezone_set('UTC');
            $this->departments($data['departments']);
            $this->checkAdvisorReferences();
            if (DB::table('erp_legacy_admin_users')->where('legacy_id', '<>', 182)
                ->where('legacy_payload->legacy_sso_identity->issuer', 'fastadmin')
                ->where('legacy_payload->legacy_sso_identity->admin_id', 182)->lockForUpdate()->exists()) {
                throw new RuntimeException('在职销售的旧系统身份已绑定其他账号：182');
            }
            foreach ($data['accounts'] as $row) {
                $legacyId = (int) $row['legacy_id'];
                // 164 仍需核验原账号身份与部门迁移，角色仅随新账号初始化，重跑保留人工授权。
                $target = $legacyId === 164 || isset(self::ROLE_CHANGES[$legacyId]) || in_array($legacyId, self::DEPARTED, true);
                $onboard = isset(self::DINGTALK_ONBOARDED_USERS[$legacyId]);
                $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $legacyId)->lockForUpdate()
                    ->first($target ? ['*'] : ['legacy_id', 'username']);
                if ($user) {
                    if ($onboard && $user->username !== $row['username']) {
                        throw new RuntimeException('钉钉入职人员编号已被其他登录名占用：'.$legacyId);
                    }
                    if ($target) $this->alignAccount($user, $row, $ssoIdentities[$legacyId]);
                    continue;
                }
                // 旧订单同步或人工建档可能已使用新员工的快照主键，业务关联始终使用 legacy_id。
                if ($legacyId === 182 || $onboard) unset($row['id']);
                if ($onboard) $this->checkOnboardingReferences($legacyId);
                if (DB::table('erp_legacy_admin_users')->where('username', $row['username'])
                    ->when(isset($row['id']), fn ($q) => $q->orWhere('id', $row['id']))->lockForUpdate()->exists()) {
                    throw new RuntimeException('正式人员缺失身份的主键或登录名已被占用：'.$legacyId);
                }
                $row['auth_group_ids'] = '[]';
                $row['auth_group_names'] = '[]';
                $row['local_managed'] = true;
                $payload = ['auth_source' => 'local_management', 'official_users_version' => 1];
                if (isset($ssoIdentities[$legacyId])) $payload['legacy_sso_identity'] = $ssoIdentities[$legacyId];
                $row['legacy_payload'] = $this->json($payload);
                DB::table('erp_legacy_admin_users')->insert($row);
                $this->newUsers[$legacyId] = true;
            }
            $this->memberships($data['memberships']);
            $this->staff($data['business_staff']);
            $this->roles($data['role_groups'], $data['role_sources']);
            $this->assignmentGrants($data['crm_assign_grants']);
            // 复用已完成的四类升级标记；不能按旧角色重新补回用户删去的业务员档案。
            foreach ($data['business_staff_backfill_markers'] as $marker) {
                $identity = array_intersect_key($marker, array_flip(['module', 'action', 'target_type']));
                if (!DB::table('erp_operation_logs')->where($identity)->lockForUpdate()->exists()) DB::table('erp_operation_logs')->insert($marker);
            }
        } catch (QueryException $error) {
            // SQL异常会携带插入绑定值；密码哈希只能落账号字段，不能进入命令行异常或日志快照。
            throw new RuntimeException('正式人员补缺发生数据库冲突，事务已回滚；未输出账号认证字段。');
        } finally {
            date_default_timezone_set($phpTimezone);
            DB::statement('SET SESSION time_zone = ?', [$timezone]);
        }
    }

    private function checkOnboardingReferences(int $id): void
    {
        $dept = self::DINGTALK_ONBOARDED_USERS[$id][2];
        if (!$this->activeDepartment($dept)) throw new RuntimeException('钉钉入职部门不存在或已停用：'.$dept);
        // 没有账号却留有授权或绑定时不能继承给新人，也不能跳过某一组关系后继续建号。
        foreach (['erp_department_users', 'erp_business_staff', 'erp_rbac_user_roles', 'erp_rbac_user_role_sources',
            'erp_crm_assign_grants', 'erp_dingtalk_user_bindings'] as $table) {
            if (DB::table($table)->where('user_legacy_id', $id)->lockForUpdate()->exists()) {
                throw new RuntimeException('钉钉入职人员编号已有其他关联：'.$id);
            }
        }
    }

    private function alignAccount(#[\SensitiveParameter] object $user, #[\SensitiveParameter] array $row, array $identity): void
    {
        $id = $row['legacy_id'];
        $payload = json_decode($user->legacy_payload ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        $binding = $payload['legacy_sso_identity'] ?? null;
        $migration = $payload['users_migration'] ?? [];
        // 同号异人不能沿用旧系统授权，尤其不能把全公司权限授给另一个本地账号。
        if ($user->username !== $row['username'] || ($binding !== null && $binding != $identity)
            || ($binding === null && ($migration['source'] ?? null) === 'jiantan_erp'
                && !in_array($migration['identity']['id'] ?? null, [$id, (string) $id], true))) {
            throw new RuntimeException('正式人员身份与现有登录名或旧系统绑定冲突：'.$id);
        }

        $changes = [];
        if (in_array($id, self::DEPARTED, true)) {
            $changes = ['status' => 'hidden', 'is_sales' => 0];
        } elseif ($id === 98) {
            $changes = ['is_sales' => 0];
        } elseif ($id === 164) {
            // 迁移部门前核验原账号。旧包尚无显式绑定时须有完整的迁入身份。
            $source = $migration['identity'] ?? [];
            $matched = array_key_exists('legacy_sso_identity', $payload)
                ? (($binding['issuer'] ?? null) === 'fastadmin' && ($binding['username'] ?? null) === 'yihan'
                    && in_array($binding['admin_id'] ?? null, [164, '164'], true))
                : (($migration['source'] ?? null) === 'jiantan_erp' && ($source['username'] ?? null) === 'yihan'
                    && in_array($source['id'] ?? null, [164, '164'], true));
            if (!$matched || $user->deleted_at !== null || $user->status !== 'normal' || $user->is_sales
                || !$user->local_managed || in_array('Admin group', json_decode($user->auth_group_names ?: '[]', true, flags: JSON_THROW_ON_ERROR), true)) {
                throw new RuntimeException('销售辅导顾问身份或在职状态不符，停止同步：164');
            }
            $changes = array_intersect_key($row, array_flip(['department_ids', 'department_names']));
        } elseif ($id === 182) {
            // 旧订单导入可能仅创建了历史归属。补齐登录绑定与缺失字段，保留已有密码、联系方式及其他来源资料。
            if ($user->deleted_at !== null) throw new RuntimeException('在职销售账号已被删除，停止同步：'.$id);
            $changes = ['status' => 'normal', 'is_sales' => 1, 'local_managed' => 1];
            foreach (['password_hash', 'mobile', 'email'] as $field) {
                if ($user->$field === null || $user->$field === '') $changes[$field] = $row[$field];
            }
            if (!$binding || ($payload['auth_source'] ?? null) !== 'local_management') {
                $payload['auth_source'] = 'local_management';
                $payload['legacy_sso_identity'] = $identity;
                $changes['legacy_payload'] = $this->json($payload);
            }
            $ids = json_decode($user->department_ids ?: '[]', true, flags: JSON_THROW_ON_ERROR);
            if (!in_array(31, $ids)) {
                $names = json_decode($user->department_names ?: '[]', true, flags: JSON_THROW_ON_ERROR);
                $changes['department_ids'] = $this->json([...$ids, 31]);
                $departmentName = json_decode($row['department_names'], true, flags: JSON_THROW_ON_ERROR)[0];
                $changes['department_names'] = $this->json([...$names, $departmentName]);
            }
        }
        $changes = array_diff_assoc($changes, (array) $user);
        if ($changes) {
            DB::table('erp_legacy_admin_users')->where('legacy_id', $id)
                ->increment('business_version', 1, $changes + ['updated_at' => now()]);
        }
    }

    private function checkAdvisorReferences(): void
    {
        $department = DB::table('erp_departments')->where('legacy_id', self::ADVISOR_DEPARTMENT)->lockForUpdate()->first();
        if (!$department || $department->name !== '外部顾问' || (int) $department->parent_legacy_id !== 25
            || !$department->local_managed || !$this->activeDepartment(self::ADVISOR_DEPARTMENT) || !$this->activeDepartment(25)
            || DB::table('erp_departments')->where('name', '外部顾问')->where('legacy_id', '<>', self::ADVISOR_DEPARTMENT)
                ->whereNull('deleted_at')->lockForUpdate()->exists()) {
            throw new RuntimeException('外部顾问部门身份冲突或上级已停用。');
        }
        // SSO 登录会优先使用其他账号上的显式映射，必须同时排除来源编号和登录名被复用。
        if (DB::table('erp_legacy_admin_users')->where('legacy_id', '<>', 164)
            ->where(fn ($q) => $q->where('username', 'yihan')
                ->orWhere('legacy_payload->legacy_sso_identity->admin_id', '164')
                ->orWhere('legacy_payload->legacy_sso_identity->username', 'yihan')
                ->orWhere('legacy_payload->users_migration->identity->id', '164')
                ->orWhere('legacy_payload->users_migration->identity->username', 'yihan'))
            ->lockForUpdate()->exists()) {
            throw new RuntimeException('销售辅导顾问的旧系统身份已被其他账号占用：164');
        }
    }

    private function departments(array $rows): void
    {
        $pending = array_column($rows, null, 'legacy_id');
        $blocked = [];
        while ($pending) {
            $progress = false;
            foreach ($pending as $id => $row) {
                $existing = DB::table('erp_departments')->where('legacy_id', $id)->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->trade_type === null && isset($row['trade_type'])) {
                        DB::table('erp_departments')->where('id', $existing->id)->update(['trade_type' => $row['trade_type']]);
                    }
                    if ($existing->deleted_at !== null || $existing->status !== 'normal') $blocked[$id] = true;
                    unset($pending[$id]);
                    $progress = true;
                    continue;
                }
                $parentId = (int) $row['parent_legacy_id'];
                if ($parentId && isset($pending[$parentId])) continue;
                if ($parentId && isset($blocked[$parentId])) {
                    $blocked[$id] = true;
                    unset($pending[$id]);
                    $progress = true;
                    continue;
                }
                if ($parentId && !DB::table('erp_departments')->where('legacy_id', $parentId)->exists()) throw new RuntimeException('正式部门缺少明确上级：'.$id);
                if (DB::table('erp_departments')->where('id', $row['id'])->lockForUpdate()->exists()) throw new RuntimeException('正式部门主键被其他身份占用：'.$id);
                DB::table('erp_departments')->insert($row);
                if ($row['status'] !== 'normal') $blocked[$id] = true;
                unset($pending[$id]);
                $progress = true;
            }
            if (!$progress) throw new RuntimeException('正式部门层级有循环。');
        }
    }

    private function memberships(array $rows): void
    {
        $groups = $this->group($rows, 'user_legacy_id');
        foreach (array_keys($this->newUsers) as $userId) {
            if ($userId === 164 || $userId === 182) continue;
            if (DB::table('erp_department_users')->where('user_legacy_id', $userId)->lockForUpdate()->exists()) continue;
            foreach ($groups[$userId] ?? [] as $row) {
                if (!$this->activeDepartment($row['department_legacy_id'])) continue;
                if (isset(self::DINGTALK_ONBOARDED_USERS[$userId])) unset($row['id']);
                elseif (DB::table('erp_department_users')->where('id', $row['id'])->lockForUpdate()->exists()) throw new RuntimeException('正式部门成员主键被其他身份占用。');
                DB::table('erp_department_users')->insert($row);
            }
        }
        $this->syncAdvisorMembership($groups[164][0]);
        if (!$this->activeDepartment(31)) throw new RuntimeException('在职销售所属部门不存在或已停用：31');
        $member = $groups[182][0];
        unset($member['id']);
        SeedSafety::insertMissing('erp_department_users', ['user_legacy_id' => 182, 'department_legacy_id' => 31], $member);
    }

    private function syncAdvisorMembership(array $member): void
    {
        // 完整迁出时保留成员主键与来源。若已补上新关系，只清理本人残留的 C 端关系。
        $query = DB::table('erp_department_users')->where('user_legacy_id', 164);
        $current = (clone $query)->lockForUpdate()->get()->keyBy('department_legacy_id');
        foreach ($current as $id => $row) {
            if (!in_array($id, [31, self::ADVISOR_DEPARTMENT], true) || $row->is_principal || $row->is_owner) {
                throw new RuntimeException('销售辅导顾问已有其他部门或负责人任命，停止同步：164');
            }
        }
        if ($current->has(31)) {
            $old = $query->where('department_legacy_id', 31);
            if ($current->has(self::ADVISOR_DEPARTMENT)) $old->delete();
            else $old->update(['department_legacy_id' => self::ADVISOR_DEPARTMENT, 'updated_at' => now()]);
        } elseif ($current->isEmpty()) {
            unset($member['id']);
            DB::table('erp_department_users')->insert($member);
        }
    }

    private function staff(array $rows): void
    {
        $groups = $this->group($rows, 'user_legacy_id');
        foreach (array_keys($this->newUsers) as $userId) {
            if ($userId === 182) continue;
            // 对其余新账号保留原有的整组补缺规则。
            if (DB::table('erp_business_staff')->where('user_legacy_id', $userId)->lockForUpdate()->exists()) continue;
            foreach ($groups[$userId] ?? [] as $row) {
                if (isset(self::DINGTALK_ONBOARDED_USERS[$userId])) unset($row['id']);
                elseif (DB::table('erp_business_staff')->where('id', $row['id'])->lockForUpdate()->exists()) throw new RuntimeException('正式业务档案主键被其他身份占用。');
                if ($row['department_legacy_id'] !== null && !$this->activeDepartment($row['department_legacy_id'])) $row['department_legacy_id'] = null;
                DB::table('erp_business_staff')->insert($row);
            }
        }

        // 离职停用全部岗位，文政只停用销售档案。orWhere 传数组会把两个条件也用 OR 连接，误停其他销售。
        $disabled = DB::table('erp_business_staff')->where('status', 'enabled')
            ->where(fn ($q) => $q->whereIn('user_legacy_id', self::DEPARTED)
                ->orWhere(fn ($sales) => $sales->where('user_legacy_id', 98)->where('staff_type', 'sales')))
            ->lockForUpdate()->pluck('id');
        if ($disabled->isNotEmpty()) {
            DB::table('erp_business_staff')->whereIn('id', $disabled)->increment('business_version', 1, [
                'status' => 'disabled', 'updated_by_legacy_id' => 1, 'updated_at' => now(),
            ]);
        }
        $sales = $groups[182][0];
        unset($sales['id']);
        $key = ['user_legacy_id' => 182, 'staff_type' => 'sales'];
        $staff = DB::table('erp_business_staff')->where($key)->lockForUpdate()->first();
        if (!$staff) {
            DB::table('erp_business_staff')->insert($sales);
        } else {
            $changes = array_diff_assoc(array_intersect_key($sales, array_flip(['status', 'department_legacy_id'])), (array) $staff);
            $today = now(config('app.timezone'))->toDateString();
            if ($staff->effective_from > $today) $changes['effective_from'] = null;
            if ($staff->effective_to !== null && $staff->effective_to < $today) $changes['effective_to'] = null;
            if ($changes) DB::table('erp_business_staff')->where($key)->increment('business_version', 1,
                $changes + ['updated_by_legacy_id' => 1, 'updated_at' => now()]);
        }
    }

    private function roles(array $groups, array $sources): void
    {
        $salesRoleId = DB::table('erp_rbac_roles')->where('code', 'sales_user')->lockForUpdate()->value('id');
        if (!$salesRoleId) throw new RuntimeException('正式销售角色未初始化。');
        foreach (['erp_rbac_user_role_sources', 'erp_rbac_user_roles'] as $table) {
            $old = DB::table($table)->where(['user_legacy_id' => 98, 'role_id' => $salesRoleId]);
            if ($old->lockForUpdate()->exists()) $old->delete();
        }
        $byUser = $this->group($sources, 'user_legacy_id');
        // 先恢复其他新账号的固定来源主键，最后再让数据库分配本次岗位变更所需的主键。
        foreach (collect($groups)->sortBy(fn ($group) => isset(self::ROLE_CHANGES[$group['user_legacy_id']])
            || isset(self::DINGTALK_ONBOARDED_USERS[$group['user_legacy_id']])) as $group) {
            $userId = (int) $group['user_legacy_id'];
            $target = self::ROLE_CHANGES[$userId] ?? null;
            $autoId = $target !== null || isset(self::DINGTALK_ONBOARDED_USERS[$userId]);
            if (!$target && !isset($this->newUsers[$userId])) continue;
            if (!$target && (DB::table('erp_rbac_user_roles')->where('user_legacy_id', $userId)->lockForUpdate()->exists()
                || DB::table('erp_rbac_user_role_sources')->where('user_legacy_id', $userId)->lockForUpdate()->exists())) continue;
            foreach ($group['roles'] as $assignment) {
                if ($target && $assignment['role_code'] !== $target) continue;
                $role = DB::table('erp_rbac_roles')->where('code', $assignment['role_code'])->lockForUpdate()->first();
                if (!$role) throw new RuntimeException('正式人员角色编码未初始化：'.$assignment['role_code']);
                if ($autoId && !$role->is_system) throw new RuntimeException('正式岗位编码已被自建角色占用：'.$assignment['role_code']);
                SeedSafety::restoreRows('erp_rbac_user_roles', [['user_legacy_id' => $userId, 'role_id' => (int) $role->id]], ['user_legacy_id', 'role_id'], null);
                foreach ($byUser[$userId] ?? [] as $source) {
                    if ($source['role_code'] !== $assignment['role_code']) continue;
                    unset($source['role_code']);
                    $source['role_id'] = (int) $role->id;
                    // 升级只认员工、角色和授权来源，不能占用其他授权已使用的快照主键。
                    if ($autoId) unset($source['id']);
                    SeedSafety::restoreRows('erp_rbac_user_role_sources', [$source], ['user_legacy_id', 'role_id', 'assignment_source'], $autoId ? null : 'id');
                }
            }
        }
    }

    private function assignmentGrants(array $rows): void
    {
        foreach ($rows as $row) {
            // 本地新员工的初始授权与账号同事务创建。重跑不能覆盖人事调整，也不能恢复已撤销的授权。
            $userId = $row['user_legacy_id'];
            if (isset(self::DINGTALK_ONBOARDED_USERS[$userId]) && !isset($this->newUsers[$userId])) continue;
            foreach ($row['department_ids'] as $id) {
                if (!$this->activeDepartment($id)) throw new RuntimeException('运营授权部门不存在或已停用：'.$id);
            }
            $grant = CrmAssignGrant::query()->where('user_legacy_id', $userId)->lockForUpdate()->first() ?? new CrmAssignGrant();
            $grant->fill($row);
            // 用模型转换后的数组和日期判断差异，避免 MySQL 的 JSON 空格触发无效版本递增。
            if (!$grant->isDirty()) continue;
            if (!$grant->exists) $grant->created_by_legacy_id = 1;
            $grant->updated_by_legacy_id = 1;
            $grant->version = (int) $grant->version + 1;
            $grant->save();
        }
    }

    private function validatePackage(#[\SensitiveParameter] array $data): void
    {
        if (($data['contract_version'] ?? null) !== 2 || ($data['timestamps_timezone'] ?? null) !== 'UTC'
            || !isset($data['table_counts'], $data['tombstones']['user_legacy_ids']) || !is_array($data['tombstones']['user_legacy_ids'])) {
            throw new RuntimeException('正式人员数据包契约无效。');
        }
        $accounts = $departments = [];
        foreach (['accounts' => self::ACCOUNT_FIELDS, 'departments' => self::DEPARTMENT_FIELDS,
            'memberships' => self::MEMBERSHIP_FIELDS, 'business_staff' => self::STAFF_FIELDS] as $key => $fields) {
            $rows = $data[$key] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || count($rows) !== ($data['table_counts'][$key] ?? null)) throw new RuntimeException('正式人员记录数不匹配：'.$key);
            $ids = [];
            $identities = [];
            foreach ($rows as $row) {
                if (array_diff(array_keys($row), $fields) || !isset($row['id']) || !is_int($row['id']) || $row['id'] <= 0 || isset($ids[$row['id']])) throw new RuntimeException('正式人员记录字段或主键无效：'.$key);
                $identity = match ($key) {
                    'accounts', 'departments' => (string) ($row['legacy_id'] ?? ''),
                    'memberships' => ($row['user_legacy_id'] ?? '').':'.($row['department_legacy_id'] ?? ''),
                    'business_staff' => ($row['user_legacy_id'] ?? '').':'.($row['staff_type'] ?? ''),
                };
                if ($identity === '' || isset($identities[$identity])) throw new RuntimeException('正式人员存在重复业务身份：'.$key);
                $ids[$row['id']] = $identities[$identity] = true;
                if ($key === 'accounts') {
                    if (!is_int($row['legacy_id']) || $row['legacy_id'] <= 0 || empty($row['username']) || empty($row['password_hash'])
                        || password_get_info($row['password_hash'])['algoName'] === 'unknown'
                        || in_array($row['legacy_id'], $data['tombstones']['user_legacy_ids'], true)
                        || ($row['username'] === 'admin' && $row['legacy_id'] !== 1)) throw new RuntimeException('正式账号身份或初始化认证数据不完整。');
                    $accounts[$row['legacy_id']] = $row;
                }
                if ($key === 'departments') $departments[$row['legacy_id']] = $row;
            }
        }
        if (($accounts[1]['username'] ?? null) !== 'admin') throw new RuntimeException('正式用户包缺少确定的默认管理员身份。');
        if (!is_array($data['legacy_sso_identities'] ?? null) || !array_is_list($data['legacy_sso_identities'])
            || count($data['legacy_sso_identities']) !== ($data['table_counts']['legacy_sso_identities'] ?? null)) {
            throw new RuntimeException('正式人员包缺少旧系统身份绑定列表。');
        }
        $boundIds = [];
        foreach ($data['legacy_sso_identities'] as $identity) {
            $id = $identity['admin_id'] ?? null;
            if (!is_int($id) || !isset($accounts[$id]) || isset($boundIds[$id])
                || ($identity['issuer'] ?? null) !== 'fastadmin'
                || !is_string($identity['username'] ?? null) || trim($identity['username']) === '') {
                throw new RuntimeException('正式人员旧系统身份绑定无效。');
            }
            $boundIds[$id] = $identity['username'];
        }
        foreach ($departments as $row) if ($row['parent_legacy_id'] && !isset($departments[$row['parent_legacy_id']])) throw new RuntimeException('正式部门父身份缺失。');
        foreach (['memberships', 'business_staff'] as $key) foreach ($data[$key] as $row) {
            if (!isset($accounts[$row['user_legacy_id']]) || in_array($row['user_legacy_id'], $data['tombstones']['user_legacy_ids'], true)) throw new RuntimeException('正式人员关联引用已删或缺失身份。');
            if ($row['department_legacy_id'] !== null && !isset($departments[$row['department_legacy_id']])) throw new RuntimeException('正式人员关联引用缺失部门。');
        }
        if (!is_array($data['role_groups'] ?? null) || count($data['role_groups']) !== ($data['table_counts']['role_groups'] ?? null)) throw new RuntimeException('正式人员角色组数量不匹配。');
        $seen = [];
        $assignmentCount = 0;
        foreach ($data['role_groups'] as $group) {
            $id = $group['user_legacy_id'] ?? null;
            if (!isset($accounts[$id]) || isset($seen[$id]) || !is_array($group['roles'] ?? null)) throw new RuntimeException('正式人员角色组身份无效。');
            $seen[$id] = true;
            $codes = [];
            foreach ($group['roles'] as $role) {
                if (empty($role['role_code']) || isset($codes[$role['role_code']]) || !is_array($role['sources'] ?? null) || !$role['sources']
                    || count(array_unique($role['sources'])) !== count($role['sources']) || array_diff($role['sources'], ['manual', 'department', 'sso'])) throw new RuntimeException('正式人员角色编码或授权归属无效。');
                $codes[$role['role_code']] = true;
                $assignmentCount++;
            }
        }
        if (count($seen) !== count($accounts) || $assignmentCount !== ($data['table_counts']['role_assignments'] ?? null)) throw new RuntimeException('正式人员角色记录不完整。');
        $expected = [];
        foreach ($data['role_groups'] as $group) foreach ($group['roles'] as $role) foreach ($role['sources'] as $source) $expected[$group['user_legacy_id'].'|'.$role['role_code'].'|'.$source] = true;
        if (!is_array($data['role_sources'] ?? null) || count($data['role_sources']) !== ($data['table_counts']['role_sources'] ?? null)) throw new RuntimeException('正式授权来源数量不完整。');
        $sourceIds = $sourceKeys = [];
        foreach ($data['role_sources'] as $source) {
            $key = ($source['user_legacy_id'] ?? '').'|'.($source['role_code'] ?? '').'|'.($source['assignment_source'] ?? '');
            if (array_diff(array_keys($source), ['id', 'user_legacy_id', 'role_code', 'assignment_source', 'created_at', 'updated_at'])
                || !isset($source['id']) || !is_int($source['id']) || $source['id'] < 1 || isset($sourceIds[$source['id']]) || isset($sourceKeys[$key]) || !isset($expected[$key])) throw new RuntimeException('正式授权来源身份无效。');
            $sourceIds[$source['id']] = $sourceKeys[$key] = true;
        }
        if (count($expected) !== count($sourceKeys)) throw new RuntimeException('正式角色关联与来源不一致。');
        foreach ([...array_keys(self::ROLE_CHANGES), ...self::DEPARTED, 164] as $id) {
            if (!isset($boundIds[$id]) || $boundIds[$id] !== $accounts[$id]['username']) {
                throw new RuntimeException('指定岗位或离职人员缺少一致的旧系统身份：'.$id);
            }
        }
        foreach (self::ROLE_CHANGES as $id => $code) {
            if (!isset($sourceKeys[$id.'|'.$code.'|manual'])) throw new RuntimeException('正式岗位缺少指定的授权来源：'.$id);
        }
        $advisor = $accounts[164];
        $department = $departments[self::ADVISOR_DEPARTMENT] ?? null;
        $members = $this->group($data['memberships'], 'user_legacy_id')[164] ?? [];
        if (!$department || $department['name'] !== '外部顾问' || $department['parent_legacy_id'] !== 25
            || $department['status'] !== 'normal' || $department['local_managed'] !== 1 || $department['deleted_at'] !== null
            || $advisor['username'] !== 'yihan' || $advisor['status'] !== 'normal' || $advisor['is_sales'] !== 0
            || $advisor['department_ids'] !== $this->json([self::ADVISOR_DEPARTMENT]) || $advisor['department_names'] !== $this->json([$department['name']])
            || count($members) !== 1 || $members[0]['department_legacy_id'] !== self::ADVISOR_DEPARTMENT
            || $members[0]['is_principal'] !== 0 || $members[0]['is_owner'] !== 0
            || in_array(164, array_column($data['business_staff'], 'user_legacy_id'), true)
            || count(array_filter($data['role_sources'], fn ($row) => $row['user_legacy_id'] === 164)) !== 1) {
            throw new RuntimeException('销售辅导顾问账号、部门与授权来源不一致。');
        }
        $members = $this->group($data['memberships'], 'user_legacy_id')[182] ?? [];
        $staff = $this->group($data['business_staff'], 'user_legacy_id')[182] ?? [];
        if (count($members) !== 1 || $members[0]['department_legacy_id'] !== 31
            || count($staff) !== 1 || $staff[0]['staff_type'] !== 'sales' || $staff[0]['department_legacy_id'] !== 31
            || $staff[0]['status'] !== 'enabled' || $accounts[182]['status'] !== 'normal' || $accounts[182]['is_sales'] !== 1) {
            throw new RuntimeException('在职销售账号、部门与业务档案不一致。');
        }
        $this->validateOnboarding($data, $accounts, $departments, $boundIds);
        $this->validateGrants($data['crm_assign_grants'] ?? null, $data['table_counts']['crm_assign_grants'] ?? null, $departments);
        $markers = $data['business_staff_backfill_markers'] ?? null;
        if (!is_array($markers) || count($markers) !== 4 || array_diff(['backfill:sales', 'backfill:production_manager', 'backfill:production_worker', 'backfill:warehouse'], array_column($markers, 'action'))) throw new RuntimeException('正式业务员基线缺少既有升级完成标记。');
        foreach ($markers as $marker) if (array_diff(array_keys($marker), ['module', 'action', 'target_type', 'target_id', 'new_snapshot', 'operator_name', 'created_at'])
            || ($marker['module'] ?? null) !== 'system_management' || ($marker['target_type'] ?? null) !== 'business_staff_backfill') throw new RuntimeException('正式业务员升级标记字段无效。');
    }

    private function validateOnboarding(#[\SensitiveParameter] array $data, #[\SensitiveParameter] array $accounts,
        array $departments, array $boundIds): void
    {
        $members = $this->group($data['memberships'], 'user_legacy_id');
        $staff = $this->group($data['business_staff'], 'user_legacy_id');
        $roles = array_column($data['role_groups'], 'roles', 'user_legacy_id');
        $deleted = array_map('intval', $data['tombstones']['user_legacy_ids']);
        foreach (self::DINGTALK_ONBOARDED_USERS as $id => [$login, $name, $dept, $sales, $codes, $type, $remark]) {
            $account = $accounts[$id] ?? null;
            $department = $departments[$dept] ?? null;
            if (!$account || isset($boundIds[$id]) || in_array($id, $deleted, true)
                || $account['username'] !== $login || $account['nickname'] !== $name
                || !preg_match('/^1[3-9][0-9]{9}$/D', $account['mobile'] ?? '')
                || !preg_match('/^\$2y\$12\$[.\/A-Za-z0-9]{53}$/D', $account['password_hash'])
                || $account['status'] !== 'normal' || $account['deleted_at'] !== null || $account['local_managed'] !== 1
                || $account['is_sales'] !== $sales || !$department || $department['status'] !== 'normal' || $department['deleted_at'] !== null
                || $account['department_ids'] !== $this->json([$dept]) || $account['department_names'] !== $this->json([$department['name']])
                || count($members[$id] ?? []) !== 1 || $members[$id][0]['department_legacy_id'] !== $dept
                || $members[$id][0]['is_principal'] !== 0 || $members[$id][0]['is_owner'] !== 0) {
                throw new RuntimeException('钉钉入职账号或部门关系不一致：'.$id);
            }
            // 角色来源行已在 validatePackage 逐一比对，初始角色只允许本地手工来源。
            $expected = array_map(fn ($code) => ['role_code' => $code, 'sources' => ['manual']], $codes);
            if (($roles[$id] ?? null) !== $expected) throw new RuntimeException('钉钉入职初始角色不一致：'.$id);
            $rows = $staff[$id] ?? [];
            if (count($rows) !== ($type === null ? 0 : 1) || ($type !== null && (
                $rows[0]['staff_type'] !== $type || $rows[0]['department_legacy_id'] !== $dept
                || $rows[0]['status'] !== 'enabled' || $rows[0]['remark'] !== $remark
                || $rows[0]['effective_from'] !== null || $rows[0]['effective_to'] !== null))) {
                throw new RuntimeException('钉钉入职业务档案不一致：'.$id);
            }
        }
    }

    private function validateGrants(mixed $rows, mixed $count, array $departments): void
    {
        $operators = [...array_keys(self::ROLE_CHANGES, 'crm_operator', true), 185];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== $count || $count !== count($operators)) {
            throw new RuntimeException('正式运营授权数量无效。');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['user_legacy_id'] ?? null;
            $ids = $row['department_ids'] ?? null;
            if (!in_array($id, $operators, true) || isset($seen[$id]) || !is_array($ids) || !array_is_list($ids) || !$ids
                || ($id === 185 && $ids !== [35])
                || count(array_unique($ids)) !== count($ids) || count($row) !== 9
                || ($row['channels'] ?? null) !== [] || ($row['actions'] ?? null) !== ['assign', 'recycle', 'verify']
                || ($row['assignee_mode'] ?? null) !== 'all' || ($row['assignee_ids'] ?? null) !== []
                || ($row['effective_from'] ?? null) !== '2026-01-01' || !array_key_exists('effective_to', $row)
                || $row['effective_to'] !== null || ($row['status'] ?? null) !== 'active') {
                throw new RuntimeException('正式运营授权身份或范围无效。');
            }
            foreach ($ids as $departmentId) {
                if (!is_int($departmentId) || !isset($departments[$departmentId])) throw new RuntimeException('正式运营授权引用缺失部门。');
            }
            $seen[$id] = true;
        }
    }

    private function activeDepartment(int $id): bool { return DB::table('erp_departments')->where('legacy_id', $id)->whereNull('deleted_at')->where('status', 'normal')->exists(); }
    private function group(array $rows, string $field): array
    {
        $groups = [];
        foreach ($rows as $row) $groups[$row[$field]][] = $row;
        return $groups;
    }
    private function json(mixed $value): string { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
}
