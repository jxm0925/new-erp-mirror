<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\AuthContextService;

/** 工作台管理权限可以配置工具，不能代员工签发访问密钥。 */
final class AiToolAccess
{
    public function __construct(private readonly AuthContextService $auth) {}

    public function canManageTools(object $actor): bool
    {
        return $this->allowed($actor, ['ai.studio.manage', 'ai.mcp.token.manage']);
    }

    public function canManageTokens(object $actor): bool
    {
        return $this->allowed($actor, ['ai.mcp.token.manage']);
    }

    public function canManageDataSources(object $actor): bool
    {
        return (int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at)
            && $this->auth->isActiveUser($actor) && $this->auth->isSuperAdmin($actor);
    }

    public function assertManageDataSources(object $actor): void
    {
        abort_unless($this->canManageDataSources($actor), 403, '仅超级管理员可管理 AI 数据源白名单。');
    }

    public function assertManageTools(object $actor): void
    {
        abort_unless($this->canManageTools($actor), 403, '没有 AI 工具及连接器管理权限。');
    }

    public function assertManageTokens(object $actor): void
    {
        abort_unless($this->canManageTokens($actor), 403, '没有 AI 外部接入密钥管理权限。');
    }

    private function allowed(object $actor, array $permissions): bool
    {
        return (int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at) && $this->auth->isActiveUser($actor)
            && ($this->auth->isSuperAdmin($actor) || array_intersect($permissions, $this->auth->permissionCodes($actor)));
    }
}
