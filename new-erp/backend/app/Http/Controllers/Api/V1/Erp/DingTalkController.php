<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\DingTalk\DingTalkBindingService;
use App\Services\Erp\DingTalk\DingTalkConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class DingTalkController extends Controller
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly DingTalkConfigService $config,
        private readonly DingTalkBindingService $bindings,
    ) {}

    public function show(Request $request): array
    {
        $actor = $this->authorizeActor($request);

        return ['data' => $this->config->getConfig($actor)];
    }

    public function holidays(Request $request): array
    {
        $this->authorizeActor($request, 'attendance.view');
        $data = $request->validate(['year' => 'sometimes|integer|between:1901,2099']);

        return ['data' => $this->config->holidays((int) ($data['year'] ?? now('Asia/Shanghai')->year))];
    }

    public function save(Request $request): array
    {
        $actor = $this->authorizeActor($request);

        return ['message' => '钉钉企业应用配置已保存。', 'data' => $this->config->saveConfig($request->all(), $actor)];
    }

    public function saveConnection(Request $request): array
    {
        $actor = $this->authorizeActor($request);

        return ['message' => '连接设置已保存。', 'data' => $this->config->saveConnection($request->all(), $actor)];
    }

    public function saveOrgSync(Request $request): array
    {
        $actor = $this->authorizeActor($request);

        return ['message' => '通讯录同步设置已保存。', 'data' => $this->config->saveOrgSync($request->all(), $actor)];
    }

    public function templates(Request $request): array
    {
        $this->authorizeActor($request, 'attendance.sync');

        return ['data' => ['items' => $this->config->approvalTemplates($request->query())]];
    }

    public function saveAttendanceSync(Request $request): array
    {
        $actor = $this->authorizeActor($request);

        return ['message' => '考勤同步配置已保存。', 'data' => $this->config->saveAttendanceSync($request->all(), $actor)];
    }

    public function calendar(Request $request): array
    {
        $actor = $this->authorizeActor($request, 'attendance.view');

        return ['data' => $this->config->calendarConfig($actor)];
    }

    public function saveCalendar(Request $request): array
    {
        // 作息允许由具有全公司考勤规则管理权的员工维护，服务在写锁内校验两类管理权限。
        $actor = $this->activeActor($request);

        return ['message' => '作息与节假日已保存。', 'data' => $this->config->saveCalendar($request->all(), $actor)];
    }

    public function rotateSecret(Request $request): array
    {
        $actor = $this->authorizeActor($request);
        $result = $this->config->rotateSecret($request->all(), $actor);

        return ['message' => '钉钉密钥已加密更新。', 'data' => $result['service'], 'check' => $result['check'],
            'application_changed' => $result['application_changed']];
    }

    public function checkConnection(Request $request): array
    {
        $actor = $this->authorizeActor($request);
        $this->rateLimit($actor, 'check', 6);
        $result = $this->config->checkConnection($request->all(), $actor);

        return ['message' => $result['check']['message'], 'ok' => $result['check']['ok'],
            'data' => $result['service'], 'check' => $result['check']];
    }

    public function decryptSecret(Request $request): JsonResponse
    {
        $actor = $this->authorizeActor($request);
        $this->rateLimit($actor, 'decrypt', 15);

        return response()->json(['data' => $this->config->decryptSecret($request->all())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function bindings(Request $request): array
    {
        $this->authorizeActor($request);

        return ['data' => $this->bindings->listing($this->filters($request, false))];
    }

    public function listDirectory(Request $request): array
    {
        $this->authorizeActor($request);

        return ['data' => $this->bindings->directory($this->filters($request, true))];
    }

    public function autoMatch(Request $request): array
    {
        $actor = $this->authorizeActor($request);
        $request->validate(['sync_mobile' => 'sometimes|boolean']);

        return ['data' => $this->bindings->autoMatch($actor, $request->boolean('sync_mobile'))];
    }

    public function bindManual(Request $request, int $userLegacyId): array
    {
        $actor = $this->authorizeActor($request);
        $data = $request->validate(['dingtalk_userid' => 'required|string|max:128', 'sync_mobile' => 'sometimes|boolean']);

        return ['data' => $this->bindings->bindManual($userLegacyId, $data['dingtalk_userid'], $request->boolean('sync_mobile'), $actor)];
    }

    public function unbind(Request $request, int $userLegacyId): array
    {
        $actor = $this->authorizeActor($request);
        $this->bindings->unbind($userLegacyId, $actor);

        return ['message' => '已解除钉钉账号绑定。'];
    }

    public function syncMobiles(Request $request): array
    {
        $actor = $this->authorizeActor($request);
        // 仅空请求表示全量同步，拼错筛选字段或传入空选择不能退化为全员覆盖。
        $body = trim($request->getContent());
        abort_if(!$request->all() && $body !== '' && !preg_match('/^\{\s*\}$/D', $body),
            422, '同步请求格式无效，请重新选择员工。');
        abort_if(array_diff(array_keys($request->all()), ['user_legacy_ids']), 422, '请使用 user_legacy_ids 指定员工。');
        $data = $request->validate([
            'user_legacy_ids' => 'sometimes|array|list|min:1',
            'user_legacy_ids.*' => 'required|integer|min:1|distinct',
        ]);

        return ['data' => $this->bindings->syncMobiles($actor, $data['user_legacy_ids'] ?? null)];
    }

    private function filters(Request $request, bool $directory): array
    {
        return $request->validate([
            'page' => 'sometimes|integer|min:1|max:2147483647',
            'per_page' => 'sometimes|integer|between:1,50',
            'keyword' => 'nullable|string|max:120',
        ] + ($directory ? ['refresh' => 'sometimes|in:0,1,true,false'] : ['status' => 'sometimes|in:all,bound,unbound,mobile_diff']));
    }

    private function activeActor(Request $request): object
    {
        $actor = $request->attributes->get('erp_user') ?: $this->auth->currentUser($request);
        abort_unless($actor && (int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at)
            && $this->auth->isActiveUser($actor), 401, '请先登录 ERP。');

        return $actor;
    }

    private function authorizeActor(Request $request, string ...$readPermissions): object
    {
        $actor = $this->activeActor($request);
        $required = $request->isMethod('GET') || $request->isMethod('HEAD')
            ? ['system.third_party_service.view', 'system.third_party_service.manage', ...$readPermissions]
            : ['system.third_party_service.manage'];
        abort_unless($this->auth->isSuperAdmin($actor) || array_intersect($required, $this->auth->permissionCodes($actor)),
            403, '没有执行第三方服务配置操作的权限。');

        return $actor;
    }

    private function rateLimit(object $actor, string $action, int $limit): void
    {
        // ERP 中间件提供的是员工快照，按真实 legacy_id 限流，不依赖 Laravel User 模型。
        $key = 'erp:dingtalk:'.$action.':'.$actor->legacy_id;
        abort_if(RateLimiter::tooManyAttempts($key, $limit), 429, '操作过于频繁，请稍后重试。');
        RateLimiter::hit($key, 60);
    }
}
