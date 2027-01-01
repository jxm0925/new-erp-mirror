<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use DateTimeImmutable;
use DateTimeZone;

/** 只列节日本日，不引入行政调班、周末补假或企业日历。日期均为中国民用日期。 */
final class ChinaStatutoryHolidayService
{
    // 从 1900-01-31（正月初一）起，低四位为闰月，位 15..4 标记正月至腊月的大月，
    // 位 16 标记闰月的大月。按中国农历月长编码，交界朔日参照香港天文台公农历对照表。
    private const LUNAR_YEARS = [
        0x04bd8, 0x04ae0, 0x0a570, 0x054d5, 0x0d260, 0x0d950, 0x16554, 0x056a0, 0x09ad0, 0x055d2, // 1900
        0x04ae0, 0x0a5b6, 0x0a4d0, 0x0d250, 0x1d255, 0x0b540, 0x0d6a0, 0x0ada2, 0x095b0, 0x14977, // 1910
        0x04970, 0x0a4b0, 0x0b4b5, 0x06a50, 0x06d40, 0x1ab54, 0x02b60, 0x09570, 0x052f2, 0x04970, // 1920
        0x06566, 0x0d4a0, 0x0ea50, 0x16a95, 0x05ad0, 0x02b60, 0x186e3, 0x092e0, 0x1c8d7, 0x0c950, // 1930
        0x0d4a0, 0x1d8a6, 0x0b550, 0x056a0, 0x1a5b4, 0x025d0, 0x092d0, 0x0d2b2, 0x0a950, 0x0b557, // 1940
        0x06ca0, 0x0b550, 0x15355, 0x04da0, 0x0a5b0, 0x14573, 0x052b0, 0x0a9a8, 0x0e950, 0x06aa0, // 1950
        0x0aea6, 0x0ab50, 0x04b60, 0x0aae4, 0x0a570, 0x05260, 0x0f263, 0x0d950, 0x05b57, 0x056a0, // 1960
        0x096d0, 0x04dd5, 0x04ad0, 0x0a4d0, 0x0d4d4, 0x0d250, 0x0d558, 0x0b540, 0x0b6a0, 0x195a6, // 1970
        0x095b0, 0x049b0, 0x0a974, 0x0a4b0, 0x0b27a, 0x06a50, 0x06d40, 0x0af46, 0x0ab60, 0x09570, // 1980
        0x04af5, 0x04970, 0x064b0, 0x074a3, 0x0ea50, 0x06b58, 0x05ac0, 0x0ab60, 0x096d5, 0x092e0, // 1990
        0x0c960, 0x0d954, 0x0d4a0, 0x0da50, 0x07552, 0x056a0, 0x0abb7, 0x025d0, 0x092d0, 0x0cab5, // 2000
        0x0a950, 0x0b4a0, 0x0baa4, 0x0ad50, 0x055d9, 0x04ba0, 0x0a5b0, 0x15176, 0x052b0, 0x0a930, // 2010
        0x07954, 0x06aa0, 0x0ad50, 0x05b52, 0x04b60, 0x0a6e6, 0x0a4e0, 0x0d260, 0x0ea65, 0x0d530, // 2020
        0x05aa0, 0x076a3, 0x096d0, 0x04afb, 0x04ad0, 0x0a4d0, 0x1d0b6, 0x0d250, 0x0d520, 0x0dd45, // 2030
        0x0b5a0, 0x056d0, 0x055b2, 0x049b0, 0x0a577, 0x0a4b0, 0x0aa50, 0x1b255, 0x06d20, 0x0ada0, // 2040
        0x14b63, 0x09370, 0x049f8, 0x04970, 0x064b0, 0x168a6, 0x0ea50, 0x06b20, 0x1a6c4, 0x0aae0, // 2050
        0x092e0, 0x0d2e3, 0x0c960, 0x0d557, 0x0d4a0, 0x0da50, 0x05d55, 0x056a0, 0x0a6d0, 0x055d4, // 2060
        0x052d0, 0x0a9b8, 0x0a950, 0x0b4a0, 0x0b6a6, 0x0ad50, 0x055a0, 0x0aba4, 0x0a5b0, 0x052b0, // 2070
        0x0b273, 0x06930, 0x07337, 0x06aa0, 0x0ad50, 0x14b55, 0x04b60, 0x0a570, 0x054e4, 0x0d160, // 2080
        0x0e968, 0x0d520, 0x0daa0, 0x16aa6, 0x056d0, 0x04ae0, 0x0a9d4, 0x0a4d0, 0x0d150, 0x0f252, // 2090
        0x0d520, // 2100
    ];

