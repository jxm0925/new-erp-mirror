<?php

namespace App\Services\Erp\Notification;

use App\Events\ErpNotificationBroadcast;
use App\Events\ErpScreenNoticeBroadcast;
use App\Events\ErpTopicBroadcast;
use App\Models\Erp\ErpScreenNotification;
use App\Models\Erp\ErpSystemNotification;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

final class ErpNotificationService
{
    public const CATEGORY_LABELS = [
        'production_order_confirm' => '待生产确认',
        'production_block' => '生产告警',
        'production_pause' => '生产告警',
        'drawing_request' => '图纸需求',
        'lead_assign' => '线索分配',
    ];

    private static function ids(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (!is_int($value) && !is_string($value)) continue;
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function activeUsers(): QueryBuilder
    {
        return DB::table('erp_legacy_admin_users as u')
            ->whereNull('u.deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(u.status))'), ['normal', 'active']);
    }

    public function resolveRecipientIdsByPermissions(array $permissionCodes, array $extraUserIds = []): array
    {
        // 与 AuthContextService 的有效账号、旧管理员组、启用角色和权限口径一致。
        // 额外指定的负责人、销售员和操作人也必须经过同一账号状态过滤。
        $users = $this->activeUsers()
            ->where(function ($eligible) use ($permissionCodes, $extraUserIds) {
                $eligible->whereIn('u.legacy_id', self::ids($extraUserIds))
                    ->orWhereRaw("BINARY u.username = 'admin'")
                    ->orWhereJsonContains('u.auth_group_names', 'Admin group')
                    ->orWhereExists(function ($roles) use ($permissionCodes) {
                        $roles->selectRaw('1')->from('erp_rbac_user_roles as ur')
                            ->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
                            ->whereColumn('ur.user_legacy_id', 'u.legacy_id')
                            ->where('r.enabled', true)
                            ->where(function ($role) use ($permissionCodes) {
                                $role->where('r.code', 'admin')->orWhereIn('r.id', function ($grants) use ($permissionCodes) {
                                    $grants->select('rp.role_id')->from('erp_rbac_role_permissions as rp')
                                        ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')
                                        ->where('p.enabled', true)->whereIn('p.code', $permissionCodes);
                                });
                            });
                    });
            })->pluck('u.legacy_id');

        return self::ids($users->all());
    }

    public function notifyByPermissions(array $permissionCodes, array $payload, array $extraUserIds = []): Collection
    {
        return $this->notifyUsers($this->resolveRecipientIdsByPermissions($permissionCodes, $extraUserIds), $payload);
    }

    /** 返回本次确需提醒的个人记录。相同内容重放不能把已读通知重新置为未读。 */
    public function notifyUsers(array $userIds, array $payload): Collection
    {
        $ids = self::ids($userIds);
        if (!$ids) return collect();
        $message = [
            'event_group_key' => $payload['event_group_key'],
            'category' => $payload['category'],
            'level' => $payload['level'] ?? 'warning',
            'title' => $payload['title'],
            'content' => $payload['content'],
            'business_type' => $payload['business_type'] ?? null,
            'business_id' => $payload['business_id'] ?? null,
            'business_no' => $payload['business_no'] ?? null,
            'target_route' => $payload['target_route'] ?? null,
            'action_label' => $payload['action_label'] ?? null,
            'extra_payload' => $payload['extra_payload'] ?? null,
        ];

        return DB::transaction(function () use ($ids, $message) {
            $ids = self::ids($this->activeUsers()->whereIn('u.legacy_id', $ids)->pluck('u.legacy_id')->all());
            if (!$ids) return collect();
            $changed = collect();
            $time = now()->startOfSecond();
            $group = $message['event_group_key'];
            $existing = ErpSystemNotification::query()->where('event_group_key', $group)
                ->whereIn('recipient_user_id', $ids)->lockForUpdate()->get()->keyBy('recipient_user_id');
            foreach ($ids as $uid) {
                $row = $existing->get($uid);
                if ($row && $row->status !== 'resolved' && $row->title === $message['title']
                    && $row->content === $message['content'] && $row->level === $message['level']) {
                    // 跳转地址、单号等附加信息可以变化，但不改变提醒时间或已读状态。
                    if ($row->fill($message)->isDirty()) $row->save();
                    continue;
                }
                $changed->push(ErpSystemNotification::query()->updateOrCreate(
                    ['dedup_key' => $group.':user:'.$uid],
                    $message + [
                        'recipient_user_id' => $uid, 'status' => 'unread',
                        'notified_at' => $time, 'read_at' => null, 'resolved_at' => null,
                    ]
                ));
            }
            $this->broadcastUsers($changed, $message + ['notified_at' => $time->toISOString()], 'pushed');
            return $changed;
        }, 3);
    }

