<?php

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerRegionService
{
    public function defaultCountryId(): ?int
    {
        // 缓存属于当前请求，不能在常驻进程或后续请求里沿用旧的默认国家。
        $attributes = app()->bound('request') ? request()->attributes : null;
        $key = self::class.'.defaultCountryId';
        if ($attributes?->has($key)) return $attributes->get($key);
        $id = DB::table('erp_regions')->where('level', 0)->where('is_retired', 0)
            ->where(fn ($query) => $query->where('is_default', 1)->orWhere('iso_code', 'CN'))
            ->orderByDesc('is_default')->orderBy('id')->value('id');
        $countryId = $id === null ? null : (int) $id;
        $attributes?->set($key, $countryId);
        return $countryId;
    }

    public function isRetired(int $regionId): bool
    {
        return (bool) DB::table('erp_regions')->where('id', $regionId)->value('is_retired');
    }

    public function children(int $parentId): array
    {
        return DB::table('erp_regions')->where('parent_id', $parentId)
            ->where('is_retired', 0)->orderBy('id')
            ->get(['id', 'parent_id', 'name', 'level', 'iso_code', 'is_default', 'require_leaf_address'])->all();
    }

    public function path(int $id): array
    {
        $path = [];
        while ($id > 0 && count($path) < 4) {
            $row = DB::table('erp_regions')->find($id);
            if (!$row) $this->invalid();
            array_unshift($path, (array) $row);
            $id = (int) $row->parent_id;
        }
        if ($id !== 0 || !$path) $this->invalid();
        foreach ($path as $level => $row) {
            if ((int) $row['level'] !== $level) $this->invalid();
        }
        return $path;
    }

    public function selectablePath(int $regionId, ?int $existingRegionId = null): array
    {
        $path = $this->path($regionId);
        // 退役节点仍供历史回显；只有服务端查得的原记录可保留该地区，新增选择必须使用现行地区。
        if ($regionId !== $existingRegionId) {
            foreach ($path as $row) {
                if ($row['is_retired']) {
                    throw ValidationException::withMessages(['region_id' => '所选地区已调整，请重新选择现行地区。']);
                }
            }
        }
        return $path;
    }

    public function address(int $regionId, string $detail, ?int $existingRegionId = null): array
    {
        $path = $this->selectablePath($regionId, $existingRegionId);
        $address = $this->addressFromPath($path, $detail);
        if (mb_strlen($address['full_address']) > 500) {
            throw ValidationException::withMessages(['addresses' => '地区与详细地址合计不能超过500字。']);
        }
        return $address;
    }

    public function assertCompleteForOrder(int $regionId, ?int $existingRegionId = null): array
    {
        $error = ['shipping_region_id' => '实物订单确认前请选择完整的收货省/市/区'];
        try {
            $path = $this->selectablePath($regionId, $existingRegionId);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['region_id'])) {
                throw ValidationException::withMessages(['shipping_region_id' => $exception->errors()['region_id']]);
            }
            throw ValidationException::withMessages($error);
        }
        // 国内部分城市的末级是镇或街道，也有二级节点已无下级，和选择器使用同一份现行子节点。
        if ($path[0]['require_leaf_address'] && $this->children($regionId)) {
            throw ValidationException::withMessages($error);
        }
        return $path;
    }

    public function matchText(string $text, ?int $defaultCountryId = null): array
    {
        // 省略参数使用内贸默认值，外贸显式传 null 仍按地址中的国家前缀识别。
        if (func_num_args() < 2) $defaultCountryId = $this->defaultCountryId();
        $remaining = trim(preg_replace('/\s+/u', ' ', $text));
        $remaining = preg_replace('/^中华人民共和国/u', '中国', $remaining);
        $countries = array_column($this->children(0), null, 'id');
        $country = $defaultCountryId === null
            ? $this->takePrefix($remaining, $countries)
            : ($countries[$defaultCountryId] ?? null);
        if ($country && $defaultCountryId !== null) {
            $this->takePrefix($remaining, [$country]);
        }
        $province = $country ? $this->takePrefix($remaining, $this->children($country->id)) : null;
        // 默认国家仅限定查找范围，不能将一段未识别的门牌自动认作中国地址。
        if (!$country || (!$province && ($defaultCountryId !== null || $country->iso_code === 'CN' || $country->is_default))) {
            return ['matched' => false, 'path' => [], 'detail_address' => trim($text)]
                + $this->addressFromPath([], trim($text));
        }

        $path = [(array) $country];
        if ($province) {
            $path[] = (array) $province;
            $cities = $this->children($province->id);
            $city = $this->takePrefix($remaining, $cities);
            if ($city) {
                $district = $this->takePrefix($remaining, $this->children($city->id));
            } else {
                // 北京、上海重复使用省名，天津、重庆、海南等有直辖分组。只有区县命中才补全中间层。
                $groups = [];
                $districts = [];
                foreach ($cities as $group) {
                    if (!in_array($group->name, [$province->name, '直辖区', '直辖县', '市辖区', '县', '省直辖县级行政区划'], true)) continue;
                    $groups[$group->id] = $group;
                    array_push($districts, ...$this->children($group->id));
                }
                $district = $this->takePrefix($remaining, $districts);
                if ($district) $city = $groups[$district->parent_id];
            }
            if ($city) $path[] = (array) $city;
            if ($district) $path[] = (array) $district;
        }
        return ['matched' => true, 'path' => $path, 'detail_address' => $remaining]
            + $this->addressFromPath($path, $remaining);
    }

    private function takePrefix(string &$text, array $rows): ?object
    {
        if ($text === '') return null;
        $best = null;
        $rank = [0, false];
        foreach ($rows as $row) {
            $name = $row->name;
            $prefix = $name;
            $exact = str_starts_with($text, $name);
            if (!$exact) {
                if ((int) $row->level === 0) continue;
                $prefix = preg_replace('/(?:特别行政区|维吾尔自治区|壮族自治区|回族自治区|自治区|自治州|自治县|地区|省|市|区|县|州|旗)$/u', '', $name);
                if (str_ends_with($name, '新区') && !str_starts_with($text, $prefix)) {
                    $prefix = mb_substr($name, 0, -2);
                }
                if (mb_strlen($prefix) < 2 || !str_starts_with($text, $prefix)) continue;
                // “朝阳路”不算朝阳区，但“唐山路北区”里的“路”是下级地名的开头。
                $tail = substr($text, strlen($prefix));
                if (preg_match('/^(?:[东西南北中]?[路街巷弄道]|大道|大街|胡同|小区|社区|广场|大厦)/u', $tail)
                    && ((int) $row->level >= 3 || !$this->takePrefix($tail, $this->children($row->id)))) continue;
            }
            // 前缀最长者优先，同长度取全称，仍有歧义则保留原文。
            $candidate = [strlen($prefix), $exact];
            if ($candidate < $rank) continue;
            $best = $candidate === $rank ? null : $row;
            $rank = $candidate;
        }
        if ($best) $text = preg_replace('/^[\s,，、\/]+/u', '', substr($text, $rank[0]));
        return $best;
    }

    private function addressFromPath(array $path, string $detail): array
    {
        $names = array_column($path, 'name');
        return [
            'region_id' => $path[array_key_last($path)]['id'] ?? null,
            'country' => $names[0] ?? null, 'province' => $names[1] ?? null,
            'city' => $names[2] ?? null, 'district' => $names[3] ?? null,
            'full_address' => trim(implode(' ', [...$names, $detail])),
        ];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['addresses' => '所选地区不存在或上下级关系不完整，请重新选择。']);
    }
}
