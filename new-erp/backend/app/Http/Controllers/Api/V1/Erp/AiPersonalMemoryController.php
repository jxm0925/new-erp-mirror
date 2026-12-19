<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Ai\AiPersonalMemoryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AiPersonalMemoryController extends Controller
{
    public function __construct(private readonly AiPersonalMemoryService $memories) {}

    private function respond(Request $request, callable $action, int $status = 200): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $actor = $request->attributes->get('erp_user');
            abort_unless($actor, 401, '请先登录 ERP。');
            return response()->json(['data' => $action($actor)], $status, $headers);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->validator->errors()->first(), 'errors' => $e->errors()], 422, $headers);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => '记录不存在或已删除。'], 404, $headers);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode(), $headers);
        } catch (Throwable) {
            // 调试环境也不能回显 SQL 绑定值、个人记忆正文或上游响应。
            return response()->json(['message' => '个人记忆暂不可用，请稍后重试。'], 503, $headers);
        }
    }

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->list($request->query(), $actor));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->create($request->all(), $actor), 201);
    }

    public function extract(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->extractCandidate($request->all(), $actor));
    }

    public function extractRecent(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->extractRecentCandidates($request->all(), $actor));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->update($id, $request->all(), $actor));
    }

    public function status(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->memories->setStatus($id, $request->all(), $actor));
    }

    public function delete(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request, $id) {
            $input = $request->validate(['business_version' => 'required|integer|min:1']);
            return $this->memories->delete($id, (int) $input['business_version'], $actor);
        });
    }
}
