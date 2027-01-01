<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Services\Erp\Ai\AiEvidenceText;
use App\Services\Erp\Inventory\StocktakeFreezeGuard;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

#[Scoped]
final class SystemSettingService
{
    use CachesRequestReads;

    private const KEYS = [
        'brand' => ['site_profile'],
        'auth' => ['sso_role_mapping'],
        'org' => ['business_staff_types'],
        'finance' => ['payment_entities', 'payment_entity_match_rules', 'payment_expense_categories'],
        'sales_rules' => ['order_priorities', 'order_attachment_policy', 'return_reasons'],
        'aftersales_rules' => [
            'issue_types', 'warranty_statuses', 'responsibilities', 'return_methods',
            'freight_payers', 'package_methods', 'attachment_policy',
        ],
        'crm_rules' => [
            'lead_overdue_hours', 'cockpit_rest_weekdays', 'cockpit_action_slots', 'customer_grades',
            'customer_industries', 'purchasing_powers', 'followup_actions', 'followup_blockers', 'industry_terms',
        ],
        'finance_rules' => [
            'invoice_amount_limit', 'tax_rates', 'default_purchase_tax_rate',
            'finance_account_types', 'finance_fee_types', 'payment_request_ledger_posting',
        ],
        'inventory' => [
            'adjustment_reasons', 'quality_responsible_parties', 'quality_issue_categories',
            'location_purposes', 'warehouse_types',
        ],
    ];
    private const PUBLIC_FIELDS = ['system_name', 'short_name', 'company_name', 'media_domain', 'legacy_media_host'];

    // 列宽、引用检查和业务字段映射共用一份定义。退回、质保和运费默认值必须可写，
    // 其中公司承担的运费还参与订单成本计算，其余内置项允许停用。
    private const AFTERSALES_OPTIONS = [
        'issue_types' => ['问题类型', 30, 'erp_aftersales_cases', 'issue_type', []],
        'warranty_statuses' => ['质保状态', 20, 'erp_aftersales_cases', 'warranty_status', ['pending_inspection']],
        'responsibilities' => ['责任归属', 30, 'erp_aftersales_cases', 'responsibility', []],
        'return_methods' => ['退回方式', 20, 'erp_aftersales_actions', 'return_method', ['customer_ship']],
        'freight_payers' => ['运费承担', 20, 'erp_aftersales_actions', 'freight_payer', ['company']],
        'package_methods' => ['包装方式', 40, 'erp_aftersales_reships', 'package_method', []],
    ];

    public function group(string $group, bool $sharedLock = false): array
    {
        $keys = self::KEYS[$group] ?? abort(404);
        $load = function () use ($group, $keys, $sharedLock): array {
            $query = DB::table('erp_system_settings')->where('setting_group', $group)
                ->whereIn('setting_key', $keys)->orderBy('setting_key');
            $rows = ($sharedLock ? $query->sharedLock() : $query)->get();
            // 旧环境在增量初始化之前仍沿用已发布的登录规则。缺行不能作为可写版本。
            if ($group === 'auth' && $rows->isEmpty() && !$sharedLock) {
                return ['values' => ['sso_role_mapping' => config('sso.role_mapping')], 'versions' => ['sso_role_mapping' => 0]];
            }
            abort_unless($rows->count() === count($keys), 503, '系统配置尚未初始化，请检查迁移状态。');
            $values = $versions = [];
            foreach ($rows as $row) {
                $values[$row->setting_key] = json_decode($row->setting_value, true, flags: JSON_THROW_ON_ERROR);
                $versions[$row->setting_key] = (int) $row->business_version;
            }

            return compact('values', 'versions');
        };

        return $sharedLock || !app()->bound('request') ? $load() : $this->rememberRead($group, $load);
    }

    public function get(string $group, string $key): mixed
    {
        return $this->group($group)['values'][$key] ?? abort(404);
    }

    public static function aftersalesRulesAccess(array $codes, bool $super): array
    {
        $manage = $super || in_array('system.third_party_service.manage', $codes, true)
            || !array_diff(['aftersales.handle', 'aftersales.close'], $codes);
        $view = $manage || in_array('system.third_party_service.view', $codes, true)
            || in_array('aftersales.view', $codes, true);

        return [$view, $manage];
    }

    public static function aftersalesOptionKeys(): array
    {
        return array_combine(array_column(self::AFTERSALES_OPTIONS, 3), array_keys(self::AFTERSALES_OPTIONS));
    }

    public static function aftersalesOptionGroups(): array
    {
        $groups = [];
        foreach (self::AFTERSALES_OPTIONS as $key => [$name, $limit, , , $locked]) {
            $groups[] = compact('key', 'name', 'limit', 'locked');
        }
        return $groups;
    }

    public function aftersalesRules(): array
    {
        // 写单与删码互斥，事务内不能复用先前未加锁的请求快照。
        $values = $this->group('aftersales_rules', DB::transactionLevel() > 0)['values'];
        $policy = $values['attachment_policy'];
        $values['attachment_policy'] = [
            'max_size_mb' => min(200, (int) $policy['max_size_mb']),
            'allowed_extensions' => array_values(array_intersect(AftersalesAttachmentService::SAFE_EXTENSIONS, $policy['allowed_extensions'])),
        ];
        return $values;
    }

    public function aftersalesOptionRows(string $key, bool $onlyEnabled = false): array
    {
        abort_unless(isset(self::AFTERSALES_OPTIONS[$key]), 404);
        $rows = $this->aftersalesRules()[$key];
        return $onlyEnabled ? array_values(array_filter($rows, static fn ($row) => $row['enabled'])) : $rows;
    }

    public function aftersalesAttachmentPolicy(): array
    {
        return $this->aftersalesRules()['attachment_policy'];
    }

    public function aftersalesCompensationMethods(): array
    {
        // 旧售后动作没有支付主数据外键。保留五个历史标签，不将其作为可选的付款方式。
        $labels = ['cash' => '现金', 'wechat' => '微信', 'alipay' => '支付宝', 'bank_transfer' => '银行转账', 'other' => '其他'];
        $enabled = [];
        $methods = DB::table('erp_payment_methods')->orderBy('sort')->orderBy('id')
            ->get(['method_code', 'method_name', 'status', 'available_for_payment']);
        foreach ($methods as $method) {
            $code = $method->method_code;
            $label = $method->method_name;
            $available = $method->status === 'enabled' && $method->available_for_payment;
            $labels[$code] = $available ? $label : $label.'（已停用）';
            if ($available) $enabled[] = ['code' => $code, 'label' => $label, 'status' => $method->status];
        }
        return ['compensation_methods' => $enabled, 'compensation_method_labels' => $labels];
    }

