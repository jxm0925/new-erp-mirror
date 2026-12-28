<?php

namespace Database\Seeders;

use App\Services\Erp\RbacBootstrapService;
use Database\Seeders\Support\RunsSafeSeed;
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 原权限矩阵仅初始化新角色，已确认的岗位移交在数据包恢复后单独处理。 */
class ErpRbacSeeder extends Seeder
{
    use RunsSafeSeed;

    public const ROLE_FIELDS = ['id', 'code', 'name', 'data_scope', 'enabled', 'is_system', 'remark', 'created_at', 'updated_at', 'business_version'];
    public const PERMISSION_FIELDS = ['id', 'parent_id', 'code', 'name', 'type', 'path', 'component', 'icon', 'sort', 'enabled', 'is_system', 'remark', 'created_at', 'updated_at'];

    private function seed(): void
    {
        $path = __DIR__.'/data/erp_approved_rbac_configuration.json';
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->validatePackage($data);
        $timezone = DB::selectOne('SELECT @@session.time_zone AS value')->value;
        try {
            DB::statement("SET SESSION time_zone = '+00:00'");
            $this->restore($data);
        } finally {
            DB::statement('SET SESSION time_zone = ?', [$timezone]);
        }
    }

    private function restore(array $data): void
    {
        $newRoleCodes = array_values(array_diff(array_column($data['roles'], 'code'), DB::table('erp_rbac_roles')->lockForUpdate()->pluck('code')->all()));
        $pending = array_column($data['permissions'], null, 'id');
        $finished = [];
        while ($pending) {
            $progress = false;
            foreach ($pending as $id => $row) {
                if ($row['parent_id'] !== null && !isset($finished[$row['parent_id']])) continue;
                SeedSafety::restoreRows('erp_rbac_permissions', [$row], ['code']);
                $finished[$id] = true;
                unset($pending[$id]);
                $progress = true;
            }
            if (!$progress) throw new RuntimeException('确定权限目录的父子关系存在循环。');
        }
        foreach ($data['roles'] as $role) {
            // 新增岗位只按编码关联。老库可能已将快照中的 12、13 分配给自建角色。
            if (in_array($role['code'], ['crm_operator', 'wenzheng'], true)) {
                unset($role['id']);
                SeedSafety::insertMissing('erp_rbac_roles', ['code' => $role['code']], $role);
            } else {
                SeedSafety::restoreRows('erp_rbac_roles', [$role], ['code']);
            }
        }
        $roleIds = DB::table('erp_rbac_roles')->pluck('id', 'code')->all();
        $permissionIds = DB::table('erp_rbac_permissions')->pluck('id', 'code')->all();
        foreach ($data['role_permissions'] as $row) {
            // 已有角色即使被人工清空权限，也不再恢复整组授权。
            if (!in_array($row['role_code'], $newRoleCodes, true)) continue;
            SeedSafety::restoreRows('erp_rbac_role_permissions', [['role_id' => $roleIds[$row['role_code']], 'permission_id' => $permissionIds[$row['permission_code']]]], ['role_id', 'permission_id'], null);
        }
        // 附加菜单的旧升级入口也必须遵守本次安装范围，不能恢复人工撤权或移除手工授权。
        $newRoleIds = array_values(array_intersect_key($roleIds, array_flip($newRoleCodes)));
        self::installCrmSettings($newRoleIds, newRolesOnly: true);
        self::installProductionOrderConfirm($newRoleIds);
    }

