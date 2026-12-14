<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\GlobalSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GlobalSearchController extends Controller
{
    public function index(Request $request, GlobalSearchService $search): JsonResponse
    {
        $user = $request->attributes->get('erp_user');
        abort_unless($user && empty($user->deleted_at), 401, '请先登录。');
        $data = $request->validate([
            'q' => 'nullable|string|max:80',
            'limit' => 'nullable|integer|min:1|max:10',
            'scope' => 'nullable|string|in:finance_invoices',
            'page' => 'nullable|integer|min:1|max:2147483647|prohibited_unless:scope,finance_invoices',
        ]);

        // 快捷搜索对所有账号都隐藏金额，也让响应过滤器在短词返回时无需额外查询金额权限。
        $request->attributes->set('erp_inventory_amount_visible', false);
        $scope = $data['scope'] ?? null;
        $groups = $search->search(
            $user,
            (string) ($data['q'] ?? ''),
            (int) ($data['limit'] ?? ($scope ? 10 : 5)),
            $scope,
            (int) ($data['page'] ?? 1),
        );

        return response()->json(['groups' => $groups])->header('Cache-Control', 'private, no-store');
    }
}
