<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Ai\{AiAgentService, AiChatService, AiGatewayService, AiPersonalKnowledgeService, AiToolAccess, AiToolRegistry};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AiController extends Controller
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiAgentService $agents,
        private readonly AiChatService $chat,
        private readonly AiGatewayService $gateway,
        private readonly AiToolRegistry $tools,
        private readonly AiToolAccess $toolAccess,
        private readonly AiPersonalKnowledgeService $personalKnowledge,
    ) {}

    private function actor(Request $request): array
    {
        $actor = $request->attributes->get('erp_user') ?? $this->auth->currentUser($request);
        abort_unless($actor && empty($actor->deleted_at) && $this->auth->isActiveUser($actor), 401, '请先登录 ERP。');
        return [$actor, $this->auth->permissionCodes($actor)];
    }

    private function page(Request $request): array
    {
        return $request->validate(['page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:50', 'keyword' => 'nullable|string|max:160']);
    }

    public function bootstrap(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $this->agents->assertWorkspace($actor, $codes);
        $this->agents->ensureBuiltinAgents();
        return response()->json(['data' => [
            'runtime' => $this->gateway->runtimeStatus(), 'agents' => $this->agents->listing($actor, $codes, ['per_page' => 50]),
            'tools' => array_values($this->tools->available($actor, $codes)),
            'personal_kb' => $this->personalKnowledge->summary($actor),
            'agent_builder' => ['code' => 'agent_builder', 'name' => '对话创建智能体'],
            'permissions' => ['studio_manage' => $this->agents->canManage($actor),
                'token_manage' => $this->toolAccess->canManageTokens($actor),
                'tools_manage' => $this->toolAccess->canManageTools($actor),
                'data_sources_manage' => $this->toolAccess->canManageDataSources($actor),
                'audit_view' => $this->auth->isSuperAdmin($actor) || in_array('ai.audit.view', $codes, true)],
        ]]);
    }

    public function sessions(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->sessions($this->page($request), $actor, $codes)]);
    }

    public function createSession(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->createSession($request->all(), $actor, $codes)], 201);
    }

    public function session(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->detail($id, $this->page($request), $actor, $codes)]);
    }

    public function tablePage(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->tablePage($id, $request->all(), $actor, $codes)]);
    }

    public function renameSession(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        $data = $request->validate(['title' => 'required|string|max:160']);
        abort_if(trim($data['title']) === '', 422, '请输入对话标题。');
        return response()->json(['data' => $this->chat->rename($id, $data['title'], $actor, $codes)]);
    }

    public function deleteSession(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        $this->chat->deleteSession($id, $actor, $codes);
        return response()->json(['message' => '对话已删除']);
    }

    public function stream(Request $request, int $id): StreamedResponse
    {
        [$actor, $codes] = $this->actor($request);
        $data = $this->chat->validateTurn($id, $request->all(), $actor, $codes);
        $ip = $request->ip();
        return new StreamedResponse(function () use ($id, $data, $actor, $codes, $ip): void {
            // 继续执行仅用于感知停止后保存已有答案；curl 回调负责及时中断上游，不能放任模型继续生成。
            $oldIgnore = ignore_user_abort(true);
            @set_time_limit(0);
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) { if (!@ob_end_flush()) break; }
            $send = static function (string $event, array $payload): void {
                if (connection_aborted()) return;
                echo 'event: '.$event."\n";
                echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                flush();
            };
            // 立即写出帧并周期心跳，配合禁缓冲响应头让 Nginx 和开发代理转发实时增量。
            $send('ready', ['session_id' => $id]);
            try { $this->chat->streamTurn($id, $data, $actor, $codes, $send, $ip); }
            catch (Throwable) {
                // 持久化异常也只返回固定文案，不把 SQL、输入文档或凭据带入 SSE/应用日志。
                $send('error', ['code' => 'persistence_failed', 'message' => '对话保存未完成，请刷新确认后再重试。']);
            } finally { ignore_user_abort((bool) $oldIgnore); }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8', 'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function extract(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $request->validate(['file' => 'required|file|max:5120']);
        return response()->json(['data' => $this->chat->storeAttachment($request->file('file'), $actor, $codes)]);
    }

    public function agents(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $filters = $this->page($request) + $request->validate(['include_disabled' => 'sometimes|boolean']);
        return response()->json(['data' => $this->agents->listing($actor, $codes, $filters)]);
    }

    public function publish(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $data = $request->validate(['draft' => 'required|array']);
        return response()->json(['data' => $this->agents->publishFromDraft($data['draft'], $actor, $codes)], 201);
    }

    public function updateAgent(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->agents->update($id, $request->all(), $actor, $codes)]);
    }

    public function deleteAgent(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        $data = $request->validate(['business_version' => 'required|integer|min:1']);
        $this->agents->delete($id, (int) $data['business_version'], $actor, $codes);
        return response()->json(['message' => '智能体已删除']);
    }

    public function auditLogs(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $filters = $this->page($request) + $request->validate(['user_legacy_id' => 'sometimes|integer|min:1',
            'agent_code' => 'sometimes|string|max:64', 'status' => 'sometimes|in:ok,stopped,denied,failed', 'trace_id' => 'sometimes|string|max:64']);
        return response()->json(['data' => $this->chat->auditLogs($filters, $actor, $codes)]);
    }
}
