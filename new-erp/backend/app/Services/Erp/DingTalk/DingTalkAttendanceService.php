<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use App\Services\Erp\AuthContextService;
use App\Services\Erp\Attendance\AttendanceAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

final class DingTalkAttendanceService
{
    public const DATE_RANGE_ERROR = '考勤查询须在今天及以前，起止日期按顺序且最多包含 31 天。';

    private const RULE_NOTICE = '这里只展示原始考勤。请用 erp.attendance.rules 查询值班规则与补休余额，实际判定以考勤与排班页为准。';
    private const TIME_LABELS = [
        'Normal' => '正常', 'Early' => '提前打卡（未定性）', 'Late' => '晚于排班打卡（未定性）',
        'SeriousLate' => '明显晚于排班打卡（未定性）', 'Absenteeism' => '排班时间异常（未定性）',
        'NotSigned' => '未打卡（未定性）',
    ];
    private const LOCATION_LABELS = ['Normal' => '正常', 'Outside' => '外勤', 'NotSigned' => '未打卡（未定性）'];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly DingTalkBindingService $bindings,
        private readonly DingTalkConfigService $config,
        private readonly DingTalkClient $client,
    ) {}

    public function queryForActor(array $args, object $actor): array
    {
        abort_unless((int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at) && $this->auth->isActiveUser($actor),
            403, '当前账号不可查询考勤。');
        $today = CarbonImmutable::today(DingTalkClient::TIMEZONE);
        $input = Validator::make($args, [
            'date_from' => 'sometimes|date_format:Y-m-d', 'date_to' => 'sometimes|date_format:Y-m-d',
            'keyword' => 'sometimes|string|max:200', 'limit' => 'sometimes|integer|between:1,500',
            'page' => 'sometimes|integer|between:1,1000',
        ])->validate();
        $from = $input['date_from'] ?? $today->subDays(6)->toDateString();
        $to = $input['date_to'] ?? $today->toDateString();
        $limit = (int) ($input['limit'] ?? 10);
        $page = (int) ($input['page'] ?? 1);
        $start = CarbonImmutable::parse($from, DingTalkClient::TIMEZONE);
        abort_if($from > $to || $to > $today->toDateString() || $to > $start->addDays(30)->toDateString(),
            422, self::DATE_RANGE_ERROR);

        $version = $this->config->activeDomainVersions(['calendar']);
        $keyword = trim($input['keyword'] ?? '');
        [$scope, $people, $unbound] = $this->visibleStaff($actor, $keyword);
        $schedule = $this->schedule($start, $to);
        $result = [
            'page' => $page, 'limit' => $limit,
            'scope' => $scope, 'date_from' => $from, 'date_to' => $to, 'bound_visible_count' => count($people),
            'unbound_visible_staff' => $unbound, 'schedule_reference' => $schedule, 'rule_notice' => self::RULE_NOTICE,
            'span_notice' => '原始跨度仅为最晚签退与最早签到的时间差，未经午休扣减，不代表实勤或加班时长。',
        ];
        if (!$people || $version === null) {
            return $result + ['total' => 0, 'has_more' => false, 'truncated' => false, 'items' => [], 'warning' => $version === null
                ? '钉钉企业应用尚未启用，未查询考勤。' : '当前可见范围和筛选条件下没有已绑定的在职员工。'];
        }

        // 只向钉钉提交 ERP 已授权的 userid。回包再次按同一映射和工作日筛选，禁止原样传给模型。
        $client = $this->client->forDomains($version);
        $ids = array_map('strval', array_keys($people));
        $days = [];
        foreach ($client->listAttendanceResults($ids, $from, $to) as $row) {
            $uid = (string) ($row['userId'] ?? '');
            $date = $this->dateTime($row['workDate'] ?? null)?->toDateString();
            if (!isset($people[$uid]) || !$date || $date < $from || $date > $to) continue;
            $key = $date.'|'.$uid;
            $days[$key] ??= $this->day($uid, $date);
            $this->addPunch($days[$key], $row);
        }

        $leave = $client->listLeaveStatus($ids, $from, $to);
        foreach ($leave['records'] as $row) {
            $uid = (string) ($row['userid'] ?? '');
            $begin = $this->dateTime($row['start_time'] ?? null);
            $end = $this->dateTime($row['end_time'] ?? null);
            if (!isset($people[$uid]) || !$begin || !$end || $end < $begin) continue;
            // 请假接口按日给出时长，保留原时段和单位。不可把一天按标准工时强行折算，或按跨日数重复累计。
            $date = $begin->toDateString();
            if ($date < $from || $date > $to) continue;
            $key = $date.'|'.$uid;
            $days[$key] ??= $this->day($uid, $date);
            $unit = is_string($row['duration_unit'] ?? null) ? $row['duration_unit'] : null;
            $percent = is_numeric($row['duration_percent'] ?? null) ? $row['duration_percent'] : null;
            $days[$key]['leave'][] = [
                'start' => $begin->toDateTimeString(), 'end' => $end->toDateTimeString(),
                'duration_percent' => $percent, 'duration_unit' => $unit,
                'hours' => $unit === 'percent_hour' && $percent !== null ? $percent / 100 : null,
                'days' => $unit === 'percent_day' && $percent !== null ? $percent / 100 : null,
            ];
        }

        // 无打卡时仍可能有独立的加班记录。三类数据按同一范围汇合后才能排序和截取摘要。
        $overtime = $client->listOvertime($ids, $from, $to);
        foreach ($overtime['records'] as $row) {
            $uid = $row['userid'];
            $date = $row['date'];
            if (!isset($people[$uid]) || $date < $from || $date > $to) continue;
            $key = $date.'|'.$uid;
            if (!isset($days[$key]) && !$row['value']) continue;
            $days[$key] ??= $this->day($uid, $date);
            $days[$key]['overtime'][$row['label']] = $row['value'];
        }

        // 分页拉取期间可能改绑、停用或切换企业，不在网络请求期间持有数据库锁。
        abort_if($version !== $this->config->activeDomainVersions(['calendar'])
            || [$scope, $people, $unbound] !== $this->visibleStaff($actor, $keyword),
            409, '钉钉配置、员工映射或可见范围已变化，请重新查询。');
        krsort($days, SORT_STRING);
        $total = count($days);
        $hasMore = $total > $page * $limit;
        $items = [];
        foreach (array_slice($days, ($page - 1) * $limit, $limit) as $day) {
            $person = $people[$day['uid']];
            unset($day['uid']);
            $first = $day['first_check_in'];
            $last = $day['last_check_out'];
            $day['span_hours'] = $first && $last && $last >= $first
                ? round(($last->getTimestamp() - $first->getTimestamp()) / 3600, 2) : null;
            $day['first_check_in'] = $first?->toDateTimeString();
            $day['last_check_out'] = $last?->toDateTimeString();
            $items[] = $person + $day;
        }

        return $result + [
            'leave_available' => $leave['available'], 'leave_warning' => $leave['warning'],
            'overtime_available' => $overtime['available'], 'overtime_warning' => $overtime['warning'],
            'total' => $total, 'has_more' => $hasMore, 'truncated' => $hasMore, 'items' => $items,
        ];
    }

    private function visibleStaff(object $actor, string $keyword): array
    {
        // 工作台与考勤页共用负责部门及子部门边界，兼任其他部门不能借此读取其员工打卡。
        $access = app(AttendanceAccessService::class);
        $scope = $access->dataScope($actor);
        $query = $this->bindings->staffQuery()->whereIn('u.legacy_id', $access->staff($actor)->select('user_legacy_id'));
        $people = $unbound = [];
        foreach ($query->orderBy('u.legacy_id')->get([
            'u.nickname', 'u.username', 'u.department_names', 'b.dingtalk_userid', 'b.dingtalk_name', 'b.dingtalk_dept_names',
        ]) as $user) {
            $name = trim((string) $user->nickname) ?: ($user->dingtalk_name ?: $user->username);
            // 部分 ERP 账号直接以手机号命名，回退到账号时也不向模型暴露号码。
            $name = preg_replace('/(?:\+?86[- ]?)?1[3-9]\d{9}/', '***', (string) $name) ?: '未命名员工';
            $departments = array_values(array_unique(array_filter(array_merge(
                (array) json_decode($user->department_names ?? '[]', true),
                (array) json_decode($user->dingtalk_dept_names ?? '[]', true),
            ), 'is_string')));
            if ($keyword !== '' && mb_stripos(implode("\n", [$name, $user->dingtalk_name, ...$departments]), $keyword) === false) continue;
            if ($user->dingtalk_userid === null) {
                if (count($unbound) < 50) $unbound[] = $name;
            } else {
                $people[$user->dingtalk_userid] = ['name' => $name, 'departments' => $departments];
            }
        }

        return [$scope, $people, $unbound];
    }

    private function schedule(CarbonImmutable $start, string $to): array
    {
        $config = $this->config->scheduleReference();
        $ranges = [];
        for ($day = $start; $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $reference = $this->config->seasonForDate($date, $config);
            // 这是原始打卡的作息参考，不能把跨年度公司特例清单随每段作息交给模型。
            unset($reference['company_holidays'], $reference['company_rest_days'], $reference['company_workdays']);
            $last = array_key_last($ranges);
            if ($last === null || $ranges[$last]['season'] !== $reference['season']) {
                $ranges[] = ['date_from' => $date, 'date_to' => $date, 'regular_rest_dates' => []] + $reference;
                $last = array_key_last($ranges);
            } else {
                $ranges[$last]['date_to'] = $date;
            }
            // 原始打卡查询可能同时覆盖多个部门，只列公司常规排休，不推断部门调班和实际出勤。
            if ($this->config->isRestDay($date, $config)) $ranges[$last]['regular_rest_dates'][] = $date;
        }

        return $ranges;
    }

    private function day(string $uid, string $date): array
    {
        return ['uid' => $uid, 'work_date' => $date, 'first_check_in' => null, 'last_check_out' => null,
            'punches' => [], 'leave' => [], 'overtime' => []];
    }

    private function addPunch(array &$day, array $row): void
    {
        $type = (string) ($row['checkType'] ?? '');
        $status = (string) ($row['timeResult'] ?? '');
        $location = (string) ($row['locationResult'] ?? '');
        // 未打卡结果可能带排班占位时间，不能把它当成签到或签退。跨夜记录仍归属钉钉 workDate。
        $time = $status === 'NotSigned' || $location === 'NotSigned' ? null : $this->dateTime($row['userCheckTime'] ?? null);
        $day['punches'][] = [
            'check_type' => $type, 'time' => $time?->toDateTimeString(),
            'time_result' => $status, 'time_label' => self::TIME_LABELS[$status] ?? '未识别（未定性）',
            'location_result' => $location, 'location_label' => self::LOCATION_LABELS[$location] ?? '未识别',
            'outside_address' => $location === 'Outside' && is_string($row['userAddress'] ?? null) ? $row['userAddress'] : null,
        ];
        if ($time && $type === 'OnDuty' && (!$day['first_check_in'] || $time < $day['first_check_in'])) {
            $day['first_check_in'] = $time;
        }
        if ($time && $type === 'OffDuty' && (!$day['last_check_out'] || $time > $day['last_check_out'])) {
            $day['last_check_out'] = $time;
        }
    }

    private function dateTime(mixed $value): ?CarbonImmutable
    {
        if (!is_int($value) && !is_string($value)) return null;
        if (ctype_digit((string) $value) && (int) $value > 0) {
            return CarbonImmutable::createFromTimestampMs($value, DingTalkClient::TIMEZONE);
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/D', $value)) {
            return CarbonImmutable::parse($value, DingTalkClient::TIMEZONE);
        }

        return null;
    }
}