    private array $years = [];

    /** @return array<string, array{date:string,weekday:int,name:string,short_name:string,festivals:list<string>}> */
    public function forYear(int $year): array
    {
        if ($year < 1901 || $year > 2099) return [];
        if (isset($this->years[$year])) return $this->years[$year];

        // 只做日序加减，用 UTC 承载日期以免历史夏令时影响跨日或星期。
        $epoch = new DateTimeImmutable('1900-01-31', new DateTimeZone('UTC'));
        $offset = 0;
        for ($index = 0; $index < $year - 1900; $index++) {
            $offset += $this->lunarOffset(self::LUNAR_YEARS[$index], 13);
        }
        $first = $epoch->modify("+$offset days");
        $bits = self::LUNAR_YEARS[$year - 1900];
        $dates = [];
        $add = static function (string $date, string $name, ?string $short = null) use (&$dates, $epoch): void {
            $festivals = $dates[$date]['festivals'] ?? [];
            $festivals[] = $name;
            $dates[$date] = [
                'date' => $date, 'weekday' => (int) $epoch->modify($date)->format('N'),
                'name' => implode('/', $festivals), 'short_name' => count($festivals) > 1 ? '国庆/中秋' : ($short ?? $name),
                'festivals' => $festivals,
            ];
        };
        $add("$year-01-01", '元旦');
        if ($year >= 2025) $add($first->modify('-1 day')->format('Y-m-d'), '春节（除夕）', '除夕');
        for ($i = 0; $i < 3; $i++) $add($first->modify("+$i days")->format('Y-m-d'), '春节');
        $add("$year-04-0".$this->qingming($year), '清明节');
        $add("$year-05-01", '劳动节');
        if ($year >= 2025) $add("$year-05-02", '劳动节');
        $dragonBoat = $this->lunarOffset($bits, 5) + 4;
        $add($first->modify("+$dragonBoat days")->format('Y-m-d'), '端午节');
        // 先写国庆，重合时固定为“国庆节/中秋节”，按公历日期只计一天。
        for ($i = 1; $i <= 3; $i++) $add("$year-10-0$i", '国庆节');
        $midAutumn = $this->lunarOffset($bits, 8) + 14;
        $add($first->modify("+$midAutumn days")->format('Y-m-d'), '中秋节');
        ksort($dates);

        return $this->years[$year] = $dates;
    }

    /** 正月初一到指定非闰月初一的天数，13 表示次年正月。闰五月、闰八月不能重复过节。 */
    private function lunarOffset(int $bits, int $month): int
    {
        $days = 0;
        for ($m = 1; $m < $month; $m++) {
            $days += ($bits & (0x10000 >> $m)) ? 30 : 29;
            if (($bits & 0xf) === $m) $days += ($bits & 0x10000) ? 30 : 29;
        }

        return $days;
    }

    /** 东八区清明交节日期在本表范围内按四年周期分段，早期年份还会落在 4 月 6 日。 */
    private function qingming(int $year): int
    {
        $cycle = $year % 4;
        return match (true) {
            $year < 1912 => $cycle < 2 ? 5 : 6,
            $year < 1944 => $cycle < 3 ? 5 : 6,
            $year < 1976 => 5,
            $year < 2008 => $cycle === 0 ? 4 : 5,
            $year < 2040 => $cycle < 2 ? 4 : 5,
            $year < 2072 => $cycle < 3 ? 4 : 5,
            default => 4,
        };
    }

    public function forRange(string $from, string $to): array
    {
        $result = [];
        $last = min(2099, (int) substr($to, 0, 4));
        for ($year = max(1901, (int) substr($from, 0, 4)); $year <= $last; $year++) {
            foreach ($this->forYear($year) as $date => $item) {
                if ($date >= $from && $date <= $to) $result[$date] = $item;
            }
        }

        return $result;
    }

    public function lookup(string $date): ?array
    {
        return $this->forYear((int) substr($date, 0, 4))[$date] ?? null;
    }
}
