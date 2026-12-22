<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\SalesCostVisibilityService;

/** 外部服务和自由文本中还会出现中文指标、认证字段及字符串化 JSON。按完整结构脱敏后才能投影。 */
final class AiToolOutput
{
    private const SENSITIVE = '/成本|利润|毛利|采购价|采购金额|进货价|实际运费|承运费|提成|计酬金额|库存金额|库存价值|cost|profit|margin|commission|purchase.?(?:unit.?)?(?:price|amount)|supplier.?price|carrier.?(?:price|fee)|actual.?freight|inventory.?value|jterp_pat_|bearer\s+|(?:access|refresh|auth|plain).?token|api.?key|password|secret|authorization|token.?hash|(?:^|[^\w])(?:token|cookie)(?:$|[^\w])/iu';

    private const SECRET_ONLY = '/jterp_pat_|bearer\s+|(?:access|refresh|auth|plain).?token|api.?key|password|secret|authorization|token.?hash|(?:^|[^\w])(?:token|cookie)(?:$|[^\w])/iu';

    public function __construct(private readonly SalesCostVisibilityService $costs) {}

    public function sanitize(mixed $data): mixed
    {
        return $this->clean($this->costs->redact($data));
    }

    private function clean(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 32) return '[已隐藏]';
        if (is_string($value)) {
            if (preg_match('/^\s*[\[{]/', $value)) {
                $decoded = json_decode($value, true, 32);
                if (is_array($decoded)) {
                    $clean = $this->clean($this->costs->redact($decoded), $depth + 1);
                    return json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            return preg_match(self::SENSITIVE, $value) ? '[已隐藏]' : $value;
        }
        if (!is_array($value)) return $value;
        if (in_array('L3', [$value['security_level'] ?? null, $value['sensitivity_level'] ?? null], true)) return [];
        // 对“指标名 + 数值”的行整体隐藏，不能只遮住指标名后仍把金额交给模型。
        foreach (['label', 'field', 'field_name', 'semantic_key', 'key', 'metric', 'name', 'title'] as $label) {
            if (is_string($value[$label] ?? null) && preg_match(self::SENSITIVE, $value[$label])) return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) continue;
            $result[$key] = $this->clean($item, $depth + 1);
        }
        return $result;
    }

    /** 用于 Dify 和个人知识库。产品说明中的成本、利润等词需要原样保留。 */
    public function sanitizeSecretsOnly(mixed $data): mixed
    {
        return $this->cleanSecrets($data);
    }

    /** 仅限已复核权限的内置成本查询。知识库仍逐层拒绝带 L3 标记的对象和文本。 */
    public function sanitizeL3SecretsOnly(mixed $data): mixed
    {
        return $this->cleanSecrets($data, allowL3: true);
    }

    public function isL3(array $value): bool
    {
        return in_array('L3', [$value['security_level'] ?? null, $value['sensitivity_level'] ?? null], true);
    }

    /** 配置名称和特批备注会原样展示。允许“我的密钥”等正常命名，但不能把误粘贴的凭据写入配置和审计。 */
    public static function containsCredentialValue(string $text): bool
    {
        return preg_match('/jterp_pat_[a-f0-9]{40}|(?<![a-z0-9])sk-[a-z0-9_-]{12,}|AIza[a-z0-9_-]{35}|bearer\s+\S{12,}/iu', $text) !== 0;
    }

    /** 持久化前也要识别裸密钥和中文口令，不能因此放宽普通会话对 L3 标记的过滤。 */
    public function containsSecret(string $text): bool
    {
        // Unicode 单词边界不能识别紧接汉字的 sk- 前缀。
        return $this->containsCredential($text, true)
            || preg_match('/(?<![a-z0-9])sk-[a-z0-9_-]{12,}|(?:OSSAccessKeyId|Signature|x-oss-signature)=/iu', $text) !== 0;
    }

    private function containsCredential(string $text, bool $allowL3): bool
    {
        if (preg_match(self::SECRET_ONLY, $text) !== 0) return true;
        // 成本明细的名称或备注可能是手填的中文凭据、下划线拼接的 Token 字段或粘贴的认证头。
        return $allowL3 && preg_match('/token|cookie|credential|passphrase|passwd|(?:^|[^a-z])pwd(?:$|[^a-z])|(?:access|private|signing)[_ -]?key|\bsk-[a-z0-9_-]{12,}|口令|密码|密钥|令牌/iu', $text) !== 0;
    }

    private function cleanSecrets(mixed $value, int $depth = 0, bool $allowL3 = false): mixed
    {
        if ($depth > 32) return '[已隐藏]';
        if (is_string($value)) {
            if (preg_match('/^\s*[\[{]/', $value)) {
                $decoded = json_decode($value, true, 32);
                if (is_array($decoded)) {
                    return json_encode($this->cleanSecrets($decoded, $depth + 1, $allowL3), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            // 文档中粘贴的 L3 标记可能位于代码块或说明段落内，不能仅依靠整段 JSON 解析。
            if (!$allowL3 && preg_match('/(?:security_level|sensitivity_level)["\x27]?\s*[:=]\s*["\x27]?L3\b/iu', $value)) return '[已隐藏]';
            return $this->containsCredential($value, $allowL3) ? '[已隐藏]' : $value;
        }
        if ($allowL3 && is_object($value)) {
            return $this->cleanSecrets($value instanceof \JsonSerializable ? $value->jsonSerialize() : get_object_vars($value), $depth + 1, true);
        }
        if ($value instanceof \stdClass) $value = (array) $value;
        if (!is_array($value)) return $value;
        if (!$allowL3 && $this->isL3($value)) return [];
        // 成对的凭证名和值须整行丢弃，防止仅删掉标签却留下明文值。
        foreach (['label', 'field', 'field_name', 'semantic_key', 'key', 'metric', 'name', 'title'] as $label) {
            if (is_string($value[$label] ?? null) && $this->containsCredential($value[$label], $allowL3)) return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->containsCredential($key, $allowL3)) continue;
            $result[$key] = $this->cleanSecrets($item, $depth + 1, $allowL3);
        }
        return $result;
    }
}
