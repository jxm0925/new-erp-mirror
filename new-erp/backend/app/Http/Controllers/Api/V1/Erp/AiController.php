<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Ai\AiAttachmentTempStore;
use App\Services\Erp\Ai\{AiAccessTokenService, AiModelAccessPolicyService};
use App\Services\Erp\Ai\{AiAgentService, AiBusinessContextService, AiChatService, AiGatewayService, AiPersonalKnowledgeService, AiPersonalMemoryService, AiToolAccess, AiToolRegistry};
use App\Services\Erp\Crm\CrmAssignmentAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AiController extends Controller
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiAgentService $agents,
        private readonly AiChatService $chat,
        private readonly AiGatewayService $gateway,
        private readonly AiModelAccessPolicyService $modelPolicy,
        private readonly AiAccessTokenService $tokens,
        private readonly AiToolRegistry $tools,
        private readonly AiToolAccess $toolAccess,
        private readonly AiPersonalKnowledgeService $personalKnowledge,
        private readonly AiPersonalMemoryService $memories,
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
        $super = $this->auth->isSuperAdmin($actor);
        $canAssignLead = $super || (in_array('crm.lead.assign', $codes, true)
            && in_array('assign', app(CrmAssignmentAccessService::class)->activeGrant($actor)?->actions ?? [], true));
        $storageScope = $this->toolAccess->storageScope($actor);
        $usageScope = $this->toolAccess->modelUsageScope($actor);
        $runtime = $this->gateway->runtimeStatus();
        $effective = $this->modelPolicy->resolveEffectivePolicy($actor, $runtime['models']);
        $selfService = array_intersect_key($effective['self_service_token'], array_flip([
            'enabled', 'max_security_level', 'channels', 'max_active_tokens',
        ]));
        $selfService['active_count'] = $this->tokens->activeCount((int) $actor->legacy_id);
        $canAnalyzeCost = $this->toolAccess->canAnalyzeCost($actor);
        $tools = array_values($this->tools->availableForAgent($actor, $codes));
        // 仅在工作台汇总可见的工具说明。模型执行和外部 MCP 仍按各自的密级独立取目录。
        if ($canAnalyzeCost) {
            $tools = array_merge($tools, array_values($this->tools->available($actor, $codes, 'L3')));
        }
        return response()->json(['data' => [
            'runtime' => $this->gateway->runtimeStatusForUser($actor, $this->modelPolicy, $runtime, $effective),
            'model_quota' => $this->modelPolicy->userQuotaView($actor, $runtime['models'], $effective),
            'agents' => $this->agents->listing($actor, $codes, ['per_page' => 50, 'workspace_only' => true]),
            'tools' => $tools,
            'personal_kb' => $this->personalKnowledge->summary($actor),
            'personal_memory' => $this->memories->summary($actor),
            'agent_builder' => ['code' => 'agent_builder', 'name' => '对话创建智能体'],
            'permissions' => ['studio_manage' => $this->agents->canManage($actor),
                'cost_analyze' => $canAnalyzeCost,
                'token_manage' => $this->toolAccess->canManageTokens($actor),
                'self_service_token' => $selfService,
                'model_policy_manage' => $usageScope === 'all', 'model_usage_scope' => $usageScope,
                'tools_manage' => $this->toolAccess->canManageTools($actor),
                'storage_manage' => $storageScope !== null, 'storage_scope' => $storageScope,
                'data_sources_manage' => $this->toolAccess->canManageDataSources($actor),
                'sales_order_create' => $super || in_array('sales_order.create', $codes, true),
                'crm_followup_use' => $super || AiBusinessContextService::canUseFollowup($codes),
                'crm_lead_create' => $super || in_array('crm.lead.create', $codes, true),
                'crm_lead_assign' => $canAssignLead,
                'third_party_manage' => $super || in_array('system.third_party_service.manage', $codes, true),
                'audit_view' => $super || in_array('ai.audit.view', $codes, true)],
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function sessions(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->sessions($this->page($request), $actor, $codes)],
            200, ['Cache-Control' => 'private, no-store']);
    }

    public function createSession(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->createSession($request->all(), $actor, $codes)], 201);
    }

    public function session(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        $filters = $this->page($request) + $request->validate(['parent_id' => 'nullable|integer|min:1']);
        return response()->json(['data' => $this->chat->detail($id, $filters, $actor, $codes)],
            200, ['Cache-Control' => 'private, no-store']);
    }

    public function compactSession(Request $request, int $id)
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            [$actor, $codes] = $this->actor($request);
            $result = $this->chat->compactSession($id, $request->all(), $actor, $codes);
            return response()->json(['data' => $result], 200, $headers);
        } catch (ValidationException $e) {
            return response()->json(['message' => '请检查压缩参数。', 'errors' => $e->errors()], 422, $headers);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => '对话不存在或不可访问。'], 404, $headers);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage() ?: '无权访问该对话。'], $e->getStatusCode(), $headers);
        } catch (Throwable) {
            return response()->json(['message' => '对话压缩暂不可用，请稍后重试。'], 503, $headers);
        }
    }

    public function tablePage(Request $request, int $id)
    {
        [$actor, $codes] = $this->actor($request);
        return response()->json(['data' => $this->chat->tablePage($id, $request->all(), $actor, $codes)],
            200, ['Cache-Control' => 'private, no-store']);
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

    public function stream(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$actor, $codes] = $this->actor($request);
        $send = static function (string $event, array $payload): void {
            if (connection_aborted()) return;
            echo 'event: '.$event."\n";
            echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
            flush();
        };
        $turn = $this->chat->streamTurn($id, $request->all(), $actor, $codes, $send, $request->ip());
        // 先运行到用户消息提交点。空间不足和 OSS 故障必须在 SSE 发送 200 前返回，不能只发流内错误。
        // 归档也处于请求生命周期内，避免大文件已上传却在写消息或执行补偿时触发 PHP 默认超时。
        @set_time_limit(0);
        try {
            $turn->rewind();
        } catch (HttpExceptionInterface $e) {
            // SSE 客户端通常只接受 text/event-stream，不能把预检拒绝渲染成 HTML 或流内 200。
            if (in_array($e->getStatusCode(), [403, 429], true)) {
                return response()->json(['message' => $e->getMessage()], $e->getStatusCode(), ['Cache-Control' => 'private, no-store']);
            }
            throw $e;
        } catch (ValidationException|ModelNotFoundException $e) {
            throw $e;
        } catch (Throwable) {
            abort(503, '对话暂时无法保存，请稍后重试。');
        }
        return new StreamedResponse(function () use ($id, $turn, $send): void {
            // 继续执行仅用于感知停止后保存已有答案；curl 回调负责及时中断上游，不能放任模型继续生成。
            $oldIgnore = ignore_user_abort(true);
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) { if (!@ob_end_flush()) break; }
            $send('ready', ['session_id' => $id]);
            try {
                $turn->next();
            } catch (Throwable) {
                // 持久化异常也只返回固定文案，不把 SQL、输入文档或凭据带入 SSE/应用日志。
                $send('error', ['code' => 'persistence_failed', 'message' => '对话保存未完成，请刷新确认后再重试。']);
            } finally { ignore_user_abort((bool) $oldIgnore); }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8', 'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function extract(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $data = $request->validate([
            'file' => 'required|file|max:30720',
            'service_code' => 'nullable|string|max:64', 'model_name' => 'nullable|string|max:120',
        ]);
        return response()->json(['data' => $this->chat->storeAttachment(
            $data['file'], $actor, $codes, $data['service_code'] ?? null, $data['model_name'] ?? null
        )]);
    }

    public function deleteAttachment(Request $request, string $id, AiAttachmentTempStore $temp)
    {
        [$actor] = $this->actor($request);
        $temp->delete($id, (int) $actor->legacy_id);
        return response()->json(['message' => '暂存附件已移除。']);
    }

    public function agents(Request $request)
    {
        [$actor, $codes] = $this->actor($request);
        $filters = $this->page($request) + $request->validate([
            'include_disabled' => 'sometimes|boolean', 'workspace_only' => 'sometimes|boolean',
        ]);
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
            'security_level' => 'sometimes|in:L1,L2,L3',
            'agent_code' => 'sometimes|string|max:64', 'status' => 'sometimes|in:ok,stopped,denied,failed', 'trace_id' => 'sometimes|string|max:64']);
        return response()->json(['data' => $this->chat->auditLogs($filters, $actor, $codes)],
            200, ['Cache-Control' => 'private, no-store']);
    }
}
