<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\Attendance\AttendanceAccessService;
use App\Services\Erp\Attendance\AttendanceRuleService;
use App\Services\Erp\Attendance\ChinaStatutoryHolidayService;
use App\Services\Erp\SystemSettingService;
use App\Services\Erp\ThirdPartySecretVaultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DingTalkConfigService
{
    public const CODE_DINGTALK = 'dingtalk';
    public const CATEGORY_OA = 'oa';

    private const PROVIDER = '钉钉企业应用';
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
    ) {}

    public function getConfig(?object $actor = null): array
    {
        $row = $this->query()->first();
        $unpacked = $this->vault->unpack($row?->encrypted_credentials);

        return [
            'configured' => $row !== null,
            'can_manage_company_calendar' => $actor && $this->attendanceAccess->canManageCompanyCalendar($actor),
            'service_code' => self::CODE_DINGTALK,
            'category' => self::CATEGORY_OA,
            'provider_name' => self::PROVIDER,
            'enabled' => (bool) ($row->enabled ?? false),
            'config' => $this->publicConfig($row),
            'credentials' => [
                'has_credentials' => isset($unpacked['runtime']['client_id'], $unpacked['runtime']['client_secret']),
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
        $this->persist($payload, $actor, false);

        return $this->getConfig($actor);
    }

    public function rotateSecret(array $payload, object $actor): array
    {
        $result = $this->persist($payload, $actor, true);

        return ['service' => $this->getConfig($actor)] + $result;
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
            $this->query()->where('business_version', $row->business_version)->update($this->checkFields($result));
        }

        return ['check' => $result, 'service' => $this->getConfig($actor)];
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

        return $pair ? $pair + [
            'timeout' => $this->publicConfig($row)['timeout'],
            'business_version' => (int) $row->business_version,
        ] : null;
    }

    public function activeVersion(): ?int
    {
        $version = $this->query()->where('enabled', true)->value('business_version');

        return $version === null ? null : (int) $version;
    }

    public function scheduleConfig(): array
    {
        return $this->publicConfig($this->query()->first(['config_json']));
    }

    public function companyCalendarVersion(): int
    {
        // 作息独立于应用启停状态，未启用钉钉时也须沿用同一份版本锁。
        return (int) ($this->query()->value('business_version') ?? 0);
    }

    public function lockCompanyCalendarForReading(): int
    {
        // 排班及部门规则写入先取共享锁，确保人数、日类型与结算依据来自同一版公司日历。
        return (int) $this->query()->sharedLock()->value('business_version');
    }

    /** 同步事务内锁定同一个应用版本，写入前由调用方核对部门日历特例。 */
    public function persistSyncedSchedule(int $expectedVersion, array $schedulePatch, object $actor, callable $beforeWrite): array
    {
        return DB::transaction(function () use ($expectedVersion, $schedulePatch, $actor, $beforeWrite): array {
            $row = $this->query()->lockForUpdate()->first(['id', 'enabled', 'business_version', 'config_json']);
            $this->authorizeCompanyCalendar($actor);
            abort_unless($row?->enabled, 422, '请先配置并启用钉钉企业应用。');
            abort_if((int) $row->business_version !== $expectedVersion, 409, '钉钉配置已变更，请重新拉取考勤规则。');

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
                $validated = $this->validateConfig(array_replace($oldConfig, $schedulePatch));
                // 复用完整校验，但不让校验器的默认值或排序顺带重写未选中的字段。
                if (isset($schedulePatch['rest_policy'])) $schedulePatch['rest_weekdays'] = $validated['rest_weekdays'];
                $newConfig = array_replace($oldConfig, array_intersect_key($validated, $schedulePatch));
            }
            $beforeWrite($newConfig, $oldConfig);

            $before = array_intersect_key($oldConfig, $keys);
            $after = array_intersect_key($newConfig, $keys);
            $fields = [];
            foreach ($after as $key => $value) {
                if ($value != $before[$key]) $fields['config_json->'.$key] = $value;
            }
            if ($fields) {
                // 采用 JSON_SET 只更新作息的变化项，保留支付、公司调休、凭据及其他配置原值。
                abort_unless(str_starts_with(ltrim((string) $row->config_json), '{'), 422, '钉钉配置格式异常，请先检查配置。');
                $this->query()->where('id', $row->id)->update($fields + [
                    'business_version' => $expectedVersion + 1,
                    'updated_by_legacy_id' => (int) $actor->legacy_id,
                    'updated_by_name' => mb_substr((string) (($actor->nickname ?? '') ?: ($actor->username ?? '')), 0, 120),
                    'updated_at' => now(),
                ]);
            }

            return [
                'before' => $before, 'after' => $after, 'updated' => (bool) $fields,
                'business_version' => $expectedVersion + ($fields ? 1 : 0), 'service_id' => (int) $row->id,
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
            abort_if((int) ($row->business_version ?? 0) !== $expectedVersion, 409, '公司日历配置已变更，请刷新后重试。');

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
            $newConfig = $this->validateConfig($newConfig);
            $beforeWrite($newConfig, $oldConfig);

            $after = array_intersect_key($newConfig, self::COMPANY_DATES);
            $fields = [
                'business_version' => $expectedVersion + 1,
                'updated_by_legacy_id' => (int) $actor->legacy_id,
                'updated_by_name' => mb_substr((string) (($actor->nickname ?? '') ?: ($actor->username ?? '')), 0, 120),
                'updated_at' => now(),
            ];
            if ($row && $row->config_json !== null && $row->config_json !== '[]') {
                // JSON_SET 只替换三组日期，避免解码再编码改变财务配置、空对象或其他未识别字段。
                abort_unless(str_starts_with(ltrim($row->config_json), '{'), 422, '钉钉配置格式异常，请先检查配置。');
                foreach ($after as $key => $entries) {
                    $fields['config_json->'.$key] = $entries;
                }
            } else {
                $fields['config_json'] = json_encode($after + self::DEFAULT_CONFIG, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            }
            if ($row) {
                $id = (int) $row->id;
                $this->query()->where('id', $id)->update($fields);
            } else {
                try {
                    $id = DB::table('erp_third_party_services')->insertGetId($fields + [
                        'service_code' => self::CODE_DINGTALK, 'category' => self::CATEGORY_OA,
                        'provider_name' => self::PROVIDER, 'enabled' => false, 'created_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    abort(409, '公司日历配置已变更，请刷新后重试。');
                }
            }

            return [
                'before' => array_intersect_key($oldConfig, self::COMPANY_DATES), 'after' => $after,
                'business_version' => $fields['business_version'], 'service_id' => $id,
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

    /** 财务配置与考勤共用版本锁，但不向财务接口返回应用凭据或密钥掩码。 */
    public function paymentSyncConfig(): array
    {
        $row = $this->query()->first(['enabled', 'business_version', 'config_json']);
        $sync = $this->paymentOptions($row);
        $message = match (true) {
            empty($row->enabled) => '请先在第三方服务中配置并启用钉钉企业应用。',
            !$sync['enabled'] => '钉钉报销同步未启用，请先配置审批模板并启用同步。',
            !$sync['process_codes'] => '请先配置钉钉报销或付款审批模板编码。',
            default => '',
        };

        return [
            'dingtalk_enabled' => (bool) ($row->enabled ?? false),
            'business_version' => (int) ($row->business_version ?? 0),
            'payment_sync' => $sync, 'ready' => $message === '', 'message' => $message,
        ];
    }

    public function savePaymentSyncConfig(array $payload, object $actor): array
    {
        $options = $payload['payment_sync'] ?? $payload;
        $data = Validator::make([
            'expected_version' => $payload['expected_version'] ?? $payload['business_version'] ?? null,
            'payment_sync' => is_array($options) ? array_intersect_key($options, self::DEFAULT_CONFIG['payment_sync']) : null,
        ], [
            'expected_version' => 'required|integer|min:0',
            'payment_sync' => 'required|array',
            'payment_sync.enabled' => 'sometimes|boolean',
            'payment_sync.process_codes' => 'sometimes|array|list|max:50',
            'payment_sync.process_codes.*' => ['required', 'string', 'distinct:strict', 'max:128', 'regex:/^[!-~]+$/D'],
            'payment_sync.default_pay_account_id' => 'nullable|integer|min:1',
            'payment_sync.default_payment_entity' => 'sometimes|required|string|max:160',
            'payment_sync.default_expense_category' => 'sometimes|required|string|max:80',
        ], [
            'expected_version.required' => '请先读取钉钉同步配置版本。',
            'payment_sync.process_codes.*.regex' => '审批模板编码包含无效字符，请重新复制。',
        ])->validate();

        return DB::transaction(function () use ($data, $actor): array {
            $row = $this->query()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
            abort_unless($row, 422, '请先在第三方服务中配置钉钉企业应用。');
            abort_if((int) $row->business_version !== (int) $data['expected_version'], 409, '钉钉配置已变更，请刷新后重试。');
            $before = $this->paymentOptions($row);
            // 模板列表整体替换，递归合并会使已移除的模板继续自动导入。
            $sync = array_replace($before, $data['payment_sync']);
            $sync['enabled'] = (bool) $sync['enabled'];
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
            if ($before === $sync) return $this->paymentSyncConfig();

            $config = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $config['payment_sync'] = $sync;
            $operator = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
            $this->query()->where('id', $row->id)->update([
                'config_json' => json_encode($config, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                'business_version' => (int) $row->business_version + 1,
                'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $operator, 'updated_at' => now(),
            ]);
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

    private function paymentOptions(?object $row): array
    {
        $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $defaults = self::DEFAULT_CONFIG['payment_sync'];

        $sync = array_replace($defaults, array_intersect_key((array) ($saved['payment_sync'] ?? []), $defaults));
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

    private function persist(array $payload, object $actor, bool $rotate): array
    {
        $payload['expected_version'] ??= $payload['business_version'] ?? 0;
        $data = Validator::make($payload, [
            'expected_version' => 'required|integer|min:0',
            'enabled' => $rotate ? 'sometimes|boolean' : 'required|boolean',
            'config' => 'sometimes|array',
            'encryption_password' => 'nullable|string|min:4|max:128',
            'verify_before_save' => 'sometimes|boolean',
        ], ['encryption_password.min' => '密钥加密密码长度不能少于 4 位。'])->validate();
        $version = (int) $data['expected_version'];
        $row = $this->query()->first();
        abort_if($rotate && ! $row, 422, '请先保存钉钉企业应用配置。');
        abort_unless((int) ($row->business_version ?? 0) === $version, 409, '配置已更新，请刷新后重试。');

        $stored = $this->credentials($row);
        $pair = $this->inputPair($payload);
        abort_if(! $pair && ($rotate || ! $stored), 422, '请完整填写钉钉 Client ID 和 Client Secret。');
        $oldConfig = $config = $this->publicConfig($row);
        $changedDates = [];
        if (! $rotate) {
            $input = array_intersect_key($payload + ($data['config'] ?? []), self::DEFAULT_CONFIG);
            // 考勤/应用管理权限不能代替财务权限，也不能用旧页面提交的数据覆盖财务配置。
            unset($input['payment_sync']);
            // 列表按整组替换。递归合并会在清空调休或缩短列表时补回已删除日期。
            foreach (['duty_template_keywords', 'rest_weekdays', ...array_keys(self::COMPANY_DATES)] as $key) {
                if (!array_key_exists($key, $input)) continue;
                $config[$key] = $input[$key];
                unset($input[$key]);
            }
            if (array_key_exists('attendance_process_codes', $input) && in_array($input['attendance_process_codes'], [null, []], true)) {
                $input['attendance_process_codes'] = self::DEFAULT_CONFIG['attendance_process_codes'];
            }
            $config = $this->validateConfig(array_replace_recursive($config, $input));
            $changedDates = $this->changedCompanyDates($oldConfig, $config);
            if ($changedDates) $this->authorizeCompanyCalendar($actor);
        }

        $now = now();
        $changes = [
            'business_version' => $version + 1,
            'updated_by_legacy_id' => (int) $actor->legacy_id,
            'updated_by_name' => mb_substr((string) (($actor->nickname ?? '') ?: ($actor->username ?? '')), 0, 120),
            'updated_at' => $now,
        ];
        if (! $rotate) {
            $changes['enabled'] = (bool) $data['enabled'];
        }
        $changingApp = $pair && $pair['client_id'] !== ($stored['client_id'] ?? null);
        if (! $rotate || $changingApp) {
            // 不同企业的模板不能通用。即使旧页面回传整份草稿，换应用也必须清除原流程码。
            // 仅初次录入允许直接配置新模板。同应用保存作息时原样保留财务配置，不固化运行时默认值。
            $saved = json_decode($row->config_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $config['payment_sync'] = $changingApp ? self::DEFAULT_CONFIG['payment_sync'] : ($saved['payment_sync'] ?? self::DEFAULT_CONFIG['payment_sync']);
            // 通过考勤先建的禁用行没有旧应用，首次录入凭据时允许一并设置流程码。
            if ($changingApp && $row?->encrypted_credentials !== null) {
                $config['attendance_process_codes'] = self::DEFAULT_CONFIG['attendance_process_codes'];
            }
            $changes['config_json'] = json_encode($config + $saved, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }

        $check = null;
        if ($pair) {
            abort_if(blank($data['encryption_password'] ?? null), 422, '保存新密钥时请设置加密密码（至少 4 位）。');
            // 外部请求及密钥派生在事务外完成，写入前重新校验版本。
            if (! empty($data['verify_before_save'])) {
                $check = $this->client->testConnection($pair['client_id'], $pair['client_secret'], $config['timeout']);
                abort_unless($check['ok'], 422, '钉钉凭据检测失败：'.$check['message']);
            }
            $changes['encrypted_credentials'] = $this->vault->encrypt(self::CODE_DINGTALK, $pair, $data['encryption_password']);
            $changes['credential_mask'] = ThirdPartySecretVaultService::maskSecret($pair['client_id']);
            $changes += $this->checkFields($check);
        }

        try {
            DB::transaction(function () use ($version, $pair, $stored, $changes, $now): void {
                $locked = $this->query()->lockForUpdate()->first();
                abort_unless((int) ($locked->business_version ?? 0) === $version, 409, '配置已更新，请刷新后重试。');
                // 钉钉 userid 只在企业内唯一。与绑定写入共用配置行锁，避免换应用后把旧绑定用于新企业。
                if ($pair && $pair['client_id'] !== ($stored['client_id'] ?? null)) {
                    abort_if(DB::table('erp_dingtalk_user_bindings')->exists(), 409, '已有员工绑定，请先解除绑定再切换钉钉应用。');
                }
                if ($locked) {
                    $this->query()->where('id', $locked->id)->update($changes);
                } else {
                    DB::table('erp_third_party_services')->insert($changes + [
                        'service_code' => self::CODE_DINGTALK,
                        'category' => self::CATEGORY_OA,
                        'provider_name' => self::PROVIDER,
                        'created_at' => $now,
                    ]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, '钉钉配置已创建，请刷新后重试。');
        }

        if ($changedDates) app(AttendanceRuleService::class)->resetCalendarCache();

        if ($pair || (! $rotate && (bool) $row?->enabled !== $changes['enabled'])) {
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
        unset($config['payment_sync']);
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

    private function validateConfig(array $config): array
    {
        if (is_string($config['rest_policy']) && isset(self::REST_PRESETS[$config['rest_policy']])) {
            $config['rest_weekdays'] = self::REST_PRESETS[$config['rest_policy']];
        }
        $rules = [
            'timeout' => 'required|integer|between:5,30',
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
            'attendance_process_codes' => 'required|array:leave,overtime,trip,out,repair|size:5',
            'attendance_process_codes.*' => ['nullable', 'string', 'distinct:strict', 'max:128', 'regex:/^PROC-[A-Za-z0-9_-]+$/D'],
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
            'timeout.between' => '请求超时须在 5 到 30 秒之间。',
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
            'attendance_process_codes.*.regex' => '考勤审批编码应以 PROC- 开头，请核对后重新复制。',
            'attendance_process_codes.*.distinct' => '各类考勤审批不能使用相同的流程码。',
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
        $data['timeout'] = (int) $data['timeout'];
        $data['standard_work_hours'] = (float) $data['standard_work_hours'];
        foreach ($data['attendance_process_codes'] as $type => $code) {
            if (blank($code)) $data['attendance_process_codes'][$type] = null;
        }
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

        return $data;
    }
}