    public function publishScreenAlert(string $screenKey, array $payload): ?ErpScreenNotification
    {
        if (!in_array($screenKey, ScreenNoticePayload::SCREENS, true)) return null;
        $fields = ScreenNoticePayload::fields($screenKey, $payload);

        return DB::transaction(function () use ($fields) {
            $key = ['dedup_key' => $fields['dedup_key']];
            $existing = ErpScreenNotification::query()->where($key)->lockForUpdate()->first();
            if ($existing && $existing->status === 'active' && !$existing->fill($fields)->isDirty()) return null;

            $notice = ErpScreenNotification::query()->updateOrCreate($key, $fields + [
                'status' => 'active', 'notified_at' => now()->startOfSecond(), 'resolved_at' => null,
            ]);
            $this->afterCommit(new ErpScreenNoticeBroadcast($notice));
            return $notice;
        }, 3);
    }

    public function resolveByBusiness(string $businessType, int $businessId, ?array $categories = null, ?string $screenKey = null): void
    {
        DB::transaction(function () use ($businessType, $businessId, $categories, $screenKey) {
            // 收件范围可能已变，按历史未消警记录处理，不能重新按当前权限推算收件人。
            $business = ['business_type' => $businessType, 'business_id' => $businessId];
            $time = now()->startOfSecond();
            $resolved = ['status' => 'resolved', 'resolved_at' => $time];
            $personal = ErpSystemNotification::query()->where($business)->where('status', '!=', 'resolved');
            if ($categories !== null) $personal->whereIn('category', $categories);
            $rows = $personal->lockForUpdate()->get(['id', 'recipient_user_id', 'event_group_key', 'category']);
            if ($rows->isNotEmpty()) {
                ErpSystemNotification::query()->whereKey($rows->modelKeys())->update($resolved);
                foreach ($rows->groupBy('event_group_key') as $group => $recipients) {
                    $this->broadcastUsers($recipients, $business + [
                        'event_group_key' => (string) $group,
                        'categories' => $recipients->pluck('category')->unique()->values()->all(),
                        'resolved_at' => $time->toISOString(),
                    ], 'resolved');
                }
            }
            // CRM 仅限个人频道，即使存在异常历史数据也不能向免登录大屏广播消警。
            if (in_array($businessType, ['crm_drawing_request', 'crm_lead'], true)) return;
            $screen = ErpScreenNotification::query()->where($business)->where('status', 'active');
            if ($categories !== null) $screen->whereIn('category', $categories);
            if ($screenKey !== null) $screen->where('screen_key', $screenKey);
            $notices = $screen->lockForUpdate()->get();
            if ($notices->isNotEmpty()) {
                ErpScreenNotification::query()->whereKey($notices->modelKeys())->update($resolved);
                foreach ($notices as $notice) {
                    $this->afterCommit(new ErpScreenNoticeBroadcast($notice->fill($resolved), 'resolved'));
                }
            }
        }, 3);
    }

    public function notifyTopic(string $topic, string $type, array $data = []): void
    {
        if (isset(ErpTopicBroadcast::PERMISSIONS[$topic])) {
            $this->afterCommit(new ErpTopicBroadcast($topic, $type, $data));
        }
    }

    private function broadcastUsers(Collection $rows, array $payload, string $action): void
    {
        foreach ($rows->pluck('recipient_user_id')->unique()->chunk(90) as $ids) {
            $this->afterCommit(new ErpNotificationBroadcast($ids->values()->all(), $payload, $action));
        }
    }

