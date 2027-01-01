<?php

namespace App\Services\Erp;

use Database\Seeders\ErpRbacSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RbacBootstrapService
{
    public const CRM_SETTINGS = ['crm.settings', 'CRM 业务配置', 'menu', 'sales', '/sales/crm-settings', 'CrmSettings', 'el-icon-setting', 507];
    public const CRM_SETTINGS_GROUP = '工作台与看板';
    public const CRM_SETTINGS_BUTTONS = [
        ['crm.settings.stage.view', '查看销售推进阶段', 'button', 'crm.settings', null, null, 'el-icon-view', 1],
        ['crm.settings.stage.create', '新增销售推进阶段', 'button', 'crm.settings', null, null, 'el-icon-plus', 2],
        ['crm.settings.stage.edit', '编辑/启停销售推进阶段', 'button', 'crm.settings', null, null, 'el-icon-edit', 3],
        ['crm.settings.stage.delete', '删除未引用销售推进阶段', 'button', 'crm.settings', null, null, 'el-icon-delete', 4],
        ['crm.settings.channel.view', '查看来源渠道', 'button', 'crm.settings', null, null, 'el-icon-view', 5],
        ['crm.settings.channel.create', '新增来源渠道', 'button', 'crm.settings', null, null, 'el-icon-plus', 6],
        ['crm.settings.channel.edit', '编辑/启停来源渠道', 'button', 'crm.settings', null, null, 'el-icon-edit', 7],
        ['crm.settings.channel.delete', '删除未引用来源渠道', 'button', 'crm.settings', null, null, 'el-icon-delete', 8],
        ['crm.settings.pool.view', '查看客户池', 'button', 'crm.settings', null, null, 'el-icon-view', 9],
        ['crm.settings.pool.create', '新增客户池', 'button', 'crm.settings', null, null, 'el-icon-plus', 10],
        ['crm.settings.pool.edit', '编辑/启停客户池', 'button', 'crm.settings', null, null, 'el-icon-edit', 11],
        ['crm.settings.pool.delete', '删除未引用客户池', 'button', 'crm.settings', null, null, 'el-icon-delete', 12],
        ['crm.settings.business_line.view', '查看业务线', 'button', 'crm.settings', null, null, 'el-icon-view', 13],
        ['crm.settings.business_line.create', '新增业务线', 'button', 'crm.settings', null, null, 'el-icon-plus', 14],
        ['crm.settings.business_line.edit', '编辑/启停业务线', 'button', 'crm.settings', null, null, 'el-icon-edit', 15],
        ['crm.settings.business_line.delete', '删除未引用业务线', 'button', 'crm.settings', null, null, 'el-icon-delete', 16],
    ];
    public const PRODUCTION_ORDER_CONFIRM = ['production.order_confirm', '订单生产确认', 'menu', 'production', '/production/order-confirmations', 'ProductionOrderConfirmList', 'el-icon-document-checked', 801];
    public const PRODUCTION_ORDER_CONFIRM_GROUP = '工单与车间执行';

    // 仅可显式授权，避免首次安装、增量补权和重建管理员时采用不同的保护范围。
    private const EXPLICIT_GRANT_ONLY = [
        'inventory.amount.view', 'ai.cost.analyze', 'ai.mcp.token.manage',
        'purchase_return.close', 'sales_return.close', 'inventory.outbound.execute',
    ];

    public function bootstrap(bool $force = false): void
    {
        static $completed = [];
        static $definitionHash = null;
        $definitionHash ??= hash('sha256', hash_file('sha256', __FILE__).'|'.hash_file('sha256', __DIR__.'/BusinessStaffService.php'));
        $cacheKey = 'erp:rbac:bootstrap:'.hash('sha256', DB::connection()->getDatabaseName().'|'.$definitionHash);
        if (! $force && isset($completed[$cacheKey])) return;
        // 目录或档案回填规则变更会自动失效；空授权库仍走原初始化判断，不被旧缓存跳过。
        if (! $force && Cache::get($cacheKey) === true && DB::table('erp_rbac_role_permissions')->exists()) {
            $completed[$cacheKey] = true;
            return;
        }
        if ($force) {
            unset($completed[$cacheKey]);
            Cache::forget($cacheKey);
        }
        $created = $this->seedPermissions($force);
        $this->ensureDefaultMenuGroups();
        // 新拆出的模板查看/编辑权限由角色管理显式分配，已有 manage 授权继续有效。
        $grantableCreated = array_values(array_diff($created, self::EXPLICIT_GRANT_ONLY, ['inventory.inbound.confirm', 'production.performance.view', 'production.performance.edit', 'production.performance_stats.adjust']));
        // 已完成旧业务员升级的实例即使人工清空全部授权，也不能被当成全新安装恢复默认矩阵。
        $freshInstall = Schema::hasTable('erp_rbac_role_permissions') && ! DB::table('erp_rbac_role_permissions')->exists()
            && !DB::table('erp_operation_logs')->where('module', 'system_management')->where('target_type', 'business_staff_backfill')->exists();
        $newRoleIds = $this->seedRoles($force, $grantableCreated);
        // 按钮的首次建档和默认授权必须在同一事务中完成。普通登录和强制刷新都不能按缺失授权推断“尚未安装”。
        if ($newRoleIds || !$this->hasSeededPermissions([self::CRM_SETTINGS[0], ...array_column(self::CRM_SETTINGS_BUTTONS, 0)])) {
            ErpRbacSeeder::installCrmSettings($newRoleIds);
        }
        if ($grantableCreated) $this->grantNewPermissionDefaults($grantableCreated);
        if ($freshInstall) $this->initializeBuiltinRoleDefaults();
        $this->installAnnualLeavePermissions($newRoleIds);
        // 升级到业务员档案后，按原销售标记一次性登记销售员，保证订单业务员候选不丢。
        app(BusinessStaffService::class)->ensureBackfilled();
        Cache::forever($cacheKey, true);
        $completed[$cacheKey] = true;
    }

    private const PAYMENT_REQUEST_FINANCE_ROLES = ['finance_manager', 'finance'];
    private const PAYMENT_REQUEST_APPLICANT_ROLES = [
        ...self::PAYMENT_REQUEST_FINANCE_ROLES,
        'department_principal', 'sales_manager', 'sales_user', 'fulfillment_manager', 'purchaser',
        'warehouse_manager', 'production_manager', 'production_operator', 'technology_user',
    ];
    private const PAYMENT_REQUEST_DEFAULTS = [
        'finance.payment_request' => self::PAYMENT_REQUEST_APPLICANT_ROLES,
        'finance.payment_request.view' => self::PAYMENT_REQUEST_APPLICANT_ROLES,
        'finance.payment_request.create' => self::PAYMENT_REQUEST_APPLICANT_ROLES,
        'finance.payment_request.pay' => self::PAYMENT_REQUEST_FINANCE_ROLES,
        'finance.payment_request.invoice' => self::PAYMENT_REQUEST_FINANCE_ROLES,
        'finance.payment_request.refund' => self::PAYMENT_REQUEST_FINANCE_ROLES,
        'finance.payment_request.dingtalk_sync' => self::PAYMENT_REQUEST_FINANCE_ROLES,
        'finance.payment_request.phone_book' => self::PAYMENT_REQUEST_FINANCE_ROLES,
    ];

    /** 内置角色默认权限：精确码或“前缀.*”；授予按钮时自动带上各级父菜单。 */
    private const BUILTIN_ROLE_DEFAULTS = [
        'sales_manager' => [
            'crm.*', 'crm.settings.*',
            'sales.*', 'sales_order.*', 'sales_return.*', 'master.product.view', 'master.sku.view', 'master.item.view',
            'master.sku_item_relation.view', 'finance.receipt.view', 'approval.todo', 'approval.task.view', 'approval.task.decide', 'approval.processed',
        ],
        'sales_user' => [
            'crm.workbench.view', 'crm.dashboard.view',
            'crm.lead.view', 'crm.lead.create', 'crm.lead.edit', 'crm.lead.accept', 'crm.lead.return', 'crm.lead.release', 'crm.lead.claim',
            'crm.lead.follow', 'crm.lead.confirm', 'crm.lead.invalidate', 'crm.lead.pool', 'crm.followup.edit',
            'crm.opportunity.view', 'crm.opportunity.create', 'crm.opportunity.edit', 'crm.opportunity.stage',
            'crm.opportunity.lose', 'crm.opportunity.follow', 'crm.opportunity.file', 'crm.opportunity.order',
            'sales.customer.view', 'sales.customer.create', 'sales.customer.edit', 'sales_order.view', 'sales_order.amount.view', 'sales_order.invoice_request',
            'sales_order.create', 'sales_order.edit_draft', 'sales_order.delete_draft', 'sales_order.submit_confirmation',
            'sales_order.production_confirm', 'sales_order.inventory_lock', 'sales_order.change', 'sales_order.change.submit', 'sales_order.upload_attachment',
            'sales_order.view_attachment', 'sales_order.delete_attachment', 'sales_order.shipment.view', 'sales_order.shipment.packing.view',
            'sales_return.view', 'sales_return.create', 'master.product.view', 'master.sku.view', 'approval.todo', 'approval.task.view', 'approval.processed',
        ],
        'department_principal' => ['approval.todo', 'approval.task.view', 'approval.task.decide', 'approval.processed', 'sales_order.view', 'crm.*', 'sales.customer.verify'],
        'finance_manager' => [
            'finance.*', 'sales.customer.view', 'sales_order.view', 'sales_order.amount.view', 'sales_order.change.approve_finance',
            'master.supplier.view', 'purchase.order.view', 'purchase.receipt.view', 'purchase_return.view',
            'approval.todo', 'approval.task.view', 'approval.task.decide', 'approval.processed',
        ],
        'fulfillment_manager' => [
            'sales_order.view', 'production.order_confirm', 'sales_order.production_confirm', 'sales_order.change.approve_fulfillment', 'sales_order.shipment.*',
            'sales_return.view', 'sales_return.receive', 'inventory.balance.view', 'production.work_order.view',
            'approval.todo', 'approval.task.view', 'approval.task.decide', 'approval.processed',
        ],
        'purchaser' => [
            'purchase.*', 'purchase_return.*', 'master.supplier.*', 'supplier_capability.edit', 'supplier_quotation.edit',
            'master.item.view', 'inventory.balance.view', 'approval.todo', 'approval.task.view', 'approval.processed',
        ],
        'warehouse_manager' => [
            'inventory.inbound.confirm',
            'purchase.receipt.view', 'purchase.receipt.create', 'purchase.receipt.confirm', 'purchase.quality.view', 'purchase.quality.handle',
            'purchase_return.view', 'purchase_return.post', 'sales_order.shipment.view', 'sales_order.shipment.post', 'sales_order.shipment.dispatch',
            'sales_order.shipment.packing.view', 'sales_return.view', 'sales_return.receive', 'sales_return.post',
        ],
    ];

    private function initializeBuiltinRoleDefaults(): void
    {
        $adminRoleId = DB::table('erp_rbac_roles')->where('code', 'admin')->value('id');
        if ($adminRoleId) {
            DB::table('erp_rbac_role_permissions')->insertOrIgnore(DB::table('erp_rbac_permissions')->whereNotIn('code', self::EXPLICIT_GRANT_ONLY)->pluck('id')
                ->map(fn ($id) => ['role_id' => $adminRoleId, 'permission_id' => $id])->all());
        }
        $this->ensureProductionRolePermissions();
        $this->ensureSalesInventoryLockPermission();
        $this->ensureSalesAttachmentPermissions();
        $this->ensureWarehouseRolePermissions();
        $permissions = DB::table('erp_rbac_permissions')->whereNotIn('code', self::EXPLICIT_GRANT_ONLY)->get(['id', 'code', 'parent_id']);
        $byCode = $permissions->keyBy('code');
        $byId = $permissions->keyBy('id');
        // 目录可能已由 Seeder 预置。仅全新安装补齐付款申请模板，升级只授予本次新增的权限码。
        $defaults = self::BUILTIN_ROLE_DEFAULTS;
        foreach (self::PAYMENT_REQUEST_DEFAULTS as $permissionCode => $roleCodes) {
            foreach ($roleCodes as $roleCode) {
                $defaults[$roleCode][] = $permissionCode;
            }
        }
        foreach ($defaults as $roleCode => $patterns) {
            $roleId = DB::table('erp_rbac_roles')->where('code', $roleCode)->value('id');
            if (! $roleId) continue;
            // Seeder 可能已先登记权限目录；全新安装也要给指定角色工作台，升级时不恢复人工撤销的授权。
            if (in_array($roleCode, self::NEW_PERMISSION_DEFAULTS['ai.workspace.use'], true)) $patterns[] = 'ai.workspace.use';
            $ids = [];
            foreach ($patterns as $pattern) {
                $matched = str_ends_with($pattern, '.*')
                    ? $permissions->filter(fn ($p) => str_starts_with($p->code, substr($pattern, 0, -1)) || $p->code === substr($pattern, 0, -2))
                    : collect([$byCode[$pattern] ?? null])->filter();
                foreach ($matched as $permission) {
                    // 部门负责人等通用 CRM 岗位不自动取得配置权。销售负责人单独匹配配置菜单及其按钮。
                    if ($pattern === 'crm.*' && ($permission->code === 'crm.settings' || str_starts_with($permission->code, 'crm.settings.'))) continue;
                    for ($node = $permission; $node && ! isset($ids[$node->id]); $node = $byId[$node->parent_id] ?? null) $ids[$node->id] = true;
                }
            }
            DB::table('erp_rbac_role_permissions')->insertOrIgnore(array_map(fn ($id) => ['role_id' => $roleId, 'permission_id' => $id], array_keys($ids)));
        }
        $this->grantShipmentPackingDefaults();
    }

    /**
     * 发货试水/包装由车间执行：仅在全新安装初始化时授给生产操作员/生产管理员（不带发货菜单）。
     * 已有授权的库不在运行时补授，管理员在角色管理里撤销的包装权限不会被恢复。
     */
    private function grantShipmentPackingDefaults(): void
    {
        $grants = [
            'production_operator' => ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'],
            'production_manager' => ['sales_order.shipment.packing.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'],
        ];
        $permissionIds = DB::table('erp_rbac_permissions')->whereIn('code', array_merge(...array_values($grants)))->pluck('id', 'code');
        foreach ($grants as $roleCode => $codes) {
            $roleId = DB::table('erp_rbac_roles')->where('code', $roleCode)->value('id');
            if (! $roleId) continue;
            foreach ($codes as $code) {
                if (isset($permissionIds[$code])) DB::table('erp_rbac_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionIds[$code]]);
            }
        }
    }

    /**
     * 新增权限的默认授权：升级时新建的权限码按默认角色授予，已有角色不用手工补；之后在角色管理里调整的不会被覆盖。
     * 库管角色若还没有任何权限（审核流程种子建的空角色），一并初始化库管的默认权限。
     */
    private const NEW_PERMISSION_DEFAULTS = [
        ...self::PAYMENT_REQUEST_DEFAULTS,
        // AI 成本和密钥管理不参与自动授权，工作台入口只在权限首次创建时增量授予。
        'ai' => ['admin', 'sales_manager', 'sales_user', 'department_principal', 'finance_manager', 'fulfillment_manager', 'purchaser', 'warehouse_manager'],
        'ai.chat' => ['admin', 'sales_manager', 'sales_user', 'department_principal', 'finance_manager', 'fulfillment_manager', 'purchaser', 'warehouse_manager'],
        'ai.workspace.use' => ['admin', 'sales_manager', 'sales_user', 'department_principal', 'finance_manager', 'fulfillment_manager', 'purchaser', 'warehouse_manager'],
        'ai.studio.manage' => ['admin'],
        'ai.audit.view' => ['admin'],
        'production.material_return.request' => ['production_manager', 'production_operator'],
        'production.drawing_stats' => ['production_manager'],
        'production.material_return.approve' => ['warehouse_manager'],
        'inventory.material_return' => ['warehouse_manager'],
        'purchase.production_shortage' => ['production_manager'],
        'inventory.material_delivery' => ['warehouse_manager'],
        'production.material_delivery.manage' => ['warehouse_manager'],
        'purchase.production_shortage.convert' => ['production_manager'],
        // 售后单：业务员登记与受理，履约/仓库推进处理；关闭默认不授，走角色管理或超管。
        'aftersales.view' => ['sales_user', 'fulfillment_manager', 'warehouse_manager'],
        'aftersales.create' => ['sales_user'],
        'aftersales.handle' => ['fulfillment_manager', 'warehouse_manager'],
        // CRM 客户：财务开票收款需看全部客户，避免被销售个人范围误伤；转交由销售负责人办理。
        'sales.customer.view_all' => ['finance_manager'],
        'sales.customer.transfer' => ['sales_manager'],
        'sales.customer.identity' => ['sales_user', 'sales_manager'],
        'sales.customer.collaborate' => ['sales_user', 'sales_manager'],
        'sales.customer.verify' => ['sales_manager', 'department_principal'],
        // 功能权限不代替分配授权；部门、渠道、可分配人员及领取资格仍由 CRM 授权服务校验。
        'crm.workbench' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.workbench.view' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.dashboard' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.dashboard.view' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.view' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.create' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.edit' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.assign' => ['sales_manager', 'department_principal'],
        'crm.lead.accept' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.return' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.release' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.transfer' => ['sales_manager', 'department_principal'],
        'crm.lead.recycle' => ['sales_manager', 'department_principal'],
        'crm.lead.claim' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.follow' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.confirm' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.invalidate' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.lead.pool' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.followup.edit' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.team' => ['sales_manager', 'department_principal'],
        'crm.team.view' => ['sales_manager', 'department_principal'],
        'crm.team.capability' => ['sales_manager', 'department_principal'],
        'crm.team.grant' => ['sales_manager', 'department_principal'],
        'crm.opportunity' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.view' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.create' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.edit' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.stage' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.lose' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.follow' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.file' => ['sales_user', 'sales_manager', 'department_principal'],
        'crm.opportunity.order' => ['sales_user', 'sales_manager', 'department_principal'],
    ];

    /** 新权限还要授给已有某个权限的角色（如自建的采购员角色有“新增需求”就能看生产缺料并转采购）。 */
    private const NEW_PERMISSION_FOLLOWERS = [
        'attendance.annual_leave.view' => 'attendance.view',
        'attendance.annual_leave.manage' => 'attendance.verify',
        // 仅同步工具管理菜单，已有工作台管理权限不代表可以签发外部密钥。
        'ai.tools' => 'ai.studio.manage',
        'crm.lead.release' => 'crm.lead.return',
        // 业务员档案从部门管理拆出：已能维护部门的角色同步获得档案的对应能力。
        'system.business_staff' => 'system.department',
        'system.business_staff.view' => 'system.department.view',
        'system.business_staff.save' => 'system.department.save',
        'system.business_staff.delete' => 'system.department.delete',
        'purchase.production_shortage' => 'purchase.request.create',
        // 盘点、调拨从手工调整派生：能做调整的角色同步获得对应能力。
        'inventory.stocktake' => 'inventory.adjustment',
        'inventory.stocktake.view' => 'inventory.adjustment.view',
        'inventory.stocktake.create' => 'inventory.adjustment.create',
        'inventory.stocktake.complete' => 'inventory.adjustment.confirm',
        'inventory.stocktake.cancel' => 'inventory.adjustment.confirm',
        'inventory.transfer' => 'inventory.adjustment',
        'inventory.transfer.view' => 'inventory.adjustment.view',
        'inventory.transfer.create' => 'inventory.adjustment.create',
        'inventory.transfer.post' => 'inventory.adjustment.confirm',
        'inventory.transfer.delete' => 'inventory.adjustment.delete',
        'purchase.production_shortage.convert' => 'purchase.request.create',
    ];

    private function grantNewPermissionDefaults(array $createdCodes): void
    {
        $warehouseRoleId = DB::table('erp_rbac_roles')->where('code', 'warehouse_manager')->value('id');
        if ($warehouseRoleId && ! DB::table('erp_rbac_role_permissions')->where('role_id', $warehouseRoleId)->exists()
            && !DB::table('erp_operation_logs')->where('module', 'system_management')->where('target_type', 'business_staff_backfill')->exists()) $this->ensureWarehouseRolePermissions();
        foreach (array_intersect_key(self::NEW_PERMISSION_DEFAULTS, array_flip($createdCodes)) as $code => $roleCodes) {
            $permissionId = DB::table('erp_rbac_permissions')->where('code', $code)->value('id');
            if (! $permissionId) continue;
            foreach (DB::table('erp_rbac_roles')->whereIn('code', $roleCodes)->pluck('id') as $roleId) {
                DB::table('erp_rbac_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
        $this->grantFollowers($createdCodes);
    }

    /** 人工撤权与从未授权在关系表中都表现为空，故仅在按钮首次安装或角色新建时跟随。 */
    public function installAnnualLeavePermissions(array $newRoleIds = []): void
    {
        DB::transaction(function () use ($newRoleIds): void {
            $parentId = DB::table('erp_rbac_permissions')->where('code', 'attendance')->lockForUpdate()->value('id');
            if (!$parentId) throw new \RuntimeException('缺少考勤与排班父菜单。');
            foreach ($this->permissionDefinitions() as [$code, $name, $type, , $path, $component, $icon, $sort]) {
                if (!str_starts_with($code, 'attendance.annual_leave.')) continue;
                $exists = DB::table('erp_rbac_permissions')->where('code', $code)->lockForUpdate()->first();
                if (!$exists) {
                    DB::table('erp_rbac_permissions')->insert(compact('code', 'name', 'type', 'path', 'component', 'icon', 'sort') + [
                        'parent_id' => $parentId, 'enabled' => true, 'is_system' => true,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if (!$exists || $newRoleIds) $this->grantFollowers([$code], $exists ? $newRoleIds : null);
            }
        });
    }

    private function grantFollowers(array $createdCodes, ?array $roleIds = null): void
    {
        foreach (array_intersect_key(self::NEW_PERMISSION_FOLLOWERS, array_flip($createdCodes)) as $code => $followCode) {
            $permissionId = DB::table('erp_rbac_permissions')->where('code', $code)->value('id');
            $followId = DB::table('erp_rbac_permissions')->where('code', $followCode)->value('id');
            if (! $permissionId || ! $followId) continue;
            foreach (DB::table('erp_rbac_role_permissions')->where('permission_id', $followId)
                ->when($roleIds !== null, fn ($q) => $q->whereIn('role_id', $roleIds))->pluck('role_id') as $roleId) {
                DB::table('erp_rbac_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    /** 库管：库存查看与过账、手工调整、库存预警、生产退料审核，以及查看工单和序列号追溯（直接退料要进工单详情）。 */
    private function ensureWarehouseRolePermissions(bool $includeInboundConfirmation = false): void
    {
        $roleId = DB::table('erp_rbac_roles')->where('code', 'warehouse_manager')->value('id');
        if (! $roleId) return;
        $codes = [
            'inventory.posting', 'inventory.post.view', 'inventory.post.execute',
            'inventory.balance', 'inventory.balance.view', 'inventory.balance.export', 'inventory.quality.handle',
            'inventory.transaction', 'inventory.transaction.view', 'inventory.transaction.export',
            'inventory.adjustment', 'inventory.adjustment.view', 'inventory.adjustment.create', 'inventory.adjustment.delete', 'inventory.physical.manage',
            'inventory.stocktake', 'inventory.stocktake.view', 'inventory.stocktake.create',
            'inventory.transfer', 'inventory.transfer.view', 'inventory.transfer.create', 'inventory.transfer.delete',
            'inventory.alert', 'inventory.alert.view',
            'inventory.material_return', 'production.material_return.approve', 'inventory.material_delivery', 'production.material_delivery.manage',
            'production.work_order', 'production.work_order.view', 'production.serial', 'production.serial.view',
            'master.item', 'master.item.view', 'master.warehouse_location', 'master.warehouse.view',
        ];
        // 新建角色可以采用默认模板，已有角色的确认权限必须由管理员手工分配。
        if ($includeInboundConfirmation) $codes[] = 'inventory.inbound.confirm';
        foreach (DB::table('erp_rbac_permissions')->whereIn('code', $codes)->pluck('id') as $permissionId) {
            DB::table('erp_rbac_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    /** Seeder专用：只补目录定义，不设置已有is_system、不授予或回收任何权限。 */
    public function seedDefinitionsOnly(): void
    {
        $permissions = $this->permissionDefinitions();
        $available = DB::table('erp_rbac_permissions')->pluck('id', 'code')->all();
        foreach ($permissions as [$code, $name, $type, $parentCode]) {
            if ($parentCode && !array_key_exists($parentCode, $available)) {
                throw new \RuntimeException('权限目录缺少先行父定义：'.$parentCode);
            }
            $available[$code] = true;
        }
        foreach ($permissions as [$code, $name, $type, $parentCode, $path, $component, $icon, $sort]) {
            $parentId = $parentCode ? DB::table('erp_rbac_permissions')->where('code', $parentCode)->value('id') : null;
            if ($parentCode && !$parentId) throw new \RuntimeException('权限目录父身份缺失：'.$parentCode);
            \Database\Seeders\Support\SeedSafety::insertMissing('erp_rbac_permissions', ['code' => $code], [
                'parent_id' => $parentId, 'name' => $name, 'type' => $type, 'path' => $path,
                'component' => $component, 'icon' => $icon, 'sort' => $sort, 'enabled' => true, 'is_system' => true,
            ]);
        }
        foreach ([['admin', '系统管理员', 'all'], ['department_principal', '部门负责人', 'department'],
            ['sales_manager', '销售负责人', 'department'], ['sales_user', '销售人员', 'self'],
            ['production_manager', '生产管理员', 'all'], ['production_operator', '生产操作员', 'department'],
            ['warehouse_manager', '库管', 'all']] as [$code, $name, $scope]) {
            \Database\Seeders\Support\SeedSafety::insertMissing('erp_rbac_roles', ['code' => $code], [
                'name' => $name, 'data_scope' => $scope, 'enabled' => true, 'is_system' => true,
            ]);
        }
    }

    private function permissionDefinitions(bool $includeCrmSettings = true): array
    {
        return [
            // 一级模块 (7 大模块)
            ['master', '主数据中心', 'menu', null, null, null, 'el-icon-s-grid', 100],
            ['production', '生产管理', 'menu', null, null, null, 'el-icon-s-operation', 50],
            ['purchase', '采购管理', 'menu', null, null, null, 'el-icon-shopping-cart-2', 200],
            ['inventory', '库存管理', 'menu', null, null, null, 'el-icon-house', 300],
            ['bom', 'BOM管理', 'menu', null, null, null, 'el-icon-connection', 400],
            ['sales', '销售管理', 'menu', null, null, null, 'el-icon-s-order', 500],
            ['finance', '财务管理', 'menu', null, null, null, 'el-icon-bank-card', 600],
            ['attendance', '考勤与排班', 'menu', null, '/hr/attendance', 'Attendance', 'el-icon-date', 650],
            ['attendance.view', '查看考勤与排班', 'button', 'attendance', null, null, 'el-icon-view', 1],
            ['attendance.sync', '同步钉钉考勤', 'button', 'attendance', null, null, 'el-icon-refresh', 2],
            ['attendance.rule.manage', '调整部门值班与补休规则', 'button', 'attendance', null, null, 'el-icon-setting', 3],
            ['attendance.schedule.manage', '编排部门值班与大促排班', 'button', 'attendance', null, null, 'el-icon-date', 4],
            ['attendance.verify', '核验考勤与调整补休', 'button', 'attendance', null, null, 'el-icon-finished', 5],
            ['attendance.export', '导出月度考勤算薪报表', 'button', 'attendance', null, null, 'el-icon-download', 6],
            ['attendance.annual_leave.view', '查看年假与员工人事档案', 'button', 'attendance', null, null, 'el-icon-view', 7],
            ['attendance.annual_leave.manage', '管理年假台账、放假统筹与规则', 'button', 'attendance', null, null, 'el-icon-setting', 8],
            ['approval', '审核中心', 'menu', null, null, null, 'el-icon-circle-check', 700],
            ['ai', 'AI 智能体', 'menu', null, null, null, 'el-icon-chat-dot-round', 800],
            ['ai.chat', 'AI 对话工作台', 'menu', 'ai', '/ai/chat', 'AiChat', 'el-icon-chat-dot-round', 801],
            ['ai.workspace.use', '使用 AI 对话工作台', 'button', 'ai.chat', null, null, 'el-icon-mouse', 1],
            ['ai.studio.manage', '管理系统智能体', 'button', 'ai.chat', null, null, 'el-icon-mouse', 2],
            ['ai.audit.view', '查看 AI 调用审计', 'button', 'ai.chat', null, null, 'el-icon-mouse', 3],
            ['ai.cost.analyze', 'AI 成本分析白名单', 'button', 'ai.chat', null, null, 'el-icon-lock', 4],
            ['ai.tools', '工具管理与 MCP 桥接', 'menu', 'ai', '/ai/tools-mcp', 'AiToolsMcp', 'el-icon-connection', 802],
            ['ai.mcp.token.manage', '管理 AI 外部接入密钥与 MCP 连接器', 'button', 'ai.tools', null, null, 'el-icon-lock', 1],
            ['system', '系统管理', 'menu', null, null, null, 'el-icon-setting', 900],

            self::PRODUCTION_ORDER_CONFIRM,
            ['production.work_order', '工单管理', 'menu', 'production', '/production/work-orders', 'WorkOrderList', 'el-icon-s-order', 802],
            ['production.board', '生产作业看板', 'menu', 'production', '/production/board', 'ProductionBoard', 'el-icon-data-board', 802],
            ['production.serial', '序列号查询', 'menu', 'production', '/production/serials', 'ProductionSerialTrace', 'el-icon-search', 802],
            ['production.tech', '定制工艺管理', 'menu', 'production', '/production/tech', 'ProductionTechList', 'el-icon-edit-outline', 802],
            ['production.drawing_stats', '图纸统计', 'menu', 'production', '/production/drawing-statistics', 'TechnicalDrawingStatistics', 'el-icon-data-analysis', 802],
            ['production.performance_stats', '提成与工时统计', 'menu', 'production', '/production/performance/orders', 'ProductionPerformanceStats', 'el-icon-money', 802],
            ['production.base', '生产基础', 'menu', 'production', null, null, 'el-icon-setting', 803],
            ['production.operation', '工序管理', 'menu', 'production.base', '/production/operations', 'ProductionOperationList', 'el-icon-set-up', 58],
            ['production.routing', '工艺路线', 'menu', 'production.base', '/production/routings', 'ProductionRoutingList', 'el-icon-guide', 59],
            ['production.performance', '提成模板', 'menu', 'production.base', '/production/performance/templates', 'ProductionPerformanceTemplates', 'el-icon-coin', 60],

            // 1. 主数据中心 二级菜单
            ['master.product', '商品管理', 'menu', 'master', '/master/products', 'ProductList', 'el-icon-goods', 101],
            ['master.sku', 'SKU管理', 'menu', 'master', '/master/skus', 'SkuList', 'el-icon-box', 102],
            ['master.item', '物料管理', 'menu', 'master', '/master/items', 'ItemList', 'el-icon-coin', 103],
            ['item_category.view', '物料类目', 'menu', 'master', '/master/categories', 'ItemCategoryList', 'el-icon-folder-opened', 104],
            ['master.sku_item_relation', 'SKU-物料默认关系', 'menu', 'master', '/master/sku-item-relations', 'SkuItemRelationList', 'el-icon-connection', 105],
            ['master.supplier', '供应商管理', 'menu', 'master', '/master/suppliers', 'SupplierList', 'el-icon-truck', 106],
            ['master.warehouse_location', '仓库与库位', 'menu', 'master', '/master/warehouse-locations', 'WarehouseList', 'el-icon-office-building', 107],
            ['master.base_archive', '基础档案', 'menu', 'master', '/master/base-archives', 'BaseArchives', 'el-icon-files', 108],
            ['master.import', '数据导入', 'menu', 'master', '/master/imports', 'ImportWorkbench', 'el-icon-upload2', 109],

            // 主数据中心 按钮
            ['master.product.view', '查看产品', 'button', 'master.product', null, null, 'el-icon-mouse', 1],
            ['master.product.create', '新增产品', 'button', 'master.product', null, null, 'el-icon-mouse', 2],
            ['master.product.edit', '编辑产品', 'button', 'master.product', null, null, 'el-icon-mouse', 3],
            ['master.product.delete', '删除产品', 'button', 'master.product', null, null, 'el-icon-mouse', 4],
            ['master.product.export', '导出产品', 'button', 'master.product', null, null, 'el-icon-mouse', 5],

            ['master.sku.view', '查看SKU', 'button', 'master.sku', null, null, 'el-icon-mouse', 1],
            ['master.sku.create', '新增SKU', 'button', 'master.sku', null, null, 'el-icon-mouse', 2],
            ['master.sku.edit', '编辑SKU', 'button', 'master.sku', null, null, 'el-icon-mouse', 3],
            ['master.sku.delete', '删除SKU', 'button', 'master.sku', null, null, 'el-icon-mouse', 4],
            ['master.sku.export', '导出SKU', 'button', 'master.sku', null, null, 'el-icon-mouse', 5],

            ['master.item.view', '查看物料', 'button', 'master.item', null, null, 'el-icon-mouse', 1],
            ['master.item.create', '新增物料', 'button', 'master.item', null, null, 'el-icon-mouse', 2],
            ['master.item.edit', '编辑物料', 'button', 'master.item', null, null, 'el-icon-mouse', 3],
            ['master.item.delete', '删除物料', 'button', 'master.item', null, null, 'el-icon-mouse', 4],
            ['master.item.export', '导出物料', 'button', 'master.item', null, null, 'el-icon-mouse', 5],

            ['item_category.manage', '管理 Item 类目', 'button', 'item_category.view', null, null, 'el-icon-mouse', 1],

            ['master.sku_item_relation.view', '查看关系', 'button', 'master.sku_item_relation', null, null, 'el-icon-mouse', 1],
            ['master.sku_item_relation.create', '新增关系', 'button', 'master.sku_item_relation', null, null, 'el-icon-mouse', 2],
            ['master.sku_item_relation.set_primary', '设为主物料', 'button', 'master.sku_item_relation', null, null, 'el-icon-mouse', 3],
            ['sku_item_relation.repair', '数据完整性校验修复', 'button', 'master.sku_item_relation', null, null, 'el-icon-mouse', 4],

            ['master.base_archive.view', '查看档案', 'button', 'master.base_archive', null, null, 'el-icon-mouse', 1],
            ['master.base_archive.create', '新增/维护单位换算', 'button', 'master.base_archive', null, null, 'el-icon-mouse', 2],
            ['master.base_archive.delete', '删除未引用基础档案', 'button', 'master.base_archive', null, null, 'el-icon-delete', 3],

            ['master.supplier.view', '查看供应商', 'button', 'master.supplier', null, null, 'el-icon-mouse', 1],
            ['master.supplier.create', '新增供应商', 'button', 'master.supplier', null, null, 'el-icon-mouse', 2],
            ['master.supplier.edit', '编辑供应商', 'button', 'master.supplier', null, null, 'el-icon-mouse', 3],
            ['supplier_capability.edit', '维护供货能力', 'button', 'master.supplier', null, null, 'el-icon-mouse', 4],
            ['supplier_quotation.edit', '维护供应商报价', 'button', 'master.supplier', null, null, 'el-icon-mouse', 5],
            ['master.supplier.delete', '删除未引用供应商', 'button', 'master.supplier', null, null, 'el-icon-delete', 6],

            ['master.warehouse.view', '查看仓库库位', 'button', 'master.warehouse_location', null, null, 'el-icon-mouse', 1],
            ['master.warehouse.create', '新增仓库', 'button', 'master.warehouse_location', null, null, 'el-icon-mouse', 2],
            ['master.location.create', '新增库位', 'button', 'master.warehouse_location', null, null, 'el-icon-mouse', 3],
            ['master.warehouse.edit', '编辑仓库库位', 'button', 'master.warehouse_location', null, null, 'el-icon-mouse', 4],
            ['master.warehouse.delete', '删除未引用仓库', 'button', 'master.warehouse_location', null, null, 'el-icon-delete', 5],
            ['master.location.delete', '删除未引用库位', 'button', 'master.warehouse_location', null, null, 'el-icon-delete', 6],

            ['master.import.upload', '上传数据文件', 'button', 'master.import', null, null, 'el-icon-mouse', 1],
            ['master.import.execute', '执行导入入库', 'button', 'master.import', null, null, 'el-icon-mouse', 2],
            ['master.import.delete', '删除未确认导入批次', 'button', 'master.import', null, null, 'el-icon-delete', 3],

            // 2. 采购管理 二级菜单
            ['purchase.production_shortage', '生产缺料', 'menu', 'purchase', '/purchase/production-shortages', 'ProductionShortageList', 'el-icon-warning-outline', 201],
            ['purchase.request', '采购需求', 'menu', 'purchase', '/purchase/requests', 'PurchaseRequestList', 'el-icon-shopping-cart-2', 202],
            ['purchase.plan', '采购计划', 'menu', 'purchase', '/purchase/plans', 'PurchasePlanList', 'el-icon-document', 203],
            ['purchase.order', '采购订单', 'menu', 'purchase', '/purchase/orders', 'PurchaseOrderList', 'el-icon-s-order', 204],
            ['purchase.receipt', '采购到货', 'menu', 'purchase', '/purchase/receipts', 'PurchaseReceiptList', 'el-icon-box', 205],
            ['purchase.return', '采购退货', 'menu', 'purchase', '/purchase/returns', 'PurchaseReturnList', 'el-icon-refresh-left', 206],

            // 采购管理 按钮
            ['purchase.request.view', '查看需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 1],
            ['purchase.request.create', '新增需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 2],
            ['purchase.request.edit', '编辑需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 3],
            ['purchase.request.delete', '删除需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 4],
            ['purchase.request.submit', '提交需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 5],
            ['purchase.request.audit', '审核需求', 'button', 'purchase.request', null, null, 'el-icon-mouse', 6],
            ['purchase.production_shortage.convert', '生产缺料转采购需求', 'button', 'purchase.production_shortage', null, null, 'el-icon-mouse', 1],

            ['purchase.plan.view', '查看计划', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 1],
            ['purchase.plan.create', '新增计划', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 2],
            ['purchase.plan.edit', '编辑计划', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 3],
            ['purchase.plan.delete', '删除计划', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 4],
            ['purchase.plan.approve', '审核采购计划', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 5],
            ['purchase.plan.generate_order', '从计划生成订单', 'button', 'purchase.plan', null, null, 'el-icon-mouse', 6],
            // 供应商推荐接口早已按此权限校验，但目录缺少定义，导致只有超级管理员能用。
            ['purchase.supplier_recommendation.view', '查看供应商推荐', 'button', 'purchase.plan', null, null, 'el-icon-magic-stick', 7],

            ['purchase.order.view', '查看订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 1],
            ['purchase.order.create', '新增订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 2],
            ['purchase.order.edit', '编辑订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 3],
            ['purchase.order.delete', '删除草稿', 'button', 'purchase.order', null, null, 'el-icon-mouse', 4],
            ['purchase.order.approve', '审核采购订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 5],
            ['purchase.order.cancel', '取消订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 6],
            ['purchase.order.generate', '从计划生成订单', 'button', 'purchase.order', null, null, 'el-icon-mouse', 7],

            ['purchase.receipt.view', '查看到货单', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 1],
            ['purchase.receipt.create', '新增到货单', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 2],
            ['purchase.receipt.edit', '编辑到货单', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 3],
            ['purchase.receipt.confirm', '确认采购到货', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 4],
            ['purchase.receipt.delete', '删除到货草稿', 'button', 'purchase.receipt', null, null, 'el-icon-delete', 9],
            ['purchase.quality.view', '查看不合格品处理', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 5],
            ['purchase.quality.handle', '执行不合格品处理', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 6],
            ['purchase.exchange.view', '查看采购换货单', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 7],
            ['purchase.exchange.manage', '执行采购换货动作', 'button', 'purchase.receipt', null, null, 'el-icon-mouse', 8],

            ['purchase_return.view', '查看采购退货', 'button', 'purchase.return', null, null, 'el-icon-mouse', 1],
            ['purchase_return.create', '新建采购退货', 'button', 'purchase.return', null, null, 'el-icon-mouse', 2],
            ['purchase_return.submit', '提交采购退货', 'button', 'purchase.return', null, null, 'el-icon-mouse', 3],
            ['purchase_return.approve', '审核采购退货', 'button', 'purchase.return', null, null, 'el-icon-mouse', 4],
            ['purchase_return.post', '采购退货出库过账', 'button', 'purchase.return', null, null, 'el-icon-mouse', 5],
            ['purchase_return.cancel', '取消采购退货', 'button', 'purchase.return', null, null, 'el-icon-mouse', 6],
            ['purchase_return.delete', '删除采购退货草稿', 'button', 'purchase.return', null, null, 'el-icon-delete', 7],
            ['purchase_return.close', '关闭采购退货', 'button', 'purchase.return', null, null, 'el-icon-circle-close', 8],

            // 3. 库存管理 二级菜单
            ['inventory.posting', '库存过账工作台', 'menu', 'inventory', '/inventory/posting', 'InventoryBoard', 'el-icon-finished', 301],
            ['inventory.inbound.confirm', '入库确认', 'menu', 'inventory', '/inventory/inbound-confirmations', 'InventoryInboundList', 'el-icon-finished', 302],
            ['inventory.material_delivery', '生产配料', 'menu', 'inventory', '/inventory/material-deliveries', 'ProductionMaterialDeliveryList', 'el-icon-truck', 303],
            ['inventory.material_return', '生产退料审核', 'menu', 'inventory', '/inventory/material-returns', 'ProductionMaterialReturnList', 'el-icon-refresh-left', 304],
            ['inventory.balance', '库存余额', 'menu', 'inventory', '/inventory/balances', 'InventoryBoard', 'el-icon-coin', 305],
            ['inventory.transaction', '库存流水', 'menu', 'inventory', '/inventory/transactions', 'InventoryBoard', 'el-icon-tickets', 306],
            ['inventory.alert', '库存预警', 'menu', 'inventory', '/inventory/alerts', 'InventoryAlertWorkbench', 'el-icon-warning-outline', 307],
            ['inventory.stocktake', '库存盘点', 'menu', 'inventory', '/inventory/stocktakes', 'InventoryStocktakeList', 'el-icon-s-check', 308],
            ['inventory.transfer', '库存调拨', 'menu', 'inventory', '/inventory/transfers', 'InventoryTransferList', 'el-icon-sort', 309],
            ['inventory.adjustment', '手工调整', 'menu', 'inventory', '/inventory/adjustments', 'InventoryBoard', 'el-icon-edit-outline', 310],

            // 库存管理 按钮
            ['inventory.amount.view', '查看库存金额与成本', 'button', 'inventory', null, null, 'el-icon-mouse', 1],
            ['inventory.post.view', '查看待过账单据', 'button', 'inventory.posting', null, null, 'el-icon-mouse', 1],
            ['inventory.post.execute', '执行库存过账', 'button', 'inventory.posting', null, null, 'el-icon-mouse', 2],
            ['inventory.post.repair', '补充到货入库分配', 'button', 'inventory.posting', null, null, 'el-icon-mouse', 3],
            ['inventory.outbound.execute', '执行发货拣配', 'button', 'inventory.posting', null, null, 'el-icon-mouse', 4],

            ['inventory.balance.view', '查看库存余额', 'button', 'inventory.balance', null, null, 'el-icon-mouse', 1],
            ['inventory.balance.export', '导出库存余额', 'button', 'inventory.balance', null, null, 'el-icon-mouse', 2],
            ['inventory.quality.handle', '库存质量处理', 'button', 'inventory.balance', null, null, 'el-icon-mouse', 3],

            ['inventory.transaction.view', '查看库存流水', 'button', 'inventory.transaction', null, null, 'el-icon-mouse', 1],
            ['inventory.transaction.export', '导出库存流水', 'button', 'inventory.transaction', null, null, 'el-icon-mouse', 2],

            ['inventory.adjustment.view', '查看手工调整', 'button', 'inventory.adjustment', null, null, 'el-icon-mouse', 1],
            ['inventory.adjustment.create', '新建盘盈盘亏调整', 'button', 'inventory.adjustment', null, null, 'el-icon-mouse', 2],
            ['inventory.adjustment.confirm', '确认调整过账', 'button', 'inventory.adjustment', null, null, 'el-icon-mouse', 3],
            ['inventory.adjustment.delete', '删除调整草稿', 'button', 'inventory.adjustment', null, null, 'el-icon-delete', 4],
            ['inventory.physical.manage', '实物材料调拨及报废', 'button', 'inventory.adjustment', null, null, 'el-icon-sort', 5],
            ['inventory.stocktake.view', '查看盘点单', 'button', 'inventory.stocktake', null, null, 'el-icon-mouse', 1],
            ['inventory.stocktake.create', '新建盘点并录入实盘', 'button', 'inventory.stocktake', null, null, 'el-icon-mouse', 2],
            ['inventory.stocktake.complete', '完成盘点（差异过账）', 'button', 'inventory.stocktake', null, null, 'el-icon-mouse', 3],
            ['inventory.stocktake.cancel', '取消盘点', 'button', 'inventory.stocktake', null, null, 'el-icon-mouse', 4],
            ['inventory.transfer.view', '查看调拨单', 'button', 'inventory.transfer', null, null, 'el-icon-mouse', 1],
            ['inventory.transfer.create', '新建/编辑调拨单', 'button', 'inventory.transfer', null, null, 'el-icon-mouse', 2],
            ['inventory.transfer.post', '调拨过账', 'button', 'inventory.transfer', null, null, 'el-icon-mouse', 3],
            ['inventory.transfer.delete', '删除调拨草稿', 'button', 'inventory.transfer', null, null, 'el-icon-delete', 4],
            ['inventory.alert.view', '查看库存预警', 'button', 'inventory.alert', null, null, 'el-icon-mouse', 1],
            ['inventory.alert.configure', '配置库存预警', 'button', 'inventory.alert', null, null, 'el-icon-mouse', 2],
            ['inventory.alert.create_request', '从预警生成采购需求', 'button', 'inventory.alert', null, null, 'el-icon-mouse', 3],
            ['production.material_return.approve', '审核生产退料', 'button', 'inventory.material_return', null, null, 'el-icon-mouse', 1],
            ['production.material_delivery.manage', '配料发料', 'button', 'inventory.material_delivery', null, null, 'el-icon-mouse', 1],

            // 4. BOM管理 二级菜单
            ['bom.manage', 'BOM管理', 'menu', 'bom', '/bom/boms', 'BomList', 'el-icon-connection', 401],
            ['bom.expand', 'BOM展开', 'menu', 'bom', '/bom/expand', 'BomExpand', 'el-icon-share', 402],

            // BOM管理 按钮
            ['bom.manage.view', '查看BOM详情', 'button', 'bom.manage', null, null, 'el-icon-mouse', 1],
            ['bom.manage.create', '新增BOM', 'button', 'bom.manage', null, null, 'el-icon-mouse', 2],
            ['bom.manage.edit', '编辑BOM', 'button', 'bom.manage', null, null, 'el-icon-mouse', 3],
            ['bom.manage.delete', '删除恢复BOM', 'button', 'bom.manage', null, null, 'el-icon-mouse', 4],
            ['bom.manage.toggle_status', '启用/停用BOM', 'button', 'bom.manage', null, null, 'el-icon-mouse', 5],
            ['master.bom.performance.view', '查看BOM提成', 'button', 'bom.manage', null, null, 'el-icon-mouse', 6],
            ['master.bom.performance.edit', '编辑BOM提成', 'button', 'bom.manage', null, null, 'el-icon-mouse', 7],

            ['bom.expand.calculate', '执行展开计算', 'button', 'bom.expand', null, null, 'el-icon-mouse', 1],
            ['bom.expand.export', '导出BOM展开表', 'button', 'bom.expand', null, null, 'el-icon-mouse', 2],

            // 5. 销售管理 二级菜单
            ['crm.workbench', '销售工作台', 'menu', 'sales', '/sales/workbench', 'CrmWorkbench', 'el-icon-s-home', 501],
            ['crm.dashboard', '经营看板', 'menu', 'sales', '/sales/crm-dashboard', 'CrmDashboard', 'el-icon-data-analysis', 502],
            ...($includeCrmSettings ? [self::CRM_SETTINGS, ...self::CRM_SETTINGS_BUTTONS] : []),
            ['crm.lead', '线索中心', 'menu', 'sales', '/sales/leads', 'CrmLeadList', 'el-icon-connection', 503],
            ['crm.opportunity', '商机中心', 'menu', 'sales', '/sales/opportunities', 'CrmOpportunityList', 'el-icon-trophy', 504],
            ['sales.customer', '客户管理', 'menu', 'sales', '/sales/customers', 'SalesCustomerList', 'el-icon-user', 505],
            ['crm.team', '团队管理', 'menu', 'sales', '/sales/crm-team', 'CrmTeam', 'el-icon-s-custom', 506],
            ['sales.order', '销售订单', 'menu', 'sales', '/sales/orders', 'SalesOrderList', 'el-icon-s-order', 507],
            ['sales.shipment', '销售发货单', 'menu', 'sales', '/sales/shipments', 'SalesShipmentBoard', 'el-icon-truck', 508],
            ['sales.return', '销售退货', 'menu', 'sales', '/sales/returns', 'ReturnList', 'el-icon-refresh-left', 509],
            ['sales.aftersales', '售后单', 'menu', 'sales', '/sales/aftersales', 'AftersalesList', 'el-icon-service', 510],

            // 销售管理 按钮
            ['crm.workbench.view', '查看销售工作台', 'button', 'crm.workbench', null, null, 'el-icon-view', 1],
            ['crm.dashboard.view', '查看经营看板', 'button', 'crm.dashboard', null, null, 'el-icon-view', 1],
            ['sales.customer.view', '查看客户', 'button', 'sales.customer', null, null, 'el-icon-mouse', 1],
            ['sales.customer.create', '新增客户', 'button', 'sales.customer', null, null, 'el-icon-mouse', 2],
            ['sales.customer.edit', '编辑客户', 'button', 'sales.customer', null, null, 'el-icon-mouse', 3],
            ['sales.customer.export', '导出客户清单', 'button', 'sales.customer', null, null, 'el-icon-mouse', 4],
            ['sales.customer.delete', '删除未引用客户', 'button', 'sales.customer', null, null, 'el-icon-delete', 5],
            ['sales.customer.view_all', '查看全部客户', 'button', 'sales.customer', null, null, 'el-icon-view', 6],
            ['sales.customer.transfer', '转交客户负责销售', 'button', 'sales.customer', null, null, 'el-icon-sort', 7],
            ['sales.customer.identity', '绑定/核实平台身份', 'button', 'sales.customer', null, null, 'el-icon-connection', 8],
            ['sales.customer.collaborate', '管理客户协作', 'button', 'sales.customer', null, null, 'el-icon-share', 9],
            ['sales.customer.verify', '处理待核实', 'button', 'crm.lead', null, null, 'el-icon-check', 14],
            ['crm.lead.view', '查看线索', 'button', 'crm.lead', null, null, 'el-icon-view', 1],
            ['crm.lead.create', '录入线索', 'button', 'crm.lead', null, null, 'el-icon-plus', 2],
            ['crm.lead.edit', '编辑线索', 'button', 'crm.lead', null, null, 'el-icon-edit', 3],
            ['crm.lead.assign', '分配线索', 'button', 'crm.lead', null, null, 'el-icon-user', 4],
            ['crm.lead.accept', '接收线索', 'button', 'crm.lead', null, null, 'el-icon-check', 5],
            ['crm.lead.return', '退回线索', 'button', 'crm.lead', null, null, 'el-icon-back', 6],
            ['crm.lead.transfer', '转交线索', 'button', 'crm.lead', null, null, 'el-icon-sort', 7],
            ['crm.lead.recycle', '回收到公海', 'button', 'crm.lead', null, null, 'el-icon-refresh-left', 8],
            ['crm.lead.claim', '领取公海线索', 'button', 'crm.lead', null, null, 'el-icon-download', 9],
            ['crm.lead.follow', '记录跟进', 'button', 'crm.lead', null, null, 'el-icon-chat-line-round', 10],
            ['crm.lead.confirm', '有效线索', 'button', 'crm.lead', null, null, 'el-icon-check', 11],
            ['crm.lead.invalidate', '标记无效线索', 'button', 'crm.lead', null, null, 'el-icon-remove-outline', 12],
            ['crm.lead.pool', '调整客户池', 'button', 'crm.lead', null, null, 'el-icon-collection-tag', 13],
            ['crm.followup.edit', '修改跟进记录', 'button', 'crm.lead', null, null, 'el-icon-edit-outline', 15],
            ['crm.lead.release', '释放本人线索到公海', 'button', 'crm.lead', null, null, 'el-icon-box', 16],
            ['crm.team.view', '查看销售团队', 'button', 'crm.team', null, null, 'el-icon-view', 1],
            ['crm.team.capability', '维护销售能力', 'button', 'crm.team', null, null, 'el-icon-collection-tag', 2],
            ['crm.team.grant', '维护CRM分配授权', 'button', 'crm.team', null, null, 'el-icon-key', 3],
            ['crm.opportunity.view', '查看商机', 'button', 'crm.opportunity', null, null, 'el-icon-view', 1],
            ['crm.opportunity.create', '新增及转入商机', 'button', 'crm.opportunity', null, null, 'el-icon-plus', 2],
            ['crm.opportunity.edit', '编辑商机', 'button', 'crm.opportunity', null, null, 'el-icon-edit', 3],
            ['crm.opportunity.stage', '推进及退回阶段', 'button', 'crm.opportunity', null, null, 'el-icon-sort', 4],
            ['crm.opportunity.lose', '登记丢单', 'button', 'crm.opportunity', null, null, 'el-icon-remove-outline', 5],
            ['crm.opportunity.follow', '记录商机跟进', 'button', 'crm.opportunity', null, null, 'el-icon-chat-line-round', 6],
            ['crm.opportunity.file', '维护方案与报价版本', 'button', 'crm.opportunity', null, null, 'el-icon-document', 7],
            ['crm.opportunity.order', '从商机创建订单', 'button', 'crm.opportunity', null, null, 'el-icon-s-order', 8],

            ['production.work_order.view', '查看工单', 'button', 'production.work_order', null, null, 'el-icon-mouse', 1],
            ['production.work_order.create', '创建工单', 'button', 'production.work_order', null, null, 'el-icon-mouse', 2],
            ['production.work_order.edit', '编辑工单', 'button', 'production.work_order', null, null, 'el-icon-mouse', 3],
            ['production.work_order.cancel', '取消工单', 'button', 'production.work_order', null, null, 'el-icon-mouse', 5],
            ['production.work_order.publish', '下达工单', 'button', 'production.work_order', null, null, 'el-icon-mouse', 7],
            ['production.task.view', '查看生产任务', 'button', 'production.work_order', null, null, 'el-icon-mouse', 21],
            ['production.task.collaborate', '生产任务协同', 'button', 'production.work_order', null, null, 'el-icon-mouse', 26],
            ['production.task.execute', '生产报工', 'button', 'production.board', null, null, 'el-icon-mouse', 1],
            ['production.task.assign', '派工', 'button', 'production.board', null, null, 'el-icon-mouse', 2],
            ['production.scrap.approve', '确认报废', 'button', 'production.board', null, null, 'el-icon-mouse', 3],
            ['production.receipt.execute', '成品入库', 'button', 'production.board', null, null, 'el-icon-mouse', 4],
            ['production.material_return.request', '申请生产退料', 'button', 'production.board', null, null, 'el-icon-mouse', 5],
            ['production.tech.manage', '上传图纸和定制 BOM', 'button', 'production.tech', null, null, 'el-icon-mouse', 1],
            ['production.performance_stats.adjust', '调整与结算订单提成分摊', 'button', 'production.performance_stats', null, null, 'el-icon-edit', 1],
            ['production.performance.manage', '维护提成模板', 'button', 'production.performance', null, null, 'el-icon-setting', 2],
            ['production.performance.view', '查看提成模板', 'button', 'production.performance', null, null, 'el-icon-view', 1],
            ['production.performance.edit', '编辑提成模板', 'button', 'production.performance', null, null, 'el-icon-edit', 3],
            ['production.serial.view', '查看序列号追溯', 'button', 'production.serial', null, null, 'el-icon-mouse', 1],
            ['production.serial.assign', '指定/调整部件编号', 'button', 'production.serial', null, null, 'el-icon-mouse', 2],
            ['production.operation.view', '查看工序', 'button', 'production.operation', null, null, 'el-icon-mouse', 1],
            ['production.operation.create', '新增工序', 'button', 'production.operation', null, null, 'el-icon-mouse', 2],
            ['production.operation.edit', '编辑工序', 'button', 'production.operation', null, null, 'el-icon-mouse', 3],
            ['production.operation.toggle', '启停工序', 'button', 'production.operation', null, null, 'el-icon-mouse', 4],
            ['production.operation.delete', '删除未引用停用工序', 'button', 'production.operation', null, null, 'el-icon-delete', 5],
            ['production.routing.view', '查看工艺路线', 'button', 'production.routing', null, null, 'el-icon-mouse', 1],
            ['production.routing.create', '新增工艺路线', 'button', 'production.routing', null, null, 'el-icon-mouse', 2],
            ['production.routing.edit', '编辑工艺路线', 'button', 'production.routing', null, null, 'el-icon-mouse', 3],
            ['production.routing.activate', '生效工艺路线', 'button', 'production.routing', null, null, 'el-icon-mouse', 4],
            ['production.routing.default', '设置默认工艺路线', 'button', 'production.routing', null, null, 'el-icon-mouse', 5],
            ['production.routing.delete', '删除工艺路线草稿', 'button', 'production.routing', null, null, 'el-icon-delete', 6],

            ['sales_order.view', '销售订单查看', 'button', 'sales.order', null, null, 'el-icon-mouse', 1],
            ['sales_order.amount.view', '查看销售与回款金额', 'button', 'sales.order', null, null, 'el-icon-view', 11],
            ['sales_order.invoice_request', '申请给客户开票', 'button', 'sales.order', null, null, 'el-icon-tickets', 13],
            ['sales_order.priority', '调整订单优先级', 'button', 'sales.order', null, null, 'el-icon-sort', 82],
            ['sales_order.funding_policy.manage', '维护销售付款策略', 'button', 'sales.order', null, null, 'el-icon-setting', 12],
            ['sales_order.create', '销售订单新建', 'button', 'sales.order', null, null, 'el-icon-mouse', 2],
            ['sales_order.edit_draft', '销售订单编辑', 'button', 'sales.order', null, null, 'el-icon-mouse', 3],
            ['sales_order.delete_draft', '销售订单删除', 'button', 'sales.order', null, null, 'el-icon-mouse', 4],
            ['sales_order.submit_confirmation', '销售订单确认（检查并正式确认）', 'button', 'sales.order', null, null, 'el-icon-mouse', 5],
            ['sales_order.formal_confirm', '销售订单正式确认（已并入“销售订单确认”，仅兼容旧角色）', 'button', 'sales.order', null, null, 'el-icon-mouse', 6],
            ['sales_order.production_confirm', '销售订单生产确认', 'button', 'sales.order', null, null, 'el-icon-mouse', 7],
            ['sales_order.inventory_lock', '销售订单锁库存', 'button', 'sales.order', null, null, 'el-icon-mouse', 71],
            ['sales_order.cancel', '销售订单取消', 'button', 'sales.order', null, null, 'el-icon-mouse', 8],
            ['sales_order.short_close', '销售订单短交关闭', 'button', 'sales.order', null, null, 'el-icon-mouse', 81],
            ['sales_order.change', '销售订单变更', 'button', 'sales.order', null, null, 'el-icon-mouse', 9],
            ['sales_order.change.submit', '提交销售订单变更审核', 'button', 'sales.order', null, null, 'el-icon-mouse', 91],
            ['sales_order.change.approve_business', '审核销售订单业务变更', 'button', 'sales.order', null, null, 'el-icon-mouse', 92],
            ['sales_order.change.approve_finance', '审核销售订单财务变更', 'button', 'sales.order', null, null, 'el-icon-mouse', 93],
            ['sales_order.change.approve_fulfillment', '审核销售订单履约变更', 'button', 'sales.order', null, null, 'el-icon-mouse', 94],
            ['sales_order.upload_attachment', '销售订单附件上传', 'button', 'sales.order', null, null, 'el-icon-mouse', 10],
            ['sales_order.view_attachment', '查看销售订单附件', 'button', 'sales.order', null, null, 'el-icon-view', 101],
            ['sales_order.delete_attachment', '删除销售订单附件', 'button', 'sales.order', null, null, 'el-icon-delete', 102],
            ['sales_order.shipment.view', '查看销售发货单', 'button', 'sales.order', null, null, 'el-icon-mouse', 11],
            ['sales_order.shipment.create', '创建销售发货单', 'button', 'sales.order', null, null, 'el-icon-mouse', 12],
            ['sales_order.shipment.confirm', '确认发货安排', 'button', 'sales.order', null, null, 'el-icon-mouse', 13],
            ['sales_order.shipment.post', '销售出库过账', 'button', 'sales.order', null, null, 'el-icon-mouse', 14],
            ['sales_order.shipment.dispatch', '销售发货', 'button', 'sales.order', null, null, 'el-icon-mouse', 15],
            ['sales_order.shipment.cancel', '取消销售发货单', 'button', 'sales.order', null, null, 'el-icon-mouse', 16],
            ['sales_order.shipment.delete_draft', '删除销售发货草稿', 'button', 'sales.order', null, null, 'el-icon-delete', 17],
            ['sales_order.shipment.packing.view', '查看发货包装', 'button', 'sales.shipment', null, null, 'el-icon-view', 18],
            ['sales_order.shipment.packing.configure', '配置包装方案及内容', 'button', 'sales.shipment', null, null, 'el-icon-setting', 19],
            ['sales_order.shipment.packing.execute', '执行发货包装工序', 'button', 'sales.shipment', null, null, 'el-icon-mouse', 20],
            ['sales_order.shipment.packing.quality', '检验发货包装', 'button', 'sales.shipment', null, null, 'el-icon-check', 21],

            ['sales_return.view', '查看销售退货', 'button', 'sales.return', null, null, 'el-icon-mouse', 1],
            ['sales_return.create', '新建销售退货', 'button', 'sales.return', null, null, 'el-icon-mouse', 2],
            ['sales_return.confirm', '确认销售退货', 'button', 'sales.return', null, null, 'el-icon-mouse', 3],
            ['sales_return.receive', '销售退货收货', 'button', 'sales.return', null, null, 'el-icon-mouse', 4],
            ['sales_return.post', '销售退货入库过账', 'button', 'sales.return', null, null, 'el-icon-mouse', 5],
            ['sales_return.cancel', '取消销售退货', 'button', 'sales.return', null, null, 'el-icon-mouse', 6],
            ['sales_return.delete', '删除销售退货草稿', 'button', 'sales.return', null, null, 'el-icon-delete', 7],
            ['sales_return.close', '关闭销售退货', 'button', 'sales.return', null, null, 'el-icon-circle-close', 8],

            ['aftersales.view', '查看售后单', 'button', 'sales.aftersales', null, null, 'el-icon-mouse', 1],
            ['aftersales.create', '新建售后单', 'button', 'sales.aftersales', null, null, 'el-icon-mouse', 2],
            ['aftersales.handle', '处理售后单', 'button', 'sales.aftersales', null, null, 'el-icon-mouse', 3],
            ['aftersales.close', '关闭售后单', 'button', 'sales.aftersales', null, null, 'el-icon-mouse', 4],

            // 6. 财务管理 二级菜单
            ['finance.receipt', '收款管理', 'menu', 'finance', '/finance/receipts', 'FinanceCashList', 'el-icon-money', 601],
            ['finance.payment', '付款管理', 'menu', 'finance', '/finance/payments', 'FinanceCashList', 'el-icon-wallet', 602],
            ['finance.payment_request', '付款申请', 'menu', 'finance', '/finance/payment-requests', 'FinancePaymentRequestList', 'el-icon-bank-card', 602],
            ['finance.payable', '应付管理', 'menu', 'finance', '/finance/payables', 'FinancePayableList', 'el-icon-tickets', 603],
            ['finance.invoice', '发票管理', 'menu', 'finance', '/finance/invoices', 'FinanceInvoiceList', 'el-icon-document-copy', 604],
            ['finance.supplier-ledger', '供应商往来', 'menu', 'finance', '/finance/supplier-ledgers', 'FinanceSupplierLedgerList', 'el-icon-office-building', 605],
            ['finance.allocation', '往来核销', 'menu', 'finance', '/finance/allocations', 'FinanceAllocationList', 'el-icon-connection', 606],
            ['finance.account', '资金账户', 'menu', 'finance', '/finance/accounts', 'FinanceAccountList', 'el-icon-bank-card', 607],
            ['finance.transfer', '资金转账 / 换汇', 'menu', 'finance', '/finance/transfers', 'FinanceTransferList', 'el-icon-sort', 608],
            ['finance.account_valuation', '资金账户估值', 'menu', 'finance', '/finance/account-valuations', 'FinanceAccountValuation', 'el-icon-pie-chart', 609],
            ['finance.statistics', '财务统计', 'menu', 'finance', '/finance/statistics', 'FinanceDashboard', 'el-icon-data-analysis', 610],
            ['finance.funding_policy', '付款条件', 'menu', 'finance', '/finance/funding-policies', 'FinanceFundingPolicyList', 'el-icon-document-checked', 611],

            // 财务管理 按钮
            // 收付款列表、核销、财务统计等资金数据的统一查看权限（前后端已普遍校验，此前未登记导致只有超级管理员可用）。
            ['finance.view', '查看财务资金数据', 'button', 'finance', null, null, 'el-icon-view', 0],
            ['finance.receipt.view', '查看收款单', 'button', 'finance.receipt', null, null, 'el-icon-mouse', 1],
            ['finance.receipt.create', '新增收款单', 'button', 'finance.receipt', null, null, 'el-icon-mouse', 2],
            ['finance.receipt.confirm', '确认收款入账', 'button', 'finance.receipt', null, null, 'el-icon-mouse', 3],
            ['finance.receipt.void', '作废收款单', 'button', 'finance.receipt', null, null, 'el-icon-mouse', 4],
            ['finance.receipt.delete_draft', '删除收款草稿', 'button', 'finance.receipt', null, null, 'el-icon-delete', 5],

            ['finance.payment.view', '查看付款单', 'button', 'finance.payment', null, null, 'el-icon-mouse', 1],
            ['finance.payment.create', '新增付款单', 'button', 'finance.payment', null, null, 'el-icon-mouse', 2],
            ['finance.payment.confirm', '确认付款出账', 'button', 'finance.payment', null, null, 'el-icon-mouse', 3],
            ['finance.payment.void', '作废付款单', 'button', 'finance.payment', null, null, 'el-icon-mouse', 4],
            ['finance.payment.delete_draft', '删除付款草稿', 'button', 'finance.payment', null, null, 'el-icon-delete', 5],

            ['finance.payment_request.view', '查看付款申请', 'button', 'finance.payment_request', null, null, 'el-icon-view', 1],
            ['finance.payment_request.create', '发起付款申请', 'button', 'finance.payment_request', null, null, 'el-icon-plus', 2],
            ['finance.payment_request.pay', '确认付款、退回更新及驳回', 'button', 'finance.payment_request', null, null, 'el-icon-wallet', 3],
            ['finance.payment_request.invoice', '修改发票归属及登记收票', 'button', 'finance.payment_request', null, null, 'el-icon-tickets', 4],
            ['finance.payment_request.refund', '登记退款及差额退回', 'button', 'finance.payment_request', null, null, 'el-icon-refresh-left', 5],
            ['finance.payment_request.dingtalk_sync', '配置及同步钉钉报销', 'button', 'finance.payment_request', null, null, 'el-icon-refresh', 6],
            ['finance.payment_request.phone_book', '维护充值号码簿', 'button', 'finance.payment_request', null, null, 'el-icon-phone-outline', 7],

            ['finance.payable.view', '查看应付账款', 'button', 'finance.payable', null, null, 'el-icon-mouse', 1],
            ['finance.payable.export', '导出应付对账', 'button', 'finance.payable', null, null, 'el-icon-mouse', 2],

            ['finance.supplier-ledger.view', '查看供应商往来', 'button', 'finance.supplier-ledger', null, null, 'el-icon-mouse', 1],
            ['finance.supplier-ledger.export', '导出供应商往来台账', 'button', 'finance.supplier-ledger', null, null, 'el-icon-mouse', 2],

            ['finance.invoice_request', '开票申请（给客户开销项发票）', 'button', 'finance.invoice', null, null, 'el-icon-tickets', 9],
            ['finance.invoice_request.view', '查看开票申请', 'button', 'finance.invoice_request', null, null, 'el-icon-view', 1],
            ['finance.invoice_request.handle', '开票登记 / 驳回开票申请', 'button', 'finance.invoice_request', null, null, 'el-icon-edit', 2],
            ['finance.invoice.view', '查看发票详情', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 1],
            ['finance.invoice.create', '登记进项发票', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 2],
            ['finance.invoice.edit_draft', '编辑发票草稿', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 3],
            ['finance.invoice.match', '发票匹配', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 4],
            ['finance.invoice.confirm', '确认发票匹配', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 5],
            ['finance.invoice.reverse_match', '撤销发票匹配', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 6],
            ['finance.invoice.red', '开具红字发票', 'button', 'finance.invoice', null, null, 'el-icon-mouse', 7],
            ['finance.invoice.delete_draft', '删除发票草稿', 'button', 'finance.invoice', null, null, 'el-icon-delete', 8],

            ['finance.allocation.view', '查看往来核销', 'button', 'finance.allocation', null, null, 'el-icon-mouse', 1],
            ['finance.allocation.create', '创建资金核销', 'button', 'finance.allocation', null, null, 'el-icon-mouse', 2],
            ['finance.allocation.reverse', '撤销核销', 'button', 'finance.allocation', null, null, 'el-icon-mouse', 3],

            ['finance.account.view', '查看资金账户', 'button', 'finance.account', null, null, 'el-icon-mouse', 1],
            ['finance.account.manage', '维护资金账户', 'button', 'finance.account', null, null, 'el-icon-mouse', 2],
            ['finance.payment_method.view', '查看付款方式主数据', 'button', 'finance.account', null, null, 'el-icon-view', 3],
            ['finance.payment_method.manage', '维护付款方式主数据', 'button', 'finance.account', null, null, 'el-icon-edit', 4],
            ['finance.account.valuation', '查看账户估值与流水', 'button', 'finance.account_valuation', null, null, 'el-icon-mouse', 1],

            ['finance.exchange-rate.view', '查看估值汇率历史', 'button', 'finance.account_valuation', null, null, 'el-icon-mouse', 2],
            ['finance.exchange-rate.create', '新增/停用估值汇率', 'button', 'finance.account_valuation', null, null, 'el-icon-mouse', 3],

            ['finance.transfer.view', '查看资金转账 / 换汇', 'button', 'finance.transfer', null, null, 'el-icon-mouse', 1],
            ['finance.transfer.create', '新建资金转账 / 换汇', 'button', 'finance.transfer', null, null, 'el-icon-mouse', 2],
            ['finance.transfer.confirm', '确认资金转账 / 换汇', 'button', 'finance.transfer', null, null, 'el-icon-mouse', 3],
            ['finance.transfer.delete_draft', '删除资金转账 / 换汇草稿', 'button', 'finance.transfer', null, null, 'el-icon-delete', 4],

            // 7. 审核中心：业务审核动作统一从独立工作台执行
            ['approval.todo', '审核工作台', 'menu', 'approval', '/approvals/tasks', 'ApprovalWorkbench', 'el-icon-circle-check', 701],
            ['approval.flow', '流程配置', 'menu', 'approval', '/approvals/flows', 'ApprovalFlowList', 'el-icon-connection', 704],
            ['approval.task.view', '查看审核任务', 'button', 'approval.todo', null, null, 'el-icon-mouse', 1],
            ['approval.task.decide', '处理审核任务', 'button', 'approval.todo', null, null, 'el-icon-mouse', 2],
            ['approval.task.batch_decide', '批量处理审核任务', 'button', 'approval.todo', null, null, 'el-icon-mouse', 3],
            ['approval.processed', '查看我的已处理', 'button', 'approval.todo', null, null, 'el-icon-mouse', 10],
            ['approval.all', '查看全部审核', 'button', 'approval.todo', null, null, 'el-icon-mouse', 11],
            ['approval.flow.view', '查看审核流程', 'button', 'approval.flow', null, null, 'el-icon-mouse', 1],
            ['approval.flow.edit', '编辑审核流程', 'button', 'approval.flow', null, null, 'el-icon-mouse', 2],
            ['approval.flow.publish', '发布审核流程', 'button', 'approval.flow', null, null, 'el-icon-mouse', 3],
            ['approval.flow.toggle', '启用/停用审核流程', 'button', 'approval.flow', null, null, 'el-icon-mouse', 4],
            ['approval.flow.delete', '删除未发布审核流程', 'button', 'approval.flow', null, null, 'el-icon-delete', 5],

            // 8. 系统管理 二级菜单
            ['system.department', '部门管理', 'menu', 'system', '/system/departments', 'SystemDepartmentManagement', 'el-icon-office-building', 901],
            ['system.business_staff', '业务员档案', 'menu', 'system', '/system/business-staff', 'SystemBusinessStaff', 'el-icon-s-custom', 902],
            ['system.admin', '管理员管理', 'menu', 'system', '/system/admins', 'SystemAdminManagement', 'el-icon-user', 903],
            ['system.role', '角色权限', 'menu', 'system', '/system/roles', 'SystemRolePermission', 'el-icon-user-solid', 904],
            ['system.menu', '菜单管理', 'menu', 'system', '/system/menus', 'SystemMenuManagement', 'el-icon-menu', 905],
            ['system.document_number_rule', '编号规则', 'menu', 'system', '/system/document-number-rules', 'DocumentNumberRuleList', 'el-icon-postcard', 906],
            ['system.third_party_service', '系统配置', 'menu', 'system', '/system/third-party-services', 'SystemThirdPartyServices', 'el-icon-connection', 907],
            ['system.storage_files', '业务文件与图纸管理', 'menu', 'system', '/system/storage-files', 'SystemStorageFiles', 'el-icon-folder-opened', 908],

            // 系统管理 按钮
            ['system.admin.view', '查看管理员列表', 'button', 'system.admin', null, null, 'el-icon-mouse', 1],
            ['system.admin.create', '新增管理员账号', 'button', 'system.admin', null, null, 'el-icon-mouse', 2],
            ['system.admin.edit', '编辑/分配角色权限', 'button', 'system.admin', null, null, 'el-icon-mouse', 3],
            ['system.admin.toggle_status', '启用/停用管理员', 'button', 'system.admin', null, null, 'el-icon-mouse', 4],
            ['system.admin.delete', '删除管理员账号', 'button', 'system.admin', null, null, 'el-icon-delete', 5],

            ['system.role.view', '查看角色权限', 'button', 'system.role', null, null, 'el-icon-mouse', 1],
            ['system.role.create', '新增角色', 'button', 'system.role', null, null, 'el-icon-mouse', 2],
            ['system.role.save_permissions', '保存角色权限与数据范围', 'button', 'system.role', null, null, 'el-icon-mouse', 3],
            ['system.role.delete', '删除自定义角色', 'button', 'system.role', null, null, 'el-icon-delete', 4],

            ['system.menu.view', '查看菜单与按钮树', 'button', 'system.menu', null, null, 'el-icon-mouse', 1],
            ['system.menu.save', '新增/编辑菜单权限节点', 'button', 'system.menu', null, null, 'el-icon-mouse', 2],
            ['system.menu.delete', '删除权限节点', 'button', 'system.menu', null, null, 'el-icon-mouse', 3],

            ['system.department.view', '查看部门架构', 'button', 'system.department', null, null, 'el-icon-mouse', 1],
            ['system.department.save', '新增/编辑部门', 'button', 'system.department', null, null, 'el-icon-mouse', 2],
            ['system.department.set_principal', '设置部门负责人', 'button', 'system.department', null, null, 'el-icon-mouse', 3],
            ['system.department.delete', '删除未引用部门', 'button', 'system.department', null, null, 'el-icon-delete', 4],

            ['system.business_staff.view', '查看业务员档案', 'button', 'system.business_staff', null, null, 'el-icon-mouse', 1],
            ['system.business_staff.save', '新增/编辑业务员档案', 'button', 'system.business_staff', null, null, 'el-icon-mouse', 2],
            ['system.business_staff.delete', '删除业务员档案', 'button', 'system.business_staff', null, null, 'el-icon-delete', 3],

            ['document_number_rule.view', '查看编号规则', 'button', 'system.document_number_rule', null, null, 'el-icon-mouse', 1],
            ['document_number_rule.edit', '编辑编号规则', 'button', 'system.document_number_rule', null, null, 'el-icon-mouse', 2],
            ['document_number_rule.delete', '删除未使用编号规则', 'button', 'system.document_number_rule', null, null, 'el-icon-delete', 3],

            ['system.third_party_service.view', '查看系统配置', 'button', 'system.third_party_service', null, null, 'el-icon-view', 1],
            ['system.third_party_service.manage', '编辑系统配置', 'button', 'system.third_party_service', null, null, 'el-icon-setting', 2],
            ['system.storage_files.view', '查看业务文件与图纸', 'button', 'system.storage_files', null, null, 'el-icon-view', 1],
            ['system.storage_files.manage', '清理业务文件与图纸', 'button', 'system.storage_files', null, null, 'el-icon-delete', 2],
        ];
    }

    private const DEFAULT_MENU_GROUPS = [
        // 生产管理
        'production.order_confirm' => self::PRODUCTION_ORDER_CONFIRM_GROUP,
        'production.work_order' => '工单与车间执行',
        'production.board' => '工单与车间执行',
        'production.serial' => '工单与车间执行',
        'production.tech' => '技术与绩效统计',
        'production.drawing_stats' => '技术与绩效统计',
        'production.performance_stats' => '技术与绩效统计',
        'production.operation' => '生产基础配置',
        'production.routing' => '生产基础配置',
        'production.performance' => '生产基础配置',
        // 主数据中心
        'master.product' => '商品与物料体系',
        'master.sku' => '商品与物料体系',
        'master.item' => '商品与物料体系',
        'master.sku_item_relation' => '商品与物料体系',
        'master.supplier' => '往来与基础档案',
        'master.warehouse_location' => '往来与基础档案',
        'master.base_archive' => '往来与基础档案',
        'master.import' => '往来与基础档案',
        // 采购管理
        'purchase.production_shortage' => '需求与采购计划',
        'purchase.request' => '需求与采购计划',
        'purchase.plan' => '需求与采购计划',
        'purchase.order' => '订单与到货退货',
        'purchase.receipt' => '订单与到货退货',
        'purchase.return' => '订单与到货退货',
        // 库存管理
        'inventory.posting' => '出入库与生产供料',
        'inventory.inbound.confirm' => '出入库与生产供料',
        'inventory.material_delivery' => '出入库与生产供料',
        'inventory.material_return' => '出入库与生产供料',
        'inventory.balance' => '库存查询与预警',
        'inventory.transaction' => '库存查询与预警',
        'inventory.alert' => '库存查询与预警',
        'inventory.stocktake' => '盘点调拨与调整',
        'inventory.transfer' => '盘点调拨与调整',
        'inventory.adjustment' => '盘点调拨与调整',
        // 销售管理
        'crm.workbench' => '工作台与看板',
        'crm.dashboard' => '工作台与看板',
        'crm.settings' => self::CRM_SETTINGS_GROUP,
        'crm.lead' => '客户与商机 (CRM)',
        'crm.opportunity' => '客户与商机 (CRM)',
        'sales.customer' => '客户与商机 (CRM)',
        'crm.team' => '客户与商机 (CRM)',
        'sales.order' => '订单与履约交付',
        'sales.shipment' => '订单与履约交付',
        'sales.return' => '订单与履约交付',
        'sales.aftersales' => '订单与履约交付',
        // 财务管理
        'finance.receipt' => '收付款与往来结算',
        'finance.payment' => '收付款与往来结算',
        'finance.payment_request' => '收付款与往来结算',
        'finance.payable' => '收付款与往来结算',
        'finance.invoice' => '收付款与往来结算',
        'finance.account' => '资金账户与换汇',
        'finance.transfer' => '资金账户与换汇',
        'finance.account_valuation' => '资金账户与换汇',
        'finance.statistics' => '财务统计与规则',
        'finance.funding_policy' => '财务统计与规则',
        // 审核中心
        'approval.todo' => '待办与审批',
        'approval.flow' => '流程与表单配置',
        // 系统管理
        'system.department' => '组织与账号权限',
        'system.business_staff' => '组织与账号权限',
        'system.admin' => '组织与账号权限',
        'system.role' => '组织与账号权限',
        'system.menu' => '系统与菜单配置',
        'system.document_number_rule' => '系统与菜单配置',
        'system.third_party_service' => '系统与菜单配置',
        'system.storage_files' => '系统与菜单配置',
    ];

    /** 兼容分组列尚未部署的旧库。显式不分组的标记和管理员填写的分组都必须保留。 */
    private function ensureDefaultMenuGroups(): void
    {
        if (! Schema::hasTable('erp_rbac_permissions')) return;
        $column = Schema::hasColumn('erp_rbac_permissions', 'group_name') ? 'group_name' : 'remark';
        if ($column === 'remark' && ! Schema::hasColumn('erp_rbac_permissions', 'remark')) return;
        $empty = static fn ($q) => $q->whereNull($column)->orWhere($column, '');
        $missing = DB::table('erp_rbac_permissions')
            ->where('type', 'menu')
            ->whereIn('code', array_keys(self::DEFAULT_MENU_GROUPS))
            ->where($empty)
            ->get(['id', 'code']);
        foreach ($missing as $row) {
            $groupName = self::DEFAULT_MENU_GROUPS[$row->code] ?? null;
            if (! $groupName) {
                continue;
            }
            DB::table('erp_rbac_permissions')
                ->where('id', $row->id)
                ->where($empty)
                ->update([$column => $groupName]);
        }
    }

    /** @return array<int, string> 本次新建（$force 时为全部）的权限码 */
    private function seedPermissions(bool $force = false): array
    {
        // 强制刷新会将旧权限也标记为新增，年假按钮由独立事务负责首次授权。
        $permissions = array_filter($this->permissionDefinitions(includeCrmSettings: false),
            static fn ($definition) => !str_starts_with($definition[0], 'attendance.annual_leave.'));

        // Normal page reads must never reseed every permission.  The old
        // implementation updateOrInsert-ed the full tree on every RBAC page
        // request and consequently rebuilt the administrator's grants too.
        // Keep bootstrapping as an installation/upgrade safeguard only: once
        // every declared code exists, this method is a single lightweight
        // existence check and preserves changes made in menu management.
        $codes = array_values(array_unique(array_column($permissions, 0)));
        if (!$force && $this->hasSeededPermissions($codes)) {
            if (Schema::hasColumn('erp_rbac_permissions', 'is_system')) {
                DB::table('erp_rbac_permissions')->whereIn('code', $codes)->update(['is_system' => true]);
            }
            return [];
        }

        $existingCodes = $force
            ? []
            : DB::table('erp_rbac_permissions')->whereIn('code', $codes)->pluck('id', 'code')->all();

        // First pass: modules and menus
        foreach ($permissions as [$code, $name, $type, $parentCode, $path, $component, $icon, $sort]) {
            if ($type === 'menu') {
                if (!$force && array_key_exists($code, $existingCodes)) {
                    continue;
                }
                $parentId = $parentCode ? DB::table('erp_rbac_permissions')->where('code', $parentCode)->value('id') : null;
                $values = [
                    'parent_id' => $parentId,
                    'name' => $name,
                    'type' => $type,
                    'path' => $path,
                    'component' => $component,
                    'icon' => $icon,
                    'sort' => $sort,
                    'enabled' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ];
                if (Schema::hasColumn('erp_rbac_permissions', 'is_system')) $values['is_system'] = true;
                DB::table('erp_rbac_permissions')->updateOrInsert(
                    ['code' => $code],
                    $values
                );
            }
        }

        // Second pass: buttons
        foreach ($permissions as [$code, $name, $type, $parentCode, $path, $component, $icon, $sort]) {
            if ($type === 'button') {
                if (!$force && array_key_exists($code, $existingCodes)) {
                    continue;
                }
                $parentId = $parentCode ? DB::table('erp_rbac_permissions')->where('code', $parentCode)->value('id') : null;
                $values = [
                    'parent_id' => $parentId,
                    'name' => $name,
                    'type' => $type,
                    'path' => $path,
                    'component' => $component,
                    'icon' => $icon ?: 'el-icon-mouse',
                    'sort' => $sort,
                    'enabled' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ];
                if (Schema::hasColumn('erp_rbac_permissions', 'is_system')) $values['is_system'] = true;
                DB::table('erp_rbac_permissions')->updateOrInsert(
                    ['code' => $code],
                    $values
                );
            }
        }

        return array_values(array_diff($codes, array_keys($existingCodes)));
    }

    private function seedRoles(bool $force = false, array $newPermissionCodes = []): array
    {
        $roles = [
            ['admin', '系统管理员', 'all'],
            ['department_principal', '部门负责人', 'department'],
            ['sales_manager', '销售负责人', 'department'],
            ['sales_user', '销售人员', 'self'],
        ];

        $roles[] = ['production_manager', '生产管理员', 'all'];
        $roles[] = ['production_operator', '生产操作员', 'department'];
        $roles[] = ['warehouse_manager', '库管', 'all'];
        $existingCodes = DB::table('erp_rbac_roles')->whereIn('code', array_column($roles, 0))->pluck('code')->all();
        $missingCodes = array_values(array_diff(array_column($roles, 0), $existingCodes));
        $rebuildAdminPermissions = $force || in_array('admin', $missingCodes, true);

        foreach ($roles as [$code, $name, $scope]) {
            // Existing configuration belongs to role management. A page read or
            // newly added permission must not reset names, scopes or status.
            if (in_array($code, $existingCodes, true)) continue;
            $values = ['name' => $name, 'data_scope' => $scope, 'enabled' => true, 'updated_at' => now(), 'created_at' => now()];
            if (Schema::hasColumn('erp_rbac_roles', 'is_system')) $values['is_system'] = true;
            DB::table('erp_rbac_roles')->updateOrInsert(
                ['code' => $code],
                $values
            );
        }

        $adminRoleId = DB::table('erp_rbac_roles')->where('code', 'admin')->value('id');
        if ($adminRoleId && ($rebuildAdminPermissions || $newPermissionCodes)) {
            // 已有管理员仅补新增权限码，不能因版本升级恢复其已被撤销的旧授权。
            $permissionIds = DB::table('erp_rbac_permissions')->whereNotIn('code', [...self::EXPLICIT_GRANT_ONLY, 'inventory.inbound.confirm'])
                ->when(!$rebuildAdminPermissions, fn ($query) => $query->whereIn('code', $newPermissionCodes))->pluck('id')->all();
            $records = array_map(fn ($id) => [
                'role_id' => $adminRoleId,
                'permission_id' => $id,
            ], $permissionIds);
            DB::table('erp_rbac_role_permissions')->insertOrIgnore($records);
        }
        if ($force || $missingCodes) {
            // Initializing one newly added built-in role must not restore
            // permissions removed from other roles through local maintenance.
            $onlyCodes = $force ? null : $missingCodes;
            $this->ensureProductionRolePermissions($onlyCodes);
            $this->ensureSalesInventoryLockPermission($onlyCodes);
            $this->ensureSalesAttachmentPermissions($onlyCodes);
            if ($onlyCodes === null || in_array('warehouse_manager', $onlyCodes, true)) $this->ensureWarehouseRolePermissions(in_array('warehouse_manager', $missingCodes, true));
        }
        return $missingCodes ? DB::table('erp_rbac_roles')->whereIn('code', $missingCodes)->pluck('id')->all() : [];
    }

    private function ensureSalesAttachmentPermissions(?array $onlyCodes = null): void
    {
        $permissionIds = DB::table('erp_rbac_permissions')->whereIn('code', [
            'sales_order.upload_attachment', 'sales_order.view_attachment', 'sales_order.delete_attachment',
        ])->pluck('id', 'code');
        foreach (['admin', 'sales_manager', 'sales_user'] as $roleCode) {
            if ($onlyCodes !== null && ! in_array($roleCode, $onlyCodes, true)) continue;
            $roleId = DB::table('erp_rbac_roles')->where('code', $roleCode)->value('id');
            if (! $roleId) continue;
            foreach ($permissionIds as $permissionId) {
                DB::table('erp_rbac_role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    private function ensureSalesInventoryLockPermission(?array $onlyCodes = null): void
    {
        $permissionId = DB::table('erp_rbac_permissions')->where('code', 'sales_order.inventory_lock')->value('id');
        if (! $permissionId) return;
        foreach (['admin', 'sales_manager', 'sales_user'] as $roleCode) {
            if ($onlyCodes !== null && ! in_array($roleCode, $onlyCodes, true)) continue;
            $roleId = DB::table('erp_rbac_roles')->where('code', $roleCode)->value('id');
            if (! $roleId) continue;
            DB::table('erp_rbac_role_permissions')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    private function ensureProductionRolePermissions(?array $onlyCodes = null): void
    {
        // 确认按钮仍挂在销售树下，按精确码授予，避免连带开放销售菜单。
        $orderConfirm = ['production.order_confirm', 'sales_order.production_confirm'];
        $manager = [
            ...$orderConfirm,
            'production.work_order', 'production.base', 'production.operation', 'production.routing', 'production.performance',
            'production.performance_stats', 'production.serial', 'production.serial.view',
            'production.work_order.view', 'production.work_order.create', 'production.work_order.edit',
            'production.work_order.publish', 'production.work_order.cancel',
            'production.task.view', 'production.task.collaborate', 'production.performance.manage',
            'production.operation.view', 'production.operation.create', 'production.operation.edit', 'production.operation.toggle', 'production.operation.delete',
            'production.routing.view', 'production.routing.create', 'production.routing.edit', 'production.routing.activate', 'production.routing.default', 'production.routing.delete',
            'production.board', 'production.tech', 'production.task.execute', 'production.task.assign', 'production.scrap.approve',
            'production.receipt.execute', 'production.tech.manage', 'production.drawing_stats', 'production.material_return.request',
            'purchase.production_shortage', 'purchase.production_shortage.convert',
        ];
        // 指定/调整部件编号前期只授系统管理员，放开时再授给车间角色。
        $adminOnly = ['production.serial.assign'];
        $matrix = [
            'admin' => array_merge($manager, $adminOnly),
            'production_manager' => $manager,
            'technology_user' => $orderConfirm,
            'production_operator' => [
                'production.work_order', 'production.base', 'production.operation', 'production.routing',
                'production.serial', 'production.serial.view',
                'production.work_order.view', 'production.task.view', 'production.task.collaborate',
                'production.operation.view', 'production.routing.view',
                'production.board', 'production.task.execute', 'production.material_return.request',
            ],
            'department_principal' => [
                'production.work_order', 'production.base', 'production.operation', 'production.routing',
                'production.serial', 'production.serial.view',
                'production.work_order.view', 'production.work_order.publish', 'production.task.view',
                'production.operation.view', 'production.routing.view',
                'production.board', 'production.tech', 'production.task.assign', 'production.scrap.approve',
            ],
        ];
        $permissionIds = DB::table('erp_rbac_permissions')->whereIn('code', array_merge($manager, $adminOnly))->pluck('id', 'code');
        if ($permissionIds->isEmpty()) return;
        foreach ($matrix as $roleCode => $codes) {
            if ($onlyCodes !== null && ! in_array($roleCode, $onlyCodes, true)) continue;
            $roleId = DB::table('erp_rbac_roles')->where('code', $roleCode)->value('id');
            if (! $roleId) continue;
            foreach ($codes as $code) {
                if (! isset($permissionIds[$code])) continue;
                DB::table('erp_rbac_role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionIds[$code],
                ]);
            }
        }
    }

    private function hasSeededRoles(int $expectedCount): bool
    {
        return Schema::hasTable('erp_rbac_roles')
            && DB::table('erp_rbac_roles')->count() >= $expectedCount;
    }

    /**
     * @param array<int, string> $codes
     */
    private function hasSeededPermissions(array $codes): bool
    {
        return Schema::hasTable('erp_rbac_permissions')
            && DB::table('erp_rbac_permissions')
                ->whereIn('code', $codes)
                ->distinct()
                ->count('code') === count($codes);
    }
}
