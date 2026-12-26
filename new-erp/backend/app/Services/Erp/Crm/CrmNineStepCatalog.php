<?php

namespace App\Services\Erp\Crm;

use Illuminate\Support\Facades\DB;

final class CrmNineStepCatalog
{
    public const LEAD = ['第1步｜营销自己', '第2步｜发现需求', '第3步｜确认需求'];

    public const OPPORTUNITY = ['step_4_solution' => '第4步｜产品方案', 'step_5_value' => '第5步｜营销产品', 'step_6_consensus' => '第6步｜达成共识', 'step_7_commitment' => '第7步｜要求承诺', 'step_8_closing' => '第8步｜确认成交'];

    public const CUSTOMER = '第9步｜赢销企业';

    public const LEGACY = ['requirement' => 'step_4_solution', 'solution' => 'step_5_value', 'product' => 'step_6_consensus', 'price' => 'step_7_commitment', 'contract' => 'step_8_closing'];

    public const PROBABILITIES = ['10%｜刚建立联系', '30%｜需求初步明确', '50%｜方案匹配中', '70%｜主要异议已识别', '80%｜明确意向', '85%｜已要求承诺', '95%｜待付款/签约', '100%｜已成交'];

    public static function normalizeStage(string $type, ?string $stage, ?int $departmentLegacyId = null): string
    {
        $stage = trim((string) $stage);
        $templates = app(CrmStageTemplateService::class);
        $all = $templates->stages($type, includeDisabled: true);
        foreach ($all as $row) {
            if ($stage === $row['key']) {
                return $row['key'];
            }
        }
        $preferred = $departmentLegacyId !== null ? $templates->stages($type, $departmentLegacyId) : [];
        foreach (array_merge($preferred, $all) as $row) {
            if ($stage === $row['label']) {
                return $row['key'];
            }
        }
        $map = match ($type) {
            'lead' => ['step_1' => 'step_1_self', 'step_2' => 'step_2_discover', 'step_3' => 'step_3_confirm', '0' => 'step_1_self', '1' => 'step_3_confirm', self::LEAD[0] => 'step_1_self', self::LEAD[1] => 'step_2_discover', self::LEAD[2] => 'step_3_confirm'],
            'opportunity' => self::LEGACY + ['2' => 'step_4_solution', '3' => 'step_5_value', '4' => 'step_6_consensus', '5' => 'step_7_commitment', '6' => 'step_8_closing'] + array_flip(self::OPPORTUNITY),
            'customer' => [self::CUSTOMER => 'step_9_advocacy'], default => [],
        };

        return $map[$stage] ?? $stage;
    }

    public static function probability(string $stage, ?int $departmentLegacyId = null): string
    {
        $templates = app(CrmStageTemplateService::class);
        $rows = $departmentLegacyId !== null ? [$templates->resolveForDepartment($departmentLegacyId)] : [];
        foreach (array_merge($rows, $templates->templates()) as $template) {
            foreach ($template['stages'] as $row) {
                if ($row['key'] === self::normalizeStage($row['scope'], $stage, $departmentLegacyId) && filled($row['probability'])) {
                    return $row['probability'];
                }
            }
        }
        $stage = self::normalizeStage('opportunity', $stage);

        return match ($stage) {
            self::LEAD[0], 'step_1_self' => self::PROBABILITIES[0], self::LEAD[1], 'step_2_discover' => self::PROBABILITIES[1],
            self::LEAD[2], 'step_3_confirm', 'step_4_solution' => self::PROBABILITIES[2], 'step_5_value' => self::PROBABILITIES[3],
            'step_6_consensus' => self::PROBABILITIES[4], 'step_7_commitment' => self::PROBABILITIES[5],
            'step_8_closing', self::CUSTOMER, 'step_9_advocacy' => self::PROBABILITIES[7], default => self::PROBABILITIES[0],
        };
    }

    public static function stages(string $type): array
    {
        $map = match ($type) {
            'lead' => array_combine(self::LEAD, self::LEAD), 'opportunity' => self::OPPORTUNITY, 'customer' => [self::CUSTOMER => self::CUSTOMER], default => []
        };
        $rows = [];
        foreach ($map as $value => $label) {
            $value = self::normalizeStage($type, $value);
            $rows[$value] = compact('value', 'label') + ['probability' => self::probability($value)];
        }
        foreach (app(CrmStageTemplateService::class)->stages($type) as $stage) {
            $rows[$stage['key']] = ['value' => $stage['key']] + $stage;
        }

        return array_values($rows);
    }

    public static function stageValues(string $type): array
    {
        $rows = self::stages($type);
        $values = array_merge(array_column($rows, 'value'), array_column($rows, 'label'));
        return array_values(array_unique(array_merge($values, $type === 'opportunity' ? array_merge(array_keys(self::LEGACY), ['2', '3', '4', '5', '6']) : ($type === 'lead' ? ['step_1', 'step_2', 'step_3', '0', '1'] : []))));
    }

