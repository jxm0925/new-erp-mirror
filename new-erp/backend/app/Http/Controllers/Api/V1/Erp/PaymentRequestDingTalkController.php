<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\DingTalk\DingTalkClient;
use App\Services\Erp\DingTalk\DingTalkConfigService;
use App\Services\Erp\DingTalk\PaymentRequestDingTalkSyncService;
use App\Services\Erp\PaymentRequestAccess;
use Illuminate\Http\Request;

final class PaymentRequestDingTalkController extends Controller
{
    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly DingTalkConfigService $config,
        private readonly PaymentRequestDingTalkSyncService $payments,
    ) {}

    public function config(Request $request): array
    {
        $this->access->authorize($request, 'dingtalk_sync');

        return ['data' => $this->config->paymentSyncConfig()];
    }

    public function templates(Request $request, DingTalkClient $client): array
    {
        $this->access->authorize($request, 'dingtalk_sync');
        $data = $request->validate([
            'keyword' => 'nullable|string|max:128',
            'refresh' => 'sometimes|in:0,1,true,false',
        ]);
        $items = $client->listApprovalTemplates($request->boolean('refresh'));
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword !== '') {
            $items = array_values(array_filter($items, static fn ($item) => mb_stripos($item['name'], $keyword) !== false
                || mb_stripos($item['process_code'], $keyword) !== false));
        }

        return ['data' => ['items' => $items]];
    }

    public function updateConfig(Request $request): array
    {
        $operator = $this->access->authorize($request, 'dingtalk_sync');

        return ['message' => '钉钉报销同步配置已保存。', 'data' => $this->config->savePaymentSyncConfig($request->all(), $operator)];
    }

    public function sync(Request $request): array
    {
        $operator = $this->access->authorize($request, 'dingtalk_sync');
        $result = $this->payments->sync($request->all(), $operator);

        return ['message' => $result['message'], 'data' => $result];
    }
}
