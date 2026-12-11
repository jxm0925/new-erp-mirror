<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\CrmAnalysisProvider;
use App\Services\Erp\ThirdPartySecretVaultService;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 仅从受管理的第三方配置取地址和凭据，聊天请求不能自行指定出口或密钥。 */
final class AiGatewayService
{
    public function __construct(private readonly ThirdPartySecretVaultService $vault) {}

    public function runtimeStatus(): array
    {
        $services = $this->availableServices();
        $models = [];
        foreach ($services as $service) {
            foreach ($service['models'] as $model) {
                $models[] = ['service_code' => $service['service_code'], 'provider' => $service['provider'],
                    'label' => $service['name'].' · '.$model, 'model_name' => $model];
            }
        }
        $first = $services[0] ?? null;
        return ['configured' => $first !== null, 'service_code' => $first['service_code'] ?? null,
            'model_name' => $first['model'] ?? null, 'models' => $models,
            'providers' => array_map(fn ($service) => [
                'service_code' => $service['service_code'], 'provider' => $service['provider'],
                'name' => $service['name'], 'default_model' => $service['model'], 'models' => $service['models'],
            ], $services)];
    }

    private function availableServices(): array
    {
        $services = [];
        foreach (DB::table('erp_third_party_services')->where('category', 'ai')->where('enabled', 1)->orderBy('id')->get() as $row) {
            if (empty($row->encrypted_credentials)) continue;
            try {
                $config = json_decode((string) $row->config_json, true, 32, JSON_THROW_ON_ERROR);
                $key = $this->vault->unpack($row->encrypted_credentials, 'api_key')['runtime']['api_key'] ?? '';
            } catch (Throwable) {
                // 解密/配置异常不能把加密包或原始异常返回工作台；继续寻找下一项可用配置。
                continue;
            }
            if (!is_array($config) || !is_string($key) || trim($key) === '') continue;
            $provider = (string) ($config['provider'] ?? 'deepseek');
            $preset = collect(CrmAnalysisProvider::PROVIDER_PRESETS)->firstWhere('code', $provider);
            $base = $provider === 'deepseek' ? 'https://api.deepseek.com' : rtrim(trim((string) ($config['base_url'] ?? $preset['base_url'] ?? '')), '/');
            $url = parse_url($base);
            if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) continue;
            $model = trim((string) ($config['model'] ?? ''));
            if ($model === '' || mb_strlen($model) > 120) continue;
            $models = array_values(array_unique(array_filter(array_merge([$model], (array) ($config['models'] ?? [])),
                fn ($value) => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 120)));
            $services[] = ['service_code' => (string) $row->service_code, 'provider' => $provider,
                'name' => (string) $row->provider_name, 'model' => $model, 'models' => $models, 'base_url' => $base,
                'api_key' => trim($key), 'priority' => !empty($config['is_default']) ? 0 : ($provider === 'deepseek' ? 1 : 2)];
        }
        usort($services, fn ($a, $b) => $a['priority'] <=> $b['priority']);
        return $services;
    }

    public function streamChat(array $messages, array $options, callable $onEvent): array
    {
        abort_unless(extension_loaded('curl'), 503, '当前服务器尚未启用模型连接组件。');
        $services = $this->availableServices();
        $code = trim((string) ($options['service_code'] ?? ''));
        $service = $code === '' ? ($services[0] ?? null) : collect($services)->firstWhere('service_code', $code);
        abort_unless($service, 422, '请先在第三方服务中配置并启用可用的 AI 模型。');
        $model = trim((string) ($options['model_override'] ?? '')) ?: $service['model'];
        abort_unless(in_array($model, $service['models'], true), 422, '所选模型不在该厂商已配置的模型列表中。');
        $tools = $options['tools'] ?? [];
        // 沿用现有 CRM 的非思考工具调用方式，兼容旧 reasoner 不接受 tools 的部署。
        // 一轮的工具消息只保存在内存，严格带回 assistant.tool_calls 和 tool_call_id。
        $hasToolHistory = (bool) array_filter($messages, fn ($message) => ($message['role'] ?? '') === 'tool');
        if ($service['provider'] === 'deepseek' && $model === 'deepseek-reasoner' && ($tools || $hasToolHistory)) $model = 'deepseek-chat';
        $payload = ['model' => $model, 'messages' => $messages, 'stream' => true, 'max_tokens' => 4096];
        if ($model !== 'deepseek-reasoner') $payload['temperature'] = max(0, min(2, (float) ($options['temperature'] ?? 0.3)));
        if ($tools) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }
        if ($service['provider'] === 'deepseek' && ($tools || $hasToolHistory)) $payload['thinking'] = ['type' => 'disabled'];
        if (in_array($service['provider'], ['deepseek', 'openai'], true)) {
            $payload['stream_options'] = ['include_usage' => true];
        }
        $result = $this->request($service, $payload, $onEvent);
        // 只重试已明确拒绝参数、且未输出任何内容的请求，避免把已输出半段答案重复发给用户。
        if (isset($payload['stream_options']) && in_array($result['http_status'], [400, 422], true)
            && !$result['stopped'] && $result['content'] === '' && $result['reasoning_content'] === '' && !$result['tool_calls']) {
            unset($payload['stream_options']);
            $result = $this->request($service, $payload, $onEvent);
        }
        return $result + ['service_code' => $service['service_code'], 'model_name' => $model];
    }

    private function request(array $service, array $payload, callable $onEvent): array
    {
        $result = ['content' => '', 'reasoning_content' => '', 'tool_calls' => [], 'prompt_tokens' => 0,
            'completion_tokens' => 0, 'stopped' => false, 'failed' => false, 'error_code' => null, 'error_message' => null];
        $buffer = '';
        $dataLines = [];
        $calls = [];
        $done = false;
        $finished = false;
        $invalid = false;
        $lastPing = microtime(true);
        $started = microtime(true);
        $dispatch = function () use (&$dataLines, &$result, &$calls, &$done, &$finished, &$invalid, $onEvent): void {
            if (!$dataLines) return;
            $data = implode("\n", $dataLines);
            $dataLines = [];
            if ($data === '[DONE]') { $done = true; return; }
            try { $frame = json_decode($data, true, 64, JSON_THROW_ON_ERROR); }
            catch (Throwable) { $invalid = true; return; }
            if (!is_array($frame) || isset($frame['error'])) { $invalid = true; return; }
            foreach (['prompt_tokens', 'completion_tokens'] as $field) {
                if (isset($frame['usage'][$field])) $result[$field] = min(1000000000, max(0, (int) $frame['usage'][$field]));
            }
            $choice = $frame['choices'][0] ?? [];
            if (($choice['finish_reason'] ?? null) !== null) $finished = true;
            $delta = $choice['delta'] ?? [];
            if (!is_array($delta) || (isset($delta['tool_calls']) && !is_array($delta['tool_calls']))) { $invalid = true; return; }
            foreach (['reasoning_content' => 'reasoning', 'content' => 'delta'] as $field => $event) {
                if (!is_string($delta[$field] ?? null) || $delta[$field] === '') continue;
                if (strlen($result[$field]) + strlen($delta[$field]) > 262144) { $invalid = true; return; }
                $result[$field] .= $delta[$field];
                $onEvent($event, ['text' => $delta[$field]]);
            }
            foreach ($delta['tool_calls'] ?? [] as $call) {
                $index = $call['index'] ?? null;
                if (!is_int($index) || $index < 0 || $index > 15) { $invalid = true; return; }
                $calls[$index] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                // id、名称和参数均可能跨 SSE 帧拆分，不能把后续帧覆盖到首次片段上。
                if (isset($call['id']) && is_string($call['id'])) $calls[$index]['id'] .= $call['id'];
                foreach (['name', 'arguments'] as $field) {
                    if (isset($call['function'][$field]) && is_string($call['function'][$field])) $calls[$index]['function'][$field] .= $call['function'][$field];
                }
                if (strlen($calls[$index]['function']['arguments']) > 16384 || strlen($calls[$index]['function']['name']) > 128
                    || strlen($calls[$index]['id']) > 256) $invalid = true;
            }
        };
        $ch = curl_init($service['base_url'].'/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$service['api_key'], 'Content-Type: application/json', 'Accept: text/event-stream'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function () use (&$result, &$lastPing, $onEvent): int {
                // 心跳触发下游实际写出，PHP 才能感知浏览器已关闭连接；停止后仍允许保存已生成内容。
                if (microtime(true) - $lastPing >= 10) {
                    $onEvent('ping', []);
                    $lastPing = microtime(true);
                }
                if (connection_aborted()) { $result['stopped'] = true; return 1; }
                return 0;
            },
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$buffer, &$dataLines, &$invalid, &$result, &$done, $dispatch): int {
                if (connection_aborted()) { $result['stopped'] = true; return 0; }
                // 厂商错误正文可能回显输入或凭据，只读取 HTTP 状态，不对外转发或记录原文。
                if ((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) >= 300) return strlen($chunk);
                $buffer .= $chunk;
                if (strlen($buffer) > 1048576) return 0;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $pos), "\r");
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '') $dispatch();
                    elseif (str_starts_with($line, 'data:')) {
                        $dataLines[] = ltrim(substr($line, 5), ' ');
                        if (strlen(implode('', $dataLines)) > 1048576) $invalid = true;
                    }
                    if ($invalid || connection_aborted()) {
                        if (connection_aborted()) $result['stopped'] = true;
                        return 0;
                    }
                    if ($done) return 0;
                }
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (!$result['stopped'] && $http >= 200 && $http < 300) {
                if (str_starts_with($buffer, 'data:')) $dataLines[] = trim(substr($buffer, 5));
                $dispatch();
            }
            if (!$result['stopped'] && (($ok === false && !$done) || $http < 200 || $http >= 300 || $invalid || (!$done && !$finished))) {
                $result['failed'] = true;
                $result['error_code'] = $http >= 300 ? 'provider_http_'.$http : 'provider_stream_error';
                $result['error_message'] = $http >= 300 ? '模型服务暂不可用（HTTP '.$http.'），请检查配置、余额或稍后重试。' : '模型连接中断或返回格式异常，已保留收到的内容。';
            }
        } finally {
            curl_close($ch);
        }
        ksort($calls);
        $result['tool_calls'] = array_values($calls);
        $result['http_status'] = $http;
        $result['latency_ms'] = (int) round((microtime(true) - $started) * 1000);
        return $result;
    }
}