    public static function salesRulesAccess(array $codes, bool $super): array
    {
        // 订单正式确认与销退确认是独立授权。单据查看、上传等权限只能获取表单所需的业务值。
        $manage = $super || in_array('system.third_party_service.manage', $codes, true)
            || !array_diff(['sales_order.formal_confirm', 'sales_return.confirm'], $codes);
        $view = $manage || in_array('system.third_party_service.view', $codes, true)
            || !array_diff(['sales_order.view', 'sales_return.view'], $codes);

        return [$view, $manage];
    }

    public function salesRules(): array
    {
        // GET 列表多行复用同一次查询。写入事务内共享锁定规则，避免附件检查后、落库前规则已变。
        $lock = DB::transactionLevel() > 0 && (!app()->bound('request') || !request()->isMethodSafe() || !request()->route());
        return $this->group('sales_rules', $lock)['values'];
    }

    public static function crmRulesAccess(array $codes, bool $super): array
    {
        $manage = $super || in_array('system.third_party_service.manage', $codes, true)
            || !array_diff(['crm.settings.stage.edit', 'crm.settings.pool.edit'], $codes);
        $view = $manage || in_array('system.third_party_service.view', $codes, true)
            || preg_grep('/^crm\.settings\.[a-z_]+\.view$/D', $codes);

        return [$view, $manage];
    }

    public function crmRules(): array
    {
        // GET 看板在一个读事务内多次投影。业务写入和后台命令须锁读最新配置，不能沿用请求快照。
        $lock = DB::transactionLevel() > 0 && (!app()->bound('request') || !request()->isMethodSafe() || !request()->route());
        return $this->group('crm_rules', $lock)['values'];
    }

    public function crmLeadOverdueHours(): int
    {
        return $this->crmRules()['lead_overdue_hours'];
    }

    public function crmCockpitRestWeekdays(): array
    {
        return $this->crmRules()['cockpit_rest_weekdays'];
    }

    public function crmCockpitActionSlots(): array
    {
        return $this->crmRules()['cockpit_action_slots'];
    }

    public function crmCustomerProfileOptions(): array
    {
        $rules = $this->crmRules();
        return [
            'customer_grade' => $rules['customer_grades'],
            'industry' => $rules['customer_industries'],
            'purchasing_power' => $rules['purchasing_powers'],
        ];
    }

    public function crmFollowupActions(): array
    {
        return $this->crmRules()['followup_actions'];
    }

    public function crmFollowupBlockers(): array
    {
        return $this->crmRules()['followup_blockers'];
    }

    public function crmIndustryTerms(): array
    {
        return $this->crmRules()['industry_terms'];
    }

    public function financeRules(): array
    {
        return $this->group('finance_rules')['values'];
    }

    // 财务配置没有单独的总管权限，目录和设置接口共用同一组权限交集。
    public static function financeRulesAccess(array $codes, bool $super): array
    {
        $manage = $super || in_array('system.third_party_service.manage', $codes, true)
            || !array_diff(['finance.payment_method.manage', 'finance.account.manage', 'finance.invoice.confirm'], $codes);
        $view = $manage || in_array('system.third_party_service.view', $codes, true)
            || !array_diff(['finance.payment_method.view', 'finance.account.view', 'finance.invoice.view'], $codes);
        return [$view, $manage];
    }

    public static function inventorySettingsAccess(array $codes, bool $super): array
    {
        $manage = $super || in_array('system.third_party_service.manage', $codes, true)
            || !array_diff(['master.warehouse.edit', 'inventory.adjustment.confirm'], $codes);
        $view = $manage || in_array('system.third_party_service.view', $codes, true)
            || !array_diff(['master.warehouse.view', 'inventory.adjustment.view'], $codes);
        return [$view, $manage];
    }

    public function inventoryDictionaries(): array
    {
        return $this->group('inventory')['values'];
    }

    private function inventoryRows(string $key, bool $onlyEnabled): array
    {
        // 写单在检查到引用落库之间持有共享锁。普通展示保留停用项，历史单据仍能读到名称。
        $rows = $this->group('inventory', $onlyEnabled && DB::transactionLevel() > 0)['values'][$key];
        return $onlyEnabled ? array_values(array_filter($rows, static fn ($row) => $row['enabled'])) : $rows;
    }

    public function adjustmentReasons(bool $onlyEnabled = false): array
    {
        return $this->inventoryRows('adjustment_reasons', $onlyEnabled);
    }

    public function adjustmentReasonLabel(?string $code): ?string
    {
        return array_column($this->adjustmentReasons(), 'label', 'code')[$code] ?? $code;
    }

    public function qualityResponsibleParties(bool $onlyEnabled = false): array
    {
        return $this->inventoryRows('quality_responsible_parties', $onlyEnabled);
    }

    private function qualityResponsibleParty(?string $value, bool $onlyEnabled): ?array
    {
        if ($value === null) return null;
        foreach ($this->qualityResponsibleParties($onlyEnabled) as $row) {
            if ($value === $row['code'] || $value === $row['label']) return $row;
        }
        return null;
    }

    public function qualityResponsiblePartyLabel(?string $value, bool $onlyEnabled = false): ?string
    {
        return $this->qualityResponsibleParty($value, $onlyEnabled)['label'] ?? null;
    }

    public function qualityResponsiblePartyCode(?string $value, bool $onlyEnabled = false): ?string
    {
        return $this->qualityResponsibleParty($value, $onlyEnabled)['code'] ?? null;
    }

    public function qualityIssueCategories(bool $onlyEnabled = false): array
    {
        return $this->inventoryRows('quality_issue_categories', $onlyEnabled);
    }

    public function locationPurposes(bool $onlyEnabled = false): array
    {
        return $this->inventoryRows('location_purposes', $onlyEnabled);
    }

    public function transferTargetLocationPurposes(): array
    {
        return array_column(array_filter($this->locationPurposes(true), static fn ($row) =>
            !$row['is_blocking'] && $row['allow_transfer_target']
            && !in_array($row['code'], ['shipping_staging', 'repair'], true)), 'code');
    }

    public function warehouseTypes(bool $onlyEnabled = false): array
    {
        return $this->inventoryRows('warehouse_types', $onlyEnabled);
    }

    public function invoiceAmountLimit(): array
    {
        return $this->group('finance_rules', DB::transactionLevel() > 0)['values']['invoice_amount_limit'];
    }

    public function taxRates(): array
    {
        return $this->get('finance_rules', 'tax_rates');
    }

