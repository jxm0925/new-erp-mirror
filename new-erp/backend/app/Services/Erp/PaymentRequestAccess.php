<?php

declare(strict_types=1);

namespace App\Services\Erp;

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
        $flags['invoice'] = $flags['invoice'] || $flags['pay'];

        return $flags;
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

    public function visible(object $user): Builder
    {
        $flags = $this->permissions($user);
        abort_unless($flags['view'], 403, '没有付款申请查看权限。');
        $query = DB::table('erp_payment_requests');
        // 集中处理岗需跨部门办理。业务岗的仓库或销售数据范围不能放大为全公司银行卡、收款码查看权。
        if ($flags['pay'] || $flags['invoice'] || $flags['refund']) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user, $flags) {
            $scope->where('applicant_id', $user->legacy_id);
            if ($flags['dingtalk_sync']) {
                $scope->orWhere('source_type', 'dingtalk');
            }
        });
    }
}
