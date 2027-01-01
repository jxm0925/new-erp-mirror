<?php

declare(strict_types=1);

namespace App\Services\Erp\DingTalk;

use Carbon\CarbonImmutable;

final class DingTalkDateTime
{
    public static function parse(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) return null;
        $value = trim((string) $value);
        $timezone = config('app.timezone');
        if (preg_match('/^\d{13}$/D', $value)) {
            $time = CarbonImmutable::createFromTimestampMs($value);
        } else {
            // 公司钉钉 OA 实测将北京时间直接拼上字面 Z（16:02Z 即当日 16:02）。
            // 仅对这种工作流格式去掉 Z，否则会多加八小时甚至跨日。数字偏移仍按真实时区换算。
            if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?(?:\.\d+)?Z$/D', $value, $parts)) {
                $value = $parts[1].' '.$parts[2].':'.($parts[3] ?? '00');
                $timezone = DingTalkClient::TIMEZONE;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?([+-]\d{2}:?\d{2})?$/D', $value)) return null;
            $parsed = date_parse($value);
            if ($parsed['warning_count'] || $parsed['error_count']) return null;
            $time = CarbonImmutable::parse($value, DingTalkClient::TIMEZONE);
        }

        return $time->timestamp > 0 && $time->timestamp <= 2147483647
            ? $time->setTimezone($timezone)->toDateTimeString() : null;
    }
}