    private function afterCommit(ShouldBroadcastNow $event): void
    {
        DB::afterCommit(static function () use ($event) {
            $dispatch = static function () use ($event) {
                try {
                    event($event);
                } catch (Throwable $error) {
                    Log::warning('通知实时推送失败，客户端可通过查询同步', [
                        'event' => $event->broadcastAs(), 'exception' => $error::class,
                    ]);
                }
            };
            // HTTP 在响应发出后立即派发，Reverb 不可用时也不让业务请求等待网络超时。
            // 命令行没有 HTTP 结束阶段，直接发送。回滚时两条路径都不会执行。
            if (app()->runningInConsole()) $dispatch();
            else defer($dispatch, always: true);
        });
    }

    private function personal(int $userId, ?string $category = null): Builder
    {
        $query = ErpSystemNotification::query()->where('recipient_user_id', $userId);
        if ($category === 'production') $query->whereIn('category', ['production_block', 'production_pause']);
        elseif ($category && $category !== 'all') $query->where('category', $category);
        return $query;
    }

    public function summary(int $userId, int $limit = 10): array
    {
        $base = $this->personal($userId);
        $counts = (clone $base)->selectRaw("category, SUM(status = 'unread') as unread")
            ->groupBy('category')->pluck('unread', 'category')->map(fn ($count) => (int) $count);
        $base->latest('notified_at')->latest('id')->limit(max(1, min(100, $limit)));

        return [
            'unread_count' => $counts->sum(),
            'category_counts' => $counts->all(),
            'category_labels' => self::CATEGORY_LABELS,
            'items' => (clone $base)->where('status', 'unread')->get()->toArray(),
            'pending' => $base->whereIn('status', ['unread', 'read'])->get()->toArray(),
        ];
    }

    public function paginate(int $userId, array $filters = []): array
    {
        $query = $this->personal($userId, $filters['category'] ?? null);
        $status = $filters['status'] ?? 'all';
        if ($status === 'pending') $query->whereIn('status', ['unread', 'read']);
        elseif ($status !== 'all') $query->where('status', $status);
        if (filled($filters['event_group_key'] ?? null)) $query->where('event_group_key', $filters['event_group_key']);
        $keyword = trim($filters['keyword'] ?? '');
        if ($keyword !== '') {
            $pattern = '%'.addcslashes($keyword, '\\%_').'%';
            $query->where(fn ($q) => $q->where('title', 'like', $pattern)
                ->orWhere('content', 'like', $pattern)->orWhere('business_no', 'like', $pattern));
        }

        $page = $query->latest('notified_at')->latest('id')->paginate(
            max(1, min(100, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1))
        );
        return [
            'items' => $page->items(), 'total' => $page->total(),
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ];
    }

    public function markRead(int $id, int $userId): ErpSystemNotification
    {
        return DB::transaction(function () use ($id, $userId) {
            $notice = $this->personal($userId)->lockForUpdate()->find($id);
            abort_unless($notice, 403, '只能操作本人的通知');
            if ($notice->status === 'unread') $notice->status = 'read';
            if (!$notice->read_at) $notice->read_at = now();
            if ($notice->isDirty()) $notice->save();
            return $notice;
        });
    }

    public function markAllRead(int $userId, ?string $category = null): int
    {
        return $this->personal($userId, $category)->where('status', 'unread')
            ->update(['status' => 'read', 'read_at' => now()]);
    }

    public function activeScreenNotices(string $screenKey, int $limit = 30): array
    {
        abort_unless(in_array($screenKey, ScreenNoticePayload::SCREENS, true), 404);
        $query = ErpScreenNotification::query()->where('screen_key', $screenKey)
            ->where('status', 'active')->latest('notified_at')->latest('id');
        // 公开屏重连同步完整活跃集合，避免第 31 条仍生效的告警被前端误当成已消警。
        if ($limit > 0) $query->limit($limit);
        return $query->get()->map(fn ($notice) => ScreenNoticePayload::forDisplay($notice))->all();
    }
}
