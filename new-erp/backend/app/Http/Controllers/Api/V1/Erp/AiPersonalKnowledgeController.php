<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Ai\AiPersonalKnowledgeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AiPersonalKnowledgeController extends Controller
{
    public function __construct(private readonly AiPersonalKnowledgeService $knowledge) {}

    private function respond(Request $request, callable $action, int $status = 200): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $actor = $request->attributes->get('erp_user');
            abort_unless($actor, 401, '请先登录 ERP。');
            return response()->json(['data' => $action($actor)], $status, $headers);
        } catch (ValidationException $e) {
            return response()->json(['message' => '请检查填写内容。', 'errors' => $e->errors()], 422, $headers);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => '记录不存在或已删除。'], 404, $headers);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode(), $headers);
        } catch (Throwable) {
            // 调试环境的 SQL 绑定值、OSS 异常和用户正文不能通过错误响应泄露。
            return response()->json(['message' => '个人知识库暂不可用，请稍后重试。'], 503, $headers);
        }
    }

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->knowledge->list($request->query(), $actor));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->knowledge->create($request->all(), $actor), 201);
    }

    public function detail(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->knowledge->detail($id, $actor));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->knowledge->update($id, $request->all(), $actor));
    }

    public function status(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, fn ($actor) => $this->knowledge->setStatus($id, $request->all(), $actor));
    }

    public function delete(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request, $id) {
            $input = $request->validate(['business_version' => 'required|integer|min:1']);
            return $this->knowledge->delete($id, (int) $input['business_version'], $actor);
        });
    }

    public function extractDocument(Request $request): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request) {
            $request->validate(['file' => 'required|file|max:15360']);
            return $this->knowledge->extractDocument($request->file('file'), $actor);
        });
    }

    public function uploadMedia(Request $request): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request) {
            $request->validate(['file' => 'required|file|max:102400']);
            return $this->knowledge->uploadMedia($request->file('file'), $actor);
        }, 201);
    }

    public function deleteMedia(Request $request): JsonResponse
    {
        return $this->respond($request, function ($actor) use ($request) {
            $input = $request->validate(['oss_key' => 'required|string|max:1023']);
            return $this->knowledge->deleteStagingMedia($input['oss_key'], $actor);
        });
    }
}
