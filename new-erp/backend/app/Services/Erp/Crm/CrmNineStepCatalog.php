<?php

namespace App\Services\Erp\Crm;

use App\Services\Erp\SystemSettingService;

final class CrmNineStepCatalog
{
    public const TRADE_TYPES = ['内贸销售', '内贸业务', '外贸'];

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
        return array_map(fn ($stage) => ['value' => $stage['key']] + $stage, app(CrmStageTemplateService::class)->stages($type));
    }

    /** 历史标签仅供筛选、展示和引用检查，不拼入新增/推进菜单。 */
    private static function legacyLabels(string $type): array
    {
        return match ($type) {
            'lead' => array_combine(['step_1_self', 'step_2_discover', 'step_3_confirm'], self::LEAD),
            'opportunity' => self::OPPORTUNITY,
            'customer' => ['step_9_advocacy' => self::CUSTOMER],
            default => [],
        };
    }

    public static function stageValues(string $type): array
    {
        $rows = app(CrmStageTemplateService::class)->stages($type, includeDisabled: true);
        $legacy = self::legacyLabels($type);
        $values = array_merge(array_column($rows, 'key'), array_column($rows, 'label'), array_keys($legacy), array_values($legacy));
        return array_values(array_unique(array_merge($values, $type === 'opportunity' ? array_merge(array_keys(self::LEGACY), ['2', '3', '4', '5', '6']) : ($type === 'lead' ? ['step_1', 'step_2', 'step_3', '0', '1'] : []))));
    }

    public static function assertSelectable(string $type, ?string $stage, ?string $current = null, ?int $departmentLegacyId = null): string
    {
        $value = self::normalizeStage($type, $stage, $departmentLegacyId);
        // 停用、改名或移除的历史阶段可原值保持，无关跟进不得强迫改写历史事实。
        if ($current !== null && $value === self::normalizeStage($type, $current, $departmentLegacyId)) {
            return $current;
        }
        $stages = app(CrmStageTemplateService::class)->stages($type, $departmentLegacyId);
        abort_unless(in_array($value, array_column($stages, 'key'), true), 422, '销售推进阶段不适用于当前对象。');

        return $value;
    }

    public static function queryValues(string $type, string $stage, ?int $departmentLegacyId = null): array
    {
        $value = self::normalizeStage($type, $stage, $departmentLegacyId);
        $aliases = array_merge([$stage, $value], self::stageValues($type));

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

        return self::legacyLabels($type)[$value] ?? (string) $stage;
    }

    public static function actions(): array
    {
        return app(SystemSettingService::class)->crmFollowupActions();
    }

    public static function blockers(): array
    {
        return app(SystemSettingService::class)->crmFollowupBlockers();
    }

    public static function metadata(string $scope): array
    {
        $actor = request()->attributes->get('erp_user');
        $department = isset($actor->legacy_id) ? app(CrmSalesStaffService::class)->departmentOf((int) $actor->legacy_id) : null;

        return self::metadataForDepartment($scope, $department);
    }

    public static function metadataForDepartment(string $scope, ?int $departmentLegacyId): array
    {
        $poolService = app(CrmCustomerPoolService::class);
        $allPools = $poolService->options();
        $poolCatalog = $stageCatalog = [];
        foreach (['lead', 'opportunity', 'customer'] as $type) {
            $poolCatalog[$type] = array_values(array_filter($allPools, fn ($pool) => in_array($type, $pool['applicable_scopes'], true)));
            $stageCatalog[$type] = self::stages($type);
        }
        $templates = app(CrmStageTemplateService::class)->stageCatalogPayload();
        $defaults = [];
        foreach ($templates['stage_template_departments'] as $department) {
            $id = $department['legacy_id'];
            $defaults[$id] = $poolService->defaultsForDepartment($allPools, $id);
        }
        $pools = $poolCatalog[$scope] ?? $allPools;
        $registered = app(CrmSourceChannelService::class)->options(includeDisabled: true);
        $channels = array_values(array_filter($registered, fn ($channel) => $channel['status'] === 'enabled'));
        $lines = CrmBusinessLineOptions::catalog();

        // 线索录入与 AI 预填共用原表单画像选项。客户等级、行业仍允许自定义。
        $profile = $scope === 'lead' ? ['customer_profile_options' => app(SystemSettingService::class)->crmCustomerProfileOptions()] : [];

        return $profile + CrmCurrencyService::options() + [
            'trade_types' => self::TRADE_TYPES,
            'pools' => array_column($pools, 'pool_name'), 'customer_pools' => $pools, 'nine_step_stages' => $stageCatalog[$scope] ?? [],
            'stage_catalog' => $stageCatalog,
            'all_customer_pools' => $allPools, 'pool_catalog' => $poolCatalog,
            'default_customer_pools' => $defaults[$departmentLegacyId] ?? $poolService->defaultsForDepartment($allPools, $departmentLegacyId),
            'default_customer_pools_by_department' => $defaults,
            'source_channel_catalog' => $channels, 'source_channels' => array_column($channels, 'name'),
            // 历史草稿仍按原渠道判定是否需要线上身份，停用项不回到新增选项中。
            'registered_source_channels' => array_column($registered, 'name'),
            'platform_identity_channels' => array_column(array_filter($registered, fn ($channel) => $channel['requires_platform_identity']), 'name'),
            'business_line_catalog' => $lines, 'dictionaries' => ['business_lines' => array_column($lines, 'name')],
            'followup_actions' => self::actions(), 'blockers' => self::blockers(),
            'probabilities' => array_values(array_unique(array_merge(self::PROBABILITIES, array_filter(array_column(array_merge(...array_values($stageCatalog)), 'probability'))))),
        ] + $templates;
    }

    public static function tradeType(?int $department): string
    {
        if (!$department) return '内贸销售';
        // 与推进阶段共用防环父链，最近的显式归属覆盖上级，部门更名不影响业务。
        $templates = app(CrmStageTemplateService::class);
        $byId = array_column($templates->departments(), 'trade_type', 'legacy_id');
        foreach ($templates->departmentPath($department) as $id) {
            if (filled($byId[$id] ?? null)) return $byId[$id];
        }

        return '内贸销售';
    }
}
