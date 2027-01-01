<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Erp\Attendance\{AnnualLeaveBook, AttendanceAccessService, AttendanceLedgerService};
use App\Services\Erp\StorageFileObjects;
use Database\Seeders\Support\{RunsSafeSeed, SeedSafety};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** 只恢复随包交付、已核对身份的期初事实。不能把以后入职的同名员工套用到历史台账。 */
final class ErpAnnualLeaveBaselineSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        $source = json_decode(file_get_contents(__DIR__.'/data/erp_annual_leave_2026_baseline.json'), true, 32, JSON_THROW_ON_ERROR);
        $this->validatePackage($source);
        $year = $source['year'];
        $book = app(AnnualLeaveBook::class);
        // 台账离职结论独立于登录状态。保留原账号编号供追溯，但不将离职人员带入建账名单。
        $ids = collect($source['rows'])->whereIn('match_basis', ['account', 'dingtalk'])
            ->pluck('user_legacy_id')->filter()->values()->all();
        app(AttendanceLedgerService::class)->lockUsers($ids);
        $accounts = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)
            ->whereNull('deleted_at')->whereIn('status', ['normal', 'active'])->get(['legacy_id', 'nickname'])->keyBy('legacy_id');
        $bindings = DB::table('erp_dingtalk_user_bindings')->whereIn('user_legacy_id', $ids)
            ->orderBy('user_legacy_id')->sharedLock()->pluck('dingtalk_name', 'user_legacy_id');
        $profiles = DB::table(AnnualLeaveBook::PROFILES)->whereIn('user_legacy_id', $ids)
            ->orderBy('user_legacy_id')->lockForUpdate()->get()->keyBy('user_legacy_id');
        $counts = [
            'matched' => 0, 'inactive' => 0, 'unmatched' => 0, 'review' => 0,
            'new_profiles' => 0, 'new_logs' => 0, 'updated_proofs' => 0, 'with_proof' => 0,
        ];
        $missing = $held = $pending = [];

        foreach ($source['rows'] as $row) {
            $uid = $row['user_legacy_id'];
            $profile = $profiles->get($uid);
            if (!$uid || !$accounts->has($uid) || ($profile->resign_date ?? null)) {
                $counts[$row['match_basis'] === 'unmatched' ? 'unmatched' : 'inactive']++;
                continue;
            }
            // 账号别名按固定编号核对 ERP 昵称和原表对应的钉钉姓名，解绑后不凭相近姓名认人。
            $boundName = trim((string) $bindings->get($uid));
            if ($row['review'] || trim($accounts[$uid]->nickname) !== $row['account_name']
                || ($row['match_basis'] === 'dingtalk' && $boundName !== $row['name'])) {
                $held[] = $row['name'];
                $counts['review']++;
                continue;
            }
            $key = "excel_baseline:{$year}:user:{$uid}";
            $proof = $row['proof'];
            $proofFields = $proof === null ? [] : [
                'social_security_proof_disk' => $proof['disk'], 'social_security_proof_path' => $proof['path'],
                'social_security_proof_name' => $proof['name'], 'social_security_proof_mime' => $proof['mime'],
                'social_security_proof_size' => $proof['size'],
            ];
            $hasProof = ($profile->social_security_proof_path ?? '') !== '';
            if (!$profile) {
                if (SeedSafety::insertMissing(AnnualLeaveBook::PROFILES, ['user_legacy_id' => $uid], [
                    'hire_date' => $row['hire_date'], 'social_security_months' => $row['social_security_months'],
                    'social_security_as_of' => $source['social_security_as_of'], 'hr_remark' => $row['remark'],
                ] + $proofFields)) $counts['new_profiles']++;
            } elseif (!$hasProof && $proofFields) {
                // 先在档案行锁内补挂，再判断期初是否已记账。人工换图和已核定的工龄依据都不能被重跑覆盖。
                $counts['updated_proofs'] += DB::table(AnnualLeaveBook::PROFILES)->where('id', $profile->id)
                    ->where('social_security_proof_path', $profile->social_security_proof_path)->update($proofFields);
            }
            if ($hasProof || $proofFields) $counts['with_proof']++;
            $counts['matched']++;
            $months = $profile ? $profile->social_security_months : $row['social_security_months'];
            if ($months === null) $missing[] = $row['name'];
            if ($book->existing($key)) continue;
            // 只记原表已休（含零），余额由自然年规则核算，不能用 Excel 的 TODAY() 缓存尾差调账。
            $pending[$uid] = [$key, $row];
        }

        if ($pending) {
            $people = app(AttendanceAccessService::class)->directory(true)
                ->whereIn('user_legacy_id', array_keys($pending))->orderBy('user_legacy_id')->get()->keyBy('user_legacy_id');
            $summaries = $book->summaries($people, $year, $source['social_security_as_of'], true);
            foreach ($pending as $uid => [$key, $row]) {
                if (!$people->has($uid)) throw new RuntimeException('年假台账对应账号状态已变化，请重新核对。');
                $book->append($people[$uid], null, $year, 'init_baseline', -(float) $row['used_2026'],
                    $source['social_security_as_of'], '年假台账期初已休', 'excel_baseline', $row['row'], $key, [
                        'sheet' => $source['sheet'], 'row' => $row['row'], 'source_sha256' => $source['source_sha256'],
                        'excel_entitlement' => $row['entitlement'], 'excel_remaining' => $row['remaining'],
                        'used_by_cells' => $row['used_by_cells'], 'used_2026' => $row['used_2026'],
                    ], $summaries[$uid]);
                $counts['new_logs']++;
            }
        }
        $this->command?->info('年假期初 '.json_encode($counts, JSON_THROW_ON_ERROR));
        $this->command?->info('已建账待补社保：'.(implode('、', $missing) ?: '无'));
        if ($held) $this->command?->warn('身份或余额待核对，未写入：'.implode('、', $held));
    }

    private function validatePackage(array $source): void
    {
        Validator::make($source, [
            'year' => 'required|integer|in:2026', 'sheet' => 'required|in:Sheet2 (2)',
            'social_security_as_of' => 'required|date_format:Y-m-d', 'source_sha256' => 'required|string|size:64',
            'rows' => 'required|array|list|size:69', 'rows.*.row' => 'required|integer|distinct|between:3,71',
            'rows.*.name' => 'required|string|max:80', 'rows.*.hire_date' => 'required|date_format:Y-m-d',
            'rows.*.social_security_months' => 'present|nullable|integer|between:0,720',
            'rows.*.remark' => 'present|nullable|string|max:500', 'rows.*.daily' => 'present|array',
            'rows.*.daily.*' => 'numeric', 'rows.*.used_before_september' => 'present|nullable|numeric',
            'rows.*.entitlement' => 'present|nullable|numeric', 'rows.*.remaining' => 'required|numeric',
            'rows.*.used_2026' => 'required|numeric|min:0', 'rows.*.used_by_cells' => 'required|numeric|min:0',
            'rows.*.user_legacy_id' => 'present|nullable|integer|min:1|distinct',
            'rows.*.account_name' => 'present|nullable|string', 'rows.*.review' => 'present|array|list',
            'rows.*.match_basis' => 'required|in:account,dingtalk,inactive,unmatched',
            'rows.*.proof' => 'present|nullable|array:disk,path,name,mime,size,sha256',
        ])->validate();
        if ($source['social_security_as_of'] !== $source['year'].'-12-31') throw new RuntimeException('年假期初核定日期与年度不符。');
        foreach ($source['rows'] as $row) {
            if ($row['proof'] !== null) $this->validateProof($row);
            // 月小计列不是休假日。用日格与差额两条独立路径复算，避免误把小计再次求和。
            $cells = round((float) $row['used_before_september'] + array_sum($row['daily']), 2);
            $used = round((float) $row['entitlement'] - $row['remaining'], 2);
            if ($cells !== $used || (float) $row['used_by_cells'] !== $cells || (float) $row['used_2026'] !== $used
                || ($row['match_basis'] === 'account' && $row['name'] !== $row['account_name'])) {
                throw new RuntimeException("第 {$row['row']} 行年假期初数据不一致，已停止建账。");
            }
        }
    }

    private function validateProof(array $row): void
    {
        $uid = $row['user_legacy_id'];
        $proof = $row['proof'];
        $sha = $proof['sha256'] ?? null;
        $size = $proof['size'] ?? null;
        if (!is_int($uid) || !in_array($row['match_basis'], ['account', 'dingtalk'], true) || $row['review']
            || ($proof['disk'] ?? null) !== 'oss' || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)
            || !is_int($size) || $size < 1 || $size > 10 * 1024 * 1024
            || !is_string($proof['path'] ?? null)
            || !preg_match("~^erp/hr-proofs/{$uid}/([a-f0-9-]{36})\.(jpe?g|png|webp)$~D", $proof['path'], $parts)) {
            throw new RuntimeException("第 {$row['row']} 行社保证明元数据无效，已停止建账。");
        }

        // 同一图片按员工编号隔离。校验导入时的确定性对象名，防止换错目录或将别人的元数据拼到本行。
        $hash = hash('sha256', "hr-proof-2026:{$uid}:{$sha}");
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hash, 0, 32), 4));
        $ext = $parts[2];
        if ($parts[1] !== $uuid || ($proof['mime'] ?? null) !== StorageFileObjects::PREVIEWS[$ext]
            || ($proof['name'] ?? null) !== $row['account_name']."-社保证明-2026.{$ext}") {
            throw new RuntimeException("第 {$row['row']} 行社保证明归属或格式不一致，已停止建账。");
        }
    }
}
