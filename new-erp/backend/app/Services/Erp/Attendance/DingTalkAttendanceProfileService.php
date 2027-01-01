<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** 只保存钉钉下发的个人考勤依据，不与企业应用配置、凭据或付款同步共用配置行。 */
#[Scoped]
final class DingTalkAttendanceProfileService
{
    private const CODE = 'attendance_dingtalk_profiles';
    private const CATEGORY = 'attendance_dingtalk';

    private ?array $cache = null;
    private int $cacheLevel = 0;

    public function __construct(private readonly AttendanceAccessService $access) {}

    private function config(): Builder
    {
        return DB::table('erp_third_party_services')->where('service_code', self::CODE)->where('category', self::CATEGORY);
    }

    public function resetCache(): void
    {
        $this->cache = null;
    }

    public function all(): array
    {
        $level = DB::transactionLevel();
        if ($this->cache !== null && $this->cacheLevel === $level) return $this->cache;
        $row = $this->config()->first(['business_version', 'config_json']);
        $data = json_decode($row->config_json ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        // 预览、正式写入和重算可能发生在同一请求中。回滚时不能再用事务内读到的临时画像。
        $this->cacheLevel = $level;
        if ($level > 0) DB::afterRollBack($this->resetCache(...));

        return $this->cache = [
            'business_version' => (int) ($row->business_version ?? 0),
            'synced_at' => $data['synced_at'] ?? null, 'synced_by_name' => $data['synced_by_name'] ?? null,
            'groups' => $data['groups'] ?? [], 'users' => $data['users'] ?? [],
        ];
    }

    public function syncedAt(): ?string
    {
        return $this->all()['synced_at'];
    }

    public function version(): int
    {
        return $this->all()['business_version'];
    }

    public function forUser(int $userLegacyId, ?string $dingtalkUserId = null): ?array
    {
        $profile = $this->all()['users'][$userLegacyId] ?? null;
        if (!$profile || (int) ($profile['user_legacy_id'] ?? 0) !== $userLegacyId) return null;
        // 调用方显式传入 null 表示已解绑。只有仅按 ERP 编号查阅快照时才允许省略绑定校验。
        if (func_num_args() > 1 && (blank($dingtalkUserId) || ($profile['dingtalk_userid'] ?? null) !== $dingtalkUserId)) return null;

        return $profile;
    }

    /** 空列表表示每周均工作，null 表示没有固定依据，继续按 ERP 日历判定。 */
    public static function weeklyPolicy(?array $profile): ?array
    {
        $days = $profile['rest_weekdays'] ?? null;
        if (!empty($profile['is_exempt']) || ($profile['group_type'] ?? 'FIXED') !== 'FIXED'
            || !is_array($days) || !array_is_list($days) || count($days) > 6
            || array_filter($days, static fn ($day) => !is_int($day) || $day < 1 || $day > 7)) return null;
        $days = array_values(array_unique($days));
        sort($days);

        return [
            'source' => 'dingtalk_user', 'mode' => 'weekly', 'rest_policy' => 'custom_weekly',
            'rest_weekdays' => $days, 'alternate_base_date' => null, 'group_name' => $profile['group_name'] ?? null,
        ];
    }

    public function effectiveProfileForDate(array $profile, string $date, array $companySeason): array
    {
        // 当日季节由 ERP 换季日期决定，组内只有一个常年班次时取当前班。标准工时继续用于请假和补休折算。
        $shift = $profile[($companySeason['season'] ?? 'standard').'_shift'] ?? $profile['active_shift'] ?? null;
        $effective = (self::weeklyPolicy($profile) ?? ['rest_weekdays' => null]) + $profile;
        $keys = ['work_start', 'work_end', 'lunch_hours'];
        $valid = empty($profile['is_exempt']) && is_string($shift['work_start'] ?? null) && is_string($shift['work_end'] ?? null)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $shift['work_start'])
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $shift['work_end'])
            && is_numeric($shift['lunch_hours'] ?? null) && $shift['lunch_hours'] >= 0
            && strtotime($date.' '.$shift['work_end']) - strtotime($date.' '.$shift['work_start']) > $shift['lunch_hours'] * 3600;

        return array_intersect_key($valid ? $shift : $companySeason, array_flip($keys)) + $effective;
    }

    /** 仅接收由同步服务重新拉取的全量结果，不能将客户端预览明细直接落库。 */
    public function saveProfiles(array $groups, array $users, object $actor, ?int $expectedVersion = null): array
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '需要全公司考勤规则管理权限才能同步钉钉考勤规则。');
        $snapshot = DB::transaction(function () use ($groups, $users, $actor, $expectedVersion) {
            $operator = $this->access->actor($actor);
            $now = now('Asia/Shanghai');
            $created = DB::table('erp_third_party_services')->insertOrIgnore([
                'service_code' => self::CODE, 'category' => self::CATEGORY, 'provider_name' => '钉钉个人考勤组画像',
                'enabled' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = $this->config()->lockForUpdate()->first(['id', 'business_version', 'config_json']);
            abort_unless($row, 409, '钉钉考勤画像配置编码冲突，请联系管理员。');
            $version = $created ? 0 : (int) $row->business_version;
            abort_if($expectedVersion !== null && $version !== $expectedVersion, 409, '个人钉钉考勤组已变化，请重新拉取。');
            $data = [
                'synced_at' => $now->toDateTimeString(), 'synced_by_name' => $operator['name'],
                'groups' => array_column($groups, null, 'group_id'), 'users' => array_column($users, null, 'user_legacy_id'),
            ];
            $updated = $this->config()->where('id', $row->id)->where('business_version', $row->business_version)->update([
                'config_json' => json_encode(['groups' => (object) $data['groups'], 'users' => (object) $data['users']] + $data,
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'business_version' => $version + 1, 'updated_at' => $now,
                'updated_by_legacy_id' => $operator['id'], 'updated_by_name' => $operator['name'],
            ]);
            abort_unless($updated === 1, 409, '个人钉钉考勤组已变化，请重新拉取。');
            // 日志记录批次、版本和规模，不复制全体员工的钉钉账号。
            $summary = static fn (array $item, int $v) => json_encode([
                'business_version' => $v, 'synced_at' => $item['synced_at'] ?? null,
                'group_count' => count($item['groups'] ?? []), 'user_count' => count($item['users'] ?? []),
                'exempt_count' => count(array_filter(array_column($item['users'] ?? [], 'is_exempt'))),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            DB::table('erp_operation_logs')->insert([
                'module' => 'attendance', 'action' => 'sync_dingtalk_profiles',
                'target_type' => 'erp_third_party_services', 'target_id' => $row->id,
                'operator_id' => $operator['id'], 'operator_name' => $operator['name'], 'created_at' => $now,
                'old_snapshot' => $summary(json_decode($row->config_json ?? '{}', true, 32, JSON_THROW_ON_ERROR), $version),
                'new_snapshot' => $summary($data, $version + 1),
            ]);

            return $data + ['business_version' => $version + 1];
        }, 3);
        $this->resetCache();

        return $snapshot;
    }
}
