<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AftersalesAttachmentService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\CustomerRegionService;
use App\Services\Erp\SalesOrderAttachmentService;
use App\Services\Erp\SystemSettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SystemSettingController extends Controller
{
    public function __construct(private readonly SystemSettingService $settings, private readonly AuthContextService $auth) {}

    public function brandProfile()
    {
        return response()->json(['data' => $this->settings->brandProfile()])->header('Cache-Control', 'no-store');
    }

    public function aftersalesRules(Request $request): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        [$view] = SystemSettingService::aftersalesRulesAccess($codes, $this->auth->isSuperAdmin($actor));
        // 订单和客户详情也会展示售后历史，业务只读接口不返回版本号或配置权限。
        abort_unless($view || preg_grep('/^aftersales\..+$/D', $codes)
            || array_intersect($codes, ['sales.aftersales', 'sales_order.view', 'sales.order', 'sales.customer.view', 'sales.customer']),
            403, '没有查看售后规则的权限。');

        return ['data' => $this->settings->aftersalesRules() + $this->settings->aftersalesCompensationMethods()];
    }

    public function salesRules(Request $request, CustomerRegionService $regions): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        [$view] = SystemSettingService::salesRulesAccess($codes, $this->auth->isSuperAdmin($actor));
        if (!$view && !array_intersect(['sales.order', 'sales.return'], $codes)) {
            // 生产看板等页面直接用菜单码授权。允许业务页面或按钮，不接受只有分组的父级目录。
            $business = preg_grep('/^(?:sales_order|sales_return|purchase_return|master\.product|production|crm)\./D', $codes);
            abort_unless($business && DB::table('erp_rbac_permissions')
                ->where(fn ($q) => $q->where('type', 'button')
                    ->orWhere(fn ($menu) => $menu->where('type', 'menu')->where('path', '!=', '')))
                ->whereIn('code', $business)->where('enabled', true)->exists(), 403, '没有查看销售与退货规则的权限。');
        }

        return ['data' => $this->settings->salesRules() + ['default_country_id' => $regions->defaultCountryId()]];
    }

    public function crmRules(Request $request): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        [$view] = SystemSettingService::crmRulesAccess($codes, $this->auth->isSuperAdmin($actor));
        // 客户列表本身接受 sales.customer 菜单授权，目录筛选应沿用同一权限。
        if (!$view && !in_array('sales.customer', $codes, true)) {
            $business = preg_grep('/^(?:crm|sales\.customer)\./D', $codes);
            abort_unless($business && DB::table('erp_rbac_permissions')->where('type', 'button')
                ->whereIn('code', $business)->where('enabled', true)->exists(), 403, '没有查看 CRM 业务规则的权限。');
        }

        return ['data' => $this->settings->crmRules()];
    }

    public function financeRules(Request $request): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        [$canViewSettings] = SystemSettingService::financeRulesAccess($codes, $this->auth->isSuperAdmin($actor));
        // 业务表单只读六项规则，不返回版本、授权或其他配置组，更不授予目录维护权限。
        $business = array_filter($codes, static fn ($code) =>
            preg_match('/^(finance|purchase|purchase_return|sales_order|sales_return|sales)(\.[a-z_-]+)*\.view$/D', $code));
        abort_unless($canViewSettings || $business || array_intersect($codes, [
            'finance.account.manage', 'finance.receipt.create', 'finance.payment.create', 'finance.invoice.create',
            'finance.invoice.edit_draft', 'finance.invoice_request.handle', 'sales_order.invoice_request',
            'purchase.order.create', 'purchase.order.edit', 'purchase.plan.create', 'purchase.plan.edit',
            'purchase.request.create', 'purchase.request.edit',
        ]), 403, '没有查看财务规则的权限。');

        return ['data' => $this->settings->financeRules()];
    }

    public function inventoryDictionaries(Request $request): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        [$view] = SystemSettingService::inventorySettingsAccess($codes, $this->auth->isSuperAdmin($actor));
        // 入库确认在现有权限表中是菜单码，同时也是接收调拨的业务操作权限。
        if (!$view && !in_array('inventory.inbound.confirm', $codes, true)) {
            // 只有目录菜单不代表有业务操作权限。业务页面仅取得五项字典，不下发配置权限或版本。
            $business = array_filter($codes, static fn ($code) =>
                preg_match('/^(inventory|master\.(warehouse|location|import)|purchase\.quality|production)\./D', $code));
            abort_unless($business && DB::table('erp_rbac_permissions')->where('type', 'button')
                ->whereIn('code', $business)->where('enabled', true)->exists(), 403, '没有查看库存字典的权限。');
        }

        return ['data' => $this->settings->inventoryDictionaries()];
    }

    public function show(Request $request, string $group): array
    {
        [, $canManage] = $this->authorizeGroup($request, $group);

        $data = $this->settings->group($group);
        if ($group === 'aftersales_rules') {
            $data['safe_extensions'] = AftersalesAttachmentService::SAFE_EXTENSIONS;
            $data['option_groups'] = SystemSettingService::aftersalesOptionGroups();
        }
        if ($group === 'sales_rules') {
            $data['safe_extensions'] = SalesOrderAttachmentService::SAFE_EXTENSIONS;
        }
        if ($group === 'auth') {
            $data['roles'] = DB::table('erp_rbac_roles')->where('enabled', true)->orderBy('id')->get(['code', 'name']);
        }

        return ['data' => $data + ['can_manage' => $canManage]];
    }

    public function save(Request $request, string $group): array
    {
        [$actor, $canManage] = $this->authorizeGroup($request, $group);
        abort_unless($canManage, 403, '没有修改该配置的权限。');

        return ['data' => $this->settings->save($group, $request->all(), $actor) + ['can_manage' => true]];
    }

    private function authorizeGroup(Request $request, string $group): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $codes = $this->auth->permissionCodes($actor);
        $super = $this->auth->isSuperAdmin($actor);
        if ($group === 'aftersales_rules') {
            [$view, $manage] = SystemSettingService::aftersalesRulesAccess($codes, $super);
            abort_unless($view, 403, '没有查看售后规则配置的权限。');
            return [$actor, $manage];
        }
        if ($group === 'sales_rules') {
            [$view, $manage] = SystemSettingService::salesRulesAccess($codes, $super);
            abort_unless($view, 403, '没有查看销售与退货规则配置的权限。');
            return [$actor, $manage];
        }
        if ($group === 'crm_rules') {
            [$view, $manage] = SystemSettingService::crmRulesAccess($codes, $super);
            abort_unless($view, 403, '没有查看 CRM 业务规则配置的权限。');
            return [$actor, $manage];
        }
        if ($group === 'inventory') {
            [$view, $manage] = SystemSettingService::inventorySettingsAccess($codes, $super);
            abort_unless($view, 403, '没有查看库存字典配置的权限。');
            return [$actor, $manage];
        }
        if ($group === 'finance_rules') {
            [$view, $manage] = SystemSettingService::financeRulesAccess($codes, $super);
            abort_unless($view, 403, '没有查看财务规则配置的权限。');
            return [$actor, $manage];
        }
        if ($group === 'org') {
            $manage = $super || in_array('system.business_staff.save', $codes, true);
            abort_unless($manage || in_array('system.business_staff.view', $codes, true), 403, '没有查看岗位类型的权限。');
            return [$actor, $manage];
        }
        // 映射可直接授予管理员身份，普通服务配置权限不能用于自提权。
        if ($group === 'auth') {
            abort_unless($super || array_intersect($codes, ['system.third_party_service.view', 'system.third_party_service.manage']), 403);
            return [$actor, $super];
        }
        $finance = $group === 'finance' && in_array('finance.payment_request.view', $codes, true)
            && in_array('finance.payment_request.dingtalk_sync', $codes, true);
        $manage = $finance || $super || in_array('system.third_party_service.manage', $codes, true);
        abort_unless($manage || in_array('system.third_party_service.view', $codes, true), 403, '没有查看该配置的权限。');

        return [$actor, $manage];
    }
}
