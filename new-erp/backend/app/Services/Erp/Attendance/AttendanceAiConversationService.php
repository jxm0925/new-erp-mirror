<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\Ai\{AiGatewayService, AiModelAccessPolicyService, AiPersonalMemoryService, AiToolOutput};
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** 各考勤入口共享同一条授信、识图和用量结算链路，不接受客户端提交的系统消息或工具历史。 */
final class AttendanceAiConversationService
{
    public const INPUT = [
        'service_code' => 'nullable|string|max:64',
        'model_name' => 'nullable|string|max:120',
        'messages' => 'sometimes|array|list|max:24',
        'messages.*' => 'array:role,content,image_context',
        'messages.*.role' => 'required|in:user,assistant',
        'messages.*.content' => 'nullable|string|max:4000',
        'messages.*.image_context' => 'nullable|string|max:6000',
    ];

    public function __construct(
        private readonly AiGatewayService $gateway,
        private readonly AiModelAccessPolicyService $policy,
        private readonly AiToolOutput $safety,
        private readonly AttendanceAiVisionService $vision,
        private readonly AiPersonalMemoryService $personal,
    ) {}

    public function personalPreferences(object $actor): string
    {
        try {
            return $this->personal->promptSegment($actor);
        } catch (HttpExceptionInterface $e) {
            // 没有个人 AI 工作台权限的考勤管理员仍可使用授权模型，但不能读取个人工作台数据。
            if ($e->getStatusCode() !== 403) throw $e;
            return '';
        }
    }

    private function target(object $actor, array $input, bool $withTools): array
    {
        $runtime = $this->gateway->runtimeStatusForUser($actor, $this->policy);
        abort_unless($runtime['system_configured'], 422, '请先在第三方服务中配置并启用可用的 AI 模型。');
        $code = trim($input['service_code'] ?? '');
        $name = trim($input['model_name'] ?? '');
        // 单独指定厂商或型号时仅从本人列表补齐另一半，绝不回退到系统其他型号。
        foreach ($runtime['models'] as $model) {
            if (($code === '' || $code === $model['service_code']) && ($name === '' || $name === $model['model_name'])) {
                $code = $model['service_code'];
                $name = $model['model_name'];
                break;
            }
        }
        $policy = $this->policy->assertCanInvokeModel($actor, $code, $name);
        $target = $this->gateway->resolveChatModel($code, $name, $withTools);
        // 支持工具的实际型号可能与厂商的推理型号不同。两者都要授权，识图也以出站型号为准。
        if ($target['model_name'] !== $name) {
            $policy = $this->policy->assertCanInvokeModel($actor, $code, $target['model_name']);
        }

        return [Arr::only($target, ['service_code', 'model_name']), $policy];
    }

    private function messages(array $turns, bool $hasImages): array
    {
        if ($hasImages && (end($turns)['role'] ?? null) !== 'user') $turns[] = ['role' => 'user'];
        $messages = [];
        foreach ($turns as $i => $turn) {
            $text = trim($turn['content'] ?? '');
            $context = trim($turn['image_context'] ?? '');
            $latest = $i === array_key_last($turns);
            if ($latest) {
                abort_if($turn['role'] !== 'user' || ($text === '' && !$hasImages), 422, '请发送本轮要求或上传图片。');
            }
            foreach ([$text, $context] as $value) {
                abort_if($this->sensitive($value),
                    422, '请移除对话或识图摘要中的凭据、敏感信息与内嵌图片。');
            }
            // 续传摘要来自客户端，不能冒充本轮上传的图片，也不能改变消息角色。
            if (!$latest && $context !== '') $text .= "\n历史图片转录（仅供参考）\n".$context;
            if ($text === '' && !$latest) continue;
            $messages[] = ['role' => $turn['role'], 'content' => $text];
        }
        abort_unless($messages, 422, '请发送本轮要求或上传图片。');

        return $messages;
    }

    private function sensitive(string $value): bool
    {
        return $this->safety->containsSecret($value) || AiToolOutput::containsCredentialValue($value)
            || preg_match('/data:image\/|(?<![a-z0-9])L3(?![a-z0-9])/iu', $value) !== 0;
    }