    public function defaultPurchaseTaxRate(): int|float
    {
        return $this->get('finance_rules', 'default_purchase_tax_rate');
    }

    public function financeAccountTypes(bool $onlyEnabled = false): array
    {
        return $this->financeTypes('finance_account_types', $onlyEnabled);
    }

    public function financeFeeTypes(bool $onlyEnabled = false): array
    {
        return $this->financeTypes('finance_fee_types', $onlyEnabled);
    }

    public function paymentRequestLedgerPosting(): array
    {
        return $this->group('finance_rules', DB::transactionLevel() > 0)['values']['payment_request_ledger_posting'];
    }

    private function financeTypes(string $key, bool $onlyEnabled): array
    {
        // 写单时共享锁一直持有至业务提交，删除字典项的独占锁必须等新引用可见后才能检查。
        $rows = $this->group('finance_rules', $onlyEnabled && DB::transactionLevel() > 0)['values'][$key];
        return $onlyEnabled ? array_values(array_filter($rows, fn ($row) => $row['enabled'])) : $rows;
    }

    public function resolveFeeType(?string $code): string
    {
        $enabled = array_column($this->financeFeeTypes(true), 'code');
        if ($code === null) return $enabled[0] ?? abort(503, '请先启用手续费类型。');
        if (!in_array($code, $enabled, true)) {
            throw ValidationException::withMessages(['platform_fee_type' => '手续费类型已停用或不存在，请重新选择。']);
        }
        return $code;
    }

    public function ssoRole(string $username, array $groups, bool $super, bool $principal, bool $sales): string
    {
        if ($username === AuthContextService::DEFAULT_ADMIN_USERNAME || $super) return AuthContextService::SUPER_ADMIN_ROLE;
        $mapping = $this->get('auth', 'sso_role_mapping');
        // 只比较单个组名，避免拼接多个组后意外匹配。超管不能由模糊规则授予。
        foreach ($mapping['rules'] as $rule) {
            foreach ($groups as $name) {
                if (!is_string($name)) continue;
                $matches = $rule['match'] === 'exact'
                    ? trim($name) === $rule['group_name']
                    : $rule['role_code'] !== 'admin' && mb_stripos($name, $rule['group_name']) !== false;
                if ($matches) return $rule['role_code'];
            }
        }
        return $principal ? $mapping['principal_role'] : ($sales ? $mapping['sales_role'] : $mapping['default_role']);
    }

    public function referencesRole(string $code): bool
    {
        $mapping = $this->group('auth', true)['values']['sso_role_mapping'];
        return in_array($code, [$mapping['principal_role'], $mapping['sales_role'], $mapping['default_role']], true)
            || in_array($code, array_column($mapping['rules'], 'role_code'), true);
    }

    private function validateRoleMapping(array $values): array
    {
        $mapping = Validator::make($values, [
            'sso_role_mapping' => 'required|array:rules,principal_role,sales_role,default_role',
            'sso_role_mapping.rules' => 'required|list|max:200',
            'sso_role_mapping.rules.*' => 'required|array:group_name,role_code,match',
            'sso_role_mapping.rules.*.group_name' => 'required|string|max:120|distinct:ignore_case',
            'sso_role_mapping.rules.*.match' => 'required|in:exact,contains',
            'sso_role_mapping.rules.*.role_code' => 'required|string',
            'sso_role_mapping.principal_role' => 'required|string|not_in:admin',
            'sso_role_mapping.sales_role' => 'required|string|not_in:admin',
            'sso_role_mapping.default_role' => 'required|string|not_in:admin',
        ], [
            'sso_role_mapping.rules.*.group_name.distinct' => '组名不能重复。',
            'sso_role_mapping.rules.*.group_name.required' => '请填写组名。',
            'sso_role_mapping.*.not_in' => '默认身份不能授予系统管理员角色。',
        ])->validate()['sso_role_mapping'];

        $roles = DB::table('erp_rbac_roles')->where('enabled', true)->sharedLock()->pluck('code')->all();
        $codes = [$mapping['principal_role'], $mapping['sales_role'], $mapping['default_role']];
        foreach ($mapping['rules'] as $rule) {
            if ($rule['group_name'] !== trim($rule['group_name']) || ($rule['role_code'] === 'admin' && $rule['match'] !== 'exact')) {
                throw ValidationException::withMessages(['rules' => '组名首尾不能有空格，系统管理员必须通过完整组名精确匹配。']);
            }
            $codes[] = $rule['role_code'];
        }
        $first = $mapping['rules'][0];
        if ($first['group_name'] !== config('sso.legacy_admin_group') || $first['role_code'] !== 'admin' || $first['match'] !== 'exact') {
            throw ValidationException::withMessages(['rules' => '首条历史管理员组映射必须保留，以免登录身份与既有授权不一致。']);
        }
        if (array_diff($codes, $roles)) {
            throw ValidationException::withMessages(['role_code' => '映射角色不存在或已停用，请重新选择。']);
        }
        return $mapping;
    }

    public function brandProfile(): array
    {
        // 登录前的接口不能随配置扩展自动暴露新字段。
        return Arr::only($this->get('brand', 'site_profile'), self::PUBLIC_FIELDS);
    }

    public function entityNames(): array
    {
        return array_column(array_filter($this->get('finance', 'payment_entities'), fn ($row) => $row['enabled']), 'name');
    }

    public function defaultEntity(): string
    {
        foreach ($this->get('finance', 'payment_entities') as $row) {
            if ($row['enabled'] && $row['is_default']) return $row['name'];
        }
        abort(503, '缺少已启用的默认付款主体。');
    }

    public function expenseCategories(): array
    {
        return $this->get('finance', 'payment_expense_categories');
    }

