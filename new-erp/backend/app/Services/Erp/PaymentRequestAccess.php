<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\ApprovalTask;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PaymentRequestAccess
{
    private const BUTTONS = ['view', 'create', 'pay', 'invoice', 'refund', 'dingtalk_sync', 'phone_book'];

    public function __construct(private readonly AuthContextService $auth) {}

    public function permissions(object $user): array
    {
        $codes = $this->auth->permissionCodes($user);
        $flags = [];
        foreach (self::BUTTONS as $action) {
            $flags[$action] = in_array('finance.payment_request.'.$action, $codes, true);
        }
        if (!$flags['view']) {
            // 缺少财务查看权限时，孤立的操作权限也不能扩张审批人的可见范围或显示写入口。
            $flags = array_fill_keys(self::BUTTONS, false);
        }
        $flags['approval_view'] = in_array('approval.task.view', $codes, true);
        $flags['invoice'] = $flags['invoice'] || $flags['pay'];

        return $flags;
    }

    public function authorizeRead(Request $request): object
    {
        $user = $request->attributes->get('erp_user') ?? $this->auth->currentUser($request);
        abort_unless($user, 401, '请先登录。');
        $flags = $this->permissions($user);
        abort_unless($flags['view'] || $flags['approval_view'], 403, '没有付款申请查看权限。');

        return $user;
    }

    public function authorize(Request $request, string ...$actions): object
    {
        $user = $request->attributes->get('erp_user') ?? $this->auth->currentUser($request);
        abort_unless($user, 401, '请先登录。');
        $flags = $this->permissions($user);
        abort_unless($flags['view'] && (!$actions || array_intersect($actions, array_keys(array_filter($flags)))),
            403, '没有相应的付款申请操作权限。');

        return $user;
    }

    public function visible(object $user, bool $allowApprovalReader = false): Builder
    {
        $flags = $this->permissions($user);
        abort_unless($flags['view'] || ($allowApprovalReader && $flags['approval_view']), 403, '没有付款申请查看权限。');
        $query = DB::table('erp_payment_requests');
        // 审批任务只授权关联的 ERP 原单，不能经申请人身份继续读取历史免审单或钉钉同步单。
        if (!$flags['view']) {
            return $query->where('source_type', 'erp')->whereIn('id', $this->approvalLinkedIds($user));
        }

        // 集中处理岗需跨部门办理。业务岗的仓库或销售数据范围不能放大为全公司银行卡、收款码查看权。
        if ($flags['pay'] || $flags['invoice'] || $flags['refund']) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user, $flags) {
            $scope->where('applicant_id', $user->legacy_id);
            if ($flags['dingtalk_sync']) {
                $scope->orWhere('source_type', 'dingtalk');
            }
            // 财务查看人读取已绑定附件也沿用此范围。纯审批人仅可从显式允许的列表和详情进入。
            $scope->orWhereIn('id', $this->approvalLinkedIds($user));
        });
    }

    /** 用子查询保留列表、汇总、相似申请和详情的同一可见范围，不在 PHP 中全量加载历史任务。 */
    private function approvalLinkedIds(object $user): Builder
    {
        $tasks = ApprovalTask::query()->select('business_id')->where('business_object_code', 'PAYMENT_REQUEST');
        if ($this->auth->isSuperAdmin($user) || in_array('approval.all', $this->auth->permissionCodes($user), true)) {
            return $tasks->toBase();
        }

        $userId = (int) $user->legacy_id;
        return $tasks->where(function ($linked) use ($userId) {
            $linked->where('initiator_id', $userId)
                ->orWhereHas('nodes', fn ($node) => $node->where('decided_by', $userId))
                ->orWhereHas('nodes.decisions', fn ($decision) => $decision->where('approver_id', $userId))
                ->orWhereHas('assignees', fn ($assignee) => $assignee->where('user_id', $userId)
                    ->whereIn('status', ['APPROVED', 'REJECTED', 'TRANSFERRED', 'APPROVE', 'REJECT']))
                // 后续节点会提前冻结 PENDING 指派人，仅当前待办节点可提前查看原单，跳过和抄送均不放行。
                ->orWhere(function ($pending) use ($userId) {
                    $pending->where('task_status', 'PENDING')->whereHas('nodes', fn ($node) => $node
                        ->where('node_type', 'APPROVAL')->where('node_status', 'PENDING')
                        ->whereHas('assignees', fn ($assignee) => $assignee->where('user_id', $userId)->where('status', 'PENDING')));
                });
        })->toBase();
    }
}
