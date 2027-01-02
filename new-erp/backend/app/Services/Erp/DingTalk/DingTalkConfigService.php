<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\Attendance\AttendanceAccessService;
use App\Services\Erp\Attendance\AttendanceRuleService;
use App\Services\Erp\Attendance\ChinaStatutoryHolidayService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\PaymentRequestAccess;
use App\Services\Erp\SystemSettingService;
use App\Services\Erp\ThirdPartySecretVaultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DingTalkConfigService
{
    public const CODE_DINGTALK = 'dingtalk';
    public const CATEGORY_OA = 'oa';
    public const ORG_STATUS_KEY = 'erp:dingtalk:stream:org_status';

    private const PROVIDER = '钉钉企业应用';
    private const DOMAINS = ['connection', 'attendance', 'payment', 'calendar', 'org_sync'];
    private const CALENDAR_FIELDS = [
        'standard_work_hours', 'schedule_mode', 'standard', 'summer', 'winter',
        'rest_policy', 'rest_weekdays', 'alternate_base_date', 'statutory_holidays_enabled',
        'company_holidays', 'company_rest_days', 'company_workdays', 'duty_template_keywords',
    ];
    private const REST_PRESETS = ['sunday_only' => [7], 'weekend' => [6, 7], 'single_double' => [7]];
    private const COMPANY_DATES = [
        'company_holidays' => '公司额外放假日',
        'company_rest_days' => '公司统一调休休息日',
        'company_workdays' => '公司统一调休上班日',
    ];
    private const DEFAULT_CONFIG = [
        'timeout' => 15,
        'standard_work_hours' => 8.0,
        'schedule_mode' => 'seasonal',
        'rest_policy' => 'sunday_only',
        'rest_weekdays' => [7],
        'alternate_base_date' => null,
        'statutory_holidays_enabled' => true,
        'company_holidays' => [],
        'company_rest_days' => [],
        'company_workdays' => [],
        'duty_template_keywords' => ['销售', '营销', '内贸', '外贸'],
        'standard' => ['work_start' => '08:00', 'work_end' => '17:00', 'lunch_hours' => 1.0],
        'summer' => ['start_mmdd' => '05-01', 'work_start' => '08:00', 'work_end' => '17:30', 'lunch_hours' => 1.5],
        'winter' => ['start_mmdd' => '10-01', 'work_start' => '08:00', 'work_end' => '17:00', 'lunch_hours' => 1.0],
        'attendance_process_codes' => [
            'leave' => null, 'overtime' => null, 'trip' => null, 'out' => null, 'repair' => null,
        ],
        'org_sync' => [
            'auto_create_enabled' => false,
            'auto_disable_enabled' => false,
        ],
        'payment_sync' => [
            'enabled' => false,
            'process_codes' => [],
            'default_pay_account_id' => null,
            'default_payment_entity' => null,
            'default_expense_category' => null,
        ],
    ];

    public function __construct(
        private readonly ThirdPartySecretVaultService $vault,
        private readonly DingTalkClient $client,
        private readonly DingTalkBindingService $bindings,
        private readonly ChinaStatutoryHolidayService $statutory,
        private readonly AttendanceAccessService $attendanceAccess,
        private readonly AuthContextService $auth,
    ) {}

    public function getConfig(?object $actor = null): array
    {
        $row = $this->query()->first();
        $unpacked = $this->vault->unpack($row?->encrypted_credentials);
        $hasCredentials = isset($unpacked['runtime']['client_id'], $unpacked['runtime']['client_secret']);
        $paymentSummary = null;
        if ($actor && app(PaymentRequestAccess::class)->permissions($actor)['dingtalk_sync']) {
            // 仅返回就绪所需信息。系统配置权限本身不能拿到财务模板、出款账户或付款主体。
            $payment = $this->storedPaymentOptions($row);
            $paymentSummary = [
                'enabled' => (bool) $payment['enabled'],
                'template_count' => count($payment['process_codes']),
                'ready' => $hasCredentials && !empty($row->enabled) && $payment['enabled'] && $payment['process_codes'],
            ];
        }

        return [
            'configured' => $hasCredentials,
            'versions' => $this->versions($row),
            'stream_status' => $this->streamStatus($row, $paymentSummary !== null),
            'can_manage_org_sync' => $actor && $this->canManageOrgSync($actor),
            'org_sync_status' => $this->orgSyncStatus($row),
            'payment_summary' => $paymentSummary,
            'can_manage_company_calendar' => $actor && $this->attendanceAccess->canManageCompanyCalendar($actor),
            'service_code' => self::CODE_DINGTALK,
            'category' => self::CATEGORY_OA,
            'provider_name' => self::PROVIDER,
            'enabled' => (bool) ($row->enabled ?? false),
            'config' => $this->publicConfig($row) + ['org_sync' => $this->publicOrgSync($row)],
            'credentials' => [
                'has_credentials' => $hasCredentials,
                'has_secret_password' => (bool) ($unpacked['has_password'] ?? false),
                'client_id_masked' => $unpacked['masks']['client_id'] ?? '',
                'client_secret_masked' => $unpacked['masks']['client_secret'] ?? '',
                'encryption_algorithm' => 'PBKDF2-SHA256 + AES-256-GCM',
            ],
            'binding_summary' => $this->bindings->summary(),
            'last_check_status' => $row?->last_check_status,
            'last_check_message' => $row?->last_check_message,
            'last_checked_at' => $row?->last_checked_at,
            'business_version' => (int) ($row->business_version ?? 0),
            'updated_by_name' => $row?->updated_by_name,
            'updated_at' => $row?->updated_at,
        ];
    }

    public function saveConfig(array $payload, object $actor): array
    {
        $this->persistConnection($payload, $actor, legacy: true);

        return $this->getConfig($actor);
    }

    public function saveConnection(array $payload, object $actor): array
    {
        $this->persistConnection($payload, $actor);

        return $this->getConfig($actor);
    }

    public function rotateSecret(array $payload, object $actor): array
    {
        $result = $this->persistConnection($payload, $actor, rotate: true);

        return ['service' => $this->getConfig($actor)] + $result;
    }

    public function approvalTemplates(array $input): array
    {
        $data = Validator::make($input, [
            'keyword' => 'nullable|string|max:128',
            'refresh' => 'sometimes|in:0,1,true,false',
        ])->validate();
        $items = $this->client->listApprovalTemplates(filter_var($data['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword === '') return $items;

        return array_values(array_filter($items, static fn ($item) => mb_stripos($item['name'], $keyword) !== false
            || mb_stripos($item['process_code'], $keyword) !== false));
    }

    public function saveAttendanceSync(array $payload, object $actor): array
    {
        $input = $this->configInput($payload);
        abort_unless(array_key_exists('attendance_process_codes', $input), 422, '请提交考勤审批模板配置。');
        DB::transaction(function () use ($payload, $input, $actor): void {
            $row = $this->query()->lockForUpdate()->first();
            $this->checkVersion($row, $payload, 'attendance');
            $patch = $this->attendancePatch($input, $this->publicConfig($row));
            $this->writeDomains($row, $actor, ['attendance'], $patch, audit: 'attendance_sync_config');
        }, 3);

        return $this->getConfig($actor);
    }

    private function canManageOrgSync(object $actor): bool
    {
        $codes = $this->auth->permissionCodes($actor);

        return in_array('system.third_party_service.manage', $codes, true)
            && ($this->auth->isSuperAdmin($actor) || (in_array('system.admin.create', $codes, true)
                && in_array('system.admin.toggle_status', $codes, true)));
    }

    public function saveOrgSync(#[\SensitiveParameter] array $payload, object $actor): array
    {
        abort_unless($this->canManageOrgSync($actor), 403, '没有管理通讯录同步的权限，请核对第三方服务管理、管理员新增和启停权限。');
        abort_if(in_array($payload['clear_default_password'] ?? false, [true, 1, '1'], true)
            && ($payload['default_password'] ?? '') !== '', 422, '不能同时设置和清空初始密码。');
        $data = Validator::make($payload, [
            'auto_create_enabled' => 'required|boolean',
            'auto_disable_enabled' => 'required|boolean',
            'default_password' => ['nullable', 'string', 'min:8', 'max:128', 'confirmed', 'not_regex:/\x00/'],
            'default_password_confirmation' => 'nullable|string|max:128',
            'clear_default_password' => 'sometimes|boolean',
        ], [
            'default_password.min' => '初始密码至少需要 8 个字符。',
            'default_password.max' => '初始密码不能超过 128 个字符。',
            'default_password.confirmed' => '两次输入的初始密码不一致。',
            'default_password.not_regex' => '初始密码不能含空字符。',
        ])->validate();
        $password = $data['default_password'] ?? '';
        $clear = (bool) ($data['clear_default_password'] ?? false);
        abort_if($password !== '' && blank($password), 422, '初始密码不能全为空格。');
        abort_if($password === '' && ($data['default_password_confirmation'] ?? '') !== '', 422, '请填写初始密码。');
        $patch = ['org_sync' => [
            'auto_create_enabled' => (bool) $data['auto_create_enabled'],
            'auto_disable_enabled' => (bool) $data['auto_disable_enabled'],
        ]];
        // 留空不触碰原密文。进入事务的参数只保留版本、开关和显式变更的密文。
        if ($clear || $password !== '') {
            $patch['org_sync_secret'] = $clear ? null : Crypt::encryptString($password);
        }
        $version = array_intersect_key($payload, array_flip(['org_sync_version', 'expected_version']));
        try {
            DB::transaction(function () use ($version, $patch, $actor): void {
                $row = $this->query()->lockForUpdate()->first(['id', 'config_json', 'business_version']);
                $this->checkVersion($row, $version, 'org_sync');
                $this->writeDomains($row, $actor, ['org_sync'], $patch, audit: 'org_sync_config');
            }, 3);
        } catch (QueryException) {
            // 调试模式的 SQL 异常可能拼入 JSON_SET 的密文参数。
            abort(503, '通讯录同步设置保存失败，请稍后重试。');
        }

        return $this->getConfig($actor);
    }

    public function calendarConfig(object $actor): array
    {
        $row = $this->query()->first(['config_json', 'business_version']);

        return [
            'config' => array_intersect_key($this->publicConfig($row), array_flip(self::CALENDAR_FIELDS)),
            'versions' => ['calendar' => $this->versions($row)['calendar']],
            'business_version' => (int) ($row->business_version ?? 0),
            'can_manage' => $this->attendanceAccess->canManageCalendarSettings($actor),
            'can_manage_company_calendar' => $this->attendanceAccess->canManageCompanyCalendar($actor),
        ];
    }

    public function saveCalendar(array $payload, object $actor): array
    {
        DB::transaction(function () use ($payload, $actor): void {
            $row = $this->query()->lockForUpdate()->first(['id', 'config_json', 'business_version']);
            abort_unless($this->attendanceAccess->canManageCalendarSettings($actor), 403, '没有编辑作息与节假日的权限。');
            $this->checkVersion($row, $payload, 'calendar');
            $input = $this->configInput($payload);
            abort_unless(array_intersect_key($input, array_flip(self::CALENDAR_FIELDS)), 422, '请提交作息与节假日配置。');
            $patch = $this->calendarPatch($input, $this->publicConfig($row), $actor);
            $this->writeDomains($row, $actor, ['calendar'], $patch, audit: 'calendar_config');
        }, 3);
        app(AttendanceRuleService::class)->resetCalendarCache();

        return $this->calendarConfig($actor);
    }

    public function checkConnection(array $payload, object $actor): array
    {
        $row = $this->query()->first();
        $stored = $this->credentials($row);
        $pair = $this->inputPair($payload) ?? $stored;
        abort_unless($pair, 422, '请填写钉钉 Client ID 和 Client Secret 后再检测连接。');
        $options = Validator::make($payload, [
            'timeout' => 'sometimes|integer|between:5,30',
            'config.timeout' => 'sometimes|integer|between:5,30',
        ], ['between' => '请求超时须在 5 到 30 秒之间。'])->validate();
        $timeout = (int) ($options['timeout'] ?? $options['config']['timeout'] ?? $this->publicConfig($row)['timeout']);
        $result = $this->client->testConnection(
            $pair['client_id'], $pair['client_secret'], $timeout
        );

        // 仅把本次检测归入相同版本的已保存凭据，防止草稿或换密钥前的慢请求覆盖当前状态。
        if ($row && $pair === $stored) {
            DB::transaction(function () use ($row, $result): void {
                $locked = $this->query()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
                if ($locked && $this->versions($locked)['connection'] === $this->versions($row)['connection']) {
                    $this->query()->where('id', $locked->id)->update($this->checkFields($result));
                }
            }, 3);
        }

        return ['check' => $result, 'service' => $this->getConfig($actor)];
    }

    public function markConnectionVerified(int $connectionVersion, string $message = '钉钉企业应用接口连通正常。'): void
    {
        try {
            // 与 versions() 保持一致，只有未拆分版本的旧配置才回退到总版本。
            // 让版本、启用状态和检测状态在同一次 UPDATE 内生效，避免慢请求替新密钥背书或反复刷新检测时间。
            $this->query()->where('enabled', true)
                ->where(fn (Builder $query) => $query->whereNull('last_check_status')->orWhere('last_check_status', '<>', 'ok'))
                ->where(fn (Builder $query) => $query
                    ->where('config_json->versions->connection', (string) $connectionVersion)
                    ->orWhere(fn (Builder $legacy) => $legacy->whereNull('config_json->versions->connection')
                        ->where('business_version', $connectionVersion)))
                ->update($this->checkFields(['ok' => true, 'message' => $message]));
        } catch (\Throwable) {
            // 健康状态回写失败不能中断已成功的认证，也不能触发业务重试。
        }
    }

    public function decryptSecret(array $payload): array
    {
        $data = Validator::make($payload, ['password' => 'required|string|max:128'], [
            'password.required' => '请输入保存密钥时设置的加密密码。',
        ])->validate();
        $pair = $this->vault->decryptWithPassword(
            self::CODE_DINGTALK, $this->query()->value('encrypted_credentials'), $data['password']
        );

        return ['client_id' => $pair['client_id'], 'client_secret' => $pair['client_secret']];
    }

    public function runtimeCredentials(): ?array
    {
        $row = $this->query()->where('enabled', 1)->first();
        $pair = $this->credentials($row);
        $versions = $this->versions($row);

        return $pair ? $pair + [
            'timeout' => $this->publicConfig($row)['timeout'],
            'business_version' => (int) $row->business_version,
            'connection_version' => $versions['connection'],
            'versions' => $versions,
        ] : null;
    }

    public function activeVersion(): ?int
    {
        $version = $this->query()->where('enabled', true)->value('business_version');

        return $version === null ? null : (int) $version;
    }

    /** 长耗时的通讯录、考勤和规则拉取只锁本次依赖的版本。所有远端读取都依赖同一企业连接。 */
    public function activeDomainVersions(array $domains = [], bool $lock = false): ?array
    {
        $row = $this->query()->where('enabled', true)->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first(['config_json', 'business_version']);

        return $row ? array_intersect_key($this->versions($row), array_flip(['connection', ...$domains])) : null;
    }

    public function scheduleConfig(): array
    {
        return $this->publicConfig($this->query()->first(['config_json']));
    }

    public function companyCalendarVersion(): int
    {
        // 作息独立于应用启停状态，未启用钉钉时也须沿用同一份版本锁。
        return $this->versions($this->query()->first(['config_json', 'business_version']))['calendar'];
    }

    public function lockCompanyCalendarForReading(): int
    {
        // 排班及部门规则写入先取共享锁，确保人数、日类型与结算依据来自同一版公司日历。
        return $this->versions($this->query()->sharedLock()->first(['config_json', 'business_version']))['calendar'];
    }

    /** 同步事务内锁定同一个应用版本，写入前由调用方核对部门日历特例。 */
    public function persistSyncedSchedule(int|array $expectedVersion, array $schedulePatch, object $actor, callable $beforeWrite): array
    {
        return DB::transaction(function () use ($expectedVersion, $schedulePatch, $actor, $beforeWrite): array {
            $row = $this->query()->lockForUpdate()->first(['id', 'enabled', 'business_version', 'config_json']);
            $this->authorizeCompanyCalendar($actor);
            abort_unless($row?->enabled, 422, '请先配置并启用钉钉企业应用。');
            $versions = $this->versions($row);
            // 旧调用传整行版本。新版只需保证预览基于相同应用及公司作息，付款或审批模板变更不作废预览。
            $current = is_int($expectedVersion) ? (int) $row->business_version
                : ['connection' => $versions['connection'], 'calendar' => $versions['calendar']];
            abort_if($current !== $expectedVersion, 409, '钉钉配置已变更，请重新拉取考勤规则。');

            // 钉钉没有换季日期。仅覆盖工作时段，周休数组则需整组替换，避免双休改为单休时留下旧星期。
            $oldConfig = $this->publicConfig($row);
            $keys = array_flip(['summer', 'winter', 'rest_policy', 'rest_weekdays', 'alternate_base_date']);
            $schedulePatch = array_intersect_key($schedulePatch, $keys);
            foreach (['summer', 'winter'] as $season) {
                if (!isset($schedulePatch[$season])) continue;
                $times = array_intersect_key($schedulePatch[$season], self::DEFAULT_CONFIG['standard']);
                $schedulePatch[$season] = array_replace($oldConfig[$season], $times);
            }
            $newConfig = $oldConfig;
            if ($schedulePatch) {
                $validated = $this->validateCalendar(array_replace($oldConfig, $schedulePatch));
                // 复用完整校验，但不让校验器的默认值或排序顺带重写未选中的字段。
                if (isset($schedulePatch['rest_policy'])) $schedulePatch['rest_weekdays'] = $validated['rest_weekdays'];
                $newConfig = array_replace($oldConfig, array_intersect_key($validated, $schedulePatch));
            }
            $beforeWrite($newConfig, $oldConfig);

            $before = array_intersect_key($oldConfig, $keys);
            $after = array_intersect_key($newConfig, $keys);
            $fields = [];
            foreach ($after as $key => $value) {
                if ($value != $before[$key]) $fields[$key] = $value;
            }
            if ($fields) {
                $this->writeDomains($row, $actor, ['calendar'], $fields);
            }

            return [
                'before' => $before, 'after' => $after, 'updated' => (bool) $fields,
                'business_version' => (int) $row->business_version + ($fields ? 1 : 0),
                'calendar_version' => $versions['calendar'] + ($fields ? 1 : 0), 'service_id' => (int) $row->id,
            ];
        }, 3);
    }

    /** 调用方在同一外层事务中核对部门日历特例，按需重算并记录考勤审计。 */
    public function persistCompanyDateOverrides(int $expectedVersion, array $overrides, object $actor, callable $beforeWrite): array
    {
        return DB::transaction(function () use ($expectedVersion, $overrides, $actor, $beforeWrite): array {
            // 先锁再复查权限，避免等待配置写锁期间提交的排班落在事务快照之外。
            $row = $this->query()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
            $this->authorizeCompanyCalendar($actor);
            abort_if($this->versions($row)['calendar'] !== $expectedVersion, 409, '公司日历配置已变更，请刷新后重试。');

            $oldConfig = $this->publicConfig($row);
            $newConfig = $oldConfig;
            $dates = array_fill_keys(array_column($overrides, 'date'), true);
            foreach (array_keys(self::COMPANY_DATES) as $key) {
                $newConfig[$key] = array_values(array_filter($oldConfig[$key], static fn ($entry) =>
                    !isset($dates[is_array($entry) ? $entry['date'] : $entry])));
            }
            foreach ($overrides as $change) {
                $date = $change['date'];
                match ($change['mode']) {
                    'rest_day' => $newConfig['company_rest_days'][] = $date,
                    'workday' => $newConfig['company_workdays'][] = $date,
                    'holiday' => $newConfig['company_holidays'][] = ['date' => $date, 'name' => $change['name'] ?? '公司放假'],
                    'default' => null,
                    default => abort(422, '无效的公司调休类型。'),
                };
            }
            $newConfig = $this->validateCalendar($newConfig);
            $beforeWrite($newConfig, $oldConfig);

            $after = array_intersect_key($newConfig, self::COMPANY_DATES);
            $id = $this->writeDomains($row, $actor, ['calendar'], $after);

            return [
                'before' => array_intersect_key($oldConfig, self::COMPANY_DATES), 'after' => $after,
                'calendar_version' => $expectedVersion + 1,
                'business_version' => (int) ($row->business_version ?? 0) + 1, 'service_id' => $id,
            ];
        }, 3);
    }

    private function authorizeCompanyCalendar(object $actor): void
    {
        abort_unless($this->attendanceAccess->canManageCompanyCalendar($actor), 403, '没有全公司考勤日历管理权限。');
    }

    /** 整页保存总会回传日历，按日期比较，避免只调整应用参数也要求考勤权限。 */
    private function changedCompanyDates(array $before, array $after): array
    {
        $index = static function (array $config): array {
            $days = [];
            foreach (array_keys(self::COMPANY_DATES) as $key) {
                foreach ($config[$key] as $entry) {
                    if ($key === 'company_holidays') {
                        $name = trim($entry['name'] ?? '');
                        $days[$entry['date']] = $key.':'.($name === '' ? '公司放假' : $name);
                    } else {
                        $days[$entry] = $key;
                    }
                }
            }

            return $days;
        };
        $old = $index($before);
        $new = $index($after);

        return array_keys(array_diff_assoc($new, $old) + array_diff_assoc($old, $new));
    }

    /** 工作区与规则助手只需公司日历，不能把审批编码或部门模板配置带给使用者或模型。 */
    public function scheduleReference(): array
    {
        return array_intersect_key($this->scheduleConfig(), array_flip([
            'schedule_mode', 'standard', 'summer', 'winter', 'standard_work_hours', 'rest_policy', 'alternate_base_date',
            'rest_weekdays', 'statutory_holidays_enabled', ...array_keys(self::COMPANY_DATES),
        ]));
    }

    /** 关闭自动放假时仍提供全年法定日预览，实际出勤按日历优先级另行判断。 */
    public function holidays(int $year): array
    {
        $config = $this->scheduleReference();
        $result = [
            'year' => $year,
            'statutory_holidays_enabled' => $config['statutory_holidays_enabled'],
            'statutory_holidays' => array_values($this->statutory->forYear($year)),
        ];
        foreach (array_keys(self::COMPANY_DATES) as $key) {
            $result[$key] = array_values(array_filter($config[$key], static fn ($entry) =>
                str_starts_with(is_array($entry) ? $entry['date'] : $entry, $year.'-')));
        }

        return $result;
    }

    /** 财务入口仅凭子版本判断配置是否变化，不返回应用凭据或密钥掩码。 */
    public function paymentSyncConfig(): array
    {
        $row = $this->query()->first(['enabled', 'business_version', 'config_json', 'encrypted_credentials']);
        $versions = $this->versions($row);
        $sync = $this->paymentOptions($row);
        $enabled = !empty($row->enabled) && $this->credentials($row);
        $message = match (true) {
            !$enabled => '请先在系统配置中配置并启用钉钉企业应用。',
            !$sync['enabled'] => '钉钉报销同步未启用，请先配置审批模板并启用同步。',
            !$sync['process_codes'] => '请先选择钉钉报销或付款审批模板。',
            default => '',
        };

        return [
            'dingtalk_enabled' => $enabled,
            'business_version' => (int) ($row->business_version ?? 0),
            'connection_version' => $versions['connection'],
            'payment_version' => $versions['payment'],
            'stream_status' => $this->streamStatus($row, true),
            'payment_sync' => $sync, 'ready' => $message === '', 'message' => $message,
        ];
    }

    /** Stream 订阅全部企业事件。主循环只做轻量分流，不读取财务目录或凭据，不替代入账前的锁内校验。 */
    public function acceptsPaymentEvent(string $code, int $connectionVersion): bool
    {
        $row = $this->query()->where('enabled', true)->first(['business_version', 'config_json']);
        if (!$row || $this->versions($row)['connection'] !== $connectionVersion) return false;
        $options = $this->storedPaymentOptions($row);

        return $options['enabled'] && in_array($code, $options['process_codes'], true);
    }

    public function acceptsOrgEvent(string $eventType, int $connectionVersion): bool
    {
        $row = $this->query()->where('enabled', true)->first(['business_version', 'config_json']);
        if (!$row || $this->versions($row)['connection'] !== $connectionVersion) return false;
        $options = $this->orgSyncOptions(json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR));

        return match ($eventType) {
            'user_add_org' => $options['auto_create_enabled'],
            'user_leave_org' => $options['auto_disable_enabled'],
            default => false,
        };
    }

    /** 只供事件子进程使用。锁内重读时以当前密码为准，解密失败不能当作管理员主动清空。 */
    public function orgSyncRuntimeConfig(int $connectionVersion, bool $lock = false): ?array
    {
        $row = $this->query()->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first(['enabled', 'business_version', 'config_json']);
        if (!$row) return null;
        $versions = $this->versions($row);
        if ($versions['connection'] !== $connectionVersion) return null;
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $secret = $saved['org_sync_secret'] ?? null;
        $password = null;
        if ($secret !== null && $secret !== '') {
            try {
                $password = Crypt::decryptString($secret);
            } catch (\Throwable) {
                throw new \RuntimeException('通讯录初始密码解密失败，请重新配置。');
            }
            if (blank($password) || mb_strlen($password) < 8 || mb_strlen($password) > 128 || str_contains($password, "\0")) {
                throw new \RuntimeException('通讯录初始密码格式异常，请重新配置。');
            }
        }

        return $this->orgSyncOptions($saved) + [
            'enabled' => (bool) $row->enabled,
            'default_password' => $password,
            'connection_version' => $connectionVersion,
            'org_sync_version' => $versions['org_sync'],
        ];
    }

    private function orgSyncOptions(array $saved): array
    {
        return [
            'auto_create_enabled' => ($saved['org_sync']['auto_create_enabled'] ?? false) === true,
            'auto_disable_enabled' => ($saved['org_sync']['auto_disable_enabled'] ?? false) === true,
        ];
    }

    private function publicOrgSync(?object $row): array
    {
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);

        return $this->orgSyncOptions($saved) + ['has_default_password' => ($saved['org_sync_secret'] ?? '') !== ''];
    }

    /** 网络读完成后、写入付款单前重新锁定同一行。调用方在外层事务中继续持锁至过账完成。 */
    public function assertPaymentSyncCurrent(array $snapshot, bool $lock = true): void
    {
        $row = $this->query()->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first(['enabled', 'config_json', 'business_version']);
        $versions = $this->versions($row);
        abort_unless(!empty($row->enabled) && $this->storedPaymentOptions($row)['enabled']
            && $snapshot['connection_version'] === $versions['connection']
            && $snapshot['payment_version'] === $versions['payment'], 409, '钉钉连接或付款配置已变更，请重新同步。');
    }

    public function savePaymentSyncConfig(array $payload, object $actor): array
    {
        $options = $payload['payment_sync'] ?? $payload;
        $data = Validator::make([
            'payment_sync' => is_array($options) ? array_intersect_key($options, self::DEFAULT_CONFIG['payment_sync']) : null,
        ], [
            'payment_sync' => 'required|array',
            'payment_sync.enabled' => 'sometimes|boolean',
            'payment_sync.process_codes' => 'sometimes|array|list|max:50',
            'payment_sync.process_codes.*' => ['required', 'string', 'distinct:strict', 'max:128', 'regex:/^[!-~]+$/D'],
            'payment_sync.default_pay_account_id' => 'nullable|integer|min:1',
            'payment_sync.default_payment_entity' => 'sometimes|required|string|max:160',
            'payment_sync.default_expense_category' => 'sometimes|required|string|max:80',
        ], [
            'payment_sync.process_codes.*.regex' => '审批模板编码包含无效字符，请移除后重新选择。',
        ])->validate();

        return DB::transaction(function () use ($payload, $data, $actor): array {
            $row = $this->query()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
            abort_unless($row, 422, '请先在第三方服务中配置钉钉企业应用。');
            $this->checkVersion($row, $payload, 'payment', legacy: true);
            $before = $this->paymentOptions($row);
            // 模板列表整体替换，递归合并会使已移除的模板继续自动导入。
            $sync = array_replace($before, $data['payment_sync']);
            $sync['enabled'] = (bool) $sync['enabled'];
            abort_if($sync['enabled'] && !$sync['process_codes'], 422, '启用同步前请勾选审批模板。');
            abort_unless(in_array($sync['default_payment_entity'], app(SystemSettingService::class)->entityNames(), true),
                422, '请选择已启用的付款主体。');
            if ($sync['default_pay_account_id'] !== null) {
                $sync['default_pay_account_id'] = (int) $sync['default_pay_account_id'];
                // 老账户已停用时仍须能立即关闭定时同步。
                if ($sync['enabled'] || $sync['default_pay_account_id'] !== $before['default_pay_account_id']) {
                    abort_unless(DB::table('erp_finance_accounts')->where('id', $sync['default_pay_account_id'])
                        ->where('status', 'enabled')->whereIn('currency', DB::table('erp_finance_currencies')
                            ->where('status', 'enabled')->select('currency_code'))->exists(), 422, '请选择币种与账户均已启用的出款账户。');
                }
            }
            $this->writeDomains($row, $actor, ['payment'], ['payment_sync' => $sync]);
            $operator = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
            DB::table('erp_operation_logs')->insert([
                'module' => 'dingtalk', 'action' => 'payment_sync_config',
                'target_type' => 'erp_third_party_services', 'target_id' => $row->id,
                'old_snapshot' => json_encode($before, JSON_THROW_ON_ERROR),
                'new_snapshot' => json_encode($sync, JSON_THROW_ON_ERROR),
                'operator_id' => $actor->legacy_id, 'operator_name' => $operator, 'created_at' => now(),
            ]);

            return $this->paymentSyncConfig();
        }, 3);
    }

    private function storedPaymentOptions(?object $row): array
    {
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $defaults = self::DEFAULT_CONFIG['payment_sync'];

        return array_replace($defaults, array_intersect_key((array) ($saved['payment_sync'] ?? []), $defaults));
    }

    private function paymentOptions(?object $row): array
    {
        $sync = $this->storedPaymentOptions($row);
        $settings = app(SystemSettingService::class);
        // 配置目录允许停用或改名。只对新同步单回退到有效主体，既有付款单保留原始快照。
        if (!in_array($sync['default_payment_entity'], $settings->entityNames(), true)) {
            $sync['default_payment_entity'] = $settings->defaultEntity();
        }
        $sync['default_expense_category'] ??= $settings->expenseCategories()[0] ?? '';

        return $sync;
    }

    public function seasonForDate(string $date, ?array $config = null): array
    {
        $config ??= $this->scheduleConfig();
        $mode = $config['schedule_mode'] ?? 'seasonal';
        $season = 'standard';
        if ($mode === 'seasonal') {
            $mmdd = substr($date, 5);
            $summer = $config['summer']['start_mmdd'];
            $winter = $config['winter']['start_mmdd'];
            // 两个切换日均包含当天，夏令时起点晚于冬令时起点时，夏令时跨过元旦。
            $isSummer = $summer < $winter
                ? $mmdd >= $summer && $mmdd < $winter
                : $mmdd >= $summer || $mmdd < $winter;
            $season = $isSummer ? 'summer' : 'winter';
        }
        $policy = $config['rest_policy'] ?? 'sunday_only';

        return [
            'schedule_mode' => $mode,
            'season' => $season,
            'season_label' => match ($season) {
                'summer' => '夏令时', 'winter' => '冬令时', default => '全年统一作息',
            },
            'standard_work_hours' => $config['standard_work_hours'],
            'rest_policy' => $policy,
            'rest_weekdays' => self::REST_PRESETS[$policy] ?? $config['rest_weekdays'] ?? [],
            'alternate_base_date' => $policy === 'single_double' ? $config['alternate_base_date'] : null,
            'rest_policy_label' => $this->restPolicyLabel($config),
            'statutory_holidays_enabled' => $config['statutory_holidays_enabled'] ?? true,
        ] + $config[$season] + array_intersect_key($config, self::COMPANY_DATES);
    }

    public function restPolicyLabel(array $config): string
    {
        $policy = $config['rest_policy'] ?? 'sunday_only';
        if ($policy !== 'custom_weekly') {
            return match ($policy) {
                'weekend' => '周末双休', 'single_double' => '大小周（基准周双休）', default => '周日单休',
            };
        }
        $week = [1 => '周一', '周二', '周三', '周四', '周五', '周六', '周日'];
        $labels = array_intersect_key($week, array_flip($config['rest_weekdays'] ?? []));

        return $labels ? '每'.implode('、', $labels).'休' : '无固定周休';
    }

    /** 部门节假日及调班优先，调用方仅在未指定例外时采用公司的每周排休。 */
    public function isRestDay(string $date, array $config): bool
    {
        $day = CarbonImmutable::parse($date, DingTalkClient::TIMEZONE);
        $policy = $config['rest_policy'] ?? self::DEFAULT_CONFIG['rest_policy'];
        if ($policy === 'custom_weekly') return in_array($day->dayOfWeekIso, $config['rest_weekdays'] ?? [], true);
        if (!$day->isSaturday()) return $day->isSunday();
        if ($policy !== 'single_double') return $policy === 'weekend';

        // 未配置基准日时不能让 Carbon 用今天推算，否则同一周六的排休会随查询时间变化。
        $baseDate = trim((string) ($config['alternate_base_date'] ?? ''));
        if ($baseDate === '') return false;

        // 基准日所在的周一至周日双休。用两个周一间的自然日差，跨年、反向推算或第 53 周都不会错位。
        $base = CarbonImmutable::parse($baseDate, DingTalkClient::TIMEZONE);
        return $base->startOfWeek(CarbonImmutable::MONDAY)->diff($day->startOfWeek(CarbonImmutable::MONDAY))->days % 14 === 0;
    }

    private function query(): Builder
    {
        return DB::table('erp_third_party_services')
            ->where('service_code', self::CODE_DINGTALK)->where('category', self::CATEGORY_OA);
    }

    private function credentials(?object $row): ?array
    {
        $runtime = $this->vault->unpack($row?->encrypted_credentials)['runtime'] ?? [];

        return isset($runtime['client_id'], $runtime['client_secret'])
            ? ['client_id' => $runtime['client_id'], 'client_secret' => $runtime['client_secret']]
            : null;
    }

    private function inputPair(array $payload): ?array
    {
        // 禁止将请求中的一半凭据与密钥库里的另一半拼接后发到钉钉。
        $data = Validator::make($payload, [
            'client_id' => ['nullable', 'required_with:client_secret', 'string', 'max:128', 'regex:/^[!-~]+$/D'],
            'client_secret' => ['nullable', 'required_with:client_id', 'string', 'max:256', 'regex:/^[!-~]+$/D'],
        ], [
            'required_with' => '钉钉 Client ID 和 Client Secret 必须同时填写。',
            'regex' => '钉钉应用凭据包含无效字符，请重新复制。',
        ])->validate();

        return filled($data['client_id'] ?? null)
            ? ['client_id' => $data['client_id'], 'client_secret' => $data['client_secret']]
            : null;
    }

    private function versions(?object $row): array
    {
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $versions = [];
        foreach (self::DOMAINS as $domain) {
            // 首次落盘时要同时冻结全部旧版本。逐项懒写会让未保存的域继续跟随总版本漂移。
            $versions[$domain] = (int) ($saved['versions'][$domain] ?? $row->business_version ?? 0);
        }

        return $versions;
    }

    private function checkVersion(?object $row, array $payload, ?string $domain, bool $legacy = false): void
    {
        // 旧整页、换钥和付款表单曾用 expected_version 传总版本。不能简单接受“总版本或子版本任一相等”，
        // 否则旧总版本恰好与新的子版本同值时，会放行已过期的保存。新版换钥和付款显式传各自的 *_version。
        $explicit = $domain && array_key_exists($domain.'_version', $payload);
        $useDomain = $explicit || ($domain && !$legacy && array_key_exists('expected_version', $payload));
        $expected = $explicit ? $payload[$domain.'_version']
            : ($payload['expected_version'] ?? $payload['business_version'] ?? ($domain === null ? 0 : null));
        Validator::make(['expected_version' => $expected], ['expected_version' => 'required|integer|min:0'], [
            'expected_version.required' => '请先读取配置版本。',
        ])->validate();
        $current = $useDomain ? $this->versions($row)[$domain] : (int) ($row->business_version ?? 0);
        abort_if($current !== (int) $expected, 409, '配置已更新，请刷新后重试。');
    }

    /** 所有写入口先锁同一行，再用锁内的最新版本与字段更新。无凭据时作息也可以单独创建禁用配置。 */
    private function writeDomains(
        ?object $row, object $actor, array $domains, array $patch, array $fields = [], ?string $audit = null,
    ): int {
        $previous = $versions = $this->versions($row);
        foreach ($domains as $domain) ++$versions[$domain];
        $patch['versions'] = $versions;
        $fields += [
            'business_version' => (int) ($row->business_version ?? 0) + 1,
            'updated_by_legacy_id' => (int) $actor->legacy_id,
            'updated_by_name' => mb_substr((string) (($actor->nickname ?? '') ?: ($actor->username ?? '')), 0, 120),
            'updated_at' => now(),
        ];
        if ($row && $row->config_json !== null && $row->config_json !== '[]') {
            // JSON_SET 不对未涉及的域做解码再编码，保留旧数据中的空对象及未识别字段。
            abort_unless(str_starts_with(ltrim($row->config_json), '{'), 422, '钉钉配置格式异常，请先检查配置。');
            foreach ($patch as $key => $value) {
                // PDO 会按字符串绑定浮点数。只对已校验、强制转为浮点的标准工时生成 JSON 数字。
                $fields['config_json->'.$key] = is_float($value)
                    ? DB::raw(json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)) : $value;
            }
        } else {
            $fields['config_json'] = json_encode($patch + self::DEFAULT_CONFIG, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        if ($row) {
            $this->query()->where('id', $row->id)->update($fields);
            $id = (int) $row->id;
        } else {
            try {
                $id = DB::table('erp_third_party_services')->insertGetId($fields + [
                    'service_code' => self::CODE_DINGTALK, 'category' => self::CATEGORY_OA,
                    'provider_name' => self::PROVIDER, 'enabled' => false, 'created_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                abort(409, '钉钉配置已创建，请刷新后重试。');
            }
        }

        if ($audit !== null) {
            // 考勤工作台与付款同步已有各自的审计。设置入口只记公开配置和变更版本，绝不保存密钥、密码或财务配置。
            $touched = array_flip($domains);
            $before = array_intersect_key($this->publicConfig($row), $patch);
            $after = array_intersect_key($patch, $before);
            if (isset($patch['org_sync'])) {
                // 审计复用公开投影，只记录是否设密。更换应用触发的自动清空也必须走同一路径。
                $before['org_sync'] = $this->publicOrgSync($row);
                $after['org_sync'] = $this->orgSyncOptions($patch) + [
                    'has_default_password' => array_key_exists('org_sync_secret', $patch)
                        ? $patch['org_sync_secret'] !== null : $before['org_sync']['has_default_password'],
                ];
            }
            $before['versions'] = array_intersect_key($previous, $touched);
            $after['versions'] = array_intersect_key($versions, $touched);
            if (isset($fields['enabled'])) {
                $before['enabled'] = (bool) ($row->enabled ?? false);
                $after['enabled'] = $fields['enabled'];
            }
            if (isset($fields['encrypted_credentials'])) $after['credentials_updated'] = true;
            DB::table('erp_operation_logs')->insert([
                'module' => 'dingtalk', 'action' => $audit, 'target_type' => 'erp_third_party_services', 'target_id' => $id,
                'old_snapshot' => json_encode($before, JSON_THROW_ON_ERROR),
                'new_snapshot' => json_encode($after, JSON_THROW_ON_ERROR),
                'operator_id' => $actor->legacy_id, 'operator_name' => mb_substr($fields['updated_by_name'], 0, 100),
                'created_at' => $fields['updated_at'],
            ]);
        }

        return $id;
    }

    private function orgSyncStatus(?object $row): ?array
    {
        try {
            $status = Cache::get(self::ORG_STATUS_KEY);
        } catch (\Throwable) {
            return null;
        }
        if (!$row || !is_array($status) || ($status['connection_version'] ?? null) !== $this->versions($row)['connection']) {
            return null;
        }

        return array_intersect_key($status, array_flip(['last_event_at', 'last_event_type', 'last_summary', 'last_warning']));
    }

    private function streamStatus(?object $row, bool $includeEvents): array
    {
        $offline = ['connected' => false];
        try {
            $status = Cache::get('erp:dingtalk:stream:status');
        } catch (\Throwable) {
            // 心跳缓存不可用只影响在线提示，不能阻断手工补拉和配置保存。
            return $offline;
        }
        if (!is_array($status) || empty($row->enabled)
            || (isset($status['connection_version']) && $status['connection_version'] !== $this->versions($row)['connection'])) {
            return $offline;
        }
        // 换钥后不能显示旧连接或旧企业事件，未获付款权限者只可查看连接健康状态。
        $keys = ['connected', 'last_heartbeat_at'];
        if ($includeEvents) {
            $keys = [...$keys, 'pid', 'started_at', 'last_event_at', 'last_event_summary', 'last_error', 'events_processed'];
        }

        return array_intersect_key($status, array_flip($keys)) + $offline;
    }

    private function configInput(array $payload): array
    {
        $data = Validator::make($payload, ['config' => 'sometimes|array'])->validate();

        return $payload + ($data['config'] ?? []);
    }

    private function attendancePatch(array $input, array $old): array
    {
        if (!array_key_exists('attendance_process_codes', $input)) return [];
        $codes = $input['attendance_process_codes'];
        abort_unless(is_array($codes) || $codes === null, 422, '请核对考勤审批模板配置。');
        $codes = $codes ? array_replace($old['attendance_process_codes'], $codes) : self::DEFAULT_CONFIG['attendance_process_codes'];
        $valid = Validator::make(['attendance_process_codes' => $codes], [
            'attendance_process_codes' => 'required|array:leave,overtime,trip,out,repair|size:5',
            'attendance_process_codes.*' => ['nullable', 'string', 'distinct:strict', 'max:128', 'regex:/^PROC-[A-Za-z0-9_-]+$/D'],
        ], [
            'attendance_process_codes.*.regex' => '考勤审批模板编码无效，请更换或清空。',
            'attendance_process_codes.*.distinct' => '各类考勤审批不能使用相同的流程码。',
        ])->validate();
        foreach ($valid['attendance_process_codes'] as $type => $code) {
            if (blank($code)) $valid['attendance_process_codes'][$type] = null;
        }

        return $valid;
    }

    private function calendarPatch(array $input, array $old, object $actor): array
    {
        $keys = array_flip(self::CALENDAR_FIELDS);
        $patch = array_intersect_key($input, $keys);
        if (!$patch) return [];
        // 日期、周休和关键词列表按整组替换，递归合并会将已删除的末项带回。时段则允许只改午休。
        foreach (['summer', 'winter', 'standard'] as $key) {
            if (is_array($patch[$key] ?? null)) $patch[$key] += $old[$key];
        }
        $valid = $this->validateCalendar($patch + $old);
        if ($this->changedCompanyDates($old, $valid)) {
            $this->authorizeCompanyCalendar($actor);
        } else {
            // 未更改的日期不能仅因表单排序不同而被无全公司权限的管理员重写。
            $patch = array_diff_key($patch, self::COMPANY_DATES);
        }
        if (isset($patch['rest_policy'])) {
            $patch['rest_weekdays'] = $valid['rest_weekdays'];
            if ($patch['rest_policy'] !== 'single_double') $valid['alternate_base_date'] = $patch['alternate_base_date'] = null;
        }

        return array_intersect_key($valid, $patch);
    }

    private function persistConnection(array $payload, object $actor, bool $rotate = false, bool $legacy = false): array
    {
        $input = $this->configInput($payload);
        $data = Validator::make($rotate ? $payload : $input, [
            'enabled' => $rotate ? 'sometimes|boolean' : 'required|boolean',
            'timeout' => 'sometimes|integer|between:5,30',
            'encryption_password' => 'nullable|string|min:4|max:128',
            'verify_before_save' => 'sometimes|boolean',
        ], [
            'timeout.between' => '请求超时须在 5 到 30 秒之间。',
            'encryption_password.min' => '密钥加密密码长度不能少于 4 位。',
        ])->validate();
        $row = $this->query()->first();
        $domain = $legacy ? null : 'connection';
        $this->checkVersion($row, $payload, $domain, $rotate);
        $stored = $this->credentials($row);
        $pair = $this->inputPair($payload);
        abort_if($rotate && !$stored, 422, '请先保存钉钉企业应用凭据。');
        abort_if(!$pair && ($rotate || !$stored), 422, '请完整填写钉钉 Client ID 和 Client Secret。');
        abort_if(!$legacy && !$rotate && $pair && $row?->encrypted_credentials !== null, 422, '已有应用凭据，请通过更换密钥更新。');

        $changes = $rotate ? [] : ['enabled' => (bool) $data['enabled']];
        $changingApp = $pair && $pair['client_id'] !== ($stored['client_id'] ?? null);
        $check = null;
        if ($pair) {
            abort_if(blank($data['encryption_password'] ?? null), 422, '保存新密钥时请设置加密密码（至少 4 位）。');
            // 外部请求及密钥派生在事务外完成，写入前重新校验版本。
            if (!empty($data['verify_before_save'])) {
                $timeout = (int) ($data['timeout'] ?? $this->publicConfig($row)['timeout']);
                $check = $this->client->testConnection($pair['client_id'], $pair['client_secret'], $timeout);
                abort_unless($check['ok'], 422, '钉钉凭据检测失败：'.$check['message']);
            }
            $changes['encrypted_credentials'] = $this->vault->encrypt(self::CODE_DINGTALK, $pair, $data['encryption_password']);
            $changes['credential_mask'] = ThirdPartySecretVaultService::maskSecret($pair['client_id']);
            $changes += $this->checkFields($check);
        }

        $domains = DB::transaction(function () use (
            $domain, $rotate, $legacy, $payload, $data, $input, $changes, $changingApp, $actor
        ): array {
            $locked = $this->query()->lockForUpdate()->first();
            $this->checkVersion($locked, $payload, $domain, $rotate);
            $domains = ['connection'];
            $patch = !$rotate && isset($data['timeout']) ? ['timeout' => (int) $data['timeout']] : [];
            if ($legacy) {
                // 旧 PUT 使用整行版本，按实际提交范围拆分，始终忽略 payment_sync 与客户端传来的子版本表。
                $old = $this->publicConfig($locked);
                $attendance = $this->attendancePatch($input, $old);
                $calendar = $this->calendarPatch($input, $old, $actor);
                if ($attendance) $domains[] = 'attendance';
                if ($calendar) $domains[] = 'calendar';
                $patch += $attendance + $calendar;
            }
            if ($changingApp) {
                // 钉钉 userid 只在企业内唯一，与绑定写入共用配置行锁；首次在日历行录入凭据不属于换应用。
                abort_if(DB::table('erp_dingtalk_user_bindings')->exists(), 409, '已有员工绑定，请先解除绑定再切换钉钉应用。');
                $patch['org_sync'] = self::DEFAULT_CONFIG['org_sync'];
                $patch['org_sync_secret'] = null;
                $domains[] = 'org_sync';
                if ($locked?->encrypted_credentials !== null) {
                    $patch['attendance_process_codes'] = self::DEFAULT_CONFIG['attendance_process_codes'];
                    $patch['payment_sync'] = ['enabled' => false, 'process_codes' => []] + $this->storedPaymentOptions($locked);
                    $domains = array_unique([...$domains, 'attendance', 'payment']);
                }
            }
            $action = $rotate ? 'rotate_secret' : ($legacy ? 'save_config' : 'connection_config');
            $this->writeDomains($locked, $actor, $domains, $patch, $changes, $action);

            return $domains;
        }, 3);

        if (in_array('calendar', $domains, true)) app(AttendanceRuleService::class)->resetCalendarCache();
        if ($pair || (!$rotate && (bool) $row?->enabled !== $changes['enabled'])) {
            foreach (array_unique(array_filter([$stored['client_id'] ?? null, $pair['client_id'] ?? null])) as $clientId) {
                $this->client->forgetCache($clientId);
            }
        }

        return ['check' => $check, 'application_changed' => $changingApp];
    }

    private function checkFields(?array $result): array
    {
        return [
            'last_check_status' => $result ? ($result['ok'] ? 'ok' : 'failed') : null,
            'last_check_message' => $result ? mb_substr($result['message'], 0, 500) : null,
            'last_checked_at' => $result ? now() : null,
        ];
    }

    private function publicConfig(?object $row): array
    {
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $config = array_replace(self::DEFAULT_CONFIG, array_intersect_key($saved, self::DEFAULT_CONFIG));
        // 作息与考勤也复用此配置，通讯录和财务仅由各自的白名单投影公开。
        unset($config['payment_sync'], $config['org_sync']);
        // 旧版双休配置没有星期数组，不能沿用单休的默认 [7]。
        $config['rest_weekdays'] = self::REST_PRESETS[$config['rest_policy']] ?? $config['rest_weekdays'];
        $config['duty_template_keywords'] ??= self::DEFAULT_CONFIG['duty_template_keywords'];
        foreach (['summer', 'winter', 'standard', 'attendance_process_codes'] as $season) {
            // 旧配置可能没有整组流程码，已明确清空的单项保持 null。部门关键词列表则允许整组置空。
            $defaults = self::DEFAULT_CONFIG[$season];
            $config[$season] = array_replace($defaults, array_intersect_key((array) $config[$season], $defaults));
        }

        return $config;
    }

    private function validateCalendar(array $config): array
    {
        if (is_string($config['rest_policy']) && isset(self::REST_PRESETS[$config['rest_policy']])) {
            $config['rest_weekdays'] = self::REST_PRESETS[$config['rest_policy']];
        }
        $rules = [
            'standard_work_hours' => 'required|numeric|gt:0|max:24',
            'schedule_mode' => 'required|string|in:seasonal,all_year',
            'rest_policy' => 'required|string|in:sunday_only,weekend,single_double,custom_weekly',
            'rest_weekdays' => 'present|array|list|max:6',
            'rest_weekdays.*' => 'required|integer:strict|between:1,7|distinct:strict',
            'alternate_base_date' => 'nullable|required_if:rest_policy,single_double|date_format:Y-m-d',
            'statutory_holidays_enabled' => 'required|boolean:strict',
            'company_holidays.*' => 'required|array:date,name',
            'company_holidays.*.name' => 'nullable|string',
            'duty_template_keywords' => 'array|list|max:50',
            'duty_template_keywords.*' => 'required|string|max:80|distinct:strict',
        ];
        foreach (array_keys(self::COMPANY_DATES) as $key) {
            $rules[$key] = 'present|array|list|max:365';
            $rules[$key.($key === 'company_holidays' ? '.*.date' : '.*')] = [
                'required', 'string', 'date_format:Y-m-d', 'not_regex:/^0000-/',
            ];
        }
        foreach (['summer', 'winter', 'standard'] as $season) {
            $rules[$season] = 'required|array:work_start,work_end,lunch_hours'.($season === 'standard' ? '' : ',start_mmdd');
            if ($season !== 'standard') {
                $rules[$season.'.start_mmdd'] = ['required', 'string', 'regex:/^[0-9]{2}-[0-9]{2}$/D'];
            }
            $rules[$season.'.work_start'] = 'required|date_format:H:i';
            $rules[$season.'.work_end'] = 'required|date_format:H:i';
            $rules[$season.'.lunch_hours'] = 'required|numeric|min:0|max:24';
        }
        $data = Validator::make($config, $rules, [
            'standard_work_hours.numeric' => '标准工时须为数字。',
            'standard_work_hours.gt' => '标准工时须大于 0 小时。',
            'standard_work_hours.max' => '标准工时不能超过 24 小时。',
            'schedule_mode.in' => '请选择全年统一作息或冬夏令时。',
            'rest_policy.in' => '请选择周日单休、周末双休、大小周或自定义每周休息日。',
            'rest_weekdays.max' => '每周最多休息 6 天。',
            'rest_weekdays.*.integer' => '每周休息日须为 1 至 7 的整数。',
            'rest_weekdays.*.between' => '每周休息日须为 1 至 7 的整数。',
            'rest_weekdays.*.distinct' => '每周休息日不能重复。',
            'statutory_holidays_enabled.boolean' => '法定节假日开关须为布尔值。',
            'company_holidays.max' => '公司额外放假日最多 365 条。',
            'company_rest_days.max' => '公司统一调休休息日最多 365 条。',
            'company_workdays.max' => '公司统一调休上班日最多 365 条。',
            'company_holidays.*.date.required' => '请填写公司额外放假日期。',
            'company_holidays.*.date.date_format' => '请填写有效的公司放假日期（YYYY-MM-DD）。',
            'company_rest_days.*.date_format' => '请填写有效的调休休息日期（YYYY-MM-DD）。',
            'company_workdays.*.date_format' => '请填写有效的调休上班日期（YYYY-MM-DD）。',
            'alternate_base_date.required_if' => '请选择双休基准周内的日期。',
            'alternate_base_date.date_format' => '请填写有效的基准日期（YYYY-MM-DD）。',
            'duty_template_keywords.*.distinct' => '部门关键词不能重复。',
            'regex' => '请按 MM-DD 填写作息起始月日。',
            'date_format' => '请按 HH:MM 填写上下班时间。',
        ])->validate();
        sort($data['rest_weekdays']);
        $assigned = [];
        foreach (self::COMPANY_DATES as $key => $label) {
            $entries = [];
            foreach ($data[$key] as $entry) {
                $date = $key === 'company_holidays' ? $entry['date'] : $entry;
                if (isset($assigned[$date]) && $assigned[$date] !== $label) {
                    abort(422, "{$date} 不能同时设为{$assigned[$date]}和{$label}。");
                }
                $assigned[$date] = $label;
                if ($key === 'company_holidays') {
                    $name = trim($entry['name'] ?? '');
                    abort_if(mb_strlen($name) > 40, 422, "{$date} 的公司放假名称最多 40 字。");
                    $entry = ['date' => $date, 'name' => $name === '' ? '公司放假' : $name];
                }
                $entries[$date] = $entry;
            }
            ksort($entries);
            $data[$key] = array_values($entries);
        }
        $data['standard_work_hours'] = (float) $data['standard_work_hours'];
        foreach (['summer' => '夏令时', 'winter' => '冬令时', 'standard' => '全年作息'] as $key => $label) {
            $season = $data[$key];
            if ($key !== 'standard') {
                [$month, $day] = explode('-', $season['start_mmdd']);
                abort_unless(checkdate((int) $month, (int) $day, 2000), 422, $label.'起始月日无效。');
            }
            [$startHour, $startMinute] = explode(':', $season['work_start']);
            [$endHour, $endMinute] = explode(':', $season['work_end']);
            $minutes = ($endHour - $startHour) * 60 + $endMinute - $startMinute;
            $data[$key]['lunch_hours'] = (float) $season['lunch_hours'];
            abort_if($minutes <= 0, 422, $label.'下班时间须晚于上班时间。');
            abort_if($data[$key]['lunch_hours'] * 60 >= $minutes, 422, $label.'午休时长须小于上下班跨度。');
        }
        abort_if($data['summer']['start_mmdd'] === $data['winter']['start_mmdd'], 422, '冬夏令时的起始月日不能相同。');

        return $data + $config;
    }
}