    public static function assertSelectable(string $type, ?string $stage, ?string $current = null, ?int $departmentLegacyId = null): string
    {
        $value = self::normalizeStage($type, $stage, $departmentLegacyId);
        // 停用、改名或移除的历史阶段可原值保持，无关跟进不得强迫改写历史事实。
        if ($current !== null && $value === self::normalizeStage($type, $current, $departmentLegacyId)) {
            return $current;
        }
        abort_unless(in_array($value, array_column(self::stages($type), 'value'), true), 422, '销售推进阶段不适用于当前对象。');

        return $value;
    }

    public static function queryValues(string $type, string $stage, ?int $departmentLegacyId = null): array
    {
        $value = self::normalizeStage($type, $stage, $departmentLegacyId);
        $rows = app(CrmStageTemplateService::class)->stages($type, includeDisabled: true);
        $aliases = array_merge([$stage, $value], self::stageValues($type), array_column($rows, 'key'), array_column($rows, 'label'));

        return array_values(array_unique(array_filter($aliases, fn ($alias) => self::normalizeStage($type, $alias, $departmentLegacyId) === $value)));
    }

    public static function label(string $type, ?string $stage, ?int $departmentLegacyId = null): string
    {
        $value = self::normalizeStage($type, $stage, $departmentLegacyId);
        foreach (app(CrmStageTemplateService::class)->stages($type, includeDisabled: true) as $row) {
            if ($row['key'] === $value) {
                return $row['label'];
            }
        }
        foreach (self::stages($type) as $row) {
            if ($row['value'] === $value) {
                return $row['label'];
            }
        }

        return (string) $stage;
    }

    public static function actions(): array
    {
        return ['微信', '电话', '视频沟通', '上门/到店', '报价', '出方案', '发案例/证明', '样品/试用', '邀约参观', '售后回访', '内部协同', '其他'];
    }

    public static function blockers(): array
    {
        return ['无明显卡点', '客户未回复', '需求不清', '关键人未接触', '预算/价格', '产品/方案匹配', '安装/技术条件', '交期/库存', '竞品对比', '不愿交定金', '其他'];
    }

    public static function metadata(string $scope): array
    {
        $allPools = app(CrmCustomerPoolService::class)->options();
        $poolCatalog = [];
        foreach (['lead', 'opportunity', 'customer'] as $type) {
            $poolCatalog[$type] = array_values(array_filter($allPools, fn ($pool) => in_array($type, $pool['applicable_scopes'], true)));
        }
        $pools = $poolCatalog[$scope] ?? $allPools;
        $registered = app(CrmSourceChannelService::class)->options(includeDisabled: true);
        $channels = array_values(array_filter($registered, fn ($channel) => $channel['status'] === 'enabled'));
        $lines = CrmBusinessLineOptions::catalog();

        // 线索录入与 AI 预填共用原表单画像选项。客户等级、行业仍允许自定义。
        $profile = $scope === 'lead' ? ['customer_profile_options' => [
            'customer_grade' => ['A级', 'B级', 'C级', 'D级'],
            'industry' => ['水质处理', '连锁洗衣', '外贸出口', '企业自用', '政府单位', '农牧养殖', '商贸公司', '建筑施工', '加工配套', '未知'],
            'purchasing_power' => ['P0 未知', 'P1 0-5万', 'P2 5-20万', 'P3 20-50万', 'P4 50万以上'],
        ]] : [];

        return $profile + ['pools' => array_column($pools, 'pool_name'), 'customer_pools' => $pools, 'nine_step_stages' => self::stages($scope),
            'stage_catalog' => ['lead' => self::stages('lead'), 'opportunity' => self::stages('opportunity'), 'customer' => self::stages('customer')],
            'all_customer_pools' => $allPools, 'pool_catalog' => $poolCatalog,
            'source_channel_catalog' => $channels, 'source_channels' => array_column($channels, 'name'),
            // 历史草稿仍按原渠道判定是否需要线上身份，停用项不回到新增选项中。
            'registered_source_channels' => array_column($registered, 'name'),
            'platform_identity_channels' => array_column(array_filter($registered, fn ($channel) => $channel['requires_platform_identity']), 'name'),
            'business_line_catalog' => $lines, 'dictionaries' => ['business_lines' => array_column($lines, 'name')],
            'followup_actions' => self::actions(), 'blockers' => self::blockers(), 'probabilities' => array_values(array_unique(array_merge(self::PROBABILITIES, array_filter(array_column(array_merge(self::stages('lead'), self::stages('opportunity'), self::stages('customer')), 'probability')))))]
            + app(CrmStageTemplateService::class)->stageCatalogPayload();
    }

    public static function tradeType(?int $department): string
    {
        $names = $visited = [];
        // 班组通常不重复写贸易部门名，沿真实父级识别；组织数据意外成环时仍须终止查询。
        while ($department && !isset($visited[$department])) {
            $visited[$department] = true;
            $row = DB::table('erp_departments')->where('legacy_id', $department)->first(['name', 'parent_legacy_id']);
            if (!$row) break;
            $names[] = $row->name;
            $department = (int) $row->parent_legacy_id;
        }
        $path = str_replace('Ｂ', 'B', implode('/', $names));

        return str_contains($path, '外贸') ? '外贸' : (preg_match('/B\s*端|内贸业务/u', $path) ? '内贸业务' : '内贸销售');
    }
}