    public function save(string $group, array $input, object $actor): array
    {
        $keys = self::KEYS[$group] ?? abort(404);
        $allowed = implode(',', $keys);
        $data = Validator::make($input, [
            'versions' => "required|array:$allowed|required_array_keys:$allowed",
            'versions.*' => 'required|integer|min:1',
            'values' => "required|array:$allowed|required_array_keys:$allowed",
        ])->validate();
        $values = match ($group) {
            'brand' => $this->validateBrand($data['values']),
            'finance' => $this->validateFinance($data['values']),
            'org' => Validator::make($data['values'], ['business_staff_types' => 'required|array'])->validate(),
            'auth', 'finance_rules', 'inventory', 'crm_rules', 'sales_rules', 'aftersales_rules' => $data['values'],
        };
        $operator = mb_substr(($actor->nickname ?? '') ?: $actor->username, 0, 100);

        // 同一表单包含多项关联配置。按固定顺序锁定整组，对未改的行也检查版本，防止覆盖他人的关联调整。
        DB::transaction(function () use ($group, $keys, $values, $data, $actor, $operator) {
            // 先与角色维护共用组织锁，再锁配置，防止刚保存的映射指向同时被停用或改码的角色。
            if ($group === 'auth') {
                DB::table('erp_rbac_roles')->where('code', AuthContextService::SUPER_ADMIN_ROLE)->sharedLock()->first();
            }
            $rows = DB::table('erp_system_settings')->where('setting_group', $group)
                ->whereIn('setting_key', $keys)->orderBy('setting_key')->lockForUpdate()->get();
            abort_unless($rows->count() === count($keys), 409, '配置项已变化，请刷新。');
            $oldMap = [];
            foreach ($rows as $row) {
                $key = $row->setting_key;
                $version = (int) $row->business_version;
                abort_if($version !== (int) $data['versions'][$key], 409, '其他人已更新配置，请刷新后再保存。');
                $oldMap[$key] = json_decode($row->setting_value, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($group === 'finance_rules') $values = $this->validateFinanceRules($values, $oldMap);
            if ($group === 'crm_rules') $values = $this->validateCrmRules($values, $oldMap);
            if ($group === 'sales_rules') $values = $this->validateSalesRules($values);
            if ($group === 'aftersales_rules') $values = $this->validateAftersalesRules($values, $oldMap);
            if ($group === 'inventory') $values = $this->validateInventory($values, $oldMap);
            foreach ($rows as $row) {
                $key = $row->setting_key;
                $version = (int) $row->business_version;
                $old = $oldMap[$key];
                $new = match ($group) {
                    'org' => BusinessStaffService::validateTypes($values[$key], $old),
                    'auth' => $this->validateRoleMapping($values),
                    default => $values[$key],
                };
                // MySQL JSON 对象的键顺序与客户端可能不同，列表的顺序和字符串内容则必须逐项保留。
                if ($this->canonical($old) === $this->canonical($new)) continue;
                $now = now();
                $updated = DB::table('erp_system_settings')->where('id', $row->id)->where('business_version', $version)
                    ->update(['setting_value' => json_encode($new, JSON_THROW_ON_ERROR), 'business_version' => $version + 1,
                        'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $operator, 'updated_at' => $now]);
                abort_unless($updated, 409, '配置已变化，请刷新后再保存。');
                DB::table('erp_operation_logs')->insert([
                    'module' => 'system_management', 'target_type' => 'erp_system_settings', 'target_id' => $row->id,
                    'action' => 'update', 'operator_id' => $actor->legacy_id, 'operator_name' => $operator, 'created_at' => $now,
                    'old_snapshot' => json_encode(compact('group', 'key', 'version') + ['value' => $old], JSON_THROW_ON_ERROR),
                    'new_snapshot' => json_encode(compact('group', 'key') + ['version' => $version + 1, 'value' => $new], JSON_THROW_ON_ERROR),
                ]);
            }
        }, 3);
        $this->clearCache();

        return $this->group($group);
    }

    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        return array_map(fn ($v) => is_array($v) ? $this->canonical($v) : $v, $value);
    }

    private function validateAftersalesRules(array $values, array $oldMap): array
    {
        $rules = [
            'attachment_policy' => 'required|array:max_size_mb,allowed_extensions',
            'attachment_policy.max_size_mb' => 'required|integer:strict|between:1,200',
            'attachment_policy.allowed_extensions' => 'required|array|list|min:1',
            'attachment_policy.allowed_extensions.*' => 'required|string|distinct:strict|in:'.implode(',', AftersalesAttachmentService::SAFE_EXTENSIONS),
        ];
        $messages = [
            'attachment_policy.max_size_mb.*' => '单个附件大小必须是 1 至 200 MB 的整数。',
            'attachment_policy.allowed_extensions.*' => '请至少选择一种允许的附件格式，格式须为小写且不能重复。',
        ];
        foreach (self::AFTERSALES_OPTIONS as $key => [$name, $limit]) {
            $rules[$key] = 'required|array|list|min:1';
            $rules["$key.*"] = 'required|array:code,label,enabled,is_system,sort_order';
            $rules["$key.*.code"] = ['required', 'string', 'distinct:strict', 'regex:/^[a-z][a-z0-9_]{0,'.($limit - 1).'}$/D'];
            $rules["$key.*.label"] = 'required|string|max:40';
            $rules["$key.*.enabled"] = $rules["$key.*.is_system"] = 'required|boolean:strict';
            $rules["$key.*.sort_order"] = 'required|integer:strict|min:0|max:2147483647';
            $messages["$key.required"] = "至少保留一项{$name}。";
            $messages["$key.*.code.regex"] = "{$name}编码须以小写字母开头，仅允许小写字母、数字和下划线，最多 {$limit} 位。";
            $messages["$key.*.code.distinct"] = "{$name}编码不能重复。";
        }
        $data = Validator::make($values, $rules, $messages + [
            '*.*.label.required' => '请填写名称。',
            '*.*.label.max' => '名称最多 40 个字符。',
            '*.*.sort_order.integer' => '排序必须是整数。',
            'boolean' => '启用状态和系统标识必须为布尔值。',
        ])->validate();

        foreach (self::AFTERSALES_OPTIONS as $key => [$name, , $table, $column, $locked]) {
            $old = array_column($oldMap[$key], null, 'code');
            $seen = [];
            foreach ($data[$key] as $index => $row) {
                $code = $row['code'];
                $label = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $row['label']);
                if ($label === null || $label === '' || preg_match('/\p{C}/u', $label)) {
                    throw ValidationException::withMessages([$key => "{$name}名称不能为空或包含控制字符。"]);
                }
                $normalized = mb_strtolower($label);
                if (isset($seen[$normalized])) {
                    throw ValidationException::withMessages([$key => "{$name}名称不能重复。"]);
                }
                $seen[$normalized] = true;
                $data[$key][$index]['label'] = $label;
                // 只能从排他锁内读到的原行继承内置身份，客户端不能提升新项或降级旧项。
                if ($row['is_system'] !== ($old[$code]['is_system'] ?? false)) {
                    throw ValidationException::withMessages([$key => "{$name}「{$code}」的系统标识不能修改。"]);
                }
                if (in_array($code, $locked, true) && (!$row['enabled'] || !$row['is_system'])) {
                    throw ValidationException::withMessages([$key => "系统{$name}「{$code}」必须保留并启用。"]);
                }
            }
            if (!in_array(true, array_column($data[$key], 'enabled'), true)) {
                throw ValidationException::withMessages([$key => "至少启用一个{$name}。"]);
            }
            $removed = array_diff_key($old, array_column($data[$key], null, 'code'));
            foreach ($removed as $code => $previous) {
                if ($previous['is_system']) {
                    throw ValidationException::withMessages([$key => "系统{$name}「{$code}」不可删除。"]);
                }
            }
            // 当前读覆盖已作废、已关闭的单据，也能读到等待配置锁期间刚提交的业务引用。
            if ($removed && ($used = DB::table($table)->whereIn($column, array_keys($removed))->sharedLock()->value($column)) !== null) {
                throw ValidationException::withMessages([$key => "{$name}「{$used}」已被引用，请改为停用。"]);
            }
            usort($data[$key], static fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);
        }
        return $data;
    }

    private function validateSalesRules(array $values): array
    {
        $invalid = static function (string $key, string $message): never {
            throw ValidationException::withMessages(["values.$key" => $message]);
        };
        $text = static function (mixed $raw, string $key, string $name, int $max, bool $optional = false) use ($invalid): string {
            $value = is_string($raw) ? preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $raw) : null;
            if ($value === null || (!$optional && $value === '') || mb_strlen($value) > $max || preg_match('/\p{C}/u', $value)) {
                $invalid($key, "{$name}须为".($optional ? '' : '非空')."文本，最多 {$max} 字，不能含控制字符。");
            }
            return $value;
        };

        // 数字等级参与排序及工单加急判断。只允许改展示信息，统一按等级升序下发。
        $rows = $values['order_priorities'];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== 4) {
            $invalid('order_priorities', '须完整保留 1 至 4 四个优先级。');
        }
        $priorities = $labels = [];
        foreach ($rows as $index => $row) {
            $key = "order_priorities.$index";
            if (!is_array($row) || array_diff(array_keys($row), ['level', 'label', 'description', 'tag_type'])
                || !is_int($row['level'] ?? null) || $row['level'] < 1 || $row['level'] > 4 || isset($priorities[$row['level']])) {
                $invalid($key, '优先级须为不重复的整数 1、2、3、4，不能添加其他字段。');
            }
            $label = $text($row['label'] ?? null, "$key.label", '优先级名称', 20);
            if (isset($labels[mb_strtolower($label)])) $invalid("$key.label", '优先级名称不能重复。');
            $labels[mb_strtolower($label)] = true;
            if (!in_array($row['tag_type'] ?? null, ['danger', 'warning', 'success', 'info'], true)) {
                $invalid("$key.tag_type", '请使用规定的优先级标签颜色。');
            }
            $row['label'] = $label;
            $row['description'] = $text($row['description'] ?? '', "$key.description", '优先级说明', 80, true);
            $priorities[$row['level']] = $row;
        }
        ksort($priorities);
        $values['order_priorities'] = array_values($priorities);

        $policy = $values['order_attachment_policy'];
        if (!is_array($policy) || array_diff(array_keys($policy), ['max_size_mb', 'allowed_extensions'])
            || !is_int($policy['max_size_mb'] ?? null) || $policy['max_size_mb'] < 1 || $policy['max_size_mb'] > 200) {
            $invalid('order_attachment_policy', '请设置单个附件大小上限，范围为 1 至 200 的整数，单位 MB。');
        }
        $extensions = $policy['allowed_extensions'] ?? null;
        $seen = [];
        if (!is_array($extensions) || !array_is_list($extensions) || !$extensions) {
            $invalid('order_attachment_policy.allowed_extensions', '至少允许一种附件格式。');
        }
        foreach ($extensions as $extension) {
            if (!in_array($extension, SalesOrderAttachmentService::SAFE_EXTENSIONS, true) || isset($seen[$extension])) {
                $invalid('order_attachment_policy.allowed_extensions', '附件格式须为安全列表中的小写扩展名，且不能重复。');
            }
            $seen[$extension] = true;
        }

        // 退货单直接保存原因原文。字典调整只影响新选择，历史与自填原因不做外键引用校验。
        $reasons = $values['return_reasons'];
        if (!is_array($reasons) || array_diff(array_keys($reasons), ['sales', 'purchase'])) {
            $invalid('return_reasons', '须分别设置销售和采购退货原因。');
        }
        foreach (['sales' => '销售退货原因', 'purchase' => '采购退货原因'] as $type => $name) {
            $list = $reasons[$type] ?? null;
            if (!is_array($list) || !array_is_list($list) || !$list || count($list) > 100) {
                $invalid("return_reasons.$type", "{$name}须为 1 至 100 项。");
            }
            $seen = [];
            foreach ($list as $index => $reason) {
                $key = "return_reasons.$type.$index";
                $value = $text($reason, $key, $name, 80);
                if (isset($seen[mb_strtolower($value)])) $invalid($key, "{$name}不能重复。");
                $seen[mb_strtolower($value)] = true;
                $values['return_reasons'][$type][$index] = $value;
            }
        }
        return $values;
    }

