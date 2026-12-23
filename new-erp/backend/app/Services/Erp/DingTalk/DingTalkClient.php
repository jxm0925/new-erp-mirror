<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{Cache, Crypt, Http};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** 仅开放企业应用令牌、通讯录、考勤与 OA 审批读取。调用者不能指定主机或路径。 */
final class DingTalkClient
{
    public const TIMEZONE = 'Asia/Shanghai';

    private const TOKEN_URL = 'https://api.dingtalk.com/v1.0/oauth2/accessToken';
    private const WORKFLOW = [
        'instance_ids' => 'https://api.dingtalk.com/v1.0/workflow/processInstances/idsQuery',
        'instance_ids_sdk' => 'https://api.dingtalk.com/v1.0/workflow/processes/instanceIds/query',
        'instance' => 'https://api.dingtalk.com/v1.0/workflow/processInstances',
    ];
    private const OAPI = 'https://oapi.dingtalk.com';
    private const PATHS = [
        'departments' => '/topapi/v2/department/listsub',
        'users' => '/topapi/v2/user/list',
        'attendance' => '/attendance/list',
        'details' => '/attendance/listRecord',
        'leave' => '/topapi/attendance/getleavestatus',
        'columns' => '/topapi/attendance/getattcolumns',
        'values' => '/topapi/attendance/getcolumnval',
    ];

    public function __construct(private readonly ?int $expectedVersion = null) {}

    /** 一次查询可能先后读取打卡、请假和加班。换应用后不能用新企业的凭据发送旧 userid。 */
    public function forVersion(int $version): self
    {
        return new self($version);
    }

