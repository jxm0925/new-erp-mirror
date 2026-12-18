<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class AiChatAttachmentAdminService
{
    public function __construct(
        private readonly AiStorageQuotaService $quota,
        private readonly AiChatAttachmentStorageService $storage,
        private readonly AiToolAccess $access,
    ) {}

    private function messages(int $uid, ?int $days = null): Builder
    {
        // 不加载正文、模型推理、工具轨迹及卡片。消息 ID 和数组原下标共同定位，清理后不重排下标。
        return AiMessage::query()->from('erp_ai_messages as m')
            ->join('erp_ai_sessions as s', 's.id', '=', 'm.session_id')
            ->whereNull('s.deleted_at')->where('s.user_legacy_id', $uid)->whereNotNull('m.attachments_json')
            ->when($days, fn ($q) => $q->where('m.created_at', '<', now()->subDays($days)))
            ->select(['m.id', 'm.session_id', 'm.attachments_json', 'm.created_at', 's.title as session_title']);
    }

    public function listing(object $actor, int $uid, array $filters): array
    {
        $this->quota->assertManaged($actor, $uid);
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 10);
        $offset = ($page - 1) * $perPage;
        $keyword = trim($filters['keyword'] ?? '');
        $kind = $filters['kind'] ?? '';
        $days = isset($filters['older_than_days']) ? (int) $filters['older_than_days'] : null;
        $items = [];
        $total = 0;
        // 自动标题可能直接取自含报价的首问。必须先过滤，再做文件名、标题检索和计数。
        $messages = $this->messages($uid, $days);
        if (!$this->access->canAnalyzeCost($actor)) $messages->whereIn('s.security_level', ['L1', 'L2']);
        foreach ($messages->lazyByIdDesc(200, 'm.id', 'id') as $message) {
            foreach ($message->attachments_json as $index => $file) {
                if (!$this->storage->activeKey($file, $uid)) continue;
                $type = in_array($file['kind'] ?? '', ['image', 'archive'], true) ? $file['kind'] : 'document';
                if ($kind !== '' && $kind !== $type) continue;
                if ($keyword !== '' && mb_stripos($file['name'], $keyword) === false
                    && mb_stripos((string) $message->session_title, $keyword) === false) continue;
                if ($total++ < $offset || count($items) >= $perPage) continue;
                // 管理者只能查看以下字段。绝不直接返回消息、原始附件 JSON 或本人预览结果。
                $items[] = [
                    'message_id' => $message->id, 'attachment_index' => $index,
                    'session_id' => $message->session_id, 'session_title' => $message->session_title,
                    'name' => $file['name'], 'type' => $file['type'], 'kind' => $type,
                    'size_bytes' => (int) $file['size'], 'created_at' => $message->created_at?->toIso8601String(),
                ];
            }
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage,
            'summary' => $this->quota->summaryForUser($uid)];
    }

    public function deleteItem(object $actor, int $messageId, int $index): array
    {
        $uid = (int) DB::table('erp_ai_messages as m')->join('erp_ai_sessions as s', 's.id', '=', 'm.session_id')
            ->when(!$this->access->canAnalyzeCost($actor), fn ($q) => $q->whereIn('s.security_level', ['L1', 'L2']))
            ->whereNull('s.deleted_at')->where('m.id', $messageId)->value('s.user_legacy_id');
        abort_unless($uid, 404, '对话附件不存在。');
        return $this->clean($actor, $uid, null, $messageId, $index);
    }

    public function purge(object $actor, int $uid, ?int $days): array
    {
        abort_unless(in_array($days, [null, 30, 90], true), 422, '请选择有效的清理期限。');
        return $this->clean($actor, $uid, $days);
    }

    private function clean(object $actor, int $uid, ?int $days, ?int $messageId = null, ?int $index = null): array
    {
        $this->quota->assertManaged($actor, $uid);
        $result = DB::transaction(function () use ($actor, $uid, $days, $messageId, $index) {
            $this->quota->lockOwner($uid, 403);
            $this->quota->assertManaged($actor, $uid);
            $query = $this->messages($uid, $days)->when($messageId, fn ($q) => $q->where('m.id', $messageId));
            $cost = $this->access->canAnalyzeCost($actor);
            if (!$cost) $query->whereIn('s.security_level', ['L1', 'L2']);
            $result = $this->remove($query, $uid, $index);
            abort_if($messageId && !$result['deleted_files'], 404, '对话附件不存在或已清理。');
            // 用户前缀下还可能有不可见的 L3 原件，批量清理不能绕开会话过滤。
            if ($messageId === null && $days === null && ($cost || !DB::table('erp_ai_sessions')
                ->where('user_legacy_id', $uid)->where('security_level', 'L3')->whereNull('deleted_at')->exists())) {
                $this->storage->purgeRemainder($uid);
            }
            return $result;
        });
        Log::info('员工对话附件清理', ['actor' => $actor->legacy_id, 'owner' => $uid, 'message_id' => $messageId,
            'attachment_index' => $index, 'older_than_days' => $days] + $result);
        return $result;
    }

    /** 仅供本人删除会话调用，外层已持有会话锁、员工行锁并校验归属。 */
    public function deleteForSession(int $uid, int $sessionId): void
    {
        $this->remove($this->messages($uid)->where('m.session_id', $sessionId), $uid);
    }

    private function remove(Builder $query, int $uid, ?int $onlyIndex = null): array
    {
        $count = $bytes = 0;
        $at = now()->toIso8601String();
        // 按批锁定所有分支。OSS 全部成功后才提交数据库；中途失败则整笔回滚，重试允许对象已不存在。
        $query->lockForUpdate()->chunkById(100, function ($messages) use ($uid, $onlyIndex, $at, &$count, &$bytes) {
            $keys = $updates = [];
            foreach ($messages as $message) {
                $files = $message->attachments_json;
                foreach ($files as $i => $file) {
                    if ($onlyIndex !== null && $onlyIndex !== $i) continue;
                    $key = $this->storage->activeKey($file, $uid);
                    if (!$key) continue;
                    $keys[] = $key;
                    $bytes += (int) $file['size'];
                    ++$count;
                    unset($files[$i]['preview_url']);
                    $files[$i]['oss_key'] = null;
                    $files[$i]['oss_deleted'] = true;
                    $files[$i]['oss_deleted_at'] = $at;
                    $updates[$message->id] = $files;
                }
            }
            $this->storage->deleteObjects($keys, $uid);
            foreach ($updates as $id => $files) {
                AiMessage::query()->whereKey($id)->update(['attachments_json' => json_encode($files,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            }
        }, 'm.id', 'id');
        return ['deleted_files' => $count, 'freed_bytes' => $bytes];
    }
}
