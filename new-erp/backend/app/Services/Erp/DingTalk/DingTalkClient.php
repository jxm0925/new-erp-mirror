<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use Carbon\CarbonImmutable;
use GuzzleHttp\Handler\CurlHandler;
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
        'templates_visible' => 'https://api.dingtalk.com/v1.0/workflow/processes/userVisibilities/templates',
        'templates_managed' => 'https://api.dingtalk.com/v1.0/workflow/processes/managements/templates',
    ];
    private const OAPI = 'https://oapi.dingtalk.com';
    private const PATHS = [
        'departments' => '/topapi/v2/department/listsub',
        'users' => '/topapi/v2/user/list',
        'user_get' => '/topapi/v2/user/get',
        'admins' => '/topapi/user/listadmin',
        'groups' => '/topapi/attendance/getsimplegroups',
        'group_members' => '/topapi/attendance/group/member/list',
        'user_group' => '/topapi/attendance/getusergroup',
        'attendance' => '/attendance/list',
        'details' => '/attendance/listRecord',
        'leave' => '/topapi/attendance/getleavestatus',
        'columns' => '/topapi/attendance/getattcolumns',
        'values' => '/topapi/attendance/getcolumnval',
    ];

    private bool $useSdkInstanceIds = false;
    private int $workflowBackoffs = 0;
    private ?CurlHandler $workflowHandler = null;
    private ?CurlHandler $attendanceGroupHandler = null;
    private array $adminIds = [];
    private array $departmentNames = [];

    public function __construct(
        private readonly ?int $expectedVersion = null,
        private readonly array $domainVersions = [],
    ) {}

    /** 一次查询可能先后读取打卡、请假和加班。换应用后不能用新企业的凭据发送旧 userid。 */
    public function forVersion(int $version): self
    {
        return new self($version);
    }

    /** 请求与写入使用同一组锁。调用方不得忽略应用切换导致的凭据变化。 */
    public function forDomains(array $versions): self
    {
        if (!isset($versions['connection'])) throw new \LogicException('缺少钉钉应用连接版本。');

        return new self(domainVersions: $versions);
    }

    public function forPaymentVersions(int $connectionVersion, int $paymentVersion): self
    {
        return $this->forDomains(['connection' => $connectionVersion, 'payment' => $paymentVersion]);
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
        unset($this->adminIds[$clientId], $this->departmentNames[$clientId]);
        Cache::forget($this->cacheKey('token', $clientId));
        $this->forgetDirectoryCache($clientId);
        Cache::forget($this->cacheKey('templates', $clientId));
    }

    public function forgetDirectoryCache(string $clientId): void
    {
        Cache::forget($this->cacheKey('directory', $clientId));
    }

    /** 实时回查不使用通讯录快照。active 仅表示是否激活，不能用来判定离职。 */
    public function getUserDetail(string $userid): ?array
    {
        $userid = $this->userIds([$userid])[0];
        abort_if(mb_strlen($userid) > 128 || preg_match('/\p{Cc}/u', $userid), 422, '钉钉成员标识无效。');
        $credentials = $this->credentials();
        $response = $this->read($credentials, 'user_get', ['userid' => $userid, 'language' => 'zh_CN']);
        if ($response === null) return null;

        $user = $response['result'] ?? null;
        abort_unless(is_array($user) && ($user['userid'] ?? null) === $userid, 502, '钉钉成员详情缺失或标识不一致，请稍后重试。');
        $value = static function (string $field) use ($user): ?string {
            $text = is_string($user[$field] ?? null) ? trim($user[$field]) : '';

            return $text === '' ? null : $text;
        };
        $email = filter_var($value('org_email'), FILTER_VALIDATE_EMAIL) ?: filter_var($value('email'), FILTER_VALIDATE_EMAIL);
        $hired = $user['hired_date'] ?? null;
        // 只接受毫秒值，避免把秒级时间戳误填成 1970 年的入职日期。
        $hireDate = (is_int($hired) || is_string($hired)) && preg_match('/^[1-9]\d{10,12}$/D', (string) $hired)
            ? CarbonImmutable::createFromTimestampMs($hired, self::TIMEZONE)->toDateString() : null;

        $ids = $user['dept_id_list'] ?? [];
        if (is_string($ids)) $ids = json_decode($ids, true);
        abort_unless(is_array($ids) && array_is_list($ids), 502, '钉钉成员部门列表格式异常。');
        $deptIds = $names = [];
        foreach ($ids as $id) {
            $deptId = filter_var($id, FILTER_VALIDATE_INT);
            abort_unless((is_int($id) || is_string($id)) && $deptId > 0, 502, '钉钉成员部门标识无效。');
            $deptIds[$deptId] = $deptId;
        }
        if (array_diff($deptIds, [1])) {
            $departments = $this->departments($credentials, $deptIds);
            foreach ($deptIds as $id) {
                if (isset($departments[$id]) && $departments[$id] !== '根部门') $names[] = $departments[$id];
            }
        }

        return [
            'userid' => $userid, 'unionid' => $value('unionid'), 'name' => $value('name') ?? '',
            'mobile' => $value('mobile'), 'email' => $email ?: null, 'title' => $value('title'),
            'active' => filter_var($user['active'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'dept_id_list' => array_values($deptIds), 'dept_names' => array_values(array_unique($names)),
            'hired_date' => $hireDate,
        ];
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

    private function departments(#[\SensitiveParameter] array $credentials, ?array $requiredIds = null): array
    {
        // 同批成员复用完整部门树。遇到新部门只重拉一次，无法解析的部门不猜名称；全量通讯录仍强制重拉。
        $key = $credentials['client_id'];
        $cached = $this->departmentNames[$key] ?? [];
        if ($requiredIds !== null && !array_diff($requiredIds, array_keys($cached))) return $cached;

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

        return $this->departmentNames[$key] = $names;
    }

    /** @return list<array{process_code:string,name:string,updated_at:?string,is_finance_hint:bool}> */
    public function listApprovalTemplates(bool $forceRefresh = false): array
    {
        $credentials = $this->credentials();
        if ($forceRefresh) unset($this->adminIds[$credentials['client_id']]);
        $key = $this->cacheKey('templates', $credentials['client_id']);
        if (!$forceRefresh && ($cached = $this->readCache($key)) !== null) {
            return json_decode($cached, true, flags: JSON_THROW_ON_ERROR);
        }

        $visible = $seen = [];
        $cursor = 0;
        do {
            $seen[$cursor] = true;
            // 不传 userId，按企业可见范围取全量。返回条数可能少于 maxResults，仍须跟随 nextToken。
            $result = $this->read($credentials, 'templates_visible', ['nextToken' => $cursor, 'maxResults' => 100])['result'];
            foreach ($this->rows($result['processList'] ?? null) as $row) {
                $code = is_string($row['processCode'] ?? null) ? trim($row['processCode']) : '';
                abort_if($code === '' || mb_strlen($code) > 128, 502, '钉钉审批模板编码无效，请重新拉取。');
                $visible[$code] = $row;
            }
            $next = $result['nextToken'] ?? null;
            if (in_array($next, [null, '', -1, '-1'], true)) break;
            $cursor = filter_var($next, FILTER_VALIDATE_INT);
            abort_if($cursor === false || $cursor < 0 || isset($seen[$cursor]), 502, '钉钉审批模板分页游标无效，请重新拉取。');
        } while (true);

        $managed = $visible ? $this->managedTemplates($credentials) : [];
        $templates = [];
        foreach ($visible as $code => $row) {
            $meta = $managed[$code] ?? [];
            $title = $meta['flowTitle'] ?? $row['flowTitle'] ?? null;
            $name = is_string($title) ? trim($title) : '';
            if ($name === '' && is_string($row['name'] ?? null)) $name = trim($row['name']);
            $templates[] = [
                'process_code' => (string) $code,
                'name' => $name ?: (string) $code,
                'updated_at' => DingTalkDateTime::parse($meta['gmtModified'] ?? $row['gmtModified'] ?? null),
                'is_finance_hint' => (bool) preg_match('/报销|付款|打款|费用|财务|请款|支出|备用金|转账|采购|应付/u', $name),
            ];
        }
        usort($templates, static fn ($a, $b) => ($b['is_finance_hint'] <=> $a['is_finance_hint'])
            ?: strcmp($b['updated_at'] ?? '', $a['updated_at'] ?? '') ?: strcmp($a['name'], $b['name']));
        Cache::put($key, Crypt::encryptString(json_encode($templates, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 300);

        return $templates;
    }

    private function primaryAdminUserId(#[\SensitiveParameter] array $credentials): ?string
    {
        $key = $credentials['client_id'];
        if (array_key_exists($key, $this->adminIds)) return $this->adminIds[$key];

        $admins = $this->rows($this->read($credentials, 'admins', [])['result'] ?? null);
        $userId = null;
        foreach ($admins as $admin) {
            $rawId = $admin['userid'] ?? $admin['userId'] ?? null;
            $id = is_scalar($rawId) ? trim((string) $rawId) : '';
            if ($id === '') continue;
            $userId ??= $id;
            if ((int) ($admin['sys_level'] ?? 0) === 1) {
                $userId = $id;
                break;
            }
        }

        return $this->adminIds[$key] = $userId;
    }

    private function managedTemplates(#[\SensitiveParameter] array $credentials): array
    {
        try {
            // 管理端要求管理员身份，优先主管理员。管理列表可能少于可见列表，只按编码补充元数据。
            $userId = $this->primaryAdminUserId($credentials);
            if (!$userId) return [];
            $result = $this->read($credentials, 'templates_managed', ['userId' => $userId])['result'];

            $managed = [];
            foreach ($this->rows($result) as $row) {
                if (is_string($row['processCode'] ?? null)) $managed[trim($row['processCode'])] = $row;
            }

            return $managed;
        } catch (HttpExceptionInterface) {
            // 应用可能只开通企业可见模板权限，附加信息不可用时仍允许查看和选择。
            return [];
        }
    }

    /** @return list<string> */
    public function listProcessInstanceIds(
        string $processCode, int $startTime, int $endTime, ?array $userIds = null, bool $allStatuses = false,
    ): array
    {
        // 财务按模板读取，考勤按可见人员读取。空范围不能丢掉筛选后扩大到全公司。
        if ($userIds === []) return [];
        $scope = $userIds === null ? [] : ['userIds' => $this->userIds($userIds)];
        // 考勤只认已结束的审批。付款跟踪全生命周期，不向网关传状态过滤条件。
        if (!$allStatuses) $scope['statuses'] = ['COMPLETED'];
        $credentials = $this->credentials();
        $ids = $seen = [];
        $cursor = 0;
        do {
            $seen[$cursor] = true;
            $response = $this->read($credentials, 'instance_ids', $scope + [
                'processCode' => $processCode, 'startTime' => $startTime, 'endTime' => $endTime,
                'nextToken' => $cursor, 'maxResults' => 20,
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

    /** 每次预览、应用都读取最新规则。上限或重复页必须报错，半份分组会漏掉其他组的打卡成员。 */
    public function listAttendanceGroups(): array
    {
        $credentials = $this->credentials();
        $groups = [];
        do {
            $result = $this->read($credentials, 'groups', ['offset' => count($groups), 'size' => 10])['result'] ?? null;
            abort_unless(isset($result['has_more']), 502, '钉钉考勤组分页信息不完整，请重新拉取。');
            $rows = $this->rows($result['groups'] ?? $result['list'] ?? null);
            $more = $this->hasMore($result['has_more']);
            abort_if($more && !$rows, 502, '钉钉考勤组分页未能继续，请重新拉取。');
            $total = count($groups) + count($rows);
            abort_if($total > 500 || ($total === 500 && $more), 502, '钉钉考勤组超过 500 个，已停止同步以免遗漏。');
            foreach ($rows as $row) {
                $id = filter_var($row['group_id'] ?? null, FILTER_VALIDATE_INT);
                $name = trim((string) ($row['group_name'] ?? ''));
                abort_if($id < 1 || $name === '' || isset($groups[$id]), 502, '钉钉考勤组信息不完整或重复，请重新拉取。');
                foreach (['work_day_list', 'classes_list', 'selected_class'] as $key) {
                    abort_unless(is_array($row[$key] ?? []), 502, '钉钉考勤组班次格式异常，请重新拉取。');
                }
                $groups[$id] = [
                    'group_id' => $id, 'group_name' => $name,
                    'type' => strtoupper(trim((string) ($row['type'] ?? ''))),
                    'is_default' => filter_var($row['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'member_count' => isset($row['member_count']) ? (int) $row['member_count'] : null,
                    'owner_user_id' => trim((string) ($row['owner_user_id'] ?? '')),
                    'work_day_list' => $row['work_day_list'] ?? [],
                    'classes_list' => $row['classes_list'] ?? [],
                    'selected_class' => $row['selected_class'] ?? [],
                    'default_class_id' => isset($row['default_class_id']) ? (int) $row['default_class_id'] : null,
                ];
            }
        } while ($more);

        return array_values($groups);
    }

    /** @return list<array{member_id:string, type:string, atc_flag:string}> */
    public function listAttendanceGroupMembers(int $groupId, ?string $opUserId = null): array
    {
        abort_if($groupId < 1, 422, '钉钉考勤组标识无效。');
        $credentials = $this->credentials();
        $operator = trim((string) $opUserId) ?: $this->primaryAdminUserId($credentials);
        abort_unless($operator, 502, '钉钉未提供可读取考勤组成员的管理员。');

        $members = $seen = [];
        $cursor = 0;
        do {
            $seen[$cursor] = true;
            $result = $this->read($credentials, 'group_members', [
                'op_user_id' => $operator, 'group_id' => $groupId, 'cursor' => $cursor,
            ])['result'] ?? null;
            abort_unless(isset($result['has_more']), 502, '钉钉考勤组成员分页信息不完整。');
            $rows = $this->rows($result['members'] ?? $result['list'] ?? $result['result'] ?? null);
            foreach ($rows as $row) {
                $id = trim((string) ($row['member_id'] ?? ''));
                $type = (string) ($row['type'] ?? '');
                $flag = (string) ($row['atc_flag'] ?? '');
                abort_if($id === '' || !in_array($type, ['0', '1'], true) || !in_array($flag, ['0', '1'], true),
                    502, '钉钉考勤组成员信息不完整。');
                $members[] = ['member_id' => $id, 'type' => $type, 'atc_flag' => $flag];
            }
            if (!$this->hasMore($result['has_more'])) break;
            $cursor = filter_var($result['next_cursor'] ?? $result['cursor'] ?? null, FILTER_VALIDATE_INT);
            abort_if(!$rows || $cursor === false || $cursor < 0 || isset($seen[$cursor]),
                502, '钉钉考勤组成员分页游标无效。');
        } while (true);

        return $members;
    }

    public function getUserAttendanceGroup(string $dingUserId): ?array
    {
        $userId = $this->userIds([$dingUserId])[0];
        $result = $this->read($this->credentials(), 'user_group', ['userid' => $userId])['result'] ?? null;
        // 只有成功响应中的空分组才表示未参组。响应缺失、列表异常和权限失败都不能把员工改成免打卡。
        abort_unless(is_array($result) && (!$result || !array_is_list($result)), 502, '钉钉个人考勤组数据异常，请重新拉取。');
        if (empty($result['group_id'])) return null;
        $id = filter_var($result['group_id'], FILTER_VALIDATE_INT);
        abort_if($id < 1, 502, '钉钉个人考勤组标识无效，请重新拉取。');
        $result['group_id'] = $id;

        return $result;
    }

    public function listAttendanceResults(array $dingUserIds, string $fromDate, string $toDate, ?callable $onProgress = null): array
    {
        if (!$dingUserIds) return [];
        $credentials = $this->credentials();
        $records = [];
        $start = CarbonImmutable::parse($fromDate, self::TIMEZONE);
        $end = CarbonImmutable::parse($toDate, self::TIMEZONE);
        $batches = array_chunk($this->userIds($dingUserIds), 50);
        $total = (intdiv((int) $start->diffInDays($end), 7) + 1) * count($batches);
        $completed = 0;
        for ($from = $start; $from <= $end; $from = $from->addDays(7)) {
            $last = min($from->addDays(6), $end);
            $fromTime = $from->toDateString().' 00:00:00';
            $toTime = $last->toDateString().' 23:59:59';
            $windowLabel = $from->toDateString().'～'.$last->format($from->year === $last->year ? 'm-d' : 'Y-m-d');
            foreach ($batches as $ids) {
                $rows = $this->pages($credentials, 'attendance', [
                    'userIdList' => $ids, 'workDateFrom' => $fromTime, 'workDateTo' => $toTime,
                    'limit' => 50, 'isI18n' => false,
                ]);
                $rows = array_filter($rows, static fn ($row) => in_array((string) ($row['userId'] ?? ''), $ids, true));
                $this->fillOutsideAddresses($credentials, $rows, $fromTime, $toTime);
                foreach ($rows as $row) $records[] = $row;
                $this->reportProgress($onProgress, ++$completed, $total, $windowLabel);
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

    public function listLeaveStatus(array $dingUserIds, string $fromDate, string $toDate, ?callable $onProgress = null): array
    {
        $records = [];
        if (!$dingUserIds) return ['available' => true, 'records' => [], 'warning' => null];
        $credentials = $this->credentials();
        $start = CarbonImmutable::parse($fromDate, self::TIMEZONE)->startOfDay()->getTimestampMs();
        // Carbon 的毫秒转换会四舍五入，endOfDay 的 999999 微秒可能被舍入到次日零点。
        $end = CarbonImmutable::parse($toDate, self::TIMEZONE)->addDay()->startOfDay()->getTimestampMs() - 1;
        $batches = array_chunk($this->userIds($dingUserIds), 100);
        try {
            foreach ($batches as $index => $ids) {
                $rows = $this->pages($credentials, 'leave', [
                    'userid_list' => implode(',', $ids), 'start_time' => $start, 'end_time' => $end, 'size' => 20,
                ]);
                foreach ($rows as $row) {
                    if (in_array((string) ($row['userid'] ?? ''), $ids, true)) $records[] = $row;
                }
                $this->reportProgress($onProgress, $index + 1, count($batches));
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
    public function listOvertime(array $dingUserIds, string $fromDate, string $toDate, ?callable $onProgress = null): array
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
            $batches = array_chunk($columns, 20, true);
            $total = count($batches) * count($ids);
            $completed = 0;
            foreach ($batches as $batch) {
                foreach ($ids as $id) {
                    $data = $this->read($credentials, 'values', [
                        'column_id_list' => implode(',', array_keys($batch)), 'userid' => $id,
                        'from_date' => $fromDate.' 00:00:00', 'to_date' => $toDate.' 23:59:59',
                    ]);
                    foreach ($this->rows($data['result']['column_vals'] ?? null) as $column) {
                        $metadata = $batch[$column['column_vo']['id'] ?? ''] ?? null;
                        if (!$metadata) continue;
                        foreach ($this->rows($column['column_vals'] ?? []) as $day) {
                            $date = substr((string) ($day['date'] ?? ''), 0, 10);
                            if ($date < $fromDate || $date > $toDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) continue;
                            $value = $day['value'] ?? null;
                            if ($value === null || $value === '') continue;
                            if (!is_scalar($value) || !preg_match('/^(\d+(?:\.\d+)?)\s*(小时|分钟|天|hours?|minutes?|days?)?$/iuD', trim((string) $value), $m)) {
                                return ['available' => false, 'records' => [], 'warning' => '钉钉加班时长格式异常，已保留已有加班汇总'];
                            }
                            $unit = $this->overtimeUnit($m[2] ?? $day['unit'] ?? null) ?? $metadata['unit'];
                            $amount = (float) $m[1];
                            $hours = match ($unit) {
                                'hour' => $amount, 'minute' => round($amount / 60, 2), default => null,
                            };
                            if (!is_finite($amount) || $hours > 24 || ($hours === null && $metadata['bucket'])) {
                                return ['available' => false, 'records' => [], 'warning' => '钉钉加班单位或时长未能确认，已保留已有加班汇总'];
                            }
                            // 原只读工具仍按原标签显示原单位数值；日账仅接收已确定类别和单位的 hours。
                            $records[] = ['userid' => $id, 'date' => $date, 'value' => $amount,
                                'hours' => $hours, 'unit' => $unit] + $metadata;
                        }
                    }
                    $this->reportProgress($onProgress, ++$completed, $total);
                }
            }
        } catch (HttpExceptionInterface) {
            return ['available' => false, 'records' => [], 'warning' => '钉钉智能考勤报表未启用、无权限或暂时不可用，已跳过加班汇总'];
        }

        return ['available' => true, 'records' => $records, 'warning' => null];
    }

    private function reportProgress(?callable $onProgress, int $completed, int $total, ?string $windowLabel = null): void
    {
        if ($onProgress === null) return;
        try {
            if ($windowLabel === null) {
                $onProgress($completed, $total);
            } else {
                $onProgress($completed, $total, $windowLabel);
            }
        } catch (Throwable) {
            // 推送失败不能被上层误判为钉钉接口不可用，否则会丢弃已拉取的整批汇总。
        }
    }

    private function overtimeColumns(#[\SensitiveParameter] array $credentials): array
    {
        $data = $this->read($credentials, 'columns', []);
        $columns = [];
        foreach ($this->rows($data['result']['columns'] ?? null) as $column) {
            $id = (string) ($column['id'] ?? '');
            $name = trim((string) ($column['name'] ?? ''));
            $alias = trim((string) ($column['alias'] ?? ''));
            if (!ctype_digit($id) || $id === '0') continue;
            if (preg_match('/费|金额|次数|审批单|统计|count|amount|cost|fee|money|pay/iu', $name.' '.$alias)) continue;
            $labels = [$name];
            if (str_starts_with($alias, 'overtime_')) $labels[] = substr($alias, 9);
            foreach ($labels as $label) {
                $normalized = str_replace([' ', '（', '）'], ['', '(', ')'], $label);
                if (!preg_match('/^(?:工作日|平日|休息日|周末|法定节假日|法定假日|节假日)加班$/uD', $normalized)
                    && !preg_match('/^(?:工作日|平日|休息日|周末|法定节假日|法定假日|节假日|实际|申请|总)?加班'
                        .'(?:(?:总?时长)?\((?:小时|分钟|天)\)|总?时长|小时数?|分钟数?|天数)$/uD', $normalized)) continue;
                // 实测 getcolumnval 只有字符串数值，单位来自 getattcolumns 的公式。绝不按数值大小猜单位。
                $expression = $column['expression']['expression'] ?? '';
                preg_match('/#OvertimeFunctionPlug#\(\s*(小时|分钟|天|hour|minute|day)\s*[,)]/iu', (string) $expression, $formula);
                preg_match('/小时|分钟|天/u', $name.' '.$label, $suffix);
                $unit = $this->overtimeUnit($column['unit'] ?? $formula[1] ?? $suffix[0] ?? null);
                $bucket = match (true) {
                    (bool) preg_match('/工作日|平日/u', $normalized) => 'workday',
                    (bool) preg_match('/休息日|周末/u', $normalized) => 'rest',
                    (bool) preg_match('/节假日|法定假日/u', $normalized) => 'holiday',
                    default => null,
                };
                $columns[$id] = ['label' => $name ?: $label, 'bucket' => $bucket, 'unit' => $unit];
                if ($bucket) break;
            }
        }

        return $columns;
    }

    private function overtimeUnit(mixed $unit): ?string
    {
        return match (strtolower(trim((string) $unit))) {
            'hour', 'hours', '小时' => 'hour',
            'minute', 'minutes', '分钟' => 'minute',
            'day', 'days', '天' => 'day',
            default => null,
        };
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
        abort_if(($this->expectedVersion !== null && $credentials['business_version'] !== $this->expectedVersion)
            || array_diff_assoc($this->domainVersions, $credentials['versions']),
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

    private function exchangeToken(
        string $id, #[\SensitiveParameter] string $secret, int $timeout, ?int $connectionVersion = null,
    ): array {
        abort_if(trim($id) === '' || trim($secret) === '', 422, '请填写钉钉企业应用的 Client ID 和 Client Secret。');
        [$status, $data] = $this->request('token', ['appKey' => $id, 'appSecret' => $secret], $timeout);
        abort_if($status === 429, 502, '钉钉接口请求过于频繁，请稍后重试。');
        abort_if($status >= 500, 502, '钉钉认证服务暂时不可用，请稍后重试。');
        $token = $data['accessToken'] ?? null;
        $expires = (int) ($data['expireIn'] ?? 0);
        abort_unless($status === 200 && empty($data['errcode']) && empty($data['code'])
            && is_string($token) && trim($token) !== '' && $expires > 0,
            502, '钉钉认证失败，请检查企业应用的 Client ID、Client Secret 与应用状态。');

        // 只有运行时凭据携带版本。草稿和手动检测由配置服务在确认凭据归属后单独记录。
        if ($connectionVersion !== null) {
            app(DingTalkConfigService::class)->markConnectionVerified($connectionVersion);
        }

        return [$token, $expires];
    }

    /** 只有成员详情明确查无此人时返回 null，所有其他接口继续严格报错。 */
    private function read(#[\SensitiveParameter] array $credentials, string $operation, array $params): ?array
    {
        $id = $credentials['client_id'];
        $key = $this->cacheKey('token', $id);
        $timeout = (int) ($credentials['timeout'] ?? 15);
        // 令牌失效时仅重放当前页一次。一个同步批次只探测一次网关支持的 ID 查询路径。
        if ($operation === 'instance_ids' && $this->useSdkInstanceIds) $operation = 'instance_ids_sdk';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $this->readCache($key);
            if ($token === null) {
                [$token, $expires] = $this->exchangeToken(
                    $id, $credentials['client_secret'], $timeout, $credentials['connection_version']
                );
                Cache::put($key, Crypt::encryptString($token), max(60, $expires - 300));
            }
            [$status, $data] = $this->request($operation, $params, $timeout, $token);
            // 部分网关只开放钉钉 SDK 的 ListProcessInstanceIds 路径。仅路由缺失时切换固定同域路径，
            // 权限、认证和限流错误仍走统一处理。统一开放 idsQuery 后可撤掉此兼容分支。
            if ($operation === 'instance_ids' && (in_array($status, [404, 405], true)
                || in_array($data['code'] ?? null, ['InvalidApi.NotFound', 'InvalidApi.NotExist'], true))) {
                $this->useSdkInstanceIds = true;
                $operation = 'instance_ids_sdk';
                [$status, $data] = $this->request($operation, $params, $timeout, $token);
            }
            // 连续读取多页已完成审批时可能触发短时限流。仅重试当前只读请求，限制整批等待，
            // 持续限流交给下方统一报错，绝不在此重试 ERP 入库操作或返回不完整清单。
            if (in_array($operation, ['instance', 'instance_ids', 'instance_ids_sdk'], true)) {
                foreach ([1, 2] as $delay) {
                    if ($this->workflowBackoffs >= 4 || ($status !== 429 && !str_contains((string) ($data['code'] ?? ''), 'QpsLimit'))) break;
                    $this->workflowBackoffs++;
                    sleep($delay);
                    [$status, $data] = $this->request($operation, $params, $timeout, $token);
                }
            }
            $code = (string) ($data['errcode'] ?? $data['code'] ?? '');
            $message = (string) ($data['errmsg'] ?? $data['message'] ?? '');
            // 模板接口实测可能只有 result。保留实例接口的 success 检查，任何显式失败均不可当作空列表。
            if (isset(self::WORKFLOW[$operation])) {
                $success = array_key_exists('success', $data)
                    ? filter_var($data['success'], FILTER_VALIDATE_BOOLEAN)
                    : in_array($operation, ['templates_visible', 'templates_managed'], true);
                if ($status === 200 && in_array($code, ['', '0'], true) && is_array($data['result'] ?? null)
                    && $success) return $data;
            } elseif ($operation === 'user_get') {
                // 60111 为 UserID 不存在，60121 为找不到该用户。33012 仅表示参数无效。
                // 单人回查直接影响账号状态，矛盾的成功标志、子错误码、权限和限流错误均不能据以停用。
                $errcode = $data['errcode'] ?? null;
                if ($status === 200 && empty($data['code']) && empty($data['sub_code']) && empty($data['subCode'])
                    && empty($data['subcode']) && is_string($data['errmsg'] ?? '')) {
                    if (in_array($errcode, [0, '0'], true) && filter_var($data['success'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                        return $data;
                    }
                    if (in_array($errcode, [60111, '60111', 60121, '60121'], true) && !isset($data['result'])
                        && in_array($data['success'] ?? false, [false, 'false', 0, '0'], true)
                        && !preg_match('/sub_?code\s*[:=]|权限|未授权|未开通|限流|频繁|令牌|access[_ ]?token|forbidden|permission|qpslimit/i', $message)) {
                        return null;
                    }
                }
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
                // 同批详情顺序读取，仅复用传输连接，避免逐笔 TLS 握手。认证头和请求参数仍逐次构造。
                if (function_exists('curl_exec')) $http->setHandler($this->workflowHandler ??= new CurlHandler());
                $http->withHeaders(['x-acs-dingtalk-access-token' => $token]);
                $url = self::WORKFLOW[$operation];
                $response = in_array($operation, ['instance', 'templates_visible', 'templates_managed'], true)
                    ? $http->get($url, $body) : $http->post($url, $body);
            } else {
                // 按个人兜底时复用同一企业接口的连接，不缓存成员或考勤规则。
                if (in_array($operation, ['groups', 'group_members', 'user_group', 'admins'], true) && function_exists('curl_exec')) {
                    $http->setHandler($this->attendanceGroupHandler ??= new CurlHandler());
                }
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