    private function validateCrmRules(array $values, array $old): array
    {
        $invalid = static function (string $key, string $message): never {
            throw ValidationException::withMessages(["values.$key" => $message]);
        };
        $hours = $values['lead_overdue_hours'];
        if (!is_int($hours) || $hours < 1 || $hours > 720) {
            $invalid('lead_overdue_hours', '线索超期时间须为 1 至 720 的整数小时。');
        }
        $days = $values['cockpit_rest_weekdays'];
        if (!is_array($days) || !array_is_list($days) || count($days) > 6
            || array_filter($days, fn ($day) => !is_int($day) || $day < 0 || $day > 6)
            || count(array_unique($days)) !== count($days)) {
            $invalid('cockpit_rest_weekdays', '休息日须为不重复的 0 至 6 整数，每周至少保留一个工作日。');
        }
        $slots = $values['cockpit_action_slots'];
        if (!is_array($slots) || !array_is_list($slots) || !$slots || count($slots) > 10
            || array_filter($slots, fn ($slot) => !is_string($slot) || !preg_match('/^P(?:[1-9]|10)$/D', $slot))
            || count(array_unique($slots)) !== count($slots)) {
            $invalid('cockpit_action_slots', '请选择 1 至 10 个不重复的重点动作优先级（P1 至 P10）。');
        }

        // 客户和跟进记录直接保存原文，已被引用的选项不能改名或移除。
        $profiles = ['erp_crm_leads', 'erp_sales_customers'];
        foreach ([
            'customer_grades' => ['客户等级', 40, $profiles, 'customer_grade'],
            'customer_industries' => ['客户行业', 80, $profiles, 'industry'],
            'purchasing_powers' => ['采购力', 40, $profiles, 'purchasing_power'],
            'followup_actions' => ['跟进动作', 80, ['erp_crm_followups'], 'method'],
            'followup_blockers' => ['跟进卡点', 160, [...$profiles, 'erp_crm_opportunities'], 'current_blocker'],
        ] as $key => [$label, $max, $tables, $column]) {
            $values[$key] = $this->crmWords($key, $label, $values[$key], $max);
            $removed = array_diff($old[$key], $values[$key]);
            if (!$removed) continue;
            foreach ($tables as $table) {
                // 保存已持有规则排他锁，业务写入先锁读规则。自由文本无索引，锁读会锁住整张业务表。
                $used = DB::table($table)->whereIn($column, $removed)->value($column);
                if ($used !== null) $invalid($key, "{$label}「{$used}」已被业务记录引用，不能删除或改名。");
            }
        }
        $terms = $values['industry_terms'];
        $fields = ['products' => '产品词', 'scenes' => '场景词', 'public_terms' => '通用行业词'];
        if (!is_array($terms) || array_diff_key($fields, $terms) || array_diff_key($terms, $fields)) {
            $invalid('industry_terms', '扩展行业词须包含产品词、场景词和通用行业词三组。');
        }
        foreach ($fields as $key => $label) {
            $values['industry_terms'][$key] = $this->crmWords("industry_terms.$key", $label, $terms[$key], 80, true);
        }

        return $values;
    }

