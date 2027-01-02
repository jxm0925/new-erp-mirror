<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Attendance\AttendanceAccessService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\CrmAnalysisProvider;
use App\Services\Erp\SystemSettingService;
use App\Services\Erp\ThirdPartyServiceConfigService;
use Illuminate\Http\Request;

class ThirdPartyServiceController extends Controller
{
    public function catalog(Request $request, ThirdPartyServiceConfigService $service): array
    {
        $actor = $request->attributes->get('erp_user');
        abort_unless($actor, 401);
        $auth = app(AuthContextService::class);
        $codes = $auth->permissionCodes($actor);
        $super = $auth->isSuperAdmin($actor);
        [$finance] = SystemSettingService::financeRulesAccess($codes, $super);
        [$inventory] = SystemSettingService::inventorySettingsAccess($codes, $super);
        [$crm] = SystemSettingService::crmRulesAccess($codes, $super);
        [$sales] = SystemSettingService::salesRulesAccess($codes, $super);
        [$aftersales] = SystemSettingService::aftersalesRulesAccess($codes, $super);
        $all = $super || array_intersect(['system.third_party_service.view', 'system.third_party_service.manage'], $codes);
        $calendar = $all || in_array('attendance.view', $codes, true);
        abort_unless($calendar || $finance || $inventory || $crm || $sales || $aftersales, 403, '没有查看服务目录的权限。');
        $items = array_filter($service->catalog(), static fn ($item) => $all
            || ($calendar && $item['code'] === 'attendance_calendar')
            || ($finance && $item['code'] === 'finance_rules')
            || ($crm && $item['code'] === 'crm_rules')
            || ($sales && $item['code'] === 'sales_rules')
            || ($aftersales && $item['code'] === 'aftersales_rules')
            || ($inventory && $item['code'] === 'inventory'));
        foreach ($items as $index => $item) {
            if ($item['code'] === 'attendance_calendar') {
                $items[$index]['can_manage'] = app(AttendanceAccessService::class)->canManageCalendarSettings($actor);
            }
        }

        return ['data' => array_values($items)];
    }

    public function showAliyunOss(Request $request, ThirdPartyServiceConfigService $service)
    {
        $this->authorizeActor($request, ['system.third_party_service.view', 'system.third_party_service.manage']);

        return response()->json(['data' => $service->getAliyunOssConfig()]);
    }

    public function saveAliyunOss(Request $request, ThirdPartyServiceConfigService $service)
    {
        $actor = $this->authorizeActor($request, ['system.third_party_service.manage']);
        $saved = $service->saveAliyunOss($request->all(), $actor);

        return response()->json([
            'message' => '阿里云 OSS 配置已保存。',
            'data' => $saved,
        ]);
    }

    public function rotateAliyunOssSecret(Request $request, ThirdPartyServiceConfigService $service)
    {
        $actor = $this->authorizeActor($request, ['system.third_party_service.manage']);
        $result = $service->rotateAliyunOssSecret($request->all(), $actor);

        return response()->json([
            'message' => '访问密钥已加密更新。',
            'data' => $result['service'],
            'check' => $result['check'],
        ]);
    }

    public function checkAliyunOssConnection(Request $request, ThirdPartyServiceConfigService $service)
    {
        $actor = $this->authorizeActor($request, ['system.third_party_service.manage']);
        $result = $service->checkAliyunOssConnection($request->all(), $actor);

        return response()->json([
            'message' => $result['check']['message'],
            'ok' => $result['check']['ok'],
            'check' => $result['check'],
            'data' => $result['service'],
        ]);
    }

    public function decryptAliyunOssSecret(Request $request, ThirdPartyServiceConfigService $service)
    {
        $this->authorizeActor($request, ['system.third_party_service.view', 'system.third_party_service.manage']);

        return response()->json([
            'message' => '密钥解密成功。',
            'data' => $service->decryptAliyunOssSecret($request->all()),
        ]);
    }

    public function showAi(Request $request, CrmAnalysisProvider $provider)
    {
        $this->authorizeActor($request, ['system.third_party_service.view','system.third_party_service.manage']);
        return ['data' => $provider->settings()];
    }

    public function saveAi(Request $request, CrmAnalysisProvider $provider)
    {
        $actor = $this->authorizeActor($request, ['system.third_party_service.manage']);
        return ['data' => $provider->save($request->all(), $actor)];
    }

    public function checkAi(Request $request, CrmAnalysisProvider $provider)
    {
        $this->authorizeActor($request, ['system.third_party_service.manage']);
        $result = $provider->check($request->only(['service_code','provider','base_url','api_key','model','version']));
        $message = match ($result['vision_support']) {
            'supported' => '连接成功，该模型支持识图。',
            'unsupported' => '连接成功，该模型仅支持文本。',
            default => '连接成功，识图能力暂未确认，请稍后重试。',
        };
        return $result + ['message' => $message, 'data' => $provider->settings()];
    }

    public function listAiModels(Request $request, CrmAnalysisProvider $provider)
    {
        $this->authorizeActor($request, ['system.third_party_service.manage']);
        return ['data' => $provider->models($request->only(['service_code','provider','base_url','api_key','version','models']))];
    }

    public function setDefaultAi(Request $request, string $serviceCode, CrmAnalysisProvider $provider)
    {
        $actor = $this->authorizeActor($request, ['system.third_party_service.manage']);
        $model = $request->input('model');

        return [
            'message' => '已切换为当前默认 AI 厂商。',
            'data' => $provider->setDefault($serviceCode, is_string($model) ? $model : null, $actor),
        ];
    }

    public function deleteAi(Request $request, string $serviceCode, CrmAnalysisProvider $provider)
    {
        $this->authorizeActor($request, ['system.third_party_service.manage']);

        return [
            'message' => '已删除该 AI 厂商配置。',
            'data' => $provider->delete($serviceCode),
        ];
    }

    public function decryptAiSecret(Request $request, CrmAnalysisProvider $provider)
    {
        $this->authorizeActor($request, ['system.third_party_service.view', 'system.third_party_service.manage']);

        return response()->json([
            'message' => '密钥解密成功。',
            'data' => $provider->decryptSecret($request->all()),
        ]);
    }

    private function authorizeActor(Request $request, array $required): object
    {
        $auth = app(AuthContextService::class);
        $user = $request->attributes->get('erp_user') ?: $auth->currentUser($request);
        abort_unless($user, 401, '请先登录 ERP。');
        $permissions = $auth->permissionCodes($user);
        $super = $auth->isSuperAdmin($user);
        abort_unless($super || array_intersect($required, $permissions), 403, '没有执行第三方服务配置操作的权限。');

        return $user;
    }
}
