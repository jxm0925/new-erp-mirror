<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\Ai\{AiGatewayService, AiImageEncoder, AiModelAccessPolicyService, AiToolOutput};
use Illuminate\Http\UploadedFile;

/** 图片只参与本轮识别，后续对话仅携带通过检查的文字摘要。 */
final class AttendanceAiVisionService
{
    private const MIMES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const SUMMARY_LIMIT = 6000;

    public function __construct(
        private readonly AiImageEncoder $encoder,
        private readonly AiGatewayService $gateway,
        private readonly AiModelAccessPolicyService $policy,
        private readonly AiToolOutput $safety,
    ) {}

    /** @param list<UploadedFile> $images */
    public function prepare(array $images): array
    {
        $prepared = [];
        abort_if(count($images) > 3, 422, '每轮最多上传 3 张图片。');
        foreach ($images as $file) {
            abort_unless($file instanceof UploadedFile && $file->isValid() && $file->getSize() <= 8 * 1024 * 1024,
                422, '请上传不超过 8 MB 的有效图片。');
            $mime = self::MIMES[strtolower($file->getClientOriginalExtension())] ?? null;
            abort_unless($mime, 422, '仅支持 JPG、JPEG、PNG 和 WebP 图片。');
            $prepared[] = $this->encoder->prepare($file->get(), $mime);
        }

        return $prepared;
    }

    /** 仅用于不支持图像输入的主模型。调用方已在同一额度锁内完成图片校验和识图能力检测。 */
    public function recognize(object $actor, array $prepared, string $toolCode, array $main, array $runtime): string
    {
        $code = $main['service_code'];
        abort_unless($runtime['vision_configured'], 422, $runtime['vision_unprobed']
            ? '识图能力尚未检测完成，请稍后重试。' : '没有可用的识图模型，请联系管理员启用支持识图的型号。');
        $target = $this->gateway->resolveVisionService($code, $runtime['providers']) ?? $runtime['default_vision_model'];
        // 接力与主调用分开计费。出站前同时预留主调用次数，接力授权不赋予普通对话权限。
        $this->policy->assertCanInvokeModel($actor, $code, $main['model_name'], requiredCalls: 2);
        $this->policy->assertCanInvokeModel($actor, $target['service_code'], $target['model_name'],
            isVisionRelay: true, requiredCalls: 2);
        $vision = $this->gateway->extractImageContext($prepared, '', [
            'service_code' => $target['service_code'], 'model_name' => $target['model_name'],
            'domain_instructions' => self::domainInstructions($toolCode),
        ]);
        if ($vision['model_name'] !== '') {
            $this->gateway->logAuxiliaryCall($actor, $vision, $toolCode.'.vision', 'L2');
        }
        abort_unless($vision['ok'], 422, $vision['error_message']);
        $summary = trim($vision['text']);
        abort_if($this->safety->containsSecret($summary), 422, '图片识别内容可能含凭据，请遮挡后重新上传。');
        if (mb_strlen($summary) <= self::SUMMARY_LIMIT) return $summary;

        $notice = '…（识别内容过长，后续部分未包含，请分图补充。）';
        return mb_substr($summary, 0, self::SUMMARY_LIMIT - mb_strlen($notice)).$notice;
    }

    /** 两个入口共用识图要点，各自的模型授权、额度和识图审计仍由原链路负责。 */
    public static function domainInstructions(string $toolCode = 'attendance.ai_chat'): string
    {
        $rules = '逐图转录部门值班和补休条款、适用对象、生效日期、工作日和休息日主副值、指定日期人数、节假日和调休例外、'
            .'提前下班分钟、在线截止时间、补休天数与单位、次日上午或记余额、顺延、活动值班及支援、撞期策略、到期与核减规则。'
            .'保留所有例外、否定和未决条件，不遗漏其他条款，不将示例当成规定。';
        $schedule = '逐图完整还原排班表的年月、日期列或日历格子、星期和节假日标记。'
            .'逐日对应主值、副值、活动值班和支援人员姓名，保留空格、跨月标记、活动名称及起止区间。'
            .'群聊按时间顺序区分换班双方、原班次、新班次、请假人及日期，保留未确认或已取消的表述。';
        $instructions = match ($toolCode) {
            'attendance.guide_rule' => $rules,
            'attendance.suggest_schedule' => $schedule,
            'attendance.ai_chat' => '按图片实际内容分别整理考勤事实、规则与排班，混合图分别读，区分规则生效日和排班月份。'
                .'考勤记录需保留部门、姓名、日期、打卡时间与地点、审批类型和时段、异常状态、补休变动及到期日，不自行判断旷工或已核验。'
                .$rules.$schedule,
        };
        return $instructions.'工作日也可安排副值，按图保留。只转录有依据的信息，不可辨认或缺失处明确标注，绝不编造。省略无关个人信息。';
    }
}
