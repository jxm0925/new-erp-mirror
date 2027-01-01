<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\StorageFileObjects;
use App\Services\Erp\StorageFilePaths;
use App\Services\Erp\ThirdPartyServiceConfigService;
use App\Services\Erp\UploadStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EmployeeHrProfileService
{
    private const TABLE = 'erp_employee_hr_profiles';
    private const MANAGE = 'attendance.annual_leave.manage';
    private const PROOF_ROOT = 'erp/hr-proofs/';
    private const BASIS = ['hire_date', 'resign_date', 'social_security_months', 'social_security_as_of'];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceLedgerService $ledger,
        private readonly AttendanceRuleService $rules,
        private readonly DingTalkAttendanceProfileService $profiles,
        private readonly AnnualLeaveService $annual,
        private readonly StorageFilePaths $paths,
        private readonly StorageFileObjects $objects,
        private readonly ThirdPartyServiceConfigService $storage,
    ) {}

    private function staff(int $id, object $actor, string $permission = 'attendance.annual_leave.view'): object
    {
        $staff = $this->access->annualStaff($actor, null, $permission)->where('user_legacy_id', $id)->first();
        abort_unless($staff, 403, '员工不在当前年假权限范围内。');

        return $staff;
    }

    public function show(int $userLegacyId, object $actor): array
    {
        $staff = $this->staff($userLegacyId, $actor);
        $account = DB::table('erp_legacy_admin_users')->where('legacy_id', $userLegacyId)
            ->whereNull('deleted_at')->first(['username', 'nickname', 'status']);
        abort_unless($account, 404, '员工账号不存在。');
        $binding = DB::table('erp_dingtalk_user_bindings')->where('user_legacy_id', $userLegacyId)
            ->first(['dingtalk_userid', 'dingtalk_name', 'bound_at']);
        $row = DB::table(self::TABLE)->where('user_legacy_id', $userLegacyId)->first();
        [$attendance, $annual] = $this->facts($staff);

        return [
            'user_legacy_id' => $userLegacyId, 'business_version' => (int) ($row->business_version ?? 0),
            'account' => (array) $account + Arr::only((array) $staff, [
                'user_legacy_id', 'user_name', 'department_legacy_id', 'department_name',
            ]),
            'attendance' => $attendance + ['binding' => $binding],
            'hr_profile' => [
                'hire_date' => $row->hire_date ?? null, 'resign_date' => $row->resign_date ?? null,
                'social_security_months' => $row->social_security_months ?? null,
                'social_security_as_of' => $row->social_security_as_of ?? null,
                'hr_remark' => $row->hr_remark ?? null, 'business_version' => (int) ($row->business_version ?? 0),
                'has_proof' => !empty($row->social_security_proof_path),
                'social_security_proof_name' => $row->social_security_proof_name ?? null,
                'social_security_proof_mime' => $row->social_security_proof_mime ?? null,
                'social_security_proof_size' => $row->social_security_proof_size ?? null,
                'updated_by_name' => $row->updated_by_name ?? null, 'updated_at' => $row->updated_at ?? null,
            ],
            'annual_leave' => $annual,
        ];
    }

    public function summaryForAdminDetail(int $userLegacyId, ?object $actor = null): ?array
    {
        // 系统管理员资料的查看权与人事查看权相互独立，绝不能按被查看人的角色判断。
        $actor ??= request()->user();
        if (!$actor || !$this->access->permissions($actor)['attendance.annual_leave.view']) return null;
        $staff = $this->access->annualStaff($actor)->where('user_legacy_id', $userLegacyId)->first();
        if (!$staff) return null;
        $row = DB::table(self::TABLE)->where('user_legacy_id', $userLegacyId)->first(['hire_date', 'social_security_months']);
        [$attendance, $annual] = $this->facts($staff);

        return [
            'hire_date' => $row->hire_date ?? null, 'social_security_months' => $row->social_security_months ?? null,
            'work_years' => $annual['work_years'], 'full_year_remain' => $annual['full_year_remain'],
            'dingtalk_group_name' => $attendance['dingtalk_group_name'], 'rest_label' => $attendance['rest_label'],
            'comp_balance' => $attendance['comp_balance'],
        ];
    }

    private function facts(object $staff): array
    {
        $today = now('Asia/Shanghai');
        $id = (int) $staff->user_legacy_id;
        // 解绑后仍可能留有上次同步的画像，必须显式传入当前绑定（包括 null）以排除旧账号。
        $profile = $this->profiles->forUser($id, $staff->dingtalk_userid ?? null);
        $rule = $staff->department_legacy_id
            ? $this->rules->getEffectiveRule((int) $staff->department_legacy_id, $today->toDateString()) : null;
        $rest = $this->rules->effectiveRestSummary($rule['rule_json'] ?? [], null, $profile);
        $comp = $this->ledger->balances([$id])[$id];

        return [[
            'dingtalk_group_name' => $profile['group_name'] ?? null,
            'dingtalk_profile' => $profile ? Arr::only($profile, [
                'group_id', 'group_name', 'group_type', 'is_exempt', 'exempt_reason',
                'rest_weekdays', 'active_shift', 'summer_shift', 'winter_shift',
            ]) : null,
            'rest_label' => $rest['label'], 'effective_rest_summary' => $rest,
            'comp_balance' => $comp['balance'], 'comp_expiring_days' => $comp['expiring_days'],
        ], $this->annual->summary($staff, $today->year, $today->toDateString())];
    }

    public function save(int $userLegacyId, array $payload, object $actor): array
    {
        $this->staff($userLegacyId, $actor, self::MANAGE);
        $data = Validator::make($payload, [
            'expected_version' => 'required|integer|min:0',
            'hire_date' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01',
            'resign_date' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01',
            'social_security_months' => 'nullable|integer|between:0,720',
            'social_security_as_of' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01',
            'hr_remark' => 'nullable|string|max:500',
        ])->validate();
        $expected = (int) Arr::pull($data, 'expected_version');
        abort_unless($data, 422, '请填写需要更新的人事档案字段。');
        // 缺项沿用旧值，显式 null 表示待补录。0 个月是核定事实，不能使用 empty 判断。
        if (isset($data['social_security_months'])) {
            abort_if(is_bool($data['social_security_months']), 422, '社保月数必须是整数。');
            $data['social_security_months'] = (int) $data['social_security_months'];
        }

        return DB::transaction(function () use ($userLegacyId, $actor, $expected, $data) {
            $row = $this->lockedProfile($userLegacyId, $actor, $expected);
            $merged = $data + (array) $row;
            abort_if(isset($merged['hire_date'], $merged['resign_date']) && $merged['hire_date'] > $merged['resign_date'],
                422, '离职日期不能早于入职日期。');
            // 结清流水不可修改，变动其工龄依据会使已结清员工重新出现待扣或待补余额。
            $changed = array_filter(self::BASIS, fn ($key) => ($merged[$key] ?? null) !== ($row->$key ?? null));
            if ($changed && $row) {
                abort_if(DB::table('erp_attendance_annual_leave_logs')->where('user_legacy_id', $userLegacyId)
                    ->where('change_type', 'resign_settlement')->exists(), 409, '该员工已办理离职结算，不能直接修改年假核算依据。');
            }
            $this->persist($userLegacyId, $row, $data, $actor, 'save_hr_profile');

            return $this->show($userLegacyId, $actor);
        }, 3);
    }

    private function lockedProfile(int $id, object $actor, int $expected): ?object
    {
        // 首次建档没有档案行可锁。与调账、离职统一先锁账号，等锁后再次核对在职状态、部门及版本。
        $this->ledger->lockUsers([$id]);
        $this->staff($id, $actor, self::MANAGE);
        $row = DB::table(self::TABLE)->where('user_legacy_id', $id)->lockForUpdate()->first();
        abort_if($expected !== (int) ($row->business_version ?? 0), 409, '人事档案已更新，请刷新后重新提交。');

        return $row;
    }

    private function persist(int $id, ?object $row, array $data, object $actor, string $action): void
    {
        $operator = $this->access->actor($actor);
        $version = (int) ($row->business_version ?? 0) + 1;
        $now = now('Asia/Shanghai');
        $values = $data + [
            'business_version' => $version, 'updated_by' => $operator['id'],
            'updated_by_name' => $operator['name'], 'updated_at' => $now,
        ];
        if ($row) {
            DB::table(self::TABLE)->where('id', $row->id)->update($values);
        } else {
            DB::table(self::TABLE)->insert($values + ['user_legacy_id' => $id, 'created_at' => $now]);
        }
        // 通用操作日志只记录人员、变更字段和版本，不复制敏感凭证路径、文件名或人事备注。
        $this->access->log($actor, $action, $id, [
            'user_legacy_id' => $id, 'business_version' => $version, 'previous_version' => $version - 1,
            'fields' => array_keys($data),
        ]);
    }

    public function uploadProof(int $userLegacyId, UploadedFile $file, object $actor): array
    {
        $this->staff($userLegacyId, $actor, self::MANAGE);
        Validator::make(['file' => $file], ['file' => 'required|file|max:10240'])->validate();
        $name = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = $file->getMimeType();
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)
            || $mime !== StorageFileObjects::PREVIEWS[$ext]
            || (@getimagesize($file->getRealPath())['mime'] ?? null) !== $mime
            || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 255
            || preg_match('~[\x00-\x1f\x7f/\\\\]~', $file->getClientOriginalPath())) {
            throw ValidationException::withMessages(['file' => '社保证明仅支持有效的 JPG、PNG 或 WebP 图片。']);
        }
        // 上传网络请求不占员工锁。上传期间若另一人已替换证明，则按版本冲突退出，绝不删掉对方的新文件。
        $version = (int) DB::table(self::TABLE)->where('user_legacy_id', $userLegacyId)->value('business_version');
        $disk = $this->storage->resolveUploadDisk('oss', 'local');
        $directory = self::PROOF_ROOT.$userLegacyId;
        $key = Str::uuid().'.'.$ext;
        abort_unless($this->safeProof($userLegacyId, $disk, $directory.'/'.$key), 422, '社保证明存储目录无效。');
        $path = UploadStorage::putFileAs($disk, $directory, $file, $key, ['visibility' => 'private']);
        $values = [
            'social_security_proof_disk' => $disk, 'social_security_proof_path' => $path,
            'social_security_proof_name' => $name, 'social_security_proof_mime' => $mime,
            'social_security_proof_size' => $file->getSize(),
        ];
        try {
            $result = DB::transaction(function () use ($userLegacyId, $actor, $version, $values) {
                $row = $this->lockedProfile($userLegacyId, $actor, $version);
                $this->persist($userLegacyId, $row, $values, $actor, 'upload_social_security_proof');
                $oldDisk = $row->social_security_proof_disk ?? '';
                $oldPath = $row->social_security_proof_path ?? '';
                if ($this->safeProof($userLegacyId, $oldDisk, $oldPath)) {
                    DB::afterCommit(static fn () => UploadStorage::discard($oldDisk, $oldPath));
                }

                return $this->show($userLegacyId, $actor);
            }, 3);
        } catch (\Throwable $error) {
            UploadStorage::discard($disk, $path);
            throw $error;
        }
        // 嵌套事务结束仍可能由外层撤销，清理回调应挂在外层，不能在内部死锁重试之间删除新文件。
        if (DB::transactionLevel() > 0) DB::afterRollBack(static fn () => UploadStorage::discard($disk, $path));

        return $result;
    }

    private function safeProof(int $id, string $disk, string $path): bool
    {
        return in_array($disk, ['local', 'oss'], true)
            && dirname($path) === self::PROOF_ROOT.$id
            && preg_match('~^[a-f0-9-]{36}\.(?:jpe?g|png|webp)$~D', basename($path))
            && $this->paths->valid($path)
            && ($disk !== 'local' || $this->paths->localSafe($disk, $path));
    }

    public function previewProof(int $userLegacyId, object $actor, bool $download = false): StreamedResponse
    {
        $this->staff($userLegacyId, $actor);
        $row = DB::table(self::TABLE)->where('user_legacy_id', $userLegacyId)->first();
        $disk = $row->social_security_proof_disk ?? '';
        $path = $row->social_security_proof_path ?? '';
        abort_unless($this->safeProof($userLegacyId, $disk, $path), 404, '员工未上传有效社保证明。');

        return $this->objects->stream([
            'disk' => $disk, 'storage_path' => $path, 'file_name' => $row->social_security_proof_name,
            'file_size' => $row->social_security_proof_size,
        ], !$download);
    }
}
