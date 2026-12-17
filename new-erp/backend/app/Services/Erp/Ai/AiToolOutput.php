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

    public function isL3(array $value): bool
    {
        return in_array('L3', [$value['security_level'] ?? null, $value['sensitivity_level'] ?? null], true);
    }

    private function cleanSecrets(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 32) return '[已隐藏]';
        if (is_string($value)) {
            if (preg_match('/^\s*[\[{]/', $value)) {
                $decoded = json_decode($value, true, 32);
                if (is_array($decoded)) {
                    return json_encode($this->cleanSecrets($decoded, $depth + 1), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            // 文档中粘贴的 L3 标记可能位于代码块或说明段落内，不能仅依靠整段 JSON 解析。
            if (preg_match('/(?:security_level|sensitivity_level)["\x27]?\s*[:=]\s*["\x27]?L3\b/iu', $value)) return '[已隐藏]';
            return preg_match(self::SECRET_ONLY, $value) === 0 ? $value : '[已隐藏]';
        }
        if ($value instanceof \stdClass) $value = (array) $value;
        if (!is_array($value)) return $value;
        if ($this->isL3($value)) return [];
        // 成对的凭证名和值须整行丢弃，防止仅删掉标签却留下明文值。
        foreach (['label', 'field', 'field_name', 'semantic_key', 'key', 'metric', 'name', 'title'] as $label) {
            if (is_string($value[$label] ?? null) && preg_match(self::SECRET_ONLY, $value[$label]) !== 0) return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SECRET_ONLY, $key) !== 0) continue;
            $result[$key] = $this->cleanSecrets($item, $depth + 1);
        }
        return $result;
    }
}