    public function testConnection(string $clientId, #[\SensitiveParameter] string $clientSecret, int $timeout = 15): array
    {
        try {
            // 待保存的密钥必须独立验证，不允许命中或替换已生效的令牌。
            [, $expires] = $this->exchangeToken($clientId, $clientSecret, $timeout);

            return ['ok' => true, 'message' => '钉钉企业应用凭据验证成功。', 'expire_in' => $expires];
        } catch (HttpExceptionInterface $e) {
            // request() 已拦截所有外部异常，至此只会收到本类定义的中文提示。
            return ['ok' => false, 'message' => $e->getMessage(), 'expire_in' => 0];
        } catch (Throwable) {
            return ['ok' => false, 'message' => '无法验证钉钉企业应用凭据，请稍后重试。', 'expire_in' => 0];
        }
    }

    public function forgetCache(string $clientId): void
    {
        Cache::forget($this->cacheKey('token', $clientId));
        Cache::forget($this->cacheKey('directory', $clientId));
    }

    /** @return list<array{userid:string,unionid:?string,name:string,mobile:?string,title:?string,dept_names:list<string>}> */
    public function fetchDirectoryUsers(bool $forceRefresh = false): array
    {
        $credentials = $this->credentials();
        $key = $this->cacheKey('directory', $credentials['client_id']);
        if (!$forceRefresh && ($cached = $this->readCache($key)) !== null) {
            return json_decode($cached, true, flags: JSON_THROW_ON_ERROR);
        }

        $departments = $this->departments($credentials);
        $members = [];
        foreach ($departments as $deptId => $deptName) {
            $cursor = 0;
            $seen = [];
            do {
                $seen[$cursor] = true;
                $response = $this->read($credentials, 'users', ['dept_id' => $deptId, 'cursor' => $cursor, 'size' => 100]);
                $result = $response['result'] ?? [];
                foreach ($this->rows($result['list'] ?? null) as $user) {
                    $id = trim((string) ($user['userid'] ?? ''));
                    $name = trim((string) ($user['name'] ?? ''));
                    abort_if($id === '' || $name === '' || str_contains($id, ','), 502, '钉钉通讯录成员标识或姓名不完整，已停止同步。');
                    // 通讯录成员可能兼任多个部门。active 仅指是否激活账号，删除未激活成员可能漏掉同名冲突。
                    $member = $members[$id] ?? ['userid' => $id, 'name' => $name, 'unionid' => null,
                        'mobile' => null, 'title' => null, 'dept_names' => []];
                    abort_if($member['name'] !== $name, 502, '钉钉通讯录成员姓名发生变化，请重新同步。');
                    foreach (['unionid', 'mobile', 'title'] as $field) {
                        $value = trim((string) ($user[$field] ?? ''));
                        if ($value === '') continue;
                        abort_if($field !== 'title' && $member[$field] !== null && $member[$field] !== $value,
                            502, '钉钉通讯录成员身份或手机号不一致，请重新同步。');
                        $member[$field] ??= $value;
                    }
                    $names = $member['dept_names'];
                    $names[] = $deptName;
                    foreach ($user['dept_id_list'] ?? [] as $idOfDept) {
                        if (isset($departments[$idOfDept])) $names[] = $departments[$idOfDept];
                    }
                    $member['dept_names'] = array_values(array_unique($names));
                    $members[$id] = $member;
                }
                abort_unless(isset($result['has_more']), 502, '钉钉通讯录分页信息不完整，已停止同步。');
                if (!$this->hasMore($result['has_more'])) break;
                $cursor = filter_var($result['next_cursor'] ?? null, FILTER_VALIDATE_INT);
                abort_if($cursor === false || $cursor < 0 || isset($seen[$cursor]), 502, '钉钉通讯录分页游标无效，已停止同步。');
            } while (true);
        }

        $members = array_values($members);
        // 只有完整拉取后才替换快照，防止部分结果使重名员工看似唯一。缓存同样不落明文手机号。
        Cache::put($key, Crypt::encryptString(json_encode($members, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 300);

        return $members;
    }

    private function departments(#[\SensitiveParameter] array $credentials): array
    {
        $names = [1 => '根部门'];
        $queue = [1];
        for ($i = 0; $i < count($queue); $i++) {
            $data = $this->read($credentials, 'departments', ['dept_id' => $queue[$i]]);
            foreach ($this->rows($data['result'] ?? null) as $dept) {
                $id = (int) ($dept['dept_id'] ?? 0);
                $name = trim((string) ($dept['name'] ?? ''));
                abort_if($id < 1 || $name === '', 502, '钉钉部门信息不完整，已停止同步。');
                if (isset($names[$id])) continue;
                abort_if(count($names) >= 300, 502, '钉钉部门超过 300 个，已停止同步以避免使用不完整的通讯录。');
                $names[$id] = $name;
                $queue[] = $id;
            }
        }

        return $names;
    }

    /** @return list<string> */
    public function listProcessInstanceIds(string $processCode, int $startTime, int $endTime): array
    {
        $credentials = $this->credentials();
        $ids = $seen = [];
        $cursor = 0;
        do {
            $seen[$cursor] = true;
            $response = $this->read($credentials, 'instance_ids', [
                'processCode' => $processCode, 'startTime' => $startTime, 'endTime' => $endTime,
                'statuses' => ['COMPLETED'], 'nextToken' => $cursor, 'maxResults' => 20,
            ]);
            $result = $response['result'];
            $list = $result['list'] ?? null;
            abort_unless(is_array($list) && array_is_list($list), 502, '钉钉审批实例列表格式异常。');
            foreach ($list as $id) {
                abort_unless(is_string($id) && trim($id) !== '' && mb_strlen($id) <= 128, 502, '钉钉审批实例 ID 无效。');
                $ids[$id] = $id;
            }
            $next = $result['nextToken'] ?? null;
            if ($next === null || $next === '' || $next === '-1' || $next === -1) break;
            $cursor = filter_var($next, FILTER_VALIDATE_INT);
            abort_if(!$list || $cursor === false || $cursor < 0 || isset($seen[$cursor]), 502, '钉钉审批分页游标无效。');
        } while (true);

        return array_values($ids);
    }

    public function getProcessInstance(string $instanceId): array
    {
        return $this->read($this->credentials(), 'instance', ['processInstanceId' => $instanceId])['result'];
    }

    public function listAttendanceResults(array $dingUserIds, string $fromDate, string $toDate): array
    {
        if (!$dingUserIds) return [];
        $credentials = $this->credentials();
        $records = [];
        $start = CarbonImmutable::parse($fromDate, self::TIMEZONE);
        $end = CarbonImmutable::parse($toDate, self::TIMEZONE);
        $batches = array_chunk($this->userIds($dingUserIds), 50);
        for ($from = $start; $from <= $end; $from = $from->addDays(7)) {
            $fromTime = $from->toDateString().' 00:00:00';
            $toTime = min($from->addDays(6), $end)->toDateString().' 23:59:59';
            foreach ($batches as $ids) {
                $rows = $this->pages($credentials, 'attendance', [
                    'userIdList' => $ids, 'workDateFrom' => $fromTime, 'workDateTo' => $toTime,
                    'limit' => 50, 'isI18n' => false,
                ]);
                $rows = array_filter($rows, static fn ($row) => in_array((string) ($row['userId'] ?? ''), $ids, true));
                $this->fillOutsideAddresses($credentials, $rows, $fromTime, $toTime);
                foreach ($rows as $row) $records[] = $row;
            }
        }

        return $records;
    }

    /** 结果接口只给出是否外勤，按员工和打卡记录双重匹配详情，不能按相近时间猜测地址。 */
    private function fillOutsideAddresses(#[\SensitiveParameter] array $credentials, array &$rows, string $from, string $to): void
    {
        $pending = [];
        foreach ($rows as $key => $row) {
            if (($row['locationResult'] ?? '') === 'Outside' && empty($row['userAddress']) && !empty($row['recordId'])) {
                $pending[$row['userId']][$row['recordId']] = $key;
            }
        }
        if (!$pending) return;
        try {
            $data = $this->read($credentials, 'details', [
                'userIds' => array_map('strval', array_keys($pending)), 'checkDateFrom' => $from,
                'checkDateTo' => $to, 'isI18n' => false,
            ]);
            foreach ($this->rows($data['recordresult'] ?? null) as $detail) {
                $key = $pending[$detail['userId'] ?? ''][$detail['id'] ?? ''] ?? null;
                if ($key !== null && is_string($detail['userAddress'] ?? null)) {
                    $rows[$key]['userAddress'] = $detail['userAddress'];
                }
            }
        } catch (HttpExceptionInterface) {
            // 详情权限或服务不可用时仍保留已取得的外勤标识，地址留空。
        }
    }

    public function listLeaveStatus(array $dingUserIds, string $fromDate, string $toDate): array
    {
        $records = [];
        if (!$dingUserIds) return ['available' => true, 'records' => [], 'warning' => null];
        $credentials = $this->credentials();
        $start = CarbonImmutable::parse($fromDate, self::TIMEZONE)->startOfDay()->getTimestampMs();
        // Carbon 的毫秒转换会四舍五入，endOfDay 的 999999 微秒可能被舍入到次日零点。
        $end = CarbonImmutable::parse($toDate, self::TIMEZONE)->addDay()->startOfDay()->getTimestampMs() - 1;
        $batches = array_chunk($this->userIds($dingUserIds), 100);
        try {
            foreach ($batches as $ids) {
                $rows = $this->pages($credentials, 'leave', [
                    'userid_list' => implode(',', $ids), 'start_time' => $start, 'end_time' => $end, 'size' => 20,
                ]);
                foreach ($rows as $row) {
                    if (in_array((string) ($row['userid'] ?? ''), $ids, true)) $records[] = $row;
                }
            }
        } catch (HttpExceptionInterface $e) {
            // 未拉全时不返回部分汇总，更不能把接口不可用当作员工没有请假。
            return ['available' => false, 'records' => [], 'warning' => $e->getStatusCode() === 403
                ? '钉钉应用尚未开通请假时长读取权限，已跳过请假汇总'
                : '钉钉请假数据暂时无法完整读取，已跳过请假汇总'];
        }

        return ['available' => true, 'records' => $records, 'warning' => null];
    }

    /** 智能报表列由企业配置，不能从打卡跨度推断加班，也不能按「加班」二字读取加班费等字段。 */
    public function listOvertime(array $dingUserIds, string $fromDate, string $toDate): array
    {
        if (!$dingUserIds) return ['available' => true, 'records' => [], 'warning' => null];
        $ids = $this->userIds($dingUserIds);
        $credentials = $this->credentials();
        $records = [];
        try {
            $columns = $this->overtimeColumns($credentials);
            if (!$columns) {
                return ['available' => false, 'records' => [], 'warning' => '钉钉考勤报表未提供可识别的加班时长列，已跳过加班汇总'];
            }
            foreach (array_chunk($columns, 20, true) as $batch) {
                foreach ($ids as $id) {
                    $data = $this->read($credentials, 'values', [
                        'column_id_list' => implode(',', array_keys($batch)), 'userid' => $id,
                        'from_date' => $fromDate.' 00:00:00', 'to_date' => $toDate.' 23:59:59',
                    ]);
                    foreach ($this->rows($data['result']['column_vals'] ?? null) as $column) {
                        $label = $batch[$column['column_vo']['id'] ?? ''] ?? null;
                        if ($label === null) continue;
                        foreach ($this->rows($column['column_vals'] ?? []) as $day) {
                            $date = substr((string) ($day['date'] ?? ''), 0, 10);
                            $value = $day['value'] ?? null;
                            if ($date < $fromDate || $date > $toDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                                || !is_numeric($value) || !is_finite((float) $value) || $value < 0) continue;
                            $records[] = ['userid' => $id, 'date' => $date, 'label' => $label, 'value' => (float) $value];
                        }
                    }
                }
            }
        } catch (HttpExceptionInterface) {
            return ['available' => false, 'records' => [], 'warning' => '钉钉智能考勤报表未启用、无权限或暂时不可用，已跳过加班汇总'];
        }

        return ['available' => true, 'records' => $records, 'warning' => null];
    }

    private function overtimeColumns(#[\SensitiveParameter] array $credentials): array
    {
        $data = $this->read($credentials, 'columns', []);
        $columns = [];
        foreach ($this->rows($data['result']['columns'] ?? null) as $column) {
            $id = (string) ($column['id'] ?? '');
            $name = trim((string) ($column['name'] ?? ''));
            if (!ctype_digit($id) || $id === '0') continue;
            $normalized = str_replace([' ', '（', '）'], ['', '(', ')'], $name);
            if (preg_match('/^(?:工作日|平日|休息日|周末|法定节假日|法定假日|节假日|实际|申请|总)?加班'
                .'(?:(?:总?时长)?\((?:小时|分钟|天)\)|总?时长|小时数?|分钟数?|天数)$/uD', $normalized)) {
                $columns[$id] = $name;
            }
        }

        return $columns;
    }

    private function userIds(array $ids): array
    {
        $ids = array_unique(array_map('strval', $ids));
        foreach ($ids as $id) {
            // 请假接口以逗号分隔，拒绝一个绑定值扩展成多个人。
            abort_if($id === '' || $id !== trim($id) || str_contains($id, ','), 422, '钉钉成员标识无效，请核对员工绑定。');
        }

        return array_values($ids);
    }

    private function pages(#[\SensitiveParameter] array $credentials, string $operation, array $params): array
    {
        $records = $seen = [];
        do {
            $data = $this->read($credentials, $operation, $params + ['offset' => count($records)]);
            if ($operation === 'leave') {
                $result = $data['result'] ?? null;
                abort_unless(is_array($result), 502, '钉钉请假数据格式异常。');
                $rows = $this->rows($result['leave_status'] ?? []);
                $more = $this->hasMore($result['has_more'] ?? false);
            } else {
                $rows = $this->rows($data['recordresult'] ?? null);
                $more = $this->hasMore($data['hasMore'] ?? false);
            }
            $digest = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
            abort_if(($more && !$rows) || isset($seen[$digest]), 502, '钉钉考勤分页未能继续，请稍后重试。');
            $seen[$digest] = true;
            foreach ($rows as $row) $records[] = $row;
        } while ($more);

        return $records;
    }

    private function rows(mixed $value): array
    {
        abort_unless(is_array($value) && array_is_list($value) && count($value) === count(array_filter($value, 'is_array')),
            502, '钉钉返回的列表格式异常，请稍后重试。');

        return $value;
    }

    private function hasMore(mixed $value): bool
    {
        $more = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        abort_if($more === null, 502, '钉钉分页状态无效，请稍后重试。');

        return $more;
    }

    private function credentials(): array
    {
        $credentials = app(DingTalkConfigService::class)->runtimeCredentials();
        abort_unless($credentials, 422, '请先配置并启用钉钉企业应用。');
        abort_if($this->expectedVersion !== null && $credentials['business_version'] !== $this->expectedVersion,
            409, '钉钉配置已变更，请刷新后重试。');

        return $credentials;
    }

    private function cacheKey(string $type, string $clientId): string
    {
        return 'erp:dingtalk:'.$type.':'.hash('sha256', $clientId);
    }

    private function readCache(string $key): ?string
    {
        $value = Cache::get($key);
        if (!is_string($value)) return null;
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            Cache::forget($key);

            return null;
        }
    }

    private function exchangeToken(string $id, #[\SensitiveParameter] string $secret, int $timeout): array
    {
        abort_if(trim($id) === '' || trim($secret) === '', 422, '请填写钉钉企业应用的 Client ID 和 Client Secret。');
        [$status, $data] = $this->request('token', ['appKey' => $id, 'appSecret' => $secret], $timeout);
        abort_if($status === 429, 502, '钉钉接口请求过于频繁，请稍后重试。');
        abort_if($status >= 500, 502, '钉钉认证服务暂时不可用，请稍后重试。');
        $token = $data['accessToken'] ?? null;
        $expires = (int) ($data['expireIn'] ?? 0);
        abort_unless($status === 200 && empty($data['errcode']) && empty($data['code'])
            && is_string($token) && trim($token) !== '' && $expires > 0,
            502, '钉钉认证失败，请检查企业应用的 Client ID、Client Secret 与应用状态。');

        return [$token, $expires];
    }

    private function read(#[\SensitiveParameter] array $credentials, string $operation, array $params): array
    {
        $id = $credentials['client_id'];
        $key = $this->cacheKey('token', $id);
        $timeout = (int) ($credentials['timeout'] ?? 15);
        // 所有允许的业务接口均为只读，令牌失效时仅重放当前页一次，其他错误不自动重试。
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $this->readCache($key);
            if ($token === null) {
                [$token, $expires] = $this->exchangeToken($id, $credentials['client_secret'], $timeout);
                Cache::put($key, Crypt::encryptString($token), max(60, $expires - 300));
            }
            [$status, $data] = $this->request($operation, $params, $timeout, $token);
            // 部分网关只开放钉钉 SDK 的 ListProcessInstanceIds 路径。仅路由缺失时切换固定同域路径，
            // 权限、认证和限流错误仍走统一处理。统一开放 idsQuery 后可撤掉此兼容分支。
            if ($operation === 'instance_ids' && (in_array($status, [404, 405], true)
                || in_array($data['code'] ?? null, ['InvalidApi.NotFound', 'InvalidApi.NotExist'], true))) {
                [$status, $data] = $this->request('instance_ids_sdk', $params, $timeout, $token);
            }
            $code = (string) ($data['errcode'] ?? $data['code'] ?? '');
            $message = (string) ($data['errmsg'] ?? $data['message'] ?? '');
            // workflow 的成功响应没有 errcode，详情接口还可能将 success 序列化为字符串。
            if (isset(self::WORKFLOW[$operation])) {
                if ($status === 200 && in_array($code, ['', '0'], true) && is_array($data['result'] ?? null)
                    && filter_var($data['success'] ?? false, FILTER_VALIDATE_BOOLEAN)) return $data;
            } elseif ($status === 200 && $code === '0' && ($data['success'] ?? true) !== false) {
                return $data;
            }
            $subCode = (string) ($data['sub_code'] ?? $data['subCode'] ?? '');
            if ($status === 401 || in_array($code, ['40001', '40014', '41001', '42001', 'InvalidAuthentication'], true)
                || in_array($subCode, ['40014', '42001'], true) || preg_match('/subcode=(40014|42001)\b/i', $message)) {
                Cache::forget($key);
                continue;
            }
            abort_if($status === 429 || str_contains($code, 'QpsLimit'), 502, '钉钉接口请求过于频繁，请稍后重试。');
            abort_if($status === 403 || in_array($code, ['88', '50001', '50004', '60011', 'Forbidden.AccessDenied.AccessTokenPermissionDenied'], true)
                || preg_match('/权限|未授权|未开通|subcode=60011|permission denied/i', $message),
                403, '钉钉应用无权读取所需数据，请检查接口权限及授权范围。');
            abort_if($code === '60020', 502, '请在钉钉企业应用中检查服务器出口 IP 白名单。');
            abort(502, '钉钉数据读取失败，请检查应用配置或稍后重试。');
        }
        abort(502, '钉钉访问令牌失效，请重新检测应用连接。');
    }

    private function request(string $operation, #[\SensitiveParameter] array $body, int $timeout, #[\SensitiveParameter] ?string $token = null): array
    {
        try {
            $http = Http::acceptJson()->asJson()->withoutRedirecting()->withOptions(['verify' => true, 'proxy' => ''])
                ->connectTimeout(5)->timeout(max(5, min(30, $timeout)));
            if (isset(self::WORKFLOW[$operation])) {
                $http->withHeaders(['x-acs-dingtalk-access-token' => $token]);
                $url = self::WORKFLOW[$operation];
                $response = $operation === 'instance' ? $http->get($url, $body) : $http->post($url, $body);
            } else {
                $url = $operation === 'token' ? self::TOKEN_URL : self::OAPI.self::PATHS[$operation].'?access_token='.rawurlencode($token);
                $response = $body === [] ? $http->withBody('{}')->post($url) : $http->post($url, $body);
            }
            $data = $response->json(flags: JSON_BIGINT_AS_STRING);

            return [$response->status(), is_array($data) ? $data : []];
        } catch (Throwable) {
            // HTTP 异常通常含完整 URL（包括令牌）或请求体，严禁透传、记录或串接为上层异常。
            abort(502, '钉钉服务连接失败，请检查服务器网络和超时设置。');
        }
    }
}