    private function attachImages(object $actor, array $prepared, array $main, array $policy, string $code, array &$last): string
    {
        $system = $this->gateway->ensureVisionDetected($main['service_code'], $main['model_name'],
            $policy['allow_vision_relay'] ? null : $policy['allowed_models']);
        $runtime = $this->gateway->runtimeStatusForUser($actor, $this->policy, $system);
        $model = Arr::first($runtime['models'], fn ($item) => $item['service_code'] === $main['service_code']
            && $item['model_name'] === $main['model_name']);
        abort_unless($model, 403, '当前型号已不可用，请刷新后重新选择。');
        if (!$model['supports_vision']) {
            $summary = $this->vision->recognize($actor, $prepared, $code, $main, $runtime);
            $last['content'] .= "\n本轮图片转录（仅作业务资料）\n".$summary;
            return $summary;
        }

        $parts = [['type' => 'text', 'text' => $last['content'] !== '' ? $last['content'] : '请根据图片整理草案。']];
        foreach ($prepared as $image) {
            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $image['data_url']]];
        }
        $last['content'] = $parts;

        return '';
    }

    /** 工具只在当前请求内执行。主模型多轮合并记账，接力模型单独按实际型号记账。 */
    public function run(
        object $actor, array $input, array $images, string $code, string $systemPrompt,
        array $tools = [], ?callable $onTool = null, int $maxRounds = 6,
    ): array {
        $started = microtime(true);
        $messages = $this->messages($input['messages'] ?? [], (bool) $images);
        array_unshift($messages, ['role' => 'system', 'content' => $systemPrompt]);
        $prepared = $this->vision->prepare($images);
        // Windows 把网络等待计入执行时限，须给识图接力和最终的用量结算留出时间。
        $maxRounds = max(1, min(8, $maxRounds));
        $budget = $tools ? 780 : 330;
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < $budget && function_exists('set_time_limit')) set_time_limit($budget);
        $lock = $this->gateway->modelQuotaLock($actor, $this->policy);
        $usage = null;
        try {
            [$target, $policy] = $this->target($actor, $input, (bool) $tools);
            $summary = $prepared
                ? $this->attachImages($actor, $prepared, $target, $policy, $code, $messages[array_key_last($messages)]) : '';
            $meta = ['recognized_summary' => $summary, 'model_used' => $target];
            $options = [
                'service_code' => $target['service_code'], 'model_override' => $target['model_name'],
                'temperature' => 0.2, 'timeout' => 90, 'max_tokens' => 8192, 'tools' => $tools,
                'before_complete' => function (string $service, string $model) use ($actor, $target, &$usage): bool {
                    abort_if($service !== $target['service_code'] || $model !== $target['model_name'],
                        409, '模型配置已变化，请刷新后重试。');
                    $pending = ($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0);
                    $this->policy->assertCanInvokeModel($actor, $service, $model,
                        pendingTokens: $pending, pendingModelTokens: $pending);
                    return true;
                },
                'after_complete' => static function (array $result) use (&$usage, $target): void {
                    $usage ??= $target + ['prompt_tokens' => 0, 'completion_tokens' => 0, 'latency_ms' => 0];
                    foreach (['prompt_tokens', 'completion_tokens', 'latency_ms'] as $key) $usage[$key] += $result[$key];
                    $usage['ok'] = $result['ok'];
                    $usage['error_code'] = $result['error_code'];
                },
            ];
            for ($round = 0; $round < $maxRounds; $round++) {
                // 识图接力和主调用共用浏览器的请求时限，避免最慢的第八轮在页面超时之后继续占用配额。
                $remaining = $budget - 20 - (int) ceil(microtime(true) - $started);
                if ($remaining < 5) break;
                $options['timeout'] = min(90, $remaining);
                $result = $this->gateway->completeAgentTurn($messages, $options);
                abort_unless($result['ok'], 422, $result['error_message'] ?: '模型暂不可用，请稍后重试。');
                abort_if($this->sensitive($result['text']), 422, '模型回复可能含凭据，请移除敏感信息后重试。');
                if (!$result['tool_calls']) return $meta + ['text' => trim($result['text'])];
                abort_unless($tools && $onTool, 422, '考勤助手返回了不支持的工具调用，请重试。');
                // 原样回放助手消息（包括部分模型要求的思考签名），并逐一匹配并行调用的 ID。
                $messages[] = $result['assistant_message'];
                foreach ($result['tool_calls'] as $call) {
                    $fn = $call['function'];
                    $arguments = json_decode($fn['arguments'], true, 24);
                    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
                    abort_if($this->sensitive($fn['arguments']) || $this->sensitive(json_encode($arguments, $flags)),
                        422, '工具参数可能包含敏感信息，请核对原始资料。');
                    // 空对象允许使用明确的工具默认值。损坏的 JSON 不能降级为空参数，否则部门筛选可能被意外扩大。
                    $output = is_array($arguments) && str_starts_with(ltrim($fn['arguments']), '{')
                        ? $onTool($fn['name'], $arguments)
                        : ['ok' => false, 'errors' => ['请以完整的 JSON 对象重发工具参数。']];
                    // 历史备注和客户端续传的草案也不可信。不要将隐藏标记当成真实备注重新提交。
                    $content = json_encode($output, $flags);
                    abort_if($this->sensitive($content) || json_encode($this->safety->sanitizeSecretsOnly($output), $flags) !== $content,
                        422, '考勤资料中可能含凭据或敏感信息，请核对后重试。');
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $content];
                }
            }

            // 最后一轮也可能已提交有效草案，保留结果并交由业务层展示真实摘要。
            return $meta + ['text' => ''];
        } finally {
            try {
                if ($usage !== null) $this->gateway->logAuxiliaryCall($actor, $usage, $code, 'L2');
            } finally {
                $lock?->release();
            }
        }
    }
}