    private function crmWords(string $key, string $label, mixed $list, int $max, bool $extension = false): array
    {
        if (!is_array($list) || !array_is_list($list) || (!$extension && !$list) || count($list) > 500) {
            throw ValidationException::withMessages(["values.$key" => $label.($extension ? '须为列表' : '至少保留一项').'，最多 500 项。']);
        }
        $words = [];
        foreach ($list as $word) {
            $value = is_string($word) ? preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $word) : null;
            if ($extension && $value === '') continue;
            if ($value === null || $value === '' || mb_strlen($value) > $max || preg_match('/\p{C}/u', $value)) {
                throw ValidationException::withMessages(["values.$key" => "{$label}须为非空文本且不超过 {$max} 个字符。"]);
            }
            if ($extension && AiEvidenceText::unsafe($value)) {
                throw ValidationException::withMessages(["values.$key" => "{$label}不能包含联系方式、凭据或敏感内容。"]);
            }
            $identity = mb_strtolower($value);
            if (isset($words[$identity])) {
                if ($extension) continue;
                throw ValidationException::withMessages(["values.$key" => "{$label}「{$value}」重复。"]);
            }
            $words[$identity] = $value;
        }
        return array_values($words);
    }

    private function validateFinanceRules(array $values, array $oldMap = []): array
    {
        $rate = ['required', 'numeric', 'between:0,100', 'regex:/^\d+(\.\d{1,2})?$/D'];
        $rules = [
            'invoice_amount_limit' => 'required|array:enabled,max_amount_base_currency',
            'invoice_amount_limit.enabled' => 'required|boolean:strict',
            'invoice_amount_limit.max_amount_base_currency' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/D'],
            'tax_rates' => 'required|array|list|min:1',
            'tax_rates.*' => $rate,
            'default_purchase_tax_rate' => $rate,
            'payment_request_ledger_posting' => 'required|array:enabled,default_checked,allow_dingtalk_auto_post',
            'payment_request_ledger_posting.enabled' => 'required|boolean:strict',
            'payment_request_ledger_posting.default_checked' => 'required|boolean:strict',
            'payment_request_ledger_posting.allow_dingtalk_auto_post' => 'required|boolean:strict',
        ];
        $types = ['finance_account_types' => '账户类型', 'finance_fee_types' => '手续费类型'];
        foreach ($types as $key => $label) {
            $rules[$key] = 'required|array|list|min:1';
            $rules["$key.*"] = 'required|array:code,label,enabled,is_system,sort_order';
            $rules["$key.*.code"] = ['required', 'string', 'distinct:strict', 'regex:/^[a-z][a-z0-9_]{0,39}$/D'];
            $rules["$key.*.label"] = 'required|string|max:40';
            $rules["$key.*.enabled"] = 'required|boolean:strict';
            $rules["$key.*.is_system"] = 'sometimes|boolean:strict';
            $rules["$key.*.sort_order"] = 'sometimes|integer|min:0|max:2147483647';
        }
        $data = Validator::make($values, $rules, [
            'boolean' => '请将开关设为开启或关闭。',
            'tax_rates.required' => '至少保留一个可选税率。',
            'tax_rates.*.between' => '税率须在 0 至 100 之间。',
            'invoice_amount_limit.max_amount_base_currency.string' => '请用数字文本填写发票限额，最多保留两位小数。',
            'invoice_amount_limit.max_amount_base_currency.regex' => '发票限额最大为 999999999999.99，最多保留两位小数。',
            'tax_rates.*.regex' => '税率须在 0 至 100 之间，最多保留两位小数。',
            '*.*.code.regex' => '类型编码须以小写字母开头，仅允许小写字母、数字和下划线，最多 40 位。',
            '*.*.label.required' => '请填写类型名称。',
            '*.*.label.max' => '类型名称最多 40 个字符。',
            'distinct' => '同一类编码不能重复。',
        ], [
            'invoice_amount_limit.max_amount_base_currency' => '发票限额',
            'default_purchase_tax_rate' => '默认采购税率',
            'tax_rates.*' => '可选税率',
            'finance_account_types' => '账户类型',
            'finance_fee_types' => '手续费类型',
        ])->validate();
        $limit = $data['invoice_amount_limit'];
        if ($limit['enabled'] && Money::compare($limit['max_amount_base_currency'], '0') <= 0) {
            throw ValidationException::withMessages(['invoice_amount_limit.max_amount_base_currency' => '启用时发票限额必须大于 0。']);
        }
        $data['invoice_amount_limit']['max_amount_base_currency'] = Money::settle($limit['max_amount_base_currency']);
        // 统一按百分数保存为 JSON 数字，避免 13、13.0 和 "13.00" 造成重复选项和空版本变更。
        $normalize = static fn ($rate) => (float) $rate === (float) (int) $rate ? (int) $rate : (float) $rate;
        $data['tax_rates'] = array_values(array_unique(array_map($normalize, $data['tax_rates']), SORT_NUMERIC));
        sort($data['tax_rates'], SORT_NUMERIC);
        $data['default_purchase_tax_rate'] = $normalize($data['default_purchase_tax_rate']);
        if (!in_array($data['default_purchase_tax_rate'], $data['tax_rates'], true)) {
            throw ValidationException::withMessages(['default_purchase_tax_rate' => '默认采购税率须在可选税率中。']);
        }
        foreach ($types as $key => $label) {
            $old = array_column($oldMap[$key] ?? [], null, 'code');
            foreach ($data[$key] as $i => $item) {
                // 内置身份只认加锁后的历史值，避免先把标志改成 false 再删除。
                $data[$key][$i]['is_system'] = (bool) ($old[$item['code']]['is_system'] ?? false);
                $data[$key][$i]['sort_order'] = (int) ($item['sort_order'] ?? ($i + 1) * 10);
                $data[$key][$i]['label'] = trim($item['label']);
            }
            if (!in_array(true, array_column($data[$key], 'enabled'), true)) {
                throw ValidationException::withMessages([$key => "至少保留一个启用的{$label}。"]);
            }
            foreach (array_diff_key($old, array_column($data[$key], null, 'code')) as $code => $previous) {
                if ($previous['is_system']) {
                    throw ValidationException::withMessages([$key => "内置{$label}「{$code}」不可删除，仅允许停用。"]);
                }
                // 未确认的收付款草稿也保存编码，不能等到生成手续费事实后才保护引用。
                $used = $key === 'finance_account_types'
                    ? DB::table('erp_finance_accounts')->where('account_type', $code)->sharedLock()->exists()
                    : DB::table('erp_finance_platform_fees')->where('fee_type', $code)->sharedLock()->exists()
                        || DB::table('erp_finance_cash_documents')->where('platform_fee_type', $code)->sharedLock()->exists();
                if ($used) throw ValidationException::withMessages([$key => "{$label}「{$code}」已被历史单据引用，仅允许停用。"]);
            }
            usort($data[$key], fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);
        }
        return $data;
    }

    private function validateInventory(array $values, array $oldMap): array
    {
        // 编码宽度取业务列限制。采购单另存责任方名称，需要同时检查名称引用。
        $definitions = [
            'adjustment_reasons' => ['库存调整原因', 60, 'erp_inventory_adjustments', 'reason'],
            'quality_responsible_parties' => ['质检责任方', 40, 'erp_inventory_quality_events', 'responsible_party'],
            'quality_issue_categories' => ['质检问题分类', 60, 'erp_inventory_quality_events', 'issue_category'],
            'location_purposes' => ['库位用途', 30, 'erp_locations', 'location_purpose'],
            'warehouse_types' => ['仓库类型', 40, 'erp_warehouses', 'warehouse_type'],
        ];
        $rules = $messages = [];
        foreach ($definitions as $key => [$name, $length]) {
            $location = $key === 'location_purposes';
            $rules[$key] = 'required|array|list|min:1';
            $rules["$key.*"] = 'required|array:code,label,enabled,is_system,sort_order'
                .($location ? ',is_blocking,allow_transfer_target' : '');
            $rules["$key.*.code"] = ['required', 'string', 'distinct:strict', 'regex:/^[a-z][a-z0-9_]{0,'.($length - 1).'}$/D'];
            $rules["$key.*.label"] = 'required|string|max:40';
            $rules["$key.*.sort_order"] = 'required|integer:strict|min:0|max:2147483647';
            $rules["$key.*.enabled"] = $rules["$key.*.is_system"] = 'required|boolean:strict';
            if ($location) {
                $rules["$key.*.is_blocking"] = $rules["$key.*.allow_transfer_target"] = 'required|boolean:strict';
            }
            $messages["$key.required"] = "至少保留一项{$name}。";
            $messages["$key.*.code.regex"] = "{$name}编码须以小写字母开头，仅允许小写字母、数字和下划线，最多 {$length} 位。";
        }
        $data = Validator::make($values, $rules, $messages + [
            '*.*.code.distinct' => '同一组内的编码不能重复。',
            '*.*.label.required' => '请填写名称。',
            '*.*.label.max' => '名称最多 40 个字符。',
            '*.*.sort_order.integer' => '排序必须是整数。',
            'boolean' => '请将开关设为开启或关闭。',
        ])->validate();

        $alwaysEnabled = [
            'adjustment_reasons' => [StocktakeFreezeGuard::EXEMPT_ADJUSTMENT_REASON],
            'location_purposes' => ['general', 'finished', 'shipping_staging', 'repair'],
            'warehouse_types' => ['general', 'semi_finished'],
        ];
        foreach ($definitions as $key => [$name, , $table, $column]) {
            $old = array_column($oldMap[$key], null, 'code');
            $required = $alwaysEnabled[$key] ?? [];
            foreach ($data[$key] as $index => $row) {
                $code = $row['code'];
                $data[$key][$index]['label'] = trim($row['label']);
                // 仅信任加锁后原行的内置身份，新增项也不能自行声明为系统码。
                if ($row['is_system'] !== ($old[$code]['is_system'] ?? false)) {
                    throw ValidationException::withMessages([$key => "{$name}「{$code}」的系统标识不能修改。"]);
                }
                if (in_array($code, $required, true) && (!$row['enabled'] || !$row['is_system'])) {
                    throw ValidationException::withMessages([$key => "系统{$name}「{$code}」必须保留并启用。"]);
                }
                if ($key === 'location_purposes') {
                    $blocking = in_array($code, ['shipping_staging', 'repair'], true);
                    if ($row['is_blocking'] !== $blocking || ($row['is_system'] && $row['allow_transfer_target'] === $blocking)) {
                        throw ValidationException::withMessages([$key => '待发区和返修区须隔离且禁止调入，普通库位和成品库位须允许调入，自定义用途不得冻结。']);
                    }
                }
            }
            if (!in_array(true, array_column($data[$key], 'enabled'), true)) {
                throw ValidationException::withMessages([$key => "至少保留一个启用的{$name}。"]);
            }
            $new = array_column($data[$key], null, 'code');
            $removed = array_diff_key($old, $new);
            foreach ($removed as $code => $previous) {
                if ($previous['is_system']) {
                    throw ValidationException::withMessages([$key => "系统{$name}「{$code}」不可删除。"]);
                }
            }
            // 当前读须能看到刚刚释放字典共享锁的写单事务，即使之前已有一致性读快照。
            if ($removed && ($used = DB::table($table)->whereIn($column, array_keys($removed))->sharedLock()->value($column)) !== null) {
                throw ValidationException::withMessages([$key => "{$name}「{$used}」已被引用，请改为停用。"]);
            }
            if ($key === 'quality_responsible_parties') $this->validateResponsibleParties($new, $old);
            usort($data[$key], static fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);
        }
        return $data;
    }

    private function validateResponsibleParties(array $new, array $old): void
    {
        $key = 'quality_responsible_parties';
        $labels = [];
        foreach ($new as $code => $row) {
            $label = mb_strtolower($row['label']);
            // 名称也不能等于另一行的编码，否则同一个采购入参可能指向两个责任方。
            if (isset($labels[$label]) || ($label !== $code && isset($new[$label]))) {
                throw ValidationException::withMessages([$key => '质检责任方名称不能重复，也不能与其他责任方的编码相同。']);
            }
            $labels[$label] = true;
        }
        $removed = [];
        foreach ($old as $code => $row) {
            // 采购历史单据保存的是名称。改名与删除一样会丢失旧名称对应的身份，不能再把旧名分给别的责任方。
            if (!isset($new[$code])) $removed[] = $code;
            if ($row['label'] !== ($new[$code]['label'] ?? null)) $removed[] = $row['label'];
        }
        if ($removed && ($used = DB::table('erp_purchase_defect_handlings')->whereIn('responsible_party', $removed)
            ->sharedLock()->value('responsible_party')) !== null) {
            throw ValidationException::withMessages([$key => "质检责任方「{$used}」已被采购不合格品引用，不能删除或改名，请改为停用。"]);
        }
    }

    private function validateBrand(array $values): array
    {
        $fields = implode(',', self::PUBLIC_FIELDS);
        $data = Validator::make($values, [
            'site_profile' => "required|array:$fields|required_array_keys:$fields",
            'site_profile.system_name' => 'required|string|max:60',
            'site_profile.short_name' => 'required|string|max:16',
            'site_profile.company_name' => 'required|string|max:160',
            'site_profile.media_domain' => 'nullable|string|max:255',
            'site_profile.legacy_media_host' => 'nullable|string|max:255',
        ])->validate();
        foreach (['media_domain', 'legacy_media_host'] as $field) {
            $value = rtrim($data['site_profile'][$field] ?? '', '/');
            if ($value !== '') {
                $url = str_contains($value, '://') ? $value : 'https://'.$value;
                $parts = parse_url($url);
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                    || array_diff(array_keys($parts), ['scheme', 'host', 'port'])) {
                    throw ValidationException::withMessages(["site_profile.$field" => '请填写媒体域名，可带 http(s) 协议及端口，不含路径、凭据和参数。']);
                }
            }
            $data['site_profile'][$field] = $value;
        }
        return $data;
    }

    private function validateFinance(array $values): array
    {
        $rules = 'payment_entity_match_rules';
        $data = Validator::make($values, [
            'payment_entities' => 'required|array|list|max:200',
            'payment_entities.*' => 'required|array:name,aliases,dingtalk_keywords,is_default,enabled,sort_order',
            'payment_entities.*.name' => 'required|string|max:160|distinct:ignore_case',
            'payment_entities.*.aliases' => 'present|array|list|max:100',
            'payment_entities.*.aliases.*' => 'required|string|max:160',
            'payment_entities.*.dingtalk_keywords' => 'present|array|list|max:100',
            'payment_entities.*.dingtalk_keywords.*' => 'required|string|max:160',
            'payment_entities.*.is_default' => 'required|boolean',
            'payment_entities.*.enabled' => 'required|boolean',
            'payment_entities.*.sort_order' => 'required|integer|min:0|max:2147483647',
            'payment_expense_categories' => 'required|array|list|max:500',
            'payment_expense_categories.*' => 'required|string|max:80|distinct:ignore_case',
            $rules => 'required|array:exclude_keywords,company_keywords,supplemental_matches,fallback_entity',
            "$rules.exclude_keywords" => 'present|array|list|max:200',
            "$rules.exclude_keywords.*" => 'required|string|max:160|distinct:ignore_case',
            "$rules.company_keywords" => 'present|array|list|max:200',
            "$rules.company_keywords.*" => 'required|string|max:160|distinct:ignore_case',
            "$rules.fallback_entity" => 'present|nullable|string|max:160',
            "$rules.supplemental_matches" => 'present|array|list|max:200',
            "$rules.supplemental_matches.*" => 'required|array:keywords,entity',
            "$rules.supplemental_matches.*.keywords" => 'required|array|list|max:100',
            "$rules.supplemental_matches.*.keywords.*" => 'required|string|max:160',
            "$rules.supplemental_matches.*.entity" => 'required|string|max:160',
        ], ['distinct' => '付款主体、费用类别或规则词存在重复，请检查。'])->validate();

        $enabled = $matches = [];
        $defaults = 0;
        foreach ($data['payment_entities'] as &$item) {
            $item['enabled'] = (bool) $item['enabled'];
            $item['is_default'] = (bool) $item['is_default'];
            $item['sort_order'] = (int) $item['sort_order'];
            if ($item['is_default'] && !$item['enabled']) {
                throw ValidationException::withMessages(['payment_entities' => '默认主体必须启用。']);
            }
            if (!$item['enabled']) continue;
            $defaults += (int) $item['is_default'];
            $enabled[] = $item['name'];
            foreach ([$item['name'], ...$item['aliases'], ...$item['dingtalk_keywords']] as $keyword) {
                $this->registerMatch($matches, $keyword, $item['name']);
            }
        }
        unset($item);
        if ($defaults !== 1) throw ValidationException::withMessages(['payment_entities' => '请选择且仅选择一家默认付款主体。']);
        usort($data['payment_entities'], fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);
        foreach ($data[$rules]['supplemental_matches'] as $match) {
            foreach ($match['keywords'] as $keyword) $this->registerMatch($matches, $keyword, $match['entity']);
        }
        $fallback = $data[$rules]['fallback_entity'] ?? '';
        if ($fallback !== '' && !in_array($fallback, $enabled, true)) {
            throw ValidationException::withMessages([$rules => '回退主体已停用或删除，请重新选择。']);
        }
        $data[$rules]['fallback_entity'] = $fallback;

        return $data;
    }

    private function registerMatch(array &$matches, string $keyword, string $name): void
    {
        $token = mb_strtolower($keyword);
        if (isset($matches[$token]) && $matches[$token] !== $name) {
            throw ValidationException::withMessages(['payment_entities' => "「{$keyword}」同时指向多个付款主体。"]);
        }
        $matches[$token] = $name;
    }
}
