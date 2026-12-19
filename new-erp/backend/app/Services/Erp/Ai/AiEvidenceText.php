<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

/** 个人习惯及销售画像共用的非 L3 文本边界。先检查整段，再截取，避免截断认证头后留下凭据。 */
final class AiEvidenceText
{
    private const CONTACT = '~(?:https?://|www\.)\S+|[\w.+-]+@[\w.-]+\.\w+|(?:\+?\d[\s()-]*){7,}[xX]?|(?:微信号?|QQ|联系人|收货人|详细地址)\s*[:：=]\s*[^，,；;\s]+~iu';

    public static function excerpt(string $text, int $limit): string
    {
        if ($limit < 1 || self::sensitive($text)) return '';
        $masked = preg_replace(self::CONTACT, '[已隐藏]', $text);
        $plain = trim(preg_replace('/[\p{C}\s]+/u', ' ', $masked ?? '') ?? '');

        return mb_substr($plain, 0, $limit);
    }

    public static function unsafe(string $text): bool
    {
        return self::sensitive($text) || preg_match(self::CONTACT, $text) !== 0
            || preg_match('/\[已隐藏\]|[\p{C}\p{Zl}\p{Zp}]/u', $text) !== 0;
    }

    private static function sensitive(string $text): bool
    {
        $output = app(AiToolOutput::class);
        $plain = "正文\n".$text;
        return $output->containsSecret($text) || $output->sanitizeSecretsOnly($plain) !== $plain
            || $output->sanitize($plain) !== $plain
            || preg_match('/L3|底价|进价|净利|采购单价|采购总价|秘钥|验证码|私钥|凭据|凭证码|AKIA[A-Z0-9]{16}|[A-Za-z0-9_+-]{32,}/iu', $text) !== 0;
    }
}
