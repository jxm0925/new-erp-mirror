<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\Erp\{AiController, AiToolsMcpController};
use App\Services\Erp\Ai\{AiToolAccess, AiToolRegistry};
use App\Services\Erp\InventoryAmountVisibilityService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FilterInventoryAmounts
{
    public function __construct(private readonly InventoryAmountVisibilityService $visibility) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$response instanceof JsonResponse || !$request->is('api/v1/erp/*')) return $response;

        // 成本分析与库存估值各自授权。只认指定内部动作的服务端响应，绝不能由请求参数、外部工具或普通会话声明 L3。
        $action = $request->route()?->getActionName();
        $payload = null;
        if ($response->isSuccessful() && in_array($action,
            [AiController::class.'@session', AiController::class.'@tablePage', AiToolsMcpController::class.'@testTool'], true)) {
            $payload = $response->getData();
            $cost = match ($action) {
                AiController::class.'@session' => ($payload->data->session->security_level ?? null) === 'L3',
                AiController::class.'@tablePage' => ($payload->data->security_level ?? null) === 'L3',
                AiToolsMcpController::class.'@testTool' => in_array($request->route('code'), AiToolRegistry::COST_TOOLS, true)
                    && ($payload->data->result->security_level ?? null) === 'L3',
                default => false,
            };
            if ($cost) {
                $actor = $request->attributes->get('erp_user');
                abort_unless($actor && app(AiToolAccess::class)->canAnalyzeCost($actor), 403);
                return $response;
            }
        }
        if ($this->visibility->canView($request)) return $response;

        // Decode as objects: empty JSON objects must not turn into lists when hidden fields are removed.
        $payload ??= $response->getData();
        $filtered = $this->visibility->forResponse($payload, $request);
        // 通用成本字段正则也会匹配 cost_analyze，仅保留这两个入口的布尔能力标志。
        if (in_array($action, [AiController::class.'@bootstrap', AiToolsMcpController::class.'@meta'], true)
            && is_bool($payload->data->permissions->cost_analyze ?? null)) {
            $filtered->data->permissions->cost_analyze = $payload->data->permissions->cost_analyze;
        }
        $response->setData($filtered);
        return $response;
    }
}
