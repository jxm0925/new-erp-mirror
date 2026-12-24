<?php

namespace App\Services\Erp\Manufacturing;

use App\Events\AssemblyDisplayChanged;
use App\Models\Erp\MfgWorkOrder;
use App\Services\Erp\Notification\ErpNotificationService;
use App\Services\Erp\Sales\SalesOrderProgressQueryService;

final class WorkOrderNotificationService
{
    private const SCREEN = 'assembly-display';
    private const CATEGORIES = ['production_block', 'production_pause'];

    public function __construct(private readonly ErpNotificationService $notifications) {}

    /** 工单事务内同步两份独立记录，广播由通知服务延至最外层事务提交后发送。 */
    public function syncWorkOrderAlert(MfgWorkOrder $wo, ?object $actor = null): void
    {
        // 和订单进度使用同一套判断，避免已结束工单因保留了历史原因再次出现告警。
        $alert = SalesOrderProgressQueryService::productionBlock($wo);
        $id = (int) $wo->id;
        $salesOrderId = $wo->sales_order_id ? (int) $wo->sales_order_id : null;
        if (!$alert) {
            $this->notifications->resolveByBusiness('work_order', $id, self::CATEGORIES, self::SCREEN);
        } else {
            $blocked = $alert['type'] === 'blocked';
            $category = $blocked ? 'production_block' : 'production_pause';
            $this->notifications->resolveByBusiness('work_order', $id, [$blocked ? 'production_pause' : 'production_block'], self::SCREEN);

            $product = $wo->product_name ?: ($wo->item_name ?: '工单');
            $prefix = $blocked ? '生产阻断告警 · ' : '工单暂停提醒 · ';
            $suffix = $blocked ? '停在计划' : '';
            $common = [
                'business_type' => 'work_order',
                'business_id' => $id,
                'category' => $category,
                'level' => $blocked ? 'danger' : 'warning',
                'title' => $prefix.mb_substr($product, 0, 200 - mb_strlen($prefix.$suffix)).$suffix,
                'content' => $alert['reason'],
            ];
            $businessNo = trim(implode(' / ', array_filter([$wo->sales_order_no, $wo->work_order_no])));
            $notified = $this->notifications->notifyByPermissions(['production.work_order.edit'], $common + [
                'event_group_key' => $category.':work_order:'.$id,
                'business_no' => mb_substr($businessNo, 0, 120),
                'target_route' => '/production/work-orders/'.$id,
                'action_label' => $blocked ? '去工单处理' : '去工单查看',
            ], [
                $wo->owner_legacy_id,
                $salesOrderId ? $wo->salesOrder()->value('sales_user_legacy_id') : null,
                $actor->legacy_id ?? null,
            ]);

            // 公开端只传生产字段，文本（含语音）由 publishScreenAlert 在落库前统一脱敏。
            $badge = $blocked ? '生产受阻' : '工单暂停';
            $source = $wo->sales_order_no ? "订单 {$wo->sales_order_no} " : '备货单 ';
            $screenNotice = $this->notifications->publishScreenAlert(self::SCREEN, $common + [
                'badge_label' => $badge,
                'sales_order_no' => $wo->sales_order_no,
                'work_order_no' => $wo->work_order_no,
                'product_name' => $product,
                'speech_text' => "{$badge}提醒，{$source}{$product}{$suffix}，{$alert['reason']}",
            ]);
            if (!$screenNotice && $notified->isEmpty()) return;
            if ($blocked && $screenNotice) {
                // 计划单不经过下达事件，已有总装列表订阅也要能感知它进入可见范围。
                AssemblyDisplayChanged::afterCommit("work-order-blocked:{$id}:{$wo->business_version}",
                    'work_order.blocked', [$id], $salesOrderId);
            }
        }
        $this->notifications->notifyTopic('production-work-orders', 'work_order.alert.changed', [
            'work_order_id' => $id, 'sales_order_id' => $salesOrderId,
        ]);
    }
}
