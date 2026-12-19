<?php

declare(strict_types=1);

namespace App\Services\Erp\Crm;

use Illuminate\Support\Facades\File;
use RuntimeException;

/** 仅保存可展示的标签与聚合统计，原始证据及模型原文不进入快照。所有写入共用服务层的单人锁。 */
final class CrmStaffTagSnapshot
{
    public const SOURCES = [
        'customers' => '客户', 'opportunities' => '商机', 'orders' => '订单商品',
        'followups' => '跟进', 'daily_reports' => '日报', 'ai_sessions' => '工作台提问', 'mcp_calls' => '工具调用',
    ];

    private function path(int $userId): string
    {
        return storage_path("app/private/crm-staff-tag-suggestions/u{$userId}.json");
    }

    public function lastModified(int $userId): int
    {
        $path = $this->path($userId);
        return is_file($path) ? (int) filemtime($path) : 0;
    }

    public function read(int $userId): array
    {
        $path = $this->path($userId);
        if (!is_file($path)) {
            return [
                'user_legacy_id' => $userId, 'generated_at' => null, 'window_days' => 90, 'model_name' => null,
                'source_counts' => array_fill_keys(array_keys(self::SOURCES), 0), 'suggestions' => [], 'dismissed' => [],
            ];
        }
        $snapshot = json_decode(File::get($path), true, 12);
        // 损坏或错放的文件不能作为空档案被覆盖，否则会丢失主管的忽略记录。
        if (($snapshot['user_legacy_id'] ?? null) !== $userId || !is_array($snapshot['suggestions'] ?? null)
            || !array_is_list($snapshot['suggestions']) || count($snapshot['suggestions']) > 15
            || !is_array($snapshot['dismissed'] ?? null) || !array_is_list($snapshot['dismissed'])
            || !is_array($snapshot['source_counts'] ?? null) || !is_int($snapshot['window_days'] ?? null)
            || !is_string($snapshot['generated_at'] ?? null)) {
            throw new RuntimeException('销售能力建议快照异常，请检查私有存储。');
        }
        // 显式投影，即使以后内部文件扩充字段也不能将额外内容回显到主管接口。
        $snapshot['source_counts'] = array_intersect_key($snapshot['source_counts'], self::SOURCES);
        $fields = array_flip(['id', 'group', 'tag', 'confidence', 'reason']);
        $snapshot['suggestions'] = array_map(fn ($item) => array_intersect_key($item, $fields), $snapshot['suggestions']);
        return array_intersect_key($snapshot, array_flip([
            'user_legacy_id', 'generated_at', 'window_days', 'model_name', 'source_counts', 'suggestions', 'dismissed',
        ]));
    }

    public function write(int $userId, array $snapshot): void
    {
        $path = $this->path($userId);
        File::ensureDirectoryExists(dirname($path), 0700);
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // 同目录 rename 让并发列表始终读到完整版本。写入失败保留原快照，不先删除目标文件。
        $tmp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $path)) {
                throw new RuntimeException('销售能力建议保存失败。');
            }
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    public static function key(string $group, string $tag): string
    {
        return $group.':'.mb_strtolower(preg_replace('/\s+/u', '', $tag));
    }

    /** 正式档案是唯一采纳依据。saveCapability 事务内回读也使用刚保存的标签，无须联动写文件。 */
    public function pending(array $snapshot, array $tags): array
    {
        $excluded = [];
        foreach ($snapshot['dismissed'] as $key) {
            [$group, $tag] = explode(':', $key, 2);
            $excluded[self::key($group, $tag)] = true;
        }
        foreach (CrmTeamApplicationService::TAG_GROUPS as $group => $_) {
            foreach ($tags[$group] ?? [] as $tag) $excluded[self::key($group, $tag)] = true;
        }
        return array_values(array_filter($snapshot['suggestions'],
            fn ($item) => !isset($excluded[self::key($item['group'], $item['tag'])])));
    }

    public function summary(int $userId, array $tags): array
    {
        try {
            $snapshot = $this->read($userId);
            return [
                'ai_suggestion_count' => count($this->pending($snapshot, $tags)),
                'ai_suggestions_updated_at' => $snapshot['generated_at'],
            ];
        } catch (\Throwable) {
            // 建议文件故障不能阻断正式团队资料查看和能力保存。
            return ['ai_suggestion_count' => 0, 'ai_suggestions_updated_at' => null];
        }
    }
}
