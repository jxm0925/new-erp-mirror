<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\ThirdPartySecretVaultService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DingTalkConfigService
{
    public const CODE_DINGTALK = 'dingtalk';
    public const CATEGORY_OA = 'oa';

    private const PROVIDER = '钉钉企业应用';
    private const DEFAULT_CONFIG = [
        'timeout' => 15,
        'standard_work_hours' => 8.0,
        'rest_policy' => 'sunday_only',
        'summer' => ['start_mmdd' => '05-01', 'work_start' => '08:00', 'work_end' => '17:30', 'lunch_hours' => 1.5],
        'winter' => ['start_mmdd' => '10-01', 'work_start' => '08:00', 'work_end' => '17:00', 'lunch_hours' => 1.0],
        'payment_sync' => [
            'enabled' => false,
            'process_codes' => [],
            'default_pay_account_id' => null,
            'default_payment_entity' => '山东简谈控股有限公司',
            'default_expense_category' => '钉钉报销',
        ],
    ];

    public function __construct(
        private readonly ThirdPartySecretVaultService $vault,
        private readonly DingTalkClient $client,
        private readonly DingTalkBindingService $bindings,
    ) {}

    public function getConfig(): array
    {
        $row = $this->query()->first();
        $unpacked = $this->vault->unpack($row?->encrypted_credentials);

        return [
            'configured' => $row !== null,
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

        return $this->getConfig();
    }

    public function rotateSecret(array $payload, object $actor): array
    {
        $check = $this->persist($payload, $actor, true);

        return ['service' => $this->getConfig(), 'check' => $check];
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

        return ['check' => $result, 'service' => $this->getConfig()];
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
            if ($sync['default_pay_account_id'] !== null) {
                $sync['default_pay_account_id'] = (int) $sync['default_pay_account_id'];
                // 老账户已停用时仍须能立即关闭定时同步。
                if ($sync['enabled'] || $sync['default_pay_account_id'] !== $before['default_pay_account_id']) {
                    abort_unless(DB::table('erp_finance_accounts')->where('id', $sync['default_pay_account_id'])
                        ->where('status', 'enabled')->where('currency', 'CNY')->value('id'), 422, '请选择已启用的人民币出款账户。');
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

        return array_replace($defaults, array_intersect_key((array) ($saved['payment_sync'] ?? []), $defaults));
    }

    public function seasonForDate(string $date, ?array $config = null): array
    {
        $config ??= $this->scheduleConfig();
        $mmdd = substr($date, 5);
        $summer = $config['summer']['start_mmdd'];
        $winter = $config['winter']['start_mmdd'];
        // 两个切换日均包含当天，夏令时起点晚于冬令时起点时，夏令时跨过元旦。
        $isSummer = $summer < $winter
            ? $mmdd >= $summer && $mmdd < $winter
            : $mmdd >= $summer || $mmdd < $winter;
        $season = $isSummer ? 'summer' : 'winter';

        return [
            'season' => $season,
            'season_label' => $isSummer ? '夏令时' : '冬令时',
            'standard_work_hours' => $config['standard_work_hours'],
            'rest_policy' => $config['rest_policy'],
            'rest_policy_label' => $config['rest_policy'] === 'weekend' ? '双休及法定节假日' : '周日单休及法定节假日',
        ] + $config[$season];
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

    private function persist(array $payload, object $actor, bool $rotate): ?array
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
        $config = $this->publicConfig($row);
        if (! $rotate) {
            $input = array_intersect_key($payload + ($data['config'] ?? []), self::DEFAULT_CONFIG);
            // 考勤/应用管理权限不能代替财务权限，也不能用旧页面提交的数据覆盖财务配置。
            unset($input['payment_sync']);
            $config = $this->validateConfig(array_replace_recursive($config, $input));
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
            // 不同企业的审批模板、默认主体与出款账户不能沿用，换应用时恢复关闭状态。
            $config['payment_sync'] = $changingApp ? self::DEFAULT_CONFIG['payment_sync'] : $this->paymentOptions($row);
            $changes['config_json'] = json_encode($config, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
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

        if ($pair || (! $rotate && (bool) $row?->enabled !== $changes['enabled'])) {
            foreach (array_unique(array_filter([$stored['client_id'] ?? null, $pair['client_id'] ?? null])) as $clientId) {
                $this->client->forgetCache($clientId);
            }
        }

        return $check;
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
        $config = array_replace_recursive(self::DEFAULT_CONFIG, array_intersect_key($saved, self::DEFAULT_CONFIG));
        unset($config['payment_sync']);
        foreach (['summer', 'winter'] as $season) {
            $config[$season] = array_intersect_key($config[$season], self::DEFAULT_CONFIG[$season]);
        }

        return $config;
    }

    private function validateConfig(array $config): array
    {
        $rules = [
            'timeout' => 'required|integer|between:5,30',
            'standard_work_hours' => 'required|numeric|gt:0|max:24',
            'rest_policy' => 'required|in:sunday_only,weekend',
        ];
        foreach (['summer', 'winter'] as $season) {
            $rules[$season] = 'required|array:start_mmdd,work_start,work_end,lunch_hours';
            $rules[$season.'.start_mmdd'] = ['required', 'string', 'regex:/^[0-9]{2}-[0-9]{2}$/D'];
            $rules[$season.'.work_start'] = 'required|date_format:H:i';
            $rules[$season.'.work_end'] = 'required|date_format:H:i';
            $rules[$season.'.lunch_hours'] = 'required|numeric|min:0|max:24';
        }
        $data = Validator::make($config, $rules, [
            'timeout.between' => '请求超时须在 5 到 30 秒之间。',
            'standard_work_hours.numeric' => '标准工时须为数字。',
            'standard_work_hours.gt' => '标准工时须大于 0 小时。',
            'standard_work_hours.max' => '标准工时不能超过 24 小时。',
            'rest_policy.in' => '请选择周日单休或双休。',
            'regex' => '请按 MM-DD 填写作息起始月日。',
            'date_format' => '请按 HH:MM 填写上下班时间。',
        ])->validate();
        $data['timeout'] = (int) $data['timeout'];
        $data['standard_work_hours'] = (float) $data['standard_work_hours'];
        foreach (['summer' => '夏令时', 'winter' => '冬令时'] as $key => $label) {
            $season = $data[$key];
            [$month, $day] = explode('-', $season['start_mmdd']);
            abort_unless(checkdate((int) $month, (int) $day, 2000), 422, $label.'起始月日无效。');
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
