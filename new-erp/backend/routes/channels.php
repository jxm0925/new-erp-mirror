<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('inventory-alerts', function ($user) {
    if (!$user || !isset($user->legacy_id)) return false;
    $auth = app(\App\Services\Erp\AuthContextService::class);
    return $auth->isSuperAdmin($user) || in_array('inventory.alert.view', $auth->permissionCodes($user), true);
});

Broadcast::channel('approval-user.{userId}', function ($user, int $userId) {
    if (!$user || !isset($user->legacy_id)) return false;
    return (int) $user->legacy_id === $userId;
});

Broadcast::channel('erp-user.{userId}', function ($user, string $userId) {
    if (!ctype_digit($userId) || (string) (int) $userId !== $userId) return false;
    $userId = (int) $userId;
    return $user && isset($user->legacy_id) && (int) $user->legacy_id === $userId;
});

Broadcast::channel('erp-topic.{topic}', function ($user, string $topic) {
    $permission = \App\Events\ErpTopicBroadcast::PERMISSIONS[$topic] ?? null;
    if (!$permission || !isset($user->legacy_id)) return false;
    $auth = app(\App\Services\Erp\AuthContextService::class);
    return $auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true);
});
