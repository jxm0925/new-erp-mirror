<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Ai\{AiAccessTokenService, AiConnectorService, AiDataSourceService, AiToolManagementService};
use App\Services\Erp\AuthContextService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AiToolsMcpController extends Controller
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiToolManagementService $tools,
        private readonly AiDataSourceService $sources,
        private readonly AiAccessTokenService $tokens,
        private readonly AiConnectorService $connectors,
    ) {}

    private function respond(Request $request, callable $action, int $status = 200): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $actor = $request->attributes->get('erp_user') ?? $this->auth->currentUser($request);
            abort_unless($actor && empty($actor->deleted_at) && $this->auth->isActiveUser($actor), 401, '请先登录 ERP。');
            return response()->json(['data' => $action($actor)], $status, $headers);
        } catch (ValidationException $e) {
            return response()->json(['message' => '请求参数校验失败。', 'errors' => $e->errors()], 422, $headers);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => '指定记录不存在或已删除。'], 404, $headers);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode(), $headers);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => '配置已存在，请刷新后重试。'], 409, $headers);
        } catch (Throwable) {
            // 数据库错误可能带完整 INSERT 绑定值，调试环境也不能返回哈希或密文。
            return response()->json(['message' => 'AI 工具管理服务暂不可用。'], 503, $headers);
        }
    }

    private function version(Request $request): int
    {
        return (int) $request->validate(['business_version' => 'required|integer|min:1'])['business_version'];
    }

    public function tools(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->listTools($request->query(), $actor));
    }

    public function meta(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->meta($actor));
    }

    public function toolPermissions(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->listAssignablePermissions($request->query(), $actor));
    }

    public function difyDatasets(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->listDifyDatasets($request->all(), $actor));
    }

    public function createTool(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->createCustom($request->all(), $actor), 201);
    }

    public function updateBuiltin(Request $request, string $code): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->updateBuiltin($code, $request->all(), $actor));
    }

    public function updateTool(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->updateCustom($id, $request->all(), $actor));
    }

    public function deleteTool(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tools->deleteCustom($id, $this->version($request), $actor));
    }

    public function testTool(Request $request, string $code): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request, $code) {
            $input = $request->validate(['arguments' => 'sometimes|array']);
            return $this->tools->testTool($code, $input['arguments'] ?? [], $actor, $this->auth->permissionCodes($actor), $request->ip());
        });
    }

    public function dataSources(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->listDataSources($request->query(), $actor));
    }

    public function dataSourceTables(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->listDatabaseTables($request->query(), $actor));
    }

    public function dataSourceColumns(Request $request, string $table): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->inspectTableColumns($table, $actor));
    }

    public function dataSourcePermissions(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->listPermissions($request->query(), $actor));
    }

    public function createDataSource(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->createDataSource($request->all(), $actor), 201);
    }

    public function updateDataSource(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->updateDataSource($id, $request->all(), $actor));
    }

    public function deleteDataSource(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->sources->deleteDataSource($id, $request->json()->all(), $actor));
    }

    public function tokens(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->listTokens($request->query(), $actor));
    }

    public function employees(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->searchEmployees($request->query(), $actor));
    }

    public function issueToken(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->issueToken($request->all(), $actor, $request), 201);
    }

    public function updateToken(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->updateToken($id, $request->all(), $actor));
    }

    public function rotateToken(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->rotateToken($id, $this->version($request), $actor, $request));
    }

    public function revokeToken(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->tokens->revokeToken($id, $this->version($request), $actor));
    }

    public function connectors(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->connectors->listConnectors($request->query(), $actor));
    }

    public function createConnector(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->connectors->createConnector($request->all(), $actor), 201);
    }

    public function updateConnector(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->connectors->updateConnector($id, $request->all(), $actor));
    }

    public function deleteConnector(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->connectors->deleteConnector($id, $this->version($request), $actor));
    }

    public function syncTools(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->connectors->syncTools($id, $actor));
    }

    public function enableTools(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request, $id) {
            $data = $request->validate(['remote_tool_names' => 'present|array|list|max:500']);
            return $this->connectors->applyEnabledTools($id, $data['remote_tool_names'], $this->version($request), $actor);
        });
    }
}
