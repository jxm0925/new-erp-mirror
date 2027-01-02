<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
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

    public function templates(Request $request): array
    {
        $this->access->authorize($request, 'dingtalk_sync');

        return ['data' => ['items' => $this->config->approvalTemplates($request->query())]];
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
