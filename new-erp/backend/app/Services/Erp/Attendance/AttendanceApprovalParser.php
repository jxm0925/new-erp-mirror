<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\{DingTalkDateTime, DingTalkPaymentFlow, DingTalkPaymentForm};

/** 钉钉表单与考勤台账间的适配。附件签名、定位扩展和压缩原文不进入快照。 */
final class AttendanceApprovalParser
{
    public const TYPES = ['leave' => '请假', 'overtime' => '加班', 'trip' => '出差', 'out' => '外出', 'repair' => '补卡申请'];

    public static function parse(string $type, string $code, string $id, array $detail, object $staff): array
    {
        $fields = $values = $range = $breakdown = [];
        foreach ($detail['formComponentValues'] ?? [] as $field) {
            if (!is_array($field)) continue;
            $name = trim((string) ($field['name'] ?? ''));
            $alias = trim((string) ($field['bizAlias'] ?? ''));
            $component = $field['componentType'] ?? '';
            if ($alias === 'systemParam' || in_array($component, ['DDPhotoField', 'DDAttachment', 'systemParam'], true)) continue;
            $raw = $field['value'] ?? null;
            $value = DingTalkPaymentForm::text($raw);
            if ($value === '') continue;
            $values[$name] = $value;
            if ($alias !== '') $values[$alias] = $value;
            $fields[] = ['name' => DingTalkPaymentForm::text($name), 'value' => $value,
                'component_type' => $component, 'biz_alias' => $alias];

            if (in_array($component, ['DDHolidayField', 'DDOvertimeField', 'DDDateRangeField', 'DateRangeField'], true)
                || (str_contains($name, '开始时间') && str_contains($name, '结束时间'))) {
                $parsed = is_array($raw) ? $raw : json_decode((string) $raw, true);
                if (!is_array($parsed) || !isset($parsed[0], $parsed[1])) continue;
                $range = $parsed;
                // 钉钉逐日分摊已考虑当日班次、午休和跨日。只摘取核算所需事实，避免跨天重复累计整单时长。
                $ext = $field['extValue'] ?? null;
                $ext = is_array($ext) ? $ext : json_decode((string) $ext, true);
                foreach ($ext['detailList'] ?? [] as $day) {
                    $date = self::time($day['workDate'] ?? null);
                    $info = $day['approveInfo'] ?? null;
                    if (!$date || !is_array($info)) continue;
                    $breakdown[substr($date, 0, 10)] = [
                        'hour' => self::number($info['durationInHour'] ?? null),
                        'day' => self::number($info['durationInDay'] ?? null),
                        'start' => self::time($info['fromTime'] ?? null),
                        'end' => self::time($info['toTime'] ?? null),
                    ];
                }
            }
        }

        if ($type === 'repair') {
            $start = $end = self::time($values['补卡时间'] ?? null) ?? self::time($values['repairCheckTime'] ?? null)
                ?? self::time($values['userCheckTime'] ?? null);
        } else {
            $start = self::time($range[0] ?? $values['开始时间'] ?? $values['出发时间'] ?? $values['startTime'] ?? null);
            $end = self::time($range[1] ?? $values['结束时间'] ?? $values['返程时间'] ?? $values['endTime'] ?? null, true);
        }
        $duration = $range[2] ?? $values['时长'] ?? $values['外出时长'] ?? $values['出差时长'] ?? $values['出差天数']
            ?? $values['时长（小时）'] ?? $values['时长(小时)'] ?? $values['duration'] ?? null;
        $unit = $range[3] ?? $values['单位'] ?? $values['durationUnit'] ?? null;
        if (!$unit && isset($values['出差天数'])) $unit = 'day';
        if (!$unit && (isset($values['时长（小时）']) || isset($values['时长(小时)']))) $unit = 'hour';
        if (is_string($duration) && preg_match('/^(\d+(?:\.\d+)?)\s*(天|小时|分钟|days?|hours?|minutes?)$/iuD', $duration, $parts)) {
            [, $duration, $unit] = $parts;
        }
        $duration = self::number($duration);
        $unit = match (strtolower(trim((string) $unit))) {
            'day', 'days', '天' => 'day',
            'hour', 'hours', '小时' => 'hour',
            'minute', 'minutes', '分钟' => 'minute',
            default => null,
        };
        if ($unit === 'minute') {
            $duration = $duration === null ? null : round($duration / 60, 2);
            $unit = 'hour';
        }
        $subtype = match ($type) {
            'leave' => $range[4] ?? $values['请假类型'] ?? null,
            'overtime' => $range[4] ?? $values['加班类型'] ?? null,
            default => null,
        };
        $reason = $values['请假事由'] ?? $values['加班原因'] ?? $values['加班事由'] ?? $values['补卡理由']
            ?? $values['外出事由'] ?? $values['出差事由'] ?? $values['事由'] ?? $values['原因'] ?? null;

        return [
            'dingtalk_instance_id' => $id, 'dingtalk_business_id' => mb_substr((string) ($detail['businessId'] ?? ''), 0, 128) ?: null,
            'dingtalk_process_code' => $code, 'approval_type' => $type, 'approval_type_label' => self::TYPES[$type],
            'sub_type' => mb_substr(DingTalkPaymentForm::text($subtype), 0, 60) ?: null,
            'user_legacy_id' => $staff->user_legacy_id, 'user_name' => mb_substr($staff->user_name, 0, 80),
            'department_legacy_id' => $staff->department_legacy_id, 'department_name' => $staff->department_name,
            'dingtalk_userid' => $staff->dingtalk_userid,
            'title' => mb_substr(DingTalkPaymentForm::text($detail['title'] ?? '') ?: self::TYPES[$type], 0, 255),
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'start_time' => $start, 'end_time' => $end, 'duration_value' => $duration, 'duration_unit' => $unit,
            'status' => strtoupper($detail['status'] ?? ''), 'result' => strtolower($detail['result'] ?? ''),
            'create_time' => self::time($detail['createTime'] ?? null), 'finish_time' => self::time($detail['finishTime'] ?? null),
            'payload_json' => ['form_fields' => $fields, 'approval_flow' => DingTalkPaymentFlow::parse($detail), 'daily' => $breakdown],
        ];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && $value >= 0 && $value <= 999999.99 ? round((float) $value, 2) : null;
    }

    private static function time(mixed $value, bool $end = false): ?string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $value .= $end ? ' 23:59:59' : ' 00:00:00';
        }

        return DingTalkDateTime::parse($value);
    }
}
