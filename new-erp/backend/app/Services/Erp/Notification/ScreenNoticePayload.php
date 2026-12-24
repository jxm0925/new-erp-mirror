<?php

namespace App\Services\Erp\Notification;

use App\Models\Erp\ErpScreenNotification;
use App\Services\Erp\Manufacturing\WorkshopOrderChangeDisplay;
use Illuminate\Support\Arr;

/** 公开告警的入库和读取共用白名单，禁止透传业务快照、员工通知或任意扩展字段。 */
final class ScreenNoticePayload
{
    public const SCREENS = ['assembly-display'];

    private const PRODUCTION = [
        'production_block' => ['danger', '生产受阻'],
        'production_pause' => ['warning', '工单暂停'],
    ];

    public static function safeText(?string $text): ?string
    {
        if ($text === null) return null;
        // 备注和原因允许人工输入。疑似交易内容整段隐藏，避免只去掉标签后残留数字或语音泄露。
        $compact = preg_replace('/[\s\p{Cf}]+/u', '', $text);
        if ($compact === null || WorkshopOrderChangeDisplay::safeText($compact) !== $compact
            || preg_match('/应收|应付|利润|毛利|成本|货款|款项|尾款|预付|预收|收款|回款|支付|押金|订金|返利|佣金|结算|账期|总价|售价|底价|含运|包邮|税额|税金|不含税|未税|优惠|折让|折后|人民币|美元|欧元|\p{Sc}|[0-9０-９一二三四五六七八九十百千万亿零]+(?:元|块钱|折(?!弯|边))/u', $compact) !== 0
            || preg_match('/price|discount|taxrate|freight|carrierfee|payment|deposit|receivable|profit|commission|amount|currency|margin|money|cny|rmb|usd/iu', str_replace('_', '', $compact)) !== 0) {
            return null;
        }
        return $text;
    }

    public static function fields(string $screenKey, array $payload): array
    {
        $category = $payload['category'] ?? '';
        $id = (int) ($payload['business_id'] ?? 0);
        abort_unless(in_array($screenKey, self::SCREENS, true) && isset(self::PRODUCTION[$category])
            && ($payload['business_type'] ?? null) === 'work_order' && $id > 0, 422);
        [$level, $badge] = self::PRODUCTION[$category];
        $speech = self::safeText($payload['speech_text'] ?? null);
        $product = self::safeText($payload['product_name'] ?? null);

        return [
            'screen_key' => $screenKey,
            'dedup_key' => "{$screenKey}:{$category}:work_order:{$id}",
            'category' => $category,
            'level' => $level,
            'badge_label' => $badge,
            'business_type' => 'work_order',
            'business_id' => $id,
            'title' => mb_substr(self::safeText($payload['title'] ?? null) ?: $badge, 0, 200),
            'content' => self::safeText($payload['content'] ?? null) ?? '请联系生产负责人查看原因',
            'speech_text' => mb_substr($speech ?: $badge.'提醒，请联系生产负责人', 0, 300),
            'sales_order_no' => self::safeText($payload['sales_order_no'] ?? null),
            'work_order_no' => self::safeText($payload['work_order_no'] ?? null),
            'product_name' => $product === null ? null : mb_substr($product, 0, 200),
        ];
    }

    public static function forDisplay(ErpScreenNotification $notice): array
    {
        $fields = self::fields($notice->screen_key, $notice->getAttributes());
        if ($notice->status === 'resolved') {
            return Arr::only($fields, ['screen_key', 'dedup_key', 'business_type', 'business_id', 'category'])
                + ['resolved_at' => $notice->resolved_at?->toISOString()];
        }
        return $fields + [
            'id' => $notice->id,
            'status' => 'active',
            'notified_at' => $notice->notified_at->toISOString(),
        ];
    }
}
