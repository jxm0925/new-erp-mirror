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

    public function canManageModelPolicy(object $actor): bool
    {
        return $this->canManageTools($actor);
    }

    public function modelUsageScope(object $actor): ?string
    {
        // 只有模型策略管理员增加全公司范围，部门负责人沿用文件空间的在职与主责部门判定。
        return $this->canManageModelPolicy($actor) ? 'all' : $this->storageScope($actor);
    }

    public function canAnalyzeCost(object $actor): bool
    {
        // 即使是超管也必须实际取得启用中的权限。不能复用允许超管跳过权限码的管理判定。
        return (int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at)
            && $this->auth->isActiveUser($actor)
            && in_array('ai.cost.analyze', $this->auth->permissionCodes($actor), true);
    }

    public function canManageTokens(object $actor): bool
    {
        return $this->allowed($actor, ['ai.mcp.token.manage']);
    }

    public function canManageStorage(object $actor): bool
    {
        return $this->storageScope($actor) !== null;
    }

    public function storageScope(object $actor): ?string
    {
        if ((int) ($actor->legacy_id ?? 0) <= 0 || !empty($actor->deleted_at) || !$this->auth->isActiveUser($actor)) {
            return null;
        }
        // 工作台、密钥以及其他业务模块的全公司数据权限都不能扩大员工文件管理范围。
        if ($this->auth->isSuperAdmin($actor)) return 'all';
        return $this->auth->isDepartmentPrincipal($actor) ? 'department' : null;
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