    /** 原数据包仍把确认权分给销售。仅迁移指定岗位的两个权限，不能在登录时反复改写角色。 */
    public static function installProductionOrderConfirm(?array $onlyRoleIds = null): void
    {
        DB::transaction(function () use ($onlyRoleIds): void {
            [$code, $name, $type, $parent, $path, $component, $icon, $sort] = RbacBootstrapService::PRODUCTION_ORDER_CONFIRM;
            $salesRoles = ['sales_user', 'sales_manager'];
            $productionRoles = ['production_manager', 'technology_user'];
            $roles = DB::table('erp_rbac_roles')
                ->whereIn('code', [...$salesRoles, ...$productionRoles, 'fulfillment_manager'])
                ->when($onlyRoleIds !== null, fn ($q) => $q->whereIn('id', $onlyRoleIds))
                ->lockForUpdate()->pluck('id', 'code');
            $permissions = DB::table('erp_rbac_permissions')
                ->whereIn('code', [$parent, 'sales_order.production_confirm'])
                ->lockForUpdate()->pluck('id', 'code');
            if (!isset($permissions[$parent], $permissions['sales_order.production_confirm'])) {
                throw new RuntimeException('缺少生产管理父菜单或销售订单生产确认权限。');
            }

            $menu = DB::table('erp_rbac_permissions')->where('code', $code)->lockForUpdate()->first();
            $values = [
                'parent_id' => $permissions[$parent], 'enabled' => true, 'is_system' => true,
                'remark' => RbacBootstrapService::PRODUCTION_ORDER_CONFIRM_GROUP,
            ] + compact('name', 'type', 'path', 'component', 'icon', 'sort');
            if (!$menu) {
                $menuId = DB::table('erp_rbac_permissions')->insertGetId($values + [
                    'code' => $code, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $menuId = $menu->id;
                if ($onlyRoleIds === null && array_diff_assoc($values, (array) $menu)) {
                    DB::table('erp_rbac_permissions')->where('id', $menuId)->update($values + ['updated_at' => now()]);
                }
            }

            $actionId = $permissions['sales_order.production_confirm'];
            if ($roles->only($salesRoles)->isNotEmpty()) {
                DB::table('erp_rbac_role_permissions')->whereIn('role_id', $roles->only($salesRoles))
                    ->whereIn('permission_id', [$menuId, $actionId])->delete();
            }
            // 履约负责人仅沿用已授予的操作权，不能因安装菜单恢复已被撤销的授权。
            if (isset($roles['fulfillment_manager']) && DB::table('erp_rbac_role_permissions')
                ->where('role_id', $roles['fulfillment_manager'])->where('permission_id', $actionId)->lockForUpdate()->exists()) {
                $productionRoles[] = 'fulfillment_manager';
            }
            foreach ($roles->only($productionRoles) as $roleId) {
                SeedSafety::restoreRows('erp_rbac_role_permissions', [
                    ['role_id' => $roleId, 'permission_id' => $menuId],
                    ['role_id' => $roleId, 'permission_id' => $actionId],
                ], ['role_id', 'permission_id'], null);
            }
        });
    }

    /** 独立安装和首次登录共用同一入口。只给本次新建的按钮或新角色设置默认授权。 */
    public static function installCrmSettings(?array $newRoleIds = null, bool $newRolesOnly = false): void
    {
        DB::transaction(static function () use ($newRoleIds, $newRolesOnly): void {
            // 与角色维护保持一致的锁顺序，避免并发登录或角色保存与首次补授交错。
            $roles = DB::table('erp_rbac_roles')->whereIn('code', ['admin', 'sales_manager'])
                ->when($newRolesOnly, fn ($q) => $q->whereIn('id', $newRoleIds))
                ->orderBy('code')->lockForUpdate()->pluck('id');
            [$code, $name, $type, $parent, $path, $component, $icon, $sort] = RbacBootstrapService::CRM_SETTINGS;
            $parentId = DB::table('erp_rbac_permissions')->where('code', $parent)->lockForUpdate()->value('id');
            // 空库迁移时权限目录尚未安装，正式安装会在 restore 完成后再走这里。
            if (!$parentId) {
                if (DB::table('erp_rbac_permissions')->exists()) throw new RuntimeException('未找到销售管理父菜单。');
                return;
            }
            $newMenu = SeedSafety::insertMissing('erp_rbac_permissions', compact('code'), [
                'parent_id' => $parentId, 'enabled' => true, 'is_system' => true, 'remark' => RbacBootstrapService::CRM_SETTINGS_GROUP,
            ] + compact('name', 'type', 'path', 'component', 'icon', 'sort'));
            $menuId = DB::table('erp_rbac_permissions')->where('code', $code)->lockForUpdate()->value('id');
            $newCodes = [];
            foreach (RbacBootstrapService::CRM_SETTINGS_BUTTONS as [$code, $name, $type, , $path, $component, $icon, $sort]) {
                if (SeedSafety::insertMissing('erp_rbac_permissions', compact('code'), [
                    'parent_id' => $menuId, 'enabled' => true, 'is_system' => true,
                ] + compact('name', 'type', 'path', 'component', 'icon', 'sort'))) {
                    $newCodes[] = $code;
                }
            }
            if (!$newMenu && !$newCodes && !$newRoleIds) return;

            $buttons = DB::table('erp_rbac_permissions')->whereIn('code', array_column(RbacBootstrapService::CRM_SETTINGS_BUTTONS, 0))
                ->lockForUpdate()->pluck('id', 'code');
            $grants = [];
            foreach ($roles as $roleId) {
                $newRole = in_array($roleId, $newRoleIds ?? [], true);
                $granted = $newRole ? $buttons : $buttons->only($newCodes);
                if ($newMenu || $newRole || $granted->isNotEmpty()) {
                    $grants[] = ['role_id' => $roleId, 'permission_id' => $menuId];
                }
                foreach ($granted as $permissionId) {
                    $grants[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
                }
            }
            // 兼容旧基础档案入口只补菜单，不能由此推导出任何页签的写权限。
            if ($newMenu || $newRoleIds) {
                $legacy = DB::table('erp_rbac_role_permissions as rp')
                    ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                    ->whereIn('p.code', ['master.base_archive', 'master.base_archive.view'])
                    ->whereNotIn('rp.role_id', $roles)
                    ->when($newRolesOnly || !$newMenu, fn ($q) => $q->whereIn('rp.role_id', $newRoleIds))
                    ->distinct()->pluck('rp.role_id');
                foreach ($legacy as $roleId) {
                    $grants[] = ['role_id' => $roleId, 'permission_id' => $menuId];
                }
            }
            SeedSafety::restoreRows('erp_rbac_role_permissions', $grants, ['role_id', 'permission_id'], null);
        });
    }

    private function validatePackage(array $data): void
    {
        if (($data['contract_version'] ?? null) !== 1 || ($data['timestamps_timezone'] ?? null) !== 'UTC') throw new RuntimeException('确定RBAC数据包契约无效。');
        $identities = [];
        foreach (['roles' => self::ROLE_FIELDS, 'permissions' => self::PERMISSION_FIELDS] as $key => $fields) {
            if (!is_array($data[$key] ?? null) || !array_is_list($data[$key]) || count($data[$key]) !== ($data['table_counts'][$key] ?? null)) throw new RuntimeException('确定RBAC记录数量无效：'.$key);
            $ids = $codes = [];
            foreach ($data[$key] as $row) {
                if (array_diff(array_keys($row), $fields) || array_diff($fields, array_keys($row)) || !is_int($row['id']) || $row['id'] < 1
                    || isset($ids[$row['id']]) || !is_string($row['code']) || $row['code'] === '' || isset($codes[$row['code']])) throw new RuntimeException('确定RBAC身份或字段无效：'.$key);
                $ids[$row['id']] = $codes[$row['code']] = true;
            }
            $identities[$key] = compact('ids', 'codes');
        }
        foreach ($data['permissions'] as $row) if ($row['parent_id'] !== null && !isset($identities['permissions']['ids'][$row['parent_id']])) throw new RuntimeException('确定权限目录缺少父身份。');
        if (!is_array($data['role_permissions'] ?? null) || !array_is_list($data['role_permissions'])
            || count($data['role_permissions']) !== ($data['table_counts']['role_permissions'] ?? null)) throw new RuntimeException('确定角色权限数量无效。');
        $seen = [];
        foreach ($data['role_permissions'] as $row) {
            $key = ($row['role_code'] ?? '').'|'.($row['permission_code'] ?? '');
            if (array_diff(array_keys($row), ['role_code', 'permission_code']) || isset($seen[$key])
                || !isset($identities['roles']['codes'][$row['role_code'] ?? ''], $identities['permissions']['codes'][$row['permission_code'] ?? ''])) throw new RuntimeException('确定角色权限关联身份无效。');
            $seen[$key] = true;
        }
    }
}
